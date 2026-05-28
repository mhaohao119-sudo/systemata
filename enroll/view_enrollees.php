<?php
require_once 'db_connection.php';
require_once 'includes_functions.php';
enforcePublicMaintenanceMode($pdo);

// Only show students who are Enrolled and Qualified
$stmt = $pdo->query("
    SELECT * FROM enrollees 
    WHERE enrollment_status = 'Enrolled' 
    AND qualification_status = 'Qualified'
    AND (is_archived = 0 OR is_archived IS NULL)
    ORDER BY FIELD(program_level, 'NURSERY', 'KINDERGARTEN 1', 'KINDERGARTEN 2'), last_name ASC, first_name ASC
");
$enrollees = $stmt->fetchAll(PDO::FETCH_ASSOC);

$levels = [
    'NURSERY' => 'Nursery',
    'KINDERGARTEN 1' => 'Kindergarten 1',
    'KINDERGARTEN 2' => 'Kindergarten 2'
];

$enrollees_by_level = [];
foreach ($levels as $level_key => $level_label) {
    $enrollees_by_level[$level_key] = [];
}

foreach ($enrollees as $enrollee) {
    $program_level = $enrollee['program_level'];
    if (!isset($enrollees_by_level[$program_level])) {
        $enrollees_by_level[$program_level] = [];
        $levels[$program_level] = ucwords(strtolower($program_level));
    }
    $enrollees_by_level[$program_level][] = $enrollee;
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Enrolled Students - Daily Bread Learning Center</title>
    <link rel="icon" type="image/png" href="images/logo.png">
    <style>
        * { margin: 0; padding: 0; box-sizing: border-box; }
        body { font-family: 'Segoe UI', sans-serif; background: #f4f4f4; }
        
        .header { background: #2c3e50; color: white; text-align: center; padding: 20px; }
        .header img { height: 60px; margin-bottom: 10px; }
        .header h1 { font-size: 24px; margin: 5px 0; }
        .header p { font-size: 12px; opacity: 0.9; margin: 3px 0; }
        
        .nav { background: #34495e; padding: 12px; display: flex; justify-content: center; gap: 25px; flex-wrap: wrap; }
        .nav a { color: white; text-decoration: none; padding: 8px 15px; border-radius: 5px; transition: background 0.3s; }
        .nav a:hover, .nav a.active { background: #e74c3c; }
        
        .container { max-width: 1200px; margin: 0 auto; padding: 20px; }
        .page-header { display: flex; justify-content: space-between; align-items: center; margin-bottom: 20px; flex-wrap: wrap; gap: 15px; }
        .page-header h2 { color: #2c3e50; }
        .back-btn { background: #3498db; color: white; padding: 8px 15px; text-decoration: none; border-radius: 5px; }
        
        .level-buttons { display: flex; flex-wrap: wrap; gap: 10px; margin-bottom: 20px; }
        .level-btn { background: white; color: #2c3e50; border: 1px solid #d6dde5; padding: 10px 14px; border-radius: 5px; text-decoration: none; font-weight: 600; font-family: inherit; cursor: pointer; box-shadow: 0 2px 5px rgba(0,0,0,0.08); transition: all 0.2s; }
        .level-btn:hover, .level-btn.active { background: #3498db; color: white; border-color: #3498db; transform: translateY(-1px); }
        .level-btn span { color: #e74c3c; margin-left: 5px; }
        .level-btn:hover span, .level-btn.active span { color: white; }
        .level-section { margin-bottom: 30px; scroll-margin-top: 15px; }
        .level-section.hidden { display: none; }
        .level-header { background: #2c3e50; color: white; padding: 14px 16px; display: flex; justify-content: space-between; align-items: center; gap: 10px; flex-wrap: wrap; border-radius: 5px 5px 0 0; }
        .level-header h3 { font-size: 18px; }
        .level-count { background: rgba(255,255,255,0.16); padding: 5px 10px; border-radius: 5px; font-size: 13px; }
        table { width: 100%; background: white; border-collapse: collapse; box-shadow: 0 2px 5px rgba(0,0,0,0.1); }
        th, td { padding: 12px; text-align: left; border-bottom: 1px solid #ddd; }
        th { background: #3498db; color: white; }
        tr:hover { background: #f5f5f5; }
        .empty-level { background: white; color: #777; padding: 18px; text-align: center; box-shadow: 0 2px 5px rgba(0,0,0,0.1); border-radius: 0 0 5px 5px; }
        
        .footer { background: #2c3e50; color: white; text-align: center; padding: 20px; font-size: 12px; margin-top: 30px; }
        
        @media (max-width: 768px) {
            th, td { font-size: 12px; padding: 8px; }
            .nav { gap: 10px; }
            .nav a { padding: 5px 10px; font-size: 12px; }
            .level-btn { flex: 1 1 100%; text-align: center; }
        }
    </style>
</head>
<body>
    <div class="header">
        <img src="images/logo.png" alt="Logo">
        <h1>DAILY BREAD LEARNING CENTER INC.</h1>
        <p>Preschool Department - Academy Year 2026-2027</p>
        <p>Block 1, Lot 17 Palmera Springs 38, Camarin, Kalookan City | 0923-4701532</p>
    </div>
    
    <div class="nav">
        <a href="welcome.php">Home</a>
        <a href="index.php">Registration Form</a>
        <a href="view_enrollees.php" class="active">Enrolled Students</a>
        <a href="tuition_fees.php">Tuition and Fees</a>
        <a href="welcome.php#portals">Staff Portals</a>
    </div>
    
    <div class="container">
        <div class="page-header">
            <h2>Enrolled Students</h2>
        </div>
        
        <p style="margin-bottom: 15px; color: #666;">Total Enrolled: <?php echo count($enrollees); ?> students</p>

        <div class="level-buttons">
            <button class="level-btn active" type="button" data-filter="all">
                All Levels
                <span><?php echo count($enrollees); ?></span>
            </button>
            <?php foreach($levels as $level_key => $level_label): ?>
                <button class="level-btn" type="button" data-filter="<?php echo strtolower(str_replace(' ', '-', $level_key)); ?>">
                    <?php echo htmlspecialchars($level_label); ?>
                    <span><?php echo count($enrollees_by_level[$level_key]); ?></span>
                </button>
            <?php endforeach; ?>
        </div>
        
        <?php foreach($levels as $level_key => $level_label): ?>
            <section class="level-section" id="<?php echo strtolower(str_replace(' ', '-', $level_key)); ?>" data-category="<?php echo strtolower(str_replace(' ', '-', $level_key)); ?>">
                <div class="level-header">
                    <h3><?php echo htmlspecialchars($level_label); ?></h3>
                    <div class="level-count"><?php echo count($enrollees_by_level[$level_key]); ?> students</div>
                </div>

                <?php if(count($enrollees_by_level[$level_key]) > 0): ?>
                    <div style="overflow-x: auto;">
                        <table>
                            <thead>
                                <tr>
                                    <th>ID</th>
                                    <th>Last Name</th>
                                    <th>First Name</th>
                                    <th>Program</th>
                                    <th>Student Type</th>
                                    <th>Enrollment Date</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php foreach($enrollees_by_level[$level_key] as $e): ?>
                                <tr>
                                    <td><?php echo htmlspecialchars(getStudentDisplayId($e)); ?></td>
                                    <td><?php echo htmlspecialchars($e['last_name']); ?></td>
                                    <td><?php echo htmlspecialchars($e['first_name']); ?></td>
                                    <td><?php echo htmlspecialchars($e['program_level']); ?></td>
                                    <td><?php echo htmlspecialchars($e['student_type']); ?></td>
                                    <td><?php echo date('M d, Y', strtotime($e['created_at'])); ?></td>
                                </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                <?php else: ?>
                    <div class="empty-level">No enrolled students in this level yet.</div>
                <?php endif; ?>
            </section>
        <?php endforeach; ?>
    </div>
    
    <div class="footer">
        <p>© Daily Bread Learning Center Inc. — Secure enrollment database</p>
    </div>
    <script>
        document.querySelectorAll('.level-btn').forEach(function(button) {
            button.addEventListener('click', function() {
                var selectedCategory = button.getAttribute('data-filter');

                document.querySelectorAll('.level-btn').forEach(function(btn) {
                    btn.classList.remove('active');
                });
                button.classList.add('active');

                document.querySelectorAll('.level-section').forEach(function(section) {
                    var shouldShow = selectedCategory === 'all' || section.getAttribute('data-category') === selectedCategory;
                    section.classList.toggle('hidden', !shouldShow);
                });
            });
        });
    </script>
    <script src="input_restrictions.js"></script>
</body>
</html>
