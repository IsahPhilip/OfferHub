<?php
session_start();
require_once __DIR__ . '/../../config/config.php';
require_once __DIR__ . '/../../functions/notification_helper.php';
require_once __DIR__ . '/../../functions/trigger_notifications.php';
require_once __DIR__ . '/../../functions/activity_logger.php';
require_once __DIR__ . '/../../functions/traffic_logger.php';

// Log traffic and conversion funnel event
$user_id = $_SESSION['user_id'] ?? null;
logTraffic($conn, 'checkout', $user_id);
logActivity($conn, 'conversion_funnel', ['stage' => 'proceed_to_checkout'], $user_id);

// Ensure user is logged in
if (!$user_id) {
    setAlert('error', 'Error', 'Please log in to proceed to checkout');
    header('Location: ../pages/login.php?redirect=checkout');
    exit;
}

// Fetch user email and payment methods
$user_query = "SELECT email FROM users WHERE userId = ?";
$user_stmt = mysqli_prepare($conn, $user_query);
mysqli_stmt_bind_param($user_stmt, "i", $user_id);
mysqli_stmt_execute($user_stmt);
$user_result = mysqli_stmt_get_result($user_stmt);
$user = mysqli_fetch_assoc($user_result);
$user_email = $user['email'] ?? '';
mysqli_stmt_close($user_stmt);

if (empty($user_email)) {
    setAlert('error', 'Error', 'User email not found');
    header('Location: ../pages/profile.php');
    exit;
}

// Fetch payment methods
$payment_methods = [];
$payment_query = "SELECT paymentId, paymentMethod, lastFourDigits, expiryDate, label, isDefault, authorizationCode FROM payment_methods WHERE userId = ? ORDER BY createdAt DESC";
$payment_stmt = mysqli_prepare($conn, $payment_query);
mysqli_stmt_bind_param($payment_stmt, "i", $user_id);
mysqli_stmt_execute($payment_stmt);
$payment_result = mysqli_stmt_get_result($payment_stmt);
while ($row = mysqli_fetch_assoc($payment_result)) {
    $row['isDefault'] = (int)$row['isDefault'];
    $payment_methods[] = $row;
}
mysqli_stmt_close($payment_stmt);

// Initialize cart items
$cart_items = [];
$is_buy_now = isset($_GET['buy_now']) && $_GET['buy_now'] == 1;

