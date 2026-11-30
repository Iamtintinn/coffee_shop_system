<?php
require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/user_preferences.php';
requireLogin();
$page_title = $page_title ?? 'Dashboard';
$userPreferences = getUserPreferences($pdo, (int) ($_SESSION['user_id'] ?? 0));
$_SESSION['user_preferences'] = $userPreferences;
$body_class = trim(($body_class ?? 'dashboard-page') . ($userPreferences['theme'] === 'dark' ? ' dark-mode' : '') . ($userPreferences['sidebar_collapsed'] ? ' sidebar-collapsed' : ''));
require_once __DIR__ . '/header.php';
?>
<div class="dashboard-layout">
    <?php require_once __DIR__ . '/navbar.php'; ?>
    <div class="dashboard-body">
        <?php require_once __DIR__ . '/sidebar.php'; ?>
        <main class="dashboard-content">
