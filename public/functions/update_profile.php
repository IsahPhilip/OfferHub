<?php
session_start();
require __DIR__ . '/../../config/config.php';

header('Content-Type: application/json; charset=utf-8');

if ($_SERVER['REQUEST_METHOD'] !== 'POST' || !isset($_SESSION['user_id'])) {
    http_response_code(401);
    echo json_encode(["status" => "error", "message" => "Unauthorized access"]);
    error_log("update_profile.php: Unauthorized access, user_id not set");
    exit;
}

$userId = (int)$_SESSION['user_id'];

// Define field configurations
$fieldConfigs = [
    'userName' => ['required' => true, 'max' => 50, 'sanitize' => FILTER_SANITIZE_STRING],
    'firstName' => ['required' => true, 'max' => 50, 'sanitize' => FILTER_SANITIZE_STRING],
    'lastName' => ['required' => true, 'max' => 50, 'sanitize' => FILTER_SANITIZE_STRING],
    'email' => ['required' => true, 'max' => 100, 'sanitize' => FILTER_SANITIZE_EMAIL, 'validate' => FILTER_VALIDATE_EMAIL],
    'phoneNumber' => ['required' => true, 'max' => 15, 'sanitize' => FILTER_SANITIZE_STRING],
    'bio' => ['required' => true, 'max' => 50, 'sanitize' => FILTER_SANITIZE_STRING],
    'shippingAddressLine1' => ['required' => true, 'max' => 255, 'sanitize' => FILTER_SANITIZE_STRING],
    'shippingAddressLine2' => ['required' => false, 'max' => 255, 'sanitize' => FILTER_SANITIZE_STRING],
    'shippingCity' => ['required' => true, 'max' => 100, 'sanitize' => FILTER_SANITIZE_STRING],
    'shippingZip' => ['required' => true, 'max' => 20, 'sanitize' => FILTER_SANITIZE_STRING],
    'shippingCountry' => ['required' => true, 'max' => 100, 'sanitize' => FILTER_SANITIZE_STRING],
    'billingAddressLine1' => ['required' => false, 'max' => 255, 'sanitize' => FILTER_SANITIZE_STRING],
    'billingAddressLine2' => ['required' => false, 'max' => 255, 'sanitize' => FILTER_SANITIZE_STRING],
    'billingCity' => ['required' => false, 'max' => 100, 'sanitize' => FILTER_SANITIZE_STRING],
    'billingZip' => ['required' => false, 'max' => 20, 'sanitize' => FILTER_SANITIZE_STRING],
    'billingCountry' => ['required' => false, 'max' => 100, 'sanitize' => FILTER_SANITIZE_STRING],
];

$billingSameAsShipping = isset($_POST['billingSameAsShipping']) && $_POST['billingSameAsShipping'] === 'on';
if ($billingSameAsShipping) {
    $fieldConfigs['billingAddressLine1']['required'] = false;
    $fieldConfigs['billingCity']['required'] = false;
    $fieldConfigs['billingZip']['required'] = false;
    $fieldConfigs['billingCountry']['required'] = false;
} else {
    $fieldConfigs['billingAddressLine1']['required'] = true;
    $fieldConfigs['billingCity']['required'] = true;
    $fieldConfigs['billingZip']['required'] = true;
    $fieldConfigs['billingCountry']['required'] = true;
}

// Sanitize and validate inputs
$data = [];
$errors = [];
foreach ($fieldConfigs as $field => $config) {
    $value = trim(filter_input(INPUT_POST, $field, $config['sanitize']) ?? '');
    if ($config['required'] && empty($value)) {
        $errors[] = "$field is required.";
    } elseif ($config['max'] && strlen($value) > $config['max']) {
        $errors[] = "$field exceeds maximum length of {$config['max']} characters.";
    } elseif (isset($config['validate']) && !empty($value) && !filter_var($value, $config['validate'])) {
        $errors[] = "Invalid $field format.";
    }
    $data[$field] = $value;
}

// Validate email uniqueness
if (!empty($data['email'])) {
    $stmt = $conn->prepare("SELECT userId FROM users WHERE email = ? AND userId != ?");
    if (!$stmt) {
        http_response_code(500);
        echo json_encode(["status" => "error", "message" => "Database error: Failed to check email"]);
        error_log("update_profile.php: Failed to prepare email check for userId: $userId, Error: " . $conn->error);
        exit;
    }
    $stmt->bind_param("si", $data['email'], $userId);
    $stmt->execute();
    if ($stmt->get_result()->num_rows > 0) {
        $errors[] = "Email is already in use.";
    }
    $stmt->close();
}

if (!empty($errors)) {
    http_response_code(400);
    echo json_encode(["status" => "error", "message" => implode(" ", $errors)]);
    error_log("update_profile.php: Validation errors for userId: $userId - " . implode(", ", $errors));
    exit;
}

// Begin transaction
$conn->begin_transaction();

