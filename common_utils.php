<?php
/**
 * COMMON_UTILS.PHP
 * Shared utility functions used across the application
 * 
 * This file consolidates all duplicate functions that were previously
 * defined in admin_dashboard.php, employee_dashboard.php, and add_employee.php
 * 
 * Usage: require_once 'common_utils.php'; in all PHP files
 */

// ==========================================
// STRING NORMALIZATION
// ==========================================

/**
 * Normalize person's name (trim, case conversion)
 * 
 * @param string $name Raw name from user input
 * @return string Normalized name
 * 
 * Example:
 *   normalizeName("  jOhN dOe  ") → "John Doe"
 */
function normalizeName($name) {
    if (!is_string($name)) {
        return '';
    }
    
    // Trim whitespace
    $name = trim($name);
    
    // Convert to title case (first letter of each word uppercase)
    $name = ucwords(mb_strtolower($name, 'UTF-8'), " \t\r\n\f\v-");
    
    // Remove extra spaces
    $name = preg_replace('/\s+/', ' ', $name);
    
    return $name;
}

/**
 * Validate that name contains only allowed characters
 * 
 * @param string $name Name to validate
 * @return bool True if valid, false if invalid
 * 
 * Allowed: Letters, spaces, hyphens, apostrophes
 * Examples:
 *   isValidName("John Doe") → true
 *   isValidName("Jean-Pierre") → true
 *   isValidName("O'Brien") → true
 *   isValidName("John123") → false
 *   isValidName("@Invalid") → false
 */
function isValidName($name) {
    if (!is_string($name) || strlen($name) === 0) {
        return false;
    }
    
    // Allow: Unicode letters, spaces, hyphens, apostrophes
    // Reject: Numbers, special characters
    if (!preg_match("/^[\p{L}\s\-']+$/u", $name)) {
        return false;
    }
    
    // Check length
    if (strlen($name) < 2 || strlen($name) > 100) {
        return false;
    }
    
    // Reject if mostly spaces
    if (strlen(str_replace(' ', '', $name)) < 2) {
        return false;
    }
    
    return true;
}

// ==========================================
// FORMATTING UTILITIES
// ==========================================

/**
 * Generate initials from a person's name
 * 
 * @param string $name Full name
 * @param int $count Number of initials (default 2)
 * @return string Uppercase initials
 * 
 * Example:
 *   initials("John Michael Doe") → "JM"
 *   initials("John Michael Doe", 3) → "JMD"
 *   initials("John") → "JO"
 */
function initials($name, $count = 2) {
    if (!is_string($name) || strlen($name) === 0) {
        return '';
    }
    
    // Split name into parts
    $parts = explode(' ', trim($name));
    
    // Filter out empty parts
    $parts = array_filter($parts, function($part) {
        return strlen($part) > 0;
    });
    
    if (count($parts) === 0) {
        return '';
    }
    
    // Get first letter of each part (up to $count)
    $initials_array = [];
    foreach (array_slice($parts, 0, $count) as $part) {
        $initials_array[] = mb_strtoupper(mb_substr($part, 0, 1, 'UTF-8'), 'UTF-8');
    }
    
    return implode('', $initials_array);
}

/**
 * Format currency for display
 * 
 * @param float|int $amount Amount to format
 * @param string $currency Currency code (default "INR")
 * @param int $decimals Number of decimal places
 * @return string Formatted currency string
 * 
 * Example:
 *   formatCurrency(10000) → "₹ 10,000.00"
 *   formatCurrency(1500.5, "USD") → "$ 1,500.50"
 */
function formatCurrency($amount, $currency = 'INR', $decimals = 2) {
    // Currency symbols
    $symbols = [
        'INR' => '₹',
        'USD' => '$',
        'EUR' => '€',
        'GBP' => '£',
        'JPY' => '¥',
    ];
    
    $symbol = $symbols[$currency] ?? $currency;
    
    // Format with thousand separators and decimals
    $formatted = number_format((float)$amount, $decimals, '.', ',');
    
    return "$symbol $formatted";
}

// ==========================================
// PHONE NUMBER HANDLING
// ==========================================

