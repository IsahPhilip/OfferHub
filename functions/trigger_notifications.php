<?php
require_once __DIR__ . '/notification_helper.php';

function triggerOrderNotification($userId, $orderId) {
    global $conn;

    // Validate order exists and fetch details
    $query = "SELECT orderId, orderNumber FROM orders WHERE orderId = ? AND userId = ?";
    $stmt = mysqli_prepare($conn, $query);
    mysqli_stmt_bind_param($stmt, 'ii', $orderId, $userId);
    mysqli_stmt_execute($stmt);
    $result = mysqli_stmt_get_result($stmt);
    $order = mysqli_fetch_assoc($result);
    mysqli_stmt_close($stmt);

    if (!$order) {
        error_log("triggerOrderNotification: Order ID $orderId does not exist for user ID $userId");
        return false;
    }

    $title = "Order #{$order['orderNumber']} Confirmed";
    $message = "Your order #{$order['orderNumber']} has been confirmed and will be shipped soon.";
    $link = "../../public/pages/order.php?order_id=$orderId";
    $icon = '../assets/icons/order.png';
    $success = sendUserNotification($userId, 'order', $title, $message, $icon, $link);

    // Notify all admins with relevant permissions
    if ($success) {
        $adminQuery = "SELECT adminId FROM admins WHERE role = 'super_admin' OR permissions LIKE '%view_orders%'";
        $adminResult = mysqli_query($conn, $adminQuery);
        if ($adminResult) {
            while ($admin = mysqli_fetch_assoc($adminResult)) {
                $adminTitle = "New Order #{$order['orderNumber']}";
                $adminMessage = "A new order #{$order['orderNumber']} has been placed by user ID $userId.";
                $adminLink = "orders.php?order_id=$orderId";
                sendAdminNotification($admin['adminId'], 'order', $adminTitle, $adminMessage, $icon, $adminLink);
            }
            mysqli_free_result($adminResult);
        } else {
            error_log("triggerOrderNotification: Failed to fetch admins: " . mysqli_error($conn));
        }
    }
    return $success;
}

function triggerTicketNotification($userId, $ticketId) {
    global $conn;

    // Validate ticket exists and fetch details
    $query = "SELECT ticketId, subject, userId FROM tickets WHERE ticketId = ? AND userId = ?";
    $stmt = mysqli_prepare($conn, $query);
    mysqli_stmt_bind_param($stmt, 'ii', $ticketId, $userId);
    mysqli_stmt_execute($stmt);
    $result = mysqli_stmt_get_result($stmt);
    $ticket = mysqli_fetch_assoc($result);
    mysqli_stmt_close($stmt);

    if (!$ticket) {
        error_log("triggerTicketNotification: Ticket ID $ticketId does not exist for user ID $userId");
        return false;
    }

    $title = "New Ticket Message: {$ticket['subject']}";
    $message = "You have a new message in your ticket: " . htmlspecialchars($ticket['subject']);
    $link = "../../public/pages/ticket.php?ticketId=$ticketId";
    $icon = '../assets/icons/ticket.png';
    $success = sendUserNotification($userId, 'chat', $title, $message, $icon, $link, $ticketId, ['in_app', 'email', 'push', 'sms']);

    // Notify all admins with relevant permissions
    if ($success) {
        $adminQuery = "SELECT adminId FROM admins WHERE role = 'super_admin' OR permissions LIKE '%manage_tickets%'";
        $adminResult = mysqli_query($conn, $adminQuery);
        if ($adminResult) {
            while ($admin = mysqli_fetch_assoc($adminResult)) {
                $adminTitle = "New Ticket Message #{$ticketId}";
                $adminMessage = "User ID $userId sent a new message in ticket: " . htmlspecialchars($ticket['subject']);
                $adminLink = "ticket.php?ticketId=$ticketId";
                sendAdminNotification($admin['adminId'], 'chat', $adminTitle, $adminMessage, $icon, $adminLink, $ticketId);
            }
            mysqli_free_result($adminResult);
        } else {
            error_log("triggerTicketNotification: Failed to fetch admins: " . mysqli_error($conn));
        }
    }
    return $success;
}

function triggerNearbyDealNotification($userId, $dealId) {
    global $conn;

    // Validate deal exists and fetch details
    $query = "SELECT dealId, title FROM deals WHERE dealId = ?";
    $stmt = mysqli_prepare($conn, $query);
    mysqli_stmt_bind_param($stmt, 'i', $dealId);
    mysqli_stmt_execute($stmt);
    $result = mysqli_stmt_get_result($stmt);
    $deal = mysqli_fetch_assoc($result);
    mysqli_stmt_close($stmt);

    if (!$deal) {
        error_log("triggerNearbyDealNotification: Deal ID $dealId does not exist");
        return false;
    }

    $title = "Nearby Deal: {$deal['title']}";
    $message = "A new deal, {$deal['title']}, is available near your location!";
    $link = "../../public/pages/shop.php?deal_id=$dealId";
    $icon = '../assets/icons/deal.png';
    return sendUserNotification($userId, 'nearby_deal', $title, $message, $icon, $link);
}

function triggerFlashSaleNotification($userId, $saleId) {
    global $conn;

    // Validate sale exists and fetch details
    $query = "SELECT saleId, name FROM sales WHERE saleId = ?";
    $stmt = mysqli_prepare($conn, $query);
    mysqli_stmt_bind_param($stmt, 'i', $saleId);
    mysqli_stmt_execute($stmt);
    $result = mysqli_stmt_get_result($stmt);
    $sale = mysqli_fetch_assoc($result);
    mysqli_stmt_close($stmt);

    if (!$sale) {
        error_log("triggerFlashSaleNotification: Sale ID $saleId does not exist");
        return false;
    }

    $title = "Flash Sale: {$sale['name']}";
    $message = "Don't miss our limited-time flash sale: {$sale['name']}!";
    $link = "../../public/pages/shop.php?sale_id=$saleId";
    $icon = '../assets/icons/sale.png';
    return sendPromoNotification($userId, 'flash_sale', $title, $message, $icon, $link);
}

function triggerAnnouncementNotification($userId, $announcementId) {
    global $conn;

    // Validate announcement exists and fetch details
    $query = "SELECT announcementId, title FROM announcements WHERE announcementId = ?";
    $stmt = mysqli_prepare($conn, $query);
    mysqli_stmt_bind_param($stmt, 'i', $announcementId);
    mysqli_stmt_execute($stmt);
    $result = mysqli_stmt_get_result($stmt);
    $announcement = mysqli_fetch_assoc($result);
    mysqli_stmt_close($stmt);

    if (!$announcement) {
        error_log("triggerAnnouncementNotification: Announcement ID $announcementId does not exist");
        return false;
    }

    $title = "New Announcement: {$announcement['title']}";
    $message = "Check out our latest announcement: {$announcement['title']}!";
    $link = "../../public/pages/announcements.php?announcement_id=$announcementId";
    $icon = '../assets/icons/announcement.png';
    return sendUserNotification($userId, 'announcement', $title, $message, $icon, $link);
}
?>