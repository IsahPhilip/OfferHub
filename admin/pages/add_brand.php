<?php
session_start();
require_once __DIR__ . '/../middleware/auth.php';
require_once __DIR__ . '/../functions/permissions.php';
require_once __DIR__ . '/../../functions/alert_helper.php';
require_once __DIR__ . '/../../config/config.php';

// Restrict to users with manage_brands permission or superadmin
requirePermission('manage_brands');

// Database connection (assumed from config.php)
global $conn;

// Initialize variables
$brand = null;
$brand_id = isset($_GET['brandId']) ? (int)$_GET['brandId'] : 0;
$is_edit = $brand_id > 0;

// Fetch brand details if editing
if ($is_edit) {
    $brand_query = "SELECT * FROM brands WHERE brandId = ?";
    $brand_stmt = mysqli_prepare($conn, $brand_query);
    mysqli_stmt_bind_param($brand_stmt, "i", $brand_id);
    mysqli_stmt_execute($brand_stmt);
    $brand_result = mysqli_stmt_get_result($brand_stmt);
    if ($brand_result && $brand = mysqli_fetch_assoc($brand_result)) {
        // Brand fetched successfully
    } else {
        setAlert('error', 'Error', 'Brand not found');
        header("Location: brands.php");
        exit;
    }
    mysqli_stmt_close($brand_stmt);
}

// Handle image upload
$logoURL = NULL;
if (isset($_FILES['logoURL']) && $_FILES['logoURL']['error'] !== UPLOAD_ERR_NO_FILE) {
    $file = $_FILES['logoURL'];
    $allowedTypes = ['image/jpeg', 'image/png', 'image/gif'];
    $maxSize = 5 * 1024 * 1024; // 5MB

    if (!in_array($file['type'], $allowedTypes)) {
        $addErrors[] = 'Image must be JPEG, PNG, or GIF.';
    }
    if ($file['size'] > $maxSize) {
        $addErrors[] = 'Image size must be 2MB or less.';
    }

    if (empty($addErrors)) {
        $ext = pathinfo($file['name'], PATHINFO_EXTENSION);
        $filename = 'category_' . time() . '_' . uniqid() . '.' . $ext;
        $uploadDir = __DIR__ . '/../../public/assets/images/categories/';
        $uploadPath = $uploadDir . $filename;

        if (!is_dir($uploadDir)) {
            mkdir($uploadDir, 0755, true);
        }

        if (move_uploaded_file($file['tmp_name'], $uploadPath)) {
            $logoURL = 'public/assets/images/categories/' . $filename;
        } else {
            $addErrors[] = 'Failed to upload image.';
        }
    }
}

