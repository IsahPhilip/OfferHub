<?php
session_start();
require __DIR__ . '/../../config/config.php';

// Function to fetch categories with optional parentId or name filter
function getCategories($conn, $parentId = null, $categoryName = null) {
    $query = "SELECT categoryId, parentId, categoryName, Description, categoryImg 
              FROM categories 
              WHERE 1=1" . ($parentId !== null ? " AND parentId = ?" : "") . ($categoryName !== null ? " AND categoryName = ?" : "") . " 
              ORDER BY categoryName ASC";
    $stmt = mysqli_prepare($conn, $query);
    $bindTypes = '';
    $bindParams = [];
    if ($parentId !== null) {
        $bindTypes .= 'i';
        $bindParams[] = $parentId;
    }
    if ($categoryName !== null) {
        $bindTypes .= 's';
        $bindParams[] = $categoryName;
    }
    if ($bindTypes) {
        mysqli_stmt_bind_param($stmt, $bindTypes, ...$bindParams);
    }
    mysqli_stmt_execute($stmt);
    $result = mysqli_stmt_get_result($stmt);
    $categories = mysqli_fetch_all($result, MYSQLI_ASSOC);
    mysqli_stmt_close($stmt);
    return $categories;
}

// Function to check if a category has children
function hasChildren($conn, $categoryId) {
    $query = "SELECT COUNT(*) as count FROM categories WHERE parentId = ?";
    $stmt = mysqli_prepare($conn, $query);
    mysqli_stmt_bind_param($stmt, "i", $categoryId);
    mysqli_stmt_execute($stmt);
    $result = mysqli_fetch_assoc(mysqli_stmt_get_result($stmt));
    mysqli_stmt_close($stmt);
    return $result['count'] > 0;
}

// Function to get all descendant category IDs (including the given category)
function getDescendantCategoryIds($conn, $categoryId) {
    $ids = [$categoryId];
    $queue = [$categoryId];
    while (!empty($queue)) {
        $currentId = array_shift($queue);
        $children = getCategories($conn, $currentId);
        foreach ($children as $child) {
            $ids[] = $child['categoryId'];
            $queue[] = $child['categoryId'];
        }
    }
    return $ids;
}

// Get URL parameters
$selectedCategoryName = isset($_GET['categoryName']) ? trim($_GET['categoryName']) : null;
$filter = isset($_GET['filter']) ? trim($_GET['filter']) : null;
$search = isset($_GET['search']) ? trim($_GET['search']) : '';

$categoryParam = isset($_GET['category']) ? trim($_GET['category']) : null;
if ($categoryParam && !$selectedCategoryName) {
    $selectedCategoryName = $categoryParam;
}
$error_message = '';
$no_results = false;
$related_products = [];
$selectedCategoryId = null;

// Fetch category ID for categoryName
if ($selectedCategoryName) {
    $category = getCategories($conn, null, $selectedCategoryName);
    if ($category) {
        $selectedCategoryId = $category[0]['categoryId'];
    } else {
        $error_message = 'Invalid category selected.';
        $selectedCategoryName = null;
    }
}

// Fetch all top-level categories
$topLevelCategories = getCategories($conn);

// Fetch categories to display (either top-level or children of selected category)
$displayCategories = $topLevelCategories;
if ($selectedCategoryId && !$filter && !$search) {
    $displayCategories = getCategories($conn, $selectedCategoryId);
}

// Fetch bookmarked product IDs
$userId = isset($_SESSION['user_id']) ? intval($_SESSION['user_id']) : null;
$bookmarked_product_ids = [];
if ($userId) {
    $bookmark_query = "SELECT productId FROM bookmarks WHERE userId = ?";
    $stmt = mysqli_prepare($conn, $bookmark_query);
    mysqli_stmt_bind_param($stmt, "i", $userId);
    mysqli_stmt_execute($stmt);
    $bookmark_result = mysqli_stmt_get_result($stmt);
    while ($row = mysqli_fetch_assoc($bookmark_result)) {
        $bookmarked_product_ids[] = $row['productId'];
    }
    mysqli_stmt_close($stmt);
}

