<?php
session_start();
require_once __DIR__ . '/../../config/config.php';
require_once __DIR__ . '/../../functions/notification_helper.php';
require_once __DIR__ . '/../../functions/activity_logger.php';
require_once __DIR__ . '/../../functions/trigger_notifications.php';

// Check if user is logged in
if (!isset($_SESSION['user_id'])) {
    setAlert('error', 'Error', 'You must be logged in to view notifications.');
    header('Location: ../../index.php');
    exit;
}

// Generate CSRF token
if (!isset($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}

// Fetch user data
$user_id = (int)$_SESSION['user_id'];
$query = "SELECT doNotDisturb, userName, userImage FROM users WHERE userId = ?";
$stmt = mysqli_prepare($conn, $query);
mysqli_stmt_bind_param($stmt, 'i', $user_id);
mysqli_stmt_execute($stmt);
$result = mysqli_stmt_get_result($stmt);
if (!$result) {
    setAlert('error', 'Error', 'Failed to fetch user data');
    error_log("Failed to fetch user data: " . mysqli_error($conn));
    header('Location: ../../index.php');
    exit;
}
$user = mysqli_fetch_assoc($result);
mysqli_stmt_close($stmt);

// Handle mark notification as read
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['mark_notification_read']) && $_POST['csrf_token'] === $_SESSION['csrf_token']) {
    $notificationId = (int)$_POST['notification_id'];
    $query = "UPDATE notifications SET isRead = 1 WHERE notificationId = ? AND userId = ?";
    $stmt = mysqli_prepare($conn, $query);
    mysqli_stmt_bind_param($stmt, 'ii', $notificationId, $user_id);
    $success = mysqli_stmt_execute($stmt);
    mysqli_stmt_close($stmt);
    header('Content-Type: application/json');
    echo json_encode(['success' => $success]);
    exit;
}

// Handle Do Not Disturb toggle
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['toggle_dnd']) && $_POST['csrf_token'] === $_SESSION['csrf_token']) {
    $doNotDisturb = $user['doNotDisturb'] ? 0 : 1;
    $query = "UPDATE users SET doNotDisturb = ? WHERE userId = ?";
    $stmt = mysqli_prepare($conn, $query);
    mysqli_stmt_bind_param($stmt, 'ii', $doNotDisturb, $user_id);
    $success = mysqli_stmt_execute($stmt);
    mysqli_stmt_close($stmt);
    if ($success) {
        setAlert('success', 'Success', 'Do Not Disturb setting updated');
        logActivity($conn, 'toggle_dnd', ['doNotDisturb' => $doNotDisturb], $user_id);
    } else {
        setAlert('error', 'Error', 'Failed to update Do Not Disturb setting');
        error_log("Failed to update DND: " . mysqli_error($conn));
    }
    header("Location: notification.php?filter=" . urlencode($_GET['filter'] ?? 'all'));
    exit;
}

// Handle mark all as read
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['mark_all_read']) && $_POST['csrf_token'] === $_SESSION['csrf_token']) {
    $query = "UPDATE notifications SET isRead = 1 WHERE userId = ? AND isRead = 0";
    $stmt = mysqli_prepare($conn, $query);
    mysqli_stmt_bind_param($stmt, 'i', $user_id);
    $success = mysqli_stmt_execute($stmt);
    mysqli_stmt_close($stmt);
    if ($success) {
        setAlert('success', 'Success', 'All notifications marked as read');
        logActivity($conn, 'mark_all_read', [], $user_id);
    } else {
        setAlert('error', 'Error', 'Failed to mark all notifications as read');
        error_log("Failed to mark all as read: " . mysqli_error($conn));
    }
    header("Location: notification.php?filter=" . urlencode($_GET['filter'] ?? 'all'));
    exit;
}

