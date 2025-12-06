<?php
session_start();
require_once __DIR__ . '/../middleware/auth.php';
require_once __DIR__ . '/../functions/permissions.php';
require_once __DIR__ . '/../../functions/alert_helper.php';
require_once __DIR__ . '/../../config/config.php';

// Restrict to users with manage_integrations permission or superadmin
requirePermission('manage_integrations');

// Database connection (assumed from config.php)
global $conn;

// Fetch all integrations with configuration status
$query = "
    SELECT i.integrationId, i.name, i.description, i.icon, i.isActive, i.requiresApi,
           (SELECT COUNT(*) FROM integration_settings s WHERE s.integrationId = i.integrationId) as settingsCount
    FROM integrations i
    ORDER BY i.name
";
$result = mysqli_query($conn, $query);
$integrations = mysqli_fetch_all($result, MYSQLI_ASSOC);
mysqli_free_result($result);

// Handle integration connection/disconnection
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && verifyCsrfToken($_POST['csrf_token'])) {
    header('Content-Type: application/json');
    try {
        $integrationId = (int)$_POST['integration_id'];
        $action = $_POST['action'];
        $ip = $_SERVER['REMOTE_ADDR'];

        // Validate integration
        $query = "SELECT name, isActive, requiresApi FROM integrations WHERE integrationId = ?";
        $stmt = mysqli_prepare($conn, $query);
        mysqli_stmt_bind_param($stmt, 'i', $integrationId);
        mysqli_stmt_execute($stmt);
        $result = mysqli_stmt_get_result($stmt);
        $integration = mysqli_fetch_assoc($result);
        mysqli_stmt_close($stmt);

        if (!$integration) {
            throw new Exception('Invalid integration.');
        }

        if ($action === 'connect') {
            if ($integration['isActive']) {
                throw new Exception('Integration is already connected.');
            }
            if ($integration['requiresApi']) {
                // Check if settings exist
                $query = "SELECT COUNT(*) as count FROM integration_settings WHERE integrationId = ?";
                $stmt = mysqli_prepare($conn, $query);
                mysqli_stmt_bind_param($stmt, 'i', $integrationId);
                mysqli_stmt_execute($stmt);
                $result = mysqli_stmt_get_result($stmt);
                $settingsCount = mysqli_fetch_assoc($result)['count'];
                mysqli_stmt_close($stmt);

                if ($settingsCount === 0) {
                    throw new Exception('Please configure the integration before connecting.');
                }
            }

            $query = "UPDATE integrations SET isActive = 1 WHERE integrationId = ?";
            $stmt = mysqli_prepare($conn, $query);
            mysqli_stmt_bind_param($stmt, 'i', $integrationId);
            mysqli_stmt_execute($stmt);
            mysqli_stmt_close($stmt);

            // Log action
            $logQuery = "INSERT INTO audit_logs (adminId, action, resource, ip, createdAt) VALUES (?, 'connect_integration', ?, ?, NOW())";
            $stmt = mysqli_prepare($conn, $logQuery);
            $resource = 'integration_' . $integration['name'];
            mysqli_stmt_bind_param($stmt, 'iss', $_SESSION['admin_id'], $resource, $ip);
            mysqli_stmt_execute($stmt);
            mysqli_stmt_close($stmt);

            echo json_encode(['success' => true, 'message' => "{$integration['name']} has been connected successfully."]);
        } elseif ($action === 'disconnect' && $integration['isActive']) {
            $query = "UPDATE integrations SET isActive = 0 WHERE integrationId = ?";
            $stmt = mysqli_prepare($conn, $query);
            mysqli_stmt_bind_param($stmt, 'i', $integrationId);
            mysqli_stmt_execute($stmt);
            mysqli_stmt_close($stmt);

            // Log action
            $logQuery = "INSERT INTO audit_logs (adminId, action, resource, ip, createdAt) VALUES (?, 'disconnect_integration', ?, ?, NOW())";
            $stmt = mysqli_prepare($conn, $logQuery);
            $resource = 'integration_' . $integration['name'];
            mysqli_stmt_bind_param($stmt, 'iss', $_SESSION['admin_id'], $resource, $ip);
            mysqli_stmt_execute($stmt);
            mysqli_stmt_close($stmt);

            echo json_encode(['success' => true, 'message' => "{$integration['name']} has been disconnected successfully."]);
        } else {
            throw new Exception('Invalid action or integration state.');
        }
    } catch (Exception $e) {
        echo json_encode(['success' => false, 'message' => $e->getMessage()]);
    }
    exit;
}

