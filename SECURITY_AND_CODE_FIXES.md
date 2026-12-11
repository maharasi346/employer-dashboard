/**
 * SECURITY FIXES AND CODE IMPROVEMENTS
 * File: SECURITY_AND_CODE_FIXES.md
 * 
 * This document contains corrected code snippets for all identified issues
 */

---

## FIX #1: Remove Plain Text Password Usage

### PROBLEM
The application stores plain text passwords in:
- `employee_people.plain_password`
- `employee_profile.plain_password`

This is a critical security vulnerability.

### SOLUTION

#### Step 1: Create utility file for password handling
**File: password_utils.php**

```php
<?php
/**
 * Password Utilities
 * Secure password handling with proper hashing and validation
 */

/**
 * Generate a cryptographically secure random password
 * @return string Random password with 12+ chars, special chars, and good entropy
 */
function generateSecurePassword($length = 12): string
{
    // Character sets for variety
    $uppercase = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ';
    $lowercase = 'abcdefghijklmnopqrstuvwxyz';
    $numbers = '0123456789';
    $special = '!@#$%^&*()_+-=[]{}|;:,.<>?';
    
    $allChars = $uppercase . $lowercase . $numbers . $special;
    
    // Ensure at least one of each type
    $password = '';
    $password .= $uppercase[random_int(0, strlen($uppercase) - 1)];
    $password .= $lowercase[random_int(0, strlen($lowercase) - 1)];
    $password .= $numbers[random_int(0, strlen($numbers) - 1)];
    $password .= $special[random_int(0, strlen($special) - 1)];
    
    // Fill rest with random characters
    for ($i = 4; $i < $length; $i++) {
        $password .= $allChars[random_int(0, strlen($allChars) - 1)];
    }
    
    // Shuffle to avoid predictable patterns
    $passwordArray = str_split($password);
    shuffle($passwordArray);
    
    return implode('', $passwordArray);
}

/**
 * Hash a password using bcrypt
 * @param string $password Plain password
 * @return string Hashed password
 */
function hashPassword($password): string
{
    return password_hash($password, PASSWORD_BCRYPT, ['cost' => 12]);
}

/**
 * Verify a password against a hash
 * @param string $password Plain password
 * @param string $hash Stored hash
 * @return bool True if password matches hash
 */
function verifyPassword($password, $hash): bool
{
    return password_verify($password, $hash);
}

/**
 * Check if a password needs rehashing (bcrypt cost has changed)
 * @param string $hash Stored hash
 * @return bool True if hash needs updating
 */
function passwordNeedsRehash($hash): bool
{
    return password_needs_rehash($hash, PASSWORD_BCRYPT, ['cost' => 12]);
}

?>
```

#### Step 2: Update login_handler.php

**BEFORE:**
```php
function authenticateEmployee($pdo, $user_id, $password) {
    try {
        $stmt = $pdo->prepare("
            SELECT ep.id, ep.user_id, ep.password_hash
            FROM employee_people ep
            INNER JOIN person_role pr ON pr.person_id = ep.id
            INNER JOIN role r ON r.id = pr.role_id
            WHERE ep.user_id = ?
              AND r.role_name = 'Employee'
            LIMIT 1
        ");
        $stmt->execute([$user_id]);
        $employee = $stmt->fetch(PDO::FETCH_ASSOC);

        if ($employee && password_verify($password, $employee['password_hash'])) {
            $_SESSION['user_id'] = $employee['id'];
            $_SESSION['role'] = 'employee';
            $_SESSION['user_id_display'] = $employee['user_id'];
            return true;
        }
    } catch (PDOException $e) {
        error_log("Employee authentication error: " . $e->getMessage());
    }
    return false;
}
```

