<?php
session_start();
require_once __DIR__ . '/../middleware/auth.php';
require_once __DIR__ . '/../functions/permissions.php';
require_once __DIR__ . '/../../functions/alert_helper.php';
require_once __DIR__ . '/../../config/config.php';

global $conn;

// Permission check
requirePermission('manage_users');

// Handle form submission
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['add_customer']) && verifyCsrfToken($_POST['csrf_token'])) {
    try {
        $userName = trim(filter_var($_POST['userName'], FILTER_SANITIZE_STRING));
        $firstName = trim(filter_var($_POST['firstName'], FILTER_SANITIZE_STRING));
        $secondName = trim(filter_var($_POST['secondName'], FILTER_SANITIZE_STRING));
        $otherNames = trim(filter_var($_POST['otherNames'], FILTER_SANITIZE_STRING)) ?: null;
        $email = trim(filter_var($_POST['email'], FILTER_SANITIZE_EMAIL));
        $phoneNumber = trim(filter_var($_POST['phoneNumber'], FILTER_SANITIZE_STRING));
        $country = trim(filter_var($_POST['country'], FILTER_SANITIZE_STRING)) ?: null;
        $password = $_POST['password'] ?? '';
        $emailNotifications = isset($_POST['emailNotifications']) ? 1 : 0;
        $pushNotifications = isset($_POST['pushNotifications']) ? 1 : 0;
        $smsNotifications = isset($_POST['smsNotifications']) ? 1 : 0;
        $promoNotifications = isset($_POST['promoNotifications']) ? 1 : 0;
        $doNotDisturb = isset($_POST['doNotDisturb']) ? 1 : 0;
        $twoFactorEnabled = isset($_POST['twoFactorEnabled']) ? 1 : 0;
        $userImage = null;

        // Validation
        if (!$userName || !$firstName || !$secondName || !$email || !$phoneNumber || !$password) {
            throw new Exception('Please fill in all required fields.');
        }
        if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
            throw new Exception('Invalid email address.');
        }
        if (!preg_match('/^\+?[1-9]\d{1,14}$/', $phoneNumber)) {
            throw new Exception('Invalid phone number format.');
        }
        if (strlen($password) < 8) {
            throw new Exception('Password must be at least 8 characters long.');
        }

        // Handle image upload
        if (isset($_FILES['userImage']) && $_FILES['userImage']['error'] === UPLOAD_ERR_OK) {
            $uploadDir = __DIR__ . '/../../uploads/users/';
            if (!is_dir($uploadDir)) {
                mkdir($uploadDir, 0755, true);
            }
            $fileExt = pathinfo($_FILES['userImage']['name'], PATHINFO_EXTENSION);
            $fileName = uniqid('user_') . '.' . $fileExt;
            $filePath = $uploadDir . $fileName;
            $allowedTypes = ['jpg', 'jpeg', 'png', 'gif'];
            if (!in_array(strtolower($fileExt), $allowedTypes)) {
                throw new Exception('Invalid image format. Only JPG, PNG, or GIF allowed.');
            }
            if ($_FILES['userImage']['size'] > 2 * 1024 * 1024) {
                throw new Exception('Image size must be less than 2MB.');
            }
            if (!move_uploaded_file($_FILES['userImage']['tmp_name'], $filePath)) {
                throw new Exception('Failed to upload image.');
            }
            $userImage = 'uploads/users/' . $fileName;
        }

        // Check for unique email
        $query = "SELECT userId FROM users WHERE email = ? AND deletedAt IS NULL";
        $stmt = mysqli_prepare($conn, $query);
        mysqli_stmt_bind_param($stmt, 's', $email);
        mysqli_stmt_execute($stmt);
        $result = mysqli_stmt_get_result($stmt);
        if (mysqli_num_rows($result) > 0) {
            throw new Exception('Email is already in use.');
        }
        mysqli_stmt_close($stmt);

        // Check for unique phone number
        $query = "SELECT userId FROM users WHERE phoneNumber = ? AND deletedAt IS NULL";
        $stmt = mysqli_prepare($conn, $query);
        mysqli_stmt_bind_param($stmt, 's', $phoneNumber);
        mysqli_stmt_execute($stmt);
        $result = mysqli_stmt_get_result($stmt);
        if (mysqli_num_rows($result) > 0) {
            throw new Exception('Phone number is already in use.');
        }
        mysqli_stmt_close($stmt);

        // Hash password
        $hashedPassword = password_hash($password, PASSWORD_BCRYPT);

        // Insert customer
        $query = "INSERT INTO users (userName, firstName, secondName, otherNames, email, phoneNumber, country, password, emailNotifications, pushNotifications, smsNotifications, promoNotifications, doNotDisturb, twoFactorEnabled, userImage, createdAt)
                  VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, NOW())";
        $stmt = mysqli_prepare($conn, $query);
        mysqli_stmt_bind_param(
            $stmt,
            'sssssssiiiiis',
            $userName, $firstName, $secondName, $otherNames, $email, $phoneNumber, $country,
            $hashedPassword, $emailNotifications, $pushNotifications, $smsNotifications,
            $promoNotifications, $doNotDisturb, $twoFactorEnabled, $userImage
        );
        if (!mysqli_stmt_execute($stmt)) {
            throw new Exception('Failed to add customer.');
        }
        $userId = mysqli_insert_id($conn);
        mysqli_stmt_close($stmt);

        // Log action
        $logQuery = "INSERT INTO audit_logs (adminId, action, resource, ip, createdAt) VALUES (?, 'add_customer', ?, ?, NOW())";
        $stmt = mysqli_prepare($conn, $logQuery);
        $resource = 'customer_' . $userId;
        $ip = $_SERVER['REMOTE_ADDR'];
        mysqli_stmt_bind_param($stmt, 'iss', $_SESSION['admin_id'], $resource, $ip);
        mysqli_stmt_execute($stmt);
        mysqli_stmt_close($stmt);

        // Add notification
        $notificationQuery = "INSERT INTO admin_notifications (adminId, type, title, message, createdAt) VALUES (?, 'Customers', 'New Customer Added', ?, NOW())";
        $stmt = mysqli_prepare($conn, $notificationQuery);
        $message = "Customer {$userName} ({$email}) was added by admin {$_SESSION['admin_id']}.";
        mysqli_stmt_bind_param($stmt, 'is', $_SESSION['admin_id'], $message);
        mysqli_stmt_execute($stmt);
        mysqli_stmt_close($stmt);

        setAlert('success', 'Customer Added', 'Customer has been added successfully.');
        header('Location: customers.php?_csrf=' . urlencode($_SESSION['csrf_token']));
        exit;
    } catch (Exception $e) {
        setAlert('error', 'Error', $e->getMessage());
    }
}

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
if (!$stmt) throw new Exception('Database error: Unable to prepare notifications query.');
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

