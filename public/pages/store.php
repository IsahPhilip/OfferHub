<?php
session_start();
require __DIR__ . '/../../config/config.php';
require __DIR__ . '/../../functions/alert_helper.php';

// Initialize variables
$brand = null;
$products = [];
$featured_products = [];
$brand_reviews = [];
$categories = [];
$colors = [];
$user_id = isset($_SESSION['user_id']) ? (int)$_SESSION['user_id'] : 0;
$user_has_reviewed_brand = false;
$brand_rating = 0;
$review_count = 0;
$bookmarked_products = [];

// Validate brandId
$brand_id = isset($_GET['brandId']) ? (int)$_GET['brandId'] : 0;
if ($brand_id <= 0) {
    header("Location: ../../index.php");
    exit;
}

// Fetch brand details
$brand_query = "SELECT name, logoURL, description, facebookURL, twitterURL, instagramURL, promotionBannerURL, promotionText, promotionEndDate 
                FROM brands 
                WHERE brandId = ?";
$brand_stmt = mysqli_prepare($conn, $brand_query);
mysqli_stmt_bind_param($brand_stmt, "i", $brand_id);
mysqli_stmt_execute($brand_stmt);
$brand_result = mysqli_stmt_get_result($brand_stmt);
if ($brand_result && $brand = mysqli_fetch_assoc($brand_result)) {
    // Check if promotion is still active
    if ($brand['promotionEndDate'] && strtotime($brand['promotionEndDate']) < time()) {
        $brand['promotionBannerURL'] = null;
        $brand['promotionText'] = null;
        $brand['promotionEndDate'] = null;
    }
} else {
    header("Location: ../../index.php");
    exit;
}
mysqli_stmt_close($brand_stmt);

// Fetch categories for products of this brand
$categories_query = "SELECT DISTINCT c.categoryId, c.categoryName 
                     FROM categories c 
                     JOIN products p ON p.categoryId = c.categoryId 
                     WHERE p.brandId = ?";
$categories_stmt = mysqli_prepare($conn, $categories_query);
mysqli_stmt_bind_param($categories_stmt, "i", $brand_id);
mysqli_stmt_execute($categories_stmt);
$categories_result = mysqli_stmt_get_result($categories_stmt);
while ($row = mysqli_fetch_assoc($categories_result)) {
    $categories[$row['categoryId']] = $row['categoryName'];
}
mysqli_stmt_close($categories_stmt);

// Fetch unique colors for products of this brand
$colors_query = "SELECT DISTINCT colors FROM products WHERE brandId = ? AND colors IS NOT NULL";
$colors_stmt = mysqli_prepare($conn, $colors_query);
mysqli_stmt_bind_param($colors_stmt, "i", $brand_id);
mysqli_stmt_execute($colors_stmt);
$colors_result = mysqli_stmt_get_result($colors_stmt);
while ($row = mysqli_fetch_assoc($colors_result)) {
    if ($row['colors']) {
        $color_array = array_map('trim', explode(',', $row['colors']));
        $colors = array_merge($colors, $color_array);
    }
}
$colors = array_unique($colors);
sort($colors);
mysqli_stmt_close($colors_stmt);

// Fetch all products for this brand
$products_query = "SELECT p.productId, p.name, p.description, p.price, p.discountPrice, p.stock, p.categoryId, p.colors, pi.imageURL 
                   FROM products p 
                   LEFT JOIN product_images pi ON p.productId = pi.productId AND pi.isMain = TRUE 
                   WHERE p.brandId = ? 
                   ORDER BY p.createdAt DESC";
