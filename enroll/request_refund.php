<?php
session_start();
require_once 'db_connection.php';
require_once 'includes_functions.php';
enforcePublicMaintenanceMode($pdo);
ensureStudentIdColumn($pdo);

// Enable error display for debugging
error_reporting(E_ALL);
ini_set('display_errors', 1);

$error = '';
$success = '';
$student = null;
$show_form = false;

$stmt = $pdo->query("SELECT enrollee_id, student_id, first_name, last_name, program_level FROM enrollees WHERE is_archived = 0 OR is_archived IS NULL ORDER BY last_name ASC, first_name ASC");
$students = $stmt->fetchAll(PDO::FETCH_ASSOC);

// Handle student verification
if(isset($_POST['verify_student'])) {
    $student_id = isset($_POST['student_id']) ? (int) $_POST['student_id'] : 0;
    
    $stmt = $pdo->prepare("SELECT * FROM enrollees WHERE enrollee_id = ?");
    $stmt->execute([$student_id]);
    $student = $stmt->fetch(PDO::FETCH_ASSOC);
    
    if($student) {
        $show_form = true;
    } else {
        $error = "❌ Student not found. Please check your Student ID and Last Name.";
    }
}

// Handle refund submission
if(isset($_POST['submit_refund'])) {
    $enrollee_id = $_POST['enrollee_id'];
    $refund_amount = $_POST['refund_amount'];
    $refund_reason = trim($_POST['refund_reason']);
    $student_name = $_POST['student_name'];
    
    // Validate amount
    if($refund_amount <= 0) {
        $error = "❌ Please enter a valid refund amount.";
    } elseif(empty($refund_reason)) {
        $error = "❌ Please provide a reason for the refund.";
    } elseif(!isset($_FILES['refund_letter']) || $_FILES['refund_letter']['error'] != 0) {
        $error = "❌ Please upload a refund request letter.";
    } else {
        // Handle file upload
        $file = $_FILES['refund_letter'];
        $file_ext = strtolower(pathinfo($file['name'], PATHINFO_EXTENSION));
        $file_mime = mime_content_type($file['tmp_name']);
        $allowed = ['png', 'pdf', 'jpg', 'jpeg'];
        $allowed_mimes = ['image/png', 'application/pdf', 'image/jpeg'];
        
        if(!in_array($file_ext, $allowed)) {
            $error = "❌ Invalid file type. Only PNG, PDF, and JPG files are allowed.";
        } elseif(!in_array($file_mime, $allowed_mimes)) {
            $error = "Invalid file format. Only PNG, PDF, and JPG files are allowed.";
        } elseif($file['size'] > 5 * 1024 * 1024) {
            $error = "❌ File is too large. Maximum size is 5MB.";
        } else {
            // Create directory
            $target_dir = "uploads/refund_letters/";
            if(!is_dir($target_dir)) {
                mkdir($target_dir, 0777, true);
            }
            
            // Save file
            $filename = "refund_" . $enrollee_id . "_" . time() . "." . $file_ext;
            $filepath = $target_dir . $filename;
            
            if(move_uploaded_file($file['tmp_name'], $filepath)) {
                // Save to database
                try {
                    $stmt = $pdo->prepare("INSERT INTO refund_requests (enrollee_id, request_date, refund_amount, refund_reason, letter_path, status) VALUES (?, CURDATE(), ?, ?, ?, 'pending')");
                    if($stmt->execute([$enrollee_id, $refund_amount, $refund_reason, $filepath])) {
                        $success = "✅ Refund request submitted successfully! Redirecting to homepage...";
                        // Redirect after 3 seconds
                        header("refresh:3;url=welcome.php");
                    } else {
                        $error = "❌ Database error: " . implode(", ", $stmt->errorInfo());
                    }
                } catch(PDOException $e) {
                    $error = "❌ Database error: " . $e->getMessage();
                }
            } else {
                $error = "❌ Failed to upload file. Please check folder permissions.";
            }
        }
    }
    
    // If error occurred, show form again with the student data
    if($error) {
        $stmt = $pdo->prepare("SELECT * FROM enrollees WHERE enrollee_id = ?");
        $stmt->execute([$enrollee_id]);
        $student = $stmt->fetch(PDO::FETCH_ASSOC);
        $show_form = true;
    }
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Request Refund - Daily Bread Learning Center</title>
    <link rel="icon" type="image/png" href="images/logo.png">
    <style>
        * { margin: 0; padding: 0; box-sizing: border-box; }
        body { font-family: 'Segoe UI', sans-serif; background: #f4f4f4; padding: 20px; }
        
        .container { max-width: 600px; margin: 0 auto; background: white; border-radius: 15px; box-shadow: 0 5px 20px rgba(0,0,0,0.1); overflow: hidden; }
        .header { background: #e74c3c; color: white; padding: 25px; text-align: center; }
        .header h2 { margin: 0; }
        .content { padding: 30px; }
        
        .form-group { margin-bottom: 20px; }
        .form-group label { display: block; margin-bottom: 8px; font-weight: 600; color: #555; }
        .form-group input, .form-group select, .form-group textarea { width: 100%; padding: 12px; border: 1px solid #ddd; border-radius: 8px; font-size: 14px; }
        .form-group input:focus, .form-group select:focus, .form-group textarea:focus { outline: none; border-color: #e74c3c; }
        .form-group input[type="file"] { padding: 10px; }
        
        .btn-submit { background: #e74c3c; color: white; border: none; padding: 12px 25px; border-radius: 8px; cursor: pointer; width: 100%; font-size: 16px; font-weight: bold; }
        .btn-submit:hover { background: #c0392b; }
        .btn-verify { background: #3498db; color: white; border: none; padding: 12px 25px; border-radius: 8px; cursor: pointer; width: 100%; font-size: 16px; font-weight: bold; }
        .btn-verify:hover { background: #2980b9; }
        .action-row { display: flex; gap: 10px; margin-top: 15px; flex-wrap: wrap; }
        .btn-home, .btn-back { flex: 1; min-width: 160px; text-align: center; padding: 11px 16px; border-radius: 8px; text-decoration: none; font-weight: 700; }
        .btn-home { background: #2c3e50; color: white; }
        .btn-back { background: #ecf0f1; color: #2c3e50; }
        
        .success { background: #d4edda; color: #155724; padding: 15px; border-radius: 8px; margin-bottom: 20px; border-left: 4px solid #28a745; text-align: center; }
        .error { background: #f8d7da; color: #721c24; padding: 15px; border-radius: 8px; margin-bottom: 20px; border-left: 4px solid #dc3545; text-align: center; }
        
        .info-box { background: #fef5e8; padding: 15px; border-radius: 8px; margin-top: 20px; border-left: 4px solid #e74c3c; }
        .student-info { background: #e8f4fd; padding: 15px; border-radius: 8px; margin-bottom: 20px; border-left: 4px solid #3498db; }
        .back-link { text-align: center; margin-top: 20px; }
        .back-link a { color: #e74c3c; text-decoration: none; }
        .autocomplete-container { position: relative; width: 100%; }
        .autocomplete-list { position: absolute; top: 100%; left: 0; right: 0; background: white; border: 1px solid #ddd; border-top: none; border-radius: 0 0 8px 8px; box-shadow: 0 4px 8px rgba(0,0,0,0.1); display: none; max-height: 240px; overflow-y: auto; z-index: 1000; }
        .autocomplete-list div { border-bottom: 1px solid #f0f0f0; cursor: pointer; padding: 12px; }
        .autocomplete-list div:hover { background: #e8f4fd; }
        .autocomplete-list small { color: #777; font-size: 12px; }
        .selected-student-info { background: #e8f4fd; border-left: 4px solid #3498db; border-radius: 8px; display: none; margin-bottom: 20px; padding: 12px; }
        
        .footer { background: #2c3e50; color: white; text-align: center; padding: 20px; font-size: 12px; }
        .note { font-size: 12px; color: #666; margin-top: 5px; }
    </style>
</head>
<body>
<div class="container">
    <div class="header">
        <h2>📄 Request Refund</h2>
    </div>
    
    <div class="content">
        <?php if($success): ?>
            <div class="success">
                <strong>✓ <?php echo $success; ?></strong>
                <p style="margin-top: 10px; font-size: 13px;">You will be redirected to the homepage in 3 seconds...</p>
            </div>
            <div class="back-link">
                <a href="welcome.php">Click here if not redirected</a>
            </div>
            
        <?php elseif($show_form && $student): ?>
            <!-- Student Info Display -->
            <div class="student-info">
                <strong>📋 Student Information</strong><br>
                Student ID: <?php echo htmlspecialchars(getStudentDisplayId($student)); ?><br>
                Name: <?php echo htmlspecialchars($student['first_name'] . ' ' . $student['last_name']); ?><br>
                Program: <?php echo $student['program_level']; ?>
            </div>
            
            <?php if($error): ?>
                <div class="error"><?php echo $error; ?></div>
            <?php endif; ?>
            
            <form method="POST" enctype="multipart/form-data">
                <input type="hidden" name="enrollee_id" value="<?php echo $student['enrollee_id']; ?>">
                <input type="hidden" name="student_name" value="<?php echo htmlspecialchars($student['first_name'] . ' ' . $student['last_name']); ?>">
                
                <div class="form-group">
                    <label>Refund Amount (PHP) *</label>
                    <input type="number" name="refund_amount" step="0.01" required placeholder="Enter amount to refund">
                    <div class="note">Enter the amount you want to refund.</div>
                </div>
                
                <div class="form-group">
                    <label>Reason for Refund *</label>
                    <textarea name="refund_reason" rows="4" required placeholder="Please explain why you are requesting a refund..."></textarea>
                </div>
                
                <div class="form-group">
                    <label>Upload Refund Request Letter *</label>
                    <input type="file" name="refund_letter" accept=".png,.pdf,.jpg,.jpeg" required>
                    <div class="note">Accepted formats: PNG, PDF, JPG (Max 5MB)</div>
                </div>
                
                <button type="submit" name="submit_refund" class="btn-submit">Submit Refund Request</button>
            </form>
            <div class="action-row">
                <a href="request_refund.php" class="btn-back">Back to Student Search</a>
                <a href="welcome.php" class="btn-home">Home</a>
            </div>
            
            <div class="info-box">
                <strong>⚠️ Important Notes:</strong><br>
                • Refund requests require a written letter explaining the reason<br>
                • Your request will be reviewed by the Registrar<br>
                • Processing may take 3-5 business days
            </div>
            
        <?php else: ?>
            <!-- Student Verification Form -->
            <div class="info-box" style="margin-bottom: 20px;">
                <strong>📌 How to Request a Refund:</strong><br>
                1. Enter your Student ID and Last Name below<br>
                2. Fill out the refund request form<br>
                3. Upload your refund request letter<br>
                4. Submit for review
            </div>
            
            <?php if($error): ?>
                <div class="error"><?php echo $error; ?></div>
            <?php endif; ?>
            
            <form method="POST" id="verifyStudentForm">
                <input type="hidden" name="student_id" id="selected_student_id" value="">
                <div class="form-group">
                    <label>Search Student Name *</label>
                    <div class="autocomplete-container">
                        <input type="text" id="student_name_input" required placeholder="Type student name, ID, or program..." autocomplete="off">
                        <div id="autocomplete-list" class="autocomplete-list"></div>
                    </div>
                    <div class="note">Choose a student from the suggestions to continue.</div>
                </div>
                <div id="selectedStudentInfo" class="selected-student-info"></div>
                <button type="submit" name="verify_student" class="btn-verify">🔍 Verify Student</button>
            </form>
            
            <div class="back-link">
                <a href="welcome.php">← Back to Homepage</a>
            </div>
            
        <?php endif; ?>
    </div>
    
    <div class="footer">
        <p>© Daily Bread Learning Center Inc. — Refund Request System</p>
    </div>
</div>
<script>
const students = <?php echo json_encode($students); ?>;
const studentInput = document.getElementById('student_name_input');
const autocompleteList = document.getElementById('autocomplete-list');
const selectedStudentId = document.getElementById('selected_student_id');
const selectedStudentInfo = document.getElementById('selectedStudentInfo');
const verifyStudentForm = document.getElementById('verifyStudentForm');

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

function showSuggestions() {
    if (!studentInput || !autocompleteList) return;

    const inputValue = studentInput.value.toLowerCase().trim();
    autocompleteList.innerHTML = '';
    autocompleteList.style.display = 'none';
    selectedStudentId.value = '';
    selectedStudentInfo.style.display = 'none';

    if (inputValue.length < 1) return;

    const matches = students.filter(function(student) {
        const fullName = `${student.first_name} ${student.last_name}`.toLowerCase();
        const reverseName = `${student.last_name}, ${student.first_name}`.toLowerCase();
        return fullName.includes(inputValue) ||
            reverseName.includes(inputValue) ||
            String(student.enrollee_id).includes(inputValue) ||
            String(student.student_id || '').toLowerCase().includes(inputValue.toLowerCase()) ||
            String(student.program_level).toLowerCase().includes(inputValue);
    }).slice(0, 10);

    if (matches.length > 0) {
        autocompleteList.style.display = 'block';
        matches.forEach(function(match) {
            const div = document.createElement('div');
            div.innerHTML = `<strong>${escapeHtml(match.first_name)} ${escapeHtml(match.last_name)}</strong><br>
                <small>ID: ${escapeHtml(match.student_id || String(match.enrollee_id).padStart(6, '0'))} | Program: ${escapeHtml(match.program_level)}</small>`;
            div.addEventListener('click', function() {
                selectStudent(match);
            });
            autocompleteList.appendChild(div);
        });
    }
}

function selectStudent(student) {
    studentInput.value = `${student.first_name} ${student.last_name}`;
    selectedStudentId.value = student.enrollee_id;
    selectedStudentInfo.innerHTML = `<strong>Selected Student:</strong><br>
        ID: ${escapeHtml(student.student_id || String(student.enrollee_id).padStart(6, '0'))}<br>
        Name: ${escapeHtml(student.first_name)} ${escapeHtml(student.last_name)}<br>
        Program: ${escapeHtml(student.program_level)}`;
    selectedStudentInfo.style.display = 'block';
    autocompleteList.style.display = 'none';
}

if (studentInput) {
    studentInput.addEventListener('input', showSuggestions);
    studentInput.addEventListener('focus', showSuggestions);
}

if (verifyStudentForm) {
    verifyStudentForm.addEventListener('submit', function(event) {
        if (!selectedStudentId.value) {
            alert('Please choose a student from the suggestions.');
            event.preventDefault();
        }
    });
}

document.addEventListener('click', function(event) {
    if (!studentInput || !autocompleteList) return;
    if (event.target !== studentInput && !autocompleteList.contains(event.target)) {
        autocompleteList.style.display = 'none';
    }
});
</script>
    <script src="input_restrictions.js"></script>
</body>
</html>
