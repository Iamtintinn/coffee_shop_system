<?php
function sanitize(string $data): string
{
    return htmlspecialchars(strip_tags(trim($data)), ENT_QUOTES, 'UTF-8');
}

function redirect(string $url): void
{
    header('Location: ' . $url);
    exit;
}

function displayMessage(): ?string
{
    if (isset($_SESSION['message'])) {
        $message = $_SESSION['message'];
        unset($_SESSION['message']);
        return $message;
    }
    return null;
}

function setMessage(string $message): void
{
    $_SESSION['message'] = $message;
}

function resolveProductImage(?string $storedImage, string $name, bool $useDefault = true): ?string
{
    $baseUrl = rtrim(BASE_URL, '/');
    $root = dirname(__DIR__);

    if (in_array(strtolower(trim($name)), ['cappuccino', 'caramel macchiato', 'iced americano', 'latte', 'spanish latte', 'blueberry muffin', 'caramel frappe', 'cheesecake', 'cookies & cream frappe', 'mocha frappe', 'okinawa milk tea', 'taro milk tea', 'iced tea', 'matcha latte', 'cookies'], true)) {
        $illustration = productImageFile($name);
        if ($illustration !== null) {
            return $baseUrl . '/assets/images/' . $illustration;
        }
    }

    if (!empty($storedImage)) {
        $relative = $storedImage;
        if (preg_match('#^https?://#i', $relative)) {
            $relative = str_replace($baseUrl . '/', '', $relative);
        }
        $relative = ltrim($relative, '/');

        if ($relative !== '' && file_exists($root . '/' . $relative)) {
            return $baseUrl . '/' . $relative;
        }

        if (strpos($relative, '/') === false) {
            foreach (['assets/images', 'uploads/products'] as $directory) {
                if (file_exists($root . '/' . $directory . '/' . $relative)) {
                    return $baseUrl . '/' . $directory . '/' . $relative;
                }
            }
        }
    }

    $mappedImage = productImageFile($name);
    if ($mappedImage !== null) {
        return $baseUrl . '/assets/images/' . $mappedImage;
    }

    return $useDefault ? $baseUrl . '/assets/images/americano.jpeg' : null;
}

function productImageFile(string $name): ?string
{
    $imageMap = [
        'americano' => 'americano.jpeg',
        'iced americano' => 'iced-americano-illustration.png',
        'latte' => 'latte-illustration.png',
        'cappuccino' => 'cappuccino-illustration.png',
        'caramel macchiato' => 'caramel-macchiato-illustration.png',
        'spanish latte' => 'spanish-latte-illustration.png',
        'mocha frappe' => 'mocha-frappe-illustration.png',
        'caramel frappe' => 'caramel-frappe-illustration.png',
        'okinawa milk tea' => 'okinawa-milk-tea-illustration.png',
        'taro milk tea' => 'taro-milk-tea-illustration.png',
        'cookies & cream frappe' => 'cookies-and-cream-illustration.png',
        'cookies' => 'cookies-illustration.png',
        'matcha latte' => 'matcha-latte-illustration.png',
        'iced tea' => 'iced-tea-illustration.png',
        'blueberry muffin' => 'blueberry-muffin-illustration.png',
        'cheesecake' => 'cheesecake-illustration.png',
    ];

    $root = dirname(__DIR__);
    $key = strtolower(trim($name));

    if (isset($imageMap[$key]) && file_exists($root . '/assets/images/' . $imageMap[$key])) {
        return $imageMap[$key];
    }

    $slug = strtolower(preg_replace('/[^a-z0-9]+/', '_', $key));
    foreach (['jpg', 'jpeg', 'webp', 'png'] as $extension) {
        $filename = $slug . '.' . $extension;
        if (file_exists($root . '/assets/images/' . $filename)) {
            return $filename;
        }
    }

    return null;
}

function productImage(string $name): string
{
    $filename = productImageFile($name);
    return BASE_URL . '/assets/images/' . ($filename ?? 'americano.jpeg');
}
