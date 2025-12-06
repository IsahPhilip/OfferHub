<?php
    session_start();
    require __DIR__ . '/../../config/config.php';
    header('Content-Type: application/json');

    if ($_SERVER['REQUEST_METHOD']!=='POST' || empty($_SESSION['user_id'])) {
        http_response_code(401);
        echo json_encode(['success'=>false,'message'=>'Unauthorized']);
        exit;
    }

    $userId    = (int)$_SESSION['user_id'];
    $paymentId = (int)($_POST['paymentId'] ?? 0);

    $conn->begin_transaction();
    try {
        $stmt = $conn->prepare("UPDATE payment_methods SET isDefault=0 WHERE userId=?");
        $stmt->bind_param("i", $userId);
        $stmt->execute(); $stmt->close();

        $stmt = $conn->prepare("UPDATE payment_methods SET isDefault=1 WHERE userId=? AND paymentId=?");
        $stmt->bind_param("ii", $userId, $paymentId);
        $stmt->execute(); $stmt->close();

        $conn->commit();
        echo json_encode(['success'=>true]);
    } catch (Throwable $e) {
        $conn->rollback();
        http_response_code(500);
        echo json_encode(['success'=>false,'message'=>'Database error: '.$e->getMessage()]);
    }
    $conn->close();
?>