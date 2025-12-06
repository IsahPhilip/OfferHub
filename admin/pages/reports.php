<?php
session_start();
require_once __DIR__ . '/../middleware/auth.php';
require_once __DIR__ . '/../functions/permissions.php';
require_once __DIR__ . '/../../functions/alert_helper.php';
require_once __DIR__ . '/../../config/config.php';

// Sanitize input function
function sanitizeInput($input) {
    return htmlspecialchars(trim($input), ENT_QUOTES, 'UTF-8');
}

// Fetch report data with caching
function fetchReportData($conn, $section, $startDate, $endDate) {
    $cacheKey = "report_data_{$section}_{$startDate}_{$endDate}_" . ($_SESSION['admin_id'] ?? 0);
    $cacheTTL = 300;

    if (extension_loaded('apcu') && apcu_exists($cacheKey)) {
        $cachedData = apcu_fetch($cacheKey);
        if ($cachedData !== false && is_array($cachedData)) {
            error_log("Cache hit for $cacheKey");
            return $cachedData;
        }
    }

    $data = ['section' => $section, 'startDate' => $startDate, 'endDate' => $endDate, 'report' => []];
    try {
        if ($section === 'traffic_breakdown') {
            // Initialize arrays to avoid undefined issues
            $data['report']['traffic_by_page'] = [];
            $data['report']['traffic_by_campaign'] = [];
            $data['report']['campaign_conversions'] = [];

            // Traffic by Page
            $query = "SELECT page, SUM(visits) as visits 
                      FROM traffic_logs 
                      WHERE createdAt BETWEEN ? AND ? 
                      GROUP BY page 
                      ORDER BY visits DESC";
            $stmt = mysqli_prepare($conn, $query);
            if (!$stmt) {
                throw new Exception("Traffic by page query preparation failed: " . mysqli_error($conn));
            }
            mysqli_stmt_bind_param($stmt, 'ss', $startDate, $endDate);
            mysqli_stmt_execute($stmt);
            $result = mysqli_stmt_get_result($stmt);
            $data['report']['traffic_by_page'] = [];
            while ($row = mysqli_fetch_assoc($result)) {
                $data['report']['traffic_by_page'][] = [
                    'page' => $row['page'],
                    'visits' => (int)$row['visits']
                ];
            }
            mysqli_stmt_close($stmt);

            // Traffic by Campaign
            $query = "SELECT campaign, SUM(visits) as visits 
                      FROM traffic_logs 
                      WHERE campaign IS NOT NULL AND createdAt BETWEEN ? AND ? 
                      GROUP BY campaign 
                      ORDER BY visits DESC";
            $stmt = mysqli_prepare($conn, $query);
            if (!$stmt) {
                throw new Exception("Traffic by campaign query preparation failed: " . mysqli_error($conn));
            }
            mysqli_stmt_bind_param($stmt, 'ss', $startDate, $endDate);
            mysqli_stmt_execute($stmt);
            $result = mysqli_stmt_get_result($stmt);
            $data['report']['traffic_by_campaign'] = [];
            while ($row = mysqli_fetch_assoc($result)) {
                $data['report']['traffic_by_campaign'][] = [
                    'campaign' => $row['campaign'],
                    'visits' => (int)$row['visits']
                ];
            }
            mysqli_stmt_close($stmt);

            // Campaign Conversion Rates
            $query = "SELECT t.campaign, 
                             COUNT(DISTINCT CASE WHEN c.stage = 'user_register' THEN c.userId END) as user_register,
                             COUNT(DISTINCT CASE WHEN c.stage = 'user_login' THEN c.userId END) as user_login,
                             COUNT(DISTINCT CASE WHEN c.stage = 'add_to_cart' THEN c.userId END) as add_to_cart,
                             COUNT(DISTINCT CASE WHEN c.stage = 'proceed_to_checkout' THEN c.userId END) as proceed_to_checkout,
                             COUNT(DISTINCT CASE WHEN c.stage = 'payment_processed' THEN c.userId END) as payment_processed,
                             COUNT(DISTINCT CASE WHEN c.stage = 'completed_purchases' THEN c.userId END) as completed_purchases,
                             COUNT(DISTINCT CASE WHEN c.stage = 'view_order_confirmation' THEN c.userId END) as view_order_confirmation,
                             COUNT(DISTINCT CASE WHEN c.stage = 'abandoned_carts' THEN c.userId END) as abandoned_carts,
                             SUM(t.visits) as total_visits
                      FROM traffic_logs t
                      LEFT JOIN conversion_funnel c ON t.userId = c.userId 
                      AND c.createdAt BETWEEN ? AND ?
                      WHERE t.campaign IS NOT NULL AND t.createdAt BETWEEN ? AND ?
                      GROUP BY t.campaign
                      ORDER BY total_visits DESC";
            $stmt = mysqli_prepare($conn, $query);
            if (!$stmt) {
                throw new Exception("Campaign conversions query preparation failed: " . mysqli_error($conn));
            }
            mysqli_stmt_bind_param($stmt, 'ssss', $startDate, $endDate, $startDate, $endDate);
            mysqli_stmt_execute($stmt);
            $result = mysqli_stmt_get_result($stmt);
            $data['report']['campaign_conversions'] = [];
            while ($row = mysqli_fetch_assoc($result)) {
                $total_visits = (int)$row['total_visits'];
                $data['report']['campaign_conversions'][] = [
                    'campaign' => $row['campaign'],
                    'total_visits' => $total_visits,
                    'conversions' => [
                        'user_register' => (int)$row['user_register'],
                        'user_login' => (int)$row['user_login'],
                        'add_to_cart' => (int)$row['add_to_cart'],
                        'proceed_to_checkout' => (int)$row['proceed_to_checkout'],
                        'payment_processed' => (int)$row['payment_processed'],
                        'completed_purchases' => (int)$row['completed_purchases'],
                        'view_order_confirmation' => (int)$row['view_order_confirmation'],
                        'abandoned_carts' => (int)$row['abandoned_carts']
                    ],
                    'conversion_rates' => [
                        'user_register' => $total_visits > 0 ? ($row['user_register'] / $total_visits * 100) : 0,
                        'user_login' => $total_visits > 0 ? ($row['user_login'] / $total_visits * 100) : 0,
                        'add_to_cart' => $total_visits > 0 ? ($row['add_to_cart'] / $total_visits * 100) : 0,
                        'proceed_to_checkout' => $total_visits > 0 ? ($row['proceed_to_checkout'] / $total_visits * 100) : 0,
                        'payment_processed' => $total_visits > 0 ? ($row['payment_processed'] / $total_visits * 100) : 0,
                        'completed_purchases' => $total_visits > 0 ? ($row['completed_purchases'] / $total_visits * 100) : 0,
                        'view_order_confirmation' => $total_visits > 0 ? ($row['view_order_confirmation'] / $total_visits * 100) : 0,
                        'abandoned_carts' => $total_visits > 0 ? ($row['abandoned_carts'] / $total_visits * 100) : 0
                    ]
                ];
            }
            mysqli_stmt_close($stmt);
        } elseif ($section === 'active_users') {
            $query = "SELECT country, COUNT(*) as user_count 
                      FROM users 
                      WHERE lastActive BETWEEN ? AND ? AND deletedAt IS NULL 
                      GROUP BY country 
                      ORDER BY user_count DESC";
            $stmt = mysqli_prepare($conn, $query);
            if (!$stmt) {
                throw new Exception("Active users query preparation failed: " . mysqli_error($conn));
            }
            mysqli_stmt_bind_param($stmt, 'ss', $startDate, $endDate);
            mysqli_stmt_execute($stmt);
            $result = mysqli_stmt_get_result($stmt);
            $data['report']['active_users_by_country'] = [];
            while ($row = mysqli_fetch_assoc($result)) {
                $data['report']['active_users_by_country'][] = [
                    'country' => $row['country'] ?: 'Unknown',
                    'users' => (int)$row['user_count']
                ];
            }
            mysqli_stmt_close($stmt);
        } elseif ($section === 'traffic_sources') {
            $query = "SELECT source, SUM(visits) as visits 
                      FROM traffic_logs 
                      WHERE createdAt BETWEEN ? AND ? 
                      GROUP BY source 
                      ORDER BY visits DESC";
            $stmt = mysqli_prepare($conn, $query);
            if (!$stmt) {
                throw new Exception("Traffic sources query preparation failed: " . mysqli_error($conn));
            }
            mysqli_stmt_bind_param($stmt, 'ss', $startDate, $endDate);
            mysqli_stmt_execute($stmt);
            $result = mysqli_stmt_get_result($stmt);
            $data['report']['traffic_sources'] = [];
            while ($row = mysqli_fetch_assoc($result)) {
                $data['report']['traffic_sources'][] = [
                    'source' => $row['source'] ?: 'Direct',
                    'visits' => (int)$row['visits']
                ];
            }
            mysqli_stmt_close($stmt);
        } elseif ($section === 'monthly_target') {
            $query = "SELECT month, target_amount, achieved_amount 
                      FROM monthly_targets 
                      WHERE month BETWEEN DATE_FORMAT(?, '%Y-%m') AND DATE_FORMAT(?, '%Y-%m')";
            $stmt = mysqli_prepare($conn, $query);
            if (!$stmt) {
                throw new Exception("Monthly target query preparation failed: " . mysqli_error($conn));
            }
            mysqli_stmt_bind_param($stmt, 'ss', $startDate, $endDate);
            mysqli_stmt_execute($stmt);
            $result = mysqli_stmt_get_result($stmt);
            $data['report']['monthly_targets'] = [];
            while ($row = mysqli_fetch_assoc($result)) {
                $data['report']['monthly_targets'][] = [
                    'month' => $row['month'],
                    'target' => (float)$row['target_amount'],
                    'achieved' => (float)$row['achieved_amount'],
                    'percentage' => ($row['target_amount'] > 0) ? ($row['achieved_amount'] / $row['target_amount'] * 100) : 0
                ];
            }
            mysqli_stmt_close($stmt);
        } elseif ($section === 'activities') {
            $query = "SELECT action, resource, createdAt 
                      FROM audit_logs 
                      WHERE adminId = ? AND createdAt BETWEEN ? AND ? 
                      ORDER BY createdAt DESC";
            $stmt = mysqli_prepare($conn, $query);
            if (!$stmt) {
                throw new Exception("Activities query preparation failed: " . mysqli_error($conn));
            }
            mysqli_stmt_bind_param($stmt, 'iss', $_SESSION['admin_id'], $startDate, $endDate);
            mysqli_stmt_execute($stmt);
            $result = mysqli_stmt_get_result($stmt);
            $data['report']['activities'] = [];
            while ($row = mysqli_fetch_assoc($result)) {
                $data['report']['activities'][] = [
                    'action' => $row['action'],
                    'resource' => $row['resource'],
                    'createdAt' => $row['createdAt']
                ];
            }
            mysqli_stmt_close($stmt);
        }

        if (extension_loaded('apcu')) {
            apcu_store($cacheKey, $data, $cacheTTL);
            error_log("Cached data for $cacheKey");
        }
    } catch (Exception $e) {
        error_log("fetchReportData error: " . $e->getMessage());
        setAlert('error', 'Data Fetch Error', 'Failed to load report data: ' . htmlspecialchars($e->getMessage()));
    }
    return $data;
}

