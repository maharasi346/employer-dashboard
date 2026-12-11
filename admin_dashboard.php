<?php
require_once 'auth_guard.php';
require_once 'db.php';
require_once 'profile_photo.php';
require_once 'chat_schema.php';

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

function formatCurrency($amount): string
{
    return '₹' . number_format((float) $amount, 0);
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

function normalizeTextValue(string $value): string
{
    return preg_replace('/\s+/u', ' ', trim($value)) ?? trim($value);
}

function isValidName(string $value): bool
{
    return preg_match("/^[\p{L}][\p{L}\p{M}\s.'-]{1,99}$/u", $value) === 1;
}

function isValidProjectName(string $value): bool
{
    $length = mb_strlen($value);

    return $length >= 2
        && $length <= 150
        && preg_match('/[\p{L}\p{N}]/u', $value) === 1;
}

function isValidProjectModuleName(string $value): bool
{
    $length = mb_strlen($value);

    return $length >= 2
        && $length <= 150
        && preg_match('/[\p{L}\p{N}]/u', $value) === 1;
}

function projectEditableStatusOptions(): array
{
    return [
        'ongoing' => 'Ongoing',
        'in_process' => 'In Process',
        'on_hold' => 'On Hold',
        'completed' => 'Completed',
    ];
}

function projectStatusLabel(string $status): string
{
    $labels = [
        'unassigned' => 'Unassigned',
        'assigned' => 'Ongoing',
    ] + projectEditableStatusOptions();

    return $labels[$status] ?? ucwords(str_replace('_', ' ', $status));
}

function projectStatusClass(string $status): string
{
    return match ($status) {
        'assigned', 'ongoing' => 'is-ongoing',
        'in_process' => 'is-in-process',
        'on_hold' => 'is-on-hold',
        'completed' => 'is-completed',
        default => 'is-unassigned',
    };
}

function adminQuoteIdentifier(string $identifier): string
{
    return '`' . str_replace('`', '``', $identifier) . '`';
}

function adminTableExists(PDO $pdo, string $tableName): bool
{
    $stmt = $pdo->prepare("
        SELECT TABLE_NAME
        FROM information_schema.TABLES
        WHERE TABLE_SCHEMA = DATABASE()
          AND TABLE_NAME = ?
          AND TABLE_TYPE = 'BASE TABLE'
        LIMIT 1
    ");
    $stmt->execute([$tableName]);

    return (bool) $stmt->fetch();
}

function adminRelationType(PDO $pdo, string $tableName): ?string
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

function adminBackupTableName(PDO $pdo, string $tableName): string
{
    $baseName = substr($tableName . '_legacy_' . date('YmdHis'), 0, 58);
    $backupName = $baseName;
    $suffix = 1;

    while (adminRelationType($pdo, $backupName) !== null) {
        $backupName = substr($baseName, 0, 58) . '_' . $suffix;
        $suffix++;
    }

    return $backupName;
}

function adminEnsureCompatibilityTableNameAvailable(PDO $pdo, string $tableName): void
{
    $relationType = adminRelationType($pdo, $tableName);

    if ($relationType === 'VIEW') {
        $pdo->exec('DROP VIEW IF EXISTS ' . adminQuoteIdentifier($tableName));
        return;
    }

    if ($relationType !== 'BASE TABLE') {
        return;
    }
}

function adminColumnExists(PDO $pdo, string $tableName, string $columnName): bool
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

function adminIndexExists(PDO $pdo, string $tableName, string $indexName): bool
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

function adminPrimaryKeyExists(PDO $pdo, string $tableName): bool
{
    return adminIndexExists($pdo, $tableName, 'PRIMARY');
}

function adminEnsureAutoIncrementPrimaryKey(PDO $pdo, string $tableName, string $columnName = 'id'): void
{
    if (!adminTableExists($pdo, $tableName) || !adminColumnExists($pdo, $tableName, $columnName)) {
        return;
    }

    $quotedTable = adminQuoteIdentifier($tableName);
    $quotedColumn = adminQuoteIdentifier($columnName);
    $stmt = $pdo->prepare("
        SELECT COLUMN_TYPE
        FROM information_schema.COLUMNS
        WHERE TABLE_SCHEMA = DATABASE()
          AND TABLE_NAME = ?
          AND COLUMN_NAME = ?
        LIMIT 1
    ");
    $stmt->execute([$tableName, $columnName]);
    $columnType = strtolower((string) $stmt->fetchColumn());
    $integerType = str_contains($columnType, 'unsigned') ? 'INT UNSIGNED' : 'INT';

    if (!adminPrimaryKeyExists($pdo, $tableName)) {
        $pdo->exec("ALTER TABLE {$quotedTable} ADD PRIMARY KEY ({$quotedColumn})");
    }

    $pdo->exec("ALTER TABLE {$quotedTable} MODIFY {$quotedColumn} {$integerType} NOT NULL AUTO_INCREMENT");
}

function adminForeignKeyExists(PDO $pdo, string $tableName, string $constraintName): bool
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

function ensureLegacyImportedPrimaryKeys(PDO $pdo): void
{
    foreach ([
        'role',
        'department',
        'person',
        'clients',
        'projects',
        'project_module_catalog',
        'project_modules',
        'assignments',
        'sprint_tasks',
        'sprint_task_levels',
        'sprint_project_configs',
        'sprint_project_config_levels',
        'sprint_project_level_members',
    ] as $tableName) {
        adminEnsureAutoIncrementPrimaryKey($pdo, $tableName);
    }
}

function ensureTableLifecycleColumns(PDO $pdo, string $tableName, bool $includeStatus = true): void
{
    if (!adminTableExists($pdo, $tableName)) {
        return;
    }

    $quotedTable = adminQuoteIdentifier($tableName);

    if (!adminColumnExists($pdo, $tableName, 'created_at')) {
        $pdo->exec("ALTER TABLE {$quotedTable} ADD COLUMN created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP");
    }

    if ($includeStatus && !adminColumnExists($pdo, $tableName, 'status')) {
        $pdo->exec("ALTER TABLE {$quotedTable} ADD COLUMN status VARCHAR(30) NOT NULL DEFAULT 'active'");
    }
}

function ensureLifecycleColumns(PDO $pdo): void
{
    $tables = [
        'role' => true,
        'department' => true,
        'person' => true,
        'admin_profile' => true,
        'employee_profile' => true,
        'person_role' => true,
        'person_department' => true,
        'clients' => true,
        'projects' => false,
        'project_details' => true,
        'project_amount' => true,
        'project_module_catalog' => true,
        'project_modules' => true,
        'assignments' => true,
        'sprint_tasks' => true,
        'sprint_task_levels' => true,
        'sprint_project_configs' => true,
        'sprint_project_config_levels' => true,
        'sprint_project_level_members' => true,
    ];

    foreach ($tables as $tableName => $includeStatus) {
        ensureTableLifecycleColumns($pdo, $tableName, $includeStatus);
    }
}

function saveProjectClient(PDO $pdo, string $clientName, string $mobileNo, string $email, string $address, ?string $createdAt = null): int
{
    $clientName = normalizeName($clientName);
    $mobileNo = trim($mobileNo);
    $email = strtolower(trim($email));
    $address = trim($address);

    $clientId = 0;

    if ($email !== '') {
        $stmt = $pdo->prepare("SELECT id FROM clients WHERE email = ? ORDER BY id ASC LIMIT 1");
        $stmt->execute([$email]);
        $clientId = (int) $stmt->fetchColumn();
    }

    if ($clientId <= 0 && $mobileNo !== '' && $clientName !== '') {
        $stmt = $pdo->prepare("SELECT id FROM clients WHERE mobile_no = ? AND client_name = ? ORDER BY id ASC LIMIT 1");
        $stmt->execute([$mobileNo, $clientName]);
        $clientId = (int) $stmt->fetchColumn();
    }

    if ($clientId > 0) {
        $stmt = $pdo->prepare("
            UPDATE clients
            SET client_name = ?,
                mobile_no = ?,
                email = ?,
                address = ?,
                status = 'active'
            WHERE id = ?
        ");
        $stmt->execute([
            $clientName !== '' ? $clientName : 'Unknown Client',
            $mobileNo !== '' ? $mobileNo : null,
            $email !== '' ? $email : null,
            $address,
            $clientId,
        ]);

        return $clientId;
    }

    if ($createdAt !== null && strtotime($createdAt) !== false) {
        $stmt = $pdo->prepare("
            INSERT INTO clients (client_name, mobile_no, email, address, created_at)
            VALUES (?, ?, ?, ?, ?)
        ");
        $stmt->execute([
            $clientName !== '' ? $clientName : 'Unknown Client',
            $mobileNo !== '' ? $mobileNo : null,
            $email !== '' ? $email : null,
            $address,
            $createdAt,
        ]);
    } else {
        $stmt = $pdo->prepare("
            INSERT INTO clients (client_name, mobile_no, email, address)
            VALUES (?, ?, ?, ?)
        ");
        $stmt->execute([
            $clientName !== '' ? $clientName : 'Unknown Client',
            $mobileNo !== '' ? $mobileNo : null,
            $email !== '' ? $email : null,
            $address,
        ]);
    }

    return (int) $pdo->lastInsertId();
}

function saveProjectDetails(PDO $pdo, int $projectId, ?int $clientId, string $startDate, string $deadline, string $description): void
{
    $stmt = $pdo->prepare("
        INSERT INTO project_details (project_id, client_id, start_date, deadline, description)
        VALUES (?, ?, ?, ?, ?)
        ON DUPLICATE KEY UPDATE
            client_id = VALUES(client_id),
            start_date = VALUES(start_date),
            deadline = VALUES(deadline),
            description = VALUES(description),
            status = 'active'
    ");
    $stmt->execute([
        $projectId,
        $clientId,
        $startDate !== '' ? str_replace('T', ' ', $startDate) : null,
        $deadline !== '' ? $deadline : null,
        $description,
    ]);
}

function saveProjectAmount(PDO $pdo, int $projectId, $quotation): void
{
    $stmt = $pdo->prepare("
        INSERT INTO project_amount (project_id, quotation)
        VALUES (?, ?)
        ON DUPLICATE KEY UPDATE
            quotation = VALUES(quotation),
            status = 'active'
    ");
    $stmt->execute([$projectId, $quotation]);
}

function ensureProjectStorageNormalization(PDO $pdo): void
{
    adminEnsureAutoIncrementPrimaryKey($pdo, 'projects');

    $pdo->exec("
        CREATE TABLE IF NOT EXISTS clients (
            id INT AUTO_INCREMENT PRIMARY KEY,
            client_name VARCHAR(120) NULL,
            mobile_no VARCHAR(20) NULL,
            email VARCHAR(120) NULL,
            address TEXT NULL,
            status VARCHAR(30) NOT NULL DEFAULT 'active',
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            KEY idx_clients_email (email),
            KEY idx_clients_status (status)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
    ");
    adminEnsureAutoIncrementPrimaryKey($pdo, 'clients');
    ensureTableLifecycleColumns($pdo, 'clients');

    $pdo->exec("
        CREATE TABLE IF NOT EXISTS project_details (
            project_id INT NOT NULL PRIMARY KEY,
            client_id INT NULL,
            start_date DATETIME NULL,
            deadline DATE NULL,
            description TEXT NULL,
            status VARCHAR(30) NOT NULL DEFAULT 'active',
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            KEY idx_project_details_client (client_id),
            CONSTRAINT fk_project_details_project
                FOREIGN KEY (project_id) REFERENCES projects(id)
                ON DELETE CASCADE,
            CONSTRAINT fk_project_details_client
                FOREIGN KEY (client_id) REFERENCES clients(id)
                ON DELETE SET NULL
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
    ");

    $pdo->exec("
        CREATE TABLE IF NOT EXISTS project_amount (
            project_id INT NOT NULL PRIMARY KEY,
            quotation DECIMAL(12,2) NOT NULL DEFAULT 0,
            status VARCHAR(30) NOT NULL DEFAULT 'active',
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            CONSTRAINT fk_project_amount_project
                FOREIGN KEY (project_id) REFERENCES projects(id)
                ON DELETE CASCADE
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
    ");

    ensureTableLifecycleColumns($pdo, 'project_details');
    ensureTableLifecycleColumns($pdo, 'project_amount');

    $legacyClientColumns = ['client_name', 'mobile_no', 'email', 'address'];
    $legacyProjectColumns = array_merge(
        ['quotation', 'start_date', 'deadline', 'client_id', 'description'],
        $legacyClientColumns
    );
    $hasLegacyProjectData = false;

    foreach ($legacyProjectColumns as $columnName) {
        if (adminColumnExists($pdo, 'projects', $columnName)) {
            $hasLegacyProjectData = true;
            break;
        }
    }

    if ($hasLegacyProjectData) {
        $legacySelects = ['id'];

        foreach ($legacyProjectColumns as $columnName) {
            $legacySelects[] = adminColumnExists($pdo, 'projects', $columnName)
                ? adminQuoteIdentifier($columnName)
                : "NULL AS " . adminQuoteIdentifier($columnName);
        }

        $legacySelects[] = adminColumnExists($pdo, 'projects', 'created_at')
            ? 'created_at'
            : 'CURRENT_TIMESTAMP AS created_at';

        $legacyProjects = $pdo->query("
            SELECT " . implode(', ', $legacySelects) . "
            FROM projects
        ")->fetchAll();

        $detailStmt = $pdo->prepare("
            INSERT INTO project_details (project_id, client_id, start_date, deadline, description, created_at)
            VALUES (?, ?, ?, ?, ?, ?)
            ON DUPLICATE KEY UPDATE
                client_id = VALUES(client_id),
                start_date = VALUES(start_date),
                deadline = VALUES(deadline),
                description = VALUES(description),
                status = 'active'
        ");
        $amountStmt = $pdo->prepare("
            INSERT INTO project_amount (project_id, quotation, created_at)
            VALUES (?, ?, ?)
            ON DUPLICATE KEY UPDATE
                quotation = VALUES(quotation),
                status = 'active'
        ");

        foreach ($legacyProjects as $legacyProject) {
            $clientId = (int) ($legacyProject['client_id'] ?? 0);
            $createdAt = (string) ($legacyProject['created_at'] ?? date('Y-m-d H:i:s'));

            if ($clientId <= 0) {
                $hasClientPayload = trim((string) ($legacyProject['client_name'] ?? '')) !== ''
                    || trim((string) ($legacyProject['mobile_no'] ?? '')) !== ''
                    || trim((string) ($legacyProject['email'] ?? '')) !== ''
                    || trim((string) ($legacyProject['address'] ?? '')) !== '';

                if ($hasClientPayload) {
                    $clientId = saveProjectClient(
                        $pdo,
                        (string) ($legacyProject['client_name'] ?? ''),
                        (string) ($legacyProject['mobile_no'] ?? ''),
                        (string) ($legacyProject['email'] ?? ''),
                        (string) ($legacyProject['address'] ?? ''),
                        $createdAt
                    );
                }
            }

            $detailStmt->execute([
                (int) $legacyProject['id'],
                $clientId > 0 ? $clientId : null,
                $legacyProject['start_date'] ?? null,
                $legacyProject['deadline'] ?? null,
                $legacyProject['description'] ?? null,
                $createdAt,
            ]);

            $amountStmt->execute([
                (int) $legacyProject['id'],
                is_numeric($legacyProject['quotation'] ?? null) ? $legacyProject['quotation'] : 0,
                $createdAt,
            ]);
        }

        if (adminForeignKeyExists($pdo, 'projects', 'fk_projects_client')) {
            $pdo->exec("ALTER TABLE projects DROP FOREIGN KEY fk_projects_client");
        }

        foreach ($legacyProjectColumns as $columnName) {
            if (adminColumnExists($pdo, 'projects', $columnName)) {
                $pdo->exec("ALTER TABLE projects DROP COLUMN " . adminQuoteIdentifier($columnName));
            }
        }
    }
}

function ensureProjectStatusOptions(PDO $pdo): void
{
    $column = $pdo->query("SHOW COLUMNS FROM projects LIKE 'status'")->fetch();
    $type = strtolower((string) ($column['Type'] ?? ''));

    if (!$column) {
        $pdo->exec("
            ALTER TABLE projects
            ADD COLUMN status ENUM('unassigned', 'assigned', 'ongoing', 'in_process', 'on_hold', 'completed') NOT NULL DEFAULT 'unassigned'
        ");
    } elseif (!str_contains($type, "'ongoing'") || !str_contains($type, "'in_process'") || !str_contains($type, "'on_hold'")) {
        $pdo->exec("
            ALTER TABLE projects
            MODIFY COLUMN status ENUM('unassigned', 'assigned', 'ongoing', 'in_process', 'on_hold', 'completed') NOT NULL DEFAULT 'unassigned'
        ");
    }

    $pdo->exec("UPDATE projects SET status = 'ongoing' WHERE status = 'assigned'");
}

function defaultProjectModules(): array
{
    return [
        'Landing Page Design',
        'Full Website (5 pages)',
        'Website',
        'SEO Setup',
        'Social Media Campaign',
        'Mobile App Module',
        'ERP Module',
        'Bug Fix Minor',
        'Bug Fix Major',
    ];
}

function ensureProjectModuleTables(PDO $pdo): void
{
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS project_module_catalog (
            id INT AUTO_INCREMENT PRIMARY KEY,
            module_name VARCHAR(150) NOT NULL,
            is_default TINYINT(1) NOT NULL DEFAULT 0,
            status VARCHAR(30) NOT NULL DEFAULT 'active',
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            UNIQUE KEY uq_project_module_catalog_name (module_name)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
    ");
    adminEnsureAutoIncrementPrimaryKey($pdo, 'project_module_catalog');

    $pdo->exec("
        CREATE TABLE IF NOT EXISTS project_modules (
            id INT AUTO_INCREMENT PRIMARY KEY,
            project_id INT NOT NULL,
            module_id INT NULL,
            module_name VARCHAR(150) NOT NULL,
            module_amount DECIMAL(12,2) NOT NULL DEFAULT 0,
            sort_order INT NOT NULL DEFAULT 0,
            status VARCHAR(30) NOT NULL DEFAULT 'active',
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            INDEX idx_project_modules_project (project_id),
            INDEX idx_project_modules_module (module_id),
            CONSTRAINT fk_project_modules_project
                FOREIGN KEY (project_id) REFERENCES projects(id)
                ON DELETE CASCADE,
            CONSTRAINT fk_project_modules_catalog
                FOREIGN KEY (module_id) REFERENCES project_module_catalog(id)
                ON DELETE SET NULL
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
    ");
    adminEnsureAutoIncrementPrimaryKey($pdo, 'project_modules');

    if (!adminIndexExists($pdo, 'project_modules', 'idx_project_modules_project')) {
        $pdo->exec("ALTER TABLE project_modules ADD INDEX idx_project_modules_project (project_id)");
    }

    if (!adminIndexExists($pdo, 'project_modules', 'idx_project_modules_module')) {
        $pdo->exec("ALTER TABLE project_modules ADD INDEX idx_project_modules_module (module_id)");
    }

    if (!adminForeignKeyExists($pdo, 'project_modules', 'fk_project_modules_project')) {
        $pdo->exec("
            ALTER TABLE project_modules
            ADD CONSTRAINT fk_project_modules_project
                FOREIGN KEY (project_id) REFERENCES projects(id)
                ON DELETE CASCADE
        ");
    }

    if (!adminForeignKeyExists($pdo, 'project_modules', 'fk_project_modules_catalog')) {
        $pdo->exec("
            ALTER TABLE project_modules
            ADD CONSTRAINT fk_project_modules_catalog
                FOREIGN KEY (module_id) REFERENCES project_module_catalog(id)
                ON DELETE SET NULL
        ");
    }

    $selectStmt = $pdo->prepare("SELECT id FROM project_module_catalog WHERE module_name = ? LIMIT 1");
    $insertStmt = $pdo->prepare("INSERT INTO project_module_catalog (module_name, is_default) VALUES (?, 1)");
    $updateStmt = $pdo->prepare("UPDATE project_module_catalog SET is_default = 1 WHERE id = ?");

    foreach (defaultProjectModules() as $moduleName) {
        $selectStmt->execute([$moduleName]);
        $moduleId = (int) $selectStmt->fetchColumn();

        if ($moduleId > 0) {
            $updateStmt->execute([$moduleId]);
            continue;
        }

        $insertStmt->execute([$moduleName]);
    }
}

function fetchProjectModuleCatalog(PDO $pdo): array
{
    return $pdo->query("
        SELECT
            id,
            module_name,
            is_default,
            CASE module_name
                WHEN 'Landing Page Design' THEN 1
                WHEN 'Full Website (5 pages)' THEN 2
                WHEN 'Website' THEN 3
                WHEN 'SEO Setup' THEN 4
                WHEN 'Social Media Campaign' THEN 5
                WHEN 'Mobile App Module' THEN 6
                WHEN 'ERP Module' THEN 7
                WHEN 'Bug Fix Minor' THEN 8
                WHEN 'Bug Fix Major' THEN 9
                ELSE 999
            END AS module_sort_order
        FROM project_module_catalog
        ORDER BY module_sort_order ASC, is_default DESC, module_name ASC
    ")->fetchAll();
}

function fetchProjectModulesByProject(PDO $pdo, array $projectIds): array
{
    $projectIds = array_values(array_unique(array_filter(array_map('intval', $projectIds))));

    if (empty($projectIds)) {
        return [];
    }

    $placeholders = implode(',', array_fill(0, count($projectIds), '?'));
    $stmt = $pdo->prepare("
        SELECT
            pm.id,
            pm.project_id,
            pm.module_id,
            pm.module_name,
            COALESCE(pmc.module_name, pm.module_name) AS catalog_module_name,
            pm.module_amount,
            pm.sort_order
        FROM project_modules pm
        LEFT JOIN project_module_catalog pmc ON pmc.id = pm.module_id
        WHERE pm.project_id IN ($placeholders)
        ORDER BY pm.sort_order ASC, pm.id ASC
    ");
    $stmt->execute($projectIds);

    $modulesByProject = [];

    foreach ($stmt->fetchAll() as $row) {
        $projectId = (int) $row['project_id'];
        $modulesByProject[$projectId][] = [
            'id' => (int) $row['id'],
            'module_id' => $row['module_id'] === null ? null : (int) $row['module_id'],
            'module_catalog_name' => (string) $row['catalog_module_name'],
            'module_name' => (string) $row['module_name'],
            'module_amount' => (string) $row['module_amount'],
            'module_amount_display' => formatCurrency($row['module_amount']),
        ];
    }

    return $modulesByProject;
}

function parseProjectModulesPayload(string $payload): array
{
    $payload = trim($payload);

    if ($payload === '') {
        return [];
    }

    $decoded = json_decode($payload, true);

    if (!is_array($decoded)) {
        throw new RuntimeException('Choose valid project modules.');
    }

    $modules = [];
    $seenNames = [];

    foreach ($decoded as $index => $module) {
        if (!is_array($module)) {
            continue;
        }

        $moduleId = (int) ($module['moduleId'] ?? 0);
        $moduleName = normalizeTextValue((string) ($module['moduleName'] ?? ''));
        $detailName = normalizeTextValue((string) ($module['name'] ?? $moduleName));
        $amount = trim((string) ($module['amount'] ?? ''));

        if ($moduleName === '') {
            $moduleName = $detailName;
        }

        if (!isValidProjectModuleName($moduleName) || !isValidProjectModuleName($detailName)) {
            throw new RuntimeException('Module name must be 2-150 characters and include letters or numbers.');
        }

        if ($amount === '' || !is_numeric($amount) || (float) $amount < 0) {
            throw new RuntimeException("Enter a valid amount for {$detailName}.");
        }

        $key = mb_strtolower($moduleName);
        if (isset($seenNames[$key])) {
            throw new RuntimeException("{$moduleName} is selected more than once.");
        }
        $seenNames[$key] = true;

        $modules[] = [
            'module_id' => $moduleId > 0 ? $moduleId : null,
            'module_name' => $moduleName,
            'detail_name' => $detailName,
            'amount' => round((float) $amount, 2),
            'sort_order' => count($modules) + 1,
        ];
    }

    return $modules;
}

function ensureProjectModuleCatalogEntry(PDO $pdo, ?int $moduleId, string $moduleName): ?int
{
    if ($moduleId !== null && $moduleId > 0) {
        $stmt = $pdo->prepare("SELECT id FROM project_module_catalog WHERE id = ? LIMIT 1");
        $stmt->execute([$moduleId]);
        $foundId = (int) $stmt->fetchColumn();

        if ($foundId > 0) {
            return $foundId;
        }
    }

    $selectStmt = $pdo->prepare("SELECT id FROM project_module_catalog WHERE module_name = ? LIMIT 1");
    $selectStmt->execute([$moduleName]);
    $existingId = (int) $selectStmt->fetchColumn();

    if ($existingId > 0) {
        return $existingId;
    }

    $insertStmt = $pdo->prepare("INSERT INTO project_module_catalog (module_name, is_default) VALUES (?, 0)");
    $insertStmt->execute([$moduleName]);

    return (int) $pdo->lastInsertId();
}

function saveProjectModules(PDO $pdo, int $projectId, array $modules): void
{
    $deleteStmt = $pdo->prepare("DELETE FROM project_modules WHERE project_id = ?");
    $deleteStmt->execute([$projectId]);

    if (empty($modules)) {
        return;
    }

    $insertStmt = $pdo->prepare("
        INSERT INTO project_modules (project_id, module_id, module_name, module_amount, sort_order)
        VALUES (?, ?, ?, ?, ?)
    ");

    foreach ($modules as $module) {
        $catalogId = ensureProjectModuleCatalogEntry($pdo, $module['module_id'], $module['module_name']);
        $insertStmt->execute([
            $projectId,
            $catalogId,
            $module['detail_name'],
            $module['amount'],
            $module['sort_order'],
        ]);
    }
}

function ensureRbacProfileTables(PDO $pdo): void
{
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS admin_profile (
            person_id INT UNSIGNED NOT NULL PRIMARY KEY,
            username VARCHAR(50) NOT NULL,
            status VARCHAR(30) NOT NULL DEFAULT 'active',
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            updated_at DATETIME NULL,
            UNIQUE KEY uq_admin_profile_username (username),
            CONSTRAINT fk_admin_profile_person
                FOREIGN KEY (person_id) REFERENCES person(id)
                ON DELETE CASCADE
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
    ");

    $pdo->exec("
        CREATE TABLE IF NOT EXISTS employee_profile (
            person_id INT UNSIGNED NOT NULL PRIMARY KEY,
            user_id VARCHAR(50) NOT NULL,
            personal_email VARCHAR(120) NULL,
            blood_group VARCHAR(5) NULL,
            marital_status VARCHAR(30) NULL,
            date_of_birth DATE NULL,
            joining_date DATE NULL,
            plain_password VARCHAR(50) NULL,
            coins INT NOT NULL DEFAULT 0,
            employee_status VARCHAR(50) NOT NULL DEFAULT 'Employee',
            status VARCHAR(30) NOT NULL DEFAULT 'active',
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            UNIQUE KEY uq_employee_profile_user_id (user_id),
            CONSTRAINT fk_employee_profile_person
                FOREIGN KEY (person_id) REFERENCES person(id)
                ON DELETE CASCADE
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
    ");

    adminEnsureCompatibilityTableNameAvailable($pdo, 'admin_people');
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS admin_people (
            id INT UNSIGNED NOT NULL PRIMARY KEY,
            full_name VARCHAR(150) NULL,
            username VARCHAR(50) NOT NULL,
            email VARCHAR(150) NULL,
            phone VARCHAR(30) NULL,
            address TEXT NULL,
            profile_photo VARCHAR(255) NULL,
            password_hash VARCHAR(255) NULL,
            created_at DATETIME NULL,
            updated_at DATETIME NULL,
            UNIQUE KEY uq_admin_people_username (username),
            KEY idx_admin_people_email (email)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
    ");

    $pdo->exec("TRUNCATE TABLE admin_people");
    $pdo->exec("
        INSERT INTO admin_people (
            id, full_name, username, email, phone, address, profile_photo,
            password_hash, created_at, updated_at
        )
        SELECT
            p.id,
            p.name AS full_name,
            ap.username,
            p.email,
            p.phone,
            p.address,
            p.profile_photo,
            p.password_hash,
            p.created_at,
            ap.updated_at
        FROM person p
        INNER JOIN admin_profile ap ON ap.person_id = p.id
    ");

    adminEnsureCompatibilityTableNameAvailable($pdo, 'employee_people');
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS employee_people (
            id INT UNSIGNED NOT NULL PRIMARY KEY,
            name VARCHAR(150) NULL,
            phone VARCHAR(30) NULL,
            email VARCHAR(150) NULL,
            personal_email VARCHAR(120) NULL,
            blood_group VARCHAR(5) NULL,
            marital_status VARCHAR(30) NULL,
            profile_photo VARCHAR(255) NULL,
            address TEXT NULL,
            date_of_birth DATE NULL,
            joining_date DATE NULL,
            user_id VARCHAR(50) NOT NULL,
            password_hash VARCHAR(255) NULL,
            plain_password VARCHAR(50) NULL,
            coins INT NOT NULL DEFAULT 0,
            employee_status VARCHAR(50) NOT NULL DEFAULT 'Employee',
            created_at DATETIME NULL,
            UNIQUE KEY uq_employee_people_user_id (user_id),
            KEY idx_employee_people_email (email)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
    ");

    $pdo->exec("TRUNCATE TABLE employee_people");
    $pdo->exec("
        INSERT INTO employee_people (
            id, name, phone, email, personal_email, blood_group, marital_status,
            profile_photo, address, date_of_birth, joining_date, user_id,
            password_hash, plain_password, coins, employee_status, created_at
        )
        SELECT
            p.id,
            p.name,
            p.phone,
            p.email,
            ep.personal_email,
            ep.blood_group,
            ep.marital_status,
            p.profile_photo,
            p.address,
            ep.date_of_birth,
            ep.joining_date,
            ep.user_id,
            p.password_hash,
            ep.plain_password,
            ep.coins,
            ep.employee_status,
            p.created_at
        FROM person p
        INNER JOIN employee_profile ep ON ep.person_id = p.id
    ");
}

function adminSprintIndexExists(PDO $pdo, string $tableName, string $indexName): bool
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

function adminSprintForeignKeyExists(PDO $pdo, string $tableName, string $constraintName): bool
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

function ensureSprintProjectTables(PDO $pdo): void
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
    adminEnsureAutoIncrementPrimaryKey($pdo, 'sprint_tasks');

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
    adminEnsureAutoIncrementPrimaryKey($pdo, 'sprint_task_levels');

    if (!adminSprintIndexExists($pdo, 'sprint_task_levels', 'idx_sprint_task_levels_task')) {
        $pdo->exec("ALTER TABLE sprint_task_levels ADD INDEX idx_sprint_task_levels_task (task_id)");
    }

    if (!adminSprintForeignKeyExists($pdo, 'sprint_task_levels', 'fk_sprint_task_levels_task')) {
        $pdo->exec("
            ALTER TABLE sprint_task_levels
            ADD CONSTRAINT fk_sprint_task_levels_task
                FOREIGN KEY (task_id) REFERENCES sprint_tasks(id)
                ON DELETE CASCADE
        ");
    }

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
    adminEnsureAutoIncrementPrimaryKey($pdo, 'sprint_project_configs');

    if (!adminColumnExists($pdo, 'sprint_project_configs', 'project_module_id')) {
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

    if (!adminSprintIndexExists($pdo, 'sprint_project_configs', 'idx_sprint_project_configs_project')) {
        $pdo->exec("ALTER TABLE sprint_project_configs ADD INDEX idx_sprint_project_configs_project (project_id)");
    }

    if (!adminSprintIndexExists($pdo, 'sprint_project_configs', 'idx_sprint_project_configs_task')) {
        $pdo->exec("ALTER TABLE sprint_project_configs ADD INDEX idx_sprint_project_configs_task (task_id)");
    }

    if (adminSprintIndexExists($pdo, 'sprint_project_configs', 'uq_sprint_project_configs_project')) {
        $pdo->exec("ALTER TABLE sprint_project_configs DROP INDEX uq_sprint_project_configs_project");
    }

    if (!adminSprintIndexExists($pdo, 'sprint_project_configs', 'idx_sprint_project_configs_module')) {
        $pdo->exec("ALTER TABLE sprint_project_configs ADD INDEX idx_sprint_project_configs_module (project_module_id)");
    }

    if (!adminSprintIndexExists($pdo, 'sprint_project_configs', 'uq_sprint_project_configs_project_module')) {
        $pdo->exec("ALTER TABLE sprint_project_configs ADD UNIQUE KEY uq_sprint_project_configs_project_module (project_id, project_module_id)");
    }

    if (!adminSprintForeignKeyExists($pdo, 'sprint_project_configs', 'fk_sprint_project_configs_project')) {
        $pdo->exec("
            ALTER TABLE sprint_project_configs
            ADD CONSTRAINT fk_sprint_project_configs_project
                FOREIGN KEY (project_id) REFERENCES projects(id)
                ON DELETE CASCADE
        ");
    }

    if (!adminSprintForeignKeyExists($pdo, 'sprint_project_configs', 'fk_sprint_project_configs_module')) {
        $pdo->exec("
            ALTER TABLE sprint_project_configs
            ADD CONSTRAINT fk_sprint_project_configs_module
                FOREIGN KEY (project_module_id) REFERENCES project_modules(id)
                ON DELETE CASCADE
        ");
    }

    if (!adminSprintForeignKeyExists($pdo, 'sprint_project_configs', 'fk_sprint_project_configs_task')) {
        $pdo->exec("
            ALTER TABLE sprint_project_configs
            ADD CONSTRAINT fk_sprint_project_configs_task
                FOREIGN KEY (task_id) REFERENCES sprint_tasks(id)
                ON DELETE RESTRICT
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
    adminEnsureAutoIncrementPrimaryKey($pdo, 'sprint_project_config_levels');

    if (!adminSprintIndexExists($pdo, 'sprint_project_config_levels', 'idx_sprint_project_config_levels_config')) {
        $pdo->exec("ALTER TABLE sprint_project_config_levels ADD INDEX idx_sprint_project_config_levels_config (config_id)");
    }

    if (!adminSprintIndexExists($pdo, 'sprint_project_config_levels', 'idx_sprint_project_config_levels_task_level')) {
        $pdo->exec("ALTER TABLE sprint_project_config_levels ADD INDEX idx_sprint_project_config_levels_task_level (task_level_id)");
    }

    if (!adminSprintForeignKeyExists($pdo, 'sprint_project_config_levels', 'fk_sprint_project_config_levels_config')) {
        $pdo->exec("
            ALTER TABLE sprint_project_config_levels
            ADD CONSTRAINT fk_sprint_project_config_levels_config
                FOREIGN KEY (config_id) REFERENCES sprint_project_configs(id)
                ON DELETE CASCADE
        ");
    }

    if (!adminSprintForeignKeyExists($pdo, 'sprint_project_config_levels', 'fk_sprint_project_config_levels_task_level')) {
        $pdo->exec("
            ALTER TABLE sprint_project_config_levels
            ADD CONSTRAINT fk_sprint_project_config_levels_task_level
                FOREIGN KEY (task_level_id) REFERENCES sprint_task_levels(id)
                ON DELETE SET NULL
        ");
    }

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
    adminEnsureAutoIncrementPrimaryKey($pdo, 'sprint_project_level_members');

    if (!adminSprintIndexExists($pdo, 'sprint_project_level_members', 'idx_sprint_project_level_members_employee')) {
        $pdo->exec("ALTER TABLE sprint_project_level_members ADD INDEX idx_sprint_project_level_members_employee (employee_id)");
    }

    if (!adminSprintForeignKeyExists($pdo, 'sprint_project_level_members', 'fk_sprint_project_level_members_level')) {
        $pdo->exec("
            ALTER TABLE sprint_project_level_members
            ADD CONSTRAINT fk_sprint_project_level_members_level
                FOREIGN KEY (config_level_id) REFERENCES sprint_project_config_levels(id)
                ON DELETE CASCADE
        ");
    }

    if (!adminSprintForeignKeyExists($pdo, 'sprint_project_level_members', 'fk_sprint_project_level_members_employee_person')) {
        $pdo->exec("
            ALTER TABLE sprint_project_level_members
            ADD CONSTRAINT fk_sprint_project_level_members_employee_person
                FOREIGN KEY (employee_id) REFERENCES person(id)
                ON DELETE CASCADE
        ");
    }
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

function bloodGroupOptions(): array
{
    return ['A+', 'A-', 'B+', 'B-', 'AB+', 'AB-', 'O+', 'O-'];
}

function maritalStatusOptions(): array
{
    return ['Unmarried', 'Married', 'Divorced', 'Widowed'];
}

function employeeStatusOptions(): array
{
    return [
        'Internship' => 'Internship',
        'Employee' => 'Employee',
        'Freelancer' => 'Freelancer',
        'Inactive' => 'Inactive',
    ];
}

function employeeStatusLabel(string $status): string
{
    $status = trim($status);

    if ($status === '') {
        return 'Employee';
    }

    return employeeStatusOptions()[$status] ?? $status;
}

function employeeStatusBadgeClass(string $status): string
{
    return strtolower(trim($status)) === 'inactive' ? 'is-inactive' : 'is-active';
}

function formatCoinValue(float $value): string
{
    $value = round($value, 2);

    if (abs($value - round($value)) < 0.005) {
        return number_format($value, 0);
    }

    return number_format($value, 2);
}

function isValidEmployeeUserId(string $value): bool
{
    return preg_match('/^[A-Za-z0-9][A-Za-z0-9._-]{1,49}$/', $value) === 1;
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

function timeAgo(?string $datetime): string
{
    if (!$datetime) {
        return 'Recently';
    }

    $timestamp = strtotime($datetime);
    if (!$timestamp) {
        return 'Recently';
    }

    $seconds = time() - $timestamp;
    if ($seconds < 60) {
        return 'Just now';
    }

    $minutes = floor($seconds / 60);
    if ($minutes < 60) {
        return $minutes . ' minute' . ($minutes === 1 ? '' : 's') . ' ago';
    }

    $hours = floor($minutes / 60);
    if ($hours < 24) {
        return $hours . ' hour' . ($hours === 1 ? '' : 's') . ' ago';
    }

    $days = floor($hours / 24);
    return $days . ' day' . ($days === 1 ? '' : 's') . ' ago';
}

function dashboardRangeOptions(?DateTimeImmutable $selectedMonth = null): array
{
    $today = new DateTimeImmutable('today');
    $weekStart = $today->modify('monday this week');
    $weekEnd = $weekStart->modify('+7 days');
    $monthStart = ($selectedMonth ?? $today)->modify('first day of this month');
    $monthEnd = $monthStart->modify('first day of next month');

    return [
        'overview' => [
            'label' => 'Overview',
            'prefix' => 'Total',
            'icon' => 'layout-dashboard',
            'start' => null,
            'end' => null,
        ],
        'weekly' => [
            'label' => 'Weekly',
            'prefix' => 'Weekly',
            'summary' => $weekStart->format('M j') . ' - ' . $weekEnd->modify('-1 day')->format('M j, Y'),
            'icon' => 'calendar-days',
            'start' => $weekStart,
            'end' => $weekEnd,
        ],
        'monthly' => [
            'label' => 'Monthly',
            'prefix' => 'Monthly',
            'summary' => $monthStart->format('F Y'),
            'icon' => 'calendar-range',
            'start' => $monthStart,
            'end' => $monthEnd,
        ],
    ];
}

function dashboardDateParams(array $range): array
{
    if (!$range['start'] instanceof DateTimeInterface || !$range['end'] instanceof DateTimeInterface) {
        return [];
    }

    return [
        ':dashboard_start' => $range['start']->format('Y-m-d H:i:s'),
        ':dashboard_end' => $range['end']->format('Y-m-d H:i:s'),
    ];
}

function dashboardDateWhere(array $range, string $column): string
{
    return $range['start'] instanceof DateTimeInterface
        ? " WHERE {$column} >= :dashboard_start AND {$column} < :dashboard_end"
        : '';
}

function fetchDashboardScalar(PDO $pdo, string $sql, array $params = []): float
{
    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);

    return (float) $stmt->fetchColumn();
}

function generateUniqueUserId(PDO $pdo): string
{
    $stmt = $pdo->query("
        SELECT MAX(CAST(REPLACE(user_id, 'EMP-', '') AS UNSIGNED))
        FROM employee_profile
        WHERE user_id LIKE 'EMP-%'
    ");
    $nextNumber = ((int) $stmt->fetchColumn()) + 1;

    return 'EMP-' . str_pad((string) max($nextNumber, 1), 4, '0', STR_PAD_LEFT);
}

function generateTemporaryPassword(): string
{
    $alphabet = 'ABCDEFGHJKLMNPQRSTUVWXYZabcdefghijkmnopqrstuvwxyz23456789@#$';
    $password = '';

    for ($i = 0; $i < 10; $i++) {
        $password .= $alphabet[random_int(0, strlen($alphabet) - 1)];
    }

    return $password;
}

function setFlash(string $type, string $message): void
{
    $_SESSION['flash'] = [
        'type' => $type,
        'message' => $message,
    ];
}

function redirectToDashboard(string $view = 'dashboard', ?string $mode = null): void
{
    $query = ['view' => $view];

    if ($mode !== null) {
        $query['mode'] = $mode;
    }

    header('Location: admin_dashboard.php?' . http_build_query($query));
    exit();
}

ensureLegacyImportedPrimaryKeys($pdo);
ensureProjectStorageNormalization($pdo);
ensureProjectStatusOptions($pdo);
ensureProjectModuleTables($pdo);
ensureRbacProfileTables($pdo);
ensureSprintProjectTables($pdo);
ensureProjectAssignmentChatTable($pdo);
ensureLifecycleColumns($pdo);

$activeView = $_GET['view'] ?? 'dashboard';
$validViews = ['dashboard', 'employees', 'leaderboard', 'projects', 'assign', 'chat'];
if (!in_array($activeView, $validViews, true)) {
    $activeView = 'dashboard';
}

$assignMode = $_GET['mode'] ?? 'list';
if (!in_array($assignMode, ['list', 'form'], true)) {
    $assignMode = 'list';
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!hash_equals($_SESSION['csrf_token'] ?? '', $_POST['csrf_token'] ?? '')) {
        setFlash('error', 'Your session token expired. Please try again.');
        redirectToDashboard($activeView);
    }

    $action = $_POST['action'] ?? '';

    try {
        if ($action === 'update_admin_profile_photo') {
            $adminId = (int) ($_SESSION['user_id'] ?? 0);

            if ($adminId <= 0) {
                throw new RuntimeException('Please login again before updating profile picture.');
            }

            $currentAdminStmt = $pdo->prepare("SELECT profile_photo FROM admin_people WHERE id = ? LIMIT 1");
            $currentAdminStmt->execute([$adminId]);
            $currentAdmin = $currentAdminStmt->fetch();

            if (!$currentAdmin) {
                throw new RuntimeException('Admin profile not found.');
            }

            $profilePhoto = profilePhotoUpload(
                'profile_photo',
                'admin-' . $adminId,
                (string) ($currentAdmin['profile_photo'] ?? '')
            );

            if ($profilePhoto === (string) ($currentAdmin['profile_photo'] ?? '')) {
                throw new RuntimeException('Choose a profile picture first.');
            }

            $stmt = $pdo->prepare("
                UPDATE person p
                INNER JOIN admin_profile ap ON ap.person_id = p.id
                SET p.profile_photo = ?,
                    ap.updated_at = NOW()
                WHERE p.id = ?
            ");
            $stmt->execute([$profilePhoto, $adminId]);

            setFlash('success', 'Admin profile picture updated.');
            redirectToDashboard($activeView);
        }

        if ($action === 'send_project_chat') {
            $projectId = (int) ($_POST['project_id'] ?? 0);
            $message = trim((string) ($_POST['message'] ?? ''));
            $adminId = (int) ($_SESSION['user_id'] ?? 0);

            if ($projectId <= 0) {
                throw new RuntimeException('Choose a project before sending a message.');
            }

            if ($message === '' || mb_strlen($message) > 1000) {
                throw new RuntimeException('Message must be between 1 and 1000 characters.');
            }

            $projectStmt = $pdo->prepare("SELECT id FROM projects WHERE id = ? AND status <> 'unassigned' LIMIT 1");
            $projectStmt->execute([$projectId]);
            if (!$projectStmt->fetchColumn()) {
                throw new RuntimeException('Choose a valid assigned project.');
            }

            $chatStmt = $pdo->prepare("
                INSERT INTO project_assignment_chat (project_id, sender_id, sender_role, message)
                VALUES (?, ?, 'admin', ?)
            ");
            $chatStmt->execute([$projectId, $adminId, $message]);

            setFlash('success', 'Message sent.');
            header('Location: admin_dashboard.php?' . http_build_query(['view' => 'chat', 'project_id' => $projectId]));
            exit();
        }

        if ($action === 'send_personal_chat') {
            $employeeId = (int) ($_POST['employee_id'] ?? 0);
            $message = trim((string) ($_POST['message'] ?? ''));
            $adminId = (int) ($_SESSION['user_id'] ?? 0);

            if ($employeeId <= 0) {
                throw new RuntimeException('Choose an employee before sending a message.');
            }

            if ($message === '' || mb_strlen($message) > 1000) {
                throw new RuntimeException('Message must be between 1 and 1000 characters.');
            }

            $employeeStmt = $pdo->prepare("SELECT id FROM employee_people WHERE id = ? LIMIT 1");
            $employeeStmt->execute([$employeeId]);
            if (!$employeeStmt->fetchColumn()) {
                throw new RuntimeException('Choose a valid employee.');
            }

            $chatStmt = $pdo->prepare("
                INSERT INTO personal_chat_messages (admin_id, employee_id, sender_id, sender_role, message)
                VALUES (?, ?, ?, 'admin', ?)
            ");
            $chatStmt->execute([$adminId, $employeeId, $adminId, $message]);

            setFlash('success', 'Message sent.');
            header('Location: admin_dashboard.php?' . http_build_query(['view' => 'chat', 'chat_type' => 'personal', 'employee_id' => $employeeId]));
            exit();
        }

        if ($action === 'clear_project_chat') {
            $projectId = (int) ($_POST['project_id'] ?? 0);
            if ($projectId <= 0) {
                throw new RuntimeException('Choose a valid project chat.');
            }

            $deleteStmt = $pdo->prepare("DELETE FROM project_assignment_chat WHERE project_id = ?");
            $deleteStmt->execute([$projectId]);
            setFlash('success', 'Project chat cleared.');
            header('Location: admin_dashboard.php?' . http_build_query(['view' => 'chat', 'project_id' => $projectId]));
            exit();
        }

        if ($action === 'clear_personal_chat') {
            $employeeId = (int) ($_POST['employee_id'] ?? 0);
            $adminId = (int) ($_SESSION['user_id'] ?? 0);
            if ($employeeId <= 0) {
                throw new RuntimeException('Choose a valid employee chat.');
            }

            $deleteStmt = $pdo->prepare("DELETE FROM personal_chat_messages WHERE admin_id = ? AND employee_id = ?");
            $deleteStmt->execute([$adminId, $employeeId]);
            setFlash('success', 'Personal chat cleared.');
            header('Location: admin_dashboard.php?' . http_build_query(['view' => 'chat', 'chat_type' => 'personal', 'employee_id' => $employeeId]));
            exit();
        }

        if ($action === 'update_admin_profile') {
            $adminId = (int) ($_SESSION['user_id'] ?? 0);
            $fullName = normalizeName($_POST['full_name'] ?? '');
            $username = strtolower(trim($_POST['username'] ?? ''));
            $email = strtolower(trim($_POST['email'] ?? ''));
            $phoneInput = trim($_POST['phone'] ?? '');
            $address = trim($_POST['address'] ?? '');
            $newPassword = (string) ($_POST['new_password'] ?? '');
            $confirmPassword = (string) ($_POST['confirm_password'] ?? '');

            if ($adminId <= 0) {
                throw new RuntimeException('Please login again before updating profile.');
            }

            if ($fullName !== '' && !isValidName($fullName)) {
                throw new RuntimeException('Full name must contain only letters and be at least 2 characters.');
            }

            if (!preg_match('/^[a-z][a-z0-9._-]{2,49}$/', $username)) {
                throw new RuntimeException('Username must start with a letter and use 3-50 lowercase letters, numbers, dots, underscores, or hyphens.');
            }

            if ($email !== '' && !filter_var($email, FILTER_VALIDATE_EMAIL)) {
                throw new RuntimeException('Please enter a valid admin email address.');
            }

            $phone = null;
            if ($phoneInput !== '') {
                $phone = normalizeIndianMobile($phoneInput);
                if ($phone === null) {
                    throw new RuntimeException('Admin mobile number must be a valid 10-digit Indian number.');
                }
            }

            if ($newPassword !== '' || $confirmPassword !== '') {
                if (strlen($newPassword) < 8) {
                    throw new RuntimeException('New password must be at least 8 characters.');
                }

                if ($newPassword !== $confirmPassword) {
                    throw new RuntimeException('New password and confirm password do not match.');
                }
            }

            $duplicateStmt = $pdo->prepare("
                SELECT username, email
                FROM admin_people
                WHERE id <> ?
                  AND (username = ? OR (email IS NOT NULL AND email <> '' AND email = ?))
                LIMIT 1
            ");
            $duplicateStmt->execute([$adminId, $username, $email]);
            $duplicateAdmin = $duplicateStmt->fetch();

            if ($duplicateAdmin) {
                throw new RuntimeException('That username or email is already used by another admin.');
            }

            $currentAdminStmt = $pdo->prepare("SELECT profile_photo FROM admin_people WHERE id = ? LIMIT 1");
            $currentAdminStmt->execute([$adminId]);
            $currentAdmin = $currentAdminStmt->fetch();
            if (!$currentAdmin) {
                throw new RuntimeException('Admin profile not found.');
            }

            $profilePhoto = profilePhotoUpload(
                'profile_photo',
                'admin-' . $adminId,
                (string) ($currentAdmin['profile_photo'] ?? '')
            );

            $fields = [
                'full_name' => $fullName !== '' ? $fullName : $username,
                'username' => $username,
                'email' => $email !== '' ? $email : null,
                'phone' => $phone,
                'address' => $address !== '' ? $address : null,
                'profile_photo' => $profilePhoto ?: null,
            ];

            $sql = "
                UPDATE person p
                INNER JOIN admin_profile ap ON ap.person_id = p.id
                SET p.name = ?,
                    ap.username = ?,
                    p.email = ?,
                    p.phone = ?,
                    p.address = ?,
                    p.profile_photo = ?,
                    ap.updated_at = NOW()
            ";
            $params = array_values($fields);

            if ($newPassword !== '') {
                $sql .= ", p.password_hash = ?";
                $params[] = password_hash($newPassword, PASSWORD_DEFAULT);
            }

            $sql .= " WHERE p.id = ?";
            $params[] = $adminId;

            $stmt = $pdo->prepare($sql);
            $stmt->execute($params);

            $_SESSION['username'] = $username;

            setFlash('success', 'Admin profile updated successfully.');
            redirectToDashboard($activeView);
        }

        if ($action === 'add_employee') {
            $name = normalizeName($_POST['name'] ?? '');
            $userId = trim((string) ($_POST['user_id'] ?? ''));
            $employeeStatus = trim((string) ($_POST['employee_status'] ?? 'Employee'));
            $phone = normalizeIndianMobile($_POST['phone'] ?? '');
            $companyEmail = strtolower(trim($_POST['company_email'] ?? ($_POST['email'] ?? '')));
            $personalEmail = strtolower(trim($_POST['personal_email'] ?? ''));
            $bloodGroup = strtoupper(trim($_POST['blood_group'] ?? ''));
            $maritalStatus = trim($_POST['marital_status'] ?? '');
            $address = trim($_POST['address'] ?? '');
            $dateOfBirth = trim($_POST['date_of_birth'] ?? '');
            $joiningDate = trim($_POST['joining_date'] ?? '');

            if (!isValidName($name)) {
                throw new RuntimeException('Employee name must contain only letters and be at least 2 characters.');
            }

            if (!isValidEmployeeUserId($userId)) {
                throw new RuntimeException('Employee ID must be 2-50 characters and use letters, numbers, dots, underscores, or hyphens.');
            }

            if ($employeeStatus === '') {
                $employeeStatus = 'Employee';
            }

            if (mb_strlen($employeeStatus) > 50) {
                throw new RuntimeException('Employee status must be 50 characters or less.');
            }

            if (!filter_var($companyEmail, FILTER_VALIDATE_EMAIL)) {
                throw new RuntimeException('Please enter a valid company email address.');
            }

            if (!filter_var($personalEmail, FILTER_VALIDATE_EMAIL)) {
                throw new RuntimeException('Please enter a valid personal email address.');
            }

            if ($phone === null) {
                throw new RuntimeException('Employee mobile number must be a valid 10-digit Indian number.');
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

            if ($joiningDate !== '' && !isValidDateValue($joiningDate)) {
                throw new RuntimeException('Please choose a valid joining date.');
            }

            $duplicateStmt = $pdo->prepare("
                SELECT p.id
                FROM person p
                LEFT JOIN employee_profile ep ON ep.person_id = p.id
                WHERE p.email = ?
                   OR ep.user_id = ?
                LIMIT 1
            ");
            $duplicateStmt->execute([$companyEmail, $userId]);

            if ($duplicateStmt->fetch()) {
                throw new RuntimeException('That company email or employee ID is already used.');
            }

            $temporaryPassword = generateTemporaryPassword();
            $profilePhoto = profilePhotoUpload('profile_photo', 'employee-' . $userId, null);

            $pdo->beginTransaction();

            $personStmt = $pdo->prepare("
                INSERT INTO person (name, email, phone, address, profile_photo, password_hash)
                VALUES (?, ?, ?, ?, ?, ?)
            ");
            $personStmt->execute([
                $name,
                $companyEmail,
                $phone,
                $address !== '' ? $address : null,
                $profilePhoto ?: null,
                password_hash($temporaryPassword, PASSWORD_DEFAULT),
            ]);
            $personId = (int) $pdo->lastInsertId();

            $profileStmt = $pdo->prepare("
                INSERT INTO employee_profile (
                    person_id,
                    user_id,
                    personal_email,
                    blood_group,
                    marital_status,
                    date_of_birth,
                    joining_date,
                    plain_password,
                    employee_status
                )
                VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)
            ");
            $profileStmt->execute([
                $personId,
                $userId,
                $personalEmail,
                $bloodGroup !== '' ? $bloodGroup : null,
                $maritalStatus !== '' ? $maritalStatus : null,
                $dateOfBirth !== '' ? $dateOfBirth : null,
                $joiningDate !== '' ? $joiningDate : null,
                $temporaryPassword,
                $employeeStatus,
            ]);

            $roleStmt = $pdo->prepare("
                INSERT INTO person_role (person_id, role_id)
                SELECT ?, id FROM role WHERE role_name = 'Employee'
                ON DUPLICATE KEY UPDATE role_id = VALUES(role_id)
            ");
            $roleStmt->execute([$personId]);

            $pdo->commit();

            setFlash('success', "Employee added. Employee ID: {$userId} | Temporary password: {$temporaryPassword}");
            redirectToDashboard('employees');
        }

        if ($action === 'update_employee') {
            $employeeId = (int) ($_POST['employee_id'] ?? 0);
            $name = normalizeName($_POST['name'] ?? '');
            $userId = trim((string) ($_POST['user_id'] ?? ''));
            $employeeStatus = trim((string) ($_POST['employee_status'] ?? ''));
            $phone = normalizeIndianMobile($_POST['phone'] ?? '');
            $companyEmail = strtolower(trim($_POST['company_email'] ?? ($_POST['email'] ?? '')));
            $personalEmail = strtolower(trim($_POST['personal_email'] ?? ''));
            $bloodGroup = strtoupper(trim($_POST['blood_group'] ?? ''));
            $maritalStatus = trim($_POST['marital_status'] ?? '');
            $address = trim($_POST['address'] ?? '');
            $dateOfBirth = trim($_POST['date_of_birth'] ?? '');
            $joiningDate = trim($_POST['joining_date'] ?? '');
            $password = trim((string) ($_POST['plain_password'] ?? ''));
            $coins = array_key_exists('coins', $_POST) ? trim((string) $_POST['coins']) : null;

            if ($employeeId <= 0) {
                throw new RuntimeException('Choose a valid employee to update.');
            }

            if (!isValidName($name)) {
                throw new RuntimeException('Employee name must contain only letters and be at least 2 characters.');
            }

            if (!isValidEmployeeUserId($userId)) {
                throw new RuntimeException('Employee ID must be 2-50 characters and use letters, numbers, dots, underscores, or hyphens.');
            }

            if ($employeeStatus === '') {
                $employeeStatus = 'Employee';
            }

            if (mb_strlen($employeeStatus) > 50) {
                throw new RuntimeException('Employee status must be 50 characters or less.');
            }

            if (!filter_var($companyEmail, FILTER_VALIDATE_EMAIL)) {
                throw new RuntimeException('Please enter a valid company email address.');
            }

            if (!filter_var($personalEmail, FILTER_VALIDATE_EMAIL)) {
                throw new RuntimeException('Please enter a valid personal email address.');
            }

            if ($phone === null) {
                throw new RuntimeException('Employee mobile number must be a valid 10-digit Indian number.');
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

            if ($joiningDate !== '' && !isValidDateValue($joiningDate)) {
                throw new RuntimeException('Please choose a valid joining date.');
            }

            if ($password !== '' && strlen($password) < 6) {
                throw new RuntimeException('Employee password must be at least 6 characters.');
            }

            $duplicateStmt = $pdo->prepare("
                SELECT p.id
                FROM person p
                LEFT JOIN employee_profile ep ON ep.person_id = p.id
                WHERE p.id <> ?
                  AND (p.email = ? OR ep.user_id = ?)
                LIMIT 1
            ");
            $duplicateStmt->execute([$employeeId, $companyEmail, $userId]);

            if ($duplicateStmt->fetch()) {
                throw new RuntimeException('That company email or employee ID is already used by another employee.');
            }

            $currentEmployeeStmt = $pdo->prepare("
                SELECT p.profile_photo, ep.coins
                FROM person p
                INNER JOIN employee_profile ep ON ep.person_id = p.id
                WHERE p.id = ?
                LIMIT 1
            ");
            $currentEmployeeStmt->execute([$employeeId]);
            $currentEmployee = $currentEmployeeStmt->fetch();
            if (!$currentEmployee) {
                throw new RuntimeException('Employee not found.');
            }

            if ($coins === null) {
                $coins = (string) ((int) ($currentEmployee['coins'] ?? 0));
            }

            if ($coins === '' || !ctype_digit($coins)) {
                throw new RuntimeException('Coins must be a valid whole number.');
            }

            $profilePhoto = profilePhotoUpload(
                'profile_photo',
                'employee-' . $employeeId,
                (string) ($currentEmployee['profile_photo'] ?? '')
            );

            $sql = "
                UPDATE person p
                INNER JOIN employee_profile ep ON ep.person_id = p.id
                SET p.name = ?,
                    ep.user_id = ?,
                    p.phone = ?,
                    p.email = ?,
                    ep.personal_email = ?,
                    ep.blood_group = ?,
                    ep.marital_status = ?,
                    p.profile_photo = ?,
                    p.address = ?,
                    ep.date_of_birth = ?,
                    ep.joining_date = ?,
                    ep.employee_status = ?,
                    ep.coins = ?
            ";
            $params = [
                $name,
                $userId,
                $phone,
                $companyEmail,
                $personalEmail,
                $bloodGroup !== '' ? $bloodGroup : null,
                $maritalStatus !== '' ? $maritalStatus : null,
                $profilePhoto ?: null,
                $address !== '' ? $address : null,
                $dateOfBirth !== '' ? $dateOfBirth : null,
                $joiningDate !== '' ? $joiningDate : null,
                $employeeStatus,
                (int) $coins,
            ];

            if ($password !== '') {
                $sql .= ",
                    p.password_hash = ?,
                    ep.plain_password = ?
                ";
                $params[] = password_hash($password, PASSWORD_DEFAULT);
                $params[] = $password;
            }

            $sql .= " WHERE p.id = ?";
            $params[] = $employeeId;

            $stmt = $pdo->prepare($sql);
            $stmt->execute($params);

            if ($stmt->rowCount() === 0) {
                $existsStmt = $pdo->prepare("SELECT id FROM employee_people WHERE id = ?");
                $existsStmt->execute([$employeeId]);
                if (!$existsStmt->fetch()) {
                    throw new RuntimeException('Employee not found.');
                }
            }

            setFlash('success', 'Employee profile updated successfully.');
            redirectToDashboard('employees');
        }

        if ($action === 'update_employee_status') {
            $employeeId = (int) ($_POST['employee_id'] ?? 0);
            $employeeStatus = trim((string) ($_POST['employee_status'] ?? ''));

            if ($employeeId <= 0) {
                throw new RuntimeException('Choose a valid employee to update.');
            }

            if ($employeeStatus === '' || mb_strlen($employeeStatus) > 50) {
                throw new RuntimeException('Choose a valid employee status.');
            }

            $stmt = $pdo->prepare("
                UPDATE employee_profile
                SET employee_status = ?
                WHERE person_id = ?
            ");
            $stmt->execute([$employeeStatus, $employeeId]);

            setFlash('success', 'Employee status updated to ' . $employeeStatus . '.');
            redirectToDashboard('employees');
        }

        if ($action === 'add_project') {
            $projectName = normalizeName($_POST['project_name'] ?? '');
            $quotation = trim($_POST['quotation'] ?? '');
            $startDate = trim($_POST['start_date'] ?? '');
            $deadline = trim($_POST['deadline'] ?? '');
            $clientName = normalizeName($_POST['client_name'] ?? '');
            $mobileNo = normalizeIndianMobile($_POST['mobile_no'] ?? '');
            $email = strtolower(trim($_POST['email'] ?? ''));
            $address = trim($_POST['address'] ?? '');
            $description = trim($_POST['description'] ?? '');
            $projectModules = parseProjectModulesPayload((string) ($_POST['project_modules_payload'] ?? ''));

            if ($projectName === '' || $quotation === '' || $startDate === '' || $deadline === '') {
                throw new RuntimeException('Project name, project value, and dates are required.');
            }

            if (!isValidProjectName($projectName)) {
                throw new RuntimeException('Project name must be at least 2 characters and include letters or numbers.');
            }

            if (!is_numeric($quotation) || (float) $quotation < 0) {
                throw new RuntimeException('Project value must be a valid positive amount.');
            }

            if (!isValidName($clientName)) {
                throw new RuntimeException('Client name must contain only letters and be at least 2 characters.');
            }

            if ($mobileNo === null) {
                throw new RuntimeException('Client mobile number must be a valid 10-digit Indian number.');
            }

            if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
                throw new RuntimeException('Please enter a valid client email address.');
            }

            $pdo->beginTransaction();

            $clientId = saveProjectClient($pdo, $clientName, $mobileNo, $email, $address);

            $stmt = $pdo->prepare("
                INSERT INTO projects (project_name)
                VALUES (?)
            ");
            $stmt->execute([$projectName]);
            $projectId = (int) $pdo->lastInsertId();

            saveProjectDetails($pdo, $projectId, $clientId, $startDate, $deadline, $description);
            saveProjectAmount($pdo, $projectId, $quotation);
            saveProjectModules($pdo, $projectId, $projectModules);

            $pdo->commit();

            setFlash('success', 'Project created successfully.');
            redirectToDashboard('projects');
        }

        if ($action === 'update_project') {
            $projectId = (int) ($_POST['project_id'] ?? 0);
            $projectName = normalizeName($_POST['project_name'] ?? '');
            $quotation = trim($_POST['quotation'] ?? '');
            $startDate = trim($_POST['start_date'] ?? '');
            $deadline = trim($_POST['deadline'] ?? '');
            $clientName = normalizeName($_POST['client_name'] ?? '');
            $mobileNo = normalizeIndianMobile($_POST['mobile_no'] ?? '');
            $email = strtolower(trim($_POST['email'] ?? ''));
            $address = trim($_POST['address'] ?? '');
            $description = trim($_POST['description'] ?? '');
            $projectModules = parseProjectModulesPayload((string) ($_POST['project_modules_payload'] ?? ''));

            if ($projectId <= 0) {
                throw new RuntimeException('Choose a valid project to update.');
            }

            if ($projectName === '' || $quotation === '' || $startDate === '' || $deadline === '') {
                throw new RuntimeException('Project name, project value, and dates are required.');
            }

            if (!isValidProjectName($projectName)) {
                throw new RuntimeException('Project name must be at least 2 characters and include letters or numbers.');
            }

            if (!is_numeric($quotation) || (float) $quotation < 0) {
                throw new RuntimeException('Project value must be a valid positive amount.');
            }

            if (!isValidName($clientName)) {
                throw new RuntimeException('Client name must contain only letters and be at least 2 characters.');
            }

            if ($mobileNo === null) {
                throw new RuntimeException('Client mobile number must be a valid 10-digit Indian number.');
            }

            if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
                throw new RuntimeException('Please enter a valid client email address.');
            }

            $pdo->beginTransaction();

            $existsStmt = $pdo->prepare("SELECT id FROM projects WHERE id = ? FOR UPDATE");
            $existsStmt->execute([$projectId]);

            if (!$existsStmt->fetch()) {
                throw new RuntimeException('Project not found.');
            }

            $clientId = saveProjectClient($pdo, $clientName, $mobileNo, $email, $address);

            $stmt = $pdo->prepare("
                UPDATE projects
                SET project_name = ?
                WHERE id = ?
            ");
            $stmt->execute([
                $projectName,
                $projectId,
            ]);

            saveProjectDetails($pdo, $projectId, $clientId, $startDate, $deadline, $description);
            saveProjectAmount($pdo, $projectId, $quotation);
            saveProjectModules($pdo, $projectId, $projectModules);

            $pdo->commit();
            ensureChatTables($pdo);
            syncProjectChatGroup($pdo, $projectId);

            setFlash('success', 'Project updated successfully.');
            redirectToDashboard('projects');
        }

        if ($action === 'delete_project') {
            $projectId = (int) ($_POST['project_id'] ?? 0);

            if ($projectId <= 0) {
                throw new RuntimeException('Choose a valid project to delete.');
            }

            $pdo->beginTransaction();

            $assignmentStmt = $pdo->prepare("DELETE FROM assignments WHERE project_id = ?");
            $assignmentStmt->execute([$projectId]);

            $stmt = $pdo->prepare("DELETE FROM projects WHERE id = ?");
            $stmt->execute([$projectId]);

            if ($stmt->rowCount() === 0) {
                throw new RuntimeException('Project not found.');
            }

            $pdo->commit();

            setFlash('success', 'Project deleted successfully.');
            redirectToDashboard('projects');
        }

        if ($action === 'assign_project') {
            $projectId = (int) ($_POST['project_id'] ?? 0);
           
            $employeeIds = $_POST['employee_ids'] ?? [];
            if (!is_array($employeeIds)) {
                $employeeIds = [$employeeIds];
            }
            $employeeIds = array_filter(array_map('intval', $employeeIds), fn($id) => $id > 0);
           
            $assignedDate = trim($_POST['assigned_date'] ?? '');
            $assignedTime = trim($_POST['assigned_time'] ?? '');
            $deadline = trim($_POST['deadline'] ?? '');

            if ($projectId <= 0 || $assignedDate === '' || $assignedTime === '' || $deadline === '') {
                throw new RuntimeException('Choose a project and fill in all schedule fields.');
            }

            $assignedDateTime = "{$assignedDate} {$assignedTime}";
            $assignedTimestamp = strtotime($assignedDateTime);
            $deadlineTimestamp = strtotime($deadline);

            if ($assignedTimestamp === false || $deadlineTimestamp === false) {
                throw new RuntimeException('Choose valid assignment and deadline dates.');
            }

            if ($deadlineTimestamp < strtotime($assignedDate)) {
                throw new RuntimeException('Deadline cannot be earlier than the assignment start date.');
            }

            $pdo->beginTransaction();

            $projectStmt = $pdo->prepare("SELECT id, status FROM projects WHERE id = ? FOR UPDATE");
            $projectStmt->execute([$projectId]);
            $project = $projectStmt->fetch();

            if (!$project) {
                throw new RuntimeException('Selected project does not exist.');
            }

            if ($project['status'] !== 'unassigned') {
                throw new RuntimeException('Only unassigned projects can be assigned here.');
            }

            $cleanupStmt = $pdo->prepare("DELETE FROM assignments WHERE project_id = ?");
            $cleanupStmt->execute([$projectId]);

            if (!empty($employeeIds)) {
                $assignmentInsertStmt = $pdo->prepare("INSERT INTO assignments (employee_id, project_id, assigned_date, deadline) VALUES (?, ?, ?, ?)");
                foreach ($employeeIds as $empId) {
                    $assignmentInsertStmt->execute([$empId, $projectId, date('Y-m-d H:i:s', $assignedTimestamp), $deadline]);
                }
            }

            $statusStmt = $pdo->prepare("
                UPDATE projects
                SET status = 'ongoing'
                WHERE id = ?
            ");
            $statusStmt->execute([$projectId]);

            $existingDetailStmt = $pdo->prepare("
                SELECT client_id, description
                FROM project_details
                WHERE project_id = ?
                ORDER BY CASE WHEN client_id IS NULL THEN 1 ELSE 0 END, created_at ASC
                LIMIT 1
            ");
            $existingDetailStmt->execute([$projectId]);
            $existingDetail = $existingDetailStmt->fetch() ?: [];

            $deleteDetailStmt = $pdo->prepare("DELETE FROM project_details WHERE project_id = ?");
            $deleteDetailStmt->execute([$projectId]);

            $detailStmt = $pdo->prepare("
                INSERT INTO project_details (project_id, client_id, start_date, deadline, description, status)
                VALUES (?, ?, ?, ?, ?, 'active')
            ");
            $detailStmt->execute([
                $projectId,
                $existingDetail['client_id'] ?? null,
                date('Y-m-d H:i:s', $assignedTimestamp),
                $deadline,
                $existingDetail['description'] ?? null,
            ]);

            $pdo->commit();
            ensureChatTables($pdo);
            syncProjectChatGroup($pdo, $projectId);

            setFlash('success', 'Project assigned successfully. Choose employees inside the sprint levels.');
            redirectToDashboard('assign');
        }

        if ($action === 'update_project_status') {
            $projectId = (int) ($_POST['project_id'] ?? 0);
            $status = trim((string) ($_POST['status'] ?? ''));
            $statusOptions = projectEditableStatusOptions();

            if ($projectId <= 0) {
                throw new RuntimeException('Choose a valid project to update.');
            }

            if (!array_key_exists($status, $statusOptions)) {
                throw new RuntimeException('Choose a valid project status.');
            }

            $pdo->beginTransaction();

            $projectStmt = $pdo->prepare("SELECT id, status FROM projects WHERE id = ? FOR UPDATE");
            $projectStmt->execute([$projectId]);
            $project = $projectStmt->fetch();

            if (!$project) {
                throw new RuntimeException('Selected project does not exist.');
            }

            if ($project['status'] === 'unassigned') {
                throw new RuntimeException('Assign the project before changing its work status.');
            }

            if ($status !== 'completed') {
                $busyStmt = $pdo->prepare("
                    SELECT DISTINCT e.name
                    FROM assignments current_assignment
                    INNER JOIN employee_people e ON e.id = current_assignment.employee_id
                    INNER JOIN assignments other_assignment
                        ON other_assignment.employee_id = current_assignment.employee_id
                       AND other_assignment.project_id <> current_assignment.project_id
                    INNER JOIN projects other_project ON other_project.id = other_assignment.project_id
                    WHERE current_assignment.project_id = ?
                      AND other_project.status IN ('assigned', 'ongoing', 'in_process', 'on_hold')
                ");
                $busyStmt->execute([$projectId]);
                $busyEmployees = $busyStmt->fetchAll();

                if ($busyEmployees) {
                    $busyNames = implode(', ', array_column($busyEmployees, 'name'));
                    throw new RuntimeException("Cannot reopen this project because these employees already have active work: {$busyNames}.");
                }
            }

            $stmt = $pdo->prepare("
                UPDATE projects
                SET status = ?
                WHERE id = ?
            ");
            $stmt->execute([$status, $projectId]);

            $pdo->commit();
            ensureChatTables($pdo);
            syncProjectChatGroup($pdo, $projectId);

            $message = $status === 'completed'
                ? 'Project marked as completed. Its employees are available again.'
                : 'Project status updated to ' . $statusOptions[$status] . '.';
            setFlash('success', $message);
            redirectToDashboard('assign');
        }
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }

        $message = $e instanceof PDOException && $e->getCode() === '23000'
            ? 'That record already exists. Please check duplicate email, user ID, or assignment.'
            : $e->getMessage();

        setFlash('error', $message);
        $errorView = $activeView;
        $errorMode = $errorView === 'assign' && $action === 'assign_project' ? 'form' : null;
        redirectToDashboard($errorView, $errorMode);
    }
}

$dashboardRange = strtolower((string) ($_GET['range'] ?? 'overview'));
$dashboardMonthParam = trim((string) ($_GET['month'] ?? ''));
$dashboardMonth = null;
if (preg_match('/^\d{4}-\d{2}$/', $dashboardMonthParam) === 1) {
    $parsedDashboardMonth = DateTimeImmutable::createFromFormat('!Y-m-d', $dashboardMonthParam . '-01');
    if ($parsedDashboardMonth instanceof DateTimeImmutable && $parsedDashboardMonth->format('Y-m') === $dashboardMonthParam) {
        $dashboardMonth = $parsedDashboardMonth;
    }
}

$dashboardRangeOptions = dashboardRangeOptions($dashboardMonth);
if (!isset($dashboardRangeOptions[$dashboardRange])) {
    $dashboardRange = 'overview';
}
$currentDashboardRange = $dashboardRangeOptions[$dashboardRange];
$dashboardMonthValue = $dashboardRangeOptions['monthly']['start']->format('Y-m');
$dashboardParams = dashboardDateParams($currentDashboardRange);
$dashboardMetricPrefix = $currentDashboardRange['prefix'];
$dashboardActivityTitle = match ($dashboardRange) {
    'weekly' => 'Weekly Report',
    'monthly' => 'Monthly Report - ' . $currentDashboardRange['summary'],
    default => 'Recent Activity',
};
$dashboardProjectWhere = dashboardDateWhere($currentDashboardRange, 'p.created_at');
$dashboardCreatedWhere = dashboardDateWhere($currentDashboardRange, 'created_at');
$dashboardCoinWhere = dashboardDateWhere($currentDashboardRange, 'splm.created_at');

$stats = [
    'quotation' => fetchDashboardScalar($pdo, "
        SELECT COALESCE(SUM(pa.quotation), 0)
        FROM projects p
        LEFT JOIN project_amount pa ON pa.project_id = p.id
        {$dashboardProjectWhere}
    ", $dashboardParams),
    'employees' => (int) fetchDashboardScalar($pdo, "SELECT COUNT(*) FROM employee_people{$dashboardCreatedWhere}", $dashboardParams),
    'coins' => $dashboardRange === 'overview'
        ? fetchDashboardScalar($pdo, "
            SELECT COALESCE(SUM(COALESCE(sprint_coin_totals.coins, e.coins, 0)), 0)
            FROM employee_people e
            LEFT JOIN (
                SELECT
                    splm.employee_id,
                    COALESCE(SUM(spcl.gained_rewards), 0) AS coins
                FROM sprint_project_level_members splm
                INNER JOIN sprint_project_config_levels spcl ON spcl.id = splm.config_level_id
                GROUP BY splm.employee_id
            ) sprint_coin_totals ON sprint_coin_totals.employee_id = e.id
        ")
        : fetchDashboardScalar($pdo, "
            SELECT COALESCE(SUM(spcl.gained_rewards), 0)
            FROM sprint_project_level_members splm
            INNER JOIN sprint_project_config_levels spcl ON spcl.id = splm.config_level_id
            {$dashboardCoinWhere}
        ", $dashboardParams),
    'projects' => (int) fetchDashboardScalar($pdo, "SELECT COUNT(*) FROM projects p{$dashboardProjectWhere}", $dashboardParams),
];

$employees = $pdo->query("
    SELECT
        e.id,
        e.name,
        e.phone,
        e.email,
        e.personal_email,
        e.blood_group,
        e.marital_status,
        e.profile_photo,
        e.address,
        e.date_of_birth,
        e.joining_date,
        e.user_id,
        e.plain_password,
        e.coins AS stored_coins,
        COALESCE(sprint_coin_totals.coins, e.coins, 0) AS coins,
        e.employee_status,
        e.created_at
    FROM employee_people e
    LEFT JOIN (
        SELECT
            splm.employee_id,
            COALESCE(SUM(spcl.gained_rewards), 0) AS coins
        FROM sprint_project_level_members splm
        INNER JOIN sprint_project_config_levels spcl ON spcl.id = splm.config_level_id
        GROUP BY splm.employee_id
    ) sprint_coin_totals ON sprint_coin_totals.employee_id = e.id
    ORDER BY e.id DESC
")->fetchAll();

$leaderboardPeriod = strtolower(trim((string) ($_GET['leaderboard_period'] ?? 'month')));
if (!in_array($leaderboardPeriod, ['all', 'month', 'year'], true)) {
    $leaderboardPeriod = 'month';
}

$leaderboardYearParam = trim((string) ($_GET['leaderboard_year'] ?? ''));
$leaderboardStartYear = 2026;
$leaderboardNow = new DateTimeImmutable();
$currentLeaderboardYear = max($leaderboardStartYear, (int) $leaderboardNow->format('Y'));
$leaderboardYearWasProvided = preg_match('/^\d{4}$/', $leaderboardYearParam) === 1;
$leaderboardYear = $leaderboardYearWasProvided ? (int) $leaderboardYearParam : $currentLeaderboardYear;
$leaderboardYear = min($currentLeaderboardYear, max($leaderboardStartYear, $leaderboardYear));

$leaderboardEarnedMonthRowsStmt = $pdo->prepare("
    SELECT
        YEAR(splm.created_at) AS earned_year,
        MONTH(splm.created_at) AS earned_month,
        COALESCE(SUM(spcl.gained_rewards), 0) AS earned_coins
    FROM sprint_project_level_members splm
    INNER JOIN sprint_project_config_levels spcl ON spcl.id = splm.config_level_id
    INNER JOIN sprint_project_configs spc ON spc.id = spcl.config_id
    INNER JOIN projects p ON p.id = spc.project_id
    WHERE splm.created_at >= ? AND splm.created_at <= ?
    GROUP BY YEAR(splm.created_at), MONTH(splm.created_at)
    HAVING earned_coins > 0
    ORDER BY earned_year DESC, earned_month DESC
");
$leaderboardEarnedMonthRowsStmt->execute([
    sprintf('%04d-01-01 00:00:00', $leaderboardStartYear),
    $leaderboardNow->format('Y-m-d H:i:s'),
]);
$leaderboardEarnedMonthsByYear = [];
$leaderboardLatestEarnedMonth = null;
foreach ($leaderboardEarnedMonthRowsStmt->fetchAll() as $earnedMonthRow) {
    $earnedYear = (int) ($earnedMonthRow['earned_year'] ?? 0);
    $earnedMonth = (int) ($earnedMonthRow['earned_month'] ?? 0);
    if ($earnedYear < $leaderboardStartYear || $earnedYear > $currentLeaderboardYear || $earnedMonth < 1 || $earnedMonth > 12) {
        continue;
    }
    $leaderboardEarnedMonthsByYear[$earnedYear][] = $earnedMonth;
    if ($leaderboardLatestEarnedMonth === null) {
        $leaderboardLatestEarnedMonth = DateTimeImmutable::createFromFormat('!Y-m-d', sprintf('%04d-%02d-01', $earnedYear, $earnedMonth));
    }
}
foreach ($leaderboardEarnedMonthsByYear as &$earnedMonthsForYear) {
    $earnedMonthsForYear = array_values(array_unique($earnedMonthsForYear));
    rsort($earnedMonthsForYear);
}
unset($earnedMonthsForYear);

if (!$leaderboardYearWasProvided && $leaderboardLatestEarnedMonth instanceof DateTimeImmutable) {
    $leaderboardYear = (int) $leaderboardLatestEarnedMonth->format('Y');
}
$leaderboardMonthsForYear = $leaderboardEarnedMonthsByYear[$leaderboardYear] ?? [];

$leaderboardMonthNumberParam = trim((string) ($_GET['leaderboard_month_number'] ?? ''));
$leaderboardMonthParam = trim((string) ($_GET['leaderboard_month'] ?? ''));
if (preg_match('/^(0[1-9]|1[0-2])$/', $leaderboardMonthNumberParam) === 1) {
    $leaderboardMonthParam = sprintf('%04d-%s', $leaderboardYear, $leaderboardMonthNumberParam);
}
$leaderboardMonth = null;
if (preg_match('/^\d{4}-\d{2}$/', $leaderboardMonthParam) === 1) {
    $parsedLeaderboardMonth = DateTimeImmutable::createFromFormat('!Y-m-d', $leaderboardMonthParam . '-01');
    $parsedLeaderboardMonthYear = $parsedLeaderboardMonth instanceof DateTimeImmutable ? (int) $parsedLeaderboardMonth->format('Y') : 0;
    if (
        $parsedLeaderboardMonth instanceof DateTimeImmutable
        && $parsedLeaderboardMonth->format('Y-m') === $leaderboardMonthParam
        && $parsedLeaderboardMonthYear >= $leaderboardStartYear
        && $parsedLeaderboardMonthYear <= $currentLeaderboardYear
    ) {
        $leaderboardMonth = $parsedLeaderboardMonth;
    }
}
if (!$leaderboardMonth) {
    if ($leaderboardMonthsForYear) {
        $leaderboardMonth = DateTimeImmutable::createFromFormat('!Y-m-d', sprintf('%04d-%02d-01', $leaderboardYear, $leaderboardMonthsForYear[0]));
    } elseif (!$leaderboardYearWasProvided && $leaderboardLatestEarnedMonth instanceof DateTimeImmutable) {
        $leaderboardMonth = $leaderboardLatestEarnedMonth;
        $leaderboardYear = (int) $leaderboardMonth->format('Y');
        $leaderboardMonthsForYear = $leaderboardEarnedMonthsByYear[$leaderboardYear] ?? [];
    } else {
        $leaderboardMonth = DateTimeImmutable::createFromFormat('!Y-m-d', sprintf('%04d-01-01', $leaderboardYear));
    }
}
$leaderboardMonthValue = $leaderboardMonth->format('Y-m');
if ($leaderboardPeriod === 'month') {
    $leaderboardYear = (int) $leaderboardMonth->format('Y');
    $leaderboardMonthsForYear = $leaderboardEarnedMonthsByYear[$leaderboardYear] ?? $leaderboardMonthsForYear;
}

$leaderboardEmployeeId = filter_input(INPUT_GET, 'leaderboard_employee', FILTER_VALIDATE_INT) ?: 0;
$validLeaderboardEmployeeIds = array_map(static fn(array $employee): int => (int) ($employee['id'] ?? 0), $employees);
if ($leaderboardEmployeeId > 0 && !in_array($leaderboardEmployeeId, $validLeaderboardEmployeeIds, true)) {
    $leaderboardEmployeeId = 0;
}

$leaderboardDateWhere = '';
$leaderboardDateParams = [];
if ($leaderboardPeriod === 'month') {
    $leaderboardDateWhere = ' AND splm.created_at >= ? AND splm.created_at < ?';
    $leaderboardDateParams = [
        $leaderboardMonth->format('Y-m-01 00:00:00'),
        $leaderboardMonth->modify('first day of next month')->format('Y-m-01 00:00:00'),
    ];
} elseif ($leaderboardPeriod === 'year') {
    $leaderboardDateWhere = ' AND splm.created_at >= ? AND splm.created_at < ?';
    $leaderboardDateParams = [
        sprintf('%04d-01-01 00:00:00', $leaderboardYear),
        sprintf('%04d-01-01 00:00:00', $leaderboardYear + 1),
    ];
}

$leaderboardEmployeeWhere = $leaderboardEmployeeId > 0 ? ' AND splm.employee_id = ?' : '';
$leaderboardParams = array_merge($leaderboardDateParams, $leaderboardEmployeeId > 0 ? [$leaderboardEmployeeId] : []);
$leaderboardCoinStmt = $pdo->prepare("
    SELECT
        splm.employee_id,
        COALESCE(SUM(spcl.gained_rewards), 0) AS coins
    FROM sprint_project_level_members splm
    INNER JOIN sprint_project_config_levels spcl ON spcl.id = splm.config_level_id
    INNER JOIN sprint_project_configs spc ON spc.id = spcl.config_id
    INNER JOIN projects p ON p.id = spc.project_id
    WHERE 1 = 1{$leaderboardDateWhere}{$leaderboardEmployeeWhere}
    GROUP BY splm.employee_id
");
$leaderboardCoinStmt->execute($leaderboardParams);
$leaderboardCoinsByEmployee = [];
foreach ($leaderboardCoinStmt->fetchAll() as $coinRow) {
    $leaderboardCoinsByEmployee[(int) ($coinRow['employee_id'] ?? 0)] = (float) ($coinRow['coins'] ?? 0);
}

$leaderboardYears = range($currentLeaderboardYear, $leaderboardStartYear);

$employeeProgressDateWhere = str_replace('splm.created_at', 'a.created_at', $leaderboardDateWhere);
$employeeProgressWhere = $employeeProgressDateWhere . ($leaderboardEmployeeId > 0 ? ' AND a.employee_id = ?' : '');
$employeeProgressRowsStmt = $pdo->prepare("
    SELECT
        a.employee_id,
        COUNT(a.id) AS assigned_count,
        COALESCE(SUM(CASE WHEN p.status = 'completed' THEN 1 ELSE 0 END), 0) AS completed_count
    FROM assignments a
    INNER JOIN projects p ON p.id = a.project_id
    " . ($employeeProgressWhere !== '' ? 'WHERE 1 = 1' . $employeeProgressWhere : '') . "
    GROUP BY a.employee_id
");
$employeeProgressRowsStmt->execute($leaderboardParams);
$employeeProgressRows = $employeeProgressRowsStmt->fetchAll();
$employeeProgressById = [];
foreach ($employeeProgressRows as $progressRow) {
    $assignedCount = (int) ($progressRow['assigned_count'] ?? 0);
    $completedCount = (int) ($progressRow['completed_count'] ?? 0);
    $employeeProgressById[(int) ($progressRow['employee_id'] ?? 0)] = [
        'assigned' => $assignedCount,
        'completed' => $completedCount,
        'progress' => $assignedCount > 0 ? min(100, (int) round(($completedCount / $assignedCount) * 100)) : 0,
    ];
}

$leaderboardEmployees = array_map(static function (array $employee) use ($employeeProgressById, $leaderboardCoinsByEmployee): array {
    $employeeId = (int) ($employee['id'] ?? 0);
    $progress = $employeeProgressById[$employeeId] ?? ['assigned' => 0, 'completed' => 0, 'progress' => 0];

    $employee['coins'] = $leaderboardCoinsByEmployee[$employeeId] ?? 0;
    $employee['assigned_projects'] = $progress['assigned'];
    $employee['completed_projects'] = $progress['completed'];
    $employee['progress_percent'] = $progress['progress'];

    return $employee;
}, $employees);
$leaderboardEmployees = array_values(array_filter($leaderboardEmployees, static function (array $employee) use ($leaderboardEmployeeId): bool {
    $hasEarnedCoins = (float) ($employee['coins'] ?? 0) > 0;
    $matchesEmployee = $leaderboardEmployeeId === 0 || (int) ($employee['id'] ?? 0) === $leaderboardEmployeeId;

    return $hasEarnedCoins && $matchesEmployee;
}));
usort($leaderboardEmployees, static function (array $first, array $second): int {
    $coinCompare = ((float) ($second['coins'] ?? 0)) <=> ((float) ($first['coins'] ?? 0));

    if ($coinCompare !== 0) {
        return $coinCompare;
    }

    $progressCompare = ((int) ($second['progress_percent'] ?? 0)) <=> ((int) ($first['progress_percent'] ?? 0));

    return $progressCompare !== 0
        ? $progressCompare
        : strcasecmp((string) ($first['name'] ?? ''), (string) ($second['name'] ?? ''));
});
foreach ($leaderboardEmployees as $leaderboardIndex => &$leaderboardEmployee) {
    $leaderboardEmployee['rank'] = $leaderboardIndex + 1;
}
unset($leaderboardEmployee);
$topLeaderboardEmployees = array_slice($leaderboardEmployees, 0, 3);
$leaderboardTotalCoins = array_sum(array_map(static fn(array $employee): float => (float) ($employee['coins'] ?? 0), $leaderboardEmployees));
$leaderboardAverageProgress = $leaderboardEmployees
    ? (int) round(array_sum(array_map(static fn(array $employee): int => (int) ($employee['progress_percent'] ?? 0), $leaderboardEmployees)) / count($leaderboardEmployees))
    : 0;

$employeesById = [];
foreach ($employees as $employee) {
    $employeesById[(int) ($employee['id'] ?? 0)] = $employee;
}

$yearlyPerformanceRowsStmt = $pdo->prepare("
    SELECT
        MONTH(splm.created_at) AS month_number,
        splm.employee_id,
        COALESCE(SUM(spcl.gained_rewards), 0) AS coins
    FROM sprint_project_level_members splm
    INNER JOIN sprint_project_config_levels spcl ON spcl.id = splm.config_level_id
    INNER JOIN sprint_project_configs spc ON spc.id = spcl.config_id
    INNER JOIN projects p ON p.id = spc.project_id
    WHERE splm.created_at >= ? AND splm.created_at < ?
    GROUP BY MONTH(splm.created_at), splm.employee_id
");
$yearlyPerformanceRowsStmt->execute([
    sprintf('%04d-01-01 00:00:00', $leaderboardYear),
    sprintf('%04d-01-01 00:00:00', $leaderboardYear + 1),
]);
$yearlyCompletedRowsStmt = $pdo->prepare("
    SELECT
        MONTH(a.created_at) AS month_number,
        a.employee_id,
        COALESCE(SUM(CASE WHEN p.status = 'completed' THEN 1 ELSE 0 END), 0) AS completed_count
    FROM assignments a
    INNER JOIN projects p ON p.id = a.project_id
    WHERE a.created_at >= ? AND a.created_at < ?
    GROUP BY MONTH(a.created_at), a.employee_id
");
$yearlyCompletedRowsStmt->execute([
    sprintf('%04d-01-01 00:00:00', $leaderboardYear),
    sprintf('%04d-01-01 00:00:00', $leaderboardYear + 1),
]);
$yearlyCompletedByMonthEmployee = [];
foreach ($yearlyCompletedRowsStmt->fetchAll() as $completedRow) {
    $completedMonth = (int) ($completedRow['month_number'] ?? 0);
    $completedEmployeeId = (int) ($completedRow['employee_id'] ?? 0);
    if ($completedMonth < 1 || $completedMonth > 12 || $completedEmployeeId <= 0) {
        continue;
    }
    $yearlyCompletedByMonthEmployee[$completedMonth][$completedEmployeeId] = (int) ($completedRow['completed_count'] ?? 0);
}

$yearlyBestByMonth = [];
foreach ($yearlyPerformanceRowsStmt->fetchAll() as $performanceRow) {
    $monthNumber = (int) ($performanceRow['month_number'] ?? 0);
    $employeeId = (int) ($performanceRow['employee_id'] ?? 0);
    $coins = (float) ($performanceRow['coins'] ?? 0);
    if ($monthNumber < 1 || $monthNumber > 12 || $employeeId <= 0 || $coins <= 0 || !isset($employeesById[$employeeId])) {
        continue;
    }

    $completedCount = $yearlyCompletedByMonthEmployee[$monthNumber][$employeeId] ?? 0;
    $currentBest = $yearlyBestByMonth[$monthNumber] ?? null;
    $isBetter = !$currentBest
        || $coins > (float) ($currentBest['coins'] ?? 0)
        || ($coins === (float) ($currentBest['coins'] ?? 0) && $completedCount > (int) ($currentBest['completed_projects'] ?? 0));

    if ($isBetter) {
        $employee = $employeesById[$employeeId];
        $yearlyBestByMonth[$monthNumber] = [
            'month_number' => $monthNumber,
            'month_label' => DateTimeImmutable::createFromFormat('!m', sprintf('%02d', $monthNumber))->format('M'),
            'employee_id' => $employeeId,
            'name' => (string) ($employee['name'] ?? 'Employee'),
            'profile_photo' => $employee['profile_photo'] ?? null,
            'employee_status' => (string) ($employee['employee_status'] ?? 'Employee'),
            'coins' => $coins,
            'completed_projects' => $completedCount,
        ];
    }
}

$yearlyTopPerformers = [];
for ($monthNumber = 1; $monthNumber <= 12; $monthNumber++) {
    $monthLabel = DateTimeImmutable::createFromFormat('!m', sprintf('%02d', $monthNumber))->format('M');
    $yearlyTopPerformers[] = $yearlyBestByMonth[$monthNumber] ?? [
        'month_number' => $monthNumber,
        'month_label' => $monthLabel,
        'employee_id' => 0,
        'name' => '',
        'profile_photo' => null,
        'employee_status' => '',
        'coins' => 0,
        'completed_projects' => 0,
    ];
}
$yearlyTopPerformerMaxCoins = max(1, (float) max(array_map(static fn(array $row): float => (float) ($row['coins'] ?? 0), $yearlyTopPerformers)));

$projects = $pdo->query("
    SELECT
        p.id,
        pd.client_id,
        c.client_name,
        p.project_name,
        COALESCE(pa.quotation, 0) AS quotation,
        pd.start_date,
        pd.deadline,
        c.mobile_no,
        c.email,
        c.address,
        pd.description,
        p.status,
        assigned_people.assigned_to
    FROM projects p
    LEFT JOIN (
        SELECT
            project_id,
            MAX(client_id) AS client_id,
            MAX(start_date) AS start_date,
            MAX(deadline) AS deadline,
            MAX(description) AS description
        FROM project_details
        GROUP BY project_id
    ) pd ON pd.project_id = p.id
    LEFT JOIN project_amount pa ON pa.project_id = p.id
    LEFT JOIN clients c ON c.id = pd.client_id
    LEFT JOIN (
        SELECT
            a.project_id,
            GROUP_CONCAT(e.name ORDER BY e.name SEPARATOR ', ') AS assigned_to
        FROM assignments a
        INNER JOIN employee_people e ON e.id = a.employee_id
        GROUP BY a.project_id
    ) assigned_people ON assigned_people.project_id = p.id
    ORDER BY p.id DESC
")->fetchAll();

$projectModulesByProject = fetchProjectModulesByProject(
    $pdo,
    array_map(static fn(array $project): int => (int) $project['id'], $projects)
);

$projectModuleCatalog = fetchProjectModuleCatalog($pdo);

$assignableProjects = $pdo->query("
    SELECT
        p.id,
        c.client_name,
        p.project_name,
        c.mobile_no,
        COALESCE(pa.quotation, 0) AS quotation,
        pd.start_date,
        pd.deadline
    FROM projects p
    LEFT JOIN project_details pd ON pd.project_id = p.id
    LEFT JOIN project_amount pa ON pa.project_id = p.id
    LEFT JOIN clients c ON c.id = pd.client_id
    WHERE p.status = 'unassigned'
    ORDER BY p.id DESC
")->fetchAll();

$availableProjects = array_map(
    static fn(array $project): array => [
        'id' => $project['id'],
        'project_name' => $project['project_name'],
        'client_name' => $project['client_name'],
    ],
    $assignableProjects
);

$assignableClients = array_values(array_unique(array_filter(array_column($assignableProjects, 'client_name'))));
sort($assignableClients);

$assignmentEmployees = $pdo->query("
    SELECT
        e.id,
        e.name,
        e.user_id,
        e.employee_status,
        GROUP_CONCAT(
            DISTINCT CASE
                WHEN p.status IN ('assigned', 'ongoing', 'in_process', 'on_hold') THEN p.project_name
                ELSE NULL
            END
            ORDER BY p.project_name
            SEPARATOR ', '
        ) AS busy_projects,
        MAX(CASE WHEN p.status IN ('assigned', 'ongoing', 'in_process', 'on_hold') THEN 1 ELSE 0 END) AS is_busy
    FROM employee_people e
    LEFT JOIN assignments a ON a.employee_id = e.id
    LEFT JOIN projects p ON p.id = a.project_id
    GROUP BY e.id, e.name, e.user_id, e.employee_status
    ORDER BY e.name ASC
")->fetchAll();

$availableEmployees = array_values(array_filter(
    $assignmentEmployees,
    static fn(array $employee): bool => (int) $employee['is_busy'] === 0
));

$assignmentProjectData = array_map(
    static fn(array $project): array => [
        'id' => (int) $project['id'],
        'name' => $project['project_name'],
        'client' => $project['client_name'],
    ],
    $availableProjects
);

$assignmentEmployeeData = array_map(
    static fn(array $employee): array => [
        'id' => (int) $employee['id'],
        'name' => $employee['name'],
        'user_id' => $employee['user_id'],
        'employee_status' => $employee['employee_status'],
        'is_busy' => (int) $employee['is_busy'] === 1,
        'busy_projects' => $employee['busy_projects'],
    ],
    $assignmentEmployees
);

$assignedProjects = $pdo->query("
    SELECT
        p.id,
        p.project_name,
        GROUP_CONCAT(DISTINCT e.name ORDER BY e.name SEPARATOR ', ') AS assigned_to,
        pd.start_date AS assigned_date,
        pd.deadline,
        p.status,
        MAX(CASE WHEN spc.id IS NULL THEN 0 ELSE 1 END) AS has_sprint_config
    FROM projects p
    LEFT JOIN project_details pd ON pd.project_id = p.id
    LEFT JOIN assignments a ON a.project_id = p.id
    LEFT JOIN employee_people e ON e.id = a.employee_id
    LEFT JOIN sprint_project_configs spc ON spc.project_id = p.id
    WHERE p.status <> 'unassigned'
    GROUP BY p.id, p.project_name, p.status
    ORDER BY COALESCE(MAX(a.created_at), p.created_at) DESC, p.id DESC
")->fetchAll();

$adminId = (int) ($_SESSION['user_id'] ?? 0);
$chatType = ($_GET['chat_type'] ?? 'group') === 'personal' ? 'personal' : 'group';
$chatProjectId = (int) ($_GET['project_id'] ?? 0);
$chatProjectIds = array_map(static fn(array $project): int => (int) $project['id'], $assignedProjects);
if ($chatProjectId <= 0 || !in_array($chatProjectId, $chatProjectIds, true)) {
    $chatProjectId = 0;
}

$chatEmployeeId = (int) ($_GET['employee_id'] ?? 0);
$chatEmployeeIds = array_map(static fn(array $employee): int => (int) $employee['id'], $employees);
if ($chatEmployeeId <= 0 || !in_array($chatEmployeeId, $chatEmployeeIds, true)) {
    $chatEmployeeId = 0;
}

if ($chatType === 'group' && $chatProjectId <= 0 && ($_GET['chat_type'] ?? '') === 'personal' && $chatEmployeeId > 0) {
    $chatType = 'personal';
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
} elseif ($chatType === 'personal' && $chatEmployeeId > 0) {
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
    $chatStmt->execute([$adminId, $chatEmployeeId]);
    $chatMessages = $chatStmt->fetchAll();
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

$selectedChatProject = null;
foreach ($assignedProjects as $project) {
    if ((int) $project['id'] === $chatProjectId) {
        $selectedChatProject = $project;
        break;
    }
}

$selectedChatEmployee = null;
foreach ($employees as $employee) {
    if ((int) $employee['id'] === $chatEmployeeId) {
        $selectedChatEmployee = $employee;
        break;
    }
}

$projectChatLastStmt = $pdo->query("
    SELECT project_id, message, created_at
    FROM (
        SELECT project_id, message, created_at, ROW_NUMBER() OVER (PARTITION BY project_id ORDER BY created_at DESC, id DESC) AS row_number
        FROM project_assignment_chat
    ) latest_project_chat
    WHERE row_number = 1
");
$projectChatLast = [];
foreach ($projectChatLastStmt->fetchAll() as $row) {
    $projectChatLast[(int) $row['project_id']] = $row;
}

$personalChatLastStmt = $pdo->prepare("
    SELECT employee_id, message, created_at
    FROM (
        SELECT employee_id, message, created_at, ROW_NUMBER() OVER (PARTITION BY employee_id ORDER BY created_at DESC, id DESC) AS row_number
        FROM personal_chat_messages
        WHERE admin_id = ?
    ) latest_personal_chat
    WHERE row_number = 1
");
$personalChatLastStmt->execute([$adminId]);
$personalChatLast = [];
foreach ($personalChatLastStmt->fetchAll() as $row) {
    $personalChatLast[(int) $row['employee_id']] = $row;
}

$recentActivitySql = "
    SELECT action, detail, created_at
    FROM (
        SELECT
            'New project assigned' COLLATE utf8mb4_unicode_ci AS action,
            CONCAT(p.project_name, ' to ', GROUP_CONCAT(e.name ORDER BY e.name SEPARATOR ', ')) COLLATE utf8mb4_unicode_ci AS detail,
            MAX(a.created_at) AS created_at
        FROM assignments a
        INNER JOIN projects p ON p.id = a.project_id
        INNER JOIN employee_people e ON e.id = a.employee_id
        GROUP BY a.project_id, p.project_name

        UNION ALL

        SELECT
            'Employee added' COLLATE utf8mb4_unicode_ci AS action,
            CONCAT(name, ' joined the team') COLLATE utf8mb4_unicode_ci AS detail,
            created_at
        FROM employee_people

        UNION ALL

        SELECT
            'Project created' COLLATE utf8mb4_unicode_ci AS action,
            project_name COLLATE utf8mb4_unicode_ci AS detail,
            created_at
        FROM projects
    ) activity_feed
    " . $dashboardCreatedWhere . "
    ORDER BY created_at DESC
    LIMIT 5
";
$recentActivityStmt = $pdo->prepare($recentActivitySql);
$recentActivityStmt->execute($dashboardParams);
$recentActivity = $recentActivityStmt->fetchAll();

$flash = $_SESSION['flash'] ?? null;
unset($_SESSION['flash']);

$adminId = (int) ($_SESSION['user_id'] ?? 0);
$adminStmt = $pdo->prepare("
    SELECT id, full_name, username, email, phone, address, profile_photo, created_at, updated_at
    FROM admin_people
    WHERE id = ?
");
$adminStmt->execute([$adminId]);
$adminProfile = $adminStmt->fetch() ?: [
    'id' => $adminId,
    'full_name' => null,
    'username' => $_SESSION['username'] ?? 'admin',
    'email' => null,
    'phone' => null,
    'address' => null,
    'profile_photo' => null,
    'created_at' => null,
    'updated_at' => null,
];

$adminUsername = $adminProfile['username'] ?: ($_SESSION['username'] ?? 'admin');
$adminDisplayName = $adminProfile['full_name'] ?: $adminUsername;
$adminInitials = initials($adminDisplayName);
$adminProfilePhoto = profilePhotoSrc($adminProfile['profile_photo'] ?? null);
$employeeProfileData = array_map(static function (array $employee): array {
    return [
        'id' => (int) $employee['id'],
        'serial' => 0,
        'name' => (string) ($employee['name'] ?? ''),
        'initials' => initials((string) ($employee['name'] ?? '')),
        'phone' => (string) ($employee['phone'] ?? ''),
        'company_email' => (string) ($employee['email'] ?? ''),
        'personal_email' => (string) ($employee['personal_email'] ?? ''),
        'blood_group' => (string) ($employee['blood_group'] ?? ''),
        'marital_status' => (string) ($employee['marital_status'] ?? ''),
        'profile_photo' => profilePhotoSrc($employee['profile_photo'] ?? null) ?? '',
        'address' => (string) ($employee['address'] ?? ''),
        'date_of_birth' => (string) ($employee['date_of_birth'] ?? ''),
        'joining_date' => (string) ($employee['joining_date'] ?? ''),
        'user_id' => (string) ($employee['user_id'] ?? ''),
        'plain_password' => (string) ($employee['plain_password'] ?? ''),
        'coins' => (float) ($employee['coins'] ?? 0),
        'coins_display' => formatCoinValue((float) ($employee['coins'] ?? 0)),
        'stored_coins' => (int) ($employee['stored_coins'] ?? 0),
        'employee_status' => (string) ($employee['employee_status'] ?? 'Employee'),
        'employee_status_label' => employeeStatusLabel((string) ($employee['employee_status'] ?? 'Employee')),
    ];
}, $employees);

foreach ($employeeProfileData as $index => &$employeeProfile) {
    $employeeProfile['serial'] = $index + 1;
}
unset($employeeProfile);

$projectProfileData = array_map(static function (array $project) use ($projectModulesByProject): array {
    $startDate = (string) ($project['start_date'] ?? '');
    $startTimestamp = $startDate !== '' ? strtotime($startDate) : false;
    $projectId = (int) $project['id'];

    return [
        'id' => $projectId,
        'client_id' => (int) ($project['client_id'] ?? 0),
        'project_name' => (string) ($project['project_name'] ?? ''),
        'quotation' => (string) ($project['quotation'] ?? ''),
        'quotation_display' => formatCurrency($project['quotation'] ?? 0),
        'start_date' => $startTimestamp ? date('Y-m-d\TH:i', $startTimestamp) : '',
        'start_date_display' => $startTimestamp ? date('Y-m-d h:i A', $startTimestamp) : '',
        'deadline' => (string) ($project['deadline'] ?? ''),
        'client_name' => (string) ($project['client_name'] ?? ''),
        'mobile_no' => (string) ($project['mobile_no'] ?? ''),
        'email' => (string) ($project['email'] ?? ''),
        'address' => (string) ($project['address'] ?? ''),
        'description' => (string) ($project['description'] ?? ''),
        'assigned_to' => (string) ($project['assigned_to'] ?? ''),
        'status_label' => projectStatusLabel((string) ($project['status'] ?? 'unassigned')),
        'status_class' => projectStatusClass((string) ($project['status'] ?? 'unassigned')),
        'modules' => $projectModulesByProject[$projectId] ?? [],
    ];
}, $projects);

$pinnedChatQuery = [
    'embed' => '1',
    'pinned' => '1',
    'theme' => 'admin',
];

$pinnedChatSrc = 'chat.php?' . http_build_query($pinnedChatQuery);
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <link rel="icon" type="image/png" href="assets/logo.png">
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Roriri Software Solutions Admin Dashboard</title>
    <link rel="stylesheet" href="app.css?v=<?= e((string) filemtime(__DIR__ . '/app.css')); ?>">
    <script src="https://unpkg.com/lucide@latest"></script>
    <style>
        body { font-family: 'Plus Jakarta Sans', 'Segoe UI', Arial, sans-serif; }
        .employee-action-button,
        .project-action-button {
            display: inline-flex;
            align-items: center;
            justify-content: center;
            width: 2.15rem;
            height: 2.15rem;
            border: 1px solid #e2e8f0;
            border-radius: 0.75rem;
            background: #fff;
            transition: transform .15s ease, box-shadow .15s ease, background .15s ease;
        }
        .employee-action-button:hover,
        .project-action-button:hover {
            background: #f8fafc;
            box-shadow: 0 10px 20px rgba(15, 23, 42, .08);
            transform: translateY(-1px);
        }
        .project-view-hero {
            display: flex;
            align-items: flex-start;
            justify-content: space-between;
            gap: 1rem;
            border: 1px solid #e0e7ff;
            border-radius: 1rem;
            background: linear-gradient(135deg, #f8fafc, #eef2ff);
            padding: 1.25rem;
        }
        .project-view-icon {
            display: inline-flex;
            width: 2.7rem;
            height: 2.7rem;
            flex: 0 0 auto;
            align-items: center;
            justify-content: center;
            border-radius: .8rem;
            background: #4f46e5;
            color: #fff;
            box-shadow: 0 14px 24px rgba(79, 70, 229, .22);
        }
        .project-view-hero h4 {
            overflow-wrap: anywhere;
            line-height: 1.2;
        }
        .project-view-grid {
            display: grid;
            grid-template-columns: repeat(2, minmax(0, 1fr));
            gap: .85rem;
        }
        .project-view-item {
            border: 1px solid #e2e8f0;
            border-radius: .8rem;
            background: #fff;
            padding: .9rem 1rem;
        }
        .project-view-item span,
        .project-view-panel span {
            display: block;
            margin-bottom: .35rem;
            color: #64748b;
            font-size: .72rem;
            font-weight: 800;
            letter-spacing: 0;
            text-transform: uppercase;
        }
        .project-view-item strong,
        .project-view-panel p {
            color: #0f172a;
            font-size: .95rem;
            font-weight: 700;
            overflow-wrap: anywhere;
        }
        .project-view-panel {
            border: 1px solid #e2e8f0;
            border-radius: .8rem;
            background: #fff;
            padding: 1rem;
        }
        .project-view-panel p {
            margin: 0;
            color: #334155;
            font-weight: 600;
            line-height: 1.6;
        }
        @media (max-width: 720px) {
            .project-view-hero {
                flex-direction: column;
            }
            .project-view-grid {
                grid-template-columns: 1fr;
            }
        }
        .employee-status-form {
            margin: 0;
        }
        .employee-status-select {
            min-width: 6.75rem;
            border: 1px solid #dbe4ef;
            border-radius: .5rem;
            padding: .45rem .7rem;
            font-size: .78rem;
            font-weight: 800;
            outline: none;
            transition: border-color .18s ease, box-shadow .18s ease, background-color .18s ease;
        }
        .employee-status-select:focus {
            border-color: #6366f1;
            box-shadow: 0 0 0 2px rgba(99, 102, 241, .22);
        }
        .employee-status-select.is-active {
            border-color: #a7f3d0;
            background: #ecfdf5;
            color: #047857;
        }
        .employee-status-select.is-inactive {
            border-color: #fecdd3;
            background: #fff1f2;
            color: #be123c;
        }
        .employee-status-badge {
            display: inline-flex;
            align-items: center;
            border: 1px solid #dbe4ef;
            border-radius: .65rem;
            padding: .48rem .75rem;
            font-size: .78rem;
            font-weight: 800;
            white-space: nowrap;
        }
        .employee-status-badge::before {
            width: .45rem;
            height: .45rem;
            margin-right: .45rem;
            border-radius: 9999px;
            background: currentColor;
            content: "";
        }
        .employee-status-badge.is-active {
            border-color: #a7f3d0;
            background: #ecfdf5;
            color: #047857;
        }
        .employee-status-badge.is-inactive {
            border-color: #fecdd3;
            background: #fff1f2;
            color: #be123c;
        }
        .sweet-confirm-backdrop {
            background: rgba(15, 23, 42, .36);
            backdrop-filter: blur(3px);
        }
        .sweet-confirm-card {
            width: min(100%, 30rem);
            overflow: hidden;
            border: 1px solid rgba(226, 232, 240, .95);
            border-radius: 1rem;
            background: #fff;
            box-shadow: 0 24px 60px rgba(15, 23, 42, .22);
            animation: sweetPop .18s ease-out;
        }
        .sweet-confirm-bar {
            height: .35rem;
            background: linear-gradient(90deg, #e11d48, #fb7185);
        }
        .sweet-confirm-body {
            display: flex;
            gap: 1rem;
            padding: 1.6rem 1.6rem 1.35rem;
            text-align: left;
        }
        .sweet-confirm-icon {
            display: inline-flex;
            width: 3rem;
            height: 3rem;
            flex: 0 0 auto;
            align-items: center;
            justify-content: center;
            border: 1px solid #fecdd3;
            border-radius: .85rem;
            background: #fff1f2;
            color: #e11d48;
        }
        .sweet-confirm-title {
            margin: 0;
            color: var(--slate-900);
            font-size: 1.15rem;
            font-weight: 800;
        }
        .sweet-confirm-copy {
            margin: .45rem 0 0;
            color: var(--slate-500);
            font-size: .9rem;
            line-height: 1.55;
        }
        .sweet-confirm-name {
            color: var(--slate-800);
            font-weight: 700;
            overflow-wrap: anywhere;
        }
        .sweet-confirm-actions {
            display: flex;
            justify-content: flex-end;
            gap: .75rem;
            border-top: 1px solid var(--slate-200);
            background: var(--slate-50);
            padding: 1rem 1.6rem;
        }
        .sweet-confirm-button {
            min-width: 7rem;
            border-radius: .65rem;
            padding: .7rem 1rem;
            font-size: .875rem;
            font-weight: 800;
            transition: background-color .18s ease, border-color .18s ease, box-shadow .18s ease, transform .18s ease;
        }
        .sweet-confirm-button:hover {
            transform: translateY(-1px);
        }
        .sweet-confirm-button.is-cancel {
            border: 1px solid var(--slate-300);
            background: #fff;
            color: var(--slate-700);
        }
        .sweet-confirm-button.is-cancel:hover {
            background: var(--slate-100);
            border-color: var(--slate-400);
        }
        .sweet-confirm-button.is-danger {
            border: 1px solid #be123c;
            background: #e11d48;
            color: #fff;
            box-shadow: 0 12px 24px rgba(225, 29, 72, .22);
        }
        .sweet-confirm-button.is-danger:hover {
            background: #be123c;
            box-shadow: 0 14px 28px rgba(190, 18, 60, .26);
        }
        @keyframes sweetPop {
            from { opacity: 0; transform: translateY(8px) scale(.96); }
            to { opacity: 1; transform: translateY(0) scale(1); }
        }
        @media (max-width: 520px) {
            .sweet-confirm-body {
                flex-direction: column;
                padding: 1.35rem;
                text-align: center;
            }
            .sweet-confirm-icon {
                margin: 0 auto;
            }
            .sweet-confirm-actions {
                flex-direction: column-reverse;
                padding: 1rem 1.35rem 1.35rem;
            }
            .sweet-confirm-button {
                width: 100%;
            }
        }
        .employee-profile-grid {
            display: grid;
            grid-template-columns: repeat(2, minmax(0, 1fr));
            gap: 1rem;
        }
        .employee-profile-detail {
            border-bottom: 1px solid #e2e8f0;
            padding-bottom: .75rem;
        }
        .employee-profile-detail-wide {
            grid-column: 1 / -1;
        }
        .employee-profile-detail span {
            display: block;
            color: #475569;
            font-size: .82rem;
            font-weight: 700;
        }
        .employee-profile-detail strong {
            display: block;
            color: #0f172a;
            font-size: .92rem;
            margin-top: .35rem;
            white-space: pre-line;
            word-break: break-word;
        }
        @media (max-width: 720px) {
            .employee-profile-grid { grid-template-columns: 1fr; }
        }
    </style>
</head>
<body class="admin-shell bg-white text-slate-800">
    <div class="flex min-h-screen">
        <aside id="admin-sidebar" class="app-sidebar hidden w-64 flex-col border-r border-slate-200 bg-white lg:flex">
            <div class="sidebar-brand border-b border-slate-200">
                <h1 class="sidebar-brand-logo">
                    <img src="assets/logo (1).png" alt="Roriri Software Solutions" class="brand-logo brand-logo-sidebar">
                </h1>
                <!-- <p class="mt-1 text-xs text-slate-500">Admin Dashboard</p> -->
            </div>

            <nav class="flex-1 space-y-1 p-4">
                <button data-view="dashboard" class="nav-button w-full rounded-lg px-4 py-3 text-left text-sm font-medium transition">
                    <span class="inline-flex items-center gap-3"><i data-lucide="layout-dashboard" class="h-5 w-5"></i>Dashboard</span>
                </button>
                <button data-view="employees" class="nav-button w-full rounded-lg px-4 py-3 text-left text-sm font-medium transition">
                    <span class="inline-flex items-center gap-3"><i data-lucide="users" class="h-5 w-5"></i>Employees</span>
                </button>
                <button data-view="leaderboard" class="nav-button w-full rounded-lg px-4 py-3 text-left text-sm font-medium transition">
                    <span class="inline-flex items-center gap-3"><i data-lucide="trophy" class="h-5 w-5"></i>Leaderboard</span>
                </button>
                <button data-view="projects" class="nav-button w-full rounded-lg px-4 py-3 text-left text-sm font-medium transition">
                    <span class="inline-flex items-center gap-3"><i data-lucide="briefcase-business" class="h-5 w-5"></i>Projects</span>
                </button>
                <button data-view="assign" class="nav-button w-full rounded-lg px-4 py-3 text-left text-sm font-medium transition">
                    <span class="inline-flex items-center gap-3"><i data-lucide="clipboard-check" class="h-5 w-5"></i>Project Assignment</span>
                </button>
                <button data-view="chat" class="nav-button w-full rounded-lg px-4 py-3 text-left text-sm font-medium transition">
                    <span class="inline-flex items-center gap-3"><i data-lucide="message-square" class="h-5 w-5"></i>Chat</span>
                </button>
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
                        <h2 id="page-title" class="text-xl font-bold text-slate-800">Dashboard</h2>
                        <p class="mt-0.5 text-sm text-slate-500">Welcome back, <?= e($adminDisplayName); ?></p>
                    </div>
                </div>
                <div class="flex items-center gap-3">
                    <button type="button" data-open-modal="profile-modal" aria-haspopup="dialog" aria-controls="profile-modal" class="admin-profile-trigger">
                        <?= profilePhotoMarkup($adminProfilePhoto, $adminInitials, 'admin-profile-avatar', $adminDisplayName); ?>
                        <span class="admin-profile-copy">
                            <span class="admin-profile-name"><?= e($adminDisplayName); ?></span>
                            <span class="admin-profile-role"><i data-lucide="shield-check" class="h-4 w-4"></i>Administrator</span>
                        </span>
                        <span class="admin-profile-cue"><i data-lucide="user-round-cog" class="h-4 w-4"></i></span>
                    </button>
                    <a href="logout.php" class="rounded-lg p-2 text-slate-600 transition hover:bg-slate-100">
                        <i data-lucide="log-out" class="h-5 w-5"></i>
                    </a>
                </div>
            </header>

            <nav class="mobile-view-nav" aria-label="Admin sections">
                <button data-view="dashboard" class="nav-button rounded-lg px-4 py-2 text-sm font-medium transition">
                    <span class="inline-flex items-center gap-2"><i data-lucide="layout-dashboard" class="h-4 w-4"></i>Dashboard</span>
                </button>
                <button data-view="employees" class="nav-button rounded-lg px-4 py-2 text-sm font-medium transition">
                    <span class="inline-flex items-center gap-2"><i data-lucide="users" class="h-4 w-4"></i>Employees</span>
                </button>
                <button data-view="leaderboard" class="nav-button rounded-lg px-4 py-2 text-sm font-medium transition">
                    <span class="inline-flex items-center gap-2"><i data-lucide="trophy" class="h-4 w-4"></i>Leaderboard</span>
                </button>
                <button data-view="projects" class="nav-button rounded-lg px-4 py-2 text-sm font-medium transition">
                    <span class="inline-flex items-center gap-2"><i data-lucide="briefcase-business" class="h-4 w-4"></i>Projects</span>
                </button>
                <button data-view="assign" class="nav-button rounded-lg px-4 py-2 text-sm font-medium transition">
                    <span class="inline-flex items-center gap-2"><i data-lucide="clipboard-check" class="h-4 w-4"></i>Assignment</span>
                </button>
                <button data-view="chat" class="nav-button rounded-lg px-4 py-2 text-sm font-medium transition">
                    <span class="inline-flex items-center gap-2"><i data-lucide="message-square" class="h-4 w-4"></i>Chat</span>
                </button>
                <a href="logout.php" class="mobile-logout-link">
                    <i data-lucide="log-out" class="h-4 w-4"></i>Logout
                </a>
            </nav>

            <main class="flex-1 bg-slate-50 p-4 sm:p-8">
                <?php if ($flash): ?>
                    <div class="mb-6 rounded-xl border px-4 py-3 text-sm <?= $flash['type'] === 'success' ? 'border-emerald-200 bg-emerald-50 text-emerald-800' : 'border-rose-200 bg-rose-50 text-rose-800'; ?>">
                        <?= e($flash['message']); ?>
                    </div>
                <?php endif; ?>

                <section id="dashboard-view" class="view-panel space-y-6">
                    <div class="dashboard-report-filter">
                        <nav class="dashboard-range-tabs" aria-label="Dashboard report range">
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
                                    $rangeUrl = 'admin_dashboard.php?' . http_build_query($rangeQuery);
                                ?>
                                <a href="<?= e($rangeUrl); ?>" class="dashboard-range-tab <?= $isActiveRange ? 'is-active' : ''; ?>" <?= $isActiveRange ? 'aria-current="page"' : ''; ?>>
                                    <i data-lucide="<?= e((string) $rangeOption['icon']); ?>" class="h-4 w-4"></i>
                                    <?= e((string) $rangeOption['label']); ?>
                                </a>
                            <?php endforeach; ?>
                        </nav>
                        <?php if ($dashboardRange === 'monthly'): ?>
                            <form method="GET" action="admin_dashboard.php" class="dashboard-month-form">
                                <input type="hidden" name="view" value="dashboard">
                                <input type="hidden" name="range" value="monthly">
                                <label for="dashboard-month">Month</label>
                                <input type="month" id="dashboard-month" name="month" value="<?= e($dashboardMonthValue); ?>" onchange="this.form.submit()">
                                <button type="submit">Apply</button>
                            </form>
                        <?php endif; ?>
                    </div>

                    <div class="grid gap-6 md:grid-cols-2 xl:grid-cols-4">
                        <article class="rounded-xl border border-slate-200 bg-white p-6 shadow-sm">
                            <div class="mb-4 inline-flex rounded-lg bg-indigo-50 p-3 text-indigo-600"><i data-lucide="indian-rupee" class="h-6 w-6"></i></div>
                            <h3 class="mb-1 text-sm font-medium text-slate-600"><?= e($dashboardMetricPrefix); ?> Project Value</h3>
                            <p class="text-3xl font-bold text-slate-800"><?= e(formatCurrency($stats['quotation'])); ?></p>
                        </article>
                        <article class="rounded-xl border border-slate-200 bg-white p-6 shadow-sm">
                            <div class="mb-4 inline-flex rounded-lg bg-blue-50 p-3 text-blue-600"><i data-lucide="users" class="h-6 w-6"></i></div>
                            <h3 class="mb-1 text-sm font-medium text-slate-600"><?= e($dashboardMetricPrefix); ?> Employees</h3>
                            <p class="text-3xl font-bold text-slate-800"><?= e((string) $stats['employees']); ?></p>
                        </article>
                        <article class="rounded-xl border border-slate-200 bg-white p-6 shadow-sm">
                            <div class="mb-4 dashboard-spinning-coin-wrap" aria-hidden="true">
                                <img src="assets/reward-coin.svg" alt="" class="dashboard-spinning-coin">
                            </div>
                            <h3 class="mb-1 text-sm font-medium text-slate-600"><?= e($dashboardMetricPrefix); ?> Coins</h3>
                            <p class="text-3xl font-bold text-slate-800"><?= e(formatCoinValue((float) $stats['coins'])); ?></p>
                        </article>
                        <article class="rounded-xl border border-slate-200 bg-white p-6 shadow-sm">
                            <div class="mb-4 inline-flex rounded-lg bg-violet-50 p-3 text-violet-600"><i data-lucide="folder-open" class="h-6 w-6"></i></div>
                            <h3 class="mb-1 text-sm font-medium text-slate-600"><?= e($dashboardMetricPrefix); ?> Projects</h3>
                            <p class="text-3xl font-bold text-slate-800"><?= e((string) $stats['projects']); ?></p>
                        </article>
                    </div>

                    <article class="rounded-xl border border-slate-200 bg-white p-6 shadow-sm">
                        <h3 class="mb-4 text-lg font-semibold text-slate-800"><?= e($dashboardActivityTitle); ?></h3>
                        <div class="space-y-3">
                            <?php if (!$recentActivity): ?>
                                <p class="text-sm text-slate-500"><?= e($dashboardRange === 'overview' ? 'No activity yet. Add your first employee or project to wake the dashboard up.' : 'No activity found for this report range.'); ?></p>
                            <?php endif; ?>
                            <?php foreach ($recentActivity as $activity): ?>
                                <div class="flex items-start gap-3 rounded-lg p-3 transition hover:bg-slate-50">
                                    <div class="mt-2 h-2 w-2 rounded-full bg-indigo-600"></div>
                                    <div class="flex-1">
                                        <p class="text-sm font-medium text-slate-800"><?= e($activity['action']); ?></p>
                                        <p class="mt-0.5 text-xs text-slate-500"><?= e($activity['detail']); ?></p>
                                    </div>
                                    <span class="text-xs text-slate-400"><?= e(timeAgo($activity['created_at'])); ?></span>
                                </div>
                            <?php endforeach; ?>
                        </div>
                    </article>
                </section>

                <section id="profile-view" class="view-panel">
                    <div class="profile-shell">
                        <article class="profile-hero border border-slate-200 bg-white shadow-sm">
                            <label for="admin-profile-photo-input" class="avatar-upload-label" title="Update profile picture" aria-label="Update profile picture">
                                <?= profilePhotoMarkup($adminProfilePhoto, $adminInitials, 'profile-avatar', $adminDisplayName); ?>
                                <span class="avatar-upload-cue" aria-hidden="true"><i data-lucide="camera" class="h-4 w-4"></i></span>
                            </label>
                            <div class="profile-main">
                                <p class="text-sm font-medium text-indigo-600">Admin Profile</p>
                                <h3 class="text-2xl font-bold text-slate-900"><?= e($adminDisplayName); ?></h3>
                                <p class="text-sm text-slate-500">@<?= e($adminUsername); ?> - Administrator</p>
                            </div>
                            <button type="button" data-open-modal="profile-modal" data-profile-open-mode="edit" class="profile-edit-button">
                                <i data-lucide="square-pen" class="h-4 w-4"></i>Edit Profile
                            </button>
                        </article>

                        <div class="profile-grid">
                            <article class="profile-card border border-slate-200 bg-white shadow-sm">
                                <div class="profile-card-header">
                                    <div>
                                        <h3 class="text-lg font-semibold text-slate-800">Personal Details</h3>
                                        <p class="mt-1 text-sm text-slate-500">Admin contact and account identity.</p>
                                    </div>
                                    <i data-lucide="id-card" class="h-5 w-5 text-indigo-600"></i>
                                </div>

                                <div class="profile-detail-list">
                                    <div class="profile-detail">
                                        <span>Full Name</span>
                                        <strong><?= e($adminProfile['full_name'] ?: 'Not added'); ?></strong>
                                    </div>
                                    <div class="profile-detail">
                                        <span>Username</span>
                                        <strong><?= e($adminUsername); ?></strong>
                                    </div>
                                    <div class="profile-detail">
                                        <span>Email</span>
                                        <strong><?= e($adminProfile['email'] ?: 'Not added'); ?></strong>
                                    </div>
                                    <div class="profile-detail">
                                        <span>Mobile</span>
                                        <strong><?= e($adminProfile['phone'] ?: 'Not added'); ?></strong>
                                    </div>
                                    <div class="profile-detail profile-detail-wide">
                                        <span>Address</span>
                                        <strong><?= e($adminProfile['address'] ?: 'Not added'); ?></strong>
                                    </div>
                                </div>
                            </article>

                            <article class="profile-card border border-slate-200 bg-white shadow-sm">
                                <div class="profile-card-header">
                                    <div>
                                        <h3 class="text-lg font-semibold text-slate-800">Account</h3>
                                        <p class="mt-1 text-sm text-slate-500">Login and profile activity.</p>
                                    </div>
                                    <i data-lucide="shield-check" class="h-5 w-5 text-emerald-600"></i>
                                </div>

                                <div class="profile-stat-list">
                                    <div class="profile-stat">
                                        <span>Role</span>
                                        <strong>Administrator</strong>
                                    </div>
                                    <div class="profile-stat">
                                        <span>Created</span>
                                        <strong><?= e($adminProfile['created_at'] ? date('Y-m-d h:i A', strtotime($adminProfile['created_at'])) : 'Not available'); ?></strong>
                                    </div>
                                    <div class="profile-stat">
                                        <span>Last Updated</span>
                                        <strong><?= e($adminProfile['updated_at'] ? date('Y-m-d h:i A', strtotime($adminProfile['updated_at'])) : 'Not updated yet'); ?></strong>
                                    </div>
                                </div>
                            </article>
                        </div>
                    </div>
                </section>

                <section id="employees-view" class="view-panel">
                    <article class="overflow-hidden rounded-xl border border-slate-200 bg-white shadow-sm">
                        <div class="flex flex-col gap-4 border-b border-slate-200 p-6 lg:flex-row lg:items-center lg:justify-between">
                            <div class="employee-filter-controls flex w-full flex-col gap-3 lg:flex-row">
                                <div class="employee-filter-search relative w-full">
                                    <i data-lucide="search" class="absolute left-3 top-1/2 h-4 w-4 -translate-y-1/2 text-slate-400"></i>
                                    <input id="employee-search" type="text" placeholder="Search employees..." class="w-full rounded-lg border border-slate-200 bg-slate-50 py-2.5 pl-10 pr-4 text-sm outline-none transition focus:border-indigo-500 focus:ring-2 focus:ring-indigo-500">
                                </div>
                                <select id="employee-status-filter" class="employee-activity-select w-full rounded-lg border border-slate-200 bg-white px-4 py-2.5 text-sm outline-none transition focus:border-indigo-500 focus:ring-2 focus:ring-indigo-500" aria-label="Filter employees by status">
                                    <option value="all">All</option>
                                    <option value="active" selected>Active</option>
                                    <option value="inactive">Inactive</option>
                                </select>
                            </div>
                            <div class="responsive-actions flex flex-wrap items-center gap-3">
                                <button onclick="window.print()" class="rounded-lg border border-slate-200 bg-slate-50 p-2.5 text-slate-600 transition hover:bg-slate-100"><i data-lucide="printer" class="h-4 w-4"></i></button>
                                <button type="button" data-export="employees" class="rounded-lg border border-slate-200 bg-slate-50 p-2.5 text-slate-600 transition hover:bg-slate-100"><i data-lucide="download" class="h-4 w-4"></i></button>
                                <button type="button" data-open-modal="employee-modal" class="inline-flex items-center gap-2 rounded-lg bg-indigo-600 px-4 py-2.5 text-sm font-medium text-white shadow-sm transition hover:bg-indigo-700">
                                    <i data-lucide="plus" class="h-4 w-4"></i>Add Employee
                                </button>
                            </div>
                        </div>

                        <div class="responsive-table-wrap overflow-x-auto">
                            <table id="employees-table" class="responsive-table w-full">
                                <thead class="border-b border-slate-200 bg-slate-50">
                                    <tr>
                                        <th class="px-6 py-4 text-left text-xs font-semibold uppercase tracking-wider text-slate-600">S.No</th>
                                        <th class="px-6 py-4 text-left text-xs font-semibold uppercase tracking-wider text-slate-600">Emp ID</th>
                                        <th class="px-6 py-4 text-left text-xs font-semibold uppercase tracking-wider text-slate-600">Name</th>
                                        <th class="px-6 py-4 text-left text-xs font-semibold uppercase tracking-wider text-slate-600">Phone No</th>
                                        <th class="px-6 py-4 text-left text-xs font-semibold uppercase tracking-wider text-slate-600">Email</th>
                                        <th class="px-6 py-4 text-left text-xs font-semibold uppercase tracking-wider text-slate-600">Password</th>
                                        <th class="px-6 py-4 text-left text-xs font-semibold uppercase tracking-wider text-slate-600">Emp Status</th>
                                        <th class="px-6 py-4 text-left text-xs font-semibold uppercase tracking-wider text-slate-600">COINS</th>
                                        <th class="px-6 py-4 text-left text-xs font-semibold uppercase tracking-wider text-slate-600">Action</th>
                                    </tr>
                                </thead>
                                    <tbody class="divide-y divide-slate-200">
                                        <?php if (!$employees): ?>
                                            <tr>
                                            <td colspan="9" class="px-6 py-10 text-center text-sm text-slate-500">No employees added yet.</td>
                                        </tr>
                                    <?php endif; ?>
                                    <?php foreach ($employees as $index => $employee): ?>
                                        <?php
                                            $displayPassword = trim((string) ($employee['plain_password'] ?? ''));
                                            $currentEmployeeStatus = (string) ($employee['employee_status'] ?? 'Employee');
                                            $statusBadgeClass = employeeStatusBadgeClass($currentEmployeeStatus);
                                            $employeeActivity = strtolower(trim($currentEmployeeStatus)) === 'inactive' ? 'inactive' : 'active';
                                        ?>
                                        <tr class="employee-row <?= $employeeActivity === 'inactive' ? 'hidden' : ''; ?> transition hover:bg-slate-50" data-employee-id="<?= e((string) $employee['id']); ?>" data-employee-activity="<?= e($employeeActivity); ?>">
                                            <td data-label="S.No" class="px-6 py-4 text-sm text-slate-600" data-employee-serial><?= e((string) ($index + 1)); ?></td>
                                            <td data-label="Emp ID" class="px-6 py-4 font-mono text-xs font-semibold text-slate-700"><?= e($employee['user_id']); ?></td>
                                            <td data-label="Name" class="table-primary-cell px-6 py-4">
                                                <div class="flex items-center gap-3">
                                                    <?= profilePhotoMarkup($employee['profile_photo'] ?? null, initials($employee['name']) ?: 'E', 'employee-table-avatar', (string) $employee['name']); ?>
                                                    <div>
                                                        <p class="text-sm font-medium text-slate-800"><?= e($employee['name']); ?></p>
                                                        <p class="text-xs text-slate-500"><?= e($employee['personal_email'] ?: 'Personal email not added'); ?></p>
                                                    </div>
                                                </div>
                                            </td>
                                            <td data-label="Phone No" class="px-6 py-4 text-sm text-slate-600"><?= e($employee['phone'] ?: 'Not added'); ?></td>
                                            <td data-label="Email" class="px-6 py-4 text-sm text-slate-600"><?= e($employee['email']); ?></td>
                                            <td data-label="Password" class="px-6 py-4 text-sm text-slate-600">
                                                <span class="font-mono text-xs text-emerald-700"><?= e($displayPassword !== '' ? $displayPassword : 'Not saved'); ?></span>
                                            </td>
                                            <td data-label="Emp Status" class="px-6 py-4 text-sm text-slate-600">
                                                <span class="employee-status-badge <?= e($statusBadgeClass); ?>">
                                                    <?= e(employeeStatusLabel($currentEmployeeStatus)); ?>
                                                </span>
                                            </td>
                                            <td data-label="Coins" class="px-6 py-4 text-sm text-slate-600">
                                                <span class="employee-coin-value" aria-label="<?= e(formatCoinValue((float) $employee['coins']) . ' coins'); ?>">
                                                    <img src="assets/reward-coin.svg" alt="" class="employee-coin-icon" aria-hidden="true">
                                                    <span><?= e(formatCoinValue((float) $employee['coins'])); ?></span>
                                                </span>
                                            </td>
                                            <td data-label="Action" class="table-actions-cell px-6 py-4">
                                                <div class="flex items-center gap-2">
                                                    <button type="button" data-employee-edit="<?= e((string) $employee['id']); ?>" class="employee-action-button text-indigo-600" title="Update employee" aria-label="Update employee">
                                                        <i data-lucide="square-pen" class="h-4 w-4"></i>
                                                    </button>
                                                    <a href="employeeDetails.php?id=<?= e((string) $employee['id']); ?>" class="employee-action-button text-slate-700" title="View employee" aria-label="View employee">
                                                        <i data-lucide="eye" class="h-4 w-4"></i>
                                                    </a>
                                                </div>
                                            </td>
                                        </tr>
                                    <?php endforeach; ?>
                                    <?php if ($employees): ?>
                                        <tr id="employee-filter-empty" class="hidden">
                                            <td colspan="9" class="px-6 py-10 text-center text-sm text-slate-500">No employees match this filter.</td>
                                        </tr>
                                    <?php endif; ?>
                                </tbody>
                            </table>
                        </div>
                    </article>
                </section>

                <section id="leaderboard-view" class="view-panel leaderboard-compact">
                    <article class="leaderboard-app-card">
                        <div class="leaderboard-app-header">
                            <div>
                                <p class="leaderboard-kicker">Leaderboard</p>
                                <h3><?= e($leaderboardMonth->format('F')); ?> <?= e((string) $leaderboardYear); ?></h3>
                            </div>
                            <form method="GET" class="leaderboard-filter-form">
                                <input type="hidden" name="view" value="leaderboard">
                                <input type="hidden" name="leaderboard_period" value="month">
                                <select name="leaderboard_month_number" class="leaderboard-month-select" aria-label="Leaderboard month" onchange="this.form.submit()">
                                    <?php for ($monthNumber = 1; $monthNumber <= 12; $monthNumber++): ?>
                                        <?php $leaderboardMonthOption = DateTimeImmutable::createFromFormat('!m', sprintf('%02d', $monthNumber)); ?>
                                        <option value="<?= e(sprintf('%02d', $monthNumber)); ?>" <?= $leaderboardMonth->format('m') === sprintf('%02d', $monthNumber) ? 'selected' : ''; ?>><?= e($leaderboardMonthOption ? $leaderboardMonthOption->format('F') : sprintf('%02d', $monthNumber)); ?></option>
                                    <?php endfor; ?>
                                </select>
                                <select name="leaderboard_year" class="leaderboard-month-select" aria-label="Leaderboard year" onchange="this.form.submit()">
                                    <?php foreach ($leaderboardYears as $leaderboardYearOption): ?>
                                        <option value="<?= e((string) $leaderboardYearOption); ?>" <?= (int) $leaderboardYear === (int) $leaderboardYearOption ? 'selected' : ''; ?>><?= e((string) $leaderboardYearOption); ?></option>
                                    <?php endforeach; ?>
                                </select>
                            </form>
                        </div>

                        <?php if (!$leaderboardEmployees): ?>
                            <div class="leaderboard-empty-state">No earnings for <?= e($leaderboardMonth->format('F')); ?> <?= e((string) $leaderboardYear); ?>.</div>
                        <?php else: ?>
                            <?php
                                $podiumByRank = [];
                                foreach ($topLeaderboardEmployees as $topEmployee) {
                                    $podiumByRank[(int) ($topEmployee['rank'] ?? 0)] = $topEmployee;
                                }
                                $podiumOrder = [2, 1, 3];
                            ?>
                            <div class="leaderboard-podium" aria-label="Top three rankers">
                                <?php foreach ($podiumOrder as $podiumRank): ?>
                                    <?php $podiumEmployee = $podiumByRank[$podiumRank] ?? null; ?>
                                    <?php if ($podiumEmployee): ?>
                                        <article class="leaderboard-podium-card rank-<?= e((string) $podiumRank); ?>">
                                            <?php if ($podiumRank === 1): ?>
                                                <i data-lucide="crown" class="leaderboard-crown"></i>
                                            <?php endif; ?>
                                            <div class="leaderboard-podium-avatar-wrap">
                                                <?= profilePhotoMarkup($podiumEmployee['profile_photo'] ?? null, initials((string) ($podiumEmployee['name'] ?? '')) ?: 'E', 'leaderboard-podium-avatar', (string) ($podiumEmployee['name'] ?? 'Employee')); ?>
                                                <span><?= e((string) $podiumRank); ?></span>
                                            </div>
                                            <h4><?= e((string) ($podiumEmployee['name'] ?? 'Employee')); ?></h4>
                                            <p><?= e(formatCoinValue((float) ($podiumEmployee['coins'] ?? 0))); ?></p>
                                            <small><?= e(employeeStatusLabel((string) ($podiumEmployee['employee_status'] ?? 'Employee'))); ?></small>
                                        </article>
                                    <?php endif; ?>
                                <?php endforeach; ?>
                            </div>

                            <?php $leaderboardListEmployees = array_slice($leaderboardEmployees, 3); ?>
                            <?php if ($leaderboardListEmployees): ?>
                            <div class="leaderboard-rank-list" aria-label="Leaderboard ranking list">
                                <?php foreach ($leaderboardListEmployees as $leaderboardEmployee): ?>
                                    <?php
                                        $rank = (int) ($leaderboardEmployee['rank'] ?? 0);
                                        $trendClass = $rank <= 3 ? 'is-up' : ($rank % 2 === 0 ? 'is-up' : 'is-down');
                                    ?>
                                    <article class="leaderboard-rank-item">
                                        <div class="leaderboard-rank-left">
                                            <span class="leaderboard-list-rank"><?= e((string) $rank); ?></span>
                                            <?= profilePhotoMarkup($leaderboardEmployee['profile_photo'] ?? null, initials((string) ($leaderboardEmployee['name'] ?? '')) ?: 'E', 'leaderboard-list-avatar', (string) ($leaderboardEmployee['name'] ?? 'Employee')); ?>
                                            <div>
                                                <h4><?= e((string) ($leaderboardEmployee['name'] ?? 'Employee')); ?></h4>
                                                <p><?= e(employeeStatusLabel((string) ($leaderboardEmployee['employee_status'] ?? 'Employee'))); ?></p>
                                            </div>
                                        </div>
                                        <div class="leaderboard-rank-score">
                                            <strong><?= e(formatCoinValue((float) ($leaderboardEmployee['coins'] ?? 0))); ?></strong>
                                            <span class="<?= e($trendClass); ?>"><i data-lucide="<?= $trendClass === 'is-up' ? 'arrow-up' : 'arrow-down'; ?>" class="h-3 w-3"></i></span>
                                        </div>
                                    </article>
                                <?php endforeach; ?>
                            </div>
                            <?php endif; ?>
                        <?php endif; ?>
                    </article>
                </section>

                <section id="projects-view" class="view-panel">
                    <article class="overflow-hidden rounded-xl border border-slate-200 bg-white shadow-sm">
                        <div class="flex flex-col gap-4 border-b border-slate-200 p-6 lg:flex-row lg:items-center lg:justify-between">
                            <div class="relative w-full max-w-md">
                                <i data-lucide="search" class="absolute left-3 top-1/2 h-4 w-4 -translate-y-1/2 text-slate-400"></i>
                                <input id="project-search" type="text" placeholder="Search projects..." class="w-full rounded-lg border border-slate-200 bg-slate-50 py-2.5 pl-10 pr-4 text-sm outline-none transition focus:border-indigo-500 focus:ring-2 focus:ring-indigo-500">
                            </div>
                            <div class="responsive-actions flex items-center gap-3">
                                <button type="button" data-export="projects" class="rounded-lg border border-slate-200 bg-slate-50 p-2.5 text-slate-600 transition hover:bg-slate-100"><i data-lucide="download" class="h-4 w-4"></i></button>
                                <button type="button" data-open-modal="project-modal" class="inline-flex items-center gap-2 rounded-lg bg-indigo-600 px-4 py-2.5 text-sm font-medium text-white shadow-sm transition hover:bg-indigo-700">
                                    <i data-lucide="plus" class="h-4 w-4"></i>Add Project
                                </button>
                            </div>
                        </div>

                        <div class="responsive-table-wrap overflow-x-auto">
                            <table id="projects-table" class="responsive-table w-full">
                                <thead class="border-b border-slate-200 bg-slate-50">
                                    <tr>
                                        <th class="px-6 py-4 text-left text-xs font-semibold uppercase tracking-wider text-slate-600">S.No</th>
                                        <th class="px-6 py-4 text-left text-xs font-semibold uppercase tracking-wider text-slate-600">Client Name</th>
                                        <th class="px-6 py-4 text-left text-xs font-semibold uppercase tracking-wider text-slate-600">Project Name</th>
                                        <th class="px-6 py-4 text-left text-xs font-semibold uppercase tracking-wider text-slate-600">Start Date</th>
                                        <th class="px-6 py-4 text-left text-xs font-semibold uppercase tracking-wider text-slate-600">Deadline</th>
                                        <th class="px-6 py-4 text-left text-xs font-semibold uppercase tracking-wider text-slate-600">Status</th>
                                        <th class="px-6 py-4 text-left text-xs font-semibold uppercase tracking-wider text-slate-600">Assign To</th>
                                        <th class="px-6 py-4 text-left text-xs font-semibold uppercase tracking-wider text-slate-600">Action</th>
                                    </tr>
                                </thead>
                                <tbody class="divide-y divide-slate-200">
                                    <?php foreach ($projects as $index => $project): ?>
                                        <?php $assignedTo = trim((string) ($project['assigned_to'] ?? '')); ?>
                                        <tr class="project-row transition hover:bg-slate-50" data-project-id="<?= e((string) $project['id']); ?>">
                                            <td data-label="S.No" class="px-6 py-4 text-sm text-slate-600"><?= e((string) ($index + 1)); ?></td>
                                            <td data-label="Client Name" class="px-6 py-4 text-sm font-medium text-slate-800"><?= e($project['client_name'] ?? '—'); ?></td>
                                            <td data-label="Project Name" class="table-primary-cell px-6 py-4">
                                                <div class="flex items-center gap-2">
                                                    <i data-lucide="folder-open" class="h-4 w-4 text-indigo-600"></i>
                                                    <span class="text-sm font-medium text-slate-800" data-project-name-display><?= e($project['project_name']); ?></span>
                                                </div>
                                            </td>
                                            <td data-label="Start Date" class="px-6 py-4 text-sm text-slate-600">
                                                <?= e($project['start_date'] ? date('Y-m-d h:i A', strtotime($project['start_date'])) : '—'); ?>
                                            </td>
                                            <td data-label="Deadline" class="px-6 py-4">
                                                <span class="rounded-full bg-emerald-50 px-3 py-1 text-xs font-medium text-emerald-700"><?= e($project['deadline'] ?? '—'); ?></span>
                                            </td>
                                            <td data-label="Status" class="px-6 py-4">
                                                <span class="project-status-badge <?= e(projectStatusClass($project['status'])); ?>"><?= e(projectStatusLabel($project['status'])); ?></span>
                                            </td>
                                            <td data-label="Assign To" class="px-6 py-4 text-sm text-slate-600"><?= e($assignedTo !== '' ? $assignedTo : 'NA'); ?></td>
                                            <td data-label="Action" class="table-actions-cell px-6 py-4">
                                                <div class="flex items-center gap-2">
                                                    <button type="button" data-project-view="<?= e((string) $project['id']); ?>" class="project-action-button text-slate-700" title="View project" aria-label="View project">
                                                        <i data-lucide="eye" class="h-4 w-4"></i>
                                                    </button>
                                                    <button type="button" data-project-edit="<?= e((string) $project['id']); ?>" class="project-action-button text-indigo-600" title="Edit project" aria-label="Edit project">
                                                        <i data-lucide="square-pen" class="h-4 w-4"></i>
                                                    </button>
                                                    <form method="POST" class="m-0" data-project-delete-form>
                                                        <input type="hidden" name="csrf_token" value="<?= e($_SESSION['csrf_token']); ?>">
                                                        <input type="hidden" name="action" value="delete_project">
                                                        <input type="hidden" name="project_id" value="<?= e((string) $project['id']); ?>">
                                                        <button type="submit" class="project-action-button text-rose-600" title="Delete project" aria-label="Delete project">
                                                            <i data-lucide="trash-2" class="h-4 w-4"></i>
                                                        </button>
                                                    </form>
                                                </div>
                                            </td>
                                        </tr>
                                    <?php endforeach; ?>
                                </tbody>
                            </table>
                        </div>
                    </article>
                </section>

                <section id="assign-view" class="view-panel space-y-6">
                    <div id="assign-list-panel" class="assignment-panel space-y-6">
                        <article class="overflow-hidden rounded-xl border border-slate-200 bg-white shadow-sm">
                            <div class="flex flex-col gap-4 border-b border-slate-200 p-6 lg:flex-row lg:items-center lg:justify-between">
                                <div>
                                    <h3 class="text-lg font-semibold text-slate-800">Projects Ready To Assign</h3>
                                    <p class="mt-1 text-sm text-slate-500">Only unassigned projects appear here.</p>
                                </div>
                                <button type="button" data-assign-mode="form" class="inline-flex items-center gap-2 rounded-lg bg-indigo-600 px-5 py-2.5 text-sm font-medium text-white shadow-sm transition hover:bg-indigo-700">
                                    <i data-lucide="clipboard-plus" class="h-4 w-4"></i>Assign Project
                                </button>
                            </div>

                            <div class="flex flex-col gap-4 border-b border-slate-200 p-6 lg:flex-row lg:items-center lg:justify-between">
                                <div class="flex flex-col gap-3 lg:flex-row">
                                    <div class="relative w-full max-w-md">
                                        <i data-lucide="search" class="absolute left-3 top-1/2 h-4 w-4 -translate-y-1/2 text-slate-400"></i>
                                        <input id="assign-project-search" type="text" placeholder="Search projects..." class="w-full rounded-lg border border-slate-200 bg-slate-50 py-2.5 pl-10 pr-4 text-sm outline-none transition focus:border-indigo-500 focus:ring-2 focus:ring-indigo-500">
                                    </div>
                                    <select id="assign-client-filter" class="w-full rounded-lg border border-slate-200 bg-white px-4 py-2.5 text-sm outline-none transition focus:border-indigo-500 focus:ring-2 focus:ring-indigo-500">
                                        <option value="">All clients</option>
                                        <?php foreach ($assignableClients as $client): ?>
                                            <option value="<?= e(strtolower($client)); ?>"><?= e($client); ?></option>
                                        <?php endforeach; ?>
                                    </select>
                                </div>
                                <div class="responsive-actions flex items-center gap-3">
                                    <button onclick="window.print()" class="rounded-lg border border-slate-200 bg-slate-50 p-2.5 text-slate-600 transition hover:bg-slate-100"><i data-lucide="printer" class="h-4 w-4"></i></button>
                                    <button type="button" data-export="assignable-projects" class="rounded-lg border border-slate-200 bg-slate-50 p-2.5 text-slate-600 transition hover:bg-slate-100"><i data-lucide="download" class="h-4 w-4"></i></button>
                                </div>
                            </div>

                            <div class="responsive-table-wrap overflow-x-auto">
                                <table id="assignable-projects-table" class="responsive-table w-full">
                                    <thead class="border-b border-slate-200 bg-slate-50">
                                        <tr>
                                            <th class="px-6 py-4 text-left text-xs font-semibold uppercase tracking-wider text-slate-600">S.No</th>
                                            <th class="px-6 py-4 text-left text-xs font-semibold uppercase tracking-wider text-slate-600">Client Name</th>
                                            <th class="px-6 py-4 text-left text-xs font-semibold uppercase tracking-wider text-slate-600">Project Name</th>
                                            <th class="px-6 py-4 text-left text-xs font-semibold uppercase tracking-wider text-slate-600">Mobile No</th>
                                            <th class="px-6 py-4 text-left text-xs font-semibold uppercase tracking-wider text-slate-600">Project Value</th>
                                            <th class="px-6 py-4 text-left text-xs font-semibold uppercase tracking-wider text-slate-600">Start Date</th>
                                            <th class="px-6 py-4 text-left text-xs font-semibold uppercase tracking-wider text-slate-600">Deadline</th>
                                        </tr>
                                    </thead>
                                    <tbody class="divide-y divide-slate-200">
                                        <?php foreach ($assignableProjects as $index => $project): ?>
                                            <tr class="assignable-project-row transition hover:bg-slate-50" data-client="<?= e(strtolower($project['client_name'] ?? '')); ?>">
                                                <td data-label="S.No" class="px-6 py-4 text-sm text-slate-600"><?= e((string) ($index + 1)); ?></td>
                                                <td data-label="Client Name" class="px-6 py-4 text-sm font-medium text-slate-800"><?= e($project['client_name'] ?? '—'); ?></td>
                                                <td data-label="Project Name" class="px-6 py-4 text-sm text-slate-600"><?= e($project['project_name']); ?></td>
                                                <td data-label="Mobile No" class="px-6 py-4 text-sm text-slate-600"><?= e($project['mobile_no'] ?? '—'); ?></td>
                                                <td data-label="Project Value" class="px-6 py-4 text-sm text-slate-600"><?= e(formatCurrency($project['quotation'])); ?></td>
                                                <td data-label="Start Date" class="px-6 py-4 text-sm text-slate-600"><?= e($project['start_date'] ? date('Y-m-d h:i A', strtotime($project['start_date'])) : '—'); ?></td>
                                                <td data-label="Deadline" class="px-6 py-4 text-sm text-slate-600"><?= e($project['deadline'] ?? '—'); ?></td>
                                            </tr>
                                        <?php endforeach; ?>
                                    </tbody>
                                </table>
                            </div>

                            <div class="flex items-center justify-between border-t border-slate-200 px-6 py-4">
                                <button id="assign-show-all" type="button" class="text-sm font-medium text-indigo-600 transition hover:text-indigo-600">Show all</button>
                                <p class="text-sm text-slate-500"><?= e((string) count($assignableProjects)); ?> project(s) available</p>
                            </div>
                        </article>

                        <article class="overflow-hidden rounded-xl border border-slate-200 bg-white shadow-sm">
                            <div class="flex flex-col gap-4 border-b border-slate-200 p-6 lg:flex-row lg:items-center lg:justify-between">
                                <div>
                                    <h3 class="text-lg font-semibold text-slate-800">Assigned Projects</h3>
                                    <p class="mt-1 text-sm text-slate-500">Employees stay locked until the status is Completed.</p>
                                </div>
                                <div class="responsive-actions flex items-center gap-3">
                                    <button onclick="window.print()" class="rounded-lg border border-slate-200 bg-slate-50 p-2.5 text-slate-600 transition hover:bg-slate-100"><i data-lucide="printer" class="h-4 w-4"></i></button>
                                    <button type="button" data-export="assigned-projects" class="rounded-lg border border-slate-200 bg-slate-50 p-2.5 text-slate-600 transition hover:bg-slate-100"><i data-lucide="download" class="h-4 w-4"></i></button>
                                </div>
                            </div>
                            <div class="responsive-table-wrap overflow-x-auto">
                                <table id="assigned-projects-table" class="responsive-table w-full">
                                    <thead class="border-b border-slate-200 bg-slate-50">
                                        <tr>
                                            <th class="px-6 py-4 text-left text-xs font-semibold uppercase tracking-wider text-slate-600">S.No</th>
                                            <th class="px-6 py-4 text-left text-xs font-semibold uppercase tracking-wider text-slate-600">Project</th>
                                            <th class="px-6 py-4 text-left text-xs font-semibold uppercase tracking-wider text-slate-600">Assigned To</th>
                                            <th class="px-6 py-4 text-left text-xs font-semibold uppercase tracking-wider text-slate-600">Start Date With Time</th>
                                            <th class="px-6 py-4 text-left text-xs font-semibold uppercase tracking-wider text-slate-600">Deadline</th>
                                            <th class="px-6 py-4 text-left text-xs font-semibold uppercase tracking-wider text-slate-600">Status</th>
                                            <th class="px-6 py-4 text-left text-xs font-semibold uppercase tracking-wider text-slate-600">Sprint</th>
                                            <th class="px-6 py-4 text-left text-xs font-semibold uppercase tracking-wider text-slate-600">Update Status</th>
                                        </tr>
                                    </thead>
                                    <tbody class="divide-y divide-slate-200">
                                        <?php foreach ($assignedProjects as $index => $assignment): ?>
                                            <?php $currentStatus = $assignment['status'] === 'assigned' ? 'ongoing' : $assignment['status']; ?>
                                            <tr class="transition hover:bg-slate-50">
                                                <td data-label="S.No" class="px-6 py-4 text-sm text-slate-600"><?= e((string) ($index + 1)); ?></td>
                                                <td data-label="Project" class="px-6 py-4 text-sm font-medium text-slate-800"><?= e($assignment['project_name']); ?></td>
                                                <td data-label="Assigned To" class="px-6 py-4 text-sm text-slate-600"><?= e($assignment['assigned_to'] ?: 'Configure in sprint'); ?></td>
                                                <td data-label="Start Date" class="px-6 py-4 text-sm text-slate-600"><?= e($assignment['assigned_date'] ? date('Y-m-d h:i A', strtotime($assignment['assigned_date'])) : '—'); ?></td>
                                                <td data-label="Deadline" class="px-6 py-4 text-sm text-slate-600"><?= e($assignment['deadline'] ?? '—'); ?></td>
                                                <td data-label="Status" class="px-6 py-4">
                                                    <span class="project-status-badge <?= e(projectStatusClass($currentStatus)); ?>"><?= e(projectStatusLabel($currentStatus)); ?></span>
                                                </td>
                                                <td data-label="Sprint" class="table-actions-cell px-6 py-4">
                                                    <div class="assignment-sprint-actions">
                                                        <a href="sprint_config.php?project_id=<?= e((string) $assignment['id']); ?>&mode=edit" class="assignment-sprint-button is-icon-only" title="Edit sprint" aria-label="Edit sprint">
                                                            <i data-lucide="square-pen" class="h-4 w-4"></i>
                                                        </a>
                                                        <?php if ((int) ($assignment['has_sprint_config'] ?? 0) === 1): ?>
                                                            <a href="sprint_config.php?project_id=<?= e((string) $assignment['id']); ?>&mode=view" class="assignment-sprint-button is-secondary is-icon-only" title="View sprint" aria-label="View sprint">
                                                                <i data-lucide="eye" class="h-4 w-4"></i>
                                                            </a>
                                                        <?php else: ?>
                                                            <span class="assignment-sprint-button is-secondary is-disabled is-icon-only" title="Sprint view unavailable" aria-label="Sprint view unavailable">
                                                                <i data-lucide="eye" class="h-4 w-4"></i>
                                                            </span>
                                                        <?php endif; ?>
                                                    </div>
                                                </td>
                                                <td data-label="Update Status" class="table-actions-cell px-6 py-4">
                                                    <form method="POST" class="assignment-status-form">
                                                        <input type="hidden" name="csrf_token" value="<?= e($_SESSION['csrf_token']); ?>">
                                                        <input type="hidden" name="action" value="update_project_status">
                                                        <input type="hidden" name="project_id" value="<?= e((string) $assignment['id']); ?>">
                                                        <select name="status" class="assignment-status-select">
                                                            <?php foreach (projectEditableStatusOptions() as $statusValue => $statusLabel): ?>
                                                                <option value="<?= e($statusValue); ?>" <?= $currentStatus === $statusValue ? 'selected' : ''; ?>><?= e($statusLabel); ?></option>
                                                            <?php endforeach; ?>
                                                        </select>
                                                        <button class="assignment-status-button">Update</button>
                                                    </form>
                                                </td>
                                            </tr>
                                        <?php endforeach; ?>
                                    </tbody>
                                </table>
                            </div>
                        </article>
                    </div>

                    <div id="assign-form-panel" class="assignment-panel hidden space-y-6">
                        <button type="button" data-assign-mode="list" class="inline-flex items-center gap-2 rounded-lg border border-slate-200 bg-white px-4 py-2 text-sm font-medium text-slate-700 transition hover:bg-slate-50" aria-label="Previous page" title="Previous page">
                            <span aria-hidden="true" class="text-lg leading-none">&larr;</span>
                        </button>

                        <article class="rounded-xl border border-slate-200 bg-white p-6 shadow-sm">
                            <div class="mb-6 flex items-center gap-3">
                                <span class="assignment-heading-icon"><i data-lucide="clipboard-check" class="h-5 w-5"></i></span>
                                <div>
                                    <h3 class="text-xl font-semibold text-slate-800">New Assignment</h3>
                                    <p class="mt-1 text-sm text-slate-500">Assign a project schedule first, then choose employees inside sprint levels.</p>
                                </div>
                            </div>

                            <form id="assignment-form" method="POST" class="space-y-6">
                                <input type="hidden" name="csrf_token" value="<?= e($_SESSION['csrf_token']); ?>">
                                <input type="hidden" name="action" value="assign_project">

                                <div class="grid gap-6 lg:grid-cols-2">
                                    <div>
                                        <label class="mb-2 block text-sm font-medium text-slate-700">Select Project *</label>
                                        <select id="assignment-project-select" name="project_id" required class="w-full rounded-lg border border-slate-200 bg-white px-4 py-2.5 text-sm outline-none transition focus:border-indigo-500 focus:ring-2 focus:ring-indigo-500">
                                            <option value="">Choose a project...</option>
                                            <?php foreach ($availableProjects as $project): ?>
                                                <option value="<?= e((string) $project['id']); ?>"><?= e($project['project_name']); ?> - <?= e($project['client_name'] ?? '—'); ?></option>
                                            <?php endforeach; ?>
                                        </select>
                                        <p class="mt-1 text-xs text-slate-500"><?= e((string) count($availableProjects)); ?> project(s) available for assignment.</p>
                                    </div>

                                    <div>
                                        <label class="mb-2 block text-sm font-medium text-slate-700">Start Date &amp; Time *</label>
                                        <div class="grid gap-4 md:grid-cols-2">
                                            <input id="assignment-start-date" type="date" name="assigned_date" required class="w-full rounded-lg border border-slate-200 bg-white px-4 py-2.5 text-sm outline-none transition focus:border-indigo-500 focus:ring-2 focus:ring-indigo-500">
                                            <input id="assignment-start-time" type="time" name="assigned_time" required class="w-full rounded-lg border border-slate-200 bg-white px-4 py-2.5 text-sm outline-none transition focus:border-indigo-500 focus:ring-2 focus:ring-indigo-500">
                                        </div>
                                    </div>

                                    <div>
                                        <label class="mb-2 block text-sm font-medium text-slate-700">Deadline *</label>
                                        <input id="assignment-deadline" type="date" name="deadline" required class="w-full rounded-lg border border-slate-200 bg-white px-4 py-2.5 text-sm outline-none transition focus:border-indigo-500 focus:ring-2 focus:ring-indigo-500">
                                    </div>

                                    <div>
                                        <p class="text-sm text-slate-500">Employees will be assigned later from the sprint configuration.</p>
                                    </div>
                                </div>

                                <div class="flex justify-end">
                                    <button class="inline-flex items-center gap-2 rounded-lg bg-indigo-600 px-6 py-2.5 text-sm font-medium text-white shadow-sm transition hover:bg-indigo-700">
                                        <i data-lucide="save" class="h-4 w-4"></i>Save Assignment
                                    </button>
                                </div>
                            </form>
                        </article>

                        <article class="overflow-hidden rounded-xl border border-slate-200 bg-white shadow-sm">
                            <div class="assignment-preview-header border-b border-slate-200 p-6">
                                <div>
                                    <h3 class="text-lg font-semibold text-slate-800">Assignment Preview</h3>
                                    <p id="assignment-preview-copy" class="mt-1 text-sm text-slate-500">Select a project and schedule to see the preview.</p>
                                </div>
                            </div>
                            <div class="responsive-table-wrap overflow-x-auto">
                                <table class="responsive-table w-full">
                                    <thead class="border-b border-slate-200 bg-slate-50">
                                        <tr>
                                            <th class="px-6 py-4 text-left text-xs font-semibold uppercase tracking-wider text-slate-600">Status</th>
                                            <th class="px-6 py-4 text-left text-xs font-semibold uppercase tracking-wider text-slate-600">Project</th>
                                            <th class="px-6 py-4 text-left text-xs font-semibold uppercase tracking-wider text-slate-600">Start Date &amp; Time</th>
                                            <th class="px-6 py-4 text-left text-xs font-semibold uppercase tracking-wider text-slate-600">Deadline</th>
                                            <th class="px-6 py-4 text-left text-xs font-semibold uppercase tracking-wider text-slate-600">Sprint</th>
                                        </tr>
                                    </thead>
                                    <tbody class="divide-y divide-slate-200">
                                        <tr id="assignment-preview-row" class="assignment-preview-row hidden">
                                            <td data-label="Status" class="px-6 py-4"><span id="assignment-preview-status" class="assignment-preview-status">In progress</span></td>
                                            <td data-label="Project" id="assignment-preview-project" class="px-6 py-4 text-sm font-medium text-slate-800">—</td>
                                            <td data-label="Start Date" id="assignment-preview-start" class="px-6 py-4 text-sm text-slate-600">—</td>
                                            <td data-label="Deadline" id="assignment-preview-deadline" class="px-6 py-4 text-sm text-slate-600">—</td>
                                            <td data-label="Sprint" class="table-actions-cell px-6 py-4">
                                                <a id="assignment-preview-sprint" href="#" class="assignment-sprint-button is-icon-only is-disabled" aria-disabled="true" title="Configure sprint" aria-label="Configure sprint">
                                                    <i data-lucide="square-pen" class="h-4 w-4"></i>
                                                </a>
                                            </td>
                                        </tr>
                                        <tr id="assignment-preview-empty">
                                            <td colspan="5" class="px-6 py-8 text-center text-sm text-slate-500">No assignment in progress.</td>
                                        </tr>
                                    </tbody>
                                </table>
                            </div>
                        </article>
                    </div>
                </section>

                <section id="chat-view" class="view-panel space-y-6">
                    <article class="admin-chat-page-panel">
                        <iframe src="<?= e($pinnedChatSrc); ?>" title="Team chat" loading="lazy"></iframe>
                    </article>
                    <div class="hidden">
                    <article class="grid min-h-[680px] overflow-hidden rounded-xl border border-slate-800 bg-slate-950 shadow-xl lg:grid-cols-[21rem_minmax(0,1fr)]">
                        <aside class="border-r border-slate-800 bg-slate-950">
                            <div class="flex items-center justify-between border-b border-slate-800 p-4">
                                <div class="flex min-w-0 items-center gap-3">
                                    <?= profilePhotoMarkup($adminProfilePhoto, $adminInitials, 'admin-profile-avatar', $adminDisplayName); ?>
                                    <strong class="truncate text-sm text-white"><?= e($adminDisplayName); ?></strong>
                                </div>
                                <button type="button" data-open-chat-start class="rounded-lg p-2 text-slate-300 transition hover:bg-slate-800" title="Start chat">
                                    <i data-lucide="plus" class="h-5 w-5"></i>
                                </button>
                            </div>
                            <div class="p-4">
                                <label class="flex items-center gap-3 rounded-lg border border-slate-800 bg-slate-950 px-3 py-3 text-slate-300">
                                    <i data-lucide="search" class="h-4 w-4 text-sky-300"></i>
                                    <input type="search" data-chat-search placeholder="Search chats" class="w-full bg-transparent text-sm outline-none placeholder:text-slate-400">
                                </label>
                            </div>
                            <div class="px-4 pb-2 text-xs font-bold uppercase tracking-wider text-slate-400">Recent chats</div>
                            <div class="max-h-[520px] overflow-y-auto px-3 pb-4">
                                <?php foreach ($assignedProjects as $project): ?>
                                    <?php $last = $projectChatLast[(int) $project['id']] ?? null; ?>
                                    <a data-chat-row href="admin_dashboard.php?view=chat&project_id=<?= e((string) $project['id']); ?>" class="flex gap-3 rounded-lg px-3 py-3 transition <?= $chatType === 'group' && (int) $project['id'] === $chatProjectId ? 'bg-slate-800' : 'hover:bg-slate-900'; ?>">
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
                                <?php foreach ($employees as $employee): ?>
                                    <?php $last = $personalChatLast[(int) $employee['id']] ?? null; ?>
                                    <a data-chat-row href="admin_dashboard.php?view=chat&chat_type=personal&employee_id=<?= e((string) $employee['id']); ?>" class="flex gap-3 rounded-lg px-3 py-3 transition <?= $chatType === 'personal' && (int) $employee['id'] === $chatEmployeeId ? 'bg-slate-800' : 'hover:bg-slate-900'; ?>">
                                        <?= profilePhotoMarkup($employee['profile_photo'] ?? null, initials((string) $employee['name']) ?: 'E', 'employee-table-avatar', (string) $employee['name']); ?>
                                        <span class="min-w-0 flex-1">
                                            <span class="flex items-center justify-between gap-3">
                                                <strong class="truncate text-sm text-white"><?= e((string) $employee['name']); ?></strong>
                                                <small class="text-xs text-slate-400"><?= $last ? e(date('D', strtotime((string) $last['created_at']))) : ''; ?></small>
                                            </span>
                                            <span class="block truncate text-xs text-slate-400"><?= e($last['message'] ?? ($employee['user_id'] ?? 'Open chat')); ?></span>
                                        </span>
                                    </a>
                                <?php endforeach; ?>
                            </div>
                        </aside>

                        <div class="flex min-h-[680px] flex-col bg-slate-950">
                            <header class="flex items-center justify-between border-b border-slate-800 px-4 py-3">
                                <div class="flex min-w-0 items-center gap-3">
                                    <a href="admin_dashboard.php?view=chat" class="rounded-lg p-2 text-slate-300 hover:bg-slate-800 lg:hidden"><i data-lucide="arrow-left" class="h-5 w-5"></i></a>
                                    <div class="min-w-0">
                                        <h3 class="truncate text-base font-bold text-white"><?= e($chatType === 'group' ? (string) ($selectedChatProject['project_name'] ?? 'Project group') : (string) ($selectedChatEmployee['name'] ?? 'Employee chat')); ?></h3>
                                        <p class="text-xs text-slate-400"><?= $chatType === 'group' ? 'Project group' : 'Personal chat'; ?></p>
                                    </div>
                                </div>
                                <div class="flex items-center gap-2">
                                    <?php if ($chatType === 'group' && $chatProjectId > 0): ?>
                                        <form method="POST" onsubmit="return confirm('Clear this project chat?');">
                                            <input type="hidden" name="csrf_token" value="<?= e($_SESSION['csrf_token']); ?>">
                                            <input type="hidden" name="action" value="clear_project_chat">
                                            <input type="hidden" name="project_id" value="<?= e((string) $chatProjectId); ?>">
                                            <button type="submit" class="rounded-lg border border-slate-700 p-2 text-slate-300 hover:bg-slate-800" title="Clear chat"><i data-lucide="trash-2" class="h-5 w-5"></i></button>
                                        </form>
                                        <button type="button" data-open-group-info class="rounded-lg border border-slate-700 p-2 text-slate-300 hover:bg-slate-800" title="Group info"><i data-lucide="users" class="h-5 w-5"></i></button>
                                    <?php elseif ($chatEmployeeId > 0): ?>
                                        <form method="POST" onsubmit="return confirm('Clear this personal chat?');">
                                            <input type="hidden" name="csrf_token" value="<?= e($_SESSION['csrf_token']); ?>">
                                            <input type="hidden" name="action" value="clear_personal_chat">
                                            <input type="hidden" name="employee_id" value="<?= e((string) $chatEmployeeId); ?>">
                                            <button type="submit" class="rounded-lg border border-slate-700 p-2 text-slate-300 hover:bg-slate-800" title="Clear chat"><i data-lucide="trash-2" class="h-5 w-5"></i></button>
                                        </form>
                                    <?php endif; ?>
                                </div>
                            </header>

                            <div class="flex-1 space-y-3 overflow-y-auto bg-slate-950 p-4">
                                <?php if (!$chatMessages): ?>
                                    <p class="mx-auto mt-4 max-w-sm rounded-lg bg-slate-900 px-4 py-3 text-center text-sm text-slate-400">No messages yet.</p>
                                <?php else: ?>
                                    <?php foreach ($chatMessages as $message): ?>
                                        <?php $isOwnMessage = (int) $message['sender_id'] === $adminId; ?>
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

                            <?php if (($chatType === 'group' && $chatProjectId > 0) || ($chatType === 'personal' && $chatEmployeeId > 0)): ?>
                                <form method="POST" class="flex items-end gap-2 border-t border-slate-800 bg-slate-950 p-3">
                                    <input type="hidden" name="csrf_token" value="<?= e($_SESSION['csrf_token']); ?>">
                                    <?php if ($chatType === 'group'): ?>
                                        <input type="hidden" name="action" value="send_project_chat">
                                        <input type="hidden" name="project_id" value="<?= e((string) $chatProjectId); ?>">
                                    <?php else: ?>
                                        <input type="hidden" name="action" value="send_personal_chat">
                                        <input type="hidden" name="employee_id" value="<?= e((string) $chatEmployeeId); ?>">
                                    <?php endif; ?>
                                    <button type="button" class="rounded-lg border border-slate-700 p-3 text-slate-300"><i data-lucide="mic" class="h-5 w-5"></i></button>
                                    <button type="button" class="rounded-lg border border-slate-700 p-3 text-slate-300"><i data-lucide="paperclip" class="h-5 w-5"></i></button>
                                    <textarea name="message" rows="1" maxlength="1000" required placeholder="Message" class="min-h-[3rem] flex-1 resize-none rounded-2xl border border-slate-800 bg-slate-800 px-4 py-3 text-sm text-white outline-none placeholder:text-slate-400 focus:border-sky-500"></textarea>
                                    <button type="submit" class="rounded-lg bg-sky-500 p-3 text-white transition hover:bg-sky-600"><i data-lucide="send" class="h-5 w-5"></i></button>
                                </form>
                            <?php endif; ?>
                        </div>
                    </article>

                    <div data-chat-start-modal class="fixed inset-0 z-50 hidden items-center justify-center bg-slate-950/80 p-4 backdrop-blur-sm">
                        <div class="w-full max-w-md overflow-hidden rounded-xl border border-slate-800 bg-slate-950 shadow-2xl">
                            <div class="flex items-center justify-between border-b border-slate-800 p-4">
                                <div>
                                    <h3 class="font-bold text-white">Start Chat</h3>
                                    <p class="mt-1 text-sm text-slate-400">Choose an employee for a personal chat.</p>
                                </div>
                                <button type="button" data-close-chat-start class="rounded-lg border border-slate-700 p-2 text-slate-300 hover:bg-slate-800"><i data-lucide="x" class="h-5 w-5"></i></button>
                            </div>
                            <div class="p-4">
                                <label class="mb-4 flex items-center gap-3 rounded-lg border border-slate-800 bg-slate-950 px-3 py-3 text-slate-300">
                                    <i data-lucide="search" class="h-4 w-4 text-sky-300"></i>
                                    <input type="search" data-employee-chat-search placeholder="Search employees" class="w-full bg-transparent text-sm outline-none placeholder:text-slate-400">
                                </label>
                                <div class="max-h-80 overflow-y-auto">
                                    <?php foreach ($employees as $employee): ?>
                                        <a data-employee-chat-row href="admin_dashboard.php?view=chat&chat_type=personal&employee_id=<?= e((string) $employee['id']); ?>" class="flex items-center gap-3 rounded-lg px-3 py-3 hover:bg-slate-900">
                                            <?= profilePhotoMarkup($employee['profile_photo'] ?? null, initials((string) $employee['name']) ?: 'E', 'employee-table-avatar', (string) $employee['name']); ?>
                                            <span>
                                                <strong class="block text-sm text-white"><?= e((string) $employee['name']); ?></strong>
                                                <small class="text-slate-400"><?= e($personalChatLast[(int) $employee['id']]['message'] ?? ($employee['user_id'] ?? 'Open chat')); ?></small>
                                            </span>
                                        </a>
                                    <?php endforeach; ?>
                                </div>
                            </div>
                        </div>
                    </div>
                    <div data-group-info-modal class="fixed inset-0 z-50 hidden items-center justify-center bg-slate-950/80 p-4 backdrop-blur-sm">
                        <div class="w-full max-w-md overflow-hidden rounded-xl border border-slate-800 bg-slate-950 shadow-2xl">
                            <div class="flex items-center justify-between border-b border-slate-800 p-4">
                                <div>
                                    <h3 class="font-bold text-white">Group info</h3>
                                    <p class="mt-1 text-sm text-slate-400"><?= e((string) ($selectedChatProject['project_name'] ?? 'Project group')); ?> - <?= e((string) (count($chatGroupMembers) + 1)); ?> members</p>
                                </div>
                                <button type="button" data-close-group-info class="rounded-lg border border-slate-700 p-2 text-slate-300 hover:bg-slate-800"><i data-lucide="x" class="h-5 w-5"></i></button>
                            </div>
                            <div class="divide-y divide-slate-800">
                                <div class="flex items-center gap-3 p-4">
                                    <?= profilePhotoMarkup($adminProfilePhoto, $adminInitials, 'employee-table-avatar', $adminDisplayName); ?>
                                    <span>
                                        <strong class="block text-sm text-white"><?= e($adminDisplayName); ?></strong>
                                        <small class="text-slate-400">Project admin</small>
                                    </span>
                                </div>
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
                    </div>
                </section>
            </main>
        </div>
    </div>

    <form id="admin-photo-upload-form" method="POST" enctype="multipart/form-data" action="admin_dashboard.php?view=<?= e($activeView); ?>" class="m-0">
        <input type="hidden" name="csrf_token" value="<?= e($_SESSION['csrf_token']); ?>">
        <input type="hidden" name="action" value="update_admin_profile_photo">
        <input id="admin-profile-photo-input" type="file" name="profile_photo" accept="image/png,image/jpeg,image/webp" required class="avatar-upload-input" data-auto-submit-photo>
    </form>

    <div id="profile-modal" class="fixed inset-0 z-50 hidden items-center justify-center bg-slate-900/50 p-4 backdrop-blur-sm">
        <div class="modal-card profile-modal-card w-full max-w-3xl overflow-hidden rounded-2xl bg-white shadow-2xl">
            <div class="modal-header profile-modal-header flex items-center justify-between border-b border-slate-200 px-6 py-5">
                <div class="profile-modal-title">
                    <label for="admin-profile-photo-input" class="avatar-upload-label" title="Update profile picture" aria-label="Update profile picture">
                        <?= profilePhotoMarkup($adminProfilePhoto, $adminInitials, 'profile-modal-avatar', $adminDisplayName); ?>
                        <span class="avatar-upload-cue" aria-hidden="true"><i data-lucide="camera" class="h-4 w-4"></i></span>
                    </label>
                    <div>
                        <p class="profile-modal-eyebrow">Admin Account</p>
                        <h3 data-profile-modal-title class="text-xl font-bold text-slate-800">Admin Details</h3>
                        <p data-profile-modal-subtitle class="mt-1 text-sm text-slate-500">View admin contact and account details.</p>
                    </div>
                </div>
                <button type="button" data-close-modal="profile-modal" class="rounded-lg p-2 text-slate-600 transition hover:bg-slate-100"><i data-lucide="x" class="h-5 w-5"></i></button>
            </div>
            <form method="POST" class="modal-form" enctype="multipart/form-data">
                <input type="hidden" name="csrf_token" value="<?= e($_SESSION['csrf_token']); ?>">
                <input type="hidden" name="action" value="update_admin_profile">
                <div class="modal-body profile-modal-body overflow-y-auto p-6">
                    <section data-profile-details-panel class="profile-details-panel">
                        <div class="profile-summary-hero">
                            <div>
                                <p class="profile-summary-kicker">Signed in as</p>
                                <h4><?= e($adminDisplayName); ?></h4>
                                <p>@<?= e($adminUsername); ?> - Administrator</p>
                            </div>
                            <button type="button" data-profile-edit class="profile-summary-edit">
                                <i data-lucide="square-pen" class="h-4 w-4"></i>Edit
                            </button>
                        </div>

                        <div class="profile-details-grid">
                            <div class="profile-info-tile">
                                <span>Full Name</span>
                                <strong><?= e($adminProfile['full_name'] ?: 'Not added'); ?></strong>
                            </div>
                            <div class="profile-info-tile">
                                <span>Username</span>
                                <strong><?= e($adminUsername); ?></strong>
                            </div>
                            <div class="profile-info-tile">
                                <span>Email Address</span>
                                <strong><?= e($adminProfile['email'] ?: 'Not added'); ?></strong>
                            </div>
                            <div class="profile-info-tile">
                                <span>Mobile Number</span>
                                <strong><?= e($adminProfile['phone'] ?: 'Not added'); ?></strong>
                            </div>
                            <div class="profile-info-tile profile-info-tile-wide">
                                <span>Address</span>
                                <strong><?= e($adminProfile['address'] ?: 'Not added'); ?></strong>
                            </div>
                            <div class="profile-info-tile">
                                <span>Role</span>
                                <strong>Administrator</strong>
                            </div>
                            <div class="profile-info-tile">
                                <span>Created</span>
                                <strong><?= e($adminProfile['created_at'] ? date('Y-m-d h:i A', strtotime($adminProfile['created_at'])) : 'Not available'); ?></strong>
                            </div>
                            <div class="profile-info-tile">
                                <span>Last Updated</span>
                                <strong><?= e($adminProfile['updated_at'] ? date('Y-m-d h:i A', strtotime($adminProfile['updated_at'])) : 'Not updated yet'); ?></strong>
                            </div>
                        </div>
                    </section>

                    <section data-profile-edit-panel class="profile-edit-panel hidden space-y-4">
                        <div class="profile-photo-field">
                            <label class="mb-2 block text-sm font-medium text-slate-700">Profile Picture</label>
                            <div class="profile-photo-row">
                                <label for="admin-profile-photo-input" class="avatar-upload-label" title="Update profile picture" aria-label="Update profile picture">
                                    <?= profilePhotoMarkup($adminProfilePhoto, $adminInitials, 'profile-photo-preview', $adminDisplayName); ?>
                                    <span class="avatar-upload-cue" aria-hidden="true"><i data-lucide="camera" class="h-4 w-4"></i></span>
                                </label>
                                <div class="profile-photo-input">
                                    <p class="mt-1 text-xs text-slate-500">JPG, PNG, or WEBP. Max 2 MB.</p>
                                </div>
                            </div>
                        </div>
                        <div class="grid gap-4 md:grid-cols-2">
                            <div>
                                <label class="mb-2 block text-sm font-medium text-slate-700">Full Name</label>
                                <input type="text" name="full_name" data-name-field minlength="2" maxlength="100" value="<?= e($adminProfile['full_name'] ?? ''); ?>" placeholder="Enter admin full name" title="Use letters, spaces, dots, apostrophes, or hyphens only." class="w-full rounded-lg border border-slate-200 px-4 py-2.5 text-sm outline-none transition focus:border-indigo-500 focus:ring-2 focus:ring-indigo-500">
                            </div>
                            <div>
                                <label class="mb-2 block text-sm font-medium text-slate-700">Username *</label>
                                <input type="text" name="username" required minlength="3" maxlength="50" pattern="[A-Za-z][A-Za-z0-9._-]{2,49}" value="<?= e($adminUsername); ?>" placeholder="admin" title="Start with a letter. Use letters, numbers, dots, underscores, or hyphens." class="w-full rounded-lg border border-slate-200 px-4 py-2.5 text-sm outline-none transition focus:border-indigo-500 focus:ring-2 focus:ring-indigo-500">
                            </div>
                        </div>

                        <div class="grid gap-4 md:grid-cols-2">
                            <div>
                                <label class="mb-2 block text-sm font-medium text-slate-700">Email Address</label>
                                <input type="email" name="email" maxlength="120" autocomplete="email" value="<?= e($adminProfile['email'] ?? ''); ?>" placeholder="admin@example.com" class="w-full rounded-lg border border-slate-200 px-4 py-2.5 text-sm outline-none transition focus:border-indigo-500 focus:ring-2 focus:ring-indigo-500">
                            </div>
                            <div>
                                <label class="mb-2 block text-sm font-medium text-slate-700">Mobile Number</label>
                                <input type="tel" name="phone" data-mobile-field inputmode="numeric" autocomplete="tel" minlength="10" maxlength="10" pattern="[6-9][0-9]{9}" value="<?= e($adminProfile['phone'] ?? ''); ?>" placeholder="9876543210" title="Enter a valid 10-digit Indian mobile number starting with 6, 7, 8, or 9." class="w-full rounded-lg border border-slate-200 px-4 py-2.5 text-sm outline-none transition focus:border-indigo-500 focus:ring-2 focus:ring-indigo-500">
                            </div>
                        </div>

                        <div>
                            <label class="mb-2 block text-sm font-medium text-slate-700">Address</label>
                            <textarea name="address" rows="3" placeholder="Enter admin address" class="w-full resize-none rounded-lg border border-slate-200 px-4 py-2.5 text-sm outline-none transition focus:border-indigo-500 focus:ring-2 focus:ring-indigo-500"><?= e($adminProfile['address'] ?? ''); ?></textarea>
                        </div>

                        <div class="profile-password-box">
                            <div>
                                <h4 class="text-sm font-semibold text-slate-800">Password</h4>
                                <p class="mt-1 text-xs text-slate-500">Leave both fields empty if you do not want to change the password.</p>
                            </div>
                            <div class="grid gap-4 md:grid-cols-2">
                                <div>
                                    <label class="mb-2 block text-sm font-medium text-slate-700">New Password</label>
                                    <input type="password" name="new_password" minlength="8" autocomplete="new-password" placeholder="Minimum 8 characters" class="w-full rounded-lg border border-slate-200 px-4 py-2.5 text-sm outline-none transition focus:border-indigo-500 focus:ring-2 focus:ring-indigo-500">
                                </div>
                                <div>
                                    <label class="mb-2 block text-sm font-medium text-slate-700">Confirm Password</label>
                                    <input type="password" name="confirm_password" minlength="8" autocomplete="new-password" placeholder="Re-enter password" class="w-full rounded-lg border border-slate-200 px-4 py-2.5 text-sm outline-none transition focus:border-indigo-500 focus:ring-2 focus:ring-indigo-500">
                                </div>
                            </div>
                        </div>
                    </section>
                </div>
                <div data-profile-edit-footer class="modal-footer flex hidden justify-end gap-3 border-t border-slate-200 px-6 py-4">
                    <button type="button" data-profile-cancel-edit class="rounded-lg bg-slate-100 px-5 py-2.5 text-sm font-medium text-slate-700 transition hover:bg-slate-200">Back</button>
                    <button class="rounded-lg bg-indigo-600 px-5 py-2.5 text-sm font-medium text-white shadow-sm transition hover:bg-indigo-700">Save Profile</button>
                </div>
            </form>
        </div>
    </div>

    <div id="employee-modal" class="fixed inset-0 z-50 hidden items-center justify-center bg-slate-900/50 p-4 backdrop-blur-sm">
        <div class="modal-card w-full max-w-3xl overflow-hidden rounded-2xl bg-white shadow-2xl">
            <div class="modal-header flex items-center justify-between border-b border-slate-200 px-6 py-5">
                <h3 class="text-xl font-bold text-slate-800">Add New Employee</h3>
                <button type="button" data-close-modal="employee-modal" class="rounded-lg p-2 text-slate-600 transition hover:bg-slate-100"><i data-lucide="x" class="h-5 w-5"></i></button>
            </div>
            <form method="POST" class="modal-form" enctype="multipart/form-data">
                <input type="hidden" name="csrf_token" value="<?= e($_SESSION['csrf_token']); ?>">
                <input type="hidden" name="action" value="add_employee">
                <div class="modal-body space-y-4 overflow-y-auto p-6" style="max-height: 70vh;">
                    <div>
                        <label class="mb-2 block text-sm font-medium text-slate-700">Full Name *</label>
                        <input type="text" name="name" data-name-field required minlength="2" maxlength="100" placeholder="Enter full name" title="Use letters, spaces, dots, apostrophes, or hyphens only." class="w-full rounded-lg border border-slate-200 px-4 py-2.5 text-sm outline-none transition focus:border-indigo-500 focus:ring-2 focus:ring-indigo-500">
                    </div>
                    <div>
                        <label class="mb-2 block text-sm font-medium text-slate-700">Profile Picture</label>
                        <input type="file" name="profile_photo" accept="image/png,image/jpeg,image/webp" class="w-full rounded-lg border border-slate-200 bg-white px-4 py-2.5 text-sm outline-none transition focus:border-indigo-500 focus:ring-2 focus:ring-indigo-500">
                        <p class="mt-1 text-xs text-slate-500">JPG, PNG, or WEBP. Max 2 MB.</p>
                    </div>
                    <div class="grid gap-4 md:grid-cols-2">
                        <div>
                            <label class="mb-2 block text-sm font-medium text-slate-700">Emp ID *</label>
                            <input type="text" name="user_id" required minlength="2" maxlength="50" pattern="[A-Za-z0-9][A-Za-z0-9._-]{1,49}" placeholder="EMP-0001" title="Use letters, numbers, dots, underscores, or hyphens." class="w-full rounded-lg border border-slate-200 px-4 py-2.5 font-mono text-sm outline-none transition focus:border-indigo-500 focus:ring-2 focus:ring-indigo-500">
                        </div>
                        <div>
                            <label class="mb-2 block text-sm font-medium text-slate-700">Emp Status</label>
                            <select name="employee_status" class="w-full rounded-lg border border-slate-200 bg-white px-4 py-2.5 text-sm outline-none transition focus:border-indigo-500 focus:ring-2 focus:ring-indigo-500">
                                <option value="Employee" selected>Employee</option>
                                <?php foreach (employeeStatusOptions() as $statusValue => $statusLabel): ?>
                                    <?php if ($statusValue === 'Employee') continue; ?>
                                    <option value="<?= e($statusValue); ?>"><?= e($statusLabel); ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                    </div>
                    <div class="grid gap-4 md:grid-cols-2">
                        <div>
                            <label class="mb-2 block text-sm font-medium text-slate-700">Company Email *</label>
                            <input type="email" name="company_email" required maxlength="120" autocomplete="email" placeholder="employee@company.com" class="w-full rounded-lg border border-slate-200 px-4 py-2.5 text-sm outline-none transition focus:border-indigo-500 focus:ring-2 focus:ring-indigo-500">
                        </div>
                        <div>
                            <label class="mb-2 block text-sm font-medium text-slate-700">Personal Email *</label>
                            <input type="email" name="personal_email" required maxlength="120" autocomplete="email" placeholder="personal@gmail.com" class="w-full rounded-lg border border-slate-200 px-4 py-2.5 text-sm outline-none transition focus:border-indigo-500 focus:ring-2 focus:ring-indigo-500">
                        </div>
                    </div>
                    <div class="grid gap-4 md:grid-cols-2">
                        <div>
                            <label class="mb-2 block text-sm font-medium text-slate-700">Blood Group</label>
                            <select name="blood_group" class="w-full rounded-lg border border-slate-200 bg-white px-4 py-2.5 text-sm outline-none transition focus:border-indigo-500 focus:ring-2 focus:ring-indigo-500">
                                <option value="">Choose blood group...</option>
                                <?php foreach (bloodGroupOptions() as $bloodGroup): ?>
                                    <option value="<?= e($bloodGroup); ?>"><?= e($bloodGroup); ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div>
                            <label class="mb-2 block text-sm font-medium text-slate-700">Marital Status</label>
                            <select name="marital_status" class="w-full rounded-lg border border-slate-200 bg-white px-4 py-2.5 text-sm outline-none transition focus:border-indigo-500 focus:ring-2 focus:ring-indigo-500">
                                <option value="">Choose status...</option>
                                <?php foreach (maritalStatusOptions() as $maritalStatus): ?>
                                    <option value="<?= e($maritalStatus); ?>"><?= e($maritalStatus); ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                    </div>
                    <div class="grid gap-4 md:grid-cols-2">
                        <div>
                            <label class="mb-2 block text-sm font-medium text-slate-700">Mobile Number *</label>
                            <input type="tel" name="phone" data-mobile-field required inputmode="numeric" autocomplete="tel" minlength="10" maxlength="10" pattern="[6-9][0-9]{9}" placeholder="9876543210" title="Enter a valid 10-digit Indian mobile number starting with 6, 7, 8, or 9." class="w-full rounded-lg border border-slate-200 px-4 py-2.5 text-sm outline-none transition focus:border-indigo-500 focus:ring-2 focus:ring-indigo-500">
                        </div>
                        <div>
                            <label class="mb-2 block text-sm font-medium text-slate-700">Date Of Birth</label>
                            <input type="date" name="date_of_birth" class="w-full rounded-lg border border-slate-200 px-4 py-2.5 text-sm outline-none transition focus:border-indigo-500 focus:ring-2 focus:ring-indigo-500">
                        </div>
                    </div>
                    <div class="grid gap-4 md:grid-cols-2">
                        <div>
                            <label class="mb-2 block text-sm font-medium text-slate-700">Joining Date</label>
                            <input type="date" name="joining_date" class="w-full rounded-lg border border-slate-200 px-4 py-2.5 text-sm outline-none transition focus:border-indigo-500 focus:ring-2 focus:ring-indigo-500">
                        </div>
                    </div>
                    <div>
                        <label class="mb-2 block text-sm font-medium text-slate-700">Address</label>
                        <textarea name="address" rows="3" placeholder="Enter address" class="w-full resize-none rounded-lg border border-slate-200 px-4 py-2.5 text-sm outline-none transition focus:border-indigo-500 focus:ring-2 focus:ring-indigo-500"></textarea>
                    </div>
                    <div class="rounded-lg border border-indigo-200 bg-indigo-50 p-4 text-sm text-indigo-800">
                        Password is generated automatically after creation. Emp ID and Emp Status will show as static values in the table.
                    </div>
                </div>
                <div class="modal-footer flex justify-end gap-3 border-t border-slate-200 px-6 py-4">
                    <button type="button" data-close-modal="employee-modal" class="rounded-lg bg-slate-100 px-5 py-2.5 text-sm font-medium text-slate-700 transition hover:bg-slate-200">Cancel</button>
                    <button class="rounded-lg bg-indigo-600 px-5 py-2.5 text-sm font-medium text-white shadow-sm transition hover:bg-indigo-700">Add Employee</button>
                </div>
            </form>
        </div>
    </div>

    <div id="employee-view-modal" class="fixed inset-0 z-50 hidden items-center justify-center bg-slate-900/50 p-4 backdrop-blur-sm">
        <div class="modal-card w-full max-w-5xl overflow-hidden rounded-2xl bg-white shadow-2xl">
            <div class="modal-header flex items-center justify-between border-b border-slate-200 px-6 py-5">
                <div>
                    <h3 class="text-xl font-bold text-slate-800">Employee View</h3>
                    <p class="mt-1 text-sm text-slate-500">Full profile details and visible credentials.</p>
                </div>
                <button type="button" data-close-modal="employee-view-modal" class="rounded-lg p-2 text-slate-600 transition hover:bg-slate-100"><i data-lucide="x" class="h-5 w-5"></i></button>
            </div>
            <div class="modal-body p-6">
                <div class="grid gap-5 lg:grid-cols-[0.9fr_1.6fr]">
                    <aside class="rounded-2xl border border-slate-200 bg-white p-6 text-center shadow-sm">
                        <span data-view-avatar class="employee-view-avatar">E</span>
                        <h4 data-view-name class="mt-5 text-2xl font-bold text-slate-900">Employee</h4>
                        <p data-view-role class="mt-1 text-sm text-slate-500">Employee</p>
                        <div class="mt-6 rounded-xl bg-indigo-50 p-4">
                            <p class="text-xs font-semibold uppercase tracking-wide text-indigo-500">Coins</p>
                            <p data-view-coins class="mt-1 text-3xl font-bold text-indigo-700">0</p>
                        </div>
                    </aside>

                    <section class="rounded-2xl border border-slate-200 bg-white p-6 shadow-sm">
                        <div class="employee-profile-grid">
                            <div class="employee-profile-detail">
                                <span>Company Email</span>
                                <strong data-view-company-email>-</strong>
                            </div>
                            <div class="employee-profile-detail">
                                <span>Personal Email</span>
                                <strong data-view-personal-email>-</strong>
                            </div>
                            <div class="employee-profile-detail">
                                <span>Blood Group</span>
                                <strong data-view-blood-group>-</strong>
                            </div>
                            <div class="employee-profile-detail">
                                <span>Marital Status</span>
                                <strong data-view-marital-status>-</strong>
                            </div>
                            <div class="employee-profile-detail">
                                <span>Mobile</span>
                                <strong data-view-phone>-</strong>
                            </div>
                            <div class="employee-profile-detail employee-profile-detail-wide">
                                <span>Address</span>
                                <strong data-view-address>-</strong>
                            </div>
                            <div class="employee-profile-detail">
                                <span>Date Of Birth</span>
                                <strong data-view-date-of-birth>-</strong>
                            </div>
                            <div class="employee-profile-detail">
                                <span>Joining Date</span>
                                <strong data-view-joining-date>-</strong>
                            </div>
                            <div class="employee-profile-detail">
                                <span>Emp ID</span>
                                <strong data-view-user-id class="font-mono">-</strong>
                            </div>
                            <div class="employee-profile-detail">
                                <span>Emp Status</span>
                                <strong data-view-employee-status>-</strong>
                            </div>
                            <div class="employee-profile-detail">
                                <span>Password</span>
                                <strong data-view-password class="font-mono text-emerald-700">-</strong>
                            </div>
                        </div>
                    </section>
                </div>
            </div>
        </div>
    </div>

    <div id="employee-update-modal" class="fixed inset-0 z-50 hidden items-center justify-center bg-slate-900/50 p-4 backdrop-blur-sm">
        <div class="modal-card w-full max-w-3xl overflow-hidden rounded-2xl bg-white shadow-2xl">
            <div class="modal-header flex items-center justify-between border-b border-slate-200 px-6 py-5">
                <div>
                    <h3 class="text-xl font-bold text-slate-800">Update Employee</h3>
                    <p class="mt-1 text-sm text-slate-500">Edit profile details and visible password.</p>
                </div>
                <button type="button" data-close-modal="employee-update-modal" class="rounded-lg p-2 text-slate-600 transition hover:bg-slate-100"><i data-lucide="x" class="h-5 w-5"></i></button>
            </div>
            <form method="POST" class="modal-form" enctype="multipart/form-data">
                <input type="hidden" name="csrf_token" value="<?= e($_SESSION['csrf_token']); ?>">
                <input type="hidden" name="action" value="update_employee">
                <input type="hidden" name="employee_id" data-edit-employee-id>
                <div class="modal-body space-y-4 overflow-y-auto p-6" style="max-height: 70vh;">
                    <div class="grid gap-4 md:grid-cols-2">
                        <div>
                            <label class="mb-2 block text-sm font-medium text-slate-700">Full Name *</label>
                            <input type="text" name="name" data-edit-name data-name-field required minlength="2" maxlength="100" title="Use letters, spaces, dots, apostrophes, or hyphens only." class="w-full rounded-lg border border-slate-200 px-4 py-2.5 text-sm outline-none transition focus:border-indigo-500 focus:ring-2 focus:ring-indigo-500">
                        </div>
                        <div>
                            <label class="mb-2 block text-sm font-medium text-slate-700">Emp ID *</label>
                            <input type="text" name="user_id" data-edit-user-id required minlength="2" maxlength="50" pattern="[A-Za-z0-9][A-Za-z0-9._-]{1,49}" title="Use letters, numbers, dots, underscores, or hyphens." class="w-full rounded-lg border border-slate-200 px-4 py-2.5 font-mono text-sm outline-none transition focus:border-indigo-500 focus:ring-2 focus:ring-indigo-500">
                        </div>
                    </div>
                    <div class="profile-photo-field">
                        <label class="mb-2 block text-sm font-medium text-slate-700">Profile Picture</label>
                        <div class="profile-photo-row">
                            <span data-edit-profile-photo-preview class="profile-photo-preview">E</span>
                            <div class="profile-photo-input">
                                <input type="file" name="profile_photo" accept="image/png,image/jpeg,image/webp" class="w-full rounded-lg border border-slate-200 bg-white px-4 py-2.5 text-sm outline-none transition focus:border-indigo-500 focus:ring-2 focus:ring-indigo-500">
                                <p class="mt-1 text-xs text-slate-500">JPG, PNG, or WEBP. Max 2 MB.</p>
                            </div>
                        </div>
                    </div>
                    <div class="grid gap-4 md:grid-cols-2">
                        <div>
                            <label class="mb-2 block text-sm font-medium text-slate-700">Company Email *</label>
                            <input type="email" name="company_email" data-edit-company-email required maxlength="120" class="w-full rounded-lg border border-slate-200 px-4 py-2.5 text-sm outline-none transition focus:border-indigo-500 focus:ring-2 focus:ring-indigo-500">
                        </div>
                        <div>
                            <label class="mb-2 block text-sm font-medium text-slate-700">Personal Email *</label>
                            <input type="email" name="personal_email" data-edit-personal-email required maxlength="120" class="w-full rounded-lg border border-slate-200 px-4 py-2.5 text-sm outline-none transition focus:border-indigo-500 focus:ring-2 focus:ring-indigo-500">
                        </div>
                    </div>
                    <div class="grid gap-4 md:grid-cols-2">
                        <div>
                            <label class="mb-2 block text-sm font-medium text-slate-700">Blood Group</label>
                            <select name="blood_group" data-edit-blood-group class="w-full rounded-lg border border-slate-200 bg-white px-4 py-2.5 text-sm outline-none transition focus:border-indigo-500 focus:ring-2 focus:ring-indigo-500">
                                <option value="">Choose blood group...</option>
                                <?php foreach (bloodGroupOptions() as $bloodGroup): ?>
                                    <option value="<?= e($bloodGroup); ?>"><?= e($bloodGroup); ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div>
                            <label class="mb-2 block text-sm font-medium text-slate-700">Marital Status</label>
                            <select name="marital_status" data-edit-marital-status class="w-full rounded-lg border border-slate-200 bg-white px-4 py-2.5 text-sm outline-none transition focus:border-indigo-500 focus:ring-2 focus:ring-indigo-500">
                                <option value="">Choose status...</option>
                                <?php foreach (maritalStatusOptions() as $maritalStatus): ?>
                                    <option value="<?= e($maritalStatus); ?>"><?= e($maritalStatus); ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                    </div>
                    <div>
                        <label class="mb-2 block text-sm font-medium text-slate-700">Mobile Number *</label>
                        <input type="tel" name="phone" data-edit-phone data-mobile-field required inputmode="numeric" autocomplete="tel" minlength="10" maxlength="10" pattern="[6-9][0-9]{9}" title="Enter a valid 10-digit Indian mobile number starting with 6, 7, 8, or 9." class="w-full rounded-lg border border-slate-200 px-4 py-2.5 text-sm outline-none transition focus:border-indigo-500 focus:ring-2 focus:ring-indigo-500">
                    </div>
                    <div>
                        <label class="mb-2 block text-sm font-medium text-slate-700">Emp Status</label>
                        <select name="employee_status" data-edit-employee-status class="w-full rounded-lg border border-slate-200 bg-white px-4 py-2.5 text-sm outline-none transition focus:border-indigo-500 focus:ring-2 focus:ring-indigo-500">
                            <option value="">Choose employee status...</option>
                            <?php foreach (employeeStatusOptions() as $statusValue => $statusLabel): ?>
                                <option value="<?= e($statusValue); ?>"><?= e($statusLabel); ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="grid gap-4 md:grid-cols-2">
                        <div>
                            <label class="mb-2 block text-sm font-medium text-slate-700">Date Of Birth</label>
                            <input type="date" name="date_of_birth" data-edit-date-of-birth class="w-full rounded-lg border border-slate-200 px-4 py-2.5 text-sm outline-none transition focus:border-indigo-500 focus:ring-2 focus:ring-indigo-500">
                        </div>
                        <div>
                            <label class="mb-2 block text-sm font-medium text-slate-700">Joining Date</label>
                            <input type="date" name="joining_date" data-edit-joining-date class="w-full rounded-lg border border-slate-200 px-4 py-2.5 text-sm outline-none transition focus:border-indigo-500 focus:ring-2 focus:ring-indigo-500">
                        </div>
                    </div>
                    <div>
                        <label class="mb-2 block text-sm font-medium text-slate-700">Password</label>
                        <input type="text" name="plain_password" data-edit-password minlength="6" placeholder="Enter visible employee password" class="w-full rounded-lg border border-slate-200 px-4 py-2.5 font-mono text-sm outline-none transition focus:border-indigo-500 focus:ring-2 focus:ring-indigo-500">
                        <p class="mt-1 text-xs text-slate-500">If you change this, employee login password also changes.</p>
                    </div>
                    <div>
                        <label class="mb-2 block text-sm font-medium text-slate-700">Address</label>
                        <textarea name="address" data-edit-address rows="3" class="w-full resize-none rounded-lg border border-slate-200 px-4 py-2.5 text-sm outline-none transition focus:border-indigo-500 focus:ring-2 focus:ring-indigo-500"></textarea>
                    </div>
                </div>
                <div class="modal-footer flex justify-end gap-3 border-t border-slate-200 px-6 py-4">
                    <button type="button" data-close-modal="employee-update-modal" class="rounded-lg bg-slate-100 px-5 py-2.5 text-sm font-medium text-slate-700 transition hover:bg-slate-200">Cancel</button>
                    <button class="rounded-lg bg-indigo-600 px-5 py-2.5 text-sm font-medium text-white shadow-sm transition hover:bg-indigo-700">Save Changes</button>
                </div>
            </form>
        </div>
    </div>

    <div id="project-modal" class="fixed inset-0 z-50 hidden items-center justify-center bg-slate-900/50 p-4 backdrop-blur-sm">
        <div class="modal-card w-full max-w-3xl overflow-hidden rounded-2xl bg-white shadow-2xl">
            <div class="modal-header flex items-center justify-between border-b border-slate-200 px-6 py-5">
                <h3 class="text-xl font-bold text-slate-800" data-project-modal-title>Add New Project</h3>
                <button type="button" data-close-modal="project-modal" class="rounded-lg p-2 text-slate-600 transition hover:bg-slate-100"><i data-lucide="x" class="h-5 w-5"></i></button>
            </div>
            <form method="POST" class="modal-form">
                <input type="hidden" name="csrf_token" value="<?= e($_SESSION['csrf_token']); ?>">
                <input type="hidden" name="action" value="add_project" data-project-action>
                <input type="hidden" name="project_id" data-project-id>
                <input type="hidden" name="project_modules_payload" data-project-modules-payload>
                <div class="modal-body space-y-4 overflow-y-auto p-6">
                    <div class="grid gap-4 md:grid-cols-2">
                        <div>
                            <label class="mb-2 block text-sm font-medium text-slate-700">Project Name *</label>
                            <input type="text" name="project_name" data-project-name required minlength="2" maxlength="150" placeholder="Enter project name" class="w-full rounded-lg border border-slate-200 px-4 py-2.5 text-sm outline-none transition focus:border-indigo-500 focus:ring-2 focus:ring-indigo-500">
                        </div>
                        <div>
                            <label class="mb-2 block text-sm font-medium text-slate-700">Project Value (₹) *</label>
                            <input type="number" name="quotation" data-project-quotation min="0" step="0.01" required placeholder="0" class="w-full rounded-lg border border-slate-200 px-4 py-2.5 text-sm outline-none transition focus:border-indigo-500 focus:ring-2 focus:ring-indigo-500">
                        </div>
                    </div>
                    <div class="project-module-field">
                        <label class="mb-2 block text-sm font-medium text-slate-700">Select Module</label>
                        <div class="project-module-picker" data-project-module-picker>
                            <button type="button" class="project-module-trigger" data-project-module-trigger aria-expanded="false">
                                <span data-project-module-summary>Choose modules...</span>
                                <i data-lucide="chevron-down" class="h-4 w-4"></i>
                            </button>
                            <div class="project-module-menu hidden" data-project-module-menu>
                                <div class="project-module-menu-head">
                                    <strong>Modules</strong>
                                    <button type="button" class="project-module-icon-button" data-project-module-add-toggle title="Add module" aria-label="Add module">
                                        <i data-lucide="square-pen" class="h-4 w-4"></i>
                                    </button>
                                </div>
                                <div class="project-module-new hidden" data-project-module-new>
                                    <input type="text" data-project-module-new-name maxlength="150" placeholder="Module name">
                                    <button type="button" data-project-module-add>ADD</button>
                                </div>
                                <div class="project-module-options" data-project-module-options></div>
                            </div>
                        </div>
                        <div class="project-module-selected" data-project-module-selected></div>
                    </div>
                    <div class="grid gap-4 md:grid-cols-2">
                        <div>
                            <label class="mb-2 block text-sm font-medium text-slate-700">Start Date *</label>
                            <input type="datetime-local" name="start_date" data-project-start-date required class="w-full rounded-lg border border-slate-200 px-4 py-2.5 text-sm outline-none transition focus:border-indigo-500 focus:ring-2 focus:ring-indigo-500">
                        </div>
                        <div>
                            <label class="mb-2 block text-sm font-medium text-slate-700">Deadline *</label>
                            <input type="date" name="deadline" data-project-deadline required class="w-full rounded-lg border border-slate-200 px-4 py-2.5 text-sm outline-none transition focus:border-indigo-500 focus:ring-2 focus:ring-indigo-500">
                        </div>
                    </div>
                    <div>
                        <label class="mb-2 block text-sm font-medium text-slate-700">Client Name *</label>
                        <input type="text" name="client_name" data-project-client-name data-name-field required minlength="2" maxlength="100" placeholder="Enter client name" title="Use letters, spaces, dots, apostrophes, or hyphens only." class="w-full rounded-lg border border-slate-200 px-4 py-2.5 text-sm outline-none transition focus:border-indigo-500 focus:ring-2 focus:ring-indigo-500">
                    </div>
                    <div class="grid gap-4 md:grid-cols-2">
                        <div>
                            <label class="mb-2 block text-sm font-medium text-slate-700">Mobile Number *</label>
                            <input type="tel" name="mobile_no" data-project-mobile-no data-mobile-field required inputmode="numeric" autocomplete="tel" minlength="10" maxlength="10" pattern="[6-9][0-9]{9}" placeholder="9876543210" title="Enter a valid 10-digit Indian mobile number starting with 6, 7, 8, or 9." class="w-full rounded-lg border border-slate-200 px-4 py-2.5 text-sm outline-none transition focus:border-indigo-500 focus:ring-2 focus:ring-indigo-500">
                        </div>
                        <div>
                            <label class="mb-2 block text-sm font-medium text-slate-700">Email Address *</label>
                            <input type="email" name="email" data-project-email required maxlength="120" autocomplete="email" placeholder="email@example.com" class="w-full rounded-lg border border-slate-200 px-4 py-2.5 text-sm outline-none transition focus:border-indigo-500 focus:ring-2 focus:ring-indigo-500">
                        </div>
                    </div>
                    <div>
                        <label class="mb-2 block text-sm font-medium text-slate-700">Address</label>
                        <textarea name="address" data-project-address rows="2" placeholder="Enter address" class="w-full resize-none rounded-lg border border-slate-200 px-4 py-2.5 text-sm outline-none transition focus:border-indigo-500 focus:ring-2 focus:ring-indigo-500"></textarea>
                    </div>
                    <div>
                        <label class="mb-2 block text-sm font-medium text-slate-700">Description</label>
                        <textarea name="description" data-project-description rows="3" placeholder="Project description..." class="w-full resize-none rounded-lg border border-slate-200 px-4 py-2.5 text-sm outline-none transition focus:border-indigo-500 focus:ring-2 focus:ring-indigo-500"></textarea>
                    </div>
                </div>
                <div class="modal-footer flex justify-end gap-3 border-t border-slate-200 px-6 py-4">
                    <button type="button" data-close-modal="project-modal" class="rounded-lg bg-slate-100 px-5 py-2.5 text-sm font-medium text-slate-700 transition hover:bg-slate-200">Cancel</button>
                    <button class="rounded-lg bg-indigo-600 px-5 py-2.5 text-sm font-medium text-white shadow-sm transition hover:bg-indigo-700" data-project-submit>Create Project</button>
                </div>
            </form>
        </div>
    </div>

    <div id="project-module-detail-modal" class="module-detail-modal fixed inset-0 hidden items-center justify-center bg-slate-900/50 p-4 backdrop-blur-sm">
        <div class="modal-card module-detail-card w-full max-w-md overflow-hidden rounded-2xl bg-white shadow-2xl">
            <div class="modal-header flex items-center justify-between border-b border-slate-200 px-6 py-5">
                <h3 class="text-xl font-bold text-slate-800" data-module-detail-title>Module Details</h3>
                <button type="button" data-module-detail-close class="rounded-lg p-2 text-slate-600 transition hover:bg-slate-100"><i data-lucide="x" class="h-5 w-5"></i></button>
            </div>
            <div class="modal-body space-y-4 p-6">
                <input type="hidden" data-module-detail-index>
                <div>
                    <label class="mb-2 block text-sm font-medium text-slate-700">Name *</label>
                    <input type="text" data-module-detail-name minlength="2" maxlength="150" class="w-full rounded-lg border border-slate-200 px-4 py-2.5 text-sm outline-none transition focus:border-indigo-500 focus:ring-2 focus:ring-indigo-500">
                </div>
                <div>
                    <label class="mb-2 block text-sm font-medium text-slate-700">Project Value *</label>
                    <input type="number" data-module-detail-amount min="0" step="0.01" placeholder="0" class="w-full rounded-lg border border-slate-200 px-4 py-2.5 text-sm outline-none transition focus:border-indigo-500 focus:ring-2 focus:ring-indigo-500">
                </div>
            </div>
            <div class="modal-footer flex justify-end gap-3 border-t border-slate-200 px-6 py-4">
                <button type="button" data-module-detail-close class="rounded-lg bg-slate-100 px-5 py-2.5 text-sm font-medium text-slate-700 transition hover:bg-slate-200">Cancel</button>
                <button type="button" data-module-detail-save class="rounded-lg bg-indigo-600 px-5 py-2.5 text-sm font-medium text-white shadow-sm transition hover:bg-indigo-700">Save Module</button>
            </div>
        </div>
    </div>

    <div id="project-view-modal" class="fixed inset-0 z-50 hidden items-center justify-center bg-slate-900/50 p-4 backdrop-blur-sm">
        <div class="modal-card w-full max-w-4xl overflow-hidden rounded-2xl bg-white shadow-2xl">
            <div class="modal-header flex items-center justify-between border-b border-slate-200 px-6 py-5">
                <div>
                    <h3 class="text-xl font-bold text-slate-800">Project Details</h3>
                    <p class="mt-1 text-sm text-slate-500" data-project-view-client-subtitle>-</p>
                </div>
                <button type="button" data-close-modal="project-view-modal" class="rounded-lg p-2 text-slate-600 transition hover:bg-slate-100"><i data-lucide="x" class="h-5 w-5"></i></button>
            </div>
            <div class="modal-body space-y-4 overflow-y-auto p-6" style="max-height: 72vh;">
                <div class="project-view-hero">
                    <div class="flex min-w-0 items-start gap-3">
                        <span class="project-view-icon">
                            <i data-lucide="folder-open" class="h-5 w-5"></i>
                        </span>
                        <div class="min-w-0">
                            <p class="text-xs font-semibold uppercase text-indigo-600">Project</p>
                            <h4 class="mt-1 text-2xl font-bold text-slate-900" data-project-view-name>-</h4>
                        </div>
                    </div>
                    <span class="project-status-badge is-unassigned" data-project-view-status>Unassigned</span>
                </div>

                <div class="project-view-grid">
                    <div class="project-view-item">
                        <span>Client Name</span>
                        <strong data-project-view-client>-</strong>
                    </div>
                    <div class="project-view-item">
                        <span>Assigned To</span>
                        <strong data-project-view-assigned>-</strong>
                    </div>
                    <div class="project-view-item">
                        <span>Mobile Number</span>
                        <strong data-project-view-mobile>-</strong>
                    </div>
                    <div class="project-view-item">
                        <span>Email Address</span>
                        <strong data-project-view-email>-</strong>
                    </div>
                    <div class="project-view-item">
                        <span>Project Value</span>
                        <strong data-project-view-quotation>-</strong>
                    </div>
                    <div class="project-view-item">
                        <span>Deadline</span>
                        <strong data-project-view-deadline>-</strong>
                    </div>
                    <div class="project-view-item">
                        <span>Start Date</span>
                        <strong data-project-view-start>-</strong>
                    </div>
                    <div class="project-view-item">
                        <span>Project ID</span>
                        <strong data-project-view-id>-</strong>
                    </div>
                </div>

                <div class="project-view-panel">
                    <span>Modules</span>
                    <div class="project-view-module-list" data-project-view-modules>-</div>
                </div>

                <div class="project-view-panel">
                    <span>Address</span>
                    <p data-project-view-address>-</p>
                </div>
                <div class="project-view-panel">
                    <span>Description</span>
                    <p data-project-view-description>-</p>
                </div>
            </div>
        </div>
    </div>

    <div id="project-delete-confirm-modal" class="sweet-confirm-backdrop fixed inset-0 z-50 hidden items-center justify-center p-4">
        <div class="sweet-confirm-card">
            <div class="sweet-confirm-bar"></div>
            <div class="sweet-confirm-body">
                <span class="sweet-confirm-icon">
                    <i data-lucide="trash-2" class="h-6 w-6"></i>
                </span>
                <div>
                    <h3 class="sweet-confirm-title">Delete this project?</h3>
                    <p class="sweet-confirm-copy">
                        <span class="sweet-confirm-name" data-delete-project-name>this project</span> will be removed permanently. This action cannot be undone.
                    </p>
                </div>
            </div>
            <div class="sweet-confirm-actions">
                <button type="button" data-cancel-project-delete class="sweet-confirm-button is-cancel">Cancel</button>
                <button type="button" data-confirm-project-delete class="sweet-confirm-button is-danger">Delete</button>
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

        const titles = {
            dashboard: 'Dashboard',
            profile: 'Profile',
            employees: 'Employees',
            leaderboard: 'Leaderboard',
            projects: 'Projects',
            assign: 'Project Assignment',
            chat: 'Chat'
        };

        const initialView = <?= json_encode($activeView); ?>;
        const initialAssignMode = <?= json_encode($assignMode); ?>;
        const assignmentProjects = <?= json_encode($assignmentProjectData, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT); ?>;
        const assignmentEmployees = <?= json_encode($assignmentEmployeeData, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT); ?>;
        const projectModuleCatalog = <?= json_encode(array_map(static fn(array $module): array => [
            'id' => (int) $module['id'],
            'name' => (string) $module['module_name'],
            'isDefault' => (int) $module['is_default'] === 1,
            'sortOrder' => (int) $module['module_sort_order'],
        ], $projectModuleCatalog), JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT); ?>;
        const employeeProfiles = <?= json_encode($employeeProfileData, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT); ?>;
        const employeeProfileMap = new Map(employeeProfiles.map(employee => [String(employee.id), employee]));
        const projectProfiles = <?= json_encode($projectProfileData, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT); ?>;
        const projectProfileMap = new Map(projectProfiles.map(project => [String(project.id), project]));
        const panels = document.querySelectorAll('.view-panel');
        const navButtons = document.querySelectorAll('.nav-button');
        const sidebarToggleButtons = document.querySelectorAll('[data-sidebar-toggle]');
        const sidebarCloseTargets = document.querySelectorAll('[data-sidebar-close]');
        const pageTitle = document.getElementById('page-title');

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

        document.addEventListener('keydown', event => {
            if (event.key === 'Escape') {
                setSidebarOpen(false);
            }
        });

        function showView(view) {
            panels.forEach(panel => panel.classList.toggle('active', panel.id === `${view}-view`));
            navButtons.forEach(button => {
                const active = button.dataset.view === view;
                button.classList.toggle('bg-indigo-50', active);
                button.classList.toggle('text-indigo-600', active);
                button.classList.toggle('shadow-sm', active);
                button.classList.toggle('text-slate-600', !active);
                button.classList.toggle('hover:bg-slate-50', !active);
            });
            pageTitle.textContent = titles[view] ?? 'Dashboard';
            const url = new URL(window.location.href);
            url.searchParams.set('view', view);
            if (view !== 'assign') {
                url.searchParams.delete('mode');
            }
            window.history.replaceState({}, '', url);
        }

        function showAssignMode(mode) {
            const listPanel = document.getElementById('assign-list-panel');
            const formPanel = document.getElementById('assign-form-panel');
            if (!listPanel || !formPanel) return;

            listPanel.classList.toggle('hidden', mode !== 'list');
            formPanel.classList.toggle('hidden', mode !== 'form');

            const url = new URL(window.location.href);
            url.searchParams.set('view', 'assign');
            if (mode === 'list') {
                url.searchParams.delete('mode');
            } else {
                url.searchParams.set('mode', mode);
            }
            window.history.replaceState({}, '', url);
        }

        navButtons.forEach(button => button.addEventListener('click', () => {
            showView(button.dataset.view);
            if (button.dataset.view === 'assign') {
                showAssignMode('list');
            }
            if (window.matchMedia('(max-width: 1023px)').matches) {
                setSidebarOpen(false);
            }
        }));
        showView(initialView);
        if (initialView === 'assign') {
            showAssignMode(initialAssignMode);
        }

        const leaderboardMonthSelect = document.querySelector('[data-leaderboard-month]');
        const leaderboardYearSelect = document.querySelector('[data-leaderboard-year]');
        function applyLeaderboardDateFilter() {
            if (!leaderboardMonthSelect || !leaderboardYearSelect) return;

            const url = new URL(window.location.href);
            url.searchParams.set('view', 'leaderboard');
            url.searchParams.set('leaderboard_period', 'month');
            url.searchParams.set('leaderboard_month', `${leaderboardYearSelect.value}-${leaderboardMonthSelect.value}`);
            url.searchParams.set('leaderboard_year', leaderboardYearSelect.value);
            window.location.href = url.toString();
        }
        leaderboardMonthSelect?.addEventListener('change', applyLeaderboardDateFilter);
        leaderboardYearSelect?.addEventListener('change', applyLeaderboardDateFilter);

        const chatStartModal = document.querySelector('[data-chat-start-modal]');
        const groupInfoModal = document.querySelector('[data-group-info-modal]');
        document.querySelector('[data-open-chat-start]')?.addEventListener('click', () => {
            chatStartModal?.classList.remove('hidden');
            chatStartModal?.classList.add('flex');
        });
        document.querySelector('[data-close-chat-start]')?.addEventListener('click', () => {
            chatStartModal?.classList.add('hidden');
            chatStartModal?.classList.remove('flex');
        });
        document.querySelector('[data-open-group-info]')?.addEventListener('click', () => {
            groupInfoModal?.classList.remove('hidden');
            groupInfoModal?.classList.add('flex');
        });
        document.querySelector('[data-close-group-info]')?.addEventListener('click', () => {
            groupInfoModal?.classList.add('hidden');
            groupInfoModal?.classList.remove('flex');
        });
        [chatStartModal, groupInfoModal].forEach(modal => {
            modal?.addEventListener('click', event => {
                if (event.target === modal) {
                    modal.classList.add('hidden');
                    modal.classList.remove('flex');
                }
            });
        });

        function wireChatFilter(inputSelector, rowSelector) {
            const input = document.querySelector(inputSelector);
            const rows = document.querySelectorAll(rowSelector);
            input?.addEventListener('input', () => {
                const term = input.value.trim().toLowerCase();
                rows.forEach(row => {
                    row.classList.toggle('hidden', term !== '' && !row.textContent.toLowerCase().includes(term));
                });
            });
        }
        wireChatFilter('[data-chat-search]', '[data-chat-row]');
        wireChatFilter('[data-employee-chat-search]', '[data-employee-chat-row]');

        document.querySelectorAll('[data-assign-mode]').forEach(button => {
            button.addEventListener('click', () => {
                showView('assign');
                showAssignMode(button.dataset.assignMode);
            });
        });

        const profileDetailsPanel = document.querySelector('[data-profile-details-panel]');
        const profileEditPanel = document.querySelector('[data-profile-edit-panel]');
        const profileEditFooter = document.querySelector('[data-profile-edit-footer]');
        const profileModalTitle = document.querySelector('[data-profile-modal-title]');
        const profileModalSubtitle = document.querySelector('[data-profile-modal-subtitle]');
        const profileForm = document.querySelector('#profile-modal form');
        const projectModal = document.getElementById('project-modal');
        const projectForm = projectModal?.querySelector('form');
        const projectModalTitle = projectModal?.querySelector('[data-project-modal-title]');
        const projectSubmit = projectModal?.querySelector('[data-project-submit]');
        const projectViewModal = document.getElementById('project-view-modal');
        const projectDeleteConfirmModal = document.getElementById('project-delete-confirm-modal');
        const projectDeleteName = projectDeleteConfirmModal?.querySelector('[data-delete-project-name]');
        const projectDeleteConfirmButton = projectDeleteConfirmModal?.querySelector('[data-confirm-project-delete]');
        let pendingProjectDeleteForm = null;
        let projectModuleOptions = [...projectModuleCatalog];
        let selectedProjectModules = [];
        const projectModulePicker = projectModal?.querySelector('[data-project-module-picker]');
        const projectModuleTrigger = projectModal?.querySelector('[data-project-module-trigger]');
        const projectModuleMenu = projectModal?.querySelector('[data-project-module-menu]');
        const projectModuleSummary = projectModal?.querySelector('[data-project-module-summary]');
        const projectModuleOptionsContainer = projectModal?.querySelector('[data-project-module-options]');
        const projectModuleSelected = projectModal?.querySelector('[data-project-module-selected]');
        const projectModulesPayload = projectModal?.querySelector('[data-project-modules-payload]');
        const projectModuleNew = projectModal?.querySelector('[data-project-module-new]');
        const projectModuleNewName = projectModal?.querySelector('[data-project-module-new-name]');
        const projectModuleDetailModal = document.getElementById('project-module-detail-modal');
        const moduleDetailTitle = projectModuleDetailModal?.querySelector('[data-module-detail-title]');
        const moduleDetailIndex = projectModuleDetailModal?.querySelector('[data-module-detail-index]');
        const moduleDetailName = projectModuleDetailModal?.querySelector('[data-module-detail-name]');
        const moduleDetailAmount = projectModuleDetailModal?.querySelector('[data-module-detail-amount]');

        function setProfileModalMode(mode) {
            const isEditing = mode === 'edit';
            profileDetailsPanel?.classList.toggle('hidden', isEditing);
            profileEditPanel?.classList.toggle('hidden', !isEditing);
            profileEditFooter?.classList.toggle('hidden', !isEditing);

            if (profileModalTitle) {
                profileModalTitle.textContent = isEditing ? 'Edit Admin Profile' : 'Admin Details';
            }

            if (profileModalSubtitle) {
                profileModalSubtitle.textContent = isEditing
                    ? 'Update profile details and login password.'
                    : 'View admin contact and account details.';
            }

            if (isEditing) {
                window.setTimeout(() => {
                    profileEditPanel?.querySelector('input, textarea')?.focus();
                }, 80);
            } else {
                profileForm?.reset();
            }
        }

        function setProjectValue(selector, value) {
            const target = projectModal?.querySelector(selector);
            if (target) target.value = value ?? '';
        }

        function moduleOptionKey(value) {
            return String(value ?? '').trim().toLowerCase();
        }

        function normalizeProjectModuleOption(option) {
            return {
                id: option?.id === null || option?.id === undefined ? null : Number(option.id),
                name: String(option?.name ?? option?.module_name ?? '').trim(),
                isDefault: Boolean(option?.isDefault),
                sortOrder: Number(option?.sortOrder ?? 999)
            };
        }

        function ensureProjectModuleOption(option) {
            const normalized = normalizeProjectModuleOption(option);
            if (!normalized.name) return;

            const exists = projectModuleOptions.some(existing =>
                (normalized.id !== null && Number(existing.id) === Number(normalized.id)) ||
                moduleOptionKey(existing.name) === moduleOptionKey(normalized.name)
            );

            if (!exists) {
                projectModuleOptions.push(normalized);
            }
        }

        function selectedProjectModuleIndex(moduleId, moduleName) {
            const nameKey = moduleOptionKey(moduleName);

            return selectedProjectModules.findIndex(module =>
                (moduleId !== null && module.moduleId !== null && Number(module.moduleId) === Number(moduleId)) ||
                moduleOptionKey(module.moduleName) === nameKey
            );
        }

        function formatPlainMoney(value) {
            return new Intl.NumberFormat('en-IN', {
                minimumFractionDigits: 2,
                maximumFractionDigits: 2
            }).format(Number(value) || 0);
        }

        function syncProjectModulesPayload() {
            if (projectModulesPayload) {
                projectModulesPayload.value = JSON.stringify(selectedProjectModules.map(module => ({
                    moduleId: module.moduleId,
                    moduleName: module.moduleName,
                    name: module.name,
                    amount: module.amount
                })));
            }
        }

        function updateProjectValueFromModules() {
            const quotationInput = projectModal?.querySelector('[data-project-quotation]');
            if (!quotationInput || selectedProjectModules.length === 0) return;

            const total = selectedProjectModules.reduce((sum, module) => sum + (Number(module.amount) || 0), 0);
            quotationInput.value = total.toFixed(2);
        }

        function renderProjectModulePicker() {
            if (!projectModuleOptionsContainer) return;

            projectModuleOptions.sort((a, b) => {
                if (a.sortOrder !== b.sortOrder) return a.sortOrder - b.sortOrder;
                if (a.isDefault !== b.isDefault) return a.isDefault ? -1 : 1;
                return a.name.localeCompare(b.name);
            });

            projectModuleOptionsContainer.innerHTML = projectModuleOptions.map(module => {
                const moduleId = module.id === null || module.id === undefined ? '' : String(module.id);
                const selected = selectedProjectModuleIndex(module.id ?? null, module.name) !== -1 ? 'checked' : '';

                return `
                    <label class="project-module-option">
                        <input type="checkbox" data-project-module-option value="${escapeHtml(moduleId)}" data-module-name="${escapeHtml(module.name)}" ${selected}>
                        <span>${escapeHtml(module.name)}</span>
                    </label>
                `;
            }).join('');

            window.lucide?.createIcons();
        }

        function renderSelectedProjectModules() {
            if (!projectModuleSummary || !projectModuleSelected) return;

            if (selectedProjectModules.length === 0) {
                projectModuleSummary.textContent = 'Choose modules...';
                projectModuleSelected.innerHTML = '';
                syncProjectModulesPayload();
                return;
            }

            const names = selectedProjectModules.map(module => module.name || module.moduleName);
            projectModuleSummary.textContent = names.length <= 2
                ? names.join(', ')
                : `${names.slice(0, 2).join(', ')} +${names.length - 2}`;

            projectModuleSelected.innerHTML = selectedProjectModules.map((module, index) => {
                const amount = Number(module.amount) > 0 ? `₹${formatPlainMoney(module.amount)}` : 'Add amount';

                return `
                    <button type="button" class="project-module-chip" data-edit-project-module="${index}" title="Edit module amount">
                        <span>${escapeHtml(module.name || module.moduleName)}</span>
                        <strong>${escapeHtml(amount)}</strong>
                        <i data-lucide="square-pen" class="h-4 w-4"></i>
                    </button>
                `;
            }).join('');

            syncProjectModulesPayload();
            window.lucide?.createIcons();
        }

        function openProjectModuleDetail(index) {
            const module = selectedProjectModules[index];
            if (!module || !projectModuleDetailModal) return;

            if (moduleDetailTitle) {
                moduleDetailTitle.textContent = module.moduleName;
            }
            if (moduleDetailIndex) {
                moduleDetailIndex.value = String(index);
            }
            if (moduleDetailName) {
                moduleDetailName.value = module.name || module.moduleName;
            }
            if (moduleDetailAmount) {
                moduleDetailAmount.value = module.amount || '';
            }

            projectModuleDetailModal.classList.remove('hidden');
            projectModuleDetailModal.classList.add('flex');
            window.setTimeout(() => moduleDetailAmount?.focus(), 80);
        }

        function closeProjectModuleDetail() {
            projectModuleDetailModal?.classList.add('hidden');
            projectModuleDetailModal?.classList.remove('flex');
        }

        function saveProjectModuleDetail() {
            const index = Number(moduleDetailIndex?.value ?? -1);
            const module = selectedProjectModules[index];
            if (!module) return;

            const name = String(moduleDetailName?.value ?? '').trim().replace(/\s+/g, ' ');
            const amount = String(moduleDetailAmount?.value ?? '').trim();

            if (name.length < 2 || !/[\p{L}\p{N}]/u.test(name)) {
                window.alert('Enter a valid module name.');
                moduleDetailName?.focus();
                return;
            }

            if (amount === '' || Number(amount) < 0) {
                window.alert('Enter a valid module amount.');
                moduleDetailAmount?.focus();
                return;
            }

            module.name = name;
            if (module.moduleId === null) {
                module.moduleName = name;
                ensureProjectModuleOption({ id: null, name });
                renderProjectModulePicker();
            }
            module.amount = Number(amount).toFixed(2);
            renderSelectedProjectModules();
            updateProjectValueFromModules();
            closeProjectModuleDetail();
        }

        function setProjectModuleMenuOpen(isOpen) {
            projectModuleMenu?.classList.toggle('hidden', !isOpen);
            projectModuleTrigger?.setAttribute('aria-expanded', String(isOpen));
        }

        function resetProjectModules(modules = []) {
            selectedProjectModules = [];

            modules.forEach(module => {
                const moduleId = module.module_id ?? module.moduleId ?? null;
                const moduleName = module.module_catalog_name ?? module.moduleName ?? module.module_name ?? module.name ?? '';
                ensureProjectModuleOption({ id: moduleId, name: moduleName });
                selectedProjectModules.push({
                    moduleId: moduleId === null ? null : Number(moduleId),
                    moduleName: String(moduleName),
                    name: String(module.module_name ?? module.name ?? moduleName),
                    amount: String(module.module_amount ?? module.amount ?? '')
                });
            });

            renderProjectModulePicker();
            renderSelectedProjectModules();
            setProjectModuleMenuOpen(false);
            projectModuleNew?.classList.add('hidden');
            if (projectModuleNewName) projectModuleNewName.value = '';
        }

        function addProjectModuleOption(name) {
            const cleanName = String(name ?? '').trim().replace(/\s+/g, ' ');

            if (cleanName.length < 2 || !/[\p{L}\p{N}]/u.test(cleanName)) {
                window.alert('Enter a valid module name.');
                projectModuleNewName?.focus();
                return;
            }

            ensureProjectModuleOption({ id: null, name: cleanName });

            if (selectedProjectModuleIndex(null, cleanName) === -1) {
                selectedProjectModules.push({
                    moduleId: null,
                    moduleName: cleanName,
                    name: cleanName,
                    amount: ''
                });
                renderSelectedProjectModules();
                openProjectModuleDetail(selectedProjectModules.length - 1);
            }

            renderProjectModulePicker();
            if (projectModuleNewName) projectModuleNewName.value = '';
            projectModuleNew?.classList.add('hidden');
        }

        function validateProjectModulesBeforeSubmit() {
            const missingIndex = selectedProjectModules.findIndex(module => {
                const amount = String(module.amount ?? '').trim();
                return String(module.name ?? '').trim() === '' || amount === '' || Number(amount) < 0;
            });

            if (missingIndex === -1) {
                syncProjectModulesPayload();
                updateProjectValueFromModules();
                return true;
            }

            openProjectModuleDetail(missingIndex);
            return false;
        }

        function setProjectModalMode(mode, project = null) {
            const isEditing = mode === 'edit';

            if (!isEditing) {
                projectForm?.reset();
            }

            if (projectModalTitle) {
                projectModalTitle.textContent = isEditing ? 'Edit Project' : 'Add New Project';
            }

            if (projectSubmit) {
                projectSubmit.textContent = isEditing ? 'Save Changes' : 'Create Project';
            }

            setProjectValue('[data-project-action]', isEditing ? 'update_project' : 'add_project');
            setProjectValue('[data-project-id]', isEditing ? project?.id : '');
            setProjectValue('[data-project-name]', isEditing ? project?.project_name : '');
            setProjectValue('[data-project-quotation]', isEditing ? project?.quotation : '');
            setProjectValue('[data-project-start-date]', isEditing ? project?.start_date : '');
            setProjectValue('[data-project-deadline]', isEditing ? project?.deadline : '');
            setProjectValue('[data-project-client-name]', isEditing ? project?.client_name : '');
            setProjectValue('[data-project-mobile-no]', isEditing ? project?.mobile_no : '');
            setProjectValue('[data-project-email]', isEditing ? project?.email : '');
            setProjectValue('[data-project-address]', isEditing ? project?.address : '');
            setProjectValue('[data-project-description]', isEditing ? project?.description : '');
            resetProjectModules(isEditing ? project?.modules ?? [] : []);
        }

        function openProjectEdit(projectId) {
            const project = projectProfileMap.get(String(projectId));
            if (!project) return;

            setProjectModalMode('edit', project);
            openModalById('project-modal');
            projectModal?.querySelector('[data-project-name]')?.focus();
        }

        function projectDisplayValue(value, fallback = 'NA') {
            return value === null || value === undefined || String(value).trim() === '' ? fallback : String(value);
        }

        function setProjectViewText(selector, value, fallback = 'NA') {
            const target = projectViewModal?.querySelector(selector);
            if (target) {
                target.textContent = projectDisplayValue(value, fallback);
            }
        }

        function renderProjectViewModules(modules = []) {
            const target = projectViewModal?.querySelector('[data-project-view-modules]');
            if (!target) return;

            if (!Array.isArray(modules) || modules.length === 0) {
                target.textContent = 'NA';
                return;
            }

            target.innerHTML = modules.map(module => `
                <span>
                    <strong>${escapeHtml(module.module_name || module.name || 'Module')}</strong>
                    <em>${escapeHtml(module.module_amount_display || `₹${formatPlainMoney(module.module_amount || module.amount || 0)}`)}</em>
                </span>
            `).join('');
        }

        function openProjectView(projectId) {
            const project = projectProfileMap.get(String(projectId));
            if (!project || !projectViewModal) return;

            setProjectViewText('[data-project-view-name]', project.project_name);
            setProjectViewText('[data-project-view-client-subtitle]', `Client: ${projectDisplayValue(project.client_name)}`, 'Client: NA');
            setProjectViewText('[data-project-view-client]', project.client_name);
            setProjectViewText('[data-project-view-assigned]', project.assigned_to);
            setProjectViewText('[data-project-view-mobile]', project.mobile_no);
            setProjectViewText('[data-project-view-email]', project.email);
            setProjectViewText('[data-project-view-quotation]', project.quotation_display);
            setProjectViewText('[data-project-view-deadline]', project.deadline);
            setProjectViewText('[data-project-view-start]', project.start_date_display);
            setProjectViewText('[data-project-view-id]', project.id);
            setProjectViewText('[data-project-view-address]', project.address);
            setProjectViewText('[data-project-view-description]', project.description);
            renderProjectViewModules(project.modules);

            const status = projectViewModal.querySelector('[data-project-view-status]');
            if (status) {
                status.textContent = projectDisplayValue(project.status_label, 'Unassigned');
                status.className = `project-status-badge ${project.status_class || 'is-unassigned'}`;
            }

            openModalById('project-view-modal');
        }

        function closeProjectDeleteConfirm() {
            projectDeleteConfirmModal?.classList.add('hidden');
            projectDeleteConfirmModal?.classList.remove('flex');
            pendingProjectDeleteForm = null;
        }

        function openProjectDeleteConfirm(form, projectName) {
            pendingProjectDeleteForm = form;
            if (projectDeleteName) {
                projectDeleteName.textContent = projectName;
            }
            projectDeleteConfirmModal?.classList.remove('hidden');
            projectDeleteConfirmModal?.classList.add('flex');
        }

        projectModuleTrigger?.addEventListener('click', () => {
            setProjectModuleMenuOpen(projectModuleMenu?.classList.contains('hidden') ?? true);
        });

        projectModuleOptionsContainer?.addEventListener('change', event => {
            const checkbox = event.target.closest('[data-project-module-option]');
            if (!checkbox) return;

            const moduleId = checkbox.value === '' ? null : Number(checkbox.value);
            const moduleName = checkbox.dataset.moduleName || '';
            const existingIndex = selectedProjectModuleIndex(moduleId, moduleName);

            if (checkbox.checked) {
                if (existingIndex === -1) {
                    selectedProjectModules.push({
                        moduleId,
                        moduleName,
                        name: moduleName,
                        amount: ''
                    });
                    renderSelectedProjectModules();
                    openProjectModuleDetail(selectedProjectModules.length - 1);
                }
            } else if (existingIndex !== -1) {
                selectedProjectModules.splice(existingIndex, 1);
                renderSelectedProjectModules();
            }

            renderProjectModulePicker();
            updateProjectValueFromModules();
        });

        projectModuleSelected?.addEventListener('click', event => {
            const editButton = event.target.closest('[data-edit-project-module]');
            if (!editButton) return;
            openProjectModuleDetail(Number(editButton.dataset.editProjectModule));
        });

        projectModal?.querySelector('[data-project-module-add-toggle]')?.addEventListener('click', () => {
            projectModuleNew?.classList.toggle('hidden');
            if (!projectModuleNew?.classList.contains('hidden')) {
                projectModuleNewName?.focus();
            }
        });

        projectModal?.querySelector('[data-project-module-add]')?.addEventListener('click', () => {
            addProjectModuleOption(projectModuleNewName?.value);
        });

        projectModuleNewName?.addEventListener('keydown', event => {
            if (event.key === 'Enter') {
                event.preventDefault();
                addProjectModuleOption(projectModuleNewName.value);
            }
        });

        document.querySelectorAll('[data-module-detail-close]').forEach(button => {
            button.addEventListener('click', closeProjectModuleDetail);
        });

        projectModuleDetailModal?.addEventListener('click', event => {
            if (event.target === projectModuleDetailModal) {
                closeProjectModuleDetail();
            }
        });

        projectModuleDetailModal?.querySelector('[data-module-detail-save]')?.addEventListener('click', saveProjectModuleDetail);

        projectForm?.addEventListener('submit', event => {
            if (!validateProjectModulesBeforeSubmit()) {
                event.preventDefault();
            }
        });

        document.addEventListener('click', event => {
            if (!projectModulePicker || !projectModuleMenu) return;
            if (!projectModulePicker.contains(event.target)) {
                setProjectModuleMenuOpen(false);
            }
        });

        resetProjectModules([]);

        document.querySelectorAll('[data-open-modal]').forEach(button => {
            button.addEventListener('click', () => {
                const modal = document.getElementById(button.dataset.openModal);
                if (button.dataset.openModal === 'profile-modal') {
                    setProfileModalMode(button.dataset.profileOpenMode ?? 'view');
                }
                if (button.dataset.openModal === 'project-modal') {
                    setProjectModalMode('add');
                }
                modal.classList.remove('hidden');
                modal.classList.add('flex');
                const modalBody = modal.querySelector('.modal-body');
                if (modalBody) modalBody.scrollTop = 0;
            });
        });

        document.querySelectorAll('[data-profile-edit]').forEach(button => {
            button.addEventListener('click', () => setProfileModalMode('edit'));
        });

        document.querySelectorAll('[data-profile-cancel-edit]').forEach(button => {
            button.addEventListener('click', () => {
                setProfileModalMode('view');
                document.querySelector('#profile-modal .modal-body')?.scrollTo({ top: 0, behavior: 'smooth' });
            });
        });

        document.querySelectorAll('[data-close-modal]').forEach(button => {
            button.addEventListener('click', () => {
                const modal = document.getElementById(button.dataset.closeModal);
                modal.classList.add('hidden');
                modal.classList.remove('flex');
            });
        });

        document.querySelectorAll('.fixed.inset-0').forEach(modal => {
            modal.addEventListener('click', event => {
                if (event.target === modal) {
                    modal.classList.add('hidden');
                    modal.classList.remove('flex');
                }
            });
        });

        function openModalById(id) {
            const modal = document.getElementById(id);
            if (!modal) return;
            modal.classList.remove('hidden');
            modal.classList.add('flex');
            const modalBody = modal.querySelector('.modal-body');
            if (modalBody) modalBody.scrollTop = 0;
        }

        function valueOrDash(value, fallback = 'Not added') {
            return value === null || value === undefined || String(value).trim() === '' ? fallback : String(value);
        }

        function formatProfileDate(value) {
            if (!value) return 'Not added';
            const [year, month, day] = String(value).split('-').map(Number);
            if (!year || !month || !day) return value;
            return new Intl.DateTimeFormat('en-GB', {
                day: '2-digit',
                month: 'short',
                year: 'numeric'
            }).format(new Date(year, month - 1, day));
        }

        function formatCoinValue(value) {
            const number = Number(value) || 0;
            return new Intl.NumberFormat('en-IN', {
                minimumFractionDigits: Number.isInteger(number) ? 0 : 2,
                maximumFractionDigits: 2
            }).format(number);
        }

        function setAvatarContent(target, photoPath, fallbackText, altText) {
            if (!target) return;
            const src = String(photoPath || '').trim();
            if (src) {
                target.innerHTML = `<img src="${escapeHtml(src)}" alt="${escapeHtml(altText || 'Profile picture')}">`;
                return;
            }
            target.textContent = valueOrDash(fallbackText, 'E');
        }

        function setModalText(modal, selector, value) {
            const target = modal.querySelector(selector);
            if (target) target.textContent = value;
        }

        function openEmployeeView(employeeId) {
            const employee = employeeProfileMap.get(String(employeeId));
            const modal = document.getElementById('employee-view-modal');
            if (!employee || !modal) return;

            setAvatarContent(modal.querySelector('[data-view-avatar]'), employee.profile_photo, employee.initials, employee.name);
            setModalText(modal, '[data-view-name]', valueOrDash(employee.name));
            setModalText(modal, '[data-view-role]', valueOrDash(employee.employee_status_label));
            setModalText(modal, '[data-view-company-email]', valueOrDash(employee.company_email));
            setModalText(modal, '[data-view-personal-email]', valueOrDash(employee.personal_email));
            setModalText(modal, '[data-view-blood-group]', valueOrDash(employee.blood_group));
            setModalText(modal, '[data-view-marital-status]', valueOrDash(employee.marital_status));
            setModalText(modal, '[data-view-phone]', valueOrDash(employee.phone));
            setModalText(modal, '[data-view-address]', valueOrDash(employee.address));
            setModalText(modal, '[data-view-date-of-birth]', formatProfileDate(employee.date_of_birth));
            setModalText(modal, '[data-view-joining-date]', formatProfileDate(employee.joining_date));
            setModalText(modal, '[data-view-user-id]', valueOrDash(employee.user_id));
            setModalText(modal, '[data-view-employee-status]', valueOrDash(employee.employee_status_label));
            setModalText(modal, '[data-view-password]', valueOrDash(employee.plain_password, 'Not saved'));
            setModalText(modal, '[data-view-coins]', formatCoinValue(employee.coins));

            openModalById('employee-view-modal');
        }

        function setEditValue(modal, selector, value) {
            const target = modal.querySelector(selector);
            if (target) target.value = value ?? '';
        }

        function openEmployeeEdit(employeeId) {
            const employee = employeeProfileMap.get(String(employeeId));
            const modal = document.getElementById('employee-update-modal');
            if (!employee || !modal) return;

            setEditValue(modal, '[data-edit-employee-id]', employee.id);
            setEditValue(modal, '[data-edit-name]', employee.name);
            setEditValue(modal, '[data-edit-user-id]', employee.user_id);
            setEditValue(modal, '[data-edit-company-email]', employee.company_email);
            setEditValue(modal, '[data-edit-personal-email]', employee.personal_email);
            setEditValue(modal, '[data-edit-blood-group]', employee.blood_group);
            setEditValue(modal, '[data-edit-marital-status]', employee.marital_status);
            setEditValue(modal, '[data-edit-phone]', employee.phone);
            setEditValue(modal, '[data-edit-employee-status]', employee.employee_status);
            setEditValue(modal, '[data-edit-date-of-birth]', employee.date_of_birth);
            setEditValue(modal, '[data-edit-joining-date]', employee.joining_date);
            setEditValue(modal, '[data-edit-password]', employee.plain_password);
            setEditValue(modal, '[data-edit-address]', employee.address);
            setAvatarContent(modal.querySelector('[data-edit-profile-photo-preview]'), employee.profile_photo, employee.initials, employee.name);
            const photoInput = modal.querySelector('input[name="profile_photo"]');
            if (photoInput) photoInput.value = '';

            openModalById('employee-update-modal');
        }

        document.querySelectorAll('[data-employee-view]').forEach(button => {
            button.addEventListener('click', () => openEmployeeView(button.dataset.employeeView));
        });

        document.querySelectorAll('[data-employee-edit]').forEach(button => {
            button.addEventListener('click', () => openEmployeeEdit(button.dataset.employeeEdit));
        });

        document.querySelectorAll('[data-project-view]').forEach(button => {
            button.addEventListener('click', () => openProjectView(button.dataset.projectView));
        });

        document.querySelectorAll('[data-project-edit]').forEach(button => {
            button.addEventListener('click', () => openProjectEdit(button.dataset.projectEdit));
        });

        document.querySelectorAll('[data-project-delete-form]').forEach(form => {
            form.addEventListener('submit', event => {
                if (form.dataset.confirmed === 'true') {
                    return;
                }

                event.preventDefault();
                const row = form.closest('.project-row');
                const projectName = row?.querySelector('[data-project-name-display]')?.textContent?.trim() || 'this project';
                openProjectDeleteConfirm(form, projectName);
            });
        });

        projectDeleteConfirmButton?.addEventListener('click', () => {
            if (!pendingProjectDeleteForm) return;

            pendingProjectDeleteForm.dataset.confirmed = 'true';
            pendingProjectDeleteForm.submit();
        });

        document.querySelectorAll('[data-cancel-project-delete]').forEach(button => {
            button.addEventListener('click', closeProjectDeleteConfirm);
        });

        function wireSearch(inputId, rowSelector) {
            const input = document.getElementById(inputId);
            if (!input) return;
            input.addEventListener('input', () => {
                const term = input.value.toLowerCase();
                document.querySelectorAll(rowSelector).forEach(row => {
                    row.style.display = row.innerText.toLowerCase().includes(term) ? '' : 'none';
                });
            });
        }

        const employeeSearch = document.getElementById('employee-search');
        const employeeStatusFilter = document.getElementById('employee-status-filter');
        const employeeFilterEmpty = document.getElementById('employee-filter-empty');

        function filterEmployees() {
            const term = (employeeSearch?.value ?? '').toLowerCase();
            const activity = employeeStatusFilter?.value ?? 'active';
            let visibleCount = 0;

            document.querySelectorAll('.employee-row').forEach(row => {
                const matchesTerm = row.innerText.toLowerCase().includes(term);
                const matchesActivity = activity === 'all' || row.dataset.employeeActivity === activity;
                const isVisible = matchesTerm && matchesActivity;

                row.classList.toggle('hidden', !isVisible);

                if (isVisible) {
                    visibleCount += 1;
                    const serial = row.querySelector('[data-employee-serial]');
                    if (serial) serial.textContent = String(visibleCount);
                }
            });

            employeeFilterEmpty?.classList.toggle('hidden', visibleCount !== 0);
        }

        employeeSearch?.addEventListener('input', filterEmployees);
        employeeStatusFilter?.addEventListener('change', filterEmployees);
        filterEmployees();

        wireSearch('project-search', '.project-row');

        document.querySelectorAll('[data-auto-submit-photo]').forEach(input => {
            input.addEventListener('change', () => {
                if (input.files?.length > 0) {
                    input.form?.submit();
                }
            });
        });

        const assignSearch = document.getElementById('assign-project-search');
        const assignClientFilter = document.getElementById('assign-client-filter');

        function filterAssignableProjects() {
            const term = (assignSearch?.value ?? '').toLowerCase();
            const client = assignClientFilter?.value ?? '';

            document.querySelectorAll('.assignable-project-row').forEach(row => {
                const matchesTerm = row.innerText.toLowerCase().includes(term);
                const matchesClient = client === '' || row.dataset.client === client;
                row.style.display = matchesTerm && matchesClient ? '' : 'none';
            });
        }

        assignSearch?.addEventListener('input', filterAssignableProjects);
        assignClientFilter?.addEventListener('change', filterAssignableProjects);
        document.getElementById('assign-show-all')?.addEventListener('click', () => {
            if (assignSearch) assignSearch.value = '';
            if (assignClientFilter) assignClientFilter.value = '';
            filterAssignableProjects();
        });

        const assignmentProjectSelect = document.getElementById('assignment-project-select');
        const assignmentEmployeePicker = document.getElementById('assignment-employee-picker');
        const assignmentEmployeeTrigger = document.getElementById('assignment-employee-trigger');
        const assignmentEmployeeDropdown = document.getElementById('assignment-employee-dropdown');
        const assignmentEmployeeSummary = document.getElementById('assignment-employee-summary');
        const assignmentEmployeeCheckboxes = [...document.querySelectorAll('.assignment-employee-checkbox')];
        const assignmentStartDate = document.getElementById('assignment-start-date');
        const assignmentStartTime = document.getElementById('assignment-start-time');
        const assignmentDeadline = document.getElementById('assignment-deadline');
        const assignmentPreviewCopy = document.getElementById('assignment-preview-copy');
        const assignmentPreviewRow = document.getElementById('assignment-preview-row');
        const assignmentPreviewEmpty = document.getElementById('assignment-preview-empty');
        const assignmentPreviewStatus = document.getElementById('assignment-preview-status');
        const assignmentPreviewProject = document.getElementById('assignment-preview-project');
        const assignmentPreviewEmployees = document.getElementById('assignment-preview-employees');
        const assignmentPreviewStart = document.getElementById('assignment-preview-start');
        const assignmentPreviewDeadline = document.getElementById('assignment-preview-deadline');
        const assignmentPreviewSprint = document.getElementById('assignment-preview-sprint');

        function getSelectedAssignmentEmployees() {
            const selectedIds = assignmentEmployeeCheckboxes
                .filter(checkbox => checkbox.checked)
                .map(checkbox => Number(checkbox.value));

            return assignmentEmployees.filter(employee => selectedIds.includes(employee.id));
        }

        function escapeHtml(value) {
            return String(value).replace(/[&<>"']/g, character => ({
                '&': '&amp;',
                '<': '&lt;',
                '>': '&gt;',
                '"': '&quot;',
                "'": '&#039;'
            }[character]));
        }

        function updateAssignmentEmployeeSummary() {
            if (!assignmentEmployeeSummary) return;

            const selectedEmployees = getSelectedAssignmentEmployees();
            const selectedNames = selectedEmployees.map(employee => employee.name);
            const visibleNames = selectedNames.slice(0, 2).join(', ');

            assignmentEmployeeSummary.textContent = selectedNames.length === 0
                ? 'Select employees...'
                : selectedNames.length <= 2
                    ? visibleNames
                    : `${visibleNames} +${selectedNames.length - 2}`;
            assignmentEmployeeSummary.title = selectedNames.join(', ');
            assignmentEmployeeSummary.classList.toggle('text-slate-400', selectedEmployees.length === 0);
            assignmentEmployeeSummary.classList.toggle('text-slate-700', selectedEmployees.length > 0);
        }

        function setAssignmentEmployeeDropdownOpen(isOpen) {
            if (!assignmentEmployeeDropdown) return;
            assignmentEmployeeDropdown.classList.toggle('hidden', !isOpen);
            assignmentEmployeeTrigger?.setAttribute('aria-expanded', String(isOpen));
        }

        function updateAssignmentSprintLink(selectedProject, selectedEmployees) {
            if (!assignmentPreviewSprint) return;

            const canOpen = Boolean(selectedProject);
            assignmentPreviewSprint.classList.toggle('is-disabled', !canOpen);
            assignmentPreviewSprint.setAttribute('aria-disabled', String(!canOpen));
            assignmentPreviewSprint.title = canOpen ? 'Configure sprint' : 'Choose a project first';

            if (!canOpen) {
                assignmentPreviewSprint.href = '#';
                return;
            }

            const params = new URLSearchParams({
                project_id: String(selectedProject.id),
                mode: 'edit'
            });
            assignmentPreviewSprint.href = `sprint_config.php?${params.toString()}`;
        }

        function renderAssignmentPreview() {
            if (!assignmentPreviewRow || !assignmentPreviewEmpty) return;

            const selectedProject = assignmentProjects.find(project => project.id === Number(assignmentProjectSelect?.value));
            const selectedEmployees = getSelectedAssignmentEmployees();
            const hasCoreSelection = Boolean(selectedProject);
            const hasCompleteSchedule = Boolean(assignmentStartDate?.value && assignmentStartTime?.value && assignmentDeadline?.value);

            updateAssignmentSprintLink(selectedProject, selectedEmployees);
            assignmentPreviewRow.classList.toggle('hidden', !hasCoreSelection);
            assignmentPreviewEmpty.classList.toggle('hidden', hasCoreSelection);

            if (!hasCoreSelection) {
                if (assignmentPreviewCopy) {
                    assignmentPreviewCopy.textContent = 'Select a project and schedule to see the preview.';
                }
                return;
            }

            if (assignmentPreviewCopy) {
                assignmentPreviewCopy.textContent = hasCompleteSchedule
                    ? 'Review the assignment before saving.'
                    : 'Add the schedule to finish the assignment.';
            }

            if (assignmentPreviewStatus) {
                assignmentPreviewStatus.textContent = hasCompleteSchedule ? 'Ready to save' : 'In progress';
                assignmentPreviewStatus.classList.toggle('is-ready', hasCompleteSchedule);
            }

            if (assignmentPreviewProject) {
                assignmentPreviewProject.textContent = selectedProject.name;
            }

            if (assignmentPreviewEmployees) {
                const visibleEmployees = selectedEmployees.slice(0, 3);
                const hiddenCount = selectedEmployees.length - visibleEmployees.length;
                const avatars = visibleEmployees
                    .map(employee => `<span class="assignment-preview-avatar" title="${escapeHtml(employee.name)}">${escapeHtml(employee.name.split(/\\s+/).map(part => part[0]).slice(0, 2).join('').toUpperCase())}</span>`)
                    .join('');
                const more = hiddenCount > 0
                    ? `<span class="assignment-preview-avatar assignment-preview-more">+${hiddenCount}</span>`
                    : '';
                const names = selectedEmployees.map(employee => employee.name).join(', ');

                assignmentPreviewEmployees.innerHTML = `
                    <span class="assignment-preview-avatars">${avatars}${more}</span>
                    <span class="assignment-preview-names">${escapeHtml(names)}</span>
                `;
            }

            if (assignmentPreviewStart) {
                const startDate = assignmentStartDate?.value || '—';
                const startTime = assignmentStartTime?.value || '—';
                assignmentPreviewStart.textContent = `${startDate} ${startTime}`;
            }

            if (assignmentPreviewDeadline) {
                assignmentPreviewDeadline.textContent = assignmentDeadline?.value || '—';
            }
        }

        assignmentEmployeeTrigger?.addEventListener('click', () => {
            setAssignmentEmployeeDropdownOpen(assignmentEmployeeDropdown?.classList.contains('hidden') ?? true);
        });

        assignmentPreviewSprint?.addEventListener('click', event => {
            if (assignmentPreviewSprint.getAttribute('aria-disabled') === 'true') {
                event.preventDefault();
            }
        });

        assignmentEmployeeCheckboxes.forEach(checkbox => {
            checkbox.addEventListener('change', () => {
                updateAssignmentEmployeeSummary();
                renderAssignmentPreview();
            });
        });

        [assignmentProjectSelect, assignmentStartDate, assignmentStartTime, assignmentDeadline].forEach(input => {
            input?.addEventListener('input', () => {
                if (input === assignmentStartDate && assignmentDeadline) {
                    assignmentDeadline.min = assignmentStartDate.value;
                }
                renderAssignmentPreview();
            });
        });

        document.addEventListener('click', event => {
            if (!assignmentEmployeePicker || !assignmentEmployeeDropdown) return;
            if (!assignmentEmployeePicker.contains(event.target)) {
                setAssignmentEmployeeDropdownOpen(false);
            }
        });

        updateAssignmentEmployeeSummary();
        renderAssignmentPreview();

        document.querySelectorAll('[data-name-field]').forEach(input => {
            input.addEventListener('input', () => {
                input.value = input.value.replace(/[^\p{L}\p{M}\s.'-]/gu, '').replace(/\s{2,}/g, ' ');
            });
        });

        document.querySelectorAll('[data-mobile-field]').forEach(input => {
            input.addEventListener('input', () => {
                input.value = input.value.replace(/\D/g, '').slice(0, 10);
            });
        });

        function exportTable(tableId, filename) {
            const rows = [...document.querySelectorAll(`#${tableId} tr`)]
                .map(row => [...row.children].map(cell => `"${cell.innerText.replace(/"/g, '""')}"`).join(','))
                .join('\n');
            const blob = new Blob([rows], { type: 'text/csv;charset=utf-8;' });
            const link = document.createElement('a');
            link.href = URL.createObjectURL(blob);
            link.download = filename;
            link.click();
            URL.revokeObjectURL(link.href);
        }

        document.querySelectorAll('[data-export]').forEach(button => {
            button.addEventListener('click', () => {
                const type = button.dataset.export;
                exportTable(`${type}-table`, `${type}.csv`);
            });
        });

        const empDropdownBtn = document.getElementById('employee-dropdown-button');
        const empDropdownMenu = document.getElementById('employee-dropdown-menu');
        const empSearchInput = document.getElementById('employee-dropdown-search');
        const empCloseBtn = document.getElementById('employee-dropdown-close');
        const empListItems = document.querySelectorAll('.employee-list-items li[data-id]');
        const empEmptyMsg = document.getElementById('employee-dropdown-empty');
        const empDropdownLabel = document.getElementById('employee-dropdown-label');
        const empContainer = document.getElementById('employee-dropdown-container');
        const assignmentForm = document.getElementById('assignment-form');
       
        let selectedEmployees = new Map();

        function toggleEmpDropdown(forceClose = false) {
            if (forceClose || !empDropdownMenu.classList.contains('hidden')) {
                empDropdownMenu.classList.add('hidden');
                empDropdownBtn.classList.remove('ring-2', 'border-indigo-500', 'ring-indigo-500');
            } else {
                empDropdownMenu.classList.remove('hidden');
                empDropdownBtn.classList.add('ring-2', 'border-indigo-500', 'ring-indigo-500');
                setTimeout(() => empSearchInput.focus(), 50);
            }
        }

        if (empDropdownBtn) {
            empDropdownBtn.addEventListener('click', () => toggleEmpDropdown());
            empCloseBtn.addEventListener('click', () => toggleEmpDropdown(true));

            empSearchInput.addEventListener('input', (e) => {
                const term = e.target.value.toLowerCase();
                let visibleCount = 0;
                empListItems.forEach(li => {
                    const name = li.getAttribute('data-name').toLowerCase();
                    if (name.includes(term)) {
                        li.style.display = '';
                        visibleCount++;
                    } else {
                        li.style.display = 'none';
                    }
                });
                empEmptyMsg.style.display = visibleCount === 0 ? 'block' : 'none';
            });

            function updateEmployeeSelection() {
                empContainer.querySelectorAll('input[name="employee_ids[]"]').forEach(el => el.remove());
               
                if (selectedEmployees.size === 0) {
                    empDropdownLabel.textContent = 'Choose an employee...';
                    empDropdownLabel.classList.remove('text-slate-800', 'font-medium');
                } else {
                    empDropdownLabel.textContent = Array.from(selectedEmployees.values()).join(', ');
                    empDropdownLabel.classList.add('text-slate-800', 'font-medium');
                   
                    selectedEmployees.forEach((name, id) => {
                        const input = document.createElement('input');
                        input.type = 'hidden';
                        input.name = 'employee_ids[]';
                        input.value = id;
                        empContainer.appendChild(input);
                    });
                }
                lucide.createIcons();
            }

            empListItems.forEach(li => {
                li.addEventListener('click', (e) => {
                    e.stopPropagation();
                    const id = li.getAttribute('data-id');
                    const name = li.getAttribute('data-name');
                   
                    if (selectedEmployees.has(id)) {
                        selectedEmployees.delete(id);
                        li.classList.remove('bg-indigo-50');
                        const checkIcon = li.querySelector('.check-icon');
                        if (checkIcon) checkIcon.classList.add('hidden');
                    } else {
                        selectedEmployees.set(id, name);
                        li.classList.add('bg-indigo-50');
                        const checkIcon = li.querySelector('.check-icon');
                        if (checkIcon) checkIcon.classList.remove('hidden');
                    }
                   
                    updateEmployeeSelection();
                });
            });

            document.addEventListener('click', (e) => {
                const container = document.getElementById('employee-dropdown-container');
                if (container && !container.contains(e.target)) {
                    toggleEmpDropdown(true);
                }
            });
           
            if (assignmentForm) {
                assignmentForm.addEventListener('submit', (e) => {
                    if (selectedEmployees.size === 0) {
                        e.preventDefault();
                        alert('Please choose at least one employee.');
                    }
                });
            }
        }

        // Mobile Sidebar Toggle
        const sidebar = document.getElementById('admin-sidebar');
        const overlay = document.querySelector('.sidebar-overlay');
        const toggles = document.querySelectorAll('.mobile-sidebar-toggle');

        function toggleSidebar() {
            sidebar?.classList.toggle('is-open');
            overlay?.classList.toggle('is-active');
        }

        toggles.forEach(toggle => {
            toggle.addEventListener('click', toggleSidebar);
        });

        overlay?.addEventListener('click', toggleSidebar);

        const adminChatBadge = document.querySelector('[data-admin-chat-badge]');

        window.addEventListener('message', event => {
            if (event.origin !== window.location.origin || !event.data) return;

            if (event.data.type === 'chat-unread-count' && adminChatBadge) {
                const unread = Number(event.data.unread || 0);
                adminChatBadge.textContent = unread > 99 ? '99+' : String(unread);
                adminChatBadge.classList.toggle('hidden', unread <= 0);
            }
        });

        lucide.createIcons();
    </script>
</body>
</html>
