<?php
session_start();
require __DIR__ . '/../../config/config.php';
require __DIR__ . '/../../config/alert_helper.php';

header('Content-Type: application/json');

// Check if the request is POST
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    echo json_encode(['success' => false, 'message' => 'Invalid request method']);
    exit;
}

// Check if user is logged in
if (!isset($_SESSION['user_id'])) {
    echo json_encode(['success' => false, 'message' => 'Please log in to submit a review']);
    exit;
}

$user_id = (int)$_SESSION['user_id'];
$brand_id = isset($_POST['brandId']) ? (int)$_POST['brandId'] : 0;
$rating = isset($_POST['rating']) ? (int)$_POST['rating'] : 0;
$comment = isset($_POST['comment']) ? trim($_POST['comment']) : '';

// Validate inputs
if ($brand_id <= 0 || $rating < 1 || $rating > 5) {
    echo json_encode(['success' => false, 'message' => 'Invalid brand or rating']);
    exit;
}

if (strlen($comment) > 1000) {
    echo json_encode(['success' => false, 'message' => 'Comment is too long']);
    exit;
}

// Check if the user has already reviewed this brand
$check_query = "SELECT 1 FROM brand_reviews WHERE userId = ? AND brandId = ?";
$check_stmt = mysqli_prepare($conn, $check_query);
mysqli_stmt_bind_param($check_stmt, "ii", $user_id, $brand_id);
mysqli_stmt_execute($check_stmt);
$check_result = mysqli_stmt_get_result($check_stmt);
if (mysqli_num_rows($check_result) > 0) {
    echo json_encode(['success' => false, 'message' => 'You have already reviewed this brand']);
    exit;
}
mysqli_stmt_close($check_stmt);

// Insert the review into the database
$insert_query = "INSERT INTO brand_reviews (brandId, userId, rating, comment) VALUES (?, ?, ?, ?)";
$insert_stmt = mysqli_prepare($conn, $insert_query);
mysqli_stmt_bind_param($insert_stmt, "iiis", $brand_id, $user_id, $rating, $comment);
$success = mysqli_stmt_execute($insert_stmt);

if ($success) {
    echo json_encode(['success' => true, 'message' => 'Review submitted successfully']);
} else {
    echo json_encode(['success' => false, 'message' => 'Failed to submit review']);
}

mysqli_stmt_close($insert_stmt);
mysqli_close($conn);
exit;
?>