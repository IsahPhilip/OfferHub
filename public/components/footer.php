<footer class="footer">
    <div class="footer-container">
        <!-- Subscribe -->
        <div class="footer-subscribe">
        <h2>Never Miss an Offer!</h2>
        <p>Enter your email below and be the first to discover exclusive deals, special promotions, and the latest product updates.</p>
        <div class="subscribe-form">
            <i class="bx bx-envelope"></i>
            <input type="email" placeholder="Enter your email">
            <button>Subscribe</button>
        </div>
        <div class="customer-support">
            <h3>Customer Support</h3>
            <p>Need help? Our team is here to assist you!</p>
            <p>Email: <a href="mailto:support@offerhub.com">support@offerhub.com</a></p>
            <p>Phone: <a href="tel:+1234567890">+123-456-7890</a></p>
            <p>FAQs: Find answers to common questions <a href="#">[Click here]</a></p>
        </div>
        </div>

        <!-- Quick Links -->
        <div class="footer-links">
            <h3>Quick Links</h3>
            <ul>
                <li><a href="../../index.php">Home</a></li>
                <li><a href="<?php isset($_SESSION['user_id']) ? '../../public/pages/profile.php' : '../../public/login.php' ?>">Profile/login</a></li>
                <li><a href="../../public/pages/shop.php?filter=featured">Featured Stores</a></li>
                <li><a href="../../public/pages/shop.php">All Categories</a></li>
                <li><a href="../../public/pages/cart.php">Shopping cart</a></li>
                <li><a href="../../public/pages/bookmark.php">My Bookmarks</a></li>
                <li><a href="../../public/pages/ticket.php">Support Ticket</a></li>
                <li><a href="../../public/pages/privacyPolicy.php">Privacy Policy</a></li>
                <li><a href="../../public/pages/termsAndCondition.php">Terms & Conditions</a></li>
            </ul>
        </div>

        <!-- Social and Payments -->
        <div class="footer-social">
        <h3>Social Media</h3>
        <div class="social-icons">
            <ul>
                <li>
                    <a href="#">
                        <i class="bx bxl-whatsapp"></i>
                    </a>
                </li>
                <li>
                    <a href="#">
                        <i class="bx bxl-facebook"></i>
                    </a>
                </li>
                <li>
                    <a href="#">
                        <i class="bx bxl-instagram"></i>
                    </a>
                </li>
                <li>
                    <a href="#">
                        <i class="bx bxl-twitter"></i>
                    </a>
                </li>
            </ul>
        </div>
        <h3>Accept Payment</h3>
        <div class="payment-icons">
            <img src="../../public/assets/icons/visa.png">
            <img src="../../public/assets/icons/paypal.png">
            <img src="../../public/assets/icons/master.png">
        </div>
        </div>
    </div>

    <div class="footer-bottom">
        <p>Copyright © 2024 OfferHub. All Rights Reserved.</p>
    </div>
</footer>