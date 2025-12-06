<?php
session_start();
require_once __DIR__ . '/../middleware/auth.php';
require_once __DIR__ . '/../functions/permissions.php';
require_once __DIR__ . '/../../functions/alert_helper.php';
require_once __DIR__ . '/../../config/config.php';

// Restrict to users with manage_brands permission or superadmin
if (!isSuperAdmin() && !hasPermission('manage_brands')) {
    setAlert('error', 'Permission Denied', 'You do not have permission to manage brands.');
    header('Location: dashboard.php');
    exit;
}

// Database connection
global $conn;

// Pagination settings
$perPage = 5;
$page = isset($_GET['page']) && is_numeric($_GET['page']) ? max(1, intval($_GET['page'])) : 1;
$offset = ($page - 1) * $perPage;

// Search and sorting
$search = isset($_GET['search']) ? mysqli_real_escape_string($conn, trim($_GET['search'])) : '';
$sortColumn = isset($_GET['sort']) ? $_GET['sort'] : 'name';
$sortOrder = isset($_GET['order']) && $_GET['order'] === 'asc' ? 'ASC' : 'DESC';
$validColumns = ['brandId', 'name', 'description'];
$sortColumn = in_array($sortColumn, $validColumns) ? $sortColumn : 'name';

// Fetch brand metrics
$metrics = [
    'total' => 0,
    'on_promotion' => 0,
    'with_social' => 0,
    'inactive' => 0
];

// Total brands
$query = "SELECT COUNT(*) as total FROM brands";
$result = mysqli_query($conn, $query);
$metrics['total'] = mysqli_fetch_assoc($result)['total'];
mysqli_free_result($result);

// Brands on promotion
$query = "SELECT COUNT(*) as total FROM brands WHERE promotionText IS NOT NULL AND promotionEndDate > NOW()";
$result = mysqli_query($conn, $query);
$metrics['on_promotion'] = mysqli_fetch_assoc($result)['total'];
mysqli_free_result($result);

// Brands with social media
$query = "SELECT COUNT(*) as total FROM brands WHERE facebookURL IS NOT NULL OR twitterURL IS NOT NULL OR instagramURL IS NOT NULL";
$result = mysqli_query($conn, $query);
$metrics['with_social'] = mysqli_fetch_assoc($result)['total'];
mysqli_free_result($result);

// Inactive brands (placeholder: no clear definition, assume brands with no promotion)
$query = "
    SELECT COUNT(*) as total
    FROM brands b
    LEFT JOIN products p ON b.brandId = p.brandId
    WHERE p.brandId IS NULL
";
$result = mysqli_query($conn, $query);
$metrics['inactive'] = mysqli_fetch_assoc($result)['total'];

// Fetch brands with search, sorting, and pagination
$where = $search ? "WHERE name LIKE '%$search%' OR description LIKE '%$search%'" : '';
$query = "
    SELECT brandId, name, logoURL, description, facebookURL, twitterURL, instagramURL, promotionText, promotionEndDate
    FROM brands
    $where
    ORDER BY $sortColumn $sortOrder
    LIMIT ? OFFSET ?
";

$stmt = mysqli_prepare($conn, $query);
mysqli_stmt_bind_param($stmt, 'ii', $perPage, $offset);
mysqli_stmt_execute($stmt);
$result = mysqli_stmt_get_result($stmt);
$brands = mysqli_fetch_all($result, MYSQLI_ASSOC);
mysqli_stmt_close($stmt);

// Fetch total brands for pagination
if ($search) {
    $searchLike = '%' . $search . '%';
    $query = "SELECT COUNT(*) as total FROM brands WHERE name LIKE ? OR description LIKE ?";
    $stmt = mysqli_prepare($conn, $query);
    mysqli_stmt_bind_param($stmt, 'ss', $searchLike, $searchLike);
    mysqli_stmt_execute($stmt);
    $result = mysqli_stmt_get_result($stmt);
    $totalBrands = mysqli_fetch_assoc($result)['total'];
    mysqli_stmt_close($stmt);
} else {
    $query = "SELECT COUNT(*) as total FROM brands";
    $result = mysqli_query($conn, $query);
    $totalBrands = mysqli_fetch_assoc($result)['total'];
    mysqli_free_result($result);
}

