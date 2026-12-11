<?php

function chatColumnExists(PDO $pdo, string $tableName, string $columnName): bool
{
    $stmt = $pdo->prepare("
        SELECT COLUMN_NAME
        FROM information_schema.COLUMNS
        WHERE TABLE_SCHEMA = DATABASE()
          AND TABLE_NAME = ?
          AND COLUMN_NAME = ?
        LIMIT 1
    ");
    $stmt->execute([$tableName, $columnName]);

    return (bool) $stmt->fetch();
}

function chatRelationType(PDO $pdo, string $tableName): ?string
{
    $stmt = $pdo->prepare("
        SELECT TABLE_TYPE
        FROM information_schema.TABLES
        WHERE TABLE_SCHEMA = DATABASE()
          AND TABLE_NAME = ?
        LIMIT 1
    ");
    $stmt->execute([$tableName]);
    $tableType = $stmt->fetchColumn();

    return is_string($tableType) ? $tableType : null;
}

function chatIndexExists(PDO $pdo, string $tableName, string $indexName): bool
{
    $stmt = $pdo->prepare("
        SELECT INDEX_NAME
        FROM information_schema.STATISTICS
        WHERE TABLE_SCHEMA = DATABASE()
          AND TABLE_NAME = ?
          AND INDEX_NAME = ?
        LIMIT 1
    ");
    $stmt->execute([$tableName, $indexName]);

    return (bool) $stmt->fetch();
}

function chatForeignKeyExists(PDO $pdo, string $tableName, string $constraintName): bool
{
    $stmt = $pdo->prepare("
        SELECT CONSTRAINT_NAME
        FROM information_schema.TABLE_CONSTRAINTS
        WHERE TABLE_SCHEMA = DATABASE()
          AND TABLE_NAME = ?
          AND CONSTRAINT_NAME = ?
          AND CONSTRAINT_TYPE = 'FOREIGN KEY'
        LIMIT 1
    ");
    $stmt->execute([$tableName, $constraintName]);

    return (bool) $stmt->fetch();
}

function chatQuoteIdentifier(string $identifier): string
{
    return '`' . str_replace('`', '``', $identifier) . '`';
}

function chatEnsureAutoIncrementPrimaryKey(PDO $pdo, string $tableName, string $columnName = 'id'): void
{
    if (chatRelationType($pdo, $tableName) !== 'BASE TABLE' || !chatColumnExists($pdo, $tableName, $columnName)) {
        return;
    }

    $quotedTable = chatQuoteIdentifier($tableName);
    $quotedColumn = chatQuoteIdentifier($columnName);

    if (!chatIndexExists($pdo, $tableName, 'PRIMARY')) {
        $pdo->exec("ALTER TABLE {$quotedTable} ADD PRIMARY KEY ({$quotedColumn})");
    }

    $pdo->exec("ALTER TABLE {$quotedTable} MODIFY {$quotedColumn} INT NOT NULL AUTO_INCREMENT");
}

function ensureChatUsersCompatibilityObject(PDO $pdo): void
{
    $relationType = chatRelationType($pdo, 'users');

    if ($relationType === 'VIEW') {
        $pdo->exec("DROP VIEW IF EXISTS users");
    }

    $pdo->exec("
        CREATE TABLE IF NOT EXISTS users (
            id INT UNSIGNED NOT NULL PRIMARY KEY,
            name VARCHAR(150) NULL,
            email VARCHAR(150) NULL,
            phone VARCHAR(30) NULL,
            profile_photo VARCHAR(255) NULL,
            status VARCHAR(30) NOT NULL DEFAULT 'active',
            created_at DATETIME NULL,
            KEY idx_users_email (email)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
    ");

    $pdo->exec("TRUNCATE TABLE users");
    $pdo->exec("
        INSERT INTO users (id, name, email, phone, profile_photo, status, created_at)
        SELECT
            p.id,
            p.name,
            p.email,
            p.phone,
            p.profile_photo,
            p.status,
            p.created_at
        FROM person p
    ");
}

function ensureImportedChatDumpIndexes(PDO $pdo): void
{
    foreach ([
        'chat_groups',
        'group_members',
        'group_messages',
        'personal_chats',
        'personal_messages',
        'notifications',
        'chat_message_deletions',
    ] as $tableName) {
        chatEnsureAutoIncrementPrimaryKey($pdo, $tableName);
    }

    if (chatRelationType($pdo, 'chat_realtime_sessions') === 'BASE TABLE'
        && !chatIndexExists($pdo, 'chat_realtime_sessions', 'PRIMARY')) {
        $pdo->exec("ALTER TABLE chat_realtime_sessions ADD PRIMARY KEY (token_hash)");
    }

    $indexes = [
        ['chat_groups', 'uq_chat_groups_project', 'UNIQUE KEY uq_chat_groups_project (project_id)'],
        ['chat_groups', 'idx_chat_groups_status', 'KEY idx_chat_groups_status (status)'],
        ['group_members', 'uq_group_members_user', 'UNIQUE KEY uq_group_members_user (group_id, user_id)'],
        ['group_members', 'idx_group_members_user', 'KEY idx_group_members_user (user_id, status)'],
        ['group_messages', 'idx_group_messages_group_created', 'KEY idx_group_messages_group_created (group_id, created_at, id)'],
        ['group_messages', 'idx_group_messages_sender', 'KEY idx_group_messages_sender (sender_id)'],
        ['group_messages', 'idx_group_messages_parent', 'KEY idx_group_messages_parent (parent_message_id)'],
        ['personal_chats', 'uq_personal_chats_pair', 'UNIQUE KEY uq_personal_chats_pair (admin_id, employee_id)'],
        ['personal_chats', 'idx_personal_chats_employee', 'KEY idx_personal_chats_employee (employee_id, status)'],
        ['personal_messages', 'idx_personal_messages_chat_created', 'KEY idx_personal_messages_chat_created (chat_id, created_at, id)'],
        ['personal_messages', 'idx_personal_messages_sender', 'KEY idx_personal_messages_sender (sender_id)'],
        ['personal_messages', 'idx_personal_messages_parent', 'KEY idx_personal_messages_parent (parent_message_id)'],
        ['notifications', 'idx_notifications_user_read', 'KEY idx_notifications_user_read (user_id, read_at, created_at)'],
        ['chat_message_deletions', 'uq_chat_message_deletions_user', 'UNIQUE KEY uq_chat_message_deletions_user (message_type, message_id, user_id)'],
        ['chat_message_deletions', 'idx_chat_message_deletions_user', 'KEY idx_chat_message_deletions_user (user_id, message_type)'],
        ['chat_realtime_sessions', 'idx_chat_realtime_sessions_user', 'KEY idx_chat_realtime_sessions_user (user_id)'],
    ];

    foreach ($indexes as [$tableName, $indexName, $definition]) {
        if (chatRelationType($pdo, $tableName) === 'BASE TABLE' && !chatIndexExists($pdo, $tableName, $indexName)) {
            $pdo->exec("ALTER TABLE " . chatQuoteIdentifier($tableName) . " ADD {$definition}");
        }
    }
}

function ensureChatTables(PDO $pdo): void
{
    ensureChatUsersCompatibilityObject($pdo);

    $pdo->exec("
        CREATE TABLE IF NOT EXISTS chat_groups (
            id INT AUTO_INCREMENT PRIMARY KEY,
            project_id INT NOT NULL,
            group_name VARCHAR(150) NOT NULL,
            created_by INT UNSIGNED NULL,
            status ENUM('active', 'archived') NOT NULL DEFAULT 'active',
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            updated_at DATETIME NULL,
            UNIQUE KEY uq_chat_groups_project (project_id),
            KEY idx_chat_groups_status (status),
            CONSTRAINT fk_chat_groups_project
                FOREIGN KEY (project_id) REFERENCES projects(id)
                ON DELETE CASCADE,
            CONSTRAINT fk_chat_groups_created_by
                FOREIGN KEY (created_by) REFERENCES person(id)
                ON DELETE SET NULL
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
    ");

    $pdo->exec("
        CREATE TABLE IF NOT EXISTS group_members (
            id INT AUTO_INCREMENT PRIMARY KEY,
            group_id INT NOT NULL,
            user_id INT UNSIGNED NOT NULL,
            member_role ENUM('admin', 'member') NOT NULL DEFAULT 'member',
            last_seen_message_id INT NULL,
            muted_until DATETIME NULL,
            joined_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            removed_at DATETIME NULL,
            status ENUM('active', 'removed') NOT NULL DEFAULT 'active',
            UNIQUE KEY uq_group_members_user (group_id, user_id),
            KEY idx_group_members_user (user_id, status),
            CONSTRAINT fk_group_members_group
                FOREIGN KEY (group_id) REFERENCES chat_groups(id)
                ON DELETE CASCADE,
            CONSTRAINT fk_group_members_user
                FOREIGN KEY (user_id) REFERENCES person(id)
                ON DELETE CASCADE
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
    ");

    $pdo->exec("
        CREATE TABLE IF NOT EXISTS group_messages (
            id INT AUTO_INCREMENT PRIMARY KEY,
            group_id INT NOT NULL,
            sender_id INT UNSIGNED NOT NULL,
            parent_message_id INT NULL,
            body TEXT NULL,
            file_path VARCHAR(255) NULL,
            file_name VARCHAR(180) NULL,
            file_mime VARCHAR(120) NULL,
            file_size INT UNSIGNED NULL,
            is_pinned TINYINT(1) NOT NULL DEFAULT 0,
            pinned_by INT UNSIGNED NULL,
            pinned_at DATETIME NULL,
            edited_at DATETIME NULL,
            deleted_at DATETIME NULL,
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            KEY idx_group_messages_group_created (group_id, created_at, id),
            KEY idx_group_messages_sender (sender_id),
            KEY idx_group_messages_parent (parent_message_id),
            FULLTEXT KEY ft_group_messages_body (body),
            CONSTRAINT fk_group_messages_group
                FOREIGN KEY (group_id) REFERENCES chat_groups(id)
                ON DELETE CASCADE,
            CONSTRAINT fk_group_messages_sender
                FOREIGN KEY (sender_id) REFERENCES person(id)
                ON DELETE CASCADE,
            CONSTRAINT fk_group_messages_parent
                FOREIGN KEY (parent_message_id) REFERENCES group_messages(id)
                ON DELETE SET NULL,
            CONSTRAINT fk_group_messages_pinned_by
                FOREIGN KEY (pinned_by) REFERENCES person(id)
                ON DELETE SET NULL
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
    ");

    $pdo->exec("
        CREATE TABLE IF NOT EXISTS personal_chats (
            id INT AUTO_INCREMENT PRIMARY KEY,
            admin_id INT UNSIGNED NOT NULL,
            employee_id INT UNSIGNED NOT NULL,
            status ENUM('active', 'archived') NOT NULL DEFAULT 'active',
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            updated_at DATETIME NULL,
            UNIQUE KEY uq_personal_chats_pair (admin_id, employee_id),
            KEY idx_personal_chats_employee (employee_id, status),
            CONSTRAINT fk_personal_chats_admin
                FOREIGN KEY (admin_id) REFERENCES person(id)
                ON DELETE CASCADE,
            CONSTRAINT fk_personal_chats_employee
                FOREIGN KEY (employee_id) REFERENCES person(id)
                ON DELETE CASCADE
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
    ");

    $pdo->exec("
        CREATE TABLE IF NOT EXISTS personal_messages (
            id INT AUTO_INCREMENT PRIMARY KEY,
            chat_id INT NOT NULL,
            sender_id INT UNSIGNED NOT NULL,
            parent_message_id INT NULL,
            body TEXT NULL,
            file_path VARCHAR(255) NULL,
            file_name VARCHAR(180) NULL,
            file_mime VARCHAR(120) NULL,
            file_size INT UNSIGNED NULL,
            is_pinned TINYINT(1) NOT NULL DEFAULT 0,
            pinned_by INT UNSIGNED NULL,
            pinned_at DATETIME NULL,
            seen_at DATETIME NULL,
            edited_at DATETIME NULL,
            deleted_at DATETIME NULL,
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            KEY idx_personal_messages_chat_created (chat_id, created_at, id),
            KEY idx_personal_messages_sender (sender_id),
            FULLTEXT KEY ft_personal_messages_body (body),
            CONSTRAINT fk_personal_messages_chat
                FOREIGN KEY (chat_id) REFERENCES personal_chats(id)
                ON DELETE CASCADE,
            CONSTRAINT fk_personal_messages_sender
                FOREIGN KEY (sender_id) REFERENCES person(id)
                ON DELETE CASCADE,
            CONSTRAINT fk_personal_messages_parent
                FOREIGN KEY (parent_message_id) REFERENCES personal_messages(id)
                ON DELETE SET NULL,
            CONSTRAINT fk_personal_messages_pinned_by
                FOREIGN KEY (pinned_by) REFERENCES person(id)
                ON DELETE SET NULL
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
    ");

    $pdo->exec("
        CREATE TABLE IF NOT EXISTS notifications (
            id INT AUTO_INCREMENT PRIMARY KEY,
            user_id INT UNSIGNED NOT NULL,
            actor_id INT UNSIGNED NULL,
            notification_type ENUM('group_message', 'personal_message', 'member_added', 'pin') NOT NULL,
            group_message_id INT NULL,
            personal_message_id INT NULL,
            body VARCHAR(255) NOT NULL,
            read_at DATETIME NULL,
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            KEY idx_notifications_user_read (user_id, read_at, created_at),
            CONSTRAINT fk_notifications_user
                FOREIGN KEY (user_id) REFERENCES person(id)
                ON DELETE CASCADE,
            CONSTRAINT fk_notifications_actor
                FOREIGN KEY (actor_id) REFERENCES person(id)
                ON DELETE SET NULL,
            CONSTRAINT fk_notifications_group_message
                FOREIGN KEY (group_message_id) REFERENCES group_messages(id)
                ON DELETE CASCADE,
            CONSTRAINT fk_notifications_personal_message
                FOREIGN KEY (personal_message_id) REFERENCES personal_messages(id)
                ON DELETE CASCADE
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
    ");

    $pdo->exec("
        CREATE TABLE IF NOT EXISTS chat_message_deletions (
            id INT AUTO_INCREMENT PRIMARY KEY,
            message_type ENUM('group', 'personal') NOT NULL,
            message_id INT NOT NULL,
            user_id INT UNSIGNED NOT NULL,
            deleted_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            UNIQUE KEY uq_chat_message_deletions_user (message_type, message_id, user_id),
            KEY idx_chat_message_deletions_user (user_id, message_type),
            CONSTRAINT fk_chat_message_deletions_user
                FOREIGN KEY (user_id) REFERENCES person(id)
                ON DELETE CASCADE
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
    ");

    $pdo->exec("
        CREATE TABLE IF NOT EXISTS chat_realtime_sessions (
            token_hash CHAR(64) PRIMARY KEY,
            user_id INT UNSIGNED NOT NULL,
            role ENUM('admin', 'employee') NOT NULL,
            expires_at DATETIME NOT NULL,
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            KEY idx_chat_realtime_sessions_user (user_id),
            CONSTRAINT fk_chat_realtime_sessions_user
                FOREIGN KEY (user_id) REFERENCES person(id)
                ON DELETE CASCADE
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
    ");

    ensureImportedChatDumpIndexes($pdo);
}

function chatAdminIds(PDO $pdo): array
{
    return array_values(array_map('intval', $pdo->query("
        SELECT ap.id
        FROM admin_people ap
        INNER JOIN person_role pr ON pr.person_id = ap.id
        INNER JOIN role r ON r.id = pr.role_id
        WHERE r.role_name = 'Admin'
        ORDER BY ap.id ASC
    ")->fetchAll(PDO::FETCH_COLUMN)));
}

function syncProjectChatGroup(PDO $pdo, int $projectId): int
{
    $projectStmt = $pdo->prepare("SELECT id, project_name FROM projects WHERE id = ? LIMIT 1");
    $projectStmt->execute([$projectId]);
    $project = $projectStmt->fetch();

    if (!$project) {
        throw new RuntimeException('Project not found for chat sync.');
    }

    $adminIds = chatAdminIds($pdo);
    $createdBy = $adminIds[0] ?? null;

    $groupStmt = $pdo->prepare("
        INSERT INTO chat_groups (project_id, group_name, created_by, updated_at)
        VALUES (?, ?, ?, NOW())
        ON DUPLICATE KEY UPDATE
            group_name = VALUES(group_name),
            status = 'active',
            updated_at = NOW()
    ");
    $groupStmt->execute([$projectId, (string) $project['project_name'], $createdBy]);

    $idStmt = $pdo->prepare("SELECT id FROM chat_groups WHERE project_id = ? LIMIT 1");
    $idStmt->execute([$projectId]);
    $groupId = (int) $idStmt->fetchColumn();

    $memberStmt = $pdo->prepare("
        INSERT INTO group_members (group_id, user_id, member_role, removed_at, status)
        VALUES (?, ?, ?, NULL, 'active')
        ON DUPLICATE KEY UPDATE
            member_role = VALUES(member_role),
            removed_at = NULL,
            status = 'active'
    ");

    foreach ($adminIds as $adminId) {
        $memberStmt->execute([$groupId, $adminId, 'admin']);
    }

    $assignedStmt = $pdo->prepare("SELECT DISTINCT employee_id FROM assignments WHERE project_id = ?");
    $assignedStmt->execute([$projectId]);
    $assignedEmployeeIds = array_values(array_map('intval', $assignedStmt->fetchAll(PDO::FETCH_COLUMN)));

    foreach ($assignedEmployeeIds as $employeeId) {
        $memberStmt->execute([$groupId, $employeeId, 'member']);
    }

    $activeIds = array_merge($adminIds, $assignedEmployeeIds);
    if (!empty($activeIds)) {
        $placeholders = implode(',', array_fill(0, count($activeIds), '?'));
        $removeStmt = $pdo->prepare("
            UPDATE group_members
            SET status = 'removed', removed_at = NOW()
            WHERE group_id = ?
              AND member_role = 'member'
              AND user_id NOT IN ($placeholders)
        ");
        $removeStmt->execute(array_merge([$groupId], $activeIds));
    }

    return $groupId;
}

function syncAllProjectChatGroups(PDO $pdo): void
{
    $projectIds = $pdo->query("SELECT id FROM projects WHERE status <> 'unassigned'")->fetchAll(PDO::FETCH_COLUMN);

    foreach ($projectIds as $projectId) {
        syncProjectChatGroup($pdo, (int) $projectId);
    }
}

function syncMissingProjectChatGroups(PDO $pdo): void
{
    $projectIds = $pdo->query("
        SELECT p.id
        FROM projects p
        LEFT JOIN chat_groups cg ON cg.project_id = p.id
        WHERE p.status <> 'unassigned'
          AND cg.id IS NULL
    ")->fetchAll(PDO::FETCH_COLUMN);

    foreach ($projectIds as $projectId) {
        syncProjectChatGroup($pdo, (int) $projectId);
    }
}
