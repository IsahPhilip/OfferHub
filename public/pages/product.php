<?php
session_start();
require __DIR__ . '../../../config/config.php';
require_once __DIR__ . '/../../functions/activity_logger.php';

// Log product view and traffic source
$user_id = isset($_SESSION['user_id']) ? (int)$_SESSION['user_id'] : null;
$product_id = isset($_GET['productId']) ? (int)$_GET['productId'] : 0;
if ($product_id > 0) {
    // Log product view in conversion_funnel
    logActivity($conn, 'conversion_funnel', ['stage' => 'product_views'], $user_id);
    
    // Log traffic source
    $source = $_SERVER['HTTP_REFERER'] ?? 'Direct';
    $source = parse_url($source, PHP_URL_HOST) ?? 'Direct';
    logActivity($conn, 'traffic_logs', ['source' => $source]);
}

// Initialize variables
$product = null;
$images = [];
$main_image = '';
$thumbnails = [];
$breadcrumb = ['Home' => '../../index.php'];
$categories = [];
$avg_rating = 0;
$review_count = 0;
$reviews = [];
$related_products = [];
$user_id = isset($_SESSION['user_id']) ? (int)$_SESSION['user_id'] : 0;
$user_has_reviewed = false;

// Validate productId
$product_id = isset($_GET['productId']) ? (int)$_GET['productId'] : 0;
if ($product_id <= 0) {
    header("Location: ../../index.php");
    exit;
}

// Fetch categories
$cat_query = "SELECT categoryId, parentId, categoryName FROM categories";
$cat_result = mysqli_query($conn, $cat_query);
if ($cat_result) {
    while ($row = mysqli_fetch_assoc($cat_result)) {
        $categories[$row['categoryId']] = [
            'name' => $row['categoryName'],
            'parentId' => $row['parentId']
        ];
    }
}

// Fetch product with brand information
$query = "SELECT p.productId, p.name, p.description, p.price, p.discountPrice, p.stock, p.dealEndDate, p.categoryId, p.brandId, p.colors, p.sizes, p.features, c.categoryName as categoryName, b.name as brandName, b.logoURL as brandLogo
          FROM products p 
          LEFT JOIN categories c ON p.categoryId = c.categoryId 
          LEFT JOIN brands b ON p.brandId = b.brandId 
          WHERE p.productId = ?";
$stmt = mysqli_prepare($conn, $query);
if ($stmt) {
    mysqli_stmt_bind_param($stmt, "i", $product_id);
    mysqli_stmt_execute($stmt);
    $result = mysqli_stmt_get_result($stmt);
    if ($result && $product = mysqli_fetch_assoc($result)) {
        // Build breadcrumb
        $current_id = $product['categoryId'];
        $bc_items = [[$product['name'], null]];
        while ($current_id && isset($categories[$current_id])) {
            $cat_name = $categories[$current_id]['name'];
            $bc_items[] = [$cat_name, "shop.php?category=" . urlencode($cat_name)];
            $current_id = $categories[$current_id]['parentId'];
        }
        foreach (array_reverse($bc_items) as $item) {
            $breadcrumb[$item[0]] = $item[1];
        }
        // Parse colors, sizes, and features
        $product['colors'] = !empty($product['colors']) ? array_map('trim', explode(',', $product['colors'])) : [];
        $product['sizes'] = !empty($product['sizes']) ? array_map('trim', explode(',', $product['sizes'])) : [];
        $product['features'] = !empty($product['features']) ? array_map('trim', explode(',', $product['features'])) : [];
    } else {
        header("Location: ../../index.php");
        exit;
    }
    mysqli_stmt_close($stmt);
} else {
    die("Query failed: " . mysqli_error($conn));
}