**AFTER:**
```php
<?php
require_once 'password_utils.php';

function authenticateEmployee($pdo, $user_id, $password) {
    try {
        // Query from person + employee_profile instead of employee_people
        $stmt = $pdo->prepare("
            SELECT p.id, p.password_hash, ep.user_id
            FROM person p
            INNER JOIN employee_profile ep ON ep.person_id = p.id
            INNER JOIN person_role pr ON pr.person_id = p.id
            INNER JOIN role r ON r.id = pr.role_id
            WHERE ep.user_id = ?
              AND r.role_name = 'Employee'
              AND p.status = 'active'
              AND ep.status = 'active'
            LIMIT 1
        ");
        $stmt->execute([$user_id]);
        $employee = $stmt->fetch(PDO::FETCH_ASSOC);

        if (!$employee) {
            // Log failed attempt (don't reveal which field failed)
            error_log("Login failed: Invalid employee ID $user_id");
            return false;
        }

        if (verifyPassword($password, $employee['password_hash'])) {
            // Check if hash needs updating (e.g., bcrypt cost increased)
            if (passwordNeedsRehash($employee['password_hash'])) {
                $newHash = hashPassword($password);
                $updateStmt = $pdo->prepare("UPDATE person SET password_hash = ? WHERE id = ?");
                $updateStmt->execute([$newHash, $employee['id']]);
            }

            $_SESSION['user_id'] = $employee['id'];
            $_SESSION['role'] = 'employee';
            $_SESSION['user_id_display'] = $employee['user_id'];
            return true;
        }

        error_log("Login failed: Invalid password for employee ID $user_id");
        return false;
    } catch (PDOException $e) {
        error_log("Employee authentication error: " . $e->getMessage());
        return false;
    }
}

function authenticateAdmin($pdo, $username, $password) {
    try {
        // Query from person + admin_people
        $stmt = $pdo->prepare("
            SELECT p.id, p.password_hash, ap.username
            FROM person p
            INNER JOIN admin_people ap ON ap.id = p.id
            INNER JOIN person_role pr ON pr.person_id = p.id
            INNER JOIN role r ON r.id = pr.role_id
            WHERE ap.username = ?
              AND r.role_name = 'Admin'
              AND p.status = 'active'
              AND ap.status = 'active'
            LIMIT 1
        ");
        $stmt->execute([$username]);
        $admin = $stmt->fetch(PDO::FETCH_ASSOC);

        if (!$admin) {
            error_log("Login failed: Invalid admin username $username");
            return false;
        }

        if (verifyPassword($password, $admin['password_hash'])) {
            // Check if hash needs updating
            if (passwordNeedsRehash($admin['password_hash'])) {
                $newHash = hashPassword($password);
                $updateStmt = $pdo->prepare("UPDATE person SET password_hash = ? WHERE id = ?");
                $updateStmt->execute([$newHash, $admin['id']]);
            }

            $_SESSION['user_id'] = $admin['id'];
            $_SESSION['role'] = 'admin';
            $_SESSION['username'] = $admin['username'];
            return true;
        }

        error_log("Login failed: Invalid password for admin $username");
        return false;
    } catch (PDOException $e) {
        error_log("Admin authentication error: " . $e->getMessage());
        return false;
    }
}

?>
```

#### Step 3: Update add_employee.php

**BEFORE:**
```php
function generateUniqueUserId($pdo) {
    $stmt = $pdo->query("SELECT MAX(CAST(SUBSTRING(user_id, 5) AS UNSIGNED)) AS max_num FROM employee_profile");
    $max_num = $stmt->fetchColumn();
    $next_num = $max_num ? $max_num + 1 : 1;
    return 'EMP-' . str_pad($next_num, 4, '0', STR_PAD_LEFT);
}

function generateRandomPassword() {
    $charset = 'ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz0123456789';
    $password = '';
    for ($i = 0; $i < 8; $i++) {
        $password .= $charset[random_int(0, strlen($charset) - 1)];
    }
    return $password;
}
```

