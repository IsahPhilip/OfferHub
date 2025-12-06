<?php
session_start();
require_once __DIR__ . '/../../config/config.php';
require_once __DIR__ . '/../../vendor/autoload.php';
require_once __DIR__ . '/../../functions/alert_helper.php';
require_once __DIR__ . '/../../functions/notification_helper.php';

use PHPMailer\PHPMailer\PHPMailer;
use PHPMailer\PHPMailer\Exception;

// Validate invite token
$token = filter_input(INPUT_GET, 'token', FILTER_SANITIZE_STRING);
$admin = null;
$error = '';

if (!$token) {
    setAlert('error', 'Invalid Invitation', 'No invitation token provided.');
    header('Location: login.php');
    exit;
}

try {
    $query = "SELECT adminId, email, role, inviteExpires FROM admin WHERE inviteToken = ? AND inviteExpires > NOW()";
    $stmt = mysqli_prepare($conn, $query);
    mysqli_stmt_bind_param($stmt, 's', $token);
    mysqli_stmt_execute($stmt);
    $result = mysqli_stmt_get_result($stmt);
    $admin = mysqli_fetch_assoc($result);
    mysqli_stmt_close($stmt);

    if (!$admin) {
        throw new Exception('Invalid or expired invitation token.');
    }
} catch (Exception $e) {
    setAlert('error', 'Invalid Invitation', $e->getMessage());
    header('Location: login.php');
    exit;
}

// Handle form submission
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'accept-invite') {
    $adminName = filter_input(INPUT_POST, 'admin_name', FILTER_SANITIZE_STRING);
    $password = $_POST['password'];
    $confirmPassword = $_POST['confirm_password'];
    $phoneNumber = filter_input(INPUT_POST, 'phone_number', FILTER_SANITIZE_STRING);

    // Generate CSRF token if not set
    if (!isset($_SESSION['csrf_token'])) {
        $_SESSION['csrf_token'] = bin2hex(random_bytes(16));
    }

    // Verify CSRF token
    if (!isset($_POST['csrf_token']) || $_POST['csrf_token'] !== $_SESSION['csrf_token']) {
        setAlert('error', 'Security Error', 'Invalid CSRF token.');
    } else {
        try {
            // Validate inputs
            if (empty($adminName)) {
                throw new Exception('Admin name is required.');
            }
            if (strlen($adminName) < 3 || strlen($adminName) > 50) {
                throw new Exception('Admin name must be between 3 and 50 characters.');
            }
            if (strlen($password) < 8) {
                throw new Exception('Password must be at least 8 characters long.');
            }
            if ($password !== $confirmPassword) {
                throw new Exception('Passwords do not match.');
            }
            if ($phoneNumber && !preg_match('/^\+?[0-9]{10,20}$/', $phoneNumber)) {
                throw new Exception('Invalid phone number format.');
            }

            // Hash password
            $hashedPassword = password_hash($password, PASSWORD_DEFAULT);

            // Start transaction
            mysqli_begin_transaction($conn);

            // Update admin record
            $query = "UPDATE admin SET adminName = ?, password = ?, phoneNumber = ?, inviteToken = NULL, inviteExpires = NULL, status = 'Active', lastActive = NOW() WHERE adminId = ?";
            $stmt = mysqli_prepare($conn, $query);
            $nullPhone = $phoneNumber ?: null;
            mysqli_stmt_bind_param($stmt, 'sssi', $adminName, $hashedPassword, $nullPhone, $admin['adminId']);
            if (!mysqli_stmt_execute($stmt)) {
                throw new Exception('Failed to update admin account: ' . mysqli_error($conn));
            }
            mysqli_stmt_close($stmt);

            // Send welcome notification
            sendAdminNotification(
                $conn,
                $admin['adminId'],
                'account',
                'Welcome to OfferHub',
                "Your account has been successfully set up as a {$admin['role']}. You can now log in to the admin panel."
            );

            // Log audit
            $logQuery = "INSERT INTO audit_logs (adminId, action, resource, ipAddress, createdAt) VALUES (?, 'accept_invite', ?, ?, NOW())";
            $logStmt = mysqli_prepare($conn, $logQuery);
            $ip = $_SERVER['REMOTE_ADDR'];
            $resource = 'admin_' . $admin['adminId'];
            mysqli_stmt_bind_param($logStmt, 'iss', $admin['adminId'], $resource, $ip);
            mysqli_stmt_execute($logStmt);
            mysqli_stmt_close($logStmt);

            // Commit transaction
            mysqli_commit($conn);

            setAlert('success', 'Account Created', 'Your account has been successfully set up. Please log in.');
            header('Location: login.php');
            exit;
        } catch (Exception $e) {
            mysqli_rollback($conn);
            $error = $e->getMessage();
            setAlert('error', 'Setup Error', $error);
        }
    }
}

