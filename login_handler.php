<?php
/**
 * Login Handler Script
 * This script processes login submissions for both admins and employees.
 * It verifies credentials against the database and sets appropriate sessions.
 * 
 * UPDATED: Uses centralized utilities for security and logging
 */

// Initialize error handling and logging
require_once 'error_handler.php';
initializeErrorHandling();

// Start the session (with security headers)
session_start();

// Regenerate session ID for security
session_regenerate_id(true);

// Include the database connection and utilities
require_once 'db.php';
require_once 'password_utils.php';  // Use secure password verification
require_once 'common_utils.php';    // String utilities

/**
 * Authenticate admin credentials
 */
function authenticateAdmin($pdo, $user_id, $password) {
    try {
        // Query admin_people table (created by migration)
        $stmt = $pdo->prepare("
            SELECT ap.id, ap.username, ap.password_hash
            FROM admin_people ap
            WHERE ap.username = ?
            LIMIT 1
        ");
        $stmt->execute([$user_id]);
        $admin = $stmt->fetch(PDO::FETCH_ASSOC);

        if ($admin) {
            // Use secure password verification
            if (verifyPassword($password, $admin['password_hash'])) {
                // Check if password needs rehashing (algorithm updated)
                if (passwordNeedsRehash($admin['password_hash'])) {
                    $new_hash = hashPassword($password);
                    $update_stmt = $pdo->prepare("UPDATE admin_people SET password_hash = ? WHERE id = ?");
                    $update_stmt->execute([$new_hash, $admin['id']]);
                    logInfo('Admin password rehashed due to algorithm update', ['admin_id' => $admin['id']]);
                }
                
                // Set session variables for admin
                $_SESSION['user_id'] = $admin['id'];
                $_SESSION['role'] = 'admin';
                $_SESSION['username'] = $admin['username'];
                $_SESSION['login_time'] = time();
                $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
                
                logAuthenticationAttempt($user_id, true);
                logInfo('Admin login successful', ['admin_id' => $admin['id'], 'username' => $user_id]);
                return true;
            } else {
                logAuthenticationAttempt($user_id, false, 'Invalid password');
                return false;
            }
        } else {
            logAuthenticationAttempt($user_id, false, 'Admin account not found');
            return false;
        }
    } catch (PDOException $e) {
        logError("Admin authentication error", ['error' => $e->getMessage(), 'user_id' => $user_id]);
        return false;
    }
}

/**
 * Authenticate employee credentials
 */
function authenticateEmployee($pdo, $user_id, $password) {
    try {
        // Query employee_profile table (using person_id FK)
        $stmt = $pdo->prepare("
            SELECT p.id, ep.user_id, p.password_hash
            FROM employee_profile ep
            INNER JOIN person p ON p.id = ep.person_id
            WHERE ep.user_id = ?
              AND ep.status = 'active'
            LIMIT 1
        ");
        $stmt->execute([$user_id]);
        $employee = $stmt->fetch(PDO::FETCH_ASSOC);

        if ($employee) {
            // Use secure password verification
            if (verifyPassword($password, $employee['password_hash'])) {
                // Check if password needs rehashing
                if (passwordNeedsRehash($employee['password_hash'])) {
                    $new_hash = hashPassword($password);
                    $update_stmt = $pdo->prepare("UPDATE person SET password_hash = ? WHERE id = ?");
                    $update_stmt->execute([$new_hash, $employee['id']]);
                    logInfo('Employee password rehashed', ['employee_id' => $employee['id']]);
                }
                
                // Set session variables for employee
                $_SESSION['user_id'] = $employee['id'];
                $_SESSION['role'] = 'employee';
                $_SESSION['user_id_display'] = $employee['user_id'];  // For display: EMP-0001
                $_SESSION['login_time'] = time();
                $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
                
                logAuthenticationAttempt($user_id, true);
                logInfo('Employee login successful', ['employee_id' => $employee['id'], 'user_id' => $user_id]);
                return true;
            } else {
                logAuthenticationAttempt($user_id, false, 'Invalid password');
                return false;
            }
        } else {
            logAuthenticationAttempt($user_id, false, 'Employee account not found or inactive');
            return false;
        }
    } catch (PDOException $e) {
        logError("Employee authentication error", ['error' => $e->getMessage(), 'user_id' => $user_id]);
        return false;
    }
}

// Check if the request is POST
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    // Sanitize input
    $user_id = trim($_POST['user_id'] ?? '');
    $password = trim($_POST['password'] ?? '');

    // Basic validation
    if (empty($user_id) || empty($password)) {
        logWarning('Login attempt with missing credentials', ['ip' => $_SERVER['REMOTE_ADDR'] ?? 'Unknown']);
        $_SESSION['error'] = 'User ID and password are required.';
        header('Location: login.php?error=1');
        exit();
    }

    // Rate limiting (simple check - store in session)
    $login_attempts = $_SESSION['login_attempts'] ?? 0;
    $last_attempt_time = $_SESSION['last_attempt_time'] ?? 0;
    
    if ($login_attempts >= 5 && (time() - $last_attempt_time) < 300) {
        // More than 5 attempts in 5 minutes
        logSecurityEvent('Multiple failed login attempts (rate limit)', ['user_id' => $user_id, 'attempts' => $login_attempts]);
        $_SESSION['error'] = 'Too many failed login attempts. Please try again in 5 minutes.';
        header('Location: login.php?error=rate_limit');
        exit();
    }

    // Attempt admin authentication first
    if (authenticateAdmin($pdo, $user_id, $password)) {
        // Clear attempt counter
        unset($_SESSION['login_attempts']);
        unset($_SESSION['last_attempt_time']);
        
        // Redirect to admin dashboard
        header('Location: admin_dashboard.php');
        exit();
    }

    // If not admin, attempt employee authentication
    if (authenticateEmployee($pdo, $user_id, $password)) {
        // Clear attempt counter
        unset($_SESSION['login_attempts']);
        unset($_SESSION['last_attempt_time']);
        
        // Redirect to employee dashboard
        header('Location: employee_dashboard.php');
        exit();
    }

    // If neither succeeded, increment failed attempts
    $_SESSION['login_attempts'] = ($login_attempts + 1);
    $_SESSION['last_attempt_time'] = time();
    
    // Return to login with safe error message (don't reveal which field is wrong)
    $_SESSION['error'] = 'Invalid credentials. Please check your User ID and password.';
    header('Location: login.php?error=1');
    exit();

} else {
    // If not POST, redirect to login page
    header('Location: login.php');
    exit();
}
?>
