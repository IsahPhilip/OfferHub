<?php
session_start();
require __DIR__ . '/../../config/config.php';
require __DIR__ . '/../../functions/activity_logger.php';

$order_id = $_GET['order_id'] ?? null;
$user_id = $_SESSION['user_id'] ?? null;

if (!$order_id || !$user_id || !is_numeric($order_id)) {
    setAlert('error', 'Error', 'Invalid order, user');
    error_log("Invalid order_id, user_id: order_id=$order_id, user_id=$user_id");
    header('Location: ../../index.php');
    exit;
}

// Fetch order details from database

$order_query = "
    SELECT o.orderId, o.total, o.status, o.createdAt,
           b.billingAddressLine1, b.billingAddressLine2, b.billingCity, b.billingZip, b.billingCountry
    FROM orders o
    LEFT JOIN billing_addresses b ON o.userId = b.userId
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
    header('Location: ../pages/order_history.php');
    exit;
}

// Fetch order items
$items_query = "
    SELECT oi.productId, oi.quantity, oi.size, oi.color, oi.price, oi.subtotal, p.name
    FROM order_items oi
    LEFT JOIN products p ON oi.productId = p.productId
    WHERE oi.orderId = ?
";
$items_stmt = mysqli_prepare($conn, $items_query);
mysqli_stmt_bind_param($items_stmt, "i", $order_id);
mysqli_stmt_execute($items_stmt);
$items_result = mysqli_stmt_get_result($items_stmt);
$order_items = mysqli_fetch_all($items_result, MYSQLI_ASSOC);
mysqli_stmt_close($items_stmt);

// Fetch tracking details
$tracking_query = "SELECT * FROM order_tracking WHERE orderId = ? ORDER BY event_date ASC";
$tracking_stmt = mysqli_prepare($conn, $tracking_query);
mysqli_stmt_bind_param($tracking_stmt, "i", $order_id);
mysqli_stmt_execute($tracking_stmt);
$tracking_result = mysqli_stmt_get_result($tracking_stmt);
$tracking_events = mysqli_fetch_all($tracking_result, MYSQLI_ASSOC);
mysqli_stmt_close($tracking_stmt);

// Get tracking number and carrier from first tracking event (if available)
$tracking_number = !empty($tracking_events) && isset($tracking_events[0]['tracking_number']) ? $tracking_events[0]['tracking_number'] : null;
$carrier = !empty($tracking_events) && isset($tracking_events[0]['carrier']) ? $tracking_events[0]['carrier'] : null;

// Estimate delivery date
$estimated_delivery = 'Pending';
if ($order['status'] === 'delivered') {
    $estimated_delivery = date('F j, Y', strtotime($order['createdAt']));
} elseif ($order['status'] === 'shipped' || $order['status'] === 'processing') {
    $delivery_days = $config['carrier_delivery_times'][$carrier ?? 'default'] ?? 5;
    $estimated_delivery = date('F j, Y', strtotime($order['createdAt'] . " +$delivery_days days"));
}

// Log view
logActivity($conn, 'view_order_tracking', ['order_id' => $order_id], $user_id);
?>

