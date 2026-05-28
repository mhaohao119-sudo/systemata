<?php
session_start();
require_once 'db_connection.php';
require_once 'includes_functions.php';
requireRole(['admin', 'registrar', 'cashier'], $pdo);
ensureCoreSchema($pdo);

$role = $_SESSION['role'] ?? '';
$report_options = [
    'enrollment' => 'Enrollment',
    'payments' => 'Payments',
    'audit_logs' => 'Audit Logs',
    'employee_activities' => 'Employee Activities',
    'student_records' => 'Student Records'
];

if ($role === 'cashier') {
    $report_options = [
        'payments' => 'Payments',
        'audit_logs' => 'Payment Audit Trail'
    ];
}

$type = $_GET['type'] ?? array_key_first($report_options);
if (!isset($report_options[$type])) {
    $type = array_key_first($report_options);
}

$date_from = $_GET['date_from'] ?? '';
$date_to = $_GET['date_to'] ?? '';
$format = $_GET['format'] ?? '';
$params = [];
$where_dates = '';

function sendReportJson($payload, $status = 200) {
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode($payload);
    exit();
}

function isReportDate($value) {
    if ($value === '') {
        return true;
    }

    $date = DateTime::createFromFormat('Y-m-d', $value);
    return $date && $date->format('Y-m-d') === $value;
}

if (!in_array($format, ['', 'json', 'csv', 'excel', 'pdf'], true)) {
    $format = '';
}

if (!isReportDate($date_from) || !isReportDate($date_to)) {
    error_log("Invalid report date filter: type={$type} from={$date_from} to={$date_to}");
    if ($format === 'json') {
        sendReportJson(['ok' => false, 'message' => 'Invalid report date filter.'], 400);
    }
    $date_from = '';
    $date_to = '';
}

function addDateFilter(&$where_dates, &$params, $column, $date_from, $date_to) {
    if ($date_from !== '') {
        $where_dates .= " AND DATE($column) >= ?";
        $params[] = $date_from;
    }
    if ($date_to !== '') {
        $where_dates .= " AND DATE($column) <= ?";
        $params[] = $date_to;
    }
}

$columns_by_type = [
    'enrollment' => [
        'report_date' => 'Enrollment Date',
        'student_id' => 'Student ID',
        'student_name' => 'Student Name',
        'program_level' => 'Program Level',
        'enrollment_status' => 'Enrollment Status',
        'payment_plan' => 'Payment Plan',
        'payment_amount' => 'Total Fee',
        'payment_status' => 'Payment Status',
        'qualification_status' => 'Qualification Status',
        'requirements_status' => 'Requirements Status'
    ],
    'payments' => [
        'report_date' => 'Payment Date',
        'student_id' => 'Student ID',
        'student_name' => 'Student Name',
        'or_number' => 'OR Number',
        'amount_paid' => 'Amount Paid',
        'payment_method' => 'Payment Method',
        'payment_reference' => 'Reference',
        'balance' => 'Balance',
        'payment_status' => 'Payment Status',
        'processed_by' => 'Processed By'
    ],
    'audit_logs' => [
        'report_date' => 'Timestamp',
        'user_name' => 'User',
        'action' => 'Action',
        'module' => 'Module',
        'record_id' => 'Record ID',
        'details' => 'Details',
        'ip_address' => 'IP Address'
    ],
    'employee_activities' => [
        'report_date' => 'Timestamp',
        'employee_name' => 'Employee',
        'role' => 'Role',
        'action' => 'Action',
        'module' => 'Module',
        'record_id' => 'Record ID',
        'details' => 'Details'
    ],
    'student_records' => [
        'report_date' => 'Created Date',
        'student_id' => 'Student ID',
        'last_name' => 'Last Name',
        'first_name' => 'First Name',
        'middle_name' => 'Middle Name',
        'program_level' => 'Program Level',
        'enrollment_status' => 'Enrollment Status',
        'qualification_status' => 'Qualification Status',
        'payment_status' => 'Payment Status',
        'address' => 'Address'
    ]
];

