<?php
session_start();
require_once __DIR__ . '/../middleware/auth.php';
require_once __DIR__ . '/../functions/permissions.php';
require_once __DIR__ . '/../../functions/alert_helper.php';
require_once __DIR__ . '/../../config/config.php';

// Restrict to users with manage_coupons permission
requirePermission('manage_coupons');

global $conn;

// Initialize variables for edit mode
$editMode = false;
$coupon = null;
if (isset($_GET['edit']) && is_numeric($_GET['edit'])) {
    $editCouponId = intval($_GET['edit']);
    $query = "SELECT * FROM coupons WHERE couponId = ? AND deletedAt IS NULL";
    $stmt = mysqli_prepare($conn, $query);
    mysqli_stmt_bind_param($stmt, 'i', $editCouponId);
    mysqli_stmt_execute($stmt);
    $result = mysqli_stmt_get_result($stmt);
    $coupon = mysqli_fetch_assoc($result);
    mysqli_stmt_close($stmt);
    if ($coupon) {
        $editMode = true;
    } else {
        setAlert('error', 'Invalid Coupon', 'Coupon not found.');
        header('Location: coupons.php');
        exit;
    }
}

// Handle coupon creation or update
if ($_SERVER['REQUEST_METHOD'] === 'POST' && (isset($_POST['create_coupon']) || isset($_POST['update_coupon'])) && verifyCsrfToken($_POST['_csrf_'])) {
    try {
        $code = trim($_POST['code'] ?? '');
        $discount = trim($_POST['discount'] ?? '');
        $brandId = (int)($_POST['brandId'] ?? 0);
        $link = trim($_POST['link'] ?? '');
        if (!empty($link) && !filter_var($link, FILTER_VALIDATE_URL)) {
            throw new Exception('Invalid link URL.');
        }
        $discount_percentage = (float)($_POST['discount_percentage'] ?? 0);
        $min_order_value = (float)($_POST['min_order_value'] ?? 0);
        $expiry_date = $_POST['expiry_date'] ?? '';
        if (empty($expiry_date) || !strtotime($expiry_date) || strtotime($expiry_date) < time()) {
            throw new Exception('Expiry date must be in the future.');
        }
        $is_active = isset($_POST['is_active']) ? 1 : 0;
        $discount_type = $_POST['discount_type'] ?? 'percentage';

        // Validate inputs
        if (empty($code) || strlen($code) < 4 || strlen($code) > 10) {
            throw new Exception('Coupon code must be 4-10 characters.');
        }
        if (empty($discount)) {
            throw new Exception('Discount description is required.');
        }
        if ($brandId <= 0) {
            throw new Exception('A valid brand must be selected.');
        }
        if ($discount_percentage <= 0 || $discount_percentage > 100) {
            throw new Exception('Discount percentage must be between 0 and 100.');
        }
        if ($min_order_value < 0) {
            throw new Exception('Minimum order value cannot be negative.');
        }
        if (!in_array($discount_type, ['percentage', 'bogo', 'fixed'])) {
            throw new Exception('Invalid discount type.');
        }

        // Handle image upload
        $imageURL = $editMode ? $coupon['imageURL'] : '';
        if (isset($_FILES['imageURL']) && $_FILES['imageURL']['error'] === UPLOAD_ERR_OK) {
            $allowed_types = ['image/jpeg', 'image/png', 'image/gif'];
            $file_type = mime_content_type($_FILES['imageURL']['tmp_name']);
            if (!in_array($file_type, $allowed_types)) {
                throw new Exception('Only JPEG, PNG, or GIF images are allowed.');
            }
            $max_size = 2 * 1024 * 1024; // 2MB
            if ($_FILES['imageURL']['size'] > $max_size) {
                throw new Exception('Image size must be less than 2MB.');
            }
            $ext = pathinfo($_FILES['imageURL']['name'], PATHINFO_EXTENSION);
            $filename = 'coupon_' . time() . '_' . bin2hex(random_bytes(4)) . '.' . $ext;
            $upload_dir = __DIR__ . '/../../admin/uploads/coupons/';
            if (!is_dir($upload_dir)) {
                mkdir($upload_dir, 0755, true);
            }
            $upload_path = $upload_dir . $filename;
            if (!move_uploaded_file($_FILES['imageURL']['tmp_name'], $upload_path)) {
                throw new Exception('Failed to upload image.');
            }
            $imageURL = '/admin/uploads/coupons/' . $filename;
            // Delete old image if updating
            if ($editMode && $coupon['imageURL'] && file_exists(__DIR__ . '/../../' . $coupon['imageURL'])) {
                unlink(__DIR__ . '/../../' . $coupon['imageURL']);
            }
        } elseif (!$editMode) {
            throw new Exception('Coupon image is required.');
        }

        // Check if code is unique (exclude current coupon in edit mode)
        $query = "SELECT couponId FROM coupons WHERE code = ? AND couponId != ?";
        $stmt = mysqli_prepare($conn, $query);
        $editCouponId = $editMode ? $coupon['couponId'] : 0;
        mysqli_stmt_bind_param($stmt, 'si', $code, $editCouponId);
        mysqli_stmt_execute($stmt);
        $result = mysqli_stmt_get_result($stmt);
        if (mysqli_num_rows($result) > 0) {
            throw new Exception('Coupon code already exists.');
        }
        mysqli_stmt_close($stmt);

        // Validate brandId
        $query = "SELECT brandId FROM brands WHERE brandId = ?";
        $stmt = mysqli_prepare($conn, $query);
        mysqli_stmt_bind_param($stmt, 'i', $brandId);
        mysqli_stmt_execute($stmt);
        $result = mysqli_stmt_get_result($stmt);
        if (mysqli_num_rows($result) === 0) {
            throw new Exception('Invalid brand selected.');
        }
        mysqli_stmt_close($stmt);

        // Restrict brand selection
        if (!isSuperAdmin() && !hasPermission('manage_brands') && $brandId != ($_POST['brandId'] ?? 0)) {
            throw new Exception('Permission denied: You cannot select a brand.');
        }

        if ($editMode) {
            // Update coupon
            $query = "
                UPDATE coupons
                SET code = ?, discount = ?, brandId = ?, imageURL = ?, link = ?, discount_percentage = ?,
                    min_order_value = ?, expiry_date = ?, is_active = ?, discount_type = ?, updatedAt = NOW()
                WHERE couponId = ?
            ";
            $stmt = mysqli_prepare($conn, $query);
            mysqli_stmt_bind_param($stmt, 'ssissddsis', $code, $discount, $brandId, $imageURL, $link, $discount_percentage, $min_order_value, $expiry_date, $is_active, $discount_type, $coupon['couponId']);
            if (!mysqli_stmt_execute($stmt)) {
                throw new Exception('Failed to update coupon.');
            }
            mysqli_stmt_close($stmt);

            // Log action
            $logQuery = "INSERT INTO audit_logs (adminId, action, resource, ip, createdAt) VALUES (?, 'update_coupon', ?, ?, NOW())";
            $stmt = mysqli_prepare($conn, $logQuery);
            $ip = $_SERVER['REMOTE_ADDR'];
            $resource = "coupon_{$coupon['couponId']}";
            mysqli_stmt_bind_param($stmt, 'iss', $_SESSION['admin_id'], $resource, $ip);
            mysqli_stmt_execute($stmt);
            mysqli_stmt_close($stmt);

            setAlert('success', 'Coupon Updated', 'Coupon updated successfully!');
        } else {
            // Insert coupon
            $query = "
                INSERT INTO coupons (code, discount, brandId, imageURL, link, discount_percentage, min_order_value, expiry_date, is_active, discount_type, createdAt)
                VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, NOW())
            ";
            $stmt = mysqli_prepare($conn, $query);
            mysqli_stmt_bind_param($stmt, 'ssissddsis', $code, $discount, $brandId, $imageURL, $link, $discount_percentage, $min_order_value, $expiry_date, $is_active, $discount_type);
            if (!mysqli_stmt_execute($stmt)) {
                throw new Exception('Failed to create coupon.');
            }
            mysqli_stmt_close($stmt);

            // Log action
            $logQuery = "INSERT INTO audit_logs (adminId, action, resource, ip, createdAt) VALUES (?, 'create_coupon', ?, ?, NOW())";
            $stmt = mysqli_prepare($conn, $logQuery);
            $ip = $_SERVER['REMOTE_ADDR'];
            $resource = "coupon_" . mysqli_insert_id($conn);
            mysqli_stmt_bind_param($stmt, 'iss', $_SESSION['admin_id'], $resource, $ip);
            mysqli_stmt_execute($stmt);
            mysqli_stmt_close($stmt);

            setAlert('success', 'Coupon Created', 'Coupon created successfully!');
        }

        header('Location: coupons.php');
        exit;
    } catch (Exception $e) {
        setAlert('error', 'Error', $e->getMessage());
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

$currentPage = 'coupons.php';
?>

<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Coupons - OfferHub Admin</title>
    <link rel="stylesheet" href="../../admin/assets/css/style.css">
    <link href="https://unpkg.com/boxicons@2.1.2/css/boxicons.min.css" rel="stylesheet">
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
        input[type=datetime-local] {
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
        .form-btn .submit{
            background: var(--orange);
            color: var(--w1);
        }
        .form-btn .reset{
            background: #e4e4e4;
            color: var(--w3);
            font-weight: 600;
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
                <h1>Create Coupon</h1>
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
            <!-- Create Coupon Form -->
            <div class="form-container">
                <form method="POST" enctype="multipart/form-data">
                    <input type="hidden" name="_csrf_" value="<?php echo htmlspecialchars($_SESSION['csrf_token']); ?>">
                    <div class="form-panel">
                        <div class="image-group">
                            <label for="imageURL">
                                <span>
                                    <?php if ($editMode && $coupon['imageURL']): ?>
                                        <img src="<?php echo htmlspecialchars($coupon['imageURL']); ?>" style="max-width: 100%; max-height: 100%;">
                                    <?php else: ?>
                                        Coupon Image
                                    <?php endif; ?>
                                </span>
                                <input type="file" name="imageURL" id="imageURL" accept="image/jpeg,image/png,image/gif" <?php echo $editMode ? '' : 'required'; ?>>
                            </label>
                        </div>
                        <div class="input-group">
                            <input type="text" name="code" id="code" placeholder="Coupon Code" value="<?php echo $editMode ? htmlspecialchars($coupon['code']) : (isset($_POST['code']) ? htmlspecialchars($_POST['code']) : ''); ?>" required>
                        </div>
                        <div class="input-group">
                            <input type="text" name="discount" id="discount" placeholder="Discount Description" value="<?php echo $editMode ? htmlspecialchars($coupon['discount']) : (isset($_POST['discount']) ? htmlspecialchars($_POST['discount']) : ''); ?>" required>
                        </div>
                        <div class="input-group">
                            <select name="discount_type" id="discount_type" required>
                                <option value="percentage" <?php echo ($editMode && $coupon['discount_type'] === 'percentage') || (isset($_POST['discount_type']) && $_POST['discount_type'] === 'percentage') ? 'selected' : ''; ?>>Percentage</option>
                                <option value="bogo" <?php echo ($editMode && $coupon['discount_type'] === 'bogo') || (isset($_POST['discount_type']) && $_POST['discount_type'] === 'bogo') ? 'selected' : ''; ?>>Buy One Get One</option>
                                <option value="fixed" <?php echo ($editMode && $coupon['discount_type'] === 'fixed') || (isset($_POST['discount_type']) && $_POST['discount_type'] === 'fixed') ? 'selected' : ''; ?>>Fixed Amount</option>
                            </select>
                        </div>
                        <div class="form-btn">
                            <button type="submit" class="submit" name="<?php echo $editMode ? 'update_coupon' : 'create_coupon'; ?>"><?php echo $editMode ? 'Update' : 'Create'; ?></button>
                        </div>
                    </div>
                    <div class="form-panel">
                        <div class="input-group">
                            <input type="number" name="discount_percentage" id="discount_percentage" placeholder="Discount Percentage (%)" step="0.01" min="0" max="100" value="<?php echo $editMode ? htmlspecialchars($coupon['discount_percentage']) : (isset($_POST['discount_percentage']) ? htmlspecialchars($_POST['discount_percentage']) : ''); ?>" required>
                        </div>
                        <div class="input-group">
                            <input type="number" name="min_order_value" id="min_order_value" placeholder="Minimum Order Value (₦)" step="0.01" min="0" value="<?php echo $editMode ? htmlspecialchars($coupon['min_order_value']) : (isset($_POST['min_order_value']) ? htmlspecialchars($_POST['min_order_value']) : ''); ?>" required>
                        </div>
                        <div class="input-group">
                            <input type="datetime-local" name="expiry_date" id="expiry_date" placeholder="Expiry Date" value="<?php echo $editMode ? date('Y-m-d\TH:i', strtotime($coupon['expiry_date'])) : (isset($_POST['expiry_date']) ? htmlspecialchars($_POST['expiry_date']) : ''); ?>" required>
                        </div>
                        <div class="input-group">
                            <input type="url" name="link" id="link" placeholder="Link" value="<?php echo $editMode ? htmlspecialchars($coupon['link']) : (isset($_POST['link']) ? htmlspecialchars($_POST['link']) : ''); ?>">
                        </div>
                        <label class="checkbox-label">
                            <input type="checkbox" name="is_active" value="1" <?php echo ($editMode && $coupon['is_active']) || isset($_POST['is_active']) ? 'checked' : ''; ?>> Active
                        </label>
                        <div class="input-group">
                            <select name="brandId" id="brandId" required <?php echo !isSuperAdmin() && !hasPermission('manage_brands') ? 'disabled' : ''; ?>>
                                <option value="">Select Brand</option>
                                <?php
                                $query = "SELECT brandId, name FROM brands WHERE deletedAt IS NULL ORDER BY name";
                                $result = mysqli_query($conn, $query);
                                while ($brand = mysqli_fetch_assoc($result)) {
                                    $selected = ($editMode && $coupon['brandId'] == $brand['brandId']) || (isset($_POST['brandId']) && $_POST['brandId'] == $brand['brandId']) ? 'selected' : '';
                                    echo "<option value='{$brand['brandId']}' $selected>" . htmlspecialchars($brand['name']) . "</option>";
                                }
                                mysqli_free_result($result);
                                ?>
                            </select>
                        </div>
                        <div class="form-btn">
                            <button type="reset" class="reset">Cancel</button>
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
            document.getElementById('modal').style.display = 'flex';
        }

        function closeNotificationModal() {
            document.getElementById('modal').style.display = 'none';
        }

        // Preview uploaded image
        document.getElementById('imageURL').addEventListener('change', function(e) {
            const file = e.target.files[0];
            if (file) {
                const reader = new FileReader();
                reader.onload = function(e) {
                    const span = document.querySelector('.image-group span');
                    span.innerHTML = `<img src="${e.target.result}" style="max-width: 100%; max-height: 100%;">`;
                };
                reader.readAsDataURL(file);
            }
        });

        document.querySelector('form').addEventListener('submit', function(e) {
            const code = document.getElementById('code').value;
            const discountPercentage = document.getElementById('discount_percentage').value;
            if (code.length < 4 || code.length > 10) {
                alert('Coupon code must be 4-10 characters.');
                e.preventDefault();
            }
            if (discountPercentage <= 0 || discountPercentage > 100) {
                alert('Discount percentage must be between 0 and 100.');
                e.preventDefault();
            }
        });
    </script>
</body>
</html>