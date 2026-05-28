<?php
session_start();
if(!isset($_SESSION['role']) || $_SESSION['role'] != 'admin') {
    header("Location: login.php?role=admin");
    exit();
}
require_once 'db_connection.php';
require_once 'includes_functions.php';
enforceMaintenanceMode($pdo);

$success = '';
$error = '';

// =============================================
// HELPER FUNCTIONS
// =============================================

function updateTuitionTotalsFromSchedule($pdo, $program) {
    $stmt = $pdo->prepare("SELECT cash, semi_annual, quarterly, monthly FROM payment_schedule WHERE program = ? AND is_total = 0");
    $stmt->execute([$program]);
    $schedules = $stmt->fetchAll(PDO::FETCH_ASSOC);
    
    $total_cash = 0;
    $total_semi = 0;
    $total_quarterly = 0;
    $total_monthly = 0;
    
    foreach($schedules as $sch) {
        $total_cash += $sch['cash'];
        $total_semi += $sch['semi_annual'];
        $total_quarterly += $sch['quarterly'];
        $total_monthly += $sch['monthly'];
    }
    
    $check = $pdo->prepare("SELECT id FROM payment_schedule WHERE program = ? AND payment_date = 'TOTAL'");
    $check->execute([$program]);
    $exists = $check->fetch();
    
    if($exists) {
        $stmt = $pdo->prepare("UPDATE payment_schedule SET cash = ?, semi_annual = ?, quarterly = ?, monthly = ? WHERE program = ? AND payment_date = 'TOTAL'");
        $stmt->execute([$total_cash, $total_semi, $total_quarterly, $total_monthly, $program]);
    } else {
        $stmt = $pdo->prepare("INSERT INTO payment_schedule (program, payment_date, cash, semi_annual, quarterly, monthly, is_total) VALUES (?, 'TOTAL', ?, ?, ?, ?, 1)");
        $stmt->execute([$program, $total_cash, $total_semi, $total_quarterly, $total_monthly]);
    }
    
    return [
        'cash' => $total_cash,
        'semi_annual' => $total_semi,
        'quarterly' => $total_quarterly,
        'monthly' => $total_monthly
    ];
}

function syncTuitionBreakdownFromSchedule($pdo, $program) {
    $stmt = $pdo->prepare("SELECT SUM(cash) as total_cash FROM payment_schedule WHERE program = ? AND is_total = 0");
    $stmt->execute([$program]);
    $result = $stmt->fetch(PDO::FETCH_ASSOC);
    $total_fee = $result['total_cash'] ?? 0;
    
    if($total_fee == 0) return;
    
    $registration = 500;
    $misc = 3500;
    $tuition = $total_fee - $registration - $misc;
    
    $stmt = $pdo->prepare("UPDATE tuition_settings SET cash = ? WHERE program = ? AND fee_type = 'Registration'");
    $stmt->execute([$registration, $program]);
    
    $stmt = $pdo->prepare("UPDATE tuition_settings SET cash = ? WHERE program = ? AND fee_type = 'Misc. fee'");
    $stmt->execute([$misc, $program]);
    
    $stmt = $pdo->prepare("UPDATE tuition_settings SET cash = ? WHERE program = ? AND fee_type = 'Tuition fee'");
    $stmt->execute([$tuition, $program]);
    
    if($program == 'NURSERY') {
        updateSetting($pdo, 'enrollment_fee_nursery', $total_fee);
    } elseif($program == 'KINDERGARTEN 1') {
        updateSetting($pdo, 'enrollment_fee_k1', $total_fee);
    } elseif($program == 'KINDERGARTEN 2') {
        updateSetting($pdo, 'enrollment_fee_k2', $total_fee);
    }
}

// =============================================
// HANDLE FORM SUBMISSIONS
// =============================================

// Handle general/payment settings update
if(isset($_POST['save_settings'])) {
    $settings_keys = [
        'school_name', 'school_year', 'school_address', 'school_phone', 'school_email',
        'gcash_number', 'gcash_name', 'bank_name', 'bank_account', 'bank_account_name',
        'backup_auto_schedule'
    ];
    
    foreach($settings_keys as $key) {
        if(isset($_POST[$key])) {
            updateSetting($pdo, $key, $_POST[$key]);
        }
    }

    if(isset($_POST['backup_settings'])) {
        $maintenance_value = isset($_POST['maintenance_mode']) ? '1' : '0';
        if (!updateSetting($pdo, 'maintenance_mode', $maintenance_value)) {
            $error = "Maintenance mode could not be updated. Please check the system settings table.";
            error_log("Maintenance mode update failed in system_settings.php");
        }
    }
    
    if (!$error) {
        $success = "Settings saved successfully!";
        header("Location: system_settings.php?success=1");
        exit();
    }
}

