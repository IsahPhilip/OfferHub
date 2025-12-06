<?php
session_start();
require_once __DIR__ . '/../../config/config.php';
require_once __DIR__ . '/../../functions/tracking_helper.php';
require_once __DIR__ . '/../../functions/activity_logger.php';
require_once __DIR__ . '/../../functions/traffic_logger.php';

// Generate CSRF token
if (!isset($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}

$order_id = $_GET['order_id'] ?? null;
$user_id = $_SESSION['user_id'] ?? null;

if (!$order_id || !$user_id || !is_numeric($order_id)) {
    setAlert('error', 'Error', 'Invalid order or user');
    error_log("Invalid order_id or user_id: order_id=$order_id, user_id=$user_id");
    header('Location: ../../index.php');
    exit;
}

// Log traffic
logTraffic($conn, 'order_confirmation', $user_id);

// Fetch order details from database
$order_query = "
    SELECT o.orderId, o.total, o.status, o.createdAt, p.paymentMethod, p.amount, p.paymentDate
    FROM orders o
    LEFT JOIN payments p ON o.orderId = p.orderId
    WHERE o.orderId = ? AND o.userId = ? AND o.archived = 0 AND o.deletedAt IS NULL
";
$order_stmt = mysqli_prepare($conn, $order_query);
mysqli_stmt_bind_param($order_stmt, "ii", $order_id, $user_id);
mysqli_stmt_execute($order_stmt);
$order = mysqli_stmt_get_result($order_stmt)->fetch_assoc();
mysqli_stmt_close($order_stmt);

if (!$order) {
    setAlert('error', 'Error', 'Order not found');
    error_log("Order not found: order_id=$order_id, user_id=$user_id");
    header('Location: ../../index.php');
    exit;
}

// Update order status to processing if pending
if ($order['status'] === 'pending') {
    mysqli_begin_transaction($conn);
    try {
        $update_status_query = "UPDATE orders SET status = 'processing', updatedAt = NOW() WHERE orderId = ? AND userId = ?";
        $update_status_stmt = mysqli_prepare($conn, $update_status_query);
        mysqli_stmt_bind_param($update_status_stmt, "ii", $order_id, $user_id);
        if (!mysqli_stmt_execute($update_status_stmt)) {
            throw new Exception("Failed to update order status: " . mysqli_error($conn));
        }
        mysqli_stmt_close($update_status_stmt);

        // Check for existing tracking events
        $tracking_check_query = "SELECT COUNT(*) as count FROM order_tracking WHERE orderId = ?";
        $tracking_check_stmt = mysqli_prepare($conn, $tracking_check_query);
        mysqli_stmt_bind_param($tracking_check_stmt, "i", $order_id);
        mysqli_stmt_execute($tracking_check_stmt);
        $tracking_count = mysqli_fetch_assoc(mysqli_stmt_get_result($tracking_check_stmt))['count'];
        mysqli_stmt_close($tracking_check_stmt);

        if ($tracking_count == 0) {
            $tracking_number = generateTrackingNumber($order_id);
            addTrackingEvent($conn, $order_id, 'processing', 'Lagos Warehouse', 'Order received and being prepared', $tracking_number, $config['default_carrier'] ?? 'DHL', $config['warehouse_location']['lat'] ?? 6.5244, $config['warehouse_location']['lng'] ?? 3.3792);
        }

        mysqli_commit($conn);
    } catch (Exception $e) {
        mysqli_rollback($conn);
        error_log("Order confirmation failed for order_id=$order_id: " . $e->getMessage());
        setAlert('error', 'Error', 'Failed to process order confirmation');
        header('Location: ../../index.php');
        exit;
    }
}

// Fetch order items
$items_query = "
    SELECT oi.productId, oi.quantity, oi.size, oi.color, oi.price, oi.subtotal, p.name, pi.imageURL
    FROM order_items oi
    JOIN products p ON oi.productId = p.productId
    LEFT JOIN product_images pi ON p.productId = pi.productId AND pi.isMain = TRUE
    WHERE oi.orderId = ? AND p.deletedAt IS NULL
";
$items_stmt = mysqli_prepare($conn, $items_query);
mysqli_stmt_bind_param($items_stmt, "i", $order_id);
mysqli_stmt_execute($items_stmt);
$order_items = mysqli_fetch_all(mysqli_stmt_get_result($items_stmt), MYSQLI_ASSOC);
mysqli_stmt_close($items_stmt);

// Log view
logActivity($conn, 'view_order_confirmation', ['order_id' => $order_id, 'status' => $order['status']], $user_id);
?>

<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Order Confirmation - OfferHub</title>
    <link rel="stylesheet" href="../../public/assets/css/style.css">
    <link rel="stylesheet" href="../../public/assets/css/order_confirmation.css">
    <link href="https://unpkg.com/boxicons@2.1.2/css/boxicons.min.css" rel="stylesheet">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.0.0/css/all.min.css">
</head>
<body>
    <?php require __DIR__ . '../../components/header.php'; ?>
    <?php require __DIR__ . '/../../functions/alert.php'; ?>

    <div class="container">
        <div class="container-header">
            <div class="breadcrumb">
                <a href="../../index.php">Home</a> > <a href="../pages/cart.php">Cart</a> > <a href="../pages/checkout.php">Checkout</a> > <span>Order Confirmation</span>
            </div>
        </div>

        <div class="confirmation-container">
            <div class="confirmation-header">
                <i class="fas fa-check-circle"></i>
                <h2>Thank You for Your Order!</h2>
                <p>Your order has been successfully placed and is being processed.</p>
            </div>

            <div class="order-details-card">
                <h3>Order Details</h3>
                <p><strong>Order #:</strong> <span id="order-id"><?php echo htmlspecialchars($order['orderId']); ?></span></p>
                <p><strong>Status:</strong> <span id="order-status" class="status <?php echo htmlspecialchars(strtolower($order['status'])); ?>"><?php echo htmlspecialchars(ucfirst($order['status'])); ?></span></p>
                <p><strong>Order Date:</strong> <?php echo htmlspecialchars(date('F j, Y, g:i A', strtotime($order['createdAt']))); ?></p>
                <p><strong>Payment Amount:</strong> ₦<?php echo number_format($order['amount'] ?? $order['total'], 2); ?></p>
                <p><strong>Payment Method:</strong> <?php echo htmlspecialchars($order['paymentMethod'] ?: 'N/A'); ?></p>
                <p><strong>Payment Date:</strong> <?php echo htmlspecialchars($order['paymentDate'] ? date('F j, Y, g:i A', strtotime($order['paymentDate'])) : 'N/A'); ?></p>
                <p><strong>Tracking Number:</strong> <span id="tracking-number">N/A</span></p>
            </div>

            <div class="order-items">
                <h3>Order Items</h3>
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
            </div>

            <div class="order-total-card">
                <h3>Order Total</h3>
                <p>₦<?php echo number_format($order['total'], 2); ?></p>
            </div>

            <a href="../../index.php" class="continue-shopping-btn">Continue Shopping</a>
        </div>
    </div>

    <?php require_once __DIR__ . '../../components/footer.php'; ?>

    <script>
        document.addEventListener('DOMContentLoaded', () => {
            // Polling for order updates
            const userId = <?php echo $user_id; ?>;
            const orderId = <?php echo $order_id; ?>;
            let lastUpdate = '<?php echo date('Y-m-d H:i:s'); ?>';
            const csrfToken = '<?php echo htmlspecialchars($_SESSION['csrf_token']); ?>';
            let retryCount = 0;
            const maxRetries = 3;

            function pollOrderUpdates() {
                fetch(`../../functions/check_updates.php?userId=${userId}&orderId=${orderId}&lastUpdate=${encodeURIComponent(lastUpdate)}&context=order_confirmation_updates&csrf_token=${encodeURIComponent(csrfToken)}`)
                    .then(response => {
                        if (!response.ok) throw new Error(`HTTP error: ${response.status}`);
                        return response.json();
                    })
                    .then(data => {
                        retryCount = 0; // Reset retry count on success
                        if (data.success) {
                            if (data.order) {
                                const statusElement = document.getElementById('order-status');
                                statusElement.textContent = data.order.status.charAt(0).toUpperCase() + data.order.status.slice(1);
                                statusElement.className = `status ${data.order.status.toLowerCase()}`;
                            }
                            if (data.tracking) {
                                const trackingElement = document.getElementById('tracking-number');
                                trackingElement.textContent = data.tracking.tracking_number || 'N/A';
                            }
                            if (data.notifications && data.notifications.length > 0) {
                                data.notifications.forEach(notification => {
                                    showAlert('info', notification.title, notification.message);
                                });
                            }
                            lastUpdate = data.lastUpdate;
                        }
                        setTimeout(pollOrderUpdates, 5000); // Poll every 5 seconds
                    })
                    .catch(error => {
                        console.error('Order poll error:', error);
                        if (retryCount < maxRetries) {
                            retryCount++;
                            setTimeout(pollOrderUpdates, 5000 * retryCount); // Exponential backoff
                        } else {
                            showAlert('error', 'Error', 'Failed to fetch order updates. Please refresh the page.');
                        }
                    });
            }
            pollOrderUpdates();
        });
    </script>
</body>
</html>