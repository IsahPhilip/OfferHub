<?php
session_start();
require_once __DIR__ . '/../../config/config.php';
require_once __DIR__ . '/../middleware/auth.php';
require_once __DIR__ . '/../functions/permissions.php';

header('Content-Type: application/json');
$response = ['status' => 'error', 'message' => ''];

try {
    $input = json_decode(file_get_contents('php://input'), true);
    if (!$input || !isset($input['csrf_token']) || !verifyCsrfToken($input['csrf_token'])) {
        throw new Exception('Invalid CSRF token');
    }
    if (!isset($input['adminId'])) {
        throw new Exception('Missing admin ID');
    }
    $adminId = intval($input['adminId']);

    $query = "UPDATE admin_notifications SET is_read = 1 WHERE adminId = ? AND is_read = 0";
    $stmt = mysqli_prepare($conn, $query);
    mysqli_stmt_bind_param($stmt, 'i', $adminId);
    mysqli_stmt_execute($stmt);
    mysqli_stmt_close($stmt);

    $response['status'] = 'success';
    $response['message'] = 'All notifications marked as read';
} catch (Exception $e) {
    $response['message'] = $e->getMessage();
}
echo json_encode($response);
?>