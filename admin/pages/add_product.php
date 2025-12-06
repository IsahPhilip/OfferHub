<?php
session_start();
require_once __DIR__ . '/../middleware/auth.php';
require_once __DIR__ . '/../functions/permissions.php';
require_once __DIR__ . '/../../functions/alert_helper.php';
require_once __DIR__ . '/../../config/config.php';
require_once __DIR__ . '/../../functions/notification_helper.php';

// Restrict to users with manage_products permission or superadmin
if ($is_view_mode && !isSuperAdmin() && !hasPermission('view_products')) {
    setAlert('error', 'Permission Denied', 'You do not have permission to view products.');
    header('Location: products.php');
    exit;
} elseif ($is_edit_mode && !isSuperAdmin() && !hasPermission('edit_content')) {
    setAlert('error', 'Permission Denied', 'You do not have permission to edit products.');
    header('Location: products.php');
    exit;
} elseif ($is_add_mode && !isSuperAdmin() && !hasPermission('create_content')) {
    setAlert('error', 'Permission Denied', 'You do not have permission to add products.');
    header('Location: products.php');
    exit;
}

$action = isset($_GET['action']) ? $_GET['action'] : 'add';
$is_view_mode = $action === 'view';
$is_edit_mode = $action === 'edit';
$is_add_mode = $action === 'add';

// Database connection (assumed from config.php)
global $conn;

// Initialize variables
$errors = [];
$success = '';
$categories = [];
$brands = [];
$product = null;
$action = isset($_GET['action']) ? $_GET['action'] : 'add';
$is_view_mode = $action === 'view';
$is_edit_mode = $action === 'edit';
$page_title = $is_view_mode ? 'View Product' : ($is_edit_mode ? 'Edit Product' : 'Add New Product');

// Fetch product data if viewing or editing
if (($is_view_mode || $is_edit_mode) && isset($_GET['id']) && is_numeric($_GET['id'])) {
    $productId = (int)$_GET['id'];
    $query = "SELECT p.*, GROUP_CONCAT(pi.imageURL) as imageURLs 
              FROM products p 
              LEFT JOIN product_images pi ON p.productId = pi.productId 
              WHERE p.productId = ? 
              GROUP BY p.productId";
    $stmt = mysqli_prepare($conn, $query);
    mysqli_stmt_bind_param($stmt, 'i', $productId);
    mysqli_stmt_execute($stmt);
    $result = mysqli_stmt_get_result($stmt);
    $product = mysqli_fetch_assoc($result);
    mysqli_stmt_close($stmt);

    if (!$product) {
        setAlert('error', 'Error', 'Product not found.');
        header('Location: products.php');
        exit;
    }

    // Split image URLs
    $product['imageURLs'] = $product['imageURLs'] ? explode(',', $product['imageURLs']) : [];
    $product['main_image'] = array_shift($product['imageURLs']); // First image is main
    $product['additional_images'] = $product['imageURLs'];

    // Fetch FAQs
    $faq_query = "SELECT question, answer FROM faqs WHERE productId = ?";
    $faq_stmt = mysqli_prepare($conn, $faq_query);
    mysqli_stmt_bind_param($faq_stmt, 'i', $productId);
    mysqli_stmt_execute($faq_stmt);
    $faq_result = mysqli_stmt_get_result($faq_stmt);
    $faqs = mysqli_fetch_all($faq_result, MYSQLI_ASSOC);
    mysqli_stmt_close($faq_stmt);
    $product['faqs'] = array_map(function($faq) {
        return $faq['question'] . '|' . $faq['answer'];
    }, $faqs);
    $product['faqs'] = implode("\n", $product['faqs']);
}


// Fetch categories and brands (unchanged)
$cat_query = "SELECT categoryId, parentId, categoryName FROM categories ORDER BY parentId ASC, categoryName ASC";
$cat_result = mysqli_query($conn, $cat_query);
if ($cat_result) {
    while ($row = mysqli_fetch_assoc($cat_result)) {
        $categories[$row['categoryId']] = [
            'categoryName' => $row['categoryName'],
            'parentId' => $row['parentId'],
            'level' => 0
        ];
    }
    foreach ($categories as $id => &$cat) {
        $current_id = $id;
        $level = 0;
        while ($categories[$current_id]['parentId'] && isset($categories[$categories[$current_id]['parentId']])) {
            $level++;
            $current_id = $categories[$current_id]['parentId'];
        }
        $cat['level'] = $level;
    }
}

$brand_query = "SELECT brandId, name FROM brands ORDER BY name ASC";
$brand_result = mysqli_query($conn, $brand_query);
if ($brand_result) {
    while ($row = mysqli_fetch_assoc($brand_result)) {
        $brands[$row['brandId']] = $row['name'];
    }
}

