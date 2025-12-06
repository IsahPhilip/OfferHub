<?php
session_start();
require __DIR__ . '/../../config/config.php';

header('Content-Type: application/json');

if (!isset($_SESSION['user_id']) || $_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(403);
    echo json_encode(['success' => false, 'message' => 'Unauthorized access']);
    exit;
}

$user_id = (int)$_SESSION['user_id'];
$product_id = isset($_POST['productId']) ? (int)$_POST['productId'] : 0;
$action = isset($_POST['action']) ? $_POST['action'] : '';

if ($product_id <= 0 || !in_array($action, ['add', 'remove'])) {
    http_response_code(400);
    echo json_encode(['success' => false, 'message' => 'Invalid request']);
    exit;
}

if ($action === 'add') {
    $query = "INSERT INTO bookmarks (userId, productId, bookmarked_at) VALUES (?, ?, NOW())";
    $stmt = mysqli_prepare($conn, $query);
    if (!$stmt) {
        error_log('Bookmark insert query prepare failed: ' . mysqli_error($conn));
        http_response_code(500);
        echo json_encode(['success' => false, 'message' => 'Database error']);
        exit;
    }
    mysqli_stmt_bind_param($stmt, "ii", $user_id, $product_id);
    $success = mysqli_stmt_execute($stmt);
    mysqli_stmt_close($stmt);
    if ($success) {
        http_response_code(200);
        echo json_encode(['success' => true, 'action' => 'added', 'message' => 'Product added to bookmarks']);
    } else {
        http_response_code(500);
        echo json_encode(['success' => false, 'message' => 'Failed to add bookmark']);
    }
} elseif ($action === 'remove') {
    $query = "DELETE FROM bookmarks WHERE userId = ? AND productId = ?";
    $stmt = mysqli_prepare($conn, $query);
    if (!$stmt) {
        error_log('Bookmark delete query prepare failed: ' . mysqli_error($conn));
        http_response_code(500);
        echo json_encode(['success' => false, 'message' => 'Database error']);
        exit;
    }
    mysqli_stmt_bind_param($stmt, "ii", $user_id, $product_id);
    $success = mysqli_stmt_execute($stmt);
    $affected_rows = mysqli_stmt_affected_rows($stmt);
    mysqli_stmt_close($stmt);
    if ($success && $affected_rows > 0) {
        http_response_code(200);
        echo json_encode(['success' => true, 'action' => 'removed', 'message' => 'Product removed from bookmarks']);
    } else {
        http_response_code(404);
        echo json_encode(['success' => false, 'message' => 'Bookmark not found']);
    }
}

mysqli_close($conn);
?>