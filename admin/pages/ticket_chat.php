<?php
session_start();
require_once __DIR__ . '/../middleware/auth.php';
require_once __DIR__ . '/../functions/permissions.php';
require_once __DIR__ . '/../../functions/alert_helper.php';
require_once __DIR__ . '/../../config/config.php';
require_once __DIR__ . '/../../functions/trigger_notifications.php';

// Restrict to users with manage_tickets permission or superadmin
requirePermission('manage_tickets');

// Database connection
global $conn;

// Validate ticket ID
$ticketId = isset($_GET['ticketId']) ? (int)$_GET['ticketId'] : 0;
if ($ticketId <= 0) {
    setAlert('error', 'Invalid Ticket', 'Invalid ticket ID.');
    header('Location: ticket.php');
    exit;
}

// Fetch ticket details
$query = "
    SELECT t.ticketId, t.subject, t.department, t.status, t.priority, t.createdAt, t.userId, t.adminId,
           u.userName, u.userImage, a.adminName as assignedStaff
    FROM tickets t
    JOIN users u ON t.userId = u.userId
    LEFT JOIN admin a ON t.adminId = a.adminId
    WHERE t.ticketId = ? AND t.archived = 0
";
$stmt = mysqli_prepare($conn, $query);
mysqli_stmt_bind_param($stmt, 'i', $ticketId);
mysqli_stmt_execute($stmt);
$result = mysqli_stmt_get_result($stmt);
$ticket = mysqli_fetch_assoc($result);
mysqli_stmt_close($stmt);

if (!$ticket) {
    setAlert('error', 'Ticket Not Found', 'The requested ticket does not exist or is archived.');
    header('Location: ticket.php');
    exit;
}

// Fetch chat messages
$query = "
    SELECT m.messageId, m.senderId, m.senderType, m.message, m.createdAt, m.isRead, m.files,
           IF(m.senderType = 'user', u.userName, a.adminName) as senderName,
           IF(m.senderType = 'user', u.userImage, a.adminImage) as senderImage
    FROM ticket_messages m
    LEFT JOIN users u ON m.senderId = u.userId AND m.senderType = 'user'
    LEFT JOIN admin a ON m.senderId = a.adminId AND m.senderType = 'admin'
    WHERE m.ticketId = ?
    ORDER BY m.createdAt ASC
";
$stmt = mysqli_prepare($conn, $query);
mysqli_stmt_bind_param($stmt, 'i', $ticketId);
mysqli_stmt_execute($stmt);
$result = mysqli_stmt_get_result($stmt);
$messages = mysqli_fetch_all($result, MYSQLI_ASSOC);
mysqli_stmt_close($stmt);

// Fetch staff for assignment
$query = "SELECT adminId, adminName, role, status FROM admin WHERE status != 'Deactivated' ORDER BY adminName";
$result = mysqli_query($conn, $query);
$staff = mysqli_fetch_all($result, MYSQLI_ASSOC);
mysqli_free_result($result);

// Fetch current tracking session
$adminId = (int)$_SESSION['admin_id'];
$query = "
    SELECT trackingId, startTime, endTime, duration, status
    FROM ticket_time_tracking
    WHERE ticketId = ? AND adminId = ? AND status IN ('running', 'paused')
    ORDER BY createdAt DESC
    LIMIT 1
";
$stmt = mysqli_prepare($conn, $query);
mysqli_stmt_bind_param($stmt, 'ii', $ticketId, $adminId);
mysqli_stmt_execute($stmt);
$result = mysqli_stmt_get_result($stmt);
$trackingSession = mysqli_fetch_assoc($result);
mysqli_stmt_close($stmt);

// Calculate total duration for display
$totalDuration = 0;
if ($trackingSession) {
    $totalDuration = $trackingSession['duration'];
    if ($trackingSession['status'] === 'running' && $trackingSession['startTime']) {
        $start = new DateTime($trackingSession['startTime']);
        $now = new DateTime();
        $interval = $now->getTimestamp() - $start->getTimestamp();
        $totalDuration += $interval;
    }
}

// Handle AJAX requests for time tracking
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && verifyCsrfToken($_POST['csrf_token'])) {
    header('Content-Type: application/json');
    try {
        if ($_POST['action'] === 'start_timer') {
            if ($trackingSession && $trackingSession['status'] === 'running') {
                throw new Exception('Timer is already running.');
            }
            if ($trackingSession && $trackingSession['status'] === 'paused') {
                $query = "UPDATE ticket_time_tracking SET status = 'running', startTime = NOW() WHERE trackingId = ?";
                $stmt = mysqli_prepare($conn, $query);
                mysqli_stmt_bind_param($stmt, 'i', $trackingSession['trackingId']);
                mysqli_stmt_execute($stmt);
                mysqli_stmt_close($stmt);
            } else {
                $query = "INSERT INTO ticket_time_tracking (ticketId, adminId, startTime, status, createdAt) VALUES (?, ?, NOW(), 'running', NOW())";
                $stmt = mysqli_prepare($conn, $query);
                mysqli_stmt_bind_param($stmt, 'ii', $ticketId, $adminId);
                mysqli_stmt_execute($stmt);
                mysqli_stmt_close($stmt);
            }
            echo json_encode(['success' => true, 'status' => 'running']);
            exit;
        } elseif ($_POST['action'] === 'pause_timer') {
            if (!$trackingSession || $trackingSession['status'] !== 'running') {
                throw new Exception('No running timer to pause.');
            }
            $start = new DateTime($trackingSession['startTime']);
            $now = new DateTime();
            $duration = $trackingSession['duration'] + ($now->getTimestamp() - $start->getTimestamp());
            $query = "UPDATE ticket_time_tracking SET status = 'paused', endTime = NOW(), duration = ? WHERE trackingId = ?";
            $stmt = mysqli_prepare($conn, $query);
            mysqli_stmt_bind_param($stmt, 'ii', $duration, $trackingSession['trackingId']);
            mysqli_stmt_execute($stmt);
            mysqli_stmt_close($stmt);
            echo json_encode(['success' => true, 'status' => 'paused']);
            exit;
        } elseif ($_POST['action'] === 'get_timer') {
            $duration = 0;
            if ($trackingSession) {
                $duration = $trackingSession['duration'];
                if ($trackingSession['status'] === 'running') {
                    $start = new DateTime($trackingSession['startTime']);
                    $now = new DateTime();
                    $duration += $now->getTimestamp() - $start->getTimestamp();
                }
            }
            $roundedDuration = round($duration / 900) * 900;
            $hours = floor($roundedDuration / 3600);
            $minutes = floor(($roundedDuration % 3600) / 60);
            $seconds = $roundedDuration % 60;
            echo json_encode([
                'success' => true,
                'hours' => str_pad($hours, 2, '0', STR_PAD_LEFT),
                'minutes' => str_pad($minutes, 2, '0', STR_PAD_LEFT),
                'seconds' => str_pad($seconds, 2, '0', STR_PAD_LEFT),
                'status' => $trackingSession ? $trackingSession['status'] : 'stopped'
            ]);
            exit;
        }
    } catch (Exception $e) {
        echo json_encode(['success' => false, 'error' => $e->getMessage()]);
        exit;
    }
}

