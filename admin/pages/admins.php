<?php
session_start();
require_once __DIR__ . '/../middleware/auth.php';
require_once __DIR__ . '/../functions/permissions.php';
require_once __DIR__ . '/../../functions/alert_helper.php';
require_once __DIR__ . '/../../config/config.php';
require_once __DIR__ . '/../../vendor/autoload.php';
require_once __DIR__ . '/../../functions/notification_helper.php';

use PHPMailer\PHPMailer\PHPMailer;
use PHPMailer\PHPMailer\Exception;

// Fetch current admin profile
$adminQuery = "SELECT adminId, adminName, email, phoneNumber, adminImage, role, permissions FROM admin WHERE adminId = ?";
$stmt = mysqli_prepare($conn, $adminQuery);
mysqli_stmt_bind_param($stmt, 'i', $_SESSION['admin_id']);
mysqli_stmt_execute($stmt);
$admin = mysqli_stmt_get_result($stmt)->fetch_assoc();
mysqli_stmt_close($stmt);

// Fetch metric card data
function fetchMetricData($conn) {
    $metrics = [];
    try {
        // Active Team Members (has active session or lastActive within 15 minutes)
        $query = "SELECT COUNT(*) as count 
                  FROM admin a 
                  WHERE (EXISTS(
                      SELECT 1 
                      FROM admin_sessions s 
                      WHERE s.adminId = a.adminId 
                      AND s.expires > NOW()
                  )
                  OR a.lastActive >= NOW() - INTERVAL 15 MINUTE)
                  AND a.status != 'Deactivated'";
        $result = mysqli_query($conn, $query);
        if (!$result) throw new Exception('Failed to fetch active members.');
        $metrics['active'] = mysqli_fetch_assoc($result)['count'] ?? 0;

        // Pending Invitations
        $query = "SELECT COUNT(*) as count FROM admin WHERE inviteToken IS NOT NULL AND inviteExpires > NOW()";
        $result = mysqli_query($conn, $query);
        if (!$result) throw new Exception('Failed to fetch pending invitations.');
        $metrics['pending'] = mysqli_fetch_assoc($result)['count'] ?? 0;

        // Roles Assigned
        $query = "SELECT COUNT(DISTINCT role) as count FROM admin";
        $result = mysqli_query($conn, $query);
        if (!$result) throw new Exception('Failed to fetch roles assigned.');
        $metrics['roles'] = mysqli_fetch_assoc($result)['count'] ?? 0;

        // Deactivated Members
        $query = "SELECT COUNT(*) as count FROM admin WHERE status = 'Deactivated'";
        $result = mysqli_query($conn, $query);
        if (!$result) throw new Exception('Failed to fetch deactivated members.');
        $metrics['deactivated'] = mysqli_fetch_assoc($result)['count'] ?? 0;
    } catch (Exception $e) {
        setAlert('error', 'Data Fetch Error', $e->getMessage());
    }
    return $metrics;
}

// Fetch team members with pagination
function fetchTeamMembers($conn, $page = 1, $perPage = 5) {
    $offset = ($page - 1) * $perPage;
    $members = [];
    $totalMembers = 0;

    try {
        // Count total members
        $countQuery = "SELECT COUNT(*) as total FROM admin";
        $countResult = mysqli_query($conn, $countQuery);
        if (!$countResult) throw new Exception('Failed to count members.');
        $totalMembers = mysqli_fetch_assoc($countResult)['total'] ?? 0;

        // Fetch members
        $query = "SELECT a.adminId, a.adminName, a.email, a.adminImage, a.role, a.status, a.createdAt, a.lastActive,
                         EXISTS(SELECT 1 FROM admin_sessions s WHERE s.adminId = a.adminId AND s.expires > NOW()) as hasActiveSession
                  FROM admin a
                  ORDER BY a.createdAt DESC 
                  LIMIT ? OFFSET ?";
        $stmt = mysqli_prepare($conn, $query);
        mysqli_stmt_bind_param($stmt, 'ii', $perPage, $offset);
        mysqli_stmt_execute($stmt);
        $result = mysqli_stmt_get_result($stmt);
        while ($row = mysqli_fetch_assoc($result)) {
            // Compute dynamic status
            if ($row['status'] === 'Deactivated' || $row['status'] === 'On standby') {
                // Preserve explicit statuses
                $row['computedStatus'] = $row['status'];
            } else {
                if ($row['hasActiveSession']) {
                    $row['computedStatus'] = 'Active';
                } elseif (!$row['lastActive']) {
                    $row['computedStatus'] = 'Offline';
                } else {
                    $lastActive = strtotime($row['lastActive']);
                    $now = time();
                    $minutesDiff = ($now - $lastActive) / 60;
                    if ($minutesDiff <= 15) {
                        $row['computedStatus'] = 'Active';
                    } elseif ($minutesDiff <= 1440) { // 24 hours
                        $row['computedStatus'] = 'Away';
                    } else {
                        $row['computedStatus'] = 'Offline';
                    }
                }
            }
            $row['status'] = $row['computedStatus']; // Use computed status for display
            $members[] = $row;
        }
        mysqli_stmt_close($stmt);
    } catch (Exception $e) {
        setAlert('error', 'Data Fetch Error', $e->getMessage());
    }

    return [
        'members' => $members,
        'total' => $totalMembers,
        'page' => $page,
        'perPage' => $perPage,
        'totalPages' => ceil($totalMembers / $perPage)
    ];
}

// Fetch available roles (from ENUM)
function fetchRoles() {
    return [
        'superadmin', 'admin', 'editor', 'viewer', 'customer_support',
        'marketing_manager', 'sales_manager', 'developer', 'finance_manager', 'content_creator'
    ];
}

