<?php
session_start();
require_once __DIR__ . '/../../config/config.php';
require_once __DIR__ . '/../../functions/alert_helper.php';
require_once __DIR__ . '/../../functions/notification_helper.php';
require_once __DIR__ . '/../../functions/activity_logger.php';
require_once __DIR__ . '/../../functions/traffic_logger.php';
require_once __DIR__ . '/../../vendor/autoload.php';

use League\OAuth2\Client\Provider\Facebook;
use League\OAuth2\Client\Provider\Google;

// Log traffic
$user_id = $_SESSION['user_id'] ?? null;
logTraffic($conn, 'register', $user_id);

// Function to sanitize input
function sanitizeInput($data) {
    $data = trim($data);
    $data = stripslashes($data);
    $data = htmlspecialchars($data);
    return $data;
}

// Process registration
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    // Get and sanitize form data
    $userName = sanitizeInput($_POST['userName']);
    $email = sanitizeInput($_POST['email']);
    $password = $_POST['password'];

    // Server-side validation
    if (strlen($userName) < 3) {
        setAlert('error', 'Error', 'Username must be at least 3 characters long!');
    } elseif (strlen($password) < 8 || !preg_match('/[A-Za-z]/', $password) || !preg_match('/[0-9]/', $password)) {
        setAlert('error', 'Error', 'Password must be at least 8 characters long and include both letters and numbers!');
    } else {
        // Check if email already exists
        $email = mysqli_real_escape_string($conn, $email);
        $emailQuery = "SELECT userId FROM users WHERE email = '$email'";
        $emailResult = mysqli_query($conn, $emailQuery);
        
        // Check if username already exists
        $userName = mysqli_real_escape_string($conn, $userName);
        $usernameQuery = "SELECT userId FROM users WHERE userName = '$userName'";
        $usernameResult = mysqli_query($conn, $usernameQuery);
        
        if (mysqli_num_rows($emailResult) > 0) {
            setAlert('error', 'Error', 'Email already registered!');
        } elseif (mysqli_num_rows($usernameResult) > 0) {
            setAlert('error', 'Error', 'Username already registered!');
        } else {
            // Hash password
            $hashedPassword = password_hash($password, PASSWORD_DEFAULT);
            $hashedPassword = mysqli_real_escape_string($conn, $hashedPassword);
        
            // Insert user into database
            $query = "INSERT INTO users (userName, email, password, createdAt) 
                      VALUES ('$userName', '$email', '$hashedPassword', NOW())";
        
            if (mysqli_query($conn, $query)) {
                // Get the new user's ID
                $user_id = mysqli_insert_id($conn);
                
                // Log user_register event
                logActivity($conn, 'conversion_funnel', ['stage' => 'user_register'], $user_id);
                
                // Notify admins with 'manage_users' permission
                $admins_query = "
                    SELECT a.adminId
                    FROM admin a
                    JOIN role_permissions rp ON rp.role = a.role
                    JOIN permissions p ON p.permissionId = rp.permissionId
                    WHERE p.permissionName = 'manage_users'
                    GROUP BY a.adminId
                ";
                $admins_result = mysqli_query($conn, $admins_query);

                while ($admin = mysqli_fetch_assoc($admins_result)) {
                    sendAdminNotification(
                        $conn,
                        $admin['adminId'],
                        'Users',
                        'New User Registered',
                        'User "' . htmlspecialchars($userName) . '" has just registered with email ' . htmlspecialchars($email) . '.'
                    );
                }
                setAlert('success', 'Success', 'Registration successful!');
                header("Location: ../public/login.php");
                exit;
            } else {
                setAlert('error', 'Error', 'Registration failed: ' . mysqli_error($conn));
            }
        }
    }
}

// Social login URLs
$facebookProvider = new Facebook([
    'clientId' => FACEBOOK_CLIENT_ID,
    'clientSecret' => FACEBOOK_CLIENT_SECRET,
    'redirectUri' => FACEBOOK_REDIRECT_URI,
    'graphApiVersion' => 'v12.0',
]);
$facebookLoginUrl = $facebookProvider->getAuthorizationUrl(['scope' => ['email', 'public_profile']]);

$googleProvider = new Google([
    'clientId' => GOOGLE_CLIENT_ID,
    'clientSecret' => GOOGLE_CLIENT_SECRET,
    'redirectUri' => GOOGLE_REDIRECT_URI,
]);
$googleLoginUrl = $googleProvider->getAuthorizationUrl(['scope' => ['email', 'profile']]);
?>

<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Registration - OfferHub</title>
    <link rel="stylesheet" href="../public/assets/css/style.css">
    <link rel="stylesheet" href="../public/assets/css/form.css">
    <link href="https://unpkg.com/boxicons@2.1.2/css/boxicons.min.css" rel='stylesheet'>
    <script src="../public/assets/js/register.js"></script>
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
                <h3>Welcome!</h3>
                <p class="description">Join OfferHub today<br>Your one-stop solution for the best offers.</p>
            </div>
            <div class="image-container">
                <img src="../public/assets/images/form-illustration.png" alt="">
            </div>
        </div>

        <div class="right-section">
            <div class="form-box">
                <h2>Register</h2>
                <form action="register.php" method="POST">
                    <div class="input-group">
                        <span class="input-icon"><i class='bx bxs-user'></i></span>
                        <input type="text" id="username" name="userName" placeholder="Username" required>
                    </div>
                    
                    <div class="input-group">
                        <span class="input-icon"><i class='bx bxs-envelope'></i></span>
                        <input type="email" id="email" name="email" placeholder="Email Address" required>
                    </div>
                    
                    <div class="input-group">
                        <span class="input-icon"><i class='bx bxs-lock-alt'></i></span>
                        <input type="password" id="password" name="password" placeholder="Password" required>
                        <span class="input-icon toggle-password" onclick="togglePassword()">
                            <i id="togglePasswordIcon" class='bx bx-show'></i>
                        </span>
                    </div>
                    <button type="submit" name="register" class="register-btn"><span class="btn-text">Register</span></button>
                </form>
                <p class="divider">or</p>
                <div class="social-login">
                    <a href="<?php echo htmlspecialchars($facebookLoginUrl); ?>" class="social-btn facebook">
                        <img src="../public/assets/icons/facebook-icon.png">
                        <p>Facebook</p>
                    </a>
                    <a href="<?php echo htmlspecialchars($googleLoginUrl); ?>" class="social-btn google">
                        <img src="../public/assets/icons/google-icon.png">
                        <p>Google</p>
                    </a>
                </div>
                <p class="signup-text">
                    Already have an account? <a href="login.php" class="login-link">Login</a>.
                </p>
            </div>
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