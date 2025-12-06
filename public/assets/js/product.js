document.addEventListener('DOMContentLoaded', function() {
    const thumbnails = document.querySelectorAll('.product-thumbnails img');
    const mainImage = document.querySelector('.main-image img');
    const sizeButtons = document.querySelectorAll('.sizes button');
    const colorSpans = document.querySelectorAll('.colors span');
    const tabs = document.querySelectorAll('.tabs-buttons .tab');
    const tabContents = document.querySelectorAll('.tab-content > div');
    const bookmarkButton = document.querySelector('.bookmark i');

    // Change main image on thumbnail click
    thumbnails.forEach(thumbnail => {
        thumbnail.addEventListener('click', function() {
            thumbnails.forEach(thumb => thumb.classList.remove('active'));
            mainImage.src = this.src;
            this.classList.add('active');
        });
    });

    // Highlight selected size
    sizeButtons.forEach(button => {
        button.addEventListener('click', function() {
            sizeButtons.forEach(btn => btn.classList.remove('active'));
            this.classList.add('active');
        });
    });

    // Highlight selected color
    colorSpans.forEach(span => {
        span.addEventListener('click', function() {
            colorSpans.forEach(sp => sp.classList.remove('active'));
            this.classList.add('active');
        });
    });

    // Tab navigation
    tabs.forEach((tab, index) => {
        tab.addEventListener('click', function() {
            tabs.forEach(t => t.classList.remove('active'));
            tabContents.forEach(content => content.style.display = 'none');
            this.classList.add('active');
            tabContents[index].style.display = 'block';
        });
    });

    // Initialize first tab as active
    tabContents.forEach((content, index) => {
        if (index !== 0) content.style.display = 'none';
    });

    // Toggle bookmark icon color
    bookmarkButton.addEventListener('click', function() {
        this.classList.toggle('added-bookmark');
    });
});