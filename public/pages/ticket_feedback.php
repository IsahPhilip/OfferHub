<?php
session_start();
require_once __DIR__ . '/../../config/config.php';
require_once __DIR__ . '/../../functions/notifications.php';

if (!isset($_SESSION['user_id'])) {
    header("Location: ../../index.php");
    exit;
}

$userId = (int)$_SESSION['user_id'];
$ticketId = isset($_GET['ticketId']) ? (int)$_GET['ticketId'] : 0;

$query = "SELECT ticketId, subject, status FROM tickets WHERE ticketId = ? AND userId = ? AND status = 'Closed'";
$stmt = mysqli_prepare($conn, $query);
mysqli_stmt_bind_param($stmt, 'ii', $ticketId, $userId);
mysqli_stmt_execute($stmt);
$ticket = mysqli_stmt_get_result($stmt)->fetch_assoc();
mysqli_stmt_close($stmt);

if (!$ticket) {
    setAlert('error', 'Error', 'Invalid or inaccessible ticket.');
    header("Location: ticket.php");
    exit;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && verifyCsrfToken($_POST['csrf_token'])) {
    try {
        $rating = (int)$_POST['rating'];
        $comment = trim($_POST['comment'] ?? '');
        if ($rating < 1 || $rating > 5) {
            throw new Exception('Invalid rating.');
        }
        $query = "INSERT INTO ticket_feedback (ticketId, userId, rating, comment, createdAt) VALUES (?, ?, ?, ?, NOW())";
        $stmt = mysqli_prepare($conn, $query);
        mysqli_stmt_bind_param($stmt, 'iiis', $ticketId, $userId, $rating, $comment);
        mysqli_stmt_execute($stmt);
        mysqli_stmt_close($stmt);

        setAlert('success', 'Success', 'Feedback submitted successfully.');
        header("Location: ticket.php");
        exit;
    } catch (Exception $e) {
        setAlert('error', 'Error', $e->getMessage());
    }
}

function setAlert($type, $title, $message) {
    $_SESSION['alert'] = [
        'type' => $type,
        'title' => $title,
        'message' => $message
    ];
}
?>

<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Feedback for Ticket #<?php echo htmlspecialchars($ticket['ticketId']); ?> - OfferHub</title>
    <link rel="stylesheet" href="../../public/assets/css/style.css">
    <style>
        .feedback-form { max-width: 600px; margin: 20px auto; padding: 20px; background: #fff; border-radius: 8px; box-shadow: 0 2px 4px rgba(0,0,0,0.1); }
        .feedback-form label { display: block; margin-bottom: 10px; }
        .feedback-form input, .feedback-form textarea { width: 100%; padding: 10px; margin-bottom: 10px; border: 1px solid #ddd; border-radius: 4px; }
        .feedback-form textarea { resize: vertical; min-height: 100px; }
        .feedback-form button { background: #007bff; color: #fff; padding: 10px 20px; border: none; border-radius: 4px; cursor: pointer; }
        .feedback-form button:hover { background: #0056b3; }
        .alert { padding: 10px; margin-bottom: 20px; border-radius: 4px; }
        .alert.success { background: #d4edda; color: #155724; }
        .alert.error { background: #f8d7da; color: #721c24; }
    </style>
</head>
<body>
    <?php require __DIR__ . '/../../components/header.php'; ?>

    <div class="container">
        <h1>Feedback for Ticket #<?php echo htmlspecialchars($ticket['ticketId']); ?></h1>
        <h3><?php echo htmlspecialchars($ticket['subject']); ?></h3>

        <?php if (isset($_SESSION['alert'])): ?>
            <div class="alert <?php echo $_SESSION['alert']['type']; ?>">
                <strong><?php echo $_SESSION['alert']['title']; ?>:</strong> <?php echo $_SESSION['alert']['message']; ?>
            </div>
            <?php unset($_SESSION['alert']); ?>
        <?php endif; ?>

        <form method="POST" class="feedback-form">
            <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($_SESSION['csrf_token']); ?>">
            <label for="rating">Rating (1-5):</label>
            <input type="number" name="rating" id="rating" min="1" max="5" required>
            <label for="comment">Comment (optional):</label>
            <textarea name="comment" id="comment"></textarea>
            <button type="submit">Submit Feedback</button>
        </form>
    </div>

    <?php require __DIR__ . '/../../components/footer.php'; ?>
</body>
</html>