// Calculate total pages
$totalPages = max(1, ceil($totalBrands / $perPage));

// Ensure the current page is within valid range
if ($page > $totalPages) {
    $page = $totalPages;
}
$offset = ($page - 1) * $perPage;

// Handle bulk actions
if ($_SERVER['REQUEST_METHOD'] === 'POST' && verifyCsrfToken($_POST['csrf_token']) && isset($_POST['action'])) {
    try {
        $action = $_POST['action'];
        $selectedIds = $_POST['selected_ids'] ?? [];
        $selectedIds = array_map('intval', $selectedIds);

        if (empty($selectedIds)) {
            throw new Exception('No brands selected.');
        }

        $placeholders = implode(',', array_fill(0, count($selectedIds), '?'));
        $ip = $_SERVER['REMOTE_ADDR'];

        switch ($action) {
            case 'delete':
                $query = "DELETE FROM brands WHERE brandId IN ($placeholders)";
                $stmt = mysqli_prepare($conn, $query);
                mysqli_stmt_bind_param($stmt, str_repeat('i', count($selectedIds)), ...$selectedIds);
                mysqli_stmt_execute($stmt);
                mysqli_stmt_close($stmt);

                // Log action
                $logQuery = "INSERT INTO audit_logs (adminId, action, resource, ip, createdAt) VALUES (?, 'delete_brands', ?, ?, NOW())";
                $stmt = mysqli_prepare($conn, $logQuery);
                $resource = 'brands_' . implode(',', $selectedIds);
                mysqli_stmt_bind_param($stmt, 'iss', $_SESSION['admin_id'], $resource, $ip);
                mysqli_stmt_execute($stmt);
                mysqli_stmt_close($stmt);

                setAlert('success', 'Brands Deleted', 'Selected brands have been deleted successfully.');
                break;

            case 'archive':
                $query = "UPDATE brands SET promotionText = NULL, promotionEndDate = NULL WHERE brandId IN ($placeholders)";
                $stmt = mysqli_prepare($conn, $query);
                mysqli_stmt_bind_param($stmt, str_repeat('i', count($selectedIds)), ...$selectedIds);
                mysqli_stmt_execute($stmt);
                mysqli_stmt_close($stmt);

                // Log action
                $logQuery = "INSERT INTO audit_logs (adminId, action, resource, ip, createdAt) VALUES (?, 'archive_brands', ?, ?, NOW())";
                $stmt = mysqli_prepare($conn, $logQuery);
                mysqli_stmt_bind_param($stmt, 'iss', $_SESSION['admin_id'], $resource, $ip);
                mysqli_stmt_execute($stmt);
                mysqli_stmt_close($stmt);

                setAlert('success', 'Brands Archived', 'Selected brands have been archived successfully.');
                break;

            default:
                throw new Exception('Invalid bulk action.');
        }
    } catch (Exception $e) {
        setAlert('error', 'Error', $e->getMessage());
    }
    header('Location: brands.php?page=' . $page . ($search ? '&search=' . urlencode($search) : '') . ($sortColumn ? '&sort=' . $sortColumn . '&order=' . strtolower($sortOrder) : ''));
    exit;
}

// Handle individual delete
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['delete_id']) && verifyCsrfToken($_POST['csrf_token'])) {
    try {
        $deleteId = (int)$_POST['delete_id'];
        $query = "DELETE FROM brands WHERE brandId = ?";
        $stmt = mysqli_prepare($conn, $query);
        mysqli_stmt_bind_param($stmt, 'i', $deleteId);
        mysqli_stmt_execute($stmt);
        mysqli_stmt_close($stmt);

        // Log action
        $logQuery = "INSERT INTO audit_logs (adminId, action, resource, ip, createdAt) VALUES (?, 'delete_brand', ?, ?, NOW())";
        $stmt = mysqli_prepare($conn, $logQuery);
        $ip = $_SERVER['REMOTE_ADDR'];
        $resource = 'brand_' . $deleteId;
        mysqli_stmt_bind_param($stmt, 'iss', $_SESSION['admin_id'], $resource, $ip);
        mysqli_stmt_execute($stmt);
        mysqli_stmt_close($stmt);

        setAlert('success', 'Brand Deleted', 'Brand has been deleted successfully.');
    } catch (Exception $e) {
        setAlert('error', 'Error', $e->getMessage());
    }
    header('Location: brands.php?page=' . $page . ($search ? '&search=' . urlencode($search) : '') . ($sortColumn ? '&sort=' . $sortColumn . '&order=' . strtolower($sortOrder) : ''));
    exit;
}

