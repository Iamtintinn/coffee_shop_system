<?php
if (!function_exists('app_icon')) {
    require_once __DIR__ . '/app_icons.php';
}

$appCurrentPage = $appCurrentPage ?? basename($_SERVER['PHP_SELF'] ?? '');
$appCurrentDir = $appCurrentDir ?? basename(dirname($_SERVER['PHP_SELF'] ?? ''));

$appSectionLabels = [
    'dashboard' => 'Overview',
    'pos' => 'Point of Sale',
    'products' => 'Menu',
    'inventory' => 'Inventory',
    'orders' => 'Orders',
    'customers' => 'Customers',
    'discounts' => 'Discounts',
    'reports' => 'Reports',
    'users' => 'Administration',
    'qr_menu' => 'Administration',
    'settings' => 'Administration',
];
$appSectionLabel = $appSectionLabels[$appCurrentDir] ?? 'Workspace';

$topbarDisplayName = $_SESSION['username'] ?? 'User';
$topbarRole = ucfirst((string) ($_SESSION['role'] ?? 'staff'));
$topbarInitial = strtoupper(substr((string) $topbarDisplayName, 0, 1));
$topbarProfileImage = !empty($_SESSION['profile_image']) ? BASE_URL . '/' . ltrim((string) $_SESSION['profile_image'], '/') : '';
$showNotifications = !isset($userPreferences) || !empty($userPreferences['notifications_enabled']);
?>
<header class="app-topbar">
    <div class="app-topbar-left">
        <button type="button" class="app-icon-button app-sidebar-toggle" id="sidebarToggle" aria-label="Toggle navigation" aria-controls="sidebar">
            <?= app_icon('menu') ?>
        </button>
        <nav class="app-breadcrumb" aria-label="Breadcrumb">
            <a href="<?= BASE_URL ?>/modules/dashboard/dashboard.php"><?= htmlspecialchars(APP_NAME, ENT_QUOTES, 'UTF-8') ?></a>
            <?= app_icon('chevron-right') ?>
            <span><?= htmlspecialchars((string) ($page_title ?? $appSectionLabel), ENT_QUOTES, 'UTF-8') ?></span>
        </nav>
    </div>

    <div class="app-topbar-right navbar-right">
        <label class="app-search">
            <?= app_icon('search') ?>
            <input type="search" id="appNavSearch" placeholder="Search navigation" aria-label="Search navigation" autocomplete="off">
            <kbd>/</kbd>
        </label>

        <button type="button" class="app-icon-button" id="appThemeToggle" aria-label="Toggle color theme" aria-pressed="false">
            <span class="app-theme-icon app-theme-light"><?= app_icon('moon') ?></span>
            <span class="app-theme-icon app-theme-dark"><?= app_icon('sun') ?></span>
        </button>

        <?php if ($showNotifications): ?>
            <a href="<?= BASE_URL ?>/modules/dashboard/dashboard.php" class="app-icon-button navbar-notif" title="Notifications" aria-label="Notifications">
                <?= app_icon('bell') ?>
                <span class="app-notif-dot navbar-notif-dot"></span>
            </a>
        <?php endif; ?>

        <details class="app-user-menu">
            <summary aria-label="Account menu">
                <?php if ($topbarProfileImage): ?>
                    <span class="app-avatar app-avatar-image"><img src="<?= htmlspecialchars($topbarProfileImage, ENT_QUOTES, 'UTF-8') ?>" alt=""></span>
                <?php else: ?>
                    <span class="app-avatar"><?= htmlspecialchars($topbarInitial, ENT_QUOTES, 'UTF-8') ?></span>
                <?php endif; ?>
                <span class="app-user-meta">
                    <strong><?= htmlspecialchars($topbarDisplayName, ENT_QUOTES, 'UTF-8') ?></strong>
                    <small><?= htmlspecialchars($topbarRole, ENT_QUOTES, 'UTF-8') ?></small>
                </span>
                <span class="app-user-chevron"><?= app_icon('chevron-down') ?></span>
            </summary>
            <div class="app-user-dropdown">
                <a href="<?= BASE_URL ?>/modules/users/profile.php">
                    <?= app_icon('profile') ?>
                    <span>My profile</span>
                </a>
                <a href="<?= BASE_URL ?>/modules/settings/settings.php">
                    <?= app_icon('settings') ?>
                    <span>Settings</span>
                </a>
                <div class="app-user-divider"></div>
                <a href="<?= BASE_URL ?>/modules/authentication/logout.php" class="app-user-logout">
                    <?= app_icon('logout') ?>
                    <span>Sign out</span>
                </a>
            </div>
        </details>
    </div>
</header>
