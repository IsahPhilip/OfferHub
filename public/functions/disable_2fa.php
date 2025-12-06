<?php
session_start();
require __DIR__ . '/../../config/config.php';

header('Content-Type: application/json');

$userId = $_SESSION['user_id'];
$stmt = $conn->prepare("UPDATE users SET twoFactorEnabled=0, twoFactorSecret=NULL WHERE userId=?");
$ok = $stmt->execute([$userId]);

echo json_encode(["success" => $ok]);
?>