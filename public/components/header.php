<?php
session_start();
require_once __DIR__ . '/../../config/config.php';

$userImage = "../../public/images/default-user-pic.jpg";
$unreadCount = 0;
$cartCount = 0;
$lastUpdate = date('Y-m-d H:i:s');

if (isset($_SESSION['user_id'])) {
    $user_id = (int)$_SESSION['user_id'];

    $query = "SELECT userImage, username, doNotDisturb FROM users WHERE userId = ?";
    $stmt = mysqli_prepare($conn, $query);
    mysqli_stmt_bind_param($stmt, "i", $user_id);
    mysqli_stmt_execute($stmt);
    $result = mysqli_stmt_get_result($stmt);
    if ($result && mysqli_num_rows($result) > 0) {
        $user = mysqli_fetch_assoc($result);
        $userImage = $user['userImage'] ?: $userImage;
        $_SESSION['user_name'] = $user['username'];
        $doNotDisturb = $user['doNotDisturb'];
    }
    mysqli_stmt_close($stmt);

    $query = "
        SELECT 
            (SELECT COUNT(*) FROM notifications WHERE recipientId = ? AND recipientType = 'user' AND isRead = 0 AND createdAt <= ?) AS unread_count,
            (SELECT SUM(quantity) FROM cart WHERE userId = ?) AS cart_count
    ";
    $stmt = mysqli_prepare($conn, $query);
    mysqli_stmt_bind_param($stmt, "isi", $user_id, $lastUpdate, $user_id);
    mysqli_stmt_execute($stmt);
    $result = mysqli_stmt_get_result($stmt);
    if ($result) {
        $row = mysqli_fetch_assoc($result);
        $unreadCount = (int)($row['unread_count'] ?? 0);
        $cartCount = (int)($row['cart_count'] ?? 0);
    }
    mysqli_stmt_close($stmt);
}
?>

<header class="header">
    <div class="top-bar" id="top-bar">
        <div class="topbar-text">
            <p>Exclusive Weekend Offer: Save 20% on All Items! Hurry, Limited Time Only!</p>
        </div>
        <button class="close-top-bar" id="close-top-bar">
            <i class='bx bx-x'></i>
        </button>
    </div>
    <nav class="navbar">
        <div class="logo">
            <a href="../../index.php">
                <img src="../../public/assets/icons/OfferHub-Logo.png" alt="OfferHub-logo">
            </a>
        </div>
        <div class="search-bar">
            <form method="GET" action="../../public/pages/shop.php" id="header-search-form" style="display: flex;">
                <input type="text" id="search-input" name="search" placeholder="Search for products, categories, or brands" value="<?php echo isset($_GET['search']) ? htmlspecialchars($_GET['search']) : ''; ?>">
                <select name="categoryName">
                    <option value="">All Categories</option>
                    <?php
                    $cat_query = "SELECT categoryName FROM categories ORDER BY categoryName ASC";
                    $cat_result = mysqli_query($conn, $cat_query);
                    if ($cat_result) {
                        while ($cat = mysqli_fetch_assoc($cat_result)) {
                            $selected = (isset($_GET['categoryName']) && $_GET['categoryName'] === $cat['categoryName']) ? 'selected' : '';
                            echo '<option value="' . htmlspecialchars($cat['categoryName']) . '" ' . $selected . '>' . htmlspecialchars($cat['categoryName']) . '</option>';
                        }
                    }
                    ?>
                </select>
                <button type="submit" id="search-btn"><i class="fa fa-search"></i></button>
            </form>
        </div>
        <div class="nav-icons">
            <button class="menu-toggle" id="menu-toggle">
                <i class='bx bx-menu'></i>
            </button>
            <a href="../../public/pages/notification.php" class="bell-icon">
                <i class="bx bx-bell"></i>
                <?php if ($unreadCount > 0): ?>
                    <span class="alert-badge" id="notification-badge"><?php echo $unreadCount; ?></span>
                <?php endif; ?>
            </a>
            <a href="../../public/pages/bookmark.php" class="bookmark-icon">
                <i class="bx bx-heart"></i>
            </a>
            <a href="../../public/pages/cart.php" class="cart-icon">
                <i class="bx bx-cart"></i>
                <?php if ($cartCount > 0): ?>
                    <span class="alert-badge" id="cart-badge"><?php echo $cartCount; ?></span>
                <?php endif; ?>
            </a>
            <?php if (isset($_SESSION['user_id'])): ?>
                <div class="nav-user">
                    <div class="nav-user-img">
                        <img src="<?php echo htmlspecialchars($userImage ? '../../' . $userImage : '../../public/assets/images/default-p.png'); ?>" alt="User Profile">
                    </div>
                    <div class="nav-user-text">
                        <div>
                            <p>Welcome Back!</p>
                            <h4 class="nav-user-name"><?php echo htmlspecialchars($_SESSION['user_name']); ?></h4>
                        </div>
                        <i class='bx bxs-chevron-down'></i>
                        <ul class="nav-user-dropdown">
                            <li><a href="../../public/pages/profile.php">My Profile</a></li>
                            <li><a href="../../public/pages/order_history.php">Order History</a></li>
                            <li><a href="../../public/logout.php">Logout</a></li>
                        </ul>
                    </div>
                </div>
            <?php else: ?>
                <a href="../../public/login.php" class="user-btn">Registration/Login</a>
            <?php endif; ?>
        </div>
    </nav>
