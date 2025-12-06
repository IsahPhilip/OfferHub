<?php
if (!isset($_SESSION)) {
    session_start();
}
require_once __DIR__ . '/../middleware/auth.php';

// Get the current page from the including file
$currentPage = isset($currentPage) ? $currentPage : basename($_SERVER['PHP_SELF']);
?>

<aside class="sidebar">
    <div class="logo">
        <img src="../../admin/assets/icons/OfferHub-Logo.png" alt="OfferHub Logo">
    </div>
    <nav>
        <ul>
            <li><a href="dashboard.php" <?php echo ($currentPage === 'dashboard.php') ? 'class="active-nav"' : ''; ?>><i class='bx bx-grid-alt'></i>Dashboard</a></li>
            <?php if (isSuperAdmin() || hasPermission('view_orders')): ?>
                <li><a href="orders.php" <?php echo ($currentPage === 'orders.php') ? 'class="active-nav"' : ''; ?>><i class='bx bx-cart'></i>Orders</a></li>
            <?php endif; ?>
            <?php if (isSuperAdmin() || hasPermission('manage_products')): ?>
                <li class="dropdown">
                    <a href="products.php" class="dropdown-toggle" <?php echo ($currentPage === 'products.php') ? 'class="active-nav"' : ''; ?>>
                        <i class='bx bx-box'></i>Products
                        <i class='bx bx-chevron-down'></i>
                    </a>
                    <ul class="dropdown-menu" style="display: none;">
                        <li><a href="products.php" <?php echo ($currentPage === 'products.php') ? 'class="active-nav"' : ''; ?>>All Products</a></li>
                        <li><a href="add_product.php" <?php echo ($currentPage === 'products.php') ? 'class="active-nav"' : ''; ?>>Add Product</a></li>
                    </ul>
                </li>
            <?php endif; ?>
            <?php if (isSuperAdmin() || hasPermission('manage_users')): ?>
                <li class="dropdown">
                    <a href="customers.php" class="dropdown-toggle" <?php echo ($currentPage === 'customers.php') ? 'class="active-nav"' : ''; ?>>
                        <i class='bx bx-group'></i>Customers
                        <i class='bx bx-chevron-down'></i>
                    </a>
                    <ul class="dropdown-menu" style="display: none;">
                        <li><a href="customers.php" <?php echo ($currentPage === 'customers.php') ? 'class="active-nav"' : ''; ?>>All Customers</a></li>
                        <li><a href="add_customer.php" <?php echo ($currentPage === 'customers.php') ? 'class="active-nav"' : ''; ?>>Add Customer</a></li>
                    </ul>
                </li>
            <?php endif; ?>
            <?php if (isSuperAdmin() || hasPermission('manage_categories')): ?>
                <li class="dropdown">
                    <a href="categories.php" class="dropdown-toggle" <?php echo ($currentPage === 'categories.php') ? 'class="active-nav"' : ''; ?>>
                        <i class='bx bx-category'></i>Categories
                        <i class='bx bx-chevron-down'></i>
                    </a>
                    <ul class="dropdown-menu" style="display: none;">
                        <li><a href="categories.php" <?php echo ($currentPage === 'categories.php') ? 'class="active-nav"' : ''; ?>>All Categories</a></li>
                        <li><a href="add_category.php" <?php echo ($currentPage === 'catgories.php') ? 'class="active-nav"' : ''; ?>>Add Category</a></li>
                    </ul>
                </li>
            <?php endif; ?>
            <?php if (isSuperAdmin() || hasPermission('manage_brands')): ?>
                <li class="dropdown">
                    <a href="brands.php" class="dropdown-toggle" <?php echo ($currentPage === 'brands.php') ? 'class="active-nav"' : ''; ?>>
                        <i class='bx bx-store'></i>Brands
                        <i class='bx bx-chevron-down'></i>
                    </a>
                    <ul class="dropdown-menu" style="display: none;">
                        <li><a href="brands.php" <?php echo ($currentPage === 'brands.php') ? 'class="active-nav"' : ''; ?>>All Brands</a></li>
                        <li><a href="add_brand.php" <?php echo ($currentPage === 'brands.php') ? 'class="active-nav"' : ''; ?>>Add Brand</a></li>
                    </ul>
                </li>
            <?php endif; ?>
            <?php if (isSuperAdmin() || hasPermission('view_reports')): ?>
                <li class="dropdown">
                    <a href="report.php?section=traffic_breakdown" class="dropdown-toggle" <?php echo ($currentPage === 'reports.php') ? 'class="active-nav"' : ''; ?>>
                        <i class='bx bx-bar-chart-alt-2'></i>Reports
                        <i class='bx bx-chevron-down'></i>
                    </a>
                    <ul class="dropdown-menu" style="display: none;">
                        <li><a href="reports.php?section=traffic_breakdown" <?php echo (isset($section) && $section === 'traffic_breakdown') ? 'class="active"' : ''; ?>>Traffic Breakdown</a></li>
                        <li><a href="reports.php?section=active_users" <?php echo (isset($section) && $section === 'active_users') ? 'class="active"' : ''; ?>>Active Users</a></li>
                        <li><a href="reports.php?section=traffic_sources" <?php echo (isset($section) && $section === 'traffic_sources') ? 'class="active"' : ''; ?>>Traffic Sources</a></li>
                        <li><a href="reports.php?section=monthly_target" <?php echo (isset($section) && $section === 'monthly_target') ? 'class="active"' : ''; ?>>Monthly Targets</a></li>
                        <li><a href="reports.php?section=activities" <?php echo (isset($section) && $section === 'activities') ? 'class="active"' : ''; ?>>Recent Activities</a></li>
                    </ul>
                </li>
            <?php endif; ?>
            <?php if (isSuperAdmin() || hasPermission('manage_coupons')): ?>
                <li><a href="coupons.php" <?php echo ($currentPage === 'coupons.php') ? 'class="active-nav"' : ''; ?>><i class='bx bx-gift'></i>Coupons</a></li>
            <?php endif; ?>
            <?php if (isSuperAdmin() || hasPermission('manage_users')): ?>
                <li class="dropdown">
                    <a href="admins.php" class="dropdown-toggle" <?php echo ($currentPage === 'admins.php') ? 'class="active-nav"' : ''; ?>>
                        <i class='bx bx-user'></i>Admins
                        <i class='bx bx-chevron-down'></i>
                    </a>
                    <ul class="dropdown-menu" style="display: none;">
                        <li><a href="admins.php" <?php echo ($currentPage === 'admins.php') ? 'class="active-nav"' : ''; ?>>All Admins</a></li>
                        <li><a href="add_admin.php <?php echo ($currentPage === 'admins.php') ? 'class="active-nav"' : ''; ?>">Add New Admin</a></li>
                    </ul>
                </li>
            <?php endif; ?>
            <br><br>
            <?php if (isSuperAdmin() || hasPermission('manage_integrations')): ?>
                <li><a href="integrations.php" <?php echo ($currentPage === 'integrations.php') ? 'class="active-nav"' : ''; ?>><i class='bx bx-link'></i>Integrations</a></li>
            <?php endif; ?>
            <?php if (isSuperAdmin() || hasPermission('manage_tickets')): ?>
                <li><a href="ticket.php" <?php echo ($currentPage === 'ticket.php') ? 'class="active-nav"' : ''; ?>><i class='bx bx-support'></i>Ticket</a></li>
            <?php endif; ?>
            <?php if (isSuperAdmin() || hasPermission('manage_site_settings')): ?>
                <li><a href="settings.php" <?php echo ($currentPage === 'settings.php') ? 'class="active-nav"' : ''; ?>><i class='bx bx-cog'></i>Settings</a></li>
            <?php endif; ?>
        </ul>
    </nav>
    <div class="version-info">
        <h4>Version 4.5 is Ready</h4>
        <p><i class='bx bx-check'></i> User friendly UI</p>
        <p><i class='bx bx-check'></i> Advance Personification</p>
        <p><i class='bx bx-check'></i> Advance Security</p>
        <button>Upgrade Now</button>
    </div>
</aside>
?>

<script>
document.addEventListener('DOMContentLoaded', function() {
    document.querySelectorAll('.dropdown > a.dropdown-toggle').forEach(function(toggle) {
        toggle.addEventListener('click', function(e) {
            e.preventDefault();
            var dropdownMenu = this.nextElementSibling;
            if (dropdownMenu && dropdownMenu.classList.contains('dropdown-menu')) {
                var isVisible = dropdownMenu.style.display === 'block';
                // Hide all dropdown menus
                document.querySelectorAll('.dropdown-menu').forEach(function(menu) {
                    menu.style.display = 'none';
                });
                // Toggle the clicked dropdown menu
                dropdownMenu.style.display = isVisible ? 'none' : 'block';
            }
        });
    });
});
</script>