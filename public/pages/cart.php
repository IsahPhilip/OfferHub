<?php
session_start();
require __DIR__ . '/../../config/config.php';
require __DIR__ . '/../../functions/alert_helper.php';
require __DIR__ . '/../../functions/activity_logger.php';

// Log traffic source
$source = $_SERVER['HTTP_REFERER'] ?? 'Direct';
$source = parse_url($source, PHP_URL_HOST) ?? 'Direct';
logActivity($conn, 'traffic_logs', ['source' => $source]);

// Ensure user is logged in
if (!isset($_SESSION['user_id'])) {
    header('Location: ../../index.php');
    exit;
}

// Generate CSRF token
if (!isset($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}

$user_id = intval($_SESSION['user_id']);

// Fetch cart items
$_SESSION['checkout_items'] = [];
$cart_query = "SELECT c.cartId, c.productId, c.quantity, c.size, c.color, 
                      p.name, p.price, p.discountPrice, p.stock, p.brandId, 
                      pi.imageURL
               FROM cart c
               JOIN products p ON c.productId = p.productId
               LEFT JOIN product_images pi ON p.productId = pi.productId AND pi.isMain = TRUE
               WHERE c.userId = ?
               ORDER BY c.createdAt DESC";
$stmt = mysqli_prepare($conn, $cart_query);
if (!$stmt) {
    setAlert('error', 'Error', 'Failed to fetch cart items. Please try again.');
    error_log('Cart query prepare failed: ' . mysqli_error($conn));
    $cart_items = [];
    $total_price = 0;
} else {
    mysqli_stmt_bind_param($stmt, "i", $user_id);
    mysqli_stmt_execute($stmt);
    $cart_result = mysqli_stmt_get_result($stmt);
    $cart_items = [];
    $total_price = 0;
    while ($row = mysqli_fetch_assoc($cart_result)) {
        $cart_items[] = $row;
        $price = $row['discountPrice'] && $row['discountPrice'] < $row['price'] ? $row['discountPrice'] : $row['price'];
        $total_price += $price * $row['quantity'];
    }
    $_SESSION['checkout_items'] = $cart_items;
    mysqli_stmt_close($stmt);
}

// Handle AJAX quantity update
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'update_quantity' && $_POST['csrf_token'] === $_SESSION['csrf_token']) {
    $cart_id = intval($_POST['cartId']);
    $quantity = intval($_POST['quantity']);
    $product_id = intval($_POST['productId']);

    if ($quantity <= 0) {
        // Remove item if quantity is 0
        $delete_query = "DELETE FROM cart WHERE cartId = ? AND userId = ?";
        $stmt = mysqli_prepare($conn, $delete_query);
        mysqli_stmt_bind_param($stmt, "ii", $cart_id, $user_id);
        $success = mysqli_stmt_execute($stmt);
        mysqli_stmt_close($stmt);
        header('Content-Type: application/json');
        echo json_encode([
            'success' => $success,
            'remove' => true,
            'message' => 'Item removed from cart'
        ]);
        exit;
    }

    // Check stock
    $stock_query = "SELECT stock FROM products WHERE productId = ?";
    $stmt = mysqli_prepare($conn, $stock_query);
    if ($stmt) {
        mysqli_stmt_bind_param($stmt, "i", $product_id);
        mysqli_stmt_execute($stmt);
        $stock_result = mysqli_stmt_get_result($stmt);
        $stock = mysqli_fetch_assoc($stock_result)['stock'];
        mysqli_stmt_close($stmt);
    } else {
        error_log('Stock query prepare failed: ' . mysqli_error($conn));
        header('Content-Type: application/json');
        echo json_encode(['success' => false, 'message' => 'Database error']);
        exit;
    }

    if ($quantity > $stock) {
        $quantity = $stock;
    }

    // Update quantity
    $update_query = "UPDATE cart SET quantity = ?, updatedAt = NOW() WHERE cartId = ? AND userId = ?";
    $stmt = mysqli_prepare($conn, $update_query);
    if ($stmt) {
        mysqli_stmt_bind_param($stmt, "iii", $quantity, $cart_id, $user_id);
        $success = mysqli_stmt_execute($stmt);
        mysqli_stmt_close($stmt);
    } else {
        error_log('Update query prepare failed: ' . mysqli_error($conn));
        $success = false;
    }

    // Fetch price for subtotal
    $price_query = "SELECT price, discountPrice FROM products WHERE productId = ?";
    $stmt = mysqli_prepare($conn, $price_query);
    if ($stmt) {
        mysqli_stmt_bind_param($stmt, "i", $product_id);
        mysqli_stmt_execute($stmt);
        $price_result = mysqli_fetch_assoc(mysqli_stmt_get_result($stmt));
        mysqli_stmt_close($stmt);
        $price = $price_result['discountPrice'] && $price_result['discountPrice'] < $price_result['price'] 
                 ? $price_result['discountPrice'] 
                 : $price_result['price'];
        $subtotal = $price * $quantity;
    } else {
        error_log('Price query prepare failed: ' . mysqli_error($conn));
        $success = false;
        $subtotal = 0;
    }

    header('Content-Type: application/json');
    echo json_encode([
        'success' => $success,
        'subtotal' => number_format($subtotal, 2),
        'quantity' => $quantity,
        'message' => $success ? 'Quantity updated successfully' : 'Failed to update quantity'
    ]);
    exit;
}