// Fetch notifications
if (!empty($settings['in_app_notifications'])) {
    $mutedCategoriesArr = is_array($mutedCategories) ? $mutedCategories : [];
    $mutedPlaceholders = '';
    $params = [$adminId];
    $types = 'i';

    if (!empty($mutedCategoriesArr)) {
        $mutedPlaceholders = implode(',', array_fill(0, count($mutedCategoriesArr), '?'));
        $params = array_merge($params, $mutedCategoriesArr);
        $types .= str_repeat('s', count($mutedCategoriesArr));
    }

    $query = "SELECT id, type, title, message, is_read, createdAt
              FROM admin_notifications
              WHERE adminId = ?";

    if ($mutedPlaceholders) {
        $query .= " AND type NOT IN ($mutedPlaceholders)";
    }

    $query .= " ORDER BY createdAt DESC LIMIT 20";
    $stmt = mysqli_prepare($conn, $query);
    call_user_func_array([$stmt, 'bind_param'], array_merge([$types], $params));

    mysqli_stmt_execute($stmt);
    $result = mysqli_stmt_get_result($stmt);
    $notifications = $result->fetch_all(MYSQLI_ASSOC);
    mysqli_stmt_close($stmt);

    $unreadCount = 0;
    foreach ($notifications as $n) {
        if (!$n['is_read']) $unreadCount++;
    }
}

// Fetch current admin profile
$adminQuery = "SELECT adminId, adminName, email, phoneNumber, adminImage, role, permissions FROM admin WHERE adminId = ?";
$stmt = mysqli_prepare($conn, $adminQuery);
mysqli_stmt_bind_param($stmt, 'i', $adminId);
mysqli_stmt_execute($stmt);
$admin = mysqli_stmt_get_result($stmt)->fetch_assoc();
mysqli_stmt_close($stmt);
$permissions = $admin['permissions'] ? json_decode($admin['permissions'], true) : [];

$currentPage = 'ticket.php';
?>

