<?php
use PHPMailer\PHPMailer\PHPMailer;
use PHPMailer\PHPMailer\Exception;

require 'PHPMailer/src/Exception.php';
require 'PHPMailer/src/PHPMailer.php';
require 'PHPMailer/src/SMTP.php';
/**
 * Get tuition fee for a specific program from tuition_settings table
 */
function getTuitionFeeFromSettings($pdo, $program) {
    // Get the total from tuition_settings (sum of Registration + Tuition fee + Misc. fee)
    $stmt = $pdo->prepare("SELECT SUM(cash) as total_cash FROM tuition_settings WHERE program = ?");
    $stmt->execute([$program]);
    $result = $stmt->fetch(PDO::FETCH_ASSOC);
    return $result['total_cash'] ?? 0;
}

/**
 * Get all tuition fees from tuition_settings table
 */
function getAllTuitionFees($pdo) {
    $programs = ['NURSERY', 'KINDERGARTEN 1', 'KINDERGARTEN 2'];
    $fees = [];
    foreach($programs as $program) {
        $fees[$program] = getTuitionFeeFromSettings($pdo, $program);
    }
    return $fees;
}

/**
 * Sanitize input data
 */
function sanitize($data) {
    return htmlspecialchars(strip_tags(trim($data)));
}

function requireRole($allowed_roles, $pdo = null) {
    if (session_status() === PHP_SESSION_NONE) {
        session_start();
    }

    $allowed_roles = (array)$allowed_roles;
    $role = $_SESSION['role'] ?? '';
    if (!in_array($role, $allowed_roles, true)) {
        $redirect_role = $allowed_roles[0] ?? '';
        header("Location: login.php" . ($redirect_role ? "?role=" . urlencode($redirect_role) : ""));
        exit();
    }

    if ($pdo) {
        enforceMaintenanceMode($pdo);
    }
}

/**
 * Validate email format
 */
function validateEmail($email) {
    return filter_var($email, FILTER_VALIDATE_EMAIL);
}

/**
 * Validate date format
 */
function validateDate($date, $format = 'Y-m-d') {
    $d = DateTime::createFromFormat($format, $date);
    return $d && $d->format($format) === $date;
}

/**
 * Generate alphanumeric reference number (Panelist Request)
 * Format: DB2026-A1B2C3
 */
function generateReferenceNumber() {
    $prefix = 'DB';
    $year = date('Y');
    $random = strtoupper(substr(uniqid(), -6));
    return $prefix . $year . '-' . $random;
}

/**
 * Log activity
 */
function logActivity($pdo, $user_id, $action, $details) {
    $stmt = $pdo->prepare("INSERT INTO audit_log (user_id, action, table_name, record_id, old_data, new_data, ip_address) VALUES (?, ?, 'system', 0, ?, ?, ?)");
    $stmt->execute([$user_id, $action, $action, $details, $_SERVER['REMOTE_ADDR'] ?? null]);
}