**AFTER:**
```php
<?php
require_once 'password_utils.php';

function generateUniqueUserId($pdo) {
    try {
        $stmt = $pdo->query("SELECT MAX(CAST(SUBSTRING(user_id, 5) AS UNSIGNED)) AS max_num FROM employee_profile");
        $max_num = $stmt->fetchColumn();
        $next_num = $max_num ? $max_num + 1 : 1;
        return 'EMP-' . str_pad($next_num, 4, '0', STR_PAD_LEFT);
    } catch (PDOException $e) {
        error_log("Error generating user ID: " . $e->getMessage());
        throw new RuntimeException("Failed to generate employee ID");
    }
}

// Use the secure password generation from password_utils.php
// No need to redefine it here

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    try {
        // ... validation code ...
        
        $plain_password = generateSecurePassword(12);  // Use secure function!
        $password_hash = hashPassword($plain_password);  // Hash it
        
        // Create person record
        $pdo->beginTransaction();
        try {
            $personStmt = $pdo->prepare("
                INSERT INTO person (name, email, phone, address, profile_photo, password_hash, status)
                VALUES (?, ?, ?, ?, ?, ?, 'active')
            ");
            $personStmt->execute([$name, $email, $phone, $address, $profile_photo, $password_hash]);
            
            $personId = (int)$pdo->lastInsertId();
            
            // Create employee profile (no plain_password!)
            $empStmt = $pdo->prepare("
                INSERT INTO employee_profile 
                (person_id, user_id, personal_email, blood_group, marital_status, 
                 date_of_birth, joining_date, coins, employee_status, status)
                VALUES (?, ?, ?, ?, ?, ?, ?, 0, ?, 'active')
            ");
            $empStmt->execute([
                $personId, $user_id, $personal_email, $blood_group, 
                $marital_status, $date_of_birth, $joining_date, $employee_status
            ]);
            
            // Assign employee role
            $roleStmt = $pdo->prepare("
                INSERT INTO person_role (person_id, role_id, status)
                VALUES (?, 2, 'active')
            ");
            $roleStmt->execute([$personId]);
            
            $pdo->commit();
            
            // Send email with temporary password
            sendEmployeeWelcomeEmail($email, $user_id, $plain_password);
            
        } catch (Exception $e) {
            $pdo->rollBack();
            throw $e;
        }
        
    } catch (PDOException $e) {
        error_log("Database error: " . $e->getMessage());
        die("Error: Database operation failed. Please try again.");
    } catch (Exception $e) {
        error_log("Error adding employee: " . $e->getMessage());
        die("Error: " . htmlspecialchars($e->getMessage()));
    }
}

function sendEmployeeWelcomeEmail($email, $user_id, $password) {
    // TODO: Implement email sending
    // Send temporary password to employee's email
    // Require password change on first login
}

?>
```

---

## FIX #2: Secure File Upload Validation

### PROBLEM
File uploads are not properly validated (MIME type can be spoofed, no magic byte check, files stored in web root)

### SOLUTION

**File: file_upload_utils.php**

