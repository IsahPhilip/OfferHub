<?php
session_start();
require_once __DIR__ . '/../middleware/auth.php';
require_once __DIR__ . '/../functions/permissions.php';
require_once __DIR__ . '/../../functions/alert_helper.php';
require_once __DIR__ . '/../../config/config.php';
require_once __DIR__ . '/../../vendor/autoload.php';
require_once __DIR__ . '/../../functions/notification_helper.php';

use Dompdf\Dompdf;
use Dompdf\Options;
use PHPGangsta_GoogleAuthenticator as GoogleAuthenticator;

if (!isSuperAdmin() && !hasPermission('manage_site_settings') && !hasPermission('manage_billing') && 
    !hasPermission('manage_roles') && !hasPermission('manage_notifications') && 
    !hasPermission('manage_security_settings')) {
    setAlert('error', 'Permission Denied', 'You do not have permission to access settings.');
    header('Location: dashboard.php');
    exit;
}

// Fetch current admin profile
$adminQuery = "SELECT adminId, adminName, email, phoneNumber, adminImage, role, permissions, twoFactorEnabled FROM admin WHERE adminId = ?";
$stmt = mysqli_prepare($conn, $adminQuery);
mysqli_stmt_bind_param($stmt, 'i', $_SESSION['admin_id']);
mysqli_stmt_execute($stmt);
$admin = mysqli_stmt_get_result($stmt)->fetch_assoc();
mysqli_stmt_close($stmt);
$permissions = $admin['permissions'] ? json_decode($admin['permissions'], true) : [];

// Fetch user settings
$settingsQuery = "SELECT theme, language, currency, email_notifications, in_app_notifications, notification_frequency, muted_categories, social_media 
                  FROM admin_settings WHERE adminId = ?";
$stmt = mysqli_prepare($conn, $settingsQuery);
mysqli_stmt_bind_param($stmt, 'i', $_SESSION['admin_id']);
mysqli_stmt_execute($stmt);
$settings = mysqli_stmt_get_result($stmt)->fetch_assoc() ?: [
    'theme' => 'Light mode',
    'language' => 'en',
    'currency' => 'USD',
    'email_notifications' => true,
    'in_app_notifications' => true,
    'notification_frequency' => 'Instant',
    'muted_categories' => '[]',
    'social_media' => '{}'
];
mysqli_stmt_close($stmt);
$mutedCategories = json_decode($settings['muted_categories'], true);
$socialMedia = json_decode($settings['social_media'], true);

// Only fetch notifications if in-app notifications are enabled
$notifications = [];
$unreadCount = 0;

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

    $query = "SELECT id, type, title, message, is_read, createdAt, redirectURL, entityId
            FROM admin_notifications
            WHERE adminId = ?";

    if ($mutedPlaceholders) {
        $query .= " AND type NOT IN ($mutedPlaceholders)";
    }

    $query .= " ORDER BY createdAt DESC LIMIT 20";
    $stmt = mysqli_prepare($conn, $query);

    // Dynamic bind_param
    $bind_names = [];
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

// Fetch billing information (for superadmin and finance_manager)
$billing = null;
if (isSuperAdmin() || isFinanceManager()) {
    $billingQuery = "SELECT plan, paymentMethod, billingHistory, nextBillingDate FROM admin_billing WHERE adminId = ?";
    $stmt = mysqli_prepare($conn, $billingQuery);
    mysqli_stmt_bind_param($stmt, 'i', $_SESSION['admin_id']);
    mysqli_stmt_execute($stmt);
    $billing = mysqli_stmt_get_result($stmt)->fetch_assoc() ?: [
        'plan' => 'Free',
        'paymentMethod' => '{}',
        'billingHistory' => '[]',
        'nextBillingDate' => null
    ];
    mysqli_stmt_close($stmt);
    $paymentMethod = json_decode($billing['paymentMethod'], true);
    $billingHistory = json_decode($billing['billingHistory'], true);
}

