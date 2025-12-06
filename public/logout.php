<?php
session_start();
require __DIR__ . '../../config/config.php';

if (isset($_SESSION['user_id'])){
    $user_id = mysqli_real_escape_string($conn, $_SESSION['user_id']);
    
    // Clear all session variables
    session_unset();
    
    // Destroy the session
    session_destroy();
}

// Redirect to login page
header("Location: ../index.php");
exit();
?>