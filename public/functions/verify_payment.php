<?php
session_start();
require_once __DIR__ . '/../../config/config.php';
require_once __DIR__ . '/../../functions/notification_helper.php';
require_once __DIR__ . '/../../functions/trigger_notifications.php';
require_once __DIR__ . '/../../functions/activity_logger.php';
require_once __DIR__ . '/../../vendor/autoload.php';

use Ratchet\Client;

header('Content-Type: application/json');

if ($_SERVER['REQUEST_METHOD'] !== 'POST' || !isset($_POST['reference']) || !isset($_POST['csrf_token'])) {
    error_log("Invalid request: No reference or CSRF token provided");
    echo json_encode(['success' => false, 'message' => 'Invalid request']);
    exit;
}

$reference = $_POST['reference'];
$csrf_token = $_POST['csrf_token'];
if (!verifyCsrfToken($csrf_token)) {
    error_log("Invalid CSRF token for payment verification: $csrf_token");
    echo json_encode(['success' => false, 'message' => 'Invalid CSRF token']);
    exit;
}

$user_id = $_SESSION['user_id'] ?? null;
$cart_items = $_SESSION['checkout_items'] ?? [];
$coupon_code = $_SESSION['applied_coupon'] ?? '';
$is_buy_now = isset($_SESSION['buy_now']) && $_SESSION['buy_now'];

if (!$user_id || empty($cart_items)) {
    error_log("Invalid session data: user_id=$user_id, cart_items=" . json_encode($cart_items));
    echo json_encode(['success' => false, 'message' => 'Invalid session data']);
    exit;
}

// Calculate order total
$subtotal = 0;
foreach ($cart_items as $item) {
    $price = $item['discountPrice'] && $item['discountPrice'] < $item['price'] ? $item['discountPrice'] : $item['price'];
    $subtotal += $price * $item['quantity'];
}
$tax_rate = 0.10;
$tax = $subtotal * $tax_rate;
$coupon_discount = 0;

if ($coupon_code) {
    $coupon_query = "
        SELECT c.couponId, c.discount_percentage, c.min_order_value, c.brandId, c.discount, b.name AS brandName
        FROM coupons c
        JOIN user_coupons uc ON c.couponId = uc.couponId
        JOIN brands b ON c.brandId = b.brandId
        WHERE c.code = ? AND uc.userId = ? AND c.is_active = 1 AND c.expiry_date > NOW()
    ";
    $coupon_stmt = mysqli_prepare($conn, $coupon_query);
    mysqli_stmt_bind_param($coupon_stmt, "si", $coupon_code, $user_id);
    mysqli_stmt_execute($coupon_stmt);
    $coupon_result = mysqli_stmt_get_result($coupon_stmt);
    $coupon = mysqli_fetch_assoc($coupon_result);
    mysqli_stmt_close($coupon_stmt);

    if ($coupon) {
        $valid_brand = false;
        foreach ($cart_items as $item) {
            if ($item['brandId'] === $coupon['brandId']) {
                $valid_brand = true;
                break;
            }
        }
        if ($valid_brand && $subtotal >= $coupon['min_order_value']) {
            if ($coupon['discount_percentage'] > 0) {
                $coupon_discount = $subtotal * ($coupon['discount_percentage'] / 100);
            } elseif ($coupon['discount'] === 'Buy 1 Get 1') {
                $lowest_price = PHP_INT_MAX;
                foreach ($cart_items as $item) {
                    if ($item['brandId'] === $coupon['brandId']) {
                        $price = $item['discountPrice'] && $item['discountPrice'] < $item['price'] ? $item['discountPrice'] : $item['price'];
                        if ($price < $lowest_price) {
                            $lowest_price = $price;
                        }
                    }
                }
                $coupon_discount = $lowest_price < PHP_INT_MAX ? $lowest_price : 0;
            }
        }
    }
}

$total = $subtotal + $tax - $coupon_discount;

// Verify payment with Paystack
$ch = curl_init();
curl_setopt($ch, CURLOPT_URL, "https://api.paystack.co/transaction/verify/" . rawurlencode($reference));
curl_setopt($ch, CURLOPT_RETURNTRANSFER, 1);
curl_setopt($ch, CURLOPT_HTTPHEADER, ["Authorization: Bearer " . PAYSTACK_SECRET_KEY]);
$response = curl_exec($ch);
$http_code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
curl_close($ch);

if ($http_code !== 200) {
    $error = 'Failed to connect to Paystack API';
    error_log("Paystack verification failed: HTTP $http_code, Reference: $reference");
    echo json_encode(['success' => false, 'message' => $error]);
    exit;
}

