<?php
session_start();
require __DIR__ . '/../../config/config.php';
require __DIR__ . '/../../functions/alert_helper.php';

// Ensure JSON output
header('Content-Type: application/json');

// Check if user is logged in
if (!isset($_SESSION['user_id'])) {
    http_response_code(401);
    echo json_encode(['success' => false, 'message' => 'Unauthorized access']);
    error_log("get_security_info.php: Unauthorized access, user_id not set");
    exit;
}

$user_id = (int)$_SESSION['user_id'];

try {
    // Fetch password last updated and 2FA status
    $stmt = $conn->prepare("SELECT passwordUpdatedAt, twoFactorEnabled FROM users WHERE userId = ?");
    $stmt->bind_param("i", $user_id);
    $stmt->execute();
    $result = $stmt->get_result();
    $user = $result->fetch_assoc();

    // Calculate time since password update
    $passwordLastUpdated = 'Never';
    if ($user['passwordUpdatedAt']) {
        $lastUpdated = new DateTime($user['passwordUpdatedAt']);
        $now = new DateTime();
        $interval = $now->diff($lastUpdated);
        if ($interval->y > 0) {
            $passwordLastUpdated = $interval->y . ' year' . ($interval->y > 1 ? 's' : '') . ' ago';
        } elseif ($interval->m > 0) {
            $passwordLastUpdated = $interval->m . ' month' . ($interval->m > 1 ? 's' : '') . ' ago';
        } elseif ($interval->d > 0) {
            $passwordLastUpdated = $interval->d . ' day' . ($interval->d > 1 ? 's' : '') . ' ago';
        } else {
            $passwordLastUpdated = 'Today';
        }
    }

    // Count security questions
    $stmt = $conn->prepare("SELECT COUNT(*) as questionCount FROM security_questions WHERE userId = ?");
    $stmt->bind_param("i", $user_id);
    $stmt->execute();
    $result = $stmt->get_result();
    $questionCount = $result->fetch_assoc()['questionCount'];

    echo json_encode([
        'success' => true,
        'data' => [
            'passwordLastUpdated' => $passwordLastUpdated,
            'twoFactorEnabled' => (bool)$user['twoFactorEnabled'],
            'questionCount' => (int)$questionCount
        ]
    ]);
    error_log("get_security_info.php: Security info fetched for user_id: $user_id");
} catch (Exception $e) {
    http_response_code(500);
    echo json_encode(['success' => false, 'message' => 'Database error: ' . $e->getMessage()]);
    error_log("get_security_info.php: Database error for user_id: $user_id, Error: " . $e->getMessage());
} finally {
    if (isset($stmt)) {
        $stmt->close();
    }
    $conn->close();
}
?>