// Handle adding new integration
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['add_integration']) && verifyCsrfToken($_POST['csrf_token'])) {
    try {
        $name = filter_var($_POST['name'], FILTER_SANITIZE_STRING);
        $description = filter_var($_POST['description'], FILTER_SANITIZE_STRING);
        $requiresApi = isset($_POST['requires_api']) ? 1 : 0;
        $icon = $_FILES['icon']['name'] ? '/admin/assets/icons/' . basename($_FILES['icon']['name']) : '/admin/assets/icons/default-integration.png';

        if (empty($name) || empty($description)) {
            throw new Exception('Name and description are required.');
        }

        // Validate icon upload
        if ($_FILES['icon']['name']) {
            $allowedTypes = ['image/png', 'image/jpeg', 'image/gif'];
            if (!in_array($_FILES['icon']['type'], $allowedTypes)) {
                throw new Exception('Only PNG, JPEG, and GIF images are allowed.');
            }
            if ($_FILES['icon']['size'] > 2 * 1024 * 1024) {
                throw new Exception('Icon file size must be less than 2MB.');
            }
            $targetDir = __DIR__ . '/../../admin/assets/icons/';
            $targetFile = $targetDir . basename($_FILES['icon']['name']);
            if (!move_uploaded_file($_FILES['icon']['tmp_name'], $targetFile)) {
                throw new Exception('Failed to upload icon.');
            }
        }

        // Insert integration
        $query = "INSERT INTO integrations (name, description, icon, isActive, requiresApi, createdAt) VALUES (?, ?, ?, 0, ?, NOW())";
        $stmt = mysqli_prepare($conn, $query);
        mysqli_stmt_bind_param($stmt, 'sssi', $name, $description, $icon, $requiresApi);
        mysqli_stmt_execute($stmt);
        mysqli_stmt_close($stmt);

        // Log action
        $logQuery = "INSERT INTO audit_logs (adminId, action, resource, ip, createdAt) VALUES (?, 'add_integration', ?, ?, NOW())";
        $stmt = mysqli_prepare($conn, $logQuery);
        $ip = $_SERVER['REMOTE_ADDR'];
        $resource = 'integration_' . $name;
        mysqli_stmt_bind_param($stmt, 'iss', $_SESSION['admin_id'], $resource, $ip);
        mysqli_stmt_execute($stmt);
        mysqli_stmt_close($stmt);

        setAlert('success', 'Integration Added', "Integration $name has been added successfully.");
    } catch (Exception $e) {
        setAlert('error', 'Error', $e->getMessage());
    }
    header('Location: integrations.php');
    exit;
}

// Handle saving integration settings
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['configure_integration']) && verifyCsrfToken($_POST['csrf_token'])) {
    header('Content-Type: application/json');
    try {
        $integrationId = (int)$_POST['integration_id'];
        $apiKey = filter_var($_POST['api_key'], FILTER_SANITIZE_STRING);
        $apiSecret = filter_var($_POST['api_secret'], FILTER_SANITIZE_STRING);

        // Validate integration
        $query = "SELECT name FROM integrations WHERE integrationId = ?";
        $stmt = mysqli_prepare($conn, $query);
        mysqli_stmt_bind_param($stmt, 'i', $integrationId);
        mysqli_stmt_execute($stmt);
        $result = mysqli_stmt_get_result($stmt);
        $integration = mysqli_fetch_assoc($result);
        mysqli_stmt_close($stmt);

        if (!$integration) {
            throw new Exception('Invalid integration.');
        }

        if (empty($apiKey)) {
            throw new Exception('API key is required.');
        }

        // Delete existing settings
        $query = "DELETE FROM integration_settings WHERE integrationId = ?";
        $stmt = mysqli_prepare($conn, $query);
        mysqli_stmt_bind_param($stmt, 'i', $integrationId);
        mysqli_stmt_execute($stmt);
        mysqli_stmt_close($stmt);

        // Insert new settings
        $query = "INSERT INTO integration_settings (integrationId, `key`, `value`, createdAt) VALUES (?, ?, ?, NOW())";
        $stmt = mysqli_prepare($conn, $query);
        $key = 'api_key';
        mysqli_stmt_bind_param($stmt, 'iss', $integrationId, $key, $apiKey);
        mysqli_stmt_execute($stmt);
        mysqli_stmt_close($stmt);

        if (!empty($apiSecret)) {
            $query = "INSERT INTO integration_settings (integrationId, `key`, `value`, createdAt) VALUES (?, ?, ?, NOW())";
            $stmt = mysqli_prepare($conn, $query);
            $key = 'api_secret';
            mysqli_stmt_bind_param($stmt, 'iss', $integrationId, $key, $apiSecret);
            mysqli_stmt_execute($stmt);
            mysqli_stmt_close($stmt);
        }

        // Log action
        $logQuery = "INSERT INTO audit_logs (adminId, action, resource, ip, createdAt) VALUES (?, 'configure_integration', ?, ?, NOW())";
        $stmt = mysqli_prepare($conn, $logQuery);
        $ip = $_SERVER['REMOTE_ADDR'];
        $resource = 'integration_' . $integration['name'];
        mysqli_stmt_bind_param($stmt, 'iss', $_SESSION['admin_id'], $resource, $ip);
        mysqli_stmt_execute($stmt);
        mysqli_stmt_close($stmt);

        echo json_encode(['success' => true, 'message' => "{$integration['name']} settings have been saved successfully."]);
    } catch (Exception $e) {
        echo json_encode(['success' => false, 'message' => $e->getMessage()]);
    }
    exit;
}

