<?php
require_once __DIR__ . '/../config/session.php';
require_once __DIR__ . '/../config/constants.php';
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/customer_menu.php';

header('X-Robots-Tag: noindex, nofollow');
header('Cache-Control: no-store, private');

$qrCode = isset($_GET['c']) && is_string($_GET['c']) ? $_GET['c'] : '';
$qrToken = isset($_GET['t']) && is_string($_GET['t']) ? $_GET['t'] : '';

if ($qrCode !== '') {
    if (!qrAccessRateLimit('entry', 15, 300)) {
        qrAccessDeny('Too many attempts. Please wait a few minutes and scan the official Brew & Bean QR code again.');
    }
    if (qrAccessValidateCode($qrCode) === null) {
        qrAccessDeny('This QR code is inactive or has expired. Please ask our team for the current Brew & Bean menu QR code.');
    }
    qrAccessCreateSession();
    header('Location: ' . BASE_URL . '/order/', true, 303);
    exit;
}

if ($qrToken !== '') {
    if (!qrAccessRateLimit('entry', 15, 300)) {
        qrAccessDeny('Too many attempts. Please wait a few minutes and scan the official Brew & Bean QR code again.');
    }
    $qrPayload = qrAccessValidateToken($qrToken);
    if ($qrPayload === null) {
        qrAccessDeny('This menu link is invalid or has expired. Please scan the official Brew & Bean QR code to continue.');
    }
    qrAccessCreateSession();
    header('Location: ' . BASE_URL . '/order/', true, 303);
    exit;
}

if (!qrAccessSessionValid()) {
    qrAccessDeny('Your menu session has expired. Please scan the QR code again.');
}

$csrfToken = $_SESSION['customer_order_csrf'] ?? '';
if (!is_string($csrfToken) || strlen($csrfToken) !== 64) {
    $csrfToken = bin2hex(random_bytes(32));
    $_SESSION['customer_order_csrf'] = $csrfToken;
}

$loadError = '';
$products = [];

