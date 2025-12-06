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

// Fetch campaigns data with caching
function fetchCampaigns($conn, $statusFilter = 'all') {
    $cacheKey = 'campaigns_data_' . $statusFilter . '_' . ($_SESSION['admin_id'] ?? 0);
    $cacheTTL = 300;

    if (extension_loaded('apcu') && apcu_exists($cacheKey)) {
        $cachedData = apcu_fetch($cacheKey);
        if ($cachedData !== false && is_array($cachedData)) {
            error_log("Cache hit for $cacheKey");
            return $cachedData;
        }
    }

    $data = ['campaigns' => [], 'status_filter' => $statusFilter];
    try {
        $query = "SELECT campaignId, name, startDate, endDate, budget, status 
                  FROM campaigns 
                  WHERE 1=1";
        $params = [];
        $types = '';
        if ($statusFilter !== 'all') {
            $query .= " AND status = ?";
            $params[] = $statusFilter;
            $types = 's';
        }
        $query .= " ORDER BY createdAt DESC";
        $stmt = mysqli_prepare($conn, $query);
        if (!$stmt) {
            throw new Exception("Campaigns query preparation failed: " . mysqli_error($conn));
        }
        if ($params) {
            mysqli_stmt_bind_param($stmt, $types, ...$params);
        }
        mysqli_stmt_execute($stmt);
        $result = mysqli_stmt_get_result($stmt);
        while ($row = mysqli_fetch_assoc($result)) {
            $data['campaigns'][] = [
                'campaignId' => (int)$row['campaignId'],
                'name' => $row['name'],
                'startDate' => $row['startDate'],
                'endDate' => $row['endDate'],
                'budget' => (float)$row['budget'],
                'status' => $row['status']
            ];
        }
        mysqli_stmt_close($stmt);

        if (extension_loaded('apcu')) {
            apcu_store($cacheKey, $data, $cacheTTL);
            error_log("Cached data for $cacheKey");
        }
    } catch (Exception $e) {
        error_log("fetchCampaigns error: " . $e->getMessage());
        setAlert('error', 'Data Fetch Error', 'Failed to load campaigns: ' . htmlspecialchars($e->getMessage()));
    }
    return $data;
}

