<?php
session_start();
require_once __DIR__ . '/../../config/config.php';
require_once __DIR__ . '/../middleware/auth.php';
require_once __DIR__ . '/../functions/permissions.php';
require_once __DIR__ . '/../../vendor/autoload.php';

use PHPMailer\PHPMailer\PHPMailer;

header('Content-Type: application/json');
$response = ['status' => 'error', 'message' => ''];

try {
    $input = json_decode(file_get_contents('php://input'), true);
    if (!$input || !isset($input['csrf_token']) || !verifyCsrfToken($input['csrf_token'])) {
        throw new Exception('Invalid CSRF token');
    }
    if (!isSuperAdmin() && !hasPermission('manage_users')) {
        throw new Exception('Permission denied');
    }
    $userId = intval($input['userId']);
    $email = filter_var($input['email'], FILTER_VALIDATE_EMAIL);
    $message = htmlspecialchars(trim($input['message']));
    $orderId = intval($input['orderId']);
    if (!$userId || !$email || !$message || !$orderId) {
        throw new Exception('Missing required fields');
    }

    $mail = new PHPMailer(true);
    $mail->isSMTP();
    $mail->Host = 'smtp.example.com';
    $mail->SMTPAuth = true;
    $mail->Username = 'your_smtp_username';
    $mail->Password = 'your_smtp_password';
    $mail->SMTPSecure = PHPMailer::ENCRYPTION_STARTTLS;
    $mail->Port = 587;
    $mail->setFrom('no-reply@offerhub.com', 'OfferHub');
    $mail->addAddress($email);
    $mail->Subject = "Order #$orderId Update";
    $mail->Body = "Dear Customer,\n\n$message\n\nBest regards,\nOfferHub Team";
    $mail->AltBody = strip_tags($mail->Body);
    $mail->send();

    $response['status'] = 'success';
    $response['message'] = 'Message sent successfully';
} catch (Exception $e) {
    $response['message'] = $e->getMessage();
}
echo json_encode($response);
?>