```php
<?php
/**
 * Secure File Upload Utilities
 * Validates file content, MIME types, and stores safely
 */

define('UPLOAD_DIR', dirname(__DIR__) . '/secure_uploads/');
define('MAX_UPLOAD_SIZE', 10 * 1024 * 1024);  // 10 MB
define('ALLOWED_MIME_TYPES', [
    'image/jpeg' => 'jpg',
    'image/png' => 'png',
    'image/webp' => 'webp',
    'image/gif' => 'gif',
    'application/pdf' => 'pdf',
    'text/plain' => 'txt',
]);

/**
 * Get file MIME type using finfo (not relying on client)
 * @param string $filePath Path to uploaded file
 * @return string|null MIME type or null if detection fails
 */
function detectMimeType($filePath): ?string
{
    if (!function_exists('finfo_file')) {
        return null;  // finfo not available
    }
    
    $finfo = finfo_open(FILEINFO_MIME_TYPE);
    $mimeType = finfo_file($finfo, $filePath);
    finfo_close($finfo);
    
    return is_string($mimeType) ? $mimeType : null;
}

/**
 * Validate uploaded file
 * @param array $file $_FILES['fieldname']
 * @return array|null [$isValid, $error]
 */
function validateUploadedFile($file): ?array
{
    if (!is_array($file)) {
        return [false, 'Invalid file upload'];
    }
    
    // Check for upload errors
    if (($file['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_NO_FILE) {
        return [false, 'No file provided'];
    }
    
    if (($file['error'] ?? UPLOAD_ERR_OK) !== UPLOAD_ERR_OK) {
        $errors = [
            UPLOAD_ERR_INI_SIZE => 'File exceeds server limit',
            UPLOAD_ERR_FORM_SIZE => 'File exceeds form limit',
            UPLOAD_ERR_PARTIAL => 'File upload was interrupted',
            UPLOAD_ERR_NO_TMP_DIR => 'Temporary directory missing',
            UPLOAD_ERR_CANT_WRITE => 'Cannot write to disk',
            UPLOAD_ERR_EXTENSION => 'Extension not allowed',
        ];
        $error = $errors[$file['error']] ?? 'Upload error';
        return [false, $error];
    }
    
    // Check file size
    if ((int)($file['size'] ?? 0) > MAX_UPLOAD_SIZE) {
        return [false, 'File size exceeds maximum of 10 MB'];
    }
    
    // Check file exists at temp location
    if (!is_uploaded_file($file['tmp_name'])) {
        return [false, 'Invalid file upload'];
    }
    
    // Validate MIME type (server-side detection)
    $detectedMime = detectMimeType($file['tmp_name']);
    if (!$detectedMime || !isset(ALLOWED_MIME_TYPES[$detectedMime])) {
        return [false, "File type not allowed (detected: $detectedMime)"];
    }
    
    // Validate file content magic bytes
    if (!validateFileMagicBytes($file['tmp_name'], $detectedMime)) {
        return [false, 'File content does not match extension'];
    }
    
    return [true, null];
}

/**
 * Validate file magic bytes (prevents spoofed files)
 * @param string $filePath Path to file
 * @param string $mimeType Detected MIME type
 * @return bool True if magic bytes match expected type
 */
function validateFileMagicBytes($filePath, $mimeType): bool
{
    $file = fopen($filePath, 'rb');
    if (!$file) {
        return false;
    }
    
    $bytes = fread($file, 12);
    fclose($file);
    
    // Check magic bytes based on MIME type
    $magicBytes = [
        'image/jpeg' => ['\xFF\xD8\xFF'],
        'image/png' => ['\x89PNG\r\n\x1a\n'],
        'image/gif' => ['\x47\x49\x46\x38'],  // GIF87a or GIF89a
        'image/webp' => ['\x52\x49\x46\x46', '\x57\x45\x42\x50'],
        'application/pdf' => ['\x25\x50\x44\x46'],  // %PDF
        'text/plain' => [],  // Any content allowed
    ];
    
    if (!isset($magicBytes[$mimeType])) {
        return false;
    }
    
    // Text files can be anything
    if ($mimeType === 'text/plain') {
        return true;
    }
    
    // Check if file starts with expected bytes
    foreach ($magicBytes[$mimeType] as $expectedBytes) {
        if (strpos($bytes, $expectedBytes) === 0) {
            return true;
        }
    }
    
    return false;
}

/**
 * Save uploaded file securely
 * @param array $file $_FILES['fieldname']
 * @param string $prefix Filename prefix for organization
 * @param string|null $existingFile Existing file to delete
 * @return string|null Relative path to stored file or null on failure
 */
function saveUploadedFile($file, $prefix = '', $existingFile = null): ?string
{
    // Validate
    [$isValid, $error] = validateUploadedFile($file);
    if (!$isValid) {
        throw new RuntimeException($error);
    }
    
    // Get detected MIME type
    $mimeType = detectMimeType($file['tmp_name']);
    $extension = ALLOWED_MIME_TYPES[$mimeType];
    
    // Generate safe filename
    $originalName = basename((string)($file['name'] ?? 'file'));
    $safeOriginal = preg_replace('/[^a-zA-Z0-9._-]/', '_', $originalName);
    $randomName = bin2hex(random_bytes(16)) . '.' . $extension;
    $finalName = !empty($prefix) ? "{$prefix}_{$randomName}" : $randomName;
    
    // Ensure upload directory exists and is writable
    if (!is_dir(UPLOAD_DIR)) {
        if (!mkdir(UPLOAD_DIR, 0755, true)) {
            throw new RuntimeException('Cannot create upload directory');
        }
    }
    
    if (!is_writable(UPLOAD_DIR)) {
        throw new RuntimeException('Upload directory is not writable');
    }
    
    $targetPath = UPLOAD_DIR . $finalName;
    
    // Move file
    if (!move_uploaded_file($file['tmp_name'], $targetPath)) {
        throw new RuntimeException('Failed to move uploaded file');
    }
    
    // Set restrictive permissions
    chmod($targetPath, 0644);
    
    // Delete existing file if provided
    if ($existingFile && file_exists(UPLOAD_DIR . $existingFile)) {
        unlink(UPLOAD_DIR . $existingFile);
    }
    
    // Return relative path for database storage
    return $finalName;
}

?>
```

