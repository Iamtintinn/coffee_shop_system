<?php
require_once __DIR__ . '/../../config/session.php';
require_once __DIR__ . '/../../config/constants.php';
require_once __DIR__ . '/../../includes/auth.php';
require_once __DIR__ . '/../../includes/customer_menu.php';
require_once __DIR__ . '/../../vendor/php-qrcode/qrcode.php';

requireLogin();
requireModuleAccess('qr_menu');

$action = isset($_GET['action']) && is_string($_GET['action']) ? $_GET['action'] : '';

if ($action === 'generate') {
    qrAccessIssueMenuToken();
    $menuUrl = customerMenuUrl();
    $qrCode = new QRCode($menuUrl, [
        's' => 'qrh',
        'sf' => 12,
        'p' => 2,
        'bc' => '#FFFFFF',
        'fc' => '#2F2118',
    ]);
    $svg = $qrCode->render_svg();

    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store, private');
    header('X-Content-Type-Options: nosniff');
    echo json_encode([
        'success' => true,
        'url' => $menuUrl,
        'svg' => $svg,
    ], JSON_UNESCAPED_SLASHES);
    exit;
}

$menuUrl = customerMenuUrl();
$qrCode = new QRCode($menuUrl, [
    's' => 'qrh',
    'sf' => 12,
    'p' => 2,
    'bc' => '#FFFFFF',
    'fc' => '#2F2118',
]);

$svg = $qrCode->render_svg();

header('Content-Type: image/svg+xml; charset=utf-8');
header('Cache-Control: private, max-age=3600');
header('X-Content-Type-Options: nosniff');

if (isset($_GET['download'])) {
    header('Content-Disposition: attachment; filename="brew-and-bean-menu-qr.svg"');
}

echo $svg;
exit;
