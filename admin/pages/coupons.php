<?php
session_start();
require_once __DIR__ . '/../middleware/auth.php';
require_once __DIR__ . '/../functions/permissions.php';
require_once __DIR__ . '/../../functions/alert_helper.php';
require_once __DIR__ . '/../../config/config.php';

// Restrict to users with manage_coupons permission
requirePermission('manage_coupons');

global $conn;

// Metrics calculations
$metrics = [
    'all' => 0,
    'redeemed' => 0,
    'available' => 0,
    'expired' => 0
];

// All Coupons
$query = "SELECT COUNT(*) as total FROM coupons";
$result = mysqli_query($conn, $query);
$metrics['all'] = mysqli_fetch_assoc($result)['total'];
mysqli_free_result($result);

// Redeemed Coupons (count distinct coupons in user_coupons)
$query = "SELECT COUNT(DISTINCT couponId) as total FROM user_coupons";
$result = mysqli_query($conn, $query);
$metrics['redeemed'] = mysqli_fetch_assoc($result)['total'];
mysqli_free_result($result);

// Available Coupons (is_active = 1 and expiry_date > NOW())
$query = "SELECT COUNT(*) as total FROM coupons WHERE is_active = 1 AND expiry_date > NOW()";
$result = mysqli_query($conn, $query);
$metrics['available'] = mysqli_fetch_assoc($result)['total'];
mysqli_free_result($result);

// Expired Coupons (expiry_date <= NOW())
$query = "SELECT COUNT(*) as total FROM coupons WHERE expiry_date <= NOW()";
$result = mysqli_query($conn, $query);
$metrics['expired'] = mysqli_fetch_assoc($result)['total'];
mysqli_free_result($result);

// Handle assigning coupon to user
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['assign_coupon']) && verifyCsrfToken($_POST['csrf_token'])) {
    if (!isSuperAdmin() && (!hasPermission('manage_coupons') || !hasPermission('manage_users'))) {
        $logQuery = "INSERT INTO audit_logs (adminId, action, resource, ip, createdAt) VALUES (?, 'permission_denied_assign_coupon', 'coupons', ?, NOW())";
        $stmt = mysqli_prepare($conn, $logQuery);
        $ip = $_SERVER['REMOTE_ADDR'];
        mysqli_stmt_bind_param($stmt, 'is', $_SESSION['admin_id'], $ip);
        mysqli_stmt_execute($stmt);
        mysqli_stmt_close($stmt);
        setAlert('error', 'Permission Denied', 'You do not have permission to assign coupons to users.');
        header('Location: coupons.php?page=' . $page . ($search ? '&search=' . urlencode($search) : '') . ($sortColumn ? '&sort=' . $sortColumn . '&order=' . strtolower($sortOrder) : ''));
        exit;
    }
    try {
        $coupon_id = (int)($_POST['coupon_id'] ?? 0);
        $user_id = (int)($_POST['user_id'] ?? 0);

        // Validate inputs
        if ($coupon_id <= 0) {
            throw new Exception('Invalid coupon ID.');
        }
        if ($user_id <= 0) {
            throw new Exception('Invalid user ID.');
        }

        // Check if coupon exists and is active
        $query = "SELECT couponId FROM coupons WHERE couponId = ? AND is_active = 1";
        $stmt = mysqli_prepare($conn, $query);
        mysqli_stmt_bind_param($stmt, 'i', $coupon_id);
        mysqli_stmt_execute($stmt);
        $result = mysqli_stmt_get_result($stmt);
        if (mysqli_num_rows($result) === 0) {
            throw new Exception('Coupon does not exist or is inactive.');
        }
        mysqli_stmt_close($stmt);

        // Check if user exists
        $query = "SELECT userId FROM users WHERE userId = ?";
        $stmt = mysqli_prepare($conn, $query);
        mysqli_stmt_bind_param($stmt, 'i', $user_id);
        mysqli_stmt_execute($stmt);
        $result = mysqli_stmt_get_result($stmt);
        if (mysqli_num_rows($result) === 0) {
            throw new Exception('User does not exist.');
        }
        mysqli_stmt_close($stmt);

        // Check if already assigned
        $query = "SELECT userId FROM user_coupons WHERE userId = ? AND couponId = ?";
        $stmt = mysqli_prepare($conn, $query);
        mysqli_stmt_bind_param($stmt, 'ii', $user_id, $coupon_id);
        mysqli_stmt_execute($stmt);
        $result = mysqli_stmt_get_result($stmt);
        if (mysqli_num_rows($result) > 0) {
            throw new Exception('Coupon already assigned to this user.');
        }
        mysqli_stmt_close($stmt);

        // Assign coupon
        $query = "INSERT INTO user_coupons (userId, couponId, assignedAt) VALUES (?, ?, NOW())";
        $stmt = mysqli_prepare($conn, $query);
        mysqli_stmt_bind_param($stmt, 'ii', $user_id, $coupon_id);
        if (!mysqli_stmt_execute($stmt)) {
            throw new Exception('Failed to assign coupon.');
        }
        mysqli_stmt_close($stmt);

        // Log action
        $logQuery = "INSERT INTO audit_logs (adminId, action, resource, ip, createdAt) VALUES (?, 'assign_coupon', ?, ?, NOW())";
        $stmt = mysqli_prepare($conn, $logQuery);
        $ip = $_SERVER['REMOTE_ADDR'];
        $resource = "coupon_{$coupon_id}_user_{$user_id}";
        mysqli_stmt_bind_param($stmt, 'iss', $_SESSION['admin_id'], $resource, $ip);
        mysqli_stmt_execute($stmt);
        mysqli_stmt_close($stmt);

        setAlert('success', 'Coupon Assigned', 'Coupon assigned to user successfully!');
        header('Location: coupons.php');
        exit;
    } catch (Exception $e) {
        setAlert('error', 'Error', $e->getMessage());
    }
}

//Fetch coupons
$query = "SELECT c.couponId, c.code, c.discount, c.is_active, c.expiry_date, b.name AS brand FROM coupons c JOIN brands b ON c.brandId = b.brandId";
$result = mysqli_query($conn, $query);

