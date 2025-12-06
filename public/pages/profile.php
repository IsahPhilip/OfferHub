<?php
session_start();
require __DIR__ . '/../../config/config.php';
require __DIR__ . '/../../functions/alert_helper.php';

// Ensure user is logged in
if (!isset($_SESSION['user_id'])) {
    header('Location: ../../index.php');
    exit;
}

$userId = intval($_SESSION['user_id']);

// Fetch user data
$userQuery = "SELECT userId, userName, firstName, lastName, email, phoneNumber, userImage, bio, lastActive, createdAt FROM users WHERE userId = ?";
$stmt = $conn->prepare($userQuery);
if (!$stmt) {
    error_log("profile.php: Failed to prepare user query for userId: $userId, Error: " . $conn->error);
    setAlert('error', 'Error', 'Failed to load profile data');
    header('Location: ../../public/index.php');
    exit;
}
$stmt->bind_param("i", $userId);
$stmt->execute();
$userResult = $stmt->get_result();
$user = $userResult->fetch_assoc();
$stmt->close();

if (!$user) {
    error_log("profile.php: No user found for userId: $userId");
    setAlert('error', 'Error', 'User not found');
    header('Location: ../../public/login.php');
    exit;
}

// Check for incomplete profile
$requiredFields = ['userName', 'firstName', 'lastName', 'email', 'phoneNumber', 'bio'];
$missingFields = array_filter($requiredFields, fn($field) => empty($user[$field]));
if (!empty($missingFields)) {
    setAlert('warning', 'Incomplete Profile', 'Please update your profile with your ' . implode(', ', $missingFields) . '.');
}

// Format the last updated date
$lastUpdated = isset($user['lastActive']) ? date("F j, Y", strtotime($user['lastActive'])) : (isset($user['createdAt']) ? date("F j, Y", strtotime($user['createdAt'])) : '');

// Fetch shipping address
$shippingQuery = "SELECT addressId, shippingAddressLine1, shippingAddressLine2, shippingCity, shippingZip, shippingCountry FROM shipping_addresses WHERE userId = ? LIMIT 1";
$stmt = $conn->prepare($shippingQuery);
if (!$stmt) {
    error_log("profile.php: Failed to prepare shipping query for userId: $userId, Error: " . $conn->error);
}
$stmt->bind_param("i", $userId);
$stmt->execute();
$shippingResult = $stmt->get_result();
$shippingAddress = $shippingResult->fetch_assoc() ?: [];
$stmt->close();

// Check for missing required shipping fields
$requiredShippingFields = ['shippingAddressLine1', 'shippingCity', 'shippingZip', 'shippingCountry'];
$missingShippingFields = $shippingAddress ? array_filter($requiredShippingFields, fn($field) => empty($shippingAddress[$field])) : $requiredShippingFields;
if (!empty($missingShippingFields)) {
    setAlert('warning', 'Incomplete Shipping Address', 'Please update your shipping address with your ' . implode(', ', $missingShippingFields) . '.');
}

// Fetch billing address
$billingQuery = "SELECT addressId, billingAddressLine1, billingAddressLine2, billingCity, billingZip, billingCountry FROM billing_addresses WHERE userId = ? LIMIT 1";
$stmt = $conn->prepare($billingQuery);
if (!$stmt) {
    error_log("profile.php: Failed to prepare billing query for userId: $userId, Error: " . $conn->error);
}
$stmt->bind_param("i", $userId);
$stmt->execute();
$billingResult = $stmt->get_result();
$billingAddress = $billingResult->fetch_assoc() ?: [];
$stmt->close();

// Check for missing required billing fields
$requiredBillingFields = ['billingAddressLine1', 'billingCity', 'billingZip', 'billingCountry'];
$missingBillingFields = $billingAddress ? array_filter($requiredBillingFields, fn($field) => empty($billingAddress[$field])) : $requiredBillingFields;

