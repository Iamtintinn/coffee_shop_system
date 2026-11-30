<?php
$sidebarCurrentPage = basename($_SERVER['PHP_SELF']);
$inventoryPages = ['inventory.php', 'ingredients.php', 'suppliers.php', 'supplier_details.php'];
$inventoryActive = in_array($sidebarCurrentPage, $inventoryPages, true);
?>
<aside class="sidebar" id="sidebar">
    <div class="sidebar-brand">
        <span><?= APP_NAME ?></span>
    </div>
    <nav class="sidebar-nav">
        <div class="sidebar-section-label">Main Menu</div>
        <a href="<?= BASE_URL ?>/modules/dashboard/dashboard.php" class="sidebar-link <?= basename($_SERVER['PHP_SELF']) === 'dashboard.php' ? 'active' : '' ?>">
            <span class="link-icon">
                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><rect x="3" y="3" width="7" height="7"/><rect x="14" y="3" width="7" height="7"/><rect x="14" y="14" width="7" height="7"/><rect x="3" y="14" width="7" height="7"/></svg>
            </span>
            <span class="link-text">Dashboard</span>
        </a>
        <a href="<?= BASE_URL ?>/modules/pos/pos.php" class="sidebar-link<?= $sidebarCurrentPage === 'pos.php' ? ' active' : '' ?>">
            <span class="link-icon">
                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><rect x="2" y="3" width="20" height="14" rx="2" ry="2"/><line x1="8" y1="21" x2="16" y2="21"/><line x1="12" y1="17" x2="12" y2="21"/></svg>
            </span>
            <span class="link-text">POS</span>
        </a>
        <a href="<?= BASE_URL ?>/modules/pos/kitchen_queue.php" class="sidebar-link<?= $sidebarCurrentPage === 'kitchen_queue.php' ? ' active' : '' ?>">
            <span class="link-icon">
                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M9 11l3 3L22 4"/><path d="M21 12v7a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h11"/></svg>
            </span>
            <span class="link-text">Kitchen Queue</span>
        </a>
        <a href="<?= BASE_URL ?>/modules/products/products.php" class="sidebar-link">
            <span class="link-icon">
                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M6 2L3 6v14a2 2 0 0 0 2 2h14a2 2 0 0 0 2-2V6l-3-4z"/><line x1="3" y1="6" x2="21" y2="6"/><path d="M16 10a4 4 0 0 1-8 0"/></svg>
            </span>
            <span class="link-text">Products</span>
        </a>
        <div class="sidebar-section-label">Operations</div>
        <details class="sidebar-dropdown" <?= $inventoryActive ? 'open' : '' ?>>
            <summary class="sidebar-link sidebar-dropdown-toggle<?= $inventoryActive ? ' active' : '' ?>" aria-controls="inventorySubmenu">
                <span class="link-icon">
                    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M21 16V8a2 2 0 0 0-1-1.73l-7-4a2 2 0 0 0-2 0l-7 4A2 2 0 0 0 3 8v8a2 2 0 0 0 1 1.73l7 4a2 2 0 0 0 2 0l7-4A2 2 0 0 0 21 16z"/></svg>
                </span>
                <span class="link-text">Inventory</span>
                <span class="sidebar-caret" aria-hidden="true">
                    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><polyline points="6 9 12 15 18 9"/></svg>
                </span>
            </summary>
            <div class="sidebar-submenu" id="inventorySubmenu">
                <a href="<?= BASE_URL ?>/modules/inventory/ingredients.php" class="sidebar-submenu-link<?= $sidebarCurrentPage === 'ingredients.php' ? ' active' : '' ?>">
                    <span class="submenu-dot" aria-hidden="true"></span>
                    <span>Ingredients</span>
                </a>
                <a href="<?= BASE_URL ?>/modules/inventory/suppliers.php" class="sidebar-submenu-link<?= in_array($sidebarCurrentPage, ['suppliers.php', 'supplier_details.php'], true) ? ' active' : '' ?>">
                    <span class="submenu-dot" aria-hidden="true"></span>
                    <span>Suppliers</span>
                </a>
            </div>
        </details>
        <a href="<?= BASE_URL ?>/modules/orders/orders.php" class="sidebar-link">
            <span class="link-icon">
                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M9 11l3 3L22 4"/><path d="M21 12v7a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h11"/></svg>
            </span>
            <span class="link-text">Orders</span>
        </a>
        <a href="<?= BASE_URL ?>/modules/customers/customers.php" class="sidebar-link<?= in_array($sidebarCurrentPage, ['customers.php', 'customer_details.php', 'customer_history.php'], true) ? ' active' : '' ?>">
            <span class="link-icon">
                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M17 21v-2a4 4 0 0 0-4-4H5a4 4 0 0 0-4 4v2"/><circle cx="9" cy="7" r="4"/><path d="M23 21v-2a4 4 0 0 0-3-3.87"/><path d="M16 3.13a4 4 0 0 1 0 7.75"/></svg>
            </span>
            <span class="link-text">Customers</span>
        </a>
        <a href="<?= BASE_URL ?>/modules/discounts/discounts.php" class="sidebar-link">
            <span class="link-icon">
                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><line x1="20" y1="12" x2="4" y2="12"/><path d="M12 2a10 10 0 0 0-10 10 10 10 0 0 0 10 10 10 10 0 0 0 10-10A10 10 0 0 0 12 2z"/><path d="M9 9h.01"/><path d="M15 9h.01"/><path d="M9 15a3 3 0 0 0 6 0"/></svg>
            </span>
            <span class="link-text">Discounts</span>
        </a>
        <div class="sidebar-section-label">Reports</div>
        <a href="<?= BASE_URL ?>/modules/reports/daily_sales.php" class="sidebar-link<?= $sidebarCurrentPage === 'daily_sales.php' ? ' active' : '' ?>">
            <span class="link-icon">
                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><line x1="18" y1="20" x2="18" y2="10"/><line x1="12" y1="20" x2="12" y2="4"/><line x1="6" y1="20" x2="6" y2="14"/></svg>
            </span>
            <span class="link-text">Reports</span>
        </a>
        <div class="sidebar-section-label">Administration</div>
        <a href="<?= BASE_URL ?>/modules/users/users.php" class="sidebar-link<?= $sidebarCurrentPage === 'users.php' ? ' active' : '' ?>">
            <span class="link-icon">
                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M16 21v-2a4 4 0 0 0-4-4H5a4 4 0 0 0-4 4v2"/><circle cx="8.5" cy="7" r="4"/><line x1="20" y1="8" x2="20" y2="14"/><line x1="23" y1="11" x2="17" y2="11"/></svg>
            </span>
            <span class="link-text">Users</span>
        </a>
        <a href="<?= BASE_URL ?>/modules/users/profile.php" class="sidebar-link<?= $sidebarCurrentPage === 'profile.php' ? ' active' : '' ?>">
            <span class="link-icon">
                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M20 21v-2a4 4 0 0 0-4-4H8a4 4 0 0 0-4 4v2"/><circle cx="12" cy="7" r="4"/></svg>
            </span>
            <span class="link-text">My Profile</span>
        </a>
        <a href="<?= BASE_URL ?>/modules/settings/settings.php" class="sidebar-link<?= $sidebarCurrentPage === 'settings.php' ? ' active' : '' ?>">
            <span class="link-icon">
                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><circle cx="12" cy="12" r="3"/><path d="M19.4 15a1.65 1.65 0 0 0 .33 1.82l.06.06a2 2 0 0 1 0 2.83 2 2 0 0 1-2.83 0l-.06-.06a1.65 1.65 0 0 0-1.82-.33 1.65 1.65 0 0 0-1 1.51V21a2 2 0 0 1-2 2 2 2 0 0 1-2-2v-.09A1.65 1.65 0 0 0 9 19.4a1.65 1.65 0 0 0-1.82.33l-.06.06a2 2 0 0 1-2.83 0 2 2 0 0 1 0-2.83l.06-.06A1.65 1.65 0 0 0 4.68 15a1.65 1.65 0 0 0-1.51-1H3a2 2 0 0 1-2-2 2 2 0 0 1 2-2h.09A1.65 1.65 0 0 0 4.6 9a1.65 1.65 0 0 0-.33-1.82l-.06-.06a2 2 0 0 1 0-2.83 2 2 0 0 1 2.83 0l.06.06A1.65 1.65 0 0 0 9 4.68a1.65 1.65 0 0 0 1-1.51V3a2 2 0 0 1 2-2 2 2 0 0 1 2 2v.09a1.65 1.65 0 0 0 1 1.51 1.65 1.65 0 0 0 1.82-.33l.06-.06a2 2 0 0 1 2.83 0 2 2 0 0 1 0 2.83l-.06.06A1.65 1.65 0 0 0 19.4 9a1.65 1.65 0 0 0 1.51 1H21a2 2 0 0 1 2 2 2 2 0 0 1-2 2h-.09a1.65 1.65 0 0 0-1.51 1z"/></svg>
            </span>
            <span class="link-text">Settings</span>
        </a>
    </nav>
</aside>
