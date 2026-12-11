<?php
/**
 * FILE_UPLOAD_UTILS.PHP
 * Secure file upload handling with validation
 * 
 * Features:
 *   - Magic byte validation (not just MIME type)
 *   - File size limits
 *   - Whitelist allowed file types
 *   - Store outside web root
 *   - Prevent script execution
 */

// ==========================================
// CONFIGURATION
// ==========================================

// Directory outside web root (secure)
define('SECURE_UPLOAD_DIR', dirname(__DIR__) . '/secure_uploads/');

// Fallback: Create if in web root (with restrictions)
define('WEB_UPLOAD_DIR', __DIR__ . '/uploads/');

// Maximum file sizes
define('MAX_FILE_SIZE_MB', 10);  // 10 MB
define('MAX_FILE_SIZE', MAX_FILE_SIZE_MB * 1024 * 1024);  // Bytes

// Allowed MIME types (not trusted from client!)
define('ALLOWED_MIME_TYPES', [
    'image/jpeg',
    'image/png',
    'image/gif',
    'image/webp',
    'application/pdf',
    'application/msword',
    'application/vnd.openxmlformats-officedocument.wordprocessingml.document'
]);

// Magic bytes (file signatures) for validation
define('MAGIC_BYTES', [
    'image/jpeg' => ['\xFF\xD8\xFF'],
    'image/png'  => ['\x89\x50\x4E\x47'],
    'image/gif'  => ['\x47\x49\x46\x38'],  // GIF87a or GIF89a
    'image/webp' => ['\x52\x49\x46\x46'],  // RIFF header
    'application/pdf' => ['\x25\x50\x44\x46'],  // %PDF
    'application/msword' => ['\xD0\xCF\x11\xE0'],  // OLE header
]);

// ==========================================
// SETUP SECURE DIRECTORIES
// ==========================================

/**
 * Initialize secure upload directories
 * Call this once during application startup
 */
function initializeUploadDirectories() {
    // Create secure directory if it doesn't exist
    if (!is_dir(SECURE_UPLOAD_DIR)) {
        mkdir(SECURE_UPLOAD_DIR, 0750, true);
    }
    
    // Create web upload directory if it doesn't exist
    if (!is_dir(WEB_UPLOAD_DIR)) {
        mkdir(WEB_UPLOAD_DIR, 0755, true);
    }
    
    // Create .htaccess to prevent PHP execution in uploads
    $htaccess_content = <<<'EOD'
# Prevent PHP script execution in this directory
<FilesMatch "\.php$">
    Order Allow,Deny
    Deny from all
</FilesMatch>

# Also block other dangerous file types
<FilesMatch "\.(exe|com|bat|sh|py|pl|asp|jsp|js|html)$">
    Order Allow,Deny
    Deny from all
</FilesMatch>

# Disable directory listing
Options -Indexes

# Set MIME type for all files to prevent execution
<IfModule mod_mime.c>
    AddType application/octet-stream .php .php3 .php4 .php5 .php6 .php7 .php8 .phtml .pht .phps .asp .aspx .jsp .jspx
</IfModule>
EOD;
    
    // Write .htaccess to upload directories
    file_put_contents(WEB_UPLOAD_DIR . '.htaccess', $htaccess_content);
    if (is_dir(SECURE_UPLOAD_DIR)) {
        file_put_contents(SECURE_UPLOAD_DIR . '.htaccess', $htaccess_content);
    }
}

// ==========================================
// FILE VALIDATION
// ==========================================

/**
 * Validate uploaded file (comprehensive check)
 * 
 * @param array $file $_FILES['fieldname'] array
 * @param string $allowed_type Expected MIME type
 * @param int $max_size Maximum size in bytes
 * @return array ['valid' => bool, 'error' => string, 'mime_type' => string]
 */
