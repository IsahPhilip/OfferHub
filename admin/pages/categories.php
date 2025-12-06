<?php
session_start();
require_once __DIR__ . '/../middleware/auth.php';
require_once __DIR__ . '/../functions/permissions.php';
require_once __DIR__ . '/../../functions/alert_helper.php';
require_once __DIR__ . '/../../config/config.php';

global $conn;

// Permission check
requirePermission('manage_categories');

// Function to fetch categories with pagination and search
function getCategories($conn, $parentId = null, $limit = 10, $offset = 0, $search = '', $sortColumn = 'categoryName', $sortOrder = 'ASC') {
    $where = $search ? "AND (categoryName LIKE ? OR Description LIKE ?)" : '';
    $query = "SELECT categoryId, parentId, categoryName, Description, categoryImg 
              FROM categories 
              WHERE deletedAt IS NULL " . ($parentId === null ? "AND parentId IS NULL" : "AND parentId = ?") . " $where 
              ORDER BY $sortColumn $sortOrder LIMIT ? OFFSET ?";
    $stmt = mysqli_prepare($conn, $query);
    if ($parentId !== null && $search) {
        $searchLike = '%' . $search . '%';
        mysqli_stmt_bind_param($stmt, 'issii', $parentId, $searchLike, $searchLike, $limit, $offset);
    } elseif ($parentId !== null) {
        mysqli_stmt_bind_param($stmt, 'iii', $parentId, $limit, $offset);
    } elseif ($search) {
        $searchLike = '%' . $search . '%';
        mysqli_stmt_bind_param($stmt, 'ssii', $searchLike, $searchLike, $limit, $offset);
    } else {
        mysqli_stmt_bind_param($stmt, 'ii', $limit, $offset);
    }
    mysqli_stmt_execute($stmt);
    $result = mysqli_stmt_get_result($stmt);
    $categories = mysqli_fetch_all($result, MYSQLI_ASSOC);
    mysqli_stmt_close($stmt);
    return $categories;
}

// Function to get all categories for dropdowns
function getAllCategories($conn, $parentId = null, $prefix = '') {
    $categories = getCategories($conn, $parentId, PHP_INT_MAX, 0);
    $result = [];
    foreach ($categories as $category) {
        $result[] = [
            'categoryId' => $category['categoryId'],
            'categoryName' => $prefix . $category['categoryName']
        ];
        $subCategories = getAllCategories($conn, $category['categoryId'], $prefix . '— ');
        $result = array_merge($result, $subCategories);
    }
    return $result;
}

// Function to get category name by ID
function getCategoryName($conn, $categoryId) {
    if (!$categoryId) return 'None';
    $query = "SELECT categoryName FROM categories WHERE categoryId = ? AND deletedAt IS NULL";
    $stmt = mysqli_prepare($conn, $query);
    mysqli_stmt_bind_param($stmt, 'i', $categoryId);
    mysqli_stmt_execute($stmt);
    $result = mysqli_fetch_assoc(mysqli_stmt_get_result($stmt));
    mysqli_stmt_close($stmt);
    return $result['categoryName'] ?? 'Unknown';
}

// Function to count categories for metrics
function getCategoryMetrics($conn) {
    $metrics = ['all' => 0, 'main' => 0, 'sub' => 0, 'nested' => 0];
    $query = "SELECT parentId, COUNT(*) as count FROM categories WHERE deletedAt IS NULL GROUP BY parentId IS NULL";
    $result = mysqli_query($conn, $query);
    while ($row = mysqli_fetch_assoc($result)) {
        if ($row['parentId'] === null) {
            $metrics['main'] = $row['count'];
        } else {
            $metrics['sub'] += $row['count'];
        }
    }
    $metrics['all'] = $metrics['main'] + $metrics['sub'];
    $query = "SELECT COUNT(DISTINCT c1.categoryId) as count 
              FROM categories c1 
              JOIN categories c2 ON c2.parentId = c1.categoryId 
              WHERE c1.parentId IS NOT NULL AND c1.deletedAt IS NULL AND c2.deletedAt IS NULL";
    $result = mysqli_query($conn, $query);
    $metrics['nested'] = mysqli_fetch_assoc($result)['count'];
    mysqli_free_result($result);
    return $metrics;
}

