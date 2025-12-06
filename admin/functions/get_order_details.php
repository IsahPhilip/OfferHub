<?php
require_once __DIR__ . '/../middleware/auth.php';
require_once __DIR__ . '/../../config/config.php';

header('Content-Type: application/json');

// Optional CSRF check for GET requests
if (isset($_SERVER['HTTP_X_CSRF_TOKEN']) && !verifyCsrfToken($_SERVER['HTTP_X_CSRF_TOKEN'])) {
    echo json_encode(['error' => 'CSRF token validation failed']);
    exit;
}

if (!isset($_GET['order_id']) || !is_numeric($_GET['order_id'])) {
    echo json_encode(['error' => 'Invalid order ID']);
    exit;
}

$orderId = intval($_GET['order_id']);

try {
    $query = "SELECT o.orderId, o.quantity, o.total, o.status, o.createdAt, 
                     u.userName, u.userImage, p.name as product_name, p.price, 
                     pi.imageURL 
              FROM orders o 
              JOIN users u ON o.userId = u.userId 
              JOIN products p ON o.productId = p.productId 
              LEFT JOIN product_images pi ON p.productId = pi.productId AND pi.isMain = 1 
              WHERE o.orderId = ? AND o.archived = 0";
    $stmt = mysqli_prepare($conn, $query);
    mysqli_stmt_bind_param($stmt, 'i', $orderId);
    mysqli_stmt_execute($stmt);
    $result = mysqli_stmt_get_result($stmt);
    $order = mysqli_fetch_assoc($result);
    mysqli_stmt_close($stmt);

    if (!$order) {
        echo json_encode(['error' => 'Order not found']);
        exit;
    }

    $response = [
        'orderId' => $order['orderId'],
        'customer' => $order['userName'],
        'userImage' => $order['userImage'],
        'status' => $order['status'],
        'date' => date('M j, H:i', strtotime($order['createdAt'])),
        'total' => $order['total'],
        'items' => [
            [
                'name' => $order['product_name'],
                'quantity' => $order['quantity'],
                'price' => $order['total'],
                'image' => $order['imageURL']
            ]
        ]
    ];

    echo json_encode($response);
} catch (Exception $e) {
    echo json_encode(['error' => 'Failed to fetch order details: ' . $e->getMessage()]);
}
?>