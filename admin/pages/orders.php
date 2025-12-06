<?php
session_start();
require_once __DIR__ . '/../middleware/auth.php';
require_once __DIR__ . '/../functions/permissions.php';
require_once __DIR__ . '/../../functions/alert_helper.php';
require_once __DIR__ . '/../../functions/activity_logger.php';
require_once __DIR__ . '/../../functions/notification_helper.php';
require_once __DIR__ . '/../../functions/trigger_notifications.php';
require_once __DIR__ . '/../../config/config.php';

// Ensure CSRF token is set
if (!isset($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}

// Ensure admin has permission
if (!isSuperAdmin() && !hasPermission('view_orders')) {
    setAlert('error', 'Access Denied', 'You do not have permission to view orders.');
    header('Location: dashboard.php');
    exit;
}

// Fetch admin profile
$adminQuery = "SELECT adminId, adminName, adminImage, role, permissions FROM admin WHERE adminId = ?";
$adminStmt = mysqli_prepare($conn, $adminQuery);
mysqli_stmt_bind_param($adminStmt, 'i', $_SESSION['admin_id']);
mysqli_stmt_execute($adminStmt);
$admin = mysqli_stmt_get_result($adminStmt)->fetch_assoc();
mysqli_stmt_close($adminStmt);
$permissions = $admin['permissions'] ? json_decode($admin['permissions'], true) : [];

// Initialize variables with defaults
$page = isset($_GET['page']) ? max(1, intval($_GET['page'])) : 1;
$search = isset($_GET['search']) ? trim($_GET['search']) : '';
$category = isset($_GET['category_filter']) ? trim($_GET['category_filter']) : '';
$status = isset($_GET['status_filter']) ? trim($_GET['status_filter']) : '';
$sort = isset($_GET['sort']) ? trim($_GET['sort']) : 'createdAt';
$order = isset($_GET['order']) ? trim($_GET['order']) : 'DESC';
$startDate = isset($_GET['startDate']) ? trim($_GET['startDate']) : date('Y-m-d', strtotime('-30 days'));
$endDate = isset($_GET['endDate']) ? trim($_GET['endDate']) : date('Y-m-d');

// Fetch metric card data with week-over-week changes
function fetchMetricData($conn, $startDate, $endDate) {
    $cacheKey = 'order_metrics_' . md5($startDate . $endDate);
    if (extension_loaded('apcu') && apcu_exists($cacheKey)) {
        return apcu_fetch($cacheKey);
    }
    $metrics = [
        'delivered' => ['count' => 0, 'change' => 0],
        'shipped' => ['count' => 0, 'change' => 0],
        'processing' => ['count' => 0, 'change' => 0],
        'pending' => ['count' => 0, 'change' => 0],
        'cancelled' => ['count' => 0, 'change' => 0]
    ];
    $lastWeekStart = date('Y-m-d 00:00:00', strtotime($startDate . ' -7 days'));
    $lastWeekEnd = date('Y-m-d 23:59:59', strtotime($endDate . ' -7 days'));

    try {
        $statuses = ['delivered', 'shipped', 'processing', 'pending', 'cancelled'];
        foreach ($statuses as $status) {
            // Current period
            $query = "SELECT COUNT(*) as count FROM orders WHERE status = ? AND deletedAt IS NULL AND createdAt BETWEEN ? AND ?";
            $stmt = mysqli_prepare($conn, $query);
            mysqli_stmt_bind_param($stmt, 'sss', $status, $startDate, $endDate);
            mysqli_stmt_execute($stmt);
            $current = mysqli_stmt_get_result($stmt)->fetch_assoc()['count'] ?? 0;
            mysqli_stmt_close($stmt);

            // Last week
            $query = "SELECT COUNT(*) as count FROM orders WHERE status = ? AND deletedAt IS NULL AND createdAt BETWEEN ? AND ?";
            $stmt = mysqli_prepare($conn, $query);
            mysqli_stmt_bind_param($stmt, 'sss', $status, $lastWeekStart, $lastWeekEnd);
            mysqli_stmt_execute($stmt);
            $last = mysqli_stmt_get_result($stmt)->fetch_assoc()['count'] ?? 0;
            mysqli_stmt_close($stmt);

            $metrics[$status] = [
                'count' => $current,
                'change' => ($last > 0) ? (($current - $last) / $last * 100) : ($current > 0 ? 100 : 0)
            ];
        }
        if (extension_loaded('apcu')) {
            apcu_store($cacheKey, $metrics, 3600); // Cache for 1 hour
        }
    } catch (Exception $e) {
        setAlert('error', 'Data Fetch Error', $e->getMessage());
        error_log("Metric fetch failed: " . $e->getMessage());
    }
    return $metrics;
}

// Fetch recent orders with pagination, filters, and sorting
function fetchRecentOrders($conn, $page = 1, $perPage = 5, $search = '', $category = '', $status = '', $sort = 'createdAt', $order = 'DESC', $startDate, $endDate) {
    $offset = ($page - 1) * $perPage;
    $orders = [];
    $totalOrders = 0;
    $params = [$startDate, $endDate];
    $types = 'ss';

    try {
        $where = ["o.deletedAt IS NULL"];
        if ($search) {
            $where[] = "(u.email LIKE ? OR o.orderId LIKE ?)";
            $searchTerm = "%$search%";
            $params[] = $searchTerm;
            $params[] = $searchTerm;
            $types .= 'ss';
        }
        if ($category) {
            $where[] = "c.categoryName = ?";
            $params[] = $category;
            $types .= 's';
        }
        if ($status) {
            $where[] = "o.status = ?";
            $params[] = $status;
            $types .= 's';
        }
        $whereClause = $where ? 'WHERE ' . implode(' AND ', $where) : '';

        $countQuery = "SELECT COUNT(DISTINCT o.orderId) as total 
                       FROM orders o 
                       JOIN users u ON o.userId = u.userId 
                       JOIN order_items oi ON o.orderId = oi.orderId 
                       JOIN products p ON oi.productId = p.productId 
                       JOIN categories c ON p.categoryId = c.categoryId 
                       $whereClause 
                       AND o.createdAt BETWEEN ? AND ?";
        $stmt = mysqli_prepare($conn, $countQuery);
        mysqli_stmt_bind_param($stmt, $types, ...$params);
        mysqli_stmt_execute($stmt);
        $totalOrders = mysqli_stmt_get_result($stmt)->fetch_assoc()['total'] ?? 0;
        mysqli_stmt_close($stmt);

        $sortColumn = 'o.createdAt';
        if ($sort === 'customer') $sortColumn = 'u.email';
        elseif ($sort === 'total') $sortColumn = 'o.total';
        elseif ($sort === 'status') $sortColumn = 'o.status';
        $sortOrder = strtoupper($order) === 'ASC' ? 'ASC' : 'DESC';

        $query = "SELECT o.orderId, o.total, o.status, o.createdAt, 
                         u.email, u.userImage, 
                         GROUP_CONCAT(p.name) as product_names, 
                         GROUP_CONCAT(pi.imageURL) as image_urls 
                  FROM orders o 
                  JOIN users u ON o.userId = u.userId 
                  JOIN order_items oi ON o.orderId = oi.orderId 
                  JOIN products p ON oi.productId = p.productId 
                  JOIN categories c ON p.categoryId = c.categoryId 
                  LEFT JOIN product_images pi ON p.productId = pi.productId AND pi.isMain = 1 
                  $whereClause 
                  AND o.createdAt BETWEEN ? AND ?
                  GROUP BY o.orderId 
                  ORDER BY $sortColumn $sortOrder 
                  LIMIT ? OFFSET ?";
        $params[] = $perPage;
        $params[] = $offset;
        $types .= 'ii';

        $stmt = mysqli_prepare($conn, $query);
        mysqli_stmt_bind_param($stmt, $types, ...$params);
        mysqli_stmt_execute($stmt);
        $result = mysqli_stmt_get_result($stmt);
        while ($row = mysqli_fetch_assoc($result)) {
            $row['product_names'] = explode(',', $row['product_names']);
            $row['image_urls'] = explode(',', $row['image_urls']);
            $orders[] = $row;
        }
        mysqli_stmt_close($stmt);
    } catch (Exception $e) {
        setAlert('error', 'Data Fetch Error', $e->getMessage());
        error_log("Order fetch failed: " . $e->getMessage());
    }

    return [
        'orders' => $orders,
        'total' => $totalOrders,
        'page' => $page,
        'perPage' => $perPage,
        'totalPages' => ceil($totalOrders / $perPage)
    ];
}

// Fetch data before HTML rendering
$metrics = fetchMetricData($conn, $startDate, $endDate);
$ordersData = fetchRecentOrders($conn, $page, 5, $search, $category, $status, $sort, $order, $startDate, $endDate);

// Handle bulk actions
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['bulk_action']) && isset($_POST['order_ids']) && verifyCsrfToken($_POST['csrf_token'])) {
    if (!isSuperAdmin() && !hasPermission('manage_orders')) {
        setAlert('error', 'Permission Denied', 'You cannot manage orders.');
    } else {
        $action = $_POST['bulk_action'];
        $orderIds = array_map('intval', $_POST['order_ids']);
        if (empty($orderIds)) {
            setAlert('warning', 'No Orders Selected', 'Please select at least one order.');
        } else {
            try {
                mysqli_begin_transaction($conn);
                $ids = implode(',', $orderIds);
                $logAction = '';
                switch ($action) {
                    case 'delete':
                        $query = "UPDATE orders SET deletedAt = NOW() WHERE orderId IN ($ids) AND deletedAt IS NULL";
                        if (!mysqli_query($conn, $query)) throw new Exception('Failed to delete orders.');
                        $logAction = 'delete_orders';
                        setAlert('success', 'Orders Deleted', 'Selected orders have been deleted.');
                        break;
                    case 'mark-processing':
                        $query = "UPDATE orders SET status = 'processing', updatedAt = NOW() WHERE orderId IN ($ids) AND deletedAt IS NULL";
                        if (!mysqli_query($conn, $query)) throw new Exception('Failed to update status to Processing.');
                        $logAction = 'mark_orders_processing';
                        setAlert('success', 'Status Updated', 'Selected orders marked as Processing.');
                        break;
                    case 'mark-shipped':
                        $query = "UPDATE orders SET status = 'shipped', updatedAt = NOW() WHERE orderId IN ($ids) AND deletedAt IS NULL";
                        if (!mysqli_query($conn, $query)) throw new Exception('Failed to update status to Shipped.');
                        $logAction = 'mark_orders_shipped';
                        setAlert('success', 'Status Updated', 'Selected orders marked as Shipped.');
                        break;
                    case 'mark-delivered':
                        $query = "UPDATE orders SET status = 'delivered', updatedAt = NOW() WHERE orderId IN ($ids) AND deletedAt IS NULL";
                        if (!mysqli_query($conn, $query)) throw new Exception('Failed to update status to Delivered.');
                        $logAction = 'mark_orders_delivered';
                        setAlert('success', 'Status Updated', 'Selected orders marked as Delivered.');
                        break;
                    case 'mark-cancelled':
                        $query = "UPDATE orders SET status = 'cancelled', updatedAt = NOW() WHERE orderId IN ($ids) AND deletedAt IS NULL";
                        if (!mysqli_query($conn, $query)) throw new Exception('Failed to update status to Cancelled.');
                        $logAction = 'mark_orders_cancelled';
                        setAlert('success', 'Status Updated', 'Selected orders marked as Cancelled.');
                        break;
                    case 'archive':
                        $query = "UPDATE orders SET deletedAt = NOW() WHERE orderId IN ($ids) AND deletedAt IS NULL";
                        if (!mysqli_query($conn, $query)) throw new Exception('Failed to archive orders.');
                        $logAction = 'archive_orders';
                        setAlert('success', 'Orders Archived', 'Selected orders have been archived.');
                        break;
                }
                if ($logAction) {
                    logActivity($conn, $logAction, ['orderIds' => $orderIds], $_SESSION['admin_id']);
                    // Notify users
                    foreach ($orderIds as $orderId) {
                        $user_query = "SELECT userId FROM orders WHERE orderId = ?";
                        $user_stmt = mysqli_prepare($conn, $user_query);
                        mysqli_stmt_bind_param($user_stmt, 'i', $orderId);
                        mysqli_stmt_execute($user_stmt);
                        $user = mysqli_stmt_get_result($user_stmt)->fetch_assoc();
                        mysqli_stmt_close($user_stmt);
                        if ($user && in_array($action, ['mark-processing', 'mark-shipped', 'mark-delivered', 'mark-cancelled'])) {
                            $status = str_replace('mark-', '', $action);
                            $message = "Your order #$orderId has been updated to '$status'.";
                            triggerNotification($conn, $user['userId'], 'order_status_updated', $message, "order.php?order_id=$orderId");
                            if ($status === 'delivered') {
                                logActivity($conn, 'conversion_funnel', ['stage' => 'view_order_confirmation'], $user['userId']);
                            } elseif ($status === 'cancelled') {
                                logActivity($conn, 'conversion_funnel', ['stage' => 'abandoned_carts'], $user['userId']);
                            }
                        }
                    }
                }
                mysqli_commit($conn);
            } catch (Exception $e) {
                mysqli_rollback($conn);
                setAlert('error', 'Bulk Action Error', $e->getMessage());
                error_log("Bulk action failed: " . $e->getMessage());
            }
        }
    }
    header("Location: orders.php?page=$page&search=" . urlencode($search) . "&category_filter=" . urlencode($category) . "&status_filter=" . urlencode($status) . "&sort=$sort&order=$order&startDate=$startDate&endDate=$endDate");
    exit;
}

