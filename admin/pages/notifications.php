<?php
session_start();
require_once __DIR__ . '/../middleware/auth.php';
require_once __DIR__ . '/../../config/config.php';
require_once __DIR__ . '/../../vendor/autoload.php';
require_once __DIR__ . '/../../functions/alert_helper.php';
require_once __DIR__ . '/../../functions/activity_logger.php';
require_once __DIR__ . '/../../functions/trigger_notifications.php';

use Ratchet\Client;

// Check admin and CSRF for GET
$adminId = $_SESSION['admin_id'] ?? null;
$csrfToken = $_GET['csrf_token'] ?? '';

// Ensure CSRF token is set
if (!isset($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}

if (!$adminId) {
    setAlert('error', 'Error', 'Unauthorized access.');
    error_log("Unauthorized access: admin_id=$adminId");
    header('Location: ../login.php');
    exit;
}

// Database connection
global $conn;
if (!$conn) {
    setAlert('error', 'System Error', 'Database connection failed.');
    error_log("Database connection failed: " . mysqli_connect_error());
    header('Location: ../login.php');
    exit;
}

// Fetch admin settings
$query = "SELECT in_app_notifications FROM admin_settings WHERE adminId = ?";
$stmt = mysqli_prepare($conn, $query);
mysqli_stmt_bind_param($stmt, 'i', $adminId);
mysqli_stmt_execute($stmt);
$settings = mysqli_fetch_assoc(mysqli_stmt_get_result($stmt)) ?: ['in_app_notifications' => 1];
mysqli_stmt_close($stmt);

// Handle mark notification as read (AJAX)
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['mark_notification_read']) && verifyCsrfToken($_POST['csrf_token'] ?? '')) {
    header('Content-Type: application/json');
    $notificationId = (int)$_POST['notification_id'];
    mysqli_begin_transaction($conn);
    try {
        $query = "UPDATE notifications SET isRead = 1 WHERE notificationId = ? AND recipientId = ? AND recipientType = 'admin'";
        $stmt = mysqli_prepare($conn, $query);
        mysqli_stmt_bind_param($stmt, 'ii', $notificationId, $adminId);
        $success = mysqli_stmt_execute($stmt);
        mysqli_stmt_close($stmt);
        if ($success) {
            logActivity($conn, 'mark_notification_read', ['notification_id' => $notificationId], $adminId, 'admin');
            mysqli_commit($conn);
            // Trigger WebSocket counts_update for admin
            Ratchet\Client\connect('ws://localhost:8080')->then(function($ws_conn) use ($adminId) {
                $ws_conn->send(json_encode([
                    'type' => 'notification',
                    'recipientId' => $adminId,
                    'recipientType' => 'admin',
                    'notification' => ['id' => 0] // Dummy notification to trigger counts_update
                ]));
                $ws_conn->close();
            }, function($e) use ($adminId, $notificationId) {
                error_log("WebSocket error in mark_notification_read for admin_id=$adminId, notification_id=$notificationId: " . $e->getMessage());
            });
            echo json_encode(['success' => true]);
        } else {
            throw new Exception('Failed to mark notification as read.');
        }
    } catch (Exception $e) {
        mysqli_rollback($conn);
        error_log("Failed to mark notification $notificationId: " . $e->getMessage());
        echo json_encode(['success' => false, 'error' => $e->getMessage()]);
    }
    exit;
}

// Handle Do Not Disturb toggle
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['toggle_dnd']) && verifyCsrfToken($_POST['csrf_token'] ?? '')) {
    $inAppNotifications = $settings['in_app_notifications'] ? 0 : 1;
    mysqli_begin_transaction($conn);
    try {
        $query = "INSERT INTO admin_settings (adminId, in_app_notifications) VALUES (?, ?) 
                  ON DUPLICATE KEY UPDATE in_app_notifications = ?";
        $stmt = mysqli_prepare($conn, $query);
        mysqli_stmt_bind_param($stmt, 'iii', $adminId, $inAppNotifications, $inAppNotifications);
        $success = mysqli_stmt_execute($stmt);
        mysqli_stmt_close($stmt);
        if ($success) {
            logActivity($conn, 'toggle_dnd', ['in_app_notifications' => $inAppNotifications], $adminId, 'admin');
            mysqli_commit($conn);
            setAlert('success', 'Success', 'Do Not Disturb setting updated.');
        } else {
            throw new Exception('Failed to update Do Not Disturb setting.');
        }
    } catch (Exception $e) {
        mysqli_rollback($conn);
        error_log("Failed to update DND: " . $e->getMessage());
        setAlert('error', 'Error', 'Failed to update Do Not Disturb setting.');
    }
    header("Location: notifications.php?csrf_token=" . urlencode($_SESSION['csrf_token']));
    exit;
}

