<?php
session_start();
require_once __DIR__ . '/../../config/config.php';

// Check if user is logged in
if (!isset($_SESSION['user_id'])) {
    header("Location: login.php");
    exit();
}

$user_id = (int)$_SESSION['user_id'];

// Initialize variables
$products = [];
$coupons = [];
$search = '';
$categories = [];
$min_price = '';
$max_price = '';
$discount_types = [];
$rating = '';
$category_options = [];
$error_message = '';
$no_results = false;

// Fetch available categories
$category_query = "SELECT categoryName FROM categories ORDER BY categoryName";
$category_result = mysqli_query($conn, $category_query);
while ($row = mysqli_fetch_assoc($category_result)) {
    $category_options[] = $row['categoryName'];
}

// Handle search and filters
$conditions = ["b.userId = ?"];
$params = [$user_id];
$param_types = "i";

if ($_SERVER['REQUEST_METHOD'] === 'POST' || isset($_GET['search'])) {
    // Search
    $search = trim($_POST['search'] ?? $_GET['search'] ?? '');
    if ($search !== '') {
        $search = '%' . mysqli_real_escape_string($conn, $search) . '%';
        $conditions[] = "p.name LIKE ?";
        $params[] = $search;
        $param_types .= "s";
    }

    // Categories
    if (!empty($_POST['categories']) && is_array($_POST['categories'])) {
        $categories = array_filter(array_map('trim', $_POST['categories']), function($cat) use ($category_options) {
            return in_array($cat, $category_options);
        });
        if (!empty($categories)) {
            $placeholders = implode(',', array_fill(0, count($categories), '?'));
            $conditions[] = "c.categoryName IN ($placeholders)";
            $params = array_merge($params, $categories);
            $param_types .= str_repeat("s", count($categories));
        }
    }

    // Price range
    if (isset($_POST['min_price']) && is_numeric($_POST['min_price']) && $_POST['min_price'] >= 0) {
        $min_price = floatval($_POST['min_price']);
        $conditions[] = "p.discountPrice >= ?";
        $params[] = $min_price;
        $param_types .= "d";
    }
    if (isset($_POST['max_price']) && is_numeric($_POST['max_price']) && $_POST['max_price'] >= 0) {
        $max_price = floatval($_POST['max_price']);
        if ($min_price !== '' && $max_price < $min_price) {
            $error_message = 'Max price cannot be less than min price.';
        } else {
            $conditions[] = "p.discountPrice <= ?";
            $params[] = $max_price;
            $param_types .= "d";
        }
    }

    // Discount types
    if (!empty($_POST['discount_types']) && is_array($_POST['discount_types'])) {
        $valid_discount_types = ['Percentage Discount', 'Buy 1 Get 1', 'Free Shipping'];
        $discount_types = array_filter($_POST['discount_types'], function($type) use ($valid_discount_types) {
            return in_array($type, $valid_discount_types);
        });
        $discount_conditions = [];
        if (in_array('Percentage Discount', $discount_types)) {
            $discount_conditions[] = "p.discountPrice < p.price AND p.discountPrice > 0";
        }
        if (in_array('Buy 1 Get 1', $discount_types)) {
            $discount_conditions[] = "p.description LIKE '%Buy 1 Get 1%'";
        }
        if (in_array('Free Shipping', $discount_types)) {
            $discount_conditions[] = "p.description LIKE '%Free Shipping%'";
        }
        if ($discount_conditions) {
            $conditions[] = "(" . implode(" OR ", $discount_conditions) . ")";
        }
    }

    // Ratings
    if (isset($_POST['rating']) && in_array($_POST['rating'], [1, 2, 3, 4, 5])) {
        $rating = (int)$_POST['rating'];
        $conditions[] = "COALESCE(AVG(r.rating), 0) >= ?";
        $params[] = $rating;
        $param_types .= "i";
    }
}

