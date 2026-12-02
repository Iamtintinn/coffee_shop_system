(function () {
    'use strict';

    var config = window.customerOrderConfig || {};
    var cartStorageKey = 'brewBeanCustomerCartV1';
    var searchInput = document.getElementById('menuSearch');
    var clearButton = document.getElementById('menuSearchClear');
    var resultsLabel = document.getElementById('menuResults');
    var emptyState = document.getElementById('menuNoResults');
    var cards = Array.prototype.slice.call(document.querySelectorAll('[data-product-card]'));
    var sections = Array.prototype.slice.call(document.querySelectorAll('[data-menu-section]'));
    var categoryButtons = Array.prototype.slice.call(document.querySelectorAll('[data-category-filter]'));

    function normalize(value) {
        return String(value || '').toLocaleLowerCase().replace(/\s+/g, ' ').trim();
    }

    if (searchInput && cards.length) {
        var activeCategory = 'all';
        var totalItems = cards.length;

        function updateResults(visibleCount) {
            if (resultsLabel) {
                resultsLabel.textContent = visibleCount === totalItems
                    ? 'Showing ' + totalItems + (totalItems === 1 ? ' item' : ' items')
                    : 'Showing ' + visibleCount + ' of ' + totalItems + ' items';
            }

            if (emptyState) {
                emptyState.hidden = visibleCount !== 0;
            }

            if (clearButton) {
                clearButton.hidden = searchInput.value === '';
            }
        }

        function filterMenu() {
            var query = normalize(searchInput.value);
            var visibleCount = 0;

            cards.forEach(function (card) {
                var matchesCategory = activeCategory === 'all' || card.getAttribute('data-category') === activeCategory;
                var matchesSearch = query === '' || normalize(card.getAttribute('data-search')).indexOf(query) !== -1;
                var isVisible = matchesCategory && matchesSearch;
                card.hidden = !isVisible;
                if (isVisible) visibleCount++;
            });

            sections.forEach(function (section) {
                section.hidden = section.querySelectorAll('[data-product-card]:not([hidden])').length === 0;
            });
            updateResults(visibleCount);
        }

        categoryButtons.forEach(function (button) {
            button.addEventListener('click', function () {
                activeCategory = button.getAttribute('data-category-filter') || 'all';
                categoryButtons.forEach(function (item) {
                    var isActive = item === button;
                    item.classList.toggle('is-active', isActive);
                    item.setAttribute('aria-pressed', isActive ? 'true' : 'false');
                });
                filterMenu();
            });
        });

        searchInput.addEventListener('input', filterMenu);
        if (clearButton) {
            clearButton.addEventListener('click', function () {
                searchInput.value = '';
                searchInput.focus();
                filterMenu();
            });
        }
        filterMenu();
    }

    var productDialog = document.getElementById('productDialog');
    var cartDialog = document.getElementById('cartDialog');
    var cartItemsContainer = document.getElementById('cartItems');
    var cartEmpty = document.getElementById('cartEmpty');
    var cartCount = document.getElementById('cartCount');
    var cartSubtotal = document.getElementById('cartSubtotal');
    var checkoutLink = document.getElementById('checkoutLink');
    var cartBar = document.getElementById('customerCartBar');
    var cartBarMessage = document.getElementById('cartBarMessage');
    var cartBarCount = document.getElementById('cartBarCount');
    var cartBarSubtotal = document.getElementById('cartBarSubtotal');
    var checkoutBarLink = document.getElementById('checkoutBarLink');
    var drinkVariations = document.getElementById('drinkVariations');
    var selectedProduct = null;
    var lastAddedProductName = '';
    var cart = readCart();

    function readCart() {
        try {
            var saved = JSON.parse(localStorage.getItem(cartStorageKey) || '[]');
            if (!Array.isArray(saved)) return [];
            return saved.filter(function (item) {
                return item && Number.isInteger(Number(item.id)) && Number(item.id) > 0
                    && Number.isInteger(Number(item.qty)) && Number(item.qty) > 0;
            }).map(function (item) {
                return {
                    id: Number(item.id),
                    name: String(item.name || '').slice(0, 100),
                    category: String(item.category || '').slice(0, 100),
                    image: safeImage(item.image),
                    basePrice: Math.max(0, Number(item.basePrice) || 0),
                    unitPrice: Math.max(0, Number(item.unitPrice) || 0),
                    qty: Math.min(50, Number(item.qty)),
                    size: item.size || null,
                    temperature: item.temperature || null,
                    sugar: item.sugar || null,
                    ice: item.ice || null
                };
            });
        } catch (error) {
            return [];
        }
    }

    function safeImage(value) {
        var fallback = (config.baseUrl || '') + '/assets/images/americano.jpeg';
        if (typeof value !== 'string' || value === '') return fallback;
        try {
            var parsed = new URL(value, window.location.origin);
            if (parsed.origin !== window.location.origin) return fallback;
            return parsed.href;
        } catch (error) {
            return fallback;
        }
    }

    function saveCart() {
        try {
            localStorage.setItem(cartStorageKey, JSON.stringify(cart));
        } catch (error) {
            var status = document.getElementById('cartStatus');
            if (status) status.textContent = 'Your browser could not save the cart. Please check available storage and try again.';
        }
        renderCart();
    }

    function money(value) {
        return '₱' + (Number(value) || 0).toFixed(2);
    }

    function optionSummary(item) {
        if (!item.size) return '';
        return [item.size.charAt(0).toUpperCase() + item.size.slice(1), item.temperature, item.sugar + ' sugar', item.ice + ' ice'].join(' · ');
    }

    function renderCart() {
        if (!cartItemsContainer) return;
        cartItemsContainer.replaceChildren();
        var totalQty = 0;
        var subtotal = 0;

        cart.forEach(function (item, index) {
            totalQty += item.qty;
            subtotal += item.qty * item.unitPrice;

            var row = document.createElement('article');
            row.className = 'customer-cart-item';
            var image = document.createElement('img');
            image.src = safeImage(item.image);
            image.alt = '';
            image.loading = 'lazy';

            var main = document.createElement('div');
            main.className = 'customer-cart-item-main';
            var name = document.createElement('strong');
            name.textContent = item.name;
            main.appendChild(name);
            if (optionSummary(item)) {
                var options = document.createElement('small');
                options.textContent = optionSummary(item);
                main.appendChild(options);
            }

            var controls = document.createElement('div');
            controls.className = 'customer-cart-item-controls';
            controls.appendChild(cartActionButton('−', 'decrease', index, 'Decrease quantity'));
            var quantity = document.createElement('span');
            quantity.textContent = String(item.qty);
            controls.appendChild(quantity);
            controls.appendChild(cartActionButton('+', 'increase', index, 'Increase quantity'));
            controls.appendChild(cartActionButton('Remove', 'remove', index, 'Remove item', 'customer-cart-remove'));
            main.appendChild(controls);

            var price = document.createElement('span');
            price.className = 'customer-cart-item-price';
            price.textContent = money(item.unitPrice * item.qty);
            row.append(image, main, price);
            cartItemsContainer.appendChild(row);
        });

        if (cartCount) cartCount.textContent = String(totalQty);
        if (cartSubtotal) cartSubtotal.textContent = money(subtotal);
        if (cartEmpty) cartEmpty.hidden = cart.length !== 0;
        if (cartBar) cartBar.hidden = cart.length === 0;
        if (cartBarMessage) cartBarMessage.textContent = lastAddedProductName
            ? lastAddedProductName + ' added to cart'
            : 'Your cart is ready';
        if (cartBarCount) cartBarCount.textContent = totalQty + (totalQty === 1 ? ' item' : ' items');
        if (cartBarSubtotal) cartBarSubtotal.textContent = money(subtotal);
        document.body.classList.toggle('has-customer-cart', cart.length > 0);

        [checkoutLink, checkoutBarLink].forEach(function (link) {
            if (!link) return;
            link.setAttribute('aria-disabled', cart.length === 0 ? 'true' : 'false');
            link.tabIndex = cart.length === 0 ? -1 : 0;
        });
    }

    function cartActionButton(label, action, index, accessibleLabel, className) {
        var button = document.createElement('button');
        button.type = 'button';
        button.textContent = label;
        button.dataset.cartAction = action;
        button.dataset.cartIndex = String(index);
        button.setAttribute('aria-label', accessibleLabel);
        if (className) button.className = className;
        return button;
    }

    function isDrink(category) {
        return /coffee|tea|drink|beverage|refresh|frappe|juice|smoothie|soda|lemonade/i.test(category);
    }

    function openProduct(button) {
        if (!productDialog) return;
        selectedProduct = {
            id: Number(button.dataset.productId),
            name: button.dataset.productName || '',
            category: button.dataset.productCategory || '',
            basePrice: Number(button.dataset.productPrice) || 0,
            image: safeImage(button.dataset.productImage)
        };
        document.getElementById('dialogProductName').textContent = selectedProduct.name;
        document.getElementById('dialogProductImage').src = selectedProduct.image;
        document.getElementById('dialogProductImage').alt = selectedProduct.name;
        document.getElementById('dialogProductPrice').textContent = money(selectedProduct.basePrice);
        drinkVariations.hidden = !isDrink(selectedProduct.category);
        document.getElementById('drinkSize').value = 'small';
        document.getElementById('drinkTemperature').value = 'hot';
        document.getElementById('drinkSugar').value = '50%';
        document.getElementById('drinkIce').value = 'regular';
        productDialog.showModal();
    }

    document.querySelectorAll('[data-add-product]:not(:disabled)').forEach(function (button) {
        button.addEventListener('click', function () { openProduct(button); });
    });

    var openCartButton = document.getElementById('openCart');
    if (openCartButton && cartDialog) openCartButton.addEventListener('click', function () { cartDialog.showModal(); });
    document.getElementById('openCartFromBar')?.addEventListener('click', function () {
        cartDialog?.showModal();
    });

    document.getElementById('cancelProduct')?.addEventListener('click', function () {
        productDialog?.close();
    });

    document.getElementById('confirmAddProduct')?.addEventListener('click', function () {
        if (!selectedProduct) return;
        var drink = isDrink(selectedProduct.category);
        var size = drink ? document.getElementById('drinkSize').value : null;
        var sizePrice = size === 'medium' ? 15 : size === 'large' ? 25 : 0;
        var variation = {
            size: size,
            temperature: drink ? document.getElementById('drinkTemperature').value : null,
            sugar: drink ? document.getElementById('drinkSugar').value : null,
            ice: drink ? document.getElementById('drinkIce').value : null
        };
        var existing = cart.find(function (item) {
            return item.id === selectedProduct.id
                && item.size === variation.size
                && item.temperature === variation.temperature
                && item.sugar === variation.sugar
                && item.ice === variation.ice;
        });

        if (existing) {
            existing.qty = Math.min(50, existing.qty + 1);
        } else {
            cart.push({
                id: selectedProduct.id,
                name: selectedProduct.name,
                category: selectedProduct.category,
                image: selectedProduct.image,
                basePrice: selectedProduct.basePrice,
                unitPrice: selectedProduct.basePrice + sizePrice,
                qty: 1,
                size: variation.size,
                temperature: variation.temperature,
                sugar: variation.sugar,
                ice: variation.ice
            });
        }
        lastAddedProductName = selectedProduct.name;
        saveCart();
        productDialog.close();
    });

    cartItemsContainer?.addEventListener('click', function (event) {
        var button = event.target.closest('[data-cart-action]');
        if (!button) return;
        var index = Number(button.dataset.cartIndex);
        var item = cart[index];
        if (!item) return;
        if (button.dataset.cartAction === 'increase') item.qty = Math.min(50, item.qty + 1);
        if (button.dataset.cartAction === 'decrease') item.qty--;
        if (button.dataset.cartAction === 'remove' || item.qty <= 0) cart.splice(index, 1);
        saveCart();
    });

    document.querySelectorAll('[data-close-dialog]').forEach(function (button) {
        button.addEventListener('click', function () {
            document.getElementById(button.dataset.closeDialog)?.close();
        });
    });

    [checkoutLink, checkoutBarLink].forEach(function (link) {
        link?.addEventListener('click', function (event) {
            if (cart.length === 0) event.preventDefault();
        });
    });

    window.addEventListener('storage', function (event) {
        if (event.key === cartStorageKey) {
            cart = readCart();
            renderCart();
        }
    });

    renderCart();
})();
