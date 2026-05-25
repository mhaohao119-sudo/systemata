<?php
require_once 'db_connection.php';
require_once 'includes_functions.php';

// Get school info from system settings
$school_name = getSetting($pdo, 'school_name') ?: 'Daily Bread Learning Center Inc.';
$school_year = getSetting($pdo, 'school_year') ?: '2026-2027';
$school_address = getSetting($pdo, 'school_address') ?: 'Block 1, Lot 17 Palmera Springs 38, Camarin, Kalookan City';
$school_phone = getSetting($pdo, 'school_phone') ?: '0923-4701532';

// Get tuition breakdown data from database
function getTuitionBreakdown($pdo, $program) {
    $stmt = $pdo->prepare("SELECT fee_type, cash, semi_annual, quarterly, monthly FROM tuition_settings WHERE program = ?");
    $stmt->execute([$program]);
    $data = [];
    while($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
        $data[$row['fee_type']] = $row;
    }
    return $data;
}

// Get payment schedule from database
function getPaymentSchedule($pdo, $program) {
    $stmt = $pdo->prepare("SELECT payment_date, cash, semi_annual, quarterly, monthly, is_total FROM payment_schedule WHERE program = ? ORDER BY id");
    $stmt->execute([$program]);
    return $stmt->fetchAll(PDO::FETCH_ASSOC);
}

// Get all tuition data
$nursery_breakdown = getTuitionBreakdown($pdo, 'NURSERY');
$nursery_schedule = getPaymentSchedule($pdo, 'NURSERY');

$kinder1_breakdown = getTuitionBreakdown($pdo, 'KINDERGARTEN 1');
$kinder1_schedule = getPaymentSchedule($pdo, 'KINDERGARTEN 1');

$kinder2_breakdown = getTuitionBreakdown($pdo, 'KINDERGARTEN 2');
$kinder2_schedule = getPaymentSchedule($pdo, 'KINDERGARTEN 2');

// Calculate totals from breakdown
function calculateTotals($breakdown) {
    $totals = ['cash' => 0, 'semi_annual' => 0, 'quarterly' => 0, 'monthly' => 0];
    foreach($breakdown as $fee) {
        $totals['cash'] += $fee['cash'];
        $totals['semi_annual'] += $fee['semi_annual'];
        $totals['quarterly'] += $fee['quarterly'];
        $totals['monthly'] += $fee['monthly'];
    }
    return $totals;
}

