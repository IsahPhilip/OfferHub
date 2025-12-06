<?php
session_start();
require_once __DIR__ . '/../middleware/auth.php';
require_once __DIR__ . '/../../vendor/autoload.php';
require_once __DIR__ . '/../../functions/alert_helper.php';
require_once __DIR__ . '/../../config/config.php';

use PHPGangsta_GoogleAuthenticator as GoogleAuthenticator;

header('Content-Type: application/json');

if ($_SERVER['REQUEST_METHOD'] !== 'POST' || !verifyCsrfToken($_POST['csrf_token'])) {
    echo json_encode(['success' => false, 'error' => 'Invalid CSRF token or request method']);
    exit;
}

if (!hasPermission('manage_security_settings')) {
    echo json_encode(['success' => false, 'error' => 'Permission denied']);
    exit;
}

try {
    $ga = new GoogleAuthenticator();
    $secret = $ga->createSecret();

    // Fetch admin details
    $query = "SELECT adminName FROM admin WHERE adminId = ?";
    $stmt = mysqli_prepare($conn, $query);
    mysqli_stmt_bind_param($stmt, 'i', $_SESSION['admin_id']);
    mysqli_stmt_execute($stmt);
    $admin = mysqli_stmt_get_result($stmt)->fetch_assoc();
    mysqli_stmt_close($stmt);

    if (!$admin) {
        throw new Exception('Admin not found');
    }

    // Generate QR code URL
    $qrCodeUrl = $ga->getQRCodeGoogleUrl('OfferHub:' . $admin['adminName'], $secret);

    // Save secret to database
    $query = "UPDATE admin SET twoFactorSecret = ? WHERE adminId = ?";
    $stmt = mysqli_prepare($conn, $query);
    mysqli_stmt_bind_param($stmt, 'si', $secret, $_SESSION['admin_id']);
    mysqli_stmt_execute($stmt);
    mysqli_stmt_close($stmt);

    echo json_encode(['success' => true, 'qrCodeUrl' => $qrCodeUrl]);
} catch (Exception $e) {
    echo json_encode(['success' => false, 'error' => $e->getMessage()]);
}
?>