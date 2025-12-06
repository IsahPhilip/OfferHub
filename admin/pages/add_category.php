<?php
session_start();
require_once __DIR__ . '/../middleware/auth.php';
require_once __DIR__ . '/../functions/permissions.php';
require_once __DIR__ . '/../../functions/alert_helper.php';
require_once __DIR__ . '/../../config/config.php';

// Restrict to users with manage_categories permission or superadmin
requirePermission('manage_categories');

// Database connection
global $conn;

// Function to fetch all categories hierarchically for dropdown
function getAllCategories($conn, $parentId = null, $prefix = '', $excludeId = null) {
    $query = "SELECT categoryId, parentId, categoryName, Description, categoryImg 
              FROM categories 
              WHERE parentId " . ($parentId === null ? "IS NULL" : "= ?") . " 
              ORDER BY categoryName ASC";
    $stmt = mysqli_prepare($conn, $query);
    if ($parentId !== null) {
        mysqli_stmt_bind_param($stmt, "i", $parentId);
    }
    mysqli_stmt_execute($stmt);
    $result = mysqli_stmt_get_result($stmt);
    $categories = mysqli_fetch_all($result, MYSQLI_ASSOC);
    mysqli_stmt_close($stmt);

    $result = [];
    foreach ($categories as $category) {
        if ($excludeId && $category['categoryId'] == $excludeId) {
            continue;
        }
        $result[] = [
            'categoryId' => $category['categoryId'],
            'categoryName' => $prefix . $category['categoryName'],
            'Description' => $category['Description'],
            'categoryImg' => $category['categoryImg']
        ];
        $subCategories = getAllCategories($conn, $category['categoryId'], $prefix . '— ', $excludeId);
        $result = array_merge($result, $subCategories);
    }
    return $result;
}

// Initialize variables
$errors = [];
$success = '';
$action = 'add';
$name = '';
$description = '';
$parentId = null;
$categoryImg = null;
$categoryId = null;

// Load category data for editing
if (isset($_GET['edit']) && is_numeric($_GET['edit'])) {
    $action = 'edit';
    $categoryId = intval($_GET['edit']);
    $query = "SELECT categoryId, categoryName, Description, parentId, categoryImg FROM categories WHERE categoryId = ?";
    $stmt = mysqli_prepare($conn, $query);
    mysqli_stmt_bind_param($stmt, "i", $categoryId);
    mysqli_stmt_execute($stmt);
    $category = mysqli_fetch_assoc(mysqli_stmt_get_result($stmt));
    mysqli_stmt_close($stmt);
    if ($category) {
        $name = $category['categoryName'];
        $description = $category['Description'];
        $parentId = $category['parentId'];
        $categoryImg = $category['categoryImg'];
    } else {
        $errors[] = 'Category not found.';
        $action = 'add';
        $categoryId = null;
    }
}