// Handle mark all as read
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['mark_all_read']) && verifyCsrfToken($_POST['csrf_token'] ?? '')) {
    mysqli_begin_transaction($conn);
    try {
        $query = "UPDATE notifications SET isRead = 1 WHERE recipientId = ? AND recipientType = 'admin' AND isRead = 0";
        $stmt = mysqli_prepare($conn, $query);
        mysqli_stmt_bind_param($stmt, 'i', $adminId);
        $success = mysqli_stmt_execute($stmt);
        mysqli_stmt_close($stmt);
        if ($success) {
            logActivity($conn, 'mark_all_notifications_read', [], $adminId, 'admin');
            mysqli_commit($conn);
            // Trigger WebSocket counts_update for admin
            Ratchet\Client\connect('ws://localhost:8080')->then(function($ws_conn) use ($adminId) {
                $ws_conn->send(json_encode([
                    'type' => 'notification',
                    'recipientId' => $adminId,
                    'recipientType' => 'admin',
                    'notification' => ['id' => 0] // Dummy notification to trigger counts_update
                ]));
                $ws_conn->close();
            }, function($e) use ($adminId) {
                error_log("WebSocket error in mark_all_read for admin_id=$adminId: " . $e->getMessage());
            });
            setAlert('success', 'Success', 'All notifications marked as read.');
        } else {
            throw new Exception('Failed to mark all notifications as read.');
        }
    } catch (Exception $e) {
        mysqli_rollback($conn);
        error_log("Failed to mark all as read: " . $e->getMessage());
        setAlert('error', 'Error', 'Failed to mark all notifications as read.');
    }
    header("Location: notifications.php?csrf_token=" . urlencode($_SESSION['csrf_token']));
    exit;
}

// Handle delete notification
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['delete_notification']) && verifyCsrfToken($_POST['csrf_token'] ?? '')) {
    $notificationId = (int)$_POST['notification_id'];
    mysqli_begin_transaction($conn);
    try {
        $query = "DELETE FROM notifications WHERE notificationId = ? AND recipientId = ? AND recipientType = 'admin'";
        $stmt = mysqli_prepare($conn, $query);
        mysqli_stmt_bind_param($stmt, 'ii', $notificationId, $adminId);
        $success = mysqli_stmt_execute($stmt);
        mysqli_stmt_close($stmt);
        if ($success) {
            logActivity($conn, 'delete_notification', ['notification_id' => $notificationId], $adminId, 'admin');
            mysqli_commit($conn);
            // Trigger WebSocket counts_update for admin
            Ratchet\Client\connect('ws://localhost:8080')->then(function($ws_conn) use ($adminId) {
                $ws_conn->send(json_encode([
                    'type' => 'notification',
                    'recipientId' => $adminId,
                    'recipientType' => 'admin',
                    'notification' => ['id' => 0] // Dummy notification to trigger counts_update
                ]));
                $ws_conn->close();
            }, function($e) use ($adminId, $notificationId) {
                error_log("WebSocket error in delete_notification for admin_id=$adminId, notification_id=$notificationId: " . $e->getMessage());
            });
            setAlert('success', 'Success', 'Notification deleted.');
        } else {
            throw new Exception('Failed to delete notification.');
        }
    } catch (Exception $e) {
        mysqli_rollback($conn);
        error_log("Failed to delete notification $notificationId: " . $e->getMessage());
        setAlert('error', 'Error', 'Failed to delete notification.');
    }
    header("Location: notifications.php?csrf_token=" . urlencode($_SESSION['csrf_token']));
    exit;
}

// Fetch notifications
$filter = $_GET['filter'] ?? 'all';
$whereClause = "WHERE recipientId = ? AND recipientType = 'admin'";
$params = [$adminId];
$types = 'i';
if ($filter === 'unread') {
    $whereClause .= " AND isRead = 0";
} elseif ($filter === 'read') {
    $whereClause .= " AND isRead = 1";
} elseif ($filter === 'invite') {
    $whereClause .= " AND type = 'invite'";
} elseif ($filter === 'account') {
    $whereClause .= " AND type = 'account'";
} elseif ($filter === 'role') {
    $whereClause .= " AND type = 'role'";
} elseif ($filter === 'ticket') {
    $whereClause .= " AND type IN ('ticket', 'chat', 'survey')";
}
$query = "
    SELECT notificationId AS id, type, title, message, link, icon, isRead, createdAt, ticketId 
    FROM notifications $whereClause 
    ORDER BY isRead ASC, createdAt DESC
";
$stmt = mysqli_prepare($conn, $query);
mysqli_stmt_bind_param($stmt, $types, ...$params);
mysqli_stmt_execute($stmt);
$notifications = mysqli_fetch_all(mysqli_stmt_get_result($stmt), MYSQLI_ASSOC);
mysqli_stmt_close($stmt);

