<?php
require_once __DIR__ . '/../functions/notification_helper.php';

processQueuedNotifications();
echo "Notification queue processed at " . date('Y-m-d H:i:s') . "\n";
?>