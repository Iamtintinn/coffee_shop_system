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
    var drinkAddonsSection = document.getElementById('drinkAddonsSection');
    var addonsGrid = document.getElementById('dialogAddonsGrid');
    var summaryAddonsRow = document.getElementById('dialogSummaryAddonsRow');
    var dialogQtyMinus = document.getElementById('dialogQtyMinus');
    var dialogQtyPlus = document.getElementById('dialogQtyPlus');
    var dialogQtyValue = document.getElementById('dialogQtyValue');
    var productInstructions = document.getElementById('productInstructions');
    var confirmAddButton = document.getElementById('confirmAddProduct');
    var catalog = config.customizationCatalog || {};
    var sizeCatalog = catalog.sizes || {
        small: { label: 'Small', price: 0 },
        medium: { label: 'Medium', price: 15 },
        large: { label: 'Large', price: 25 }
    };
    var addonCatalog = catalog.addons || {
        addon_extra_shot: { label: 'Extra Shot', price: 25 },
        addon_vanilla: { label: 'Vanilla Syrup', price: 15 },
        addon_caramel: { label: 'Caramel Sauce', price: 15 },
        addon_whipped_cream: { label: 'Whipped Cream', price: 20 },
        addon_soy_milk: { label: 'Soy Milk', price: 20 },
        addon_almond_milk: { label: 'Almond Milk', price: 25 }
    };
    var selectedProduct = null;
    var dialogQty = 1;
    var lastAddedProductName = '';
    var cart = readCart();

    function normalizeAddons(addons) {
        var counts = {};
        (Array.isArray(addons) ? addons : []).forEach(function (addon) {
            var id = typeof addon === 'string' ? addon : (addon && addon.id);
            var qty = typeof addon === 'string' ? 1 : Math.max(0, Math.min(99, parseInt(addon && addon.qty, 10) || 0));
            if (typeof id === 'string' && Object.prototype.hasOwnProperty.call(addonCatalog, id) && qty > 0) {
                counts[id] = Math.min(99, (counts[id] || 0) + qty);
            }
        });
        return Object.keys(addonCatalog).filter(function (id) {
            return counts[id] > 0;
        }).map(function (id) {
            return { id: id, qty: counts[id] };
        });
    }

    function computeAddonTotal(addons) {
        return normalizeAddons(addons).reduce(function (sum, addon) {
            var meta = addonCatalog[addon.id];
            return sum + (meta ? Number(meta.price) * addon.qty : 0);
        }, 0);
    }

    function readCart() {
        try {
            var saved = JSON.parse(localStorage.getItem(cartStorageKey) || '[]');
            if (!Array.isArray(saved)) return [];
            return saved.filter(function (item) {
                return item && Number.isInteger(Number(item.id)) && Number(item.id) > 0
                    && Number.isInteger(Number(item.qty)) && Number(item.qty) > 0;
            }).map(function (item) {
                var basePrice = Math.max(0, Number(item.basePrice) || 0);
                var drink = isDrink(String(item.category || '')) || Boolean(item.size);
                var size = drink && item.size && Object.prototype.hasOwnProperty.call(sizeCatalog, item.size) ? item.size : (drink ? 'small' : null);
                var sizePrice = drink && size && sizeCatalog[size] ? Number(sizeCatalog[size].price) || 0 : 0;
                var addons = drink ? normalizeAddons(item.addons) : [];
                var addonTotal = drink ? computeAddonTotal(addons) : 0;
                var computedUnitPrice = Math.round((basePrice + sizePrice + addonTotal) * 100) / 100;
                return {
                    id: Number(item.id),
                    name: String(item.name || '').slice(0, 100),
                    category: String(item.category || '').slice(0, 100),
                    image: safeImage(item.image),
                    basePrice: basePrice,
                    unitPrice: basePrice > 0 ? computedUnitPrice : Math.max(0, Number(item.unitPrice) || 0),
                    qty: Math.min(50, Number(item.qty)),
                    size: size,
                    temperature: drink ? (item.temperature || 'hot') : null,
                    sugar: drink ? (item.sugar || '50%') : null,
                    ice: drink ? (item.ice || 'regular') : null,
                    addons: addons,
                    instructions: typeof item.instructions === 'string' ? item.instructions.trim().slice(0, 1000) : ''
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

    function describeAddons(addons) {
        return normalizeAddons(addons).map(function (addon) {
            var meta = addonCatalog[addon.id];
            if (!meta) return addon.id;
            var lineAddonPrice = Number(meta.price) * addon.qty;
            return (addon.qty > 1 ? meta.label + ' ×' + addon.qty : meta.label) + ' (+' + money(lineAddonPrice) + ')';
        });
    }

    function optionSummary(item) {
        var parts = [];
        if (item.size) {
            parts.push(item.size.charAt(0).toUpperCase() + item.size.slice(1), item.temperature, item.sugar + ' sugar', item.ice + ' ice');
        }
        var addonDescriptions = describeAddons(item.addons);
        if (addonDescriptions.length) {
            parts.push('Add-ons: ' + addonDescriptions.join(', '));
        }
        if (item.instructions) {
            parts.push('Note: ' + item.instructions);
        }
        return parts.join(' · ');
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

    function setAddonCardQuantity(card, quantity) {
        if (!card) return;
        var safeQty = Math.max(0, Math.min(99, quantity));
        card.dataset.addonQty = String(safeQty);
        card.classList.toggle('is-active', safeQty > 0);
        var valueEl = card.querySelector('[data-addon-qty-value]');
        if (valueEl) valueEl.textContent = String(safeQty);
        var minusBtn = card.querySelector('[data-addon-step="-1"]');
        var plusBtn = card.querySelector('[data-addon-step="1"]');
        if (minusBtn) minusBtn.disabled = safeQty === 0;
        if (plusBtn) plusBtn.disabled = safeQty === 99;
    }

    function collectDialogAddons() {
        var selected = [];
        if (!addonsGrid) return selected;
        addonsGrid.querySelectorAll('[data-addon-card]').forEach(function (card) {
            var qty = parseInt(card.dataset.addonQty || '0', 10) || 0;
            if (qty > 0 && card.dataset.addonId) {
                selected.push({ id: card.dataset.addonId, qty: qty });
            }
        });
        return normalizeAddons(selected);
    }

    function updateDialogPricing() {
        if (!selectedProduct) return;
        var drink = isDrink(selectedProduct.category);
        var size = drink ? document.getElementById('drinkSize').value : null;
        var sizePrice = drink && size && sizeCatalog[size] ? Number(sizeCatalog[size].price) || 0 : 0;
        var addons = drink ? collectDialogAddons() : [];
        var addonPerUnit = drink ? computeAddonTotal(addons) : 0;
        var unitBasePlusSize = selectedProduct.basePrice + sizePrice;
        var unitPrice = Math.round((unitBasePlusSize + addonPerUnit) * 100) / 100;
        var baseLineSubtotal = unitBasePlusSize * dialogQty;
        var addonsLineTotal = addonPerUnit * dialogQty;
        var grandTotal = unitPrice * dialogQty;

        document.getElementById('dialogProductPrice').textContent = money(unitPrice) + (dialogQty > 1 ? ' each' : '');
        var baseNote = document.getElementById('dialogProductBaseNote');
        if (baseNote) {
            baseNote.textContent = (sizePrice > 0 || addonPerUnit > 0)
                ? 'Base ' + money(selectedProduct.basePrice) + (sizePrice > 0 ? ' + Size ' + money(sizePrice) : '') + (addonPerUnit > 0 ? ' + Add-ons ' + money(addonPerUnit) : '')
                : 'Base price';
        }

        if (dialogQtyValue) dialogQtyValue.textContent = String(dialogQty);
        if (dialogQtyMinus) dialogQtyMinus.disabled = dialogQty <= 1;
        if (dialogQtyPlus) dialogQtyPlus.disabled = dialogQty >= 50;

        document.getElementById('dialogSummaryBase').textContent = money(baseLineSubtotal);
        document.getElementById('dialogSummaryAddons').textContent = money(addonsLineTotal);
        document.getElementById('dialogSummaryQty').textContent = String(dialogQty);
        document.getElementById('dialogSummaryTotal').textContent = money(grandTotal);
        if (confirmAddButton) {
            confirmAddButton.textContent = 'Add to cart · ' + money(grandTotal);
        }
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
        dialogQty = 1;
        var drink = isDrink(selectedProduct.category);
        document.getElementById('productDialogKicker').textContent = drink ? 'Make it yours' : 'Made fresh for you';
        document.getElementById('productDialogTitle').textContent = drink ? 'Customize your drink' : 'Customize your order';
        document.getElementById('dialogProductName').textContent = selectedProduct.name;
        document.getElementById('dialogProductImage').src = selectedProduct.image;
        document.getElementById('dialogProductImage').alt = selectedProduct.name;
        drinkVariations.hidden = !drink;
        if (drinkAddonsSection) drinkAddonsSection.hidden = !drink;
        if (summaryAddonsRow) summaryAddonsRow.hidden = !drink;
        document.getElementById('drinkSize').value = 'small';
        document.getElementById('drinkTemperature').value = 'hot';
        document.getElementById('drinkSugar').value = '50%';
        document.getElementById('drinkIce').value = 'regular';
        if (addonsGrid) {
            addonsGrid.querySelectorAll('[data-addon-card]').forEach(function (card) {
                setAddonCardQuantity(card, 0);
            });
        }
        if (productInstructions) productInstructions.value = '';
        updateDialogPricing();
        productDialog.showModal();
    }

    document.querySelectorAll('[data-add-product]:not(:disabled)').forEach(function (button) {
        button.addEventListener('click', function () { openProduct(button); });
    });

    document.getElementById('drinkSize')?.addEventListener('change', updateDialogPricing);

    addonsGrid?.addEventListener('click', function (event) {
        var stepButton = event.target.closest('[data-addon-step]');
        if (!stepButton) return;
        var card = stepButton.closest('[data-addon-card]');
        if (!card) return;
        var delta = parseInt(stepButton.dataset.addonStep || '0', 10) || 0;
        var current = parseInt(card.dataset.addonQty || '0', 10) || 0;
        setAddonCardQuantity(card, current + delta);
        updateDialogPricing();
    });

    dialogQtyMinus?.addEventListener('click', function () {
        dialogQty = Math.max(1, dialogQty - 1);
        updateDialogPricing();
    });

    dialogQtyPlus?.addEventListener('click', function () {
        dialogQty = Math.min(50, dialogQty + 1);
        updateDialogPricing();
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
        var sizePrice = drink && size && sizeCatalog[size] ? Number(sizeCatalog[size].price) || 0 : 0;
        var addons = drink ? collectDialogAddons() : [];
        var addonTotal = drink ? computeAddonTotal(addons) : 0;
        var instructions = productInstructions ? productInstructions.value.trim().slice(0, 1000) : '';
        var unitPrice = Math.round((selectedProduct.basePrice + sizePrice + addonTotal) * 100) / 100;
        var variation = {
            size: size,
            temperature: drink ? document.getElementById('drinkTemperature').value : null,
            sugar: drink ? document.getElementById('drinkSugar').value : null,
            ice: drink ? document.getElementById('drinkIce').value : null,
            addons: addons,
            instructions: instructions
        };
        var addonSignature = JSON.stringify(variation.addons);
        var existing = cart.find(function (item) {
            return item.id === selectedProduct.id
                && item.size === variation.size
                && item.temperature === variation.temperature
                && item.sugar === variation.sugar
                && item.ice === variation.ice
                && (item.instructions || '') === variation.instructions
                && JSON.stringify(normalizeAddons(item.addons)) === addonSignature;
        });

        if (existing) {
            existing.qty = Math.min(50, existing.qty + dialogQty);
        } else {
            cart.push({
                id: selectedProduct.id,
                name: selectedProduct.name,
                category: selectedProduct.category,
                image: selectedProduct.image,
                basePrice: selectedProduct.basePrice,
                unitPrice: unitPrice,
                qty: dialogQty,
                size: variation.size,
                temperature: variation.temperature,
                sugar: variation.sugar,
                ice: variation.ice,
                addons: variation.addons,
                instructions: variation.instructions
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