// Handle individual delete
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['delete_coupon']) && verifyCsrfToken($_POST['csrf_token'])) {
    if (!isSuperAdmin() && !hasPermission('manage_coupons')) {
        $logQuery = "INSERT INTO audit_logs (adminId, action, resource, ip, createdAt) VALUES (?, 'permission_denied_delete_coupon', 'coupons', ?, NOW())";
        $stmt = mysqli_prepare($conn, $logQuery);
        $ip = $_SERVER['REMOTE_ADDR'];
        mysqli_stmt_bind_param($stmt, 'is', $_SESSION['admin_id'], $ip);
        mysqli_stmt_execute($stmt);
        mysqli_stmt_close($stmt);
        setAlert('error', 'Permission Denied', 'You do not have permission to delete coupons.');
        header('Location: coupons.php?page=' . $page . ($search ? '&search=' . urlencode($search) : '') . ($sortColumn ? '&sort=' . $sortColumn . '&order=' . strtolower($sortOrder) : ''));
        exit;
    }
    try {
        $coupon_id = (int)($_POST['delete_id'] ?? 0);
        if ($coupon_id <= 0) {
            throw new Exception('Invalid coupon ID.');
        }
        // Check for associated user_coupons
        $query = "SELECT COUNT(*) as count FROM user_coupons WHERE couponId = ?";
        $stmt = mysqli_prepare($conn, $query);
        mysqli_stmt_bind_param($stmt, 'i', $coupon_id);
        mysqli_stmt_execute($stmt);
        $result = mysqli_fetch_assoc(mysqli_stmt_get_result($stmt));
        mysqli_stmt_close($stmt);
        if ($result['count'] > 0) {
            throw new Exception('Cannot delete coupon with assigned users.');
        }
        // Soft delete
        $query = "UPDATE coupons SET deletedAt = NOW() WHERE couponId = ?";
        $stmt = mysqli_prepare($conn, $query);
        mysqli_stmt_bind_param($stmt, 'i', $coupon_id);
        if (!mysqli_stmt_execute($stmt)) {
            throw new Exception('Failed to delete coupon.');
        }
        mysqli_stmt_close($stmt);

        // Log action
        $logQuery = "INSERT INTO audit_logs (adminId, action, resource, ip, createdAt) VALUES (?, 'delete_coupon', ?, ?, NOW())";
        $stmt = mysqli_prepare($conn, $logQuery);
        $ip = $_SERVER['REMOTE_ADDR'];
        $resource = "coupon_{$coupon_id}";
        mysqli_stmt_bind_param($stmt, 'iss', $_SESSION['admin_id'], $resource, $ip);
        mysqli_stmt_execute($stmt);
        mysqli_stmt_close($stmt);

        setAlert('success', 'Coupon Deleted', 'Coupon has been soft deleted.');
    } catch (Exception $e) {
        setAlert('error', 'Error', $e->getMessage());
    }
    header('Location: coupons.php?page=' . $page . ($search ? '&search=' . urlencode($search) : '') . ($sortColumn ? '&sort=' . $sortColumn . '&order=' . strtolower($sortOrder) : ''));
    exit;
}