// Handle form submission
if ($_SERVER['REQUEST_METHOD'] === 'POST' && verifyCsrfToken($_POST['csrf_token'] ?? '')) {
    $action = $_POST['action'] ?? 'add';
    try {
        $name = trim($_POST['categoryName'] ?? '');
        $description = trim($_POST['description'] ?? '');
        $parentId = !empty($_POST['parentId']) ? intval($_POST['parentId']) : null;

        // Validate inputs
        if (empty($name)) {
            $errors[] = 'Category name is required.';
        }
        if (strlen($name) > 100) {
            $errors[] = 'Category name must be 100 characters or less.';
        }
        if (strlen($description) > 255) {
            $errors[] = 'Description must be 255 characters or less.';
        }

        // Validate parentId
        if ($parentId !== null) {
            $query = "SELECT COUNT(*) as count FROM categories WHERE categoryId = ?";
            $stmt = mysqli_prepare($conn, $query);
            mysqli_stmt_bind_param($stmt, "i", $parentId);
            mysqli_stmt_execute($stmt);
            $result = mysqli_fetch_assoc(mysqli_stmt_get_result($stmt));
            mysqli_stmt_close($stmt);
            if ($result['count'] == 0) {
                $errors[] = 'Invalid parent category selected.';
            }
        }

        // Handle image upload
        $newCategoryImg = $categoryImg;
        if (isset($_FILES['categoryImg']) && $_FILES['categoryImg']['error'] !== UPLOAD_ERR_NO_FILE) {
            $file = $_FILES['categoryImg'];
            $allowedTypes = ['image/jpeg', 'image/png', 'image/gif'];
            $maxSize = 2 * 1024 * 1024; // 2MB

            if (!in_array($file['type'], $allowedTypes)) {
                $errors[] = 'Image must be JPEG, PNG, or GIF.';
            }
            if ($file['size'] > $maxSize) {
                $errors[] = 'Image size must be 2MB or less.';
            }

            if (empty($errors)) {
                $ext = pathinfo($file['categoryName'], PATHINFO_EXTENSION);
                $filename = 'category_' . time() . '_' . uniqid() . '.' . $ext;
                $uploadDir = __DIR__ . '/../../public/assets/images/categories/';
                $uploadPath = $uploadDir . $filename;

                if (!is_dir($uploadDir)) {
                    mkdir($uploadDir, 0755, true);
                }

                if (move_uploaded_file($file['tmp_name'], $uploadPath)) {
                    $newCategoryImg = 'public/assets/images/categories/' . $filename;
                    if ($action === 'edit' && $categoryImg && file_exists(__DIR__ . '/../../' . $categoryImg)) {
                        unlink(__DIR__ . '/../../' . $categoryImg);
                    }
                } else {
                    $errors[] = 'Failed to upload image.';
                }
            }
        }

        // Handle image removal
        if ($action === 'edit' && isset($_POST['removeImage']) && $categoryImg) {
            if (file_exists(__DIR__ . '/../../' . $categoryImg)) {
                unlink(__DIR__ . '/../../' . $categoryImg);
            }
            $newCategoryImg = null;
        }

        if ($action === 'edit') {
            $categoryId = intval($_POST['categoryId'] ?? 0);
            // Validate categoryId
            $query = "SELECT categoryId FROM categories WHERE categoryId = ?";
            $stmt = mysqli_prepare($conn, $query);
            mysqli_stmt_bind_param($stmt, "i", $categoryId);
            mysqli_stmt_execute($stmt);
            $result = mysqli_fetch_assoc(mysqli_stmt_get_result($stmt));
            mysqli_stmt_close($stmt);
            if (!$result) {
                $errors[] = 'Invalid category selected.';
            }

            // Prevent self-referencing
            if ($parentId !== null && $parentId == $categoryId) {
                $errors[] = 'A category cannot be its own parent.';
            }

            // Check for circular references
            if ($parentId !== null && empty($errors)) {
                $currentId = $parentId;
                while ($currentId !== null) {
                    $query = "SELECT parentId FROM categories WHERE categoryId = ?";
                    $stmt = mysqli_prepare($conn, $query);
                    mysqli_stmt_bind_param($stmt, "i", $currentId);
                    mysqli_stmt_execute($stmt);
                    $result = mysqli_fetch_assoc(mysqli_stmt_get_result($stmt));
                    mysqli_stmt_close($stmt);
                    if ($result['parentId'] == $categoryId) {
                        $errors[] = 'This parent selection would create a circular reference.';
                        break;
                    }
                    $currentId = $result['parentId'];
                }
            }
        }

        // Process add or edit
        if (empty($errors)) {
            if ($action === 'add') {
                $query = "INSERT INTO categories (parentId, categoryName, Description, categoryImg) VALUES (?, ?, ?, ?)";
                $stmt = mysqli_prepare($conn, $query);
                mysqli_stmt_bind_param($stmt, "isss", $parentId, $name, $description, $newCategoryImg);
            } else {
                $query = "UPDATE categories SET parentId = ?, categoryName = ?, Description = ?, categoryImg = ? WHERE categoryId = ?";
                $stmt = mysqli_prepare($conn, $query);
                mysqli_stmt_bind_param($stmt, "isssi", $parentId, $name, $description, $newCategoryImg, $categoryId);
            }

            if (mysqli_stmt_execute($stmt)) {
                setAlert('success', $action === 'add' ? 'Category added successfully!' : 'Category updated successfully!', 'alert-category');
                header('Location: categories.php');
                exit;
            } else {
                $errors[] = 'Failed to ' . ($action === 'add' ? 'add' : 'update') . ' category.';
            }
            mysqli_stmt_close($stmt);
        }
    } catch (Exception $e) {
        $errors[] = 'An error occurred: ' . $e->getMessage();
    }
}

// Fetch categories for dropdown
$allCategories = getAllCategories($conn, null, '', $categoryId);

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

$currentPage = 'categories.php';
?>

