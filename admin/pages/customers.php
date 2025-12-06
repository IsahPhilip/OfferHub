<?php
session_start();
require_once __DIR__ . '/../middleware/auth.php';
require_once __DIR__ . '/../functions/permissions.php';
require_once __DIR__ . '/../../functions/alert_helper.php';
require_once __DIR__ . '/../../config/config.php';
require_once __DIR__ . '/../../vendor/autoload.php';

use PHPMailer\PHPMailer\PHPMailer;
use PHPMailer\PHPMailer\Exception;

global $conn;

// Check permission
requirePermission('view_users');

// Handle mark all notifications read
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'mark_all_read' && verifyCsrfToken($_POST['csrf_token'])) {
    try {
        $query = "UPDATE admin_notifications SET is_read = 1 WHERE adminId = ?";
        $stmt = mysqli_prepare($conn, $query);
        if (!$stmt) throw new Exception('Database error: Unable to prepare notification update query.');
        mysqli_stmt_bind_param($stmt, 'i', $_SESSION['admin_id']);
        mysqli_stmt_execute($stmt);
        mysqli_stmt_close($stmt);
        setAlert('success', 'Notifications', 'All notifications marked as read.');
        header('Location: customers.php?page=' . (isset($_GET['page']) ? (int)$_GET['page'] : 1) . (isset($_GET['search']) ? '&search=' . urlencode($_GET['search']) : ''));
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

// Pagination and sorting settings
$perPage = 10;
$page = isset($_GET['page']) && is_numeric($_GET['page']) ? max(1, (int)$_GET['page']) : 1;
$offset = ($page - 1) * $perPage;
$sortColumn = isset($_GET['sort']) ? $_GET['sort'] : 'createdAt';
$sortOrder = isset($_GET['order']) && $_GET['order'] === 'asc' ? 'ASC' : 'DESC';
$validColumns = ['userId', 'userName', 'email', 'phoneNumber', 'orderCount', 'createdAt'];
$sortColumn = in_array($sortColumn, $validColumns) ? $sortColumn : 'createdAt';
$search = isset($_GET['search']) ? mysqli_real_escape_string($conn, trim($_GET['search'])) : '';

// Fetch customer metrics
$metrics = [
    'registered' => 0,
    'active' => 0,
    'inactive' => 0,
    'new' => 0,
    'last_week_diff' => []
];

// Registered customers
$query = $search ? "SELECT COUNT(*) as total FROM users WHERE deletedAt IS NULL AND (userName LIKE ? OR email LIKE ? OR phoneNumber LIKE ?)" : "SELECT COUNT(*) as total FROM users WHERE deletedAt IS NULL";
$stmt = mysqli_prepare($conn, $query);
if ($search) {
    $searchLike = '%' . $search . '%';
    mysqli_stmt_bind_param($stmt, 'sss', $searchLike, $searchLike, $searchLike);
}
mysqli_stmt_execute($stmt);
$metrics['registered'] = mysqli_fetch_assoc(mysqli_stmt_get_result($stmt))['total'];
mysqli_stmt_close($stmt);

// Active customers (lastActive within 30 days)
$query = $search ? "SELECT COUNT(*) as total FROM users WHERE lastActive >= NOW() - INTERVAL 30 DAY AND deletedAt IS NULL AND (userName LIKE ? OR email LIKE ? OR phoneNumber LIKE ?)" : "SELECT COUNT(*) as total FROM users WHERE lastActive >= NOW() - INTERVAL 30 DAY AND deletedAt IS NULL";
$stmt = mysqli_prepare($conn, $query);
if ($search) {
    mysqli_stmt_bind_param($stmt, 'sss', $searchLike, $searchLike, $searchLike);
}
mysqli_stmt_execute($stmt);
$metrics['active'] = mysqli_fetch_assoc(mysqli_stmt_get_result($stmt))['total'];
mysqli_stmt_close($stmt);

// Inactive customers
$metrics['inactive'] = $metrics['registered'] - $metrics['active'];

// New customers (createdAt within 7 days)
$query = $search ? "SELECT COUNT(*) as total FROM users WHERE createdAt >= NOW() - INTERVAL 7 DAY AND deletedAt IS NULL AND (userName LIKE ? OR email LIKE ? OR phoneNumber LIKE ?)" : "SELECT COUNT(*) as total FROM users WHERE createdAt >= NOW() - INTERVAL 7 DAY AND deletedAt IS NULL";
$stmt = mysqli_prepare($conn, $query);
if ($search) {
    mysqli_stmt_bind_param($stmt, 'sss', $searchLike, $searchLike, $searchLike);
}
mysqli_stmt_execute($stmt);
$metrics['new'] = mysqli_fetch_assoc(mysqli_stmt_get_result($stmt))['total'];
mysqli_stmt_close($stmt);

// Calculate percentage changes
$lastWeekQuery = $search ? "SELECT COUNT(*) as total FROM users WHERE createdAt >= NOW() - INTERVAL 14 DAY AND createdAt < NOW() - INTERVAL 7 DAY AND deletedAt IS NULL AND (userName LIKE ? OR email LIKE ? OR phoneNumber LIKE ?)" : "SELECT COUNT(*) as total FROM users WHERE createdAt >= NOW() - INTERVAL 14 DAY AND createdAt < NOW() - INTERVAL 7 DAY AND deletedAt IS NULL";
$stmt = mysqli_prepare($conn, $lastWeekQuery);
if ($search) {
    mysqli_stmt_bind_param($stmt, 'sss', $searchLike, $searchLike, $searchLike);
}
mysqli_stmt_execute($stmt);
$lastWeekNew = mysqli_fetch_assoc(mysqli_stmt_get_result($stmt))['total'];
mysqli_stmt_close($stmt);
$metrics['last_week_diff']['new'] = $lastWeekNew ? number_format((($metrics['new'] - $lastWeekNew) / $lastWeekNew) * 100, 2) : 0;

$lastWeekActiveQuery = $search ? "SELECT COUNT(*) as total FROM users WHERE lastActive >= NOW() - INTERVAL 60 DAY AND lastActive < NOW() - INTERVAL 30 DAY AND deletedAt IS NULL AND (userName LIKE ? OR email LIKE ? OR phoneNumber LIKE ?)" : "SELECT COUNT(*) as total FROM users WHERE lastActive >= NOW() - INTERVAL 60 DAY AND lastActive < NOW() - INTERVAL 30 DAY AND deletedAt IS NULL";
$stmt = mysqli_prepare($conn, $lastWeekActiveQuery);
if ($search) {
    mysqli_stmt_bind_param($stmt, 'sss', $searchLike, $searchLike, $searchLike);
}
mysqli_stmt_execute($stmt);
$lastWeekActive = mysqli_fetch_assoc(mysqli_stmt_get_result($stmt))['total'];
mysqli_stmt_close($stmt);
$metrics['last_week_diff']['active'] = $lastWeekActive ? number_format((($metrics['active'] - $lastWeekActive) / $lastWeekActive) * 100, 2) : 0;
$metrics['last_week_diff']['inactive'] = $lastWeekActive ? number_format((($metrics['inactive'] - ($metrics['registered'] - $lastWeekActive)) / ($metrics['registered'] - $lastWeekActive)) * 100, 2) : 0;

// Fetch customers
$where = $search ? "AND (u.userName LIKE ? OR u.email LIKE ? OR u.phoneNumber LIKE ?)" : '';
$orderBy = $sortColumn === 'orderCount' ?
    "ORDER BY (SELECT COUNT(*) FROM orders o WHERE o.userId = u.userId AND o.archived = 0 AND o.deletedAt IS NULL) $sortOrder" :
    "ORDER BY u.$sortColumn $sortOrder";
$query = "
    SELECT u.userId, u.userName, u.email, u.phoneNumber, u.createdAt, u.userImage,
           (SELECT COUNT(*) FROM orders o WHERE o.userId = u.userId AND o.archived = 0 AND o.deletedAt IS NULL) as orderCount,
           (SELECT COUNT(*) FROM orders o WHERE o.userId = u.userId AND o.transaction_reference IS NOT NULL) as paystackOrders
    FROM users u
    WHERE u.deletedAt IS NULL $where
    $orderBy
    LIMIT ? OFFSET ?
";
$stmt = mysqli_prepare($conn, $query);
if ($search) {
    $searchLike = '%' . $search . '%';
    mysqli_stmt_bind_param($stmt, 'sssii', $searchLike, $searchLike, $searchLike, $perPage, $offset);
} else {
    mysqli_stmt_bind_param($stmt, 'ii', $perPage, $offset);
}
mysqli_stmt_execute($stmt);
$result = mysqli_stmt_get_result($stmt);
$customers = mysqli_fetch_all($result, MYSQLI_ASSOC);
mysqli_stmt_close($stmt);

// Total customers for pagination
$totalCustomers = $search ?
    mysqli_fetch_assoc(mysqli_query($conn, "SELECT COUNT(*) as total FROM users WHERE deletedAt IS NULL AND (userName LIKE '%$search%' OR email LIKE '%$search%' OR phoneNumber LIKE '%$search%')"))['total'] :
    mysqli_fetch_assoc(mysqli_query($conn, "SELECT COUNT(*) as total FROM users WHERE deletedAt IS NULL"))['total'];
$totalPages = max(1, ceil($totalCustomers / $perPage));

// Handle bulk actions
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'bulk' && verifyCsrfToken($_POST['csrf_token'])) {
    try {
        if (!isSuperAdmin() && !hasPermission('manage_users')) {
            throw new Exception('Permission denied: You cannot manage customers.');
        }
        $bulkAction = $_POST['bulk_action'] ?? '';
        $selectedIds = array_map('intval', $_POST['selected_ids'] ?? []);
        if (empty($selectedIds)) {
            throw new Exception('No customers selected.');
        }
        $placeholders = implode(',', array_fill(0, count($selectedIds), '?'));

        switch ($bulkAction) {
            case 'delete':
                $query = "SELECT COUNT(*) as count FROM orders WHERE userId IN ($placeholders) AND deletedAt IS NULL";
                $stmt = mysqli_prepare($conn, $query);
                mysqli_stmt_bind_param($stmt, str_repeat('i', count($selectedIds)), ...$selectedIds);
                mysqli_stmt_execute($stmt);
                $result = mysqli_fetch_assoc(mysqli_stmt_get_result($stmt));
                mysqli_stmt_close($stmt);
                if ($result['count'] > 0) {
                    throw new Exception('Cannot delete customers with active orders.');
                }
                $query = "SELECT COUNT(*) as count FROM user_coupons WHERE userId IN ($placeholders)";
                $stmt = mysqli_prepare($conn, $query);
                mysqli_stmt_bind_param($stmt, str_repeat('i', count($selectedIds)), ...$selectedIds);
                mysqli_stmt_execute($stmt);
                $result = mysqli_fetch_assoc(mysqli_stmt_get_result($stmt));
                mysqli_stmt_close($stmt);
                if ($result['count'] > 0) {
                    throw new Exception('Cannot delete customers with assigned coupons.');
                }
                $query = "UPDATE users SET deletedAt = NOW() WHERE userId IN ($placeholders)";
                $stmt = mysqli_prepare($conn, $query);
                mysqli_stmt_bind_param($stmt, str_repeat('i', count($selectedIds)), ...$selectedIds);
                mysqli_stmt_execute($stmt);
                mysqli_stmt_close($stmt);
                setAlert('success', 'Customers Deleted', 'Selected customers have been deleted.');
                break;

            case 'archive':
                $query = "UPDATE users SET is_active = 0, lastActive = NULL WHERE userId IN ($placeholders) AND deletedAt IS NULL";
                $stmt = mysqli_prepare($conn, $query);
                mysqli_stmt_bind_param($stmt, str_repeat('i', count($selectedIds)), ...$selectedIds);
                mysqli_stmt_execute($stmt);
                mysqli_stmt_close($stmt);

                $logQuery = "INSERT INTO audit_logs (adminId, action, resource, ip, createdAt) VALUES (?, 'archive_customers', ?, ?, NOW())";
                $stmt = mysqli_prepare($conn, $logQuery);
                $resource = 'customers_bulk_' . implode('_', $selectedIds);
                $ip = $_SERVER['REMOTE_ADDR'];
                mysqli_stmt_bind_param($stmt, 'iss', $_SESSION['admin_id'], $resource, $ip);
                mysqli_stmt_execute($stmt);
                mysqli_stmt_close($stmt);
                setAlert('success', 'Customers Archived', 'Selected customers have been archived.');
                break;

            case 'send-email':
                if (!isSuperAdmin() && !hasPermission('manage_emails')) {
                    throw new Exception('Permission denied: You cannot send emails.');
                }
                $query = "SELECT email, userName FROM users WHERE userId IN ($placeholders) AND deletedAt IS NULL";
                $stmt = mysqli_prepare($conn, $query);
                mysqli_stmt_bind_param($stmt, str_repeat('i', count($selectedIds)), ...$selectedIds);
                mysqli_stmt_execute($stmt);
                $result = mysqli_stmt_get_result($stmt);
                $recipients = mysqli_fetch_all($result, MYSQLI_ASSOC);
                mysqli_stmt_close($stmt);

                $mailer = new PHPMailer(true);
                try {
                    $mailer->isSMTP();
                    $mailer->Host = $smtpConfig['host'] ?? 'smtp.gmail.com';
                    $mailer->SMTPAuth = true;
                    $mailer->Username = $smtpConfig['username'] ?? 'your-email@gmail.com';
                    $mailer->Password = $smtpConfig['password'] ?? 'your-app-password';
                    $mailer->SMTPSecure = PHPMailer::ENCRYPTION_STARTTLS;
                    $mailer->Port = $smtpConfig['port'] ?? 587;
                    $mailer->setFrom($smtpConfig['from_email'] ?? 'no-reply@offerhub.com', $smtpConfig['from_name'] ?? 'OfferHub Admin');
                    $mailer->isHTML(true);
                    $mailer->Subject = $_POST['email_subject'] ?? 'OfferHub Update';
                    $mailer->Body = $_POST['email_body'] ?? '<h1>Hello from OfferHub!</h1><p>This is a bulk email sent to our valued customers.</p>';
                    $mailer->AltBody = strip_tags($mailer->Body);

                    foreach ($recipients as $recipient) {
                        $mailer->addAddress($recipient['email'], $recipient['userName']);
                    }
                    $mailer->send();

                    $logQuery = "INSERT INTO audit_logs (adminId, action, resource, ip, createdAt) VALUES (?, 'send_email_customers', ?, ?, NOW())";
                    $stmt = mysqli_prepare($conn, $logQuery);
                    $resource = 'customers_bulk_' . implode('_', $selectedIds);
                    mysqli_stmt_bind_param($stmt, 'iss', $_SESSION['admin_id'], $resource, $ip);
                    mysqli_stmt_execute($stmt);
                    mysqli_stmt_close($stmt);
                    setAlert('success', 'Emails Sent', 'Emails have been sent to selected customers.');
                } catch (Exception $e) {
                    throw new Exception('Failed to send emails: ' . $mailer->ErrorInfo);
                }
                break;

            default:
                throw new Exception('Invalid bulk action.');
        }
    } catch (Exception $e) {
        setAlert('error', 'Error', $e->getMessage());
    }
    header('Location: customers.php?page=' . $page . ($search ? '&search=' . urlencode($search) : '') . '&sort=' . $sortColumn . '&order=' . strtolower($sortOrder));
    exit;
}

// Handle individual delete
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['delete_id']) && verifyCsrfToken($_POST['csrf_token'])) {
    try {
        if (!isSuperAdmin() && !hasPermission('manage_users')) {
            throw new Exception('Permission denied: You cannot delete customers.');
        }
        $deleteId = (int)$_POST['delete_id'];
        if ($deleteId <= 0) {
            throw new Exception('Invalid customer ID.');
        }
        $query = "SELECT COUNT(*) as count FROM orders WHERE userId = ? AND deletedAt IS NULL";
        $stmt = mysqli_prepare($conn, $query);
        mysqli_stmt_bind_param($stmt, 'i', $deleteId);
        mysqli_stmt_execute($stmt);
        $result = mysqli_fetch_assoc(mysqli_stmt_get_result($stmt));
        mysqli_stmt_close($stmt);
        if ($result['count'] > 0) {
            throw new Exception('Cannot delete customer with active orders.');
        }
        $query = "SELECT COUNT(*) as count FROM user_coupons WHERE userId = ?";
        $stmt = mysqli_prepare($conn, $query);
        mysqli_stmt_bind_param($stmt, 'i', $deleteId);
        mysqli_stmt_execute($stmt);
        $result = mysqli_fetch_assoc(mysqli_stmt_get_result($stmt));
        mysqli_stmt_close($stmt);
        if ($result['count'] > 0) {
            throw new Exception('Cannot delete customer with assigned coupons.');
        }
        $query = "UPDATE users SET deletedAt = NOW() WHERE userId = ?";
        $stmt = mysqli_prepare($conn, $query);
        mysqli_stmt_bind_param($stmt, 'i', $deleteId);
        mysqli_stmt_execute($stmt);
        mysqli_stmt_close($stmt);

        $logQuery = "INSERT INTO audit_logs (adminId, action, resource, ip, createdAt) VALUES (?, 'delete_customer', ?, ?, NOW())";
        $stmt = mysqli_prepare($conn, $logQuery);
        $resource = 'customer_' . $deleteId;
        $ip = $_SERVER['REMOTE_ADDR'];
        mysqli_stmt_bind_param($stmt, 'iss', $_SESSION['admin_id'], $resource, $ip);
        mysqli_stmt_execute($stmt);
        mysqli_stmt_close($stmt);
        setAlert('success', 'Customer Deleted', 'Customer has been deleted successfully.');
    } catch (Exception $e) {
        setAlert('error', 'Error', $e->getMessage());
    }
    header('Location: customers.php?page=' . $page . ($search ? '&search=' . urlencode($search) : '') . '&sort=' . $sortColumn . '&order=' . strtolower($sortOrder));
    exit;
}

