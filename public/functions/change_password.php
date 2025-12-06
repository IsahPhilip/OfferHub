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
    error_log("change_password.php: Unauthorized access, user_id not set");
    exit;
}

$user_id = (int)$_SESSION['user_id'];

// Sanitize and validate inputs
$currentPassword = $_POST['currentPassword'] ?? '';
$newPassword = $_POST['newPassword'] ?? '';
$confirmPassword = $_POST['confirmPassword'] ?? '';

error_log("change_password.php: Received inputs - user_id: $user_id");

// Validate inputs
if ($currentPassword === '' || $newPassword === '' || $confirmPassword === '') {
    http_response_code(400);
    setAlert('error', 'Error', 'All fields are required');
    echo json_encode(['success' => false, 'message' => 'All fields are required']);
    error_log("change_password.php: Validation failed - Missing required fields");
    exit;
}
// Validate new password strength (e.g., minimum 8 characters, at least one number, one letter)
if (!preg_match('/^(?=.*[A-Za-z])(?=.*\d).{8,}$/', $newPassword)) {
    http_response_code(400);
    setAlert('error', 'Error', 'New password must be at least 8 characters long and include a letter and a number');
    echo json_encode(['success' => false, 'message' => 'New password must be at least 8 characters long and include a letter and a number']);
    error_log("change_password.php: Validation failed - Weak new password for user_id: $user_id");
    exit;
}


// Confirm new password matches
if ($newPassword !== $confirmPassword) {
    http_response_code(400);
    setAlert('error', 'Error', 'New passwords do not match');
    echo json_encode(['success' => false, 'message' => 'New passwords do not match']);
    error_log("change_password.php: Validation failed - Passwords do not match for user_id: $user_id");
    exit;
}

try {
    // Verify current password
    $stmt = $conn->prepare("SELECT password FROM users WHERE userId = ?");
    $stmt->bind_param("i", $user_id);
    $stmt->execute();
    $result = $stmt->get_result();
    $user = $result->fetch_assoc();

    if (!$user || !password_verify($currentPassword, $user['password'])) {
        http_response_code(400);
        setAlert('error', 'Error', 'Current password is incorrect');
        echo json_encode(['success' => false, 'message' => 'Current password is incorrect']);
        error_log("change_password.php: Incorrect current password for user_id: $user_id");
        exit;
    }

    // Update password
    $newPasswordHash = password_hash($newPassword, PASSWORD_DEFAULT);
    $stmt = $conn->prepare("UPDATE users SET password = ?, passwordUpdatedAt = CURRENT_TIMESTAMP WHERE userId = ?");
    $stmt->bind_param("si", $newPasswordHash, $user_id);
    if ($stmt->execute()) {
        setAlert('success', 'Success', 'Password updated successfully');
        echo json_encode(['success' => true, 'message' => 'Password updated successfully']);
        error_log("change_password.php: Password updated successfully for user_id: $user_id");
    } else {
        http_response_code(500);
        setAlert('error', 'Error', 'Failed to update password');
        echo json_encode(['success' => false, 'message' => 'Failed to update password']);
        error_log("change_password.php: Database update failed for user_id: $user_id, Error: " . $stmt->error);
    }
} catch (Exception $e) {
    http_response_code(500);
    setAlert('error', 'Error', 'Database error: ' . $e->getMessage());
    echo json_encode(['success' => false, 'message' => 'Database error: ' . $e->getMessage()]);
    error_log("change_password.php: Database error for user_id: $user_id, Error: " . $e->getMessage());
} finally {
    if (isset($stmt)) {
        $stmt->close();
    }
    $conn->close();
}
exit;
?>