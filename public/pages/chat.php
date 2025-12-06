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

// Get the chat_id from the URL
$chat_id = isset($_GET['chat_id']) ? (int)$_GET['chat_id'] : 0;
$user_id = $_SESSION['user_id'];

// Fetch chat details
$query = "SELECT c.*, u1.username AS sender, u2.username AS receiver 
          FROM chats c 
          JOIN users u1 ON c.senderId = u1.userId 
          JOIN users u2 ON c.receiverId = u2.userId 
          WHERE c.chatId = '$chat_id' AND (c.senderId = '$user_id' OR c.receiverId = '$user_id')";
$result = mysqli_query($conn, $query);
$chat = mysqli_fetch_assoc($result);
?>

<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>OfferHub | Chat</title>
        <link rel="stylesheet" href="../../public/assets/css/style.css">
    <link rel="stylesheet" href="../../public/assets/css/chat.css">
    <link href="https://unpkg.com/boxicons@2.1.2/css/boxicons.min.css" rel='stylesheet'>
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.0.0/css/all.min.css">
    <script src="../../public/assets/js/chat.js"></script>
</head>
<body>
    <!-- Header -->
    <?php require __DIR__ . '../../components/header.php'; ?>
    <?php require __DIR__ . '/../../functions/alert.php'; ?>
    
    <div class="container">
        <div class="container-header">
            <div class="breadcrumb">
                <a href="../../index.php">Home</a> > <a href="../../public/pages/chat.php">Chat</a>
            </div>
            <div class="container-title">
                <h2>Chat</h2>
            </div>
        </div>
        <div class="chat-container">
            <h2>Chat</h2>
            <?php if (!$chat): ?>
                <p>Chat not found or you do not have access to this chat.</p>
            <?php else: ?>
                <div class="chat-message">
                    <h3>From: <?php echo htmlspecialchars($chat['sender']); ?></h3>
                    <p><strong>To:</strong> <?php echo htmlspecialchars($chat['receiver']); ?></p>
                    <p><strong>Message:</strong> <?php echo htmlspecialchars($chat['message']); ?></p>
                    <p><strong>Sent:</strong> <?php echo $chat['createdAt']; ?></p>
                </div>
                <div class="reply-form">
                    <h4>Reply</h4>
                    <form method="post" action="chat.php?chat_id=<?php echo $chat_id; ?>">
                        <textarea name="message" placeholder="Type your reply..." required></textarea>
                        <button type="submit" name="send_reply">Send Reply</button>
                    </form>
                </div>
            <?php endif; ?>

            <?php
            // Handle reply submission
            if (isset($_POST['send_reply'])) {
                $message = mysqli_real_escape_string($conn, $_POST['message']);
                $receiverId = $chat['senderId'] == $user_id ? $chat['receiverId'] : $chat['senderId'];
                $query = "INSERT INTO chats (senderId, receiverId, message) VALUES ('$user_id', '$receiverId', '$message')";
                if (mysqli_query($conn, $query)) {
                    echo "<p>Reply sent successfully!</p>";
                } else {
                    echo "<p>Failed to send reply: " . mysqli_error($conn) . "</p>";
                }
            }
            ?>
        </div>
    </div>
    <!-- Footer -->
    <?php require __DIR__ . '../../components/footer.php'; ?>
</body>
</html>