$section = isset($_GET['section']) ? sanitizeInput($_GET['section']) : 'traffic_breakdown';
$startDate = isset($_GET['startDate']) ? sanitizeInput($_GET['startDate']) : date('Y-m-d', strtotime('-30 days'));
$endDate = isset($_GET['endDate']) ? sanitizeInput($_GET['endDate']) : date('Y-m-d');
$search = isset($_GET['search']) ? sanitizeInput($_GET['search']) : '';
$data = fetchReportData($conn, $section, $startDate, $endDate);

// Fetch admin profile
$adminQuery = "SELECT adminId, adminName, adminImage, role, permissions FROM admin WHERE adminId = ?";
$stmt = mysqli_prepare($conn, $adminQuery);
if ($stmt) {
    mysqli_stmt_bind_param($stmt, 'i', $_SESSION['admin_id']);
    mysqli_stmt_execute($stmt);
    $admin = mysqli_stmt_get_result($stmt)->fetch_assoc();
    mysqli_stmt_close($stmt);
} else {
    error_log("Admin query preparation failed.");
    setAlert('error', 'Profile Error', 'Failed to load admin profile.');
    header('Location: ../../admin/login.php');
    exit;
}
$permissions = $admin['permissions'] ? json_decode($admin['permissions'], true) : [];

