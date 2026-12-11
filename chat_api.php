<?php
require_once 'auth_guard.php';
require_once 'db.php';
require_once 'profile_photo.php';
require_once 'chat_schema.php';

if (empty($_SESSION['chat_schema_ready'])) {
    ensureChatTables($pdo);
    $_SESSION['chat_schema_ready'] = true;
}

header('Content-Type: application/json; charset=utf-8');

function chatJson(array $payload, int $status = 200): void
{
    http_response_code($status);
    echo json_encode($payload, JSON_UNESCAPED_UNICODE);
    exit();
}

function chatFail(string $message, int $status = 400): void
{
    chatJson(['ok' => false, 'message' => $message], $status);
}

function chatCurrentUser(PDO $pdo): array
{
    $userId = (int) ($_SESSION['user_id'] ?? 0);
    $role = (string) ($_SESSION['role'] ?? '');
    $stmt = $pdo->prepare("SELECT id, name, profile_photo FROM person WHERE id = ? LIMIT 1");
    $stmt->execute([$userId]);
    $person = $stmt->fetch();

    if (!$person || !in_array($role, ['admin', 'employee'], true)) {
        chatFail('Not authenticated.', 401);
    }

    return [
        'id' => $userId,
        'name' => (string) $person['name'],
        'role' => $role,
        'profile_photo' => profilePhotoSrc($person['profile_photo'] ?? null),
    ];
}

function chatCanOpenGroup(PDO $pdo, int $groupId, array $user): bool
{
    if ($user['role'] === 'admin') {
        return true;
    }

    $stmt = $pdo->prepare("SELECT id FROM group_members WHERE group_id = ? AND user_id = ? AND status = 'active' LIMIT 1");
    $stmt->execute([$groupId, $user['id']]);

    return (bool) $stmt->fetch();
}

function chatCanOpenPersonal(PDO $pdo, int $chatId, array $user): bool
{
    $stmt = $pdo->prepare("SELECT admin_id, employee_id FROM personal_chats WHERE id = ? AND status = 'active' LIMIT 1");
    $stmt->execute([$chatId]);
    $chat = $stmt->fetch();

    if (!$chat) {
        return false;
    }

    return $user['role'] === 'admin'
        ? true
        : (int) $chat['employee_id'] === $user['id'];
}

