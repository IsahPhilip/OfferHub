<?php
require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../vendor/autoload.php';
use PHPMailer\PHPMailer\PHPMailer;
use Twilio\Rest\Client;

function sendEmailNotification($userId, $type, $title, $message, $icon = '../assets/icons/bell.png', $link = '#', $isPromo = false) {
    global $conn;
    $channel = $isPromo ? 'promo_email' : 'email';
    
    // Validate content length
    if (strlen($title) > 100 || strlen($message) > 5000) {
        error_log("sendEmailNotification: Content too long for user_id: $userId, type: $type");
        return ['success' => false, 'message' => 'Title or message exceeds length limits'];
    }

    $query = "SELECT email, emailNotifications, promoNotifications FROM users WHERE userId = ? AND deletedAt IS NULL";
    $stmt = mysqli_prepare($conn, $query);
    if (!$stmt) {
        error_log("sendEmailNotification: Query preparation failed for user_id: $userId, Error: " . mysqli_error($conn));
        return ['success' => false, 'message' => 'Database error'];
    }
    mysqli_stmt_bind_param($stmt, 'i', $userId);
    mysqli_stmt_execute($stmt);
    $user = mysqli_stmt_get_result($stmt)->fetch_assoc();
    mysqli_stmt_close($stmt);

    if ($user && ($isPromo ? $user['promoNotifications'] : $user['emailNotifications'])) {
        $mail = new PHPMailer(true);
        try {
            $mail->isSMTP();
            $mail->Host = SMTP_HOST;
            $mail->SMTPAuth = true;
            $mail->Username = SMTP_USERNAME;
            $mail->Password = SMTP_PASSWORD;
            $mail->SMTPSecure = PHPMailer::ENCRYPTION_STARTTLS;
            $mail->Port = SMTP_PORT;

            $mail->setFrom(SMTP_FROM_EMAIL, SMTP_FROM_NAME);
            $mail->addAddress($user['email']);
            $mail->isHTML(true);
            $mail->Subject = $title;
            $mail->Body = nl2br(htmlspecialchars($message));

            $mail->send();
            error_log("sendEmailNotification: $channel sent to user_id: $userId, type: $type");
            return ['success' => true, 'message' => 'Email sent'];
        } catch (Exception $e) {
            error_log("sendEmailNotification: Failed to send $channel to user_id: $userId, type: $type, Error: " . $mail->ErrorInfo);
            return ['success' => false, 'message' => $mail->ErrorInfo];
        }
    }
    return ['success' => false, 'message' => 'User opted out or not found'];
}

function sendPushNotification($userId, $type, $title, $message, $icon = '../assets/icons/bell.png', $link = '#', $isPromo = false) {
    global $conn;
    $channel = $isPromo ? 'promo_push' : 'push';
    
    // Validate content length (FCM limits: title ~65 chars, message ~240 chars)
    if (strlen($title) > 65 || strlen($message) > 240) {
        $title = substr($title, 0, 62) . '...';
        $message = substr($message, 0, 237) . '...';
    }

    $query = "SELECT pushToken, pushNotifications, promoNotifications FROM users WHERE userId = ? AND deletedAt IS NULL";
    $stmt = mysqli_prepare($conn, $query);
    if (!$stmt) {
        error_log("sendPushNotification: Query preparation failed for user_id: $userId, Error: " . mysqli_error($conn));
        return ['success' => false, 'message' => 'Database error'];
    }
    mysqli_stmt_bind_param($stmt, 'i', $userId);
    mysqli_stmt_execute($stmt);
    $user = mysqli_stmt_get_result($stmt)->fetch_assoc();
    mysqli_stmt_close($stmt);

    if ($user && ($isPromo ? $user['promoNotifications'] : $user['pushNotifications']) && $user['pushToken']) {
        $url = 'https://fcm.googleapis.com/fcm/send';
        $fields = [
            'to' => $user['pushToken'],
            'notification' => [
                'title' => $title,
                'body' => $message,
                'icon' => $icon,
                'click_action' => $link
            ]
        ];
        $headers = [
            'Authorization: key=' . FCM_SERVER_KEY,
            'Content-Type: application/json'
        ];

        $ch = curl_init();
        curl_setopt($ch, CURLOPT_URL, $url);
        curl_setopt($ch, CURLOPT_POST, true);
        curl_setopt($ch, CURLOPT_HTTPHEADER, $headers);
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($fields));
        $result = curl_exec($ch);
        $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);

        if ($httpCode == 200) {
            error_log("sendPushNotification: $channel sent to user_id: $userId, type: $type");
            return ['success' => true, 'message' => 'Push notification sent'];
        } else {
            error_log("sendPushNotification: Failed to send $channel to user_id: $userId, type: $type, Result: $result");
            return ['success' => false, 'message' => $result];
        }
    }
    return ['success' => false, 'message' => 'User opted out or no push token'];
}