// Send invite email
function sendInviteEmail($email, $role, $inviteToken, $baseUrl) {
    $mailer = new PHPMailer(true);
    try {
        $mailer->isSMTP();
        $mailer->Host = 'smtp.gmail.com'; // Replace with your SMTP host
        $mailer->SMTPAuth = true;
        $mailer->Username = 'your-email@gmail.com'; // Replace with your SMTP username
        $mailer->Password = 'your-app-password'; // Replace with your SMTP password
        $mailer->SMTPSecure = PHPMailer::ENCRYPTION_STARTTLS;
        $mailer->Port = 587;

        $mailer->setFrom('no-reply@offerhub.com', 'OfferHub Admin');
        $mailer->addAddress($email);

        $inviteLink = "$baseUrl/accept-invite.php?token=$inviteToken";
        $mailer->isHTML(true);
        $mailer->Subject = 'OfferHub Admin Invitation';
        $mailer->Body = "
            <h2>Welcome to OfferHub Admin!</h2>
            <p>You have been invited to join the OfferHub admin panel as a <strong>" . ucfirst(str_replace('_', ' ', $role)) . "</strong>.</p>
            <p>Please click the link below to accept your invitation and set up your account:</p>
            <p><a href='$inviteLink'>Accept Invitation</a></p>
            <p>This link will expire in 7 days.</p>
            <p>Best regards,<br>OfferHub Team</p>
        ";

        $mailer->send();
        return true;
    } catch (Exception $e) {
        setAlert('error', 'Email Error', "Failed to send invitation: {$mailer->ErrorInfo}");
        return false;
    }
}

// Handle invite submission
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'invite' && verifyCsrfToken()) {
    $email = filter_var($_POST['email'], FILTER_SANITIZE_EMAIL);
    $role = $_POST['role'];

    if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
        setAlert('error', 'Invalid Email', 'Please enter a valid email address.');
    } elseif (!in_array($role, fetchRoles())) {
        setAlert('error', 'Invalid Role', 'Selected role is not valid.');
    } else {
        try {
            $query = "SELECT adminId FROM admin WHERE email = ?";
            $stmt = mysqli_prepare($conn, $query);
            mysqli_stmt_bind_param($stmt, 's', $email);
            mysqli_stmt_execute($stmt);
            $result = mysqli_stmt_get_result($stmt);
            if ($result->num_rows > 0) {
                setAlert('error', 'Email Exists', 'This email is already registered.');
                mysqli_stmt_close($stmt);
            } else {
                mysqli_stmt_close($stmt);
                $inviteToken = bin2hex(random_bytes(16));
                $inviteExpires = date('Y-m-d H:i:s', strtotime('+7 days'));

                $query = "INSERT INTO admin (email, role, status, inviteToken, inviteExpires, createdAt) 
                          VALUES (?, ?, 'Offline', ?, ?, NOW())";
                $stmt = mysqli_prepare($conn, $query);
                mysqli_stmt_bind_param($stmt, 'ssss', $email, $role, $inviteToken, $inviteExpires);
                if (!mysqli_stmt_execute($stmt)) {
                    throw new Exception('Failed to send invite: ' . mysqli_error($conn));
                }
                $adminId = mysqli_insert_id($conn);
                mysqli_stmt_close($stmt);

                $baseUrl = (isset($_SERVER['HTTPS']) && $_SERVER['HTTPS'] === 'on' ? "https" : "http") . "://$_SERVER[HTTP_HOST]";
                if (sendInviteEmail($email, $role, $inviteToken, $baseUrl)) {
                    setAlert('success', 'Invite Sent', "Invitation sent to $email as $role.");
                    sendAdminNotification($conn, $adminId, 'invite', 'Invitation Sent', "You have been invited to join OfferHub as a $role.");
                }
            }
        } catch (Exception $e) {
            setAlert('error', 'Invite Error', $e->getMessage());
        }
    }
    header('Location: admins.php?page=' . ($_GET['page'] ?? 1));
    exit;
}

