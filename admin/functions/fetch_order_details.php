<?php
session_start();
require_once __DIR__ . '/../../config/config.php';
require_once __DIR__ . '/../middleware/auth.php';
require_once __DIR__ . '/../functions/permissions.php';
require_once __DIR__ . '/../functions/activity_logger.php';
require_once __DIR__ . '/../../functions/alert_helper.php';

header('Content-Type: application/json');

$response = ['success' => false, 'error' => '', 'errorCode' => '', 'data' => [], 'meta' => ['currency' => 'NGN', 'statuses' => ['pending', 'processing', 'shipped', 'delivered', 'cancelled']]];

try {
    // Verify CSRF token from header
    $headers = getallheaders();
    $csrfToken = $headers['X-CSRF-Token'] ?? '';
    if (!verifyCsrfToken($csrfToken)) {
        $response['error'] = 'Invalid CSRF token';
        $response['errorCode'] = 'INVALID_CSRF';
        http_response_code(403);
        throw new Exception($response['error']);
    }

    // Check permissions
    if (!isSuperAdmin() && !hasPermission('view_orders')) {
        $response['error'] = 'Permission denied to view order details';
        $response['errorCode'] = 'PERMISSION_DENIED';
        http_response_code(401);
        throw new Exception($response['error']);
    }

    // Validate order ID
    if (!isset($_GET['id']) || !ctype_digit($_GET['id']) || $_GET['id'] <= 0) {
        $response['error'] = 'Invalid order ID';
        $response['errorCode'] = 'INVALID_ORDER_ID';
        http_response_code(400);
        throw new Exception($response['error']);
    }

    $orderId = (int)$_GET['id'];
    $cacheKey = "order_details_$orderId";

    // Check cache
    if (extension_loaded('apcu') && apcu_exists($cacheKey)) {
        $response['success'] = true;
        $response['data'] = apcu_fetch($cacheKey);
        echo json_encode($response);
        exit;
    }

    // Fetch order details with customer information
    $query = "
        SELECT o.orderId, o.userId, o.total, o.status, o.createdAt, o.reference,
               u.email, u.userImage, u.phoneNumber
        FROM orders o
        JOIN users u ON o.userId = u.userId
        WHERE o.orderId = ? AND o.deletedAt IS NULL AND u.isActive = TRUE
    ";
    $stmt = mysqli_prepare($conn, $query);
    mysqli_stmt_bind_param($stmt, 'i', $orderId);
    mysqli_stmt_execute($stmt);
    $order = mysqli_stmt_get_result($stmt)->fetch_assoc();
    mysqli_stmt_close($stmt);

    if (!$order) {
        $response['error'] = 'Order not found or has been deleted';
        $response['errorCode'] = 'ORDER_NOT_FOUND';
        http_response_code(404);
        throw new Exception($response['error']);
    }

    // Validate status
    if (!in_array(strtolower($order['status']), $response['meta']['statuses'])) {
        $response['error'] = 'Invalid order status';
        $response['errorCode'] = 'INVALID_STATUS';
        http_response_code(400);
        throw new Exception($response['error']);
    }

    // Fetch order items
    $itemsQuery = "
        SELECT p.name, oi.quantity, oi.price, oi.subtotal, pi.imageURL
        FROM order_items oi
        JOIN products p ON oi.productId = p.productId
        LEFT JOIN product_images pi ON p.productId = pi.productId AND pi.isMain = TRUE
        WHERE oi.orderId = ? AND p.deletedAt IS NULL
    ";
    $stmt = mysqli_prepare($conn, $itemsQuery);
    mysqli_stmt_bind_param($stmt, 'i', $orderId);
    mysqli_stmt_execute($stmt);
    $items = mysqli_fetch_all(mysqli_stmt_get_result($stmt), MYSQLI_ASSOC);
    mysqli_stmt_close($stmt);

    if (empty($items)) {
        $response['error'] = 'No items found for this order';
        $response['errorCode'] = 'NO_ITEMS_FOUND';
        http_response_code(404);
        throw new Exception($response['error']);
    }

    // Fetch tracking number
    $trackingQuery = "SELECT tracking_number FROM order_tracking WHERE orderId = ? LIMIT 1";
    $stmt = mysqli_prepare($conn, $trackingQuery);
    mysqli_stmt_bind_param($stmt, 'i', $orderId);
    mysqli_stmt_execute($stmt);
    $tracking = mysqli_stmt_get_result($stmt)->fetch_assoc();
    $trackingNumber = $tracking['tracking_number'] ?? null;
    mysqli_stmt_close($stmt);

    // Prepare response data
    $response['success'] = true;
    $response['data'] = [
        'orderId' => $order['orderId'],
        'userId' => $order['userId'],
        'total' => (float)$order['total'],
        'status' => strtolower($order['status']),
        'createdAt' => $order['createdAt'],
        'reference' => $order['reference'] ?? null,
        'email' => $order['email'],
        'userImage' => $order['userImage'] ? '../' . $order['userImage'] : '../assets/images/default-user.png',
        'phoneNumber' => $order['phoneNumber'] ?? null,
        'trackingNumber' => $trackingNumber,
        'items' => array_map(function ($item) {
            return [
                'name' => $item['name'],
                'quantity' => (int)$item['quantity'],
                'price' => (float)$item['price'],
                'subtotal' => (float)$item['subtotal'],
                'imageURL' => $item['imageURL'] ? '../' . $item['imageURL'] : '../assets/images/default-product.png'
            ];
        }, $items)
    ];

    // Cache the result
    if (extension_loaded('apcu')) {
        apcu_store($cacheKey, $response['data'], 300); // Cache for 5 minutes
    }

    // Log access
    logActivity($conn, 'view_order_details', ['orderId' => $orderId], $_SESSION['admin_id']);

} catch (Exception $e) {
    error_log("Fetch order details failed for order ID $orderId: " . $e->getMessage());
    $response['error'] = $e->getMessage();
    if (empty($response['errorCode'])) {
        $response['errorCode'] = 'SERVER_ERROR';
        http_response_code(500);
    }
}

echo json_encode($response);
?>