// Generate CSRF token for the form
if (!isset($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(16));
}
?>

<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Accept Invitation - OfferHub Admin</title>
    <link rel="stylesheet" href="../assets/css/style.css">
    <link href="https://unpkg.com/boxicons@2.1.2/css/boxicons.min.css" rel="stylesheet">
    <style>
        .container {
            max-width: 500px;
            margin: 50px auto;
            padding: 20px;
            background: #fff;
            border-radius: 8px;
            box-shadow: 0 0 10px rgba(0,0,0,0.1);
        }
        .form-group {
            margin-bottom: 15px;
        }
        .form-group label {
            display: block;
            margin-bottom: 5px;
            font-weight: bold;
        }
        .form-group input {
            width: 100%;
            padding: 8px;
            border: 1px solid #ddd;
            border-radius: 4px;
        }
        .error {
            color: red;
            font-size: 0.9em;
            margin-top: 5px;
        }
        .buttons {
            display: flex;
            gap: 10px;
        }
        .buttons button {
            padding: 10px 20px;
            border: none;
            border-radius: 4px;
            cursor: pointer;
        }
        .buttons button[type="submit"] {
            background: #007bff;
            color: white;
        }
        .buttons button[type="button"] {
            background: #6c757d;
            color: white;
        }
    </style>
</head>
<body>
    <?php include __DIR__ . '/../../functions/alert.php'; ?>
    <div class="container">
        <h2>Accept Your Invitation</h2>
        <p>Welcome! Please complete the form below to set up your OfferHub admin account.</p>
        <?php if ($error): ?>
            <p class="error"><?php echo htmlspecialchars($error); ?></p>
        <?php endif; ?>
        <form method="POST" action="accept-invite.php?token=<?php echo htmlspecialchars($token); ?>">
            <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($_SESSION['csrf_token']); ?>">
            <input type="hidden" name="action" value="accept-invite">
            <div class="form-group">
                <label for="email">Email Address</label>
                <input type="email" id="email" value="<?php echo htmlspecialchars($admin['email']); ?>" disabled>
            </div>
            <div class="form-group">
                <label for="admin_name">Full Name</label>
                <input type="text" id="admin_name" name="admin_name" value="<?php echo htmlspecialchars($_POST['admin_name'] ?? ''); ?>" required>
            </div>
            <div class="form-group">
                <label for="password">Password</label>
                <input type="password" id="password" name="password" required>
            </div>
            <div class="form-group">
                <label for="confirm_password">Confirm Password</label>
                <input type="password" id="confirm_password" name="confirm_password" required>
            </div>
            <div class="form-group">
                <label for="phone_number">Phone Number (Optional)</label>
                <input type="text" id="phone_number" name="phone_number" value="<?php echo htmlspecialchars($_POST['phone_number'] ?? ''); ?>" placeholder="+1234567890">
            </div>
            <div class="buttons">
                <button type="submit">Create Account</button>
                <button type="button" onclick="window.location.href='login.php'">Cancel</button>
            </div>
        </form>
    </div>
</body>
</html>