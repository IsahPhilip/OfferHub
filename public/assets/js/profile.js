document.addEventListener('DOMContentLoaded', function() {
    // Section navigation functionality
    const navButtons = document.querySelectorAll('.nav-btn');
    const sections = document.querySelectorAll('.main');
    
    navButtons.forEach(button => {
        button.addEventListener('click', function() {
            const targetId = this.getAttribute('data-target');
            
            // Update active nav button
            navButtons.forEach(btn => btn.classList.remove('active-nav'));
            this.classList.add('active-nav');
            
            // Show the selected section and hide others
            sections.forEach(section => {
                if (section.id === targetId) {
                    section.style.display = 'block';
                } else {
                    section.style.display = 'none';
                }
            });
        });
    });

    // Profile picture upload functionality
    document.getElementById('profileImage')?.addEventListener('change', function(e) {
        if (this.files && this.files[0]) {
            const reader = new FileReader();
            reader.onload = function(event) {
                document.querySelector('.profile-picture img').src = event.target.result;
                const formData = new FormData();
                formData.append('profileImage', e.target.files[0]);
                fetch('../functions/upload_profile_picture.php', {
                    method: 'POST',
                    body: formData
                })
                .then(response => {
                    if (!response.ok) {
                        return response.text().then(text => {
                            throw new Error(`HTTP error ${response.status}: ${text}`);
                        });
                    }
                    return response.json();
                })
                .then(data => {
                    if (data.success) {
                        showAlert('success', 'Success', data.message || 'Profile picture uploaded successfully');
                        document.querySelector('.profile-picture img').src = data.imagePath;
                        window.location.reload();
                    } else {
                        showAlert('error', 'Error', data.message || 'Failed to upload profile picture');
                        document.querySelector('.profile-picture img').src = '/public/assets/icons/default-profile.png';
                    }
                })
                .catch(error => {
                    console.error('Error uploading profile picture:', error);
                    showAlert('error', 'Error', 'An error occurred: ' + error.message);
                    document.querySelector('.profile-picture img').src = '/public/assets/icons/default-profile.png';
                });
            };
            reader.readAsDataURL(this.files[0]);
        }
    });

    // Remove profile picture functionality
    document.querySelector('.remove-profile-picture')?.addEventListener('click', function() {
        if (confirm('Are you sure you want to remove your profile picture?')) {
            fetch('../functions/remove_profile_picture.php', {
                method: 'POST'
            })
            .then(response => {
                console.log('Response status:', response.status, 'Status text:', response.statusText);
                if (!response.ok) {
                    return response.text().then(text => {
                        console.error('Raw response:', text);
                        throw new Error(`HTTP error ${response.status}: ${text}`);
                    });
                }
                return response.json();
            })
            .then(data => {
                if (data.success) {
                    document.querySelector('.profile-picture img').src = data.imagePath || '/public/assets/images/default-user.png';
                    showAlert('success', 'Success', data.message || 'Profile picture removed successfully');
                    window.location.reload();
                } else {
                    showAlert('error', 'Error', data.message || 'Failed to remove profile picture');
                }
            })
            .catch(error => {
                console.error('Error removing profile picture:', error);
                showAlert('error', 'Error', 'An error occurred: ' + error.message);
            });
        }
    });

    // Function to toggle input editability
    function toggleInputs(sectionClass, isEditing) {
        const inputs = document.querySelectorAll(`.${sectionClass} input:not([type="file"])`);
        inputs.forEach(input => {
            input.disabled = !isEditing;
            if (isEditing) {
                input.classList.add('editing');
            } else {
                input.classList.remove('editing');
            }
        });
        // Show/hide save and cancel buttons
        const saveButton = document.querySelector('.save-profile');
        const cancelButton = document.querySelector('.close-profile');
        if (saveButton && cancelButton) {
            saveButton.style.display = isEditing ? 'inline-block' : 'none';
            cancelButton.style.display = isEditing ? 'inline-block' : 'none';
        }
    }

    // Function to reset inputs to original values
    function resetInputs(sectionClass) {
        const inputs = document.querySelectorAll(`.${sectionClass} input:not([type="file"])`);
        inputs.forEach(input => {
            if (input.type === 'checkbox') {
                input.checked = input.dataset.originalChecked === 'true';
            } else {
                input.value = input.dataset.originalValue || '';
            }
            input.disabled = true;
            input.classList.remove('editing');
        });
    }

    // Edit personal information functionality
    const editPersonalInfoBtn = document.querySelector('.edit-personal-information');
    if (editPersonalInfoBtn) {
        editPersonalInfoBtn.addEventListener('click', function() {
            const isEditing = this.querySelector('p').textContent === 'Edit';
            this.querySelector('p').textContent = isEditing ? 'Cancel' : 'Edit';
            toggleInputs('personal-information', isEditing);
            if (!isEditing) {
                resetInputs('personal-information');
            }
        });
    }

    // Edit shipping address functionality
    const editShippingBtn = document.querySelector('.edit-shipping-address');
    if (editShippingBtn) {
        editShippingBtn.addEventListener('click', function() {
            const isEditing = this.querySelector('p').textContent === 'Edit';
            this.querySelector('p').textContent = isEditing ? 'Cancel' : 'Edit';
            toggleInputs('shipping-address', isEditing);
            if (!isEditing) {
                resetInputs('shipping-address');
            }
        });
    } else {
        console.error('Shipping Address Edit button not found');
    }

    // Edit billing address functionality
    const editBillingBtn = document.querySelector('.edit-billing-address');
    if (editBillingBtn) {
        editBillingBtn.addEventListener('click', function() {
            const isEditing = this.querySelector('p').textContent === 'Edit';
            this.querySelector('p').textContent = isEditing ? 'Cancel' : 'Edit';
            toggleInputs('billing-address', isEditing);
            if (!isEditing) {
                resetInputs('billing-address');
            }
        });
    }

    // "Same as shipping address" checkbox functionality
    const billingSameCheckbox = document.getElementById('billing-same');
    if (billingSameCheckbox) {
        billingSameCheckbox.addEventListener('change', function() {
            if (!this.disabled) {
                const shippingInputs = document.querySelectorAll('.shipping-address input');
                const billingInputs = document.querySelectorAll('.billing-address input:not([type="checkbox"])');
                if (this.checked) {
                    shippingInputs.forEach((shippingInput, index) => {
                        billingInputs[index].value = shippingInput.value;
                    });
                }
            }
        });
    }

    // Form submission with AJAX
    const profileForm = document.getElementById('profile-form');
    if (profileForm) {
        profileForm.addEventListener('submit', function(e) {
            e.preventDefault();
            const formData = new FormData(this);
            fetch('../functions/update_profile.php', {
                method: 'POST',
                body: formData
            })
            .then(response => {
                if (!response.ok) {
                    return response.text().then(text => {
                        throw new Error(`HTTP error ${response.status}: ${text}`);
                    });
                }
                return response.json();
            })
            .then(data => {
                if (data.success) {
                    showAlert('success', 'Success', data.message || 'Profile updated successfully');
                    // Update original values to current values
                    document.querySelectorAll('#profile-form input:not([type="file"])').forEach(input => {
                        if (input.type === 'checkbox') {
                            input.dataset.originalChecked = input.checked ? 'true' : 'false';
                        } else {
                            input.dataset.originalValue = input.value;
                        }
                        input.disabled = true;
                    });
                    // Update last updated date
                    const date = new Date().toLocaleDateString('en-US', { month: 'long', day: 'numeric', year: 'numeric' });
                    const updatedElement = document.querySelector('.profile-updated');
                    if (updatedElement) {
                        updatedElement.textContent = date;
                    }
                    // Reset edit buttons and hide save/cancel
                    document.querySelectorAll('.section-header button').forEach(btn => {
                        btn.querySelector('p').textContent = 'Edit';
                    });
                    const saveButton = document.querySelector('.save-profile');
                    const cancelButton = document.querySelector('.close-profile');
                    if (saveButton && cancelButton) {
                        saveButton.style.display = 'none';
                        cancelButton.style.display = 'none';
                    }
                } else {
                    showAlert('error', 'Error', data.message || 'Failed to update profile');
                }
            })
            .catch(error => {
                console.error('Error updating profile:', error);
                showAlert('error', 'Error', 'An error occurred: ' + error.message);
            });
        });
    }

    // Cancel button functionality
    const cancelButton = document.querySelector('.close-profile');
    if (cancelButton) {
        cancelButton.addEventListener('click', function() {
            // Reset all sections
            ['personal-information', 'shipping-address', 'billing-address'].forEach(section => {
                resetInputs(section);
                const editBtn = document.querySelector(`.${section} .section-header button`);
                if (editBtn) {
                    editBtn.querySelector('p').textContent = 'Edit';
                }
            });
            // Hide save and cancel buttons
            this.style.display = 'none';
            const saveButton = document.querySelector('.save-profile');
            if (saveButton) {
                saveButton.style.display = 'none';
            }
        });
    }

    // Payment method modal functionality
    // ---------- Modal wiring ----------
    const addPaymentMethodBtn = document.getElementById('addPaymentMethodBtn');
    const paymentModal        = document.getElementById('paymentModal');
    const paymentModalTitle   = document.getElementById('paymentModalTitle');
    const formAdd             = document.getElementById('paymentMethodFormAdd');
    const formEdit            = document.getElementById('paymentMethodFormEdit');
    const cancelButtons       = paymentModal.querySelectorAll('.cancel-button');

    function openAddModal() {
        paymentModalTitle.textContent = 'Add Payment Method';
        formEdit.style.display = 'none';
        formAdd.style.display  = 'block';
        formAdd.reset();
        paymentModal.style.display = 'block';
    }

    function openEditModal() {
        paymentModalTitle.textContent = 'Edit Payment Method';
        formAdd.style.display  = 'none';
        formEdit.style.display = 'block';
        paymentModal.style.display = 'block';
    }

    addPaymentMethodBtn?.addEventListener('click', openAddModal);

    cancelButtons.forEach(btn => btn.addEventListener('click', () => {
        paymentModal.style.display = 'none';
        formAdd.reset();
        formEdit.reset();
    }));

    window.addEventListener('click', (e) => {
        if (e.target === paymentModal) {
            paymentModal.style.display = 'none';
            formAdd.reset(); formEdit.reset();
        }
    });

    window.addEventListener('keydown', (e) => {
        if (e.key === 'Escape') {
            paymentModal.style.display = 'none';
            formAdd.reset(); formEdit.reset();
        }
    });

    // ---------- Helpers: formatting & brand detection ----------
    const numberInput = document.getElementById('cardNumber');
    const expiryInput = document.getElementById('cardExpiry');
    const cvvInput    = document.getElementById('cardCVV');

    function detectBrand(pan) {
        // Very light brand detection; gateways expose better info
        if (/^4\d{12,18}$/.test(pan)) return 'visa';
        if (/^5[1-5]\d{14}$/.test(pan) || /^2(2|7)\d{14}$/.test(pan)) return 'master';
        if (/^3[47]\d{13}$/.test(pan)) return 'amex';
        if (/^6(011|5)/.test(pan)) return 'discover';
        return 'card';
    }

    numberInput?.addEventListener('input', (e) => {
        let v = e.target.value.replace(/\D/g, '');
        e.target.value = v.replace(/(.{4})/g, '$1 ').trim();
    });

    expiryInput?.addEventListener('input', (e) => {
        let v = e.target.value.replace(/\D/g, '');
        if (v.length >= 3) v = v.slice(0,2) + '/' + v.slice(2,4);
        e.target.value = v.slice(0,5);
    });

    // ---------- Validation ----------
    function validatePAN(pan) { 
        return /^\d{13,19}$/.test(pan); 
    }
    function validateCVV(cvv) {
         return /^\d{3,4}$/.test(cvv); 
    }
    function validateExpiry(mmYY) {
        if (!/^(0[1-9]|1[0-2])\/\d{2}$/.test(mmYY)) return false;
        const [mm, yy] = mmYY.split('/');
        const exp = new Date(`20${yy}`, Number(mm)); // first day of next month
        const now = new Date();
        return exp > now;
    }

    // ---------- Tokenization (replace with your gateway SDK) ----------
    async function tokenizeCard({ pan, exp, cvv }) {
        const brand = detectBrand(pan);
        const last4 = pan.slice(-4);
        return {
            token: 'tok_' + btoa(pan + '|' + exp + '|' + cvv).replace(/=/g,'').slice(0,24), // mock token
            brand,
            last4,
            expiry: exp
        };
    }

    // ---------- Add (PCI-compliant: server receives token & meta only) ----------
    formAdd?.addEventListener('submit', async (e) => {
        e.preventDefault();
        const label = document.getElementById('cardLabel').value.trim();
        const pan = numberInput.value.replace(/\s/g, '');
        const exp = expiryInput.value.trim();
        const cvv = cvvInput.value.trim();

        if (!validatePAN(pan)) {
            showAlert('error', 'Error', 'Invalid card number (13–19 digits)');
            return;
        }
        if (!validateExpiry(exp)) {
            showAlert('error', 'Error', 'Invalid or past expiry date (MM/YY)');
            return;
        }
        if (!validateCVV(cvv)) {
            showAlert('error', 'Error', 'Invalid CVV (3–4 digits)');
            return;
        }

        try {
            const tokenized = await tokenizeCard({ pan, exp, cvv });
            const payload = new FormData();
            payload.append('authorizationCode', tokenized.token);
            payload.append('paymentMethod', tokenized.brand);
            payload.append('lastFourDigits', tokenized.last4);
            payload.append('expiryDate', tokenized.expiry);
            if (label) payload.append('label', label);

            const res = await fetch('../functions/add_payment_method.php', { method: 'POST', body: payload });
            if (!res.ok) throw new Error(await res.text());
            const data = await res.json();

            if (data.success) {
                showAlert('success', 'Success', data.message || 'Payment method saved');
                paymentModal.style.display = 'none';
                formAdd.reset();
                window.location.reload();
            } else {
                showAlert('error', 'Error', data.message || 'Failed to save payment method');
            }
        } catch (err) {
            console.error('Add tokenization/save error:', err);
            showAlert('error', 'Error', 'An error occurred: ' + err.message);
        }
    });

    // ---------- Fetch and render payment methods ----------
    const paymentMethodsContainer = document.querySelector(".payment-methods");
    let paymentMethodsCache = null; // Cache for payment methods

    // Template function for payment method HTML
    function createPaymentMethodHTML(method) {
        return `
            <div class="payment-method" data-payment-id="${method.paymentId}">
                <div class="payment-info">
                    <div class="payment-info-img">
                        <img src="../../public/assets/icons/${method.paymentMethod.toLowerCase()}.png"
                            alt="${method.paymentMethod}"
                            class="card-type-img"
                            onerror="this.src='../../public/assets/icons/card.png'">
                    </div>
                    <div class="payment-info-text">
                        <p class="card-type-name">
                            ${method.label || method.paymentMethod}
                            ${method.isDefault ? '<span class="badge-default">Default</span>' : ''}
                        </p>
                        <input type="text" class="card-number" 
                            value="•••• •••• •••• ${method.lastFourDigits} — Expires ${method.expiryDate}" disabled>
                    </div>
                </div>
                <div class="actions">
                    <button class="set-default-payment ${method.isDefault ? 'disabled' : ''}" 
                            data-payment-id="${method.paymentId}" 
                            ${method.isDefault ? 'disabled' : ''}>${method.isDefault ? 'Default' : 'Set Default'}</button>
                    <button class="edit-payment-method" data-payment-id="${method.paymentId}">Edit</button>
                    <button class="remove-payment-method" data-payment-id="${method.paymentId}">Remove</button>
                </div>
            </div>
        `;
    }

    function renderPaymentMethods(methods) {
        if (!paymentMethodsContainer) return;

        // Use DocumentFragment for efficient DOM updates
        const fragment = document.createDocumentFragment();
        paymentMethodsContainer.innerHTML = ""; // Clear old content

        if (!methods || methods.length === 0) {
            paymentMethodsContainer.innerHTML = `<div class="no-payment-methods"><p>No payment methods added yet.</p></div>`;
            return;
        }

        methods.forEach(method => {
            const div = document.createElement("div");
            div.innerHTML = createPaymentMethodHTML(method);
            fragment.appendChild(div.firstElementChild);
        });

        paymentMethodsContainer.appendChild(fragment);

        // Re-attach event listeners for action buttons
        attachActionButtonListeners();
    }

    function attachActionButtonListeners() {
        // Set Default button
        document.querySelectorAll('.set-default-payment').forEach(btn => {
            btn.addEventListener('click', async () => {
                const paymentId = btn.getAttribute('data-payment-id');
                try {
                    const res = await fetch('../functions/set_default_payment_method.php', {
                        method: 'POST',
                        headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
                        body: new URLSearchParams({ paymentId }).toString()
                    });
                    if (!res.ok) {
                        const text = await res.text();
                        console.error('Set default response:', text);
                        throw new Error(`HTTP error ${res.status}: ${text}`);
                    }
                    const data = await res.json();
                    if (data.success) {
                        showAlert('success', 'Success', data.message || 'Default payment method updated');
                        fetchPaymentMethods(); // Refresh list
                    } else {
                        showAlert('error', 'Error', data.message || 'Failed to set default');
                    }
                } catch (err) {
                    console.error('Set default error:', err);
                    showAlert('error', 'Error', 'An error occurred: ' + err.message);
                }
            });
        });

        // Edit button
        document.querySelectorAll('.edit-payment-method').forEach(btn => {
            btn.addEventListener('click', async () => {
                const paymentId = btn.getAttribute('data-payment-id');
                try {
                    const res = await fetch(`../functions/get_payment_method.php?context=edit&paymentId=${encodeURIComponent(paymentId)}`, {
                        headers: { 'Accept': 'application/json' }
                    });
                    if (!res.ok) {
                        const text = await res.text();
                        console.error('Fetch payment method response:', text);
                        throw new Error(`HTTP error ${res.status}: ${text}`);
                    }
                    const data = await res.json();
                    if (!data.success) {
                        showAlert('error', 'Error', data.message || 'Failed to load payment method');
                        return;
                    }

                    // Populate edit form
                    document.getElementById('paymentId').value = paymentId;
                    document.getElementById('editLabel').value = data.data.label || '';
                    document.getElementById('editSetDefault').checked = !!data.data.isDefault;

                    // Show edit modal
                    paymentModalTitle.textContent = 'Edit Payment Method';
                    formAdd.style.display = 'none';
                    formEdit.style.display = 'block';
                    paymentModal.style.display = 'block';
                } catch (err) {
                    console.error('Fetch payment method error:', err);
                    showAlert('error', 'Error', 'An error occurred: ' + err.message);
                }
            });
        });

        // Remove button
        document.querySelectorAll('.remove-payment-method').forEach(btn => {
            btn.addEventListener('click', async () => {
                const paymentId = btn.getAttribute('data-payment-id');
                if (!confirm('Are you sure you want to remove this payment method?')) return;

                try {
                    const res = await fetch('../functions/remove_payment_method.php', {
                        method: 'POST',
                        headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
                        body: new URLSearchParams({ paymentId }).toString()
                    });
                    if (!res.ok) {
                        const text = await res.text();
                        console.error('Remove payment method response:', text);
                        throw new Error(`HTTP error ${res.status}: ${text}`);
                    }
                    const data = await res.json();
                    if (data.success) {
                        showAlert('success', 'Success', data.message || 'Payment method removed');
                        fetchPaymentMethods(); // Refresh list
                        window.location.reload();
                    } else {
                        showAlert('error', 'Error', data.message || 'Failed to remove payment method');
                    }
                } catch (err) {
                    console.error('Remove payment method error:', err);
                    showAlert('error', 'Error', 'An error occurred: ' + err.message);
                }
            });
        });
    }

    async function fetchPaymentMethods() {
        // Return cached data if available
        if (paymentMethodsCache) {
            renderPaymentMethods(paymentMethodsCache);
            return;
        }

        try {
            const res = await fetch("../functions/get_payment_method.php?context=manage", {
                headers: {
                    'Accept': 'application/json'
                }
            });
            if (!res.ok) {
                const text = await res.text();
                console.error('Fetch payment methods response:', text);
                throw new Error(`HTTP error ${res.status}: ${text}`);
            }
            const data = await res.json();
            if (data.success) {
                paymentMethodsCache = data.paymentMethods; // Cache results
                renderPaymentMethods(data.paymentMethods);
            } else {
                showAlert('error', 'Error', data.message || 'Failed to fetch payment methods');
                paymentMethodsContainer.innerHTML = `<div class="no-payment-methods"><p>Error loading payment methods.</p></div>`;
            }
        } catch (err) {
            console.error("Error fetching payment methods:", err);
            showAlert('error', 'Error', 'Failed to load payment methods: ' + err.message);
            paymentMethodsContainer.innerHTML = `<div class="no-payment-methods"><p>Error loading payment methods.</p></div>`;
        }
    }

    // Edit form submission
    formEdit?.addEventListener('submit', async (e) => {
        e.preventDefault();
        const paymentId = document.getElementById('paymentId').value;
        const label = document.getElementById('editLabel').value.trim();
        const setDefault = document.getElementById('editSetDefault').checked ? 1 : 0;

        try {
            const payload = new URLSearchParams({ paymentId, label, setDefault });
            const res = await fetch('../functions/edit_payment_method.php', {
                method: 'POST',
                headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
                credentials: 'same-origin',
                body: payload.toString()
            });
            if (!res.ok) {
                const text = await res.text();
                console.error('Edit payment method response:', text);
                throw new Error(`HTTP error ${res.status}: ${text}`);
            }
            const data = await res.json();
            if (data.success) {
                showAlert('success', 'Success', data.message || 'Payment method updated');
                paymentModal.style.display = 'none';
                formEdit.reset();
                fetchPaymentMethods(); // Refresh list
                window.location.reload();
            } else {
                showAlert('error', 'Error', data.message || 'Failed to update payment method');
            }
        } catch (err) {
            console.error('Edit payment method error:', err);
            showAlert('error', 'Error', 'An error occurred: ' + err.message);
        }
    });

    // Initial load
    fetchPaymentMethods();

    // Change password modal functionality
    const changePasswordBtn = document.querySelector('.change-password');
    const changePasswordModal = document.getElementById('changePasswordModal');
    const changePasswordForm = document.getElementById('changePasswordForm');
    const cancelPasswordBtn = document.querySelector('.cancel-password');

    if (changePasswordBtn && changePasswordModal && changePasswordForm) {
        changePasswordBtn.addEventListener('click', function() {
            changePasswordModal.style.display = 'block';
        });

        if (cancelPasswordBtn) {
            cancelPasswordBtn.addEventListener('click', function() {
                changePasswordModal.style.display = 'none';
                changePasswordForm.reset();
            });
        }

        window.addEventListener('click', function(event) {
            if (event.target === changePasswordModal) {
                changePasswordModal.style.display = 'none';
                changePasswordForm.reset();
            }
        });

        changePasswordForm.addEventListener('submit', function(e) {
            e.preventDefault();
            const formData = new FormData(changePasswordForm);
            fetch('../functions/change_password.php', {
                method: 'POST',
                body: formData
            })
            .then(response => {
                console.log('Response status:', response.status, 'Status text:', response.statusText);
                if (!response.ok) {
                    return response.text().then(text => {
                        console.error('Raw response:', text);
                        throw new Error(`HTTP error ${response.status}: ${text}`);
                    });
                }
                return response.json();
            })
            .then(data => {
                if (data.success) {
                    showAlert('success', 'Success', data.message || 'Password updated successfully');
                    changePasswordModal.style.display = 'none';
                    changePasswordForm.reset();
                } else {
                    showAlert('error', 'Error', data.message || 'Failed to update password');
                }
            })
            .catch(error => {
                console.error('Error changing password:', error);
                showAlert('error', 'Error', 'An error occurred: ' + error.message);
            });
        });
    }

    // Two-factor authentication modal functionality
    const manage2faBtn = document.querySelector(".manage-2fa");
    const twoFactorModal = document.getElementById("twoFactorModal");
    const cancel2faBtn = document.querySelector(".cancel-2fa");
    const disable2faBtn = document.querySelector(".disable-2fa");
    const verify2faBtn = document.querySelector(".verify-2fa");
    const qrCode = document.getElementById("qrCode");
    const otpInput = document.getElementById("otpCode");
    const twoFactorStatus = document.getElementById("twofaStatus");

    // Open modal and fetch QR
    manage2faBtn.addEventListener("click", async () => {
        twoFactorModal.style.display = "block";
        try {
            const res = await fetch("../functions/generate_2fa.php");
            const data = await res.json();

            if (data.success) {
                qrCode.src = data.qrCodeUrl; // QR image from backend
            } else {
                showAlert('error', 'Error', 'Error generating QR code: ' + (data.message || 'Unknown error'));
            }
        } catch (error) {
            console.error("QR fetch error:", error);
            showAlert('error', 'Error', 'An error occurred while generating QR code.');
        }
    });


    // Cancel
    cancel2faBtn.addEventListener("click", () => {
        twoFactorModal.style.display = "none";
        otpInput.value = "";
    });

    // Verify code
    verify2faBtn.addEventListener("click", async () => {
        const code = otpInput.value.trim();
        if (code.length !== 6) {
            showAlert('error', 'Error', 'Please enter a valid 6-digit code.');
            return;
        }
        try {
            const res = await fetch("../functions/verify_2fa.php", {
                method: "POST",
                headers: { "Content-Type": "application/json" },
                body: JSON.stringify({ otp: code })
            });
            const data = await res.json();
            if (data.success) {
                twoFactorStatus.textContent = "Enabled";
                twoFactorStatus.style.color = "green";
                twoFactorModal.style.display = "none";

                showAlert('success', 'Success', 'Two-factor authentication enabled successfully!');
            } else {
                showAlert('error', 'Error', 'Invalid code. Try again.');
            }
        } catch (error) {
            console.error("Verify error:", error);
            showAlert('error', 'Error', 'An error occurred: ' + error.message);
        }
    });

    // Disable 2FA
    disable2faBtn.addEventListener("click", async () => {
        if (!confirm("Are you sure you want to disable 2FA?")) return;
        try {
            const res = await fetch("../functions/disable_2fa.php", {
                method: "POST"
            });
            const data = await res.json();
            if (data.success) {
                twoFactorStatus.textContent = "Disabled";
                twoFactorStatus.style.color = "red";
                twoFactorModal.style.display = "none";

                showAlert('success', 'Success', 'Two-factor authentication disabled successfully!');
            } else {
                showAlert('error', 'Error', data.message || 'Error disabling 2FA');
            }
        } catch (error) {
            console.error("Disable error:", error);
            showAlert('error', 'Error', 'An error occurred: ' + error.message);
        }
    });

    // Update security questions modal functionality
    const updateQuestionsBtn = document.querySelector('.update-security-questions');
    const updateQuestionsModal = document.getElementById('updateSecurityQuestionsModal');
    const updateQuestionsForm = document.getElementById('securityQuestionsForm');
    const cancelQuestionsBtn = document.querySelector('.cancel-questions');

    if (updateQuestionsBtn && updateQuestionsModal && updateQuestionsForm) {
        updateQuestionsBtn.addEventListener('click', function() {
            updateQuestionsModal.style.display = 'block';
        });

        if (cancelQuestionsBtn) {
            cancelQuestionsBtn.addEventListener('click', function() {
                updateQuestionsModal.style.display = 'none';
                updateQuestionsForm.reset();
            });
        }

        window.addEventListener('click', function(event) {
            if (event.target === updateQuestionsModal) {
                updateQuestionsModal.style.display = 'none';
                updateQuestionsForm.reset();
            }
        });

        updateQuestionsForm.addEventListener('submit', function(e) {
            e.preventDefault();
            const formData = new FormData(updateQuestionsForm);
            fetch('../functions/update_security_questions.php', {
                method: 'POST',
                body: formData
            })
            .then(response => {
                console.log('Response status:', response.status, 'Status text:', response.statusText);
                if (!response.ok) {
                    return response.text().then(text => {
                        console.error('Raw response:', text);
                        throw new Error(`HTTP error ${response.status}: ${text}`);
                    });
                }
                return response.json();
            })
            .then(data => {
                if (data.success) {
                    showAlert('success', 'Success', data.message || 'Security questions updated successfully');
                    updateQuestionsModal.style.display = 'none';
                    updateQuestionsForm.reset();
                    document.getElementById('sqNumbers').textContent = data.questionCount || 2;
                    window.location.reload();
                } else {
                    showAlert('error', 'Error', data.message || 'Failed to update security questions');
                }
            })
            .catch(error => {
                console.error('Error updating security questions:', error);
                showAlert('error', 'Error', 'An error occurred: ' + error.message);
            });
        });
    }

    // Fetch security and notification info on page load
    fetch('../functions/get_security_info.php', {
        method: 'GET',
        headers: { 'Content-Type': 'application/json' }
    })
    .then(response => {
        if (!response.ok) {
            return response.text().then(text => {
                console.error('Raw response:', text);
                throw new Error(`HTTP error ${response.status}: ${text}`);
            });
        }
        return response.json();
    })
    .then(data => {
        if (data.success) {
            document.getElementById('passwordUpdated').textContent = data.data.passwordLastUpdated;
            document.getElementById('twofaStatus').textContent = data.data.twoFactorEnabled ? 'Enabled' : 'Disabled';
            document.getElementById('sqNumbers').textContent = data.data.questionCount;
        } else {
            showAlert('error', 'Error', data.message || 'Failed to load security info');
        }
    })
    .catch(error => {
        console.error('Error fetching security info:', error);
        showAlert('error', 'Error', 'An error occurred: ' + error.message);
    });

    // 
    // import { initializeApp } from "https://www.gstatic.com/firebasejs/12.1.0/firebase-app.js";
    // import { getAnalytics } from "https://www.gstatic.com/firebasejs/12.1.0/firebase-analytics.js";

    // const firebaseConfig = {
    //     apiKey: "AIzaSyAT4guFS7O_kkYhxrmjPMKrpP7f34DtXxw",
    //     authDomain: "offerhub-cfea7.firebaseapp.com",
    //     projectId: "offerhub-cfea7",
    //     storageBucket: "offerhub-cfea7.firebasestorage.app",
    //     messagingSenderId: "728583876400",
    //     appId: "1:728583876400:web:2ce7ea4168aef2653722f5",
    //     measurementId: "G-06YX4F3CLT"
    // };

    // // Initialize Firebase
    // const app = initializeApp(firebaseConfig);
    // const analytics = getAnalytics(app);
    // firebase.initializeApp(firebaseConfig);
    // const messaging = firebase.messaging();

    // Request push notification permission and store token
    function requestPushPermission() {
        messaging.requestPermission().then(() => {
            return messaging.getToken();
        }).then(token => {
            fetch('../functions/store_push_token.php', {
                method: 'POST',
                headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
                body: `pushToken=${token}`
            }).then(response => {
                if (!response.ok) {
                    return response.text().then(text => { throw new Error(`HTTP error ${response.status}: ${text}`); });
                }
                return response.json();
            }).then(data => {
                if (data.success) {
                    console.log('Push token stored:', token);
                } else {
                    console.error('Failed to store push token:', data.message);
                }
            }).catch(error => {
                console.error('Error storing push token:', error);
            });
        }).catch(error => {
            console.error('Push permission denied:', error);
            showAlert('error', 'Error', 'Push notification permission denied');
        });
    }

    // Fetch notification settings
    fetch('../functions/get_notifications.php', {
        method: 'GET',
        headers: { 'Content-Type': 'application/json' }
    })
    .then(response => {
        if (!response.ok) {
            return response.text().then(text => {
                console.error('Raw response:', text);
                throw new Error(`HTTP error ${response.status}: ${text}`);
            });
        }
        return response.json();
    })
    .then(data => {
        if (data.success) {
            document.getElementById('emailNotifications').checked = data.data.emailNotifications;
            document.getElementById('pushNotifications').checked = data.data.pushNotifications;
            document.getElementById('smsNotifications').checked = data.data.smsNotifications;
            document.getElementById('promoNotifications').checked = data.data.promoNotifications;
            if (data.data.pushNotifications) {
                requestPushPermission();
            }
        } else {
            showAlert('error', 'Error', data.message || 'Failed to load notification settings');
        }
    })
    .catch(error => {
        console.error('Error fetching notification settings:', error);
        showAlert('error', 'Error', 'An error occurred: ' + error.message);
    });

    // Notification toggle functionality
    const notificationToggles = document.querySelectorAll('.notification-item input[type="checkbox"]');
    notificationToggles.forEach(toggle => {
        toggle.addEventListener('change', function() {
            const settings = {
                emailNotifications: document.getElementById('emailNotifications').checked ? 1 : 0,
                pushNotifications: document.getElementById('pushNotifications').checked ? 1 : 0,
                smsNotifications: document.getElementById('smsNotifications').checked ? 1 : 0,
                promoNotifications: document.getElementById('promoNotifications').checked ? 1 : 0
            };

            console.log('Notification Settings:', settings);

            fetch('../functions/update_notifications.php', {
                method: 'POST',
                headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
                body: `emailNotifications=${settings.emailNotifications}&pushNotifications=${settings.pushNotifications}&smsNotifications=${settings.smsNotifications}&promoNotifications=${settings.promoNotifications}`
            })
            .then(response => {
                console.log('Response status:', response.status, 'Status text:', response.statusText);
                if (!response.ok) {
                    return response.text().then(text => {
                        console.error('Raw response:', text);
                        throw new Error(`HTTP error ${response.status}: ${text}`);
                    });
                }
                return response.json();
            })
            .then(data => {
                if (data.success) {
                    showAlert('success', 'Success', data.message || 'Notification settings updated successfully');
                    if (settings.pushNotifications) {
                        requestPushPermission();
                    }
                } else {
                    showAlert('error', 'Error', data.message || 'Failed to update notification settings');
                    this.checked = !this.checked; // Revert toggle on failure
                }
            })
            .catch(error => {
                console.error('Error updating notification settings:', error);
                showAlert('error', 'Error', 'An error occurred: ' + error.message);
                this.checked = !this.checked; // Revert toggle on failure
            });
        });
    });

    // Delete account modal functionality
    const deleteAccountBtn = document.querySelector('.delete-account-btn');
    const deleteAccountModal = document.getElementById('deleteAccountModal');
    const deleteAccountForm = document.getElementById('deleteAccountForm');
    const cancelDeleteBtn = document.querySelector('.cancel-delete');

    if (deleteAccountBtn && deleteAccountModal && deleteAccountForm) {
        deleteAccountBtn.addEventListener('click', function() {
            deleteAccountModal.style.display = 'block';
        });

        if (cancelDeleteBtn) {
            cancelDeleteBtn.addEventListener('click', function() {
                deleteAccountModal.style.display = 'none';
                deleteAccountForm.reset();
            });
        }

        window.addEventListener('click', function(event) {
            if (event.target === deleteAccountModal) {
                deleteAccountModal.style.display = 'none';
                deleteAccountForm.reset();
            }
        });

        deleteAccountForm.addEventListener('submit', function(e) {
            e.preventDefault();
            const password = document.getElementById('deletePassword').value;

            // Client-side validation
            if (!password) {
                showAlert('error', 'Error', 'Password is required');
                return;
            }

            const formData = new FormData(deleteAccountForm);
            console.log('Delete Account Form Data:', Object.fromEntries(formData));

            fetch('../functions/delete_account.php', {
                method: 'POST',
                body: formData
            })
            .then(response => {
                console.log('Response status:', response.status, 'Status text:', response.statusText);
                if (!response.ok) {
                    return response.text().then(text => {
                        console.error('Raw response:', text);
                        throw new Error(`HTTP error ${response.status}: ${text}`);
                    });
                }
                return response.json();
            })
            .then(data => {
                if (data.success) {
                    showAlert('success', 'Success', data.message || 'Account deleted successfully');
                    deleteAccountModal.style.display = 'none';
                    deleteAccountForm.reset();
                    setTimeout(() => {
                        window.location.href = '../public/login.php';
                    }, 2000);
                } else {
                    showAlert('error', 'Error', data.message || 'Failed to delete account');
                }
            })
            .catch(error => {
                console.error('Error deleting account:', error);
                showAlert('error', 'Error', 'An error occurred: ' + error.message);
            });
        });
    }
});