<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="csrf-token" content="<?php echo htmlspecialchars($_SESSION['csrf_token']); ?>">
    <meta name="admin-id" content="<?php echo $adminId; ?>">
    <meta name="is-admin" content="1">
    <title>Ticket #<?php echo htmlspecialchars($ticket['ticketId']); ?> - OfferHub Admin</title>
    <link rel="stylesheet" href="../../admin/assets/css/style.css">
    <link href="https://unpkg.com/boxicons@2.1.2/css/boxicons.min.css" rel="stylesheet">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.0.0/css/all.min.css">
    <script src="https://cdn.jsdelivr.net/npm/@joeattardi/emoji-button@4.6.4/dist/emoji-button.min.js"></script>
    <script src="../../admin/assets/js/main.js"></script>
    <style>
        /* Existing styles unchanged */
        .main-content { height: 1200px; }
        .ticket-chat-container { display: flex; gap: 20px; margin-top: 4rem; }
        .ticket-sidebar { width: 20%; background: #f8f9fa; padding: 15px; border-radius: 5px; }
        .chat-container { width: 50%; display: flex; flex-direction: column; }
        .chat-area { flex: 1; background: #fff; border: 1px solid #ddd; border-radius: 5px; display: flex; flex-direction: column; }
        .chat-header { display: flex; align-items: center; padding: 10px; border-bottom: 1px solid #ddd; }
        .chat-header .back-arrow { margin-right: 10px; color: #007bff; }
        .chat-header .header-text { flex: 1; }
        .chat-messages { flex: 1; padding: 15px; overflow-y: auto; }
        .message { margin-bottom: 15px; padding: 10px; border-radius: 5px; max-width: 70%; position: relative; }
        .message.sent { background: #007bff; color: #fff; margin-left: auto; }
        .message.received { background: #f1f1f1; color: #333; }
        .message .sender-info { display: flex; align-items: center; margin-bottom: 5px; }
        .message .sender-info img { width: 24px; height: 24px; border-radius: 50%; margin-right: 8px; }
        .message .attachment { margin-top: 5px; }
        .chat-input { display: flex; padding: 10px; border-top: 1px solid #ddd; }
        .chat-input input[type="text"] { flex: 1; padding: 8px; border: 1px solid #ddd; border-radius: 5px; }
        .chat-input .input-icons { display: flex; gap: 10px; align-items: center; margin-left: 10px; }
        .ticket-widget { width: 30%; }
        .widget { background: #fff; border: 1px solid #ddd; border-radius: 5px; padding: 15px; margin-bottom: 20px; }
        .timer-tracker { display: flex; justify-content: space-between; margin: 10px 0; }
        .timer-tracker div { text-align: center; }
        .pause-btn { width: 100%; padding: 10px; background: #007bff; color: #fff; border: none; border-radius: 5px; }
        .pause-btn.paused { background: #6c757d; }
        .ticket-details div { margin-bottom: 15px; }
        .ticket-details label { display: block; margin-bottom: 5px; }
        .ticket-details input, .ticket-details select { width: 100%; padding: 8px; border: 1px solid #ddd; border-radius: 5px; }
        .details-btn { display: flex; gap: 10px; }
        .details-btn button { flex: 1; padding: 10px; border: none; border-radius: 5px; cursor: pointer; }
        .details-btn button:first-child { background: #007bff; color: #fff; }
        .details-btn button:last-child { background: #dc3545; color: #fff; }
        .quick-reply { background: #fff; border: 1px solid #ddd; border-radius: 5px; padding: 15px; }
        .quick-reply-tabs { display: flex; gap: 10px; margin-bottom: 10px; }
        .quick-reply-tabs .tab { padding: 8px 15px; border: none; background: #f1f1f1; border-radius: 5px; cursor: pointer; }
        .quick-reply-tabs .tab.active { background: #007bff; color: #fff; }
        .quick-reply-btn { width: 100%; padding: 10px; background: #007bff; color: #fff; border: none; border-radius: 5px; margin-top: 10px; }
        .content select { width: 100%; padding: 8px; border: 1px solid #ddd; border-radius: 5px; }
        .error, .success { padding: 10px; margin-bottom: 20px; border-radius: 5px; }
        .error { background: #f8d7da; color: #721c24; }
        .success { background: #d4edda; color: #155724; }
        .priority.urgent { color: #dc3545; }
        .priority.urgent span { background: #dc3545; }
        .priority.high { color: #ff5733; }
        .priority.high span { background: #ff5733; }
        .priority.medium { color: #ffc107; }
        .priority.medium span { background: #ffc107; }
        .priority.low { color: #28a745; }
        .priority.low span { background: #28a745; }
        .status.pending { color: #ffc107; }
        .status.pending span { background: #ffc107; }
        .status.opened { color: #17a2b8; }
        .status.opened span { background: #17a2b8; }
        .status.closed { color: #28a745; }
        .status.closed span { background: #28a745; }
    </style>
</head>
<body>
    <?php include __DIR__ . '/../../functions/alert.php'; ?>
    <div class="wrapper">
        <?php include __DIR__ . '/../components/sidebar.php' ?>
        
        <main class="main-content">
            <header>
                <h1>Ticket ID #<?php echo htmlspecialchars($ticket['ticketId']); ?></h1>
                <div class="header-tools">
                    <div class="searchbar-container">
                        <input type="search" placeholder="Search stock, order, etc.">
                        <i class='bx bx-search'></i>
                    </div>
                    <div class="header-action">
                        <a href="#" class="admin-message"><i class='bx bx-message-square-dots'></i></a>
                        <button class="admin-notification-btn" onclick="openNotificationModal()"><i class='bx bx-bell'></i></button>
                        <div id="modal" class="notification-modal" style="display: none;">
                            <div class="modal-content">
                                <div class="modal-header">
                                    <div class="modal-title">
                                        <h4>Notifications</h4>
                                        <p>Stay updated with your latest notifications</p>
                                    </div>
                                    <div class="modal-close-btns">
                                        <button class="expand-modal"><i class='bx bx-expand'></i></button>
                                        <button class="close-modal" onclick="closeNotificationModal()">×</button>
                                    </div>
                                </div>
                                <div class="notification-nav">
                                    <div class="notification-nav-buttons">
                                        <button class="active">All</button>
                                        <button>Unread(<?php echo $unreadCount; ?>)</button>
                                    </div>
                                    <div class="notification-nav-actions">
                                        <button onclick="markAllAsRead()"><i class='bx bx-check-double'></i> Mark all as read</button>
                                    </div>
                                </div>
                                <div class="modal-body">
                                    <div class="notification-list">
                                        <p class="list-title">Today</p>
                                        <?php foreach ($notifications as $n): ?>
                                            <div class="notification">
                                                <div class="notification-icon"><i class='bx bx-<?php echo htmlspecialchars($n['type'] === 'ticket' ? 'support' : 'bell'); ?>'></i></div>
                                                <div class="notification-text">
                                                    <h4 class="text"><?php echo htmlspecialchars($n['title']); ?></h4>
                                                    <p class="date"><?php echo date('M d, Y | h:i A', strtotime($n['createdAt'])); ?></p>
                                                </div>
                                            </div>
                                        <?php endforeach; ?>
                                    </div>
                                </div>
                                <div class="modal-footer">
                                    <button onclick="closeNotificationModal()">Close</button>
                                </div>
                            </div>
                        </div>
                    </div>
                    <div class="user-profile" onclick="toggleUserMenu()">
                        <img src="<?php echo htmlspecialchars($admin['adminImage']); ?>" alt="User">
                        <div>
                            <h4><?php echo htmlspecialchars($admin['adminName']); ?></h4>
                            <p><?php echo ucfirst($admin['role']); ?></p>
                        </div>
                        <i class='bx bx-chevron-down'></i>
                    </div>
                    <div class="user-menu" id="user-menu">
                        <ul>
                            <li><a href="../../admin/pages/profile.php"><i class='bx bx-user'></i> View Profile</a></li>
                            <li><a href="../../admin/pages/settings.php"><i class='bx bx-cog'></i> Account Settings</a></li>
                            <li><a href="../../admin/logout.php"><i class='bx bx-log-out'></i> Logout</a></li>
                        </ul>
                    </div>
                </div>
            </header>

            <div class="ticket-chat-container">
                <div class="ticket-sidebar">
                    <h4>Ticket History</h4>
                    <?php
                    $query = "
                        SELECT action, resource, createdAt
                        FROM audit_logs
                        WHERE resource LIKE 'ticket_$ticketId%'
                        ORDER BY createdAt DESC
                        LIMIT 10
                    ";
                    $result = mysqli_query($conn, $query);
                    $history = mysqli_fetch_all($result, MYSQLI_ASSOC);
                    mysqli_free_result($result);
                    ?>
                    <?php if (empty($history)): ?>
                        <p>No additional history available.</p>
                    <?php else: ?>
                        <ul>
                            <?php foreach ($history as $log): ?>
                                <li><?php echo htmlspecialchars($log['action'] . ' at ' . date('d M, Y H:i', strtotime($log['createdAt']))); ?></li>
                            <?php endforeach; ?>
                        </ul>
                    <?php endif; ?>
                </div>

                <div class="chat-container">
                    <div class="chat-area">
                        <div class="chat-header">
                            <a href="ticket.php" class="back-arrow">←</a>
                            <div class="header-text">
                                <h2 class="chat-title"><?php echo htmlspecialchars($ticket['subject']); ?></h2>
                                <p>
                                    <span class="status <?php echo strtolower($ticket['status']); ?>">
                                        <span></span><?php echo htmlspecialchars($ticket['status']); ?>
                                    </span>
                                    | 
                                    <span class="priority <?php echo strtolower($ticket['priority'] ?? 'medium'); ?>">
                                        <span></span><?php echo htmlspecialchars($ticket['priority'] ?? 'Medium'); ?>
                                    </span>
                                </p>
                            </div>
                            <div class="chat-actions">
                                <button class="action-btn email" title="Email">
                                    <i class='bx bx-envelope'></i>
                                </button>
                                <button class="action-btn call" title="Call">
                                    <i class='bx bx-phone'></i>
                                </button>
                            </div>
                        </div>
                        <div class="chat-messages">
                            <?php foreach ($messages as $message): ?>
                                <div class="message <?php echo $message['senderType'] === 'admin' ? 'sent' : 'received'; ?>">
                                    <div class="sender-info">
                                        <img src="<?php echo htmlspecialchars($message['senderImage'] ?: '/assets/icons/default-' . ($message['senderType'] === 'admin' ? 'admin' : 'profile') . '.png'); ?>" alt="Sender">
                                        <span><?php echo htmlspecialchars($message['senderName']); ?></span>
                                    </div>
                                    <p><?php echo nl2br(htmlspecialchars($message['message'])); ?></p>
                                    <?php
                                    $files = !empty($message['files']) ? json_decode($message['files'], true) : [];
                                    if (!empty($files)):
                                    ?>
                                        <div class="attachment">
                                            <?php foreach ($files as $file): ?>
                                                <?php
                                                $file_name = basename($file);
                                                $file_type = mime_content_type($_SERVER['DOCUMENT_ROOT'] . '/' . $file);
                                                ?>
                                                <?php if (strpos($file_type, 'image/') === 0): ?>
                                                    <a href="/<?php echo htmlspecialchars($file); ?>" target="_blank">
                                                        <img src="/<?php echo htmlspecialchars($file); ?>" alt="<?php echo htmlspecialchars($file_name); ?>" style="max-width: 100px; border-radius: 4px; margin: 5px;">
                                                    </a>
                                                <?php else: ?>
                                                    <a href="/<?php echo htmlspecialchars($file); ?>" target="_blank"><?php echo htmlspecialchars($file_name); ?></a>
                                                <?php endif; ?>
                                            <?php endforeach; ?>
                                        </div>
                                    <?php endif; ?>
                                    <small><?php echo date('d M, Y H:i', strtotime($message['createdAt'])); ?></small>
                                    <?php if ($message['isRead']): ?>
                                        <small><i class='bx bx-check-double'></i> Read</small>
                                    <?php endif; ?>
                                </div>
                            <?php endforeach; ?>
                            <?php if (empty($messages)): ?>
                                <p>No messages yet.</p>
                            <?php endif; ?>
                        </div>
                        <?php if ($ticket['status'] !== 'Closed'): ?>
                            <form id="chat-form" class="chat-input" enctype="multipart/form-data">
                                <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($_SESSION['csrf_token']); ?>">
                                <input type="hidden" name="send_message" value="1">
                                <input type="text" name="message" placeholder="Type a message..." required>
                                <input type="file" name="attachment" id="attachment" style="display:none;" accept=".jpg,.jpeg,.png,.pdf,.doc,.docx,.txt" multiple>
                                <div class="input-icons">
                                    <button type="button" class="action-btn attach" title="Attach" onclick="document.getElementById('attachment').click();">
                                        <i class='bx bx-paperclip'></i>
                                    </button>
                                    <button type="button" class="action-btn emoji" title="Emoji">
                                        <i class='bx bx-smile'></i>
                                    </button>
                                    <button type="submit" class="send" title="Send">
                                        <i class='bx bx-send'></i>
                                    </button>
                                </div>
                                <div id="emoji-picker" style="display:none; position:absolute; z-index:1000;"></div>
                                <div class="file-preview" style="margin-top: 10px;"></div>
                            </form>
                        <?php endif; ?>
                    </div>

                    <div class="quick-reply">
                        <div class="quick-reply-tabs">
                            <button class="tab active" onclick="switchTab('quick-documentation-content')">Quick Documentation Links</button>
                            <button class="tab" onclick="switchTab('canned-responses-content')">Canned Responses</button>
                            <button class="tab" onclick="switchTab('quick-faqs-content')">Quick FAQs Links</button>
                        </div>
                        <div class="content quick-documentation-content" style="margin-top: 1rem;">
                            <div class="content-header">
                                <h4>Quick Documentation Links</h4>
                            </div>
                            <div class="content-body">
                                <select id="quick-reply-select" onchange="insertQuickReply(this.value)">
                                    <option value="">Select a quick reply...</option>
                                    <option value="How to reset your password: /docs/reset-password">How to reset your password?</option>
                                    <option value="How to update your profile: /docs/update-profile">How to update your profile?</option>
                                    <option value="How to change your email address: /docs/change-email">How to change your email address?</option>
                                    <option value="How to manage notifications: /docs/notifications">How to manage notifications?</option>
                                    <option value="How to view your order history: /docs/order-history">How to view your order history?</option>
                                    <option value="How to track your shipment: /docs/track-shipment">How to track your shipment?</option>
                                    <option value="How to apply a coupon code: /docs/apply-coupon">How to apply a coupon code?</option>
                                    <option value="How to request a refund: /docs/request-refund">How to request a refund?</option>
                                    <option value="How to contact support: /docs/contact-support">How to contact support?</option>
                                    <option value="How to delete your account: /docs/delete-account">How to delete your account?</option>
                                    <option value="How to change your password: /docs/change-password">How to change your password?</option>
                                    <option value="How to enable two-factor authentication: /docs/2fa">How to enable two-factor authentication?</option>
                                    <option value="How to manage saved addresses: /docs/saved-addresses">How to manage saved addresses?</option>
                                    <option value="How to subscribe/unsubscribe from newsletters: /docs/newsletters">How to subscribe/unsubscribe from newsletters?</option>
                                    <option value="How to update payment methods: /docs/payment-methods">How to update payment methods?</option>
                                </select>
                            </div>
                        </div>
                        <div class="content canned-responses-content" style="display: none; margin-top: 1rem;">
                            <div class="content-header">
                                <h4>Canned Responses</h4>
                            </div>
                            <div class="content-body">
                                <select id="canned-responses-select" onchange="insertQuickReply(this.value)">
                                    <option value="">Select a canned response...</option>
                                    <option value="Thank you for reaching out!">Thank you for reaching out!</option>
                                    <option value="We are looking into your issue and will update you soon.">We are looking into your issue and will update you soon.</option>
                                    <option value="Could you please provide more details or screenshots?">Could you please provide more details or screenshots?</option>
                                    <option value="Your request has been received and is being processed.">Your request has been received and is being processed.</option>
                                    <option value="This issue has been escalated to our technical team.">This issue has been escalated to our technical team.</option>
                                    <option value="We apologize for the inconvenience. We are working to resolve this as quickly as possible.">We apologize for the inconvenience. We are working to resolve this as quickly as possible.</option>
                                    <option value="Your ticket has been closed. If you need further assistance, please open a new ticket.">Your ticket has been closed. If you need further assistance, please open a new ticket.</option>
                                    <option value="Please try clearing your browser cache and cookies, then try again.">Please try clearing your browser cache and cookies, then try again.</option>
                                    <option value="For your security, please do not share sensitive information in this chat.">For your security, please do not share sensitive information in this chat.</option>
                                    <option value="Is there anything else I can assist you with today?">Is there anything else I can assist you with today?</option>
                                    <option value="Thank you for your patience.">Thank you for your patience.</option>
                                    <option value="We have updated your account as requested.">We have updated your account as requested.</option>
                                    <option value="Please let us know if you have any other questions.">Please let us know if you have any other questions.</option>
                                    <option value="You can track your ticket status from your dashboard.">You can track your ticket status from your dashboard.</option>
                                    <option value="If you experience this issue again, please let us know.">If you experience this issue again, please let us know.</option>
                                </select>
                            </div>
                        </div>
                        <div class="content quick-faqs-content" style="display: none; margin-top: 1rem;">
                            <div class="content-header">
                                <h4>Quick FAQs Links</h4>
                            </div>
                            <div class="content-body">
                                <select id="quick-faqs-select" onchange="insertQuickReply(this.value)">
                                    <option value="">Select a FAQ...</option>
                                    <option value="What is OfferHub? /faqs/what-is-offerhub">What is OfferHub?</option>
                                    <option value="How do I create an account? /faqs/create-account">How do I create an account?</option>
                                    <option value="How do I reset my password? /faqs/reset-password">How do I reset my password?</option>
                                    <option value="How do I place an order? /faqs/place-order">How do I place an order?</option>
                                    <option value="How can I track my order? /faqs/track-order">How can I track my order?</option>
                                    <option value="What payment methods are accepted? /faqs/payment-methods">What payment methods are accepted?</option>
                                    <option value="How do I apply a coupon code? /faqs/apply-coupon">How do I apply a coupon code?</option>
                                    <option value="How do I request a refund? /faqs/request-refund">How do I request a refund?</option>
                                    <option value="How do I contact customer support? /faqs/contact-support">How do I contact customer support?</option>
                                    <option value="How do I update my profile information? /faqs/update-profile">How do I update my profile information?</option>
                                    <option value="How do I change my email address? /faqs/change-email">How to change my email address?</option>
                                    <option value="How do I delete my account? /faqs/delete-account">How do I delete my account?</option>
                                    <option value="How do I enable two-factor authentication? /faqs/2fa">How do I enable two-factor authentication?</option>
                                    <option value="How do I manage my saved addresses? /faqs/saved-addresses">How do I manage my saved addresses?</option>
                                    <option value="How do I subscribe or unsubscribe from newsletters? /faqs/newsletters">How do I subscribe or unsubscribe from newsletters?</option>
                                    <option value="How do I update my payment methods? /faqs/update-payment-methods">How do I update my payment methods?</option>
                                    <option value="How do I view my order history? /faqs/order-history">How do I view my order history?</option>
                                    <option value="How do I report a problem with my order? /faqs/report-problem">How do I report a problem with my order?</option>
                                    <option value="How do I change my notification preferences? /faqs/notifications">How do I change my notification preferences?</option>
                                    <option value="How do I refer a friend? /faqs/refer-friend">How do I refer a friend?</option>
                                </select>
                            </div>
                        </div>
                        <div style="margin-top: 2rem;">
                            <h4>After replying</h4>
                            <label for="back_to_list">
                                <input type="checkbox" name="back_to_list" id="back_to_list">
                                Back to list
                            </label>
                            <label for="on_ticket_screen">
                                <input type="checkbox" name="on_ticket_screen" id="on_ticket_screen" checked>
                                Stay on ticket screen
                            </label>
                            <label for="to_next_ticket">
                                <input type="checkbox" name="to_next_ticket" id="to_next_ticket">
                                Go to next ticket
                            </label>
                            <label for="to_previous_ticket">
                                <input type="checkbox" name="to_previous_ticket" id="to_previous_ticket">
                                Go to previous ticket
                            </label>
                        </div>
                    </div>
                </div>
                <div class="ticket-widget">
                    <div class="widget">
                        <div class="widget-header">
                            <h4>Time Tracker</h4>
                        </div>
                        <div class="timer-tracker">
                            <div><span id="hours">00</span><p>Hours</p></div>
                            <div><span id="minutes">00</span><p>Minutes</p></div>
                            <div><span id="seconds">00</span><p>Seconds</p></div>
                        </div>
                        <button class="pause-btn <?php echo $trackingSession && $trackingSession['status'] === 'paused' ? 'paused' : ''; ?>" id="pause-timer">
                            <?php echo $trackingSession && $trackingSession['status'] === 'running' ? 'Pause' : 'Start'; ?>
                        </button>
                        <p>The current rounding level is 15 minute(s).</p>
                    </div>
                    <div class="widget">
                        <div class="widget-header">
                            <h4>Ticket Details</h4>
                        </div>
                        <form method="POST" class="ticket-details">
                            <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($_SESSION['csrf_token']); ?>">
                            <input type="hidden" name="update_ticket" value="1">
                            <div>
                                <label for="ticket_creator">Ticket Creator</label>
                                <input type="text" id="ticket_creator" name="ticket_creator" value="<?php echo htmlspecialchars($ticket['userName']); ?>" disabled>
                            </div>
                            <div>
                                <label for="ticket_staff">Ticket Staff</label>
                                <select name="ticket_staff" id="ticket_staff">
                                    <option value="0">Unassigned</option>
                                    <?php foreach ($staff as $member): ?>
                                        <option value="<?php echo $member['adminId']; ?>" <?php echo $ticket['adminId'] == $member['adminId'] ? 'selected' : ''; ?>>
                                            <?php echo htmlspecialchars($member['adminName']); ?> (<?php echo htmlspecialchars(ucfirst(str_replace('_', ' ', $member['role']))); ?>, <?php echo htmlspecialchars($member['status']); ?>)
                                        </option>
                                    <?php endforeach; ?>
                                </select>
                            </div>
                            <div>
                                <label for="current_status">Current Status</label>
                                <select name="current_status" id="current_status">
                                    <?php
                                    $statuses = ['Pending', 'Opened', 'Closed'];
                                    foreach ($statuses as $status):
                                    ?>
                                        <option value="<?php echo $status; ?>" <?php echo $ticket['status'] == $status ? 'selected' : ''; ?>>
                                            <?php echo $status; ?>
                                        </option>
                                    <?php endforeach; ?>
                                </select>
                            </div>
                            <div>
                                <label for="priority">Priority</label>
                                <select name="priority" id="priority">
                                    <?php
                                    $priorities = ['Low', 'Medium', 'High', 'Urgent'];
                                    foreach ($priorities as $priority):
                                    ?>
                                        <option value="<?php echo $priority; ?>" <?php echo ($ticket['priority'] ?? 'Medium') == $priority ? 'selected' : ''; ?>>
                                            <?php echo $priority; ?>
                                        </option>
                                    <?php endforeach; ?>
                                </select>
                            </div>
                            <div class="details-btn">
                                <button type="submit">Update Ticket</button>
                                <button type="button" onclick="closeTicket()">Close Ticket</button>
                            </div>
                        </form>
                    </div>
                </div>
            </div>
            <footer>
                <p>Copyright © 2025 OfferHub <a href="#">Privacy Policy</a> <a href="#">Terms & Conditions</a> <a href="#">Contact</a></p>
            </footer>
        </main>
    </div>
    <script>
        document.addEventListener('DOMContentLoaded', () => {
            const chatMessages = document.querySelector('.chat-messages');
            if (chatMessages) {
                chatMessages.scrollTop = chatMessages.scrollHeight;
            }

            const fileInput = document.getElementById('attachment');
            const filePreview = document.querySelector('.file-preview');
            if (fileInput && filePreview) {
                fileInput.addEventListener('change', (e) => {
                    filePreview.innerHTML = '';
                    Array.from(e.target.files).forEach(file => {
                        const div = document.createElement('div');
                        div.style.margin = '5px';
                        if (file.type.startsWith('image/')) {
                            const img = document.createElement('img');
                            img.src = URL.createObjectURL(file);
                            img.style.maxWidth = '100px';
                            img.style.borderRadius = '4px';
                            div.appendChild(img);
                        } else {
                            const p = document.createElement('p');
                            p.textContent = file.name;
                            div.appendChild(p);
                        }
                        filePreview.appendChild(div);
                    });
                });
            }

            const csrfToken = document.querySelector('meta[name="csrf-token"]').getAttribute('content');
            const adminId = parseInt(document.querySelector('meta[name="admin-id"]').getAttribute('content'));
            const ticketId = <?php echo $ticketId; ?>;
            let socket;

            function initWebSocket() {
                socket = new WebSocket('ws://localhost:8080');

                socket.onopen = () => {
                    console.log('WebSocket connected');
                    socket.send(JSON.stringify({
                        type: 'auth',
                        userId: adminId,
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

                    if (data.type === 'ticket_message') {
                        const msg = data.message;
                        if (msg.ticketId === ticketId) {
                            const isSent = msg.senderType === 'admin' && msg.senderId === adminId;
                            const files = msg.files || [];
                            let fileHtml = files.length ? `<div class="attachment">${
                                files.map(file => {
                                    const fileName = file.split('/').pop();
                                    const isImage = /\.(jpg|jpeg|png|gif)$/i.test(file);
                                    return isImage ?
                                        `<a href="/${file}" target="_blank"><img src="/${file}" alt="${fileName}" style="max-width: 100px; border-radius: 4px; margin: 5px;"></a>` :
                                        `<a href="/${file}" target="_blank">${fileName}</a>`;
                                }).join('')
                            }</div>` : '';
                            const messageHtml = `
                                <div class="message ${isSent ? 'sent' : 'received'}">
                                    <div class="sender-info">
                                        <img src="${msg.senderImage || '/assets/icons/default-' + (msg.senderType === 'admin' ? 'admin' : 'profile') + '.png'}" alt="Sender">
                                        <span>${msg.senderName}</span>
                                    </div>
                                    <p>${msg.message.replace(/\n/g, '<br>')}</p>
                                    ${fileHtml}
                                    <small>${new Date(msg.createdAt).toLocaleString()}</small>
                                    ${isSent && msg.isRead ? '<small><i class="bx bx-check-double"></i> Read</small>' : ''}
                                </div>`;
                            chatMessages.insertAdjacentHTML('beforeend', messageHtml);
                            chatMessages.scrollTop = chatMessages.scrollHeight;

                            // Mark messages as read
                            if (!isSent) {
                                fetch('', {
                                    method: 'POST',
                                    headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
                                    body: `action=mark_messages_read&ticketId=${ticketId}&csrf_token=${csrfToken}`
                                });
                            }
                        }
                        if (data.notification && data.notification.ticketId === ticketId) {
                            showNotification(data.notification);
                            const notificationList = document.querySelector('.notification-list');
                            notificationList.insertAdjacentHTML('beforeend', `
                                <div class="notification">
                                    <div class="notification-icon"><i class='bx bx-${data.notification.type === 'ticket' ? 'support' : 'bell'}'></i></div>
                                    <div class="notification-text">
                                        <h4 class="text">${data.notification.title}</h4>
                                        <p class="date">${new Date(data.notification.createdAt).toLocaleString('en-US', { month: 'short', day: 'numeric', year: 'numeric', hour: 'numeric', minute: '2-digit', hour12: true })}</p>
                                    </div>
                                </div>`);
                            const unreadButton = document.querySelector('.notification-nav-buttons button:nth-child(2)');
                            const unreadCount = parseInt(unreadButton.textContent.match(/\d+/)[0]) + 1;
                            unreadButton.textContent = `Unread(${unreadCount})`;
                        }
                    } else if (data.type === 'ticket_update') {
                        const statusSpan = document.querySelector('.chat-header .status');
                        const prioritySpan = document.querySelector('.chat-header .priority');
                        statusSpan.innerHTML = `<span></span>${data.ticket.status}`;
                        statusSpan.className = `status ${data.ticket.status.toLowerCase()}`;
                        prioritySpan.innerHTML = `<span></span>${data.ticket.priority}`;
                        prioritySpan.className = `priority ${data.ticket.priority.toLowerCase()}`;
                        document.querySelector('#current_status').value = data.ticket.status;
                        document.querySelector('#priority').value = data.ticket.priority;
                        if (data.ticket.status === 'Closed') {
                            const chatInput = document.querySelector('.chat-input');
                            if (chatInput) chatInput.remove();
                        }
                    }
                };

                socket.onclose = () => {
                    console.log('WebSocket disconnected. Reconnecting...');
                    setTimeout(initWebSocket, 5000);
                };

                socket.onerror = (error) => {
                    console.error('WebSocket error:', error);
                };
            }

            function showNotification(notification) {
                const notificationContainer = document.createElement('div');
                notificationContainer.className = 'notification';
                notificationContainer.style.cssText = 'position: fixed; top: 10px; right: 10px; padding: 10px; background: #fff; border: 1px solid #ccc; z-index: 1000;';
                notificationContainer.innerHTML = `
                    <img src="${notification.icon}" alt="icon" style="width: 30px; height: 30px; margin-right: 10px;">
                    <div>
                        <h4>${notification.title}</h4>
                        <p>${notification.message}</p>
                        <a href="${notification.link}">View</a>
                    </div>`;
                document.body.appendChild(notificationContainer);
                setTimeout(() => notificationContainer.remove(), 5000);
            }

            function sendTicketMessage(message, files, postActions) {
                if (socket && socket.readyState === WebSocket.OPEN) {
                    console.log('Sending WebSocket message:', { ticketId, message, files, senderId: adminId, senderType: 'admin' });
                    socket.send(JSON.stringify({
                        type: 'ticket_message',
                        ticketId: ticketId,
                        message: message,
                        files: files,
                        senderId: adminId,
                        senderType: 'admin'
                    }));
                    handlePostReplyActions(postActions);
                } else {
                    console.error('WebSocket not connected, using fallback');
                    sendTicketMessageFallback(message, files, postActions);
                }
            }

            function sendTicketMessageFallback(message, files, postActions) {
                const formData = new FormData();
                formData.append('csrf_token', csrfToken);
                formData.append('send_message', '1');
                formData.append('message', message);
                files.forEach((file, index) => {
                    formData.append(`files[${index}]`, file);
                });
                formData.append('ticketId', ticketId);
                formData.append('adminId', adminId);
                formData.append('isAdmin', '1');
                if (postActions.back_to_list) formData.append('back_to_list', '1');
                if (postActions.to_next_ticket) formData.append('to_next_ticket', '1');
                if (postActions.to_previous_ticket) formData.append('to_previous_ticket', '1');

                fetch('../functions/send_admin_message.php', {
                    method: 'POST',
                    body: formData
                })
                .then(response => response.json())
                .then(data => {
                    if (data.success) {
                        const msg = data.message;
                        const isSent = msg.senderType === 'admin' && msg.senderId === adminId;
                        const files = msg.files || [];
                        let fileHtml = files.length ? `<div class="attachment">${
                            files.map(file => {
                                const fileName = file.split('/').pop();
                                const isImage = /\.(jpg|jpeg|png|gif)$/i.test(file);
                                return isImage ?
                                    `<a href="/${file}" target="_blank"><img src="/${file}" alt="${fileName}" style="max-width: 100px; border-radius: 4px; margin: 5px;"></a>` :
                                    `<a href="/${file}" target="_blank">${fileName}</a>`;
                            }).join('')
                        }</div>` : '';
                        const messageHtml = `
                            <div class="message ${isSent ? 'sent' : 'received'}">
                                <div class="sender-info">
                                    <img src="${msg.senderImage || '/assets/icons/default-' + (msg.senderType === 'admin' ? 'admin' : 'profile') + '.png'}" alt="Sender">
                                    <span>${msg.senderName}</span>
                                </div>
                                <p>${msg.message.replace(/\n/g, '<br>')}</p>
                                ${fileHtml}
                                <small>${new Date(msg.createdAt).toLocaleString()}</small>
                                ${isSent && msg.isRead ? '<small><i class="bx bx-check-double"></i> Read</small>' : ''}
                            </div>`;
                        chatMessages.insertAdjacentHTML('beforeend', messageHtml);
                        chatMessages.scrollTop = chatMessages.scrollHeight;
                        if (data.redirect) {
                            window.location.href = data.redirect;
                        }
                    } else {
                        showAlert('error', 'Error', data.error || 'Failed to send message');
                    }
                })
                .catch(error => {
                    console.error('Fallback error:', error);
                    showAlert('error', 'Error', 'Failed to send message');
                });
            }

            function handlePostReplyActions(postActions) {
                if (postActions.back_to_list) {
                    window.location.href = 'ticket.php';
                } else if (postActions.to_next_ticket || postActions.to_previous_ticket) {
                    const direction = postActions.to_next_ticket ? '>' : '<';
                    fetch(`../functions/get_next_ticket.php?ticketId=${ticketId}&direction=${direction}&csrf_token=${csrfToken}`)
                        .then(response => response.json())
                        .then(data => {
                            if (data.success && data.ticketId) {
                                window.location.href = `ticket_chat.php?ticketId=${data.ticketId}`;
                            } else {
                                showAlert('info', 'No More Tickets', `No ${postActions.to_next_ticket ? 'next' : 'previous'} ticket available.`);
                            }
                        });
                }
            }

            // Handle form submission
            document.getElementById('chat-form').addEventListener('submit', async (e) => {
                e.preventDefault();
                const messageInput = document.querySelector('.chat-input input[name="message"]');
                const fileInput = document.getElementById('attachment');
                const message = messageInput.value.trim();
                const files = fileInput.files;
                const postActions = {
                    back_to_list: document.getElementById('back_to_list').checked,
                    on_ticket_screen: document.getElementById('on_ticket_screen').checked,
                    to_next_ticket: document.getElementById('to_next_ticket').checked,
                    to_previous_ticket: document.getElementById('to_previous_ticket').checked
                };

                if (!message && files.length === 0) {
                    showAlert('error', 'Error', 'Message or file attachment is required.');
                    return;
                }

                let uploadedFiles = [];
                if (files.length > 0) {
                    const formData = new FormData();
                    Array.from(files).forEach(file => formData.append('files[]', file));
                    formData.append('csrf_token', csrfToken);
                    formData.append('ticketId', ticketId);

                    try {
                        const response = await fetch('../functions/upload_files.php', {
                            method: 'POST',
                            body: formData
                        });
                        const data = await response.json();
                        if (data.success) {
                            uploadedFiles = data.files;
                        } else {
                            showAlert('error', 'Error', data.error || 'Failed to upload files');
                            return;
                        }
                    } catch (error) {
                        console.error('File upload error:', error);
                        showAlert('error', 'Error', 'Failed to upload files');
                        return;
                    }
                }

                sendTicketMessage(message, uploadedFiles, postActions);
                messageInput.value = '';
                fileInput.value = '';
                filePreview.innerHTML = '';
            });

            // Switch between tabs in the quick reply section
            function switchTab(tabClass) {
                document.querySelectorAll('.content').forEach(content => {
                    content.style.display = 'none';
                });
                document.querySelector(`.${tabClass}`).style.display = 'block';
                document.querySelectorAll('.quick-reply-tabs .tab').forEach(tab => {
                    tab.classList.remove('active');
                });
                document.querySelector(`.tab[onclick="switchTab('${tabClass}')"]`).classList.add('active');
            }

            // Insert quick reply into the chat input
            function insertQuickReply(value) {
                if (value) {
                    document.querySelector('.chat-input input[name="message"]').value = value;
                }
            }

            // Time Tracker functionality
            function updateTimerDisplay(data) {
                document.getElementById('hours').textContent = data.hours;
                document.getElementById('minutes').textContent = data.minutes;
                document.getElementById('seconds').textContent = data.seconds;
                const button = document.getElementById('pause-timer');
                button.textContent = data.status === 'running' ? 'Pause' : 'Start';
                button.classList.toggle('paused', data.status === 'paused');
            }

            function fetchTimer() {
                fetch('', {
                    method: 'POST',
                    headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
                    body: 'action=get_timer&csrf_token=<?php echo htmlspecialchars($_SESSION['csrf_token']); ?>'
                })
                .then(response => response.json())
                .then(data => {
                    if (data.success) {
                        updateTimerDisplay(data);
                    }
                })
                .catch(error => console.error('Error fetching timer:', error));
            }

            document.getElementById('pause-timer').addEventListener('click', () => {
                const action = document.getElementById('pause-timer').textContent === 'Start' ? 'start_timer' : 'pause_timer';
                fetch('', {
                    method: 'POST',
                    headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
                    body: `action=${action}&csrf_token=<?php echo htmlspecialchars($_SESSION['csrf_token']); ?>`
                })
                .then(response => response.json())
                .then(data => {
                    if (data.success) {
                        fetchTimer();
                    } else {
                        showAlert('error', 'Error', data.error);
                    }
                })
                .catch(error => console.error('Error:', error));
            });

            setInterval(fetchTimer, 1000);
            fetchTimer();

            window.addEventListener('beforeunload', () => {
                if (document.getElementById('pause-timer').textContent === 'Pause') {
                    fetch('', {
                        method: 'POST',
                        headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
                        body: 'action=pause_timer&csrf_token=<?php echo htmlspecialchars($_SESSION['csrf_token']); ?>',
                        keepalive: true
                    });
                }
            });

            function closeTicket() {
                if (!confirm('Are you sure you want to close this ticket?')) return;
                const form = document.createElement('form');
                form.method = 'POST';
                form.action = '';
                const csrf = document.createElement('input');
                csrf.type = 'hidden';
                csrf.name = 'csrf_token';
                csrf.value = '<?php echo htmlspecialchars($_SESSION['csrf_token']); ?>';
                const action = document.createElement('input');
                action.type = 'hidden';
                action.name = 'update_ticket';
                action.value = '1';
                const status = document.createElement('input');
                status.type = 'hidden';
                status.name = 'current_status';
                status.value = 'Closed';
                const staff = document.createElement('input');
                staff.type = 'hidden';
                staff.name = 'ticket_staff';
                staff.value = '<?php echo $ticket['adminId'] ?: 0; ?>';
                const priority = document.createElement('input');
                priority.type = 'hidden';
                priority.name = 'priority';
                priority.value = '<?php echo htmlspecialchars($ticket['priority'] ?? 'Medium'); ?>';
                form.appendChild(csrf);
                form.appendChild(action);
                form.appendChild(status);
                form.appendChild(staff);
                form.appendChild(priority);
                document.body.appendChild(form);
                form.submit();
            }

            // Emoji picker
            const picker = new EmojiButton({
                position: 'top-end',
                zIndex: 2000,
                autoHide: false,
                showPreview: false,
                showSearch: true,
                showRecents: true,
                theme: 'auto'
            });

            const trigger = document.querySelector('.action-btn.emoji');
            const input = document.querySelector('.chat-input input[name="message"]');
            trigger.addEventListener('click', (e) => {
                e.preventDefault();
                picker.togglePicker(trigger);
            });
            picker.on('emoji', emoji => {
                input.value += emoji;
                input.focus();
            });

            // Notification modal
            function openNotificationModal() {
                document.getElementById('modal').style.display = 'flex';
            }

            function closeNotificationModal() {
                document.getElementById('modal').style.display = 'none';
            }

            function markAllAsRead() {
                fetch('', {
                    method: 'POST',
                    headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
                    body: 'action=mark_all_read&csrf_token=<?php echo htmlspecialchars($_SESSION['csrf_token']); ?>'
                })
                .then(response => response.json())
                .then(data => {
                    if (data.success) {
                        document.querySelectorAll('.notification').forEach(n => n.classList.add('is-read'));
                        document.querySelector('.notification-nav-buttons button:nth-child(2)').textContent = 'Unread(0)';
                    }
                });
            }

            // Handle checkbox exclusivity
            document.querySelectorAll('.quick-reply input[type="checkbox"]').forEach(checkbox => {
                checkbox.addEventListener('change', function() {
                    if (this.checked) {
                        document.querySelectorAll('.quick-reply input[type="checkbox"]').forEach(cb => {
                            if (cb !== this) cb.checked = false;
                        });
                    }
                });
            });

            function showAlert(type, title, message) {
                const alertContainer = document.createElement('div');
                alertContainer.className = `alert alert-${type}`;
                alertContainer.innerHTML = `<strong>${title}</strong>: ${message}`;
                document.body.prepend(alertContainer);
                setTimeout(() => alertContainer.remove(), 5000);
            }

            initWebSocket();
        });
    </script>
</body>
</html>