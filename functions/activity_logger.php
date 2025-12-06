<?php
require_once __DIR__ . '/../config/config.php';

function logActivity($conn, $table, $data, $userId = null) {
    try {
        $stmt = null;

        switch ($table) {
            case 'conversion_funnel':
                $stmt = mysqli_prepare($conn, "INSERT INTO conversion_funnel (userId, stage, createdAt) VALUES (?, ?, NOW())");
                if (!$stmt) throw new Exception("Prepare failed: " . $conn->error);
                $userId = $userId ?? null;
                mysqli_stmt_bind_param($stmt, 'is', $userId, $data['stage']);
                break;

            case 'traffic_logs':
                $stmt = mysqli_prepare($conn, "INSERT INTO traffic_logs (source, visits, date, createdAt) VALUES (?, 1, CURDATE(), NOW()) ON DUPLICATE KEY UPDATE visits = visits + 1");
                if (!$stmt) throw new Exception("Prepare failed: " . $conn->error);
                mysqli_stmt_bind_param($stmt, 's', $data['source']);
                break;

            default:
                throw new Exception("Unsupported table: $table");
        }

        mysqli_stmt_execute($stmt);
        mysqli_stmt_close($stmt);

    } catch (Exception $e) {
        error_log("Activity log error in $table: " . $e->getMessage(), 3, __DIR__ . '/../logs/activity_errors.log');
    }
}
?>