// Handle form submissions
if ($_SERVER['REQUEST_METHOD'] === 'POST' && verifyCsrfToken($_POST['csrf_token'])) {
    $action = $_POST['action'] ?? '';
    try {
        if ($action === 'delete') {
            if (!isset($_POST['categoryId']) || !$_POST['categoryId']) {
                throw new Exception('No category selected.');
            }
            $categoryId = intval($_POST['categoryId']);
            $query = "SELECT COUNT(*) as count FROM categories WHERE parentId = ? AND deletedAt IS NULL";
            $stmt = mysqli_prepare($conn, $query);
            mysqli_stmt_bind_param($stmt, 'i', $categoryId);
            mysqli_stmt_execute($stmt);
            $result = mysqli_fetch_assoc(mysqli_stmt_get_result($stmt));
            mysqli_stmt_close($stmt);
            if ($result['count'] > 0) {
                throw new Exception('Cannot delete category with subcategories.');
            }
            $query = "SELECT categoryImg FROM categories WHERE categoryId = ? AND deletedAt IS NULL";
            $stmt = mysqli_prepare($conn, $query);
            mysqli_stmt_bind_param($stmt, 'i', $categoryId);
            mysqli_stmt_execute($stmt);
            $result = mysqli_fetch_assoc(mysqli_stmt_get_result($stmt));
            mysqli_stmt_close($stmt);
            if ($result['categoryImg'] && file_exists(__DIR__ . '/../../' . $result['categoryImg'])) {
                unlink(__DIR__ . '/../../' . $result['categoryImg']);
            }
            $query = "UPDATE categories SET deletedAt = NOW() WHERE categoryId = ?";
            $stmt = mysqli_prepare($conn, $query);
            mysqli_stmt_bind_param($stmt, 'i', $categoryId);
            if (mysqli_stmt_execute($stmt)) {
                // Log action
                $logQuery = "INSERT INTO audit_logs (adminId, action, resource, ip, createdAt) VALUES (?, 'delete_category', ?, ?, NOW())";
                $stmtLog = mysqli_prepare($conn, $logQuery);
                $resource = 'category_' . $categoryId;
                $ip = $_SERVER['REMOTE_ADDR'];
                mysqli_stmt_bind_param($stmtLog, 'iss', $_SESSION['admin_id'], $resource, $ip);
                mysqli_stmt_execute($stmtLog);
                mysqli_stmt_close($stmtLog);
                // Add notification
                $notificationQuery = "INSERT INTO admin_notifications (adminId, type, title, message, createdAt) VALUES (?, 'Categories', 'Category Deleted', ?, NOW())";
                $stmtNotify = mysqli_prepare($conn, $notificationQuery);
                $message = "Category ID {$categoryId} was deleted by admin {$_SESSION['admin_id']}.";
                mysqli_stmt_bind_param($stmtNotify, 'is', $_SESSION['admin_id'], $message);
                mysqli_stmt_execute($stmtNotify);
                mysqli_stmt_close($stmtNotify);
                setAlert('success', 'Category Deleted', 'Category deleted successfully.');
            } else {
                throw new Exception('Failed to delete category.');
            }
            mysqli_stmt_close($stmt);
        } elseif ($action === 'bulk') {
            $bulkAction = $_POST['bulkAction'] ?? '';
            $categoryIds = array_map('intval', $_POST['categoryIds'] ?? []);
            if (empty($categoryIds)) {
                throw new Exception('No categories selected.');
            }
            if ($bulkAction === 'delete') {
                $query = "SELECT COUNT(*) as count FROM categories WHERE parentId IN (" . implode(',', array_fill(0, count($categoryIds), '?')) . ") AND deletedAt IS NULL";
                $stmt = mysqli_prepare($conn, $query);
                mysqli_stmt_bind_param($stmt, str_repeat('i', count($categoryIds)), ...$categoryIds);
                mysqli_stmt_execute($stmt);
                $result = mysqli_fetch_assoc(mysqli_stmt_get_result($stmt));
                mysqli_stmt_close($stmt);
                if ($result['count'] > 0) {
                    throw new Exception('Cannot delete categories with subcategories.');
                }
                $query = "SELECT categoryImg FROM categories WHERE categoryId IN (" . implode(',', array_fill(0, count($categoryIds), '?')) . ") AND deletedAt IS NULL";
                $stmt = mysqli_prepare($conn, $query);
                mysqli_stmt_bind_param($stmt, str_repeat('i', count($categoryIds)), ...$categoryIds);
                mysqli_stmt_execute($stmt);
                $result = mysqli_stmt_get_result($stmt);
                while ($row = mysqli_fetch_assoc($result)) {
                    if ($row['categoryImg'] && file_exists(__DIR__ . '/../../' . $row['categoryImg'])) {
                        unlink(__DIR__ . '/../../' . $row['categoryImg']);
                    }
                }
                mysqli_stmt_close($stmt);
                $query = "UPDATE categories SET deletedAt = NOW() WHERE categoryId IN (" . implode(',', array_fill(0, count($categoryIds), '?')) . ")";
                $stmt = mysqli_prepare($conn, $query);
                mysqli_stmt_bind_param($stmt, str_repeat('i', count($categoryIds)), ...$categoryIds);
                if (mysqli_stmt_execute($stmt)) {
                    // Log action
                    $logQuery = "INSERT INTO audit_logs (adminId, action, resource, ip, createdAt) VALUES (?, 'bulk_delete_categories', ?, ?, NOW())";
                    $stmtLog = mysqli_prepare($conn, $logQuery);
                    $resource = 'categories_' . implode(',', $categoryIds);
                    $ip = $_SERVER['REMOTE_ADDR'];
                    mysqli_stmt_bind_param($stmtLog, 'iss', $_SESSION['admin_id'], $resource, $ip);
                    mysqli_stmt_execute($stmtLog);
                    mysqli_stmt_close($stmtLog);
                    // Add notification
                    $notificationQuery = "INSERT INTO admin_notifications (adminId, type, title, message, createdAt) VALUES (?, 'Categories', 'Categories Deleted', ?, NOW())";
                    $stmtNotify = mysqli_prepare($conn, $notificationQuery);
                    $message = "Categories (" . count($categoryIds) . ") deleted by admin {$_SESSION['admin_id']}.";
                    mysqli_stmt_bind_param($stmtNotify, 'is', $_SESSION['admin_id'], $message);
                    mysqli_stmt_execute($stmtNotify);
                    mysqli_stmt_close($stmtNotify);
                    setAlert('success', 'Categories Deleted', 'Selected categories deleted successfully.');
                } else {
                    throw new Exception('Failed to delete selected categories.');
                }
                mysqli_stmt_close($stmt);
            } elseif ($bulkAction === 'change-parent') {
                $newParentId = !empty($_POST['newParentId']) ? intval($_POST['newParentId']) : null;
                if ($newParentId !== null) {
                    $query = "SELECT COUNT(*) as count FROM categories WHERE categoryId = ? AND deletedAt IS NULL";
                    $stmt = mysqli_prepare($conn, $query);
                    mysqli_stmt_bind_param($stmt, 'i', $newParentId);
                    mysqli_stmt_execute($stmt);
                    $result = mysqli_fetch_assoc(mysqli_stmt_get_result($stmt));
                    mysqli_stmt_close($stmt);
                    if ($result['count'] == 0) {
                        throw new Exception('Invalid parent category selected.');
                    }
                }
                $query = "UPDATE categories SET parentId = ? WHERE categoryId IN (" . implode(',', array_fill(0, count($categoryIds), '?')) . ") AND deletedAt IS NULL";
                $stmt = mysqli_prepare($conn, $query);
                $params = array_merge([$newParentId], $categoryIds);
                mysqli_stmt_bind_param($stmt, 'i' . str_repeat('i', count($categoryIds)), ...$params);
                if (mysqli_stmt_execute($stmt)) {
                    // Log action
                    $logQuery = "INSERT INTO audit_logs (adminId, action, resource, ip, createdAt) VALUES (?, 'change_parent_categories', ?, ?, NOW())";
                    $stmtLog = mysqli_prepare($conn, $logQuery);
                    $resource = 'categories_' . implode(',', $categoryIds);
                    $ip = $_SERVER['REMOTE_ADDR'];
                    mysqli_stmt_bind_param($stmtLog, 'iss', $_SESSION['admin_id'], $resource, $ip);
                    mysqli_stmt_execute($stmtLog);
                    mysqli_stmt_close($stmtLog);
                    // Add notification
                    $notificationQuery = "INSERT INTO admin_notifications (adminId, type, title, message, createdAt) VALUES (?, 'Categories', 'Parent Category Updated', ?, NOW())";
                    $stmtNotify = mysqli_prepare($conn, $notificationQuery);
                    $message = "Parent category updated for " . count($categoryIds) . " categories by admin {$_SESSION['admin_id']}.";
                    mysqli_stmt_bind_param($stmtNotify, 'is', $_SESSION['admin_id'], $message);
                    mysqli_stmt_execute($stmtNotify);
                    mysqli_stmt_close($stmtNotify);
                    setAlert('success', 'Parent Updated', 'Parent category updated for selected categories.');
                } else {
                    throw new Exception('Failed to update parent category.');
                }
                mysqli_stmt_close($stmt);
            }
        } elseif ($action === 'mark_all_read') {
            $query = "UPDATE admin_notifications SET is_read = 1 WHERE adminId = ? AND is_read = 0";
            $stmt = mysqli_prepare($conn, $query);
            mysqli_stmt_bind_param($stmt, 'i', $_SESSION['admin_id']);
            mysqli_stmt_execute($stmt);
            mysqli_stmt_close($stmt);
            setAlert('success', 'Notifications Marked', 'All notifications marked as read.');
        }
    } catch (Exception $e) {
        setAlert('error', 'Error', $e->getMessage());
    }
    header('Location: categories.php?page=' . (isset($_GET['page']) ? intval($_GET['page']) : 1) . '&_csrf=' . urlencode($_SESSION['csrf_token']));
    exit;
}