$products_stmt = mysqli_prepare($conn, $products_query);
mysqli_stmt_bind_param($products_stmt, "i", $brand_id);
mysqli_stmt_execute($products_stmt);
$products_result = mysqli_stmt_get_result($products_stmt);
while ($row = mysqli_fetch_assoc($products_result)) {
    $prod_id = $row['productId'];
    $rating_query = "SELECT AVG(rating) as avg_rating, COUNT(*) as review_count 
                     FROM reviews 
                     WHERE productId = ?";
    $rating_stmt = mysqli_prepare($conn, $rating_query);
    mysqli_stmt_bind_param($rating_stmt, "i", $prod_id);
    mysqli_stmt_execute($rating_stmt);
    $rating_result = mysqli_stmt_get_result($rating_stmt);
    if ($rating_result && $rating_row = mysqli_fetch_assoc($rating_result)) {
        $row['avg_rating'] = round($rating_row['avg_rating']);
        $row['review_count'] = $rating_row['review_count'];
    } else {
        $row['avg_rating'] = 0;
        $row['review_count'] = 0;
    }
    mysqli_stmt_close($rating_stmt);
    $row['colors_array'] = $row['colors'] ? array_map('trim', explode(',', $row['colors'])) : [];
    $products[] = $row;
}
mysqli_stmt_close($products_stmt);

// Fetch featured products (top-rated or most recent with discount)
$featured_query = "SELECT p.productId, p.name, p.description, p.price, p.discountPrice, p.stock, pi.imageURL 
                   FROM products p 
                   LEFT JOIN product_images pi ON p.productId = pi.productId AND pi.isMain = TRUE 
                   WHERE p.brandId = ? AND p.discountPrice IS NOT NULL AND p.discountPrice < p.price 
                   ORDER BY p.createdAt DESC 
                   LIMIT 3";
$featured_stmt = mysqli_prepare($conn, $featured_query);
mysqli_stmt_bind_param($featured_stmt, "i", $brand_id);
mysqli_stmt_execute($featured_stmt);
$featured_result = mysqli_stmt_get_result($featured_stmt);
while ($row = mysqli_fetch_assoc($featured_result)) {
    $prod_id = $row['productId'];
    $rating_query = "SELECT AVG(rating) as avg_rating 
                     FROM reviews 
                     WHERE productId = ?";
    $rating_stmt = mysqli_prepare($conn, $rating_query);
    mysqli_stmt_bind_param($rating_stmt, "i", $prod_id);
    mysqli_stmt_execute($rating_stmt);
    $rating_result = mysqli_stmt_get_result($rating_stmt);
    $row['avg_rating'] = 0;
    if ($rating_result && $rating_row = mysqli_fetch_assoc($rating_result)) {
        $row['avg_rating'] = round($rating_row['avg_rating']);
    }
    mysqli_stmt_close($rating_stmt);
    $featured_products[] = $row;
}
mysqli_stmt_close($featured_stmt);

// Fetch brand reviews
$brand_reviews_query = "SELECT br.rating, br.comment, br.createdAt, u.username 
                        FROM brand_reviews br 
                        LEFT JOIN users u ON br.userId = u.userId 
                        WHERE br.brandId = ? 
                        ORDER BY br.createdAt DESC";
$brand_reviews_stmt = mysqli_prepare($conn, $brand_reviews_query);
mysqli_stmt_bind_param($brand_reviews_stmt, "i", $brand_id);
mysqli_stmt_execute($brand_reviews_stmt);
$brand_reviews_result = mysqli_stmt_get_result($brand_reviews_stmt);
$ratings = [];
while ($review = mysqli_fetch_assoc($brand_reviews_result)) {
    $brand_reviews[] = $review;
    $ratings[] = $review['rating'];
}
$review_count = count($ratings);
$brand_rating = $review_count > 0 ? round(array_sum($ratings) / $review_count) : 0;
mysqli_stmt_close($brand_reviews_stmt);

// Check if the user has already reviewed this brand
if ($user_id) {
    $check_review_query = "SELECT 1 FROM brand_reviews WHERE userId = ? AND brandId = ?";
    $check_review_stmt = mysqli_prepare($conn, $check_review_query);
    mysqli_stmt_bind_param($check_review_stmt, "ii", $user_id, $brand_id);
    mysqli_stmt_execute($check_review_stmt);
    $check_review_result = mysqli_stmt_get_result($check_review_stmt);
    $user_has_reviewed_brand = mysqli_num_rows($check_review_result) > 0;
    mysqli_stmt_close($check_review_stmt);
}

