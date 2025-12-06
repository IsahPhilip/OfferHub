<?php
    session_start();
    require __DIR__ . '/../../config/config.php';
    header('Content-Type: application/json');

    if ($_SERVER['REQUEST_METHOD'] !== 'POST' || !isset($_SESSION['user_id'])) {
        http_response_code(401);
        echo json_encode(['success' => false, 'message' => 'Invalid request or user not logged in']);
        exit;
    }

    $user_id = (int)$_SESSION['user_id'];

    // Expect fields from payment provider
    $authorizationCode = trim($_POST['authorizationCode'] ?? '');
    $paymentMethod = trim($_POST['paymentMethod'] ?? '');
    $lastFourDigits = trim($_POST['lastFourDigits'] ?? '');
    $expiryDate = trim($_POST['expiryDate'] ?? '');
    $label = trim($_POST['label'] ?? '');

    if (empty($authorizationCode) || empty($paymentMethod) || empty($lastFourDigits) || empty($expiryDate)) {
        http_response_code(400);
        echo json_encode(['success' => false, 'message' => 'Invalid payment details']);
        exit;
    }

    if (!preg_match('/^[a-zA-Z]+$/i', $paymentMethod)) {
        http_response_code(400);
        echo json_encode(['success' => false, 'message' => 'Invalid Payment method']);
        exit;
    }
    if (!preg_match('/^\d{4}$/', $lastFourDigits)) {
        http_response_code(400);
        echo json_encode(['success' => false, 'message' => 'Invalid last 4 digits']);
        exit;
    }
    if (!preg_match('/^(0[1-9]|1[0-2])\/\d{2}$/', $expiryDate)) {
        http_response_code(400);
        echo json_encode(['success' => false, 'message' => 'Invalid expiry date']);
        exit;
    }

    // Save minimal PCI-safe details
    $stmt = $conn->prepare("INSERT INTO payment_methods (userId, authorizationCode, paymentMethod, lastFourDigits, expiryDate, label, createdAt) VALUES (?, ?, ?, ?, ?, ?, NOW())");
    $stmt->bind_param("isssss", $user_id, $authorizationCode, $paymentMethod, $lastFourDigits, $expiryDate, $label);

    if ($stmt->execute()) {
        echo json_encode(['success' => true, 'message' => 'Payment method added successfully']);
    } else {
        error_log("Failed to add payment method for user $user_id: " . $stmt->error);
        http_response_code(500);
        echo json_encode(['success' => false, 'message' => 'Failed to add payment method']);
    }

    $stmt->close();
    $conn->close();
?>