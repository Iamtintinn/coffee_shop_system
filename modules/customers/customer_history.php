<?php
require_once __DIR__ . '/../../config/session.php';
require_once __DIR__ . '/../../config/constants.php';
require_once __DIR__ . '/../../includes/auth.php';
requireLogin();

header('Location: ' . BASE_URL . '/modules/customers/customers.php?purchase=with_orders');
exit;
