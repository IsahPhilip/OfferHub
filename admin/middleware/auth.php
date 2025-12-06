<?php
require_once __DIR__ . '/../functions/permissions.php';
require_once __DIR__ . '/../../functions/alert_helper.php';
require_once __DIR__ . '/../../config/config.php';
require_once __DIR__ . '/session_utils.php';

// Validate session
function validateSession($adminId, $sessionToken) {
    global $conn;
    $query = "SELECT adminId FROM admin_sessions WHERE adminId = ? AND sessionToken = ? AND expires > NOW()";
    $stmt = mysqli_prepare($conn, $query);
    if (!$stmt) {
        error_log("Failed to prepare session validation statement: " . mysqli_error($conn));
        return false;
    }
    mysqli_stmt_bind_param($stmt, 'is', $adminId, $sessionToken);
    mysqli_stmt_execute($stmt);
    $result = mysqli_stmt_get_result($stmt);
    $session = mysqli_fetch_assoc($result);
    mysqli_stmt_close($stmt);
    return $session ? true : false;
}

// Check if user is logged in
if (!isset($_SESSION['admin_id']) || !isset($_SESSION['role']) || !isset($_SESSION['current_session_token'])) {
    setAlert('error', 'Session Expired', 'Please log in to continue.');
    header('Location: ../../admin/login.php');
    exit;
}

// Validate session token
if (!validateSession($_SESSION['admin_id'], $_SESSION['current_session_token'])) {
    session_unset();
    session_destroy();
    setAlert('error', 'Session Invalid', 'Your session is invalid or has expired. Please log in again.');
    header('Location: ../../admin/login.php');
    exit;
}

// Check session timeout
$timeout = 1800; // 30 minutes
if (isset($_SESSION['last_activity']) && (time() - $_SESSION['last_activity']) > $timeout) {
    terminateSession($_SESSION['current_session_token']);
    session_unset();
    session_destroy();
    setAlert('error', 'Session Expired', 'Your session has timed out. Please log in again.');
    header('Location: ../../admin/login.php');
    exit;
}
$_SESSION['last_activity'] = time();
updateSessionActivity($_SESSION['current_session_token']);

// Generate CSRF token for forms
if (!isset($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}

function verifyCsrfToken($token = null) {
    $token = $token ?? ($_POST['csrf_token'] ?? $_GET['csrf_token'] ?? null);
    if (!$token) {
        error_log("No CSRF token provided");
        return false;
    }
    $sessionToken = $_SESSION['csrf_token'] ?? '';
    $isValid = hash_equals($sessionToken, $token);
    if (!$isValid) {
        error_log("CSRF Validation Failed: Session Token: $sessionToken, Submitted Token: $token");
    }
    return $isValid;
}

// CSRF token validation for POST requests
if ($_SERVER['REQUEST_METHOD'] === 'POST' && !verifyCsrfToken()) {
    setAlert('error', 'Security Error', 'Invalid CSRF token.');
    die('CSRF token validation failed.');
}

// Update lastActive
$query = "UPDATE admin SET lastActive = NOW() WHERE adminId = ?";
$stmt = mysqli_prepare($conn, $query);
if (!$stmt) {
    error_log("Failed to prepare lastActive update: " . mysqli_error($conn));
} else {
    mysqli_stmt_bind_param($stmt, 'i', $_SESSION['admin_id']);
    mysqli_stmt_execute($stmt);
    mysqli_stmt_close($stmt);
}

function logout() {
    if (isset($_SESSION['current_session_token'])) {
        terminateSession($_SESSION['current_session_token']);
    }
    session_unset();
    session_destroy();
    setAlert('success', 'Logged Out', 'You have been logged out successfully.');
    header('Location: ../admin/login.php');
    exit;
}
?>