// Fetch products based on category, filter, and search
$products = [];
$pagination = '';
$whereClauses = [];
$bindParams = [];
$bindTypes = '';
$joinClauses = [];
$filterTitle = 'All Products';

if ($search !== '') {
    $search = '%' . mysqli_real_escape_string($conn, $search) . '%';
    $whereClauses[] = "p.name LIKE ?";
    $bindParams[] = $search;
    $bindTypes .= 's';
    $filterTitle = "Search Results for \"" . htmlspecialchars(substr($search, 1, -1)) . "\"";
}

if ($selectedCategoryId && !$filter && !$search) {
    $categoryIds = getDescendantCategoryIds($conn, $selectedCategoryId);
    $placeholders = implode(',', array_fill(0, count($categoryIds), '?'));
    $whereClauses[] = "p.categoryId IN ($placeholders)";
    $bindParams = array_merge($bindParams, $categoryIds);
    $bindTypes .= str_repeat('i', count($categoryIds));
}

$valid_filters = [
    'trending', 'best_selling', 'top_picks', 'limited_offers', 'customer_favorites',
    'seasonal', 'exclusive', 'hot_deals', 'recently_viewed', 'recommended',
    'flash_sales', 'top_rated', 'budget_friendly', 'premium', 'new_arrivals', 'must_have', 'weekly_highlights',
    'editors_choice', 'featured', 'nearby_deals'
];

