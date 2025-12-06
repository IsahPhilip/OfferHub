<?php
session_start();
require_once __DIR__ . '/../../config/config.php';
require_once __DIR__ . '/../middleware/auth.php';
require_once __DIR__ . '/../functions/permissions.php';

header('Content-Type: application/json');
$response = ['status' => 'error', 'message' => ''];

try {
    $orderId = isset($_GET['orderId']) ? intval($_GET['orderId']) : 0;
    $csrfToken = $_GET['_csrf'] ?? '';
    if ($orderId <= 0 || !verifyCsrfToken($csrfToken)) {
        throw new Exception('Invalid order ID or CSRF token');
    }

    $query = "SELECT status, createdAt, notes, latitude, longitude 
              FROM order_tracking 
              WHERE orderId = ? 
              ORDER BY createdAt DESC";
    $stmt = mysqli_prepare($conn, $query);
    mysqli_stmt_bind_param($stmt, 'i', $orderId);
    mysqli_stmt_execute($stmt);
    $result = mysqli_stmt_get_result($stmt);
    $tracking = mysqli_fetch_all($result, MYSQLI_ASSOC);
    mysqli_stmt_close($stmt);

    $query = "SELECT d.latitude, d.longitude 
              FROM order_driver od 
              JOIN drivers d ON od.driverId = d.driverId 
              WHERE od.orderId = ?";
    $stmt = mysqli_prepare($conn, $query);
    mysqli_stmt_bind_param($stmt, 'i', $orderId);
    mysqli_stmt_execute($stmt);
    $result = mysqli_stmt_get_result($stmt);
    $driverLocation = mysqli_fetch_assoc($result);
    mysqli_stmt_close($stmt);

    $response['status'] = 'success';
    $response['tracking'] = $tracking;
    $response['driverLocation'] = $driverLocation ?: null;
} catch (Exception $e) {
    $response['message'] = $e->getMessage();
}
echo json_encode($response);
?>