<?php
session_start();
require __DIR__ . '/../../config/config.php';
require __DIR__ . '/../../functions/activity_logger.php';
require __DIR__ . '/../../vendor/autoload.php';

use Ratchet\Client;

header('Content-Type: application/json');

if ($_SERVER['REQUEST_METHOD'] !== 'POST' || !isset($_POST['productId'])) {
    echo json_encode(['success' => false, 'message' => 'Invalid request']);
    exit;
}

$csrf_token = $_POST['csrf_token'] ?? '';
if (!verifyCsrfToken($csrf_token)) {
    echo json_encode(['success' => false, 'message' => 'Invalid CSRF token']);
    exit;
}

$user_id = $_SESSION['user_id'] ?? null;
if (!$user_id) {
    echo json_encode(['success' => false, 'message' => 'Please log in to add items to your cart']);
    exit;
}

$product_id = (int)$_POST['productId'];
$quantity = (int)($_POST['quantity'] ?? 1);
$size = isset($_POST['size']) && $_POST['size'] !== '' ? $_POST['size'] : null;
$color = isset($_POST['color']) && $_POST['color'] !== '' ? $_POST['color'] : null;

// Validate product exists and has stock
$query = "SELECT stock FROM products WHERE productId = ?";
$stmt = mysqli_prepare($conn, $query);
if (!$stmt) {
    error_log('Product query prepare failed: ' . mysqli_error($conn));
    echo json_encode(['success' => false, 'message' => 'Database error']);
    exit;
}
mysqli_stmt_bind_param($stmt, "i", $product_id);
mysqli_stmt_execute($stmt);
$result = mysqli_stmt_get_result($stmt);

if (!$result || mysqli_num_rows($result) === 0) {
    echo json_encode(['success' => false, 'message' => 'Product not found']);
    exit;
}

$product = mysqli_fetch_assoc($result);
mysqli_stmt_close($stmt);

if ($product['stock'] < $quantity) {
    echo json_encode(['success' => false, 'message' => 'Insufficient stock available']);
    exit;
}

// Check if the product is already in the cart
$query = "SELECT quantity FROM cart WHERE userId = ? AND productId = ? AND (size = ? OR (? IS NULL AND size IS NULL)) AND (color = ? OR (? IS NULL AND color IS NULL))";
$stmt = mysqli_prepare($conn, $query);
if (!$stmt) {
    error_log('Cart check query prepare failed: ' . mysqli_error($conn));
    echo json_encode(['success' => false, 'message' => 'Database error']);
    exit;
}
mysqli_stmt_bind_param($stmt, "iissss", $user_id, $product_id, $size, $size, $color, $color);
mysqli_stmt_execute($stmt);
$result = mysqli_stmt_get_result($stmt);

$success = false;
if (mysqli_num_rows($result) > 0) {
    // Product exists in cart, update quantity
    $row = mysqli_fetch_assoc($result);
    $new_quantity = $row['quantity'] + $quantity;
    $update_query = "UPDATE cart SET quantity = ?, updatedAt = NOW() WHERE userId = ? AND productId = ? AND (size = ? OR (? IS NULL AND size IS NULL)) AND (color = ? OR (? IS NULL AND color IS NULL))";
    $update_stmt = mysqli_prepare($conn, $update_query);
    if (!$update_stmt) {
        error_log('Cart update query prepare failed: ' . mysqli_error($conn));
        echo json_encode(['success' => false, 'message' => 'Database error']);
        exit;
    }
    mysqli_stmt_bind_param($update_stmt, "iiissss", $new_quantity, $user_id, $product_id, $size, $size, $color, $color);
    $success = mysqli_stmt_execute($update_stmt);
    mysqli_stmt_close($update_stmt);
} else {
    // Add new product to cart
    $insert_query = "INSERT INTO cart (userId, productId, quantity, size, color, createdAt, updatedAt) VALUES (?, ?, ?, ?, ?, NOW(), NOW())";
    $insert_stmt = mysqli_prepare($conn, $insert_query);
    if (!$insert_stmt) {
        error_log('Cart insert query prepare failed: ' . mysqli_error($conn));
        echo json_encode(['success' => false, 'message' => 'Database error']);
        exit;
    }
    mysqli_stmt_bind_param($insert_stmt, "iiiss", $user_id, $product_id, $quantity, $size, $color);
    $success = mysqli_stmt_execute($insert_stmt);
    mysqli_stmt_close($insert_stmt);
}

// Log add_to_cart event and trigger WebSocket cart_update if successful
if ($success) {
    logActivity($conn, 'conversion_funnel', ['stage' => 'add_to_cart'], $user_id);

    // Trigger WebSocket cart_update
    Ratchet\Client\connect('ws://localhost:8080')->then(function($ws_conn) use ($user_id) {
        $ws_conn->send(json_encode([
            'type' => 'cart_update',
            'userId' => $user_id
        ]));
        $ws_conn->close();
    }, function($e) {
        error_log("WebSocket error in add_to_cart: " . $e->getMessage());
    });
}

echo json_encode([
    'success' => $success,
    'message' => $success ? 'Product added to cart successfully' : 'Failed to add product to cart'
]);
mysqli_close($conn);
?>