// Handle delete notification
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['delete_notification']) && $_POST['csrf_token'] === $_SESSION['csrf_token']) {
    $notificationId = (int)$_POST['notification_id'];
    $query = "DELETE FROM notifications WHERE notificationId = ? AND userId = ?";
    $stmt = mysqli_prepare($conn, $query);
    mysqli_stmt_bind_param($stmt, 'ii', $notificationId, $user_id);
    $success = mysqli_stmt_execute($stmt);
    mysqli_stmt_close($stmt);
    if ($success) {
        setAlert('success', 'Success', 'Notification deleted');
        logActivity($conn, 'delete_notification', ['notification_id' => $notificationId], $user_id);
    } else {
        setAlert('error', 'Error', 'Failed to delete notification');
        error_log("Failed to delete notification: " . mysqli_error($conn));
    }
    header("Location: notification.php?filter=" . urlencode($_GET['filter'] ?? 'all'));
    exit;
}

// Fetch notifications
$filter = isset($_GET['filter']) ? $_GET['filter'] : 'all';
$whereClause = "WHERE userId = ?";
$params = [$user_id];
$types = 'i';
if ($filter === 'unread') {
    $whereClause .= " AND isRead = 0";
} elseif ($filter === 'read') {
    $whereClause .= " AND isRead = 1";
} elseif ($filter === 'orders') {
    $whereClause .= " AND type = 'order'";
} elseif ($filter === 'chats') {
    $whereClause .= " AND type = 'chat'";
} elseif ($filter === 'announcement') {
    $whereClause .= " AND type = 'announcement'";
}

$query = "SELECT notificationId, title, message, type, link, icon, isRead, createdAt, ticketId FROM notifications $whereClause ORDER BY createdAt DESC";
$stmt = mysqli_prepare($conn, $query);
mysqli_stmt_bind_param($stmt, $types, ...$params);
mysqli_stmt_execute($stmt);
$result = mysqli_stmt_get_result($stmt);
if (!$result) {
    error_log("Failed to fetch notifications: " . mysqli_error($conn));
    setAlert('error', 'Error', 'Failed to fetch notifications');
}
$notifications = mysqli_fetch_all($result, MYSQLI_ASSOC);
mysqli_stmt_close($stmt);

// Separate latest and oldest notifications
$latestNotifications = [];
$oldestNotifications = [];
$notificationThresholdHours = 12;
$now = new DateTime();
foreach ($notifications as $notification) {
    $createdAt = new DateTime($notification['createdAt']);
    $interval = $now->diff($createdAt);
    if ($interval->h < $notificationThresholdHours && $filter !== 'read') {
        $latestNotifications[] = $notification;
    } else {
        $oldestNotifications[] = $notification;
    }
}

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
    return 'Just Now';
}

// Function to get link text for user notifications
function getLinkText($type) {
    switch ($type) {
        case 'announcement':
        case 'flash_sale':
            return 'Shop Now';
        case 'nearby_deal':
            return 'See Location';
        case 'order':
            return 'View Order';
        case 'chat':
            return 'View Chat';
        default:
            return 'View';
    }
}
?>

