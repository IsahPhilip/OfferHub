document.addEventListener('DOMContentLoaded', function() {
    const searchBtn = document.querySelector('.search-btn');
    const searchBarContainer = document.querySelector('.searchbar-container');

    searchBtn.addEventListener('click', function() {
        searchBarContainer.classList.toggle('expanded');
    });
});

document.addEventListener('DOMContentLoaded', function() {
    const filterModal = document.getElementById('filter-modal');
    const filterIcon = document.getElementById('filter-icon');
    const closeFilterModal = document.getElementById('close-filter-modal');
    const applyFilter = document.getElementById('apply-filter');
    const clearFilter = document.getElementById('clear-filter');

    // Function to open the filter modal
    const openFilterModal = () => {
        filterModal.style.display = 'block';
    };

    // Function to close the filter modal
    const closeFilterModalFunc = () => {
        filterModal.style.display = 'none';
    };

    // Function to apply filter functionality
    const applyFilterFunc = () => {
        const selectedCategories = Array.from(
            document.querySelectorAll('.filter-section input[type="checkbox"]:checked')
        ).map(checkbox => checkbox.value);

        const minPrice = document.getElementById('min-price').value;
        const maxPrice = document.getElementById('max-price').value;
        const selectedRating = document.querySelector('input[name="rating"]:checked')?.value;

        console.log('Filters applied:');
        console.log('Categories:', selectedCategories);
        console.log('Price Range:', minPrice, maxPrice);
        console.log('Rating:', selectedRating);

        alert('Filters applied! Check the console for details.');

        // Close the modal after applying filters
        closeFilterModalFunc();
    };

    // Function to clear filters
    const clearFilterFunc = () => {
        const inputs = document.querySelectorAll('.filter-section input');
        inputs.forEach(input => {
            if (input.type === 'checkbox' || input.type === 'radio') {
                input.checked = false;
            } else {
                input.value = '';
            }
        });
        alert('Filters cleared!');
    };

    // Event listeners
    filterIcon.addEventListener('click', openFilterModal);
    closeFilterModal.addEventListener('click', closeFilterModalFunc);
    applyFilter.addEventListener('click', applyFilterFunc);
    clearFilter.addEventListener('click', clearFilterFunc);
});