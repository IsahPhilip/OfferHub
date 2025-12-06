<?php
// Set session timeout (30 minutes)
ini_set('session.gc_maxlifetime', 1800);
session_set_cookie_params(1800);

session_start();
session_regenerate_id(true);
require_once __DIR__ . '../../config/config.php';
require_once __DIR__ . '../functions/permissions.php';
require_once __DIR__ . '/../functions/alert_helper.php';
require_once __DIR__ . '../middleware/session_utils.php';
require_once __DIR__ . '../functions/csrf.php';

// Prevent logged-in users from accessing login page
if (isset($_SESSION['admin_id'])) {
    header('Location: ../admin/pages/dashboard.php');
    exit;
}

// Generate CSRF token
if (!isset($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}

// Rate limiting for login attempts
function checkLoginAttempts($ip) {
    $key = "login_attempts_{$ip}";
    if (!isset($_SESSION[$key])) {
        $_SESSION[$key] = [
            'attempts' => 0,
            'last_attempt_time' => time()
        ];
    }
    $attempts = $_SESSION[$key];
    $timeSinceLastAttempt = time() - $attempts['last_attempt_time'];
    if ($timeSinceLastAttempt > 900) {
        $_SESSION[$key]['attempts'] = 0;
        $_SESSION[$key]['last_attempt_time'] = time();
    }
    return $_SESSION[$key]['attempts'] >= 5;
}

function recordLoginAttempt($ip, $success) {
    $key = "login_attempts_{$ip}";
    if (!isset($_SESSION[$key])) {
        $_SESSION[$key] = [
            'attempts' => 0,
            'last_attempt_time' => time()
        ];
    }
    if (!$success) {
        $_SESSION[$key]['attempts']++;
        $_SESSION[$key]['last_attempt_time'] = time();
    } else {
        $_SESSION[$key]['attempts'] = 0;
    }
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    // Verify CSRF token
    if (!verifyCsrfToken($_POST['csrf_token'] ?? null)) {
        setAlert('error', 'Security Error', 'Invalid CSRF token.');
        header('Location: login.php');
        exit;
    }

    $email = filter_var(trim($_POST['email'] ?? ''), FILTER_SANITIZE_EMAIL);
    $password = $_POST['password'] ?? '';
    $ip = getClientIp();

    // Check rate limiting
    if (checkLoginAttempts($ip)) {
        setAlert('error', 'Error', 'Too many login attempts. Please try again later or use CAPTCHA.');
        recordLoginAttempt($ip, false);
        header('Location: login.php');
        exit;
    }

    // Validate inputs
    if (empty($email) || empty($password)) {
        setAlert('error', 'Error', 'Please fill in all fields.');
        recordLoginAttempt($ip, false);
    } elseif (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
        setAlert('error', 'Error', 'Please enter a valid email address.');
        recordLoginAttempt($ip, false);
    } else {
        // Fetch admin
        $query = "
            SELECT a.adminId, a.email, a.password, a.role, a.permissions, s.twoFactorEnabled
            FROM admin a
            LEFT JOIN admin_settings s ON a.adminId = s.adminId
            WHERE a.email = ? AND a.status != 'Deactivated'
        ";
        $stmt = mysqli_prepare($conn, $query);
        if (!$stmt) {
            error_log("Failed to prepare admin query: " . mysqli_error($conn));
            setAlert('error', 'Error', 'An internal error occurred. Please try again.');
            recordLoginAttempt($ip, false);
            header('Location: login.php');
            exit;
        }
        mysqli_stmt_bind_param($stmt, "s", $email);
        mysqli_stmt_execute($stmt);
        $result = mysqli_stmt_get_result($stmt);
        $admin = mysqli_fetch_assoc($result);
        mysqli_stmt_close($stmt);

        if ($admin && password_verify($password, $admin['password'])) {
            // Two-factor authentication
            if ($admin['twoFactorEnabled']) {
                $_SESSION['2fa_pending'] = true;
                $_SESSION['2fa_email'] = $email;
                recordLoginAttempt($ip, false); // Don't count as success until 2FA is complete
                header('Location: pages/two-factor.php');
                exit;
            }

            // Create admin session
            $sessionToken = createAdminSession($admin['adminId']);
            if ($sessionToken === false) {
                error_log("Failed to create session for adminId {$admin['adminId']}");
                setAlert('error', 'Session Error', 'Failed to create admin session. Please try again.');
                recordLoginAttempt($ip, false);
                header('Location: login.php');
                exit;
            }

            $_SESSION['admin_id'] = $admin['adminId'];
            $_SESSION['role'] = $admin['role'];
            $_SESSION['current_session_token'] = $sessionToken;

            // Set permissions
            $permissions = getRolePermissions($admin['role']);
            if (!empty($admin['permissions'])) {
                $custom_permissions = json_decode($admin['permissions'], true);
                if (is_array($custom_permissions)) {
                    $permissions = array_unique(array_merge($permissions, $custom_permissions));
                }
            }
            $_SESSION['permissions'] = $permissions;

            // Log successful login
            $query = "INSERT INTO audit_logs (adminId, action, resource, ip, createdAt) VALUES (?, 'login', 'admin_login', ?, NOW())";
            $stmt = mysqli_prepare($conn, $query);
            if ($stmt) {
                mysqli_stmt_bind_param($stmt, 'is', $admin['adminId'], $ip);
                mysqli_stmt_execute($stmt);
                mysqli_stmt_close($stmt);
            } else {
                error_log("Failed to log login attempt: " . mysqli_error($conn));
            }

            // Record successful login attempt
            recordLoginAttempt($ip, true);

            header('Location: ../admin/pages/dashboard.php');
            exit;
        } else {
            recordLoginAttempt($ip, false);
            setAlert('error', 'Error', 'Incorrect credentials or account is deactivated.');
        }
    }
}
?>

<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Admin Login - OfferHub</title>
    <link rel="stylesheet" href="../public/assets/css/form.css">
    <link href="https://unpkg.com/boxicons@2.1.2/css/boxicons.min.css" rel='stylesheet'>
</head>
<body>
    <?php require __DIR__ . '/../functions/alert.php'; ?>
    <div class="container">
        <div class="form-box">
            <h2>Admin Login</h2>
            <form method="POST">
                <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($_SESSION['csrf_token']); ?>">
                <div class="input-group">
                    <span class="input-icon"><i class='bx bxs-user'></i></span>
                    <input type="email" id="email" name="email" placeholder="Email address" required>
                </div>
                <div class="input-group">
                    <span class="input-icon"><i class='bx bxs-lock-alt'></i></span>
                    <input type="password" id="password" name="password" placeholder="Password" required>
                    <span class="input-icon toggle-password" onclick="togglePassword()">
                        <i id="togglePasswordIcon" class='bx bx-show'></i>
                    </span>
                </div>
                <button type="submit" class="login-btn">Login</button>
            </form>
        </div>
    </div>
    <script>
        function togglePassword() {
            const pwd = document.getElementById('password');
            const icon = document.getElementById('togglePasswordIcon');
            if (pwd.type === 'password') {
                pwd.type = 'text';
                icon.classList.remove('bx-show');
                icon.classList.add('bx-hide');
            } else {
                pwd.type = 'password';
                icon.classList.remove('bx-hide');
                icon.classList.add('bx-show');
            }
        }
    </script>
</body>
</html>