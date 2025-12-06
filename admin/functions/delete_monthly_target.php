<?php
session_start();
require_once __DIR__ . '/../../config/config.php';
require_once __DIR__ . '/../middleware/auth.php';
require_once __DIR__ . '/../functions/permissions.php';

// Set response headers
header('Content-Type: application/json');

// Check permissions
if (!isSuperAdmin() && !hasPermission('manage_site_settings')) {
    echo json_encode(['success' => false, 'error' => 'Permission denied']);
    exit;
}

// Validate CSRF token
$input = json_decode(file_get_contents('php://input'), true);
if (!isset($input['csrf_token']) || $input['csrf_token'] !== $_SESSION['csrf_token']) {
    echo json_encode(['success' => false, 'error' => 'Invalid CSRF token']);
    exit;
}

// Validate input
$month = isset($input['month']) ? trim($input['month']) : '';
if (!$month || !preg_match('/^\d{4}-\d{2}$/', $month)) {
    echo json_encode(['success' => false, 'error' => 'Invalid month format']);
    exit;
}

try {
    // Check if target exists
    $query = "SELECT targetId FROM monthly_targets WHERE month = ?";
    $stmt = mysqli_prepare($conn, $query);
    mysqli_stmt_bind_param($stmt, 's', $month);
    mysqli_stmt_execute($stmt);
    $result = mysqli_stmt_get_result($stmt);
    $existing_target = mysqli_fetch_assoc($result);
    mysqli_stmt_close($stmt);

    if (!$existing_target) {
        echo json_encode(['success' => false, 'error' => 'No target found for the specified month']);
        exit;
    }

    // Delete the target
    $query = "DELETE FROM monthly_targets WHERE targetId = ?";
    $stmt = mysqli_prepare($conn, $query);
    mysqli_stmt_bind_param($stmt, 'i', $existing_target['targetId']);
    if (!mysqli_stmt_execute($stmt)) {
        throw new Exception("Failed to delete target: " . mysqli_error($conn));
    }
    mysqli_stmt_close($stmt);

    // Log the activity
    $log_query = "INSERT INTO audit_logs (adminId, action, resource, createdAt) VALUES (?, 'delete_target', ?, NOW())";
    $stmt = mysqli_prepare($conn, $log_query);
    $resource = "monthly_targets: $month";
    mysqli_stmt_bind_param($stmt, 'is', $_SESSION['admin_id'], $resource);
    mysqli_stmt_execute($stmt);
    mysqli_stmt_close($stmt);

    // Clear APCu cache
    if (extension_loaded('apcu')) {
        apcu_clear_cache();
        error_log("Cache cleared after delete_target by admin ID {$_SESSION['admin_id']}");
    }

    echo json_encode(['success' => true]);
} catch (Exception $e) {
    error_log("delete_monthly_target error: " . $e->getMessage());
    echo json_encode(['success' => false, 'error' => $e->getMessage()]);
}

mysqli_close($conn);
?>