switch ($type) {
    case 'payments':
        addDateFilter($where_dates, $params, 'pt.payment_date', $date_from, $date_to);
        $sql = "SELECT pt.payment_date AS report_date,
                       e.student_id,
                       CONCAT(e.last_name, ', ', e.first_name) AS student_name,
                       COALESCE(NULLIF(pt.receipt_number, ''), pt.payment_reference, CONCAT('TXN-', pt.transaction_id)) AS or_number,
                       CASE WHEN pt.payment_type = 'Refund' THEN 0 ELSE pt.payment_amount END AS amount_paid,
                       pt.payment_method,
                       pt.payment_reference,
                       GREATEST(e.payment_amount - COALESCE((
                           SELECT SUM(CASE
                               WHEN p2.payment_type = 'Refund' THEN -ABS(COALESCE(NULLIF(p2.refund_amount, 0), ABS(p2.payment_amount)))
                               WHEN p2.payment_verified = 1 THEN p2.payment_amount
                               ELSE 0
                           END)
                           FROM payment_transactions p2
                           WHERE p2.enrollee_id = e.enrollee_id
                             AND p2.created_at <= pt.created_at
                       ), 0), 0) AS balance,
                       COALESCE(pt.payment_status, e.payment_status) AS payment_status,
                       pt.processed_by
                FROM payment_transactions pt
                JOIN enrollees e ON e.enrollee_id = pt.enrollee_id
                WHERE pt.payment_type <> 'Refund' $where_dates
                ORDER BY pt.payment_date DESC, pt.created_at DESC";
        break;
    case 'audit_logs':
        addDateFilter($where_dates, $params, 'al.created_at', $date_from, $date_to);
        $payment_only = $role === 'cashier' ? " AND (al.action LIKE '%PAYMENT%' OR al.table_name IN ('payment_transactions','refund_requests'))" : '';
        $sql = "SELECT al.created_at AS report_date,
                       COALESCE(u.employee_name, u.full_name, u.username, 'System') AS user_name,
                       al.action,
                       al.table_name AS module,
                       al.record_id,
                       COALESCE(al.new_data, al.old_data, '') AS details,
                       al.ip_address
                FROM audit_log al
                LEFT JOIN users u ON u.user_id = al.user_id
                WHERE 1=1 $where_dates $payment_only
                ORDER BY al.created_at DESC";
        break;
    case 'employee_activities':
        addDateFilter($where_dates, $params, 'al.created_at', $date_from, $date_to);
        $sql = "SELECT al.created_at AS report_date,
                       COALESCE(u.employee_name, u.full_name, u.username) AS employee_name,
                       u.role,
                       al.action,
                       al.table_name AS module,
                       al.record_id,
                       COALESCE(al.new_data, al.old_data, '') AS details
                FROM audit_log al
                JOIN users u ON u.user_id = al.user_id
                WHERE u.role IN ('admin','registrar','cashier','staff') $where_dates
                ORDER BY al.created_at DESC";
        break;
    case 'student_records':
        addDateFilter($where_dates, $params, 'e.created_at', $date_from, $date_to);
        $sql = "SELECT e.created_at AS report_date, e.student_id, e.last_name, e.first_name, e.middle_name,
                       e.program_level, e.enrollment_status, e.qualification_status, e.payment_status, e.address
                FROM enrollees e
                WHERE (e.is_archived = 0 OR e.is_archived IS NULL) $where_dates
                ORDER BY e.last_name ASC, e.first_name ASC";
        break;
    case 'enrollment':
    default:
        addDateFilter($where_dates, $params, 'e.created_at', $date_from, $date_to);
        $sql = "SELECT e.created_at AS report_date, e.student_id, CONCAT(e.last_name, ', ', e.first_name) AS student_name,
                       e.program_level, e.enrollment_status, e.payment_plan, e.payment_amount,
                       e.payment_status, e.qualification_status, e.requirements_status
                FROM enrollees e
                WHERE (e.is_archived = 0 OR e.is_archived IS NULL) $where_dates
                ORDER BY e.created_at DESC";
        break;
}

$columns = $columns_by_type[$type];
try {
    error_log("Generating report: type={$type} from=" . ($date_from ?: 'start') . " to=" . ($date_to ?: 'today') . " user=" . ($_SESSION['username'] ?? 'unknown'));
    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
} catch (Exception $e) {
    error_log("Report generation failed: type={$type} error=" . $e->getMessage());
    if ($format === 'json') {
        sendReportJson([
            'ok' => false,
            'message' => 'Unable to load report data.'
        ], 500);
    }
    $rows = [];
}
$filename = strtolower(str_replace(' ', '_', $report_options[$type])) . '_' . date('Ymd_His');

if ($format === 'json') {
    sendReportJson([
        'ok' => true,
        'type' => $type,
        'title' => $report_options[$type],
        'date_from' => $date_from,
        'date_to' => $date_to,
        'generated_at' => date('Y-m-d H:i:s'),
        'columns' => $columns,
        'rows' => $rows
    ]);
}

if ($format === 'csv') {
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="' . $filename . '.csv"');
    $out = fopen('php://output', 'w');
    fputcsv($out, array_values($columns));
    foreach ($rows as $row) {
        fputcsv($out, array_map(fn($key) => $row[$key] ?? '', array_keys($columns)));
    }
    fclose($out);
    exit();
}

if ($format === 'excel') {
    header('Content-Type: application/vnd.ms-excel; charset=utf-8');
    header('Content-Disposition: attachment; filename="' . $filename . '.xls"');
}

