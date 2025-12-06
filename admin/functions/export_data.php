<?php
session_start();
require_once __DIR__ . '/../../middleware/auth.php';
require_once __DIR__ . '/../../functions/permissions.php';
require_once __DIR__ . '/../../config/config.php';
require_once __DIR__ . '/../../functions/alert_helper.php';

// Set headers for JSON response
header('Content-Type: application/json');

// Validate CSRF token
if (!isset($_POST['csrf_token']) || $_POST['csrf_token'] !== $_SESSION['csrf_token']) {
    http_response_code(403);
    echo json_encode(['success' => false, 'error' => 'Invalid CSRF token']);
    exit;
}

// Validate request method and content type
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(400);
    echo json_encode(['success' => false, 'error' => 'Invalid request method']);
    exit;
}

// Parse input
$format = isset($_POST['format']) ? $_POST['format'] : 'csv';
$type = isset($_POST['type']) ? $_POST['type'] : '';
$startDate = isset($_POST['startDate']) ? $_POST['startDate'] : date('Y-m-d', strtotime('-30 days'));
$endDate = isset($_POST['endDate']) ? $_POST['endDate'] : date('Y-m-d');

// Validate export type and permissions
$allowed_types = ['active_users', 'traffic_sources', 'traffic_breakdown', 'activities', 'monthly_target'];
if (!in_array($type, $allowed_types)) {
    http_response_code(400);
    echo json_encode(['success' => false, 'error' => 'Invalid export type']);
    exit;
}

if (!isSuperAdmin() && !hasPermission('export_data')) {
    http_response_code(403);
    echo json_encode(['success' => false, 'error' => 'Permission denied']);
    exit;
}

// Function to output CSV
function outputCSV($data, $filename) {
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="' . $filename . '"');
    header('Cache-Control: no-cache, no-store, must-revalidate');
    header('Pragma: no-cache');
    header('Expires: 0');

    $output = fopen('php://output', 'w');
    fprintf($output, chr(0xEF).chr(0xBB).chr(0xBF));
    if (!empty($data)) {
        fputcsv($output, array_keys($data[0]));
        foreach ($data as $row) {
            fputcsv($output, array_map('strval', $row));
        }
    }
    fclose($output);
    exit;
}

// Function to output PDF using LaTeX
function outputPDF($data, $filename, $type) {
    header('Content-Type: application/pdf');
    header('Content-Disposition: attachment; filename="' . $filename . '"');
    header('Cache-Control: no-cache, no-store, must-revalidate');
    header('Pragma: no-cache');
    header('Expires: 0');

    $latex = "\\documentclass[a4paper,12pt]{article}\n";
    $latex .= "\\usepackage[utf8]{inputenc}\n";
    $latex .= "\\usepackage[T1]{fontenc}\n";
    $latex .= "\\usepackage{geometry}\n";
    $latex .= "\\geometry{margin=1in}\n";
    $latex .= "\\usepackage{booktabs}\n";
    $latex .= "\\usepackage{longtable}\n";
    $latex .= "\\usepackage{noto}\n";
    $latex .= "\\begin{document}\n";
    $latex .= "\\section*{" . ucwords(str_replace('_', ' ', $type)) . " Report}\n";
    $latex .= "\\begin{longtable}{" . (count($data[0]) > 3 ? 'l' . str_repeat('r', count($data[0]) - 1) : 'lrr') . "}\n";
    $latex .= "\\toprule\n";
    $latex .= implode(' & ', array_map('addslashes', array_keys($data[0]))) . " \\\\\n";
    $latex .= "\\midrule\n";
    $latex .= "\\endfirsthead\n";
    $latex .= "\\toprule\n";
    $latex .= implode(' & ', array_map('addslashes', array_keys($data[0]))) . " \\\\\n";
    $latex .= "\\midrule\n";
    $latex .= "\\endhead\n";
    foreach ($data as $row) {
        $latex .= implode(' & ', array_map(function($value) {
            return str_replace(['&', '_', '#', '%'], ['\&', '\_', '\#', '\%'], strval($value));
        }, $row)) . " \\\\\n";
    }
    $latex .= "\\bottomrule\n";
    $latex .= "\\end{longtable}\n";
    $latex .= "\\end{document}\n";

    $tempDir = sys_get_temp_dir();
    $texFile = "$tempDir/report_" . uniqid() . ".tex";
    file_put_contents($texFile, $latex);
    $output = shell_exec("pdflatex -output-directory=$tempDir $texFile 2>&1");
    if (file_exists("$texFile.pdf")) {
        readfile("$texFile.pdf");
        unlink("$texFile.pdf");
        unlink($texFile);
    } else {
        error_log("PDF generation failed: $output");
        http_response_code(500);
        echo json_encode(['success' => false, 'error' => 'Failed to generate PDF']);
    }
    exit;
}

