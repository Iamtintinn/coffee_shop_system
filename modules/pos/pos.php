<?php
require_once __DIR__ . '/../../config/session.php';
require_once __DIR__ . '/../../config/constants.php';
require_once __DIR__ . '/../../config/database.php';
require_once __DIR__ . '/../../config/maya.php';
require_once __DIR__ . '/../../includes/functions.php';
require_once __DIR__ . '/../../includes/auth.php';
require_once __DIR__ . '/../../includes/order_queue.php';
$isMayaReturn = $_SERVER['REQUEST_METHOD'] === 'GET' && ($_GET['action'] ?? '') === 'maya_return';
if (!$isMayaReturn) {
    requireLogin();
    requireModuleAccess('pos');
}
if (empty($_SESSION['pos_customer_payment_csrf']) || !is_string($_SESSION['pos_customer_payment_csrf'])) {
    $_SESSION['pos_customer_payment_csrf'] = bin2hex(random_bytes(32));
}

function resolvePosDiscount(
    PDO $pdo,
    float $subtotal,
    string $mode,
    string $code,
    array $items,
    ?array $customer,
    bool $walkInAttested
): array
{
    $noDiscount = [
        'code' => null,
        'stored_type' => null,
        'amount' => 0.0,
        'label' => 'None',
        'tax_exempt_amount' => 0.0,
        'tax_removed_amount' => 0.0,
        'vat_amount' => round($subtotal - ($subtotal / 1.12), 2),
    ];

    if ($mode === 'none' || $code === '') {
        return $noDiscount;
    }

    if (!in_array($mode, ['category', 'promo'], true)) {
        throw new Exception('Invalid discount selection.');
    }

    $code = strtoupper(trim($code));
    if (!preg_match('/^[A-Z0-9_-]+$/', $code)) {
        throw new Exception('Invalid discount code.');
    }

    $supportedCategories = ['SENIOR', 'PWD', 'STUDENT', 'EMPLOYEE'];
    if ($mode === 'category' && !in_array($code, $supportedCategories, true)) {
        throw new Exception('Invalid discount category.');
    }

    if ($mode === 'category') {
        $category = strtolower($code);
        $stmt = $pdo->prepare("
            SELECT discount_id, code, name, type, value, minimum_purchase, category,
                   tax_treatment, eligibility_rules_confirmed, requires_verified_customer,
                   maximum_discount_amount, usage_limit, applicability
            FROM discounts
            WHERE category = ?
              AND status = 'active'
              AND value > 0
              AND (valid_from IS NULL OR valid_from <= CURDATE())
              AND (valid_until IS NULL OR valid_until >= CURDATE())
            ORDER BY discount_id
            FOR UPDATE
        ");
        $stmt->execute([$category]);
        $matchingDiscounts = $stmt->fetchAll();
        if (count($matchingDiscounts) > 1) {
            throw new Exception('More than one active discount is configured for this category. Ask an administrator to resolve it.');
        }
        $discount = $matchingDiscounts[0] ?? false;
    } else {
        $stmt = $pdo->prepare("
            SELECT discount_id, code, name, type, value, minimum_purchase, category,
                   tax_treatment, eligibility_rules_confirmed, requires_verified_customer,
                   maximum_discount_amount, usage_limit, applicability
            FROM discounts
            WHERE UPPER(code) = ?
              AND category = 'promo'
              AND status = 'active'
              AND value > 0
              AND (valid_from IS NULL OR valid_from <= CURDATE())
              AND (valid_until IS NULL OR valid_until >= CURDATE())
            LIMIT 1
            FOR UPDATE
        ");
        $stmt->execute([$code]);
        $discount = $stmt->fetch();
    }

    if (!$discount) {
        throw new Exception('The selected discount is not currently available.');
    }

    if (!$pdo->inTransaction()) {
        throw new RuntimeException('Discount use must be validated inside the order transaction.');
    }

    if ($discount['usage_limit'] !== null) {
        $usageStmt = $pdo->prepare("
            SELECT COUNT(*)
            FROM transactions
            WHERE payment_status IN ('paid', 'pending')
              AND (
                UPPER(discount_type) = UPPER(?)
                OR UPPER(discount_type) = CONCAT('PROMO:', UPPER(?))
              )
        ");
        $usageStmt->execute([$discount['code'], $discount['code']]);
        if ((int) $usageStmt->fetchColumn() >= (int) $discount['usage_limit']) {
            throw new Exception('This discount has reached its usage limit.');
        }
    }

    $isStatutory = in_array($discount['category'], ['senior', 'pwd'], true);
    if ($isStatutory && (
        $discount['tax_treatment'] !== 'statutory_vat_exempt'
        || (int) $discount['eligibility_rules_confirmed'] !== 1
        || $discount['type'] !== 'percentage'
        || (float) $discount['value'] !== 20.0
        || (float) $discount['minimum_purchase'] > 0
        || $discount['maximum_discount_amount'] !== null
        || $discount['usage_limit'] !== null
    )) {
        throw new Exception('This statutory discount is unavailable until its statutory rate, tax treatment, and unrestricted eligibility are configured.');
    }

    $isEligibilityDiscount = $discount['category'] !== 'promo';
    if ($isEligibilityDiscount) {
        if ($customer !== null) {
            if (
                $customer['discount_category'] !== $discount['category']
                || $customer['discount_verification_status'] !== 'verified'
                || empty($customer['discount_verified_at'])
                || (!empty($customer['discount_expires_at']) && $customer['discount_expires_at'] < date('Y-m-d'))
            ) {
                throw new Exception('The registered customer is not currently verified for this discount category.');
            }
        } elseif (!$walkInAttested) {
            throw new Exception('Confirm that the walk-in customer presented valid eligibility before applying this discount.');
        }
    } elseif (!empty($discount['requires_verified_customer']) && (
        $customer === null
        || $customer['discount_verification_status'] !== 'verified'
        || empty($customer['discount_verified_at'])
        || (!empty($customer['discount_expires_at']) && $customer['discount_expires_at'] < date('Y-m-d'))
    )) {
        throw new Exception('This promotion requires a registered customer with current, verified eligibility.');
    }

    $eligibleProductIds = [];
    $eligibleCategoryIds = [];
    if ($discount['applicability'] === 'products') {
        $productStmt = $pdo->prepare("SELECT product_id FROM discount_products WHERE discount_id = ?");
        $productStmt->execute([(int) $discount['discount_id']]);
        $eligibleProductIds = array_map('intval', $productStmt->fetchAll(PDO::FETCH_COLUMN));
    } elseif ($discount['applicability'] === 'categories') {
        $categoryStmt = $pdo->prepare("SELECT category_id FROM discount_categories WHERE discount_id = ?");
        $categoryStmt->execute([(int) $discount['discount_id']]);
        $eligibleCategoryIds = array_map('intval', $categoryStmt->fetchAll(PDO::FETCH_COLUMN));
    } elseif ($discount['applicability'] !== 'all') {
        throw new Exception('This discount has an invalid product scope.');
    }
    if (
        $isStatutory
        && ($discount['applicability'] === 'all'
            || ($discount['applicability'] === 'products' && empty($eligibleProductIds))
            || ($discount['applicability'] === 'categories' && empty($eligibleCategoryIds)))
    ) {
        throw new Exception('This statutory discount is unavailable until an eligible product or category scope is configured.');
    }

    $eligibleSubtotal = 0.0;
    foreach ($items as $item) {
        $isEligible = $discount['applicability'] === 'all'
            || ($discount['applicability'] === 'products' && in_array((int) $item['id'], $eligibleProductIds, true))
            || ($discount['applicability'] === 'categories' && in_array((int) ($item['category_id'] ?? 0), $eligibleCategoryIds, true));
        if ($isEligible) {
            $eligibleSubtotal += (float) $item['qty'] * (float) $item['unit_price'];
        }
    }
    $eligibleSubtotal = round($eligibleSubtotal, 2);
    if ($eligibleSubtotal <= 0) {
        throw new Exception('The selected discount does not apply to any products in this order.');
    }

    $minimumPurchase = (float) $discount['minimum_purchase'];
    if ($eligibleSubtotal + 0.001 < $minimumPurchase) {
        throw new Exception('Minimum purchase for ' . $discount['name'] . ' is ₱' . number_format($minimumPurchase, 2) . '.');
    }

    $rawValue = (float) $discount['value'];
    $taxExemptAmount = 0.0;
    if ($isStatutory) {
        $taxExemptAmount = round($eligibleSubtotal / 1.12, 2);
        $amount = $taxExemptAmount * 0.20;
        $vatAmount = round(($subtotal - $eligibleSubtotal) - (($subtotal - $eligibleSubtotal) / 1.12), 2);
    } elseif ($discount['type'] === 'percentage') {
        $amount = $eligibleSubtotal * (min($rawValue, 100) / 100);
    } else {
        $amount = $rawValue;
    }

    if (!$isStatutory && $discount['maximum_discount_amount'] !== null) {
        $amount = min($amount, (float) $discount['maximum_discount_amount']);
    }

    $amount = round(min($eligibleSubtotal, max(0, $amount)), 2);
    if (!$isStatutory) {
        $vatableTotal = max(0, $subtotal - $amount);
        $vatAmount = round($vatableTotal - ($vatableTotal / 1.12), 2);
    }
    $storedType = $mode === 'promo' ? 'promo:' . $discount['code'] : $discount['code'];

    if (strlen($storedType) > 50) {
        throw new Exception('Discount code is too long to record.');
    }

    return [
        'code' => $code,
        'stored_type' => $storedType,
        'amount' => $amount,
        'label' => $discount['name'],
        'tax_exempt_amount' => $taxExemptAmount,
        'tax_removed_amount' => $isStatutory ? round($eligibleSubtotal - $taxExemptAmount, 2) : 0.0,
        'vat_amount' => $vatAmount,
    ];
}

function requireOrderPaymentSettled(PDO $pdo, int $orderId): void
{
    $stmt = $pdo->prepare("
        SELECT 1
        FROM transactions
        WHERE order_id = ? AND payment_status <> 'paid'
        LIMIT 1
    ");
    $stmt->execute([$orderId]);
    if ($stmt->fetchColumn()) {
        throw new RuntimeException('Payment must be completed before preparing this order.');
    }
}

$mayaReturnNotice = null;
if ($_SERVER['REQUEST_METHOD'] === 'GET' && ($_GET['action'] ?? '') === 'maya_return') {
    try {
        $returnOrderId = filter_var($_GET['order_id'] ?? null, FILTER_VALIDATE_INT);
        $returnToken = (string) ($_GET['token'] ?? '');
        if (!$returnOrderId || !preg_match('/^[a-f0-9]{64}$/', $returnToken)) {
            throw new RuntimeException('The Maya payment return could not be matched to an order.');
        }

        $stmt = $pdo->prepare("
            SELECT o.order_id, o.order_number, o.kitchen_queue_number, t.transaction_id, t.amount, t.payment_status,
                   t.reference_number AS payment_id, t.receipt_number
            FROM orders o
            JOIN transactions t ON t.order_id = o.order_id
            WHERE o.order_id = ? AND t.maya_return_token_hash = ? AND t.payment_method IN ('maya', 'qrph')
            ORDER BY t.transaction_id DESC
            LIMIT 1
        ");
        $stmt->execute([$returnOrderId, hash('sha256', $returnToken)]);
        $mayaOrder = $stmt->fetch();
        if (!$mayaOrder || empty($mayaOrder['payment_id'])) {
            throw new RuntimeException('The Maya payment return could not be matched to an order.');
        }

        if ($mayaOrder['payment_status'] !== 'paid') {
            $mayaOrder['payment_status'] = refreshMayaPaymentStatus($pdo, $mayaOrder);
        }

        if ($mayaOrder['payment_status'] === 'paid') {
            $queueStmt = $pdo->prepare('SELECT kitchen_queue_number FROM orders WHERE order_id = ?');
            $queueStmt->execute([(int) $mayaOrder['order_id']]);
            $mayaReturnNotice = [
                'success' => true,
                'receipt_number' => (string) $mayaOrder['receipt_number'],
                'total' => (float) $mayaOrder['amount'],
                'order_id' => (int) $mayaOrder['order_id'],
                'order_number' => $mayaOrder['order_number'],
                'kitchen_queue_number' => $queueStmt->fetchColumn() ?: null,
            ];
        } else {
            $mayaReturnNotice = [
                'success' => false,
                'message' => $mayaOrder['payment_status'] === 'failed'
                    ? 'Maya did not complete the payment, so the order was cancelled. Please place the order again to retry.'
                    : 'Maya is still processing this payment. Please check the transaction status before trying again.',
            ];
        }
    } catch (Throwable $e) {
        error_log('Maya payment return could not be verified: ' . $e->getMessage());
        $mayaReturnNotice = [
            'success' => false,
            'message' => 'We could not verify the Maya payment. Please check the order status before trying again.',
        ];
    }
}

if ($isMayaReturn && empty($_SESSION['user_id'])) {
    $resultMessage = !empty($mayaReturnNotice['success'])
        ? 'Payment confirmed. You can return to the cashier.'
        : 'Payment could not be confirmed yet. Please ask the cashier to check the order status.';
    header('Content-Type: text/html; charset=utf-8');
    ?>
    <!doctype html>
    <html lang="en">
    <head>
        <meta charset="utf-8">
        <meta name="viewport" content="width=device-width, initial-scale=1">
        <title>Maya payment status</title>
<?php require __DIR__ . '/../../includes/favicon.php'; ?>
        <style>
            body{margin:0;min-height:100vh;display:grid;place-items:center;background:#f7f0e7;color:#493627;font:16px system-ui,sans-serif}
            main{width:min(420px,calc(100% - 40px));padding:30px;border:1px solid #eadfce;border-radius:20px;background:#fffdf9;text-align:center;box-shadow:0 16px 45px #49362720}
            h1{margin:0 0 12px;font-size:24px}p{margin:0;color:#705b48;line-height:1.6}
        </style>
    </head>
    <body><main><h1><?= !empty($mayaReturnNotice['success']) ? 'Payment confirmed' : 'Payment status' ?></h1><p><?= htmlspecialchars($resultMessage, ENT_QUOTES, 'UTF-8') ?></p></main></body>
    </html>
    <?php
    exit;
}

if ($_SERVER['REQUEST_METHOD'] === 'GET' && ($_GET['action'] ?? '') === 'maya_status') {
    header('Content-Type: application/json');
    try {
        $statusOrderId = filter_var($_GET['order_id'] ?? null, FILTER_VALIDATE_INT);
        if (!$statusOrderId) {
            throw new RuntimeException('Invalid order.');
        }
        $stmt = $pdo->prepare("
            SELECT t.transaction_id, t.payment_status, t.receipt_number, t.amount,
                   t.reference_number AS payment_id, o.order_id, o.kitchen_queue_number
            FROM transactions t
            JOIN orders o ON o.order_id = t.order_id
            WHERE t.order_id = ?
              AND (o.user_id = ? OR o.order_number IS NOT NULL)
              AND t.payment_method IN ('maya', 'qrph')
            ORDER BY t.transaction_id DESC
            LIMIT 1
        ");
        $stmt->execute([$statusOrderId, (int) $_SESSION['user_id']]);
        $status = $stmt->fetch();
        if (!$status) {
            throw new RuntimeException('Order payment status was not found.');
        }
        if ($status['payment_status'] === 'pending') {
            $status['payment_status'] = refreshMayaPaymentStatus($pdo, $status);
            if ($status['payment_status'] === 'paid') {
                $queueStmt = $pdo->prepare('SELECT kitchen_queue_number FROM orders WHERE order_id = ?');
                $queueStmt->execute([(int) $status['order_id']]);
                $status['kitchen_queue_number'] = $queueStmt->fetchColumn() ?: null;
            }
        }
        echo json_encode([
            'success' => true,
            'payment_status' => $status['payment_status'],
            'receipt_number' => $status['receipt_number'],
            'total' => (float) $status['amount'],
            'order_id' => (int) $statusOrderId,
            'kitchen_queue_number' => $status['kitchen_queue_number'],
        ]);
    } catch (Throwable $e) {
        http_response_code(400);
        echo json_encode(['success' => false, 'error' => $e->getMessage()]);
    }
    exit;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_GET['action']) && $_GET['action'] === 'save_order') {
    header('Content-Type: application/json');
    $transactionStarted = false;

    try {
        $data = json_decode(file_get_contents('php://input'), true);
        if (!is_array($data)) {
            throw new Exception('Invalid request data');
        }

        if (isset($data['customer_order_id'])) {
            $qrOrderId = filter_var($data['customer_order_id'], FILTER_VALIDATE_INT);
            $qrCsrfToken = is_string($data['csrf_token'] ?? null) ? $data['csrf_token'] : '';
            if ($qrOrderId === false || $qrOrderId < 1 || !hash_equals((string) $_SESSION['pos_customer_payment_csrf'], $qrCsrfToken)) {
                throw new Exception('Invalid QR order payment request. Search for the order again.');
            }

            $paymentMethod = strtolower(trim((string) ($data['payment_method'] ?? 'cash')));
            if (!in_array($paymentMethod, ['cash', 'card', 'qrph', 'maya'], true)) {
                throw new Exception('Select a supported payment method.');
            }

            $pdo->beginTransaction();
            $transactionStarted = true;
            $orderStmt = $pdo->prepare("
                SELECT order_id, order_number, total_amount, status
                FROM orders
                WHERE order_id = ? AND order_number IS NOT NULL
                FOR UPDATE
            ");
            $orderStmt->execute([(int) $qrOrderId]);
            $qrOrder = $orderStmt->fetch();
            if (!$qrOrder || $qrOrder['status'] !== 'pending') {
                throw new Exception('This QR order is no longer awaiting payment.');
            }

            $transactionStmt = $pdo->prepare("
                SELECT transaction_id, amount, payment_method, payment_status, receipt_number
                FROM transactions
                WHERE order_id = ?
                ORDER BY transaction_id DESC
                LIMIT 1
                FOR UPDATE
            ");
            $transactionStmt->execute([(int) $qrOrderId]);
            $qrTransaction = $transactionStmt->fetch();
            if (
                !$qrTransaction
                || $qrTransaction['payment_method'] !== 'cash'
                || $qrTransaction['payment_status'] !== 'pending'
                || round((float) $qrTransaction['amount'], 2) !== round((float) $qrOrder['total_amount'], 2)
            ) {
                throw new Exception('This QR order is not awaiting counter payment.');
            }

            $qrReceiptNumber = (string) ($qrTransaction['receipt_number'] ?: $qrOrder['order_number']);
            if (in_array($paymentMethod, ['qrph', 'maya'], true)) {
                $mayaPaymentType = $paymentMethod === 'maya'
                    ? strtolower(trim((string) ($data['maya_payment_type'] ?? 'qrph')))
                    : 'qrph';
                if (!in_array($mayaPaymentType, ['qrph', 'wallet'], true)) {
                    throw new Exception('Invalid Maya payment option.');
                }

                $mayaReturnToken = bin2hex(random_bytes(32));
                $mayaReturnTokenHash = hash('sha256', $mayaReturnToken);
                $returnUrl = BASE_URL . '/modules/pos/pos.php?action=maya_return&order_id='
                    . rawurlencode((string) $qrOrderId) . '&token=' . rawurlencode($mayaReturnToken);
                $mayaEndpoint = $paymentMethod === 'maya' && $mayaPaymentType === 'wallet'
                    ? '/payby/v2/paymaya/payments'
                    : '/payments/v1/qr/payments';
                $mayaPayment = mayaApiRequest('POST', $mayaEndpoint, [
                    'totalAmount' => [
                        'currency' => 'PHP',
                        'value' => number_format((float) $qrTransaction['amount'], 2, '.', ''),
                    ],
                    'redirectUrl' => [
                        'success' => $returnUrl,
                        'failure' => $returnUrl,
                        'cancel' => $returnUrl,
                    ],
                    'requestReferenceNumber' => $qrReceiptNumber,
                ], true);
                $paymentId = trim((string) ($mayaPayment['paymentId'] ?? ''));
                $paymentUrl = trim((string) ($mayaPayment['redirectUrl'] ?? ''));
                if ($paymentId === '' || strlen($paymentId) > 50) {
                    throw new RuntimeException('Maya did not return a valid payment session. Please try again.');
                }
                $qrCodeBody = null;
                if ($paymentMethod === 'qrph' || $mayaPaymentType === 'qrph') {
                    $qrCodeBody = trim((string) ($mayaPayment['qrCodeBody'] ?? ''));
                    if ($qrCodeBody === '' || strlen($qrCodeBody) > 2048 || preg_match('//u', $qrCodeBody) !== 1) {
                        throw new RuntimeException('Maya did not return a valid QR payment. Please try again.');
                    }
                }
                $redirectParts = $paymentUrl !== '' ? parse_url($paymentUrl) : false;
                $redirectHost = is_array($redirectParts) ? strtolower((string) ($redirectParts['host'] ?? '')) : '';
                $trustedRedirectHost = $redirectHost === 'maya.ph'
                    || str_ends_with($redirectHost, '.maya.ph')
                    || $redirectHost === 'paymaya.com'
                    || str_ends_with($redirectHost, '.paymaya.com');
                if (
                    $redirectParts === false
                    || !filter_var($paymentUrl, FILTER_VALIDATE_URL)
                    || strtolower((string) ($redirectParts['scheme'] ?? '')) !== 'https'
                    || !$trustedRedirectHost
                    || isset($redirectParts['user'])
                    || isset($redirectParts['pass'])
                    || (isset($redirectParts['port']) && $redirectParts['port'] !== 443)
                ) {
                    throw new RuntimeException('Maya returned an invalid QR payment address.');
                }

                $paymentUpdate = $pdo->prepare("
                    UPDATE transactions
                    SET payment_method = ?, payment_status = 'pending', maya_return_token_hash = ?,
                        reference_number = ?, cash_received = NULL, change_due = NULL
                    WHERE transaction_id = ? AND payment_status = 'pending'
                ");
                $paymentUpdate->execute([$paymentMethod, $mayaReturnTokenHash, $paymentId, (int) $qrTransaction['transaction_id']]);
                if ($paymentUpdate->rowCount() !== 1) {
                    throw new Exception('This QR order payment has already been processed.');
                }
                $pdo->commit();
                $transactionStarted = false;
                echo json_encode([
                    'success' => true,
                    'payment_pending' => true,
                    'payment_method' => $paymentMethod,
                    'maya_payment_type' => $paymentMethod === 'maya' ? $mayaPaymentType : 'qrph',
                    'payment_url' => $paymentUrl,
                    'qr_code_body' => $qrCodeBody,
                    'order_id' => (int) $qrOrderId,
                    'order_number' => (string) $qrOrder['order_number'],
                    'receipt_number' => $qrReceiptNumber,
                    'grand_total' => (float) $qrTransaction['amount'],
                ]);
                exit;
            }

            $cashReceived = $paymentMethod === 'cash' && is_numeric($data['cash_received'] ?? null)
                ? round((float) $data['cash_received'], 2)
                : null;
            if ($paymentMethod === 'cash' && ($cashReceived === null || $cashReceived < (float) $qrTransaction['amount'])) {
                throw new Exception('Cash received must cover the QR order total.');
            }
            $changeDue = $paymentMethod === 'cash'
                ? round(max(0, $cashReceived - (float) $qrTransaction['amount']), 2)
                : null;
            $paymentUpdate = $pdo->prepare("
                UPDATE transactions
                SET payment_method = ?, payment_status = 'paid', maya_return_token_hash = NULL,
                    reference_number = ?, cash_received = ?, change_due = ?
                WHERE transaction_id = ? AND payment_status = 'pending'
            ");
            $paymentUpdate->execute([
                $paymentMethod,
                $qrReceiptNumber,
                $cashReceived,
                $changeDue,
                (int) $qrTransaction['transaction_id'],
            ]);
            if ($paymentUpdate->rowCount() !== 1) {
                throw new Exception('This QR order payment has already been processed.');
            }

            $queueNumber = assignKitchenQueueNumber($pdo, (int) $qrOrderId);
            $pdo->commit();
            $transactionStarted = false;
            logActivity(
                $pdo,
                (int) $_SESSION['user_id'],
                'qr_customer_order_paid',
                'Confirmed POS payment for QR order ' . $qrOrder['order_number'] . '; kitchen queue ' . $queueNumber . '.'
            );
            echo json_encode([
                'success' => true,
                'order_id' => (int) $qrOrderId,
                'order_number' => (string) $qrOrder['order_number'],
                'kitchen_queue_number' => $queueNumber,
                'receipt_number' => $qrReceiptNumber,
                'grand_total' => (float) $qrTransaction['amount'],
            ]);
            exit;
        }

        $itemsData = $data['items'] ?? null;
        if (!is_array($itemsData) || empty($itemsData)) {
            throw new Exception('Cart is empty.');
        }

        $addonNameMap = [
            'addon_extra_shot'    => ['Extra Espresso Shot', 25],
            'addon_vanilla'       => ['Vanilla Syrup', 15],
            'addon_caramel'       => ['Caramel Sauce', 15],
            'addon_whipped_cream' => ['Whipped Cream', 20],
            'addon_soy_milk'      => ['Soy Milk', 20],
            'addon_almond_milk'   => ['Almond Milk', 25]
        ];
        $sizePrices = ['small' => 0, 'medium' => 15, 'large' => 25];
        $productLookup = $pdo->prepare("
            SELECT p.name, p.price, p.status, p.category_id, c.name AS category_name
            FROM products p
            LEFT JOIN categories c ON c.category_id = p.category_id
            WHERE p.product_id = ?
            LIMIT 1
        ");
        $items = [];
        $subtotal = 0.0;
        foreach ($itemsData as $item) {
            if (!is_array($item)) {
                continue;
            }

            $productId = (int) ($item['id'] ?? 0);
            $productLookup->execute([$productId]);
            $product = $productLookup->fetch();
            if (!$product || $product['status'] !== 'available') {
                throw new Exception('A selected product is no longer available.');
            }

            $quantity = max(1, (int) ($item['qty'] ?? 1));
            $isDrink = preg_match('/coffee|tea|drink|beverage|refresh|frappe|juice|smoothie|soda|lemonade/i', (string) ($product['category_name'] ?? '')) === 1;
            $size = $isDrink ? strtolower(trim((string) ($item['size'] ?? 'small'))) : 'small';
            if ($isDrink && !isset($sizePrices[$size])) {
                throw new Exception('Invalid drink size.');
            }

            $selectedAddons = [];
            $addonTotal = 0.0;
            $addonSelections = $isDrink && is_array($item['addon_ids'] ?? null) ? $item['addon_ids'] : [];
            foreach ($addonSelections as $addonSelection) {
                if (is_array($addonSelection)) {
                    $addonId = $addonSelection['id'] ?? '';
                    $addonQuantity = max(0, min(99, (int) ($addonSelection['qty'] ?? 0)));
                } else {
                    $addonId = $addonSelection;
                    $addonQuantity = 1;
                }

                if (!is_string($addonId) || !isset($addonNameMap[$addonId])) {
                    throw new Exception('An invalid add-on was selected.');
                }
                if ($addonQuantity === 0) {
                    continue;
                }

                $selectedAddons[] = ['id' => $addonId, 'qty' => $addonQuantity];
                $addonTotal += $addonNameMap[$addonId][1] * $addonQuantity;
            }

            $unitPrice = round((float) $product['price'] + ($isDrink ? $sizePrices[$size] + $addonTotal : 0), 2);
            $subtotal += $quantity * $unitPrice;

            $items[] = [
                'id' => $productId,
                'category_id' => $product['category_id'] !== null ? (int) $product['category_id'] : null,
                'name' => $product['name'],
                'qty' => $quantity,
                'unit_price' => $unitPrice,
                'size' => $isDrink ? $size : null,
                'temp' => $isDrink && is_scalar($item['temp'] ?? null) ? (string) $item['temp'] : null,
                'sugar' => $isDrink && is_scalar($item['sugar'] ?? null) ? (string) $item['sugar'] : null,
                'ice' => $isDrink && is_scalar($item['ice'] ?? null) ? (string) $item['ice'] : null,
                'instructions' => is_scalar($item['instructions'] ?? null) ? substr(trim((string) $item['instructions']), 0, 1000) : null,
                'addon_ids' => $selectedAddons,
            ];
        }

        if (empty($items)) {
            throw new Exception('Cart is empty.');
        }

        $subtotal = round($subtotal, 2);
        $discountMode = strtolower(trim((string) ($data['discount_mode'] ?? 'none')));
        $discountCode = is_scalar($data['discount_code'] ?? null) ? (string) $data['discount_code'] : '';
        $rawCustomerName = $data['customer_name'] ?? 'Walk-in Customer';
        $customerName = is_scalar($rawCustomerName) ? trim((string) $rawCustomerName) : '';
        if ($customerName === '') {
            $customerName = 'Walk-in Customer';
        }
        $customerName = substr($customerName, 0, 100);
        $customerId = null;
        $customer = null;
        $rawCustomerId = $data['customer_id'] ?? null;

        if ($rawCustomerId !== null && $rawCustomerId !== '') {
            if (!is_scalar($rawCustomerId) || filter_var($rawCustomerId, FILTER_VALIDATE_INT) === false) {
                throw new Exception('Invalid registered customer selection.');
            }
            $customerId = (int) $rawCustomerId;
        } elseif ($customerName !== 'Walk-in Customer') {
            $customerLookup = $pdo->prepare("SELECT customer_id FROM customers WHERE name = ? AND status = 'active' LIMIT 1");
            $customerLookup->execute([$customerName]);
            $matchedCustomerId = $customerLookup->fetchColumn();
            if ($matchedCustomerId !== false) {
                $customerId = (int) $matchedCustomerId;
            } else {
                throw new Exception('Select an active registered customer or choose Walk-in Customer.');
            }
        }

        if ($customerId !== null) {
            $customerLookup = $pdo->prepare("
                SELECT customer_id, name, email, phone, discount_category, discount_verification_status,
                       discount_verified_at, discount_expires_at
                FROM customers
                WHERE customer_id = ? AND status = 'active'
                LIMIT 1
            ");
            $customerLookup->execute([$customerId]);
            $customer = $customerLookup->fetch() ?: null;
            if (!$customer) {
                throw new Exception('The selected customer is no longer active.');
            }
            $customerName = (string) $customer['name'];
        }

        $walkInAttested = filter_var($data['walkin_discount_attested'] ?? false, FILTER_VALIDATE_BOOLEAN);
        $pdo->beginTransaction();
        $transactionStarted = true;
        $discount = resolvePosDiscount($pdo, $subtotal, $discountMode, $discountCode, $items, $customer, $walkInAttested);
        $totalAmount = round(max(0, $subtotal - $discount['amount'] - $discount['tax_removed_amount']), 2);

        $paymentMethod = strtolower(trim((string) ($data['payment_method'] ?? 'cash')));
        if (!in_array($paymentMethod, ['cash', 'card', 'qrph', 'maya'], true)) {
            $paymentMethod = 'cash';
        }
        $mayaPaymentType = $paymentMethod === 'maya'
            ? strtolower(trim((string) ($data['maya_payment_type'] ?? 'qrph')))
            : 'qrph';
        if (!in_array($mayaPaymentType, ['qrph', 'wallet'], true)) {
            throw new Exception('Invalid Maya payment option.');
        }
        $receiptNumber = is_scalar($data['receipt_number'] ?? null) ? substr(trim((string) $data['receipt_number']), 0, 100) : '';
        if ($receiptNumber === '') {
            $receiptNumber = 'POS-' . date('Ymd') . '-' . str_pad((string) random_int(1, 9999), 4, '0', STR_PAD_LEFT);
        }
        if (in_array($paymentMethod, ['maya', 'qrph'], true)) {
            $receiptPrefix = $paymentMethod === 'qrph' ? 'QRPH-' : 'MAYA-';
            $receiptNumber = $receiptPrefix . date('Ymd') . '-' . strtoupper(bin2hex(random_bytes(8)));
        }

        $cashReceived = !in_array($paymentMethod, ['maya', 'qrph'], true) && isset($data['cash_received']) && $data['cash_received'] !== '' ? (float) $data['cash_received'] : null;
        $changeDue = !in_array($paymentMethod, ['maya', 'qrph'], true) && isset($data['change_due']) && $data['change_due'] !== '' ? (float) $data['change_due'] : null;

        $userId = $_SESSION['user_id'] ?? null;

        $stmt = $pdo->prepare("INSERT INTO orders (customer_name, customer_id, user_id, total_amount, status, created_at) VALUES (?, ?, ?, ?, 'pending', NOW())");
        $stmt->execute([$customerName, $customerId, $userId, $totalAmount]);
        $orderId = $pdo->lastInsertId();

        foreach ($items as $item) {
            $stmt = $pdo->prepare("INSERT INTO order_items (order_id, product_id, product_name, quantity, price, size, temperature, sugar_level, ice_level, instructions) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)");
            $stmt->execute([
                $orderId,
                $item['id'],
                $item['name'],
                $item['qty'],
                $item['unit_price'],
                $item['size'],
                $item['temp'],
                $item['sugar'],
                $item['ice'],
                $item['instructions']
            ]);
            $orderItemId = $pdo->lastInsertId();

            foreach ($item['addon_ids'] as $addonSelection) {
                if (is_array($addonSelection)) {
                    $addonId = $addonSelection['id'] ?? '';
                    $addonQuantity = max(0, min(99, (int) ($addonSelection['qty'] ?? 0)));
                } else {
                    $addonId = $addonSelection;
                    $addonQuantity = 1;
                }

                if (!is_string($addonId) || $addonQuantity === 0) {
                    continue;
                }

                if (isset($addonNameMap[$addonId])) {
                    $stmt = $pdo->prepare("INSERT INTO order_addons (order_item_id, addon_name, price) VALUES (?, ?, ?)");
                    for ($addonIndex = 0; $addonIndex < $addonQuantity; $addonIndex++) {
                        $stmt->execute([$orderItemId, $addonNameMap[$addonId][0], $addonNameMap[$addonId][1]]);
                    }
                }
            }
        }

        $mayaRedirectUrl = null;
        $mayaQrCodeBody = null;
        $mayaReturnTokenHash = null;
        $transactionReference = $receiptNumber;
        $paymentStatus = 'paid';
        if (in_array($paymentMethod, ['maya', 'qrph'], true)) {
            $mayaReturnToken = bin2hex(random_bytes(32));
            $mayaReturnTokenHash = hash('sha256', $mayaReturnToken);
            $returnUrl = BASE_URL . '/modules/pos/pos.php?action=maya_return&order_id='
                . rawurlencode((string) $orderId) . '&token=' . rawurlencode($mayaReturnToken);
            $mayaEndpoint = $paymentMethod === 'maya' && $mayaPaymentType === 'wallet'
                ? '/payby/v2/paymaya/payments'
                : '/payments/v1/qr/payments';
            $mayaPayment = mayaApiRequest('POST', $mayaEndpoint, [
                'totalAmount' => [
                    'currency' => 'PHP',
                    'value' => number_format($totalAmount, 2, '.', ''),
                ],
                'redirectUrl' => [
                    'success' => $returnUrl,
                    'failure' => $returnUrl,
                    'cancel' => $returnUrl,
                ],
                'requestReferenceNumber' => $receiptNumber,
            ], true);

            $paymentId = trim((string) ($mayaPayment['paymentId'] ?? ''));
            if ($paymentId === '' || strlen($paymentId) > 50) {
                throw new RuntimeException('Maya did not return a valid payment session. Please try again.');
            }
            if ($paymentMethod === 'qrph' || $mayaPaymentType === 'qrph') {
                $mayaQrCodeBody = trim((string) ($mayaPayment['qrCodeBody'] ?? ''));
                if (
                    $mayaQrCodeBody === ''
                    || strlen($mayaQrCodeBody) > 2048
                    || preg_match('//u', $mayaQrCodeBody) !== 1
                ) {
                    throw new RuntimeException('Maya did not return a valid QR payment. Please try again.');
                }
            }
            $mayaRedirectUrl = trim((string) ($mayaPayment['redirectUrl'] ?? ''));
            $redirectParts = $mayaRedirectUrl !== '' ? parse_url($mayaRedirectUrl) : false;
            $redirectHost = is_array($redirectParts) ? strtolower((string) ($redirectParts['host'] ?? '')) : '';
            $trustedRedirectHost = $redirectHost === 'maya.ph'
                || str_ends_with($redirectHost, '.maya.ph')
                || $redirectHost === 'paymaya.com'
                || str_ends_with($redirectHost, '.paymaya.com');
            if (
                $redirectParts === false
                || !filter_var($mayaRedirectUrl, FILTER_VALIDATE_URL)
                || strtolower((string) ($redirectParts['scheme'] ?? '')) !== 'https'
                || !$trustedRedirectHost
                || isset($redirectParts['user'])
                || isset($redirectParts['pass'])
                || (isset($redirectParts['port']) && $redirectParts['port'] !== 443)
            ) {
                error_log('Maya returned a QR payment URL outside the trusted HTTPS host policy (host: ' . ($redirectHost ?: 'missing') . ').');
                throw new RuntimeException('Maya returned an invalid QR payment address.');
            }
            $transactionReference = $paymentId;
            $paymentStatus = 'pending';
        }

        $stmt = $pdo->prepare("INSERT INTO transactions (order_id, amount, subtotal_amount, payment_method, payment_status, maya_return_token_hash, reference_number, cash_received, change_due, discount_type, discount_amount, tax_exempt_amount, vat_amount, receipt_number) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)");
        $stmt->execute([
            $orderId,
            $totalAmount,
            $subtotal,
            $paymentMethod,
            $paymentStatus,
            $mayaReturnTokenHash,
            $transactionReference,
            $cashReceived,
            $changeDue,
            $discount['stored_type'],
            $discount['amount'],
            $discount['tax_exempt_amount'],
            $discount['vat_amount'],
            $receiptNumber
        ]);

        $kitchenQueueNumber = $paymentStatus === 'paid'
            ? assignKitchenQueueNumber($pdo, (int) $orderId)
            : null;

        $pdo->commit();
        if ($discount['stored_type'] !== null) {
            logActivity(
                $pdo,
                isset($_SESSION['user_id']) ? (int) $_SESSION['user_id'] : null,
                'discount_applied',
                'Applied discount "' . $discount['label'] . '" (' . $discount['stored_type'] . ') to order ' . $orderId . '; discount amount ₱' . number_format((float) $discount['amount'], 2) . '.'
            );
        }
        echo json_encode([
            'success' => true,
            'order_id' => $orderId,
            'kitchen_queue_number' => $kitchenQueueNumber,
            'receipt_number' => $receiptNumber,
            'subtotal' => $subtotal,
            'discount_amount' => $discount['amount'],
            'tax_exempt_amount' => $discount['tax_exempt_amount'],
            'tax_removed_amount' => $discount['tax_removed_amount'],
            'vat_amount' => $discount['vat_amount'],
            'grand_total' => $totalAmount,
            'payment_url' => $mayaRedirectUrl,
            'qr_code_body' => $mayaQrCodeBody,
            'maya_payment_type' => $paymentMethod === 'maya' ? $mayaPaymentType : ($paymentMethod === 'qrph' ? 'qrph' : null),
        ]);
    } catch (Exception $e) {
        if ($transactionStarted) {
            $pdo->rollBack();
        }
        echo json_encode(['success' => false, 'error' => $e->getMessage()]);
    }
    exit;
}

if ($_SERVER['REQUEST_METHOD'] === 'GET' && ($_GET['action'] ?? '') === 'search_online_order') {
    header('Content-Type: application/json; charset=utf-8');
    try {
        $onlineOrderId = strtoupper(trim((string) ($_GET['order_number'] ?? '')));
        if (strlen($onlineOrderId) < 3 || strlen($onlineOrderId) > 32 || !preg_match('/^[A-Z0-9-]+$/', $onlineOrderId)) {
            throw new DomainException('Enter at least 3 characters from the Online Order ID.');
        }

        $searchStmt = $pdo->prepare("
            SELECT o.order_id, o.order_number, o.customer_name, o.total_amount, o.created_at,
                   t.payment_status, t.payment_method
            FROM orders o
            JOIN transactions t ON t.transaction_id = (
                SELECT MAX(t2.transaction_id)
                FROM transactions t2
                WHERE t2.order_id = o.order_id
            )
            WHERE o.order_number LIKE ?
              AND o.status = 'pending'
              AND t.payment_method = 'cash'
              AND t.payment_status = 'pending'
            ORDER BY o.created_at ASC
            LIMIT 20
        ");
        $searchStmt->execute(['%' . $onlineOrderId . '%']);
        echo json_encode(['success' => true, 'orders' => $searchStmt->fetchAll()], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    } catch (DomainException $e) {
        http_response_code(404);
        echo json_encode(['success' => false, 'error' => $e->getMessage()]);
    } catch (Throwable $e) {
        error_log('Online order lookup failed: ' . $e->getMessage());
        http_response_code(500);
        echo json_encode(['success' => false, 'error' => 'Unable to search orders right now.']);
    }
    exit;
}

if ($_SERVER['REQUEST_METHOD'] === 'GET' && ($_GET['action'] ?? '') === 'load_qr_order') {
    header('Content-Type: application/json; charset=utf-8');
    try {
        $orderId = filter_var($_GET['order_id'] ?? null, FILTER_VALIDATE_INT);
        if (!$orderId || $orderId < 1) {
            throw new DomainException('Select a valid QR order.');
        }

        $orderStmt = $pdo->prepare("
            SELECT o.order_id, o.order_number, o.kitchen_queue_number, o.customer_name, o.total_amount, o.status,
                   t.transaction_id, t.amount AS payment_amount, t.payment_method, t.payment_status
            FROM orders o
            JOIN transactions t ON t.transaction_id = (
                SELECT MAX(t2.transaction_id)
                FROM transactions t2
                WHERE t2.order_id = o.order_id
            )
            WHERE o.order_id = ?
              AND o.order_number IS NOT NULL
              AND o.status = 'pending'
              AND t.payment_method = 'cash'
              AND t.payment_status = 'pending'
            LIMIT 1
        ");
        $orderStmt->execute([(int) $orderId]);
        $order = $orderStmt->fetch();
        if (!$order) {
            throw new DomainException('This QR order is no longer pending payment.');
        }

        $itemStmt = $pdo->prepare("
            SELECT oi.order_item_id, oi.product_id, oi.product_name, oi.quantity, oi.price, oi.size,
                   oi.temperature, oi.sugar_level, oi.ice_level, oi.instructions,
                   p.category_id, c.name AS category_name
            FROM order_items oi
            LEFT JOIN products p ON p.product_id = oi.product_id
            LEFT JOIN categories c ON c.category_id = p.category_id
            WHERE oi.order_id = ?
            ORDER BY oi.order_item_id
        ");
        $itemStmt->execute([(int) $orderId]);
        $order['items'] = $itemStmt->fetchAll();
        if (!$order['items']) {
            throw new RuntimeException('This QR order has no saved items.');
        }

        $addonStmt = $pdo->prepare("
            SELECT addon_name, price
            FROM order_addons
            WHERE order_item_id = ?
            ORDER BY order_addon_id ASC
        ");
        foreach ($order['items'] as &$orderItem) {
            $addonStmt->execute([(int) $orderItem['order_item_id']]);
            $orderItem['addons'] = $addonStmt->fetchAll();
        }
        unset($orderItem);

        echo json_encode(['success' => true, 'order' => $order], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    } catch (DomainException $e) {
        http_response_code(409);
        echo json_encode(['success' => false, 'error' => $e->getMessage()]);
    } catch (Throwable $e) {
        error_log('QR order load failed: ' . $e->getMessage());
        http_response_code(500);
        echo json_encode(['success' => false, 'error' => 'Unable to load this QR order right now.']);
    }
    exit;
}

if ($_SERVER['REQUEST_METHOD'] === 'GET' && isset($_GET['action']) && $_GET['action'] === 'get_orders') {
    header('Content-Type: application/json');
    try {
        $stmt = $pdo->query("
            SELECT o.order_id, o.order_number, o.kitchen_queue_number, o.customer_name, o.total_amount, o.status AS order_status,
                   CASE WHEN o.order_number IS NULL THEN 'POS' ELSE 'QR' END AS order_source,
                   o.created_at, u.full_name AS cashier_name,
                   t.receipt_number, t.payment_method, t.payment_status, t.discount_type, t.discount_amount,
                   COUNT(oi.order_item_id) AS item_count
            FROM orders o
            LEFT JOIN users u ON o.user_id = u.user_id
            LEFT JOIN transactions t ON o.order_id = t.order_id
            LEFT JOIN order_items oi ON o.order_id = oi.order_id
            WHERE o.status IN ('pending', 'preparing', 'ready')
              AND t.payment_status = 'paid'
            GROUP BY o.order_id
            ORDER BY o.created_at DESC
            LIMIT 50
        ");
        $orders = $stmt->fetchAll();
        echo json_encode(['success' => true, 'orders' => $orders]);
    } catch (Exception $e) {
        echo json_encode(['success' => false, 'error' => $e->getMessage()]);
    }
    exit;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_GET['action']) && $_GET['action'] === 'update_status') {
    header('Content-Type: application/json');
    try {
        $data = json_decode(file_get_contents('php://input'), true);
        $orderId = (int)($data['order_id'] ?? 0);
        $status = $data['status'] ?? '';
        $allowed = ['pending', 'preparing', 'ready', 'completed'];
        if (!$orderId || !in_array($status, $allowed)) {
            throw new Exception('Invalid parameters');
        }
        $pdo->beginTransaction();
        $orderLock = $pdo->prepare("SELECT order_id FROM orders WHERE order_id = ? FOR UPDATE");
        $orderLock->execute([$orderId]);
        if (!$orderLock->fetchColumn()) {
            throw new DomainException('Order not found.');
        }
        requireOrderPaymentSettled($pdo, $orderId);
        assignKitchenQueueNumber($pdo, $orderId);
        $stmt = $pdo->prepare("UPDATE orders SET status = ? WHERE order_id = ?");
        $stmt->execute([$status, $orderId]);
        $pdo->commit();
        echo json_encode(['success' => true]);
    } catch (DomainException $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        http_response_code(409);
        echo json_encode(['success' => false, 'error' => $e->getMessage()]);
    } catch (Exception $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        echo json_encode(['success' => false, 'error' => $e->getMessage()]);
    }
    exit;
}

if ($_SERVER['REQUEST_METHOD'] === 'GET' && isset($_GET['action']) && $_GET['action'] === 'get_order_history') {
    header('Content-Type: application/json');
    try {
        $stmt = $pdo->query("
            SELECT o.order_id, o.order_number, o.kitchen_queue_number, o.customer_name, o.total_amount, o.status, o.created_at,
                   u.full_name AS cashier_name,
                   t.receipt_number, t.payment_method, t.discount_type, t.discount_amount
            FROM orders o
            LEFT JOIN users u ON o.user_id = u.user_id
            LEFT JOIN transactions t ON o.order_id = t.order_id
            WHERE o.status = 'completed'
              AND t.payment_status = 'paid'
            ORDER BY o.created_at DESC
            LIMIT 100
        ");
        $orders = $stmt->fetchAll();

        foreach ($orders as &$order) {
            $stmt = $pdo->prepare("SELECT * FROM order_items WHERE order_id = ?");
            $stmt->execute([$order['order_id']]);
            $items = $stmt->fetchAll();

            foreach ($items as &$item) {
                $stmt = $pdo->prepare("SELECT * FROM order_addons WHERE order_item_id = ?");
                $stmt->execute([$item['order_item_id']]);
                $item['addons'] = $stmt->fetchAll();
            }

            $order['items'] = $items;
        }
        unset($order, $item);

        echo json_encode(['success' => true, 'orders' => $orders]);
    } catch (Exception $e) {
        echo json_encode(['success' => false, 'error' => $e->getMessage()]);
    }
    exit;
}

$page_title = 'POS';
$body_class = 'pos-page';

$stmt = $pdo->query("SELECT * FROM categories ORDER BY name");
$categories = $stmt->fetchAll();

$stmt = $pdo->query("SELECT p.*, c.name AS category_name FROM products p LEFT JOIN categories c ON p.category_id = c.category_id ORDER BY p.name");
$products = $stmt->fetchAll();

$posPourProducts = [];
foreach ($products as $product) {
    if (($product['status'] ?? '') !== 'available') {
        continue;
    }
    $posPourProducts[] = [
        'id' => (int) $product['product_id'],
        'name' => (string) $product['name'],
        'price' => (float) $product['price'],
        'categoryId' => (int) ($product['category_id'] ?? 0),
        'categoryName' => (string) ($product['category_name'] ?? ''),
    ];
}
$availableProductCount = count($posPourProducts);
$availableProductPercent = count($products) > 0
    ? (int) round(($availableProductCount / count($products)) * 100)
    : 0;

$stmt = $pdo->query("
    SELECT discount_id, code, name, type, value, minimum_purchase, category,
       tax_treatment, eligibility_rules_confirmed, requires_verified_customer,
       applicability, maximum_discount_amount, usage_limit
    FROM discounts
    WHERE status = 'active'
      AND value > 0
      AND (valid_from IS NULL OR valid_from <= CURDATE())
      AND (valid_until IS NULL OR valid_until >= CURDATE())
    ORDER BY name
");
$posDiscounts = $stmt->fetchAll();
$discountProductStmt = $pdo->query("SELECT discount_id, product_id FROM discount_products ORDER BY discount_id, product_id");
$discountProductMap = [];
foreach ($discountProductStmt->fetchAll() as $discountProduct) {
    $discountProductMap[(int) $discountProduct['discount_id']][] = (int) $discountProduct['product_id'];
}
$discountCategoryStmt = $pdo->query("SELECT discount_id, category_id FROM discount_categories ORDER BY discount_id, category_id");
$discountCategoryMap = [];
foreach ($discountCategoryStmt->fetchAll() as $discountCategory) {
    $discountCategoryMap[(int) $discountCategory['discount_id']][] = (int) $discountCategory['category_id'];
}
foreach ($posDiscounts as &$posDiscount) {
    $posDiscount['product_ids'] = $discountProductMap[(int) $posDiscount['discount_id']] ?? [];
    $posDiscount['category_ids'] = $discountCategoryMap[(int) $posDiscount['discount_id']] ?? [];
}
unset($posDiscount);
$posCustomers = $pdo->query("
    SELECT customer_id, name, discount_category, discount_verification_status,
           discount_verified_at, discount_expires_at
    FROM customers
    WHERE status = 'active'
    ORDER BY name
")->fetchAll();

$cashier_name = $_SESSION['full_name'] ?? 'Cashier';

require_once __DIR__ . '/../../includes/user_preferences.php';
$userPreferences = getUserPreferences($pdo, (int) ($_SESSION['user_id'] ?? 0));
$_SESSION['user_preferences'] = $userPreferences;
$use_app_shell = true;
$page_title = 'Point of Sale';
$appCurrentPage = 'pos.php';
$appCurrentDir = 'pos';
$body_class = 'app-shell-page pos-page'
    . ($userPreferences['theme'] === 'dark' ? ' dark-mode' : '')
    . ($userPreferences['sidebar_collapsed'] ? ' sidebar-collapsed' : '');

require_once __DIR__ . '/../../includes/header.php';
?>
<link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.2/dist/css/bootstrap.min.css" rel="stylesheet">
<link href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.css" rel="stylesheet">
<link href="<?= BASE_URL ?>/assets/pos-ui/pos-pour.css" rel="stylesheet">
<link rel="preconnect" href="https://fonts.googleapis.com">
<link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
<link href="https://fonts.googleapis.com/css2?family=Poppins:wght@400;500;600;700&display=swap" rel="stylesheet">

<style>
:root {
    --pos-sidebar-bg: #1a0f0a;
    --pos-sidebar-secondary: #2c1810;
    --pos-menu-bg: #f5f0eb;
    --pos-cart-bg: #fffdfb;
    --pos-gold: #c8a96e;
    --pos-gold-light: #e8d5a8;
    --pos-text-light: #b8a99a;
}

body.pos-page,
body.pos-page *:not(i) {
    font-family: 'Poppins', sans-serif !important;
}

body.pos-page .pos-pour-root,
body.pos-page .pos-pour-root * {
    font-family: Plus Jakarta Sans, Outfit, system-ui, sans-serif !important;
}

::-webkit-scrollbar { width: 6px; height: 6px; }
::-webkit-scrollbar-track { background: transparent; }
::-webkit-scrollbar-thumb { background: rgba(44,24,16,0.15); border-radius: 3px; }
::-webkit-scrollbar-thumb:hover { background: rgba(44,24,16,0.25); }

body.pos-page {
    background: var(--pos-sidebar-bg) !important;
    overflow: hidden;
    height: 100vh;
}

.pos-wrapper {
    display: flex;
    height: 100vh;
    overflow: hidden;
}

.pos-sidebar {
    width: 20%;
    min-width: 240px;
    background: var(--pos-sidebar-bg);
    display: flex;
    flex-direction: column;
    overflow-y: auto;
    border-right: 1px solid rgba(255,255,255,0.05);
}

.pos-sidebar::-webkit-scrollbar,
.pos-menu::-webkit-scrollbar,
.pos-cart::-webkit-scrollbar {
    width: 4px;
}
.pos-sidebar::-webkit-scrollbar-track,
.pos-menu::-webkit-scrollbar-track,
.pos-cart::-webkit-scrollbar-track {
    background: transparent;
}
.pos-sidebar::-webkit-scrollbar-thumb {
    background: rgba(255,255,255,0.1);
    border-radius: 4px;
}
.pos-menu::-webkit-scrollbar-thumb {
    background: rgba(0,0,0,0.1);
    border-radius: 4px;
}
.pos-cart::-webkit-scrollbar-thumb {
    background: rgba(0,0,0,0.1);
    border-radius: 4px;
}

.pos-brand {
    padding: 20px 18px 16px;
    text-align: center;
    border-bottom: 1px solid rgba(255,255,255,0.06);
}

.pos-logo {
    width: 60px;
    height: 60px;
    margin: 0 auto 10px;
    background: linear-gradient(135deg, #5d4037, #c8a96e);
    border-radius: 50%;
    display: flex;
    align-items: center;
    justify-content: center;
    box-shadow: 0 4px 16px rgba(200, 169, 110, 0.25);
}

.pos-logo svg {
    width: 30px;
    height: 30px;
}

.pos-logo img {
    display: block;
    width: 100%;
    height: 100%;
    object-fit: contain;
}

.pos-brand h1 {
    font-family: 'Playfair Display', serif;
    font-size: 15px;
    font-weight: 700;
    color: #f5f0eb;
    margin: 0;
    letter-spacing: 0.3px;
}

.pos-brand p {
    font-size: 10px;
    color: var(--pos-gold);
    text-transform: uppercase;
    letter-spacing: 2px;
    margin: 2px 0 0;
    font-weight: 500;
}

.pos-cashier {
    padding: 14px 18px;
    border-bottom: 1px solid rgba(255,255,255,0.06);
    display: flex;
    align-items: center;
    gap: 10px;
}

.pos-cashier-avatar {
    width: 36px;
    height: 36px;
    border-radius: 50%;
    background: linear-gradient(135deg, var(--pos-gold), #d4a574);
    display: flex;
    align-items: center;
    justify-content: center;
    font-size: 14px;
    font-weight: 700;
    color: #1a0f0a;
    flex-shrink: 0;
}

.pos-cashier-info {
    flex: 1;
    min-width: 0;
}

.pos-cashier-info .label {
    font-size: 9px;
    text-transform: uppercase;
    letter-spacing: 0.8px;
    color: rgba(255,255,255,0.35);
    font-weight: 600;
}

.pos-cashier-info .name {
    font-size: 13px;
    font-weight: 600;
    color: #f5f0eb;
    white-space: nowrap;
    overflow: hidden;
    text-overflow: ellipsis;
}

.pos-cashier-info .time {
    font-size: 11px;
    color: var(--pos-text-light);
    font-weight: 400;
}

.pos-search-wrap {
    padding: 4px 10px 8px;
}
.pos-kq-link {
    display: flex;
    align-items: center;
    justify-content: center;
    padding: 7px 14px;
    margin: 2px 10px 6px;
    border-radius: 8px;
    background: rgba(200,169,110,0.08);
    color: var(--pos-gold);
    font-size: 11px;
    font-weight: 600;
    text-decoration: none;
    transition: all 0.15s;
    letter-spacing: 0.3px;
}
.pos-kq-link:hover {
    background: rgba(200,169,110,0.18);
    color: var(--pos-gold-light);
}

.pos-search-wrap .input-group {
    background: rgba(255,255,255,0.06);
    border-radius: 8px;
    overflow: hidden;
    border: 1px solid rgba(255,255,255,0.08);
    transition: border-color 0.2s;
}
.pos-search-wrap .input-group:focus-within {
    border-color: var(--pos-gold);
}
.pos-search-wrap .input-group-text {
    background: transparent;
    border: none;
    color: rgba(255,255,255,0.3);
    padding: 0 0 0 12px;
}
.pos-search-wrap .form-control {
    background: transparent;
    border: none;
    color: #f5f0eb;
    font-size: 13px;
    padding: 9px 8px 9px 4px;
    box-shadow: none;
}
.pos-search-wrap .form-control::placeholder {
    color: rgba(255,255,255,0.3);
}

.pos-categories {
    padding: 8px 10px;
    flex: 1;
    overflow-y: auto;
}

.pos-categories-label {
    font-size: 9px;
    text-transform: uppercase;
    letter-spacing: 1px;
    color: rgba(255,255,255,0.25);
    font-weight: 600;
    padding: 6px 8px 10px;
}

.cat-btn {
    display: block;
    width: 100%;
    padding: 8px 14px;
    margin-bottom: 3px;
    background: transparent;
    border: none;
    border-radius: 6px;
    color: rgba(255,255,255,0.55);
    font-size: 12.5px;
    font-weight: 500;
    text-align: left;
    cursor: pointer;
    transition: all 0.2s;
    font-family: 'Inter', sans-serif;
    position: relative;
}

.cat-btn:hover {
    background: rgba(200, 169, 110, 0.1);
    color: var(--pos-gold-light);
}

.cat-btn.active {
    background: rgba(200, 169, 110, 0.15);
    color: var(--pos-gold);
    font-weight: 600;
}

.cat-btn.active::before {
    content: '';
    position: absolute;
    left: 0;
    top: 4px;
    bottom: 4px;
    width: 3px;
    background: var(--pos-gold);
    border-radius: 0 3px 3px 0;
}

.cat-btn .cat-count {
    float: right;
    background: rgba(255,255,255,0.06);
    padding: 1px 8px;
    border-radius: 10px;
    font-size: 10px;
    color: rgba(255,255,255,0.3);
}

.pos-sidebar-tabs {
    display: flex;
    padding: 6px 10px 0;
    gap: 4px;
}
.s-tab {
    flex: 1;
    padding: 8px 6px;
    border: none;
    border-radius: 8px 8px 0 0;
    background: transparent;
    color: rgba(255,255,255,0.35);
    font-size: 11px;
    font-weight: 600;
    font-family: 'Inter', sans-serif;
    cursor: pointer;
    transition: all 0.2s;
    display: flex;
    align-items: center;
    justify-content: center;
    gap: 4px;
    position: relative;
}
.s-tab:hover {
    color: rgba(255,255,255,0.7);
    background: rgba(255,255,255,0.04);
}
.s-tab.active {
    color: var(--pos-gold);
    background: rgba(200,169,110,0.08);
}
.queue-badge {
    display: inline-flex;
    align-items: center;
    justify-content: center;
    min-width: 18px;
    height: 18px;
    padding: 0 5px;
    border-radius: 9px;
    background: var(--pos-gold);
    color: #1a0f0a;
    font-size: 10px;
    font-weight: 700;
    line-height: 1;
}
.pos-queue {
    flex: 1;
    overflow-y: auto;
    padding: 8px 10px;
}
.queue-card {
    background: rgba(255,255,255,0.04);
    border: 1px solid rgba(255,255,255,0.06);
    border-radius: 10px;
    padding: 12px 14px;
    margin-bottom: 8px;
    cursor: default;
    transition: all 0.15s;
}
.queue-card:hover {
    background: rgba(255,255,255,0.07);
    border-color: rgba(200,169,110,0.2);
}
.queue-card-header {
    display: flex;
    justify-content: space-between;
    align-items: center;
    margin-bottom: 6px;
}
.queue-order-num {
    font-size: 13px;
    font-weight: 700;
    color: #f5f0eb;
}
.queue-receipt {
    font-size: 10px;
    color: rgba(255,255,255,0.35);
}
.queue-card-body {
    display: flex;
    justify-content: space-between;
    align-items: center;
    margin-bottom: 6px;
}
.queue-customer {
    font-size: 12px;
    color: rgba(255,255,255,0.6);
}
.queue-items {
    font-size: 11px;
    color: rgba(255,255,255,0.4);
}
.queue-card-footer {
    display: flex;
    justify-content: space-between;
    align-items: center;
}
.queue-total {
    font-size: 16px;
    font-weight: 800;
    color: var(--pos-gold);
}
.queue-status {
    display: inline-flex;
    align-items: center;
    gap: 4px;
    padding: 3px 10px;
    border-radius: 6px;
    font-size: 10px;
    font-weight: 600;
    text-transform: uppercase;
    letter-spacing: 0.5px;
}
.queue-status.pending {
    background: rgba(241,196,15,0.15);
    color: #f1c40f;
}
.queue-status.preparing {
    background: rgba(52,152,219,0.15);
    color: #3498db;
}
.queue-status.ready {
    background: rgba(46,204,113,0.15);
    color: #2ecc71;
}
.queue-status-select {
    background: transparent;
    border: 1px solid rgba(255,255,255,0.12);
    border-radius: 5px;
    padding: 2px 6px;
    font-size: 10px;
    font-weight: 600;
    font-family: 'Inter', sans-serif;
    text-transform: uppercase;
    letter-spacing: 0.5px;
    color: inherit;
    cursor: pointer;
    outline: none;
    min-width: 90px;
    transition: border-color 0.15s;
}
.queue-status-select:hover {
    border-color: rgba(255,255,255,0.3);
}
.queue-status-select option {
    background: #2c1810;
    color: #f5f0eb;
    font-size: 10px;
    padding: 4px;
}
.queue-cashier {
    font-size: 10px;
    color: rgba(255,255,255,0.3);
    margin-top: 4px;
}
.queue-time {
    font-size: 10px;
    color: rgba(255,255,255,0.25);
}
.queue-empty {
    text-align: center;
    padding: 40px 16px;
    color: rgba(255,255,255,0.2);
}
.queue-empty i {
    font-size: 36px;
    display: block;
    margin-bottom: 10px;
}
.queue-empty p {
    font-size: 12px;
    margin: 0;
}

.pos-history {
    flex: 1;
    overflow-y: auto;
    padding: 8px 10px;
}
.hist-card {
    background: rgba(255,255,255,0.04);
    border: 1px solid rgba(255,255,255,0.06);
    border-radius: 10px;
    padding: 10px 12px;
    margin-bottom: 6px;
    cursor: pointer;
    transition: all 0.15s;
}
.hist-card:hover {
    background: rgba(255,255,255,0.07);
}
.hist-header {
    display: flex;
    justify-content: space-between;
    align-items: center;
}
.hist-order-num {
    font-size: 12px;
    font-weight: 700;
    color: #f5f0eb;
    margin-right: 10px;
}
.hist-receipt {
    font-size: 10px;
    color: rgba(255,255,255,0.35);
}
.hist-queue-num {
    display: inline-flex;
    align-items: center;
    justify-content: center;
    min-width: 32px;
    height: 20px;
    padding: 0 6px;
    border-radius: 5px;
    background: var(--pos-gold);
    color: #1a0f0a;
    font-size: 11px;
    font-weight: 800;
    margin-right: 8px;
    letter-spacing: 0.5px;
}
.hist-expand-icon {
    color: rgba(255,255,255,0.25);
    font-size: 12px;
    transition: transform 0.2s;
}
.hist-expanded .hist-expand-icon {
    transform: rotate(180deg);
}
.hist-meta {
    display: flex;
    gap: 12px;
    margin-top: 4px;
    font-size: 10px;
    color: rgba(255,255,255,0.45);
    flex-wrap: wrap;
}
.hist-collapse {
    display: none;
    margin-top: 8px;
    padding-top: 8px;
    border-top: 1px solid rgba(255,255,255,0.06);
}
.hist-expanded .hist-collapse {
    display: block;
}
.hist-time {
    font-size: 10px;
    color: rgba(255,255,255,0.3);
    margin-bottom: 8px;
}
.hist-items {
    margin-bottom: 8px;
}
.hist-item {
    padding: 6px 0;
    border-bottom: 1px solid rgba(255,255,255,0.04);
}
.hist-item:last-child {
    border-bottom: none;
}
.hist-item-top {
    display: flex;
    justify-content: space-between;
    align-items: center;
}
.hist-item-name {
    font-size: 11px;
    color: #f5f0eb;
    font-weight: 500;
}
.hist-item-qty {
    color: rgba(255,255,255,0.4);
    font-weight: 400;
}
.hist-item-price {
    font-size: 11px;
    color: rgba(255,255,255,0.7);
    font-weight: 600;
}
.hist-item-cust {
    font-size: 10px;
    color: rgba(255,255,255,0.35);
    margin-top: 2px;
}
.hist-item-addons {
    display: flex;
    flex-wrap: wrap;
    gap: 3px;
    margin-top: 3px;
}
.hist-addon-tag {
    display: inline-block;
    padding: 1px 6px;
    border-radius: 4px;
    background: rgba(200,169,110,0.1);
    color: rgba(200,169,110,0.7);
    font-size: 9px;
    font-weight: 500;
}
.hist-footer {
    display: flex;
    justify-content: space-between;
    align-items: center;
    margin-top: 6px;
    padding-top: 6px;
    border-top: 1px solid rgba(255,255,255,0.06);
}
.hist-pmt-status {
    font-size: 10px;
    font-weight: 600;
    text-transform: uppercase;
    letter-spacing: 0.5px;
    color: #2ecc71;
    padding: 2px 8px;
    border-radius: 4px;
    background: rgba(46,204,113,0.1);
}
.hist-total {
    font-size: 15px;
    font-weight: 800;
    color: var(--pos-gold);
}

.pos-menu {
    width: 50%;
    background: var(--pos-menu-bg);
    display: flex;
    flex-direction: column;
    overflow-y: auto;
}

.pos-menu-header {
    padding: 18px 24px 16px;
    background: #faf7f3;
    border-bottom: 1px solid rgba(0,0,0,0.04);
    display: flex;
    align-items: center;
    justify-content: space-between;
    flex-shrink: 0;
}

.pos-menu-header h2 {
    font-family: 'Playfair Display', serif;
    font-size: 18px;
    font-weight: 700;
    color: #2c1810;
    margin: 0;
}

.pos-menu-header .count {
    font-size: 12px;
    color: #8b7d6b;
    background: rgba(0,0,0,0.04);
    padding: 3px 12px;
    border-radius: 20px;
    font-weight: 500;
}

.pos-header-right {
    display: flex;
    align-items: center;
    gap: 10px;
}

.pos-clock {
    font-size: 12px;
    font-weight: 600;
    color: #2c1810;
    background: rgba(0,0,0,0.03);
    padding: 3px 12px;
    border-radius: 20px;
    font-variant-numeric: tabular-nums;
}

.pos-products {
    padding: 20px 24px 28px;
    display: grid;
    grid-template-columns: repeat(auto-fill, minmax(155px, 1fr));
    gap: 18px;
}

.product-card {
    background: #fffdfb;
    border-radius: 14px;
    box-shadow: 0 2px 8px rgba(44, 24, 16, 0.06);
    overflow: hidden;
    cursor: pointer;
    transition: transform 0.25s ease, box-shadow 0.25s ease;
    border: 1px solid rgba(0,0,0,0.04);
    position: relative;
}

.product-card:hover {
    transform: translateY(-5px);
    box-shadow: 0 12px 32px rgba(44, 24, 16, 0.12);
    border-color: var(--pos-gold);
}

.product-card.unavailable {
    opacity: 0.55;
    cursor: not-allowed;
}

.product-card .img-wrap {
    width: 100%;
    aspect-ratio: 1;
    background: #f5f0eb;
    display: flex;
    align-items: center;
    justify-content: center;
    overflow: hidden;
    position: relative;
    border-radius: 14px 14px 0 0;
}

.product-card .img-wrap img {
    width: 100%;
    height: 100%;
    object-fit: cover;
    transition: transform 0.3s ease;
    border-radius: 14px 14px 0 0;
}

.product-card:hover .img-wrap img {
    transform: scale(1.06);
}

.product-card .img-wrap .no-img {
    width: 40px;
    height: 40px;
    color: #c8b8a8;
}

.product-card .card-body {
    padding: 12px 14px 14px;
}

.product-card .card-body h6 {
    font-size: 13px;
    font-weight: 700;
    color: #2c1810;
    margin: 0 0 2px;
    white-space: nowrap;
    overflow: hidden;
    text-overflow: ellipsis;
}

.product-category {
    font-size: 10px;
    color: #b8a99a;
    margin-bottom: 5px;
    font-weight: 500;
}

.product-card .card-body .price {
    font-size: 16px;
    font-weight: 800;
    color: var(--pos-gold);
    margin-bottom: 6px;
}

.product-card .badge-avail {
    position: absolute;
    top: 8px;
    right: 8px;
    font-size: 9px;
    font-weight: 700;
    padding: 3px 9px;
    border-radius: 20px;
    letter-spacing: 0.3px;
    text-transform: uppercase;
}

.badge-avail.available {
    background: #e8f5e9;
    color: #2e7d32;
}

.badge-avail.unavailable {
    background: #fce4ec;
    color: #c62828;
}

.oos-overlay {
    position: absolute;
    inset: 0;
    background: rgba(255,255,255,0.65);
    display: flex;
    align-items: center;
    justify-content: center;
    backdrop-filter: blur(2px);
    border-radius: 14px 14px 0 0;
}
.oos-overlay span {
    font-size: 10px;
    font-weight: 700;
    text-transform: uppercase;
    letter-spacing: 0.5px;
    color: #c62828;
    background: rgba(255,255,255,0.8);
    padding: 4px 12px;
    border-radius: 6px;
}

.pos-cart {
    width: 30%;
    min-width: 300px;
    background: var(--pos-cart-bg);
    display: flex;
    flex-direction: column;
    border-left: 1px solid rgba(0,0,0,0.06);
}

.pos-cart-header {
    padding: 18px 20px 14px;
    border-bottom: 1px solid rgba(0,0,0,0.06);
    background: #faf7f3;
    flex-shrink: 0;
    display: flex;
    align-items: center;
    justify-content: space-between;
}

.pos-cart-header h3 {
    font-family: 'Playfair Display', serif;
    font-size: 16px;
    font-weight: 700;
    color: #2c1810;
    margin: 0;
}

.pos-cart-header .cart-count {
    background: #2c1810;
    color: #f5f0eb;
    font-size: 11px;
    font-weight: 600;
    padding: 2px 10px;
    border-radius: 20px;
}

.pos-cart-items {
    flex: 1;
    overflow-y: auto;
    padding: 8px 0;
}

.cart-item {
    display: flex;
    align-items: center;
    gap: 10px;
    padding: 10px 20px;
    border-bottom: 1px solid rgba(0,0,0,0.03);
    animation: slideIn 0.2s ease-out;
}

@keyframes slideIn {
    from { opacity: 0; transform: translateX(10px); }
    to { opacity: 1; transform: translateX(0); }
}

.cart-item-info {
    flex: 1;
    min-width: 0;
}

.cart-item-info .item-name {
    font-size: 13px;
    font-weight: 600;
    color: #2c1810;
    margin-bottom: 1px;
    white-space: nowrap;
    overflow: hidden;
    text-overflow: ellipsis;
}

.cart-item-info .item-price {
    font-size: 12px;
    color: var(--pos-gold);
    font-weight: 600;
}

.cart-item-qty {
    display: flex;
    align-items: center;
    gap: 6px;
}

.cart-item-qty .qty-btn {
    width: 26px;
    height: 26px;
    border-radius: 50%;
    border: 1px solid rgba(0,0,0,0.1);
    background: transparent;
    display: flex;
    align-items: center;
    justify-content: center;
    cursor: pointer;
    font-size: 13px;
    color: #5d4037;
    transition: all 0.15s;
    padding: 0;
    line-height: 1;
}

.cart-item-qty .qty-btn:hover {
    background: #2c1810;
    color: #f5f0eb;
    border-color: #2c1810;
}

.cart-item-qty .qty-val {
    font-size: 13px;
    font-weight: 600;
    color: #2c1810;
    min-width: 20px;
    text-align: center;
}

.cart-item-total {
    font-size: 13px;
    font-weight: 700;
    color: #2c1810;
    min-width: 50px;
    text-align: right;
}

.cart-item .item-details {
    display: block;
    font-size: 10px;
    color: #b8a99a;
    font-weight: 400;
    margin-top: 1px;
    line-height: 1.3;
    white-space: nowrap;
    overflow: hidden;
    text-overflow: ellipsis;
}

.cart-item .remove-btn {
    background: none;
    border: none;
    color: rgba(0,0,0,0.15);
    cursor: pointer;
    padding: 2px;
    font-size: 16px;
    line-height: 1;
    transition: color 0.15s;
    flex-shrink: 0;
}

.cart-item .remove-btn:hover {
    color: #c62828;
}

.cart-actions {
    display: flex;
    flex-direction: column;
    gap: 3px;
    flex-shrink: 0;
}

.action-btn {
    background: none;
    border: 1px solid #e0d5c9;
    border-radius: 5px;
    width: 28px;
    height: 24px;
    display: flex;
    align-items: center;
    justify-content: center;
    cursor: pointer;
    font-size: 12px;
    color: #8b7d6b;
    transition: all 0.15s;
    padding: 0;
}

.action-btn:hover {
    background: #2c1810;
    border-color: #2c1810;
    color: #f5f0eb;
}

.cart-empty {
    text-align: center;
    padding: 50px 20px;
    color: #b8a99a;
    display: flex;
    flex-direction: column;
    align-items: center;
    justify-content: center;
    min-height: 240px;
}

.cart-empty i {
    font-size: 48px;
    margin-bottom: 16px;
    display: block;
    opacity: 0.25;
}

.cart-empty p {
    font-size: 14px;
    margin: 0 0 4px;
    color: #b8a99a;
    font-weight: 500;
}

.cart-empty small {
    font-size: 11px;
    color: #d4c5b5;
}

.pos-cart-summary {
    padding: 16px 20px;
    border-top: 1px solid rgba(0,0,0,0.06);
    background: #faf7f3;
    flex-shrink: 0;
}

.summary-row {
    display: flex;
    justify-content: space-between;
    font-size: 13px;
    color: #5d4037;
    margin-bottom: 6px;
}

.summary-row.total {
    font-size: 16px;
    font-weight: 700;
    color: #2c1810;
    padding-top: 10px;
    border-top: 1px solid rgba(0,0,0,0.06);
    margin-top: 6px;
}

.summary-row.total .summary-val {
    color: var(--pos-gold);
}

.seg-group {
    display: flex;
    gap: 6px;
    flex-wrap: wrap;
}
.seg-group input {
    position: absolute;
    opacity: 0;
    width: 0;
    height: 0;
}
.seg-group label {
    display: inline-flex;
    align-items: center;
    justify-content: center;
    padding: 7px 16px;
    font-size: 12px;
    font-weight: 600;
    border-radius: 20px;
    border: 1.5px solid #d4c5b5;
    background: #fffdfb;
    color: #5d4037;
    cursor: pointer;
    transition: all 0.15s;
    font-family: 'Inter', sans-serif;
    user-select: none;
    white-space: nowrap;
}
.seg-group label:hover {
    border-color: #b8a080;
    background: #faf5ef;
}
.seg-group input:checked + label {
    background: #4e342e !important;
    border-color: #4e342e !important;
    color: #f5f0eb !important;
}
.seg-addon {
    display: block;
    font-size: 9px;
    font-weight: 600;
    color: #c8a96e;
    margin-top: 1px;
}
.seg-group input:checked + label .seg-addon {
    color: #e8d5a8;
}

.addon-card {
    position: relative;
    display: flex;
    align-items: center;
    gap: 10px;
    padding: 10px 12px;
    border: 1.5px solid #ede5db;
    border-radius: 10px;
    background: #fffdfb;
    cursor: pointer;
    transition: all 0.15s;
}
.addon-card:hover {
    border-color: #d4c5b5;
    background: #faf7f3;
}
.addon-card.has-quantity {
    border-color: #c8a96e;
    background: rgba(200,169,110,0.06);
}
.addon-card .addon-name {
    flex: 1;
    font-size: 12px;
    font-weight: 500;
    color: #2c1810;
}
.addon-card .addon-price {
    font-size: 11px;
    font-weight: 600;
    color: #c8a96e;
    white-space: nowrap;
}

.modal-product-summary {
    display: flex;
    gap: 16px;
    padding: 0 0 16px;
    margin-bottom: 16px;
    border-bottom: 1px solid #ede5db;
}
.modal-product-summary .summary-img {
    width: 90px;
    height: 90px;
    border-radius: 14px;
    background: #f5f0eb;
    flex-shrink: 0;
    overflow: hidden;
    display: flex;
    align-items: center;
    justify-content: center;
}
.modal-product-summary .summary-img img {
    width: 100%;
    height: 100%;
    object-fit: cover;
}
.modal-product-summary .summary-img svg {
    width: 36px;
    height: 36px;
    color: #c8b8a8;
}
.modal-product-summary .summary-info {
    flex: 1;
    min-width: 0;
    display: flex;
    flex-direction: column;
    justify-content: center;
}
.modal-product-summary .summary-info h3 {
    font-family: 'Playfair Display', serif;
    font-size: 17px;
    font-weight: 700;
    color: #2c1810;
    margin: 0 0 2px;
    line-height: 1.2;
}
.modal-product-summary .summary-info .cat-badge {
    display: inline-block;
    font-size: 10px;
    font-weight: 600;
    text-transform: uppercase;
    letter-spacing: 0.5px;
    color: #c8a96e;
    background: rgba(200,169,110,0.1);
    padding: 2px 10px;
    border-radius: 4px;
    margin-bottom: 4px;
    width: fit-content;
}
.modal-product-summary .summary-info .base-price {
    font-size: 20px;
    font-weight: 700;
    color: #c8a96e;
}

.modal-options-grid {
    display: grid;
    grid-template-columns: 1fr 1fr;
    gap: 14px 20px;
    margin-bottom: 14px;
}
.modal-option {
    margin-bottom: 10px;
}
.modal-option.full-width {
    grid-column: 1 / -1;
}
.modal-option .opt-label {
    display: block;
    font-size: 10px;
    font-weight: 600;
    color: #8b7d6b;
    text-transform: uppercase;
    letter-spacing: 0.8px;
    margin-bottom: 7px;
}

.addons-grid {
    display: grid;
    grid-template-columns: 1fr 1fr;
    gap: 8px;
}

.qty-summary-row {
    display: grid;
    grid-template-columns: 1fr 1fr;
    gap: 20px;
    margin-bottom: 14px;
    align-items: start;
}

.qty-control {
    display: inline-flex;
    align-items: center;
    background: #f5f0eb;
    border-radius: 10px;
    padding: 3px;
}
.qty-control button {
    width: 38px;
    height: 38px;
    border: none;
    border-radius: 8px;
    background: transparent;
    display: flex;
    align-items: center;
    justify-content: center;
    cursor: pointer;
    font-size: 18px;
    font-weight: 600;
    color: #5d4037;
    transition: all 0.15s;
    font-family: 'Inter', sans-serif;
}
.qty-control button:hover {
    background: #4e342e;
    color: #f5f0eb;
}
.qty-control .qty-value {
    min-width: 40px;
    text-align: center;
    font-size: 17px;
    font-weight: 700;
    color: #2c1810;
}

.order-summary-card {
    background: #faf5ef;
    border-radius: 12px;
    padding: 14px 16px;
}
.os-row {
    display: flex;
    justify-content: space-between;
    font-size: 12px;
    color: #5d4037;
    margin-bottom: 5px;
}
.os-row.os-total {
    font-size: 16px;
    font-weight: 700;
    color: #2c1810;
    padding-top: 8px;
    border-top: 1.5px solid #ede5db;
    margin-top: 4px;
    margin-bottom: 0;
}
.os-row.os-total .os-val {
    color: #c8a96e;
    font-size: 18px;
}
.os-row .os-val {
    font-weight: 600;
}

.notes-area {
    font-size: 13px;
    border: 1.5px solid #ede5db;
    border-radius: 10px;
    padding: 10px 12px;
    background: #fffdfb;
    color: #3e3a36;
    resize: none;
    font-family: 'Inter', sans-serif;
    width: 100%;
    transition: border-color 0.15s;
}
.notes-area:focus {
    outline: none;
    border-color: #c8a96e;
    box-shadow: 0 0 0 3px rgba(200,169,110,0.1);
}
.notes-area::placeholder {
    color: #b8a99a;
}

.modal-footer-bar {
    display: flex;
    gap: 10px;
    padding: 14px 24px;
    border-top: 1px solid #ede5db;
    background: #faf7f3;
}
.modal-btn {
    flex: 1;
    padding: 11px 16px;
    border-radius: 10px;
    font-size: 13px;
    font-weight: 600;
    font-family: 'Inter', sans-serif;
    cursor: pointer;
    transition: all 0.15s;
    display: inline-flex;
    align-items: center;
    justify-content: center;
    gap: 6px;
    border: none;
}
.modal-btn-cancel {
    background: #fffdfb;
    border: 1.5px solid #ede5db;
    color: #5d4037;
}
.modal-btn-cancel:hover {
    background: #f5f0eb;
}
.modal-btn-primary {
    background: linear-gradient(135deg, #4e342e, #3e2723);
    color: #f5f0eb;
}
.modal-btn-primary:hover {
    box-shadow: 0 4px 16px rgba(78,52,46,0.3);
}

@media (max-width: 576px) {
    .modal-options-grid {
        grid-template-columns: 1fr;
    }
    .addons-grid {
        grid-template-columns: 1fr;
    }
    .qty-summary-row {
        grid-template-columns: 1fr;
    }
    .modal-product-summary .summary-img {
        width: 70px;
        height: 70px;
    }
    .modal-product-summary .summary-info h3 {
        font-size: 15px;
    }
}

.review-card {
    border: 1.5px solid #ede5db;
    border-radius: 14px;
    background: #fffdfb;
    overflow: hidden;
    margin-bottom: 12px;
}
.review-card-body {
    display: flex;
    gap: 14px;
    padding: 14px;
}
.review-card-img {
    width: 70px;
    height: 70px;
    border-radius: 10px;
    background: #f5f0eb;
    flex-shrink: 0;
    overflow: hidden;
    display: flex;
    align-items: center;
    justify-content: center;
}
.review-card-img img {
    width: 100%;
    height: 100%;
    object-fit: cover;
}
.review-card-img svg {
    width: 28px;
    height: 28px;
    color: #c8b8a8;
}
.review-card-info {
    flex: 1;
    min-width: 0;
}
.review-card-name {
    font-size: 15px;
    font-weight: 700;
    color: #2c1810;
    font-family: 'Playfair Display', serif;
    margin-bottom: 6px;
}
.review-card-grid {
    display: grid;
    grid-template-columns: auto 1fr;
    gap: 2px 10px;
    font-size: 12px;
}
.review-card-grid .rc-label {
    color: #8b7d6b;
    font-weight: 500;
    white-space: nowrap;
}
.review-card-grid .rc-value {
    color: #2c1810;
    font-weight: 500;
}
.review-card-footer {
    display: flex;
    justify-content: space-between;
    align-items: center;
    padding: 10px 14px;
    background: #faf5ef;
    border-top: 1px solid #ede5db;
    font-size: 13px;
}
.review-card-footer .rc-qty {
    color: #5d4037;
    font-weight: 600;
}
.review-card-footer .rc-price {
    color: #8b7d6b;
}
.review-card-footer .rc-subtotal {
    color: #c8a96e;
    font-weight: 700;
    font-size: 15px;
}
.rc-actions {
    display: flex;
    gap: 4px;
    margin-left: 8px;
}
.rc-btn {
    width: 30px;
    height: 30px;
    border-radius: 8px;
    border: 1.5px solid #ede5db;
    background: #fffdfb;
    display: inline-flex;
    align-items: center;
    justify-content: center;
    cursor: pointer;
    transition: all 0.15s;
    font-size: 13px;
    color: #8b7d6b;
    padding: 0;
}
.rc-btn:hover {
    background: #f5f0eb;
    border-color: #d4c8b8;
}
.rc-edit:hover {
    color: #4e342e;
    border-color: #c8a96e;
}
.rc-remove:hover {
    color: #c0392b;
    border-color: #e8b4a8;
    background: #fdf2f0;
}

.review-summary-card {
    border: 1.5px solid #ede5db;
    border-radius: 14px;
    background: #fffdfb;
    box-shadow: 0 2px 8px rgba(0,0,0,0.04);
}
.review-summary-card .card-body {
    padding: 16px 18px;
}
.rsc-header {
    font-family: 'Playfair Display', serif;
    font-size: 15px;
    font-weight: 700;
    color: #2c1810;
    margin-bottom: 12px;
    padding-bottom: 10px;
    border-bottom: 1.5px solid #ede5db;
}
.rsc-row {
    display: flex;
    justify-content: space-between;
    align-items: center;
    font-size: 13px;
    color: #5d4037;
    padding: 4px 0;
}
.rsc-row span:last-child {
    font-weight: 600;
}
.rsc-grand-total {
    font-size: 17px;
    font-weight: 800;
    color: #2c1810;
    padding-top: 10px;
    margin-top: 8px;
    border-top: 2px solid #ede5db;
}
.rsc-grand-total span:last-child {
    font-size: 20px;
    font-weight: 800;
    color: #c8a96e;
}

.review-section-card {
    border: 1.5px solid #ede5db;
    border-radius: 14px;
    background: #fffdfb;
    margin-top: 10px;
}
.review-section-card .card-body {
    padding: 14px 18px;
}
.review-select {
    width: 100%;
    padding: 10px 12px;
    border: 1.5px solid #ede5db;
    border-radius: 10px;
    font-size: 13px;
    font-family: 'Inter', sans-serif;
    color: #2c1810;
    background: #fffdfb;
    outline: none;
    cursor: pointer;
    transition: border-color 0.15s;
}
.review-select:focus {
    border-color: #c8a96e;
    box-shadow: 0 0 0 3px rgba(200,169,110,0.1);
}
.promo-row {
    display: flex;
    gap: 8px;
    margin-top: 10px;
    align-items: stretch;
}
.review-input {
    flex: 1;
    padding: 10px 12px;
    border: 1.5px solid #ede5db;
    border-radius: 10px;
    font-size: 13px;
    font-family: 'Inter', sans-serif;
    color: #2c1810;
    background: #fffdfb;
    outline: none;
    transition: border-color 0.15s;
}
.review-input:focus {
    border-color: #c8a96e;
    box-shadow: 0 0 0 3px rgba(200,169,110,0.1);
}
.review-input::placeholder {
    color: #b8a99a;
}
.review-apply-btn {
    padding: 10px 18px;
    border: none;
    border-radius: 10px;
    background: linear-gradient(135deg, #4e342e, #3e2723);
    color: #f5f0eb;
    font-size: 13px;
    font-weight: 600;
    font-family: 'Inter', sans-serif;
    cursor: pointer;
    transition: all 0.15s;
    white-space: nowrap;
}
.review-apply-btn:hover {
    box-shadow: 0 4px 16px rgba(78,52,46,0.3);
}
.discount-feedback {
    display: none;
    margin-top: 8px;
    font-size: 12px;
    font-weight: 600;
}
.discount-feedback.success,
.discount-feedback.error {
    display: block;
}
.discount-feedback.success {
    color: #2E7D32;
}
.discount-feedback.error {
    color: #C62828;
}
.walkin-discount-attestation {
    display: flex;
    align-items: flex-start;
    gap: 8px;
    margin-top: 10px;
    color: #68462e;
    font-size: 12px;
    line-height: 1.45;
}
.walkin-discount-attestation input {
    flex: 0 0 auto;
    margin-top: 2px;
    accent-color: #6b8f71;
}
.discount-hint {
    margin-top: 8px;
    font-size: 11px;
    line-height: 1.5;
    color: #8b7d6b;
    word-break: break-word;
}
.cust-type-row {
    display: flex;
    gap: 18px;
    margin-bottom: 2px;
}
.cust-radio {
    display: flex;
    align-items: center;
    gap: 6px;
    font-size: 13px;
    font-weight: 500;
    color: #2c1810;
    cursor: pointer;
}
.cust-radio input[type="radio"] {
    accent-color: #4e342e;
    width: 16px;
    height: 16px;
    cursor: pointer;
}

.pos-checkout-btn {
    width: 100%;
    padding: 12px;
    background: linear-gradient(135deg, #2c1810, #5d4037);
    border: none;
    border-radius: 10px;
    color: #f5f0eb;
    font-size: 14px;
    font-weight: 700;
    cursor: pointer;
    transition: all 0.2s;
    margin-top: 12px;
    font-family: 'Inter', sans-serif;
    letter-spacing: 0.3px;
}

.pos-checkout-btn:hover {
    transform: translateY(-1px);
    box-shadow: 0 6px 20px rgba(44, 24, 16, 0.3);
}

.pos-checkout-btn:disabled {
    opacity: 0.4;
    cursor: not-allowed;
    transform: none !important;
}

@media (max-width: 1200px) {
    .pos-sidebar { width: 22%; min-width: 200px; }
    .pos-menu { width: 48%; }
    .pos-cart { width: 30%; min-width: 260px; }
    .pos-products { grid-template-columns: repeat(auto-fill, minmax(130px, 1fr)); gap: 10px; }
}

@media (max-width: 992px) {
    .pos-wrapper { flex-direction: column; overflow-y: auto; }
    .pos-sidebar { width: 100%; min-width: unset; flex-direction: row; flex-wrap: wrap; max-height: 300px; border-right: none; border-bottom: 1px solid rgba(120,75,35,0.12); }
    .pos-brand { padding: 12px 14px; flex: 0 0 auto; display: flex; align-items: center; gap: 10px; border-bottom: none; }
    .pos-logo { width: 36px; height: 36px; margin: 0; }
    .pos-logo svg { width: 18px; height: 18px; }
    .pos-brand h1 { font-size: 13px; }
    .pos-brand p { display: none; }
    .pos-cashier { padding: 10px 12px; border-bottom: none; flex: 0 0 auto; }
    .pos-search-wrap { padding: 8px 10px; flex: 1; min-width: 150px; }
    .pos-kq-link { flex: 0 0 auto; margin: 4px 10px; padding: 5px 12px; font-size: 10px; }
    .pos-sidebar-tabs { flex: 1 1 100%; display: flex; padding: 0 8px; }
    .s-tab { font-size: 10px; padding: 6px 10px; border-radius: 0; }
    .pos-categories { flex: 1 1 100%; padding: 4px 8px; display: flex; gap: 4px; overflow-x: auto; }
    .pos-categories-label { display: none; }
    .cat-btn { white-space: nowrap; width: auto; padding: 5px 12px; font-size: 11px; }
    .cat-btn .cat-count { display: none; }
    .cat-btn.active::before { display: none; }
    .pos-queue { flex: 1 1 100%; padding: 4px 8px; max-height: 100px; overflow-y: auto; }
    .queue-card { padding: 8px 10px; margin-bottom: 4px; }
    .queue-card-header, .queue-card-body, .queue-card-footer { margin-bottom: 2px; }
    .queue-order-num { font-size: 11px; }
    .queue-total { font-size: 13px; }
    .queue-status-select { font-size: 9px; padding: 1px 4px; min-width: 70px; }
    .pos-history { flex: 1 1 100%; padding: 4px 8px; max-height: 100px; overflow-y: auto; }
    .hist-card { padding: 6px 8px; }
    .hist-order-num { font-size: 11px; }
    .hist-total { font-size: 13px; }
    .pos-menu { width: 100%; max-height: 50vh; }
    .pos-cart { width: 100%; min-width: unset; border-left: none; border-top: 1px solid rgba(0,0,0,0.06); max-height: 40vh; }
}

.pos-sidebar {
    background: #f1e8da;
    border-right-color: #e9e1d4;
    box-shadow: none;
    scrollbar-color: #d7cbbb transparent;
}

.pos-sidebar .pos-brand {
    display: grid;
    grid-template-columns: 34px minmax(0, 1fr);
    grid-template-rows: auto auto;
    align-items: center;
    column-gap: 10px;
    padding: 14px 16px;
    text-align: left;
    border-bottom-color: #e9e1d4;
}

.pos-sidebar .pos-logo {
    grid-row: 1 / 3;
    width: 34px;
    height: 34px;
    margin: 0;
    border: 0;
    border-radius: 9px;
    background: #d96b32;
    box-shadow: 0 2px 5px rgba(120, 75, 35, 0.16);
}

.pos-sidebar .pos-logo svg {
    width: 18px;
    height: 18px;
}

.pos-sidebar .pos-brand h1 {
    align-self: end;
    color: #3a271d;
    font-family: 'Inter', sans-serif;
    font-size: 16px;
    font-weight: 650;
    letter-spacing: -0.1px;
}

.pos-sidebar .pos-brand p {
    align-self: start;
    margin-top: 1px;
    color: #91877a;
    font-size: 12px;
    font-weight: 400;
    letter-spacing: 0.1px;
    text-transform: none;
}

.pos-sidebar .pos-cashier {
    order: 5;
    margin: auto 0 0;
    padding: 14px 16px;
    gap: 10px;
    border: 0;
    border-top: 1px solid #e9e1d4;
    background: transparent;
    box-shadow: none;
}

.pos-sidebar .pos-cashier-avatar {
    width: 32px;
    height: 32px;
    border: 1px solid #e8d5be;
    background: #ead9c5;
    color: #5a3719;
    font-size: 12px;
    box-shadow: none;
}

.pos-sidebar .pos-cashier-info {
    display: flex;
    flex-direction: column;
}

.pos-sidebar .pos-cashier-info .label {
    order: 2;
    display: block;
    color: #8d877e;
    font-size: 10px;
    font-weight: 400;
    letter-spacing: 0;
    text-transform: none;
}

.pos-sidebar .pos-cashier-info .name {
    order: 1;
    color: #3a271d;
    font-size: 12px;
    font-weight: 550;
}

.pos-sidebar .pos-cashier-info .time {
    color: #8d7965;
}

.pos-search-wrap {
    order: 2;
    padding: 14px 12px 10px;
}

.pos-search-wrap .input-group {
    min-height: 38px;
    border: 1px solid #e9e1d4;
    border-radius: 9px;
    background: #fffdf9;
    box-shadow: none;
}

.pos-search-wrap .input-group:focus-within {
    border-color: #cf875c;
    box-shadow: 0 0 0 2px rgba(217, 107, 50, 0.1);
}

.pos-search-wrap .input-group-text {
    padding-left: 13px;
    color: #9c9184;
}

.pos-search-wrap .form-control {
    color: #3a271d;
    font-size: 12px;
}

.pos-search-wrap .form-control::placeholder {
    color: #9c9387;
}

.pos-sidebar-tabs {
    order: 3;
    padding: 4px 10px 0;
}

.pos-sidebar .s-tab {
    min-height: 38px;
    justify-content: flex-start;
    padding: 8px 11px;
    border: 1px solid transparent;
    border-radius: 9px;
    background: transparent;
    color: #665f56;
    font-size: 12px;
}

.pos-sidebar .s-tab:hover,
.pos-sidebar .s-tab.active {
    border-color: #ebe2d5;
    background: #fffdf9;
    color: #342b22;
    box-shadow: 0 1px 3px rgba(68, 48, 30, 0.045);
}

.pos-sidebar .s-tab.active::before {
    content: '';
    position: absolute;
    left: -10px;
    top: 8px;
    bottom: 8px;
    width: 3px;
    border-radius: 0 3px 3px 0;
    background: #d96b32;
}

.pos-sidebar .s-tab.active i {
    color: #d96b32;
}

.pos-categories {
    order: 4;
    flex: 1 1 auto;
    min-height: 0;
    padding: 20px 10px 16px;
}

.pos-categories-label {
    padding: 4px 10px 9px;
    color: #9a9186;
    font-size: 9px;
    letter-spacing: 1.15px;
}

.pos-sidebar .cat-btn {
    display: flex;
    align-items: center;
    gap: 7px;
    min-height: 38px;
    padding: 5px 9px;
    margin-bottom: 3px;
    border: 1px solid transparent;
    border-radius: 9px;
    background: transparent;
    color: #655e55;
    font-size: 12px;
    font-weight: 450;
    box-shadow: none;
}

.pos-sidebar .cat-btn > i {
    display: inline-flex;
    align-items: center;
    justify-content: center;
    width: 24px;
    height: 24px;
    flex: 0 0 24px;
    margin: 0 !important;
    border: 0;
    border-radius: 6px;
    background: transparent;
    color: #82796e;
    font-size: 15px;
    text-align: center;
}

.pos-sidebar .cat-btn:hover {
    border-color: #ebe2d5;
    background: rgba(255, 253, 249, 0.72);
    color: #342b22;
    box-shadow: none;
}

.pos-sidebar .cat-btn:hover > i {
    background: transparent;
    color: #d96b32;
}

.pos-sidebar .cat-btn.active {
    border-color: #ebe2d5;
    background: #fffdf9;
    color: #342b22;
    font-weight: 600;
    box-shadow: 0 1px 3px rgba(68, 48, 30, 0.045);
}

.pos-sidebar .cat-btn.active > i {
    border-color: transparent;
    background: transparent;
    color: #d96b32;
}

.pos-sidebar .cat-btn:focus-visible,
.pos-sidebar .s-tab:focus-visible {
    outline: 2px solid #b97a45;
    outline-offset: 2px;
}

.pos-sidebar .cat-btn.active::before {
    left: -10px;
    top: 7px;
    bottom: 7px;
    width: 3px;
    border-radius: 0 3px 3px 0;
    background: #d96b32;
}

.pos-sidebar .cat-btn .cat-count {
    display: inline-flex;
    align-items: center;
    justify-content: center;
    min-width: 22px;
    min-height: 20px;
    margin-left: auto;
    padding: 1px 6px;
    border: 0;
    border-radius: 7px;
    background: #eee7dc;
    color: #81786c;
    font-size: 9px;
    font-variant-numeric: tabular-nums;
}

.pos-sidebar .cat-btn.active .cat-count {
    background: #f1e8dc;
    color: #69452c;
}

.pos-cart {
    background: #fffdf9;
    border-left-color: rgba(90, 55, 25, 0.1);
    box-shadow: -10px 0 28px rgba(54, 35, 20, 0.045);
}

.pos-cart-header {
    min-height: 72px;
    padding: 18px 20px;
    border-bottom-color: #eee5da;
    background: linear-gradient(180deg, #fffdf9, #faf5ed);
}

.pos-cart-header h3 {
    font-size: 18px;
    letter-spacing: -0.2px;
}

.pos-cart-header h3 i {
    color: #9a5e2e;
}

.pos-cart-header .cart-count {
    display: inline-flex;
    align-items: center;
    justify-content: center;
    min-width: 30px;
    min-height: 28px;
    padding: 0 9px;
    border: 1px solid rgba(154, 94, 46, 0.15);
    background: #f2e6d5;
    color: #6b432b;
    font-variant-numeric: tabular-nums;
}

.pos-cart-items {
    padding: 12px 10px;
    scrollbar-color: #d8c6b0 transparent;
}

.pos-cart .cart-item {
    position: relative;
    display: grid;
    grid-template-columns: minmax(0, 1fr) auto;
    align-items: center;
    column-gap: 12px;
    row-gap: 10px;
    margin: 0 4px 10px;
    padding: 15px 14px 13px;
    border: 1px solid #eee5da;
    border-radius: 14px;
    background: #fffefa;
    box-shadow: 0 3px 12px rgba(74, 48, 28, 0.045);
}

.pos-cart .cart-item-info {
    grid-column: 1 / -1;
    padding-right: 24px;
}

.pos-cart .cart-item-info .item-name {
    margin-bottom: 4px;
    color: #3a271d;
    font-size: 13px;
    font-weight: 700;
}

.pos-cart .cart-item-info .item-price {
    color: #9a5e2e;
    font-size: 12px;
}

.pos-cart .cart-item .item-details {
    color: #8c7966;
}

.pos-cart .cart-item-qty {
    grid-column: 1;
    gap: 7px;
    width: fit-content;
    padding: 3px;
    border: 1px solid #eee5da;
    border-radius: 999px;
    background: #faf5ed;
}

.pos-cart .cart-item-qty .qty-btn {
    width: 25px;
    height: 25px;
    border-color: transparent;
    background: #fffdf9;
    color: #6b432b;
}

.pos-cart .cart-item-qty .qty-btn:hover {
    border-color: #5a3719;
    background: #5a3719;
    color: #fff8eb;
}

.pos-cart .cart-item-qty .qty-val {
    color: #3a271d;
    font-size: 12px;
}

.pos-cart .cart-item-total {
    grid-column: 2;
    color: #3a271d;
    font-size: 15px;
    font-variant-numeric: tabular-nums;
}

.pos-cart .cart-item .remove-btn {
    position: absolute;
    top: 10px;
    right: 10px;
    display: inline-flex;
    align-items: center;
    justify-content: center;
    width: 25px;
    height: 25px;
    padding: 0;
    border: 1px solid transparent;
    border-radius: 8px;
    color: #a28e7a;
    font-size: 17px;
}

.pos-cart .cart-item .remove-btn:hover {
    border-color: #f0d7ce;
    background: #fff2ee;
    color: #a33d2d;
}

.pos-cart .cart-actions {
    grid-column: 1 / -1;
    flex-direction: row;
    gap: 6px;
    padding-top: 1px;
}

.pos-cart .action-btn {
    width: 30px;
    height: 28px;
    border-color: #eadfce;
    border-radius: 8px;
    color: #80674f;
}

.pos-cart .action-btn:hover {
    border-color: #5a3719;
    background: #5a3719;
    color: #fff8eb;
}

.pos-cart .cart-empty {
    min-height: 280px;
    padding: 36px 22px;
}

.pos-cart .cart-empty i {
    display: flex;
    align-items: center;
    justify-content: center;
    width: 78px;
    height: 78px;
    margin-bottom: 18px;
    border: 1px solid #eadfce;
    border-radius: 26px;
    background: linear-gradient(145deg, #fffefa, #f3e7d7);
    box-shadow: 0 9px 24px rgba(90, 55, 25, 0.08);
    color: #a87345;
    font-size: 34px;
    opacity: 1;
}

.pos-cart .cart-empty p {
    color: #4a3324;
    font-size: 14px;
    font-weight: 700;
}

.pos-cart .cart-empty small {
    color: #9b8977;
    font-size: 11px;
}

.pos-cart-summary {
    padding: 17px 20px 20px;
    border-top-color: #eee5da;
    background: linear-gradient(180deg, #fffdf9, #faf5ed);
}

.pos-cart-summary .summary-row {
    margin-bottom: 8px;
    color: #806c58;
    font-size: 12px;
}

.pos-cart-summary .summary-row .summary-val {
    color: #4a3324;
    font-weight: 600;
    font-variant-numeric: tabular-nums;
}

.pos-cart-summary .summary-row.total {
    padding-top: 12px;
    margin-top: 10px;
    border-top-color: #e7d9c6;
    color: #3a271d;
    font-size: 15px;
}

.pos-cart-summary .summary-row.total .summary-val {
    color: #9a5e2e;
    font-size: 18px;
    font-weight: 800;
}

.pos-cart .pos-checkout-btn {
    min-height: 48px;
    margin-top: 14px;
    border: 1px solid rgba(255, 255, 255, 0.12);
    border-radius: 13px;
    background: linear-gradient(135deg, #5a3719, #3a271d);
    box-shadow: 0 8px 18px rgba(58, 39, 29, 0.16);
    font-size: 13px;
    letter-spacing: 0.15px;
}

.pos-cart .pos-checkout-btn:hover:not(:disabled) {
    background: linear-gradient(135deg, #6b4323, #4a3022);
    box-shadow: 0 11px 22px rgba(58, 39, 29, 0.23);
}

.pos-cart .pos-checkout-btn:disabled {
    box-shadow: none;
}

#customizeModal .customize-dialog {
    width: min(760px, calc(100vw - 32px));
    max-width: 760px;
    max-height: 90vh;
    margin: 1rem auto;
}

#customizeModal .customize-content {
    max-height: 90vh;
    border: 1px solid rgba(120, 75, 35, 0.12);
    border-radius: 28px;
    overflow: hidden;
    background: #fffdf9;
    box-shadow: 0 28px 80px rgba(42, 27, 16, 0.28);
    font-family: 'Poppins', sans-serif;
}

#customizeModal .customize-header {
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: 18px;
    padding: 21px 26px 19px;
    border: 0;
    border-bottom: 1px solid #eee5da;
    background:
        radial-gradient(circle at 92% 10%, rgba(201, 164, 119, 0.17) 0 42px, transparent 43px),
        radial-gradient(circle at 97% 100%, rgba(201, 164, 119, 0.12) 0 72px, transparent 73px),
        linear-gradient(115deg, #f8eddd 0%, #fffaf2 58%, #fffdf9 100%);
}

#customizeModal .customize-heading {
    min-width: 0;
}

#customizeModal .customize-header .modal-title {
    display: flex;
    align-items: center;
    gap: 11px;
    margin: 0 0 4px;
    color: #3a271d;
    font-family: 'Poppins', sans-serif;
    font-size: 21px;
    font-weight: 700;
    letter-spacing: -0.35px;
}

#customizeModal .customize-header .modal-title i {
    display: inline-flex;
    align-items: center;
    justify-content: center;
    width: 40px;
    height: 40px;
    border: 1px solid rgba(154, 94, 46, 0.12);
    border-radius: 14px;
    background: linear-gradient(145deg, #fffaf0, #ead6b9);
    box-shadow: inset 0 1px rgba(255,255,255,.9), 0 5px 12px rgba(90,55,25,.08);
    color: #8d592f;
    font-size: 18px;
}

#customizeModal .customize-kicker {
    display: block;
    margin: 0 0 4px 51px;
    color: #a16d3e;
    font-size: 9px;
    font-weight: 800;
    letter-spacing: 1.65px;
    line-height: 1.2;
}

#customizeModal .customize-subtitle {
    margin: 0 0 0 51px;
    color: #806c58;
    font-size: 12px;
    font-weight: 500;
    letter-spacing: .1px;
}

#customizeModal .customize-header .btn-close {
    width: 38px;
    height: 38px;
    margin: 0;
    padding: 0;
    border: 1px solid #e8d8c3;
    border-radius: 13px;
    background-color: rgba(255, 253, 249, .85);
    background-size: 11px;
    opacity: 0.75;
    flex: 0 0 auto;
}

#customizeModal .customize-header .btn-close:hover {
    border-color: #d4bd9f;
    background-color: #f5ecdf;
    opacity: 1;
}

#customizeModal .customize-body {
    max-height: calc(90vh - 142px);
    padding: 22px 26px 14px;
    overflow-y: auto;
    overscroll-behavior: contain;
    background:
        radial-gradient(circle at 0 0, rgba(233, 213, 184, .18), transparent 190px),
        #fffdf9;
}

#customizeModal .modal-product-summary {
    align-items: center;
    gap: 17px;
    padding: 14px;
    margin: 0 0 18px;
    border: 1px solid #eee2d1;
    border-radius: 18px;
    background: linear-gradient(115deg, #fffaf1, #fffdf9 72%);
    box-shadow: inset 0 1px rgba(255,255,255,.95), 0 7px 18px rgba(90,55,25,.045);
}

#customizeModal .modal-product-summary .summary-img {
    width: 104px;
    height: 104px;
    border: 1px solid #eadfce;
    border-radius: 15px;
    background: radial-gradient(circle at 35% 25%, #fff8ed, #ead7bf);
    box-shadow: inset 0 1px rgba(255, 255, 255, 0.8), 0 7px 16px rgba(90, 55, 25, 0.1);
}

#customizeModal .modal-product-summary .summary-info .cat-badge {
    margin-bottom: 7px;
    border: 1px solid rgba(154, 94, 46, 0.12);
    border-radius: 999px;
    background: #f7ecdd;
    color: #8c592f;
}

#customizeModal .modal-product-summary .summary-info h3 {
    color: #3a271d;
    font-size: 20px;
}

#customizeModal .modal-product-summary .summary-info .base-price {
    color: #9a5e2e;
    font-size: 18px;
}

#customizeModal .modal-option .opt-label {
    margin-bottom: 9px;
    color: #806c58;
    font-size: 10px;
    font-weight: 800;
    letter-spacing: 1.15px;
}

#customizeModal .modal-options-grid .modal-option,
#customizeModal .modal-body > .modal-option.full-width {
    padding: 13px 14px;
    border: 1px solid #eee5da;
    border-radius: 15px;
    background: rgba(255, 254, 250, .88);
    box-shadow: 0 3px 10px rgba(90, 55, 25, .025);
    transition: border-color .18s ease, box-shadow .18s ease, transform .18s ease;
}

#customizeModal .modal-options-grid .modal-option:hover,
#customizeModal .modal-body > .modal-option.full-width:hover {
    border-color: #e2ceb3;
    box-shadow: 0 7px 18px rgba(90, 55, 25, .055);
    transform: translateY(-1px);
}

#customizeModal .seg-group {
    gap: 6px;
}

#customizeModal .seg-group label {
    min-height: 38px;
    padding: 8px 12px;
    border: 1px solid #e8d8c3;
    border-radius: 11px;
    background: #fffdfa;
    color: #604832;
    box-shadow: 0 1px 2px rgba(58,39,29,.035);
    transition: border-color .16s ease, background .16s ease, color .16s ease, transform .16s ease, box-shadow .16s ease;
}

#customizeModal .seg-group label:hover {
    border-color: #bd9466;
    background: #fbf5eb;
    transform: translateY(-1px);
}

#customizeModal .seg-group input:checked + label {
    border-color: #bd9466 !important;
    background: linear-gradient(135deg, #ead7ba, #d6b58a) !important;
    color: #493627 !important;
    box-shadow: 0 3px 9px rgba(90,55,25,.1);
}

#customizeModal .seg-group input:checked + label .seg-addon {
    color: #704b2d;
}

#customizeModal .addons-grid {
    gap: 9px;
}

#customizeModal .addon-card {
    min-height: 48px;
    padding: 11px 13px;
    border-color: #eee2d1;
    border-radius: 13px;
    background: linear-gradient(145deg, #fffefa, #fffaf2);
    box-shadow: 0 2px 6px rgba(90,55,25,.025);
}

#customizeModal .addon-card:hover {
    border-color: #c9a477 !important;
    background: linear-gradient(145deg, #fff8e9, #f8edda) !important;
    box-shadow: 0 5px 12px rgba(90,55,25,.07);
}

#customizeModal .addon-card.has-quantity {
    border-color: #c49a6c !important;
    background: linear-gradient(145deg, #f8edda, #ead4b3) !important;
    box-shadow: 0 4px 10px rgba(90,55,25,.06);
}

#customizeModal .addon-card {
    display: grid;
    grid-template-columns: minmax(0, 1fr) auto;
    gap: 5px 10px;
    align-items: center;
    cursor: default;
}

#customizeModal .addon-card .addon-name {
    grid-column: 1;
    grid-row: 1;
    color: #493627;
}

#customizeModal .addon-card .addon-price {
    grid-column: 1;
    grid-row: 2;
    justify-self: start;
    color: #9a5e2e;
}

#customizeModal .addon-quantity-control {
    display: inline-flex;
    grid-column: 2;
    grid-row: 1 / span 2;
    align-items: center;
    gap: 7px;
    padding: 3px;
    border: 1px solid #eadcc9;
    border-radius: 10px;
    background: rgba(255, 253, 249, .85);
}

#customizeModal .addon-quantity-control button {
    display: inline-flex;
    align-items: center;
    justify-content: center;
    width: 27px;
    height: 27px;
    padding: 0;
    border: 0;
    border-radius: 7px;
    background: #f5ead9;
    color: #6b432b;
    font: inherit;
    font-size: 15px;
    font-weight: 700;
    line-height: 1;
    cursor: pointer;
    transition: background .16s ease, color .16s ease, transform .16s ease;
}

#customizeModal .addon-quantity-control button:hover:not(:disabled) {
    background: #5a3719;
    color: #fff8eb;
    transform: translateY(-1px);
}

#customizeModal .addon-quantity-control button:disabled {
    color: #b7a894;
    cursor: not-allowed;
}

#customizeModal .addon-quantity-value {
    min-width: 16px;
    color: #3a271d;
    font-size: 12px;
    font-weight: 700;
    text-align: center;
}

#customizeModal .qty-control {
    border: 1px solid #eadcc9;
    border-radius: 14px;
    background: linear-gradient(145deg, #fffaf1, #f5ead9);
    box-shadow: inset 0 1px rgba(255,255,255,.85);
}

#customizeModal .qty-control button {
    width: 36px;
    height: 36px;
    border-radius: 9px;
    color: #6b432b;
}

#customizeModal .qty-control button:hover {
    background: #5a3719;
    color: #fff8eb;
}

#customizeModal .qty-control .qty-value {
    color: #3a271d;
}

#customizeModal .order-summary-card {
    border: 1px solid #e8d8c3;
    border-radius: 16px;
    background:
        radial-gradient(circle at 100% 0, rgba(201,164,119,.14), transparent 90px),
        linear-gradient(145deg, #fbf5eb, #fffefa);
    box-shadow: inset 0 1px rgba(255, 255, 255, 0.8), 0 5px 14px rgba(90,55,25,.04);
}

#customizeModal .os-row {
    color: #806c58;
}

#customizeModal .os-row.os-total {
    border-top-color: #e7d9c6;
    color: #3a271d;
}

#customizeModal .os-row.os-total .os-val {
    color: #9a5e2e;
}

#customizeModal .notes-area {
    min-height: 68px;
    border-color: #e8d8c3;
    border-radius: 14px;
    background: linear-gradient(145deg, #fffefa, #fffaf2);
    color: #493627;
}

#customizeModal .notes-area:focus {
    border-color: #b97a45;
    box-shadow: 0 0 0 3px rgba(185, 122, 69, 0.12);
}

#customizeModal .modal-footer-bar {
    gap: 12px;
    padding: 15px 26px;
    border-top-color: #eee5da;
    background: linear-gradient(180deg, #fffdf9, #f8f0e5);
}

#customizeModal .modal-btn {
    min-height: 44px;
    border-radius: 12px;
    font-size: 13px;
}

#customizeModal .modal-btn-cancel {
    border-color: #e6d8c6;
    background: #fffefa;
    color: #6b513c;
}

#customizeModal .modal-btn-cancel:hover {
    border-color: #d3b998;
    background: #f6eddf;
}

#customizeModal .modal-btn-primary {
    background: linear-gradient(115deg, #e5c59b, #d2a779 48%, #bd8f60);
    box-shadow: 0 7px 16px rgba(120, 75, 35, 0.17);
    color: #493627;
}

#customizeModal .modal-btn-primary:hover {
    background: linear-gradient(115deg, #edd4af, #dfb98e 48%, #c99b6d);
    box-shadow: 0 10px 20px rgba(120, 75, 35, 0.22);
    transform: translateY(-1px);
}

@media (max-width: 992px) {
    .pos-sidebar .pos-brand {
        display: flex;
        flex: 0 0 auto;
        align-items: center;
        gap: 10px;
        padding: 12px 14px;
    }

    .pos-sidebar .pos-logo {
        width: 36px;
        height: 36px;
    }

    .pos-sidebar .pos-logo svg {
        width: 18px;
        height: 18px;
    }

    .pos-sidebar .pos-brand h1 {
        align-self: auto;
        font-size: 13px;
    }

    .pos-sidebar .pos-brand p {
        display: none;
    }

    .pos-sidebar .pos-cashier {
        flex: 0 0 auto;
        margin: 6px 8px;
        padding: 8px 10px;
    }

    .pos-search-wrap {
        min-width: 150px;
        padding: 8px 10px;
    }

    .pos-sidebar-tabs {
        padding: 0 8px;
    }

    .pos-sidebar .s-tab {
        min-height: 32px;
        justify-content: center;
        padding: 6px 10px;
        border-radius: 8px;
        font-size: 12px;
    }

    .pos-categories {
        padding: 4px 8px;
    }

    .pos-sidebar .cat-btn {
        display: block;
        min-height: 0;
        padding: 5px 12px;
        margin-bottom: 0;
        border: 0;
        border-radius: 999px;
        font-size: 11px;
    }

    .pos-sidebar .cat-btn > i {
        width: auto;
        margin-right: 5px !important;
    }

    .pos-sidebar .cat-btn .cat-count {
        display: none;
    }

    .pos-sidebar .cat-btn.active::before {
        display: none;
    }
}

@media (max-width: 576px) {
    #customizeModal .customize-dialog {
        width: calc(100vw - 20px);
        max-width: none;
        max-height: calc(100vh - 20px);
        margin: 10px auto;
    }

    #customizeModal .customize-content {
        max-height: calc(100vh - 20px);
        border-radius: 24px;
    }

    #customizeModal .customize-header {
        padding: 15px 16px 13px;
    }

    #customizeModal .customize-header .modal-title {
        gap: 8px;
        font-size: 18px;
    }

    #customizeModal .customize-header .modal-title i {
        width: 34px;
        height: 34px;
        border-radius: 11px;
        font-size: 16px;
    }

    #customizeModal .customize-kicker,
    #customizeModal .customize-subtitle {
        margin-left: 42px;
    }

    #customizeModal .customize-subtitle {
        font-size: 11px;
    }

    #customizeModal .customize-body {
        max-height: calc(100vh - 126px);
        padding: 16px 16px 10px;
    }

    #customizeModal .modal-product-summary .summary-img {
        width: 76px;
        height: 76px;
        border-radius: 14px;
    }

    #customizeModal .modal-product-summary .summary-info h3 {
        font-size: 16px;
    }

    #customizeModal .modal-footer-bar {
        gap: 8px;
        padding: 12px 16px;
    }

    #customizeModal .modal-btn {
        padding: 10px 8px;
        font-size: 14px;
    }
}

.pos-sidebar {
    width: 21%;
    min-width: 260px;
    background: #f1e8da;
    border-right-color: #e5dccd;
}

.pos-sidebar .pos-brand {
    grid-template-columns: 44px minmax(0, 1fr);
    column-gap: 12px;
    padding: 22px 20px;
}

.pos-sidebar .pos-logo {
    width: 44px;
    height: 44px;
    border-radius: 12px;
}

.pos-sidebar .pos-logo svg {
    width: 23px;
    height: 23px;
}

.pos-sidebar .pos-brand h1 {
    font-size: 17px;
    letter-spacing: 0;
}

.pos-sidebar .pos-brand p {
    margin-top: 3px;
    font-size: 13px;
}

.pos-sidebar .pos-cashier {
    padding: 16px 20px;
    gap: 12px;
}

.pos-sidebar .pos-cashier-avatar {
    width: 38px;
    height: 38px;
    font-size: 14px;
}

.pos-sidebar .pos-cashier-info .label {
    font-size: 11px;
}

.pos-sidebar .pos-cashier-info .name {
    font-size: 14px;
}

.pos-sidebar .pos-cashier-info .time {
    font-size: 12px;
}

.pos-search-wrap {
    padding: 18px 16px 12px;
}

.pos-search-wrap .input-group {
    min-height: 44px;
    border-radius: 11px;
}

.pos-search-wrap .input-group-text {
    padding-left: 14px;
    font-size: 15px;
}

.pos-search-wrap .form-control {
    padding-top: 10px;
    padding-bottom: 10px;
    font-size: 14px;
}

.pos-sidebar-tabs {
    padding: 10px 12px 0;
}

.pos-sidebar .s-tab {
    min-height: 44px;
    padding: 9px 13px;
    border-radius: 10px;
    font-size: 14px;
}

.pos-sidebar .s-tab i {
    font-size: 16px;
}

.pos-categories {
    padding: 20px 12px 18px;
}

.pos-categories-label {
    padding: 4px 11px 12px;
    font-size: 11px;
    font-weight: 700;
    letter-spacing: 1.15px;
}

.pos-sidebar .cat-btn {
    gap: 10px;
    min-height: 46px;
    padding: 7px 10px;
    margin-bottom: 5px;
    border-radius: 10px;
    font-size: 14px;
    font-weight: 500;
}

.pos-sidebar .cat-btn > i {
    width: 28px;
    height: 28px;
    flex-basis: 28px;
    font-size: 16px;
}

.pos-sidebar .cat-btn .cat-count {
    min-width: 26px;
    min-height: 23px;
    padding: 2px 7px;
    font-size: 11px;
}

@media (max-width: 1200px) and (min-width: 993px) {
    .pos-sidebar {
        width: 22%;
        min-width: 250px;
    }
}

@media (max-width: 992px) {
    .pos-sidebar {
        display: grid;
        grid-template-columns: minmax(0, 1fr) minmax(0, 1fr);
        align-items: center;
        gap: 0;
        width: 100%;
        min-width: 0;
        max-height: none;
        overflow: visible;
        border-right: 0;
        border-bottom: 1px solid #e5dccd;
    }

    .pos-sidebar .pos-brand {
        grid-column: 1;
        grid-row: 1;
        display: grid;
        grid-template-columns: 38px minmax(0, 1fr);
        padding: 14px 16px;
        border-bottom: 0;
    }

    .pos-sidebar .pos-logo {
        width: 38px;
        height: 38px;
    }

    .pos-sidebar .pos-logo svg {
        width: 20px;
        height: 20px;
    }

    .pos-sidebar .pos-brand h1 {
        font-size: 15px;
    }

    .pos-sidebar .pos-brand p {
        display: block;
        font-size: 12px;
    }

    .pos-sidebar .pos-cashier {
        grid-column: 2;
        grid-row: 1;
        justify-self: end;
        margin: 0;
        padding: 10px 16px;
        border: 0;
    }

    .pos-sidebar .pos-cashier-avatar {
        width: 34px;
        height: 34px;
        font-size: 14px;
    }

    .pos-sidebar .pos-cashier-info .name {
        font-size: 13px;
    }

    .pos-sidebar .pos-cashier-info .label {
        font-size: 10px;
    }

    .pos-sidebar .pos-cashier-info .time {
        display: none;
    }

    .pos-search-wrap {
        grid-column: 1 / -1;
        grid-row: 2;
        padding: 4px 14px 10px;
    }

    .pos-sidebar-tabs {
        grid-column: 1 / -1;
        grid-row: 3;
        padding: 0 14px;
    }

    .pos-sidebar .s-tab {
        min-height: 42px;
        font-size: 14px;
    }

    .pos-categories {
        grid-column: 1 / -1;
        grid-row: 4;
        display: flex;
        align-items: center;
        gap: 7px;
        max-width: 100%;
        padding: 8px 14px 12px;
        overflow-x: auto;
        overflow-y: hidden;
        scrollbar-width: thin;
    }

    .pos-categories-label {
        display: none;
    }

    .pos-sidebar .cat-btn {
        display: inline-flex;
        flex: 0 0 auto;
        min-height: 40px;
        width: auto;
        padding: 6px 11px;
        margin: 0;
        border: 1px solid #e5dccd;
        border-radius: 10px;
        background: rgba(255, 253, 249, 0.62);
        font-size: 13px;
        white-space: nowrap;
    }

    .pos-sidebar .cat-btn > i {
        width: 23px;
        height: 23px;
        flex-basis: 23px;
        font-size: 14px;
    }

    .pos-sidebar .cat-btn .cat-count {
        display: inline-flex;
        min-width: 22px;
        min-height: 20px;
        font-size: 12px;
    }

    .pos-sidebar .cat-btn.active::before {
        display: none;
    }
}

@media (max-width: 576px) {
    .pos-sidebar .pos-brand {
        grid-template-columns: 34px minmax(0, 1fr);
        column-gap: 8px;
        padding: 12px;
    }

    .pos-sidebar .pos-logo {
        width: 34px;
        height: 34px;
    }

    .pos-sidebar .pos-brand h1 {
        font-size: 15px;
    }

    .pos-sidebar .pos-brand p {
        font-size: 9px;
    }

    .pos-sidebar .pos-cashier {
        gap: 8px;
        padding: 8px 12px;
    }

    .pos-sidebar .pos-cashier-avatar {
        width: 31px;
        height: 31px;
        font-size: 14px;
    }

    .pos-sidebar .pos-cashier-info .name {
        max-width: 130px;
        font-size: 12px;
    }

    .pos-sidebar .pos-cashier-info .label {
        font-size: 9px;
    }

    .pos-search-wrap {
        padding: 2px 12px 9px;
    }

    .pos-sidebar-tabs {
        padding: 0 12px;
    }

    .pos-categories {
        padding-right: 12px;
        padding-left: 12px;
    }
}

.pos-sidebar {
    display: flex;
    flex: 0 0 20%;
    flex-direction: column;
    width: 20%;
    min-width: 240px;
    max-width: 280px;
    max-height: none;
    padding: 0;
    overflow: hidden;
    border-right: 1px solid #e8dfd1;
    background: #f7f2e8;
    color: #24211d;
}

.pos-sidebar .pos-brand {
    display: grid;
    flex: 0 0 auto;
    grid-template-columns: 32px minmax(0, 1fr);
    grid-template-rows: auto auto;
    align-items: center;
    column-gap: 10px;
    min-height: 46px;
    padding: 6px 16px;
    border-bottom: 1px solid #e9e1d4;
    text-align: left;
}

.pos-sidebar .pos-logo {
    grid-row: 1 / 3;
    width: 32px;
    height: 32px;
    margin: 0;
    border: 0;
    border-radius: 8px;
    background: #e76d2e;
    box-shadow: 0 2px 5px rgba(109, 57, 25, 0.17);
}

.pos-sidebar .pos-logo svg {
    width: 17px;
    height: 17px;
}

.pos-sidebar .pos-brand h1 {
    align-self: end;
    margin: 0;
    color: #24211d;
    font-family: 'Inter', sans-serif;
    font-size: 14px;
    font-weight: 650;
    letter-spacing: -0.15px;
    line-height: 1.2;
}

.pos-sidebar .pos-brand p {
    align-self: start;
    margin: 2px 0 0;
    color: #827a70;
    font-size: 12px;
    font-weight: 400;
    letter-spacing: 0;
    line-height: 1.2;
    text-transform: none;
}

.pos-sidebar-content {
    display: flex;
    flex: 1 1 auto;
    flex-direction: column;
    min-height: 0;
    padding: 11px 8px 0;
    overflow: hidden;
}

.pos-sidebar-tabs {
    order: 0;
    display: flex;
    flex: 0 0 auto;
    padding: 0 0 8px;
}

.pos-sidebar .s-tab {
    position: relative;
    justify-content: flex-start;
    width: 100%;
    min-height: 37px;
    padding: 7px 10px;
    border: 1px solid transparent;
    border-radius: 8px;
    background: transparent;
    color: #5e5a54;
    font-family: 'Inter', sans-serif;
    font-size: 14px;
    font-weight: 450;
    text-align: left;
}

.pos-sidebar .s-tab:hover {
    border-color: #e9e1d4;
    background: rgba(255, 253, 249, 0.65);
    color: #29251f;
}

.pos-sidebar .s-tab.active {
    border-color: #ebe2d5;
    background: #fffdf9;
    color: #24211d;
    font-weight: 600;
    box-shadow: 0 1px 3px rgba(68, 48, 30, 0.045);
}

.pos-sidebar .s-tab.active::before {
    content: '';
    position: absolute;
    top: 8px;
    bottom: 8px;
    left: -9px;
    width: 3px;
    border-radius: 0 3px 3px 0;
    background: #e76d2e;
}

.pos-sidebar .s-tab i {
    color: #827a70;
    font-size: 16px;
}

.pos-sidebar .s-tab.active i {
    color: #d95f25;
}

.pos-search-wrap {
    order: 1;
    flex: 0 0 auto;
    padding: 4px 0 10px;
}

.pos-search-wrap .input-group {
    min-height: 36px;
    border: 1px solid #e7ded0;
    border-radius: 8px;
    background: #fffdf9;
    box-shadow: none;
}

.pos-search-wrap .input-group:focus-within {
    border-color: #c98b62;
    box-shadow: 0 0 0 2px rgba(217, 107, 50, 0.1);
}

.pos-search-wrap .input-group-text {
    padding-left: 12px;
    color: #8c8479;
    font-size: 14px;
}

.pos-search-wrap .form-control {
    min-width: 0;
    padding: 6px 9px 6px 7px;
    color: #342d25;
    font-family: 'Inter', sans-serif;
    font-size: 13px;
    box-shadow: none;
}

.pos-search-wrap .form-control::placeholder {
    color: #999187;
    opacity: 1;
}

.pos-categories {
    order: 2;
    display: block;
    flex: 1 1 auto;
    min-height: 0;
    padding: 9px 0 12px;
    overflow-x: hidden;
    overflow-y: auto;
    scrollbar-width: thin;
    scrollbar-color: #d7cbbb transparent;
}

.pos-categories-label {
    padding: 5px 10px 8px;
    color: #8d867d;
    font-size: 10px;
    font-weight: 650;
    letter-spacing: 1px;
    line-height: 1.4;
}

.pos-sidebar .cat-btn {
    position: relative;
    display: flex;
    align-items: center;
    width: 100%;
    min-height: 37px;
    gap: 8px;
    padding: 5px 9px;
    margin: 0 0 2px;
    border: 1px solid transparent;
    border-radius: 8px;
    background: transparent;
    color: #5e5a54;
    font-family: 'Inter', sans-serif;
    font-size: 15px;
    font-weight: 450;
    line-height: 1.25;
    text-align: left;
    transition: background-color 0.15s ease, border-color 0.15s ease, color 0.15s ease;
}

.pos-sidebar .cat-btn > i {
    display: inline-flex;
    flex: 0 0 24px;
    align-items: center;
    justify-content: center;
    width: 24px;
    height: 24px;
    margin: 0 !important;
    border: 0;
    border-radius: 6px;
    background: transparent;
    color: #817a70;
    font-size: 16px;
    text-align: center;
}

.pos-sidebar .cat-btn:hover {
    border-color: #e9e1d4;
    background: rgba(255, 253, 249, 0.68);
    color: #29251f;
}

.pos-sidebar .cat-btn:hover > i {
    color: #d95f25;
}

.pos-sidebar .cat-btn.active {
    border-color: #ebe2d5;
    background: #fffdf9;
    color: #24211d;
    font-weight: 600;
    box-shadow: 0 1px 3px rgba(68, 48, 30, 0.045);
}

.pos-sidebar .cat-btn.active::before {
    content: '';
    position: absolute;
    top: 7px;
    bottom: 7px;
    left: -9px;
    width: 3px;
    border-radius: 0 3px 3px 0;
    background: #e76d2e;
}

.pos-sidebar .cat-btn.active > i {
    color: #d95f25;
}

.pos-sidebar .cat-btn .cat-count {
    display: inline-flex;
    flex: 0 0 auto;
    align-items: center;
    justify-content: center;
    min-width: 22px;
    min-height: 20px;
    margin-left: auto;
    padding: 1px 6px;
    border: 0;
    border-radius: 7px;
    background: #eee8de;
    color: #776f65;
    font-size: 12px;
    font-weight: 500;
    line-height: 1;
    font-variant-numeric: tabular-nums;
}

.pos-sidebar .cat-btn.active .cat-count {
    background: #f3e8da;
    color: #6a4b34;
}

.pos-sidebar .cat-btn:focus-visible,
.pos-sidebar .s-tab:focus-visible,
.pos-search-wrap .form-control:focus-visible {
    outline: 2px solid #cf7543;
    outline-offset: 2px;
}

.pos-sidebar-footer {
    flex: 0 0 auto;
    padding: 10px 8px 0;
    border-top: 1px solid #e9e1d4;
}

.pos-sidebar-status {
    margin: 0;
    padding: 12px 12px 10px;
    border: 1px solid #e9e1d4;
    border-radius: 12px;
    background: #fffdf9;
}

.pos-sidebar-status-heading {
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: 8px;
    color: #39342e;
    font-size: 14px;
}

.pos-sidebar-status-heading strong {
    color: #81786c;
    font-size: 12px;
    font-weight: 500;
    font-variant-numeric: tabular-nums;
}

.pos-sidebar-status-track {
    height: 5px;
    margin-top: 9px;
    overflow: hidden;
    border-radius: 999px;
    background: #eee7dc;
}

.pos-sidebar-status-track span {
    display: block;
    height: 100%;
    border-radius: inherit;
    background: #e9793b;
}

.pos-sidebar-status p {
    margin: 7px 0 0;
    color: #92897d;
    font-size: 12px;
    line-height: 1.4;
}

.pos-sidebar .pos-cashier {
    order: 0;
    display: flex;
    flex: 0 0 auto;
    align-items: center;
    gap: 10px;
    min-height: 58px;
    margin: 0 -8px;
    padding: 10px 8px 8px;
    border: 0;
    border-top: 0;
    background: #f7f2e8;
}

.pos-sidebar .pos-cashier-avatar {
    display: flex;
    flex: 0 0 34px;
    align-items: center;
    justify-content: center;
    width: 34px;
    height: 34px;
    border: 1px solid #e2c8a9;
    border-radius: 50%;
    background: #ead9c5;
    color: #4a3728;
    font-size: 12px;
    font-weight: 650;
    box-shadow: none;
}

.pos-sidebar .pos-cashier-info {
    display: flex;
    flex: 1;
    flex-direction: column;
    min-width: 0;
}

.pos-sidebar .pos-cashier-info .name {
    order: 0;
    overflow: hidden;
    color: #342d25;
    font-size: 14px;
    font-weight: 600;
    line-height: 1.4;
    text-overflow: ellipsis;
    white-space: nowrap;
}

.pos-sidebar .pos-cashier-info .label {
    order: 1;
    display: block;
    color: #8b8379;
    font-size: 11px;
    font-weight: 400;
    letter-spacing: 0;
    line-height: 1.4;
    text-transform: none;
}

@media (max-width: 1200px) and (min-width: 993px) {
    .pos-sidebar {
        flex-basis: 20%;
        width: 20%;
        min-width: 220px;
    }
}

@media (max-width: 992px) {
    .pos-sidebar {
        display: grid;
        flex: 0 0 auto;
        grid-template-columns: minmax(0, 1fr) minmax(0, 1fr);
        align-items: center;
        width: 100%;
        min-width: 0;
        max-height: none;
        overflow: visible;
        border-right: 0;
        border-bottom: 1px solid #e8dfd1;
    }

    .pos-sidebar .pos-brand {
        grid-column: 1;
        grid-row: 1;
        grid-template-columns: 38px minmax(0, 1fr);
        padding: 12px 16px;
        border-bottom: 0;
    }

    .pos-sidebar .pos-logo {
        width: 38px;
        height: 38px;
    }

    .pos-sidebar .pos-logo svg {
        width: 20px;
        height: 20px;
    }

    .pos-sidebar .pos-brand h1 {
        font-size: 16px;
    }

    .pos-sidebar .pos-brand p {
        font-size: 11px;
    }

    .pos-sidebar-content {
        grid-column: 1 / -1;
        grid-row: 2;
        display: grid;
        grid-template-columns: minmax(0, 1fr);
        padding: 0 12px 10px;
        overflow: visible;
    }

    .pos-sidebar-tabs {
        grid-row: 1;
        padding: 0 0 7px;
    }

    .pos-sidebar .s-tab {
        min-height: 40px;
    }

    .pos-search-wrap {
        grid-row: 2;
        padding: 0 0 8px;
    }

    .pos-categories {
        grid-row: 3;
        display: flex;
        flex: 0 0 auto;
        align-items: center;
        gap: 7px;
        min-height: 44px;
        max-width: 100%;
        padding: 0 0 4px;
        overflow-x: auto;
        overflow-y: hidden;
        scrollbar-width: thin;
    }

    .pos-categories-label {
        display: none;
    }

    .pos-sidebar .cat-btn {
        display: inline-flex;
        flex: 0 0 auto;
        width: auto;
        min-height: 36px;
        gap: 6px;
        padding: 5px 9px;
        margin: 0;
        border: 1px solid #e5dccd;
        border-radius: 9px;
        background: rgba(255, 253, 249, 0.65);
        font-size: 13px;
        white-space: nowrap;
    }

    .pos-sidebar .cat-btn > i {
        width: 20px;
        height: 20px;
        flex-basis: 20px;
        font-size: 14px;
    }

    .pos-sidebar .cat-btn .cat-count {
        min-width: 20px;
        min-height: 19px;
        font-size: 11px;
    }

    .pos-sidebar .cat-btn.active::before {
        display: none;
    }

    .pos-sidebar-status {
        display: none;
    }

    .pos-sidebar-footer {
        grid-column: 1 / -1;
        grid-row: 3;
        padding: 0 12px;
        border-top: 0;
    }

    .pos-sidebar .pos-cashier {
        width: 100%;
        min-height: 0;
        margin: 0;
        padding: 9px 4px;
        border: 0;
        background: transparent;
    }

    .pos-sidebar .pos-cashier-avatar {
        width: 32px;
        height: 32px;
        flex-basis: 32px;
    }
}

@media (max-width: 576px) {
    .pos-sidebar {
        grid-template-columns: minmax(0, 1fr);
    }

    .pos-sidebar .pos-brand {
        grid-column: 1;
        grid-row: 1;
        padding: 10px 14px;
    }

    .pos-sidebar-footer {
        grid-row: 3;
        padding: 0 10px;
    }

    .pos-sidebar .pos-cashier-info .name {
        max-width: 180px;
        font-size: 13px;
    }

    .pos-sidebar-content {
        grid-row: 2;
        padding: 8px 10px 9px;
    }

    .pos-sidebar-tabs {
        padding-bottom: 7px;
    }
}

@media (min-width: 993px) {
    .pos-sidebar {
        flex: 0 0 clamp(280px, 25vw, 360px);
        box-sizing: border-box;
        width: clamp(280px, 25vw, 360px);
        min-width: 280px;
        max-width: 360px;
    }

    .pos-sidebar .pos-brand {
        grid-template-columns: 44px minmax(0, 1fr);
        column-gap: 13px;
        min-height: 120px;
        padding: 38px 20px 24px;
        border-bottom: 0;
    }

    .pos-sidebar .pos-logo {
        width: 44px;
        height: 44px;
        border-radius: 11px;
    }

    .pos-sidebar .pos-logo svg {
        width: 23px;
        height: 23px;
    }

    .pos-sidebar .pos-brand h1 {
        padding-top: 8px;
        font-size: 24px;
        transform: translateX(12px);
    }

    .pos-sidebar .pos-brand p {
        margin-top: 4px;
        font-size: 14px;
        transform: translateX(12px);
    }

    .pos-sidebar-content {
        position: relative;
        padding: 22px 14px 0;
    }

    .pos-sidebar-content::before {
        position: absolute;
        top: 0;
        right: 20px;
        left: 20px;
        height: 1px;
        background: linear-gradient(90deg, transparent, #d9cdbb 12%, #d9cdbb 88%, transparent);
        content: '';
    }

    .pos-sidebar-tabs {
        padding-bottom: 12px;
    }

    .pos-sidebar .s-tab {
        min-height: 48px;
        padding: 9px 13px;
        font-size: 17px;
    }

    .pos-sidebar .s-tab i {
        font-size: 19px;
    }

    .pos-search-wrap {
        padding: 5px 0 14px;
    }

    .pos-search-wrap .input-group {
        min-height: 48px;
        border-radius: 10px;
    }

    .pos-search-wrap .input-group-text {
        padding-left: 14px;
        font-size: 17px;
    }

    .pos-search-wrap .form-control {
        padding: 8px 11px 8px 8px;
        font-size: 16px;
    }

    .pos-categories {
        padding: 12px 0 16px;
    }

    .pos-categories-label {
        padding: 7px 12px 10px;
        font-size: 13px;
    }

    .pos-sidebar .cat-btn {
        min-height: 48px;
        gap: 10px;
        padding: 8px 11px;
        margin-bottom: 4px;
        border-radius: 10px;
        font-size: 17px;
    }

    .pos-sidebar .cat-btn > i {
        flex-basis: 27px;
        width: 27px;
        height: 27px;
        font-size: 19px;
    }

    .pos-sidebar .cat-btn .cat-count {
        min-width: 26px;
        min-height: 24px;
        padding: 2px 7px;
        border-radius: 8px;
        font-size: 14px;
    }

    .pos-sidebar-footer {
        padding: 14px 12px 0;
    }

    .pos-sidebar-status {
        padding: 15px 14px 12px;
    }

    .pos-sidebar-status-heading {
        font-size: 16px;
    }

    .pos-sidebar-status-heading strong {
        font-size: 14px;
    }

    .pos-sidebar-status p {
        font-size: 14px;
    }

    .pos-sidebar .pos-cashier {
        min-height: 72px;
        gap: 12px;
        margin: 0;
        padding: 12px 4px;
    }

    .pos-sidebar .pos-cashier-avatar {
        flex-basis: 42px;
        width: 42px;
        height: 42px;
        font-size: 15px;
    }

    .pos-sidebar .pos-cashier-info .name {
        font-size: 16px;
    }

    .pos-sidebar .pos-cashier-info .label {
        font-size: 13px;
    }

    .pos-menu {
        flex: 1 1 0;
        width: auto;
        min-width: 0;
        box-sizing: border-box;
    }

    .pos-cart {
        flex: 0 0 30%;
        width: 30%;
        box-sizing: border-box;
    }
}

@media (min-width: 993px) {
    .pos-sidebar .pos-brand {
        min-height: 132px;
        padding: 42px 22px 28px;
    }

    .pos-sidebar .pos-brand h1 {
        font-size: 27px;
    }

    .pos-sidebar .pos-brand p {
        font-size: 15px;
    }

    .pos-sidebar-content {
        padding: 26px 16px 0;
    }

    .pos-sidebar-tabs {
        padding-bottom: 15px;
    }

    .pos-sidebar .s-tab {
        min-height: 54px;
        padding: 11px 15px;
        font-size: 19px;
    }

    .pos-search-wrap {
        padding-bottom: 18px;
    }

    .pos-search-wrap .input-group {
        min-height: 54px;
    }

    .pos-search-wrap .form-control {
        font-size: 18px;
    }

    .pos-categories {
        padding-top: 15px;
    }

    .pos-categories-label {
        padding: 8px 13px 12px;
        font-size: 14px;
    }

    .pos-sidebar .cat-btn {
        min-height: 54px;
        gap: 12px;
        padding: 10px 13px;
        margin-bottom: 6px;
        font-size: 19px;
    }

    .pos-sidebar .cat-btn > i {
        flex-basis: 30px;
        width: 30px;
        height: 30px;
        font-size: 21px;
    }

    .pos-sidebar .cat-btn .cat-count {
        min-width: 28px;
        min-height: 27px;
        font-size: 15px;
    }

    .pos-sidebar-footer {
        padding: 17px 14px 0;
    }

    .pos-sidebar-status {
        padding: 17px 16px 14px;
    }

    .pos-sidebar-status-heading {
        font-size: 18px;
    }

    .pos-sidebar-status-heading strong,
    .pos-sidebar-status p {
        font-size: 15px;
    }

    .pos-sidebar .pos-cashier {
        min-height: 78px;
        gap: 14px;
        padding: 14px 5px;
    }

    .pos-sidebar .pos-cashier-info .name {
        font-size: 18px;
    }

    .pos-sidebar .pos-cashier-info .label {
        font-size: 15px;
    }
}

@media (max-width: 992px) {
    .pos-sidebar .pos-brand {
        padding: 16px 18px;
    }

    .pos-sidebar .pos-brand h1 {
        font-size: 20px;
    }

    .pos-sidebar-content {
        padding: 4px 14px 14px;
    }

    .pos-sidebar .s-tab {
        min-height: 48px;
        font-size: 17px;
    }

    .pos-search-wrap {
        padding-bottom: 12px;
    }

    .pos-search-wrap .input-group {
        min-height: 48px;
    }

    .pos-search-wrap .form-control {
        font-size: 17px;
    }

    .pos-sidebar .cat-btn {
        min-height: 44px;
        gap: 8px;
        padding: 8px 12px;
        font-size: 16px;
    }

    .pos-sidebar .cat-btn .cat-count {
        min-width: 24px;
        min-height: 23px;
        font-size: 13px;
    }

    .pos-sidebar .pos-cashier {
        padding: 12px 4px;
    }

    .pos-sidebar .pos-cashier-info .name {
        font-size: 17px;
    }

    .pos-sidebar .pos-cashier-info .label {
        font-size: 14px;
    }
}

.pos-menu-header h2 {
    font-size: 22px;
}

.pos-menu-header .count,
.pos-clock {
    font-size: 15px;
}

.pos-menu-header,
.pos-cart-header,
.pos-cart-summary {
    padding-top: 22px;
    padding-bottom: 20px;
}

.product-card .card-body h6 {
    font-size: 16px;
}

.product-category {
    font-size: 13px;
}

.product-card .card-body .price {
    font-size: 19px;
}

.product-card .badge-avail,
.oos-overlay span {
    font-size: 11px;
}

.pos-cart-header h3 {
    font-size: 25px;
}

.pos-cart-header .cart-count {
    min-width: 38px;
    min-height: 36px;
    font-size: 17px;
}

.pos-cart .cart-empty {
    gap: 5px;
    padding: 46px 24px;
}

.pos-cart .cart-empty i {
    width: 92px;
    height: 92px;
    margin-bottom: 20px;
    font-size: 42px;
}

.pos-cart .cart-empty p {
    margin-bottom: 6px;
    font-size: 23px;
    line-height: 1.35;
}

.pos-cart .cart-empty small {
    font-size: 17px;
    line-height: 1.5;
}

.cart-item-info .item-name,
.cart-item-qty .qty-val,
.cart-item-total {
    font-size: 16px;
}

.cart-item-info .item-price,
.cart-item .item-details,
.cart-empty small {
    font-size: 14px;
}

.cart-item-qty .qty-btn,
.action-btn {
    font-size: 15px;
}

.cart-empty p {
    font-size: 17px;
}

.summary-row {
    font-size: 16px;
}

.summary-row.total {
    font-size: 19px;
}

.pos-checkout-btn {
    font-size: 17px;
}

.seg-group label,
.addon-card .addon-name,
.notes-area {
    font-size: 15px;
}

.seg-addon,
.addon-card .addon-price,
.modal-product-summary .summary-info .cat-badge,
.modal-option .opt-label {
    font-size: 13px;
}

.modal-product-summary .summary-info h3 {
    font-size: 21px;
}

.modal-product-summary .summary-info .base-price {
    font-size: 23px;
}

.qty-control button {
    font-size: 21px;
}

.qty-control .qty-value {
    font-size: 20px;
}

.os-row {
    font-size: 15px;
}

.os-row.os-total {
    font-size: 19px;
}

.os-row.os-total .os-val {
    font-size: 21px;
}

.modal-btn {
    font-size: 16px;
}

.review-card-name {
    font-size: 18px;
}

.review-card-grid {
    font-size: 14px;
}

.review-card-footer {
    font-size: 15px;
}

.review-card-footer .rc-subtotal {
    font-size: 17px;
}

.pos-pour-actions-name {
    font-size: 18px;
}

.pos-pour-actions-price {
    font-size: 16px;
}

.pos-pour-root .pos-pour-add-btn {
    font-size: 17px;
}

#pos-pour-root [class~="text-[19px]"] {
    font-size: 22px !important;
}

#pos-pour-root [class~="text-[11.5px]"] {
    font-size: 14px !important;
}

#pos-pour-root [class~="text-[13px]"] {
    font-size: 15px !important;
}

#pos-pour-root [class~="text-base"] {
    font-size: 18px !important;
}

#pos-pour-root [class~="text-sm"] {
    font-size: 16px !important;
}

@media (max-width: 576px) {
    .pos-menu-header {
        padding: 18px 16px;
    }

    .pos-menu-header h2 {
        font-size: 20px;
    }

    .pos-menu-header .count,
    .pos-clock {
        font-size: 13px;
    }

    .cart-item {
        gap: 8px;
        padding-right: 12px;
        padding-left: 12px;
    }

    .pos-cart-summary {
        padding: 16px;
    }

    .modal-footer-bar {
        gap: 12px;
        padding: 16px;
    }
}

@media (min-width: 993px) {
    .pos-menu > #pos-pour-root {
        margin-block: auto;
    }
}

.pos-menu-header {
    min-height: 88px;
    padding: 20px 28px;
    border-bottom: 1px solid #e8dfd3;
    background: linear-gradient(180deg, #fffdfa 0%, #f8f3ec 100%);
    box-shadow: 0 3px 12px rgba(67, 45, 28, 0.035);
}

.pos-menu-header h2 {
    display: flex;
    align-items: center;
    gap: 10px;
    color: #38281d;
    font-family: 'Poppins', sans-serif !important;
    font-size: 24px;
    font-weight: 600;
    letter-spacing: -0.5px;
}

.pos-menu-header h2 i {
    display: inline-flex;
    align-items: center;
    justify-content: center;
    width: 38px;
    height: 38px;
    margin: 0 !important;
    border: 1px solid #eadbc7;
    border-radius: 12px;
    background: #f3e7d6;
    color: #895b36;
    font-size: 19px;
}

.pos-header-right {
    flex-wrap: wrap;
    justify-content: flex-end;
    gap: 9px;
}

.pos-menu-header .count,
.pos-clock {
    padding: 7px 13px;
    border: 1px solid #e9dfd2;
    border-radius: 999px;
    background: rgba(255, 253, 249, 0.9);
    color: #705b48;
    font-size: 13px;
    font-weight: 500;
    line-height: 1.4;
}

@media (max-width: 576px) {
    .pos-menu-header {
        min-height: 72px;
        gap: 12px;
        padding: 16px;
    }

    .pos-menu-header h2 {
        gap: 7px;
        font-size: 20px;
    }

    .pos-menu-header h2 i {
        width: 32px;
        height: 32px;
        border-radius: 10px;
        font-size: 16px;
    }

    .pos-header-right {
        gap: 6px;
    }

    .pos-menu-header .count,
    .pos-clock {
        padding: 5px 9px;
        font-size: 11px;
    }
}

#pos-pour-root .pos-pour-pastry-scene {
    isolation: isolate;
}

#pos-pour-root .pos-pour-pastry-scene > svg.absolute {
    visibility: hidden;
}

#pos-pour-root .pos-pastry-illustration {
    position: absolute;
    z-index: 1;
    inset: 5%;
    width: 90%;
    height: 90%;
    overflow: visible;
    animation: pos-muffin-enter 0.55s cubic-bezier(0.2, 0.75, 0.25, 1) both;
}

#pos-pour-root .pos-pastry-illustration.pos-pastry-exiting {
    z-index: 2;
    pointer-events: none;
    animation: pos-muffin-fall 0.62s cubic-bezier(0.45, 0, 0.9, 0.45) both;
}

#pos-pour-root .pos-pastry-exiting .pos-muffin-berry-drop,
#pos-pour-root .pos-pastry-exiting .pos-cookie-crumb-drop {
    animation: none;
    opacity: 0;
}

#pos-pour-root .pos-muffin-cupcake {
    transform-box: fill-box;
    transform-origin: center bottom;
    animation: pos-muffin-bob 3.8s ease-in-out infinite;
}

#pos-pour-root .pos-cookie-body {
    transform-box: fill-box;
    transform-origin: center;
    animation: pos-cookie-sway 4s ease-in-out infinite;
}

#pos-pour-root .pos-cheesecake-body {
    transform-box: fill-box;
    transform-origin: center bottom;
    animation: pos-cheesecake-bob 4.2s ease-in-out infinite;
}

#pos-pour-root .pos-cheesecake-glaze {
    animation: pos-cookie-chip-shine 3.2s ease-in-out infinite;
}

#pos-pour-root .pos-taro-drink [data-k="liquid"] {
    filter: url(#pos-taro-liquid-tint);
}

#pos-pour-root .pos-okinawa-drink [data-k="liquid"] {
    filter: url(#pos-okinawa-liquid-tint);
}

#pos-pour-root .pos-iced-tea-drink [data-k="liquid"] {
    filter: url(#pos-iced-tea-liquid-tint);
}

#pos-pour-root .pos-ice-illustration {
    position: absolute;
    z-index: 3;
    inset: 0;
    width: 100%;
    height: 100%;
    overflow: visible;
    pointer-events: none;
}

#pos-pour-root .pos-ice-cube {
    transform-box: fill-box;
    transform-origin: center;
    animation: pos-ice-cube-drop 0.68s cubic-bezier(0.18, 0.72, 0.28, 1) both;
}

#pos-pour-root .pos-ice-cube-delay-1 {
    animation-delay: 0.22s;
}

#pos-pour-root .pos-ice-cube-delay-2 {
    animation-delay: 0.44s;
}

#pos-pour-root .pos-cookie-chip-shine {
    animation: pos-cookie-chip-shine 3.2s ease-in-out infinite;
}

#pos-pour-root .pos-muffin-berry-drop {
    opacity: 0;
    transform-box: fill-box;
    transform-origin: center;
    animation: pos-berry-drop 2.8s ease-in infinite;
}

#pos-pour-root .pos-muffin-berry-drop-delay-1 {
    animation-delay: 0.9s;
}

#pos-pour-root .pos-muffin-berry-drop-delay-2 {
    animation-delay: 1.8s;
}

#pos-pour-root .pos-cookie-crumb-drop {
    opacity: 0;
    transform-box: fill-box;
    transform-origin: center;
    animation: pos-berry-drop 3.2s ease-in infinite;
}

#pos-pour-root .pos-cookie-crumb-delay-1 {
    animation-delay: 1.1s;
}

#pos-pour-root .pos-cookie-crumb-delay-2 {
    animation-delay: 2.2s;
}

@keyframes pos-muffin-bob {
    0%, 100% { transform: translateY(0) rotate(-0.4deg); }
    50% { transform: translateY(-7px) rotate(0.5deg); }
}

@keyframes pos-cookie-sway {
    0%, 100% { transform: translateY(0) rotate(-1deg) scale(1); }
    50% { transform: translateY(-7px) rotate(1deg) scale(1.015); }
}

@keyframes pos-cookie-chip-shine {
    0%, 100% { opacity: 0.28; }
    50% { opacity: 0.72; }
}

@keyframes pos-cheesecake-bob {
    0%, 100% { transform: translateY(0) rotate(-0.4deg); }
    50% { transform: translateY(-7px) rotate(0.6deg); }
}

@keyframes pos-ice-cube-drop {
    0% { opacity: 0; transform: translateY(-145px) rotate(-28deg) scale(0.72); }
    12% { opacity: 1; }
    78% { opacity: 1; transform: translateY(5px) rotate(5deg) scale(1.02); }
    100% { opacity: 1; transform: translateY(0) rotate(0) scale(1); }
}

@keyframes pos-muffin-enter {
    from { opacity: 0; transform: translateY(36px) scale(0.82); }
    to { opacity: 1; transform: translateY(0) scale(1); }
}

@keyframes pos-muffin-fall {
    0% { opacity: 1; transform: translateY(0) rotate(0) scale(1); }
    30% { opacity: 1; transform: translateY(-18px) rotate(-4deg) scale(0.98); }
    100% { opacity: 0; transform: translateY(460px) rotate(24deg) scale(0.82); }
}

@keyframes pos-berry-drop {
    0% { opacity: 0; transform: translateY(-12px) scale(0.55); }
    12% { opacity: 1; }
    70% { opacity: 1; transform: translateY(98px) scale(1); }
    82%, 100% { opacity: 0; transform: translateY(112px) scale(0.7); }
}

@media (prefers-reduced-motion: reduce) {
    #pos-pour-root .pos-pastry-illustration,
    #pos-pour-root .pos-muffin-cupcake,
    #pos-pour-root .pos-cookie-body,
    #pos-pour-root .pos-cheesecake-body,
    #pos-pour-root .pos-cookie-chip-shine,
    #pos-pour-root .pos-muffin-berry-drop,
    #pos-pour-root .pos-cookie-crumb-drop,
    #pos-pour-root .pos-ice-cube {
        animation: none;
    }

    #pos-pour-root .pos-ice-cube {
        opacity: 1;
    }
}

body.pos-page {
    width: 100%;
    min-width: 0;
    min-height: 100vh;
    overflow: hidden;
}

.pos-sidebar .pos-logo {
    border: 0;
    border-radius: 0;
    background: transparent;
    box-shadow: none;
}

.pos-wrapper {
    width: 100%;
    min-width: 0;
    min-height: 0;
    height: 100vh;
    overflow: hidden;
}

.pos-sidebar {
    flex: 0 0 clamp(220px, 23vw, 340px);
    width: auto;
    min-width: 0;
    max-width: 360px;
    overflow-x: hidden;
}

.pos-menu {
    flex: 1 1 0;
    width: auto;
    min-width: 0;
    max-width: none;
}

.pos-cart {
    flex: 0 0 clamp(370px, 38vw, 520px);
    width: auto;
    min-width: 0;
    max-width: 520px;
    min-height: 0;
}

.pos-cart-items {
    min-height: 0;
}

.pos-cart .cart-item-info,
.pos-cart .cart-item-info .item-name,
.pos-cart .cart-item .item-details {
    min-width: 0;
}

.pos-menu-header {
    min-width: 0;
    flex-wrap: wrap;
    gap: 12px;
}

.pos-menu-header h2,
.pos-header-right {
    min-width: 0;
}

.pos-page .modal-dialog {
    width: calc(100% - 2rem);
    max-width: min(var(--bs-modal-width, 500px), calc(100vw - 2rem));
    margin: 1rem auto;
}

.pos-page .modal-content {
    max-height: calc(100vh - 2rem);
}

.pos-page .modal-body {
    min-height: 0;
    overflow-y: auto;
    overscroll-behavior: contain;
}

.review-card-footer {
    flex-wrap: wrap;
    gap: 8px;
}

@supports (height: 100dvh) {
    body.pos-page {
        min-height: 100dvh;
    }

    .pos-wrapper {
        height: 100dvh;
    }

    .pos-page .modal-content {
        max-height: calc(100dvh - 2rem);
    }
}

@media (max-width: 1200px) and (min-width: 993px) {
    .pos-sidebar {
        flex-basis: clamp(220px, 23vw, 280px);
    }

    .pos-cart {
        flex-basis: clamp(340px, 38vw, 420px);
    }
}

@media (max-width: 992px) {
    body.pos-page {
        height: auto;
        min-height: 100vh;
        overflow-x: hidden;
        overflow-y: auto;
    }

    .pos-wrapper {
        display: flex;
        flex-direction: column;
        align-items: stretch;
        height: auto;
        min-height: 100vh;
        overflow: visible;
    }

    .pos-sidebar {
        flex: 0 0 auto;
        width: 100%;
        max-width: none;
        overflow: visible;
    }

    .pos-sidebar-content {
        width: 100%;
        min-width: 0;
    }

    .pos-sidebar .pos-brand,
    .pos-sidebar .pos-cashier,
    .pos-sidebar-footer {
        min-width: 0;
    }

    .pos-categories {
        max-width: 100%;
        overscroll-behavior-x: contain;
        -webkit-overflow-scrolling: touch;
    }

    .pos-menu {
        flex: 0 0 auto;
        width: 100%;
        min-width: 0;
        min-height: clamp(440px, 68vh, 720px);
        max-height: none;
        overflow: visible;
    }

    .pos-cart {
        flex: 0 0 auto;
        width: 100%;
        max-width: none;
        min-height: 300px;
        height: min(64vh, 640px);
        max-height: 640px;
        border-left: 0;
        border-top: 1px solid rgba(0, 0, 0, 0.06);
    }

    .pos-cart-items {
        flex: 1 1 auto;
        overflow-y: auto;
    }

    .pos-page .modal-dialog {
        margin: 0.75rem auto;
    }
}

@supports (height: 100dvh) {
    @media (max-width: 992px) {
        body.pos-page {
            min-height: 100dvh;
        }

        .pos-wrapper {
            min-height: 100dvh;
        }
    }
}

@media (max-width: 576px) {
    .pos-sidebar {
        grid-template-columns: minmax(0, 1fr);
    }

    .pos-sidebar .pos-brand {
        grid-column: 1;
        min-width: 0;
    }

    .pos-sidebar-footer {
        grid-column: 1;
    }

    .pos-menu {
        min-height: max(440px, 72vh);
    }

    .pos-menu-header {
        align-items: flex-start;
        padding: 14px 12px;
    }

    .pos-menu-header h2 {
        font-size: clamp(17px, 5vw, 21px);
    }

    .pos-header-right {
        width: 100%;
        justify-content: space-between;
    }

    .pos-clock {
        max-width: 100%;
        white-space: nowrap;
    }

    .pos-cart {
        height: min(62vh, 520px);
        min-height: 300px;
    }

    .cart-item {
        display: grid;
        grid-template-columns: 24px minmax(0, 1fr) auto;
        grid-template-areas:
            "remove info info"
            "remove qty total"
            "remove actions actions";
        gap: 7px 9px;
        align-items: center;
        padding: 12px;
    }

    .cart-item .remove-btn {
        grid-area: remove;
        align-self: start;
    }

    .cart-item-info {
        grid-area: info;
    }

    .cart-item-qty {
        grid-area: qty;
        justify-self: start;
    }

    .cart-item-total {
        grid-area: total;
        min-width: 0;
        white-space: nowrap;
    }

    .cart-actions {
        grid-area: actions;
        flex-direction: row;
        justify-self: end;
    }

    .pos-page .modal-dialog {
        width: calc(100% - 1rem);
        max-width: none;
        margin: 0.5rem auto;
    }

    .pos-page .modal-content {
        max-height: calc(100vh - 1rem);
    }

    .review-card-body {
        gap: 10px;
        padding: 12px;
    }

    .review-card-footer {
        justify-content: flex-start;
        padding: 9px 12px;
    }

    .review-card-footer .rc-actions {
        margin-left: auto;
    }
}

@supports (height: 100dvh) {
    @media (max-width: 576px) {
        .pos-page .modal-content {
            max-height: calc(100dvh - 1rem);
        }
    }
}

@media (max-width: 400px) {
    .pos-sidebar .pos-brand {
        padding-right: 10px;
        padding-left: 10px;
    }

    .pos-sidebar .pos-cashier-info .name {
        max-width: 130px;
    }

    .pos-menu-header {
        padding-right: 10px;
        padding-left: 10px;
    }

    .pos-menu-header .count,
    .pos-clock {
        padding: 5px 8px;
        font-size: 10px;
    }

    #customizeModal .modal-options-grid,
    #customizeModal .qty-summary-row {
        grid-template-columns: minmax(0, 1fr);
    }

    #customizeModal .addons-grid {
        grid-template-columns: minmax(0, 1fr);
    }

    #customizeModal .modal-footer-bar {
        flex-direction: column-reverse;
    }

    #customizeModal .modal-footer-bar .modal-btn {
        width: 100%;
    }
}

.pos-sidebar .pos-brand {
    grid-template-columns: 58px minmax(0, 1fr);
    padding-left: 56px;
}

.pos-sidebar .pos-logo {
    width: 58px;
    height: 58px;
}

.pos-sidebar .pos-brand h1 {
    font-size: 20px;
    color: #6b4b3e;
    transform: none;
}

@media (max-width: 992px) {
    .pos-sidebar .pos-brand {
        grid-template-columns: 48px minmax(0, 1fr);
        padding-left: 38px;
    }

    .pos-sidebar .pos-logo {
        width: 48px;
        height: 48px;
    }

    .pos-sidebar .pos-brand h1 {
        font-size: 17px;
    }
}

@media (max-width: 576px) {
    .pos-sidebar .pos-brand {
        grid-template-columns: 44px minmax(0, 1fr);
        padding-left: 30px;
    }

    .pos-sidebar .pos-logo {
        width: 44px;
        height: 44px;
    }

    .pos-sidebar .pos-brand h1 {
        font-size: 16px;
    }
}

@media (max-width: 400px) {
    .pos-sidebar .pos-brand {
        grid-template-columns: 40px minmax(0, 1fr);
        padding-left: 24px;
    }

    .pos-sidebar .pos-logo {
        width: 40px;
        height: 40px;
    }

    .pos-sidebar .pos-brand h1 {
        font-size: 15px;
    }
}

.pos-cart-header {
    min-height: 90px;
    padding: 22px 28px;
}

.pos-cart-header h3 {
    font-size: 25px;
}

.pos-cart-header .cart-count {
    min-width: 40px;
    min-height: 38px;
    font-size: 17px;
}

.pos-cart-items {
    padding: 18px 14px;
}

.pos-cart .cart-item {
    column-gap: 18px;
    row-gap: 15px;
    margin: 0 4px 16px;
    padding: 22px 20px 19px;
    border-radius: 19px;
}

.pos-cart .cart-item-info .item-name {
    font-size: 19px;
    line-height: 1.4;
}

.pos-cart .cart-item-info .item-price {
    font-size: 17px;
}

.pos-cart .cart-item .item-details {
    margin-top: 4px;
    font-size: 14px;
    line-height: 1.5;
    white-space: normal;
}

.pos-cart .cart-item-qty {
    gap: 10px;
    padding: 5px;
}

.pos-cart .cart-item-qty .qty-btn {
    width: 36px;
    height: 36px;
    font-size: 20px;
}

.pos-cart .cart-item-qty .qty-val {
    min-width: 28px;
    font-size: 18px;
}

.pos-cart .cart-item-total {
    min-width: 88px;
    font-size: 20px;
}

.pos-cart-summary {
    padding: 22px 28px;
}

.pos-cart-summary .summary-row {
    font-size: 18px;
}

.pos-cart-summary .summary-row.total {
    font-size: 22px;
}

.pos-cart .pos-checkout-btn {
    min-height: 60px;
    font-size: 19px;
}

@media (max-width: 576px) {
    .pos-cart-header {
        min-height: 70px;
        padding: 16px;
    }

    .pos-cart-header h3 {
        font-size: 22px;
    }

    .pos-cart-items {
        padding: 12px 8px;
    }

    .pos-cart .cart-item {
        column-gap: 12px;
        row-gap: 11px;
        padding: 17px 15px;
    }

    .pos-cart .cart-item-info .item-name {
        font-size: 18px;
    }

    .pos-cart .cart-item-info .item-price {
        font-size: 15px;
    }

    .pos-cart .cart-item .item-details {
        font-size: 13px;
    }

    .pos-cart .cart-item-qty .qty-btn {
        width: 32px;
        height: 32px;
    }

    .pos-cart .cart-item-qty .qty-val {
        font-size: 16px;
    }

    .pos-cart .cart-item-total {
        font-size: 18px;
    }
}

body.pos-page {
    --pos-ink: #4a3529;
    --pos-muted: #8d7968;
    --pos-peach: #e79a76;
    --pos-peach-soft: #fbe6d8;
    --pos-sage: #8fb394;
    --pos-sage-soft: #e6f0e4;
    --pos-cream: #fffaf3;
    --pos-line: rgba(255, 255, 255, 0.78);

    background-color: #f7efe6 !important;
    background-image:
        radial-gradient(circle at 8% -6%, rgba(255, 255, 255, 0.95), transparent 38%),
        radial-gradient(circle at 96% 10%, rgba(232, 183, 155, 0.24), transparent 34%),
        radial-gradient(circle at 20% 90%, rgba(143, 179, 148, 0.16), transparent 32%),
        radial-gradient(circle at 1px 1px, rgba(139, 105, 78, 0.06) 1px, transparent 0) !important;
    background-size: auto, auto, auto, 26px 26px !important;
}

.pos-sidebar {
    isolation: isolate;
    overflow: hidden;
    border: 1px solid var(--pos-line);
    border-right-color: rgba(255, 255, 255, 0.92);
    border-radius: 0 30px 30px 0;
    background:
        radial-gradient(circle at 12% 2%, rgba(255, 255, 255, 0.95), transparent 34%),
        radial-gradient(ellipse at 105% 18%, rgba(231, 154, 118, 0.24), transparent 34%),
        radial-gradient(ellipse at -10% 88%, rgba(143, 179, 148, 0.22), transparent 34%),
        radial-gradient(circle at 1px 1px, rgba(139, 105, 78, 0.08) 1px, transparent 0),
        linear-gradient(150deg, rgba(255, 250, 243, 0.84), rgba(253, 239, 230, 0.74) 48%, rgba(235, 244, 233, 0.78));
    background-size: auto, auto, auto, 22px 22px, auto;
    background-clip: padding-box;
    box-shadow:
        inset 2px 2px 0 rgba(255, 255, 255, 0.9),
        inset -2px -2px 0 rgba(139, 105, 78, 0.06),
        inset 0 -28px 52px rgba(255, 255, 255, 0.16),
        16px 0 44px rgba(94, 67, 48, 0.09);
    color: var(--pos-ink);
    -webkit-backdrop-filter: blur(24px) saturate(145%) brightness(1.02);
    backdrop-filter: blur(24px) saturate(145%) brightness(1.02);
}

.pos-sidebar::before {
    position: absolute;
    inset: 0;
    z-index: 0;
    border-radius: inherit;
    background:
        radial-gradient(circle at 18% 18%, rgba(255, 255, 255, 0.95) 0 14px, transparent 15px),
        radial-gradient(circle at 88% 12%, rgba(231, 154, 118, 0.22) 0 26px, transparent 27px),
        radial-gradient(circle at 8% 76%, rgba(143, 179, 148, 0.2) 0 30px, transparent 31px),
        radial-gradient(circle at 94% 84%, rgba(255, 255, 255, 0.75) 0 18px, transparent 19px),
        repeating-linear-gradient(115deg, transparent 0 22px, rgba(255, 255, 255, 0.18) 22px 23px),
        radial-gradient(circle at 1px 1px, rgba(139, 105, 78, 0.08) 1px, transparent 0);
    background-size: auto, auto, auto, auto, 180px 180px, 24px 24px;
    animation: posPlayfulDrift 18s ease-in-out infinite alternate;
    content: '';
    opacity: 0.72;
    pointer-events: none;
}

.pos-sidebar::after {
    position: absolute;
    inset: 0;
    z-index: 2;
    padding: 1px;
    border-radius: inherit;
    background: linear-gradient(145deg, rgba(255, 255, 255, 0.96), rgba(231, 154, 118, 0.28) 44%, rgba(143, 179, 148, 0.26) 74%, rgba(255, 255, 255, 0.92));
    box-shadow:
        inset 0 1px 0 rgba(255, 255, 255, 0.9),
        inset 16px 0 34px rgba(255, 255, 255, 0.16),
        inset -14px 0 32px rgba(139, 105, 78, 0.05);
    content: '';
    pointer-events: none;
    -webkit-mask: linear-gradient(#000 0 0) content-box, linear-gradient(#000 0 0);
    -webkit-mask-composite: xor;
    mask: linear-gradient(#000 0 0) content-box, linear-gradient(#000 0 0);
    mask-composite: exclude;
}

.pos-sidebar > * {
    position: relative;
    z-index: 1;
}

@keyframes posPlayfulDrift {
    from {
        background-position: 0 0, 0 0, 0 0, 0 0, 0 0, 0 0;
    }

    to {
        background-position: 14px -8px, -18px 10px, 12px -14px, -10px -8px, 24px 18px, 6px 6px;
    }
}

.pos-sidebar .pos-brand {
    display: grid;
    grid-template-columns: 44px minmax(0, 1fr);
    column-gap: 12px;
    padding: 18px;
    border-bottom-color: rgba(255, 255, 255, 0.8);
    background: linear-gradient(180deg, rgba(255, 255, 255, 0.46), rgba(255, 255, 255, 0));
    text-align: left;
}

.pos-sidebar .pos-brand::before {
    position: absolute;
    top: 20px;
    right: 18px;
    width: 34px;
    height: 34px;
    border: 1px dashed rgba(231, 154, 118, 0.55);
    border-radius: 50%;
    background: radial-gradient(circle at 32% 28%, rgba(255, 255, 255, 0.96), rgba(251, 230, 216, 0.45) 62%, transparent 64%);
    box-shadow: 18px 20px 0 -12px rgba(143, 179, 148, 0.4), -10px 30px 0 -13px rgba(231, 154, 118, 0.38);
    content: '';
    pointer-events: none;
}

.pos-sidebar .pos-brand::after {
    height: 2px;
    background: linear-gradient(90deg, rgba(231, 154, 118, 0.45), rgba(143, 179, 148, 0.18), transparent);
}

.pos-sidebar .pos-logo {
    grid-row: 1 / 3;
    width: 44px;
    height: 44px;
    margin: 0;
    border: 1px solid rgba(255, 255, 255, 0.95);
    border-radius: 15px;
    background: rgba(255, 255, 255, 0.78);
    box-shadow: 0 8px 18px rgba(120, 75, 35, 0.12), inset 0 1px 0 rgba(255, 255, 255, 0.98);
    transform: rotate(-5deg);
    transition: transform 0.3s ease, box-shadow 0.3s ease;
}

.pos-sidebar:hover .pos-logo {
    box-shadow: 0 11px 22px rgba(120, 75, 35, 0.16), inset 0 1px 0 rgba(255, 255, 255, 0.98);
    transform: rotate(0deg) translateY(-2px);
}

.pos-sidebar .pos-brand h1 {
    align-self: end;
    margin: 0;
    padding-top: 0;
    color: var(--pos-ink);
    font-size: 20px;
    font-weight: 700;
    letter-spacing: -0.3px;
    transform: none;
}

.pos-sidebar .pos-brand p {
    align-self: start;
    margin-top: 3px;
    color: var(--pos-peach);
    font-size: 11px;
    font-weight: 600;
    letter-spacing: 1.4px;
    text-transform: uppercase;
    transform: none;
}

.pos-sidebar .s-tab {
    min-height: 44px;
    gap: 8px;
    padding: 8px 12px;
    border: 1px solid rgba(255, 255, 255, 0.82);
    border-radius: 14px;
    background: rgba(255, 255, 255, 0.48);
    color: var(--pos-muted);
    font-size: 14px;
    box-shadow: inset 0 1px 0 rgba(255, 255, 255, 0.85);
    transition: background-color 0.22s ease, border-color 0.22s ease, color 0.22s ease, transform 0.22s ease, box-shadow 0.22s ease;
}

.pos-sidebar .s-tab:hover {
    background: rgba(255, 255, 255, 0.76);
    color: var(--pos-ink);
    transform: translateY(-1px);
}

.pos-sidebar .s-tab.active {
    border-color: rgba(255, 255, 255, 0.96);
    background: linear-gradient(135deg, #fff7ef, var(--pos-peach-soft));
    color: var(--pos-ink);
    font-weight: 600;
    box-shadow: 0 8px 18px rgba(231, 154, 118, 0.18), inset 0 1px 0 rgba(255, 255, 255, 0.96);
}

.pos-sidebar .s-tab.active::before {
    top: auto;
    right: auto;
    bottom: 6px;
    left: 14px;
    width: 22px;
    height: 3px;
    border-radius: 999px;
    background: linear-gradient(90deg, var(--pos-peach), var(--pos-sage));
    box-shadow: none;
}

.pos-sidebar .s-tab i {
    color: var(--pos-peach);
}

.pos-search-wrap .input-group {
    min-height: 44px;
    border: 1px solid rgba(255, 255, 255, 0.88);
    border-radius: 14px;
    background: rgba(255, 255, 255, 0.76);
    box-shadow: inset 0 1px 0 rgba(255, 255, 255, 0.94), 0 6px 16px rgba(94, 67, 48, 0.06);
    transition: border-color 0.22s ease, box-shadow 0.22s ease;
}

.pos-search-wrap .input-group:focus-within {
    border-color: rgba(231, 154, 118, 0.62);
    box-shadow: 0 0 0 3px rgba(231, 154, 118, 0.14), inset 0 1px 0 rgba(255, 255, 255, 0.94);
}

.pos-search-wrap .input-group-text {
    color: var(--pos-peach);
}

.pos-search-wrap .form-control {
    color: var(--pos-ink);
}

.pos-search-wrap .form-control::placeholder {
    color: var(--pos-muted);
}

.pos-categories-label {
    color: var(--pos-muted);
    font-size: 10px;
    font-weight: 700;
    letter-spacing: 1.2px;
    text-transform: uppercase;
}

.pos-categories-label::after {
    background: linear-gradient(90deg, rgba(231, 154, 118, 0.42), rgba(143, 179, 148, 0.16), transparent);
}

.pos-sidebar .cat-btn {
    min-height: 42px;
    gap: 9px;
    padding: 6px 10px;
    border: 1px solid transparent;
    border-radius: 14px;
    background: transparent;
    color: #6a584b;
    font-size: 13px;
    transition: background-color 0.22s ease, border-color 0.22s ease, color 0.22s ease, transform 0.22s ease, box-shadow 0.22s ease;
}

.pos-sidebar .cat-btn > i {
    flex: 0 0 26px;
    width: 26px;
    height: 26px;
    margin: 0 !important;
    border-radius: 9px;
    background: rgba(255, 255, 255, 0.66);
    color: #c17d55;
    font-size: 15px;
    transition: background-color 0.22s ease, color 0.22s ease, transform 0.22s ease;
}

.pos-sidebar .cat-btn:hover {
    border-color: rgba(255, 255, 255, 0.88);
    background: rgba(255, 255, 255, 0.66);
    color: var(--pos-ink);
    transform: translateX(3px);
}

.pos-sidebar .cat-btn:hover > i {
    background: var(--pos-peach-soft);
    color: var(--pos-peach);
    transform: rotate(-6deg);
}

.pos-sidebar .cat-btn.active {
    border-color: rgba(255, 255, 255, 0.94);
    background: linear-gradient(135deg, #fffaf4, var(--pos-peach-soft));
    color: var(--pos-ink);
    font-weight: 600;
    box-shadow: 0 8px 18px rgba(231, 154, 118, 0.14), inset 0 1px 0 rgba(255, 255, 255, 0.96);
}

.pos-sidebar .cat-btn.active::before {
    top: 10px;
    bottom: 10px;
    left: 8px;
    width: 3px;
    border-radius: 999px;
    background: linear-gradient(180deg, var(--pos-peach), var(--pos-sage));
}

.pos-sidebar .cat-btn.active > i {
    background: linear-gradient(135deg, #f3b18e, var(--pos-peach));
    color: #fffaf4;
    box-shadow: 0 4px 10px rgba(231, 154, 118, 0.25);
}

.pos-sidebar .cat-btn .cat-count {
    border: 1px solid rgba(255, 255, 255, 0.64);
    background: var(--pos-sage-soft);
    color: #6f8d72;
    border-radius: 8px;
    font-size: 11px;
}

.pos-sidebar .cat-btn.active .cat-count {
    background: #f8dfcf;
    color: #a35f3a;
}

.pos-sidebar::-webkit-scrollbar-thumb,
.pos-categories::-webkit-scrollbar-thumb {
    border: 2px solid transparent;
    background: rgba(255, 255, 255, 0.7);
    background-clip: padding-box;
}

.pos-sidebar-footer {
    border-top-color: rgba(255, 255, 255, 0.8);
    background: linear-gradient(180deg, rgba(255, 255, 255, 0), rgba(255, 255, 255, 0.32));
}

.pos-sidebar-status {
    border: 1px solid rgba(255, 255, 255, 0.94);
    border-radius: 18px;
    background: rgba(255, 255, 255, 0.72);
    box-shadow: 0 8px 20px rgba(94, 67, 48, 0.07), inset 0 1px 0 rgba(255, 255, 255, 0.96);
}

.pos-sidebar-status-heading strong {
    color: var(--pos-sage);
}

.pos-sidebar-status-track {
    background: #eeeae2;
}

.pos-sidebar-status-track span {
    background: linear-gradient(90deg, var(--pos-sage), var(--pos-peach));
}

.pos-sidebar-status p::before {
    background: var(--pos-sage);
}

.pos-sidebar .pos-cashier {
    background: transparent;
}

.pos-sidebar .pos-cashier-avatar {
    border: 2px solid rgba(255, 255, 255, 0.96);
    border-radius: 50%;
    background: linear-gradient(135deg, #f8d8c3, #efb38f);
    color: #6f432c;
    box-shadow: 0 5px 14px rgba(120, 75, 35, 0.14), inset 0 1px 0 rgba(255, 255, 255, 0.85);
}

.pos-sidebar .pos-cashier-info .name {
    color: var(--pos-ink);
}

.pos-sidebar .pos-cashier-info .label {
    color: var(--pos-muted);
}

.pos-sidebar .cat-btn:focus-visible,
.pos-sidebar .s-tab:focus-visible,
.pos-search-wrap .form-control:focus-visible {
    outline: 2px solid var(--pos-peach);
    outline-offset: 2px;
}

@media (max-width: 992px) {
    .pos-sidebar {
        border-right: 0;
        border-bottom: 1px solid rgba(255, 255, 255, 0.88);
        border-radius: 0 0 24px 24px;
    }

    .pos-sidebar .pos-brand {
        grid-template-columns: 36px minmax(0, 1fr);
        column-gap: 10px;
        padding: 10px 14px;
    }

    .pos-sidebar .pos-logo {
        width: 36px;
        height: 36px;
        border-radius: 12px;
    }

    .pos-sidebar .pos-brand h1 {
        font-size: 16px;
    }
}

@media (max-width: 576px) {
    .pos-sidebar {
        border-radius: 0 0 18px 18px;
    }

    .pos-sidebar .pos-cashier-info .name {
        max-width: 130px;
    }

    .pos-sidebar .cat-btn {
        border-radius: 999px;
    }
}

@supports not ((backdrop-filter: blur(1px)) or (-webkit-backdrop-filter: blur(1px))) {
    .pos-sidebar {
        background: rgba(255, 250, 243, 0.95);
    }
}

@media (prefers-reduced-motion: reduce) {
    .pos-sidebar::before {
        animation: none;
    }

    .pos-sidebar .pos-logo,
    .pos-sidebar .s-tab,
    .pos-sidebar .cat-btn,
    .pos-sidebar .cat-btn > i {
        transition: none;
    }

    .pos-sidebar:hover .pos-logo,
    .pos-sidebar .s-tab:hover,
    .pos-sidebar .cat-btn:hover,
    .pos-sidebar .cat-btn:hover > i {
        transform: none;
    }
}

body.pos-page {
    --pos-ink: #3d2b21;
    --pos-muted: #7a6656;
    --pos-peach: #d98860;
    --pos-peach-soft: #f6dcc9;
    --pos-sage: #7da184;
    --pos-sage-soft: #dce9d8;
    --pos-line: rgba(255, 248, 238, 0.68);

    background-color: #efe3d5 !important;
    background-image:
        radial-gradient(circle at 8% -6%, rgba(255, 249, 240, 0.88), transparent 38%),
        radial-gradient(circle at 96% 10%, rgba(199, 118, 82, 0.3), transparent 34%),
        radial-gradient(circle at 20% 90%, rgba(104, 141, 111, 0.22), transparent 32%),
        radial-gradient(circle at 1px 1px, rgba(81, 54, 36, 0.08) 1px, transparent 0) !important;
}

.pos-sidebar {
    border-color: var(--pos-line);
    border-right-color: rgba(255, 248, 238, 0.82);
    background:
        radial-gradient(circle at 12% 2%, rgba(255, 249, 240, 0.78), transparent 34%),
        radial-gradient(ellipse at 105% 18%, rgba(199, 118, 82, 0.28), transparent 34%),
        radial-gradient(ellipse at -10% 88%, rgba(104, 141, 111, 0.26), transparent 34%),
        radial-gradient(circle at 1px 1px, rgba(81, 54, 36, 0.11) 1px, transparent 0),
        linear-gradient(150deg, rgba(235, 219, 202, 0.9), rgba(244, 225, 209, 0.84) 48%, rgba(216, 230, 213, 0.88));
    box-shadow:
        inset 2px 2px 0 rgba(255, 248, 238, 0.78),
        inset -2px -2px 0 rgba(74, 48, 30, 0.1),
        inset 0 -28px 52px rgba(91, 58, 36, 0.08),
        16px 0 44px rgba(63, 42, 28, 0.14);
    -webkit-backdrop-filter: blur(26px) saturate(140%) brightness(0.96);
    backdrop-filter: blur(26px) saturate(140%) brightness(0.96);
}

.pos-sidebar::before {
    background:
        radial-gradient(circle at 18% 18%, rgba(255, 249, 240, 0.78) 0 14px, transparent 15px),
        radial-gradient(circle at 88% 12%, rgba(199, 118, 82, 0.28) 0 26px, transparent 27px),
        radial-gradient(circle at 8% 76%, rgba(104, 141, 111, 0.26) 0 30px, transparent 31px),
        radial-gradient(circle at 94% 84%, rgba(255, 248, 238, 0.62) 0 18px, transparent 19px),
        repeating-linear-gradient(115deg, transparent 0 22px, rgba(255, 248, 238, 0.14) 22px 23px),
        radial-gradient(circle at 1px 1px, rgba(81, 54, 36, 0.1) 1px, transparent 0);
    opacity: 0.66;
}

.pos-sidebar::after {
    background: linear-gradient(145deg, rgba(255, 248, 238, 0.9), rgba(199, 118, 82, 0.34) 44%, rgba(104, 141, 111, 0.32) 74%, rgba(255, 248, 238, 0.86));
}

.pos-sidebar .pos-brand {
    border-bottom-color: rgba(255, 248, 238, 0.66);
    background: linear-gradient(180deg, rgba(255, 248, 238, 0.34), rgba(255, 248, 238, 0));
}

.pos-sidebar .pos-logo {
    background: rgba(255, 248, 238, 0.7);
}

.pos-sidebar .s-tab {
    border-color: rgba(255, 248, 238, 0.68);
    background: rgba(255, 248, 238, 0.4);
}

.pos-sidebar .s-tab:hover {
    background: rgba(255, 248, 238, 0.66);
}

.pos-sidebar .s-tab.active {
    background: linear-gradient(135deg, #f5e4d3, var(--pos-peach-soft));
}

.pos-search-wrap .input-group {
    border-color: rgba(255, 248, 238, 0.78);
    background: rgba(255, 248, 238, 0.7);
}

.pos-sidebar .cat-btn {
    color: #5c4a3d;
}

.pos-sidebar .cat-btn > i {
    background: rgba(255, 248, 238, 0.6);
}

.pos-sidebar .cat-btn:hover {
    background: rgba(255, 248, 238, 0.6);
    color: #39281e;
}

.pos-sidebar .cat-btn.active {
    background: linear-gradient(135deg, #f5e7d8, var(--pos-peach-soft));
}

.pos-sidebar-footer {
    border-top-color: rgba(255, 248, 238, 0.64);
    background: linear-gradient(180deg, rgba(255, 248, 238, 0), rgba(255, 248, 238, 0.24));
}

.pos-sidebar-status {
    border-color: rgba(255, 248, 238, 0.78);
    background: rgba(255, 248, 238, 0.66);
}

.pos-sidebar-status-heading strong {
    color: #668b6e;
}

@supports not ((backdrop-filter: blur(1px)) or (-webkit-backdrop-filter: blur(1px))) {
    .pos-sidebar {
        background: rgba(235, 219, 202, 0.96);
    }
}

.pos-sidebar .pos-brand {
    display: flex;
    flex-direction: column;
    align-items: center;
    justify-content: center;
    gap: 5px;
    padding: 24px 18px 20px;
    grid-template-columns: none;
    text-align: center;
}

.pos-sidebar .pos-brand::before {
    top: 18px;
    right: 50%;
    width: 26px;
    height: 26px;
    opacity: 0.72;
    transform: translateX(58px);
    box-shadow: 14px 16px 0 -10px rgba(143, 179, 148, 0.36), -8px 24px 0 -11px rgba(231, 154, 118, 0.34);
}

.pos-sidebar .pos-logo {
    grid-row: auto;
    width: 72px;
    height: 72px;
    margin: 0 auto 4px;
    padding: 12px;
    border-radius: 24px;
    transform: none;
}

.pos-sidebar:hover .pos-logo {
    transform: translateY(-2px);
}

.pos-sidebar .pos-logo img {
    width: 100%;
    height: 100%;
    object-fit: contain;
}

.pos-sidebar .pos-brand h1,
.pos-sidebar .pos-brand p {
    align-self: center;
    width: 100%;
    margin: 0;
    text-align: center;
    transform: none;
}

.pos-sidebar .pos-brand h1 {
    font-size: 18px;
    line-height: 1.15;
}

.pos-sidebar .pos-brand p {
    font-size: 10px;
}

@media (max-width: 992px) {
    .pos-sidebar .pos-brand {
        gap: 4px;
        padding: 14px 12px 12px;
    }

    .pos-sidebar .pos-brand::before {
        top: 10px;
        width: 20px;
        height: 20px;
        transform: translateX(48px);
    }

    .pos-sidebar .pos-logo {
        width: 56px;
        height: 56px;
        margin-bottom: 2px;
        padding: 9px;
        border-radius: 18px;
    }

    .pos-sidebar .pos-brand h1 {
        font-size: 15px;
    }

    .pos-sidebar .pos-brand p {
        font-size: 9px;
    }
}

@media (prefers-reduced-motion: reduce) {
    .pos-sidebar:hover .pos-logo {
        transform: none;
    }
}

.pos-sidebar .pos-logo {
    width: 96px;
    height: 96px;
    margin: 0 auto 6px;
    padding: 0;
    border: 0;
    border-radius: 0;
    background: transparent;
    box-shadow: none;
}

.pos-sidebar:hover .pos-logo {
    box-shadow: none;
    transform: scale(1.03);
}

.pos-sidebar .pos-logo img {
    display: block;
    width: 100%;
    height: 100%;
    object-fit: contain;
}

@media (max-width: 992px) {
    .pos-sidebar .pos-logo {
        width: 76px;
        height: 76px;
        margin-bottom: 4px;
    }
}

@media (max-width: 576px) {
    .pos-sidebar .pos-logo {
        width: 68px;
        height: 68px;
    }
}

@media (prefers-reduced-motion: reduce) {
    .pos-sidebar:hover .pos-logo {
        transform: none;
    }
}
.pos-online-order-lookup {
    margin: 10px 12px 0;
    padding: 12px;
    border: 1px solid rgba(105, 73, 48, 0.13);
    border-radius: 13px;
    background: rgba(255, 252, 246, 0.68);
}
.pos-online-order-lookup h2 {
    margin: 0 0 9px;
    color: #60442f;
    font-size: 11px;
    font-weight: 800;
    letter-spacing: 0.02em;
    text-transform: uppercase;
}
.pos-online-order-lookup h2 i {
    margin-right: 5px;
    color: #8a633c;
}
.pos-qr-search-toggle {
    display: flex;
    align-items: center;
    justify-content: center;
    gap: 7px;
    width: 100%;
    padding: 9px;
    border: 1px solid rgba(105, 73, 48, 0.17);
    border-radius: 9px;
    background: #fffaf2;
    color: #60442f;
    font: inherit;
    font-size: 11px;
    font-weight: 800;
}
.pos-qr-search-panel {
    padding-top: 9px;
}
#onlineOrderLookupForm {
    display: flex;
    gap: 6px;
}
#onlineOrderNumber {
    width: 100%;
    min-width: 0;
    padding: 8px 9px;
    border: 1px solid rgba(105, 73, 48, 0.18);
    border-radius: 9px;
    background: #fffdf9;
    color: #39281e;
    font: inherit;
    font-size: 11px;
}
#onlineOrderLookupForm button {
    flex: 0 0 34px;
    border: 0;
    border-radius: 9px;
    background: #624630;
    color: #fffaf3;
}
.pos-online-order-result {
    margin-top: 9px;
    color: #60442f;
    font-size: 10px;
    line-height: 1.5;
    overflow-wrap: anywhere;
}
.pos-online-order-result .online-order-items {
    margin: 7px 0;
    padding-left: 15px;
}
.pos-online-order-result .qr-order-result-card {
    margin-top: 7px;
    padding: 9px;
    border: 1px solid rgba(105, 73, 48, 0.14);
    border-radius: 9px;
    background: rgba(255, 255, 255, 0.72);
}
.pos-online-order-result .qr-order-result-card:first-child {
    margin-top: 0;
}
.pos-online-order-result .online-order-confirm {
    width: 100%;
    margin-top: 5px;
    padding: 8px;
    border: 0;
    border-radius: 8px;
    background: #748e6d;
    color: #fff;
    font-size: 10px;
    font-weight: 700;
}
.pos-online-order-result .qr-order-load {
    width: 100%;
    margin-top: 6px;
    padding: 7px;
    border: 0;
    border-radius: 8px;
    background: #624630;
    color: #fffaf3;
    font-size: 10px;
    font-weight: 700;
}
.pos-qr-order-banner {
    margin: 10px 12px 0;
    padding: 9px 11px;
    border: 1px solid rgba(116, 142, 109, 0.3);
    border-radius: 10px;
    background: rgba(116, 142, 109, 0.1);
    color: #536e4f;
    font-size: 10px;
    font-weight: 700;
    line-height: 1.5;
}
</style>

<div class="app-shell">
    <div class="app-shell-main">
        <?php require __DIR__ . '/../../includes/app_topbar.php'; ?>
        <main class="app-content dashboard-content pos-content" id="app-content">

<div class="pos-wrapper">

    <aside class="pos-sidebar">
        <div class="pos-brand">
            <div class="pos-logo">
                <img src="<?= BASE_URL ?>/assets/images/brew-bean-logo.svg?v=<?= filemtime(__DIR__ . '/../../assets/images/brew-bean-logo.svg') ?>" alt="" aria-hidden="true">
            </div>
            <h1>Brew &amp; Bean</h1>
            <p>Point of Sale</p>
        </div>

        <div class="pos-sidebar-content">
            <div class="pos-sidebar-tabs">
                <button class="s-tab active" data-stab="menu" onclick="switchSTab('menu', this)"><i class="bi bi-grid me-2"></i>Menu</button>
            </div>

            <div class="pos-search-wrap">
                <div class="input-group">
                    <span class="input-group-text"><i class="bi bi-search"></i></span>
                    <input type="text" class="form-control" id="posSearch" placeholder="Search products..." autocomplete="off">
                </div>
            </div>

            <div class="pos-categories" id="stabMenu">
                <div class="pos-categories-label">Coffee categories</div>
                <button class="cat-btn active" data-category="all" onclick="filterCategory('all', this)">
                    <i class="bi bi-grid-3x3-gap-fill me-2"></i>All <span class="cat-count"><?php echo count($products); ?></span>
                </button>
                <?php foreach ($categories as $cat): ?>
                <button class="cat-btn" data-category="<?php echo $cat['category_id']; ?>" onclick="filterCategory(<?php echo $cat['category_id']; ?>, this)">
                    <i class="bi bi-cup-hot me-2"></i><?php echo htmlspecialchars($cat['name']); ?>
                    <span class="cat-count"><?php echo count(array_filter($products, fn($p) => $p['category_id'] == $cat['category_id'])); ?></span>
                </button>
                <?php endforeach; ?>
            </div>
        </div>

        <div class="pos-sidebar-footer">
            <div class="pos-sidebar-status">
                <div class="pos-sidebar-status-heading">
                    <span>Available items</span>
                    <strong><?php echo $availableProductCount; ?> / <?php echo count($products); ?></strong>
                </div>
                <div class="pos-sidebar-status-track" role="progressbar" aria-label="Available products" aria-valuemin="0" aria-valuemax="<?php echo max(1, count($products)); ?>" aria-valuenow="<?php echo $availableProductCount; ?>">
                    <span style="width: <?php echo $availableProductPercent; ?>%;"></span>
                </div>
                <p>Ready to add to an order</p>
            </div>

            <div class="pos-cashier">
                <div class="pos-cashier-avatar"><?php echo strtoupper(substr($cashier_name, 0, 1)); ?></div>
                <div class="pos-cashier-info">
                    <div class="name"><?php echo htmlspecialchars($cashier_name); ?></div>
                    <div class="label">Cashier</div>
                </div>
            </div>
        </div>
    </aside>

    <main class="pos-menu">
        <div class="pos-menu-header">
            <h2><i class="bi bi-menu-app me-2"></i>Menu</h2>
            <div class="pos-header-right">
                <span class="count" id="productCount"><?php echo count($products); ?> products</span>
                <span class="pos-clock" id="posClock"></span>
            </div>
        </div>
        <div id="pos-pour-root" class="pos-pour-root"></div>
        <svg aria-hidden="true" focusable="false" width="0" height="0" style="position:absolute;overflow:hidden;">
            <defs>
                <filter id="pos-taro-liquid-tint" color-interpolation-filters="sRGB">
                    <feColorMatrix type="matrix" values="0.90 0.03 0.02 0 0.02 0.18 0.52 0.12 0 0.02 0.48 0.18 0.80 0 0.02 0 0 0 1 0"/>
                </filter>
                <filter id="pos-okinawa-liquid-tint" color-interpolation-filters="sRGB">
                    <feColorMatrix type="matrix" values="0.65 0.04 0.02 0 0.02 0.45 0.04 0.03 0 0.01 0.26 0.02 0.04 0 0.01 0 0 0 1 0"/>
                </filter>
                <filter id="pos-iced-tea-liquid-tint" color-interpolation-filters="sRGB">
                    <feColorMatrix type="matrix" values="0.82 0 0 0 0.24 0 0.76 0 0 0.16 0 0 0.72 0 0.04 0 0 0 1 0"/>
                </filter>
            </defs>
        </svg>
        <div class="pos-products" id="productGrid" style="display:none;" aria-hidden="true">
            <?php foreach ($products as $product):
                $productImg = resolveProductImage($product['image'] ?? null, $product['name'], false);
                $available = $product['status'] === 'available';
                $isDrinkProduct = preg_match('/coffee|tea|drink|beverage|refresh|frappe|juice|smoothie|soda|lemonade/i', (string) ($product['category_name'] ?? '')) === 1;
            ?>
            <div class="product-card<?php echo $available ? '' : ' unavailable'; ?>" data-id="<?php echo $product['product_id']; ?>" data-category="<?php echo $product['category_id']; ?>" data-category-name="<?php echo htmlspecialchars($product['category_name'] ?? ''); ?>" data-is-drink="<?php echo $isDrinkProduct ? '1' : '0'; ?>" data-name="<?php echo htmlspecialchars($product['name']); ?>" data-price="<?php echo $product['price']; ?>" onclick="<?php echo $available ? "openCustomizationModal({$product['product_id']}, '" . htmlspecialchars(addslashes($product['name'])) . "', {$product['price']})" : ''; ?>">
                <div class="img-wrap">
                    <?php if ($productImg): ?>
                    <img src="<?php echo $productImg; ?>" alt="<?php echo htmlspecialchars($product['name']); ?>" loading="lazy" onerror="this.style.display='none';this.nextElementSibling.style.display='flex'">
                    <svg class="no-img" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.5" stroke-linecap="round" stroke-linejoin="round" style="display:none;">
                        <path d="M18 8h1a4 4 0 0 1 0 8h-1"/>
                        <path d="M2 8h16v9a4 4 0 0 1-4 4H6a4 4 0 0 1-4-4V8z"/>
                        <line x1="6" y1="1" x2="6" y2="4"/>
                        <line x1="10" y1="1" x2="10" y2="4"/>
                        <line x1="14" y1="1" x2="14" y2="4"/>
                    </svg>
                    <?php else: ?>
                    <svg class="no-img" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.5" stroke-linecap="round" stroke-linejoin="round">
                        <path d="M18 8h1a4 4 0 0 1 0 8h-1"/>
                        <path d="M2 8h16v9a4 4 0 0 1-4 4H6a4 4 0 0 1-4-4V8z"/>
                        <line x1="6" y1="1" x2="6" y2="4"/>
                        <line x1="10" y1="1" x2="10" y2="4"/>
                        <line x1="14" y1="1" x2="14" y2="4"/>
                    </svg>
                    <?php endif; ?>
                    <span class="badge-avail <?php echo $available ? 'available' : 'unavailable'; ?>">
                        <?php echo $available ? 'In Stock' : 'Out of Stock'; ?>
                    </span>
                </div>
                <div class="card-body">
                    <h6><?php echo htmlspecialchars($product['name']); ?></h6>
                    <div class="product-category"><?php echo htmlspecialchars($product['category_name'] ?? ''); ?></div>
                    <div class="price">₱<?php echo number_format($product['price'], 2); ?></div>
                </div>
            </div>
            <?php endforeach; ?>
        </div>
    </main>

    <aside class="pos-cart">
        <div class="pos-cart-header">
            <h3><i class="bi bi-cart3 me-2"></i>Order</h3>
            <span class="cart-count" id="cartCount">0</span>
        </div>
        <section class="pos-online-order-lookup" aria-label="Search QR customer orders">
            <button type="button" class="pos-qr-search-toggle" id="qrOrderSearchToggle" aria-expanded="false">
                <i class="bi bi-qr-code-scan"></i> Search QR Order
            </button>
            <div class="pos-qr-search-panel" id="qrOrderSearchPanel" hidden>
                <form id="onlineOrderLookupForm">
                    <label class="visually-hidden" for="onlineOrderNumber">Online Order ID</label>
                    <input id="onlineOrderNumber" type="text" maxlength="32" placeholder="Online Order ID" autocomplete="off" required>
                    <button type="submit" aria-label="Search QR orders"><i class="bi bi-search"></i></button>
                </form>
                <div id="onlineOrderLookupResult" class="pos-online-order-result" role="status" aria-live="polite" hidden></div>
            </div>
            <input type="hidden" id="posCustomerPaymentCsrf" value="<?= htmlspecialchars((string) $_SESSION['pos_customer_payment_csrf'], ENT_QUOTES, 'UTF-8') ?>">
        </section>
        <div id="qrOrderCartBanner" class="pos-qr-order-banner" hidden></div>
        <div class="pos-cart-items" id="cartItems">
            <div class="cart-empty" id="cartEmpty">
                <i class="bi bi-cup-hot"></i>
                <p>Your order is brewing</p>
                <small>Choose a coffee to get started</small>
            </div>
        </div>
        <div class="pos-cart-summary" id="cartSummary" style="display:none;">
            <div class="summary-row">
                <span>Subtotal</span>
                <span class="summary-val" id="subtotal">₱0.00</span>
            </div>
            <div class="summary-row" id="taxSummaryRow">
                <span>Tax (12%)</span>
                <span class="summary-val" id="tax">₱0.00</span>
            </div>
            <div class="summary-row total">
                <span>Total</span>
                <span class="summary-val" id="total">₱0.00</span>
            </div>
            <button class="pos-checkout-btn" id="checkoutBtn" disabled>
                <i class="bi bi-credit-card me-2"></i>Checkout
            </button>
        </div>
    </aside>

</div>

<div class="modal fade" id="customizeModal" tabindex="-1" aria-labelledby="customizeModalTitle">
    <div class="modal-dialog modal-dialog-centered modal-lg customize-dialog">
        <div class="modal-content customize-content">
            <div class="modal-header customize-header">
                <div class="customize-heading">
                    <span class="customize-kicker">YOUR CUP, YOUR WAY</span>
                    <h2 class="modal-title" id="customizeModalTitle"><i class="bi bi-cup-hot"></i>Customize your drink</h2>
                    <p class="customize-subtitle">Make it a little more you.</p>
                </div>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close customization"></button>
            </div>
            <div class="modal-body customize-body">

                <div class="modal-product-summary" id="modalProductSummary">
                    <div class="summary-img" id="modalProductImg">
                        <svg width="36" height="36" viewBox="0 0 24 24" fill="none" stroke="#c8b8a8" stroke-width="1.5"><path d="M18 8h1a4 4 0 0 1 0 8h-1"/><path d="M2 8h16v9a4 4 0 0 1-4 4H6a4 4 0 0 1-4-4V8z"/><line x1="6" y1="1" x2="6" y2="4"/><line x1="10" y1="1" x2="10" y2="4"/><line x1="14" y1="1" x2="14" y2="4"/></svg>
                    </div>
                    <div class="summary-info">
                        <span class="cat-badge" id="modalCategoryBadge">Coffee</span>
                        <h3 id="modalProductName">Product Name</h3>
                        <span class="base-price" id="modalProductPrice">₱0.00</span>
                    </div>
                </div>

                <div class="modal-options-grid" id="drinkOptions">
                    <div class="modal-option">
                        <span class="opt-label">Size</span>
                        <div class="seg-group">
                            <input type="radio" class="size-opt" name="size" id="size-small" value="small" data-price="0" checked>
                            <label for="size-small">Small</label>
                            <input type="radio" class="size-opt" name="size" id="size-medium" value="medium" data-price="15">
                            <label for="size-medium">Medium<span class="seg-addon">+₱15</span></label>
                            <input type="radio" class="size-opt" name="size" id="size-large" value="large" data-price="25">
                            <label for="size-large">Large<span class="seg-addon">+₱25</span></label>
                        </div>
                    </div>
                    <div class="modal-option" id="tempSection">
                        <span class="opt-label">Temperature</span>
                        <div class="seg-group">
                            <input type="radio" class="temp-opt" name="temp" id="temp-hot" value="hot" checked>
                            <label for="temp-hot">Hot</label>
                            <input type="radio" class="temp-opt" name="temp" id="temp-iced" value="iced">
                            <label for="temp-iced">Iced</label>
                        </div>
                    </div>
                    <div class="modal-option">
                        <span class="opt-label">Sugar</span>
                        <div class="seg-group">
                            <input type="radio" class="sugar-opt" name="sugar" id="sugar-0" value="0%">
                            <label for="sugar-0">0%</label>
                            <input type="radio" class="sugar-opt" name="sugar" id="sugar-25" value="25%">
                            <label for="sugar-25">25%</label>
                            <input type="radio" class="sugar-opt" name="sugar" id="sugar-50" value="50%" checked>
                            <label for="sugar-50">50%</label>
                            <input type="radio" class="sugar-opt" name="sugar" id="sugar-75" value="75%">
                            <label for="sugar-75">75%</label>
                            <input type="radio" class="sugar-opt" name="sugar" id="sugar-100" value="100%">
                            <label for="sugar-100">100%</label>
                        </div>
                    </div>
                    <div class="modal-option">
                        <span class="opt-label">Ice</span>
                        <div class="seg-group">
                            <input type="radio" class="ice-opt" name="ice" id="ice-none" value="none">
                            <label for="ice-none">No Ice</label>
                            <input type="radio" class="ice-opt" name="ice" id="ice-less" value="less">
                            <label for="ice-less">Less Ice</label>
                            <input type="radio" class="ice-opt" name="ice" id="ice-regular" value="regular" checked>
                            <label for="ice-regular">Regular Ice</label>
                            <input type="radio" class="ice-opt" name="ice" id="ice-extra" value="extra">
                            <label for="ice-extra">Extra Ice</label>
                        </div>
                    </div>
                </div>

                <div class="modal-option full-width" id="drinkAddonsSection">
                    <span class="opt-label">Add-ons</span>
                    <div class="addons-grid" id="modalAddons">
                        <div class="addon-card" id="addon_extra_shot" data-price="25" data-quantity="0">
                            <span class="addon-name">Extra Shot</span>
                            <span class="addon-price">+₱25</span>
                            <span class="addon-quantity-control">
                                <button type="button" onclick="changeAddonQuantity('addon_extra_shot', -1)" aria-label="Remove one Extra Shot">−</button>
                                <span class="addon-quantity-value" id="addon_qty_extra_shot">0</span>
                                <button type="button" onclick="changeAddonQuantity('addon_extra_shot', 1)" aria-label="Add one Extra Shot">+</button>
                            </span>
                        </div>
                        <div class="addon-card" id="addon_vanilla" data-price="15" data-quantity="0">
                            <span class="addon-name">Vanilla Syrup</span>
                            <span class="addon-price">+₱15</span>
                            <span class="addon-quantity-control">
                                <button type="button" onclick="changeAddonQuantity('addon_vanilla', -1)" aria-label="Remove one Vanilla Syrup">−</button>
                                <span class="addon-quantity-value" id="addon_qty_vanilla">0</span>
                                <button type="button" onclick="changeAddonQuantity('addon_vanilla', 1)" aria-label="Add one Vanilla Syrup">+</button>
                            </span>
                        </div>
                        <div class="addon-card" id="addon_caramel" data-price="15" data-quantity="0">
                            <span class="addon-name">Caramel Sauce</span>
                            <span class="addon-price">+₱15</span>
                            <span class="addon-quantity-control">
                                <button type="button" onclick="changeAddonQuantity('addon_caramel', -1)" aria-label="Remove one Caramel Sauce">−</button>
                                <span class="addon-quantity-value" id="addon_qty_caramel">0</span>
                                <button type="button" onclick="changeAddonQuantity('addon_caramel', 1)" aria-label="Add one Caramel Sauce">+</button>
                            </span>
                        </div>
                        <div class="addon-card" id="addon_whipped_cream" data-price="20" data-quantity="0">
                            <span class="addon-name">Whipped Cream</span>
                            <span class="addon-price">+₱20</span>
                            <span class="addon-quantity-control">
                                <button type="button" onclick="changeAddonQuantity('addon_whipped_cream', -1)" aria-label="Remove one Whipped Cream">−</button>
                                <span class="addon-quantity-value" id="addon_qty_whipped_cream">0</span>
                                <button type="button" onclick="changeAddonQuantity('addon_whipped_cream', 1)" aria-label="Add one Whipped Cream">+</button>
                            </span>
                        </div>
                        <div class="addon-card" id="addon_soy_milk" data-price="20" data-quantity="0">
                            <span class="addon-name">Soy Milk</span>
                            <span class="addon-price">+₱20</span>
                            <span class="addon-quantity-control">
                                <button type="button" onclick="changeAddonQuantity('addon_soy_milk', -1)" aria-label="Remove one Soy Milk">−</button>
                                <span class="addon-quantity-value" id="addon_qty_soy_milk">0</span>
                                <button type="button" onclick="changeAddonQuantity('addon_soy_milk', 1)" aria-label="Add one Soy Milk">+</button>
                            </span>
                        </div>
                        <div class="addon-card" id="addon_almond_milk" data-price="25" data-quantity="0">
                            <span class="addon-name">Almond Milk</span>
                            <span class="addon-price">+₱25</span>
                            <span class="addon-quantity-control">
                                <button type="button" onclick="changeAddonQuantity('addon_almond_milk', -1)" aria-label="Remove one Almond Milk">−</button>
                                <span class="addon-quantity-value" id="addon_qty_almond_milk">0</span>
                                <button type="button" onclick="changeAddonQuantity('addon_almond_milk', 1)" aria-label="Add one Almond Milk">+</button>
                            </span>
                        </div>
                    </div>
                </div>

                <div class="qty-summary-row">
                    <div class="modal-option" style="margin-bottom:0;">
                        <span class="opt-label">Quantity</span>
                        <div class="qty-control">
                            <button onclick="modalQtyChange(-1)">−</button>
                            <span class="qty-value" id="modalQty">1</span>
                            <button onclick="modalQtyChange(1)">+</button>
                        </div>
                    </div>
                    <div>
                        <span class="opt-label" style="display:block;font-size:10px;font-weight:600;color:#8b7d6b;text-transform:uppercase;letter-spacing:0.8px;margin-bottom:7px;">Order Summary</span>
                        <div class="order-summary-card">
                            <div class="os-row"><span>Subtotal</span><span class="os-val" id="osSubtotal">₱0.00</span></div>
                            <div class="os-row" id="osAddonsRow"><span>Add-ons</span><span class="os-val" id="osAddons">₱0.00</span></div>
                            <div class="os-row"><span>Qty</span><span class="os-val" id="osQty">1</span></div>
                            <div class="os-row os-total"><span>TOTAL</span><span class="os-val" id="modalTotal">₱0.00</span></div>
                        </div>
                    </div>
                </div>

                <div class="modal-option full-width" style="margin-bottom:4px;">
                    <span class="opt-label">Notes</span>
                    <textarea id="modalInstructions" class="notes-area" rows="2" placeholder="Optional special instructions"></textarea>
                </div>

            </div>
            <div class="modal-footer-bar">
                <button type="button" class="modal-btn modal-btn-cancel" data-bs-dismiss="modal">Cancel</button>
                <button type="button" id="modalAddBtn" class="modal-btn modal-btn-primary"><i class="bi bi-cart-plus me-2"></i>Add to Order</button>
            </div>
        </div>
    </div>
</div>

<div class="modal fade" id="viewModal" tabindex="-1">
    <div class="modal-dialog modal-dialog-centered modal-dialog-scrollable">
        <div class="modal-content" style="border-radius:16px;border:none;box-shadow:0 16px 48px rgba(0,0,0,0.2);overflow:hidden;">
            <div class="modal-header" style="border:none;background:#faf7f3;padding:20px 24px 12px;">
                <h5 class="modal-title" style="font-family:'Playfair Display',serif;font-weight:700;color:#2c1810;font-size:18px;">
                    <i class="bi bi-receipt me-2"></i>Item Details
                </h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
            </div>
            <div class="modal-body" style="padding:16px 24px 20px;">
                <div class="d-flex align-items-center gap-3 mb-3 pb-3" style="border-bottom:1px solid #f0ebe5;">
                    <div id="viewProductImg" style="width:60px;height:60px;border-radius:12px;background:#f5f0eb;display:flex;align-items:center;justify-content:center;flex-shrink:0;overflow:hidden;">
                        <svg width="28" height="28" viewBox="0 0 24 24" fill="none" stroke="#c8b8a8" stroke-width="1.5"><path d="M18 8h1a4 4 0 0 1 0 8h-1"/><path d="M2 8h16v9a4 4 0 0 1-4 4H6a4 4 0 0 1-4-4V8z"/><line x1="6" y1="1" x2="6" y2="4"/><line x1="10" y1="1" x2="10" y2="4"/><line x1="14" y1="1" x2="14" y2="4"/></svg>
                    </div>
                    <div>
                        <h6 id="viewProductName" style="font-size:16px;font-weight:700;color:#2c1810;margin:0 0 2px;"></h6>
                        <span id="viewProductPrice" style="font-size:15px;font-weight:700;color:#c8a96e;"></span>
                    </div>
                </div>

                <div id="viewDetailsBody">
                    <div class="view-row drink-only-detail"><span class="view-label">Size</span><span class="view-value" id="viewSize">—</span></div>
                    <div class="view-row drink-only-detail"><span class="view-label">Temperature</span><span class="view-value" id="viewTemp">—</span></div>
                    <div class="view-row drink-only-detail"><span class="view-label">Sugar Level</span><span class="view-value" id="viewSugar">—</span></div>
                    <div class="view-row drink-only-detail"><span class="view-label">Ice Level</span><span class="view-value" id="viewIce">—</span></div>
                    <div class="view-row drink-only-detail"><span class="view-label">Add-ons</span><span class="view-value" id="viewAddons">None</span></div>
                    <div class="view-row"><span class="view-label">Quantity</span><span class="view-value" id="viewQty">—</span></div>
                    <div class="view-row"><span class="view-label">Instructions</span><span class="view-value" id="viewInstructions">None</span></div>
                    <div class="view-row view-total"><span class="view-label">Item Subtotal</span><span class="view-value" id="viewSubtotal" style="font-weight:700;color:#c8a96e;font-size:16px;">—</span></div>
                </div>
            </div>
            <div class="modal-footer" style="border:none;padding:0 24px 20px;">
                <button type="button" class="btn" data-bs-dismiss="modal" style="width:100%;padding:10px;border-radius:10px;border:1.5px solid #e0d5c9;background:transparent;color:#5d4037;font-weight:600;font-size:13px;font-family:'Inter',sans-serif;">Close</button>
            </div>
        </div>
    </div>
</div>

<div class="modal fade" id="reviewModal" tabindex="-1" aria-labelledby="reviewModalTitle">
    <div class="modal-dialog modal-dialog-centered modal-dialog-scrollable modal-lg">
        <div class="modal-content review-content">
            <div class="modal-header review-header">
                <div class="review-heading">
                    <span class="review-kicker">ALMOST READY</span>
                    <h2 class="modal-title" id="reviewModalTitle"><i class="bi bi-receipt"></i>Review Order</h2>
                    <p class="review-subtitle">Check your items and order details before payment.</p>
                </div>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close review order"></button>
            </div>
            <div class="modal-body review-body" id="reviewModalBody">
            </div>
            <div class="modal-footer review-footer">
                <button type="button" class="modal-btn modal-btn-cancel" data-bs-dismiss="modal"><i class="bi bi-arrow-left me-2"></i>Continue Shopping</button>
                <button type="button" class="modal-btn modal-btn-primary" id="reviewProceedBtn">
                    <i class="bi bi-credit-card me-2"></i>Proceed to Payment
                </button>
            </div>
        </div>
    </div>
</div>

<div class="modal fade" id="paymentModal" tabindex="-1" aria-labelledby="paymentModalTitle">
    <div class="modal-dialog modal-dialog-centered modal-dialog-scrollable payment-dialog">
        <div class="modal-content payment-content">
            <div class="modal-header payment-header">
                <div class="payment-heading">
                    <span class="payment-kicker">ONE LAST SIP</span>
                    <h2 class="modal-title" id="paymentModalTitle"><i class="bi bi-cup-hot"></i>Complete your order</h2>
                    <p class="payment-subtitle">Choose how you’d like to pay and you’re all set.</p>
                </div>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close payment"></button>
            </div>
            <div class="modal-body payment-body">
                <div class="payment-layout">
                    <section class="payment-overview">
                        <div class="pmt-grand-total">
                            <span class="pmt-gt-label"><i class="bi bi-stars"></i> Total to pay</span>
                            <span class="pmt-gt-value" id="pmtGrandTotal">₱0.00</span>
                            <span class="pmt-total-note">Thanks for choosing Brew &amp; Bean</span>
                        </div>
                        <div class="card review-summary-card pmt-summary-card">
                            <div class="card-body">
                                <div class="rsc-header"><i class="bi bi-receipt-cutoff"></i>Order Summary</div>
                                <div class="rsc-row"><span>Subtotal</span><span id="pmtSubtotal">₱0.00</span></div>
                                <div class="rsc-row"><span>Discount</span><span id="pmtDiscount">₱0.00</span></div>
                                <div class="rsc-row" id="pmtTaxExemptRow" style="display:none;"><span>VAT-exempt sales</span><span id="pmtTaxExempt">₱0.00</span></div>
                                <div class="rsc-row" id="pmtVatRow"><span>VAT</span><span id="pmtTax">₱0.00</span></div>
                                <div class="rsc-row rsc-grand-total"><span>Grand Total</span><span id="pmtGrandTotalDisplay">₱0.00</span></div>
                            </div>
                        </div>
                    </section>
                    <section class="payment-method-panel">
                        <div class="card review-summary-card pmt-method-card">
                            <div class="card-body">
                                <div class="pmt-section-heading">
                                    <span class="pmt-section-icon"><i class="bi bi-wallet2"></i></span>
                                    <span><strong>Payment method</strong><small>Pick your preferred way to pay</small></span>
                                </div>
                                <div class="pmt-options">
                                    <label class="pmt-option" onclick="document.getElementById('pmtCash').checked=true; onPmtMethodChange()">
                                        <input type="radio" name="pmtMethod" id="pmtCash" value="cash" checked onchange="onPmtMethodChange()">
                                        <span class="pmt-icon"><i class="bi bi-cash-coin"></i></span>
                                        <span class="pmt-label">Cash</span>
                                    </label>
                                    <label class="pmt-option" onclick="document.getElementById('pmtQrph').checked=true; onPmtMethodChange()">
                                        <input type="radio" name="pmtMethod" id="pmtQrph" value="qrph" onchange="onPmtMethodChange()">
                                        <span class="pmt-icon"><i class="bi bi-qr-code"></i></span>
                                        <span class="pmt-label">QRPh</span>
                                    </label>
                                    <label class="pmt-option" onclick="document.getElementById('pmtMaya').checked=true; onPmtMethodChange()">
                                        <input type="radio" name="pmtMethod" id="pmtMaya" value="maya" onchange="onPmtMethodChange()">
                                        <span class="pmt-icon"><i class="bi bi-wallet2"></i></span>
                                        <span class="pmt-label">Maya</span>
                                    </label>
                                </div>
                            </div>
                        </div>
                        <div class="pmt-maya-note" id="pmtMayaNote" style="display:none;">
                            <i class="bi bi-shield-lock"></i>
                            <span id="pmtMayaNoteText">Choose QRPh or sign in securely on Maya. Your Maya credentials are never entered in the POS.</span>
                        </div>
                        <div class="maya-payment-type" id="mayaPaymentTypeSection" style="display:none;" role="radiogroup" aria-label="Maya payment option">
                            <label class="maya-payment-type-option">
                                <input type="radio" name="mayaPaymentType" value="qrph" checked>
                                <span><strong>Scan QRPh</strong><small>Use Maya or another QRPh app</small></span>
                            </label>
                            <label class="maya-payment-type-option">
                                <input type="radio" name="mayaPaymentType" value="wallet">
                                <span><strong>Sign in to Maya</strong><small>Enter credentials on Maya’s secure page</small></span>
                            </label>
                        </div>
                        <div class="pmt-cash-section" id="pmtCashSection">
                            <div class="pmt-cash-heading"><i class="bi bi-cash-stack"></i><span>Cash payment</span></div>
                            <div class="pmt-cash-row">
                                <div class="pmt-cash-field">
                                    <label class="pmt-cash-label" for="cashReceived">Cash received</label>
                                    <div class="pmt-input-wrap">
                                        <span class="pmt-currency">₱</span>
                                        <input type="number" class="pmt-cash-input" id="cashReceived" placeholder="0.00" step="0.01" min="0" oninput="onCashReceivedChange()">
                                    </div>
                                </div>
                                <div class="pmt-change-display">
                                    <span class="pmt-cash-label">Change</span>
                                    <span class="pmt-change-value" id="changeDisplay">₱0.00</span>
                                </div>
                            </div>
                        </div>
                    </section>
                    </div>
                </div>
            <div class="modal-footer payment-footer">
                <button type="button" class="modal-btn modal-btn-cancel" data-bs-dismiss="modal"><i class="bi bi-arrow-left me-2"></i>Back to review</button>
                <button type="button" class="modal-btn modal-btn-primary" id="processPaymentBtn">
                    <i class="bi bi-check2-circle me-2"></i>Complete Payment
                </button>
            </div>
        </div>
    </div>
</div>

<div class="modal fade" id="mayaQrModal" tabindex="-1" aria-labelledby="mayaQrTitle" data-bs-backdrop="static" data-bs-keyboard="false">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content maya-qr-content">
            <div class="modal-header maya-qr-header">
                <div>
                    <h2 class="modal-title fs-5" id="mayaQrTitle"><i class="bi bi-qr-code me-2"></i>Scan Maya QRPh to pay</h2>
                    <small class="text-muted" id="mayaQrReceipt"></small>
                </div>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close QR payment"></button>
            </div>
            <div class="modal-body maya-qr-body">
                <div class="maya-qr-total" id="mayaQrTotal">₱0.00</div>
                <div class="maya-qr-frame">
                    <div id="mayaQrCode" aria-label="Maya QRPh payment code"></div>
                </div>
                <p class="maya-qr-status" id="mayaQrStatus" role="status">Scan this dynamic QRPh code using GCash, Maya, or another participating QRPh banking or wallet app.</p>
                <a class="maya-qr-link" id="mayaCheckoutLink" href="#" target="_blank" rel="noopener noreferrer">
                    <i class="bi bi-box-arrow-up-right"></i>Open Maya QR payment page
                </a>
            </div>
        </div>
    </div>
</div>

<div class="modal fade" id="successModal" tabindex="-1" data-bs-backdrop="static" data-bs-keyboard="false">
    <div class="modal-dialog modal-dialog-centered modal-dialog-scrollable modal-lg">
        <div class="modal-content" style="border-radius:18px;border:none;box-shadow:0 20px 60px rgba(0,0,0,0.25);overflow:hidden;">
            <div class="modal-body" style="padding:28px;text-align:center;">
                <div class="success-icon">&#10004;</div>
                <div class="success-title">Payment Successful</div>
                <div class="success-divider"></div>
                <div class="success-details">
                    <div class="s-detail" id="sOnlineOrderRow" hidden><span class="s-label">Online Order ID</span><span class="s-value" id="sOnlineOrder">—</span></div>
                    <div class="s-detail"><span class="s-label">Receipt Number</span><span class="s-value" id="sReceipt">—</span></div>
                    <div class="s-detail"><span class="s-label">Kitchen Queue ID</span><span class="s-value" id="sKitchenQueue">—</span></div>
                    <div class="s-detail"><span class="s-label">Transaction Date</span><span class="s-value" id="sDate">—</span></div>
                    <div class="s-detail s-detail-total"><span class="s-label">Grand Total</span><span class="s-value s-value-total" id="sTotal">₱0.00</span></div>
                </div>
                <div class="receipt-preview-wrap">
                    <div class="receipt-preview-heading"><i class="bi bi-receipt me-2"></i>Receipt Preview</div>
                    <div class="receipt-preview-status" id="receiptPreviewStatus" role="status">Preparing your receipt…</div>
                    <iframe id="receiptPreview" title="Receipt preview" loading="eager"></iframe>
                </div>
                <div class="success-actions">
                    <button type="button" class="modal-btn modal-btn-cancel" id="printReceiptBtn" disabled><i class="bi bi-printer me-2"></i>Print Receipt</button>
                    <button type="button" class="modal-btn modal-btn-cancel" id="downloadReceiptBtn" disabled><i class="bi bi-download me-2"></i>Download Receipt</button>
                    <button type="button" class="modal-btn modal-btn-primary" id="newOrderBtn"><i class="bi bi-cart-plus me-2"></i>New Order</button>
                </div>
            </div>
        </div>
    </div>
</div>

<style>
.pmt-grand-total {
    text-align: center;
    padding: 18px 20px;
    background: linear-gradient(135deg, #2c1810, #4e342e);
    border-radius: 14px;
}
.pmt-gt-label {
    display: block;
    font-size: 12px;
    font-weight: 600;
    text-transform: uppercase;
    letter-spacing: 1.5px;
    color: #c8a96e;
    margin-bottom: 4px;
}
.pmt-gt-value {
    display: block;
    font-size: 34px;
    font-weight: 800;
    color: #fff;
    font-family: 'Playfair Display', serif;
}
.pmt-options {
    display: grid;
    grid-template-columns: 1fr 1fr 1fr;
    gap: 10px;
}
.pmt-option {
    display: flex;
    flex-direction: column;
    align-items: center;
    gap: 8px;
    padding: 18px 12px 14px;
    border: 2px solid #ede5db;
    border-radius: 14px;
    cursor: pointer;
    transition: all 0.15s;
    background: #fffdfb;
    position: relative;
}
.pmt-option:hover {
    border-color: #c8a96e;
    background: #faf5ef;
}
.pmt-option input[type="radio"] {
    position: absolute;
    opacity: 0;
    pointer-events: none;
}
.pmt-option .pmt-icon {
    font-size: 28px;
    color: #c8a96e;
    line-height: 1;
}
.pmt-option .pmt-label {
    font-size: 12px;
    font-weight: 600;
    color: #2c1810;
    text-align: center;
    line-height: 1.2;
}
.pmt-option:has(input:checked) {
    border-color: #c8a96e;
    background: #faf5ef;
    box-shadow: 0 0 0 2px rgba(200,169,110,0.15);
}
.pmt-option:has(input:checked) .pmt-label {
    color: #4e342e;
}

.pmt-cash-section {
    margin-top: 14px;
    padding: 16px 18px;
    background: #faf5ef;
    border-radius: 14px;
    border: 1.5px solid #ede5db;
}
.pmt-cash-row {
    display: flex;
    gap: 16px;
    align-items: flex-start;
}
.pmt-cash-field {
    flex: 1;
}
.pmt-cash-label {
    display: block;
    font-size: 12px;
    font-weight: 600;
    color: #8b7d6b;
    text-transform: uppercase;
    letter-spacing: 0.8px;
    margin-bottom: 6px;
}
.pmt-input-wrap {
    position: relative;
    display: flex;
    align-items: center;
}
.pmt-currency {
    position: absolute;
    left: 14px;
    font-size: 20px;
    font-weight: 700;
    color: #2c1810;
    pointer-events: none;
}
.pmt-cash-input {
    width: 100%;
    padding: 12px 14px 12px 34px;
    border: 2px solid #ede5db;
    border-radius: 12px;
    font-size: 22px;
    font-weight: 700;
    font-family: 'Inter', sans-serif;
    color: #2c1810;
    background: #fffdfb;
    outline: none;
    transition: border-color 0.15s;
}
.pmt-cash-input:focus {
    border-color: #c8a96e;
    box-shadow: 0 0 0 3px rgba(200,169,110,0.1);
}
.pmt-cash-input::placeholder {
    color: #d4c8b8;
    font-weight: 400;
}
.pmt-change-display {
    min-width: 160px;
    text-align: center;
    padding: 12px 16px;
    background: #fffdfb;
    border-radius: 12px;
    border: 2px solid #ede5db;
}
.pmt-change-value {
    display: block;
    font-size: 28px;
    font-weight: 800;
    color: #27ae60;
    margin-top: 2px;
    font-family: 'Playfair Display', serif;
}

.success-icon {
    width: 64px;
    height: 64px;
    border-radius: 50%;
    background: linear-gradient(135deg, #27ae60, #2ecc71);
    color: #fff;
    font-size: 32px;
    line-height: 64px;
    margin: 0 auto 16px;
    box-shadow: 0 8px 24px rgba(39,174,96,0.25);
}
.success-title {
    font-family: 'Playfair Display', serif;
    font-size: 22px;
    font-weight: 700;
    color: #2c1810;
    margin-bottom: 14px;
}
.success-divider {
    width: 40px;
    height: 3px;
    background: #c8a96e;
    border-radius: 2px;
    margin: 0 auto 16px;
}
.success-details {
    text-align: left;
}
.s-detail {
    display: flex;
    justify-content: space-between;
    padding: 7px 0;
    border-bottom: 1px solid #f0ebe5;
    font-size: 13px;
}
.s-detail:last-of-type {
    border-bottom: none;
}
.s-label {
    color: #8b7d6b;
    font-weight: 500;
}
.s-value {
    font-weight: 600;
    color: #2c1810;
}
.s-detail-total {
    padding-top: 10px;
    margin-top: 4px;
    border-top: 1.5px solid #ede5db;
}
.s-value-total {
    font-size: 18px;
    font-weight: 800;
    color: #c8a96e;
}
.success-actions {
    display: flex;
    gap: 10px;
    margin-top: 20px;
}
.success-actions .modal-btn {
    flex: 1;
}
.receipt-preview-wrap {
    position: relative;
    margin-top: 20px;
    padding: 12px;
    border: 1px solid #ede5db;
    border-radius: 14px;
    background: #faf5ef;
    text-align: left;
}
.receipt-preview-heading {
    margin-bottom: 10px;
    color: #5d4037;
    font-size: 13px;
    font-weight: 700;
}
.receipt-preview-status {
    padding: 12px;
    color: #8b7d6b;
    font-size: 12px;
    text-align: center;
}
#receiptPreview {
    display: block;
    width: 100%;
    height: 360px;
    border: 1px solid #e8dfd4;
    border-radius: 8px;
    background: #fff;
}

.view-row {
    display: flex;
    justify-content: space-between;
    align-items: center;
    padding: 8px 0;
    border-bottom: 1px solid #f5f0eb;
}
.view-row:last-of-type {
    border-bottom: none;
}
.view-row.view-total {
    margin-top: 8px;
    padding-top: 12px;
    border-top: 2px solid #f0ebe5;
}
.view-label {
    font-size: 13px;
    color: #8b7d6b;
    font-weight: 500;
}
.view-value {
    font-size: 13px;
    color: #2c1810;
    font-weight: 600;
    text-align: right;
    max-width: 60%;
}

@media (max-width: 576px) {
    .pmt-options {
        grid-template-columns: repeat(3, minmax(0, 1fr));
        gap: 7px;
    }

    .pmt-option {
        min-width: 0;
        padding: 12px 6px 10px;
    }

    .pmt-option .pmt-icon {
        font-size: 24px;
    }

    .pmt-cash-row {
        flex-direction: column;
        gap: 10px;
    }

    .pmt-cash-field,
    .pmt-change-display {
        width: 100%;
        min-width: 0;
    }

    .pmt-cash-input {
        font-size: 18px;
    }

    .success-actions {
        flex-direction: column;
    }

    .success-actions .modal-btn {
        width: 100%;
    }

    #successModal .modal-body {
        padding: 20px 16px !important;
    }

    #receiptPreview {
        height: 320px;
    }
}

@media (max-width: 400px) {
    .pmt-options {
        grid-template-columns: repeat(2, minmax(0, 1fr));
    }

    .pmt-grand-total {
        padding: 14px;
    }

    .pmt-gt-value {
        font-size: clamp(26px, 9vw, 34px);
    }

    .s-detail {
        flex-wrap: wrap;
        gap: 4px 12px;
    }

    .s-value {
        overflow-wrap: anywhere;
        text-align: right;
    }
}

    #paymentModal .payment-dialog {
        width: calc(100% - 2rem);
        max-width: 900px;
    }

    #paymentModal .payment-content {
        max-height: calc(100vh - 2rem);
        overflow: hidden;
        border: 1px solid rgba(120, 75, 35, .14);
        border-radius: 28px;
        background: #fffdf9;
        box-shadow: 0 28px 80px rgba(42, 27, 16, .28);
        font-family: 'Poppins', sans-serif;
    }

    #paymentModal .payment-header {
        display: flex;
        align-items: center;
        justify-content: space-between;
        gap: 16px;
        padding: 21px 26px 18px;
        border: 0;
        border-bottom: 1px solid #eee5da;
        background:
            radial-gradient(circle at 94% 0, rgba(201, 164, 119, .2) 0 58px, transparent 59px),
            linear-gradient(115deg, #f8eddd, #fffaf2 62%, #fffdf9);
    }

    #paymentModal .payment-heading {
        min-width: 0;
    }

    #paymentModal .payment-kicker {
        display: block;
        margin: 0 0 5px 50px;
        color: #a16d3e;
        font-size: 9px;
        font-weight: 800;
        letter-spacing: 1.65px;
    }

    #paymentModal .payment-header .modal-title {
        display: flex;
        align-items: center;
        gap: 10px;
        margin: 0;
        color: #3a271d;
        font-family: 'Poppins', sans-serif;
        font-size: 21px;
        font-weight: 700;
        letter-spacing: -.35px;
    }

    #paymentModal .payment-header .modal-title i {
        display: inline-flex;
        align-items: center;
        justify-content: center;
        width: 40px;
        height: 40px;
        border: 1px solid #ead8c1;
        border-radius: 14px;
        background: linear-gradient(145deg, #fffaf0, #ead6b9);
        box-shadow: inset 0 1px rgba(255,255,255,.9), 0 5px 12px rgba(90,55,25,.08);
        color: #8d592f;
        font-size: 18px;
    }

    #paymentModal .payment-subtitle {
        margin: 4px 0 0 50px;
        color: #806c58;
        font-size: 12px;
    }

    #paymentModal .payment-header .btn-close {
        flex: 0 0 auto;
        width: 38px;
        height: 38px;
        margin: 0;
        border: 1px solid #e8d8c3;
        border-radius: 13px;
        background-color: rgba(255, 253, 249, .85);
        background-size: 11px;
        opacity: .8;
    }

    #paymentModal .payment-body {
        padding: 22px 26px 24px;
        overflow-y: auto;
        overscroll-behavior: contain;
        background:
            radial-gradient(circle at 0 0, rgba(233, 213, 184, .14), transparent 210px),
            #fffdf9;
    }

    #paymentModal .payment-layout {
        display: grid;
        grid-template-columns: minmax(250px, .82fr) minmax(0, 1.18fr);
        align-items: start;
        gap: 18px;
    }

    #paymentModal .payment-overview,
    #paymentModal .payment-method-panel {
        display: grid;
        min-width: 0;
        gap: 13px;
    }

    #paymentModal .pmt-grand-total {
        position: relative;
        overflow: hidden;
        padding: 22px 20px;
        border: 1px solid rgba(255,255,255,.2);
        border-radius: 20px;
        background:
            radial-gradient(circle at 95% 0, rgba(246, 224, 190, .22) 0 48px, transparent 49px),
            linear-gradient(135deg, #5c3b28, #3a271d 78%);
        box-shadow: 0 12px 24px rgba(58,39,29,.16);
        text-align: left;
    }

    #paymentModal .pmt-gt-label {
        display: flex;
        align-items: center;
        gap: 7px;
        margin: 0 0 8px;
        color: #e7c89f;
        font-family: 'Poppins', sans-serif;
        font-size: 10px;
        font-weight: 700;
        letter-spacing: 1.2px;
        text-transform: uppercase;
    }

    #paymentModal .pmt-gt-label i {
        font-size: 13px;
    }

    #paymentModal .pmt-gt-value {
        color: #fffaf2;
        font-family: 'Poppins', sans-serif;
        font-size: clamp(29px, 5vw, 38px);
        font-weight: 700;
        letter-spacing: -.8px;
        line-height: 1.15;
    }

    #paymentModal .pmt-total-note {
        display: block;
        margin-top: 9px;
        color: rgba(255,250,242,.72);
        font-size: 11px;
    }

    #paymentModal .pmt-summary-card,
    #paymentModal .pmt-method-card {
        margin: 0;
        border: 1px solid #eadfce;
        border-radius: 18px;
        background: rgba(255,254,250,.96);
        box-shadow: 0 5px 16px rgba(90,55,25,.045);
    }

    #paymentModal .pmt-summary-card .card-body,
    #paymentModal .pmt-method-card .card-body {
        padding: 17px 18px;
    }

    #paymentModal .pmt-summary-card .rsc-header {
        display: flex;
        align-items: center;
        gap: 8px;
        margin-bottom: 8px;
        color: #493627;
        font-family: 'Poppins', sans-serif;
        font-size: 14px;
        font-weight: 700;
    }

    #paymentModal .pmt-summary-card .rsc-header i {
        color: #9a6b41;
    }

    #paymentModal .pmt-summary-card .rsc-row {
        padding: 5px 0;
        color: #705b48;
        font-size: 12px;
    }

    #paymentModal .pmt-summary-card .rsc-grand-total {
        margin-top: 6px;
        padding-top: 10px;
        border-color: #e7d9c6;
        color: #3a271d;
        font-size: 13px;
    }

    #paymentModal .pmt-summary-card .rsc-grand-total span:last-child {
        color: #8e592f;
        font-size: 16px;
    }

    #paymentModal .pmt-section-heading {
        display: flex;
        align-items: center;
        gap: 11px;
        margin-bottom: 15px;
    }

    #paymentModal .pmt-section-icon {
        display: inline-flex;
        flex: 0 0 auto;
        align-items: center;
        justify-content: center;
        width: 38px;
        height: 38px;
        border: 1px solid #ead8c1;
        border-radius: 13px;
        background: linear-gradient(145deg, #fffaf0, #f0dfc8);
        color: #8d592f;
        font-size: 17px;
    }

    #paymentModal .pmt-section-heading strong,
    #paymentModal .pmt-section-heading small {
        display: block;
    }

    #paymentModal .pmt-section-heading strong {
        color: #493627;
        font-size: 14px;
        font-weight: 700;
    }

    #paymentModal .pmt-section-heading small {
        margin-top: 2px;
        color: #806c58;
        font-size: 11px;
    }

    #paymentModal .pmt-options {
        grid-template-columns: repeat(3, minmax(0, 1fr));
        gap: 9px;
    }

    #paymentModal .pmt-option {
        min-width: 0;
        min-height: 91px;
        gap: 8px;
        padding: 13px 7px 11px;
        border: 1px solid #eee2d1;
        border-radius: 15px;
        background: linear-gradient(145deg, #fffefa, #fffaf2);
        box-shadow: 0 3px 8px rgba(90,55,25,.025);
        transition: border-color .18s ease, background .18s ease, box-shadow .18s ease, transform .18s ease;
    }

    #paymentModal .pmt-option:hover {
        transform: translateY(-2px);
        border-color: #d7b58b;
        background: #fff8eb;
    }

    #paymentModal .pmt-option:focus-within {
        outline: 3px solid rgba(185,122,69,.2);
        outline-offset: 2px;
    }

    #paymentModal .pmt-option:has(input:checked) {
        border-color: #bd8f60;
        background: linear-gradient(145deg, #fff6e8, #f6e8d4);
        box-shadow: inset 0 0 0 1px rgba(189,143,96,.18), 0 5px 12px rgba(120,75,35,.08);
    }

    #paymentModal .pmt-option .pmt-icon {
        display: inline-flex;
        align-items: center;
        justify-content: center;
        width: 36px;
        height: 36px;
        border-radius: 12px;
        background: #f5eadb;
        color: #95643b;
        font-size: 18px;
    }

    #paymentModal .pmt-option:has(input:checked) .pmt-icon {
        background: #e9d2b4;
        color: #754a2c;
    }

    #paymentModal .pmt-option .pmt-label {
        color: #493627;
        font-family: 'Poppins', sans-serif;
        font-size: 10px;
        font-weight: 600;
        line-height: 1.25;
    }

    #paymentModal .pmt-cash-section {
        margin: 0;
        padding: 16px;
        border: 1px solid #eadfce;
        border-radius: 18px;
        background: linear-gradient(120deg, #fbf3e8, #fffaf3);
        box-shadow: 0 4px 12px rgba(90,55,25,.035);
    }

    #paymentModal .pmt-maya-note {
        align-items: flex-start;
        gap: 9px;
        padding: 12px 14px;
        border: 1px solid #e8d8c3;
        border-radius: 14px;
        background: #fff8eb;
        color: #705b48;
        font-family: 'Poppins', sans-serif;
        font-size: 11px;
        line-height: 1.55;
    }

    #paymentModal .pmt-maya-note i {
        flex: 0 0 auto;
        margin-top: 1px;
        color: #8e592f;
        font-size: 15px;
    }

    #mayaQrModal .maya-qr-content {
        overflow: hidden;
        border: 1px solid #eadfce;
        border-radius: 24px;
        background: #fffdf9;
        box-shadow: 0 24px 70px rgba(42, 27, 16, .28);
        font-family: 'Poppins', sans-serif;
    }

    #mayaQrModal .maya-qr-header {
        padding: 18px 22px;
        border-bottom: 1px solid #eee5da;
        background: linear-gradient(115deg, #f8eddd, #fffaf2 62%, #fffdf9);
    }

    #mayaQrModal .maya-qr-body {
        display: grid;
        justify-items: center;
        gap: 14px;
        padding: 24px;
        text-align: center;
    }

    #mayaQrModal .maya-qr-frame {
        display: grid;
        width: min(280px, 75vw);
        aspect-ratio: 1;
        place-items: center;
        padding: 12px;
        border: 1px solid #eadfce;
        border-radius: 18px;
        background: #fff;
        box-shadow: 0 8px 24px rgba(82, 57, 34, .1);
    }

    #mayaQrModal #mayaQrCode {
        display: grid;
        width: 100%;
        height: 100%;
        place-items: center;
    }

    #mayaQrModal #mayaQrCode img,
    #mayaQrModal #mayaQrCode canvas {
        display: block;
        max-width: 100%;
        max-height: 100%;
    }

    #mayaQrModal .maya-qr-status {
        max-width: 440px;
        margin: 0;
        color: #705b48;
        font-size: 13px;
        line-height: 1.6;
    }

    #mayaQrModal .maya-qr-total {
        color: #493627;
        font-size: 24px;
        font-weight: 700;
    }

    #mayaQrModal .maya-qr-link {
        display: inline-flex;
        min-height: 46px;
        align-items: center;
        justify-content: center;
        gap: 8px;
        padding: 10px 18px;
        border: 0;
        border-radius: 13px;
        background: linear-gradient(115deg, #e5c59b, #d2a779 48%, #bd8f60);
        color: #493627;
        font-size: 13px;
        font-weight: 700;
        text-decoration: none;
    }

    #mayaQrModal .maya-qr-link:hover {
        color: #493627;
        background: linear-gradient(115deg, #edd4af, #dfb98e 48%, #c99b6d);
    }

    #paymentModal .maya-payment-type {
        display: grid;
        grid-template-columns: repeat(2, minmax(0, 1fr));
        gap: 9px;
        margin-top: 12px;
    }

    #paymentModal .maya-payment-type-option {
        display: flex;
        min-height: 62px;
        align-items: center;
        gap: 9px;
        padding: 10px 12px;
        border: 1px solid #e8dccb;
        border-radius: 14px;
        background: #fffdf9;
        color: #624c38;
        cursor: pointer;
    }

    #paymentModal .maya-payment-type-option:has(input:checked) {
        border-color: #b98c5d;
        background: #fbf1e4;
        box-shadow: 0 0 0 2px rgba(185, 140, 93, .12);
    }

    #paymentModal .maya-payment-type-option input {
        accent-color: #805331;
    }

    #paymentModal .maya-payment-type-option strong,
    #paymentModal .maya-payment-type-option small {
        display: block;
    }

    #paymentModal .maya-payment-type-option strong {
        font-size: 11px;
    }

    #paymentModal .maya-payment-type-option small {
        margin-top: 2px;
        color: #8a7562;
        font-size: 9px;
        line-height: 1.35;
    }

    @media (max-width: 400px) {
        #paymentModal .maya-payment-type {
            grid-template-columns: minmax(0, 1fr);
        }
    }

    #paymentModal .pmt-cash-heading {
        display: flex;
        align-items: center;
        gap: 8px;
        margin-bottom: 13px;
        color: #493627;
        font-size: 13px;
        font-weight: 700;
    }

    #paymentModal .pmt-cash-heading i {
        color: #9a6b41;
        font-size: 16px;
    }

    #paymentModal .pmt-cash-row {
        gap: 11px;
        align-items: stretch;
    }

    #paymentModal .pmt-cash-label {
        color: #806c58;
        font-family: 'Poppins', sans-serif;
        font-size: 10px;
        letter-spacing: .55px;
    }

    #paymentModal .pmt-cash-input {
        min-height: 48px;
        padding: 10px 12px 10px 34px;
        border: 1px solid #e8d8c3;
        border-radius: 12px;
        background: #fffefa;
        color: #493627;
        font-family: 'Poppins', sans-serif;
        font-size: 20px;
        box-shadow: inset 0 1px 2px rgba(90,55,25,.035);
    }

    #paymentModal .pmt-cash-input:focus {
        border-color: #b97a45;
        box-shadow: 0 0 0 3px rgba(185,122,69,.12);
        outline: 0;
    }

    #paymentModal .pmt-currency {
        left: 13px;
        color: #8e592f;
        font-family: 'Poppins', sans-serif;
        font-size: 17px;
    }

    #paymentModal .pmt-change-display {
        display: flex;
        flex: 0 0 130px;
        flex-direction: column;
        justify-content: center;
        min-width: 0;
        padding: 10px;
        border: 1px solid #e8d8c3;
        border-radius: 12px;
        background: rgba(255,254,250,.88);
    }

    #paymentModal .pmt-change-value {
        margin-top: 3px;
        color: #795b39;
        font-family: 'Poppins', sans-serif;
        font-size: 20px;
        font-weight: 700;
    }

    #paymentModal .payment-footer {
        display: flex;
        gap: 12px;
        padding: 14px 26px;
        border-top: 1px solid #eee5da;
        background: linear-gradient(180deg, #fffdf9, #f8f0e5);
    }

    #paymentModal .payment-footer .modal-btn {
        min-height: 48px;
        padding: 11px 18px;
        border-radius: 13px;
        font-family: 'Poppins', sans-serif;
        font-size: 13px;
        font-weight: 600;
    }

    #paymentModal .payment-footer .modal-btn-primary {
        background: linear-gradient(115deg, #e5c59b, #d2a779 48%, #bd8f60);
        color: #493627;
        box-shadow: 0 7px 16px rgba(120,75,35,.16);
    }

    #paymentModal .payment-footer .modal-btn-primary:hover {
        background: linear-gradient(115deg, #edd4af, #dfb98e 48%, #c99b6d);
    }

    #paymentModal .payment-footer .modal-btn-cancel {
        border-color: #e6d8c6;
        background: #fffefa;
        color: #6b513c;
    }

    @media (max-width: 760px) {
        #paymentModal .payment-layout {
            grid-template-columns: minmax(0, 1fr);
        }

        #paymentModal .payment-overview {
            grid-template-columns: minmax(0, .9fr) minmax(0, 1.1fr);
            align-items: stretch;
        }
    }

    @media (max-width: 576px) {
        #paymentModal .payment-dialog {
            width: calc(100% - 1rem);
            margin: .5rem auto;
        }

        #paymentModal .payment-content {
            max-height: calc(100vh - 1rem);
            border-radius: 22px;
        }

        #paymentModal .payment-header {
            padding: 16px;
        }

        #paymentModal .payment-header .modal-title {
            gap: 8px;
            font-size: 18px;
        }

        #paymentModal .payment-header .modal-title i {
            width: 34px;
            height: 34px;
            font-size: 16px;
        }

        #paymentModal .payment-kicker,
        #paymentModal .payment-subtitle {
            margin-left: 42px;
        }

        #paymentModal .payment-subtitle {
            font-size: 11px;
        }

        #paymentModal .payment-body {
            padding: 14px;
        }

        #paymentModal .payment-overview {
            grid-template-columns: minmax(0, 1fr);
        }

        #paymentModal .pmt-grand-total {
            padding: 17px;
            border-radius: 17px;
        }

        #paymentModal .pmt-gt-value {
            font-size: clamp(29px, 9vw, 36px);
        }

        #paymentModal .pmt-options {
            grid-template-columns: repeat(3, minmax(0, 1fr));
            gap: 7px;
        }

        #paymentModal .pmt-option {
            min-height: 82px;
            padding: 10px 4px 8px;
        }

        #paymentModal .pmt-option .pmt-icon {
            width: 32px;
            height: 32px;
            font-size: 16px;
        }

        #paymentModal .pmt-option .pmt-label {
            font-size: 9px;
        }

        #paymentModal .pmt-cash-row {
            flex-direction: column;
        }

        #paymentModal .pmt-change-display {
            flex: 1 1 auto;
            width: 100%;
            min-height: 65px;
        }

        #paymentModal .payment-footer {
            flex-direction: column-reverse;
            gap: 8px;
            padding: 12px 14px;
        }

        #paymentModal .payment-footer .modal-btn {
            width: 100%;
        }
    }

    @media (max-width: 400px) {
        #paymentModal .pmt-options {
            grid-template-columns: repeat(2, minmax(0, 1fr));
        }
    }

    #reviewModal .modal-dialog {
        width: calc(100% - 2rem);
        max-width: 1000px;
    }

    #reviewModal .review-content {
        max-height: calc(100vh - 2rem);
        border: 1px solid rgba(120, 75, 35, .14);
        border-radius: 28px;
        overflow: hidden;
        background: #fffdf9;
        box-shadow: 0 28px 80px rgba(42, 27, 16, .28);
        font-family: 'Poppins', sans-serif;
    }

    #reviewModal .review-header {
        align-items: center;
        justify-content: space-between;
        gap: 16px;
        padding: 22px 28px 18px;
        border: 0;
        border-bottom: 1px solid #eee5da;
        background:
            radial-gradient(circle at 94% 0, rgba(201, 164, 119, .18) 0 58px, transparent 59px),
            linear-gradient(115deg, #f8eddd, #fffaf2 62%, #fffdf9);
    }

    #reviewModal .review-heading {
        min-width: 0;
    }

    #reviewModal .review-kicker {
        display: block;
        margin: 0 0 5px 50px;
        color: #a16d3e;
        font-size: 9px;
        font-weight: 800;
        letter-spacing: 1.65px;
    }

    #reviewModal .review-header .modal-title {
        display: flex;
        align-items: center;
        gap: 10px;
        margin: 0;
        color: #3a271d;
        font-family: 'Poppins', sans-serif;
        font-size: 21px;
        font-weight: 700;
        letter-spacing: -.35px;
    }

    #reviewModal .review-header .modal-title i {
        display: inline-flex;
        align-items: center;
        justify-content: center;
        width: 40px;
        height: 40px;
        border: 1px solid #ead8c1;
        border-radius: 14px;
        background: linear-gradient(145deg, #fffaf0, #ead6b9);
        box-shadow: inset 0 1px rgba(255,255,255,.9), 0 5px 12px rgba(90,55,25,.08);
        color: #8d592f;
        font-size: 18px;
    }

    #reviewModal .review-subtitle {
        margin: 4px 0 0 50px;
        color: #806c58;
        font-size: 12px;
    }

    #reviewModal .review-header .btn-close {
        flex: 0 0 auto;
        width: 38px;
        height: 38px;
        margin: 0;
        border: 1px solid #e8d8c3;
        border-radius: 13px;
        background-color: rgba(255, 253, 249, .85);
        background-size: 11px;
        opacity: .8;
    }

    #reviewModal .review-body {
        padding: 22px 26px 24px;
        background:
            radial-gradient(circle at 0 0, rgba(233, 213, 184, .14), transparent 210px),
            #fffdf9;
        overflow-y: auto;
        overscroll-behavior: contain;
    }

    #reviewModal .review-layout {
        display: grid;
        grid-template-columns: minmax(0, 1.35fr) minmax(280px, .85fr);
        align-items: start;
        gap: 20px;
    }

    #reviewModal .review-items-panel,
    #reviewModal .review-details {
        min-width: 0;
    }

    #reviewModal .review-panel-heading {
        margin: 0 0 12px;
        padding: 0 2px 10px;
        border-bottom: 1px solid #eee2d1;
    }

    #reviewModal .review-panel-kicker {
        display: block;
        margin-bottom: 4px;
        color: #a16d3e;
        font-size: 9px;
        font-weight: 800;
        letter-spacing: 1.5px;
    }

    #reviewModal .review-panel-heading h3 {
        display: flex;
        align-items: center;
        gap: 8px;
        margin: 0;
        color: #493627;
        font-family: 'Poppins', sans-serif;
        font-size: 16px;
        font-weight: 700;
    }

    #reviewModal .review-panel-heading h3 i {
        color: #9a6b41;
        font-size: 17px;
    }

    #reviewModal .review-items-list {
        display: grid;
        gap: 12px;
    }

    #reviewModal .review-details {
        display: grid;
        gap: 12px;
    }

    #reviewModal .review-card {
        margin: 0;
        border: 1px solid #eee2d1;
        border-radius: 18px;
        background: linear-gradient(115deg, #fffaf1, #fffdf9 72%);
        box-shadow: 0 5px 15px rgba(90, 55, 25, .045);
    }

    #reviewModal .review-card-body {
        align-items: center;
        gap: 16px;
        padding: 16px;
    }

    #reviewModal .review-card-img {
        width: 82px;
        height: 82px;
        border: 1px solid #eadfce;
        border-radius: 14px;
        background: radial-gradient(circle at 35% 25%, #fff8ed, #ead7bf);
    }

    #reviewModal .review-card-img svg {
        width: 34px;
        height: 34px;
    }

    #reviewModal .review-card-name {
        margin-bottom: 8px;
        color: #3a271d;
        font-family: 'Poppins', sans-serif;
        font-size: 18px;
        line-height: 1.35;
    }

    #reviewModal .review-card-grid {
        gap: 4px 12px;
        font-size: 13px;
    }

    #reviewModal .review-card-grid .rc-label {
        color: #806c58;
    }

    #reviewModal .review-card-footer {
        gap: 10px;
        padding: 11px 16px;
        border-color: #eee5da;
        background: linear-gradient(180deg, #fffdf9, #f8f0e5);
        font-size: 13px;
    }

    #reviewModal .review-card-footer .rc-subtotal {
        color: #8e592f;
        font-size: 16px;
    }

    #reviewModal .rc-btn {
        width: 34px;
        height: 34px;
        border-radius: 10px;
        background: #fffefa;
    }

    #reviewModal .review-summary-card,
    #reviewModal .review-section-card {
        border: 1px solid #eadfce;
        border-radius: 18px;
        background: rgba(255, 254, 250, .94);
        box-shadow: 0 4px 13px rgba(90, 55, 25, .035);
        margin: 0;
    }

    #reviewModal .review-summary-card .card-body,
    #reviewModal .review-section-card .card-body {
        padding: 17px 18px;
    }

    #reviewModal .rsc-header {
        margin-bottom: 12px;
        padding-bottom: 10px;
        border-color: #eee2d1;
        color: #493627;
        font-family: 'Poppins', sans-serif;
        font-size: 15px;
        letter-spacing: .1px;
    }

    #reviewModal .rsc-row {
        padding: 6px 0;
        color: #705b48;
        font-size: 14px;
    }

    #reviewModal .rsc-grand-total {
        margin-top: 10px;
        padding-top: 13px;
        border-color: #e7d9c6;
        color: #3a271d;
        font-size: 17px;
    }

    #reviewModal .rsc-grand-total span:last-child {
        color: #8e592f;
        font-size: 22px;
    }

    #reviewModal .review-select,
    #reviewModal .review-input {
        min-height: 46px;
        border-color: #e8d8c3;
        border-radius: 11px;
        background-color: #fffefa;
        color: #493627;
        font-family: 'Poppins', sans-serif;
        font-size: 14px;
    }

    #reviewModal .review-select:focus,
    #reviewModal .review-input:focus {
        border-color: #b97a45;
        box-shadow: 0 0 0 3px rgba(185, 122, 69, .12);
    }

    #reviewModal .review-apply-btn {
        min-width: 96px;
        border-radius: 11px;
        background: linear-gradient(115deg, #e5c59b, #d2a779);
        color: #493627;
        font-family: 'Poppins', sans-serif;
        font-size: 14px;
        font-weight: 700;
    }

    #reviewModal .discount-hint {
        color: #806c58;
        font-size: 12px;
    }

    #reviewModal .cust-type-row {
        flex-wrap: wrap;
        gap: 10px 20px;
    }

    #reviewModal .cust-radio {
        min-height: 38px;
        color: #493627;
        font-size: 14px;
    }

    #reviewModal .cust-radio input[type="radio"] {
        width: 18px;
        height: 18px;
        accent-color: #9a6b41;
    }

    #reviewModal .review-footer {
        display: flex;
        gap: 12px;
        padding: 15px 28px;
        border-top: 1px solid #eee5da;
        background: linear-gradient(180deg, #fffdf9, #f8f0e5);
    }

    #reviewModal .review-footer .modal-btn {
        min-height: 48px;
        padding: 11px 18px;
        border-radius: 12px;
        font-family: 'Poppins', sans-serif;
        font-size: 14px;
    }

    #reviewModal .review-footer .modal-btn-primary {
        background: linear-gradient(115deg, #e5c59b, #d2a779 48%, #bd8f60);
        color: #493627;
        box-shadow: 0 7px 16px rgba(120, 75, 35, .16);
    }

    #reviewModal .review-footer .modal-btn-primary:hover {
        background: linear-gradient(115deg, #edd4af, #dfb98e 48%, #c99b6d);
    }

    #reviewModal .review-footer .modal-btn-cancel {
        border-color: #e6d8c6;
        background: #fffefa;
        color: #6b513c;
    }

    @supports (height: 100dvh) {
        #reviewModal .review-content {
            max-height: calc(100dvh - 2rem);
        }
    }

    @media (max-width: 800px) {
        #reviewModal .review-layout {
            grid-template-columns: minmax(0, 1fr);
        }

        #reviewModal .review-details {
            grid-template-columns: repeat(2, minmax(0, 1fr));
        }

        #reviewModal .review-summary-card {
            grid-row: span 2;
        }
    }

    @media (max-width: 576px) {
        #reviewModal .modal-dialog {
            width: calc(100% - 1rem);
            margin: .5rem auto;
        }

        #reviewModal .review-content {
            max-height: calc(100vh - 1rem);
            border-radius: 22px;
        }

        #reviewModal .review-header {
            padding: 16px;
        }

        #reviewModal .review-header .modal-title {
            gap: 8px;
            font-size: 19px;
        }

        #reviewModal .review-header .modal-title i {
            width: 34px;
            height: 34px;
            font-size: 16px;
        }

        #reviewModal .review-subtitle {
            margin-left: 42px;
            font-size: 11px;
        }

        #reviewModal .review-body {
            padding: 14px 14px 16px;
        }

        #reviewModal .review-details {
            grid-template-columns: minmax(0, 1fr);
        }

        #reviewModal .review-summary-card {
            grid-row: auto;
        }

        #reviewModal .review-panel-heading h3 {
            font-size: 15px;
        }

        #reviewModal .review-card-body {
            gap: 11px;
            padding: 12px;
        }

        #reviewModal .review-card-img {
            width: 64px;
            height: 64px;
        }

        #reviewModal .review-card-name {
            font-size: 16px;
        }

        #reviewModal .review-card-grid {
            grid-template-columns: minmax(0, auto) minmax(0, 1fr);
            gap: 3px 8px;
            font-size: 12px;
        }

        #reviewModal .review-card-grid .rc-value {
            overflow-wrap: anywhere;
        }

        #reviewModal .review-card-footer {
            justify-content: flex-start;
            padding: 10px 12px;
            font-size: 12px;
        }

        #reviewModal .review-card-footer .rc-actions {
            margin-left: auto;
        }

        #reviewModal .review-summary-card .card-body,
        #reviewModal .review-section-card .card-body {
            padding: 15px;
        }

        #reviewModal .promo-row {
            flex-wrap: wrap;
        }

        #reviewModal .review-apply-btn {
            min-width: 78px;
        }

        #reviewModal .review-footer {
            flex-direction: column-reverse;
            gap: 8px;
            padding: 12px 14px;
        }

        #reviewModal .review-footer .modal-btn {
            width: 100%;
        }
    }

    body.pos-page {
        min-width: 0;
        min-height: 100vh;
        height: auto;
        overflow-x: hidden;
        overflow-y: auto;
        background: var(--app-bg) !important;
        color: var(--app-text);
    }

    body.pos-page .app-shell {
        min-height: 100vh;
        background: var(--app-bg);
    }

    body.pos-page .app-shell-main {
        height: 100vh;
        min-height: 0;
        margin-left: 0 !important;
        overflow: hidden;
    }

    body.pos-page .app-sidebar-toggle {
        display: none;
    }

    body.pos-page .app-content.dashboard-content.pos-content {
        display: flex;
        flex: 1 1 auto;
        flex-direction: column;
        min-width: 0;
        min-height: 0;
        height: auto;
        overflow: hidden;
        padding: 14px;
        background:
            radial-gradient(circle at 0% 0%, rgba(255, 255, 255, 0.78), transparent 34%),
            radial-gradient(circle at 100% 100%, rgba(201, 123, 80, 0.08), transparent 32%),
            var(--app-bg);
    }

    body.pos-page .pos-wrapper {
        display: flex;
        flex: 1 1 auto;
        align-items: stretch;
        gap: 14px;
        width: 100%;
        height: 100%;
        min-width: 0;
        min-height: 420px;
        max-height: 100%;
        overflow: hidden;
        border-radius: 22px;
    }

    body.pos-page .pos-sidebar {
        flex: 0 0 clamp(190px, 18vw, 250px);
        width: auto;
        min-width: 0;
        max-width: 250px;
        overflow-x: hidden;
        overflow-y: auto;
        border: 1px solid var(--app-border);
        border-radius: 20px;
        background: var(--app-surface);
        box-shadow: 0 12px 30px rgba(69, 42, 24, 0.07);
        color: var(--app-text);
        -webkit-backdrop-filter: none;
        backdrop-filter: none;
    }

    body.pos-page .pos-sidebar::before {
        opacity: 0.12;
        animation: none;
    }

    body.pos-page .pos-sidebar::after {
        display: none;
    }

    body.pos-page .pos-sidebar-content {
        min-width: 0;
        min-height: 0;
    }

    body.pos-page .pos-sidebar-tabs {
        padding: 14px 14px 8px;
    }

    body.pos-page .pos-search-wrap {
        padding: 8px 14px 12px;
    }

    body.pos-page .pos-categories {
        min-width: 0;
        padding: 4px 12px 14px;
    }

    body.pos-page .pos-sidebar-footer {
        border-top-color: var(--app-border);
    }

    body.pos-page .pos-menu {
        flex: 1 1 0;
        width: auto;
        min-width: 0;
        max-width: none;
        overflow: hidden;
        border: 1px solid var(--app-border);
        border-radius: 22px;
        background: var(--app-surface);
        box-shadow: 0 12px 30px rgba(69, 42, 24, 0.07);
    }

    body.pos-page .pos-menu-header {
        flex: 0 0 auto;
        min-height: 66px;
        padding: 14px 20px;
        border-bottom-color: var(--app-border);
        background: var(--app-surface);
        color: var(--app-text);
    }

    body.pos-page .pos-menu-header h2 {
        color: var(--app-text);
    }

    body.pos-page .pos-menu-header .count,
    body.pos-page .pos-clock {
        border-color: var(--app-border);
        background: var(--app-surface-soft);
        color: var(--app-text-soft);
    }

    body.pos-page .pos-cart {
        flex: 0 0 clamp(340px, 35vw, 460px);
        width: auto;
        min-width: 0;
        max-width: 460px;
        min-height: 0;
        overflow: hidden;
        border: 1px solid var(--app-border);
        border-radius: 22px;
        background: var(--app-surface);
        box-shadow: 0 12px 30px rgba(69, 42, 24, 0.07);
        color: var(--app-text);
    }

    body.pos-page .pos-cart-header {
        border-bottom-color: var(--app-border);
        background: var(--app-surface);
        color: var(--app-text);
    }

    body.pos-page .pos-cart-header h3 {
        color: var(--app-text);
    }

    body.pos-page .pos-cart-items {
        min-height: 0;
        background: var(--app-surface);
    }

    body.pos-page .pos-cart .cart-item {
        border-color: var(--app-border);
        background: var(--app-surface-soft);
        box-shadow: 0 8px 20px rgba(69, 42, 24, 0.05);
    }

    body.pos-page .pos-cart .cart-item-info .item-name,
    body.pos-page .pos-cart .cart-item-total {
        color: var(--app-text);
    }

    body.pos-page .pos-cart .cart-item-info .item-price,
    body.pos-page .pos-cart .cart-item .item-details {
        color: var(--app-muted);
    }

    body.pos-page .pos-cart .cart-item-qty,
    body.pos-page .pos-cart .cart-item .remove-btn,
    body.pos-page .pos-cart .action-btn {
        border-color: var(--app-border);
        background: var(--app-surface);
        color: var(--app-text-soft);
    }

    body.pos-page .pos-cart-summary {
        border-top-color: var(--app-border);
        background: var(--app-surface);
        color: var(--app-text);
    }

    body.pos-page .pos-cart-summary .summary-row {
        color: var(--app-text-soft);
    }

    body.pos-page .pos-cart-summary .summary-row.total {
        border-top-color: var(--app-border);
        color: var(--app-text);
    }

    body.pos-page .pos-cart .pos-checkout-btn {
        border: 0;
        border-radius: 14px;
        background: linear-gradient(135deg, var(--app-accent), var(--app-accent-strong));
        box-shadow: 0 10px 24px rgba(69, 42, 24, 0.16);
        color: #fffaf4;
    }

    body.pos-page .pos-cart .pos-checkout-btn:hover:not(:disabled) {
        filter: brightness(1.06);
    }

    body.pos-page .pos-cart .pos-checkout-btn:disabled {
        opacity: 0.55;
    }

    body.pos-page .pos-cart .cart-empty {
        color: var(--app-muted);
    }

    body.pos-page .app-footer {
        flex: 0 0 auto;
        padding: 8px 18px 10px;
        border-top-color: var(--app-border);
    }

    body.pos-page.dark-mode {
        --pos-ink: #f3e7d8;
        --pos-muted: #c9b6a5;
        --pos-menu-bg: #211a15;
        --pos-cart-bg: #211a15;
        --pos-line: rgba(231, 205, 177, 0.14);
        --pos-peach: #e39b6d;
        --pos-peach-soft: rgba(201, 123, 80, 0.18);
        --pos-sage-soft: rgba(125, 161, 132, 0.18);
        background: var(--app-bg) !important;
        color: var(--app-text);
    }

    body.pos-page.dark-mode .app-content.dashboard-content.pos-content {
        background:
            radial-gradient(circle at 0% 0%, rgba(255, 255, 255, 0.025), transparent 34%),
            radial-gradient(circle at 100% 100%, rgba(201, 123, 80, 0.055), transparent 32%),
            var(--app-bg);
    }

    body.pos-page.dark-mode .pos-sidebar,
    body.pos-page.dark-mode .pos-menu,
    body.pos-page.dark-mode .pos-menu-header,
    body.pos-page.dark-mode .pos-cart,
    body.pos-page.dark-mode .pos-cart-header,
    body.pos-page.dark-mode .pos-cart-items,
    body.pos-page.dark-mode .pos-cart-summary {
        border-color: var(--app-border);
        background: var(--app-surface);
        color: var(--app-text);
        box-shadow: 0 12px 30px rgba(0, 0, 0, 0.2);
    }

    body.pos-page.dark-mode .pos-sidebar::before {
        opacity: 0.06;
    }

    body.pos-page.dark-mode .pos-sidebar .pos-categories-label,
    body.pos-page.dark-mode .pos-sidebar .pos-cashier-info .label,
    body.pos-page.dark-mode .pos-sidebar .pos-sidebar-status p,
    body.pos-page.dark-mode .pos-sidebar .pos-sidebar-status-heading span {
        color: var(--app-muted);
    }

    body.pos-page.dark-mode .pos-sidebar .pos-cashier,
    body.pos-page.dark-mode .pos-sidebar .pos-sidebar-status {
        border-color: var(--app-border);
        background: var(--app-surface-soft);
        color: var(--app-text);
    }

    body.pos-page.dark-mode .pos-sidebar .pos-cashier-info .name,
    body.pos-page.dark-mode .pos-sidebar .pos-sidebar-status-heading strong {
        color: var(--app-text);
    }

    body.pos-page.dark-mode .pos-sidebar .pos-brand h1 {
        color: var(--app-text);
    }

    body.pos-page.dark-mode .pos-sidebar .pos-brand p {
        color: var(--app-muted);
    }

    body.pos-page.dark-mode .pos-sidebar .pos-search-wrap .input-group,
    body.pos-page.dark-mode .pos-sidebar .pos-search-wrap .input-group-text,
    body.pos-page.dark-mode .pos-sidebar .pos-search-wrap .form-control {
        border-color: var(--app-border);
        background: var(--app-surface-soft);
        color: var(--app-text);
    }

    body.pos-page.dark-mode .pos-sidebar .pos-search-wrap .form-control::placeholder {
        color: var(--app-muted);
    }

    body.pos-page.dark-mode .pos-sidebar .s-tab,
    body.pos-page.dark-mode .pos-sidebar .cat-btn {
        border-color: transparent;
        background: transparent;
        color: var(--app-text-soft);
    }

    body.pos-page.dark-mode .pos-sidebar .s-tab:hover,
    body.pos-page.dark-mode .pos-sidebar .cat-btn:hover {
        background: var(--app-surface-soft);
        color: var(--app-text);
    }

    body.pos-page.dark-mode .pos-sidebar .s-tab.active,
    body.pos-page.dark-mode .pos-sidebar .cat-btn.active {
        border-color: var(--app-border);
        background: linear-gradient(135deg, rgba(185, 113, 63, 0.22), rgba(185, 113, 63, 0.08));
        color: var(--app-accent-strong);
        box-shadow: inset 0 0 0 1px rgba(239, 177, 132, 0.1);
    }

    body.pos-page.dark-mode .pos-sidebar .cat-btn .cat-count {
        background: rgba(255, 255, 255, 0.08);
        color: var(--app-text-soft);
    }

    body.pos-page.dark-mode .pos-sidebar .cat-btn.active .cat-count {
        background: rgba(213, 139, 88, 0.2);
        color: var(--app-accent-strong);
    }

    body.pos-page.dark-mode .pos-menu-header h2,
    body.pos-page.dark-mode .pos-cart-header h3,
    body.pos-page.dark-mode .pos-cart .cart-item-info .item-name,
    body.pos-page.dark-mode .pos-cart .cart-item-total,
    body.pos-page.dark-mode .pos-cart-summary .summary-row.total {
        color: var(--app-text);
    }

    body.pos-page.dark-mode .pos-menu-header .count,
    body.pos-page.dark-mode .pos-clock,
    body.pos-page.dark-mode .pos-cart .cart-item-info .item-price,
    body.pos-page.dark-mode .pos-cart .cart-item .item-details,
    body.pos-page.dark-mode .pos-cart-summary .summary-row {
        color: var(--app-muted);
    }

    body.pos-page.dark-mode .pos-menu-header .count,
    body.pos-page.dark-mode .pos-clock {
        border-color: var(--app-border);
        background: var(--app-surface-soft);
    }

    body.pos-page.dark-mode .pos-cart .cart-item {
        border-color: var(--app-border);
        background: var(--app-surface-soft);
        box-shadow: none;
    }

    body.pos-page.dark-mode .pos-cart .cart-item-qty,
    body.pos-page.dark-mode .pos-cart .cart-item .remove-btn,
    body.pos-page.dark-mode .pos-cart .action-btn {
        border-color: var(--app-border);
        background: #30251d;
        color: var(--app-text-soft);
    }

    body.pos-page.dark-mode .pos-cart .cart-item-qty .qty-btn {
        color: var(--app-accent-strong);
    }

    body.pos-page.dark-mode .pos-cart-summary {
        border-top-color: var(--app-border);
    }

    body.pos-page.dark-mode .pos-cart-summary .summary-row.total {
        border-top-color: var(--app-border);
    }

    body.pos-page.dark-mode .pos-cart .pos-checkout-btn {
        background: linear-gradient(135deg, #d58b58, #a95f35);
        color: #fff8f1;
    }

    body.pos-page.dark-mode .modal-content {
        border-color: var(--app-border) !important;
        background-color: var(--app-surface) !important;
        color: var(--app-text) !important;
    }

    body.pos-page.dark-mode .modal-header,
    body.pos-page.dark-mode .modal-footer,
    body.pos-page.dark-mode .modal-footer-bar,
    body.pos-page.dark-mode .customize-header,
    body.pos-page.dark-mode .customize-body,
    body.pos-page.dark-mode .customize-content,
    body.pos-page.dark-mode #paymentModal .modal-body,
    body.pos-page.dark-mode #reviewModal .modal-body,
    body.pos-page.dark-mode #viewModal .modal-body {
        border-color: var(--app-border) !important;
        background: var(--app-surface) !important;
        color: var(--app-text);
    }

    body.pos-page.dark-mode .modal-title,
    body.pos-page.dark-mode .customize-header .modal-title,
    body.pos-page.dark-mode .customize-heading h2,
    body.pos-page.dark-mode .customize-subtitle,
    body.pos-page.dark-mode .modal-product-summary h3,
    body.pos-page.dark-mode .modal-option .opt-label,
    body.pos-page.dark-mode .view-label,
    body.pos-page.dark-mode .view-value,
    body.pos-page.dark-mode #paymentModal label,
    body.pos-page.dark-mode #reviewModal label,
    body.pos-page.dark-mode #reviewModal h3,
    body.pos-page.dark-mode #reviewModal h4 {
        color: var(--app-text) !important;
    }

    body.pos-page.dark-mode .modal-body p,
    body.pos-page.dark-mode .customize-kicker,
    body.pos-page.dark-mode .summary-info .base-price,
    body.pos-page.dark-mode .opt-label,
    body.pos-page.dark-mode .s-label,
    body.pos-page.dark-mode .view-row,
    body.pos-page.dark-mode .review-card-grid,
    body.pos-page.dark-mode .review-card-footer {
        color: var(--app-muted);
    }

    body.pos-page.dark-mode .modal-option,
    body.pos-page.dark-mode .addon-card,
    body.pos-page.dark-mode .order-summary-card,
    body.pos-page.dark-mode .review-card,
    body.pos-page.dark-mode .review-summary-card,
    body.pos-page.dark-mode .review-section-card,
    body.pos-page.dark-mode .pmt-option,
    body.pos-page.dark-mode .pmt-cash-section,
    body.pos-page.dark-mode .pmt-change-display,
    body.pos-page.dark-mode .order-summary-card,
    body.pos-page.dark-mode #reviewModal .card {
        border-color: var(--app-border) !important;
        background: var(--app-surface-soft) !important;
        color: var(--app-text);
    }

    body.pos-page.dark-mode .seg-group label,
    body.pos-page.dark-mode .addon-name,
    body.pos-page.dark-mode .addon-quantity-control,
    body.pos-page.dark-mode .os-row,
    body.pos-page.dark-mode .review-card-name,
    body.pos-page.dark-mode .rsc-header,
    body.pos-page.dark-mode .rsc-row,
    body.pos-page.dark-mode .cust-radio {
        color: var(--app-text-soft);
    }

    body.pos-page.dark-mode .seg-group label,
    body.pos-page.dark-mode .addon-card .addon-quantity-control,
    body.pos-page.dark-mode .notes-area,
    body.pos-page.dark-mode .review-input,
    body.pos-page.dark-mode .review-select,
    body.pos-page.dark-mode .pmt-cash-input,
    body.pos-page.dark-mode #customerSearchInput {
        border-color: var(--app-border) !important;
        background: #30251d !important;
        color: var(--app-text) !important;
    }

    body.pos-page.dark-mode .notes-area::placeholder,
    body.pos-page.dark-mode .review-input::placeholder,
    body.pos-page.dark-mode .pmt-cash-input::placeholder {
        color: var(--app-muted);
    }

    body.pos-page.dark-mode .modal-btn-cancel,
    body.pos-page.dark-mode .review-footer .modal-btn-cancel,
    body.pos-page.dark-mode .payment-footer .modal-btn-cancel {
        border-color: var(--app-border) !important;
        background: #30251d !important;
        color: var(--app-text) !important;
    }

    body.pos-page.dark-mode .modal-btn-primary,
    body.pos-page.dark-mode .review-footer .modal-btn-primary,
    body.pos-page.dark-mode .payment-footer .modal-btn-primary {
        border-color: transparent !important;
        background: linear-gradient(135deg, #d58b58, #a95f35) !important;
        color: #fff8f1 !important;
    }

    body.pos-page.dark-mode .btn-close {
        filter: invert(1) grayscale(1);
    }

    body.pos-page.dark-mode .success-title,
    body.pos-page.dark-mode #successModal .s-value,
    body.pos-page.dark-mode #successModal .s-label {
        color: var(--app-text);
    }

    body.pos-page.dark-mode .success-divider,
    body.pos-page.dark-mode #successModal .s-detail {
        border-color: var(--app-border);
    }

    body.pos-page.dark-mode #mayaQrModal .maya-qr-body,
    body.pos-page.dark-mode #mayaQrModal .maya-qr-status,
    body.pos-page.dark-mode #mayaQrModal .maya-qr-link {
        color: var(--app-text-soft);
    }

    body.pos-page.dark-mode .receipt-preview-wrap {
        border-color: var(--app-border);
        background: var(--app-surface-soft);
    }

    body.pos-page.dark-mode .receipt-preview-heading {
        color: var(--app-text);
    }

    @media (min-width: 1201px) and (max-width: 1380px) {
        body.pos-page .pos-sidebar {
            flex-basis: 190px;
        }

        body.pos-page .pos-cart {
            flex-basis: clamp(320px, 32vw, 410px);
        }
    }

    @media (max-width: 1200px) {
        body.pos-page .app-shell-main {
            height: auto;
            min-height: 100vh;
            overflow: visible;
        }

        body.pos-page .app-content.dashboard-content.pos-content {
            flex: 1 1 auto;
            height: auto;
            min-height: 0;
            overflow: visible;
            padding: 16px;
        }

        body.pos-page .pos-wrapper {
            display: flex;
            flex-direction: column;
            height: auto;
            min-height: 0;
            max-height: none;
            overflow: visible;
        }

        body.pos-page .pos-sidebar {
            flex: 0 0 auto;
            width: 100%;
            max-width: none;
            max-height: 330px;
            overflow: auto;
        }

        body.pos-page .pos-menu {
            flex: 0 0 auto;
            width: 100%;
            min-height: clamp(520px, 72vh, 760px);
            max-height: none;
            overflow: hidden;
        }

        body.pos-page .pos-cart {
            flex: 0 0 auto;
            width: 100%;
            max-width: none;
            height: min(62vh, 620px);
            min-height: 360px;
        }

        body.pos-page .pos-cart-items {
            flex: 1 1 auto;
            overflow-y: auto;
        }
    }

    @media (max-width: 640px) {
        body.pos-page .app-content.dashboard-content.pos-content {
            padding: 12px;
        }

        body.pos-page .pos-wrapper {
            gap: 12px;
        }

        body.pos-page .pos-sidebar {
            max-height: 300px;
            border-radius: 18px;
        }

        body.pos-page .pos-menu,
        body.pos-page .pos-cart {
            border-radius: 18px;
        }

        body.pos-page .pos-menu {
            min-height: max(500px, 70vh);
        }
    }

    @media (prefers-reduced-motion: reduce) {
        body.pos-page .pos-sidebar::before {
            animation: none;
        }
    }

    @media (min-width: 1201px) {
        body.pos-page .app-shell {
            height: 100vh;
            height: 100dvh;
            min-height: 0;
            overflow: hidden;
        }

        body.pos-page .app-shell-main {
            height: 100%;
            min-height: 0;
            overflow: hidden;
        }

        body.pos-page .app-topbar {
            flex: 0 0 var(--app-topbar-height);
        }

        body.pos-page .app-content.dashboard-content.pos-content {
            flex: 1 1 0;
            height: 0;
            min-height: 0;
            overflow: hidden;
        }

        body.pos-page .pos-wrapper {
            flex: 1 1 0;
            height: auto;
            min-height: 0;
            max-height: none;
        }

        body.pos-page .pos-sidebar,
        body.pos-page .pos-menu,
        body.pos-page .pos-cart {
            min-height: 0;
        }

        body.pos-page .pos-menu {
            display: flex;
            flex-direction: column;
        }

        body.pos-page #pos-pour-root {
            display: flex;
            flex: 1 1 0;
            min-height: 0;
            margin: 0;
            padding: clamp(8px, 1.2vh, 14px);
            overflow: hidden;
        }

        body.pos-page #pos-pour-root > .w-full {
            display: flex;
            flex: 1 1 0;
            flex-direction: column;
            gap: clamp(8px, 1.2vh, 14px);
            min-height: 0;
        }

        body.pos-page #pos-pour-root > .w-full > .relative.grid {
            flex: 1 1 0;
            grid-template-rows: minmax(0, 1fr);
            gap: clamp(10px, 2vh, 32px);
            min-height: 0;
            padding: clamp(12px, 4vh, 40px);
            overflow: hidden;
        }

        body.pos-page #pos-pour-root [role="radiogroup"] {
            height: 100%;
            min-height: 0;
            max-height: min(430px, 100%);
            overflow-y: auto;
            overscroll-behavior: contain;
        }

        body.pos-page #pos-pour-root > .w-full > .relative.grid > .relative {
            width: auto;
            height: 100%;
            max-width: 100%;
            max-height: 100%;
            aspect-ratio: 9 / 10;
            justify-self: center;
        }

        body.pos-page #pos-pour-root .pos-pour-actions {
            flex: 0 0 auto;
            margin: 0;
        }

        body.pos-page .pos-cart-items {
            flex: 1 1 0;
            min-height: 0;
            overflow-y: auto;
            overscroll-behavior: contain;
        }

        body.pos-page .pos-cart-summary {
            flex: 0 0 auto;
        }
    }

    body.pos-page .pos-sidebar .pos-sidebar-status {
        padding: clamp(7px, 0.7vw, 10px) clamp(9px, 0.8vw, 12px);
        border-radius: 12px;
    }

    body.pos-page .pos-sidebar .pos-sidebar-status-heading {
        gap: 6px;
        font-size: clamp(11px, 0.85vw, 13px);
        font-weight: 600;
        line-height: 1.25;
    }

    body.pos-page .pos-sidebar .pos-sidebar-status-heading strong {
        font-size: clamp(10px, 0.8vw, 12px);
        font-weight: 600;
        line-height: 1.25;
        white-space: nowrap;
    }

    body.pos-page .pos-sidebar .pos-sidebar-status-track {
        height: 4px;
        margin-top: 6px;
    }

    body.pos-page .pos-sidebar .pos-sidebar-status p {
        margin-top: 5px;
        font-size: clamp(9px, 0.72vw, 11px);
        line-height: 1.35;
    }

    body.pos-page.dark-mode .pos-sidebar .pos-sidebar-status-track {
        background: rgba(255, 255, 255, 0.1);
    }

    body.pos-page.dark-mode .pos-sidebar .pos-sidebar-status-track span {
        background: linear-gradient(90deg, var(--app-accent), var(--app-accent-strong));
    }

    body.pos-page.dark-mode #app-content .pos-wrapper .pos-sidebar {
        border-color: var(--app-border);
        border-right-color: var(--app-border);
        background: var(--app-surface);
        box-shadow: none;
        color: var(--app-text);
        scrollbar-color: rgba(255, 255, 255, 0.16) transparent;
    }

    body.pos-page.dark-mode #app-content .pos-wrapper .pos-sidebar .pos-brand {
        border-bottom-color: var(--app-border);
        background: transparent;
    }

    body.pos-page.dark-mode #app-content .pos-wrapper .pos-sidebar .pos-brand::before {
        opacity: 0.16;
    }

    body.pos-page.dark-mode #app-content .pos-wrapper .pos-sidebar .pos-sidebar-footer {
        border-top-color: var(--app-border);
        background: transparent;
    }

    body.pos-page.dark-mode #app-content .pos-wrapper .pos-sidebar .pos-brand h1,
    body.pos-page.dark-mode #app-content .pos-wrapper .pos-sidebar .pos-cashier-info .name {
        color: var(--app-text);
    }

    body.pos-page.dark-mode #app-content .pos-wrapper .pos-sidebar .pos-brand p,
    body.pos-page.dark-mode #app-content .pos-wrapper .pos-sidebar .pos-categories-label,
    body.pos-page.dark-mode #app-content .pos-wrapper .pos-sidebar .pos-cashier-info .label,
    body.pos-page.dark-mode #app-content .pos-wrapper .pos-sidebar .pos-cashier-info .time {
        color: var(--app-muted);
    }

    body.pos-page.dark-mode #app-content .pos-wrapper .pos-sidebar .pos-cashier {
        border-top-color: var(--app-border);
    }

    body.pos-page.dark-mode #app-content .pos-wrapper .pos-sidebar .pos-cashier-avatar {
        border-color: var(--app-border);
        background: var(--app-surface-soft);
        color: var(--app-accent-strong);
    }

    body.pos-page.dark-mode #app-content .pos-wrapper .pos-sidebar .pos-search-wrap .input-group {
        border-color: var(--app-border);
        background: var(--app-surface-soft);
    }

    body.pos-page.dark-mode #app-content .pos-wrapper .pos-sidebar .pos-search-wrap .input-group:focus-within {
        border-color: var(--app-accent);
        box-shadow: 0 0 0 3px rgba(213, 139, 88, 0.16);
    }

    body.pos-page.dark-mode #app-content .pos-wrapper .pos-sidebar .pos-search-wrap .input-group-text,
    body.pos-page.dark-mode #app-content .pos-wrapper .pos-sidebar .pos-search-wrap .form-control {
        color: var(--app-text);
    }

    body.pos-page.dark-mode #app-content .pos-wrapper .pos-sidebar .pos-search-wrap .form-control::placeholder {
        color: var(--app-muted);
    }

    body.pos-page.dark-mode #app-content .pos-wrapper .pos-sidebar .s-tab {
        color: var(--app-text-soft);
    }

    body.pos-page.dark-mode #app-content .pos-wrapper .pos-sidebar .s-tab:hover,
    body.pos-page.dark-mode #app-content .pos-wrapper .pos-sidebar .s-tab.active {
        border-color: var(--app-border);
        background: var(--app-surface-soft);
        color: var(--app-accent-strong);
    }

    body.pos-page.dark-mode #app-content .pos-wrapper .pos-sidebar .s-tab.active::before {
        background: var(--app-accent);
    }

    body.pos-page.dark-mode #app-content .pos-wrapper .pos-sidebar .s-tab.active i {
        color: var(--app-accent-strong);
    }

    body.pos-page.dark-mode #app-content .pos-wrapper .pos-sidebar .cat-btn {
        color: var(--app-text-soft);
    }

    body.pos-page.dark-mode #app-content .pos-wrapper .pos-sidebar .cat-btn > i {
        color: var(--app-muted);
    }

    body.pos-page.dark-mode #app-content .pos-wrapper .pos-sidebar .cat-btn:hover {
        border-color: var(--app-border);
        background: var(--app-surface-soft);
        color: var(--app-text);
    }

    body.pos-page.dark-mode #app-content .pos-wrapper .pos-sidebar .cat-btn:hover > i {
        color: var(--app-accent-strong);
    }

    body.pos-page.dark-mode #app-content .pos-wrapper .pos-sidebar .cat-btn.active {
        border-color: var(--app-border);
        background: linear-gradient(135deg, rgba(213, 139, 88, 0.22), rgba(213, 139, 88, 0.08));
        color: var(--app-accent-strong);
    }

    body.pos-page.dark-mode #app-content .pos-wrapper .pos-sidebar .cat-btn.active > i {
        color: var(--app-accent-strong);
    }

    body.pos-page.dark-mode #app-content .pos-wrapper .pos-sidebar .cat-btn.active::before {
        background: var(--app-accent);
    }

    body.pos-page.dark-mode #app-content .pos-wrapper .pos-sidebar .cat-btn .cat-count {
        border-color: var(--app-border);
        background: rgba(255, 255, 255, 0.08);
        color: var(--app-text-soft);
    }

    body.pos-page.dark-mode #app-content .pos-wrapper .pos-sidebar .cat-btn.active .cat-count {
        background: rgba(213, 139, 88, 0.2);
        color: var(--app-accent-strong);
    }

    body.pos-page.dark-mode #app-content .pos-wrapper .pos-cart {
        border-left-color: var(--app-border);
    }

    body.pos-page.dark-mode #app-content .pos-wrapper .pos-cart-header,
    body.pos-page.dark-mode #app-content .pos-wrapper .pos-cart-summary {
        border-color: var(--app-border);
        background: var(--app-surface);
    }

    body.pos-page.dark-mode #app-content .pos-wrapper .pos-cart-header h3 i,
    body.pos-page.dark-mode #app-content .pos-wrapper .pos-cart .cart-item-info .item-price,
    body.pos-page.dark-mode #app-content .pos-wrapper .pos-cart-summary .summary-row.total .summary-val {
        color: var(--app-accent-strong);
    }

    body.pos-page.dark-mode #app-content .pos-wrapper .pos-cart-header .cart-count {
        border-color: var(--app-border);
        background: var(--app-surface-soft);
        color: var(--app-accent-strong);
    }

    body.pos-page.dark-mode #app-content .pos-wrapper .pos-cart .cart-item-qty .qty-btn:hover,
    body.pos-page.dark-mode #app-content .pos-wrapper .pos-cart .action-btn:hover {
        border-color: var(--app-accent);
        background: var(--app-accent);
        color: #1a0f0a;
    }

    body.pos-page.dark-mode #app-content .pos-wrapper .pos-cart .cart-empty i {
        border-color: var(--app-border);
        background: var(--app-surface-soft);
        color: var(--app-accent-strong);
    }

    body.pos-page.dark-mode #app-content .pos-wrapper .pos-checkout-btn {
        border-color: transparent;
        background: linear-gradient(135deg, var(--app-accent), var(--app-accent-strong));
        box-shadow: 0 8px 18px rgba(0, 0, 0, 0.35);
        color: #1a0f0a;
    }

    body.pos-page.dark-mode #app-content .pos-wrapper .pos-checkout-btn:hover:not(:disabled) {
        background: linear-gradient(135deg, var(--app-accent-strong), var(--app-accent));
        box-shadow: 0 11px 22px rgba(0, 0, 0, 0.42);
    }

    body.pos-page.dark-mode #app-content .pos-wrapper .pos-menu-header h2 i,
    body.pos-page.dark-mode #app-content .pos-wrapper .pos-menu-header .count {
        color: var(--app-accent-strong);
    }

    body.pos-page.dark-mode #app-content .pos-wrapper .pos-menu-header .count {
        border-color: var(--app-border);
        background: var(--app-surface-soft);
    }

    body.pos-page.dark-mode #customizeModal .customize-header {
        background: var(--app-surface-soft);
    }

    body.pos-page.dark-mode #customizeModal .customize-header .modal-title i,
    body.pos-page.dark-mode #customizeModal .modal-product-summary .summary-info .cat-badge {
        border-color: var(--app-border);
        background: var(--app-surface-soft);
        color: var(--app-accent-strong);
    }

    body.pos-page.dark-mode #customizeModal .customize-kicker,
    body.pos-page.dark-mode #customizeModal .modal-product-summary .summary-info .base-price,
    body.pos-page.dark-mode #customizeModal .os-row.os-total .os-val {
        color: var(--app-accent-strong);
    }

    body.pos-page.dark-mode #customizeModal .seg-group input:checked + label,
    body.pos-page.dark-mode #customizeModal .addon-card.has-quantity {
        border-color: var(--app-accent) !important;
        background: linear-gradient(135deg, rgba(213, 139, 88, 0.24), rgba(213, 139, 88, 0.1)) !important;
        color: var(--app-text) !important;
    }

    body.pos-page.dark-mode #customizeModal .addon-card:hover {
        border-color: var(--app-accent) !important;
        background: var(--app-surface-soft) !important;
    }

    body.pos-page.dark-mode #customizeModal .qty-control button:hover,
    body.pos-page.dark-mode #customizeModal .addon-quantity-control button:hover:not(:disabled) {
        background: var(--app-accent);
        color: #1a0f0a;
    }

    body.pos-page.dark-mode #customizeModal .notes-area:focus {
        border-color: var(--app-accent);
        box-shadow: 0 0 0 3px rgba(213, 139, 88, 0.14);
    }

    body.pos-page.dark-mode #customizeModal .modal-btn-primary {
        background: linear-gradient(135deg, var(--app-accent), var(--app-accent-strong));
        box-shadow: 0 7px 16px rgba(0, 0, 0, 0.3);
        color: #1a0f0a;
    }

    body.pos-page.dark-mode #customizeModal .modal-btn-primary:hover {
        background: linear-gradient(135deg, var(--app-accent-strong), var(--app-accent));
        box-shadow: 0 10px 20px rgba(0, 0, 0, 0.38);
    }

    body.pos-page.dark-mode #pos-pour-root > .w-full > .relative.grid {
        background-color: var(--app-surface-soft);
        background-image: radial-gradient(80% 62% at 50% 42%, #2a211b 0%, #211a15 55%, #171310 100%);
        box-shadow: inset 0 1px 0 rgba(255, 255, 255, 0.05), inset 0 0 0 1px var(--app-border), 0 30px 60px -30px rgba(0, 0, 0, 0.7);
        color: var(--app-text);
    }

    body.pos-page.dark-mode #pos-pour-root > .w-full > .relative.grid > .relative {
        background-color: transparent;
        background-image: radial-gradient(80% 62% at 50% 42%, #33271f 0%, #241c17 58%, #171310 100%);
        box-shadow: inset 0 1px 0 rgba(255, 255, 255, 0.06), inset 0 0 0 1px var(--app-border), 0 30px 60px -30px rgba(0, 0, 0, 0.65);
    }

    body.pos-page.dark-mode #pos-pour-root [role="radiogroup"] button {
        color: var(--app-text-soft);
    }

    body.pos-page.dark-mode #pos-pour-root [role="radiogroup"] button > span.absolute {
        background-color: rgba(213, 139, 88, 0.16);
        background-image: none;
        box-shadow: inset 0 1px 0 rgba(255, 255, 255, 0.06), inset 0 0 0 1px rgba(213, 139, 88, 0.32) !important;
    }

    body.pos-page.dark-mode #pos-pour-root [role="radiogroup"] button .truncate {
        color: var(--app-text-soft);
    }

    body.pos-page.dark-mode #pos-pour-root [role="radiogroup"] button .truncate + .truncate {
        color: var(--app-muted);
    }

    body.pos-page.dark-mode #pos-pour-root [role="radiogroup"] button:hover,
    body.pos-page.dark-mode #pos-pour-root [role="radiogroup"] button[aria-checked="true"] {
        color: var(--app-text);
    }

    body.pos-page.dark-mode #pos-pour-root [role="radiogroup"] button[aria-checked="true"] .truncate {
        color: var(--app-text);
    }

    body.pos-page.dark-mode #pos-pour-root [role="radiogroup"] button[aria-checked="true"] .truncate + .truncate {
        color: var(--app-accent-strong);
    }

    body.pos-page.dark-mode #pos-pour-root > .flex {
        border-color: var(--app-border);
        background: var(--app-surface-soft);
    }

    body.pos-page.dark-mode #pos-pour-root > .flex p {
        color: var(--app-text);
    }

    body.pos-page.dark-mode #pos-pour-root > .flex p + p {
        color: var(--app-muted);
    }

    body.pos-page.dark-mode #pos-pour-root .pos-pour-actions {
        background: var(--app-surface);
        box-shadow: inset 0 0 0 1px var(--app-border);
    }

    body.pos-page.dark-mode #pos-pour-root .pos-pour-actions-name {
        color: var(--app-text);
    }

    body.pos-page.dark-mode #pos-pour-root .pos-pour-actions-price {
        color: var(--app-accent-strong);
    }

    body.pos-page.dark-mode #pos-pour-root .pos-pour-add-btn {
        background: linear-gradient(135deg, var(--app-accent), var(--app-accent-strong));
        box-shadow: 0 8px 18px -10px rgba(0, 0, 0, 0.65);
        color: #1a0f0a;
    }
    </style>

<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.2/dist/js/bootstrap.bundle.min.js"></script>
<script src="https://cdnjs.cloudflare.com/ajax/libs/qrcodejs/1.0.0/qrcode.min.js" integrity="sha384-3zSEDfvllQohrq0PHL1fOXJuC/jSOO34H46t6UQfobFOmxE5BpjjaIJY5F2/bMnU" crossorigin="anonymous"></script>
<script>
let cart = [];
let loadedQrOrder = null;
const availableDiscounts = <?php echo json_encode($posDiscounts, JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT); ?>;
const posCustomers = <?php echo json_encode($posCustomers, JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT); ?>;
let discountState = { type: 'none', promoCode: '' };
let currentCategory = 'all';

function updateClock() {
    const now = new Date();
    const opts = { month: 'short', day: 'numeric', year: 'numeric', hour: 'numeric', minute: '2-digit', hour12: true };
    document.getElementById('posClock').textContent = now.toLocaleDateString('en-US', opts);
}
updateClock();
setInterval(updateClock, 10000);

function filterCategory(categoryId, btn) {
    currentCategory = categoryId;
    document.querySelectorAll('.cat-btn').forEach(b => b.classList.remove('active'));
    btn.classList.add('active');

    const cards = document.querySelectorAll('.product-card');
    let visible = 0;
    cards.forEach(card => {
        const match = categoryId === 'all' || parseInt(card.dataset.category) === parseInt(categoryId);
        card.style.display = match ? '' : 'none';
        if (match) visible++;
    });
    document.getElementById('productCount').textContent = visible + ' item' + (visible !== 1 ? 's' : '');
}

document.getElementById('posSearch').addEventListener('input', function() {
    const q = this.value.toLowerCase().trim();
    const cards = document.querySelectorAll('.product-card');
    let visible = 0;
    cards.forEach(card => {
        const name = card.dataset.name.toLowerCase();
        const catMatch = currentCategory === 'all' || parseInt(card.dataset.category) === parseInt(currentCategory);
        const searchMatch = !q || name.includes(q);
        const show = catMatch && searchMatch;
        card.style.display = show ? '' : 'none';
        if (show) visible++;
    });
    document.getElementById('productCount').textContent = visible + ' item' + (visible !== 1 ? 's' : '');
});

document.addEventListener('click', function(e) {
    const btn = e.target.closest('.opt-btn');
    if (!btn) return;
    const opt = btn.dataset.opt;
    document.querySelectorAll(`.opt-btn[data-opt="${opt}"]`).forEach(b => {
        b.style.borderColor = '#e0d5c9';
        b.style.background = '#fffdfb';
        b.style.color = '#5d4037';
    });
    btn.style.borderColor = '#c8a96e';
    btn.style.background = 'rgba(200,169,110,0.1)';
    btn.style.color = '#2c1810';
});

let modalProductId = null;
let modalProductName = '';
let modalProductPrice = 0;
let modalQtyVal = 1;
let modalEditIndex = null;
let modalIsDrink = false;
const addonNamesById = {
    addon_extra_shot: 'Extra Shot',
    addon_vanilla: 'Vanilla Syrup',
    addon_caramel: 'Caramel Sauce',
    addon_whipped_cream: 'Whipped Cream',
    addon_soy_milk: 'Soy Milk',
    addon_almond_milk: 'Almond Milk'
};

function normalizeAddonSelections(addons) {
    const quantities = new Map();
    (Array.isArray(addons) ? addons : []).forEach(addon => {
        const id = typeof addon === 'string' ? addon : addon && addon.id;
        const quantity = typeof addon === 'string' ? 1 : Math.max(0, Math.min(99, parseInt(addon && addon.qty, 10) || 0));
        if (typeof id === 'string' && quantity > 0) {
            quantities.set(id, Math.min(99, (quantities.get(id) || 0) + quantity));
        }
    });
    return Array.from(quantities, ([id, qty]) => ({ id, qty }));
}

function describeAddonSelections(addons) {
    return normalizeAddonSelections(addons).map(addon => {
        const name = addonNamesById[addon.id] || addon.id;
        return addon.qty > 1 ? `${name} ×${addon.qty}` : name;
    });
}

function countAddonSelections(addons) {
    return normalizeAddonSelections(addons).reduce((total, addon) => total + addon.qty, 0);
}

function openCustomizationModal(id, name, price, editIndex) {
    modalProductId = id;
    modalProductName = name;
    modalProductPrice = price;
    modalQtyVal = 1;
    modalEditIndex = editIndex != null ? editIndex : null;
    modalIsDrink = false;

    document.getElementById('modalProductName').textContent = name;
    document.getElementById('modalProductPrice').textContent = '₱' + price.toFixed(2);
    document.getElementById('modalQty').textContent = '1';
    document.getElementById('modalInstructions').value = '';

    document.querySelectorAll('.size-opt, .temp-opt, .sugar-opt, .ice-opt').forEach(r => r.checked = false);
    document.getElementById('size-small').checked = true;
    document.getElementById('temp-hot').checked = true;
    document.getElementById('sugar-50').checked = true;
    document.getElementById('ice-regular').checked = true;
    document.querySelectorAll('#modalAddons .addon-card').forEach(card => {
        setAddonQuantity(card, 0);
    });

    const card = document.querySelector(`.product-card[data-id="${id}"]`);
    let catName = '';
    if (card) {
        catName = card.dataset.categoryName || '';
        modalIsDrink = card.dataset.isDrink === '1';
        const img = card.querySelector('.img-wrap img');
        const imgWrap = document.getElementById('modalProductImg');
        if (img) {
            imgWrap.innerHTML = '<img src="' + img.src + '" alt="' + name + '" style="width:100%;height:100%;object-fit:cover;">';
        } else {
            imgWrap.innerHTML = '<svg width="36" height="36" viewBox="0 0 24 24" fill="none" stroke="#c8b8a8" stroke-width="1.5"><path d="M18 8h1a4 4 0 0 1 0 8h-1"/><path d="M2 8h16v9a4 4 0 0 1-4 4H6a4 4 0 0 1-4-4V8z"/><line x1="6" y1="1" x2="6" y2="4"/><line x1="10" y1="1" x2="10" y2="4"/><line x1="14" y1="1" x2="14" y2="4"/></svg>';
        }
    }
    document.getElementById('modalCategoryBadge').textContent = catName || 'Product';
    document.getElementById('drinkOptions').hidden = !modalIsDrink;
    document.getElementById('drinkAddonsSection').hidden = !modalIsDrink;
    document.getElementById('osAddonsRow').hidden = !modalIsDrink;
    document.getElementById('customizeModalTitle').innerHTML = modalIsDrink
        ? '<i class="bi bi-cup-hot"></i>Customize your drink'
        : '<i class="bi bi-bag-heart"></i>Customize your order';
    document.querySelector('.customize-kicker').textContent = modalIsDrink ? 'YOUR CUP, YOUR WAY' : 'MADE FRESH FOR YOU';
    document.querySelector('.customize-subtitle').textContent = modalIsDrink ? 'Make it a little more you.' : 'Add a quantity and any special instructions.';

    if (editIndex != null && cart[editIndex]) {
        const item = cart[editIndex];
        populateModalSelections(item);
    }

    const btn = document.getElementById('modalAddBtn');
    if (editIndex != null) {
        btn.innerHTML = '<i class="bi bi-arrow-repeat me-2"></i>Update Cart';
    } else {
        btn.innerHTML = '<i class="bi bi-cart-plus me-2"></i>Add to Cart';
    }

    updateModalTotal();
    const modal = new bootstrap.Modal(document.getElementById('customizeModal'));
    modal.show();
}

function populateModalSelections(item) {
    const sizeRadio = document.querySelector(`.size-opt[value="${item.size || 'small'}"]`);
    if (sizeRadio) sizeRadio.checked = true;

    const tempRadio = document.querySelector(`.temp-opt[value="${item.temp || 'hot'}"]`);
    if (tempRadio) tempRadio.checked = true;

    const sugarRadio = document.querySelector(`.sugar-opt[value="${item.sugar || '50%'}"]`);
    if (sugarRadio) sugarRadio.checked = true;

    const iceRadio = document.querySelector(`.ice-opt[value="${item.ice || 'regular'}"]`);
    if (iceRadio) iceRadio.checked = true;

    const selectedAddons = new Map(normalizeAddonSelections(item.addons).map(addon => [addon.id, addon.qty]));
    document.querySelectorAll('#modalAddons .addon-card').forEach(card => {
        setAddonQuantity(card, selectedAddons.get(card.id) || 0);
    });

    document.getElementById('modalQty').textContent = item.qty || 1;
    modalQtyVal = item.qty || 1;
    document.getElementById('modalInstructions').value = item.instructions || '';
}

function setAddonQuantity(card, quantity) {
    if (!card) return;
    const safeQuantity = Math.max(0, Math.min(99, quantity));
    card.dataset.quantity = safeQuantity;
    card.classList.toggle('has-quantity', safeQuantity > 0);
    card.querySelector('.addon-quantity-value').textContent = safeQuantity;
    card.querySelector('.addon-quantity-control button:first-child').disabled = safeQuantity === 0;
    card.querySelector('.addon-quantity-control button:last-child').disabled = safeQuantity === 99;
}

function changeAddonQuantity(addonId, delta) {
    const card = document.getElementById(addonId);
    if (!card) return;
    setAddonQuantity(card, (parseInt(card.dataset.quantity, 10) || 0) + delta);
    updateModalTotal();
}

function collectModalSelections() {
    const size = document.querySelector('.size-opt:checked');
    const temp = document.querySelector('.temp-opt:checked');
    const sugar = document.querySelector('.sugar-opt:checked');
    const ice = document.querySelector('.ice-opt:checked');
    const addons = [];
    let addonTotal = 0;
    document.querySelectorAll('#modalAddons .addon-card').forEach(card => {
        const quantity = parseInt(card.dataset.quantity, 10) || 0;
        if (quantity > 0) {
            addons.push({ id: card.id, qty: quantity });
            addonTotal += (parseFloat(card.dataset.price) || 0) * quantity;
        }
    });
    const sizePrice = modalIsDrink ? (parseFloat(size ? size.dataset.price : 0) || 0) : 0;
    return {
        size: modalIsDrink ? (size ? size.value : 'small') : null,
        sizePrice: sizePrice,
        temp: modalIsDrink ? (temp ? temp.value : 'hot') : null,
        sugar: modalIsDrink ? (sugar ? sugar.value : '50%') : null,
        ice: modalIsDrink ? (ice ? ice.value : 'regular') : null,
        addons: modalIsDrink ? addons : [],
        addonTotal: modalIsDrink ? addonTotal : 0,
        instructions: document.getElementById('modalInstructions').value
    };
}

function modalQtyChange(delta) {
    modalQtyVal = Math.max(1, modalQtyVal + delta);
    document.getElementById('modalQty').textContent = modalQtyVal;
    updateModalTotal();
}

function updateModalTotal() {
    const sizeEl = modalIsDrink ? document.querySelector('.size-opt:checked') : null;
    const sizePrice = parseFloat(sizeEl ? sizeEl.dataset.price : 0) || 0;
    const baseTotal = modalProductPrice * modalQtyVal;
    const sizeTotal = sizePrice * modalQtyVal;
    let addonTotal = 0;
    if (modalIsDrink) {
        document.querySelectorAll('#modalAddons .addon-card').forEach(card => {
            const quantity = parseInt(card.dataset.quantity, 10) || 0;
            addonTotal += (parseFloat(card.dataset.price) || 0) * quantity;
        });
    }
    addonTotal *= modalQtyVal;
    const grandTotal = baseTotal + sizeTotal + addonTotal;
    document.getElementById('modalTotal').textContent = '₱' + grandTotal.toFixed(2);
    document.getElementById('osSubtotal').textContent = '₱' + (modalProductPrice * modalQtyVal).toFixed(2);
    document.getElementById('osAddons').textContent = '₱' + addonTotal.toFixed(2);
    document.getElementById('osQty').textContent = modalQtyVal;
}

document.getElementById('modalAddBtn').addEventListener('click', function() {
    if (!modalProductId) return;

    const sel = collectModalSelections();
    const unitPrice = modalProductPrice + sel.sizePrice + sel.addonTotal;

    function makeCartItem(qty) {
        const productCard = document.querySelector(`.product-card[data-id="${modalProductId}"]`);
        return {
            id: modalProductId,
            categoryId: productCard ? Number(productCard.dataset.category) : 0,
            name: modalProductName,
            isDrink: modalIsDrink,
            basePrice: modalProductPrice,
            sizePrice: sel.sizePrice,
            addonTotal: sel.addonTotal,
            price: unitPrice,
            qty: qty,
            size: sel.size,
            temp: sel.temp,
            sugar: sel.sugar,
            ice: sel.ice,
            addons: sel.addons,
            instructions: sel.instructions
        };
    }

    if (modalEditIndex != null && cart[modalEditIndex]) {
        cart[modalEditIndex] = makeCartItem(modalQtyVal);
    } else {
        const existingIdx = cart.findIndex(item => item.id === modalProductId
            && item.size === sel.size
            && item.temp === sel.temp
            && item.sugar === sel.sugar
            && item.ice === sel.ice
            && JSON.stringify(item.addons) === JSON.stringify(sel.addons));
        if (existingIdx > -1) {
            cart[existingIdx].qty += modalQtyVal;
        } else {
            cart.push(makeCartItem(modalQtyVal));
        }
    }

    renderCart();

    const card = document.querySelector(`.product-card[data-id="${modalProductId}"]`);
    if (card) {
        card.style.transform = 'scale(0.95)';
        setTimeout(() => card.style.transform = '', 150);
    }

    modalEditIndex = null;
    const modal = bootstrap.Modal.getInstance(document.getElementById('customizeModal'));
    if (modal) modal.hide();
});

function openViewModal(index) {
    const item = cart[index];
    if (!item) return;
    document.querySelectorAll('#viewDetailsBody .drink-only-detail').forEach(row => {
        row.hidden = !item.isDrink;
    });

    const card = document.querySelector(`.product-card[data-id="${item.id}"]`);
    const imgWrap = document.getElementById('viewProductImg');
    if (card) {
        const img = card.querySelector('.img-wrap img');
        if (img) {
            imgWrap.innerHTML = '<img src="' + img.src + '" alt="' + item.name + '" style="width:100%;height:100%;object-fit:cover;">';
        }
    }

    document.getElementById('viewProductName').textContent = item.name;
    document.getElementById('viewProductPrice').textContent = '₱' + item.price.toFixed(2);

    const sizeLabel = { small:'Small', medium:'Medium', large:'Large' };
    document.getElementById('viewSize').textContent = sizeLabel[item.size] || '—';

    const tempLabel = { hot:'Hot', iced:'Iced' };
    document.getElementById('viewTemp').textContent = tempLabel[item.temp] || '—';

    document.getElementById('viewSugar').textContent = item.sugar || '—';

    const iceLabel = { none:'No Ice', less:'Less Ice', regular:'Regular Ice', extra:'Extra Ice' };
    document.getElementById('viewIce').textContent = iceLabel[item.ice] || '—';

    const addons = describeAddonSelections(item.addons);
    document.getElementById('viewAddons').textContent = addons.length ? addons.join(', ') : 'None';

    document.getElementById('viewQty').textContent = item.qty;
    document.getElementById('viewInstructions').textContent = item.instructions || 'None';
    document.getElementById('viewSubtotal').textContent = '₱' + (item.price * item.qty).toFixed(2);

    const modal = new bootstrap.Modal(document.getElementById('viewModal'));
    modal.show();
}

function editCartItem(index) {
    if (loadedQrOrder) return;
    const item = cart[index];
    if (!item) return;
    openCustomizationModal(item.id, item.name, item.basePrice || item.price, index);
}

function addToCart(id, name, price) {
    if (loadedQrOrder) {
        alert('Finish or start a new order before adding products to this QR customer order.');
        return;
    }
    const existing = cart.find(item => item.id === id);
    if (existing) {
        existing.qty++;
    } else {
        const card = document.querySelector(`.product-card[data-id="${id}"]`);
        cart.push({ id, categoryId: card ? Number(card.dataset.category) : 0, name, isDrink: !!card && card.dataset.isDrink === '1', basePrice: price, sizePrice: 0, addonTotal: 0, price: price, qty: 1 });
    }
    renderCart();

    const card = document.querySelector(`.product-card[data-id="${id}"]`);
    if (card) {
        card.style.transform = 'scale(0.95)';
        setTimeout(() => card.style.transform = '', 150);
    }
}

function removeFromCart(index) {
    if (loadedQrOrder) return;
    cart.splice(index, 1);
    renderCart();
}

function updateQty(index, delta) {
    if (loadedQrOrder) return;
    const item = cart[index];
    item.qty += delta;
    if (item.qty <= 0) {
        cart.splice(index, 1);
    }
    renderCart();
}

function renderCart() {
    const container = document.getElementById('cartItems');
    const empty = document.getElementById('cartEmpty');
    const summary = document.getElementById('cartSummary');
    const count = document.getElementById('cartCount');
    const checkoutBtn = document.getElementById('checkoutBtn');

    const totalItems = cart.reduce((sum, item) => sum + item.qty, 0);
    count.textContent = totalItems;
    const qrBanner = document.getElementById('qrOrderCartBanner');
    if (qrBanner) {
        qrBanner.hidden = !loadedQrOrder;
        qrBanner.textContent = loadedQrOrder
            ? 'Online Order ID ' + loadedQrOrder.order_number
                + ' · Payment ' + (loadedQrOrder.payment_status || 'pending')
                + (loadedQrOrder.kitchen_queue_number ? ' · Kitchen Queue ID ' + loadedQrOrder.kitchen_queue_number : '')
                + ' · Original order; no duplicate will be created.'
            : '';
    }

    if (cart.length === 0) {
        container.innerHTML = '<div class="cart-empty" id="cartEmpty"><i class="bi bi-cup-hot"></i><p>Your order is brewing</p><small>Choose a coffee to get started</small></div>';
        summary.style.display = 'none';
        checkoutBtn.disabled = true;
        return;
    }

    summary.style.display = 'block';
    checkoutBtn.disabled = false;

    let html = '';
    cart.forEach((item, i) => {
        const lineTotal = item.price * item.qty;
        const details = [];
        if (item.isDrink) {
            if (item.size) details.push(item.size.charAt(0).toUpperCase() + item.size.slice(1));
            if (item.temp) details.push(item.temp.charAt(0).toUpperCase() + item.temp.slice(1));
            if (item.sugar) details.push('Sugar: ' + item.sugar);
            if (item.ice) details.push('Ice: ' + item.ice.replace('none','No').replace('less','Less').replace('regular','Regular').replace('extra','Extra'));
            const addonCount = countAddonSelections(item.addons);
            if (addonCount) details.push('+' + addonCount + ' add-on' + (addonCount > 1 ? 's' : ''));
        }
        if (item.instructions) details.push('Note: ' + item.instructions);
        html += `
            <div class="cart-item">
                ${loadedQrOrder ? '' : `<button class="remove-btn" onclick="removeFromCart(${i})" title="Remove"><i class="bi bi-x"></i></button>`}
                <div class="cart-item-info">
                    <div class="item-name">${posEscape(item.name)}</div>
                    <div class="item-price">₱${item.price.toFixed(2)} <span class="item-details">${posEscape(details.join(' | '))}</span></div>
                </div>
                <div class="cart-item-qty">
                    ${loadedQrOrder ? '' : `<button class="qty-btn" onclick="updateQty(${i}, -1)">−</button>`}
                    <span class="qty-val">${item.qty}</span>
                    ${loadedQrOrder ? '' : `<button class="qty-btn" onclick="updateQty(${i}, 1)">+</button>`}
                </div>
                <div class="cart-item-total">₱${lineTotal.toFixed(2)}</div>
                ${loadedQrOrder ? '' : `<div class="cart-actions">
                    <button class="action-btn" onclick="openViewModal(${i})" title="View Details"><i class="bi bi-eye"></i></button>
                    <button class="action-btn" onclick="editCartItem(${i})" title="Edit"><i class="bi bi-pencil-square"></i></button>
                </div>`}
            </div>
        `;
    });
    container.innerHTML = html;

    updateSummary();
}

function updateSummary() {
    const itemSubtotal = cart.reduce((sum, item) => sum + item.price * item.qty, 0);
    const total = loadedQrOrder ? Number(loadedQrOrder.total_amount) : itemSubtotal;
    const vatExclusive = total / 1.12;
    const tax = total - vatExclusive;

    document.getElementById('subtotal').textContent = '₱' + (loadedQrOrder ? itemSubtotal : total).toFixed(2);
    document.getElementById('tax').textContent = '₱' + tax.toFixed(2);
    document.getElementById('total').textContent = '₱' + total.toFixed(2);
    document.getElementById('taxSummaryRow').hidden = !!loadedQrOrder;
}

function buildReviewCardHtml(item, i, getImgFn, sizeLbl, tempLbl, iceLbl) {
    const addons = describeAddonSelections(item.addons);
    const drinkDetails = item.isDrink ? `
                        <span class="rc-label">Size</span><span class="rc-value">${sizeLbl[item.size] || item.size}</span>
                        <span class="rc-label">Temperature</span><span class="rc-value">${tempLbl[item.temp] || item.temp}</span>
                        <span class="rc-label">Sugar Level</span><span class="rc-value">${item.sugar}</span>
                        <span class="rc-label">Ice Level</span><span class="rc-value">${iceLbl[item.ice] || item.ice}</span>
                        <span class="rc-label">Add-ons</span><span class="rc-value">${addons.length ? addons.join(', ') : 'None'}</span>` : '';
    return `
        <div class="review-card">
            <div class="review-card-body">
                <div class="review-card-img">${getImgFn(item.id)}</div>
                <div class="review-card-info">
                    <div class="review-card-name">${posEscape(item.name)}</div>
                    <div class="review-card-grid">
                        ${drinkDetails}
                        ${item.instructions ? `<span class="rc-label">Special Instructions</span><span class="rc-value">${posEscape(item.instructions)}</span>` : ''}
                    </div>
                </div>
            </div>
            <div class="review-card-footer">
                <span class="rc-qty">Qty: ${item.qty}</span>
                <span class="rc-price">₱${item.price.toFixed(2)} each</span>
                <span class="rc-subtotal">₱${(item.price * item.qty).toFixed(2)}</span>
                ${loadedQrOrder ? '' : `<span class="rc-actions">
                    <button class="rc-btn rc-edit" onclick="editCartItem(${i}); reopenReviewModal = true;" title="Edit"><i class="bi bi-pencil-square"></i></button>
                    <button class="rc-btn rc-remove" onclick="removeFromCart(${i}); refreshReviewBody();" title="Remove"><i class="bi bi-trash3"></i></button>
                </span>`}
            </div>
        </div>`;
}

function getItemImgHtml(id) {
    const card = document.querySelector(`.product-card[data-id="${id}"]`);
    if (card) {
        const img = card.querySelector('.img-wrap img');
        if (img) return '<img src="' + img.src + '" alt="">';
    }
    return '<svg viewBox="0 0 24 24" fill="none" stroke="#c8b8a8" stroke-width="1.5"><path d="M18 8h1a4 4 0 0 1 0 8h-1"/><path d="M2 8h16v9a4 4 0 0 1-4 4H6a4 4 0 0 1-4-4V8z"/><line x1="6" y1="1" x2="6" y2="4"/><line x1="10" y1="1" x2="10" y2="4"/><line x1="14" y1="1" x2="14" y2="4"/></svg>';
}

function roundMoney(value) {
    return Math.round((value + Number.EPSILON) * 100) / 100;
}

function formatMoney(value) {
    return '₱' + roundMoney(value).toFixed(2);
}

function getCartSubtotal() {
    return roundMoney(cart.reduce((sum, item) => sum + item.price * item.qty, 0));
}

function findDiscountByCode(code) {
    const normalized = String(code || '').toUpperCase();
    return availableDiscounts.find(d => String(d.code).toUpperCase() === normalized) || null;
}

function findDiscountByCategory(category) {
    return availableDiscounts.find(discount => discount.category === category) || null;
}

function getSelectedPosCustomer() {
    const type = document.querySelector('input[name="custType"]:checked')?.value;
    if (type !== 'registered') return null;
    const input = document.getElementById('customerSearchInput');
    const name = input ? input.value.trim().toLocaleLowerCase() : '';
    if (!name) return null;
    const matches = posCustomers.filter(customer => [
        customer.name,
        customer.email,
        customer.phone,
    ].some(value => String(value || '').trim().toLocaleLowerCase() === name));
    return matches.length === 1 ? matches[0] : null;
}

function discountValueLabel(discount) {
    const value = parseFloat(discount.value) || 0;
    if (discount.type === 'percentage') {
        return String(roundMoney(value)) + '%';
    }
    return formatMoney(value);
}

function calculateDiscountPreview() {
    const subtotal = getCartSubtotal();
    const preview = {
        subtotal: subtotal,
        discountAmount: 0,
        grandTotal: subtotal,
        vat: roundMoney(subtotal - subtotal / 1.12),
        taxExemptAmount: 0,
        label: 'None',
        message: '',
        selectionMode: 'none',
        selectionCode: '',
    };

    if (loadedQrOrder) {
        preview.subtotal = subtotal;
        preview.grandTotal = Number(loadedQrOrder.total_amount);
        preview.vat = 0;
        preview.message = 'Original QR order total. Discounts cannot be changed at POS.';
        return preview;
    }

    if (discountState.type === 'none') {
        return preview;
    }

    const isPromo = discountState.type === 'promo';
    const category = isPromo ? '' : discountState.type;
    const code = isPromo ? String(discountState.promoCode || '').trim().toUpperCase() : String(discountState.type).toUpperCase();
    preview.selectionMode = isPromo ? 'promo' : 'category';
    preview.selectionCode = code;

    if (!code) {
        preview.message = 'Enter a promo code to apply it.';
        return preview;
    }

    const discount = isPromo ? findDiscountByCode(code) : findDiscountByCategory(category);
    if (!discount) {
        preview.message = isPromo ? 'That discount code is not currently active.' : 'This discount category is not currently configured.';
        return preview;
    }

    const isStatutory = ['senior', 'pwd'].includes(discount.category);
    if (isStatutory && (
        discount.tax_treatment !== 'statutory_vat_exempt'
        || Number(discount.eligibility_rules_confirmed) !== 1
        || discount.type !== 'percentage'
        || Number(discount.value) !== 20
        || (discount.applicability === 'products' && (!Array.isArray(discount.product_ids) || discount.product_ids.length === 0))
        || (discount.applicability === 'categories' && (!Array.isArray(discount.category_ids) || discount.category_ids.length === 0))
    )) {
        preview.message = 'This statutory discount is unavailable until an administrator confirms its rate, tax treatment, and product scope.';
        return preview;
    }

    if (discount.category !== 'promo') {
        const selectedCustomer = getSelectedPosCustomer();
        if (selectedCustomer) {
            if (
                selectedCustomer.discount_category !== discount.category
                || selectedCustomer.discount_verification_status !== 'verified'
                || !selectedCustomer.discount_verified_at
                || (selectedCustomer.discount_expires_at && selectedCustomer.discount_expires_at < new Date().toISOString().slice(0, 10))
            ) {
                preview.message = 'The selected customer is not verified for this discount category.';
                return preview;
            }
        } else {
            const custType = document.querySelector('input[name="custType"]:checked')?.value;
            const attestation = document.getElementById('walkinDiscountAttested');
            if (custType === 'registered') {
                preview.message = 'Choose an active registered customer to use registered eligibility.';
                return preview;
            }
            if (!attestation?.checked) {
                preview.message = 'Confirm the walk-in customer’s eligibility before applying this discount.';
                return preview;
            }
        }
    } else if (Number(discount.requires_verified_customer) === 1) {
        const selectedCustomer = getSelectedPosCustomer();
        if (
            !selectedCustomer
            || selectedCustomer.discount_verification_status !== 'verified'
            || !selectedCustomer.discount_verified_at
            || (selectedCustomer.discount_expires_at && selectedCustomer.discount_expires_at < new Date().toISOString().slice(0, 10))
        ) {
            preview.message = 'This promotion requires a registered customer with current, verified eligibility.';
            return preview;
        }
    }

    const eligibleProductIds = Array.isArray(discount.product_ids) ? discount.product_ids.map(Number) : [];
    const eligibleCategoryIds = Array.isArray(discount.category_ids) ? discount.category_ids.map(Number) : [];
    const eligibleSubtotal = roundMoney(cart.reduce((sum, item) => {
        const isEligible = discount.applicability === 'all'
            || (discount.applicability === 'products' && eligibleProductIds.includes(Number(item.id)))
            || (discount.applicability === 'categories' && eligibleCategoryIds.includes(Number(item.categoryId)));
        return isEligible
            ? sum + item.price * item.qty
            : sum;
    }, 0));
    if (eligibleSubtotal <= 0) {
        preview.message = 'This discount does not apply to products in this order.';
        return preview;
    }

    const minimumPurchase = parseFloat(discount.minimum_purchase) || 0;
    if (eligibleSubtotal + 0.001 < minimumPurchase) {
        preview.message = 'Minimum purchase for ' + discount.name + ' is ' + formatMoney(minimumPurchase) + '.';
        return preview;
    }

    const rawValue = parseFloat(discount.value) || 0;
    let amount;
    if (isStatutory) {
        preview.taxExemptAmount = roundMoney(eligibleSubtotal / 1.12);
        amount = preview.taxExemptAmount * 0.20;
        preview.vat = roundMoney((subtotal - eligibleSubtotal) - ((subtotal - eligibleSubtotal) / 1.12));
        preview.grandTotal = roundMoney(subtotal - (eligibleSubtotal - preview.taxExemptAmount));
    } else {
        amount = discount.type === 'percentage'
            ? eligibleSubtotal * (Math.min(rawValue, 100) / 100)
            : rawValue;
        if (discount.maximum_discount_amount !== null) {
            amount = Math.min(amount, Number(discount.maximum_discount_amount) || 0);
        }
    }

    amount = roundMoney(Math.min(eligibleSubtotal, Math.max(0, amount)));
    preview.discountAmount = amount;
    preview.grandTotal = roundMoney(preview.grandTotal - amount);
    if (!isStatutory) {
        preview.vat = roundMoney(preview.grandTotal - preview.grandTotal / 1.12);
    }
    preview.label = discount.name;
    preview.message = discount.name + ' applied: ' + discountValueLabel(discount) + '.';
    return preview;
}

function updateReviewTotals() {
    const preview = calculateDiscountPreview();
    const setText = (id, value) => {
        const el = document.getElementById(id);
        if (el) el.textContent = value;
    };

    setText('reviewSubtotal', formatMoney(preview.subtotal));
    setText('reviewDiscountDisplay', formatMoney(preview.discountAmount));
    setText('reviewTaxExempt', formatMoney(preview.taxExemptAmount));
    setText('reviewVat', formatMoney(preview.vat));
    setText('reviewGrandTotal', formatMoney(preview.grandTotal));
    const taxExemptRow = document.getElementById('reviewTaxExemptRow');
    if (taxExemptRow) taxExemptRow.style.display = preview.taxExemptAmount > 0 ? 'flex' : 'none';
    const vatRow = document.getElementById('reviewVatRow');
    if (vatRow) vatRow.hidden = !!loadedQrOrder;

    const discountType = document.getElementById('discountType');
    if (discountType) discountType.value = discountState.type;

    const promoCodeRow = document.getElementById('promoCodeRow');
    if (promoCodeRow) promoCodeRow.style.display = discountState.type === 'promo' ? 'flex' : 'none';

    const promoCodeInput = document.getElementById('promoCodeInput');
    if (promoCodeInput) promoCodeInput.value = discountState.promoCode;

    const feedback = document.getElementById('discountFeedback');
    if (feedback) {
        feedback.textContent = preview.message;
        feedback.className = 'discount-feedback' + (preview.discountAmount > 0 ? ' success' : preview.message ? ' error' : '');
    }

    const attestationRow = document.getElementById('walkinDiscountAttestationRow');
    const customerType = document.querySelector('input[name="custType"]:checked')?.value;
    if (attestationRow) {
        attestationRow.style.display = discountState.type !== 'none'
            && discountState.type !== 'promo'
            && customerType !== 'registered'
            ? 'flex'
            : 'none';
    }

    updateCustomerEligibilityMessage();
    document.querySelectorAll('#reviewModalBody .review-section-card').forEach(section => {
        section.hidden = !!loadedQrOrder;
    });
    return preview;
}

function renderReviewBody() {
    const sizeLabel = { small:'Small', medium:'Medium', large:'Large' };
    const tempLabel = { hot:'Hot', iced:'Iced' };
    const iceLabel = { none:'No Ice', less:'Less Ice', regular:'Regular Ice', extra:'Extra Ice' };
    let itemsHtml = '';
    cart.forEach((item, i) => {
        itemsHtml += buildReviewCardHtml(item, i, getItemImgHtml, sizeLabel, tempLabel, iceLabel);
    });

    const activeCodes = availableDiscounts.length
        ? 'Configured discounts: ' + availableDiscounts.map(d => String(d.code).toUpperCase()).join(', ')
        : 'No discount codes are currently active.';

    const categoryLabels = {
        senior: 'Senior Citizen',
        pwd: 'PWD',
        student: 'Student',
        employee: 'Employee',
    };
    const categoryOptions = Object.keys(categoryLabels).map(category => {
        const rule = availableDiscounts.find(discount => discount.category === category);
        const statutoryReady = rule
            && rule.tax_treatment === 'statutory_vat_exempt'
            && Number(rule.eligibility_rules_confirmed) === 1
            && rule.type === 'percentage'
            && Number(rule.value) === 20
            && (rule.applicability === 'all'
                || (rule.applicability === 'products' && Array.isArray(rule.product_ids) && rule.product_ids.length > 0)
                || (rule.applicability === 'categories' && Array.isArray(rule.category_ids) && rule.category_ids.length > 0));
        const disabled = !rule || (['senior', 'pwd'].includes(category) && !statutoryReady);
        return `<option value="${category}"${disabled ? ' disabled' : ''}>${categoryLabels[category]}${disabled ? ' — Not configured' : ''}</option>`;
    }).join('');

    return `
        <div class="review-layout">
            <section class="review-items-panel">
                <div class="review-panel-heading">
                    <span class="review-panel-kicker">YOUR SELECTION</span>
                    <h3><i class="bi bi-bag-check"></i>Items in your order</h3>
                </div>
                <div class="review-items-list">${itemsHtml}</div>
            </section>
            <aside class="review-details">
                <div class="card review-summary-card">
                    <div class="card-body">
                        <div class="rsc-header">Order Summary</div>
                        ${loadedQrOrder ? `<div class="rsc-row"><span>Online Order ID</span><span>${posEscape(loadedQrOrder.order_number)}</span></div><div class="rsc-row"><span>Payment Status</span><span>${posEscape(loadedQrOrder.payment_status || 'pending')}</span></div>` : ''}
                        ${loadedQrOrder?.customer_name ? `<div class="rsc-row"><span>Customer</span><span>${posEscape(loadedQrOrder.customer_name)}</span></div>` : ''}
                        <div class="rsc-row"><span>Subtotal</span><span id="reviewSubtotal">₱0.00</span></div>
                        <div class="rsc-row"><span>Discount</span><span id="reviewDiscountDisplay">₱0.00</span></div>
                        <div class="rsc-row" id="reviewTaxExemptRow" style="display:none;"><span>VAT-exempt sales</span><span id="reviewTaxExempt">₱0.00</span></div>
                        <div class="rsc-row" id="reviewVatRow"><span>VAT</span><span id="reviewVat">₱0.00</span></div>
                        <div class="rsc-row rsc-grand-total"><span>Grand Total</span><span id="reviewGrandTotal">₱0.00</span></div>
                    </div>
                </div>

                <div class="card review-section-card">
                    <div class="card-body">
                        <div class="rsc-header">Discount</div>
                        <select class="review-select" id="discountType" onchange="onDiscountTypeChange()">
                            <option value="none">None</option>
                            ${categoryOptions}
                            <option value="promo">Promo Code</option>
                        </select>
                        <div class="promo-row" id="promoCodeRow" style="display:none;">
                            <input type="text" class="review-input" id="promoCodeInput" placeholder="Enter promo code" onkeydown="if(event.key==='Enter'){event.preventDefault();applyPromoCode();}">
                            <button class="review-apply-btn" onclick="applyPromoCode()">Apply</button>
                        </div>
                        <div class="discount-feedback" id="discountFeedback"></div>
                        <label class="walkin-discount-attestation" id="walkinDiscountAttestationRow" style="display:none;">
                            <input type="checkbox" id="walkinDiscountAttested" onchange="updateReviewTotals()">
                            I verified the walk-in customer’s eligibility document.
                        </label>
                        <div class="discount-hint">${activeCodes}</div>
                    </div>
                </div>

                <div class="card review-section-card">
                    <div class="card-body">
                        <div class="rsc-header">Customer Information</div>
                        <div class="cust-type-row">
                            <label class="cust-radio"><input type="radio" name="custType" value="walkin" checked onchange="onCustTypeChange()"> Walk-in Customer</label>
                            <label class="cust-radio"><input type="radio" name="custType" value="registered" onchange="onCustTypeChange()"> Registered Customer</label>
                        </div>
                        <div class="promo-row" id="customerSearchRow" style="display:none;">
                            <input type="text" class="review-input" id="customerSearchInput" list="posCustomerOptions" placeholder="Search by name, email, or phone" oninput="updateCustomerEligibilityMessage(); updateReviewTotals();">
                            <datalist id="posCustomerOptions">
                                <?php foreach ($posCustomers as $posCustomer): ?>
                                    <option value="<?= htmlspecialchars($posCustomer['name'], ENT_QUOTES) ?>" label="<?= htmlspecialchars($posCustomer['name'] . ' · Name', ENT_QUOTES) ?>"></option>
                                    <?php if (!empty($posCustomer['email'])): ?>
                                        <option value="<?= htmlspecialchars($posCustomer['email'], ENT_QUOTES) ?>" label="<?= htmlspecialchars($posCustomer['name'] . ' · Email', ENT_QUOTES) ?>"></option>
                                    <?php endif; ?>
                                    <?php if (!empty($posCustomer['phone'])): ?>
                                        <option value="<?= htmlspecialchars($posCustomer['phone'], ENT_QUOTES) ?>" label="<?= htmlspecialchars($posCustomer['name'] . ' · Phone', ENT_QUOTES) ?>"></option>
                                    <?php endif; ?>
                                <?php endforeach; ?>
                            </datalist>
                        </div>
                        <div class="discount-feedback" id="customerEligibilityMessage"></div>
                    </div>
                </div>
            </aside>
        </div>`;
}

function openReviewModal() {
    document.getElementById('reviewModalBody').innerHTML = renderReviewBody();
    updateReviewTotals();
    const modal = new bootstrap.Modal(document.getElementById('reviewModal'));
    modal.show();
}

function refreshReviewBody() {
    const modalEl = document.getElementById('reviewModal');
    if (!modalEl.classList.contains('show')) return;
    document.getElementById('reviewModalBody').innerHTML = renderReviewBody();
    updateReviewTotals();
}

function onDiscountTypeChange() {
    const select = document.getElementById('discountType');
    discountState.type = select ? select.value : 'none';
    updateReviewTotals();
}

function applyPromoCode() {
    const input = document.getElementById('promoCodeInput');
    discountState.promoCode = input ? input.value.trim().toUpperCase() : '';
    discountState.type = 'promo';
    updateReviewTotals();
}

function onCustTypeChange() {
    const val = document.querySelector('input[name="custType"]:checked').value;
    document.getElementById('customerSearchRow').style.display = val === 'registered' ? 'flex' : 'none';
    const attestation = document.getElementById('walkinDiscountAttested');
    if (attestation && val === 'registered') attestation.checked = false;
    updateCustomerEligibilityMessage();
    updateReviewTotals();
}

function updateCustomerEligibilityMessage() {
    const message = document.getElementById('customerEligibilityMessage');
    if (!message) return;
    const type = document.querySelector('input[name="custType"]:checked')?.value;
    if (type !== 'registered') {
        message.textContent = '';
        message.className = 'discount-feedback';
        return;
    }
    const input = document.getElementById('customerSearchInput');
    const customer = getSelectedPosCustomer();
    if (!input || input.value.trim() === '') {
        message.textContent = 'Select an active registered customer to use saved eligibility.';
        message.className = 'discount-feedback error';
        return;
    }
    if (!customer) {
        message.textContent = 'Choose a customer from the suggestions to verify their discount eligibility.';
        message.className = 'discount-feedback error';
        return;
    }
    const categoryNames = {
        regular: 'Regular Customer',
        senior: 'Senior Citizen',
        pwd: 'PWD',
        student: 'Student',
        employee: 'Employee',
    };
    const statusNames = {
        verified: 'Verified',
        pending: 'Pending',
        not_verified: 'Not Verified',
    };
    const isEligibleNow = customer.discount_verification_status === 'verified'
        && !!customer.discount_verified_at
        && (!customer.discount_expires_at || customer.discount_expires_at >= new Date().toISOString().slice(0, 10));
    message.textContent = (categoryNames[customer.discount_category] || 'Regular Customer')
        + ' · ' + (statusNames[customer.discount_verification_status] || 'Not Verified')
        + (customer.discount_expires_at ? ' · Expires ' + customer.discount_expires_at : '');
    message.className = 'discount-feedback' + (isEligibleNow ? ' success' : ' error');
}

document.getElementById('reviewProceedBtn').addEventListener('click', function() {
    updateReviewTotals();

    function readVal(id) {
        const el = document.getElementById(id);
        return el ? parseFloat(el.textContent.replace(/[₱,]/g, '')) || 0 : 0;
    }
    const subtotal = readVal('reviewSubtotal');
    const discount = readVal('reviewDiscountDisplay');
    const taxExempt = readVal('reviewTaxExempt');
    const tax = readVal('reviewVat');
    const grandTotal = readVal('reviewGrandTotal');

    document.getElementById('pmtSubtotal').textContent = '₱' + subtotal.toFixed(2);
    document.getElementById('pmtDiscount').textContent = '₱' + discount.toFixed(2);
    document.getElementById('pmtTaxExempt').textContent = '₱' + taxExempt.toFixed(2);
    document.getElementById('pmtTaxExemptRow').style.display = taxExempt > 0 ? 'flex' : 'none';
    document.getElementById('pmtTax').textContent = '₱' + tax.toFixed(2);
    document.getElementById('pmtVatRow').hidden = !!loadedQrOrder;
    document.getElementById('pmtGrandTotal').textContent = '₱' + grandTotal.toFixed(2);
    document.getElementById('pmtGrandTotalDisplay').textContent = '₱' + grandTotal.toFixed(2);
    document.getElementById('cashReceived').value = '';
    document.getElementById('changeDisplay').textContent = '₱0.00';
    onPmtMethodChange();

    const reviewModal = bootstrap.Modal.getInstance(document.getElementById('reviewModal'));
    if (reviewModal) reviewModal.hide();
    const paymentModal = new bootstrap.Modal(document.getElementById('paymentModal'));
    paymentModal.show();
});

function onPmtMethodChange() {
    const cash = document.getElementById('pmtCash').checked;
    const maya = document.getElementById('pmtMaya').checked;
    const mayaType = document.querySelector('input[name="mayaPaymentType"]:checked')?.value || 'qrph';
    document.getElementById('pmtCashSection').style.display = cash ? 'block' : 'none';
    document.getElementById('pmtMayaNote').style.display = maya ? 'flex' : 'none';
    document.getElementById('mayaPaymentTypeSection').style.display = maya ? 'grid' : 'none';
    document.getElementById('pmtMayaNoteText').textContent = mayaType === 'wallet'
        ? 'You’ll continue to Maya’s secure sign-in page. Enter credentials on Maya only; the POS never sees or stores them.'
        : 'Scan the dynamic QRPh code with Maya or another participating QRPh banking or wallet app.';
    if (!cash) {
        document.getElementById('cashReceived').value = '';
        document.getElementById('changeDisplay').textContent = '₱0.00';
    }
}

document.querySelectorAll('input[name="mayaPaymentType"]').forEach(input => {
    input.addEventListener('change', onPmtMethodChange);
});

function onCashReceivedChange() {
    const gtEl = document.getElementById('pmtGrandTotal');
    const grandTotal = parseFloat(gtEl.textContent.replace(/[₱,]/g, '')) || 0;
    const received = parseFloat(document.getElementById('cashReceived').value) || 0;
    const change = Math.max(0, received - grandTotal);
    document.getElementById('changeDisplay').textContent = '₱' + change.toFixed(2);
}

let mayaPaymentPollTimer = null;
let mayaStatusRequestInFlight = false;

function showMayaQrPayment(result) {
    const qrContainer = document.getElementById('mayaQrCode');
    const qrStatus = document.getElementById('mayaQrStatus');
    const checkoutLink = document.getElementById('mayaCheckoutLink');
    const qrModalElement = document.getElementById('mayaQrModal');
    const paymentModalElement = document.getElementById('paymentModal');
    const qrCodeBody = result.qr_code_body;
    const paymentPageUrl = result.payment_url;

    qrContainer.replaceChildren();
    document.getElementById('mayaQrTotal').textContent = formatMoney(result.grand_total);
    document.getElementById('mayaQrReceipt').textContent = result.receipt_number || '';
    checkoutLink.href = paymentPageUrl;
    checkoutLink.style.display = 'inline-flex';
    qrStatus.textContent = 'Scan this dynamic QRPh code using GCash, Maya, or another participating QRPh banking or wallet app.';

    if (typeof QRCode === 'function' && typeof qrCodeBody === 'string' && qrCodeBody.length > 0) {
        try {
            new QRCode(qrContainer, {
                text: qrCodeBody,
                width: 240,
                height: 240,
                colorDark: '#26170f',
                colorLight: '#ffffff',
                correctLevel: QRCode.CorrectLevel.M
            });
        } catch (error) {
            console.error('Could not render the Maya QRPh payload.', error);
            qrStatus.textContent = 'The QRPh code could not be rendered. Use the Maya payment page button below.';
        }
    } else {
        qrStatus.textContent = 'The QRPh payload is unavailable. Use the Maya payment page button below.';
    }

    const openQrModal = () => bootstrap.Modal.getOrCreateInstance(qrModalElement).show();
    const paymentModal = bootstrap.Modal.getInstance(paymentModalElement);
    if (paymentModalElement.classList.contains('show') && paymentModal) {
        paymentModalElement.addEventListener('hidden.bs.modal', openQrModal, { once: true });
        paymentModal.hide();
    } else {
        openQrModal();
    }

    if (mayaPaymentPollTimer) clearInterval(mayaPaymentPollTimer);
    const checkPayment = async () => {
        if (mayaStatusRequestInFlight) return;
        mayaStatusRequestInFlight = true;
        try {
            const response = await fetch('pos.php?action=maya_status&order_id=' + encodeURIComponent(result.order_id), {
                headers: { 'Accept': 'application/json' }
            });
            const payment = await response.json();
            if (!response.ok || !payment.success) {
                throw new Error(payment.error || 'Unable to check Maya payment status.');
            }
            if (payment.payment_status === 'paid') {
                clearInterval(mayaPaymentPollTimer);
                mayaPaymentPollTimer = null;
                if (loadedQrOrder) {
                    loadedQrOrder.payment_status = 'paid';
                    loadedQrOrder.kitchen_queue_number = payment.kitchen_queue_number || null;
                    renderCart();
                }
                setSuccessOnlineOrder(loadedQrOrder ? loadedQrOrder.order_number : '');
                document.getElementById('sReceipt').textContent = payment.receipt_number || result.receipt_number;
                document.getElementById('sKitchenQueue').textContent = payment.kitchen_queue_number || '—';
                document.getElementById('sDate').textContent = new Date().toLocaleString('en-PH');
                document.getElementById('sTotal').textContent = formatMoney(payment.total);
                showReceiptPreview(payment.order_id);
                bootstrap.Modal.getInstance(qrModalElement)?.hide();
                bootstrap.Modal.getOrCreateInstance(document.getElementById('successModal')).show();
            } else if (payment.payment_status === 'failed') {
                clearInterval(mayaPaymentPollTimer);
                mayaPaymentPollTimer = null;
                qrStatus.textContent = 'Maya did not complete this payment. Please close this window and place the order again.';
                checkoutLink.style.display = 'none';
            }
        } catch (error) {
            console.error('Could not check Maya payment status.', error);
            qrStatus.textContent = 'Waiting for Maya payment confirmation. Keep this screen open, or open the Maya payment page.';
        } finally {
            mayaStatusRequestInFlight = false;
        }
    };
    checkPayment();
    mayaPaymentPollTimer = setInterval(checkPayment, 10000);
}

function showReceiptPreview(orderId) {
    const receiptId = String(orderId || '');
    const frame = document.getElementById('receiptPreview');
    const status = document.getElementById('receiptPreviewStatus');
    const printButton = document.getElementById('printReceiptBtn');
    const downloadButton = document.getElementById('downloadReceiptBtn');
    if (!/^\d+$/.test(receiptId) || Number(receiptId) < 1) {
        status.textContent = 'Could not load the receipt for this order.';
        printButton.disabled = true;
        downloadButton.disabled = true;
        return;
    }

    frame.dataset.orderId = receiptId;
    frame.dataset.ready = 'false';
    status.hidden = false;
    status.textContent = 'Preparing your receipt…';
    printButton.dataset.orderId = receiptId;
    downloadButton.dataset.orderId = receiptId;
    printButton.disabled = true;
    downloadButton.disabled = true;
    frame.src = 'receipt.php?order_id=' + encodeURIComponent(receiptId);
}

document.getElementById('receiptPreview').addEventListener('load', function() {
    if (!this.dataset.orderId) return;
    const bodyText = this.contentDocument?.body?.innerText || '';
    if (/Order not found|No order specified/.test(bodyText)) {
        document.getElementById('receiptPreviewStatus').textContent = 'The receipt could not be found.';
        document.getElementById('receiptPreviewStatus').hidden = false;
        document.getElementById('printReceiptBtn').disabled = true;
        document.getElementById('downloadReceiptBtn').disabled = true;
        return;
    }
    this.dataset.ready = 'true';
    document.getElementById('receiptPreviewStatus').hidden = true;
    document.getElementById('printReceiptBtn').disabled = false;
    document.getElementById('downloadReceiptBtn').disabled = false;
});

function setSuccessOnlineOrder(orderNumber) {
    const row = document.getElementById('sOnlineOrderRow');
    row.hidden = !orderNumber;
    document.getElementById('sOnlineOrder').textContent = orderNumber || '—';
}

document.getElementById('processPaymentBtn').addEventListener('click', function() {
    const btn = this;
    btn.disabled = true;
    btn.innerHTML = '<span class="spinner-border spinner-border-sm me-2"></span>Processing...';

    const preview = updateReviewTotals();
    const pmtMethod = document.querySelector('input[name="pmtMethod"]:checked');
    const cashReceived = parseFloat(document.getElementById('cashReceived').value) || 0;
    const changeDue = parseFloat(document.getElementById('changeDisplay').textContent.replace(/[₱,]/g, '')) || 0;
    const custType = document.querySelector('input[name="custType"]:checked');
    const customerSearchInput = document.getElementById('customerSearchInput');
    const selectedCustomer = getSelectedPosCustomer();
    if (custType && custType.value === 'registered' && !selectedCustomer) {
        alert('Select an active registered customer from the suggestions, or choose Walk-in Customer.');
        btn.disabled = false;
        btn.innerHTML = '<i class="bi bi-check2-circle me-2"></i>Complete Payment';
        return;
    }
    const customerName = (custType && custType.value === 'registered' && selectedCustomer)
        ? selectedCustomer.name : 'Walk-in Customer';

    const now = new Date();
    const dateStr = now.toLocaleDateString('en-PH', { year:'numeric', month:'long', day:'numeric' }) + ' ' + now.toLocaleTimeString('en-PH', { hour:'2-digit', minute:'2-digit' });
    const receiptNum = 'POS-' + now.getFullYear() + String(now.getMonth()+1).padStart(2,'0') + String(now.getDate()).padStart(2,'0') + '-' + String(Math.floor(Math.random() * 9999) + 1).padStart(4,'0');

    const items = cart.map(item => ({
        id: item.id,
        name: item.name,
        qty: item.qty,
        unit_price: item.price,
        size: item.size,
        temp: item.temp,
        sugar: item.sugar,
        ice: item.ice,
        instructions: item.instructions,
        addon_ids: normalizeAddonSelections(item.addons)
    }));

    fetch('pos.php?action=save_order', {
        method: 'POST',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify({
            items: loadedQrOrder ? [] : items,
            customer_order_id: loadedQrOrder ? loadedQrOrder.order_id : null,
            csrf_token: loadedQrOrder ? document.getElementById('posCustomerPaymentCsrf').value : null,
            customer_name: customerName,
            customer_id: selectedCustomer ? selectedCustomer.customer_id : null,
            walkin_discount_attested: !!document.getElementById('walkinDiscountAttested')?.checked,
            payment_method: pmtMethod ? pmtMethod.value : 'cash',
            maya_payment_type: document.querySelector('input[name="mayaPaymentType"]:checked')?.value || 'qrph',
            cash_received: cashReceived || null,
            change_due: changeDue || null,
            discount_mode: preview.selectionMode,
            discount_code: preview.selectionCode,
            reference_number: receiptNum,
            receipt_number: receiptNum,
            grand_total: preview.grandTotal
        })
    })
    .then(res => res.json())
    .then(result => {
        if (result.success) {
            if (result.maya_payment_type === 'wallet' && result.payment_url) {
                window.location.assign(result.payment_url);
                return;
            }
            if (result.payment_url && result.qr_code_body) {
                showMayaQrPayment(result);
                return;
            }

            if (loadedQrOrder && result.order_number) {
                loadedQrOrder.payment_status = 'paid';
                loadedQrOrder.kitchen_queue_number = result.kitchen_queue_number || null;
                renderCart();
            }
            setSuccessOnlineOrder(loadedQrOrder ? loadedQrOrder.order_number : '');
            document.getElementById('sReceipt').textContent = result.receipt_number || receiptNum;
            document.getElementById('sKitchenQueue').textContent = result.kitchen_queue_number || '—';
            document.getElementById('sDate').textContent = dateStr;
            document.getElementById('sTotal').textContent = formatMoney(result.grand_total);
            showReceiptPreview(result.order_id);

            const pmtModal = bootstrap.Modal.getInstance(document.getElementById('paymentModal'));
            if (pmtModal) pmtModal.hide();
            const successModal = new bootstrap.Modal(document.getElementById('successModal'));
            successModal.show();
        } else {
            alert('Error saving order: ' + (result.error || 'Unknown error'));
        }
    })
    .catch(err => {
        alert('Error saving order: ' + err.message);
    })
    .finally(() => {
        btn.disabled = false;
        btn.innerHTML = '<i class="bi bi-check2-circle me-2"></i>Complete Payment';
    });
});

document.getElementById('newOrderBtn').addEventListener('click', function() {
    cart = [];
    loadedQrOrder = null;
    discountState = { type: 'none', promoCode: '' };
    setSuccessOnlineOrder('');
    const receiptFrame = document.getElementById('receiptPreview');
    receiptFrame.removeAttribute('src');
    delete receiptFrame.dataset.orderId;
    delete receiptFrame.dataset.ready;
    document.getElementById('printReceiptBtn').disabled = true;
    document.getElementById('downloadReceiptBtn').disabled = true;
    renderCart();
    const successModal = bootstrap.Modal.getInstance(document.getElementById('successModal'));
    if (successModal) successModal.hide();
    const pmtModal = bootstrap.Modal.getInstance(document.getElementById('paymentModal'));
    if (pmtModal) pmtModal.hide();
});

document.getElementById('printReceiptBtn').addEventListener('click', function() {
    const frame = document.getElementById('receiptPreview');
    if (!this.dataset.orderId || frame.dataset.ready !== 'true' || !frame.contentWindow) return;
    frame.contentWindow.focus();
    frame.contentWindow.print();
});

document.getElementById('downloadReceiptBtn').addEventListener('click', async function() {
    const orderId = this.dataset.orderId;
    if (!orderId) return;

    this.disabled = true;
    try {
        const response = await fetch('receipt.php?order_id=' + encodeURIComponent(orderId), {
            headers: { 'Accept': 'text/html' },
            credentials: 'same-origin'
        });
        if (!response.ok) {
            throw new Error('Receipt download failed. Please try again.');
        }
        const receiptHtml = await response.text();
        if (/Order not found|No order specified/.test(receiptHtml)) {
            throw new Error('The receipt could not be found.');
        }

        const receiptNumber = document.getElementById('sReceipt').textContent.trim();
        const safeReceiptNumber = receiptNumber.replace(/[^a-zA-Z0-9_-]/g, '-') || orderId;
        const receiptUrl = URL.createObjectURL(new Blob([receiptHtml], { type: 'text/html;charset=utf-8' }));
        const downloadLink = document.createElement('a');
        downloadLink.href = receiptUrl;
        downloadLink.download = 'Brew-Bean-Receipt-' + safeReceiptNumber + '.html';
        document.body.appendChild(downloadLink);
        downloadLink.click();
        downloadLink.remove();
        setTimeout(() => URL.revokeObjectURL(receiptUrl), 1000);
    } catch (error) {
        alert(error.message || 'Could not download the receipt.');
    } finally {
        this.disabled = false;
    }
});

let reopenReviewModal = false;
document.getElementById('customizeModal').addEventListener('hidden.bs.modal', function() {
    if (reopenReviewModal) {
        reopenReviewModal = false;
        setTimeout(() => openReviewModal(), 150);
    }
});

document.getElementById('checkoutBtn').addEventListener('click', function() {
    if (cart.length === 0) return;
    openReviewModal();
});

/* ── Orders Queue ── */
function switchSTab(tab, btn) {
    document.querySelectorAll('.s-tab').forEach(b => b.classList.remove('active'));
    btn.classList.add('active');
    document.getElementById('stabMenu').style.display = tab === 'menu' ? '' : 'none';
}

function fetchOrders() {
    fetch(window.location.pathname + '?action=get_orders')
        .then(r => r.json())
        .then(data => {
            if (!data.success) return;
            renderOrders(data.orders);
        })
        .catch(() => {});
}

function renderOrders(orders) {
    const container = document.getElementById('ordersQueueList');
    const badge = document.getElementById('queueBadge');
    badge.textContent = orders.length;
    if (!orders.length) {
        container.innerHTML = '<div class="queue-empty"><i class="bi bi-inbox"></i><p>No orders in queue</p></div>';
        return;
    }
    const statusLabels = { pending: 'Pending', preparing: 'Preparing', ready: 'Ready for Pickup', completed: 'Completed' };
    const statusClasses = { pending: 'pending', preparing: 'preparing', ready: 'ready', completed: 'completed' };
    let html = '';
    orders.forEach(o => {
        const total = parseFloat(o.total_amount || 0).toFixed(2);
        const status = o.order_status || 'pending';
        const queueNumber = o.kitchen_queue_number || ('KQ-' + String(o.order_id).padStart(3, '0'));
        const onlineOrderLine = o.order_number
            ? '<div class="queue-cashier"><strong>Online Order:</strong> ' + posEscape(o.order_number) + ' · QR customer order</div>'
            : '<div class="queue-cashier"><strong>Source:</strong> POS order</div>';
        const nextStatuses = { pending: ['pending','preparing','ready','completed'], preparing: ['preparing','ready','completed'], ready: ['ready','completed'], completed: ['completed'] };
        const opts = nextStatuses[status] || [status];
        let selHtml = '<select class="queue-status-select" onchange="updateOrderStatus(' + o.order_id + ', this.value)" data-order="' + o.order_id + '">';
        opts.forEach(s => {
            selHtml += '<option value="' + s + '"' + (s === status ? ' selected' : '') + '>' + (statusLabels[s] || s) + '</option>';
        });
        selHtml += '</select>';
        html += '<div class="queue-card">'
            + '<div class="queue-card-header">'
            + '<span class="queue-order-num">' + posEscape(queueNumber) + '</span>'
            + '<span class="queue-receipt">' + (o.receipt_number || '—') + '</span>'
            + '</div>'
            + '<div class="queue-card-body">'
            + '<span class="queue-customer"><i class="bi bi-person me-1"></i>' + (o.customer_name || 'Walk-in') + '</span>'
            + '<span class="queue-items">' + o.item_count + ' item' + (o.item_count > 1 ? 's' : '') + '</span>'
            + '</div>'
            + onlineOrderLine
            + '<div class="queue-card-footer">'
            + '<span class="queue-total">₱' + total + '</span>'
            + '<span class="queue-status ' + statusClasses[status] + '">' + selHtml + '</span>'
            + '</div>'
            + '<div class="queue-cashier"><i class="bi bi-person-badge me-1"></i>' + (o.cashier_name || 'Unknown') + ' &middot; <span class="queue-time">' + (o.created_at || '') + '</span></div>'
            + '</div>';
    });
    container.innerHTML = html;
}

function posEscape(value) {
    return String(value).replace(/[&<>"']/g, character => ({
        '&': '&amp;',
        '<': '&lt;',
        '>': '&gt;',
        '"': '&quot;',
        "'": '&#39;'
    }[character]));
}

document.getElementById('qrOrderSearchToggle').addEventListener('click', function() {
    const panel = document.getElementById('qrOrderSearchPanel');
    const expanded = this.getAttribute('aria-expanded') === 'true';
    this.setAttribute('aria-expanded', String(!expanded));
    panel.hidden = expanded;
    if (!expanded) document.getElementById('onlineOrderNumber').focus();
});

document.getElementById('onlineOrderLookupForm').addEventListener('submit', async event => {
    event.preventDefault();
    const orderNumber = document.getElementById('onlineOrderNumber').value.trim().toUpperCase();
    const result = document.getElementById('onlineOrderLookupResult');
    result.hidden = false;
    result.textContent = 'Searching pending QR orders...';
    try {
        const response = await fetch(window.location.pathname + '?action=search_online_order&order_number=' + encodeURIComponent(orderNumber), {
            headers: { 'Accept': 'application/json' }
        });
        const data = await response.json();
        if (!response.ok || !data.success) throw new Error(data.error || 'Unable to find that customer order.');

        if (!Array.isArray(data.orders) || data.orders.length === 0) {
            result.textContent = 'No pending QR counter orders matched that Online Order ID.';
            return;
        }

        result.innerHTML = data.orders.map(order => `
            <article class="qr-order-result-card">
                <div><strong>${posEscape(order.order_number)}</strong></div>
                <div>${posEscape(order.customer_name || 'Customer')} · ₱${Number(order.total_amount).toFixed(2)}</div>
                <div>Payment: ${posEscape(order.payment_status || 'pending')}</div>
                <button type="button" class="qr-order-load" data-order-id="${Number(order.order_id)}">
                    Load order into POS
                </button>
            </article>
        `).join('');

        result.querySelectorAll('.qr-order-load').forEach(button => {
            button.addEventListener('click', async () => {
                if (cart.length && !window.confirm('Replace the current POS cart with this saved QR order?')) return;
                button.disabled = true;
                button.textContent = 'Loading order...';
                try {
                    const loadResponse = await fetch(window.location.pathname + '?action=load_qr_order&order_id=' + encodeURIComponent(button.dataset.orderId), {
                        headers: { 'Accept': 'application/json' }
                    });
                    const loaded = await loadResponse.json();
                    if (!loadResponse.ok || !loaded.success) {
                        throw new Error(loaded.error || 'Unable to load this QR order.');
                    }

                    const order = loaded.order;
                    if (!order || !Array.isArray(order.items) || order.items.length === 0) {
                        throw new Error('This QR order has no saved items.');
                    }
                    loadedQrOrder = {
                        order_id: Number(order.order_id),
                        order_number: String(order.order_number),
                        customer_name: String(order.customer_name || 'Customer'),
                        total_amount: Number(order.total_amount),
                        payment_status: String(order.payment_status || 'pending'),
                        kitchen_queue_number: order.kitchen_queue_number || null
                    };
                    const qrAddonIdByName = {
                        'extra espresso shot': 'addon_extra_shot',
                        'extra shot': 'addon_extra_shot',
                        'vanilla syrup': 'addon_vanilla',
                        'caramel sauce': 'addon_caramel',
                        'whipped cream': 'addon_whipped_cream',
                        'soy milk': 'addon_soy_milk',
                        'almond milk': 'addon_almond_milk'
                    };
                    cart = order.items.map(item => ({
                        id: Number(item.product_id) || 0,
                        categoryId: Number(item.category_id) || 0,
                        name: String(item.product_name || 'Product'),
                        isDrink: Boolean(item.size || item.temperature || item.sugar_level || item.ice_level),
                        basePrice: Number(item.price) || 0,
                        sizePrice: 0,
                        addonTotal: (item.addons || []).reduce((sum, addon) => sum + (Number(addon && addon.price) || 0), 0),
                        price: Number(item.price) || 0,
                        qty: Number(item.quantity) || 1,
                        size: String(item.size || '').toLowerCase(),
                        temp: String(item.temperature || '').toLowerCase(),
                        sugar: String(item.sugar_level || ''),
                        ice: String(item.ice_level || '').toLowerCase(),
                        instructions: String(item.instructions || ''),
                        addons: normalizeAddonSelections((item.addons || []).map(addon => {
                            const rawName = String((addon && (addon.addon_name || addon.name)) || '').trim();
                            return {
                                id: qrAddonIdByName[rawName.toLowerCase()] || rawName,
                                qty: Number(addon && addon.qty) || 1
                            };
                        }))
                    }));
                    discountState = { type: 'none', promoCode: '' };
                    renderCart();
                    result.innerHTML = '<strong>Loaded ' + posEscape(order.order_number)
                        + ' into the POS order panel.</strong><div>Review the saved items and continue through the usual payment flow.</div>';
                } catch (error) {
                    result.textContent = error.message || 'Unable to load this QR order.';
                } finally {
                    button.disabled = false;
                    button.textContent = 'Load order into POS';
                }
            });
        });
    } catch (error) {
        result.textContent = error.message || 'Unable to search orders right now.';
    }
});

function updateOrderStatus(orderId, status) {
    fetch(window.location.pathname + '?action=update_status', {
        method: 'POST',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify({ order_id: orderId, status: status })
    })
    .then(r => r.json())
    .then(data => {
        if (data.success) {
            if (status === 'completed') {
                const card = document.querySelector('.queue-status-select[data-order="' + orderId + '"]').closest('.queue-card');
                if (card) card.style.opacity = '0.3';
            }
            setTimeout(fetchOrders, 300);
        }
    })
    .catch(() => {});
}

/* ── Order History ── */
function fetchOrderHistory() {
    fetch(window.location.pathname + '?action=get_order_history')
        .then(r => r.json())
        .then(data => {
            if (!data.success) return;
            renderOrderHistory(data.orders);
        })
        .catch(() => {});
}

function formatCustomizations(item) {
    const parts = [];
    if (item.size) parts.push(item.size);
    if (item.temperature) parts.push(item.temperature);
    if (item.sugar_level && item.sugar_level !== 'regular') parts.push('Sugar: ' + item.sugar_level);
    if (item.ice_level && item.ice_level !== 'regular') parts.push('Ice: ' + item.ice_level);
    if (item.instructions) parts.push('Note: ' + item.instructions);
    return parts.length ? parts.join(' &middot; ') : '';
}

function renderOrderHistory(orders) {
    const container = document.getElementById('orderHistoryList');
    if (!orders.length) {
        container.innerHTML = '<div class="queue-empty"><i class="bi bi-clock-history"></i><p>No order history</p></div>';
        return;
    }
    let html = '';
    orders.forEach(o => {
        const items = o.items || [];
        const grandTotal = parseFloat(o.total_amount || 0).toFixed(2);
        const dt = o.created_at || '';
        const pmt = o.payment_method || '—';
        const rec = o.receipt_number || '—';
        const cashier = o.cashier_name || 'Unknown';
        const customer = o.customer_name || 'Walk-in';
        const kitchenQueueNumber = o.kitchen_queue_number || ('KQ-' + String(o.order_id).padStart(3, '0'));

        let itemsHtml = '';
        items.forEach(item => {
            const qty = item.quantity || 1;
            const price = parseFloat(item.price || 0).toFixed(2);
            const cust = formatCustomizations(item);
            const addons = item.addons || [];
            let addonHtml = '';
            addons.forEach(a => {
                addonHtml += '<span class="hist-addon-tag">' + a.addon_name + ' (+₱' + parseFloat(a.price || 0).toFixed(2) + ')</span>';
            });

            itemsHtml += '<div class="hist-item">'
                + '<div class="hist-item-top">'
                + '<span class="hist-item-name">' + (item.product_name || 'Product') + ' <span class="hist-item-qty">x' + qty + '</span></span>'
                + '<span class="hist-item-price">₱' + (qty * price).toFixed(2) + '</span>'
                + '</div>';
            if (cust) {
                itemsHtml += '<div class="hist-item-cust">' + cust + '</div>';
            }
            if (addonHtml) {
                itemsHtml += '<div class="hist-item-addons">' + addonHtml + '</div>';
            }
            itemsHtml += '</div>';
        });

        html += '<div class="hist-card" onclick="toggleHistCollapse(this)">'
            + '<div class="hist-header">'
            + '<div>'
            + '<span class="hist-order-num">#' + o.order_id + '</span>'
            + '<span class="hist-queue-num">' + posEscape(kitchenQueueNumber) + '</span>'
            + '<span class="hist-receipt">' + rec + '</span>'
            + '</div>'
            + '<span class="hist-expand-icon"><i class="bi bi-chevron-down"></i></span>'
            + '</div>'
            + '<div class="hist-meta">'
            + '<span>' + (o.order_number ? 'QR · Online Order: ' + posEscape(o.order_number) : 'POS order') + '</span>'
            + '<span><i class="bi bi-person me-1"></i>' + customer + '</span>'
            + '<span><i class="bi bi-person-badge me-1"></i>' + cashier + '</span>'
            + '<span><i class="bi bi-credit-card me-1"></i>' + pmt + '</span>'
            + '</div>'
            + '<div class="hist-collapse">'
            + '<div class="hist-time"><i class="bi bi-clock me-1"></i>' + dt + '</div>'
            + '<div class="hist-items">' + itemsHtml + '</div>'
            + '<div class="hist-footer">'
            + '<span class="hist-pmt-status">Paid</span>'
            + '<span class="hist-total">₱' + grandTotal + '</span>'
            + '</div>'
            + '</div>'
            + '</div>';
    });
    container.innerHTML = html;
}

function toggleHistCollapse(card) {
    card.classList.toggle('hist-expanded');
    const icon = card.querySelector('.hist-expand-icon i');
    if (card.classList.contains('hist-expanded')) {
        icon.className = 'bi bi-chevron-up';
    } else {
        icon.className = 'bi bi-chevron-down';
    }
}
</script>

<?php if ($mayaReturnNotice !== null): ?>
<script>
(() => {
    const result = <?php echo json_encode($mayaReturnNotice, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT); ?>;
    window.history.replaceState({}, document.title, 'pos.php');
    if (!result.success) {
        window.alert(result.message);
        return;
    }

    setSuccessOnlineOrder(result.order_number || '');
    document.getElementById('sReceipt').textContent = result.receipt_number;
    document.getElementById('sKitchenQueue').textContent = result.kitchen_queue_number || '—';
    document.getElementById('sDate').textContent = new Date().toLocaleString('en-PH');
    document.getElementById('sTotal').textContent = formatMoney(result.total);
    showReceiptPreview(result.order_id);
    new bootstrap.Modal(document.getElementById('successModal')).show();
})();
</script>
<?php endif; ?>

<script>
window.__POS_POUR_ITEMS__ = <?php echo json_encode($posPourProducts, JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT); ?>;
</script>
<script src="<?= BASE_URL ?>/assets/pos-ui/pos-pour.js?v=<?= filemtime(__DIR__ . '/../../assets/pos-ui/pos-pour.js') ?>" defer></script>
<script>
window.addEventListener('load', function () {
    const picker = document.getElementById('pos-pour-root');
    if (!picker) return;
    let pastryExitTimer = null;

    const muffinArtwork = `
        <svg class="pos-pastry-illustration pos-muffin-illustration" viewBox="0 0 360 400" role="img" aria-label="Animated blueberry muffin in a paper baking cup">
            <defs>
                <linearGradient id="posMuffinTop" x1="0" y1="0" x2="0.8" y2="1">
                    <stop offset="0" stop-color="#f6c982"/>
                    <stop offset="0.58" stop-color="#d99145"/>
                    <stop offset="1" stop-color="#a95c2d"/>
                </linearGradient>
                <linearGradient id="posMuffinWrapper" x1="0" y1="0" x2="1" y2="1">
                    <stop offset="0" stop-color="#fff0d2"/>
                    <stop offset="0.52" stop-color="#d9b786"/>
                    <stop offset="1" stop-color="#b88757"/>
                </linearGradient>
                <radialGradient id="posBlueberry">
                    <stop offset="0" stop-color="#9b8bd0"/>
                    <stop offset="0.45" stop-color="#51477e"/>
                    <stop offset="1" stop-color="#292443"/>
                </radialGradient>
                <filter id="posMuffinShadow" x="-30%" y="-30%" width="160%" height="180%">
                    <feGaussianBlur stdDeviation="11"/>
                </filter>
            </defs>
            <ellipse cx="180" cy="344" rx="102" ry="17" fill="#62452e" opacity=".19" filter="url(#posMuffinShadow)"/>
            <g class="pos-muffin-cupcake">
                <path d="M92 204 Q180 224 268 204 L244 330 Q180 354 116 330 Z" fill="url(#posMuffinWrapper)" stroke="#aa8056" stroke-width="3"/>
                <path d="M111 220 L126 333 M140 224 L149 342 M169 226 L173 346 M198 224 L198 346 M226 220 L220 338 M249 214 L236 332" fill="none" stroke="#fff1d7" stroke-width="7" opacity=".7"/>
                <path d="M92 204 Q180 224 268 204 L263 229 Q180 246 97 229 Z" fill="#f3d9ae" stroke="#aa8056" stroke-width="3"/>
                <path d="M76 211 C66 193 75 172 91 160 C82 139 96 117 117 111 C121 84 145 70 169 78 C185 55 215 64 222 84 C248 77 270 95 268 119 C292 130 297 157 281 175 C289 195 275 211 256 216 C211 229 126 228 91 217 Z" fill="url(#posMuffinTop)" stroke="#a95f32" stroke-width="4"/>
                <path d="M93 177 C112 160 128 166 138 180 C149 193 166 190 176 172 C188 151 204 151 216 168 C228 186 247 184 266 165" fill="none" stroke="#ffe0a2" stroke-width="9" stroke-linecap="round" opacity=".75"/>
                <g fill="#85502f" opacity=".42">
                    <circle cx="117" cy="133" r="3"/><circle cx="148" cy="105" r="2.5"/><circle cx="198" cy="96" r="3"/>
                    <circle cx="244" cy="132" r="2.5"/><circle cx="106" cy="190" r="2.5"/><circle cx="235" cy="196" r="3"/>
                    <circle cx="160" cy="213" r="2.5"/><circle cx="203" cy="124" r="2"/>
                </g>
                <g fill="url(#posBlueberry)" stroke="#30274c" stroke-width="2">
                    <circle cx="111" cy="169" r="12"/><circle cx="150" cy="137" r="13"/><circle cx="193" cy="177" r="14"/>
                    <circle cx="237" cy="151" r="12"/><circle cx="151" cy="201" r="10"/><circle cx="258" cy="184" r="10"/>
                </g>
                <g fill="#c7b9f1" opacity=".65">
                    <circle cx="107" cy="165" r="3"/><circle cx="146" cy="133" r="3.5"/><circle cx="189" cy="173" r="4"/>
                    <circle cx="233" cy="147" r="3"/><circle cx="147" cy="198" r="2.5"/>
                </g>
            </g>
            <g class="pos-muffin-berry-drop pos-muffin-berry-drop-delay-1" fill="url(#posBlueberry)" stroke="#30274c" stroke-width="2">
                <circle cx="122" cy="66" r="10"/><path d="M118 56 Q122 51 126 56" fill="none" stroke="#d7ccad" stroke-width="2"/>
            </g>
            <g class="pos-muffin-berry-drop pos-muffin-berry-drop-delay-2" fill="url(#posBlueberry)" stroke="#30274c" stroke-width="2">
                <circle cx="210" cy="43" r="9"/><path d="M207 34 Q210 30 214 34" fill="none" stroke="#d7ccad" stroke-width="2"/>
            </g>
            <g class="pos-muffin-berry-drop" fill="url(#posBlueberry)" stroke="#30274c" stroke-width="2">
                <circle cx="268" cy="82" r="8"/><path d="M265 74 Q268 70 271 74" fill="none" stroke="#d7ccad" stroke-width="2"/>
            </g>
        </svg>`;

    const cookiesArtwork = `
        <svg class="pos-pastry-illustration pos-cookies-illustration" viewBox="0 0 360 400" role="img" aria-label="Animated golden chocolate chip cookies">
            <defs>
                <radialGradient id="posCookieDough" cx=".28" cy=".2" r=".82">
                    <stop offset="0" stop-color="#ffe5aa"/>
                    <stop offset=".52" stop-color="#eab76b"/>
                    <stop offset=".86" stop-color="#cf8744"/>
                    <stop offset="1" stop-color="#a65c31"/>
                </radialGradient>
                <linearGradient id="posCookieEdge" x1=".16" y1="0" x2=".88" y2="1">
                    <stop stop-color="#d68c49"/>
                    <stop offset=".52" stop-color="#f0bd72"/>
                    <stop offset="1" stop-color="#a9562e"/>
                </linearGradient>
                <radialGradient id="posCookieChocolate" cx=".3" cy=".22" r=".82">
                    <stop stop-color="#634033"/>
                    <stop offset=".55" stop-color="#3c2923"/>
                    <stop offset="1" stop-color="#241b19"/>
                </radialGradient>
                <filter id="posCookieShadow" x="-30%" y="-30%" width="160%" height="180%">
                    <feGaussianBlur stdDeviation="10"/>
                </filter>
            </defs>
            <ellipse cx="180" cy="320" rx="105" ry="16" fill="#62452e" opacity=".2" filter="url(#posCookieShadow)"/>
            <g class="pos-cookie-body">
                <path d="M180 79c15-2 26 9 39 11 14 2 28-5 40 4 12 9 10 24 19 34 9 10 25 14 29 28 4 14-7 26-6 39 1 14 13 27 9 41-4 14-20 20-26 32-6 12-3 28-14 37-11 9-26 5-40 10-13 5-23 18-38 17-15-1-24-14-38-17-14-3-29 5-41-3-12-8-12-24-21-35-9-10-25-14-28-28-3-14 8-26 8-40 0-14-11-28-5-41 6-13 22-17 30-28 8-11 8-27 21-34 13-7 27 1 41-2 13-3 18-22 40-25Z" fill="url(#posCookieDough)" stroke="#9e552d" stroke-width="5"/>
                <path d="M92 159c15-36 45-61 80-67M225 91c26 7 47 24 60 48M84 195c3-10 7-20 12-28" fill="none" stroke="#fff0ca" stroke-linecap="round" stroke-width="11" opacity=".55"/>
                <g fill="#a96334" opacity=".3">
                    <ellipse cx="130" cy="127" rx="9" ry="4" transform="rotate(-31 130 127)"/>
                    <ellipse cx="237" cy="130" rx="8" ry="4" transform="rotate(25 237 130)"/>
                    <ellipse cx="115" cy="246" rx="10" ry="4" transform="rotate(-48 115 246)"/>
                    <ellipse cx="235" cy="263" rx="9" ry="4" transform="rotate(-22 235 263)"/>
                    <circle cx="185" cy="101" r="2"/><circle cx="278" cy="190" r="2"/>
                    <circle cx="169" cy="282" r="2"/><circle cx="91" cy="214" r="2"/>
                </g>
                <g fill="url(#posCookieChocolate)" stroke="#744932" stroke-width="1.5">
                    <path d="M125 151c5-7 14-8 20-3l4 4c5 6 3 14-2 19-6 5-15 4-20-2l-3-4c-4-4-3-10 1-14Z"/>
                    <path d="M195 126c5-7 14-8 20-3l4 4c5 6 3 14-2 19-6 5-15 4-20-2l-3-4c-4-4-3-10 1-14Z"/>
                    <path d="M251 171c5-7 14-8 20-3l4 4c5 6 3 14-2 19-6 5-15 4-20-2l-3-4c-4-4-3-10 1-14Z"/>
                    <path d="M159 198c5-7 14-8 20-3l4 4c5 6 3 14-2 19-6 5-15 4-20-2l-3-4c-4-4-3-10 1-14Z"/>
                    <path d="M105 211c4-6 12-7 17-2l4 4c4 5 3 12-2 16-5 5-12 4-17-1l-3-3c-4-4-3-10 1-14Z"/>
                    <path d="M215 232c5-7 14-8 20-3l4 4c5 6 3 14-2 19-6 5-15 4-20-2l-3-4c-4-4-3-10 1-14Z"/>
                    <path d="M145 260c4-6 12-7 17-2l4 4c4 5 3 12-2 16-5 5-12 4-17-1l-3-3c-4-4-3-10 1-14Z"/>
                    <path d="M190 174c3-5 9-6 13-2l3 3c4 4 3 9-1 13-4 3-9 3-13-1l-2-3c-3-3-3-7 0-10Z"/>
                </g>
                <g class="pos-cookie-chip-shine" fill="#c18a61" opacity=".5">
                    <ellipse cx="128" cy="153" rx="4" ry="2" transform="rotate(-35 128 153)"/>
                    <ellipse cx="198" cy="128" rx="4" ry="2" transform="rotate(-35 198 128)"/>
                    <ellipse cx="254" cy="173" rx="4" ry="2" transform="rotate(-35 254 173)"/>
                    <ellipse cx="162" cy="200" rx="4" ry="2" transform="rotate(-35 162 200)"/>
                    <ellipse cx="218" cy="234" rx="4" ry="2" transform="rotate(-35 218 234)"/>
                </g>
                <path d="M83 205c1 43 26 79 63 94" fill="none" stroke="#fff0ca" stroke-linecap="round" stroke-width="7" opacity=".35"/>
            </g>
            <g class="pos-cookie-crumb-drop pos-cookie-crumb-delay-1" fill="#e9b86e">
                <circle cx="110" cy="66" r="5"/><path d="m105 61 5-7 4 7-4 4z" fill="#d28a48"/>
            </g>
            <g class="pos-cookie-crumb-drop pos-cookie-crumb-delay-2" fill="#e9b86e">
                <circle cx="233" cy="57" r="4"/><path d="m229 53 5-6 3 7-4 3z" fill="#d28a48"/>
            </g>
            <g class="pos-cookie-crumb-drop" fill="#e9b86e">
                <circle cx="278" cy="91" r="4"/><path d="m274 87 5-6 3 7-4 3z" fill="#d28a48"/>
            </g>
        </svg>`;

    const cheesecakeArtwork = `
        <svg class="pos-pastry-illustration pos-cheesecake-illustration" viewBox="0 0 360 400" role="img" aria-label="Animated slice of strawberry cheesecake">
            <defs>
                <linearGradient id="posCheesecakeFilling" x1="86" y1="150" x2="263" y2="310" gradientUnits="userSpaceOnUse">
                    <stop stop-color="#fff5d8"/>
                    <stop offset=".52" stop-color="#f0d7a2"/>
                    <stop offset="1" stop-color="#d8b576"/>
                </linearGradient>
                <linearGradient id="posCheesecakeCrust" x1="95" y1="260" x2="270" y2="330" gradientUnits="userSpaceOnUse">
                    <stop stop-color="#a86639"/>
                    <stop offset=".48" stop-color="#e0a45f"/>
                    <stop offset="1" stop-color="#94532f"/>
                </linearGradient>
                <linearGradient id="posCheesecakeSauce" x1="168" y1="86" x2="229" y2="171" gradientUnits="userSpaceOnUse">
                    <stop stop-color="#f46a59"/>
                    <stop offset="1" stop-color="#a92734"/>
                </linearGradient>
                <filter id="posCheesecakeShadow" x="-30%" y="-30%" width="160%" height="180%">
                    <feGaussianBlur stdDeviation="10"/>
                </filter>
            </defs>
            <ellipse cx="180" cy="337" rx="102" ry="15" fill="#62452e" opacity=".19" filter="url(#posCheesecakeShadow)"/>
            <g class="pos-cheesecake-body" stroke-linejoin="round">
                <path d="m75 196 172-68 44 131-176 71L75 196Z" fill="url(#posCheesecakeFilling)" stroke="#a87b4e" stroke-width="4"/>
                <path d="m75 196 172-68 44 24-174 70-42-26Z" fill="#fff5dd" stroke="#a87b4e" stroke-width="4"/>
                <path d="m115 306 176-71v31l-176 72v-32Z" fill="url(#posCheesecakeCrust)" stroke="#915732" stroke-width="4"/>
                <path d="m76 198 41 25-2 82-39-107Z" fill="#e2c48e" opacity=".62"/>
                <path d="M99 193c29-9 58-22 87-33 21-9 41-17 59-22" fill="none" stroke="#fffdf3" stroke-linecap="round" stroke-width="9" opacity=".82"/>
                <path d="m127 248 4 25m29-37 4 24m29-36 4 23m29-35 4 24m28-35 4 23" fill="none" stroke="#c49b63" stroke-linecap="round" stroke-width="3" opacity=".42"/>
                <path d="m130 320 24 8m20-26 24 9m18-27 24 8m19-27 24 8" fill="none" stroke="#f1bf79" stroke-linecap="round" stroke-width="3" opacity=".78"/>
                <path d="M157 164c8-17 18-31 31-37 12-6 24-3 30 7 6 9 5 20-1 33l-9 18-50 20c-11-10-11-26-1-41Z" fill="url(#posCheesecakeSauce)" stroke="#942d36" stroke-width="3"/>
                <path d="M172 158c8-14 17-22 27-22 8 0 13 6 13 14 0 9-6 19-14 28l-28 11c-5-9-4-20 2-31Z" fill="#fa8064"/>
                <path d="M190 136c-7-8-7-16-1-20 6 1 10 5 12 12 4-7 10-10 17-8 0 9-6 15-17 19" fill="#66824b" stroke="#4d693d" stroke-width="3"/>
                <path class="pos-cheesecake-glaze" d="M110 188c28-9 56-21 81-31" fill="none" stroke="#fff" stroke-linecap="round" stroke-width="4" opacity=".52"/>
                <circle cx="185" cy="163" r="3" fill="#ffe2a3"/>
                <circle cx="208" cy="154" r="2.5" fill="#ffe2a3"/>
                <circle cx="197" cy="175" r="2" fill="#ffe2a3"/>
            </g>
        </svg>`;

    const getSelectedProductName = function () {
        const selectedName = picker.querySelector('.pos-pour-actions-name')?.textContent?.trim();
        if (selectedName) return selectedName;

        const selectedProduct = picker.querySelector('[role="radio"][aria-checked="true"]');
        return selectedProduct?.textContent?.trim() ?? '';
    };

    const getSelectedPastryType = function () {
        const selectedName = getSelectedProductName();
        if (/blueberry[\s_-]*muffin/i.test(selectedName)) return 'muffin';
        if (/\bcookies\b/i.test(selectedName) && !/cookies\s*&\s*cream/i.test(selectedName)) return 'cookies';
        if (/\bcheesecake\b/i.test(selectedName)) return 'cheesecake';
        return null;
    };

    const artworkByPastry = {
        muffin: muffinArtwork,
        cookies: cookiesArtwork,
        cheesecake: cheesecakeArtwork
    };

    const updatePastryArtwork = function () {
        const preview = picker.querySelector('[class*="aspect-"]');
        if (!preview) return;

        const selectedPastry = getSelectedPastryType();
        let artwork = preview.querySelector('.pos-pastry-illustration');

        if (artwork?.dataset.pastry === selectedPastry) {
            window.clearTimeout(pastryExitTimer);
            pastryExitTimer = null;
            artwork.classList.remove('pos-pastry-exiting');
            preview.classList.add('pos-pour-pastry-scene');
            return;
        }

        if (artwork) {
            if (!artwork.classList.contains('pos-pastry-exiting')) {
                artwork.classList.add('pos-pastry-exiting');
                window.clearTimeout(pastryExitTimer);
                pastryExitTimer = window.setTimeout(function () {
                    if (artwork.isConnected) artwork.remove();
                    const latestPastry = getSelectedPastryType();
                    if (latestPastry) {
                        preview.insertAdjacentHTML('beforeend', artworkByPastry[latestPastry]);
                        const nextArtwork = preview.querySelector('.pos-pastry-illustration');
                        if (nextArtwork) nextArtwork.dataset.pastry = latestPastry;
                        preview.classList.add('pos-pour-pastry-scene');
                    } else {
                        preview.classList.remove('pos-pour-pastry-scene');
                    }
                    pastryExitTimer = null;
                }, 650);
            }
            return;
        }

        if (selectedPastry) {
            preview.insertAdjacentHTML('beforeend', artworkByPastry[selectedPastry]);
            artwork = preview.querySelector('.pos-pastry-illustration');
            if (artwork) artwork.dataset.pastry = selectedPastry;
            preview.classList.add('pos-pour-pastry-scene');
        } else {
            preview.classList.remove('pos-pour-pastry-scene');
        }
    };

    updatePastryArtwork();
    new MutationObserver(updatePastryArtwork).observe(picker, {
        attributes: true,
        attributeFilter: ['aria-checked'],
        childList: true,
        characterData: true,
        subtree: true
    });

    const iceArtwork = `
        <svg class="pos-ice-illustration" viewBox="0 0 360 400" role="img" aria-label="Ice cubes dropping into an iced Americano">
            <defs>
                <linearGradient id="posIceFront" x1="0" y1="0" x2="1" y2="1">
                    <stop stop-color="#f6ffff" stop-opacity=".94"/>
                    <stop offset="1" stop-color="#a9d8e6" stop-opacity=".82"/>
                </linearGradient>
                <linearGradient id="posIceSide" x1="0" y1="0" x2="1" y2="1">
                    <stop stop-color="#d8f5fb" stop-opacity=".9"/>
                    <stop offset="1" stop-color="#79b8cb" stop-opacity=".84"/>
                </linearGradient>
            </defs>
            <g transform="translate(155 166)">
                <g class="pos-ice-cube">
                <path d="m-13-10 8-7 18 2 6 8-3 15-9 7-18-3-6-8 4-14Z" fill="url(#posIceFront)" stroke="#fff" stroke-opacity=".92" stroke-width="2"/>
                <path d="m-13-10 8-7 2 12-10 13-4-8 4-17Z" fill="#eafbff" fill-opacity=".72"/>
                <path d="m-3-5 8-9 9 7-9 9-9-7Z" fill="url(#posIceSide)" fill-opacity=".86"/>
                <path d="m-9 8 10-13 9 7-2 12-18-3Z" fill="#fff" fill-opacity=".4"/>
                </g>
            </g>
            <g transform="translate(180 157) rotate(9)">
                <g class="pos-ice-cube pos-ice-cube-delay-1">
                <path d="m-13-10 8-7 18 2 6 8-3 15-9 7-18-3-6-8 4-14Z" fill="url(#posIceFront)" stroke="#fff" stroke-opacity=".92" stroke-width="2"/>
                <path d="m-13-10 8-7 2 12-10 13-4-8 4-17Z" fill="#eafbff" fill-opacity=".72"/>
                <path d="m-3-5 8-9 9 7-9 9-9-7Z" fill="url(#posIceSide)" fill-opacity=".86"/>
                <path d="m-9 8 10-13 9 7-2 12-18-3Z" fill="#fff" fill-opacity=".4"/>
                </g>
            </g>
            <g transform="translate(205 168) rotate(-8)">
                <g class="pos-ice-cube pos-ice-cube-delay-2">
                <path d="m-13-10 8-7 18 2 6 8-3 15-9 7-18-3-6-8 4-14Z" fill="url(#posIceFront)" stroke="#fff" stroke-opacity=".92" stroke-width="2"/>
                <path d="m-13-10 8-7 2 12-10 13-4-8 4-17Z" fill="#eafbff" fill-opacity=".72"/>
                <path d="m-3-5 8-9 9 7-9 9-9-7Z" fill="url(#posIceSide)" fill-opacity=".86"/>
                <path d="m-9 8 10-13 9 7-2 12-18-3Z" fill="#fff" fill-opacity=".4"/>
                </g>
            </g>
        </svg>`;

    let activeIceProduct = false;
    let activeIceProductName = null;
    let iceDropTimer = null;

    const updateIceAnimation = function () {
        const selectedName = getSelectedProductName();
        const isIcedDrink = /^(iced\s+americano|iced\s+tea)$/i.test(selectedName);
        const preview = picker.querySelector('[class*="aspect-"]');

        if (!isIcedDrink || !preview || activeIceProductName !== selectedName) {
            if (activeIceProduct) {
                window.clearTimeout(iceDropTimer);
                iceDropTimer = null;
                activeIceProduct = false;
                preview?.querySelector('.pos-ice-illustration')?.remove();
            }
            activeIceProductName = isIcedDrink && preview ? selectedName : null;
        }

        if (!isIcedDrink || !preview) {
            return;
        }

        if (activeIceProduct) return;

        activeIceProduct = true;
        iceDropTimer = window.setTimeout(function () {
            if (
                /^(iced\s+americano|iced\s+tea)$/i.test(getSelectedProductName()) &&
                getSelectedProductName() === activeIceProductName &&
                !preview.querySelector('.pos-ice-illustration')
            ) {
                preview.insertAdjacentHTML('beforeend', iceArtwork);
            }
            iceDropTimer = null;
        }, 4000);
    };

    updateIceAnimation();
    new MutationObserver(updateIceAnimation).observe(picker, {
        attributes: true,
        attributeFilter: ['aria-checked'],
        childList: true,
        characterData: true,
        subtree: true
    });
});
</script>

<?php require_once __DIR__ . '/../../includes/app_layout_end.php'; ?>
