document.addEventListener('DOMContentLoaded', function() {
    // Carousel navigation
    const leftBtn = document.getElementById('left-btn');
    const rightBtn = document.getElementById('right-btn');
    const carousel = document.getElementById('category-carousel');

    if (leftBtn && rightBtn && carousel) {
        leftBtn.addEventListener('click', function() {
            carousel.scrollBy({
                left: -100,
                behavior: 'smooth'
            });
        });

        rightBtn.addEventListener('click', function() {
            carousel.scrollBy({
                left: 100,
                behavior: 'smooth'
            });
        });
    }

    // Hero slider
    const slides = document.querySelectorAll('.hero-slide');
    const dots = document.querySelectorAll('.hero-dot');
    let currentIndex = 0;
    const slideInterval = 3000;

    function showSlide(index) {
        slides.forEach((slide, i) => {
            slide.style.display = i === index ? 'flex' : 'none';
            dots[i].classList.toggle('active', i === index);
        });
    }

    if (slides.length > 0 && dots.length > 0) {
        setInterval(() => {
            currentIndex = (currentIndex + 1) % slides.length;
            showSlide(currentIndex);
        }, slideInterval);
        showSlide(currentIndex);
    }

    // Categories tab navigation
    const categoriesTab = document.querySelectorAll('.categories-tab');
    const categoriesContent = document.querySelectorAll('.categories-content');

    categoriesTab.forEach((tab, index) => {
        tab.addEventListener('click', function() {
            categoriesTab.forEach(t => t.classList.remove('active'));
            categoriesContent.forEach(content => content.style.display = 'none');
            this.classList.add('active');
            categoriesContent[index].style.display = 'block';
            const categoryName = this.dataset.categoryName;
            if (categoryName) {
                window.location.href = `public/pages/shop.php?categoryName=${encodeURIComponent(categoryName)}`;
            }
        });
    });

    categoriesContent.forEach((content, index) => {
        if (index !== 0) content.style.display = 'none';
    });

    // Search bar redirect
    const searchForm = document.querySelector('.searchbar-container form');
    if (searchForm) {
        searchForm.addEventListener('submit', function(e) {
            e.preventDefault();
            const searchInput = searchForm.querySelector('input[name="search"]');
            const searchTerm = searchInput.value.trim();
            if (searchTerm) {
                window.location.href = `public/pages/shop.php?search=${encodeURIComponent(searchTerm)}`;
            }
        });
    }

    // View All and Explore More redirects
    const viewAllLinks = document.querySelectorAll('a[href="#view-all"], a[href="#explore-more"]');
    viewAllLinks.forEach(link => {
        link.addEventListener('click', function(e) {
            e.preventDefault();
            const filter = this.getAttribute('href') === '#view-all' ? 'all' : 'best_sellers';
            window.location.href = `public/pages/shop.php?filter=${encodeURIComponent(filter)}`;
        });
    });

    // Alert handling function
    function showAlert(type, status, message) {
        const alertContainer = document.getElementById('alert-container');
        if (!alertContainer) return;

        const alertDiv = document.createElement('div');
        alertDiv.className = `alert ${type}`;
        alertDiv.innerHTML = `
            <div class="alert-icon ${type}-icon">
                <img src="public/assets/icons/${type === 'success' ? 'check' : type === 'error' ? 'error' : type === 'warning' ? 'warning' : 'siren'}.png">
            </div>
            <button class="close-alert">
                <i class="bx bx-x"></i>
            </button>
            <div class="alert-info">
                <h4 class="alert-status">${status}</h4>
                <p class="alert-message">${message}</p>
            </div>
        `;
        alertContainer.appendChild(alertDiv);
        setTimeout(() => alertDiv.classList.add('show'), 100);
        setTimeout(() => {
            alertDiv.classList.remove('show');
            setTimeout(() => alertDiv.remove(), 500);
        }, 5000);
        alertDiv.querySelector('.close-alert').addEventListener('click', () => {
            alertDiv.classList.remove('show');
            setTimeout(() => alertDiv.remove(), 500);
        });
    }

    // Handle session alerts
    if (window.alertData && window.alertData.length > 0) {
        window.alertData.forEach(alert => {
            showAlert(alert.type, alert.status, alert.message);
        });
    }

    // Handle bookmark toggle
    document.querySelectorAll('.bookmark-product').forEach(bookmarkButton => {
        bookmarkButton.addEventListener('click', async function () {

            const productId = bookmarkButton.dataset.productId;
            const isActive = bookmarkButton.classList.contains('active');
            const action = isActive ? 'remove' : 'add';

            if (!productId || (action !== 'add' && action !== 'remove')) {
                showAlert('Invalid bookmark request');
                return;
            }

            try {
                const response = await fetch('public/functions/toggle_bookmark.php', {
                    method: 'POST',
                    headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
                    body: `productId=${encodeURIComponent(productId)}&action=${encodeURIComponent(action)}`
                });

                const result = await response.json();

                if (result.success) {
                    if (action === 'add') {
                        bookmarkButton.classList.add('active');
                        bookmarkButton.querySelector('i').classList.remove('bx-heart');
                        bookmarkButton.querySelector('i').classList.add('bxs-heart');
                        showAlert('success', 'Success', 'Product added to bookmarks');
                    } else {
                        bookmarkButton.classList.remove('active');
                        bookmarkButton.querySelector('i').classList.remove('bxs-heart');
                        bookmarkButton.querySelector('i').classList.add('bx-heart');
                        showAlert('success', 'Success', 'Product removed from bookmarks');
                    }
                } else {
                    showAlert('error', 'Error', result.message || 'Failed to bookmark product');
                }
            } catch (error) {
                console.error('Bookmark error:', error);
                showAlert('error', 'Error', 'An unexpected error occurred. Please try again.');
            }
        });
    });

    // Handle Add to Cart
    document.querySelectorAll('.add-to-cart-btn').forEach(button => {
        button.addEventListener('click', async function(e) {
            e.preventDefault();

            const productId = button.dataset.productId;
            if (!productId) {
                showAlert('error', 'Error', 'Invalid product ID');
                return;
            }

            button.disabled = true;
            const originalText = button.innerText;
            button.innerText = 'Adding...';

            try {
                const response = await fetch('public/functions/add_to_cart.php', {
                    method: 'POST',
                    headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
                    body: `productId=${encodeURIComponent(productId)}`
                });

                if (!response.ok) {
                    console.error(`HTTP error! Status: ${response.status}, StatusText: ${response.statusText}`);
                    throw new Error(`HTTP error! Status: ${response.status}`);
                }

                const result = await response.json();
                if (result.success) {
                    showAlert('success', 'Success', result.message);
                } else {
                    showAlert(result.type || 'error', result.type ? result.type.charAt(0).toUpperCase() + result.type.slice(1) : 'Error', result.message);
                }
            } catch (error) {
                console.error('Add to cart error:', error);
                showAlert('error', 'Error', 'An unexpected error occurred. Please try again.');
            } finally {
                button.disabled = false;
                button.innerText = originalText;
            }
        });
    });

    // Allow Enter key to trigger search
    document.getElementById('search-input').addEventListener('keydown', function(e) {
        if (e.key === 'Enter') {
            document.getElementById('search-btn').click();
        }
    });

    // User dropdown
    const navUser = document.querySelector('.nav-user');
    const dropdown = document.querySelector('.nav-user-dropdown');
    const chevronIcon = document.querySelector('.nav-user-text i');

    if (navUser && dropdown && chevronIcon) {
        navUser.addEventListener('click', function(event) {
            event.stopPropagation();
            dropdown.style.display = dropdown.style.display === 'block' ? 'none' : 'block';
            chevronIcon.classList.toggle('bxs-chevron-down');
            chevronIcon.classList.toggle('bxs-chevron-up');
        });

        document.addEventListener('click', function(event) {
            if (!navUser.contains(event.target)) {
                dropdown.style.display = 'none';
                chevronIcon.classList.remove('bxs-chevron-up');
                chevronIcon.classList.add('bxs-chevron-down');
            }
        });
    }

    // Close top bar
    const closeTopBar = document.querySelector('.close-top-bar');
    const topBar = document.querySelector('.top-bar');
    // Check if topbar should be hidden (based on localStorage)
    if (topBar) {
        const topBarVersion = 'v1'; // Change this when topbar is updated
        const topBarClosed = localStorage.getItem('topBarClosed');
        const topBarClosedVersion = localStorage.getItem('topBarClosedVersion');
        if (topBarClosed === 'true' && topBarClosedVersion === topBarVersion) {
            topBar.style.display = 'none';
        }
    }
    if (closeTopBar && topBar) {
        closeTopBar.addEventListener('click', function() {
            topBar.style.display = 'none';
            localStorage.setItem('topBarClosed', 'true');
            localStorage.setItem('topBarClosedVersion', 'v1'); // Match version above
        });
    }

    // Real-time polling for notifications and cart
    let lastUpdate = new Date().toISOString();
    const csrfToken = "<?php echo urlencode($_SESSION['csrf_token']); ?>";

    function updateCounts() {
        fetch(`public/functions/check_updates.php?userId=<?php echo $user_id; ?>&lastUpdate=${encodeURIComponent(lastUpdate)}&context=header_counts&csrf_token=${csrfToken}`, {
            method: 'GET',
            headers: {
                'Content-Type': 'application/json'
            }
        })
        .then(response => response.json())
        .then(data => {
            if (data.success) {
                lastUpdate = data.lastUpdate;
                const notificationBadge = document.getElementById('notification-badge');
                const cartBadge = document.getElementById('cart-badge');

                // Update notification count
                if (data.unreadCount !== undefined) {
                    if (notificationBadge) {
                        notificationBadge.textContent = data.unreadCount;
                        notificationBadge.style.display = data.unreadCount > 0 ? 'block' : 'none';
                    } else if (data.unreadCount > 0) {
                        const bellIcon = document.querySelector('.bell-icon');
                        if (bellIcon) {
                            bellIcon.innerHTML += `<span class="alert-badge" id="notification-badge">${data.unreadCount}</span>`;
                        }
                    }
                }

                // Update cart count
                if (data.cartCount !== undefined) {
                    if (cartBadge) {
                        cartBadge.textContent = data.cartCount;
                        cartBadge.style.display = data.cartCount > 0 ? 'block' : 'none';
                    } else if (data.cartCount > 0) {
                        const cartIcon = document.querySelector('.cart-icon');
                        if (cartIcon) {
                            cartIcon.innerHTML += `<span class="alert-badge" id="cart-badge">${data.cartCount}</span>`;
                        }
                    }
                }
            }
        })
        .catch(error => {
            console.error('Error fetching counts:', error);
        });
    }

    // Poll every 5 seconds
    setInterval(updateCounts, 5000);
    // Initial update
    updateCounts();
});