---

## FIX #3: Consolidate Duplicate Utility Functions

### PROBLEM
`normalizeName()`, `isValidName()`, etc. are defined in multiple files causing maintenance issues.

### SOLUTION

**File: common_utils.php**

```php
<?php
/**
 * Common Utility Functions
 * Centralized helpers used across the application
 */

/**
 * Escape output for safe HTML display
 * @param string $value Value to escape
 * @return string Escaped string
 */
function e(string $value): string
{
    return htmlspecialchars($value, ENT_QUOTES, 'UTF-8');
}

/**
 * Normalize whitespace in names
 * @param string $value Name to normalize
 * @return string Normalized name
 */
function normalizeName(string $value): string
{
    return preg_replace('/\s+/u', ' ', trim($value)) ?? trim($value);
}

/**
 * Validate name format (Unicode-safe)
 * @param string $value Name to validate
 * @return bool True if valid
 */
function isValidName(string $value): bool
{
    return preg_match("/^[\p{L}][\p{L}\p{M}\s.'-]{1,99}$/u", $value) === 1;
}

/**
 * Generate initials from name
 * @param string $name Full name
 * @return string Two-letter initials in uppercase
 */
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

/**
 * Validate Indian mobile number (10 digits)
 * @param string $value Phone number
 * @return string|null Normalized number or null if invalid
 */
function normalizeIndianMobile(string $value): ?string
{
    $digits = preg_replace('/\D+/', '', $value) ?? '';

    if (strlen($digits) === 12 && str_starts_with($digits, '91')) {
        $digits = substr($digits, 2);
    }

    return preg_match('/^[6-9]\d{9}$/', $digits) === 1 ? $digits : null;
}

/**
 * Validate date format (YYYY-MM-DD)
 * @param string $value Date string
 * @return bool True if valid date
 */
function isValidDateValue(string $value): bool
{
    $date = DateTime::createFromFormat('Y-m-d', $value);
    return $date instanceof DateTime && $date->format('Y-m-d') === $value;
}

/**
 * Normalize enum value
 * @param string $value Value to normalize
 * @param string[] $allowedValues Allowed values
 * @param string $default Default value if invalid
 * @return string Normalized value
 */
function normalizeEnum(string $value, array $allowedValues, string $default): string
{
    $trimmed = trim($value);
    return in_array($trimmed, $allowedValues, true) ? $trimmed : $default;
}

/**
 * Format currency (Indian Rupees)
 * @param float $amount Amount to format
 * @return string Formatted currency string
 */
function formatCurrency($amount): string
{
    return '₹' . number_format((float)$amount, 0);
}

/**
 * Get value or fallback
 * @param string|null $value Value to check
 * @param string $fallback Fallback value
 * @return string Value or fallback
 */
function valueOrFallback(?string $value, string $fallback = 'Not added'): string
{
    $value = trim((string)$value);
    return $value === '' ? $fallback : $value;
}

?>
```

