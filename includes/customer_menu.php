<?php
function customerMenuUrl(): string
{
    $host = strtolower((string) ($_SERVER['HTTP_HOST'] ?? ''));
    $host = preg_replace('/:\d+$/', '', $host);

    if (in_array($host, ['brewandbean.site.je', 'www.brewandbean.site.je'], true)) {
        return 'https://brewandbean.site.je/order/';
    }

    return rtrim(BASE_URL, '/') . '/order/';
}

function customerMenuPrice($price): string
{
    return '₱' . number_format((float) $price, 2);
}

function customerMenuImage(?string $storedImage, string $name): string
{
    if (!function_exists('resolveProductImage')) {
        require_once __DIR__ . '/functions.php';
    }

    return resolveProductImage($storedImage, $name) ?? (BASE_URL . '/assets/images/americano.jpeg');
}
