document.addEventListener('DOMContentLoaded', function () {
    const form = document.querySelector('form');
    const registerButton = document.querySelector('.register-btn');

    if (form && registerButton) {
        form.addEventListener('submit', function (e) {
            const username = document.getElementById('username').value;
            const password = document.getElementById('password').value;

            // Client-side validation
            if (username.length < 3) {
                e.preventDefault();
                showAlert('error', 'Error', 'Username must be at least 3 characters long!');
                return;
            }

            if (password.length < 8 || !/[A-Za-z]/.test(password) || !/[0-9]/.test(password)) {
                e.preventDefault();
                showAlert('error', 'Error', 'Password must be at least 8 characters long and include both letters and numbers!');
                return;
            }

            // Show loader
            registerButton.disabled = true;
            registerButton.classList.add('loading');
            registerButton.innerHTML = '<span class="loader"></span>';
        });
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