// Handle "Buy Now" flow
if ($is_buy_now && isset($_GET['productId'], $_GET['quantity'])) {
    $product_id = (int)$_GET['productId'];
    $quantity = (int)$_GET['quantity'];
    $size = trim($_GET['size'] ?? '');
    $color = trim($_GET['color'] ?? '');

    // Fetch and validate product
    $product_query = "
        SELECT p.productId, p.name, p.price, p.discountPrice, p.stock, p.brandId, pi.imageURL
        FROM products p
        LEFT JOIN product_images pi ON p.productId = pi.productId AND pi.isMain = TRUE
        WHERE p.productId = ?
    ";
    $product_stmt = mysqli_prepare($conn, $product_query);
    mysqli_stmt_bind_param($product_stmt, "i", $product_id);
    mysqli_stmt_execute($product_stmt);
    $product_result = mysqli_stmt_get_result($product_stmt);
    $product = mysqli_fetch_assoc($product_result);
    mysqli_stmt_close($product_stmt);

    if ($product && $quantity > 0 && $quantity <= $product['stock']) {
        // Add to cart
        $cart_query = "INSERT INTO cart (userId, productId, quantity, size, color, createdAt, updatedAt)
                       VALUES (?, ?, ?, ?, ?, NOW(), NOW())
                       ON DUPLICATE KEY UPDATE quantity = quantity + ?, updatedAt = NOW()";
        $cart_stmt = mysqli_prepare($conn, $cart_query);
        mysqli_stmt_bind_param($cart_stmt, "iiissi", $user_id, $product_id, $quantity, $size, $color, $quantity);
        mysqli_stmt_execute($cart_stmt);
        mysqli_stmt_close($cart_stmt);

        // Prepare cart items for checkout
        $cart_items = [[
            'cartId' => 0, // Temporary ID for "Buy Now"
            'productId' => $product['productId'],
            'quantity' => $quantity,
            'size' => $size,
            'color' => $color,
            'name' => $product['name'],
            'price' => $product['price'],
            'discountPrice' => $product['discountPrice'],
            'stock' => $product['stock'],
            'brandId' => $product['brandId'],
            'imageURL' => $product['imageURL']
        ]];
        $_SESSION['checkout_items'] = $cart_items;
        $_SESSION['buy_now'] = true;
    } else {
        setAlert('error', 'Error', 'Invalid product or quantity');
        header('Location: ../pages/cart.php');
        exit;
    }
} else {
    // Regular cart checkout
    $cart_items = $_SESSION['checkout_items'] ?? [];
    if (empty($cart_items)) {
        $cart_query = "
            SELECT c.cartId, c.productId, c.quantity, c.size, c.color, p.name, p.price, p.discountPrice, p.stock, p.brandId, pi.imageURL
            FROM cart c
            JOIN products p ON c.productId = p.productId
            LEFT JOIN product_images pi ON p.productId = pi.productId AND pi.isMain = TRUE
            WHERE c.userId = ?
        ";
        $cart_stmt = mysqli_prepare($conn, $cart_query);
        mysqli_stmt_bind_param($cart_stmt, "i", $user_id);
        mysqli_stmt_execute($cart_stmt);
        $cart_result = mysqli_stmt_get_result($cart_stmt);
        while ($row = mysqli_fetch_assoc($cart_result)) {
            $cart_items[] = $row;
        }
        $_SESSION['checkout_items'] = $cart_items;
        mysqli_stmt_close($cart_stmt);
    }
    unset($_SESSION['buy_now']);
}

// Redirect if cart is empty
if (empty($cart_items)) {
    setAlert('error', 'Error', 'Your cart is empty');
    header('Location: ../pages/cart.php');
    exit;
}

// Check stock availability
foreach ($cart_items as $item) {
    if ($item['quantity'] > $item['stock']) {
        setAlert('error', 'Error', "Insufficient stock for product: {$item['name']}");
        header('Location: ../pages/cart.php');
        exit;
    }
}

// Calculate subtotal
$subtotal = 0;
foreach ($cart_items as $item) {
    $price = $item['discountPrice'] && $item['discountPrice'] < $item['price'] ? $item['discountPrice'] : $item['price'];
    $subtotal += $price * $item['quantity'];
}

// Check for shipping address
$shipping_query = "SELECT * FROM shipping_addresses WHERE userId = ? LIMIT 1";
$shipping_stmt = mysqli_prepare($conn, $shipping_query);
mysqli_stmt_bind_param($shipping_stmt, "i", $user_id);
mysqli_stmt_execute($shipping_stmt);
$shipping_result = mysqli_stmt_get_result($shipping_stmt);
$shipping_address = mysqli_fetch_assoc($shipping_result);
mysqli_stmt_close($shipping_stmt);

