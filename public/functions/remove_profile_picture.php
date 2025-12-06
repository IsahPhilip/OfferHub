<?php
session_start();
require __DIR__ . '/../../config/config.php';

header('Content-Type: application/json');

if ($_SERVER['REQUEST_METHOD'] !== 'POST' || !isset($_SESSION['user_id'])) {
    http_response_code(401);
    echo json_encode(['success' => false, 'message' => 'Unauthorized access']);
    error_log("remove_profile_picture.php: Unauthorized access, user_id not set");
    exit;
}

$userId = (int)$_SESSION['user_id'];

try {
    // Get current image path
    $stmt = $conn->prepare("SELECT userImage FROM users WHERE userId = ?");
    $stmt->bind_param("i", $userId);
    $stmt->execute();
    $result = $stmt->get_result();
    $user = $result->fetch_assoc();
    $oldImagePath = $user['userImage'] ? __DIR__ . '/../../' . $user['userImage'] : '';
    $stmt->close();

    // Default image
    $defaultImage = '/public/assets/images/default-user.png';

    // Skip if already default
    if ($user['userImage'] === $defaultImage) {
        echo json_encode(['success' => true, 'imagePath' => $defaultImage, 'message' => 'Profile picture is already set to default']);
        error_log("remove_profile_picture.php: Already using default image for userId: $userId");
        exit;
    }

    // Delete old image if not default
    if ($oldImagePath && file_exists($oldImagePath)) {
        if (!unlink($oldImagePath)) {
            error_log("remove_profile_picture.php: Failed to delete old image $oldImagePath for userId: $userId");
        }
    }

    // Update database to default image
    $stmt = $conn->prepare("UPDATE users SET userImage = ?, lastActive = NOW() WHERE userId = ?");
    $stmt->bind_param("si", $defaultImage, $userId);
    if (!$stmt->execute()) {
        echo json_encode(['success' => false, 'message' => 'Failed to update profile picture']);
        throw new Exception("Failed to update database: " . $stmt->error);
    }
    $stmt->close();

    echo json_encode(['success' => true, 'imagePath' => $defaultImage, 'message' => 'Profile picture removed successfully']);
    error_log("remove_profile_picture.php: Profile picture removed successfully for userId: $userId");

} catch (Exception $e) {
    http_response_code(500);
    echo json_encode(['success' => false, 'message' => 'Database error: ' . $e->getMessage()]);
    error_log("remove_profile_picture.php: Database error for userId: $userId, Error: " . $e->getMessage());
} finally {
    $conn->close();
}

exit;
?>