// Fetch images
$image_query = "SELECT imageURL, isMain FROM product_images WHERE productId = ? ORDER BY isMain DESC";
$image_stmt = mysqli_prepare($conn, $image_query);
if ($image_stmt) {
    mysqli_stmt_bind_param($image_stmt, "i", $product_id);
    mysqli_stmt_execute($image_stmt);
    $image_result = mysqli_stmt_get_result($image_stmt);
    while ($image = mysqli_fetch_assoc($image_result)) {
        $images[] = $image;
        if ($image['isMain']) {
            $main_image = $image['imageURL'];
        } else {
            $thumbnails[] = $image['imageURL'];
        }
    }
    if ($main_image && !in_array($main_image, array_column($images, 'imageURL'))) {
        array_unshift($thumbnails, $main_image);
    }
    mysqli_stmt_close($image_stmt);
}

// Fetch reviews with usernames
$review_query = "SELECT r.rating, r.comment, r.createdAt, u.username 
                 FROM reviews r 
                 LEFT JOIN users u ON r.userId = u.userId 
                 WHERE r.productId = ? 
                 ORDER BY r.createdAt DESC";
$review_stmt = mysqli_prepare($conn, $review_query);
if ($review_stmt) {
    mysqli_stmt_bind_param($review_stmt, "i", $product_id);
    mysqli_stmt_execute($review_stmt);
    $review_result = mysqli_stmt_get_result($review_stmt);
    $ratings = [];
    while ($review = mysqli_fetch_assoc($review_result)) {
        $reviews[] = $review;
        $ratings[] = $review['rating'];
    }
    $review_count = count($ratings);
    $avg_rating = $review_count > 0 ? round(array_sum($ratings) / $review_count) : 0;
    mysqli_stmt_close($review_stmt);
}

// Check if the user has already reviewed this product
if ($user_id) {
    $check_review_query = "SELECT 1 FROM reviews WHERE userId = ? AND productId = ?";
    $check_review_stmt = mysqli_prepare($conn, $check_review_query);
    mysqli_stmt_bind_param($check_review_stmt, "ii", $user_id, $product_id);
    mysqli_stmt_execute($check_review_stmt);
    $check_review_result = mysqli_stmt_get_result($check_review_stmt);
    $user_has_reviewed = mysqli_num_rows($check_review_result) > 0;
    mysqli_stmt_close($check_review_stmt);
}

// Check if product is bookmarked
$is_bookmarked = false;
if ($user_id) {
    $bookmark_query = "SELECT 1 FROM bookmarks WHERE userId = ? AND productId = ?";
    $stmt = mysqli_prepare($conn, $bookmark_query);
    mysqli_stmt_bind_param($stmt, "ii", $user_id, $product_id);
    mysqli_stmt_execute($stmt);
    $bookmark_result = mysqli_stmt_get_result($stmt);
    $is_bookmarked = mysqli_num_rows($bookmark_result) > 0;
    mysqli_stmt_close($stmt);
}

// Fetch related products
$related_query = "SELECT p.productId, p.name, p.description, p.price, p.discountPrice, pi.imageURL, p.stock 
                  FROM products p 
                  LEFT JOIN product_images pi ON p.productId = pi.productId AND pi.isMain = TRUE 
                  WHERE p.categoryId IN (
                      SELECT categoryId FROM categories 
                      WHERE categoryId = ? OR parentId = (
                          SELECT parentId FROM categories WHERE categoryId = ?
                      )
                  ) AND p.productId != ? 
                  ORDER BY p.createdAt DESC LIMIT 4";
$related_stmt = mysqli_prepare($conn, $related_query);
if ($related_stmt) {
    mysqli_stmt_bind_param($related_stmt, "iii", $product['categoryId'], $product['categoryId'], $product_id);
    mysqli_stmt_execute($related_stmt);
    $related_result = mysqli_stmt_get_result($related_stmt);
    while ($row = mysqli_fetch_assoc($related_result)) {
        $rel_id = $row['productId'];
        $rating_query = "SELECT AVG(rating) as avg_rating FROM reviews WHERE productId = ?";
        $rating_stmt = mysqli_prepare($conn, $rating_query);
        mysqli_stmt_bind_param($rating_stmt, "i", $rel_id);
        mysqli_stmt_execute($rating_stmt);
        $rating_result = mysqli_stmt_get_result($rating_stmt);
        $row['avg_rating'] = 0;
        if ($rating_result && $rating_row = mysqli_fetch_assoc($rating_result)) {
            $row['avg_rating'] = round($rating_row['avg_rating']);
        }
        mysqli_stmt_close($rating_stmt);
        $related_products[] = $row;
    }
    mysqli_stmt_close($related_stmt);
}

