<?php

function customerDiscountEncryptionKey(): string
{
    $encodedKey = getenv('APP_ENCRYPTION_KEY');
    if (!is_string($encodedKey) || trim($encodedKey) === '') {
        $envPath = dirname(__DIR__) . '/.env';
        if (is_file($envPath) && is_readable($envPath)) {
            $values = parse_ini_file($envPath, false, INI_SCANNER_RAW);
            $encodedKey = is_array($values) ? ($values['APP_ENCRYPTION_KEY'] ?? '') : '';
        }
    }

    $key = is_string($encodedKey) ? base64_decode(trim($encodedKey), true) : false;
    if (!is_string($key) || strlen($key) !== 32) {
        throw new RuntimeException('Set APP_ENCRYPTION_KEY in the deployment environment to a base64-encoded 32-byte key before saving customer ID numbers.');
    }

    return $key;
}

function encryptCustomerDiscountId(string $idNumber): string
{
    if (!function_exists('openssl_encrypt')) {
        throw new RuntimeException('OpenSSL is required to encrypt customer eligibility ID numbers.');
    }

    $nonce = random_bytes(12);
    $tag = '';
    $ciphertext = openssl_encrypt(
        $idNumber,
        'aes-256-gcm',
        customerDiscountEncryptionKey(),
        OPENSSL_RAW_DATA,
        $nonce,
        $tag
    );

    if (!is_string($ciphertext) || strlen($tag) !== 16) {
        throw new RuntimeException('Unable to encrypt the customer eligibility ID number.');
    }

    return base64_encode($nonce . $tag . $ciphertext);
}

function customerDiscountEligibilityCategories(): array
{
    return [
        'regular' => 'Regular Customer',
        'senior' => 'Senior Citizen',
        'pwd' => 'Person with Disability (PWD)',
        'student' => 'Student',
        'employee' => 'Employee',
    ];
}
