<?php
/**
 * PASSWORD_UTILS.PHP
 * Secure password handling utility functions
 * 
 * Usage:
 *   $secure_password = generateSecurePassword(12);
 *   $password_hash = hashPassword($plain_password);
 *   if (verifyPassword($plain, $hash)) { ... }
 */

// ==========================================
// SECURE PASSWORD GENERATION
// ==========================================

/**
 * Generate a cryptographically secure random password
 * 
 * @param int $length Minimum 12 characters recommended
 * @param bool $include_symbols Include special characters
 * @return string Random password
 * 
 * Example:
 *   $password = generateSecurePassword(12);
 *   // Returns: "aB3$xY9@kL2!"
 */
function generateSecurePassword($length = 12, $include_symbols = true) {
    // Input validation
    if ($length < 8) {
        $length = 12;  // Enforce minimum
    }
    
    // Character sets
    $uppercase = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ';
    $lowercase = 'abcdefghijklmnopqrstuvwxyz';
    $numbers = '0123456789';
    $symbols = '!@#$%^&*()_+-=[]{}|;:,.<>?';
    
    $all_chars = $uppercase . $lowercase . $numbers;
    if ($include_symbols) {
        $all_chars .= $symbols;
    }
    
    $password = '';
    
    // Ensure at least one char from each required set
    $password .= $uppercase[random_int(0, strlen($uppercase) - 1)];
    $password .= $lowercase[random_int(0, strlen($lowercase) - 1)];
    $password .= $numbers[random_int(0, strlen($numbers) - 1)];
    
    if ($include_symbols && $length > 11) {
        $password .= $symbols[random_int(0, strlen($symbols) - 1)];
    }
    
    // Fill remaining length with random characters
    for ($i = strlen($password); $i < $length; $i++) {
        $password .= $all_chars[random_int(0, strlen($all_chars) - 1)];
    }
    
    // Shuffle password to avoid predictable positions
    $password_array = str_split($password);
    shuffle($password_array);
    
    return implode('', $password_array);
}

// ==========================================
// PASSWORD HASHING
// ==========================================

/**
 * Hash a plain text password using bcrypt (industry standard)
 * 
 * @param string $plain_password Plain text password from user
 * @param int $cost Bcrypt cost parameter (12-14 recommended)
 * @return string Hashed password safe to store in database
 * 
 * Example:
 *   $hash = hashPassword('UserPassword123!');
 *   // Returns: "$2y$12$..." (60 chars)
 */
function hashPassword($plain_password, $cost = 12) {
    if (empty($plain_password)) {
        throw new Exception('Password cannot be empty');
    }
    
    // Use PASSWORD_BCRYPT (industry standard, resistant to GPU attacks)
    // Cost 12-14 is recommended (2023 standards)
    $options = ['cost' => $cost];
    
    $hash = password_hash($plain_password, PASSWORD_BCRYPT, $options);
    
    if ($hash === false) {
        throw new Exception('Failed to hash password');
    }
    
    return $hash;
}

// ==========================================
// PASSWORD VERIFICATION
// ==========================================

/**
 * Verify plain text password against stored hash
 * 
 * @param string $plain_password Plain text password to verify
 * @param string $stored_hash Hash from database
 * @return bool True if password matches, false otherwise
 * 
 * Example:
 *   if (verifyPassword('UserPassword123!', $hash_from_db)) {
 *       // Login successful
 *   }
 */
function verifyPassword($plain_password, $stored_hash) {
    if (empty($plain_password) || empty($stored_hash)) {
        return false;
    }
    
    // Use password_verify (timing-safe comparison)
    return password_verify($plain_password, $stored_hash);
}

/**
 * Check if password hash needs to be updated (algorithm or cost changed)
 * 
 * @param string $stored_hash Hash from database
 * @param int $cost Current bcrypt cost parameter
 * @return bool True if hash should be rehashed, false if current
 * 
 * Usage: After verifying password, check if needs update
 *   if (passwordNeedsRehash($hash)) {
 *       $new_hash = hashPassword($plain_password);
 *       // Update database with new_hash
 *   }
 */
function passwordNeedsRehash($stored_hash, $cost = 12) {
    $options = ['cost' => $cost];
    return password_needs_rehash($stored_hash, PASSWORD_BCRYPT, $options);
}

/**
 * Validate password strength
 * 
 * @param string $password Password to validate
 * @return array ['valid' => bool, 'errors' => array]
 * 
 * Requirements:
 *   - Minimum 8 characters (12+ recommended)
 *   - At least 1 uppercase letter
 *   - At least 1 lowercase letter
 *   - At least 1 number
 *   - At least 1 special character (recommended)
 * 
 * Example:
 *   $result = validatePasswordStrength('weak');
 *   // Returns: ['valid' => false, 'errors' => ['Password too short', ...]]
 */
