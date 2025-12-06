<?php
session_start();
require_once __DIR__ . '/../middleware/auth.php';
require_once __DIR__ . '/../functions/permissions.php';
require_once __DIR__ . '/../../functions/alert_helper.php';
require_once __DIR__ . '/../../config/config.php';
require_once __DIR__ . '/../../functions/trigger_notifications.php';

// Restrict to users with manage_tickets permission
requirePermission('manage_tickets');

// Database connection
global $conn;
if (!$conn) {
    logError("Database connection failed: " . mysqli_connect_error());
    setAlert('error', 'System Error', 'Database connection failed. Please try again later.');
    header('Location: ticket.php');
    exit;
}

// Pagination settings
$perPage = 10;
$page = isset($_GET['page']) ? max(1, (int)$_GET['page']) : 1;
$offset = ($page - 1) * $perPage;
$staffPerPage = 10;
$staffPage = isset($_GET['staff_page']) ? max(1, (int)$_GET['staff_page']) : 1;
$staffOffset = ($staffPage - 1) * $staffPerPage;

// Input validation
$search = isset($_GET['search']) ? substr(mysqli_real_escape_string($conn, trim($_GET['search'])), 0, 100) : '';
$department = isset($_GET['department']) && $_GET['department'] !== 'All Department' ? mysqli_real_escape_string($conn, $_GET['department']) : '';
$status = isset($_GET['status']) && $_GET['status'] !== 'All Status' ? mysqli_real_escape_string($conn, $_GET['status']) : '';
$staffSearch = isset($_GET['staff_search']) ? substr(mysqli_real_escape_string($conn, trim($_GET['staff_search'])), 0, 100) : '';
$staffRole = isset($_GET['staff_department']) && $_GET['staff_department'] !== 'All Roles' ? mysqli_real_escape_string($conn, $_GET['staff_department']) : '';

// Cached departments and roles
if (!isset($_SESSION['departments'])) {
    $_SESSION['departments'] = ['All Department', 'Product', 'Account', 'Support', 'Other'];
    $_SESSION['roles'] = ['All Roles', 'superadmin', 'admin', 'editor', 'viewer', 'customer_support', 'marketing_manager', 'sales_manager', 'developer', 'finance_manager', 'content_creator'];
}
$departments = $_SESSION['departments'];
$roles = $_SESSION['roles'];

// Build ticket WHERE clause
$where = "WHERE t.archived = 0";
if ($search) {
    $where .= " AND (u.userName LIKE '%$search%' OR t.subject LIKE '%$search%' OR t.ticketId LIKE '%$search%')";
}
if ($department) {
    $where .= " AND t.department = '$department'";
}
if ($status) {
    $where .= " AND t.status = '$status'";
}

// Fetch tickets
$query = "
    SELECT t.ticketId, t.subject, t.department, t.status, t.priority, t.createdAt, u.userId, u.userName, u.userImage,
           a.adminName as assignedStaff
    FROM tickets t
    JOIN users u ON t.userId = u.userId
    LEFT JOIN admin a ON t.adminId = a.adminId
    $where
    ORDER BY FIELD(t.priority, 'Urgent', 'High', 'Medium', 'Low'), t.createdAt DESC
    LIMIT ? OFFSET ?
";
$stmt = mysqli_prepare($conn, $query);
if (!$stmt) {
    logError("Ticket query preparation failed: " . mysqli_error($conn));
    setAlert('error', 'System Error', 'Failed to fetch tickets.');
    header('Location: ticket.php');
    exit;
}
mysqli_stmt_bind_param($stmt, 'ii', $perPage, $offset);
mysqli_stmt_execute($stmt);
$result = mysqli_stmt_get_result($stmt);
$tickets = mysqli_fetch_all($result, MYSQLI_ASSOC);
mysqli_stmt_close($stmt);

// Total tickets for pagination
$query = "SELECT COUNT(*) as total FROM tickets t JOIN users u ON t.userId = u.userId $where";
$result = mysqli_query($conn, $query);
$totalTickets = mysqli_fetch_assoc($result)['total'];
$totalPages = ceil($totalTickets / $perPage);
mysqli_free_result($result);

// Fetch ticket metrics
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

// Fetch ticket analytics
$query = "
    SELECT department, 
           AVG(TIMESTAMPDIFF(HOUR, createdAt, updatedAt)) as avgResolutionTime,
           COUNT(*) as totalTickets
    FROM tickets 
    WHERE status = 'Closed' AND archived = 0 
    GROUP BY department
";
$result = mysqli_query($conn, $query);
$analytics = mysqli_fetch_all($result, MYSQLI_ASSOC);
mysqli_free_result($result);

// Auto-assign unassigned tickets
function autoAssignTicket($conn, $ticketId, $department) {
    $query = "SELECT adminId, adminName FROM admin WHERE role = 'customer_support' AND status = 'Active' 
              ORDER BY (SELECT COUNT(*) FROM tickets t WHERE t.adminId = admin.adminId AND t.status != 'Closed') ASC LIMIT 1";
    $result = mysqli_query($conn, $query);
    if ($result && $admin = mysqli_fetch_assoc($result)) {
        $query = "UPDATE tickets SET adminId = ?, status = 'Opened', updatedAt = NOW() WHERE ticketId = ?";
        $stmt = mysqli_prepare($conn, $query);
        mysqli_stmt_bind_param($stmt, 'ii', $admin['adminId'], $ticketId);
        mysqli_stmt_execute($stmt);
        mysqli_stmt_close($stmt);

        $query = "SELECT userId, subject FROM tickets WHERE ticketId = ?";
        $stmt = mysqli_prepare($conn, $query);
        mysqli_stmt_bind_param($stmt, 'i', $ticketId);
        mysqli_stmt_execute($stmt);
        $ticket = mysqli_fetch_assoc(mysqli_stmt_get_result($stmt));
        mysqli_stmt_close($stmt);

        $adminTitle = "New Ticket Assigned: {$ticket['subject']}";
        $adminMessage = "You have been assigned ticket #{$ticketId}: {$ticket['subject']}.";
        $adminLink = "ticket_chat.php?ticketId=$ticketId";
        sendAdminNotification($admin['adminId'], 'chat', $adminTitle, $adminMessage, '../assets/icons/ticket.png', $adminLink, $ticketId);

        $userTitle = "Ticket #{$ticketId} Assigned";
        $userMessage = "Your ticket #{$ticketId}: {$ticket['subject']} has been assigned to {$admin['adminName']}.";
        $userLink = "../../public/pages/ticket.php?ticketId=$ticketId";
        sendUserNotification($ticket['userId'], 'chat', $userTitle, $userMessage, '../assets/icons/ticket.png', $userLink, $ticketId);
    }
    if ($result) {
        mysqli_free_result($result);
    }
}

foreach ($tickets as $ticket) {
    if (!$ticket['assignedStaff'] && $ticket['status'] === 'Pending') {
        autoAssignTicket($conn, $ticket['ticketId'], $ticket['department']);
    }
}

