<?php
session_start();
require_once __DIR__ . '/../../config/config.php';
require_once __DIR__ . '/../../functions/notification_helper.php';

header('Content-Type: application/json');

if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    echo json_encode(['success' => false, 'error' => 'Invalid request method']);
    exit;
}

$userId = isset($_GET['userId']) ? (int)$_GET['userId'] : 0;
$lastUpdate = $_GET['lastUpdate'] ?? date('Y-m-d H:i:s');
$context = isset($_GET['context']) ? $_GET['context'] : '';
$filter = isset($_GET['filter']) ? $_GET['filter'] : 'all';

if ($userId <= 0 || !in_array($context, ['header_counts', 'ticket_messages', 'notifications', 'cart_updates', 'order_confirmation_updates', 'order_history_updates'])) {
    header('Content-Type: application/json');
    echo json_encode(['success' => false, 'error' => 'Invalid parameters']);
    exit;
}

$response = ['success' => true, 'lastUpdate' => date('Y-m-d H:i:s')];

if ($context === 'header_counts') {
    $query = "
        SELECT 
            (SELECT COUNT(*) FROM notifications WHERE recipientId = ? AND recipientType = 'user' AND isRead = 0 AND createdAt <= ?) AS unread_count,
            (SELECT SUM(quantity) FROM cart WHERE userId = ?) AS cart_count
    ";
    $stmt = mysqli_prepare($conn, $query);
    mysqli_stmt_bind_param($stmt, 'isi', $userId, $lastUpdate, $userId);
    mysqli_stmt_execute($stmt);
    $result = mysqli_stmt_get_result($stmt);
    $row = mysqli_fetch_assoc($result);
    mysqli_stmt_close($stmt);

    echo json_encode([
        'success' => true,
        'unreadCount' => (int)($row['unread_count'] ?? 0),
        'cartCount' => (int)($row['cart_count'] ?? 0),
        'lastUpdate' => date('Y-m-d H:i:s')
    ]);
    exit;
} elseif ($context === 'ticket_messages') {
    $ticketId = isset($_GET['ticketId']) ? (int)$_GET['ticketId'] : 0;
    if ($ticketId <= 0) {
        header('Content-Type: application/json');
        echo json_encode(['success' => false, 'error' => 'Invalid ticket ID']);
        exit;
    }
    $query = "
        SELECT m.messageId, m.senderId, m.senderType, m.message, m.files, m.createdAt, m.isRead
        FROM ticket_messages m
        WHERE m.ticketId = ? AND m.createdAt > ?
        ORDER BY m.createdAt ASC
    ";
    $stmt = mysqli_prepare($conn, $query);
    mysqli_stmt_bind_param($stmt, 'is', $ticketId, $lastUpdate);
    mysqli_stmt_execute($stmt);
    $result = mysqli_stmt_get_result($stmt);
    $response['messages'] = mysqli_fetch_all($result, MYSQLI_ASSOC);
    mysqli_stmt_close($stmt);

    $query = "SELECT status, priority, updatedAt FROM tickets WHERE ticketId = ? AND userId = ? AND updatedAt > ?";
    $stmt = mysqli_prepare($conn, $query);
    mysqli_stmt_bind_param($stmt, 'iis', $ticketId, $userId, $lastUpdate);
    mysqli_stmt_execute($stmt);
    $result = mysqli_stmt_get_result($stmt);
    if ($ticket = mysqli_fetch_assoc($result)) {
        $response['ticket'] = $ticket;
    }
    mysqli_stmt_close($stmt);
} elseif ($context === 'notifications') {
    $whereClause = "WHERE userId = ? AND createdAt > ?";
    $params = [$userId, $lastUpdate];
    $types = 'is';
    if ($filter === 'unread') {
        $whereClause .= " AND isRead = 0";
    } elseif ($filter === 'read') {
        $whereClause .= " AND isRead = 1";
    } elseif ($filter === 'orders') {
        $whereClause .= " AND type = 'order'";
    } elseif ($filter === 'chats') {
        $whereClause .= " AND type = 'chat'";
    } elseif ($filter === 'announcement') {
        $whereClause .= " AND type = 'announcement'";
    } elseif ($filter === 'flash_sale') {
        $whereClause .= " AND type = 'flash_sale'";
    } elseif ($filter === 'nearby_deal') {
        $whereClause .= " AND type = 'nearby_deal'";
    }

    $query = "SELECT notificationId, title, message, type, link, icon, isRead, createdAt, ticketId FROM notifications $whereClause ORDER BY createdAt DESC";
    $stmt = mysqli_prepare($conn, $query);
    mysqli_stmt_bind_param($stmt, $types, ...$params);
    mysqli_stmt_execute($stmt);
    $result = mysqli_stmt_get_result($stmt);
    $notifications = mysqli_fetch_all($result, MYSQLI_ASSOC);
    mysqli_stmt_close($stmt);

    // Check DND status
    $query = "SELECT doNotDisturb FROM users WHERE userId = ?";
    $stmt = mysqli_prepare($conn, $query);
    mysqli_stmt_bind_param($stmt, 'i', $userId);
    mysqli_stmt_execute($stmt);
    $result = mysqli_stmt_get_result($stmt);
    $user = mysqli_fetch_assoc($result);
    mysqli_stmt_close($stmt);

    if ($user['doNotDisturb']) {
        echo json_encode(['success' => true, 'notifications' => [], 'lastUpdate' => date('Y-m-d H:i:s')]);
        exit;
    }

    // Check ticket existence for chat notifications
    $ticketExists = [];
    foreach ($notifications as $notification) {
        if ($notification['type'] === 'chat' && $notification['ticketId']) {
            $ticketId = (int)$notification['ticketId'];
            $checkQuery = "SELECT ticketId FROM tickets WHERE ticketId = ? AND userId = ? AND archived = 0";
            $stmt = mysqli_prepare($conn, $checkQuery);
            mysqli_stmt_bind_param($stmt, 'ii', $ticketId, $userId);
            mysqli_stmt_execute($stmt);
            $ticketExists[$notification['notificationId']] = mysqli_fetch_assoc(mysqli_stmt_get_result($stmt)) !== null;
            mysqli_stmt_close($stmt);
        }
    }

    $response['notifications'] = $notifications;
    $response['ticketExists'] = $ticketExists;
} elseif ($context === 'cart_updates') {
    $query = "
        SELECT c.cartId, c.productId, c.quantity, c.size, c.color, 
               p.name, p.price, p.discountPrice, p.stock, p.brandId, 
               pi.imageURL, c.updatedAt
        FROM cart c
        JOIN products p ON c.productId = p.productId
        LEFT JOIN product_images pi ON p.productId = pi.productId AND pi.isMain = TRUE
        WHERE c.userId = ? AND c.updatedAt > ?
    ";
    $stmt = mysqli_prepare($conn, $query);
    mysqli_stmt_bind_param($stmt, 'is', $userId, $lastUpdate);
    mysqli_stmt_execute($stmt);
    $result = mysqli_stmt_get_result($stmt);
    $response['cartItems'] = mysqli_fetch_all($result, MYSQLI_ASSOC);
    mysqli_stmt_close($stmt);

    $query = "SELECT notificationId, title, message, type, link, icon, isRead, createdAt, ticketId 
              FROM notifications 
              WHERE userId = ? AND type = 'order' AND createdAt > ?";
    $stmt = mysqli_prepare($conn, $query);
    mysqli_stmt_bind_param($stmt, 'is', $userId, $lastUpdate);
    mysqli_stmt_execute($stmt);
    $result = mysqli_stmt_get_result($stmt);
    $response['notifications'] = mysqli_fetch_all($result, MYSQLI_ASSOC);
    mysqli_stmt_close($stmt);
} elseif ($context === 'order_confirmation_updates') {
    $orderId = isset($_GET['orderId']) ? (int)$_GET['orderId'] : 0;
    if ($orderId <= 0) {
        header('Content-Type: application/json');
        echo json_encode(['success' => false, 'error' => 'Invalid order ID']);
        exit;
    }
    $query = "
        SELECT o.orderId, o.status, o.updatedAt
        FROM orders o
        WHERE o.orderId = ? AND o.userId = ? AND o.updatedAt > ? AND o.archived = 0 AND o.deletedAt IS NULL
    ";
    $stmt = mysqli_prepare($conn, $query);
    mysqli_stmt_bind_param($stmt, 'iis', $orderId, $userId, $lastUpdate);
    mysqli_stmt_execute($stmt);
    $result = mysqli_stmt_get_result($stmt);
    if ($order = mysqli_fetch_assoc($result)) {
        $response['order'] = $order;
    }
    mysqli_stmt_close($stmt);

    $query = "
        SELECT tracking_number, status, createdAt
        FROM order_tracking
        WHERE orderId = ? AND createdAt > ?
        ORDER BY createdAt DESC
        LIMIT 1
    ";
    $stmt = mysqli_prepare($conn, $query);
    mysqli_stmt_bind_param($stmt, 'is', $orderId, $lastUpdate);
    mysqli_stmt_execute($stmt);
    $result = mysqli_stmt_get_result($stmt);
    if ($tracking = mysqli_fetch_assoc($result)) {
        $response['tracking'] = $tracking;
    }
    mysqli_stmt_close($stmt);

    $query = "
        SELECT notificationId, title, message, type, link, icon, isRead, createdAt, ticketId 
        FROM notifications 
        WHERE userId = ? AND type = 'order' AND createdAt > ?
    ";
    $stmt = mysqli_prepare($conn, $query);
    mysqli_stmt_bind_param($stmt, 'is', $userId, $lastUpdate);
    mysqli_stmt_execute($stmt);
    $result = mysqli_stmt_get_result($stmt);
    $response['notifications'] = mysqli_fetch_all($result, MYSQLI_ASSOC);
    mysqli_stmt_close($stmt);
} elseif ($context === 'order_history_updates') {
    $query = "
        SELECT o.orderId, o.total, o.status, o.createdAt, p.paymentMethod, p.amount, p.paymentDate,
               (SELECT tracking_number FROM order_tracking WHERE orderId = o.orderId LIMIT 1) as tracking_number
        FROM orders o
        LEFT JOIN payments p ON o.orderId = p.orderId
        WHERE o.userId = ? AND o.createdAt > ? AND o.archived = 0 AND o.deletedAt IS NULL
    ";
    $stmt = mysqli_prepare($conn, $query);
    mysqli_stmt_bind_param($stmt, 'is', $userId, $lastUpdate);
    mysqli_stmt_execute($stmt);
    $result = mysqli_stmt_get_result($stmt);
    $response['orders'] = mysqli_fetch_all($result, MYSQLI_ASSOC);
    mysqli_stmt_close($stmt);

    // Fetch items for new orders
    $response['orderItems'] = [];
    foreach ($response['orders'] as $order) {
        $items_query = "
            SELECT oi.productId, oi.quantity, oi.size, oi.color, oi.price, oi.subtotal, p.name, pi.imageURL
            FROM order_items oi
            JOIN products p ON oi.productId = p.productId
            LEFT JOIN product_images pi ON p.productId = pi.productId AND pi.isMain = TRUE
            WHERE oi.orderId = ? AND p.deletedAt IS NULL
        ";
        $stmt = mysqli_prepare($conn, $items_query);
        mysqli_stmt_bind_param($stmt, 'i', $order['orderId']);
        mysqli_stmt_execute($stmt);
        $response['orderItems'][$order['orderId']] = mysqli_fetch_all(mysqli_stmt_get_result($stmt), MYSQLI_ASSOC);
        mysqli_stmt_close($stmt);
    }

    $query = "
        SELECT notificationId, title, message, type, link, icon, isRead, createdAt, ticketId 
        FROM notifications 
        WHERE userId = ? AND type = 'order' AND createdAt > ?
    ";
    $stmt = mysqli_prepare($conn, $query);
    mysqli_stmt_bind_param($stmt, 'is', $userId, $lastUpdate);
    mysqli_stmt_execute($stmt);
    $result = mysqli_stmt_get_result($stmt);
    $response['notifications'] = mysqli_fetch_all($result, MYSQLI_ASSOC);
    mysqli_stmt_close($stmt);
}