function sendSMSNotification($userId, $type, $message, $isPromo = false) {
    global $conn;
    $channel = $isPromo ? 'promo_sms' : 'sms';
    
    // Validate SMS length (160 chars for standard SMS)
    if (strlen($message) > 160) {
        $message = substr($message, 0, 157) . '...';
    }

    $query = "SELECT phoneNumber, smsNotifications, promoNotifications FROM users WHERE userId = ? AND deletedAt IS NULL";
    $stmt = mysqli_prepare($conn, $query);
    if (!$stmt) {
        error_log("sendSMSNotification: Query preparation failed for user_id: $userId, Error: " . mysqli_error($conn));
        return ['success' => false, 'message' => 'Database error'];
    }
    mysqli_stmt_bind_param($stmt, 'i', $userId);
    mysqli_stmt_execute($stmt);
    $user = mysqli_stmt_get_result($stmt)->fetch_assoc();
    mysqli_stmt_close($stmt);

    if ($user && ($isPromo ? $user['promoNotifications'] : $user['smsNotifications']) && $user['phoneNumber']) {
        $twilio = new Client(TWILIO_SID, TWILIO_TOKEN);
        try {
            $twilio->messages->create(
                $user['phoneNumber'],
                [
                    'from' => TWILIO_PHONE,
                    'body' => $message
                ]
            );
            error_log("sendSMSNotification: $channel sent to user_id: $userId, type: $type");
            return ['success' => true, 'message' => 'SMS sent'];
        } catch (Exception $e) {
            error_log("sendSMSNotification: Failed to send $channel to user_id: $userId, type: $type, Error: " . $e->getMessage());
            return ['success' => false, 'message' => $e->getMessage()];
        }
    }
    return ['success' => false, 'message' => 'User opted out or no phone number'];
}

