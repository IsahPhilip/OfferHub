<?php
session_start();
require __DIR__ . '/../../config/config.php';
require __DIR__ . '/../../vendor/autoload.php';

use Sonata\GoogleAuthenticator\GoogleAuthenticator;
use Sonata\GoogleAuthenticator\GoogleQrUrl;

header('Content-Type: application/json');

// Generate new secret for the user
$g = new GoogleAuthenticator();
$secret = $g->generateSecret();

// Save secret in DB
$userId = $_SESSION['user_id'];
$stmt = $conn->prepare("UPDATE users SET twoFactorSecret=? WHERE userId=?");
$stmt->execute([$secret, $userId]);

// Generate QR Code URL
$appName = "OfferHub Ecommerce";
$qrCodeUrl = GoogleQrUrl::generate($userId, $secret, $appName);

echo json_encode([
    "success" => true,
    "qrCodeUrl" => $qrCodeUrl
]);
?>