// Handle inline edit via AJAX
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['inline_edit']) && verifyCsrfToken($_POST['csrf_token'])) {
    try {
        $brandId = (int)$_POST['brandId'];
        $field = mysqli_real_escape_string($conn, $_POST['field']);
        $value = mysqli_real_escape_string($conn, trim($_POST['value']));

        $validFields = ['name', 'description', 'facebookURL', 'twitterURL', 'instagramURL'];
        if (!in_array($field, $validFields)) {
            throw new Exception('Invalid field.');
        }

        // Validate URLs for social media
        if (in_array($field, ['facebookURL', 'twitterURL', 'instagramURL']) && $value && !filter_var($value, FILTER_VALIDATE_URL)) {
            throw new Exception('Invalid URL format.');
        }

        $query = "UPDATE brands SET $field = ? WHERE brandId = ?";
        $stmt = mysqli_prepare($conn, $query);
        mysqli_stmt_bind_param($stmt, 'si', $value, $brandId);
        mysqli_stmt_execute($stmt);
        mysqli_stmt_close($stmt);

        // Log action
        $logQuery = "INSERT INTO audit_logs (adminId, action, resource, ip, createdAt) VALUES (?, 'edit_brand', ?, ?, NOW())";
        $stmt = mysqli_prepare($conn, $logQuery);
        $ip = $_SERVER['REMOTE_ADDR'];
        $resource = "brand_{$brandId}_{$field}";
        mysqli_stmt_bind_param($stmt, 'iss', $_SESSION['admin_id'], $resource, $ip);
        mysqli_stmt_execute($stmt);
        mysqli_stmt_close($stmt);

        echo json_encode(['success' => true]);
        exit;
    } catch (Exception $e) {
        echo json_encode(['success' => false, 'error' => $e->getMessage()]);
        exit;
    }
}

