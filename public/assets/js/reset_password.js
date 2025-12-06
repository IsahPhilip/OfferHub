document.addEventListener('DOMContentLoaded', function () {
    const resetForm = document.querySelector('#reset-password-form');
    const resetButton = document.querySelector('.reset-btn');

    if (resetForm && resetButton) {
        resetForm.addEventListener('submit', function (e) {
            e.preventDefault();
            const password = document.getElementById('password').value;
            const confirmPassword = document.getElementById('confirm-password').value;

            if (password !== confirmPassword) {
                showAlert('error', 'Error', 'Passwords do not match.');
                return;
            }

            if (password.length < 8 || !/[A-Za-z]/.test(password) || !/[0-9]/.test(password)) {
                showAlert('error', 'Error', 'Password must be at least 8 characters long and include both letters and numbers.');
                return;
            }

            // Show loader
            resetButton.disabled = true;
            resetButton.classList.add('loading');
            resetButton.innerHTML = '<span class="loader"></span>';

            // Submit form
            resetForm.submit();
        });
    }

    function togglePassword(inputId, iconId) {
        const pwd = document.getElementById(inputId);
        const icon = document.getElementById(iconId);
        if (pwd.type === 'password') {
            pwd.type = 'text';
            icon.classList.remove('bx-show');
            icon.classList.add('bx-hide');
        } else {
            pwd.type = 'password';
            icon.classList.remove('bx-hide');
            icon.classList.add('bx-show');
        }
    }

    function showAlert(type, title, message) {
        const alertContainer = document.getElementById('alert-container');
        if (!alertContainer) return;

        const alertDiv = document.createElement('div');
        alertDiv.className = `alert ${type}`;
        alertDiv.innerHTML = `
            <div class="alert-icon ${type}-icon">
                <img src="/public/assets/icons/${type}.png">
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