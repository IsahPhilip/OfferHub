<?php
session_start();
require_once __DIR__ . '/../../config/config.php';
require_once __DIR__ . '/../../functions/notification_helper.php';
require_once __DIR__ . '/../../functions/trigger_notifications.php';
require_once __DIR__ . '/../../functions/activity_logger.php';

header('Content-Type: application/json');

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    echo json_encode(['success' => false, 'error' => 'Invalid request method']);
    exit;
}

$csrfToken = $_POST['csrf_token'] ?? '';
if (!verifyCsrfToken($csrfToken)) {
    echo json_encode(['success' => false, 'error' => 'Invalid CSRF token']);
    exit;
}

$ticketId = isset($_POST['ticketId']) ? (int)$_POST['ticketId'] : 0;
$message = isset($_POST['message']) ? trim($_POST['message']) : '';
$adminId = isset($_POST['adminId']) ? (int)$_POST['adminId'] : 0;
$files = isset($_POST['files']) ? json_decode($_POST['files'], true) : [];
$backToList = isset($_POST['back_to_list']);
$toNextTicket = isset($_POST['to_next_ticket']);
$toPreviousTicket = isset($_POST['to_previous_ticket']);

if ($ticketId <= 0 || (empty($message) && empty($files))) {
    echo json_encode(['success' => false, 'error' => 'Invalid ticket ID or empty message/files']);
    exit;
}

// Validate admin
$query = "SELECT adminId, adminName, adminImage FROM admin WHERE adminId = ? AND status != 'Deactivated'";
$stmt = mysqli_prepare($conn, $query);
mysqli_stmt_bind_param($stmt, 'i', $adminId);
mysqli_stmt_execute($stmt);
$admin = mysqli_stmt_get_result($stmt)->fetch_assoc();
if (!$admin) {
    echo json_encode(['success' => false, 'error' => 'Invalid admin']);
    exit;
}
mysqli_stmt_close($stmt);

// Validate ticket
$query = "SELECT ticketId, userId, subject, status FROM tickets WHERE ticketId = ? AND archived = 0";
$stmt = mysqli_prepare($conn, $query);
mysqli_stmt_bind_param($stmt, 'i', $ticketId);
mysqli_stmt_execute($stmt);
$ticket = mysqli_stmt_get_result($stmt)->fetch_assoc();
if (!$ticket) {
    echo json_encode(['success' => false, 'error' => 'Unauthorized access to ticket']);
    exit;
}
mysqli_stmt_close($stmt);

