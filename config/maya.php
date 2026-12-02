<?php

function getMayaConfig(): array
{
    static $config;
    if ($config !== null) {
        return $config;
    }

    $envPath = dirname(__DIR__) . '/.env';
    if (!is_file($envPath) || !is_readable($envPath)) {
        throw new RuntimeException('Maya sandbox credentials are not configured. Add them to the local .env file.');
    }

    $values = parse_ini_file($envPath, false, INI_SCANNER_RAW);
    if (!is_array($values)) {
        throw new RuntimeException('The local .env file could not be read.');
    }

    $environment = strtolower(trim((string) ($values['MAYA_ENV'] ?? '')));
    $publicKey = trim((string) ($values['MAYA_PUBLIC_KEY'] ?? ''));
    $secretKey = trim((string) ($values['MAYA_SECRET_KEY'] ?? ''));
    if ($environment !== 'sandbox' || $publicKey === '' || $secretKey === '') {
        throw new RuntimeException('Maya sandbox credentials are incomplete or invalid.');
    }

    $config = [
        'base_url' => 'https://pg-sandbox.paymaya.com',
        'public_key' => $publicKey,
        'secret_key' => $secretKey,
    ];

    return $config;
}

function mayaApiRequest(string $method, string $path, ?array $payload = null, bool $usePublicKey = false): array
{
    if (!function_exists('curl_init')) {
        throw new RuntimeException('The PHP cURL extension is required for Maya sandbox payments.');
    }

    $config = getMayaConfig();
    $url = $config['base_url'] . $path;
    $headers = [
        'Accept: application/json',
        'Content-Type: application/json',
        'Authorization: Basic ' . base64_encode(($usePublicKey ? $config['public_key'] : $config['secret_key']) . ':'),
    ];

    $curl = curl_init($url);
    if ($curl === false) {
        throw new RuntimeException('Maya sandbox could not be reached.');
    }

    $options = [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_CUSTOMREQUEST => strtoupper($method),
        CURLOPT_HTTPHEADER => $headers,
        CURLOPT_CONNECTTIMEOUT => 5,
        CURLOPT_TIMEOUT => 20,
        CURLOPT_SSL_VERIFYPEER => true,
        CURLOPT_SSL_VERIFYHOST => 2,
    ];
    if ($payload !== null) {
        $options[CURLOPT_POSTFIELDS] = json_encode($payload, JSON_THROW_ON_ERROR);
    }
    curl_setopt_array($curl, $options);

    $responseBody = curl_exec($curl);
    $curlError = curl_error($curl);
    $statusCode = (int) curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
    curl_close($curl);

    if (!is_string($responseBody)) {
        error_log('Maya sandbox request failed: ' . $curlError);
        throw new RuntimeException('Maya sandbox could not be reached. Please try again.');
    }

    $response = json_decode($responseBody, true);
    if ($statusCode < 200 || $statusCode >= 300 || !is_array($response)) {
        $apiErrorCode = '';
        $apiErrorMessage = '';
        if (is_array($response)) {
            foreach (['code', 'errorCode', 'error_code'] as $key) {
                if (isset($response[$key]) && is_scalar($response[$key])) {
                    $apiErrorCode = substr((string) $response[$key], 0, 80);
                    break;
                }
            }
            foreach (['message', 'error_description', 'description', 'error'] as $key) {
                if (isset($response[$key]) && is_string($response[$key])) {
                    $apiErrorMessage = substr(trim(strip_tags($response[$key])), 0, 240);
                    break;
                }
            }
        }

        error_log(
            'Maya sandbox request returned HTTP ' . $statusCode
            . ($apiErrorCode !== '' ? ' (' . $apiErrorCode . ')' : '')
            . ($apiErrorMessage !== '' ? ': ' . $apiErrorMessage : '')
        );
        if ($statusCode === 401 || $statusCode === 403) {
            if ($apiErrorCode === 'PY0019') {
                throw new RuntimeException(
                    'Maya denied this API key permission to create QR payments. Configure Pay with Maya (QRPh) sandbox API keys; Checkout-only keys cannot access this endpoint.'
                );
            }
            throw new RuntimeException(
                'Maya rejected the configured sandbox API key or denied this key access to QR payments (HTTP '
                . $statusCode . ($apiErrorCode !== '' ? ', ' . $apiErrorCode : '') . ').'
            );
        }
        throw new RuntimeException(
            'Maya sandbox could not process the payment request (HTTP ' . $statusCode
            . ($apiErrorCode !== '' ? ', ' . $apiErrorCode : '') . '). Please check the server log for Maya’s error details.'
        );
    }

    return $response;
}

function refreshMayaPaymentStatus(PDO $pdo, array $transaction): string
{
    $payment = mayaApiRequest(
        'GET',
        '/payments/v1/payments/' . rawurlencode((string) $transaction['payment_id'])
    );
    if (
        isset($payment['id'])
        && !hash_equals((string) $transaction['payment_id'], (string) $payment['id'])
    ) {
        throw new RuntimeException('Maya returned a payment that does not match this order.');
    }

    $paymentAmount = $payment['totalAmount']['value']
        ?? $payment['amount']['value']
        ?? $payment['amount']
        ?? null;
    if (
        is_numeric($paymentAmount)
        && round((float) $paymentAmount, 2) !== round((float) $transaction['amount'], 2)
    ) {
        throw new RuntimeException('Maya returned payment details that do not match this order.');
    }
    if (
        isset($payment['requestReferenceNumber'])
        && !hash_equals((string) $transaction['receipt_number'], (string) $payment['requestReferenceNumber'])
    ) {
        throw new RuntimeException('Maya returned payment details that do not match this order.');
    }
    if (isset($payment['currency']) && strtoupper((string) $payment['currency']) !== 'PHP') {
        throw new RuntimeException('Maya returned payment details that do not match this order.');
    }

    $paymentStatus = strtoupper((string) ($payment['status'] ?? $payment['paymentStatus'] ?? ''));
    if ($paymentStatus === 'PAYMENT_SUCCESS' || ($payment['isPaid'] ?? false) === true) {
        require_once __DIR__ . '/../includes/order_queue.php';
        $pdo->beginTransaction();
        try {
            $update = $pdo->prepare("UPDATE transactions SET payment_status = 'paid' WHERE transaction_id = ? AND payment_status = 'pending'");
            $update->execute([(int) $transaction['transaction_id']]);
            assignKitchenQueueNumber($pdo, (int) $transaction['order_id']);
            $pdo->commit();
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }
        return 'paid';
    }
    if (in_array($paymentStatus, ['PAYMENT_FAILED', 'PAYMENT_EXPIRED', 'PAYMENT_CANCELLED', 'AUTH_FAILED'], true)) {
        $pdo->beginTransaction();
        try {
            $update = $pdo->prepare("UPDATE transactions SET payment_status = 'failed' WHERE transaction_id = ? AND payment_status = 'pending'");
            $update->execute([(int) $transaction['transaction_id']]);
            $cancelOrder = $pdo->prepare("UPDATE orders SET status = 'cancelled' WHERE order_id = ? AND status = 'pending'");
            $cancelOrder->execute([(int) $transaction['order_id']]);
            $pdo->commit();
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }
        return 'failed';
    }

    return 'pending';
}