if ($filter && in_array($filter, $valid_filters)) {
    switch ($filter) {
        case 'trending':
            $whereClauses[] = "p.views > 0";
            $orderBy = "ORDER BY p.views DESC, p.totalSold DESC";
            $filterTitle = 'Trending Products';
            break;
        case 'best_selling':
            $whereClauses[] = "p.totalSold > 0";
            $orderBy = "ORDER BY p.totalSold DESC";
            $filterTitle = 'Best Sellers';
            break;
        case 'top_picks':
            $orderBy = "ORDER BY p.totalSold DESC";
            $filterTitle = 'Top Picks for You';
            break;
        case 'limited_offers':
            $whereClauses[] = "p.discountPrice IS NOT NULL AND p.discountPrice < p.price AND p.dealEndDate >= NOW()";
            $orderBy = "ORDER BY p.dealEndDate ASC";
            $filterTitle = 'Limited Time Offers';
            break;
        case 'customer_favorites':
            $joinClauses[] = "LEFT JOIN (SELECT productId, COALESCE(AVG(rating), 0) as avgRating 
                              FROM reviews 
                              GROUP BY productId 
                              HAVING avgRating >= 4) pr ON p.productId = pr.productId";
            $whereClauses[] = "pr.avgRating IS NOT NULL";
            $orderBy = "ORDER BY pr.avgRating DESC";
            $filterTitle = 'Customer Favorites';
            break;
        case 'seasonal':
            $whereClauses[] = "p.season IS NOT NULL";
            $orderBy = "ORDER BY p.totalSold DESC";
            $filterTitle = 'Seasonal Specials';
            break;
        case 'exclusive':
            $whereClauses[] = "p.isExclusive = 1";
            $orderBy = "ORDER BY p.totalSold DESC";
            $filterTitle = 'Exclusive Products';
            break;
        case 'hot_deals':
            $whereClauses[] = "p.discountPrice IS NOT NULL AND p.discountPrice < p.price";
            $orderBy = "ORDER BY (p.price - p.discountPrice) / p.price DESC";
            $filterTitle = 'Hot Deals';
            break;
        case 'recently_viewed':
            if ($userId) {
                $joinClauses[] = "INNER JOIN recently_viewed rv ON p.productId = rv.productId AND rv.userId = ?";
                $bindParams[] = $userId;
                $bindTypes .= 'i';
            } else {
                $whereClauses[] = "FALSE";
            }
            $orderBy = "ORDER BY rv.viewedAt DESC";
            $filterTitle = 'Recently Viewed';
            break;
        case 'recommended':
            if ($userId) {
                $joinClauses[] = "INNER JOIN user_preferences up ON p.categoryId = up.categoryId AND up.userId = ?";
                $bindParams[] = $userId;
                $bindTypes .= 'i';
            } else {
                $whereClauses[] = "p.isFeatured = 1";
            }
            $orderBy = "ORDER BY p.totalSold DESC, p.views DESC";
            $filterTitle = 'Recommended for You';
            break;
        case 'flash_sales':
            $whereClauses[] = "p.discountPrice IS NOT NULL AND p.discountPrice < p.price AND p.dealEndDate >= NOW() AND p.dealEndDate <= DATE_ADD(NOW(), INTERVAL 24 HOUR)";
            $orderBy = "ORDER BY p.dealEndDate ASC";
            $filterTitle = 'Flash Sales';
            break;
        case 'top_rated':
            $joinClauses[] = "LEFT JOIN (SELECT productId, COALESCE(AVG(rating), 0) as avgRating 
                              FROM reviews 
                              GROUP BY productId) pr ON p.productId = pr.productId";
            $whereClauses[] = "pr.avgRating >= 4.5";
            $orderBy = "ORDER BY pr.avgRating DESC";
            $filterTitle = 'Top-Rated Products';
            break;
        case 'budget_friendly':
            $whereClauses[] = "COALESCE(p.discountPrice, p.price) <= 5000";
            $orderBy = "ORDER BY COALESCE(p.discountPrice, p.price) ASC";
            $filterTitle = 'Budget-Friendly Finds';
            break;
        case 'premium':
            $whereClauses[] = "COALESCE(p.discountPrice, p.price) >= 50000";
            $orderBy = "ORDER BY COALESCE(p.discountPrice, p.price) DESC";
            $filterTitle = 'Premium Selections';
            break;
        case 'must_have':
            $joinClauses[] = "LEFT JOIN (SELECT productId, COALESCE(AVG(rating), 0) as avgRating 
                              FROM reviews 
                              GROUP BY productId) pr ON p.productId = pr.productId";
            $whereClauses[] = "p.stock > 0 AND (pr.avgRating >= 4 OR p.isFeatured = 1 OR p.isEditorChoice = 1)";
            $orderBy = "ORDER BY pr.avgRating DESC, p.totalSold DESC";
            $filterTitle = 'Must-Have Items';
            break;
        case 'weekly_highlights':
            $joinClauses[] = "LEFT JOIN (SELECT productId, COALESCE(AVG(rating), 0) as avgRating 
                              FROM reviews 
                              GROUP BY productId) pr ON p.productId = pr.productId";
            $whereClauses[] = "p.createdAt >= DATE_SUB(NOW(), INTERVAL 7 DAY)";
            $orderBy = "ORDER BY pr.avgRating DESC, p.createdAt DESC";
            $filterTitle = 'Weekly Highlights';
            break;
        case 'editors_choice':
            $whereClauses[] = "p.isEditorChoice = 1";
            $orderBy = "ORDER BY p.totalSold DESC";
            $filterTitle = 'Editor’s Choice';
            break;
        case 'featured':
            $whereClauses[] = "p.isFeatured = 1";
            $orderBy = "ORDER BY p.createdAt DESC";
            $filterTitle = 'Featured Products';
            break;
        case 'best_sellers':
            $whereClauses[] = "p.totalSold > 0";
            $orderBy = "ORDER BY p.totalSold DESC";
            $filterTitle = 'Best Sellers';
            break;
        case 'new_arrivals':
            $orderBy = "ORDER BY p.createdAt DESC";
            $filterTitle = 'New Arrivals';
            break;
        case 'shop_by_category':
            $orderBy = "ORDER BY p.name ASC";
            $filterTitle = 'Shop by Category';
            break;
        default:
            $orderBy = "ORDER BY p.name ASC";
            break;
    }
}

if (!isset($orderBy)) {
    $orderBy = "ORDER BY p.name ASC";
}

// Build SQL query for main products
$whereClause = !empty($whereClauses) ? 'WHERE ' . implode(' AND ', $whereClauses) : '';
$joinClause = !empty($joinClauses) ? implode(' ', $joinClauses) : '';

// Pagination setup
$productsPerPage = 12;
$currentPage = isset($_GET['page']) && is_numeric($_GET['page']) ? max(1, intval($_GET['page'])) : 1;
$offset = ($currentPage - 1) * $productsPerPage;

