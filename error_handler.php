<?php
/**
 * ERROR_HANDLER.PHP
 * Centralized error handling and logging
 * 
 * Usage:
 *   require_once 'error_handler.php';
 *   initializeErrorHandling();
 */

// ==========================================
// CONFIGURATION
// ==========================================

// Directory for log files (should be outside web root)
define('LOG_DIR', dirname(__DIR__) . '/logs/');

// Log levels
define('LOG_ERROR', 'ERROR');
define('LOG_WARNING', 'WARNING');
define('LOG_INFO', 'INFO');
define('LOG_DEBUG', 'DEBUG');

// Minimum log level (don't log below this level)
define('MIN_LOG_LEVEL', LOG_DEBUG);

// Log file naming
define('LOG_FILE', LOG_DIR . 'app_' . date('Y-m-d') . '.log');
define('ERROR_LOG_FILE', LOG_DIR . 'errors_' . date('Y-m-d') . '.log');
define('DATABASE_LOG_FILE', LOG_DIR . 'database_' . date('Y-m-d') . '.log');

// Maximum log file size (10 MB)
define('MAX_LOG_SIZE', 10 * 1024 * 1024);

// ==========================================
// INITIALIZATION
// ==========================================

/**
 * Initialize error handling (call once on startup)
 */
function initializeErrorHandling() {
    // Create log directory if it doesn't exist
    if (!is_dir(LOG_DIR)) {
        mkdir(LOG_DIR, 0750, true);
    }
    
    // Set custom error handler
    set_error_handler('customErrorHandler');
    
    // Set custom exception handler
    set_exception_handler('customExceptionHandler');
    
    // Set shutdown handler to catch fatal errors
    register_shutdown_function('handleShutdown');
    
    // Log application startup
    logInfo('Application started', [
        'php_version' => PHP_VERSION,
        'user_agent' => $_SERVER['HTTP_USER_AGENT'] ?? 'CLI',
        'ip' => $_SERVER['REMOTE_ADDR'] ?? 'Unknown'
    ]);
}

// ==========================================
// LOGGING FUNCTIONS
// ==========================================

/**
 * Log a message to file
 * 
 * @param string $level Log level (ERROR, WARNING, INFO, DEBUG)
 * @param string $message Log message
 * @param array $context Additional context data
 * @param string $log_file Which log file to use
 */
function log_message($level, $message, $context = [], $log_file = LOG_FILE) {
    // Check if we should log this level
    $levels = [LOG_DEBUG => 0, LOG_INFO => 1, LOG_WARNING => 2, LOG_ERROR => 3];
    $min_levels = [LOG_DEBUG => 0, LOG_INFO => 1, LOG_WARNING => 2, LOG_ERROR => 3];
    
    if ($levels[$level] < $min_levels[MIN_LOG_LEVEL]) {
        return;  // Don't log below minimum level
    }
    
    // Check and rotate log file if needed
    rotateLogFileIfNeeded($log_file);
    
    // Format timestamp
    $timestamp = date('Y-m-d H:i:s.') . substr(microtime(), 2, 3);
    
    // Format context
    $context_str = '';
    if (!empty($context)) {
        $context_str = ' | ' . json_encode($context, JSON_UNESCAPED_SLASHES);
    }
    
    // Build log entry
    $log_entry = "[$timestamp] [$level] $message$context_str\n";
    
    // Write to log file
    @file_put_contents($log_file, $log_entry, FILE_APPEND | LOCK_EX);
}

/**
 * Log error message
 * 
 * @param string $message Error message
 * @param array $context Additional context
 */
function logError($message, $context = []) {
    // Also log to error log file
    log_message(LOG_ERROR, $message, $context, ERROR_LOG_FILE);
}

/**
 * Log warning message
 * 
 * @param string $message Warning message
 * @param array $context Additional context
 */
function logWarning($message, $context = []) {
    log_message(LOG_WARNING, $message, $context);
}

/**
 * Log info message
 * 
 * @param string $message Info message
 * @param array $context Additional context
 */
function logInfo($message, $context = []) {
    log_message(LOG_INFO, $message, $context);
}

