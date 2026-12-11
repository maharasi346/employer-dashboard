<?php
/**
 * Add Employee Script
 * This script handles adding a new employee to the database.
 * It generates a unique user_id (EMP-XXXX format) and a secure password,
 * hashes the password, and inserts the employee details.
 * 
 * UPDATED: Uses centralized utilities for security and code reuse
 */

// Initialize error handling
require_once 'error_handler.php';
initializeErrorHandling();

// Authorization check
require_once 'auth_guard.php';

if (($_SESSION['role'] ?? '') !== 'admin') {
    logSecurityEvent('Unauthorized access attempt to add_employee.php');
    header('Location: login.php');
    exit();
}

// Include utilities
require_once 'common_utils.php';      // Shared string/validation functions
require_once 'password_utils.php';    // Secure password handling
require_once 'file_upload_utils.php'; // Secure file uploads
require_once 'db.php';                // Database connection

function bloodGroupOptions(): array {
    return ['A+', 'A-', 'B+', 'B-', 'AB+', 'AB-', 'O+', 'O-'];
}

function maritalStatusOptions(): array {
    return ['Unmarried', 'Married', 'Divorced', 'Widowed'];
}

function employeeStatusOptions(): array {
    return ['Internship', 'Employee', 'Freelancer', 'Inactive'];
}

function isValidDateValue(string $value): bool {
    $date = DateTime::createFromFormat('Y-m-d', $value);
    return $date instanceof DateTime && $date->format('Y-m-d') === $value;
}

/**
 * Generate a unique user_id in the format EMP-XXXX
 * @param PDO $pdo Database connection
 * @return string Unique user_id
 */
function generateUniqueUserId($pdo) {
    $stmt = $pdo->query("SELECT MAX(CAST(SUBSTRING(user_id, 5) AS UNSIGNED)) AS max_num FROM employee_profile");
    $max_num = $stmt->fetchColumn();
    $next_num = $max_num ? $max_num + 1 : 1;
    return 'EMP-' . str_pad($next_num, 4, '0', STR_PAD_LEFT);
}

