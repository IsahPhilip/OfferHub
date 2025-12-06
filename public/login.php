<?php
session_start();
require_once __DIR__ . '../../config/config.php';
require_once __DIR__ . '../../functions/alert_helper.php';
require_once __DIR__ . '../../functions/activity_logger.php';
require_once __DIR__ . '../../functions/traffic_logger.php';
require_once __DIR__ . '../../vendor/autoload.php';

use League\OAuth2\Client\Provider\Facebook;
use League\OAuth2\Client\Provider\Google;

// Log traffic
$user_id = $_SESSION['user_id'] ?? null;
logTraffic($conn, 'login', $user_id);

// Function to sanitize input
function sanitizeInput($data) {
    $data = trim($data);
    $data = stripslashes($data);
    $data = htmlspecialchars($data);
    return $data;
}

// Process login
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    // Get and sanitize form data
    $identifier = sanitizeInput($_POST['identifier']);
    $password = $_POST['password'];
    
    // Check if user exists and verify password
    $identifier = mysqli_real_escape_string($conn, $identifier);
    $query = "SELECT * FROM users WHERE username = '$identifier' OR email = '$identifier' OR phoneNumber = '$identifier'";
    $result = mysqli_query($conn, $query);
    
    if (mysqli_num_rows($result) === 1) {
        $user = mysqli_fetch_assoc($result);
        
        // Verify password
        if (password_verify($password, $user['password'])) {
            // Login successful
            $_SESSION['user_id'] = $user['userId'];
            $_SESSION['user_name'] = $user['firstName'] . " " . $user['secondName'];
            
            // Log user_login event
            logActivity($conn, 'conversion_funnel', ['stage' => 'user_login'], $user['userId']);
            
            setAlert('success', 'Success', "Login successful! Welcome back, {$user['firstName']}!");
            header("Location: ../index.php");
            exit;
        } else {
            setAlert('error', 'Error', 'Incorrect password!');
        }
    } else {
        setAlert('error', 'Error', 'Email, phone number, or username not found!');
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
    <title>Login - OfferHub</title>
    <link href="https://unpkg.com/boxicons@2.1.2/css/boxicons.min.css" rel='stylesheet'>
    <link rel="stylesheet" href="../public/assets/css/style.css">
    <link rel="stylesheet" href="../public/assets/css/form.css">
    <script src="../public/assets/js/login.js"></script>
</head>
<body>
    <?php require __DIR__ . '/../functions/alert.php'; ?>
    <div id="alert-container"></div>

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
                <h3>Welcome Back!</h3>
                <p class="description">A one-stop solution for all offers<br>Find everything at less price.</p>
            </div>
            <div class="image-container">
                <img src="../public/assets/images/form-illustration.png" alt="">
            </div>
        </div>

        <div class="right-section">
            <div class="form-box">
                <h2>Login</h2>
                <form action="login.php" method="POST" class="login-form">
                    <div class="input-group">
                        <span class="input-icon"><i class='bx bxs-user'></i></span>
                        <input type="text" id="identifier" name="identifier" placeholder="Email, Phone Number, or Username" required>
                    </div>
                    <div class="input-group">
                        <span class="input-icon"><i class='bx bxs-lock-alt'></i></span>
                        <input type="password" id="password" name="password" placeholder="Enter password" required>
                        <span class="input-icon toggle-password" onclick="togglePassword()">
                            <i id="togglePasswordIcon" class='bx bx-show'></i>
                        </span>
                    </div>
                    <div class="forgot-password">
                        <a href="#" onclick="showForgotPasswordModal()">Forgot Password?</a>
                    </div>
                    <button type="submit" name="login" class="login-btn"><span class="btn-text">Login</span></button>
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
                    New user? <a href="register.php" class="create-account">Create an account</a>.
                </p>
            </div>
        </div>
    </div>

    <!-- Forgot Password Modal -->
    <div class="modal" id="forgot-password-modal" style="display: none;">
        <div class="modal-content">
            <span class="close-modal" onclick="closeForgotPasswordModal()">&times;</span>
            <h2>Reset Password</h2>
            <form action="../functions/forgot_password.php" method="POST" id="forgot-password-form">
                <div class="input-group">
                    <span class="input-icon"><i class='bx bxs-envelope'></i></span>
                    <input type="email" id="reset-email" name="email" placeholder="Enter your email" required>
                </div>
                <button type="submit" name="reset" class="reset-btn"><span class="btn-text">Send Reset Link</span></button>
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

        function showForgotPasswordModal() {
            document.getElementById('forgot-password-modal').style.display = 'block';
        }

        function closeForgotPasswordModal() {
            document.getElementById('forgot-password-modal').style.display = 'none';
        }
    </script>
</body>
</html>