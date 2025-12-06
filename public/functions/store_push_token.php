<?php
session_start();
require_once __DIR__ . '/../../config/config.php';

header('Content-Type: application/json');

if (!isset($_SESSION['user_id'])) {
    http_response_code(401);
    echo json_encode(['success' => false, 'message' => 'Unauthorized']);
    error_log("store_push_token.php: Unauthorized access, user_id not set");
    exit;
}

$user_id = (int)$_SESSION['user_id'];
$pushToken = trim($_POST['pushToken'] ?? '');

if ($pushToken === '') {
    http_response_code(400);
    echo json_encode(['success' => false, 'message' => 'Invalid token']);
    error_log("store_push_token.php: Invalid token for user_id: $user_id");
    exit;
}

$query = "UPDATE users SET pushToken = ? WHERE userId = ?";
$stmt = mysqli_prepare($conn, $query);
mysqli_stmt_bind_param($stmt, 'si', $pushToken, $user_id);
$success = mysqli_stmt_execute($stmt);
mysqli_stmt_close($stmt);

if ($success) {
    echo json_encode(['success' => true, 'message' => 'Push token stored']);
    error_log("store_push_token.php: Push token stored for user_id: $user_id");
} else {
    http_response_code(500);
    echo json_encode(['success' => false, 'message' => 'Database error']);
    error_log("store_push_token.php: Database error for user_id: $user_id");
}
?>