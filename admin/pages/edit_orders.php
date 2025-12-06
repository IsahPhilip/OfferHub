<?php
session_start();
require_once __DIR__ . '/../middleware/auth.php';
require_once __DIR__ . '/../functions/permissions.php';
require_once __DIR__ . '/../functions/alert_helper.php';
require_once __DIR__ . '/../functions/activity_logger.php';
require_once __DIR__ . '/../../config/config.php';

// Ensure admin has permission
if (!isSuperAdmin() && !hasPermission('view_orders')) {
    setAlert('error', 'Access Denied', 'You do not have permission to view orders.');
    header('Location: orders.php');
    exit;
}

$order_id = isset($_GET['order_id']) && is_numeric($_GET['order_id']) ? (int)$_GET['order_id'] : 0;
if ($order_id === 0) {
    setAlert('error', 'Error', 'Invalid order ID');
    header('Location: orders.php');
    exit;
}

// Fetch order details
$order_query = "
    SELECT o.orderId, o.userId, o.total, o.status, o.createdAt, o.couponCode, u.email, sa.shippingAddressLine1, sa.shippingCity, sa.shippingCountry
    FROM orders o
    JOIN users u ON o.userId = u.userId
    LEFT JOIN shipping_addresses sa ON o.userId = sa.userId
    WHERE o.orderId = ?
";
$order_stmt = mysqli_prepare($conn, $order_query);
mysqli_stmt_bind_param($order_stmt, 'i', $order_id);
mysqli_stmt_execute($order_stmt);
$order_result = mysqli_stmt_get_result($order_stmt);
$order = mysqli_fetch_assoc($order_result);
mysqli_stmt_close($order_stmt);

if (!$order) {
    setAlert('error', 'Error', 'Order not found.');
    header('Location: orders.php');
    exit;
}

// Fetch order items
$items_query = "
    SELECT oi.productId, oi.quantity, oi.size, oi.color, oi.price, oi.subtotal, p.name, pi.imageURL
    FROM order_items oi
    JOIN products p ON oi.productId = p.productId
    LEFT JOIN product_images pi ON p.productId = pi.productId AND pi.isMain = TRUE
    WHERE oi.orderId = ?
";
$items_stmt = mysqli_prepare($conn, $items_query);
mysqli_stmt_bind_param($items_stmt, 'i', $order_id);
mysqli_stmt_execute($items_stmt);
$items_result = mysqli_stmt_get_result($items_stmt);
$order_items = [];
while ($row = mysqli_fetch_assoc($items_result)) {
    $order_items[] = $row;
}
mysqli_stmt_close($items_stmt);

// Fetch payment details
$payment_query = "SELECT paymentMethod, amount, paymentDate FROM payments WHERE orderId = ?";
$payment_stmt = mysqli_prepare($conn, $payment_query);
mysqli_stmt_bind_param($payment_stmt, 'i', $order_id);
mysqli_stmt_execute($payment_stmt);
$payment_result = mysqli_stmt_get_result($payment_stmt);
$payment = mysqli_fetch_assoc($payment_result);
mysqli_stmt_close($payment_stmt);

// Fetch tracking number
$tracking_query = "SELECT tracking_number FROM order_tracking WHERE orderId = ? LIMIT 1";
$tracking_stmt = mysqli_prepare($conn, $tracking_query);
mysqli_stmt_bind_param($tracking_stmt, 'i', $order_id);
mysqli_stmt_execute($tracking_stmt);
$tracking_result = mysqli_stmt_get_result($tracking_stmt);
$tracking = mysqli_fetch_assoc($tracking_result);
$tracking_number = $tracking['tracking_number'] ?? '';
mysqli_stmt_close($tracking_stmt);

