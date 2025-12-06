<?php
// Set timezone for consistency
date_default_timezone_set('Africa/Lagos');

// Start session with security
session_start();
session_regenerate_id(true);

require __DIR__ . '/config/config.php';

if (!$conn) {
    error_log("Database connection failed: " . mysqli_connect_error());
    die("Sorry, we're experiencing technical difficulties. Please try again later.");
}

$userImage = "/public/assets/images/default-user.png";
$unreadCount = 0;
$bookmarked_products = [];
$cartCount = 0;

// Fetch user details if logged in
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

    // Fetch bookmarked products
    $query = "SELECT productId FROM bookmarks WHERE userId = ?";
    $stmt = mysqli_prepare($conn, $query);
    if ($stmt) {
        mysqli_stmt_bind_param($stmt, "i", $user_id);
        mysqli_stmt_execute($stmt);
        $result = mysqli_stmt_get_result($stmt);
        while ($row = mysqli_fetch_assoc($result)) {
            $bookmarked_products[] = $row['productId'];
        }
        mysqli_stmt_close($stmt);
    } else {
        error_log("Failed to prepare bookmark query: " . mysqli_error($conn));
    }
}

// Cache categories to reduce database queries
$cache_file = __DIR__ . '/cache/categories.json';
$cache_duration = 3600; // 1 hour
$categories = [];

if (file_exists($cache_file) && (time() - filemtime($cache_file)) < $cache_duration) {
    $categories = json_decode(file_get_contents($cache_file), true);
} else {
    $query = "SELECT categoryId, categoryName FROM categories ORDER BY categoryName ASC";
    $result = mysqli_query($conn, $query);
    if ($result) {
        while ($row = mysqli_fetch_assoc($result)) {
            $categories[] = $row;
        }
        file_put_contents($cache_file, json_encode($categories));
    } else {
        error_log("Failed to fetch categories: " . mysqli_error($conn));
    }
}

// Helper function to get category ID by name
function getCategoryIdByName($conn, $categoryName) {
    $query = "SELECT categoryId FROM categories WHERE categoryName = ?";
    $stmt = mysqli_prepare($conn, $query);
    if ($stmt) {
        mysqli_stmt_bind_param($stmt, "s", $categoryName);
        mysqli_stmt_execute($stmt);
        $result = mysqli_stmt_get_result($stmt);
        if ($row = mysqli_fetch_assoc($result)) {
            mysqli_stmt_close($stmt);
            return $row['categoryId'];
        }
        mysqli_stmt_close($stmt);
    }
    return null;
}

// Fetch featured products
$query = "SELECT p.productId, p.name, p.description, p.price, p.stock, pi.imageURL 
          FROM products p 
          LEFT JOIN product_images pi ON p.productId = pi.productId AND pi.isMain = TRUE 
          WHERE p.isFeatured = 1 
          LIMIT 4";
$result = mysqli_query($conn, $query);

$featured_products = [];
if ($result) {
    while ($row = mysqli_fetch_assoc($result)) {
        // Fetch average rating for each product
        $product_id = $row['productId'];
        $rating_query = "SELECT AVG(rating) as avg_rating FROM reviews WHERE productId = ?";
        $stmt = mysqli_prepare($conn, $rating_query);
        mysqli_stmt_bind_param($stmt, "i", $product_id);
        mysqli_stmt_execute($stmt);
        $rating_result = mysqli_stmt_get_result($stmt);
        $avg_rating = 0;
        if ($rating_result && $rating_row = mysqli_fetch_assoc($rating_result)) {
            $avg_rating = round($rating_row['avg_rating']);
        }
        mysqli_stmt_close($stmt);
        $row['avg_rating'] = $avg_rating;
        $featured_products[] = $row;
    }
}

// Fetch products with a discount price and deal end date
$query = "SELECT p.productId, p.name, p.description, p.price, p.discountPrice, p.dealEndDate, p.stock, pi.imageURL 
          FROM products p 
          LEFT JOIN product_images pi ON p.productId = pi.productId AND pi.isMain = TRUE 
          WHERE p.discountPrice IS NOT NULL 
          AND p.discountPrice < p.price 
          AND p.dealEndDate IS NOT NULL 
          AND p.dealEndDate > NOW() 
          LIMIT 4";
$result = mysqli_query($conn, $query);
$deal_products = [];
$deal_end_date = null;
if (!empty($deal_products) && isset($deal_products[0]['dealEndDate']) && $deal_products[0]['dealEndDate']) {
    $deal_end_date = $deal_products[0]['dealEndDate'];
}

if ($result) {
    while ($row = mysqli_fetch_assoc($result)) {
        // Fetch average rating for each product
        $product_id = $row['productId'];
        $rating_query = "SELECT AVG(rating) as avg_rating FROM reviews WHERE productId = ?";
        $stmt = mysqli_prepare($conn, $rating_query);
        mysqli_stmt_bind_param($stmt, "i", $product_id);
        mysqli_stmt_execute($stmt);
        $rating_result = mysqli_stmt_get_result($stmt);
        $avg_rating = 0;
        if ($rating_result && $rating_row = mysqli_fetch_assoc($rating_result)) {
            $avg_rating = round($rating_row['avg_rating']);
        }
        mysqli_stmt_close($stmt);
        $row['avg_rating'] = $avg_rating;
        $deal_products[] = $row;

        // Set the deal end date from the first product
        if (!$deal_end_date) {
            $deal_end_date = $row['dealEndDate'];
        }
    }
}

$expire_query = "UPDATE products SET discountPrice = NULL, dealEndDate = NULL WHERE dealEndDate <= NOW()";
mysqli_query($conn, $expire_query);

// Define the categories to display
$categories_display = ['all', 'Food', 'Electronics', 'Fashion'];
$products_by_category = [];

foreach ($categories_display as $category) {
    // Build the query based on the category
    if ($category === 'all') {
        $query = "SELECT p.productId, p.name, p.description, p.price, p.discountPrice, p.stock, pi.imageURL, c.categoryName as categoryName 
                  FROM products p 
                  LEFT JOIN categories c ON p.categoryId = c.categoryId 
                  LEFT JOIN product_images pi ON p.productId = pi.productId AND pi.isMain = TRUE 
                  LIMIT 8";
    } else {
        $query = "SELECT p.productId, p.name, p.description, p.price, p.discountPrice, p.stock, pi.imageURL, c.categoryName as categoryName 
                  FROM products p 
                  LEFT JOIN categories c ON p.categoryId = c.categoryId 
                  LEFT JOIN product_images pi ON p.productId = pi.productId AND pi.isMain = TRUE 
                  WHERE c.categoryName = ? 
                  LIMIT 8";
    }

    // Fetch products
    $products = [];
    if ($category === 'all') {
        $result = mysqli_query($conn, $query);
        if ($result) {
            while ($row = mysqli_fetch_assoc($result)) {
                // Fetch average rating
                $product_id = $row['productId'];
                $rating_query = "SELECT AVG(rating) as avg_rating FROM reviews WHERE productId = ?";
                $stmt = mysqli_prepare($conn, $rating_query);
                mysqli_stmt_bind_param($stmt, "i", $product_id);
                mysqli_stmt_execute($stmt);
                $rating_result = mysqli_stmt_get_result($stmt);
                $avg_rating = 0;
                if ($rating_result && $rating_row = mysqli_fetch_assoc($rating_result)) {
                    $avg_rating = round($rating_row['avg_rating']);
                }
                mysqli_stmt_close($stmt);
                $row['avg_rating'] = $avg_rating;
                $products[] = $row;
            }
        }
    } else {
        $stmt = mysqli_prepare($conn, $query);
        mysqli_stmt_bind_param($stmt, "s", $category);
        mysqli_stmt_execute($stmt);
        $result = mysqli_stmt_get_result($stmt);
        if ($result) {
            while ($row = mysqli_fetch_assoc($result)) {
                // Fetch average rating
                $product_id = $row['productId'];
                $rating_query = "SELECT AVG(rating) as avg_rating FROM reviews WHERE productId = ?";
                $rating_stmt = mysqli_prepare($conn, $rating_query);
                mysqli_stmt_bind_param($rating_stmt, "i", $product_id);
                mysqli_stmt_execute($rating_stmt);
                $rating_result = mysqli_stmt_get_result($rating_stmt);
                $avg_rating = 0;
                if ($rating_result && $rating_row = mysqli_fetch_assoc($rating_result)) {
                    $avg_rating = round($rating_row['avg_rating']);
                }
                mysqli_stmt_close($rating_stmt);
                $row['avg_rating'] = $avg_rating;
                $products[] = $row;
            }
        }
        mysqli_stmt_close($stmt);
    }
    $products_by_category[$category] = $products;
}

// Fetch products with active deals (simulating "nearby deals")
$query = "SELECT p.productId, p.name, p.description, p.price, p.discountPrice, p.dealEndDate, p.stock, pi.imageURL 
          FROM products p 
          LEFT JOIN product_images pi ON p.productId = pi.productId AND pi.isMain = TRUE 
          WHERE p.discountPrice IS NOT NULL 
          AND p.discountPrice < p.price 
          AND p.dealEndDate IS NOT NULL 
          AND p.dealEndDate > NOW() 
          LIMIT 4";
$result = mysqli_query($conn, $query);
$nearby_deals = [];
if ($result) {
    while ($row = mysqli_fetch_assoc($result)) {
        // Fetch average rating for each product
        $product_id = $row['productId'];
        $rating_query = "SELECT AVG(rating) as avg_rating FROM reviews WHERE productId = ?";
        $stmt = mysqli_prepare($conn, $rating_query);
        mysqli_stmt_bind_param($stmt, "i", $product_id);
        mysqli_stmt_execute($stmt);
        $rating_result = mysqli_stmt_get_result($stmt);
        $avg_rating = 0;
        if ($rating_result && $rating_row = mysqli_fetch_assoc($rating_result)) {
            $avg_rating = round($rating_row['avg_rating']);
        }
        mysqli_stmt_close($stmt);
        $row['avg_rating'] = $avg_rating;
        $nearby_deals[] = $row;
    }
}

// Fetch new arrivals
$query = "SELECT p.productId, p.name, p.description, p.price, p.discountPrice, p.stock, pi.imageURL 
          FROM products p 
          LEFT JOIN product_images pi ON p.productId = pi.productId AND pi.isMain = TRUE 
          ORDER BY p.createdAt DESC 
          LIMIT 4";
$result = mysqli_query($conn, $query);
$new_products = [];
if ($result) {
    while ($row = mysqli_fetch_assoc($result)) {
        // Fetch average rating for each product
        $product_id = $row['productId'];
        $rating_query = "SELECT AVG(rating) as avg_rating FROM reviews WHERE productId = ?";
        $stmt = mysqli_prepare($conn, $rating_query);
        mysqli_stmt_bind_param($stmt, "i", $product_id);
        mysqli_stmt_execute($stmt);
        $rating_result = mysqli_stmt_get_result($stmt);
        $avg_rating = 0;
        if ($rating_result && $rating_row = mysqli_fetch_assoc($rating_result)) {
            $avg_rating = round($rating_row['avg_rating']);
        }
        mysqli_stmt_close($stmt);
        $row['avg_rating'] = $avg_rating;
        $new_products[] = $row;
    }
}

// Fetch featured stores products
$product_query = "SELECT p.productId, p.name, p.description, p.price, p.discountPrice, p.dealEndDate, p.stock, pi.imageURL, 
                         AVG(r.rating) as avg_rating
                  FROM products p 
                  LEFT JOIN product_images pi ON p.productId = pi.productId AND pi.isMain = TRUE 
                  LEFT JOIN reviews r ON p.productId = r.productId 
                  WHERE p.isFeatured = 1 
                  GROUP BY p.productId 
                  ORDER BY p.createdAt DESC 
                  LIMIT 4";
$product_result = mysqli_query($conn, $product_query);
$featured_store_products = [];
if ($product_result) {
    while ($row = mysqli_fetch_assoc($product_result)) {
        $row['avg_rating'] = $row['avg_rating'] ? round($row['avg_rating']) : 0;
        $featured_store_products[] = $row;
    }
}