// Handle CSV export
if (isset($_GET['export']) && $_GET['export'] === 'csv') {
    try {
        if (!isSuperAdmin() && !hasPermission('export_data')) {
            throw new Exception('Permission denied: You cannot export data.');
        }
        $where = $search ? "WHERE deletedAt IS NULL AND (userName LIKE ? OR email LIKE ? OR phoneNumber LIKE ?)" : "WHERE deletedAt IS NULL";
        $query = "
            SELECT u.userId, u.userName, u.email, u.phoneNumber, u.createdAt,
                   (SELECT COUNT(*) FROM orders o WHERE o.userId = u.userId AND o.archived = 0 AND o.deletedAt IS NULL) as orderCount,
                   (SELECT COUNT(*) FROM orders o WHERE o.userId = u.userId AND o.transaction_reference IS NOT NULL) as paystackOrders
            FROM users u
            $where
            ORDER BY u.createdAt DESC
        ";
        $stmt = mysqli_prepare($conn, $query);
        if ($search) {
            $searchLike = '%' . $search . '%';
            mysqli_stmt_bind_param($stmt, 'sss', $searchLike, $searchLike, $searchLike);
        }
        mysqli_stmt_execute($stmt);
        $result = mysqli_stmt_get_result($stmt);
        $customers = mysqli_fetch_all($result, MYSQLI_ASSOC);
        mysqli_stmt_close($stmt);

        header('Content-Type: text/csv');
        header('Content-Disposition: attachment; filename="customers_' . date('Ymd_His') . '.csv"');

        $output = fopen('php://output', 'w');
        fputcsv($output, ['Customer ID', 'Name', 'Email', 'Phone Number', 'Orders', 'Paystack Orders', 'Joined']);
        foreach ($customers as $customer) {
            fputcsv($output, [
                $customer['userId'],
                $customer['userName'],
                $customer['email'],
                $customer['phoneNumber'],
                $customer['orderCount'],
                $customer['paystackOrders'],
                date('d M, Y', strtotime($customer['createdAt']))
            ]);
        }
        fclose($output);

        $logQuery = "INSERT INTO audit_logs (adminId, action, resource, ip, createdAt) VALUES (?, 'export_customers_csv', 'customers', ?, NOW())";
        $stmt = mysqli_prepare($conn, $logQuery);
        $ip = $_SERVER['REMOTE_ADDR'];
        mysqli_stmt_bind_param($stmt, 'is', $_SESSION['admin_id'], $ip);
        mysqli_stmt_execute($stmt);
        mysqli_stmt_close($stmt);
        exit;
    } catch (Exception $e) {
        setAlert('error', 'Error', $e->getMessage());
        header('Location: customers.php?page=' . $page . ($search ? '&search=' . urlencode($search) : '') . '&sort=' . $sortColumn . '&order=' . strtolower($sortOrder));
        exit;
    }
}

