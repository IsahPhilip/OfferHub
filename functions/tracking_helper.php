<?php
require_once __DIR__ . '/notification_helper.php';

function generateTrackingNumber($orderId) {
    // Generate a tracking number (e.g., TRK + orderId + random 6 characters)
    $characters = '0123456789ABCDEFGHIJKLMNOPQRSTUVWXYZ';
    $randomString = '';
    for ($i = 0; $i < 6; $i++) {
        $randomString .= $characters[rand(0, strlen($characters) - 1)];
    }
    return 'TRK' . str_pad($orderId, 4, '0', STR_PAD_LEFT) . $randomString;
}

function addTrackingEvent($conn, $orderId, $event, $location = null, $notes = null, $trackingNumber = null) {
    mysqli_begin_transaction($conn);
    try {
        $query = "INSERT INTO order_tracking (orderId, event, event_date, location, notes, tracking_number) 
                  VALUES (?, ?, NOW(), ?, ?, ?)";
        $stmt = mysqli_prepare($conn, $query);
        mysqli_stmt_bind_param($stmt, 'issss', $orderId, $event, $location, $notes, $trackingNumber);
        $success = mysqli_stmt_execute($stmt);
        mysqli_stmt_close($stmt);

        if ($success) {
            // Fetch userId for notification
            $query = "SELECT userId FROM orders WHERE orderId = ?";
            $stmt = mysqli_prepare($conn, $query);
            mysqli_stmt_bind_param($stmt, 'i', $orderId);
            mysqli_stmt_execute($stmt);
            $result = mysqli_stmt_get_result($stmt);
            $order = mysqli_fetch_assoc($result);
            mysqli_stmt_close($stmt);

            if ($order) {
                $title = "Order #$orderId Tracking Update";
                $message = "Your order #$orderId has a new tracking event: $event" . ($location ? " at $location" : "");
                $link = "../../public/pages/order.php?order_id=$orderId";
                sendUserNotification($order['userId'], 'order', $title, $message, '../assets/icons/order.png', $link);

                // Notify admin
                $adminQuery = "SELECT adminId FROM admins WHERE role = 'super_admin' OR permissions LIKE '%view_orders%' LIMIT 1";
                $adminResult = mysqli_query($conn, $adminQuery);
                $admin = mysqli_fetch_assoc($adminResult);
                if ($admin) {
                    $adminTitle = "Order #$orderId Tracking Update";
                    $adminMessage = "Order #$orderId has a new tracking event: $event" . ($location ? " at $location" : "");
                    $adminLink = "orders.php?order_id=$orderId";
                    sendAdminNotification($admin['adminId'], 'order', $adminTitle, $adminMessage, '../assets/icons/order.png', $adminLink);
                }
            }

            if (extension_loaded('apcu')) {
                apcu_delete("order_$orderId");
            }
            mysqli_commit($conn);
            return true;
        } else {
            throw new Exception("Failed to add tracking event");
        }
    } catch (Exception $e) {
        mysqli_rollback($conn);
        error_log("Failed to add tracking event for order $orderId: " . $e->getMessage());
        return false;
    }
}
?>