try {
    $stmt = $pdo->query("
        SELECT p.product_id, p.name, p.description, p.price, p.image, p.status,
               COALESCE(NULLIF(c.name, ''), 'Other') AS category_name
        FROM products p
        LEFT JOIN categories c ON p.category_id = c.category_id
        ORDER BY category_name ASC, p.name ASC
    ");
    $products = $stmt->fetchAll();
} catch (Throwable $e) {
    error_log('Customer menu product load error: ' . $e->getMessage());
    $loadError = 'The menu is temporarily unavailable. Please ask our team for today’s selection.';
}

$groupedProducts = [];
$categoryCounts = [];

foreach ($products as $product) {
    $category = (string) ($product['category_name'] ?? 'Other');
    $groupedProducts[$category][] = $product;
    $categoryCounts[$category] = ($categoryCounts[$category] ?? 0) + 1;
}

$menuUrl = customerMenuBaseUrl();
$customizationCatalog = customerMenuCustomizationCatalog();
$availableProductCount = count(array_filter($products, static fn(array $product): bool => $product['status'] === 'available'));
$categoryCount = count($categoryCounts);
$cssVersion = @filemtime(__DIR__ . '/../assets/css/customer-menu.css') ?: '1';
$orderCssVersion = @filemtime(__DIR__ . '/../assets/css/customer-order.css') ?: '1';
$jsVersion = @filemtime(__DIR__ . '/../assets/js/customer-menu.js') ?: '1';
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0, viewport-fit=cover">
    <meta name="theme-color" content="#2f1d13">
    <meta name="robots" content="noindex, nofollow">
    <meta name="description" content="Browse the Brew & Bean coffee menu. Explore our handcrafted drinks, milk tea, pastries, and desserts.">
    <title><?= htmlspecialchars(APP_NAME, ENT_QUOTES, 'UTF-8') ?> | Digital Menu</title>
<?php require __DIR__ . '/../includes/favicon.php'; ?>
    <link rel="canonical" href="<?= htmlspecialchars($menuUrl, ENT_QUOTES, 'UTF-8') ?>">
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Outfit:wght@400;500;600;700;800&family=Playfair+Display:ital,wght@0,600;0,700;1,600&family=Plus+Jakarta+Sans:wght@400;500;600;700;800&display=swap" rel="stylesheet">
    <link rel="stylesheet" href="<?= BASE_URL ?>/assets/css/customer-menu.css?v=<?= $cssVersion ?>">
    <link rel="stylesheet" href="<?= BASE_URL ?>/assets/css/customer-order.css?v=<?= $orderCssVersion ?>">
</head>
<body>
    <div class="menu-page">
        <header class="menu-hero">
            <div class="menu-hero-inner">
                <div class="menu-hero-top">
                    <a class="menu-brand" href="<?= htmlspecialchars($menuUrl, ENT_QUOTES, 'UTF-8') ?>" aria-label="<?= htmlspecialchars(APP_NAME, ENT_QUOTES, 'UTF-8') ?> digital menu">
                        <span class="menu-brand-mark">
                            <img src="<?= BASE_URL ?>/assets/images/brew-bean-logo.svg" alt="">
                        </span>
                        <span class="menu-brand-text">
                            <strong><?= htmlspecialchars(APP_NAME, ENT_QUOTES, 'UTF-8') ?></strong>
                            <small><?= htmlspecialchars(APP_TAGLINE, ENT_QUOTES, 'UTF-8') ?></small>
                        </span>
                    </a>
                    <span class="menu-status"><span aria-hidden="true"></span> Menu open</span>
                    <button type="button" class="customer-cart-trigger" id="openCart" aria-haspopup="dialog" aria-controls="cartDialog">
                        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><circle cx="9" cy="21" r="1"/><circle cx="20" cy="21" r="1"/><path d="M1 1h4l2.68 13.39a2 2 0 0 0 2 1.61h9.72a2 2 0 0 0 2-1.61L23 6H6"/></svg>
                        <span>Cart</span>
                        <span class="customer-cart-count" id="cartCount" aria-live="polite">0</span>
                    </button>
                </div>

                <div class="menu-hero-copy">
                    <span class="menu-eyebrow">Digital menu</span>
                    <h1>Crafted coffee,<br><em>made for you.</em></h1>
                    <p>Explore our handcrafted drinks and freshly baked favorites, prepared with care by the Brew & Bean team.</p>
                </div>

                <div class="menu-hero-meta">
                    <span><?= number_format($availableProductCount) ?> available <?= $availableProductCount === 1 ? 'item' : 'items' ?></span>
                    <span><?= number_format($categoryCount) ?> <?= $categoryCount === 1 ? 'category' : 'categories' ?></span>
                    <span>Prices in PHP</span>
                </div>
            </div>
        </header>

        <div class="menu-toolbar">
            <div class="menu-toolbar-inner">
                <label class="menu-search" for="menuSearch">
                    <span class="menu-search-icon" aria-hidden="true">
                        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><circle cx="11" cy="11" r="7"/><line x1="21" y1="21" x2="16.65" y2="16.65"/></svg>
                    </span>
                    <input type="search" id="menuSearch" placeholder="Search coffee, milk tea, pastries..." autocomplete="off" aria-label="Search the Brew & Bean menu">
                    <button type="button" class="menu-search-clear" id="menuSearchClear" aria-label="Clear search" hidden>
                        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round"><line x1="18" y1="6" x2="6" y2="18"/><line x1="6" y1="6" x2="18" y2="18"/></svg>
                    </button>
                </label>

                <div class="menu-category-scroll">
                    <div class="menu-categories" role="group" aria-label="Filter menu by category">
                        <button type="button" class="menu-category-chip is-active" data-category-filter="all" aria-pressed="true">
                            All <span><?= number_format(count($products)) ?></span>
                        </button>
                        <?php foreach ($categoryCounts as $category => $count): ?>
                            <button type="button" class="menu-category-chip" data-category-filter="<?= htmlspecialchars($category, ENT_QUOTES, 'UTF-8') ?>" aria-pressed="false">
                                <?= htmlspecialchars($category, ENT_QUOTES, 'UTF-8') ?> <span><?= number_format($count) ?></span>
                            </button>
                        <?php endforeach; ?>
                    </div>
                </div>

                <div class="menu-results-bar">
                    <span id="menuResults" aria-live="polite">Showing <?= number_format(count($products)) ?> <?= count($products) === 1 ? 'item' : 'items' ?></span>
                </div>
            </div>
        </div>

        <main class="menu-main" id="menuMain">
            <?php if ($loadError !== ''): ?>
                <div class="menu-message">
                    <span class="menu-message-icon" aria-hidden="true">
                        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><path d="M10.29 3.86 1.82 18a2 2 0 0 0 1.71 3h16.94a2 2 0 0 0 1.71-3L13.71 3.86a2 2 0 0 0-3.42 0z"/><line x1="12" y1="9" x2="12" y2="13"/><line x1="12" y1="17" x2="12.01" y2="17"/></svg>
                    </span>
                    <h2>Menu unavailable</h2>
                    <p><?= htmlspecialchars($loadError, ENT_QUOTES, 'UTF-8') ?></p>
                </div>
            <?php elseif (empty($products)): ?>
                <div class="menu-message">
                    <span class="menu-message-icon" aria-hidden="true">
                        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><path d="M18 8h1a4 4 0 0 1 0 8h-1"/><path d="M2 8h16v9a4 4 0 0 1-4 4H6a4 4 0 0 1-4-4V8z"/><line x1="6" y1="1" x2="6" y2="4"/><line x1="10" y1="1" x2="10" y2="4"/><line x1="14" y1="1" x2="14" y2="4"/></svg>
                    </span>
                    <h2>Fresh selections coming soon</h2>
                    <p>Our menu is being refreshed. Please ask our team for today’s available items.</p>
                </div>
            <?php else: ?>
                <div class="menu-no-results" id="menuNoResults" hidden>
                    <span class="menu-message-icon" aria-hidden="true">
                        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><circle cx="11" cy="11" r="7"/><line x1="21" y1="21" x2="16.65" y2="16.65"/></svg>
                    </span>
                    <h2>No matches found</h2>
                    <p>Try another search or choose a different category.</p>
                </div>

                <div class="menu-sections" id="menuSections">
                    <?php $sectionIndex = 0; foreach ($groupedProducts as $category => $categoryProducts): $sectionIndex++; ?>
                        <section class="menu-section" data-menu-section="<?= htmlspecialchars($category, ENT_QUOTES, 'UTF-8') ?>">
                            <div class="menu-section-head">
                                <div class="menu-section-title">
                                    <span class="menu-section-index"><?= str_pad((string) $sectionIndex, 2, '0', STR_PAD_LEFT) ?></span>
                                    <div>
                                        <h2><?= htmlspecialchars($category, ENT_QUOTES, 'UTF-8') ?></h2>
                                        <p><?= number_format(count($categoryProducts)) ?> <?= count($categoryProducts) === 1 ? 'item' : 'items' ?></p>
                                    </div>
                                </div>
                                <span class="menu-section-line" aria-hidden="true"></span>
                            </div>

                            <div class="product-grid">
                                <?php foreach ($categoryProducts as $product): ?>
                                    <?php
                                        $searchText = mb_strtolower(
                                            $product['name'] . ' ' . ($product['description'] ?? '') . ' ' . $category,
                                            'UTF-8'
                                        );
                                    ?>
                                    <article class="product-card" data-product-card data-category="<?= htmlspecialchars($category, ENT_QUOTES, 'UTF-8') ?>" data-search="<?= htmlspecialchars($searchText, ENT_QUOTES, 'UTF-8') ?>">
                                        <div class="product-media">
                                            <img src="<?= htmlspecialchars(customerMenuImage($product['image'] ?? null, (string) $product['name']), ENT_QUOTES, 'UTF-8') ?>" alt="<?= htmlspecialchars((string) $product['name'], ENT_QUOTES, 'UTF-8') ?>" loading="lazy" decoding="async">
                                            <span class="product-available <?= $product['status'] === 'available' ? '' : 'is-unavailable' ?>"><span aria-hidden="true"></span><?= $product['status'] === 'available' ? 'Available' : 'Unavailable' ?></span>
                                        </div>
                                        <div class="product-body">
                                            <div class="product-meta">
                                                <span class="product-category"><?= htmlspecialchars($category, ENT_QUOTES, 'UTF-8') ?></span>
                                                <span class="product-price"><?= htmlspecialchars(customerMenuPrice($product['price']), ENT_QUOTES, 'UTF-8') ?></span>
                                            </div>
                                            <h3><?= htmlspecialchars((string) $product['name'], ENT_QUOTES, 'UTF-8') ?></h3>
                                            <p><?= htmlspecialchars((string) ($product['description'] ?: 'A Brew & Bean favorite, crafted fresh for you.'), ENT_QUOTES, 'UTF-8') ?></p>
                                            <button
                                                type="button"
                                                class="product-add-button"
                                                data-add-product
                                                data-product-id="<?= (int) $product['product_id'] ?>"
                                                data-product-name="<?= htmlspecialchars((string) $product['name'], ENT_QUOTES, 'UTF-8') ?>"
                                                data-product-category="<?= htmlspecialchars($category, ENT_QUOTES, 'UTF-8') ?>"
                                                data-product-price="<?= htmlspecialchars((string) $product['price'], ENT_QUOTES, 'UTF-8') ?>"
                                                data-product-image="<?= htmlspecialchars(customerMenuImage($product['image'] ?? null, (string) $product['name']), ENT_QUOTES, 'UTF-8') ?>"
                                                <?= $product['status'] === 'available' ? '' : 'disabled' ?>>
                                                <?= $product['status'] === 'available' ? 'Customize &amp; add' : 'Unavailable' ?>
                                            </button>
                                        </div>
                                    </article>
                                <?php endforeach; ?>
                            </div>
                        </section>
                    <?php endforeach; ?>
                </div>
            <?php endif; ?>
        </main>

        <dialog class="customer-order-dialog" id="productDialog" aria-labelledby="productDialogTitle">
            <form method="dialog" class="customer-order-dialog-head">
                <div>
                    <span class="customer-order-kicker" id="productDialogKicker">Make it yours</span>
                    <h2 id="productDialogTitle">Customize your drink</h2>
                </div>
                <button type="submit" class="customer-dialog-close" aria-label="Close customization">&times;</button>
            </form>
            <div class="customer-product-dialog-content">
                <img id="dialogProductImage" src="" alt="">
                <div>
                    <strong id="dialogProductName"></strong>
                    <span id="dialogProductPrice"></span>
                    <small id="dialogProductBaseNote"></small>
                </div>
            </div>
            <div class="customer-variation-grid" id="drinkVariations">
                <label>Size
                    <select id="drinkSize">
                        <?php foreach ($customizationCatalog['sizes'] as $sizeKey => $sizeOption): ?>
                            <option value="<?= htmlspecialchars($sizeKey, ENT_QUOTES, 'UTF-8') ?>" data-price="<?= htmlspecialchars((string) $sizeOption['price'], ENT_QUOTES, 'UTF-8') ?>">
                                <?= htmlspecialchars($sizeOption['label'] . ($sizeOption['price'] > 0 ? ' (+₱' . number_format((float) $sizeOption['price'], 2) . ')' : ''), ENT_QUOTES, 'UTF-8') ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                </label>
                <label>Temperature
                    <select id="drinkTemperature">
                        <?php foreach ($customizationCatalog['temperatures'] as $tempKey => $tempLabel): ?>
                            <option value="<?= htmlspecialchars($tempKey, ENT_QUOTES, 'UTF-8') ?>"><?= htmlspecialchars($tempLabel, ENT_QUOTES, 'UTF-8') ?></option>
                        <?php endforeach; ?>
                    </select>
                </label>
                <label>Sugar
                    <select id="drinkSugar">
                        <?php foreach ($customizationCatalog['sugar_levels'] as $sugarLevel): ?>
                            <option value="<?= htmlspecialchars($sugarLevel, ENT_QUOTES, 'UTF-8') ?>"<?= $sugarLevel === '50%' ? ' selected' : '' ?>><?= htmlspecialchars($sugarLevel, ENT_QUOTES, 'UTF-8') ?></option>
                        <?php endforeach; ?>
                    </select>
                </label>
                <label>Ice
                    <select id="drinkIce">
                        <?php foreach ($customizationCatalog['ice_levels'] as $iceKey => $iceLabel): ?>
                            <option value="<?= htmlspecialchars($iceKey, ENT_QUOTES, 'UTF-8') ?>"<?= $iceKey === 'regular' ? ' selected' : '' ?>><?= htmlspecialchars($iceLabel, ENT_QUOTES, 'UTF-8') ?></option>
                        <?php endforeach; ?>
                    </select>
                </label>
            </div>
            <div class="customer-dialog-section" id="drinkAddonsSection">
                <div class="customer-dialog-section-head">
                    <span class="customer-dialog-label">Add-ons</span>
                    <small>Tap + to add extras to each cup</small>
                </div>
                <div class="customer-addons-grid" id="dialogAddonsGrid">
                    <?php foreach ($customizationCatalog['addons'] as $addonId => $addon): ?>
                        <div class="customer-addon-card" data-addon-card data-addon-id="<?= htmlspecialchars($addonId, ENT_QUOTES, 'UTF-8') ?>" data-addon-price="<?= htmlspecialchars((string) $addon['price'], ENT_QUOTES, 'UTF-8') ?>" data-addon-qty="0">
                            <div class="customer-addon-info">
                                <span class="customer-addon-name"><?= htmlspecialchars($addon['label'], ENT_QUOTES, 'UTF-8') ?></span>
                                <span class="customer-addon-price">+₱<?= number_format((float) $addon['price'], 2) ?></span>
                            </div>
                            <div class="customer-stepper" role="group" aria-label="<?= htmlspecialchars($addon['label'], ENT_QUOTES, 'UTF-8') ?> quantity">
                                <button type="button" data-addon-step="-1" aria-label="Remove one <?= htmlspecialchars($addon['label'], ENT_QUOTES, 'UTF-8') ?>" disabled>&minus;</button>
                                <span data-addon-qty-value>0</span>
                                <button type="button" data-addon-step="1" aria-label="Add one <?= htmlspecialchars($addon['label'], ENT_QUOTES, 'UTF-8') ?>">+</button>
                            </div>
                        </div>
                    <?php endforeach; ?>
                </div>
            </div>
            <div class="customer-dialog-section customer-qty-summary-row">
                <div class="customer-dialog-qty-block">
                    <span class="customer-dialog-label">Quantity</span>
                    <div class="customer-stepper customer-stepper-lg" role="group" aria-label="Item quantity">
                        <button type="button" id="dialogQtyMinus" aria-label="Decrease quantity">&minus;</button>
                        <span id="dialogQtyValue">1</span>
                        <button type="button" id="dialogQtyPlus" aria-label="Increase quantity">+</button>
                    </div>
                </div>
                <div class="customer-dialog-summary-card" aria-live="polite">
                    <div class="customer-dialog-summary-row">
                        <span>Item subtotal</span>
                        <strong id="dialogSummaryBase">₱0.00</strong>
                    </div>
                    <div class="customer-dialog-summary-row" id="dialogSummaryAddonsRow">
                        <span>Add-ons</span>
                        <strong id="dialogSummaryAddons">₱0.00</strong>
                    </div>
                    <div class="customer-dialog-summary-row">
                        <span>Qty</span>
                        <strong id="dialogSummaryQty">1</strong>
                    </div>
                    <div class="customer-dialog-summary-row is-total">
                        <span>Total</span>
                        <strong id="dialogSummaryTotal">₱0.00</strong>
                    </div>
                </div>
            </div>
            <div class="customer-dialog-section">
                <label class="customer-checkout-field customer-dialog-notes-field" for="productInstructions">
                    Special instructions
                    <textarea id="productInstructions" rows="2" maxlength="1000" placeholder="Optional special instructions"></textarea>
                </label>
            </div>
            <div class="customer-order-dialog-actions">
                <button type="button" class="customer-secondary-button" id="cancelProduct">Cancel</button>
                <button type="button" class="customer-primary-button" id="confirmAddProduct">Add to cart</button>
            </div>
        </dialog>

        <dialog class="customer-order-dialog customer-cart-dialog" id="cartDialog" aria-labelledby="cartDialogTitle">
            <div class="customer-order-dialog-head">
                <div>
                    <span class="customer-order-kicker">Your selection</span>
                    <h2 id="cartDialogTitle">Your cart</h2>
                </div>
                <button type="button" class="customer-dialog-close" data-close-dialog="cartDialog" aria-label="Close cart">&times;</button>
            </div>
            <div class="customer-cart-content" id="cartItems"></div>
            <div class="customer-cart-empty" id="cartEmpty">Your cart is empty. Add something lovely from the menu.</div>
            <p class="customer-cart-status" id="cartStatus" aria-live="polite"></p>
            <div class="customer-cart-summary">
                <span>Subtotal <strong id="cartSubtotal">₱0.00</strong></span>
                <small>Final prices are confirmed when your order is placed.</small>
                <a class="customer-primary-button" id="checkoutLink" href="<?= BASE_URL ?>/order/checkout.php" aria-disabled="true">Continue to checkout</a>
            </div>
        </dialog>

        <aside class="customer-cart-bar" id="customerCartBar" aria-label="Your current order" hidden>
            <div class="customer-cart-bar-inner">
                <div class="customer-cart-bar-summary">
                    <strong id="cartBarMessage" aria-live="polite">Your cart is ready</strong>
                    <span><span id="cartBarCount">0 items</span> · <span id="cartBarSubtotal">₱0.00</span></span>
                </div>
                <div class="customer-cart-bar-actions">
                    <button type="button" class="customer-cart-bar-view" id="openCartFromBar">View cart</button>
                    <a class="customer-cart-bar-checkout" id="checkoutBarLink" href="<?= BASE_URL ?>/order/checkout.php" aria-disabled="true">Checkout</a>
                </div>
            </div>
        </aside>

        <footer class="menu-footer">
            <div class="menu-footer-inner">
                <div class="menu-footer-brand">
                    <img src="<?= BASE_URL ?>/assets/images/brew-bean-logo.svg" alt="">
                    <div>
                        <strong><?= htmlspecialchars(APP_NAME, ENT_QUOTES, 'UTF-8') ?></strong>
                        <span><?= htmlspecialchars(APP_TAGLINE, ENT_QUOTES, 'UTF-8') ?></span>
                    </div>
                </div>
                <p>Prices are in Philippine Peso. Menu availability may change throughout the day.</p>
                <span>&copy; <?= date('Y') ?> <?= htmlspecialchars(APP_NAME, ENT_QUOTES, 'UTF-8') ?></span>
            </div>
        </footer>
    </div>

    <script>window.customerOrderConfig = <?= json_encode([
        'csrfToken' => $csrfToken,
        'baseUrl' => rtrim(BASE_URL, '/'),
        'customizationCatalog' => $customizationCatalog,
    ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) ?>;</script>
    <script src="<?= BASE_URL ?>/assets/js/customer-menu.js?v=<?= $jsVersion ?>"></script>
</body>
</html>