// Handle tuition update
if(isset($_POST['update_tuition'])) {
    $program = $_POST['program'];
    $fee_type = $_POST['fee_type'];
    $cash = $_POST['cash'];
    $semi_annual = $_POST['semi_annual'];
    $quarterly = $_POST['quarterly'];
    $monthly = $_POST['monthly'];
    
    $stmt = $pdo->prepare("INSERT INTO tuition_settings (program, fee_type, cash, semi_annual, quarterly, monthly) 
                           VALUES (?, ?, ?, ?, ?, ?) 
                           ON DUPLICATE KEY UPDATE 
                           cash = ?, semi_annual = ?, quarterly = ?, monthly = ?");
    $stmt->execute([$program, $fee_type, $cash, $semi_annual, $quarterly, $monthly, 
                    $cash, $semi_annual, $quarterly, $monthly]);
    $tuition_success = "Tuition settings updated!";
    header("Location: system_settings.php?tuition_success=1");
    exit();
}

// Handle schedule update
if(isset($_POST['update_schedule'])) {
    $program = $_POST['program'];
    $payment_date = $_POST['payment_date'];
    $cash = $_POST['cash'];
    $semi_annual = $_POST['semi_annual'];
    $quarterly = $_POST['quarterly'];
    $monthly = $_POST['monthly'];
    $is_total = isset($_POST['is_total']) ? 1 : 0;
    
    $check = $pdo->prepare("SELECT id FROM payment_schedule WHERE program = ? AND payment_date = ?");
    $check->execute([$program, $payment_date]);
    $exists = $check->fetch();
    
    if($exists) {
        $stmt = $pdo->prepare("UPDATE payment_schedule SET cash = ?, semi_annual = ?, quarterly = ?, monthly = ?, is_total = ? WHERE program = ? AND payment_date = ?");
        $stmt->execute([$cash, $semi_annual, $quarterly, $monthly, $is_total, $program, $payment_date]);
    } else {
        $stmt = $pdo->prepare("INSERT INTO payment_schedule (program, payment_date, cash, semi_annual, quarterly, monthly, is_total) VALUES (?, ?, ?, ?, ?, ?, ?)");
        $stmt->execute([$program, $payment_date, $cash, $semi_annual, $quarterly, $monthly, $is_total]);
    }
    
    if($payment_date != 'TOTAL') {
        updateTuitionTotalsFromSchedule($pdo, $program);
        syncTuitionBreakdownFromSchedule($pdo, $program);
    }
    
    $schedule_success = "Payment schedule updated!";
    header("Location: system_settings.php?schedule_success=1");
    exit();
}

// Handle delete schedule
if(isset($_POST['delete_schedule'])) {
    $id = $_POST['schedule_id'];
    $program = $_POST['program'];
    
    $stmt = $pdo->prepare("DELETE FROM payment_schedule WHERE id = ?");
    $stmt->execute([$id]);
    
    updateTuitionTotalsFromSchedule($pdo, $program);
    syncTuitionBreakdownFromSchedule($pdo, $program);
    
    $schedule_success = "Schedule entry deleted!";
    header("Location: system_settings.php?schedule_success=1");
    exit();
}

// =============================================
// FETCH DATA
// =============================================

$tuition_data = [];
$stmt = $pdo->query("SELECT * FROM tuition_settings ORDER BY FIELD(program, 'NURSERY', 'KINDERGARTEN 1', 'KINDERGARTEN 2'), 
                     FIELD(fee_type, 'Registration', 'Tuition fee', 'Misc. fee')");
while($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
    $tuition_data[$row['program']][$row['fee_type']] = $row;
}

$schedules = [];
$stmt = $pdo->query("SELECT * FROM payment_schedule ORDER BY FIELD(program, 'NURSERY', 'KINDERGARTEN 1', 'KINDERGARTEN 2'), id");
while($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
    $schedules[$row['program']][] = $row;
}

$settings = [];
$stmt = $pdo->query("SELECT setting_key, setting_value FROM system_settings");
while($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
    $settings[$row['setting_key']] = $row['setting_value'];
}
// Flag for maintenance mode toggle button
$is_maintenance_mode = ($settings['maintenance_mode'] ?? '0') == '1';

$defaults = [
    'school_name' => 'Daily Bread Learning Center Inc.',
    'school_year' => '2026-2027',
    'school_address' => 'Block 1, Lot 17 Palmera Springs 38, Camarin, Kalookan City',
    'school_phone' => '0923-4701532',
    'school_email' => 'info@dailybread.edu.ph',
    'gcash_number' => '0923-4701532',
    'gcash_name' => 'Daily Bread Learning Center',
    'bank_name' => 'Bank of the Philippine Islands (BPI)',
    'bank_account' => '1234-5678-90',
    'bank_account_name' => 'Daily Bread Learning Center Inc.',
    'backup_auto_schedule' => 'daily',
    'maintenance_mode' => '0'
];

foreach($defaults as $key => $default) {
    if(!isset($settings[$key])) {
        $settings[$key] = $default;
    }
}

// Show success messages
$show_success = isset($_GET['success']);
$show_tuition_success = isset($_GET['tuition_success']);
$show_schedule_success = isset($_GET['schedule_success']);
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>System Settings - Admin</title>
    <link rel="icon" type="image/png" href="images/logo.png">
    <style>
        * { margin: 0; padding: 0; box-sizing: border-box; }
        body { font-family: 'Segoe UI', sans-serif; background: #f4f4f4; padding: 20px; }
        
        .container { max-width: 1400px; margin: 0 auto; }
        .header { background: #2c3e50; color: white; padding: 20px; text-align: center; border-radius: 10px 10px 0 0; display: flex; justify-content: space-between; align-items: center; flex-wrap: wrap; gap: 15px; }
        .back-btn { background: #3498db; color: white; padding: 8px 15px; text-decoration: none; border-radius: 5px; }
        .content { background: white; padding: 25px; border-radius: 0 0 10px 10px; }
        .section { margin-bottom: 30px; border-bottom: 1px solid #eee; padding-bottom: 20px; }
        .section h3 { color: #2c3e50; margin-bottom: 15px; border-left: 4px solid #27ae60; padding-left: 10px; }
        .form-row { display: flex; gap: 15px; margin-bottom: 15px; flex-wrap: wrap; }
        .form-group { flex: 1; min-width: 200px; }
        .form-group label { display: block; margin-bottom: 5px; font-weight: 600; color: #555; }
        .form-group input, .form-group select { width: 100%; padding: 10px; border: 1px solid #ddd; border-radius: 5px; }
        .btn-save { background: #27ae60; color: white; border: none; padding: 12px 25px; border-radius: 5px; cursor: pointer; font-size: 16px; font-weight: bold; }
        .btn-backup { background: #27ae60; color: white; border: none; padding: 12px 25px; border-radius: 5px; cursor: pointer; font-size: 16px; font-weight: bold; }
        .success { background: #d4edda; color: #155724; padding: 12px; border-radius: 5px; margin-bottom: 20px; }
        .error { background: #f8d7da; color: #721c24; padding: 12px; border-radius: 5px; margin-bottom: 20px; }
        .footer { background: #2c3e50; color: white; text-align: center; padding: 20px; margin-top: 20px; border-radius: 10px; }
        
        /* Tab Styles */
        .main-tabs { display: flex; gap: 10px; margin-bottom: 25px; flex-wrap: wrap; border-bottom: 2px solid #eee; padding-bottom: 10px; }
        .main-tab-btn { background: #f0f0f0; border: none; padding: 12px 25px; cursor: pointer; border-radius: 5px; font-weight: bold; transition: all 0.3s; }
        .main-tab-btn.active { background: #2c3e50; color: white; }
        .main-tab-btn:hover { background: #2c3e50; color: white; }
        .main-tab { display: none; }
        .main-tab.active { display: block; }
        
        /* Program Tabs */
        .program-tabs { display: flex; gap: 10px; margin-bottom: 20px; flex-wrap: wrap; border-bottom: 1px solid #ddd; padding-bottom: 10px; }
        .program-tab-btn { background: #f0f0f0; border: none; padding: 10px 25px; cursor: pointer; border-radius: 5px; font-weight: bold; transition: all 0.3s; }
        .program-tab-btn.active { background: #27ae60; color: white; }
        .program-tab-btn:hover { background: #27ae60; color: white; }
        .program-tab-content { display: none; }
        .program-tab-content.active { display: block; }
        
        .tuition-panel { display: grid; gap: 22px; }
        .tuition-section { border: 1px solid #e5e8ec; border-radius: 8px; overflow: hidden; background: #fff; }
        .tuition-section-header { display: flex; justify-content: space-between; align-items: center; gap: 15px; padding: 16px 18px; background: #f8fafc; border-bottom: 1px solid #e5e8ec; flex-wrap: wrap; }
        .tuition-section-header h3 { margin: 0; color: #2c3e50; border-left: 4px solid #27ae60; padding-left: 10px; font-size: 18px; }
        .tuition-section-header span { color: #6c7a89; font-size: 13px; }
        .table-scroll { width: 100%; overflow-x: auto; }
        .tuition-table, .schedule-table { width: 100%; min-width: 820px; border-collapse: collapse; }
        .tuition-table th, .schedule-table th { background: #34495e; color: white; padding: 12px; text-align: center; font-size: 13px; white-space: nowrap; }
        .tuition-table td, .schedule-table td { padding: 10px; text-align: center; border-bottom: 1px solid #edf0f2; vertical-align: middle; }
        .tuition-table tbody tr:hover, .schedule-table tbody tr:hover { background: #fbfcfd; }
        .tuition-table .row-label, .schedule-table .row-label { text-align: left; font-weight: 700; color: #2c3e50; white-space: nowrap; }
        .tuition-table input[type="number"], .schedule-table input[type="number"], .schedule-table input[type="text"] { width: 120px; max-width: 100%; padding: 8px 10px; text-align: right; border: 1px solid #d5dbe1; border-radius: 5px; background: #fff; }
        .schedule-table input[type="checkbox"] { width: 18px; height: 18px; }
        .total-row { background: #f0f7f4; font-weight: 700; }
        .row-actions { display: flex; justify-content: center; gap: 6px; flex-wrap: wrap; }
        .btn-sm { padding: 6px 12px; border: none; border-radius: 4px; cursor: pointer; font-size: 12px; margin: 2px; }
        .btn-update { background: #27ae60; color: white; }
        .btn-delete { background: #e74c3c; color: white; }
        
        .add-schedule-form { background: #f8f9fa; padding: 18px; border-top: 1px solid #e5e8ec; }
        .add-schedule-form h5 { margin-bottom: 15px; color: #2c3e50; font-size: 16px; }
        .schedule-input-group { display: grid; grid-template-columns: minmax(150px, 1.5fr) repeat(4, minmax(110px, 1fr)) auto auto; gap: 10px; align-items: center; }
        .schedule-input-group input { width: 100%; padding: 8px 12px; border: 1px solid #d5dbe1; border-radius: 5px; }
        .schedule-input-group label { display: flex; align-items: center; gap: 6px; color: #34495e; font-size: 13px; white-space: nowrap; }
        
        .backup-info { background: #e8f4fd; padding: 15px; border-radius: 8px; margin: 15px 0; font-size: 13px; color: #2980b9; }
        .settings-panel { border: 1px solid #e5e8ec; border-radius: 8px; padding: 20px; background: #fff; margin-bottom: 20px; }
        .settings-panel h3 { margin-bottom: 10px; }
        .maintenance-row { display: flex; justify-content: space-between; gap: 20px; align-items: center; padding: 16px; background: #f8fafc; border: 1px solid #e5e8ec; border-radius: 8px; flex-wrap: wrap; }
        .maintenance-row strong { display: block; color: #2c3e50; margin-bottom: 4px; }
        .maintenance-row span { color: #6c7a89; font-size: 13px; }
        .switch { position: relative; display: inline-block; width: 58px; height: 32px; flex: 0 0 auto; }
        .switch input { opacity: 0; width: 0; height: 0; }
        .slider { position: absolute; cursor: pointer; inset: 0; background: #c8d0d8; transition: .2s; border-radius: 999px; }
        .slider:before { position: absolute; content: ""; height: 24px; width: 24px; left: 4px; bottom: 4px; background: white; transition: .2s; border-radius: 50%; box-shadow: 0 1px 3px rgba(0,0,0,.2); }
        .switch input:checked + .slider { background: #e67e22; }
        .switch input:checked + .slider:before { transform: translateX(26px); }
        .backup-actions { display: flex; gap: 10px; flex-wrap: wrap; align-items: center; }
        .btn-link { display: inline-block; background: #3498db; color: white; padding: 12px 18px; text-decoration: none; border-radius: 5px; font-weight: 700; }
        .btn-link.secondary { background: #2c3e50; }
        
        @media (max-width: 768px) {
            .form-row { flex-direction: column; }
            body { padding: 10px; }
            .content { padding: 16px; }
            .main-tab-btn, .program-tab-btn { flex: 1 1 100%; }
            .schedule-input-group { grid-template-columns: 1fr; }
            .tuition-table input[type="number"], .schedule-table input[type="number"], .schedule-table input[type="text"] { width: 105px; font-size: 12px; padding: 6px; }
        }
    </style>
</head>
<body>
<div class="container">
    <div class="header">
        <h2>⚙️ System Settings</h2>
        <a href="admin_dashboard.php" class="back-btn">← Back to Dashboard</a>
    </div>
    
    <div class="content">
        <?php if($show_success): ?>
            <div class="success">✓ Settings saved successfully!</div>
        <?php endif; ?>
        <?php if($show_tuition_success): ?>
            <div class="success">✓ Tuition settings updated successfully!</div>
        <?php endif; ?>
        <?php if($show_schedule_success): ?>
            <div class="success">✓ Payment schedule updated successfully!</div>
        <?php endif; ?>
        <?php if($error): ?>
            <div class="error">✗ <?php echo $error; ?></div>
        <?php endif; ?>
        
        <!-- Main Tabs -->
        <div class="main-tabs">
            <button class="main-tab-btn active" onclick="showMainTab('general', this)">🏫 General Settings</button>
            <button class="main-tab-btn" onclick="showMainTab('payment', this)">💰 Payment Settings</button>
            <button class="main-tab-btn" onclick="showMainTab('tuition', this)">📚 Tuition Management</button>
            <button class="main-tab-btn" onclick="showMainTab('backup', this)">💾 Backup</button>
        </div>
        
        <!-- General Settings Tab -->
        <div id="main-general" class="main-tab active">
            <form method="POST">
                <div class="section">
                    <h3>🏫 School Information</h3>
                    <div class="form-row">
                        <div class="form-group"><label>School Name</label><input type="text" name="school_name" value="<?php echo htmlspecialchars($settings['school_name']); ?>"></div>
                        <div class="form-group"><label>School Year</label><input type="text" name="school_year" value="<?php echo htmlspecialchars($settings['school_year']); ?>"></div>
                    </div>
                    <div class="form-group"><label>School Address</label><input type="text" name="school_address" value="<?php echo htmlspecialchars($settings['school_address']); ?>"></div>
                    <div class="form-row">
                        <div class="form-group"><label>Phone Number</label><input type="text" name="school_phone" value="<?php echo htmlspecialchars($settings['school_phone']); ?>"></div>
                        <div class="form-group"><label>Email Address</label><input type="email" name="school_email" value="<?php echo htmlspecialchars($settings['school_email']); ?>"></div>
                    </div>
                </div>
                <button type="submit" name="save_settings" class="btn-save">💾 Save General Settings</button>
            </form>
        </div>
        
        <!-- Payment Settings Tab -->
        <div id="main-payment" class="main-tab" style="display:none;">
            <form method="POST">
                <div class="section">
                    <h3>💰 GCash Settings</h3>
                    <div class="form-row">
                        <div class="form-group"><label>GCash Number</label><input type="text" name="gcash_number" value="<?php echo htmlspecialchars($settings['gcash_number']); ?>"></div>
                        <div class="form-group"><label>GCash Account Name</label><input type="text" name="gcash_name" value="<?php echo htmlspecialchars($settings['gcash_name']); ?>"></div>
                    </div>
                </div>
                <div class="section">
                    <h3>🏦 Bank Transfer Settings</h3>
                    <div class="form-row">
                        <div class="form-group"><label>Bank Name</label><input type="text" name="bank_name" value="<?php echo htmlspecialchars($settings['bank_name']); ?>"></div>
                        <div class="form-group"><label>Bank Account Number</label><input type="text" name="bank_account" value="<?php echo htmlspecialchars($settings['bank_account']); ?>"></div>
                        <div class="form-group"><label>Bank Account Name</label><input type="text" name="bank_account_name" value="<?php echo htmlspecialchars($settings['bank_account_name']); ?>"></div>
                    </div>
                </div>
                <button type="submit" name="save_settings" class="btn-save">💾 Save Payment Settings</button>
            </form>
        </div>
        
        <!-- Tuition Management Tab -->
        <div id="main-tuition" class="main-tab" style="display:none;">
            <?php
                $programs = [
                    'nursery' => 'NURSERY',
                    'kinder1' => 'KINDERGARTEN 1',
                    'kinder2' => 'KINDERGARTEN 2'
                ];
                $fee_types = ['Registration', 'Tuition fee', 'Misc. fee'];
                $payment_columns = [
                    'cash' => 'Cash',
                    'semi_annual' => 'Semi Annual',
                    'quarterly' => 'Quarterly',
                    'monthly' => 'Monthly'
                ];
            ?>
            <div class="program-tabs">
                <?php foreach($programs as $slug => $program_name): ?>
                    <button class="program-tab-btn <?php echo $slug === 'nursery' ? 'active' : ''; ?>" onclick="showProgramTab('<?php echo $slug; ?>', this)">
                        <?php echo htmlspecialchars($program_name); ?>
                    </button>
                <?php endforeach; ?>
            </div>
            
            <?php foreach($programs as $slug => $program): ?>
                <div id="program-<?php echo $slug; ?>" class="program-tab-content <?php echo $slug === 'nursery' ? 'active' : ''; ?>">
                    <div class="tuition-panel">
                        <div class="tuition-section">
                            <div class="tuition-section-header">
                                <h3>Tuition Fee Breakdown - <?php echo htmlspecialchars($program); ?></h3>
                                <span>Update each fee row separately</span>
                            </div>

                            <?php foreach($fee_types as $fee):
                                $data = $tuition_data[$program][$fee] ?? [];
                                $fee_slug = strtolower(preg_replace('/[^a-z0-9]+/i', '-', $fee));
                                $tuition_form_id = 'tuition-' . $slug . '-' . trim($fee_slug, '-');
                            ?>
                                <form id="<?php echo $tuition_form_id; ?>" method="POST">
                                    <input type="hidden" name="program" value="<?php echo htmlspecialchars($program); ?>">
                                    <input type="hidden" name="fee_type" value="<?php echo htmlspecialchars($fee); ?>">
                                </form>
                            <?php endforeach; ?>

                            <div class="table-scroll">
                                <table class="tuition-table">
                                    <thead>
                                        <tr>
                                            <th>Fee Type</th>
                                            <th>Cash (Full)</th>
                                            <th>Semi Annual</th>
                                            <th>Quarterly</th>
                                            <th>Monthly</th>
                                            <th>Action</th>
                                        </tr>
                                    </thead>
                                    <tbody>
                                        <?php foreach($fee_types as $fee):
                                            $data = $tuition_data[$program][$fee] ?? [];
                                            $fee_slug = strtolower(preg_replace('/[^a-z0-9]+/i', '-', $fee));
                                            $tuition_form_id = 'tuition-' . $slug . '-' . trim($fee_slug, '-');
                                        ?>
                                            <tr>
                                                <td class="row-label"><?php echo htmlspecialchars($fee); ?></td>
                                                <?php foreach(array_keys($payment_columns) as $field): ?>
                                                    <td>
                                                        <input form="<?php echo $tuition_form_id; ?>" type="number" name="<?php echo $field; ?>" value="<?php echo htmlspecialchars($data[$field] ?? 0); ?>" step="0.01">
                                                    </td>
                                                <?php endforeach; ?>
                                                <td>
                                                    <button form="<?php echo $tuition_form_id; ?>" type="submit" name="update_tuition" class="btn-sm btn-update">Update</button>
                                                </td>
                                            </tr>
                                        <?php endforeach; ?>
                                    </tbody>
                                </table>
                            </div>
                        </div>

                        <div class="tuition-section">
                            <div class="tuition-section-header">
                                <h3>Payment Schedule - <?php echo htmlspecialchars($program); ?></h3>
                                <span>Totals refresh automatically after regular schedule changes</span>
                            </div>

                            <?php foreach($schedules[$program] ?? [] as $sch):
                                $schedule_form_id = 'schedule-' . $slug . '-' . (int)$sch['id'];
                            ?>
                                <form id="<?php echo $schedule_form_id; ?>" method="POST">
                                    <input type="hidden" name="schedule_id" value="<?php echo (int)$sch['id']; ?>">
                                    <input type="hidden" name="program" value="<?php echo htmlspecialchars($program); ?>">
                                    <input type="hidden" name="payment_date" value="<?php echo htmlspecialchars($sch['payment_date']); ?>">
                                </form>
                            <?php endforeach; ?>

                            <div class="table-scroll">
                                <table class="schedule-table">
                                    <thead>
                                        <tr>
                                            <th>Payment Date</th>
                                            <th>Cash</th>
                                            <th>Semi Annual</th>
                                            <th>Quarterly</th>
                                            <th>Monthly</th>
                                            <th>Total Row?</th>
                                            <th>Action</th>
                                        </tr>
                                    </thead>
                                    <tbody>
                                        <?php foreach($schedules[$program] ?? [] as $sch):
                                            $schedule_form_id = 'schedule-' . $slug . '-' . (int)$sch['id'];
                                        ?>
                                            <tr class="<?php echo $sch['is_total'] ? 'total-row' : ''; ?>">
                                                <td class="row-label"><?php echo htmlspecialchars($sch['payment_date']); ?></td>
                                                <?php foreach(array_keys($payment_columns) as $field): ?>
                                                    <td>
                                                        <input form="<?php echo $schedule_form_id; ?>" type="number" name="<?php echo $field; ?>" value="<?php echo htmlspecialchars($sch[$field]); ?>" step="0.01">
                                                    </td>
                                                <?php endforeach; ?>
                                                <td>
                                                    <input form="<?php echo $schedule_form_id; ?>" type="checkbox" name="is_total" value="1" <?php echo $sch['is_total'] ? 'checked' : ''; ?>>
                                                </td>
                                                <td>
                                                    <div class="row-actions">
                                                        <button form="<?php echo $schedule_form_id; ?>" type="submit" name="update_schedule" class="btn-sm btn-update">Update</button>
                                                        <button form="<?php echo $schedule_form_id; ?>" type="submit" name="delete_schedule" class="btn-sm btn-delete" onclick="return confirm('Delete this schedule entry?')">Delete</button>
                                                    </div>
                                                </td>
                                            </tr>
                                        <?php endforeach; ?>

                                        <?php if(empty($schedules[$program])): ?>
                                            <tr>
                                                <td colspan="7" style="color:#6c7a89; padding:18px;">No payment schedule entries yet.</td>
                                            </tr>
                                        <?php endif; ?>
                                    </tbody>
                                </table>
                            </div>

                            <div class="add-schedule-form">
                                <h5>Add New Payment Schedule - <?php echo htmlspecialchars($program); ?></h5>
                                <form method="POST" class="schedule-input-group">
                                    <input type="hidden" name="program" value="<?php echo htmlspecialchars($program); ?>">
                                    <input type="text" name="payment_date" placeholder="Date (e.g., 03/01/2027)" required>
                                    <input type="number" name="cash" placeholder="Cash" step="0.01">
                                    <input type="number" name="semi_annual" placeholder="Semi Annual" step="0.01">
                                    <input type="number" name="quarterly" placeholder="Quarterly" step="0.01">
                                    <input type="number" name="monthly" placeholder="Monthly" step="0.01">
                                    <label><input type="checkbox" name="is_total" value="1"> Total Row</label>
                                    <button type="submit" name="update_schedule" class="btn-sm btn-update">Add</button>
                                </form>
                            </div>
                        </div>
                    </div>
                </div>
            <?php endforeach; ?>
        </div>
        
        <!-- Backup & Maintenance Tab -->
        <div id="main-backup" class="main-tab" style="display:none;">
            <form method="POST">
                <input type="hidden" name="backup_settings" value="1">
                <div class="settings-panel">
                    <h3>Backup Settings</h3>
                    <div class="form-row">
                        <div class="form-group">
                            <label>Auto Backup Schedule</label>
                            <select name="backup_auto_schedule">
                                <option value="daily" <?php echo $settings['backup_auto_schedule'] == 'daily' ? 'selected' : ''; ?>>Daily</option>
                                <option value="weekly" <?php echo $settings['backup_auto_schedule'] == 'weekly' ? 'selected' : ''; ?>>Weekly</option>
                                <option value="monthly" <?php echo $settings['backup_auto_schedule'] == 'monthly' ? 'selected' : ''; ?>>Monthly</option>
                            </select>
                        </div>
                    </div>
                    <div class="backup-info">
                        Backup files are stored in <strong id="backupPath">backups/</strong>. Use the Backup Manager to create, download, restore, or delete database backup files.
                    </div>
                    <div class="backup-actions">
                        <a href="backup_restore.php" class="btn-link">Open Backup Manager</a>
                        <button type="submit" name="save_settings" class="btn-save">Save Backup Settings</button>
                    </div>
                </div>

                <div class="settings-panel">
                    <h3>Maintenance Mode</h3>
                    <div class="maintenance-row">
                        <div>
                            <strong><?php echo $is_maintenance_mode ? 'Maintenance mode is ON' : 'Maintenance mode is OFF'; ?></strong>
                            <span>When enabled, staff accounts can use the system. Public enrollment, tuition, student list, and refund pages show a maintenance notice.</span>
                        </div>
                        <label class="switch" title="Toggle maintenance mode">
                            <input type="checkbox" name="maintenance_mode" value="1" <?php echo $is_maintenance_mode ? 'checked' : ''; ?>>
                            <span class="slider"></span>
                        </label>
                    </div>
                    <div style="margin-top: 15px;">
                        <button type="submit" name="save_settings" class="btn-save">Save Maintenance Mode</button>
                    </div>
                </div>
            </form>
        </div>
    </div>
    
    <div class="footer">
        <p>© Daily Bread Learning Center Inc. — System Administration | Changes apply immediately</p>
    </div>
</div>

<script>
function showMainTab(tabName, trigger) {
    // Hide all main tabs
    var mainTabs = ['general', 'payment', 'tuition', 'backup'];
    mainTabs.forEach(function(tab) {
        var el = document.getElementById('main-' + tab);
        if(el) {
            el.classList.remove('active');
            el.style.display = 'none';
        }
    });
    
    // Show selected tab
    var selectedTab = document.getElementById('main-' + tabName);
    if(selectedTab) {
        selectedTab.classList.add('active');
        selectedTab.style.display = 'block';
    }
    
    // Update button styles
    var btns = document.querySelectorAll('.main-tab-btn');
    btns.forEach(function(btn) {
        btn.classList.remove('active');
    });
    if(trigger) {
        trigger.classList.add('active');
    }
}

function showProgramTab(program, trigger) {
    // Hide all program tabs
    var programTabs = ['nursery', 'kinder1', 'kinder2'];
    programTabs.forEach(function(tab) {
        var el = document.getElementById('program-' + tab);
        if(el) {
            el.classList.remove('active');
            el.style.display = 'none';
        }
    });
    
    // Show selected program tab
    var selectedTab = document.getElementById('program-' + program);
    if(selectedTab) {
        selectedTab.classList.add('active');
        selectedTab.style.display = 'block';
    }
    
    // Update button styles
    var btns = document.querySelectorAll('.program-tab-btn');
    btns.forEach(function(btn) {
        btn.classList.remove('active');
    });
    if(trigger) {
        trigger.classList.add('active');
    }
}

// Initialize on page load
document.addEventListener('DOMContentLoaded', function() {
    // Show general tab by default
    document.getElementById('main-general').style.display = 'block';
    document.getElementById('main-general').classList.add('active');
    
    // Show nursery program tab by default
    document.getElementById('program-nursery').style.display = 'block';
    document.getElementById('program-nursery').classList.add('active');
    
    // Update backup path display
    var backupPathElem = document.getElementById('backupPath');
    if(backupPathElem) {
        var path = window.location.pathname;
        var folderPath = path.substring(0, path.lastIndexOf('/'));
        backupPathElem.innerHTML = window.location.origin + folderPath + '/backups/';
    }
});
</script>
    <script src="input_restrictions.js"></script>
</body>
</html>
