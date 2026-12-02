<?php
require_once __DIR__ . '/../../config/session.php';
require_once __DIR__ . '/../../config/constants.php';
require_once __DIR__ . '/../../includes/functions.php';
require_once __DIR__ . '/../../includes/auth.php';
requireLogin();
requireModuleAccess('products');

$productId = filter_input(INPUT_GET, 'id', FILTER_VALIDATE_INT) ?: 0;
if ($productId <= 0) {
    redirect(BASE_URL . '/modules/products/products.php');
}

redirect(BASE_URL . '/modules/products/product_details.php?id=' . $productId . '&edit=1');
