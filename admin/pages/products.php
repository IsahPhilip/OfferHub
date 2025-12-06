<?php
session_start();
require_once __DIR__ . '/../middleware/auth.php';
require_once __DIR__ . '/../functions/permissions.php';
require_once __DIR__ . '/../../functions/alert_helper.php';
require_once __DIR__ . '/../../config/config.php';

// Restrict to users with manage_products permission or superadmin
if (!isSuperAdmin() && !hasPermission('manage_products') && !hasPermission('view_products')) {
    setAlert('error', 'Permission Denied', 'You do not have permission to access this page.');
    header('Location: dashboard.php');
    exit;
}
// Database connection (assumed from config.php)
global $conn;

// Pagination settings
$perPage = 5;
$page = isset($_GET['page']) ? max(1, (int)$_GET['page']) : 1;
$offset = ($page - 1) * $perPage;

// Search query
$search = isset($_GET['search']) ? mysqli_real_escape_string($conn, trim($_GET['search'])) : '';

// Sorting
$sortColumn = isset($_GET['sort']) ? $_GET['sort'] : 'createdAt';
$sortOrder = isset($_GET['order']) && $_GET['order'] === 'asc' ? 'ASC' : 'DESC';
$validColumns = ['productId', 'name', 'price', 'stock', 'createdAt'];
$sortColumn = in_array($sortColumn, $validColumns) ? $sortColumn : 'createdAt';

// Fetch product metrics
$metrics = [
    'in_stock' => 0,
    'sold' => 0,
    'low_stock' => 0,
    'out_of_stock' => 0
];

// Products in stock
$query = "SELECT COUNT(*) as total FROM products WHERE stock > 0";
$result = mysqli_query($conn, $query);
$metrics['in_stock'] = mysqli_fetch_assoc($result)['total'];
mysqli_free_result($result);

// Products sold
$query = "SELECT SUM(totalSold) as total FROM products";
$result = mysqli_query($conn, $query);
$metrics['sold'] = (int)mysqli_fetch_assoc($result)['total'];
mysqli_free_result($result);

// Low stock (stock <= 10)
$query = "SELECT COUNT(*) as total FROM products WHERE stock <= 10 AND stock > 0";
$result = mysqli_query($conn, $query);
$metrics['low_stock'] = mysqli_fetch_assoc($result)['total'];
mysqli_free_result($result);

// Out of stock
$query = "SELECT COUNT(*) as total FROM products WHERE stock = 0";
$result = mysqli_query($conn, $query);
$metrics['out_of_stock'] = mysqli_fetch_assoc($result)['total'];
mysqli_free_result($result);

// Fetch products with search, pagination, and sorting
$where = $search ? "WHERE p.name LIKE '%$search%' OR c.categoryName LIKE '%$search%' OR b.name LIKE '%$search%'" : '';
$query = "
    SELECT 
        p.productId, p.name, p.price, p.sizes, p.colors, p.stock, p.isFeatured, 
        c.categoryName as categoryName, b.name as brandName,
        (
            SELECT imageURL 
            FROM product_images 
            WHERE productId = p.productId AND isMain = 1 
            LIMIT 1
        ) AS productImg
    FROM products p
    LEFT JOIN categories c ON p.categoryId = c.categoryId
    LEFT JOIN brands b ON p.brandId = b.brandId
    $where
    ORDER BY p.$sortColumn $sortOrder
    LIMIT ? OFFSET ?
";
$stmt = mysqli_prepare($conn, $query);
mysqli_stmt_bind_param($stmt, 'ii', $perPage, $offset);
mysqli_stmt_execute($stmt);
$result = mysqli_stmt_get_result($stmt);
$products = mysqli_fetch_all($result, MYSQLI_ASSOC);
mysqli_stmt_close($stmt);

// Total products for pagination
$query = "SELECT COUNT(*) as total FROM products p LEFT JOIN categories c ON p.categoryId = c.categoryId LEFT JOIN brands b ON p.brandId = b.brandId $where";
$result = mysqli_query($conn, $query);
$totalProducts = mysqli_fetch_assoc($result)['total'];
$totalPages = ceil($totalProducts / $perPage);
mysqli_free_result($result);