// Fetch data
try {
    $data = [];
    switch ($type) {
        case 'active_users':
            $query = "SELECT country, COUNT(*) as user_count, 
                     (COUNT(*) / (SELECT COUNT(*) FROM users WHERE lastActive BETWEEN ? AND ? AND deletedAt IS NULL)) * 100 as percentage
                     FROM users 
                     WHERE lastActive BETWEEN ? AND ? AND deletedAt IS NULL 
                     GROUP BY country 
                     ORDER BY user_count DESC";
            $stmt = mysqli_prepare($conn, $query);
            if (!$stmt) {
                throw new Exception('Query preparation failed');
            }
            mysqli_stmt_bind_param($stmt, 'ssss', $startDate, $endDate, $startDate, $endDate);
            mysqli_stmt_execute($stmt);
            $result = mysqli_stmt_get_result($stmt);
            while ($row = mysqli_fetch_assoc($result)) {
                $data[] = [
                    'Country' => $row['country'] ?: 'Unknown',
                    'Users' => (int)$row['user_count'],
                    'Percentage' => number_format($row['percentage'], 2) . '%'
                ];
            }
            mysqli_stmt_close($stmt);
            break;

        case 'traffic_sources':
            $query = "SELECT source, SUM(visits) as visits,
                     (SUM(visits) / (SELECT SUM(visits) FROM traffic_logs WHERE createdAt BETWEEN ? AND ?)) * 100 as percentage
                     FROM traffic_logs 
                     WHERE createdAt BETWEEN ? AND ?
                     GROUP BY source 
                     ORDER BY visits DESC";
            $stmt = mysqli_prepare($conn, $query);
            if (!$stmt) {
                throw new Exception('Query preparation failed');
            }
            mysqli_stmt_bind_param($stmt, 'ssss', $startDate, $endDate, $startDate, $endDate);
            mysqli_stmt_execute($stmt);
            $result = mysqli_stmt_get_result($stmt);
            while ($row = mysqli_fetch_assoc($result)) {
                $data[] = [
                    'Source' => $row['source'] ?: 'Direct',
                    'Visits' => (int)$row['visits'],
                    'Percentage' => number_format($row['percentage'], 2) . '%'
                ];
            }
            mysqli_stmt_close($stmt);
            break;

        case 'traffic_breakdown':
            $data = [];
            $query = "SELECT page AS name, SUM(visits) as visits,
                     (SUM(visits) / (SELECT SUM(visits) FROM traffic_logs WHERE createdAt BETWEEN ? AND ?)) * 100 as percentage
                     FROM traffic_logs 
                     WHERE createdAt BETWEEN ? AND ?
                     GROUP BY page 
                     ORDER BY visits DESC";
            $stmt = mysqli_prepare($conn, $query);
            if (!$stmt) {
                throw new Exception('Traffic by page query preparation failed');
            }
            mysqli_stmt_bind_param($stmt, 'ssss', $startDate, $endDate, $startDate, $endDate);
            mysqli_stmt_execute($stmt);
            $result = mysqli_stmt_get_result($stmt);
            while ($row = mysqli_fetch_assoc($result)) {
                $data[] = [
                    'Type' => 'Page',
                    'Name' => $row['name'],
                    'Visits' => (int)$row['visits'],
                    'Percentage' => number_format($row['percentage'], 2) . '%'
                ];
            }
            mysqli_stmt_close($stmt);

            $query = "SELECT campaign AS name, SUM(visits) as visits,
                     (SUM(visits) / (SELECT SUM(visits) FROM traffic_logs WHERE createdAt BETWEEN ? AND ?)) * 100 as percentage
                     FROM traffic_logs 
                     WHERE campaign IS NOT NULL AND createdAt BETWEEN ? AND ?
                     GROUP BY campaign 
                     ORDER BY visits DESC";
            $stmt = mysqli_prepare($conn, $query);
            if (!$stmt) {
                throw new Exception('Traffic by campaign query preparation failed');
            }
            mysqli_stmt_bind_param($stmt, 'ssss', $startDate, $endDate, $startDate, $endDate);
            mysqli_stmt_execute($stmt);
            $result = mysqli_stmt_get_result($stmt);
            while ($row = mysqli_fetch_assoc($result)) {
                $data[] = [
                    'Type' => 'Campaign',
                    'Name' => $row['name'],
                    'Visits' => (int)$row['visits'],
                    'Percentage' => number_format($row['percentage'], 2) . '%'
                ];
            }
            mysqli_stmt_close($stmt);
            break;

        case 'activities':
            $query = "SELECT action, resource, createdAt 
                     FROM audit_logs 
                     WHERE adminId = ? AND createdAt BETWEEN ? AND ? 
                     ORDER BY createdAt DESC";
            $stmt = mysqli_prepare($conn, $query);
            if (!$stmt) {
                throw new Exception('Query preparation failed');
            }
            mysqli_stmt_bind_param($stmt, 'iss', $_SESSION['admin_id'], $startDate, $endDate);
            mysqli_stmt_execute($stmt);
            $result = mysqli_stmt_get_result($stmt);
            while ($row = mysqli_fetch_assoc($result)) {
                $data[] = [
                    'Action' => $row['action'],
                    'Resource' => $row['resource'],
                    'Date' => date('Y-m-d H:i:s', strtotime($row['createdAt']))
                ];
            }
            mysqli_stmt_close($stmt);
            break;

        case 'monthly_target':
            $query = "SELECT month, target_amount, achieved_amount,
                     (achieved_amount / target_amount * 100) as percentage
                     FROM monthly_targets 
                     WHERE month BETWEEN DATE_FORMAT(?, '%Y-%m') AND DATE_FORMAT(?, '%Y-%m')";
            $stmt = mysqli_prepare($conn, $query);
            if (!$stmt) {
                throw new Exception('Query preparation failed');
            }
            mysqli_stmt_bind_param($stmt, 'ss', $startDate, $endDate);
            mysqli_stmt_execute($stmt);
            $result = mysqli_stmt_get_result($stmt);
            while ($row = mysqli_fetch_assoc($result)) {
                $data[] = [
                    'Month' => $row['month'],
                    'Target' => number_format($row['target_amount'], 2),
                    'Achieved' => number_format($row['achieved_amount'], 2),
                    'Percentage' => number_format($row['percentage'], 1) . '%'
                ];
            }
            mysqli_stmt_close($stmt);
            break;
    }

    // Output based on format
    if ($format === 'csv') {
        outputCSV($data, $type . '_report_' . date('Ymd') . '.csv');
    } elseif ($format === 'pdf') {
        outputPDF($data, $type . '_report_' . date('Ymd') . '.pdf', $type);
    } else {
        http_response_code(400);
        echo json_encode(['success' => false, 'error' => 'Invalid export format']);
        exit;
    }
} catch (Exception $e) {
    error_log("Export error: " . $e->getMessage());
    http_response_code(500);
    echo json_encode(['success' => false, 'error' => 'Failed to export data']);
    exit;
}
?>