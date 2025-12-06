<?php
session_start();
require __DIR__ . '../../config/config.php';
require __DIR__ . '../../vendor/autoload.php';
require_once __DIR__ . '../../functions/alert_helper.php';

use PHPMailer\PHPMailer\PHPMailer;
use PHPMailer\PHPMailer\Exception;

// Function to sanitize input
function sanitizeInput($data) {
    $data = trim($data);
    $data = stripslashes($data);
    $data = htmlspecialchars($data);
    return $data;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['reset'])) {
    $email = sanitizeInput($_POST['email']);

    // Validate email
    if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
        setAlert('error', 'Error', 'Invalid email address.');
        header("Location: ../public/login.php");
        exit;
    }

    // Check if email exists
    $stmt = $conn->prepare("SELECT userId FROM users WHERE email = ?");
    if (!$stmt) {
        error_log("forgot_password.php: Failed to prepare query, Error: " . $conn->error);
        setAlert('error', 'Error', 'An error occurred. Please try again.');
        header("Location: ../public/login.php");
        exit;
    }
    $stmt->bind_param("s", $email);
    $stmt->execute();
    $result = $stmt->get_result();
    $stmt->close();

    if ($result->num_rows === 0) {
        setAlert('error', 'Error', 'Email not found.');
        header("Location: ../public/login.php");
        exit;
    }

    // Generate reset token
    $token = bin2hex(random_bytes(32));
    $expires_at = date('Y-m-d H:i:s', strtotime('+1 hour'));

    // Store token in password_resets table
    $stmt = $conn->prepare("INSERT INTO password_resets (email, token, created_at, expires_at) VALUES (?, ?, NOW(), ?)");
    if (!$stmt) {
        error_log("forgot_password.php: Failed to prepare insert query, Error: " . $conn->error);
        setAlert('error', 'Error', 'An error occurred. Please try again.');
        header("Location: ../public/login.php");
        exit;
    }
    $stmt->bind_param("sss", $email, $token, $expires_at);
    if (!$stmt->execute()) {
        error_log("forgot_password.php: Failed to insert token for email: $email, Error: " . $conn->error);
        setAlert('error', 'Error', 'An error occurred. Please try again.');
        header("Location: ../public/login.php");
        exit;
    }
    $stmt->close();

    // Send reset email
    $mail = new PHPMailer(true);
    try {
        $mail->isSMTP();
        $mail->Host = SMTP_HOST;
        $mail->SMTPAuth = true;
        $mail->Username = SMTP_USERNAME;
        $mail->Password = SMTP_PASSWORD;
        $mail->SMTPSecure = PHPMailer::ENCRYPTION_STARTTLS;
        $mail->Port = SMTP_PORT;

        $mail->setFrom(SMTP_FROM_EMAIL, SMTP_FROM_NAME);
        $mail->addAddress($email);

        $reset_link = "https://offerhub.com/public/reset_password.php?token=" . urlencode($token);
        $mail->isHTML(true);
        $mail->Subject = 'OfferHub Password Reset';
        $mail->Body = "
            <h2>Password Reset Request</h2>
            <p>Click the link below to reset your password:</p>
            <a href='$reset_link'>Reset Password</a>
            <p>This link will expire in 1 hour.</p>
            <p>If you did not request a password reset, please ignore this email.</p>
        ";
        $mail->AltBody = "Click this link to reset your password: $reset_link\nThis link will expire in 1 hour.\nIf you did not request a password reset, please ignore this email.";

        $mail->send();
        setAlert('success', 'Success', 'A password reset link has been sent to your email.');
        header("Location: ../public/login.php");
        exit;
    } catch (Exception $e) {
        error_log("forgot_password.php: Failed to send email to $email, Error: " . $mail->ErrorInfo);
        setAlert('error', 'Error', 'Failed to send reset email. Please try again.');
        header("Location: ../public/login.php");
        exit;
    }
} else {
    setAlert('error', 'Error', 'Invalid request.');
    header("Location: ../public/login.php");
    exit;
}
?>