// Log recently viewed products
if (isset($_SESSION['user_id']) && isset($_GET['productId'])) {
    $user_id = $_SESSION['user_id'];
    $product_id = $_GET['productId'];
    $view_query = "INSERT INTO recently_viewed (userId, productId) VALUES (?, ?) ON DUPLICATE KEY UPDATE viewedAt = NOW()";
    $stmt = mysqli_prepare($conn, $view_query);
    mysqli_stmt_bind_param($stmt, "ii", $user_id, $product_id);
    mysqli_stmt_execute($stmt);
    mysqli_stmt_close($stmt);

    // Increment views in products table
    $update_views_query = "UPDATE products SET views = views + 1 WHERE productId = ?";
    $stmt = mysqli_prepare($conn, $update_views_query);
    mysqli_stmt_bind_param($stmt, "i", $product_id);
    mysqli_stmt_execute($stmt);
    mysqli_stmt_close($stmt);
}

// Static delivery estimate
$delivery_start = date('F j, Y', strtotime('+5 days'));
$delivery_end = date('F j, Y', strtotime('+10 days'));

// Fetch store information
$store_query = "SELECT * FROM brands WHERE brandId = ?";
$store_stmt = mysqli_prepare($conn, $store_query);
mysqli_stmt_bind_param($store_stmt, "i", $product['brandId']);
mysqli_stmt_execute($store_stmt);
$store_result = mysqli_stmt_get_result($store_stmt);
$store = mysqli_fetch_assoc($store_result);
mysqli_stmt_close($store_stmt);

// Fetch FAQs
$faq_query = "SELECT question, answer FROM faqs WHERE productId = ?";
$faq_stmt = mysqli_prepare($conn, $faq_query);
mysqli_stmt_bind_param($faq_stmt, "i", $product_id);
mysqli_stmt_execute($faq_stmt);
$faq_result = mysqli_stmt_get_result($faq_stmt);
$faqs = mysqli_fetch_all($faq_result, MYSQLI_ASSOC);
mysqli_stmt_close($faq_stmt);
?>

<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?php echo htmlspecialchars($product['name']); ?> - OfferHub</title>
    <link rel="stylesheet" href="../../public/assets/css/style.css">
    <link rel="stylesheet" href="../../public/assets/css/product.css">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.0.0/css/all.min.css">
    <link href='https://unpkg.com/boxicons@2.1.4/css/boxicons.min.css' rel='stylesheet'>
