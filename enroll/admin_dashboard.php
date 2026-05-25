<?php
session_start();
if(!isset($_SESSION['role']) || $_SESSION['role'] != 'admin') {
    header("Location: login.php?role=admin");
    exit();
}
require_once 'db_connection.php';
require_once 'includes_functions.php';

// Handle manual maintenance mode toggle via GET parameters
if(isset($_GET['action']) && $_GET['action'] == 'set_maintenance' && isset($_GET['value'])) {
    $value = intval($_GET['value']);
    if($value === 0 || $value === 1) {
        updateSetting($pdo, 'maintenance_mode', $value);
        // Redirect back to same page to clear GET parameters
        header("Location: admin_dashboard.php");
        exit();
    }
}

// Get maintenance mode setting
$maintenance_mode = getSetting($pdo, 'maintenance_mode');
$is_maintenance_mode = ($maintenance_mode == '1');

// Get filter parameters
$search = isset($_GET['search']) ? $_GET['search'] : '';
$program_filter = isset($_GET['program_filter']) ? $_GET['program_filter'] : '';
$payment_filter = isset($_GET['payment_filter']) ? $_GET['payment_filter'] : '';
$qualification_filter = isset($_GET['qualification_filter']) ? $_GET['qualification_filter'] : '';

// Build SQL query with filters
$params = [];
$sql = "SELECT e.*, 
        COALESCE(SUM(CASE WHEN pt.payment_type = 'Payment' THEN pt.payment_amount ELSE 0 END), 0) as total_paid,
        COALESCE(SUM(CASE WHEN pt.payment_type = 'Refund' THEN pt.refund_amount ELSE 0 END), 0) as total_refunded
        FROM enrollees e
        LEFT JOIN payment_transactions pt ON e.enrollee_id = pt.enrollee_id
        WHERE 1=1";

if(!empty($search)) {
    $sql .= " AND (e.first_name LIKE ? OR e.last_name LIKE ? OR CONCAT(e.first_name, ' ', e.last_name) LIKE ? OR CONCAT(e.last_name, ', ', e.first_name) LIKE ? OR e.enrollee_id LIKE ? OR e.email LIKE ?)";
    $search_param = '%' . $search . '%';
    array_push($params, $search_param, $search_param, $search_param, $search_param, $search_param, $search_param);
}
if(!empty($program_filter)) {
    $sql .= " AND e.program_level = ?";
    $params[] = $program_filter;
}
if(!empty($payment_filter)) {
    $sql .= " AND e.payment_status = ?";
    $params[] = $payment_filter;
}
if(!empty($qualification_filter)) {
    $sql .= " AND e.qualification_status = ?";
    $params[] = $qualification_filter;
}

$sql .= " GROUP BY e.enrollee_id ORDER BY e.enrollee_id DESC";

$stmt = $pdo->prepare($sql);
$stmt->execute($params);
$enrollees = $stmt->fetchAll(PDO::FETCH_ASSOC);

$stmt = $pdo->query("SELECT enrollee_id, first_name, last_name, email, program_level FROM enrollees WHERE is_archived = 0 OR is_archived IS NULL ORDER BY last_name ASC, first_name ASC");
$student_suggestions = $stmt->fetchAll(PDO::FETCH_ASSOC);