function validateUploadedFile($file, $allowed_type = 'image/jpeg', $max_size = null) {
    if ($max_size === null) {
        $max_size = MAX_FILE_SIZE;
    }
    
    // Check for upload errors
    if (!isset($file['error']) || is_array($file['error'])) {
        return [
            'valid' => false,
            'error' => 'Invalid file parameter',
            'mime_type' => null
        ];
    }
    
    // Check PHP upload error
    if ($file['error'] !== UPLOAD_ERR_OK) {
        $errors = [
            UPLOAD_ERR_INI_SIZE => 'File exceeds upload_max_filesize',
            UPLOAD_ERR_FORM_SIZE => 'File exceeds form max size',
            UPLOAD_ERR_PARTIAL => 'File upload was incomplete',
            UPLOAD_ERR_NO_FILE => 'No file was uploaded',
            UPLOAD_ERR_NO_TMP_DIR => 'Server temp directory missing',
            UPLOAD_ERR_CANT_WRITE => 'Cannot write to server directory',
            UPLOAD_ERR_EXTENSION => 'File upload blocked by extension'
        ];
        
        return [
            'valid' => false,
            'error' => $errors[$file['error']] ?? 'Unknown upload error',
            'mime_type' => null
        ];
    }
    
    // Check file size
    if ($file['size'] > $max_size) {
        return [
            'valid' => false,
            'error' => "File exceeds maximum size of " . (MAX_FILE_SIZE_MB) . " MB",
            'mime_type' => null
        ];
    }
    
    // Check file size is not zero
    if ($file['size'] === 0) {
        return [
            'valid' => false,
            'error' => 'File is empty',
            'mime_type' => null
        ];
    }
    
    // Check if file exists and is readable
    if (!is_uploaded_file($file['tmp_name'])) {
        return [
            'valid' => false,
            'error' => 'File is not a valid upload',
            'mime_type' => null
        ];
    }
    
    // Detect actual MIME type (magic bytes)
    $detected_mime = detectFileMimeType($file['tmp_name']);
    
    // If detection failed
    if ($detected_mime === null) {
        return [
            'valid' => false,
            'error' => 'Cannot determine file type (corrupted file?)',
            'mime_type' => null
        ];
    }
    
    // Check if MIME type is allowed
    if (!in_array($detected_mime, ALLOWED_MIME_TYPES)) {
        return [
            'valid' => false,
            'error' => "File type '$detected_mime' is not allowed",
            'mime_type' => $detected_mime
        ];
    }
    
    // If specific type required, check it matches
    if ($allowed_type !== null && $detected_mime !== $allowed_type) {
        return [
            'valid' => false,
            'error' => "File type mismatch. Expected '$allowed_type', got '$detected_mime'",
            'mime_type' => $detected_mime
        ];
    }
    
    // Validate magic bytes
    if (!validateMagicBytes($file['tmp_name'], $detected_mime)) {
        return [
            'valid' => false,
            'error' => 'File content does not match its type (possible malicious file)',
            'mime_type' => $detected_mime
        ];
    }
    
    return [
        'valid' => true,
        'error' => null,
        'mime_type' => $detected_mime
    ];
}

// ==========================================
// MIME TYPE DETECTION
// ==========================================

/**
 * Detect actual MIME type from file content (magic bytes)
 * NOT from client-provided MIME type!
 * 
 * @param string $file_path Path to uploaded file
 * @return string|null Detected MIME type or null if unknown
 */
function detectFileMimeType($file_path) {
    // Try finfo extension (most reliable)
    if (function_exists('finfo_open')) {
        $finfo = finfo_open(FILEINFO_MIME_TYPE);
        $mime = finfo_file($finfo, $file_path);
        finfo_close($finfo);
        return $mime !== false ? $mime : null;
    }
    
    // Fallback: Check magic bytes manually
    return detectMimeByMagicBytes($file_path);
}

/**
 * Detect MIME type by reading file magic bytes
 * 
 * @param string $file_path Path to file
 * @return string|null Detected MIME type
 */
function detectMimeByMagicBytes($file_path) {
    $handle = fopen($file_path, 'rb');
    if (!$handle) {
        return null;
    }
    
    // Read first 12 bytes (enough for most signatures)
    $header = fread($handle, 12);
    fclose($handle);
    
    if (empty($header)) {
        return null;
    }
    
    // Check JPEG (FFD8FFxx)
    if (strpos($header, "\xFF\xD8\xFF") === 0) {
        return 'image/jpeg';
    }
    
    // Check PNG (89504E47)
    if (strpos($header, "\x89\x50\x4E\x47") === 0) {
        return 'image/png';
    }
    
    // Check GIF (47494638)
    if (strpos($header, "\x47\x49\x46\x38") === 0) {
        return 'image/gif';
    }
    
    // Check WEBP (RIFF....WEBP)
    if (strpos($header, "\x52\x49\x46\x46") === 0 && strpos($header, "\x57\x45\x42\x50") === 8) {
        return 'image/webp';
    }
    
    // Check PDF (255044 = %PD)
    if (strpos($header, "\x25\x50\x44\x46") === 0) {
        return 'application/pdf';
    }
    
    // Check MS Word OLE (D0CF11E0)
    if (strpos($header, "\xD0\xCF\x11\xE0") === 0) {
        return 'application/msword';
    }
    
    return null;
}

