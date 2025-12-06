<?php
session_start();
require __DIR__ . '../config/config.php';
require __DIR__ . '/../../vendor/autoload.php';
require_once __DIR__ . '/../../functions/alert_helper.php';
require_once __DIR__ . '/../../functions/notification_helper.php';

use League\OAuth2\Client\Provider\Facebook;
use League\OAuth2\Client\Provider\Google;

// Function to sanitize input
function sanitizeInput($data) {
    $data = trim($data);
    $data = stripslashes($data);
    $data = htmlspecialchars($data);
    return $data;
}

$provider = $_GET['provider'] ?? '';
$redirect_uri = 'https://yourdomain.com/public/profile.php';

if (!in_array($provider, ['facebook', 'google'])) {
    error_log("social_login.php: Invalid provider - $provider");
    setAlert('error', 'Error', 'Invalid login provider');
    header("Location: ../public/login.php");
    exit;
}

// Initialize OAuth provider
try {
    if ($provider === 'facebook') {
        $oauthProvider = new Facebook([
            'clientId' => FACEBOOK_CLIENT_ID,
            'clientSecret' => FACEBOOK_CLIENT_SECRET,
            'redirectUri' => FACEBOOK_REDIRECT_URI,
            'graphApiVersion' => 'v12.0',
        ]);
        $scope = ['email', 'public_profile'];
    } else {
        $oauthProvider = new Google([
            'clientId' => GOOGLE_CLIENT_ID,
            'clientSecret' => GOOGLE_CLIENT_SECRET,
            'redirectUri' => GOOGLE_REDIRECT_URI,
        ]);
        $scope = ['email', 'profile'];
    }

    // Handle callback
    if (!isset($_GET['code'])) {
        // Start OAuth flow
        $authUrl = $oauthProvider->getAuthorizationUrl(['scope' => $scope]);
        $_SESSION['oauth2state'] = $oauthProvider->getState();
        header('Location: ' . $authUrl);
        exit;
    } elseif (empty($_GET['state']) || ($_GET['state'] !== $_SESSION['oauth2state'])) {
        unset($_SESSION['oauth2state']);
        error_log("social_login.php: Invalid state for provider $provider");
        setAlert('error', 'Error', 'Invalid state parameter');
        header("Location: ../public/login.php");
        exit;
    }

    // Exchange code for access token
    $token = $oauthProvider->getAccessToken('authorization_code', ['code' => $_GET['code']]);
    $user = $oauthProvider->getResourceOwner($token);

    // Extract user data
    $email = $user->getEmail();
    $firstName = $provider === 'facebook' ? $user->getFirstName() : ($user->getGivenName() ?? '');
    $secondName = $provider === 'facebook' ? $user->getLastName() : ($user->getFamilyName() ?? '');
    $userName = sanitizeInput($email); // Use email as username if not provided
    $socialId = $user->getId();

    // Check if user exists
    $stmt = $conn->prepare("SELECT userId, firstName, secondName, userName FROM users WHERE email = ? OR socialId = ?");
    $stmt->bind_param("ss", $email, $socialId);
    $stmt->execute();
    $result = $stmt->get_result();
    $existingUser = $result->fetch_assoc();
    $stmt->close();

    if ($existingUser) {
        // Update existing user
        $_SESSION['user_id'] = $existingUser['userId'];
        $_SESSION['user_name'] = trim(($existingUser['firstName'] ?? '') . ' ' . ($existingUser['secondName'] ?? '')) ?: $existingUser['userName'];
    } else {
        // Create new user
        $userName = sanitizeInput($userName);
        $firstName = sanitizeInput($firstName);
        $secondName = sanitizeInput($secondName);
        $email = sanitizeInput($email);

        // Generate unique username if needed
        $baseUserName = $userName;
        $counter = 1;
        while (true) {
            $stmt = $conn->prepare("SELECT userId FROM users WHERE userName = ?");
            $stmt->bind_param("s", $userName);
            $stmt->execute();
            $result = $stmt->get_result();
            if ($result->num_rows === 0) {
                break;
            }
            $userName = $baseUserName . $counter;
            $counter++;
            $stmt->close();
        }

        // Insert new user
        $stmt = $conn->prepare("INSERT INTO users (firstName, secondName, userName, email, socialId, createdAt) VALUES (?, ?, ?, ?, ?, NOW())");
        $stmt->bind_param("sssss", $firstName, $secondName, $userName, $email, $socialId);
        if ($stmt->execute()) {
            $_SESSION['user_id'] = $stmt->insert_id;
            $_SESSION['user_name'] = trim($firstName . ' ' . $secondName) ?: $userName;

            // Notify admins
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
                    'New User Registered via ' . ucfirst($provider),
                    'User "' . htmlspecialchars($userName) . '" registered with email ' . htmlspecialchars($email) . ' via ' . ucfirst($provider) . '.'
                );
            }
        } else {
            error_log("social_login.php: Failed to insert user for $provider, email: $email, Error: " . $conn->error);
            setAlert('error', 'Error', 'Registration failed');
            header("Location: ../public/register.php");
            exit;
        }
        $stmt->close();
    }

    setAlert('success', 'Success', "Welcome back, {$_SESSION['user_name']}!");
    header("Location: $redirect_uri");
    exit;

} catch (Exception $e) {
    error_log("social_login.php: Error for provider $provider - " . $e->getMessage());
    setAlert('error', 'Error', 'Social login failed: ' . $e->getMessage());
    header("Location: ../public/login.php");
    exit;
}
?>