<?php
session_start();
require_once __DIR__ . '/../../config/config.php';
require_once __DIR__ . '/../../functions/activity_logger.php';
require_once __DIR__ . '/../../functions/alert_helper.php';

// Check if user is logged in
if (!isset($_SESSION['user_id'])) {
    setAlert('error', 'Error', 'You must be logged in to view tickets.');
    header('Location: ../../index.php');
    exit;
}

$userId = (int)$_SESSION['user_id'];
$ticketId = isset($_GET['ticketId']) ? (int)$_GET['ticketId'] : 0;

// Generate CSRF token
if (!isset($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}

// Validate ticket ID
if ($ticketId <= 0) {
    setAlert('error', 'Error', 'Invalid ticket ID.');
    header('Location: tickets.php');
    exit;
}

// Fetch ticket info
$query = "
    SELECT t.ticketId, t.subject, t.department, t.status, t.priority, t.createdAt, t.updatedAt, t.userId, t.adminId,
           COALESCE(u.userName, 'User ' + t.userId) AS userName,
           COALESCE(a.adminName, 'Unassigned') AS adminName
    FROM tickets t
    LEFT JOIN users u ON t.userId = u.userId
    LEFT JOIN admin a ON t.adminId = a.adminId
    WHERE t.ticketId = ? AND t.userId = ? AND t.archived = 0
";
$stmt = mysqli_prepare($conn, $query);
mysqli_stmt_bind_param($stmt, 'ii', $ticketId, $userId);
mysqli_stmt_execute($stmt);
$ticket = mysqli_stmt_get_result($stmt)->fetch_assoc();
mysqli_stmt_close($stmt);

if (!$ticket) {
    setAlert('error', 'Error', 'Ticket not found or you do not have permission to view it.');
    header('Location: tickets.php');
    exit;
}

// Fetch messages
$query = "
    SELECT m.messageId, m.senderId, m.senderType, m.message, m.files, m.createdAt, m.isRead,
           COALESCE(CASE WHEN m.senderType = 'user' THEN u.userName ELSE a.adminName END, 'Unknown') AS senderName
    FROM ticket_messages m
    LEFT JOIN users u ON m.senderId = u.userId AND m.senderType = 'user'
    LEFT JOIN admin a ON m.senderId = a.adminId AND m.senderType = 'admin'
    WHERE m.ticketId = ?
    ORDER BY m.createdAt ASC
";
$stmt = mysqli_prepare($conn, $query);
mysqli_stmt_bind_param($stmt, 'i', $ticketId);
mysqli_stmt_execute($stmt);
$messages = mysqli_fetch_all(mysqli_stmt_get_result($stmt), MYSQLI_ASSOC);
mysqli_stmt_close($stmt);

// Fetch feedback
$query = "SELECT rating, comment FROM ticket_feedback WHERE ticketId = ? AND userId = ?";
$stmt = mysqli_prepare($conn, $query);
mysqli_stmt_bind_param($stmt, 'ii', $ticketId, $userId);
mysqli_stmt_execute($stmt);
$ticket_feedback = mysqli_stmt_get_result($stmt)->fetch_assoc();
mysqli_stmt_close($stmt);

// Handle new message
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['send_message']) && $_POST['csrf_token'] === $_SESSION['csrf_token']) {
    $message = trim($_POST['message'] ?? '');
    $file_paths = [];

    if (empty($message) && empty($_FILES['files']['name'][0])) {
        setAlert('error', 'Error', 'Message or file attachment is required.');
    } else {
        // Handle file uploads
        $upload_dir = __DIR__ . '../../public/uploads/tickets/';
        if (!is_dir($upload_dir)) mkdir($upload_dir, 0755, true);
        if (!empty($_FILES['files']['name'][0])) {
            $allowed_types = ['image/jpeg', 'image/png', 'image/gif', 'application/pdf', 'application/docx'];
            $max_size = 5 * 1024 * 1024; // 5MB
            foreach ($_FILES['files']['name'] as $key => $name) {
                if ($_FILES['files']['error'][$key] === UPLOAD_ERR_OK) {
                    $file_type = $_FILES['files']['type'][$key];
                    $file_size = $_FILES['files']['size'][$key];
                    $file_tmp = $_FILES['files']['tmp_name'][$key];
                    $file_ext = strtolower(pathinfo($name, PATHINFO_EXTENSION));
                    $file_name = $ticketId . '_' . time() . '_' . $key . '.' . $file_ext;
                    $file_path = '../../public/uploads/tickets/' . $file_name;

                    if (in_array($file_type, $allowed_types) && $file_size <= $max_size) {
                        if (move_uploaded_file($file_tmp, $upload_dir . $file_name)) {
                            $file_paths[] = $file_path;
                        } else {
                            setAlert('error', 'Error', 'Failed to upload file: ' . htmlspecialchars($name));
                        }
                    } else {
                        setAlert('error', 'Error', 'Invalid file type or size for: ' . htmlspecialchars($name));
                    }
                }
            }
        }

        // Insert message
        $query = "INSERT INTO ticket_messages (ticketId, senderId, senderType, message, files, createdAt, isRead) VALUES (?, ?, 'user', ?, ?, NOW(), 0)";
        $stmt = mysqli_prepare($conn, $query);
        $files_json = !empty($file_paths) ? json_encode($file_paths) : null;
        mysqli_stmt_bind_param($stmt, 'iiss', $ticketId, $userId, $message, $files_json);
        mysqli_stmt_execute($stmt);
        mysqli_stmt_close($stmt);

        // Update ticket status to Opened if Pending
        if ($ticket['status'] === 'Pending') {
            $query = "UPDATE tickets SET status = 'Opened', updatedAt = NOW() WHERE ticketId = ?";
            $stmt = mysqli_prepare($conn, $query);
            mysqli_stmt_bind_param($stmt, 'i', $ticketId);
            mysqli_stmt_execute($stmt);
            mysqli_stmt_close($stmt);
        }

        logActivity($conn, 'send_message', ['ticket_id' => $ticketId], $userId);
        setAlert('success', 'Success', 'Message sent successfully.');
        header("Location: ticket_view.php?ticketId=$ticketId");
        exit;
    }
}

