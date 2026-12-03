<?php

$isProduction = !in_array(
    $_SERVER['HTTP_HOST'] ?? 'localhost',
    ['localhost', '127.0.0.1']
);

if ($isProduction) {
    $db_host = 'sql303.infinityfree.com';
    $db_name = 'if0_43584989_brewandbean';
    $db_user = 'if0_43584989';
    $db_pass = '43MiBbmau4YGKx';
} else {
    $db_host = 'localhost';
    $db_name = 'coffee_shop_db';
    $db_user = 'root';
    $db_pass = '';
}

$db_charset = 'utf8mb4';

try {
    $pdo = new PDO(
        "mysql:host=$db_host;port=3306;dbname=$db_name;charset=$db_charset",
        $db_user,
        $db_pass,
        [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES => false,
        ]
    );
} catch (PDOException $e) {
    error_log($e->getMessage());
    die('Database connection failed. Please try again later.');
}

try {
    $pdo->exec("SET time_zone = '+08:00'");
} catch (Throwable $e) {
    error_log('DB timezone set failed: ' . $e->getMessage());
}