// Fetch staff status
$staffWhere = '';
if ($staffSearch) {
    $staffWhere .= " WHERE a.adminName LIKE '%$staffSearch%'";
}
if ($staffRole && $staffRole !== 'All Roles') {
    $staffWhere .= $staffWhere ? " AND" : " WHERE";
    $staffWhere .= " a.role = '$staffRole'";
}
$query = "
    SELECT a.adminId, a.adminName, a.adminImage, a.role, a.status, a.lastActive,
           (SELECT COUNT(*) FROM tickets t WHERE t.adminId = a.adminId AND t.archived = 0) as assignedTickets,
           (SELECT COUNT(*) FROM tickets t WHERE t.adminId = a.adminId AND t.status = 'Closed' AND t.archived = 0) as solvedTickets
    FROM admin a
    $staffWhere
    ORDER BY a.adminName
    LIMIT ? OFFSET ?
";
$stmt = mysqli_prepare($conn, $query);
mysqli_stmt_bind_param($stmt, 'ii', $staffPerPage, $staffOffset);
mysqli_stmt_execute($stmt);
$staff = mysqli_fetch_all(mysqli_stmt_get_result($stmt), MYSQLI_ASSOC);
mysqli_stmt_close($stmt);

$query = "SELECT COUNT(*) as total FROM admin a $staffWhere";
$result = mysqli_query($conn, $query);
$totalStaff = mysqli_fetch_assoc($result)['total'];
$totalStaffPages = ceil($totalStaff / $staffPerPage);
mysqli_free_result($result);

// Handle bulk actions
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && verifyCsrfToken($_POST['csrf_token'])) {
    if (!isset($_SESSION['bulk_action_count'])) {
        $_SESSION['bulk_action_count'] = 0;
        $_SESSION['bulk_action_time'] = time();
    }
    if (time() - $_SESSION['bulk_action_time'] < 60 && $_SESSION['bulk_action_count'] >= 5) {
        setAlert('error', 'Rate Limit Exceeded', 'Too many bulk actions. Please wait a minute.');
        header('Location: ticket.php?page=' . $page);
        exit;
    }
    $_SESSION['bulk_action_count']++;
    if (time() - $_SESSION['bulk_action_time'] >= 60) {
        $_SESSION['bulk_action_count'] = 1;
        $_SESSION['bulk_action_time'] = time();
    }

    try {
        $action = $_POST['action'];
        $selectedIds = $_POST['selected_ids'] ?? [];
        $selectedIds = array_map('intval', $selectedIds);
        $assignTo = isset($_POST['assign_to']) ? (int)$_POST['assign_to'] : null;

        if (empty($selectedIds)) {
            throw new Exception('No tickets selected.');
        }

        $placeholders = implode(',', array_fill(0, count($selectedIds), '?'));
        $ip = $_SERVER['REMOTE_ADDR'];

        switch ($action) {
            case 'delete':
                $query = "DELETE FROM tickets WHERE ticketId IN ($placeholders)";
                $stmt = mysqli_prepare($conn, $query);
                mysqli_stmt_bind_param($stmt, str_repeat('i', count($selectedIds)), ...$selectedIds);
                mysqli_stmt_execute($stmt);
                mysqli_stmt_close($stmt);

                $logQuery = "INSERT INTO audit_logs (adminId, action, resource, ip, createdAt) VALUES (?, 'delete_tickets', ?, ?, NOW())";
                $stmt = mysqli_prepare($conn, $logQuery);
                $resource = 'tickets_' . implode(',', $selectedIds);
                mysqli_stmt_bind_param($stmt, 'iss', $_SESSION['admin_id'], $resource, $ip);
                mysqli_stmt_execute($stmt);
                mysqli_stmt_close($stmt);

                setAlert('success', 'Tickets Deleted', 'Selected tickets have been deleted successfully.');
                break;

            case 'assign':
                if (!$assignTo) {
                    throw new Exception('No staff selected for assignment.');
                }
                $query = "SELECT adminId, status, adminName FROM admin WHERE adminId = ?";
                $stmt = mysqli_prepare($conn, $query);
                mysqli_stmt_bind_param($stmt, 'i', $assignTo);
                mysqli_stmt_execute($stmt);
                $admin = mysqli_fetch_assoc(mysqli_stmt_get_result($stmt));
                mysqli_stmt_close($stmt);
                if (!$admin || $admin['status'] === 'Deactivated') {
                    throw new Exception($admin ? 'Cannot assign to deactivated staff.' : 'Invalid staff selected.');
                }
                $query = "UPDATE tickets SET adminId = ?, status = 'Opened', updatedAt = NOW() WHERE ticketId IN ($placeholders)";
                $stmt = mysqli_prepare($conn, $query);
                $params = array_merge([$assignTo], $selectedIds);
                mysqli_stmt_bind_param($stmt, 'i' . str_repeat('i', count($selectedIds)), ...$params);
                mysqli_stmt_execute($stmt);
                mysqli_stmt_close($stmt);

                foreach ($selectedIds as $ticketId) {
                    $query = "SELECT userId, subject FROM tickets WHERE ticketId = ?";
                    $stmt = mysqli_prepare($conn, $query);
                    mysqli_stmt_bind_param($stmt, 'i', $ticketId);
                    mysqli_stmt_execute($stmt);
                    $ticket = mysqli_fetch_assoc(mysqli_stmt_get_result($stmt));
                    mysqli_stmt_close($stmt);

                    $userTitle = "Ticket #{$ticketId} Assigned";
                    $userMessage = "Your ticket #{$ticketId}: {$ticket['subject']} has been assigned to {$admin['adminName']}.";
                    $userLink = "../../public/pages/ticket.php?ticketId=$ticketId";
                    sendUserNotification($ticket['userId'], 'chat', $userTitle, $userMessage, '../assets/icons/ticket.png', $userLink, $ticketId);

                    $adminTitle = "Ticket #{$ticketId} Assigned";
                    $adminMessage = "You have been assigned ticket #{$ticketId}: {$ticket['subject']}.";
                    $adminLink = "ticket_chat.php?ticketId=$ticketId";
                    sendAdminNotification($assignTo, 'chat', $adminTitle, $adminMessage, '../assets/icons/ticket.png', $adminLink, $ticketId);
                }

                $logQuery = "INSERT INTO audit_logs (adminId, action, resource, ip, createdAt) VALUES (?, 'assign_tickets', ?, ?, NOW())";
                $stmt = mysqli_prepare($conn, $logQuery);
                $resource = 'tickets_' . implode(',', $selectedIds) . '_to_' . $assignTo;
                mysqli_stmt_bind_param($stmt, 'iss', $_SESSION['admin_id'], $resource, $ip);
                mysqli_stmt_execute($stmt);
                mysqli_stmt_close($stmt);

                setAlert('success', 'Tickets Assigned', 'Selected tickets have been assigned successfully.');
                break;

            case 'mark-resolved':
                $query = "UPDATE tickets SET status = 'Closed', updatedAt = NOW() WHERE ticketId IN ($placeholders)";
                $stmt = mysqli_prepare($conn, $query);
                mysqli_stmt_bind_param($stmt, str_repeat('i', count($selectedIds)), ...$selectedIds);
                mysqli_stmt_execute($stmt);
                mysqli_stmt_close($stmt);

                foreach ($selectedIds as $ticketId) {
                    $query = "SELECT userId, subject FROM tickets WHERE ticketId = ?";
                    $stmt = mysqli_prepare($conn, $query);
                    mysqli_stmt_bind_param($stmt, 'i', $ticketId);
                    mysqli_stmt_execute($stmt);
                    $ticket = mysqli_fetch_assoc(mysqli_stmt_get_result($stmt));
                    mysqli_stmt_close($stmt);

                    $userTitle = "Ticket #{$ticketId} Resolved";
                    $userMessage = "Your ticket #{$ticketId}: {$ticket['subject']} has been resolved.";
                    $userLink = "../../public/pages/ticket.php?ticketId=$ticketId";
                    sendUserNotification($ticket['userId'], 'chat', $userTitle, $userMessage, '../assets/icons/ticket.png', $userLink, $ticketId);

                    $surveyLink = "../../public/pages/ticket_feedback.php?ticketId=$ticketId";
                    sendUserNotification($ticket['userId'], 'survey', "Rate Your Experience", "Please provide feedback for ticket #{$ticketId}: {$ticket['subject']}.", '../assets/icons/survey.png', $surveyLink, $ticketId);
                }

                $logQuery = "INSERT INTO audit_logs (adminId, action, resource, ip, createdAt) VALUES (?, 'resolve_tickets', ?, ?, NOW())";
                $stmt = mysqli_prepare($conn, $logQuery);
                $resource = 'tickets_' . implode(',', $selectedIds);
                mysqli_stmt_bind_param($stmt, 'iss', $_SESSION['admin_id'], $resource, $ip);
                mysqli_stmt_execute($stmt);
                mysqli_stmt_close($stmt);

                setAlert('success', 'Tickets Resolved', 'Selected tickets have been marked as resolved.');
                break;

            case 'archive':
                $query = "UPDATE tickets SET archived = 1, updatedAt = NOW() WHERE ticketId IN ($placeholders)";
                $stmt = mysqli_prepare($conn, $query);
                mysqli_stmt_bind_param($stmt, str_repeat('i', count($selectedIds)), ...$selectedIds);
                mysqli_stmt_execute($stmt);
                mysqli_stmt_close($stmt);

                foreach ($selectedIds as $ticketId) {
                    $query = "SELECT userId, subject FROM tickets WHERE ticketId = ?";
                    $stmt = mysqli_prepare($conn, $query);
                    mysqli_stmt_bind_param($stmt, 'i', $ticketId);
                    mysqli_stmt_execute($stmt);
                    $ticket = mysqli_fetch_assoc(mysqli_stmt_get_result($stmt));
                    mysqli_stmt_close($stmt);

                    $userTitle = "Ticket #{$ticketId} Archived";
                    $userMessage = "Your ticket #{$ticketId}: {$ticket['subject']} has been archived.";
                    $userLink = "../../public/pages/ticket.php?ticketId=$ticketId";
                    sendUserNotification($ticket['userId'], 'chat', $userTitle, $userMessage, '../assets/icons/ticket.png', $userLink, $ticketId);
                }

                $logQuery = "INSERT INTO audit_logs (adminId, action, resource, ip, createdAt) VALUES (?, 'archive_tickets', ?, ?, NOW())";
                $stmt = mysqli_prepare($conn, $logQuery);
                $resource = 'tickets_' . implode(',', $selectedIds);
                mysqli_stmt_bind_param($stmt, 'iss', $_SESSION['admin_id'], $resource, $ip);
                mysqli_stmt_execute($stmt);
                mysqli_stmt_close($stmt);

                setAlert('success', 'Tickets Archived', 'Selected tickets have been archived successfully.');
                break;

            default:
                throw new Exception('Invalid bulk action.');
        }
    } catch (Exception $e) {
        setAlert('error', 'Error', $e->getMessage());
    }
    header('Location: ticket.php?page=' . $page . ($search ? '&search=' . urlencode($search) : '') . ($department ? '&department=' . urlencode($department) : '') . ($status ? '&status=' . urlencode($status) : ''));
    exit;
}