function validatePasswordStrength($password) {
    $errors = [];
    
    // Check minimum length
    if (strlen($password) < 8) {
        $errors[] = 'Password must be at least 8 characters';
    }
    if (strlen($password) < 12) {
        $errors[] = 'Password should be at least 12 characters for security';
    }
    
    // Check uppercase
    if (!preg_match('/[A-Z]/', $password)) {
        $errors[] = 'Password must contain at least one uppercase letter';
    }
    
    // Check lowercase
    if (!preg_match('/[a-z]/', $password)) {
        $errors[] = 'Password must contain at least one lowercase letter';
    }
    
    // Check numbers
    if (!preg_match('/[0-9]/', $password)) {
        $errors[] = 'Password must contain at least one number';
    }
    
    // Check special characters (recommended but not required)
    if (!preg_match('/[!@#$%^&*()_+\-=\[\]{}|;:,.<>?]/', $password)) {
        $errors[] = 'Password should contain special characters for better security';
    }
    
    // Check for common weak patterns
    if (preg_match('/(.)\1{2,}/', $password)) {
        $errors[] = 'Password should not contain repeated characters';
    }
    
    return [
        'valid' => count($errors) === 0,
        'errors' => $errors
    ];
}

/**
 * Get password requirements as HTML/text
 * 
 * @return string Human-readable password requirements
 */
function getPasswordRequirements() {
    return 'Password must be:<br>
        ✓ Minimum 12 characters<br>
        ✓ Contains uppercase (A-Z)<br>
        ✓ Contains lowercase (a-z)<br>
        ✓ Contains numbers (0-9)<br>
        ✓ Contains special characters (!@#$%^&*)';
}

// ==========================================
// LEGACY PASSWORD MIGRATION
// ==========================================

/**
 * Check if stored password is in legacy format (bcrypt)
 * 
 * @param string $stored_hash Hash from database
 * @return bool True if already bcrypted, false if needs migration
 */
function isLegacyPassword($stored_hash) {
    // Bcrypt hashes start with $2a$, $2b$, or $2y$
    return strpos($stored_hash, '$2') === 0;
}

/**
 * Migrate password from plain text to bcrypt hash
 * Call after verifying user's identity
 * 
 * @param \PDO $pdo Database connection
 * @param int $user_id User ID to update
 * @param string $plain_password User's current plain password
 * @return bool True if migration successful
 */
function migratePlainPassword($pdo, $user_id, $plain_password) {
    try {
        // Hash the password
        $password_hash = hashPassword($plain_password);
        
        // Update person table
        $stmt = $pdo->prepare("
            UPDATE person 
            SET password_hash = ? 
            WHERE id = ?
        ");
        $stmt->execute([$password_hash, $user_id]);
        
        // Remove plain_password fields from employee_profile if exists
        $stmt = $pdo->prepare("
            UPDATE employee_profile 
            SET plain_password = NULL 
            WHERE person_id = ?
        ");
        $stmt->execute([$user_id]);
        
        // Remove plain_password fields from employee_people if exists
        $stmt = $pdo->prepare("
            UPDATE employee_people 
            SET plain_password = NULL 
            WHERE user_id IN (
                SELECT user_id FROM employee_profile WHERE person_id = ?
            )
        ");
        $stmt->execute([$user_id]);
        
        return true;
    } catch (Exception $e) {
        error_log("Password migration failed for user $user_id: " . $e->getMessage());
        return false;
    }
}

// ==========================================
// USAGE EXAMPLES
// ==========================================

/*
// Example 1: Generate and hash new password
$new_password = generateSecurePassword(12);  // "Xy3$mK@9pL2v"
$password_hash = hashPassword($new_password);
$stmt = $pdo->prepare("UPDATE employee_profile SET password_hash = ? WHERE person_id = ?");
$stmt->execute([$password_hash, $employee_id]);

// Example 2: Verify login
$plain_password = $_POST['password'];
$stored_hash = // ... from database
if (verifyPassword($plain_password, $stored_hash)) {
    $_SESSION['user_id'] = $user_id;
    $_SESSION['role'] = 'employee';
    header('Location: employee_dashboard.php');
} else {
    $_SESSION['error'] = 'Invalid password';
}

// Example 3: Check if rehash needed
if (verifyPassword($plain, $hash) && passwordNeedsRehash($hash)) {
    $new_hash = hashPassword($plain);
    // Update database
}

// Example 4: Validate user-entered password
$validation = validatePasswordStrength($_POST['new_password']);
if (!$validation['valid']) {
    foreach ($validation['errors'] as $error) {
        echo "❌ $error<br>";
    }
} else {
    $hash = hashPassword($_POST['new_password']);
    // Update database
}
*/

?>
