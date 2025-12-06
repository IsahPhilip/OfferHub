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

if (!$paymentId) {
    http_response_code(400);
    echo json_encode(['success' => false, 'message' => 'Invalid payment ID']);
    exit;
}

$conn->begin_transaction();
try {
    // Check if the payment method is default
    $stmt = $conn->prepare("SELECT isDefault FROM payment_methods WHERE paymentId = ? AND userId = ?");
    $stmt->bind_param("ii", $paymentId, $user_id);
    $stmt->execute();
    $result = $stmt->get_result();
    $payment = $result->fetch_assoc();
    $stmt->close();

    if ($payment['isDefault']) {
        // Check if there are other payment methods
        $stmt = $conn->prepare("SELECT COUNT(*) as count FROM payment_methods WHERE userId = ? AND paymentId != ?");
        $stmt->bind_param("ii", $user_id, $paymentId);
        $stmt->execute();
        $result = $stmt->get_result();
        $count = $result->fetch_assoc()['count'];
        $stmt->close();

        if ($count === 0) {
            $conn->rollback();
            http_response_code(400);
            echo json_encode(['success' => false, 'message' => 'Cannot remove the only default payment method']);
            exit;
        }
    }

    // Remove the payment method
    $stmt = $conn->prepare("DELETE FROM payment_methods WHERE paymentId = ? AND userId = ?");
    $stmt->bind_param("ii", $paymentId, $user_id);
    $stmt->execute();

    if ($stmt->affected_rows === 0) {
        $conn->rollback();
        http_response_code(404);
        echo json_encode(['success' => false, 'message' => 'Payment method not found']);
        exit;
    }

    $conn->commit();
    echo json_encode(['success' => true, 'message' => 'Payment method removed successfully']);
} catch (Throwable $e) {
    $conn->rollback();
    http_response_code(500);
    echo json_encode(['success' => false, 'message' => 'Database error: ' . $e->getMessage()]);
}

$stmt->close();
$conn->close();
?>