/**
 * Log debug message
 * 
 * @param string $message Debug message
 * @param array $context Additional context
 */
function logDebug($message, $context = []) {
    log_message(LOG_DEBUG, $message, $context);
}

/**
 * Log database operation
 * 
 * @param string $operation SQL operation
 * @param string $query SQL query
 * @param float $execution_time Execution time in milliseconds
 * @param bool $success True if successful
 */
function logDatabaseOperation($operation, $query, $execution_time = 0, $success = true) {
    $context = [
        'operation' => $operation,
        'query' => substr($query, 0, 200),  // First 200 chars
        'execution_time_ms' => round($execution_time, 2),
        'success' => $success ? 'yes' : 'no'
    ];
    
    $level = $success ? LOG_DEBUG : LOG_WARNING;
    log_message($level, 'Database query executed', $context, DATABASE_LOG_FILE);
}

/**
 * Log authentication attempt
 * 
 * @param string $username Username attempted
 * @param bool $success True if authentication successful
 * @param string $reason Reason for failure (if unsuccessful)
 */
function logAuthenticationAttempt($username, $success = false, $reason = '') {
    $context = [
        'username' => htmlspecialchars($username),
        'success' => $success ? 'yes' : 'no',
        'ip' => $_SERVER['REMOTE_ADDR'] ?? 'Unknown'
    ];
    
    if (!$success && $reason) {
        $context['reason'] = $reason;
    }
    
    $level = $success ? LOG_INFO : LOG_WARNING;
    log_message($level, 'Authentication attempt', $context, ERROR_LOG_FILE);
}

/**
 * Log security event
 * 
 * @param string $event Event description
 * @param array $context Event context
 */
function logSecurityEvent($event, $context = []) {
    $context['ip'] = $_SERVER['REMOTE_ADDR'] ?? 'Unknown';
    $context['user_id'] = $_SESSION['user_id'] ?? 'Anonymous';
    
    logError("SECURITY: $event", $context);
}

// ==========================================
// CUSTOM ERROR HANDLERS
// ==========================================

/**
 * Custom error handler (replaces default PHP error handling)
 */
function customErrorHandler($errno, $errstr, $errfile, $errline) {
    // Error types to log
    $log_errors = [
        E_ERROR => 'Fatal Error',
        E_WARNING => 'Warning',
        E_PARSE => 'Parse Error',
        E_NOTICE => 'Notice',
        E_CORE_ERROR => 'Core Error',
        E_CORE_WARNING => 'Core Warning',
        E_COMPILE_ERROR => 'Compile Error',
        E_COMPILE_WARNING => 'Compile Warning',
        E_USER_ERROR => 'User Error',
        E_USER_WARNING => 'User Warning',
        E_USER_NOTICE => 'User Notice',
        E_STRICT => 'Strict Notice',
        E_RECOVERABLE_ERROR => 'Recoverable Error',
        E_DEPRECATED => 'Deprecated Warning',
        E_USER_DEPRECATED => 'User Deprecated Warning',
    ];
    
    $error_type = $log_errors[$errno] ?? 'Unknown Error';
    
    // Determine log level
    $level = in_array($errno, [E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR]) 
        ? LOG_ERROR 
        : LOG_WARNING;
    
    // Log the error
    $context = [
        'type' => $error_type,
        'file' => basename($errfile),
        'line' => $errline,
        'errno' => $errno
    ];
    
    log_message($level, "PHP Error: $errstr", $context);
    
    // Don't execute PHP internal error handler for user errors
    return $errno === E_USER_ERROR || $errno === E_USER_WARNING || $errno === E_USER_NOTICE;
}

/**
 * Custom exception handler
 */
function customExceptionHandler($exception) {
    $context = [
        'class' => get_class($exception),
        'file' => basename($exception->getFile()),
        'line' => $exception->getLine(),
        'code' => $exception->getCode(),
        'trace' => array_slice($exception->getTrace(), 0, 3)  // First 3 calls
    ];
    
    logError($exception->getMessage(), $context);
    
    // Display user-friendly error (don't show details in production)
    if (defined('DEBUG_MODE') && DEBUG_MODE) {
        echo "<pre>";
        echo htmlspecialchars($exception);
        echo "</pre>";
    } else {
        echo "An error occurred. Please try again later.";
    }
    
    http_response_code(500);
    exit;
}