</head>
<body>
    <?php require __DIR__ . '../../components/header.php'; ?>
    <?php require_once __DIR__ . '/../../functions/alert.php'; ?>

    <script>
        window.alertData = <?php
            $alerts = isset($_SESSION['alerts']) ? $_SESSION['alerts'] : [];
            echo json_encode($alerts);
            unset($_SESSION['alerts']);
        ?>;
    </script>
    <script src="../../public/assets/js/alert.js"></script>

    <div class="container">
        <div class="container-header">
            <div class="breadcrumb">
                <?php
                $last_key = array_key_last($breadcrumb);
                foreach ($breadcrumb as $name => $link):
                    if ($name === $last_key):
                ?>
                        <span><?php echo htmlspecialchars($name); ?></span>
                    <?php else: ?>
                        <a href="<?php echo htmlspecialchars($link); ?>"><?php echo htmlspecialchars($name); ?></a> >
                    <?php endif; ?>
                <?php endforeach; ?>
            </div>
        </div>
        <div class="product-container">
            <div class="product-image">
                <div class="main-image">
                    <img src="<?php echo htmlspecialchars($main_image ? '../../' . $main_image : '../../public/assets/images/default-product.png'); ?>" alt="<?php echo htmlspecialchars($product['name']); ?>">
                    <?php if (count($thumbnails) > 0): ?>
                        <button class="prev"><i class='bx bx-left-arrow-alt'></i></button>
                        <button class="next"><i class='bx bx-right-arrow-alt'></i></button>
                    <?php endif; ?>
                </div>
                <div class="product-thumbnails">
                    <?php foreach ($thumbnails as $index => $thumb): ?>
                        <img src="<?php echo htmlspecialchars('../../' . $thumb); ?>" class="<?php echo $index === 0 ? 'active' : ''; ?>">
                    <?php endforeach; ?>
                </div>
            </div>

            <div class="product-details">
                <div class="product-header">
                    <div class="header-info">
                        <div class="header-text">
                            <h1><?php echo htmlspecialchars($product['name']); ?></h1>
                            <span class="brand">
                                <strong>Brand:</strong>
                                <a href="store.php?brandId=<?php echo htmlspecialchars($product['brandId']); ?>" class="brand-link">
                                    <strong class="brand-name"><?php echo htmlspecialchars($product['brandName'] ?: 'Unknown Brand'); ?></strong>
                                    <img src="<?php echo htmlspecialchars($product['brandLogo'] ? '../../' . $product['brandLogo'] : '../../public/assets/images/brands/default.png'); ?>" alt="Brand logo" class="brand-img">
                                </a>
                            </span>
                        </div>
                        <button type="button" class="bookmark-button <?php echo $is_bookmarked ? 'active' : ''; ?>" id="bookmark-btn" data-product-id="<?php echo htmlspecialchars($product['productId']); ?>">
                            <i class="bx <?php echo $is_bookmarked ? 'bxs-heart' : 'bx-heart'; ?>"></i>
                        </button>
                    </div>
                    <div class="price-info">
                        <h2 class="price">₦<?php echo number_format($product['price'], 2); ?></h2>
                        <?php if ($product['discountPrice'] && $product['discountPrice'] < $product['price']): ?>
                            <p class="discount-price">₦<?php echo number_format($product['discountPrice'], 2); ?></p>
                        <?php endif; ?>
                    </div>
                    <div class="star-review">
                        <div class="stars">
                            <?php for ($i = 1; $i <= 5; $i++): ?>
                                <i class='bx <?php echo $i <= $avg_rating ? 'bxs-star active' : 'bx-star'; ?>'></i>
                            <?php endfor; ?>
                        </div>
                        <div class="review">
                            <?php echo $avg_rating; ?>/5 based on <?php echo $review_count; ?> reviews
                        </div>
                    </div>
                </div>
                <div class="options">
                    <div class="size">
                        <label>Size:</label>
                        <div class="size-buttons">
                            <?php if (!empty($product['sizes'])): ?>
                                <?php foreach ($product['sizes'] as $index => $size): ?>
                                    <button class="<?php echo $index === 0 ? 'active' : ''; ?>"><?php echo htmlspecialchars($size); ?></button>
                                <?php endforeach; ?>
                            <?php else: ?>
                                <p>No sizes available.</p>
                            <?php endif; ?>
                        </div>
                    </div>
                    <div class="color">
                        <label>Color:</label>
                        <div class="colors">
                            <?php if (!empty($product['colors'])): ?>
                                <?php foreach ($product['colors'] as $index => $color): ?>
                                    <span class="color-option <?php echo $index === 0 ? 'active' : ''; ?>" style="background-color: <?php echo htmlspecialchars($color); ?>;"></span>
                                <?php endforeach; ?>
                            <?php else: ?>
                                <p>No colors available.</p>
                            <?php endif; ?>
                        </div>
                    </div>
                </div>
                <div class="add-quantity">
                    <div class="quantity">
                        <label>Quantity:</label>
                        <div class="quantity-cal">
                            <button class="quantity-button decrease">-</button>
                            <input type="number" name="quantity" value="1" min="1" max="<?php echo $product['stock']; ?>" readonly>
                            <button class="quantity-button increase">+</button>
                        </div>
                    </div>
                    <button id="add-to-cart-btn" class="add-to-cart" data-product-id="<?php echo $product['productId']; ?>" 
                            data-size="<?php echo !empty($product['sizes']) ? htmlspecialchars($product['sizes'][0]) : ''; ?>" 
                            data-color="<?php echo !empty($product['colors']) ? htmlspecialchars($product['colors'][0]) : ''; ?>" 
                            <?php echo $product['stock'] <= 0 ? 'disabled' : ''; ?>>Add to cart</button>
                </div>
                <button id="buy-now-btn" class="buy-now" data-product-id="<?php echo $product['productId']; ?>" 
                        data-size="<?php echo !empty($product['sizes']) ? htmlspecialchars($product['sizes'][0]) : ''; ?>" 
                        data-color="<?php echo !empty($product['colors']) ? htmlspecialchars($product['colors'][0]) : ''; ?>">Buy Now</button>
                <p class="delivery"><i class="fa fa-shipping-fast"></i> <span>Estimated Delivery:</span><span><?php echo "$delivery_start - $delivery_end"; ?></span></p>
            </div>
        </div>

        <div class="tabs">
            <div class="tabs-buttons">
                <button class="tab active">Description</button>
                <button class="tab">About Store</button>
                <button class="tab">Reviews (<?php echo $review_count; ?>)</button>
                <button class="tab">FAQs</button>
            </div>
            <div class="tab-content">
                <div class="description-content active">
                    <p class="description"><?php echo htmlspecialchars($product['description']); ?></p>
                    <ul class="features">
                        <h2>Features</h2>
                        <?php if (!empty($product['features'])): ?>
                            <?php foreach ($product['features'] as $feature): ?>
                                <li><?php echo htmlspecialchars(trim($feature)); ?></li>
                            <?php endforeach; ?>
                        <?php else: ?>
                            <p class="content-text">No features available for this product.</p>
                        <?php endif; ?>
                    </ul>
                </div>
                <div class="about-content">
                    <div class="about-store">
                        <div class="store-info">
                            <img src="<?php echo htmlspecialchars($product['brandLogo'] ? '../../' . $product['brandLogo'] : '../../public/assets/images/brands/default.png'); ?>" alt="Store Logo" class="store-logo">
                            <h3><?php echo htmlspecialchars($product['brandName'] ?: 'Unknown Store'); ?></h3>
                        </div>
                        <p class="store-description">
                            <?php echo htmlspecialchars($store['description'] ?: 'No description available for this store.'); ?>
                        </p>
                        <p><strong>Email:</strong> <?php echo htmlspecialchars($store['email'] ?: 'Not available'); ?></p>
                        <p><strong>Phone:</strong> <?php echo htmlspecialchars($store['phone'] ?: 'Not available'); ?></p>
                        <p><strong>Address:</strong> <?php echo htmlspecialchars($store['address'] ?: 'Not available'); ?></p>
                        <div class="social-links">
                            <a href="<?php echo htmlspecialchars($store['facebookURL']); ?>" target="_blank">Facebook</a>
                            <a href="<?php echo htmlspecialchars($store['instagramURL']); ?>" target="_blank">Instagram</a>
                            <a href="<?php echo htmlspecialchars($store['twitterURL']); ?>" target="_blank">Twitter</a>
                        </div>
                        <h3>Store Policies</h3>
                        <ul>
                            <li><strong>Return Policy:</strong><br><br> <?php echo htmlspecialchars($store['returnPolicy'] ?: 'No return policy available.'); ?></li>
                            <li><strong>Shipping Policy:</strong><br><br> <?php echo htmlspecialchars($store['shippingPolicy'] ?: 'No shipping policy available.'); ?></li>
                        </ul>
                    </div>
                </div>
                <div class="reviews-content">
                    <?php if ($user_id && !$user_has_reviewed): ?>
                        <div class="review-form">
                            <h4>Submit Your Review</h4>
                            <form id="review-form">
                                <input type="hidden" name="productId" value="<?php echo $product['productId']; ?>">
                                <div class="star-rating">
                                    <i class="bx bxs-star" data-rating="1"></i>
                                    <i class="bx bxs-star" data-rating="2"></i>
                                    <i class="bx bxs-star" data-rating="3"></i>
                                    <i class="bx bxs-star" data-rating="4"></i>
                                    <i class="bx bxs-star" data-rating="5"></i>
                                    <input type="hidden" name="rating" id="rating-input" value="0">
                                </div>
                                <textarea name="comment" placeholder="Write your review here..." required></textarea>
                                <button type="submit">Submit Review</button>
                            </form>
                        </div>
                    <?php elseif (!$user_id): ?>
                        <p class="content-text">Please <a href="login.php">log in</a> to submit a review.</p>
                    <?php else: ?>
                        <p class="content-text">You have already reviewed this product.</p>
                    <?php endif; ?>

                    <?php if (empty($reviews)): ?>
                        <p class="content-text">No reviews yet.</p>
                    <?php else: ?>
                        <?php foreach ($reviews as $review): ?>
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
                <div class="faqs-content">
                    <?php if (!empty($faqs)): ?>
                        <?php foreach ($faqs as $faq): ?>
                            <div class="faq-item">
                                <h4><?php echo htmlspecialchars($faq['question']); ?></h4>
                                <p><?php echo htmlspecialchars($faq['answer']); ?></p>
                            </div>
                        <?php endforeach; ?>
                    <?php else: ?>
                        <p class="content-text">No FAQs available for this product yet.</p>
                    <?php endif; ?>
                </div>
            </div>
        </div>

        <div class="related-products">
            <div class="section-title">
                <h3>Related Products</h3>
                <?php if (!empty($related_products)): ?>
                    <div class="nav-product">
                        <button class="prev"><i class='bx bx-left-arrow-alt'></i></button>
                        <button class="next"><i class='bx bx-right-arrow-alt'></i></button>
                    </div>
                <?php endif; ?>
            </div>
            <div class="product-list">
                <?php foreach ($related_products as $rel_product): ?>
                    <div class="product">
                        <div class="product-img">
                            <button type="button" class="bookmark-product <?php echo in_array($rel_product['productId'], $bookmarked_product_ids ?? []) ? 'active' : ''; ?>" data-product-id="<?php echo htmlspecialchars($rel_product['productId']); ?>">
                                <i class="bx <?php echo in_array($rel_product['productId'], $bookmarked_product_ids ?? []) ? 'bxs-heart' : 'bx-heart'; ?>"></i>
                            </button>
                            <a href="product.php?productId=<?php echo htmlspecialchars($rel_product['productId']); ?>">
                                <div class="image-prod">
                                    <img src="<?php echo htmlspecialchars($rel_product['imageURL'] ? '../../' . $rel_product['imageURL'] : '../../public/assets/images/default.png'); ?>" alt="<?php echo htmlspecialchars($rel_product['name']); ?>">
                                </div>
                            </a>
                        </div>
                        <div class="product-text">
                            <div class="star-review">
                                <?php
                                $rating = round($rel_product['avg_rating'] ?? 0);
                                for ($i = 1; $i <= 5; $i++): ?>
                                    <i class="bx <?php echo $i <= $rating ? 'bxs-star active' : 'bx-star'; ?>"></i>
                                <?php endfor; ?>
                            </div>
                            <h4><?php echo htmlspecialchars($rel_product['name']); ?></h4>
                            <p><?php echo htmlspecialchars($rel_product['description']); ?></p>
                            <h4 class="price">
                                <?php if (!empty($rel_product['discountPrice']) && $rel_product['discountPrice'] < $rel_product['price']): ?>
                                    ₦<?php echo number_format($rel_product['discountPrice'], 2); ?>
                                    <span class="original-price">₦<?php echo number_format($rel_product['price'], 2); ?></span>
                                <?php else: ?>
                                    ₦<?php echo number_format($rel_product['price'], 2); ?>
                                <?php endif; ?>
                            </h4>
                        </div>
                        <div class="product-btn">
                            <button class="add-to-cart-btn" data-product-id="<?php echo htmlspecialchars($rel_product['productId']); ?>" <?php echo $rel_product['stock'] <= 0 ? 'disabled' : ''; ?>>Add to Cart</button>
                        </div>
                    </div>
                <?php endforeach; ?>
            </div>
        </div>
    </div>
    <?php require __DIR__ . '../../components/footer.php'; ?>