---

## FIX #4: Better Error Handling and Logging

### PROBLEM
No centralized error handling, errors not logged properly

### SOLUTION

**File: error_handler.php**

```php
<?php
/**
 * Error Handler and Logger
 * Centralized error handling for the application
 */

define('LOG_DIR', dirname(__DIR__) . '/logs/');
define('LOG_FILE', LOG_DIR . 'app_' . date('Y-m-d') . '.log');

/**
 * Initialize error handling
 */
function initializeErrorHandling(): void
{
    // Ensure log directory exists
    if (!is_dir(LOG_DIR)) {
        mkdir(LOG_DIR, 0755, true);
    }

    // Set custom error handler
    set_error_handler(function($errno, $errstr, $errfile, $errline) {
        logError("PHP Error [$errno]: $errstr in $errfile:$errline");
        // In production, don't display errors to user
        if (defined('ENVIRONMENT') && ENVIRONMENT === 'production') {
            http_response_code(500);
            die('An error occurred. Please try again later.');
        }
        return false;  // Let PHP's default handler run
    });

    // Set exception handler
    set_exception_handler(function(Throwable $e) {
        logError("Exception: " . $e->getMessage() . "\n" . $e->getTraceAsString());
        if (defined('ENVIRONMENT') && ENVIRONMENT === 'production') {
            http_response_code(500);
            die('An error occurred. Please try again later.');
        } else {
            echo "<h1>Exception</h1>";
            echo "<pre>" . htmlspecialchars($e->getMessage()) . "</pre>";
            echo "<pre>" . htmlspecialchars($e->getTraceAsString()) . "</pre>";
        }
    });
}

/**
 * Log an error message
 * @param string $message Message to log
 * @param string $level Log level (ERROR, WARNING, INFO)
 */
function logError(string $message, string $level = 'ERROR'): void
{
    $timestamp = date('Y-m-d H:i:s');
    $logMessage = "[$timestamp] $level: $message\n";
    
    if (!is_writable(LOG_DIR)) {
        mkdir(LOG_DIR, 0755, true);
    }
    
    error_log($logMessage, 3, LOG_FILE);
}

/**
 * Log a database operation
 * @param string $query SQL query
 * @param array $params Query parameters
 * @param string $result Result status (success, error, etc)
 */
function logDatabaseOperation(string $query, array $params, string $result): void
{
    $timestamp = date('Y-m-d H:i:s');
    $paramStr = json_encode($params, JSON_UNESCAPED_UNICODE);
    $logMessage = "[$timestamp] DB: $result | Query: $query | Params: $paramStr\n";
    
    error_log($logMessage, 3, LOG_FILE);
}

?>
```

---

## FIX #5: Socket.io Server Security Improvements

### PROBLEM
- Token expiration not validated properly
- Admin has unrestricted access to rooms
- No error logging

### SOLUTION

**File: socket-server-improved.js**

