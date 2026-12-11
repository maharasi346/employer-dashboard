<?php
/**
 * Authentication Guard Script
 * This helper script should be included at the top of protected pages.
 * It checks if a user session exists; if not, redirects to the login page.
 */

// Start the session
session_start();

// Check if user is logged in
if (!isset($_SESSION['user_id']) || !isset($_SESSION['role'])) {
    // User is not authenticated, redirect to login page
    header('Location: login.php');
    exit();
}

// Optional: You can add role-based checks here if needed
// For example, to restrict access to admin-only pages:
// if ($_SESSION['role'] !== 'admin') {
//     header('Location: unauthorized.php');
//     exit();
// }

// If authenticated, continue loading the page
?>