// Fetch Trending Products (based on views)
$trending_query = "SELECT p.productId, p.name, p.description, p.price, p.discountPrice, p.stock, pi.imageURL, AVG(r.rating) as avg_rating
                   FROM products p 
                   LEFT JOIN product_images pi ON p.productId = pi.productId AND pi.isMain = TRUE 
                   LEFT JOIN reviews r ON p.productId = r.productId 
                   ORDER BY p.views DESC 
                   LIMIT 4";
$trending_result = mysqli_query($conn, $trending_query);
$trending_products = [];
if ($trending_result) {
    while ($row = mysqli_fetch_assoc($trending_result)) {
        $row['avg_rating'] = $row['avg_rating'] ? round($row['avg_rating']) : 0;
        $trending_products[] = $row;
    }
}

// Fetch Best Sellers (based on sales)
$best_sellers_query = "SELECT p.productId, p.name, p.description, p.price, p.discountPrice, p.stock, pi.imageURL, AVG(r.rating) as avg_rating, SUM(oi.quantity) as total_sold
                       FROM products p 
                       LEFT JOIN product_images pi ON p.productId = pi.productId AND pi.isMain = TRUE 
                       LEFT JOIN reviews r ON p.productId = r.productId 
                       LEFT JOIN order_items oi ON p.productId = oi.productId 
                       GROUP BY p.productId 
                       ORDER BY totalSold DESC 
                       LIMIT 4";
$best_sellers_result = mysqli_query($conn, $best_sellers_query);
$best_sellers = [];
if ($best_sellers_result) {
    while ($row = mysqli_fetch_assoc($best_sellers_result)) {
        $row['avg_rating'] = $row['avg_rating'] ? round($row['avg_rating']) : 0;
        $best_sellers[] = $row;
    }
}

// Fetch Top Picks for You (simplified: popular products in a user's favorite category or general popular items)
$top_picks = [];
if (isset($_SESSION['user_id'])) {
    // Simulate user preference by picking a category (e.g., Fashion)
    $favorite_category = "Fashion";
    $top_picks_query = "SELECT p.productId, p.name, p.description, p.price, p.discountPrice, p.stock, pi.imageURL, AVG(r.rating) as avg_rating
                        FROM products p 
                        LEFT JOIN product_images pi ON p.productId = pi.productId AND pi.isMain = TRUE 
                        LEFT JOIN reviews r ON p.productId = r.productId 
                        LEFT JOIN categories c ON p.categoryId = c.categoryId 
                        WHERE c.categoryName = ? 
                        GROUP BY p.productId 
                        ORDER BY AVG(r.rating) DESC 
                        LIMIT 4";
    $stmt = mysqli_prepare($conn, $top_picks_query);
    mysqli_stmt_bind_param($stmt, "s", $favorite_category);
    mysqli_stmt_execute($stmt);
    $top_picks_result = mysqli_stmt_get_result($stmt);
    while ($row = mysqli_fetch_assoc($top_picks_result)) {
        $row['avg_rating'] = $row['avg_rating'] ? round($row['avg_rating']) : 0;
        $top_picks[] = $row;
    }
    mysqli_stmt_close($stmt);
} else {
    // Fallback: Popular products overall
    $top_picks_query = "SELECT p.productId, p.name, p.description, p.price, p.discountPrice, p.stock, pi.imageURL, AVG(r.rating) as avg_rating
                        FROM products p 
                        LEFT JOIN product_images pi ON p.productId = pi.productId AND pi.isMain = TRUE 
                        LEFT JOIN reviews r ON p.productId = r.productId 
                        GROUP BY p.productId 
                        ORDER BY AVG(r.rating) DESC 
                        LIMIT 4";
    $top_picks_result = mysqli_query($conn, $top_picks_query);
    while ($row = mysqli_fetch_assoc($top_picks_result)) {
        $row['avg_rating'] = $row['avg_rating'] ? round($row['avg_rating']) : 0;
        $top_picks[] = $row;
    }
}

// Fetch Limited Time Offers (same as Today's Deals, reusing $deal_products)
$limited_time_offers = $deal_products;

// Fetch Customer Favorites (average rating >= 4)
$customer_favorites_query = "SELECT p.productId, p.name, p.description, p.price, p.discountPrice, p.stock, pi.imageURL, AVG(r.rating) as avg_rating
                             FROM products p 
                             LEFT JOIN product_images pi ON p.productId = pi.productId AND pi.isMain = TRUE 
                             LEFT JOIN reviews r ON p.productId = r.productId 
                             GROUP BY p.productId 
                             HAVING avg_rating >= 4 
                             ORDER BY avg_rating DESC 
                             LIMIT 4";
$customer_favorites_result = mysqli_query($conn, $customer_favorites_query);
$customer_favorites = [];
if ($customer_favorites_result) {
    while ($row = mysqli_fetch_assoc($customer_favorites_result)) {
        $row['avg_rating'] = $row['avg_rating'] ? round($row['avg_rating']) : 0;
        $customer_favorites[] = $row;
    }
}

// Fetch Seasonal Specials (products tagged with a season, e.g., "Winter")
$seasonal_specials_query = "SELECT p.productId, p.name, p.description, p.price, p.discountPrice, p.stock, pi.imageURL, AVG(r.rating) as avg_rating
                            FROM products p 
                            LEFT JOIN product_images pi ON p.productId = pi.productId AND pi.isMain = TRUE 
                            LEFT JOIN reviews r ON p.productId = r.productId 
                            WHERE p.season = 'Winter' 
                            GROUP BY p.productId 
                            LIMIT 4";
$seasonal_specials_result = mysqli_query($conn, $seasonal_specials_query);
$seasonal_specials = [];
if ($seasonal_specials_result) {
    while ($row = mysqli_fetch_assoc($seasonal_specials_result)) {
        $row['avg_rating'] = $row['avg_rating'] ? round($row['avg_rating']) : 0;
        $seasonal_specials[] = $row;
    }
}

// Fetch Exclusive Products
$exclusive_products_query = "SELECT p.productId, p.name, p.description, p.price, p.discountPrice, p.stock, pi.imageURL, AVG(r.rating) as avg_rating
                             FROM products p 
                             LEFT JOIN product_images pi ON p.productId = pi.productId AND pi.isMain = TRUE 
                             LEFT JOIN reviews r ON p.productId = r.productId 
                             WHERE p.isExclusive = 1 
                             GROUP BY p.productId 
                             LIMIT 4";
$exclusive_products_result = mysqli_query($conn, $exclusive_products_query);
$exclusive_products = [];
if ($exclusive_products_result) {
    while ($row = mysqli_fetch_assoc($exclusive_products_result)) {
        $row['avg_rating'] = $row['avg_rating'] ? round($row['avg_rating']) : 0;
        $exclusive_products[] = $row;
    }
}

// Fetch Hot Deals (largest discounts)
$hot_deals_query = "SELECT p.productId, p.name, p.description, p.price, p.discountPrice, p.stock, pi.imageURL, AVG(r.rating) as avg_rating
                    FROM products p 
                    LEFT JOIN product_images pi ON p.productId = pi.productId AND pi.isMain = TRUE 
                    LEFT JOIN reviews r ON p.productId = r.productId 
                    WHERE p.discountPrice IS NOT NULL AND p.discountPrice < p.price 
                    ORDER BY (p.price - p.discountPrice) DESC 
                    LIMIT 4";
$hot_deals_result = mysqli_query($conn, $hot_deals_query);
$hot_deals = [];
if ($hot_deals_result) {
    while ($row = mysqli_fetch_assoc($hot_deals_result)) {
        $row['avg_rating'] = $row['avg_rating'] ? round($row['avg_rating']) : 0;
        $hot_deals[] = $row;
    }
}

// Fetch Recently Viewed Products
$recently_viewed = [];
if (isset($_SESSION['user_id'])) {
    $recently_viewed_query = "SELECT p.productId, p.name, p.description, p.price, p.discountPrice, p.stock, pi.imageURL, AVG(r.rating) as avg_rating
                              FROM recently_viewed rv 
                              JOIN products p ON rv.productId = p.productId 
                              LEFT JOIN product_images pi ON p.productId = pi.productId AND pi.isMain = TRUE 
                              LEFT JOIN reviews r ON p.productId = r.productId 
                              WHERE rv.userId = ? 
                              GROUP BY p.productId 
                              ORDER BY rv.viewedAt DESC 
                              LIMIT 4";
    $stmt = mysqli_prepare($conn, $recently_viewed_query);
    mysqli_stmt_bind_param($stmt, "i", $user_id);
    mysqli_stmt_execute($stmt);
    $recently_viewed_result = mysqli_stmt_get_result($stmt);
    while ($row = mysqli_fetch_assoc($recently_viewed_result)) {
        $row['avg_rating'] = $row['avg_rating'] ? round($row['avg_rating']) : 0;
        $recently_viewed[] = $row;
    }
    mysqli_stmt_close($stmt);
}

// Fetch Recommended for You (similar to Top Picks)
$recommended_for_you = $top_picks; // Reuse Top Picks logic for simplicity

// Fetch Flash Sales (deals ending within 24 hours)
$flash_sales_query = "SELECT p.productId, p.name, p.description, p.price, p.discountPrice, p.dealEndDate, p.stock, pi.imageURL, AVG(r.rating) as avg_rating
                      FROM products p 
                      LEFT JOIN product_images pi ON p.productId = pi.productId AND pi.isMain = TRUE 
                      LEFT JOIN reviews r ON p.productId = r.productId 
                      WHERE p.discountPrice IS NOT NULL 
                      AND p.discountPrice < p.price 
                      AND p.dealEndDate IS NOT NULL 
                      AND p.dealEndDate > NOW() 
                      AND p.dealEndDate <= DATE_ADD(NOW(), INTERVAL 24 HOUR) 
                      GROUP BY p.productId 
                      LIMIT 4";
$flash_sales_result = mysqli_query($conn, $flash_sales_query);
$flash_sales = [];
if ($flash_sales_result) {
    while ($row = mysqli_fetch_assoc($flash_sales_result)) {
        $row['avg_rating'] = $row['avg_rating'] ? round($row['avg_rating']) : 0;
        $flash_sales[] = $row;
    }
}

// Fetch Top-Rated Products
$top_rated_query = "SELECT p.productId, p.name, p.description, p.price, p.discountPrice, p.stock, pi.imageURL, AVG(r.rating) as avg_rating
                    FROM products p 
                    LEFT JOIN product_images pi ON p.productId = pi.productId AND pi.isMain = TRUE 
                    LEFT JOIN reviews r ON p.productId = r.productId 
                    GROUP BY p.productId 
                    ORDER BY avg_rating DESC 
                    LIMIT 4";
$top_rated_result = mysqli_query($conn, $top_rated_query);
$top_rated_products = [];
if ($top_rated_result) {
    while ($row = mysqli_fetch_assoc($top_rated_result)) {
        $row['avg_rating'] = $row['avg_rating'] ? round($row['avg_rating']) : 0;
        $top_rated_products[] = $row;
    }
}

// Fetch Budget-Friendly Finds (price < ₦5,000)
$budget_friendly_query = "SELECT p.productId, p.name, p.description, p.price, p.discountPrice, p.stock, pi.imageURL, AVG(r.rating) as avg_rating
                          FROM products p 
                          LEFT JOIN product_images pi ON p.productId = pi.productId AND pi.isMain = TRUE 
                          LEFT JOIN reviews r ON p.productId = r.productId 
                          WHERE p.price < 5000 
                          GROUP BY p.productId 
                          LIMIT 4";
$budget_friendly_result = mysqli_query($conn, $budget_friendly_query);
$budget_friendly_products = [];
if ($budget_friendly_result) {
    while ($row = mysqli_fetch_assoc($budget_friendly_result)) {
        $row['avg_rating'] = $row['avg_rating'] ? round($row['avg_rating']) : 0;
        $budget_friendly_products[] = $row;
    }
}

// Fetch Premium Selections (price > ₦50,000)
$premium_selections_query = "SELECT p.productId, p.name, p.description, p.price, p.discountPrice, p.stock, pi.imageURL, AVG(r.rating) as avg_rating
                             FROM products p 
                             LEFT JOIN product_images pi ON p.productId = pi.productId AND pi.isMain = TRUE 
                             LEFT JOIN reviews r ON p.productId = r.productId 
                             WHERE p.price > 50000 
                             GROUP BY p.productId 
                             LIMIT 4";