$bookmarked_products = [];
if (isset($_SESSION['user_id'])) {
    $user_id = $_SESSION['user_id'];

    // Fetch bookmarked products
    $bookmark_query = "SELECT productId FROM bookmarks WHERE userId = ?";
    $bookmark_stmt = mysqli_prepare($conn, $bookmark_query);
    mysqli_stmt_bind_param($bookmark_stmt, "i", $user_id);
    mysqli_stmt_execute($bookmark_stmt);
    $bookmark_result = mysqli_stmt_get_result($bookmark_stmt);
    while ($row = mysqli_fetch_assoc($bookmark_result)) {
        $bookmarked_products[] = $row['productId'];
    }
    mysqli_stmt_close($bookmark_stmt);
}
?>

<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?php echo htmlspecialchars($brand['name']); ?> Store - OfferHub</title>
    <link rel="stylesheet" href="../../public/assets/css/style.css">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.0.0/css/all.min.css">
    <link href='https://unpkg.com/boxicons@2.1.4/css/boxicons.min.css' rel='stylesheet'>
    <style>
        .promotion-banner {
            background-color: #fffae6;
            padding: 20px;
            text-align: center;
            margin-bottom: 20px;
            border-radius: 5px;
        }
        .promotion-banner img {
            max-width: 100%;
            max-height: 200px;
            margin-bottom: 10px;
        }
        .promotion-banner p {
            font-size: 1.2em;
            color: #e44d26;
            font-weight: bold;
        }
        .store-header {
            text-align: center;
            padding: 20px 0;
            background-color: #f5f5f5;
            border-bottom: 1px solid #ddd;
        }
        .store-header img {
            max-width: 150px;
            height: auto;
            margin-bottom: 10px;
        }
        .store-header h1 {
            font-size: 2em;
            margin-bottom: 10px;
        }
        .store-header .star-review {
            display: flex;
            justify-content: center;
            align-items: center;
            gap: 10px;
            margin-bottom: 10px;
        }
        .store-header .description {
            max-width: 800px;
            margin: 0 auto;
            color: #666;
        }
        .social-links {
            margin-top: 10px;
        }
        .social-links a {
            margin: 0 10px;
            font-size: 1.5em;
            color: #333;
            text-decoration: none;
        }
        .social-links a:hover {
            color: #007bff;
        }
        .filters {
            margin-bottom: 20px;
            display: flex;
            flex-wrap: wrap;
            gap: 2rem;
            align-items: center;
        }
        .filters .filter{
            display: flex;
            flex-direction: column;
        }
        .filters select, .filters input {
            padding: 8px;
            border: 1px solid #ddd;
            border-radius: 5px;
        }
        .filters label {
            margin-right: 5px;
            font-weight: bold;
        }
        @media (max-width: 768px) {
            .product {
                flex: 1 1 calc(50% - 20px);
            }
        }
        @media (max-width: 480px) {
            .product {
                flex: 1 1 100%;
            }
            .filters {
                flex-direction: column;
                align-items: flex-start;
            }
        }
    </style>