// Check if the request is POST
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    try {
        logInfo('Employee creation request received', ['admin_id' => $_SESSION['user_id'] ?? 'unknown']);
        
        // Sanitize and validate input data (using centralized common_utils.php)
        $name = normalizeName($_POST['name'] ?? '');
        $phone = normalizeIndianMobile($_POST['phone'] ?? '');
        $email = normalizeEmail($_POST['company_email'] ?? ($_POST['email'] ?? ''));
        $personal_email = normalizeEmail($_POST['personal_email'] ?? '');
        $blood_group = strtoupper(trim($_POST['blood_group'] ?? ''));
        $marital_status = trim($_POST['marital_status'] ?? '');
        $employee_status = trim($_POST['employee_status'] ?? 'Employee');
        $address = trim($_POST['address'] ?? '');
        $date_of_birth = trim($_POST['date_of_birth'] ?? '');
        $joining_date = trim($_POST['joining_date'] ?? '');

        // Validate name
        if (!isValidName($name)) {
            throw new Exception("Name must contain only letters and be 2-100 characters.");
        }

        // Validate emails
        if (!isValidEmail($email)) {
            throw new Exception("Invalid company email format.");
        }
        if (!isValidEmail($personal_email)) {
            throw new Exception("Invalid personal email format.");
        }

        // Validate phone (using centralized function)
        if (!isValidIndianMobile($phone)) {
            throw new Exception("Mobile must be a valid 10-digit Indian number.");
        }
        $phone = normalizeIndianMobile($phone);  // Normalize to 10 digits

        // Validate blood group
        $valid_blood_groups = ['A+', 'A-', 'B+', 'B-', 'AB+', 'AB-', 'O+', 'O-'];
        if (!in_array($blood_group, $valid_blood_groups, true)) {
            throw new Exception("Invalid blood group.");
        }

        // Validate marital status
        $valid_statuses = ['Unmarried', 'Married', 'Divorced', 'Widowed'];
        if (!in_array($marital_status, $valid_statuses, true)) {
            throw new Exception("Invalid marital status.");
        }

        // Validate employee status
        $valid_emp_statuses = ['Internship', 'Employee', 'Freelancer', 'Inactive'];
        if (!in_array($employee_status, $valid_emp_statuses, true)) {
            throw new Exception("Invalid employee status.");
        }

        // Validate address
        if (strlen($address) < 5 || strlen($address) > 255) {
            throw new Exception("Address must be 5-255 characters.");
        }

        // Validate dates
        if (!isValidDate($date_of_birth, 'Y-m-d') || !isNotFutureDate($date_of_birth)) {
            throw new Exception("Invalid date of birth (must be in past).");
        }
        if (!isValidDate($joining_date, 'Y-m-d')) {
            throw new Exception("Invalid joining date.");
        }

        // Generate unique user_id
        $user_id = generateUniqueUserId($pdo);

        // Generate SECURE password (12 chars with special chars)
        $plain_password = generateSecurePassword(12, true);
        
        // Validate password strength
        $pwd_validation = validatePasswordStrength($plain_password);
        if (!$pwd_validation['valid']) {
            logWarning('Generated password failed strength validation (unexpected)', 
                ['errors' => $pwd_validation['errors']]);
        }
        
        // Hash password securely
        $password_hash = hashPassword($plain_password);

        // Handle file upload securely
        $profile_photo_path = null;
        if (!empty($_FILES['profile_photo']['name'])) {
            $upload_result = saveUploadedFile($_FILES['profile_photo'], 'image/jpeg', 'profile_');
            if (!$upload_result['success']) {
                throw new Exception("Profile photo upload failed: " . $upload_result['error']);
            }
            $profile_photo_path = $upload_result['filename'];
            logInfo('Profile photo uploaded', ['filename' => basename($profile_photo_path)]);
        }

        // BEGIN TRANSACTION for data integrity
        $pdo->beginTransaction();

        // Insert into PERSON table
        $personStmt = $pdo->prepare("
            INSERT INTO person (name, email, phone, address, profile_photo, password_hash, status)
            VALUES (?, ?, ?, ?, ?, ?, 'active')
        ");
        $personStmt->execute([
            $name,
            $email,
            $phone,
            $address,
            $profile_photo_path,
            $password_hash,
        ]);
        $personId = (int) $pdo->lastInsertId();
        logDebug('Person record created', ['person_id' => $personId]);

        // Insert into EMPLOYEE_PROFILE table (NO plain_password!)
        $profileStmt = $pdo->prepare("
            INSERT INTO employee_profile (
                person_id,
                user_id,
                personal_email,
                blood_group,
                marital_status,
                date_of_birth,
                joining_date,
                employee_status,
                coins,
                status
            )
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, 0, 'active')
        ");
        $profileStmt->execute([
            $personId,
            $user_id,
            $personal_email,
            $blood_group,
            $marital_status,
            $date_of_birth,
            $joining_date,
            $employee_status,
        ]);
        logDebug('Employee profile created', ['employee_id' => $personId, 'user_id' => $user_id]);

        // Insert into PERSON_ROLE table
        $roleStmt = $pdo->prepare("
            INSERT INTO person_role (person_id, role_id, status)
            SELECT ?, id, 'active' FROM role WHERE role_name = 'Employee'
        ");
        $roleStmt->execute([$personId]);
        logDebug('Employee role assigned');

        // COMMIT TRANSACTION
        $pdo->commit();

        // Log successful employee creation
        logInfo('Employee created successfully', [
            'user_id' => $user_id,
            'name' => $name,
            'email' => $email,
            'created_by' => $_SESSION['user_id'] ?? 'unknown'
        ]);

        // Success response
        $_SESSION['success'] = "Employee added successfully!<br>
            <strong>User ID:</strong> $user_id<br>
            <strong>Temporary Password:</strong> $plain_password<br>
            <em>Please send these credentials to the employee securely.</em>";
        
        header('Location: admin_dashboard.php?view=employees');
        exit();

    } catch (Exception $e) {
        // Rollback on any error
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        
        // Log the error
        logError('Employee creation failed', [
            'error' => $e->getMessage(),
            'admin_id' => $_SESSION['user_id'] ?? 'unknown'
        ]);
        
        // Determine if it's a duplicate key error
        if (strpos($e->getMessage(), '23000') !== false || strpos($e->getMessage(), 'Duplicate') !== false) {
            $_SESSION['error'] = "Error: Email or User ID already exists in the system.";
        } else {
            $_SESSION['error'] = "Error creating employee: " . htmlspecialchars($e->getMessage());
        }
        
        header('Location: admin_dashboard.php?view=add_employee&error=1');
        exit();
    }

} else {
    // Display form for GET requests
    ?>
    <h1>Add New Employee</h1>
    <div style="max-width: 600px; margin: 20px auto;">
        <form method="POST" enctype="multipart/form-data">
            <div>
                <label>Name: <span style="color:red;">*</span></label>
                <input type="text" name="name" required pattern="^[\p{L}\s\-']{2,100}$" title="Only letters, spaces, hyphens">
            </div>
            
            <div>
                <label>Company Email: <span style="color:red;">*</span></label>
                <input type="email" name="company_email" required>
            </div>
            
            <div>
                <label>Personal Email: <span style="color:red;">*</span></label>
                <input type="email" name="personal_email" required>
            </div>
            
            <div>
                <label>Phone: <span style="color:red;">*</span></label>
                <input type="tel" name="phone" required pattern="[6-9][0-9]{9}" placeholder="10-digit Indian number">
            </div>
            
            <div>
                <label>Date of Birth: <span style="color:red;">*</span></label>
                <input type="date" name="date_of_birth" required>
            </div>
            
            <div>
                <label>Joining Date: <span style="color:red;">*</span></label>
                <input type="date" name="joining_date" required>
            </div>
            
            <div>
                <label>Blood Group: <span style="color:red;">*</span></label>
                <select name="blood_group" required>
                    <option value="">Select...</option>
                    <option value="A+">A+</option>
                    <option value="A-">A-</option>
                    <option value="B+">B+</option>
                    <option value="B-">B-</option>
                    <option value="AB+">AB+</option>
                    <option value="AB-">AB-</option>
                    <option value="O+">O+</option>
                    <option value="O-">O-</option>
                </select>
            </div>
            
            <div>
                <label>Marital Status: <span style="color:red;">*</span></label>
                <select name="marital_status" required>
                    <option value="">Select...</option>
                    <option value="Unmarried">Unmarried</option>
                    <option value="Married">Married</option>
                    <option value="Divorced">Divorced</option>
                    <option value="Widowed">Widowed</option>
                </select>
            </div>
            
            <div>
                <label>Employee Status: <span style="color:red;">*</span></label>
                <select name="employee_status" required>
                    <option value="">Select...</option>
                    <option value="Internship">Internship</option>
                    <option value="Employee">Employee</option>
                    <option value="Freelancer">Freelancer</option>
                    <option value="Inactive">Inactive</option>
                </select>
            </div>
            
            <div>
                <label>Address: <span style="color:red;">*</span></label>
                <textarea name="address" required rows="3"></textarea>
            </div>
            
            <div>
                <label>Profile Photo:</label>
                <input type="file" name="profile_photo" accept="image/jpeg,image/png">
                <small>(JPG or PNG, max 10 MB)</small>
            </div>
            
            <div>
                <button type="submit">Add Employee</button>
                <a href="admin_dashboard.php"><button type="button">Cancel</button></a>
            </div>
        </form>
    </div>
    <?php
}
?>