// Handle bulk action
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'bulk' && verifyCsrfToken($_POST['csrf_token'])) {
    if (!isSuperAdmin() && !hasPermission('manage_coupons')) {
        setAlert('error', 'Permission Denied', 'You do not have permission to manage coupons.');
        header('Location: coupons.php?page=' . $page . ($search ? '&search=' . urlencode($search) : '') . ($sortColumn ? '&sort=' . $sortColumn . '&order=' . strtolower($sortOrder) : ''));
        exit;
    }
    try {
        $bulkAction = $_POST['bulk_action'] ?? '';
        $couponIds = array_map('intval', $_POST['coupon_ids'] ?? []);
        if (empty($couponIds)) {
            throw new Exception('No coupons selected.');
        }
        $placeholders = implode(',', array_fill(0, count($couponIds), '?'));
        $ip = $_SERVER['REMOTE_ADDR'];

        switch ($bulkAction) {
            case 'delete':
                // Check for associated user_coupons
                $query = "SELECT COUNT(*) as count FROM user_coupons WHERE couponId IN ($placeholders)";
                $stmt = mysqli_prepare($conn, $query);
                mysqli_stmt_bind_param($stmt, str_repeat('i', count($couponIds)), ...$couponIds);
                mysqli_stmt_execute($stmt);
                $result = mysqli_fetch_assoc(mysqli_stmt_get_result($stmt));
                mysqli_stmt_close($stmt);
                if ($result['count'] > 0) {
                    throw new Exception('Cannot delete coupons with assigned users.');
                }
                // Soft delete
                $query = "UPDATE coupons SET deletedAt = NOW() WHERE couponId IN ($placeholders)";
                $stmt = mysqli_prepare($conn, $query);
                mysqli_stmt_bind_param($stmt, str_repeat('i', count($couponIds)), ...$couponIds);
                mysqli_stmt_execute($stmt);
                mysqli_stmt_close($stmt);

                // Log action
                $logQuery = "INSERT INTO audit_logs (adminId, action, resource, ip, createdAt) VALUES (?, 'delete_coupons', ?, ?, NOW())";
                $stmt = mysqli_prepare($conn, $logQuery);
                $resource = 'coupons_' . implode(',', $couponIds);
                mysqli_stmt_bind_param($stmt, 'iss', $_SESSION['admin_id'], $resource, $ip);
                mysqli_stmt_execute($stmt);
                mysqli_stmt_close($stmt);

                setAlert('success', 'Coupons Deleted', 'Selected coupons have been soft deleted.');
                break;

            case 'archive':
                // Archive by setting is_active = 0
                $query = "UPDATE coupons SET is_active = 0 WHERE couponId IN ($placeholders) AND deletedAt IS NULL";
                $stmt = mysqli_prepare($conn, $query);
                mysqli_stmt_bind_param($stmt, str_repeat('i', count($couponIds)), ...$couponIds);
                mysqli_stmt_execute($stmt);
                mysqli_stmt_close($stmt);

                // Log action
                $logQuery = "INSERT INTO audit_logs (adminId, action, resource, ip, createdAt) VALUES (?, 'archive_coupons', ?, ?, NOW())";
                $stmt = mysqli_prepare($conn, $logQuery);
                $resource = 'coupons_' . implode(',', $couponIds);
                mysqli_stmt_bind_param($stmt, 'iss', $_SESSION['admin_id'], $resource, $ip);
                mysqli_stmt_execute($stmt);
                mysqli_stmt_close($stmt);

                setAlert('success', 'Coupons Archived', 'Selected coupons have been archived.');
                break;

            case 'activate':
                // Activate by setting is_active = 1
                $query = "UPDATE coupons SET is_active = 1 WHERE couponId IN ($placeholders) AND deletedAt IS NULL";
                $stmt = mysqli_prepare($conn, $query);
                mysqli_stmt_bind_param($stmt, str_repeat('i', count($couponIds)), ...$couponIds);
                mysqli_stmt_execute($stmt);
                mysqli_stmt_close($stmt);

                // Log action
                $logQuery = "INSERT INTO audit_logs (adminId, action, resource, ip, createdAt) VALUES (?, 'activate_coupons', ?, ?, NOW())";
                $stmt = mysqli_prepare($conn, $logQuery);
                $resource = 'coupons_' . implode(',', $couponIds);
                mysqli_stmt_bind_param($stmt, 'iss', $_SESSION['admin_id'], $resource, $ip);
                mysqli_stmt_execute($stmt);
                mysqli_stmt_close($stmt);

                setAlert('success', 'Coupons Activated', 'Selected coupons have been activated.');
                break;

            case 'deactivate':
                // Deactivate by setting is_active = 0
                $query = "UPDATE coupons SET is_active = 0 WHERE couponId IN ($placeholders) AND deletedAt IS NULL";
                $stmt = mysqli_prepare($conn, $query);
                mysqli_stmt_bind_param($stmt, str_repeat('i', count($couponIds)), ...$couponIds);
                mysqli_stmt_execute($stmt);
                mysqli_stmt_close($stmt);

                // Log action
                $logQuery = "INSERT INTO audit_logs (adminId, action, resource, ip, createdAt) VALUES (?, 'deactivate_coupons', ?, ?, NOW())";
                $stmt = mysqli_prepare($conn, $logQuery);
                $resource = 'coupons_' . implode(',', $couponIds);
                mysqli_stmt_bind_param($stmt, 'iss', $_SESSION['admin_id'], $resource, $ip);
                mysqli_stmt_execute($stmt);
                mysqli_stmt_close($stmt);

                setAlert('success', 'Coupons Deactivated', 'Selected coupons have been deactivated.');
                break;

            case 'extend':
                // Extend expiry date
                $newExpiryDate = $_POST['extend_expiry_date'] ?? '';
                if (empty($newExpiryDate) || !strtotime($newExpiryDate) || strtotime($newExpiryDate) <= time()) {
                    throw new Exception('Invalid or past expiry date provided.');
                }
                $query = "UPDATE coupons SET expiry_date = ? WHERE couponId IN ($placeholders) AND deletedAt IS NULL";
                $stmt = mysqli_prepare($conn, $query);
                $bindParams = array_merge([$newExpiryDate], $couponIds);
                mysqli_stmt_bind_param($stmt, 's' . str_repeat('i', count($couponIds)), ...$bindParams);
                mysqli_stmt_execute($stmt);
                mysqli_stmt_close($stmt);

                // Log action
                $logQuery = "INSERT INTO audit_logs (adminId, action, resource, ip, createdAt) VALUES (?, 'extend_expiry_coupons', ?, ?, NOW())";
                $stmt = mysqli_prepare($conn, $logQuery);
                $resource = 'coupons_' . implode(',', $couponIds);
                mysqli_stmt_bind_param($stmt, 'iss', $_SESSION['admin_id'], $resource, $ip);
                mysqli_stmt_execute($stmt);
                mysqli_stmt_close($stmt);

                setAlert('success', 'Expiry Extended', 'Selected coupons\' expiry dates have been extended.');
                break;

            case 'export':
                if (!isSuperAdmin() && !hasPermission('export_data')) {
                    throw new Exception('Permission denied: You cannot export data.');
                }
                // Fetch selected coupons
                $query = "
                    SELECT c.couponId, c.code, c.discount, c.is_active, c.expiry_date, b.name AS brand
                    FROM coupons c
                    LEFT JOIN brands b ON c.brandId = b.brandId
                    WHERE c.couponId IN ($placeholders) AND c.deletedAt IS NULL
                ";
                $stmt = mysqli_prepare($conn, $query);
                mysqli_stmt_bind_param($stmt, str_repeat('i', count($couponIds)), ...$couponIds);
                mysqli_stmt_execute($stmt);
                $result = mysqli_stmt_get_result($stmt);
                $coupons = mysqli_fetch_all($result, MYSQLI_ASSOC);
                mysqli_stmt_close($stmt);

                // Log action
                $logQuery = "INSERT INTO audit_logs (adminId, action, resource, ip, createdAt) VALUES (?, 'export_coupons', ?, ?, NOW())";
                $stmt = mysqli_prepare($conn, $logQuery);
                $resource = 'coupons_' . implode(',', $couponIds);
                mysqli_stmt_bind_param($stmt, 'iss', $_SESSION['admin_id'], $resource, $ip);
                mysqli_stmt_execute($stmt);
                mysqli_stmt_close($stmt);

                // Generate CSV
                header('Content-Type: text/csv');
                header('Content-Disposition: attachment; filename="selected_coupons.csv"');
                $output = fopen('php://output', 'w');
                fputcsv($output, ['Coupon ID', 'Code', 'Discount', 'Brand', 'Active', 'Expiry Date']);
                foreach ($coupons as $coupon) {
                    fputcsv($output, [
                        $coupon['couponId'],
                        $coupon['code'],
                        $coupon['discount'] . '%',
                        $coupon['brand'] ?? 'No Brand',
                        $coupon['is_active'] ? 'Yes' : 'No',
                        date('d M, Y H:i', strtotime($coupon['expiry_date']))
                    ]);
                }
                fclose($output);
                exit;

            case 'send-email':
                if (!isSuperAdmin() && !hasPermission('manage_emails')) {
                    throw new Exception('Permission denied: You cannot send emails.');
                }
                // Fetch selected coupons
                $query = "
                    SELECT c.couponId, c.code, c.discount, b.name AS brand
                    FROM coupons c
                    LEFT JOIN brands b ON c.brandId = b.brandId
                    WHERE c.couponId IN ($placeholders) AND c.deletedAt IS NULL
                ";
                $stmt = mysqli_prepare($conn, $query);
                mysqli_stmt_bind_param($stmt, str_repeat('i', count($couponIds)), ...$couponIds);
                mysqli_stmt_execute($stmt);
                $result = mysqli_stmt_get_result($stmt);
                $coupons = mysqli_fetch_all($result, MYSQLI_ASSOC);
                mysqli_stmt_close($stmt);

                // Fetch users with assigned coupons
                $query = "
                    SELECT DISTINCT u.userId, u.email, u.userName
                    FROM user_coupons uc
                    JOIN users u ON uc.userId = u.userId
                    WHERE uc.couponId IN ($placeholders) AND u.status = 'Active'
                ";
                $stmt = mysqli_prepare($conn, $query);
                mysqli_stmt_bind_param($stmt, str_repeat('i', count($couponIds)), ...$couponIds);
                mysqli_stmt_execute($stmt);
                $result = mysqli_stmt_get_result($stmt);
                $users = mysqli_fetch_all($result, MYSQLI_ASSOC);
                mysqli_stmt_close($stmt);

                if (empty($users)) {
                    throw new Exception('No active users are assigned to these coupons.');
                }

                // Mock email sending (replace with actual email integration if available)
                foreach ($users as $user) {
                    $userCoupons = array_filter($coupons, function($coupon) use ($user, $conn) {
                        $query = "SELECT 1 FROM user_coupons WHERE userId = ? AND couponId = ?";
                        $stmt = mysqli_prepare($conn, $query);
                        mysqli_stmt_bind_param($stmt, 'ii', $user['userId'], $coupon['couponId']);
                        mysqli_stmt_execute($stmt);
                        $exists = mysqli_stmt_get_result($stmt)->num_rows > 0;
                        mysqli_stmt_close($stmt);
                        return $exists;
                    });
                    if (empty($userCoupons)) continue;

                    $subject = "Your OfferHub Coupon Details";
                    $message = "Dear " . htmlspecialchars($user['userName']) . ",\n\n";
                    $message .= "Here are your assigned coupons:\n";
                    foreach ($userCoupons as $coupon) {
                        $message .= "- Code: " . htmlspecialchars($coupon['code']) . "\n";
                        $message .= "  Discount: " . htmlspecialchars($coupon['discount']) . "%\n";
                        $message .= "  Brand: " . htmlspecialchars($coupon['brand'] ?? 'No Brand') . "\n";
                    }
                    $message .= "\nVisit OfferHub to redeem your coupons!\n";
                    $message .= "Best regards,\nOfferHub Team";

                    // Mock email function (replace with actual mailer, e.g., PHPMailer)
                    error_log("Mock email sent to {$user['email']}:\nSubject: $subject\n$message\n");
                    // Example with PHPMailer (uncomment if integrated):
                    /*
                    $mail = new PHPMailer(true);
                    $mail->setFrom('no-reply@offerhub.com', 'OfferHub');
                    $mail->addAddress($user['email'], $user['userName']);
                    $mail->Subject = $subject;
                    $mail->Body = nl2br($message);
                    $mail->send();
                    */
                }

                // Log action
                $logQuery = "INSERT INTO audit_logs (adminId, action, resource, ip, createdAt) VALUES (?, 'send_email_coupons', ?, ?, NOW())";
                $stmt = mysqli_prepare($conn, $logQuery);
                $resource = 'coupons_' . implode(',', $couponIds);
                mysqli_stmt_bind_param($stmt, 'iss', $_SESSION['admin_id'], $resource, $ip);
                mysqli_stmt_execute($stmt);
                mysqli_stmt_close($stmt);

                setAlert('success', 'Emails Sent', 'Coupon details have been emailed to assigned users.');
                break;

            default:
                throw new Exception('Invalid bulk action.');
        }
    } catch (Exception $e) {
        setAlert('error', 'Error', $e->getMessage());
    }
    if ($bulkAction !== 'export') {
        header('Location: coupons.php?page=' . $page . ($search ? '&search=' . urlencode($search) : '') . ($sortColumn ? '&sort=' . $sortColumn . '&order=' . strtolower($sortOrder) : ''));
        exit;
    }
}

