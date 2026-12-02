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

function customerMenuDrinkPattern(): string
{
    return '/coffee|tea|drink|beverage|refresh|frappe|juice|smoothie|soda|lemonade/i';
}

function isCustomerMenuDrink(?string $categoryName): bool
{
    return preg_match(customerMenuDrinkPattern(), (string) ($categoryName ?? '')) === 1;
}

function customerMenuCustomizationCatalog(): array
{
    return [
        'sizes' => [
            'small' => ['label' => 'Small', 'price' => 0.0],
            'medium' => ['label' => 'Medium', 'price' => 15.0],
            'large' => ['label' => 'Large', 'price' => 25.0],
        ],
        'temperatures' => [
            'hot' => 'Hot',
            'iced' => 'Iced',
        ],
        'sugar_levels' => ['0%', '25%', '50%', '75%', '100%'],
        'ice_levels' => [
            'none' => 'No Ice',
            'less' => 'Less Ice',
            'regular' => 'Regular Ice',
            'extra' => 'Extra Ice',
        ],
        'addons' => [
            'addon_extra_shot' => ['label' => 'Extra Shot', 'db_name' => 'Extra Espresso Shot', 'price' => 25.0],
            'addon_vanilla' => ['label' => 'Vanilla Syrup', 'db_name' => 'Vanilla Syrup', 'price' => 15.0],
            'addon_caramel' => ['label' => 'Caramel Sauce', 'db_name' => 'Caramel Sauce', 'price' => 15.0],
            'addon_whipped_cream' => ['label' => 'Whipped Cream', 'db_name' => 'Whipped Cream', 'price' => 20.0],
            'addon_soy_milk' => ['label' => 'Soy Milk', 'db_name' => 'Soy Milk', 'price' => 20.0],
            'addon_almond_milk' => ['label' => 'Almond Milk', 'db_name' => 'Almond Milk', 'price' => 25.0],
        ],
    ];
}
