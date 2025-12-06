<?php
session_start();
require __DIR__ . '/../../config/config.php';
require __DIR__ . '/../../functions/alert_helper.php';

header('Content-Type: application/json');

if (!isset($_SESSION['user_id']) || !isset($_POST['order_id'])) {
    echo json_encode(['success' => false, 'message' => 'Unauthorized or invalid order']);
    exit;
}

$user_id = (int)$_SESSION['user_id'];
$order_id = (int)$_POST['order_id'];

// Delete pending order
$delete_order_query = "DELETE FROM orders WHERE orderId = ? AND userId = ? AND status = 'pending'";
$delete_order_stmt = mysqli_prepare($conn, $delete_order_query);
mysqli_stmt_bind_param($delete_order_stmt, "ii", $order_id, $user_id);
$success = mysqli_stmt_execute($delete_order_stmt);
mysqli_stmt_close($delete_order_stmt);

// Clear session
unset($_SESSION['order_id']);
unset($_SESSION['checkout_items']);
unset($_SESSION['buy_now']);
unset($_SESSION['applied_coupon']);

if ($success) {
    echo json_encode(['success' => true, 'message' => 'Order cancelled']);
} else {
    echo json_encode(['success' => false, 'message' => 'Failed to cancel order']);
    error_log("Failed to cancel order ID $order_id for user ID $user_id: " . mysqli_error($conn));
}
?>