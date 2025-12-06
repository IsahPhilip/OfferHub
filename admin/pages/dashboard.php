<?php
session_start();
require_once __DIR__ . '/../middleware/auth.php';
require_once __DIR__ . '/../functions/permissions.php';
require_once __DIR__ . '/../../functions/alert_helper.php';
require_once __DIR__ . '/../../config/config.php';

// Sanitize input function
function sanitizeInput($input) {
    return htmlspecialchars(trim($input), ENT_QUOTES, 'UTF-8');
}

// Fetch dashboard data with caching
function fetchDashboardData($conn) {
    $data = [
        'total_sales' => 0,
        'total_orders' => 0,
        'total_visitors' => 0,
        'active_users' => 0,
        'sales_change' => 0,
        'orders_change' => 0,
        'visitors_change' => 0,
        'revenue_data' => [],
        'order_data' => [],
        'revenue_labels' => [],
        'revenue_period' => 8,
        'categories' => [],
        'traffic_sources' => [],
        'traffic_by_page' => [],
        'traffic_by_campaign' => [],
        'recent_orders' => [],
        'category_filter' => '',
        'monthly_target' => ['target' => 0, 'achieved' => 0, 'percentage' => 0, 'last_month_percentage' => 0],
        'conversion_rate' => [
            'product_views' => 0,
            'add_to_cart' => 0,
            'proceed_to_checkout' => 0,
            'completed_purchases' => 0,
            'abandoned_carts' => 0
        ],
        'conversion_period' => 'week',
        'active_users_by_country' => []
    ];
    $cacheKey = 'dashboard_data_' . ($_SESSION['admin_id'] ?? 0);
    $cacheTTL = 60;

    if (extension_loaded('apcu') && apcu_exists($cacheKey)) {
        $cachedData = apcu_fetch($cacheKey);
        if ($cachedData !== false && is_array($cachedData)) {
            error_log("Cache hit for $cacheKey");
            return $cachedData;
        }
    }

    try {
        // Validate inputs
        $period = isset($_GET['revenue_period']) ? (int)$_GET['revenue_period'] : 8;
        $period = in_array($period, [8, 30, 60]) ? $period : 8;
        $convPeriod = isset($_GET['conversion_period']) ? sanitizeInput($_GET['conversion_period']) : 'week';
        $convPeriod = in_array($convPeriod, ['week', 'last_week', 'two_weeks']) ? $convPeriod : 'week';

        // Combined Total Sales, Orders, Visitors, Active Users, and Comparisons
        $query = "SELECT 
                    (SELECT SUM(total) FROM orders WHERE status = 'Delivered' AND archived = 0 AND createdAt >= DATE_SUB(NOW(), INTERVAL ? DAY)) as total_sales,
                    (SELECT COUNT(*) FROM orders WHERE archived = 0 AND createdAt >= DATE_SUB(NOW(), INTERVAL ? DAY)) as total_orders,
                    (SELECT SUM(visits) FROM traffic_logs WHERE createdAt >= DATE_SUB(NOW(), INTERVAL ? DAY)) as total_visitors,
                    (SELECT COUNT(DISTINCT userId) FROM users WHERE lastActive >= DATE_SUB(NOW(), INTERVAL 30 DAY) AND deletedAt IS NULL) as active_users,
                    (SELECT SUM(total) FROM orders WHERE status = 'Delivered' AND archived = 0 AND createdAt BETWEEN DATE_SUB(NOW(), INTERVAL ? DAY) AND DATE_SUB(NOW(), INTERVAL ? DAY)) as prev_sales,
                    (SELECT COUNT(*) FROM orders WHERE archived = 0 AND createdAt BETWEEN DATE_SUB(NOW(), INTERVAL ? DAY) AND DATE_SUB(NOW(), INTERVAL ? DAY)) as prev_orders,
                    (SELECT SUM(visits) FROM traffic_logs WHERE createdAt BETWEEN DATE_SUB(NOW(), INTERVAL ? DAY) AND DATE_SUB(NOW(), INTERVAL ? DAY)) as prev_visitors";
        $stmt = mysqli_prepare($conn, $query);
        if (!$stmt) {
            throw new Exception("Main query preparation failed");
        }
        $prevPeriodStart = $period + 7;
        $prevPeriodEnd = $period;
        mysqli_stmt_bind_param($stmt, 'iiiiiiiii', $period, $period, $period, $prevPeriodStart, $prevPeriodEnd, $prevPeriodStart, $prevPeriodEnd, $prevPeriodStart, $prevPeriodEnd);
        mysqli_stmt_execute($stmt);
        $result = mysqli_stmt_get_result($stmt);
        $row = mysqli_fetch_assoc($result) ?: [];
        $data['total_sales'] = $row['total_sales'] ?? 0;
        $data['total_orders'] = $row['total_orders'] ?? 0;
        $data['total_visitors'] = $row['total_visitors'] ?? 0;
        $data['active_users'] = $row['active_users'] ?? 0;
        $data['sales_change'] = ($row['total_sales'] && $row['prev_sales']) ? (($row['total_sales'] - $row['prev_sales']) / $row['prev_sales'] * 100) : 0;
        $data['orders_change'] = ($row['total_orders'] && $row['prev_orders']) ? (($row['total_orders'] - $row['prev_orders']) / $row['prev_orders'] * 100) : 0;
        $data['visitors_change'] = ($row['total_visitors'] && $row['prev_visitors']) ? (($row['total_visitors'] - $row['prev_visitors']) / $row['prev_visitors'] * 100) : 0;
        mysqli_stmt_close($stmt);

        // Revenue Analytics
        $query = "SELECT DATE(createdAt) as date, SUM(total) as revenue, COUNT(*) as orders 
                  FROM orders 
                  WHERE createdAt >= DATE_SUB(NOW(), INTERVAL ? DAY) AND archived = 0 
                  GROUP BY DATE(createdAt) 
                  ORDER BY createdAt ASC";
        $stmt = mysqli_prepare($conn, $query);
        if (!$stmt) {
            throw new Exception("Revenue query preparation failed");
        }
        mysqli_stmt_bind_param($stmt, 'i', $period);
        mysqli_stmt_execute($stmt);
        $result = mysqli_stmt_get_result($stmt);
        while ($row = mysqli_fetch_assoc($result)) {
            $data['revenue_labels'][] = date('d M', strtotime($row['date']));
            $data['revenue_data'][] = (float)$row['revenue'];
            $data['order_data'][] = (int)$row['orders'];
        }
        mysqli_stmt_close($stmt);
        $data['revenue_period'] = $period;

        // Top Categories
        $query = "SELECT c.categoryName, SUM(oi.subtotal) as sales 
                  FROM order_items oi 
                  JOIN orders o ON oi.orderId = o.orderId 
                  JOIN products p ON oi.productId = p.productId 
                  JOIN categories c ON p.categoryId = c.categoryId 
                  WHERE o.archived = 0 
                  GROUP BY c.categoryId 
                  ORDER BY sales DESC 
                  LIMIT 4";
        $stmt = mysqli_prepare($conn, $query);
        if (!$stmt) {
            throw new Exception("Categories query preparation failed");
        }
        mysqli_stmt_execute($stmt);
        $result = mysqli_stmt_get_result($stmt);
        while ($row = mysqli_fetch_assoc($result)) {
            $data['categories'][] = [
                'categoryName' => $row['categoryName'],
                'sales' => (float)$row['sales']
            ];
        }
        mysqli_stmt_close($stmt);

        // Traffic Sources
        $query = "SELECT source, SUM(visits) as visits 
                  FROM traffic_logs 
                  GROUP BY source 
                  ORDER BY visits DESC 
                  LIMIT 5";
        $stmt = mysqli_prepare($conn, $query);
        if (!$stmt) {
            throw new Exception("Traffic sources query preparation failed");
        }
        mysqli_stmt_execute($stmt);
        $result = mysqli_stmt_get_result($stmt);
        while ($row = mysqli_fetch_assoc($result)) {
            $data['traffic_sources'][] = [
                'source' => $row['source'] ?: 'Direct',
                'visits' => (int)$row['visits'],
                'percentage' => ($data['total_visitors'] > 0) ? ($row['visits'] / $data['total_visitors'] * 100) : 0
            ];
        }
        mysqli_stmt_close($stmt);

        // Traffic by Page
        $query = "SELECT source AS page, SUM(visits) as visits 
                  FROM traffic_logs 
                  WHERE createdAt >= DATE_SUB(NOW(), INTERVAL ? DAY)
                  GROUP BY source 
                  ORDER BY visits DESC 
                  LIMIT 5";
        $stmt = mysqli_prepare($conn, $query);
        if (!$stmt) {
            throw new Exception("Traffic by page query preparation failed");
        }
        mysqli_stmt_bind_param($stmt, 'i', $period);
        mysqli_stmt_execute($stmt);
        $result = mysqli_stmt_get_result($stmt);
        while ($row = mysqli_fetch_assoc($result)) {
            $data['traffic_by_page'][] = [
                'page' => $row['page'],
                'visits' => (int)$row['visits'],
                'percentage' => ($data['total_visitors'] > 0) ? ($row['visits'] / $data['total_visitors'] * 100) : 0
            ];
        }
        mysqli_stmt_close($stmt);

        // Traffic by Campaign
        $query = "SELECT campaignId AS campaign, SUM(visits) as visits 
                  FROM traffic_logs 
                  WHERE campaignId IS NOT NULL AND createdAt >= DATE_SUB(NOW(), INTERVAL ? DAY)
                  GROUP BY campaignId 
                  ORDER BY visits DESC 
                  LIMIT 5";
        $stmt = mysqli_prepare($conn, $query);
        if (!$stmt) {
            throw new Exception("Traffic by campaign query preparation failed");
        }
        mysqli_stmt_bind_param($stmt, 'i', $period);
        mysqli_stmt_execute($stmt);
        $result = mysqli_stmt_get_result($stmt);
        while ($row = mysqli_fetch_assoc($result)) {
            $data['traffic_by_campaign'][] = [
                'campaign' => $row['campaign'],
                'visits' => (int)$row['visits'],
                'percentage' => ($data['total_visitors'] > 0) ? ($row['visits'] / $data['total_visitors'] * 100) : 0
            ];
        }
        mysqli_stmt_close($stmt);

        // Recent Orders
        $categoryFilter = isset($_GET['category_filter']) ? sanitizeInput($_GET['category_filter']) : '';
        $where = $categoryFilter ? "AND c.categoryName = ?" : '';
        $query = "SELECT o.orderId, u.userName as customer_name, u.userImage, 
                         GROUP_CONCAT(p.name SEPARATOR ', ') as product_name, 
                         SUM(oi.quantity) as quantity, o.total, o.status, 
                         (SELECT imageURL FROM product_images pi 
                          WHERE pi.productId = (SELECT productId FROM order_items oi2 WHERE oi2.orderId = o.orderId LIMIT 1) 
                          AND pi.isMain = 1 LIMIT 1) as imageURL
                  FROM orders o 
                  JOIN order_items oi ON o.orderId = oi.orderId 
                  JOIN users u ON o.userId = u.userId 
                  JOIN products p ON oi.productId = p.productId 
                  JOIN categories c ON p.categoryId = c.categoryId 
                  WHERE o.archived = 0 AND u.deletedAt IS NULL $where 
                  GROUP BY o.orderId
                  ORDER BY o.createdAt DESC 
                  LIMIT 5";
        $stmt = mysqli_prepare($conn, $query);
        if (!$stmt) {
            throw new Exception("Recent orders query preparation failed");
        }
        if ($categoryFilter) {
            mysqli_stmt_bind_param($stmt, 's', $categoryFilter);
        }
        mysqli_stmt_execute($stmt);
        $result = mysqli_stmt_get_result($stmt);
        while ($row = mysqli_fetch_assoc($result)) {
            $data['recent_orders'][] = $row;
        }
        mysqli_stmt_close($stmt);
        $data['category_filter'] = $categoryFilter;

        // Monthly Target
        $query = "SELECT target_amount, achieved_amount FROM monthly_targets WHERE month = DATE_FORMAT(NOW(), '%Y-%m') AND (adminId = ? OR adminId IS NULL)";
        $stmt = mysqli_prepare($conn, $query);
        if (!$stmt) {
            throw new Exception("Monthly target query preparation failed");
        }
        mysqli_stmt_bind_param($stmt, 'i', $_SESSION['admin_id']);
        mysqli_stmt_execute($stmt);
        $result = mysqli_stmt_get_result($stmt);
        $target = mysqli_fetch_assoc($result) ?: ['target_amount' => 0, 'achieved_amount' => 0];
        $data['monthly_target'] = [
            'target' => (float)$target['target_amount'],
            'achieved' => (float)$target['achieved_amount'],
            'percentage' => ($target['target_amount'] > 0) ? ($target['achieved_amount'] / $target['target_amount'] * 100) : 0
        ];
        mysqli_stmt_close($stmt);

        // Last Month Comparison
        $query = "SELECT achieved_amount FROM monthly_targets WHERE month = DATE_FORMAT(DATE_SUB(NOW(), INTERVAL 1 MONTH), '%Y-%m')";
        $stmt = mysqli_prepare($conn, $query);
        if (!$stmt) {
            throw new Exception("Last month query preparation failed");
        }
        mysqli_stmt_execute($stmt);
        $result = mysqli_stmt_get_result($stmt);
        $lastMonth = mysqli_fetch_assoc($result) ?: ['achieved_amount' => 0];
        $data['monthly_target']['last_month_percentage'] = ($lastMonth['achieved_amount'] > 0) 
            ? (($data['monthly_target']['achieved'] - $lastMonth['achieved_amount']) / $lastMonth['achieved_amount'] * 100) 
            : 0;
        mysqli_stmt_close($stmt);

        // Conversion Rate
        $interval = $convPeriod === 'week' ? 7 : ($convPeriod === 'last_week' ? 14 : 21);
        $offset = $convPeriod === 'week' ? 0 : ($convPeriod === 'last_week' ? 7 : 14);
        $query = "SELECT stage, COUNT(*) as count 
                  FROM conversion_funnel 
                  WHERE createdAt >= DATE_SUB(NOW(), INTERVAL ? DAY) 
                  AND createdAt < DATE_SUB(NOW(), INTERVAL ? DAY) 
                  GROUP BY stage";
        $stmt = mysqli_prepare($conn, $query);
        if (!$stmt) {
            throw new Exception("Conversion rate query preparation failed");
        }
        mysqli_stmt_bind_param($stmt, 'ii', $interval, $offset);
        mysqli_stmt_execute($stmt);
        $result = mysqli_stmt_get_result($stmt);
        while ($row = mysqli_fetch_assoc($result)) {
            if (in_array($row['stage'], array_keys($data['conversion_rate']))) {
                $data['conversion_rate'][$row['stage']] = (int)$row['count'];
            }
        }
        mysqli_stmt_close($stmt);
        $data['conversion_period'] = $convPeriod;

        // Active Users by Country
        $query = "SELECT country, COUNT(*) as user_count 
                  FROM users 
                  WHERE lastActive >= DATE_SUB(NOW(), INTERVAL 30 DAY) AND deletedAt IS NULL 
                  GROUP BY country 
                  ORDER BY user_count DESC 
                  LIMIT 4";
        $stmt = mysqli_prepare($conn, $query);
        if (!$stmt) {
            throw new Exception("Active users query preparation failed");
        }
        mysqli_stmt_execute($stmt);
        $result = mysqli_stmt_get_result($stmt);
        while ($row = mysqli_fetch_assoc($result)) {
            $data['active_users_by_country'][] = [
                'country' => $row['country'] ?: 'Unknown',
                'users' => (int)$row['user_count'],
                'percentage' => ($data['active_users'] > 0) ? ($row['user_count'] / $data['active_users'] * 100) : 0
            ];
        }
        mysqli_stmt_close($stmt);

        if (extension_loaded('apcu')) {
            apcu_store($cacheKey, $data, $cacheTTL);
            error_log("Cached data for $cacheKey");
        }
    } catch (Exception $e) {
        error_log("fetchDashboardData error: " . $e->getMessage());
        setAlert('error', 'Data Fetch Error', 'Failed to load dashboard data. Please try again.');
    }

    return $data;
}