<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Order Tracking - OfferHub</title>
    <link rel="stylesheet" href="../../public/assets/css/style.css">
    <link rel="stylesheet" href="../../public/assets/css/checkout.css">
    <link href="https://unpkg.com/boxicons@2.1.2/css/boxicons.min.css" rel="stylesheet">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.0.0/css/all.min.css">
    <script src="https://maps.googleapis.com/maps/api/js?key=<?php echo htmlspecialchars($config['google_maps_api_key'] ?? 'YOUR_GOOGLE_MAPS_API_KEY'); ?>&libraries=places"></script>
    <style>
        .tracking-container {
            max-width: 800px;
            margin: 20px auto;
            padding: 20px;
            background-color: #fff;
            border-radius: 8px;
            box-shadow: 0 2px 8px rgba(0, 0, 0, 0.1);
        }
        .tracking-container h2 {
            font-size: 2em;
            color: #333;
            margin-bottom: 20px;
        }
        .order-details-card {
            padding: 15px;
            border: 1px solid #e0e0e0;
            border-radius: 8px;
            background-color: #fafafa;
            margin-bottom: 20px;
        }
        .order-details-card h3 {
            font-size: 1.4em;
            color: #333;
            margin-bottom: 15px;
        }
        .order-details-card p {
            margin: 8px 0;
            font-size: 1em;
            color: #555;
        }
        .order-details-card .status {
            padding: 4px 8px;
            border-radius: 12px;
            font-size: 0.9em;
            color: white;
        }
        .order-details-card .status.pending { background-color: #28a745; }
        .order-details-card .status.processing { background-color: #007bff; }
        .order-details-card .status.shipped { background-color: #17a2b8; }
        .order-details-card .status.delivered { background-color: #28a745; }
        .order-details-card .status.cancelled { background-color: #dc3545; }
        .order-details-card .status.partially_refunded { background-color: #ffc107; }
        .tracking-timeline {
            position: relative;
            padding: 20px 0;
        }
        .tracking-event {
            display: flex;
            align-items: flex-start;
            margin-bottom: 20px;
            position: relative;
        }
        .tracking-event::before {
            content: '';
            position: absolute;
            left: 12px;
            top: 30px;
            bottom: -20px;
            width: 2px;
            background-color: #e0e0e0;
        }
        .tracking-event:last-child::before {
            display: none;
        }
        .tracking-event .event-icon {
            width: 24px;
            height: 24px;
            background-color: #007bff;
            border-radius: 50%;
            display: flex;
            align-items: center;
            justify-content: center;
            color: white;
            margin-right: 15px;
            z-index: 1;
        }
        .tracking-event .event-details {
            flex-grow: 1;
        }
        .tracking-event .event-details h4 {
            font-size: 1.1em;
            color: #333;
            margin: 0 0 5px;
        }
        .tracking-event .event-details p {
            font-size: 0.9em;
            color: #666;
            margin: 2px 0;
        }
        .no-tracking {
            text-align: center;
            padding: 20px;
            background-color: #fafafa;
            border: 1px solid #e0e0e0;
            border-radius: 8px;
        }
        .no-tracking p {
            font-size: 1.1em;
            color: #666;
            margin: 0;
        }
        .map-section {
            margin: 20px 0;
        }
        #map {
            width: 100%;
            height: 200px;
            border-radius: 8px;
            margin-bottom: 15px;
        }
        .back-to-history {
            display: inline-block;
            padding: 12px 24px;
            background-color: #007bff;
            color: white;
            text-decoration: none;
            border-radius: 4px;
            font-size: 1em;
            transition: background-color 0.2s ease;
            margin-top: 20px;
        }
        .back-to-history:hover {
            background-color: #0056b3;
        }
        .order-items-card {
            padding: 15px;
            border: 1px solid #e0e0e0;
            border-radius: 8px;
            background-color: #fafafa;
            margin-bottom: 20px;
        }
        .order-items-card h3 {
            font-size: 1.4em;
            color: #333;
            margin-bottom: 15px;
        }
        .order-items-card ul {
            list-style: none;
            padding: 0;
        }
        .order-items-card li {
            margin-bottom: 15px;
            padding-bottom: 15px;
            border-bottom: 1px solid #e0e0e0;
        }
        .order-items-card li:last-child {
            border-bottom: none;
        }
        .order-items-card p {
            margin: 5px 0;
            font-size: 0.9em;
            color: #555;
        }
        .step.failed .status {
            background: #dc3545;
        }
        @media (max-width: 600px) {
            .tracking-container { padding: 15px; }
            .tracking-container h2 { font-size: 1.5em; }
            .order-details-card h3 { font-size: 1.2em; }
            .order-details-card p { font-size: 0.9em; }
            .tracking-event .event-icon { width: 20px; height: 20px; font-size: 0.8em; }
            .tracking-event .event-details h4 { font-size: 1em; }
            .tracking-event .event-details p { font-size: 0.85em; }
            .back-to-history { width: 100%; padding: 10px; }
            #map { height: 150px; }
        }
    </style>
    <script>
        function initMap() {
            const warehouse = <?php echo json_encode($config['warehouse_location'] ?? ['lat' => 6.5244, 'lng' => 3.3792]); ?>;
            const customerAddress = '<?php echo addslashes(trim(
                ($order['billingAddressLine1'] ?? '') . ', ' .
                ($order['billingAddressLine2'] ?? '') . ', ' .
                ($order['billingCity'] ?? '') . ', ' .
                ($order['billingZip'] ?? '') . ', ' .
                ($order['billingCountry'] ?? '')
            )); ?>';
            const map = new google.maps.Map(document.getElementById('map'), {
                center: warehouse,
                zoom: 10
            });
            new google.maps.Marker({ position: warehouse, map, title: 'OfferHub Warehouse' });

            // Geocode customer address
            const geocoder = new google.maps.Geocoder();
            geocoder.geocode({ address: customerAddress }, (results, status) => {
                if (status === 'OK' && results[0]) {
                    const customerLocation = results[0].geometry.location;
                    new google.maps.Marker({
                        position: customerLocation,
                        map,
                        title: 'Destination',
                        icon: 'http://maps.google.com/mapfiles/ms/icons/green-dot.png'
                    });
                    map.setCenter(customerLocation);
                }
            });

            // Plot tracking events
            const trackingPath = [];
            <?php foreach ($tracking_events as $event): ?>
                <?php if (!empty($event['latitude']) && !empty($event['longitude'])): ?>
                    const position = { lat: <?php echo $event['latitude']; ?>, lng: <?php echo $event['longitude']; ?> };
                    new google.maps.Marker({
                        position: position,
                        map,
                        title: '<?php echo htmlspecialchars($event['event'] . ' - ' . $event['location']); ?>',
                        icon: 'http://maps.google.com/mapfiles/ms/icons/blue-dot.png'
                    });
                    trackingPath.push(position);
                <?php endif; ?>
            <?php endforeach; ?>

            // Draw route
            if (trackingPath.length > 0) {
                const pathLine = new google.maps.Polyline({
                    path: [warehouse, ...trackingPath, customerAddress ? results[0].geometry.location : warehouse],
                    geodesic: true,
                    strokeColor: '#007bff',
                    strokeOpacity: 0.8,
                    strokeWeight: 4
                });
                pathLine.setMap(map);
            }
        }

        // Countdown timer for estimated delivery
        function startCountdown(deliveryDate) {
            const deliveryTime = new Date(deliveryDate).getTime();
            const countdownElement = document.getElementById('delivery-countdown');
            if (!countdownElement) return;

            const updateCountdown = () => {
                const now = new Date().getTime();
                const timeLeft = deliveryTime - now;
                if (timeLeft <= 0) {
                    countdownElement.innerHTML = 'Expected delivery date has passed.';
                    return;
                }
                const days = Math.floor(timeLeft / (1000 * 60 * 60 * 24));
                const hours = Math.floor((timeLeft % (1000 * 60 * 60 * 24)) / (1000 * 60 * 60));
                const minutes = Math.floor((timeLeft % (1000 * 60 * 60)) / (1000 * 60));
                countdownElement.innerHTML = `Estimated Delivery in: ${days}d ${hours}h ${minutes}m`;
            };
            updateCountdown();
            setInterval(updateCountdown, 60000); // Update every minute
        }

    document.addEventListener('DOMContentLoaded', () => {
        <?php if ($estimated_delivery !== 'Pending' && $order['status'] !== 'Delivered' && $order['status'] !== 'Failed'): ?>
            startCountdown('<?php echo $estimated_delivery; ?>');
        <?php endif; ?>
    });

        document.addEventListener('DOMContentLoaded', () => {
            if (window.alertData && window.alertData.length > 0) {
                window.alertData.forEach(alert => showAlert(alert.type, alert.status, alert.message));
            }
            try {
                if (!google || !google.maps) throw new Error('Google Maps API not loaded');
                initMap();
            } catch (error) {
                console.error('Map initialization error:', error);
                showAlert('error', 'Map Error', 'Failed to load map. Please check your Google Maps API key.');
            }
        });
    </script>
</head>
<body>
    <?php require __DIR__ . '../../components/header.php'; ?>
    <div class="alert-container" id="alert-container"></div>

    <div class="container">
        <div class="container-header">
            <div class="breadcrumb">
                <a href="../../index.php">Home</a> > <a href="../pages/order_history.php">Order History</a> > <span>Order Tracking</span>
            </div>
        </div>

        <div class="tracking-container">
            <h2>Order Tracking</h2>

            <div class="order-details-card">
                <h3>Order #<?php echo htmlspecialchars($order['orderId']); ?></h3>
                <p><strong>Status:</strong> <span class="status <?php echo htmlspecialchars(strtolower($order['status'])); ?>"><?php echo htmlspecialchars(ucfirst($order['status'])); ?></span></p>
                <p><strong>Order Date:</strong> <?php echo htmlspecialchars(date('F j, Y, g:i A', strtotime($order['createdAt']))); ?></p>
                <p><strong>Estimated Delivery:</strong> <?php echo htmlspecialchars($estimated_delivery); ?>
                    <?php if ($estimated_delivery !== 'Pending' && $order['status'] !== 'Delivered' && $order['status'] !== 'Failed'): ?>
                        <span id="delivery-countdown"></span>
                    <?php endif; ?>
                </p>
                <p><strong>Tracking Number:</strong> <?php echo htmlspecialchars($tracking_number ?: 'N/A'); ?></p>
                <?php if ($carrier): ?>
                    <p><strong>Carrier:</strong> <?php echo htmlspecialchars($carrier); ?></p>
                <?php endif; ?>
                <p><strong>Total:</strong> ₦<?php echo number_format($order['total'], 2); ?></p>
            </div>
            <div class="order-items-card">
                <h3>Order Items</h3>
                <?php if (empty($order_items)): ?>
                    <p>No items found for this order.</p>
                <?php else: ?>
                    <ul>
                        <?php foreach ($order_items as $item): ?>
                            <li>
                                <strong><?php echo htmlspecialchars($item['name'] ?? 'Unknown Product'); ?></strong>
                                <p>Quantity: <?php echo htmlspecialchars($item['quantity']); ?></p>
                                <?php if ($item['size']): ?>
                                    <p>Size: <?php echo htmlspecialchars($item['size']); ?></p>
                                <?php endif; ?>
                                <?php if ($item['color']): ?>
                                    <p>Color: <?php echo htmlspecialchars($item['color']); ?></p>
                                <?php endif; ?>
                                <p>Price: ₦<?php echo number_format($item['price'], 2); ?></p>
                                <p>Subtotal: ₦<?php echo number_format($item['subtotal'], 2); ?></p>
                            </li>
                        <?php endforeach; ?>
                    </ul>
                <?php endif; ?>
            </div>
            <h3>Tracking Details</h3>
            <?php if (empty($tracking_events)): ?>
                <div class="no-tracking">
                    <p>No tracking information available yet.</p>
                </div>
            <?php else: ?>
                <div class="tracking-timeline">
                    <?php foreach ($tracking_events as $event): ?>
                        <div class="tracking-event">
                            <div class="event-icon">
                                <i class="fas fa-check"></i>
                            </div>
                            <div class="event-details">
                                <h4 class="status <?php echo htmlspecialchars(strtolower($event['event'])); ?>">
                                    <?php echo htmlspecialchars($event['event'] ?? 'Pending'); ?>
                                </h4>
                                <p><?php echo htmlspecialchars(date('F j, Y, g:i A', strtotime($event['event_date']))); ?></p>
                                <p><?php echo htmlspecialchars($event['location'] ?: 'N/A'); ?></p>
                                <?php if (!empty($event['notes'])): ?>
                                    <p><?php echo htmlspecialchars($event['notes']); ?></p>
                                <?php endif; ?>
                            </div>
                        </div>
                    <?php endforeach; ?>
                </div>
            <?php endif; ?>

            <div class="map-section">
                <div id="map"></div>
            </div>

            <a href="../pages/order_history.php" class="back-to-history">Back to Order History</a>
        </div>
    </div>

    <?php require __DIR__ . '../../components/footer.php'; ?>
</body>
</html>