// Check if billing address is same as shipping
$billingSameAsShipping = false;
if ($shippingAddress && $billingAddress) {
    $billingSameAsShipping = (
        ($shippingAddress['shippingAddressLine1'] ?? '') === ($billingAddress['billingAddressLine1'] ?? '') &&
        ($shippingAddress['shippingAddressLine2'] ?? '') === ($billingAddress['billingAddressLine2'] ?? '') &&
        ($shippingAddress['shippingCity'] ?? '') === ($billingAddress['billingCity'] ?? '') &&
        ($shippingAddress['shippingZip'] ?? '') === ($billingAddress['billingZip'] ?? '') &&
        ($shippingAddress['shippingCountry'] ?? '') === ($billingAddress['billingCountry'] ?? '')
    );
}

if (!empty($missingBillingFields) && !$billingSameAsShipping) {
    setAlert('warning', 'Incomplete Billing Address', 'Please update your billing address with your ' . implode(', ', $missingBillingFields) . '.');
}

// Initialize $paymentMethods array
$paymentMethods = [];

// Fetch payment methods from the database
try {
    // Check database connection
    if ($conn->connect_error) {
        error_log("Database connection failed: " . $conn->connect_error);
        $paymentMethods = [];
    } else {
        $stmt = $conn->prepare("SELECT paymentId, paymentMethod, label, lastFourDigits, expiryDate, isDefault FROM payment_methods WHERE userId = ?");
        if (!$stmt) {
            error_log("Prepare failed: " . $conn->error);
            $paymentMethods = [];
        } else {
            $stmt->bind_param("i", $user_id);
            if ($stmt->execute()) {
                $result = $stmt->get_result();
                $paymentMethods = $result->fetch_all(MYSQLI_ASSOC); // Fetch as array
            } else {
                error_log("Query failed for user $user_id: " . $stmt->error);
                $paymentMethods = [];
            }
            $stmt->close();
        }
    }
} catch (Exception $e) {
    error_log("Exception while fetching payment methods: " . $e->getMessage());
    $paymentMethods = [];
}
?>

<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Profile - OfferHub</title>
    <link rel="stylesheet" href="../../public/assets/css/style.css">
    <link rel="stylesheet" href="../../public/assets/css/profile.css">
    <link href="https://unpkg.com/boxicons@2.1.2/css/boxicons.min.css" rel='stylesheet'>
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.0.0/css/all.min.css">
    <script src="../../public/assets/js/profile.js"></script>
    <script src="https://www.gstatic.com/firebasejs/9.6.0/firebase-app.js"></script>
    <script src="https://www.gstatic.com/firebasejs/9.6.0/firebase-messaging.js"></script>
</head>
<body>
    <!-- Header -->
    <?php require __DIR__ . '../../components/header.php'; ?>
    <?php require __DIR__ . '/../../functions/alert.php'; ?>