// Handle CSV export
if (isset($_GET['export']) && $_GET['export'] === 'csv') {
    if (!isSuperAdmin() && !hasPermission('export_data')) {
        setAlert('error', 'Permission Denied', 'You do not have permission to export data.');
        header('Location: brands.php?page=' . $page . ($search ? '&search=' . urlencode($search) : '') . ($sortColumn ? '&sort=' . $sortColumn . '&order=' . strtolower($sortOrder) : ''));
        exit;
    }
    // Fetch all brands
    $query = "
        SELECT brandId, name, description, facebookURL, twitterURL, instagramURL, promotionText, promotionEndDate
        FROM brands
        ORDER BY name ASC
    ";
    $result = mysqli_query($conn, $query);
    $row = mysqli_fetch_all($result, MYSQLI_ASSOC);
    mysqli_free_result($result);

    // Set headers for CSV download
    header('Content-Type: text/csv');
    header('Content-Disposition: attachment; filename="brands.csv"');

    // Output CSV data
    while ($row = mysqli_fetch_assoc($result)) {
        $promotion = $row['promotionText'] && $row['promotionEndDate'] && strtotime($row['promotionEndDate']) > time()
            ? $row['promotionText'] . ' (Ends: ' . date('F j, Y', strtotime($row['promotionEndDate'])) . ')'
            : ($row['promotionText'] ? 'Expired' : 'None');
        fputcsv($output, [
            $row['brandId'],
            $row['name'],
            $row['description'],
            $row['facebookURL'] ?? '',
            $row['twitterURL'] ?? '',
            $row['instagramURL'] ?? '',
            $promotion,
            $row['promotionEndDate'] ? date('F j, Y', strtotime($row['promotionEndDate'])) : ''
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

$currentPage = 'brands.php';
?>

<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Brands - OfferHub Admin</title>
    <link rel="stylesheet" href="../../admin/assets/css/style.css">
    <link href="https://unpkg.com/boxicons@2.1.2/css/boxicons.min.css" rel="stylesheet">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.0.0/css/all.min.css">
    <script src="../../admin/assets/js/main.js"></script>
    <style>
        .metric-card-section { height: 15%; margin-top: 4rem; }
        .main-content { height: 1200px; }
        .table-container { height: 32%; }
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
                <h1>Brands</h1>
                <div class="header-tools">
                    <div class="searchbar-container">
                        <input type="search" placeholder="Search stock, order, etc.">
                        <i class='bx bx-search'></i>
                    </div>
                    <div class="header-action">
                        <a href="#" class="admin-message"><i class='bx bx-message-square-dots'></i></a>
                        <button class="admin-notification-btn" onclick="openNotificationModal()"><i class='bx bx-bell'></i></button>
                        <div id="modal" class="notification-modal" style="display: none;">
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
                        <h4>All Brands</h4>
                        <div class="card-icon">
                            <i class='bx bx-store'></i>
                        </div>
                    </div>
                    <div class="card-body">
                        <h2><?php echo number_format($metrics['total']); ?></h2>
                        <div class="stats">
                            <p class="stats up">+3.5%</p>
                            <strong>from last week</strong>
                        </div>
                    </div>
                </div>
                <div class="metric-card">
                    <div class="card-header">
                        <h4>Brands on Promotion</h4>
                        <div class="card-icon">
                            <i class='bx bx-megaphone'></i>
                        </div>
                    </div>
                    <div class="card-body">
                        <h2><?php echo number_format($metrics['on_promotion']); ?></h2>
                        <div class="stats">
                            <p class="stats up">+5.2%</p>
                            <strong>from last week</strong>
                        </div>
                    </div>
                </div>
                <div class="metric-card">
                    <div class="card-header">
                        <h4>Brands with Social Media</h4>
                        <div class="card-icon">
                            <i class='bx bx-world'></i>
                        </div>
                    </div>
                    <div class="card-body">
                        <h2><?php echo number_format($metrics['with_social']); ?></h2>
                        <div class="stats">
                            <p class="stats down">-1.8%</p>
                            <strong>from last week</strong>
                        </div>
                    </div>
                </div>
                <div class="metric-card">
                    <div class="card-header">
                        <h4>Inactive Brands</h4>
                        <div class="card-icon">
                            <i class='bx bx-block'></i>
                        </div>
                    </div>
                    <div class="card-body">
                        <h2><?php echo number_format($metrics['inactive']); ?></h2>
                        <div class="stats">
                            <p class="stats up">+2.3%</p>
                            <strong>from last week</strong>
                        </div>
                    </div>
                </div>
            </div>
            <div class="table-container">
                <div class="section-header">
                    <h4>Manage Brands</h4>
                    <div class="table-tools">
                        <div class="searchbar-container">
                            <i class='bx bx-search'></i>
                            <input type="search" placeholder="Search Brands" id="search-input" value="<?php echo htmlspecialchars($search); ?>">
                        </div>
                        <button onclick="exportToCSV()">Export to CSV</button>
                        <a href="add_brand.php">Add Brand</a>
                    </div>
                </div>
                <div class="section-body">
                    <form id="bulk-action-form" method="POST">
                        <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($_SESSION['csrf_token']); ?>">
                        <input type="hidden" name="action" id="bulk-action-value">
                        <?php if (empty($brands)): ?>
                            <p>No brands found. Click "Add Brand" to create one.</p>
                        <?php else: ?>
                            <table>
                                <thead>
                                    <tr>
                                        <th><input type="checkbox" id="select-all" onclick="toggleSelectAll()"></th>
                                        <th onclick="sortTable('brandId')">Brand ID <i class='bx bx-expand-vertical'></i></th>
                                        <th onclick="sortTable('name')">Brand Name <i class='bx bx-expand-vertical'></i></th>
                                        <th>Logo</th>
                                        <th onclick="sortTable('description')">Description <i class='bx bx-expand-vertical'></i></th>
                                        <th>Social Media</th>
                                        <th>Promotion</th>
                                        <?php if (isSuperAdmin() || hasPermission('manage_brands')): ?>
                                            <th>Action</th>
                                        <?php endif; ?>
                                    </tr>
                                </thead>
                                <tbody>
                                    <?php foreach ($brands as $brand): ?>
                                        <tr>
                                            <td><input type="checkbox" class="row-checkbox" name="selected_ids[]" value="<?php echo $brand['brandId']; ?>"></td>
                                            <td data-label="ID"><?php echo htmlspecialchars($brand['brandId']); ?></td>
                                            <td contenteditable="<?php echo isSuperAdmin() || hasPermission('manage_brands') ? 'true' : 'false'; ?>" data-label="Name" data-field="name" data-id="<?php echo $brand['brandId']; ?>">
                                                <?php echo htmlspecialchars($brand['name']); ?>
                                            </td>
                                            <td data-label="Logo">
                                                <div class="image">
                                                    <img src="<?php echo htmlspecialchars($brand['logoURL'] ? '../../' . $brand['logoURL'] : '../../public/assets/images/default-logo.png'); ?>" alt="<?php echo htmlspecialchars($brand['name']); ?>">
                                                </div>
                                            </td>
                                            <td contenteditable="<?php echo isSuperAdmin() || hasPermission('manage_brands') ? 'true' : 'false'; ?>" data-label="Description" data-field="description" data-id="<?php echo $brand['brandId']; ?>">
                                                <?php echo htmlspecialchars(substr($brand['description'] ?? 'No description', 0, 50)); ?>
                                                <?php if (strlen($brand['description'] ?? '') > 50): ?>...<?php endif; ?>
                                            </td>
                                            <td data-label="Social Media">
                                                <div class="social-links">
                                                    <input type="url" <?php echo !isSuperAdmin() && !hasPermission('manage_social_media') ? 'readonly' : ''; ?> placeholder="Facebook URL" data-field="facebookURL" data-id="<?php echo $brand['brandId']; ?>" value="<?php echo htmlspecialchars($brand['facebookURL'] ?? ''); ?>">
                                                    <input type="url" <?php echo !isSuperAdmin() && !hasPermission('manage_social_media') ? 'readonly' : ''; ?> placeholder="Twitter URL" data-field="twitterURL" data-id="<?php echo $brand['brandId']; ?>" value="<?php echo htmlspecialchars($brand['twitterURL'] ?? ''); ?>">
                                                    <input type="url" <?php echo !isSuperAdmin() && !hasPermission('manage_social_media') ? 'readonly' : ''; ?> placeholder="Instagram URL" data-field="instagramURL" data-id="<?php echo $brand['brandId']; ?>" value="<?php echo htmlspecialchars($brand['instagramURL'] ?? ''); ?>">
                                                </div>
                                            </td>
                                            <td data-label="Promotion">
                                                <?php if ($brand['promotionText'] && $brand['promotionEndDate'] && strtotime($brand['promotionEndDate']) > time()): ?>
                                                    <strong><?php echo htmlspecialchars($brand['promotionText']); ?></strong><br>
                                                    Ends: <?php echo date('F j, Y', strtotime($brand['promotionEndDate'])); ?>
                                                <?php elseif ($brand['promotionText']): ?>
                                                    Expired
                                                <?php else: ?>
                                                    None
                                                <?php endif; ?>
                                            </td>
                                            <?php if (isSuperAdmin() || hasPermission('manage_brands')): ?>
                                                <td data-label="Actions">
                                                    <div class="table-action">
                                                        <a href="add_brand.php?brandId=<?php echo htmlspecialchars($brand['brandId']); ?>" title="Edit"><button><i class='bx bx-edit'></i></button></a>
                                                        <form method="POST" style="display: inline;" onsubmit="return confirm('Are you sure you want to delete this brand?');">
                                                            <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($_SESSION['csrf_token']); ?>">
                                                            <input type="hidden" name="delete_id" value="<?php echo htmlspecialchars($brand['brandId']); ?>">
                                                            <button type="submit" title="Delete"><i class='bx bx-trash'></i></button>
                                                        </form>
                                                        <button title="Save" onclick="saveRow(this, <?php echo $brand['brandId']; ?>)"><i class='bx bx-save'></i></button>
                                                    </div>
                                                </td>
                                            <?php endif; ?>
                                        </tr>
                                    <?php endforeach; ?>
                                </tbody>
                            </table>
                        <?php endif; ?>
                    </form>
                </div>
                <div class="section-footer">
                    <?php if (isSuperAdmin() || hasPermission('manage_brands')): ?>
                        <div class="bulk-actions">
                            <select id="bulk-actions" onchange="handleBulkAction(this.value)">
                                <option value="">Bulk Actions</option>
                                <option value="delete">Delete Selected</option>
                                <option value="archive">Archive Selected</option>
                            </select>
                            <button onclick="applyBulkAction()">Apply</button>
                        </div>
                    <?php endif; ?>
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
    <script>
        function toggleSelectAll() {
            const selectAll = document.getElementById('select-all');
            const checkboxes = document.querySelectorAll('.row-checkbox');
            checkboxes.forEach(checkbox => checkbox.checked = selectAll.checked);
        }

        function handleBulkAction(action) {
            if (!action) return;
            document.getElementById('bulk-action-value').value = action;
            applyBulkAction();
        }

        function applyBulkAction() {
            const selectedRows = document.querySelectorAll('.row-checkbox:checked');
            if (selectedRows.length === 0) {
                alert('No brands selected.');
                return;
            }

            const action = document.getElementById('bulk-action-value').value;
            if (action === 'delete' && !confirm('Are you sure you want to delete the selected brands? This action cannot be undone.')) {
                return;
            }

            if (action === 'archive' && !confirm('Are you sure you want to archive the selected brands?')) {
                return;
            }

            document.getElementById('bulk-action-form').submit();
        }

        function exportToCSV() {
            window.location.href = 'brands.php?export=csv';
        }

        function changePage(page) {
            const search = document.getElementById('search-input').value;
            window.location.href = `brands.php?page=${page}${search ? '&search=' + encodeURIComponent(search) : ''}<?php echo $sortColumn ? '&sort=' . $sortColumn . '&order=' . strtolower($sortOrder) : ''; ?>`;
        }

        function sortTable(column) {
            const columns = ['brandId', 'name', 'description'];
            const currentOrder = '<?php echo strtolower($sortOrder); ?>';
            const newOrder = currentOrder === 'desc' ? 'asc' : 'desc';
            const search = document.getElementById('search-input').value;
            window.location.href = `brands.php?page=1&sort=${columns[column]}&order=${newOrder}${search ? '&search=' + encodeURIComponent(search) : ''}`;
        }

        function filterTable() {
            const search = document.getElementById('search-input').value;
            window.location.href = `brands.php?page=1${search ? '&search=' + encodeURIComponent(search) : ''}<?php echo $sortColumn ? '&sort=' . $sortColumn . '&order=' . strtolower($sortOrder) : ''; ?>`;
        }

        function saveRow(button, brandId) {
            const row = button.closest('tr');
            const fields = {
                name: row.querySelector('[data-field="name"]').textContent.trim(),
                description: row.querySelector('[data-field="description"]').textContent.trim(),
                facebookURL: row.querySelector('[data-field="facebookURL"]').value.trim(),
                twitterURL: row.querySelector('[data-field="twitterURL"]').value.trim(),
                instagramURL: row.querySelector('[data-field="instagramURL"]').value.trim()
            };

            for (const [field, value] of Object.entries(fields)) {
                fetch('', {
                    method: 'POST',
                    headers: {
                        'Content-Type': 'application/x-www-form-urlencoded'
                    },
                    body: `inline_edit=true&csrf_token=<?php echo urlencode($_SESSION['csrf_token']); ?>&brandId=${brandId}&field=${field}&value=${encodeURIComponent(value)}`
                })
                    .then(response => response.json())
                    .then(data => {
                        if (data.success) {
                            alert(`Brand ${field} updated successfully.`);
                        } else {
                            alert(`Failed to update ${field}: ${data.error}`);
                        }
                    })
                    .catch(error => {
                        alert(`Error updating ${field}: ${error.message}`);
                    });
            }
        }

        function openNotificationModal() {
            document.getElementById('modal').style.display = 'flex';
        }

        function closeNotificationModal() {
            document.getElementById('modal').style.display = 'none';
        }
    </script>
</body>
</html>