// Handle form submissions
if ($_SERVER['REQUEST_METHOD'] === 'POST' && verifyCsrfToken($_POST['csrf_token'])) {
    try {
        if (isset($_POST['action'])) {
            switch ($_POST['action']) {
                case 'update_profile':
                    $adminName = filter_var($_POST['adminName'], FILTER_SANITIZE_STRING);
                    $email = filter_var($_POST['email'], FILTER_SANITIZE_EMAIL);
                    $phoneNumber = filter_var($_POST['phoneNumber'], FILTER_SANITIZE_STRING) ?: null;
                    if (!empty($_POST['linkedin']) && !filter_var($_POST['linkedin'], FILTER_VALIDATE_URL)) {
                        throw new Exception('Invalid LinkedIn URL.');
                    }
                    if (!empty($_POST['dribbble']) && !filter_var($_POST['dribbble'], FILTER_VALIDATE_URL)) {
                        throw new Exception('Invalid Dribbble URL.');
                    }
                    $socialMedia = json_encode([
                        'linkedin' => filter_var($_POST['linkedin'], FILTER_SANITIZE_URL) ?: '',
                        'dribbble' => filter_var($_POST['dribbble'], FILTER_SANITIZE_URL) ?: ''
                    ], JSON_FORCE_OBJECT);

                    // Validate inputs
                    if (empty($adminName) || strlen($adminName) > 50) {
                        throw new Exception('Name is required and must be 50 characters or less.');
                    }
                    if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
                        throw new Exception('Invalid email address.');
                    }
                    if ($phoneNumber && !preg_match('/^\+?[1-9]\d{1,14}$/', $phoneNumber)) {
                        throw new Exception('Invalid phone number format.');
                    }

                    // Check email uniqueness
                    $query = "SELECT adminId FROM admin WHERE email = ? AND adminId != ?";
                    $stmt = mysqli_prepare($conn, $query);
                    mysqli_stmt_bind_param($stmt, 'si', $email, $_SESSION['admin_id']);
                    mysqli_stmt_execute($stmt);
                    if (mysqli_stmt_get_result($stmt)->num_rows > 0) {
                        throw new Exception('Email is already registered.');
                    }
                    mysqli_stmt_close($stmt);

                    // Handle profile picture upload
                    $adminImage = $admin['adminImage'];
                    if (isset($_FILES['adminImage']) && $_FILES['adminImage']['error'] === UPLOAD_ERR_OK) {
                        $uploadDir = __DIR__ . '/../../admin/uploads/admins/'; // Adjusted to public directory
                        $relativePath = '/uploads/admins/'; // Path stored in DB, relative to web root
                        $fileName = uniqid() . '-' . basename($_FILES['adminImage']['name']);
                        $uploadPath = $uploadDir . $fileName;

                        // Ensure upload directory exists and is writable
                        if (!is_dir($uploadDir)) {
                            if (!mkdir($uploadDir, 0755, true)) {
                                throw new Exception('Failed to create upload directory.');
                            }
                        }
                        if (!is_writable($uploadDir)) {
                            throw new Exception('Upload directory is not writable.');
                        }

                        // Validate file type
                        $fileType = strtolower(pathinfo($uploadPath, PATHINFO_EXTENSION));
                        if (!in_array($fileType, ['jpg', 'jpeg', 'png', 'gif'])) {
                            throw new Exception('Only JPG, PNG, and GIF files are allowed.');
                        }

                        // Validate file size (5MB limit)
                        if ($_FILES['adminImage']['size'] > 5000000) {
                            throw new Exception('Image file is too large (max 5MB).');
                        }

                        // Move the uploaded file
                        if (!move_uploaded_file($_FILES['adminImage']['tmp_name'], $uploadPath)) {
                            throw new Exception('Failed to upload image. Check server permissions or upload settings.');
                        }

                        // Delete old image if not default
                        if ($adminImage && $adminImage !== '/assets/icons/default-admin.png') {
                            $oldImagePath = __DIR__ . '/../../admin' . $adminImage;
                            if (file_exists($oldImagePath)) {
                                unlink($oldImagePath);
                            }
                        }

                        $adminImage = $relativePath . $fileName;
                    }

                    // Update admin profile
                    $query = "UPDATE admin SET adminName = ?, email = ?, phoneNumber = ?, adminImage = ? WHERE adminId = ?";
                    $stmt = mysqli_prepare($conn, $query);
                    mysqli_stmt_bind_param($stmt, 'ssssi', $adminName, $email, $phoneNumber, $adminImage, $_SESSION['admin_id']);
                    mysqli_stmt_execute($stmt);
                    mysqli_stmt_close($stmt);

                    // Update social media in settings
                    $query = "INSERT INTO admin_settings (adminId, social_media) VALUES (?, ?) 
                              ON DUPLICATE KEY UPDATE social_media = ?";
                    $stmt = mysqli_prepare($conn, $query);
                    mysqli_stmt_bind_param($stmt, 'iss', $_SESSION['admin_id'], $socialMedia, $socialMedia);
                    mysqli_stmt_execute($stmt);
                    mysqli_stmt_close($stmt);

                    setAlert('success', 'Profile Updated', 'Your profile has been updated successfully.');
                    break;

                case 'mark_all_read':
                    $query = "UPDATE admin_notifications SET is_read = 1 WHERE adminId = ?";
                    $stmt = mysqli_prepare($conn, $query);
                    mysqli_stmt_bind_param($stmt, 'i', $_SESSION['admin_id']);
                    mysqli_stmt_execute($stmt);
                    mysqli_stmt_close($stmt);
                    setAlert('success', 'Notifications', 'All notifications marked as read.');
                    break;

                case 'mark_notification_read':
                    $notificationId = filter_var($_POST['notification_id'], FILTER_VALIDATE_INT);
                    if (!$notificationId) {
                        header('Content-Type: application/json');
                        echo json_encode(['success' => false, 'error' => 'Invalid notification ID']);
                        exit;
                    }

                    $query = "UPDATE admin_notifications SET is_read = 1 WHERE id = ? AND adminId = ?";
                    $stmt = mysqli_prepare($conn, $query);
                    mysqli_stmt_bind_param($stmt, 'ii', $notificationId, $_SESSION['admin_id']);
                    mysqli_stmt_execute($stmt);
                    $affectedRows = mysqli_stmt_affected_rows($stmt);
                    mysqli_stmt_close($stmt);

                    header('Content-Type: application/json');
                    echo json_encode(['success' => $affectedRows > 0]);
                    exit;
                    break;

                case 'update_settings':
                    $theme = in_array($_POST['theme'], ['Light mode', 'Dark mode']) ? $_POST['theme'] : 'Light mode';
                    $language = in_array($_POST['language'], ['en', 'es', 'fr', 'de']) ? $_POST['language'] : 'en';
                    $currency = in_array($_POST['currency'], ['USD', 'EUR', 'GBP', 'JPY']) ? $_POST['currency'] : 'USD';
                    $emailNotifications = isset($_POST['email_notifications']) ? 1 : 0;
                    $inAppNotifications = isset($_POST['in_app_notifications']) ? 1 : 0;
                    $notificationFrequency = in_array($_POST['notification_frequency'], ['Instant', 'Daily', 'Weekly']) 
                        ? $_POST['notification_frequency'] : 'Instant';
                    
                    // Fetch existing muted_categories to preserve them
                    $query = "SELECT muted_categories FROM admin_settings WHERE adminId = ?";
                    $stmt = mysqli_prepare($conn, $query);
                    mysqli_stmt_bind_param($stmt, 'i', $_SESSION['admin_id']);
                    mysqli_stmt_execute($stmt);
                    $result = mysqli_stmt_get_result($stmt);
                    $existingSettings = mysqli_fetch_assoc($result);
                    $mutedCategories = $existingSettings ? $existingSettings['muted_categories'] : '[]';
                    mysqli_stmt_close($stmt);

                    $query = "INSERT INTO admin_settings (adminId, theme, language, currency, email_notifications, in_app_notifications, 
                            notification_frequency, muted_categories) 
                            VALUES (?, ?, ?, ?, ?, ?, ?, ?) 
                            ON DUPLICATE KEY UPDATE 
                            theme = ?, language = ?, currency = ?, email_notifications = ?, 
                            in_app_notifications = ?, notification_frequency = ?, muted_categories = ?";
                    $stmt = mysqli_prepare($conn, $query);
                    mysqli_stmt_bind_param($stmt, 'isssiisssssiiss', 
                        $_SESSION['admin_id'], $theme, $language, $currency, $emailNotifications, $inAppNotifications, 
                        $notificationFrequency, $mutedCategories, 
                        $theme, $language, $currency, $emailNotifications, $inAppNotifications, 
                        $notificationFrequency, $mutedCategories);
                    mysqli_stmt_execute($stmt);
                    mysqli_stmt_close($stmt);
                    
                    setAlert('success', 'Settings Updated', 'Your notification settings have been updated.');
                    header('Location: settings.php#notifications');
                    exit;
                    break;

                case 'update_muted_categories':
                    $mutedCategories = isset($_POST['muted_categories']) ? $_POST['muted_categories'] : [];
                    $validCategories = ['Orders', 'Products', 'Customers', 'Reports', 'Promotions', 'Security'];
                    $mutedCategories = array_filter($mutedCategories, fn($cat) => in_array($cat, $validCategories));
                    $mutedCategoriesJson = json_encode($mutedCategories, JSON_FORCE_OBJECT);

                    $query = "INSERT INTO admin_settings (adminId, muted_categories) 
                            VALUES (?, ?) 
                            ON DUPLICATE KEY UPDATE muted_categories = ?";
                    $stmt = mysqli_prepare($conn, $query);
                    mysqli_stmt_bind_param($stmt, 'iss', $_SESSION['admin_id'], $mutedCategoriesJson, $mutedCategoriesJson);
                    mysqli_stmt_execute($stmt);
                    mysqli_stmt_close($stmt);

                    header('Content-Type: application/json');
                    echo json_encode(['success' => true, 'message' => 'Muted categories updated.']);
                    exit;
                    break;

                case 'change_password':
                    $currentPassword = $_POST['current_password'];
                    $newPassword = $_POST['new_password'];
                    $confirmPassword = $_POST['confirm_password'];

                    // Validate inputs
                    if (strlen($newPassword) < 8) {
                        throw new Exception('New password must be at least 8 characters.');
                    }
                    if ($newPassword !== $confirmPassword) {
                        throw new Exception('New password and confirmation do not match.');
                    }

                    // Verify current password
                    $query = "SELECT password FROM admin WHERE adminId = ?";
                    $stmt = mysqli_prepare($conn, $query);
                    mysqli_stmt_bind_param($stmt, 'i', $_SESSION['admin_id']);
                    mysqli_stmt_execute($stmt);
                    $result = mysqli_stmt_get_result($stmt);
                    $storedPassword = $result->fetch_assoc()['password'];
                    mysqli_stmt_close($stmt);
                    if (!password_verify($currentPassword, $storedPassword)) {
                        throw new Exception('Current password is incorrect.');
                    }

                    // Update password
                    $hashedPassword = password_hash($newPassword, PASSWORD_DEFAULT);
                    $query = "UPDATE admin SET password = ? WHERE adminId = ?";
                    $stmt = mysqli_prepare($conn, $query);
                    mysqli_stmt_bind_param($stmt, 'si', $hashedPassword, $_SESSION['admin_id']);
                    mysqli_stmt_execute($stmt);
                    mysqli_stmt_close($stmt);

                    setAlert('success', 'Password Changed', 'Your password has been updated successfully.');
                    break;

                case 'update_permissions':
                    if (!isSuperAdmin()) {
                        throw new Exception('Only superadmins can manage roles.');
                    }
                    $role = filter_var($_POST['role'], FILTER_SANITIZE_STRING);
                    $validRoles = ['superadmin', 'admin', 'editor', 'viewer', 'customer_support', 'marketing_manager', 'sales_manager', 'developer', 'finance_manager', 'content_creator'];
                    if (!in_array($role, $validRoles)) {
                        throw new Exception('Invalid role.');
                    }
                    $selectedPermissions = $_POST['permissions'] ?? [];

                    // Fetch all permission IDs
                    $permQuery = "SELECT permissionId, permissionName FROM permissions";
                    $permResult = mysqli_query($conn, $permQuery);
                    $permissionIds = [];
                    while ($row = mysqli_fetch_assoc($permResult)) {
                        $permissionIds[$row['permissionName']] = $row['permissionId'];
                    }

                    // Begin transaction
                    mysqli_begin_transaction($conn);

                    try {
                        // Delete existing permissions for the role
                        $deleteQuery = "DELETE FROM role_permissions WHERE role = ?";
                        $stmt = mysqli_prepare($conn, $deleteQuery);
                        mysqli_stmt_bind_param($stmt, 's', $role);
                        mysqli_stmt_execute($stmt);
                        mysqli_stmt_close($stmt);

                        // Insert selected permissions
                        if (!empty($selectedPermissions)) {
                            $insertQuery = "INSERT INTO role_permissions (role, permissionId) VALUES (?, ?)";
                            $stmt = mysqli_prepare($conn, $insertQuery);
                            foreach ($selectedPermissions as $perm) {
                                if (isset($permissionIds[$perm])) {
                                    mysqli_stmt_bind_param($stmt, 'si', $role, $permissionIds[$perm]);
                                    mysqli_stmt_execute($stmt);
                                }
                            }
                            mysqli_stmt_close($stmt);
                        }

                        mysqli_commit($conn);
                        setAlert('success', 'Permissions Updated', "Permissions for $role have been updated.");
                    } catch (Exception $e) {
                        mysqli_rollback($conn);
                        throw new Exception('Failed to update permissions: ' . $e->getMessage());
                    }
                    break;

                case 'update_billing':
                    if (!isSuperAdmin() && !isFinanceManager()) {
                        throw new Exception('Only superadmins and finance managers can manage billing.');
                    }
                    $plan = in_array($_POST['plan'], ['Free', 'Pro', 'Enterprise']) ? $_POST['plan'] : 'Free';
                    $paymentMethod = json_encode([
                        'card_number' => substr(filter_var($_POST['card_number'], FILTER_SANITIZE_STRING), -4),
                        'cardholder_name' => filter_var($_POST['cardholder_name'], FILTER_SANITIZE_STRING),
                        'expiration_date' => filter_var($_POST['expiration_date'], FILTER_SANITIZE_STRING)
                    ], JSON_FORCE_OBJECT);
                    $nextBillingDate = date('Y-m-d', strtotime('+1 month'));

                    $query = "INSERT INTO admin_billing (adminId, plan, paymentMethod, nextBillingDate) 
                              VALUES (?, ?, ?, ?) 
                              ON DUPLICATE KEY UPDATE 
                              plan = ?, paymentMethod = ?, nextBillingDate = ?";
                    $stmt = mysqli_prepare($conn, $query);
                    mysqli_stmt_bind_param($stmt, 'issssss', 
                        $_SESSION['admin_id'], $plan, $paymentMethod, $nextBillingDate, 
                        $plan, $paymentMethod, $nextBillingDate
                    );
                    mysqli_stmt_execute($stmt);
                    mysqli_stmt_close($stmt);

                    setAlert('success', 'Billing Updated', 'Your billing information has been updated.');
                    break;

                case 'logout_session':
                    $sessionToken = filter_var($_POST['sessionToken'], FILTER_SANITIZE_STRING);
                    $query = "DELETE FROM admin_sessions WHERE adminId = ? AND sessionToken = ?";
                    $stmt = mysqli_prepare($conn, $query);
                    mysqli_stmt_bind_param($stmt, 'is', $_SESSION['admin_id'], $sessionToken);
                    mysqli_stmt_execute($stmt);
                    mysqli_stmt_close($stmt);
                    setAlert('success', 'Session Terminated', 'The session has been logged out.');
                    break;

                case 'logout_all_sessions':
                    $query = "DELETE FROM admin_sessions WHERE adminId = ? AND sessionToken != ?";
                    $stmt = mysqli_prepare($conn, $query);
                    mysqli_stmt_bind_param($stmt, 'is', $_SESSION['admin_id'], session_id());
                    mysqli_stmt_execute($stmt);
                    mysqli_stmt_close($stmt);
                    setAlert('success', 'Sessions Terminated', 'All other sessions have been logged out.');
                    break;
                    
                case 'enable_2fa':
                    $ga = new GoogleAuthenticator();
                    $secret = $ga->createSecret();
                    $qrCodeUrl = $ga->getQRCodeGoogleUrl('OfferHub:' . $admin['adminName'], $secret);

                    // Save secret to database
                    $query = "UPDATE admin SET twoFactorSecret = ? WHERE adminId = ?";
                    $stmt = mysqli_prepare($conn, $query);
                    mysqli_stmt_bind_param($stmt, 'si', $secret, $_SESSION['admin_id']);
                    mysqli_stmt_execute($stmt);
                    mysqli_stmt_close($stmt);

                    // Store QR code URL in session for display
                    $_SESSION['2fa_qr'] = $qrCodeUrl;
                    setAlert('success', '2FA Setup', 'Scan the QR code with your authenticator app.');
                    header('Location: settings.php');
                    exit;
                    break;

                case 'verify_2fa':
                    $ga = new GoogleAuthenticator();
                    $code = filter_var($_POST['2fa_code'], FILTER_SANITIZE_STRING);
                    $query = "SELECT twoFactorSecret FROM admin WHERE adminId = ?";
                    $stmt = mysqli_prepare($conn, $query);
                    mysqli_stmt_bind_param($stmt, 'i', $_SESSION['admin_id']);
                    mysqli_stmt_execute($stmt);
                    $secret = mysqli_stmt_get_result($stmt)->fetch_assoc()['twoFactorSecret'];
                    mysqli_stmt_close($stmt);

                    if ($ga->verifyCode($secret, $code, 2)) {
                        $query = "UPDATE admin SET twoFactorEnabled = 1 WHERE adminId = ?";
                        $stmt = mysqli_prepare($conn, $query);
                        mysqli_stmt_bind_param($stmt, 'i', $_SESSION['admin_id']);
                        mysqli_stmt_execute($stmt);
                        mysqli_stmt_close($stmt);
                        setAlert('success', '2FA Enabled', 'Two-factor authentication has been enabled.');
                    } else {
                        throw new Exception('Invalid 2FA code.');
                    }
                    header('Location: settings.php');
                    exit;
                    break;
                    
                case 'download_invoice':
                    $invoiceId = filter_var($_POST['invoiceId'], FILTER_SANITIZE_STRING);
                    // Fetch invoice details
                    $query = "SELECT * FROM admin_billing WHERE adminId = ? AND JSON_EXTRACT(billingHistory, '$.*.invoiceId') = ?";
                    $stmt = mysqli_prepare($conn, $query);
                    mysqli_stmt_bind_param($stmt, 'is', $_SESSION['admin_id'], $invoiceId);
                    mysqli_stmt_execute($stmt);
                    $result = mysqli_stmt_get_result($stmt);
                    $invoice = mysqli_fetch_assoc($result);
                    mysqli_stmt_close($stmt);

                    if (!$invoice) {
                        throw new Exception('Invoice not found.');
                    }

                    // Generate PDF
                    $dompdf = new Dompdf();
                    $html = '
                    <h1>Invoice #' . htmlspecialchars($invoiceId) . '</h1>
                    <p>Date: ' . htmlspecialchars($invoice['billingHistory'][0]['date']) . '</p>
                    <p>Amount: ' . htmlspecialchars($invoice['billingHistory'][0]['amount']) . '</p>
                    <p>Status: ' . htmlspecialchars($invoice['billingHistory'][0]['status']) . '</p>
                    <p>Payment Method: ' . htmlspecialchars($invoice['billingHistory'][0]['paymentMethod']) . '</p>
                    ';
                    $dompdf->loadHtml($html);
                    $dompdf->setPaper('A4', 'portrait');
                    $dompdf->render();
                    $dompdf->stream("invoice_$invoiceId.pdf", ['Attachment' => true]);
                    exit;
                    break;
            }
        }
    } catch (Exception $e) {
        setAlert('error', 'Error', $e->getMessage());
    }
    header('Location: settings.php');
    exit;
}