// Handle tracking number update
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['update_tracking'])) {
    $new_tracking = trim($_POST['tracking_number']);
    if ($new_tracking) {
        $update_query = "
            INSERT INTO order_tracking (orderId, tracking_number, updatedAt)
            VALUES (?, ?, NOW())
            ON DUPLICATE KEY UPDATE tracking_number = ?, updatedAt = NOW()
        ";
        $update_stmt = mysqli_prepare($conn, $update_query);
        mysqli_stmt_bind_param($update_stmt, 'iss', $order_id, $new_tracking, $new_tracking);
        if (mysqli_stmt_execute($update_stmt)) {
            setAlert('success', 'Success', 'Tracking number updated successfully.');
            logActivity($conn, 'order_updated', ['orderId' => $order_id, 'field' => 'tracking_number', 'value' => $new_tracking], $_SESSION['admin_id']);
            header('Location: edit_order.php?order_id=' . $order_id);
            exit;
        } else {
            setAlert('error', 'Error', 'Failed to update tracking number.');
            error_log("Failed to update tracking number for order ID $order_id: " . mysqli_error($conn));
        }
        mysqli_stmt_close($update_stmt);
    } else {
        setAlert('error', 'Error', 'Tracking number cannot be empty.');
    }
}

// Fetch admin profile
$adminQuery = "SELECT adminId, adminName, adminImage, role, permissions FROM admin WHERE adminId = ?";
$adminStmt = mysqli_prepare($conn, $adminQuery);
mysqli_stmt_bind_param($adminStmt, 'i', $_SESSION['admin_id']);
mysqli_stmt_execute($adminStmt);
$admin = mysqli_stmt_get_result($adminStmt)->fetch_assoc();
mysqli_stmt_close($adminStmt);
$permissions = $admin['permissions'] ? json_decode($admin['permissions'], true) : [];

$currentPage = 'orders';
?>