// Handle inline editing
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['inline_edit']) && verifyCsrfToken($_POST['csrf_token'])) {
    try {
        $couponId = (int)($_POST['couponId'] ?? 0);
        $field = mysqli_real_escape_string($conn, $_POST['field'] ?? '');
        $value = mysqli_real_escape_string($conn, trim($_POST['value'] ?? ''));

        $validFields = ['code', 'discount', 'brand', 'expiry_date'];
        if (!in_array($field, $validFields)) {
            throw new Exception('Invalid field.');
        }

        if ($field !== 'brand' && !isSuperAdmin() && !hasPermission('manage_coupons')) {
            throw new Exception('Permission denied: You cannot edit coupon details.');
        }
        if ($field === 'brand' && !isSuperAdmin() && !hasPermission('manage_brands')) {
            throw new Exception('Permission denied: You cannot edit brand details.');
        }

        // Validate inputs
        if ($field === 'code' && (empty($value) || strlen($value) > 50)) {
            throw new Exception('Coupon code must be 1-50 characters.');
        }
        if ($field === 'discount' && (!is_numeric($value) || $value < 0 || $value > 100)) {
            throw new Exception('Discount must be a number between 0 and 100.');
        }
        if ($field === 'brand') {
            $query = "SELECT brandId FROM brands WHERE name = ? AND deletedAt IS NULL";
            $stmt = mysqli_prepare($conn, $query);
            mysqli_stmt_bind_param($stmt, 's', $value);
            mysqli_stmt_execute($stmt);
            $result = mysqli_stmt_get_result($stmt);
            if (mysqli_num_rows($result) === 0) {
                throw new Exception('Invalid brand name.');
            }
            $brandId = mysqli_fetch_assoc($result)['brandId'];
            mysqli_stmt_close($stmt);
            $field = 'brandId';
            $value = $brandId;
        }
        if ($field === 'expiry_date' && !strtotime($value)) {
            throw new Exception('Invalid date format.');
        }

        // Update coupon
        $query = "UPDATE coupons SET $field = ? WHERE couponId = ? AND deletedAt IS NULL";
        $stmt = mysqli_prepare($conn, $query);
        mysqli_stmt_bind_param($stmt, 'si', $value, $couponId);
        mysqli_stmt_execute($stmt);
        mysqli_stmt_close($stmt);

        // Log action
        $logQuery = "INSERT INTO audit_logs (adminId, action, resource, ip, createdAt) VALUES (?, 'edit_coupon', ?, ?, NOW())";
        $stmt = mysqli_prepare($conn, $logQuery);
        $ip = $_SERVER['REMOTE_ADDR'];
        $resource = "coupon_{$couponId}_{$field}";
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
        header('Location: coupons.php?page=' . $page . ($search ? '&search=' . urlencode($search) : '') . ($sortColumn ? '&sort=' . $sortColumn . '&order=' . strtolower($sortOrder) : ''));
        exit;
    }
    // Fetch all coupons
    $query = "
        SELECT c.couponId, c.code, c.discount, c.is_active, c.expiry_date, b.name AS brand
        FROM coupons c
        LEFT JOIN brands b ON c.brandId = b.brandId
        ORDER BY c.createdAt DESC
    ";
    $result = mysqli_query($conn, $query);
    $coupons = mysqli_fetch_all($result, MYSQLI_ASSOC);
    mysqli_free_result($result);

    // Set headers for CSV download
    header('Content-Type: text/csv');
    header('Content-Disposition: attachment; filename="coupons.csv"');

    // Output CSV data
    $output = fopen('php://output', 'w');
    fputcsv($output, ['Coupon ID', 'Code', 'Discount', 'Brand', 'Active', 'Expiry Date']);
    foreach ($coupons as $coupon) {
        fputcsv($output, [
            $coupon['couponId'],
            $coupon['code'],
            $coupon['discount'] . '%',
            $coupon['brand'] ?? 'No Brand',
            $coupon['is_active'] ? 'Yes' : 'No',
            date('d M, Y H:i', strtotime($coupon['expiry_date']))
        ]);
    }
    fclose($output);
    exit;
}