// Handle view customer
if (isset($_GET['action']) && $_GET['action'] === 'view' && isset($_GET['id'])) {
    try {
        if (!isSuperAdmin() && !hasPermission('manage_users')) {
            throw new Exception('Permission denied: You cannot view customer details.');
        }
        $userId = (int)$_GET['id'];
        $query = "
            SELECT userId, userName, firstName, secondName, otherNames, email, phoneNumber, country,
                   emailNotifications, pushNotifications, smsNotifications, promoNotifications,
                   doNotDisturb, twoFactorEnabled, userImage
            FROM users
            WHERE userId = ? AND deletedAt IS NULL
        ";
        $stmt = mysqli_prepare($conn, $query);
        mysqli_stmt_bind_param($stmt, 'i', $userId);
        mysqli_stmt_execute($stmt);
        $result = mysqli_stmt_get_result($stmt);
        $customer = mysqli_fetch_assoc($result);
        mysqli_stmt_close($stmt);

        if (!$customer) {
            throw new Exception('Customer not found.');
        }

        $logQuery = "INSERT INTO audit_logs (adminId, action, resource, ip, createdAt) VALUES (?, 'view_customer', ?, ?, NOW())";
        $stmt = mysqli_prepare($conn, $logQuery);
        $resource = 'customer_' . $userId;
        $ip = $_SERVER['REMOTE_ADDR'];
        mysqli_stmt_bind_param($stmt, 'iss', $_SESSION['admin_id'], $resource, $ip);
        mysqli_stmt_execute($stmt);
        mysqli_stmt_close($stmt);

        header('Content-Type: application/json');
        echo json_encode($customer);
        exit;
    } catch (Exception $e) {
        header('Content-Type: application/json');
        http_response_code(400);
        echo json_encode(['error' => $e->getMessage()]);
        exit;
    }
}