// Handle feedback submission
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['submit_feedback']) && $_POST['csrf_token'] === $_SESSION['csrf_token']) {
    $rating = $_POST['rating'] ?? null;
    $comment = trim($_POST['comment'] ?? '');

    if (!$rating || !is_numeric($rating) || $rating < 1 || $rating > 5) {
        setAlert('error', 'Error', 'Invalid rating.');
    } else {
        $query = "INSERT INTO ticket_feedback (ticketId, userId, rating, comment) VALUES (?, ?, ?, ?)
                  ON DUPLICATE KEY UPDATE rating = ?, comment = ?";
        $stmt = mysqli_prepare($conn, $query);
        mysqli_stmt_bind_param($stmt, 'iiisis', $ticketId, $userId, $rating, $comment, $rating, $comment);
        mysqli_stmt_execute($stmt);
        mysqli_stmt_close($stmt);

        logActivity($conn, 'submit_feedback', ['ticket_id' => $ticketId, 'rating' => $rating], $userId);
        setAlert('success', 'Success', 'Feedback submitted successfully.');
        header("Location: ticket_view.php?ticketId=$ticketId");
        exit;
    }
}

// Mark admin messages as read
$query = "UPDATE ticket_messages SET isRead = 1 WHERE ticketId = ? AND senderType = 'admin' AND isRead = 0";
$stmt = mysqli_prepare($conn, $query);
mysqli_stmt_bind_param($stmt, 'i', $ticketId);
mysqli_stmt_execute($stmt);
mysqli_stmt_close($stmt);

// Fetch user profile
$query = "SELECT COALESCE(userName, 'User ' + userId) AS userName FROM users WHERE userId = ?";
$stmt = mysqli_prepare($conn, $query);
mysqli_stmt_bind_param($stmt, 'i', $userId);
mysqli_stmt_execute($stmt);
$user = mysqli_stmt_get_result($stmt)->fetch_assoc();
mysqli_stmt_close($stmt);
?>

