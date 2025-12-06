<?php
session_start();
require_once __DIR__ . '/../middleware/auth.php';
require_once __DIR__ . '/../functions/permissions.php';
require_once __DIR__ . '/../../config/config.php';

// Restrict to users with manage_products or view_products permission
if (!isSuperAdmin() && !hasPermission('manage_products') && !hasPermission('view_products')) {
    header('Content-Type: application/json', true, 403);
    echo json_encode(['error' => 'Unauthorized']);
    exit;
}

// Validate CSRF token
if (!isset($_GET['csrf_token']) || !verifyCsrfToken($_GET['csrf_token'])) {
    header('Content-Type: application/json', true, 403);
    echo json_encode(['error' => 'Invalid CSRF token']);
    exit;
}

// Validate product ID
$productId = isset($_GET['id']) ? (int)$_GET['id'] : 0;
if ($productId <= 0) {
    header('Content-Type: application/json', true, 400);
    echo json_encode(['error' => 'Invalid product ID']);
    exit;
}

global $conn;
$query = "
    SELECT p.*, c.name as categoryName, b.name as brandName
    FROM products p
    LEFT JOIN categories c ON p.categoryId = c.categoryId
    LEFT JOIN brands b ON p.brandId = b.brandId
    WHERE p.productId = ?
";
$stmt = mysqli_prepare($conn, $query);
mysqli_stmt_bind_param($stmt, 'i', $productId);
mysqli_stmt_execute($stmt);
$result = mysqli_stmt_get_result($stmt);
$product = mysqli_fetch_assoc($result);
mysqli_stmt_close($stmt);

if (!$product) {
    header('Content-Type: application/json', true, 404);
    echo json_encode(['error' => 'Product not found']);
    exit;
}

header('Content-Type: application/json');
echo json_encode($product);
exit;