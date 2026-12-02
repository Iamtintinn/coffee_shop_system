(function () {
    'use strict';

    var config = window.customerOrderConfig || {};
    var storageKey = config.cartStorageKey || 'brewBeanCustomerCartV1';
    var form = document.getElementById('checkoutForm');
    var itemsContainer = document.getElementById('checkoutItems');
    var totalElement = document.getElementById('checkoutTotal');
    var emptyState = document.getElementById('checkoutEmpty');
    var message = document.getElementById('checkoutMessage');
    var submitButton = document.getElementById('placeOrderButton');
    var qrDialog = document.getElementById('qrphPaymentDialog');
    var paymentPollTimer = null;
    var paymentRequestInFlight = false;
    var catalog = config.customizationCatalog || {};
    var addonCatalog = catalog.addons || {
        addon_extra_shot: { label: 'Extra Shot', price: 25 },
        addon_vanilla: { label: 'Vanilla Syrup', price: 15 },
        addon_caramel: { label: 'Caramel Sauce', price: 15 },
        addon_whipped_cream: { label: 'Whipped Cream', price: 20 },
        addon_soy_milk: { label: 'Soy Milk', price: 20 },
        addon_almond_milk: { label: 'Almond Milk', price: 25 }
    };
    var cart = readCart();

    function readCart() {
        try {
            var value = JSON.parse(localStorage.getItem(storageKey) || '[]');
            return Array.isArray(value) ? value.filter(function (item) {
                return item && Number.isInteger(Number(item.id)) && Number(item.id) > 0
                    && Number.isInteger(Number(item.qty)) && Number(item.qty) > 0;
            }) : [];
        } catch (error) {
            return [];
        }
    }

    function currency(value) {
        return '₱' + (Number(value) || 0).toFixed(2);
    }

    function variationLabel(item) {
        var parts = [];
        if (item.size) {
            parts.push(item.size, item.temperature, item.sugar + ' sugar', item.ice + ' ice');
        }
        var addons = Array.isArray(item.addons) ? item.addons : [];
        var addonDescriptions = addons.filter(function (addon) {
            return addon && typeof addon.id === 'string' && Number(addon.qty) > 0;
        }).map(function (addon) {
            var meta = addonCatalog[addon.id];
            var qty = Number(addon.qty) || 1;
            if (!meta) return addon.id + (qty > 1 ? ' ×' + qty : '');
            return (qty > 1 ? meta.label + ' ×' + qty : meta.label) + ' (+' + currency(Number(meta.price) * qty) + ')';
        });
        if (addonDescriptions.length) {
            parts.push('Add-ons: ' + addonDescriptions.join(', '));
        }
        if (item.instructions) {
            parts.push('Note: ' + String(item.instructions));
        }
        return parts.join(' · ');
    }

    function renderSummary() {
        if (!itemsContainer) return;
        itemsContainer.replaceChildren();
        var total = 0;
        cart.forEach(function (item) {
            var row = document.createElement('div');
            row.className = 'customer-checkout-item';
            var name = document.createElement('strong');
            name.textContent = String(item.name || 'Menu item') + ' × ' + Number(item.qty);
            var price = document.createElement('strong');
            price.className = 'customer-checkout-item-price';
            var lineAmount = (Number(item.unitPrice) || 0) * Number(item.qty);
            price.textContent = currency(lineAmount);
            row.append(name, price);
            var details = document.createElement('small');
            details.textContent = variationLabel(item);
            row.appendChild(details);
            itemsContainer.appendChild(row);
            total += lineAmount;
        });
        if (totalElement) totalElement.textContent = currency(total);
        if (emptyState) emptyState.hidden = cart.length > 0;
        if (submitButton) submitButton.disabled = cart.length === 0;
    }

    function showMessage(text) {
        if (!message) return;
        message.textContent = text;
        message.hidden = false;
        message.focus?.();
    }

    function showQrphPayment(payment) {
        var qrCode = document.getElementById('qrphCode');
        var qrStatus = document.getElementById('qrphStatus');
        var paymentLink = document.getElementById('qrphPaymentLink');
        qrCode.replaceChildren();
        document.getElementById('qrphTotal').textContent = currency(payment.total);
        document.getElementById('qrphOrderNumber').textContent = 'Order ' + String(payment.order_number || '');
        paymentLink.href = payment.payment_url;
        paymentLink.hidden = false;
        document.getElementById('qrphRetryButton').hidden = true;
        qrStatus.textContent = 'Waiting for payment confirmation from Maya…';
        document.querySelectorAll('input[name="payment_method"]').forEach(function (input) {
            input.disabled = true;
        });
        submitButton.disabled = true;
        submitButton.textContent = 'QRPh payment pending';

        if (typeof QRCode === 'function' && typeof payment.qr_code_body === 'string') {
            try {
                new QRCode(qrCode, {
                    text: payment.qr_code_body,
                    width: 240,
                    height: 240,
                    colorDark: '#26170f',
                    colorLight: '#ffffff',
                    correctLevel: QRCode.CorrectLevel.M
                });
            } catch (error) {
                console.error('Could not render the QRPh payment code.', error);
                qrStatus.textContent = 'The QR code could not be displayed. Use the Maya payment page below.';
            }
        } else {
            qrStatus.textContent = 'The QR code could not be displayed. Use the Maya payment page below.';
        }

        qrDialog.showModal();
        if (paymentPollTimer) clearInterval(paymentPollTimer);
        checkQrphPayment(payment.order_id);
        paymentPollTimer = setInterval(function () {
            checkQrphPayment(payment.order_id);
        }, 10000);
    }

    async function checkQrphPayment(orderId) {
        if (paymentRequestInFlight) return;
        paymentRequestInFlight = true;
        var qrStatus = document.getElementById('qrphStatus');
        try {
            var response = await fetch((config.baseUrl || '') + '/order/checkout.php?action=payment_status&order_id=' + encodeURIComponent(orderId), {
                credentials: 'same-origin',
                headers: { 'Accept': 'application/json' }
            });
            var payment = await response.json();
            if (!response.ok || !payment.success) {
                throw new Error(payment.error || 'Unable to verify payment status.');
            }
            if (payment.payment_status === 'paid') {
                if (paymentPollTimer) clearInterval(paymentPollTimer);
                paymentPollTimer = null;
                localStorage.removeItem(storageKey);
                window.location.assign((config.baseUrl || '') + '/order/confirmation.php');
            } else if (payment.payment_status === 'failed') {
                if (paymentPollTimer) clearInterval(paymentPollTimer);
                paymentPollTimer = null;
                qrStatus.textContent = 'This QRPh payment was not completed. You can try placing the order again.';
                document.getElementById('qrphPaymentLink').hidden = true;
                document.getElementById('qrphRetryButton').hidden = false;
            }
        } catch (error) {
            console.error('Could not check QRPh payment status.', error);
            qrStatus.textContent = 'Still waiting for Maya payment confirmation. Keep this page open or use the Maya payment page.';
        } finally {
            paymentRequestInFlight = false;
        }
    }

    document.querySelectorAll('input[name="payment_method"]').forEach(function (input) {
        input.addEventListener('change', function () {
            document.querySelectorAll('.customer-payment-choice').forEach(function (choice) {
                choice.classList.toggle('is-selected', choice.contains(input) && input.checked);
            });
        });
    });

    qrDialog?.addEventListener('cancel', function (event) {
        event.preventDefault();
    });

    document.getElementById('qrphRetryButton')?.addEventListener('click', function () {
        window.location.reload();
    });

    form?.addEventListener('submit', async function (event) {
        event.preventDefault();
        message.hidden = true;
        if (!cart.length) {
            showMessage('Your cart is empty. Return to the menu and add items before checkout.');
            return;
        }

        var paymentMethod = document.querySelector('input[name="payment_method"]:checked')?.value || '';
        submitButton.disabled = true;
        submitButton.textContent = 'Placing order…';
        try {
            var response = await fetch((config.baseUrl || '') + '/order/checkout.php', {
                method: 'POST',
                credentials: 'same-origin',
                headers: { 'Content-Type': 'application/json', 'Accept': 'application/json' },
                body: JSON.stringify({
                    csrf_token: document.getElementById('csrfToken').value,
                    submission_nonce: document.getElementById('submissionNonce').value,
                    payment_method: paymentMethod,
                    items: cart.map(function (item) {
                        return {
                            id: Number(item.id),
                            qty: Number(item.qty),
                            size: item.size,
                            temperature: item.temperature,
                            sugar: item.sugar,
                            ice: item.ice,
                            addons: Array.isArray(item.addons) ? item.addons : [],
                            instructions: typeof item.instructions === 'string' ? item.instructions : ''
                        };
                    })
                })
            });
            var result = await response.json();
            if (!response.ok || !result.success) {
                throw new Error(result.error || 'Unable to place your order. Please try again.');
            }
            if (result.payment_pending && result.payment_method === 'qrph') {
                showQrphPayment(result);
                return;
            }
            if (result.payment_pending && result.payment_method === 'maya' && result.payment_url) {
                localStorage.removeItem(storageKey);
                submitButton.textContent = 'Continuing to Maya…';
                window.location.assign(result.payment_url);
                return;
            }
            if (!result.confirmation_url) {
                throw new Error('The order was saved but the confirmation page could not be opened.');
            }
            localStorage.removeItem(storageKey);
            window.location.assign(result.confirmation_url);
        } catch (error) {
            showMessage(error.message || 'Unable to reach the ordering service. Please try again.');
            submitButton.disabled = false;
            submitButton.textContent = 'Place order';
        }
    });

    renderSummary();
})();