// Build product query
$where_clause = !empty($conditions) ? "WHERE " . implode(" AND ", $conditions) : "";
$product_query = "
    SELECT p.productId, p.name, p.description, pi.imageURL, p.price, p.discountPrice, p.dealEndDate, p.stock, 
           c.categoryName, COALESCE(AVG(r.rating), 0) as avg_rating
    FROM bookmarks b
    JOIN products p ON b.productId = p.productId
    LEFT JOIN categories c ON p.categoryId = c.categoryId
    LEFT JOIN product_images pi ON p.productId = pi.productId AND pi.isMain = TRUE
    LEFT JOIN reviews r ON p.productId = r.productId
    $where_clause
    GROUP BY p.productId, p.name, p.description, pi.imageURL, p.price, p.discountPrice, p.dealEndDate, p.stock, c.categoryName
    ORDER BY b.bookmarked_at DESC
";
$stmt = mysqli_prepare($conn, $product_query);
if ($stmt) {
    if ($params) {
        mysqli_stmt_bind_param($stmt, $param_types, ...$params);
    }
    mysqli_stmt_execute($stmt);
    $result = mysqli_stmt_get_result($stmt);
    while ($row = mysqli_fetch_assoc($result)) {
        $products[] = $row;
    }
    mysqli_stmt_close($stmt);
    $no_results = empty($products) && !empty($conditions);
} else {
    $error_message = 'Failed to fetch products due to a database error.';
}

// Fetch bookmarked product IDs
$bookmarked_product_ids = [];
if ($user_id) {
    $bookmark_query = "SELECT productId FROM bookmarks WHERE userId = ?";
    $stmt = mysqli_prepare($conn, $bookmark_query);
    mysqli_stmt_bind_param($stmt, "i", $user_id);
    mysqli_stmt_execute($stmt);
    $bookmark_result = mysqli_stmt_get_result($stmt);
    while ($row = mysqli_fetch_assoc($bookmark_result)) {
        $bookmarked_product_ids[] = $row['productId'];
    }
    mysqli_stmt_close($stmt);
}

// Fetch coupons
$coupons = [];
$coupon_query = "
    SELECT c.couponId, c.code, c.discount, c.discount_percentage, c.expiry_date, c.imageURL, c.link, b.name AS brandName
    FROM user_coupons uc
    JOIN coupons c ON uc.couponId = c.couponId
    JOIN brands b ON c.brandId = b.brandId
    WHERE uc.userId = ? AND c.is_active = 1 AND c.expiry_date > NOW()
    ORDER BY uc.saved_at DESC
    LIMIT 4
";
$stmt = mysqli_prepare($conn, $coupon_query);
mysqli_stmt_bind_param($stmt, "i", $user_id);
mysqli_stmt_execute($stmt);
$result = mysqli_stmt_get_result($stmt);
while ($row = mysqli_fetch_assoc($result)) {
    $coupons[] = $row;
}
mysqli_stmt_close($stmt);
?>

<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>OfferHub | Bookmark</title>
    <link rel="stylesheet" href="../../public/assets/css/style.css">
    <link rel="stylesheet" href="../../public/assets/css/bookmark.css">
    <link href="https://unpkg.com/boxicons@2.1.2/css/boxicons.min.css" rel="stylesheet">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.0.0/css/all.min.css">
</head>
<body>
<!-- Header -->
<?php require __DIR__ . '../../components/header.php'; ?>
<?php require __DIR__ . '/../../functions/alert.php'; ?>

