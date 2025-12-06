// Function to update the subtotal for a given row
document.querySelectorAll('.quantity-control button').forEach(button => {
    button.addEventListener('click', async function () {
        const row = this.closest('.cart-wrapper');
        const quantityInput = row.querySelector('.item-quantity');
        const cartId = row.dataset.cartId;
        const productId = quantityInput.dataset.productId;
        let quantity = parseInt(quantityInput.value);

        if (this.classList.contains('increase-quantity')) {
            quantity++;
        } else if (this.classList.contains('decrease-quantity')) {
            quantity = quantity > 1 ? quantity - 1 : 1;
        }

        // Update server
        const response = await fetch('cart.php', {
            method: 'POST',
            headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
            body: `action=update_quantity&cartId=${cartId}&quantity=${quantity}&productId=${productId}`
        });

        const result = await response.json();
        if (result.success) {
            quantityInput.value = result.quantity;
            row.querySelector('.item-subtotal').textContent = result.subtotal;
            updateTotalPrice();
        } else {
            alert('Error updating quantity. Please try again.');
        }
    });
});

// Handle remove item
document.querySelectorAll('.remove-item').forEach(button => {
    button.addEventListener('click', async () => {
        const cartId = button.dataset.cartId;
        const row = button.closest('.cart-wrapper');

        const response = await fetch('cart.php', {
            method: 'POST',
            headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
            body: `action=remove_item&cartId=${cartId}`
        });

        const result = await response.json();
        if (result.success) {
            row.remove();
            updateTotalPrice();
            if (!document.querySelectorAll('.cart-wrapper').length) {
                document.querySelector('.cart-items').innerHTML += '<p>Your cart is empty. <a href="shop.php">Start shopping now!</a></p>';
            }
        } else {
            alert('Error removing item. Please try again.');
        }
    });
});

// Prevent manual input changes since input is disabled
document.querySelectorAll('.item-quantity').forEach(input => {
    input.addEventListener('change', (event) => {
        event.preventDefault(); // Ignore manual changes
    });
});