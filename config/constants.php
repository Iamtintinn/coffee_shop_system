<?php
$requestHost = strtolower((string) ($_SERVER['HTTP_HOST'] ?? 'localhost'));
$requestHost = preg_replace('/:\d+$/', '', $requestHost);

if (in_array($requestHost, ['brewandbean.site.je', 'www.brewandbean.site.je'], true)) {
    define('BASE_URL', 'https://brewandbean.site.je');
} else {
    define('BASE_URL', 'http://localhost/coffee_shop_system');
}

define('APP_NAME', 'Brew & Bean');
define('APP_TAGLINE', 'Brewing Excellence');
define('UPLOAD_PATH', __DIR__ . '/../uploads');

define('APP_TIMEZONE', 'Asia/Manila');
date_default_timezone_set(APP_TIMEZONE);