// Handle shipping address submission
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['save_shipping'])) {
    $shippingAddressLine1 = trim($_POST['shippingAddressLine1'] ?? '');
    $shippingAddressLine2 = trim($_POST['shippingAddressLine2'] ?? '');
    $shippingDivision = trim($_POST['shippingDivision'] ?? '');
    $shippingCity = trim($_POST['shippingCity'] ?? '');
    $shippingZip = trim($_POST['shippingZip'] ?? '');
    $shippingCountry = trim($_POST['shippingCountry'] ?? '');

    // Validate shipping inputs
    $shipping_errors = [];
    if (empty($shippingAddressLine1)) $shipping_errors[] = "Address Line 1 is required.";
    if (empty($shippingCity)) $shipping_errors[] = "City is required.";
    if (empty($shippingZip)) $shipping_errors[] = "Zip code is required.";
    if (empty($shippingCountry)) $shipping_errors[] = "Country is required.";

    if (empty($shipping_errors)) {
        $insert_shipping_query = "
            INSERT INTO shipping_addresses (userId, shippingAddressLine1, shippingAddressLine2, shippingDivision, shippingCity, shippingZip, shippingCountry)
            VALUES (?, ?, ?, ?, ?, ?, ?)
            ON DUPLICATE KEY UPDATE shippingAddressLine1 = ?, shippingAddressLine2 = ?, shippingDivision = ?, shippingCity = ?, shippingZip = ?, shippingCountry = ?
        ";
        $insert_shipping_stmt = mysqli_prepare($conn, $insert_shipping_query);
        mysqli_stmt_bind_param($insert_shipping_stmt, "issssssssssss", 
            $user_id, $shippingAddressLine1, $shippingAddressLine2, $shippingDivision, $shippingCity, $shippingZip, $shippingCountry,
            $shippingAddressLine1, $shippingAddressLine2, $shippingDivision, $shippingCity, $shippingZip, $shippingCountry
        );
        if (mysqli_stmt_execute($insert_shipping_stmt)) {
            setAlert('success', 'Success', 'Shipping address saved successfully');
            header('Location: ../pages/checkout.php');
            exit;
        } else {
            setAlert('error', 'Error', 'Failed to save shipping address');
            error_log("Failed to save shipping address for user ID $user_id: " . mysqli_error($conn));
        }
        mysqli_stmt_close($insert_shipping_stmt);
    } else {
        foreach ($shipping_errors as $error) {
            setAlert('error', 'Error', $error);
        }
    }
}

// Handle coupon application
$coupon_discount = 0;
$coupon_code = $_SESSION['applied_coupon'] ?? '';
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['couponCode'])) {
    $coupon_code = trim($_POST['couponCode']);
    $coupon_query = "
        SELECT c.couponId, c.discount_percentage, c.min_order_value, c.brandId, c.discount, b.name AS brandName
        FROM coupons c
        JOIN user_coupons uc ON c.couponId = uc.couponId
        JOIN brands b ON c.brandId = b.brandId
        WHERE c.code = ? AND uc.userId = ? AND c.is_active = 1 AND c.expiry_date > NOW()
    ";
    $coupon_stmt = mysqli_prepare($conn, $coupon_query);
    mysqli_stmt_bind_param($coupon_stmt, "si", $coupon_code, $user_id);
    mysqli_stmt_execute($coupon_stmt);
    $coupon_result = mysqli_stmt_get_result($coupon_stmt);
    $coupon = mysqli_fetch_assoc($coupon_result);
    mysqli_stmt_close($coupon_stmt);

    if ($coupon) {
        // Validate brandId
        $valid_brand = false;
        foreach ($cart_items as $item) {
            if ($item['brandId'] === $coupon['brandId']) {
                $valid_brand = true;
                break;
            }
        }

        if (!$valid_brand) {
            setAlert('error', 'Error', "Coupon is only valid for {$coupon['brandName']} products");
            unset($_SESSION['applied_coupon']);
            $coupon_code = '';
        } elseif ($subtotal >= $coupon['min_order_value']) {
            if ($coupon['discount_percentage'] > 0) {
                $coupon_discount = $subtotal * ($coupon['discount_percentage'] / 100);
            } elseif ($coupon['discount'] === 'Buy 1 Get 1') {
                $lowest_price = PHP_INT_MAX;
                foreach ($cart_items as $item) {
                    if ($item['brandId'] === $coupon['brandId']) {
                        $price = $item['discountPrice'] && $item['discountPrice'] < $item['price'] ? $item['discountPrice'] : $item['price'];
                        if ($price < $lowest_price) {
                            $lowest_price = $price;
                        }
                    }
                }
                $coupon_discount = $lowest_price < PHP_INT_MAX ? $lowest_price : 0;
            }
            $_SESSION['applied_coupon'] = $coupon_code;
            setAlert('success', 'Success', 'Coupon applied successfully');
        } else {
            setAlert('error', 'Error', "Order total must be at least ₦" . number_format($coupon['min_order_value'], 2) . " to use this coupon");
            unset($_SESSION['applied_coupon']);
            $coupon_code = '';
        }
    } else {
        setAlert('error', 'Error', 'Invalid or ineligible coupon code');
        unset($_SESSION['applied_coupon']);
        $coupon_code = '';
    }
}