// Handle bulk actions
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['bulk_action']) && isset($_POST['admin_ids']) && verifyCsrfToken()) {
    $action = $_POST['bulk_action'];
    $adminIds = array_map('intval', $_POST['admin_ids']);
    
    if (in_array($_SESSION['admin_id'], $adminIds) && in_array($action, ['delete', 'deactivate', 'change-role'])) {
        setAlert('error', 'Invalid Action', 'You cannot modify your own account.');
    } elseif (empty($adminIds)) {
        setAlert('warning', 'No Members Selected', 'Please select at least one team member.');
    } else {
        try {
            $ids = implode(',', $adminIds);
            switch ($action) {
                case 'delete':
                    requirePermission('manage_users');
                    $query = "DELETE FROM admin WHERE adminId IN ($ids)";
                    if (!mysqli_query($conn, $query)) throw new Exception('Failed to delete members: ' . mysqli_error($conn));
                    setAlert('success', 'Members Deleted', 'Selected members have been deleted.');
                    foreach ($adminIds as $adminId) {
                        sendAdminNotification($conn, $adminId, 'account', 'Account Deleted', 'Your account has been deleted.');
                    }
                    break;
                case 'change-role':
                    requirePermission('manage_roles');
                    $newRole = $_POST['new_role'] ?? '';
                    if (!in_array($newRole, fetchRoles())) throw new Exception('Invalid role selected.');
                    $query = "UPDATE admin SET role = ? WHERE adminId IN ($ids)";
                    $stmt = mysqli_prepare($conn, $query);
                    mysqli_stmt_bind_param($stmt, 's', $newRole);
                    if (!mysqli_stmt_execute($stmt)) throw new Exception('Failed to update roles: ' . mysqli_error($conn));
                    mysqli_stmt_close($stmt);
                    setAlert('success', 'Roles Updated', "Selected members' roles updated to $newRole.");
                    foreach ($adminIds as $adminId) {
                        sendAdminNotification($conn, $adminId, 'role', 'Role Updated', "Your role has been updated to $newRole.");
                    }
                    break;
                case 'resend-invite':
                    requirePermission('manage_users');
                    $query = "SELECT adminId, email, role, inviteToken FROM admin WHERE adminId IN ($ids) AND inviteToken IS NOT NULL";
                    $result = mysqli_query($conn, $query);
                    $baseUrl = (isset($_SERVER['HTTPS']) && $_SERVER['HTTPS'] === 'on' ? "https" : "http") . "://$_SERVER[HTTP_HOST]";
                    while ($row = mysqli_fetch_assoc($result)) {
                        if (sendInviteEmail($row['email'], $row['role'], $row['inviteToken'], $baseUrl)) {
                            setAlert('success', 'Invite Resent', "Invitation resent to {$row['email']}.");
                            sendAdminNotification($conn, $row['adminId'], 'invite', 'Invitation Resent', "A new invitation has been sent to {$row['email']}.");
                        }
                    }
                    break;
                case 'reactivate':
                    requirePermission('manage_users');
                    $query = "UPDATE admin SET status = 'Active', lastActive = NOW() WHERE adminId IN ($ids)";
                    if (!mysqli_query($conn, $query)) throw new Exception('Failed to reactivate members: ' . mysqli_error($conn));
                    setAlert('success', 'Members Reactivated', 'Selected members have been reactivated.');
                    foreach ($adminIds as $adminId) {
                        sendAdminNotification($conn, $adminId, 'account', 'Account Reactivated', 'Your account has been reactivated.');
                    }
                    break;
                case 'deactivate':
                    requirePermission('manage_users');
                    $query = "UPDATE admin SET status = 'Deactivated' WHERE adminId IN ($ids)";
                    if (!mysqli_query($conn, $query)) throw new Exception('Failed to deactivate members: ' . mysqli_error($conn));
                    setAlert('success', 'Members Deactivated', 'Selected members have been deactivated.');
                    foreach ($adminIds as $adminId) {
                        sendAdminNotification($conn, $adminId, 'account', 'Account Deactivated', 'Your account has been deactivated.');
                    }
                    break;
            }
            $logQuery = "INSERT INTO audit_logs (adminId, action, resource, ip, createdAt) VALUES (?, ?, ?, ?, NOW())";
            $stmt = mysqli_prepare($conn, $logQuery);
            $ip = $_SERVER['REMOTE_ADDR'];
            $resource = 'bulk_' . $action . '_admins';
            mysqli_stmt_bind_param($stmt, 'isss', $_SESSION['admin_id'], $action, $resource, $ip);
            mysqli_stmt_execute($stmt);
            mysqli_stmt_close($stmt);
        } catch (Exception $e) {
            setAlert('error', 'Bulk Action Error', $e->getMessage());
        }
    }
    header('Location: admins.php?page=' . ($_GET['page'] ?? 1));
    exit;
}

// Handle single member deletion
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'delete' && verifyCsrfToken()) {
    $adminId = intval($_POST['admin_id']);
    requirePermission('manage_users');
    if ($adminId === $_SESSION['admin_id']) {
        setAlert('error', 'Invalid Action', 'You cannot delete yourself.');
    } else {
        try {
            // Start transaction
            mysqli_begin_transaction($conn);

            // Delete related admin_sessions
            $sessionQuery = "DELETE FROM admin_sessions WHERE adminId = ?";
            $sessionStmt = mysqli_prepare($conn, $sessionQuery);
            mysqli_stmt_bind_param($sessionStmt, 'i', $adminId);
            if (!mysqli_stmt_execute($sessionStmt)) {
                throw new Exception('Failed to delete admin sessions: ' . mysqli_error($conn));
            }
            mysqli_stmt_close($sessionStmt);

            // Delete admin
            $query = "DELETE FROM admin WHERE adminId = ?";
            $stmt = mysqli_prepare($conn, $query);
            mysqli_stmt_bind_param($stmt, 'i', $adminId);
            if (!mysqli_stmt_execute($stmt)) {
                throw new Exception('Failed to delete member: ' . mysqli_error($conn));
            }
            mysqli_stmt_close($stmt);

            // Log audit
            $logQuery = "INSERT INTO audit_logs (adminId, action, resource, ip, createdAt) VALUES (?, 'delete_admin', ?, ?, NOW())";
            $logStmt = mysqli_prepare($conn, $logQuery);
            $ip = $_SERVER['REMOTE_ADDR'];
            $resource = 'admin_' . $adminId;
            mysqli_stmt_bind_param($logStmt, 'iss', $_SESSION['admin_id'], $resource, $ip);
            mysqli_stmt_execute($logStmt);
            mysqli_stmt_close($logStmt);

            // Commit transaction
            mysqli_commit($conn);

            setAlert('success', 'Member Deleted', 'Team member has been deleted.');
        } catch (Exception $e) {
            mysqli_rollback($conn);
            setAlert('error', 'Delete Error', $e->getMessage());
        }
    }
    header('Location: admins.php?page=' . ($_GET['page'] ?? 1));
    exit;
}

