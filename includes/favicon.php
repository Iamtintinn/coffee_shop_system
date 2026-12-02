<?php
$faviconBase = rtrim(BASE_URL, '/');
$faviconVersion = @filemtime(__DIR__ . '/../assets/images/favicon-32x32.png') ?: '1';
?>
    <link rel="icon" href="<?= htmlspecialchars($faviconBase . '/favicon.ico?v=' . $faviconVersion, ENT_QUOTES, 'UTF-8') ?>" sizes="any">
    <link rel="icon" type="image/svg+xml" href="<?= htmlspecialchars($faviconBase . '/assets/images/brew-bean-logo.svg?v=' . $faviconVersion, ENT_QUOTES, 'UTF-8') ?>">
    <link rel="icon" type="image/png" sizes="32x32" href="<?= htmlspecialchars($faviconBase . '/assets/images/favicon-32x32.png?v=' . $faviconVersion, ENT_QUOTES, 'UTF-8') ?>">
    <link rel="icon" type="image/png" sizes="16x16" href="<?= htmlspecialchars($faviconBase . '/assets/images/favicon-16x16.png?v=' . $faviconVersion, ENT_QUOTES, 'UTF-8') ?>">
    <link rel="apple-touch-icon" sizes="180x180" href="<?= htmlspecialchars($faviconBase . '/assets/images/apple-touch-icon.png?v=' . $faviconVersion, ENT_QUOTES, 'UTF-8') ?>">