<!----Bookmark Container---->
<div class="container">
    <div class="container-header">
        <div class="breadcrumb">
            <a href="../../index.php">Home</a> > <a href="bookmark.php">Bookmark</a>
        </div>
        <div class="container-title">
            <h2>Bookmark</h2>
            <div class="action-icons">
                <div class="searchbar-container">
                    <form method="GET" action="bookmark.php" id="search-form">
                        <input type="search" name="search" placeholder="Search bookmarked products..." class="search-bar" value="<?php echo htmlspecialchars($search); ?>">
                        <button type="submit" class="search-btn">
                            <i class="bx bx-search"></i>
                        </button>
                    </form>
                </div>
                <div class="filter-container">
                    <button class="filter-icon" id="open-filter-modal">
                        <i class="bx bx-slider-alt"></i>
                    </button>
                    <!-- Filter Modal -->
                    <div class="filter-modal" id="filter-modal">
                        <div class="filter-modal-content">
                            <div class="filter-header">
                                <h3>Filter Bookmarked Products</h3>
                                <button id="close-filter-modal" class="close-modal">X</button>
                            </div>
                            <form method="POST" action="bookmark.php" id="filter-form">
                                <div class="filter-body">
                                    <!-- Categories -->
                                    <div class="filter-section">
                                        <h4>Categories</h4>
                                        <?php foreach ($category_options as $category): ?>
                                            <label>
                                                <input type="checkbox" name="categories[]" value="<?php echo htmlspecialchars($category); ?>" <?php echo in_array($category, $categories) ? 'checked' : ''; ?>>
                                                <?php echo htmlspecialchars($category); ?>
                                            </label>
                                        <?php endforeach; ?>
                                    </div>
                                    <!-- Price Range -->
                                    <div class="filter-section">
                                        <h4>Price Range (₦)</h4>
                                        <input type="number" name="min_price" id="min-price" placeholder="Min Price" min="0" step="0.01" value="<?php echo htmlspecialchars($min_price); ?>">
                                        <input type="number" name="max_price" id="max-price" placeholder="Max Price" min="0" step="0.01" value="<?php echo htmlspecialchars($max_price); ?>">
                                    </div>
                                    <!-- Discount Type -->
                                    <div class="filter-section">
                                        <h4>Discount Type</h4>
                                        <?php
                                        $discount_options = ['Percentage Discount', 'Buy 1 Get 1', 'Free Shipping'];
                                        foreach ($discount_options as $type): ?>
                                            <label>
                                                <input type="checkbox" name="discount_types[]" value="<?php echo htmlspecialchars($type); ?>" <?php echo in_array($type, $discount_types) ? 'checked' : ''; ?>>
                                                <?php echo htmlspecialchars($type); ?>
                                            </label>
                                        <?php endforeach; ?>
                                    </div>
                                    <!-- Ratings -->
                                    <div class="filter-section">
                                        <h4>Minimum Rating</h4>
                                        <?php
                                        $rating_options = [5 => '5 stars', 4 => '4 stars & above', 3 => '3 stars & above', 2 => '2 stars & above', 1 => '1 star & above'];
                                        foreach ($rating_options as $value => $label): ?>
                                            <label>
                                                <input type="radio" name="rating" value="<?php echo $value; ?>" <?php echo $rating == $value ? 'checked' : ''; ?>>
                                                <?php echo htmlspecialchars($label); ?>
                                            </label>
                                        <?php endforeach; ?>
                                        <label>
                                            <input type="radio" name="rating" value="" <?php echo $rating === '' ? 'checked' : ''; ?>> Any
                                        </label>
                                    </div>
                                </div>
                                <!-- Action Buttons -->
                                <div class="filter-footer">
                                    <button type="submit" id="apply-filter" class="apply-btn">Apply Filter</button>
                                    <button type="button" id="clear-filter" class="clear-btn" onclick="window.location.href='bookmark.php'">Clear Filters</button>
                                </div>
                            </form>
                        </div>
                    </div>
                </div>
            </div>
        </div>
    </div>

    <?php if ($error_message): ?>
        <div class="alert error">
            <div class="alert-icon error-icon">
                <img src="../../public/assets/icons/error.png">
            </div>
            <button class="close-alert"><i class="bx bx-x"></i></button>
            <div class="alert-info">
                <h4 class="alert-status">Error</h4>
                <p class="alert-message"><?php echo htmlspecialchars($error_message); ?></p>
            </div>
        </div>
    <?php endif; ?>

    <div class="bookmark-section">
        <div class="section-title">
            <h3>Coupons</h3>
            <a href="coupons.php">
                <p>View all</p>
                <i class='bx bx-chevrons-right'></i>
            </a>
        </div>
        <div class="coupons-container">
            <?php if (empty($coupons)): ?>
                <p>No coupons bookmarked yet.</p>
            <?php else: ?>
                <?php foreach ($coupons as $coupon): ?>
                    <a href="<?php echo htmlspecialchars($coupon['link']); ?>">
                        <div class="coupon-card">
                            <div class="coupon-text">
                                <p class="discount">
                                    <?php
                                    if ($coupon['discount_percentage'] > 0) {
                                        echo htmlspecialchars($coupon['discount_percentage'] . '% Off');
                                    } else {
                                        echo htmlspecialchars($coupon['discount']);
                                    }
                                    ?>
                                </p>
                                <p class="store"><span>at</span> <?php echo htmlspecialchars($coupon['brandName']); ?></p>
                                <p class="code">Code: <?php echo htmlspecialchars($coupon['code']); ?></p>
                                <p class="expiry">
                                    <?php
                                    $expiry = new DateTime($coupon['expiry_date']);
                                    echo 'Expires: ' . $expiry->format('F j, Y');
                                    ?>
                                </p>
                            </div>
                            <div class="coupon-img">
                                <img src="<?php echo htmlspecialchars($coupon['imageURL'] ? '../../' . $coupon['imageURL'] : '../../public/assets/images/default-coupon.jpg'); ?>" alt="<?php echo htmlspecialchars($coupon['brandName']); ?> Coupon">
                            </div>
                        </div>
                    </a>
                <?php endforeach; ?>
            <?php endif; ?>
        </div>

        <div class="bookmark-container">
            <div class="section-title">
                <h3>Bookmarked Products</h3>
                <a href="#">
                    <p>View all</p>
                    <i class='bx bx-chevrons-right'></i>
                </a>
            </div>
            <div class="product-list">
                <?php if (empty($products)): ?>
                    <p><?php echo $no_results ? 'No products match your search or filter criteria.' : 'No products bookmarked yet.'; ?></p>
                <?php else: ?>
                    <?php foreach ($products as $product): ?>
                        <div class="product">
                            <div class="product-img">
                                <button type="button" class="bookmark-product <?php echo in_array($product['productId'], $bookmarked_product_ids) ? 'active' : ''; ?>" data-product-id="<?php echo htmlspecialchars($product['productId']); ?>">
                                    <i class="bx <?php echo in_array($product['productId'], $bookmarked_product_ids) ? 'bxs-heart' : 'bx-heart'; ?>"></i>
                                </button>
                                <a href="product.php?productId=<?php echo htmlspecialchars($product['productId']); ?>">
                                    <div class="image-prod">
                                        <img src="<?php echo htmlspecialchars($product['imageURL'] ? '../../' . $product['imageURL'] : '../../public/assets/images/default-product.png'); ?>">
                                    </div>
                                </a>
                            </div>
                            <div class="product-text">
                                <div class="star-review">
                                    <?php
                                    $rating = round($product['avg_rating']);
                                    for ($j = 1; $j <= 5; $j++): ?>
                                        <i class="bx <?php echo $j <= $rating ? 'bxs-star' : 'bx-star'; ?>"></i>
                                    <?php endfor; ?>
                                </div>
                                <a href="product.php?productId=<?php echo htmlspecialchars($product['productId']); ?>">
                                    <h4><?php echo htmlspecialchars($product['name']); ?></h4>
                                    <p>
                                        <?php
                                        if ($product['dealEndDate'] && strtotime($product['dealEndDate']) > time()) {
                                            $deal_end = new DateTime($product['dealEndDate']);
                                            echo "Expiry: Valid until " . $deal_end->format('F j, Y') . ".";
                                        } else {
                                            echo htmlspecialchars($product['description']);
                                        }
                                        ?>
                                    </p>
                                    <h4 class="price">
                                        <?php if ($product['discountPrice'] && $product['discountPrice'] < $product['price']): ?>
                                            ₦<?php echo number_format($product['discountPrice'], 2); ?>
                                            <span class="original-price">₦<?php echo number_format($product['price'], 2); ?></span>
                                        <?php else: ?>
                                            ₦<?php echo number_format($product['price'], 2); ?>
                                        <?php endif; ?>
                                    </h4>
                                </a>
                            </div>
                            <div class="product-btn">
                                <button class="add-to-cart-btn" data-product-id="<?php echo htmlspecialchars($product['productId']); ?>" <?php echo $product['stock'] <= 0 ? 'disabled' : ''; ?>>Add to cart</button>
                            </div>
                        </div>
                    <?php endforeach; ?>
                <?php endif; ?>
            </div>
        </div>
    </div>