<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?php echo $action === 'edit' ? 'Edit Category' : 'Add Category'; ?> - OfferHub Admin</title>
    <link rel="stylesheet" href="../../admin/assets/css/style.css">
    <link href="https://unpkg.com/boxicons@2.1.2/css/boxicons.min.css" rel="stylesheet">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.0.0/css/all.min.css">
    <script src="../../admin/assets/js/main.js" defer></script>
    <style>
        .main-content {
            height: 600px;
        }
        .table-container {
            height: 32%;
        }
        .form-container {
            max-width: 600px;
            margin-top: 5rem;
            background: var(--w1);
            padding: 20px;
            border-radius: 8px;
            width: 400px;
        }
        .form-container .input-group {
            position: relative;
            display: flex;
            align-items: center;
            gap: .5rem;
            width: 100%;
            height: 3rem;
            margin: 15px 0;
            background: #fff;
            border: 1px solid var(--w3);
            border-radius: 5px;
            padding-left: .5rem;
            overflow: hidden;
        }
        .form-container .input-group span {
            font-size: 13px;
            color: grey;
        }
        .image-group {
            position: relative;
            display: flex;
            align-items: center;
            justify-content: center;
            gap: .5rem;
            width: 100%;
            height: 10rem;
            border-radius: 5px;
            background: #fff;
            border: 1px dashed var(--w3);
            overflow: hidden;
        }
        .form-container .image-group span {
            font-size: 13px;
            color: grey;
        }
        .input-group label {
            display: block;
            margin-bottom: 5px;
            font-weight: bold;
        }
        .form-container .input-group input {
            flex: 1;
            border-radius: 5px;
            height: 100%;
            border: none;
            outline: none;
        }
        .form-container .input-group input:focus {
            border: none;
            outline: none;
        }
        input[type=file] {
            position: absolute;
            top: 0;
            right: 0;
            min-width: 100%;
            min-height: 100%;
            font-size: 100px;
            text-align: right;
            filter: alpha(opacity=0);
            opacity: 0;
            cursor: pointer;
            display: block;
        }
        .form-container .input-group:focus-within {
            border: 1px solid var(--orange);
        }
        .form-container .input-group select {
            width: 100%;
            height: 100%;
            cursor: pointer;
            color: var(--w3);
            background: #fff;
        }
        .form-container .form-btn{
            display: flex;
            flex-direction: column;
            gap: .5rem;
        }
        .form-container .form-btn button:hover {
            background: var(--dark-orange);
        }
        .form-container .form-btn button {
            background: var(--orange);
            color: #fff;
            width: 100%;
            height: 3rem;
            border: none;
            border-radius: .5rem;
            cursor: pointer;
        }
        .form-container .form-btn button:nth-child(2) {
            background: var(--w2);
            color: var(--w4);
        }
        .form-container .form-btn button:nth-child(2):hover {
            background: #d1d1d1;
        }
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
                <h1><?php echo $action === 'edit' ? 'Edit Category' : 'Add Category'; ?></h1>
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
                                                <h4 class="text">New category added to the system.</h4>
                                                <p class="date">May 17, 2025 | 09:44 PM</p>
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

            <!-- Add/Edit Category Form -->
            <div class="form-container">
                <?php if (!empty($errors)): ?>
                    <div class="error">
                        <p>Please fix the following errors:</p>
                        <ul>
                            <?php foreach ($errors as $error): ?>
                                <li><?php echo htmlspecialchars($error); ?></li>
                            <?php endforeach; ?>
                        </ul>
                    </div>
                <?php endif; ?>
                <form method="POST" enctype="multipart/form-data">
                    <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($_SESSION['csrf_token']); ?>">
                    <input type="hidden" name="action" value="<?php echo $action; ?>">
                    <?php if ($action === 'edit'): ?>
                        <input type="hidden" name="categoryId" value="<?php echo htmlspecialchars($categoryId); ?>">
                    <?php endif; ?>
                    <div class="image-group">
                        <label for="categoryImg">
                            <span id="categoryImgLabel"><?php echo $categoryImg ? basename($categoryImg) : 'Category Image'; ?></span>
                            <input type="file" id="categoryImg" name="categoryImg" accept="image/jpeg,image/png,image/gif">
                        </label>
                        <?php if ($action === 'edit' && $categoryImg): ?>
                            <div class="current-image">
                                <img src="/<?php echo htmlspecialchars($categoryImg); ?>" alt="Current Image">
                                <label><input type="checkbox" name="removeImage"> Remove Image</label>
                            </div>
                        <?php endif; ?>
                    </div>
                    <div class="input-group">
                        <input type="text" id="name" name="categoryName" placeholder="Category Name" value="<?php echo htmlspecialchars($name); ?>" required maxlength="100">
                    </div>
                    <div class="input-group">
                        <textarea id="description" name="description" placeholder="Description" maxlength="255"><?php echo htmlspecialchars($description); ?></textarea>
                    </div>
                    <div class="input-group">
                        <select id="parentId" name="parentId">
                            <option value="" <?php echo $parentId === null ? 'selected' : ''; ?>>Category</option>
                            <?php foreach ($allCategories as $category): ?>
                                <option value="<?php echo htmlspecialchars($category['categoryId']); ?>" <?php echo $parentId == $category['categoryId'] ? 'selected' : ''; ?>>
                                    <?php echo htmlspecialchars($category['categoryName']); ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="form-btn">
                        <button type="submit"><?php echo $action === 'edit' ? 'Update Category' : 'Add Category'; ?></button>
                        <button type="button" onclick="window.location.href='admins.php'">Cancel</button>
                    </div>
                </form>
            </div>

            <footer>
                <p>Copyright © 2025 OfferHub <a href="#">Privacy Policy</a> <a href="#">Terms & Conditions</a> <a href="#">Contact</a></p>
            </footer>
        </main>
    </div>
    <script>
        document.addEventListener('DOMContentLoaded', function () {
            const categoryImgInput = document.getElementById('categoryImg');
            const categoryImgLabel = document.getElementById('categoryImgLabel');
            categoryImgInput.addEventListener('change', function () {
                categoryImgLabel.textContent = this.files.length > 0 ? this.files[0].name : 'Category Image';
            });
        });
    </script>
</body>
</html>