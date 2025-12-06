<?php
session_start();
require __DIR__ . '/../../config/config.php';

// Ensure JSON output
header('Content-Type: application/json');

// Check if user is logged in
if (!isset($_SESSION['user_id'])) {
    http_response_code(401);
    echo json_encode(['success' => false, 'message' => 'Unauthorized access']);
    error_log("get_notifications.php: Unauthorized access, user_id not set");
    exit;
}

$user_id = (int)$_SESSION['user_id'];

try {
    $stmt = $conn->prepare("SELECT emailNotifications, pushNotifications, smsNotifications, promoNotifications FROM users WHERE userId = ?");
    $stmt->bind_param("i", $user_id);
    $stmt->execute();
    $result = $stmt->get_result();
    $user = $result->fetch_assoc();

    if (!$user) {
        http_response_code(404);
        echo json_encode(['success' => false, 'message' => 'User not found']);
        error_log("get_notifications.php: User not found for user_id: $user_id");
        exit;
    }

    echo json_encode([
        'success' => true,
        'data' => [
            'emailNotifications' => (bool)$user['emailNotifications'],
            'pushNotifications' => (bool)$user['pushNotifications'],
            'smsNotifications' => (bool)$user['smsNotifications'],
            'promoNotifications' => (bool)$user['promoNotifications']
        ]
    ]);
    error_log("get_notifications.php: Notification settings fetched for user_id: $user_id");
} catch (Exception $e) {
    http_response_code(500);
    echo json_encode(['success' => false, 'message' => 'Database error: ' . $e->getMessage()]);
    error_log("get_notifications.php: Database error for user_id: $user_id, Error: " . $e->getMessage());
} finally {
    if (isset($stmt)) {
        $stmt->close();
    }
    $conn->close();
}
?>