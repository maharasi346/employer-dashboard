<?php
require_once 'auth_guard.php';
require_once 'db.php';

if (($_SESSION['role'] ?? '') !== 'admin') {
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

function normalizeTextValue(string $value): string
{
    return preg_replace('/\s+/u', ' ', trim($value)) ?? trim($value);
}

function formatSprintCurrency($amount): string
{
    return 'Rs. ' . number_format((float) $amount, 2);
}

function redirectToSprint(int $projectId, ?int $moduleId = null): void
{
    $query = ['project_id' => $projectId];

    if ($moduleId !== null) {
        $query['module_id'] = $moduleId;
    }

    header('Location: sprint_config.php?' . http_build_query($query));
    exit();
}

function setSprintFlash(string $type, string $message): void
{
    $_SESSION['sprint_flash'] = [
        'type' => $type,
        'message' => $message,
    ];
}

function isSprintAjaxRequest(): bool
{
    return (string) ($_POST['ajax'] ?? '') === '1'
        || strtolower((string) ($_SERVER['HTTP_X_REQUESTED_WITH'] ?? '')) === 'xmlhttprequest';
}

function sprintJsonResponse(array $payload, int $statusCode = 200): void
{
    http_response_code($statusCode);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode($payload, JSON_UNESCAPED_UNICODE);
    exit();
}

function sprintIndexExists(PDO $pdo, string $tableName, string $indexName): bool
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

function sprintForeignKeyExists(PDO $pdo, string $tableName, string $constraintName): bool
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

function sprintColumnExists(PDO $pdo, string $tableName, string $columnName): bool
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

function ensureSprintLifecycleColumns(PDO $pdo): void
{
    foreach ([
        'sprint_tasks',
        'sprint_task_levels',
        'sprint_project_configs',
        'sprint_project_config_levels',
        'sprint_project_level_members',
    ] as $tableName) {
        $quotedTable = '`' . str_replace('`', '``', $tableName) . '`';

        if (!sprintColumnExists($pdo, $tableName, 'created_at')) {
            $pdo->exec("ALTER TABLE {$quotedTable} ADD COLUMN created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP");
        }

        if (!sprintColumnExists($pdo, $tableName, 'status')) {
            $pdo->exec("ALTER TABLE {$quotedTable} ADD COLUMN status VARCHAR(30) NOT NULL DEFAULT 'active'");
        }
    }
}

function ensureSprintTables(PDO $pdo): void
{
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS sprint_tasks (
            id INT AUTO_INCREMENT PRIMARY KEY,
            task_name VARCHAR(100) NOT NULL,
            is_default TINYINT(1) NOT NULL DEFAULT 0,
            status VARCHAR(30) NOT NULL DEFAULT 'active',
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            UNIQUE KEY uq_sprint_tasks_name (task_name)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
    ");

    $pdo->exec("
        CREATE TABLE IF NOT EXISTS sprint_task_levels (
            id INT AUTO_INCREMENT PRIMARY KEY,
            task_id INT NOT NULL,
            level_name VARCHAR(150) NOT NULL,
            points DECIMAL(6,2) NOT NULL DEFAULT 0,
            sort_order INT NOT NULL DEFAULT 0,
            status VARCHAR(30) NOT NULL DEFAULT 'active',
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            CONSTRAINT fk_sprint_task_levels_task
                FOREIGN KEY (task_id) REFERENCES sprint_tasks(id)
                ON DELETE CASCADE,
            INDEX idx_sprint_task_levels_task (task_id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
    ");

    $pdo->exec("
        CREATE TABLE IF NOT EXISTS sprint_project_configs (
            id INT AUTO_INCREMENT PRIMARY KEY,
            project_id INT NOT NULL,
            project_module_id INT NULL,
            task_id INT NOT NULL,
            status VARCHAR(30) NOT NULL DEFAULT 'active',
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            updated_at DATETIME NULL,
            UNIQUE KEY uq_sprint_project_configs_project_module (project_id, project_module_id),
            INDEX idx_sprint_project_configs_project (project_id),
            INDEX idx_sprint_project_configs_module (project_module_id),
            INDEX idx_sprint_project_configs_task (task_id),
            CONSTRAINT fk_sprint_project_configs_project
                FOREIGN KEY (project_id) REFERENCES projects(id)
                ON DELETE CASCADE,
            CONSTRAINT fk_sprint_project_configs_module
                FOREIGN KEY (project_module_id) REFERENCES project_modules(id)
                ON DELETE CASCADE,
            CONSTRAINT fk_sprint_project_configs_task
                FOREIGN KEY (task_id) REFERENCES sprint_tasks(id)
                ON DELETE RESTRICT
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
    ");

    if (!sprintColumnExists($pdo, 'sprint_project_configs', 'project_module_id')) {
        $pdo->exec("ALTER TABLE sprint_project_configs ADD COLUMN project_module_id INT NULL AFTER project_id");
    }

    $pdo->exec("
        UPDATE sprint_project_configs spc
        INNER JOIN (
            SELECT project_id, MIN(id) AS project_module_id
            FROM project_modules
            GROUP BY project_id
        ) first_module ON first_module.project_id = spc.project_id
        SET spc.project_module_id = first_module.project_module_id
        WHERE spc.project_module_id IS NULL
    ");

    if (!sprintIndexExists($pdo, 'sprint_project_configs', 'idx_sprint_project_configs_project')) {
        $pdo->exec("ALTER TABLE sprint_project_configs ADD INDEX idx_sprint_project_configs_project (project_id)");
    }

    if (sprintIndexExists($pdo, 'sprint_project_configs', 'uq_sprint_project_configs_project')) {
        $pdo->exec("ALTER TABLE sprint_project_configs DROP INDEX uq_sprint_project_configs_project");
    }

    if (!sprintIndexExists($pdo, 'sprint_project_configs', 'idx_sprint_project_configs_module')) {
        $pdo->exec("ALTER TABLE sprint_project_configs ADD INDEX idx_sprint_project_configs_module (project_module_id)");
    }

    if (!sprintIndexExists($pdo, 'sprint_project_configs', 'uq_sprint_project_configs_project_module')) {
        $pdo->exec("ALTER TABLE sprint_project_configs ADD UNIQUE KEY uq_sprint_project_configs_project_module (project_id, project_module_id)");
    }

    if (!sprintForeignKeyExists($pdo, 'sprint_project_configs', 'fk_sprint_project_configs_module')) {
        $pdo->exec("
            ALTER TABLE sprint_project_configs
            ADD CONSTRAINT fk_sprint_project_configs_module
                FOREIGN KEY (project_module_id) REFERENCES project_modules(id)
                ON DELETE CASCADE
        ");
    }

    $pdo->exec("
        CREATE TABLE IF NOT EXISTS sprint_project_config_levels (
            id INT AUTO_INCREMENT PRIMARY KEY,
            config_id INT NOT NULL,
            task_level_id INT NULL,
            level_name VARCHAR(150) NOT NULL,
            points DECIMAL(6,2) NOT NULL DEFAULT 0,
            amount DECIMAL(12,2) NOT NULL DEFAULT 0,
            percentage DECIMAL(6,2) NOT NULL DEFAULT 0,
            eligible_rewards DECIMAL(12,2) NOT NULL DEFAULT 0,
            rework VARCHAR(20) NOT NULL DEFAULT 'none',
            deduction_percent DECIMAL(6,2) NOT NULL DEFAULT 0,
            deduction_rewards DECIMAL(12,2) NOT NULL DEFAULT 0,
            gained_rewards DECIMAL(12,2) NOT NULL DEFAULT 0,
            sort_order INT NOT NULL DEFAULT 0,
            status VARCHAR(30) NOT NULL DEFAULT 'active',
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            CONSTRAINT fk_sprint_project_config_levels_config
                FOREIGN KEY (config_id) REFERENCES sprint_project_configs(id)
                ON DELETE CASCADE,
            CONSTRAINT fk_sprint_project_config_levels_task_level
                FOREIGN KEY (task_level_id) REFERENCES sprint_task_levels(id)
                ON DELETE SET NULL,
            INDEX idx_sprint_project_config_levels_config (config_id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
    ");

    $pdo->exec("
        CREATE TABLE IF NOT EXISTS sprint_project_level_members (
            id INT AUTO_INCREMENT PRIMARY KEY,
            config_level_id INT NOT NULL,
            employee_id INT UNSIGNED NOT NULL,
            status VARCHAR(30) NOT NULL DEFAULT 'active',
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            UNIQUE KEY uq_sprint_project_level_members (config_level_id, employee_id),
            INDEX idx_sprint_project_level_members_employee (employee_id),
            CONSTRAINT fk_sprint_project_level_members_level
                FOREIGN KEY (config_level_id) REFERENCES sprint_project_config_levels(id)
                ON DELETE CASCADE,
            CONSTRAINT fk_sprint_project_level_members_employee_person
                FOREIGN KEY (employee_id) REFERENCES person(id)
                ON DELETE CASCADE
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
    ");

    ensureSprintLifecycleColumns($pdo);
}

function defaultSprintTasks(): array
{
    return [
        'ERP' => [
            ['Front end designing', 10],
            ['Database Architecture', 40],
            ['Back end', 30],
            ['Testing', 10],
            ['Deployment', 10],
        ],
        'Website' => [
            ['Designing', 75],
            ['Testing', 15],
            ['Deployment', 10],
        ],
        'Website Module' => [
            ['Designing', 75],
            ['Testing', 15],
            ['Deployment', 10],
        ],
        'Mobile App' => [
            ['UI screens', 20],
            ['API integration', 25],
            ['Database sync', 20],
            ['Testing', 20],
            ['Store deployment', 15],
        ],
        'ERP Module' => [
            ['Front end designing', 10],
            ['Database Architecture', 40],
            ['Back end', 30],
            ['Testing', 10],
            ['Deployment', 10],
        ],
        'SEO Setup' => [
            ['Keyword research', 20],
            ['On-page setup', 30],
            ['Technical SEO', 20],
            ['Tracking setup', 15],
            ['Report handoff', 15],
        ],
        'Landing Page Design' => [
            ['Discovery', 10],
            ['UI design', 35],
            ['Front end build', 35],
            ['Quality check', 10],
            ['Launch', 10],
        ],
        'Full Website (5 pages)' => [
            ['Designing', 75],
            ['Testing', 15],
            ['Deployment', 10],
        ],
        'Social Media Campaign' => [
            ['Content planning', 20],
            ['Creative design', 30],
            ['Campaign setup', 20],
            ['Optimization', 20],
            ['Reporting', 10],
        ],
        'Mobile App Module' => [
            ['UI screens', 20],
            ['API integration', 25],
            ['Database sync', 20],
            ['Testing', 20],
            ['Store deployment', 15],
        ],
        'Bug Fix Minor' => [
            ['Diagnosis', 25],
            ['Fix implementation', 45],
            ['Regression testing', 20],
            ['Deployment', 10],
        ],
        'Bug Fix Major' => [
            ['Root cause analysis', 20],
            ['Architecture fix', 35],
            ['Implementation', 25],
            ['Testing', 15],
            ['Deployment', 5],
        ],
    ];
}

function seedDefaultSprintTasks(PDO $pdo): void
{
    $taskSelect = $pdo->prepare("SELECT id FROM sprint_tasks WHERE task_name = ? LIMIT 1");
    $taskInsert = $pdo->prepare("INSERT INTO sprint_tasks (task_name, is_default) VALUES (?, 1)");
    $taskDefaultUpdate = $pdo->prepare("UPDATE sprint_tasks SET is_default = 1 WHERE id = ?");
    $levelSelect = $pdo->prepare("
        SELECT level_name, points
        FROM sprint_task_levels
        WHERE task_id = ?
        ORDER BY sort_order ASC, id ASC
    ");
    $levelDelete = $pdo->prepare("DELETE FROM sprint_task_levels WHERE task_id = ?");
    $levelInsert = $pdo->prepare("
        INSERT INTO sprint_task_levels (task_id, level_name, points, sort_order)
        VALUES (?, ?, ?, ?)
    ");

    foreach (defaultSprintTasks() as $taskName => $levels) {
        $taskSelect->execute([$taskName]);
        $taskId = (int) $taskSelect->fetchColumn();

        if ($taskId <= 0) {
            $taskInsert->execute([$taskName]);
            $taskId = (int) $pdo->lastInsertId();
        } else {
            $taskDefaultUpdate->execute([$taskId]);
        }

        $levelSelect->execute([$taskId]);
        $existingLevels = $levelSelect->fetchAll();
        $levelsMatch = count($existingLevels) === count($levels);

        if ($levelsMatch) {
            foreach ($levels as $index => $level) {
                $existing = $existingLevels[$index];
                if ((string) $existing['level_name'] !== (string) $level[0] || abs((float) $existing['points'] - (float) $level[1]) > 0.01) {
                    $levelsMatch = false;
                    break;
                }
            }
        }

        if (!$levelsMatch) {
            $levelDelete->execute([$taskId]);

            foreach ($levels as $index => $level) {
                $levelInsert->execute([$taskId, $level[0], $level[1], $index + 1]);
            }
        }
    }
}

function fetchSprintTasks(PDO $pdo): array
{
    $rows = $pdo->query("
        SELECT
            st.id,
            st.task_name,
            st.is_default,
            stl.id AS level_id,
            stl.level_name,
            stl.points,
            stl.sort_order
        FROM sprint_tasks st
        LEFT JOIN sprint_task_levels stl ON stl.task_id = st.id
        ORDER BY st.is_default DESC, st.task_name ASC, stl.sort_order ASC, stl.id ASC
    ")->fetchAll();

    $tasks = [];

    foreach ($rows as $row) {
        $taskId = (int) $row['id'];

        if (!isset($tasks[$taskId])) {
            $tasks[$taskId] = [
                'id' => $taskId,
                'name' => (string) $row['task_name'],
                'is_default' => (int) $row['is_default'] === 1,
                'levels' => [],
            ];
        }

        if ($row['level_id'] !== null) {
            $tasks[$taskId]['levels'][] = [
                'id' => (int) $row['level_id'],
                'name' => (string) $row['level_name'],
                'points' => (float) $row['points'],
            ];
        }
    }

    return array_values($tasks);
}

function fetchProjectModulesForSprint(PDO $pdo, int $projectId): array
{
    $stmt = $pdo->prepare("
        SELECT id, module_name, module_amount, sort_order
        FROM project_modules
        WHERE project_id = ?
        ORDER BY sort_order ASC, id ASC
    ");
    $stmt->execute([$projectId]);

    return array_map(static function (array $module): array {
        $amount = (float) $module['module_amount'];

        return [
            'id' => (int) $module['id'],
            'name' => (string) $module['module_name'],
            'amount' => $amount,
            'incentive' => round($amount * 0.15, 2),
            'sort_order' => (int) $module['sort_order'],
        ];
    }, $stmt->fetchAll());
}

function genericSprintLevelsForModule(string $moduleName): array
{
    $name = mb_strtolower($moduleName);

    if (str_contains($name, 'seo')) {
        return [
            ['Keyword research', 20],
            ['On-page setup', 30],
            ['Technical SEO', 20],
            ['Tracking setup', 15],
            ['Report handoff', 15],
        ];
    }

    if (str_contains($name, 'website')) {
        return [
            ['Designing', 75],
            ['Testing', 15],
            ['Deployment', 10],
        ];
    }

    if (str_contains($name, 'design') || str_contains($name, 'landing')) {
        return [
            ['Discovery', 10],
            ['UI design', 35],
            ['Front end build', 35],
            ['Quality check', 10],
            ['Launch', 10],
        ];
    }

    return [
        ['Planning', 10],
        ['Implementation', 45],
        ['Review', 20],
        ['Testing', 15],
        ['Delivery', 10],
    ];
}

function ensureSprintTasksForProjectModules(PDO $pdo, array $projectModules): void
{
    $taskSelect = $pdo->prepare("SELECT id FROM sprint_tasks WHERE task_name = ? LIMIT 1");
    $taskInsert = $pdo->prepare("INSERT INTO sprint_tasks (task_name, is_default) VALUES (?, 0)");
    $levelInsert = $pdo->prepare("
        INSERT INTO sprint_task_levels (task_id, level_name, points, sort_order)
        VALUES (?, ?, ?, ?)
    ");

    foreach ($projectModules as $module) {
        $moduleName = normalizeTextValue((string) ($module['name'] ?? ''));

        if ($moduleName === '') {
            continue;
        }

        $taskSelect->execute([$moduleName]);
        if ((int) $taskSelect->fetchColumn() > 0) {
            continue;
        }

        $taskInsert->execute([$moduleName]);
        $taskId = (int) $pdo->lastInsertId();

        foreach (genericSprintLevelsForModule($moduleName) as $index => $level) {
            $levelInsert->execute([$taskId, $level[0], $level[1], $index + 1]);
        }
    }
}

function sprintTaskLookupKey(string $value): string
{
    $value = mb_strtolower(normalizeTextValue($value));
    $value = preg_replace('/[^a-z0-9]+/i', ' ', $value) ?? $value;

    return normalizeTextValue($value);
}

function findSprintTaskIdForModule(array $module, array $sprintTasks): int
{
    $moduleName = (string) ($module['name'] ?? '');
    $moduleKey = sprintTaskLookupKey($moduleName);
    $looseModuleKey = normalizeTextValue((string) preg_replace('/\b(module)\b/i', '', $moduleKey));

    foreach ($sprintTasks as $task) {
        if (sprintTaskLookupKey((string) $task['name']) === $moduleKey) {
            return (int) $task['id'];
        }
    }

    foreach ($sprintTasks as $task) {
        if (sprintTaskLookupKey((string) $task['name']) === $looseModuleKey) {
            return (int) $task['id'];
        }
    }

    if (str_contains($moduleKey, 'erp')) {
        foreach ($sprintTasks as $task) {
            if (sprintTaskLookupKey((string) $task['name']) === 'erp') {
                return (int) $task['id'];
            }
        }
    }

    return (int) ($sprintTasks[0]['id'] ?? 0);
}

function fetchEmployeesByIds(PDO $pdo, array $employeeIds): array
{
    $employeeIds = array_values(array_unique(array_filter(array_map('intval', $employeeIds))));

    if (empty($employeeIds)) {
        return [];
    }

    $placeholders = implode(',', array_fill(0, count($employeeIds), '?'));
    $stmt = $pdo->prepare("
        SELECT id, name, user_id, employee_status
        FROM employee_people
        WHERE id IN ($placeholders)
        ORDER BY name ASC
    ");
    $stmt->execute($employeeIds);

    return $stmt->fetchAll();
}

function fetchSprintEmployeePool(PDO $pdo, int $projectId): array
{
    $stmt = $pdo->prepare("
        SELECT
            e.id,
            e.name,
            e.user_id,
            e.employee_status,
            MAX(CASE WHEN a.project_id = ? THEN 1 ELSE 0 END) AS assigned_to_project,
            MAX(CASE WHEN p.id <> ? AND p.status IN ('assigned', 'ongoing', 'in_process', 'on_hold') THEN 1 ELSE 0 END) AS busy_elsewhere
        FROM employee_people e
        LEFT JOIN assignments a ON a.employee_id = e.id
        LEFT JOIN projects p ON p.id = a.project_id
        WHERE LOWER(TRIM(e.employee_status)) <> 'inactive'
        GROUP BY e.id, e.name, e.user_id, e.employee_status
        HAVING assigned_to_project = 1 OR busy_elsewhere = 0
        ORDER BY e.name ASC
    ");
    $stmt->execute([$projectId, $projectId]);

    return $stmt->fetchAll();
}

function fetchSprintConfigs(PDO $pdo, int $projectId): array
{
    $configStmt = $pdo->prepare("
        SELECT
            spc.id,
            spc.project_id,
            spc.project_module_id,
            spc.task_id,
            st.task_name,
            spc.updated_at,
            spc.created_at
        FROM sprint_project_configs spc
        INNER JOIN sprint_tasks st ON st.id = spc.task_id
        LEFT JOIN project_modules pm ON pm.id = spc.project_module_id
        WHERE spc.project_id = ?
        ORDER BY pm.sort_order ASC, pm.id ASC, spc.id ASC
    ");
    $configStmt->execute([$projectId]);
    $configs = [];

    $levelStmt = $pdo->prepare("
        SELECT
            spcl.id,
            spcl.task_level_id,
            spcl.level_name,
            spcl.points,
            spcl.amount,
            spcl.percentage,
            spcl.eligible_rewards,
            spcl.rework,
            spcl.deduction_percent,
            spcl.deduction_rewards,
            spcl.gained_rewards,
            spcl.sort_order
        FROM sprint_project_config_levels spcl
        WHERE spcl.config_id = ?
        ORDER BY spcl.sort_order ASC, spcl.id ASC
    ");

    $memberStmt = $pdo->prepare("
        SELECT splm.config_level_id, e.id, e.name, e.user_id, e.employee_status
        FROM sprint_project_level_members splm
        INNER JOIN employee_people e ON e.id = splm.employee_id
        INNER JOIN sprint_project_config_levels spcl ON spcl.id = splm.config_level_id
        WHERE spcl.config_id = ?
        ORDER BY e.name ASC
    ");

    foreach ($configStmt->fetchAll() as $config) {
        $configId = (int) $config['id'];
        $levelStmt->execute([$configId]);
        $levels = $levelStmt->fetchAll();

        $memberStmt->execute([$configId]);

        $membersByLevel = [];
        foreach ($memberStmt->fetchAll() as $member) {
            $levelId = (int) $member['config_level_id'];
            $membersByLevel[$levelId][] = [
                'id' => (int) $member['id'],
                'name' => (string) $member['name'],
                'user_id' => (string) ($member['user_id'] ?? ''),
                'employee_status' => (string) ($member['employee_status'] ?? 'Employee'),
            ];
        }

        foreach ($levels as &$level) {
            $level['employees'] = $membersByLevel[(int) $level['id']] ?? [];
        }
        unset($level);

        $config['levels'] = $levels;
        $configs[(int) ($config['project_module_id'] ?? 0)] = $config;
    }

    return $configs;
}

function sprintDeductionMap(): array
{
    return [
        'none' => 0,
        'first' => 20,
        'second' => 40,
        'third' => 60,
    ];
}

function fetchProjectSprintEmployeeIds(PDO $pdo, int $projectId): array
{
    $stmt = $pdo->prepare("
        SELECT DISTINCT splm.employee_id
        FROM sprint_project_level_members splm
        INNER JOIN sprint_project_config_levels spcl ON spcl.id = splm.config_level_id
        INNER JOIN sprint_project_configs spc ON spc.id = spcl.config_id
        WHERE spc.project_id = ?
        ORDER BY splm.employee_id ASC
    ");
    $stmt->execute([$projectId]);

    return array_values(array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN)));
}

function syncProjectAssignmentsFromSprint(PDO $pdo, int $projectId, string $assignedDate, string $deadline): void
{
    $employeeIds = fetchProjectSprintEmployeeIds($pdo, $projectId);

    $deleteAssignmentsStmt = $pdo->prepare("DELETE FROM assignments WHERE project_id = ?");
    $deleteAssignmentsStmt->execute([$projectId]);

    if (empty($employeeIds)) {
        return;
    }

    $assignmentStmt = $pdo->prepare("
        INSERT INTO assignments (project_id, employee_id, assigned_date, deadline)
        VALUES (?, ?, ?, ?)
    ");

    foreach ($employeeIds as $employeeId) {
        $assignmentStmt->execute([$projectId, $employeeId, $assignedDate, $deadline]);
    }

    $statusStmt = $pdo->prepare("
        UPDATE projects
        SET status = CASE WHEN status = 'completed' THEN status ELSE 'ongoing' END
        WHERE id = ?
    ");
    $statusStmt->execute([$projectId]);
}

function redirectToAssignments(): void
{
    header('Location: admin_dashboard.php?view=assign');
    exit();
}

ensureSprintTables($pdo);
seedDefaultSprintTasks($pdo);

$projectId = filter_input(INPUT_GET, 'project_id', FILTER_VALIDATE_INT)
    ?: filter_input(INPUT_POST, 'project_id', FILTER_VALIDATE_INT)
    ?: 0;

if ($projectId <= 0) {
    header('Location: admin_dashboard.php?view=assign');
    exit();
}

$projectStmt = $pdo->prepare("
    SELECT
        p.id,
        p.project_name,
        COALESCE(pa.quotation, 0) AS quotation,
        pd.start_date,
        pd.deadline,
        p.status
    FROM projects p
    LEFT JOIN project_details pd ON pd.project_id = p.id
    LEFT JOIN project_amount pa ON pa.project_id = p.id
    WHERE p.id = ?
");
$projectStmt->execute([$projectId]);
$project = $projectStmt->fetch();

if (!$project) {
    header('Location: admin_dashboard.php?view=assign');
    exit();
}

$pageMode = $_GET['mode'] ?? $_POST['mode'] ?? 'edit';
if (!in_array($pageMode, ['edit', 'view'], true)) {
    $pageMode = 'edit';
}

$projectModules = fetchProjectModulesForSprint($pdo, $projectId);
ensureSprintTasksForProjectModules($pdo, $projectModules);
$sprintTasks = fetchSprintTasks($pdo);

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $token = $_POST['csrf_token'] ?? '';
    $action = $_POST['action'] ?? '';

    if (!hash_equals($_SESSION['csrf_token'] ?? '', $token)) {
        if (isSprintAjaxRequest()) {
            sprintJsonResponse([
                'ok' => false,
                'message' => 'Security token expired. Please refresh and try again.',
            ], 419);
        }

        setSprintFlash('error', 'Security token expired. Please try again.');
        redirectToSprint($projectId);
    }

    try {
        if ($action === 'add_sprint_task') {
            $taskName = normalizeTextValue((string) ($_POST['task_name'] ?? ''));
            $levelNames = $_POST['level_names'] ?? [];
            $levelPoints = $_POST['level_points'] ?? [];

            if ($taskName === '' || mb_strlen($taskName) < 2 || mb_strlen($taskName) > 100) {
                throw new RuntimeException('Task name must be 2 to 100 characters.');
            }

            if (!is_array($levelNames) || !is_array($levelPoints)) {
                throw new RuntimeException('Add at least one valid level.');
            }

            $levels = [];
            $totalPoints = 0.0;

            foreach ($levelNames as $index => $name) {
                $levelName = normalizeTextValue((string) $name);
                $points = trim((string) ($levelPoints[$index] ?? ''));

                if ($levelName === '' && $points === '') {
                    continue;
                }

                if ($levelName === '' || mb_strlen($levelName) > 150) {
                    throw new RuntimeException('Each level needs a name up to 150 characters.');
                }

                if (!is_numeric($points) || (float) $points <= 0 || (float) $points > 100) {
                    throw new RuntimeException('Each level point value must be between 1 and 100.');
                }

                $pointValue = round((float) $points, 2);
                $totalPoints += $pointValue;
                $levels[] = [
                    'name' => $levelName,
                    'points' => $pointValue,
                ];
            }

            if (empty($levels)) {
                throw new RuntimeException('Add at least one valid level.');
            }

            if (abs($totalPoints - 100.0) > 0.01) {
                throw new RuntimeException('Level points must add up to 100.');
            }

            $duplicateStmt = $pdo->prepare("SELECT id FROM sprint_tasks WHERE task_name = ? LIMIT 1");
            $duplicateStmt->execute([$taskName]);
            if ($duplicateStmt->fetch()) {
                throw new RuntimeException('A task with that name already exists.');
            }

            $pdo->beginTransaction();

            $taskStmt = $pdo->prepare("INSERT INTO sprint_tasks (task_name) VALUES (?)");
            $taskStmt->execute([$taskName]);
            $newTaskId = (int) $pdo->lastInsertId();

            $levelStmt = $pdo->prepare("
                INSERT INTO sprint_task_levels (task_id, level_name, points, sort_order)
                VALUES (?, ?, ?, ?)
            ");

            foreach ($levels as $index => $level) {
                $levelStmt->execute([$newTaskId, $level['name'], $level['points'], $index + 1]);
            }

            $pdo->commit();

            setSprintFlash('success', 'Task added to the sprint library.');
            redirectToSprint($projectId);
        }

        if ($action === 'save_sprint_config') {
            if ($pageMode === 'view') {
                throw new RuntimeException('Switch to edit mode before saving sprint changes.');
            }

            $moduleId = (int) ($_POST['module_id'] ?? 0);
            $taskId = (int) ($_POST['task_id'] ?? 0);
            $payload = json_decode((string) ($_POST['sprint_payload'] ?? ''), true);

            if ($moduleId <= 0 || $taskId <= 0 || !is_array($payload) || !isset($payload['rows']) || !is_array($payload['rows'])) {
                throw new RuntimeException('Choose a project module and configure sprint levels before saving.');
            }

            $moduleStmt = $pdo->prepare("
                SELECT id, module_name, module_amount
                FROM project_modules
                WHERE id = ? AND project_id = ?
                LIMIT 1
            ");
            $moduleStmt->execute([$moduleId, $projectId]);
            $projectModule = $moduleStmt->fetch();

            if (!$projectModule) {
                throw new RuntimeException('Selected module does not belong to this project.');
            }

            $levelStmt = $pdo->prepare("
                SELECT stl.id, stl.level_name, stl.points, stl.sort_order
                FROM sprint_task_levels stl
                WHERE stl.task_id = ?
                ORDER BY stl.sort_order ASC, stl.id ASC
            ");
            $levelStmt->execute([$taskId]);
            $taskLevels = $levelStmt->fetchAll();

            if (!$taskLevels) {
                throw new RuntimeException('Choose a task with at least one sprint level.');
            }

            $taskExistsStmt = $pdo->prepare("SELECT id FROM sprint_tasks WHERE id = ? LIMIT 1");
            $taskExistsStmt->execute([$taskId]);
            if (!$taskExistsStmt->fetch()) {
                throw new RuntimeException('Selected sprint task does not exist.');
            }

            $payloadRows = [];
            foreach ($payload['rows'] as $row) {
                if (!is_array($row)) {
                    continue;
                }

                $payloadRows[(int) ($row['levelId'] ?? 0)] = $row;
            }

            $deductionMap = sprintDeductionMap();
            $moduleAmount = (float) $projectModule['module_amount'];
            $incentive = $moduleAmount * 0.15;
            $preparedRows = [];
            $allEmployeeIds = [];

            foreach ($taskLevels as $index => $level) {
                $levelId = (int) $level['id'];
                $payloadRow = $payloadRows[$levelId] ?? null;

                if (!$payloadRow) {
                    throw new RuntimeException('Sprint level data is incomplete. Please refresh and try again.');
                }

                $employeeIds = array_values(array_unique(array_filter(array_map('intval', $payloadRow['employeeIds'] ?? []))));
                if (empty($employeeIds)) {
                    throw new RuntimeException('Choose at least one employee for each sprint level.');
                }

                $rework = (string) ($payloadRow['rework'] ?? 'none');
                if (!array_key_exists($rework, $deductionMap)) {
                    throw new RuntimeException('Choose a valid rework option.');
                }

                $points = (float) $level['points'];
                $amount = round($incentive * ($points / 100), 2);
                $eligibleRewards = round($amount / 100, 2);
                $deductionPercent = (float) $deductionMap[$rework];
                $deductionRewards = round($eligibleRewards * ($deductionPercent / 100), 2);
                $gainedRewards = round($eligibleRewards - $deductionRewards, 2);

                $preparedRows[] = [
                    'task_level_id' => $levelId,
                    'level_name' => (string) $level['level_name'],
                    'points' => $points,
                    'amount' => $amount,
                    'percentage' => $points,
                    'eligible_rewards' => $eligibleRewards,
                    'rework' => $rework,
                    'deduction_percent' => $deductionPercent,
                    'deduction_rewards' => $deductionRewards,
                    'gained_rewards' => $gainedRewards,
                    'sort_order' => $index + 1,
                    'employee_ids' => $employeeIds,
                ];
                $allEmployeeIds = array_merge($allEmployeeIds, $employeeIds);
            }

            $allEmployeeIds = array_values(array_unique($allEmployeeIds));

            $pdo->beginTransaction();

            $projectLockStmt = $pdo->prepare("
                SELECT
                    p.id,
                    pd.start_date,
                    pd.deadline,
                    p.status
                FROM projects p
                LEFT JOIN project_details pd ON pd.project_id = p.id
                WHERE p.id = ?
                FOR UPDATE
            ");
            $projectLockStmt->execute([$projectId]);
            $lockedProject = $projectLockStmt->fetch();

            if (!$lockedProject) {
                throw new RuntimeException('Selected project does not exist.');
            }

            $employeePlaceholders = implode(',', array_fill(0, count($allEmployeeIds), '?'));
            $employeeStmt = $pdo->prepare("
                SELECT id, name, employee_status
                FROM employee_people
                WHERE id IN ($employeePlaceholders)
                FOR UPDATE
            ");
            $employeeStmt->execute($allEmployeeIds);
            $selectedEmployees = $employeeStmt->fetchAll();

            if (count($selectedEmployees) !== count($allEmployeeIds)) {
                throw new RuntimeException('One or more selected employees do not exist.');
            }

            $inactiveEmployees = array_filter(
                $selectedEmployees,
                static fn(array $employee): bool => strtolower(trim((string) ($employee['employee_status'] ?? ''))) === 'inactive'
            );

            if ($inactiveEmployees) {
                $inactiveNames = implode(', ', array_column($inactiveEmployees, 'name'));
                throw new RuntimeException("Inactive employees cannot be assigned to sprint levels: {$inactiveNames}.");
            }

            $busyStmt = $pdo->prepare("
                SELECT DISTINCT e.name
                FROM employee_people e
                INNER JOIN assignments a ON a.employee_id = e.id
                INNER JOIN projects p ON p.id = a.project_id
                WHERE p.id <> ?
                  AND e.id IN ($employeePlaceholders)
                  AND p.status IN ('assigned', 'ongoing', 'in_process', 'on_hold')
            ");
            $busyStmt->execute(array_merge([$projectId], $allEmployeeIds));
            $busyEmployees = $busyStmt->fetchAll();

            if ($busyEmployees) {
                $busyNames = implode(', ', array_column($busyEmployees, 'name'));
                throw new RuntimeException("These employees already have active work: {$busyNames}.");
            }

            $configStmt = $pdo->prepare("
                SELECT id
                FROM sprint_project_configs
                WHERE project_id = ? AND project_module_id = ?
                FOR UPDATE
            ");
            $configStmt->execute([$projectId, $moduleId]);
            $configId = (int) $configStmt->fetchColumn();

            if ($configId > 0) {
                $updateConfigStmt = $pdo->prepare("
                    UPDATE sprint_project_configs
                    SET task_id = ?, updated_at = NOW()
                    WHERE id = ?
                ");
                $updateConfigStmt->execute([$taskId, $configId]);
            } else {
                $insertConfigStmt = $pdo->prepare("
                    INSERT INTO sprint_project_configs (project_id, project_module_id, task_id, updated_at)
                    VALUES (?, ?, ?, NOW())
                ");
                $insertConfigStmt->execute([$projectId, $moduleId, $taskId]);
                $configId = (int) $pdo->lastInsertId();
            }

            $deleteRowsStmt = $pdo->prepare("DELETE FROM sprint_project_config_levels WHERE config_id = ?");
            $deleteRowsStmt->execute([$configId]);

            $insertLevelStmt = $pdo->prepare("
                INSERT INTO sprint_project_config_levels (
                    config_id,
                    task_level_id,
                    level_name,
                    points,
                    amount,
                    percentage,
                    eligible_rewards,
                    rework,
                    deduction_percent,
                    deduction_rewards,
                    gained_rewards,
                    sort_order
                ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
            ");
            $insertMemberStmt = $pdo->prepare("
                INSERT INTO sprint_project_level_members (config_level_id, employee_id)
                VALUES (?, ?)
            ");

            foreach ($preparedRows as $row) {
                $insertLevelStmt->execute([
                    $configId,
                    $row['task_level_id'],
                    $row['level_name'],
                    $row['points'],
                    $row['amount'],
                    $row['percentage'],
                    $row['eligible_rewards'],
                    $row['rework'],
                    $row['deduction_percent'],
                    $row['deduction_rewards'],
                    $row['gained_rewards'],
                    $row['sort_order'],
                ]);
                $configLevelId = (int) $pdo->lastInsertId();

                foreach ($row['employee_ids'] as $employeeId) {
                    $insertMemberStmt->execute([$configLevelId, $employeeId]);
                }
            }

            $assignedDate = $lockedProject['start_date'] ?: date('Y-m-d H:i:s');
            $deadline = $lockedProject['deadline'] ?: date('Y-m-d');
            syncProjectAssignmentsFromSprint($pdo, $projectId, $assignedDate, $deadline);

            $pdo->commit();

            if (isSprintAjaxRequest()) {
                $employeeNamesById = [];
                foreach ($selectedEmployees as $employee) {
                    $employeeNamesById[(int) $employee['id']] = (string) $employee['name'];
                }

                sprintJsonResponse([
                    'ok' => true,
                    'message' => sprintf('%s sprint settings saved.', (string) $projectModule['module_name']),
                    'module_id' => $moduleId,
                    'task_id' => $taskId,
                    'rows' => array_map(static function (array $row) use ($taskId, $employeeNamesById): array {
                        return [
                            'taskId' => $taskId,
                            'levelId' => (int) $row['task_level_id'],
                            'levelName' => (string) $row['level_name'],
                            'points' => (float) $row['points'],
                            'employeeIds' => array_values(array_map('intval', $row['employee_ids'])),
                            'employeeNames' => array_values(array_map(
                                static fn(int $employeeId): string => $employeeNamesById[$employeeId] ?? '',
                                array_map('intval', $row['employee_ids'])
                            )),
                            'rework' => (string) $row['rework'],
                        ];
                    }, $preparedRows),
                ]);
            }

            $_SESSION['flash'] = [
                'type' => 'success',
                'message' => sprintf('%s sprint settings saved.', (string) $projectModule['module_name']),
            ];
            redirectToSprint($projectId, $moduleId);
        }
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }

        $message = $e instanceof PDOException && $e->getCode() === '23000'
            ? 'That task already exists.'
            : $e->getMessage();

        if (isSprintAjaxRequest()) {
            sprintJsonResponse([
                'ok' => false,
                'message' => $message,
            ], 422);
        }

        setSprintFlash('error', $message);
        redirectToSprint($projectId);
    }
}

$savedSprintConfigs = fetchSprintConfigs($pdo, $projectId);

if ($pageMode === 'view' && empty($savedSprintConfigs)) {
    setSprintFlash('error', 'Save the sprint configuration before opening view mode.');
    redirectToSprint($projectId);
}

$assignedEmployees = fetchSprintEmployeePool($pdo, $projectId);
$savedMemberIds = [];
foreach ($savedSprintConfigs as $savedSprintConfig) {
    foreach ($savedSprintConfig['levels'] as $level) {
        foreach ($level['employees'] ?? [] as $employee) {
            $savedMemberIds[] = (int) $employee['id'];
        }
    }
}
$savedMemberIds = array_values(array_unique($savedMemberIds));
$employeeSourceLabel = $pageMode === 'view' ? 'Saved sprint team' : 'Available sprint members';

$selectedModuleId = filter_input(INPUT_GET, 'module_id', FILTER_VALIDATE_INT) ?: 0;
$moduleIds = array_map(static fn(array $module): int => (int) $module['id'], $projectModules);

if ($selectedModuleId <= 0 && !empty($projectModules)) {
    $selectedModuleId = (int) $projectModules[0]['id'];
}

if ($selectedModuleId > 0 && !in_array($selectedModuleId, $moduleIds, true)) {
    $selectedModuleId = (int) ($projectModules[0]['id'] ?? 0);
}

$quotation = (float) $project['quotation'];
$projectIncentive = $quotation * 0.15;
$flash = $_SESSION['sprint_flash'] ?? null;
unset($_SESSION['sprint_flash']);

$taskData = array_map(static function (array $task): array {
    return [
        'id' => (int) $task['id'],
        'name' => (string) $task['name'],
        'levels' => array_map(static fn(array $level): array => [
            'id' => (int) $level['id'],
            'name' => (string) $level['name'],
            'points' => (float) $level['points'],
        ], $task['levels']),
    ];
}, $sprintTasks);

$moduleData = array_map(static function (array $module) use ($sprintTasks, $savedSprintConfigs): array {
    $moduleId = (int) $module['id'];
    $savedSprintConfig = $savedSprintConfigs[$moduleId] ?? null;
    $taskId = $savedSprintConfig
        ? (int) $savedSprintConfig['task_id']
        : findSprintTaskIdForModule($module, $sprintTasks);

    return [
        'id' => $moduleId,
        'name' => (string) $module['name'],
        'amount' => (float) $module['amount'],
        'incentive' => (float) $module['incentive'],
        'taskId' => $taskId,
        'savedRows' => $savedSprintConfig ? array_map(static fn(array $level): array => [
            'taskId' => (int) $savedSprintConfig['task_id'],
            'levelId' => (int) ($level['task_level_id'] ?? 0),
            'levelName' => (string) ($level['level_name'] ?? ''),
            'points' => (float) ($level['points'] ?? 0),
            'employeeIds' => array_values(array_map(static fn(array $employee): int => (int) $employee['id'], $level['employees'] ?? [])),
            'employeeNames' => array_values(array_map(static fn(array $employee): string => (string) $employee['name'], $level['employees'] ?? [])),
            'rework' => (string) ($level['rework'] ?? 'none'),
        ], $savedSprintConfig['levels']) : [],
    ];
}, $projectModules);

$employeeData = array_map(static fn(array $employee): array => [
    'id' => (int) $employee['id'],
    'name' => (string) $employee['name'],
    'user_id' => (string) ($employee['user_id'] ?? ''),
    'employee_status' => (string) ($employee['employee_status'] ?? 'Employee'),
], $assignedEmployees);
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <link rel="icon" type="image/png" href="assets/logo.png">
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Sprint Configuration</title>
    <link rel="stylesheet" href="app.css?v=<?= e((string) filemtime(__DIR__ . '/app.css')); ?>">
    <script src="https://unpkg.com/lucide@latest"></script>
</head>
<body class="admin-shell sprint-body">
    <div class="flex min-h-screen">
        <aside id="admin-sidebar" class="app-sidebar hidden w-64 flex-col border-r border-slate-200 bg-white lg:flex">
            <div class="sidebar-brand border-b border-slate-200">
                <h1 class="sidebar-brand-logo">
                    <img src="assets/logo (1).png" alt="Roriri Software Solutions" class="brand-logo brand-logo-sidebar">
                </h1>
                <p class="mt-1 text-xs text-slate-500">Admin Dashboard</p>
            </div>

            <nav class="flex-1 space-y-1 p-4">
                <a href="admin_dashboard.php?view=dashboard" class="nav-button sidebar-nav-link w-full rounded-lg px-4 py-3 text-left text-sm font-medium transition">
                    <span class="inline-flex items-center gap-3"><i data-lucide="layout-dashboard" class="h-5 w-5"></i>Dashboard</span>
                </a>
                <a href="admin_dashboard.php?view=employees" class="nav-button sidebar-nav-link w-full rounded-lg px-4 py-3 text-left text-sm font-medium transition">
                    <span class="inline-flex items-center gap-3"><i data-lucide="users" class="h-5 w-5"></i>Employees</span>
                </a>
                <a href="admin_dashboard.php?view=projects" class="nav-button sidebar-nav-link w-full rounded-lg px-4 py-3 text-left text-sm font-medium transition">
                    <span class="inline-flex items-center gap-3"><i data-lucide="briefcase-business" class="h-5 w-5"></i>Projects</span>
                </a>
                <a href="admin_dashboard.php?view=assign" class="nav-button sidebar-nav-link w-full rounded-lg bg-indigo-50 px-4 py-3 text-left text-sm font-medium transition">
                    <span class="inline-flex items-center gap-3"><i data-lucide="clipboard-check" class="h-5 w-5"></i>Project Assignment</span>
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
            <main class="sprint-page">
        <header class="sprint-topbar">
            <a href="admin_dashboard.php?view=assign" class="sprint-back-link" aria-label="Previous page" title="Previous page">
                <span aria-hidden="true">&larr;</span>
            </a>
            <button type="button" class="mobile-sidebar-toggle sprint-menu-toggle" data-sidebar-toggle aria-label="Open navigation" aria-controls="admin-sidebar" aria-expanded="false">
                <i data-lucide="menu" class="h-5 w-5"></i>
            </button>
        </header>

        <?php if ($flash): ?>
            <div class="sprint-flash <?= e($flash['type'] === 'success' ? 'success' : 'error'); ?>">
                <?= e($flash['message']); ?>
            </div>
        <?php endif; ?>

        <section class="sprint-hero">
            <div class="sprint-hero-main">
                <p class="sprint-eyebrow">Sprint configuration</p>
                <h1><?= e((string) $project['project_name']); ?></h1>
                <p><?= e($employeeSourceLabel); ?>: <?= e((string) ($pageMode === 'view' ? count($savedMemberIds) : count($assignedEmployees))); ?> member(s)</p>
            </div>
            <div class="sprint-metrics">
                <div class="sprint-metric sprint-static-metric">
                    <span>Project Name</span>
                    <strong><?= e((string) $project['project_name']); ?></strong>
                </div>
                <div class="sprint-metric sprint-static-metric">
                    <span id="sprint-value-label">Project Value</span>
                    <strong id="sprint-value-metric"><?= e(formatSprintCurrency($quotation)); ?></strong>
                </div>
                <div class="sprint-metric">
                    <span id="sprint-incentive-label">Incentive 15%</span>
                    <strong id="sprint-incentive-metric"><?= e(formatSprintCurrency($projectIncentive)); ?></strong>
                </div>
            </div>
        </section>

        <section class="sprint-toolbar">
            <div class="sprint-task-control">
                <label for="sprint-module-select">Choose Task</label>
                <div class="sprint-task-row sprint-module-toolbar-row">
                    <select id="sprint-module-select" class="sprint-task-select">
                        <?php if (empty($projectModules)): ?>
                            <option value="">No project modules found</option>
                        <?php else: ?>
                            <?php foreach ($projectModules as $module): ?>
                                <option value="<?= e((string) $module['id']); ?>" <?= $selectedModuleId === (int) $module['id'] ? 'selected' : ''; ?>>
                                    <?= e((string) $module['name']); ?>
                                </option>
                            <?php endforeach; ?>
                        <?php endif; ?>
                    </select>
                    <div class="sprint-filter-control">
                        <label for="sprint-module-filter">Show:</label>
                        <select id="sprint-module-filter" class="sprint-task-select">
                            <option value="all">All</option>
                            <?php foreach ($projectModules as $module): ?>
                                <option value="<?= e((string) $module['id']); ?>">
                                    <?= e((string) $module['name']); ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                </div>
            </div>
        </section>

        <form id="sprint-save-form" method="POST" class="hidden" aria-hidden="true">
            <input type="hidden" name="csrf_token" value="<?= e($_SESSION['csrf_token']); ?>">
            <input type="hidden" name="action" value="save_sprint_config">
            <input type="hidden" name="project_id" value="<?= e((string) $projectId); ?>">
            <input type="hidden" name="mode" value="<?= e($pageMode); ?>">
        </form>

        <div id="sprint-module-tables" class="sprint-module-tables">
            <section class="sprint-table-card">
                <div class="sprint-table-heading">
                    <div>
                        <h2>Sprint Reward Table</h2>
                        <p>Loading sprint modules...</p>
                    </div>
                    <span class="sprint-static-legend">Static setup cells</span>
                </div>
                <div class="sprint-table-scroll">
                    <table class="sprint-table" aria-label="Sprint reward calculation table">
                        <tbody>
                            <tr>
                                <td colspan="9" class="sprint-empty-cell">Loading sprint modules...</td>
                            </tr>
                        </tbody>
                    </table>
                </div>
            </section>
        </div>
            </main>
        </div>
    </div>

    <div id="sprint-task-modal" class="sprint-modal-backdrop hidden" aria-hidden="true">
        <div class="sprint-task-modal-card" role="dialog" aria-modal="true" aria-labelledby="sprint-task-modal-title">
            <header>
                <div>
                    <p class="sprint-eyebrow">Task library</p>
                    <h2 id="sprint-task-modal-title">Manage Tasks</h2>
                </div>
                <button type="button" class="sprint-modal-close" data-task-modal-close aria-label="Close task manager">
                    <i data-lucide="x" class="h-5 w-5"></i>
                </button>
            </header>

            <div class="sprint-modal-body">
                <section class="sprint-task-library" aria-label="Existing sprint tasks">
                    <?php foreach ($sprintTasks as $task): ?>
                        <article class="sprint-task-library-item">
                            <div>
                                <h3><?= e((string) $task['name']); ?></h3>
                                <p><?= e((string) count($task['levels'])); ?> level(s)</p>
                            </div>
                            <div class="sprint-task-chip-list">
                                <?php foreach ($task['levels'] as $level): ?>
                                    <span><?= e((string) $level['name']); ?> - <?= e(rtrim(rtrim(number_format((float) $level['points'], 2), '0'), '.')); ?>%</span>
                                <?php endforeach; ?>
                            </div>
                        </article>
                    <?php endforeach; ?>
                </section>

                <form method="POST" class="sprint-task-form">
                    <input type="hidden" name="csrf_token" value="<?= e($_SESSION['csrf_token']); ?>">
                    <input type="hidden" name="action" value="add_sprint_task">
                    <input type="hidden" name="project_id" value="<?= e((string) $projectId); ?>">

                    <label for="task-name">Task Name</label>
                    <input id="task-name" type="text" name="task_name" maxlength="100" required placeholder="Custom Task">

                    <div class="sprint-task-form-heading">
                        <label>Levels and Points</label>
                        <button type="button" data-add-level-row>
                            <i data-lucide="plus" class="h-4 w-4"></i>Add Level
                        </button>
                    </div>

                    <div id="sprint-level-form-list" class="sprint-level-form-list">
                        <div class="sprint-level-form-row">
                            <input type="text" name="level_names[]" maxlength="150" required placeholder="Level name">
                            <input type="number" name="level_points[]" min="1" max="100" step="0.01" required placeholder="Points">
                            <button type="button" data-remove-level-row aria-label="Remove level">
                                <i data-lucide="trash-2" class="h-4 w-4"></i>
                            </button>
                        </div>
                        <div class="sprint-level-form-row">
                            <input type="text" name="level_names[]" maxlength="150" required placeholder="Level name">
                            <input type="number" name="level_points[]" min="1" max="100" step="0.01" required placeholder="Points">
                            <button type="button" data-remove-level-row aria-label="Remove level">
                                <i data-lucide="trash-2" class="h-4 w-4"></i>
                            </button>
                        </div>
                    </div>

                    <footer>
                        <button type="button" class="sprint-secondary-button" data-task-modal-close>Cancel</button>
                        <button class="sprint-primary-button">Save Task</button>
                    </footer>
                </form>
            </div>
        </div>
    </div>

    <script>
        (function installSweetAlert() {
            function closeAlert(backdrop, resolve) {
                backdrop.remove();
                resolve();
            }

            window.showSweetAlert = function showSweetAlert(message, options = {}) {
                return new Promise(resolve => {
                    document.querySelectorAll('[data-sweet-alert-instance]').forEach(alert => alert.remove());

                    const backdrop = document.createElement('div');
                    backdrop.className = 'sweet-alert-backdrop fixed inset-0 z-50 flex items-center justify-center p-4';
                    backdrop.dataset.sweetAlertInstance = 'true';
                    backdrop.setAttribute('role', 'dialog');
                    backdrop.setAttribute('aria-modal', 'true');

                    const card = document.createElement('div');
                    card.className = 'sweet-alert-card';

                    const bar = document.createElement('div');
                    bar.className = 'sweet-alert-bar';

                    const body = document.createElement('div');
                    body.className = 'sweet-alert-body';

                    const icon = document.createElement('span');
                    icon.className = 'sweet-alert-icon';
                    icon.innerHTML = '<i data-lucide="info" class="h-6 w-6"></i>';

                    const copy = document.createElement('div');
                    const title = document.createElement('h3');
                    title.className = 'sweet-alert-title';
                    title.textContent = options.title || 'Message';
                    const text = document.createElement('p');
                    text.className = 'sweet-alert-message';
                    text.textContent = String(message ?? '');
                    copy.append(title, text);

                    const actions = document.createElement('div');
                    actions.className = 'sweet-alert-actions';
                    const okButton = document.createElement('button');
                    okButton.type = 'button';
                    okButton.className = 'sweet-alert-button';
                    okButton.textContent = options.confirmText || 'OK';
                    actions.appendChild(okButton);

                    body.append(icon, copy);
                    card.append(bar, body, actions);
                    backdrop.appendChild(card);
                    document.body.appendChild(backdrop);
                    window.lucide?.createIcons();
                    okButton.focus();

                    okButton.addEventListener('click', () => closeAlert(backdrop, resolve));
                    backdrop.addEventListener('click', event => {
                        if (event.target === backdrop) {
                            closeAlert(backdrop, resolve);
                        }
                    });
                    document.addEventListener('keydown', function onKeydown(event) {
                        if (event.key !== 'Escape' && event.key !== 'Enter') return;
                        document.removeEventListener('keydown', onKeydown);
                        if (document.body.contains(backdrop)) {
                            closeAlert(backdrop, resolve);
                        }
                    });
                });
            };

            window.alert = message => {
                window.showSweetAlert(message);
            };
        })();
    </script>

    <script>
        (() => {
            const sidebarToggleButtons = document.querySelectorAll('[data-sidebar-toggle]');
            const sidebarCloseTargets = document.querySelectorAll('[data-sidebar-close]');

            function setSidebarOpen(isOpen) {
                document.body.classList.toggle('sidebar-open', isOpen);
                sidebarToggleButtons.forEach(button => {
                    button.setAttribute('aria-expanded', String(isOpen));
                });
            }

            sidebarToggleButtons.forEach(button => {
                button.addEventListener('click', () => {
                    setSidebarOpen(!document.body.classList.contains('sidebar-open'));
                });
            });

            sidebarCloseTargets.forEach(target => {
                target.addEventListener('click', () => setSidebarOpen(false));
            });

            document.querySelectorAll('.app-sidebar a').forEach(link => {
                link.addEventListener('click', () => setSidebarOpen(false));
            });

            document.addEventListener('keydown', event => {
                if (event.key === 'Escape') {
                    setSidebarOpen(false);
                }
            });
        })();
    </script>

    <script type="text/plain" id="sprint-legacy-script-disabled">
        const sprintProject = {
            id: <?= (int) $project['id']; ?>,
            name: <?= json_encode((string) $project['project_name'], JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT); ?>,
            quotation: <?= json_encode($quotation); ?>,
            incentive: <?= json_encode($projectIncentive); ?>
        };
        const sprintTasks = <?= json_encode($taskData, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT); ?>;
        const sprintEmployees = <?= json_encode($employeeData, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT); ?>;
        const savedSprintRows = [];
        const initialTaskId = 0;
        const isViewMode = <?= json_encode($pageMode === 'view'); ?>;
        const deductionMap = {
            none: 0,
            first: 20,
            second: 40,
            third: 60
        };
        const reworkLabels = {
            none: 'None',
            first: 'First Rework',
            second: 'Second Rework',
            third: 'Third Rework'
        };

        const taskSelect = document.getElementById('sprint-task-select');
        const tableBody = document.getElementById('sprint-table-body');
        const tableFoot = document.getElementById('sprint-table-foot');
        const tableSubtitle = document.getElementById('sprint-table-subtitle');
        const taskModal = document.getElementById('sprint-task-modal');
        const levelFormList = document.getElementById('sprint-level-form-list');
        const sprintSaveForm = document.getElementById('sprint-save-form');
        const sprintSaveTaskId = document.getElementById('sprint-save-task-id');
        const sprintSavePayload = document.getElementById('sprint-save-payload');
        let sprintRows = [];

        function escapeHtml(value) {
            return String(value).replace(/[&<>"']/g, character => ({
                '&': '&amp;',
                '<': '&lt;',
                '>': '&gt;',
                '"': '&quot;',
                "'": '&#039;'
            }[character]));
        }

        function formatNumber(value) {
            return new Intl.NumberFormat('en-IN', {
                minimumFractionDigits: 2,
                maximumFractionDigits: 2
            }).format(Number(value) || 0);
        }

        function formatMoney(value) {
            return `Rs. ${formatNumber(value)}`;
        }

        function formatReward(value) {
            return `
                <span class="sprint-reward-amount">
                    <img src="assets/reward-coin.svg" alt="" class="sprint-reward-coin" aria-hidden="true">
                    <span>${formatNumber(value)}</span>
                </span>
            `;
        }

        function formatPoints(value) {
            const number = Number(value) || 0;
            return Number.isInteger(number) ? String(number) : number.toFixed(2).replace(/0+$/, '').replace(/\.$/, '');
        }

        function getTaskById(taskId) {
            return sprintTasks.find(task => Number(task.id) === Number(taskId));
        }

        function rowsForTask(task) {
            const savedByLevel = new Map(savedSprintRows.map(row => [Number(row.levelId), row]));

            return task.levels.map(level => {
                const saved = savedByLevel.get(Number(level.id));
                return {
                    taskId: Number(task.id),
                    levelId: Number(level.id),
                    levelName: level.name,
                    points: Number(level.points),
                    employeeIds: Array.isArray(saved?.employeeIds) ? saved.employeeIds.map(Number) : [],
                    employeeNames: Array.isArray(saved?.employeeNames) ? saved.employeeNames : [],
                    rework: saved?.rework || 'none'
                };
            });
        }

        function getEmployeeInitials(name) {
            return String(name)
                .split(/\s+/)
                .filter(Boolean)
                .map(part => part[0])
                .slice(0, 2)
                .join('')
                .toUpperCase();
        }

        function calculateRow(row) {
            const points = Number(row.points) || 0;
            const amount = sprintProject.incentive * (points / 100);
            const eligible = amount / 100;
            const deductionPercent = deductionMap[row.rework] ?? 0;
            const deductionRewards = eligible * (deductionPercent / 100);
            const gained = eligible - deductionRewards;

            return {
                points,
                amount,
                eligible,
                deductionPercent,
                deductionRewards,
                gained
            };
        }

        function memberPickerMarkup(row, rowIndex) {
            const selectedIds = Array.isArray(row.employeeIds) ? row.employeeIds.map(Number).filter(Number.isFinite) : [];
            const selectedEmployees = sprintEmployees.filter(employee => selectedIds.includes(Number(employee.id)));
            const fallbackNames = selectedIds.length > 0 && Array.isArray(row.employeeNames) ? row.employeeNames.filter(Boolean) : [];
            const selectedNames = selectedEmployees.length > 0
                ? selectedEmployees.map(employee => employee.name)
                : fallbackNames;
            const summary = selectedNames.length === 0
                ? 'Select members'
                : selectedNames.length <= 2
                    ? selectedNames.join(', ')
                    : `${selectedNames.slice(0, 2).join(', ')} +${selectedNames.length - 2}`;

            if (isViewMode) {
                if (selectedNames.length === 0) {
                    return '<div class="sprint-no-members">No members selected</div>';
                }

                return `
                    <div class="sprint-member-chip-list">
                        ${selectedNames.map(name => `<span>${escapeHtml(name)}</span>`).join('')}
                    </div>
                `;
            }

            if (sprintEmployees.length === 0) {
                return '<div class="sprint-no-members">No available employees</div>';
            }

            const options = sprintEmployees.map(employee => {
                const checked = row.employeeIds.includes(Number(employee.id)) ? 'checked' : '';
                return `
                    <label class="sprint-member-option">
                        <input type="checkbox" data-row-index="${rowIndex}" value="${employee.id}" ${checked}>
                        <span class="sprint-member-avatar">${escapeHtml(getEmployeeInitials(employee.name))}</span>
                        <span>
                            <strong>${escapeHtml(employee.name)}</strong>
                            <small>${escapeHtml(employee.user_id || employee.employee_status || 'Employee')}</small>
                        </span>
                    </label>
                `;
            }).join('');

            return `
                <div class="sprint-member-picker">
                    <button type="button" class="sprint-member-trigger" data-member-trigger aria-expanded="false">
                        <span>${escapeHtml(summary)}</span>
                        <i data-lucide="chevron-down" class="h-4 w-4"></i>
                    </button>
                    <div class="sprint-member-menu hidden">
                        ${options}
                    </div>
                </div>
            `;
        }

        function renderSprintTable() {
            const selectedTask = getTaskById(taskSelect?.value);

            if (!selectedTask) {
                sprintRows = [];
                if (sprintSaveTaskId) sprintSaveTaskId.value = '';
                tableBody.innerHTML = '<tr><td colspan="9" class="sprint-empty-cell">Choose a task to generate sprint levels.</td></tr>';
                tableFoot.classList.add('hidden');
                tableFoot.innerHTML = '';
                tableSubtitle.textContent = 'Choose a task to generate sprint levels.';
                return;
            }

            if (sprintSaveTaskId) {
                sprintSaveTaskId.value = String(selectedTask.id);
            }

            if (sprintRows.length === 0 || sprintRows[0]?.taskId !== Number(selectedTask.id)) {
                sprintRows = rowsForTask(selectedTask);
            }

            tableSubtitle.textContent = `${selectedTask.name} - ${sprintRows.length} sprint level(s)`;

            let amountTotal = 0;
            let eligibleTotal = 0;
            let deductionTotal = 0;
            let gainedTotal = 0;

            tableBody.innerHTML = sprintRows.map((row, rowIndex) => {
                const calculated = calculateRow(row);
                amountTotal += calculated.amount;
                eligibleTotal += calculated.eligible;
                deductionTotal += calculated.deductionRewards;
                gainedTotal += calculated.gained;

                const reworkOptions = Object.entries(reworkLabels).map(([value, label]) => {
                    const selected = row.rework === value ? 'selected' : '';
                    return `<option value="${value}" ${selected}>${label}</option>`;
                }).join('');
                const reworkCell = isViewMode
                    ? `<span class="sprint-rework-pill">${escapeHtml(reworkLabels[row.rework] || 'None')}</span>`
                    : `
                        <select class="sprint-rework-select" data-rework-row="${rowIndex}">
                            ${reworkOptions}
                        </select>
                    `;

                return `
                    <tr>
                        <td class="sprint-static-cell sprint-level-cell">
                            <div class="sprint-level-name">${escapeHtml(row.levelName)}</div>
                            ${memberPickerMarkup(row, rowIndex)}
                        </td>
                        <td class="sprint-static-cell sprint-number-cell">${formatPoints(calculated.points)}</td>
                        <td>${formatMoney(calculated.amount)}</td>
                        <td>${formatPoints(calculated.points)}%</td>
                        <td>${formatReward(calculated.eligible)}</td>
                        <td>${reworkCell}</td>
                        <td>${calculated.deductionPercent}%</td>
                        <td>${formatReward(calculated.deductionRewards)}</td>
                        <td class="sprint-gained-cell">${formatReward(calculated.gained)}</td>
                    </tr>
                `;
            }).join('');

            tableFoot.classList.remove('hidden');
            tableFoot.innerHTML = `
                <tr>
                    <td colspan="2">Totals</td>
                    <td>${formatMoney(amountTotal)}</td>
                    <td>100%</td>
                    <td>${formatReward(eligibleTotal)}</td>
                    <td></td>
                    <td></td>
                    <td>${formatReward(deductionTotal)}</td>
                    <td>${formatReward(gainedTotal)}</td>
                </tr>
            `;
            window.lucide?.createIcons();
        }

        function closeMemberMenus(exceptPicker = null) {
            document.querySelectorAll('.sprint-member-picker').forEach(picker => {
                if (picker === exceptPicker) return;
                picker.querySelector('.sprint-member-menu')?.classList.add('hidden');
                picker.querySelector('[data-member-trigger]')?.setAttribute('aria-expanded', 'false');
            });
        }

        taskSelect?.addEventListener('change', () => {
            sprintRows = [];
            renderSprintTable();
        });

        tableBody?.addEventListener('click', event => {
            if (isViewMode) return;
            const trigger = event.target.closest('[data-member-trigger]');
            if (!trigger) return;

            const picker = trigger.closest('.sprint-member-picker');
            const menu = picker?.querySelector('.sprint-member-menu');
            if (!picker || !menu) return;

            const shouldOpen = menu.classList.contains('hidden');
            closeMemberMenus(picker);
            menu.classList.toggle('hidden', !shouldOpen);
            trigger.setAttribute('aria-expanded', String(shouldOpen));
        });

        tableBody?.addEventListener('change', event => {
            if (isViewMode) return;
            const checkbox = event.target.closest('.sprint-member-option input[type="checkbox"]');
            const reworkSelect = event.target.closest('[data-rework-row]');

            if (checkbox) {
                const rowIndex = Number(checkbox.dataset.rowIndex);
                const employeeId = Number(checkbox.value);
                const row = sprintRows[rowIndex];
                if (!row) return;

                if (checkbox.checked) {
                    row.employeeIds = [...new Set([...row.employeeIds, employeeId])];
                } else {
                    row.employeeIds = row.employeeIds.filter(id => id !== employeeId);
                }

                renderSprintTable();
            }

            if (reworkSelect) {
                const row = sprintRows[Number(reworkSelect.dataset.reworkRow)];
                if (!row) return;
                row.rework = reworkSelect.value;
                renderSprintTable();
            }
        });

        document.addEventListener('click', event => {
            if (event.target.closest('.sprint-member-picker')) return;
            closeMemberMenus();
        });

        function setTaskModalOpen(isOpen) {
            taskModal?.classList.toggle('hidden', !isOpen);
            taskModal?.setAttribute('aria-hidden', String(!isOpen));
            if (isOpen) {
                window.setTimeout(() => document.getElementById('task-name')?.focus(), 80);
            }
        }

        document.querySelectorAll('[data-task-modal-open]').forEach(button => {
            button.addEventListener('click', () => setTaskModalOpen(true));
        });

        document.querySelectorAll('[data-task-modal-close]').forEach(button => {
            button.addEventListener('click', () => setTaskModalOpen(false));
        });

        taskModal?.addEventListener('click', event => {
            if (event.target === taskModal) setTaskModalOpen(false);
        });

        function createLevelFormRow() {
            const row = document.createElement('div');
            row.className = 'sprint-level-form-row';
            row.innerHTML = `
                <input type="text" name="level_names[]" maxlength="150" required placeholder="Level name">
                <input type="number" name="level_points[]" min="1" max="100" step="0.01" required placeholder="Points">
                <button type="button" data-remove-level-row aria-label="Remove level">
                    <i data-lucide="trash-2" class="h-4 w-4"></i>
                </button>
            `;
            return row;
        }

        document.querySelector('[data-add-level-row]')?.addEventListener('click', () => {
            levelFormList?.appendChild(createLevelFormRow());
            window.lucide?.createIcons();
        });

        levelFormList?.addEventListener('click', event => {
            const removeButton = event.target.closest('[data-remove-level-row]');
            if (!removeButton) return;

            const rows = [...levelFormList.querySelectorAll('.sprint-level-form-row')];
            if (rows.length <= 1) return;
            removeButton.closest('.sprint-level-form-row')?.remove();
        });

        sprintSaveForm?.addEventListener('submit', event => {
            if (isViewMode) {
                event.preventDefault();
                return;
            }

            const selectedTask = getTaskById(taskSelect?.value);
            if (!selectedTask || sprintRows.length === 0) {
                event.preventDefault();
                window.alert('Choose a sprint task before saving.');
                return;
            }

            const missingLevel = sprintRows.find(row => !Array.isArray(row.employeeIds) || row.employeeIds.length === 0);
            if (missingLevel) {
                event.preventDefault();
                window.alert(`Choose at least one employee for ${missingLevel.levelName}.`);
                return;
            }

            if (sprintSaveTaskId) {
                sprintSaveTaskId.value = String(selectedTask.id);
            }

            if (sprintSavePayload) {
                sprintSavePayload.value = JSON.stringify({
                    rows: sprintRows.map(row => ({
                        taskId: row.taskId,
                        levelId: row.levelId,
                        employeeIds: row.employeeIds,
                        rework: row.rework
                    }))
                });
            }
        });

        if (initialTaskId > 0 && taskSelect) {
            taskSelect.value = String(initialTaskId);
        }

        renderSprintTable();
        window.lucide?.createIcons();
    </script>
    <script>
        const sprintProject = {
            id: <?= (int) $project['id']; ?>,
            name: <?= json_encode((string) $project['project_name'], JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT); ?>,
            quotation: <?= json_encode($quotation); ?>,
            incentive: <?= json_encode($projectIncentive); ?>
        };
        const sprintModules = <?= json_encode($moduleData, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT); ?>;
        const sprintTasks = <?= json_encode($taskData, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT); ?>;
        const sprintEmployees = <?= json_encode($employeeData, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT); ?>;
        const sprintEmployeeIds = new Set(sprintEmployees.map(employee => Number(employee.id)));
        const initialModuleId = <?= json_encode($selectedModuleId); ?>;
        const isViewMode = <?= json_encode($pageMode === 'view'); ?>;
        const deductionMap = { none: 0, first: 20, second: 40, third: 60 };
        const reworkLabels = {
            none: 'None',
            first: 'First Rework',
            second: 'Second Rework',
            third: 'Third Rework'
        };

        const moduleSelect = document.getElementById('sprint-module-select');
        const moduleFilter = document.getElementById('sprint-module-filter');
        const moduleTables = document.getElementById('sprint-module-tables');
        const valueLabel = document.getElementById('sprint-value-label');
        const valueMetric = document.getElementById('sprint-value-metric');
        const incentiveLabel = document.getElementById('sprint-incentive-label');
        const incentiveMetric = document.getElementById('sprint-incentive-metric');
        const sprintSaveForm = document.getElementById('sprint-save-form');
        const csrfToken = sprintSaveForm?.querySelector('[name="csrf_token"]')?.value || '';
        const sprintRequestUrl = `sprint_config.php?project_id=${encodeURIComponent(sprintProject.id)}&mode=edit`;
        const moduleState = new Map();

        function escapeHtml(value) {
            return String(value).replace(/[&<>"']/g, character => ({
                '&': '&amp;',
                '<': '&lt;',
                '>': '&gt;',
                '"': '&quot;',
                "'": '&#039;'
            }[character]));
        }

        function formatNumber(value) {
            return new Intl.NumberFormat('en-IN', {
                minimumFractionDigits: 2,
                maximumFractionDigits: 2
            }).format(Number(value) || 0);
        }

        function formatMoney(value) {
            return `Rs. ${formatNumber(value)}`;
        }

        function formatReward(value) {
            return `
                <span class="sprint-reward-amount">
                    <img src="assets/reward-coin.svg" alt="" class="sprint-reward-coin" aria-hidden="true">
                    <span>${formatNumber(value)}</span>
                </span>
            `;
        }

        function formatPoints(value) {
            const number = Number(value) || 0;
            return Number.isInteger(number) ? String(number) : number.toFixed(2).replace(/0+$/, '').replace(/\.$/, '');
        }

        function getTaskById(taskId) {
            return sprintTasks.find(task => Number(task.id) === Number(taskId));
        }

        function getModuleById(moduleId) {
            return sprintModules.find(module => Number(module.id) === Number(moduleId));
        }

        function getEmployeeInitials(name) {
            return String(name)
                .split(/\s+/)
                .filter(Boolean)
                .map(part => part[0])
                .slice(0, 2)
                .join('')
                .toUpperCase();
        }

        function selectableEmployeeIds(employeeIds) {
            const ids = Array.isArray(employeeIds) ? employeeIds.map(Number).filter(Number.isFinite) : [];
            return isViewMode ? ids : ids.filter(id => sprintEmployeeIds.has(id));
        }

        function rowsForModule(module) {
            const task = getTaskById(module.taskId);
            const savedRows = Array.isArray(module.savedRows) ? module.savedRows : [];
            const savedByLevel = new Map(savedRows.map(row => [Number(row.levelId), row]));

            if (!task || !Array.isArray(task.levels) || task.levels.length === 0) {
                return savedRows.map(row => ({
                    taskId: Number(module.taskId) || Number(row.taskId) || 0,
                    levelId: Number(row.levelId),
                    levelName: row.levelName,
                    points: Number(row.points),
                    employeeIds: selectableEmployeeIds(row.employeeIds),
                    employeeNames: Array.isArray(row.employeeNames) ? row.employeeNames : [],
                    rework: row.rework || 'none'
                }));
            }

            return task.levels.map(level => {
                const saved = savedByLevel.get(Number(level.id));
                return {
                    taskId: Number(task.id),
                    levelId: Number(level.id),
                    levelName: level.name,
                    points: Number(level.points),
                    employeeIds: selectableEmployeeIds(saved?.employeeIds),
                    employeeNames: Array.isArray(saved?.employeeNames) ? saved.employeeNames : [],
                    rework: saved?.rework || 'none'
                };
            });
        }

        function initialiseModuleState() {
            moduleState.clear();
            sprintModules.forEach(module => {
                moduleState.set(Number(module.id), {
                    module,
                    taskId: Number(module.taskId) || 0,
                    rows: rowsForModule(module)
                });
            });
        }

        function calculateRow(row, module) {
            const points = Number(row.points) || 0;
            const incentive = Number(module.incentive) || 0;
            const amount = incentive * (points / 100);
            const eligible = amount / 100;
            const deductionPercent = deductionMap[row.rework] ?? 0;
            const deductionRewards = eligible * (deductionPercent / 100);
            const gained = eligible - deductionRewards;

            return { points, amount, eligible, deductionPercent, deductionRewards, gained };
        }

        function memberPickerMarkup(row, moduleId, rowIndex) {
            const selectedIds = Array.isArray(row.employeeIds) ? row.employeeIds.map(Number).filter(Number.isFinite) : [];
            const selectedEmployees = sprintEmployees.filter(employee => selectedIds.includes(Number(employee.id)));
            const fallbackNames = selectedIds.length > 0 && Array.isArray(row.employeeNames) ? row.employeeNames.filter(Boolean) : [];
            const selectedNames = selectedEmployees.length > 0
                ? selectedEmployees.map(employee => employee.name)
                : fallbackNames;
            const summary = selectedNames.length === 0
                ? 'Select members'
                : selectedNames.length <= 2
                    ? selectedNames.join(', ')
                    : `${selectedNames.slice(0, 2).join(', ')} +${selectedNames.length - 2}`;

            if (isViewMode) {
                if (selectedNames.length === 0) {
                    return '<div class="sprint-no-members">No members selected</div>';
                }

                return `
                    <div class="sprint-member-chip-list">
                        ${selectedNames.map(name => `<span>${escapeHtml(name)}</span>`).join('')}
                    </div>
                `;
            }

            if (sprintEmployees.length === 0) {
                return '<div class="sprint-no-members">No available employees</div>';
            }

            const options = sprintEmployees.map(employee => {
                const checked = row.employeeIds.includes(Number(employee.id)) ? 'checked' : '';
                return `
                    <label class="sprint-member-option">
                        <input type="checkbox" data-module-id="${moduleId}" data-row-index="${rowIndex}" value="${employee.id}" ${checked}>
                        <span class="sprint-member-avatar">${escapeHtml(getEmployeeInitials(employee.name))}</span>
                        <span>
                            <strong>${escapeHtml(employee.name)}</strong>
                            <small>${escapeHtml(employee.user_id || employee.employee_status || 'Employee')}</small>
                        </span>
                    </label>
                `;
            }).join('');

            return `
                <div class="sprint-member-picker">
                    <button type="button" class="sprint-member-trigger" data-member-trigger aria-expanded="false">
                        <span>${escapeHtml(summary)}</span>
                        <i data-lucide="chevron-down" class="h-4 w-4"></i>
                    </button>
                    <div class="sprint-member-menu hidden">
                        ${options}
                    </div>
                </div>
            `;
        }

        function tableHeaderMarkup() {
            return `
                <thead>
                    <tr>
                        <th>Levels</th>
                        <th>Points</th>
                        <th>Amount</th>
                        <th>Percentage</th>
                        <th>Eligible Rewards</th>
                        <th>Rework</th>
                        <th>Deduction</th>
                        <th>Deduction Rewards</th>
                        <th>Gained Rewards</th>
                    </tr>
                </thead>
            `;
        }

        function renderModuleRows(state) {
            const { module, rows } = state;

            if (rows.length === 0) {
                return {
                    body: `<tr><td colspan="9" class="sprint-empty-cell">No sprint levels are available for ${escapeHtml(module.name)}.</td></tr>`,
                    foot: ''
                };
            }

            let amountTotal = 0;
            let pointTotal = 0;
            let eligibleTotal = 0;
            let deductionTotal = 0;
            let gainedTotal = 0;

            const body = rows.map((row, rowIndex) => {
                const calculated = calculateRow(row, module);
                amountTotal += calculated.amount;
                pointTotal += calculated.points;
                eligibleTotal += calculated.eligible;
                deductionTotal += calculated.deductionRewards;
                gainedTotal += calculated.gained;

                const reworkOptions = Object.entries(reworkLabels).map(([value, label]) => {
                    const selected = row.rework === value ? 'selected' : '';
                    return `<option value="${value}" ${selected}>${label}</option>`;
                }).join('');
                const reworkCell = isViewMode
                    ? `<span class="sprint-rework-pill">${escapeHtml(reworkLabels[row.rework] || 'None')}</span>`
                    : `
                        <select class="sprint-rework-select" data-rework-module="${module.id}" data-rework-row="${rowIndex}">
                            ${reworkOptions}
                        </select>
                    `;

                return `
                    <tr>
                        <td class="sprint-static-cell sprint-level-cell">
                            <div class="sprint-level-name">${escapeHtml(row.levelName)}</div>
                            ${memberPickerMarkup(row, module.id, rowIndex)}
                        </td>
                        <td class="sprint-static-cell sprint-number-cell">${formatPoints(calculated.points)}</td>
                        <td>${formatMoney(calculated.amount)}</td>
                        <td>${formatPoints(calculated.points)}%</td>
                        <td>${formatReward(calculated.eligible)}</td>
                        <td>${reworkCell}</td>
                        <td>${calculated.deductionPercent}%</td>
                        <td>${formatReward(calculated.deductionRewards)}</td>
                        <td class="sprint-gained-cell">${formatReward(calculated.gained)}</td>
                    </tr>
                `;
            }).join('');

            const foot = `
                <tfoot>
                    <tr>
                        <td colspan="2">Totals</td>
                        <td>${formatMoney(amountTotal)}</td>
                        <td>${formatPoints(pointTotal)}%</td>
                        <td>${formatReward(eligibleTotal)}</td>
                        <td></td>
                        <td></td>
                        <td>${formatReward(deductionTotal)}</td>
                        <td>${formatReward(gainedTotal)}</td>
                    </tr>
                </tfoot>
            `;

            return { body, foot };
        }

        function visibleModules() {
            const filterValue = moduleFilter?.value || 'all';
            if (filterValue === 'all') return sprintModules;
            const module = getModuleById(filterValue);
            return module ? [module] : sprintModules;
        }

        function updateMetrics() {
            const filterValue = moduleFilter?.value || 'all';
            const module = filterValue === 'all' ? null : getModuleById(filterValue);

            if (module) {
                valueLabel.textContent = 'Module Value';
                incentiveLabel.textContent = 'Module Incentive 15%';
                valueMetric.textContent = formatMoney(module.amount);
                incentiveMetric.textContent = formatMoney(module.incentive);
                return;
            }

            valueLabel.textContent = 'Project Value';
            incentiveLabel.textContent = 'Incentive 15%';
            valueMetric.textContent = formatMoney(sprintProject.quotation);
            incentiveMetric.textContent = formatMoney(sprintProject.incentive);
        }

        function renderModuleCards() {
            updateMetrics();

            if (!moduleTables) return;
            const modules = visibleModules();

            if (sprintModules.length === 0) {
                moduleTables.innerHTML = `
                    <section class="sprint-table-card">
                        <div class="sprint-table-heading">
                            <div>
                                <h2>Sprint Reward Table</h2>
                                <p>No project modules are mapped to this project.</p>
                            </div>
                        </div>
                        <div class="sprint-empty-cell">Add modules in Project Details to configure sprint rewards.</div>
                    </section>
                `;
                return;
            }

            moduleTables.innerHTML = modules.map(module => {
                const state = moduleState.get(Number(module.id));
                if (!state) return '';
                const rowsMarkup = renderModuleRows(state);
                const saveButton = isViewMode ? '' : `
                    <button type="button" class="sprint-primary-button" data-save-module="${module.id}" ${state.rows.length === 0 ? 'disabled' : ''}>
                        <i data-lucide="save" class="h-4 w-4"></i>Save
                    </button>
                `;

                return `
                    <section class="sprint-table-card sprint-module-card" data-module-card="${module.id}">
                        <div class="sprint-table-heading">
                            <div>
                                <h2>${escapeHtml(module.name)}</h2>
                                <p>${formatMoney(module.amount)} module value - ${state.rows.length} sprint level(s)</p>
                            </div>
                            <div class="sprint-table-actions">
                                <span class="sprint-module-save-status" data-save-status="${module.id}"></span>
                                <span class="sprint-static-legend">Static setup cells</span>
                                ${saveButton}
                            </div>
                        </div>
                        <div class="sprint-table-scroll">
                            <table class="sprint-table" aria-label="${escapeHtml(module.name)} sprint reward calculation table">
                                ${tableHeaderMarkup()}
                                <tbody>${rowsMarkup.body}</tbody>
                                ${rowsMarkup.foot}
                            </table>
                        </div>
                    </section>
                `;
            }).join('');

            window.lucide?.createIcons();
        }

        function closeMemberMenus(exceptPicker = null) {
            document.querySelectorAll('.sprint-member-picker').forEach(picker => {
                if (picker === exceptPicker) return;
                picker.querySelector('.sprint-member-menu')?.classList.add('hidden');
                picker.querySelector('[data-member-trigger]')?.setAttribute('aria-expanded', 'false');
            });
        }

        function setSaveStatus(moduleId, message, isError = false) {
            const status = document.querySelector(`[data-save-status="${moduleId}"]`);
            if (!status) return;
            status.textContent = message;
            status.classList.toggle('is-error', isError);
        }

        async function saveModule(moduleId, button) {
            if (isViewMode) return;
            const state = moduleState.get(Number(moduleId));
            if (!state || state.rows.length === 0 || !state.taskId) {
                window.alert('No sprint levels are available for this module.');
                return;
            }

            const missingLevel = state.rows.find(row => !Array.isArray(row.employeeIds) || row.employeeIds.length === 0);
            if (missingLevel) {
                window.alert(`Choose at least one employee for ${missingLevel.levelName}.`);
                return;
            }

            const formData = new FormData();
            formData.append('csrf_token', csrfToken);
            formData.append('ajax', '1');
            formData.append('action', 'save_sprint_config');
            formData.append('project_id', String(sprintProject.id));
            formData.append('mode', 'edit');
            formData.append('module_id', String(moduleId));
            formData.append('task_id', String(state.taskId));
            formData.append('sprint_payload', JSON.stringify({
                rows: state.rows.map(row => ({
                    taskId: state.taskId,
                    levelId: row.levelId,
                    employeeIds: row.employeeIds,
                    rework: row.rework
                }))
            }));

            button.disabled = true;
            setSaveStatus(moduleId, 'Saving...');

            try {
                const response = await fetch(sprintRequestUrl, {
                    method: 'POST',
                    headers: { 'X-Requested-With': 'XMLHttpRequest' },
                    body: formData
                });
                const data = await response.json();

                if (!response.ok || !data.ok) {
                    throw new Error(data.message || 'Unable to save this module.');
                }

                state.module.savedRows = Array.isArray(data.rows) ? data.rows : state.rows;
                setSaveStatus(moduleId, data.message || 'Saved.');
                window.setTimeout(() => setSaveStatus(moduleId, ''), 3500);
            } catch (error) {
                setSaveStatus(moduleId, error.message || 'Unable to save this module.', true);
            } finally {
                button.disabled = false;
            }
        }

        moduleSelect?.addEventListener('change', () => {
            if (!moduleSelect.value) return;
            moduleFilter.value = moduleSelect.value;
            renderModuleCards();
        });

        moduleFilter?.addEventListener('change', () => {
            if (moduleFilter.value !== 'all' && moduleSelect) {
                moduleSelect.value = moduleFilter.value;
            }
            renderModuleCards();
        });

        moduleTables?.addEventListener('click', event => {
            const saveButton = event.target.closest('[data-save-module]');
            if (saveButton) {
                saveModule(Number(saveButton.dataset.saveModule), saveButton);
                return;
            }

            if (isViewMode) return;
            const trigger = event.target.closest('[data-member-trigger]');
            if (!trigger) return;

            const picker = trigger.closest('.sprint-member-picker');
            const menu = picker?.querySelector('.sprint-member-menu');
            if (!picker || !menu) return;

            const shouldOpen = menu.classList.contains('hidden');
            closeMemberMenus(picker);
            menu.classList.toggle('hidden', !shouldOpen);
            trigger.setAttribute('aria-expanded', String(shouldOpen));
        });

        moduleTables?.addEventListener('change', event => {
            if (isViewMode) return;
            const checkbox = event.target.closest('.sprint-member-option input[type="checkbox"]');
            const reworkSelect = event.target.closest('[data-rework-module]');

            if (checkbox) {
                const moduleId = Number(checkbox.dataset.moduleId);
                const rowIndex = Number(checkbox.dataset.rowIndex);
                const employeeId = Number(checkbox.value);
                const row = moduleState.get(moduleId)?.rows[rowIndex];
                if (!row) return;

                if (checkbox.checked) {
                    row.employeeIds = [...new Set([...row.employeeIds, employeeId])];
                } else {
                    row.employeeIds = row.employeeIds.filter(id => id !== employeeId);
                }

                renderModuleCards();
            }

            if (reworkSelect) {
                const moduleId = Number(reworkSelect.dataset.reworkModule);
                const row = moduleState.get(moduleId)?.rows[Number(reworkSelect.dataset.reworkRow)];
                if (!row) return;
                row.rework = reworkSelect.value;
                renderModuleCards();
            }
        });

        document.addEventListener('click', event => {
            if (event.target.closest('.sprint-member-picker')) return;
            closeMemberMenus();
        });

        initialiseModuleState();
        if (initialModuleId > 0 && moduleSelect) {
            moduleSelect.value = String(initialModuleId);
        }
        if (moduleFilter) {
            moduleFilter.value = 'all';
        }
        renderModuleCards();
        window.lucide?.createIcons();
    </script>
</body>
</html>