// Fetch current admin profile
$adminQuery = "SELECT adminId, adminName, email, phoneNumber, adminImage, role, permissions FROM admin WHERE adminId = ?";
$stmt = mysqli_prepare($conn, $adminQuery);
mysqli_stmt_bind_param($stmt, 'i', $_SESSION['admin_id']);
mysqli_stmt_execute($stmt);
$admin = mysqli_stmt_get_result($stmt)->fetch_assoc();
mysqli_stmt_close($stmt);
$permissions = $admin['permissions'] ? json_decode($admin['permissions'], true) : [];

$currentPage = 'customers.php';
?>

<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Add Customer - OfferHub Admin</title>
    <link rel="stylesheet" href="../../admin/assets/css/style.css">
    <link href="https://unpkg.com/boxicons@2.1.2/css/boxicons.min.css" rel="stylesheet">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.0.0/css/all.min.css">
    <script src="../../admin/assets/js/main.js"></script>
    <style>
        .main-content { height: 800px; }
        .form-container {
            max-width: 600px;
            margin: 5rem auto;
            background: var(--w1);
            padding: 20px;
            border-radius: 8px;
        }
        .form-container .input-group {
            display: flex;
            align-items: center;
            gap: 0.5rem;
            width: 100%;
            height: 3rem;
            margin: 15px 0;
            background: #fff;
            border: 1px solid var(--w3);
            border-radius: 5px;
            padding-left: 0.5rem;
        }
        .form-container .input-group span { font-size: 13px; color: grey; }
        .image-group {
            display: flex;
            align-items: center;
            justify-content: center;
            gap: 0.5rem;
            width: 100%;
            height: 10rem;
            border-radius: 5px;
            background: #fff;
            border: 1px dashed var(--w3);
            margin: 15px 0;
        }
        .form-container .image-group span { font-size: 13px; color: grey; }
        .form-container .input-group input, .form-container .input-group select {
            flex: 1;
            border: none;
            outline: none;
            height: 100%;
            border-radius: 5px;
        }
        .form-container .input-group:focus-within { border: 1px solid var(--orange); }
        .form-container .form-btn {
            display: flex;
            gap: 1rem;
        }
        .form-container .form-btn button {
            background: var(--orange);
            color: #fff;
            width: 100%;
            height: 3rem;
            border: none;
            border-radius: 0.5rem;
            cursor: pointer;
        }
        .form-container .form-btn button:hover { background: var(--dark-orange); }
        .form-container .form-btn button:nth-child(2) {
            background: var(--w2);
            color: var(--w4);
        }
        .form-container .form-btn button:nth-child(2):hover { background: #d1d1d1; }
        .multi-group label { margin: 10px 0; display: block; }
        .error { color: red; font-size: 12px; display: none; }
        .input-group.invalid { border: 1px solid red; }
    </style>
</head>
<body>
    <?php include __DIR__ . '/../../functions/alert.php'; ?>
    <div class="wrapper">
        <!-- Sidebar -->
        <?php include __DIR__ . '/../components/sidebar.php' ?>
        
        <main class="main-content">
            <header>
                <h1>Add New Customer</h1>
                <div class="header-tools">
                    <div class="searchbar-container">
                        <input type="search" placeholder="Search stock, order, etc.">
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
                        <img src="<?php echo htmlspecialchars($admin['adminImage'] ?: '/admin/assets/images/default-user.png'); ?>" alt="User">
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
            <div class="form-container">
                <form method="POST" enctype="multipart/form-data" id="add-customer-form" autocomplete="off">
                    <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($_SESSION['csrf_token']); ?>">
                    <input type="hidden" name="add_customer" value="1">
                    <div class="input-group">
                        <input type="text" name="userName" id="userName" placeholder="Username" required>
                        <span class="error" id="userName-error">Username is required.</span>
                    </div>
                    <div class="input-group">
                        <input type="text" name="firstName" id="firstName" placeholder="First name" required>
                        <span class="error" id="firstName-error">First name is required.</span>
                    </div>
                    <div class="input-group">
                        <input type="text" name="secondName" id="secondName" placeholder="Second name" required>
                        <span class="error" id="secondName-error">Second name is required.</span>
                    </div>
                    <div class="input-group">
                        <input type="text" name="otherNames" id="otherNames" placeholder="Other names">
                    </div>
                    <div class="input-group">
                        <input type="email" name="email" id="email" placeholder="Email" required>
                        <span class="error" id="email-error">Valid email is required.</span>
                    </div>
                    <div class="input-group">
                        <input type="tel" name="phoneNumber" id="phoneNumber" placeholder="Phone number (e.g., +2341234567890)" required>
                        <span class="error" id="phoneNumber-error">Valid phone number is required.</span>
                    </div>
                    <div class="input-group">
                        <input type="password" name="password" id="password" placeholder="Password" required>
                        <span class="error" id="password-error">Password must be at least 8 characters.</span>
                    </div>
                    <div class="input-group">
                        <input type="text" name="country" id="country" placeholder="Country">
                    </div>
                    <div class="image-group">
                        <input type="file" name="userImage" id="userImage" accept="image/*">
                        <span>Upload Profile Image (JPG, PNG, GIF, max 2MB)</span>
                    </div>
                    <div class="multi-group">
                        <label><input type="checkbox" name="emailNotifications" value="1"> Email Notifications</label>
                        <label><input type="checkbox" name="pushNotifications" value="1"> Push Notifications</label>
                        <label><input type="checkbox" name="smsNotifications" value="1"> SMS Notifications</label>
                        <label><input type="checkbox" name="promoNotifications" value="1"> Promo Notifications</label>
                        <label><input type="checkbox" name="doNotDisturb" value="1"> Do Not Disturb</label>
                        <label><input type="checkbox" name="twoFactorEnabled" value="1"> Two-Factor Authentication</label>
                    </div>
                    <div class="form-btn">
                        <button type="submit">Add Customer</button>
                        <button type="button" onclick="window.location.href='customers.php?_csrf=<?php echo urlencode($_SESSION['csrf_token']); ?>'">Cancel</button>
                    </div>
                </form>
            </div>
            <footer>
                <p>Copyright © 2025 OfferHub <a href="#">Privacy Policy</a> <a href="#">Terms & Conditions</a> <a href="#">Contact</a></p>
            </footer>
        </main>
    </div>
    <script>
        const csrfToken = '<?php echo htmlspecialchars($_SESSION['csrf_token']); ?>';

        function toggleDropdown(event, element) {
            event.preventDefault();
            const dropdownMenu = element.nextElementSibling;
            dropdownMenu.style.display = dropdownMenu.style.display === 'none' ? 'block' : 'none';
        }

        function filterNotifications(type) {
            const notifications = document.querySelectorAll('.notification');
            notifications.forEach(n => {
                n.style.display = type === 'unread' && !n.classList.contains('unread') ? 'none' : 'flex';
            });
            document.querySelectorAll('.notification-nav-buttons button').forEach(btn => btn.classList.remove('active'));
            event.target.classList.add('active');
        }

        function openNotificationModal() {
            document.getElementById('modal').style.display = 'flex';
        }

        function closeNotificationModal() {
            document.getElementById('modal').style.display = 'none';
        }

        document.getElementById('add-customer-form').addEventListener('submit', function(e) {
            let valid = true;
            const userName = document.getElementById('userName').value.trim();
            const firstName = document.getElementById('firstName').value.trim();
            const secondName = document.getElementById('secondName').value.trim();
            const email = document.getElementById('email').value.trim();
            const phoneNumber = document.getElementById('phoneNumber').value.trim();
            const password = document.getElementById('password').value;
            const emailRegex = /^[^\s@]+@[^\s@]+\.[^\s@]+$/;
            const phoneRegex = /^\+?[1-9]\d{1,14}$/;

            // Reset errors
            document.querySelectorAll('.input-group').forEach(group => group.classList.remove('invalid'));
            document.querySelectorAll('.error').forEach(error => error.style.display = 'none');

            if (!userName) {
                document.getElementById('userName-error').style.display = 'block';
                document.getElementById('userName').parentElement.classList.add('invalid');
                valid = false;
            }
            if (!firstName) {
                document.getElementById('firstName-error').style.display = 'block';
                document.getElementById('firstName').parentElement.classList.add('invalid');
                valid = false;
            }
            if (!secondName) {
                document.getElementById('secondName-error').style.display = 'block';
                document.getElementById('secondName').parentElement.classList.add('invalid');
                valid = false;
            }
            if (!email || !emailRegex.test(email)) {
                document.getElementById('email-error').style.display = 'block';
                document.getElementById('email').parentElement.classList.add('invalid');
                valid = false;
            }
            if (!phoneNumber || !phoneRegex.test(phoneNumber)) {
                document.getElementById('phoneNumber-error').style.display = 'block';
                document.getElementById('phoneNumber').parentElement.classList.add('invalid');
                valid = false;
            }
            if (!password || password.length < 8) {
                document.getElementById('password-error').style.display = 'block';
                document.getElementById('password').parentElement.classList.add('invalid');
                valid = false;
            }

            if (!valid) {
                e.preventDefault();
                window.showAlert('error', 'Form Validation', 'Please correct the errors in the form.');
            }
        });

        document.getElementById('userImage').addEventListener('change', function() {
            const file = this.files[0];
            if (file) {
                const allowedTypes = ['image/jpeg', 'image/png', 'image/gif'];
                if (!allowedTypes.includes(file.type)) {
                    window.showAlert('error', 'Image Upload', 'Only JPG, PNG, or GIF files are allowed.');
                    this.value = '';
                    return;
                }
                if (file.size > 2 * 1024 * 1024) {
                    window.showAlert('error', 'Image Upload', 'Image size must be less than 2MB.');
                    this.value = '';
                    return;
                }
                const reader = new FileReader();
                reader.onload = function(e) {
                    document.querySelector('.image-group span').textContent = file.name;
                };
                reader.readAsDataURL(file);
            }
        });
    </script>
</body>
</html>