try {
    // Update users table
    $userFields = ['userName', 'firstName', 'lastName', 'email', 'phoneNumber', 'bio'];
    $userUpdates = array_filter($data, fn($key) => in_array($key, $userFields), ARRAY_FILTER_USE_KEY);
    if (!empty($userUpdates)) {
        $placeholders = implode(', ', array_map(fn($col) => "$col = ?", array_keys($userUpdates)));
        $types = str_repeat('s', count($userUpdates)) . 'i';
        $values = array_values($userUpdates);
        $values[] = $userId;

        $stmt = $conn->prepare("UPDATE users SET $placeholders, lastActive = NOW() WHERE userId = ?");
        if (!$stmt) {
            throw new Exception("Failed to prepare user update: " . $conn->error);
        }
        $stmt->bind_param($types, ...$values);
        $stmt->execute();
        $stmt->close();
    }

    $shippingExists = false;
    $stmt = $conn->prepare("SELECT 1 FROM shipping_addresses WHERE userId = ? LIMIT 1");
    if (!$stmt) {
        throw new Exception("Prepare failed (check shipping existence): " . $conn->error);
    }
    $stmt->bind_param("i", $userId);
    $stmt->execute();
    $stmt->store_result();
    $shippingExists = $stmt->num_rows > 0;
    $stmt->close();

    $billingExists = false;
    $stmt = $conn->prepare("SELECT 1 FROM billing_addresses WHERE userId = ? LIMIT 1");
    if (!$stmt) {
        throw new Exception("Prepare failed (check billing existence): " . $conn->error);
    }
    $stmt->bind_param("i", $userId);
    $stmt->execute();
    $stmt->store_result();
    $billingExists = $stmt->num_rows > 0;
    $stmt->close();

    // Update or insert shipping address
    $shippingFields = ['shippingAddressLine1', 'shippingAddressLine2', 'shippingCity', 'shippingZip', 'shippingCountry'];
    // Update or insert shipping address
    $shippingUpdates = array_filter(
        $data,fn($k) => in_array($k, $shippingFields, true),ARRAY_FILTER_USE_KEY
    );
    if (!empty($shippingUpdates)) {
        $columns = array_keys($shippingUpdates);     // e.g. shippingAddressLine1, shippingCity, ...
        $values  = array_values($shippingUpdates);   // their values

        if ($shippingExists) {
            // UPDATE shipping_addresses
            $setClause = implode(', ', array_map(fn($col) => "$col = ?", $columns));
            $types = str_repeat('s', count($values)) . 'i';
            $values[] = $userId;

            $stmt = $conn->prepare("UPDATE shipping_addresses SET $setClause WHERE userId = ?");
        } else {
            // INSERT shipping_addresses
            $colList = implode(', ', $columns);
            $placeholders = rtrim(str_repeat('?, ', count($columns) + 1), ', ');
            $types = 'i' . str_repeat('s', count($values));
            array_unshift($values, $userId);

            $stmt = $conn->prepare("INSERT INTO shipping_addresses (userId, $colList) VALUES ($placeholders)");
        }

        if (!$stmt) {
            throw new Exception("Prepare failed (shipping): " . $conn->error);
        }
        $stmt->bind_param($types, ...$values);
        $stmt->execute();
        $stmt->close();
    }

    // Update or insert billing address
    $billingFields = ['billingAddressLine1','billingAddressLine2','billingCity','billingZip','billingCountry'];

    if ($billingSameAsShipping) {
        // Map shipping* -> billing* keys
        $map = [
            'shippingAddressLine1' => 'billingAddressLine1',
            'shippingAddressLine2' => 'billingAddressLine2',
            'shippingCity'         => 'billingCity',
            'shippingZip'          => 'billingZip',
            'shippingCountry'      => 'billingCountry',
        ];
        $billingUpdates = [];
        foreach ($map as $src => $dst) {
            if (array_key_exists($src, $data)) {
                $billingUpdates[$dst] = $data[$src];
            }
        }
    } else {
        $billingUpdates = array_filter(
            $data,fn($k) => in_array($k, $billingFields, true),ARRAY_FILTER_USE_KEY
        );
    }

    if (!empty($billingUpdates)) {
        $columns = array_keys($billingUpdates);
        $values  = array_values($billingUpdates);

        if ($billingExists) {
            // UPDATE billing_addresses 
            $setClause = implode(', ', array_map(fn($col) => "$col = ?", $columns));
            $types = str_repeat('s', count($values)) . 'i';
            $values[] = $userId;

            $stmt = $conn->prepare("UPDATE billing_addresses SET $setClause WHERE userId = ?");
        } else {
            // INSERT billing_addresses
            $colList = implode(', ', $columns);
            $placeholders = rtrim(str_repeat('?, ', count($columns) + 1), ', ');
            $types = 'i' . str_repeat('s', count($values));
            array_unshift($values, $userId);

            $stmt = $conn->prepare("INSERT INTO billing_addresses (userId, $colList) VALUES ($placeholders)");
        }

        if (!$stmt) {
            throw new Exception("Prepare failed (billing): " . $conn->error);
        }
        $stmt->bind_param($types, ...$values);
        $stmt->execute();
        $stmt->close();
    }

    // Commit transaction
    $conn->commit();
    echo json_encode(["status" => "success", "message" => "Profile updated successfully"]);
    error_log("update_profile.php: Profile updated successfully for userId: $userId");

} catch (Exception $e) {
    http_response_code(500);
    header('Content-Type: application/json');
    echo json_encode([
        'status' => 'error',
        'message' => $e->getMessage(),
        'trace' => $e->getTraceAsString()
    ]);
    exit;
} finally {
    $conn->close();
}

exit;
?>