// Handle individual delete
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['delete_id']) && verifyCsrfToken($_POST['csrf_token'])) {
    try {
        $deleteId = (int)$_POST['delete_id'];
        $query = "DELETE FROM tickets WHERE ticketId = ?";
        $stmt = mysqli_prepare($conn, $query);
        mysqli_stmt_bind_param($stmt, 'i', $deleteId);
        mysqli_stmt_execute($stmt);
        mysqli_stmt_close($stmt);

        $logQuery = "INSERT INTO audit_logs (adminId, action, resource, ip, createdAt) VALUES (?, 'delete_ticket', ?, ?, NOW())";
        $stmt = mysqli_prepare($conn, $logQuery);
        $ip = $_SERVER['REMOTE_ADDR'];
        $resource = 'ticket_' . $deleteId;
        mysqli_stmt_bind_param($stmt, 'iss', $_SESSION['admin_id'], $resource, $ip);
        mysqli_stmt_execute($stmt);
        mysqli_stmt_close($stmt);

        setAlert('success', 'Ticket Deleted', 'Ticket has been deleted successfully.');
    } catch (Exception $e) {
        setAlert('error', 'Error', $e->getMessage());
    }
    header('Location: ticket.php?page=' . $page . ($search ? '&search=' . urlencode($search) : '') . ($department ? '&department=' . urlencode($department) : '') . ($status ? '&status=' . urlencode($status) : ''));
    exit;
}