</div>

<!----------- Footer ----------->
<?php require __DIR__ . '../../components/footer.php'; ?>

<script>
    // Toggle filter modal
    document.getElementById('open-filter-modal').addEventListener('click', () => {
        document.getElementById('filter-modal').classList.add('active');
    });
    document.getElementById('close-filter-modal').addEventListener('click', () => {
        document.getElementById('filter-modal').classList.remove('active');
    });

    // Handle bookmark button clicks
    document.querySelectorAll('.bookmark-product').forEach(bookmarkButton => {
        bookmarkButton.addEventListener('click', async function () {

            const productId = bookmarkButton.dataset.productId;
            const isActive = bookmarkButton.classList.contains('active');
            const action = isActive ? 'remove' : 'add';

            try {
                const response = await fetch('../functions/toggle_bookmark.php', {
                    method: 'POST',
                    headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
                    body: `productId=${encodeURIComponent(productId)}&action=${encodeURIComponent(action)}`
                });

                if (!response.ok) {
                    console.error(`HTTP error! Status: ${response.status}, StatusText: ${response.statusText}`);
                    throw new Error(`HTTP error! Status: ${response.status}`);
                }

                const result = await response.json();

                if (result.success) {
                    if (action === 'add') {
                        bookmarkButton.classList.add('active');
                        bookmarkButton.querySelector('i').classList.remove('bx-heart');
                        bookmarkButton.querySelector('i').classList.add('bxs-heart');
                        showAlert('success', 'Success', 'Product added to bookmarks');
                    } else {
                        bookmarkButton.classList.remove('active');
                        bookmarkButton.querySelector('i').classList.remove('bxs-heart');
                        bookmarkButton.querySelector('i').classList.add('bx-heart');
                        showAlert('success', 'Success', 'Product removed from bookmarks');
                        // Remove product from DOM
                        bookmarkButton.closest('.product').remove();
                        if (!document.querySelectorAll('.product').length) {
                            document.querySelector('.product-list').innerHTML = '<p>No products bookmarked yet.</p>';
                        }
                    }
                } else {
                    showAlert('error', 'Error', result.message || 'Failed to bookmark product');
                }
            } catch (error) {
                console.error('Bookmark error:', error);
                showAlert('error', 'Error', 'An unexpected error occurred. Please try again.');
            }
        });
    });

    // Handle Add to Cart with AJAX
    document.querySelectorAll('.add-to-cart-btn').forEach(button => {
        button.addEventListener('click', async function(e) {
            e.preventDefault();

            const productId = button.getAttribute('data-product-id');
            if (!productId) {
                showAlert('error', 'Error', 'Invalid product ID');
                return;
            }

            button.disabled = true;
            const originalText = button.innerText;
            button.innerText = 'Adding...';

            try {
                const response = await fetch('../functions/add_to_cart.php', {
                    method: 'POST',
                    headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
                    body: `productId=${encodeURIComponent(productId)}`
                });

                if (!response.ok) {
                    console.error(`HTTP error! Status: ${response.status}, StatusText: ${response.statusText}`);
                    throw new Error(`HTTP error! Status: ${response.status}`);
                }

                const result = await response.json();

                if (result.success) {
                    showAlert('success', 'Success', result.message);
                } else {
                    showAlert(result.type || 'error', result.type ? result.type.charAt(0).toUpperCase() + result.type.slice(1) : 'Error', result.message);
                }
            } catch (error) {
                console.error('Error during add to cart:', error);
                showAlert('error', 'Error', 'An unexpected error occurred. Please try again.');
            } finally {
                button.disabled = false;
                button.innerText = originalText;
            }
        });
    });

    // Client-side validation for filter form
    document.getElementById('filter-form').addEventListener('submit', function(e) {
        const minPrice = document.getElementById('min-price').value;
        const maxPrice = document.getElementById('max-price').value;
        if (minPrice && maxPrice && parseFloat(maxPrice) < parseFloat(minPrice)) {
            e.preventDefault();
            showAlert('error', 'Error', 'Max price cannot be less than min price.');
        }
    });
</script>
</body>
</html>