// Handle CSV export
if (isset($_GET['export']) && $_GET['export'] === 'csv' && verifyCsrfToken($_GET['_csrf'])) {
    $query = "SELECT c.categoryId, c.categoryName, c.Description, 
                     (SELECT categoryName FROM categories p WHERE p.categoryId = c.parentId AND p.deletedAt IS NULL) as ParentCategory,
                     c.categoryImg
              FROM categories c
              WHERE c.deletedAt IS NULL
              ORDER BY c.categoryName ASC";
    $result = mysqli_query($conn, $query);
    $categoriesExport = mysqli_fetch_all($result, MYSQLI_ASSOC);
    mysqli_free_result($result);

    header('Content-Type: text/csv');
    header('Content-Disposition: attachment; filename="categories_' . date('Ymd_His') . '.csv"');
    $output = fopen('php://output', 'w');
    fputcsv($output, ['Category ID', 'Category Name', 'Description', 'Parent Category', 'Image']);
    foreach ($categoriesExport as $category) {
        fputcsv($output, [
            $category['categoryId'],
            $category['categoryName'],
            $category['Description'] ?? '',
            $category['ParentCategory'] ?? 'None',
            $category['categoryImg'] ? '/admin/' . $category['categoryImg'] : 'No Image'
        ]);
    }
    fclose($output);
    exit;
}

