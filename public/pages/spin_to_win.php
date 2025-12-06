<?php
session_start();
require __DIR__ . '/../../config/config.php';

// Ensure user is logged in
$user_id = $_SESSION['user_id'] ?? null;
if (!$user_id) {
    header('Location: /public/pages/login.php?redirect=spin_to_win');
    exit;
}

// Check if user can spin (e.g., once per day)
$can_spin = true;
$last_spin_query = "
    SELECT saved_at FROM user_coupons
    WHERE userId = ? AND saved_at >= DATE_SUB(NOW(), INTERVAL 1 DAY)
    LIMIT 1
";
$last_spin_stmt = mysqli_prepare($conn, $last_spin_query);
mysqli_stmt_bind_param($last_spin_stmt, "i", $user_id);
mysqli_stmt_execute($last_spin_stmt);
$last_spin_result = mysqli_stmt_get_result($last_spin_stmt);
if (mysqli_num_rows($last_spin_result) > 0) {
    $can_spin = false;
}
mysqli_stmt_close($last_spin_stmt);

// Handle spin
$result_message = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['spin']) && $can_spin) {
    // Fetch available coupons for spin-to-win
    $available_coupons = [
        [
            'code' => 'SPIN5',
            'discount' => '5% Off',
            'brandId' => 5, // OfferHub brand
            'imageURL' => '/public/assets/images/spin5.jpg',
            'link' => '/public/pages/shop.php?store=offerhub',
            'discount_percentage' => 5.00,
            'min_order_value' => 1000.00,
            'expiry_date' => '2025-12-31 23:59:59'
        ],
        [
            'code' => 'SPIN10',
            'discount' => '10% Off',
            'brandId' => 5,
            'imageURL' => '/public/assets/images/spin10.jpg',
            'link' => '/public/pages/shop.php?store=offerhub',
            'discount_percentage' => 10.00,
            'min_order_value' => 5000.00,
            'expiry_date' => '2025-12-31 23:59:59'
        ],
        [
            'code' => 'SPIN20',
            'discount' => '20% Off',
            'brandId' => 5,
            'imageURL' => '/public/assets/images/spin20.jpg',
            'link' => '/public/pages/shop.php?store=offerhub',
            'discount_percentage' => 20.00,
            'min_order_value' => 10000.00,
            'expiry_date' => '2025-12-31 23:59:59'
        ],
    ];

    // Randomly select a coupon
    $selected_coupon = $available_coupons[array_rand($available_coupons)];

    // Check if coupon exists, create if not
    $coupon_query = "SELECT couponId FROM coupons WHERE code = ?";
    $coupon_stmt = mysqli_prepare($conn, $coupon_query);
    mysqli_stmt_bind_param($coupon_stmt, "s", $selected_coupon['code']);
    mysqli_stmt_execute($coupon_stmt);
    $coupon_result = mysqli_stmt_get_result($coupon_stmt);
    if (mysqli_num_rows($coupon_result) === 0) {
        $insert_coupon_query = "
            INSERT INTO coupons (code, discount, brandId, imageURL, link, discount_percentage, min_order_value, expiry_date, is_active, createdAt)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, 1, NOW())
        ";
        $insert_coupon_stmt = mysqli_prepare($conn, $insert_coupon_query);
        mysqli_stmt_bind_param(
            $insert_coupon_stmt,
            "ssissdds",
            $selected_coupon['code'],
            $selected_coupon['discount'],
            $selected_coupon['brandId'],
            $selected_coupon['imageURL'],
            $selected_coupon['link'],
            $selected_coupon['discount_percentage'],
            $selected_coupon['min_order_value'],
            $selected_coupon['expiry_date']
        );
        mysqli_stmt_execute($insert_coupon_stmt);
        $coupon_id = mysqli_insert_id($conn);
        mysqli_stmt_close($insert_coupon_stmt);
    } else {
        $coupon = mysqli_fetch_assoc($coupon_result);
        $coupon_id = $coupon['couponId'];
    }
    mysqli_stmt_close($coupon_stmt);

    // Assign coupon to user
    $assign_query = "INSERT INTO user_coupons (userId, couponId) VALUES (?, ?)";
    $assign_stmt = mysqli_prepare($conn, $assign_query);
    mysqli_stmt_bind_param($assign_stmt, "ii", $user_id, $coupon_id);
    if (mysqli_stmt_execute($assign_stmt)) {
        // Fetch brand name for display
        $brand_query = "SELECT name FROM brands WHERE brandId = ?";
        $brand_stmt = mysqli_prepare($conn, $brand_query);
        mysqli_stmt_bind_param($brand_stmt, "i", $selected_coupon['brandId']);
        mysqli_stmt_execute($brand_stmt);
        $brand_result = mysqli_stmt_get_result($brand_stmt);
        $brand = mysqli_fetch_assoc($brand_result);
        $brand_name = $brand['name'] ?? 'OfferHub';
        mysqli_stmt_close($brand_stmt);

        $result_message = "Congratulations! You won a {$selected_coupon['discount']} coupon ({$selected_coupon['code']}) for {$brand_name}!";
    } else {
        $result_message = "Failed to assign coupon. Please try again.";
    }
    mysqli_stmt_close($assign_stmt);
}
?>