$payment_data = json_decode($response, true);

if ($payment_data['status'] && $payment_data['data']['status'] === 'success') {
    $amount = $payment_data['data']['amount'] / 100; // Convert from kobo to Naira
    $payment_method = $payment_data['data']['channel'];
    $authorization_code = $payment_data['data']['authorization']['authorization_code'] ?? '';
    $last_four_digits = $payment_data['data']['authorization']['last4'] ?? '';
    $expiry_date = $payment_data['data']['authorization']['exp_month'] . '/' . substr($payment_data['data']['authorization']['exp_year'], -2);
    $payment_method_id = $payment_data['data']['metadata']['payment_method_id'] ?? 'new';

    // Validate amount
    if (abs($amount - $total) > 0.01) {
        $error = 'Payment amount does not match order total';
        error_log("Paystack amount mismatch: Expected $total, Received $amount, Reference: $reference");
        echo json_encode(['success' => false, 'message' => $error]);
        exit;
    }

    // Start transaction
    mysqli_begin_transaction($conn);

    try {
        // Create order
        $order_query = "
            INSERT INTO orders (userId, total, status, createdAt)
            VALUES (?, ?, 'Pending', NOW())
        ";
        $order_stmt = mysqli_prepare($conn, $order_query);
        mysqli_stmt_bind_param($order_stmt, "id", $user_id, $total);
        if (!mysqli_stmt_execute($order_stmt)) {
            throw new Exception('Failed to create order: ' . mysqli_error($conn));
        }
        $order_id = mysqli_insert_id($conn);
        mysqli_stmt_close($order_stmt);
        error_log("Order created successfully: order_id=$order_id, user_id=$user_id, total=$total, status=Pending");

        // Add order items
        foreach ($cart_items as $item) {
            $price = $item['discountPrice'] && $item['discountPrice'] < $item['price'] ? $item['discountPrice'] : $item['price'];
            $item_subtotal = $price * $item['quantity'];
            $order_item_query = "
                INSERT INTO order_items (orderId, productId, quantity, size, color, price, subtotal)
                VALUES (?, ?, ?, ?, ?, ?, ?)
            ";
            $order_item_stmt = mysqli_prepare($conn, $order_item_query);
            mysqli_stmt_bind_param($order_item_stmt, "iiissdd", $order_id, $item['productId'], $item['quantity'], $item['size'], $item['color'], $price, $item_subtotal);
            if (!mysqli_stmt_execute($order_item_stmt)) {
                throw new Exception('Failed to add order items: ' . mysqli_error($conn));
            }
            mysqli_stmt_close($order_item_stmt);
        }
        error_log("Order items added for order_id=$order_id");

        // Record payment
        $payment_query = "
            INSERT INTO payments (orderId, paymentMethod, amount, paymentDate)
            VALUES (?, ?, ?, NOW())
        ";
        $payment_stmt = mysqli_prepare($conn, $payment_query);
        mysqli_stmt_bind_param($payment_stmt, "isd", $order_id, $payment_method, $amount);
        if (!mysqli_stmt_execute($payment_stmt)) {
            throw new Exception('Failed to record payment: ' . mysqli_error($conn));
        }
        mysqli_stmt_close($payment_stmt);
        error_log("Payment recorded for order_id=$order_id, payment_method=$payment_method, amount=$amount");

        // Save authorization code for new payments
        if ($payment_method_id === 'new' && $authorization_code && $last_four_digits && $expiry_date) {
            $payment_method_query = "
                INSERT INTO payment_methods (userId, paymentMethod, expiryDate, authorizationCode, lastFourDigits)
                VALUES (?, ?, ?, ?, ?)
            ";
            $payment_method_stmt = mysqli_prepare($conn, $payment_method_query);
            mysqli_stmt_bind_param($payment_method_stmt, "issss", $user_id, $payment_method, $expiry_date, $authorization_code, $last_four_digits);
            if (!mysqli_stmt_execute($payment_method_stmt)) {
                throw new Exception('Failed to save payment method: ' . mysqli_error($conn));
            }
            mysqli_stmt_close($payment_method_stmt);
            error_log("Payment method saved for user_id=$user_id, payment_method=$payment_method");
        }

        // Update product stock
        foreach ($cart_items as $item) {
            $update_stock_query = "UPDATE products SET stock = stock - ? WHERE productId = ? AND stock >= ?";
            $update_stock_stmt = mysqli_prepare($conn, $update_stock_query);
            mysqli_stmt_bind_param($update_stock_stmt, "iii", $item['quantity'], $item['productId'], $item['quantity']);
            if (!mysqli_stmt_execute($update_stock_stmt)) {
                throw new Exception('Failed to update stock for product ID ' . $item['productId'] . ': ' . mysqli_error($conn));
            }
            if (mysqli_affected_rows($conn) === 0) {
                throw new Exception('Insufficient stock for product ID ' . $item['productId']);
            }
            mysqli_stmt_close($update_stock_stmt);
        }
        error_log("Product stock updated for order_id=$order_id");

        // Clear cart if not in "Buy Now" flow
        $cart_cleared = false;
        if (!$is_buy_now) {
            $clear_cart_query = "DELETE FROM cart WHERE userId = ?";
            $clear_cart_stmt = mysqli_prepare($conn, $clear_cart_query);
            mysqli_stmt_bind_param($clear_cart_stmt, "i", $user_id);
            if (!mysqli_stmt_execute($clear_cart_stmt)) {
                throw new Exception('Failed to clear cart: ' . mysqli_error($conn));
            }
            mysqli_stmt_close($clear_cart_stmt);
            $cart_cleared = true;
            error_log("Cart cleared for user_id=$user_id");
        }

        // Commit transaction
        if (!mysqli_commit($conn)) {
            throw new Exception('Failed to commit database transaction');
        }
        error_log("Database transaction committed for order_id=$order_id");

        // Log completed_purchases event
        logActivity($conn, 'conversion_funnel', ['stage' => 'completed_purchases'], $user_id);

        // Notify user and admin of successful payment
        $notification = triggerOrderNotification($user_id, $order_id, 'user');
        // Notify all admins
        $query = "SELECT adminId FROM admin";
        $result = mysqli_query($conn, $query);
        $adminIds = mysqli_fetch_all($result, MYSQLI_ASSOC);
        foreach ($adminIds as $admin) {
            $adminNotification = triggerOrderNotification($admin['adminId'], $order_id, 'admin');
            if ($adminNotification) {
                Ratchet\Client\connect('ws://localhost:8080')->then(function($ws_conn) use ($admin['adminId'], $adminNotification) {
                    $ws_conn->send(json_encode([
                        'type' => 'notification',
                        'recipientId' => $admin['adminId'],
                        'recipientType' => 'admin',
                        'notification' => $adminNotification
                    ]));
                    $ws_conn->close();
                }, function($e) use ($admin, $order_id) {
                    error_log("WebSocket error in admin notification for admin_id={$admin['adminId']}, order_id=$order_id: " . $e->getMessage());
                });
            }
        }
        error_log("User notification sent for order_id=$order_id");

        // Trigger WebSocket events
        Ratchet\Client\connect('ws://localhost:8080')->then(function($ws_conn) use ($user_id, $cart_cleared, $notification) {
            // Send user notification event
            if ($notification) {
                $ws_conn->send(json_encode([
                    'type' => 'notification',
                    'recipientId' => $user_id,
                    'recipientType' => 'user',
                    'notification' => $notification
                ]));
                error_log("WebSocket notification event sent for user_id=$user_id, order_id={$notification['id']}");
            }

            // Send cart_update event if cart was cleared
            if ($cart_cleared) {
                $ws_conn->send(json_encode([
                    'type' => 'cart_update',
                    'userId' => $user_id
                ]));
                error_log("WebSocket cart_update event sent for user_id=$user_id");
            }

            $ws_conn->close();
        }, function($e) use ($user_id, $order_id) {
            error_log("WebSocket error in verify_payment for user_id=$user_id, order_id=$order_id: " . $e->getMessage());
        });

        // Clear session data
        unset($_SESSION['checkout_items']);
        unset($_SESSION['buy_now']);
        unset($_SESSION['applied_coupon']);
        unset($_SESSION['selected_payment_method']);
        error_log("Session data cleared for user_id=$user_id");

        echo json_encode(['success' => true, 'message' => 'Payment verified successfully', 'order_id' => $order_id]);
    } catch (Exception $e) {
        mysqli_rollback($conn);
        $error = $e->getMessage();
        error_log("Payment processing error: Reference $reference, Error: $error");
        echo json_encode(['success' => false, 'message' => $error]);
        exit;
    }
} else {
    $error = 'Payment verification failed: ' . ($payment_data['message'] ?? 'Unknown error');
    error_log("Paystack verification failed: Reference $reference, Error: " . json_encode($payment_data));
    echo json_encode(['success' => false, 'message' => $error]);
}
mysqli_close($conn);
?>