// Handle remove item
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'remove_item' && $_POST['csrf_token'] === $_SESSION['csrf_token']) {
    $cart_id = intval($_POST['cartId']);
    $delete_query = "DELETE FROM cart WHERE cartId = ? AND userId = ?";
    $stmt = mysqli_prepare($conn, $delete_query);
    if ($stmt) {
        mysqli_stmt_bind_param($stmt, "ii", $cart_id, $user_id);
        $success = mysqli_stmt_execute($stmt);
        mysqli_stmt_close($stmt);
    } else {
        error_log('Delete query prepare failed: ' . mysqli_error($conn));
        $success = false;
    }

    header('Content-Type: application/json');
    echo json_encode([
        'success' => $success,
        'message' => $success ? 'Item removed from cart' : 'Failed to remove item'
    ]);
    exit;
}
?>

<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Cart - OfferHub</title>
    <link rel="stylesheet" href="../../public/assets/css/style.css">
    <link rel="stylesheet" href="../../public/assets/css/cart.css">
    <link href="https://unpkg.com/boxicons@2.1.2/css/boxicons.min.css" rel='stylesheet'>
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.0.0/css/all.min.css">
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

<div class="alert-container" id="alert-container"></div>

<div class="container">
    <div class="container-header">
        <div class="breadcrumb">
            <a href="../../index.php">Home</a> > <a href="cart.php">Cart</a>
        </div>
        <div class="container-title">
            <h2>My Cart</h2>
        </div>
    </div>
    <div class="cart-container">
        <div class="cart-items">
            <div class="cart-header">
                <div class="item-header"><h4>Item</h4></div>
                <div class="price-header"><h4>Price</h4></div>
                <div class="quantity-header"><h4>Quantity</h4></div>
                <div class="subtotal-header"><h4>Subtotal</h4></div>
                <div class="action-header"><h4>Action</h4></div>
            </div>
            <div id="cart-items">
                <?php if (empty($cart_items)): ?>
                    <p class="empty-cart" id="empty-cart-message">Your cart is empty</p><br>
                    <a href="shop.php" class="start-shopping">Start shopping now!</a>
                <?php else: ?>
                    <?php foreach ($cart_items as $item): ?>
                        <?php
                        $price = $item['discountPrice'] && $item['discountPrice'] < $item['price'] 
                                 ? $item['discountPrice'] 
                                 : $item['price'];
                        $subtotal = $price * $item['quantity'];
                        ?>
                        <div class="cart-wrapper" data-cart-id="<?php echo htmlspecialchars($item['cartId']); ?>">
                            <div class="cart-item">
                                <div class="item-info">
                                    <div class="item-img">
                                        <img src="<?php echo htmlspecialchars($item['imageURL'] ? '../../' . $item['imageURL'] : '../../public/assets/images/default-product.png'); ?>" alt="Product">
                                    </div>
                                    <div class="item-text">
                                        <p class="item-name">
                                            <a href="product.php?productId=<?php echo htmlspecialchars($item['productId']); ?>">
                                                <?php echo htmlspecialchars($item['name']); ?>
                                            </a>
                                            <?php if ($item['size'] || $item['color']): ?>
                                                <br>
                                                <small>
                                                    <?php echo $item['size'] ? 'Size: ' . htmlspecialchars($item['size']) : ''; ?>
                                                    <?php echo $item['size'] && $item['color'] ? ' | ' : ''; ?>
                                                    <?php echo $item['color'] ? 'Color: <span style="background-color: ' . htmlspecialchars($item['color']) . '; display: inline-block; width: 12px; height: 12px; vertical-align: middle;"></span>' : ''; ?>
                                                </small>
                                            <?php endif; ?>
                                        </p>
                                    </div>
                                </div>
                            </div>
                            <div class="item-price"><?php echo number_format($price, 2); ?></div>
                            <div class="quantity-control">
                                <button class="decrease-quantity">-</button>
                                <input type="text" class="item-quantity" value="<?php echo htmlspecialchars($item['quantity']); ?>" 
                                       min="0" max="<?php echo htmlspecialchars($item['stock']); ?>" 
                                       data-product-id="<?php echo htmlspecialchars($item['productId']); ?>" 
                                       data-cart-id="<?php echo htmlspecialchars($item['cartId']); ?>" disabled>
                                <button class="increase-quantity">+</button>
                            </div>
                            <div class="item-subtotal"><?php echo number_format($subtotal, 2); ?></div>
                            <div class="action">
                                <a href="product.php?productId=<?php echo htmlspecialchars($item['productId']); ?>" class="edit-item"><i class='bx bxs-edit'></i></a>
                                <button class="delete-item" data-cart-id="<?php echo htmlspecialchars($item['cartId']); ?>"><i class="bx bx-trash remove-item"></i></button>
                            </div>
                        </div>
                    <?php endforeach; ?>
                <?php endif; ?>
            </div>
        </div>

        <div class="cart-actions">
            <?php if (!empty($cart_items)): ?>
                <div class="action-btns">
                    <button class="checkout-button" onclick="window.location.href='checkout.php'">Proceed to Checkout</button>
                    <a href="shop.php" class="continue-shopping">Continue Shopping</a>
                </div>
                <div class="total-price">
                    Total: ₦<span id="total-price"><?php echo number_format($total_price, 2); ?></span>
                </div>
            <?php endif; ?>
        </div>
    </div>