<div class="container">
    <div class="container-header">
        <div class="breadcrumb">
            <a href="index.php">Home</a> &gt; <a href="public/assets/pages/profile.php">My Profile</a>
        </div>

        <div class="profile-nav">
            <button class="nav-btn active-nav" data-target="profile-section">My Profile</button>
            <button class="nav-btn" data-target="payment-section">Payment Methods</button>
            <button class="nav-btn" data-target="security-section">Security</button>
            <button class="nav-btn" data-target="notification-section">Notification</button>
            <button class="nav-btn" data-target="delete-account-section">Delete Account</button>
        </div>
    </div>

    <div class="main profile-section" id="profile-section">
        <div class="main-title">
            <h2>My Profile</h2>
            <p>Last updated: <span class="profile-updated"><?php echo htmlspecialchars($lastUpdated); ?></span></p>
        </div>
        <div class="main-content">
            <form id="profile-form" action="../functions/update_profile.php" method="post" enctype="multipart/form-data">
                <div class="user-profile-picture">
                    <div class="profile-picture">
                        <img src="<?php echo htmlspecialchars($user['userImage'] ? '../../' . $user['userImage'] : '../../public/assets/images/default-user.png'); ?>" alt="Profile Picture">
                    </div>
                    <div class="profile-picture-action">
                        <input type="file" id="profileImage" name="profileImage" accept="image/*" style="display: none;">
                        <button type="button" class="upload-picture" onclick="document.getElementById('profileImage').click()">Upload New Picture</button>
                        <button type="button" class="remove-profile-picture">Remove Picture</button>
                    </div>
                </div>

                <div class="section personal-information">
                    <div class="section-header">
                        <h3>Personal Information</h3>
                        <button class="edit-personal-information" type="button">
                            <p>Edit</p>
                            <i class='bx bxs-edit-alt'></i>
                        </button>
                    </div>
                    <div class="content">
                        <div class="input-group">
                            <label for="first-name">First Name</label>
                            <input type="text" id="first-name" name="firstName" value="<?php echo htmlspecialchars($user['firstName'] ?? ''); ?>" disabled data-original-value="<?php echo htmlspecialchars($user['firstName'] ?? ''); ?>">
                        </div>
                        <div class="input-group">
                            <label for="last-name">Last Name</label>
                            <input type="text" id="last-name" name="lastName" value="<?php echo htmlspecialchars($user['lastName'] ?? ''); ?>" disabled data-original-value="<?php echo htmlspecialchars($user['lastName'] ?? ''); ?>">
                        </div>
                        <div class="input-group">
                            <label for="email">Email Address</label>
                            <input type="email" id="email" name="email" value="<?php echo htmlspecialchars($user['email'] ?? ''); ?>" disabled data-original-value="<?php echo htmlspecialchars($user['email'] ?? ''); ?>">
                        </div>
                        <div class="input-group">
                            <label for="phone">Phone</label>
                            <input type="tel" id="phone" name="phoneNumber" value="<?php echo htmlspecialchars($user['phoneNumber'] ?? ''); ?>" disabled data-original-value="<?php echo htmlspecialchars($user['phoneNumber'] ?? ''); ?>">
                        </div>
                        <div class="input-group">
                            <label for="username">Username</label>
                            <input type="text" id="username" name="userName" value="<?php echo htmlspecialchars($user['userName'] ?? ''); ?>" disabled data-original-value="<?php echo htmlspecialchars($user['userName'] ?? ''); ?>">
                        </div>
                        <div class="input-group">
                            <label for="bio">Bio</label>
                            <input type="text" id="bio" name="bio" value="<?php echo htmlspecialchars($user['bio'] ?? ''); ?>" disabled data-original-value="<?php echo htmlspecialchars($user['bio'] ?? ''); ?>">
                        </div>
                    </div>
                </div>

                <div class="section shipping-address">
                    <div class="section-header">
                        <h3>Shipping Address</h3>
                        <button class="edit-shipping-address" type="button">
                            <p>Edit</p>
                            <i class='bx bxs-edit-alt'></i>
                        </button>
                    </div>
                    <div class="content">
                        <div class="input-group">
                            <label for="shipping-address-line1">Address Line 1</label>
                            <input type="text" id="shipping-address-line1" name="shippingAddressLine1" value="<?php echo htmlspecialchars($shippingAddress['shippingAddressLine1'] ?? ''); ?>" disabled data-original-value="<?php echo htmlspecialchars($shippingAddress['shippingAddressLine1'] ?? ''); ?>" required>
                        </div>
                        <div class="input-group">
                            <label for="shipping-address-line2">Address Line 2</label>
                            <input type="text" id="shipping-address-line2" name="shippingAddressLine2" value="<?php echo htmlspecialchars($shippingAddress['shippingAddressLine2'] ?? ''); ?>" disabled data-original-value="<?php echo htmlspecialchars($shippingAddress['shippingAddressLine2'] ?? ''); ?>">
                        </div>
                        <div class="input-group">
                            <label for="shipping-city">City</label>
                            <input type="text" id="shipping-city" name="shippingCity" value="<?php echo htmlspecialchars($shippingAddress['shippingCity'] ?? ''); ?>" disabled data-original-value="<?php echo htmlspecialchars($shippingAddress['shippingCity'] ?? ''); ?>" required>
                        </div>
                        <div class="input-group">
                            <label for="shipping-zip">ZIP Code</label>
                            <input type="text" id="shipping-zip" name="shippingZip" value="<?php echo htmlspecialchars($shippingAddress['shippingZip'] ?? ''); ?>" disabled data-original-value="<?php echo htmlspecialchars($shippingAddress['shippingZip'] ?? ''); ?>" required>
                        </div>
                        <div class="input-group">
                            <label for="shipping-country">Country</label>
                            <input type="text" id="shipping-country" name="shippingCountry" value="<?php echo htmlspecialchars($shippingAddress['shippingCountry'] ?? ''); ?>" disabled data-original-value="<?php echo htmlspecialchars($shippingAddress['shippingCountry'] ?? ''); ?>" required>
                        </div>
                    </div>
                </div>

                <div class="section billing-address">
                    <div class="section-header">
                        <h3>Billing Address</h3>
                        <button class="edit-billing-address" type="button">
                            <p>Edit</p>
                            <i class='bx bxs-edit-alt'></i>
                        </button>
                    </div>
                    <div class="content">
                        <div class="billing-checkbox">
                            <input type="checkbox" id="billing-same" name="billingSameAsShipping" <?php echo $billingSameAsShipping ? 'checked' : ''; ?> disabled data-original-checked="<?php echo $billingSameAsShipping ? 'true' : 'false'; ?>">
                            <label for="billing-same">Use the same as shipping address</label>
                        </div>
                        <div class="input-group">
                            <label for="billing-address-line1">Address Line 1</label>
                            <input type="text" id="billing-address-line1" name="billingAddressLine1" value="<?php echo htmlspecialchars($billingAddress['billingAddressLine1'] ?? ''); ?>" disabled data-original-value="<?php echo htmlspecialchars($billingAddress['billingAddressLine1'] ?? ''); ?>" <?php echo $billingSameAsShipping ? 'disabled' : 'required'; ?>>
                        </div>
                        <div class="input-group">
                            <label for="billing-address-line2">Address Line 2</label>
                            <input type="text" id="billing-address-line2" name="billingAddressLine2" value="<?php echo htmlspecialchars($billingAddress['billingAddressLine2'] ?? ''); ?>" disabled data-original-value="<?php echo htmlspecialchars($billingAddress['billingAddressLine2'] ?? ''); ?>">
                        </div>
                        <div class="input-group">
                            <label for="billing-city">City</label>
                            <input type="text" id="billing-city" name="billingCity" value="<?php echo htmlspecialchars($billingAddress['billingCity'] ?? ''); ?>" disabled data-original-value="<?php echo htmlspecialchars($billingAddress['billingCity'] ?? ''); ?>" <?php echo $billingSameAsShipping ? 'disabled' : 'required'; ?>>
                        </div>
                        <div class="input-group">
                            <label for="billing-zip">ZIP Code</label>
                            <input type="text" id="billing-zip" name="billingZip" value="<?php echo htmlspecialchars($billingAddress['billingZip'] ?? ''); ?>" disabled data-original-value="<?php echo htmlspecialchars($billingAddress['billingZip'] ?? ''); ?>" <?php echo $billingSameAsShipping ? 'disabled' : 'required'; ?>>
                        </div>
                        <div class="input-group">
                            <label for="billing-country">Country</label>
                            <input type="text" id="billing-country" name="billingCountry" value="<?php echo htmlspecialchars($billingAddress['billingCountry'] ?? ''); ?>" disabled data-original-value="<?php echo htmlspecialchars($billingAddress['billingCountry'] ?? ''); ?>" <?php echo $billingSameAsShipping ? 'disabled' : 'required'; ?>>
                        </div>
                    </div>
                </div>

                <div class="button-row">
                    <button type="submit" class="save-profile" style="display: none;">Save Changes</button>
                    <button type="button" class="close-profile" style="display: none;">Cancel</button>
                </div>
            </form>
        </div>
    </div>

    <div class="main payment-section" id="payment-section" style="display: none;">
        <div class="main-title">
            <h2>Payment Method</h2>
        </div>
        <div class="main-content">
            <div class="payment-methods">
                <?php foreach ($paymentMethods as $payment): ?>
                    <div class="payment-method" data-payment-id="<?php echo (int)$payment['paymentId']; ?>">
                        <div class="payment-info">
                            <div class="payment-info-img">
                                <img src="../../public/assets/icons/<?php echo strtolower(htmlspecialchars($payment['paymentMethod'])); ?>.png"
                                    alt="<?php echo htmlspecialchars($payment['paymentMethod']); ?>" class="card-type-img"
                                    onerror="this.src='../../public/assets/icons/card.png'">
                            </div>
                            <div class="payment-info-text">
                                <p class="card-type-name">
                                    <?php echo htmlspecialchars($payment['label'] ?: $payment['paymentMethod']); ?>
                                    <?php if ((int)$payment['isDefault'] === 1): ?>
                                        <span class="badge-default">Default</span>
                                    <?php endif; ?>
                                </p>
                                <input type="text" class="card-number" value="•••• •••• •••• <?php echo htmlspecialchars($payment['lastFourDigits']); ?> — Expires <?php echo htmlspecialchars($payment['expiryDate']); ?>" disabled>
                            </div>
                        </div>
                        <div class="actions">
                            <button class="set-default-payment <?php echo ((int)$payment['isDefault'] === 1 ? 'disabled' : ''); ?>" 
                                    data-payment-id="<?php echo (int)$payment['paymentId']; ?>" 
                                    <?php echo ((int)$payment['isDefault'] === 1 ? 'disabled' : ''); ?>>
                                <?php echo ((int)$payment['isDefault'] === 1 ? 'Default' : 'Set Default'); ?>
                            </button>
                            <button class="edit-payment-method" data-payment-id="<?php echo (int)$payment['paymentId']; ?>">Edit</button>
                            <button class="remove-payment-method" data-payment-id="<?php echo (int)$payment['paymentId']; ?>">Remove</button>
                        </div>
                    </div>
                <?php endforeach; ?>

                <?php if (empty($paymentMethods)): ?>
                    <div class="no-payment-methods"><p>No payment methods added yet.</p></div>
                <?php endif; ?>
            </div>
    
            <div class="add-payment-method">
                <button class="add-button" id="addPaymentMethodBtn">Add Payment Method</button>
            </div>
        </div>
        <!-- Payment Method Modal -->
        <div class="payment-method-modal" id="paymentModal" style="display:none;">
            <div class="modal-content">
                <h3 id="paymentModalTitle">Add Payment Method</h3>

                <!-- ADD MODE (tokenize in browser, send only token & meta to server) -->
                <form id="paymentMethodFormAdd" style="display:none;">
                    <div class="input-group">
                        <input type="text" id="cardLabel" name="label" placeholder="Card label (e.g., Personal, Work)">
                    </div>

                    <!-- If using Stripe/Paystack JS SDK: render their element/container here -->
                    <div class="input-group">
                        <input type="text" id="cardNumber" inputmode="numeric" autocomplete="cc-number" placeholder="Card Number" maxlength="19" required>
                    </div>
                    <div class="input-row">
                        <div class="input-group">
                        <input type="text" id="cardExpiry" inputmode="numeric" autocomplete="cc-exp" placeholder="Expiry (MM/YY)" required>
                        </div>
                        <div class="input-group">
                        <input type="text" id="cardCVV" inputmode="numeric" autocomplete="cc-csc" placeholder="CVV" maxlength="4" required>
                        </div>
                    </div>
                    <div class="modal-action">
                        <button type="submit" class="save-button" id="saveAddPayment">Save</button>
                        <button type="button" class="cancel-button">Cancel</button>
                    </div>
                </form>

                <!-- EDIT MODE -->
                <form id="paymentMethodFormEdit" style="display:none;">
                    <input type="hidden" id="paymentId" name="paymentId">
                    <div class="input-group">
                        <input type="text" id="editLabel" name="label" placeholder="Card label (optional)">
                    </div>
                    <div class="input-group">
                        <label class="checkbox">
                        <input type="checkbox" id="editSetDefault"> Set as default
                        </label>
                    </div>
                    <div class="modal-action">
                        <button type="submit" class="save-button" id="saveEditPayment">Save</button>
                        <button type="button" class="cancel-button">Cancel</button>
                    </div>
                </form>
            </div>
        </div>
    </div>

    <div class="main security-section" id="security-section" style="display: none;">
        <div class="main-title">
            <h2>Security</h2>
        </div>
        <div class="main-content">
            <div class="security-options">
                <div class="security-item">
                    <div>
                        <h3>Password</h3>
                        <p>Last updated: <span class="password-updated" id="passwordUpdated">Never</span></p>
                    </div>
                    <div class="actions">
                        <button class="change-password">Change</button>
                    </div>

                    <!-- Change Password Modal -->
                    <div class="change-password-modal form-modal" id="changePasswordModal" style="display: none;">
                        <div class="modal-content">
                            <h3>Change Password</h3>
                            <form id="changePasswordForm">
                                <div class="input-group">
                                    <input type="password" id="currentPassword" name="currentPassword" placeholder="Enter current password" required>
                                </div>
                                <div class="input-group">
                                    <input type="password" id="newPassword" name="newPassword" placeholder="Enter new password" required>
                                </div>
                                <div class="input-group">
                                    <input type="password" id="confirmPassword" name="confirmPassword" placeholder="Confirm new password" required>
                                </div>
                                <div class="modal-action">
                                    <button type="submit" class="save-password">Save</button>
                                    <button type="button" class="cancel-password">Cancel</button>
                                </div>
                            </form>
                        </div>
                    </div>
                </div>

                <div class="security-item">
                    <div>
                        <h3>Two-Factor Authentication</h3>
                        <p>Status: <span id="twofaStatus">Disabled</span></p>
                    </div>
                    <div class="actions">
                        <button class="manage-2fa">Manage</button>
                    </div>

                    <!-- Two-Factor Authentication Modal -->
                    <div class="two-factor-modal form-modal" id="twoFactorModal" style="display: none;">
                        <div class="modal-content">
                            <h3>Two-Factor Authentication</h3>
                            <p>Scan this QR code in Google Authenticator:</p>
                            <div id="qrContainer">
                                <img id="qrCode" src="" alt="QR Code">
                                <div class="input-group">
                                    <input type="text" id="otpCode" placeholder="Enter 6-digit code" maxlength="6" required>
                                </div>
                            </div>
                            <div class="modal-action">
                                <button type="submit" class="verify-2fa">Verify</button>
                                <button type="button" class="disable-2fa">Disable</button>
                                <button type="button" class="cancel-2fa">Cancel</button>
                            </div>
                        </div>
                    </div>
                </div>


                <div class="security-item">
                    <div>
                        <h3>Security Questions</h3>
                        <p><span class="SQnumbers" id="sqNumbers">0</span> questions set up</p>
                    </div>
                    <div class="actions">
                        <button class="update-security-questions">Update</button>
                    </div>

                    <!-- Security Questions Modal -->
                    <div class="update-security-questions-modal form-modal" id="updateSecurityQuestionsModal" style="display: none;">
                        <div class="modal-content">
                            <h3>Update Security Questions</h3>
                            <form id="securityQuestionsForm">
                                <div class="question-group">
                                    <label for="securityQuestion1">Security Question 1</label>
                                    <select id="securityQuestion1" name="securityQuestion1" required>
                                        <option value="" disabled selected>Select a question</option>
                                        <option value="What is your mother's maiden name?">What is your mother's maiden name?</option>
                                        <option value="What was the name of your first pet?">What was the name of your first pet?</option>
                                        <option value="What is your favorite book?">What is your favorite book?</option>
                                    </select>
                                    <div class="input-group">
                                        <input type="text" id="answer1" name="answer1" placeholder="Answer" required>
                                    </div>
                                </div>
                                <div class="question-group">
                                    <label for="securityQuestion2">Security Question 2</label>
                                    <select id="securityQuestion2" name="securityQuestion2" required>
                                        <option value="" disabled selected>Select a question</option>
                                        <option value="What was the name of your elementary school?">What was the name of your elementary school?</option>
                                        <option value="What is your favorite movie?">What is your favorite movie?</option>
                                        <option value="What is your dream job?">What is your dream job?</option>
                                    </select>
                                    <div class="input-group">
                                        <input type="text" id="answer2" name="answer2" placeholder="Answer" required>
                                    </div>
                                </div>
                                <div class="modal-action">
                                    <button type="submit" class="save-questions">Save</button>
                                    <button type="button" class="cancel-questions">Cancel</button>
                                </div>
                            </form>
                        </div>
                    </div>
                </div>
            </div>
        </div>
    </div>

    <div class="main notification-section" id="notification-section" style="display: none;">
        <div class="main-title">
            <h2>Notification</h2>
        </div>
        <div class="main-content">
            <div class="notification-options">
                <div class="notification-item">
                    <div class="notification-text">
                        <h3>Email Notifications</h3>
                        <p>Receive updates via email.</p>
                    </div>
                    <label class="toggle-switch">
                        <input type="checkbox" id="emailNotifications">
                        <span class="slider"></span>
                    </label>
                </div>
                <div class="notification-item">
                    <div>
                        <h3>Push Notifications</h3>
                        <p>Get real-time updates on your device.</p>
                    </div>
                    <label class="toggle-switch">
                        <input type="checkbox" id="pushNotifications">
                        <span class="slider"></span>
                    </label>
                </div>
                <div class="notification-item">
                    <div>
                        <h3>SMS Notifications</h3>
                        <p>Receive updates via SMS.</p>
                    </div>
                    <label class="toggle-switch">
                        <input type="checkbox" id="smsNotifications">
                        <span class="slider"></span>
                    </label>
                </div>
                <div class="notification-item">
                    <div>
                        <h3>Promotional Notifications</h3>
                        <p>Receive promotional offers and updates.</p>
                    </div>
                    <label class="toggle-switch">
                        <input type="checkbox" id="promoNotifications">
                        <span class="slider"></span>
                    </label>
                </div>  
            </div>  
        </div>
    </div>

    <div class="main delete-account-section" id="delete-account-section" style="display: none;">
        <div class="main-title">
            <h2>Delete Account</h2>
        </div>
        <div class="main-content">
            <div class="delete-account-options">
                <div class="delete-account-item">
                    <div class="delete-account-text">
                        <h3>Delete Your Account</h3>
                        <p>Permanently delete your account and all associated data. This action cannot be undone.</p>
                    </div>
                    <div class="actions">
                        <button class="delete-account-btn">Delete Account</button>
                    </div>
                </div>
            </div>
        </div>

        <!-- Delete Account Confirmation Modal -->
        <div class="delete-account-modal form-modal" id="deleteAccountModal" style="display: none;">
            <div class="modal-content">
                <h3>Confirm Account Deletion</h3>
                <p>Are you sure you want to delete your account? This action is permanent and cannot be undone.</p>
                <form id="deleteAccountForm">
                    <div class="input-group">
                        <input type="password" id="deletePassword" name="deletePassword" placeholder="Enter your password" required>
                    </div>
                    <div class="modal-action">
                        <button type="submit" class="confirm-delete">Confirm Delete</button>
                        <button type="button" class="cancel-delete">Cancel</button>
                    </div>
                </form>
            </div>
        </div>
    </div>
</div>
<!-- Footer -->
<?php require __DIR__ . '../../components/footer.php'; ?>
</body>
</html>