$premium_selections_result = mysqli_query($conn, $premium_selections_query);
$premium_selections = [];
if ($premium_selections_result) {
    while ($row = mysqli_fetch_assoc($premium_selections_result)) {
        $row['avg_rating'] = $row['avg_rating'] ? round($row['avg_rating']) : 0;
        $premium_selections[] = $row;
    }
}

// Fetch Must-Have Items (high stock and ratings)
$must_have_query = "SELECT p.productId, p.name, p.description, p.price, p.discountPrice, p.stock, pi.imageURL, AVG(r.rating) as avg_rating
                    FROM products p 
                    LEFT JOIN product_images pi ON p.productId = pi.productId AND pi.isMain = TRUE 
                    LEFT JOIN reviews r ON p.productId = r.productId 
                    WHERE p.stock > 50 
                    GROUP BY p.productId 
                    HAVING avg_rating >= 3.5 
                    ORDER BY avg_rating DESC 
                    LIMIT 4";
$must_have_result = mysqli_query($conn, $must_have_query);
$must_have_items = [];
if ($must_have_result) {
    while ($row = mysqli_fetch_assoc($must_have_result)) {
        $row['avg_rating'] = $row['avg_rating'] ? round($row['avg_rating']) : 0;
        $must_have_items[] = $row;
    }
}

// Fetch Weekly Highlights (added in the last 7 days with good ratings)
$weekly_highlights_query = "SELECT p.productId, p.name, p.description, p.price, p.discountPrice, p.stock, pi.imageURL, AVG(r.rating) as avg_rating
                            FROM products p 
                            LEFT JOIN product_images pi ON p.productId = pi.productId AND pi.isMain = TRUE 
                            LEFT JOIN reviews r ON p.productId = r.productId 
                            WHERE p.createdAt >= DATE_SUB(NOW(), INTERVAL 7 DAY) 
                            GROUP BY p.productId 
                            HAVING avg_rating >= 3 
                            ORDER BY p.createdAt DESC 
                            LIMIT 4";
$weekly_highlights_result = mysqli_query($conn, $weekly_highlights_query);
$weekly_highlights = [];
if ($weekly_highlights_result) {
    while ($row = mysqli_fetch_assoc($weekly_highlights_result)) {
        $row['avg_rating'] = $row['avg_rating'] ? round($row['avg_rating']) : 0;
        $weekly_highlights[] = $row;
    }
}

// Fetch Editor’s Choice
$editors_choice_query = "SELECT p.productId, p.name, p.description, p.price, p.discountPrice, p.stock, pi.imageURL, AVG(r.rating) as avg_rating
                         FROM products p 
                         LEFT JOIN product_images pi ON p.productId = pi.productId AND pi.isMain = TRUE 
                         LEFT JOIN reviews r ON p.productId = r.productId 
                         WHERE p.isEditorChoice = 1 
                         GROUP BY p.productId 
                         LIMIT 4";
$editors_choice_result = mysqli_query($conn, $editors_choice_query);
$editors_choice = [];
if ($editors_choice_result) {
    while ($row = mysqli_fetch_assoc($editors_choice_result)) {
        $row['avg_rating'] = $row['avg_rating'] ? round($row['avg_rating']) : 0;
        $editors_choice[] = $row;
    }
}

// Expire deals
$expire_query = "UPDATE products SET discountPrice = NULL, dealEndDate = NULL WHERE dealEndDate <= NOW()";
if (!mysqli_query($conn, $expire_query)) {
    error_log("Failed to expire deals: " . mysqli_error($conn));
}
?>

<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>OfferHub</title>
    <link rel="stylesheet" href="public/assets/css/index.css">
    <link href="https://unpkg.com/boxicons@2.1.2/css/boxicons.min.css" rel='stylesheet'>
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.0.0/css/all.min.css">
    <script src="public/assets/js/index.js"></script>