function sendUserNotification($userId, $type, $title, $message, $icon = '../assets/icons/bell.png', $link = '#', $ticketId = null, $channels = ['in_app', 'email', 'push', 'sms']) {
    global $conn;

    // Rate limit: max 5 notifications per hour
    $query = "SELECT COUNT(*) as count FROM notifications WHERE recipientId = ? AND recipientType = 'user' AND createdAt > DATE_SUB(NOW(), INTERVAL 1 HOUR)";
    $stmt = mysqli_prepare($conn, $query);
    mysqli_stmt_bind_param($stmt, 'i', $userId);
    mysqli_stmt_execute($stmt);
    $count = mysqli_stmt_get_result($stmt)->fetch_assoc()['count'];
    mysqli_stmt_close($stmt);
    if ($count >= 5) {
        error_log("sendUserNotification: Rate limit exceeded for user_id: $userId, type: $type");
        return false;
    }

    // Validate content
    if (strlen($title) > 100 || strlen($message) > 5000) {
        error_log("sendUserNotification: Content too long for user_id: $userId, type: $type");
        return false;
    }

    // Check Do Not Disturb setting
    $query = "SELECT doNotDisturb FROM users WHERE userId = ? AND deletedAt IS NULL";
    $stmt = mysqli_prepare($conn, $query);
    if (!$stmt) {
        error_log("sendUserNotification: Query preparation failed for user_id: $userId, Error: " . mysqli_error($conn));
        return false;
    }
    mysqli_stmt_bind_param($stmt, 'i', $userId);
    mysqli_stmt_execute($stmt);
    $user = mysqli_stmt_get_result($stmt)->fetch_assoc();
    mysqli_stmt_close($stmt);

    if (!$user) {
        error_log("sendUserNotification: User ID $userId not found or deleted");
        return false;
    }

    // Skip in-app notification if DND is enabled
    $effectiveChannels = $user['doNotDisturb'] ? array_diff($channels, ['in_app']) : $channels;

    $success = false;
    mysqli_begin_transaction($conn);
    try {
        if (in_array('in_app', $effectiveChannels)) {
            $query = "INSERT INTO notifications (recipientId, recipientType, type, title, message, icon, link, ticketId, isRead, createdAt) 
                      VALUES (?, 'user', ?, ?, ?, ?, ?, ?, 0, NOW())";
            $stmt = mysqli_prepare($conn, $query);
            if (!$stmt) {
                throw new Exception("Query preparation failed: " . mysqli_error($conn));
            }
            mysqli_stmt_bind_param($stmt, 'isssssi', $userId, $type, $title, $message, $icon, $link, $ticketId);
            $success = mysqli_stmt_execute($stmt);
            $notificationId = mysqli_insert_id($conn);
            mysqli_stmt_close($stmt);
            if ($success) {
                error_log("sendUserNotification: In-app notification stored for user_id: $userId, type: $type, notification_id: $notificationId");
                // Log event for future WebSocket transition
                logNotificationEvent($userId, 'user', $type, [
                    'notificationId' => $notificationId,
                    'type' => $type,
                    'title' => $title,
                    'message' => $message,
                    'icon' => $icon,
                    'link' => $link,
                    'ticketId' => $ticketId
                ]);
            } else {
                throw new Exception("Failed to store in-app notification: " . mysqli_error($conn));
            }
        }

        // Queue notifications for other channels
        if (in_array('email', $effectiveChannels)) {
            queueNotification($userId, 'email', $type, $title, $message, $icon, $link);
        }
        if (in_array('push', $effectiveChannels)) {
            queueNotification($userId, 'push', $type, $title, $message, $icon, $link);
        }
        if (in_array('sms', $effectiveChannels)) {
            queueNotification($userId, 'sms', $type, $title, $message, $icon, $link);
        }

        mysqli_commit($conn);
    } catch (Exception $e) {
        mysqli_rollback($conn);
        error_log("sendUserNotification: Transaction failed for user_id: $userId, type: $type, Error: " . $e->getMessage());
        return false;
    }

    return $success;
}