$print_mode = $format === 'pdf';
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Reports - Daily Bread Learning Center</title>
    <link rel="icon" type="image/png" href="images/logo.png">
    <style>
        * { box-sizing: border-box; margin: 0; padding: 0; }
        body { font-family: 'Segoe UI', sans-serif; background: #f4f6f8; color: #2c3e50; }
        .header { background: #2c3e50; color: white; padding: 16px 20px; display: flex; justify-content: space-between; align-items: center; gap: 12px; flex-wrap: wrap; }
        .header a, .btn { color: white; text-decoration: none; border-radius: 5px; padding: 9px 14px; background: #3498db; display: inline-block; border: 0; cursor: pointer; }
        .container { max-width: 1400px; margin: 0 auto; padding: 20px; }
        .panel { background: white; padding: 18px; border-radius: 8px; box-shadow: 0 2px 8px rgba(0,0,0,.08); margin-bottom: 20px; }
        .filters { display: flex; gap: 12px; flex-wrap: wrap; align-items: end; }
        label { display: block; font-size: 13px; font-weight: 700; margin-bottom: 5px; }
        select, input { padding: 9px 10px; border: 1px solid #d9dee3; border-radius: 5px; min-width: 170px; }
        table { width: 100%; border-collapse: collapse; background: white; font-size: 13px; }
        th, td { padding: 10px; border: 1px solid #e6eaee; text-align: left; vertical-align: top; }
        th { background: #34495e; color: white; position: sticky; top: 0; }
        .table-wrap { overflow: auto; max-height: 70vh; }
        .actions { display: flex; gap: 8px; flex-wrap: wrap; margin-top: 12px; }
        .empty-cell { text-align: center; color: #607080; padding: 20px; }
        .error-message { display: none; background: #f8d7da; color: #721c24; padding: 10px 12px; border-radius: 5px; margin-top: 12px; }
        @media print { .header, .panel.filters-panel, .actions { display: none; } body { background: white; } .container { max-width: none; padding: 0; } .table-wrap { max-height: none; overflow: visible; } th { position: static; } }
    </style>
</head>
<body>
<?php if (!$format || $format === 'pdf'): ?>
<div class="header">
    <h2 id="pageTitle"><?php echo htmlspecialchars($report_options[$type]); ?> Report</h2>
    <div>
        <a href="<?php echo $role === 'admin' ? 'admin_dashboard.php' : ($role === 'registrar' ? 'registrar_dashboard.php' : 'cashier_dashboard.php'); ?>">Back to Dashboard</a>
        <a href="logout.php" style="background:#e74c3c;">Logout</a>
    </div>
</div>
<?php endif; ?>
<main class="container">
    <?php if (!$format): ?>
    <section class="panel filters-panel">
        <form id="reportFilters" class="filters" method="GET">
            <div>
                <label>Report Type</label>
                <select name="type" id="reportType">
                    <?php foreach ($report_options as $key => $label): ?>
                        <option value="<?php echo htmlspecialchars($key); ?>" <?php echo $type === $key ? 'selected' : ''; ?>><?php echo htmlspecialchars($label); ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div><label>Date From</label><input type="date" name="date_from" id="dateFrom" value="<?php echo htmlspecialchars($date_from); ?>"></div>
            <div><label>Date To</label><input type="date" name="date_to" id="dateTo" value="<?php echo htmlspecialchars($date_to); ?>"></div>
            <button class="btn" type="submit">Generate</button>
        </form>
        <div id="reportError" class="error-message"></div>
        <div class="actions">
            <a class="btn export-link" data-format="csv" href="?type=<?php echo urlencode($type); ?>&date_from=<?php echo urlencode($date_from); ?>&date_to=<?php echo urlencode($date_to); ?>&format=csv">Download CSV</a>
            <a class="btn export-link" data-format="excel" style="background:#27ae60;" href="?type=<?php echo urlencode($type); ?>&date_from=<?php echo urlencode($date_from); ?>&date_to=<?php echo urlencode($date_to); ?>&format=excel">Download Excel</a>
            <a class="btn export-link" data-format="pdf" style="background:#8e44ad;" target="_blank" href="?type=<?php echo urlencode($type); ?>&date_from=<?php echo urlencode($date_from); ?>&date_to=<?php echo urlencode($date_to); ?>&format=pdf">PDF / Print</a>
            <button class="btn" style="background:#7f8c8d;" onclick="window.print()">Print</button>
        </div>
    </section>
    <?php endif; ?>

    <section class="panel">
        <h3 id="reportTitle" style="margin-bottom:12px;"><?php echo htmlspecialchars($report_options[$type]); ?> Report</h3>
        <p id="reportMeta" style="margin-bottom:12px; color:#607080;">Generated <?php echo date('Y-m-d H:i:s'); ?><?php echo $date_from || $date_to ? ' | Filter: ' . htmlspecialchars($date_from ?: 'start') . ' to ' . htmlspecialchars($date_to ?: 'today') : ''; ?></p>
        <div class="table-wrap">
            <table id="reportTable">
                <thead>
                    <tr>
                        <?php foreach ($columns as $label): ?>
                            <th><?php echo htmlspecialchars($label); ?></th>
                        <?php endforeach; ?>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($rows as $row): ?>
                        <tr>
                            <?php foreach (array_keys($columns) as $key): ?>
                                <td><?php echo htmlspecialchars((string)($row[$key] ?? '')); ?></td>
                            <?php endforeach; ?>
                        </tr>
                    <?php endforeach; ?>
                    <?php if (!$rows): ?><tr><td class="empty-cell" colspan="<?php echo count($columns); ?>">No records found.</td></tr><?php endif; ?>
                </tbody>
            </table>
        </div>
    </section>
</main>
<?php if (!$format): ?>
<script>
(function() {
    const form = document.getElementById('reportFilters');
    const errorBox = document.getElementById('reportError');
    const table = document.getElementById('reportTable');
    const title = document.getElementById('reportTitle');
    const pageTitle = document.getElementById('pageTitle');
    const meta = document.getElementById('reportMeta');
    const generateButton = form.querySelector('button[type="submit"]');
    let lastGeneratedParams = new URLSearchParams();
    lastGeneratedParams.set('type', <?php echo json_encode($type); ?>);
    lastGeneratedParams.set('date_from', <?php echo json_encode($date_from); ?>);
    lastGeneratedParams.set('date_to', <?php echo json_encode($date_to); ?>);

    function escapeHtml(value) {
        return String(value ?? '').replace(/[&<>"']/g, function(char) {
            return {'&':'&amp;', '<':'&lt;', '>':'&gt;', '"':'&quot;', "'":'&#039;'}[char];
        });
    }

    function filteredParams(format) {
        const params = new URLSearchParams();
        params.set('type', document.getElementById('reportType').value);
        params.set('date_from', document.getElementById('dateFrom').value);
        params.set('date_to', document.getElementById('dateTo').value);
        if (format) {
            params.set('format', format);
        }
        return params;
    }

    function updateExportLinks() {
        document.querySelectorAll('.export-link').forEach(function(link) {
            const params = new URLSearchParams(lastGeneratedParams);
            params.set('format', link.dataset.format);
            link.href = '?' + params.toString();
        });
    }

    function renderReport(data) {
        if (!data || !data.columns || !Array.isArray(data.rows)) {
            throw new Error('Report response is missing table data.');
        }

        const columnKeys = Object.keys(data.columns);
        table.querySelector('thead').innerHTML = '<tr>' + columnKeys.map(function(key) {
            return '<th>' + escapeHtml(data.columns[key]) + '</th>';
        }).join('') + '</tr>';

        if (!data.rows.length) {
            table.querySelector('tbody').innerHTML = '<tr><td class="empty-cell" colspan="' + columnKeys.length + '">No records found.</td></tr>';
        } else {
            table.querySelector('tbody').innerHTML = data.rows.map(function(row) {
                return '<tr>' + columnKeys.map(function(key) {
                    return '<td>' + escapeHtml(row[key]) + '</td>';
                }).join('') + '</tr>';
            }).join('');
        }

        title.textContent = data.title + ' Report';
        pageTitle.textContent = data.title + ' Report';
        meta.textContent = 'Generated ' + data.generated_at + ((data.date_from || data.date_to) ? ' | Filter: ' + (data.date_from || 'start') + ' to ' + (data.date_to || 'today') : '');
        lastGeneratedParams = filteredParams();
        updateExportLinks();
    }

    updateExportLinks();

    form.addEventListener('submit', function(event) {
        event.preventDefault();
        errorBox.style.display = 'none';
        generateButton.disabled = true;
        generateButton.textContent = 'Generating...';

        const params = filteredParams('json');
        fetch('reports.php?' + params.toString(), {headers: {'Accept': 'application/json'}})
            .then(function(response) {
                if (!response.ok) {
                    throw new Error('Report request failed with status ' + response.status);
                }
                return response.json();
            })
            .then(function(data) {
                if (!data.ok) {
                    throw new Error(data.message || 'Report generation failed.');
                }
                window.history.replaceState(null, '', '?' + filteredParams().toString());
                renderReport(data);
            })
            .catch(function(error) {
                console.error('Report generation error:', error);
                errorBox.textContent = 'Unable to load report data. Please try again.';
                errorBox.style.display = 'block';
            })
            .finally(function() {
                generateButton.disabled = false;
                generateButton.textContent = 'Generate';
            });
    });
})();
</script>
<?php endif; ?>
<?php if ($print_mode): ?>
<script>window.addEventListener('load', function() { window.print(); });</script>
<?php endif; ?>
</body>
</html>
