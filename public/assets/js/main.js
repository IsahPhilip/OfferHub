document.addEventListener('DOMContentLoaded', function() {
    const slides = document.querySelectorAll('.hero-slide');
    const dots = document.querySelectorAll('.hero-dot');
    let currentIndex = 0;

    function showSlide(index) {
        slides.forEach((slide, i) => {
            slide.style.transform = `translateX(${100 * (i - index)}%)`;
        });
        dots.forEach((dot, i) => {
            dot.classList.toggle('active', i === index);
        });
    }

    function nextSlide() {
        currentIndex = (currentIndex + 1) % slides.length;
        showSlide(currentIndex);
    }

    setInterval(nextSlide, 3000);

    showSlide(currentIndex);
});


// JavaScript for Category Carousel Slide Functionality
const categoryCarousel = document.querySelector('.category-carousel');
const leftButton = document.querySelector('.left-btn');
const rightButton = document.querySelector('.right-btn');

categoryCarousel.style.overflow = 'hidden';

const scrollAmount = 100; // Amount to scroll on button click

// Scroll left
leftButton.addEventListener('click', () => {
    categoryCarousel.scrollBy({
        left: -scrollAmount,
        behavior: 'smooth'
    });
});

// Scroll right
rightButton.addEventListener('click', () => {
    categoryCarousel.scrollBy({
        left: scrollAmount,
        behavior: 'smooth'
    });
});