// Handle individual ticket assignment
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['assign_ticket']) && verifyCsrfToken($_POST['csrf_token'])) {
    try {
        $ticketId = (int)$_POST['ticket_id'];
        $adminId = (int)$_POST['admin_id'];

        $query = "SELECT ticketId, userId, subject FROM tickets WHERE ticketId = ? AND archived = 0";
        $stmt = mysqli_prepare($conn, $query);
        mysqli_stmt_bind_param($stmt, 'i', $ticketId);
        mysqli_stmt_execute($stmt);
        $ticket = mysqli_fetch_assoc(mysqli_stmt_get_result($stmt));
        mysqli_stmt_close($stmt);
        if (!$ticket) {
            throw new Exception('Invalid ticket selected.');
        }

        $query = "SELECT adminId, status, adminName FROM admin WHERE adminId = ?";
        $stmt = mysqli_prepare($conn, $query);
        mysqli_stmt_bind_param($stmt, 'i', $adminId);
        mysqli_stmt_execute($stmt);
        $admin = mysqli_fetch_assoc(mysqli_stmt_get_result($stmt));
        mysqli_stmt_close($stmt);
        if (!$admin || $admin['status'] === 'Deactivated') {
            throw new Exception($admin ? 'Cannot assign to deactivated staff.' : 'Invalid staff selected.');
        }

        $query = "UPDATE tickets SET adminId = ?, status = 'Opened', updatedAt = NOW() WHERE ticketId = ?";
        $stmt = mysqli_prepare($conn, $query);
        mysqli_stmt_bind_param($stmt, 'ii', $adminId, $ticketId);
        mysqli_stmt_execute($stmt);
        mysqli_stmt_close($stmt);

        $userTitle = "Ticket #{$ticketId} Assigned";
        $userMessage = "Your ticket #{$ticketId}: {$ticket['subject']} has been assigned to {$admin['adminName']}.";
        $userLink = "../../public/pages/ticket.php?ticketId=$ticketId";
        sendUserNotification($ticket['userId'], 'chat', $userTitle, $userMessage, '../assets/icons/ticket.png', $userLink, $ticketId);

        $adminTitle = "Ticket #{$ticketId} Assigned";
        $adminMessage = "You have been assigned ticket #{$ticketId}: {$ticket['subject']}.";
        $adminLink = "ticket_chat.php?ticketId=$ticketId";
        sendAdminNotification($adminId, 'chat', $adminTitle, $adminMessage, '../assets/icons/ticket.png', $adminLink, $ticketId);

        $logQuery = "INSERT INTO audit_logs (adminId, action, resource, ip, createdAt) VALUES (?, 'assign_ticket', ?, ?, NOW())";
        $stmt = mysqli_prepare($conn, $logQuery);
        $ip = $_SERVER['REMOTE_ADDR'];
        $resource = 'ticket_' . $ticketId . '_to_' . $adminId;
        mysqli_stmt_bind_param($stmt, 'iss', $_SESSION['admin_id'], $resource, $ip);
        mysqli_stmt_execute($stmt);
        mysqli_stmt_close($stmt);

        setAlert('success', 'Ticket Assigned', 'Ticket has been assigned successfully.');
    } catch (Exception $e) {
        setAlert('error', 'Error', $e->getMessage());
    }
    header('Location: ticket.php?page=' . $page . ($search ? '&search=' . urlencode($search) : '') . ($department ? '&department=' . urlencode($department) : '') . ($status ? '&status=' . urlencode($status) : ''));
    exit;
}

// Handle CSV export
if (isset($_GET['export']) && $_GET['export'] === 'csv') {
    $query = "
        SELECT a.adminId, a.adminName, a.role, a.status,
               (SELECT COUNT(*) FROM tickets t WHERE t.adminId = a.adminId AND t.archived = 0) as assignedTickets,
               (SELECT COUNT(*) FROM tickets t WHERE t.adminId = a.adminId AND t.status = 'Closed' AND t.archived = 0) as solvedTickets
        FROM admin a
        ORDER BY a.adminName
    ";
    $result = mysqli_query($conn, $query);
    $staff = mysqli_fetch_all($result, MYSQLI_ASSOC);
    mysqli_free_result($result);

    header('Content-Type: text/csv');
    header('Content-Disposition: attachment; filename="staff_status.csv"');
    $output = fopen('php://output', 'w');
    fputcsv($output, ['Staff ID', 'Name', 'Role', 'Status', 'Assigned Tickets', 'Solved Tickets']);
    foreach ($staff as $member) {
        fputcsv($output, [
            $member['adminId'],
            $member['adminName'],
            ucfirst(str_replace('_', ' ', $member['role'])),
            $member['status'],
            $member['assignedTickets'],
            $member['solvedTickets']
        ]);
    }
    fclose($output);
    exit;
}

// Fetch notifications
$adminId = $_SESSION['admin_id'] ?? null;
$notifications = [];
$unreadCount = 0;
if ($adminId) {
    $query = "SELECT notificationId AS id, type, title, message, isRead AS is_read, createdAt, ticketId 
              FROM notifications 
              WHERE recipientId = ? AND recipientType = 'admin' 
              ORDER BY createdAt DESC LIMIT 20";
    $stmt = mysqli_prepare($conn, $query);
    mysqli_stmt_bind_param($stmt, 'i', $adminId);
    mysqli_stmt_execute($stmt);
    $notifications = mysqli_fetch_all(mysqli_stmt_get_result($stmt), MYSQLI_ASSOC);
    mysqli_stmt_close($stmt);

    foreach ($notifications as $n) {
        if (!$n['is_read']) $unreadCount++;
    }
}

// Fetch admin profile
$adminQuery = "SELECT adminId, adminName, adminImage, role FROM admin WHERE adminId = ?";
$stmt = mysqli_prepare($conn, $adminQuery);
mysqli_stmt_bind_param($stmt, 'i', $_SESSION['admin_id']);
mysqli_stmt_execute($stmt);
$admin = mysqli_fetch_assoc(mysqli_stmt_get_result($stmt));
mysqli_stmt_close($stmt);

function logError($message) {
    error_log(date('Y-m-d H:i:s') . ' - ' . $message . PHP_EOL, 3, __DIR__ . '/../../logs/errors.log');
}
?>

