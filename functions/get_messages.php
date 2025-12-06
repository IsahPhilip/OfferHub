<?php
session_start();
require_once __DIR__ . '/../../config/config.php';
require_once __DIR__ . '/../../functions/alert_helper.php';
header('Content-Type: application/json');

$user_id = $_SESSION['user_id'] ?? null;
$admin_id = $_SESSION['admin_id'] ?? null;
$csrf_token = $_GET['_csrf'] ?? '';
$ticketId = isset($_GET['ticketId']) ? (int)$_GET['ticketId'] : 0;

if ($ticketId <= 0 || (!$user_id && !$admin_id) || !verifyCsrfToken($csrf_token)) {
    echo json_encode(['error' => 'Invalid ticket ID or unauthorized access']);
    exit;
}

// Validate ticket access
$cache_key_ticket = "ticket_$ticketId";
$ticket = extension_loaded('apcu') && apcu_exists($cache_key_ticket) ? apcu_fetch($cache_key_ticket) : null;
if (!$ticket) {
    $query = "SELECT ticketId, userId, assignedAdminId FROM tickets WHERE ticketId = ?";
    $stmt = mysqli_prepare($conn, $query);
    mysqli_stmt_bind_param($stmt, 'i', $ticketId);
    mysqli_stmt_execute($stmt);
    $ticket = mysqli_fetch_assoc(mysqli_stmt_get_result($stmt));
    mysqli_stmt_close($stmt);
    if (extension_loaded('apcu')) {
        apcu_store($cache_key_ticket, $ticket, 300);
    }
}

if (!$ticket || ($user_id && $ticket['userId'] != $user_id) || ($admin_id && $ticket['assignedAdminId'] != $admin_id && !(isSuperAdmin() || hasPermission('manage_tickets')))) {
    echo json_encode(['error' => 'Ticket not found or access denied']);
    exit;
}

// Fetch messages
$cache_key_messages = "ticket_messages_$ticketId";
$messages = extension_loaded('apcu') && apcu_exists($cache_key_messages) ? apcu_fetch($cache_key_messages) : [];
if (!$messages) {
    $query = "
        SELECT m.messageId, m.ticketId, m.senderId, m.senderType, m.message, m.attachment, m.isRead, m.createdAt,
               COALESCE(u.username, a.adminName) as senderName
        FROM ticket_messages m
        LEFT JOIN users u ON m.senderId = u.userId AND m.senderType = 'user'
        LEFT JOIN admins a ON m.senderId = a.adminId AND m.senderType = 'admin'
        WHERE m.ticketId = ?
        ORDER BY m.createdAt ASC
    ";
    $stmt = mysqli_prepare($conn, $query);
    mysqli_stmt_bind_param($stmt, 'i', $ticketId);
    mysqli_stmt_execute($stmt);
    $messages = mysqli_fetch_all(mysqli_stmt_get_result($stmt), MYSQLI_ASSOC);
    mysqli_stmt_close($stmt);
    if (extension_loaded('apcu')) {
        apcu_store($cache_key_messages, $messages, 300);
    }
}

echo json_encode($messages);
?>