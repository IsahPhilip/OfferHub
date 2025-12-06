<?php
require_once __DIR__ . '/../../config/config.php';
require_once __DIR__ . '/../../functions/alert_helper.php';

// Cache permissions to reduce database queries
function getRolePermissions($role) {
    global $conn;
    static $cache = [];

    if (isset($cache[$role])) {
        return $cache[$role];
    }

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
    $permissions = [];
    while ($row = mysqli_fetch_assoc($result)) {
        $permissions[] = $row['permissionName'];
    }
    mysqli_stmt_close($stmt);

    $cache[$role] = $permissions;
    return $permissions;
}

// Check if user has a specific permission
function hasPermission($permission) {
    if (isSuperAdmin()) {
        return true; // Superadmin has all permissions
    }
    return in_array($permission, getRolePermissions($_SESSION['role']));
}

// Require a specific permission (superadmin bypasses)
function requirePermission($permission) {
    if (!hasPermission($permission)) {
        logUnauthorizedAccess($permission);
        setAlert('error', 'Access Denied', 'You do not have permission to access this resource.');
        header('Location: /public/pages/unauthorized.php');
        exit;
    }
}
// Require a specific role (superadmin bypasses)
function requireRole($role) {
    if (!hasRole('superadmin') && !hasRole($role)) {
        logUnauthorizedAccess($role);
        setAlert('error', 'Access Denied', 'You do not have the required role to access this resource.');
        header('Location: /public/pages/unauthorized.php');
        exit;
    }
}

// Check if user has a specific role
function hasRole($role) {
    global $conn;
    if (!isset($_SESSION['admin_id'])) {
        return false;
    }
    $query = "SELECT role FROM admin WHERE adminId = ?";
    $stmt = mysqli_prepare($conn, $query);
    mysqli_stmt_bind_param($stmt, 'i', $_SESSION['admin_id']);
    mysqli_stmt_execute($stmt);
    $result = mysqli_stmt_get_result($stmt);
    $admin = mysqli_fetch_assoc($result);
    mysqli_stmt_close($stmt);
    return $admin['role'] === $role;
}

// Log unauthorized access attempts
function logUnauthorizedAccess($resource) {
    global $conn;
    $adminId = $_SESSION['admin_id'] ?? 0;
    $ip = $_SERVER['REMOTE_ADDR'];
    $resource = mysqli_real_escape_string($conn, $resource);
    $query = "INSERT INTO audit_logs (adminId, action, resource, ip, createdAt) VALUES (?, 'unauthorized_access', ?, ?, NOW())";
    $stmt = mysqli_prepare($conn, $query);
    mysqli_stmt_bind_param($stmt, 'iss', $adminId, $resource, $ip);
    mysqli_stmt_execute($stmt);
    mysqli_stmt_close($stmt);
}

// Function to get all permissions for UI or management
function getAllPermissions() {
    global $conn;
    $query = "SELECT permissionName, description FROM permissions ORDER BY permissionName";
    $result = mysqli_query($conn, $query);
    $permissions = [];
    while ($row = mysqli_fetch_assoc($result)) {
        $permissions[] = $row;
    }
    mysqli_free_result($result);
    return $permissions;
}

// Require superadmin role
function requireSuperAdmin() {
    if (!isSuperAdmin()) {
        setAlert('error', 'Access Denied', 'Only superadmins can perform this action.');
        header('Location: dashboard.php');
        exit;
    }
}

// Check if user is superadmin
function isSuperAdmin() {
    return hasRole('superadmin');
}

function isFinanceManager() {
    return hasRole('finance_manager');
}

function getPermissionId($permissionName) {
    global $conn;
    $query = "SELECT permissionId FROM permissions WHERE permissionName = ?";
    $stmt = mysqli_prepare($conn, $query);
    mysqli_stmt_bind_param($stmt, 's', $permissionName);
    mysqli_stmt_execute($stmt);
    $result = mysqli_stmt_get_result($stmt);
    $row = mysqli_fetch_assoc($result);
    mysqli_stmt_close($stmt);
    return $row['permissionId'] ?? null;
}
?>