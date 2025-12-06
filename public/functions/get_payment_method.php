<?php
session_start();
require __DIR__ . '/../../config/config.php';
header('Content-Type: application/json');

if (!isset($_SESSION['user_id'])) {
    http_response_code(401);
    echo json_encode(['success' => false, 'message' => 'User not logged in']);
    exit;
}

$user_id = (int)$_SESSION['user_id'];

// Determine context: "manage", "checkout", or "edit"
$context = filter_input(INPUT_GET, 'context', FILTER_SANITIZE_STRING) ?? 'manage';
$paymentId = filter_input(INPUT_GET, 'paymentId', FILTER_VALIDATE_INT);

// Validate context
if (!in_array($context, ['manage', 'checkout', 'edit'])) {
    http_response_code(400);
    echo json_encode(['success' => false, 'message' => 'Invalid context']);
    exit;
}

// Base SQL fields
$fields = "paymentId, paymentMethod, lastFourDigits, expiryDate, label, isDefault";

// Include authorizationCode for checkout only
if ($context === 'checkout') {
    $fields .= ", authorizationCode";
}

if ($paymentId && $context === 'edit') {
    // Fetch single payment method for edit
    $sql = "SELECT $fields FROM payment_methods WHERE userId = ? AND paymentId = ?";
    $stmt = $conn->prepare($sql);
    if (!$stmt) {
        error_log("Prepare failed: " . $conn->error);
        http_response_code(500);
        echo json_encode(['success' => false, 'message' => 'Database prepare error']);
        exit;
    }
    $stmt->bind_param("ii", $user_id, $paymentId);
    $stmt->execute();
    $result = $stmt->get_result();
    $method = $result->fetch_assoc();
    $stmt->close();

    if (!$method) {
        http_response_code(404);
        echo json_encode(['success' => false, 'message' => 'Payment method not found']);
        exit;
    }

    $method['isDefault'] = (int)$method['isDefault']; // Ensure integer
    echo json_encode([
        'success' => true,
        'data' => $method
    ]);
} else {
    // Fetch all payment methods
    $sql = "SELECT $fields FROM payment_methods WHERE userId = ? ORDER BY createdAt DESC";
    $stmt = $conn->prepare($sql);
    $stmt->bind_param("i", $user_id);
    $stmt->execute();
    $result = $stmt->get_result();
    $methods = [];
    while ($row = $result->fetch_assoc()) {
        $row['isDefault'] = (int)$row['isDefault']; // Ensure integer
        $methods[] = $row;
    }
    $stmt->close();

    echo json_encode([
        'success' => true,
        'context' => $context,
        'paymentMethods' => $methods
    ]);
}

$conn->close();
?>