// Calculate unread counts
$unreadCounts = [
    'all' => 0, 'unread' => 0, 'read' => 0, 'invite' => 0, 'account' => 0, 'role' => 0, 'ticket' => 0
];
foreach ($notifications as $notification) {
    $unreadCounts['all']++;
    if (!$notification['isRead']) {
        $unreadCounts['unread']++;
    } else {
        $unreadCounts['read']++;
    }
    if ($notification['type'] === 'invite') {
        $unreadCounts['invite'] += !$notification['isRead'] ? 1 : 0;
    } elseif ($notification['type'] === 'account') {
        $unreadCounts['account'] += !$notification['isRead'] ? 1 : 0;
    } elseif ($notification['type'] === 'role') {
        $unreadCounts['role'] += !$notification['isRead'] ? 1 : 0;
    } elseif (in_array($notification['type'], ['ticket', 'chat', 'survey'])) {
        $unreadCounts['ticket'] += !$notification['isRead'] ? 1 : 0;
    }
}

// Separate latest and oldest notifications
$latestNotifications = [];
$oldestNotifications = [];
$notificationThresholdHours = $config['notification_threshold_hours'] ?? 12;
$now = new DateTime();
foreach ($notifications as $notification) {
    $createdAt = new DateTime($notification['createdAt']);
    if ($now->diff($createdAt)->h < $notificationThresholdHours) {
        $latestNotifications[] = $notification;
    } else {
        $oldestNotifications[] = $notification;
    }
}

// Fetch admin profile
$adminQuery = "SELECT adminName, adminImage, role FROM admin WHERE adminId = ?";
$stmt = mysqli_prepare($conn, $adminQuery);
mysqli_stmt_bind_param($stmt, 'i', $adminId);
mysqli_stmt_execute($stmt);
$admin = mysqli_fetch_assoc(mysqli_stmt_get_result($stmt));
mysqli_stmt_close($stmt);

// Function to format time difference
function formatTimeDifference($createdAt) {
    $now = new DateTime();
    $created = new DateTime($createdAt);
    $interval = $now->diff($created);
    if ($interval->y > 0) return $interval->y . ' year' . ($interval->y > 1 ? 's' : '') . ' ago';
    if ($interval->m > 0) return $interval->m . ' month' . ($interval->m > 1 ? 's' : '') . ' ago';
    if ($interval->d > 0) return $interval->d . ' day' . ($interval->d > 1 ? 's' : '') . ' ago';
    if ($interval->h > 0) return $interval->h . ' hour' . ($interval->h > 1 ? 's' : '') . ' ago';
    if ($interval->i > 0) return $interval->i . ' minute' . ($interval->i > 1 ? 's' : '') . ' ago';
    return 'Just now';
}

// Function to get link text
function getLinkText($type) {
    switch ($type) {
        case 'invite':
            return 'View Invitation';
        case 'account':
            return 'View Account';
        case 'role':
            return 'View Role';
        case 'ticket':
        case 'chat':
        case 'survey':
            return 'View Ticket';
        default:
            return 'View';
    }
}

// Render notification item
function renderNotificationItem($notification, $adminId, $conn) {
    $link = htmlspecialchars($notification['link']);
    $ticketStatus = '';
    $ticketPriority = '';
    if (in_array($notification['type'], ['ticket', 'chat', 'survey']) && $notification['ticketId']) {
        $checkQuery = "SELECT status, priority FROM tickets WHERE ticketId = ?";
        $stmt = mysqli_prepare($conn, $checkQuery);
        mysqli_stmt_bind_param($stmt, 'i', $notification['ticketId']);
        mysqli_stmt_execute($stmt);
        $result = mysqli_stmt_get_result($stmt);
        $ticket = mysqli_fetch_assoc($result);
        $ticketStatus = $ticket['status'] ?? 'Closed';
        $ticketPriority = $ticket['priority'] ?? 'Medium';
        mysqli_stmt_close($stmt);
    }
    ?>
    <div class="notification-item" data-notification-id="<?php echo $notification['id']; ?>">
        <div class="notification-info">
            <div class="notification-icon">
                <span class="unread-identify <?php echo $notification['isRead'] ? 'read' : ''; ?>"></span>
                <span class="icon-img">
                    <i class='bx bx-<?php echo in_array($notification['type'], ['ticket', 'chat', 'survey']) ? 'support' : 'bell'; ?>'></i>
                </span>
            </div>
            <div class="notification-text">
                <span class="title"><?php echo htmlspecialchars($notification['title']); ?></span>
                <?php echo htmlspecialchars($notification['message']); ?>
                <?php if (in_array($notification['type'], ['ticket', 'chat', 'survey']) && $ticketStatus): ?>
                    <p class="ticket-status">
                        Ticket Status: <span class="status <?php echo strtolower($ticketStatus); ?>"><?php echo htmlspecialchars(ucfirst($ticketStatus)); ?></span>
                        | Priority: <span class="priority <?php echo strtolower($ticketPriority); ?>"><?php echo htmlspecialchars($ticketPriority); ?></span>
                    </p>
                <?php endif; ?>
            </div>
        </div>
        <div class="notification-timer">
            <p class="time"><?php echo formatTimeDifference($notification['createdAt']); ?></p>
        </div>
        <div class="view-notification">
            <?php if (in_array($notification['type'], ['ticket', 'chat', 'survey']) && $ticketStatus !== 'Opened'): ?>
                <span class="disabled-link">Ticket <?php echo htmlspecialchars(ucfirst($ticketStatus)); ?></span>
            <?php else: ?>
                <a href="<?php echo $link; ?>" data-notification-id="<?php echo $notification['id']; ?>">
                    <?php echo getLinkText($notification['type']); ?>
                </a>
            <?php endif; ?>
        </div>
        <div class="delete-notification">
            <form method="POST">
                <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($_SESSION['csrf_token']); ?>">
                <input type="hidden" name="notification_id" value="<?php echo $notification['id']; ?>">
                <button type="submit" name="delete_notification" class="btn btn-delete">
                    <i class='bx bx-trash'></i>
                </button>
            </form>
        </div>
    </div>
    <?php
}
?>