/**
 * Handle fatal errors on shutdown
 */
function handleShutdown() {
    $error = error_get_last();
    
    if ($error !== null && in_array($error['type'], [E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR])) {
        $context = [
            'type' => $error['type'],
            'file' => basename($error['file']),
            'line' => $error['line']
        ];
        
        logError("Fatal Error: " . $error['message'], $context);
    }
}

// ==========================================
// LOG FILE ROTATION
// ==========================================

/**
 * Rotate log file if it exceeds maximum size
 * 
 * @param string $log_file Path to log file
 */
function rotateLogFileIfNeeded($log_file) {
    if (!is_file($log_file)) {
        return;
    }
    
    // Check file size
    $size = filesize($log_file);
    
    if ($size > MAX_LOG_SIZE) {
        // Rename current log to archive
        $archive_name = $log_file . '.' . date('Y-m-d-H-i-s');
        rename($log_file, $archive_name);
        
        // Compress old logs
        if (function_exists('gzcompress')) {
            gzcompress(file_get_contents($archive_name), 9);
        }
        
        // Delete logs older than 30 days
        $cutoff = time() - (30 * 24 * 60 * 60);
        foreach (glob(LOG_DIR . '*.log.*') as $file) {
            if (filemtime($file) < $cutoff) {
                unlink($file);
            }
        }
    }
}

// ==========================================
// DEBUGGING UTILITIES
// ==========================================

/**
 * Dump variable to log (for debugging)
 * 
 * @param mixed $var Variable to dump
 * @param string $label Optional label
 */
function logDump($var, $label = 'Dump') {
    $dump = print_r($var, true);
    logDebug("$label: $dump");
}

/**
 * Get last N log entries from file
 * 
 * @param string $log_file Log file path
 * @param int $lines Number of lines to return
 * @return string Last N lines from log
 */
function getTailFromLog($log_file, $lines = 50) {
    if (!is_file($log_file)) {
        return "Log file not found: $log_file";
    }
    
    $file_content = file_get_contents($log_file);
    $lines_array = explode("\n", $file_content);
    
    return implode("\n", array_slice($lines_array, -$lines));
}

/**
 * Clear old log files
 * 
 * @param int $days_old Delete logs older than this many days
 */
function clearOldLogs($days_old = 30) {
    $cutoff = time() - ($days_old * 24 * 60 * 60);
    
    foreach (glob(LOG_DIR . '*.log') as $file) {
        if (filemtime($file) < $cutoff) {
            unlink($file);
        }
    }
    
    logInfo("Cleaned up logs older than $days_old days");
}

// ==========================================
// USAGE IN DATABASE OPERATIONS
// ==========================================

/*
// Example 1: Log database operation
try {
    $start = microtime(true);
    $stmt = $pdo->prepare("SELECT * FROM users WHERE id = ?");
    $stmt->execute([$user_id]);
    $time = (microtime(true) - $start) * 1000;
    logDatabaseOperation('SELECT', 'SELECT * FROM users WHERE id = ?', $time, true);
} catch (PDOException $e) {
    logDatabaseOperation('SELECT', 'SELECT * FROM users WHERE id = ?', 0, false);
    logError("Database error: " . $e->getMessage());
}

// Example 2: Log authentication
if ($success) {
    logAuthenticationAttempt('user123', true);
    $_SESSION['user_id'] = $user_id;
} else {
    logAuthenticationAttempt('user123', false, 'Invalid password');
}

// Example 3: Log security event
if (!hash_equals($expected_csrf, $provided_csrf)) {
    logSecurityEvent('CSRF token mismatch', ['endpoint' => $_SERVER['REQUEST_URI']]);
}

// Example 4: Initialize on startup
require_once 'error_handler.php';
initializeErrorHandling();

// Then use logging throughout:
logInfo("User logged in", ['user_id' => 123]);
logWarning("High memory usage", ['memory_mb' => memory_get_usage() / 1024 / 1024]);
logError("Database connection failed");
logDebug("Variable state", ['var' => $value]);
*/

?>
