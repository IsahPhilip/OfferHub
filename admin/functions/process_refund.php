<?php
session_start();
require_once __DIR__ . '/../../config/config.php';
require_once __DIR__ . '/../middleware/auth.php';
require_once __DIR__ . '/../functions/permissions.php';
require_once __DIR__ . '/../functions/activity_logger.php';
require_once __DIR__ . '/../../functions/alert_helper.php';
require_once __DIR__ . '/../../vendor/autoload.php';

use PHPMailer\PHPMailer\PHPMailer;
use PHPMailer\PHPMailer\Exception;

header('Content-Type: application/json');

$response = ['success' => false, 'error' => '', 'errorCode' => '', 'data' => [], 'meta' => ['currency' => 'NGN']];

try {
    // Parse JSON input
    $input = json_decode(file_get_contents('php://input'), true);
    if (!$input || !isset($input['csrf_token']) || !verifyCsrfToken($input['csrf_token'])) {
        $response['error'] = 'Invalid CSRF token or request format';
        $response['errorCode'] = 'INVALID_CSRF';
        http_response_code(403);
        throw new Exception($response['error']);
    }

    // Check permissions
    if (!isSuperAdmin() && !hasPermission('manage_orders')) {
        $response['error'] = 'Permission denied';
        $response['errorCode'] = 'PERMISSION_DENIED';
        http_response_code(401);
        throw new Exception($response['error']);
    }

    // Validate input
    $orderId = isset($input['orderId']) && ctype_digit((string)$input['orderId']) ? (int)$input['orderId'] : 0;
    $refundType = isset($input['refundType']) && in_array($input['refundType'], ['full', 'partial', 'item']) ? $input['refundType'] : 'full';
    $refundAmount = isset($input['refundAmount']) ? (float)$input['refundAmount'] : 0;
    $refundReason = isset($input['refundReason']) ? filter_var(trim($input['refundReason']), FILTER_SANITIZE_FULL_SPECIAL_CHARS) : '';
    $refundMethod = isset($input['refundMethod']) && in_array($input['refundMethod'], ['original', 'store_credit']) ? $input['refundMethod'] : 'original';
    $refundItems = isset($input['refundItems']) ? array_map('intval', $input['refundItems']) : [];
    $itemQuantities = isset($input['itemQuantities']) ? array_map('intval', $input['itemQuantities']) : [];

    if ($orderId <= 0 || !$refundReason || !$refundMethod) {
        $response['error'] = 'Missing or invalid required fields';
        $response['errorCode'] = 'INVALID_INPUT';
        http_response_code(400);
        throw new Exception($response['error']);
    }

    // Start transaction
    mysqli_begin_transaction($conn);

    // Fetch order details
    $query = "SELECT o.*, u.email, u.userId, u.userName 
              FROM orders o 
              JOIN users u ON o.userId = u.userId 
              WHERE o.orderId = ? AND o.status IN ('shipped', 'delivered') AND o.refundedAt IS NULL AND u.isActive = TRUE";
    $stmt = mysqli_prepare($conn, $query);
    mysqli_stmt_bind_param($stmt, 'i', $orderId);
    mysqli_stmt_execute($stmt);
    $order = mysqli_stmt_get_result($stmt)->fetch_assoc();
    mysqli_stmt_close($stmt);

    if (!$order) {
        $response['error'] = 'Order not found, not in refundable state, or already refunded';
        $response['errorCode'] = 'ORDER_NOT_FOUND';
        http_response_code(404);
        throw new Exception($response['error']);
    }

    // Fetch order items
    $itemsQuery = "SELECT oi.orderItemId, p.name, oi.quantity, oi.price, oi.subtotal 
                   FROM order_items oi 
                   JOIN products p ON oi.productId = p.productId 
                   WHERE oi.orderId = ? AND p.deletedAt IS NULL";
    $stmt = mysqli_prepare($conn, $itemsQuery);
    mysqli_stmt_bind_param($stmt, 'i', $orderId);
    mysqli_stmt_execute($stmt);
    $orderItems = mysqli_fetch_all(mysqli_stmt_get_result($stmt), MYSQLI_ASSOC);
    mysqli_stmt_close($stmt);

    // Calculate refund amount
    $calculatedAmount = 0;
    $isPartial = false;
    if ($refundType === 'item') {
        if (count($refundItems) !== count($itemQuantities)) {
            $response['error'] = 'Mismatch between selected items and quantities';
            $response['errorCode'] = 'INVALID_ITEM_QUANTITIES';
            http_response_code(400);
            throw new Exception($response['error']);
        }
        foreach ($refundItems as $index => $itemId) {
            $itemIndex = array_search($itemId, array_column($orderItems, 'orderItemId'));
            if ($itemIndex === false) {
                $response['error'] = 'Invalid item selected for refund';
                $response['errorCode'] = 'INVALID_ITEM';
                http_response_code(400);
                throw new Exception($response['error']);
            }
            $quantity = min($itemQuantities[$index] ?? 1, $orderItems[$itemIndex]['quantity']);
            if ($quantity <= 0) {
                $response['error'] = 'Invalid quantity for item ' . htmlspecialchars($orderItems[$itemIndex]['name']);
                $response['errorCode'] = 'INVALID_QUANTITY';
                http_response_code(400);
                throw new Exception($response['error']);
            }
            $calculatedAmount += $orderItems[$itemIndex]['price'] * $quantity;
        }
        $isPartial = $calculatedAmount < $order['total'];
    } else {
        $calculatedAmount = $refundType === 'full' ? $order['total'] : $refundAmount;
        $isPartial = $calculatedAmount < $order['total'];
        if ($calculatedAmount <= 0 || $calculatedAmount > $order['total']) {
            $response['error'] = 'Invalid refund amount';
            $response['errorCode'] = 'INVALID_AMOUNT';
            http_response_code(400);
            throw new Exception($response['error']);
        }
    }

    // Process refund via Paystack (for original payment method)
    $refundId = null;
    if ($refundMethod === 'original') {
        if (empty($order['reference'])) {
            $response['error'] = 'No payment reference found for this order';
            $response['errorCode'] = 'NO_PAYMENT_REFERENCE';
            http_response_code(400);
            throw new Exception($response['error']);
        }

        // Paystack refund API call
        $paystackUrl = 'https://api.paystack.co/refund';
        $paystackSecretKey = $config['paystack_secret_key'] ?? ''; // From config.php
        if (empty($paystackSecretKey)) {
            $response['error'] = 'Paystack configuration missing';
            $response['errorCode'] = 'CONFIG_ERROR';
            http_response_code(500);
            throw new Exception($response['error']);
        }
        $payload = [
            'transaction' => $order['reference'],
            'amount' => round($calculatedAmount * 100), // NGN to kobo
            'merchant_note' => $refundReason
        ];

        $ch = curl_init();
        curl_setopt($ch, CURLOPT_URL, $paystackUrl);
        curl_setopt($ch, CURLOPT_POST, true);
        curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($payload));
        curl_setopt($ch, CURLOPT_HTTPHEADER, [
            'Authorization: Bearer ' . $paystackSecretKey,
            'Content-Type: application/json'
        ]);
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        $result = curl_exec($ch);
        $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);

        $paystackResponse = json_decode($result, true);
        if ($httpCode !== 200 || !isset($paystackResponse['status']) || !$paystackResponse['status'] || $paystackResponse['data']['status'] === 'failed') {
            $response['error'] = 'Paystack refund failed: ' . ($paystackResponse['message'] ?? 'Unknown error');
            $response['errorCode'] = 'PAYSTACK_ERROR';
            http_response_code(400);
            throw new Exception($response['error']);
        }

        $refundId = $paystackResponse['data']['reference'];
    } else {
        // Store credit: Update user balance
        $query = "INSERT INTO user_credits (userId, amount, source, createdAt) 
                  VALUES (?, ?, 'Refund for Order #$orderId', NOW()) 
                  ON DUPLICATE KEY UPDATE amount = amount + ?";
        $stmt = mysqli_prepare($conn, $query);
        mysqli_stmt_bind_param($stmt, 'idd', $order['userId'], $calculatedAmount, $calculatedAmount);
        mysqli_stmt_execute($stmt);
        mysqli_stmt_close($stmt);
    }

    // Create refund record
    $query = "INSERT INTO refunds (orderId, amount, reason, processedBy, status, refundId, refundMethod, refundType, createdAt) 
              VALUES (?, ?, ?, ?, 'processed', ?, ?, ?, NOW())";
    $stmt = mysqli_prepare($conn, $query);
    mysqli_stmt_bind_param($stmt, 'idsissss', $orderId, $calculatedAmount, $refundReason, $_SESSION['admin_id'], 
                          $refundId, $refundMethod, $refundType);
    mysqli_stmt_execute($stmt);
    $refundRecordId = mysqli_insert_id($conn);
    mysqli_stmt_close($stmt);

    // Update order status
    $newStatus = $isPartial ? 'partially_refunded' : 'cancelled';
    $query = "UPDATE orders SET status = ?, refundedAt = NOW() WHERE orderId = ?";
    $stmt = mysqli_prepare($conn, $query);
    mysqli_stmt_bind_param($stmt, 'si', $newStatus, $orderId);
    mysqli_stmt_execute($stmt);
    mysqli_stmt_close($stmt);

    // Invalidate cache
    if (extension_loaded('apcu')) {
        apcu_delete("order_details_$orderId");
    }

    // Log the action
    logActivity($conn, 'process_refund', [
        'orderId' => $orderId,
        'amount' => $calculatedAmount,
        'reason' => $refundReason,
        'refundType' => $refundType,
        'refundMethod' => $refundMethod,
        'refundId' => $refundId,
        'refundRecordId' => $refundRecordId
    ], $_SESSION['admin_id']);

    // Send notification
    require_once __DIR__ . '/../../functions/notifications.php';
    sendNotification(
        $_SESSION['admin_id'],
        'refunds',
        'Refund Processed',
        "Refund of ₦$calculatedAmount processed for Order #$orderId.",
        $orderId,
        "/admin/orders.php?id=$orderId"
    );

    // Send email to customer
    $mail = new PHPMailer(true);
    try {
        // SMTP configuration from config.php
        $mail->isSMTP();
        $mail->Host = $config['smtp_host'] ?? 'smtp.example.com';
        $mail->SMTPAuth = true;
        $mail->Username = $config['smtp_username'] ?? 'your_smtp_username';
        $mail->Password = $config['smtp_password'] ?? 'your_smtp_password';
        $mail->SMTPSecure = PHPMailer::ENCRYPTION_STARTTLS;
        $mail->Port = $config['smtp_port'] ?? 587;

        $mail->setFrom($config['smtp_from_email'] ?? 'no-reply@offerhub.com', 'OfferHub');
        $mail->addAddress($order['email'], $order['userName']);
        $mail->Subject = "Refund Processed for Order #$orderId";
        $refundMethodText = ($refundMethod === 'original') ? 'Original Payment Method' : 'Store Credit';
        $currentDate = date('Y-m-d H:i:s');
        $formattedAmount = number_format($calculatedAmount, 2);
        $mail->Body = <<<EOD
Dear {$order['userName']},

Your refund of ₦{$formattedAmount} for Order #$orderId has been processed successfully.

Details:
- Refund Method: {$refundMethodText}
- Reason: {$refundReason}
- Date: {$currentDate}

Thank you for your business.

Best regards,
OfferHub Team
EOD;
        $mail->AltBody = strip_tags($mail->Body);

        $mail->send();
    } catch (Exception $e) {
        $response['error'] = 'Failed to send refund confirmation email: ' . $mail->ErrorInfo;
        $response['errorCode'] = 'EMAIL_ERROR';
        http_response_code(500);
        throw new Exception($response['error']);
    }

    // Commit transaction
    mysqli_commit($conn);

    $response['success'] = true;
    $response['data'] = ['refundId' => $refundRecordId, 'amount' => $calculatedAmount, 'status' => $newStatus];
    $response['error'] = '';

} catch (Exception $e) {
    mysqli_rollback($conn);
    error_log("Refund failed for order ID $orderId: " . $e->getMessage());
    $response['error'] = $e->getMessage();
    if (empty($response['errorCode'])) {
        $response['errorCode'] = 'SERVER_ERROR';
        http_response_code(500);
    }
}

echo json_encode($response);
?>