// Fetch categories for bulk action
$categoriesQuery = "SELECT categoryId, categoryName FROM categories ORDER BY categoryName";
$categoriesResult = mysqli_query($conn, $categoriesQuery);
$categories = mysqli_fetch_all($categoriesResult, MYSQLI_ASSOC);
mysqli_free_result($categoriesResult);

// Handle bulk actions
if ($_SERVER['REQUEST_METHOD'] === 'POST' && verifyCsrfToken($_POST['csrf_token'])) {
    try {
        $action = $_POST['action'] ?? '';
        $selectedIds = $_POST['selected_ids'] ?? [];
        $selectedIds = array_map('intval', $selectedIds);

        if (empty($selectedIds)) {
            throw new Exception('No products selected.');
        }

        $placeholders = implode(',', array_fill(0, count($selectedIds), '?'));
        $ip = $_SERVER['REMOTE_ADDR'];

        switch ($action) {
            case 'delete':
                if (!isSuperAdmin() && !hasPermission('delete_content')) {
                    throw new Exception('Permission denied: Cannot delete products.');
                }
                $query = "DELETE FROM products WHERE productId IN ($placeholders)";
                $stmt = mysqli_prepare($conn, $query);
                mysqli_stmt_bind_param($stmt, str_repeat('i', count($selectedIds)), ...$selectedIds);
                mysqli_stmt_execute($stmt);
                mysqli_stmt_close($stmt);

                // Log action
                $logQuery = "INSERT INTO audit_logs (adminId, action, resource, ip, createdAt) VALUES (?, 'delete_products', ?, ?, NOW())";
                $stmt = mysqli_prepare($conn, $logQuery);
                $resource = 'products_' . implode(',', $selectedIds);
                mysqli_stmt_bind_param($stmt, 'iss', $_SESSION['admin_id'], $resource, $ip);
                mysqli_stmt_execute($stmt);
                mysqli_stmt_close($stmt);

                setAlert('success', 'Products Deleted', 'Selected products have been deleted successfully.');
                break;

            case 'update-stock':
                if (!isSuperAdmin() && !hasPermission('manage_products')) {
                    throw new Exception('Permission denied: Cannot update stock.');
                }
                $newStock = (int)$_POST['new_stock'];
                if ($newStock < 0) {
                    throw new Exception('Stock quantity cannot be negative.');
                }
                $query = "UPDATE products SET stock = ? WHERE productId IN ($placeholders)";
                $stmt = mysqli_prepare($conn, $query);
                $params = array_merge([$newStock], $selectedIds);
                mysqli_stmt_bind_param($stmt, 'i' . str_repeat('i', count($selectedIds)), ...$params);
                mysqli_stmt_execute($stmt);
                mysqli_stmt_close($stmt);

                // Log action
                $logQuery = "INSERT INTO audit_logs (adminId, action, resource, ip, createdAt) VALUES (?, 'update_product_stock', ?, ?, NOW())";
                $stmt = mysqli_prepare($conn, $logQuery);
                mysqli_stmt_bind_param($stmt, 'iss', $_SESSION['admin_id'], $resource, $ip);
                mysqli_stmt_execute($stmt);
                mysqli_stmt_close($stmt);

                setAlert('success', 'Stock Updated', 'Stock for selected products has been updated.');
                break;

            case 'mark-featured':
                if (!isSuperAdmin() && !hasPermission('manage_products')) {
                    throw new Exception('Permission denied: Cannot mark products as featured.');
                }
                $query = "UPDATE products SET isFeatured = 1 WHERE productId IN ($placeholders)";
                $stmt = mysqli_prepare($conn, $query);
                mysqli_stmt_bind_param($stmt, str_repeat('i', count($selectedIds)), ...$selectedIds);
                mysqli_stmt_execute($stmt);
                mysqli_stmt_close($stmt);

                // Log action
                $logQuery = "INSERT INTO audit_logs (adminId, action, resource, ip, createdAt) VALUES (?, 'mark_products_featured', ?, ?, NOW())";
                $stmt = mysqli_prepare($conn, $logQuery);
                mysqli_stmt_bind_param($stmt, 'iss', $_SESSION['admin_id'], $resource, $ip);
                mysqli_stmt_execute($stmt);
                mysqli_stmt_close($stmt);

                setAlert('success', 'Products Featured', 'Selected products have been marked as featured.');
                break;

            case 'change-category':
                if (!isSuperAdmin() && !hasPermission('manage_categories')) {
                    throw new Exception('Permission denied: Cannot change product categories.');
                }
                $newCategoryId = (int)$_POST['new_category'];
                $query = "UPDATE products SET categoryId = ? WHERE productId IN ($placeholders)";
                $stmt = mysqli_prepare($conn, $query);
                $params = array_merge([$newCategoryId], $selectedIds);
                mysqli_stmt_bind_param($stmt, 'i' . str_repeat('i', count($selectedIds)), ...$params);
                mysqli_stmt_execute($stmt);
                mysqli_stmt_close($stmt);

                // Log action
                $logQuery = "INSERT INTO audit_logs (adminId, action, resource, ip, createdAt) VALUES (?, 'change_product_category', ?, ?, NOW())";
                $stmt = mysqli_prepare($conn, $logQuery);
                mysqli_stmt_bind_param($stmt, 'iss', $_SESSION['admin_id'], $resource, $ip);
                mysqli_stmt_execute($stmt);
                mysqli_stmt_close($stmt);

                setAlert('success', 'Category Updated', 'Category for selected products has been updated.');
                break;

            case 'archive':
                if (!isSuperAdmin() && !hasPermission('manage_products')) {
                    throw new Exception('Permission denied: Cannot archive products.');
                }
                $query = "UPDATE products SET stock = 0 WHERE productId IN ($placeholders)";
                $stmt = mysqli_prepare($conn, $query);
                mysqli_stmt_bind_param($stmt, str_repeat('i', count($selectedIds)), ...$selectedIds);
                mysqli_stmt_execute($stmt);
                mysqli_stmt_close($stmt);

                // Log action
                $logQuery = "INSERT INTO audit_logs (adminId, action, resource, ip, createdAt) VALUES (?, 'archive_products', ?, ?, NOW())";
                $stmt = mysqli_prepare($conn, $logQuery);
                mysqli_stmt_bind_param($stmt, 'iss', $_SESSION['admin_id'], $resource, $ip);
                mysqli_stmt_execute($stmt);
                mysqli_stmt_close($stmt);

                setAlert('success', 'Products Archived', 'Selected products have been archived successfully.');
                break;

            default:
                throw new Exception('Invalid bulk action.');
        }
    } catch (Exception $e) {
        setAlert('error', 'Error', $e->getMessage());
    }
    header('Location: products.php?page=' . $page . ($search ? '&search=' . urlencode($search) : '') . ($sortColumn ? '&sort=' . $sortColumn . '&order=' . $sortOrder : ''));
    exit;
}

