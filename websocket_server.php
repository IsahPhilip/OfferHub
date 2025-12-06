<?php
require_once __DIR__ . '/vendor/autoload.php';
require_once __DIR__ . '/config/config.php';

use Ratchet\MessageComponentInterface;
use Ratchet\ConnectionInterface;

class TicketChat implements MessageComponentInterface {
    private $clients;
    private $userConnections;
    private $adminConnections;

    public function __construct() {
        $this->clients = new \SplObjectStorage;
        $this->userConnections = [];
        $this->adminConnections = [];
    }

    public function onOpen(ConnectionInterface $conn) {
        $this->clients->attach($conn);
        echo "New connection! ({$conn->resourceId})\n";
    }

    public function onMessage(ConnectionInterface $from, $msg) {
        global $conn; // Database connection from config.php
        $data = json_decode($msg, true);
        if (!$data || !isset($data['type'])) {
            return;
        }

        switch ($data['type']) {
            case 'auth':
                $userId = (int)($data['userId'] ?? 0);
                $isAdmin = filter_var($data['isAdmin'] ?? false, FILTER_VALIDATE_BOOLEAN);

                // Verify CSRF token
                $table = $isAdmin ? 'admin' : 'users';
                $idField = $isAdmin ? 'adminId' : 'userId';
                $query = "SELECT $idField FROM $table WHERE $idField = ?";
                $stmt = mysqli_prepare($conn, $query);
                mysqli_stmt_bind_param($stmt, 'i', $userId);
                mysqli_stmt_execute($stmt);
                $result = mysqli_stmt_get_result($stmt);
                $valid = mysqli_num_rows($result) > 0;
                mysqli_stmt_close($stmt);

                if ($valid) {
                    if ($isAdmin) {
                        $this->adminConnections[$from->resourceId] = $from;
                    } else {
                        $this->userConnections[$userId][$from->resourceId] = $from;
                    }
                    $from->send(json_encode(['success' => true, 'type' => 'auth']));
                    // Send initial counts for admins or users
                    if ($isAdmin) {
                        $counts = $this->getAdminCounts($userId);
                    } else {
                        $counts = $this->getUserCounts($userId);
                    }
                    $from->send(json_encode([
                        'success' => true,
                        'type' => 'counts_update',
                        'unreadCount' => $counts['unreadCount']
                    ]));
                } else {
                    $from->send(json_encode(['success' => false, 'error' => 'Invalid authentication']));
                    $from->close();
                }
                break;

            case 'notification':
                $userId = (int)($data['recipientId'] ?? 0);
                $recipientType = $data['recipientType'] ?? 'user';
                $notification = $data['notification'] ?? null;

                if ($userId && $notification) {
                    if ($recipientType === 'admin') {
                        // Check admin's in_app_notifications setting
                        $query = "SELECT in_app_notifications FROM admin_settings WHERE adminId = ?";
                        $stmt = mysqli_prepare($conn, $query);
                        mysqli_stmt_bind_param($stmt, 'i', $userId);
                        mysqli_stmt_execute($stmt);
                        $result = mysqli_stmt_get_result($stmt);
                        $settings = mysqli_fetch_assoc($result) ?: ['in_app_notifications' => 1];
                        mysqli_stmt_close($stmt);

                        if ($settings['in_app_notifications']) {
                            foreach ($this->adminConnections as $client) {
                                $client->send(json_encode([
                                    'success' => true,
                                    'type' => 'notification',
                                    'notification' => $notification
                                ]));
                            }
                        }
                        // Send updated counts for admin
                        $counts = $this->getAdminCounts($userId);
                        foreach ($this->adminConnections as $client) {
                            $client->send(json_encode([
                                'success' => true,
                                'type' => 'counts_update',
                                'unreadCount' => $counts['unreadCount']
                            ]));
                        }
                    } else {
                        // Existing user notification handling
                        if (isset($this->userConnections[$userId])) {
                            $query = "SELECT doNotDisturb FROM users WHERE userId = ?";
                            $stmt = mysqli_prepare($conn, $query);
                            mysqli_stmt_bind_param($stmt, 'i', $userId);
                            mysqli_stmt_execute($stmt);
                            $result = mysqli_stmt_get_result($stmt);
                            $user = mysqli_fetch_assoc($result);
                            mysqli_stmt_close($stmt);

                            if (!$user['doNotDisturb']) {
                                foreach ($this->userConnections[$userId] as $client) {
                                    $client->send(json_encode([
                                        'success' => true,
                                        'type' => 'notification',
                                        'notification' => $notification
                                    ]));
                                }
                            }
                            $counts = $this->getUserCounts($userId);
                            foreach ($this->userConnections[$userId] as $client) {
                                $client->send(json_encode([
                                    'success' => true,
                                    'type' => 'counts_update',
                                    'unreadCount' => $counts['unreadCount'],
                                    'cartCount' => $counts['cartCount']
                                ]));
                            }
                        }
                    }
                }
                break;

            case 'cart_update':
                if (isset($data['userId']) && isset($this->userConnections[$data['userId']])) {
                    $userId = (int)$data['userId'];
                    $counts = $this->getUserCounts($userId);
                    foreach ($this->userConnections[$userId] as $client) {
                        $client->send(json_encode([
                            'success' => true,
                            'type' => 'counts_update',
                            'unreadCount' => $counts['unreadCount'],
                            'cartCount' => $counts['cartCount']
                        ]));
                    }
                }
                break;
            case 'ticket_message':
                error_log("Received ticket_message: " . print_r($data, true));
                $ticketId = (int)($data['ticketId'] ?? 0);
                $message = $data['message'] ?? '';
                $senderId = (int)($data['senderId'] ?? 0);
                $senderType = $data['senderType'] ?? 'user';
                $files = !empty($data['files']) ? json_encode($data['files']) : null;
                if ($ticketId <= 0 || $senderId <= 0 || (empty($message) && empty($data['files']))) {
                    $from->send(json_encode(['success' => false, 'error' => 'Invalid message data']));
                    return;
                }
                // Verify ticket and sender
                $table = $senderType === 'admin' ? 'admin' : 'users';
                $idField = $senderType === 'admin' ? 'adminId' : 'userId';
                $nameField = $senderType === 'admin' ? 'adminName' : 'userName';
                $imageField = $senderType === 'admin' ? 'adminImage' : 'userImage';
                $query = "SELECT $idField, $nameField AS senderName, $imageField AS senderImage FROM $table WHERE $idField = ?";
                $stmt = mysqli_prepare($conn, $query);
                mysqli_stmt_bind_param($stmt, 'i', $senderId);
                mysqli_stmt_execute($stmt);
                $sender = mysqli_stmt_get_result($stmt)->fetch_assoc();
                if (!$sender) {
                    $from->send(json_encode(['success' => false, 'error' => 'Invalid sender']));
                    mysqli_stmt_close($stmt);
                    return;
                }
                mysqli_stmt_close($stmt);
                $query = "SELECT ticketId, userId, status FROM tickets WHERE ticketId = ? AND archived = 0";
                $stmt = mysqli_prepare($conn, $query);
                mysqli_stmt_bind_param($stmt, 'i', $ticketId);
                mysqli_stmt_execute($stmt);
                $ticket = mysqli_stmt_get_result($stmt)->fetch_assoc();
                if (!$ticket) {
                    $from->send(json_encode(['success' => false, 'error' => 'Ticket not found']));
                    mysqli_stmt_close($stmt);
                    return;
                }
                mysqli_stmt_close($stmt);
                // Insert message
                mysqli_begin_transaction($conn);
                try {
                    $query = "INSERT INTO ticket_messages (ticketId, senderId, senderType, message, files, createdAt, isRead) VALUES (?, ?, ?, ?, ?, NOW(), 0)";
                    $stmt = mysqli_prepare($conn, $query);
                    mysqli_stmt_bind_param($stmt, 'iisss', $ticketId, $senderId, $senderType, $message, $files);
                    if (!mysqli_stmt_execute($stmt)) {
                        throw new Exception('Database error: ' . mysqli_error($conn));
                    }
                    $messageId = mysqli_insert_id($conn);
                    mysqli_stmt_close($stmt);
                    // Update ticket status
                    if ($ticket['status'] === 'Pending') {
                        $query = "UPDATE tickets SET status = 'Opened', updatedAt = NOW() WHERE ticketId = ?";
                        $stmt = mysqli_prepare($conn, $query);
                        mysqli_stmt_bind_param($stmt, 'i', $ticketId);
                        mysqli_stmt_execute($stmt);
                        mysqli_stmt_close($stmt);
                    }
                    // Log action
                    $query = "INSERT INTO audit_logs (adminId, action, resource, ip, createdAt) VALUES (?, 'send_message', ?, ?, NOW())";
                    $stmt = mysqli_prepare($conn, $query);
                    $resource = 'ticket_' . $ticketId . '_message_' . $messageId;
                    $ip = $_SERVER['REMOTE_ADDR'];
                    mysqli_stmt_bind_param($stmt, 'iss', $senderId, $resource, $ip);
                    mysqli_stmt_execute($stmt);
                    mysqli_stmt_close($stmt);
                    // Send notification to user
                    if ($senderType === 'admin') {
                        sendUserNotification(
                            $ticket['userId'],
                            'chat',
                            "New Reply in Ticket #$ticketId",
                            "A staff member has replied to your ticket.",
                            '../assets/icons/bell.png',
                            "../../public/pages/ticket_view.php?ticketId=$ticketId",
                            $ticketId
                        );
                    }
                    // Notify admins
                    $query = "SELECT adminId FROM admin WHERE status != 'Deactivated' AND adminId != ?";
                    $stmt = mysqli_prepare($conn, $query);
                    mysqli_stmt_bind_param($stmt, 'i', $senderId);
                    mysqli_stmt_execute($stmt);
                    $result = mysqli_stmt_get_result($stmt);
                    while ($admin = mysqli_fetch_assoc($result)) {
                        sendAdminNotification(
                            $admin['adminId'],
                            'chat',
                            "New Message in Ticket #$ticketId",
                            "A new message was sent in ticket #$ticketId.",
                            '../assets/icons/ticket.png',
                            "ticket_chat.php?ticketId=$ticketId",
                            $ticketId
                        );
                    }
                    mysqli_stmt_close($stmt);
                    // Send WebSocket response
                    $notification = [
                        'success' => true,
                        'type' => 'ticket_message',
                        'message' => [
                            'messageId' => $messageId,
                            'ticketId' => $ticketId,
                            'senderId' => $senderId,
                            'senderType' => $senderType,
                            'senderName' => $sender['senderName'] ?? 'Unknown',
                            'senderImage' => $sender['senderImage'] ?? null,
                            'message' => $message,
                            'files' => $data['files'] ?? [],
                            'createdAt' => date('Y-m-d H:i:s'),
                            'isRead' => 0
                        ]
                    ];
                    if ($senderType === 'admin') {
                        if (isset($this->userConnections[$ticket['userId']])) {
                            foreach ($this->userConnections[$ticket['userId']] as $client) {
                                if ($client['ticketId'] == $ticketId || $client['ticketId'] == 0) {
                                    $client['conn']->send(json_encode($notification));
                                }
                            }
                        }
                        if (isset($this->adminConnections[$from->resourceId])) {
                            $from->send(json_encode($notification));
                        }
                    }
                    mysqli_commit($conn);
                } catch (Exception $e) {
                    mysqli_rollback($conn);
                    error_log("WebSocket ticket_message: Failed for ticketId: $ticketId, senderId: $senderId, Error: " . $e->getMessage());
                    $from->send(json_encode(['success' => false, 'error' => $e->getMessage()]));
                    return;
                }
                break;
        }
    }

