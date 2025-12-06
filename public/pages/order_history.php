<?php
session_start();
require __DIR__ . '/../../config/config.php';
require __DIR__ . '/../../functions/activity_logger.php';

// Generate CSRF token
if (!isset($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}

$user_id = $_SESSION['user_id'] ?? null;

if (!$user_id) {
    setAlert('error', 'Error', 'Please log in to view your order history');
    header('Location: pages/login.php?redirect=order_history');
    exit;
}

// Fetch orders and tracking numbers
$orders_query = "
    SELECT o.orderId, o.total, o.status, o.createdAt, p.paymentMethod, p.amount, p.paymentDate,
           (SELECT tracking_number FROM order_tracking WHERE orderId = o.orderId LIMIT 1) as tracking_number
    FROM orders o
    LEFT JOIN payments p ON o.orderId = p.orderId
    WHERE o.userId = ? AND o.archived = 0 AND o.deletedAt IS NULL
    ORDER BY o.createdAt DESC
";
$orders_stmt = mysqli_prepare($conn, $orders_query);
mysqli_stmt_bind_param($orders_stmt, "i", $user_id);
mysqli_stmt_execute($orders_stmt);
$orders = mysqli_fetch_all(mysqli_stmt_get_result($orders_stmt), MYSQLI_ASSOC);
mysqli_stmt_close($orders_stmt);

// Fetch order items
$order_items = [];
foreach ($orders as $order) {
    $items_query = "
        SELECT oi.productId, oi.quantity, oi.size, oi.color, oi.price, oi.subtotal, p.name, pi.imageURL
        FROM order_items oi
        JOIN products p ON oi.productId = p.productId
        LEFT JOIN product_images pi ON p.productId = pi.productId AND pi.isMain = TRUE
        WHERE oi.orderId = ? AND p.deletedAt IS NULL
    ";
    $items_stmt = mysqli_prepare($conn, $items_query);
    mysqli_stmt_bind_param($items_stmt, "i", $order['orderId']);
    mysqli_stmt_execute($items_stmt);
    $order_items[$order['orderId']] = mysqli_fetch_all(mysqli_stmt_get_result($items_stmt), MYSQLI_ASSOC);
    mysqli_stmt_close($items_stmt);
}

// Log view
logActivity($conn, 'view_order_history', [], $user_id);
?>

<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Order History - OfferHub</title>
    <link rel="stylesheet" href="../../public/assets/css/style.css">
    <link rel="stylesheet" href="../../public/assets/css/order_history.css">
    <link href="https://unpkg.com/boxicons@2.1.2/css/boxicons.min.css" rel="stylesheet">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.0.0/css/all.min.css">
</head>
<body>
    <?php require __DIR__ . '../../components/header.php'; ?>
    <?php require __DIR__ . '/../../functions/alert.php'; ?>

    <div class="container">
        <div class="container-header">
            <div class="breadcrumb">
                <a href="../../index.php">Home</a> > <span>Order History</span>
            </div>
        </div>

        <div class="order-history-container">
            <h2>Your Order History</h2>
            <div class="filter-container">
                <select id="status-filter">
                    <option value="all">All Orders</option>
                    <option value="pending">Pending</option>
                    <option value="processing">Processing</option>
                    <option value="shipped">Shipped</option>
                    <option value="delivered">Delivered</option>
                    <option value="cancelled">Cancelled</option>
                    <option value="partially_refunded">Partially Refunded</option>
                </select>
            </div>
            <div id="order-list">
                <?php if (empty($orders)): ?>
                    <div class="no-orders">
                        <i class="fas fa-shopping-bag"></i>
                        <p>You have no orders yet.</p>
                        <a href="../../public/pages/shop.php" class="continue-shopping">Continue Shopping</a>
                    </div>
                <?php else: ?>
                    <?php foreach ($orders as $order): ?>
                        <div class="order-card" data-order-id="<?php echo htmlspecialchars($order['orderId']); ?>" data-status="<?php echo htmlspecialchars(strtolower($order['status'])); ?>">
                            <div class="order-card-header">
                                <h3>Order #<?php echo htmlspecialchars($order['orderId']); ?></h3>
                                <div>
                                    <span class="status <?php echo htmlspecialchars(strtolower($order['status'])); ?>">
                                        <?php echo htmlspecialchars(ucfirst($order['status'])); ?>
                                    </span>
                                    <button class="toggle-items" data-order-id="<?php echo htmlspecialchars($order['orderId']); ?>" aria-expanded="false" aria-controls="items-<?php echo htmlspecialchars($order['orderId']); ?>">
                                        Show Items
                                    </button>
                                </div>
                            </div>
                            <div class="order-card-details">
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
                                <p><strong>Tracking Number:</strong> <span class="tracking-number"><?php echo htmlspecialchars($order['tracking_number'] ?: 'N/A'); ?></span></p>
                                <p><strong>Total:</strong> ₦<?php echo number_format($order['total'], 2); ?></p>
                                <div class="action-links">
                                    <a href="../pages/order_tracking.php?order_id=<?php echo htmlspecialchars($order['orderId']); ?>" class="track-order">Track Order</a>
                                    <a href="../pages/order_confirmation.php?order_id=<?php echo htmlspecialchars($order['orderId']); ?>" class="view-details">View Order Details</a>
                                </div>
                            </div>
                            <div class="order-items" id="items-<?php echo htmlspecialchars($order['orderId']); ?>">
                                <?php foreach ($order_items[$order['orderId']] as $item): ?>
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
                        </div>
                    <?php endforeach; ?>
                    <a href="../../public/pages/shop.php" class="continue-shopping">Continue Shopping</a>
                <?php endif; ?>
            </div>
        </div>
    </div>

    <?php require __DIR__ . '../../components/footer.php'; ?>

    <script>
        function renderOrderCard(order, items) {
            return `
                <div class="order-card" data-order-id="${order.orderId}" data-status="${order.status.toLowerCase()}">
                    <div class="order-card-header">
                        <h3>Order #${order.orderId}</h3>
                        <div>
                            <span class="status ${order.status.toLowerCase()}">${order.status.charAt(0).toUpperCase() + order.status.slice(1)}</span>
                            <button class="toggle-items" data-order-id="${order.orderId}" aria-expanded="false" aria-controls="items-${order.orderId}">
                                Show Items
                            </button>
                        </div>
                    </div>
                    <div class="order-card-details">
                        <p><strong>Order Date:</strong> ${new Date(order.createdAt).toLocaleString('en-US', { month: 'long', day: 'numeric', year: 'numeric', hour: 'numeric', minute: 'numeric', hour12: true })}</p>
                        <p><strong>Payment Amount:</strong> ₦${(order.amount || order.total).toFixed(2)}</p>
                        <p class="payment-method">
                            <strong>Payment Method:</strong>
                            <img src="../../public/assets/icons/${(order.paymentMethod || 'card').toLowerCase()}.png" alt="${order.paymentMethod || 'N/A'}" onerror="this.src='../../public/assets/icons/card.png'">
                            ${order.paymentMethod || 'N/A'}
                        </p>
                        <p><strong>Payment Date:</strong> ${order.paymentDate ? new Date(order.paymentDate).toLocaleString('en-US', { month: 'long', day: 'numeric', year: 'numeric', hour: 'numeric', minute: 'numeric', hour12: true }) : 'N/A'}</p>
                        <p><strong>Tracking Number:</strong> <span class="tracking-number">${order.tracking_number || 'N/A'}</span></p>
                        <p><strong>Total:</strong> ₦${order.total.toFixed(2)}</p>
                        <div class="action-links">
                            <a href="../pages/order_tracking.php?order_id=${order.orderId}" class="track-order">Track Order</a>
                            <a href="../pages/order_confirmation.php?order_id=${order.orderId}" class="view-details">View Order Details</a>
                        </div>
                    </div>
                    <div class="order-items" id="items-${order.orderId}">
                        ${items.map(item => `
                            <div class="order-item-card">
                                <div class="item-img">
                                    <img src="${item.imageURL ? '../../' + item.imageURL : '../../public/assets/images/placeholder.jpg'}" alt="${item.name}">
                                </div>
                                <div class="item-details">
                                    <h4 class="item-name">${item.name}</h4>
                                    ${item.color ? `<p class="item-info">Color: ${item.color}</p>` : ''}
                                    ${item.size ? `<p class="item-info">Size: ${item.size}</p>` : ''}
                                    <p class="item-info">Quantity: ${item.quantity}</p>
                                    <p class="item-info">Unit Price: ₦${item.price.toFixed(2)}</p>
                                    <p class="item-price">Subtotal: ₦${item.subtotal.toFixed(2)}</p>
                                </div>
                            </div>
                        `).join('')}
                    </div>
                </div>
            `;
        }

        document.addEventListener('DOMContentLoaded', () => {
            if (window.alertData && window.alertData.length > 0) {
                window.alertData.forEach(alert => showAlert(alert.type, alert.status, alert.message));
            }

            // Toggle items
            function attachToggleListeners() {
                document.querySelectorAll('.toggle-items').forEach(button => {
                    button.removeEventListener('click', toggleItemsHandler); // Prevent duplicate listeners
                    button.addEventListener('click', toggleItemsHandler);
                });
            }

            function toggleItemsHandler() {
                const orderId = this.getAttribute('data-order-id');
                const itemsSection = document.getElementById(`items-${orderId}`);
                const isExpanded = itemsSection.classList.contains('show');
                itemsSection.classList.toggle('show');
                this.textContent = isExpanded ? 'Show Items' : 'Hide Items';
                this.setAttribute('aria-expanded', !isExpanded);
            }

            // Status filter
            document.getElementById('status-filter').addEventListener('change', () => {
                const status = document.getElementById('status-filter').value;
                document.querySelectorAll('.order-card').forEach(card => {
                    const cardStatus = card.getAttribute('data-status');
                    card.style.display = (status === 'all' || cardStatus === status) ? 'block' : 'none';
                });
            });

            // Polling for order updates
            const userId = <?php echo $user_id; ?>;
            let lastUpdate = '<?php echo date('Y-m-d H:i:s'); ?>';
            const csrfToken = '<?php echo htmlspecialchars($_SESSION['csrf_token']); ?>';
            let retryCount = 0;
            const maxRetries = 3;

            function pollOrderHistoryUpdates() {
                fetch(`../../functions/check_updates.php?userId=${userId}&lastUpdate=${encodeURIComponent(lastUpdate)}&context=order_history_updates&csrf_token=${encodeURIComponent(csrfToken)}`)
                    .then(response => {
                        if (!response.ok) throw new Error(`HTTP error: ${response.status}`);
                        return response.json();
                    })
                    .then(data => {
                        retryCount = 0; // Reset retry count on success
                        if (data.success) {
                            if (data.orders && data.orders.length > 0) {
                                const orderList = document.getElementById('order-list');
                                const existingOrderIds = Array.from(document.querySelectorAll('.order-card')).map(card => card.getAttribute('data-order-id'));
                                const newOrderIds = data.orders.map(order => order.orderId.toString());

                                // Remove deleted orders
                                document.querySelectorAll('.order-card').forEach(card => {
                                    if (!newOrderIds.includes(card.getAttribute('data-order-id'))) {
                                        card.remove();
                                    }
                                });

                                // Update or add orders
                                data.orders.forEach(order => {
                                    const existingCard = document.querySelector(`.order-card[data-order-id="${order.orderId}"]`);
                                    if (existingCard) {
                                        // Update status and tracking
                                        const statusSpan = existingCard.querySelector('.status');
                                        statusSpan.textContent = order.status.charAt(0).toUpperCase() + order.status.slice(1);
                                        statusSpan.className = `status ${order.status.toLowerCase()}`;
                                        existingCard.setAttribute('data-status', order.status.toLowerCase());
                                        const trackingSpan = existingCard.querySelector('.tracking-number');
                                        trackingSpan.textContent = order.tracking_number || 'N/A';
                                    } else {
                                        // Add new order
                                        orderList.insertAdjacentHTML('afterbegin', renderOrderCard(order, data.orderItems[order.orderId] || []));
                                    }
                                });

                                // Update UI if orders exist
                                if (document.querySelectorAll('.order-card').length > 0) {
                                    const noOrders = document.querySelector('.no-orders');
                                    if (noOrders) noOrders.remove();
                                    let continueShopping = document.querySelector('.continue-shopping');
                                    if (!continueShopping) {
                                        orderList.insertAdjacentHTML('beforeend', '<a href="../../public/pages/shop.php" class="continue-shopping">Continue Shopping</a>');
                                    }
                                }
                                attachToggleListeners();
                            } else if (document.querySelectorAll('.order-card').length === 0) {
                                const orderList = document.getElementById('order-list');
                                orderList.innerHTML = `
                                    <div class="no-orders">
                                        <i class="fas fa-shopping-bag"></i>
                                        <p>You have no orders yet.</p>
                                        <a href="../../public/pages/shop.php" class="continue-shopping">Continue Shopping</a>
                                    </div>
                                `;
                            }

                            // Display notifications
                            if (data.notifications && data.notifications.length > 0) {
                                data.notifications.forEach(notification => {
                                    showAlert('info', notification.title, notification.message);
                                });
                            }

                            lastUpdate = data.lastUpdate;
                        }
                        setTimeout(pollOrderHistoryUpdates, 5000); // Poll every 5 seconds
                    })
                    .catch(error => {
                        console.error('Order history poll error:', error);
                        if (retryCount < maxRetries) {
                            retryCount++;
                            setTimeout(pollOrderHistoryUpdates, 5000 * retryCount); // Exponential backoff
                        } else {
                            showAlert('error', 'Error', 'Failed to fetch order updates. Please refresh the page.');
                        }
                    });
            }
            attachToggleListeners();
            pollOrderHistoryUpdates();
        });
    </script>
</body>
</html>