```javascript
const crypto = require('crypto');
const express = require('express');
const http = require('http');
const cors = require('cors');
const mysql = require('mysql2/promise');
const { Server } = require('socket.io');
const fs = require('fs');
const path = require('path');

// Setup logging
const logDir = path.join(__dirname, 'logs');
if (!fs.existsSync(logDir)) {
  fs.mkdirSync(logDir, { recursive: true });
}

const logFile = path.join(logDir, `socket-server-${new Date().toISOString().split('T')[0]}.log`);

function log(level, message) {
  const timestamp = new Date().toISOString();
  const logMessage = `[${timestamp}] ${level}: ${message}\n`;
  console.log(logMessage);
  fs.appendFileSync(logFile, logMessage);
}

const PORT = Number(process.env.CHAT_SOCKET_PORT || 3001);
const TOKEN_EXPIRY_HOURS = Number(process.env.TOKEN_EXPIRY_HOURS || 12);

const app = express();
app.use(cors({ origin: true, credentials: true }));

const server = http.createServer(app);
const io = new Server(server, {
  cors: { origin: true, credentials: true },
});

const pool = mysql.createPool({
  host: process.env.DB_HOST || 'localhost',
  user: process.env.DB_USER || 'root',
  password: process.env.DB_PASSWORD || '',
  database: process.env.DB_NAME || 'roriri_points_project',
  waitForConnections: true,
  connectionLimit: 10,
});

/**
 * Verify session token with proper expiration check
 */
async function verifyToken(token) {
  try {
    if (!token || typeof token !== 'string') {
      log('WARNING', `Invalid token format`);
      return null;
    }

    const tokenHash = crypto.createHash('sha256').update(token).digest('hex');
    
    const [rows] = await pool.execute(
      `SELECT crs.user_id, crs.role, p.name, crs.expires_at
       FROM chat_realtime_sessions crs
       INNER JOIN person p ON p.id = crs.user_id
       WHERE crs.token_hash = ? AND crs.expires_at > NOW()
       LIMIT 1`,
      [tokenHash]
    );

    if (rows.length === 0) {
      log('WARNING', `Token verification failed or expired for hash: ${tokenHash.substring(0, 8)}...`);
      return null;
    }

    return rows[0];
  } catch (error) {
    log('ERROR', `Token verification error: ${error.message}`);
    return null;
  }
}

/**
 * Validate room access with proper authorization
 */
async function canJoinRoom(user, room) {
  try {
    const [type, idText] = String(room || '').split(':');
    const id = Number(idText);
    
    if (!Number.isInteger(id) || id <= 0) {
      log('WARNING', `Invalid room format: ${room}`);
      return false;
    }

    if (type === 'group') {
      // Even admins must be verified as group members (for audit trail)
      const [rows] = await pool.execute(
        `SELECT id FROM group_members
         WHERE group_id = ? AND user_id = ? AND status = 'active'
         LIMIT 1`,
        [id, user.user_id]
      );
      
      if (rows.length > 0) {
        log('INFO', `User ${user.user_id} joined group room: ${room}`);
        return true;
      }
      
      log('WARNING', `Unauthorized access attempt to group ${id} by user ${user.user_id}`);
      return false;
    }

    if (type === 'personal') {
      // Check personal chat access
      const [rows] = await pool.execute(
        `SELECT id FROM personal_chats
         WHERE id = ? AND employee_id = ? AND status = 'active'
         LIMIT 1`,
        [id, user.user_id]
      );
      
      if (rows.length > 0) {
        log('INFO', `Employee ${user.user_id} opened personal chat: ${room}`);
        return true;
      }

      // Admin can access personal chats if they're one of the participants
      if (user.role === 'admin') {
        const [adminRows] = await pool.execute(
          `SELECT id FROM personal_chats
           WHERE id = ? AND admin_id = ? AND status = 'active'
           LIMIT 1`,
          [id, user.user_id]
        );
        
        if (adminRows.length > 0) {
          log('INFO', `Admin ${user.user_id} opened personal chat: ${room}`);
          return true;
        }
      }

      log('WARNING', `Unauthorized access to personal chat ${id} by user ${user.user_id}`);
      return false;
    }

    log('WARNING', `Unknown room type: ${type}`);
    return false;
  } catch (error) {
    log('ERROR', `Room access check error: ${error.message}`);
    return false;
  }
}

/**
 * Clean up expired sessions
 */
setInterval(async () => {
  try {
    await pool.execute('DELETE FROM chat_realtime_sessions WHERE expires_at < NOW()');
    log('INFO', 'Cleaned up expired sessions');
  } catch (error) {
    log('ERROR', `Session cleanup error: ${error.message}`);
  }
}, 60 * 60 * 1000);  // Run every hour

// Middleware: Authenticate socket connections
io.use(async (socket, next) => {
  try {
    const user = await verifyToken(socket.handshake.auth?.token);
    if (!user) {
      log('WARNING', `Unauthorized connection attempt`);
      return next(new Error('Unauthorized'));
    }
    socket.user = user;
    log('INFO', `User ${user.user_id} connected`);
    return next();
  } catch (error) {
    log('ERROR', `Connection authentication error: ${error.message}`);
    return next(error);
  }
});

// Handle connections
io.on('connection', socket => {
  socket.join(`user:${socket.user.user_id}`);
  
  socket.broadcast.emit('presence:update', {
    userId: socket.user.user_id,
    status: 'online',
  });

  // Room join event
  socket.on('room:join', async payload => {
    try {
      const room = payload?.room;
      if (await canJoinRoom(socket.user, room)) {
        socket.join(room);
        log('INFO', `User ${socket.user.user_id} joined room: ${room}`);
      } else {
        log('WARNING', `Unauthorized room join attempt: User ${socket.user.user_id} to ${room}`);
        socket.emit('error', { message: 'Unauthorized access to this room' });
      }
    } catch (error) {
      log('ERROR', `Room join error: ${error.message}`);
      socket.emit('error', { message: 'An error occurred' });
    }
  });

  // Typing indicator
  socket.on('typing', async payload => {
    try {
      const room = payload?.room;
      if (await canJoinRoom(socket.user, room)) {
        socket.to(room).emit('typing', {
          room,
          userId: socket.user.user_id,
          name: socket.user.name,
        });
      }
    } catch (error) {
      log('ERROR', `Typing event error: ${error.message}`);
    }
  });

  // New message event (should be persisted via HTTP API, not here)
  socket.on('message:new', async payload => {
    try {
      const room = payload?.room;
      if (await canJoinRoom(socket.user, room)) {
        // Emit to others in room
        socket.to(room).emit('message:new', {
          room,
          message: payload.message,
        });
        
        log('INFO', `Message sent in room ${room} by user ${socket.user.user_id}`);
      }
    } catch (error) {
      log('ERROR', `Message send error: ${error.message}`);
    }
  });

  // Message seen
  socket.on('message:seen', async payload => {
    try {
      const room = payload?.room;
      if (await canJoinRoom(socket.user, room)) {
        socket.to(room).emit('message:seen', {
          room,
          userId: socket.user.user_id,
          lastMessageId: payload.lastMessageId,
        });
      }
    } catch (error) {
      log('ERROR', `Message seen error: ${error.message}`);
    }
  });

  // Disconnect
  socket.on('disconnect', () => {
    socket.broadcast.emit('presence:update', {
      userId: socket.user.user_id,
      status: 'offline',
    });
    log('INFO', `User ${socket.user.user_id} disconnected`);
  });

  // Error handling
  socket.on('error', (error) => {
    log('ERROR', `Socket error for user ${socket.user.user_id}: ${error}`);
  });
});

// Health check endpoint
app.get('/health', (_req, res) => {
  res.json({ ok: true, timestamp: new Date().toISOString() });
});

// Start server
server.listen(PORT, () => {
  log('INFO', `Chat Socket.io server listening on http://localhost:${PORT}`);
});

// Graceful shutdown
process.on('SIGTERM', () => {
  log('INFO', 'SIGTERM received, shutting down gracefully...');
  server.close(() => {
    log('INFO', 'Server closed');
    pool.end(() => {
      log('INFO', 'Database pool closed');
      process.exit(0);
    });
  });
});
```

---

## Implementation Priority

### CRITICAL (Fix ASAP):
1. Remove plain text password storage (Fix #1)
2. Secure file uploads (Fix #2)
3. Create missing admin_people table (Database Migration)
4. Add PRIMARY KEYs and FOREIGN KEYs (Database Migration)

### HIGH (Fix within week):
5. Consolidate utility functions (Fix #3)
6. Implement error logging (Fix #4)
7. Improve Socket.io server (Fix #5)

### MEDIUM (Fix within 2 weeks):
- Add comprehensive input validation
- Implement rate limiting
- Add request logging and monitoring

---