// Handle form submissions
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!isSuperAdmin() && !hasPermission('manage_campaigns')) {
        setAlert('error', 'Permission Denied', 'You do not have permission to manage campaigns.');
        header('Location: campaigns.php');
        exit;
    }

    $action = isset($_POST['action']) ? $_POST['action'] : '';
    $csrf_token = $_POST['csrf_token'] ?? '';
    if ($csrf_token !== $_SESSION['csrf_token']) {
        setAlert('error', 'Invalid CSRF Token', 'Security check failed.');
        header('Location: campaigns.php');
        exit;
    }

    if ($action === 'add_campaign') {
        $name = sanitizeInput($_POST['name']);
        $startDate = $_POST['startDate'];
        $endDate = $_POST['endDate'];
        $budget = (float)$_POST['budget'];
        $status = in_array($_POST['status'], ['active', 'inactive']) ? $_POST['status'] : 'inactive';

        try {
            $query = "INSERT INTO campaigns (name, startDate, endDate, budget, status, createdAt, updatedAt) 
                      VALUES (?, ?, ?, ?, ?, NOW(), NOW())";
            $stmt = mysqli_prepare($conn, $query);
            if (!$stmt) {
                throw new Exception("Add campaign query preparation failed: " . mysqli_error($conn));
            }
            mysqli_stmt_bind_param($stmt, 'sssds', $name, $startDate, $endDate, $budget, $status);
            mysqli_stmt_execute($stmt);
            mysqli_stmt_close($stmt);
            apcu_clear_cache();
            setAlert('success', 'Campaign Added', 'Campaign added successfully.');
            header('Location: campaigns.php');
            exit;
        } catch (Exception $e) {
            error_log("Add campaign error: " . $e->getMessage());
            setAlert('error', 'Add Failed', 'Failed to add campaign: ' . htmlspecialchars($e->getMessage()));
        }
    } elseif ($action === 'edit_campaign') {
        $campaignId = (int)$_POST['campaignId'];
        $name = sanitizeInput($_POST['name']);
        $startDate = $_POST['startDate'];
        $endDate = $_POST['endDate'];
        $budget = (float)$_POST['budget'];
        $status = in_array($_POST['status'], ['active', 'inactive']) ? $_POST['status'] : 'inactive';

        try {
            $query = "UPDATE campaigns SET name = ?, startDate = ?, endDate = ?, budget = ?, status = ?, updatedAt = NOW() 
                      WHERE campaignId = ?";
            $stmt = mysqli_prepare($conn, $query);
            if (!$stmt) {
                throw new Exception("Edit campaign query preparation failed: " . mysqli_error($conn));
            }
            mysqli_stmt_bind_param($stmt, 'sssds', $name, $startDate, $endDate, $budget, $status, $campaignId);
            mysqli_stmt_execute($stmt);
            mysqli_stmt_close($stmt);
            apcu_clear_cache();
            setAlert('success', 'Campaign Updated', 'Campaign updated successfully.');
            header('Location: campaigns.php');
            exit;
        } catch (Exception $e) {
            error_log("Edit campaign error: " . $e->getMessage());
            setAlert('error', 'Update Failed', 'Failed to update campaign: ' . htmlspecialchars($e->getMessage()));
        }
    } elseif ($action === 'delete_campaign') {
        $campaignId = (int)$_POST['campaignId'];
        try {
            $query = "DELETE FROM campaigns WHERE campaignId = ?";
            $stmt = mysqli_prepare($conn, $query);
            if (!$stmt) {
                throw new Exception("Delete campaign query preparation failed: " . mysqli_error($conn));
            }
            mysqli_stmt_bind_param($stmt, 'i', $campaignId);
            mysqli_stmt_execute($stmt);
            mysqli_stmt_close($stmt);
            apcu_clear_cache();
            setAlert('success', 'Campaign Deleted', 'Campaign deleted successfully.');
            header('Location: campaigns.php');
            exit;
        } catch (Exception $e) {
            error_log("Delete campaign error: " . $e->getMessage());
            setAlert('error', 'Delete Failed', 'Failed to delete campaign: ' . htmlspecialchars($e->getMessage()));
        }
    }
}

$statusFilter = isset($_GET['status']) ? sanitizeInput($_GET['status']) : 'all';
if (!in_array($statusFilter, ['all', 'active', 'inactive'])) {
    $statusFilter = 'all';
}
$data = fetchCampaigns($conn, $statusFilter);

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
        setAlert('success', 'Cache Cleared', 'Campaigns cache cleared successfully.');
        header('Location: campaigns.php');
        exit;
    }
}
?>

