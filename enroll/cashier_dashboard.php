<?php
session_start();
if(!isset($_SESSION['role']) || $_SESSION['role'] != 'cashier') {
    header("Location: login.php?role=cashier");
    exit();
}
require_once 'db_connection.php';
require_once 'includes_functions.php';
enforceMaintenanceMode($pdo);

// Get tuition fees from tuition_settings table
$nursery_fee = getTuitionFeeFromSettings($pdo, 'NURSERY');
$k1_fee = getTuitionFeeFromSettings($pdo, 'KINDERGARTEN 1');
$k2_fee = getTuitionFeeFromSettings($pdo, 'KINDERGARTEN 2');

// Fallback values
if($nursery_fee == 0) $nursery_fee = 17500;
if($k1_fee == 0) $k1_fee = 18300;
if($k2_fee == 0) $k2_fee = 18300;

function getPaymentSummary($pdo, $enrollee_id) {
    $stmt = $pdo->prepare("
        SELECT e.payment_amount as total_fee,
               COALESCE(SUM(CASE
                   WHEN pt.payment_type = 'Payment'
                        OR (pt.payment_type = 'Online Payment' AND pt.payment_verified = 1)
                   THEN pt.payment_amount ELSE 0 END), 0) as total_paid,
               COALESCE(SUM(CASE WHEN pt.payment_type = 'Refund' THEN ABS(pt.payment_amount) ELSE 0 END), 0) as total_refunded
        FROM enrollees e
        LEFT JOIN payment_transactions pt ON e.enrollee_id = pt.enrollee_id
        WHERE e.enrollee_id = ?
        GROUP BY e.enrollee_id
    ");
    $stmt->execute([$enrollee_id]);
    return $stmt->fetch(PDO::FETCH_ASSOC);
}

function getPaymentStatusFromSummary($total_fee, $total_paid, $total_refunded) {
    $net_paid = $total_paid - $total_refunded;

    if($net_paid >= $total_fee) {
        return 'Fully Paid';
    }

    if($net_paid > 0) {
        return 'Partial';
    }

    return 'Unpaid';
}

function syncEnrolleePaymentStatus($pdo, $enrollee_id) {
    $summary = getPaymentSummary($pdo, $enrollee_id);
    if(!$summary) {
        return 'Unpaid';
    }

    $payment_status = getPaymentStatusFromSummary($summary['total_fee'], $summary['total_paid'], $summary['total_refunded']);
    $stmt = $pdo->prepare("UPDATE enrollees SET payment_status = ? WHERE enrollee_id = ?");
    $stmt->execute([$payment_status, $enrollee_id]);

    return $payment_status;
}

// Function to generate receipt number
function generateReceiptNumber($pdo) {
    $year = date('Y');
    $stmt = $pdo->prepare("SELECT receipt_number FROM payment_transactions WHERE receipt_number LIKE ? ORDER BY transaction_id DESC LIMIT 1");
    $stmt->execute(["RCP-{$year}-%"]);
    $last = $stmt->fetch(PDO::FETCH_ASSOC);
    
    if($last) {
        $parts = explode('-', $last['receipt_number']);
        $last_num = intval(end($parts));
        $new_num = str_pad($last_num + 1, 4, '0', STR_PAD_LEFT);
    } else {
        $new_num = '0001';
    }
    
    return "RCP-{$year}-{$new_num}";
}

// Handle online payment verification
if(isset($_POST['verify_online_payment'])) {
    $transaction_id = $_POST['transaction_id'];

    $stmt = $pdo->prepare("
        SELECT enrollee_id, payment_amount, receipt_number
        FROM payment_transactions
        WHERE transaction_id = ? AND payment_type = 'Online Payment'
    ");
    $stmt->execute([$transaction_id]);
    $transaction = $stmt->fetch(PDO::FETCH_ASSOC);

    if($transaction) {
        $stmt = $pdo->prepare("
            UPDATE payment_transactions
            SET payment_verified = 1,
                processed_by = ?,
                processed_by_user_id = ?
            WHERE transaction_id = ?
        ");
        $stmt->execute([$_SESSION['full_name'], $_SESSION['user_id'], $transaction_id]);

        $payment_status = syncEnrolleePaymentStatus($pdo, $transaction['enrollee_id']);
        $receipt_number = $transaction['receipt_number'] ?: 'N/A';

        header("Location: cashier_dashboard.php?success=Online payment of ₱" . number_format($transaction['payment_amount'], 2) . " verified! Receipt: $receipt_number | Status: $payment_status");
        exit();
    }
}

// Handle payment update
if(isset($_POST['update_payment'])) {
    $enrollee_id = $_POST['enrollee_id'];
    $payment_amount = $_POST['payment_amount'];
    
    $receipt_number = generateReceiptNumber($pdo);
    
    $result = getPaymentSummary($pdo, $enrollee_id);
    
    $total_fee = $result['total_fee'];
    $total_paid = $result['total_paid'];
    $total_refunded = $result['total_refunded'];
    $net_paid = $total_paid - $total_refunded;
    $new_net_paid = $net_paid + $payment_amount;
    
    $payment_status = getPaymentStatusFromSummary($total_fee, $new_net_paid, 0);
    
    $stmt = $pdo->prepare("UPDATE enrollees SET payment_status = ? WHERE enrollee_id = ?");
    $stmt->execute([$payment_status, $enrollee_id]);
    
    $stmt = $pdo->prepare("INSERT INTO payment_transactions (enrollee_id, payment_date, payment_amount, payment_type, receipt_number, processed_by, processed_by_user_id, payment_status) VALUES (?, CURDATE(), ?, 'Payment', ?, ?, ?, ?)");
    $stmt->execute([$enrollee_id, $payment_amount, $receipt_number, $_SESSION['full_name'], $_SESSION['user_id'], $payment_status]);
    
    header("Location: cashier_dashboard.php?success=Payment of ₱" . number_format($payment_amount, 2) . " recorded! Receipt: $receipt_number");
    exit();
}

// Fetch all enrollees with payment summary
$stmt = $pdo->query("
    SELECT e.*, 
           COALESCE(SUM(CASE
               WHEN pt.payment_type = 'Payment'
                    OR (pt.payment_type = 'Online Payment' AND pt.payment_verified = 1)
               THEN pt.payment_amount ELSE 0 END), 0) as total_paid,
           COALESCE(SUM(CASE WHEN pt.payment_type = 'Refund' THEN ABS(pt.payment_amount) ELSE 0 END), 0) as total_refunded,
           COALESCE(SUM(CASE WHEN pt.payment_type = 'Online Payment' AND pt.payment_verified = 0 THEN pt.payment_amount ELSE 0 END), 0) as pending_online_total,
           latest_online.transaction_id as latest_online_transaction_id,
           latest_online.payment_amount as latest_online_amount,
           latest_online.payment_method as latest_online_method,
           latest_online.payment_reference as latest_online_reference,
           latest_online.receipt_number as latest_online_receipt_number,
           latest_online.receipt_path as latest_online_receipt_path,
           latest_online.payment_verified as latest_online_verified,
           latest_online.created_at as latest_online_created_at
    FROM enrollees e
    LEFT JOIN payment_transactions pt ON e.enrollee_id = pt.enrollee_id
    LEFT JOIN payment_transactions latest_online ON latest_online.transaction_id = (
        SELECT pt2.transaction_id
        FROM payment_transactions pt2
        WHERE pt2.enrollee_id = e.enrollee_id
          AND pt2.payment_type = 'Online Payment'
        ORDER BY pt2.created_at DESC, pt2.transaction_id DESC
        LIMIT 1
    )
    WHERE e.is_archived = 0 OR e.is_archived IS NULL
    GROUP BY e.enrollee_id
    ORDER BY e.enrollee_id DESC
");
$enrollees = $stmt->fetchAll(PDO::FETCH_ASSOC);

$stmt = $pdo->query("
    SELECT pt.*, e.first_name, e.last_name, e.program_level
    FROM payment_transactions pt
    JOIN enrollees e ON pt.enrollee_id = e.enrollee_id
    WHERE pt.payment_type = 'Online Payment'
      AND (e.is_archived = 0 OR e.is_archived IS NULL)
    ORDER BY pt.payment_verified ASC, pt.created_at DESC, pt.transaction_id DESC
");
$online_payments = $stmt->fetchAll(PDO::FETCH_ASSOC);
$success = isset($_GET['success']) ? $_GET['success'] : '';
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Cashier Dashboard - Daily Bread Learning Center</title>
    <link rel="icon" type="image/png" href="images/logo.png">
    <style>
        * { margin: 0; padding: 0; box-sizing: border-box; }
        body { font-family: 'Segoe UI', sans-serif; background: #f4f4f4; }
        
        .header { background: #2c3e50; color: white; padding: 15px 20px; display: flex; justify-content: space-between; align-items: center; flex-wrap: wrap; gap: 15px; }
        .header-left { display: flex; align-items: center; gap: 15px; }
        .header-left img { height: 40px; }
        .logout-btn { background: #e74c3c; color: white; padding: 8px 15px; text-decoration: none; border-radius: 5px; }
        
        .container { padding: 20px; max-width: 1400px; margin: auto; }
        .success { background: #d4edda; color: #155724; padding: 15px; border-radius: 5px; margin-bottom: 20px; }
        
        .dashboard-nav { background: white; padding: 15px 20px; border-radius: 10px; margin-bottom: 20px; display: flex; gap: 15px; flex-wrap: wrap; }
        .dashboard-nav a { background: #f39c12; color: white; padding: 10px 20px; text-decoration: none; border-radius: 5px; }
        .dashboard-nav a:hover { background: #e67e22; }
        .dashboard-nav .refund-link { background: #e74c3c; }
        .dashboard-nav .refund-link:hover { background: #c0392b; }
        
        .info-note { background: #fef5e8; padding: 10px 15px; border-radius: 5px; margin-bottom: 20px; color: #f39c12; font-size: 13px; }
        
        table { width: 100%; background: white; border-collapse: collapse; box-shadow: 0 2px 5px rgba(0,0,0,0.1); }
        th, td { padding: 12px; text-align: left; border-bottom: 1px solid #ddd; vertical-align: middle; }
        th { background: #e67e22; color: white; }
        
        .badge { padding: 4px 12px; border-radius: 20px; font-size: 12px; font-weight: bold; display: inline-block; }
        .fully-paid { background: #27ae60; color: white; }
        .partial { background: #f39c12; color: white; }
        .unpaid { background: #e74c3c; color: white; }
        
        .payment-form { display: flex; gap: 8px; flex-wrap: wrap; align-items: center; }
        .payment-form input { padding: 6px 10px; border-radius: 5px; border: 1px solid #ddd; width: 120px; }
        .payment-form button { background: #27ae60; color: white; border: none; padding: 6px 15px; border-radius: 5px; cursor: pointer; }
        .payment-form button:hover { background: #219a52; }
        
        .receipt-btn { background: #27ae60; color: white; padding: 6px 12px; text-decoration: none; border-radius: 5px; font-size: 12px; display: inline-block; }
        .receipt-btn:hover { background: #219a52; }
        .proof-btn { background: #3498db; color: white; padding: 5px 10px; text-decoration: none; border-radius: 5px; font-size: 12px; display: inline-block; margin-top: 6px; }
        .proof-btn:hover { background: #2980b9; }
        .verify-btn { background: #27ae60; color: white; border: none; padding: 5px 10px; border-radius: 5px; cursor: pointer; font-size: 12px; margin-top: 6px; }
        .verify-btn:hover { background: #219a52; }
        .online-payment-info { min-width: 190px; font-size: 12px; line-height: 1.5; color: #444; }
        .online-payment-info strong { color: #2c3e50; }
        .pending-online { color: #e67e22; font-weight: bold; }
        .verified-online { color: #27ae60; font-weight: bold; }
        .section-title { margin-top: 30px; }
        .empty-state { background: white; padding: 18px; color: #666; border-radius: 5px; }
        
        .footer { background: #2c3e50; color: white; text-align: center; padding: 20px; font-size: 12px; margin-top: 30px; }
        
        .net-paid-positive { color: #27ae60; font-weight: bold; }
        .net-paid-zero { color: #e74c3c; font-weight: bold; }
        
        @media (max-width: 768px) {
            th, td { font-size: 12px; padding: 8px; }
            .payment-form { flex-direction: column; }
            .payment-form input, .payment-form button { width: 100%; }
            .dashboard-nav { flex-direction: column; }
            .dashboard-nav a { text-align: center; }
        }
    </style>
</head>
<body>
<div class="header">
    <div class="header-left">
        <img src="images/logo.png" alt="Logo">
        <h2>Cashier Dashboard - <?php echo $_SESSION['full_name']; ?></h2>
    </div>
    <a href="welcome.php#portals" class="logout-btn">Logout</a>
</div>

<div class="container">
    <?php if($success): ?>
        <div class="success"><?php echo $success; ?></div>
    <?php endif; ?>
    
    <div class="dashboard-nav">
        <a href="process_refund.php" class="refund-link">💰 Process Refunds</a>
        <a href="reports.php" style="background:#8e44ad;">Reports</a>
        <a href="transaction_log.php" style="background:#1abc9c;">Payment Audit Trail</a>
    </div>
    
    <div class="info-note">
        Receipt numbers are automatically generated in format: RCP-YYYY-XXXX (e.g., RCP-2024-0001)
    </div>
    
    <h3>Student Payment Records</h3>
    <p style="margin-bottom: 15px; color: #666;">Update payment status - Receipt number is auto-generated.</p>
    
    <div style="overflow-x: auto;">
        <table>
            <thead>
                <tr>
                    <th>ID</th>
                    <th>Student Name</th>
                    <th>Program</th>
                    <th>Payment Plan</th>
                    <th>Total Amount</th>
                    <th>Net Paid</th>
                    <th>Pending Online</th>
                    <th>Refunded</th>
                    <th>Payment Status</th>
                    <th>Latest Online Payment</th>
                    <th>Update Payment</th>
                    <th>Receipt</th>
                </tr>
            </thead>
            <tbody>
                <?php foreach($enrollees as $e): 
                    $net_paid = $e['total_paid'] - $e['total_refunded'];
                    $net_paid_class = $net_paid <= 0 ? 'net-paid-zero' : ($net_paid >= $e['payment_amount'] ? 'net-paid-positive' : '');
                ?>
                <tr>
                    <td><?php echo $e['enrollee_id']; ?></td>
                    <td><?php echo htmlspecialchars($e['first_name'] . ' ' . $e['last_name']); ?></td>
                    <td><?php echo $e['program_level']; ?></td>
                    <td><?php echo $e['payment_plan']; ?></td>
                    <td>₱<?php echo number_format($e['payment_amount'], 2); ?></td>
                    <td class="<?php echo $net_paid_class; ?>">₱<?php echo number_format($net_paid, 2); ?></td>
                    <td class="<?php echo $e['pending_online_total'] > 0 ? 'pending-online' : ''; ?>">₱<?php echo number_format($e['pending_online_total'], 2); ?></td>
                    <td>₱<?php echo number_format($e['total_refunded'], 2); ?></td>
                    <td>
                        <span class="badge 
                            <?php 
                            if($net_paid <= 0) echo 'unpaid';
                            elseif($net_paid >= $e['payment_amount']) echo 'fully-paid';
                            else echo 'partial';
                            ?>">
                            <?php 
                            if($net_paid <= 0) echo 'Unpaid';
                            elseif($net_paid >= $e['payment_amount']) echo 'Fully Paid';
                            else echo 'Partial';
                            ?>
                        </span>
                    </td>
                    <td>
                        <div class="online-payment-info">
                            <?php if($e['latest_online_transaction_id']): ?>
                                <strong>₱<?php echo number_format($e['latest_online_amount'], 2); ?></strong><br>
                                Method: <?php echo htmlspecialchars($e['latest_online_method'] ?: '-'); ?><br>
                                Ref: <?php echo htmlspecialchars($e['latest_online_reference'] ?: '-'); ?><br>
                                Receipt: <?php echo htmlspecialchars($e['latest_online_receipt_number'] ?: '-'); ?><br>
                                Date: <?php echo date('M d, Y h:i A', strtotime($e['latest_online_created_at'])); ?><br>
                                <span class="<?php echo $e['latest_online_verified'] ? 'verified-online' : 'pending-online'; ?>">
                                    <?php echo $e['latest_online_verified'] ? 'Verified' : 'Pending Verification'; ?>
                                </span><br>
                                <?php if($e['latest_online_receipt_path'] && file_exists($e['latest_online_receipt_path'])): ?>
                                    <a href="<?php echo htmlspecialchars($e['latest_online_receipt_path']); ?>" class="proof-btn" target="_blank">View Proof</a>
                                <?php endif; ?>
                                <?php if(!$e['latest_online_verified']): ?>
                                    <form method="POST">
                                        <input type="hidden" name="transaction_id" value="<?php echo $e['latest_online_transaction_id']; ?>">
                                        <button type="submit" name="verify_online_payment" class="verify-btn">Verify Online Payment</button>
                                    </form>
                                <?php endif; ?>
                            <?php else: ?>
                                -
                            <?php endif; ?>
                        </div>
                    </td>
                    <td>
                        <form method="POST" class="payment-form">
                            <input type="hidden" name="enrollee_id" value="<?php echo $e['enrollee_id']; ?>">
                            <input type="number" name="payment_amount" placeholder="Amount Paid" step="0.01" required>
                            <button type="submit" name="update_payment">Update & Generate Receipt</button>
                        </form>
                    </td>
                    <td>
                        <a href="generate_receipt.php?student_id=<?php echo $e['enrollee_id']; ?>" class="receipt-btn">Generate Receipt</a>
                    </td>
                </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
    </div>

    <h3 class="section-title">Online Payment Submissions</h3>
    <p style="margin-bottom: 15px; color: #666;">Payments submitted through the online payment portal appear here for cashier verification.</p>

    <?php if(count($online_payments) > 0): ?>
    <div style="overflow-x: auto;">
        <table>
            <thead>
                <tr>
                    <th>Date Submitted</th>
                    <th>Student</th>
                    <th>Program</th>
                    <th>Amount</th>
                    <th>Method</th>
                    <th>Reference</th>
                    <th>Receipt #</th>
                    <th>Proof</th>
                    <th>Status</th>
                    <th>Action</th>
                </tr>
            </thead>
            <tbody>
                <?php foreach($online_payments as $payment): ?>
                <tr>
                    <td><?php echo date('M d, Y h:i A', strtotime($payment['created_at'])); ?></td>
                    <td><?php echo htmlspecialchars($payment['first_name'] . ' ' . $payment['last_name']); ?></td>
                    <td><?php echo htmlspecialchars($payment['program_level']); ?></td>
                    <td>₱<?php echo number_format($payment['payment_amount'], 2); ?></td>
                    <td><?php echo htmlspecialchars($payment['payment_method'] ?: '-'); ?></td>
                    <td><?php echo htmlspecialchars($payment['payment_reference'] ?: '-'); ?></td>
                    <td><?php echo htmlspecialchars($payment['receipt_number'] ?: '-'); ?></td>
                    <td>
                        <?php if($payment['receipt_path'] && file_exists($payment['receipt_path'])): ?>
                            <a href="<?php echo htmlspecialchars($payment['receipt_path']); ?>" class="proof-btn" target="_blank">View Proof</a>
                        <?php else: ?>
                            No proof uploaded
                        <?php endif; ?>
                    </td>
                    <td class="<?php echo $payment['payment_verified'] ? 'verified-online' : 'pending-online'; ?>">
                        <?php echo $payment['payment_verified'] ? 'Verified' : 'Pending Verification'; ?>
                    </td>
                    <td>
                        <?php if(!$payment['payment_verified']): ?>
                            <form method="POST">
                                <input type="hidden" name="transaction_id" value="<?php echo $payment['transaction_id']; ?>">
                                <button type="submit" name="verify_online_payment" class="verify-btn">Verify</button>
                            </form>
                        <?php else: ?>
                            Verified by <?php echo htmlspecialchars($payment['processed_by'] ?: 'Cashier'); ?>
                        <?php endif; ?>
                    </td>
                </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
    </div>
    <?php else: ?>
        <div class="empty-state">No online payment submissions yet.</div>
    <?php endif; ?>
</div>

<div class="footer">
    <p>© Daily Bread Learning Center Inc. — Cashier Dashboard | All changes are logged and visible to Admin</p>
</div>
    <script src="input_restrictions.js"></script>
</body>
</html>