// Handle edit customer
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'edit' && verifyCsrfToken($_POST['csrf_token'])) {
    try {
        if (!isSuperAdmin() && !hasPermission('manage_users')) {
            throw new Exception('Permission denied: You cannot edit customers.');
        }
        $userId = (int)$_POST['userId'];
        $userName = filter_var($_POST['userName'], FILTER_SANITIZE_STRING);
        $firstName = filter_var($_POST['firstName'], FILTER_SANITIZE_STRING);
        $secondName = filter_var($_POST['secondName'], FILTER_SANITIZE_STRING);
        $otherNames = filter_var($_POST['otherNames'], FILTER_SANITIZE_STRING) ?: null;
        $email = filter_var($_POST['email'], FILTER_SANITIZE_EMAIL);
        $phoneNumber = filter_var($_POST['phoneNumber'], FILTER_SANITIZE_STRING);
        $country = filter_var($_POST['country'], FILTER_SANITIZE_STRING) ?: null;
        $emailNotifications = isset($_POST['emailNotifications']) ? 1 : 0;
        $pushNotifications = isset($_POST['pushNotifications']) ? 1 : 0;
        $smsNotifications = isset($_POST['smsNotifications']) ? 1 : 0;
        $promoNotifications = isset($_POST['promoNotifications']) ? 1 : 0;
        $doNotDisturb = isset($_POST['doNotDisturb']) ? 1 : 0;
        $twoFactorEnabled = isset($_POST['twoFactorEnabled']) ? 1 : 0;

        if (!$userName || !$firstName || !$secondName || !$email || !$phoneNumber) {
            throw new Exception('Required fields are missing.');
        }
        if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
            throw new Exception('Invalid email address.');
        }

        $query = "SELECT userId FROM users WHERE email = ? AND userId != ? AND deletedAt IS NULL";
        $stmt = mysqli_prepare($conn, $query);
        mysqli_stmt_bind_param($stmt, 'si', $email, $userId);
        mysqli_stmt_execute($stmt);
        $result = mysqli_stmt_get_result($stmt);
        if (mysqli_num_rows($result) > 0) {
            throw new Exception('Email is already in use.');
        }
        mysqli_stmt_close($stmt);

        $query = "SELECT userId FROM users WHERE phoneNumber = ? AND userId != ? AND deletedAt IS NULL";
        $stmt = mysqli_prepare($conn, $query);
        mysqli_stmt_bind_param($stmt, 'si', $phoneNumber, $userId);
        mysqli_stmt_execute($stmt);
        $result = mysqli_stmt_get_result($stmt);
        if (mysqli_num_rows($result) > 0) {
            throw new Exception('Phone number is already in use.');
        }
        mysqli_stmt_close($stmt);

        $query = "
            UPDATE users
            SET userName = ?, firstName = ?, secondName = ?, otherNames = ?, email = ?,
                phoneNumber = ?, country = ?, emailNotifications = ?, pushNotifications = ?,
                smsNotifications = ?, promoNotifications = ?, doNotDisturb = ?, twoFactorEnabled = ?
            WHERE userId = ?
        ";
        $stmt = mysqli_prepare($conn, $query);
        mysqli_stmt_bind_param(
            $stmt,
            'sssssssiiiiii',
            $userName, $firstName, $secondName, $otherNames, $email, $phoneNumber, $country,
            $emailNotifications, $pushNotifications, $smsNotifications, $promoNotifications,
            $doNotDisturb, $twoFactorEnabled, $userId
        );
        mysqli_stmt_execute($stmt);
        mysqli_stmt_close($stmt);

        $logQuery = "INSERT INTO audit_logs (adminId, action, resource, ip, createdAt) VALUES (?, 'edit_customer', ?, ?, NOW())";
        $stmt = mysqli_prepare($conn, $logQuery);
        $resource = 'customer_' . $userId;
        $ip = $_SERVER['REMOTE_ADDR'];
        mysqli_stmt_bind_param($stmt, 'iss', $_SESSION['admin_id'], $resource, $ip);
        mysqli_stmt_execute($stmt);
        mysqli_stmt_close($stmt);

        header('Content-Type: application/json');
        echo json_encode(['success' => true, 'message' => 'Customer updated successfully.']);
        exit;
    } catch (Exception $e) {
        header('Content-Type: application/json');
        http_response_code(400);
        echo json_encode(['error' => $e->getMessage()]);
        exit;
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

$currentPage = 'customers.php';
?>

<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Customers - OfferHub Admin</title>
    <link rel="stylesheet" href="/admin/assets/css/style.css">
    <link href="https://unpkg.com/boxicons@2.1.2/css/boxicons.min.css" rel="stylesheet">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.0.0/css/all.min.css">
    <script src="/admin/assets/js/main.js"></script>
    <style>
        .metric-card-section { height: 15%; margin-top: 4rem; }
        .main-content { height: 1000px; }
        .table-container { height: 32%; }
        .modal-body p { margin: 10px 0; }
        .modal-body label { display: block; margin: 10px 0; }
        .sort-icon::after {
            content: '<?php echo $sortOrder === 'ASC' ? "↑" : "↓"; ?>';
            display: inline-block;
            margin-left: 5px;
            visibility: <?php echo $sortColumn === 'userId' ? 'visible' : 'hidden'; ?>;
        }
        .sort-icon-email::after {
            content: '<?php echo $sortOrder === 'ASC' ? "↑" : "↓"; ?>';
            display: inline-block;
            margin-left: 5px;
            visibility: <?php echo $sortColumn === 'email' ? 'visible' : 'hidden'; ?>;
        }
        .sort-icon-phone::after {
            content: '<?php echo $sortOrder === 'ASC' ? "↑" : "↓"; ?>';
            display: inline-block;
            margin-left: 5px;
            visibility: <?php echo $sortColumn === 'phoneNumber' ? 'visible' : 'hidden'; ?>;
        }
        .sort-icon-orders::after {
            content: '<?php echo $sortOrder === 'ASC' ? "↑" : "↓"; ?>';
            display: inline-block;
            margin-left: 5px;
            visibility: <?php echo $sortColumn === 'orderCount' ? 'visible' : 'hidden'; ?>;
        }
        .sort-icon-joined::after {
            content: '<?php echo $sortOrder === 'ASC' ? "↑" : "↓"; ?>';
            display: inline-block;
            margin-left: 5px;
            visibility: <?php echo $sortColumn === 'createdAt' ? 'visible' : 'hidden'; ?>;
        }
        .notification-list .list-title { font-weight: bold; margin: 10px 0; }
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
                <h1>Customers</h1>
                <div class="header-tools">
                    <div class="searchbar-container">
                        <input type="search" placeholder="Search stock, order, etc.">
                        <i class='bx bx-search'></i>
                    </div>
                    <div class="header-action">
                        <a href="#" class="admin-message"><i class='bx bx-message-square-dots'></i></a>
                        <button class="admin-notification-btn" onclick="openNotificationModal()"><i class='bx bx-bell'></i><?php if ($unreadCount): ?><span class="unread-count"><?php echo $unreadCount; ?></span><?php endif; ?></button>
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
            <div class="metric-card-section">
                <div class="metric-card">
                    <div class="card-header">
                        <h4>Registered Customers</h4>
                        <div class="card-icon">
                            <i class='bx bx-group'></i>
                        </div>
                    </div>
                    <div class="card-body">
                        <h2><?php echo number_format($metrics['registered']); ?></h2>
                        <div class="stats">
                            <p class="stats <?php echo $metrics['last_week_diff']['new'] >= 0 ? 'up' : 'down'; ?>"><?php echo $metrics['last_week_diff']['new'] >= 0 ? '+' : ''; ?><?php echo $metrics['last_week_diff']['new']; ?>%</p>
                            <strong>from last week</strong>
                        </div>
                    </div>
                </div>
                <div class="metric-card">
                    <div class="card-header">
                        <h4>Active Customers</h4>
                        <div class="card-icon">
                            <i class='bx bx-user-check'></i>
                        </div>
                    </div>
                    <div class="card-body">
                        <h2><?php echo number_format($metrics['active']); ?></h2>
                        <div class="stats">
                            <p class="stats <?php echo $metrics['last_week_diff']['active'] >= 0 ? 'up' : 'down'; ?>"><?php echo $metrics['last_week_diff']['active'] >= 0 ? '+' : ''; ?><?php echo $metrics['last_week_diff']['active']; ?>%</p>
                            <strong>from last week</strong>
                        </div>
                    </div>
                </div>
                <div class="metric-card">
                    <div class="card-header">
                        <h4>Inactive Customers</h4>
                        <div class="card-icon">
                            <i class='bx bx-user-x'></i>
                        </div>
                    </div>
                    <div class="card-body">
                        <h2><?php echo number_format($metrics['inactive']); ?></h2>
                        <div class="stats">
                            <p class="stats <?php echo $metrics['last_week_diff']['inactive'] >= 0 ? 'up' : 'down'; ?>"><?php echo $metrics['last_week_diff']['inactive'] >= 0 ? '+' : ''; ?><?php echo $metrics['last_week_diff']['inactive']; ?>%</p>
                            <strong>from last week</strong>
                        </div>
                    </div>
                </div>
                <div class="metric-card">
                    <div class="card-header">
                        <h4>New Customers</h4>
                        <div class="card-icon">
                            <i class='bx bx-user-plus'></i>
                        </div>
                    </div>
                    <div class="card-body">
                        <h2><?php echo number_format($metrics['new']); ?></h2>
                        <div class="stats">
                            <p class="stats <?php echo $metrics['last_week_diff']['new'] >= 0 ? 'up' : 'down'; ?>"><?php echo $metrics['last_week_diff']['new'] >= 0 ? '+' : ''; ?><?php echo $metrics['last_week_diff']['new']; ?>%</p>
                            <strong>from last week</strong>
                        </div>
                    </div>
                </div>
            </div>
            <div class="table-container">
                <div class="section-header">
                    <h4>Manage Customers</h4>
                    <div class="table-tools">
                        <div class="searchbar-container">
                            <i class='bx bx-search'></i>
                            <input type="search" placeholder="Search customers" id="search-input" value="<?php echo htmlspecialchars($search); ?>">
                        </div>
                        <button onclick="exportToCSV()">Export to CSV</button>
                        <a href="add_customer.php">Add Customer</a>
                    </div>
                </div>
                <div class="section-body">
                    <form id="bulk-action-form" method="POST">
                        <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($_SESSION['csrf_token']); ?>">
                        <input type="hidden" name="action" value="bulk">
                        <input type="hidden" name="bulk_action" id="bulk-action-value">
                        <input type="hidden" name="email_subject" id="email-subject">
                        <input type="hidden" name="email_body" id="email-body">
                        <table>
                            <thead>
                                <tr>
                                    <th><input type="checkbox" id="select-all" onclick="toggleSelectAll()"></th>
                                    <th><a href="?page=<?php echo $page; ?>&sort=userId&order=<?php echo $sortColumn === 'userId' && $sortOrder === 'ASC' ? 'desc' : 'asc'; ?><?php echo $search ? '&search=' . urlencode($search) : ''; ?>" class="sort-icon">Customer ID</a></th>
                                    <th><a href="?page=<?php echo $page; ?>&sort=userName&order=<?php echo $sortColumn === 'userName' && $sortOrder === 'ASC' ? 'desc' : 'asc'; ?><?php echo $search ? '&search=' . urlencode($search) : ''; ?>">Customer</a></th>
                                    <th><a href="?page=<?php echo $page; ?>&sort=email&order=<?php echo $sortColumn === 'email' && $sortOrder === 'ASC' ? 'desc' : 'asc'; ?><?php echo $search ? '&search=' . urlencode($search) : ''; ?>" class="sort-icon-email">Email</a></th>
                                    <th><a href="?page=<?php echo $page; ?>&sort=phoneNumber&order=<?php echo $sortColumn === 'phoneNumber' && $sortOrder === 'ASC' ? 'desc' : 'asc'; ?><?php echo $search ? '&search=' . urlencode($search) : ''; ?>" class="sort-icon-phone">Phone Number</a></th>
                                    <th><a href="?page=<?php echo $page; ?>&sort=orderCount&order=<?php echo $sortColumn === 'orderCount' && $sortOrder === 'ASC' ? 'desc' : 'asc'; ?><?php echo $search ? '&search=' . urlencode($search) : ''; ?>" class="sort-icon-orders">Orders</a></th>
                                    <th><a href="?page=<?php echo $page; ?>&sort=createdAt&order=<?php echo $sortColumn === 'createdAt' && $sortOrder === 'ASC' ? 'desc' : 'asc'; ?><?php echo $search ? '&search=' . urlencode($search) : ''; ?>" class="sort-icon-joined">Joined</a></th>
                                    <th>Action</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php if (empty($customers)): ?>
                                    <tr>
                                        <td colspan="8" style="text-align: center;">No customers found.</td>
                                    </tr>
                                <?php else: ?>
                                    <?php foreach ($customers as $customer): ?>
                                        <tr>
                                            <td><input type="checkbox" class="row-checkbox" name="selected_ids[]" value="<?php echo $customer['userId']; ?>"></td>
                                            <td><?php echo htmlspecialchars($customer['userId']); ?></td>
                                            <td>
                                                <div class="text-image">
                                                    <div class="customers-image image">
                                                        <img src="<?php echo htmlspecialchars($customer['userImage'] ?: '/admin/assets/images/default-user.png'); ?>" alt="Customer">
                                                    </div>
                                                    <p class="customers-name text"><?php echo htmlspecialchars($customer['userName']); ?></p>
                                                </div>
                                            </td>
                                            <td><?php echo htmlspecialchars($customer['email']); ?></td>
                                            <td><?php echo htmlspecialchars($customer['phoneNumber']); ?></td>
                                            <td><?php echo $customer['orderCount']; ?> (<?php echo $customer['paystackOrders']; ?> Paystack)</td>
                                            <td><?php echo date('d M, Y', strtotime($customer['createdAt'])); ?></td>
                                            <td>
                                                <div class="table-action">
                                                    <button type="button" title="View" onclick="viewCustomer(<?php echo $customer['userId']; ?>)" <?php echo !isSuperAdmin() && !hasPermission('manage_users') ? 'disabled' : ''; ?>><i class='bx bx-show'></i></button>
                                                    <form method="POST" style="display: inline;">
                                                        <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($_SESSION['csrf_token']); ?>">
                                                        <input type="hidden" name="delete_id" value="<?php echo $customer['userId']; ?>">
                                                        <button type="submit" title="Delete" onclick="return confirm('Are you sure you want to soft delete this customer?');" <?php echo !isSuperAdmin() && !hasPermission('manage_users') ? 'disabled' : ''; ?>><i class='bx bx-trash'></i></button>
                                                    </form>
                                                    <a href="edit_customer.php?id=<?php echo $customer['userId']; ?>" title="Edit">
                                                        <button type="button" <?php echo !isSuperAdmin() && !hasPermission('manage_users') ? 'disabled' : ''; ?>><i class='bx bx-edit'></i></button>
                                                    </a>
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
                        <select id="bulk-actions" onchange="handleBulkAction(this.value)">
                            <option value="">Bulk Actions</option>
                            <option value="delete">Delete Selected</option>
                            <option value="send-email">Send Email</option>
                            <option value="archive">Archive Selected</option>
                        </select>
                        <button onclick="applyBulkAction()">Apply</button>
                    </div>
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
    <div id="customer-modal" class="modal" style="display: none;">
        <div class="modal-content">
            <div class="modal-header">
                <h4>Customer Details</h4>
                <button class="close-modal" onclick="closeCustomerModal()">×</button>
            </div>
            <div class="modal-body">
                <p><strong>Username:</strong> <span id="view-userName"></span></p>
                <p><strong>First Name:</strong> <span id="view-firstName"></span></p>
                <p><strong>Second Name:</strong> <span id="view-secondName"></span></p>
                <p><strong>Other Names:</strong> <span id="view-otherNames"></span></p>
                <p><strong>Email:</strong> <span id="view-email"></span></p>
                <p><strong>Phone Number:</strong> <span id="view-phoneNumber"></span></p>
                <p><strong>Country:</strong> <span id="view-country"></span></p>
                <p><strong>Email Notifications:</strong> <span id="view-emailNotifications"></span></p>
                <p><strong>Push Notifications:</strong> <span id="view-pushNotifications"></span></p>
                <p><strong>SMS Notifications:</strong> <span id="view-smsNotifications"></span></p>
                <p><strong>Promo Notifications:</strong> <span id="view-promoNotifications"></span></p>
                <p><strong>Do Not Disturb:</strong> <span id="view-doNotDisturb"></span></p>
                <p><strong>Two-Factor Authentication:</strong> <span id="view-twoFactorEnabled"></span></p>
            </div>
            <div class="modal-footer">
                <a href="#" id="edit-customer-link">Edit Customer</a>
                <button type="button" class="back-btn" onclick="closeCustomerModal()">Close</button>
            </div>
        </div>
    </div>
    <div id="email-modal" class="modal" style="display: none;">
        <div class="modal-content">
            <div class="modal-header">
                <h4>Send Bulk Email</h4>
                <button class="close-modal" onclick="closeEmailModal()">×</button>
            </div>
            <div class="modal-body">
                <div class="input-group">
                    <label for="email-subject-input">Subject</label>
                    <input type="text" id="email-subject-input" placeholder="Enter email subject">
                </div>
                <div class="input-group">
                    <label for="email-body-input">Message</label>
                    <textarea id="email-body-input" placeholder="Enter email message" rows="5"></textarea>
                </div>
            </div>
            <div class="modal-footer">
                <button onclick="sendBulkEmail()">Send</button>
                <button type="button" class="back-btn" onclick="closeEmailModal()">Cancel</button>
            </div>
        </div>
    </div>
    <script>
        const csrfToken = '<?php echo htmlspecialchars($_SESSION['csrf_token']); ?>';

        function toggleSelectAll() {
            const selectAll = document.getElementById('select-all');
            const checkboxes = document.querySelectorAll('.row-checkbox');
            checkboxes.forEach(checkbox => checkbox.checked = selectAll.checked);
        }

        function handleBulkAction(action) {
            if (!action) return;
            const selectedRows = document.querySelectorAll('.row-checkbox:checked');
            if (selectedRows.length === 0) {
                window.showAlert('error', 'Bulk Action', 'No customers selected.');
                document.getElementById('bulk-actions').value = '';
                return;
            }
            if (action === 'send-email') {
                document.getElementById('email-modal').style.display = 'flex';
                return;
            }
            document.getElementById('bulk-action-value').value = action;
            applyBulkAction();
        }

        function applyBulkAction() {
            const action = document.getElementById('bulk-action-value').value;
            if (!action) return;
            if (action === 'delete' && !confirm('Are you sure you want to delete the selected customers? This action cannot be undone.')) {
                return;
            }
            if (action === 'archive' && !confirm('Are you sure you want to archive the selected customers?')) {
                return;
            }
            document.getElementById('bulk-action-form').submit();
        }

        function sendBulkEmail() {
            const subject = document.getElementById('email-subject-input').value;
            const body = document.getElementById('email-body-input').value;
            if (!subject || !body) {
                window.showAlert('error', 'Send Email', 'Subject and message are required.');
                return;
            }
            document.getElementById('email-subject').value = subject;
            document.getElementById('email-body').value = body;
            document.getElementById('bulk-action-value').value = 'send-email';
            document.getElementById('bulk-action-form').submit();
        }

        function exportToCSV() {
            window.location.href = `customers.php?export=csv<?php echo $search ? '&search=' . urlencode($search) : ''; ?>&sort=<?php echo $sortColumn; ?>&order=<?php echo strtolower($sortOrder); ?>&_csrf=${csrfToken}`;
        }

        function changePage(page) {
            if (page < 1 || page > <?php echo $totalPages; ?>) return;
            const search = document.getElementById('search-input').value;
            const sort = '<?php echo $sortColumn; ?>';
            const order = '<?php echo strtolower($sortOrder); ?>';
            window.location.href = `customers.php?page=${page}${search ? '&search=' + encodeURIComponent(search) : ''}&sort=${sort}&order=${order}&_csrf=${csrfToken}`;
        }

        document.getElementById('search-input').addEventListener('keypress', function(e) {
            if (e.key === 'Enter') {
                const search = this.value;
                const sort = '<?php echo $sortColumn; ?>';
                const order = '<?php echo strtolower($sortOrder); ?>';
                window.location.href = `customers.php?page=1${search ? '&search=' + encodeURIComponent(search) : ''}&sort=${sort}&order=${order}&_csrf=${csrfToken}`;
            }
        });

        function viewCustomer(id) {
            fetch(`customers.php?action=view&id=${id}&_csrf=${csrfToken}`, {
                headers: { 'X-CSRF-Token': csrfToken }
            })
                .then(response => {
                    if (!response.ok) throw new Error(response.status === 403 ? 'Permission denied' : 'Failed to fetch customer details.');
                    return response.json();
                })
                .then(data => {
                    document.getElementById('view-userName').textContent = data.userName || 'N/A';
                    document.getElementById('view-firstName').textContent = data.firstName || 'N/A';
                    document.getElementById('view-secondName').textContent = data.secondName || 'N/A';
                    document.getElementById('view-otherNames').textContent = data.otherNames || 'N/A';
                    document.getElementById('view-email').textContent = data.email || 'N/A';
                    document.getElementById('view-phoneNumber').textContent = data.phoneNumber || 'N/A';
                    document.getElementById('view-country').textContent = data.country || 'N/A';
                    document.getElementById('view-emailNotifications').textContent = data.emailNotifications ? 'Enabled' : 'Disabled';
                    document.getElementById('view-pushNotifications').textContent = data.pushNotifications ? 'Enabled' : 'Disabled';
                    document.getElementById('view-smsNotifications').textContent = data.smsNotifications ? 'Enabled' : 'Disabled';
                    document.getElementById('view-promoNotifications').textContent = data.promoNotifications ? 'Enabled' : 'Disabled';
                    document.getElementById('view-doNotDisturb').textContent = data.doNotDisturb ? 'Enabled' : 'Disabled';
                    document.getElementById('view-twoFactorEnabled').textContent = data.twoFactorEnabled ? 'Enabled' : 'Disabled';
                    document.getElementById('edit-customer-link').href = `edit_customer.php?id=${data.userId}&_csrf=${csrfToken}`;
                    document.getElementById('customer-modal').style.display = 'flex';
                })
                .catch(error => window.showAlert('error', 'View Customer', error.message));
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

        function closeCustomerModal() {
            document.getElementById('customer-modal').style.display = 'none';
        }

        function closeEmailModal() {
            document.getElementById('email-modal').style.display = 'none';
            document.getElementById('bulk-actions').value = '';
        }

        function toggleDropdown(element) {
            const dropdownMenu = element.nextElementSibling;
            dropdownMenu.style.display = dropdownMenu.style.display === 'none' ? 'block' : 'none';
        }

        document.addEventListener('DOMContentLoaded', () => {
            document.getElementById('bulk-actions').addEventListener('change', () => handleBulkAction(document.getElementById('bulk-actions').value));
        });
    </script>
</body>
</html>