</div>

<?php require __DIR__ . '../../components/footer.php'; ?>

<script>
document.addEventListener('DOMContentLoaded', function() {
    // Alert handling function
    function showAlert(type, status, message) {
        const alertContainer = document.getElementById('alert-container');
        if (!alertContainer) return;

        const alertDiv = document.createElement('div');
        alertDiv.className = `alert ${type}`;
        alertDiv.innerHTML = `
            <div class="alert-icon ${type}-icon">
                <img src="../../public/assets/icons/${type === 'success' ? 'check' : type === 'error' ? 'error' : type === 'warning' ? 'warning' : 'siren'}.png">
            </div>
            <button class="close-alert">
                <i class="bx bx-x"></i>
            </button>
            <div class="alert-info">
                <h4 class="alert-status">${status}</h4>
                <p class="alert-message">${message}</p>
            </div>
        `;
        alertContainer.appendChild(alertDiv);
        setTimeout(() => alertDiv.classList.add('show'), 100);
        setTimeout(() => {
            alertDiv.classList.remove('show');
            setTimeout(() => alertDiv.remove(), 500);
        }, 5000);
        alertDiv.querySelector('.close-alert').addEventListener('click', () => {
            alertDiv.classList.remove('show');
            setTimeout(() => alertDiv.remove(), 500);
        });
    }

    // Display session alerts
    if (window.alertData && window.alertData.length > 0) {
        window.alertData.forEach(alert => {
            showAlert(alert.type, alert.status, alert.message);
        });
    }

    // Update total price
    function updateTotalPrice() {
        let total = 0;
        document.querySelectorAll('.cart-wrapper').forEach(row => {
            const subtotal = parseFloat(row.querySelector('.item-subtotal').textContent.replace(',', ''));
            total += subtotal;
        });
        const totalPriceElement = document.querySelector('#total-price');
        if (totalPriceElement) {
            totalPriceElement.textContent = total.toFixed(2);
        }
        return total;
    }

    // Handle empty cart UI
    function handleEmptyCart() {
        const remainingItems = document.querySelectorAll('.cart-wrapper').length;
        if (remainingItems === 0) {
            const cartItems = document.querySelector('#cart-items');
            cartItems.innerHTML = '<p class="empty-cart" id="empty-cart-message">Your cart is empty</p><br><a href="shop.php" class="start-shopping">Start shopping now!</a>';
            document.querySelector('.cart-actions').innerHTML = '';
        }
    }

    // Render cart item
    function renderCartItem(item) {
        const price = item.discountPrice && item.discountPrice < item.price ? item.discountPrice : item.price;
        const subtotal = price * item.quantity;
        return `
            <div class="cart-wrapper" data-cart-id="${item.cartId}">
                <div class="cart-item">
                    <div class="item-info">
                        <div class="item-img">
                            <img src="${item.imageURL ? '../../' + item.imageURL : '../../public/assets/images/default-product.png'}" alt="Product">
                        </div>
                        <div class="item-text">
                            <p class="item-name">
                                <a href="product.php?productId=${item.productId}">${item.name}</a>
                                ${item.size || item.color ? `
                                    <br>
                                    <small>
                                        ${item.size ? `Size: ${item.size}` : ''}
                                        ${item.size && item.color ? ' | ' : ''}
                                        ${item.color ? `Color: <span style="background-color: ${item.color}; display: inline-block; width: 12px; height: 12px; vertical-align: middle;"></span>` : ''}
                                    </small>
                                ` : ''}
                            </p>
                        </div>
                    </div>
                </div>
                <div class="item-price">${price.toFixed(2)}</div>
                <div class="quantity-control">
                    <button class="decrease-quantity">-</button>
                    <input type="text" class="item-quantity" value="${item.quantity}" 
                           min="0" max="${item.stock}" 
                           data-product-id="${item.productId}" 
                           data-cart-id="${item.cartId}" disabled>
                    <button class="increase-quantity">+</button>
                </div>
                <div class="item-subtotal">${subtotal.toFixed(2)}</div>
                <div class="action">
                    <a href="product.php?productId=${item.productId}" class="edit-item"><i class='bx bxs-edit'></i></a>
                    <button class="delete-item" data-cart-id="${item.cartId}"><i class="bx bx-trash remove-item"></i></button>
                </div>
            </div>
        `;
    }

    // Quantity control
    function attachQuantityListeners() {
        document.querySelectorAll('.quantity-control button').forEach(button => {
            button.removeEventListener('click', handleQuantityUpdate); // Prevent duplicate listeners
            button.addEventListener('click', handleQuantityUpdate);
        });
    }

    async function handleQuantityUpdate() {
        const row = this.closest('.cart-wrapper');
        const quantityInput = row.querySelector('.item-quantity');
        const cartId = row.dataset.cartId;
        const productId = quantityInput.dataset.productId;
        let quantity = parseInt(quantityInput.value);

        if (this.classList.contains('increase-quantity')) {
            quantity++;
        } else if (this.classList.contains('decrease-quantity')) {
            quantity--;
        }

        try {
            const response = await fetch('cart.php', {
                method: 'POST',
                headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
                body: `action=update_quantity&cartId=${cartId}&quantity=${quantity}&productId=${productId}&csrf_token=<?php echo urlencode($_SESSION['csrf_token']); ?>`
            });

            if (!response.ok) {
                throw new Error(`HTTP error! Status: ${response.status}`);
            }

            const result = await response.json();
            if (result.success) {
                if (result.remove) {
                    row.remove();
                    handleEmptyCart();
                    showAlert('success', 'Success', result.message);
                } else {
                    quantityInput.value = result.quantity;
                    row.querySelector('.item-subtotal').textContent = result.subtotal;
                    updateTotalPrice();
                    showAlert('success', 'Success', result.message);
                }
            } else {
                showAlert('error', 'Error', result.message || 'Failed to update quantity');
            }
        } catch (error) {
            showAlert('error', 'Error', 'An error occurred. Please try again.');
            console.error('Quantity update error:', error);
        }
    }

    // Delete item
    function attachDeleteListeners() {
        document.querySelectorAll('.delete-item').forEach(button => {
            button.removeEventListener('click', handleDeleteItem); // Prevent duplicate listeners
            button.addEventListener('click', handleDeleteItem);
        });
    }

    async function handleDeleteItem() {
        const cartId = this.dataset.cartId;
        const row = this.closest('.cart-wrapper');

        try {
            const response = await fetch('cart.php', {
                method: 'POST',
                headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
                body: `action=remove_item&cartId=${cartId}&csrf_token=<?php echo urlencode($_SESSION['csrf_token']); ?>`
            });

            if (!response.ok) {
                throw new Error(`HTTP error! Status: ${response.status}`);
            }

            const result = await response.json();
            if (result.success) {
                row.remove();
                handleEmptyCart();
                updateTotalPrice();
                showAlert('success', 'Success', result.message);
            } else {
                showAlert('error', 'Error', result.message || 'Failed to remove item');
            }
        } catch (error) {
            showAlert('error', 'Error', 'An error occurred. Please try again.');
            console.error('Delete item error:', error);
        }
    }

    // Polling for cart updates
    const userId = <?php echo $user_id; ?>;
    let lastUpdate = '<?php echo date('Y-m-d H:i:s'); ?>';
    const csrfToken = '<?php echo htmlspecialchars($_SESSION['csrf_token']); ?>';
    let retryCount = 0;
    const maxRetries = 3;

    function pollCartUpdates() {
        fetch(`../../functions/check_updates.php?userId=${userId}&lastUpdate=${encodeURIComponent(lastUpdate)}&context=cart_updates&csrf_token=${encodeURIComponent(csrfToken)}`)
            .then(response => {
                if (!response.ok) throw new Error(`HTTP error: ${response.status}`);
                return response.json();
            })
            .then(data => {
                retryCount = 0; // Reset retry count on success
                if (data.success) {
                    if (data.cartItems && data.cartItems.length > 0) {
                        const cartItemsContainer = document.getElementById('cart-items');
                        const existingCartIds = Array.from(document.querySelectorAll('.cart-wrapper')).map(row => row.dataset.cartId);
                        const newCartIds = data.cartItems.map(item => item.cartId.toString());

                        // Remove deleted items
                        document.querySelectorAll('.cart-wrapper').forEach(row => {
                            if (!newCartIds.includes(row.dataset.cartId)) {
                                row.remove();
                            }
                        });

                        // Update or add items
                        data.cartItems.forEach(item => {
                            const existingRow = document.querySelector(`.cart-wrapper[data-cart-id="${item.cartId}"]`);
                            if (existingRow) {
                                // Update existing item
                                const quantityInput = existingRow.querySelector('.item-quantity');
                                const subtotal = (item.discountPrice && item.discountPrice < item.price ? item.discountPrice : item.price) * item.quantity;
                                quantityInput.value = item.quantity;
                                existingRow.querySelector('.item-subtotal').textContent = subtotal.toFixed(2);
                            } else {
                                // Add new item
                                cartItemsContainer.insertAdjacentHTML('afterbegin', renderCartItem(item));
                            }
                        });

                        // Update UI
                        if (document.querySelectorAll('.cart-wrapper').length > 0) {
                            const emptyMessage = document.getElementById('empty-cart-message');
                            if (emptyMessage) emptyMessage.remove();
                            const startShoppingLink = document.querySelector('.start-shopping');
                            if (startShoppingLink) startShoppingLink.remove();
                            let cartActions = document.querySelector('.cart-actions');
                            if (!cartActions.innerHTML) {
                                cartActions.innerHTML = `
                                    <div class="action-btns">
                                        <button class="checkout-button" onclick="window.location.href='checkout.php'">Proceed to Checkout</button>
                                        <a href="shop.php" class="continue-shopping">Continue Shopping</a>
                                    </div>
                                    <div class="total-price">
                                        Total: ₦<span id="total-price">${updateTotalPrice().toFixed(2)}</span>
                                    </div>
                                `;
                            }
                        }
                        attachQuantityListeners();
                        attachDeleteListeners();
                        updateTotalPrice();
                    } else {
                        handleEmptyCart();
                    }

                    // Display order notifications
                    if (data.notifications && data.notifications.length > 0) {
                        data.notifications.forEach(notification => {
                            showAlert('info', notification.title, notification.message);
                        });
                    }

                    lastUpdate = data.lastUpdate;
                }
                setTimeout(pollCartUpdates, 5000); // Poll every 5 seconds
            })
            .catch(error => {
                console.error('Cart poll error:', error);
                if (retryCount < maxRetries) {
                    retryCount++;
                    setTimeout(pollCartUpdates, 5000 * retryCount); // Exponential backoff
                } else {
                    showAlert('error', 'Error', 'Failed to fetch cart updates. Please refresh the page.');
                }
            });
    }

    // Initial listeners
    attachQuantityListeners();
    attachDeleteListeners();
    pollCartUpdates();
});
</script>
</body>
</html>