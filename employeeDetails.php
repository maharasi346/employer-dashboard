<?php
require_once 'auth_guard.php';
require_once 'db.php';
require_once 'profile_photo.php';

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

function redirectToEmployee(int $employeeId): void
{
    header('Location: employeeDetails.php?id=' . $employeeId);
    exit();
}

$employeeId = filter_input(INPUT_GET, 'id', FILTER_VALIDATE_INT) ?: 0;

if ($employeeId <= 0) {
    header('Location: admin_dashboard.php?view=employees');
    exit();
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $token = $_POST['csrf_token'] ?? '';
    $action = $_POST['action'] ?? '';

    if (!hash_equals($_SESSION['csrf_token'], $token)) {
        $_SESSION['flash'] = ['type' => 'error', 'message' => 'Security token expired. Try again.'];
        redirectToEmployee($employeeId);
    }

    if ($action === 'update_profile_photo') {
        try {
            $photoStmt = $pdo->prepare("SELECT profile_photo FROM employee_people WHERE id = ? LIMIT 1");
            $photoStmt->execute([$employeeId]);
            $currentEmployee = $photoStmt->fetch();

            if (!$currentEmployee) {
                $_SESSION['flash'] = ['type' => 'error', 'message' => 'Employee not found.'];
                redirectToEmployee($employeeId);
            }

            $profilePhoto = profilePhotoUpload(
                'profile_photo',
                'employee-' . $employeeId,
                (string) ($currentEmployee['profile_photo'] ?? '')
            );

            if ($profilePhoto === (string) ($currentEmployee['profile_photo'] ?? '')) {
                $_SESSION['flash'] = ['type' => 'error', 'message' => 'Choose a profile picture first.'];
                redirectToEmployee($employeeId);
            }

            $stmt = $pdo->prepare("UPDATE person SET profile_photo = ? WHERE id = ?");
            $stmt->execute([$profilePhoto, $employeeId]);

            $_SESSION['flash'] = ['type' => 'success', 'message' => 'Employee profile picture updated.'];
        } catch (Throwable $e) {
            $_SESSION['flash'] = ['type' => 'error', 'message' => $e->getMessage()];
        }

        redirectToEmployee($employeeId);
    }

    if ($action === 'update_password') {
        $plainPassword = trim((string) ($_POST['plain_password'] ?? ''));

        if (strlen($plainPassword) < 6 || strlen($plainPassword) > 50) {
            $_SESSION['flash'] = ['type' => 'error', 'message' => 'Password must be 6 to 50 characters.'];
            redirectToEmployee($employeeId);
        }

        $stmt = $pdo->prepare("
            UPDATE person p
            INNER JOIN employee_profile ep ON ep.person_id = p.id
            SET p.password_hash = ?,
                ep.plain_password = ?
            WHERE p.id = ?
        ");
        $stmt->execute([password_hash($plainPassword, PASSWORD_DEFAULT), $plainPassword, $employeeId]);

        $_SESSION['flash'] = ['type' => 'success', 'message' => 'Employee password updated.'];
        redirectToEmployee($employeeId);
    }
}

$employeeStmt = $pdo->prepare("
    SELECT id, name, phone, email, personal_email, blood_group, marital_status, profile_photo, address, date_of_birth, joining_date, user_id, plain_password, coins, employee_status, created_at
    FROM employee_people
    WHERE id = ?
");
$employeeStmt->execute([$employeeId]);
$employee = $employeeStmt->fetch();

if (!$employee) {
    header('Location: admin_dashboard.php?view=employees');
    exit();
}

$flash = $_SESSION['flash'] ?? null;
unset($_SESSION['flash']);
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <link rel="icon" type="image/png" href="assets/logo.png">
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Employee/View</title>
    <link rel="stylesheet" href="app.css?v=<?= e((string) filemtime(__DIR__ . '/app.css')); ?>">
    <script src="https://unpkg.com/lucide@latest"></script>
    <style>
        body {
            min-height: 100vh;
            background: #f7f9fc;
            color: #0f172a;
            font-family: "Plus Jakarta Sans", "Segoe UI", Arial, sans-serif;
        }

        .employee-detail-page {
            width: min(100% - 2rem, 70rem);
            margin: 0 auto;
            padding: 3.75rem 0 3rem;
        }

        .employee-page-heading {
            display: flex;
            align-items: flex-end;
            justify-content: space-between;
            gap: 1rem;
            margin-bottom: 1.75rem;
        }

        .employee-page-heading h1 {
            margin: .35rem 0 0;
            color: #0f172a;
            font-size: 1.55rem;
            font-weight: 800;
        }

        .employee-back-link {
            display: inline-flex;
            align-items: center;
            justify-content: center;
            width: 2.4rem;
            height: 2.4rem;
            border: 1px solid #dce3ec;
            border-radius: .5rem;
            background: #fff;
            color: #475569;
            font-size: 1.25rem;
            font-weight: 700;
            text-decoration: none;
        }

        .employee-password-button,
        .employee-password-save {
            display: inline-flex;
            align-items: center;
            justify-content: center;
            gap: .45rem;
            border: 0;
            border-radius: .35rem;
            background: #0f6fbf;
            padding: .62rem 1rem;
            color: #fff;
            font-size: .86rem;
            font-weight: 700;
            box-shadow: 0 10px 22px rgba(15, 111, 191, .18);
            transition: background-color .18s ease, transform .18s ease;
        }

        .employee-password-button:hover,
        .employee-password-save:hover {
            background: #0b5f9f;
            transform: translateY(-1px);
        }

        .employee-profile-layout {
            display: grid;
            align-items: stretch;
            grid-template-columns: minmax(16rem, 20rem) minmax(0, 1fr);
            gap: 1rem;
        }

        .employee-summary-card,
        .employee-info-card {
            border: 1px solid #dce3ec;
            border-radius: .25rem;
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
            width: 4.8rem;
            height: 4.8rem;
            align-items: center;
            justify-content: center;
            border-radius: 50%;
            background: #06131d;
            color: #fff;
        }

        .employee-avatar-circle svg {
            width: 3.35rem;
            height: 3.35rem;
            stroke-width: 1.75;
        }

        .employee-avatar-circle img {
            width: 100%;
            height: 100%;
            border-radius: inherit;
            object-fit: cover;
        }

        .employee-photo-form {
            margin: 0;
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
            min-height: 23.5rem;
            padding: 1.7rem 2rem;
        }

        .employee-info-inner {
            display: flex;
            height: 100%;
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

        .employee-flash {
            margin-bottom: 1rem;
            border-radius: .5rem;
            padding: .8rem 1rem;
            font-size: .9rem;
            font-weight: 700;
        }

        .employee-flash.success {
            border: 1px solid #a7f3d0;
            background: #ecfdf5;
            color: #065f46;
        }

        .employee-flash.error {
            border: 1px solid #fecdd3;
            background: #fff1f2;
            color: #9f1239;
        }

        .password-modal-card {
            width: min(100%, 28rem);
            border-radius: .7rem;
            background: #fff;
            box-shadow: 0 25px 60px rgba(15, 23, 42, .25);
        }

        .password-modal-card header {
            display: flex;
            align-items: center;
            justify-content: space-between;
            gap: 1rem;
            border-bottom: 1px solid #e2e8f0;
            padding: 1.1rem 1.25rem;
        }

        .password-modal-card h2 {
            margin: 0;
            color: #0f172a;
            font-size: 1.05rem;
            font-weight: 800;
        }

        .password-modal-card form {
            padding: 1.25rem;
        }

        .password-modal-card label {
            display: block;
            margin-bottom: .45rem;
            color: #334155;
            font-size: .84rem;
            font-weight: 800;
        }

        .password-modal-card input {
            width: 100%;
            border: 1px solid #dce3ec;
            border-radius: .45rem;
            padding: .72rem .85rem;
            outline: none;
        }

        .password-modal-actions {
            display: flex;
            justify-content: flex-end;
            gap: .75rem;
            margin-top: 1.1rem;
        }

        .employee-cancel-button {
            border: 1px solid #dce3ec;
            border-radius: .35rem;
            background: #fff;
            padding: .62rem 1rem;
            color: #334155;
            font-size: .86rem;
            font-weight: 700;
        }

        @media (max-width: 900px) {
            .employee-detail-page {
                padding-top: 1.5rem;
            }

            .employee-page-heading {
                align-items: flex-start;
                flex-direction: column;
            }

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
<body class="admin-shell bg-white text-slate-800">
    <div class="flex min-h-screen">
        <aside class="app-sidebar hidden w-64 flex-col border-r border-slate-200 bg-white lg:flex">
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
                <a href="admin_dashboard.php?view=employees" class="nav-button sidebar-nav-link w-full rounded-lg bg-indigo-50 px-4 py-3 text-left text-sm font-medium transition">
                    <span class="inline-flex items-center gap-3"><i data-lucide="users" class="h-5 w-5"></i>Employees</span>
                </a>
                <a href="admin_dashboard.php?view=projects" class="nav-button sidebar-nav-link w-full rounded-lg px-4 py-3 text-left text-sm font-medium transition">
                    <span class="inline-flex items-center gap-3"><i data-lucide="briefcase-business" class="h-5 w-5"></i>Projects</span>
                </a>
                <a href="admin_dashboard.php?view=assign" class="nav-button sidebar-nav-link w-full rounded-lg px-4 py-3 text-left text-sm font-medium transition">
                    <span class="inline-flex items-center gap-3"><i data-lucide="clipboard-check" class="h-5 w-5"></i>Project Assignment</span>
                </a>
            </nav>

            <div class="border-t border-slate-200 p-4">
                <a href="logout.php" class="inline-flex items-center gap-2 text-sm font-medium text-slate-600 transition hover:text-indigo-600">
                    <i data-lucide="log-out" class="h-4 w-4"></i>Logout
                </a>
            </div>
        </aside>

        <div class="app-content flex min-h-screen flex-1 flex-col">
            <main class="employee-detail-page">
        <div class="employee-page-heading">
            <div>
                <a href="admin_dashboard.php?view=employees" class="employee-back-link" aria-label="Previous page" title="Previous page">
                    <span aria-hidden="true">&larr;</span>
                </a>
                <h1>Employee/View</h1>
            </div>
            <button type="button" class="employee-password-button" data-password-open>
                <i data-lucide="key-round" class="h-4 w-4"></i>Edit Password
            </button>
        </div>

        <?php if ($flash): ?>
            <div class="employee-flash <?= e($flash['type'] === 'success' ? 'success' : 'error'); ?>">
                <?= e($flash['message']); ?>
            </div>
        <?php endif; ?>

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
                            <dt>Emp Status</dt>
                            <dd><?= e(employeeStatusLabel((string) ($employee['employee_status'] ?? 'Employee'))); ?></dd>
                        </div>
                        <div class="employee-detail-row">
                            <dt>Password</dt>
                            <dd><?= e(valueOrFallback($employee['plain_password'], 'Not saved')); ?></dd>
                        </div>
                    </dl>
                </div>
            </article>
        </section>
            </main>
        </div>
    </div>

    <div id="password-modal" class="fixed inset-0 z-50 hidden items-center justify-center bg-slate-900/50 p-4 backdrop-blur-sm">
        <div class="password-modal-card">
            <header>
                <h2>Edit Password</h2>
                <button type="button" class="employee-cancel-button" data-password-close aria-label="Close password modal">
                    <i data-lucide="x" class="h-4 w-4"></i>
                </button>
            </header>
            <form method="POST">
                <input type="hidden" name="csrf_token" value="<?= e($_SESSION['csrf_token']); ?>">
                <input type="hidden" name="action" value="update_password">

                <label for="plain_password">New Password</label>
                <input id="plain_password" name="plain_password" type="text" minlength="6" maxlength="50" required value="<?= e((string) ($employee['plain_password'] ?? '')); ?>">

                <div class="password-modal-actions">
                    <button type="button" class="employee-cancel-button" data-password-close>Cancel</button>
                    <button class="employee-password-save">Save Password</button>
                </div>
            </form>
        </div>
    </div>

    <script>
        const passwordModal = document.getElementById('password-modal');

        function setPasswordModalOpen(isOpen) {
            passwordModal?.classList.toggle('hidden', !isOpen);
            passwordModal?.classList.toggle('flex', isOpen);

            if (isOpen) {
                window.setTimeout(() => document.getElementById('plain_password')?.focus(), 80);
            }
        }

        document.querySelector('[data-password-open]')?.addEventListener('click', () => setPasswordModalOpen(true));
        document.querySelectorAll('[data-password-close]').forEach(button => {
            button.addEventListener('click', () => setPasswordModalOpen(false));
        });
        passwordModal?.addEventListener('click', event => {
            if (event.target === passwordModal) setPasswordModalOpen(false);
        });

        document.querySelectorAll('[data-auto-submit-photo]').forEach(input => {
            input.addEventListener('change', () => {
                if (input.files?.length > 0) {
                    input.form?.submit();
                }
            });
        });

        window.lucide?.createIcons();
    </script>
</body>
</html>