/**
 * Validate magic bytes for detected MIME type
 * 
 * @param string $file_path Path to file
 * @param string $mime_type Expected MIME type
 * @return bool True if magic bytes match MIME type
 */
function validateMagicBytes($file_path, $mime_type) {
    $handle = fopen($file_path, 'rb');
    if (!$handle) {
        return false;
    }
    
    // Read enough bytes to check all known signatures
    $header = fread($handle, 12);
    fclose($handle);
    
    // Get expected magic bytes for this MIME type
    $expected = MAGIC_BYTES[$mime_type] ?? null;
    if ($expected === null) {
        // Type not in our list, but we validated it exists
        return true;
    }
    
    // Check if file starts with expected magic bytes
    foreach ($expected as $magic) {
        if (strpos($header, $magic) === 0) {
            return true;
        }
    }
    
    return false;
}

// ==========================================
// SECURE FILE STORAGE
// ==========================================

/**
 * Generate secure filename from original
 * 
 * @param string $original_filename Original filename from upload
 * @param string $mime_type MIME type of file
 * @return string Safe filename for storage
 * 
 * Example:
 *   "My Photo.jpg" → "abc123def456.jpg"
 */
function generateSecureFilename($original_filename, $mime_type) {
    // Get file extension from MIME type (not from filename!)
    $extensions = [
        'image/jpeg' => 'jpg',
        'image/png' => 'png',
        'image/gif' => 'gif',
        'image/webp' => 'webp',
        'application/pdf' => 'pdf',
        'application/msword' => 'doc',
        'application/vnd.openxmlformats-officedocument.wordprocessingml.document' => 'docx'
    ];
    
    $extension = $extensions[$mime_type] ?? 'bin';
    
    // Generate random filename
    $random_name = bin2hex(random_bytes(16));
    
    return $random_name . '.' . $extension;
}

/**
 * Save uploaded file securely
 * 
 * @param array $file $_FILES['fieldname'] array
 * @param string $allowed_type Expected MIME type
 * @param string $prefix Prefix for stored filename (e.g., "profile_")
 * @return array ['success' => bool, 'filename' => string, 'error' => string]
 */
function saveUploadedFile($file, $allowed_type = 'image/jpeg', $prefix = '') {
    // Validate file first
    $validation = validateUploadedFile($file, $allowed_type);
    if (!$validation['valid']) {
        return [
            'success' => false,
            'filename' => null,
            'error' => $validation['error']
        ];
    }
    
    // Generate secure filename
    $filename = generateSecureFilename($file['name'], $validation['mime_type']);
    if ($prefix) {
        $filename = $prefix . $filename;
    }
    
    // Try to save to secure directory first
    $save_dir = is_writable(SECURE_UPLOAD_DIR) ? SECURE_UPLOAD_DIR : WEB_UPLOAD_DIR;
    $full_path = $save_dir . $filename;
    
    // Move uploaded file
    if (!move_uploaded_file($file['tmp_name'], $full_path)) {
        return [
            'success' => false,
            'filename' => null,
            'error' => 'Failed to save file (disk error)'
        ];
    }
    
    // Set restrictive permissions (not readable by web)
    chmod($full_path, 0640);
    
    // Return relative path for database storage
    $relative_path = $save_dir === SECURE_UPLOAD_DIR 
        ? '../secure_uploads/' . $filename 
        : 'uploads/' . $filename;
    
    return [
        'success' => true,
        'filename' => $relative_path,
        'error' => null
    ];
}

// ==========================================
// USAGE EXAMPLES
// ==========================================

/*
// Example 1: In upload handler
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_FILES['profile_photo'])) {
    $result = saveUploadedFile($_FILES['profile_photo'], 'image/jpeg', 'profile_');
    
    if ($result['success']) {
        // Save to database
        $stmt = $pdo->prepare("UPDATE person SET profile_photo = ? WHERE id = ?");
        $stmt->execute([$result['filename'], $user_id]);
    } else {
        $_SESSION['error'] = $result['error'];
    }
}

// Example 2: Validate multiple file types
$validation = validateUploadedFile(
    $_FILES['document'],
    'application/pdf',
    MAX_FILE_SIZE
);

if (!$validation['valid']) {
    echo "Upload failed: " . $validation['error'];
} else {
    // Process file
}
*/

// Initialize on startup
if (php_sapi_name() !== 'cli') {
    initializeUploadDirectories();
}

?>
