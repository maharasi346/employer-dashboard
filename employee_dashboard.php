<?php
require_once 'auth_guard.php';
require_once 'db.php';
require_once 'profile_photo.php';

if (($_SESSION['role'] ?? '') !== 'employee') {
    header('Location: login.php');
    exit();
}

if (empty($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}

function e(string $value): string
{
    return htmlspecialchars($value, ENT_QUOTES, 'UTF-8');
}

function initials(string $name): string
{
    $parts = preg_split('/\s+/u', trim($name)) ?: [];
    $parts = array_values(array_filter($parts, static fn(string $part): bool => $part !== ''));
    $letters = array_map(
        static fn(string $part): string => mb_substr($part, 0, 1),
        array_slice($parts, 0, 2)
    );

    return mb_strtoupper(implode('', $letters));
}

function normalizeName(string $value): string
{
    return preg_replace('/\s+/u', ' ', trim($value)) ?? trim($value);
}

function isValidName(string $value): bool
{
    return preg_match("/^[\p{L}][\p{L}\p{M}\s.'-]{1,99}$/u", $value) === 1;
}

function bloodGroupOptions(): array
{
    return ['A+', 'A-', 'B+', 'B-', 'AB+', 'AB-', 'O+', 'O-'];
}

function maritalStatusOptions(): array
{
    return ['Unmarried', 'Married', 'Divorced', 'Widowed'];
}

function normalizeMaritalStatus(string $value): string
{
    $value = trim($value);

    return strcasecmp($value, 'Single') === 0 ? 'Unmarried' : $value;
}

function isValidDateValue(string $value): bool
{
    $date = DateTime::createFromFormat('Y-m-d', $value);

    return $date instanceof DateTime && $date->format('Y-m-d') === $value;
}

function normalizeIndianMobile(string $value): ?string
{
    $digits = preg_replace('/\D+/', '', $value) ?? '';

    if (strlen($digits) === 12 && str_starts_with($digits, '91')) {
        $digits = substr($digits, 2);
    }

    return preg_match('/^[6-9]\d{9}$/', $digits) === 1 ? $digits : null;
}

function valueOrFallback(?string $value, string $fallback = 'Not added'): string
{
    $value = trim((string) $value);
    return $value === '' ? $fallback : $value;
}

function formatDateValue(?string $value): string
{
    if (!$value) {
        return 'Not added';
    }
    $timestamp = strtotime($value);
    return $timestamp ? date('d M Y', $timestamp) : $value;
}

function formatEmployeeCurrency($amount): string
{
    return 'Rs. ' . number_format((float) $amount, 2);
}

function ensureProjectAssignmentChatTable(PDO $pdo): void
{
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS project_assignment_chat (
            id INT AUTO_INCREMENT PRIMARY KEY,
            project_id INT NOT NULL,
            sender_id INT UNSIGNED NOT NULL,
            sender_role ENUM('admin', 'employee') NOT NULL,
            message TEXT NOT NULL,
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            INDEX idx_project_assignment_chat_project (project_id),
            INDEX idx_project_assignment_chat_sender (sender_id),
            CONSTRAINT fk_project_assignment_chat_project
                FOREIGN KEY (project_id) REFERENCES projects(id)
                ON DELETE CASCADE,
            CONSTRAINT fk_project_assignment_chat_sender
                FOREIGN KEY (sender_id) REFERENCES person(id)
                ON DELETE CASCADE
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
    ");

    $pdo->exec("
        CREATE TABLE IF NOT EXISTS personal_chat_messages (
            id INT AUTO_INCREMENT PRIMARY KEY,
            admin_id INT UNSIGNED NOT NULL,
            employee_id INT UNSIGNED NOT NULL,
            sender_id INT UNSIGNED NOT NULL,
            sender_role ENUM('admin', 'employee') NOT NULL,
            message TEXT NOT NULL,
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            INDEX idx_personal_chat_pair (admin_id, employee_id),
            INDEX idx_personal_chat_sender (sender_id),
            CONSTRAINT fk_personal_chat_admin
                FOREIGN KEY (admin_id) REFERENCES person(id)
                ON DELETE CASCADE,
            CONSTRAINT fk_personal_chat_employee
                FOREIGN KEY (employee_id) REFERENCES person(id)
                ON DELETE CASCADE,
            CONSTRAINT fk_personal_chat_sender
                FOREIGN KEY (sender_id) REFERENCES person(id)
                ON DELETE CASCADE
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
    ");
}

function employeeStatusLabel(string $status): string
{
    $status = trim($status);
    $statusLabels = [
        'Internship' => 'Internship',
        'Employee' => 'Employee',
        'Freelancer' => 'Freelancer',
        'Inactive' => 'Inactive',
    ];
    return $status === '' ? 'Employee' : ($statusLabels[$status] ?? $status);
}

$employeeId = (int) ($_SESSION['user_id'] ?? 0);
ensureProjectAssignmentChatTable($pdo);

$activeView = $_GET['view'] ?? 'dashboard';
$validViews = ['dashboard', 'projects', 'profile', 'report', 'chat'];
if (!in_array($activeView, $validViews, true)) {
    $activeView = 'dashboard';
}

$dashboardRange = $_GET['range'] ?? 'overall';
$validDashboardRanges = ['overall', 'weekly', 'monthly'];
if (!in_array($dashboardRange, $validDashboardRanges, true)) {
    $dashboardRange = 'overall';
}
$dashboardMonthParam = trim((string) ($_GET['month'] ?? ''));
$dashboardMonth = null;
if (preg_match('/^\d{4}-\d{2}$/', $dashboardMonthParam) === 1) {
    $parsedDashboardMonth = DateTimeImmutable::createFromFormat('!Y-m-d', $dashboardMonthParam . '-01');
    if ($parsedDashboardMonth instanceof DateTimeImmutable && $parsedDashboardMonth->format('Y-m') === $dashboardMonthParam) {
        $dashboardMonth = $parsedDashboardMonth;
    }
}
$dashboardMonthStart = ($dashboardMonth ?? new DateTimeImmutable('first day of this month'))->modify('first day of this month');
$dashboardMonthEnd = $dashboardMonthStart->modify('first day of next month');
$dashboardMonthValue = $dashboardMonthStart->format('Y-m');

$reportRange = $_GET['report_range'] ?? 'overall';
$validReportRanges = ['overall', 'weekly', 'monthly'];
if (!in_array($reportRange, $validReportRanges, true)) {
    $reportRange = 'overall';
}
$reportRangeOptions = [
    'overall' => ['label' => 'Overall', 'icon' => 'chart-column'],
    'weekly' => ['label' => 'Weekly', 'icon' => 'calendar-days'],
    'monthly' => ['label' => 'Monthly', 'icon' => 'calendar-range'],
];
$reportRangeTitle = (string) $reportRangeOptions[$reportRange]['label'];

$dashboardRangeOptions = [
    'overall' => ['label' => 'Overall', 'icon' => 'chart-column'],
    'weekly' => ['label' => 'Weekly', 'icon' => 'calendar-days'],
    'monthly' => ['label' => 'Monthly', 'icon' => 'calendar-range'],
];

$dashboardMetricPrefix = match ($dashboardRange) {
    'weekly' => 'This Week',
    'monthly' => $dashboardMonthStart->format('M Y'),
    default => 'Overall',
};

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'send_project_chat') {
    if (!hash_equals($_SESSION['csrf_token'] ?? '', $_POST['csrf_token'] ?? '')) {
        $_SESSION['flash'] = ['type' => 'error', 'message' => 'Security token expired. Try again.'];
        header('Location: employee_dashboard.php?view=chat');
        exit();
    }

    try {
        $projectId = (int) ($_POST['project_id'] ?? 0);
        $message = trim((string) ($_POST['message'] ?? ''));

        if ($projectId <= 0) {
            throw new RuntimeException('Choose a project before sending a message.');
        }

        if ($message === '' || mb_strlen($message) > 1000) {
            throw new RuntimeException('Message must be between 1 and 1000 characters.');
        }

        $projectStmt = $pdo->prepare("SELECT id FROM assignments WHERE project_id = ? AND employee_id = ? LIMIT 1");
        $projectStmt->execute([$projectId, $employeeId]);
        if (!$projectStmt->fetchColumn()) {
            throw new RuntimeException('Choose one of your assigned projects.');
        }

        $chatStmt = $pdo->prepare("
            INSERT INTO project_assignment_chat (project_id, sender_id, sender_role, message)
            VALUES (?, ?, 'employee', ?)
        ");
        $chatStmt->execute([$projectId, $employeeId, $message]);

        $_SESSION['flash'] = ['type' => 'success', 'message' => 'Message sent.'];
        header('Location: employee_dashboard.php?' . http_build_query(['view' => 'chat', 'project_id' => $projectId]));
        exit();
    } catch (Throwable $e) {
        $_SESSION['flash'] = ['type' => 'error', 'message' => $e->getMessage()];
        header('Location: employee_dashboard.php?view=chat');
        exit();
    }
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'send_personal_chat') {
    if (!hash_equals($_SESSION['csrf_token'] ?? '', $_POST['csrf_token'] ?? '')) {
        $_SESSION['flash'] = ['type' => 'error', 'message' => 'Security token expired. Try again.'];
        header('Location: employee_dashboard.php?view=chat&chat_type=personal');
        exit();
    }

    try {
        $adminId = (int) ($_POST['admin_id'] ?? 0);
        $message = trim((string) ($_POST['message'] ?? ''));

        if ($adminId <= 0) {
            throw new RuntimeException('Admin chat is not available yet.');
        }

        if ($message === '' || mb_strlen($message) > 1000) {
            throw new RuntimeException('Message must be between 1 and 1000 characters.');
        }

        $adminStmt = $pdo->prepare("SELECT id FROM admin_people WHERE id = ? LIMIT 1");
        $adminStmt->execute([$adminId]);
        if (!$adminStmt->fetchColumn()) {
            throw new RuntimeException('Choose a valid admin chat.');
        }

        $chatStmt = $pdo->prepare("
            INSERT INTO personal_chat_messages (admin_id, employee_id, sender_id, sender_role, message)
            VALUES (?, ?, ?, 'employee', ?)
        ");
        $chatStmt->execute([$adminId, $employeeId, $employeeId, $message]);

        $_SESSION['flash'] = ['type' => 'success', 'message' => 'Message sent.'];
        header('Location: employee_dashboard.php?view=chat&chat_type=personal');
        exit();
    } catch (Throwable $e) {
        $_SESSION['flash'] = ['type' => 'error', 'message' => $e->getMessage()];
        header('Location: employee_dashboard.php?view=chat&chat_type=personal');
        exit();
    }
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'update_profile_photo') {
    if (!hash_equals($_SESSION['csrf_token'] ?? '', $_POST['csrf_token'] ?? '')) {
        $_SESSION['flash'] = ['type' => 'error', 'message' => 'Security token expired. Try again.'];
        header('Location: employee_dashboard.php?view=' . $activeView);
        exit();
    }

    try {
        $photoStmt = $pdo->prepare("SELECT profile_photo FROM employee_people WHERE id = ? LIMIT 1");
        $photoStmt->execute([$employeeId]);
        $currentEmployee = $photoStmt->fetch();

        if (!$currentEmployee) {
            throw new RuntimeException('Employee profile not found.');
        }

        $profilePhoto = profilePhotoUpload(
            'profile_photo',
            'employee-' . $employeeId,
            (string) ($currentEmployee['profile_photo'] ?? '')
        );

        if ($profilePhoto === (string) ($currentEmployee['profile_photo'] ?? '')) {
            throw new RuntimeException('Choose a profile picture first.');
        }

        $updateStmt = $pdo->prepare("UPDATE person SET profile_photo = ? WHERE id = ?");
        $updateStmt->execute([$profilePhoto, $employeeId]);
        $_SESSION['flash'] = ['type' => 'success', 'message' => 'Profile picture updated.'];
    } catch (Throwable $e) {
        $_SESSION['flash'] = ['type' => 'error', 'message' => $e->getMessage()];
    }

    header('Location: employee_dashboard.php?view=' . $activeView);
    exit();
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'update_profile') {
    if (!hash_equals($_SESSION['csrf_token'] ?? '', $_POST['csrf_token'] ?? '')) {
        $_SESSION['flash'] = ['type' => 'error', 'message' => 'Security token expired. Try again.'];
        header('Location: employee_dashboard.php?view=' . $activeView);
        exit();
    }

    try {
        $name = normalizeName((string) ($_POST['name'] ?? ''));
        $companyEmail = strtolower(trim((string) ($_POST['email'] ?? '')));
        $personalEmail = strtolower(trim((string) ($_POST['personal_email'] ?? '')));
        $bloodGroup = strtoupper(trim((string) ($_POST['blood_group'] ?? '')));
        $maritalStatus = normalizeMaritalStatus((string) ($_POST['marital_status'] ?? ''));
        $phone = normalizeIndianMobile((string) ($_POST['phone'] ?? ''));
        $address = trim((string) ($_POST['address'] ?? ''));
        $dateOfBirth = trim((string) ($_POST['date_of_birth'] ?? ''));

        if (!isValidName($name)) {
            throw new RuntimeException('Name must contain only letters and be at least 2 characters.');
        }

        if (!filter_var($companyEmail, FILTER_VALIDATE_EMAIL)) {
            throw new RuntimeException('Please enter a valid company email address.');
        }

        if ($personalEmail !== '' && !filter_var($personalEmail, FILTER_VALIDATE_EMAIL)) {
            throw new RuntimeException('Please enter a valid personal email address.');
        }

        if ($phone === null) {
            throw new RuntimeException('Mobile number must be a valid 10-digit Indian number.');
        }

        if ($bloodGroup !== '' && !in_array($bloodGroup, bloodGroupOptions(), true)) {
            throw new RuntimeException('Please choose a valid blood group.');
        }

        if ($maritalStatus !== '' && !in_array($maritalStatus, maritalStatusOptions(), true)) {
            throw new RuntimeException('Please choose a valid marital status.');
        }

        if ($dateOfBirth !== '' && !isValidDateValue($dateOfBirth)) {
            throw new RuntimeException('Please choose a valid date of birth.');
        }

        $duplicateStmt = $pdo->prepare("
            SELECT id
            FROM person
            WHERE id <> ?
              AND email = ?
            LIMIT 1
        ");
        $duplicateStmt->execute([$employeeId, $companyEmail]);

        if ($duplicateStmt->fetch()) {
            throw new RuntimeException('That company email is already used by another user.');
        }

        $updateStmt = $pdo->prepare("
            UPDATE person p
            INNER JOIN employee_profile ep ON ep.person_id = p.id
            SET
                p.name = ?,
                p.email = ?,
                ep.personal_email = ?,
                ep.blood_group = ?,
                ep.marital_status = ?,
                p.phone = ?,
                p.address = ?,
                ep.date_of_birth = ?
            WHERE p.id = ?
        ");
        $updateStmt->execute([
            $name,
            $companyEmail,
            $personalEmail !== '' ? $personalEmail : null,
            $bloodGroup !== '' ? $bloodGroup : null,
            $maritalStatus !== '' ? $maritalStatus : null,
            $phone,
            $address !== '' ? $address : null,
            $dateOfBirth !== '' ? $dateOfBirth : null,
            $employeeId
        ]);
        $_SESSION['flash'] = ['type' => 'success', 'message' => 'Profile updated successfully.'];
    } catch (Throwable $e) {
        $_SESSION['flash'] = ['type' => 'error', 'message' => 'Update failed: ' . $e->getMessage()];
    }

    header('Location: employee_dashboard.php?view=' . $activeView);
    exit();
}

// 1. Fetch full employee profile
$employeeStmt = $pdo->prepare("
    SELECT id, name, phone, email, personal_email, blood_group, marital_status, profile_photo, address, date_of_birth, joining_date, user_id, plain_password, coins, employee_status, created_at
    FROM employee_people
    WHERE id = ?
");
$employeeStmt->execute([$employeeId]);
$employee = $employeeStmt->fetch();

if (!$employee) {
    // If not found for some reason, provide defaults
    $employee = [
        'name' => 'Employee',
        'user_id' => $_SESSION['user_id_display'] ?? '',
        'profile_photo' => null,
    ];
}

$employeeName = $employee['name'];
$employeeInitials = initials($employeeName);

// 2. Fetch Assigned Projects Count & Completed Projects Count
$dashboardDateSql = '';
$dashboardDateParams = [];
if ($dashboardRange === 'weekly') {
    $dashboardWeekStart = (new DateTimeImmutable('today'))->modify('monday this week');
    $dashboardWeekEnd = $dashboardWeekStart->modify('+7 days');
    $dashboardDateSql = ' AND COALESCE(a.created_at, a.assigned_date) >= ? AND COALESCE(a.created_at, a.assigned_date) < ?';
    $dashboardDateParams = [$dashboardWeekStart->format('Y-m-d H:i:s'), $dashboardWeekEnd->format('Y-m-d H:i:s')];
} elseif ($dashboardRange === 'monthly') {
    $dashboardDateSql = ' AND COALESCE(a.created_at, a.assigned_date) >= ? AND COALESCE(a.created_at, a.assigned_date) < ?';
    $dashboardDateParams = [$dashboardMonthStart->format('Y-m-d H:i:s'), $dashboardMonthEnd->format('Y-m-d H:i:s')];
}

$countsStmt = $pdo->prepare("
    SELECT
        COUNT(a.id) as total_assigned,
        SUM(CASE WHEN p.status = 'completed' THEN 1 ELSE 0 END) as total_completed
    FROM assignments a
    JOIN projects p ON a.project_id = p.id
    WHERE a.employee_id = ?" . $dashboardDateSql . "
");
$countsStmt->execute(array_merge([$employeeId], $dashboardDateParams));
$projectCounts = $countsStmt->fetch();
$totalAssigned = (int) ($projectCounts['total_assigned'] ?? 0);
$totalCompleted = (int) ($projectCounts['total_completed'] ?? 0);

// 3. Fetch Assigned Projects List
$projectsStmt = $pdo->prepare("
    SELECT
        p.id,
        p.project_name,
        c.client_name,
        COALESCE(a.assigned_date, pd.start_date) AS assigned_date,
        COALESCE(a.deadline, pd.deadline) AS deadline,
        p.status
    FROM assignments a
    JOIN projects p ON p.id = a.project_id
    LEFT JOIN project_details pd ON pd.project_id = p.id
    LEFT JOIN clients c ON c.id = pd.client_id
    WHERE a.employee_id = ?
    ORDER BY a.created_at DESC
");
$projectsStmt->execute([$employeeId]);
$assignedProjectsList = $projectsStmt->fetchAll();
$assignedProjectIds = array_map(static fn(array $project): int => (int) $project['id'], $assignedProjectsList);

$chatAdminStmt = $pdo->query("SELECT id, full_name, username, profile_photo FROM admin_people ORDER BY id ASC LIMIT 1");
$chatAdmin = $chatAdminStmt->fetch() ?: null;
$chatAdminId = (int) ($chatAdmin['id'] ?? 0);
$chatAdminName = (string) (($chatAdmin['full_name'] ?? '') ?: ($chatAdmin['username'] ?? 'Admin'));
$chatType = ($_GET['chat_type'] ?? 'group') === 'personal' ? 'personal' : 'group';
$chatProjectId = (int) ($_GET['project_id'] ?? 0);
$chatProjectIds = $assignedProjectIds;
if ($chatProjectId <= 0 || !in_array($chatProjectId, $chatProjectIds, true)) {
    $chatProjectId = 0;
}

$chatMessages = [];
if ($chatType === 'group' && $chatProjectId > 0) {
    $chatStmt = $pdo->prepare("
        SELECT
            pac.sender_id,
            pac.sender_role,
            pac.message,
            pac.created_at,
            COALESCE(p.name, 'Team member') AS sender_name
        FROM project_assignment_chat pac
        LEFT JOIN person p ON p.id = pac.sender_id
        WHERE pac.project_id = ?
        ORDER BY pac.created_at ASC, pac.id ASC
    ");
    $chatStmt->execute([$chatProjectId]);
    $chatMessages = $chatStmt->fetchAll();
} elseif ($chatType === 'personal' && $chatAdminId > 0) {
    $chatStmt = $pdo->prepare("
        SELECT
            pcm.sender_id,
            pcm.sender_role,
            pcm.message,
            pcm.created_at,
            COALESCE(p.name, 'Team member') AS sender_name
        FROM personal_chat_messages pcm
        LEFT JOIN person p ON p.id = pcm.sender_id
        WHERE pcm.admin_id = ? AND pcm.employee_id = ?
        ORDER BY pcm.created_at ASC, pcm.id ASC
    ");
    $chatStmt->execute([$chatAdminId, $employeeId]);
    $chatMessages = $chatStmt->fetchAll();
}

$selectedChatProject = null;
foreach ($assignedProjectsList as $project) {
    if ((int) $project['id'] === $chatProjectId) {
        $selectedChatProject = $project;
        break;
    }
}

$chatGroupMembers = [];
if ($chatProjectId > 0) {
    $groupMembersStmt = $pdo->prepare("
        SELECT e.id, e.name, e.user_id, e.employee_status, e.profile_photo
        FROM assignments a
        INNER JOIN employee_people e ON e.id = a.employee_id
        WHERE a.project_id = ?
        ORDER BY e.name ASC
    ");
    $groupMembersStmt->execute([$chatProjectId]);
    $chatGroupMembers = $groupMembersStmt->fetchAll();
}

$projectChatLastStmt = $pdo->prepare("
    SELECT project_id, message, created_at
    FROM (
        SELECT pac.project_id, pac.message, pac.created_at, ROW_NUMBER() OVER (PARTITION BY pac.project_id ORDER BY pac.created_at DESC, pac.id DESC) AS row_number
        FROM project_assignment_chat pac
        INNER JOIN assignments a ON a.project_id = pac.project_id
        WHERE a.employee_id = ?
    ) latest_project_chat
    WHERE row_number = 1
");
$projectChatLastStmt->execute([$employeeId]);
$projectChatLast = [];
foreach ($projectChatLastStmt->fetchAll() as $row) {
    $projectChatLast[(int) $row['project_id']] = $row;
}

$personalChatLast = null;
if ($chatAdminId > 0) {
    $personalChatLastStmt = $pdo->prepare("
        SELECT message, created_at
        FROM personal_chat_messages
        WHERE admin_id = ? AND employee_id = ?
        ORDER BY created_at DESC, id DESC
        LIMIT 1
    ");
    $personalChatLastStmt->execute([$chatAdminId, $employeeId]);
    $personalChatLast = $personalChatLastStmt->fetch() ?: null;
}

$pinnedChatQuery = [
    'embed' => '1',
    'pinned' => '1',
];

$pinnedChatSrc = 'chat.php?' . http_build_query($pinnedChatQuery);

// 4. Fetch Coins Earned For Dashboard Range
$coinsDateSql = '';
$coinsDateParams = [];
if ($dashboardRange === 'weekly') {
    $dashboardWeekStart = $dashboardWeekStart ?? (new DateTimeImmutable('today'))->modify('monday this week');
    $dashboardWeekEnd = $dashboardWeekEnd ?? $dashboardWeekStart->modify('+7 days');
    $coinsDateSql = ' AND splm.created_at >= ? AND splm.created_at < ?';
    $coinsDateParams = [$dashboardWeekStart->format('Y-m-d H:i:s'), $dashboardWeekEnd->format('Y-m-d H:i:s')];
} elseif ($dashboardRange === 'monthly') {
    $coinsDateSql = ' AND splm.created_at >= ? AND splm.created_at < ?';
    $coinsDateParams = [$dashboardMonthStart->format('Y-m-d H:i:s'), $dashboardMonthEnd->format('Y-m-d H:i:s')];
}

$thisMonthCoinsStmt = $pdo->prepare("
    SELECT COALESCE(SUM(spcl.gained_rewards), 0) as range_coins
    FROM sprint_project_level_members splm
    INNER JOIN sprint_project_config_levels spcl ON spcl.id = splm.config_level_id
    WHERE splm.employee_id = ?" . $coinsDateSql . "
");
$thisMonthCoinsStmt->execute(array_merge([$employeeId], $coinsDateParams));
$totalCoinsThisMonth = (float) $thisMonthCoinsStmt->fetchColumn();
$dashboardCompletionRate = $totalAssigned > 0 ? min(100, max(0, ($totalCompleted / $totalAssigned) * 100)) : 0;
$dashboardMissionLevel = $totalCoinsThisMonth >= 100 ? 'Team Champion' : ($totalCoinsThisMonth >= 50 ? 'Momentum Builder' : 'Rising Performer');

$reportDateSql = '';
$reportDateParams = [];
if ($reportRange === 'weekly') {
    $reportWeekStart = (new DateTimeImmutable('today'))->modify('monday this week');
    $reportWeekEnd = $reportWeekStart->modify('+7 days');
    $reportDateSql = ' AND splm.created_at >= ? AND splm.created_at < ?';
    $reportDateParams = [$reportWeekStart->format('Y-m-d H:i:s'), $reportWeekEnd->format('Y-m-d H:i:s')];
} elseif ($reportRange === 'monthly') {
    $reportMonthStart = new DateTimeImmutable('first day of this month');
    $reportMonthEnd = $reportMonthStart->modify('first day of next month');
    $reportDateSql = ' AND splm.created_at >= ? AND splm.created_at < ?';
    $reportDateParams = [$reportMonthStart->format('Y-m-d H:i:s'), $reportMonthEnd->format('Y-m-d H:i:s')];
}
$reportStmt = $pdo->prepare("
    SELECT
        p.project_name,
        COALESCE(NULLIF(c.client_name, ''), 'Unknown Client') AS client_name,
        COALESCE(NULLIF(pm.module_name, ''), 'Project Module') AS module_name,
        COALESCE(NULLIF(st.task_name, ''), 'Sprint Task') AS task_name,
        spcl.level_name,
        COALESCE(spcl.amount, 0) AS earned_amount,
        COALESCE(spcl.gained_rewards, 0) AS earned_coins,
        splm.created_at AS earned_at
    FROM sprint_project_level_members splm
    INNER JOIN sprint_project_config_levels spcl ON spcl.id = splm.config_level_id
    INNER JOIN sprint_project_configs spc ON spc.id = spcl.config_id
    INNER JOIN projects p ON p.id = spc.project_id
    INNER JOIN assignments a ON a.project_id = p.id AND a.employee_id = splm.employee_id
    LEFT JOIN project_modules pm ON pm.id = spc.project_module_id
    LEFT JOIN sprint_tasks st ON st.id = spc.task_id
    LEFT JOIN project_details pd ON pd.project_id = p.id
    LEFT JOIN clients c ON c.id = pd.client_id
    WHERE splm.employee_id = ?" . $reportDateSql . "
    ORDER BY splm.created_at DESC, p.project_name ASC, spcl.sort_order ASC, spcl.id ASC
");
$reportStmt->execute(array_merge([$employeeId], $reportDateParams));
$reportData = $reportStmt->fetchAll(PDO::FETCH_ASSOC);

$earningsGraphStart = (new DateTimeImmutable('first day of this month'))->modify('-5 months');
$earningsGraphEnd = (new DateTimeImmutable('first day of next month'))->format('Y-m-d');
$earningsGraphStmt = $pdo->prepare("
    SELECT
        DATE_FORMAT(splm.created_at, '%Y-%m') as month_year,
        SUM(spcl.gained_rewards) as total_coins
    FROM sprint_project_level_members splm
    INNER JOIN sprint_project_config_levels spcl ON spcl.id = splm.config_level_id
    WHERE splm.employee_id = ?
      AND splm.created_at >= ?
      AND splm.created_at < ?
    GROUP BY month_year
");
$earningsGraphStmt->execute([$employeeId, $earningsGraphStart->format('Y-m-d'), $earningsGraphEnd]);
$earningsByMonth = [];
foreach ($earningsGraphStmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
    $earningsByMonth[(string) $row['month_year']] = (float) $row['total_coins'];
}

$lastSixMonthEarnings = [];
for ($monthIndex = 0; $monthIndex < 6; $monthIndex++) {
    $monthDate = $earningsGraphStart->modify('+' . $monthIndex . ' months');
    $monthKey = $monthDate->format('Y-m');
    $lastSixMonthEarnings[] = [
        'key' => $monthKey,
        'label' => $monthDate->format('M'),
        'display' => $monthDate->format('M Y'),
        'coins' => $earningsByMonth[$monthKey] ?? 0.0,
    ];
}
$maxMonthlyEarnings = max(array_map(static fn(array $item): float => (float) $item['coins'], $lastSixMonthEarnings) ?: [0.0]);
$growthChartMax = max(1.0, $maxMonthlyEarnings);
$growthLinePoints = [];
$growthAreaPoints = [];
$growthPointData = [];
foreach ($lastSixMonthEarnings as $index => $monthEarning) {
    $x = 42 + ($index * 104);
    $y = 34 + ((1 - ((float) $monthEarning['coins'] / $growthChartMax)) * 164);
    $point = number_format($x, 2, '.', '') . ',' . number_format($y, 2, '.', '');
    $growthLinePoints[] = $point;
    $growthAreaPoints[] = $point;
    $growthPointData[] = [
        'x' => $x,
        'y' => $y,
        'label' => (string) $monthEarning['label'],
        'display' => (string) $monthEarning['display'],
        'coins' => (float) $monthEarning['coins'],
    ];
}
$growthAreaPolygon = '42,214 ' . implode(' ', $growthAreaPoints) . ' 562,214';

$reportTotalAmount = array_sum(array_map(static fn(array $row): float => (float) ($row['earned_amount'] ?? 0), $reportData));
$reportTotalCoins = array_sum(array_map(static fn(array $row): float => (float) ($row['earned_coins'] ?? 0), $reportData));
$reportTotalLevels = count($reportData);

if ($activeView === 'report' && ($_GET['download'] ?? '') === 'csv') {
    $fileName = 'employee-earnings-' . $reportRange . '-' . date('Y-m-d') . '.csv';
    header('Content-Type: text/csv; charset=UTF-8');
    header('Content-Disposition: attachment; filename="' . $fileName . '"');

    $output = fopen('php://output', 'w');
    fputcsv($output, ['Project', 'Client', 'Module', 'Task', 'Level', 'Earned Amount', 'Earned Coins', 'Earned At']);
    foreach ($reportData as $row) {
        fputcsv($output, [
            (string) $row['project_name'],
            (string) $row['client_name'],
            (string) $row['module_name'],
            (string) $row['task_name'],
            (string) $row['level_name'],
            number_format((float) $row['earned_amount'], 2, '.', ''),
            number_format((float) $row['earned_coins'], 2, '.', ''),
            (string) $row['earned_at'],
        ]);
    }
    fclose($output);
    exit();
}

$flash = $_SESSION['flash'] ?? null;
unset($_SESSION['flash']);

function projectStatusLabelLocal(string $status): string
{
    $labels = [
        'unassigned' => 'Unassigned',
        'assigned' => 'Ongoing',
        'ongoing' => 'Ongoing',
        'in_process' => 'In Process',
        'on_hold' => 'On Hold',
        'completed' => 'Completed',
    ];
    return $labels[$status] ?? ucwords(str_replace('_', ' ', $status));
}

function projectStatusClassLocal(string $status): string
{
    return match ($status) {
        'assigned', 'ongoing' => 'is-ongoing',
        'in_process' => 'is-in-process',
        'on_hold' => 'is-on-hold',
        'completed' => 'is-completed',
        default => 'is-unassigned',
    };
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <link rel="icon" type="image/png" href="assets/logo.png">
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Employee Dashboard</title>
    <link rel="stylesheet" href="app.css?v=<?= e((string) filemtime(__DIR__ . '/app.css')); ?>">
    <script src="https://unpkg.com/lucide@latest"></script>
    <style>
        body { font-family: 'Plus Jakarta Sans', 'Segoe UI', Arial, sans-serif; }

        .employee-game-theme {
            --game-bg: #111827;
            --game-panel: rgba(17, 24, 39, .78);
            --game-panel-strong: rgba(15, 23, 42, .92);
            --game-line: rgba(125, 211, 252, .28);
            --game-cyan: #22d3ee;
            --game-pink: #fb7185;
            --game-lime: #a3e635;
            --game-gold: #fbbf24;
            --game-purple: #a78bfa;
            --game-text: #f8fafc;
            --game-muted: #cbd5e1;
            color: var(--game-text);
            background:
                radial-gradient(circle at 12% 12%, rgba(34, 211, 238, .22) 0, transparent 30%),
                radial-gradient(circle at 84% 8%, rgba(251, 113, 133, .2) 0, transparent 28%),
                radial-gradient(circle at 72% 80%, rgba(163, 230, 53, .16) 0, transparent 30%),
                linear-gradient(135deg, #101827 0%, #182238 48%, #111827 100%) !important;
        }

        .employee-white-background {
            background: #fff !important;
        }

        .employee-white-background::before {
            display: none;
        }

        .employee-white-background main {
            background: #fff !important;
        }

        .employee-dashboard-accent .dashboard-range-tabs {
            border-color: rgba(125, 211, 252, .24);
            background: rgba(15, 23, 42, .72);
            box-shadow: 0 18px 44px rgba(2, 6, 23, .22);
        }

        .employee-dashboard-accent .dashboard-range-tab {
            color: #cbd5e1;
        }

        .employee-dashboard-accent .dashboard-range-tab:hover {
            border-color: rgba(34, 211, 238, .38);
            background: rgba(34, 211, 238, .12);
            color: #fff;
        }

        .employee-dashboard-accent .dashboard-range-tab.is-active {
            border-color: rgba(251, 191, 36, .5);
            background: linear-gradient(135deg, #fbbf24, #fb7185);
            color: #111827;
            box-shadow: 0 16px 34px rgba(251, 113, 133, .22);
        }

        .employee-game-theme::before {
            position: fixed;
            inset: 0;
            z-index: -1;
            pointer-events: none;
            background-image:
                linear-gradient(rgba(125, 211, 252, .06) 1px, transparent 1px),
                linear-gradient(90deg, rgba(125, 211, 252, .06) 1px, transparent 1px);
            background-size: 38px 38px;
            mask-image: linear-gradient(180deg, rgba(0, 0, 0, .9), rgba(0, 0, 0, .18));
            content: "";
        }

        .employee-game-theme .app-sidebar,
        .employee-game-theme .app-header,
        .employee-game-theme .mobile-view-nav {
            border-color: var(--game-line) !important;
            background: rgba(15, 23, 42, .86) !important;
            box-shadow: 0 24px 60px rgba(2, 6, 23, .35);
            backdrop-filter: blur(18px);
        }

        .employee-game-theme .sidebar-brand {
            border-color: var(--game-line) !important;
            background:
                linear-gradient(135deg, rgba(34, 211, 238, .14), rgba(167, 139, 250, .12)),
                rgba(15, 23, 42, .45);
        }

        .employee-game-theme .brand-logo-sidebar {
            width: min(100%, 10.25rem);
            max-height: 4.25rem;
            object-position: center;
            filter: drop-shadow(0 0 12px rgba(34, 211, 238, .24)) drop-shadow(0 10px 20px rgba(2, 6, 23, .24));
        }

        .employee-game-theme .brand-name {
            color: #fff;
        }

        .employee-game-theme .brand-subtitle {
            color: rgba(224, 242, 254, .78);
        }

        .employee-game-theme .nav-button {
            position: relative;
            overflow: hidden;
            border: 1px solid transparent;
            color: var(--game-muted) !important;
        }

        .employee-game-theme .nav-button:hover,
        .employee-game-theme .mobile-view-nav .nav-button:hover {
            border-color: rgba(34, 211, 238, .28);
            background: rgba(34, 211, 238, .1) !important;
            color: #fff !important;
            transform: translateY(-1px);
        }

        .employee-game-theme .nav-button.bg-indigo-50,
        .employee-game-theme .nav-button.text-indigo-700 {
            border-color: rgba(251, 191, 36, .55);
            background: linear-gradient(135deg, rgba(251, 191, 36, .24), rgba(251, 113, 133, .16)) !important;
            color: #fff !important;
            box-shadow: 0 0 0 1px rgba(251, 191, 36, .16), 0 16px 34px rgba(251, 113, 133, .16);
        }

        .employee-game-theme aside .nav-button.bg-indigo-50::before {
            background: linear-gradient(180deg, var(--game-gold), var(--game-pink));
            box-shadow: 0 0 14px rgba(251, 191, 36, .7);
        }

        .employee-game-theme .mobile-sidebar-toggle,
        .employee-game-theme .admin-profile-trigger,
        .employee-game-theme .mobile-logout-link {
            border-color: var(--game-line);
            background: rgba(15, 23, 42, .74);
            color: #fff;
            box-shadow: 0 16px 36px rgba(2, 6, 23, .28);
        }

        .employee-game-theme .admin-profile-avatar,
        .employee-game-theme .employee-self-avatar,
        .employee-game-theme .employee-avatar-circle {
            background: linear-gradient(135deg, var(--game-cyan), var(--game-purple), var(--game-pink));
            box-shadow: 0 0 0 3px rgba(34, 211, 238, .18), 0 18px 40px rgba(34, 211, 238, .18);
        }

        .employee-game-theme .admin-profile-name,
        .employee-game-theme #page-title,
        .employee-game-theme h2,
        .employee-game-theme h3,
        .employee-game-theme .text-slate-900,
        .employee-game-theme .text-slate-800 {
            color: #fff !important;
        }

        .employee-game-theme .admin-profile-role,
        .employee-game-theme .text-slate-700,
        .employee-game-theme .text-slate-600,
        .employee-game-theme .text-slate-500,
        .employee-game-theme .employee-role-line,
        .employee-game-theme .employee-detail-row dd {
            color: var(--game-muted) !important;
        }

        .employee-quest-hero {
            position: relative;
            overflow: hidden;
            display: grid;
            grid-template-columns: minmax(0, 1.45fr) minmax(16rem, .75fr);
            gap: 1rem;
            border: 1px solid #dbeafe;
            border-radius: 1rem;
            background:
                linear-gradient(135deg, rgba(239, 246, 255, .96), rgba(255, 255, 255, .96)),
                #ffffff;
            padding: 1rem 1.15rem;
            box-shadow: 0 18px 44px rgba(15, 23, 42, .08), inset 0 1px 0 rgba(255, 255, 255, .9);
        }

        .employee-quest-hero::after {
            position: absolute;
            inset: auto -4rem -6rem auto;
            width: 16rem;
            height: 16rem;
            border: 1px solid rgba(59, 130, 246, .14);
            border-radius: 50%;
            background: radial-gradient(circle, rgba(14, 165, 233, .14), transparent 64%);
            content: "";
        }

        .employee-quest-kicker {
            display: inline-flex;
            align-items: center;
            gap: .45rem;
            border: 1px solid rgba(37, 99, 235, .22);
            border-radius: 9999px;
            background: #eff6ff;
            padding: .25rem .65rem;
            color: #1d4ed8;
            font-size: .72rem;
            font-weight: 900;
            text-transform: uppercase;
        }

        .employee-quest-title {
            margin: .55rem 0 .25rem;
            color: #0f172a;
            font-size: clamp(1.3rem, 3vw, 2rem);
            font-weight: 900;
            line-height: 1.08;
        }

        .employee-quest-copy {
            max-width: 42rem;
            margin: 0;
            color: #475569;
            font-size: .92rem;
            font-weight: 700;
        }

        .employee-xp-card {
            position: relative;
            z-index: 1;
            align-self: stretch;
            border: 1px solid #e2e8f0;
            border-radius: .85rem;
            background: rgba(255, 255, 255, .82);
            padding: .85rem;
        }

        .employee-xp-meta {
            display: flex;
            align-items: center;
            justify-content: space-between;
            gap: 1rem;
            color: #0f172a;
            font-weight: 900;
        }

        .employee-xp-track {
            overflow: hidden;
            height: .62rem;
            margin: .65rem 0 .5rem;
            border-radius: 9999px;
            background: #e2e8f0;
            box-shadow: inset 0 0 0 1px rgba(148, 163, 184, .18);
        }

        .employee-xp-fill {
            height: 100%;
            border-radius: inherit;
            background: linear-gradient(90deg, #2563eb, #14b8a6);
            box-shadow: 0 8px 18px rgba(37, 99, 235, .22);
        }

        .employee-xp-note {
            margin: 0;
            color: #64748b;
            font-size: .8rem;
            font-weight: 700;
        }

        .employee-game-theme main > section > article,
        .employee-game-theme #projects-view > div,
        .employee-game-theme .employee-report-filter-card,
        .employee-game-theme .employee-report-table-card,
        .employee-game-theme .employee-summary-card,
        .employee-game-theme .employee-info-card {
            border-color: rgba(125, 211, 252, .22) !important;
            background: var(--game-panel) !important;
            color: #fff;
            box-shadow: 0 24px 60px rgba(2, 6, 23, .28), inset 0 1px 0 rgba(255, 255, 255, .06);
            backdrop-filter: blur(16px);
        }

        .employee-game-theme .employee-quest-hero {
            border-color: #dbeafe !important;
            background:
                linear-gradient(135deg, rgba(239, 246, 255, .96), rgba(255, 255, 255, .96)),
                #ffffff !important;
        }

        .employee-game-theme #dashboard-view > article,
        .employee-game-theme #dashboard-view .emp-dashboard-cards-grid article {
            transition: transform .2s ease, border-color .2s ease, box-shadow .2s ease;
        }

        .employee-game-theme #dashboard-view > article:hover,
        .employee-game-theme #dashboard-view .emp-dashboard-cards-grid article:hover {
            border-color: rgba(251, 191, 36, .45) !important;
            box-shadow: 0 28px 70px rgba(2, 6, 23, .35), 0 0 28px rgba(251, 191, 36, .14);
            transform: translateY(-3px);
        }

        .employee-game-theme #dashboard-view .emp-dashboard-cards-grid article {
            position: relative;
            overflow: hidden;
            border-radius: 1rem !important;
            min-height: 7.25rem;
            padding: 1rem !important;
            background:
                linear-gradient(135deg, rgba(34, 211, 238, .13), rgba(167, 139, 250, .1)),
                rgba(15, 23, 42, .78) !important;
        }

        .employee-game-theme #dashboard-view .emp-dashboard-cards-grid {
            gap: 1rem;
        }

        .employee-game-theme #dashboard-view .emp-dashboard-cards-grid article p.text-3xl {
            font-size: 1.75rem;
            line-height: 1.1;
        }

        .employee-game-theme #dashboard-view .emp-dashboard-cards-grid article:nth-child(2) {
            background:
                linear-gradient(135deg, rgba(163, 230, 53, .15), rgba(34, 211, 238, .1)),
                rgba(15, 23, 42, .78) !important;
        }

        .employee-game-theme #dashboard-view .emp-dashboard-cards-grid article:nth-child(3) {
            background:
                linear-gradient(135deg, rgba(251, 191, 36, .18), rgba(251, 113, 133, .12)),
                rgba(15, 23, 42, .78) !important;
        }

        .employee-game-theme #dashboard-view .emp-dashboard-cards-grid article > .inline-flex {
            border: 1px solid rgba(255, 255, 255, .14);
            background: rgba(255, 255, 255, .09) !important;
            color: var(--game-cyan) !important;
            box-shadow: 0 14px 34px rgba(34, 211, 238, .14);
            padding: .85rem !important;
        }

        .employee-game-theme #dashboard-view .emp-dashboard-cards-grid article > .inline-flex svg {
            width: 1.55rem;
            height: 1.55rem;
        }

        .employee-game-theme .dashboard-range-tabs,
        .employee-game-theme .dashboard-month-form {
            border-color: rgba(125, 211, 252, .24);
            background: rgba(15, 23, 42, .72);
            box-shadow: 0 18px 44px rgba(2, 6, 23, .22);
        }

        .employee-game-theme .dashboard-range-tab {
            color: var(--game-muted);
        }

        .employee-game-theme .dashboard-range-tab:hover {
            border-color: rgba(34, 211, 238, .38);
            background: rgba(34, 211, 238, .12);
            color: #fff;
        }

        .employee-game-theme .dashboard-range-tab.is-active,
        .employee-game-theme .dashboard-month-form button,
        .employee-game-theme .employee-report-export {
            border-color: rgba(251, 191, 36, .5);
            background: linear-gradient(135deg, var(--game-gold), var(--game-pink));
            color: #111827;
            box-shadow: 0 16px 34px rgba(251, 113, 133, .22);
        }

        .employee-game-theme .dashboard-month-form label,
        .employee-game-theme .employee-report-label {
            color: #e0f2fe;
        }

        .employee-game-theme input,
        .employee-game-theme select,
        .employee-game-theme .emp-search-input,
        .employee-game-theme .employee-report-select {
            border-color: rgba(125, 211, 252, .28) !important;
            background: rgba(2, 6, 23, .45) !important;
            color: #fff !important;
        }

        .employee-game-theme input::placeholder {
            color: rgba(203, 213, 225, .72);
        }

        .employee-game-theme .employee-earnings-chart {
            border: 1px solid rgba(125, 211, 252, .18);
            background:
                linear-gradient(180deg, rgba(2, 6, 23, .12), rgba(15, 23, 42, .66)),
                radial-gradient(circle at 50% 15%, rgba(34, 211, 238, .16), transparent 52%);
        }

        .employee-game-theme .employee-earnings-grid-line {
            stroke: rgba(125, 211, 252, .25);
        }

        .employee-game-theme .employee-earnings-value,
        .employee-game-theme .employee-earnings-label {
            stroke: rgba(15, 23, 42, .9);
        }

        .employee-game-theme .employee-earnings-value {
            fill: #fde68a;
        }

        .employee-game-theme .employee-earnings-label {
            fill: #cffafe;
        }

        .employee-game-theme table,
        .employee-game-theme .employee-report-table {
            color: var(--game-muted);
        }

        .employee-game-theme thead,
        .employee-game-theme .employee-report-table thead,
        .employee-game-theme #emp-project-pagination {
            border-color: rgba(125, 211, 252, .2) !important;
            background: rgba(2, 6, 23, .4) !important;
            color: #e0f2fe !important;
        }

        .employee-game-theme tbody,
        .employee-game-theme .divide-y > * + *,
        .employee-game-theme .employee-report-table tbody tr {
            border-color: rgba(125, 211, 252, .14) !important;
        }

        .employee-game-theme tbody tr:hover,
        .employee-game-theme .employee-report-table tbody tr:hover {
            background: rgba(34, 211, 238, .08) !important;
        }

        .employee-game-theme .project-status-badge {
            box-shadow: inset 0 0 0 1px rgba(255, 255, 255, .1);
        }

        .employee-game-theme .project-status-badge.is-completed {
            background: rgba(163, 230, 53, .14);
            color: #d9f99d;
        }

        .employee-game-theme .project-status-badge.is-ongoing,
        .employee-game-theme .project-status-badge.is-in-process {
            background: rgba(34, 211, 238, .14);
            color: #a5f3fc;
        }

        .employee-game-theme .project-status-badge.is-on-hold {
            background: rgba(251, 113, 133, .14);
            color: #fecdd3;
        }

        .employee-game-theme .employee-detail-row dt,
        .employee-game-theme .employee-report-totals td {
            color: #fff;
        }

        .employee-game-theme .employee-report-filter-note {
            color: #dbeafe;
            opacity: .95;
        }

        .employee-game-theme .employee-report-table-card {
            background: rgba(15, 23, 42, .88) !important;
        }

        .employee-game-theme .employee-report-table tbody,
        .employee-game-theme .employee-report-table tbody tr,
        .employee-game-theme .employee-report-table td,
        .employee-game-theme .employee-report-table th {
            background: transparent !important;
        }

        .employee-game-theme .employee-report-table tbody tr {
            background: rgba(15, 23, 42, .48) !important;
        }

        .employee-game-theme .employee-report-table tbody tr:nth-child(even) {
            background: rgba(30, 41, 59, .38) !important;
        }

        .employee-game-theme .employee-report-table .is-money {
            color: #86efac;
        }

        .employee-game-theme .employee-report-table .is-paid {
            color: #34d399;
        }

        .employee-game-theme .employee-report-table .is-pending {
            color: #fb7185;
        }

        .employee-game-theme .employee-report-totals td {
            border-top: 1px solid rgba(125, 211, 252, .24);
            background: rgba(2, 6, 23, .52) !important;
        }

        .employee-game-theme #editProfileModal {
            overflow: hidden;
            border-color: #e2e8f0 !important;
            border-radius: 1rem;
            background: #fff !important;
            color: #1e293b;
            box-shadow: 0 28px 80px rgba(2, 6, 23, .28);
        }

        .employee-game-theme #editProfileModal[open] {
            animation: employeeModalIn .18s ease-out both;
        }

        .employee-game-theme #editProfileModal::backdrop {
            background: rgba(2, 6, 23, .74);
            backdrop-filter: blur(10px);
        }

        .employee-game-theme #editProfileModal form > div {
            border-color: #e2e8f0 !important;
            background: #fff !important;
        }

        .employee-game-theme .employee-profile-modal-header {
            background: #fff !important;
        }

        .employee-game-theme .employee-profile-modal-header h3 {
            color: #1e293b !important;
        }

        .employee-game-theme .employee-profile-modal-footer {
            background: #f8fafc !important;
        }

        .employee-game-theme #editProfileModal .employee-profile-edit-body {
            background: #fff !important;
        }

        .employee-game-theme #editProfileModal .employee-profile-edit-grid > div,
        .employee-game-theme #editProfileModal .employee-profile-edit-note {
            border: 0;
            border-radius: 0;
            background: transparent;
            padding: 0;
            box-shadow: none;
        }

        .employee-game-theme #editProfileModal label {
            color: #334155 !important;
        }

        .employee-game-theme #editProfileModal input,
        .employee-game-theme #editProfileModal select,
        .employee-game-theme #editProfileModal textarea {
            border-color: #e2e8f0 !important;
            background: #fff !important;
            color: #1e293b !important;
            caret-color: #4f46e5;
        }

        .employee-game-theme #editProfileModal input:focus,
        .employee-game-theme #editProfileModal select:focus,
        .employee-game-theme #editProfileModal textarea:focus {
            border-color: #4f46e5 !important;
            box-shadow: 0 0 0 2px rgba(99, 102, 241, .22) !important;
        }

        .employee-game-theme #editProfileModal option {
            background: #fff;
            color: #1e293b;
        }

        .employee-game-theme #editProfileModal .bg-slate-50 {
            border-color: #e2e8f0 !important;
            background: #f8fafc !important;
        }

        .employee-game-theme #editProfileModal .text-slate-500 {
            color: #64748b !important;
        }

        .employee-game-theme [data-edit-profile-open] {
            border: 1px solid rgba(34, 211, 238, .24) !important;
            background: rgba(34, 211, 238, .1) !important;
            color: #cffafe !important;
            box-shadow: 0 10px 24px rgba(2, 6, 23, .14);
        }

        .employee-game-theme [data-edit-profile-open]:hover {
            background: rgba(34, 211, 238, .18) !important;
            color: #fff !important;
            transform: translateY(-1px);
        }

        .employee-game-theme #editProfileModal [data-edit-profile-close] {
            border: 1px solid rgba(125, 211, 252, .25);
            background: rgba(15, 23, 42, .78);
            color: #e0f2fe !important;
        }

        .employee-game-theme #editProfileModal [data-edit-profile-close]:hover {
            background: rgba(34, 211, 238, .12) !important;
            color: #fff !important;
        }

        .employee-game-theme #editProfileModal button[type="submit"] {
            background: linear-gradient(135deg, var(--game-gold), var(--game-pink)) !important;
            color: #111827 !important;
            box-shadow: 0 16px 34px rgba(251, 113, 133, .22);
        }

        .employee-game-theme.is-changing-view::after {
            position: fixed;
            top: 0;
            left: 0;
            z-index: 80;
            width: 100%;
            height: 3px;
            background: linear-gradient(90deg, #22d3ee, #a3e635, #fb7185);
            animation: employeePageLoad .65s ease-in-out infinite alternate;
            content: "";
        }

        @keyframes employeeModalIn {
            from {
                opacity: 0;
                transform: translateY(10px) scale(.98);
            }
            to {
                opacity: 1;
                transform: translateY(0) scale(1);
            }
        }

        @keyframes employeePageLoad {
            from {
                transform: translateX(-76%);
            }
            to {
                transform: translateX(0);
            }
        }

        @media (max-width: 760px) {
            .employee-quest-hero {
                grid-template-columns: 1fr;
            }
        }
        
        .employee-self-avatar {
            display: inline-flex;
            width: 4.25rem;
            height: 4.25rem;
            flex: 0 0 auto;
            align-items: center;
            justify-content: center;
            overflow: hidden;
            border-radius: 1rem;
            background: linear-gradient(135deg, var(--indigo-600), var(--blue-600));
            color: #fff;
            font-size: 1.25rem;
            font-weight: 800;
        }

        .emp-dashboard-cards-grid {
            display: grid;
            gap: 1.5rem;
            grid-template-columns: 1fr;
        }

        @media (min-width: 768px) {
            .emp-dashboard-cards-grid {
                grid-template-columns: repeat(3, minmax(0, 1fr));
            }
        }

        .employee-earnings-chart {
            position: relative;
            overflow: hidden;
            min-height: 18rem;
            border-radius: .9rem;
            background: linear-gradient(180deg, #f8fafc 0%, #eef2ff 100%);
            padding: 1rem .75rem .75rem;
        }

        .employee-earnings-svg {
            display: block;
            width: 100%;
            height: auto;
            min-height: 14.5rem;
        }

        .employee-earnings-grid-line {
            stroke: rgba(148, 163, 184, .35);
            stroke-dasharray: 5 7;
        }

        .employee-earnings-area {
            fill: url(#employeeGrowthAreaGradient);
            opacity: 0;
            animation: employeeGraphArea .9s .35s ease-out forwards;
        }

        .employee-earnings-line {
            fill: none;
            stroke: url(#employeeGrowthLineGradient);
            stroke-linecap: round;
            stroke-linejoin: round;
            stroke-width: 5;
            filter: drop-shadow(0 10px 14px rgba(79, 70, 229, .2));
            stroke-dasharray: 1;
            stroke-dashoffset: 1;
            animation: employeeGraphDraw 1.15s .12s cubic-bezier(.2, .72, .2, 1) forwards;
        }

        .employee-earnings-point {
            opacity: 0;
            transform-box: fill-box;
            transform-origin: center;
            animation: employeeGraphPoint .34s ease-out forwards;
        }

        .employee-earnings-coin-image {
            filter: drop-shadow(0 5px 9px rgba(146, 64, 14, .28));
        }

        .employee-earnings-value,
        .employee-earnings-label {
            font-size: .78rem;
            font-weight: 800;
            paint-order: stroke;
            stroke: #fff;
            stroke-linejoin: round;
            stroke-width: 5;
        }

        .employee-earnings-value {
            fill: #92400e;
        }

        .employee-earnings-label {
            fill: #475569;
        }

        @keyframes employeeGraphDraw {
            to {
                stroke-dashoffset: 0;
            }
        }

        @keyframes employeeGraphArea {
            to {
                opacity: 1;
            }
        }

        @keyframes employeeGraphPoint {
            from {
                opacity: 0;
                transform: scale(.45);
            }
            to {
                opacity: 1;
                transform: scale(1);
            }
        }

        @media (prefers-reduced-motion: reduce) {
            .employee-earnings-area,
            .employee-earnings-line,
            .employee-earnings-point,
            .employee-game-theme #editProfileModal[open],
            .employee-game-theme.is-changing-view::after {
                animation: none !important;
                opacity: 1;
                stroke-dashoffset: 0;
            }
        }

        .employee-earnings-empty {
            min-height: 18rem;
            display: flex;
            align-items: center;
            justify-content: center;
            color: #475569;
            font-weight: 800;
        }

        @media (max-width: 640px) {
            .employee-earnings-chart {
                min-height: 15rem;
                padding: .75rem .35rem .5rem;
            }
        }

        .emp-table-controls {
            display: flex;
            align-items: center;
            justify-content: space-between;
            gap: 1rem;
        }

        @media (max-width: 640px) {
            .emp-table-controls {
                flex-direction: column;
                align-items: flex-start;
            }
        }

        .emp-table-controls-right {
            display: flex;
            align-items: center;
            gap: 1rem;
            flex-wrap: wrap;
            width: 100%;
            justify-content: flex-start;
        }

        @media (min-width: 640px) {
            .emp-table-controls-right {
                width: auto;
                justify-content: flex-end;
            }
        }

        .emp-search-container {
            position: relative;
            flex-grow: 1;
            min-width: 15rem;
        }

        @media (min-width: 640px) {
            .emp-search-container {
                max-width: 18rem;
            }
        }

        .emp-search-input {
            width: 100%;
            border: 1px solid #e2e8f0;
            border-radius: 0.5rem;
            padding: 0.4rem 2rem 0.4rem 2.2rem;
            font-size: 0.875rem;
            outline: none;
            transition: all 0.2s;
            color: #334155;
        }

        .emp-search-input:focus {
            border-color: #6366f1;
            box-shadow: 0 0 0 2px rgba(99, 102, 241, 0.2);
        }

        .employee-report-filter-card,
        .employee-report-table-card {
            overflow: hidden;
            border: 1px solid #dbe3ef;
            border-radius: 1rem;
            background: #fff;
            box-shadow: 0 18px 45px rgba(15, 23, 42, .06);
        }

        .employee-report-filter-card {
            padding: 1.15rem 1.25rem;
        }

        .employee-report-filter-grid {
            display: grid;
            grid-template-columns: minmax(14rem, 27rem) minmax(0, 1fr);
            align-items: center;
            gap: 1.5rem;
        }

        .employee-report-label {
            margin-bottom: .45rem;
            display: flex;
            align-items: center;
            gap: .45rem;
            color: #1e3a5f;
            font-size: .76rem;
            font-weight: 800;
            line-height: 1;
            text-transform: uppercase;
        }

        .employee-report-select {
            width: 100%;
            min-height: 2.9rem;
            border: 1px solid #93c5fd;
            border-radius: .7rem;
            background: #fff;
            padding: 0 .95rem;
            color: #020617;
            font-size: .9rem;
            font-weight: 700;
            outline: none;
            transition: border-color .2s ease, box-shadow .2s ease;
        }

        .employee-report-select:focus {
            border-color: #2563eb;
            box-shadow: 0 0 0 3px rgba(37, 99, 235, .16);
        }

        .employee-report-filter-note {
            max-width: 29rem;
            color: #64748b;
            font-size: .92rem;
            font-weight: 700;
            line-height: 1.45;
        }

        .employee-report-table-toolbar {
            display: flex;
            justify-content: flex-end;
            padding: 1.25rem 1.25rem .65rem;
        }

        .employee-report-export {
            display: inline-flex;
            min-height: 2.5rem;
            align-items: center;
            justify-content: center;
            gap: .45rem;
            border: 1px solid #bfdbfe;
            border-radius: .65rem;
            padding: 0 .95rem;
            color: #2563eb;
            font-size: .9rem;
            font-weight: 800;
            transition: background .2s ease, opacity .2s ease;
        }

        .employee-report-export:hover {
            background: #eff6ff;
        }

        .employee-report-table {
            width: 100%;
            border-collapse: collapse;
            color: #334155;
            font-size: .9rem;
        }

        .employee-report-table thead {
            border-bottom: 1px solid #dbe3ef;
            background: #f8fafc;
            color: #334155;
            font-size: .8rem;
            font-weight: 800;
        }

        .employee-report-table th,
        .employee-report-table td {
            padding: 1rem 1.25rem;
            text-align: left;
            white-space: nowrap;
        }

        .employee-report-table tbody tr {
            border-bottom: 1px solid #edf2f7;
        }

        .employee-report-table tbody tr:hover {
            background: #f8fafc;
        }

        .employee-report-table .is-money {
            text-align: right;
            font-weight: 800;
        }

        .employee-report-coin-value {
            display: inline-flex;
            align-items: center;
            justify-content: flex-end;
            gap: .35rem;
            min-width: 0;
        }

        .employee-report-coin-icon {
            width: 1.15rem;
            height: 1.15rem;
            flex: 0 0 auto;
            object-fit: contain;
        }

        .employee-report-table .is-paid {
            color: #059669;
        }

        .employee-report-table .is-pending {
            color: #dc2626;
        }

        .employee-report-empty {
            padding: 2.35rem 1.25rem;
            border-bottom: 1px solid #edf2f7;
            color: #64748b;
            font-weight: 800;
            text-align: center;
        }

        .employee-report-totals td {
            background: #fff;
            color: #0f172a;
            font-weight: 900;
        }

        @media (max-width: 768px) {
            .employee-report-filter-grid {
                grid-template-columns: 1fr;
            }

            .employee-report-filter-note {
                max-width: none;
            }
        }

        @media (max-width: 640px) {
            .employee-report-table-toolbar {
                justify-content: stretch;
            }

            .employee-report-export {
                width: 100%;
            }

            .employee-report-table,
            .employee-report-table thead,
            .employee-report-table tbody,
            .employee-report-table th,
            .employee-report-table td,
            .employee-report-table tr {
                display: block;
            }

            .employee-report-table thead {
                display: none;
            }

            .employee-report-table tbody tr {
                padding: .85rem 1rem;
            }

            .employee-report-table td {
                display: flex;
                justify-content: space-between;
                gap: 1rem;
                padding: .45rem 0;
                white-space: normal;
                text-align: right;
            }

            .employee-report-table td::before {
                content: attr(data-label);
                color: #64748b;
                font-weight: 800;
                text-align: left;
            }

            .employee-report-table .is-money {
                text-align: right;
            }
        }

        .emp-search-icon {
            position: absolute;
            left: 0.6rem;
            top: 50%;
            transform: translateY(-50%);
            color: #94a3b8;
            width: 1rem;
            height: 1rem;
            pointer-events: none;
            display: flex;
            align-items: center;
        }

        .emp-search-clear {
            position: absolute;
            right: 0.5rem;
            top: 50%;
            transform: translateY(-50%);
            color: #94a3b8;
            background: none;
            border: none;
            cursor: pointer;
            align-items: center;
            justify-content: center;
            padding: 0.2rem;
            border-radius: 9999px;
            display: none;
        }

        .emp-search-clear:hover {
            background-color: #f1f5f9;
            color: #475569;
        }

        .emp-search-clear.is-visible {
            display: flex;
        }

        .employee-self-avatar img {
            width: 100%;
            height: 100%;
            border-radius: inherit;
            object-fit: cover;
        }

        /* Profile Styles */
        .employee-profile-layout {
            display: grid;
            align-items: stretch;
            grid-template-columns: minmax(16rem, 20rem) minmax(0, 1fr);
            gap: 1rem;
        }

        .employee-summary-card,
        .employee-info-card {
            border: 1px solid #dce3ec;
            border-radius: .75rem;
            background: #fff;
            box-shadow: 0 10px 24px rgba(15, 23, 42, .045);
        }

        .employee-summary-card {
            display: flex;
            min-height: 23.5rem;
            flex-direction: column;
            align-items: center;
            justify-content: center;
            padding: 2rem;
            text-align: center;
        }

        .employee-avatar-circle {
            display: inline-flex;
            width: 6.5rem;
            height: 6.5rem;
            align-items: center;
            justify-content: center;
            border-radius: 50%;
            background: linear-gradient(135deg, var(--indigo-600), var(--blue-600));
            color: #fff;
            font-size: 2rem;
            font-weight: 800;
            overflow: hidden;
        }

        .employee-avatar-circle img {
            width: 100%;
            height: 100%;
            border-radius: inherit;
            object-fit: cover;
        }

        .employee-photo-form {
            margin: 0;
            position: relative;
        }
        
        .avatar-upload-label {
            cursor: pointer;
            position: relative;
            display: inline-block;
        }
        
        .avatar-upload-cue {
            position: absolute;
            right: 0;
            bottom: 0;
            display: inline-flex;
            width: 2.2rem;
            height: 2.2rem;
            align-items: center;
            justify-content: center;
            border: 3px solid #fff;
            border-radius: 50%;
            background: #0f172a;
            color: #fff;
            transition: transform .18s ease;
        }
        
        .avatar-upload-label:hover .avatar-upload-cue {
            transform: scale(1.08);
            background: var(--indigo-600);
        }
        
        .avatar-upload-input {
            position: absolute;
            width: 1px;
            height: 1px;
            padding: 0;
            margin: -1px;
            overflow: hidden;
            clip: rect(0, 0, 0, 0);
            white-space: nowrap;
            border-width: 0;
        }

        .employee-summary-card h2 {
            margin: 1.25rem 0 .3rem;
            color: #111827;
            font-size: 1.35rem;
            font-weight: 800;
        }

        .employee-role-line {
            margin: 0;
            color: #475569;
            font-size: .9rem;
            font-weight: 600;
        }

        .employee-info-card {
            display: flex;
            flex-direction: column;
            min-height: 23.5rem;
            padding: 1.7rem 2rem;
        }

        .employee-info-inner {
            display: flex;
            flex: 1;
            align-items: center;
        }

        .employee-detail-list {
            display: grid;
            gap: .8rem;
            width: 100%;
            max-width: 42rem;
            margin: 0;
        }

        .employee-detail-row {
            display: grid;
            grid-template-columns: 9rem minmax(0, 1fr);
            gap: 1.25rem;
            align-items: start;
        }

        .employee-detail-row dt {
            color: #1f2937;
            font-size: .92rem;
            font-weight: 800;
        }

        .employee-detail-row dd {
            margin: 0;
            color: #334155;
            font-size: .9rem;
            line-height: 1.45;
            overflow-wrap: anywhere;
            white-space: pre-line;
        }

        .employee-spinning-coin-wrap {
            display: inline-flex;
            width: 4rem;
            height: 4rem;
            align-items: center;
            justify-content: center;
            border-radius: .9rem;
            background: radial-gradient(circle at 30% 25%, #fff7ad 0, #fde68a 28%, #f59e0b 72%, #b45309 100%);
            box-shadow: inset 0 0 0 1px rgba(180, 83, 9, .18), 0 14px 28px rgba(245, 158, 11, .24);
            perspective: 700px;
        }

        .employee-spinning-coin {
            width: 3rem;
            height: 3rem;
            animation: employeeCoinSpin 1.45s linear infinite;
            filter: drop-shadow(0 8px 10px rgba(146, 64, 14, .24));
            transform-origin: 50% 50%;
            transform-style: preserve-3d;
        }

        @keyframes employeeCoinSpin {
            0% {
                transform: rotateY(0deg);
            }

            100% {
                transform: rotateY(360deg);
            }
        }
        
        .project-status-badge {
            display: inline-flex;
            align-items: center;
            border-radius: 9999px;
            padding: .25rem .75rem;
            font-size: .75rem;
            font-weight: 700;
            white-space: nowrap;
        }
        
        .project-status-badge::before {
            width: .35rem;
            height: .35rem;
            margin-right: .35rem;
            border-radius: 50%;
            background: currentColor;
            content: "";
        }
        
        .project-status-badge.is-unassigned {
            background: #f1f5f9;
            color: #64748b;
        }
        
        .project-status-badge.is-ongoing {
            background: #eff6ff;
            color: #2563eb;
        }
        
        .project-status-badge.is-in-process {
            background: #fffbeb;
            color: #d97706;
        }
        
        .project-status-badge.is-on-hold {
            background: #fef2f2;
            color: #dc2626;
        }
        
        .project-status-badge.is-completed {
            background: #ecfdf5;
            color: #059669;
        }

        @media (max-width: 900px) {
            .employee-profile-layout {
                grid-template-columns: 1fr;
            }

            .employee-summary-card,
            .employee-info-card {
                min-height: auto;
            }
        }

        @media (max-width: 560px) {
            .employee-detail-row {
                grid-template-columns: 1fr;
                gap: .25rem;
            }

            .employee-info-card {
                padding: 1.25rem;
            }
        }
    </style>
</head>
<body class="admin-shell employee-dashboard-accent bg-white text-slate-800">
    <div class="flex min-h-screen">
        <aside id="admin-sidebar" class="app-sidebar hidden w-64 flex-col border-r border-slate-200 bg-white lg:flex">
            <div class="sidebar-brand border-b border-slate-200">
                <h1 class="sidebar-brand-logo">
                    <img src="assets/logo (1).png" alt="Roriri Software Solutions" class="brand-logo brand-logo-sidebar">
                </h1>
            </div>

            <nav class="flex-1 space-y-1 p-4">
                <a href="employee_dashboard.php?view=dashboard" class="nav-button block w-full rounded-lg px-4 py-3 text-left text-sm font-medium transition <?= $activeView === 'dashboard' ? 'bg-indigo-50 text-indigo-700' : 'text-slate-600 hover:bg-slate-50 hover:text-slate-900'; ?>">
                    <span class="inline-flex items-center gap-3"><i data-lucide="layout-dashboard" class="h-5 w-5"></i>Dashboard</span>
                </a>
                <a href="employee_dashboard.php?view=profile" class="nav-button block w-full rounded-lg px-4 py-3 text-left text-sm font-medium transition <?= $activeView === 'profile' ? 'bg-indigo-50 text-indigo-700' : 'text-slate-600 hover:bg-slate-50 hover:text-slate-900'; ?>">
                    <span class="inline-flex items-center gap-3"><i data-lucide="user" class="h-5 w-5"></i>Profile</span>
                </a>
                <a href="employee_dashboard.php?view=projects" class="nav-button block w-full rounded-lg px-4 py-3 text-left text-sm font-medium transition <?= $activeView === 'projects' ? 'bg-indigo-50 text-indigo-700' : 'text-slate-600 hover:bg-slate-50 hover:text-slate-900'; ?>">
                    <span class="inline-flex items-center gap-3"><i data-lucide="briefcase-business" class="h-5 w-5"></i>Assigned Projects</span>
                </a>
                <a href="employee_dashboard.php?view=chat" class="nav-button block w-full rounded-lg px-4 py-3 text-left text-sm font-medium transition <?= $activeView === 'chat' ? 'bg-indigo-50 text-indigo-700' : 'text-slate-600 hover:bg-slate-50 hover:text-slate-900'; ?>">
                    <span class="inline-flex items-center gap-3"><i data-lucide="message-square" class="h-5 w-5"></i>Chat</span>
                </a>
                <a href="employee_dashboard.php?view=report" class="nav-button block w-full rounded-lg px-4 py-3 text-left text-sm font-medium transition <?= $activeView === 'report' ? 'bg-indigo-50 text-indigo-700' : 'text-slate-600 hover:bg-slate-50 hover:text-slate-900'; ?>">
                    <span class="inline-flex items-center gap-3"><i data-lucide="bar-chart-2" class="h-5 w-5"></i>Report</span>
                </a>
            </nav>

            <div class="border-t border-slate-200 p-4">
                <a href="logout.php" class="inline-flex items-center gap-2 text-sm font-medium text-slate-600 transition hover:text-indigo-600">
                    <i data-lucide="log-out" class="h-4 w-4"></i>Logout
                </a>
            </div>
        </aside>
        <div class="sidebar-overlay" data-sidebar-close aria-hidden="true"></div>

        <div class="app-content flex min-h-screen flex-1 flex-col">
            <header class="app-header flex flex-wrap items-center justify-between gap-4 border-b border-slate-200 bg-white px-4 py-4 sm:px-8">
                <div class="flex items-center gap-4">
                    <button type="button" class="mobile-sidebar-toggle" data-sidebar-toggle aria-label="Open navigation" aria-controls="admin-sidebar" aria-expanded="false">
                        <i data-lucide="menu" class="h-5 w-5"></i>
                    </button>
                    <div>
                        <h2 id="page-title" class="text-xl font-bold text-slate-800"><?= $activeView === 'dashboard' ? 'Dashboard' : ($activeView === 'projects' ? 'Assigned Projects' : ($activeView === 'chat' ? 'Chat' : ($activeView === 'report' ? 'Reports' : 'My Profile'))) ?></h2>
                        <p class="mt-0.5 text-sm text-slate-500">Welcome back, <?= e($employeeName); ?></p>
                    </div>
                </div>
                <div class="flex items-center gap-3">
                    <a href="employee_dashboard.php?view=profile" class="admin-profile-trigger">
                        <?= profilePhotoMarkup($employee['profile_photo'] ?? null, $employeeInitials, 'admin-profile-avatar', $employeeName); ?>
                        <span class="admin-profile-copy">
                            <span class="admin-profile-name"><?= e($employeeName); ?></span>
                            <span class="admin-profile-role"><i data-lucide="user-check" class="h-4 w-4"></i>Employee</span>
                        </span>
                        <span class="admin-profile-cue"><i data-lucide="user-round-cog" class="h-4 w-4"></i></span>
                    </a>
                    <a href="logout.php" class="rounded-lg p-2 text-slate-600 transition hover:bg-slate-100" title="Logout" aria-label="Logout">
                        <i data-lucide="log-out" class="h-5 w-5"></i>
                    </a>
                </div>
            </header>

            <nav class="mobile-view-nav" aria-label="Employee sections">
                <a href="employee_dashboard.php?view=dashboard" class="nav-button rounded-lg px-4 py-2 text-sm font-medium transition <?= $activeView === 'dashboard' ? 'bg-indigo-50 text-indigo-700' : 'text-slate-600 hover:bg-slate-50 hover:text-slate-900'; ?>">
                    <span class="inline-flex items-center gap-2"><i data-lucide="layout-dashboard" class="h-4 w-4"></i>Dashboard</span>
                </a>
                <a href="employee_dashboard.php?view=profile" class="nav-button rounded-lg px-4 py-2 text-sm font-medium transition <?= $activeView === 'profile' ? 'bg-indigo-50 text-indigo-700' : 'text-slate-600 hover:bg-slate-50 hover:text-slate-900'; ?>">
                    <span class="inline-flex items-center gap-2"><i data-lucide="user" class="h-4 w-4"></i>Profile</span>
                </a>
                <a href="employee_dashboard.php?view=projects" class="nav-button rounded-lg px-4 py-2 text-sm font-medium transition <?= $activeView === 'projects' ? 'bg-indigo-50 text-indigo-700' : 'text-slate-600 hover:bg-slate-50 hover:text-slate-900'; ?>">
                    <span class="inline-flex items-center gap-2"><i data-lucide="briefcase-business" class="h-4 w-4"></i>Assigned Projects</span>
                </a>
                <a href="employee_dashboard.php?view=chat" class="nav-button rounded-lg px-4 py-2 text-sm font-medium transition <?= $activeView === 'chat' ? 'bg-indigo-50 text-indigo-700' : 'text-slate-600 hover:bg-slate-50 hover:text-slate-900'; ?>">
                    <span class="inline-flex items-center gap-2"><i data-lucide="message-square" class="h-4 w-4"></i>Chat</span>
                </a>
                <a href="employee_dashboard.php?view=report" class="nav-button rounded-lg px-4 py-2 text-sm font-medium transition <?= $activeView === 'report' ? 'bg-indigo-50 text-indigo-700' : 'text-slate-600 hover:bg-slate-50 hover:text-slate-900'; ?>">
                    <span class="inline-flex items-center gap-2"><i data-lucide="bar-chart-2" class="h-4 w-4"></i>Report</span>
                </a>
                <a href="logout.php" class="mobile-logout-link">
                    <i data-lucide="log-out" class="h-4 w-4"></i>Logout
                </a>
            </nav>

            <main class="flex-1 p-4 sm:p-8">
                <?php if ($flash): ?>
                    <div class="mb-6 rounded-xl border px-4 py-3 text-sm <?= $flash['type'] === 'success' ? 'border-emerald-200 bg-emerald-50 text-emerald-800' : 'border-rose-200 bg-rose-50 text-rose-800'; ?>">
                        <?= e($flash['message']); ?>
                    </div>
                <?php endif; ?>

                <?php if ($activeView === 'dashboard'): ?>
                    <section id="dashboard-view" class="space-y-6">
                        <div class="dashboard-report-filter">
                            <nav class="dashboard-range-tabs" aria-label="Employee dashboard range">
                                <?php foreach ($dashboardRangeOptions as $rangeKey => $rangeOption): ?>
                                    <?php
                                        $isActiveRange = $dashboardRange === $rangeKey;
                                        $rangeQuery = [
                                            'view' => 'dashboard',
                                            'range' => $rangeKey,
                                        ];
                                        if ($rangeKey === 'monthly') {
                                            $rangeQuery['month'] = $dashboardMonthValue;
                                        }
                                        $rangeUrl = 'employee_dashboard.php?' . http_build_query($rangeQuery);
                                    ?>
                                    <a href="<?= e($rangeUrl); ?>" class="dashboard-range-tab <?= $isActiveRange ? 'is-active' : ''; ?>" <?= $isActiveRange ? 'aria-current="page"' : ''; ?>>
                                        <i data-lucide="<?= e((string) $rangeOption['icon']); ?>" class="h-4 w-4"></i>
                                        <?= e((string) $rangeOption['label']); ?>
                                    </a>
                                <?php endforeach; ?>
                            </nav>
                            <?php if ($dashboardRange === 'monthly'): ?>
                                <form method="GET" action="employee_dashboard.php" class="dashboard-month-form">
                                    <input type="hidden" name="view" value="dashboard">
                                    <input type="hidden" name="range" value="monthly">
                                    <label for="dashboard-month">Month</label>
                                    <input type="month" id="dashboard-month" name="month" value="<?= e($dashboardMonthValue); ?>" onchange="this.form.submit()">
                                    <button type="submit">Apply</button>
                                </form>
                            <?php endif; ?>
                        </div>

                        <div class="emp-dashboard-cards-grid">
                            <article class="rounded-xl border border-slate-200 bg-white p-6 shadow-sm flex items-center gap-4">
                                <div class="inline-flex rounded-lg bg-indigo-50 p-4 text-indigo-600">
                                    <i data-lucide="briefcase" class="h-8 w-8"></i>
                                </div>
                                <div>
                                    <h3 class="mb-1 text-sm font-medium text-slate-600"><?= e($dashboardMetricPrefix); ?> Projects Assigned</h3>
                                    <p class="text-3xl font-bold text-slate-800"><?= e((string) $totalAssigned); ?></p>
                                </div>
                            </article>
                            <article class="rounded-xl border border-slate-200 bg-white p-6 shadow-sm flex items-center gap-4">
                                <div class="inline-flex rounded-lg bg-emerald-50 p-4 text-emerald-600">
                                    <i data-lucide="check-circle" class="h-8 w-8"></i>
                                </div>
                                <div>
                                    <h3 class="mb-1 text-sm font-medium text-slate-600"><?= e($dashboardMetricPrefix); ?> Projects Completed</h3>
                                    <p class="text-3xl font-bold text-slate-800"><?= e((string) $totalCompleted); ?></p>
                                </div>
                            </article>
                            <article class="rounded-xl border border-amber-200 bg-white p-6 shadow-sm flex items-center gap-4">
                                <div class="employee-spinning-coin-wrap" aria-hidden="true">
                                    <img src="assets/reward-coin.svg" alt="" class="employee-spinning-coin">
                                </div>
                                <div>
                                    <h3 class="mb-1 text-sm font-medium text-slate-600"><?= e($dashboardMetricPrefix); ?> Coins Earned</h3>
                                    <p class="text-3xl font-bold text-slate-800"><?= number_format($totalCoinsThisMonth, 2); ?></p>
                                </div>
                            </article>
                        </div>

                        <article class="employee-quest-hero">
                            <div>
                                <span class="employee-quest-kicker">
                                    <i data-lucide="sparkles" class="h-4 w-4"></i>
                                    <?= e($dashboardMissionLevel); ?>
                                </span>
                                <h1 class="employee-quest-title">Great progress, <?= e($employeeName); ?></h1>
                                <p class="employee-quest-copy">
                                    Every completed project moves the team forward. Keep the momentum going.
                                </p>
                            </div>
                            <div class="employee-xp-card">
                                <div class="employee-xp-meta">
                                    <span>Completion Progress</span>
                                    <span><?= e(number_format($dashboardCompletionRate, 0)); ?>%</span>
                                </div>
                                <div class="employee-xp-track" aria-hidden="true">
                                    <div class="employee-xp-fill" style="width: <?= e(number_format($dashboardCompletionRate, 2, '.', '')); ?>%;"></div>
                                </div>
                                <p class="employee-xp-note">
                                    <?= e((string) $totalCompleted); ?> of <?= e((string) $totalAssigned); ?> assigned projects completed in this range.
                                </p>
                            </div>
                        </article>

                        <article class="rounded-xl border border-slate-200 bg-white p-6 shadow-sm">
                            <div class="mb-5 flex flex-col gap-2 sm:flex-row sm:items-center sm:justify-between">
                                <div>
                                    <h3 class="text-lg font-bold text-slate-800">Last 6 Months Earnings</h3>
                                </div>
                            </div>
                            <div class="employee-earnings-chart" role="img" aria-label="Last six months coin earnings growth line chart">
                                <?php if ($maxMonthlyEarnings > 0): ?>
                                    <svg class="employee-earnings-svg" viewBox="0 0 604 244" preserveAspectRatio="none" aria-hidden="true">
                                        <defs>
                                            <linearGradient id="employeeGrowthAreaGradient" x1="0" y1="0" x2="0" y2="1">
                                                <stop offset="0%" stop-color="#22d3ee" stop-opacity=".38" />
                                                <stop offset="54%" stop-color="#a3e635" stop-opacity=".18" />
                                                <stop offset="100%" stop-color="#fb7185" stop-opacity=".04" />
                                            </linearGradient>
                                            <linearGradient id="employeeGrowthLineGradient" x1="0" y1="0" x2="1" y2="0">
                                                <stop offset="0%" stop-color="#22d3ee" />
                                                <stop offset="48%" stop-color="#a3e635" />
                                                <stop offset="100%" stop-color="#fbbf24" />
                                            </linearGradient>
                                        </defs>
                                        <line class="employee-earnings-grid-line" x1="42" y1="50" x2="562" y2="50" />
                                        <line class="employee-earnings-grid-line" x1="42" y1="105" x2="562" y2="105" />
                                        <line class="employee-earnings-grid-line" x1="42" y1="160" x2="562" y2="160" />
                                        <line x1="42" y1="214" x2="562" y2="214" stroke="rgba(71, 85, 105, .24)" stroke-width="2" />
                                        <polygon class="employee-earnings-area" points="<?= e($growthAreaPolygon); ?>" />
                                        <polyline class="employee-earnings-line" points="<?= e(implode(' ', $growthLinePoints)); ?>" pathLength="1" />
                                        <?php foreach ($growthPointData as $pointIndex => $point): ?>
                                            <g class="employee-earnings-point" style="animation-delay: <?= e(number_format(.42 + ($pointIndex * .1), 2, '.', '')); ?>s">
                                                <title><?= e($point['display'] . ': ' . number_format((float) $point['coins'], 2) . ' coins'); ?></title>
                                                <image class="employee-earnings-coin-image" href="assets/reward-coin.svg" x="<?= e(number_format((float) $point['x'] - 11, 2, '.', '')); ?>" y="<?= e(number_format((float) $point['y'] - 11, 2, '.', '')); ?>" width="22" height="22" />
                                                <text class="employee-earnings-value" x="<?= e(number_format((float) $point['x'], 2, '.', '')); ?>" y="<?= e(number_format(max(18, (float) $point['y'] - 16), 2, '.', '')); ?>" text-anchor="middle"><?= number_format((float) $point['coins'], 2); ?></text>
                                                <text class="employee-earnings-label" x="<?= e(number_format((float) $point['x'], 2, '.', '')); ?>" y="236" text-anchor="middle"><?= e((string) $point['label']); ?></text>
                                            </g>
                                        <?php endforeach; ?>
                                    </svg>
                                <?php else: ?>
                                    <div class="employee-earnings-empty">No earnings recorded in the last 6 months</div>
                                <?php endif; ?>
                            </div>
                        </article>
                    </section>
                <?php endif; ?>

                <?php if ($activeView === 'projects'): ?>
                    <section id="projects-view" class="space-y-6">
                        <div class="overflow-hidden rounded-xl border border-slate-200 bg-white shadow-sm">
                            <div class="border-b border-slate-200 p-5 emp-table-controls">
                                <h2 class="text-lg font-semibold text-slate-800 m-0">My Assigned Projects</h2>
                                <div class="emp-table-controls-right">
                                    <div class="flex items-center gap-2">
                                        <label class="text-sm text-slate-600 font-medium">Show:</label>
                                        <select id="emp-project-per-page" class="rounded-lg border border-slate-200 px-3 py-1.5 text-sm outline-none focus:border-indigo-500 text-slate-700 bg-white">
                                            <option value="5">5</option>
                                            <option value="10" selected>10</option>
                                            <option value="25">25</option>
                                            <option value="all">All</option>
                                        </select>
                                    </div>
                                    <div class="emp-search-container">
                                        <span class="emp-search-icon"><i data-lucide="search" class="h-4 w-4"></i></span>
                                        <input type="text" id="emp-project-search" placeholder="Search projects..." class="emp-search-input">
                                        <button type="button" id="emp-project-search-clear" class="emp-search-clear" title="Clear search">
                                            <i data-lucide="x" class="h-3 w-3"></i>
                                        </button>
                                    </div>
                                </div>
                            </div>
                            <div class="overflow-x-auto">
                                <table id="emp-projects-table" class="w-full text-left">
                                    <thead class="bg-slate-50 text-xs font-semibold uppercase tracking-wider text-slate-600 border-b border-slate-200">
                                        <tr>
                                            <th class="px-5 py-4">S.No</th>
                                            <th class="px-5 py-4">Project</th>
                                            <th class="px-5 py-4">Client</th>
                                            <th class="px-5 py-4">Start Date</th>
                                            <th class="px-5 py-4">Deadline</th>
                                            <th class="px-5 py-4">Status</th>
                                        </tr>
                                    </thead>
                                    <tbody class="divide-y divide-slate-200">
                                        <?php if (!$assignedProjectsList): ?>
                                            <tr id="emp-projects-empty-row">
                                                <td colspan="6" class="px-5 py-8 text-center text-sm text-slate-500">No projects assigned yet.</td>
                                            </tr>
                                        <?php endif; ?>
                                        <tr id="emp-projects-no-results" class="hidden">
                                            <td colspan="6" class="px-5 py-8 text-center text-sm text-slate-500">No projects match your search.</td>
                                        </tr>
                                        <?php foreach ($assignedProjectsList as $row): ?>
                                            <?php if (!$row['project_name']) { continue; } ?>
                                            <tr class="emp-project-row transition hover:bg-slate-50">
                                                <td class="px-5 py-4 text-sm text-slate-600 emp-project-sl-no"></td>
                                                <td class="px-5 py-4">
                                                    <div class="flex items-center gap-2">
                                                        <i data-lucide="folder-open" class="h-4 w-4 text-indigo-600"></i>
                                                        <span class="text-sm font-medium text-slate-800"><?= e((string) $row['project_name']); ?></span>
                                                    </div>
                                                </td>
                                                <td class="px-5 py-4 text-sm text-slate-800 font-medium"><?= e((string) $row['client_name']); ?></td>
                                                <td class="px-5 py-4 text-sm text-slate-600">
                                                    <?= e($row['assigned_date'] ? date('Y-m-d h:i A', strtotime($row['assigned_date'])) : '—'); ?>
                                                </td>
                                                <td class="px-5 py-4">
                                                    <span class="rounded-full bg-emerald-50 px-3 py-1 text-xs font-medium text-emerald-700"><?= e($row['deadline'] ?? '—'); ?></span>
                                                </td>
                                                <td class="px-5 py-4">
                                                    <span class="project-status-badge <?= e(projectStatusClassLocal((string) $row['status'])); ?>"><?= e(projectStatusLabelLocal((string) $row['status'])); ?></span>
                                                </td>
                                            </tr>
                                        <?php endforeach; ?>
                                    </tbody>
                                </table>
                            </div>
                            <div id="emp-project-pagination" class="flex flex-col sm:flex-row items-center justify-between border-t border-slate-200 p-4 bg-slate-50 gap-4 hidden">
                                <p class="text-sm text-slate-600" id="emp-project-pagination-info"></p>
                                <div class="flex items-center gap-1" id="emp-project-pagination-controls"></div>
                            </div>
                        </div>
                    </section>
                <?php endif; ?>

                <?php if ($activeView === 'chat'): ?>
                    <section id="chat-view" class="space-y-6">
                        <article class="admin-chat-page-panel">
                            <iframe src="<?= e($pinnedChatSrc); ?>" title="Team chat" loading="lazy"></iframe>
                        </article>
                        <article class="hidden min-h-[680px] overflow-hidden rounded-xl border border-slate-800 bg-slate-950 shadow-xl lg:grid-cols-[20rem_minmax(0,1fr)]">
                            <aside class="border-r border-slate-800 bg-slate-950">
                                <div class="flex items-center gap-3 border-b border-slate-800 p-4">
                                    <?= profilePhotoMarkup($employee['profile_photo'] ?? null, $employeeInitials, 'admin-profile-avatar', $employeeName); ?>
                                    <strong class="truncate text-sm text-white"><?= e($employeeName); ?></strong>
                                </div>
                                <div class="p-4">
                                    <label class="flex items-center gap-3 rounded-lg border border-slate-800 bg-slate-950 px-3 py-3 text-slate-300">
                                        <i data-lucide="search" class="h-4 w-4 text-sky-300"></i>
                                        <input type="search" data-chat-search placeholder="Search chats" class="w-full bg-transparent text-sm outline-none placeholder:text-slate-400">
                                    </label>
                                </div>
                                <div class="px-4 pb-2 text-xs font-bold uppercase tracking-wider text-slate-400">Recent chats</div>
                                <div class="max-h-[520px] overflow-y-auto px-3 pb-4">
                                    <?php if ($chatAdminId > 0): ?>
                                        <a data-chat-row href="employee_dashboard.php?view=chat&chat_type=personal" class="flex gap-3 rounded-lg px-3 py-3 transition <?= $chatType === 'personal' ? 'bg-slate-800' : 'hover:bg-slate-900'; ?>">
                                            <?= profilePhotoMarkup($chatAdmin['profile_photo'] ?? null, initials($chatAdminName) ?: 'A', 'employee-table-avatar', $chatAdminName); ?>
                                            <span class="min-w-0 flex-1">
                                                <span class="flex items-center justify-between gap-3">
                                                    <strong class="truncate text-sm text-white"><?= e($chatAdminName); ?></strong>
                                                    <small class="text-xs text-slate-400"><?= $personalChatLast ? e(date('D', strtotime((string) $personalChatLast['created_at']))) : ''; ?></small>
                                                </span>
                                                <span class="block truncate text-xs text-slate-400"><?= e($personalChatLast['message'] ?? 'Project admin'); ?></span>
                                            </span>
                                        </a>
                                    <?php endif; ?>
                                    <?php foreach ($assignedProjectsList as $project): ?>
                                        <?php $last = $projectChatLast[(int) $project['id']] ?? null; ?>
                                        <a data-chat-row href="employee_dashboard.php?view=chat&project_id=<?= e((string) $project['id']); ?>" class="flex gap-3 rounded-lg px-3 py-3 transition <?= $chatType === 'group' && (int) $project['id'] === $chatProjectId ? 'bg-slate-800' : 'hover:bg-slate-900'; ?>">
                                            <span class="flex h-11 w-11 shrink-0 items-center justify-center rounded-full bg-sky-500 text-sm font-bold text-white"><i data-lucide="users" class="h-5 w-5"></i></span>
                                            <span class="min-w-0 flex-1">
                                                <span class="flex items-center justify-between gap-3">
                                                    <strong class="truncate text-sm text-white"><?= e((string) $project['project_name']); ?></strong>
                                                    <small class="text-xs text-slate-400"><?= $last ? e(date('D', strtotime((string) $last['created_at']))) : ''; ?></small>
                                                </span>
                                                <span class="block truncate text-xs text-slate-400"><?= e($last['message'] ?? 'Project group'); ?></span>
                                            </span>
                                        </a>
                                    <?php endforeach; ?>
                                </div>
                            </aside>

                            <div class="flex min-h-[680px] flex-col bg-slate-950">
                                <header class="flex items-center justify-between border-b border-slate-800 px-4 py-3">
                                    <div class="min-w-0">
                                        <h3 class="truncate text-base font-bold text-white"><?= e($chatType === 'group' ? (string) ($selectedChatProject['project_name'] ?? 'Project group') : $chatAdminName); ?></h3>
                                        <p class="text-xs text-slate-400"><?= $chatType === 'group' ? 'Project group' : 'Personal chat'; ?></p>
                                    </div>
                                    <?php if ($chatType === 'group'): ?>
                                        <button type="button" data-open-group-info class="rounded-lg border border-slate-700 p-2 text-slate-300 hover:bg-slate-800" title="Group info"><i data-lucide="users" class="h-5 w-5"></i></button>
                                    <?php endif; ?>
                                </header>
                                <div class="flex-1 space-y-3 overflow-y-auto bg-slate-950 p-4">
                                    <?php if (!$chatMessages): ?>
                                        <p class="mx-auto mt-4 max-w-sm rounded-lg bg-slate-900 px-4 py-3 text-center text-sm text-slate-400">No messages yet.</p>
                                    <?php else: ?>
                                        <?php foreach ($chatMessages as $message): ?>
                                            <?php $isOwnMessage = (int) $message['sender_id'] === $employeeId; ?>
                                            <div class="flex <?= $isOwnMessage ? 'justify-end' : 'justify-start'; ?>">
                                                <div class="max-w-[75%] rounded-xl px-4 py-2 shadow <?= $isOwnMessage ? 'bg-sky-600 text-white' : 'bg-slate-800 text-slate-100'; ?>">
                                                    <div class="mb-1 flex flex-wrap items-center gap-2 text-[11px] <?= $isOwnMessage ? 'text-sky-100' : 'text-slate-400'; ?>">
                                                        <span class="font-semibold"><?= e((string) $message['sender_name']); ?></span>
                                                        <span><?= e(date('d M, h:i A', strtotime((string) $message['created_at']))); ?></span>
                                                    </div>
                                                    <p class="whitespace-pre-line text-sm leading-6"><?= e((string) $message['message']); ?></p>
                                                </div>
                                            </div>
                                        <?php endforeach; ?>
                                    <?php endif; ?>
                                </div>
                                <?php if (($chatType === 'group' && $chatProjectId > 0) || ($chatType === 'personal' && $chatAdminId > 0)): ?>
                                    <form method="POST" class="flex items-end gap-2 border-t border-slate-800 bg-slate-950 p-3">
                                        <input type="hidden" name="csrf_token" value="<?= e($_SESSION['csrf_token']); ?>">
                                        <?php if ($chatType === 'group'): ?>
                                            <input type="hidden" name="action" value="send_project_chat">
                                            <input type="hidden" name="project_id" value="<?= e((string) $chatProjectId); ?>">
                                        <?php else: ?>
                                            <input type="hidden" name="action" value="send_personal_chat">
                                            <input type="hidden" name="admin_id" value="<?= e((string) $chatAdminId); ?>">
                                        <?php endif; ?>
                                        <button type="button" class="rounded-lg border border-slate-700 p-3 text-slate-300"><i data-lucide="mic" class="h-5 w-5"></i></button>
                                        <button type="button" class="rounded-lg border border-slate-700 p-3 text-slate-300"><i data-lucide="paperclip" class="h-5 w-5"></i></button>
                                        <textarea name="message" rows="1" maxlength="1000" required placeholder="Message" class="min-h-[3rem] flex-1 resize-none rounded-2xl border border-slate-800 bg-slate-800 px-4 py-3 text-sm text-white outline-none placeholder:text-slate-400 focus:border-sky-500"></textarea>
                                        <button type="submit" class="rounded-lg bg-sky-500 p-3 text-white transition hover:bg-sky-600"><i data-lucide="send" class="h-5 w-5"></i></button>
                                    </form>
                                <?php endif; ?>
                            </div>
                        </article>
                        <div data-group-info-modal class="fixed inset-0 z-50 hidden items-center justify-center bg-slate-950/80 p-4 backdrop-blur-sm">
                            <div class="w-full max-w-md overflow-hidden rounded-xl border border-slate-800 bg-slate-950 shadow-2xl">
                                <div class="flex items-center justify-between border-b border-slate-800 p-4">
                                    <div>
                                        <h3 class="font-bold text-white">Group info</h3>
                                        <p class="mt-1 text-sm text-slate-400"><?= e((string) ($selectedChatProject['project_name'] ?? 'Project group')); ?> - <?= e((string) (count($chatGroupMembers) + ($chatAdminId > 0 ? 1 : 0))); ?> members</p>
                                    </div>
                                    <button type="button" data-close-group-info class="rounded-lg border border-slate-700 p-2 text-slate-300 hover:bg-slate-800"><i data-lucide="x" class="h-5 w-5"></i></button>
                                </div>
                                <div class="divide-y divide-slate-800">
                                    <?php if ($chatAdminId > 0): ?>
                                        <div class="flex items-center gap-3 p-4">
                                            <?= profilePhotoMarkup($chatAdmin['profile_photo'] ?? null, initials($chatAdminName) ?: 'A', 'employee-table-avatar', $chatAdminName); ?>
                                            <span>
                                                <strong class="block text-sm text-white"><?= e($chatAdminName); ?></strong>
                                                <small class="text-slate-400">Project admin</small>
                                            </span>
                                        </div>
                                    <?php endif; ?>
                                    <?php foreach ($chatGroupMembers as $member): ?>
                                        <div class="flex items-center gap-3 p-4">
                                            <?= profilePhotoMarkup($member['profile_photo'] ?? null, initials((string) $member['name']) ?: 'E', 'employee-table-avatar', (string) $member['name']); ?>
                                            <span>
                                                <strong class="block text-sm text-white"><?= e((string) $member['name']); ?></strong>
                                                <small class="text-slate-400"><?= e((string) ($member['employee_status'] ?: $member['user_id'])); ?></small>
                                            </span>
                                        </div>
                                    <?php endforeach; ?>
                                </div>
                            </div>
                        </div>
                    </section>
                <?php endif; ?>

                <?php if ($activeView === 'profile'): ?>
                    <section class="employee-profile-layout" aria-label="Employee profile details">
                        <article class="employee-summary-card">
                            <form method="POST" enctype="multipart/form-data" class="employee-photo-form">
                                <input type="hidden" name="csrf_token" value="<?= e($_SESSION['csrf_token']); ?>">
                                <input type="hidden" name="action" value="update_profile_photo">
                                <label class="avatar-upload-label" title="Update profile picture" aria-label="Update profile picture">
                                    <?= profilePhotoMarkup($employee['profile_photo'] ?? null, initials($employee['name']) ?: 'E', 'employee-avatar-circle', (string) $employee['name']); ?>
                                    <span class="avatar-upload-cue" aria-hidden="true"><i data-lucide="camera" class="h-4 w-4"></i></span>
                                    <input type="file" name="profile_photo" accept="image/png,image/jpeg,image/webp" required class="avatar-upload-input" data-auto-submit-photo>
                                </label>
                            </form>
                            <h2><?= e($employee['name']); ?></h2>
                            <p class="employee-role-line"><?= e(employeeStatusLabel((string) ($employee['employee_status'] ?? 'Employee'))); ?></p>
                        </article>

                        <article class="employee-info-card">
                            <div class="flex items-center justify-between mb-6">
                                <h3 class="text-lg font-bold text-slate-800">Profile Details</h3>
                                        <button type="button" data-edit-profile-open class="inline-flex items-center gap-2 rounded-lg bg-indigo-50 px-3 py-1.5 text-sm font-semibold text-indigo-700 transition hover:bg-indigo-100">
                                            <i data-lucide="pencil" class="h-4 w-4"></i>Edit
                                        </button>
                            </div>
                            <div class="employee-info-inner">
                                <dl class="employee-detail-list">
                                    <div class="employee-detail-row">
                                        <dt>Company Email</dt>
                                        <dd><?= e(valueOrFallback($employee['email'])); ?></dd>
                                    </div>
                                    <div class="employee-detail-row">
                                        <dt>Personal Email</dt>
                                        <dd><?= e(valueOrFallback($employee['personal_email'])); ?></dd>
                                    </div>
                                    <div class="employee-detail-row">
                                        <dt>Blood Group</dt>
                                        <dd><?= e(valueOrFallback($employee['blood_group'])); ?></dd>
                                    </div>
                                    <div class="employee-detail-row">
                                        <dt>Marital Status</dt>
                                        <dd><?= e(valueOrFallback($employee['marital_status'])); ?></dd>
                                    </div>
                                    <div class="employee-detail-row">
                                        <dt>Mobile</dt>
                                        <dd><?= e(valueOrFallback($employee['phone'])); ?></dd>
                                    </div>
                                    <div class="employee-detail-row">
                                        <dt>Address</dt>
                                        <dd><?= e(valueOrFallback($employee['address'])); ?></dd>
                                    </div>
                                    <div class="employee-detail-row">
                                        <dt>Date Of Birth</dt>
                                        <dd><?= e(formatDateValue($employee['date_of_birth'])); ?></dd>
                                    </div>
                                    <div class="employee-detail-row">
                                        <dt>Joining Date</dt>
                                        <dd><?= e(formatDateValue($employee['joining_date'])); ?></dd>
                                    </div>
                                    <div class="employee-detail-row">
                                        <dt>User ID</dt>
                                        <dd><?= e(valueOrFallback($employee['user_id'])); ?></dd>
                                    </div>
                                    <div class="employee-detail-row">
                                        <dt>Password</dt>
                                        <dd><?= e(valueOrFallback($employee['plain_password'])); ?></dd>
                                    </div>
                                    <div class="employee-detail-row">
                                        <dt>Status</dt>
                                        <dd><?= e(employeeStatusLabel((string) ($employee['employee_status'] ?? 'Employee'))); ?></dd>
                                    </div>
                                </dl>
                            </div>
                        </article>
                    </section>

                    <dialog id="editProfileModal" class="m-auto rounded-xl border border-slate-200 bg-white p-0 shadow-2xl backdrop:bg-slate-900/50 w-full max-w-2xl">
                        <form method="POST" class="flex flex-col max-h-[90vh]">
                            <input type="hidden" name="csrf_token" value="<?= e($_SESSION['csrf_token']); ?>">
                            <input type="hidden" name="action" value="update_profile">
                            
                            <div class="employee-profile-modal-header flex items-center justify-between border-b border-slate-200 px-6 py-4">
                                <h3 class="text-lg font-bold text-slate-800">Edit Profile</h3>
                                <button type="button" data-edit-profile-close class="rounded p-1 text-slate-400 hover:bg-slate-100 hover:text-slate-600 transition" aria-label="Close edit profile">
                                    <i data-lucide="x" class="h-5 w-5"></i>
                                </button>
                            </div>
                            
                            <div class="employee-profile-edit-body overflow-y-auto p-6 space-y-5">
                                <div class="employee-profile-edit-grid grid gap-5 sm:grid-cols-2">
                                    <div class="space-y-1.5">
                                        <label class="text-sm font-semibold text-slate-700">Name</label>
                                        <input type="text" name="name" value="<?= e($employee['name'] ?? '') ?>" required class="w-full rounded-lg border border-slate-300 px-3 py-2 text-sm focus:border-indigo-500 focus:outline-none focus:ring-1 focus:ring-indigo-500">
                                    </div>
                                    <div class="space-y-1.5">
                                        <label class="text-sm font-semibold text-slate-700">Mobile</label>
                                        <input type="tel" name="phone" value="<?= e($employee['phone'] ?? '') ?>" required inputmode="numeric" autocomplete="tel" minlength="10" maxlength="10" pattern="[6-9][0-9]{9}" class="w-full rounded-lg border border-slate-300 px-3 py-2 text-sm focus:border-indigo-500 focus:outline-none focus:ring-1 focus:ring-indigo-500">
                                    </div>
                                </div>
                                <div class="employee-profile-edit-grid grid gap-5 sm:grid-cols-2">
                                    <div class="space-y-1.5">
                                        <label class="text-sm font-semibold text-slate-700">Company Email</label>
                                        <input type="email" name="email" value="<?= e($employee['email'] ?? '') ?>" required class="w-full rounded-lg border border-slate-300 px-3 py-2 text-sm focus:border-indigo-500 focus:outline-none focus:ring-1 focus:ring-indigo-500">
                                    </div>
                                    <div class="space-y-1.5">
                                        <label class="text-sm font-semibold text-slate-700">Personal Email</label>
                                        <input type="email" name="personal_email" value="<?= e($employee['personal_email'] ?? '') ?>" class="w-full rounded-lg border border-slate-300 px-3 py-2 text-sm focus:border-indigo-500 focus:outline-none focus:ring-1 focus:ring-indigo-500">
                                    </div>
                                </div>
                                <div class="employee-profile-edit-grid grid gap-5 sm:grid-cols-2">
                                    <div class="space-y-1.5">
                                        <label class="text-sm font-semibold text-slate-700">Blood Group</label>
                                        <select name="blood_group" class="w-full rounded-lg border border-slate-300 bg-white px-3 py-2 text-sm focus:border-indigo-500 focus:outline-none focus:ring-1 focus:ring-indigo-500">
                                            <option value="">Choose blood group...</option>
                                            <?php foreach (bloodGroupOptions() as $bloodGroup): ?>
                                                <option value="<?= e($bloodGroup); ?>" <?= ($employee['blood_group'] ?? '') === $bloodGroup ? 'selected' : ''; ?>><?= e($bloodGroup); ?></option>
                                            <?php endforeach; ?>
                                        </select>
                                    </div>
                                    <div class="space-y-1.5">
                                        <label class="text-sm font-semibold text-slate-700">Marital Status</label>
                                        <select name="marital_status" class="w-full rounded-lg border border-slate-300 px-3 py-2 text-sm focus:border-indigo-500 focus:outline-none focus:ring-1 focus:ring-indigo-500">
                                            <option value="">Choose status...</option>
                                            <?php $currentMaritalStatus = normalizeMaritalStatus((string) ($employee['marital_status'] ?? '')); ?>
                                            <?php foreach (maritalStatusOptions() as $maritalStatus): ?>
                                                <option value="<?= e($maritalStatus); ?>" <?= $currentMaritalStatus === $maritalStatus ? 'selected' : ''; ?>><?= e($maritalStatus); ?></option>
                                            <?php endforeach; ?>
                                        </select>
                                    </div>
                                </div>
                                <div class="employee-profile-edit-grid grid gap-5 sm:grid-cols-2">
                                    <div class="space-y-1.5">
                                        <label class="text-sm font-semibold text-slate-700">Date Of Birth</label>
                                        <input type="date" name="date_of_birth" value="<?= e($employee['date_of_birth'] ?? '') ?>" class="w-full rounded-lg border border-slate-300 px-3 py-2 text-sm focus:border-indigo-500 focus:outline-none focus:ring-1 focus:ring-indigo-500">
                                    </div>
                                    <div class="space-y-1.5">
                                        <label class="text-sm font-semibold text-slate-700">Address</label>
                                        <textarea name="address" rows="2" class="w-full rounded-lg border border-slate-300 px-3 py-2 text-sm focus:border-indigo-500 focus:outline-none focus:ring-1 focus:ring-indigo-500"><?= e($employee['address'] ?? '') ?></textarea>
                                    </div>
                                </div>
                                <div class="employee-profile-edit-note rounded-lg bg-slate-50 p-4 border border-slate-200">
                                    <p class="text-xs text-slate-500 flex items-center gap-2"><i data-lucide="info" class="h-4 w-4"></i> <span>User ID and Password cannot be modified here. Please contact the administrator.</span></p>
                                </div>
                            </div>
                            
                            <div class="employee-profile-modal-footer flex items-center justify-end gap-3 border-t border-slate-200 px-6 py-4 bg-slate-50 rounded-b-xl">
                                <button type="button" data-edit-profile-close class="rounded-lg px-4 py-2 text-sm font-semibold text-slate-600 transition hover:bg-slate-200">Cancel</button>
                                <button type="submit" class="rounded-lg bg-indigo-600 px-4 py-2 text-sm font-semibold text-white transition hover:bg-indigo-700 shadow-sm">Save Changes</button>
                            </div>
                        </form>
                    </dialog>
                <?php endif; ?>

                <?php if ($activeView === 'report'): ?>
                    <section id="report-view" class="space-y-6">
                        <div>
                            <h1 class="text-3xl font-extrabold text-slate-900">Reports</h1>
                            <p class="mt-1 text-base font-semibold text-slate-500">View earnings by overall, weekly, or monthly range</p>
                        </div>

                        <form method="GET" class="employee-report-filter-card">
                            <input type="hidden" name="view" value="report">
                            <div class="employee-report-filter-grid">
                                <div>
                                    <label for="employee-report-range" class="employee-report-label">
                                        <i data-lucide="filter" class="h-4 w-4"></i>
                                        Report Filter
                                    </label>
                                    <select id="employee-report-range" name="report_range" onchange="this.form.submit()" class="employee-report-select">
                                        <?php foreach ($reportRangeOptions as $rangeKey => $rangeOption): ?>
                                            <option value="<?= e($rangeKey); ?>" <?= $reportRange === $rangeKey ? 'selected' : ''; ?>>
                                                <?= e((string) $rangeOption['label']); ?>
                                            </option>
                                        <?php endforeach; ?>
                                    </select>
                                </div>
                                <div class="employee-report-filter-note">
                                    Select Overall, Weekly, or Monthly to view matching earning details.
                                </div>
                            </div>
                        </form>

                        <article class="employee-report-table-card">
                            <div class="employee-report-table-toolbar">
                                <a href="employee_dashboard.php?<?= e(http_build_query(['view' => 'report', 'report_range' => $reportRange, 'download' => 'csv'])); ?>" class="employee-report-export <?= empty($reportData) ? 'pointer-events-none opacity-50' : ''; ?>" <?= empty($reportData) ? 'aria-disabled="true"' : ''; ?>>
                                    <i data-lucide="download" class="h-4 w-4"></i>
                                    Export CSV
                                </a>
                            </div>

                            <div class="overflow-x-auto">
                                <table class="employee-report-table">
                                    <thead>
                                        <tr>
                                            <th>Project</th>
                                            <th>Module</th>
                                            <th>Task</th>
                                            <th>Level</th>
                                            <th class="is-money">Earned</th>
                                            <th class="is-money">Coins</th>
                                            <th>Earned Date</th>
                                        </tr>
                                    </thead>
                                    <tbody>
                                        <?php if (empty($reportData)): ?>
                                            <tr>
                                                <td colspan="7" class="employee-report-empty">
                                                    No <?= e(strtolower($reportRangeTitle)); ?> earnings found
                                                </td>
                                            </tr>
                                        <?php else: ?>
                                            <?php foreach ($reportData as $project): ?>
                                                <tr>
                                                    <td data-label="Project" class="font-semibold text-slate-900"><?= e((string) $project['project_name']); ?></td>
                                                    <td data-label="Module"><?= e((string) $project['module_name']); ?></td>
                                                    <td data-label="Task"><?= e((string) $project['task_name']); ?></td>
                                                    <td data-label="Level"><?= e((string) $project['level_name']); ?></td>
                                                    <td data-label="Earned" class="is-money is-paid"><?= e(formatEmployeeCurrency($project['earned_amount'])); ?></td>
                                                    <td data-label="Coins" class="is-money">
                                                        <span class="employee-report-coin-value">
                                                            <img src="assets/reward-coin.svg" alt="" class="employee-report-coin-icon">
                                                            <?= number_format((float) $project['earned_coins'], 2); ?>
                                                        </span>
                                                    </td>
                                                    <td data-label="Earned Date"><?= e(formatDateValue((string) $project['earned_at'])); ?></td>
                                                </tr>
                                            <?php endforeach; ?>
                                            <tr class="employee-report-totals">
                                                <td data-label="Project" colspan="4"><?= e($reportRangeTitle); ?> Total (<?= e((string) $reportTotalLevels); ?> level<?= $reportTotalLevels === 1 ? '' : 's'; ?>)</td>
                                                <td data-label="Earned" class="is-money is-paid"><?= e(formatEmployeeCurrency($reportTotalAmount)); ?></td>
                                                <td data-label="Coins" class="is-money">
                                                    <span class="employee-report-coin-value">
                                                        <img src="assets/reward-coin.svg" alt="" class="employee-report-coin-icon">
                                                        <?= number_format($reportTotalCoins, 2); ?>
                                                    </span>
                                                </td>
                                                <td data-label="Earned Date"></td>
                                            </tr>
                                        <?php endif; ?>
                                    </tbody>
                                </table>
                            </div>
                        </article>
                    </section>
                <?php endif; ?>
            </main>
        </div>
    </div>
    <script>
        document.querySelectorAll('[data-auto-submit-photo]').forEach(input => {
            input.addEventListener('change', () => {
                if (input.files?.length > 0) {
                    input.form?.submit();
                }
            });
        });

        const sidebarToggleBtn = document.querySelector('[data-sidebar-toggle]');
        const adminSidebar = document.getElementById('admin-sidebar');
        const adminSidebarOverlay = document.querySelector('[data-sidebar-close]');

        function setSidebarOpen(isOpen) {
            if (isOpen) {
                adminSidebar?.classList.add('is-open');
                adminSidebarOverlay?.classList.add('is-active');
            } else {
                adminSidebar?.classList.remove('is-open');
                adminSidebarOverlay?.classList.remove('is-active');
            }
        }

        sidebarToggleBtn?.addEventListener('click', () => setSidebarOpen(true));
        adminSidebarOverlay?.addEventListener('click', () => setSidebarOpen(false));

        const editProfileModal = document.getElementById('editProfileModal');
        const editProfileOpen = document.querySelector('[data-edit-profile-open]');
        const editProfileCloseButtons = document.querySelectorAll('[data-edit-profile-close]');

        editProfileOpen?.addEventListener('click', () => {
            editProfileModal?.showModal();
            window.setTimeout(() => editProfileModal?.querySelector('input[name="name"]')?.focus(), 80);
        });

        editProfileCloseButtons.forEach(button => {
            button.addEventListener('click', () => editProfileModal?.close());
        });

        editProfileModal?.addEventListener('click', event => {
            if (event.target === editProfileModal) {
                editProfileModal.close();
            }
        });

        const viewLinks = document.querySelectorAll('a[href^="employee_dashboard.php?view="]');
        const prefetchedViews = new Set();
        const prefetchView = href => {
            if (!href || prefetchedViews.has(href)) return;
            prefetchedViews.add(href);
            const link = document.createElement('link');
            link.rel = 'prefetch';
            link.href = href;
            document.head.appendChild(link);
        };

        viewLinks.forEach(link => {
            link.addEventListener('mouseenter', () => prefetchView(link.href), { once: true });
            link.addEventListener('focus', () => prefetchView(link.href), { once: true });
            link.addEventListener('click', () => document.body.classList.add('is-changing-view'));
        });

        window.requestIdleCallback?.(() => {
            viewLinks.forEach(link => prefetchView(link.href));
        });

        const groupInfoModal = document.querySelector('[data-group-info-modal]');
        document.querySelector('[data-open-group-info]')?.addEventListener('click', () => {
            groupInfoModal?.classList.remove('hidden');
            groupInfoModal?.classList.add('flex');
        });
        document.querySelector('[data-close-group-info]')?.addEventListener('click', () => {
            groupInfoModal?.classList.add('hidden');
            groupInfoModal?.classList.remove('flex');
        });
        groupInfoModal?.addEventListener('click', event => {
            if (event.target === groupInfoModal) {
                groupInfoModal.classList.add('hidden');
                groupInfoModal.classList.remove('flex');
            }
        });

        const chatSearch = document.querySelector('[data-chat-search]');
        const chatRows = document.querySelectorAll('[data-chat-row]');
        chatSearch?.addEventListener('input', () => {
            const term = chatSearch.value.trim().toLowerCase();
            chatRows.forEach(row => {
                row.classList.toggle('hidden', term !== '' && !row.textContent.toLowerCase().includes(term));
            });
        });

        // Assigned Projects Table Logic
        const empTable = document.getElementById('emp-projects-table');
        if (empTable) {
            const rows = Array.from(empTable.querySelectorAll('tbody tr.emp-project-row'));
            const searchInput = document.getElementById('emp-project-search');
            const searchClear = document.getElementById('emp-project-search-clear');
            const perPageSelect = document.getElementById('emp-project-per-page');
            const paginationContainer = document.getElementById('emp-project-pagination');
            const paginationInfo = document.getElementById('emp-project-pagination-info');
            const paginationControls = document.getElementById('emp-project-pagination-controls');
            const emptyRow = document.getElementById('emp-projects-empty-row');
            const noResultsRow = document.getElementById('emp-projects-no-results');
            
            let currentPage = 1;

            function renderTable() {
                const term = searchInput.value.trim().toLowerCase();
                if (term) {
                    searchClear.classList.add('is-visible');
                } else {
                    searchClear.classList.remove('is-visible');
                }

                let filteredRows = [];
                let slNo = 1;

                rows.forEach(row => {
                    // search logic across all cells except S.No
                    const textContent = Array.from(row.querySelectorAll('td:not(.emp-project-sl-no)')).map(td => td.textContent.toLowerCase()).join(' ');
                    const matches = term === '' || textContent.includes(term);
                    
                    if (matches) {
                        filteredRows.push(row);
                        row.querySelector('.emp-project-sl-no').textContent = slNo++;
                    } else {
                        row.style.display = 'none';
                    }
                });

                if (filteredRows.length === 0 && rows.length > 0) {
                    noResultsRow?.classList.remove('hidden');
                    paginationContainer?.classList.add('hidden');
                    paginationContainer?.classList.remove('flex');
                    return;
                } else {
                    noResultsRow?.classList.add('hidden');
                }

                if (rows.length === 0) {
                    paginationContainer?.classList.add('hidden');
                    paginationContainer?.classList.remove('flex');
                    return;
                }

                paginationContainer?.classList.remove('hidden');
                paginationContainer?.classList.add('flex');

                const perPage = perPageSelect.value === 'all' ? filteredRows.length : parseInt(perPageSelect.value, 10);
                const totalPages = Math.ceil(filteredRows.length / (perPage || 1));
                
                if (currentPage > totalPages && totalPages > 0) currentPage = totalPages;
                if (currentPage < 1) currentPage = 1;

                const startIdx = (currentPage - 1) * perPage;
                const endIdx = startIdx + perPage;

                filteredRows.forEach((row, index) => {
                    if (perPageSelect.value === 'all' || (index >= startIdx && index < endIdx)) {
                        row.style.display = '';
                    } else {
                        row.style.display = 'none';
                    }
                });

                // Update Info
                const showingStart = filteredRows.length === 0 ? 0 : startIdx + 1;
                const showingEnd = Math.min(endIdx, filteredRows.length);
                if (paginationInfo) {
                    paginationInfo.textContent = `Showing ${showingStart} to ${showingEnd} of ${filteredRows.length} entries`;
                }

                // Render Controls
                if (paginationControls) {
                    paginationControls.innerHTML = '';
                    
                    if (totalPages > 1) {
                        // Prev button
                        const prevBtn = document.createElement('button');
                        prevBtn.className = `px-3 py-1 text-sm border border-slate-200 rounded-l-lg transition ${currentPage === 1 ? 'bg-slate-50 text-slate-400 cursor-not-allowed' : 'bg-white text-slate-700 hover:bg-slate-50'}`;
                        prevBtn.textContent = 'Prev';
                        prevBtn.disabled = currentPage === 1;
                        prevBtn.addEventListener('click', () => { if(currentPage > 1) { currentPage--; renderTable(); } });
                        paginationControls.appendChild(prevBtn);

                        // Page numbers (simple)
                        for(let i = 1; i <= totalPages; i++) {
                            const pageBtn = document.createElement('button');
                            pageBtn.className = `px-3 py-1 text-sm border-t border-b border-r border-slate-200 transition ${currentPage === i ? 'bg-indigo-50 text-indigo-700 font-medium' : 'bg-white text-slate-700 hover:bg-slate-50'}`;
                            pageBtn.textContent = i;
                            pageBtn.addEventListener('click', () => { currentPage = i; renderTable(); });
                            paginationControls.appendChild(pageBtn);
                        }

                        // Next button
                        const nextBtn = document.createElement('button');
                        nextBtn.className = `px-3 py-1 text-sm border-t border-b border-r border-slate-200 rounded-r-lg transition ${currentPage === totalPages ? 'bg-slate-50 text-slate-400 cursor-not-allowed' : 'bg-white text-slate-700 hover:bg-slate-50'}`;
                        nextBtn.textContent = 'Next';
                        nextBtn.disabled = currentPage === totalPages;
                        nextBtn.addEventListener('click', () => { if(currentPage < totalPages) { currentPage++; renderTable(); } });
                        paginationControls.appendChild(nextBtn);
                    }
                }
            }

            if (searchInput) searchInput.addEventListener('input', () => { currentPage = 1; renderTable(); });
            if (searchClear) searchClear.addEventListener('click', () => { searchInput.value = ''; currentPage = 1; renderTable(); });
            if (perPageSelect) perPageSelect.addEventListener('change', () => { currentPage = 1; renderTable(); });
            
            renderTable();
        }



        window.lucide?.createIcons();
    </script>
</body>
</html>