</head>
<body>
    <?php require __DIR__ . '../../components/header.php'; ?>
    <?php require __DIR__ . '/../../functions/alert.php'; ?>

    <script>
        window.alertData = <?php
            $alerts = isset($_SESSION['alerts']) ? $_SESSION['alerts'] : [];
            echo json_encode($alerts);
            unset($_SESSION['alerts']);
        ?>;
    </script>

    <div class="container">
        <!-- Promotion Banner -->
        <?php if ($brand['promotionBannerURL'] || $brand['promotionText']): ?>
            <div class="promotion-banner">
                <?php if ($brand['promotionBannerURL']): ?>
                    <img src="<?php echo htmlspecialchars('../../' . $brand['promotionBannerURL']); ?>" alt="Promotion Banner">
                <?php endif; ?>
                <?php if ($brand['promotionText']): ?>
                    <p><?php echo htmlspecialchars($brand['promotionText']); ?></p>
                <?php endif; ?>
            </div>
        <?php endif; ?>

        <!-- Brand Header -->
        <div class="store-header">
            <img src="<?php echo htmlspecialchars($brand['logoURL'] ? '../../' . $brand['logoURL'] : '../../public/assets/images/brands/default.png'); ?>" alt="<?php echo htmlspecialchars($brand['name']); ?> Logo">
            <h1><?php echo htmlspecialchars($brand['name']); ?></h1>
            <div class="star-review">
                <div class="stars">
                    <?php for ($i = 1; $i <= 5; $i++): ?>
                        <i class='bx <?php echo $i <= $brand_rating ? 'bxs-star' : 'bx-star'; ?>'></i>
                    <?php endfor; ?>
                </div>
                <div class="review">
                    <?php echo $brand_rating; ?>/5 based on <?php echo $review_count; ?> reviews
                </div>
            </div>
            <p class="description"><?php echo htmlspecialchars($brand['description'] ?: 'No description available for this brand.'); ?></p>
            <div class="social-links">
                <?php if ($brand['facebookURL']): ?>
                    <a href="<?php echo htmlspecialchars($brand['facebookURL']); ?>" target="_blank" aria-label="Facebook">
                        <i class="fab fa-facebook-f"></i>
                    </a>
                <?php endif; ?>
                <?php if ($brand['twitterURL']): ?>
                    <a href="<?php echo htmlspecialchars($brand['twitterURL']); ?>" target="_blank" aria-label="Twitter">
                        <i class="fab fa-twitter"></i>
                    </a>
                <?php endif; ?>
                <?php if ($brand['instagramURL']): ?>
                    <a href="<?php echo htmlspecialchars($brand['instagramURL']); ?>" target="_blank" aria-label="Instagram">
                        <i class="fab fa-instagram"></i>
                    </a>
                <?php endif; ?>
            </div>
        </div>

        <!-- Featured Products Section -->
        <?php if (!empty($featured_products)): ?>
            <div class="featured-products">
                <div class="section-title">
                    <h3>Featured Products</h3>
                </div>
                <div class="product-list">
                    <?php foreach ($featured_products as $product): ?>
                        <div class="product">
                            <div class="product-img">
                                <a href="product.php?productId=<?php echo htmlspecialchars($product['productId']); ?>">
                                    <img src="<?php echo htmlspecialchars($product['imageURL'] ? '../../' . $product['imageURL'] : '../../public/assets/images/default-product.png'); ?>" alt="<?php echo htmlspecialchars($product['name']); ?>">
                                </a>
                            </div>
                            <div class="product-text">
                                <div class="star-review">
                                    <?php for ($i = 1; $i <= 5; $i++): ?>
                                        <i class="bx <?php echo $i <= $product['avg_rating'] ? 'bxs-star' : 'bx-star'; ?>"></i>
                                    <?php endfor; ?>
                                </div>
                                <a href="product.php?productId=<?php echo htmlspecialchars($product['productId']); ?>">
                                    <h4><?php echo htmlspecialchars($product['name']); ?></h4>
                                    <p><?php echo htmlspecialchars(substr($product['description'], 0, 50)) . '...'; ?></p>
                                    <h4 class="price">
                                        <?php if ($product['discountPrice'] && $product['discountPrice'] < $product['price']): ?>
                                            <span class="original-price">₦<?php echo number_format($product['price'], 2); ?></span>
                                            ₦<?php echo number_format($product['discountPrice'], 2); ?>
                                        <?php else: ?>
                                            ₦<?php echo number_format($product['price'], 2); ?>
                                        <?php endif; ?>
                                    </h4>
                                </a>
                            </div>
                            <div class="product-btn">
                                <form action="cart.php" method="POST">
                                    <input type="hidden" name="productId" value="<?php echo htmlspecialchars($product['productId']); ?>">
                                    <button type="submit" name="add_to_cart" <?php echo $product['stock'] <= 0 ? 'disabled' : ''; ?>>Add to cart</button>
                                </form>
                            </div>
                        </div>
                    <?php endforeach; ?>
                </div>
            </div>
        <?php endif; ?>

        <!-- All Products Section -->
        <div class="all-products">
            <div class="section-title">
                <h3>All Products</h3>
            </div>
            <div class="filters">
                <div class="filter">
                    <label for="sort-products">Sort by:</label>
                    <select id="sort-products">
                        <option value="newest">Newest</option>
                        <option value="price-low">Price: Low to High</option>
                        <option value="price-high">Price: High to Low</option>
                        <option value="rating">Top Rated</option>
                    </select>
                </div>
                <div class="filter">
                    <label for="filter-category">Category:</label>
                    <select id="filter-category">
                        <option value="">All Categories</option>
                        <?php foreach ($categories as $cat_id => $cat_name): ?>
                            <option value="<?php echo htmlspecialchars($cat_id); ?>"><?php echo htmlspecialchars($cat_name); ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="filter">
                    <label for="filter-color">Color:</label>
                    <select id="filter-color">
                        <option value="">All Colors</option>
                        <?php foreach ($colors as $color): ?>
                            <option value="<?php echo htmlspecialchars($color); ?>"><?php echo htmlspecialchars($color); ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="filter">
                    <label for="filter-price-min">Price Range:</label>
                    <div class="input-group">
                        <input type="number" id="filter-price-min" placeholder="Min" min="0" step="0.01">
                        <input type="number" id="filter-price-max" placeholder="Max" min="0" step="0.01">
                    </div>
                </div>
            </div>
            <div class="product-list" id="product-list">
                <?php foreach ($products as $product): ?>
                    <div class="product" 
                         data-price="<?php echo $product['discountPrice'] ?: $product['price']; ?>" 
                         data-rating="<?php echo $product['avg_rating']; ?>" 
                         data-date="<?php echo strtotime($product['createdAt'] ?? 'now'); ?>" 
                         data-category="<?php echo htmlspecialchars($product['categoryId']); ?>" 
                         data-colors='<?php echo json_encode($product['colors_array']); ?>'>
                        <div class="product-img">
                            <div class="like-product <?php echo in_array($product['productId'], $bookmarked_products) ? 'active' : ''; ?>">
                                <i class="bx <?php echo in_array($product['productId'], $bookmarked_products) ? 'bxs-heart' : 'bx-heart'; ?>"></i>
                            </div>
                            <a href="product.php?productId=<?php echo htmlspecialchars($product['productId']); ?>">
                                <div class="image-prod">
                                    <img src="<?php echo htmlspecialchars($product['imageURL'] ? '../../' . $product['imageURL'] : '../../public/assets/images/default-product.png'); ?>" alt="<?php echo htmlspecialchars($product['name']); ?>">
                                </div>
                            </a>
                        </div>
                        <div class="product-text">
                            <div class="star-review">
                                <?php for ($i = 1; $i <= 5; $i++): ?>
                                    <i class="bx <?php echo $i <= $product['avg_rating'] ? 'bxs-star' : 'bx-star'; ?>"></i>
                                <?php endfor; ?>
                            </div>
                            <a href="product.php?productId=<?php echo htmlspecialchars($product['productId']); ?>">
                                <h4><?php echo htmlspecialchars($product['name']); ?></h4>
                                <p><?php echo htmlspecialchars(substr($product['description'], 0, 50)) . '...'; ?></p>
                                <h4 class="price">
                                    <?php if ($product['discountPrice'] && $product['discountPrice'] < $product['price']): ?>
                                        <span class="original-price">₦<?php echo number_format($product['price'], 2); ?></span>
                                        ₦<?php echo number_format($product['discountPrice'], 2); ?>
                                    <?php else: ?>
                                        ₦<?php echo number_format($product['price'], 2); ?>
                                    <?php endif; ?>
                                </h4>
                            </a>
                        </div>
                        <div class="product-btn">
                            <form action="cart.php" method="POST">
                                <input type="hidden" name="productId" value="<?php echo htmlspecialchars($product['productId']); ?>">
                                <button type="submit" name="add_to_cart" <?php echo $product['stock'] <= 0 ? 'disabled' : ''; ?>>Add to cart</button>
                            </form>
                        </div>
                    </div>
                <?php endforeach; ?>
            </div>
            <?php if (empty($products)): ?>
                <p class="content-text">No products available from this brand.</p>
            <?php endif; ?>
        </div>

        <!-- Brand Reviews Section -->
        <div class="brand-reviews">
            <div class="section-title">
                <h3>Brand Reviews (<?php echo $review_count; ?>)</h3>
            </div>
            <?php if ($user_id && !$user_has_reviewed_brand): ?>
                <div class="review-form">
                    <h4>Submit Your Review</h4>
                    <form id="brand-review-form">
                        <input type="hidden" name="brandId" value="<?php echo $brand_id; ?>">
                        <div class="star-rating">
                            <i class="bx bx-star" data-rating="1"></i>
                            <i class="bx bx-star" data-rating="2"></i>
                            <i class="bx bx-star" data-rating="3"></i>
                            <i class="bx bx-star" data-rating="4"></i>
                            <i class="bx bx-star" data-rating="5"></i>
                            <input type="hidden" name="rating" id="brand-rating-input" value="0">
                        </div>
                        <textarea name="comment" placeholder="Write your review here..." required></textarea>
                        <button type="submit">Submit Review</button>
                    </form>
                </div>
            <?php elseif (!$user_id): ?>
                <p class="content-text">Please <a href="login.php">log in</a> to submit a review.</p>
            <?php else: ?>
                <p class="content-text">You have already reviewed this brand.</p>
            <?php endif; ?>

            <?php if (empty($brand_reviews)): ?>
                <p class="content-text">No reviews yet for this brand.</p>
            <?php else: ?>
                <?php foreach ($brand_reviews as $review): ?>
                    <div class="review-item">
                        <div class="reviewer">
                            <div class="reviewer-img">
                                <img src="<?php echo htmlspecialchars($userImage); ?>" alt="Reviewer Image">
                            </div>
                            <div class="reviewer-info">
                                <h4 class="reviewer-name"><?php echo htmlspecialchars($review['username'] ?: 'Anonymous'); ?></h4>
                                <p class="user-type">Verified user</p>
                            </div>
                        </div>
                        <div class="review-stars-date">
                            <div class="review-stars">
                                <?php for ($i = 1; $i <= 5; $i++): ?>
                                    <i class='bx <?php echo $i <= $review['rating'] ? 'bxs-star active' : 'bx-star'; ?>'></i>
                                <?php endfor; ?>
                            </div>
                            <div class="review-date">
                                <p><?php echo date('F j, Y', strtotime($review['createdAt'])); ?></p>
                            </div>
                        </div>
                        <div class="user-comment">
                            <p><?php echo htmlspecialchars($review['comment']); ?></p>
                        </div>
                    </div>
                <?php endforeach; ?>
            <?php endif; ?>
        </div>
    </div>
    <?php require __DIR__ . '../../components/footer.php'; ?>

    <script>
        document.addEventListener('DOMContentLoaded', function () {
            // Handle bookmark toggle
            document.querySelectorAll('.like-product').forEach(button => {
                button.addEventListener('click', async (e) => {
                    e.preventDefault();

                    // Check if user is logged in
                    const isLoggedIn = <?php echo isset($_SESSION['user_id']) ? 'true' : 'false'; ?>;
                    if (!isLoggedIn) {
                        showAlert('error', 'Error', 'Please log in to bookmark products');
                        return;
                    }

                    const productId = button.getAttribute('data-product-id');
                    const isActive = button.classList.contains('active');
                    const action = isActive ? 'remove' : 'add';

                    try {
                        const response = await fetch('../functions/toggle_bookmark.php', {
                            method: 'POST',
                            headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
                            body: `productId=${productId}&action=${action}`
                        });

                        if (!response.ok) {
                            throw new Error('Network response was not ok');
                        }

                        const result = await response.json();

                        if (result.success) {
                            if (action === 'add') {
                                button.classList.add('active');
                                button.querySelector('i').classList.remove('bx-heart');
                                button.querySelector('i').classList.add('bxs-heart');
                                showAlert('success', 'Success', 'Product added to bookmarks');
                            } else {
                                button.classList.remove('active');
                                button.querySelector('i').classList.remove('bxs-heart');
                                button.querySelector('i').classList.add('bx-heart');
                                showAlert('success', 'Success', 'Product removed from bookmarks');
                            }
                        } else {
                            const errorMessage = result.message === 'Failed to add bookmark' ? 'Failed to add bookmark' :
                                result.message === 'Failed to remove bookmark' ? 'Failed to remove bookmark' :
                                result.message === 'Unauthorized access' ? 'Please log in to bookmark products' :
                                'An unexpected error occurred. Please try again.';
                            showAlert('error', 'Error', errorMessage);
                        }
                    } catch (error) {
                        showAlert('error', 'Error', 'An unexpected error occurred. Please try again.');
                        console.error('Error during bookmark toggle:', error);
                    }
                });
            });

            // Function to show an alert using the centralized alert system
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

            // Sorting and Filtering Products
            const sortSelect = document.querySelector('#sort-products');
            const filterCategory = document.querySelector('#filter-category');
            const filterColor = document.querySelector('#filter-color');
            const filterPriceMin = document.querySelector('#filter-price-min');
            const filterPriceMax = document.querySelector('#filter-price-max');
            const productList = document.querySelector('#product-list');
            const products = Array.from(productList.querySelectorAll('.product'));

            function applyFiltersAndSort() {
                let filteredProducts = [...products];

                // Filter by Category
                const selectedCategory = filterCategory.value;
                if (selectedCategory) {
                    filteredProducts = filteredProducts.filter(product => 
                        product.dataset.category === selectedCategory
                    );
                }

                // Filter by Color
                const selectedColor = filterColor.value;
                if (selectedColor) {
                    filteredProducts = filteredProducts.filter(product => {
                        const colors = JSON.parse(product.dataset.colors);
                        return colors.includes(selectedColor);
                    });
                }

                // Filter by Price Range
                const priceMin = parseFloat(filterPriceMin.value) || 0;
                const priceMax = parseFloat(filterPriceMax.value) || Infinity;
                filteredProducts = filteredProducts.filter(product => {
                    const price = parseFloat(product.dataset.price);
                    return price >= priceMin && price <= priceMax;
                });

                // Sort
                const sortValue = sortSelect.value;
                if (sortValue === 'price-low') {
                    filteredProducts.sort((a, b) => parseFloat(a.dataset.price) - parseFloat(b.dataset.price));
                } else if (sortValue === 'price-high') {
                    filteredProducts.sort((a, b) => parseFloat(b.dataset.price) - parseFloat(a.dataset.price));
                } else if (sortValue === 'rating') {
                    filteredProducts.sort((a, b) => parseFloat(b.dataset.rating) - parseFloat(a.dataset.rating));
                } else if (sortValue === 'newest') {
                    filteredProducts.sort((a, b) => parseFloat(b.dataset.date) - parseFloat(a.dataset.date));
                }

                // Re-append filtered and sorted products
                productList.innerHTML = '';
                if (filteredProducts.length === 0) {
                    productList.innerHTML = '<p class="content-text">No products match your filters.</p>';
                } else {
                    filteredProducts.forEach(product => productList.appendChild(product));
                }
            }

            sortSelect.addEventListener('change', applyFiltersAndSort);
            filterCategory.addEventListener('change', applyFiltersAndSort);
            filterColor.addEventListener('change', applyFiltersAndSort);
            filterPriceMin.addEventListener('input', applyFiltersAndSort);
            filterPriceMax.addEventListener('input', applyFiltersAndSort);

            // Add to Cart Form Submission
            const cartForms = document.querySelectorAll('.product-btn form');
            cartForms.forEach(form => {
                form.addEventListener('submit', async function (e) {
                    e.preventDefault();

                    const formData = new FormData(form);

                    try {
                        const response = await fetch('cart.php', {
                            method: 'POST',
                            body: formData
                        });

                        if (!response.ok) {
                            throw new Error('Network response was not ok');
                        }

                        const result = await response.json();

                        if (result.success) {
                            showAlert('success', 'Success', 'Product added to cart');
                        } else {
                            showAlert('error', 'Error', result.message || 'Failed to add product to cart');
                        }
                    } catch (error) {
                        showAlert('error', 'Error', 'An unexpected error occurred. Please try again.');
                        console.error('Error adding to cart:', error);
                    }
                });
            });

            // Brand Review Form Submission
            const brandReviewForm = document.querySelector('#brand-review-form');
            if (brandReviewForm) {
                const stars = brandReviewForm.querySelectorAll('.star-rating i');
                const ratingInput = brandReviewForm.querySelector('#brand-rating-input');

                stars.forEach(star => {
                    star.addEventListener('click', function () {
                        const rating = parseInt(this.dataset.rating);
                        ratingInput.value = rating;
                        stars.forEach(s => {
                            s.classList.remove('active');
                            s.classList.add('bx-star');
                            s.classList.remove('bxs-star');
                            if (parseInt(s.dataset.rating) <= rating) {
                                s.classList.add('active');
                                s.classList.add('bxs-star');
                                s.classList.remove('bx-star');
                            }
                        });
                    });
                });

                brandReviewForm.addEventListener('submit', async function (e) {
                    e.preventDefault();

                    const formData = new FormData(brandReviewForm);
                    const rating = parseInt(formData.get('rating'));

                    if (rating < 1 || rating > 5) {
                        showAlert('error', 'Error', 'Please select a rating');
                        return;
                    }

                    try {
                        const response = await fetch('../functions/submit_brand_review.php', {
                            method: 'POST',
                            body: formData
                        });

                        if (!response.ok) {
                            throw new Error('Network response was not ok');
                        }

                        const result = await response.json();

                        if (result.success) {
                            showAlert('success', 'Success', 'Review submitted successfully');
                            setTimeout(() => window.location.reload(), 1500);
                        } else {
                            showAlert('error', 'Error', result.message || 'Failed to submit review');
                        }
                    } catch (error) {
                        showAlert('error', 'Error', 'An unexpected error occurred. Please try again.');
                        console.error('Error submitting brand review:', error);
                    }
                });
            }
        });

        // Handle bookmark toggle
        // document.querySelectorAll('.like-product').forEach(button => {
        //     button.addEventListener('click', async (e) => {
        //         e.preventDefault();

        //         // Check if user is logged in
        //         const isLoggedIn = <?php echo isset($_SESSION['user_id']) ? 'true' : 'false'; ?>;
        //         if (!isLoggedIn) {
        //             showAlert('error', 'Error', 'Please log in to bookmark products');
        //             return;
        //         }

        //         const productId = button.closest('.product').querySelector('input[name="productId"]').value;
        //         const isActive = button.classList.contains('active');
        //         const action = isActive ? 'remove' : 'add';

        //         try {
        //             const response = await fetch('../functions/toggle_bookmark.php', {
        //                 method: 'POST',
        //                 headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
        //                 body: `productId=${productId}&action=${action}`
        //             });

        //             if (!response.ok) {
        //                 throw new Error('Network response was not ok');
        //             }

        //             const result = await response.json();

        //             if (result.success) {
        //                 if (action === 'add') {
        //                     button.classList.add('active');
        //                     button.querySelector('i').classList.remove('bx-heart');
        //                     button.querySelector('i').classList.add('bxs-heart');
        //                     showAlert('success', 'Success', 'Product added to bookmarks');
        //                 } else {
        //                     button.classList.remove('active');
        //                     button.querySelector('i').classList.remove('bxs-heart');
        //                     button.querySelector('i').classList.add('bx-heart');
        //                     showAlert('success', 'Success', 'Product removed from bookmarks');
        //                 }
        //             } else {
        //                 const errorMessage = result.message === 'Failed to add bookmark' ? 'Failed to add bookmark' :
        //                     result.message === 'Failed to remove bookmark' ? 'Failed to remove bookmark' :
        //                     result.message === 'Unauthorized access' ? 'Please log in to bookmark products' :
        //                     'An unexpected error occurred. Please try again.';
        //                 showAlert('error', 'Error', errorMessage);
        //             }
        //         } catch (error) {
        //             showAlert('error', 'Error', 'An unexpected error occurred. Please try again.');
        //             console.error('Error during bookmark toggle:', error);
        //         }
        //     });
        // });
    </script>
</body>
</html>