<?php
require_once __DIR__ . '/../../config/session.php';
require_once __DIR__ . '/../../config/constants.php';
require_once __DIR__ . '/../../includes/auth.php';
require_once __DIR__ . '/../../includes/customer_menu.php';
require_once __DIR__ . '/../../vendor/php-qrcode/qrcode.php';

requireLogin();

if (!function_exists('imagepng')) {
    http_response_code(500);
    exit('QR image generation is unavailable.');
}

$menuUrl = customerMenuUrl();
$qrCode = new QRCode($menuUrl, [
    's' => 'qrh',
    'sf' => 12,
    'p' => 2,
    'bc' => '#FFFFFF',
    'fc' => '#2F2118',
]);

$image = $qrCode->render_image();

header('Content-Type: image/png');
header('Cache-Control: private, max-age=3600');

if (isset($_GET['download'])) {
    header('Content-Disposition: attachment; filename="brew-and-bean-menu-qr.png"');
}

imagepng($image);
imagedestroy($image);
exit;