<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Ticket #<?php echo htmlspecialchars($ticket['ticketId']); ?> - OfferHub</title>
    <link rel="stylesheet" href="../../public/assets/css/style.css">
    <link rel="stylesheet" href="../../public/assets/css/ticket_view.css">
    <link href="https://unpkg.com/boxicons@2.1.2/css/boxicons.min.css" rel="stylesheet">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.0.0/css/all.min.css">
</head>
<body>
    <?php require __DIR__ . '../../components/header.php'; ?>
    <?php require __DIR__ . '/../../functions/alert.php'; ?>

    <div class="container">
        <div class="container-header">
            <div class="breadcrumb">
                <a href="../../index.php">Home</a> > <a href="tickets.php">Support Tickets</a> > <span>Ticket #<?php echo htmlspecialchars($ticket['ticketId']); ?></span>
            </div>
        </div>

        <div class="chat-container">
            <div class="chat-header">
                <span class="user-name">Ticket #<?php echo htmlspecialchars($ticket['ticketId']); ?>: <?php echo htmlspecialchars($ticket['subject']); ?></span>
                <div class="ticket-info">
                    <span class="status <?php echo strtolower($ticket['status']); ?>"><?php echo htmlspecialchars($ticket['status']); ?></span>
                    <p>Updated: <?php echo htmlspecialchars(date('F j, Y, g:i A', strtotime($ticket['updatedAt']))); ?></p>
                </div>
            </div>
            <div class="chat-body">
                <?php if (empty($messages)): ?>
                    <p>No messages yet.</p>
                <?php else: ?>
                    <?php foreach ($messages as $msg): ?>
                        <div class="message <?php echo $msg['senderType'] === 'user' ? 'sent' : 'received'; ?>">
                            <?php if ($msg['senderType'] === 'admin'): ?>
                                <img src="https://via.placeholder.com/30" alt="Profile" class="profile-pic">
                                <div class="message-content">
                                    <p><?php echo nl2br(htmlspecialchars($msg['message'])); ?></p>
                                    <span class="timestamp"><?php echo htmlspecialchars(date('g:i A', strtotime($msg['createdAt']))); ?></span>
                                    <?php
                                    $files = !empty($msg['files']) ? json_decode($msg['files'], true) : [];
                                    if (!empty($files)):
                                    ?>
                                        <div class="files">
                                            <?php foreach ($files as $file): ?>
                                                <?php
                                                $file_name = basename($file);
                                                $file_type = mime_content_type($_SERVER['DOCUMENT_ROOT'] . '/' . $file);
                                                ?>
                                                <?php if (strpos($file_type, 'image/') === 0): ?>
                                                    <a href="/<?php echo htmlspecialchars($file); ?>" target="_blank">
                                                        <img src="/<?php echo htmlspecialchars($file); ?>" alt="<?php echo htmlspecialchars($file_name); ?>" style="max-width: 100px; border-radius: 4px; margin: 5px;">
                                                    </a>
                                                <?php else: ?>
                                                    <a href="/<?php echo htmlspecialchars($file); ?>" target="_blank"><?php echo htmlspecialchars($file_name); ?></a>
                                                <?php endif; ?>
                                            <?php endforeach; ?>
                                        </div>
                                    <?php endif; ?>
                                </div>
                            <?php else: ?>
                                <div class="message-content">
                                    <p><?php echo nl2br(htmlspecialchars($msg['message'])); ?></p>
                                    <span class="timestamp"><?php echo htmlspecialchars(date('g:i A', strtotime($msg['createdAt']))); ?></span>
                                    <?php
                                    $files = !empty($msg['files']) ? json_decode($msg['files'], true) : [];
                                    if (!empty($files)):
                                    ?>
                                        <div class="files">
                                            <?php foreach ($files as $file): ?>
                                                <?php
                                                $file_name = basename($file);
                                                $file_type = mime_content_type($_SERVER['DOCUMENT_ROOT'] . '/' . $file);
                                                ?>
                                                <?php if (strpos($file_type, 'image/') === 0): ?>
                                                    <a href="/<?php echo htmlspecialchars($file); ?>" target="_blank">
                                                        <img src="/<?php echo htmlspecialchars($file); ?>" alt="<?php echo htmlspecialchars($file_name); ?>" style="max-width: 100px; border-radius: 4px; margin: 5px;">
                                                    </a>
                                                <?php else: ?>
                                                    <a href="/<?php echo htmlspecialchars($file); ?>" target="_blank"><?php echo htmlspecialchars($file_name); ?></a>
                                                <?php endif; ?>
                                            <?php endforeach; ?>
                                        </div>
                                    <?php endif; ?>
                                </div>
                                <?php if ($msg['isRead']): ?>
                                    <i class='bx bx-check-double' title="Read" style="font-size: 12px; color: #666;"></i>
                                <?php endif; ?>
                            <?php endif; ?>
                        </div>
                    <?php endforeach; ?>
                <?php endif; ?>
            </div>

            <?php if ($ticket['status'] !== 'Closed'): ?>
                <div class="chat-input">
                    <form method="POST" enctype="multipart/form-data" style="display: flex; width: 100%;">
                        <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($_SESSION['csrf_token']); ?>">
                        <input type="hidden" name="send_message" value="1">
                        <div class="input-icons" style="display: flex; gap: 10px; margin-left: 10px;">
                            <span class="icon" onclick="document.querySelector('input[type=file]').click();" style="font-size: 18px; cursor: pointer; color: #666;">
                                <i class='bx bx-paperclip'></i>
                            </span>
                        </div>
                        <input type="text" name="message" placeholder="Type your message here">
                        <input type="file" name="files[]" multiple accept="image/*,application/pdf" style="display: none;">
                        <button type="submit">Send <i class='bx bx-send'></i></button>
                    </form>
                    <div class="file-preview" style="margin-top: 10px;"></div>
                </div>
            <?php elseif (!$ticket_feedback): ?>
                <div class="feedback-form">
                    <h3>Provide Feedback</h3>
                    <form method="POST">
                        <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($_SESSION['csrf_token']); ?>">
                        <input type="hidden" name="submit_feedback" value="1">
                        <label>Rating (1-5):</label>
                        <input type="number" name="rating" min="1" max="5" required>
                        <label>Comment:</label>
                        <textarea name="comment"></textarea>
                        <button type="submit">Submit Feedback</button>
                    </form>
                </div>
            <?php endif; ?>
        </div>
    </div>
    <?php require __DIR__ . '../../components/footer.php'; ?>

    <script>
        document.addEventListener('DOMContentLoaded', () => {
            // Scroll to bottom of chat
            const chatBody = document.querySelector('.chat-body');
            if (chatBody) {
                chatBody.scrollTop = chatBody.scrollHeight;
            }

            // File preview
            const fileInput = document.querySelector('input[type="file"]');
            const filePreview = document.querySelector('.file-preview');
            if (fileInput && filePreview) {
                fileInput.addEventListener('change', (e) => {
                    filePreview.innerHTML = '';
                    Array.from(e.target.files).forEach(file => {
                        const div = document.createElement('div');
                        div.style.margin = '5px';
                        if (file.type.startsWith('image/')) {
                            const img = document.createElement('img');
                            img.src = URL.createObjectURL(file);
                            img.style.maxWidth = '100px';
                            img.style.borderRadius = '4px';
                            div.appendChild(img);
                        } else {
                            const p = document.createElement('p');
                            p.textContent = file.name;
                            div.appendChild(p);
                        }
                        filePreview.appendChild(div);
                    });
                });
            }

            // Long polling for updates
            const userId = <?php echo $userId; ?>;
            const ticketId = <?php echo $ticketId; ?>;
            const csrfToken = '<?php echo htmlspecialchars($_SESSION['csrf_token']); ?>';
            let lastUpdate = '<?php echo $ticket['updatedAt']; ?>';
            let retryCount = 0;
            const maxRetries = 3;

            function pollUpdates() {
                fetch(`../functions/check_updates.php?userId=${userId}&ticketId=${ticketId}&lastUpdate=${encodeURIComponent(lastUpdate)}&context=ticket_messages}`)
                    .then(response => {
                        if (!response.ok) throw new Error(`HTTP error: ${response.status}`);
                        return response.json();
                    })
                    .then(data => {
                        retryCount = 0; // Reset retry count on success
                        if (data.success && data.messages && data.messages.length > 0) {
                            data.messages.forEach(msg => {
                                const isSent = msg.senderType === 'user';
                                const files = msg.files ? JSON.parse(msg.files) : [];
                                let fileHtml = files.length ? `<div class="files">${
                                    files.map(file => {
                                        const fileName = file.split('/').pop();
                                        const isImage = /\.(jpg|jpeg|png|gif)$/i.test(file);
                                        return isImage ?
                                            `<a href="/${file}" target="_blank"><img src="/${file}" alt="${fileName}" style="max-width: 100px; border-radius: 4px; margin: 5px;"></a>` :
                                            `<a href="/${file}" target="_blank">${fileName}</a>`;
                                    }).join('')
                                }</div>` : '';
                                const messageHtml = `
                                    <div class="message ${isSent ? 'sent' : 'received'}">
                                        ${!isSent ? '<img src="https://via.placeholder.com/30" alt="Profile" class="profile-pic">' : ''}
                                        <div class="message-content">
                                            <p>${msg.message.replace(/\n/g, '<br>')}</p>
                                            <span class="timestamp">${new Date(msg.createdAt).toLocaleTimeString('en-US', { hour: 'numeric', minute: '2-digit', hour12: true })}</span>
                                            ${fileHtml}
                                        </div>
                                        ${isSent && msg.isRead ? '<i class="bx bx-check-double" title="Read" style="font-size: 12px; color: #666;"></i>' : ''}
                                    </div>`;
                                chatBody.insertAdjacentHTML('beforeend', messageHtml);
                            });
                            chatBody.scrollTop = chatBody.scrollHeight;
                        }
                        if (data.ticket) {
                            const statusSpan = document.querySelector('.ticket-info .status');
                            if (statusSpan) {
                                statusSpan.className = `status ${data.ticket.status.toLowerCase()}`;
                                statusSpan.textContent = data.ticket.status;
                            }
                            const prioritySpan = document.querySelector('.ticket-info .priority');
                            if (prioritySpan) {
                                prioritySpan.className = `priority ${data.ticket.priority.toLowerCase()}`;
                                prioritySpan.textContent = data.ticket.priority;
                            }
                            const updatedP = document.querySelector('.ticket-info p:last-child') || document.createElement('p');
                            updatedP.textContent = `Updated: ${new Date(data.ticket.updatedAt).toLocaleString('en-US', { month: 'long', day: 'numeric', year: 'numeric', hour: 'numeric', minute: '2-digit', hour12: true })}`;
                            if (!updatedP.parentNode) document.querySelector('.ticket-info').appendChild(updatedP);
                            lastUpdate = data.ticket.updatedAt;
                            if (data.ticket.status === 'Closed') {
                                const chatInput = document.querySelector('.chat-input');
                                if (chatInput) chatInput.remove();
                                if (!<?php echo json_encode($ticket_feedback); ?>) {
                                    const feedbackForm = `
                                        <div class="feedback-form">
                                            <h3>Provide Feedback</h3>
                                            <form method="POST">
                                                <input type="hidden" name="csrf_token" value="${csrfToken}">
                                                <input type="hidden" name="submit_feedback" value="1">
                                                <label>Rating (1-5):</label>
                                                <input type="number" name="rating" min="1" max="5" required>
                                                <label>Comment:</label>
                                                <textarea name="comment"></textarea>
                                                <button type="submit">Submit Feedback</button>
                                            </form>
                                        </div>`;
                                    chatBody.insertAdjacentHTML('afterend', feedbackForm);
                                }
                            }
                        }
                        // Continue polling immediately (long polling)
                        pollUpdates();
                    })
                    .catch(error => {
                        console.error('Poll error:', error);
                        if (retryCount < maxRetries) {
                            retryCount++;
                            setTimeout(pollUpdates, 5000 * retryCount); // Exponential backoff
                        } else {
                            showAlert('error', 'Error', 'Failed to fetch updates. Please refresh the page.');
                        }
                    });
            }
            pollUpdates();
        });
    </script>
</body>
</html>