$page = isset($_GET['page']) && is_numeric($_GET['page']) ? max(1, intval($_GET['page'])) : 1;
$limit = 10;
$offset = ($page - 1) * $limit;
$search = isset($_GET['search']) ? mysqli_real_escape_string($conn, trim($_GET['search'])) : '';
$sortColumn = isset($_GET['sort']) ? $_GET['sort'] : 'createdAt';
$sortOrder = isset($_GET['order']) && $_GET['order'] === 'asc' ? 'ASC' : 'DESC';
$validColumns = ['couponId', 'code', 'discount', 'brand', 'is_active', 'expiry_date'];
$sortColumn = in_array($sortColumn, $validColumns) ? $sortColumn : 'createdAt';

$where = $search ? "AND (c.code LIKE ? OR b.name LIKE ?)" : '';
$query = "
    SELECT c.couponId, c.code, c.discount, c.is_active, c.expiry_date, b.name AS brand
    FROM coupons c
    JOIN brands b ON c.brandId = b.brandId
    WHERE c.deletedAt IS NULL $where
    ORDER BY $sortColumn $sortOrder
    LIMIT ? OFFSET ?
";
$stmt = mysqli_prepare($conn, $query);
if ($search) {
    $searchLike = '%' . $search . '%';
    mysqli_stmt_bind_param($stmt, 'ssii', $searchLike, $searchLike, $limit, $offset);
} else {
    mysqli_stmt_bind_param($stmt, 'ii', $limit, $offset);
}
mysqli_stmt_execute($stmt);
$result = mysqli_stmt_get_result($stmt);
$coupons = mysqli_fetch_all($result, MYSQLI_ASSOC);
mysqli_stmt_close($stmt);

// Total coupons for pagination
$totalCoupons = $search
    ? mysqli_fetch_assoc(mysqli_query($conn, "SELECT COUNT(*) as total FROM coupons c JOIN brands b ON c.brandId = b.brandId WHERE c.deletedAt IS NULL AND (c.code LIKE '%$search%' OR b.name LIKE '%$search%')"))['total']
    : mysqli_fetch_assoc(mysqli_query($conn, "SELECT COUNT(*) as total FROM coupons WHERE deletedAt IS NULL"))['total'];
$totalPages = max(1, ceil($totalCoupons / $limit));

