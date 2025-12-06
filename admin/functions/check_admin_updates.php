<?php
session_start();
require_once __DIR__ . '/../../config/config.php';
require_once __DIR__ . '/../../functions/alert_helper.php';

header('Content-Type: application/json');

if ($_SERVER['REQUEST_METHOD'] !== 'POST' || !verifyCsrfToken($_POST['csrf_token'] ?? '')) {
    echo json_encode(['success' => false, 'error' => 'Invalid request']);
    exit;
}

global $conn;
if (!$conn) {
    echo json_encode(['success' => false, 'error' => 'Database connection failed']);
    exit;
}

$adminId = (int)($_POST['admin_id'] ?? $_SESSION['admin_id'] ?? 0);
$lastUpdate = $_POST['last_update'] ?? date('Y-m-d H:i:s');
$ticketId = isset($_POST['ticket_id']) ? (int)$_POST['ticket_id'] : 0;

$response = ['success' => true, 'lastUpdate' => date('Y-m-d H:i:s')];

// Check in_app_notifications
$query = "SELECT in_app_notifications FROM admin_settings WHERE adminId = ?";
$stmt = mysqli_prepare($conn, $query);
mysqli_stmt_bind_param($stmt, 'i', $adminId);
mysqli_stmt_execute($stmt);
$settings = mysqli_fetch_assoc(mysqli_stmt_get_result($stmt)) ?: ['in_app_notifications' => 1];
mysqli_stmt_close($stmt);

if (!$settings['in_app_notifications']) {
    echo json_encode(['success' => true, 'notifications' => [], 'lastUpdate' => date('Y-m-d H:i:s')]);
    exit;
}

$whereClause = "WHERE recipientId = ? AND recipientType = 'admin' AND createdAt > ?";
$params = [$adminId, $lastUpdate];
$types = 'is';
$query = "
    SELECT notificationId AS id, type, title, message, link, icon, isRead, createdAt, ticketId 
    FROM notifications $whereClause 
    ORDER BY createdAt DESC
";
$stmt = mysqli_prepare($conn, $query);
mysqli_stmt_bind_param($stmt, $types, ...$params);
mysqli_stmt_execute($stmt);
$result = mysqli_stmt_get_result($stmt);
$notifications = mysqli_fetch_all($result, MYSQLI_ASSOC);
mysqli_stmt_close($stmt);

foreach ($notifications as &$notification) {
    if (in_array($notification['type'], ['ticket', 'chat', 'survey']) && $notification['ticketId']) {
        $query = "SELECT status, priority FROM tickets WHERE ticketId = ?";
        $stmt = mysqli_prepare($conn, $query);
        mysqli_stmt_bind_param($stmt, 'i', $notification['ticketId']);
        mysqli_stmt_execute($stmt);
        $result = mysqli_stmt_get_result($stmt);
        $ticket = mysqli_fetch_assoc($result);
        $notification['ticketStatus'] = $ticket['status'] ?? 'Closed';
        $notification['ticketPriority'] = $ticket['priority'] ?? 'Medium';
        mysqli_stmt_close($stmt);
    }
}

// Fetch ticket updates
$query = "
    SELECT ticketId, status, priority, adminId
    FROM tickets
    WHERE ticketId = ? AND updatedAt > ?
";
$stmt = mysqli_prepare($conn, $query);
mysqli_stmt_bind_param($stmt, 'is', $ticketId, $lastUpdate);
mysqli_stmt_execute($stmt);
$result = mysqli_stmt_get_result($stmt);
if ($ticket = mysqli_fetch_assoc($result)) {
    $response['ticket'] = $ticket;
}
mysqli_stmt_close($stmt);

// Fetch new messages for ticket
if ($ticketId) {
    $query = "
        SELECT m.messageId, m.senderId, m.senderType, m.message, m.createdAt, m.isRead, m.attachment,
               IF(m.senderType = 'user', u.userName, a.adminName) as senderName,
               IF(m.senderType = 'user', u.userImage, a.adminImage) as senderImage
        FROM ticket_messages m
        LEFT JOIN users u ON m.senderId = u.userId AND m.senderType = 'user'
        LEFT JOIN admin a ON m.senderId = a.adminId AND m.senderType = 'admin'
        WHERE m.ticketId = ? AND m.createdAt > ?
        ORDER BY m.createdAt ASC
    ";
    $stmt = mysqli_prepare($conn, $query);
    mysqli_stmt_bind_param($stmt, 'is', $ticketId, $lastUpdate);
    mysqli_stmt_execute($stmt);
    $result = mysqli_stmt_get_result($stmt);
    $response['messages'] = mysqli_fetch_all($result, MYSQLI_ASSOC);
    mysqli_stmt_close($stmt);
}

// Fetch ticket metrics
if (isset($_POST['fetch_metrics'])) {
    $query = "
        SELECT 
            (SELECT COUNT(*) FROM tickets WHERE archived = 0) as total,
            (SELECT COUNT(*) FROM tickets WHERE status = 'Pending' AND archived = 0) as pending,
            (SELECT COUNT(*) FROM tickets WHERE status = 'Opened' AND archived = 0) as opened,
            (SELECT COUNT(*) FROM tickets WHERE status = 'Closed' AND archived = 0) as closed,
            (SELECT COUNT(*) FROM tickets WHERE archived = 0 AND createdAt < ?) as last_week_total,
            (SELECT COUNT(*) FROM tickets WHERE status = 'Pending' AND archived = 0 AND createdAt < ?) as last_week_pending,
            (SELECT COUNT(*) FROM tickets WHERE status = 'Opened' AND archived = 0 AND createdAt < ?) as last_week_opened,
            (SELECT COUNT(*) FROM tickets WHERE status = 'Closed' AND archived = 0 AND createdAt < ?) as last_week_closed
    ";
    $lastWeekStart = date('Y-m-d', strtotime('-7 days'));
    $stmt = mysqli_prepare($conn, $query);
    mysqli_stmt_bind_param($stmt, 'ssss', $lastWeekStart, $lastWeekStart, $lastWeekStart, $lastWeekStart);
    mysqli_stmt_execute($stmt);
    $metricsData = mysqli_fetch_assoc(mysqli_stmt_get_result($stmt));
    mysqli_stmt_close($stmt);

    $metrics = [
        'total' => $metricsData['total'],
        'pending' => $metricsData['pending'],
        'opened' => $metricsData['opened'],
        'closed' => $metricsData['closed']
    ];
    $lastWeekMetrics = [
        'total' => $metricsData['last_week_total'],
        'pending' => $metricsData['last_week_pending'],
        'opened' => $metricsData['last_week_opened'],
        'closed' => $metricsData['last_week_closed']
    ];
    $metricChanges = [];
    foreach ($metrics as $key => $value) {
        $lastWeek = $lastWeekMetrics[$key];
        $metricChanges[$key] = $lastWeek > 0 ? round((($value - $lastWeek) / $lastWeek) * 100, 2) : 0;
    }
    $response['metrics'] = $metrics;
    $response['metricChanges'] = $metricChanges;
}

// Handle mark all notifications read
if (isset($_POST['mark_all_notifications_read'])) {
    $query = "UPDATE notifications SET isRead = 1 WHERE recipientId = ? AND recipientType = 'admin' AND isRead = 0";
    $stmt = mysqli_prepare($conn, $query);
    mysqli_stmt_bind_param($stmt, 'i', $adminId);
    mysqli_stmt_execute($stmt);
    mysqli_stmt_close($stmt);
}

echo json_encode($response);
exit;

?>