<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Notifications - OfferHub Admin</title>
    <link rel="stylesheet" href="../../admin/assets/css/style.css">
    <link href="https://unpkg.com/boxicons@2.1.2/css/boxicons.min.css" rel="stylesheet">
    <style>
        .main-container { max-width: 1000px; margin: 20px; padding: 20px; background: #fff; border-radius: 8px; box-shadow: 0 2px 8px rgba(0,0,0,0.1); }
        .container-title { display: flex; justify-content: space-between; align-items: center; }
        .disable-notifs { display: flex; align-items: center; gap: 10px; }
        .toggle-switch { position: relative; display: inline-block; width: 40px; height: 20px; }
        .toggle-switch input { opacity: 0; width: 0; height: 0; }
        .slider { position: absolute; cursor: pointer; top: 0; left: 0; right: 0; bottom: 0; background: #ccc; transition: 0.4s; border-radius: 20px; }
        .slider:before { position: absolute; content: ""; height: 16px; width: 16px; left: 2px; bottom: 2px; background: #fff; transition: 0.4s; border-radius: 50%; }
        input:checked + .slider { background: #007bff; }
        input:checked + .slider:before { transform: translateX(20px); }
        .filters { display: flex; justify-content: space-between; margin: 20px 0; }
        .filter-buttons { display: flex; gap: 10px; flex-wrap: wrap; }
        .filter { padding: 8px 16px; border: 1px solid #e0e0e0; border-radius: 4px; background: #fafafa; cursor: pointer; }
        .filter.active { background: #007bff; color: #fff; border-color: #007bff; }
        .filter .unread-count { margin-left: 5px; font-size: 0.8em; background: #dc3545; color: #fff; padding: 2px 6px; border-radius: 10px; }
        .mark-read { padding: 8px 16px; background: #28a745; color: #fff; border: none; border-radius: 4px; cursor: pointer; }
        .notification-item { display: flex; justify-content: space-between; align-items: center; padding: 15px; border-bottom: 1px solid #e0e0e0; }
        .notification-info { display: flex; gap: 15px; flex: 1; }
        .notification-icon { display: flex; align-items: center; gap: 5px; }
        .unread-identify { width: 10px; height: 10px; border-radius: 50%; background: #dc3545; }
        .unread-identify.read { background: #ccc; }
        .icon-img i { font-size: 24px; color: #007bff; }
        .notification-text .title { font-weight: bold; display: block; margin-bottom: 5px; }
        .notification-text .ticket-status { font-size: 0.9em; color: #666; margin-top: 5px; }
        .notification-text .status.pending { color: #ffc107; }
        .notification-text .status.opened { color: #17a2b8; }
        .notification-text .status.closed { color: #28a745; }
        .notification-text .priority.urgent { color: #dc3545; }
        .notification-text .priority.high { color: #ff5733; }
        .notification-text .priority.medium { color: #ffc107; }
        .notification-text .priority.low { color: #28a745; }
        .notification-timer .time { font-size: 0.9em; color: #666; }
        .view-notification a, .disabled-link { font-size: 0.9em; color: #007bff; text-decoration: none; }
        .disabled-link { color: #666; cursor: not-allowed; }
        .btn-delete { background: none; border: none; color: #dc3545; cursor: pointer; }
        .notification-modal { display: none; position: fixed; top: 0; right: 0; width: 300px; height: 100%; background: #fff; box-shadow: -2px 0 8px rgba(0,0,0,0.2); z-index: 1000; overflow-y: auto; }
        .modal-content { padding: 20px; }
        .modal-header { display: flex; justify-content: space-between; align-items: center; }
        .notification-nav { display: flex; justify-content: space-between; margin: 10px 0; }
        .notification-nav-buttons button { padding: 5px 10px; }
        .notification-nav-buttons button.active { background: #007bff; color: #fff; border-radius: 4px; }
        .list-title { font-size: 1.1em; margin: 10px 0; }
        .modal-footer button { width: 100%; padding: 10px; background: #007bff; color: #fff; border: none; border-radius: 4px; }
        .alert { padding: 10px; margin: 10px 0; border-radius: 4px; }
        .alert.success { background: #d4edda; color: #155724; }
        .alert.error { background: #f8d7da; color: #721c24; }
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
        @media (max-width: 600px) {
            .main-container { margin: 10px; padding: 15px; }
            .filter-buttons { flex-direction: column; }
            .filter { width: 100%; text-align: center; }
            .notification-item { flex-direction: column; align-items: flex-start; gap: 10px; }
            .notification-modal { width: 100%; }
        }
    </style>
</head>
<body>
    <?php include __DIR__ . '/../../functions/alert.php'; ?>
    <div class="wrapper">
        <?php include __DIR__ . '/../components/sidebar.php'; ?>

        <main class="main-container">
            <header>
                <h1>Notifications</h1>
                <div class="header-tools">
                    <div class="searchbar-container">
                        <input type="search" placeholder="Search stock, order, etc.">
                        <i class='bx bx-search'></i>
                    </div>
                    <div class="header-action">
                        <a href="ticket.php" class="admin-message"><i class='bx bx-message-square-dots'></i></a>
                        <button class="admin-notification-btn" onclick="openNotificationModal()" aria-label="Open notifications">
                            <i class='bx bx-bell'></i>
                            <?php if ($unreadCounts['unread'] > 0): ?>
                                <span class="unread-count"><?php echo $unreadCounts['unread']; ?></span>
                            <?php endif; ?>
                        </button>
                        <div id="notification-modal" class="notification-modal" role="dialog" aria-labelledby="notification-modal-title">
                            <div class="modal-content">
                                <div class="modal-header">
                                    <div class="modal-title">
                                        <h4 id="notification-modal-title">Notifications</h4>
                                        <p>Stay updated with your latest notifications</p>
                                    </div>
                                    <div class="modal-close-btns">
                                        <button class="expand-modal" aria-label="Expand notifications"><i class='bx bx-expand'></i></button>
                                        <button class="close-modal" onclick="closeNotificationModal()" aria-label="Close notifications">×</button>
                                    </div>
                                </div>
                                <div class="notification-nav">
                                    <div class="notification-nav-buttons">
                                        <button class="<?php echo $filter === 'all' ? 'active' : ''; ?>" onclick="filterNotifications('all')" aria-label="View all notifications">All</button>
                                        <button class="<?php echo $filter === 'unread' ? 'active' : ''; ?>" onclick="filterNotifications('unread')" aria-label="View unread notifications">Unread (<span id="modal-unread-count"><?php echo $unreadCounts['unread']; ?></span>)</button>
                                    </div>
                                    <div class="notification-nav-actions">
                                        <button onclick="markAllAsRead()" aria-label="Mark all notifications as read"><i class='bx bx-check-double'></i> Mark all as read</button>
                                    </div>
                                </div>
                                <div class="modal-body">
                                    <div class="notification-list" id="modal-notification-list">
                                        <?php
                                        $currentDate = null;
                                        foreach ($notifications as $notification):
                                            $notificationDate = date('Y-m-d', strtotime($notification['createdAt']));
                                            if ($notificationDate !== $currentDate):
                                                $currentDate = $notificationDate;
                                                echo '<p class="list-title">' . ($notificationDate === date('Y-m-d') ? 'Today' : date('F d, Y', strtotime($notificationDate))) . '</p>';
                                            endif;
                                            renderNotificationItem($notification, $adminId, $conn);
                                        endforeach;
                                        if (empty($notifications)): ?>
                                            <p>No notifications available.</p>
                                        <?php endif; ?>
                                    </div>
                                </div>
                                <div class="modal-footer">
                                    <button onclick="closeNotificationModal()" aria-label="Close notifications">Close</button>
                                </div>
                            </div>
                        </div>
                    </div>
                    <div class="user-profile" onclick="toggleUserMenu()">
                        <img src="<?php echo htmlspecialchars($admin['adminImage'] ?: '../assets/images/default-admin.png'); ?>" alt="User">
                        <div>
                            <h4><?php echo htmlspecialchars($admin['adminName']); ?></h4>
                            <p><?php echo ucfirst($admin['role']); ?></p>
                        </div>
                        <i class='bx bx-chevron-down'></i>
                    </div>
                    <div class="user-menu" id="user-menu">
                        <ul>
                            <li><a href="profile.php"><i class='bx bx-user'></i> View Profile</a></li>
                            <li><a href="settings.php"><i class='bx bx-cog'></i> Account Settings</a></li>
                            <li><a href="logout.php"><i class='bx bx-log-out'></i> Logout</a></li>
                        </ul>
                    </div>
                </div>
            </header>
            <div class="container-header">
                <div class="breadcrumb">
                    <a href="dashboard.php">Dashboard</a> &gt; <span>Notifications</span>
                </div>
                <div class="container-title">
                    <div class="disable-notifs">
                        <p>Do not disturb</p>
                        <form method="POST">
                            <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($_SESSION['csrf_token']); ?>">
                            <label class="toggle-switch">
                                <input type="checkbox" name="in_app_notifications" <?php echo $settings['in_app_notifications'] ? 'checked' : ''; ?> onchange="this.form.submit()">
                                <input type="hidden" name="toggle_dnd" value="1">
                                <span class="slider"></span>
                            </label>
                        </form>
                    </div>
                </div>
                <div class="filters">
                    <div class="filter-buttons">
                        <button class="filter <?php echo $filter === 'all' ? 'active' : ''; ?>" onclick="filterNotifications('all')">All<?php if ($unreadCounts['unread'] > 0) echo "<span class='unread-count'>{$unreadCounts['unread']}</span>"; ?></button>
                        <button class="filter <?php echo $filter === 'unread' ? 'active' : ''; ?>" onclick="filterNotifications('unread')">Unread<?php if ($unreadCounts['unread'] > 0) echo "<span class='unread-count'>{$unreadCounts['unread']}</span>"; ?></button>
                        <button class="filter <?php echo $filter === 'read' ? 'active' : ''; ?>" onclick="filterNotifications('read')">Read<?php if ($unreadCounts['read'] > 0) echo "<span class='unread-count'>{$unreadCounts['read']}</span>"; ?></button>
                        <button class="filter <?php echo $filter === 'invite' ? 'active' : ''; ?>" onclick="filterNotifications('invite')">Invites<?php if ($unreadCounts['invite'] > 0) echo "<span class='unread-count'>{$unreadCounts['invite']}</span>"; ?></button>
                        <button class="filter <?php echo $filter === 'account' ? 'active' : ''; ?>" onclick="filterNotifications('account')">Account<?php if ($unreadCounts['account'] > 0) echo "<span class='unread-count'>{$unreadCounts['account']}</span>"; ?></button>
                        <button class="filter <?php echo $filter === 'role' ? 'active' : ''; ?>" onclick="filterNotifications('role')">Roles<?php if ($unreadCounts['role'] > 0) echo "<span class='unread-count'>{$unreadCounts['role']}</span>"; ?></button>
                        <button class="filter <?php echo $filter === 'ticket' ? 'active' : ''; ?>" onclick="filterNotifications('ticket')">Tickets<?php if ($unreadCounts['ticket'] > 0) echo "<span class='unread-count'>{$unreadCounts['ticket']}</span>"; ?></button>
                    </div>
                    <div class="mark-notification">
                        <form method="POST">
                            <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($_SESSION['csrf_token']); ?>">
                            <button type="submit" name="mark_all_read" class="mark-read">Mark all as read</button>
                        </form>
                    </div>
                </div>
            </div>

            <div class="notification-container <?php echo $filter === 'all' ? 'all' : ''; ?>">
                <?php if ($filter === 'all'): ?>
                    <div class="latest-notification all-section">
                        <h4>Latest</h4>
                        <?php if (empty($latestNotifications)): ?>
                            <p>No recent notifications.</p>
                        <?php else: ?>
                            <?php foreach ($latestNotifications as $notification): ?>
                                <?php renderNotificationItem($notification, $adminId, $conn); ?>
                            <?php endforeach; ?>
                        <?php endif; ?>
                    </div>
                    <div class="oldest-notification all-section">
                        <h4>Older</h4>
                        <?php if (empty($oldestNotifications)): ?>
                            <p>No older notifications.</p>
                        <?php else: ?>
                            <?php foreach ($oldestNotifications as $notification): ?>
                                <?php renderNotificationItem($notification, $adminId, $conn); ?>
                            <?php endforeach; ?>
                        <?php endif; ?>
                    </div>
                <?php else: ?>
                    <?php if (empty($notifications)): ?>
                        <p>No <?php echo htmlspecialchars(ucfirst($filter)); ?> notifications yet.</p>
                    <?php else: ?>
                        <?php foreach ($notifications as $notification): ?>
                            <?php renderNotificationItem($notification, $adminId, $conn); ?>
                        <?php endforeach; ?>
                    <?php endif; ?>
                <?php endif; ?>
            </div>
            <footer>
                <p>Copyright © 2025 OfferHub <a href="#">Privacy Policy</a> <a href="#">Terms & Conditions</a> <a href="#">Contact</a></p>
            </footer>
        </main>
    </div>
    <div class="loading-spinner" id="loading-spinner"></div>

    <script>
        let lastUpdate = '<?php echo date('Y-m-d H:i:s'); ?>';
        const adminId = <?php echo $adminId; ?>;
        const csrfToken = '<?php echo htmlspecialchars($_SESSION['csrf_token']); ?>';
        const inAppNotifications = <?php echo $settings['in_app_notifications'] ? 'true' : 'false'; ?>;
        let socket;
        let pollingDelay = 5000;

        function updateUnreadCount(count) {
            const unreadCountElement = document.querySelector('.admin-notification-btn .unread-count');
            const modalUnreadButton = document.querySelector('.notification-nav-buttons button:nth-child(2)');
            const filterButtons = document.querySelectorAll('.filter-buttons .filter');
            if (count > 0) {
                if (unreadCountElement) {
                    unreadCountElement.textContent = count;
                } else {
                    const span = document.createElement('span');
                    span.className = 'unread-count';
                    span.textContent = count;
                    document.querySelector('.admin-notification-btn').appendChild(span);
                }
                modalUnreadButton.innerHTML = `Unread (<span id="modal-unread-count">${count}</span>)`;
                filterButtons.forEach(button => {
                    if (button.textContent.includes('Unread')) {
                        button.innerHTML = `Unread<span class='unread-count'>${count}</span>`;
                    } else if (button.textContent.includes('All') && count > 0) {
                        button.innerHTML = `All<span class='unread-count'>${count}</span>`;
                    }
                });
            } else {
                unreadCountElement?.remove();
                modalUnreadButton.innerHTML = 'Unread (<span id="modal-unread-count">0</span>)';
                filterButtons.forEach(button => {
                    if (button.textContent.includes('Unread')) {
                        button.innerHTML = 'Unread';
                    } else if (button.textContent.includes('All')) {
                        button.innerHTML = 'All';
                    }
                });
            }
        }

        function openNotificationModal() {
            document.getElementById('notification-modal').style.display = 'block';
        }

        function closeNotificationModal() {
            document.getElementById('notification-modal').style.display = 'none';
        }

        function filterNotifications(filter) {
            window.location.href = `notifications.php?filter=${filter}&csrf_token=${encodeURIComponent(csrfToken)}`;
        }

        function markAllAsRead() {
            fetch('', {
                method: 'POST',
                headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
                body: `mark_all_read=1&csrf_token=${encodeURIComponent(csrfToken)}`
            })
            .then(response => response.json())
            .then(data => {
                if (data.success) {
                    document.querySelectorAll('.notification-item').forEach(item => {
                        item.querySelector('.unread-identify').classList.add('read');
                    });
                    updateUnreadCount(0);
                }
            })
            .catch(error => console.error('Error marking all as read:', error));
        }

        function toggleUserMenu() {
            const menu = document.getElementById('user-menu');
            menu.style.display = menu.style.display === 'block' ? 'none' : 'block';
        }

        function initWebSocket() {
            socket = new WebSocket('ws://localhost:8080');

            socket.onopen = () => {
                console.log('WebSocket connected');
                socket.send(JSON.stringify({
                    type: 'auth',
                    recipientId: adminId,
                    isAdmin: true,
                    csrfToken: csrfToken
                }));
            };

            socket.onmessage = (event) => {
                const data = JSON.parse(event.data);
                if (!data.success) {
                    console.error('WebSocket error:', data.error);
                    return;
                }

                if (data.type === 'notification' && inAppNotifications && data.notification.id !== 0) {
                    appendNotification(data.notification);
                    showAlert('success', 'New Notification', data.notification.title);
                }

                if (data.type === 'counts_update') {
                    updateUnreadCount(data.unreadCount);
                }
            };

            socket.onclose = () => {
                console.log('WebSocket disconnected. Reconnecting...');
                setTimeout(initWebSocket, 5000);
            };

            socket.onerror = (error) => {
                console.error('WebSocket error:', error);
                startFallbackPolling();
            };
        }

        function appendNotification(notification) {
            const container = document.querySelector('.notification-container.all .latest-notification') || document.querySelector('.notification-container');
            const modalContainer = document.getElementById('modal-notification-list');
            const currentIds = Array.from(container.querySelectorAll('.notification-item')).map(n => parseInt(n.dataset.notificationId));
            if (!currentIds.includes(notification.id)) {
                const ticketStatus = notification.ticketStatus || 'Closed';
                const ticketPriority = notification.ticketPriority || 'Medium';
                const linkText = {
                    'invite': 'View Invitation',
                    'account': 'View Account',
                    'role': 'View Role',
                    'ticket': 'View Ticket',
                    'chat': 'View Ticket',
                    'survey': 'View Ticket'
                }[notification.type] || 'View';
                const notificationHtml = `
                    <div class="notification-item" data-notification-id="${notification.id}">
                        <div class="notification-info">
                            <div class="notification-icon">
                                <span class="unread-identify ${notification.isRead ? 'read' : ''}"></span>
                                <span class="icon-img">
                                    <i class='bx bx-${notification.type === 'ticket' || notification.type === 'chat' || notification.type === 'survey' ? 'support' : 'bell'}'></i>
                                </span>
                            </div>
                            <div class="notification-text">
                                <span class="title">${notification.title}</span>
                                ${notification.message}
                                ${notification.ticketId ? `<p class="ticket-status">Ticket Status: <span class="status ${ticketStatus.toLowerCase()}">${ticketStatus}</span> | Priority: <span class="priority ${ticketPriority.toLowerCase()}">${ticketPriority}</span></p>` : ''}
                            </div>
                        </div>
                        <div class="notification-timer">
                            <p class="time">${formatTimeDifference(notification.createdAt)}</p>
                        </div>
                        <div class="view-notification">
                            ${notification.type === 'ticket' && ticketStatus !== 'Opened' ? `<span class="disabled-link">Ticket ${ticketStatus}</span>` : `<a href="${notification.link}" data-notification-id="${notification.id}">${linkText}</a>`}
                        </div>
                        <div class="delete-notification">
                            <form method="POST">
                                <input type="hidden" name="csrf_token" value="${csrfToken}">
                                <input type="hidden" name="notification_id" value="${notification.id}">
                                <button type="submit" name="delete_notification" class="btn btn-delete">
                                    <i class='bx bx-trash'></i>
                                </button>
                            </form>
                        </div>
                    </div>`;
                const listTitle = `<p class="list-title">Today</p>`;
                if (!container.querySelector('.list-title')) {
                    container.insertAdjacentHTML('afterbegin', listTitle);
                    modalContainer.insertAdjacentHTML('afterbegin', listTitle);
                }
                container.insertAdjacentHTML('afterbegin', notificationHtml);
                modalContainer.insertAdjacentHTML('afterbegin', notificationHtml);

                // Update view-notification click handlers
                document.querySelectorAll('.view-notification a').forEach(link => {
                    link.addEventListener('click', function(e) {
                        const notificationId = this.getAttribute('data-notification-id');
                        fetch('', {
                            method: 'POST',
                            headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
                            body: `mark_notification_read=1&notification_id=${notificationId}&csrf_token=${encodeURIComponent(csrfToken)}`
                        })
                        .then(response => response.json())
                        .then(data => {
                            if (data.success) {
                                this.closest('.notification-item').querySelector('.unread-identify').classList.add('read');
                                let count = parseInt(document.querySelector('.admin-notification-btn .unread-count')?.textContent || '0') - 1;
                                updateUnreadCount(count);
                            }
                        })
                        .catch(error => console.error('Error marking notification as read:', error));
                    });
                });
            }
        }

        function startFallbackPolling() {
            document.getElementById('loading-spinner').style.display = 'block';
            fetch('../functions/check_admin_updates.php', {
                method: 'POST',
                headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
                body: `last_update=${encodeURIComponent(lastUpdate)}&admin_id=${adminId}&csrf_token=${encodeURIComponent(csrfToken)}`
            })
            .then(response => response.json())
            .then(data => {
                pollingDelay = 5000;
                if (data.success && data.notifications && data.notifications.length > 0) {
                    const container = document.querySelector('.notification-container.all .latest-notification') || document.querySelector('.notification-container');
                    const modalContainer = document.getElementById('modal-notification-list');
                    const currentIds = Array.from(container.querySelectorAll('.notification-item')).map(n => parseInt(n.dataset.notificationId));
                    let newUnreadCount = parseInt(document.querySelector('.admin-notification-btn .unread-count')?.textContent || '0');
                    data.notifications.forEach(n => {
                        if (!currentIds.includes(n.id)) {
                            appendNotification(n);
                            if (!n.isRead) newUnreadCount++;
                        }
                    });
                    updateUnreadCount(newUnreadCount);
                    showAlert('success', 'New Notification', data.notifications[0].title);
                }
                lastUpdate = data.lastUpdate || lastUpdate;
                setTimeout(startFallbackPolling, pollingDelay);
            })
            .catch(error => {
                console.error('Error checking updates:', error);
                pollingDelay = Math.min(pollingDelay * 2, 30000);
                setTimeout(startFallbackPolling, pollingDelay);
            })
            .finally(() => {
                document.getElementById('loading-spinner').style.display = 'none';
            });
        }

        function showAlert(type, title, message) {
            const alertContainer = document.createElement('div');
            alertContainer.className = `alert ${type}`;
            alertContainer.innerHTML = `<strong>${title}:</strong> ${message}`;
            document.body.appendChild(alertContainer);
            setTimeout(() => alertContainer.remove(), 5000);
        }

        document.addEventListener('DOMContentLoaded', () => {
            initWebSocket();
            document.querySelectorAll('.view-notification a').forEach(link => {
                link.addEventListener('click', function(e) {
                    const notificationId = this.getAttribute('data-notification-id');
                    fetch('', {
                        method: 'POST',
                        headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
                        body: `mark_notification_read=1&notification_id=${notificationId}&csrf_token=${encodeURIComponent(csrfToken)}`
                    })
                    .then(response => response.json())
                    .then(data => {
                        if (data.success) {
                            this.closest('.notification-item').querySelector('.unread-identify').classList.add('read');
                            let count = parseInt(document.querySelector('.admin-notification-btn .unread-count')?.textContent || '0') - 1;
                            updateUnreadCount(count);
                        }
                    })
                    .catch(error => console.error('Error marking notification as read:', error));
                });
            });
        });
    </script>
</body>
</html>