// Clear cache if requested
if (isset($_GET['clear_cache']) && (isSuperAdmin() || hasPermission('manage_site_settings'))) {
    if (extension_loaded('apcu')) {
        apcu_clear_cache();
        error_log("Cache cleared by admin ID {$_SESSION['admin_id']}");
        setAlert('success', 'Cache Cleared', 'Report cache cleared successfully.');
        header('Location: report.php?section=' . urlencode($section));
        exit;
    }
}

$currentPage = 'reports.php';
?>

<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Reports - OfferHub</title>
    <link rel="stylesheet" href="../../admin/assets/css/style.css">
    <link href="https://unpkg.com/boxicons@2.1.2/css/boxicons.min.css" rel="stylesheet">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.0.0/css/all.min.css">
    <script src="https://cdn.jsdelivr.net/npm/chart.js"></script>
    <script src="../../admin/assets/js/main.js"></script>
    <script type="module" src="../../admin/assets/js/charts.js"></script>
    <style>
        .report-filter {
            margin-bottom: 20px;
            padding: 20px;
            background: #fff;
            border-radius: 8px;
            box-shadow: 0 2px 4px rgba(0,0,0,0.1);
            display: flex;
            gap: 10px;
            align-items: center;
            flex-wrap: wrap;
        }
        .report-filter select, .report-filter input, .report-filter button {
            padding: 8px;
            border: 1px solid #e0e0e0;
            border-radius: 4px;
            font-size: 14px;
        }
        .report-filter button {
            background: var(--orange);
            color: #fff;
            border: none;
            cursor: pointer;
        }
        .report-filter button:hover {
            background: #e66b00;
        }
        .table-container {
            position: relative;
            background: #fff;
            border-radius: 8px;
            box-shadow: 0 2px 4px rgba(0,0,0,0.1);
            margin-bottom: 20px;
            padding: 15px;
        }
        .table-container table {
            width: 100%;
            border-collapse: collapse;
        }
        .table-container table th, .table-container table td {
            padding: 10px;
            text-align: left;
            border-bottom: 1px solid #e0e0e0;
        }
        .table-container table th {
            background: #f5f5f5;
            font-weight: bold;
        }
        .legend {
            margin-top: 20px;
            text-align: left;
        }
        .legend-item {
            display: flex;
            align-items: center;
            margin-bottom: 8px;
        }
        .legend-color {
            width: 12px;
            height: 12px;
            margin-right: 8px;
            border-radius: 50%;
        }
        .legend-label {
            flex: 1;
            font-size: 14px;
        }
        .legend-value {
            font-size: 14px;
        }
        .loading-spinner {
            display: none;
            position: absolute;
            top: 50%;
            left: 50%;
            transform: translate(-50%, -50%);
            font-size: 16px;
            color: var(--orange);
            z-index: 1000;
        }
        @media (max-width: 768px) {
            .report-filter {
                flex-direction: column;
                align-items: stretch;
            }
            .table-container table {
                display: block;
                overflow-x: auto;
                white-space: nowrap;
            }
            .table-container canvas {
                max-height: 300px;
            }
        }
    </style>