// Ensure the current page is within valid range
if ($page > $totalPages) {
    $page = $totalPages;
    $offset = ($page - 1) * $limit;
    $query = "
        SELECT c.couponId, c.code, c.discount, c.is_active, c.expiry_date, b.name AS brand
        FROM coupons c
        JOIN brands b ON c.brandId = b.brandId
        WHERE c.deletedAt IS NULL $where
        ORDER BY $sortColumn $sortOrder
        LIMIT ? OFFSET ?
    ";
    $stmt = mysqli_prepare($conn, $query);
    if ($search) {
        $searchLike = '%' . $search . '%';
        mysqli_stmt_bind_param($stmt, 'ssii', $searchLike, $searchLike, $limit, $offset);
    } else {
        mysqli_stmt_bind_param($stmt, 'ii', $limit, $offset);
    }
    mysqli_stmt_execute($stmt);
    $result = mysqli_stmt_get_result($stmt);
    $coupons = mysqli_fetch_all($result, MYSQLI_ASSOC);
    mysqli_stmt_close($stmt);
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
        .main-content { height: 1000px; }
        .metric-card-section { height: 15%; margin-top: 4rem; }
        .form-container {
            display: flex;
            gap: 5rem;
            width: 100%;
            padding: 20px;
            border-radius: 8px;
            background: var(--w1);
        }
        .form-container .form-panel { width: 50%; }
        .form-container form {
            display: flex;
            flex-direction: column;
            gap: .5rem;
            width: 100%;
        }
        .form-container .input-group {
            position: relative;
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
        .image-group span { font-size: 13px; color: grey; }
        .form-container .input-group input, .form-container .input-group select {
            flex: 1;
            border-radius: 5px;
            height: 100%;
            border: none;
            outline: none;
        }
        .form-container .input-group select { width: 100%; cursor: pointer; color: var(--w3); }
        .form-container .input-group input:focus { border: none; outline: none; }
        .form-container .input-group:focus-within { border: 1px solid var(--orange); }
        input[type=file], input[type=datetime-local] {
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
        }
        label { font-size: 14px; display: flex; align-items: center; gap: .5rem; cursor: pointer; }
        .checkbox-label { margin-bottom: .35rem; }
        input[type=checkbox] { accent-color: var(--orange); width: 1rem; cursor: pointer; }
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
            background: var(--orange);
            color: var(--w1);
            cursor: pointer;
        }
        .error, .success {
            padding: 10px;
            margin-bottom: 20px;
            border-radius: 5px;
        }
        .error { background: #f8d7da; color: #721c24; }
        .success { background: #d4edda; color: #155724; }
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
                <h1>Coupons</h1>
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
                    <div class="user-profile">
                        <?php
                        $adminQuery = "SELECT adminName, adminImage, role FROM admin WHERE adminId = ?";
                        $stmt = mysqli_prepare($conn, $adminQuery);
                        mysqli_stmt_bind_param($stmt, 'i', $_SESSION['admin_id']);
                        mysqli_stmt_execute($stmt);
                        $admin = mysqli_stmt_get_result($stmt)->fetch_assoc();
                        mysqli_stmt_close($stmt);
                        ?>
                        <img src="<?php echo htmlspecialchars($admin['adminImage'] ?: '/assets/icons/default-admin.png'); ?>" alt="User">
                        <div>
                            <h4><?php echo htmlspecialchars($admin['adminName']); ?></h4>
                            <p><?php echo htmlspecialchars(ucfirst(str_replace('_', ' ', $admin['role']))); ?></p>
                        </div>
                        <i class='bx bx-chevron-down'></i>
                    </div>
                </div>
            </header>
            <div class="metric-card-section">
                <div class="metric-card">
                    <div class="card-header">
                        <h4>All Coupons</h4>
                        <div class="card-icon">
                            <i class='bx bx-gift'></i>
                        </div>
                    </div>
                    <div class="card-body">
                        <h2><?php echo number_format($metrics['all']); ?></h2>
                        <div class="stats">
                            <p class="stats up">+3.5%</p>
                            <strong>from last week</strong>
                        </div>
                    </div>
                </div>
                <div class="metric-card">
                    <div class="card-header">
                        <h4>Redeemed Coupons</h4>
                        <div class="card-icon">
                            <i class='bx bx-check-circle'></i>
                        </div>
                    </div>
                    <div class="card-body">
                        <h2><?php echo number_format($metrics['redeemed']); ?></h2>
                        <div class="stats">
                            <p class="stats down">-2.89%</p>
                            <strong>from last week</strong>
                        </div>
                    </div>
                </div>
                <div class="metric-card">
                    <div class="card-header">
                        <h4>Available Coupons</h4>
                        <div class="card-icon">
                            <i class='bx bx-show'></i>
                        </div>
                    </div>
                    <div class="card-body">
                        <h2><?php echo number_format($metrics['available']); ?></h2>
                        <div class="stats">
                            <p class="stats up">+8.02%</p>
                            <strong>from last week</strong>
                        </div>
                    </div>
                </div>
                <div class="metric-card">
                    <div class="card-header">
                        <h4>Expired Coupons</h4>
                        <div class="card-icon">
                            <i class='bx bx-time-five'></i>
                        </div>
                    </div>
                    <div class="card-body">
                        <h2><?php echo number_format($metrics['expired']); ?></h2>
                        <div class="stats">
                            <p class="stats up">+8.02%</p>
                            <strong>from last week</strong>
                        </div>
                    </div>
                </div>
            </div>
            <div class="table-container">
                <div class="section-header">
                    <h4>Manage Coupons</h4>
                    <div class="table-tools">
                        <div class="searchbar-container">
                            <i class='bx bx-search'></i>
                            <input type="search" placeholder="Search coupons" id="search-input">
                        </div>
                        <button onclick="exportToCSV()">Export to CSV</button>
                        <button onclick="assignCouponModal()">Assign Coupon</button>
                        <a href="add_coupon.php">Add Coupon</a>
                    </div>
                </div>
                <div class="section-body">
                    <form id="bulk-action-form" method="POST">
                        <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($_SESSION['csrf_token']); ?>">
                        <input type="hidden" name="action" value="bulk">
                        <input type="hidden" name="bulk_action" id="bulk-action-value">
                        <table>
                            <thead>
                                <tr>
                                    <th><input type="checkbox" id="select-all" onclick="toggleSelectAll()"></th>
                                    <th>Code <i class='bx bx-expand-vertical' onclick="sortTable(1)"></i></th>
                                    <th>Discount <i class='bx bx-expand-vertical' onclick="sortTable(2)"></i></th>
                                    <th>Brand <i class='bx bx-expand-vertical' onclick="sortTable(3)"></i></th>
                                    <th>Active <i class='bx bx-expand-vertical' onclick="sortTable(4)"></i></th>
                                    <th>Expiry Date <i class='bx bx-expand-vertical' onclick="sortTable(5)"></i></th>
                                    <th>Actions</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php foreach ($coupons as $coupon): ?>
                                    <tr>
                                        <td><input type="checkbox" name="coupon_ids[]" class="row-checkbox" value="<?php echo htmlspecialchars($coupon['couponId']); ?>"></td>
                                        <td contenteditable="<?php echo isSuperAdmin() || hasPermission('manage_coupons') ? 'true' : 'false'; ?>" data-field="code" data-id="<?php echo $coupon['couponId']; ?>">
                                            <?php echo htmlspecialchars($coupon['code']); ?>
                                        </td>
                                        <td contenteditable="<?php echo isSuperAdmin() || hasPermission('manage_coupons') ? 'true' : 'false'; ?>" data-field="discount" data-id="<?php echo $coupon['couponId']; ?>">
                                            <?php echo htmlspecialchars($coupon['discount']); ?>
                                        </td>
                                        <td contenteditable="<?php echo isSuperAdmin() || hasPermission('manage_brands') ? 'true' : 'false'; ?>" data-field="brand" data-id="<?php echo $coupon['couponId']; ?>">
                                            <?php echo htmlspecialchars($coupon['brand']); ?>
                                        </td>
                                        <td><?php echo $coupon['is_active'] ? 'Yes' : 'No'; ?></td>
                                        <td contenteditable="<?php echo isSuperAdmin() || hasPermission('manage_coupons') ? 'true' : 'false'; ?>" data-field="expiry_date" data-id="<?php echo $coupon['couponId']; ?>">
                                            <?php echo date('d M, Y H:i', strtotime($coupon['expiry_date'])); ?>
                                        </td>
                                        <td>
                                            <div class="table-action">
                                                <a href="add_coupon.php?edit=<?php echo htmlspecialchars($coupon['couponId']); ?>" class="edit" title="Edit">
                                                    <button type="button"><i class='bx bx-edit'></i></button>
                                                </a>
                                                <form method="POST" style="display: inline;">
                                                    <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($_SESSION['csrf_token']); ?>">
                                                    <input type="hidden" name="delete_id" value="<?php echo $coupon['couponId']; ?>">
                                                    <button type="submit" name="delete_coupon" title="Delete" onclick="return confirm('Delete this coupon?');" <?php echo !isSuperAdmin() && !hasPermission('manage_coupons') ? 'disabled' : ''; ?>>
                                                        <i class='bx bx-trash'></i>
                                                    </button>
                                                </form>
                                                <button title="Save" type="saveRow" onclick="saveRow(this, <?php echo $coupon['couponId']; ?>)" <?php echo !isSuperAdmin() && !hasPermission('manage_coupons') ? 'disabled' : ''; ?>>
                                                    <i class='bx bx-save'></i>
                                                </button>
                                            </div>
                                        </td>
                                    </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </form>
                </div>
                <div class="section-footer">
                    <div class="bulk-actions">
                        <select id="bulk-actions" onchange="handleBulkAction(this.value)">
                            <option value="">Bulk Actions</option>
                            <option value="delete">Delete Selected</option>
                            <option value="archive">Archive</option>
                            <option value="activate">Activate</option>
                            <option value="deactivate">Deactivate</option>
                            <option value="extend">Extend Expiry</option>
                            <option value="export">Export Selected</option>
                            <option value="send-email">Send Email to Users</option>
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
        <div id="assign-coupon-modal" class="modal" style="display: none;">
            <div class="modal-content">
                <div class="modal-header">
                    <h4>Assign Coupon to User</h4>
                    <button type="button" class="close-modal" onclick="closeAssignCouponModal()">×</button>
                </div>
                <div class="modal-body">
                    <form id="assign-coupon-form" method="POST" onsubmit="return submitAssignCoupon(event)">
                        <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($_SESSION['csrf_token']); ?>">
                        <input type="hidden" name="assign_coupon" value="1">
                        
                        <div class="input-group">
                            <label for="coupon_id">Select Coupon:</label>
                            <select name="coupon_id" id="coupon_id" required>
                                <option value="">Select Coupon</option>
                                <?php
                                $query = "SELECT couponId, code FROM coupons WHERE is_active = 1 AND expiry_date > NOW() ORDER BY code";
                                $result = mysqli_query($conn, $query);
                                while ($coupon = mysqli_fetch_assoc($result)) {
                                    echo "<option value='" . htmlspecialchars($coupon['couponId']) . "'>" . 
                                        htmlspecialchars($coupon['code']) . "</option>";
                                }
                                ?>
                            </select>
                        </div>

                        <div class="input-group">
                            <label for="user_id">Select User:</label>
                            <select name="user_id" id="user_id" required>
                                <option value="">Select User</option>
                                <?php
                                $query = "SELECT userId, userName, email FROM users WHERE status = 'Active' ORDER BY userName";
                                $result = mysqli_query($conn, $query);
                                while ($user = mysqli_fetch_assoc($result)) {
                                    echo "<option value='" . htmlspecialchars($user['userId']) . "'>" . 
                                        htmlspecialchars($user['userName']) . " (" . htmlspecialchars($user['email']) . ")</option>";
                                }
                                ?>
                            </select>
                        </div>

                        <div class="modal-footer">
                            <button type="submit" class="btn-primary">Assign Coupon</button>
                            <button type="button" class="btn-secondary" onclick="closeAssignCouponModal()">Cancel</button>
                        </div>
                    </form>
                </div>
            </div>
        </div>

        <div id="extend-expiry-modal" class="modal" style="display: none;">
            <div class="modal-content">
                <div class="modal-header">
                    <h4>Extend Coupon Expiry Date</h4>
                    <button type="button" class="close-modal" onclick="closeExtendExpiryModal()">×</button>
                </div>
                <div class="modal-body">
                    <form id="extend-expiry-form">
                        <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($_SESSION['csrf_token']); ?>">
                        <input type="hidden" name="action" value="bulk">
                        <input type="hidden" name="bulk_action" value="extend">
                        <div class="input-group">
                            <label for="extend_expiry_date">New Expiry Date:</label>
                            <input type="datetime-local" name="extend_expiry_date" id="extend_expiry_date" required>
                        </div>
                        <div class="modal-footer">
                            <button type="submit" class="btn-primary" onclick="submitExtendExpiry()">Extend</button>
                            <button type="button" class="btn-secondary" onclick="closeExtendExpiryModal()">Cancel</button>
                        </div>
                    </form>
                </div>
            </div>
        </div>
    </div>
    <script>
        function openNotificationModal() {
            document.getElementById('modal').style.display = 'flex';
        }

        function closeNotificationModal() {
            document.getElementById('modal').style.display = 'none';
        }

        function assignCouponModal() {
            document.getElementById('assign-coupon-modal').style.display = 'flex';
        }

        function closeAssignCouponModal() {
            document.getElementById('assign-coupon-modal').style.display = 'none';
            document.getElementById('assign-coupon-form').reset();
        }

        function openExtendExpiryModal() {
            document.getElementById('extend-expiry-modal').style.display = 'flex';
        }

        function closeExtendExpiryModal() {
            document.getElementById('extend-expiry-modal').style.display = 'none';
            document.getElementById('extend-expiry-form').reset();
        }

        function submitAssignCoupon(event) {
            event.preventDefault();
            
            const form = event.target;
            const formData = new FormData(form);

            fetch('coupons.php', {
                method: 'POST',
                body: formData
            })
            .then(response => response.text())
            .then(data => {
                closeAssignCouponModal();
                // Refresh the page to show updated data
                window.location.reload();
            })
            .catch(error => {
                console.error('Error:', error);
                alert('Failed to assign coupon. Please try again.');
            });

            return false;
        }

        function toggleSelectAll() {
            const selectAll = document.getElementById('select-all');
            const checkboxes = document.querySelectorAll('.row-checkbox');
            checkboxes.forEach(checkbox => checkbox.checked = selectAll.checked);
        }

        function handleBulkAction(action) {
            if (!action) {
                document.getElementById('bulk-actions').value = '';
                return;
            }
            const selectedRows = document.querySelectorAll('.row-checkbox:checked');
            if (selectedRows.length === 0) {
                alert('No coupons selected.');
                document.getElementById('bulk-actions').value = '';
                return;
            }
            <?php if (!isSuperAdmin() && !hasPermission('manage_coupons')): ?>
                if (['delete', 'archive', 'activate', 'deactivate', 'extend'].includes(action)) {
                    alert('You do not have permission to manage coupons.');
                    document.getElementById('bulk-actions').value = '';
                    return;
                }
            <?php endif; ?>
            <?php if (!isSuperAdmin() && !hasPermission('manage_emails')): ?>
                if (action === 'send-email') {
                    alert('You do not have permission to send emails.');
                    document.getElementById('bulk-actions').value = '';
                    return;
                }
            <?php endif; ?>
            <?php if (!isSuperAdmin() && !hasPermission('export_data')): ?>
                if (action === 'export') {
                    alert('You do not have permission to export data.');
                    document.getElementById('bulk-actions').value = '';
                    return;
                }
            <?php endif; ?>
            if (action === 'extend') {
                openExtendExpiryModal();
                document.getElementById('bulk-actions').value = '';
                return;
            }
            document.getElementById('bulk-action-value').value = action;
            applyBulkAction();
        }

        function applyBulkAction() {
            const action = document.getElementById('bulk-action-value').value;
            if (['delete', 'archive', 'activate', 'deactivate'].includes(action)) {
                if (!confirm(`Are you sure you want to ${action} the selected coupons?`)) {
                    document.getElementById('bulk-actions').value = '';
                    return;
                }
            }
            document.getElementById('bulk-action-form').submit();
        }

        function changePage(page) {
            if (page < 1 || page > <?php echo $totalPages; ?>) return;
            const search = document.getElementById('search-input').value;
            window.location.href = `coupons.php?page=${page}${search ? '&search=' + encodeURIComponent(search) : ''}<?php echo $sortColumn ? '&sort=' + '$sortColumn' + '&order=' + '$sortOrder' : ''; ?>`;
        }

        document.getElementById('search-input').addEventListener('keypress', function(e) {
            if (e.key === 'Enter') {
                const search = this.value;
                window.location.href = `coupons.php?page=1${search ? '&search=' + encodeURIComponent(search) : ''}<?php echo $sortColumn ? '&sort=' + '$sortColumn' + '&order=' + '$sortOrder' : ''; ?>`;
            }
        });

        function sortTable(column) {
            const columns = ['', 'code', 'discount', 'brand', 'is_active', 'expiry_date'];
            const currentOrder = '<?php echo strtolower($sortOrder); ?>';
            const newOrder = currentOrder === 'desc' ? 'asc' : 'desc';
            const search = document.getElementById('search-input').value;
            window.location.href = `coupons.php?page=1&sort=${columns[column]}&order=${newOrder}${search ? '&search=' + encodeURIComponent(search) : ''}`;
        }

        function exportToCSV() {
            window.location.href = 'coupons.php?export=csv';
        }

        function saveRow(button, couponId) {
            const row = button.closest('tr');
            const fields = {
                code: row.querySelector('[data-field="code"]').textContent.trim(),
                discount: row.querySelector('[data-field="discount"]').textContent.trim(),
                brand: row.querySelector('[data-field="brand"]').textContent.trim(),
                expiry_date: row.querySelector('[data-field="expiry_date"]').textContent.trim()
            };

            for (const [field, value] of Object.entries(fields)) {
                <?php if (!isSuperAdmin()): ?>
                    <?php if (!hasPermission('manage_coupons')): ?>
                        if (['code', 'discount', 'expiry_date'].includes(field)) {
                            alert('You do not have permission to edit coupon details.');
                            continue;
                        }
                    <?php endif; ?>
                    <?php if (!hasPermission('manage_brands')): ?>
                        if (field === 'brand') {
                            alert('You do not have permission to edit brand details.');
                            continue;
                        }
                    <?php endif; ?>
                <?php endif; ?>
                fetch('', {
                    method: 'POST',
                    headers: {
                        'Content-Type': 'application/x-www-form-urlencoded'
                    },
                    body: `inline_edit=true&csrf_token=<?php echo urlencode($_SESSION['csrf_token']); ?>&couponId=${couponId}&field=${field}&value=${encodeURIComponent(value)}`
                })
                    .then(response => response.json())
                    .then(data => {
                        if (data.success) {
                            alert(`Coupon ${field} updated successfully.`);
                        } else {
                            alert(`Failed to update ${field}: ${data.error}`);
                        }
                    })
                    .catch(error => {
                        alert(`Error updating ${field}: ${error.message}`);
                    });
            }
        }
    </script>
</body>
</html>