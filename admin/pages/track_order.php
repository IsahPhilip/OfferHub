<?php
session_start();
require_once __DIR__ . '/../../config/config.php';
require_once __DIR__ . '/../middleware/auth.php';
require_once __DIR__ . '/../functions/permissions.php';
require_once __DIR__ . '/../functions/activity_logger.php';
require_once __DIR__ . '/../../functions/alert_helper.php';
require_once __DIR__ . '/../../functions/notifications.php';

// Check permission
requirePermission('view_orders');

// Validate order ID and CSRF token
$orderId = isset($_GET['orderId']) && ctype_digit((string)$_GET['orderId']) ? (int)$_GET['orderId'] : 0;
$csrfToken = $_GET['_csrf'] ?? '';
if ($orderId <= 0 || !verifyCsrfToken($csrfToken)) {
    setAlert('error', 'Invalid Request', 'Invalid order ID or CSRF token.');
    header('Location: orders.php');
    exit;
}

// Rate limiting
$rateLimitKey = 'track_order_' . $_SESSION['admin_id'];
$rateLimitMax = $config['track_order_rate_limit'] ?? 50;
$rateLimit = apcu_fetch($rateLimitKey) ?: ['count' => 0, 'time' => time()];
if (time() - $rateLimit['time'] < 3600) {
    $rateLimit['count']++;
    if ($rateLimit['count'] > $rateLimitMax) {
        setAlert('error', 'Rate Limit Exceeded', 'Too many tracking requests. Please try again later.');
        header('Location: orders.php');
        exit;
    }
} else {
    $rateLimit = ['count' => 1, 'time' => time()];
}
apcu_store($rateLimitKey, $rateLimit, 3600);

