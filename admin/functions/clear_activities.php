<?php
session_start();
require_once __DIR__ . '/../middleware/auth.php';
require_once __DIR__ . '/../../functions/permissions.php';
require_once __DIR__ . '/../../functions/alert_helper.php';
require_once __DIR__ . '/../../config/config.php';

header('Content-Type: application/json');

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    echo json_encode(['success' => false, 'error' => 'Invalid request method']);
    exit;
}

$input = json_decode(file_get_contents('php://input'), true);
if (!isset($input['csrf_token']) || !verifyCsrfToken($input['csrf_token'])) {
    echo json_encode(['success' => false, 'error' => 'Invalid CSRF token']);
    exit;
}

if (!isSuperAdmin() && !hasPermission('manage_site_settings')) {
    echo json_encode(['success' => false, 'error' => 'Unauthorized']);
    exit;
}

try {
    // Allow super admins to clear all logs, others clear only their own
    $query = isSuperAdmin() ? "DELETE FROM audit_logs" : "DELETE FROM audit_logs WHERE adminId = ?";
    $stmt = mysqli_prepare($conn, $query);
    if (!isSuperAdmin()) {
        mysqli_stmt_bind_param($stmt, 'i', $_SESSION['admin_id']);
    }
    $success = mysqli_stmt_execute($stmt);
    mysqli_stmt_close($stmt);

    if ($success) {
        // Log the action
        $logQuery = "INSERT INTO audit_logs (adminId, action, resource, ip, createdAt) VALUES (?, 'clear_audit_logs', 'audit_logs', ?, NOW())";
        $stmt = mysqli_prepare($conn, $logQuery);
        $ip = $_SERVER['REMOTE_ADDR'];
        mysqli_stmt_bind_param($stmt, 'is', $_SESSION['admin_id'], $ip);
        mysqli_stmt_execute($stmt);
        mysqli_stmt_close($stmt);
    }

    echo json_encode(['success' => $success, 'error' => $success ? null : 'Failed to clear audit logs']);
} catch (Exception $e) {
    echo json_encode(['success' => false, 'error' => 'Database error: ' . $e->getMessage()]);
}
?>