// Long polling logic
$startTime = time();
$timeout = 30; // 30 seconds
while (time() - $startTime < $timeout) {
    if ($context === 'notifications') {
        $stmt = mysqli_prepare($conn, $query);
        mysqli_stmt_bind_param($stmt, $types, ...$params);
        mysqli_stmt_execute($stmt);
        $result = mysqli_stmt_get_result($stmt);
        $newNotifications = mysqli_fetch_all($result, MYSQLI_ASSOC);
        mysqli_stmt_close($stmt);
        if (count($newNotifications) > count($response['notifications'])) {
            $response['notifications'] = $newNotifications;
            $ticketExists = [];
            foreach ($newNotifications as $notification) {
                if ($notification['type'] === 'chat' && $notification['ticketId']) {
                    $ticketId = (int)$notification['ticketId'];
                    $checkQuery = "SELECT ticketId FROM tickets WHERE ticketId = ? AND userId = ? AND archived = 0";
                    $stmt = mysqli_prepare($conn, $checkQuery);
                    mysqli_stmt_bind_param($stmt, 'ii', $ticketId, $userId);
                    mysqli_stmt_execute($stmt);
                    $ticketExists[$notification['notificationId']] = mysqli_fetch_assoc(mysqli_stmt_get_result($stmt)) !== null;
                    mysqli_stmt_close($stmt);
                }
            }
            $response['ticketExists'] = $ticketExists;
            $response['lastUpdate'] = date('Y-m-d H:i:s');
            break;
        }
    } elseif ($context === 'ticket_messages') {
        $ticketId = isset($_GET['ticketId']) ? (int)$_GET['ticketId'] : 0;
        if ($ticketId <= 0) {
            header('Content-Type: application/json');
            echo json_encode(['success' => false, 'error' => 'Invalid ticket ID']);
            exit;
        }
        $query = "
            SELECT m.messageId, m.senderId, m.senderType, m.message, m.files, m.createdAt, m.isRead,
                COALESCE(CASE WHEN m.senderType = 'user' THEN u.userName ELSE a.adminName END, 'Unknown') AS senderName
            FROM ticket_messages m
            LEFT JOIN users u ON m.senderId = u.userId AND m.senderType = 'user'
            LEFT JOIN admin a ON m.senderId = a.adminId AND m.senderType = 'admin'
            WHERE m.ticketId = ? AND m.createdAt > ?
            ORDER BY m.createdAt ASC
        ";
        $stmt = mysqli_prepare($conn, $query);
        mysqli_stmt_bind_param($stmt, 'is', $ticketId, $lastUpdate);
        mysqli_stmt_execute($stmt);
        $result = mysqli_stmt_get_result($stmt);
        $response['messages'] = mysqli_fetch_all($result, MYSQLI_ASSOC);
        mysqli_stmt_close($stmt);

        $query = "SELECT status, priority, updatedAt FROM tickets WHERE ticketId = ? AND userId = ? AND updatedAt > ?";
        $stmt = mysqli_prepare($conn, $query);
        mysqli_stmt_bind_param($stmt, 'iis', $ticketId, $userId, $lastUpdate);
        mysqli_stmt_execute($stmt);
        $result = mysqli_stmt_get_result($stmt);
        if ($ticket = mysqli_fetch_assoc($result)) {
            $response['ticket'] = $ticket;
        }
        mysqli_stmt_close($stmt);

        $response['useWebSocket'] = true; // Signal client to use WebSocket
    } elseif ($context === 'header_counts') {
        $stmt = mysqli_prepare($conn, $query);
        mysqli_stmt_bind_param($stmt, 'isi', $userId, $lastUpdate, $userId);
        mysqli_stmt_execute($stmt);
        $result = mysqli_stmt_get_result($stmt);
        $row = mysqli_fetch_assoc($result);
        if ((int)$row['unread_count'] !== $response['unreadCount'] || (int)$row['cart_count'] !== $response['cartCount']) {
            $response['unreadCount'] = (int)$row['unread_count'];
            $response['cartCount'] = (int)$row['cart_count'];
            $response['lastUpdate'] = date('Y-m-d H:i:s');
            break;
        }
        mysqli_stmt_close($stmt);
    } elseif ($context === 'cart_updates') {
        $stmt = mysqli_prepare($conn, $query);
        mysqli_stmt_bind_param($stmt, 'is', $userId, $lastUpdate);
        mysqli_stmt_execute($stmt);
        $result = mysqli_stmt_get_result($stmt);
        $newCartItems = mysqli_fetch_all($result, MYSQLI_ASSOC);
        mysqli_stmt_close($stmt);
        if (count($newCartItems) > count($response['cartItems'])) {
            $response['cartItems'] = $newCartItems;
            $query = "SELECT notificationId, title, message, type, link, icon, isRead, createdAt, ticketId 
                      FROM notifications 
                      WHERE userId = ? AND type = 'order' AND createdAt > ?";
            $stmt = mysqli_prepare($conn, $query);
            mysqli_stmt_bind_param($stmt, 'is', $userId, $lastUpdate);
            mysqli_stmt_execute($stmt);
            $result = mysqli_stmt_get_result($stmt);
            $response['notifications'] = mysqli_fetch_all($result, MYSQLI_ASSOC);
            mysqli_stmt_close($stmt);
            $response['lastUpdate'] = date('Y-m-d H:i:s');
            break;
        }
    } elseif ($context === 'order_confirmation_updates') {
        $orderId = isset($_GET['orderId']) ? (int)$_GET['orderId'] : 0;
        $stmt = mysqli_prepare($conn, $query);
        mysqli_stmt_bind_param($stmt, 'iis', $orderId, $userId, $lastUpdate);
        mysqli_stmt_execute($stmt);
        $result = mysqli_stmt_get_result($stmt);
        $newOrder = mysqli_fetch_assoc($result);
        mysqli_stmt_close($stmt);
        if ($newOrder && (!isset($response['order']) || $newOrder['updatedAt'] > $response['order']['updatedAt'])) {
            $response['order'] = $newOrder;
            $query = "
                SELECT tracking_number, status, createdAt
                FROM order_tracking
                WHERE orderId = ? AND createdAt > ?
                ORDER BY createdAt DESC
                LIMIT 1
            ";
            $stmt = mysqli_prepare($conn, $query);
            mysqli_stmt_bind_param($stmt, 'is', $orderId, $lastUpdate);
            mysqli_stmt_execute($stmt);
            $result = mysqli_stmt_get_result($stmt);
            if ($tracking = mysqli_fetch_assoc($result)) {
                $response['tracking'] = $tracking;
            }
            mysqli_stmt_close($stmt);
            $query = "
                SELECT notificationId, title, message, type, link, icon, isRead, createdAt, ticketId 
                FROM notifications 
                WHERE userId = ? AND type = 'order' AND createdAt > ?
            ";
            $stmt = mysqli_prepare($conn, $query);
            mysqli_stmt_bind_param($stmt, 'is', $userId, $lastUpdate);
            mysqli_stmt_execute($stmt);
            $result = mysqli_stmt_get_result($stmt);
            $response['notifications'] = mysqli_fetch_all($result, MYSQLI_ASSOC);
            mysqli_stmt_close($stmt);
            $response['lastUpdate'] = date('Y-m-d H:i:s');
            break;
        }
    } elseif ($context === 'order_history_updates') {
        $stmt = mysqli_prepare($conn, $query);
        mysqli_stmt_bind_param($stmt, 'is', $userId, $lastUpdate);
        mysqli_stmt_execute($stmt);
        $result = mysqli_stmt_get_result($stmt);
        $newOrders = mysqli_fetch_all($result, MYSQLI_ASSOC);
        mysqli_stmt_close($stmt);
        if (count($newOrders) > count($response['orders'])) {
            $response['orders'] = $newOrders;
            $response['orderItems'] = [];
            foreach ($newOrders as $order) {
                $items_query = "
                    SELECT oi.productId, oi.quantity, oi.size, oi.color, oi.price, oi.subtotal, p.name, pi.imageURL
                    FROM order_items oi
                    JOIN products p ON oi.productId = p.productId
                    LEFT JOIN product_images pi ON p.productId = pi.productId AND pi.isMain = TRUE
                    WHERE oi.orderId = ? AND p.deletedAt IS NULL
                ";
                $stmt = mysqli_prepare($conn, $items_query);
                mysqli_stmt_bind_param($stmt, 'i', $order['orderId']);
                mysqli_stmt_execute($stmt);
                $response['orderItems'][$order['orderId']] = mysqli_fetch_all(mysqli_stmt_get_result($stmt), MYSQLI_ASSOC);
                mysqli_stmt_close($stmt);
            }
            $query = "
                SELECT notificationId, title, message, type, link, icon, isRead, createdAt, ticketId 
                FROM notifications 
                WHERE userId = ? AND type = 'order' AND createdAt > ?
            ";
            $stmt = mysqli_prepare($conn, $query);
            mysqli_stmt_bind_param($stmt, 'is', $userId, $lastUpdate);
            mysqli_stmt_execute($stmt);
            $result = mysqli_stmt_get_result($stmt);
            $response['notifications'] = mysqli_fetch_all($result, MYSQLI_ASSOC);
            mysqli_stmt_close($stmt);
            $response['lastUpdate'] = date('Y-m-d H:i:s');
            break;
        }
    }
    usleep(500000); // Sleep 0.5 seconds
}

header('Content-Type: application/json');
echo json_encode($response);
exit;
?>