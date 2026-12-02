<?php
if (!function_exists('app_icon')) {
    require_once __DIR__ . '/app_icons.php';
}

$appCurrentPage = $appCurrentPage ?? basename($_SERVER['PHP_SELF'] ?? '');
$appCurrentDir = $appCurrentDir ?? basename(dirname($_SERVER['PHP_SELF'] ?? ''));

$isDashboard = $appCurrentPage === 'dashboard.php';
$isPos = $appCurrentPage === 'pos.php' || ($appCurrentDir === 'pos' && $appCurrentPage !== 'kitchen_queue.php');
$isKitchen = $appCurrentPage === 'kitchen_queue.php';
$isProducts = in_array($appCurrentPage, ['products.php', 'product_details.php', 'add_product.php', 'edit_product.php', 'delete_product.php'], true);
$isInventory = in_array($appCurrentPage, ['inventory.php', 'ingredients.php', 'suppliers.php', 'supplier_details.php', 'stock_in.php', 'stock_out.php'], true);
$isInventoryOverview = in_array($appCurrentPage, ['inventory.php', 'stock_in.php', 'stock_out.php'], true);
$isOrders = in_array($appCurrentPage, ['orders.php', 'pending.php', 'preparing.php', 'ready.php', 'completed.php'], true);
$isCustomers = in_array($appCurrentPage, ['customers.php', 'customer_details.php', 'customer_history.php', 'add_customer.php'], true);
$isDiscounts = in_array($appCurrentPage, ['discounts.php', 'promo_codes.php'], true);
$isReports = in_array($appCurrentPage, ['daily_sales.php', 'monthly_sales.php', 'inventory_report.php', 'export.php'], true) || $appCurrentDir === 'reports';
$isUsers = $appCurrentDir === 'users' && $appCurrentPage !== 'profile.php';
$isProfile = $appCurrentPage === 'profile.php';
$isQrMenu = $appCurrentDir === 'qr_menu';
$isSettings = in_array($appCurrentPage, ['settings.php', 'backup.php', 'activity_logs.php'], true);

$navDisplayName = $_SESSION['username'] ?? 'User';
$navRole = $_SESSION['role'] ?? 'staff';
$navInitial = strtoupper(substr((string) $navDisplayName, 0, 1));
$navProfileImage = !empty($_SESSION['profile_image']) ? BASE_URL . '/' . ltrim((string) $_SESSION['profile_image'], '/') : '';

$navCan = static function (string $module): bool {
    return function_exists('userCanAccessModule') ? userCanAccessModule($module) : true;
};
$canDashboard = $navCan('dashboard');
$canPos = $navCan('pos');
$canKitchen = $navCan('kitchen');
$canProducts = $navCan('products');
$canInventory = $navCan('inventory');
$canOrders = $navCan('orders');
$canCustomers = $navCan('customers');
$canDiscounts = $navCan('discounts');
$canReports = $navCan('reports');
$canUsers = $navCan('users');
$canProfile = $navCan('profile');
$canQrMenu = $navCan('qr_menu');
$canSettings = $navCan('settings');
$showOperations = $canInventory || $canOrders || $canCustomers || $canDiscounts;
$showReports = $canReports;
$showAdmin = $canUsers || $canProfile || $canQrMenu || $canSettings;

