<?php
session_start();
require_once __DIR__ . '/../../config/config.php';
require_once __DIR__ . '/../middleware/auth.php';
require_once __DIR__ . '/../functions/permissions.php';
require_once __DIR__ . '/../../vendor/autoload.php';

use PHPMailer\PHPMailer\PHPMailer;

header('Content-Type: application/json');
$response = ['status' => 'error', 'message' => ''];

try {
    $input = json_decode(file_get_contents('php://input'), true);
    if (!$input || !isset($input['csrf_token']) || !verifyCsrfToken($input['csrf_token'])) {
        throw new Exception('Invalid CSRF token');
    }
    if (!isSuperAdmin() && !hasPermission('manage_drivers')) {
        throw new Exception('Permission denied');
    }
    $driverId = intval($input['driverId']);
    $phone = filter_var($input['phone'], FILTER_SANITIZE_STRING);
    $message = htmlspecialchars(trim($input['message']));
    $orderId = intval($input['orderId']);
    if (!$driverId || !$phone || !$message || !$orderId) {
        throw new Exception('Missing required fields');
    }

    // Placeholder for SMS integration (e.g., Twilio)
    // For now, log the message
    $query = "INSERT INTO driver_messages (driverId, orderId, message, createdAt) VALUES (?, ?, ?, NOW())";
    $stmt = mysqli_prepare($conn, $query);
    mysqli_stmt_bind_param($stmt, 'iis', $driverId, $orderId, $message);
    mysqli_stmt_execute($stmt);
    mysqli_stmt_close($stmt);

    $response['status'] = 'success';
    $response['message'] = 'Message logged for driver (SMS integration pending)';
} catch (Exception $e) {
    $response['message'] = $e->getMessage();
}
echo json_encode($response);
?>