// Handle single order deletion
if (isset($_GET['action']) && $_GET['action'] === 'delete' && isset($_GET['order_id']) && isset($_GET['_csrf']) && verifyCsrfToken($_GET['_csrf'])) {
    if (!isSuperAdmin() && !hasPermission('manage_orders')) {
        setAlert('error', 'Permission Denied', 'You cannot manage orders.');
    } else {
        $orderId = intval($_GET['order_id']);
        try {
            mysqli_begin_transaction($conn);
            $query = "UPDATE orders SET deletedAt = NOW() WHERE orderId = ? AND deletedAt IS NULL";
            $stmt = mysqli_prepare($conn, $query);
            mysqli_stmt_bind_param($stmt, 'i', $orderId);
            if (!mysqli_stmt_execute($stmt)) throw new Exception('Failed to delete order.');
            mysqli_stmt_close($stmt);

            logActivity($conn, 'delete_order', ['orderId' => $orderId], $_SESSION['admin_id']);
            setAlert('success', 'Order Deleted', "Order #$orderId has been deleted.");
            mysqli_commit($conn);
        } catch (Exception $e) {
            mysqli_rollback($conn);
            setAlert('error', 'Delete Error', $e->getMessage());
            error_log("Delete order failed: " . $e->getMessage());
        }
    }
    header("Location: orders.php?page=$page&search=" . urlencode($search) . "&category_filter=" . urlencode($category) . "&status_filter=" . urlencode($status) . "&sort=$sort&order=$order&startDate=$startDate&endDate=$endDate");
    exit;
}

