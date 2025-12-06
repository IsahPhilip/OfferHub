<?php
session_start();
require __DIR__ . '/../../config/config.php';
require __DIR__ . '/../../functions/alert_helper.php';

header('Content-Type: application/json');

if ($_SERVER['REQUEST_METHOD'] !== 'POST' || !isset($_SESSION['user_id'])) {
    http_response_code(401);
    echo json_encode(['success' => false, 'message' => 'Unauthorized access']);
    error_log("upload_profile_picture.php: Unauthorized access, user_id not set");
    exit;
}

$userId = (int)$_SESSION['user_id'];

if (!isset($_FILES['profileImage']) || $_FILES['profileImage']['error'] !== UPLOAD_ERR_OK) {
    http_response_code(400);
    echo json_encode(['success' => false, 'message' => 'No file uploaded or upload error']);
    error_log("upload_profile_picture.php: No file uploaded or upload error for userId: $userId");
    exit;
}

$uploadDir = __DIR__ . '/../../public/uploads/profile_pictures/';
$allowedTypes = ['image/jpeg', 'image/png', 'image/gif'];
$maxFileSize = 2 * 1024 * 1024; // 2MB
$extension = pathinfo($_FILES['profileImage']['name'], PATHINFO_EXTENSION);
$fileName = "profile_{$userId}_" . time() . ".{$extension}";
$targetPath = $uploadDir . $fileName;
$relativePath = "/public/uploads/profile_pictures/{$fileName}";

if (!in_array($_FILES['profileImage']['type'], $allowedTypes)) {
    http_response_code(400);
    echo json_encode(['success' => false, 'message' => 'Invalid image format. Use JPEG, PNG, or GIF.']);
    error_log("upload_profile_picture.php: Invalid file type for userId: $userId");
    exit;
}

if ($_FILES['profileImage']['size'] > $maxFileSize) {
    http_response_code(400);
    echo json_encode(['success' => false, 'message' => 'Profile image exceeds 2MB.']);
    error_log("upload_profile_picture.php: File size too large for userId: $userId");
    exit;
}

if (!file_exists($uploadDir) && !mkdir($uploadDir, 0755, true)) {
    http_response_code(500);
    echo json_encode(['success' => false, 'message' => 'Failed to create upload directory.']);
    error_log("upload_profile_picture.php: Failed to create directory $uploadDir for userId: $userId");
    exit;
}

if (!is_writable($uploadDir)) {
    http_response_code(500);
    echo json_encode(['success' => false, 'message' => 'Upload directory is not writable.']);
    error_log("upload_profile_picture.php: Directory $uploadDir is not writable for userId: $userId");
    exit;
}

if (!move_uploaded_file($_FILES['profileImage']['tmp_name'], $targetPath)) {
    http_response_code(500);
    echo json_encode(['success' => false, 'message' => 'Failed to save uploaded file.']);
    error_log("upload_profile_picture.php: Failed to move file to $targetPath for userId: $userId");
    exit;
}

try {
    // Get old image path
    $stmt = $conn->prepare("SELECT userImage FROM users WHERE userId = ?");
    $stmt->bind_param("i", $userId);
    $stmt->execute();
    $result = $stmt->get_result();
    $user = $result->fetch_assoc();
    $oldImagePath = $user['userImage'] ? __DIR__ . '/../../' . $user['userImage'] : '';
    $stmt->close();

    // Update database
    $stmt = $conn->prepare("UPDATE users SET userImage = ?, lastActive = NOW() WHERE userId = ?");
    $stmt->bind_param("si", $relativePath, $userId);
    if (!$stmt->execute()) {
        unlink($targetPath);
        throw new Exception("Failed to update database: " . $stmt->error);
    }
    $stmt->close();

    // Delete old image if not default
    if ($oldImagePath && $user['userImage'] !== '/public/assets/images/default-profile.png' && file_exists($oldImagePath)) {
        if (!unlink($oldImagePath)) {
            error_log("upload_profile_picture.php: Failed to delete old image $oldImagePath for userId: $userId");
        }
    }

    echo json_encode(['success' => true, 'imagePath' => $relativePath, 'message' => 'Profile picture uploaded successfully']);
    error_log("upload_profile_picture.php: Profile picture uploaded successfully for userId: $userId, Path: $relativePath");
} catch (Exception $e) {
    if (file_exists($targetPath)) {
        unlink($targetPath);
    }
    http_response_code(500);
    echo json_encode(['success' => false, 'message' => 'Database error: ' . $e->getMessage()]);
    error_log("upload_profile_picture.php: Database error for userId: $userId, Error: " . $e->getMessage());
} finally {
    $conn->close();
}
?>