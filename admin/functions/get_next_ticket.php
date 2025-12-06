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
$direction = $_GET['direction'] === '>' ? '>' : '<';

$query = "
    SELECT ticketId FROM tickets 
    WHERE ticketId $direction ? AND archived = 0 
    ORDER BY ticketId " . ($direction === '>' ? 'ASC' : 'DESC') . " 
    LIMIT 1
";
$stmt = mysqli_prepare($conn, $query);
mysqli_stmt_bind_param($stmt, 'i', $ticketId);
mysqli_stmt_execute($stmt);
$result = mysqli_stmt_get_result($stmt);
$nextTicket = mysqli_fetch_assoc($result);
mysqli_stmt_close($stmt);

echo json_encode([
    'success' => !!$nextTicket,
    'ticketId' => $nextTicket ? $nextTicket['ticketId'] : null
]);