document.addEventListener('DOMContentLoaded', function () {
    const loginForm = document.querySelector('.login-form');
    const loginButton = document.querySelector('.login-btn');
    const forgotPasswordForm = document.getElementById('forgot-password-form');
    const resetButton = document.querySelector('.reset-btn');

    if (loginForm && loginButton) {
        if (!loginButton.dataset.originalHtml) {
            loginButton.dataset.originalHtml = loginButton.innerHTML;
        }

        loginForm.addEventListener('submit', function (e) {
            // Client-side validation
            const identifier = document.getElementById('identifier').value.trim();
            const password = document.getElementById('password').value.trim();

            if (!identifier) {
                e.preventDefault();
                showAlert('error', 'Error', 'Please enter your email, phone number, or username.');
                return;
            }

            if (!password) {
                e.preventDefault();
                showAlert('error', 'Error', 'Please enter your password.');
                return;
            }

            // Show loader and allow form submission
            loginButton.disabled = true;
            loginButton.classList.add('loading');
            loginButton.innerHTML = `<span class="loader"></span> ${loginButton.dataset.originalHtml}`;
        });
    }

    if (forgotPasswordForm && resetButton) {
        if (!resetButton.dataset.originalHtml) {
            resetButton.dataset.originalHtml = resetButton.innerHTML;
        }

        forgotPasswordForm.addEventListener('submit', function (e) {
            e.preventDefault();
            const email = document.getElementById('reset-email').value;

            if (!email || !/^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(email)) {
                showAlert('error', 'Error', 'Please enter a valid email address.');
                return;
            }

            // Show loader
            resetButton.disabled = true;
            resetButton.classList.add('loading');
            resetButton.innerHTML = `<span class="loader"></span> ${resetButton.dataset.originalHtml}`;

            // Submit form
            forgotPasswordForm.submit();
        });
    }

    function showAlert(type, title, message) {
        const alertContainer = document.getElementById('alert-container');
        if (!alertContainer) return;

        const alertDiv = document.createElement('div');
        alertDiv.className = `alert ${type}`;
        alertDiv.innerHTML = `
            <div class="alert-icon ${type}-icon">
                <img src="../public/assets/icons/${type}.png">
            </div>
            <button class="close-alert">
                <i class="bx bx-x"></i>
            </button>
            <div class="alert-info">
                <h4 class="alert-status">${title}</h4>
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

    // Handle server-side alerts
    if (window.alertData && window.alertData.length > 0) {
        window.alertData.forEach(alert => {
            showAlert(alert.type, alert.title, alert.message);
        });
    }
});