<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Spin to Win - OfferHub</title>
    <link rel="stylesheet" href="/public/assets/css/style.css">
    <style>
        .wheel-container { text-align: center; margin: 20px; }
        #wheel { width: 300px; height: 300px; border-radius: 50%; position: relative; overflow: hidden; }
        .wheel-segment { position: absolute; width: 100%; height: 100%; clip-path: polygon(50% 50%, 50% 0%, 100% 0%); transform-origin: 50% 50%; }
        .wheel-segment:nth-child(1) { background: #ff6b6b; transform: rotate(0deg); }
        .wheel-segment:nth-child(2) { background: #4ecdc4; transform: rotate(120deg); }
        .wheel-segment:nth-child(3) { background: #45b7d1; transform: rotate(240deg); }
        .wheel-text { position: absolute; top: 10%; left: 60%; transform: translate(-50%, -50%) rotate(30deg); color: white; font-weight: bold; }
        .spin-btn { margin-top: 20px; padding: 10px 20px; background: #007bff; color: white; border: none; border-radius: 5px; cursor: pointer; }
        .spin-btn:disabled { background: #ccc; cursor: not-allowed; }
        .result-message { margin-top: 20px; font-size: 1.2em; }
    </style>
</head>
<body>
    <?php require __DIR__ . '/../../components/header.php'; ?>

    <div class="container">
        <h2>Spin to Win a Coupon!</h2>
        <div class="wheel-container">
            <div id="wheel">
                <div class="wheel-segment"><span class="wheel-text">5% Off</span></div>
                <div class="wheel-segment"><span class="wheel-text">10% Off</span></div>
                <div class="wheel-segment"><span class="wheel-text">20% Off</span></div>
            </div>
            <button id="spin-btn" class="spin-btn" <?php echo $can_spin ? '' : 'disabled'; ?>>Spin</button>
            <?php if ($result_message): ?>
                <p class="result-message"><?php echo htmlspecialchars($result_message); ?></p>
            <?php endif; ?>
            <?php if (!$can_spin && !$result_message): ?>
                <p class="result-message">You can spin again tomorrow!</p>
            <?php endif; ?>
        </div>
    </div>

    <?php require __DIR__ . '/../../components/footer.php'; ?>

    <script>
        document.getElementById('spin-btn').addEventListener('click', function() {
            if (this.disabled) return;
            const wheel = document.getElementById('wheel');
            const randomDegree = Math.floor(Math.random() * 360) + 720; // Spin 2+ times
            wheel.style.transition = 'transform 3s ease-out';
            wheel.style.transform = `rotate(${randomDegree}deg)`;

            setTimeout(() => {
                // Submit form to assign coupon
                const form = document.createElement('form');
                form.method = 'POST';
                form.action = '';
                const input = document.createElement('input');
                input.type = 'hidden';
                input.name = 'spin';
                input.value = '1';
                form.appendChild(input);
                document.body.appendChild(form);
                form.submit();
            }, 3000);
        });
    </script>
</body>
</html>