function ensureColumn($pdo, $table, $column, $definition) {
    try {
        $stmt = $pdo->prepare("
            SELECT COUNT(*)
            FROM INFORMATION_SCHEMA.COLUMNS
            WHERE TABLE_SCHEMA = DATABASE()
              AND TABLE_NAME = ?
              AND COLUMN_NAME = ?
        ");
        $stmt->execute([$table, $column]);
        if ((int)$stmt->fetchColumn() === 0) {
            $pdo->exec("ALTER TABLE `$table` ADD `$column` $definition");
        }
    } catch (Exception $e) {
        error_log("Unable to ensure column {$table}.{$column}: " . $e->getMessage());
    }
}

function ensureCoreSchema($pdo) {
    ensureSystemSettingsTable($pdo);
    ensureStudentIdColumn($pdo);
    ensureColumn($pdo, 'users', 'employee_name', "VARCHAR(100) NULL AFTER `password_hash`");
    ensureColumn($pdo, 'users', 'status', "ENUM('Active','Inactive','Archived') NOT NULL DEFAULT 'Active' AFTER `role`");
    ensureColumn($pdo, 'users', 'is_archived', "TINYINT(1) NOT NULL DEFAULT 0 AFTER `is_active`");
    ensureColumn($pdo, 'users', 'archived_at', "DATETIME NULL AFTER `is_archived`");

    try {
        ensureStudentIdSequenceTable($pdo);

        $pdo->exec("CREATE TABLE IF NOT EXISTS maintenance_records (
            id INT AUTO_INCREMENT PRIMARY KEY,
            module_key VARCHAR(50) NOT NULL,
            code VARCHAR(80) NULL,
            name VARCHAR(150) NOT NULL,
            description TEXT NULL,
            amount DECIMAL(10,2) NULL,
            school_year VARCHAR(20) NULL,
            grade_level VARCHAR(80) NULL,
            status ENUM('Active','Inactive','Archived') NOT NULL DEFAULT 'Active',
            created_by INT NULL,
            updated_by INT NULL,
            archived_at DATETIME NULL,
            created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
            updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            INDEX idx_maintenance_module_status (module_key, status),
            CONSTRAINT fk_maintenance_created_by FOREIGN KEY (created_by) REFERENCES users(user_id) ON DELETE SET NULL,
            CONSTRAINT fk_maintenance_updated_by FOREIGN KEY (updated_by) REFERENCES users(user_id) ON DELETE SET NULL
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    } catch (Exception $e) {
        error_log("Unable to ensure core schema: " . $e->getMessage());
    }
}

function ensureSystemSettingsTable($pdo) {
    try {
        $pdo->exec("CREATE TABLE IF NOT EXISTS system_settings (
            setting_key VARCHAR(100) NOT NULL PRIMARY KEY,
            setting_value TEXT NULL,
            updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

        $stmt = $pdo->prepare("INSERT IGNORE INTO system_settings (setting_key, setting_value) VALUES (?, ?)");
        $stmt->execute(['maintenance_mode', '0']);
    } catch (Exception $e) {
        error_log("Unable to ensure system_settings table: " . $e->getMessage());
    }
}

/**
 * Get system setting
 */
function getSetting($pdo, $key) {
    try {
        ensureSystemSettingsTable($pdo);
        $stmt = $pdo->prepare("SELECT setting_value FROM system_settings WHERE setting_key = ?");
        $stmt->execute([$key]);
        $result = $stmt->fetch(PDO::FETCH_ASSOC);
        return $result ? $result['setting_value'] : null;
    } catch (Exception $e) {
        error_log("Unable to load setting {$key}: " . $e->getMessage());
        return null;
    }
}

/**
 * Update system setting
 */
function updateSetting($pdo, $key, $value) {
    try {
        ensureSystemSettingsTable($pdo);
        $stmt = $pdo->prepare("INSERT INTO system_settings (setting_key, setting_value) VALUES (?, ?) ON DUPLICATE KEY UPDATE setting_value = ?");
        $updated = $stmt->execute([$key, $value, $value]);
        if ($key === 'maintenance_mode') {
            error_log("Maintenance mode " . ($value === '1' ? 'enabled' : 'disabled') . " by user " . ($_SESSION['username'] ?? 'system'));
        }
        return $updated;
    } catch (Exception $e) {
        error_log("Unable to update setting {$key}: " . $e->getMessage());
        return false;
    }
}

function isMaintenanceAllowedRole($role) {
    return in_array($role, ['admin', 'registrar', 'cashier'], true);
}

/**
 * Keep public/non-staff users out of the system while maintenance mode is enabled.
 */
function enforceMaintenanceMode($pdo) {
    if (session_status() === PHP_SESSION_NONE) {
        session_start();
    }

    $current_page = basename($_SERVER['SCRIPT_NAME'] ?? '');

    $allowed_pages = [ 'logout.php', 'welcome.php', 'maintenance.php' ];


    if (in_array($current_page, ['logout.php'], true)) {
        return;
    }

    $role = $_SESSION['role'] ?? '';
    $maintenance = getSetting($pdo, 'maintenance_mode');
    if ($maintenance !== '1') {
        return;
    }

    if (isMaintenanceAllowedRole($role)) {
        error_log("Maintenance mode allowed staff route: {$current_page} role={$role} user=" . ($_SESSION['username'] ?? 'unknown'));
        return;
    }

    error_log("Maintenance mode blocked route: {$current_page} role=" . ($role ?: 'guest') . " user=" . ($_SESSION['username'] ?? 'guest'));
    renderMaintenancePage();
}

/**
 * Block public/non-staff modules during maintenance even when a staff user is logged in.
 */
function enforcePublicMaintenanceMode($pdo) {
    if (session_status() === PHP_SESSION_NONE) {
        session_start();
    }

    $current_page = basename($_SERVER['SCRIPT_NAME'] ?? '');
    $maintenance = getSetting($pdo, 'maintenance_mode');

    if ($maintenance === null) {
        error_log("Maintenance mode setting missing or unavailable on public route: {$current_page}");
        return;
    }

    if ($maintenance !== '1') {
        error_log("Maintenance mode inactive public route access: {$current_page} role=" . ($_SESSION['role'] ?? 'guest') . " user=" . ($_SESSION['username'] ?? 'guest'));
        return;
    }

    error_log("Maintenance mode blocked public route: {$current_page} role=" . ($_SESSION['role'] ?? 'guest') . " user=" . ($_SESSION['username'] ?? 'guest'));
    renderMaintenancePage();
}

function renderMaintenancePage($message = 'System is currently under maintenance. Please try again later.') {
        http_response_code(503);
        ?>
        <!DOCTYPE html>
        <html lang="en">
        <head>
            <meta charset="UTF-8">
            <meta name="viewport" content="width=device-width, initial-scale=1.0">
            <title>System Maintenance</title>
            <link rel="icon" type="image/png" href="images/logo.png">
            <style>
                * { box-sizing: border-box; margin: 0; padding: 0; }
                body { min-height: 100vh; display: flex; align-items: center; justify-content: center; background: #f4f6f8; font-family: 'Segoe UI', sans-serif; padding: 24px; color: #2c3e50; }
                .maintenance-card { width: 100%; max-width: 520px; background: #fff; border-radius: 10px; padding: 32px; text-align: center; box-shadow: 0 12px 30px rgba(44,62,80,.12); border-top: 5px solid #e67e22; }
                .maintenance-card img { height: 68px; margin-bottom: 18px; }
                .maintenance-card h1 { font-size: 26px; margin-bottom: 10px; }
                .maintenance-card p { color: #607080; line-height: 1.55; margin-bottom: 18px; }
                .staff-actions { display: flex; gap: 8px; justify-content: center; flex-wrap: wrap; }
                .staff-link { display: inline-block; color: #fff; background: #2c3e50; text-decoration: none; padding: 10px 16px; border-radius: 6px; font-weight: 600; }
            </style>
        </head>
        <body>
            <main class="maintenance-card">
                <img src="images/logo.png" alt="Daily Bread Learning Center">
                <h1>System Maintenance</h1>
                <p><?php echo htmlspecialchars($message); ?></p>
                <div class="staff-actions">
                    <a class="staff-link" href="login.php?role=admin">Admin Login</a>
                    <a class="staff-link" href="login.php?role=registrar">Registrar Login</a>
                    <a class="staff-link" href="login.php?role=cashier">Cashier Login</a>
                </div>
            </main>
            <script>console.info('Maintenance mode page rendered.');</script>
        </body>
        </html>
        <?php
        exit();
}

function ensureStudentIdColumn($pdo) {
    try {
        $stmt = $pdo->query("SHOW COLUMNS FROM enrollees LIKE 'student_id'");
        if (!$stmt->fetch(PDO::FETCH_ASSOC)) {
            $pdo->exec("ALTER TABLE enrollees ADD student_id VARCHAR(10) NULL UNIQUE AFTER enrollee_id");
        }
    } catch (Exception $e) {
        error_log("Unable to ensure student_id column: " . $e->getMessage());
    }
}

function ensureStudentIdSequenceTable($pdo) {
    if ($pdo->inTransaction()) {
        return;
    }

    $pdo->exec("CREATE TABLE IF NOT EXISTS student_id_sequences (
        enrollment_year INT NOT NULL PRIMARY KEY,
        last_sequence INT NOT NULL DEFAULT 0,
        updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
}

function generateStudentId($pdo, $created_at = null) {
    ensureStudentIdColumn($pdo);
    $timestamp = $created_at ? strtotime($created_at) : time();
    $year = (int)date('Y', $timestamp);

    ensureStudentIdSequenceTable($pdo);

    $insert = $pdo->prepare("INSERT IGNORE INTO student_id_sequences (enrollment_year, last_sequence) VALUES (?, 0)");
    $insert->execute([$year]);

    $stmt = $pdo->prepare("SELECT last_sequence FROM student_id_sequences WHERE enrollment_year = ? FOR UPDATE");
    $stmt->execute([$year]);
    $sequence = ((int)$stmt->fetchColumn()) + 1;

    do {
        $student_id = $year . '-' . str_pad((string)$sequence, 5, '0', STR_PAD_LEFT);
        $check = $pdo->prepare("SELECT COUNT(*) FROM enrollees WHERE student_id = ?");
        $check->execute([$student_id]);
        $exists = (int)$check->fetchColumn() > 0;
        if ($exists) {
            $sequence++;
        }
    } while ($exists);

    $update = $pdo->prepare("UPDATE student_id_sequences SET last_sequence = ? WHERE enrollment_year = ?");
    $update->execute([$sequence, $year]);

    return $student_id;
}

function assignStudentId($pdo, $enrollee_id, $created_at = null) {
    ensureStudentIdColumn($pdo);
    $student_id = generateStudentId($pdo, $created_at);
    $stmt = $pdo->prepare("UPDATE enrollees SET student_id = ? WHERE enrollee_id = ?");
    $stmt->execute([$student_id, $enrollee_id]);
    return $student_id;
}

function getStudentDisplayId($student) {
    return !empty($student['student_id']) ? $student['student_id'] : str_pad((string)$student['enrollee_id'], 6, '0', STR_PAD_LEFT);
}

/**
 * Send email notification
 */
function sendNotification($to, $subject, $message) {

    $mail = new PHPMailer(true);

    try {

        $mail->isSMTP();
        $mail->Host = 'smtp.gmail.com';
        $mail->SMTPAuth = true;

        // YOUR GMAIL
        $mail->Username = 'bersblob780@gmail.com';

        // APP PASSWORD
        $mail->Password = 'qayrkalaqhjoxxen';

        $mail->SMTPSecure = PHPMailer::ENCRYPTION_STARTTLS;
        $mail->Port = 587;

        $mail->setFrom('bersblob780@gmail.com', 'Daily Bread Learning Center');

        $mail->addAddress($to);

        $mail->isHTML(true);
        $mail->Subject = $subject;
        $mail->Body = $message;

        $mail->send();

        return true;

    } catch (Exception $e) {

        return false;

    }
}

/**
 * Calculate age from birthdate
 */
function calculateAge($birthdate) {
    $today = new DateTime();
    $diff = $today->diff(new DateTime($birthdate));
    return $diff->y;
}

/**
 * Validate age for preschool (3-6 years old)
 */
function isValidPreschoolAge($birthdate) {
    $age = calculateAge($birthdate);
    return ($age >= 3 && $age <= 6);
}

/**
 * Create backup of database
 */
function createBackup($pdo, $backup_path = 'backups/') {
    if (!is_dir($backup_path)) {
        mkdir($backup_path, 0777, true);
    }
    
    $filename = $backup_path . 'backup_' . date('Y-m-d_H-i-s') . '.sql';
    
    // Get all tables
    $tables = $pdo->query("SHOW TABLES")->fetchAll(PDO::FETCH_COLUMN);
    
    $output = "-- Daily Bread Learning Center Database Backup\n";
    $output .= "-- Date: " . date('Y-m-d H:i:s') . "\n\n";
    $output .= "SET FOREIGN_KEY_CHECKS=0;\n\n";
    
    foreach ($tables as $table) {
        // Get create table syntax
        $create = $pdo->query("SHOW CREATE TABLE $table")->fetch(PDO::FETCH_ASSOC);
        $output .= "DROP TABLE IF EXISTS `$table`;\n";
        $output .= $create['Create Table'] . ";\n\n";
        
        // Get data
        $rows = $pdo->query("SELECT * FROM $table")->fetchAll(PDO::FETCH_ASSOC);
        foreach ($rows as $row) {
            $values = array_map(function($value) use ($pdo) {
                return $value === null ? 'NULL' : $pdo->quote($value);
            }, array_values($row));
            $output .= "INSERT INTO `$table` VALUES (" . implode(', ', $values) . ");\n";
        }
        $output .= "\n";
    }
    
    $output .= "SET FOREIGN_KEY_CHECKS=1;\n";
    
    file_put_contents($filename, $output);
    return $filename;
}
/**
 * Validate contact numbers. Accepts Philippine mobile and landline formats;
 * blank values are valid for optional telephone fields.
 */
function isValidPhoneNumber($phone, $required = false) {
    $phone = trim((string)$phone);
    if ($phone === '') {
        return !$required;
    }

    $compact = preg_replace('/[\s\-\(\)]/', '', $phone);
    $mobile = '/^(09\d{9}|\+639\d{9})$/';
    $landline = '/^(\+63[2-8]\d{7,8}|0[2-8]\d{7,8})$/';
    return (bool)(preg_match($mobile, $compact) || preg_match($landline, $compact));
}

/**
 * Format currency
 */
function formatCurrency($amount) {
    return '₱' . number_format($amount, 2);
}

/**
 * Get student full name
 */
function getStudentFullName($student) {
    return htmlspecialchars($student['first_name'] . ' ' . $student['middle_name'] . ' ' . $student['last_name']);
}

/**
 * Get all system settings as array
 */
function getAllSettings($pdo) {
    $settings = [];
    $stmt = $pdo->query("SELECT setting_key, setting_value FROM system_settings");
    while($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
        $settings[$row['setting_key']] = $row['setting_value'];
    }
    return $settings;
}

/**
 * Validate file upload (type and size)
 */
function validatePaymentProof($file) {
    $allowed_types = ['image/jpeg', 'image/png', 'application/pdf'];
    $max_size = 5 * 1024 * 1024; // 5MB
    
    if($file['error'] !== UPLOAD_ERR_OK) {
        return ['valid' => false, 'error' => 'File upload failed'];
    }
    
    $file_type = mime_content_type($file['tmp_name']);
    $file_size = $file['size'];
    
    if(!in_array($file_type, $allowed_types)) {
        return ['valid' => false, 'error' => 'Only JPG, PNG, and PDF files are allowed'];
    }
    
    if($file_size > $max_size) {
        return ['valid' => false, 'error' => 'File size must be less than 5MB'];
    }
    
    return ['valid' => true, 'error' => null];
}

/**
 * Upload payment proof
 */
function uploadPaymentProof($file, $student_id) {
    $target_dir = "uploads/payment_proofs/";
    if(!is_dir($target_dir)) {
        mkdir($target_dir, 0777, true);
    }
    
    $file_extension = pathinfo($file['name'], PATHINFO_EXTENSION);
    $filename = "payment_" . $student_id . "_" . time() . "." . $file_extension;
    $filepath = $target_dir . $filename;
    
    if(move_uploaded_file($file['tmp_name'], $filepath)) {
        return $filepath;
    }
    
    return false;
}

/**
 * Auto-archive student when dropped
 */
function autoArchiveOnDrop($pdo, $enrollee_id, $reason) {
    $stmt = $pdo->prepare("UPDATE enrollees SET is_archived = 1, archived_date = CURDATE(), archive_reason = ?, enrollment_status = 'Dropped' WHERE enrollee_id = ?");
    return $stmt->execute([$reason, $enrollee_id]);
}

/**
 * Restore archived student
 */
function restoreArchivedStudent($pdo, $enrollee_id) {
    $stmt = $pdo->prepare("UPDATE enrollees SET is_archived = 0, archived_date = NULL, archive_reason = NULL, enrollment_status = 'Pending' WHERE enrollee_id = ?");
    return $stmt->execute([$enrollee_id]);
}

/**
 * Filter students by reason (for archive page)
 */
function getArchivedByReason($pdo, $reason = null) {
    $sql = "SELECT * FROM enrollees WHERE is_archived = 1";
    if($reason) {
        $sql .= " AND archive_reason = :reason";
    }
    $sql .= " ORDER BY archived_date DESC";
    
    $stmt = $pdo->prepare($sql);
    if($reason) {
        $stmt->execute(['reason' => $reason]);
    } else {
        $stmt->execute();
    }
    return $stmt->fetchAll(PDO::FETCH_ASSOC);
}
?>