function sendPromoNotification($userId, $type, $title, $message, $icon = '../assets/icons/bell.png', $link = '#', $channels = ['in_app', 'promo_email', 'promo_push', 'promo_sms']) {
    global $conn;

    // Rate limit: max 3 promotional notifications per day
    $query = "SELECT COUNT(*) as count FROM notifications WHERE recipientId = ? AND recipientType = 'user' AND type LIKE 'promo%' AND createdAt > DATE_SUB(NOW(), INTERVAL 1 DAY)";
    $stmt = mysqli_prepare($conn, $query);
    mysqli_stmt_bind_param($stmt, 'i', $userId);
    mysqli_stmt_execute($stmt);
    $count = mysqli_stmt_get_result($stmt)->fetch_assoc()['count'];
    mysqli_stmt_close($stmt);
    if ($count >= 3) {
        error_log("sendPromoNotification: Rate limit exceeded for user_id: $userId, type: $type");
        return false;
    }

    // Validate content
    if (strlen($title) > 100 || strlen($message) > 5000) {
        error_log("sendPromoNotification: Content too long for user_id: $userId, type: $type");
        return false;
    }

    // Check Do Not Disturb setting
    $query = "SELECT doNotDisturb FROM users WHERE userId = ? AND deletedAt IS NULL";
    $stmt = mysqli_prepare($conn, $query);
    if (!$stmt) {
        error_log("sendPromoNotification: Query preparation failed for user_id: $userId, Error: " . mysqli_error($conn));
        return false;
    }
    mysqli_stmt_bind_param($stmt, 'i', $userId);
    mysqli_stmt_execute($stmt);
    $user = mysqli_stmt_get_result($stmt)->fetch_assoc();
    mysqli_stmt_close($stmt);

    if (!$user) {
        error_log("sendPromoNotification: User ID $userId not found or deleted");
        return false;
    }

    // Skip in-app notification if DND is enabled
    $effectiveChannels = $user['doNotDisturb'] ? array_diff($channels, ['in_app']) : $channels;

    $success = false;
    mysqli_begin_transaction($conn);
    try {
        if (in_array('in_app', $effectiveChannels)) {
            $query = "INSERT INTO notifications (recipientId, recipientType, type, title, message, icon, link, isRead, createdAt) 
                      VALUES (?, 'user', ?, ?, ?, ?, ?, 0, NOW())";
            $stmt = mysqli_prepare($conn, $query);
            if (!$stmt) {
                throw new Exception("Query preparation failed: " . mysqli_error($conn));
            }
            mysqli_stmt_bind_param($stmt, 'isssss', $userId, $type, $title, $message, $icon, $link);
            $success = mysqli_stmt_execute($stmt);
            $notificationId = mysqli_insert_id($conn);
            mysqli_stmt_close($stmt);
            if ($success) {
                error_log("sendPromoNotification: In-app notification stored for user_id: $userId, type: $type, notification_id: $notificationId");
                // Log event for future WebSocket transition
                logNotificationEvent($userId, 'user', $type, [
                    'notificationId' => $notificationId,
                    'type' => $type,
                    'title' => $title,
                    'message' => $message,
                    'icon' => $icon,
                    'link' => $link
                ]);
            } else {
                throw new Exception("Failed to store in-app notification: " . mysqli_error($conn));
            }
        }

        // Queue promotional notifications
        if (in_array('promo_email', $effectiveChannels)) {
            queueNotification($userId, 'promo_email', $type, $title, $message, $icon, $link);
        }
        if (in_array('promo_push', $effectiveChannels)) {
            queueNotification($userId, 'promo_push', $type, $title, $message, $icon, $link);
        }
        if (in_array('promo_sms', $effectiveChannels)) {
            queueNotification($userId, 'promo_sms', $type, $title, $message, $icon, $link);
        }

        mysqli_commit($conn);
    } catch (Exception $e) {
        mysqli_rollback($conn);
        error_log("sendPromoNotification: Transaction failed for user_id: $userId, type: $type, Error: " . $e->getMessage());
        return false;
    }

    return $success;
}