<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="csrf-token" content="<?php echo htmlspecialchars($_SESSION['csrf_token']); ?>">
    <meta name="user-id" content="<?php echo $user_id; ?>">
    <title>Notifications - OfferHub</title>
    <link rel="stylesheet" href="../../public/assets/css/style.css">
    <link rel="stylesheet" href="../../public/assets/css/notification.css">
    <link href="https://unpkg.com/boxicons@2.1.2/css/boxicons.min.css" rel='stylesheet'>
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.0.0/css/all.min.css">
</head>
<body>
    <?php require __DIR__ . '../../components/header.php'; ?>
    <?php require __DIR__ . '/../../functions/alert.php'; ?>

    <div class="container">
        <div class="container-header">
            <div class="breadcrumb">
                <a href="../../index.php">Home</a> > <span>Notifications</span>
            </div>
            <div class="container-title">
                <h2>Notifications</h2>
                <div class="disable-notifs">
                    <p>Do Not Disturb</p>
                    <form method="POST" style="display: inline;">
                        <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($_SESSION['csrf_token']); ?>">
                        <input type="hidden" name="toggle_dnd" value="1">
                        <label class="toggle-switch">
                            <input type="checkbox" name="doNotDisturb" <?php echo !empty($user['doNotDisturb']) ? 'checked' : ''; ?> onchange="this.form.submit()">
                            <span class="slider"></span>
                        </label>
                    </form>
                </div>
            </div>
            <div class="filters">
                <div class="filter-buttons">
                    <button class="filter <?php echo $filter === 'all' ? 'active' : ''; ?>" onclick="window.location.href='notification.php?filter=all'"><span class="filled-filter"></span> All</button>
                    <button class="filter <?php echo $filter === 'unread' ? 'active' : ''; ?>" onclick="window.location.href='notification.php?filter=unread'"><span class="filled-filter"></span> Unread</button>
                    <button class="filter <?php echo $filter === 'read' ? 'active' : ''; ?>" onclick="window.location.href='notification.php?filter=read'"><span class="empty-filter"></span> Read</button>
                    <button class="filter <?php echo $filter === 'orders' ? 'active' : ''; ?>" onclick="window.location.href='notification.php?filter=orders'"><span class="empty-filter"></span> Orders</button>
                    <button class="filter <?php echo $filter === 'chats' ? 'active' : ''; ?>" onclick="window.location.href='notification.php?filter=chats'"><span class="empty-filter"></span> Chats</button>
                    <button class="filter <?php echo $filter === 'announcement' ? 'active' : ''; ?>" onclick="window.location.href='notification.php?filter=announcement'"><span class="empty-filter"></span> Announcement</button>
                </div>
                <div class="mark-notification">
                    <form method="POST" style="display: inline;">
                        <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($_SESSION['csrf_token']); ?>">
                        <button type="submit" name="mark_all_read" class="mark-read">Mark all as read</button>
                    </form>
                </div>
            </div>
        </div>

        <div class="notification-container">
            <div class="latest-notification">
                <h4>Latest</h4>
                <div id="latest-notifications">
                    <?php if (empty($latestNotifications)): ?>
                        <p>No recent notifications.</p>
                    <?php else: ?>
                        <?php foreach ($latestNotifications as $notification): ?>
                            <div class="notification-item" data-notification-id="<?php echo $notification['notificationId']; ?>">
                                <div class="notification-info">
                                    <div class="notification-icon">
                                        <span class="unread-identify <?php echo $notification['isRead'] ? 'read' : ''; ?>"></span>
                                        <span class="icon-img"><img src="<?php echo htmlspecialchars($notification['icon'] ? '../../' . $notification['icon'] : '../../public/assets/images/brands/default-icon.png'); ?>" alt="Notification Icon"></span>
                                    </div>
                                    <div class="notification-text">
                                        <span class="title"><?php echo htmlspecialchars($notification['title']); ?></span>
                                        <p><?php echo htmlspecialchars($notification['message']); ?></p>
                                    </div>
                                </div>
                                <div class="notification-timer">
                                    <p class="time"><?php echo formatTimeDifference($notification['createdAt']); ?></p>
                                </div>
                                <div class="view-notification">
                                    <?php
                                    $link = htmlspecialchars($notification['link']);
                                    if ($notification['type'] === 'chat' && $notification['ticketId']) {
                                        $ticketId = (int)$notification['ticketId'];
                                        $checkQuery = "SELECT ticketId FROM tickets WHERE ticketId = ? AND userId = ? AND archived = 0";
                                        $stmt = mysqli_prepare($conn, $checkQuery);
                                        mysqli_stmt_bind_param($stmt, 'ii', $ticketId, $user_id);
                                        mysqli_stmt_execute($stmt);
                                        $result = mysqli_stmt_get_result($stmt);
                                        $ticketExists = mysqli_fetch_assoc($result) !== null;
                                        mysqli_stmt_close($stmt);
                                        if ($ticketExists) {
                                            echo "<a href=\"$link\" data-notification-id=\"{$notification['notificationId']}\">" . getLinkText($notification['type']) . "</a>";
                                        } else {
                                            echo "<span class=\"disabled-link\">Ticket Closed</span>";
                                        }
                                    } else {
                                        echo "<a href=\"$link\" data-notification-id=\"{$notification['notificationId']}\">" . getLinkText($notification['type']) . "</a>";
                                    }
                                    ?>
                                </div>
                                <div class="delete-notification">
                                    <form method="POST" style="display: inline;">
                                        <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($_SESSION['csrf_token']); ?>">
                                        <input type="hidden" name="notification_id" value="<?php echo $notification['notificationId']; ?>">
                                        <button type="submit" name="delete_notification" class="btn btn-delete">
                                            <i class='bx bx-trash'></i>
                                        </button>
                                    </form>
                                </div>
                            </div>
                        <?php endforeach; ?>
                    <?php endif; ?>
                </div>
            </div>
            <div class="oldest-notification">
                <h4>Oldest</h4>
                <div id="oldest-notifications">
                    <?php if (empty($oldestNotifications)): ?>
                        <p>No older notifications.</p>
                    <?php else: ?>
                        <?php foreach ($oldestNotifications as $notification): ?>
                            <div class="notification-item" data-notification-id="<?php echo $notification['notificationId']; ?>">
                                <div class="notification-info">
                                    <div class="notification-icon">
                                        <span class="unread-identify <?php echo $notification['isRead'] ? 'read' : ''; ?>"></span>
                                        <span class="icon-img"><img src="<?php echo htmlspecialchars($notification['icon'] ? '../../' . $notification['icon'] : '../../public/assets/images/brands/default-icon.png'); ?>" alt="Notification Icon"></span>
                                    </div>
                                    <div class="notification-text">
                                        <span class="title"><?php echo htmlspecialchars($notification['title']); ?></span>
                                        <p><?php echo htmlspecialchars($notification['message']); ?></p>
                                    </div>
                                </div>
                                <div class="notification-timer">
                                    <p class="time"><?php echo formatTimeDifference($notification['createdAt']); ?></p>
                                </div>
                                <div class="view-notification">
                                    <?php
                                    $link = htmlspecialchars($notification['link']);
                                    if ($notification['type'] === 'chat' && $notification['ticketId']) {
                                        $ticketId = (int)$notification['ticketId'];
                                        $checkQuery = "SELECT ticketId FROM tickets WHERE ticketId = ? AND userId = ? AND archived = 0";
                                        $stmt = mysqli_prepare($conn, $checkQuery);
                                        mysqli_stmt_bind_param($stmt, 'ii', $ticketId, $user_id);
                                        mysqli_stmt_execute($stmt);
                                        $result = mysqli_stmt_get_result($stmt);
                                        $ticketExists = mysqli_fetch_assoc($result) !== null;
                                        mysqli_stmt_close($stmt);
                                        if ($ticketExists) {
                                            echo "<a href=\"$link\" data-notification-id=\"{$notification['notificationId']}\">" . getLinkText($notification['type']) . "</a>";
                                        } else {
                                            echo "<span class=\"disabled-link\">Ticket Closed</span>";
                                        }
                                    } else {
                                        echo "<a href=\"$link\" data-notification-id=\"{$notification['notificationId']}\">" . getLinkText($notification['type']) . "</a>";
                                    }
                                    ?>
                                </div>
                                <div class="delete-notification">
                                    <form method="POST" style="display: inline;">
                                        <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($_SESSION['csrf_token']); ?>">
                                        <input type="hidden" name="notification_id" value="<?php echo $notification['notificationId']; ?>">
                                        <button type="submit" name="delete_notification" class="btn btn-delete">
                                            <i class='bx bx-trash'></i>
                                        </button>
                                    </form>
                                </div>
                            </div>
                        <?php endforeach; ?>
                    <?php endif; ?>
                </div>
            </div>
        </div>
    </div>

    <?php require __DIR__ . '../../components/footer.php'; ?>
    <script>
        document.addEventListener('DOMContentLoaded', () => {
            const userId = parseInt(document.querySelector('meta[name="user-id"]').getAttribute('content'));
            const csrfToken = document.querySelector('meta[name="csrf-token"]').getAttribute('content');
            const notificationThresholdHours = <?php echo $notificationThresholdHours; ?>;
            const filter = '<?php echo $filter; ?>';
            let socket;

            // WebSocket initialization
            function initWebSocket() {
                socket = new WebSocket('ws://localhost:8080');

                socket.onopen = () => {
                    console.log('WebSocket connected');
                    socket.send(JSON.stringify({
                        type: 'auth',
                        userId: userId,
                        isAdmin: false,
                        csrfToken: csrfToken
                    }));
                };

                socket.onmessage = (event) => {
                    const data = JSON.parse(event.data);
                    if (!data.success) {
                        console.error('WebSocket error:', data.error);
                        return;
                    }

                    if (data.type === 'notification') {
                        const notification = data.notification;
                        // Skip if DND is enabled
                        if (<?php echo $user['doNotDisturb'] ? 'true' : 'false'; ?>) {
                            return;
                        }
                        // Skip if notification already exists
                        if (document.querySelector(`.notification-item[data-notification-id="${notification.notificationId}"]`)) {
                            return;
                        }
                        // Apply client-side filtering
                        if (filter !== 'all') {
                            if (filter === 'unread' && notification.isRead) return;
                            if (filter === 'read' && !notification.isRead) return;
                            if (filter === 'orders' && notification.type !== 'order') return;
                            if (filter === 'chats' && notification.type !== 'chat') return;
                            if (filter === 'announcement' && notification.type !== 'announcement') return;
                        }
                        // Determine if notification is latest or oldest
                        const now = new Date();
                        const createdAt = new Date(notification.createdAt);
                        const diffHr = (now - createdAt) / (1000 * 60 * 60);
                        const isLatest = diffHr < notificationThresholdHours && filter !== 'read';
                        const container = isLatest ? document.getElementById('latest-notifications') : document.getElementById('oldest-notifications');
                        // Check ticket existence for chat notifications
                        let ticketExists = true;
                        if (notification.type === 'chat' && notification.ticketId) {
                            fetch(`../../functions/check_ticket.php?ticketId=${notification.ticketId}&csrf_token=${encodeURIComponent(csrfToken)}`)
                                .then(response => response.json())
                                .then(data => {
                                    ticketExists = data.success && data.exists;
                                    appendNotification(notification, isLatest, ticketExists, container);
                                    attachMarkAsReadListeners();
                                })
                                .catch(error => {
                                    console.error('Error checking ticket:', error);
                                    appendNotification(notification, isLatest, false, container);
                                    attachMarkAsReadListeners();
                                });
                        } else {
                            appendNotification(notification, isLatest, true, container);
                            attachMarkAsReadListeners();
                        }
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

            // Append notification to the DOM
            function appendNotification(notification, isLatest, ticketExists, container) {
                const notificationHtml = `
                    <div class="notification-item" data-notification-id="${notification.notificationId}">
                        <div class="notification-info">
                            <div class="notification-icon">
                                <span class="unread-identify ${notification.isRead ? 'read' : ''}"></span>
                                <span class="icon-img"><img src="${notification.icon ? '../../' + notification.icon : '../../public/assets/images/brands/default-icon.png'}" alt="Notification Icon"></span>
                            </div>
                            <div class="notification-text">
                                <span class="title">${notification.title}</span>
                                <p>${notification.message}</p>
                            </div>
                        </div>
                        <div class="notification-timer">
                            <p class="time">${formatTimeDifference(notification.createdAt)}</p>
                        </div>
                        <div class="view-notification">
                            ${ticketExists ? 
                                `<a href="${notification.link}" data-notification-id="${notification.notificationId}">${getLinkText(notification.type)}</a>` : 
                                `<span class="disabled-link">Ticket Closed</span>`}
                        </div>
                        <div class="delete-notification">
                            <form method="POST" style="display: inline;">
                                <input type="hidden" name="csrf_token" value="${csrfToken}">
                                <input type="hidden" name="notification_id" value="${notification.notificationId}">
                                <button type="submit" name="delete_notification" class="btn btn-delete">
                                    <i class='bx bx-trash'></i>
                                </button>
                            </form>
                        </div>
                    </div>`;
                container.insertAdjacentHTML('afterbegin', notificationHtml);
                // Remove "No notifications" message if present
                const noNotifs = container.querySelector('p');
                if (noNotifs && noNotifs.textContent.includes('No')) {
                    noNotifs.remove();
                }
                // Show popup notification
                showPopupNotification(notification);
            }

            // Show popup notification
            function showPopupNotification(notification) {
                const popup = document.createElement('div');
                popup.className = 'notification-popup';
                popup.style.cssText = 'position: fixed; top: 10px; right: 10px; padding: 10px; background: #fff; border: 1px solid #ccc; z-index: 1000;';
                popup.innerHTML = `
                    <img src="${notification.icon ? '../../' + notification.icon : '../../public/assets/images/brands/default-icon.png'}" alt="icon" style="width: 30px; height: 30px; margin-right: 10px;">
                    <div>
                        <h4>${notification.title}</h4>
                        <p>${notification.message}</p>
                        <a href="${notification.link}">${getLinkText(notification.type)}</a>
                    </div>`;
                document.body.appendChild(popup);
                setTimeout(() => popup.remove(), 5000);
            }

            // Fallback polling mechanism
            let lastUpdate = '<?php echo date('Y-m-d H:i:s'); ?>';
            let retryCount = 0;
            const maxRetries = 3;

            function startFallbackPolling() {
                let url = `../../functions/check_updates.php?userId=${userId}&lastUpdate=${encodeURIComponent(lastUpdate)}&context=notifications&csrf_token=${encodeURIComponent(csrfToken)}`;
                if (filter !== 'all') {
                    url += `&filter=${encodeURIComponent(filter)}`;
                }
                fetch(url)
                    .then(response => {
                        if (!response.ok) throw new Error(`HTTP error: ${response.status}`);
                        return response.json();
                    })
                    .then(data => {
                        retryCount = 0;
                        if (data.success && data.notifications && data.notifications.length > 0) {
                            const latestContainer = document.getElementById('latest-notifications');
                            const oldestContainer = document.getElementById('oldest-notifications');
                            data.notifications.forEach(notification => {
                                if (document.querySelector(`.notification-item[data-notification-id="${notification.notificationId}"]`)) {
                                    return;
                                }
                                if (filter !== 'all') {
                                    if (filter === 'unread' && notification.isRead) return;
                                    if (filter === 'read' && !notification.isRead) return;
                                    if (filter === 'orders' && notification.type !== 'order') return;
                                    if (filter === 'chats' && notification.type !== 'chat') return;
                                    if (filter === 'announcement' && notification.type !== 'announcement') return;
                                }
                                const now = new Date();
                                const createdAt = new Date(notification.createdAt);
                                const diffHr = (now - createdAt) / (1000 * 60 * 60);
                                const isLatest = diffHr < notificationThresholdHours && filter !== 'read';
                                const container = isLatest ? latestContainer : oldestContainer;
                                const ticketExists = notification.type === 'chat' && notification.ticketId ? 
                                    (data.ticketExists && data.ticketExists[notification.notificationId] ? true : false) : true;
                                appendNotification(notification, isLatest, ticketExists, container);
                            });
                            if (data.notifications.length > 0) {
                                const noLatest = latestContainer.querySelector('p');
                                if (noLatest && noLatest.textContent.includes('No recent notifications')) {
                                    noLatest.remove();
                                }
                                const noOldest = oldestContainer.querySelector('p');
                                if (noOldest && noOldest.textContent.includes('No older notifications')) {
                                    noOldest.remove();
                                }
                            }
                            attachMarkAsReadListeners();
                        }
                        lastUpdate = data.lastUpdate;
                        setTimeout(startFallbackPolling, 5000);
                    })
                    .catch(error => {
                        console.error('Fallback polling error:', error);
                        if (retryCount < maxRetries) {
                            retryCount++;
                            setTimeout(startFallbackPolling, 5000 * retryCount);
                        } else {
                            showAlert('error', 'Error', 'Failed to fetch notifications. Please refresh the page.');
                        }
                    });
            }

            // Mark notification as read on click
            function attachMarkAsReadListeners() {
                document.querySelectorAll('.view-notification a').forEach(link => {
                    link.removeEventListener('click', markAsReadHandler); // Prevent duplicate listeners
                    link.addEventListener('click', markAsReadHandler);
                });
            }

            function markAsReadHandler(e) {
                const notificationId = this.getAttribute('data-notification-id');
                fetch('', {
                    method: 'POST',
                    headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
                    body: `mark_notification_read=1&notification_id=${notificationId}&csrf_token=${encodeURIComponent(csrfToken)}`
                })
                .then(response => response.json())
                .then(data => {
                    if (data.success) {
                        const unreadIndicator = this.closest('.notification-item').querySelector('.unread-identify');
                        unreadIndicator.classList.add('read');
                    } else {
                        showAlert('error', 'Error', 'Failed to mark notification as read');
                    }
                })
                .catch(error => {
                    console.error('Error marking notification as read:', error);
                    showAlert('error', 'Error', 'Failed to mark notification as read');
                });
            }

            function formatTimeDifference(createdAt) {
                const now = new Date();
                const created = new Date(createdAt);
                const diffMs = now - created;
                const diffSec = Math.floor(diffMs / 1000);
                const diffMin = Math.floor(diffSec / 60);
                const diffHr = Math.floor(diffMin / 60);
                const diffDay = Math.floor(diffHr / 24);
                const diffMo = Math.floor(diffDay / 30);
                const diffYr = Math.floor(diffMo / 12);
                if (diffYr > 0) return `${diffYr} year${diffYr > 1 ? 's' : ''} ago`;
                if (diffMo > 0) return `${diffMo} month${diffMo > 1 ? 's' : ''} ago`;
                if (diffDay > 0) return `${diffDay} day${diffDay > 1 ? 's' : ''} ago`;
                if (diffHr > 0) return `${diffHr} hour${diffHr > 1 ? 's' : ''} ago`;
                if (diffMin > 0) return `${diffMin} minute${diffMin > 1 ? 's' : ''} ago`;
                return 'Just Now';
            }

            function getLinkText(type) {
                switch (type) {
                    case 'announcement':
                    case 'flash_sale':
                        return 'Shop Now';
                    case 'nearby_deal':
                        return 'See Location';
                    case 'order':
                        return 'View Order';
                    case 'chat':
                        return 'View Chat';
                    default:
                        return 'View';
                }
            }

            function showAlert(type, title, message) {
                const alertContainer = document.createElement('div');
                alertContainer.className = `alert alert-${type}`;
                alertContainer.innerHTML = `<strong>${title}</strong>: ${message}`;
                document.body.prepend(alertContainer);
                setTimeout(() => alertContainer.remove(), 5000);
            }

            initWebSocket();
            attachMarkAsReadListeners();
        });
    </script>
</body>
</html>