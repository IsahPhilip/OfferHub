<?php
// Start output buffering to capture any unintended output
ob_start();
session_start();

// Set JSON content type early
header('Content-Type: application/json');

// Include dependencies
try {
    require_once __DIR__ . '/../../config/config.php';
    require_once __DIR__ . '/../middleware/auth.php';
    require_once __DIR__ . '/../functions/permissions.php';
} catch (Exception $e) {
    ob_end_clean();
    http_response_code(500);
    echo json_encode(['error' => 'Failed to load dependencies: ' . $e->getMessage()]);
    exit;
}

// Check if the user is authenticated and is a superadmin
if (!isset($_SESSION['admin_id']) || !isSuperAdmin()) {
    ob_end_clean();
    http_response_code(403);
    echo json_encode(['error' => 'Unauthorized']);
    exit;
}

// Validate CSRF token
if (!isset($_GET['csrf_token']) || !verifyCsrfToken($_GET['csrf_token'])) {
    ob_end_clean();
    http_response_code(403);
    echo json_encode(['error' => 'Invalid CSRF token']);
    exit;
}

// Validate role parameter
$role = filter_var($_GET['role'] ?? '', FILTER_SANITIZE_STRING);
$validRoles = ['superadmin', 'admin', 'editor', 'viewer', 'customer_support', 'marketing_manager', 'sales_manager', 'developer', 'finance_manager', 'content_creator'];
if (!in_array($role, $validRoles)) {
    ob_end_clean();
    http_response_code(400);
    echo json_encode(['error' => 'Invalid role']);
    exit;
}

// Fetch all permissions
try {
    $permissionsQuery = "SELECT permissionId, permissionName FROM permissions";
    $permissionsResult = mysqli_query($conn, $permissionsQuery);
    if (!$permissionsResult) {
        throw new Exception('Database query failed: ' . mysqli_error($conn));
    }
    $allPermissions = [];
    while ($row = mysqli_fetch_assoc($permissionsResult)) {
        $allPermissions[$row['permissionName']] = false; // Default: not assigned
    }
    mysqli_free_result($permissionsResult);

    // Fetch assigned permissions for the role
    $rolePermissionsQuery = "
        SELECT p.permissionName
        FROM role_permissions rp
        JOIN permissions p ON rp.permissionId = p.permissionId
        WHERE rp.role = ?
    ";
    $stmt = mysqli_prepare($conn, $rolePermissionsQuery);
    if (!$stmt) {
        throw new Exception('Failed to prepare statement: ' . mysqli_error($conn));
    }
    mysqli_stmt_bind_param($stmt, 's', $role);
    mysqli_stmt_execute($stmt);
    $rolePermissionsResult = mysqli_stmt_get_result($stmt);
    while ($row = mysqli_fetch_assoc($rolePermissionsResult)) {
        $allPermissions[$row['permissionName']] = true; // Mark as assigned
    }
    mysqli_stmt_close($stmt);
} catch (Exception $e) {
    ob_end_clean();
    http_response_code(500);
    // Log the error (adjust path as needed)
    error_log('get_permissions.php error: ' . $e->getMessage(), 3, __DIR__ . '/../../logs/errors.log');
    echo json_encode(['error' => 'Server error: ' . $e->getMessage()]);
    exit;
}

// Output JSON and ensure no stray output
ob_end_clean();
echo json_encode($allPermissions);
exit;