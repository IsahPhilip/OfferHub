<?php
function logTraffic($conn, $page, $userId = null) {
    try {
        // Get referrer
        $referrer = $_SERVER['HTTP_REFERER'] ?? null;
        if ($referrer) {
            $referrer = htmlspecialchars(substr($referrer, 0, 255)); // Limit to 255 characters
        }

        // Get campaign from UTM parameters
        $campaign = $_GET['utm_campaign'] ?? null;
        if ($campaign) {
            $campaign = htmlspecialchars(substr($campaign, 0, 100)); // Limit to 100 characters
        }

        // Get IP address
        $ipAddress = $_SERVER['REMOTE_ADDR'] ?? null;
        if ($ipAddress) {
            $ipAddress = substr($ipAddress, 0, 45); // Support IPv6
        }

        // Get user agent
        $userAgent = $_SERVER['HTTP_USER_AGENT'] ?? null;
        if ($userAgent) {
            $userAgent = htmlspecialchars($userAgent);
        }

        // Prepare and execute query
        $query = "INSERT INTO traffic_logs (userId, page, referrer, campaign, ipAddress, userAgent, createdAt) 
                  VALUES (?, ?, ?, ?, ?, ?, NOW())";
        $stmt = mysqli_prepare($conn, $query);
        mysqli_stmt_bind_param($stmt, "isssss", $userId, $page, $referrer, $campaign, $ipAddress, $userAgent);
        if (!mysqli_stmt_execute($stmt)) {
            throw new Exception('Failed to log traffic: ' . mysqli_error($conn));
        }
        mysqli_stmt_close($stmt);
    } catch (Exception $e) {
        error_log("Traffic logging error: page=$page, userId=$userId, error: " . $e->getMessage());
    }
}
?>