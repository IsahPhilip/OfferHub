<?php
session_start();
require __DIR__ . '/../../config/config.php';

// Mark notification as read if notification_id is provided
if (isset($_GET['notification_id']) && is_numeric($_GET['notification_id'])) {
    $notificationId = (int)$_GET['notification_id'];
    $user_id = (int)$_SESSION['user_id'];
    $query = "UPDATE notifications SET isRead = 1 WHERE notificationId = ? AND userId = ?";
    $stmt = mysqli_prepare($conn, $query);
    mysqli_stmt_bind_param($stmt, 'ii', $notificationId, $user_id);
    mysqli_stmt_execute($stmt);
    mysqli_stmt_close($stmt);
    setAlert('success', 'Success', 'Notification marked as read');
}

// Get and validate order_id
$order_id = isset($_GET['order_id']) && is_numeric($_GET['order_id']) && $_GET['order_id'] > 0 ? (int)$_GET['order_id'] : 0;
$user_id = (int)$_SESSION['user_id'];

if ($order_id === 0) {
    setAlert('error', 'Error', 'Invalid order ID');
    header('Location: ../../index.php');
    exit;
}

// Fetch order details
$order_query = "
    SELECT o.orderId, o.total, o.status, o.createdAt, p.paymentMethod, p.amount, p.paymentDate
    FROM orders o
    LEFT JOIN payments p ON o.orderId = p.orderId
    WHERE o.orderId = ? AND o.userId = ?
";
$order_stmt = mysqli_prepare($conn, $order_query);
mysqli_stmt_bind_param($order_stmt, 'ii', $order_id, $user_id);
mysqli_stmt_execute($order_stmt);
$order_result = mysqli_stmt_get_result($order_stmt);
$order = mysqli_fetch_assoc($order_result);
mysqli_stmt_close($order_stmt);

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

// Fetch tracking number (if available)
$tracking_number = null;
if ($order) {
    $tracking_query = "SELECT tracking_number FROM order_tracking WHERE orderId = ? LIMIT 1";
    $tracking_stmt = mysqli_prepare($conn, $tracking_query);
    mysqli_stmt_bind_param($tracking_stmt, "i", $order_id);
    mysqli_stmt_execute($tracking_stmt);
    $tracking_result = mysqli_stmt_get_result($tracking_stmt);
    $tracking = mysqli_fetch_assoc($tracking_result);
    $tracking_number = $tracking['tracking_number'] ?? null;
    mysqli_stmt_close($tracking_stmt);
}
?>

<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Order Details - OfferHub</title>
    <link rel="stylesheet" href="../../public/assets/css/style.css">
    <link rel="stylesheet" href="../../public/assets/css/order.css">
    <link href="https://unpkg.com/boxicons@2.1.2/css/boxicons.min.css" rel="stylesheet">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.0.0/css/all.min.css">
</head>
<body>
    <?php require __DIR__ . '../../components/header.php'; ?>
    <?php require __DIR__ . '/../../functions/alert.php'; ?>

    <div class="container">
        <div class="container-header">
            <div class="breadcrumb">
                <a href="../../index.php">Home</a> > <a href="../pages/notification.php">Notifications</a> > <span>Order Details</span>
            </div>
        </div>

        <div class="order-container">
            <h2>Order Details</h2>
            <?php if (!$order): ?>
                <div class="no-order">
                    <i class="fas fa-exclamation-circle"></i>
                    <p>Order not found or you do not have access to this order.</p>
                    <a href="../../index.php" class="continue-shopping">Continue Shopping</a>
                </div>
            <?php else: ?>
                <div class="order-details-card">
                    <h3>Order #<?php echo htmlspecialchars($order['orderId']); ?></h3>
                    <p><strong>Status:</strong> <span class="status <?php echo htmlspecialchars(strtolower($order['status'])); ?>"><?php echo htmlspecialchars(ucfirst($order['status'])); ?></span></p>
                    <p><strong>Order Date:</strong> <?php echo htmlspecialchars(date('F j, Y, g:i A', strtotime($order['createdAt']))); ?></p>
                    <p><strong>Payment Amount:</strong> ₦<?php echo number_format($order['amount'] ?? $order['total'], 2); ?></p>
                    <p class="payment-method">
                        <strong>Payment Method:</strong>
                        <img src="../../public/assets/icons/<?php echo htmlspecialchars(strtolower($order['paymentMethod'] ?: 'card')); ?>.png"
                             alt="<?php echo htmlspecialchars($order['paymentMethod'] ?: 'N/A'); ?>"
                             onerror="this.src='../../public/assets/icons/card.png'">
                        <?php echo htmlspecialchars($order['paymentMethod'] ?: 'N/A'); ?>
                    </p>
                    <p><strong>Payment Date:</strong> <?php echo htmlspecialchars($order['paymentDate'] ? date('F j, Y, g:i A', strtotime($order['paymentDate'])) : 'N/A'); ?></p>
                    <p><strong>Tracking Number:</strong>
                        <?php if ($tracking_number): ?>
                            <a href="https://courier.com/track?number=<?php echo htmlspecialchars($tracking_number); ?>" target="_blank"><?php echo htmlspecialchars($tracking_number); ?></a>
                        <?php else: ?>
                            N/A
                        <?php endif; ?>
                    </p>
                    <div class="order-total-card">
                        <h3>Order Total</h3>
                        <p>₦<?php echo number_format($order['total'], 2); ?></p>
                    </div>
                    <div class="action-links">
                        <a href="../pages/order_tracking.php?order_id=<?php echo htmlspecialchars($order['orderId']); ?>" class="track-order">Track Order</a>
                        <a href="../pages/notification.php" class="back-to-notifications">Back to Notifications</a>
                    </div>
                </div>

                <div class="order-items">
                    <h3>Order Items</h3>
                    <?php if (empty($order_items)): ?>
                        <div class="no-order">
                            <i class="fas fa-shopping-bag"></i>
                            <p>No items found for this order.</p>
                        </div>
                    <?php else: ?>
                        <?php foreach ($order_items as $item): ?>
                            <div class="order-item-card">
                                <div class="item-img">
                                    <img src="<?php echo htmlspecialchars($item['imageURL'] ? '../../' . $item['imageURL'] : '../../public/assets/images/placeholder.jpg'); ?>" alt="<?php echo htmlspecialchars($item['name']); ?>">
                                </div>
                                <div class="item-details">
                                    <h4 class="item-name"><?php echo htmlspecialchars($item['name']); ?></h4>
                                    <?php if ($item['color']): ?>
                                        <p class="item-info">Color: <?php echo htmlspecialchars($item['color']); ?></p>
                                    <?php endif; ?>
                                    <?php if ($item['size']): ?>
                                        <p class="item-info">Size: <?php echo htmlspecialchars($item['size']); ?></p>
                                    <?php endif; ?>
                                    <p class="item-info">Quantity: <?php echo htmlspecialchars($item['quantity']); ?></p>
                                    <p class="item-info">Unit Price: ₦<?php echo number_format($item['price'], 2); ?></p>
                                    <p class="item-price">Subtotal: ₦<?php echo number_format($item['subtotal'], 2); ?></p>
                                </div>
                            </div>
                        <?php endforeach; ?>
                    <?php endif; ?>
                </div>

                <a href="../../index.php" class="continue-shopping">Continue Shopping</a>
            <?php endif; ?>
        </div>
    </div>

    <?php require __DIR__ . '../../components/footer.php'; ?>
</body>
</html>