$search = isset($_GET['search']) ? mysqli_real_escape_string($conn, trim($_GET['search'])) : '';
$where = $search ? "WHERE name LIKE '%$search%' OR description LIKE '%$search%'" : '';
$query = "SELECT i.integrationId, i.name, i.description, i.icon, i.isActive, i.requiresApi, (SELECT COUNT(*) FROM integration_settings s WHERE s.integrationId = i.integrationId) as settingsCount FROM integrations i $where ORDER BY i.name";

$query = "SELECT `key`, `value` FROM integration_settings WHERE integrationId = ?";
$stmt = mysqli_prepare($conn, $query);
mysqli_stmt_bind_param($stmt, 'i', $integrationId);
mysqli_stmt_execute($stmt);
$settings = mysqli_fetch_all(mysqli_stmt_get_result($stmt), MYSQLI_ASSOC);
$apiKey = '';
$apiSecret = '';
foreach ($settings as $setting) {
    if ($setting['key'] === 'api_key') $apiKey = $setting['value'];
    if ($setting['key'] === 'api_secret') $apiSecret = $setting['value'];
}

if (!empty($settings['in_app_notifications'])) {
    // Prepare muted categories for SQL
    $mutedCategoriesArr = is_array($mutedCategories) ? $mutedCategories : [];
    $mutedPlaceholders = '';
    $params = [$_SESSION['admin_id']];
    $types = 'i';

    if (!empty($mutedCategoriesArr)) {
        $mutedPlaceholders = implode(',', array_fill(0, count($mutedCategoriesArr), '?'));
        $params = array_merge($params, $mutedCategoriesArr);
        $types .= str_repeat('s', count($mutedCategoriesArr));
    }

    $query = "SELECT id, type, title, message, is_read, createdAt
              FROM admin_notifications
              WHERE adminId = ?";

    if ($mutedPlaceholders) {
        $query .= " AND type NOT IN ($mutedPlaceholders)";
    }

    $query .= " ORDER BY createdAt DESC LIMIT 20";
    $stmt = mysqli_prepare($conn, $query);

    // Dynamic bind_param
    $bind_names[] = $types;
    foreach ($params as $key => $value) {
        $bind_names[] = &$params[$key];
    }
    call_user_func_array([$stmt, 'bind_param'], $bind_names);

    mysqli_stmt_execute($stmt);
    $result = mysqli_stmt_get_result($stmt);
    $notifications = $result->fetch_all(MYSQLI_ASSOC);
    mysqli_stmt_close($stmt);

    // Count unread
    foreach ($notifications as $n) {
        if (!$n['is_read']) $unreadCount++;
    }
}

// Fetch current admin profile
$adminQuery = "SELECT adminId, adminName, email, phoneNumber, adminImage, role, permissions FROM admin WHERE adminId = ?";
$stmt = mysqli_prepare($conn, $adminQuery);
mysqli_stmt_bind_param($stmt, 'i', $_SESSION['admin_id']);
mysqli_stmt_execute($stmt);
$admin = mysqli_stmt_get_result($stmt)->fetch_assoc();
mysqli_stmt_close($stmt);
$permissions = $admin['permissions'] ? json_decode($admin['permissions'], true) : [];