/**
 * Normalize Indian mobile number format
 * 
 * @param string $phone Phone number input
 * @return string Normalized phone (10 digits only) or empty if invalid
 * 
 * Accepts:
 *   - "9876543210"
 *   - "+91 9876 543210"
 *   - "0919876543210"
 *   - "+919876543210"
 * 
 * Returns: "9876543210" (10 digits)
 */
function normalizeIndianMobile($phone) {
    if (!is_string($phone)) {
        return '';
    }
    
    // Remove all non-digits
    $phone = preg_replace('/\D/', '', $phone);
    
    // Handle +91 prefix (India country code)
    if (strlen($phone) === 12 && strpos($phone, '91') === 0) {
        $phone = substr($phone, 2);  // Remove "91"
    }
    
    // Handle leading 0 (for landlines)
    if (strlen($phone) === 11 && strpos($phone, '0') === 0) {
        $phone = substr($phone, 1);  // Remove "0"
    }
    
    // Should be exactly 10 digits
    if (strlen($phone) !== 10) {
        return '';
    }
    
    // First digit should be 6-9 (valid for Indian mobile)
    if ($phone[0] < '6' || $phone[0] > '9') {
        return '';
    }
    
    return $phone;
}

/**
 * Validate Indian phone number
 * 
 * @param string $phone Phone number to validate
 * @return bool True if valid Indian mobile
 */
function isValidIndianMobile($phone) {
    $normalized = normalizeIndianMobile($phone);
    return strlen($normalized) === 10;
}

/**
 * Format phone number for display
 * 
 * @param string $phone 10-digit phone number
 * @return string Formatted as "XXXX XXXXXX" or with country code
 * 
 * Example:
 *   formatPhoneNumber("9876543210") → "9876 543210"
 *   formatPhoneNumber("9876543210", true) → "+91 9876 543210"
 */
function formatPhoneNumber($phone, $with_country_code = false) {
    $normalized = normalizeIndianMobile($phone);
    
    if (strlen($normalized) !== 10) {
        return $phone;  // Return original if invalid
    }
    
    if ($with_country_code) {
        return "+91 " . substr($normalized, 0, 4) . " " . substr($normalized, 4);
    }
    
    return substr($normalized, 0, 4) . " " . substr($normalized, 4);
}

// ==========================================
// EMAIL VALIDATION
// ==========================================

/**
 * Validate email address
 * 
 * @param string $email Email to validate
 * @return bool True if email appears valid
 * 
 * Note: This only checks format, not if the email actually exists
 */
function isValidEmail($email) {
    if (!is_string($email)) {
        return false;
    }
    
    // Use PHP's built-in filter
    return filter_var($email, FILTER_VALIDATE_EMAIL) !== false;
}

/**
 * Normalize email (lowercase, trim)
 * 
 * @param string $email Email to normalize
 * @return string Normalized email
 */
function normalizeEmail($email) {
    return mb_strtolower(trim($email), 'UTF-8');
}

// ==========================================
// DATE/TIME UTILITIES
// ==========================================

/**
 * Format date for display
 * 
 * @param string $date Date string or timestamp
 * @param string $format Format string (default: "d M Y")
 * @return string Formatted date
 * 
 * Example:
 *   formatDate("2024-06-04") → "04 Jun 2024"
 *   formatDate("2024-06-04", "d/m/Y") → "04/06/2024"
 */
function formatDate($date, $format = 'd M Y') {
    if (is_numeric($date)) {
        $timestamp = (int)$date;
    } else {
        $timestamp = strtotime($date);
    }
    
    if ($timestamp === false) {
        return $date;  // Return original if invalid
    }
    
    return date($format, $timestamp);
}

/**
 * Calculate age from date of birth
 * 
 * @param string $dob Date of birth (YYYY-MM-DD)
 * @return int Age in years
 */
function calculateAge($dob) {
    try {
        $birth = new DateTime($dob);
        $today = new DateTime();
        $age = $today->diff($birth)->y;
        return $age;
    } catch (Exception $e) {
        return null;
    }
}

// ==========================================
// VALIDATION UTILITIES
// ==========================================

/**
 * Validate date format and that date is valid
 * 
 * @param string $date Date string
 * @param string $format Expected format (default: "Y-m-d")
 * @return bool True if valid date
 * 
 * Example:
 *   isValidDate("2024-06-04", "Y-m-d") → true
 *   isValidDate("2024-13-01", "Y-m-d") → false (invalid month)
 */
