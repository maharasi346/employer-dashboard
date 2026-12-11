<?php
session_start();

if (isset($_SESSION['user_id'])) {
    header('Location: ' . (($_SESSION['role'] ?? '') === 'admin' ? 'admin_dashboard.php' : 'employee_dashboard.php'));
    exit();
}

$error_message = isset($_GET['error'])
    ? htmlspecialchars($_GET['error'], ENT_QUOTES, 'UTF-8')
    : '';
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <link rel="icon" type="image/png" href="assets/logo.png">
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Roriri Software Solutions Dashboard - Login</title>
    <link rel="stylesheet" href="app.css">
    <style>
        /* Exact layout matching the provided example */
        body, html {
            margin: 0; padding: 0; box-sizing: border-box; height: 100%; width: 100%;
            font-family: -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, Helvetica, Arial, sans-serif;
            overflow: hidden;
        }
        .full-layout {
            display: flex; height: 100vh; width: 100vw; background: white;
        }
        .layout-left {
            display: none;
        }
        .layout-right {
            flex: 1; display: flex; align-items: center; justify-content: center; background-color: #f8fafc; position: relative;
            padding: 1rem;
        }
        
        /* Floating Card inside the right side */
        .login-card {
            background: white;
            width: 100%; max-width: 400px;
            padding: 3rem 2.5rem;
            border-radius: 1.5rem;
            box-shadow: 0 20px 40px rgba(0,0,0,0.08);
            border-top: 6px solid #4f46e5;
        }
        
        @media (min-width: 768px) {
            .layout-left {
                display: block; flex: 1.1; position: relative; background-color: #0f172a; overflow: hidden;
            }
            .layout-right {
                flex: 0.9; background-color: #ffffff;
            }
            /* Add an inner shadow to the image to blend it nicely */
            .layout-left::after {
                content: ''; position: absolute; inset: 0; background: linear-gradient(to right, rgba(0,0,0,0.3) 0%, rgba(0,0,0,0.7) 100%); pointer-events: none;
            }
        }

        .left-bg-img {
            width: 100%; height: 100%; object-fit: cover; opacity: 0.9;
        }
        .left-content {
            position: absolute; bottom: 12%; left: 10%; max-width: 80%; color: white; z-index: 10;
        }
        .left-title {
            font-size: 3.5rem; font-family: Georgia, serif; line-height: 1.1; margin-bottom: 1.5rem; letter-spacing: -0.02em;
        }
        .left-subtitle {
            font-size: 1.1rem; color: #e2e8f0; line-height: 1.6; max-width: 85%;
        }
        
        /* Form Styles matching the example */
        .logo-container {
            text-align: center; margin-bottom: 2rem;
        }
        .logo-container img {
            max-height: 50px; width: auto; margin: 0 auto;
        }
        .portal-title {
            text-align: center; font-family: Georgia, serif; font-size: 1.75rem; color: #1e293b; margin-top: 1rem; margin-bottom: 2.5rem;
        }
        .form-group {
            margin-bottom: 1.5rem;
        }
        .form-label {
            display: block; font-size: 0.7rem; font-weight: 700; text-transform: uppercase; letter-spacing: 0.1em; color: #94a3b8; margin-bottom: 0.5rem;
        }
        .form-input-wrapper {
            position: relative;
            background-color: #eff6ff; /* light blue */
            border-radius: 0.25rem;
            overflow: hidden;
        }
        .form-input {
            width: 100%; background: transparent; border: none; border-bottom: 2px solid transparent; padding: 1rem 1rem 1rem 2.8rem; font-size: 0.9rem; color: #1e293b; outline: none; transition: border-color 0.2s; box-sizing: border-box; font-weight: 500;
        }
        .form-input:focus {
            border-bottom-color: #4f46e5;
        }
        .input-icon {
            position: absolute; left: 1rem; top: 50%; transform: translateY(-50%); color: #eab308; /* Yellow/Gold icon matching example */
        }
        .submit-btn {
            width: 100%; background-color: #eab308; /* Yellow/Gold button to match example perfectly */ color: #1e293b; border: none; padding: 1rem; font-weight: 800; text-transform: uppercase; letter-spacing: 0.1em; border-radius: 0.5rem; cursor: pointer; transition: transform 0.1s, box-shadow 0.1s; font-size: 0.9rem; margin-top: 1rem;
        }
        .submit-btn:hover {
            transform: translateY(-2px); box-shadow: 0 4px 12px rgba(234, 179, 8, 0.3);
        }
        .error-msg {
            background-color: #fef2f2; border-left: 4px solid #ef4444; color: #991b1b; padding: 1rem; border-radius: 0.25rem; margin-bottom: 1.5rem; font-size: 0.85rem;
        }
    </style>
</head>
<body>
    <div class="full-layout">
        
        <!-- Left Side: Image and Text -->
        <div class="layout-left">
            <img src="assets/login-illustration.png" alt="Dashboard Cover" class="left-bg-img">
            <div class="left-content">
                <h1 class="left-title">IT Management<br><span style="color: #eab308; font-style: italic;">Excellence</span></h1>
                <p class="left-subtitle">Welcome back to the command center. Manage your team, IT resources, and digital workflows seamlessly.</p>
            </div>
        </div>

        <!-- Right Side: Login Form -->
        <div class="layout-right">
            <div class="login-card">
                
                <div class="logo-container">
                    <img src="assets/logo (1).png" alt="Roriri Software Solutions">
                    <h2 class="portal-title">Login Portal</h2>
                </div>

                <?php if ($error_message !== ''): ?>
                    <div class="error-msg">
                        <strong>Login failed:</strong> <?= $error_message; ?>
                    </div>
                <?php endif; ?>

                <form method="POST" action="login_handler.php">
                    <div class="form-group">
                        <label for="user_id" class="form-label">Username</label>
                        <div class="form-input-wrapper">
                            <svg class="input-icon" width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round"><path d="M20 21v-2a4 4 0 0 0-4-4H8a4 4 0 0 0-4 4v2"></path><circle cx="12" cy="7" r="4"></circle></svg>
                            <input type="text" id="user_id" name="user_id" placeholder="Enter your User ID" required class="form-input">
                        </div>
                    </div>

                    <div class="form-group">
                        <label for="password" class="form-label">Password</label>
                        <div class="form-input-wrapper">
                            <svg class="input-icon" width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round"><rect x="3" y="11" width="18" height="11" rx="2" ry="2"></rect><path d="M7 11V7a5 5 0 0 1 10 0v4"></path></svg>
                            <input type="password" id="password" name="password" placeholder="Enter your password" required class="form-input">
                        </div>
                    </div>

                    <button type="submit" class="submit-btn">Sign In</button>
                </form>
            </div>
        </div>
        
    </div>
</body>
</html>
