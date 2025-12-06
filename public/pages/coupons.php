<?php
session_start();
require __DIR__ . '/../../config/config.php';

// Ensure user is logged in
$user_id = $_SESSION['user_id'] ?? null;
if (!$user_id) {
    header('Location: /public/pages/login.php?redirect=coupons');
    exit;
}

// Fetch all coupons
$coupons = [];
$coupon_query = "
    SELECT c.couponId, c.code, c.discount, c.discount_percentage, c.expiry_date, c.imageURL, c.link, b.name AS brandName
    FROM user_coupons uc
    JOIN coupons c ON uc.couponId = c.couponId
    JOIN brands b ON c.brandId = b.brandId
    WHERE uc.userId = ? AND c.is_active = 1 AND c.expiry_date > NOW()
    ORDER BY uc.saved_at DESC
";
$stmt = mysqli_prepare($conn, $coupon_query);
mysqli_stmt_bind_param($stmt, "i", $user_id);
mysqli_stmt_execute($stmt);
$result = mysqli_stmt_get_result($stmt);
while ($row = mysqli_fetch_assoc($result)) {
    $coupons[] = $row;
}
mysqli_stmt_close($stmt);
?>

<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>My Coupons - OfferHub</title>
    <link rel="stylesheet" href="../../public/assets/css/style.css">
</head>
<body>
    <?php require __DIR__ . '../../components/header.php'; ?>
    <?php require __DIR__ . '/../../functions/alert.php'; ?>

    <div class="container">
        <h2>My Coupons</h2>
        <div class="coupons-container">
            <?php if (empty($coupons)): ?>
                <p>No coupons available.</p>
            <?php else: ?>
                <?php foreach ($coupons as $coupon): ?>
                    <a href="<?php echo htmlspecialchars($coupon['link']); ?>">
                        <div class="coupon-card">
                            <div class="coupon-text">
                                <p class="discount">
                                    <?php
                                    if ($coupon['discount_percentage'] > 0) {
                                        echo htmlspecialchars($coupon['discount_percentage'] . '% Off');
                                    } else {
                                        echo htmlspecialchars($coupon['discount']);
                                    }
                                    ?>
                                </p>
                                <p class="store"><span>at</span> <?php echo htmlspecialchars($coupon['brandName']); ?></p>
                                <p class="code">Code: <?php echo htmlspecialchars($coupon['code']); ?></p>
                                <p class="expiry">
                                    <?php
                                    $expiry = new DateTime($coupon['expiry_date']);
                                    echo 'Expires: ' . $expiry->format('F j, Y');
                                    ?>
                                </p>
                            </div>
                            <div class="coupon-img">
                                <img src="<?php echo htmlspecialchars($coupon['imageURL'] ? '../../' . $coupon['imageURL'] : '../../public/assets/images/default-coupon.jpg'); ?>" alt="<?php echo htmlspecialchars($coupon['brandName']); ?> Coupon">
                            </div>
                        </div>
                    </a>
                <?php endforeach; ?>
            <?php endif; ?>
        </div>
    </div>

    <?php require __DIR__ . '../../components/footer.php'; ?>
</body>
</html>