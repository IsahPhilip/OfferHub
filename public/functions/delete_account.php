<?php
session_start();
require __DIR__ . '/../../config/config.php';
require __DIR__ . '/../../functions/alert_helper.php';

// Ensure JSON output for AJAX
header('Content-Type: application/json');

// Check if user is logged in
if ($_SERVER['REQUEST_METHOD'] !== 'POST' || !isset($_SESSION['user_id'])) {
    http_response_code(401);
    setAlert('error', 'Error', 'Unauthorized access');
    echo json_encode(['success' => false, 'message' => 'Unauthorized access']);
    error_log("delete_account.php: Unauthorized access, user_id not set");
    exit;
}

$user_id = (int)$_SESSION['user_id'];

// Sanitize and validate inputs
$password = trim($_POST['deletePassword'] ?? '');

error_log("delete_account.php: Received inputs - user_id: $user_id, password: [hidden]");

// Validate password
if ($password === '') {
    http_response_code(400);
    setAlert('error', 'Error', 'Password is required');
    echo json_encode(['success' => false, 'message' => 'Password is required']);
    error_log("delete_account.php: Validation failed - Missing password for user_id: $user_id");
    exit;
}

try {
    // Verify current password
    $stmt = $conn->prepare("SELECT password FROM users WHERE userId = ? AND deletedAt IS NULL");
    $stmt->bind_param("i", $user_id);
    $stmt->execute();
    $result = $stmt->get_result();
    $user = $result->fetch_assoc();

    if (!$user || !password_verify($password, $user['password'])) {
        http_response_code(400);
        setAlert('error', 'Error', 'Incorrect password');
        echo json_encode(['success' => false, 'message' => 'Incorrect password']);
        error_log("delete_account.php: Incorrect password for user_id: $user_id");
        exit;
    }

    // Mark account as deleted
    $stmt = $conn->prepare("UPDATE users SET deletedAt = CURRENT_TIMESTAMP WHERE userId = ?");
    $stmt->bind_param("i", $user_id);
    if ($stmt->execute()) {
        // Clear session
        session_destroy();
        setAlert('success', 'Success', 'Account deleted successfully');
        echo json_encode(['success' => true, 'message' => 'Account deleted successfully']);
        error_log("delete_account.php: Account deleted successfully for user_id: $user_id");
    } else {
        http_response_code(500);
        setAlert('error', 'Error', 'Failed to delete account');
        echo json_encode(['success' => false, 'message' => 'Failed to delete account']);
        error_log("delete_account.php: Database update failed for user_id: $user_id, Error: " . $stmt->error);
    }
} catch (Exception $e) {
    http_response_code(500);
    setAlert('error', 'Error', 'Database error: ' . $e->getMessage());
    echo json_encode(['success' => false, 'message' => 'Database error: ' . $e->getMessage()]);
    error_log("delete_account.php: Database error for user_id: $user_id, Error: " . $e->getMessage());
} finally {
    if (isset($stmt)) {
        $stmt->close();
    }
    $conn->close();
}
exit;
?>