// Handle inline editing
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'edit' && verifyCsrfToken()) {
    $adminId = intval($_POST['admin_id']);
    $adminName = filter_var($_POST['admin_name'], FILTER_SANITIZE_STRING);
    $email = filter_var($_POST['email'], FILTER_SANITIZE_EMAIL);
    $role = $_POST['role'];
    $status = $_POST['status'];

    requirePermission('manage_users');
    if (!hasPermission('manage_roles') && $role !== (fetchAdminRole($conn, $adminId) ?? '')) {
        setAlert('error', 'Permission Denied', 'You do not have permission to change roles.');
    } elseif ($adminId === $_SESSION['admin_id']) {
        setAlert('error', 'Invalid Action', 'You cannot edit your own account.');
    } else {
        try {
            if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
                throw new Exception('Invalid email address.');
            }
            if (!in_array($role, fetchRoles())) {
                throw new Exception('Invalid role selected.');
            }
            $validStatuses = ['Active', 'On standby', 'Offline', 'Away', 'Deactivated'];
            if (!in_array($status, $validStatuses)) {
                throw new Exception('Invalid status selected.');
            }

            // Start transaction
            mysqli_begin_transaction($conn);

            // First check for duplicate email
            $query = "SELECT adminId FROM admin WHERE email = ? AND adminId != ?";
            $stmt = mysqli_prepare($conn, $query);
            mysqli_stmt_bind_param($stmt, 'si', $email, $adminId);
            mysqli_stmt_execute($stmt);
            $result = mysqli_stmt_get_result($stmt);
            if ($result->num_rows > 0) {
                throw new Exception('Email is already in use by another admin.');
            }
            mysqli_stmt_close($stmt);

            // Update admin details
            $query = "UPDATE admin SET adminName = ?, email = ?, role = ?, status = ? WHERE adminId = ?";
            $stmt = mysqli_prepare($conn, $query);
            mysqli_stmt_bind_param($stmt, 'ssssi', $adminName, $email, $role, $status, $adminId);
            if (!mysqli_stmt_execute($stmt)) {
                throw new Exception('Failed to update member: ' . mysqli_error($conn));
            }
            mysqli_stmt_close($stmt);

            // Update lastActive if status is Active
            if ($status === 'Active') {
                $query = "UPDATE admin SET lastActive = NOW() WHERE adminId = ?";
                $stmt = mysqli_prepare($conn, $query);
                mysqli_stmt_bind_param($stmt, 'i', $adminId);
                mysqli_stmt_execute($stmt);
                mysqli_stmt_close($stmt);
            }

            mysqli_commit($conn);
            
            setAlert('success', 'Member Updated', 'Team member details have been updated.');

            sendAdminNotification($conn, $adminId, 'account', 'Profile Updated', 'Your profile details have been updated.');

            $logQuery = "INSERT INTO audit_logs (adminId, action, resource, ip, createdAt) VALUES (?, 'edit_admin', ?, ?, NOW())";
            $stmt = mysqli_prepare($conn, $logQuery);
            $ip = $_SERVER['REMOTE_ADDR'];
            $resource = 'admin_' . $adminId;
            mysqli_stmt_bind_param($stmt, 'iss', $_SESSION['admin_id'], $resource, $ip);
            mysqli_stmt_execute($stmt);
            mysqli_stmt_close($stmt);
        } catch (Exception $e) {
            mysqli_rollback($conn);
            setAlert('error', 'Update Error', $e->getMessage());
            exit;
        }
    }
    header('Location: admins.php?page=' . ($_GET['page'] ?? 1));
    exit;
}

// Helper function to fetch current role
function fetchAdminRole($conn, $adminId) {
    $query = "SELECT role FROM admin WHERE adminId = ?";
    $stmt = mysqli_prepare($conn, $query);
    mysqli_stmt_bind_param($stmt, 'i', $adminId);
    mysqli_stmt_execute($stmt);
    $result = mysqli_stmt_get_result($stmt);
    $row = mysqli_fetch_assoc($result);
    mysqli_stmt_close($stmt);
    return $row['role'] ?? null;
}

// Fetch data
$metrics = fetchMetricData($conn);
$page = isset($_GET['page']) ? max(1, intval($_GET['page'])) : 1;
$membersData = fetchTeamMembers($conn, $page);
$roles = fetchRoles();
if ($page > $membersData['totalPages'] && $membersData['totalPages'] > 0) {
    header('Location: admins.php?page=' . $membersData['totalPages']);
    exit;
}

// Fetch admin settings
$settingsQuery = "SELECT in_app_notifications, muted_categories FROM admin_settings WHERE adminId = ?";
$stmt = mysqli_prepare($conn, $settingsQuery);
mysqli_stmt_bind_param($stmt, 'i', $_SESSION['admin_id']);
mysqli_stmt_execute($stmt);
$settings = mysqli_stmt_get_result($stmt)->fetch_assoc();
mysqli_stmt_close($stmt);
$mutedCategories = $settings['muted_categories'] ? json_decode($settings['muted_categories'], true) : [];

// Handle CSV export
if (isset($_GET['export']) && $_GET['export'] === 'csv') {
    requirePermission('export_data');
    $query = "SELECT adminId, adminName, email, role, status, createdAt FROM admin ORDER BY createdAt DESC";
    $result = mysqli_query($conn, $query);
    $admins = mysqli_fetch_all($result, MYSQLI_ASSOC);
    mysqli_free_result($result);

    header('Content-Type: text/csv');
    header('Content-Disposition: attachment; filename="admins.csv"');

    $output = fopen('php://output', 'w');
    fputcsv($output, ['Admin ID', 'Name', 'Email', 'Role', 'Status', 'Joined Date']);
    foreach ($admins as $admin) {
        fputcsv($output, [
            $admin['adminId'],
            $admin['adminName'],
            $admin['email'],
            ucfirst(str_replace('_', ' ', $admin['role'])),
            $admin['status'],
            date('d M, Y', strtotime($admin['createdAt']))
        ]);
    }
    fclose($output);
    exit;
}

