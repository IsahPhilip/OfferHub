<?php
function createAdminSession($adminId, $device = null, $location = null) {
    global $conn;

    // Generate a unique session token
    $sessionToken = bin2hex(random_bytes(32));

    // Get client IP address
    $ipAddress = getClientIp();

    // Detect device and location
    if (!$device) {
        $device = detectDevice();
    }

    if (!$location) {
        $location = detectLocation($ipAddress);
    }

    // Insert new session
    $query = "INSERT INTO admin_sessions 
              (adminId, sessionToken, device, location, ipAddress, expires, lastActivity) 
              VALUES (?, ?, ?, ?, ?, DATE_ADD(NOW(), INTERVAL 24 HOUR), NOW())";
    
    $stmt = mysqli_prepare($conn, $query);
    mysqli_stmt_bind_param($stmt, 'issss', 
        $adminId, 
        $sessionToken, 
        $device, 
        $location, 
        $ipAddress
    );
    
    if (mysqli_stmt_execute($stmt)) {
        $_SESSION['current_session_token'] = $sessionToken;
        mysqli_stmt_close($stmt);
        return $sessionToken;
    } else {
        error_log("Failed to create admin session: " . mysqli_stmt_error($stmt));
        mysqli_stmt_close($stmt);
        return false;
    }
}

function getClientIp() {
    $headers = [
        'HTTP_CLIENT_IP',
        'HTTP_X_FORWARDED_FOR',
        'HTTP_X_FORWARDED',
        'HTTP_X_CLUSTER_CLIENT_IP',
        'HTTP_FORWARDED_FOR',
        'HTTP_FORWARDED',
        'REMOTE_ADDR'
    ];

    foreach ($headers as $header) {
        if (!empty($_SERVER[$header])) {
            $ipList = explode(',', $_SERVER[$header]);
            $ip = trim($ipList[0]);
            if (filter_var($ip, FILTER_VALIDATE_IP)) {
                return $ip;
            }
        }
    }

    return $_SERVER['REMOTE_ADDR'] ?? 'Unknown';
}

function detectDevice() {
    $userAgent = $_SERVER['HTTP_USER_AGENT'] ?? 'Unknown';
    $os = 'Unknown';
    if (preg_match('/Windows/i', $userAgent)) {
        $os = 'Windows';
    } elseif (preg_match('/Macintosh|Mac OS/i', $userAgent)) {
        $os = 'MacOS';
    } elseif (preg_match('/Linux/i', $userAgent)) {
        $os = 'Linux';
    } elseif (preg_match('/iPhone|iPad/i', $userAgent)) {
        $os = 'iOS';
    } elseif (preg_match('/Android/i', $userAgent)) {
        $os = 'Android';
    }

    $browser = 'Unknown';
    if (preg_match('/Chrome/i', $userAgent)) {
        $browser = 'Chrome';
    } elseif (preg_match('/Firefox/i', $userAgent)) {
        $browser = 'Firefox';
    } elseif (preg_match('/Safari/i', $userAgent) && !preg_match('/Chrome/i', $userAgent)) {
        $browser = 'Safari';
    } elseif (preg_match('/Edg(e)?/i', $userAgent)) {
        $browser = 'Edge';
    } elseif (preg_match('/Opera|OPR/i', $userAgent)) {
        $browser = 'Opera';
    }

    return $browser && $os !== 'Unknown' ? "$browser on $os" : 'Unknown Device';
}

function detectLocation($ipAddress) {
    if ($ipAddress === 'Unknown' || $ipAddress === '127.0.0.1' || $ipAddress === '::1') {
        return 'Localhost';
    }

    try {
        // Use ip-api.com with a fallback
        $response = @file_get_contents("http://ip-api.com/json/{$ipAddress}?fields=status,city,country");
        if ($response !== false) {
            $geoInfo = json_decode($response, true);
            if ($geoInfo && $geoInfo['status'] === 'success') {
                return $geoInfo['city'] . ', ' . $geoInfo['country'];
            }
        }

        // Fallback: Use ipinfo.io
        $apiKey = 'fa2372e77cae4b';
        if ($apiKey) {
            $response = @file_get_contents("https://ipinfo.io/{$ipAddress}/json?token={$apiKey}");
            if ($response !== false) {
                $geoInfo = json_decode($response, true);
                if ($geoInfo && isset($geoInfo['city'], $geoInfo['country'])) {
                    return $geoInfo['city'] . ', ' . $geoInfo['country'];
                }
            }
        }
    } catch (Exception $e) {
        error_log("Geolocation failed for IP $ipAddress: " . $e->getMessage());
    }

    return 'Unknown Location';
}

function updateSessionActivity($sessionToken) {
    global $conn;
    
    $query = "UPDATE admin_sessions 
              SET lastActivity = NOW() 
              WHERE sessionToken = ?";
    
    $stmt = mysqli_prepare($conn, $query);
    mysqli_stmt_bind_param($stmt, 's', $sessionToken);
    $result = mysqli_stmt_execute($stmt);
    mysqli_stmt_close($stmt);
    
    return $result;
}

function terminateSession($sessionToken) {
    global $conn;
    
    $query = "DELETE FROM admin_sessions WHERE sessionToken = ?";
    
    $stmt = mysqli_prepare($conn, $query);
    mysqli_stmt_bind_param($stmt, 's', $sessionToken);
    $result = mysqli_stmt_execute($stmt);
    mysqli_stmt_close($stmt);
    
    return $result;
}

function terminateAllOtherSessions($adminId, $currentSessionToken) {
    global $conn;
    
    $query = "DELETE FROM admin_sessions 
              WHERE adminId = ? AND sessionToken != ?";
    
    $stmt = mysqli_prepare($conn, $query);
    mysqli_stmt_bind_param($stmt, 'is', $adminId, $currentSessionToken);
    $result = mysqli_stmt_execute($stmt);
    mysqli_stmt_close($stmt);
    
    return $result;
}

function cleanupInactiveSessions($inactivityThreshold = 30) {
    global $conn;
    
    $query = "DELETE FROM admin_sessions 
              WHERE lastActivity < DATE_SUB(NOW(), INTERVAL ? DAY)";
    
    $stmt = mysqli_prepare($conn, $query);
    mysqli_stmt_bind_param($stmt, 'i', $inactivityThreshold);
    $result = mysqli_stmt_execute($stmt);
    mysqli_stmt_close($stmt);
    
    return $result;
}
?>