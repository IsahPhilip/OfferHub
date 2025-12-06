<?php
session_start();
require __DIR__ . '/../../config/config.php';
require __DIR__ . '/../../functions/alert_helper.php';

// Ensure JSON output for AJAX
header('Content-Type: application/json');

// Check if user is logged in
if ($_SERVER['REQUEST_METHOD'] !== 'POST' || !isset($_SESSION['user_id'])) {
    http_response_code(401);
    setAlert('error', 'Error', 'Unauthorized access');
    echo json_encode(['success' => false, 'message' => 'Unauthorized access']);
    error_log("update_security_questions.php: Unauthorized access, user_id not set");
    exit;
}

$user_id = (int)$_SESSION['user_id'];

// Sanitize and validate inputs
$question1 = trim($_POST['securityQuestion1'] ?? '');
$answer1 = trim($_POST['answer1'] ?? '');
$question2 = trim($_POST['securityQuestion2'] ?? '');
$answer2 = trim($_POST['answer2'] ?? '');

error_log("update_security_questions.php: Received inputs - user_id: $user_id, question1: $question1, question2: $question2");

// Validate inputs
if (empty($question1) || empty($answer1) || empty($question2) || empty($answer2)) {
    http_response_code(400);
    setAlert('error', 'Error', 'All fields are required');
    echo json_encode(['success' => false, 'message' => 'All fields are required']);
    error_log("update_security_questions.php: Validation failed - Missing required fields");
    exit;
}

if ($question1 === $question2) {
    http_response_code(400);
    setAlert('error', 'Error', 'Security questions must be different');
    echo json_encode(['success' => false, 'message' => 'Security questions must be different']);
    error_log("update_security_questions.php: Validation failed - Duplicate questions for user_id: $user_id");
    exit;
}

// Encrypt answers
if (!defined('ENCRYPTION_KEY') || strlen(ENCRYPTION_KEY) < 16) {
    http_response_code(500);
    setAlert('error', 'Error', 'Server encryption configuration error');
    echo json_encode(['success' => false, 'message' => 'Server encryption configuration error']);
    error_log("update_security_questions.php: ENCRYPTION_KEY is not properly defined");
    exit;
}

$iv = substr(hash('sha256', ENCRYPTION_KEY), 0, 16);
$encryptedAnswer1 = openssl_encrypt($answer1, 'AES-256-CBC', ENCRYPTION_KEY, 0, $iv);
$encryptedAnswer2 = openssl_encrypt($answer2, 'AES-256-CBC', ENCRYPTION_KEY, 0, $iv);

if ($encryptedAnswer1 === false || $encryptedAnswer2 === false) {
    http_response_code(500);
    setAlert('error', 'Error', 'Failed to encrypt answers');
    echo json_encode(['success' => false, 'message' => 'Failed to encrypt answers']);
    error_log("update_security_questions.php: Encryption failed for user_id: $user_id");
    exit;
}

try {
    // Delete existing questions
    $stmt = $conn->prepare("DELETE FROM security_questions WHERE userId = ?");
    $stmt->bind_param("i", $user_id);
    $stmt->execute();

    // Insert new questions
    $stmt = $conn->prepare("INSERT INTO security_questions (userId, question, answer) VALUES (?, ?, ?)");
    $stmt->bind_param("iss", $user_id, $question1, $encryptedAnswer1);
    $stmt->execute();
    $stmt->bind_param("iss", $user_id, $question2, $encryptedAnswer2);
    $stmt->execute();

    setAlert('success', 'Success', 'Security questions updated successfully');
    echo json_encode(['success' => true, 'message' => 'Security questions updated successfully', 'questionCount' => 2]);
    error_log("update_security_questions.php: Security questions updated successfully for user_id: $user_id");
} catch (Exception $e) {
    http_response_code(500);
    setAlert('error', 'Error', 'Database error: ' . $e->getMessage());
    echo json_encode(['success' => false, 'message' => 'Database error: ' . $e->getMessage()]);
    error_log("update_security_questions.php: Database error for user_id: $user_id, Error: " . $e->getMessage());
} finally {
    if (isset($stmt)) {
        $stmt->close();
    }
    $conn->close();
}
exit;
?>