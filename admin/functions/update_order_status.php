<?php
session_start();
require_once __DIR__ . '/../../config/config.php';
require_once __DIR__ . '/../../functions/permissions.php';
require_once __DIR__ . '/../../functions/alert_helper.php';
require_once __DIR__ . '/../../functions/notification_helper.php';
require_once __DIR__ . '/../../functions/trigger_notifications.php';
require_once __DIR__ . '/../../functions/activity_logger.php';

header('Content-Type: application/json');

if ($_SERVER['REQUEST_METHOD'] !== 'POST' || !isset($_POST['order_id'], $_POST['status'], $_POST['csrf_token'])) {
    echo json_encode(['success' => false, 'message' => 'Invalid request']);
    exit;
}

if (!isSuperAdmin() && !hasPermission('manage_orders')) {
    echo json_encode(['success' => false, 'message' => 'Permission denied']);
    exit;
}

if ($_POST['csrf_token'] !== $_SESSION['csrf_token']) {
    echo json_encode(['success' => false, 'message' => 'Invalid CSRF token']);
    exit;
}

$order_id = (int)$_POST['order_id'];
$status = trim($_POST['status']);
$valid_statuses = ['pending', 'processing', 'shipped', 'delivered', 'cancelled'];

if (!in_array($status, $valid_statuses)) {
    echo json_encode(['success' => false, 'message' => 'Invalid status']);
    exit;
}

// Start transaction
mysqli_begin_transaction($conn);

try {
    // Update order status
    $query = "UPDATE orders SET status = ?, updatedAt = NOW() WHERE orderId = ?";
    $stmt = mysqli_prepare($conn, $query);
    mysqli_stmt_bind_param($stmt, 'si', $status, $order_id);
    mysqli_stmt_execute($stmt);
    $affected_rows = mysqli_stmt_affected_rows($stmt);
    mysqli_stmt_close($stmt);

    if ($affected_rows === 0) {
        throw new Exception('Order not found or no changes made');
    }

    // Log activity
    logActivity($conn, 'order_updated', ['orderId' => $order_id, 'field' => 'status', 'value' => $status], $_SESSION['admin_id']);

    // Fetch user ID for notification
    $user_query = "SELECT userId FROM orders WHERE orderId = ?";
    $user_stmt = mysqli_prepare($conn, $user_query);
    mysqli_stmt_bind_param($user_stmt, 'i', $order_id);
    mysqli_stmt_execute($user_stmt);
    $user_result = mysqli_stmt_get_result($user_stmt);
    $user = mysqli_fetch_assoc($user_result);
    mysqli_stmt_close($user_stmt);

    if ($user) {
        $message = "Your order #$order_id has been updated to '$status'.";
        triggerNotification($conn, $user['userId'], 'order_status_updated', $message, "order.php?order_id=$order_id");
    }

    // Log conversion funnel event
    if ($status === 'delivered') {
        logActivity($conn, 'conversion_funnel', ['stage' => 'view_order_confirmation'], $user['userId']);
    } elseif ($status === 'cancelled') {
        logActivity($conn, 'conversion_funnel', ['stage' => 'abandoned_carts'], $user['userId']);
    }

    mysqli_commit($conn);
    echo json_encode(['success' => true]);
} catch (Exception $e) {
    mysqli_rollback($conn);
    error_log("Status update failed for order ID $order_id: " . $e->getMessage());
    echo json_encode(['success' => false, 'message' => 'Failed to update status: ' . $e->getMessage()]);
}
?>