// Count total products
$countQuery = "SELECT COUNT(DISTINCT p.productId) as total 
               FROM products p 
               $joinClause 
               $whereClause";
$stmt = mysqli_prepare($conn, $countQuery);
if (!$stmt) {
    error_log('Count query prepare failed: ' . mysqli_error($conn));
    $error_message = 'Database error occurred.';
} else {
    if (!empty($bindParams)) {
        mysqli_stmt_bind_param($stmt, $bindTypes, ...$bindParams);
    }
    mysqli_stmt_execute($stmt);
    $totalProducts = mysqli_fetch_assoc(mysqli_stmt_get_result($stmt))['total'];
    mysqli_stmt_close($stmt);
}

// Fetch main products
$productQuery = "
    SELECT p.productId, p.name, p.description, p.price, p.discountPrice, p.stock, 
           pi.imageURL, COALESCE(AVG(pr.rating), 0) as avg_rating, p.categoryId
    FROM products p 
    LEFT JOIN product_images pi ON p.productId = pi.productId AND pi.isMain = 1 
    LEFT JOIN reviews pr ON p.productId = pr.productId
    $joinClause 
    $whereClause 
    GROUP BY p.productId, p.name, p.description, p.price, p.discountPrice, p.stock, pi.imageURL, p.categoryId
    $orderBy 
    LIMIT ? OFFSET ?";
$bindParams = array_merge($bindParams, [$productsPerPage, $offset]);
$bindTypes .= 'ii';

$stmt = mysqli_prepare($conn, $productQuery);
if (!$stmt) {
    error_log('Product query prepare failed: ' . mysqli_error($conn));
    $error_message = 'Database error occurred.';
} else {
    mysqli_stmt_bind_param($stmt, $bindTypes, ...$bindParams);
    mysqli_stmt_execute($stmt);
    $products = mysqli_fetch_all(mysqli_stmt_get_result($stmt), MYSQLI_ASSOC);
    mysqli_stmt_close($stmt);
    $no_results = empty($products) && ($search || $selectedCategoryId || $filter);
}

// Fetch related products for search
if ($search && !empty($products)) {
    $categoryIds = array_unique(array_column($products, 'categoryId'));
    if (!empty($categoryIds)) {
        $placeholders = implode(',', array_fill(0, count($categoryIds), '?'));
        $relatedQuery = "
            SELECT p.productId, p.name, p.description, p.price, p.discountPrice, p.stock, 
                   pi.imageURL, COALESCE(AVG(pr.rating), 0) as avg_rating
            FROM products p 
            LEFT JOIN product_images pi ON p.productId = pi.productId AND pi.isMain = 1 
            LEFT JOIN reviews pr ON p.productId = pr.productId
            WHERE p.categoryId IN ($placeholders) 
            AND p.productId NOT IN (" . implode(',', array_fill(0, count(array_column($products, 'productId')), '?')) . ")
            GROUP BY p.productId, p.name, p.description, p.price, p.discountPrice, p.stock, pi.imageURL
            ORDER BY p.totalSold DESC 
            LIMIT 4";
        $stmt = mysqli_prepare($conn, $relatedQuery);
        $relatedParams = array_merge($categoryIds, array_column($products, 'productId'));
        $relatedTypes = str_repeat('i', count($categoryIds) + count($products));
        mysqli_stmt_bind_param($stmt, $relatedTypes, ...$relatedParams);
        mysqli_stmt_execute($stmt);
        $related_products = mysqli_fetch_all(mysqli_stmt_get_result($stmt), MYSQLI_ASSOC);
        mysqli_stmt_close($stmt);
    }
}

// Generate pagination links
$totalPages = $totalProducts ? ceil($totalProducts / $productsPerPage) : 1;
$pagination = '<div class="pagination">';
$queryParams = [];
if ($selectedCategoryName) {
    $queryParams['categoryName'] = $selectedCategoryName;
}
if ($filter) {
    $queryParams['filter'] = $filter;
}
if ($search) {
    $queryParams['search'] = $search;
}
$baseUrl = 'shop.php?' . http_build_query($queryParams);
if ($currentPage > 1) {
    $pagination .= '<a href="' . $baseUrl . '&page=' . ($currentPage - 1) . '">Previous</a>';
}
for ($i = 1; $i <= $totalPages; $i++) {
    $pagination .= '<a href="' . $baseUrl . '&page=' . $i . '"' . ($i == $currentPage ? ' class="active"' : '') . '>' . $i . '</a>';
}
if ($currentPage < $totalPages) {
    $pagination .= '<a href="' . $baseUrl . '&page=' . ($currentPage + 1) . '">Next</a>';
}
$pagination .= '</div>';

