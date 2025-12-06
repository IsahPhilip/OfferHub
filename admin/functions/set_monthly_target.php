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
$target_amount = isset($input['target_amount']) ? floatval($input['target_amount']) : 0;

if (!$month || !preg_match('/^\d{4}-\d{2}$/', $month)) {
    echo json_encode(['success' => false, 'error' => 'Invalid month format']);
    exit;
}
if ($target_amount < 0) {
    echo json_encode(['success' => false, 'error' => 'Target amount must be non-negative']);
    exit;
}

// Check if target exists for the month
$query = "SELECT targetId FROM monthly_targets WHERE month = ?";
$stmt = mysqli_prepare($conn, $query);
mysqli_stmt_bind_param($stmt, 's', $month);
mysqli_stmt_execute($stmt);
$result = mysqli_stmt_get_result($stmt);
$existing_target = mysqli_fetch_assoc($result);
mysqli_stmt_close($stmt);

try {
    $action = $existing_target ? 'edit_target' : 'set_target';
    if ($existing_target) {
        // Update existing target
        $query = "UPDATE monthly_targets SET target_amount = ?, updatedAt = NOW() WHERE targetId = ?";
        $stmt = mysqli_prepare($conn, $query);
        mysqli_stmt_bind_param($stmt, 'di', $target_amount, $existing_target['targetId']);
    } else {
        // Insert new target
        $query = "INSERT INTO monthly_targets (month, target_amount, achieved_amount, createdAt) VALUES (?, ?, 0, NOW())";
        $stmt = mysqli_prepare($conn, $query);
        mysqli_stmt_bind_param($stmt, 'sd', $month, $target_amount);
    }

    if (!mysqli_stmt_execute($stmt)) {
        throw new Exception("Failed to save target: " . mysqli_error($conn));
    }
    mysqli_stmt_close($stmt);

    // Log the activity
    $log_query = "INSERT INTO audit_logs (adminId, action, resource, createdAt) VALUES (?, ?, ?, NOW())";
    $stmt = mysqli_prepare($conn, $log_query);
    $resource = "monthly_targets: $month";
    mysqli_stmt_bind_param($stmt, 'iss', $_SESSION['admin_id'], $action, $resource);
    mysqli_stmt_execute($stmt);
    mysqli_stmt_close($stmt);

    // Clear APCu cache
    if (extension_loaded('apcu')) {
        apcu_clear_cache();
        error_log("Cache cleared after $action by admin ID {$_SESSION['admin_id']}");
    }

    echo json_encode(['success' => true]);
} catch (Exception $e) {
    error_log("set_monthly_target error: " . $e->getMessage());
    echo json_encode(['success' => false, 'error' => $e->getMessage()]);
}

mysqli_close($conn);
?>