function chatUploadFile(): array
{
    if (empty($_FILES['file']) || ($_FILES['file']['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_NO_FILE) {
        return [null, null, null, null];
    }

    $file = $_FILES['file'];
    if (($file['error'] ?? UPLOAD_ERR_OK) !== UPLOAD_ERR_OK) {
        throw new RuntimeException('File upload failed.');
    }

    if ((int) $file['size'] > 10 * 1024 * 1024) {
        throw new RuntimeException('File must be 10 MB or smaller.');
    }

    $dir = __DIR__ . DIRECTORY_SEPARATOR . 'uploads' . DIRECTORY_SEPARATOR . 'chat_files';
    if (!is_dir($dir) && !mkdir($dir, 0775, true) && !is_dir($dir)) {
        throw new RuntimeException('Unable to prepare chat upload folder.');
    }

    $original = basename((string) $file['name']);
    $extension = strtolower(pathinfo($original, PATHINFO_EXTENSION));
    $safeName = bin2hex(random_bytes(16)) . ($extension !== '' ? '.' . $extension : '');
    $target = $dir . DIRECTORY_SEPARATOR . $safeName;

    if (!move_uploaded_file((string) $file['tmp_name'], $target)) {
        throw new RuntimeException('Unable to save uploaded file.');
    }

    return ['uploads/chat_files/' . $safeName, $original, (string) ($file['type'] ?? 'application/octet-stream'), (int) $file['size']];
}

function chatMessageRow(PDO $pdo, string $type, int $messageId): array
{
    if ($type === 'group') {
        $stmt = $pdo->prepare("
            SELECT gm.*, p.name AS sender_name, p.profile_photo
            FROM group_messages gm
            INNER JOIN person p ON p.id = gm.sender_id
            WHERE gm.id = ?
        ");
    } else {
        $stmt = $pdo->prepare("
            SELECT pm.*, p.name AS sender_name, p.profile_photo
            FROM personal_messages pm
            INNER JOIN person p ON p.id = pm.sender_id
            WHERE pm.id = ?
        ");
    }
    $stmt->execute([$messageId]);
    $row = $stmt->fetch();

    if (!$row) {
        return [];
    }

    $row['sender_avatar'] = profilePhotoSrc($row['profile_photo'] ?? null);
    unset($row['profile_photo']);

    return $row;
}

$user = chatCurrentUser($pdo);
$action = (string) ($_GET['action'] ?? $_POST['action'] ?? 'bootstrap');

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $csrf = (string) ($_POST['csrf_token'] ?? $_SERVER['HTTP_X_CSRF_TOKEN'] ?? '');
    if (!hash_equals((string) ($_SESSION['csrf_token'] ?? ''), $csrf)) {
        chatFail('Security token expired. Refresh and try again.', 403);
    }
}

try {
    if ($action === 'bootstrap') {
        syncMissingProjectChatGroups($pdo);

        if ($user['role'] === 'employee') {
            $adminIds = chatAdminIds($pdo);
            if (!empty($adminIds)) {
                $stmt = $pdo->prepare("
                    INSERT INTO personal_chats (admin_id, employee_id, updated_at)
                    VALUES (?, ?, NOW())
                    ON DUPLICATE KEY UPDATE status = 'active', updated_at = updated_at
                ");
                $stmt->execute([(int) $adminIds[0], $user['id']]);
            }
        }

        $groupSql = $user['role'] === 'admin'
            ? "
                SELECT cg.id, cg.group_name, cg.project_id, p.status AS project_status,
                    (SELECT COUNT(*) FROM group_messages gm WHERE gm.group_id = cg.id AND gm.deleted_at IS NULL AND NOT EXISTS (SELECT 1 FROM chat_message_deletions cmd WHERE cmd.message_type = 'group' AND cmd.message_id = gm.id AND cmd.user_id = {$user['id']})) AS message_count,
                    (SELECT COUNT(*) FROM group_messages gm WHERE gm.group_id = cg.id AND gm.deleted_at IS NULL AND gm.id > COALESCE(gmbr.last_seen_message_id, 0) AND NOT EXISTS (SELECT 1 FROM chat_message_deletions cmd WHERE cmd.message_type = 'group' AND cmd.message_id = gm.id AND cmd.user_id = {$user['id']})) AS unread_count,
                    (SELECT MAX(created_at) FROM group_messages gm WHERE gm.group_id = cg.id AND gm.deleted_at IS NULL AND NOT EXISTS (SELECT 1 FROM chat_message_deletions cmd WHERE cmd.message_type = 'group' AND cmd.message_id = gm.id AND cmd.user_id = {$user['id']})) AS last_message_at,
                    (SELECT COALESCE(NULLIF(gm.body, ''), gm.file_name, 'Attachment') FROM group_messages gm WHERE gm.group_id = cg.id AND gm.deleted_at IS NULL AND NOT EXISTS (SELECT 1 FROM chat_message_deletions cmd WHERE cmd.message_type = 'group' AND cmd.message_id = gm.id AND cmd.user_id = {$user['id']}) ORDER BY gm.created_at DESC, gm.id DESC LIMIT 1) AS last_message_preview
                FROM chat_groups cg
                INNER JOIN projects p ON p.id = cg.project_id
                LEFT JOIN group_members gmbr ON gmbr.group_id = cg.id AND gmbr.user_id = {$user['id']}
                WHERE cg.status = 'active'
                ORDER BY COALESCE(last_message_at, cg.created_at) DESC
            "
            : "
                SELECT cg.id, cg.group_name, cg.project_id, p.status AS project_status,
                    (SELECT COUNT(*) FROM group_messages gm WHERE gm.group_id = cg.id AND gm.deleted_at IS NULL AND NOT EXISTS (SELECT 1 FROM chat_message_deletions cmd WHERE cmd.message_type = 'group' AND cmd.message_id = gm.id AND cmd.user_id = {$user['id']})) AS message_count,
                    (SELECT COUNT(*) FROM group_messages gm WHERE gm.group_id = cg.id AND gm.deleted_at IS NULL AND gm.id > COALESCE(gmbr.last_seen_message_id, 0) AND NOT EXISTS (SELECT 1 FROM chat_message_deletions cmd WHERE cmd.message_type = 'group' AND cmd.message_id = gm.id AND cmd.user_id = {$user['id']})) AS unread_count,
                    (SELECT MAX(created_at) FROM group_messages gm WHERE gm.group_id = cg.id AND gm.deleted_at IS NULL AND NOT EXISTS (SELECT 1 FROM chat_message_deletions cmd WHERE cmd.message_type = 'group' AND cmd.message_id = gm.id AND cmd.user_id = {$user['id']})) AS last_message_at,
                    (SELECT COALESCE(NULLIF(gm.body, ''), gm.file_name, 'Attachment') FROM group_messages gm WHERE gm.group_id = cg.id AND gm.deleted_at IS NULL AND NOT EXISTS (SELECT 1 FROM chat_message_deletions cmd WHERE cmd.message_type = 'group' AND cmd.message_id = gm.id AND cmd.user_id = {$user['id']}) ORDER BY gm.created_at DESC, gm.id DESC LIMIT 1) AS last_message_preview
                FROM group_members gmbr
                INNER JOIN chat_groups cg ON cg.id = gmbr.group_id
                INNER JOIN projects p ON p.id = cg.project_id
                WHERE gmbr.user_id = {$user['id']}
                  AND gmbr.status = 'active'
                  AND cg.status = 'active'
                ORDER BY COALESCE(last_message_at, cg.created_at) DESC
            ";
        $groups = $pdo->query($groupSql)->fetchAll();

        $personalStmt = $user['role'] === 'admin'
            ? $pdo->prepare("
                SELECT pc.id, pc.employee_id, e.name, e.user_id AS employee_code, p.profile_photo,
                    (SELECT COUNT(*) FROM personal_messages pm WHERE pm.chat_id = pc.id AND pm.deleted_at IS NULL AND pm.sender_id <> ? AND pm.seen_at IS NULL AND NOT EXISTS (SELECT 1 FROM chat_message_deletions cmd WHERE cmd.message_type = 'personal' AND cmd.message_id = pm.id AND cmd.user_id = {$user['id']})) AS unread_count,
                    (SELECT MAX(created_at) FROM personal_messages pm WHERE pm.chat_id = pc.id AND pm.deleted_at IS NULL AND NOT EXISTS (SELECT 1 FROM chat_message_deletions cmd WHERE cmd.message_type = 'personal' AND cmd.message_id = pm.id AND cmd.user_id = {$user['id']})) AS last_message_at,
                    (SELECT COALESCE(NULLIF(pm.body, ''), pm.file_name, 'Attachment') FROM personal_messages pm WHERE pm.chat_id = pc.id AND pm.deleted_at IS NULL AND NOT EXISTS (SELECT 1 FROM chat_message_deletions cmd WHERE cmd.message_type = 'personal' AND cmd.message_id = pm.id AND cmd.user_id = {$user['id']}) ORDER BY pm.created_at DESC, pm.id DESC LIMIT 1) AS last_message_preview
                FROM personal_chats pc
                INNER JOIN employee_people e ON e.id = pc.employee_id
                INNER JOIN person p ON p.id = e.id
                WHERE pc.status = 'active'
                ORDER BY COALESCE(last_message_at, pc.created_at) DESC
            ")
            : $pdo->prepare("
                SELECT pc.id, pc.admin_id, ap.full_name AS name, ap.username AS employee_code, p.profile_photo,
                    (SELECT COUNT(*) FROM personal_messages pm WHERE pm.chat_id = pc.id AND pm.deleted_at IS NULL AND pm.sender_id <> ? AND pm.seen_at IS NULL AND NOT EXISTS (SELECT 1 FROM chat_message_deletions cmd WHERE cmd.message_type = 'personal' AND cmd.message_id = pm.id AND cmd.user_id = {$user['id']})) AS unread_count,
                    (SELECT MAX(created_at) FROM personal_messages pm WHERE pm.chat_id = pc.id AND pm.deleted_at IS NULL AND NOT EXISTS (SELECT 1 FROM chat_message_deletions cmd WHERE cmd.message_type = 'personal' AND cmd.message_id = pm.id AND cmd.user_id = {$user['id']})) AS last_message_at,
                    (SELECT COALESCE(NULLIF(pm.body, ''), pm.file_name, 'Attachment') FROM personal_messages pm WHERE pm.chat_id = pc.id AND pm.deleted_at IS NULL AND NOT EXISTS (SELECT 1 FROM chat_message_deletions cmd WHERE cmd.message_type = 'personal' AND cmd.message_id = pm.id AND cmd.user_id = {$user['id']}) ORDER BY pm.created_at DESC, pm.id DESC LIMIT 1) AS last_message_preview
                FROM personal_chats pc
                INNER JOIN admin_people ap ON ap.id = pc.admin_id
                INNER JOIN person p ON p.id = ap.id
                WHERE pc.employee_id = ?
                ORDER BY COALESCE(last_message_at, pc.created_at) DESC
            ");
        $personalStmt->execute($user['role'] === 'admin' ? [$user['id']] : [$user['id'], $user['id']]);
        $personalChats = array_map(static function (array $chat): array {
            $chat['avatar'] = profilePhotoSrc($chat['profile_photo'] ?? null);
            unset($chat['profile_photo']);
            return $chat;
        }, $personalStmt->fetchAll());

        $employees = [];
        if ($user['role'] === 'admin') {
            $employees = $pdo->query("
                SELECT e.id, e.name, e.user_id, p.profile_photo
                FROM employee_people e
                INNER JOIN person p ON p.id = e.id
                ORDER BY e.name ASC
            ")->fetchAll();
            foreach ($employees as &$employee) {
                $employee['avatar'] = profilePhotoSrc($employee['profile_photo'] ?? null);
                unset($employee['profile_photo']);
            }
            unset($employee);
        }

        chatJson([
            'ok' => true,
            'user' => $user,
            'groups' => $groups,
            'personal_chats' => $personalChats,
            'employees' => $employees,
        ]);
    }

    if ($action === 'realtime_token') {
        $token = bin2hex(random_bytes(32));
        $stmt = $pdo->prepare("
            INSERT INTO chat_realtime_sessions (token_hash, user_id, role, expires_at)
            VALUES (?, ?, ?, DATE_ADD(NOW(), INTERVAL 12 HOUR))
        ");
        $stmt->execute([hash('sha256', $token), $user['id'], $user['role']]);
        chatJson(['ok' => true, 'token' => $token]);
    }

    if ($action === 'messages') {
        $type = (string) ($_GET['type'] ?? '');
        $id = (int) ($_GET['id'] ?? 0);
        $q = trim((string) ($_GET['q'] ?? ''));

        if ($type === 'group') {
            if (!chatCanOpenGroup($pdo, $id, $user)) {
                chatFail('You cannot access this project group.', 403);
            }
            $search = $q !== '' ? 'AND gm.body LIKE ?' : '';
            $stmt = $pdo->prepare("
                SELECT gm.*, p.name AS sender_name, p.profile_photo
                FROM group_messages gm
                INNER JOIN person p ON p.id = gm.sender_id
                LEFT JOIN chat_message_deletions cmd
                    ON cmd.message_type = 'group'
                   AND cmd.message_id = gm.id
                   AND cmd.user_id = ?
                WHERE gm.group_id = ?
                  AND gm.deleted_at IS NULL
                  AND cmd.id IS NULL
                  {$search}
                ORDER BY gm.created_at ASC, gm.id ASC
                LIMIT 200
            ");
            $params = [$user['id'], $id];
            if ($q !== '') {
                $params[] = '%' . $q . '%';
            }
        } elseif ($type === 'personal') {
            if (!chatCanOpenPersonal($pdo, $id, $user)) {
                chatFail('You cannot access this personal chat.', 403);
            }
            $search = $q !== '' ? 'AND pm.body LIKE ?' : '';
            $stmt = $pdo->prepare("
                SELECT pm.*, p.name AS sender_name, p.profile_photo
                FROM personal_messages pm
                INNER JOIN person p ON p.id = pm.sender_id
                LEFT JOIN chat_message_deletions cmd
                    ON cmd.message_type = 'personal'
                   AND cmd.message_id = pm.id
                   AND cmd.user_id = ?
                WHERE pm.chat_id = ?
                  AND pm.deleted_at IS NULL
                  AND cmd.id IS NULL
                  {$search}
                ORDER BY pm.created_at ASC, pm.id ASC
                LIMIT 200
            ");
            $params = [$user['id'], $id];
            if ($q !== '') {
                $params[] = '%' . $q . '%';
            }
        } else {
            chatFail('Choose a valid chat type.');
        }

        $stmt->execute($params);
        $messages = $stmt->fetchAll();
        foreach ($messages as &$message) {
            $message['sender_avatar'] = profilePhotoSrc($message['profile_photo'] ?? null);
            unset($message['profile_photo']);
        }
        unset($message);

        chatJson(['ok' => true, 'messages' => $messages]);
    }

    if ($action === 'send') {
        $type = (string) ($_POST['type'] ?? '');
        $id = (int) ($_POST['id'] ?? 0);
        $body = trim((string) ($_POST['body'] ?? ''));
        $parentId = (int) ($_POST['parent_message_id'] ?? 0) ?: null;
        [$filePath, $fileName, $fileMime, $fileSize] = chatUploadFile();

        if ($body === '' && $filePath === null) {
            chatFail('Write a message or attach a file.');
        }

        $pdo->beginTransaction();

        if ($type === 'group') {
            if (!chatCanOpenGroup($pdo, $id, $user)) {
                chatFail('You cannot send to this project group.', 403);
            }
            $stmt = $pdo->prepare("
                INSERT INTO group_messages (group_id, sender_id, parent_message_id, body, file_path, file_name, file_mime, file_size)
                VALUES (?, ?, ?, ?, ?, ?, ?, ?)
            ");
            $stmt->execute([$id, $user['id'], $parentId, $body !== '' ? $body : null, $filePath, $fileName, $fileMime, $fileSize]);
            $messageId = (int) $pdo->lastInsertId();

            $notifyStmt = $pdo->prepare("
                INSERT INTO notifications (user_id, actor_id, notification_type, group_message_id, body)
                SELECT user_id, ?, 'group_message', ?, ?
                FROM group_members
                WHERE group_id = ? AND user_id <> ? AND status = 'active'
            ");
            $notifyStmt->execute([$user['id'], $messageId, 'New project message', $id, $user['id']]);
        } elseif ($type === 'personal') {
            if (!chatCanOpenPersonal($pdo, $id, $user)) {
                chatFail('You cannot send to this personal chat.', 403);
            }
            $stmt = $pdo->prepare("
                INSERT INTO personal_messages (chat_id, sender_id, parent_message_id, body, file_path, file_name, file_mime, file_size)
                VALUES (?, ?, ?, ?, ?, ?, ?, ?)
            ");
            $stmt->execute([$id, $user['id'], $parentId, $body !== '' ? $body : null, $filePath, $fileName, $fileMime, $fileSize]);
            $messageId = (int) $pdo->lastInsertId();

            $chatStmt = $pdo->prepare("SELECT admin_id, employee_id FROM personal_chats WHERE id = ? LIMIT 1");
            $chatStmt->execute([$id]);
            $chat = $chatStmt->fetch();
            $recipientId = $user['role'] === 'admin'
                ? (int) $chat['employee_id']
                : (int) $chat['admin_id'];
            $notifyStmt = $pdo->prepare("
                INSERT INTO notifications (user_id, actor_id, notification_type, personal_message_id, body)
                VALUES (?, ?, 'personal_message', ?, ?)
            ");
            $notifyStmt->execute([$recipientId, $user['id'], $messageId, 'New personal message']);
        } else {
            chatFail('Choose a valid chat type.');
        }

        $pdo->commit();
        chatJson(['ok' => true, 'message' => chatMessageRow($pdo, $type, $messageId)]);
    }

    if ($action === 'seen') {
        $type = (string) ($_POST['type'] ?? '');
        $id = (int) ($_POST['id'] ?? 0);
        $lastMessageId = (int) ($_POST['last_message_id'] ?? 0);

        if ($type === 'group') {
            if (!chatCanOpenGroup($pdo, $id, $user)) {
                chatFail('Forbidden.', 403);
            }
            $stmt = $pdo->prepare("
                UPDATE group_members
                SET last_seen_message_id = GREATEST(COALESCE(last_seen_message_id, 0), ?)
                WHERE group_id = ? AND user_id = ?
            ");
            $stmt->execute([$lastMessageId, $id, $user['id']]);
        } elseif ($type === 'personal') {
            if (!chatCanOpenPersonal($pdo, $id, $user)) {
                chatFail('Forbidden.', 403);
            }
            $stmt = $pdo->prepare("UPDATE personal_messages SET seen_at = COALESCE(seen_at, NOW()) WHERE chat_id = ? AND sender_id <> ?");
            $stmt->execute([$id, $user['id']]);
        }

        chatJson(['ok' => true]);
    }

    if ($action === 'pin') {
        $type = (string) ($_POST['type'] ?? '');
        $messageId = (int) ($_POST['message_id'] ?? 0);
        $pinned = (int) ($_POST['pinned'] ?? 1) === 1;

        if ($user['role'] !== 'admin') {
            chatFail('Only admins can pin messages.', 403);
        }

        if ($type === 'group') {
            $stmt = $pdo->prepare("UPDATE group_messages SET is_pinned = ?, pinned_by = ?, pinned_at = IF(? = 1, NOW(), NULL) WHERE id = ?");
        } elseif ($type === 'personal') {
            $stmt = $pdo->prepare("UPDATE personal_messages SET is_pinned = ?, pinned_by = ?, pinned_at = IF(? = 1, NOW(), NULL) WHERE id = ?");
        } else {
            chatFail('Choose a valid chat type.');
        }
        $stmt->execute([$pinned ? 1 : 0, $user['id'], $pinned ? 1 : 0, $messageId]);
        chatJson(['ok' => true]);
    }

    if ($action === 'delete_message') {
        $type = (string) ($_POST['type'] ?? '');
        $messageId = (int) ($_POST['message_id'] ?? 0);
        $scope = (string) ($_POST['scope'] ?? 'me');

        if (!in_array($type, ['group', 'personal'], true) || $messageId <= 0) {
            chatFail('Choose a valid message.');
        }

        if ($type === 'group') {
            $stmt = $pdo->prepare("SELECT group_id, sender_id FROM group_messages WHERE id = ? AND deleted_at IS NULL LIMIT 1");
            $stmt->execute([$messageId]);
            $message = $stmt->fetch();
            if (!$message || !chatCanOpenGroup($pdo, (int) $message['group_id'], $user)) {
                chatFail('Message not found.', 404);
            }
            $roomPayload = ['room' => 'group:' . (int) $message['group_id']];
        } else {
            $stmt = $pdo->prepare("SELECT chat_id, sender_id FROM personal_messages WHERE id = ? AND deleted_at IS NULL LIMIT 1");
            $stmt->execute([$messageId]);
            $message = $stmt->fetch();
            if (!$message || !chatCanOpenPersonal($pdo, (int) $message['chat_id'], $user)) {
                chatFail('Message not found.', 404);
            }
            $roomPayload = ['room' => 'personal:' . (int) $message['chat_id']];
        }

        if ($scope === 'everyone') {
            if ((int) $message['sender_id'] !== (int) $user['id'] && $user['role'] !== 'admin') {
                chatFail('Only admins or the message sender can delete for everyone.', 403);
            }
            $table = $type === 'group' ? 'group_messages' : 'personal_messages';
            $stmt = $pdo->prepare("UPDATE {$table} SET body = NULL, file_path = NULL, file_name = NULL, file_mime = NULL, file_size = NULL, deleted_at = NOW() WHERE id = ?");
            $stmt->execute([$messageId]);
            chatJson(['ok' => true] + $roomPayload);
        }

        $stmt = $pdo->prepare("
            INSERT INTO chat_message_deletions (message_type, message_id, user_id)
            VALUES (?, ?, ?)
            ON DUPLICATE KEY UPDATE deleted_at = NOW()
        ");
        $stmt->execute([$type, $messageId, $user['id']]);
        chatJson(['ok' => true] + $roomPayload);
    }

    if ($action === 'clear_chat') {
        $type = (string) ($_POST['type'] ?? '');
        $id = (int) ($_POST['id'] ?? 0);
        $scope = (string) ($_POST['scope'] ?? 'me');

        if ($type === 'group') {
            if (!chatCanOpenGroup($pdo, $id, $user)) {
                chatFail('Forbidden.', 403);
            }
            if ($scope === 'everyone') {
                if ($user['role'] !== 'admin') {
                    chatFail('Only admins can clear a group for everyone.', 403);
                }
                $stmt = $pdo->prepare("UPDATE group_messages SET body = NULL, file_path = NULL, file_name = NULL, file_mime = NULL, file_size = NULL, deleted_at = NOW() WHERE group_id = ? AND deleted_at IS NULL");
                $stmt->execute([$id]);
            } else {
                $stmt = $pdo->prepare("
                    INSERT INTO chat_message_deletions (message_type, message_id, user_id)
                    SELECT 'group', gm.id, ?
                    FROM group_messages gm
                    LEFT JOIN chat_message_deletions cmd
                        ON cmd.message_type = 'group'
                       AND cmd.message_id = gm.id
                       AND cmd.user_id = ?
                    WHERE gm.group_id = ?
                      AND gm.deleted_at IS NULL
                      AND cmd.id IS NULL
                ");
                $stmt->execute([$user['id'], $user['id'], $id]);
            }
            chatJson(['ok' => true, 'room' => 'group:' . $id]);
        }

        if ($type === 'personal') {
            if (!chatCanOpenPersonal($pdo, $id, $user)) {
                chatFail('Forbidden.', 403);
            }
            if ($scope === 'everyone') {
                if ($user['role'] !== 'admin') {
                    chatFail('Only admins can clear personal chats for everyone.', 403);
                }
                $stmt = $pdo->prepare("UPDATE personal_messages SET body = NULL, file_path = NULL, file_name = NULL, file_mime = NULL, file_size = NULL, deleted_at = NOW() WHERE chat_id = ? AND deleted_at IS NULL");
                $stmt->execute([$id]);
            } else {
                $stmt = $pdo->prepare("
                    INSERT INTO chat_message_deletions (message_type, message_id, user_id)
                    SELECT 'personal', pm.id, ?
                    FROM personal_messages pm
                    LEFT JOIN chat_message_deletions cmd
                        ON cmd.message_type = 'personal'
                       AND cmd.message_id = pm.id
                       AND cmd.user_id = ?
                    WHERE pm.chat_id = ?
                      AND pm.deleted_at IS NULL
                      AND cmd.id IS NULL
                ");
                $stmt->execute([$user['id'], $user['id'], $id]);
            }
            chatJson(['ok' => true, 'room' => 'personal:' . $id]);
        }

        chatFail('Choose a valid chat.');
    }

    if ($action === 'create_personal') {
        if ($user['role'] !== 'admin') {
            chatFail('Employees can only message the admin from existing admin chats.', 403);
        }
        $employeeId = (int) ($_POST['employee_id'] ?? 0);
        $checkStmt = $pdo->prepare("SELECT id FROM employee_people WHERE id = ? LIMIT 1");
        $checkStmt->execute([$employeeId]);
        if (!$checkStmt->fetch()) {
            chatFail('Choose a valid employee.');
        }

        $stmt = $pdo->prepare("
            INSERT INTO personal_chats (admin_id, employee_id, updated_at)
            VALUES (?, ?, NOW())
            ON DUPLICATE KEY UPDATE status = 'active', updated_at = NOW()
        ");
        $stmt->execute([$user['id'], $employeeId]);
        $idStmt = $pdo->prepare("SELECT id FROM personal_chats WHERE admin_id = ? AND employee_id = ? LIMIT 1");
        $idStmt->execute([$user['id'], $employeeId]);
        chatJson(['ok' => true, 'chat_id' => (int) $idStmt->fetchColumn()]);
    }

    if ($action === 'members') {
        if ($user['role'] !== 'admin') {
            chatFail('Only admins can manage members.', 403);
        }
        $groupId = (int) ($_GET['group_id'] ?? 0);
        $stmt = $pdo->prepare("
            SELECT
                gm.user_id,
                gm.member_role,
                gm.status,
                p.name,
                p.profile_photo,
                ep.user_id AS employee_code,
                cg.group_name,
                pr.project_name,
                CASE
                    WHEN gm.member_role = 'admin' THEN 'Project admin'
                    WHEN role_map.project_roles IS NOT NULL AND role_map.project_roles <> '' THEN role_map.project_roles
                    ELSE 'Assigned member'
                END AS project_role
            FROM group_members gm
            INNER JOIN chat_groups cg ON cg.id = gm.group_id
            INNER JOIN projects pr ON pr.id = cg.project_id
            INNER JOIN person p ON p.id = gm.user_id
            LEFT JOIN employee_profile ep ON ep.person_id = p.id
            LEFT JOIN (
                SELECT
                    spc.project_id,
                    splm.employee_id,
                    GROUP_CONCAT(
                        DISTINCT spcl.level_name
                        ORDER BY spcl.sort_order ASC, spcl.level_name ASC
                        SEPARATOR ', '
                    ) AS project_roles
                FROM sprint_project_level_members splm
                INNER JOIN sprint_project_config_levels spcl ON spcl.id = splm.config_level_id
                INNER JOIN sprint_project_configs spc ON spc.id = spcl.config_id
                LEFT JOIN project_modules pm ON pm.id = spc.project_module_id
                WHERE splm.status = 'active'
                  AND spcl.status = 'active'
                  AND spc.status = 'active'
                GROUP BY spc.project_id, splm.employee_id
            ) role_map ON role_map.project_id = pr.id AND role_map.employee_id = gm.user_id
            WHERE gm.group_id = ?
            ORDER BY gm.member_role ASC, p.name ASC
        ");
        $stmt->execute([$groupId]);
        $members = $stmt->fetchAll();
        foreach ($members as &$member) {
            $member['avatar'] = profilePhotoSrc($member['profile_photo'] ?? null);
            unset($member['profile_photo']);
        }
        unset($member);
        chatJson(['ok' => true, 'members' => $members]);
    }

    chatFail('Unknown chat action.', 404);
} catch (Throwable $e) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    chatFail($e->getMessage(), 500);
}