<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Manage Campaigns - OfferHub</title>
    <link rel="stylesheet" href="../../admin/assets/css/style.css">
    <link href="https://unpkg.com/boxicons@2.1.2/css/boxicons.min.css" rel="stylesheet">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.0.0/css/all.min.css">
    <script src="../../admin/assets/js/main.js"></script>
    <style>
        .add-campaign-form {
            margin-bottom: 20px;
            padding: 20px;
            background: #fff;
            border-radius: 8px;
            box-shadow: 0 2px 4px rgba(0,0,0,0.1);
        }
        .add-campaign-form h4 {
            margin-bottom: 15px;
            color: var(--w4);
        }
        .add-campaign-form input, .add-campaign-form select {
            width: 100%;
            padding: 8px;
            margin-bottom: 10px;
            border: 1px solid #e0e0e0;
            border-radius: 4px;
        }
        .add-campaign-form button {
            padding: 8px 16px;
            background: var(--orange);
            color: #fff;
            border: none;
            border-radius: 4px;
            cursor: pointer;
        }
        .table-container table th, .table-container table td {
            padding: 10px;
            text-align: left;
        }
        .table-container table th {
            background: #f5f5f5;
            font-weight: bold;
        }
        .status.active { color: var(--green); }
        .status.inactive { color: var(--red); }
        .modal {
            display: none;
            position: fixed;
            top: 0;
            left: 0;
            width: 100%;
            height: 100%;
            background: rgba(0,0,0,0.5);
            justify-content: center;
            align-items: center;
        }
        .modal-content {
            background: #fff;
            padding: 20px;
            border-radius: 8px;
            width: 400px;
            max-width: 90%;
        }
        .modal-content h4 {
            margin-bottom: 15px;
        }
        .modal-content input, .modal-content select {
            width: 100%;
            padding: 8px;
            margin-bottom: 10px;
            border: 1px solid #e0e0e0;
            border-radius: 4px;
        }
        .modal-content button {
            padding: 8px 16px;
            margin-right: 10px;
            border: none;
            border-radius: 4px;
            cursor: pointer;
        }
        .modal-content button[type="submit"] {
            background: var(--orange);
            color: #fff;
        }
        .modal-content button[type="button"] {
            background: #e0e0e0;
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
                <h1>Manage Campaigns</h1>
                <div class="header-tools">
                    <div class="searchbar-container">
                        <input type="search" placeholder="Search campaigns" id="campaign-search">
                        <i class='bx bx-search'></i>
                    </div>
                    <div class="user-profile" onclick="toggleUserMenu()">
                        <img src="<?php echo htmlspecialchars($admin['adminImage'] ?: '../../admin/assets/icons/default-admin.png'); ?>" alt="Admin">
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
                    <?php if (isSuperAdmin() || hasPermission('manage_campaigns')): ?>
                        <div class="add-campaign-form">
                            <h4>Add New Campaign</h4>
                            <form method="POST" action="campaigns.php">
                                <input type="hidden" name="action" value="add_campaign">
                                <input type="hidden" name="csrf_token" value="<?php echo $_SESSION['csrf_token']; ?>">
                                <input type="text" name="name" placeholder="Campaign Name" required>
                                <input type="date" name="startDate" required>
                                <input type="date" name="endDate" required>
                                <input type="number" name="budget" placeholder="Budget ($)" step="0.01" required>
                                <select name="status" required>
                                    <option value="active">Active</option>
                                    <option value="inactive">Inactive</option>
                                </select>
                                <button type="submit">Add Campaign</button>
                            </form>
                        </div>
                    <?php endif; ?>
                    <div class="table-container">
                        <div class="section-header">
                            <h4>Campaigns</h4>
                            <select name="status_filter" id="status_filter" onchange="updateCampaignsUrl()">
                                <option value="all" <?php echo $data['status_filter'] == 'all' ? 'selected' : ''; ?>>All</option>
                                <option value="active" <?php echo $data['status_filter'] == 'active' ? 'selected' : ''; ?>>Active</option>
                                <option value="inactive" <?php echo $data['status_filter'] == 'inactive' ? 'selected' : ''; ?>>Inactive</option>
                            </select>
                        </div>
                        <div class="section-body">
                            <table>
                                <thead>
                                    <tr>
                                        <th>Campaign Name</th>
                                        <th>Start Date</th>
                                        <th>End Date</th>
                                        <th>Budget</th>
                                        <th>Status</th>
                                        <th>Actions</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    <?php if (!empty($data['campaigns'])): ?>
                                        <?php foreach ($data['campaigns'] as $campaign): ?>
                                            <tr>
                                                <td><?php echo htmlspecialchars($campaign['name']); ?></td>
                                                <td><?php echo htmlspecialchars($campaign['startDate']); ?></td>
                                                <td><?php echo htmlspecialchars($campaign['endDate']); ?></td>
                                                <td>$<?php echo number_format($campaign['budget'], 2); ?></td>
                                                <td><span class="status <?php echo $campaign['status']; ?>"><?php echo ucfirst($campaign['status']); ?></span></td>
                                                <td>
                                                    <?php if (isSuperAdmin() || hasPermission('manage_campaigns')): ?>
                                                        <button onclick="openEditModal(<?php echo htmlspecialchars(json_encode($campaign)); ?>)"><i class='bx bx-edit'></i></button>
                                                        <form method="POST" action="campaigns.php" style="display:inline;" onsubmit="return confirm('Are you sure you want to delete this campaign?');">
                                                            <input type="hidden" name="action" value="delete_campaign">
                                                            <input type="hidden" name="csrf_token" value="<?php echo $_SESSION['csrf_token']; ?>">
                                                            <input type="hidden" name="campaignId" value="<?php echo $campaign['campaignId']; ?>">
                                                            <button type="submit"><i class='bx bx-trash'></i></button>
                                                        </form>
                                                    <?php endif; ?>
                                                </td>
                                            </tr>
                                        <?php endforeach; ?>
                                    <?php else: ?>
                                        <tr>
                                            <td colspan="6">No campaigns available.</td>
                                        </tr>
                                    <?php endif; ?>
                                </tbody>
                            </table>
                        </div>
                    </div>
                </div>
            </div>

            <div id="edit-campaign-modal" class="modal">
                <div class="modal-content">
                    <h4>Edit Campaign</h4>
                    <form method="POST" action="campaigns.php">
                        <input type="hidden" name="action" value="edit_campaign">
                        <input type="hidden" name="csrf_token" value="<?php echo $_SESSION['csrf_token']; ?>">
                        <input type="hidden" name="campaignId" id="edit-campaign-id">
                        <input type="text" name="name" id="edit-campaign-name" required>
                        <input type="date" name="startDate" id="edit-campaign-startDate" required>
                        <input type="date" name="endDate" id="edit-campaign-endDate" required>
                        <input type="number" name="budget" id="edit-campaign-budget" step="0.01" required>
                        <select name="status" id="edit-campaign-status" required>
                            <option value="active">Active</option>
                            <option value="inactive">Inactive</option>
                        </select>
                        <button type="submit">Save Changes</button>
                        <button type="button" onclick="closeEditModal()">Cancel</button>
                    </form>
                </div>
            </div>
        </main>
    </div>

    <script>
        function toggleUserMenu() {
            const userMenu = document.getElementById('user-menu');
            userMenu.style.display = userMenu.style.display === 'block' ? 'none' : 'block';
        }

        function updateCampaignsUrl() {
            const status = document.getElementById('status_filter').value;
            const search = document.getElementById('campaign-search').value;
            const query = new URLSearchParams({ status, search: encodeURIComponent(search) }).toString();
            window.location.href = `campaigns.php?${query}`;
        }

        document.getElementById('campaign-search').addEventListener('input', function() {
            const search = this.value.toLowerCase();
            const rows = document.querySelectorAll('table tbody tr');
            rows.forEach(row => {
                const name = row.querySelector('td:nth-child(1)').textContent.toLowerCase();
                row.style.display = name.includes(search) ? '' : 'none';
            });
        });

        document.getElementById('campaign-search').addEventListener('keypress', function(e) {
            if (e.key === 'Enter') {
                updateCampaignsUrl();
            }
        });

        function openEditModal(campaign) {
            <?php if (!isSuperAdmin() && !hasPermission('manage_campaigns')): ?>
                window.showAlert('error', 'Permission Denied', 'You do not have permission to edit campaigns.');
                return;
            <?php endif; ?>
            document.getElementById('edit-campaign-id').value = campaign.campaignId;
            document.getElementById('edit-campaign-name').value = campaign.name;
            document.getElementById('edit-campaign-startDate').value = campaign.startDate;
            document.getElementById('edit-campaign-endDate').value = campaign.endDate;
            document.getElementById('edit-campaign-budget').value = campaign.budget;
            document.getElementById('edit-campaign-status').value = campaign.status;
            document.getElementById('edit-campaign-modal').style.display = 'flex';
        }

        function closeEditModal() {
            document.getElementById('edit-campaign-modal').style.display = 'none';
        }

        document.addEventListener('click', function(e) {
            const userMenu = document.getElementById('user-menu');
            const userProfile = document.querySelector('.user-profile');
            if (!userProfile.contains(e.target) && !userMenu.contains(e.target)) {
                userMenu.style.display = 'none';
            }
        });
    </script>
</body>
</html>