<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Edit Order #<?php echo htmlspecialchars($order_id); ?> - OfferHub Admin</title>
    <link rel="stylesheet" href="../assets/css/style.css">
    <link href="https://unpkg.com/boxicons@2.1.2/css/boxicons.min.css" rel="stylesheet">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.0.0/css/all.min.css">
    <style>
        .order-details-card, .order-items, .form-container {
            background: #fff;
            border-radius: 8px;
            box-shadow: 0 2px 4px rgba(0,0,0,0.1);
            padding: 15px;
            margin-bottom: 20px;
        }
        .order-details-card p, .order-items p {
            margin: 10px 0;
        }
        .status {
            padding: 5px 10px;
            border-radius: 4px;
            color: #fff;
            text-transform: capitalize;
        }
        .status.pending { background: #ffa500; }
        .status.processing { background: #1e90ff; }
        .status.shipped { background: #32cd32; }
        .status.delivered { background: #228b22; }
        .status.cancelled { background: #ff4500; }
        .order-item-card {
            display: flex;
            gap: 15px;
            padding: 10px;
            border-bottom: 1px solid #e0e0e0;
        }
        .item-img img {
            width: 80px;
            height: 80px;
            object-fit: cover;
            border-radius: 4px;
        }
        .form-group {
            margin-bottom: 15px;
        }
        .form-group input, .form-group select {
            width: 100%;
            padding: 8px;
            border: 1px solid #e0e0e0;
            border-radius: 4px;
        }
        .form-btn {
            background: var(--orange);
            color: #fff;
            border: none;
            padding: 10px;
            border-radius: 4px;
            cursor: pointer;
        }
        .form-btn:hover {
            background: #e66b00;
        }
        @media (max-width: 768px) {
            .order-item-card {
                flex-direction: column;
            }
            .item-img img {
                width: 100%;
                max-width: 150px;
            }
        }
    </style>
</head>
<body>
    <?php require __DIR__ . '/../functions/alert.php'; ?>
    <div class="wrapper">
        <!-- Sidebar -->
        <?php include __DIR__ . '/../components/sidebar.php' ?>

        <!-- Main Content -->
        <main class="main-content">
            <header>
                <h1>Edit Order #<?php echo htmlspecialchars($order_id); ?></h1>
                <div class="header-tools">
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

            <div class="panels">
                <div class="middle-panel">
                    <div class="order-details-card">
                        <h3>Order Details</h3>
                        <p><strong>Order ID:</strong> <?php echo htmlspecialchars($order['orderId']); ?></p>
                        <p><strong>Customer Email:</strong> <?php echo htmlspecialchars($order['email']); ?></p>
                        <p><strong>Order Date:</strong> <?php echo date('F j, Y, g:i A', strtotime($order['createdAt'])); ?></p>
                        <p><strong>Status:</strong> <span class="status <?php echo htmlspecialchars(strtolower($order['status'])); ?>"><?php echo htmlspecialchars(ucfirst($order['status'])); ?></span></p>
                        <p><strong>Total:</strong> ₦<?php echo number_format($order['total'], 2); ?></p>
                        <p><strong>Coupon Code:</strong> <?php echo htmlspecialchars($order['couponCode'] ?: 'N/A'); ?></p>
                        <p><strong>Shipping Address:</strong> <?php echo htmlspecialchars($order['shippingAddressLine1'] . ', ' . $order['shippingCity'] . ', ' . $order['shippingCountry']); ?></p>
                        <p><strong>Payment Method:</strong> <?php echo htmlspecialchars($payment['paymentMethod'] ?: 'N/A'); ?></p>
                        <p><strong>Payment Amount:</strong> ₦<?php echo number_format($payment['amount'] ?? $order['total'], 2); ?></p>
                        <p><strong>Payment Date:</strong> <?php echo htmlspecialchars($payment['paymentDate'] ? date('F j, Y, g:i A', strtotime($payment['paymentDate'])) : 'N/A'); ?></p>
                    </div>

                    <div class="form-container">
                        <h3>Update Tracking Number</h3>
                        <form method="POST">
                            <div class="form-group">
                                <input type="text" name="tracking_number" value="<?php echo htmlspecialchars($tracking_number); ?>" placeholder="Enter tracking number" aria-label="Tracking number">
                            </div>
                            <button type="submit" name="update_tracking" class="form-btn">Update Tracking</button>
                        </form>
                    </div>

                    <div class="order-items">
                        <h3>Order Items</h3>
                        <?php if (empty($order_items)): ?>
                            <p>No items found for this order.</p>
                        <?php else: ?>
                            <?php foreach ($order_items as $item): ?>
                                <div class="order-item-card">
                                    <div class="item-img">
                                        <img src="<?php echo htmlspecialchars($item['imageURL'] ? '../' . $item['imageURL'] : '../assets/images/placeholder.jpg'); ?>" alt="<?php echo htmlspecialchars($item['name']); ?>">
                                    </div>
                                    <div class="item-details">
                                        <h4><?php echo htmlspecialchars($item['name']); ?></h4>
                                        <?php if ($item['color']): ?>
                                            <p>Color: <?php echo htmlspecialchars($item['color']); ?></p>
                                        <?php endif; ?>
                                        <?php if ($item['size']): ?>
                                            <p>Size: <?php echo htmlspecialchars($item['size']); ?></p>
                                        <?php endif; ?>
                                        <p>Quantity: <?php echo htmlspecialchars($item['quantity']); ?></p>
                                        <p>Unit Price: ₦<?php echo number_format($item['price'], 2); ?></p>
                                        <p>Subtotal: ₦<?php echo number_format($item['subtotal'], 2); ?></p>
                                    </div>
                                </div>
                            <?php endforeach; ?>
                        <?php endif; ?>
                    </div>

                    <a href="orders.php" class="form-btn">Back to Orders</a>
                </div>
            </div>
        </main>
    </div>

    <script>
        function toggleUserMenu() {
            const userMenu = document.getElementById('user-menu');
            const isExpanded = userMenu.style.display === 'block';
            userMenu.style.display = isExpanded ? 'none' : 'block';
            document.querySelector('.user-profile').setAttribute('aria-expanded', !isExpanded);
        }

        document.addEventListener('click', function(e) {
            const userMenu = document.getElementById('user-menu');
            const userProfile = document.querySelector('.user-profile');
            if (!userProfile.contains(e.target) && !userMenu.contains(e.target)) {
                userMenu.style.display = 'none';
                userProfile.setAttribute('aria-expanded', 'false');
            }
        });
    </script>
</body>
</html>
?>