$data = fetchDashboardData($conn);

// Fetch notification settings
$settings = [];
$mutedCategories = [];
$unreadCount = 0;
if (isset($settings['in_app_notifications']) && $settings['in_app_notifications']) {
    $query = "SELECT mutedCategories FROM admin_settings WHERE adminId = ?";
    $stmt = mysqli_prepare($conn, $query);
    mysqli_stmt_bind_param($stmt, 'i', $_SESSION['admin_id']);
    mysqli_stmt_execute($stmt);
    $result = mysqli_stmt_get_result($stmt);
    $settingsRow = mysqli_fetch_assoc($result);
    $mutedCategories = $settingsRow && $settingsRow['mutedCategories'] ? json_decode($settingsRow['mutedCategories'], true) : [];
    mysqli_stmt_close($stmt);

    $params = [$_SESSION['admin_id']];
    $types = 'i';
    $mutedPlaceholders = '';
    if (!empty($mutedCategories)) {
        $mutedPlaceholders = implode(',', array_fill(0, count($mutedCategories), '?'));
        $params = array_merge($params, $mutedCategories);
        $types .= str_repeat('s', count($mutedCategories));
    }
    $query = "SELECT id, type, title, message, is_read, createdAt
              FROM admin_notifications
              WHERE adminId = ?";
    if ($mutedPlaceholders) {
        $query .= " AND type NOT IN ($mutedPlaceholders)";
    }
    $query .= " ORDER BY createdAt DESC LIMIT 20";
    $stmt = mysqli_prepare($conn, $query);
    call_user_func_array([$stmt, 'bind_param'], array_merge([$types], array_map('strval', $params)));
    mysqli_stmt_execute($stmt);
    $result = mysqli_stmt_get_result($stmt);
    $notifications = $result->fetch_all(MYSQLI_ASSOC);
    mysqli_stmt_close($stmt);

    foreach ($notifications as $n) {
        if (!$n['is_read']) {
            $unreadCount++;
        }
    }
}

