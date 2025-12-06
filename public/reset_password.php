<?php
session_start();
require __DIR__ . '../../config/config.php';
require_once __DIR__ . '/../functions/alert_helper.php';

// Function to sanitize input
function sanitizeInput($data) {
    $data = trim($data);
    $data = stripslashes($data);
    $data = htmlspecialchars($data);
    return $data;
}

$token = $_GET['token'] ?? '';
$valid_token = false;
$email = '';

if ($token) {
    // Validate token
    $stmt = $conn->prepare("SELECT email FROM password_resets WHERE token = ? AND expires_at > NOW()");
    if (!$stmt) {
        error_log("reset_password.php: Failed to prepare token query, Error: " . $conn->error);
        setAlert('error', 'Error', 'An error occurred. Please try again.');
        header("Location: login.php");
        exit;
    }
    $stmt->bind_param("s", $token);
    $stmt->execute();
    $result = $stmt->get_result();
    if ($result->num_rows === 1) {
        $row = $result->fetch_assoc();
        $email = $row['email'];
        $valid_token = true;
    }
    $stmt->close();
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['reset_password'])) {
    if (!$valid_token) {
        setAlert('error', 'Error', 'Invalid or expired token.');
        header("Location: login.php");
        exit;
    }

    $password = $_POST['password'];
    $confirm_password = $_POST['confirm_password'];

    if ($password !== $confirm_password) {
        setAlert('error', 'Error', 'Passwords do not match.');
        header("Location: reset_password.php?token=" . urlencode($token));
        exit;
    }

    if (strlen($password) < 8 || !preg_match('/[A-Za-z]/', $password) || !preg_match('/[0-9]/', $password)) {
        setAlert('error', 'Error', 'Password must be at least 8 characters long and include both letters and numbers.');
        header("Location: reset_password.php?token=" . urlencode($token));
        exit;
    }

    // Update password
    $hashed_password = password_hash($password, PASSWORD_DEFAULT);
    $stmt = $conn->prepare("UPDATE users SET password = ? WHERE email = ?");
    if (!$stmt) {
        error_log("reset_password.php: Failed to prepare update query, Error: " . $conn->error);
        setAlert('error', 'Error', 'An error occurred. Please try again.');
        header("Location: login.php");
        exit;
    }
    $stmt->bind_param("ss", $hashed_password, $email);
    if ($stmt->execute()) {
        // Delete used token
        $stmt = $conn->prepare("DELETE FROM password_resets WHERE token = ?");
        $stmt->bind_param("s", $token);
        $stmt->execute();
        $stmt->close();

        setAlert('success', 'Success', 'Your password has been reset. Please log in.');
        header("Location: login.php");
        exit;
    } else {
        error_log("reset_password.php: Failed to update password for email: $email, Error: " . $conn->error);
        setAlert('error', 'Error', 'Failed to reset password. Please try again.');
        header("Location: reset_password.php?token=" . urlencode($token));
        exit;
    }
}
?>

<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Reset Password - OfferHub</title>
    <link href="https://unpkg.com/boxicons@2.1.2/css/boxicons.min.css" rel='stylesheet'>
    <link rel="stylesheet" href="../public/assets/css/style.css">
    <link rel="stylesheet" href="../public/assets/css/form.css">
    <script src="../public/assets/js/reset_password.js"></script>
</head>
<body>
    <?php require __DIR__ . '/../functions/alert.php'; ?>

    <script>
        window.alertData = <?php
            $alerts = isset($_SESSION['alerts']) ? $_SESSION['alerts'] : [];
            echo json_encode($alerts);
            unset($_SESSION['alerts']);
        ?>;
    </script>

    <div class="container">
        <div class="left-section">
            <div class="welcome-text">
                <img src="../public/assets/icons/OfferHub-Logo.png" alt="OfferHub-logo">
                <h3>Reset Your Password</h3>
                <p class="description">Enter a new password for your account.</p>
            </div>
            <div class="image-container">
                <img src="../public/assets/images/form-illustration.png" alt="">
            </div>
        </div>

        <div class="right-section">
            <div class="form-box">
                <h2>Reset Password</h2>
                <?php if ($valid_token): ?>
                    <form action="reset_password.php?token=<?php echo htmlspecialchars($token); ?>" method="POST" id="reset-password-form">
                        <div class="input-group">
                            <span class="input-icon"><i class='bx bxs-lock-alt'></i></span>
                            <input type="password" id="password" name="password" placeholder="New Password" required>
                            <span class="input-icon toggle-password" onclick="togglePassword('password', 'togglePasswordIcon')">
                                <i id="togglePasswordIcon" class='bx bx-show'></i>
                            </span>
                        </div>
                        <div class="input-group">
                            <span class="input-icon"><i class='bx bxs-lock-alt'></i></span>
                            <input type="password" id="confirm-password" name="confirm_password" placeholder="Confirm Password" required>
                            <span class="input-icon toggle-password" onclick="togglePassword('confirm-password', 'toggleConfirmPasswordIcon')">
                                <i id="toggleConfirmPasswordIcon" class='bx bx-show'></i>
                            </span>
                        </div>
                        <button type="submit" name="reset_password" class="reset-btn"><span class="btn-text">Reset Password</span></button>
                    </form>
                <?php else: ?>
                    <p>Invalid or expired token. <a href="login.php">Try again</a>.</p>
                <?php endif; ?>
                <p class="signup-text">
                    Back to <a href="login.php" class="login-link">Login</a>.
                </p>
            </div>
        </div>
    </div>
</body>
</html>