try {
    // Fetch order details from cache or database
    $cacheKey = "order_details_$orderId";
    if (extension_loaded('apcu') && apcu_exists($cacheKey)) {
        $order = apcu_fetch($cacheKey);
    } else {
        $query = "
            SELECT o.orderId, o.total, o.status, o.createdAt, o.userId, o.reference,
                   u.userName, u.email, u.phoneNumber AS phone, u.address, u.userImage
            FROM orders o
            JOIN users u ON o.userId = u.userId
            WHERE o.orderId = ? AND o.archived = 0 AND o.deletedAt IS NULL AND u.isActive = TRUE
        ";
        $stmt = mysqli_prepare($conn, $query);
        mysqli_stmt_bind_param($stmt, 'i', $orderId);
        mysqli_stmt_execute($stmt);
        $order = mysqli_stmt_get_result($stmt)->fetch_assoc();
        mysqli_stmt_close($stmt);

        if (!$order) {
            throw new Exception('The requested order does not exist or is archived.');
        }

        if (extension_loaded('apcu')) {
            apcu_store($cacheKey, $order, 300);
        }
    }

    // Fetch order items
    $query = "
        SELECT p.name, oi.quantity, oi.price, oi.subtotal, pi.imageURL
        FROM order_items oi
        JOIN products p ON oi.productId = p.productId
        LEFT JOIN product_images pi ON p.productId = pi.productId AND pi.isMain = TRUE
        WHERE oi.orderId = ? AND p.deletedAt IS NULL
    ";
    $stmt = mysqli_prepare($conn, $query);
    mysqli_stmt_bind_param($stmt, 'i', $orderId);
    mysqli_stmt_execute($stmt);
    $items = mysqli_fetch_all(mysqli_stmt_get_result($stmt), MYSQLI_ASSOC);
    mysqli_stmt_close($stmt);

    // Fetch tracking timeline
    $query = "
        SELECT status, createdAt, notes, latitude, longitude, tracking_number, carrier
        FROM order_tracking
        WHERE orderId = ?
        ORDER BY createdAt ASC
    ";
    $stmt = mysqli_prepare($conn, $query);
    mysqli_stmt_bind_param($stmt, 'i', $orderId);
    mysqli_stmt_execute($stmt);
    $tracking = mysqli_fetch_all(mysqli_stmt_get_result($stmt), MYSQLI_ASSOC);
    mysqli_stmt_close($stmt);

    // Fetch driver details
    $query = "
        SELECT d.driverId, d.name, d.phone, d.image, d.vehicleType, d.vehicleNumber, d.status
        FROM order_driver od
        JOIN drivers d ON od.driverId = d.driverId
        WHERE od.orderId = ?
    ";
    $stmt = mysqli_prepare($conn, $query);
    mysqli_stmt_bind_param($stmt, 'i', $orderId);
    mysqli_stmt_execute($stmt);
    $driver = mysqli_stmt_get_result($stmt)->fetch_assoc();
    mysqli_stmt_close($stmt);

    // Estimate delivery time
    $estimatedDelivery = 'Pending';
    if ($order['status'] === 'delivered') {
        $estimatedDelivery = date('M d, Y h:i A', strtotime($order['createdAt']));
    } elseif ($order['status'] === 'shipped' || $order['status'] === 'processing') {
        $deliveryEstimate = $config['carrier_delivery_times'][$tracking[0]['carrier'] ?? 'default'] ?? 2;
        $estimatedDelivery = date('M d, Y h:i A', strtotime($order['createdAt'] . " +{$deliveryEstimate} days"));
    }

    // Fetch notifications
    $unreadCount = 0;
    $notifications = getNotifications($_SESSION['admin_id'], 20);
    foreach ($notifications as $n) {
        if (!$n['is_read']) $unreadCount++;
    }

    // Fetch current admin profile
    $query = "SELECT adminId, adminName, email, phoneNumber, adminImage, role, permissions 
              FROM admin 
              WHERE adminId = ?";
    $stmt = mysqli_prepare($conn, $query);
    mysqli_stmt_bind_param($stmt, 'i', $_SESSION['admin_id']);
    mysqli_stmt_execute($stmt);
    $admin = mysqli_stmt_get_result($stmt)->fetch_assoc();
    mysqli_stmt_close($stmt);
    $permissions = $admin['permissions'] ? json_decode($admin['permissions'], true) : [];

    // Log access
    logActivity($conn, 'view_order_tracking', ['orderId' => $orderId], $_SESSION['admin_id']);

    // Handle CSV export
    if (isset($_GET['export']) && $_GET['export'] === 'csv') {
        header('Content-Type: text/csv');
        header('Content-Disposition: attachment; filename="order_' . $orderId . '_tracking.csv"');

        $output = fopen('php://output', 'w');
        fputcsv($output, ['Order ID', 'Customer', 'Product', 'Quantity', 'Price', 'Total', 'Status', 'Tracking Event', 'Event Time', 'Notes', 'Payment Reference']);
        
        foreach ($items as $item) {
            foreach ($tracking as $event) {
                fputcsv($output, [
                    $order['orderId'],
                    $order['userName'],
                    $item['name'],
                    $item['quantity'],
                    '₦' . number_format($item['price'], 2),
                    '₦' . number_format($item['subtotal'], 2),
                    $order['status'],
                    $event['status'],
                    date('M d, Y h:i A', strtotime($event['createdAt'])),
                    $event['notes'] ?: 'None',
                    $order['reference'] ?: 'N/A'
                ]);
            }
        }
        
        fclose($output);
        exit;
    }

} catch (Exception $e) {
    error_log("Track order failed for order ID $orderId: " . $e->getMessage());
    setAlert('error', 'Error', $e->getMessage());
    header('Location: orders.php');
    exit;
}

$currentPage = 'orders.php';
?>