// Breadcrumb navigation
$breadcrumbs = [['categoryName' => 'Home', 'categoryId' => null]];
if ($selectedCategoryName && !$filter && !$search) {
    $currentId = $selectedCategoryId;
    while ($currentId) {
        $query = "SELECT categoryId, parentId, categoryName FROM categories WHERE categoryId = ?";
        $stmt = mysqli_prepare($conn, $query);
        mysqli_stmt_bind_param($stmt, "i", $currentId);
        mysqli_stmt_execute($stmt);
        $category = mysqli_fetch_assoc(mysqli_stmt_get_result($stmt));
        mysqli_stmt_close($stmt);
        if ($category) {
            $breadcrumbs[] = ['categoryName' => $category['categoryName'], 'categoryId' => $category['categoryId']];
            $currentId = $category['parentId'];
        } else {
            $currentId = null;
        }
    }
    $breadcrumbs = array_reverse($breadcrumbs);
}
if ($filter) {
    $breadcrumbs[] = ['categoryName' => $filterTitle, 'categoryId' => null];
}
if ($search) {
    $breadcrumbs[] = ['categoryName' => $filterTitle, 'categoryId' => null];
}
?>

<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Shop - OfferHub</title>
    <link rel="stylesheet" href="../../public/assets/css/style.css">
    <link rel="stylesheet" href="../../public/assets/css/shop.css">
    <link href="https://unpkg.com/boxicons@2.1.4/css/boxicons.min.css" rel="stylesheet">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.0.0/css/all.min.css">
    <style>
        .category-grid {
            display: grid;
            grid-template-columns: repeat(auto-fill, minmax(150px, 1fr));
            gap: 20px;
            margin: 2rem 0;
        }
        .category-card {
            background: #fff;
            border-radius: 8px;
            padding: 0.5rem;
            box-shadow: 0 2px 8px rgba(0, 0, 0, 0.1);
            text-align: center;
        }
        .category-card a {
            color: #333;
            text-decoration: none;
            display: block;
        }
        .category-img {
            width: 100%;
            height: 120px;
            border-radius: 5px;
            overflow: hidden;
        }
        .category-img img {
            width: 100%;
            height: 100%;
            object-fit: cover;
        }
        .category-card h3 {
            font-size: 14px;
            margin: 0.5rem 0 0;
        }
        .pagination {
            text-align: center;
            margin: 2rem 0;
        }
        .pagination a {
            display: inline-block;
            padding: 8px 12px;
            margin: 0 4px;
            background: #f8f9fa;
            color: #333;
            text-decoration: none;
            border-radius: 4px;
            font-size: 14px;
        }
        .pagination a.active, .pagination a:hover {
            background: #FF7811;
            color: #fff;
        }
        .alert {
            margin: 1rem 0;
        }
        .no-results {
            text-align: center;
            color: #666;
            font-size: 16px;
            margin: 2rem 0;
        }
        .related-products {
            margin-top: 2rem;
        }
        .related-products h2 {
            font-size: 1.5em;
            margin-bottom: 1rem;
        }
    </style>