</head>
<body>
    <?php require __DIR__ . '/../../functions/alert.php'; ?>
    <div class="wrapper">

        <!-- Sidebar -->
        <?php include __DIR__ . '/../components/sidebar.php' ?>

        <!-- Main Content -->
        <main class="main-content">
            <header>
                <h1>Reports - <?php echo ucwords(str_replace('_', ' ', $data['section'])); ?></h1>
                <div class="header-tools">
                    <div class="searchbar-container">
                        <input type="search" placeholder="Search reports" id="report-search" value="<?php echo htmlspecialchars($search); ?>" aria-label="Search reports">
                        <i class='bx bx-search'></i>
                    </div>
                    <div class="user-profile" onclick="toggleUserMenu()" role="button" aria-haspopup="true" aria-expanded="false">
                        <img src="<?php echo htmlspecialchars($admin['adminImage'] ?: '../../admin/assets/icons/default-admin.png'); ?>" alt="Admin Profile">
                        <div>
                            <h4><?php echo htmlspecialchars($admin['adminName']); ?></h4>
                            <p><?php echo ucfirst($admin['role']); ?></p>
                        </div>
                        <i class='bx bx-chevron-down'></i>
                    </div>
                    <div class="user-menu" id="user-menu">
                        <ul>
                            <li><a href="profile.php"><i class='bx bx-user'></i> View Profile</a></li>
                            <li><a href="settings.php"><i class='bx bx-cog'></i> Account Settings</a></li>
                            <li><a href="../logout.php"><i class='bx bx-log-out'></i> Logout</a></li>
                        </ul>
                    </div>
                </div>
            </header>

            <div class="panels">
                <div class="middle-panel">
                    <div class="report-filter">
                        <select id="report-section" onchange="updateReportUrl()" aria-label="Select report type">
                            <option value="traffic_breakdown" <?php echo $section === 'traffic_breakdown' ? 'selected' : ''; ?>>Traffic Breakdown</option>
                            <option value="active_users" <?php echo $section === 'active_users' ? 'selected' : ''; ?>>Active Users</option>
                            <option value="traffic_sources" <?php echo $section === 'traffic_sources' ? 'selected' : ''; ?>>Traffic Sources</option>
                            <option value="monthly_target" <?php echo $section === 'monthly_target' ? 'selected' : ''; ?>>Monthly Targets</option>
                            <option value="activities" <?php echo $section === 'activities' ? 'selected' : ''; ?>>Recent Activities</option>
                        </select>
                        <select id="date-preset" onchange="setDateRange()" aria-label="Select date range preset">
                            <option value="custom" <?php echo !in_array($startDate, [date('Y-m-d', strtotime('-7 days')), date('Y-m-d', strtotime('-30 days')), date('Y-m-d', strtotime('-90 days'))]) ? 'selected' : ''; ?>>Custom</option>
                            <option value="last7days" <?php echo $startDate === date('Y-m-d', strtotime('-7 days')) && $endDate === date('Y-m-d') ? 'selected' : ''; ?>>Last 7 Days</option>
                            <option value="last30days" <?php echo $startDate === date('Y-m-d', strtotime('-30 days')) && $endDate === date('Y-m-d') ? 'selected' : ''; ?>>Last 30 Days</option>
                            <option value="last90days" <?php echo $startDate === date('Y-m-d', strtotime('-90 days')) && $endDate === date('Y-m-d') ? 'selected' : ''; ?>>Last 90 Days</option>
                        </select>
                        <input type="date" id="startDate" value="<?php echo htmlspecialchars($data['startDate']); ?>" aria-label="Start date">
                        <input type="date" id="endDate" value="<?php echo htmlspecialchars($data['endDate']); ?>" aria-label="End date">
                        <button onclick="updateReportUrl()" aria-label="Apply report filters">Apply Filter</button>
                        <?php if (isSuperAdmin() || hasPermission('view_reports')): ?>
                            <select id="export-format" aria-label="Select export format">
                                <option value="csv">CSV</option>
                                <option value="pdf">PDF</option>
                            </select>
                            <form id="export-form" method="POST" action="../functions/export_data.php" style="display:inline;">
                                <input type="hidden" name="type" value="<?php echo htmlspecialchars($data['section']); ?>">
                                <input type="hidden" name="csrf_token" value="<?php echo $_SESSION['csrf_token']; ?>">
                                <input type="hidden" name="startDate" id="export-startDate" value="<?php echo htmlspecialchars($data['startDate']); ?>">
                                <input type="hidden" name="endDate" id="export-endDate" value="<?php echo htmlspecialchars($data['endDate']); ?>">
                                <input type="hidden" name="format" id="export-format-hidden" value="csv">
                                <button type="submit" onclick="setExportFormat()" aria-label="Export report data">Export</button>
                            </form>
                        <?php endif; ?>
                        <?php if (isSuperAdmin() || hasPermission('manage_site_settings')): ?>
                            <a href="report.php?section=<?php echo urlencode($section); ?>&clear_cache=1" class="button" aria-label="Clear report cache">Clear Cache</a>
                        <?php endif; ?>
                    </div>
                    <div class="loading-spinner" id="loading-spinner"><i class='bx bx-loader-alt bx-spin'></i> Loading...</div>
                    <?php if ($data['section'] === 'traffic_breakdown'): ?>
                        <div class="table-container">
                            <div class="section-header">
                                <h4>Traffic by Page</h4>
                            </div>
                            <div class="section-body">
                                <canvas id="trafficByPageChart" height="150" aria-label="Traffic by Page Chart"></canvas>
                                <table role="grid">
                                    <thead>
                                        <tr>
                                            <th scope="col">Page</th>
                                            <th scope="col">Visits</th>
                                        </tr>
                                    </thead>
                                    <tbody>
                                        <?php if (!empty($data['report']['traffic_by_page'])): ?>
                                            <?php foreach ($data['report']['traffic_by_page'] as $row): ?>
                                                <tr>
                                                    <td><?php echo htmlspecialchars($row['page']); ?></td>
                                                    <td><?php echo number_format($row['visits']); ?></td>
                                                </tr>
                                            <?php endforeach; ?>
                                        <?php else: ?>
                                            <tr>
                                                <td colspan="2">No data available.</td>
                                            </tr>
                                        <?php endif; ?>
                                    </tbody>
                                </table>
                            </div>
                        </div>
                        <div class="table-container">
                            <div class="section-header">
                                <h4>Traffic by Campaign</h4>
                            </div>
                            <div class="section-body">
                                <canvas id="trafficByCampaignChart" height="150" aria-label="Traffic by Campaign Chart"></canvas>
                                <?php $trafficByCampaign = isset($data['report']['traffic_by_campaign']) && is_array($data['report']['traffic_by_campaign']) ? $data['report']['traffic_by_campaign'] : []; ?>
                                <div class="legend">
                                    <?php $colors = ['#FF7811', '#ffcc80', '#ffd699', '#ffe0b3', '#FFD1B3']; ?>
                                    <?php foreach ($trafficByCampaign as $index => $campaign): ?>
                                        <div class="legend-item">
                                            <div class="legend-color" style="background-color: <?php echo $colors[$index % count($colors)]; ?>;"></div>
                                            <div class="legend-label"><?php echo htmlspecialchars($campaign['campaign']); ?></div>
                                            <div class="legend-value"><strong><?php echo number_format($campaign['visits']); ?></strong></div>
                                        </div>
                                    <?php endforeach; ?>
                                </div>
                                <table role="grid">
                                    <thead>
                                        <tr>
                                            <th scope="col">Campaign</th>
                                            <th scope="col">Visits</th>
                                        </tr>
                                    </thead>
                                    <tbody>
                                        <?php if (!empty($data['report']['traffic_by_campaign'])): ?>
                                            <?php foreach ($data['report']['traffic_by_campaign'] as $row): ?>
                                                <tr>
                                                    <td><?php echo htmlspecialchars($row['campaign']); ?></td>
                                                    <td><?php echo number_format($row['visits']); ?></td>
                                                </tr>
                                            <?php endforeach; ?>
                                        <?php else: ?>
                                            <tr>
                                                <td colspan="2">No data available.</td>
                                            </tr>
                                        <?php endif; ?>
                                    </tbody>
                                </table>
                            </div>
                        </div>
                        <div class="table-container">
                            <div class="section-header">
                                <h4>Campaign Conversion Rates</h4>
                            </div>
                            <div class="section-body">
                                <canvas id="campaignConversionChart" height="150" aria-label="Campaign Conversion Rates Chart"></canvas>
                                <table role="grid">
                                    <thead>
                                        <tr>
                                            <th scope="col">Campaign</th>
                                            <th scope="col">Visits</th>
                                            <th scope="col">Registrations (%)</th>
                                            <th scope="col">Logins (%)</th>
                                            <th scope="col">Add to Cart (%)</th>
                                            <th scope="col">Checkout (%)</th>
                                            <th scope="col">Payments (%)</th>
                                            <th scope="col">Purchases (%)</th>
                                            <th scope="col">Confirmations (%)</th>
                                            <th scope="col">Abandoned (%)</th>
                                        </tr>
                                    </thead>
                                    <tbody>
                                        <?php if (!empty($data['report']['campaign_conversions'])): ?>
                                            <?php foreach ($data['report']['campaign_conversions'] as $row): ?>
                                                <tr>
                                                    <td><?php echo htmlspecialchars($row['campaign']); ?></td>
                                                    <td><?php echo number_format($row['total_visits']); ?></td>
                                                    <td><?php echo number_format($row['conversion_rates']['user_register'], 1); ?>%</td>
                                                    <td><?php echo number_format($row['conversion_rates']['user_login'], 1); ?>%</td>
                                                    <td><?php echo number_format($row['conversion_rates']['add_to_cart'], 1); ?>%</td>
                                                    <td><?php echo number_format($row['conversion_rates']['proceed_to_checkout'], 1); ?>%</td>
                                                    <td><?php echo number_format($row['conversion_rates']['payment_processed'], 1); ?>%</td>
                                                    <td><?php echo number_format($row['conversion_rates']['completed_purchases'], 1); ?>%</td>
                                                    <td><?php echo number_format($row['conversion_rates']['view_order_confirmation'], 1); ?>%</td>
                                                    <td><?php echo number_format($row['conversion_rates']['abandoned_carts'], 1); ?>%</td>
                                                </tr>
                                            <?php endforeach; ?>
                                        <?php else: ?>
                                            <tr>
                                                <td colspan="10">No data available.</td>
                                            </tr>
                                        <?php endif; ?>
                                    </tbody>
                                </table>
                            </div>
                        </div>
                    <?php elseif ($data['section'] === 'active_users'): ?>
                        <div class="table-container">
                            <div class="section-header">
                                <h4>Active Users by Country</h4>
                            </div>
                            <div class="section-body">
                                <canvas id="countryUsersChart" height="200" aria-label="Active Users by Country Chart"></canvas>
                                <div class="legend">
                                    <?php $colors = ['#FF7811', '#FFA366', '#FFB380', '#FFC199']; ?>
                                    <?php foreach ($data['report']['active_users_by_country'] as $index => $country): ?>
                                        <div class="legend-item">
                                            <div class="legend-color" style="background-color: <?php echo $colors[$index % count($colors)]; ?>;"></div>
                                            <div class="legend-label"><?php echo htmlspecialchars($country['country']); ?></div>
                                            <div class="legend-value"><strong><?php echo number_format($country['users']); ?></strong></div>
                                        </div>
                                    <?php endforeach; ?>
                                </div>
                                <table role="grid">
                                    <thead>
                                        <tr>
                                            <th scope="col">Country</th>
                                            <th scope="col">Users</th>
                                        </tr>
                                    </thead>
                                    <tbody>
                                        <?php if (!empty($data['report']['active_users_by_country'])): ?>
                                            <?php foreach ($data['report']['active_users_by_country'] as $row): ?>
                                                <tr>
                                                    <td><?php echo htmlspecialchars($row['country']); ?></td>
                                                    <td><?php echo number_format($row['users']); ?></td>
                                                </tr>
                                            <?php endforeach; ?>
                                        <?php else: ?>
                                            <tr>
                                                <td colspan="2">No data available.</td>
                                            </tr>
                                        <?php endif; ?>
                                    </tbody>
                                </table>
                            </div>
                        </div>
                    <?php elseif ($data['section'] === 'traffic_sources'): ?>
                        <div class="table-container">
                            <div class="section-header">
                                <h4>Traffic Sources</h4>
                            </div>
                            <div class="section-body">
                                <canvas id="trafficSourcesChart" height="200" aria-label="Traffic Sources Chart"></canvas>
                                <div class="legend">
                                    <?php $colors = ['#FF7811', '#ffcc80', '#ffd699', '#ffe0b3', '#FFD1B3']; ?>
                                    <?php foreach ($data['report']['traffic_sources'] as $index => $source): ?>
                                        <div class="legend-item">
                                            <div class="legend-color" style="background-color: <?php echo $colors[$index % count($colors)]; ?>;"></div>
                                            <div class="legend-label"><?php echo htmlspecialchars($source['source']); ?></div>
                                            <div class="legend-value"><strong><?php echo number_format($source['visits']); ?></strong></div>
                                        </div>
                                    <?php endforeach; ?>
                                </div>
                                <table role="grid">
                                    <thead>
                                        <tr>
                                            <th scope="col">Source</th>
                                            <th scope="col">Visits</th>
                                        </tr>
                                    </thead>
                                    <tbody>
                                        <?php if (!empty($data['report']['traffic_sources'])): ?>
                                            <?php foreach ($data['report']['traffic_sources'] as $row): ?>
                                                <tr>
                                                    <td><?php echo htmlspecialchars($row['source']); ?></td>
                                                    <td><?php echo number_format($row['visits']); ?></td>
                                                </tr>
                                            <?php endforeach; ?>
                                        <?php else: ?>
                                            <tr>
                                                <td colspan="2">No data available.</td>
                                            </tr>
                                        <?php endif; ?>
                                    </tbody>
                                </table>
                            </div>
                        </div>
                    <?php elseif ($data['section'] === 'monthly_target'): ?>
                        <div class="table-container">
                            <div class="section-header">
                                <h4>Monthly Targets</h4>
                            </div>
                            <div class="section-body">
                                <canvas id="monthlyTargetChart" height="200" aria-label="Monthly Targets Chart"></canvas>
                                <table role="grid">
                                    <thead>
                                        <tr>
                                            <th scope="col">Month</th>
                                            <th scope="col">Target</th>
                                            <th scope="col">Achieved</th>
                                            <th scope="col">Percentage</th>
                                        </tr>
                                    </thead>
                                    <tbody>
                                        <?php if (!empty($data['report']['monthly_targets'])): ?>
                                            <?php foreach ($data['report']['monthly_targets'] as $row): ?>
                                                <tr>
                                                    <td><?php echo htmlspecialchars($row['month']); ?></td>
                                                    <td>$<?php echo number_format($row['target'], 2); ?></td>
                                                    <td>$<?php echo number_format($row['achieved'], 2); ?></td>
                                                    <td><?php echo number_format($row['percentage'], 1); ?>%</td>
                                                </tr>
                                            <?php endforeach; ?>
                                        <?php else: ?>
                                            <tr>
                                                <td colspan="4">No data available.</td>
                                            </tr>
                                        <?php endif; ?>
                                    </tbody>
                                </table>
                            </div>
                        </div>
                    <?php elseif ($data['section'] === 'activities'): ?>
                        <div class="table-container">
                            <div class="section-header">
                                <h4>Recent Activities</h4>
                            </div>
                            <div class="section-body">
                                <table role="grid">
                                    <thead>
                                        <tr>
                                            <th scope="col">Action</th>
                                            <th scope="col">Resource</th>
                                            <th scope="col">Date</th>
                                        </tr>
                                    </thead>
                                    <tbody>
                                        <?php if (!empty($data['report']['activities'])): ?>
                                            <?php foreach ($data['report']['activities'] as $row): ?>
                                                <tr>
                                                    <td><?php echo htmlspecialchars($row['action']); ?></td>
                                                    <td><?php echo htmlspecialchars($row['resource']); ?></td>
                                                    <td><?php echo date('Y-m-d H:i:s', strtotime($row['createdAt'])); ?></td>
                                                </tr>
                                            <?php endforeach; ?>
                                        <?php else: ?>
                                            <tr>
                                                <td colspan="3">No data available.</td>
                                            </tr>
                                        <?php endif; ?>
                                    </tbody>
                                </table>
                            </div>
                        </div>
                    <?php else: ?>
                        <div class="table-container">
                            <p>Invalid report section.</p>
                        </div>
                    <?php endif; ?>
                </div>
            </div>
        </main>
    </div>

    <script type="module">
        import { 
            initTrafficByPageChart, 
            initTrafficByCampaignChart, 
            initCampaignConversionChart, 
            initTrafficChart, 
            initCountryUsersChart, 
            initMonthlyTargetChart 
        } from '../../admin/assets/js/charts.js';

        const reportData = <?php echo json_encode($data['report'], JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP); ?>;
        let charts = {};

        function showLoading() {
            document.getElementById('loading-spinner').style.display = 'block';
        }

        function hideLoading() {
            document.getElementById('loading-spinner').style.display = 'none';
        }

        function toggleUserMenu() {
            const userMenu = document.getElementById('user-menu');
            const isExpanded = userMenu.style.display === 'block';
            userMenu.style.display = isExpanded ? 'none' : 'block';
            document.querySelector('.user-profile').setAttribute('aria-expanded', !isExpanded);
        }

        function setDateRange() {
            const preset = document.getElementById('date-preset').value;
            const startDateInput = document.getElementById('startDate');
            const endDateInput = document.getElementById('endDate');
            const today = new Date().toISOString().split('T')[0];

            if (preset !== 'custom') {
                endDateInput.value = today;
                if (preset === 'last7days') {
                    startDateInput.value = new Date(new Date().setDate(new Date().getDate() - 7)).toISOString().split('T')[0];
                } else if (preset === 'last30days') {
                    startDateInput.value = new Date(new Date().setDate(new Date().getDate() - 30)).toISOString().split('T')[0];
                } else if (preset === 'last90days') {
                    startDateInput.value = new Date(new Date().setDate(new Date().getDate() - 90)).toISOString().split('T')[0];
                }
            }
        }

        function updateReportUrl() {
            showLoading();
            const section = document.getElementById('report-section').value;
            const startDate = document.getElementById('startDate').value;
            const endDate = document.getElementById('endDate').value;
            const search = document.getElementById('report-search').value;
            const query = new URLSearchParams({ section, startDate, endDate, search: encodeURIComponent(search) }).toString();
            window.location.href = `report.php?${query}`;
        }
        window.updateReportUrl = updateReportUrl;

        function setExportFormat() {
            const format = document.getElementById('export-format').value;
            document.getElementById('export-format-hidden').value = format;
            document.getElementById('export-startDate').value = document.getElementById('startDate').value;
            document.getElementById('export-endDate').value = document.getElementById('endDate').value;
        }

        function filterData(search) {
            const section = '<?php echo $section; ?>';
            const searchLower = search.toLowerCase();
            let filteredData = JSON.parse(JSON.stringify(reportData));

            if (section === 'traffic_breakdown') {
                filteredData.traffic_by_page = reportData.traffic_by_page.filter(row => row.page.toLowerCase().includes(searchLower));
                filteredData.traffic_by_campaign = reportData.traffic_by_campaign.filter(row => row.campaign.toLowerCase().includes(searchLower));
                filteredData.campaign_conversions = reportData.campaign_conversions.filter(row => row.campaign.toLowerCase().includes(searchLower));
            } else if (section === 'active_users') {
                filteredData.active_users_by_country = reportData.active_users_by_country.filter(row => row.country.toLowerCase().includes(searchLower));
            } else if (section === 'traffic_sources') {
                filteredData.traffic_sources = reportData.traffic_sources.filter(row => row.source.toLowerCase().includes(searchLower));
            } else if (section === 'monthly_target') {
                filteredData.monthly_targets = reportData.monthly_targets.filter(row => row.month.toLowerCase().includes(searchLower));
            } else if (section === 'activities') {
                filteredData.activities = reportData.activities.filter(row => 
                    row.action.toLowerCase().includes(searchLower) || 
                    row.resource.toLowerCase().includes(searchLower)
                );
            }

            updateCharts(filteredData);
            filterTables(searchLower);
        }

        function filterTables(search) {
            document.querySelectorAll('table tbody tr').forEach(row => {
                const cells = row.querySelectorAll('td');
                let match = search === '' || Array.from(cells).some(cell => cell.textContent.toLowerCase().includes(search));
                row.style.display = match ? '' : 'none';
            });
        }

        function updateCharts(data) {
            // Destroy existing charts to prevent memory leaks
            Object.values(charts).forEach(chart => chart?.destroy());

            <?php if ($data['section'] === 'traffic_breakdown'): ?>
                if (data.traffic_by_page && Array.isArray(data.traffic_by_page)) {
                    charts.trafficByPage = initTrafficByPageChart({ traffic_by_page: data.traffic_by_page });
                }
                if (data.traffic_by_campaign && Array.isArray(data.traffic_by_campaign)) {
                    charts.trafficByCampaign = initTrafficByCampaignChart({ traffic_by_campaign: data.traffic_by_campaign });
                }
                if (data.campaign_conversions && Array.isArray(data.campaign_conversions)) {
                    charts.campaignConversion = initCampaignConversionChart({ campaign_conversions: data.campaign_conversions });
                }
            <?php elseif ($data['section'] === 'active_users'): ?>
                if (data.active_users_by_country && Array.isArray(data.active_users_by_country)) {
                    charts.countryUsers = initCountryUsersChart({ active_users_by_country: data.active_users_by_country });
                }
            <?php elseif ($data['section'] === 'traffic_sources'): ?>
                if (data.traffic_sources && Array.isArray(data.traffic_sources)) {
                    charts.trafficSources = initTrafficChart({ traffic_sources: data.traffic_sources });
                }
            <?php elseif ($data['section'] === 'monthly_target'): ?>
                if (data.monthly_targets && Array.isArray(data.monthly_targets)) {
                    charts.monthlyTarget = initMonthlyTargetChart({ monthly_targets: data.monthly_targets });
                }
            <?php endif; ?>
        }

        window.onload = function() {
            showLoading();
            updateCharts(reportData);
            filterData('<?php echo addslashes($search); ?>');
            hideLoading();

            document.getElementById('report-search').addEventListener('input', function() {
                filterData(this.value);
            });

            document.getElementById('report-search').addEventListener('keypress', function(e) {
                if (e.key === 'Enter') {
                    updateReportUrl();
                }
            });

            document.addEventListener('click', function(e) {
                const userMenu = document.getElementById('user-menu');
                const userProfile = document.querySelector('.user-profile');
                if (!userProfile.contains(e.target) && !userMenu.contains(e.target)) {
                    userMenu.style.display = 'none';
                    userProfile.setAttribute('aria-expanded', 'false');
                }
            });

            // Initialize tooltips
            document.querySelectorAll('[title]').forEach(el => {
                el.addEventListener('mouseover', function() {
                    const tooltip = document.createElement('div');
                    tooltip.className = 'tooltip';
                    tooltip.innerText = this.title;
                    tooltip.style.position = 'absolute';
                    tooltip.style.background = 'var(--black)';
                    tooltip.style.color = 'var(--white)';
                    tooltip.style.padding = '5px 10px';
                    tooltip.style.borderRadius = '4px';
                    tooltip.style.zIndex = '1000';
                    document.body.appendChild(tooltip);
                    const rect = this.getBoundingClientRect();
                    tooltip.style.top = `${rect.top - tooltip.offsetHeight - 5}px`;
                    tooltip.style.left = `${rect.left + (rect.width - tooltip.offsetWidth) / 2}px`;
                    this._tooltip = tooltip;
                });
                el.addEventListener('mouseout', function() {
                    if (this._tooltip) {
                        this._tooltip.remove();
                        this._tooltip = null;
                    }
                });
            });
        };
    </script>
</body>
</html>