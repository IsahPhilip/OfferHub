<?php
session_start();
require_once __DIR__ . '/../../config/config.php';
require_once __DIR__ . '/permissions.php';

header('Content-Type: application/json');

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    echo json_encode(['success' => false, 'error' => 'Invalid request method']);
    exit;
}

$csrfToken = $_POST['csrf_token'] ?? '';
if (!verifyCsrfToken($csrfToken)) {
    echo json_encode(['success' => false, 'error' => 'Invalid CSRF token']);
    exit;
}

$ticketId = isset($_POST['ticketId']) ? (int)$_POST['ticketId'] : 0;
$adminId = (int)$_SESSION['admin_id'];
$isAdmin = isset($_POST['isAdmin']) && $_POST['isAdmin'] === '1';

if ($ticketId <= 0) {
    echo json_encode(['success' => false, 'error' => 'Invalid ticket ID']);
    exit;
}

// Validate ticket access
if ($isAdmin) {
    requirePermission('manage_tickets');
    $query = "SELECT ticketId FROM tickets WHERE ticketId = ? AND archived = 0";
    $stmt = mysqli_prepare($conn, $query);
    mysqli_stmt_bind_param($stmt, 'i', $ticketId);
} else {
    $userId = (int)$_SESSION['user_id'];
    $query = "SELECT ticketId FROM tickets WHERE ticketId = ? AND userId = ? AND archived = 0";
    $stmt = mysqli_prepare($conn, $query);
    mysqli_stmt_bind_param($stmt, 'ii', $ticketId, $userId);
}
mysqli_stmt_execute($stmt);
$result = mysqli_stmt_get_result($stmt);
if (mysqli_num_rows($result) === 0) {
    echo json_encode(['success' => false, 'error' => 'Unauthorized access to ticket']);
    exit;
}
mysqli_stmt_close($stmt);

// Handle file uploads
$upload_dir = __DIR__ . '/../../public/uploads/tickets/';
if (!is_dir($upload_dir)) {
    mkdir($upload_dir, 0755, true);
}

$allowed_types = ['image/jpeg', 'image/png', 'image/gif', 'application/pdf', 'application/msword', 'application/vnd.openxmlformats-officedocument.wordprocessingml.document', 'text/plain'];
$max_size = 5 * 1024 * 1024; // 5MB
$file_paths = [];

foreach ($_FILES['files']['name'] as $key => $name) {
    if ($_FILES['files']['error'][$key] === UPLOAD_ERR_OK) {
        $file_type = $_FILES['files']['type'][$key];
        $file_size = $_FILES['files']['size'][$key];
        $file_tmp = $_FILES['files']['tmp_name'][$key];
        $file_ext = strtolower(pathinfo($name, PATHINFO_EXTENSION));
        $file_name = $ticketId . '_' . time() . '_' . $key . '.' . $file_ext;
        $file_path = 'public/uploads/tickets/' . $file_name;

        if (in_array($file_type, $allowed_types) && $file_size <= $max_size) {
            if (move_uploaded_file($file_tmp, $upload_dir . $file_name)) {
                $file_paths[] = $file_path;
            } else {
                echo json_encode(['success' => false, 'error' => 'Failed to upload file: ' . htmlspecialchars($name)]);
                exit;
            }
        } else {
            echo json_encode(['success' => false, 'error' => 'Invalid file type or size for: ' . htmlspecialchars($name)]);
            exit;
        }
    }
}

echo json_encode(['success' => true, 'files' => $file_paths]);
exit;
?>