// Statistics
$total = $pdo->query("SELECT COUNT(*) FROM enrollees WHERE is_archived = 0 OR is_archived IS NULL")->fetchColumn();
$pending_applications = $pdo->query("SELECT COUNT(*) FROM enrollees WHERE enrollment_status = 'Pending'")->fetchColumn();
$qualified = $pdo->query("SELECT COUNT(*) FROM enrollees WHERE qualification_status = 'Qualified'")->fetchColumn();
$enrolled = $pdo->query("SELECT COUNT(*) FROM enrollees WHERE enrollment_status = 'Enrolled'")->fetchColumn();
$fully_paid = $pdo->query("SELECT COUNT(*) FROM enrollees WHERE payment_status = 'Fully Paid'")->fetchColumn();
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Admin Dashboard - Daily Bread Learning Center</title>
    <link rel="icon" type="image/png" href="images/logo.png">
    <style>
        * { margin: 0; padding: 0; box-sizing: border-box; }
        body { font-family: 'Segoe UI', sans-serif; background: #f4f4f4; }
        
        .header { background: #2c3e50; color: white; padding: 15px 20px; display: flex; justify-content: space-between; align-items: center; flex-wrap: wrap; gap: 15px; }
        .header-left { display: flex; align-items: center; gap: 15px; }
        .header-left img { height: 40px; }
        .logout-btn { background: #e74c3c; color: white; padding: 8px 15px; text-decoration: none; border-radius: 5px; }
        .view-only-badge { background: #e74c3c; color: white; padding: 5px 15px; border-radius: 20px; font-size: 12px; }
        
        .container { padding: 20px; max-width: 1400px; margin: auto; }
        
        .stats { display: flex; gap: 20px; margin-bottom: 30px; flex-wrap: wrap; }
        .stat-card { background: white; padding: 20px; border-radius: 10px; flex: 1; text-align: center; box-shadow: 0 2px 5px rgba(0,0,0,0.1); min-width: 140px; }
        .stat-number { font-size: 32px; font-weight: bold; }
        .stat-label { color: #666; margin-top: 5px; font-size: 13px; }
        
        .search-section { background: white; padding: 20px; border-radius: 10px; margin-bottom: 20px; box-shadow: 0 2px 5px rgba(0,0,0,0.1); }
        .filter-form { display: flex; gap: 15px; flex-wrap: wrap; align-items: flex-end; }
        .filter-group { flex: 1; min-width: 150px; }
        .filter-group label { display: block; margin-bottom: 5px; font-weight: 600; color: #555; font-size: 12px; }
        .filter-group input, .filter-group select { width: 100%; padding: 8px 10px; border: 1px solid #ddd; border-radius: 5px; }
        .btn-search { background: #3498db; color: white; border: none; padding: 8px 20px; border-radius: 5px; cursor: pointer; }
        .btn-reset { background: #95a5a6; color: white; padding: 8px 20px; text-decoration: none; border-radius: 5px; display: inline-block; }
        .autocomplete-container { position: relative; width: 100%; }
        .autocomplete-list { position: absolute; top: 100%; left: 0; right: 0; background: white; border: 1px solid #ddd; border-top: none; border-radius: 0 0 5px 5px; box-shadow: 0 4px 8px rgba(0,0,0,0.1); display: none; max-height: 240px; overflow-y: auto; z-index: 1000; }
        .autocomplete-list div { border-bottom: 1px solid #f0f0f0; cursor: pointer; padding: 10px; }
        .autocomplete-list div:hover { background: #e8f4fd; }
        .autocomplete-list small { color: #777; font-size: 11px; }
        
        .nav-links { display: flex; gap: 15px; margin-bottom: 20px; flex-wrap: wrap; }
        .nav-links a { background: #3498db; color: white; padding: 8px 15px; text-decoration: none; border-radius: 5px; }
        .nav-links a:hover { background: #2980b9; }
        
        .section-title { margin: 25px 0 15px; color: #2c3e50; border-left: 4px solid #e74c3c; padding-left: 15px; }
        
        .student-table { width: 100%; background: white; border-collapse: collapse; box-shadow: 0 2px 5px rgba(0,0,0,0.1); }
        .student-table th, .student-table td { padding: 12px; text-align: left; border-bottom: 1px solid #ddd; }
        .student-table th { background: #34495e; color: white; }
        .student-table tr:hover { background: #f5f5f5; }
        
        .badge { padding: 4px 12px; border-radius: 20px; font-size: 12px; font-weight: bold; display: inline-block; }
        .qualified { background: #27ae60; color: white; }
        .pending { background: #f39c12; color: white; }
        .not-qualified { background: #e74c3c; color: white; }
        .fully-paid { background: #27ae60; color: white; }
        .partial { background: #f39c12; color: white; }
        .unpaid { background: #e74c3c; color: white; }
        .enrolled { background: #27ae60; color: white; }
        .pending-enrollment { background: #f39c12; color: white; }
        
        .view-link { color: #3498db; text-decoration: none; }
        .view-link:hover { text-decoration: underline; }
        
        .footer { background: #2c3e50; color: white; text-align: center; padding: 20px; font-size: 12px; margin-top: 30px; }
        
        .net-paid-positive { color: #27ae60; font-weight: bold; }
        .net-paid-zero { color: #e74c3c; font-weight: bold; }
        
        @media (max-width: 768px) {
            .student-table th, .student-table td { font-size: 12px; padding: 8px; }
            .stats { flex-direction: column; }
            .filter-form { flex-direction: column; }
            .student-table { display: block; overflow-x: auto; }
        }
    </style>
</head>
<body>
<div class="header">
    <div class="header-left">
        <img src="images/logo.png" alt="Logo">
        <h2>Admin Dashboard - <?php echo $_SESSION['full_name']; ?></h2>
    </div>
    <div>
        <a href="system_settings.php" style="background: #9b59b6; color: white; padding: 8px 15px; text-decoration: none; border-radius: 5px; margin-right: 10px; display: inline-block;">⚙️ Settings</a>
        <a href="backup_restore.php" style="background: #e67e22; color: white; padding: 8px 15px; text-decoration: none; border-radius: 5px; margin-right: 10px; display: inline-block;">💾 Backup</a>
        <a href="manage_users.php" style="background: #3498db; color: white; padding: 8px 15px; text-decoration: none; border-radius: 5px; margin-right: 10px; display: inline-block;">👥 Manage Users</a>
        <a href="transaction_log.php" style="background: #1abc9c; color: white; padding: 8px 15px; text-decoration: none; border-radius: 5px; margin-right: 10px; display: inline-block;">📋 Transaction Log</a>
        <?php if($is_maintenance_mode): ?>
    <span class="view-only-badge">VIEW ONLY MODE</span>
<?php endif; ?>
        <a href="logout.php" class="logout-btn">Logout</a>
    </div>
</div>

<div class="container">
    <!-- Statistics Cards -->
    <div class="stats">
        <div class="stat-card"><div class="stat-number"><?php echo $total; ?></div><div class="stat-label">Total Enrollees</div></div>
        <div class="stat-card"><div class="stat-number" style="color:#f39c12;"><?php echo $pending_applications; ?></div><div class="stat-label">Pending Applications</div></div>
        <div class="stat-card"><div class="stat-number" style="color:#27ae60;"><?php echo $qualified; ?></div><div class="stat-label">Qualified</div></div>
        <div class="stat-card"><div class="stat-number" style="color:#27ae60;"><?php echo $enrolled; ?></div><div class="stat-label">Enrolled</div></div>
        <div class="stat-card"><div class="stat-number" style="color:#27ae60;"><?php echo $fully_paid; ?></div><div class="stat-label">Fully Paid</div></div>
    </div>
    
    <!-- Search and Filter Section -->
    <div class="search-section">
        <form method="GET" class="filter-form" id="studentFilterForm">
            <div class="filter-group">
                <label>🔍 Search Student</label>
                <div class="autocomplete-container">
                    <input type="text" name="search" id="searchInput" placeholder="Name, ID, or Email..." autocomplete="off" value="<?php echo htmlspecialchars($search); ?>">
                    <div id="studentSearchSuggestions" class="autocomplete-list"></div>
                </div>
            </div>
            <div class="filter-group">
                <label>📚 Program Level</label>
                <select name="program_filter">
                    <option value="">All Programs</option>
                    <option value="NURSERY" <?php echo $program_filter == 'NURSERY' ? 'selected' : ''; ?>>NURSERY</option>
                    <option value="KINDERGARTEN 1" <?php echo $program_filter == 'KINDERGARTEN 1' ? 'selected' : ''; ?>>KINDERGARTEN 1</option>
                    <option value="KINDERGARTEN 2" <?php echo $program_filter == 'KINDERGARTEN 2' ? 'selected' : ''; ?>>KINDERGARTEN 2</option>
                </select>
            </div>
            <div class="filter-group">
                <label>💰 Payment Status</label>
                <select name="payment_filter">
                    <option value="">All Status</option>
                    <option value="Unpaid" <?php echo $payment_filter == 'Unpaid' ? 'selected' : ''; ?>>Unpaid</option>
                    <option value="Partial" <?php echo $payment_filter == 'Partial' ? 'selected' : ''; ?>>Partial</option>
                    <option value="Fully Paid" <?php echo $payment_filter == 'Fully Paid' ? 'selected' : ''; ?>>Fully Paid</option>
                </select>
            </div>
            <div class="filter-group">
                <label>✅ Qualification</label>
                <select name="qualification_filter">
                    <option value="">All</option>
                    <option value="Pending" <?php echo $qualification_filter == 'Pending' ? 'selected' : ''; ?>>Pending</option>
                    <option value="Qualified" <?php echo $qualification_filter == 'Qualified' ? 'selected' : ''; ?>>Qualified</option>
                    <option value="Not Qualified" <?php echo $qualification_filter == 'Not Qualified' ? 'selected' : ''; ?>>Not Qualified</option>
                </select>
            </div>
            <div class="filter-group" style="flex: 0.5;">
                <label>&nbsp;</label>
                <button type="submit" class="btn-search">🔍 Search</button>
                <a href="admin_dashboard.php" class="btn-reset">Reset</a>
            </div>
        </form>
    </div>
    
    
    
    <!-- Students Table -->
    <h3 class="section-title">All Student Records</h3>
    <div style="overflow-x: auto;">
        <table class="student-table">
            <thead>
                <tr>
                    <th>ID</th>
                    <th>Name</th>
                    <th>Program</th>
                    <th>Enrollment Status</th>
                    <th>Qualification</th>
                    <th>Payment Status</th>
                    <th>Total Paid</th>
                    <th>Refunded</th>
                    <th>Net Paid</th>
                    <th>Enrolled Date</th>
                    <th>Action</th>
                </tr>
            </thead>
            <tbody>
                <?php foreach($enrollees as $e): 
                    $net_paid = $e['total_paid'] - $e['total_refunded'];
                    $net_paid_class = $net_paid <= 0 ? 'net-paid-zero' : ($net_paid >= $e['payment_amount'] ? 'net-paid-positive' : '');
                ?>
                <tr>
                    <td><?php echo $e['enrollee_id']; ?></td>
                    <td><?php echo htmlspecialchars($e['last_name'] . ', ' . $e['first_name']); ?></td>
                    <td><?php echo $e['program_level']; ?></td>
                    <td><span class="badge <?php echo $e['enrollment_status'] == 'Enrolled' ? 'enrolled' : 'pending-enrollment'; ?>"><?php echo $e['enrollment_status']; ?></span></td>
                    <td><span class="badge <?php echo strtolower(str_replace(' ', '', $e['qualification_status'])); ?>"><?php echo $e['qualification_status']; ?></span></td>
                    <td><span class="badge <?php echo strtolower(str_replace(' ', '-', $e['payment_status'])); ?>"><?php echo $e['payment_status']; ?></span></td>
                    <td>₱<?php echo number_format($e['total_paid'], 2); ?></td>
                    <td>₱<?php echo number_format($e['total_refunded'], 2); ?></td>
                    <td class="<?php echo $net_paid_class; ?>">₱<?php echo number_format($net_paid, 2); ?></td>
                    <td><?php echo date('M d, Y', strtotime($e['created_at'])); ?></td>
                    <td><a href="view_student.php?id=<?php echo $e['enrollee_id']; ?>" class="view-link">View Details</a></td>
                </tr>
                <?php endforeach; ?>
                <?php if(count($enrollees) == 0): ?>
                <tr>
                    <td colspan="11" style="text-align: center;">No students found</td>
                </tr>
                <?php endif; ?>
            </tbody>
        </table>
    </div>
</div>

<div class="footer">
    <p>Daily Bread Learning Center Inc. — Admin Dashboard | View Only Mode | All changes are tracked in Audit Log</p>
</div>
<script>
const studentSuggestions = <?php echo json_encode($student_suggestions); ?>;
const searchInput = document.getElementById('searchInput');
const suggestionsList = document.getElementById('studentSearchSuggestions');
const studentFilterForm = document.getElementById('studentFilterForm');

function escapeHtml(value) {
    return String(value ?? '').replace(/[&<>"']/g, function(character) {
        return {
            '&': '&amp;',
            '<': '&lt;',
            '>': '&gt;',
            '"': '&quot;',
            "'": '&#039;'
        }[character];
    });
}

function showStudentSuggestions() {
    if (!searchInput || !suggestionsList) return;

    const inputValue = searchInput.value.toLowerCase().trim();
    suggestionsList.innerHTML = '';
    suggestionsList.style.display = 'none';

    if (inputValue.length < 1) return;

    const matches = studentSuggestions.filter(function(student) {
        const fullName = `${student.first_name} ${student.last_name}`.toLowerCase();
        const reverseName = `${student.last_name}, ${student.first_name}`.toLowerCase();
        return fullName.includes(inputValue) ||
            reverseName.includes(inputValue) ||
            String(student.enrollee_id).includes(inputValue) ||
            String(student.email).toLowerCase().includes(inputValue) ||
            String(student.program_level).toLowerCase().includes(inputValue);
    }).slice(0, 10);

    if (matches.length > 0) {
        suggestionsList.style.display = 'block';
        matches.forEach(function(match) {
            const div = document.createElement('div');
            div.innerHTML = `<strong>${escapeHtml(match.first_name)} ${escapeHtml(match.last_name)}</strong><br>
                <small>ID: ${escapeHtml(match.enrollee_id)} | ${escapeHtml(match.program_level)} | ${escapeHtml(match.email)}</small>`;
            div.addEventListener('click', function() {
                searchInput.value = `${match.first_name} ${match.last_name}`;
                suggestionsList.style.display = 'none';
                studentFilterForm.submit();
            });
            suggestionsList.appendChild(div);
        });
    }
}

if (searchInput) {
    searchInput.addEventListener('input', showStudentSuggestions);
    searchInput.addEventListener('focus', showStudentSuggestions);
}

document.addEventListener('click', function(event) {
    if (!searchInput || !suggestionsList) return;
    if (event.target !== searchInput && !suggestionsList.contains(event.target)) {
        suggestionsList.style.display = 'none';
    }
});
</script>
    <script src="input_restrictions.js"></script>
</body>
</html>