function sendAdminNotification($adminId, $type, $title, $message, $icon = '../assets/icons/bell.png', $link = '#', $ticketId = null) {
    global $conn;

    // Rate limit: max 10 admin notifications per hour
    $query = "SELECT COUNT(*) as count FROM notifications WHERE recipientId = ? AND recipientType = 'admin' AND createdAt > DATE_SUB(NOW(), INTERVAL 1 HOUR)";
    $stmt = mysqli_prepare($conn, $query);
    mysqli_stmt_bind_param($stmt, 'i', $adminId);
    mysqli_stmt_execute($stmt);
    $count = mysqli_stmt_get_result($stmt)->fetch_assoc()['count'];
    mysqli_stmt_close($stmt);
    if ($count >= 10) {
        error_log("sendAdminNotification: Rate limit exceeded for admin_id: $adminId, type: $type");
        return false;
    }

    // Validate content
    if (strlen($title) > 100 || strlen($message) > 5000) {
        error_log("sendAdminNotification: Content too long for admin_id: $adminId, type: $type");
        return false;
    }

    // Check admin notification settings
    $query = "SELECT in_app_notifications FROM admin_settings WHERE adminId = ?";
    $stmt = mysqli_prepare($conn, $query);
    if (!$stmt) {
        error_log("sendAdminNotification: Query preparation failed for admin_id: $adminId, Error: " . mysqli_error($conn));
        return false;
    }
    mysqli_stmt_bind_param($stmt, 'i', $adminId);
    mysqli_stmt_execute($stmt);
    $result = mysqli_stmt_get_result($stmt);
    $settings = mysqli_fetch_assoc($result) ?: ['in_app_notifications' => 1];
    mysqli_stmt_close($stmt);

    if ($settings['in_app_notifications']) {
        mysqli_begin_transaction($conn);
        try {
            $query = "INSERT INTO notifications (recipientId, recipientType, type, title, message, icon, link, ticketId, isRead, createdAt) 
                      VALUES (?, 'admin', ?, ?, ?, ?, ?, ?, 0, NOW())";
            $stmt = mysqli_prepare($conn, $query);
            if (!$stmt) {
                throw new Exception("Query preparation failed: " . mysqli_error($conn));
            }
            mysqli_stmt_bind_param($stmt, 'isssssi', $adminId, $type, $title, $message, $icon, $link, $ticketId);
            $success = mysqli_stmt_execute($stmt);
            $notificationId = mysqli_insert_id($conn);
            mysqli_stmt_close($stmt);
            if ($success) {
                error_log("sendAdminNotification: In-app notification stored for admin_id: $adminId, type: $type, notification_id: $notificationId");
                // Log event for future WebSocket transition
                logNotificationEvent($adminId, 'admin', $type, [
                    'notificationId' => $notificationId,
                    'type' => $type,
                    'title' => $title,
                    'message' => $message,
                    'icon' => $icon,
                    'link' => $link,
                    'ticketId' => $ticketId
                ]);
                mysqli_commit($conn);
                return true;
            } else {
                throw new Exception("Failed to store in-app notification: " . mysqli_error($conn));
            }
        } catch (Exception $e) {
            mysqli_rollback($conn);
            error_log("sendAdminNotification: Transaction failed for admin_id: $adminId, type: $type, Error: " . $e->getMessage());
            return false;
        }
    }
    error_log("sendAdminNotification: In-app notifications disabled for admin_id: $adminId, type: $type");
    return false;
}

function queueNotification($userId, $channel, $type, $title, $message, $icon = '../assets/icons/bell.png', $link = '#') {
    global $conn;

    // Validate content
    if (strlen($title) > 100 || strlen($message) > 5000) {
        error_log("queueNotification: Content too long for user_id: $userId, channel: $channel, type: $type");
        return false;
    }

    mysqli_begin_transaction($conn);
    try {
        $query = "INSERT INTO notification_queue (userId, channel, type, title, message, icon, link, status, createdAt) 
                  VALUES (?, ?, ?, ?, ?, ?, ?, 'pending', NOW())";
        $stmt = mysqli_prepare($conn, $query);
        if (!$stmt) {
            throw new Exception("Query preparation failed: " . mysqli_error($conn));
        }
        mysqli_stmt_bind_param($stmt, 'issssss', $userId, $channel, $type, $title, $message, $icon, $link);
        $success = mysqli_stmt_execute($stmt);
        $notificationId = mysqli_insert_id($conn);
        mysqli_stmt_close($stmt);
        if ($success) {
            error_log("queueNotification: Notification queued for user_id: $userId, channel: $channel, type: $type, queue_id: $notificationId");
            mysqli_commit($conn);
        } else {
            throw new Exception("Failed to queue notification: " . mysqli_error($conn));
        }
    } catch (Exception $e) {
        mysqli_rollback($conn);
        error_log("queueNotification: Transaction failed for user_id: $userId, channel: $channel, type: $type, Error: " . $e->getMessage());
        return false;
    }
    return $success;
}

