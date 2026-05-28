<?php
session_start();
require_once 'db_connection.php';
require_once 'includes_functions.php';
if (isset($_SESSION['user_id'])) {
    logActivity($pdo, $_SESSION['user_id'], 'LOGOUT', 'User logged out');
}
session_destroy();
header("Location: welcome.php");
exit();
?>