// Handle individual delete
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['delete_id']) && verifyCsrfToken($_POST['csrf_token'])) {
    try {
        if (!isSuperAdmin() && !hasPermission('delete_content')) {
            throw new Exception('Permission denied: Cannot delete product.');
        }
        $deleteId = (int)$_POST['delete_id'];
        $query = "DELETE FROM products WHERE productId = ?";
        $stmt = mysqli_prepare($conn, $query);
        mysqli_stmt_bind_param($stmt, 'i', $deleteId);
        mysqli_stmt_execute($stmt);
        mysqli_stmt_close($stmt);

        // Log action
        $logQuery = "INSERT INTO audit_logs (adminId, action, resource, ip, createdAt) VALUES (?, 'delete_product', ?, ?, NOW())";
        $stmt = mysqli_prepare($conn, $logQuery);
        $ip = $_SERVER['REMOTE_ADDR'];
        $resource = 'product_' . $deleteId;
        mysqli_stmt_bind_param($stmt, 'iss', $_SESSION['admin_id'], $resource, $ip);
        mysqli_stmt_execute($stmt);
        mysqli_stmt_close($stmt);

        setAlert('success', 'Product Deleted', 'Product has been deleted successfully.');
    } catch (Exception $e) {
        setAlert('error', 'Error', $e->getMessage());
    }
    header('Location: products.php?page=' . $page . ($search ? '&search=' . urlencode($search) : '') . ($sortColumn ? '&sort=' . $sortColumn . '&order=' . $sortOrder : ''));
    exit;
}