// Pagination and fetch
$page = isset($_GET['page']) && is_numeric($_GET['page']) ? max(1, intval($_GET['page'])) : 1;
$limit = 5;
$offset = ($page - 1) * $limit;
$search = isset($_GET['search']) ? mysqli_real_escape_string($conn, trim($_GET['search'])) : '';
$sortColumn = isset($_GET['sort']) && in_array($_GET['sort'], ['categoryId', 'categoryName', 'parentId']) ? $_GET['sort'] : 'categoryName';
$sortOrder = isset($_GET['order']) && $_GET['order'] === 'asc' ? 'ASC' : 'DESC';

$categories = getCategories($conn, null, $limit, $offset, $search, $sortColumn, $sortOrder);
$totalCategories = mysqli_fetch_assoc(mysqli_query($conn, "SELECT COUNT(*) as count FROM categories WHERE deletedAt IS NULL" . ($search ? " AND (categoryName LIKE '%$search%' OR Description LIKE '%$search%')" : "")))['count'];
$totalPages = max(1, ceil($totalCategories / $limit));

// Ensure page is valid
if ($page > $totalPages) {
    $page = $totalPages;
    $offset = ($page - 1) * $limit;
    $categories = getCategories($conn, null, $limit, $offset, $search, $sortColumn, $sortOrder);
}

$metrics = getCategoryMetrics($conn);
$allCategories = getAllCategories($conn);

// Fetch notifications
$notifications = [];
$unreadCount = 0;
$mutedCategories = isset($settings['muted_notification_categories']) ? (array)$settings['muted_notification_categories'] : [];
$query = "SELECT id, type, title, message, is_read, createdAt FROM admin_notifications WHERE adminId = ?";
if (!empty($mutedCategories)) {
    $query .= " AND type NOT IN (" . implode(',', array_fill(0, count($mutedCategories), '?')) . ")";
}
$query .= " ORDER BY createdAt DESC LIMIT 20";
$stmt = mysqli_prepare($conn, $query);
$params = [$_SESSION['admin_id']];
$types = 'i';
if (!empty($mutedCategories)) {
    $params = array_merge($params, $mutedCategories);
    $types .= str_repeat('s', count($mutedCategories));
}
mysqli_stmt_bind_param($stmt, $types, ...$params);
mysqli_stmt_execute($stmt);
$result = mysqli_stmt_get_result($stmt);
$notifications = mysqli_fetch_all($result, MYSQLI_ASSOC);
mysqli_stmt_close($stmt);
foreach ($notifications as $n) {
    if (!$n['is_read']) $unreadCount++;
}