</head>
<body>
<?php require __DIR__ . '/functions/alert.php'; ?>
    <!------------------- Header ------------------>
    <header class="header">
        <div class="top-bar">
            <div class="topbar-text">
                <p>Exclusive Weekend Offer: Save 20% on All Items! Hurry, Limited Time Only!</p>
            </div>
            <button class="close-top-bar" id="close-top-bar">
                <i class='bx bx-x'></i>
            </button>
        </div>
        <nav class="navbar">
            <div class="logo">
                <a href="index.php">
                    <img src="public/assets/icons/OfferHub-Logo.png" alt="OfferHub-logo">
                </a>
            </div>
            <div class="search-bar">
                <input type="text" id="search-input" placeholder="Search for products, categories, or brands">
                <select name="category" id="category-select">
                    <option value="">All Categories</option>
                    <?php foreach ($categories as $cat): ?>
                        <option value="<?php echo htmlspecialchars($cat['categoryName']); ?>">
                            <?php echo htmlspecialchars($cat['categoryName']); ?>
                        </option>
                    <?php endforeach; ?>
                </select>
                <button id="search-btn"><i class="fa fa-search"></i></button>
            </div>
            <div class="nav-icons">
                <a href="public/pages/notification.php" class="bell-icon">
                    <i class="bx bx-bell"></i>
                    <?php if ($unreadCount > 0): ?>
                        <span class="alert-badge"><?php echo $unreadCount; ?></span>
                    <?php endif; ?>
                </a>
                <a href="public/pages/bookmark.php" class="bookmark-icon">
                    <i class="bx bx-heart"></i>
                </a>
                <a href="public/pages/cart.php" class="cart-icon">
                    <i class="bx bx-cart"></i>
                    <?php if ($cartCount > 0): ?>
                        <span class="alert-badge"><?php echo $cartCount; ?></span>
                    <?php endif; ?>
                </a>
                <?php if (isset($_SESSION['user_id'])): ?>
                    <div class="nav-user">
                        <div class="nav-user-img">
                            <img class="user-img" src="<?php echo htmlspecialchars($userImage); ?>" alt="User Profile">
                        </div>
                        <div class="nav-user-text">
                            <div>
                                <p>Welcome Back!</p>
                                <h4 class="nav-user-name"><?php echo htmlspecialchars($_SESSION['user_name']); ?></h4>
                            </div>
                            <i class='bx bxs-chevron-down'></i>
                            <ul class="nav-user-dropdown">
                                <li><a href="public/pages/profile.php">My Profile</a></li>
                                <li><a href="public/pages/order_history.php">Order History</a></li>
                                <li><a href="public/logout.php">Logout</a></li>
                            </ul>
                        </div>
                    </div>
                <?php else: ?>
                    <a href="public/login.php" class="user-btn">Registration/Login</a>
                <?php endif; ?>
            </div>
        </nav>
    </header>

    <!--------------- Hero Section ---------------->
    <section class="hero">
        <div class="category-bar">
            <button class="scroll-btn left-btn" id="left-btn">
                <i class="bx bx-chevron-left"></i>
            </button>
            <div class="category-carousel" id="category-carousel">
                <a href="public/pages/shop.php?filter=featured">
                    <div class="category-img">
                        <img src="public/assets/icons/badge-star.png">
                    </div>
                    <span>Featured</span>
                </a>
                <a href="public/pages/shop.php?filter=flash_sales">
                    <div class="category-img">
                        <img src="public/assets/icons/flash-sale.png">
                    </div>
                    <span>Flash Sale</span>
                </a>
                <a href="public/pages/shop.php?filter=new_arrivals">
                    <div class="category-img">
                        <img src="public/assets/icons/new-badge.png">
                    </div>
                    <span>New Arrivals</span>
                </a>
                <a href="public/pages/shop.php?filter=best_selling">
                    <div class="category-img">
                        <img src="public/assets/icons/like-star.png">
                    </div>
                    <span>Best Selling</span>
                </a>
                <a href="public/pages/shop.php">
                    <div class="category-img">
                        <img src="public/assets/icons/online-store.png">
                    </div>
                    <span>All Store</span>
                </a>
                <a href="public/pages/shop.php?category=Fashion">
                    <div class="category-img">
                        <img src="public/assets/icons/fashion.png">
                    </div>
                    <span>Fashion</span>
                </a>
                <a href="public/pages/shop.php?category=Food">
                    <div class="category-img">
                        <img src="public/assets/icons/soup.png">
                    </div>
                    <span>Food</span>
                </a>
                <a href="public/pages/shop.php?category=Electronics">
                    <div class="category-img">
                        <img src="public/assets/icons/tv.png">
                    </div>
                    <span>Electronics</span>
                </a>
                <a href="public/pages/shop.php?category=Garden">
                    <div class="category-img">
                        <img src="public/assets/icons/tree-planting.png">
                    </div>
                    <span>Garden</span>
                </a>
                <a href="public/pages/shop.php?category=Books">
                    <div class="category-img">
                        <img src="public/assets/icons/book.png">
                    </div>
                    <span>Books</span>
                </a>
                <a href="public/pages/shop.php?category=Beauty">
                    <div class="category-img">
                        <img src="public/assets/icons/lipstick.png">
                    </div>
                    <span>Beauty</span>
                </a>
                <a href="public/pages/shop.php?category=Kids">
                    <div class="category-img">
                        <img src="public/assets/icons/baby.png">
                    </div>
                    <span>Kids</span>
                </a>
                <a href="public/pages/shop.php?category=Sports">
                    <div class="category-img">
                        <img src="public/assets/icons/sports.png">
                    </div>
                    <span>Sports</span>
                </a>
                <a href="public/pages/shop.php?category=Automotive">
                    <div class="category-img">
                        <img src="public/assets/icons/car.png">
                    </div>
                    <span>Automotive</span>
                </a>
            </div>
            <button class="scroll-btn right-btn">
                <i class="bx bx-chevron-right" id="right-btn"></i>
            </button>
        </div>

        <div class="hero-carousel" id="hero-carousel">
            <div class="hero-pagination" id="hero-pagination">
                <?php
                $campaign_query = "SELECT * FROM campaigns 
                                WHERE campaignId IN (5, 6, 7) 
                                AND (endDate IS NULL OR endDate > NOW()) 
                                AND status = 'active' 
                                ORDER BY campaignId 
                                LIMIT 3";
                $campaign_result = mysqli_query($conn, $campaign_query);
                $campaign_count = mysqli_num_rows($campaign_result);
                for ($i = 0; $i < $campaign_count; $i++) {
                    echo '<span class="hero-dot ' . ($i === 0 ? 'active' : '') . '"></span>';
                }
                ?>
            </div>
            <?php
            if ($campaign_result && $campaign_count > 0) {
                $slide_index = 1;
                while ($campaign = mysqli_fetch_assoc($campaign_result)) {
                    ?>
                    <div class="hero-slide" id="hero-slide-<?php echo $slide_index; ?>">
                        <div class="hero-text">
                            <h1><?php echo htmlspecialchars($campaign['title']); ?></h1>
                            <p><?php echo htmlspecialchars($campaign['description']); ?></p>
                            <button class="shop-now-btn" onclick="window.location.href='<?php echo htmlspecialchars($campaign['link']); ?>'">
                                <span>Shop Now</span>
                                <i class='bx bx-chevrons-right'></i>
                            </button>
                        </div>
                        <div class="hero-image">
                            <img src="<?php echo htmlspecialchars($campaign['imageURL']); ?>" alt="<?php echo htmlspecialchars($campaign['title']); ?>">
                        </div>
                    </div>
                    <?php
                    $slide_index++;
                }
            } else {
                ?>
                <div class="hero-slide" id="hero-slide-1">
                    <div class="hero-text">
                        <h1>No Campaigns Available</h1>
                        <p>Check back soon for exciting deals!</p>
                        <button class="shop-now-btn" onclick="window.location.href='public/pages/shop.php'">
                            <span>Shop Now</span>
                            <i class='bx bx-chevrons-right'></i>
                        </button>
                    </div>
                    <div class="hero-image">
                        <img src="public/assets/images/default-campaign.png" alt="No Campaigns">
                    </div>
                </div>
                <?php
            }
            ?>
        </div>

        <div class="hero-cat">
            <div class="cat-card">
                <div class="cat-text">
                    <h4>Gourmet Burger Special</h4>
                    <p>Get One 50% Off</p>
                </div>
                <div class="cat-image">
                    <img src="public/assets/images/campaigns/cheese-burger.png">
                </div>
            </div>
            <div class="cat-card">
                <div class="cat-text">
                    <h4>Unlock Exclusive Offers On The Go!</h4>
                    <p></p>
                </div>
                <div class="cat-image">
                    <img src="public/assets/images/campaigns/iphone.png">
                </div>
            </div>
            <div class="cat-card">
                <div class="cat-text">
                    <h4>Carry Your Style Everywhere!</h4>
                    <?php $fashionId = getCategoryIdByName($conn, 'Fashion'); ?>
                    <p><a href="public/pages/shop.php?categoryId=<?php echo htmlspecialchars($fashionId ?? ''); ?>">Shop Now!</a></p>
                </div>
                <div class="cat-image">
                    <img src="public/assets/images/campaigns/women-s-bag.png">
                </div>
            </div>
        </div>
    </section>

    <!---------- Info Cards ----------->
    <section class="info-container">
        <div class="info-cards">
            <div class="info-card">
                <div class="info-icon">
                    <i class="fa fa-shipping-fast"></i>
                </div>
                <div class="info-text">
                    <h4>Fast Shipping</h4>
                    <p>Quick and simple home delivery for all your shopping essentials.</p>
                </div>
            </div>
            <div class="info-card">
                <div class="info-icon">
                    <i class="fa fa-shield-alt"></i>
                </div>
                <div class="info-text">
                    <h4>Payment Security</h4>
                    <p>Shop with confidence: Secure payments guaranteed.</p>
                </div>
            </div>
            <div class="info-card">
                <div class="info-icon">
                    <i class="fa fa-headset"></i>
                </div>
                <div class="info-text">
                    <h4>Support 24/7</h4>
                    <p>24/7 online support for a best shopping experience.</p>
                </div>
            </div>
        </div>
    </section>

    <!---------- Featured Products ----------->
    <section class="featured-products">
        <div class="section-title">
            <div class="title">
                <h3>Featured Products</h3>
                <img src="public/assets/icons/chart.png" class="title-icon">
            </div>
            <a href="public/pages/shop.php?filter=featured">
                <p>View all</p>
                <i class='bx bx-chevrons-right'></i>
            </a>
        </div>
        <div class="product-list">
            <?php if (empty($featured_products)): ?>
                <p>No featured products available.</p>
            <?php else: ?>
                <div class="product">
                    <a href="public/pages/product.php?productId=<?php echo htmlspecialchars($featured_products[0]['productId']); ?>">
                        <h4>Elevate Your Style Today!</h4>
                        <img src="<?php echo htmlspecialchars($featured_products[0]['imageURL'] ?: './public/assets/images/default-product.png'); ?>" alt="<?php echo htmlspecialchars($featured_products[0]['name']); ?>">
                    </a>
                </div>
                <?php for ($i = 1; $i < count($featured_products); $i++): ?>
                    <div class="product">
                        <div class="product-img">
                            <button type="button" class="bookmark-product <?php echo in_array($product['productId'], $bookmarked_products) ? 'active' : ''; ?>" data-product-id="<?php echo htmlspecialchars($product['productId']); ?>">
                                <i class="bx <?php echo in_array($product['productId'], $bookmarked_products) ? 'bxs-heart' : 'bx-heart'; ?>"></i>
                            </button>
                            <a href="public/pages/product.php?productId=<?php echo htmlspecialchars($featured_products[$i]['productId']); ?>">
                                <div class="image-prod">
                                    <img src="<?php echo htmlspecialchars($featured_products[$i]['imageURL'] ?: './public/assets/images/default-product.png'); ?>" class="lazy-load" alt="<?php echo htmlspecialchars($featured_products[$i]['name']); ?>">
                                </div>
                            </a>
                        </div>
                        <div class="product-text">
                            <div class="star-review">
                                <?php
                                $rating = $featured_products[$i]['avg_rating'];
                                for ($j = 1; $j <= 5; $j++): ?>
                                    <i class="bx <?php echo $j <= $rating ? 'bxs-star active' : 'bx-star'; ?>"></i>
                                <?php endfor; ?>
                            </div>
                            <a href="public/pages/product.php?productId=<?php echo htmlspecialchars($featured_products[$i]['productId']); ?>">
                                <h4><?php echo htmlspecialchars($featured_products[$i]['name']); ?></h4>
                                <p><?php echo htmlspecialchars($featured_products[$i]['description']); ?></p>
                                <h4 class="price">₦<?php echo number_format($featured_products[$i]['price'], 2); ?></h4>
                            </a>
                        </div>
                        <div class="product-btn">
                            <button class="add-to-cart-btn" data-product-id="<?php echo htmlspecialchars($featured_products[$i]['productId']); ?>" <?php echo $featured_products[$i]['stock'] <= 0 ? 'disabled' : ''; ?>>Add to cart</button>
                        </div>
                    </div>
                <?php endfor; ?>
            <?php endif; ?>
        </div>
        <?php
        $campaign_query = "SELECT * FROM campaigns 
                          WHERE campaignId IN (4) 
                          AND (endDate IS NULL OR endDate > NOW()) 
                          AND status = 'active' 
                          LIMIT 1";
        $campaign_result = mysqli_query($conn, $campaign_query);
        if ($campaign_result && mysqli_num_rows($campaign_result) > 0) {
            $campaign = mysqli_fetch_assoc($campaign_result);
            ?>
            <div class="featured-banner">
                <div class="banner-text">
                    <h3><?php echo htmlspecialchars($campaign['title']); ?></h3>
                    <p><?php echo htmlspecialchars($campaign['description']); ?></p>
                    <h5>Enjoy Up To 25% Off!</h5>
                </div>
                <div class="banner-img">
                    <img src="<?php echo htmlspecialchars($campaign['imageURL']); ?>" alt="<?php echo htmlspecialchars($campaign['title']); ?>">
                </div>
                <div class="banner-btn">
                    <a href="<?php echo htmlspecialchars($campaign['link']); ?>">Explore Now</a>
                </div>
            </div>
            <?php
        } else {
            echo '<p>No campaigns available at the moment.</p>';
        }
        ?>
    </section>

    <!----------- Trending Products -------------->
    <section class="trending-products">
        <div class="section-title">
            <div class="title">
                <h3>Trending Products</h3>
                <img src="public/assets/icons/chart.png" class="title-icon">
            </div>
            
            <a href="public/pages/shop.php?filter=trending">
                <p>View all</p>
                <i class='bx bx-chevrons-right'></i>
            </a>
        </div>
        <div class="product-list">
            <?php if (empty($trending_products)): ?>
                <p>No trending products available.</p>
            <?php else: ?>
                <?php foreach ($trending_products as $product): ?>
                    <div class="product">
                        <div class="product-img">
                            <button type="button" class="bookmark-product <?php echo in_array($product['productId'], $bookmarked_products) ? 'active' : ''; ?>" data-product-id="<?php echo htmlspecialchars($product['productId']); ?>">
                                <i class="bx <?php echo in_array($product['productId'], $bookmarked_products) ? 'bxs-heart' : 'bx-heart'; ?>"></i>
                            </button>
                            <a href="public/pages/product.php?productId=<?php echo htmlspecialchars($product['productId']); ?>">
                                <div class="image-prod">
                                    <img src="<?php echo htmlspecialchars($product['imageURL'] ?: './public/assets/images/default-product.png'); ?>" class="lazy-load" alt="<?php echo htmlspecialchars($product['name']); ?>">
                                </div>
                            </a>
                        </div>
                        <div class="product-text">
                            <div class="star-review">
                                <?php
                                $rating = $product['avg_rating'];
                                for ($j = 1; $j <= 5; $j++): ?>
                                    <i class="bx <?php echo $j <= $rating ? 'bxs-star active' : 'bx-star'; ?>"></i>
                                <?php endfor; ?>
                            </div>
                            <a href="public/pages/product.php?productId=<?php echo htmlspecialchars($product['productId']); ?>">
                                <h4><?php echo htmlspecialchars($product['name']); ?></h4>
                                <p><?php echo htmlspecialchars($product['description']); ?></p>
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
                            <button class="add-to-cart-btn" data-product-id="<?php echo htmlspecialchars($product['productId']); ?>" <?php echo $product['stock'] <= 0 ? 'disabled' : ''; ?>>Add to cart</button>
                        </div>
                    </div>
                <?php endforeach; ?>
            <?php endif; ?>
        </div>
    </section>

    <!----------- Today's Deals -------------->
    <section class="today-deals">
        <div class="section-title">
            <div class="title">
                <h3>Today's Best Deals</h3>
                <img src="public/assets/icons/flame.png" class="title-icon">
            </div>
            <?php if ($deal_end_date): ?>
                <p>Deal Ends In: <span id="countdown">Loading...</span></p>
            <?php endif; ?>
        </div>
        <div class="product-list">
            <?php if (empty($deal_products)): ?>
                <p>No deals available at the moment.</p>
            <?php else: ?>
                <?php foreach ($deal_products as $product): ?>
                    <div class="product">
                        <div class="product-img">
                            <button type="button" class="bookmark-product <?php echo in_array($product['productId'], $bookmarked_products) ? 'active' : ''; ?>" data-product-id="<?php echo htmlspecialchars($product['productId']); ?>">
                                <i class="bx <?php echo in_array($product['productId'], $bookmarked_products) ? 'bxs-heart' : 'bx-heart'; ?>"></i>
                            </button>
                            <a href="public/pages/product.php?productId=<?php echo htmlspecialchars($product['productId']); ?>">
                                <div class="image-prod">
                                    <img src="<?php echo htmlspecialchars($product['imageURL'] ?: './public/assets/images/default-product.png'); ?>" class="lazy-load" alt="<?php echo htmlspecialchars($product['name']); ?>">
                                </div>
                            </a>
                        </div>
                        <div class="product-text">
                            <div class="star-review">
                                <?php
                                $rating = $product['avg_rating'];
                                for ($j = 1; $j <= 5; $j++): ?>
                                    <i class="bx <?php echo $j <= $rating ? 'bxs-star active' : 'bx-star'; ?>"></i>
                                <?php endfor; ?>
                            </div>
                            <a href="public/pages/product.php?productId=<?php echo htmlspecialchars($product['productId']); ?>">
                                <h4><?php echo htmlspecialchars($product['name']); ?></h4>
                                <p><?php echo htmlspecialchars($product['description']); ?></p>
                                <h4 class="price">
                                    ₦<?php echo number_format($product['discountPrice'], 2); ?>
                                    <span class="original-price">₦<?php echo number_format($product['price'], 2); ?></span>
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
    </section>

    <!------------- Categories --------------->
    <section class="categories">
        <div class="categories-btn">
            <button class="categories-tab active" data-tab="all">
                <i class="bx bxs-dashboard"></i>
                <p>All Categories</p>
            </button>
            <button class="categories-tab" data-tab="Food">
                <i class="bx bxs-bowl-hot"></i>
                <p>Food</p>
            </button>
            <button class="categories-tab" data-tab="Electronics">
                <i class="bx bxs-tv"></i>
                <p>Electronics</p>
            </button>
            <button class="categories-tab" data-tab="Fashion">
                <i class="bx bxs-t-shirt"></i>
                <p>Fashion</p>
            </button>
        </div>
        <?php foreach ($categories_display as $index => $category): ?>
            <div class="categories-content" style="display: <?php echo $index === 0 ? 'block' : 'none'; ?>;" data-content="<?php echo $category; ?>">
                <div class="product-list">
                    <?php if (empty($products_by_category[$category])): ?>
                        <p>No products available in this category.</p>
                    <?php else: ?>
                        <?php foreach ($products_by_category[$category] as $product): ?>
                            <div class="product">
                                <div class="product-img">
                                    <button type="button" class="bookmark-product <?php echo in_array($product['productId'], $bookmarked_products) ? 'active' : ''; ?>" data-product-id="<?php echo htmlspecialchars($product['productId']); ?>">
                                        <i class="bx <?php echo in_array($product['productId'], $bookmarked_products) ? 'bxs-heart' : 'bx-heart'; ?>"></i>
                                    </button>
                                    <a href="public/pages/product.php?productId=<?php echo htmlspecialchars($product['productId']); ?>">
                                        <div class="image-prod">
                                            <img src="<?php echo htmlspecialchars($product['imageURL'] ?: './public/assets/images/default-product.png'); ?>" class="lazy-load" alt="<?php echo htmlspecialchars($product['name']); ?>">
                                        </div>
                                    </a>
                                </div>
                                <div class="product-text">
                                    <div class="star-review">
                                        <?php
                                        $rating = $product['avg_rating'];
                                        for ($j = 1; $j <= 5; $j++): ?>
                                            <i class="bx <?php echo $j <= $rating ? 'bxs-star active' : 'bx-star'; ?>"></i>
                                        <?php endfor; ?>
                                    </div>
                                    <a href="public/pages/product.php?productId=<?php echo htmlspecialchars($product['productId']); ?>">
                                        <h4><?php echo htmlspecialchars($product['name']); ?></h4>
                                        <p><?php echo htmlspecialchars($product['description']); ?></p>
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
                                    <button class="add-to-cart-btn" data-product-id="<?php echo htmlspecialchars($product['productId']); ?>" <?php echo $product['stock'] <= 0 ? 'disabled' : ''; ?>>Add to cart</button>
                                </div>
                            </div>
                        <?php endforeach; ?>
                    <?php endif; ?>
                </div>
                <a href="public/pages/shop.php?category=<?php echo $category === 'all' ? '' : urlencode($category); ?>" class="more-btn">
                    <p>Explore more</p>
                    <i class='bx bx-chevrons-right'></i>
                </a>
            </div>
        <?php endforeach; ?>
    </section>

    <!----------- Best Sellers -------------->
    <section class="best-sellers">
        <div class="section-title">
            <div class="title">
                <h3>Best Sellers</h3>
                <img src="public/assets/icons/trophy.png" class="title-icon">
            </div>
            <a href="public/pages/shop.php?filter=best_selling">
                <p>View all</p>
                <i class='bx bx-chevrons-right'></i>
            </a>
        </div>
        <div class="product-list">
            <?php if (empty($best_sellers)): ?>
                <p>No best sellers available.</p>
            <?php else: ?>
                <?php foreach ($best_sellers as $product): ?>
                    <div class="product">
                        <div class="product-img">
                            <button type="button" class="bookmark-product <?php echo in_array($product['productId'], $bookmarked_products) ? 'active' : ''; ?>" data-product-id="<?php echo htmlspecialchars($product['productId']); ?>">
                                <i class="bx <?php echo in_array($product['productId'], $bookmarked_products) ? 'bxs-heart' : 'bx-heart'; ?>"></i>
                            </button>
                            <a href="public/pages/product.php?productId=<?php echo htmlspecialchars($product['productId']); ?>">
                                <div class="image-prod">
                                    <img src="<?php echo htmlspecialchars($product['imageURL'] ?: './public/assets/images/default-product.png'); ?>" class="lazy-load" alt="<?php echo htmlspecialchars($product['name']); ?>">
                                </div>
                            </a>
                        </div>
                        <div class="product-text">
                            <div class="star-review">
                                <?php
                                $rating = $product['avg_rating'];
                                for ($j = 1; $j <= 5; $j++): ?>
                                    <i class="bx <?php echo $j <= $rating ? 'bxs-star active' : 'bx-star'; ?>"></i>
                                <?php endfor; ?>
                            </div>
                            <a href="public/pages/product.php?productId=<?php echo htmlspecialchars($product['productId']); ?>">
                                <h4><?php echo htmlspecialchars($product['name']); ?></h4>
                                <p><?php echo htmlspecialchars($product['description']); ?></p>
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
    </section>

    <!------------- New Arrivals ------------->
    <section class="new-arrivals">
        <div class="section-title">
            <div class="title">
                <h3>New Arrivals</h3>
                <img src="public/assets/icons/star.png" class="title-icon">
            </div>
            <a href="public/pages/shop.php?filter=new_arrivals">
                <p>View all</p>
                <i class='bx bx-chevrons-right'></i>
            </a>
        </div>
        <div class="product-list">
            <?php if (empty($new_products)): ?>
                <p>No new arrivals at the moment.</p>
            <?php else: ?>
                <?php foreach ($new_products as $product): ?>
                    <div class="product">
                        <div class="product-img">
                            <button type="button" class="bookmark-product <?php echo in_array($product['productId'], $bookmarked_products) ? 'active' : ''; ?>" data-product-id="<?php echo htmlspecialchars($product['productId']); ?>">
                                <i class="bx <?php echo in_array($product['productId'], $bookmarked_products) ? 'bxs-heart' : 'bx-heart'; ?>"></i>
                            </button>
                            <a href="public/pages/product.php?productId=<?php echo htmlspecialchars($product['productId']); ?>">
                                <div class="image-prod">
                                    <img src="<?php echo htmlspecialchars($product['imageURL'] ?: './public/assets/images/default-product.png'); ?>" class="lazy-load" alt="<?php echo htmlspecialchars($product['name']); ?>">
                                </div>
                            </a>
                        </div>
                        <div class="product-text">
                            <div class="star-review">
                                <?php
                                $rating = $product['avg_rating'];
                                for ($j = 1; $j <= 5; $j++): ?>
                                    <i class="bx <?php echo $j <= $rating ? 'bxs-star active' : 'bx-star'; ?>"></i>
                                <?php endfor; ?>
                            </div>
                            <a href="public/pages/product.php?productId=<?php echo htmlspecialchars($product['productId']); ?>">
                                <h4><?php echo htmlspecialchars($product['name']); ?></h4>
                                <p><?php echo htmlspecialchars($product['description']); ?></p>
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
    </section>

    <!---------------Near Deals--------------->
    <section class="near-deals">
        <div class="deals-campaigns">
            <?php
            $campaign_query = "SELECT * FROM campaigns 
                            WHERE campaignId IN (1, 2) 
                            AND (endDate IS NULL OR endDate > NOW()) 
                            AND status = 'active' 
                            LIMIT 2";
            $campaign_result = mysqli_query($conn, $campaign_query);
            if ($campaign_result && mysqli_num_rows($campaign_result) > 0) {
                while ($campaign = mysqli_fetch_assoc($campaign_result)) {
                    echo '<div class="deals-campaign">';
                    echo '<div class="deals-campaign-text">';
                    echo '<h3>' . htmlspecialchars($campaign['title']) . '</h3>';
                    echo '<p>' . htmlspecialchars($campaign['description']) . '</p>';
                    echo '<a href="' . htmlspecialchars($campaign['link']) . '"><button>Explore Deals</button></a>';
                    echo '</div>';
                    echo '<div class="deals-campaign-img">';
                    echo '<img src="' . htmlspecialchars($campaign['imageURL']) . '" alt="' . htmlspecialchars($campaign['title']) . '">';
                    echo '</div>';
                    echo '</div>';
                }
            } else {
                echo '<p>No campaigns available at the moment.</p>';
            }
            ?>
        </div>
        <div class="near-deals-product">
            <div class="section-title">
                <div class="title">
                    <h3>Discover Deals Near You!</h3>
                    <img src="public/assets/icons/chart.png" class="title-icon">
                </div>
                <a href="public/pages/shop.php?filter=nearby_deals">
                    <p>See More Nearby Deals</p>
                    <i class='bx bx-chevrons-right'></i>
                </a>
            </div>
            <div class="product-list">
                <?php if (empty($nearby_deals)): ?>
                    <p>No nearby deals available at the moment.</p>
                <?php else: ?>
                    <?php foreach ($nearby_deals as $product): ?>
                        <div class="product">
                            <div class="product-img">
                                <button type="button" class="bookmark-product <?php echo in_array($product['productId'], $bookmarked_products) ? 'active' : ''; ?>" data-product-id="<?php echo htmlspecialchars($product['productId']); ?>">
                                    <i class="bx <?php echo in_array($product['productId'], $bookmarked_products) ? 'bxs-heart' : 'bx-heart'; ?>"></i>
                                </button>
                                <a href="public/pages/product.php?productId=<?php echo htmlspecialchars($product['productId']); ?>">
                                    <div class="image-prod">
                                        <img src="<?php echo htmlspecialchars($product['imageURL'] ?: './public/assets/images/default-product.png'); ?>" class="lazy-load" alt="<?php echo htmlspecialchars($product['name']); ?>">
                                    </div>
                                </a>
                            </div>
                            <div class="product-text">
                                <div class="star-review">
                                    <?php
                                    $rating = $product['avg_rating'];
                                    for ($j = 1; $j <= 5; $j++): ?>
                                        <i class="bx <?php echo $j <= $rating ? 'bxs-star active' : 'bx-star'; ?>"></i>
                                    <?php endfor; ?>
                                </div>
                                <a href="public/pages/product.php?productId=<?php echo htmlspecialchars($product['productId']); ?>">
                                    <h4><?php echo htmlspecialchars($product['name']); ?></h4>
                                    <p>
                                        <?php
                                        if ($product['dealEndDate']) {
                                            $deal_end = new DateTime($product['dealEndDate']);
                                            echo "Expiry: Valid until " . $deal_end->format('F j, Y') . ".";
                                        } else {
                                            echo htmlspecialchars($product['description']);
                                        }
                                        ?>
                                    </p>
                                    <h4 class="price">
                                        ₦<?php echo number_format($product['discountPrice'], 2); ?>
                                        <span class="original-price">₦<?php echo number_format($product['price'], 2); ?></span>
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
    </section>

    <!-----------Featured Stores-------------->
    <section class="featured-stores">
        <div class="featured-stores-product">
            <div class="section-title">
                <div class="title">
                    <h3>Feature Stores</h3>
                    <img src="public/assets/icons/chart.png" class="title-icon">
                </div>
                <a href="public/pages/shop.php?filter=featured">
                    <p>See All Featured Stores</p>
                    <i class='bx bx-chevrons-right'></i>
                </a>
            </div>
            <div class="product-list">
                <?php if (empty($featured_store_products)): ?>
                    <p>No featured products available at the moment.</p>
                <?php else: ?>
                    <?php foreach ($featured_store_products as $product): ?>
                        <div class="product">
                            <div class="product-img">
                                <button type="button" class="bookmark-product <?php echo in_array($product['productId'], $bookmarked_products) ? 'active' : ''; ?>" data-product-id="<?php echo htmlspecialchars($product['productId']); ?>">
                                    <i class="bx <?php echo in_array($product['productId'], $bookmarked_products) ? 'bxs-heart' : 'bx-heart'; ?>"></i>
                                </button>
                                <a href="public/pages/product.php?productId=<?php echo htmlspecialchars($product['productId']); ?>">
                                    <div class="image-prod">
                                        <img src="<?php echo htmlspecialchars($product['imageURL'] ?: './public/assets/images/default-product.png'); ?>" class="lazy-load" alt="<?php echo htmlspecialchars($product['name']); ?>">
                                    </div>
                                </a>
                            </div>
                            <div class="product-text">
                                <div class="star-review">
                                    <?php
                                    $rating = $product['avg_rating'];
                                    for ($j = 1; $j <= 5; $j++): ?>
                                        <i class="bx <?php echo $j <= $rating ? 'bxs-star active' : 'bx-star'; ?>"></i>
                                    <?php endfor; ?>
                                </div>
                                <a href="public/pages/product.php?productId=<?php echo htmlspecialchars($product['productId']); ?>">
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
        <div class="featured-stores-campaigns">
            <?php
            $campaign_query = "SELECT * FROM campaigns 
                            WHERE campaignId IN (3) 
                            AND (endDate IS NULL OR endDate > NOW()) 
                            AND status = 'active' 
                            LIMIT 1";
            $campaign_result = mysqli_query($conn, $campaign_query);
            if ($campaign_result && mysqli_num_rows($campaign_result) > 0) {
                $campaign = mysqli_fetch_assoc($campaign_result);
                ?>
                <div class="featured-stores-campaign">
                    <div class="featured-stores-campaign-text">
                        <h3><?php echo htmlspecialchars($campaign['title']); ?></h3>
                        <p><?php echo htmlspecialchars($campaign['description']); ?></p>
                        <a href="<?php echo htmlspecialchars($campaign['link']); ?>">
                            <button>Explore Now</button>
                        </a>
                    </div>
                    <div class="featured-stores-campaign-img">
                        <img src="<?php echo htmlspecialchars($campaign['imageURL']); ?>" alt="<?php echo htmlspecialchars($campaign['title']); ?>">
                    </div>
                </div>
                <?php
            } else {
                echo '<p>No campaigns available at the moment.</p>';
            }
            ?>
        </div>
    </section>

    <!----------- Top Picks for You -------------->
    <section class="top-picks">
        <div class="section-title">
            <div class="title">
                <h3>Top Picks for You</h3>
                <img src="public/assets/icons/dart.png" class="title-icon">
            </div>
            <a href="public/pages/shop.php?filter=top_picks">
                <p>View all</p>
                <i class='bx bx-chevrons-right'></i>
            </a>
        </div>
        <div class="product-list">
            <?php if (empty($top_picks)): ?>
                <p>No top picks available.</p>
            <?php else: ?>
                <?php foreach ($top_picks as $product): ?>
                    <div class="product">
                        <div class="product-img">
                            <button type="button" class="bookmark-product <?php echo in_array($product['productId'], $bookmarked_products) ? 'active' : ''; ?>" data-product-id="<?php echo htmlspecialchars($product['productId']); ?>">
                                <i class="bx <?php echo in_array($product['productId'], $bookmarked_products) ? 'bxs-heart' : 'bx-heart'; ?>"></i>
                            </button>
                            <a href="public/pages/product.php?productId=<?php echo htmlspecialchars($product['productId']); ?>">
                                <div class="image-prod">
                                    <img src="<?php echo htmlspecialchars($product['imageURL'] ?: './public/assets/images/default-product.png'); ?>" class="lazy-load" alt="<?php echo htmlspecialchars($product['name']); ?>">
                                </div>
                            </a>
                        </div>
                        <div class="product-text">
                            <div class="star-review">
                                <?php
                                $rating = $product['avg_rating'];
                                for ($j = 1; $j <= 5; $j++): ?>
                                    <i class="bx <?php echo $j <= $rating ? 'bxs-star active' : 'bx-star'; ?>"></i>
                                <?php endfor; ?>
                            </div>
                            <a href="public/pages/product.php?productId=<?php echo htmlspecialchars($product['productId']); ?>">
                                <h4><?php echo htmlspecialchars($product['name']); ?></h4>
                                <p><?php echo htmlspecialchars($product['description']); ?></p>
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
    </section>

    <!----------- Limited Time Offers -------------->
    <section class="limited-time-offers">
        <div class="section-title">
            <div class="title">
                <h3>Limited Time Offers</h3>
                <img src="public/assets/icons/clock.png" class="title-icon">
            </div>
            <a href="public/pages/shop.php?filter=limited_offers">
                <p>View all</p>
                <i class='bx bx-chevrons-right'></i>
            </a>
        </div>
        <div class="product-list">
            <?php if (empty($limited_time_offers)): ?>
                <p>No limited time offers available.</p>
            <?php else: ?>
                <?php foreach ($limited_time_offers as $product): ?>
                    <div class="product">
                        <div class="product-img">
                            <button type="button" class="bookmark-product <?php echo in_array($product['productId'], $bookmarked_products) ? 'active' : ''; ?>" data-product-id="<?php echo htmlspecialchars($product['productId']); ?>">
                                <i class="bx <?php echo in_array($product['productId'], $bookmarked_products) ? 'bxs-heart' : 'bx-heart'; ?>"></i>
                            </button>
                            <a href="public/pages/product.php?productId=<?php echo htmlspecialchars($product['productId']); ?>">
                                <div class="image-prod">
                                    <img src="<?php echo htmlspecialchars($product['imageURL'] ?: './public/assets/images/default-product.png'); ?>" class="lazy-load" alt="<?php echo htmlspecialchars($product['name']); ?>">
                                </div>
                            </a>
                        </div>
                        <div class="product-text">
                            <div class="star-review">
                                <?php
                                $rating = $product['avg_rating'];
                                for ($j = 1; $j <= 5; $j++): ?>
                                    <i class="bx <?php echo $j <= $rating ? 'bxs-star active' : 'bx-star'; ?>"></i>
                                <?php endfor; ?>
                            </div>
                            <a href="public/pages/product.php?productId=<?php echo htmlspecialchars($product['productId']); ?>">
                                <h4><?php echo htmlspecialchars($product['name']); ?></h4>
                                <p>
                                    <?php
                                    if ($product['dealEndDate']) {
                                        $deal_end = new DateTime($product['dealEndDate']);
                                        echo "Expiry: Valid until " . $deal_end->format('F j, Y') . ".";
                                    } else {
                                        echo htmlspecialchars($product['description']);
                                    }
                                    ?>
                                </p>
                                <h4 class="price">
                                    ₦<?php echo number_format($product['discountPrice'], 2); ?>
                                    <span class="original-price">₦<?php echo number_format($product['price'], 2); ?></span>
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
    </section>

    <!----------- Customer Favorites -------------->
    <section class="customer-favorites">
        <div class="section-title">
            <div class="title">
                <h3>Customer Favorites</h3>
                <img src="public/assets/icons/heart.png" class="title-icon">
            </div>
            <a href="public/pages/shop.php?filter=customer_favorites">
                <p>View all</p>
                <i class='bx bx-chevrons-right'></i>
            </a>
        </div>
        <div class="product-list">
            <?php if (empty($customer_favorites)): ?>
                <p>No customer favorites available.</p>
            <?php else: ?>
                <?php foreach ($customer_favorites as $product): ?>
                    <div class="product">
                        <div class="product-img">
                            <button type="button" class="bookmark-product <?php echo in_array($product['productId'], $bookmarked_products) ? 'active' : ''; ?>" data-product-id="<?php echo htmlspecialchars($product['productId']); ?>">
                                <i class="bx <?php echo in_array($product['productId'], $bookmarked_products) ? 'bxs-heart' : 'bx-heart'; ?>"></i>
                            </button>
                            <a href="public/pages/product.php?productId=<?php echo htmlspecialchars($product['productId']); ?>">
                                <div class="image-prod">
                                    <img src="<?php echo htmlspecialchars($product['imageURL'] ?: './public/assets/images/default-product.png'); ?>" class="lazy-load" alt="<?php echo htmlspecialchars($product['name']); ?>">
                                </div>
                            </a>
                        </div>
                        <div class="product-text">
                            <div class="star-review">
                                <?php
                                $rating = $product['avg_rating'];
                                for ($j = 1; $j <= 5; $j++): ?>
                                    <i class="bx <?php echo $j <= $rating ? 'bxs-star active' : 'bx-star'; ?>"></i>
                                <?php endfor; ?>
                            </div>
                            <a href="public/pages/product.php?productId=<?php echo htmlspecialchars($product['productId']); ?>">
                                <h4><?php echo htmlspecialchars($product['name']); ?></h4>
                                <p><?php echo htmlspecialchars($product['description']); ?></p>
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
    </section>

    <!----------- Seasonal Specials -------------->
    <section class="seasonal-specials">
        <div class="section-title">
            <div class="title">
                <h3>Seasonal Specials</h3>
                <img src="public/assets/icons/snow.png" class="title-icon">
            </div>
            <a href="public/pages/shop.php?filter=seasonal">
                <p>View all</p>
                <i class='bx bx-chevrons-right'></i>
            </a>
        </div>
        <div class="product-list">
            <?php if (empty($seasonal_specials)): ?>
                <p>No seasonal specials available.</p>
            <?php else: ?>
                <?php foreach ($seasonal_specials as $product): ?>
                    <div class="product">
                        <div class="product-img">
                            <button type="button" class="bookmark-product <?php echo in_array($product['productId'], $bookmarked_products) ? 'active' : ''; ?>" data-product-id="<?php echo htmlspecialchars($product['productId']); ?>">
                                <i class="bx <?php echo in_array($product['productId'], $bookmarked_products) ? 'bxs-heart' : 'bx-heart'; ?>"></i>
                            </button>
                            <a href="public/pages/product.php?productId=<?php echo htmlspecialchars($product['productId']); ?>">
                                <div class="image-prod"> 
                                    <img src="<?php echo htmlspecialchars($product['imageURL'] ?: './public/assets/images/default-product.png'); ?>" class="lazy-load" alt="<?php echo htmlspecialchars($product['name']); ?>">
                                </div>
                            </a>
                        </div>
                        <div class="product-text">
                            <div class="star-review">
                                <?php
                                $rating = $product['avg_rating'];
                                for ($j = 1; $j <= 5; $j++): ?>
                                    <i class="bx <?php echo $j <= $rating ? 'bxs-star active' : 'bx-star'; ?>"></i>
                                <?php endfor; ?>
                            </div>
                            <a href="public/pages/product.php?productId=<?php echo htmlspecialchars($product['productId']); ?>">
                                <h4><?php echo htmlspecialchars($product['name']); ?></h4>
                                <p><?php echo htmlspecialchars($product['description']); ?></p>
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
    </section>

    <!----------- Exclusive Products -------------->
    <section class="exclusive-products">
        <div class="section-title">
            <div class="title">
                <h3>Exclusive Products</h3>
                <img src="public/assets/icons/star.png" class="title-icon">
            </div>
            <a href="public/pages/shop.php?filter=exclusive">
                <p>View all</p>
                <i class='bx bx-chevrons-right'></i>
            </a>
        </div>
        <div class="product-list">
            <?php if (empty($exclusive_products)): ?>
                <p>No exclusive products available.</p>
            <?php else: ?>
                <?php foreach ($exclusive_products as $product): ?>
                    <div class="product">
                        <div class="product-img">
                            <button type="button" class="bookmark-product <?php echo in_array($product['productId'], $bookmarked_products) ? 'active' : ''; ?>" data-product-id="<?php echo htmlspecialchars($product['productId']); ?>">
                                <i class="bx <?php echo in_array($product['productId'], $bookmarked_products) ? 'bxs-heart' : 'bx-heart'; ?>"></i>
                            </button>
                            <a href="public/pages/product.php?productId=<?php echo htmlspecialchars($product['productId']); ?>">
                                <div class="image-prod">
                                    <img src="<?php echo htmlspecialchars($product['imageURL'] ?: './public/assets/images/default-product.png'); ?>" class="lazy-load" alt="<?php echo htmlspecialchars($product['name']); ?>">
                                </div>
                            </a>
                        </div>
                        <div class="product-text">
                            <div class="star-review">
                                <?php
                                $rating = $product['avg_rating'];
                                for ($j = 1; $j <= 5; $j++): ?>
                                    <i class="bx <?php echo $j <= $rating ? 'bxs-star active' : 'bx-star'; ?>"></i>
                                <?php endfor; ?>
                            </div>
                            <a href="public/pages/product.php?productId=<?php echo htmlspecialchars($product['productId']); ?>">
                                <h4><?php echo htmlspecialchars($product['name']); ?></h4>
                                <p><?php echo htmlspecialchars($product['description']); ?></p>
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
    </section>

    <!----------- Hot Deals -------------->
    <section class="hot-deals">
        <div class="section-title">
            <div class="title">
                <h3>Hot Deals</h3>
                <img src="public/assets/icons/flame.png" class="title-icon">
            </div>
            <a href="public/pages/shop.php?filter=hot_deals">
                <p>View all</p>
                <i class='bx bx-chevrons-right'></i>
            </a>
        </div>
        <div class="product-list">
            <?php if (empty($hot_deals)): ?>
                <p>No hot deals available.</p>
            <?php else: ?>
                <?php foreach ($hot_deals as $product): ?>
                    <div class="product">
                        <div class="product-img">
                            <button type="button" class="bookmark-product <?php echo in_array($product['productId'], $bookmarked_products) ? 'active' : ''; ?>" data-product-id="<?php echo htmlspecialchars($product['productId']); ?>">
                                <i class="bx <?php echo in_array($product['productId'], $bookmarked_products) ? 'bxs-heart' : 'bx-heart'; ?>"></i>
                            </button>
                            <a href="public/pages/product.php?productId=<?php echo htmlspecialchars($product['productId']); ?>">
                                <div class="image-prod">
                                    <img src="<?php echo htmlspecialchars($product['imageURL'] ?: './public/assets/images/default-product.png'); ?>" class="lazy-load" alt="<?php echo htmlspecialchars($product['name']); ?>">
                                </div>
                            </a>
                        </div>
                        <div class="product-text">
                            <div class="star-review">
                                <?php
                                $rating = $product['avg_rating'];
                                for ($j = 1; $j <= 5; $j++): ?>
                                    <i class="bx <?php echo $j <= $rating ? 'bxs-star active' : 'bx-star'; ?>"></i>
                                <?php endfor; ?>
                            </div>
                            <a href="public/pages/product.php?productId=<?php echo htmlspecialchars($product['productId']); ?>">
                                <h4><?php echo htmlspecialchars($product['name']); ?></h4>
                                <p><?php echo htmlspecialchars($product['description']); ?></p>
                                <h4 class="price">
                                    ₦<?php echo number_format($product['discountPrice'], 2); ?>
                                    <span class="original-price">₦<?php echo number_format($product['price'], 2); ?></span>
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
    </section>

    <!----------- Recently Viewed -------------->
    <section class="recently-viewed">
        <div class="section-title">
            <div class="title">
                <h3>Recently Viewed</h3>
                <img src="public/assets/icons/eye.png" class="title-icon">
            </div>
            <a href="public/pages/shop.php?filter=recently_viewed">
                <p>View all</p>
                <i class='bx bx-chevrons-right'></i>
            </a>
        </div>
        <div class="product-list">
            <?php if (empty($recently_viewed)): ?>
                <p>No recently viewed products.</p>
            <?php else: ?>
                <?php foreach ($recently_viewed as $product): ?>
                    <div class="product">
                        <div class="product-img">
                            <button type="button" class="bookmark-product <?php echo in_array($product['productId'], $bookmarked_products) ? 'active' : ''; ?>" data-product-id="<?php echo htmlspecialchars($product['productId']); ?>">
                                <i class="bx <?php echo in_array($product['productId'], $bookmarked_products) ? 'bxs-heart' : 'bx-heart'; ?>"></i>
                            </button>
                            <a href="public/pages/product.php?productId=<?php echo htmlspecialchars($product['productId']); ?>">
                                <div class="image-prod">
                                    <img src="<?php echo htmlspecialchars($product['imageURL'] ?: './public/assets/images/default-product.png'); ?>" class="lazy-load" alt="<?php echo htmlspecialchars($product['name']); ?>">
                                </div>
                            </a>
                        </div>
                        <div class="product-text">
                            <div class="star-review">
                                <?php
                                $rating = $product['avg_rating'];
                                for ($j = 1; $j <= 5; $j++): ?>
                                    <i class="bx <?php echo $j <= $rating ? 'bxs-star active' : 'bx-star'; ?>"></i>
                                <?php endfor; ?>
                            </div>
                            <a href="public/pages/product.php?productId=<?php echo htmlspecialchars($product['productId']); ?>">
                                <h4><?php echo htmlspecialchars($product['name']); ?></h4>
                                <p><?php echo htmlspecialchars($product['description']); ?></p>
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
    </section>

    <!----------- Recommended for You -------------->
    <section class="recommended-for-you">
        <div class="section-title">
            <div class="title">
                <h3>Recommended for You</h3>
                <img src="public/assets/icons/star.png" class="title-icon">
            </div>
            <a href="public/pages/shop.php?filter=recommended">
                <p>View all</p>
                <i class='bx bx-chevrons-right'></i>
            </a>
        </div>
        <div class="product-list">
            <?php if (empty($recommended_for_you)): ?>
                <p>No recommendations available.</p>
            <?php else: ?>
                <?php foreach ($recommended_for_you as $product): ?>
                    <div class="product">
                        <div class="product-img">
                            <button type="button" class="bookmark-product <?php echo in_array($product['productId'], $bookmarked_products) ? 'active' : ''; ?>" data-product-id="<?php echo htmlspecialchars($product['productId']); ?>">
                                <i class="bx <?php echo in_array($product['productId'], $bookmarked_products) ? 'bxs-heart' : 'bx-heart'; ?>"></i>
                            </button>
                            <a href="public/pages/product.php?productId=<?php echo htmlspecialchars($product['productId']); ?>">
                                <div class="image-prod">
                                    <img src="<?php echo htmlspecialchars($product['imageURL'] ?: './public/assets/images/default-product.png'); ?>" class="lazy-load" alt="<?php echo htmlspecialchars($product['name']); ?>">
                                </div>
                            </a>
                        </div>
                        <div class="product-text">
                            <div class="star-review">
                                <?php
                                $rating = $product['avg_rating'];
                                for ($j = 1; $j <= 5; $j++): ?>
                                    <i class="bx <?php echo $j <= $rating ? 'bxs-star active' : 'bx-star'; ?>"></i>
                                <?php endfor; ?>
                            </div>
                            <a href="public/pages/product.php?productId=<?php echo htmlspecialchars($product['productId']); ?>">
                                <h4><?php echo htmlspecialchars($product['name']); ?></h4>
                                <p><?php echo htmlspecialchars($product['description']); ?></p>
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
    </section>

    <!----------- Flash Sales -------------->
    <section class="flash-sales">
        <div class="section-title">
            <div class="title">
                <h3>Flash Sales</h3>
                <img src="public/assets/icons/flash.png" class="title-icon">
            </div>
            <a href="public/pages/shop.php?filter=flash_sales">
                <p>View all</p>
                <i class='bx bx-chevrons-right'></i>
            </a>
        </div>
        <div class="product-list">
            <?php if (empty($flash_sales)): ?>
                <p>No flash sales available.</p>
            <?php else: ?>
                <?php foreach ($flash_sales as $product): ?>
                    <div class="product">
                        <div class="product-img">
                            <button type="button" class="bookmark-product <?php echo in_array($product['productId'], $bookmarked_products) ? 'active' : ''; ?>" data-product-id="<?php echo htmlspecialchars($product['productId']); ?>">
                                <i class="bx <?php echo in_array($product['productId'], $bookmarked_products) ? 'bxs-heart' : 'bx-heart'; ?>"></i>
                            </button>
                            <a href="public/pages/product.php?productId=<?php echo htmlspecialchars($product['productId']); ?>">
                                <div class="image-prod">
                                    <img src="<?php echo htmlspecialchars($product['imageURL'] ?: './public/assets/images/default-product.png'); ?>" class="lazy-load" alt="<?php echo htmlspecialchars($product['name']); ?>">
                                </div>
                            </a>
                        </div>
                        <div class="product-text">
                            <div class="star-review">
                                <?php
                                $rating = $product['avg_rating'];
                                for ($j = 1; $j <= 5; $j++): ?>
                                    <i class="bx <?php echo $j <= $rating ? 'bxs-star active' : 'bx-star'; ?>"></i>
                                <?php endfor; ?>
                            </div>
                            <a href="public/pages/product.php?productId=<?php echo htmlspecialchars($product['productId']); ?>">
                                <h4><?php echo htmlspecialchars($product['name']); ?></h4>
                                <p>
                                    <?php
                                    if ($product['dealEndDate']) {
                                        $deal_end = new DateTime($product['dealEndDate']);
                                        echo "Expiry: Valid until " . $deal_end->format('F j, Y H:i') . ".";
                                    } else {
                                        echo htmlspecialchars($product['description']);
                                    }
                                    ?>
                                </p>
                                <h4 class="price">
                                    ₦<?php echo number_format($product['discountPrice'], 2); ?>
                                    <span class="original-price">₦<?php echo number_format($product['price'], 2); ?></span>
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
    </section>

    <!----------- Top-Rated Products -------------->
    <section class="top-rated-products">
        <div class="section-title">
            <div class="title">
                <h3>Top-Rated Products</h3>
                <img src="public/assets/icons/star.png" class="title-icon">
            </div>
            <a href="public/pages/shop.php?filter=top_rated">
                <p>View all</p>
                <i class='bx bx-chevrons-right'></i>
            </a>
        </div>
        <div class="product-list">
            <?php if (empty($top_rated_products)): ?>
                <p>No top-rated products available.</p>
            <?php else: ?>
                <?php foreach ($top_rated_products as $product): ?>
                    <div class="product">
                        <div class="product-img">
                            <button type="button" class="bookmark-product <?php echo in_array($product['productId'], $bookmarked_products) ? 'active' : ''; ?>" data-product-id="<?php echo htmlspecialchars($product['productId']); ?>">
                                <i class="bx <?php echo in_array($product['productId'], $bookmarked_products) ? 'bxs-heart' : 'bx-heart'; ?>"></i>
                            </button>
                            <a href="public/pages/product.php?productId=<?php echo htmlspecialchars($product['productId']); ?>">
                                <div class="image-prod">
                                    <img src="<?php echo htmlspecialchars($product['imageURL'] ?: './public/assets/images/default-product.png'); ?>" class="lazy-load" alt="<?php echo htmlspecialchars($product['name']); ?>">
                                </div>
                            </a>
                        </div>
                        <div class="product-text">
                            <div class="star-review">
                                <?php
                                $rating = $product['avg_rating'];
                                for ($j = 1; $j <= 5; $j++): ?>
                                    <i class="bx <?php echo $j <= $rating ? 'bxs-star active' : 'bx-star'; ?>"></i>
                                <?php endfor; ?>
                            </div>
                            <a href="public/pages/product.php?productId=<?php echo htmlspecialchars($product['productId']); ?>">
                                <h4><?php echo htmlspecialchars($product['name']); ?></h4>
                                <p><?php echo htmlspecialchars($product['description']); ?></p>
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
    </section>

    <!----------- Budget-Friendly Finds -------------->
    <section class="budget-friendly-finds">
        <div class="section-title">
            <div class="title">
                <h3>Budget-Friendly Finds</h3>
                <img src="public/assets/icons/money.png" class="title-icon">
            </div>
            <a href="public/pages/shop.php?filter=budget_friendly">
                <p>View all</p>
                <i class='bx bx-chevrons-right'></i>
            </a>
        </div>
        <div class="product-list">
            <?php if (empty($budget_friendly_products)): ?>
                <p>No budget-friendly products available.</p>
            <?php else: ?>
                <?php foreach ($budget_friendly_products as $product): ?>
                    <div class="product">
                        <div class="product-img">
                            <button type="button" class="bookmark-product <?php echo in_array($product['productId'], $bookmarked_products) ? 'active' : ''; ?>" data-product-id="<?php echo htmlspecialchars($product['productId']); ?>">
                                <i class="bx <?php echo in_array($product['productId'], $bookmarked_products) ? 'bxs-heart' : 'bx-heart'; ?>"></i>
                            </button>
                            <a href="public/pages/product.php?productId=<?php echo htmlspecialchars($product['productId']); ?>">
                                <div class="image-prod">
                                    <img src="<?php echo htmlspecialchars($product['imageURL'] ?: './public/assets/images/default-product.png'); ?>" class="lazy-load" alt="<?php echo htmlspecialchars($product['name']); ?>">
                                </div>
                            </a>
                        </div>
                        <div class="product-text">
                            <div class="star-review">
                                <?php
                                $rating = $product['avg_rating'];
                                for ($j = 1; $j <= 5; $j++): ?>
                                    <i class="bx <?php echo $j <= $rating ? 'bxs-star active' : 'bx-star'; ?>"></i>
                                <?php endfor; ?>
                            </div>
                            <a href="public/pages/product.php?productId=<?php echo htmlspecialchars($product['productId']); ?>">
                                <h4><?php echo htmlspecialchars($product['name']); ?></h4>
                                <p><?php echo htmlspecialchars($product['description']); ?></p>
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
    </section>

    <!----------- Premium Selections -------------->
    <section class="premium-selections">
        <div class="section-title">
            <div class="title">
                <h3>Premium Selections</h3>
                <img src="public/assets/icons/diamond.png" class="title-icon">
            </div>
            <a href="public/pages/shop.php?filter=premium">
                <p>View all</p>
                <i class='bx bx-chevrons-right'></i>
            </a>
        </div>
        <div class="product-list">
            <?php if (empty($premium_selections)): ?>
                <p>No premium selections available.</p>
            <?php else: ?>
                <?php foreach ($premium_selections as $product): ?>
                    <div class="product">
                        <div class="product-img">
                            <button type="button" class="bookmark-product <?php echo in_array($product['productId'], $bookmarked_products) ? 'active' : ''; ?>" data-product-id="<?php echo htmlspecialchars($product['productId']); ?>">
                                <i class="bx <?php echo in_array($product['productId'], $bookmarked_products) ? 'bxs-heart' : 'bx-heart'; ?>"></i>
                            </button>
                            <a href="public/pages/product.php?productId=<?php echo htmlspecialchars($product['productId']); ?>">
                                <div class="image-prod">
                                    <img src="<?php echo htmlspecialchars($product['imageURL'] ?: './public/assets/images/default-product.png'); ?>" class="lazy-load" alt="<?php echo htmlspecialchars($product['name']); ?>">
                                </div>
                            </a>
                        </div>
                        <div class="product-text">
                            <div class="star-review">
                                <?php
                                $rating = $product['avg_rating'];
                                for ($j = 1; $j <= 5; $j++): ?>
                                    <i class="bx <?php echo $j <= $rating ? 'bxs-star active' : 'bx-star'; ?>"></i>
                                <?php endfor; ?>
                            </div>
                            <a href="public/pages/product.php?productId=<?php echo htmlspecialchars($product['productId']); ?>">
                                <h4><?php echo htmlspecialchars($product['name']); ?></h4>
                                <p><?php echo htmlspecialchars($product['description']); ?></p>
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
    </section>

    <!----------- Must-Have Items -------------->
    <section class="must-have-items">
        <div class="section-title">
            <div class="title">
                <h3>Must-Have Items</h3>
                <img src="public/assets/icons/bag.png" class="title-icon">
            </div>
            <a href="public/pages/shop.php?filter=must_have">
                <p>View all</p>
                <i class='bx bx-chevrons-right'></i>
            </a>
        </div>
        <div class="product-list">
            <?php if (empty($must_have_items)): ?>
                <p>No must-have items available.</p>
            <?php else: ?>
                <?php foreach ($must_have_items as $product): ?>
                    <div class="product">
                        <div class="product-img">
                            <button type="button" class="bookmark-product <?php echo in_array($product['productId'], $bookmarked_products) ? 'active' : ''; ?>" data-product-id="<?php echo htmlspecialchars($product['productId']); ?>">
                                <i class="bx <?php echo in_array($product['productId'], $bookmarked_products) ? 'bxs-heart' : 'bx-heart'; ?>"></i>
                            </button>
                            <a href="public/pages/product.php?productId=<?php echo htmlspecialchars($product['productId']); ?>">
                                <div class="image-prod">
                                    <img src="<?php echo htmlspecialchars($product['imageURL'] ?: './public/assets/images/default-product.png'); ?>" class="lazy-load" alt="<?php echo htmlspecialchars($product['name']); ?>">
                                </div>
                            </a>
                        </div>
                        <div class="product-text">
                            <div class="star-review">
                                <?php
                                $rating = $product['avg_rating'];
                                for ($j = 1; $j <= 5; $j++): ?>
                                    <i class="bx <?php echo $j <= $rating ? 'bxs-star active' : 'bx-star'; ?>"></i>
                                <?php endfor; ?>
                            </div>
                            <a href="public/pages/product.php?productId=<?php echo htmlspecialchars($product['productId']); ?>">
                                <h4><?php echo htmlspecialchars($product['name']); ?></h4>
                                <p><?php echo htmlspecialchars($product['description']); ?></p>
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
    </section>

    <!----------- Weekly Highlights -------------->
    <section class="weekly-highlights">
        <div class="section-title">
            <div class="title">
                <h3>Weekly Highlights</h3>
                <img src="public/assets/icons/calendar.png" class="title-icon">
            </div>
            <a href="public/pages/shop.php?filter=weekly_highlights">
                <p>View all</p>
                <i class='bx bx-chevrons-right'></i>
            </a>
        </div>
        <div class="product-list">
            <?php if (empty($weekly_highlights)): ?>
                <p>No weekly highlights available.</p>
            <?php else: ?>
                <?php foreach ($weekly_highlights as $product): ?>
                    <div class="product">
                        <div class="product-img">
                            <button type="button" class="bookmark-product <?php echo in_array($product['productId'], $bookmarked_products) ? 'active' : ''; ?>" data-product-id="<?php echo htmlspecialchars($product['productId']); ?>">
                                <i class="bx <?php echo in_array($product['productId'], $bookmarked_products) ? 'bxs-heart' : 'bx-heart'; ?>"></i>
                            </button>
                            <a href="public/pages/product.php?productId=<?php echo htmlspecialchars($product['productId']); ?>">
                                <div class="image-prod">
                                    <img src="<?php echo htmlspecialchars($product['imageURL'] ?: './public/assets/images/default-product.png'); ?>" class="lazy-load" alt="<?php echo htmlspecialchars($product['name']); ?>">
                                </div>
                            </a>
                        </div>
                        <div class="product-text">
                            <div class="star-review">
                                <?php
                                $rating = $product['avg_rating'];
                                for ($j = 1; $j <= 5; $j++): ?>
                                    <i class="bx <?php echo $j <= $rating ? 'bxs-star active' : 'bx-star'; ?>"></i>
                                <?php endfor; ?>
                            </div>
                            <a href="public/pages/product.php?productId=<?php echo htmlspecialchars($product['productId']); ?>">
                                <h4><?php echo htmlspecialchars($product['name']); ?></h4>
                                <p><?php echo htmlspecialchars($product['description']); ?></p>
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
    </section>

    <!----------- Editor’s Choice -------------->
    <section class="editors-choice">
        <div class="section-title">
            <div class="title">
                <h3>Editor's Choice</h3>
                <img src="public/assets/icons/man.png" class="title-icon">
            </div>
            <a href="public/pages/shop.php?filter=editors_choice">
                <p>View all</p>
                <i class='bx bx-chevrons-right'></i>
            </a>
        </div>
        <div class="product-list">
            <?php if (empty($editors_choice)): ?>
                <p>No editor’s choice products available.</p>
            <?php else: ?>
                <?php foreach ($editors_choice as $product): ?>
                    <div class="product">
                        <div class="product-img">
                        <button type="button" class="bookmark-product <?php echo in_array($product['productId'], $bookmarked_products) ? 'active' : ''; ?>" data-product-id="<?php echo htmlspecialchars($product['productId']); ?>">
                            <i class="bx <?php echo in_array($product['productId'], $bookmarked_products) ? 'bxs-heart' : 'bx-heart'; ?>"></i>
                        </button>
                        <a href="public/pages/product.php?productId=<?php echo htmlspecialchars($product['productId']); ?>">
                            <div class="image-prod">
                                <img src="<?php echo htmlspecialchars($product['imageURL'] ?: './public/assets/images/default-product.png'); ?>" class="lazy-load" alt="<?php echo htmlspecialchars($product['name']); ?>">
                            </div>
                        </a>
                    </div>
                    <div class="product-text">
                        <div class="star-review">
                            <?php
                            $rating = $product['avg_rating'];
                            for ($j = 1; $j <= 5; $j++): ?>
                                <i class="bx <?php echo $j <= $rating ? 'bxs-star active' : 'bx-star'; ?>"></i>
                            <?php endfor; ?>
                        </div>
                        <a href="public/pages/product.php?productId=<?php echo htmlspecialchars($product['productId']); ?>">
                            <h4><?php echo htmlspecialchars($product['name']); ?></h4>
                            <p><?php echo htmlspecialchars($product['description']); ?></p>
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
    </section>

    <!--------------- Footer ----------------->
    <footer class="footer">
        <div class="footer-container">
            <div class="footer-subscribe">
                <h2>Never Miss an Offer!</h2>
                <p>Enter your email below and be the first to discover exclusive deals, special promotions, and the latest product updates.</p>
                <div class="subscribe-form">
                    <i class="bx bx-envelope"></i>
                    <input type="email" placeholder="Enter your email">
                    <button>Subscribe</button>
                </div>
                <div class="customer-support">
                    <h3>Customer Support</h3>
                    <p>Need help? Our team is here to assist you!</p>
                    <p>Email: <a href="mailto:support@offerhub.com">support@offerhub.com</a></p>
                    <p>Phone: <a href="tel:+1234567890">+123-456-7890</a></p>
                    <p>FAQs: Find answers to common questions <a href="#">[Click here]</a></p>
                </div>
            </div>
            <div class="footer-links">
                <h3>Quick Links</h3>
                <ul>
                    <li><a href="index.php">Home</a></li>
                    <li><a href="<?php echo isset($_SESSION['user_id']) ? 'public/pages/profile.php' : 'public/login.php'; ?>">Profile/login</a></li>
                    <li><a href="public/pages/shop.php?filter=featured">Featured Stores</a></li>
                    <li><a href="public/pages/shop.php">All Categories</a></li>
                    <li><a href="public/pages/cart.php">Shopping cart</a></li>
                    <li><a href="public/pages/bookmark.php">My Bookmarks</a></li>
                    <li><a href="public/pages/ticket.php">Support Ticket</a></li>
                    <li><a href="public/pages/privacyPolicy.php">Privacy Policy</a></li>
                    <li><a href="public/pages/termsAndCondition.php">Terms & Conditions</a></li>
                </ul>
            </div>
            <div class="footer-social">
                <h3>Social Media</h3>
                <div class="social-icons">
                    <ul>
                        <li><a href="#"><i class="bx bxl-whatsapp"></i></a></li>
                        <li><a href="#"><i class="bx bxl-facebook"></i></a></li>
                        <li><a href="#"><i class="bx bxl-instagram"></i></a></li>
                        <li><a href="#"><i class="bx bxl-twitter"></i></a></li>
                    </ul>
                </div>
                <h3>Accept Payment</h3>
                <div class="payment-icons">
                    <img src="public/assets/icons/visa.png">
                    <img src="public/assets/icons/paypal.png">
                    <img src="public/assets/icons/master.png">
                </div>
            </div>
        </div>
        <div class="footer-bottom">
            <p>Copyright © 2024 OfferHub. All Rights Reserved.</p>
        </div>
    </footer>

    <script>
        document.addEventListener('DOMContentLoaded', function() {
            // Lazy load images
            const lazyImages = document.querySelectorAll('img.lazy-load');
            const observer = new IntersectionObserver((entries, observer) => {
                entries.forEach(entry => {
                    if (entry.isIntersecting) {
                        const img = entry.target;
                        img.src = img.dataset.src;
                        img.classList.remove('lazy-load');
                        observer.unobserve(img);
                    }
                });
            });
            lazyImages.forEach(img => observer.observe(img));

            document.getElementById('search-btn').addEventListener('click', function() {
                const query = document.getElementById('search-input').value.trim();
                const category = document.getElementById('category-select').value;
                if (query.length === 0 && category.length === 0) return;
                // Redirect to shop.php with search params
                let url = 'public/pages/shop.php?';
                if (query.length > 0) url += 'search=' + encodeURIComponent(query) + '&';
                if (category.length > 0) url += 'category=' + encodeURIComponent(category);
                window.location.href = url;
            });
            // Optional: allow Enter key to trigger search
            document.getElementById('search-input').addEventListener('keydown', function(e) {
                if (e.key === 'Enter') {
                    document.getElementById('search-btn').click();
                }
            });

            // Countdown timer for Today's Deals
            <?php if ($deal_end_date): ?>
            const dealEndDate = new Date('<?php echo date('Y-m-d\TH:i:s', strtotime($deal_end_date)); ?>');

            function updateCountdown() {
                const now = new Date();
                const timeLeft = dealEndDate - now;

                if (timeLeft <= 0) {
                    document.getElementById('countdown').innerText = "Deal Ended";
                    document.querySelector('.today-deals').style.display = 'none';
                    return;
                }

                const days = Math.floor(timeLeft / (1000 * 60 * 60 * 24));
                const hours = Math.floor((timeLeft % (1000 * 60 * 60 * 24)) / (1000 * 60 * 60));
                const minutes = Math.floor((timeLeft % (1000 * 60 * 60)) / (1000 * 60));
                const seconds = Math.floor((timeLeft % (1000 * 60)) / 1000);

                document.getElementById('countdown').innerText = `${days}d ${hours}h ${minutes}m ${seconds}s`;
            }

            setInterval(updateCountdown, 1000);
            updateCountdown();
            <?php else: ?>
            document.getElementById('countdown')?.innerText = "No active deals";
            <?php endif; ?>
        });
    </script>
</body>
</html>