// Fetch categories for filter
$categoriesQuery = "SELECT categoryName FROM categories WHERE deletedAt IS NULL ORDER BY categoryName";
$categoriesResult = mysqli_query($conn, $categoriesQuery);
$categories = [];
while ($row = mysqli_fetch_assoc($categoriesResult)) {
    $categories[] = $row['categoryName'];
}
mysqli_free_result($categoriesResult);

// Fetch notifications
$settings = ['in_app_notifications' => true];
$mutedCategories = [];
$unreadCount = 0;
$notifications = [];

if (!empty($settings['in_app_notifications'])) {
    $mutedCategoriesArr = is_array($mutedCategories) ? $mutedCategories : [];
    $params = [$_SESSION['admin_id']];
    $types = 'i';
    $mutedPlaceholders = $mutedCategoriesArr ? implode(',', array_fill(0, count($mutedCategoriesArr), '?')) : '';
    if ($mutedPlaceholders) {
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
    mysqli_stmt_bind_param($stmt, $types, ...$params);
    mysqli_stmt_execute($stmt);
    $result = mysqli_stmt_get_result($stmt);
    $notifications = $result->fetch_all(MYSQLI_ASSOC);
    mysqli_stmt_close($stmt);

    foreach ($notifications as $n) {
        if (!$n['is_read']) $unreadCount++;
    }
}

$currentPage = 'orders.php';
?>

<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Orders - OfferHub Admin</title>
    <link rel="stylesheet" href="../assets/css/style.css">
    <link href="https://unpkg.com/boxicons@2.1.2/css/boxicons.min.css" rel="stylesheet">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.0.0/css/all.min.css">
    <style>
        .metric-card-section { margin-top: 4rem; display: flex; gap: 20px; flex-wrap: wrap; }
        .metric-card { background: #fff; border-radius: 8px; box-shadow: 0 2px 4px rgba(0,0,0,0.1); padding: 15px; flex: 1; min-width: 200px; }
        .card-header { display: flex; justify-content: space-between; align-items: center; }
        .card-body h2 { font-size: 24px; margin: 10px 0; }
        .stats { display: flex; gap: 10px; align-items: center; }
        .stats p { color: var(--orange); font-weight: bold; }
        .stats p.up::before { content: '↑'; color: green; }
        .stats p.down::before { content: '↓'; color: red; }
        .table-container { background: #fff; border-radius: 8px; box-shadow: 0 2px 4px rgba(0,0,0,0.1); padding: 15px; margin-top: 20px; }
        .table-tools { display: flex; gap: 10px; align-items: center; flex-wrap: wrap; }
        .table-tools select, .table-tools input, .table-tools button { padding: 8px; border: 1px solid #e0e0e0; border-radius: 4px; font-size: 14px; }
        .table-tools button { background: var(--orange); color: #fff; border: none; cursor: pointer; }
        .table-tools button:hover { background: #e66b00; }
        .status { padding: 5px 10px; border-radius: 4px; color: #fff; text-transform: capitalize; }
        .status.pending { background: #ffa500; }
        .status.processing { background: #1e90ff; }
        .status.shipped { background: #32cd32; }
        .status.delivered { background: #228b22; }
        .status.cancelled { background: #ff4500; }
        .table-action a { margin-right: 10px; color: var(--orange); text-decoration: none; }
        .table-action a:hover { text-decoration: underline; }
        .modal { position: fixed; top: 0; left: 0; width: 100%; height: 100%; background: rgba(0,0,0,0.5); display: flex; justify-content: center; align-items: center; z-index: 1000; }
        .modal-content { background: #fff; border-radius: 8px; padding: 20px; max-width: 600px; width: 90%; max-height: 80vh; overflow-y: auto; }
        .order-items { max-height: 200px; overflow-y: auto; }
        .item { display: flex; align-items: center; margin-bottom: 15px; }
        .item img { width: 40px; height: 40px; margin-right: 15px; border-radius: 4px; }
        .order-total { font-weight: bold; margin-top: 10px; }
        .modal-footer { display: flex; gap: 10px; justify-content: flex-end; }
        .action-btn { padding: 8px 16px; border: none; border-radius: 4px; cursor: pointer; }
        .action-btn.track { background: var(--orange); color: #fff; }
        .action-btn.refund { background: #ff4500; color: #fff; }
        .refund-item { margin-bottom: 10px; }
        .progress-bar { width: 100%; height: 20px; background: #e0e0e0; border-radius: 5px; overflow: hidden; }
        #progress { height: 100%; background: var(--orange); transition: width 0.1s; }
        .loading-spinner { display: none; position: fixed; top: 50%; left: 50%; transform: translate(-50%, -50%); font-size: 16px; color: var(--orange); z-index: 1000; }
        @media (max-width: 768px) {
            .table-tools { flex-direction: column; align-items: stretch; }
            .table-container table { display: block; overflow-x: auto; white-space: nowrap; }
            .metric-card-section { flex-direction: column; }
        }
    </style>
</head>
<body>
    <?php require __DIR__ . '/../../functions/alert.php'; ?>
    <div class="wrapper">
        <!-- Sidebar -->
        <?php include __DIR__ . '/../components/sidebar.php' ?>

        <!-- Main Content -->
        <main class="main-content">
            <header>
                <h1>Orders</h1>
                <div class="header-tools">
                    <div class="searchbar-container">
                        <input type="search" id="order-search" placeholder="Search orders or email" value="<?php echo htmlspecialchars($search); ?>" aria-label="Search orders or customer email">
                        <i class='bx bx-search'></i>
                    </div>
                    <div class="header-action">
                        <button class="admin-notification-btn" onclick="openNotificationModal()" aria-label="Notifications (<?php echo $unreadCount; ?> unread)">
                            <i class='bx bx-bell'></i>
                            <?php if ($unreadCount > 0): ?>
                                <span class="badge"><?php echo $unreadCount; ?></span>
                            <?php endif; ?>
                        </button>
                        <div id="modal" class="notification-modal" style="display: none;">
                            <div class="modal-content">
                                <div class="modal-header">
                                    <div class="modal-title">
                                        <h4>Notifications</h4>
                                        <p>Stay updated with your latest notifications</p>
                                    </div>
                                    <div class="modal-close-btns">
                                        <button class="expand-modal" aria-label="Expand notifications"><i class='bx bx-expand'></i></button>
                                        <button class="close-modal" onclick="closeNotificationModal()" aria-label="Close notifications">×</button>
                                    </div>
                                </div>
                                <div class="notification-nav">
                                    <div class="notification-nav-buttons">
                                        <button class="active" onclick="filterNotifications('all')">All</button>
                                        <button onclick="filterNotifications('unread')">Unread (<?php echo $unreadCount; ?>)</button>
                                    </div>
                                    <div class="notification-nav-actions">
                                        <button onclick="markAllAsRead()" aria-label="Mark all notifications as read"><i class='bx bx-check-double'></i> Mark all as read</button>
                                    </div>
                                </div>
                                <div class="modal-body">
                                    <div class="notification-list">
                                        <?php if (empty($notifications)): ?>
                                            <p>No notifications available.</p>
                                        <?php else: ?>
                                            <?php
                                            $today = date('Y-m-d');
                                            $yesterday = date('Y-m-d', strtotime('-1 day'));
                                            $groupedNotifications = [];
                                            foreach ($notifications as $n) {
                                                $date = date('Y-m-d', strtotime($n['createdAt']));
                                                if ($date == $today) {
                                                    $groupedNotifications['Today'][] = $n;
                                                } elseif ($date == $yesterday) {
                                                    $groupedNotifications['Yesterday'][] = $n;
                                                } else {
                                                    $groupedNotifications['Older'][] = $n;
                                                }
                                            }
                                            ?>
                                            <?php foreach ($groupedNotifications as $title => $notifs): ?>
                                                <p class="list-title"><?php echo $title; ?></p>
                                                <?php foreach ($notifs as $n): ?>
                                                    <div class="notification <?php echo $n['is_read'] ? '' : 'unread'; ?>" data-id="<?php echo $n['id']; ?>">
                                                        <div class="notification-icon">
                                                            <i class='bx bx-<?php echo $n['type'] === 'new_order' ? 'cart' : 'bell'; ?>'></i>
                                                        </div>
                                                        <div class="notification-text">
                                                            <h4 class="text"><?php echo htmlspecialchars($n['title']); ?></h4>
                                                            <p><?php echo htmlspecialchars($n['message']); ?></p>
                                                            <p class="date"><?php echo date('F d, Y | h:i A', strtotime($n['createdAt'])); ?></p>
                                                        </div>
                                                    </div>
                                                <?php endforeach; ?>
                                            <?php endforeach; ?>
                                        <?php endif; ?>
                                    </div>
                                </div>
                                <div class="modal-footer">
                                    <button onclick="closeNotificationModal()" aria-label="Close notifications">Close</button>
                                </div>
                            </div>
                        </div>
                    </div>
                    <div class="user-profile" onclick="toggleUserMenu()" role="button" aria-haspopup="true" aria-expanded="false">
                        <img src="<?php echo htmlspecialchars($admin['adminImage'] ?: '../assets/icons/default-admin.png'); ?>" alt="Admin Profile">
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
                            <li><a href="../logout.php"><i class='bx bx-log-out'></i> Logout</a></li>
                        </ul>
                    </div>
                </div>
            </header>
            <div class="metric-card-section">
                <?php foreach ($metrics as $status => $data): ?>
                    <div class="metric-card">
                        <div class="card-header">
                            <h4><?php echo ucfirst($status); ?> Orders</h4>
                            <div class="card-icon"><i class='bx bx-<?php
                                switch ($status) {
                                    case 'delivered': echo 'check-circle'; break;
                                    case 'shipped': echo 'truck'; break;
                                    case 'processing': echo 'loader-alt'; break;
                                    case 'pending': echo 'time-five'; break;
                                    case 'cancelled': echo 'x-circle'; break;
                                }
                            ?>'></i></div>
                        </div>
                        <div class="card-body">
                            <h2><?php echo number_format($data['count']); ?></h2>
                            <div class="stats">
                                <p class="<?php echo $data['change'] >= 0 ? 'up' : 'down'; ?>">
                                    <?php echo number_format($data['change'], 2) . '%'; ?>
                                </p>
                                <strong>from last week</strong>
                            </div>
                        </div>
                    </div>
                <?php endforeach; ?>
            </div>
            <div class="table-container">
                <div class="section-header">
                    <h4>Recent Orders</h4>
                    <div class="table-tools">
                        <div class="searchbar-container">
                            <i class='bx bx-search'></i>
                            <input type="search" id="order-search" placeholder="Search order, email" value="<?php echo htmlspecialchars($search); ?>" aria-label="Search orders or customer email">
                        </div>
                        <select name="status_filter" id="status_filter" onchange="updateFilters()" aria-label="Filter by status">
                            <option value="">All Statuses</option>
                            <option value="pending" <?php echo $status === 'pending' ? 'selected' : ''; ?>>Pending</option>
                            <option value="processing" <?php echo $status === 'processing' ? 'selected' : ''; ?>>Processing</option>
                            <option value="shipped" <?php echo $status === 'shipped' ? 'selected' : ''; ?>>Shipped</option>
                            <option value="delivered" <?php echo $status === 'delivered' ? 'selected' : ''; ?>>Delivered</option>
                            <option value="cancelled" <?php echo $status === 'cancelled' ? 'selected' : ''; ?>>Cancelled</option>
                        </select>
                        <select name="category_filter" id="category_filter" onchange="updateFilters()" aria-label="Filter by category">
                            <option value="">All Categories</option>
                            <?php foreach ($categories as $categoryOption): ?>
                                <option value="<?php echo htmlspecialchars($categoryOption); ?>" <?php echo $category === $categoryOption ? 'selected' : ''; ?>><?php echo htmlspecialchars($categoryOption); ?></option>
                            <?php endforeach; ?>
                        </select>
                        <input type="date" id="startDate" value="<?php echo htmlspecialchars($startDate); ?>" aria-label="Start date">
                        <input type="date" id="endDate" value="<?php echo htmlspecialchars($endDate); ?>" aria-label="End date">
                        <button onclick="updateFilters()" aria-label="Apply filters">Apply Filter</button>
                        <form id="export-form" method="POST" action="../functions/export_data.php" style="display:inline;">
                            <input type="hidden" name="type" value="orders">
                            <input type="hidden" name="csrf_token" value="<?php echo $_SESSION['csrf_token']; ?>">
                            <input type="hidden" name="startDate" id="export-startDate" value="<?php echo htmlspecialchars($startDate); ?>">
                            <input type="hidden" name="endDate" id="export-endDate" value="<?php echo htmlspecialchars($endDate); ?>">
                            <input type="hidden" name="status" id="export-status" value="<?php echo htmlspecialchars($status); ?>">
                            <input type="hidden" name="category" id="export-category" value="<?php echo htmlspecialchars($category); ?>">
                            <input type="hidden" name="search" id="export-search" value="<?php echo htmlspecialchars($search); ?>">
                            <select name="format" aria-label="Select export format">
                                <option value="csv">CSV</option>
                                <option value="pdf">PDF</option>
                            </select>
                            <button type="submit" aria-label="Export orders">Export</button>
                        </form>
                    </div>
                </div>
                <div class="section-body">
                    <form id="bulk-action-form" method="POST" action="orders.php?page=<?php echo $page; ?>">
                        <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($_SESSION['csrf_token']); ?>">
                        <table role="grid">
                            <thead>
                                <tr>
                                    <th><input type="checkbox" id="select-all" onclick="toggleSelectAll()" aria-label="Select all orders"></th>
                                    <th onclick="sortTable('orderId')">Order ID <i class='bx bx-expand-vertical'></i></th>
                                    <th onclick="sortTable('customer')">Customer <i class='bx bx-expand-vertical'></i></th>
                                    <th>Products</th>
                                    <th onclick="sortTable('total')">Total <i class='bx bx-expand-vertical'></i></th>
                                    <th onclick="sortTable('status')">Status <i class='bx bx-expand-vertical'></i></th>
                                    <th>Date</th>
                                    <th>Action</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php if (empty($ordersData['orders'])): ?>
                                    <tr>
                                        <td colspan="8">No orders found.</td>
                                    </tr>
                                <?php else: ?>
                                    <?php foreach ($ordersData['orders'] as $order): ?>
                                        <tr>
                                            <td><input type="checkbox" class="row-checkbox" name="order_ids[]" value="<?php echo $order['orderId']; ?>" aria-label="Select order <?php echo $order['orderId']; ?>"></td>
                                            <td>#<?php echo htmlspecialchars($order['orderId']); ?></td>
                                            <td>
                                                <div class="text-image">
                                                    <div class="customers-image image">
                                                        <img src="<?php echo htmlspecialchars($order['userImage'] ? '../' . $order['userImage'] : '../assets/images/default-user.png'); ?>" alt="Customer">
                                                    </div>
                                                    <p class="customers-name text"><?php echo htmlspecialchars($order['email']); ?></p>
                                                </div>
                                            </td>
                                            <td>
                                                <?php foreach ($order['product_names'] as $index => $name): ?>
                                                    <div class="text-image">
                                                        <div class="product-image image">
                                                            <img src="<?php echo htmlspecialchars($order['image_urls'][$index] ? '../' . $order['image_urls'][$index] : '../assets/images/default-product.png'); ?>" alt="Product">
                                                        </div>
                                                        <p class="customers-name text"><?php echo htmlspecialchars($name); ?></p>
                                                    </div>
                                                <?php endforeach; ?>
                                            </td>
                                            <td>₦<?php echo number_format($order['total'], 2); ?></td>
                                            <td>
                                                <span class="status <?php echo htmlspecialchars(strtolower($order['status'])); ?>">
                                                    <?php echo htmlspecialchars(ucfirst($order['status'])); ?>
                                                </span>
                                            </td>
                                            <td><?php echo date('d M, Y', strtotime($order['createdAt'])); ?></td>
                                            <td>
                                                <div class="table-action">
                                                    <a href="#" onclick="openOrderDetailsModal(<?php echo $order['orderId']; ?>)" title="View Order Details" aria-label="View order <?php echo $order['orderId']; ?>">
                                                        <button type="button"><i class='bx bx-show'></i></button>
                                                    </a>
                                                    <a href="edit_order.php?order_id=<?php echo $order['orderId']; ?>" title="Edit Order" aria-label="Edit order <?php echo $order['orderId']; ?>">
                                                        <button type="button"><i class='bx bx-edit'></i></button>
                                                    </a>
                                                    <?php if (isSuperAdmin() || hasPermission('manage_orders')): ?>
                                                        <a href="orders.php?action=delete&order_id=<?php echo $order['orderId']; ?>&page=<?php echo $page; ?>&_csrf=<?php echo urlencode($_SESSION['csrf_token']); ?>" 
                                                           title="Delete Order" 
                                                           onclick="return confirm('Are you sure you want to delete order #<?php echo $order['orderId']; ?>?');"
                                                           aria-label="Delete order <?php echo $order['orderId']; ?>">
                                                           <button type="button"><i class='bx bx-trash'></i></button>
                                                        </a>
                                                    <?php endif; ?>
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
                        <select id="bulk-actions" onchange="handleBulkAction(this.value)" aria-label="Select bulk action">
                            <option value="">Bulk Actions</option>
                            <option value="delete">Delete Selected</option>
                            <option value="mark-processing">Mark as Processing</option>
                            <option value="mark-shipped">Mark as Shipped</option>
                            <option value="mark-delivered">Mark as Delivered</option>
                            <option value="mark-cancelled">Mark as Cancelled</option>
                            <option value="archive">Archive Selected</option>
                        </select>
                        <button onclick="applyBulkAction()" aria-label="Apply bulk action">Apply</button>
                    </div>
                    <div class="pagination">
                        <button onclick="changePage(-1)" <?php if ($page <= 1) echo 'disabled'; ?> aria-label="Previous page"><i class='bx bx-chevron-left'></i></button>
                        <span id="page-info">Page <?php echo $page; ?> of <?php echo $ordersData['totalPages']; ?></span>
                        <button onclick="changePage(1)" <?php if ($page >= $ordersData['totalPages']) echo 'disabled'; ?> aria-label="Next page"><i class='bx bx-chevron-right'></i></button>
                    </div>
                </div>
            </div>
            <div class="loading-spinner" id="loading-spinner"><i class='bx bx-loader-alt bx-spin'></i> Loading...</div>
            <footer>
                <p>Copyright © 2025 OfferHub <a href="#">Privacy Policy</a> <a href="#">Terms & Conditions</a> <a href="#">Contact</a></p>
            </footer>
        </main>
    </div>
    <!-- Order Details Modal -->
    <div id="order-details-modal" class="modal" style="display: none;">
        <div class="modal-content">
            <div class="modal-header">
                <div class="modal-title">
                    <h4 id="modal-order-id">Order #</h4>
                    <p>
                        <span id="modal-status" class="status"></span>
                        <span id="modal-date"></span>
                    </p>
                </div>
                <div class="modal-close-btns">
                    <button class="close-modal" onclick="closeOrderDetailsModal()" aria-label="Close order details">×</button>
                </div>
            </div>
            <div class="modal-body">
                <div class="user-profile">
                    <img id="modal-user-image" src="../assets/images/default-user.png" alt="Customer Avatar">
                    <div class="user-info">
                        <span class="user-name" id="modal-user-name"></span>
                        <div class="user-actions">
                            <button onclick="sendEmail()" aria-label="Send email to customer"><i class='bx bx-envelope'></i></button>
                            <button onclick="callCustomer()" aria-label="Call customer"><i class='bx bx-phone'></i></button>
                            <button onclick="sendMessage()" aria-label="Send message to customer"><i class='bx bx-message'></i></button>
                        </div>
                    </div>
                </div>
                <div class="order-items">
                    <h3>Order Items</h3>
                    <div id="modal-order-items"></div>
                </div>
                <div class="order-total">
                    <span>Total</span>
                    <span class="total-amount" id="modal-total"></span>
                </div>
                <div class="tracking-info">
                    <h3>Tracking Information</h3>
                    <p id="modal-tracking-number">Tracking Number: N/A</p>
                </div>
            </div>
            <div class="modal-footer">
                <button class="action-btn track" onclick="trackOrder(0)" aria-label="Track order">Track <i class='bx bx-current-location'></i></button>
                <button class="action-btn refund" onclick="refundOrder(0)" aria-label="Refund order">Refund <i class='bx bx-revision'></i></button>
            </div>
        </div>
    </div>
    <!-- Refund Modal -->
    <div id="refund-modal" class="modal" style="display: none;">
        <div class="modal-content">
            <div class="modal-header">
                <h4>Process Refund for Order #<span id="refund-order-id-display"></span></h4>
                <button class="close-modal" onclick="closeRefundModal()" aria-label="Close refund modal">×</button>
            </div>
            <div class="modal-body">
                <form id="refund-form" onsubmit="processRefund(event)">
                    <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($_SESSION['csrf_token']); ?>">
                    <input type="hidden" name="orderId" id="refund-order-id">
                    <input type="hidden" name="paymentIntentId" id="refund-payment-intent-id">
                    <div class="form-group">
                        <label for="refund-type">Refund Type</label>
                        <select id="refund-type" name="refundType" required onchange="toggleRefundFields()" aria-label="Select refund type">
                            <option value="full">Full Refund</option>
                            <option value="partial">Partial Refund</option>
                            <option value="item">Item-Specific Refund</option>
                        </select>
                    </div>
                    <div class="form-group" id="refund-amount-group">
                        <label for="refund-amount">Refund Amount (₦)</label>
                        <input type="number" id="refund-amount" name="refundAmount" step="0.01" min="0.01" placeholder="Enter amount" aria-label="Refund amount in NGN">
                    </div>
                    <div class="form-group" id="refund-items-group" style="display: none;">
                        <label>Refund Items</label>
                        <div id="refund-items-list"></div>
                    </div>
                    <div class="form-group">
                        <label for="refund-reason">Reason for Refund</label>
                        <textarea id="refund-reason" name="refundReason" required placeholder="e.g., Customer requested refund due to defective product" aria-label="Reason for refund"></textarea>
                    </div>
                    <div class="form-group">
                        <label for="refund-method">Refund Method</label>
                        <select id="refund-method" name="refundMethod" required aria-label="Select refund method">
                            <option value="original">Original Payment Method</option>
                            <option value="store_credit">Store Credit</option>
                        </select>
                    </div>
                    <div class="form-actions">
                        <button type="submit" class="btn-primary" aria-label="Process refund">Process Refund</button>
                        <button type="button" onclick="closeRefundModal()" class="btn-secondary" aria-label="Cancel refund">Cancel</button>
                    </div>
                </form>
            </div>
        </div>
    </div>

    <script>
        const csrfToken = '<?php echo htmlspecialchars($_SESSION['csrf_token']); ?>';
        let currentSortColumn = '<?php echo htmlspecialchars($sort); ?>';
        let currentSortOrder = '<?php echo htmlspecialchars($order); ?>';

        function showLoading() {
            document.getElementById('loading-spinner').style.display = 'block';
        }

        function hideLoading() {
            document.getElementById('loading-spinner').style.display = 'none';
        }

        function toggleSelectAll() {
            const selectAll = document.getElementById('select-all');
            const checkboxes = document.querySelectorAll('.row-checkbox');
            checkboxes.forEach(checkbox => checkbox.checked = selectAll.checked);
        }

        function handleBulkAction(action) {
            if (action === '') return;
            const selectedRows = document.querySelectorAll('.row-checkbox:checked');
            if (selectedRows.length === 0) {
                window.showAlert('warning', 'No Orders Selected', 'Please select at least one order.');
                document.getElementById('bulk-actions').value = '';
                return;
            }

            if (action === 'delete' && !confirm('Are you sure you want to delete the selected orders? This action cannot be undone.')) {
                document.getElementById('bulk-actions').value = '';
                return;
            }

            if (action === 'archive' && !confirm('Are you sure you want to archive the selected orders?')) {
                document.getElementById('bulk-actions').value = '';
                return;
            }

            applyBulkAction(action);
        }

        function applyBulkAction(action = document.getElementById('bulk-actions').value) {
            <?php if (!isSuperAdmin() && !hasPermission('manage_orders')): ?>
                window.showAlert('error', 'Permission Denied', 'You do not have permission to perform bulk actions.');
                return;
            <?php endif; ?>
            showLoading();
            const form = document.getElementById('bulk-action-form');
            const actionInput = document.createElement('input');
            actionInput.type = 'hidden';
            actionInput.name = 'bulk_action';
            actionInput.value = action;
            form.appendChild(actionInput);
            form.submit();
        }

        function updateFilters() {
            showLoading();
            const search = document.getElementById('order-search').value;
            const category = document.getElementById('category_filter').value;
            const status = document.getElementById('status_filter').value;
            const startDate = document.getElementById('startDate').value;
            const endDate = document.getElementById('endDate').value;
            let url = `orders.php?page=1&startDate=${encodeURIComponent(startDate)}&endDate=${encodeURIComponent(endDate)}`;
            if (search) url += `&search=${encodeURIComponent(search)}`;
            if (category) url += `&category_filter=${encodeURIComponent(category)}`;
            if (status) url += `&status_filter=${encodeURIComponent(status)}`;
            if (currentSortColumn) url += `&sort=${currentSortColumn}&order=${currentSortOrder}`;
            window.location.href = url;
        }

        document.getElementById('order-search').addEventListener('keypress', function(e) {
            if (e.key === 'Enter') {
                updateFilters();
            }
        });

        function sortTable(column) {
            if (currentSortColumn === column) {
                currentSortOrder = currentSortOrder === 'asc' ? 'desc' : 'asc';
            } else {
                currentSortColumn = column;
                currentSortOrder = 'asc';
            }
            updateFilters();
        }

        function changePage(delta) {
            const currentPage = <?php echo $page; ?>;
            const totalPages = <?php echo $ordersData['totalPages']; ?>;
            let newPage = currentPage + delta;
            if (newPage < 1) newPage = 1;
            if (newPage > totalPages) newPage = totalPages;
            const search = document.getElementById('order-search').value;
            const category = document.getElementById('category_filter').value;
            const status = document.getElementById('status_filter').value;
            const startDate = document.getElementById('startDate').value;
            const endDate = document.getElementById('endDate').value;
            let url = `orders.php?page=${newPage}&startDate=${encodeURIComponent(startDate)}&endDate=${encodeURIComponent(endDate)}`;
            if (search) url += `&search=${encodeURIComponent(search)}`;
            if (category) url += `&category_filter=${encodeURIComponent(category)}`;
            if (status) url += `&status_filter=${encodeURIComponent(status)}`;
            if (currentSortColumn) url += `&sort=${currentSortColumn}&order=${currentSortOrder}`;
            window.location.href = url;
        }

        function openOrderDetailsModal(orderId) {
            showLoading();
            fetch(`../functions/fetch_order_details.php?id=${orderId}`, {
                headers: { 'X-CSRF-Token': csrfToken }
            })
            .then(response => response.json())
            .then(result => {
                hideLoading();
                if (!result.success) {
                    window.showAlert('error', 'Order Not Found', result.error);
                    return;
                }
                const order = result.data;
                const modal = document.getElementById('order-details-modal');
                document.getElementById('modal-order-id').textContent = `Order #${order.orderId}`;
                document.getElementById('modal-status').className = `status ${order.status.toLowerCase()}`;
                document.getElementById('modal-status').innerHTML = order.status.charAt(0).toUpperCase() + order.status.slice(1);
                document.getElementById('modal-date').textContent = new Date(order.createdAt).toLocaleString('en-US', {
                    day: '2-digit', month: 'short', year: 'numeric', hour: '2-digit', minute: '2-digit'
                });
                document.getElementById('modal-user-image').src = order.userImage || '../assets/images/default-user.png';
                document.getElementById('modal-user-name').textContent = order.email;
                document.getElementById('modal-total').textContent = `₦${parseFloat(order.total).toFixed(2)}`;
                document.getElementById('modal-tracking-number').textContent = order.trackingNumber ? `Tracking Number: ${order.trackingNumber}` : 'Tracking Number: N/A';

                const modalOrderItems = document.getElementById('modal-order-items');
                modalOrderItems.innerHTML = order.items.map(item => `
                    <div class="item">
                        <img src="${item.imageURL || '../assets/images/default-product.png'}" alt="${item.name}">
                        <div class="item-details">
                            <span class="item-name">${item.name} x ${item.quantity}</span>
                            <span class="item-price">₦${parseFloat(item.subtotal).toFixed(2)}</span>
                        </div>
                    </div>
                `).join('');

                modal.style.display = 'flex';
            })
            .catch(error => {
                hideLoading();
                window.showAlert('error', 'Fetch Error', 'Error fetching order details: ' + error.message);
            });
        }

        function closeOrderDetailsModal() {
            document.getElementById('order-details-modal').style.display = 'none';
        }

        function trackOrder(orderId) {
            <?php if (!isSuperAdmin() && !hasPermission('track_orders')): ?>
                window.showAlert('error', 'Permission Denied', 'You do not have permission to track orders.');
                return;
            <?php endif; ?>
            window.location.href = `track_order.php?orderId=${orderId}&_csrf=${csrfToken}`;
        }

        function refundOrder(orderId) {
            <?php if (!isSuperAdmin() && !hasPermission('manage_orders')): ?>
                window.showAlert('error', 'Permission Denied', 'You do not have permission to process refunds.');
                return;
            <?php endif; ?>
            showLoading();
            fetch(`../functions/fetch_order_details.php?id=${orderId}`, {
                headers: { 'X-CSRF-Token': csrfToken }
            })
            .then(response => response.json())
            .then(result => {
                hideLoading();
                if (!result.success) {
                    window.showAlert('error', 'Order Not Found', result.error);
                    return;
                }
                const order = result.data;
                const total = parseFloat(order.total);
                const orderItems = order.items.map(item => ({
                    name: item.name,
                    quantity: parseInt(item.quantity),
                    price: parseFloat(item.price),
                    subtotal: parseFloat(item.subtotal)
                }));

                document.getElementById('refund-order-id').value = orderId;
                document.getElementById('refund-order-id-display').textContent = orderId;
                document.getElementById('refund-amount').max = total.toFixed(2);
                document.getElementById('refund-amount').value = total.toFixed(2);
                document.getElementById('refund-payment-intent-id').value = order.reference || '';

                const itemsList = document.getElementById('refund-items-list');
                itemsList.innerHTML = '';
                orderItems.forEach((item, index) => {
                    const div = document.createElement('div');
                    div.className = 'refund-item';
                    div.innerHTML = `
                        <input type="checkbox" id="item-${index}" name="refundItems[]" value="${index}">
                        <label for="item-${index}">${item.name} (Qty: ${item.quantity}, ₦${item.subtotal.toFixed(2)})</label>
                        <input type="number" name="itemQuantities[${index}]" min="1" max="${item.quantity}" value="1" style="width: 60px; display: none;" aria-label="Quantity for ${item.name}">
                    `;
                    itemsList.appendChild(div);
                });

                document.getElementById('refund-modal').style.display = 'flex';
            })
            .catch(error => {
                hideLoading();
                window.showAlert('error', 'Fetch Error', 'Error fetching order details: ' + error.message);
            });
        }

        function toggleRefundFields() {
            const refundType = document.getElementById('refund-type').value;
            const amountGroup = document.getElementById('refund-amount-group');
            const itemsGroup = document.getElementById('refund-items-group');
            const amountInput = document.getElementById('refund-amount');

            if (refundType === 'item') {
                amountGroup.style.display = 'none';
                amountInput.removeAttribute('required');
                itemsGroup.style.display = 'block';
                document.querySelectorAll('#refund-items-list input[type="checkbox"]').forEach(checkbox => {
                    checkbox.addEventListener('change', function() {
                        const quantityInput = this.nextElementSibling.nextElementSibling;
                        quantityInput.style.display = this.checked ? 'inline-block' : 'none';
                    });
                });
            } else {
                amountGroup.style.display = 'block';
                amountInput.setAttribute('required', 'required');
                itemsGroup.style.display = 'none';
            }
        }

        async function processRefund(event) {
            event.preventDefault();
            showLoading();
            const form = event.target;
            const formData = new FormData(form);
            const refundType = formData.get('refundType');

            if (refundType !== 'item') {
                const amount = parseFloat(formData.get('refundAmount'));
                if (isNaN(amount) || amount <= 0) {
                    hideLoading();
                    window.showAlert('error', 'Invalid Amount', 'Please enter a valid refund amount.');
                    return;
                }
            }

            try {
                const response = await fetch('../functions/process_refund.php', {
                    method: 'POST',
                    body: formData
                });
                const result = await response.json();
                hideLoading();
                if (result.status === 'success') {
                    logActivity(<?php echo json_encode($conn); ?>, 'refund_processed', { orderId: formData.get('orderId'), amount: formData.get('refundAmount') }, <?php echo $_SESSION['admin_id']; ?>);
                    window.showAlert('success', 'Refund Processed', result.message);
                    closeRefundModal();
                    location.reload();
                } else {
                    window.showAlert('error', 'Refund Failed', result.message);
                }
            } catch (error) {
                hideLoading();
                window.showAlert('error', 'System Error', 'Failed to process refund: ' + error.message);
            }
        }

        function closeRefundModal() {
            document.getElementById('refund-modal').style.display = 'none';
            document.getElementById('refund-form').reset();
        }

        function sendEmail() {
            window.showAlert('info', 'Send Email', 'Email functionality is not yet implemented.');
        }

        function callCustomer() {
            window.showAlert('info', 'Call Customer', 'Call functionality is not yet implemented.');
        }

        function sendMessage() {
            window.showAlert('info', 'Send Message', 'Message functionality is not yet implemented.');
        }

        function toggleUserMenu() {
            const userMenu = document.getElementById('user-menu');
            const isExpanded = userMenu.style.display === 'block';
            userMenu.style.display = isExpanded ? 'none' : 'block';
            document.querySelector('.user-profile').setAttribute('aria-expanded', !isExpanded);
        }

        function openNotificationModal() {
            document.getElementById('modal').style.display = 'flex';
        }

        function closeNotificationModal() {
            document.getElementById('modal').style.display = 'none';
        }

        function filterNotifications(type) {
            const notifications = document.querySelectorAll('.notification');
            notifications.forEach(n => {
                if (type === 'unread' && !n.classList.contains('unread')) {
                    n.style.display = 'none';
                } else {
                    n.style.display = 'block';
                }
            });
            document.querySelectorAll('.notification-nav-buttons button').forEach(btn => btn.classList.remove('active'));
            document.querySelector(`.notification-nav-buttons button:nth-child(${type === 'all' ? 1 : 2})`).classList.add('active');
        }

        function markAllAsRead() {
            fetch('../functions/mark_notifications_read.php', {
                method: 'POST',
                headers: { 'X-CSRF-Token': csrfToken, 'Content-Type': 'application/json' },
                body: JSON.stringify({ adminId: <?php echo $_SESSION['admin_id']; ?> })
            })
            .then(response => response.json())
            .then(data => {
                if (data.success) {
                    document.querySelectorAll('.notification.unread').forEach(n => n.classList.remove('unread'));
                    document.querySelector('.notification-nav-buttons button:nth-child(2)').textContent = 'Unread (0)';
                    window.showAlert('success', 'Notifications Marked', 'All notifications marked as read.');
                } else {
                    window.showAlert('error', 'Failed', data.error);
                }
            })
            .catch(error => window.showAlert('error', 'Network Error', 'Failed to mark notifications as read.'));
        }

        document.addEventListener('click', function(e) {
            const userMenu = document.getElementById('user-menu');
            const userProfile = document.querySelector('.user-profile');
            if (!userProfile.contains(e.target) && !userMenu.contains(e.target)) {
                userMenu.style.display = 'none';
                userProfile.setAttribute('aria-expanded', 'false');
            }
        });

        // Simulate upgrade modal (remove if not needed)
        function handleUpgrade() {
            <?php if (!isSuperAdmin() && !hasPermission('manage_site_settings')): ?>
                window.showAlert('error', 'Permission Denied', 'You do not have permission to upgrade the system.');
                return;
            <?php endif; ?>
            if (confirm('Are you sure you want to upgrade to Version 4.5?')) {
                const modal = document.getElementById('upgrade-modal');
                modal.style.display = 'flex';
                let width = 0;
                const progress = document.getElementById('progress');
                const interval = setInterval(() => {
                    if (width >= 100) {
                        clearInterval(interval);
                        window.location.href = 'upgrade.php';
                    } else {
                        width += 2;
                        progress.style.width = width + '%';
                    }
                }, 50);
            }
        }
    </script>
</body>
</html>