// Fetch current admin profile
$adminQuery = "SELECT adminId, adminName, email, phoneNumber, adminImage, role, permissions FROM admin WHERE adminId = ?";
$stmt = mysqli_prepare($conn, $adminQuery);
if ($stmt) {
    mysqli_stmt_bind_param($stmt, 'i', $_SESSION['admin_id']);
    mysqli_stmt_execute($stmt);
    $admin = mysqli_stmt_get_result($stmt)->fetch_assoc();
    mysqli_stmt_close($stmt);
} else {
    error_log("Admin query preparation failed.");
    setAlert('error', 'Profile Error', 'Failed to load admin profile.');
    header('Location: ../../admin/login.php');
    exit;
}
$permissions = $admin['permissions'] ? json_decode($admin['permissions'], true) : [];

// Clear cache if requested
if (isset($_GET['clear_cache']) && (isSuperAdmin() || hasPermission('manage_site_settings'))) {
    if (extension_loaded('apcu')) {
        apcu_clear_cache();
        error_log("Cache cleared by admin ID {$_SESSION['admin_id']}");
        setAlert('success', 'Cache Cleared', 'Dashboard cache has been cleared successfully.');
        header('Location: dashboard.php');
        exit;
    }
}

$currentPage = 'dashboard.php';
?>