// Fetch admin profile
$adminQuery = "SELECT adminId, adminName, email, phoneNumber, adminImage, role, permissions FROM admin WHERE adminId = ?";
$stmt = mysqli_prepare($conn, $adminQuery);
mysqli_stmt_bind_param($stmt, 'i', $_SESSION['admin_id']);
mysqli_stmt_execute($stmt);
$admin = mysqli_stmt_get_result($stmt)->fetch_assoc();
mysqli_stmt_close($stmt);
$permissions = $admin['permissions'] ? json_decode($admin['permissions'], true) : [];

$currentPage = 'categories.php';
?>

<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Categories - OfferHub Admin</title>
    <link rel="stylesheet" href="../../admin/assets/css/style.css">
    <link href="https://unpkg.com/boxicons@2.1.2/css/boxicons.min.css" rel="stylesheet">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.0.0/css/all.min.css">
    <script src="../../admin/assets/js/main.js" defer></script>
    <style>
        .metric-card-section { display: flex; gap: 1rem; margin-top: 2rem; }
        .main-content { min-height: 100vh; }
        .table-container { margin-top: 2rem; }
        .bulk-actions select, .bulk-actions button { height: 2.5rem; border-radius: 0.5rem; }
        .bulk-actions select { width: 200px; }
        .section-footer { display: flex; justify-content: space-between; align-items: center; }
        .pagination button { background: var(--orange); color: #fff; border: none; padding: 0.5rem; border-radius: 0.5rem; }
        .pagination button:disabled { background: var(--w2); cursor: not-allowed; }
    </style>
</head>
<body>
    <?php include __DIR__ . '/../../functions/alert.php'; ?>
    <div class="wrapper">
        <!-- Sidebar -->
        <?php include __DIR__ . '/../components/sidebar.php' ?>
        
        <main class="main-content">
            <header>
                <h1>Categories</h1>
                <div class="header-tools">
                    <div class="searchbar-container">
                        <input type="search" placeholder="Search categories" id="search-input" value="<?php echo htmlspecialchars($search); ?>">
                        <i class='bx bx-search'></i>
                    </div>
                    <div class="header-action">
                        <a href="#" class="admin-message"><i class='bx bx-message-square-dots'></i></a>
                        <button class="admin-notification-btn" onclick="openNotificationModal()">
                            <i class='bx bx-bell'></i>
                            <?php if ($unreadCount): ?>
                                <span class="unread-count"><?php echo $unreadCount; ?></span>
                            <?php endif; ?>
                        </button>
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
                                        <button class="active" onclick="filterNotifications('all')">All</button>
                                        <button onclick="filterNotifications('unread')">Unread (<?php echo $unreadCount; ?>)</button>
                                    </div>
                                    <div class="notification-nav-actions">
                                        <form method="POST" style="display:inline;">
                                            <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($_SESSION['csrf_token']); ?>">
                                            <input type="hidden" name="action" value="mark_all_read">
                                            <button type="submit"><i class='bx bx-check-double'></i> Mark all as read</button>
                                        </form>
                                    </div>
                                </div>
                                <div class="modal-body">
                                    <div class="notification-list">
                                        <?php if (empty($notifications)): ?>
                                            <p>No notifications available.</p>
                                        <?php else: ?>
                                            <?php $currentDate = ''; ?>
                                            <?php foreach ($notifications as $note): ?>
                                                <?php
                                                $notificationDate = date('Y-m-d', strtotime($note['createdAt']));
                                                if ($notificationDate !== $currentDate):
                                                    $currentDate = $notificationDate;
                                                    echo '<p class="list-title">' . ($notificationDate === date('Y-m-d') ? 'Today' : date('F d, Y', strtotime($notificationDate))) . '</p>';
                                                endif;
                                                ?>
                                                <div class="notification <?php echo $note['is_read'] ? '' : 'unread'; ?>">
                                                    <div class="notification-icon">
                                                        <?php
                                                        $icon = 'bx-bell';
                                                        if ($note['type'] === 'Orders') $icon = 'bx-cart';
                                                        elseif ($note['type'] === 'Products') $icon = 'bx-box';
                                                        elseif ($note['type'] === 'Customers') $icon = 'bx-user';
                                                        elseif ($note['type'] === 'Categories') $icon = 'bx-category';
                                                        elseif ($note['type'] === 'Reports') $icon = 'bx-bar-chart';
                                                        elseif ($note['type'] === 'Promotions') $icon = 'bx-gift';
                                                        elseif ($note['type'] === 'Security') $icon = 'bx-shield';
                                                        elseif ($note['type'] === 'Refunds') $icon = 'bx-money';
                                                        ?>
                                                        <i class='bx <?php echo $icon; ?>'></i>
                                                    </div>
                                                    <div class="notification-text">
                                                        <h4 class="text"><?php echo htmlspecialchars($note['title']); ?></h4>
                                                        <p class="message"><?php echo htmlspecialchars($note['message']); ?></p>
                                                        <p class="date"><?php echo date('F d, Y | h:i A', strtotime($note['createdAt'])); ?></p>
                                                    </div>
                                                </div>
                                            <?php endforeach; ?>
                                        <?php endif; ?>
                                    </div>
                                </div>
                                <div class="modal-footer">
                                    <button onclick="closeNotificationModal()">Close</button>
                                </div>
                            </div>
                        </div>
                    </div>
                    <div class="user-profile" onclick="toggleUserMenu()">
                        <img src="<?php echo htmlspecialchars($admin['adminImage'] ?: '/admin/assets/images/default-admin.png'); ?>" alt="User">
                        <div>
                            <h4><?php echo htmlspecialchars($admin['adminName']); ?></h4>
                            <p><?php echo ucfirst($admin['role']); ?></p>
                        </div>
                        <i class='bx bx-chevron-down'></i>
                    </div>
                    <div class="user-menu" id="user-menu">
                        <ul>
                            <li><a href="profile.php"><i class='bx bx-user'></i> View Profile</a></li>
                            <li><a href="settings.php"><i class='bx bx-cog'></i> Account Settings</a></li>
                            <li><a href="../logout.php"><i class='bx bx-log-out'></i> Logout</a></li>
                        </ul>
                    </div>
                </div>
            </header>
            <div class="metric-card-section">
                <div class="metric-card">
                    <div class="card-header">
                        <h4>All Categories</h4>
                        <div class="card-icon"><i class='bx bx-category'></i></div>
                    </div>
                    <div class="card-body">
                        <h2><?php echo $metrics['all']; ?></h2>
                        <div class="stats">
                            <p class="stats up">+0%</p>
                            <strong>from last week</strong>
                        </div>
                    </div>
                </div>
                <div class="metric-card">
                    <div class="card-header">
                        <h4>Main Categories</h4>
                        <div class="card-icon"><i class='bx bx-folder'></i></div>
                    </div>
                    <div class="card-body">
                        <h2><?php echo $metrics['main']; ?></h2>
                        <div class="stats">
                            <p class="stats down">+0%</p>
                            <strong>from last week</strong>
                        </div>
                    </div>
                </div>
                <div class="metric-card">
                    <div class="card-header">
                        <h4>Subcategories</h4>
                        <div class="card-icon"><i class='bx bx-folder-open'></i></div>
                    </div>
                    <div class="card-body">
                        <h2><?php echo $metrics['sub']; ?></h2>
                        <div class="stats">
                            <p class="stats up">+0%</p>
                            <strong>from last week</strong>
                        </div>
                    </div>
                </div>
                <div class="metric-card">
                    <div class="card-header">
                        <h4>Nested Categories</h4>
                        <div class="card-icon"><i class='bx bx-layer'></i></div>
                    </div>
                    <div class="card-body">
                        <h2><?php echo $metrics['nested']; ?></h2>
                        <div class="stats">
                            <p class="stats up">+0%</p>
                            <strong>from last week</strong>
                        </div>
                    </div>
                </div>
            </div>
            <div class="table-container">
                <div class="section-header">
                    <h4>Manage Categories</h4>
                    <div class="table-tools">
                        <a href="add_category.php?_csrf=<?php echo urlencode($_SESSION['csrf_token']); ?>">Add Category</a>
                        <button onclick="exportToCSV()">Export to CSV</button>
                    </div>
                </div>
                <div class="section-body">
                    <form id="bulk-form" action="categories.php" method="POST">
                        <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($_SESSION['csrf_token']); ?>">
                        <input type="hidden" name="action" value="bulk">
                        <input type="hidden" name="bulkAction" id="bulkAction">
                        <table>
                            <thead>
                                <tr>
                                    <th><input type="checkbox" id="select-all" onclick="toggleSelectAll()"></th>
                                    <th onclick="sortTable('categoryId')">ID <i class='bx <?php echo $sortColumn === 'categoryId' ? ($sortOrder === 'ASC' ? 'bx-up-arrow-alt' : 'bx-down-arrow-alt') : 'bx-expand-vertical'; ?>'></i></th>
                                    <th onclick="sortTable('categoryName')">Category <i class='bx <?php echo $sortColumn === 'categoryName' ? ($sortOrder === 'ASC' ? 'bx-up-arrow-alt' : 'bx-down-arrow-alt') : 'bx-expand-vertical'; ?>'></i></th>
                                    <th>Description</th>
                                    <th onclick="sortTable('parentId')">Parent Category <i class='bx <?php echo $sortColumn === 'parentId' ? ($sortOrder === 'ASC' ? 'bx-up-arrow-alt' : 'bx-down-arrow-alt') : 'bx-expand-vertical'; ?>'></i></th>
                                    <th>Action</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php if (empty($categories)): ?>
                                    <tr><td colspan="6">No categories found.</td></tr>
                                <?php else: ?>
                                    <?php foreach ($categories as $category): ?>
                                        <tr>
                                            <td><input type="checkbox" name="categoryIds[]" class="row-checkbox" value="<?php echo htmlspecialchars($category['categoryId']); ?>"></td>
                                            <td><?php echo htmlspecialchars($category['categoryId']); ?></td>
                                            <td>
                                                <div class="text-image">
                                                    <div class="category-image image">
                                                        <img src="<?php echo htmlspecialchars($category['categoryImg'] ? '/admin/' . $category['categoryImg'] : '/admin/assets/images/default-category.png'); ?>" alt="<?php echo htmlspecialchars($category['categoryName']); ?>">
                                                    </div>
                                                    <p class="category-name text"><?php echo htmlspecialchars($category['categoryName']); ?></p>
                                                </div>
                                            </td>
                                            <td><?php echo htmlspecialchars($category['Description'] ?? 'No description'); ?></td>
                                            <td><?php echo htmlspecialchars(getCategoryName($conn, $category['parentId'])); ?></td>
                                            <td>
                                                <div class="table-action">
                                                    <a href="add_category.php?edit=<?php echo htmlspecialchars($category['categoryId']); ?>&_csrf=<?php echo urlencode($_SESSION['csrf_token']); ?>" class="edit" title="Edit">
                                                        <button><i class='bx bx-edit'></i></button>
                                                    </a>
                                                    <button type="button" onclick="deleteCategory(<?php echo htmlspecialchars($category['categoryId']); ?>)" title="Delete">
                                                        <i class='bx bx-trash'></i>
                                                    </button>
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
                        <select id="bulk-actions" onchange="if (this.value === 'change-parent') showParentModal(); else document.getElementById('bulkAction').value = this.value;">
                            <option value="">Bulk Actions</option>
                            <option value="delete">Delete Selected</option>
                            <option value="change-parent">Change Parent Category</option>
                        </select>
                        <button onclick="applyBulkAction()">Apply</button>
                    </div>
                    <div class="pagination">
                        <button onclick="changePage(<?php echo $page - 1; ?>)" <?php echo $page <= 1 ? 'disabled' : ''; ?>><i class='bx bx-chevron-left'></i></button>
                        <span>Page <?php echo $page; ?> of <?php echo $totalPages; ?></span>
                        <button onclick="changePage(<?php echo $page + 1; ?>)" <?php echo $page >= $totalPages ? 'disabled' : ''; ?>><i class='bx bx-chevron-right'></i></button>
                    </div>
                </div>
            </div>
            <div id="parent-modal" class="modal" style="display: none;">
                <div class="modal-content">
                    <div class="modal-header">
                        <h4>Select Parent Category</h4>
                        <button class="close-modal" onclick="document.getElementById('parent-modal').style.display = 'none'">×</button>
                    </div>
                    <div class="modal-body">
                        <select id="newParentId" name="newParentId">
                            <option value="">None (Main Category)</option>
                            <?php foreach ($allCategories as $cat): ?>
                                <option value="<?php echo htmlspecialchars($cat['categoryId']); ?>"><?php echo htmlspecialchars($cat['categoryName']); ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="modal-footer">
                        <button onclick="submitParentChange()">Apply</button>
                        <button onclick="document.getElementById('parent-modal').style.display = 'none'">Cancel</button>
                    </div>
                </div>
            </div>
            <footer>
                <p>Copyright © 2025 OfferHub <a href="#">Privacy Policy</a> <a href="#">Terms & Conditions</a> <a href="#">Contact</a></p>
            </footer>
        </main>
    </div>
    <script>
        const csrfToken = '<?php echo htmlspecialchars($_SESSION['csrf_token']); ?>';

        function toggleSelectAll() {
            const selectAll = document.getElementById('select-all');
            document.querySelectorAll('.row-checkbox').forEach(cb => cb.checked = selectAll.checked);
        }

        function filterTable(input) {
            const search = input.value.trim();
            window.location.href = `categories.php?page=1${search ? '&search=' + encodeURIComponent(search) : ''}&sort=<?php echo $sortColumn; ?>&order=<?php echo $sortOrder; ?>&_csrf=${encodeURIComponent(csrfToken)}`;
        }

        function sortTable(column) {
            const columns = ['categoryId', 'categoryId', 'categoryName', 'parentId'];
            const currentOrder = '<?php echo strtolower($sortOrder); ?>';
            const newOrder = currentOrder === 'asc' ? 'desc' : 'asc';
            const search = document.getElementById('search-input').value;
            window.location.href = `categories.php?page=1&sort=${columns[column]}&order=${newOrder}${search ? '&search=' + encodeURIComponent(search) : ''}&_csrf=${encodeURIComponent(csrfToken)}`;
        }

        function exportToCSV() {
            window.location.href = `categories.php?export=csv&_csrf=${encodeURIComponent(csrfToken)}`;
        }

        function deleteCategory(categoryId) {
            if (confirm('Are you sure you want to delete this category?')) {
                const form = document.createElement('form');
                form.method = 'POST';
                form.action = 'categories.php';
                form.innerHTML = `
                    <input type="hidden" name="csrf_token" value="${csrfToken}">
                    <input type="hidden" name="action" value="delete">
                    <input type="hidden" name="categoryId" value="${categoryId}">
                `;
                document.body.appendChild(form);
                form.submit();
            }
        }

        function showParentModal() {
            document.getElementById('parent-modal').style.display = 'flex';
        }

        function submitParentChange() {
            const newParentId = document.getElementById('newParentId').value;
            document.getElementById('bulkAction').value = 'change-parent';
            const input = document.createElement('input');
            input.type = 'hidden';
            input.name = 'newParentId';
            input.value = newParentId;
            document.getElementById('bulk-form').appendChild(input);
            document.getElementById('bulk-form').submit();
        }

        function applyBulkAction() {
            <?php if (!isSuperAdmin() && !hasPermission('manage_categories')): ?>
                window.showAlert('error', 'Permission Denied', 'You do not have permission to perform this action.');
                return;
            <?php endif; ?>
            const bulkAction = document.getElementById('bulk-actions').value;
            const selected = document.querySelectorAll('.row-checkbox:checked');
            if (!selected.length) {
                window.showAlert('error', 'No Selection', 'No categories selected.');
                return;
            }
            if (bulkAction === 'delete') {
                if (confirm('Are you sure you want to delete the selected categories?')) {
                    document.getElementById('bulkAction').value = 'delete';
                    document.getElementById('bulk-form').submit();
                }
            } else if (bulkAction === 'change-parent') {
                showParentModal();
            }
        }

        function changePage(page) {
            if (page < 1 || page > <?php echo $totalPages; ?>) return;
            window.location.href = `categories.php?page=${page}&sort=<?php echo $sortColumn; ?>&order=<?php echo $sortOrder; ?><?php echo $search ? '&search=' . urlencode($search) : ''; ?>&_csrf=${encodeURIComponent(csrfToken)}`;
        }

        function filterNotifications(type) {
            document.querySelectorAll('.notification').forEach(n => {
                n.style.display = type === 'unread' && !n.classList.contains('unread') ? 'none' : 'flex';
            });
            document.querySelectorAll('.notification-nav-buttons button').forEach(btn => btn.classList.remove('active'));
            event.target.classList.add('active');
        }

        function openNotificationModal() {
            document.getElementById('notification-modal').style.display = 'flex';
        }

        function closeNotificationModal() {
            document.getElementById('notification-modal').style.display = 'none';
        }

        document.getElementById('search-input').addEventListener('keyup', function(e) {
            if (e.key === 'Enter') filterTable(this);
        });
    </script>
</body>
</html>