// Handle form submission
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $name = trim($_POST['name'] ?? '');
    $description = trim($_POST['description'] ?? '');
    $logo_url = trim($_POST['logoURL'] ?? '');
    $facebook_url = trim($_POST['facebookURL'] ?? '');
    $twitter_url = trim($_POST['twitterURL'] ?? '');
    $instagram_url = trim($_POST['instagramURL'] ?? '');
    $website_url = trim($_POST['websiteURL'] ?? '');
    $promotion_banner_url = trim($_POST['promotionBannerURL'] ?? '');
    $promotion_text = trim($_POST['promotionText'] ?? '');
    $promotion_end_date = trim($_POST['promotionEndDate'] ?? '');

    // Validate inputs
    if (empty($name)) {
        setAlert('error', 'Error', 'Brand name is required');
    } else {
        if ($is_edit) {
            // Update existing brand
            $update_query = "UPDATE brands 
                             SET name = ?, description = ?, logoURL = ?, 
                                 facebookURL = ?, twitterURL = ?, instagramURL = ?, websiteURL = ?, 
                                 promotionBannerURL = ?, promotionText = ?, promotionEndDate = ? 
                             WHERE brandId = ?";
            $update_stmt = mysqli_prepare($conn, $update_query);
            mysqli_stmt_bind_param($update_stmt, "ssssssssssi", 
                $name, $description, $logo_url, 
                $facebook_url, $twitter_url, $instagram_url, $website_url, 
                $promotion_banner_url, $promotion_text, $promotion_end_date, 
                $brand_id
            );
            $success = mysqli_stmt_execute($update_stmt);
            mysqli_stmt_close($update_stmt);

            if ($success) {
                setAlert('success', 'Success', 'Brand updated successfully');
                header("Location: brands.php");
                exit;
            } else {
                setAlert('error', 'Error', 'Failed to update brand');
            }
        } else {
            // Add new brand
            $insert_query = "INSERT INTO brands (name, description, logoURL, facebookURL, twitterURL, instagramURL, promotionBannerURL, promotionText, promotionEndDate) 
                             VALUES (?, ?, ?, ?, ?,                             ?, ?, ?, ?)";
            $insert_stmt = mysqli_prepare($conn, $insert_query);
            mysqli_stmt_bind_param($insert_stmt, "sssssssss", 
                $name, $description, $logo_url, 
                $facebook_url, $twitter_url, $instagram_url, 
                $promotion_banner_url, $promotion_text, $promotion_end_date
            );
            $success = mysqli_stmt_execute($insert_stmt);
            mysqli_stmt_close($insert_stmt);

            if ($success) {
                setAlert('success', 'Success', 'Brand added successfully');
                header("Location: brands.php");
                exit;
            } else {
                setAlert('error', 'Error', 'Failed to add brand');
            }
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

$currentPage = 'brands.php';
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
            height: 600px;
        }
        .form-container {
            margin-top: 5rem;
            display: flex;
            width: 100%;
            padding: 20px;
            border-radius: 8px;
            background: var(--w1);
        }
        .form-container form{
            display: flex;
            align-items: start;
            width: 100%;
            gap: 1rem;
        }
        .form-container .form-panel{
            display: flex;
            flex-direction: column;
            width: 50%;
            gap: .5rem;
        }
        .form-container .input-group {
            position:relative;
            display: flex;
            align-items: center;
            width: 100%;
            height: 3rem;
            background: #fff;
            margin: 0;
            border: 1px solid var(--w3);
            border-radius: 5px;
            overflow: hidden;
        }
        .form-container .input-group span{
            font-size: 13px;
            color: grey;
        }
        .image-group, .promotionBannerURL{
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
        .image-group span, .promotionBannerURL span{
            font-size: 13px;
            color: grey;
        }
        .input-group label {
            display: block;
            margin-bottom: 5px;
            font-weight: bold;
        }
        .form-container .input-group input{
            flex: 1;
            border-radius: 5px;
            padding-left: .5rem;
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
        .form-container .input-group select{
            width: 100%;
            height: 100%;
            cursor: pointer;
            color: var(--w3);
            background: #fff;
        }
        .form-container .form-btn{
            display: flex;
            align-items: center;
            gap: 1rem;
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
        .form-container .form-btn button:nth-child(2){
            background: var(--w2);
            color: var(--w4);
        }
        .form-container .form-btn button:nth-child(2):hover{
            background: #d1d1d1;
        }
    </style>
</head>
<body>
    <script>
        window.alertData = <?php
            $alerts = isset($_SESSION['alerts']) ? $_SESSION['alerts'] : [];
            echo json_encode($alerts);
            unset($_SESSION['alerts']);
        ?>;
    </script>
    <script src="../../public/assets/js/alert.js"></script>
    <div class="wrapper">
        <!-- Sidebar -->
        <?php include __DIR__ . '/../components/sidebar.php' ?>

        <!-- Main Content -->
        <main class="main-content">
        <header>
            <h1><?php echo $is_edit ? 'Edit Brand' : 'Add New Brand'; ?></h1>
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
                <form action="" method="post">
                    <div class="form-panel">
                        <div class="image-group">
                            <label for="logoURL">
                                <span id="logoURLImage">Select Brand Logo</span>
                                <input type="file" id="logoURL" name="logoURL" placeholder="Logo URL"  value="" accept="image/jpeg,image/png,image/gif" required>
                            </label>
                        </div>
                        <div class="input-group">
                            <input type="text" id="name" name="name" placeholder="Brand Name" value="<?php echo $is_edit ? htmlspecialchars($brand['name']) : ''; ?>" required>
                        </div>
                        <div class="input-group">
                            <input type="text" id="description" name="description" placeholder="Description" value="<?php echo $is_edit ? htmlspecialchars($brand['description']) : ''; ?>" required>
                        </div>
                        <div class="input-group">
                            <input type="text" id="promotionText" name="promotionText" placeholder="Promotion Text" value="<?php echo $is_edit ? htmlspecialchars($brand['promotionText']) : ''; ?>">
                        </div>
                        <div class="input-group">
                            <input type="datetime-local" id="promotionEndDate" name="promotionEndDate" placeholder="Promotion End Date" value="<?php echo $is_edit && $brand['promotionEndDate'] ? date('Y-m-d\TH:i', strtotime($brand['promotionEndDate'])) : ''; ?>">
                        </div>
                        <div class="form-btn">
                            <button type="submit"><?php echo $is_edit ? 'Update Brand' : 'Add Brand'; ?></button>
                            <button type="button" class="cancel" onclick="window.location.href='brands.php'">Cancel</button>
                        </div>
                    </div>
                    <div class="form-panel">
                        <div class="promotionBannerURL">
                            <label for="promotionBannerURL">
                                <span id="promotionBannerURLLabel">Select Promotion Banner Image</span>
                                <input type="file" id="promotionBannerURL" name="promotionBannerURL" accept="image/jpeg,image/png,image/jpg" multiple>
                            </label>
                        </div>
                        <div class="input-group">
                            <input type="url" id="facebookURL" name="facebookURL" placeholder="Facebook URL" value="<?php echo $is_edit ? htmlspecialchars($brand['facebookURL']) : ''; ?>">
                        </div>
                        <div class="input-group">
                            <input type="url" id="twitterURL" name="twitterURL" placeholder="Twitter URL" value="<?php echo $is_edit ? htmlspecialchars($brand['twitterURL']) : ''; ?>">
                        </div>
                        <div class="input-group">
                            <input type="url" id="instagramURL" name="instagramURL" placeholder="Instagram URL" value="<?php echo $is_edit ? htmlspecialchars($brand['instagramURL']) : ''; ?>">
                        </div>
                        <div class="input-group">
                            <input type="url" id="websiteURL" name="websiteURL" placeholder="Website URL" value="<?php echo $is_edit ? htmlspecialchars($brand['websiteURL']) : ''; ?>">
                        </div>
                    </div>
                </form>
            </div>
            <footer>
                <p>Copyright © 2025 OfferHub <a href="#">Privacy Policy</a> <a href="#">Terms & Conditions</a> <a href="#">Contact</a></p>
            </footer>
        </main>
    </div>
</body>
</html>