// Process form
if ($_SERVER['REQUEST_METHOD'] === 'POST' && verifyCsrfToken($_POST['csrf_token'])) {
    if (!isSuperAdmin() && !hasPermission('manage_categories') && $category_id != ($product['categoryId'] ?? '')) {
        $errors[] = "Permission denied: You cannot change the category.";
    }
    if (!isSuperAdmin() && !hasPermission('manage_brands') && $brand_id != ($product['brandId'] ?? '')) {
        $errors[] = "Permission denied: You cannot change the brand.";
    }
    if ($is_edit_mode && !isSuperAdmin() && !hasPermission('edit_content')) {
        setAlert('error', 'Permission Denied', 'You do not have permission to edit products.');
        header("Location: add_product.php?id=$productId&action=edit");
        exit;
    } elseif ($is_add_mode && !isSuperAdmin() && !hasPermission('create_content')) {
        setAlert('error', 'Permission Denied', 'You do not have permission to add products.');
        header('Location: add_product.php');
        exit;
    }
    // Sanitize inputs and validation
    $name = trim($_POST['name'] ?? '');
    $description = trim($_POST['description'] ?? '');
    $price = trim($_POST['price'] ?? '');
    $discount_price = trim($_POST['discount_price'] ?? '');
    $stock = trim($_POST['stock'] ?? '');
    $deal_end_date = trim($_POST['deal_end_date'] ?? '');
    $category_id = trim($_POST['category_id'] ?? '');
    $brand_id = trim($_POST['brand_id'] ?? '');
    $colors = trim($_POST['colors'] ?? '');
    $sizes = trim($_POST['sizes'] ?? '');
    $features = trim($_POST['features'] ?? '');
    $is_featured = isset($_POST['is_featured']) ? 1 : 0;
    $is_exclusive = isset($_POST['is_exclusive']) ? 1 : 0;
    $is_editor_choice = isset($_POST['is_editor_choice']) ? 1 : 0;
    $season = trim($_POST['season'] ?? '');
    $faqs_input = trim($_POST['faqs'] ?? '');

    // Validate inputs
    if (empty($name)) $errors[] = "Product name is required.";
    if (empty($description)) $errors[] = "Description is required.";
    if (empty($price) || !is_numeric($price) || $price <= 0) $errors[] = "Price must be a positive number.";
    if (!empty($discount_price) && (!is_numeric($discount_price) || $discount_price <= 0 || $discount_price >= $price)) {
        $errors[] = "Discount price must be positive and less than price.";
    }
    if (empty($stock) || !is_numeric($stock) || $stock < 0 || floor($stock) != $stock) {
        $errors[] = "Stock must be a non-negative integer.";
    }
    if (empty($category_id) || !isset($categories[$category_id])) $errors[] = "Please select a valid category.";
    if (empty($brand_id) || !isset($brands[$brand_id])) $errors[] = "Please select a valid brand.";
    $color_array = array_map('trim', explode(',', $colors));
    if (empty($color_array) || in_array('', $color_array)) $errors[] = "Colors must be valid (comma-separated).";
    $size_array = array_map('trim', explode(',', $sizes));
    if (empty($size_array) || in_array('', $size_array)) $errors[] = "Sizes must be valid (comma-separated).";
    $feature_array = array_map('trim', explode(',', $features));
    if (empty($feature_array) || in_array('', $feature_array)) $errors[] = "Features must be valid (comma-separated).";
    if (!empty($deal_end_date)) {
        $deal_date = DateTime::createFromFormat('Y-m-d', $deal_end_date);
        if (!$deal_date || $deal_date < new DateTime()) $errors[] = "Deal end date must be a valid future date.";
    }
    $valid_seasons = ['', 'Spring', 'Summer', 'Fall', 'Winter'];
    if (!in_array($season, $valid_seasons)) $errors[] = "Please select a valid season.";

    // Process FAQs
    $faqs_array = [];
    if (!empty($faqs_input)) {
        $faqs_lines = explode("\n", $faqs_input);
        foreach ($faqs_lines as $line) {
            $faq_parts = explode('|', $line, 2);
            if (count($faq_parts) === 2) {
                $question = trim($faq_parts[0]);
                $answer = trim($faq_parts[1]);
                if (!empty($question) && !empty($answer)) {
                    $faqs_array[] = ['question' => $question, 'answer' => $answer];
                } else {
                    $errors[] = "Each FAQ must have both a question and an answer.";
                }
            } else {
                $errors[] = "Invalid FAQ format. Use 'Question|Answer' format.";
            }
        }
    }

    // Image validation
    if ($is_edit_mode) {
        // For edit mode, images are optional
        if (isset($_FILES['main_image']) && $_FILES['main_image']['error'] === UPLOAD_ERR_OK) {
            $image = $_FILES['main_image'];
            $allowed_types = ['image/jpeg', 'image/png', 'image/jpg'];
            $max_size = 5 * 1024 * 1024;
            if (!in_array($image['type'], $allowed_types)) $errors[] = "Main image must be JPG, JPEG, or PNG.";
            if ($image['size'] > $max_size) $errors[] = "Main image size must not exceed 5MB.";
        }
        $additional_images = $_FILES['additional_images'] ?? [];
        if (!empty($additional_images['name'][0])) {
            foreach ($additional_images['name'] as $key => $name) {
                if ($additional_images['error'][$key] === UPLOAD_ERR_OK) {
                    if (!in_array($additional_images['type'][$key], $allowed_types)) {
                        $errors[] = "Additional image '$name' must be JPG, JPEG, or PNG.";
                    }
                    if ($additional_images['size'][$key] > $max_size) {
                        $errors[] = "Additional image '$name' size must not exceed 5MB.";
                    }
                }
            }
        }
    } else {
        // For add mode, main image is required
        if (!isset($_FILES['main_image']) || $_FILES['main_image']['error'] === UPLOAD_ERR_NO_FILE) {
            $errors[] = "Main image is required.";
        } else {
            $image = $_FILES['main_image'];
            $allowed_types = ['image/jpeg', 'image/png', 'image/jpg'];
            $max_size = 5 * 1024 * 1024;
            if (!in_array($image['type'], $allowed_types)) $errors[] = "Main image must be JPG, JPEG, or PNG.";
            if ($image['size'] > $max_size) $errors[] = "Main image size must not exceed 5MB.";
        }
        $additional_images = $_FILES['additional_images'] ?? [];
        if (!empty($additional_images['name'][0])) {
            foreach ($additional_images['name'] as $key => $name) {
                if ($additional_images['error'][$key] === UPLOAD_ERR_OK) {
                    if (!in_array($additional_images['type'][$key], $allowed_types)) {
                        $errors[] = "Additional image '$name' must be JPG, JPEG, or PNG.";
                    }
                    if ($additional_images['size'][$key] > $max_size) {
                        $errors[] = "Additional image '$name' size must not exceed 5MB.";
                    }
                }
            }
        }
    }

    // If no errors, process
    if (empty($errors)) {
        $upload_dir = __DIR__ . '/../../public/assets/images/product/';
        if (!is_dir($upload_dir)) {
            mkdir($upload_dir, 0755, true);
        }
        $uploaded_additional_images = [];

        if ($is_edit_mode) {
            // Update existing product
            $productId = (int)$_GET['id'];
            $image_url = $product['main_image'];
            $old_additional_images = $product['additional_images'];

            // Handle main image update
            if (isset($_FILES['main_image']) && $_FILES['main_image']['error'] === UPLOAD_ERR_OK) {
                $image_ext = pathinfo($image['name'], PATHINFO_EXTENSION);
                $image_name = 'product_' . time() . '_' . rand(1000, 9999) . '.' . $image_ext;
                $image_path = $upload_dir . $image_name;
                $image_url = 'public/assets/images/product/' . $image_name;
                if (!move_uploaded_file($image['tmp_name'], $image_path)) {
                    $errors[] = "Failed to upload main image.";
                } else {
                    // Delete old main image
                    if ($product['main_image'] && file_exists(__DIR__ . '/../../' . $product['main_image'])) {
                        unlink(__DIR__ . '/../../' . $product['main_image']);
                    }
                }
            }

            // Handle additional images
            if (!empty($additional_images['name'][0])) {
                foreach ($additional_images['name'] as $key => $name) {
                    if ($additional_images['error'][$key] === UPLOAD_ERR_OK) {
                        $add_ext = pathinfo($name, PATHINFO_EXTENSION);
                        $add_name = 'product_' . time() . '_' . rand(1000, 9999) . '_' . $key . '.' . $add_ext;
                        $add_path = $upload_dir . $add_name;
                        $add_url = 'public/assets/images/product/' . $add_name;
                        if (move_uploaded_file($additional_images['tmp_name'][$key], $add_path)) {
                            $uploaded_additional_images[] = $add_url;
                        } else {
                            $errors[] = "Failed to upload additional image '$name'.";
                        }
                    }
                }
            }

            if (empty($errors)) {
                $query = "UPDATE products SET categoryId = ?, brandId = ?, name = ?, description = ?, price = ?, discountPrice = ?, stock = ?, dealEndDate = ?, isFeatured = ?, colors = ?, sizes = ?, features = ?, isExclusive = ?, isEditorChoice = ?, season = ? WHERE productId = ?";
                $stmt = mysqli_prepare($conn, $query);
                $discount_price = $discount_price ?: null;
                $deal_end_date = $deal_end_date ?: null;
                mysqli_stmt_bind_param($stmt, "iissddissssiiisi", 
                    $category_id, $brand_id, $name, $description, $price, $discount_price, $stock, $deal_end_date, 
                    $is_featured, $colors, $sizes, $features, $is_exclusive, $is_editor_choice, $season, $productId
                );
                if (mysqli_stmt_execute($stmt)) {
                    // Update main image
                    if ($image_url !== $product['main_image']) {
                        $image_query = "UPDATE product_images SET imageURL = ? WHERE productId = ? AND isMain = TRUE";
                        $image_stmt = mysqli_prepare($conn, $image_query);
                        mysqli_stmt_bind_param($image_stmt, "si", $image_url, $productId);
                        mysqli_stmt_execute($image_stmt);
                        mysqli_stmt_close($image_stmt);
                    }

                    // Update additional images
                    if (!empty($uploaded_additional_images)) {
                        $delete_query = "DELETE FROM product_images WHERE productId = ? AND isMain = FALSE";
                        $delete_stmt = mysqli_prepare($conn, $delete_query);
                        mysqli_stmt_bind_param($delete_stmt, "i", $productId);
                        mysqli_stmt_execute($delete_stmt);
                        mysqli_stmt_close($delete_stmt);

                        foreach ($uploaded_additional_images as $add_url) {
                            $add_image_query = "INSERT INTO product_images (productId, imageURL, isMain) VALUES (?, ?, FALSE)";
                            $add_image_stmt = mysqli_prepare($conn, $add_image_query);
                            mysqli_stmt_bind_param($add_image_stmt, "is", $productId, $add_url);
                            mysqli_stmt_execute($add_image_stmt);
                            mysqli_stmt_close($add_image_stmt);
                        }

                        // Delete old additional images
                        foreach ($old_additional_images as $url) {
                            if (file_exists(__DIR__ . '/../../' . $url)) {
                                unlink(__DIR__ . '/../../' . $url);
                            }
                        }
                    }

                    // Update FAQs
                    $delete_faq_query = "DELETE FROM faqs WHERE productId = ?";
                    $delete_faq_stmt = mysqli_prepare($conn, $delete_faq_query);
                    mysqli_stmt_bind_param($delete_faq_stmt, "i", $productId);
                    mysqli_stmt_execute($delete_faq_stmt);
                    mysqli_stmt_close($delete_faq_stmt);

                    if (!empty($faqs_array)) {
                        $faq_query = "INSERT INTO faqs (productId, question, answer, createdAt) VALUES (?, ?, ?, NOW())";
                        $faq_stmt = mysqli_prepare($conn, $faq_query);
                        foreach ($faqs_array as $faq) {
                            mysqli_stmt_bind_param($faq_stmt, "iss", $productId, $faq['question'], $faq['answer']);
                            mysqli_stmt_execute($faq_stmt);
                        }
                        mysqli_stmt_close($faq_stmt);
                    }

                    // Check for low stock
                    $lowStockThreshold = 5;
                    if ($stock <= $lowStockThreshold && $stock > 0) {
                        $admins_query = "
                            SELECT a.adminId
                            FROM admin a
                            JOIN role_permissions rp ON rp.role = a.role
                            JOIN permissions p ON p.permissionId = rp.permissionId
                            WHERE p.permissionName IN ('manage_products', 'view_products')
                            GROUP BY a.adminId
                        ";
                        $admins_result = mysqli_query($conn, $admins_query);
                        while ($admin = mysqli_fetch_assoc($admins_result)) {
                            sendAdminNotification(
                                $conn,
                                $admin['adminId'],
                                'Products',
                                'Low Stock Alert',
                                'Product "' . htmlspecialchars($name) . '" is low on stock (only ' . $stock . ' left).'
                            );
                        }
                    }

                    setAlert('success', 'Success', 'Product updated successfully!');
                    header("Location: products.php");
                    exit;
                } else {
                    $errors[] = "Failed to update product.";
                }
                mysqli_stmt_close($stmt);
            }
        } else {
            // Add new product
            $image_ext = pathinfo($image['name'], PATHINFO_EXTENSION);
            $image_name = 'product_' . time() . '_' . rand(1000, 9999) . '.' . $image_ext;
            $image_path = $upload_dir . $image_name;
            $image_url = 'public/assets/images/product/' . $image_name;

            if (move_uploaded_file($image['tmp_name'], $image_path)) {
                foreach ($additional_images['name'] as $key => $name) {
                    if ($additional_images['error'][$key] === UPLOAD_ERR_OK) {
                        $add_ext = pathinfo($name, PATHINFO_EXTENSION);
                        $add_name = 'product_' . time() . '_' . rand(1000, 9999) . '_' . $key . '.' . $add_ext;
                        $add_path = $upload_dir . $add_name;
                        $add_url = 'public/assets/images/product/' . $add_name;
                        if (move_uploaded_file($additional_images['tmp_name'][$key], $add_path)) {
                            $uploaded_additional_images[] = $add_url;
                        } else {
                            $errors[] = "Failed to upload additional image '$name'.";
                            unlink($image_path);
                            break;
                        }
                    }
                }
            } else {
                $errors[] = "Failed to upload main image.";
            }

            if (empty($errors)) {
                $views = 0;
                $query = "INSERT INTO products (categoryId, brandId, name, description, price, discountPrice, stock, dealEndDate, isFeatured, colors, sizes, features, views, isExclusive, isEditorChoice, season, createdAt) 
                          VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, NOW())";
                $stmt = mysqli_prepare($conn, $query);
                $discount_price = $discount_price ?: null;
                $deal_end_date = $deal_end_date ?: null;
                mysqli_stmt_bind_param($stmt, "iissddissssiiiss", 
                    $category_id, $brand_id, $name, $description, $price, $discount_price, $stock, $deal_end_date, 
                    $is_featured, $colors, $sizes, $features, $views, $is_exclusive, $is_editor_choice, $season
                );
                if (mysqli_stmt_execute($stmt)) {
                    $product_id = mysqli_insert_id($conn);

                    // Save FAQs
                    if (!empty($faqs_array)) {
                        $faq_query = "INSERT INTO faqs (productId, question, answer, createdAt) VALUES (?, ?, ?, NOW())";
                        $faq_stmt = mysqli_prepare($conn, $faq_query);
                        foreach ($faqs_array as $faq) {
                            mysqli_stmt_bind_param($faq_stmt, "iss", $product_id, $faq['question'], $faq['answer']);
                            if (!mysqli_stmt_execute($faq_stmt)) {
                                $errors[] = "Failed to save FAQ: " . htmlspecialchars($faq['question']);
                            }
                        }
                        mysqli_stmt_close($faq_stmt);
                    }

                    // Save images
                    $image_query = "INSERT INTO product_images (productId, imageURL, isMain) VALUES (?, ?, TRUE)";
                    $image_stmt = mysqli_prepare($conn, $image_query);
                    mysqli_stmt_bind_param($image_stmt, "is", $product_id, $image_url);
                    if (mysqli_stmt_execute($image_stmt)) {
                        foreach ($uploaded_additional_images as $add_url) {
                            $add_image_query = "INSERT INTO product_images (productId, imageURL, isMain) VALUES (?, ?, FALSE)";
                            $add_image_stmt = mysqli_prepare($conn, $add_image_query);
                            mysqli_stmt_bind_param($add_image_stmt, "is", $product_id, $add_url);
                            if (!mysqli_stmt_execute($add_image_stmt)) {
                                $errors[] = "Failed to save additional image.";
                                mysqli_query($conn, "DELETE FROM products WHERE productId = $product_id");
                                mysqli_query($conn, "DELETE FROM product_images WHERE productId = $product_id");
                                unlink($image_path);
                                foreach ($uploaded_additional_images as $url) {
                                    unlink($upload_dir . basename($url));
                                }
                                break;
                            }
                            mysqli_stmt_close($add_image_stmt);
                        }
                        if (empty($errors)) {
                            $lowStockThreshold = 5;
                            if ($stock <= $lowStockThreshold && $stock > 0) {
                                $admins_query = "
                                    SELECT a.adminId
                                    FROM admin a
                                    JOIN role_permissions rp ON rp.role = a.role
                                    JOIN permissions p ON p.permissionId = rp.permissionId
                                    WHERE p.permissionName IN ('manage_products', 'view_products')
                                    GROUP BY a.adminId
                                ";
                                $admins_result = mysqli_query($conn, $admins_query);
                                while ($admin = mysqli_fetch_assoc($admins_result)) {
                                    sendAdminNotification(
                                        $conn,
                                        $admin['adminId'],
                                        'Products',
                                        'Low Stock Alert',
                                        'Product "' . htmlspecialchars($name) . '" is low on stock (only ' . $stock . ' left).'
                                    );
                                }
                            }
                            setAlert('success', 'Success', 'Product added successfully!');
                            header("Location: products.php");
                            exit;
                        }
                    } else {
                        $errors[] = "Failed to save main image.";
                        mysqli_query($conn, "DELETE FROM products WHERE productId = $product_id");
                        unlink($image_path);
                        foreach ($uploaded_additional_images as $url) {
                            unlink($upload_dir . basename($url));
                        }
                    }
                    mysqli_stmt_close($image_stmt);
                } else {
                    $errors[] = "Failed to add product.";
                    unlink($image_path);
                    foreach ($uploaded_additional_images as $url) {
                        unlink($upload_dir . basename($url));
                    }
                }
                mysqli_stmt_close($stmt);
            }
        }
    }

    // Set error alerts
    if (!empty($errors)) {
        foreach ($errors as $error) {
            setAlert('error', 'Error', $error);
        }
    }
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
    <title>Admin Dashboard</title>
    <link rel="stylesheet" href="../../admin/assets/css/style.css">
    <link href="https://unpkg.com/boxicons@2.1.2/css/boxicons.min.css" rel='stylesheet'>
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.0.0/css/all.min.css">
    <script src="../../admin/assets/js/main.js"></script>
    <style>
        .main-content{
            height: 1000px;
        }
        .table-container{
            height: 32%;
        }
        .form-container {
            width: 100%;
            background: #fff;
            padding: 20px;
            border-radius: 8px;
            margin-top: 5rem;
            background: var(--w1);
        }
        .form-container form{
            display: flex;
            gap: 1rem;
        }
        .form-container form .form-panel{
            display: flex;
            flex-direction: column;
            gap: .5rem;
            width: 50%;
        }
        .form-container .input-group {
            position:relative;
            display: flex;
            align-items: center;
            width: 100%;
            height: 3rem;
            border: 1px solid var(--w3);
            border-radius: 5px;
            overflow: hidden;
            margin: 0;
            background: #fff;
        }
        .image-group{
            position:relative;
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
        .form-container .date-group {
            position:relative;
            display: flex;
            align-items: center;
            width: 100%;
            height: 3rem;
            border: 1px solid var(--w3);
            border-radius: 5px;
            overflow: hidden;
            margin: 0;
            background: #fff;
            z-index: 0;
        }
        .date-group span{
            padding-left: .5rem;
            font-size: 13px;
            color: grey;
        }
        .image-group span{
            font-size: 13px;
            color: grey;
        }
        .faqs-group{
            position:relative;
            display: flex;
            align-items: center;
            width: 100%;
            height: 10rem;
            border: 1px solid var(--w3);
            border-radius: 5px;
            overflow: hidden;
            margin: 0;
            background: #fff;
        }
        .faqs-group textarea{
            width: 330px;
            height: 130px;
        }
        .image-thumbnail{
            position:relative;
            display: flex;
            align-items: center;
            justify-content: center;
            gap: .5rem;
            width: 100%;
            height: 5rem;
            border-radius: 5px;
            background: #fff;
            border: 1px dashed var(--w3);
            overflow: hidden;
        }
        .image-thumbnail span{
            font-size: 13px;
            color: grey;
        }
        .form-container .input-group span{
            font-size: 13px;
            color: grey;
        }
        .form-container .input-group input{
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
        input[type=date] {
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
            z-index: 1;
        }
        label{
            font-size: 14px;
            display: flex;
            align-items: center;
            gap: .5rem;
            cursor: pointer;
        }
        .checkbox-label{
            margin-bottom: .35rem;
        }
        input[type=checkbox] {
            accent-color: var(--orange);
            width: 1rem;
            cursor: pointer;
        }
        .form-container .input-group:focus-within {
            border: 1px solid var(--orange);
        }
        .form-container .input-group select{
            width: 100%;
            height: 100%;
            cursor: pointer;
            color: var(--w3);
            background: #fff;
        }
        .form-container .form-btn {
            display: flex;
            align-items: center;
            gap: 1rem;
            justify-content: space-between;
        }
        .form-container .form-btn button {
            width: 100%;
            height: 3rem;
            border: none;
            border-radius: .5rem;
            cursor: pointer;
        }
        .form-container .form-btn .submit{
            background: var(--orange);
            color: var(--w1);
        }
        .form-container .form-btn .reset{
            background: #e4e4e4;
            color: var(--w3);
            font-weight: 600;
        }
    </style>
</head>
<body>
    <div class="wrapper">
        <!-- Sidebar -->
        <?php include __DIR__ . '/../components/sidebar.php' ?>

        <!-- Main Content -->
        <main class="main-content">
            <header>
                <h1><?php echo htmlspecialchars($page_title); ?></h1>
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
            <div class="form-container">
                <form action="add_product.php<?php echo $is_edit_mode ? '?id=' . $productId . '&action=edit' : ($is_view_mode ? '?id=' . $productId . '&action=view' : ''); ?>" method="POST" enctype="multipart/form-data" <?php echo $is_view_mode ? 'onsubmit="return false;"' : ''; ?>>
                    <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($_SESSION['csrf_token']); ?>">
                    <div class="form-panel">
                        <div class="image-group">
                            <label for="main_image">
                                <span id="main-image-label"><?php echo $is_view_mode && $product['main_image'] ? 'Main Image' : 'Select Main Image'; ?></span>
                                <?php if ($is_view_mode && $product['main_image']): ?>
                                    <img src="/<?php echo htmlspecialchars($product['main_image']); ?>" alt="Main Image" class="image-preview">
                                <?php else: ?>
                                    <input type="file" id="main_image" name="main_image" accept="image/jpeg,image/png,image/jpg" <?php echo $is_view_mode || ($is_add_mode && !hasPermission('create_content')) || ($is_edit_mode && !hasPermission('edit_content')) ? 'disabled' : ($is_edit_mode ? '' : 'required'); ?>>
                                <?php endif; ?>
                            </label>
                        </div>
                        <div class="image-thumbnail">
                            <label for="additional_images">
                                <span id="additional-image-label">Additional Images (JPG, PNG, max 5MB each)</span>
                                <?php if ($is_view_mode && !empty($product['additional_images'])): ?>
                                    <div class="image-preview-container">
                                        <?php foreach ($product['additional_images'] as $img): ?>
                                            <img src="/<?php echo htmlspecialchars($img); ?>" alt="Additional Image" class="image-preview">
                                        <?php endforeach; ?>
                                    </div>
                                <?php else: ?>
                                    <input type="file" id="additional_images" name="additional_images[]" accept="image/jpeg,image/png,image/jpg" multiple <?php echo $is_view_mode || ($is_add_mode && !hasPermission('create_content')) || ($is_edit_mode && !hasPermission('edit_content')) ? 'disabled' : ''; ?>>
                                <?php endif; ?>
                            </label>
                        </div>
                        <div class="input-group">
                            <div class="input-group">
                                <input type="text" id="name" name="name" placeholder="Product Name" value="<?php echo htmlspecialchars($product['name'] ?? ($_POST['name'] ?? '')); ?>" required <?php echo $is_view_mode || ($is_add_mode && !hasPermission('create_content')) || ($is_edit_mode && !hasPermission('edit_content')) ? 'readonly' : ''; ?>>
                            </div>
                        </div>
                        <div class="input-group">
                            <input type="text" id="description" name="description" placeholder="Description" value="<?php echo htmlspecialchars($product['description'] ?? ($_POST['description'] ?? '')); ?>" required <?php echo ($is_view_mode || ($is_add_mode && !hasPermission('create_content')) || ($is_edit_mode && !hasPermission('edit_content'))) ? 'readonly' : ''; ?>>
                        </div>
                        <div class="input-group">
                            <input type="number" id="price" name="price" step="0.01" min="0" placeholder="Price (₦)" value="<?php echo htmlspecialchars($product['price'] ?? ($_POST['price'] ?? '')); ?>" required <?php echo ($is_view_mode || ($is_add_mode && !hasPermission('create_content')) || ($is_edit_mode && !hasPermission('edit_content'))) ? 'readonly' : ''; ?>>
                        </div>
                        <div class="form-btn">
                            <?php if ($is_view_mode): ?>
                                <a href="products.php"><button type="button" class="submit">Back to Products</button></a>
                            <?php elseif ($is_add_mode && (isSuperAdmin() || hasPermission('create_content')) || $is_edit_mode && (isSuperAdmin() || hasPermission('edit_content'))): ?>
                                <button type="submit" class="submit"><?php echo $is_edit_mode ? 'Update Product' : 'Add Product'; ?></button>
                            <?php endif; ?>
                        </div>
                    </div>
                    <div class="form-panel">
                        <div class="input-group">
                            <input type="number" id="discount_price" name="discount_price" step="0.01" min="0" placeholder="Discount Price (₦)" value="<?php echo htmlspecialchars($product['discountPrice'] ?? ($_POST['discount_price'] ?? '')); ?>" <?php echo $is_view_mode ? 'readonly' : ''; ?>>
                        </div>
                        <div class="input-group">
                            <input type="number" id="stock" name="stock" min="0" placeholder="Stock" value="<?php echo htmlspecialchars($product['stock'] ?? ($_POST['stock'] ?? '')); ?>" required <?php echo $is_view_mode ? 'readonly' : ''; ?>>
                        </div>
                        <div class="input-group">
                            <input type="text" id="colors" name="colors" placeholder="Colors(comma-separated, e.g., Red,Blue,Green)" value="<?php echo htmlspecialchars($product['colors'] ?? ($_POST['colors'] ?? '')); ?>" <?php echo $is_view_mode ? 'readonly' : ''; ?>>
                        </div>
                        <div class="input-group">
                            <input type="text" id="sizes" name="sizes" placeholder="Sizes(comma-separated, e.g., S,M,L)" value="<?php echo htmlspecialchars($product['sizes'] ?? ($_POST['sizes'] ?? '')); ?>" <?php echo $is_view_mode ? 'readonly' : ''; ?>>
                        </div>
                        <div class="date-group">
                            <label for="deal_end_date">
                                <span id="deal_end_date-label">Deal End Date</span>
                                <input type="date" id="deal_end_date" name="deal_end_date" value="<?php echo htmlspecialchars($product['dealEndDate'] ? date('Y-m-d', strtotime($product['dealEndDate'])) : ($_POST['deal_end_date'] ?? '')); ?>" <?php echo $is_view_mode ? 'disabled' : ''; ?>>
                            </label>
                        </div>
                        <div class="input-group">
                            <input type="text" id="features" name="features" placeholder="Features (comma-separated, e.g., Waterproof,Durable,Lightweight)" value="<?php echo htmlspecialchars($product['features'] ?? ($_POST['features'] ?? '')); ?>" <?php echo $is_view_mode ? 'readonly' : ''; ?>>
                        </div>
                        <label class="checkbox-label">
                            <input type="checkbox" name="is_featured" <?php echo (isset($product['isFeatured']) && $product['isFeatured']) || isset($_POST['is_featured']) ? 'checked' : ''; ?> <?php echo $is_view_mode ? 'disabled' : ''; ?>>
                            Is Featured
                        </label>
                        <label class="checkbox-label">
                            <input type="checkbox" name="is_exclusive" <?php echo (isset($product['isExclusive']) && $product['isExclusive']) || isset($_POST['is_exclusive']) ? 'checked' : ''; ?> <?php echo $is_view_mode ? 'disabled' : ''; ?>>
                            Is Exclusive
                        </label>
                        <label class="checkbox-label">
                            <input type="checkbox" name="is_editor_choice" <?php echo (isset($product['isEditorChoice']) && $product['isEditorChoice']) || isset($_POST['is_editor_choice']) ? 'checked' : ''; ?> <?php echo $is_view_mode ? 'disabled' : ''; ?>>
                            Editor's Choice
                        </label>
                        <div class="form-btn">
                            <button type="reset" class="reset" <?php echo $is_view_mode ? 'style="visibility: hidden;"' : ''; ?>>Cancel</button>
                        </div>
                    </div>
                    <div class="form-panel">
                        <div class="input-group">
                            <select id="category_id" name="category_id" required <?php echo $is_view_mode || (!isSuperAdmin() && !hasPermission('manage_categories')) ? 'disabled' : ''; ?>>
                                <option value="" disabled>Select a category</option>
                                <?php foreach ($categories as $id => $cat): ?>
                                    <option value="<?php echo $id; ?>" <?php echo (isset($product['categoryId']) && $product['categoryId'] == $id) || ($_POST['category_id'] ?? '') == $id ? 'selected' : ''; ?>>
                                        <?php echo str_repeat('-', $cat['level'] * 2) . ' ' . htmlspecialchars($cat['categoryName']); ?>
                                    </option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div class="input-group">
                            <select id="brand_id" name="brand_id" required <?php echo $is_view_mode || (!isSuperAdmin() && !hasPermission('manage_brands')) ? 'disabled' : ''; ?>>
                                <option value="" disabled>Select a brand</option>
                                <?php foreach ($brands as $id => $name): ?>
                                    <option value="<?php echo $id; ?>" <?php echo (isset($product['brandId']) && $product['brandId'] == $id) || ($_POST['brand_id'] ?? '') == $id ? 'selected' : ''; ?>>
                                        <?php echo htmlspecialchars($name); ?>
                                    </option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div class="input-group">
                            <select id="season" name="season" <?php echo $is_view_mode ? 'disabled' : ''; ?>>
                                <option value="" <?php echo (!isset($product['season']) && !isset($_POST['season'])) || ($product['season'] === '' && ($_POST['season'] ?? '') === '') ? 'selected' : ''; ?>>Select Season (Optional)</option>
                                <option value="Spring" <?php echo (isset($product['season']) && $product['season'] === 'Spring') || ($_POST['season'] ?? '') === 'Spring' ? 'selected' : ''; ?>>Spring</option>
                                <option value="Summer" <?php echo (isset($product['season']) && $product['season'] === 'Summer') || ($_POST['season'] ?? '') === 'Summer' ? 'selected' : ''; ?>>Summer</option>
                                <option value="Fall" <?php echo (isset($product['season']) && $product['season'] === 'Fall') || ($_POST['season'] ?? '') === 'Fall' ? 'selected' : ''; ?>>Fall</option>
                                <option value="Winter" <?php echo (isset($product['season']) && $product['season'] === 'Winter') || ($_POST['season'] ?? '') === 'Winter' ? 'selected' : ''; ?>>Winter</option>
                            </select>
                        </div>
                        <div class="faqs-group">
                            <label for="faqs">
                                <span></span>
                                <textarea id="faqs" name="faqs" placeholder="Product FAQs (Enter each FAQ as Question|Answer one per line) Example:
What is the warranty?|This product comes with a 1-year warranty.
How do I clean it?|Use a soft, damp cloth to clean." <?php echo $is_view_mode ? 'readonly' : ''; ?>><?php echo htmlspecialchars($product['faqs'] ?? ($_POST['faqs'] ?? '')); ?></textarea>
                            </label>
                        </div>
                    </div>
                </form>
            </div>
            <footer>
                <p>Copyright © 2025 OfferHub <a href="#">Privacy Policy</a> <a href="#">Terms & Conditions</a> <a href="#">Contact</a></p>
            </footer>
        </main>
    </div>
    <script>
        function openNotificationModal() {
            document.getElementById('notification-modal').style.display = 'flex';
        }

        function closeNotificationModal() {
            document.getElementById('notification-modal').style.display = 'none';
        }
    </script>
</body>
</html>