$navLinkClass = static function (bool $active): string {
    return 'app-nav-link' . ($active ? ' active' : '');
};
?>
<aside class="app-sidebar" id="sidebar" aria-label="Main navigation">
    <div class="app-sidebar-brand">
        <a href="<?= BASE_URL ?>/modules/dashboard/dashboard.php" class="app-brand-link">
            <span class="app-brand-mark"><img src="<?= BASE_URL ?>/assets/images/brew-bean-logo.svg?v=<?= @filemtime(__DIR__ . '/../assets/images/brew-bean-logo.svg') ?: '1' ?>" alt=""></span>
            <span class="app-brand-text">
                <strong><?= htmlspecialchars(APP_NAME, ENT_QUOTES, 'UTF-8') ?></strong>
                <small><?= htmlspecialchars(APP_TAGLINE, ENT_QUOTES, 'UTF-8') ?></small>
            </span>
        </a>
        <button type="button" class="app-sidebar-close" id="appSidebarClose" aria-label="Close navigation">
            <?= app_icon('x') ?>
        </button>
    </div>

    <nav class="app-nav" aria-label="Primary">
        <div class="app-nav-group">
            <span class="app-nav-label">Main menu</span>
            <?php if ($canDashboard): ?>
            <a href="<?= BASE_URL ?>/modules/dashboard/dashboard.php" class="<?= $navLinkClass($isDashboard) ?>" <?= $isDashboard ? 'aria-current="page"' : '' ?>>
                <?= app_icon('dashboard') ?>
                <span class="app-nav-text">Dashboard</span>
            </a>
            <?php endif; ?>
            <?php if ($canPos): ?>
            <a href="<?= BASE_URL ?>/modules/pos/pos.php" class="<?= $navLinkClass($isPos) ?>" <?= $isPos ? 'aria-current="page"' : '' ?>>
                <?= app_icon('pos') ?>
                <span class="app-nav-text">POS</span>
            </a>
            <?php endif; ?>
            <?php if ($canKitchen): ?>
            <a href="<?= BASE_URL ?>/modules/pos/kitchen_queue.php" class="<?= $navLinkClass($isKitchen) ?>" <?= $isKitchen ? 'aria-current="page"' : '' ?>>
                <?= app_icon('kitchen') ?>
                <span class="app-nav-text">Kitchen Queue</span>
            </a>
            <?php endif; ?>
            <?php if ($canProducts): ?>
            <a href="<?= BASE_URL ?>/modules/products/products.php" class="<?= $navLinkClass($isProducts) ?>" <?= $isProducts ? 'aria-current="page"' : '' ?>>
                <?= app_icon('products') ?>
                <span class="app-nav-text">Products</span>
            </a>
            <?php endif; ?>
        </div>

        <?php if ($showOperations): ?>
        <div class="app-nav-group">
            <span class="app-nav-label">Operations</span>
            <?php if ($canInventory): ?>
            <details class="app-nav-details" <?= $isInventory ? 'open' : '' ?>>
                <summary class="app-nav-link app-nav-summary<?= $isInventory ? ' active' : '' ?>" <?= $isInventoryOverview ? 'aria-current="page"' : '' ?>>
                    <?= app_icon('inventory') ?>
                    <span class="app-nav-text">Inventory</span>
                    <span class="app-nav-caret"><?= app_icon('chevron-down') ?></span>
                </summary>
                <div class="app-nav-submenu">
                    <a href="<?= BASE_URL ?>/modules/inventory/ingredients.php" class="app-nav-submenu-link<?= $appCurrentPage === 'ingredients.php' ? ' active' : '' ?>" <?= $appCurrentPage === 'ingredients.php' ? 'aria-current="page"' : '' ?>>
                        Ingredients
                    </a>
                    <a href="<?= BASE_URL ?>/modules/inventory/suppliers.php" class="app-nav-submenu-link<?= in_array($appCurrentPage, ['suppliers.php', 'supplier_details.php'], true) ? ' active' : '' ?>" <?= in_array($appCurrentPage, ['suppliers.php', 'supplier_details.php'], true) ? 'aria-current="page"' : '' ?>>
                        Suppliers
                    </a>
                </div>
            </details>
            <?php endif; ?>
            <?php if ($canOrders): ?>
            <a href="<?= BASE_URL ?>/modules/orders/orders.php" class="<?= $navLinkClass($isOrders) ?>" <?= $isOrders ? 'aria-current="page"' : '' ?>>
                <?= app_icon('orders') ?>
                <span class="app-nav-text">Orders</span>
            </a>
            <?php endif; ?>
            <?php if ($canCustomers): ?>
            <a href="<?= BASE_URL ?>/modules/customers/customers.php" class="<?= $navLinkClass($isCustomers) ?>" <?= $isCustomers ? 'aria-current="page"' : '' ?>>
                <?= app_icon('customers') ?>
                <span class="app-nav-text">Customers</span>
            </a>
            <?php endif; ?>
            <?php if ($canDiscounts): ?>
            <a href="<?= BASE_URL ?>/modules/discounts/discounts.php" class="<?= $navLinkClass($isDiscounts) ?>" <?= $isDiscounts ? 'aria-current="page"' : '' ?>>
                <?= app_icon('discounts') ?>
                <span class="app-nav-text">Discounts</span>
            </a>
            <?php endif; ?>
        </div>
        <?php endif; ?>

        <?php if ($showReports): ?>
        <div class="app-nav-group">
            <span class="app-nav-label">Reports</span>
            <a href="<?= BASE_URL ?>/modules/reports/daily_sales.php" class="<?= $navLinkClass($isReports) ?>" <?= $isReports ? 'aria-current="page"' : '' ?>>
                <?= app_icon('reports') ?>
                <span class="app-nav-text">Reports</span>
            </a>
        </div>
        <?php endif; ?>

        <?php if ($showAdmin): ?>
        <div class="app-nav-group">
            <span class="app-nav-label">Administration</span>
            <?php if ($canUsers): ?>
            <a href="<?= BASE_URL ?>/modules/users/users.php" class="<?= $navLinkClass($isUsers) ?>" <?= $isUsers ? 'aria-current="page"' : '' ?>>
                <?= app_icon('users') ?>
                <span class="app-nav-text">Users</span>
            </a>
            <?php endif; ?>
            <?php if ($canProfile): ?>
            <a href="<?= BASE_URL ?>/modules/users/profile.php" class="<?= $navLinkClass($isProfile) ?>" <?= $isProfile ? 'aria-current="page"' : '' ?>>
                <?= app_icon('profile') ?>
                <span class="app-nav-text">My Profile</span>
            </a>
            <?php endif; ?>
            <?php if ($canQrMenu): ?>
            <a href="<?= BASE_URL ?>/modules/qr_menu/qr_menu.php" class="<?= $navLinkClass($isQrMenu) ?>" <?= $isQrMenu ? 'aria-current="page"' : '' ?>>
                <?= app_icon('qr') ?>
                <span class="app-nav-text">QR Menu</span>
            </a>
            <?php endif; ?>
            <?php if ($canSettings): ?>
            <a href="<?= BASE_URL ?>/modules/settings/settings.php" class="<?= $navLinkClass($isSettings) ?>" <?= $isSettings ? 'aria-current="page"' : '' ?>>
                <?= app_icon('settings') ?>
                <span class="app-nav-text">Settings</span>
            </a>
            <?php endif; ?>
        </div>
        <?php endif; ?>
    </nav>

    <div class="app-sidebar-footer">
        <a href="<?= BASE_URL ?>/modules/users/profile.php" class="app-sidebar-user">
            <?php if ($navProfileImage): ?>
                <span class="app-avatar app-avatar-image"><img src="<?= htmlspecialchars($navProfileImage, ENT_QUOTES, 'UTF-8') ?>" alt=""></span>
            <?php else: ?>
                <span class="app-avatar"><?= htmlspecialchars($navInitial, ENT_QUOTES, 'UTF-8') ?></span>
            <?php endif; ?>
            <span class="app-sidebar-user-info">
                <strong><?= htmlspecialchars($navDisplayName, ENT_QUOTES, 'UTF-8') ?></strong>
                <small><?= htmlspecialchars(ucfirst((string) $navRole), ENT_QUOTES, 'UTF-8') ?></small>
            </span>
            <?= app_icon('arrow-up-right') ?>
        </a>
    </div>
</aside>