$currentPage = 'integrations.php';
?>

<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Integrations - OfferHub Admin</title>
    <link rel="stylesheet" href="../../admin/assets/css/style.css">
    <link href="https://unpkg.com/boxicons@2.1.2/css/boxicons.min.css" rel="stylesheet">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.0.0/css/all.min.css">
    <script src="../../admin/assets/js/main.js"></script>
    <style>
        .main-content { height: 1000px; }
        .integrations-header {
            display: flex;
            justify-content: flex-end;
            margin-bottom: 20px;
            margin-top: 5rem;
        }
        .add-integration-btn {
            background-color: var(--orange);
            color: #fff;
            border: none;
            padding: 10px 20px;
            border-radius: 5px;
            font-size: 14px;
            cursor: pointer;
            transition: background-color 0.3s ease;
        }
        .add-integration-btn:hover {
            background-color: var(--dark-orange);
        }
        .integrations-container {
            display: grid;
            grid-template-columns: repeat(auto-fit, minmax(300px, 1fr));
            gap: 20px;
            padding: 20px;
        }
        .integration-card {
            background: var(--w1);
            border: 1px solid var(--w2);
            border-radius: 8px;
            padding: 20px;
        }
        .integration-card.active {
            border: 2px solid var(--orange);
        }
        .integration-card .card-header {
            display: flex;
            justify-content: space-between;
            align-items: center;
        }
        .integration-card .card-header h4 {
            font-size: 15px;
            margin: 0;
            color: var(--w4);
        }
        .integration-card .card-header img {
            width: 1.5rem;
        }
        .integration-card .card-body p {
            font-size: 13px;
            color: var(--w3);
            margin: 5px 0;
        }
        .integration-card .card-body .status {
            font-size: 12px;
            margin: 10px 0;
        }
        .integration-card .card-body .status.configured {
            color: #28a745;
        }
        .integration-card .card-body .status.not-configured {
            color: #dc3545;
        }
        .integration-card .card-body .button-group {
            display: flex;
            gap: 10px;
            margin-top: 4rem;
        }
        .integration-card .card-body button {
            background: var(--orange);
            color: #fff;
            border: none;
            width: 100%;
            height: 2.5rem;
            border-radius: 4px;
            cursor: pointer;
        }
        .integration-card .card-body button:hover {
            background: var(--dark-orange);
        }
        .integration-card .card-body button.configure {
            background: #6c757d;
        }
        .integration-card .card-body button.configure:hover {
            background: #5a6268;
        }
        
    </style>