function processQueuedNotifications() {
    global $conn;
    $batchSize = 100;
    $query = "SELECT id, userId, channel, type, title, message, icon, link 
              FROM notification_queue 
              WHERE status = 'pending' AND createdAt <= NOW() 
              LIMIT ?";
    $stmt = mysqli_prepare($conn, $query);
    if (!$stmt) {
        error_log("processQueuedNotifications: Query preparation failed: " . mysqli_error($conn));
        return;
    }
    mysqli_stmt_bind_param($stmt, 'i', $batchSize);
    mysqli_stmt_execute($stmt);
    $result = mysqli_stmt_get_result($stmt);
    $notifications = mysqli_fetch_all($result, MYSQLI_ASSOC);
    mysqli_stmt_close($stmt);

    foreach ($notifications as $row) {
        $userId = $row['userId'];
        $channel = $row['channel'];
        $type = $row['type'];
        $title = $row['title'];
        $message = $row['message'];
        $icon = $row['icon'];
        $link = $row['link'];
        $notificationId = $row['id'];

        $startTime = microtime(true);
        $result = null;
        switch ($channel) {
            case 'email':
                $result = sendEmailNotification($userId, $type, $title, $message, $icon, $link);
                break;
            case 'push':
                $result = sendPushNotification($userId, $type, $title, $message, $icon, $link);
                break;
            case 'sms':
                $result = sendSMSNotification($userId, $type, $message);
                break;
            case 'promo_email':
                $result = sendEmailNotification($userId, $type, $title, $message, $icon, $link, true);
                break;
            case 'promo_push':
                $result = sendPushNotification($userId, $type, $title, $message, $icon, $link, true);
                break;
            case 'promo_sms':
                $result = sendSMSNotification($userId, $type, $message, true);
                break;
        }

        // Update status
        mysqli_begin_transaction($conn);
        try {
            $status = ($result && $result['success']) ? 'processed' : 'failed';
            $query = "UPDATE notification_queue SET status = ?, processedAt = NOW() WHERE id = ?";
            $stmt = mysqli_prepare($conn, $query);
            if (!$stmt) {
                throw new Exception("Query preparation failed: " . mysqli_error($conn));
            }
            mysqli_stmt_bind_param($stmt, 'si', $status, $notificationId);
            mysqli_stmt_execute($stmt);
            mysqli_stmt_close($stmt);
            mysqli_commit($conn);

            $duration = microtime(true) - $startTime;
            if ($result && !$result['success']) {
                error_log("processQueuedNotifications: Failed to send notification id: $notificationId, channel: $channel, Error: " . $result['message'] . ", duration: $duration seconds");
            } else {
                error_log("processQueuedNotifications: Processed notification id: $notificationId, channel: $channel, duration: $duration seconds");
            }
        } catch (Exception $e) {
            mysqli_rollback($conn);
            error_log("processQueuedNotifications: Failed to update notification id: $notificationId, Error: " . $e->getMessage());
        }
    }
}

function getTicketStatus($conn, $ticketId) {
    if (!($conn instanceof mysqli)) {
        error_log("getTicketStatus: Invalid mysqli connection object");
        return null;
    }
    if (!is_numeric($ticketId) && $ticketId !== null) {
        error_log("getTicketStatus: Invalid ticketId type: " . gettype($ticketId));
        return null;
    }
    $query = "SELECT status FROM tickets WHERE ticketId = ?";
    $stmt = mysqli_prepare($conn, $query);
    if (!$stmt) {
        error_log("getTicketStatus: Failed to prepare statement: " . $conn->error);
        return null;
    }
    mysqli_stmt_bind_param($stmt, 'i', $ticketId);
    mysqli_stmt_execute($stmt);
    $result = mysqli_stmt_get_result($stmt);
    $ticket = mysqli_fetch_assoc($result);
    mysqli_stmt_close($stmt);
    return $ticket['status'] ?? null;
}

function logNotificationEvent($recipientId, $recipientType, $type, $data) {
    global $conn;
    $query = "INSERT INTO notification_events (recipientId, recipientType, type, data, createdAt) VALUES (?, ?, ?, ?, NOW())";
    $stmt = mysqli_prepare($conn, $query);
    if (!$stmt) {
        error_log("logNotificationEvent: Query preparation failed for recipient_id: $recipientId, type: $type, Error: " . mysqli_error($conn));
        return false;
    }
    $jsonData = json_encode($data);
    mysqli_stmt_bind_param($stmt, 'isss', $recipientId, $recipientType, $type, $jsonData);
    $success = mysqli_stmt_execute($stmt);
    mysqli_stmt_close($stmt);
    if ($success) {
        error_log("logNotificationEvent: Event logged for recipient_id: $recipientId, type: $type");
    } else {
        error_log("logNotificationEvent: Failed to log event for recipient_id: $recipientId, type: $type, Error: " . mysqli_error($conn));
    }
    return $success;
}
?>
