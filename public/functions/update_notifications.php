<?php
session_start();
require __DIR__ . '/../../config/config.php';
require __DIR__ . '/../../functions/alert_helper.php';

// Ensure JSON output
header('Content-Type: application/json');

// Check if user is logged in
if ($_SERVER['REQUEST_METHOD'] !== 'POST' || !isset($_SESSION['user_id'])) {
    http_response_code(401);
    setAlert('error', 'Error', 'Unauthorized access');
    echo json_encode(['success' => false, 'message' => 'Unauthorized access']);
    error_log("update_notifications.php: Unauthorized access, user_id not set");
    exit;
}

$user_id = (int)$_SESSION['user_id'];

// Sanitize and validate inputs
$emailNotifications = isset($_POST['emailNotifications']) ? (int)$_POST['emailNotifications'] : 0;
$pushNotifications = isset($_POST['pushNotifications']) ? (int)$_POST['pushNotifications'] : 0;
$smsNotifications = isset($_POST['smsNotifications']) ? (int)$_POST['smsNotifications'] : 0;
$promoNotifications = isset($_POST['promoNotifications']) ? (int)$_POST['promoNotifications'] : 0;

// Ensure values are 0 or 1
$emailNotifications = ($emailNotifications === 1) ? 1 : 0;
$pushNotifications = ($pushNotifications === 1) ? 1 : 0;
$smsNotifications = ($smsNotifications === 1) ? 1 : 0;
$promoNotifications = ($promoNotifications === 1) ? 1 : 0;

error_log("update_notifications.php: Received inputs - user_id: $user_id, emailNotifications: $emailNotifications, pushNotifications: $pushNotifications, smsNotifications: $smsNotifications, promoNotifications: $promoNotifications");

try {
    $stmt = $conn->prepare("UPDATE users SET emailNotifications = ?, pushNotifications = ?, smsNotifications = ?, promoNotifications = ? WHERE userId = ?");
    $stmt->bind_param("iiiii", $emailNotifications, $pushNotifications, $smsNotifications, $promoNotifications, $user_id);
    
    if ($stmt->execute()) {
        setAlert('success', 'Success', 'Notification settings updated successfully');
        echo json_encode(['success' => true, 'message' => 'Notification settings updated successfully']);
        error_log("update_notifications.php: Notification settings updated successfully for user_id: $user_id");
    } else {
        http_response_code(500);
        setAlert('error', 'Error', 'Failed to update notification settings');
        echo json_encode(['success' => false, 'message' => 'Failed to update notification settings']);
        error_log("update_notifications.php: Database update failed for user_id: $user_id, Error: " . $stmt->error);
    }
} catch (Exception $e) {
    http_response_code(500);
    setAlert('error', 'Error', 'Database error: ' . $e->getMessage());
    echo json_encode(['success' => false, 'message' => 'Database error: ' . $e->getMessage()]);
    error_log("update_notifications.php: Database error for user_id: $user_id, Error: " . $e->getMessage());
} finally {
    if (isset($stmt)) {
        $stmt->close();
    }
    $conn->close();
}
?>