</head>
<body>
    <?php require __DIR__ . '../../components/header.php'; ?>
    <?php require __DIR__ . '/../../functions/alert.php'; ?>

    <div class="container">
        <div class="container-header">
            <div class="breadcrumb">
                <?php foreach ($breadcrumbs as $index => $breadcrumb): ?>
                    <?php if ($index < count($breadcrumbs) - 1): ?>
                        <a href="<?php echo $breadcrumb['categoryId'] ? 'shop.php?categoryName=' . urlencode($breadcrumb['categoryName']) : '../../index.php'; ?>">
                            <?php echo htmlspecialchars($breadcrumb['categoryName']); ?>
                        </a> <span> > </span>
                    <?php else: ?>
                        <span><?php echo htmlspecialchars($breadcrumb['categoryName']); ?></span>
                    <?php endif; ?>
                <?php endforeach; ?>
            </div>
        </div>

        <?php if ($error_message): ?>
            <div class="alert error">
                <div class="alert-icon error-icon">
                    <img src="../assets/icons/error.png">
                </div>
                <button class="close-alert"><i class="bx bx-x"></i></button>
                <div class="alert-info">
                    <h4 class="alert-status">Error</h4>
                    <p class="alert-message"><?php echo htmlspecialchars($error_message); ?></p>
                </div>
            </div>
        <?php endif; ?>

        <!-- Category Cards -->
        <?php if (!$filter && !$search && !empty($displayCategories)): ?>
            <h2><?php echo $selectedCategoryName ? 'Sub-Categories' : 'Shop by Category'; ?></h2>
            <div class="category-grid">
                <?php foreach ($displayCategories as $category): ?>
                    <div class="category-card">
                        <a href="?categoryName=<?php echo urlencode($category['categoryName']); ?>">
                            <div class="category-img">
                                <img src="<?php echo htmlspecialchars($category['categoryImg'] ? '../../' . $category['categoryImg'] : '../assets/images/default.png'); ?>" alt="<?php echo htmlspecialchars($category['categoryName']); ?>">
                            </div>
                            <h3><?php echo htmlspecialchars($category['categoryName']); ?></h3>
                        </a>
                    </div>
                <?php endforeach; ?>
            </div>
        <?php endif; ?>
        
        <!-- Shop by Category Section -->
        <?php if ($filter === 'shop_by_category' && !$search): ?>
            <?php foreach ($topLevelCategories as $category): ?>
                <?php
                $categoryIds = getDescendantCategoryIds($conn, $category['categoryId']);
                $placeholders = implode(',', array_fill(0, count($categoryIds), '?'));
                $query = "SELECT p.productId, p.name, p.description, p.price, p.discountPrice, p.stock, pi.imageURL, COALESCE(AVG(pr.rating), 0) as avg_rating FROM products p LEFT JOIN product_images pi ON p.productId = pi.productId AND pi.isMain = 1 LEFT JOIN reviews pr ON p.productId = pr.productId WHERE p.categoryId IN ($placeholders) GROUP BY p.productId, p.name, p.description, p.price, p.discountPrice, p.stock, pi.imageURL ORDER BY p.totalSold DESC LIMIT 4";
                $stmt = mysqli_prepare($conn, $query);
                if ($stmt) {
                    mysqli_stmt_bind_param($stmt, str_repeat('i', count($categoryIds)), ...$categoryIds);
                    mysqli_stmt_execute($stmt);
                    $categoryProducts = mysqli_fetch_all(mysqli_stmt_get_result($stmt), MYSQLI_ASSOC);
                    mysqli_stmt_close($stmt);
                } else {
                    $categoryProducts = [];
                }
                ?>
                <?php if (!empty($categoryProducts)): ?>
                    <div class="category-section">
                        <h2><?php echo htmlspecialchars($category['categoryName']); ?></h2>
                        <div class="product-list">
                            <?php foreach ($categoryProducts as $product): ?>
                                <div class="product">
                                    <div class="product-img">
                                        <button type="button" class="bookmark-product <?php echo in_array($product['productId'], $bookmarked_product_ids) ? 'active' : ''; ?>" data-product-id="<?php echo htmlspecialchars($product['productId']); ?>">
                                            <i class="bx <?php echo in_array($product['productId'], $bookmarked_product_ids) ? 'bxs-heart' : 'bx-heart'; ?>"></i>
                                        </button>
                                        <a href="product.php?productId=<?php echo htmlspecialchars($product['productId']); ?>">
                                            <div class="image-prod">
                                                <img src="<?php echo htmlspecialchars($product['imageURL'] ? '../../' . $product['imageURL'] : '../assets/images/default.png'); ?>" alt="<?php echo htmlspecialchars($product['name']); ?>">
                                            </div>
                                        </a>
                                    </div>
                                    <div class="product-text">
                                        <div class="star-review">
                                            <?php
                                            $rating = round($product['avg_rating']);
                                            for ($i = 1; $i <= 5; $i++): ?>
                                                <i class="bx <?php echo $i <= $rating ? 'bxs-star active' : 'bx-star'; ?>"></i>
                                            <?php endfor; ?>
                                        </div>
                                        <a href="product.php?productId=<?php echo htmlspecialchars($product['productId']); ?>">
                                            <h4><?php echo htmlspecialchars($product['name']); ?></h4>
                                            <p><?php echo htmlspecialchars($product['description']); ?></p>
                                            <h4 class="price">
                                                <?php if (!empty($product['discountPrice']) && $product['discountPrice'] < $product['price']): ?>
                                                    ₦<?php echo number_format($product['discountPrice'], 2); ?>
                                                    <span class="original-price">₦<?php echo number_format($product['price'], 2); ?></span>
                                                <?php else: ?>
                                                    ₦<?php echo number_format($product['price'], 2); ?>
                                                <?php endif; ?>
                                            </h4>
                                        </a>
                                    </div>
                                    <div class="product-btn">
                                        <button class="add-to-cart-btn" data-product-id="<?php echo htmlspecialchars($product['productId']); ?>" <?php echo $product['stock'] <= 0 ? 'disabled' : ''; ?>>Add to Cart</button>
                                    </div>
                                </div>
                            <?php endforeach; ?>
                        </div>
                        <a href="?categoryName=<?php echo urlencode($category['categoryName']); ?>">View All in <?php echo htmlspecialchars($category['categoryName']); ?></a>
                    </div>
                <?php endif; ?>
            <?php endforeach; ?>
        <?php endif; ?>
        
        <!-- Product Grid -->
        <?php if ($filter !== 'shop_by_category' || $search): ?>
            <h2 class="filter-title"><?php echo htmlspecialchars($filterTitle); ?></h2>
            <?php if ($no_results): ?>
                <p class="no-results">No products match your search criteria.</p>
            <?php else: ?>
                <div class="product-list">
                    <?php foreach ($products as $product): ?>
                        <div class="product">
                            <div class="product-img">
                                <button type="button" class="bookmark-product <?php echo in_array($product['productId'], $bookmarked_product_ids) ? 'active' : ''; ?>" data-product-id="<?php echo htmlspecialchars($product['productId']); ?>">
                                    <i class="bx <?php echo in_array($product['productId'], $bookmarked_product_ids) ? 'bxs-heart' : 'bx-heart'; ?>"></i>
                                </button>
                                <a href="product.php?productId=<?php echo htmlspecialchars($product['productId']); ?>">
                                    <div class="image-prod">
                                        <img src="<?php echo htmlspecialchars($product['imageURL'] ? '../../' . $product['imageURL'] : '../assets/images/default.png'); ?>" alt="<?php echo htmlspecialchars($product['name']); ?>">
                                    </div>
                                </a>
                            </div>
                            <div class="product-text">
                                <div class="star-review">
                                    <?php
                                    $rating = round($product['avg_rating']);
                                    for ($i = 1; $i <= 5; $i++): ?>
                                        <i class="bx <?php echo $i <= $rating ? 'bxs-star active' : 'bx-star'; ?>"></i>
                                    <?php endfor; ?>
                                </div>
                                <a href="product.php?productId=<?php echo htmlspecialchars($product['productId']); ?>">
                                    <h4><?php echo htmlspecialchars($product['name']); ?></h4>
                                    <p><?php echo htmlspecialchars($product['description']); ?></p>
                                    <h4 class="price">
                                        <?php if (!empty($product['discountPrice']) && $product['discountPrice'] < $product['price']): ?>
                                            ₦<?php echo number_format($product['discountPrice'], 2); ?>
                                            <span class="original-price">₦<?php echo number_format($product['price'], 2); ?></span>
                                        <?php else: ?>
                                            ₦<?php echo number_format($product['price'], 2); ?>
                                        <?php endif; ?>
                                    </h4>
                                </a>
                            </div>
                            <div class="product-btn">
                                <button class="add-to-cart-btn" data-product-id="<?php echo htmlspecialchars($product['productId']); ?>" <?php echo $product['stock'] <= 0 ? 'disabled' : ''; ?>>Add to Cart</button>
                            </div>
                        </div>
                    <?php endforeach; ?>
                </div>
                <?php if ($search && !empty($related_products)): ?>
                    <div class="related-products">
                        <h2>Related Products</h2>
                        <div class="product-list">
                            <?php foreach ($related_products as $product): ?>
                                <div class="product">
                                    <div class="product-img">
                                        <button type="button" class="bookmark-product <?php echo in_array($product['productId'], $bookmarked_product_ids) ? 'active' : ''; ?>" data-product-id="<?php echo htmlspecialchars($product['productId']); ?>">
                                            <i class="bx <?php echo in_array($product['productId'], $bookmarked_product_ids) ? 'bxs-heart' : 'bx-heart'; ?>"></i>
                                        </button>
                                        <a href="product.php?productId=<?php echo htmlspecialchars($product['productId']); ?>">
                                            <div class="image-prod">
                                                <img src="<?php echo htmlspecialchars($product['imageURL'] ? '../../' . $product['imageURL'] : '../assets/images/default.png'); ?>" alt="<?php echo htmlspecialchars($product['name']); ?>">
                                            </div>
                                        </a>
                                    </div>
                                    <div class="product-text">
                                        <div class="star-review">
                                            <?php
                                            $rating = round($product['avg_rating']);
                                            for ($i = 1; $i <= 5; $i++): ?>
                                                <i class="bx <?php echo $i <= $rating ? 'bxs-star active' : 'bx-star'; ?>"></i>
                                            <?php endfor; ?>
                                        </div>
                                        <a href="product.php?productId=<?php echo htmlspecialchars($product['productId']); ?>">
                                            <h4><?php echo htmlspecialchars($product['name']); ?></h4>
                                            <p><?php echo htmlspecialchars($product['description']); ?></p>
                                            <h4 class="price">
                                                <?php if (!empty($product['discountPrice']) && $product['discountPrice'] < $product['price']): ?>
                                                    ₦<?php echo number_format($product['discountPrice'], 2); ?>
                                                    <span class="original-price">₦<?php echo number_format($product['price'], 2); ?></span>
                                                <?php else: ?>
                                                    ₦<?php echo number_format($product['price'], 2); ?>
                                                <?php endif; ?>
                                            </h4>
                                        </a>
                                    </div>
                                    <div class="product-btn">
                                        <button class="add-to-cart-btn" data-product-id="<?php echo htmlspecialchars($product['productId']); ?>" <?php echo $product['stock'] <= 0 ? 'disabled' : ''; ?>>Add to Cart</button>
                                    </div>
                                </div>
                            <?php endforeach; ?>
                        </div>
                    </div>
                <?php endif; ?>
                <?php echo $pagination; ?>
            <?php endif; ?>
        <?php endif; ?>
    </div>
    
    <?php require __DIR__ . '../../components/footer.php'; ?>
    
    <script>
    document.addEventListener('DOMContentLoaded', function() {
        // Handle bookmark toggle
        document.querySelectorAll('.bookmark-product').forEach(bookmarkButton => {
            bookmarkButton.addEventListener('click', async function () {

                const productId = bookmarkButton.dataset.productId;
                const isActive = bookmarkButton.classList.contains('active');
                const action = isActive ? 'remove' : 'add';

                if (!productId || (action !== 'add' && action !== 'remove')) {
                    showAlert('Invalid bookmark request');
                    return;
                }

                try {
                    const response = await fetch('../functions/toggle_bookmark.php', {
                        method: 'POST',
                        headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
                        body: `productId=${encodeURIComponent(productId)}&action=${encodeURIComponent(action)}`
                    });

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

        // Handle Add to Cart
        document.querySelectorAll('.add-to-cart-btn').forEach(button => {
            button.addEventListener('click', async function(e) {
                e.preventDefault();

                const productId = button.dataset.productId;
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
                    console.error('Add to cart error:', error);
                    showAlert('error', 'Error', 'An unexpected error occurred. Please try again.');
                } finally {
                    button.disabled = false;
                    button.innerText = originalText;
                }
            });
        });
    });
    </script>
</body>
</html>