<?php
session_start();
require_once __DIR__ . '/../../config/config.php';
require_once __DIR__ . '/../middleware/auth.php';
require_once __DIR__ . '/../functions/permissions.php';

header('Content-Type: application/json');
$response = ['status' => 'error', 'message' => ''];

try {
    $input = json_decode(file_get_contents('php://input'), true);
    if (!$input || !isset($input['csrf_token']) || !verifyCsrfToken($input['csrf_token'])) {
        throw new Exception('Invalid CSRF token');
    }
    if (!isSuperAdmin() && !hasPermission('manage_orders')) {
        throw new Exception('Permission denied');
    }
    $orderId = intval($input['orderId']);
    $status = htmlspecialchars(trim($input['status']));
    if (!$orderId || !$status) {
        throw new Exception('Missing required fields');
    }

    $query = "INSERT INTO order_tracking (orderId, status, createdAt, notes) VALUES (?, ?, NOW(), ?)";
    $stmt = mysqli_prepare($conn, $query);
    $notes = 'Status updated by admin';
    mysqli_stmt_bind_param($stmt, 'iss', $orderId, $status, $notes);
    mysqli_stmt_execute($stmt);
    mysqli_stmt_close($stmt);

    $query = "UPDATE orders SET status = ? WHERE orderId = ?";
    $stmt = mysqli_prepare($conn, $query);
    mysqli_stmt_bind_param($stmt, 'si', $status, $orderId);
    mysqli_stmt_execute($stmt);
    mysqli_stmt_close($stmt);

    $response['status'] = 'success';
    $response['message'] = 'Tracking status updated';
} catch (Exception $e) {
    $response['message'] = $e->getMessage();
}
echo json_encode($response);
?>