mysqli_begin_transaction($conn);
try {
    // Insert message
    $files_json = !empty($files) ? json_encode($files) : null;
    $query = "INSERT INTO ticket_messages (ticketId, senderId, senderType, message, files, createdAt, isRead) VALUES (?, ?, 'admin', ?, ?, NOW(), 0)";
    $stmt = mysqli_prepare($conn, $query);
    mysqli_stmt_bind_param($stmt, 'iiss', $ticketId, $adminId, $message, $files_json);
    if (!mysqli_stmt_execute($stmt)) {
        throw new Exception('Failed to send message: ' . mysqli_error($conn));
    }
    $messageId = mysqli_insert_id($conn);
    mysqli_stmt_close($stmt);

    // Update ticket status to Opened if Pending
    if ($ticket['status'] === 'Pending') {
        $query = "UPDATE tickets SET status = 'Opened', updatedAt = NOW() WHERE ticketId = ?";
        $stmt = mysqli_prepare($conn, $query);
        mysqli_stmt_bind_param($stmt, 'i', $ticketId);
        if (!mysqli_stmt_execute($stmt)) {
            throw new Exception('Failed to update ticket status: ' . mysqli_error($conn));
        }
        mysqli_stmt_close($stmt);

        sendUserNotification(
            $ticket['userId'],
            'ticket',
            "Ticket #$ticketId Status Updated",
            "Your ticket #$ticketId is now being handled by a staff member.",
            '../assets/icons/ticket.png',
            "../../public/pages/ticket_view.php?ticketId=$ticketId",
            $ticketId
        );

        sendAdminNotification(
            $adminId,
            'ticket',
            "Ticket #$ticketId Status Updated",
            "Ticket #$ticketId has been marked as Opened.",
            '../assets/icons/ticket.png',
            "ticket_chat.php?ticketId=$ticketId",
            $ticketId
        );
    }

    // Log action
    $query = "INSERT INTO audit_logs (adminId, action, resource, ip, createdAt) VALUES (?, 'send_message', ?, ?, NOW())";
    $stmt = mysqli_prepare($conn, $query);
    $resource = 'ticket_' . $ticketId . '_message_' . $messageId;
    $ip = $_SERVER['REMOTE_ADDR'];
    mysqli_stmt_bind_param($stmt, 'iss', $adminId, $resource, $ip);
    if (!mysqli_stmt_execute($stmt)) {
        throw new Exception('Failed to log action: ' . mysqli_error($conn));
    }
    mysqli_stmt_close($stmt);

    // Notify user
    sendUserNotification(
        $ticket['userId'],
        'chat',
        "New Reply in Ticket #$ticketId",
        "A staff member has replied to your ticket: " . htmlspecialchars($ticket['subject']) . ".",
        '../assets/icons/bell.png',
        "../../public/pages/ticket_view.php?ticketId=$ticketId",
        $ticketId
    );

    // Notify other admins
    $query = "SELECT adminId FROM admin WHERE status != 'Deactivated' AND adminId != ?";
    $stmt = mysqli_prepare($conn, $query);
    mysqli_stmt_bind_param($stmt, 'i', $adminId);
    mysqli_stmt_execute($stmt);
    $result = mysqli_stmt_get_result($stmt);
    while ($otherAdmin = mysqli_fetch_assoc($result)) {
        sendAdminNotification(
            $otherAdmin['adminId'],
            'chat',
            "New Message in Ticket #$ticketId",
            "A new message was sent in ticket #$ticketId by {$admin['adminName']}.",
            '../assets/icons/ticket.png',
            "ticket_chat.php?ticketId=$ticketId",
            $ticketId
        );
    }
    mysqli_stmt_close($stmt);

    // Handle post-reply actions
    $redirect = null;
    if ($backToList) {
        $redirect = 'ticket.php';
    } elseif ($toNextTicket || $toPreviousTicket) {
        $direction = $toNextTicket ? '>' : '<';
        $query = "SELECT ticketId FROM tickets WHERE ticketId $direction ? AND archived = 0 ORDER BY ticketId " . ($toNextTicket ? 'ASC' : 'DESC') . " LIMIT 1";
        $stmt = mysqli_prepare($conn, $query);
        mysqli_stmt_bind_param($stmt, 'i', $ticketId);
        mysqli_stmt_execute($stmt);
        $nextTicket = mysqli_stmt_get_result($stmt)->fetch_assoc();
        mysqli_stmt_close($stmt);
        if ($nextTicket) {
            $redirect = "ticket_chat.php?ticketId=" . $nextTicket['ticketId'];
        } else {
            throw new Exception('No ' . ($toNextTicket ? 'next' : 'previous') . ' ticket available');
        }
    }

    mysqli_commit($conn);

    echo json_encode([
        'success' => true,
        'message' => [
            'messageId' => $messageId,
            'ticketId' => $ticketId,
            'senderId' => $adminId,
            'senderType' => 'admin',
            'senderName' => $admin['adminName'],
            'senderImage' => $admin['adminImage'],
            'message' => $message,
            'files' => $files,
            'createdAt' => date('Y-m-d H:i:s'),
            'isRead' => 0
        ],
        'redirect' => $redirect
    ]);
} catch (Exception $e) {
    mysqli_rollback($conn);
    error_log("send_admin_message: Failed for ticketId: $ticketId, adminId: $adminId, Error: " . $e->getMessage());
    echo json_encode(['success' => false, 'error' => $e->getMessage()]);
}
exit;
?>