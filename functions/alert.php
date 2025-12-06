<?php
    // Include alert_helper to access alerts
    require_once __DIR__ . '/alert_helper.php';

    // Get alerts from session
    $alerts = getAlerts();
?>
<div class="alert-container" id="alert-container"></div>

<script>
document.addEventListener('DOMContentLoaded', function () {
    // Alerts from PHP
    const alerts = <?php echo json_encode($alerts); ?>;

    // Function to create and display an alert
    function showAlert(type, status, message) {
        const alertContainer = document.getElementById('alert-container');
        if (!alertContainer) return;

        // Create alert HTML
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

        // Append alert to container
        alertContainer.appendChild(alertDiv);

        // Show alert with animation
        setTimeout(() => alertDiv.classList.add('show'), 100);

        // Auto-hide after 5 seconds
        setTimeout(() => {
            alertDiv.classList.remove('show');
            setTimeout(() => alertDiv.remove(), 500);
        }, 5000);

        // Close button functionality
        alertDiv.querySelector('.close-alert').addEventListener('click', () => {
            alertDiv.classList.remove('show');
            setTimeout(() => alertDiv.remove(), 500);
        });
    }

    // Check for alert data in a global variable (set by PHP)
    if (alerts && alerts.length > 0) {
        alerts.forEach(alert => {
            showAlert(alert.type, alert.status, alert.message);
        });
    }

    window.showAlert = showAlert;
});
</script>