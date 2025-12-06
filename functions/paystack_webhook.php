<?php
require __DIR__ . '/../../config/config.php';
require __DIR__ . '/../../functions/notification_helper.php';
require __DIR__ . '/../../functions/trigger_notifications.php';

header('Content-Type: application/json');

// Verify webhook signature
$secret = PAYSTACK_SECRET_KEY;
$signature = $_SERVER['HTTP_X_PAYSTACK_SIGNATURE'] ?? '';
$payload = file_get_contents('php://input');
$computed_signature = hash_hmac('sha512', $payload, $secret);

if ($computed_signature !== $signature) {
    http_response_code(401);
    echo json_encode(['success' => false, 'message' => 'Invalid signature']);
    exit;
}

$event = json_decode($payload, true);
if ($event['event'] === 'charge.success') {
    $order_id = $event['data']['metadata']['order_id'] ?? null;
    $user_id = $event['data']['customer']['metadata']['user_id'] ?? null;
    $amount = $event['data']['amount'] / 100;
    $payment_method = $event['data']['channel'];
    $card_type = $event['data']['authorization']['card_type'] ?? 'card';

    if (!$order_id || !$user_id) {
        http_response_code(400);
        echo json_encode(['success' => false, 'message' => 'Invalid order or user']);
        exit;
    }

    // Verify order
    $order_query = "SELECT total FROM orders WHERE orderId = ? AND userId = ?";
    $order_stmt = mysqli_prepare($conn, $order_query);
    mysqli_stmt_bind_param($order_stmt, "ii", $order_id, $user_id);
    mysqli_stmt_execute($order_stmt);
    $order = mysqli_fetch_assoc(mysqli_stmt_get_result($order_stmt));
    mysqli_stmt_close($order_stmt);

    if (!$order || abs($order['total'] - $amount) > 0.01) {
        http_response_code(400);
        echo json_encode(['success' => false, 'message' => 'Invalid order or amount']);
        exit;
    }

    mysqli_begin_transaction($conn);
    try {
        // Update order status
        $update_order_query = "UPDATE orders SET status = 'completed', updatedAt = NOW() WHERE orderId = ? AND userId = ?";
        $update_order_stmt = mysqli_prepare($conn, $update_order_query);
        mysqli_stmt_bind_param($update_order_stmt, "ii", $order_id, $user_id);
        mysqli_stmt_execute($update_order_stmt);
        mysqli_stmt_close($update_order_stmt);

        // Record payment
        $payment_query = "
            INSERT INTO payments (orderId, paymentMethod, amount, paymentDate)
            VALUES (?, ?, ?, NOW())
        ";
        $payment_stmt = mysqli_prepare($conn, $payment_query);
        mysqli_stmt_bind_param($payment_stmt, "isd", $order_id, $payment_method, $amount);
        mysqli_stmt_execute($payment_stmt);
        mysqli_stmt_close($payment_stmt);

        // Update card type
        $update_payment_method_query = "
            UPDATE payment_methods
            SET cardType = ?
            WHERE userId = ? AND createdAt = (
                SELECT MAX(createdAt) FROM payment_methods WHERE userId = ?
            )
        ";
        $update_payment_method_stmt = mysqli_prepare($conn, $update_payment_method_query);
        mysqli_stmt_bind_param($update_payment_method_stmt, "sii", $card_type, $user_id, $user_id);
        mysqli_stmt_execute($update_payment_method_stmt);
        mysqli_stmt_close($update_payment_method_stmt);

        // Update stock
        $items_query = "SELECT productId, quantity FROM order_items WHERE orderId = ?";
        $items_stmt = mysqli_prepare($conn, $items_query);
        mysqli_stmt_bind_param($items_stmt, "i", $order_id);
        mysqli_stmt_execute($items_stmt);
        $items_result = mysqli_stmt_get_result($items_stmt);
        while ($item = mysqli_fetch_assoc($items_result)) {
            $update_stock_query = "UPDATE products SET stock = stock - ? WHERE productId = ? AND stock >= ?";
            $update_stock_stmt = mysqli_prepare($conn, $update_stock_query);
            mysqli_stmt_bind_param($update_stock_stmt, "iii", $item['quantity'], $item['productId'], $item['quantity']);
            mysqli_stmt_execute($update_stock_stmt);
            mysqli_stmt_close($update_stock_stmt);
        }
        mysqli_stmt_close($items_stmt);

        // Notify user
        triggerOrderNotification($user_id, $order_id);

        mysqli_commit($conn);
        echo json_encode(['success' => true, 'message' => 'Webhook processed']);
    } catch (Exception $e) {
        mysqli_rollback($conn);
        error_log("Webhook error: Order ID $order_id, Error: " . $e->getMessage());
        http_response_code(500);
        echo json_encode(['success' => false, 'message' => $e->getMessage()]);
    }
} else {
    echo json_encode(['success' => false, 'message' => 'Unhandled event']);
}
?>