// Handle CSV export
if (isset($_GET['export']) && $_GET['export'] === 'csv') {
    if (!isSuperAdmin() && !hasPermission('export_data')) {
        setAlert('error', 'Permission Denied', 'You do not have permission to export products.');
        header('Location: products.php?page=' . $page . ($search ? '&search=' . urlencode($search) : '') . ($sortColumn ? '&sort=' . $sortColumn . '&order=' . $sortOrder : ''));
        exit;
    }
    // Fetch all products
    $query = "
        SELECT p.productId, p.name, p.price, p.sizes, p.colors, c.categoryName as categoryName, p.stock
        FROM products p
        LEFT JOIN categories c ON p.categoryId = c.categoryId
        ORDER BY p.createdAt DESC
    ";
    $result = mysqli_query($conn, $query);
    $rows = mysqli_fetch_all($result, MYSQLI_ASSOC);
    mysqli_free_result($result);

    // Set headers for CSV download
    header('Content-Type: text/csv');
    header('Content-Disposition: attachment; filename="products.csv"');

    // Output CSV data
    $output = fopen('php://output', 'w');
    fputcsv($output, ['Product ID', 'Product Name', 'Price', 'Sizes', 'Colors', 'Category', 'Stock']);
    
    foreach ($rows as $row) {
        fputcsv($output, [
            $row['productId'],
            $row['name'],
            number_format($row['price'], 2),
            $row['sizes'] ?: 'N/A',
            $row['colors'] ?: 'N/A',
            $row['categoryName'] ?: 'Uncategorized',
            $row['stock']
        ]);
    }
    fclose($output);
    exit;
}

if (!empty($settings['in_app_notifications'])) {
    // Prepare muted categories for SQL
    $mutedCategoriesArr = is_array($mutedCategories) ? $mutedCategories : [];
    $mutedPlaceholders = '';
    $params = [$_SESSION['admin_id']];
    $types = 'i';

    if (!empty($mutedCategoriesArr)) {
        $mutedPlaceholders = implode(',', array_fill(0, count($mutedCategoriesArr), '?'));
        $params = array_merge($params, $mutedCategoriesArr);
        $types .= str_repeat('s', count($mutedCategoriesArr));
    }

    $query = "SELECT id, type, title, message, is_read, createdAt
              FROM admin_notifications
              WHERE adminId = ?";

    if ($mutedPlaceholders) {
        $query .= " AND type NOT IN ($mutedPlaceholders)";
    }

    $query .= " ORDER BY createdAt DESC LIMIT 20";
    $stmt = mysqli_prepare($conn, $query);

    // Dynamic bind_param
    $bind_names[] = $types;
    foreach ($params as $key => $value) {
        $bind_names[] = &$params[$key];
    }
    call_user_func_array([$stmt, 'bind_param'], $bind_names);

    mysqli_stmt_execute($stmt);
    $result = mysqli_stmt_get_result($stmt);
    $notifications = $result->fetch_all(MYSQLI_ASSOC);
    mysqli_stmt_close($stmt);

    // Count unread
    foreach ($notifications as $n) {
        if (!$n['is_read']) $unreadCount++;
    }
}

// Fetch current admin profile
$adminQuery = "SELECT adminId, adminName, email, phoneNumber, adminImage, role, permissions FROM admin WHERE adminId = ?";
$stmt = mysqli_prepare($conn, $adminQuery);
mysqli_stmt_bind_param($stmt, 'i', $_SESSION['admin_id']);
mysqli_stmt_execute($stmt);
$admin = mysqli_stmt_get_result($stmt)->fetch_assoc();
mysqli_stmt_close($stmt);
$permissions = $admin['permissions'] ? json_decode($admin['permissions'], true) : [];

$currentPage = 'products.php';
?>