<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Admin Dashboard - OfferHub</title>
    <link rel="stylesheet" href="../../admin/assets/css/style.css">
    <link href="https://unpkg.com/boxicons@2.1.2/css/boxicons.min.css" rel="stylesheet">
    <script src="https://cdn.jsdelivr.net/npm/chart.js"></script>
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.0.0/css/all.min.css">
    <script src="../../admin/assets/js/main.js"></script>
    <style>
        #chartValue {
            position: absolute;
            top: 50%;
            left: 50%;
            transform: translate(-50%, -50%);
            text-align: center;
        }
        #chartValue p {
            color: var(--w3);
            font-size: 14px;
        }
        #chartValue h4 {
            color: var(--w4);
            font-size: 20px;
            font-weight: bold;
        }
        .legend {
            margin-top: 20px;
            text-align: left;
        }
        .legend-item {
            display: flex;
            align-items: center;
            margin-bottom: 8px;
        }
        .legend-color {
            width: 12px;
            height: 12px;
            margin-right: 8px;
            border-radius: 50%;
        }
        .legend-label {
            flex: 1;
            font-size: 14px;
        }
        .legend-value {
            font-size: 14px;
        }
        .loading-spinner {
            border: 4px solid #f3f3f3;
            border-top: 4px solid #FF7811;
            border-radius: 50%;
            width: 24px;
            height: 24px;
            animation: spin 1s linear infinite;
            margin: 0 auto;
        }
        @keyframes spin {
            0% { transform: rotate(0deg); }
            100% { transform: rotate(360deg); }
        }
        .traffic-breakdown {
            margin-top: 20px;
        }
        .traffic-breakdown .section-header {
            display: flex;
            justify-content: space-between;
            align-items: center;
        }
        .traffic-breakdown .section-body {
            padding: 20px;
        }
        .no-data {
            text-align: center;
            color: var(--w3);
            padding: 20px;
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
                <h1>Dashboard</h1>
                <div class="header-tools">
                    <div class="searchbar-container">
                        <input type="search" placeholder="Search products, orders, users..." id="global-search" aria-label="Search products, orders, or users">
                        <i class='bx bx-search'></i>
                    </div>
                    <div class="header-action">
                        <a href="#" class="admin-message" aria-label="View messages"><i class='bx bx-message-square-dots'></i></a>
                        <button class="admin-notification-btn" onclick="openNotificationModal()" aria-label="Open notifications, <?php echo $unreadCount; ?> unread">
                            <i class='bx bx-bell'></i>
                            <?php if ($unreadCount > 0): ?>
                                <span class="notification-count"><?php echo $unreadCount; ?></span>
                            <?php endif; ?>
                        </button>
                        <div id="modal" class="notification-modal" style="display: none;" role="dialog" aria-labelledby="notification-modal-title">
                            <div class="modal-content">
                                <div class="modal-header">
                                    <div class="modal-title">
                                        <h4 id="notification-modal-title">Notifications</h4>
                                        <p>Stay updated with your latest notifications</p>
                                    </div>
                                    <div class="modal-close-btns">
                                        <a href="notifications.php" class="expand-modal" aria-label="Expand notifications"><i class='bx bx-expand'></i></a>
                                        <button class="close-modal" onclick="closeNotificationModal()" aria-label="Close notifications">×</button>
                                    </div>
                                </div>
                                <div class="notification-nav">
                                    <div class="notification-nav-buttons">
                                        <button class="active" aria-label="View all notifications">All</button>
                                        <button aria-label="View unread notifications">Unread (<?php echo $unreadCount; ?>)</button>
                                    </div>
                                    <div class="notification-nav-actions">
                                        <button onclick="markAllAsRead()" aria-label="Mark all notifications as read"><i class='bx bx-check-double'></i> Mark all as read</button>
                                    </div>
                                </div>
                                <div class="modal-body">
                                    <div class="notification-list">
                                        <p class="list-title">Today</p>
                                        <?php if (empty($notifications)): ?>
                                            <p>No notifications to display.</p>
                                        <?php else: ?>
                                            <?php foreach ($notifications as $n): ?>
                                                <div class="notification <?php echo $n['is_read'] ? '' : 'unread'; ?>">
                                                    <div class="notification-icon">
                                                        <i class='bx bx-<?php
                                                            switch ($n['type']) {
                                                                case 'user': echo 'user'; break;
                                                                case 'order': echo 'cart'; break;
                                                                case 'product': echo 'box'; break;
                                                                case 'system': echo 'cog'; break;
                                                                default: echo 'info-circle';
                                                            }
                                                        ?>'></i>
                                                    </div>
                                                    <div class="notification-text">
                                                        <h4 class="text"><?php echo htmlspecialchars($n['title']); ?></h4>
                                                        <p><?php echo htmlspecialchars($n['message']); ?></p>
                                                        <p class="date"><?php echo date('F d, Y | h:i A', strtotime($n['createdAt'])); ?></p>
                                                    </div>
                                                </div>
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
                    <div class="user-profile" onclick="toggleUserMenu()" tabindex="0" aria-label="Toggle user menu">
                        <img src="<?php echo htmlspecialchars($admin['adminImage'] ?: '../../admin/assets/icons/default-admin.png'); ?>" alt="Admin profile image">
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

            <div class="panels">
                <div class="middle-panel">
                    <div class="metric-card-section">
                        <div class="metric-card" title="Total sales from delivered orders in the selected period">
                            <div class="card-header">
                                <h4>Total Sales</h4>
                                <div class="card-icon">
                                    <i class='bx bx-dollar-circle'></i>
                                </div>
                            </div>
                            <div class="card-body">
                                <h2 id="totalSales"><?php echo number_format($data['total_sales'] ?? 0, 2); ?></h2>
                                <div class="stats">
                                    <p class="stats <?php echo $data['sales_change'] >= 0 ? 'up' : 'down'; ?>">
                                        <?php echo number_format(abs($data['sales_change']), 2); ?>%
                                    </p>
                                    <strong>from last period</strong>
                                </div>
                            </div>
                        </div>
                        <div class="metric-card" title="Total number of orders placed in the selected period">
                            <div class="card-header">
                                <h4>Total Orders</h4>
                                <div class="card-icon">
                                    <i class='bx bx-cart'></i>
                                </div>
                            </div>
                            <div class="card-body">
                                <h2 id="totalOrders"><?php echo number_format($data['total_orders'] ?? 0); ?></h2>
                                <div class="stats">
                                    <p class="stats <?php echo $data['orders_change'] >= 0 ? 'up' : 'down'; ?>">
                                        <?php echo number_format(abs($data['orders_change']), 2); ?>%
                                    </p>
                                    <strong>from last period</strong>
                                </div>
                            </div>
                        </div>
                        <div class="metric-card" title="Total website visitors in the selected period">
                            <div class="card-header">
                                <h4>Total Visitors</h4>
                                <div class="card-icon">
                                    <i class='bx bx-user-circle'></i>
                                </div>
                            </div>
                            <div class="card-body">
                                <h2 id="totalVisitors"><?php echo number_format($data['total_visitors'] ?? 0); ?></h2>
                                <div class="stats">
                                    <p class="stats <?php echo $data['visitors_change'] >= 0 ? 'up' : 'down'; ?>">
                                        <?php echo number_format(abs($data['visitors_change']), 2); ?>%
                                    </p>
                                    <strong>from last period</strong>
                                </div>
                            </div>
                        </div>
                    </div>
                    <div class="m-panel-content">
                        <div class="revenue-analytics">
                            <div class="section-header">
                                <h4>Revenue Analytics</h4>
                                <div style="display: flex; gap: 10px;">
                                    <select name="revenue_period" id="revenue_period" onchange="updateDashboardUrl()" aria-label="Select revenue period">
                                        <option value="8" <?php echo ($data['revenue_period'] ?? 8) == 8 ? 'selected' : ''; ?>>Last 8 Days</option>
                                        <option value="30" <?php echo ($data['revenue_period'] ?? 8) == 30 ? 'selected' : ''; ?>>Last 30 Days</option>
                                        <option value="60" <?php echo ($data['revenue_period'] ?? 8) == 60 ? 'selected' : ''; ?>>Last 60 Days</option>
                                    </select>
                                    <button onclick="refreshData()" aria-label="Refresh dashboard data"><i class='bx bx-refresh'></i></button>
                                </div>
                            </div>
                            <div class="section-body">
                                <?php if (empty($data['revenue_data'])): ?>
                                    <p class="no-data">No revenue data available for the selected period.</p>
                                <?php else: ?>
                                    <canvas id="revenueChart" height="300"></canvas>
                                <?php endif; ?>
                            </div>
                        </div>

                        <!-- Monthly Target -->
                        <div class="monthly-target">
                            <div class="section-header">
                                <h4>Monthly Target</h4>
                                <div class="dropdown-container">
                                    <button class="dropdown-toggle" onclick="toggleDropdown(this)" aria-expanded="false" aria-label="Toggle monthly target options">
                                        <i class='bx bx-dots-horizontal-rounded'></i>
                                    </button>
                                    <div class="dropdown-menu" style="display: none;">
                                        <ul>
                                            <li><a href="#" onclick="editMonthlyTarget()">Edit Target</a></li>
                                            <li><a href="reports.php?section=monthly_target">View Details</a></li>
                                            <li><a href="#" onclick="deleteMonthlyTarget()">Delete Target</a></li>
                                        </ul>
                                    </div>
                                </div>
                            </div>
                            <div class="section-body">
                                <?php if ($data['monthly_target']['target'] == 0): ?>
                                    <p class="no-data">No monthly target set for <?php echo date('F Y'); ?>. <a href="#" onclick="editMonthlyTarget()">Set Target</a></p>
                                <?php else: ?>
                                    <div style="position: relative; display: flex; justify-content: center; margin: 0; height: 150px; width:100%;">
                                        <canvas id="monthlyChart"></canvas>
                                        <div id="chartValue" style="margin-top: 25px;">
                                            <h4><?php echo number_format($data['monthly_target']['percentage'] ?? 0, 0); ?>%</h4>
                                            <p style="font-size: 12px;"><span style="color: var(--green);"><?php echo number_format($data['monthly_target']['last_month_percentage'] ?? 0, 2); ?>%</span> from last month</p>
                                        </div>
                                    </div>
                                    <div style="text-align: center; font-size: 14px; color: var(--w3);">
                                        <h4>Great Progress! 🚀</h4>
                                        <p>Our achievement increased by <span style="color: var(--orange);">$<?php echo number_format(($data['monthly_target']['achieved'] ?? 0) - (($data['monthly_target']['achieved'] ?? 0) / (1 + ($data['monthly_target']['last_month_percentage'] ?? 0)/100)), 0); ?></span>,<br>
                                        let's reach 100% next month.</p>
                                    </div>
                                    <div style="display: flex; justify-content: space-between; margin-top: 5px;">
                                        <div style="background: var(--orange-light-5); border-radius: .5rem 0 0 .5rem; width: 50%; text-align: center;">
                                            <p style="font-size: 13px; color: var(--w3);">Target</p>
                                            <p style="font-weight: bold;">$<?php echo number_format($data['monthly_target']['target'] ?? 0, 0); ?></p>
                                        </div>
                                        <div style="background: var(--orange-light-5); border-left: 1px solid #cacaca; border-radius: 0 .5rem .5rem 0; width: 50%; text-align: center;">
                                            <p style="font-size: 13px; color: var(--w3);">Revenue</p>
                                            <p style="font-weight: bold;">$<?php echo number_format($data['monthly_target']['achieved'] ?? 0, 0); ?></p>
                                        </div>
                                    </div>
                                <?php endif; ?>
                            </div>
                            <!-- Set/Edit Target Modal -->
                            <div id="set-target-modal" class="modal" style="display: none;" role="dialog" aria-labelledby="set-target-modal-title">
                                <div class="modal-content">
                                    <div class="modal-header">
                                        <h4 id="set-target-modal-title">Set Monthly Target</h4>
                                        <button onclick="closeSetTargetModal()" aria-label="Close set target modal">Close</button>
                                    </div>
                                    <div class="modal-body">
                                        <form id="set-target-form">
                                            <div class="form-group">
                                                <label for="target-month">Month</label>
                                                <input type="month" id="target-month" name="month" value="<?php echo date('Y-m'); ?>" required>
                                            </div>
                                            <div class="form-group">
                                                <label for="target-amount">Target Amount ($)</label>
                                                <input type="number" id="target-amount" name="target_amount" step="0.01" min="0" required>
                                            </div>
                                            <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($_SESSION['csrf_token']); ?>">
                                            <button type="submit" aria-label="Save monthly target">Save Target</button>
                                        </form>
                                        <div class="loading-spinner" id="set-target-spinner" style="display: none;"></div>
                                    </div>
                                </div>
                            </div>

                            <!-- Delete Target Confirmation Modal -->
                            <div id="delete-target-modal" class="modal" style="display: none;" role="dialog" aria-labelledby="delete-target-modal-title">
                                <div class="modal-content">
                                    <div class="modal-header">
                                        <h4 id="delete-target-modal-title">Delete Monthly Target</h4>
                                        <button onclick="closeDeleteTargetModal()" aria-label="Close delete target modal">Close</button>
                                    </div>
                                    <div class="modal-body">
                                        <p>Are you sure you want to delete the monthly target for <span id="delete-target-month"><?php echo date('F Y'); ?></span>?</p>
                                        <form id="delete-target-form">
                                            <input type="hidden" name="month" id="delete-target-month-input" value="<?php echo date('Y-m'); ?>">
                                            <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($_SESSION['csrf_token']); ?>">
                                            <button type="submit" style="background: var(--red); color: var(--white);" aria-label="Confirm delete monthly target">Delete</button>
                                            <button type="button" onclick="closeDeleteTargetModal()" style="background: var(--gray); color: var(--white);" aria-label="Cancel delete">Cancel</button>
                                        </form>
                                        <div class="loading-spinner" id="delete-target-spinner" style="display: none;"></div>
                                    </div>
                                </div>
                            </div>
                        </div>
                    </div>
                    <div class="m-panel-content">
                        <div class="active-users">
                            <div class="section-header">
                                <h4>Active Users</h4>
                                <div class="dropdown-container">
                                    <button class="dropdown-toggle" onclick="toggleDropdown(this)" aria-expanded="false" aria-label="Toggle active users options">
                                        <i class='bx bx-dots-horizontal-rounded'></i>
                                    </button>
                                    <div class="dropdown-menu" style="display: none;">
                                        <ul>
                                            <li><a href="reports.php?section=active_users">View Analytics</a></li>
                                            <li><a href="#" onclick="exportActiveUsers()">Export Data</a></li>
                                            <li><a href="customers.php">Manage Users</a></li>
                                        </ul>
                                    </div>
                                </div>
                            </div>
                            <div class="section-body">
                                <div>
                                    <div style="display: flex; align-items: center; justify-content: space-between;">
                                        <div>
                                            <h2><span id="activeUsers"><?php echo number_format($data['active_users'] ?? 0); ?></span></h2>
                                            <p style="font-size: 12px; color: var(--w3);">Users</p>
                                        </div>
                                        <div>
                                            <span class="status green" style="color: var(--green);">+6.02%</span>
                                            <p style="font-size: 12px; color: var(--w3);">from last month</p>
                                        </div>
                                    </div>
                                    <div style="display: flex; flex-direction: column; gap: .7rem; font-size: 14px; color: var(--w3); margin-top: 20px;">
                                        <?php if (!empty($data['active_users_by_country'])): ?>
                                            <?php foreach ($data['active_users_by_country'] as $country): ?>
                                                <div>
                                                    <p><?php echo htmlspecialchars($country['country'] ?? 'Unknown'); ?> <span style="float:right; font-weight: 600; color: var(--w4);"><?php echo number_format($country['percentage'] ?? 0, 1); ?>%</span></p>
                                                    <div style="background: var(--orange-light-6); height: 6px; border-radius: 5px;">
                                                        <div style="width:<?php echo $country['percentage'] ?? 0; ?>%; background: var(--orange); height:6px; border-radius:5px;"></div>
                                                    </div>
                                                </div>
                                            <?php endforeach; ?>
                                        <?php else: ?>
                                            <p class="no-data">No active users data available.</p>
                                        <?php endif; ?>
                                    </div>
                                </div>
                            </div>
                        </div>
                        <div class="conversion-rate">
                            <div class="section-header">
                                <h4>Conversion Rate</h4>
                                <select name="conversion_period" id="conversion_period" onchange="updateDashboardUrl()" aria-label="Select conversion period">
                                    <option value="week" <?php echo ($data['conversion_period'] ?? 'week') == 'week' ? 'selected' : ''; ?>>This Week</option>
                                    <option value="last_week" <?php echo ($data['conversion_period'] ?? 'week') == 'last_week' ? 'selected' : ''; ?>>Last Week</option>
                                    <option value="two_weeks" <?php echo ($data['conversion_period'] ?? 'week') == 'two_weeks' ? 'selected' : ''; ?>>2 Weeks ago</option>
                                </select>
                            </div>
                            <div class="section-body">
                                <?php if (array_sum($data['conversion_rate']) === 0): ?>
                                    <p class="no-data">No conversion data available for the selected period.</p>
                                <?php else: ?>
                                    <canvas id="conversionRateChart" height="200"></canvas>
                                <?php endif; ?>
                            </div>
                        </div>
                    </div>

                    <!-- Traffic Breakdown -->
                    <div class="traffic-breakdown">
                        <div class="section-header">
                            <h4>Traffic Breakdown</h4>
                            <div class="dropdown-container">
                                <button class="dropdown-toggle" onclick="toggleDropdown(this)" aria-expanded="false" aria-label="Toggle traffic breakdown options">
                                    <i class='bx bx-dots-horizontal-rounded'></i>
                                </button>
                                <div class="dropdown-menu" style="display: none;">
                                    <ul>
                                        <li><a href="reports.php?section=traffic_breakdown">View Details</a></li>
                                        <li><a href="#" onclick="exportTrafficBreakdown()">Export Data</a></li>
                                        <li><a href="campaigns.php">Manage Campaigns</a></li>
                                    </ul>
                                </div>
                            </div>
                        </div>
                        <div class="section-body">
                            <h5>Visits by Source</h5>
                            <?php if (empty($data['traffic_by_page'])): ?>
                                <p class="no-data">No traffic source data available.</p>
                            <?php else: ?>
                                <canvas id="trafficByPageChart" height="150"></canvas>
                            <?php endif; ?>
                            <h5 style="margin-top: 20px;">Visits by Campaign</h5>
                            <?php if (empty($data['traffic_by_campaign'])): ?>
                                <p class="no-data">No campaign data available.</p>
                            <?php else: ?>
                                <canvas id="trafficByCampaignChart" height="150"></canvas>
                                <div class="legend">
                                    <?php $traffic_colors = ['#FF7811', '#FFA366', '#FFB380', '#FFC199', '#FFD1B3']; ?>
                                    <?php foreach ($data['traffic_by_campaign'] as $index => $campaign): ?>
                                        <div class="legend-item">
                                            <div class="legend-color" style="background-color: <?php echo $traffic_colors[$index]; ?>;"></div>
                                            <div class="legend-label"><?php echo htmlspecialchars($campaign['campaign']); ?></div>
                                            <div class="legend-value"><strong><?php echo number_format($campaign['visits']); ?> (<?php echo number_format($campaign['percentage'], 1); ?>%)</strong></div>
                                        </div>
                                    <?php endforeach; ?>
                                </div>
                            <?php endif; ?>
                        </div>
                    </div>

                    <!-- Recent Orders -->
                    <div class="table-container">
                        <div class="section-header">
                            <h4>Recent Orders</h4>
                            <div class="table-tools">
                                <div class="searchbar-container">
                                    <i class='bx bx-search'></i>
                                    <input type="search" placeholder="Search order" id="order-search" aria-label="Search orders by ID, customer, or product">
                                </div>
                                <select name="category_filter" id="category_filter" onchange="updateDashboardUrl()" aria-label="Filter orders by category">
                                    <option value="">All Categories</option>
                                    <?php if (!empty($data['categories'])): ?>
                                        <?php foreach ($data['categories'] as $category): ?>
                                            <option value="<?php echo htmlspecialchars($category['categoryName'] ?? ''); ?>" <?php echo ($data['category_filter'] ?? '') == ($category['categoryName'] ?? '') ? 'selected' : ''; ?>><?php echo htmlspecialchars($category['categoryName'] ?? ''); ?></option>
                                        <?php endforeach; ?>
                                    <?php endif; ?>
                                </select>
                            </div>
                        </div>
                        <div class="section-body">
                            <table>
                                <thead>
                                    <tr>
                                        <th>Order ID</th>
                                        <th>Customer</th>
                                        <th>Product(s)</th>
                                        <th>Quantity</th>
                                        <th>Total</th>
                                        <th>Status</th>
                                    </tr>
                                </thead>
                                <tbody id="order-table-body">
                                    <?php if (!empty($data['recent_orders'])): ?>
                                        <?php foreach ($data['recent_orders'] as $order): ?>
                                            <tr>
                                                <td><?php echo htmlspecialchars($order['orderId'] ?? ''); ?></td>
                                                <td>
                                                    <div style="display: flex; align-items: center; gap: .5rem;">
                                                        <img src="<?php echo htmlspecialchars($order['userImage'] ?? '/public/assets/images/default-user.png'); ?>" alt="Customer image" style="width: 30px; height: 30px; border-radius: 50%;">
                                                        <span><?php echo htmlspecialchars($order['customer_name'] ?? ''); ?></span>
                                                    </div>
                                                </td>
                                                <td>
                                                    <div style="display: flex; align-items: center; gap: .5rem;">
                                                        <img src="<?php echo htmlspecialchars($order['imageURL'] ?? '/public/assets/images/default-product.png'); ?>" alt="Product image" style="width: 30px; height: 30px;">
                                                        <span><?php echo htmlspecialchars(substr($order['product_name'], 0, 50) . (strlen($order['product_name']) > 50 ? '...' : '')); ?></span>
                                                    </div>
                                                </td>
                                                <td><?php echo htmlspecialchars($order['quantity'] ?? 0); ?></td>
                                                <td>$<?php echo number_format($order['total'] ?? 0, 2); ?></td>
                                                <td>
                                                    <span class="status <?php echo strtolower($order['status'] ?? 'pending'); ?>">
                                                        <?php echo htmlspecialchars($order['status'] ?? 'Pending'); ?>
                                                    </span>
                                                </td>
                                            </tr>
                                        <?php endforeach; ?>
                                    <?php else: ?>
                                        <tr>
                                            <td colspan="6">No recent orders available.</td>
                                        </tr>
                                    <?php endif; ?>
                                </tbody>
                            </table>
                        </div>
                    </div>
                </div>

                <div class="right-panel">
                    <div class="top-categories">
                        <div class="section-header">
                            <h4>Top Categories</h4>
                            <a href="categories.php">See All</a>
                        </div>
                        <div class="section-body">
                            <?php if (empty($data['categories'])): ?>
                                <p class="no-data">No categories data available.</p>
                            <?php else: ?>
                                <div style="position: relative; display: flex; justify-content: center; margin: 0; height: 200px; width:100%;">
                                    <canvas id="categoryChart"></canvas>
                                    <div id="chartValue">
                                        <p>Total Sales</p>
                                        <h4>$<?php echo number_format(!empty($data['categories']) ? array_sum(array_column($data['categories'], 'sales')) : 0, 0); ?></h4>
                                    </div>
                                </div>
                                <div class="legend">
                                    <?php $colors = ['#FF7811', '#FFA366', '#FFB380', '#FFC199']; ?>
                                    <?php foreach ($data['categories'] as $index => $category): ?>
                                        <div class="legend-item">
                                            <div class="legend-color" style="background-color: <?php echo $colors[$index % count($colors)]; ?>;"></div>
                                            <div class="legend-label"><?php echo htmlspecialchars($category['categoryName'] ?? ''); ?></div>
                                            <div class="legend-value"><strong>$<?php echo number_format($category['sales'] ?? 0, 0); ?></strong></div>
                                        </div>
                                    <?php endforeach; ?>
                                </div>
                            <?php endif; ?>
                        </div>
                    </div>

                    <div class="traffic-sources">
                        <div class="section-header">
                            <h4>Traffic Sources</h4>
                            <div class="dropdown-container">
                                <button class="dropdown-toggle" onclick="toggleDropdown(this)" aria-expanded="false" aria-label="Toggle traffic sources options">
                                    <i class='bx bx-dots-horizontal-rounded'></i>
                                </button>
                                <div class="dropdown-menu" style="display: none;">
                                    <ul>
                                        <li><a href="reports.php?section=traffic_sources">View Details</a></li>
                                        <li><a href="#" onclick="exportTrafficSources()">Export Data</a></li>
                                        <li><a href="campaigns.php">Manage Campaigns</a></li>
                                    </ul>
                                </div>
                            </div>
                        </div>
                        <div class="section-body">
                            <?php if (empty($data['traffic_sources'])): ?>
                                <p class="no-data">No traffic sources data available.</p>
                            <?php else: ?>
                                <canvas id="trafficSourcesChart" height="200"></canvas>
                                <div class="legend">
                                    <?php $traffic_colors = ['#FF7811', '#FFA366', '#FFB380', '#FFC199', '#FFD1B3']; ?>
                                    <?php foreach ($data['traffic_sources'] as $index => $source): ?>
                                        <div class="legend-item">
                                            <div class="legend-color" style="background-color: <?php echo $traffic_colors[$index]; ?>;"></div>
                                            <div class="legend-label"><?php echo htmlspecialchars($source['source']); ?></div>
                                            <div class="legend-value"><strong><?php echo number_format($source['percentage'], 0); ?>%</strong></div>
                                        </div>
                                    <?php endforeach; ?>
                                </div>
                            <?php endif; ?>
                        </div>
                    </div>

                    <div class="active-users-by-country">
                        <div class="section-header">
                            <h4>Active Users by Country</h4>
                            <a href="reports.php?section=active_users">See Details</a>
                        </div>
                        <div class="section-body">
                            <?php if (empty($data['active_users_by_country'])): ?>
                                <p class="no-data">No active users data available.</p>
                            <?php else: ?>
                                <canvas id="countryUsersChart" height="200"></canvas>
                                <div class="legend">
                                    <?php $country_colors = ['#FF7811', '#FFA366', '#FFB380', '#FFC199']; ?>
                                    <?php foreach ($data['active_users_by_country'] as $index => $country): ?>
                                        <div class="legend-item">
                                            <div class="legend-color" style="background-color: <?php echo $country_colors[$index]; ?>;"></div>
                                            <div class="legend-label"><?php echo htmlspecialchars($country['country']); ?></div>
                                            <div class="legend-value"><strong><?php echo number_format($country['users']); ?></strong></div>
                                        </div>
                                    <?php endforeach; ?>
                                </div>
                            <?php endif; ?>
                        </div>
                    </div>
                    
                    <div class="recent-activity">
                        <div class="section-header">
                            <h4>Recent Activity</h4>
                            <div class="dropdown-container">
                                <button class="dropdown-toggle" onclick="toggleDropdown(this)" aria-expanded="false" aria-label="Toggle recent activity options">
                                    <i class='bx bx-dots-horizontal-rounded'></i>
                                </button>
                                <div class="dropdown-menu" style="display: none;">
                                    <ul>
                                        <li><a href="reports.php?section=activities">View All Activities</a></li>
                                        <li><a href="#" onclick="exportActivities()">Export Activities</a></li>
                                        <li><a href="#" onclick="clearActivities()">Clear Activities</a></li>
                                        <li><a href="settings.php#notifications">Manage Notifications</a></li>
                                    </ul>
                                </div>
                            </div>
                        </div>
                        <div class="section-body">
                            <?php
                            $query = "SELECT action, resource, createdAt 
                                      FROM audit_logs 
                                      WHERE adminId = ? 
                                      ORDER BY createdAt DESC 
                                      LIMIT 5";
                            $stmt = mysqli_prepare($conn, $query);
                            if ($stmt) {
                                mysqli_stmt_bind_param($stmt, 'i', $_SESSION['admin_id']);
                                mysqli_stmt_execute($stmt);
                                $result = mysqli_stmt_get_result($stmt);
                                $activities = mysqli_fetch_all($result, MYSQLI_ASSOC);
                                mysqli_stmt_close($stmt);
                            } else {
                                error_log("Activity query preparation failed.");
                                $activities = [];
                            }
                            if (empty($activities)):
                            ?>
                                <p class="no-data">No recent activities to display.</p>
                            <?php else: ?>
                                <?php foreach ($activities as $activity): ?>
                                    <div class="activity">
                                        <div class="activity-icon">
                                            <i class='bx bx-<?php
                                                switch ($activity['action']) {
                                                    case 'login': echo 'user'; break;
                                                    case 'update_role_permissions': echo 'cog'; break;
                                                    default: echo 'info-circle';
                                                }
                                            ?>'></i>
                                        </div>
                                        <div class="activity-text">
                                            <p><?php echo htmlspecialchars($activity['action'] . ' on ' . $activity['resource']); ?></p>
                                            <span><?php echo date('h:i A', strtotime($activity['createdAt'])); ?></span>
                                        </div>
                                    </div>
                                <?php endforeach; ?>
                            <?php endif; ?>
                        </div>
                    </div>
                </div>
            </div>

            <div id="upgrade-modal" class="modal" style="display: none;" role="dialog" aria-labelledby="upgrade-modal-title">
                <div class="modal-content">
                    <div class="modal-header">
                        <h4 id="upgrade-modal-title">Upgrading to Version 4.5</h4>
                        <button onclick="closeModal()" aria-label="Close upgrade modal">Close</button>
                    </div>
                    <div class="modal-body">
                        <p id="modal-message">Preparing to upgrade...</p>
                        <div class="progress-bar">
                            <div class="progress" id="progress" style="width: 0%;"></div>
                        </div>
                        <div class="loading-spinner" id="loading-spinner" style="display: none;"></div>
                    </div>
                </div>
            </div>

            <footer>
                <p>Copyright © 2025 OfferHub <a href="#">Privacy Policy</a> <a href="#">Terms & Conditions</a> <a href="#">Contact</a></p>
            </footer>
        </main>
    </div>

    <script type="module">
        import { initRevenueChart, initCategoryChart, initMonthlyChart, initConversionChart, initTrafficChart, initCountryUsersChart, initTrafficByPageChart, initTrafficByCampaignChart } from '../../admin/assets/js/charts.js';

        const dashboardData = <?php echo json_encode($data); ?>;
        
        // Lazy-load charts
        const observer = new IntersectionObserver((entries) => {
            entries.forEach(entry => {
                if (entry.isIntersecting) {
                    const chartId = entry.target.id;
                    switch (chartId) {
                        case 'revenueChart':
                            initRevenueChart(dashboardData);
                            break;
                        case 'categoryChart':
                            initCategoryChart(dashboardData);
                            break;
                        case 'monthlyChart':
                            initMonthlyChart(dashboardData);
                            break;
                        case 'conversionRateChart':
                            initConversionChart(dashboardData);
                            break;
                        case 'trafficSourcesChart':
                            initTrafficChart(dashboardData);
                            break;
                        case 'countryUsersChart':
                            initCountryUsersChart(dashboardData);
                            break;
                        case 'trafficByPageChart':
                            initTrafficByPageChart(dashboardData);
                            break;
                        case 'trafficByCampaignChart':
                            initTrafficByCampaignChart(dashboardData);
                            break;
                    }
                    observer.unobserve(entry.target);
                }
            });
        }, { threshold: 0.1 });

        document.querySelectorAll('canvas').forEach(canvas => observer.observe(canvas));

        function toggleUserMenu() {
            const userMenu = document.getElementById('user-menu');
            const isOpen = userMenu.style.display === 'block';
            userMenu.style.display = isOpen ? 'none' : 'block';
            document.querySelector('.user-profile').setAttribute('aria-expanded', !isOpen);
        }

        function toggleDropdown(btn) {
            const menu = btn.nextElementSibling;
            const isOpen = menu.style.display === 'block';
            document.querySelectorAll('.dropdown-menu').forEach(m => m.style.display = 'none');
            menu.style.display = isOpen ? 'none' : 'block';
            btn.setAttribute('aria-expanded', !isOpen);
            event.stopPropagation();
        }

        document.addEventListener('click', function(e) {
            document.querySelectorAll('.dropdown-menu').forEach(m => {
                m.style.display = 'none';
                m.previousElementSibling.setAttribute('aria-expanded', 'false');
            });
            const userMenu = document.getElementById('user-menu');
            const userProfile = document.querySelector('.user-profile');
            if (!userProfile.contains(e.target) && !userMenu.contains(e.target)) {
                userMenu.style.display = 'none';
                userProfile.setAttribute('aria-expanded', 'false');
            }
        });

        document.addEventListener('keydown', function(e) {
            if (e.key === 'Escape') {
                document.querySelectorAll('.dropdown-menu').forEach(m => {
                    m.style.display = 'none';
                    m.previousElementSibling.setAttribute('aria-expanded', 'false');
                });
                document.getElementById('user-menu').style.display = 'none';
                document.querySelector('.user-profile').setAttribute('aria-expanded', 'false');
                closeNotificationModal();
                closeSetTargetModal();
                closeDeleteTargetModal();
                closeModal();
            }
        });

        function showLoading(message = 'Loading...') {
            const modal = document.getElementById('upgrade-modal');
            modal.querySelector('#modal-message').innerText = message;
            modal.querySelector('#loading-spinner').style.display = 'block';
            modal.querySelector('.progress-bar').style.display = 'none';
            modal.style.display = 'flex';
        }

        function hideLoading() {
            document.getElementById('upgrade-modal').style.display = 'none';
        }

        function handleUpgrade() {
            <?php if (!isSuperAdmin() && !hasPermission('manage_site_settings')): ?>
                window.showAlert('error', 'Permission Denied', 'You do not have permission to upgrade the system.');
                return;
            <?php endif; ?>
            if (confirm('Are you sure you want to upgrade to Version 4.5?')) {
                document.getElementById('upgrade-modal').querySelector('.progress-bar').style.display = 'block';
                document.getElementById('upgrade-modal').querySelector('#loading-spinner').style.display = 'none';
                document.getElementById('upgrade-modal').style.display = 'flex';
                let width = 0;
                const progress = document.getElementById('progress');
                const interval = setInterval(() => {
                    if (width >= 100) {
                        clearInterval(interval);
                        showLoading('Finalizing upgrade...');
                        fetch('../functions/upgrade_system.php', {
                            method: 'POST',
                            headers: { 'Content-Type': 'application/json' },
                            body: JSON.stringify({ csrf_token: '<?php echo $_SESSION['csrf_token']; ?>' })
                        })
                        .then(response => response.json())
                        .then(data => {
                            hideLoading();
                            if (data.success) {
                                window.showAlert('success', 'Upgrade Successful', 'System upgraded to Version 4.5.');
                                setTimeout(() => window.location.href = 'dashboard.php', 1000);
                            } else {
                                window.showAlert('error', 'Upgrade Failed', data.error || 'Failed to upgrade system.');
                            }
                        })
                        .catch(() => {
                            hideLoading();
                            window.showAlert('error', 'Network Error', 'Failed to connect to the server.');
                        });
                    } else {
                        width += 2;
                        progress.style.width = width + '%';
                    }
                }, 50);
            }
        }

        function openNotificationModal() {
            const modal = document.getElementById('modal');
            modal.style.display = 'flex';
            modal.querySelector('.modal-content').focus();
        }

        function closeNotificationModal() {
            document.getElementById('modal').style.display = 'none';
        }

        function closeModal() {
            document.getElementById('upgrade-modal').style.display = 'none';
        }

        function markAllAsRead() {
            <?php if (!isSuperAdmin() && !hasPermission('manage_notifications')): ?>
                window.showAlert('error', 'Permission Denied', 'You do not have permission to mark notifications as read.');
                return;
            <?php endif; ?>
            showLoading('Marking notifications as read...');
            fetch('../functions/mark_notifications_read.php', {
                method: 'POST',
                headers: { 'Content-Type': 'application/json' },
                body: JSON.stringify({ csrf_token: '<?php echo $_SESSION['csrf_token']; ?>' })
            })
            .then(response => response.json())
            .then(data => {
                hideLoading();
                if (data.success) {
                    document.querySelectorAll('.notification').forEach(n => n.classList.remove('unread'));
                    document.querySelector('.notification-count').style.display = 'none';
                    document.querySelector('.notification-nav-buttons button:nth-child(2)').textContent = 'Unread (0)';
                    window.showAlert('success', 'Notifications Updated', 'All notifications marked as read.');
                } else {
                    window.showAlert('error', 'Update Failed', data.error || 'Failed to mark notifications as read.');
                }
            })
            .catch(() => {
                hideLoading();
                window.showAlert('error', 'Network Error', 'Failed to connect to the server.');
            });
        }

        function editMonthlyTarget() {
            <?php if (!isSuperAdmin() && !hasPermission('manage_site_settings')): ?>
                window.showAlert('error', 'Permission Denied', 'You do not have permission to edit monthly targets.');
                return;
            <?php endif; ?>
            const modal = document.getElementById('set-target-modal');
            const modalTitle = document.getElementById('set-target-modal-title');
            const monthInput = document.getElementById('target-month');
            const amountInput = document.getElementById('target-amount');
            
            modalTitle.textContent = <?php echo $data['monthly_target']['target'] > 0 ? "'Edit Monthly Target'" : "'Set Monthly Target'"; ?>;
            monthInput.value = '<?php echo date('Y-m'); ?>';
            amountInput.value = <?php echo $data['monthly_target']['target'] > 0 ? $data['monthly_target']['target'] : "''"; ?>;
            modal.style.display = 'flex';
            modal.querySelector('.modal-content').focus();
        }

        function closeSetTargetModal() {
            document.getElementById('set-target-modal').style.display = 'none';
        }

        function deleteMonthlyTarget() {
            <?php if (!isSuperAdmin() && !hasPermission('manage_site_settings')): ?>
                window.showAlert('error', 'Permission Denied', 'You do not have permission to delete monthly targets.');
                return;
            <?php endif; ?>
            const modal = document.getElementById('delete-target-modal');
            const monthDisplay = document.getElementById('delete-target-month');
            const monthInput = document.getElementById('delete-target-month-input');
            const month = '<?php echo date('Y-m'); ?>';
            const date = new Date(month + '-01');
            monthDisplay.textContent = date.toLocaleString('default', { month: 'long', year: 'numeric' });
            monthInput.value = month;
            modal.style.display = 'flex';
            modal.querySelector('.modal-content').focus();
        }

        function closeDeleteTargetModal() {
            document.getElementById('delete-target-modal').style.display = 'none';
        }

        function refreshData() {
            window.location.href = 'dashboard.php?clear_cache=1';
        }

        function exportActiveUsers() {
            showLoading('Exporting active users...');
            fetch('../functions/export_data.php', {
                method: 'POST',
                headers: { 'Content-Type': 'application/json' },
                body: JSON.stringify({ type: 'active_users', csrf_token: '<?php echo $_SESSION['csrf_token']; ?>' })
            })
            .then(response => response.blob())
            .then(blob => {
                hideLoading();
                const url = window.URL.createObjectURL(blob);
                const a = document.createElement('a');
                a.href = url;
                a.download = 'active_users.csv';
                a.click();
                window.URL.revokeObjectURL(url);
                window.showAlert('success', 'Export Successful', 'Active users exported as CSV.');
            })
            .catch(() => {
                hideLoading();
                window.showAlert('error', 'Export Failed', 'Failed to export active users.');
            });
        }

        function exportTrafficSources() {
            showLoading('Exporting traffic sources...');
            fetch('../functions/export_data.php', {
                method: 'POST',
                headers: { 'Content-Type': 'application/json' },
                body: JSON.stringify({ type: 'traffic_sources', csrf_token: '<?php echo $_SESSION['csrf_token']; ?>' })
            })
            .then(response => response.blob())
            .then(blob => {
                hideLoading();
                const url = window.URL.createObjectURL(blob);
                const a = document.createElement('a');
                a.href = url;
                a.download = 'traffic_sources.csv';
                a.click();
                window.URL.revokeObjectURL(url);
                window.showAlert('success', 'Export Successful', 'Traffic sources exported as CSV.');
            })
            .catch(() => {
                hideLoading();
                window.showAlert('error', 'Export Failed', 'Failed to export traffic sources.');
            });
        }

        function exportTrafficBreakdown() {
            showLoading('Exporting traffic breakdown...');
            fetch('../functions/export_data.php', {
                method: 'POST',
                headers: { 'Content-Type': 'application/json' },
                body: JSON.stringify({ type: 'traffic_breakdown', csrf_token: '<?php echo $_SESSION['csrf_token']; ?>' })
            })
            .then(response => response.blob())
            .then(blob => {
                hideLoading();
                const url = window.URL.createObjectURL(blob);
                const a = document.createElement('a');
                a.href = url;
                a.download = 'traffic_breakdown.csv';
                a.click();
                window.URL.revokeObjectURL(url);
                window.showAlert('success', 'Export Successful', 'Traffic breakdown exported as CSV.');
            })
            .catch(() => {
                hideLoading();
                window.showAlert('error', 'Export Failed', 'Failed to export traffic breakdown.');
            });
        }

        function exportActivities() {
            showLoading('Exporting recent activities...');
            fetch('../functions/export_data.php', {
                method: 'POST',
                headers: { 'Content-Type': 'application/json' },
                body: JSON.stringify({ type: 'activities', csrf_token: '<?php echo $_SESSION['csrf_token']; ?>' })
            })
            .then(response => response.blob())
            .then(blob => {
                hideLoading();
                const url = window.URL.createObjectURL(blob);
                const a = document.createElement('a');
                a.href = url;
                a.download = 'recent_activities.csv';
                a.click();
                window.URL.revokeObjectURL(url);
                window.showAlert('success', 'Export Successful', 'Recent activities exported as CSV.');
            })
            .catch(() => {
                hideLoading();
                window.showAlert('error', 'Export Failed', 'Failed to export recent activities.');
            });
        }

        function clearActivities() {
            <?php if (!isSuperAdmin() && !hasPermission('manage_notifications')): ?>
                window.showAlert('error', 'Permission Denied', 'You do not have permission to clear activities.');
                return;
            <?php endif; ?>
            if (confirm('Are you sure you want to clear all recent activities? This action cannot be undone.')) {
                showLoading('Clearing activities...');
                fetch('../functions/clear_activities.php', {
                    method: 'POST',
                    headers: { 'Content-Type': 'application/json' },
                    body: JSON.stringify({ csrf_token: '<?php echo $_SESSION['csrf_token']; ?>' })
                })
                .then(response => response.json())
                .then(data => {
                    hideLoading();
                    if (data.success) {
                        document.querySelector('.recent-activity .section-body').innerHTML = '<p class="no-data">No recent activities to display.</p>';
                        window.showAlert('success', 'Activities Cleared', 'All recent activities have been cleared.');
                    } else {
                        window.showAlert('error', 'Clear Failed', data.error || 'Failed to clear activities.');
                    }
                })
                .catch(() => {
                    hideLoading();
                    window.showAlert('error', 'Network Error', 'Failed to connect to the server.');
                });
            }
        }

        function updateDashboardUrl() {
            const revenuePeriod = document.getElementById('revenue_period').value;
            const conversionPeriod = document.getElementById('conversion_period').value;
            const categoryFilter = document.getElementById('category_filter').value;
            const params = new URLSearchParams();
            if (revenuePeriod) params.set('revenue_period', revenuePeriod);
            if (conversionPeriod) params.set('conversion_period', conversionPeriod);
            if (categoryFilter) params.set('category_filter', categoryFilter);
            window.location.href = 'dashboard.php?' + params.toString();
        }

        // Handle Set Monthly Target Form Submission
        document.getElementById('set-target-form').addEventListener('submit', function(e) {
            e.preventDefault();
            <?php if (!isSuperAdmin() && !hasPermission('manage_site_settings')): ?>
                window.showAlert('error', 'Permission Denied', 'You do not have permission to set monthly targets.');
                return;
            <?php endif; ?>
            const formData = new FormData(this);
            const spinner = document.getElementById('set-target-spinner');
            spinner.style.display = 'block';
            fetch('../functions/set_monthly_target.php', {
                method: 'POST',
                body: formData
            })
            .then(response => response.json())
            .then(data => {
                spinner.style.display = 'none';
                if (data.success) {
                    closeSetTargetModal();
                    window.showAlert('success', 'Target Set', 'Monthly target has been updated successfully.');
                    setTimeout(() => window.location.href = 'dashboard.php', 1000);
                } else {
                    window.showAlert('error', 'Update Failed', data.error || 'Failed to set monthly target.');
                }
            })
            .catch(() => {
                spinner.style.display = 'none';
                window.showAlert('error', 'Network Error', 'Failed to connect to the server.');
            });
        });

        // Handle Delete Monthly Target Form Submission
        document.getElementById('delete-target-form').addEventListener('submit', function(e) {
            e.preventDefault();
            <?php if (!isSuperAdmin() && !hasPermission('manage_site_settings')): ?>
                window.showAlert('error', 'Permission Denied', 'You do not have permission to delete monthly targets.');
                return;
            <?php endif; ?>
            const formData = new FormData(this);
            const spinner = document.getElementById('delete-target-spinner');
            spinner.style.display = 'block';
            fetch('../functions/delete_monthly_target.php', {
                method: 'POST',
                body: formData
            })
            .then(response => response.json())
            .then(data => {
                spinner.style.display = 'none';
                if (data.success) {
                    closeDeleteTargetModal();
                    window.showAlert('success', 'Target Deleted', 'Monthly target has been deleted successfully.');
                    setTimeout(() => window.location.href = 'dashboard.php', 1000);
                } else {
                    window.showAlert('error', 'Delete Failed', data.error || 'Failed to delete monthly target.');
                }
            })
            .catch(() => {
                spinner.style.display = 'none';
                window.showAlert('error', 'Network Error', 'Failed to connect to the server.');
            });
        });

        // Global Search Functionality
        document.getElementById('global-search').addEventListener('input', function(e) {
            const query = e.target.value.trim();
            if (query.length < 3) {
                document.querySelectorAll('.search-result').forEach(el => el.remove());
                return;
            }
            fetch('../functions/search.php', {
                method: 'POST',
                headers: { 'Content-Type': 'application/json' },
                body: JSON.stringify({ query, csrf_token: '<?php echo $_SESSION['csrf_token']; ?>' })
            })
            .then(response => response.json())
            .then(data => {
                document.querySelectorAll('.search-result').forEach(el => el.remove());
                if (data.results && data.results.length > 0) {
                    const resultContainer = document.createElement('div');
                    resultContainer.className = 'search-result';
                    resultContainer.style.position = 'absolute';
                    resultContainer.style.background = 'var(--white)';
                    resultContainer.style.border = '1px solid var(--gray)';
                    resultContainer.style.padding = '10px';
                    resultContainer.style.maxHeight = '200px';
                    resultContainer.style.overflowY = 'auto';
                    resultContainer.style.zIndex = '1000';
                    data.results.forEach(result => {
                        const resultItem = document.createElement('div');
                        resultItem.style.padding = '5px';
                        resultItem.style.cursor = 'pointer';
                        resultItem.innerHTML = `<strong>${result.type}</strong>: ${result.name}`;
                        resultItem.onclick = () => window.location.href = result.url;
                        resultContainer.appendChild(resultItem);
                    });
                    document.querySelector('.searchbar-container').appendChild(resultContainer);
                }
            })
            .catch(() => {
                window.showAlert('error', 'Search Error', 'Failed to perform search.');
            });
        });

        // Order Search Functionality
        document.getElementById('order-search').addEventListener('input', function(e) {
            const query = e.target.value.trim().toLowerCase();
            const rows = document.querySelectorAll('#order-table-body tr');
            rows.forEach(row => {
                const orderId = row.cells[0].textContent.toLowerCase();
                const customer = row.cells[1].textContent.toLowerCase();
                const product = row.cells[2].textContent.toLowerCase();
                row.style.display = (orderId.includes(query) || customer.includes(query) || product.includes(query)) ? '' : 'none';
            });
        });

        // Initialize tooltips
        document.querySelectorAll('[title]').forEach(el => {
            el.addEventListener('mouseover', function() {
                const tooltip = document.createElement('div');
                tooltip.className = 'tooltip';
                tooltip.innerText = this.title;
                tooltip.style.position = 'absolute';
                tooltip.style.background = 'var(--black)';
                tooltip.style.color = 'var(--white)';
                tooltip.style.padding = '5px 10px';
                tooltip.style.borderRadius = '4px';
                tooltip.style.zIndex = '1000';
                document.body.appendChild(tooltip);
                const rect = this.getBoundingClientRect();
                tooltip.style.top = `${rect.top - tooltip.offsetHeight - 5}px`;
                tooltip.style.left = `${rect.left + (rect.width - tooltip.offsetWidth) / 2}px`;
                this._tooltip = tooltip;
            });
            el.addEventListener('mouseout', function() {
                if (this._tooltip) {
                    this._tooltip.remove();
                    this._tooltip = null;
                }
            });
        });
    </script>
</body>
</html>