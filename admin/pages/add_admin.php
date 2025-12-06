<?php
session_start();
require_once __DIR__ . '/../middleware/auth.php';
require_once __DIR__ . '/../functions/permissions.php';
require_once __DIR__ . '/../../functions/alert_helper.php';
require_once __DIR__ . '/../../config/config.php';

// Restrict to superadmin only
requireSuperAdmin();

// Fetch current admin profile
$adminQuery = "SELECT adminId, adminName, email, phoneNumber, adminImage, role, permissions FROM admin WHERE adminId = ?";
$stmt = mysqli_prepare($conn, $adminQuery);
mysqli_stmt_bind_param($stmt, 'i', $_SESSION['admin_id']);
mysqli_stmt_execute($stmt);
$admin = mysqli_stmt_get_result($stmt)->fetch_assoc();
mysqli_stmt_close($stmt);
$permissions = $admin['permissions'] ? json_decode($admin['permissions'], true) : [];

// Available roles from ENUM
$roles = [
    'superadmin', 'admin', 'editor', 'viewer', 'customer_support',
    'marketing_manager', 'sales_manager', 'developer', 'finance_manager', 'content_creator'
];

// Handle form submission
if ($_SERVER['REQUEST_METHOD'] === 'POST' && verifyCsrfToken($_POST['csrf_token'])) {
    $adminName = filter_var($_POST['adminName'], FILTER_SANITIZE_STRING);
    $email = filter_var($_POST['email'], FILTER_SANITIZE_EMAIL);
    $password = $_POST['password'];
    $phoneNumber = filter_var($_POST['phoneNumber'], FILTER_SANITIZE_STRING) ?: null;
    $role = $_POST['role'];

    try {
        // Validate inputs
        if (empty($adminName) || strlen($adminName) > 50) {
            throw new Exception('Admin name is required and must be 50 characters or less.');
        }
        if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
            throw new Exception('Invalid email address.');
        }
        if (strlen($password) < 8) {
            throw new Exception('Password must be at least 8 characters.');
        }
        if ($phoneNumber && !preg_match('/^\+?[1-9]\d{1,14}$/', $phoneNumber)) {
            throw new Exception('Invalid phone number format.');
        }
        if (!in_array($role, $roles)) {
            throw new Exception('Invalid role selected.');
        }

        // Check if email already exists
        $query = "SELECT adminId FROM admin WHERE email = ?";
        $stmt = mysqli_prepare($conn, $query);
        mysqli_stmt_bind_param($stmt, 's', $email);
        mysqli_stmt_execute($stmt);
        $result = mysqli_stmt_get_result($stmt);
        if ($result->num_rows > 0) {
            throw new Exception('Email is already registered.');
        }
        mysqli_stmt_close($stmt);

        // Hash password
        $hashedPassword = password_hash($password, PASSWORD_DEFAULT);

        // Handle image upload (optional, enable if file input is added)
        $adminImage = '/assets/icons/default-admin.png';
        if (isset($_FILES['adminImage']) && $_FILES['adminImage']['error'] === UPLOAD_ERR_OK) {
            $uploadDir = __DIR__ . '/../../assets/uploads/admins/';
            $fileName = uniqid() . '-' . basename($_FILES['adminImage']['name']);
            $uploadPath = $uploadDir . $fileName;
            $fileType = strtolower(pathinfo($uploadPath, PATHINFO_EXTENSION));
            if (!in_array($fileType, ['jpg', 'jpeg', 'png', 'gif'])) {
                throw new Exception('Only JPG, JPEG, PNG, and GIF files are allowed.');
            }
            if ($_FILES['adminImage']['size'] > 5000000) { // 5MB limit
                throw new Exception('Image file is too large.');
            }
            if (!move_uploaded_file($_FILES['adminImage']['tmp_name'], $uploadPath)) {
                throw new Exception('Failed to upload image.');
            }
            $adminImage = '/admin/assets/uploads/admins/' . $fileName;
        }

        // Insert new admin
        $query = "INSERT INTO admin (adminName, email, password, phoneNumber, role, status, adminImage, createdAt) 
                  VALUES (?, ?, ?, ?, ?, 'Active', ?, NOW())";
        $stmt = mysqli_prepare($conn, $query);
        mysqli_stmt_bind_param($stmt, 'ssssss', $adminName, $email, $hashedPassword, $phoneNumber, $role, $adminImage);
        if (!mysqli_stmt_execute($stmt)) {
            throw new Exception('Failed to add admin.');
        }
        mysqli_stmt_close($stmt);

        setAlert('success', 'Admin Added', "Admin $adminName has been added successfully.");
        header('Location: admins.php');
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

$currentPage = 'admins.php';
?>

<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Add New Admin - OfferHub Admin</title>
    <link rel="stylesheet" href="../../admin/assets/css/style.css">
    <link href="https://unpkg.com/boxicons@2.1.2/css/boxicons.min.css" rel='stylesheet'>
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.0.0/css/all.min.css">
    <script src="../../admin/assets/js/main.js"></script>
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
                <h1>Add Admin</h1>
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
                                            <div class="notification-icon">
                                                <i class='bx bx-user'></i>
                                            </div>
                                            <div class="notification-text">
                                                <h4 class="text">New customer registered.</h4>
                                                <p class="date"><?php echo date('F d, Y | h:i A'); ?></p>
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
                <form action="add_admin.php" method="POST" class="admin-form" enctype="multipart/form-data">
                    <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($_SESSION['csrf_token']); ?>">
                    <div class="input-group">
                        <input type="text" id="adminName" name="adminName" placeholder="Enter admin name" required>
                    </div>
                    <div class="input-group">
                        <input type="email" id="email" name="email" placeholder="Enter admin email" required>
                    </div>
                    <div class="input-group">
                        <input type="password" id="password" name="password" placeholder="Enter password" required>
                    </div>
                    <div class="input-group">
                        <input type="text" id="phoneNumber" name="phoneNumber" placeholder="Enter phone number">
                    </div>
                    <div class="input-group">
                        <select id="role" name="role" required>
                            <option value="" disabled selected>Select Role</option>
                            <?php foreach ($roles as $role): ?>
                                <option value="<?php echo htmlspecialchars($role); ?>">
                                    <?php echo htmlspecialchars(ucfirst(str_replace('_', ' ', $role))); ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <!-- Optional: Uncomment to enable image upload -->
                    <!--
                    <div class="image-group">
                        <input type="file" id="adminImage" name="adminImage" accept="image/*">
                        <span>Upload Admin Image (JPG, PNG, GIF)</span>
                    </div>
                    -->
                    <div class="form-btn">
                        <button type="submit">Add Admin</button>
                        <button type="button" onclick="window.location.href='admins.php'">Cancel</button>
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