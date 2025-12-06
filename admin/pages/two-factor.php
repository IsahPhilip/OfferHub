<?php
// Set session timeout (e.g., 30 minutes)
ini_set('session.gc_maxlifetime', 1800);
session_set_cookie_params(1800);

session_start();
session_regenerate_id(true);
require_once __DIR__ . '/../../config/config.php';
require_once __DIR__ . '/../../functions/alert_helper.php';
require_once __DIR__ . '../../middleware/session_utils.php';

// Ensure the user has just passed login but needs 2FA
if (!isset($_SESSION['2fa_pending']) || !$_SESSION['2fa_pending'] || !isset($_SESSION['2fa_email'])) {
    header('Location: login.php');
    exit;
}

$email = $_SESSION['2fa_email'];

// Handle form submission
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $code = trim($_POST['code'] ?? '');

    if (empty($code)) {
        setAlert('error', 'Error', 'Please enter your verification code.');
    } else {
        // Example: Fetch expected code from DB or session
        $query = "SELECT twoFactorCode, twoFactorExpiry, adminId, role, permissions 
                  FROM admin_settings s 
                  INNER JOIN admin a ON a.adminId = s.adminId
                  WHERE a.email = ?";
        $stmt = mysqli_prepare($conn, $query);
        mysqli_stmt_bind_param($stmt, "s", $email);
        mysqli_stmt_execute($stmt);
        $result = mysqli_stmt_get_result($stmt);
        $admin = mysqli_fetch_assoc($result);
        mysqli_stmt_close($stmt);

        if ($admin) {
            if ($admin['twoFactorCode'] === $code && strtotime($admin['twoFactorExpiry']) > time()) {
                // Success: Create full admin session
                $sessionToken = createAdminSession($admin['adminId']);
                
                $_SESSION['admin_id'] = $admin['adminId'];
                $_SESSION['role'] = $admin['role'];
                $_SESSION['current_session_token'] = $sessionToken;

                // Set permissions
                require_once __DIR__ . '../functions/permissions.php';
                $permissions = getRolePermissions($admin['role']);
                if (!empty($admin['permissions'])) {
                    $custom_permissions = json_decode($admin['permissions'], true);
                    if (is_array($custom_permissions)) {
                        $permissions = array_unique(array_merge($permissions, $custom_permissions));
                    }
                }
                $_SESSION['permissions'] = $permissions;

                // Clear 2FA session flags
                unset($_SESSION['2fa_pending'], $_SESSION['2fa_email']);

                // Log success
                $query = "INSERT INTO audit_logs (adminId, action, resource, ip, createdAt) 
                          VALUES (?, '2fa_verify', 'admin_login', ?, NOW())";
                $stmt = mysqli_prepare($conn, $query);
                $ip = $_SERVER['REMOTE_ADDR'];
                mysqli_stmt_bind_param($stmt, 'is', $admin['adminId'], $ip);
                mysqli_stmt_execute($stmt);
                mysqli_stmt_close($stmt);

                header('Location: ../admin/pages/dashboard.php');
                exit;
            } else {
                setAlert('error', 'Error', 'Invalid or expired verification code.');
            }
        } else {
            setAlert('error', 'Error', 'Account not found for 2FA verification.');
        }
    }
}
?>

<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Two-Factor Verification - OfferHub</title>
    <link rel="stylesheet" href="../../public/assets/css/form.css">
    <link href="https://unpkg.com/boxicons@2.1.2/css/boxicons.min.css" rel='stylesheet'>
</head>
<body>
    <?php require __DIR__ . '/../../functions/alert.php'; ?>
    <div class="container">
        <div class="form-box">
            <h2>Two-Factor Verification</h2>
            <p style="font-size:14px; margin-bottom:15px; color:#666;">
                Enter the 6-digit code sent to your email or authenticator app.
            </p>
            <form method="POST">
                <div class="input-group">
                    <span class="input-icon"><i class='bx bx-key'></i></span>
                    <input type="text" id="code" name="code" placeholder="Enter 2FA code" required maxlength="6">
                </div>
                <button type="submit" class="login-btn">Verify</button>
            </form>
            <div class="forgot-password">
                <a href="resend-2fa.php">Didn’t get the code? Resend</a>
            </div>
        </div>
    </div>
</body>
</html>