<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Tickets - OfferHub Admin</title>
    <link rel="stylesheet" href="../../admin/assets/css/style.css">
    <link href="https://unpkg.com/boxicons@2.1.2/css/boxicons.min.css" rel="stylesheet">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.0.0/css/all.min.css">
    <script src="https://cdn.jsdelivr.net/npm/chart.js"></script>
    <style>
        .metric-card-section { margin-top: 4rem; }
        .table-container { margin-top: 2rem; }
        .analytics-section { margin-top: 2rem; }
        .status span { display: inline-block; width: 10px; height: 10px; border-radius: 50%; margin-right: 5px; }
        .status.active { color: #28a745; }
        .status.active span { background: #28a745; }
        .status.on-standby { color: #ffc107; }
        .status.on-standby span { background: #ffc107; }
        .status.offline { color: #dc3545; }
        .status.offline span { background: #dc3545; }
        .status.away { color: #17a2b8; }
        .status.away span { background: #17a2b8; }
        .status.deactivated { color: #6c757d; }
        .status.deactivated span { background: #6c757d; }
        .status.pending { color: #ffc107; }
        .status.pending span { background: #ffc107; }
        .status.opened { color: #17a2b8; }
        .status.opened span { background: #17a2b8; }
        .status.closed { color: #28a745; }
        .status.closed span { background: #28a745; }
        .priority.urgent { color: #dc3545; }
        .priority.urgent span { background: #dc3545; }
        .priority.high { color: #ff5733; }
        .priority.high span { background: #ff5733; }
        .priority.medium { color: #ffc107; }
        .priority.medium span { background: #ffc107; }
        .priority.low { color: #28a745; }
        .priority.low span { background: #28a745; }
        .loading-spinner {
            display: none;
            position: fixed;
            top: 10px;
            right: 10px;
            width: 20px;
            height: 20px;
            border: 2px solid #f3f3f3;
            border-top: 2px solid #17a2b8;
            border-radius: 50%;
            animation: spin 1s linear infinite;
        }
        @keyframes spin {
            0% { transform: rotate(0deg); }
            100% { transform: rotate(360deg); }
        }
    </style>
</head>
<body>
    <?php include __DIR__ . '/../../functions/alert.php'; ?>
    <div class="wrapper">
        <?php include __DIR__ . '/../components/sidebar.php'; ?>
        <main class="main-content">
            <header>
                <h1>Ticket Management</h1>
                <div class="header-tools">
                    <div class="searchbar-container">
                        <input type="search" placeholder="Search stock, order, etc.">
                        <i class='bx bx-search'></i>
                    </div>
                    <div class="header-action">
                        <a href="#" class="admin-message"><i class='bx bx-message-square-dots'></i></a>
                        <button class="admin-notification-btn" onclick="openNotificationModal()">
                            <i class='bx bx-bell'></i> <span id="unread-count"><?php echo $unreadCount; ?></span>
                        </button>
                        <div id="modal" class="notification-modal" style="display: none;">
                            <div class="modal-content">
                                <div class="modal-header">
                                    <div class="modal-title">
                                        <h4>Notifications</h4>
                                        <p>Stay updated with your latest notifications</p>
                                    </div>
                                    <button class="close-modal" onclick="closeNotificationModal()">×</button>
                                </div>
                                <div class="notification-nav">
                                    <div class="notification-nav-buttons">
                                        <button class="active" onclick="filterNotifications('all')">All</button>
                                        <button onclick="filterNotifications('unread')">Unread (<span id="modal-unread-count"><?php echo $unreadCount; ?></span>)</button>
                                    </div>
                                    <button onclick="markAllNotificationsRead()">Mark all as read</button>
                                </div>
                                <div class="modal-body">
                                    <div class="notification-list" id="notification-list">
                                        <?php foreach ($notifications as $n): ?>
                                            <div class="notification" data-notification-id="<?php echo htmlspecialchars($n['id']); ?>" 
                                                 data-read="<?php echo $n['is_read'] ? 'true' : 'false'; ?>" 
                                                 data-ticket-id="<?php echo htmlspecialchars($n['ticketId'] ?? ''); ?>">
                                                <div class="notification-icon"><i class='bx bx-<?php echo $n['type'] === 'chat' ? 'support' : 'bell'; ?>'></i></div>
                                                <div class="notification-text">
                                                    <h4 class="text"><?php echo htmlspecialchars($n['title']); ?></h4>
                                                    <p class="message"><?php echo htmlspecialchars($n['message']); ?></p>
                                                    <p class="date"><?php echo date('M d, Y | h:i A', strtotime($n['createdAt'])); ?></p>
                                                </div>
                                            </div>
                                        <?php endforeach; ?>
                                        <?php if (empty($notifications)): ?>
                                            <p>No notifications found.</p>
                                        <?php endif; ?>
                                    </div>
                                </div>
                                <div class="modal-footer">
                                    <button onclick="closeNotificationModal()">Close</button>
                                </div>
                            </div>
                        </div>
                    </div>
                    <div class="user-profile" onclick="toggleUserMenu()">
                        <img src="<?php echo htmlspecialchars($admin['adminImage'] ?: '/assets/icons/default-admin.png'); ?>" alt="User">
                        <div>
                            <h4><?php echo htmlspecialchars($admin['adminName']); ?></h4>
                            <p><?php echo ucfirst($admin['role']); ?></p>
                        </div>
                        <i class='bx bx-chevron-down'></i>
                    </div>
                    <div class="user-menu" id="user-menu">
                        <ul>
                            <li><a href="../pages/profile.php"><i class='bx bx-user'></i> View Profile</a></li>
                            <li><a href="../pages/settings.php"><i class='bx bx-cog'></i> Account Settings</a></li>
                            <li><a href="../logout.php"><i class='bx bx-log-out'></i> Logout</a></li>
                        </ul>
                    </div>
                </div>
            </header>

            <!-- Metrics -->
            <div class="metric-card-section">
                <div class="metric-card">
                    <div class="card-header">
                        <h4>Total Tickets</h4>
                        <i class='bx bx-ticket'></i>
                    </div>
                    <div class="card-body">
                        <h2 id="metric-total"><?php echo number_format($metrics['total']); ?></h2>
                        <div class="stats">
                            <p class="stats <?php echo $metricChanges['total'] >= 0 ? 'up' : 'down'; ?>" id="metric-total-change">
                                <?php echo ($metricChanges['total'] >= 0 ? '+' : '') . number_format($metricChanges['total'], 2) . '%'; ?>
                            </p>
                            <strong>from last week</strong>
                        </div>
                    </div>
                </div>
                <div class="metric-card">
                    <div class="card-header">
                        <h4>Pending Tickets</h4>
                        <i class='bx bx-hourglass'></i>
                    </div>
                    <div class="card-body">
                        <h2 id="metric-pending"><?php echo number_format($metrics['pending']); ?></h2>
                        <div class="stats">
                            <p class="stats <?php echo $metricChanges['pending'] >= 0 ? 'up' : 'down'; ?>" id="metric-pending-change">
                                <?php echo ($metricChanges['pending'] >= 0 ? '+' : '') . number_format($metricChanges['pending'], 2) . '%'; ?>
                            </p>
                            <strong>from last week</strong>
                        </div>
                    </div>
                </div>
                <div class="metric-card">
                    <div class="card-header">
                        <h4>Opened Tickets</h4>
                        <i class='bx bx-folder-open'></i>
                    </div>
                    <div class="card-body">
                        <h2 id="metric-opened"><?php echo number_format($metrics['opened']); ?></h2>
                        <div class="stats">
                            <p class="stats <?php echo $metricChanges['opened'] >= 0 ? 'up' : 'down'; ?>" id="metric-opened-change">
                                <?php echo ($metricChanges['opened'] >= 0 ? '+' : '') . number_format($metricChanges['opened'], 2) . '%'; ?>
                            </p>
                            <strong>from last week</strong>
                        </div>
                    </div>
                </div>
                <div class="metric-card">
                    <div class="card-header">
                        <h4>Closed Tickets</h4>
                        <i class='bx bx-check-circle'></i>
                    </div>
                    <div class="card-body">
                        <h2 id="metric-closed"><?php echo number_format($metrics['closed']); ?></h2>
                        <div class="stats">
                            <p class="stats <?php echo $metricChanges['closed'] >= 0 ? 'up' : 'down'; ?>" id="metric-closed-change">
                                <?php echo ($metricChanges['closed'] >= 0 ? '+' : '') . number_format($metricChanges['closed'], 2) . '%'; ?>
                            </p>
                            <strong>from last week</strong>
                        </div>
                    </div>
                </div>
            </div>

            <!-- Analytics -->
            <div class="analytics-section">
                <h4>Ticket Analytics</h4>
                <canvas id="resolutionChart"></canvas>
            </div>

            <!-- Ticket Table -->
            <div class="table-container">
                <div class="section-header">
                    <h4>Recent Tickets</h4>
                    <div class="table-tools">
                        <div class="searchbar-container">
                            <i class='bx bx-search'></i>
                            <input type="search" placeholder="Search ticket, customer..." id="search-input" value="<?php echo htmlspecialchars($search); ?>">
                        </div>
                        <select id="department-filter">
                            <?php foreach ($departments as $dept): ?>
                                <option value="<?php echo htmlspecialchars($dept); ?>" <?php echo $dept === $department ? 'selected' : ''; ?>>
                                    <?php echo htmlspecialchars($dept); ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                        <select id="status-filter">
                            <?php foreach (['All Status', 'Pending', 'Opened', 'Closed'] as $stat): ?>
                                <option value="<?php echo htmlspecialchars($stat); ?>" <?php echo $stat === $status ? 'selected' : ''; ?>>
                                    <?php echo htmlspecialchars($stat); ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                </div>
                <div class="section-body">
                    <form id="bulk-action-form" method="POST">
                        <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($_SESSION['csrf_token']); ?>">
                        <input type="hidden" name="action" id="bulk-action-value">
                        <input type="hidden" name="assign_to" id="assign-to">
                        <table>
                            <thead>
                                <tr>
                                    <th><input type="checkbox" id="select-all"></th>
                                    <th>Ticket ID</th>
                                    <th>Customer</th>
                                    <th>Title</th>
                                    <th>Department</th>
                                    <th>Priority</th>
                                    <th>Status</th>
                                    <th>Date</th>
                                    <th>Action</th>
                                </tr>
                            </thead>
                            <tbody id="ticket-table">
                                <?php if (empty($tickets)): ?>
                                    <tr><td colspan="9" style="text-align: center;">No tickets found.</td></tr>
                                <?php else: ?>
                                    <?php foreach ($tickets as $ticket): ?>
                                        <tr data-ticket-id="<?php echo $ticket['ticketId']; ?>">
                                            <td><input type="checkbox" class="row-checkbox" name="selected_ids[]" value="<?php echo $ticket['ticketId']; ?>"></td>
                                            <td>#<?php echo htmlspecialchars($ticket['ticketId']); ?></td>
                                            <td>
                                                <div class="text-image">
                                                    <img src="<?php echo htmlspecialchars($ticket['userImage'] ?: '/assets/icons/default-profile.png'); ?>" alt="Customer">
                                                    <p><?php echo htmlspecialchars($ticket['userName']); ?></p>
                                                </div>
                                            </td>
                                            <td><?php echo htmlspecialchars($ticket['subject']); ?></td>
                                            <td><?php echo htmlspecialchars($ticket['department']); ?></td>
                                            <td><span class="priority <?php echo strtolower($ticket['priority'] ?? 'medium'); ?>">
                                                <span></span><?php echo htmlspecialchars($ticket['priority'] ?? 'Medium'); ?>
                                            </span></td>
                                            <td><span class="status <?php echo strtolower($ticket['status']); ?>">
                                                <span></span><?php echo htmlspecialchars($ticket['status']); ?>
                                            </span></td>
                                            <td><?php echo date('d M, Y', strtotime($ticket['createdAt'])); ?></td>
                                            <td>
                                                <div class="table-action">
                                                    <button type="button" title="Assign" onclick="openAssignModal(<?php echo $ticket['ticketId']; ?>)"><i class='bx bx-user-plus'></i></button>
                                                    <button type="button" title="View" onclick="viewTicket(<?php echo $ticket['ticketId']; ?>)"><i class='bx bx-show'></i></button>
                                                    <form method="POST" style="display: inline;">
                                                        <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($_SESSION['csrf_token']); ?>">
                                                        <input type="hidden" name="delete_id" value="<?php echo $ticket['ticketId']; ?>">
                                                        <button type="submit" title="Delete"><i class='bx bx-trash'></i></button>
                                                    </form>
                                                </div>
                                            </td>
                                        </tr>
                                    <?php endforeach; ?>
                                <?php endif; ?>
                            </tbody>
                        </table>
                    </form>
                </div>
                <div class="section-footer">
                    <div class="bulk-actions">
                        <select id="bulk-actions">
                            <option value="">Bulk Actions</option>
                            <option value="delete">Delete Selected</option>
                            <option value="assign">Assign to Staff</option>
                            <option value="mark-resolved">Mark as Resolved</option>
                            <option value="archive">Archive Selected</option>
                        </select>
                        <button onclick="applyBulkAction()">Apply</button>
                    </div>
                    <div class="pagination">
                        <button onclick="changePage(<?php echo $page - 1; ?>)" <?php echo $page <= 1 ? 'disabled' : ''; ?>><i class='bx bx-chevron-left'></i></button>
                        <span>Page <?php echo $page; ?> of <?php echo $totalPages; ?></span>
                        <button onclick="changePage(<?php echo $page + 1; ?>)" <?php echo $page >= $totalPages ? 'disabled' : ''; ?>><i class='bx bx-chevron-right'></i></button>
                    </div>
                </div>
            </div>

            <!-- Staff Table -->
            <div class="table-container">
                <div class="section-header">
                    <h4>Staff Status</h4>
                    <div class="table-tools">
                        <div class="searchbar-container">
                            <i class='bx bx-search'></i>
                            <input type="search" placeholder="Search staff..." id="staff-search-input" value="<?php echo htmlspecialchars($staffSearch); ?>">
                        </div>
                        <button onclick="exportToCSV()">Export to CSV</button>
                        <select id="staff-department-filter">
                            <?php foreach ($roles as $role): ?>
                                <option value="<?php echo htmlspecialchars($role); ?>" <?php echo $role === $staffRole ? 'selected' : ''; ?>>
                                    <?php echo htmlspecialchars($role === 'All Roles' ? $role : ucfirst(str_replace('_', ' ', $role))); ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                </div>
                <div class="section-body">
                    <table>
                        <thead>
                            <tr>
                                <th>Staff ID</th>
                                <th>Staff</th>
                                <th>Role</th>
                                <th>Status</th>
                                <th>Assigned Tickets</th>
                                <th>Solved</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php if (empty($staff)): ?>
                                <tr><td colspan="6" style="text-align: center;">No staff found.</td></tr>
                            <?php else: ?>
                                <?php foreach ($staff as $member): ?>
                                    <tr>
                                        <td>#<?php echo htmlspecialchars($member['adminId']); ?></td>
                                        <td>
                                            <div class="text-image">
                                                <img src="<?php echo htmlspecialchars($member['adminImage'] ?: '/assets/icons/default-admin.png'); ?>" alt="Staff">
                                                <p><?php echo htmlspecialchars($member['adminName']); ?></p>
                                            </div>
                                        </td>
                                        <td><?php echo htmlspecialchars(ucfirst(str_replace('_', ' ', $member['role']))); ?></td>
                                        <td><span class="status <?php echo strtolower(str_replace(' ', '-', $member['status'])); ?>">
                                            <span></span><?php echo htmlspecialchars($member['status']); ?>
                                        </span></td>
                                        <td><?php echo $member['assignedTickets']; ?></td>
                                        <td><?php echo $member['solvedTickets']; ?></td>
                                    </tr>
                                <?php endforeach; ?>
                            <?php endif; ?>
                        </tbody>
                    </table>
                </div>
                <div class="section-footer">
                    <div class="pagination">
                        <button onclick="changeStaffPage(<?php echo $staffPage - 1; ?>)" <?php echo $staffPage <= 1 ? 'disabled' : ''; ?>><i class='bx bx-chevron-left'></i></button>
                        <span>Page <?php echo $staffPage; ?> of <?php echo $totalStaffPages; ?></span>
                        <button onclick="changeStaffPage(<?php echo $staffPage + 1; ?>)" <?php echo $staffPage >= $totalStaffPages ? 'disabled' : ''; ?>><i class='bx bx-chevron-right'></i></button>
                    </div>
                </div>
            </div>

            <!-- Modals -->
            <div id="assignModal" class="modal" style="display: none;">
                <div class="modal-content">
                    <div class="modal-header">
                        <h4>Assign Ticket</h4>
                        <button class="close-modal" onclick="closeAssignModal()">×</button>
                    </div>
                    <form id="assignForm" method="POST">
                        <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($_SESSION['csrf_token']); ?>">
                        <input type="hidden" name="assign_ticket" value="1">
                        <input type="hidden" name="ticket_id" id="ticket-id">
                        <div class="modal-body">
                            <label for="admin_id">Assign to:</label>
                            <select id="admin_id" name="admin_id" required>
                                <option value="">Select Staff</option>
                                <?php foreach ($staff as $member): ?>
                                    <?php if ($member['status'] !== 'Deactivated'): ?>
                                        <option value="<?php echo $member['adminId']; ?>">
                                            <?php echo htmlspecialchars($member['adminName']); ?> (<?php echo htmlspecialchars(ucfirst(str_replace('_', ' ', $member['role']))); ?>, <?php echo htmlspecialchars($member['status']); ?>)
                                        </option>
                                    <?php endif; ?>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div class="modal-footer">
                            <button type="submit">Assign</button>
                        </div>
                    </form>
                </div>
            </div>
            <div id="bulkAssignModal" class="modal" style="display: none;">
                <div class="modal-content">
                    <div class="modal-header">
                        <h4>Assign Tickets to Staff</h4>
                        <button class="close-modal" onclick="closeBulkAssignModal()">×</button>
                    </div>
                    <div class="modal-body">
                        <label for="bulk-assign-to">Assign to:</label>
                        <select id="bulk-assign-to" required>
                            <option value="">Select Staff</option>
                            <?php foreach ($staff as $member): ?>
                                <?php if ($member['status'] !== 'Deactivated'): ?>
                                    <option value="<?php echo $member['adminId']; ?>">
                                        <?php echo htmlspecialchars($member['adminName']); ?> (<?php echo htmlspecialchars(ucfirst(str_replace('_', ' ', $member['role']))); ?>, <?php echo htmlspecialchars($member['status']); ?>)
                                    </option>
                                <?php endif; ?>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="modal-footer">
                        <button type="button" onclick="submitBulkAssign()">Assign</button>
                    </div>
                </div>
            </div>
            <footer>
                <p>Copyright © 2025 OfferHub <a href="#">Privacy Policy</a> <a href="#">Terms & Conditions</a> <a href="#">Contact</a></p>
            </footer>
        </main>
    </div>
    <div class="loading-spinner" id="loading-spinner"></div>

    <script>
        let lastUpdate = '<?php echo date('Y-m-d H:i:s'); ?>';
        let pollingDelay = 5000;

        function toggleSelectAll() {
            document.querySelectorAll('.row-checkbox').forEach(cb => cb.checked = document.getElementById('select-all').checked);
        }

        function handleBulkAction(action) {
            if (!action) return;
            document.getElementById('bulk-action-value').value = action;
            const selectedRows = document.querySelectorAll('.row-checkbox:checked');
            if (selectedRows.length === 0) {
                alert('No tickets selected.');
                return;
            }
            if (action === 'assign') {
                openBulkAssignModal();
            } else {
                applyBulkAction();
            }
        }

        function applyBulkAction() {
            const selectedRows = document.querySelectorAll('.row-checkbox:checked');
            if (selectedRows.length === 0) {
                alert('No tickets selected.');
                return;
            }
            const action = document.getElementById('bulk-action-value').value;
            if (action === 'delete' && !confirm('Are you sure you want to delete the selected tickets?')) return;
            if (action === 'mark-resolved' && !confirm('Are you sure you want to mark the selected tickets as resolved?')) return;
            if (action === 'archive' && !confirm('Are you sure you want to archive the selected tickets?')) return;
            document.getElementById('bulk-action-form').submit();
        }

        function openAssignModal(ticketId) {
            document.getElementById('ticket-id').value = ticketId;
            document.getElementById('assignModal').style.display = 'flex';
        }

        function closeAssignModal() {
            document.getElementById('assignModal').style.display = 'none';
            document.getElementById('ticket-id').value = '';
        }

        function openBulkAssignModal() {
            document.getElementById('bulkAssignModal').style.display = 'flex';
        }

        function closeBulkAssignModal() {
            document.getElementById('bulkAssignModal').style.display = 'none';
            document.getElementById('bulk-assign-to').value = '';
        }

        function submitBulkAssign() {
            const assignTo = document.getElementById('bulk-assign-to').value;
            if (!assignTo) {
                alert('Please select a staff member.');
                return;
            }
            document.getElementById('assign-to').value = assignTo;
            document.getElementById('bulk-action-form').submit();
        }

        function viewTicket(ticketId) {
            window.location.href = `ticket_chat.php?ticketId=${ticketId}`;
        }

        function changePage(page) {
            const search = document.getElementById('search-input').value;
            const department = document.getElementById('department-filter').value;
            const status = document.getElementById('status-filter').value;
            const staffSearch = document.getElementById('staff-search-input').value;
            const staffRole = document.getElementById('staff-department-filter').value;
            window.location.href = `ticket.php?page=${page}&staff_page=<?php echo $staffPage; ?>${search ? '&search=' + encodeURIComponent(search) : ''}${department !== 'All Department' ? '&department=' + encodeURIComponent(department) : ''}${status !== 'All Status' ? '&status=' + encodeURIComponent(status) : ''}${staffSearch ? '&staff_search=' + encodeURIComponent(staffSearch) : ''}${staffRole !== 'All Roles' ? '&staff_department=' + encodeURIComponent(staffRole) : ''}`;
        }

        function changeStaffPage(page) {
            const search = document.getElementById('search-input').value;
            const department = document.getElementById('department-filter').value;
            const status = document.getElementById('status-filter').value;
            const staffSearch = document.getElementById('staff-search-input').value;
            const staffRole = document.getElementById('staff-department-filter').value;
            window.location.href = `ticket.php?page=<?php echo $page; ?>&staff_page=${page}${search ? '&search=' + encodeURIComponent(search) : ''}${department !== 'All Department' ? '&department=' + encodeURIComponent(department) : ''}${status !== 'All Status' ? '&status=' + encodeURIComponent(status) : ''}${staffSearch ? '&staff_search=' + encodeURIComponent(staffSearch) : ''}${staffRole !== 'All Roles' ? '&staff_department=' + encodeURIComponent(staffRole) : ''}`;
        }

        function filterTable() {
            changePage(1);
        }

        function filterStaffTable() {
            changeStaffPage(1);
        }

        function openNotificationModal() {
            document.getElementById('modal').style.display = 'flex';
        }

        function closeNotificationModal() {
            document.getElementById('modal').style.display = 'none';
        }

        function filterNotifications(filter) {
            document.querySelectorAll('.notification').forEach(n => {
                n.style.display = filter === 'all' || (filter === 'unread' && n.dataset.read === 'false') ? 'flex' : 'none';
            });
            document.querySelectorAll('.notification-nav-buttons button').forEach(btn => btn.classList.remove('active'));
            document.querySelector(`.notification-nav-buttons button[onclick="filterNotifications('${filter}')"]`).classList.add('active');
        }

        function markAllNotificationsRead() {
            fetch('../functions/check_admin_updates.php', {
                method: 'POST',
                headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
                body: 'mark_all_notifications_read=1&csrf_token=<?php echo htmlspecialchars($_SESSION['csrf_token']); ?>'
            })
            .then(response => response.json())
            .then(data => {
                if (data.success) {
                    document.querySelectorAll('.notification').forEach(n => n.dataset.read = 'true');
                    document.getElementById('unread-count').textContent = '0';
                    document.getElementById('modal-unread-count').textContent = '0';
                    filterNotifications(document.querySelector('.notification-nav-buttons .active').textContent.toLowerCase());
                }
            });
        }

        function exportToCSV() {
            window.location.href = 'ticket.php?export=csv';
        }

        function checkUpdates() {
            document.getElementById('loading-spinner').style.display = 'block';
            fetch('check_admin_updates.php', {
                method: 'POST',
                headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
                body: `last_update=${encodeURIComponent(lastUpdate)}&admin_id=<?php echo $adminId; ?>`
            })
            .then(response => response.json())
            .then(data => {
                pollingDelay = 5000;
                if (data.success) {
                    if (data.notifications && data.notifications.length > 0) {
                        const notificationList = document.getElementById('notification-list');
                        const currentIds = Array.from(notificationList.querySelectorAll('.notification')).map(n => parseInt(n.dataset.notificationId));
                        let newUnreadCount = parseInt(document.getElementById('unread-count').textContent) || 0;
                        data.notifications.forEach(n => {
                            if (!currentIds.includes(n.id)) {
                                const notificationHtml = `
                                    <div class="notification" data-notification-id="${n.id}" data-read="${n.is_read ? 'true' : 'false'}" data-ticket-id="${n.ticketId || ''}">
                                        <div class="notification-icon"><i class='bx bx-${n.type === 'chat' ? 'support' : 'bell'}'></i></div>
                                        <div class="notification-text">
                                            <h4 class="text">${n.title}</h4>
                                            <p class="message">${n.message}</p>
                                            <p class="date">${new Date(n.createdAt).toLocaleString('en-US', { month: 'short', day: '2-digit', year: 'numeric', hour: '2-digit', minute: '2-digit', hour12: true })}</p>
                                        </div>
                                    </div>`;
                                notificationList.insertAdjacentHTML('afterbegin', notificationHtml);
                                if (!n.is_read) newUnreadCount++;
                            }
                        });
                        document.getElementById('unread-count').textContent = newUnreadCount;
                        document.getElementById('modal-unread-count').textContent = newUnreadCount;
                    }
                    if (data.tickets && data.tickets.length > 0) {
                        data.tickets.forEach(ticket => {
                            const row = document.querySelector(`tr[data-ticket-id="${ticket.ticketId}"]`);
                            if (row) {
                                row.querySelector('.status').innerHTML = `<span></span>${ticket.status}`;
                            }
                        });
                    }
                    lastUpdate = data.lastUpdate || lastUpdate;
                }
            })
            .catch(error => {
                console.error('Error checking updates:', error);
                pollingDelay = Math.min(pollingDelay * 2, 30000);
            })
            .finally(() => {
                document.getElementById('loading-spinner').style.display = 'none';
                setTimeout(checkUpdates, pollingDelay);
            });
        }

        function updateMetrics() {
            fetch('../functions/check_admin_updates.php', {
                method: 'POST',
                headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
                body: 'fetch_metrics=1'
            })
            .then(response => response.json())
            .then(data => {
                if (data.success) {
                    document.getElementById('metric-total').textContent = data.metrics.total.toLocaleString();
                    document.getElementById('metric-total-change').textContent = (data.metricChanges.total >= 0 ? '+' : '') + data.metricChanges.total.toFixed(2) + '%';
                    document.getElementById('metric-total-change').className = `stats ${data.metricChanges.total >= 0 ? 'up' : 'down'}`;
                    document.getElementById('metric-pending').textContent = data.metrics.pending.toLocaleString();
                    document.getElementById('metric-pending-change').textContent = (data.metricChanges.pending >= 0 ? '+' : '') + data.metricChanges.pending.toFixed(2) + '%';
                    document.getElementById('metric-pending-change').className = `stats ${data.metricChanges.pending >= 0 ? 'up' : 'down'}`;
                    document.getElementById('metric-opened').textContent = data.metrics.opened.toLocaleString();
                    document.getElementById('metric-opened-change').textContent = (data.metricChanges.opened >= 0 ? '+' : '') + data.metricChanges.opened.toFixed(2) + '%';
                    document.getElementById('metric-opened-change').className = `stats ${data.metricChanges.opened >= 0 ? 'up' : 'down'}`;
                    document.getElementById('metric-closed').textContent = data.metrics.closed.toLocaleString();
                    document.getElementById('metric-closed-change').textContent = (data.metricChanges.closed >= 0 ? '+' : '') + data.metricChanges.closed.toFixed(2) + '%';
                    document.getElementById('metric-closed-change').className = `stats ${data.metricChanges.closed >= 0 ? 'up' : 'down'}`;
                }
            });
        }

        document.addEventListener('DOMContentLoaded', function() {
            checkUpdates();
            setInterval(updateMetrics, 30000);

            new Chart(document.getElementById('resolutionChart').getContext('2d'), {
                type: 'bar',
                data: {
                    labels: [<?php echo "'" . implode("','", array_column($analytics, 'department')) . "'"; ?>],
                    datasets: [{
                        label: 'Avg Resolution Time (Hours)',
                        data: [<?php echo implode(',', array_column($analytics, 'avgResolutionTime')); ?>],
                        backgroundColor: '#17a2b8'
                    }]
                },
                options: { scales: { y: { beginAtZero: true } } }
            });

            document.getElementById('select-all').addEventListener('change', toggleSelectAll);
            document.getElementById('bulk-actions').addEventListener('change', e => handleBulkAction(e.target.value));
            document.getElementById('search-input').addEventListener('keypress', e => { if (e.key === 'Enter') filterTable(); });
            document.getElementById('staff-search-input').addEventListener('keypress', e => { if (e.key === 'Enter') filterStaffTable(); });
            document.getElementById('department-filter').addEventListener('change', filterTable);
            document.getElementById('status-filter').addEventListener('change', filterTable);
            document.getElementById('staff-department-filter').addEventListener('change', filterStaffTable);

            document.querySelectorAll('.notification').forEach(n => {
                n.addEventListener('click', () => {
                    const ticketId = n.dataset.ticketId;
                    if (ticketId) {
                        viewTicket(ticketId);
                        closeNotificationModal();
                    }
                });
            });
        });
    </script>
</body>
</html>