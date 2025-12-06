<?php
session_start();
require_once __DIR__ . '/../../config/config.php';
require_once __DIR__ . '/../notification_helper.php';
require_once __DIR__ . '/../trigger_notifications.php';
require_once __DIR__ . '/../../functions/activity_logger.php';

header('Content-Type: application/json');

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    echo json_encode(['success' => false, 'error' => 'Invalid request method']);
    exit;
}

$csrfToken = $_POST['csrf_token'] ?? '';
if ($csrfToken !== $_SESSION['csrf_token']) {
    echo json_encode(['success' => false, 'error' => 'Invalid CSRF token']);
    exit;
}

$ticketId = isset($_POST['ticketId']) ? (int)$_POST['ticketId'] : 0;
$message = isset($_POST['message']) ? trim($_POST['message']) : '';
$userId = isset($_POST['userId']) ? (int)$_POST['userId'] : 0;
$isAdmin = isset($_POST['isAdmin']) ? (bool)$_POST['isAdmin'] : false;
$files = isset($_POST['files']) ? json_decode($_POST['files'], true) : [];

if ($ticketId <= 0 || (empty($message) && empty($files))) {
    echo json_encode(['success' => false, 'error' => 'Invalid ticket ID or empty message/files']);
    exit;
}

$senderType = $isAdmin ? 'admin' : 'user';
$query = $isAdmin ?
    "SELECT ticketId FROM tickets WHERE ticketId = ? AND archived = 0" :
    "SELECT ticketId FROM tickets WHERE ticketId = ? AND userId = ? AND archived = 0";
$stmt = mysqli_prepare($conn, $query);
if ($isAdmin) {
    mysqli_stmt_bind_param($stmt, 'i', $ticketId);
} else {
    mysqli_stmt_bind_param($stmt, 'ii', $ticketId, $userId);
}
mysqli_stmt_execute($stmt);
$result = mysqli_stmt_get_result($stmt);
if (mysqli_num_rows($result) === 0) {
    echo json_encode(['success' => false, 'error' => 'Unauthorized access to ticket']);
    exit;
}
mysqli_stmt_close($stmt);

$files_json = !empty($files) ? json_encode($files) : null;
$query = "INSERT INTO ticket_messages (ticketId, senderId, senderType, message, files, createdAt, isRead) VALUES (?, ?, ?, ?, ?, NOW(), 0)";
$stmt = mysqli_prepare($conn, $query);
mysqli_stmt_bind_param($stmt, 'iisss', $ticketId, $userId, $senderType, $message, $files_json);
$success = mysqli_stmt_execute($stmt);
$messageId = mysqli_insert_id($conn);
mysqli_stmt_close($stmt);

if (!$success) {
    echo json_encode(['success' => false, 'error' => 'Failed to send message']);
    exit;
}

// Update ticket status to Opened if Pending
if ($ticket['status'] === 'Pending') {
    $query = "UPDATE tickets SET status = 'Opened', updatedAt = NOW() WHERE ticketId = ?";
    $stmt = mysqli_prepare($conn, $query);
    mysqli_stmt_bind_param($stmt, 'i', $ticketId);
    mysqli_stmt_execute($stmt);
    mysqli_stmt_close($stmt);
}

logActivity($conn, 'send_message', ['ticket_id' => $ticketId], $userId);
triggerTicketNotification($userId, $ticketId);

echo json_encode([
    'success' => true,
    'message' => [
        'messageId' => $messageId,
        'ticketId' => $ticketId,
        'senderId' => $userId,
        'senderType' => $senderType,
        'message' => $message,
        'files' => $files,
        'createdAt' => date('Y-m-d H:i:s'),
        'isRead' => 0
    ]
]);