$nursery_totals = calculateTotals($nursery_breakdown);
$kinder1_totals = calculateTotals($kinder1_breakdown);
$kinder2_totals = calculateTotals($kinder2_breakdown);
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Tuition & Fees - Daily Bread Learning Center</title>
    <link rel="icon" type="image/png" href="images/logo.png">
    <style>
        * { margin: 0; padding: 0; box-sizing: border-box; }
        body { font-family: 'Segoe UI', sans-serif; background: #f4f4f4; }
        
        .header { background: #2c3e50; color: white; text-align: center; padding: 20px; }
        .header img { height: 60px; margin-bottom: 10px; }
        .header h1 { font-size: 24px; margin: 5px 0; }
        .header p { font-size: 12px; opacity: 0.9; margin: 3px 0; }
        
        .nav { background: #34495e; padding: 12px; display: flex; justify-content: center; gap: 25px; flex-wrap: wrap; }
        .nav a { color: white; text-decoration: none; padding: 8px 15px; border-radius: 5px; transition: background 0.3s; font-weight: 500; }
        .nav a:hover, .nav a.active { background: #e74c3c; }
        
        .container { max-width: 1200px; margin: 0 auto; padding: 20px; }
        .page-header { display: flex; justify-content: space-between; align-items: center; margin-bottom: 20px; flex-wrap: wrap; gap: 15px; }
        .page-header h2 { color: #2c3e50; }
        .back-btn { background: #3498db; color: white; padding: 8px 15px; text-decoration: none; border-radius: 5px; }
        .back-btn:hover { background: #2980b9; }
        .category-buttons { display: flex; flex-wrap: wrap; gap: 10px; margin-bottom: 20px; }
        .category-btn { background: white; color: #2c3e50; border: 1px solid #d6dde5; padding: 10px 14px; border-radius: 5px; text-decoration: none; font-weight: 600; font-family: inherit; cursor: pointer; box-shadow: 0 2px 5px rgba(0,0,0,0.08); transition: all 0.2s; }
        .category-btn:hover, .category-btn.active { background: #27ae60; color: white; border-color: #27ae60; transform: translateY(-1px); }
        .category-btn span { color: #27ae60; margin-left: 6px; }
        .category-btn:hover span, .category-btn.active span { color: white; }
        
        /* Program Sections */
        .program-section { 
            margin-bottom: 30px; 
            background: white; 
            border-radius: 10px; 
            overflow: hidden; 
            box-shadow: 0 2px 5px rgba(0,0,0,0.1);
            scroll-margin-top: 15px;
        }
        .program-section.hidden { display: none; }
        .program-title {
            background: #27ae60;
            color: white;
            padding: 15px 20px;
            font-size: 20px;
            font-weight: bold;
        }
        .table-container { 
            padding: 20px;
            overflow-x: auto;
        }
        
        table { 
            width: 100%; 
            border-collapse: collapse; 
            margin-bottom: 20px;
        }
        th, td { 
            padding: 12px; 
            text-align: center; 
            border: 1px solid #ddd;
        }
        th { 
            background: #34495e; 
            color: white; 
            font-weight: bold;
        }
        .total-row { 
            background: #f0f0f0; 
            font-weight: bold;
        }
        .amount { 
            font-weight: bold; 
            color: #27ae60;
        }
        .schedule-title { 
            background: #2c3e50; 
            color: white; 
            padding: 10px 15px; 
            margin: 20px 0 15px; 
            border-radius: 5px; 
            font-size: 16px;
        }
        
        .footer { background: #2c3e50; color: white; text-align: center; padding: 20px; font-size: 12px; margin-top: 30px; }
        
        @media (max-width: 768px) {
            th, td { font-size: 11px; padding: 6px; }
            .nav { gap: 10px; }
            .nav a { padding: 5px 10px; font-size: 12px; }
            .category-btn { flex: 1 1 100%; text-align: center; }
        }
    </style>
</head>
<body>
    <div class="header">
        <img src="images/logo.png" alt="Logo">
        <h1><?php echo htmlspecialchars($school_name); ?></h1>
        <p><?php echo htmlspecialchars($school_address); ?> | <?php echo htmlspecialchars($school_phone); ?></p>
        <p>Preschool Department - Academy Year <?php echo htmlspecialchars($school_year); ?></p>
    </div>
    
    <div class="nav">
        <a href="welcome.php">Home</a>
        <a href="index.php">Registration Form</a>
        <a href="view_enrollees.php">Enrolled Students</a>
        <a href="tuition_fees.php" class="active">Tuition and Fees</a>
        <a href="online_payment.php">💳 Pay Online</a>
        <a href="welcome.php#portals">Staff Portals</a>
    </div>
    
    <div class="container">
        <div class="page-header">
            <h2>TUITION FEE & MISCELLANEOUS</h2>
            <a href="welcome.php" class="back-btn">← Back to Home</a>
        </div>
        <p style="margin-bottom: 20px; color: #666;">Academic Year <?php echo htmlspecialchars($school_year); ?></p>

        <div class="category-buttons">
            <button class="category-btn active" type="button" data-filter="all">All Levels</button>
            <button class="category-btn" type="button" data-filter="nursery-fees">Nursery </button>
            <button class="category-btn" type="button" data-filter="kindergarten-1-fees">Kindergarten 1</button>
            <button class="category-btn" type="button" data-filter="kindergarten-2-fees">Kindergarten 2</button>
        </div>
        
        <!-- ============================================ -->
        <!-- NURSERY SECTION -->
        <!-- ============================================ -->
        <div class="program-section" id="nursery-fees" data-category="nursery-fees">
            <div class="program-title">🏆 NURSERY</div>
            <div class="table-container">
                <h3 style="margin-bottom: 15px; color: #2c3e50;">Tuition Fee Breakdown</h3>
                <div style="overflow-x: auto;">
                    <table>
                        <thead>
                            <tr>
                                <th>DESCRIPTION</th>
                                <th>Cash (Full)</th>
                                <th>Semi Annual</th>
                                <th>Quarterly</th>
                                <th>Monthly</th>
                            </tr>
                        </thead>
                        <tbody>
                            <tr>
                                <td>Registration</td>
                                <td><?php echo number_format($nursery_breakdown['Registration']['cash'] ?? 0, 2); ?></td>
                                <td><?php echo number_format($nursery_breakdown['Registration']['semi_annual'] ?? 0, 2); ?></td>
                                <td><?php echo number_format($nursery_breakdown['Registration']['quarterly'] ?? 0, 2); ?></td>
                                <td><?php echo number_format($nursery_breakdown['Registration']['monthly'] ?? 0, 2); ?></td>
                            </tr>
                            <tr>
                                <td>Tuition fee</td>
                                <td><?php echo number_format($nursery_breakdown['Tuition fee']['cash'] ?? 0, 2); ?></td>
                                <td><?php echo number_format($nursery_breakdown['Tuition fee']['semi_annual'] ?? 0, 2); ?></td>
                                <td><?php echo number_format($nursery_breakdown['Tuition fee']['quarterly'] ?? 0, 2); ?></td>
                                <td><?php echo number_format($nursery_breakdown['Tuition fee']['monthly'] ?? 0, 2); ?></td>
                            </tr>
                            <tr>
                                <td>Misc. fee</td>
                                <td><?php echo number_format($nursery_breakdown['Misc. fee']['cash'] ?? 0, 2); ?></td>
                                <td><?php echo number_format($nursery_breakdown['Misc. fee']['semi_annual'] ?? 0, 2); ?></td>
                                <td><?php echo number_format($nursery_breakdown['Misc. fee']['quarterly'] ?? 0, 2); ?></td>
                                <td><?php echo number_format($nursery_breakdown['Misc. fee']['monthly'] ?? 0, 2); ?></td>
                            </tr>
                            <tr class="total-row">
                                <td><strong>TOTAL</strong></td>
                                <td class="amount"><strong>₱<?php echo number_format($nursery_totals['cash'], 2); ?></strong></td>
                                <td class="amount"><strong>₱<?php echo number_format($nursery_totals['semi_annual'], 2); ?></strong></td>
                                <td class="amount"><strong>₱<?php echo number_format($nursery_totals['quarterly'], 2); ?></strong></td>
                                <td class="amount"><strong>₱<?php echo number_format($nursery_totals['monthly'], 2); ?></strong></td>
                            </tr>
                        </tbody>
                    </table>
                </div>
                
                <div class="schedule-title">📅 Schedule of Payment</div>
                <div style="overflow-x: auto;">
                    <table>
                        <thead>
                            <tr>
                                <th>Months</th>
                                <th>Cash (Full)</th>
                                <th>Semi Annual</th>
                                <th>Quarterly</th>
                                <th>Monthly</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach($nursery_schedule as $sch): ?>
                            <tr <?php echo $sch['is_total'] ? 'class="total-row"' : ''; ?>>
                                <td><?php echo $sch['payment_date']; ?></td>
                                <td><?php echo $sch['cash'] ? '₱'.number_format($sch['cash'],2) : '-'; ?></td>
                                <td><?php echo $sch['semi_annual'] ? '₱'.number_format($sch['semi_annual'],2) : '-'; ?></td>
                                <td><?php echo $sch['quarterly'] ? '₱'.number_format($sch['quarterly'],2) : '-'; ?></td>
                                <td><?php echo $sch['monthly'] ? '₱'.number_format($sch['monthly'],2) : '-'; ?></td>
                            </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            </div>
        </div>
        
        <!-- ============================================ -->
        <!-- KINDERGARTEN 1 SECTION -->
        <!-- ============================================ -->
        <div class="program-section" id="kindergarten-1-fees" data-category="kindergarten-1-fees">
            <div class="program-title">🌟 KINDERGARTEN 1</div>
            <div class="table-container">
                <h3 style="margin-bottom: 15px; color: #2c3e50;">Tuition Fee Breakdown</h3>
                <div style="overflow-x: auto;">
                    <table>
                        <thead>
                            <tr>
                                <th>DESCRIPTION</th>
                                <th>Cash (Full)</th>
                                <th>Semi Annual</th>
                                <th>Quarterly</th>
                                <th>Monthly</th>
                            </tr>
                        </thead>
                        <tbody>
                            <tr>
                                <td>Registration</td>
                                <td><?php echo number_format($kinder1_breakdown['Registration']['cash'] ?? 0, 2); ?></td>
                                <td><?php echo number_format($kinder1_breakdown['Registration']['semi_annual'] ?? 0, 2); ?></td>
                                <td><?php echo number_format($kinder1_breakdown['Registration']['quarterly'] ?? 0, 2); ?></td>
                                <td><?php echo number_format($kinder1_breakdown['Registration']['monthly'] ?? 0, 2); ?></td>
                            </tr>
                            <tr>
                                <td>Tuition fee</td>
                                <td><?php echo number_format($kinder1_breakdown['Tuition fee']['cash'] ?? 0, 2); ?></td>
                                <td><?php echo number_format($kinder1_breakdown['Tuition fee']['semi_annual'] ?? 0, 2); ?></td>
                                <td><?php echo number_format($kinder1_breakdown['Tuition fee']['quarterly'] ?? 0, 2); ?></td>
                                <td><?php echo number_format($kinder1_breakdown['Tuition fee']['monthly'] ?? 0, 2); ?></td>
                            </tr>
                            <tr>
                                <td>Misc. fee</td>
                                <td><?php echo number_format($kinder1_breakdown['Misc. fee']['cash'] ?? 0, 2); ?></td>
                                <td><?php echo number_format($kinder1_breakdown['Misc. fee']['semi_annual'] ?? 0, 2); ?></td>
                                <td><?php echo number_format($kinder1_breakdown['Misc. fee']['quarterly'] ?? 0, 2); ?></td>
                                <td><?php echo number_format($kinder1_breakdown['Misc. fee']['monthly'] ?? 0, 2); ?></td>
                            </tr>
                            <tr class="total-row">
                                <td><strong>TOTAL</strong></td>
                                <td class="amount"><strong>₱<?php echo number_format($kinder1_totals['cash'], 2); ?></strong></td>
                                <td class="amount"><strong>₱<?php echo number_format($kinder1_totals['semi_annual'], 2); ?></strong></td>
                                <td class="amount"><strong>₱<?php echo number_format($kinder1_totals['quarterly'], 2); ?></strong></td>
                                <td class="amount"><strong>₱<?php echo number_format($kinder1_totals['monthly'], 2); ?></strong></td>
                            </tr>
                        </tbody>
                    </table>
                </div>
                
                <div class="schedule-title">📅 Schedule of Payment</div>
                <div style="overflow-x: auto;">
                    <table>
                        <thead>
                            <tr>
                                <th>Months</th>
                                <th>Cash (Full)</th>
                                <th>Semi Annual</th>
                                <th>Quarterly</th>
                                <th>Monthly</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach($kinder1_schedule as $sch): ?>
                            <tr <?php echo $sch['is_total'] ? 'class="total-row"' : ''; ?>>
                                <td><?php echo $sch['payment_date']; ?></td>
                                <td><?php echo $sch['cash'] ? '₱'.number_format($sch['cash'],2) : '-'; ?></td>
                                <td><?php echo $sch['semi_annual'] ? '₱'.number_format($sch['semi_annual'],2) : '-'; ?></td>
                                <td><?php echo $sch['quarterly'] ? '₱'.number_format($sch['quarterly'],2) : '-'; ?></td>
                                <td><?php echo $sch['monthly'] ? '₱'.number_format($sch['monthly'],2) : '-'; ?></td>
                            </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            </div>
        </div>
        
        <!-- ============================================ -->
        <!-- KINDERGARTEN 2 SECTION -->
        <!-- ============================================ -->
        <div class="program-section" id="kindergarten-2-fees" data-category="kindergarten-2-fees">
            <div class="program-title">🎓 KINDERGARTEN 2</div>
            <div class="table-container">
                <h3 style="margin-bottom: 15px; color: #2c3e50;">Tuition Fee Breakdown</h3>
                <div style="overflow-x: auto;">
                    <table>
                        <thead>
                            <tr>
                                <th>DESCRIPTION</th>
                                <th>Cash (Full)</th>
                                <th>Semi Annual</th>
                                <th>Quarterly</th>
                                <th>Monthly</th>
                            </tr>
                        </thead>
                        <tbody>
                            <tr>
                                <td>Registration</td>
                                <td><?php echo number_format($kinder2_breakdown['Registration']['cash'] ?? 0, 2); ?></td>
                                <td><?php echo number_format($kinder2_breakdown['Registration']['semi_annual'] ?? 0, 2); ?></td>
                                <td><?php echo number_format($kinder2_breakdown['Registration']['quarterly'] ?? 0, 2); ?></td>
                                <td><?php echo number_format($kinder2_breakdown['Registration']['monthly'] ?? 0, 2); ?></td>
                            </tr>
                            <tr>
                                <td>Tuition fee</td>
                                <td><?php echo number_format($kinder2_breakdown['Tuition fee']['cash'] ?? 0, 2); ?></td>
                                <td><?php echo number_format($kinder2_breakdown['Tuition fee']['semi_annual'] ?? 0, 2); ?></td>
                                <td><?php echo number_format($kinder2_breakdown['Tuition fee']['quarterly'] ?? 0, 2); ?></td>
                                <td><?php echo number_format($kinder2_breakdown['Tuition fee']['monthly'] ?? 0, 2); ?></td>
                            </tr>
                            <tr>
                                <td>Misc. fee</td>
                                <td><?php echo number_format($kinder2_breakdown['Misc. fee']['cash'] ?? 0, 2); ?></td>
                                <td><?php echo number_format($kinder2_breakdown['Misc. fee']['semi_annual'] ?? 0, 2); ?></td>
                                <td><?php echo number_format($kinder2_breakdown['Misc. fee']['quarterly'] ?? 0, 2); ?></td>
                                <td><?php echo number_format($kinder2_breakdown['Misc. fee']['monthly'] ?? 0, 2); ?></td>
                            </tr>
                            <tr class="total-row">
                                <td><strong>TOTAL</strong></td>
                                <td class="amount"><strong>₱<?php echo number_format($kinder2_totals['cash'], 2); ?></strong></td>
                                <td class="amount"><strong>₱<?php echo number_format($kinder2_totals['semi_annual'], 2); ?></strong></td>
                                <td class="amount"><strong>₱<?php echo number_format($kinder2_totals['quarterly'], 2); ?></strong></td>
                                <td class="amount"><strong>₱<?php echo number_format($kinder2_totals['monthly'], 2); ?></strong></td>
                            </tr>
                        </tbody>
                    </table>
                </div>
                
                <div class="schedule-title">📅 Schedule of Payment</div>
                <div style="overflow-x: auto;">
                    <table>
                        <thead>
                            <tr>
                                <th>Months</th>
                                <th>Cash (Full)</th>
                                <th>Semi Annual</th>
                                <th>Quarterly</th>
                                <th>Monthly</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach($kinder2_schedule as $sch): ?>
                            <tr <?php echo $sch['is_total'] ? 'class="total-row"' : ''; ?>>
                                <td><?php echo $sch['payment_date']; ?></td>
                                <td><?php echo $sch['cash'] ? '₱'.number_format($sch['cash'],2) : '-'; ?></td>
                                <td><?php echo $sch['semi_annual'] ? '₱'.number_format($sch['semi_annual'],2) : '-'; ?></td>
                                <td><?php echo $sch['quarterly'] ? '₱'.number_format($sch['quarterly'],2) : '-'; ?></td>
                                <td><?php echo $sch['monthly'] ? '₱'.number_format($sch['monthly'],2) : '-'; ?></td>
                            </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            </div>
        </div>
        
        <div class="note" style="background: #e8f5e9; padding: 15px; border-radius: 8px; margin-top: 20px; text-align: center;">
            <strong>Note:</strong> Cash payment is due upon enrollment. Installment plans follow the schedule above.<br>
            For inquiries, please call <?php echo htmlspecialchars($school_phone); ?>
        </div>
    </div>
    
    <div class="footer">
        <p>© <?php echo htmlspecialchars($school_name); ?> — Secure enrollment database</p>
    </div>
    <script>
        document.querySelectorAll('.category-btn').forEach(function(button) {
            button.addEventListener('click', function() {
                var selectedCategory = button.getAttribute('data-filter');

                document.querySelectorAll('.category-btn').forEach(function(btn) {
                    btn.classList.remove('active');
                });
                button.classList.add('active');

                document.querySelectorAll('.program-section').forEach(function(section) {
                    var shouldShow = selectedCategory === 'all' || section.getAttribute('data-category') === selectedCategory;
                    section.classList.toggle('hidden', !shouldShow);
                });
            });
        });
    </script>
    <script src="input_restrictions.js"></script>
</body>
</html>
