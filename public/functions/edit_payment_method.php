<?php
session_start();
require __DIR__ . '/../../config/config.php';

header('Content-Type: application/json');

if ($_SERVER['REQUEST_METHOD'] !== 'POST' || !isset($_SESSION['user_id'])) {
    http_response_code(401);
    echo json_encode(['success' => false, 'message' => 'Unauthorized']);
    exit;
}

$user_id = (int)$_SESSION['user_id'];
$paymentId = filter_input(INPUT_POST, 'paymentId', FILTER_VALIDATE_INT);
$label = trim($_POST['label'] ?? '');
$setDefault = filter_input(INPUT_POST, 'setDefault', FILTER_VALIDATE_INT, ['options' => ['default' => 0]]);

if (!$paymentId) {
    http_response_code(400);
    echo json_encode(['success' => false, 'message' => 'Invalid payment ID']);
    exit;
}

$conn->begin_transaction();
try {
    // If setting as default, reset other defaults
    if ($setDefault) {
        $stmt = $conn->prepare("UPDATE payment_methods SET isDefault = 0 WHERE userId = ?");
        $stmt->bind_param("i", $user_id);
        $stmt->execute();
        $stmt->close();
    }

    // Update the payment method
    $stmt = $conn->prepare("UPDATE payment_methods SET label = ?, isDefault = ? WHERE paymentId = ? AND userId = ?");
    $stmt->bind_param("siii", $label, $setDefault, $paymentId, $user_id);
    $stmt->execute();

    if ($stmt->affected_rows === 0) {
        $conn->rollback();
        http_response_code(404);
        echo json_encode(['success' => false, 'message' => 'Payment method not found or no changes made']);
        exit;
    }

    $conn->commit();
    echo json_encode(['success' => true, 'message' => 'Payment method updated successfully']);
} catch (Throwable $e) {
    $conn->rollback();
    http_response_code(500);
    echo json_encode(['success' => false, 'message' => 'Database error: ' . $e->getMessage()]);
}

$stmt->close();
$conn->close();
?>