<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Products - OfferHub Admin</title>
    <link rel="stylesheet" href="../../admin/assets/css/style.css">
    <link href="https://unpkg.com/boxicons@2.1.2/css/boxicons.min.css" rel="stylesheet">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.0.0/css/all.min.css">
    <script src="../../admin/assets/js/main.js"></script>
    <style>
        .metric-card-section { height: 15%; margin-top: 4rem; }
        .main-content { height: 1000px; }
        .table-container { height: 35%; }
    </style>
</head>
<body>
    <?php include __DIR__ . '/../../functions/alert.php'; ?>
    <div class="wrapper">
        <!-- Sidebar -->
        <?php include __DIR__ . '/../components/sidebar.php' ?>

        <!-- Main Content -->
        <main class="main-content">
            <header>
                <h1>Products</h1>
                <div class="header-tools">
                    <div class="searchbar-container">
                        <input type="search" placeholder="Search stock, order, etc.">
                        <i class='bx bx-search'></i>
                    </div>
                    <div class="header-action">
                        <a href="#" class="admin-message"><i class='bx bx-message-square-dots'></i></a>
                        <button class="admin-notification-btn" onclick="openNotificationModal()"><i class='bx bx-bell'></i></button>
                        <div id="notification-modal" class="notification-modal" style="display: none;">
                            <div class="modal-content">
                                <div class="modal-header">
                                    <div class="modal-title">
                                        <h4>Notifications</h4>
                                        <p>Stay updated with your latest notifications</p>
                                    </div>
                                    <div class="modal-close-btns">
                                        <button class="expand-modal"><i class='bx bx-expand'></i></button>
                                        <button class="close-modal" onclick="closeNotificationModal()">×</button>
                                    </div>
                                </div>
                                <div class="notification-nav">
                                    <div class="notification-nav-buttons">
                                        <button class="active">All</button>
                                        <button>Unread(12)</button>
                                    </div>
                                    <div class="notification-nav-actions">
                                        <button><i class='bx bx-check-double'></i> Mark all as read</button>
                                    </div>
                                </div>
                                <div class="modal-body">
                                    <div class="notification-list">
                                        <p class="list-title">Today</p>
                                        <div class="notification">
                                            <div class="notification-icon"><i class='bx bx-user'></i></div>
                                            <div class="notification-text">
                                                <h4 class="text">John Doe has submitted a leave request for July 25-27, 2025.</h4>
                                                <p class="date">July 16, 2025 | 09:00 PM</p>
                                            </div>
                                        </div>
                                    </div>
                                </div>
                                <div class="modal-footer">
                                    <button onclick="closeNotificationModal()">Close</button>
                                </div>
                            </div>
                        </div>
                    </div>
                    <div class="user-profile" onclick="toggleUserMenu()">
                        <img src="<?php echo htmlspecialchars($admin['adminImage']); ?>" alt="User">
                        <div>
                            <h4><?php echo htmlspecialchars($admin['adminName']); ?></h4>
                            <p><?php echo ucfirst($admin['role']); ?></p>
                        </div>
                        <i class='bx bx-chevron-down'></i>
                    </div>
                    <div class="user-menu" id="user-menu">
                        <ul>
                            <li><a href="../../admin/pages/profile.php"><i class='bx bx-user'></i> View Profile</a></li>
                            <li><a href="../../admin/pages/settings.php"><i class='bx bx-cog'></i> Account Settings</a></li>
                            <li><a href="../../admin/logout.php"><i class='bx bx-log-out'></i> Logout</a></li>
                        </ul>
                    </div>
                </div>
            </header>
            <div class="metric-card-section">
                <div class="metric-card">
                    <div class="card-header">
                        <h4>Products in Stock</h4>
                        <div class="card-icon">
                            <i class='bx bx-box'></i>
                        </div>
                    </div>
                    <div class="card-body">
                        <h2><?php echo number_format($metrics['in_stock']); ?></h2>
                        <div class="stats">
                            <p class="stats up">+3.5%</p>
                            <strong>from last week</strong>
                        </div>
                    </div>
                </div>
                <div class="metric-card">
                    <div class="card-header">
                        <h4>Products Sold</h4>
                        <div class="card-icon">
                            <i class='bx bx-cart-alt'></i>
                        </div>
                    </div>
                    <div class="card-body">
                        <h2><?php echo number_format($metrics['sold']); ?></h2>
                        <div class="stats">
                            <p class="stats down">-2.89%</p>
                            <strong>from last week</strong>
                        </div>
                    </div>
                </div>
                <div class="metric-card">
                    <div class="card-header">
                        <h4>Low Stock</h4>
                        <div class="card-icon">
                            <i class='bx bx-error'></i>
                        </div>
                    </div>
                    <div class="card-body">
                        <h2><?php echo number_format($metrics['low_stock']); ?></h2>
                        <div class="stats">
                            <p class="stats up">+8.02%</p>
                            <strong>from last week</strong>
                        </div>
                    </div>
                </div>
                <div class="metric-card">
                    <div class="card-header">
                        <h4>Out of Stock</h4>
                        <div class="card-icon">
                            <i class='bx bx-block'></i>
                        </div>
                    </div>
                    <div class="card-body">
                        <h2><?php echo number_format($metrics['out_of_stock']); ?></h2>
                        <div class="stats">
                            <p class="stats up">+8.02%</p>
                            <strong>from last week</strong>
                        </div>
                    </div>
                </div>
            </div>
            <div class="table-container">
                <div class="section-header">
                    <h4>Manage Products</h4>
                    <div class="table-tools">
                        <div class="searchbar-container">
                            <i class='bx bx-search'></i>
                            <input type="search" placeholder="Search product, categories etc." id="search-input" value="<?php echo htmlspecialchars($search); ?>">
                        </div>
                        <?php if (isSuperAdmin() || hasPermission('export_data')): ?>
                            <button onclick="exportToCSV()">Export to CSV</button>
                        <?php endif; ?>
                        <a href="add_product.php">Add Product</a>
                    </div>
                </div>
                <div class="section-body">
                    <form id="bulk-action-form" method="POST">
                        <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($_SESSION['csrf_token']); ?>">
                        <input type="hidden" name="action" id="bulk-action-value">
                        <table>
                            <thead>
                                <tr>
                                    <th><input type="checkbox" id="select-all" onclick="toggleSelectAll()"></th>
                                    <th><a href="?page=<?php echo $page; ?>&sort=productId&order=<?php echo $sortColumn === 'productId' && $sortOrder === 'ASC' ? 'desc' : 'asc'; ?><?php echo $search ? '&search=' . urlencode($search) : ''; ?>">Product ID <i class='bx bx-expand-vertical'></i></a></th>
                                    <th><a href="?page=<?php echo $page; ?>&sort=name&order=<?php echo $sortColumn === 'name' && $sortOrder === 'ASC' ? 'desc' : 'asc'; ?><?php echo $search ? '&search=' . urlencode($search) : ''; ?>">Product <i class='bx bx-expand-vertical'></i></a></th>
                                    <th><a href="?page=<?php echo $page; ?>&sort=price&order=<?php echo $sortColumn === 'price' && $sortOrder === 'ASC' ? 'desc' : 'asc'; ?><?php echo $search ? '&search=' . urlencode($search) : ''; ?>">Price <i class='bx bx-expand-vertical'></i></a></th>
                                    <th>Size</th>
                                    <th>Color</th>
                                    <th>Category</th>
                                    <th><a href="?page=<?php echo $page; ?>&sort=stock&order=<?php echo $sortColumn === 'stock' && $sortOrder === 'ASC' ? 'desc' : 'asc'; ?><?php echo $search ? '&search=' . urlencode($search) : ''; ?>">Stock <i class='bx bx-expand-vertical'></i></a></th>
                                    <th>Action</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php if (empty($products)): ?>
                                    <tr>
                                        <td colspan="9" style="text-align: center;">No products found.</td>
                                    </tr>
                                <?php else: ?>
                                    <?php foreach ($products as $product): ?>
                                        <tr <?php echo $product['isFeatured'] ? 'style="background-color: #fffae6;"' : ''; ?>>
                                            <td><input type="checkbox" class="row-checkbox" name="selected_ids[]" value="<?php echo $product['productId']; ?>"></td>
                                            <td><?php echo htmlspecialchars($product['productId']); ?></td>
                                            <td>
                                                <div class="text-image">
                                                    <div class="product-image image">
                                                        <img src="<?php echo htmlspecialchars($product['productImg'] ? '../../' . $product['productImg'] : '../../public/assets/images/default-product.png'); ?>" alt="<?php echo htmlspecialchars($product['name']); ?>">
                                                    </div>
                                                    <p class="product-name text"><?php echo htmlspecialchars($product['name']); ?></p>
                                                </div>
                                            </td>
                                            <td><?php echo number_format($product['price'], 2); ?></td>
                                            <td><?php echo htmlspecialchars($product['sizes'] ?: 'N/A'); ?></td>
                                            <td><?php echo htmlspecialchars($product['colors'] ?: 'N/A'); ?></td>
                                            <td><?php echo htmlspecialchars($product['categoryName'] ?: 'Uncategorized'); ?></td>
                                            <td><?php echo $product['stock']; ?></td>
                                            <td>
                                                <div class="table-action">
                                                    <?php if (isSuperAdmin() || hasPermission('view_content') || hasPermission('manage_products')): ?>
                                                        <button type="button" title="View" onclick="viewProduct(<?php echo $product['productId']; ?>)"><i class='bx bx-show'></i></button>
                                                    <?php endif; ?>
                                                    <form method="POST" style="display: inline;">
                                                        <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($_SESSION['csrf_token']); ?>">
                                                        <input type="hidden" name="delete_id" value="<?php echo $product['productId']; ?>">
                                                        <?php if (isSuperAdmin() || hasPermission('delete_content')): ?>
                                                            <button type="submit" title="Delete" onclick="return confirm('Are you sure you want to delete this product?');"><i class='bx bx-trash'></i></button>
                                                        <?php endif; ?>
                                                    </form>
                                                    <?php if (isSuperAdmin() || hasPermission('edit_content')): ?>
                                                        <button type="button" title="Edit" onclick="editProduct(<?php echo $product['productId']; ?>)"><i class='bx bx-edit'></i></button>
                                                    <?php endif; ?>
                                                </div>
                                            </td>
                                        </tr>
                                    <?php endforeach; ?>
                                <?php endif; ?>
                            </tbody>
                        </table>
                    </form>
                </div>
                <div class="section-footer">
                    <div class="bulk-actions">
                        <select id="bulk-actions" onchange="handleBulkAction(this.value)">
                            <option value="">Bulk Actions</option>
                            <option value="delete">Delete Selected</option>
                            <option value="update-stock">Update Stock</option>
                            <option value="mark-featured">Mark as Featured</option>
                            <option value="change-category">Change Category</option>
                            <option value="archive">Archive Selected</option>
                        </select>
                        <button onclick="applyBulkAction()">Apply</button>
                    </div>
                    <div class="pagination">
                        <button onclick="changePage(<?php echo $page - 1; ?>)" <?php echo $page <= 1 ? 'disabled' : ''; ?>><i class='bx bx-chevron-left'></i></button>
                        <span id="page-info">Page <?php echo $page; ?> of <?php echo $totalPages; ?></span>
                        <button onclick="changePage(<?php echo $page + 1; ?>)" <?php echo $page >= $totalPages ? 'disabled' : ''; ?>><i class='bx bx-chevron-right'></i></button>
                    </div>
                </div>
            </div>
            <footer>
                <p>Copyright © 2025 OfferHub <a href="#">Privacy Policy</a> <a href="#">Terms & Conditions</a> <a href="#">Contact</a></p>
            </footer>
        </main>
    </div>

    <!-- Modals for Bulk Actions -->
    <div id="stock-modal" class="modal" style="display: none;">
        <div class="modal-content">
            <form id="stock-form" method="POST">
                <div class="modal-header">
                    <h3>Update Stock</h3>
                    <button class="close-modal" onclick="closeStockModal()">×</button>
                </div>
                <div class="modal-body">
                    <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($_SESSION['csrf_token']); ?>">
                    <input type="hidden" name="action" value="update-stock">
                    <input type="hidden" name="selected_ids" id="stock-selected-ids">
                    <label>Stock Quantity:</label>
                    <input type="number" name="new_stock" min="0" required>
                </div>
                <div class="modal-footer">
                    <button type="submit">Update</button>
                    <button type="button" onclick="closeStockModal()">Cancel</button>
                </div>
            </form>
        </div>
    </div>
    <div id="category-modal" class="modal" style="display: none;">
        <div class="modal-content">
            <form id="category-form" method="POST">
                <div class="modal-header">
                    <h4>Change Category</h4>
                    <button class="close-modal" onclick="closeActiveSessionsModal()">×</button>
                </div>
                <div class="modal-body">
                    <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($_SESSION['csrf_token']); ?>">
                    <input type="hidden" name="action" value="change-category">
                    <input type="hidden" name="selected_ids" id="category-selected-ids">
                    <label>Category:</label>
                    <select name="new_category" required>
                        <?php foreach ($categories as $category): ?>
                            <option value="<?php echo $category['categoryId']; ?>"><?php echo htmlspecialchars($category['categoryName']); ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="modal-footer">
                    <button type="submit">Update</button>
                    <button type="button" onclick="closeCategoryModal()">Cancel</button>
                </div>
            </form>
        </div>
    </div>

    <script>
        function toggleUserMenu() {
            const menu = document.getElementById('user-menu');
            menu.style.display = menu.style.display === 'block' ? 'none' : 'block';
        }
        function toggleSelectAll() {
            const selectAll = document.getElementById('select-all');
            const checkboxes = document.querySelectorAll('.row-checkbox');
            checkboxes.forEach(checkbox => checkbox.checked = selectAll.checked);
        }

        function handleBulkAction(action) {
            const selectedRows = document.querySelectorAll('.row-checkbox:checked');
            if (selectedRows.length === 0) {
                alert('No products selected.');
                return;
            }

            document.getElementById('bulk-action-value').value = action;
            const selectedIds = Array.from(selectedRows).map(row => row.value);

            if (action === 'update-stock') {
                document.getElementById('stock-selected-ids').value = selectedIds.join(',');
                document.getElementById('stock-modal').style.display = 'block';
            } else if (action === 'change-category') {
                document.getElementById('category-selected-ids').value = selectedIds.join(',');
                document.getElementById('category-modal').style.display = 'block';
            } else {
                applyBulkAction();
            }
        }

        function applyBulkAction() {
            const action = document.getElementById('bulk-action-value').value;
            if (!action) {
                alert('Please select a bulk action.');
                return;
            }

            if (action === 'delete' && !confirm('Are you sure you want to delete the selected products? This action cannot be undone.')) {
                return;
            }

            if (action === 'archive' && !confirm('Are you sure you want to archive the selected products?')) {
                return;
            }

            if (action === 'mark-featured' && !confirm('Are you sure you want to mark the selected products as featured?')) {
                return;
            }

            document.getElementById('bulk-action-form').submit();
        }

        function closeStockModal() {
            document.getElementById('stock-modal').style.display = 'none';
            document.getElementById('bulk-actions').value = '';
        }

        function closeCategoryModal() {
            document.getElementById('category-modal').style.display = 'none';
            document.getElementById('bulk-actions').value = '';
        }

        function exportToCSV() {
            window.location.href = 'products.php?export=csv';
        }

        function changePage(page) {
            const search = document.getElementById('search-input').value;
            window.location.href = `products.php?page=${page}${search ? '&search=' + encodeURIComponent(search) : ''}<?php echo $sortColumn ? '&sort=' . $sortColumn . '&order=' . $sortOrder : ''; ?>`;
        }

        function filterTable() {
            const search = document.getElementById('search-input').value;
            window.location.href = `products.php?page=1${search ? '&search=' + encodeURIComponent(search) : ''}<?php echo $sortColumn ? '&sort=' . $sortColumn . '&order=' . $sortOrder : ''; ?>`;
        }

        function viewProduct(id) {
            window.location.href = `add_product.php?id=${id}&action=view`;
        }

        function editProduct(id) {
            window.location.href = `add_product.php?id=${id}&action=edit`;
        }

        function openNotificationModal() {
            document.getElementById('notification-modal').style.display = 'flex';
        }

        function closeNotificationModal() {
            document.getElementById('notification-modal').style.display = 'none';
        }
    </script>
</body>
</html>