</header>

<script>
    document.addEventListener('DOMContentLoaded', function() {
        // Allow Enter key to trigger search
        const searchInput = document.getElementById('search-input');
        const searchBtn = document.getElementById('search-btn');
        if (searchInput && searchBtn) {
            searchInput.addEventListener('keydown', function(e) {
                if (e.key === 'Enter') {
                    searchBtn.click();
                }
            });
        }

        // User dropdown
        const navUser = document.querySelector('.nav-user');
        const dropdown = document.querySelector('.nav-user-dropdown');
        const chevronIcon = document.querySelector('.nav-user-text i');
        if (navUser && dropdown && chevronIcon) {
            navUser.addEventListener('click', function(event) {
                event.stopPropagation();
                dropdown.style.display = dropdown.style.display === 'block' ? 'none' : 'block';
                chevronIcon.classList.toggle('bxs-chevron-down');
                chevronIcon.classList.toggle('bxs-chevron-up');
            });
            document.addEventListener('click', function(event) {
                if (!navUser.contains(event.target)) {
                    dropdown.style.display = 'none';
                    chevronIcon.classList.remove('bxs-chevron-up');
                    chevronIcon.classList.add('bxs-chevron-down');
                }
            });
        }

        // Close top bar
        const closeTopBar = document.getElementById('close-top-bar');
        const topBar = document.getElementById('top-bar');
        if (topBar) {
            const topBarVersion = 'v1';
            const topBarClosed = localStorage.getItem('topBarClosed');
            const topBarClosedVersion = localStorage.getItem('topBarClosedVersion');
            const topBarSession = sessionStorage.getItem('topBarSession');
            if (topBarClosed === 'true' && topBarClosedVersion === topBarVersion && topBarSession === '<?php echo session_id(); ?>') {
                topBar.style.display = 'none';
            }
            if (closeTopBar) {
                closeTopBar.addEventListener('click', function() {
                    topBar.style.display = 'none';
                    localStorage.setItem('topBarClosed', 'true');
                    localStorage.setItem('topBarClosedVersion', topBarVersion);
                    sessionStorage.setItem('topBarSession', '<?php echo session_id(); ?>');
                });
            }
        }

        // Toggle mobile menu
        const menuToggle = document.getElementById('menu-toggle');
        const navIcons = document.querySelector('.nav-icons');
        if (menuToggle && navIcons) {
            menuToggle.addEventListener('click', function() {
                navIcons.classList.toggle('active');
            });
            document.addEventListener('click', function(event) {
                if (!navIcons.contains(event.target) && !menuToggle.contains(event.target)) {
                    navIcons.classList.remove('active');
                }
            });
        }

        // WebSocket for real-time counts
        <?php if (isset($_SESSION['user_id'])): ?>
            const userId = <?php echo $user_id; ?>;
            const csrfToken = '<?php echo htmlspecialchars($_SESSION['csrf_token']); ?>';
            const doNotDisturb = <?php echo $doNotDisturb ? 'true' : 'false'; ?>;
            let socket;

            function initWebSocket() {
                socket = new WebSocket('ws://localhost:8080');

                socket.onopen = () => {
                    console.log('WebSocket connected');
                    socket.send(JSON.stringify({
                        type: 'auth',
                        userId: userId,
                        isAdmin: false,
                    }));
                };

                socket.onmessage = (event) => {
                    const data = JSON.parse(event.data);
                    if (!data.success) {
                        console.error('WebSocket error:', data.error);
                        return;
                    }

                    if (data.type === 'counts_update') {
                        // Skip notification count updates if DND is enabled
                        if (!doNotDisturb) {
                            updateNotificationBadge(data.unreadCount);
                        }
                        updateCartBadge(data.cartCount);
                    }
                };

                socket.onclose = () => {
                    console.log('WebSocket disconnected. Reconnecting...');
                    setTimeout(initWebSocket, 5000);
                };

                socket.onerror = (error) => {
                    console.error('WebSocket error:', error);
                    startFallbackPolling();
                };
            }

            function updateNotificationBadge(count) {
                const notificationBadge = document.getElementById('notification-badge');
                if (count > 0) {
                    if (notificationBadge) {
                        notificationBadge.textContent = count;
                        notificationBadge.style.display = 'block';
                    } else {
                        const bellIcon = document.querySelector('.bell-icon');
                        if (bellIcon) {
                            bellIcon.insertAdjacentHTML('beforeend', `<span class="alert-badge" id="notification-badge">${count}</span>`);
                        }
                    }
                } else if (notificationBadge) {
                    notificationBadge.style.display = 'none';
                }
            }

            function updateCartBadge(count) {
                const cartBadge = document.getElementById('cart-badge');
                if (count > 0) {
                    if (cartBadge) {
                        cartBadge.textContent = count;
                        cartBadge.style.display = 'block';
                    } else {
                        const cartIcon = document.querySelector('.cart-icon');
                        if (cartIcon) {
                            cartIcon.insertAdjacentHTML('beforeend', `<span class="alert-badge" id="cart-badge">${count}</span>`);
                        }
                    }
                } else if (cartBadge) {
                    cartBadge.style.display = 'none';
                }
            }

            // Fallback polling
            let lastUpdate = '<?php echo $lastUpdate; ?>';
            let retryCount = 0;
            const maxRetries = 3;

            function startFallbackPolling() {
                fetch(`../functions/check_updates.php?userId=${userId}&lastUpdate=${encodeURIComponent(lastUpdate)}&context=header_counts&csrf_token=${encodeURIComponent(csrfToken)}`)
                    .then(response => {
                        if (!response.ok) throw new Error(`HTTP error: ${response.status}`);
                        return response.json();
                    })
                    .then(data => {
                        retryCount = 0;
                        if (data.success) {
                            lastUpdate = data.lastUpdate;
                            if (!doNotDisturb) {
                                updateNotificationBadge(data.unreadCount);
                            }
                            updateCartBadge(data.cartCount);
                        }
                        setTimeout(startFallbackPolling, 5000);
                    })
                    .catch(error => {
                        console.error('Fallback polling error:', error);
                        if (retryCount < maxRetries) {
                            retryCount++;
                            setTimeout(startFallbackPolling, 5000 * retryCount);
                        } else {
                            showAlert('error', 'Error', 'Failed to fetch updates. Please refresh the page.');
                        }
                    });
            }

            function showAlert(type, title, message) {
                const alertContainer = document.createElement('div');
                alertContainer.className = `alert alert-${type}`;
                alertContainer.innerHTML = `<strong>${title}</strong>: ${message}`;
                document.body.prepend(alertContainer);
                setTimeout(() => alertContainer.remove(), 5000);
            }

            initWebSocket();
        <?php endif; ?>
    });
</script>