<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Track Order #<?php echo htmlspecialchars($order['orderId']); ?> - OfferHub Admin</title>
    <link rel="stylesheet" href="/admin/assets/css/style.css">
    <link href="https://unpkg.com/boxicons@2.1.2/css/boxicons.min.css" rel="stylesheet">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.0.0/css/all.min.css">
    <script src="/admin/assets/js/main.js"></script>
    <script src="https://maps.googleapis.com/maps/api/js?key=<?php echo htmlspecialchars($config['google_maps_api_key'] ?? 'YOUR_GOOGLE_MAPS_API_KEY'); ?>&libraries=places"></script>
    <style>
        .main-content { height: 1000px; }
        .order-info { background-color: #fff; border-radius: 10px; padding: 10px; }
        .customer-order-tracking { display: flex; gap: 1rem; }
        .customer-order-tracking .customer-info, .order-tracking { flex: 1; background-color: #fff; border-radius: 10px; padding: 10px; }
        .customer-order-tracking h3 { font-size: 16px; margin-bottom: 15px; }
        .customer-order-tracking .customer-info .customer-details { display: flex; align-items: center; margin-bottom: 15px; }
        .customer-order-tracking .customer-info .customer-details img { width: 50px; height: 50px; border-radius: 50%; margin-right: 15px; }
        .customer-order-tracking .customer-info .customer-details .customer-text { flex-grow: 1; }
        .customer-order-tracking .customer-info .customer-details .customer-text .name { font-weight: bold; display: block; margin-bottom: 5px; }
        .customer-order-tracking .customer-info .customer-details .customer-text p { font-size: 14px; color: #888; margin-bottom: 5px; }
        .customer-order-tracking .customer-info .customer-details .customer-text a { color: #f28c38; text-decoration: none; }
        .customer-order-tracking .customer-info .customer-actions { display: flex; gap: 10px; }
        .customer-order-tracking .customer-info .customer-actions .action-btn { flex: 1; padding: 10px; border: none; border-radius: 5px; cursor: pointer; font-size: 14px; }
        .customer-order-tracking .customer-info .customer-actions .action-btn.message { background-color: transparent; border: 1px solid #ddd; color: #888; }
        .customer-order-tracking .customer-info .customer-actions .action-btn.call { background-color: #f28c38; color: #fff; }
        .customer-order-tracking .order-tracking .timeline { position: relative; }
        .customer-order-tracking .order-tracking .timeline-item { display: flex; justify-content: space-between; align-items: center; padding: 10px 0; position: relative; }
        .customer-order-tracking .order-tracking .timeline-item::before {
            content: ''; width: 12px; height: 12px; background-color: #ddd; border-radius: 50%; position: absolute; left: -20px; top: 50%; transform: translateY(-50%);
        }
        .customer-order-tracking .order-tracking .timeline-item::after {
            content: ''; width: 2px; height: 100%; background-color: #ddd; position: absolute; left: -15px; top: 50%;
        }
        .customer-order-tracking .order-tracking .timeline-item:last-child::after { display: none; }
        .timeline-item.delivered::before, .timeline-item.shipped::before, .timeline-item.processing::before, .timeline-item.pending::before { background-color: #f28c38; }
        .customer-order-tracking .order-tracking .timeline-item .time { font-size: 14px; color: #888; }
        .customer-order-tracking .order-tracking .timeline-item .status { font-size: 14px; font-weight: bold; }
        .customer-tracking { display: flex; flex-direction: column; gap: 1rem; width: 350px; }
        .customer-tracking .map-section, .driver-info { background-color: #fff; border-radius: 10px; padding: 10px; }
        .customer-tracking .map-section #map { width: 100%; height: 200px; border-radius: 10px; margin-bottom: 15px; }
        .customer-tracking .map-section .delivery-info { font-size: 14px; }
        .customer-tracking .map-section .delivery-info .location, .delivery-info .destination { margin-bottom: 10px; }
        .customer-tracking .map-section .delivery-info .location span, .delivery-info .destination span { font-weight: bold; }
        .customer-tracking .map-section .delivery-info .time-info p { margin: 5px 0; }
        .customer-tracking .map-section .delivery-info .time-info span { font-weight: bold; }
        .customer-tracking .driver-info h3 { font-size: 16px; margin-bottom: 15px; }
        .customer-tracking .driver-info .driver-details { display: flex; align-items: center; margin-bottom: 15px; }
        .customer-tracking .driver-info .driver-details img { width: 50px; height: 50px; border-radius: 50%; margin-right: 15px; }
        .customer-tracking .driver-info .driver-details .driver-text { flex-grow: 1; }
        .customer-tracking .driver-info .driver-details .driver-text .name { font-weight: bold; display: block; margin-bottom: 5px; }
        .customer-tracking .driver-info .driver-details .driver-text p { font-size: 14px; color: #888; margin-bottom: 5px; }
        .customer-tracking .driver-info .driver-details .driver-text a { color: #f28c38; text-decoration: none; }
        .customer-tracking .driver-info .driver-details .driver-text .status { font-size: 12px; color: #28a745; }
        .customer-tracking .driver-info .driver-details .driver-actions { display: flex; gap: 10px; }
        .customer-tracking .driver-info .driver-details .driver-actions .icon { font-size: 18px; cursor: pointer; }
        .error, .success { padding: 10px; margin-bottom: 20px; border-radius: 5px; }
        .error { background: #f8d7da; color: #721c24; }
        .success { background: #d4edda; color: #155724; }
    </style>
</head>
<body>
    <?php include __DIR__ . '/../../functions/alert.php'; ?>
    <div class="wrapper">

          <!-- Sidebar -->
        <?php include __DIR__ . '/../components/sidebar.php' ?>
        <!-- Main Content -->
        <main class="main-content">
            <header>
                <h1>Order ID #<?php echo htmlspecialchars($order['orderId']); ?></h1>
                <div class="header-tools">
                    <div class="searchbar-container">
                        <input type="search" placeholder="Search stock, order, etc.">
                        <i class='bx bx-search'></i>
                    </div>
                    <div class="header-action">
                        <a href="#" class="admin-message"><i class='bx bx-message-square-dots'></i></a>
                        <button class="admin-notification-btn" onclick="openNotificationModal()"><i class='bx bx-bell'></i><?php if ($unreadCount): ?><span class="unread-count"><?php echo $unreadCount; ?></span><?php endif; ?></button>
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
                                        <button class="active" onclick="filterNotifications('all')">All</button>
                                        <button onclick="filterNotifications('unread')">Unread (<?php echo $unreadCount; ?>)</button>
                                    </div>
                                    <div class="notification-nav-actions">
                                        <button onclick="markAllAsRead()"><i class='bx bx-check-double'></i> Mark all as read</button>
                                    </div>
                                </div>
                                <div class="modal-body">
                                    <div class="notification-list">
                                        <?php if (empty($notifications)): ?>
                                            <p>No notifications available.</p>
                                        <?php else: ?>
                                            <?php $currentDate = ''; ?>
                                            <?php foreach ($notifications as $n): ?>
                                                <?php
                                                $notificationDate = date('Y-m-d', strtotime($n['createdAt']));
                                                if ($notificationDate !== $currentDate):
                                                    $currentDate = $notificationDate;
                                                    echo '<p class="list-title">' . ($notificationDate === date('Y-m-d') ? 'Today' : date('F d, Y', strtotime($notificationDate))) . '</p>';
                                                endif;
                                                ?>
                                                <div class="notification <?php echo $n['is_read'] ? '' : 'unread'; ?>">
                                                    <div class="notification-icon"><i class='bx bx-<?php echo $n['type'] === 'refunds' ? 'money' : 'user'; ?>'></i></div>
                                                    <div class="notification-text">
                                                        <h4 class="text"><?php echo htmlspecialchars($n['title']); ?></h4>
                                                        <p class="message"><?php echo htmlspecialchars($n['message']); ?></p>
                                                        <p class="date"><?php echo date('F d, Y | h:i A', strtotime($n['createdAt'])); ?></p>
                                                    </div>
                                                </div>
                                            <?php endforeach; ?>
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
                        <img src="<?php echo htmlspecialchars($admin['adminImage'] ?: '/admin/assets/images/default-user.png'); ?>" alt="User">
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
            <div style="display: flex; gap: 1rem; width: 100%; height: 100%; margin-top: 5rem;">
                <!-- Order Details -->
                <div class="order-details" style="display: flex; gap: 1rem; flex-direction: column; flex: 1;">
                    <div class="order-info">
                        <div class="section-header">
                            <h4>Order List</h4>
                            <div class="table-tools">
                                <button onclick="exportToCSV()">Export to CSV</button>
                            </div>
                        </div>
                        <div class="section-body">
                            <p><strong>Payment Reference:</strong> <?php echo htmlspecialchars($order['reference'] ?: 'N/A'); ?></p>
                            <table>
                                <thead>
                                    <tr>
                                        <th>Item</th>
                                        <th>Qty</th>
                                        <th>Price</th>
                                        <th>Total</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    <?php $total = 0; ?>
                                    <?php foreach ($items as $item): ?>
                                        <tr>
                                            <td>
                                                <div class="text-image">
                                                    <div class="product-image image">
                                                        <img src="<?php echo htmlspecialchars($item['imageURL'] ?: '../assets/images/default-product.png'); ?>" alt="Product">
                                                    </div>
                                                    <p class="product-name text"><?php echo htmlspecialchars($item['name']); ?></p>
                                                </div>
                                            </td>
                                            <td><?php echo $item['quantity']; ?></td>
                                            <td>₦<?php echo number_format($item['price'], 2); ?></td>
                                            <td>₦<?php echo number_format($item['subtotal'], 2); ?></td>
                                        </tr>
                                        <?php $total += $item['subtotal']; ?>
                                    <?php endforeach; ?>
                                    <?php if (empty($items)): ?>
                                        <tr>
                                            <td colspan="4">No items found.</td>
                                        </tr>
                                    <?php endif; ?>
                                </tbody>
                                <tfoot>
                                    <tr>
                                        <td colspan="3">Total Amount</td>
                                        <td>₦<?php echo number_format($total, 2); ?></td>
                                    </tr>
                                </tfoot>
                            </table>
                        </div>
                    </div>

                    <div class="customer-order-tracking">
                        <!-- Customer Info -->
                        <div class="customer-info">
                            <div class="section-header">
                                <h4>Customer</h4>
                                <div class="dropdown-container">
                                    <button class="dropdown-toggle" onclick="toggleDropdown(this)">
                                        <i class='bx bx-dots-horizontal-rounded'></i>
                                    </button>
                                    <div class="dropdown-menu" style="display: none;">
                                        <ul>
                                            <li><a href="customers.php?id=<?php echo $order['userId']; ?>">View Details</a></li>
                                            <li><a href="#" onclick="exportCustomerData(<?php echo $order['userId']; ?>)">Export Data</a></li>
                                        </ul>
                                    </div>
                                </div>
                            </div>
                            <div class="customer-details">
                                <img src="<?php echo htmlspecialchars($order['userImage'] ?: '../assets/images/default-user.png'); ?>" alt="Customer Picture">
                                <div class="customer-text">
                                    <span class="name"><?php echo htmlspecialchars($order['userName']); ?></span>
                                    <p>Address: <?php echo htmlspecialchars($order['address'] ?: 'N/A'); ?></p>
                                    <p>Email: <a href="mailto:<?php echo htmlspecialchars($order['email']); ?>"><?php echo htmlspecialchars($order['email']); ?></a></p>
                                    <p>Phone: <a href="tel:<?php echo htmlspecialchars($order['phone']); ?>"><?php echo htmlspecialchars($order['phone']); ?></a></p>
                                </div>
                            </div>
                            <div class="customer-actions">
                                <button class="action-btn message" onclick="sendMessage(<?php echo $order['userId']; ?>, '<?php echo htmlspecialchars($order['email']); ?>')">Send a Message</button>
                                <button class="action-btn call" onclick="callCustomer('<?php echo htmlspecialchars($order['phone']); ?>')">Make a Call</button>
                            </div>
                        </div>

                        <!-- Order Tracking -->
                        <div class="order-tracking">
                            <div class="section-header">
                                <h4>Order Tracking</h4>
                                <?php if (!empty($tracking) && $tracking[0]['tracking_number'] && $tracking[0]['carrier']): ?>
                                    <p>Tracking: <?php echo htmlspecialchars($tracking[0]['tracking_number']); ?> (<?php echo htmlspecialchars($tracking[0]['carrier']); ?>)</p>
                                <?php endif; ?>
                                <div class="dropdown-container">
                                    <button class="dropdown-toggle" onclick="toggleDropdown(this)">
                                        <i class='bx bx-dots-horizontal-rounded'></i>
                                    </button>
                                    <div class="dropdown-menu" style="display: none;">
                                        <ul>
                                            <li><a href="#" onclick="viewTrackingDetails(<?php echo $order['orderId']; ?>)">View Details</a></li>
                                            <li><a href="#" onclick="exportToCSV()">Export Data</a></li>
                                            <?php if (isSuperAdmin() || hasPermission('manage_orders')): ?>
                                                <li><a href="#" onclick="updateTrackingStatus(<?php echo $order['orderId']; ?>)">Update Status</a></li>
                                            <?php endif; ?>
                                        </ul>
                                    </div>
                                </div>
                            </div>
                            <div class="timeline">
                                <?php if (empty($tracking)): ?>
                                    <p>No tracking information available.</p>
                                <?php else: ?>
                                    <?php foreach ($tracking as $event): ?>
                                        <div class="timeline-item <?php echo strtolower($event['status']); ?>">
                                            <span class="time"><?php echo date('M d, Y h:i A', strtotime($event['createdAt'])); ?></span>
                                            <span class="status"><?php echo htmlspecialchars($event['status']); ?><?php echo $event['notes'] ? ' (' . htmlspecialchars($event['notes']) . ')' : ''; ?></span>
                                        </div>
                                    <?php endforeach; ?>
                                <?php endif; ?>
                            </div>
                        </div>
                    </div>
                </div>

                <div class="customer-tracking">
                    <!-- Map -->
                    <div class="map-section">
                        <div id="map"></div>
                        <div class="delivery-info">
                            <div class="location">
                                <span>OfferHub Warehouse</span>
                                <p><?php echo htmlspecialchars($config['warehouse_address'] ?? '456 Olive St, City, Country'); ?></p>
                            </div>
                            <div class="destination">
                                <span><?php echo htmlspecialchars($order['userName']); ?></span>
                                <p><?php echo htmlspecialchars($order['address'] ?: 'N/A'); ?></p>
                            </div>
                            <div class="time-info">
                                <p>Delivery Status: <span><?php echo $order['status'] === 'delivered' ? 'Delivered' : ($order['status'] === 'shipped' ? 'In Transit' : 'Pending'); ?></span></p>
                                <p>Estimated Arrival: <span><?php echo $estimatedDelivery; ?></span></p>
                            </div>
                        </div>
                    </div>

                    <!-- Driver Info -->
                    <div class="driver-info">
                        <div class="section-header">
                            <h4>Driver</h4>
                            <div class="dropdown-container">
                                <button class="dropdown-toggle" onclick="toggleDropdown(this)">
                                    <i class='bx bx-dots-horizontal-rounded'></i>
                                </button>
                                <div class="dropdown-menu" style="display: none;">
                                    <ul>
                                        <li><a href="#" onclick="viewDriverDetails(<?php echo $driver['driverId'] ?? 0; ?>)">View Details</a></li>
                                        <li><a href="#" onclick="exportDriverData(<?php echo $driver['driverId'] ?? 0; ?>)">Export Data</a></li>
                                        <?php if (isSuperAdmin() || hasPermission('manage_drivers')): ?>
                                            <li><a href="#" onclick="assignDriver(<?php echo $order['orderId']; ?>)">Assign Driver</a></li>
                                        <?php endif; ?>
                                    </ul>
                                </div>
                            </div>
                        </div>
                        <div class="driver-details">
                            <?php if ($driver): ?>
                                <img src="<?php echo htmlspecialchars($driver['image'] ?: '../assets/images/default-user.png'); ?>" alt="Driver">
                                <div class="driver-text">
                                    <span class="name"><?php echo htmlspecialchars($driver['name']); ?></span>
                                    <span class="status <?php echo strtolower($driver['status']); ?>"><?php echo htmlspecialchars($driver['status']); ?></span>
                                    <p>Phone: <a href="tel:<?php echo htmlspecialchars($driver['phone']); ?>"><?php echo htmlspecialchars($driver['phone']); ?></a></p>
                                    <p>Vehicle: <?php echo htmlspecialchars($driver['vehicleType'] ?: 'N/A'); ?> (<?php echo htmlspecialchars($driver['vehicleNumber'] ?: 'N/A'); ?>)</p>
                                </div>
                                <div class="driver-actions">
                                    <span class="icon" onclick="sendDriverMessage(<?php echo $driver['driverId']; ?>, '<?php echo htmlspecialchars($driver['phone']); ?>')"><i class='bx bx-message'></i></span>
                                    <span class="icon" onclick="callDriver('<?php echo htmlspecialchars($driver['phone']); ?>')"><i class='bx bx-phone'></i></span>
                                </div>
                            <?php else: ?>
                                <p>No driver assigned.</p>
                                <?php if (isSuperAdmin() || hasPermission('manage_drivers')): ?>
                                    <button class="action-btn" onclick="assignDriver(<?php echo $order['orderId']; ?>)">Assign Driver</button>
                                <?php endif; ?>
                            <?php endif; ?>
                        </div>
                    </div>
                </div>
            </div>

            <footer>
                <p>Copyright © 2025 OfferHub <a href="#">Privacy Policy</a> <a href="#">Terms & Conditions</a> <a href="#">Contact</a></p>
            </footer>
        </main>
    </div>
    <script>
        const csrfToken = '<?php echo htmlspecialchars($_SESSION['csrf_token']); ?>';
        let map, driverMarker;

        // Initialize Google Map
        function initMap() {
            const warehouse = <?php echo json_encode($config['warehouse_location'] ?? ['lat' => 6.5244, 'lng' => 3.3792]); ?>;
            const customerAddress = '<?php echo addslashes($order['address'] ?: ''); ?>';
            
            map = new google.maps.Map(document.getElementById('map'), {
                center: warehouse,
                zoom: 10
            });

            // Geocode customer address
            const geocoder = new google.maps.Geocoder();
            if (customerAddress) {
                geocoder.geocode({ address: customerAddress }, (results, status) => {
                    if (status === 'OK' && results[0]) {
                        const customerLocation = results[0].geometry.location;
                        new google.maps.Marker({
                            position: customerLocation,
                            map,
                            title: 'Customer',
                            icon: 'http://maps.google.com/mapfiles/ms/icons/green-dot.png'
                        });
                        map.setCenter(customerLocation);
                    } else {
                        console.error('Geocoding failed:', status);
                        window.showAlert('error', 'Map Error', 'Failed to geocode customer address.');
                    }
                });
            }

            // Add warehouse marker
            new google.maps.Marker({
                position: warehouse,
                map,
                title: 'OfferHub Warehouse'
            });

            // Add driver marker
            <?php if ($driver && $tracking && !empty(end($tracking)['latitude'])): ?>
                const driverLocation = {
                    lat: <?php echo floatval(end($tracking)['latitude']); ?>,
                    lng: <?php echo floatval(end($tracking)['longitude']); ?>
                };
                driverMarker = new google.maps.Marker({
                    position: driverLocation,
                    map,
                    title: '<?php echo addslashes($driver['name'] ?? 'Driver'); ?>',
                    icon: 'http://maps.google.com/mapfiles/ms/icons/blue-dot.png'
                });
            <?php endif; ?>
        }

        // Real-time tracking updates
        function startTrackingUpdates() {
            setInterval(() => {
                fetch(`../functions/get_tracking_updates.php?orderId=${<?php echo $orderId; ?>}&_csrf=${csrfToken}`, {
                    headers: { 'X-CSRF-Token': csrfToken }
                })
                .then(response => response.json())
                .then(data => {
                    if (data.success) {
                        updateTimeline(data.tracking);
                        updateDriverLocation(data.driverLocation);
                    } else {
                        console.error('Tracking update failed:', data.error);
                    }
                })
                .catch(error => console.error('Tracking update error:', error));
            }, 30000);
        }

        function updateTimeline(tracking) {
            const timeline = document.querySelector('.order-tracking .timeline');
            timeline.innerHTML = '';
            if (!tracking.length) {
                timeline.innerHTML = '<p>No tracking information available.</p>';
                return;
            }
            tracking.forEach(event => {
                const item = document.createElement('div');
                item.className = `timeline-item ${event.status.toLowerCase()}`;
                item.innerHTML = `
                    <span class="time">${new Date(event.createdAt).toLocaleString('en-US', { month: 'short', day: 'numeric', year: 'numeric', hour: 'numeric', minute: 'numeric', hour12: true })}</span>
                    <span class="status">${event.status}${event.notes ? ' (' + event.notes + ')' : ''}</span>
                `;
                timeline.appendChild(item);
            });
        }

        function updateDriverLocation(location) {
            if (location && driverMarker && location.latitude && location.longitude) {
                driverMarker.setPosition(new google.maps.LatLng(location.latitude, location.longitude));
            }
        }

        function sendMessage(userId, email) {
            const message = prompt('Enter message for customer:');
            if (message) {
                fetch('../functions/send_message.php', {
                    method: 'POST',
                    headers: { 'X-CSRF-Token': csrfToken, 'Content-Type': 'application/json' },
                    body: JSON.stringify({ userId, email, message, orderId: <?php echo $orderId; ?> })
                })
                .then(response => response.json())
                .then(data => window.showAlert(data.success ? 'success' : 'error', 'Send Message', data.error || 'Message sent successfully'))
                .catch(error => window.showAlert('error', 'Send Message', 'Failed to send message: ' + error.message));
            }
        }

        function callCustomer(phone) {
            window.showAlert('info', 'Call Customer', `Initiating call to ${phone} (requires Twilio integration).`);
        }

        function sendDriverMessage(driverId, phone) {
            const message = prompt('Enter message for driver:');
            if (message) {
                fetch('../functions/send_driver_message.php', {
                    method: 'POST',
                    headers: { 'X-CSRF-Token': csrfToken, 'Content-Type': 'application/json' },
                    body: JSON.stringify({ driverId, phone, message, orderId: <?php echo $orderId; ?> })
                })
                .then(response => response.json())
                .then(data => window.showAlert(data.success ? 'success' : 'error', 'Send Driver Message', data.error || 'Message sent successfully'))
                .catch(error => window.showAlert('error', 'Send Driver Message', 'Failed to send message: ' + error.message));
            }
        }

        function callDriver(phone) {
            window.showAlert('info', 'Call Driver', `Initiating call to ${phone} (requires Twilio integration).`);
        }

        function assignDriver(orderId) {
            fetch('../functions/assign_driver.php', {
                method: 'POST',
                headers: { 'X-CSRF-Token': csrfToken, 'Content-Type': 'application/json' },
                body: JSON.stringify({ orderId })
            })
            .then(response => response.json())
            .then(data => window.showAlert(data.success ? 'success' : 'error', 'Assign Driver', data.error || 'Driver assigned successfully'))
            .catch(error => window.showAlert('error', 'Assign Driver', 'Failed to assign driver: ' + error.message));
        }

        function exportCustomerData(userId) {
            window.location.href = `customers.php?export=csv&userId=${userId}&_csrf=${csrfToken}`;
        }

        function exportDriverData(driverId) {
            window.location.href = `drivers.php?export=csv&driverId=${driverId}&_csrf=${csrfToken}`;
        }

        function viewTrackingDetails(orderId) {
            window.showAlert('info', 'Tracking Details', 'Detailed tracking view not implemented.');
        }

        function updateTrackingStatus(orderId) {
            const status = prompt('Enter new tracking status (pending, processing, shipped, delivered, cancelled):');
            if (status && ['pending', 'processing', 'shipped', 'delivered', 'cancelled'].includes(status.toLowerCase())) {
                fetch('../functions/update_tracking.php', {
                    method: 'POST',
                    headers: { 'X-CSRF-Token': csrfToken, 'Content-Type': 'application/json' },
                    body: JSON.stringify({ orderId, status })
                })
                .then(response => response.json())
                .then(data => {
                    window.showAlert(data.success ? 'success' : 'error', 'Update Tracking', data.error || 'Tracking status updated');
                    if (data.success) location.reload();
                })
                .catch(error => window.showAlert('error', 'Update Tracking', 'Failed to update tracking: ' + error.message));
            } else {
                window.showAlert('error', 'Update Tracking', 'Invalid status entered');
            }
        }

        function viewDriverDetails(driverId) {
            window.location.href = `drivers.php?id=${driverId}&_csrf=${csrfToken}`;
        }

        function exportToCSV() {
            window.location.href = `track_order.php?orderId=${<?php echo $orderId; ?>}&export=csv&_csrf=${csrfToken}`;
        }

        function filterNotifications(type) {
            const notifications = document.querySelectorAll('.notification');
            notifications.forEach(n => {
                n.style.display = type === 'unread' && !n.classList.contains('unread') ? 'none' : 'flex';
            });
            document.querySelectorAll('.notification-nav-buttons button').forEach(btn => btn.classList.remove('active'));
            event.target.classList.add('active');
        }

        function markAllAsRead() {
            fetch('../functions/mark_notifications_read.php', {
                method: 'POST',
                headers: { 'X-CSRF-Token': csrfToken, 'Content-Type': 'application/json' },
                body: JSON.stringify({ adminId: <?php echo $_SESSION['admin_id']; ?> })
            })
            .then(response => response.json())
            .then(data => {
                window.showAlert(data.success ? 'success' : 'error', 'Notifications', data.error || 'All notifications marked as read');
                if (data.success) location.reload();
            })
            .catch(error => window.showAlert('error', 'Notifications', 'Failed to mark notifications as read: ' + error.message));
        }

        // Initialize map and tracking
        document.addEventListener('DOMContentLoaded', () => {
            try {
                if (!google || !google.maps) {
                    throw new Error('Google Maps API not loaded');
                }
                initMap();
                startTrackingUpdates();
            } catch (error) {
                console.error('Map initialization error:', error);
                window.showAlert('error', 'Map Error', 'Failed to load map. Please check your Google Maps API key.');
            }
        });
    </script>
</body>
</html>