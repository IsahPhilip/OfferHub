<?php
session_start();
require __DIR__ . '/../../config/config.php';
require __DIR__ . '/../../functions/alert_helper.php';
require __DIR__ . '/../../functions/activity_logger.php';

$user_id = $_SESSION['user_id'] ?? null;

// Generate CSRF token
if (!isset($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}

if (!$user_id) {
    setAlert('error', 'Error', 'You must be logged in to view tickets.');
    error_log("Unauthorized access attempt to tickets.php");
    header('Location: ../../index.php');
    exit;
}

// Directory for file uploads
$upload_dir = __DIR__ . '../../public/uploads/tickets/';
if (!is_dir($upload_dir)) {
    mkdir($upload_dir, 0755, true);
}

// Handle ticket creation with file uploads
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['create_ticket']) && $_POST['csrf_token'] === $_SESSION['csrf_token']) {
    $subject = trim($_POST['subject'] ?? '');
    $category = trim($_POST['category'] ?? '');
    $priority = trim($_POST['priority'] ?? 'Medium');
    $message = trim($_POST['message'] ?? '');

    if (empty($subject) || empty($message)) {
        setAlert('error', 'Error', 'Subject and message are required.');
    } elseif (!in_array($priority, ['Low', 'Medium', 'High', 'Urgent'])) {
        setAlert('error', 'Error', 'Invalid priority selected.');
    } else {
        $ticket_query = "INSERT INTO tickets (userId, subject, category, priority, status) VALUES (?, ?, ?, ?, 'Pending')";
        $ticket_stmt = mysqli_prepare($conn, $ticket_query);
        mysqli_stmt_bind_param($ticket_stmt, "isss", $user_id, $subject, $category, $priority);
        mysqli_stmt_execute($ticket_stmt);
        $ticket_id = mysqli_insert_id($conn);
        mysqli_stmt_close($ticket_stmt);

        // Handle file uploads
        $file_paths = [];
        if (!empty($_FILES['files']['name'][0])) {
            $allowed_types = ['image/jpeg', 'image/png', 'application/pdf', 'application/docx'];
            $max_size = 5 * 1024 * 1024; // 5MB
            foreach ($_FILES['files']['name'] as $key => $name) {
                if ($_FILES['files']['error'][$key] === UPLOAD_ERR_OK) {
                    $file_type = $_FILES['files']['type'][$key];
                    $file_size = $_FILES['files']['size'][$key];
                    $file_tmp = $_FILES['files']['tmp_name'][$key];
                    $file_ext = pathinfo($name, PATHINFO_EXTENSION);
                    $file_name = $ticket_id . '_' . time() . '_' . $key . '.' . $file_ext;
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

        $message_query = "INSERT INTO ticket_messages (ticketId, senderId, senderType, message, files) VALUES (?, ?, 'user', ?, ?)";
        $message_stmt = mysqli_prepare($conn, $message_query);
        $files_json = !empty($file_paths) ? json_encode($file_paths) : null;
        mysqli_stmt_bind_param($message_stmt, "iiss", $ticket_id, $user_id, $message, $files_json);
        mysqli_stmt_execute($message_stmt);
        mysqli_stmt_close($message_stmt);

        logActivity($conn, 'create_ticket', ['ticket_id' => $ticket_id, 'subject' => $subject], $user_id);
        setAlert('success', 'Success', 'Ticket created successfully.');
        header('Location: tickets.php');
        exit;
    }
}

// Fetch tickets
$ticket_query = "
    SELECT t.ticketId, t.subject, t.status, t.priority, t.category, t.createdAt, t.updatedAt
    FROM tickets t
    WHERE t.userId = ? AND t.archived = 0
    ORDER BY t.createdAt DESC
";
$ticket_stmt = mysqli_prepare($conn, $ticket_query);
mysqli_stmt_bind_param($ticket_stmt, "i", $user_id);
mysqli_stmt_execute($ticket_stmt);
$tickets = mysqli_fetch_all(mysqli_stmt_get_result($ticket_stmt), MYSQLI_ASSOC);
mysqli_stmt_close($ticket_stmt);

logActivity($conn, 'view_tickets', [], $user_id);
?>

<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Support Tickets - OfferHub</title>
    <link rel="stylesheet" href="../../public/assets/css/style.css">
    <link rel="stylesheet" href="../../public/assets/css/ticket.css">
    <link href="https://unpkg.com/boxicons@2.1.2/css/boxicons.min.css" rel="stylesheet">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.0.0/css/all.min.css">
</head>
<body>
    <?php require __DIR__ . '../../components/header.php'; ?>
    <?php require __DIR__ . '/../../functions/alert.php'; ?>

    <div class="container">
        <div class="container-header">
            <div class="breadcrumb">
                <a href="../../index.php">Home</a> > <span>Support Tickets</span>
            </div>
        </div>

        <div class="tickets-container">
            <h2>Support Tickets</h2>
            <a href="#" class="create-ticket-btn" id="create-ticket-btn">Create Ticket</a>
            <div class="create-ticket-form" id="create-ticket-form">
                <h4>Create a New Ticket</h4>
                <form method="POST" enctype="multipart/form-data">
                    <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($_SESSION['csrf_token']); ?>">
                    <div class="input-group">
                        <input type="text" name="subject" placeholder="Subject" required>
                    </div>
                    <div class="input-group">
                        <select name="category" required>
                            <option value="" disabled selected>Select Category</option>
                            <option value="Order Issue">Order Issue</option>
                            <option value="Payment Issue">Payment Issue</option>
                            <option value="Account Issue">Account Issue</option>
                            <option value="Other">Other</option>
                        </select>
                    </div>
                    <div class="input-group">
                        <select name="priority" required>
                            <option value="Low">Low</option>
                            <option value="Medium" selected>Medium</option>
                            <option value="High">High</option>
                            <option value="Urgent">Urgent</option>
                        </select>
                    </div>
                    <textarea name="message" placeholder="Describe your issue..." required></textarea>
                    <input type="file" name="files[]" multiple accept="image/jpeg,image/png,application/pdf, application/docx" style="display: none;">
                    <div class="file-preview"></div>
                    <div class="input-icons" style="display: flex; gap: 10px; margin-left: 10px;">
                        <span class="icon" onclick="document.querySelector('input[type=file]').click();" style="font-size: 18px; cursor: pointer; color: #666;">
                            <i class='bx bx-paperclip'></i> Attach file(s)
                        </span>
                    </div>
                    <button type="submit" name="create_ticket">Submit Ticket</button>
                </form>
            </div>

            <div class="ticket-list">
                <?php if (empty($tickets)): ?>
                    <p>No tickets found.</p>
                <?php else: ?>
                    <?php foreach ($tickets as $ticket): ?>
                        <div class="ticket-card" data-ticket-id="<?php echo $ticket['ticketId']; ?>">
                            <h3><?php echo htmlspecialchars($ticket['subject']); ?></h3>
                            <p><strong>Status:</strong> <span class="status <?php echo htmlspecialchars(strtolower($ticket['status'])); ?>"><?php echo htmlspecialchars($ticket['status']); ?></span></p>
                            <p><strong>Priority:</strong> <?php echo htmlspecialchars($ticket['priority']); ?></p>
                            <p><strong>Category:</strong> <?php echo htmlspecialchars($ticket['category'] ?: 'N/A'); ?></p>
                            <p><strong>Created:</strong> <?php echo htmlspecialchars(date('F j, Y, g:i A', strtotime($ticket['createdAt']))); ?></p>
                        </div>
                    <?php endforeach; ?>
                <?php endif; ?>
            </div>
        </div>
    </div>

    <?php require __DIR__ . '../../components/footer.php'; ?>

    <script>
        document.addEventListener('DOMContentLoaded', () => {
            // Toggle create ticket form
            const createTicketBtn = document.getElementById('create-ticket-btn');
            const createTicketForm = document.getElementById('create-ticket-form');
            createTicketBtn.addEventListener('click', () => {
                createTicketForm.classList.toggle('active');
                createTicketBtn.style.display = createTicketForm.classList.contains('active') ? 'none' : 'inline-block';
            });

            // Redirect to ticket_view.php on ticket card click
            function attachTicketListeners() {
                document.querySelectorAll('.ticket-card').forEach(card => {
                    card.addEventListener('click', () => {
                        const ticketId = card.dataset.ticketId;
                        window.location.href = `ticket_view.php?ticketId=${ticketId}&csrf_token=<?php echo urlencode($_SESSION['csrf_token']); ?>`;
                    });
                });
            }
            attachTicketListeners();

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

            // Short polling for ticket list updates
            let lastUpdate = '<?php echo !empty($tickets) ? max(array_column($tickets, 'updatedAt')) : date('Y-m-d H:i:s'); ?>';
            function pollTickets() {
                fetch(`../functions/check_updates.php?userId=<?php echo $user_id; ?>&lastUpdate=${encodeURIComponent(lastUpdate)}&context=ticket_list`)
                    .then(response => response.json())
                    .then(data => {
                        if (data.tickets && data.tickets.length > 0) {
                            const ticketList = document.querySelector('.ticket-list');
                            data.tickets.forEach(ticket => {
                                const existingCard = document.querySelector(`.ticket-card[data-ticket-id="${ticket.ticketId}"]`);
                                const ticketHtml = `
                                    <div class="ticket-card" data-ticket-id="${ticket.ticketId}">
                                        <h3>${ticket.subject}</h3>
                                        <p><strong>Status:</strong> <span class="status ${ticket.status.toLowerCase()}">${ticket.status}</span></p>
                                        <p><strong>Priority:</strong> ${ticket.priority}</p>
                                        <p><strong>Category:</strong> ${ticket.category || 'N/A'}</p>
                                        <p><strong>Created:</strong> ${new Date(ticket.createdAt).toLocaleString('en-US', { month: 'long', day: 'numeric', year: 'numeric', hour: 'numeric', minute: '2-digit', hour12: true })}</p>
                                    </div>`;
                                if (existingCard) {
                                    existingCard.outerHTML = ticketHtml;
                                } else {
                                    ticketList.insertAdjacentHTML('afterbegin', ticketHtml);
                                }
                            });
                            lastUpdate = data.lastUpdate;
                            attachTicketListeners();
                        }
                    })
                    .catch(error => {
                        console.error('Poll error:', error);
                    });
            }
            setInterval(pollTickets, 5000); // Poll every 5 seconds
        });
    </script>
</body>
</html>