    public function onClose(ConnectionInterface $conn) {
        $this->clients->detach($conn);
        unset($this->adminConnections[$conn->resourceId]);
        foreach ($this->userConnections as $userId => $connections) {
            unset($this->userConnections[$userId][$conn->resourceId]);
            if (empty($this->userConnections[$userId])) {
                unset($this->userConnections[$userId]);
            }
        }
        echo "Connection closed! ({$conn->resourceId})\n";
    }

    public function onError(ConnectionInterface $conn, \Exception $e) {
        echo "An error occurred: {$e->getMessage()}\n";
        $conn->close();
    }

    private function getUserCounts($userId) {
        global $conn;
        $query = "
            SELECT 
                (SELECT COUNT(*) FROM notifications WHERE recipientId = ? AND recipientType = 'user' AND isRead = 0) AS unread_count,
                (SELECT SUM(quantity) FROM cart WHERE userId = ?) AS cart_count
        ";
        $stmt = mysqli_prepare($conn, $query);
        mysqli_stmt_bind_param($stmt, 'ii', $userId, $userId);
        mysqli_stmt_execute($stmt);
        $result = mysqli_stmt_get_result($stmt);
        $row = mysqli_fetch_assoc($result);
        mysqli_stmt_close($stmt);
        return [
            'unreadCount' => (int)($row['unread_count'] ?? 0),
            'cartCount' => (int)($row['cart_count'] ?? 0)
        ];
    }

    private function getAdminCounts($adminId) {
        global $conn;
        $query = "
            SELECT COUNT(*) AS unread_count
            FROM notifications 
            WHERE recipientId = ? AND recipientType = 'admin' AND isRead = 0
        ";
        $stmt = mysqli_prepare($conn, $query);
        mysqli_stmt_bind_param($stmt, 'i', $adminId);
        mysqli_stmt_execute($stmt);
        $result = mysqli_stmt_get_result($stmt);
        $row = mysqli_fetch_assoc($result);
        mysqli_stmt_close($stmt);
        return [
            'unreadCount' => (int)($row['unread_count'] ?? 0)
        ];
    }
}

$server = \Ratchet\Server\IoServer::factory(
    new \Ratchet\Http\HttpServer(
        new \Ratchet\WebSocket\WsServer(
            new TicketChat()
        )
    ),
    8080
);
$server->run();