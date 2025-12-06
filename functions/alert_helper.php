<?php
// Initialize session alerts array if not set
if (!isset($_SESSION['alerts'])) {
    $_SESSION['alerts'] = [];
}

function setAlert($type, $status, $message) {
    // Validate type
    $validTypes = ['success', 'error', 'warning', 'info'];
    if (!in_array($type, $validTypes)) {
        $type = 'info'; // Default to info if invalid
    }

    // Sanitize inputs
    $status = htmlspecialchars(trim($status), ENT_QUOTES, 'UTF-8');
    $message = htmlspecialchars(trim($message), ENT_QUOTES, 'UTF-8');
    
    if (!isset($_SESSION['alerts'])) {
        $_SESSION['alerts'] = [];
    }
    $_SESSION['alerts'][] = [
        'type' => $type, // success, error, warning, info
        'status' => $status,
        'message' => $message
    ];
}

function getAlerts() {
    // Retrieve and clear alerts
    $alerts = $_SESSION['alerts'] ?? [];
    $_SESSION['alerts'] = []; // Clear after retrieval
    return $alerts;
}
?>