<script>
    document.addEventListener('DOMContentLoaded', function () {
        // Image Slider
        const mainImage = document.querySelector('.main-image img');
        const thumbnails = document.querySelectorAll('.product-thumbnails img');
        const prevButton = document.querySelector('.main-image .prev');
        const nextButton = document.querySelector('.main-image .next');
        let currentImageIndex = 0;

        function updateMainImage(index) {
            mainImage.src = thumbnails[index].src;
            thumbnails.forEach((thumbnail, i) => {
                thumbnail.classList.toggle('active', i === index);
            });
            currentImageIndex = index;
        }

        if (prevButton && nextButton) {
            prevButton.addEventListener('click', function () {
                currentImageIndex = (currentImageIndex - 1 + thumbnails.length) % thumbnails.length;
                updateMainImage(currentImageIndex);
            });
            nextButton.addEventListener('click', function () {
                currentImageIndex = (currentImageIndex + 1) % thumbnails.length;
                updateMainImage(currentImageIndex);
            });
        }

        thumbnails.forEach((thumbnail, index) => {
            thumbnail.addEventListener('click', function () {
                updateMainImage(index);
            });
        });

        // Tab Navigation
        const tabs = document.querySelectorAll('.tabs-buttons .tab');
        const tabContents = document.querySelectorAll('.tab-content > div');

        tabs.forEach((tab, index) => {
            tab.addEventListener('click', function() {
                tabs.forEach(t => t.classList.remove('active'));
                tabContents.forEach(content => content.style.display = 'none');
                this.classList.add('active');
                tabContents[index].style.display = 'block';
            });
        });

        // Quantity Increment/Decrement
        const quantityInput = document.querySelector('.quantity-cal input');
        const increaseButton = document.querySelector('.quantity-button.increase');
        const decreaseButton = document.querySelector('.quantity-button.decrease');

        if (increaseButton && decreaseButton) {
            increaseButton.addEventListener('click', function () {
                const currentValue = parseInt(quantityInput.value, 10) || 1;
                const maxValue = parseInt(quantityInput.max, 10) || Infinity;
                quantityInput.value = Math.min(currentValue + 1, maxValue);
            });
            decreaseButton.addEventListener('click', function () {
                const currentValue = parseInt(quantityInput.value, 10) || 1;
                quantityInput.value = Math.max(1, currentValue - 1);
            });
        }

        // Size and Color Selection
        const sizeButtons = document.querySelectorAll('.size-buttons button');
        const colorOptions = document.querySelectorAll('.colors .color-option');
        const addToCartButton = document.querySelector('#add-to-cart-btn');
        const buyNowButton = document.querySelector('#buy-now-btn');

        sizeButtons.forEach(button => {
            button.addEventListener('click', function () {
                sizeButtons.forEach(btn => btn.classList.remove('active'));
                button.classList.add('active');
                addToCartButton.dataset.size = button.textContent;
                buyNowButton.dataset.size = button.textContent;
            });
        });

        colorOptions.forEach(option => {
            option.addEventListener('click', function () {
                colorOptions.forEach(opt => opt.classList.remove('active'));
                option.classList.add('active');
                const color = option.style.backgroundColor;
                const hexColor = rgbToHex(color) || color;
                addToCartButton.dataset.color = hexColor;
                buyNowButton.dataset.color = hexColor;
            });
        });

        function rgbToHex(rgb) {
            if (!rgb || rgb.startsWith('#')) return rgb;
            const rgbMatch = rgb.match(/\d+/g);
            if (rgbMatch) {
                const [r, g, b] = rgbMatch;
                return '#' + [r, g, b].map(x => {
                    const hex = parseInt(x).toString(16);
                    return hex.length === 1 ? '0' + hex : hex;
                }).join('');
            }
            return rgb;
        }

        // Add to Cart (Main Product and Related Products)
        const addToCartButtons = document.querySelectorAll('#add-to-cart-btn, .add-to-cart-btn');
        addToCartButtons.forEach(button => {
            button.addEventListener('click', async function () {
                const isLoggedIn = <?php echo isset($_SESSION['user_id']) ? 'true' : 'false'; ?>;
                if (!isLoggedIn) {
                    showAlert('error', 'Error', 'Please log in to add items to your cart');
                    setTimeout(() => {
                        window.location.href = 'public/login.php';
                    }, 2000);
                    return;
                }

                const productId = button.dataset.productId;
                const quantity = button.id === 'add-to-cart-btn' ? parseInt(quantityInput.value) : 1;
                const size = button.dataset.size || '';
                const color = button.dataset.color || '';

                if (!productId) {
                    showAlert('error', 'Error', 'Invalid product ID');
                    return;
                }

                button.disabled = true;
                const originalText = button.textContent;
                button.textContent = 'Adding...';

                try {
                    const response = await fetch('../functions/add_to_cart.php', {
                        method: 'POST',
                        headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
                        body: `productId=${encodeURIComponent(productId)}&quantity=${encodeURIComponent(quantity)}&size=${encodeURIComponent(size)}&color=${encodeURIComponent(color)}`
                    });

                    if (!response.ok) {
                        throw new Error(`HTTP error! Status: ${response.status}`);
                    }

                    const result = await response.json();

                    if (result.success) {
                        showAlert('success', 'Success', result.message);
                    } else {
                        showAlert('error', 'Error', result.message || 'Failed to add product to cart');
                    }
                } catch (error) {
                    showAlert('error', 'Error', 'An unexpected error occurred. Please try again.');
                    console.error('Error adding to cart:', error);
                } finally {
                    button.disabled = false;
                    button.textContent = originalText;
                }
            });
        });

        // Buy Now Button
        if (buyNowButton) {
            buyNowButton.addEventListener('click', async function () {
                const productId = buyNowButton.dataset.productId;
                const quantity = parseInt(quantityInput.value);
                const size = buyNowButton.dataset.size || '';
                const color = buyNowButton.dataset.color || '';

                buyNowButton.disabled = true;
                const originalText = buyNowButton.textContent;
                buyNowButton.textContent = 'Processing...';

                try {
                    // Send product details to checkout.php directly
                    const url = `checkout.php?buy_now=1&productId=${encodeURIComponent(productId)}&quantity=${encodeURIComponent(quantity)}&size=${encodeURIComponent(size)}&color=${encodeURIComponent(color)}`;
                    window.location.href = url;
                } catch (error) {
                    showAlert('error', 'Error', 'An unexpected error occurred. Please try again.');
                    console.error('Buy now error:', error);
                } finally {
                    buyNowButton.disabled = false;
                    buyNowButton.textContent = originalText;
                }
            });
        }

        // Review Form Submission
        const reviewForm = document.querySelector('#review-form');
        if (reviewForm) {
            // Star Rating Selection
            const stars = reviewForm.querySelectorAll('.star-rating i');
            const ratingInput = reviewForm.querySelector('#rating-input');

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

            // Form Submission
            reviewForm.addEventListener('submit', async function (e) {
                e.preventDefault();

                const formData = new FormData(reviewForm);
                const rating = parseInt(formData.get('rating'));

                if (rating < 1 || rating > 5) {
                    showAlert('error', 'Error', 'Please select a rating');
                    return;
                }

                try {
                    const response = await fetch('../functions/submit_product_review.php', {
                        method: 'POST',
                        body: formData
                    });

                    if (!response.ok) {
                        throw new Error(`HTTP error! Status: ${response.status}`);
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
                    console.error('Review submission error:', error);
                }
            });
        }
    });
</script>
</body>
</html>