function isValidDate($date, $format = 'Y-m-d') {
    try {
        $d = DateTime::createFromFormat($format, $date);
        return $d && $d->format($format) === $date;
    } catch (Exception $e) {
        return false;
    }
}

/**
 * Validate that date is not in the future
 * 
 * @param string $date Date to check
 * @return bool True if date is today or in the past
 */
function isNotFutureDate($date) {
    try {
        $check_date = new DateTime($date);
        $today = new DateTime('today');
        return $check_date <= $today;
    } catch (Exception $e) {
        return false;
    }
}

/**
 * Validate that date is not in the past
 * 
 * @param string $date Date to check
 * @return bool True if date is today or in the future
 */
function isNotPastDate($date) {
    try {
        $check_date = new DateTime($date);
        $today = new DateTime('today');
        return $check_date >= $today;
    } catch (Exception $e) {
        return false;
    }
}

// ==========================================
// SAFE OUTPUT (XSS PREVENTION)
// ==========================================

/**
 * Safely output HTML (escape HTML entities)
 * 
 * @param string $text Text to output
 * @return string HTML-escaped text safe for output
 * 
 * Example:
 *   echo htmlEscape("<script>alert('XSS')</script>");
 *   Output: &lt;script&gt;alert('XSS')&lt;/script&gt;
 */
function htmlEscape($text) {
    return htmlspecialchars($text, ENT_QUOTES, 'UTF-8');
}

/**
 * Sanitize HTML (allow some tags, prevent XSS)
 * 
 * @param string $html HTML to sanitize
 * @param array $allowed_tags Allowed HTML tags
 * @return string Sanitized HTML
 * 
 * Example:
 *   $safe = sanitizeHTML($user_input, ['p', 'br', 'strong', 'em']);
 */
function sanitizeHTML($html, $allowed_tags = ['p', 'br', 'strong', 'em', 'u', 'i', 'b']) {
    // Create tag string for strip_tags
    $tag_string = '<' . implode('><', $allowed_tags) . '>';
    
    // Remove all tags except allowed
    $html = strip_tags($html, $tag_string);
    
    // Remove any event handlers
    $html = preg_replace('/on\w+\s*=\s*["\']?.*?["\']?[\s>]/i', '', $html);
    
    return $html;
}

// ==========================================
// ARRAY UTILITIES
// ==========================================

/**
 * Get value from array with default
 * 
 * @param array $array Array to search
 * @param string|int $key Key to find
 * @param mixed $default Default value if not found
 * @return mixed Value from array or default
 * 
 * Usage: getArrayValue($config, 'debug', false);
 */
function getArrayValue($array, $key, $default = null) {
    return isset($array[$key]) ? $array[$key] : $default;
}

/**
 * Check if array has required keys
 * 
 * @param array $array Array to check
 * @param array $required_keys Keys that must exist
 * @return array|null Null if all exist, else array of missing keys
 */
function getMissingKeys($array, $required_keys) {
    $missing = [];
    foreach ($required_keys as $key) {
        if (!isset($array[$key])) {
            $missing[] = $key;
        }
    }
    return count($missing) === 0 ? null : $missing;
}

// ==========================================
// USAGE EXAMPLES
// ==========================================

/*
// In your PHP files, use these centralized functions:

require_once 'common_utils.php';

// String normalization
$safe_name = normalizeName($_POST['name']);
if (!isValidName($safe_name)) {
    $_SESSION['error'] = 'Invalid name format';
}

// Phone validation
$phone = normalizeIndianMobile($_POST['phone']);
if (!$phone) {
    $_SESSION['error'] = 'Invalid phone number';
}

// Date validation
if (!isValidDate($_POST['dob'], 'Y-m-d')) {
    $_SESSION['error'] = 'Invalid date';
}
if (!isNotFutureDate($_POST['dob'])) {
    $_SESSION['error'] = 'DOB cannot be in future';
}

// Safe output
echo htmlEscape($user_name);  // Prevents XSS

// Format display
echo formatDate($created_at, 'd M Y');
echo formatCurrency($amount, 'INR');
echo formatPhoneNumber($phone, true);
*/

?>
