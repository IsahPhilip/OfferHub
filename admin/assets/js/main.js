function toggleDropdown(element) {
    if (!element) {
        console.warn('Dropdown button element not provided');
        return;
    }
    const dropdown = element.nextElementSibling;
    if (!dropdown) {
        console.warn('Dropdown menu not found');
        return;
    }
    const isVisible = dropdown.style.display === 'block';
    document.querySelectorAll('.dropdown-menu').forEach(menu => {
        menu.style.display = 'none';
    });
    dropdown.style.display = isVisible ? 'none' : 'block';
    document.addEventListener('click', function handleClickOutside(event) {
        if (!element.contains(event.target) && !dropdown.contains(event.target)) {
            dropdown.style.display = 'none';
            document.removeEventListener('click', handleClickOutside);
        }
    }, { once: true });
}

function filterTable() {
    const input = document.getElementById('search-input');
    if (!input) {
        console.warn('Search input not found');
        return;
    }
    const rows = document.querySelectorAll('table tbody tr');
    if (!rows.length) {
        console.warn('No table rows found for filtering');
        return;
    }
    rows.forEach(row => {
        const cells = Array.from(row.cells).map(cell => cell.innerText.toLowerCase());
        row.style.display = cells.some(cell => cell.includes(input.value.toLowerCase())) ? '' : 'none';
    });
}

function toggleSelectAll() {
    const selectAll = document.getElementById('select-all');
    if (!selectAll) {
        console.warn('Select all checkbox not found');
        return;
    }
    const checkboxes = document.querySelectorAll('.row-checkbox');
    checkboxes.forEach(checkbox => checkbox.checked = selectAll.checked);
}

function sortTable(columnIndex) {
    const table = document.querySelector('table tbody');
    if (!table) {
        console.warn('Table tbody not found for sorting');
        return;
    }
    const rows = Array.from(table.rows);
    rows.sort((a, b) => {
        const cellA = a.cells[columnIndex]?.innerText.trim() || '';
        const cellB = b.cells[columnIndex]?.innerText.trim() || '';
        return isNaN(cellA) || isNaN(cellB)
            ? cellA.localeCompare(cellB)
            : parseFloat(cellA) - parseFloat(cellB);
    });
    rows.forEach(row => table.appendChild(row));
}

function saveRow(button) {
    const row = button.closest('tr');
    if (!row) return;
    const cells = Array.from(row.cells).map(cell => cell.innerText.trim());
    fetch('../functions/save_row.php', {
        method: 'POST',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify({ data: cells })
    })
    .then(response => response.json())
    .then(data => {
        if (data.success) {
            alert('Row saved successfully');
        } else {
            alert('Failed to save row: ' + (data.error || 'Unknown error'));
        }
    })
    .catch(() => alert('Network error while saving row'));
}

function deleteSelected() {
    const selectedRows = document.querySelectorAll('.row-checkbox:checked');
    if (selectedRows.length === 0) {
        alert('No rows selected!');
        return;
    }
    selectedRows.forEach(checkbox => {
        const row = checkbox.closest('tr');
        if (row) row.remove();
    });
    alert(`${selectedRows.length} rows deleted.`);
}

let currentPage = 1;
const rowsPerPage = 5;

function paginateTable() {
    const table = document.querySelector('table tbody');
    if (!table) {
        console.warn('Table tbody not found for pagination');
        return;
    }
    const rows = Array.from(table.rows);
    const totalPages = Math.ceil(rows.length / rowsPerPage);

    rows.forEach((row, index) => {
        row.style.display = index >= (currentPage - 1) * rowsPerPage && index < currentPage * rowsPerPage ? '' : 'none';
    });

    const pageInfo = document.getElementById('page-info');
    if (pageInfo) {
        pageInfo.innerText = `Page ${currentPage} of ${totalPages}`;
    } else {
        console.warn('Pagination element "page-info" not found');
    }
}

function changePage(direction) {
    const table = document.querySelector('table tbody');
    if (!table) return;
    const rows = Array.from(table.rows);
    const totalPages = Math.ceil(rows.length / rowsPerPage);

    currentPage = Math.min(Math.max(currentPage + direction, 1), totalPages);
    paginateTable();
}

function toggleUserMenu() {
    const userMenu = document.getElementById('user-menu');
    if (!userMenu) {
        console.warn('User menu not found');
        return;
    }
    userMenu.style.display = userMenu.style.display === 'block' ? 'none' : 'block';
}

function openNotificationModal() {
    const modal = document.querySelector('.notification-modal');
    if (!modal) {
        console.warn('Notification modal not found');
        return;
    }
    modal.style.display = 'flex';
}

function closeNotificationModal() {
    const modal = document.querySelector('.notification-modal');
    if (!modal) {
        console.warn('Notification modal not found');
        return;
    }
    modal.style.display = 'none';
}

window.addEventListener('click', function(event) {
    const modal = document.querySelector('.notification-modal');
    if (modal && event.target === modal) {
        modal.style.display = 'none';
    }
});

document.addEventListener('DOMContentLoaded', () => {
    paginateTable();
    document.querySelectorAll('button[onclick*="changePage"]').forEach(button => {
        button.addEventListener('click', (e) => {
            const direction = button.textContent.includes('Previous') ? -1 : 1;
            changePage(direction);
        });
    });
});