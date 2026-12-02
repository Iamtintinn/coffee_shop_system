<?php
require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/user_preferences.php';
requireLogin();
$appModuleKey = appModuleFromScript($_SERVER['PHP_SELF'] ?? '');
if ($appModuleKey !== null) {
    requireModuleAccess($appModuleKey);
}
$appPageFile = basename($_SERVER['PHP_SELF'] ?? '');
if (!isset($page_title) || trim((string) $page_title) === '') {
    $page_title = ucwords(str_replace(['_', '-'], ' ', pathinfo($appPageFile, PATHINFO_FILENAME)));
}
$userPreferences = getUserPreferences($pdo, (int) ($_SESSION['user_id'] ?? 0));
$_SESSION['user_preferences'] = $userPreferences;
$body_class = trim(($body_class ?? 'dashboard-page') . ($userPreferences['theme'] === 'dark' ? ' dark-mode' : '') . ($userPreferences['sidebar_collapsed'] ? ' sidebar-collapsed' : ''));
require_once __DIR__ . '/app_layout_start.php';
?>