// Calculate order summary
$tax_rate = 0.10; // 10% tax
$tax = $subtotal * $tax_rate;
$total = $subtotal + $tax - $coupon_discount;
?>

<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Checkout - OfferHub</title>
    <link rel="stylesheet" href="../../public/assets/css/style.css">
    <link rel="stylesheet" href="../../public/assets/css/checkout.css">
    <link href="https://unpkg.com/boxicons@2.1.2/css/boxicons.min.css" rel='stylesheet'>
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.0.0/css/all.min.css">
    <script src="https://js.paystack.co/v1/inline.js"></script>
    <script>
        window.alertData = <?php
            $alerts = isset($_SESSION['alerts']) ? $_SESSION['alerts'] : [];
            echo json_encode($alerts);
            unset($_SESSION['alerts']);
        ?>;
    </script>
</head>
<body>
    <?php require __DIR__ . '../../components/header.php'; ?>
    <?php require __DIR__ . '/../../functions/alert.php'; ?>

    <div class="container">
        <div class="container-header">
            <div class="breadcrumb">
                <a href="../../index.php">Home</a> > <a href="../pages/cart.php">Cart</a> > <span>Checkout</span>
            </div>
        </div>

        <div class="checkout-container">
            <div class="checkout-panel">
                <div class="review-items">
                    <h3>Review Items</h3>
                    <?php foreach ($cart_items as $item): ?>
                        <div class="checkout-item">
                            <div class="item-img">
                                <img src="<?php echo htmlspecialchars($item['imageURL'] ? '../../' . $item['imageURL'] : '../../public/assets/images/placeholder.jpg'); ?>" alt="<?php echo htmlspecialchars($item['name']); ?>">
                            </div>
                            <div class="item-details">
                                <h4 class="item-name"><?php echo htmlspecialchars($item['name']); ?></h4>
                                <p>
                                    <?php if ($item['color']): ?>
                                        <span>Color: <?php echo htmlspecialchars($item['color']); ?></span>
                                    <?php endif; ?>
                                    <?php if ($item['size']): ?>
                                        <span>Size: <?php echo htmlspecialchars($item['size']); ?></span>
                                    <?php endif; ?>
                                    <span>Quantity: <?php echo htmlspecialchars($item['quantity']); ?></span>
                                </p>
                                <?php
                                $price = $item['discountPrice'] && $item['discountPrice'] < $item['price'] ? $item['discountPrice'] : $item['price'];
                                ?>
                                <h2 class="item-price">₦<?php echo number_format($price * $item['quantity'], 2); ?></h2>
                            </div>
                        </div>
                    <?php endforeach; ?>
                </div>
            </div>

            <div class="checkout-panel">
                <div class="order-summary">
                    <h3>Order Summary</h3>
                    <form method="POST" class="coupon">
                        <div class="coupon-input">
                            <input type="text" class="coupon-code" name="couponCode" placeholder="Enter coupon code" value="<?php echo htmlspecialchars($coupon_code); ?>">
                            <button type="submit" class="coupon-btn">Apply Coupon</button>
                        </div>
                    </form>

                    <div class="order-details">
                        <div>
                            <p>Subtotal</p>
                            <p>₦<?php echo number_format($subtotal, 2); ?></p>
                        </div>
                        <div>
                            <p>Tax (10%)</p>
                            <p>₦<?php echo number_format($tax, 2); ?></p>
                        </div>
                        <div>
                            <p>Coupon Discount</p>
                            <p>-₦<?php echo number_format($coupon_discount, 2); ?></p>
                        </div>
                        <div>
                            <p>Shipping</p>
                            <p class="free">Free</p>
                        </div>
                        <div>
                            <p>Total</p>
                            <p>₦<?php echo number_format($total, 2); ?></p>
                        </div>
                    </div>

                    <form id="payment-form" method="POST">
                        <div class="form-container payment-methods-container" id="payment-methods-container">
                            <h3>Select Payment Method</h3>
                            <?php if (empty($payment_methods)): ?>
                                <div class="no-payment-methods">
                                    No saved payment methods.
                                    <a href="../pages/profile.php" class="add-payment-link">Add a new payment method</a>
                                </div>
                                <div class="payment-method-card">
                                    <input type="radio" name="payment_method" value="new" id="payment-new" checked>
                                    <label for="payment-new">
                                        <img src="../../public/assets/icons/card.png" alt="New Card" class="payment-method-icon">
                                        <div class="payment-method-details">
                                            <p>Use a new payment method</p>
                                        </div>
                                    </label>
                                </div>
                            <?php else: ?>
                                <?php foreach ($payment_methods as $method): ?>
                                    <div class="payment-method-card">
                                        <input type="radio" name="payment_method" value="<?php echo (int)$method['paymentId']; ?>" id="payment-<?php echo (int)$method['paymentId']; ?>" <?php echo $method['isDefault'] ? 'checked' : ''; ?>>
                                        <label for="payment-<?php echo (int)$method['paymentId']; ?>">
                                            <img src="../../public/assets/icons/<?php echo htmlspecialchars(strtolower($method['paymentMethod'])); ?>.png" 
                                                 alt="<?php echo htmlspecialchars($method['paymentMethod']); ?>" 
                                                 class="payment-method-icon"
                                                 onerror="this.src='../../public/assets/icons/card.png'">
                                            <div class="payment-method-details">
                                                <p>
                                                    <?php echo htmlspecialchars($method['label'] ? "{$method['label']} ({$method['paymentMethod']})" : $method['paymentMethod']); ?>
                                                    <?php if ($method['isDefault']): ?>
                                                        <span class="badge-default">Default</span>
                                                    <?php endif; ?>
                                                </p>
                                                <p class="card-info">
                                                    Ending in <?php echo htmlspecialchars($method['lastFourDigits']); ?> | 
                                                    Expires <?php echo htmlspecialchars($method['expiryDate']); ?>
                                                </p>
                                            </div>
                                        </label>
                                    </div>
                                <?php endforeach; ?>
                                <div class="payment-method-card">
                                    <input type="radio" name="payment_method" value="new" id="payment-new" <?php echo empty(array_filter($payment_methods, fn($m) => $m['isDefault'])) ? 'checked' : ''; ?>>
                                    <label for="payment-new">
                                        <img src="../../public/assets/icons/card.png" alt="New Card" class="payment-method-icon">
                                        <div class="payment-method-details">
                                            <p>Use a new payment method</p>
                                        </div>
                                    </label>
                                </div>
                            <?php endif; ?>
                        </div>
                        <input type="hidden" name="pay" value="1">
                        <button type="submit" class="pay-btn" id="payButton">Pay <p>₦<?php echo number_format($total, 2); ?></p></button>
                    </form>
                </div>

                <?php if (!$shipping_address): ?>
                    <div class="form-container">
                        <h3>Add Shipping Address</h3>
                        <form method="POST">
                            <div class="form-group">
                                <input type="text" name="shippingAddressLine1" id="shippingAddressLine1" placeholder="Address Line 1" value="<?php echo isset($_POST['shippingAddressLine1']) ? htmlspecialchars($_POST['shippingAddressLine1']) : ''; ?>">
                            </div>
                            <div class="form-group">
                                <input type="text" name="shippingAddressLine2" id="shippingAddressLine2" placeholder="Address Line 2 (Optional)" value="<?php echo isset($_POST['shippingAddressLine2']) ? htmlspecialchars($_POST['shippingAddressLine2']) : ''; ?>">
                            </div>
                            <div class="form-group">
                                <input type="text" name="shippingDivision" id="shippingDivision" placeholder="Division/State (Optional)" value="<?php echo isset($_POST['shippingDivision']) ? htmlspecialchars($_POST['shippingDivision']) : ''; ?>">
                            </div>
                            <div class="form-group">
                                <input type="text" name="shippingCity" id="shippingCity" placeholder="City" value="<?php echo isset($_POST['shippingCity']) ? htmlspecialchars($_POST['shippingCity']) : ''; ?>">
                            </div>
                            <div class="form-group">
                                <input type="text" name="shippingZip" id="shippingZip" placeholder="Zip Code" value="<?php echo isset($_POST['shippingZip']) ? htmlspecialchars($_POST['shippingZip']) : ''; ?>">
                            </div>
                            <div class="form-group">
                                <input type="text" name="shippingCountry" id="shippingCountry" placeholder="Country" value="<?php echo isset($_POST['shippingCountry']) ? htmlspecialchars($_POST['shippingCountry']) : ''; ?>">
                            </div>
                            <button type="submit" name="save_shipping" class="form-btn">Save Shipping Address</button>
                        </form>
                    </div>
                <?php endif; ?>
            </div>
        </div>
    </div>

    <?php require_once __DIR__ . '../../components/footer.php'; ?>

    <script>
        document.addEventListener('DOMContentLoaded', function() {
            const paymentContainer = document.getElementById('payment-methods-container');
            let paymentMethods = [];

            function renderPaymentMethods(methods) {
                paymentMethods = methods;
                if (!paymentContainer) {
                    console.error('Payment methods container not found');
                    showAlert('error', 'Error', 'Payment methods container not found');
                    return;
                }

                if (!methods || methods.length === 0) {
                    paymentContainer.innerHTML = `
                        <h3>Select Payment Method</h3>
                        <div class="no-payment-methods">
                            No saved payment methods.
                            <a href="../pages/profile.php" class="add-payment-link">Add a new payment method</a>
                        </div>
                        <div class="payment-method-card">
                            <input type="radio" name="payment_method" value="new" id="payment-new" checked>
                            <label for="payment-new">
                                <img src="../../public/assets/icons/card.png" alt="New Card" class="payment-method-icon">
                                <div class="payment-method-details">
                                    <p>Use a new payment method</p>
                                </div>
                            </label>
                        </div>
                    `;
                    return;
                }

                let html = '<h3>Select Payment Method</h3>';
                let hasDefault = false;

                methods.forEach(method => {
                    const label = method.label ? `${method.label} (${method.paymentMethod})` : method.paymentMethod;
                    const checked = method.isDefault === 1 ? 'checked' : '';
                    if (method.isDefault === 1) hasDefault = true;

                    html += `
                        <div class="payment-method-card">
                            <input type="radio" name="payment_method" value="${method.paymentId}" id="payment-${method.paymentId}" ${checked}>
                            <label for="payment-${method.paymentId}">
                                <img src="../../public/assets/icons/${method.paymentMethod.toLowerCase()}.png" 
                                     alt="${method.paymentMethod}" 
                                     class="payment-method-icon"
                                     onerror="this.src='../../public/assets/icons/card.png'">
                                <div class="payment-method-details">
                                    <p>
                                        ${label}
                                        ${method.isDefault === 1 ? '<span class="badge-default">Default</span>' : ''}
                                    </p>
                                    <p class="card-info">
                                        Ending in ${method.lastFourDigits} | Expires ${method.expiryDate}
                                    </p>
                                </div>
                            </label>
                        </div>
                    `;
                });

                html += `
                    <div class="payment-method-card">
                        <input type="radio" name="payment_method" value="new" id="payment-new" ${hasDefault ? '' : 'checked'}>
                        <label for="payment-new">
                            <img src="../../public/assets/icons/card.png" alt="New Card" class="payment-method-icon">
                            <div class="payment-method-details">
                                <p>Use a new payment method</p>
                            </div>
                        </label>
                    </div>
                `;

                paymentContainer.innerHTML = html;
            }

            // Fetch payment methods dynamically
            fetch('../functions/get_payment_method.php?context=checkout', {
                headers: { 'Accept': 'application/json' },
                credentials: 'same-origin'
            })
                .then(res => {
                    if (!res.ok) {
                        return res.text().then(text => {
                            console.error('Fetch payment methods raw response:', text);
                            throw new Error(`HTTP error ${res.status}: ${text}`);
                        });
                    }
                    return res.json();
                })
                .then(data => {
                    if (data.success) {
                        renderPaymentMethods(data.paymentMethods || []);
                    } else {
                        console.error('Failed to fetch payment methods:', data.message);
                        showAlert('error', 'Error', `Failed to fetch payment methods: ${data.message}`);
                        renderPaymentMethods([]);
                    }
                })
                .catch(err => {
                    console.error('Error fetching payment methods:', err);
                    showAlert('error', 'Error', `Error fetching payment methods: ${err.message}`);
                    renderPaymentMethods([]);
                });

            // Paystack integration
            const paymentForm = document.getElementById('payment-form');
            if (paymentForm) {
                paymentForm.addEventListener('submit', function(event) {
                    event.preventDefault();
                    initiatePaystackPayment();
                });
            }

            function initiatePaystackPayment() {
                if (typeof PaystackPop === 'undefined') {
                    showAlert('error', 'Error', 'Paystack library failed to load');
                    return;
                }

                const formData = new FormData(paymentForm);
                const paymentMethodId = formData.get('payment_method') || 'new';
                let authorizationCode = '';

                if (paymentMethodId !== 'new') {
                    const selectedMethod = paymentMethods.find(m => m.paymentId == paymentMethodId);
                    if (!selectedMethod) {
                        showAlert('error', 'Error', 'Invalid payment method selected');
                        return;
                    }
                    authorizationCode = selectedMethod.authorizationCode || '';
                }

                const amount = <?php echo $total * 100; ?>;
                const email = '<?php echo htmlspecialchars($user_email); ?>';

                const handler = PaystackPop.setup({
                    key: '<?php echo PAYSTACK_PUBLIC_KEY; ?>',
                    email: email,
                    amount: amount,
                    currency: 'NGN',
                    ref: 'ORDER_<?php echo time(); ?>_' + Math.floor((Math.random() * 1000000000) + 1),
                    metadata: {
                        user_id: '<?php echo $user_id; ?>',
                        buy_now: <?php echo isset($_SESSION['buy_now']) && $_SESSION['buy_now'] ? 'true' : 'false'; ?>,
                        payment_method_id: paymentMethodId,
                        cart_items: <?php echo json_encode($cart_items); ?>,
                        coupon_code: '<?php echo htmlspecialchars($coupon_code); ?>'
                    },
                    authorization_code: authorizationCode || undefined,
                    callback: function(response) {
                        verifyPayment(response.reference);
                    },
                    onClose: function() {
                        showAlert('error', 'Error', 'Payment window closed');
                    }
                });

                handler.openIframe();
            }

            function verifyPayment(reference) {
                fetch('../functions/verify_payment.php', {
                    method: 'POST',
                    headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
                    body: 'reference=' + encodeURIComponent(reference)
                })
                .then(res => {
                    if (!res.ok) {
                        return res.text().then(text => {
                            console.error('Verify payment raw response:', text);
                            throw new Error(`HTTP error ${res.status}: ${text}`);
                        });
                    }
                    return res.json();
                })
                .then(data => {
                    if (data.success) {
                        window.location.href = '../pages/order_confirmation.php?order_id=' + data.order_id;
                    } else {
                        showAlert('error', 'Error', 'Payment verification failed: ' + data.message);
                    }
                })
                .catch(err => {
                    console.error('Payment verification error:', err);
                    showAlert('error', 'Error', 'Error verifying payment: ' + err.message);
                });
            }
        });
    </script>
</body>
</html>