</head>
<body>
    <?php include __DIR__ . '/../../functions/alert.php'; ?>
    <div class="wrapper">
        <!-- Sidebar -->
        <?php include __DIR__ . '/../components/sidebar.php' ?>

        <!-- Main Content -->
        <main class="main-content">
            <header>
                <h1>Integrations</h1>
                <div class="header-tools">
                    <div class="searchbar-container">
                        <input type="search" id="search-input" placeholder="Search integrations" value="<?php echo htmlspecialchars($search); ?>">
                        <i class='bx bx-search'></i>
                    </div>
                    <div class="header-action">
                        <a href="#" class="admin-message"><i class='bx bx-message-square-dots'></i></a>
                        <button class="admin-notification-btn" onclick="openNotificationModal()"><i class='bx bx-bell'></i></button>
                        <div id="notification-modal" class="notification-modal" style="display: none;">
                            <div class="modal-content">
                                <div class="modal-header">
                                    <div class="modal-title">
                                        <h4>Notifications</h4>
                                        <p>Stay updated with your latest notifications</p>
                                    </div>
                                    <div class="modal-close-btns">
                                        <button class="expand-modal"><i class='bx bx-expand'></i></button>
                                        <button class="close-modal" onclick="closeNotificationModal()">×</button>
                                    </div>
                                </div>
                                <div class="notification-nav">
                                    <div class="notification-nav-buttons">
                                        <button class="active">All</button>
                                        <button>Unread(12)</button>
                                    </div>
                                    <div class="notification-nav-actions">
                                        <button><i class='bx bx-check-double'></i> Mark all as read</button>
                                    </div>
                                </div>
                                <div class="modal-body">
                                    <div class="notification-list">
                                        <p class="list-title">Today</p>
                                        <div class="notification">
                                            <div class="notification-icon"><i class='bx bx-user'></i></div>
                                            <div class="notification-text">
                                                <h4 class="text">John Doe has submitted a leave request for July 25-27, 2025.</h4>
                                                <p class="date">July 16, 2025 | 09:00 PM</p>
                                            </div>
                                        </div>
                                    </div>
                                </div>
                                <div class="modal-footer">
                                    <button onclick="closeNotificationModal()">Close</button>
                                </div>
                            </div>
                        </div>
                    </div>
                    <div class="user-profile" onclick="toggleUserMenu()">
                        <img src="<?php echo htmlspecialchars($admin['adminImage']); ?>" alt="User">
                        <div>
                            <h4><?php echo htmlspecialchars($admin['adminName']); ?></h4>
                            <p><?php echo ucfirst($admin['role']); ?></p>
                        </div>
                        <i class='bx bx-chevron-down'></i>
                    </div>
                    <div class="user-menu" id="user-menu">
                        <ul>
                            <li><a href="../../admin/pages/profile.php"><i class='bx bx-user'></i> View Profile</a></li>
                            <li><a href="../../admin/pages/settings.php"><i class='bx bx-cog'></i> Account Settings</a></li>
                            <li><a href="../../admin/logout.php"><i class='bx bx-log-out'></i> Logout</a></li>
                        </ul>
                    </div>
                </div>
            </header>
            <div>
                <div class="integrations-header">
                    <button class="add-integration-btn" onclick="openAddIntegrationModal()">+ Add Integration</button>
                </div>

                <div class="integrations-container">
                    <?php if (empty($integrations)): ?>
                        <p>No integrations available.</p>
                    <?php else: ?>
                        <?php foreach ($integrations as $integration): ?>
                            <div class="integration-card<?php echo $integration['isActive'] ? ' active' : ''; ?>">
                                <div class="card-header">
                                    <h4><?php echo htmlspecialchars($integration['name']); ?></h4>
                                    <img src="<?php echo htmlspecialchars($integration['icon']); ?>" alt="<?php echo htmlspecialchars($integration['name']); ?>">
                                </div>
                                <div class="card-body">
                                    <p><?php echo htmlspecialchars($integration['description']); ?></p>
                                    <p class="status <?php echo $integration['settingsCount'] > 0 ? 'configured' : 'not-configured'; ?>">
                                                    <?php echo $integration['settingsCount'] > 0 ? 'Configured' : 'Not Configured'; ?>
                                    </p>
                                    <div class="button-group">
                                        <button type="button" class="<?php echo $integration['isActive'] ? 'disconnect' : 'connect'; ?>" 
                                                onclick="connectIntegration(<?php echo $integration['integrationId']; ?>, '<?php echo $integration['isActive'] ? 'disconnect' : 'connect'; ?>', <?php echo $integration['requiresApi'] ? 'true' : 'false'; ?>, <?php echo $integration['settingsCount'] > 0 ? 'true' : 'false'; ?>)">
                                            <?php echo $integration['isActive'] ? 'Disconnect' : 'Connect'; ?>
                                        </button>
                                        <button type="button" class="configure" onclick="openConfigureModal(<?php echo $integration['integrationId']; ?>, '<?php echo htmlspecialchars(addslashes($integration['name'])); ?>')">Configure</button>
                                    </div>
                                </div>
                            </div>
                        <?php endforeach; ?>
                    <?php endif; ?>
                </div>
            </div>

            <footer>
                <p>Copyright © 2025 OfferHub <a href="#">Privacy Policy</a> <a href="#">Terms & Conditions</a> <a href="#">Contact</a></p>
            </footer>
        </main>
    </div>

    <!-- Add Integration Modal -->
    <div id="add-integration-modal" class="modal" style="display: none;">
        <div class="modal-content">
            <form method="POST" enctype="multipart/form-data">
                <div class="modal-header">
                    <h4>Add New Integration</h4>
                    <button class="close-modal" onclick="closeAddIntegrationModal()">×</button>
                </div>
                <div class="modal-body">
                    <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($_SESSION['csrf_token']); ?>">
                    <input type="hidden" name="add_integration" value="1">
                    <div class="input-group">
                        <input type="text" id="name" name="name" placeholder="Integration name" required>
                    </div>
                    <div class="input-group">
                        <input type="text" id="description" name="description" placeholder="Description" required>
                    </div>
                    <div class="image-group">
                        <label for="">
                            <input type="file" id="icon" name="icon" accept="image/*">
                            <span>Icon (optional)</span>
                        </label>
                    </div>
                    <label for="requires_api">
                        <input type="checkbox" id="requires_api" name="requires_api"> Requires API Key
                    </label>
                </div>
                <div class="modal-footer">
                    <button type="submit">Add Integration</button>
                    <button type="button" onclick="closeAddIntegrationModal()">Cancel</button>
                </div>
            </form>
        </div>
    </div>

    <!-- Configure Integration Modal -->
    <div id="configure-integration-modal" class="modal" style="display: none;">
        <div class="modal-content">
            <form id="configure-integration-form">
                <div class="modal-header">
                    <h3>Configure <span id="configure-integration-name"></span></h3>
                    <button class="close-modal" onclick="closeConfigureModal()">×</button>
                </div>
                <div class="modal-body">
                    <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($_SESSION['csrf_token']); ?>">
                    <input type="hidden" name="configure_integration" value="1">
                    <input type="hidden" name="integration_id" id="configure-integration-id">
                    <div class="input-group">
                        <input type="text" id="api_key" name="api_key" placeholder="API Key" value="<?php echo htmlspecialchars($apiKey); ?>" required>
                    </div>
                    <div class="input-group">
                        <input type="text" id="api_secret" name="api_secret" placeholder="API Secret (optional)" value="<?php echo htmlspecialchars($apiSecret); ?>">
                    </div>
                </div>
                <div class="modal-footer">
                    <button type="submit">Save Settings</button>
                    <button type="button" onclick="closeConfigureModal()">Cancel</button>
                </div>
            </form>
        </div>
    </div>

    <script>
        function openAddIntegrationModal() {
            document.getElementById('add-integration-modal').style.display = 'flex';
        }

        function closeAddIntegrationModal() {
            document.getElementById('add-integration-modal').style.display = 'none';
        }

        function openConfigureModal(integrationId, integrationName) {
            document.getElementById('configure-integration-id').value = integrationId;
            document.getElementById('configure-integration-name').textContent = integrationName;
            document.getElementById('configure-integration-modal').style.display = 'flex';
        }

        function closeConfigureModal() {
            document.getElementById('configure-integration-modal').style.display = 'none';
            document.getElementById('configure-integration-form').reset();
        }

        function openNotificationModal() {
            document.getElementById('notification-modal').style.display = 'flex';
        }

        function closeNotificationModal() {
            document.getElementById('notification-modal').style.display = 'none';
        }

        document.addEventListener('click', function(event) {
            const dropdowns = document.querySelectorAll('.dropdown-menu');
            dropdowns.forEach(function(dropdown) {
                if (!dropdown.contains(event.target) && !dropdown.previousElementSibling.contains(event.target)) {
                    dropdown.style.display = 'none';
                }
            });
        });

        function connectIntegration(id, action, requiresApi, isConfigured) {
            if (action === 'connect' && requiresApi && !isConfigured) {
                alert('Please configure the integration before connecting.');
                openConfigureModal(id, document.querySelector(`.integration-card:nth-child(${Math.floor(id)})`).querySelector('h4').textContent);
                return;
            }

            const formData = new FormData();
            formData.append('csrf_token', '<?php echo htmlspecialchars($_SESSION['csrf_token']); ?>');
            formData.append('integration_id', id);
            formData.append('action', action);

            fetch('integrations.php', {
                method: 'POST',
                body: formData
            })
            .then(response => response.json())
            .then(data => {
                if (data.success) {
                    alert(data.message);
                    window.location.reload();
                } else {
                    alert('Error: ' + data.message);
                }
            })
            .catch(error => alert('Error: ' + error));
        }

        document.getElementById('configure-integration-form').addEventListener('submit', function(e) {
            e.preventDefault();
            const formData = new FormData(this);

            fetch('integrations.php', {
                method: 'POST',
                body: formData
            })
            .then(response => response.json())
            .then(data => {
                if (data.success) {
                    alert(data.message);
                    closeConfigureModal();
                    window.location.reload();
                } else {
                    alert('Error: ' + data.message);
                }
            })
            .catch(error => alert('Error: ' + error));
        });

        document.getElementById('search-input').addEventListener('input', function() {
            window.location.href = `integrations.php?search=${encodeURIComponent(this.value)}`;
        });
    </script>
</body>
</html>