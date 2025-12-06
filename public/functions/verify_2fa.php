<?php 
session_start();
require __DIR__ . '/../../config/config.php';
require __DIR__ . '/../../vendor/autoload.php';

use Sonata\GoogleAuthenticator\GoogleAuthenticator;

header('Content-Type: application/json');

$data = json_decode(file_get_contents("php://input"), true);
$otp = $data['otp'] ?? '';

if (empty($_SESSION['user_id'])) {
    echo json_encode(["success" => false, "message" => "User not logged in"]);
    exit;
}

$userId = $_SESSION['user_id'];

// Fetch secret
$stmt = $conn->prepare("SELECT twoFactorSecret FROM users WHERE userId=?");
$stmt->bind_param("i", $userId);
$stmt->execute();
$result = $stmt->get_result();
$row = $result->fetch_assoc();
$secret = $row['twoFactorSecret'] ?? null;

if (!$secret) {
    echo json_encode(["success" => false, "message" => "2FA not initialized"]);
    exit;
}

$g = new GoogleAuthenticator();

// Update the user's 2FA status
if ($g->checkCode($secret, $otp, 2)) {
    $stmt = $conn->prepare("UPDATE users SET twoFactorEnabled=1 WHERE userId=?");
    $stmt->bind_param("i", $userId);
    $stmt->execute();

    echo json_encode(["success" => true]);
} else {
    echo json_encode(["success" => false, "message" => "Invalid code. Try again."]);
}
?>