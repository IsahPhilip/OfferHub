<?php
session_start();
require __DIR__ . '../../../config/config.php';

// Check if user is logged in
if (!isset($_SESSION['user_id'])) {
    header("Location: ../../index.php");
    exit();
}

// Mark notification as read if notification_id is provided
if (isset($_GET['notification_id'])) {
    $notificationId = (int)$_GET['notification_id'];
    $user_id = $_SESSION['user_id'];
    $query = "UPDATE notifications SET isRead = 1 WHERE notificationId = ? AND userId = ?";
    $stmt = mysqli_prepare($conn, $query);
    mysqli_stmt_bind_param($stmt, 'ii', $notificationId, $user_id);
    mysqli_stmt_execute($stmt);
    mysqli_stmt_close($stmt);
}

// Get the announcement_id from the URL
$announcement_id = isset($_GET['announcement_id']) ? (int)$_GET['announcement_id'] : 0;

// Fetch announcement details
$query = "SELECT announcementId, title, description, createdAt FROM announcements WHERE announcementId = ?";
$stmt = mysqli_prepare($conn, $query);
mysqli_stmt_bind_param($stmt, 'i', $announcement_id);
mysqli_stmt_execute($stmt);
$result = mysqli_stmt_get_result($stmt);
$announcement = mysqli_fetch_assoc($result);
mysqli_stmt_close($stmt);
?>

<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>OfferHub | Announcement</title>
    <link rel="stylesheet" href="../assets/css/style.css">
    <link href="https://unpkg.com/boxicons@2.1.2/css/boxicons.min.css" rel='stylesheet'>
    <style>
        .announcement-container {
            max-width: 800px;
            margin: 0 auto;
            padding: 20px;
        }
        .announcement-details {
            border: 1px solid #ddd;
            padding: 20px;
            border-radius: 5px;
        }
        .announcement-details h3 {
            margin-top: 0;
        }
        .announcement-details .date {
            color: #666;
            font-size: 14px;
            margin-bottom: 10px;
        }
    </style>
</head>
<body>
    <!-- Header -->
    <?php require __DIR__ . '../../components/header.php'; ?>
    <?php require __DIR__ . '/../../functions/alert.php'; ?>

    <div class="announcement-container">
        <h2>Announcement</h2>
        <?php if (!$announcement): ?>
            <p>Announcement not found.</p>
        <?php else: ?>
            <div class="announcement-details">
                <h3><?php echo htmlspecialchars($announcement['title']); ?></h3>
                <p class="date">Posted on: <?php echo htmlspecialchars($announcement['createdAt']); ?></p>
                <p><?php echo htmlspecialchars($announcement['description']); ?></p>
            </div>
        <?php endif; ?>
    </div>

    <!-- Footer -->
    <?php require __DIR__ . '../../components/footer.php'; ?>
</body>
</html>