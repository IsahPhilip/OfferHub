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
    if (!isSuperAdmin() && !hasPermission('manage_drivers')) {
        throw new Exception('Permission denied');
    }
    $orderId = intval($input['orderId']);
    if (!$orderId) {
        throw new Exception('Missing order ID');
    }

    // Placeholder: Assign random available driver
    $query = "SELECT driverId FROM drivers WHERE status = 'Available' LIMIT 1";
    $result = mysqli_query($conn, $query);
    $driver = mysqli_fetch_assoc($result);
    if (!$driver) {
        throw new Exception('No available drivers');
    }

    $query = "INSERT INTO order_driver (orderId, driverId, assignedAt) VALUES (?, ?, NOW())
              ON DUPLICATE KEY UPDATE driverId = ?, assignedAt = NOW()";
    $stmt = mysqli_prepare($conn, $query);
    mysqli_stmt_bind_param($stmt, 'iii', $orderId, $driver['driverId'], $driver['driverId']);
    mysqli_stmt_execute($stmt);
    mysqli_stmt_close($stmt);

    $response['status'] = 'success';
    $response['message'] = 'Driver assigned successfully';
} catch (Exception $e) {
    $response['message'] = $e->getMessage();
}
echo json_encode($response);
?>