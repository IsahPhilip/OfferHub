<?php
session_start();
require_once __DIR__ . '/../middleware/auth.php';
require_once __DIR__ . '/../functions/permissions.php';
require_once __DIR__ . '/../../config/config.php';

// Restrict to superadmin
requireSuperAdmin();

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $data = json_decode(file_get_contents('php://input'), true);
    $role = filter_var($data['role'], FILTER_SANITIZE_STRING);
    $csrf = $data['_csrf'];

    // Validate CSRF token
    if (empty($data['_csrf']) || !verifyCsrfToken($data['_csrf'])) {
        error_log("CSRF token validation failed");
        http_response_code(403);
        echo json_encode(['error' => 'Invalid CSRF token']);
        exit;
    }

    if (!$role) {
        http_response_code(400);
        echo json_encode(['error' => 'Role is required']);
        exit;
    }
}

// Validate role
if (!isset($_SESSION['admin_id']) || !isSuperAdmin()) {
    error_log("Permission denied - User not superadmin or not logged in");
    http_response_code(403);
    echo json_encode(['error' => 'Access denied. Superadmin privileges required.']);
    exit;
}

// Fetch permissions for the role
$permissions = getRolePermissions($role);

header('Content-Type: application/json');
echo json_encode($permissions);
exit;
?>