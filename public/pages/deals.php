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
    $query = "UPDATE notifications SET isRead = 1 WHERE notificationId = '$notificationId' AND userId = '$user_id'";
    mysqli_query($conn, $query);
}

// Get the deal_id from the URL
$deal_id = isset($_GET['deal_id']) ? (int)$_GET['deal_id'] : 0;

// Fetch deal details
$query = "SELECT * FROM deals WHERE dealId = '$deal_id'";
$result = mysqli_query($conn, $query);
$deal = mysqli_fetch_assoc($result);
?>

<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>OfferHub | Nearby Deal</title>
    <link rel="stylesheet" href="../assets/css/style.css">
    <link href="https://unpkg.com/boxicons@2.1.2/css/boxicons.min.css" rel='stylesheet'>
    <style>
        .deal-container {
            max-width: 800px;
            margin: 0 auto;
            padding: 20px;
        }
        .deal-details {
            border: 1px solid #ddd;
            padding: 20px;
            border-radius: 5px;
        }
        .deal-details h3 {
            margin-top: 0;
        }
        .map-placeholder {
            height: 300px;
            background: #eee;
            display: flex;
            align-items: center;
            justify-content: center;
            margin-top: 20px;
        }
    </style>
</head>
<body>
    <!-- Header -->
    <?php require __DIR__ . '../../components/header.php'; ?>
    <?php require __DIR__ . '/../../functions/alert.php'; ?>

    <div class="deal-container">
        <h2>Nearby Deal</h2>
        <?php if (!$deal): ?>
            <p>Deal not found.</p>
        <?php else: ?>
            <div class="deal-details">
                <h3><?php echo htmlspecialchars($deal['title']); ?></h3>
                <p><?php echo htmlspecialchars($deal['description']); ?></p>
                <p><strong>Discount:</strong> <?php echo $deal['discount']; ?>%</p>
                <p><strong>Location:</strong> <?php echo htmlspecialchars($deal['location']); ?></p>
                <div class="map-placeholder">
                    <p>Map showing location at (<?php echo $deal['latitude']; ?>, <?php echo $deal['longitude']; ?>)</p>
                </div>
            </div>
        <?php endif; ?>
    </div>

    <!-- Footer -->
    <?php require __DIR__ . '../../components/footer.php'; ?>
</body>
</html>