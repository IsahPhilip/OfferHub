<?php
session_start();
require_once __DIR__ . '/../../config/config.php';

header('Content-Type: application/json');

if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    echo json_encode(['success' => false, 'error' => 'Invalid request method']);
    exit;
}

$csrfToken = $_GET['csrf_token'] ?? '';
if (!verifyCsrfToken($csrfToken)) {
    echo json_encode(['success' => false, 'error' => 'Invalid CSRF token']);
    exit;
}

$ticketId = isset($_GET['ticketId']) ? (int)$_GET['ticketId'] : 0;
$userId = (int)$_SESSION['user_id'];

if ($ticketId <= 0) {
    echo json_encode(['success' => false, 'error' => 'Invalid ticket ID']);
    exit;
}

$query = "SELECT ticketId FROM tickets WHERE ticketId = ? AND userId = ? AND archived = 0";
$stmt = mysqli_prepare($conn, $query);
mysqli_stmt_bind_param($stmt, 'ii', $ticketId, $userId);
mysqli_stmt_execute($stmt);
$result = mysqli_stmt_get_result($stmt);
$exists = mysqli_fetch_assoc($result) !== null;
mysqli_stmt_close($stmt);

echo json_encode(['success' => true, 'exists' => $exists]);