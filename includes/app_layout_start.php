<?php
$use_app_shell = true;
$page_title = $page_title ?? 'Dashboard';
$appCurrentPage = basename($_SERVER['PHP_SELF'] ?? '');
$appCurrentDir = basename(dirname($_SERVER['PHP_SELF'] ?? ''));
$body_class = trim(($body_class ?? 'dashboard-page') . ' app-shell-page');

require_once __DIR__ . '/app_icons.php';
require_once __DIR__ . '/header.php';
?>
<div class="app-shell">
    <?php require __DIR__ . '/app_sidebar.php'; ?>
    <button type="button" class="app-shell-overlay" aria-label="Close navigation" tabindex="-1"></button>
    <div class="app-shell-main">
        <?php require __DIR__ . '/app_topbar.php'; ?>
        <main class="app-content dashboard-content" id="app-content">