// Fetch notifications
$unreadCount = 0;
$notifications = [];
if (!empty($settings['in_app_notifications'])) {
    $mutedCategoriesArr = is_array($mutedCategories) ? $mutedCategories : [];
    $params = [$_SESSION['admin_id']];
    $types = 'i';
    $mutedPlaceholders = '';

    if (!empty($mutedCategoriesArr)) {
        $mutedPlaceholders = implode(',', array_fill(0, count($mutedCategoriesArr), '?'));
        $params = array_merge($params, $mutedCategoriesArr);
        $types .= str_repeat('s', count($mutedCategoriesArr));
    }

    $query = "SELECT id, type, title, message, is_read, createdAt FROM admin_notifications WHERE adminId = ?";
    if ($mutedPlaceholders) {
        $query .= " AND type NOT IN ($mutedPlaceholders)";
    }
    $query .= " ORDER BY createdAt DESC LIMIT 20";
    $stmt = mysqli_prepare($conn, $query);
    mysqli_stmt_bind_param($stmt, $types, ...$params);
    mysqli_stmt_execute($stmt);
    $result = mysqli_stmt_get_result($stmt);
    $notifications = $result->fetch_all(MYSQLI_ASSOC);
    mysqli_stmt_close($stmt);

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
    <title>Team - OfferHub Admin</title>
    <link rel="stylesheet" href="../../admin/assets/css/style.css">
    <link href="https://unpkg.com/boxicons@2.1.2/css/boxicons.min.css" rel='stylesheet'>
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.0.0/css/all.min.css">
    <script src="../../admin/assets/js/main.js"></script>
    <style>
        .metric-card-section { height: 15%; margin-top: 4rem; }
        .main-content { height: 1000px; }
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
                <h1>Team</h1>
                <div class="header-tools">
                    <div class="searchbar-container">
                        <input type="search" placeholder="Search stock, order, etc.">
                        <i class='bx bx-search'></i>
                    </div>
                    <div class="header-action">
                        <a href="#" class="admin-message"><i class='bx bx-message-square-dots'></i></a>
                        <button class="admin-notification-btn" onclick="openNotificationModal()">
                            <i class='bx bx-bell'></i>
                            <?php if ($unreadCount > 0): ?>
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
                                        <button onclick="markAllAsRead()"><i class='bx bx-check-double'></i> Mark all as read</button>
                                    </div>
                                </div>
                                <div class="modal-body">
                                    <div class="notification-list">
                                        <?php
                                        $currentDate = null;
                                        foreach ($notifications as $notification):
                                            $notificationDate = date('Y-m-d', strtotime($notification['createdAt']));
                                            if ($notificationDate !== $currentDate):
                                                $currentDate = $notificationDate;
                                                echo '<p class="list-title">' . ($notificationDate === date('Y-m-d') ? 'Today' : date('F d, Y', strtotime($notificationDate))) . '</p>';
                                            endif;
                                        ?>
                                            <div class="notification <?php echo $notification['is_read'] ? '' : 'unread'; ?>" data-notification-id="<?php echo $notification['id']; ?>">
                                                <div class="notification-icon">
                                                    <i class='bx bx-user'></i>
                                                </div>
                                                <div class="notification-text">
                                                    <h4 class="text"><?php echo htmlspecialchars($notification['title']); ?></h4>
                                                    <p><?php echo htmlspecialchars($notification['message']); ?></p>
                                                    <p class="date"><?php echo date('F d, Y | h:i A', strtotime($notification['createdAt'])); ?></p>
                                                </div>
                                            </div>
                                        <?php endforeach; ?>
                                        <?php if (empty($notifications)): ?>
                                            <p>No notifications available.</p>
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
                        <img src="<?php echo htmlspecialchars($admin['adminImage'] ?: '../assets/images/default-admin.png'); ?>" alt="User">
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
                            <li><a href="logout.php"><i class='bx bx-log-out'></i> Logout</a></li>
                        </ul>
                    </div>
                </div>
            </header>
            <div class="metric-card-section">
                <div class="metric-card">
                    <div class="card-header">
                        <h4>Active Team Members</h4>
                        <div class="card-icon">
                            <i class='bx bx-user-check'></i>
                        </div>
                    </div>
                    <div class="card-body">
                        <h2><?php echo number_format($metrics['active']); ?></h2>
                        <div class="stats">
                            <p class="stats up">+5%</p>
                            <strong>from last week</strong>
                        </div>
                    </div>
                </div>
                <div class="metric-card">
                    <div class="card-header">
                        <h4>Pending Invitations</h4>
                        <div class="card-icon">
                            <i class='bx bx-mail-send'></i>
                        </div>
                    </div>
                    <div class="card-body">
                        <h2><?php echo number_format($metrics['pending']); ?></h2>
                        <div class="stats">
                            <p class="stats down">-2%</p>
                            <strong>from last week</strong>
                        </div>
                    </div>
                </div>
                <div class="metric-card">
                    <div class="card-header">
                        <h4>Roles Assigned</h4>
                        <div class="card-icon">
                            <i class='bx bx-user-pin'></i>
                        </div>
                    </div>
                    <div class="card-body">
                        <h2><?php echo number_format($metrics['roles']); ?></h2>
                        <div class="stats">
                            <p class="stats up">+1%</p>
                            <strong>from last week</strong>
                        </div>
                    </div>
                </div>
                <div class="metric-card">
                    <div class="card-header">
                        <h4>Deactivated Members</h4>
                        <div class="card-icon">
                            <i class='bx bx-user-x'></i>
                        </div>
                    </div>
                    <div class="card-body">
                        <h2><?php echo number_format($metrics['deactivated']); ?></h2>
                        <div class="stats">
                            <p class="stats up">+10%</p>
                            <strong>from last week</strong>
                        </div>
                    </div>
                </div>
            </div>

            <div class="table-container">
                <div class="section-header">
                    <h4>Manage Team</h4>
                    <div class="table-tools">
                        <div class="searchbar-container">
                            <i class='bx bx-search'></i>
                            <input type="search" placeholder="Team, roles etc." onkeyup="filterTable()">
                        </div>
                        <?php if (isSuperAdmin() || (hasPermission('manage_users') && hasPermission('manage_roles'))): ?>
                            <button onclick="openInviteModal()">Invite</button>
                            <a href="add_admin.php">Add Team</a>
                        <?php endif; ?>
                        <button onclick="exportToCSV()">Export to CSV</button>
                    </div>
                </div>
                <div class="section-body">
                    <form id="bulk-action-form" method="POST" action="admins.php?page=<?php echo $page; ?>">
                        <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($_SESSION['csrf_token']); ?>">
                        <table>
                            <thead>
                                <tr>
                                    <th><input type="checkbox" id="select-all" onclick="toggleSelectAll()"></th>
                                    <th>No</th>
                                    <th>Team</th>
                                    <th>Email</th>
                                    <th onclick="sortTable('role')">Role <i class='bx bx-expand-vertical'></i></th>
                                    <th onclick="sortTable('status')">Status <i class='bx bx-expand-vertical'></i></th>
                                    <th onclick="sortTable('joined')">Joined <i class='bx bx-expand-vertical'></i></th>
                                    <th>Action</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php $index = ($page - 1) * $membersData['perPage'] + 1; ?>
                                <?php foreach ($membersData['members'] as $member): ?>
                                    <tr data-admin-id="<?php echo $member['adminId']; ?>">
                                        <td><input type="checkbox" class="row-checkbox" name="admin_ids[]" value="<?php echo $member['adminId']; ?>"></td>
                                        <td><?php echo $index++; ?></td>
                                        <td contenteditable="true" class="editable" data-field="adminName">
                                            <div class="text-image">
                                                <div class="customers-image image">
                                                    <img src="<?php echo htmlspecialchars($member['adminImage'] ?: '../assets/images/default-admin.png'); ?>" alt="User">
                                                </div>
                                                <p class="customers-name text"><?php echo htmlspecialchars($member['adminName']); ?></p>
                                            </div>
                                        </td>
                                        <td contenteditable="true" class="editable" data-field="email"><?php echo htmlspecialchars($member['email']); ?></td>
                                        <td contenteditable="true" class="editable" data-field="role"><?php echo htmlspecialchars(ucfirst(str_replace('_', ' ', $member['role']))); ?></td>
                                        <td contenteditable="true" class="editable" data-field="status">
                                            <span class="status <?php
                                                switch ($member['status']) {
                                                    case 'Active': echo 'green'; break;
                                                    case 'On standby': echo 'orange'; break;
                                                    case 'Offline': echo 'red'; break;
                                                    case 'Away': echo 'yellow'; break;
                                                    case 'Deactivated': echo 'red'; break;
                                                    default: echo 'gray';
                                                }
                                            ?>"title="<?php
                                                switch ($member['status']) {
                                                    case 'Active': echo 'Online or active within 15 minutes'; break;
                                                    case 'On standby': echo 'Available but not active'; break;
                                                    case 'Offline': echo 'No activity for over 24 hours'; break;
                                                    case 'Away': echo 'Active within 1-24 hours'; break;
                                                    case 'Deactivated': echo 'Account disabled'; break;
                                                    default: echo 'Unknown status';
                                                }
                                                ?>"
                                            ><span></span><?php echo htmlspecialchars($member['status']); ?></span>
                                        </td>
                                        <td><?php echo date('d M, Y', strtotime($member['createdAt'])); ?></td>
                                        <td>
                                            <div class="table-action">
                                                <button title="Edit" class="edit-btn" onclick="openEditModal(
                                                    '<?php echo $member['adminId']; ?>',
                                                    '<?php echo htmlspecialchars(addslashes($member['adminName'])); ?>',
                                                    '<?php echo htmlspecialchars(addslashes($member['email'])); ?>',
                                                    '<?php echo htmlspecialchars($member['role']); ?>',
                                                    '<?php echo htmlspecialchars($member['status']); ?>'
                                                )">
                                                    <i class='bx bx-edit'></i>
                                                </button>
                                                <?php if ($member['adminId'] !== $_SESSION['admin_id']): ?>
                                                    <form method="POST" style="display:inline;">
                                                        <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($_SESSION['csrf_token']); ?>">
                                                        <input type="hidden" name="action" value="delete">
                                                        <input type="hidden" name="admin_id" value="<?php echo $member['adminId']; ?>">
                                                        <button title="Delete" type="submit" class="delete-btn" onclick="return confirm('Are you sure you want to delete this member?');">
                                                            <i class='bx bx-trash'></i>
                                                        </button>
                                                    </form>
                                                <?php endif; ?>
                                                <button title="Save" class="save-btn" onclick="saveRow(this)">
                                                    <i class='bx bx-save'></i>
                                                </button>
                                            </div>
                                        </td>
                                    </tr>
                                <?php endforeach; ?>
                                <?php if (empty($membersData['members'])): ?>
                                    <tr>
                                        <td colspan="8">No team members found.</td>
                                    </tr>
                                <?php endif; ?>
                            </tbody>
                        </table>
                    </form>
                </div>
                <div class="section-footer">
                    <?php if (isSuperAdmin() || (hasPermission('manage_users') || hasPermission('manage_roles'))): ?>
                        <div class="bulk-actions">
                            <select id="bulk-actions" onchange="handleBulkAction(this.value)">
                                <option value="">Bulk Actions</option>
                                <option value="delete">Delete Selected</option>
                                <option value="change-role">Change Role</option>
                                <option value="resend-invite">Resend Invite</option>
                                <option value="reactivate">Reactivate Selected</option>
                                <option value="deactivate">Deactivate Selected</option>
                            </select>
                            <select id="bulk-role" style="display: none;">
                                <?php foreach ($roles as $role): ?>
                                    <option value="<?php echo htmlspecialchars($role); ?>"><?php echo htmlspecialchars(ucfirst(str_replace('_', ' ', $role))); ?></option>
                                <?php endforeach; ?>
                            </select>
                            <button onclick="applyBulkAction()">Apply</button>
                        </div>
                    <?php endif; ?>
                    <div class="pagination">
                        <button onclick="changePage(-1)" <?php if ($page <= 1) echo 'disabled'; ?>><i class='bx bx-chevron-left'></i></button>
                        <span id="page-info">Page <?php echo $page; ?> of <?php echo max(1, $membersData['totalPages']); ?></span>
                        <button onclick="changePage(1)" <?php if ($page >= $membersData['totalPages'] || $membersData['totalPages'] === 0) echo 'disabled'; ?>><i class='bx bx-chevron-right'></i></button>
                    </div>
                </div>
            </div>
            <footer>
                <p>Copyright © 2025 OfferHub <a href="#">Privacy Policy</a> <a href="#">Terms & Conditions</a> <a href="#">Contact</a></p>
            </footer>
        </main>
    </div>

    <div id="invite-modal" class="modal" style="display: none;">
        <div class="modal-content">
            <div class="modal-header">
                <div class="modal-title">
                    <h4>Invite New Member</h4>
                    <p>
                        Invite a new member to your team. You can assign them a role and send an invitation email.
                        <br>Once they accept, they will be able to access the admin panel and manage the system.
                    </p>
                </div>
                <div class="modal-close-btns">
                    <button class="close-modal" onclick="closeInviteModal()">×</button>
                </div>
            </div>
            <div class="modal-body">
                <form id="invite-form" method="POST" action="admins.php?page=<?php echo $page; ?>">
                    <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($_SESSION['csrf_token']); ?>">
                    <input type="hidden" name="action" value="invite">
                    <label for="invite-email">Email Address:</label>
                    <input type="email" id="invite-email" name="email" placeholder="Enter email address" required>
                    <label for="invite-role">Role:</label>
                    <select id="invite-role" name="role">
                        <?php foreach ($roles as $role): ?>
                            <option value="<?php echo htmlspecialchars($role); ?>"><?php echo htmlspecialchars(ucfirst(str_replace('_', ' ', $role))); ?></option>
                        <?php endforeach; ?>
                    </select>
                </form>
            </div>
            <div class="modal-footer">
                <button onclick="document.getElementById('invite-form').submit()">Send Invite</button>
                <button onclick="closeInviteModal()">Cancel</button>
            </div>
        </div>
    </div>

    <div id="edit-admin-modal" class="modal" style="display: none;">
        <div class="modal-content">
            <div class="modal-header">
                <div class="modal-title">
                    <h4>Edit Member</h4>
                </div>
                <div class="modal-close-btns">
                    <button class="close-modal" onclick="closeEditModal()">×</button>
                </div>
            </div>
            <div class="modal-body">
                <form id="edit-form" method="POST" action="admins.php?page=<?php echo $page; ?>">
                    <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($_SESSION['csrf_token']); ?>">
                    <input type="hidden" name="action" value="edit">
                    <input type="hidden" name="admin_id" id="edit-admin-id">
                    <div class="form-group">
                        <label for="edit-admin-name">Name:</label>
                        <input type="text" id="edit-admin-name" name="admin_name" required>
                    </div>
                    <div class="form-group">
                        <label for="edit-admin-email">Email:</label>
                        <input type="email" id="edit-email" name="email" required>
                    </div>
                    <div class="form-group">
                        <label for="edit-role">Role:</label>
                        <select id="edit-role" name="role">
                            <?php foreach ($roles as $role): ?>
                                <option value="<?php echo htmlspecialchars($role); ?>">
                                    <?php echo htmlspecialchars(ucfirst(str_replace('_', ' ', $role))); ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="form-group">
                        <label for="edit-status">Status:</label>
                        <select id="edit-status" name="status">
                            <option value="Active">Active</option>
                            <option value="On standby">On standby</option>
                            <option value="Offline">Offline</option>
                            <option value="Away">Away</option>
                            <option value="Deactivated">Deactivated</option>
                        </select>
                    </div>
                </form>
            </div>
            <div class="modal-footer">
                <button onclick="document.getElementById('edit-form').submit()">Save Changes</button>
                <button onclick="closeEditModal()">Cancel</button>
            </div>
        </div>
    </div>

    <script>
        const csrfToken = '<?php echo htmlspecialchars($_SESSION['csrf_token']); ?>';

        function toggleSelectAll() {
            const selectAll = document.getElementById('select-all');
            const checkboxes = document.querySelectorAll('.row-checkbox');
            checkboxes.forEach(checkbox => {
                if (!checkbox.disabled) {
                    checkbox.checked = selectAll.checked;
                }
            });
        }

        function handleBulkAction(action) {
            if (action === '') return;
            const selectedRows = document.querySelectorAll('.row-checkbox:checked');
            if (selectedRows.length === 0) {
                alert('Select at least one team member.');
                document.getElementById('bulk-actions').value = '';
                return;
            }
            if (action === 'delete' && !confirm('Are you certain you want to delete the selected members?')) {
                document.getElementById('bulk-actions').value = '';
                return;
            }
            if (action === 'change-role') {
                document.getElementById('bulk-role').style.display = 'inline-block';
                document.getElementById('bulk-actions').value = '';
                return;
            }
            applyBulkAction(action);
        }

        function applyBulkAction(action = document.getElementById('bulk-actions').value) {
            const selectedRows = document.querySelectorAll('.row-checkbox:checked');
            if (selectedRows.length === 0) return;
                const form = document.getElementById('bulk-action-form');
                const actionInput = document.createElement('input');
                actionInput.type = 'hidden';
                actionInput.name = 'bulk_action';
                actionInput.value = action;
                form.appendChild(actionInput);
                if (action === 'change-role') {
                    const roleInput = document.createElement('input';
                    roleInput.type = 'hidden';
                    roleInput.name = 'new_role';
                    roleInput.value = document.getElementById('bulk-role').value;
                    form.appendChild(roleInput);
                }
                form.submit();
            }

        function exportToCSV() {
            window.location.href = 'admins.php?export=csv';
        }

        function filterTable() {
            const input = document.querySelector('.table-tools input[type="search"]');
            const filter = input.value.toLowerCase();
            const rows = document.querySelectorAll('tbody tr');
            rows.forEach(row => {
                const name = row.querySelector('.name')?.textContent.toLowerCase() || '';
                const email = row.cells[3]?.textContent.toLowerCase() || '';
                const role = row.cells[2]?.textContent.toLowerCase() || '';
                row.style.display = (name.includes(filter) || email.includes(filter) || role.includes(filter)) ? '' : 'none';
            });
        }

        function sortTable(column) {
            const table = document.querySelector('.section-body table');
            const tbody = table.querySelector('tbody');
            const rows = Array.from(tbody.querySelectorAll('tr')).filter(row => !row.querySelector('td[colspan]'));
            let colIndex;
            switch (column) {
                case 'role': colIndex = 4; break;
                case 'status': colIndex = 5; break;
                case 'joined': colIndex = 6; break;
                default: return;
                }
            if (!sortTable.lastColumn || sortTable.lastColumn !== column) {
                sortTable.direction = 'asc';
                } else {
                    sortTable.direction = sortTable.direction === 'asc' ? 'desc' : 'asc';
                    }
            sortTable.lastColumn = column;
            rows.sort((a, b) => {
                let aText = a.cells[colIndex].textContent.trim().toLowerCase();
                let bText = b.cells[colIndex].textContent.trim().toLowerCase();
                if (column === 'joined') {
                    aText = Date.parse(aText.replace(/,/g, ''));
                    bText = Date.parse(bText.replace(/,/g, ''));
                    }
                if (aText < bText) return sortTable.direction === 'asc' ? -1 : 1;
                if (aText > bText) return sortTable.direction === 'asc' ? 1 : -1;
                return 0;
            });
            rows.forEach(row => tbody.appendChild(row));
        }

        function changePage(delta) {
            const currentPage = <?php echo (int)$page; ?>;
            const totalPages = <?php echo (int)$membersData['totalPages'] || 1; ?>;
            let newPage = currentPage + delta;
            if (newPage < 1) newPage = 1;
            if (newPage > totalPages) newPage = totalPages;
            
            // Preserve other query parameters
            const urlParams = new URLSearchParams(window.location.search);
            urlParams.set('page', newPage);
            window.location.href = `admins.php?${urlParams.toString()}`;
        }

        function openInviteModal() {
            document.getElementById('invite-modal').style.display = 'flex';
        }

        function closeInviteModal() {
            document.getElementById('invite-modal').style.display = 'none';
        }

        function openEditModal(adminId, adminName, email, role, status) {
            document.getElementById('edit-admin-id').value = adminId;
            document.getElementById('edit-admin-name').value = adminName;
            document.getElementById('edit-email').value = email;
            document.getElementById('edit-role').value = role;
            document.getElementById('edit-status').value = status;
            document.getElementById('edit-admin-modal').style.display = 'flex';
        }

        function closeEditModal() {
            document.getElementById('edit-admin-modal').style.display = 'none';
        }

        // Replace the saveRow function
        function saveRow(button) {
            const row = button.closest('tr');
            const adminId = row.dataset.adminId;
            const adminName = row.querySelector('[data-field="adminName"] .customers-name').textContent.trim();
            const email = row.querySelector('[data-field="email"]').textContent.trim();
            const role = row.querySelector('[data-field="role"]').textContent.trim().toLowerCase().replace(/\s+/g, '_');
            const status = row.querySelector('[data-field="status"]').textContent.trim();

            const validStatuses = ['Active', 'On standby', 'Offline', 'Away', 'Deactivated'];
            if (!validStatuses.includes(status)) {
                window.showAlert('error', 'Invalid Status', 'Status must be one of: Active, On standby, Offline, Away, Deactivated');
                return;
            }

            const formData = new FormData();
            formData.append('action', 'edit');
            formData.append('admin_id', adminId);
            formData.append('admin_name', adminName);
            formData.append('email', email);
            formData.append('role', role);
            formData.append('status', status);
            formData.append('csrf_token', csrfToken);

            fetch('admins.php', {
                method: 'POST',
                body: formData
            })
            .then(response => response.json())
            .then(data => {
                if (data.success) {
                    window.showAlert('success', 'Success', 'Changes saved successfully');
                    window.location.reload();
                } else {
                    throw new Error(data.message || 'Failed to save changes');
                }
            })
            .catch(error => {
                window.showAlert('error', 'Error', error.message);
            });
        }

        function filterNotifications(type) {
            const notifications = document.querySelectorAll('.notification');
            notifications.forEach(notification => {
                if (type === 'unread' && !notification.classList.contains('unread')) {
                    notification.style.display = 'none';
                } else {
                    notification.style.display = 'flex';
                }
            });
            document.querySelectorAll('.notification-nav-buttons button').forEach(btn => {
                btn.classList.toggle('active', btn.textContent.includes(type.charAt(0).toUpperCase() + type.slice(1)));
            });
        }

        function markAllAsRead() {
            fetch('../functions/notifications.php', {
                method: 'POST',
                headers: {
                    'Content-Type': 'application/x-www-form-urlencoded',
                    'X-CSRF-Token': csrfToken
                },
                body: `action=mark_all_read&csrf_token=${encodeURIComponent(csrfToken)}`
            })
            .then(response => response.json())
            .then(data => {
                if (data.success) {
                    document.querySelectorAll('.notification').forEach(n => n.classList.remove('unread'));
                    document.querySelector('.unread-count')?.remove();
                    document.querySelector('.notification-nav-buttons button:nth-child(2)').textContent = 'Unread (0)';
                } else {
                    throw new Error(data.error || 'Failed to mark notifications as read');
                }
            })
            .catch(error => {
                showAlert('error', 'Notification Error', error.message);
            });
        }

        document.querySelectorAll('.row-checkbox').forEach(checkbox => {
            if (checkbox.value == '<?php echo $_SESSION['admin_id']; ?>') {
                checkbox.disabled = true;
            }
        });
    </script>
</body>
</html>