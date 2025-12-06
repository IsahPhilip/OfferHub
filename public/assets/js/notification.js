document.addEventListener('DOMContentLoaded', function() {
    const filter = document.querySelectorAll('.filter');
    const notificationContainer = document.querySelectorAll('.notification-container');

    // Tab navigation
    filter.forEach((tab, index) => {
        tab.addEventListener('click', function() {
            filter.forEach(t => t.classList.remove('active'));
            notificationContainer.forEach(content => content.style.display = 'none');
            this.classList.add('active');
            notificationContainer[index].style.display = 'block';
        });
    });

    // Initialize first tab as active
    notificationContainer.forEach((content, index) => {
        if (index !== 0) content.style.display = 'none';
    });

    function toggleDoNotDisturb() {
        const checkbox = document.getElementById('dnd-toggle');
        fetch('notification.php', {
            method: 'POST',
            headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
            body: 'toggle_dnd=1'
        })
        .then(response => response.json())
        .then(data => {
            if (data.success) {
                checkbox.checked = !checkbox.checked; // Update checkbox state
                alert(data.message);
            } else {
                alert(data.message);
            }
        });
    }
});