$currentPage = 'settings.php';
?>

<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Settings - OfferHub Admin</title>
    <link rel="stylesheet" href="../../admin/assets/css/style.css">
    <link href="https://unpkg.com/boxicons@2.1.2/css/boxicons.min.css" rel="stylesheet">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.0.0/css/all.min.css">
    <script src="../../admin/assets/js/main.js"></script>
    <style>
        .permissions-list{
            max-height: 300px;
            overflow-y: auto;
            border: 1px solid #ddd;
            padding: 10px;
            background-color: #f9f9f9;
            scrollbar-width: thin;
            scrollbar-color: var(--orange) var(--w1);
        }
    </style>
</head>
<body>
    <?php include __DIR__ . '/../../functions/alert.php'; ?>
    <div class="wrapper">
        <!-- Sidebar -->
        <?php include __DIR__ . '/../components/sidebar.php' ?>

        <main class="main-content">
            <header>
                <h1>Settings</h1>
                <div class="header-tools">
                    <div class="searchbar-container">
                        <input type="search" placeholder="Search stock, order, etc.">
                        <i class='bx bx-search'></i>
                    </div>
                    <div class="header-action">
                        <a href="#" class="admin-message"><i class='bx bx-message-square-dots'></i></a>
                        <button class="admin-notification-btn" onclick="openNotificationModal()"><i class='bx bx-bell'></i></button>

                        <!-- Notification Modal -->
                        <?php if (!empty($settings['in_app_notifications'])): ?>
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
                                        <button>Unread(<?php echo $unreadCount; ?>)</button>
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
                                            <p class="list-title">No notifications</p>
                                        <?php else: ?>
                                            <?php foreach ($notifications as $note): ?>
                                                <div class="notification<?php echo !$note['is_read'] ? ' unread' : ''; ?>" 
                                                    onclick="handleNotificationClick(<?php echo $note['id']; ?>, '<?php echo htmlspecialchars($note['redirectURL'] ?? ''); ?>', '<?php echo htmlspecialchars($note['type']); ?>', '<?php echo htmlspecialchars($note['entityId'] ?? ''); ?>')"
                                                    style="cursor: pointer;">
                                                    <div class="notification-icon">
                                                        <?php
                                                        $icon = 'bx-bell';
                                                        if ($note['type'] === 'Orders') $icon = 'bx-cart';
                                                        elseif ($note['type'] === 'Products') $icon = 'bx-box';
                                                        elseif ($note['type'] === 'Customers') $icon = 'bx-user';
                                                        elseif ($note['type'] === 'Reports') $icon = 'bx-bar-chart';
                                                        elseif ($note['type'] === 'Promotions') $icon = 'bx-gift';
                                                        elseif ($note['type'] === 'Security') $icon = 'bx-shield';
                                                        ?>
                                                        <i class='bx <?php echo $icon; ?>'></i>
                                                    </div>
                                                    <div class="notification-text">
                                                        <h4 class="text"><?php echo htmlspecialchars($note['title']); ?></h4>
                                                        <p><?php echo htmlspecialchars($note['message']); ?></p>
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
                        <?php endif; ?>
                    </div>
                    <div class="user-profile" onclick="toggleUserMenu()">
                        <img src="<?php echo htmlspecialchars($admin['adminImage'] ? '/../..' . $admin['adminImage'] : '../assets/icons/default-admin.png'); ?>" alt="User">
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

            <div class="settings-container">
                <nav class="settings-nav">
                    <ul>
                        <?php if (isSuperAdmin() || hasPermission('manage_site_settings')): ?>
                            <li class="active" data-tab="general">General</li>
                        <?php endif; ?>
                        <?php if (isSuperAdmin() || hasPermission('manage_notifications')): ?>
                            <li data-tab="notifications">Notifications</li>
                        <?php endif; ?>
                        <?php if (isSuperAdmin() || hasPermission('manage_billing')): ?>
                            <li data-tab="billing">Billing plans</li>
                        <?php endif; ?>
                        <?php if (isSuperAdmin() || hasPermission('manage_security_settings')): ?>
                            <li data-tab="security">Login & security</li>
                        <?php endif; ?>
                        <?php if (isSuperAdmin() || hasPermission('manage_roles')): ?>
                            <li data-tab="roles">User roles</li>
                        <?php endif; ?>
                    </ul>
                </nav>

                <!-- General Tab -->
                <div class="settings-content" id="general">
                    <form action="settings.php" method="POST" enctype="multipart/form-data">
                        <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($_SESSION['csrf_token']); ?>">
                        <input type="hidden" name="action" value="update_profile">
                        <div class="profile-section">
                            <div class="profile-picture">
                                <img src="<?php echo htmlspecialchars($admin['adminImage'] ?: '/assets/icons/default-admin.png'); ?>" alt="Profile Picture">
                            </div>
                            <div class="profile-action">
                                <input type="file" id="adminImage" name="adminImage" accept="image/*" style="display: none;">
                                <button type="button" class="upload-btn" onclick="document.getElementById('adminImage').click()">
                                    <i class="bx bx-upload"></i> Upload
                                </button>
                                <button type="button" class="remove-btn" onclick="removeProfilePicture()"><i class="bx bx-trash"></i> Remove</button>
                            </div>
                        </div>
                        <div class="settings-item">
                            <div>
                                <label>Name</label>
                                <input type="text" name="adminName" value="<?php echo htmlspecialchars($admin['adminName']); ?>" required>
                            </div>
                        </div>
                        <div class="settings-item">
                            <div>
                                <label>Contacts</label>
                                <input type="text" name="phoneNumber" value="<?php echo htmlspecialchars($admin['phoneNumber'] ?: ''); ?>" placeholder="Phone number">
                                <input type="email" name="email" value="<?php echo htmlspecialchars($admin['email']); ?>" required>
                            </div>
                        </div>
                        <div class="settings-item">
                            <div>
                                <label>Social media</label>
                                <input type="url" name="linkedin" value="<?php echo htmlspecialchars($socialMedia['linkedin'] ?? ''); ?>" placeholder="LinkedIn URL">
                                <input type="url" name="dribbble" value="<?php echo htmlspecialchars($socialMedia['dribbble'] ?? ''); ?>" placeholder="Dribbble URL">
                            </div>
                        </div>
                        <div class="settings-item">
                            <div>
                                <label>Language & currency</label>
                                <select name="language">
                                    <option value="en" <?php echo $settings['language'] === 'en' ? 'selected' : ''; ?>>English</option>
                                    <option value="es" <?php echo $settings['language'] === 'es' ? 'selected' : ''; ?>>Spanish</option>
                                    <option value="fr" <?php echo $settings['language'] === 'fr' ? 'selected' : ''; ?>>French</option>
                                    <option value="de" <?php echo $settings['language'] === 'de' ? 'selected' : ''; ?>>German</option>
                                </select>
                                <select name="currency">
                                    <option value="USD" <?php echo $settings['currency'] === 'USD' ? 'selected' : ''; ?>>USD - US Dollar</option>
                                    <option value="EUR" <?php echo $settings['currency'] === 'EUR' ? 'selected' : ''; ?>>EUR - Euro</option>
                                    <option value="GBP" <?php echo $settings['currency'] === 'GBP' ? 'selected' : ''; ?>>GBP - British Pound</option>
                                    <option value="JPY" <?php echo $settings['currency'] === 'JPY' ? 'selected' : ''; ?>>JPY - Japanese Yen</option>
                                </select>
                            </div>
                        </div>
                        <div class="settings-item">
                            <div>
                                <label for="theme">Theme</label>
                                <select name="theme" id="theme-select">
                                    <option value="Light mode" <?php echo $settings['theme'] === 'Light mode' ? 'selected' : ''; ?>>Light mode</option>
                                    <option value="Dark mode" <?php echo $settings['theme'] === 'Dark mode' ? 'selected' : ''; ?>>Dark mode</option>
                                </select>
                            </div>
                        </div>
                        <div class="settings-item">
                            <div>
                                <label>Integration</label>
                                <p class="value">Google • <?php echo htmlspecialchars($admin['email']); ?></p>
                            </div>
                            <div class="integration">
                                <span class="status green">Connected</span>
                                <button type="button" class="more-btn" onclick="toggleIntegrationOptions()"><i class="bx bx-dots-horizontal-rounded"></i></button>
                            </div>
                            <div id="integration-options" class="dropdown-menu" style="display: none;">
                                <ul>
                                    <li onclick="disconnectIntegration()">Disconnect</li>
                                    <li onclick="reauthorizeIntegration()">Reauthorize</li>
                                    <li onclick="viewIntegrationDetails()">View Details</li>
                                </ul>
                            </div>
                        </div>
                        <button type="submit" class="save-settings">Save Changes</button>
                    </form>
                </div>

                <!-- Notifications Tab -->
                <div class="settings-content" id="notifications" style="display: none;">
                    <form action="settings.php" method="POST">
                        <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($_SESSION['csrf_token']); ?>">
                        <input type="hidden" name="action" value="update_settings">
                        <input type="hidden" name="theme" value="<?php echo htmlspecialchars($settings['theme'] ?? 'Light mode'); ?>">
                        <input type="hidden" name="language" value="<?php echo htmlspecialchars($settings['language'] ?? 'en'); ?>">
                        <input type="hidden" name="currency" value="<?php echo htmlspecialchars($settings['currency'] ?? 'USD'); ?>">
                        
                        <div class="settings-item">
                            <div>
                                <label for="email_notifications">Email notifications</label>
                                <p>Receive updates via email</p>
                            </div>
                            <input type="checkbox" name="email_notifications" id="email_notifications" value="1"
                                   <?php echo $settings['email_notifications'] ? 'checked' : ''; ?>>
                        </div>
                        <div class="settings-item">
                            <div>
                                <label for="in_app_notifications">In-app notifications</label>
                                <p>Receive in-app alerts</p>
                            </div>
                            <input type="checkbox" name="in_app_notifications" id="in_app_notifications" value="1"
                                   <?php echo $settings['in_app_notifications'] ? 'checked' : ''; ?>>
                        </div>
                        <div class="settings-item">
                            <div>
                                <label for="notification_frequency">Notification frequency</label>
                                <p>Choose how often you want to receive notifications</p>
                            </div>
                            <select id="notification_frequency" name="notification_frequency">
                                <option value="Instant" <?php echo $settings['notification_frequency'] === 'Instant' ? 'selected' : ''; ?>>Instant</option>
                                <option value="Daily" <?php echo $settings['notification_frequency'] === 'Daily' ? 'selected' : ''; ?>>Daily</option>
                                <option value="Weekly" <?php echo $settings['notification_frequency'] === 'Weekly' ? 'selected' : ''; ?>>Weekly</option>
                            </select>
                        </div>
                        <div class="settings-item">
                            <div>
                                <label>Muted notifications</label>
                                <p><?php echo empty($mutedCategories) ? 'No muted categories' : implode(', ', $mutedCategories); ?></p>
                            </div>
                            <button type="button" class="edit-btn" onclick="openMutedNotificationsModal()">Edit</button>
                        </div>
                        <button type="submit" class="save-settings">Save Changes</button>
                    </form>
                    
                    <!-- Muted Notifications Modal -->
                    <div id="muted-notifications-modal" class="modal" style="display: none;">
                        <div class="modal-content">
                            <div class="modal-header">
                                <h4>Muted Notifications</h4>
                                <button class="close-modal" onclick="closeMutedNotificationsModal()">×</button>
                            </div>
                            <form id="muted-notifications-form">
                                <div class="modal-body">
                                    <p>Select the categories you want to mute:</p>
                                    <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($_SESSION['csrf_token']); ?>">
                                    <input type="hidden" name="action" value="update_muted_categories">
                                    <?php
                                    $notificationCategories = ['Orders', 'Products', 'Customers', 'Reports', 'Promotions', 'Security'];
                                    $mutedCategories = json_decode($settings['muted_categories'] ?? '[]', true);
                                    foreach ($notificationCategories as $category):
                                    ?>
                                        <div class="checkbox-item">
                                            <input type="checkbox" id="mute-<?php echo strtolower($category); ?>" 
                                                name="muted_categories[]" value="<?php echo $category; ?>" 
                                                <?php echo in_array($category, $mutedCategories) ? 'checked' : ''; ?>>
                                            <label for="mute-<?php echo strtolower($category); ?>"><?php echo $category; ?></label>
                                        </div>
                                    <?php endforeach; ?>
                                </div>
                                <div class="modal-footer">
                                    <button type="submit">Save</button>
                                    <button onclick="closeMutedNotificationsModal()">Cancel</button>
                                </div>
                            </form>
                        </div>
                    </div>
                </div>

                <!-- Billing Tab -->
                <?php if (isSuperAdmin() || isFinanceManager()): ?>
                <div class="settings-content" id="billing" style="display: none;">
                    <form action="settings.php" method="POST">
                        <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($_SESSION['csrf_token']); ?>">
                        <input type="hidden" name="action" value="update_billing">
                        <div class="settings-item">
                            <div>
                                <label>Current plan</label>
                                <p><?php echo htmlspecialchars($billing['plan']); ?> - 
                                   <?php echo $billing['plan'] === 'Free' ? '$0/month' : ($billing['plan'] === 'Pro' ? '$29/month' : '$99/month'); ?></p>
                            </div>
                            <select name="plan">
                                <option value="Free" <?php echo $billing['plan'] === 'Free' ? 'selected' : ''; ?>>Free</option>
                                <option value="Pro" <?php echo $billing['plan'] === 'Pro' ? 'selected' : ''; ?>>Pro</option>
                                <option value="Enterprise" <?php echo $billing['plan'] === 'Enterprise' ? 'selected' : ''; ?>>Enterprise</option>
                            </select>
                        </div>
                        <div class="settings-item">
                            <div>
                                <label>Payment method</label>
                                <input type="text" name="card_number" placeholder="Card number" value="<?php echo htmlspecialchars($paymentMethod['card_number'] ?? ''); ?>">
                                <input type="text" name="expiration_date" placeholder="MM/YY" value="<?php echo htmlspecialchars($paymentMethod['expiration_date'] ?? ''); ?>">
                                <input type="text" name="cardholder_name" placeholder="Cardholder name" value="<?php echo htmlspecialchars($paymentMethod['cardholder_name'] ?? ''); ?>">
                            </div>
                        </div>
                        <div class="settings-item">
                            <div>
                                <label>Billing history</label>
                                <?php if (!empty($billingHistory)): ?>
                                    <p>Last invoice: <?php echo htmlspecialchars($billingHistory[0]['date'] ?? 'N/A'); ?></p>
                                <?php else: ?>
                                    <p>No billing history</p>
                                <?php endif; ?>
                            </div>
                            <button type="button" class="edit-btn" onclick="openBillingHistoryModal()">View history</button>
                        </div>
                        <div class="settings-item">
                            <div>
                                <label>Next billing date</label>
                                <p><?php echo htmlspecialchars($billing['nextBillingDate'] ?: 'N/A'); ?></p>
                            </div>
                        </div>
                        <button type="submit" class="save-settings">Save Changes</button>
                    </form>
                    <div id="billing-history-modal" class="modal" style="display: none;">
                        <div class="modal-content">
                            <div class="modal-header">
                                <h4>Billing History</h4>
                                <button class="close-modal" onclick="closeBillingHistoryModal()">×</button>
                            </div>
                            <div class="modal-body">
                                <table>
                                    <thead>
                                        <tr>
                                            <th>Date</th>
                                            <th>Invoice #</th>
                                            <th>Amount</th>
                                            <th>Payment Method</th>
                                            <th>Status</th>
                                            <th>Action</th>
                                        </tr>
                                    </thead>
                                    <tbody>
                                        <?php foreach ($billingHistory as $invoice): ?>
                                            <tr>
                                                <td><?php echo htmlspecialchars($invoice['date'] ?? 'N/A'); ?></td>
                                                <td><?php echo htmlspecialchars($invoice['invoiceId'] ?? 'N/A'); ?></td>
                                                <td><?php echo htmlspecialchars($invoice['amount'] ?? 'N/A'); ?></td>
                                                <td><?php echo htmlspecialchars($invoice['paymentMethod'] ?? 'N/A'); ?></td>
                                                <td><span class="status green"><?php echo htmlspecialchars($invoice['status'] ?? 'N/A'); ?></span></td>
                                                <td><button onclick="downloadInvoice('<?php echo htmlspecialchars($invoice['invoiceId'] ?? ''); ?>')">Download</button></td>
                                            </tr>
                                        <?php endforeach; ?>
                                    </tbody>
                                </table>
                            </div>
                            <div class="modal-footer">
                                <button onclick="closeBillingHistoryModal()">Close</button>
                            </div>
                        </div>
                    </div>
                </div>
                <?php endif; ?>

                <!-- Security Tab -->
                <div class="settings-content" id="security" style="display: none;">
                    <form action="settings.php" method="POST">
                        <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($_SESSION['csrf_token']); ?>">
                        <input type="hidden" name="action" value="change_password">
                        <div class="settings-item">
                            <div>
                                <label>Password</label>
                                <input type="password" name="current_password" placeholder="Current password" required>
                                <input type="password" name="new_password" placeholder="New password" required>
                                <input type="password" name="confirm_password" placeholder="Confirm new password" required>
                            </div>
                            <button type="submit" class="edit-btn">Change Password</button>
                        </div>
                    </form>
                    <div class="settings-item">
                        <div>
                            <label>Two-factor authentication</label>
                            <?php if ($admin['twoFactorEnabled']): ?>
                                <p>Enabled</p>
                            <?php else: ?>
                                <p>Not enabled</p>
                        </div>
                        <button type="button" class="edit-btn" onclick="open2FAModal()">Enable 2FA</button>
                        <?php endif; ?>
                    </div>
                    <div id="twofa-modal" class="modal" style="display:none;">
                        <div class="modal-content">
                            <div class="modal-header">
                                <h4>Enable Two-Factor Authentication</h4>
                                <button class="close-modal" onclick="close2FAModal()">×</button>
                            </div>
                            <div class="modal-body">
                                <?php if (isset($_SESSION['2fa_qr'])): ?>
                                    <p>Scan this QR code with your authenticator app and enter the code below:</p>
                                    <img src="<?php echo htmlspecialchars($_SESSION['2fa_qr']); ?>" alt="2FA QR Code">
                                    <form action="settings.php" method="POST">
                                        <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($_SESSION['csrf_token']); ?>">
                                        <input type="hidden" name="action" value="verify_2fa">
                                        <input type="text" name="2fa_code" placeholder="Enter 2FA code" required>
                                        <button type="submit">Verify</button>
                                    </form>
                                <?php else: ?>
                                    <form id="enable-2fa-form" action="settings.php" method="POST">
                                        <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($_SESSION['csrf_token']); ?>">
                                        <input type="hidden" name="action" value="enable_2fa">
                                        <button type="submit">Generate QR Code</button>
                                    </form>
                                <?php endif; ?>
                            </div>
                            <div class="modal-footer">
                                
                                <button>Cancel</button>
                            </div>
                        </div>
                    </div>
                    <div class="settings-item">
                        <div>
                            <label>Active sessions</label>
                            <?php
                                $sessionsQuery = "SELECT sessionId, sessionToken, device, location, ipAddress, lastActivity 
                                                FROM admin_sessions 
                                                WHERE adminId = ? 
                                                ORDER BY lastActivity DESC";
                                $stmt = mysqli_prepare($conn, $sessionsQuery);
                                mysqli_stmt_bind_param($stmt, 'i', $_SESSION['admin_id']);
                                mysqli_stmt_execute($stmt);
                                $sessions = mysqli_stmt_get_result($stmt)->fetch_all(MYSQLI_ASSOC);
                                mysqli_stmt_close($stmt);

                                // Ensure at least one session is displayed
                                $currentSession = !empty($sessions) ? $sessions[0] : [];
                            ?>
                            <p>Current session: <?php echo htmlspecialchars($currentSession['device'] ?? 'Unknown Device'); ?>, <?php echo htmlspecialchars($currentSession['location'] ?? 'Unknown Location'); ?></p>
                            <p>Last login: <?php echo htmlspecialchars($currentSession['lastActivity'] ?? 'N/A'); ?></p>
                        </div>
                        <button class="edit-btn" onclick="openActiveSessionsModal()">View all</button>
                    </div>
                    <div id="active-sessions-modal" class="modal" style="display: none;">
                        <div class="modal-content">
                            <div class="modal-header">
                                <h4>Active Sessions</h4>
                                <button class="close-modal" onclick="closeActiveSessionsModal()">×</button>
                            </div>
                            <div class="modal-body">
                                <table>
                                    <thead>
                                        <tr>
                                            <th>Device</th>
                                            <th>Location</th>
                                            <th>Last Activity</th>
                                            <th>IP Address</th>
                                            <th>Action</th>
                                        </tr>
                                    </thead>
                                    <tbody>
                                        <?php if (empty($sessions)): ?>
                                            <tr>
                                                <td colspan="5">No active sessions found.</td>
                                            </tr>
                                        <?php else: ?>
                                            <?php foreach ($sessions as $session): ?>
                                                <tr>
                                                    <td><?php echo htmlspecialchars($session['device'] ?? 'Unknown Device'); ?></td>
                                                    <td><?php echo htmlspecialchars($session['location'] ?? 'Unknown Location'); ?></td>
                                                    <td><?php echo htmlspecialchars($session['lastActivity'] ? date('Y-m-d H:i:s', strtotime($session['lastActivity'])) : 'N/A'); ?></td>
                                                    <td><?php echo htmlspecialchars($session['ipAddress'] ?? 'N/A'); ?></td>
                                                    <td>
                                                        <?php if ($session['sessionToken'] !== $_SESSION['current_session_token']): ?>
                                                            <form action="settings.php" method="POST" style="display: inline;">
                                                                <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($_SESSION['csrf_token']); ?>">
                                                                <input type="hidden" name="action" value="logout_session">
                                                                <input type="hidden" name="sessionToken" value="<?php echo htmlspecialchars($session['sessionToken']); ?>">
                                                                <button type="submit" class="logout-btn">Log Out</button>
                                                            </form>
                                                        <?php else: ?>
                                                            <span class="current-session">Current Session</span>
                                                        <?php endif; ?>
                                                    </td>
                                                </tr>
                                            <?php endforeach; ?>
                                        <?php endif; ?>
                                    </tbody>
                                </table>
                            </div>
                            <div class="modal-footer">
                                <form action="settings.php" method="POST">
                                    <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($_SESSION['csrf_token']); ?>">
                                    <input type="hidden" name="action" value="logout_all_sessions">
                                    <button type="submit">Log Out of All Sessions</button>
                                </form>
                                <button onclick="closeActiveSessionsModal()">Close</button>
                            </div>
                        </div>
                    </div>
                </div>

                <!-- User Roles Tab -->
                <?php if (isSuperAdmin()): ?>
                <div class="settings-content" id="roles" style="display: none;">
                    <?php
                    $roles = ['superadmin', 'admin', 'editor', 'viewer', 'customer_support', 'marketing_manager', 'sales_manager', 'developer', 'finance_manager', 'content_creator'];
                    foreach ($roles as $role):
                        $rolePermissions = [];
                        $query = "
                            SELECT p.permissionName
                            FROM role_permissions rp
                            JOIN permissions p ON rp.permissionId = p.permissionId
                            WHERE rp.role = ?
                        ";
                        $stmt = mysqli_prepare($conn, $query);
                        mysqli_stmt_bind_param($stmt, 's', $role);
                        mysqli_stmt_execute($stmt);
                        $result = mysqli_stmt_get_result($stmt);
                        while ($row = $result->fetch_assoc()) {
                            $rolePermissions[] = $row['permissionName'];
                        }
                        mysqli_stmt_close($stmt);
                    ?>
                        <div class="settings-item">
                            <div>
                                <label><?php echo htmlspecialchars(ucfirst(str_replace('_', ' ', $role))); ?> role</label>
                                <p><?php echo htmlspecialchars(!empty($rolePermissions) ? count($rolePermissions) . ' permissions' : 'No permissions set'); ?></p>
                            </div>
                            <button class="edit-btn" onclick="openEditPermissionsModal('<?php echo htmlspecialchars($role); ?>')">Edit permissions</button>
                        </div>
                    <?php endforeach; ?>
                    <div id="edit-permissions-modal" class="modal" style="display: none;">
                        <div class="modal-content">
                            <div class="modal-header">
                                <h4>Edit Permissions</h4>
                                <button class="close-modal" onclick="closeEditPermissionsModal()">×</button>
                            </div>
                            <form class="permissions-form" action="settings.php" method="POST">
                                <div class="modal-body">
                                    <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($_SESSION['csrf_token']); ?>">
                                    <input type="hidden" name="action" value="update_permissions">
                                    <input type="hidden" name="role" id="role-name">
                                    <p><strong>Role:</strong> <span id="role-display"></span></p>
                                    <div class="permissions-list">
                                        <?php
                                        $permissionsQuery = "SELECT permissionName, description FROM permissions";
                                        $permissionsResult = mysqli_query($conn, $permissionsQuery);
                                        while ($perm = mysqli_fetch_assoc($permissionsResult)):
                                        ?>
                                            <label>
                                                <input type="checkbox" name="permissions[]" value="<?php echo htmlspecialchars($perm['permissionName']); ?>">
                                                <?php echo htmlspecialchars(ucfirst(str_replace('_', ' ', $perm['permissionName']))); ?>
                                            </label>
                                        <?php endwhile; ?>
                                    </div>
                                    
                                </div>
                                <div class="modal-footer">
                                    <button type="submit">Save</button>
                                    <button type="button" onclick="closeEditPermissionsModal()">Cancel</button>
                                </div>
                            </form>
                        </div>
                    </div>
                </div>
                <?php endif; ?>
            </div>
        </main>
    </div>

    <script>
        // Tab navigation
        document.querySelectorAll('.settings-nav li').forEach(tab => {
            tab.addEventListener('click', () => {
                document.querySelectorAll('.settings-nav li').forEach(t => t.classList.remove('active'));
                tab.classList.add('active');
                document.querySelectorAll('.settings-content').forEach(content => content.style.display = 'none');
                document.getElementById(tab.getAttribute('data-tab')).style.display = 'block';
            });
        });

        // Edit Permissions Modal
        function openEditPermissionsModal(role) {
            const modal = document.getElementById('edit-permissions-modal');
            const roleNameInput = document.getElementById('role-name');
            const roleDisplay = document.getElementById('role-display');
            const permissionsForm = document.querySelector('.permissions-form');

            roleNameInput.value = role;
            roleDisplay.textContent = role.charAt(0).toUpperCase() + role.slice(1).replace('_', ' ');
            permissionsForm.querySelectorAll('input[type="checkbox"]').forEach(checkbox => checkbox.checked = false);

            // Fetch permissions via AJAX
            fetch(`../functions/get_permissions.php?role=${encodeURIComponent(role)}&csrf_token=${encodeURIComponent('<?php echo $_SESSION['csrf_token']; ?>')}`)
                .then(response => {
                    if (!response.ok) {
                        return response.text().then(text => {
                            throw new Error(`HTTP ${response.status}: ${text}`);
                        });
                    }
                    return response.json();
                })
                .then(data => {
                    if (data.error) {
                        throw new Error(data.error);
                    }
                    Object.keys(data).forEach(permission => {
                        const checkbox = permissionsForm.querySelector(`input[value="${permission}"]`);
                        if (checkbox) checkbox.checked = data[permission];
                    });
                    modal.style.display = 'flex';
                })
                .catch(error => {
                    console.error('Error fetching permissions:', error);
                    alert('Failed to load permissions: ' + error.message);
                });
        }

        function closeEditPermissionsModal() {
            document.getElementById('edit-permissions-modal').style.display = 'none';
        }

        // Active Sessions Modal
        function openActiveSessionsModal() {
            document.getElementById('active-sessions-modal').style.display = 'flex';
        }

        function closeActiveSessionsModal() {
            document.getElementById('active-sessions-modal').style.display = 'none';
        }

        // Notification Modal
        function openNotificationModal() {
            document.getElementById('modal').style.display = 'flex';
        }

        function closeNotificationModal() {
            document.getElementById('modal').style.display = 'none';
        }

        // Muted Notifications Modal
        function openMutedNotificationsModal() {
            document.getElementById('muted-notifications-modal').style.display = 'flex';
        }

        function closeMutedNotificationsModal() {
            document.getElementById('muted-notifications-modal').style.display = 'none';
        }

        // Billing History Modal
        function openBillingHistoryModal() {
            document.getElementById('billing-history-modal').style.display = 'flex';
        }

        function closeBillingHistoryModal() {
            document.getElementById('billing-history-modal').style.display = 'none';
        }

        function open2FAModal() {
            document.getElementById('twofa-modal').style.display = 'flex';
        }

        function close2FAModal() {
            document.getElementById('twofa-modal').style.display = 'none';
        }

        function downloadInvoice(invoiceId) {
            alert(`Downloading invoice: ${invoiceId}`);
        }

        // Theme handling
        document.getElementById('theme-select').addEventListener('change', (e) => {
            const theme = e.target.value;
            document.body.classList.remove('light-mode', 'dark-mode');
            document.body.classList.add(theme === 'Light mode' ? 'light-mode' : 'dark-mode');

            // Save theme via AJAX
            fetch('settings.php', {
                method: 'POST',
                headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
                body: `csrf_token=${encodeURIComponent('<?php echo $_SESSION['csrf_token']; ?>')}&action=update_settings&theme=${encodeURIComponent(theme)}`
            })
            .then(response => response.json())
            .then(data => {
                if (data.success) {
                    alert('Theme updated successfully.');
                } else {
                    alert('Failed to update theme.');
                }
            });
        });

        // Integration Options
        function toggleIntegrationOptions() {
            const dropdown = document.getElementById('integration-options');
            dropdown.style.display = dropdown.style.display === 'block' ? 'none' : 'block';
        }

        function disconnectIntegration() {
            if (confirm('Are you sure you want to disconnect this integration?')) {
                alert('Integration disconnected successfully.');
            }
        }

        function reauthorizeIntegration() {
            alert('Redirecting to reauthorize the integration.');
        }

        function viewIntegrationDetails() {
            alert('Displaying integration details.');
        }

        document.querySelectorAll('.settings-nav li').forEach(tab => {
            tab.addEventListener('click', () => {
                // Only proceed if the tab is visible (has a corresponding content section)
                const content = document.getElementById(tab.getAttribute('data-tab'));
                if (content) {
                    document.querySelectorAll('.settings-nav li').forEach(t => t.classList.remove('active'));
                    tab.classList.add('active');
                    document.querySelectorAll('.settings-content').forEach(c => c.style.display = 'none');
                    content.style.display = 'block';
                }
            });
        });

        //
        function downloadInvoice(invoiceId) {
            const form = document.createElement('form');
            form.method = 'POST';
            form.action = 'settings.php';
            form.innerHTML = `
                <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($_SESSION['csrf_token']); ?>">
                <input type="hidden" name="action" value="download_invoice">
                <input type="hidden" name="invoiceId" value="${invoiceId}">
            `;
            document.body.appendChild(form);
            form.submit();
            document.body.removeChild(form);
        }

        // 
        document.querySelectorAll('form').forEach(form => {
            form.addEventListener('submit', (e) => {
                let errors = [];
                if (form.querySelector('[name="action"]').value === 'update_profile') {
                    const adminName = form.querySelector('[name="adminName"]').value;
                    const email = form.querySelector('[name="email"]').value;
                    const phoneNumber = form.querySelector('[name="phoneNumber"]').value;
                    const linkedin = form.querySelector('[name="linkedin"]').value;
                    const dribbble = form.querySelector('[name="dribbble"]').value;

                    if (!adminName || adminName.length > 50) {
                        errors.push('Name is required and must be 50 characters or less.');
                    }
                    if (!/^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(email)) {
                        errors.push('Invalid email address.');
                    }
                    if (phoneNumber && !/^\+?[1-9]\d{1,14}$/.test(phoneNumber)) {
                        errors.push('Invalid phone number format.');
                    }
                    if (linkedin && !/^https?:\/\/(www\.)?linkedin\.com\/.+$/.test(linkedin)) {
                        errors.push('Invalid LinkedIn URL.');
                    }
                    if (dribbble && !/^https?:\/\/(www\.)?dribbble\.com\/.+$/.test(dribbble)) {
                        errors.push('Invalid Dribbble URL.');
                    }
                } else if (form.querySelector('[name="action"]').value === 'change_password') {
                    const newPassword = form.querySelector('[name="new_password"]').value;
                    const confirmPassword = form.querySelector('[name="confirm_password"]').value;

                    if (newPassword.length < 8) {
                        errors.push('New password must be at least 8 characters.');
                    }
                    if (newPassword !== confirmPassword) {
                        errors.push('New password and confirmation do not match.');
                    }
                }

                if (errors.length > 0) {
                    e.preventDefault();
                    alert('Please fix the following errors:\n- ' + errors.join('\n- '));
                }
            });
        });

        function handleNotificationClick(notificationId, redirectUrl, type, entityId) {
            // Map notification types to URLs
            const urlMap = {
                'Orders': entityId ? `orders.php?order_id=${entityId}` : 'orders.php',
                'Products': entityId ? `products.php?product_id=${entityId}` : 'products.php',
                'Customers': entityId ? `customers.php?customer_id=${entityId}` : 'customers.php',
                'Reports': 'reports.php',
                'Promotions': 'coupons.php',
                'Security': 'settings.php#security'
            };
            
            const targetUrl = redirectUrl || urlMap[type] || 'dashboard.php';

            // Mark notification as read via AJAX
            fetch('settings.php', {
                method: 'POST',
                headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
                body: `csrf_token=${encodeURIComponent('<?php echo $_SESSION['csrf_token']; ?>')}&action=mark_notification_read&notification_id=${notificationId}`
            })
            .then(response => response.json())
            .then(data => {
                if (data.success) {
                    const notification = document.querySelector(`.notification[onclick*="${notificationId}"]`);
                    if (notification && notification.classList.contains('unread')) {
                        notification.classList.remove('unread');
                        const unreadCountEl = document.querySelector('.notification-nav-buttons button:nth-child(2)');
                        const currentCount = parseInt(unreadCountEl.textContent.match(/\d+/)[0] || 0);
                        unreadCountEl.textContent = `Unread(${Math.max(currentCount - 1, 0)})`;
                    }
                    closeNotificationModal();
                    window.location.href = targetUrl;
                } else {
                    console.error('Failed to mark notification as read:', data.error);
                    alert('Error marking notification as read. Redirecting...');
                    window.location.href = targetUrl;
                }
            })
            .catch(error => {
                console.error('Error:', error);
                alert('An error occurred. Redirecting...');
                window.location.href = targetUrl;
            });
        }

        document.getElementById('notification-settings-form').addEventListener('submit', (e) => {
            const frequency = document.getElementById('notification-frequency').value;
            if (!['Instant', 'Daily', 'Weekly'].includes(frequency)) {
                e.preventDefault();
                alert('Invalid notification frequency selected.');
                return;
            }
            // Ensure at least one notification method is enabled
            const emailNotif = document.getElementById('email-notifications').checked;
            const inAppNotif = document.getElementById('in-app-notifications').checked;
            if (!emailNotif && !inAppNotif) {
                e.preventDefault();
                alert('At least one notification method (Email or In-app) must be enabled.');
            }
        });

        // AJAX for muted notifications
        document.getElementById('muted-notifications-form').addEventListener('submit', (e) => {
            e.preventDefault();
            const formData = new FormData(e.target);
            fetch('settings.php', {
                method: 'POST',
                body: formData
            })
            .then(response => response.json())
            .then(data => {
                if (data.success) {
                    alert(data.message);
                    closeMutedNotificationsModal();
                } else {
                    alert('Failed to update muted categories: ' + (data.error || 'Unknown error'));
                }
            })
            .catch(error => {
                console.error('Error:', error);
                alert('An error occurred while updating muted categories.');
            });
        });
    </script>
</body>
</html>