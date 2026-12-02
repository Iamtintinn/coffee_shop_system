<?php
require_once __DIR__ . '/../config/session.php';
require_once __DIR__ . '/../config/constants.php';
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../config/maya.php';
require_once __DIR__ . '/../includes/customer_menu.php';
require_once __DIR__ . '/../includes/order_queue.php';

header('X-Robots-Tag: noindex, nofollow');
header('Cache-Control: no-store, private');

qrAccessRequire('Your checkout session has expired. Please scan the official Brew & Bean QR code to start a new order.');

if (empty($_SESSION['customer_order_csrf']) || !is_string($_SESSION['customer_order_csrf'])) {
    $_SESSION['customer_order_csrf'] = bin2hex(random_bytes(32));
}

if (!isset($_SESSION['customer_order_nonces']) || !is_array($_SESSION['customer_order_nonces'])) {
    $_SESSION['customer_order_nonces'] = [];
}
if (!isset($_SESSION['customer_order_submissions']) || !is_array($_SESSION['customer_order_submissions'])) {
    $_SESSION['customer_order_submissions'] = [];
}

if ($_SERVER['REQUEST_METHOD'] === 'GET' && ($_GET['action'] ?? '') === 'payment_status') {
    header('Content-Type: application/json; charset=utf-8');
    try {
        $orderId = filter_var($_GET['order_id'] ?? null, FILTER_VALIDATE_INT);
        $sessionOrderIds = array_map(
            static fn($submission): int => is_array($submission)
                ? (int) ($submission['order_id'] ?? 0)
                : (int) $submission,
            $_SESSION['customer_order_submissions']
        );
        if (!$orderId || !in_array((int) $orderId, $sessionOrderIds, true)) {
            throw new RuntimeException('Order payment status was not found.');
        }

        $stmt = $pdo->prepare("
            SELECT o.order_id, o.order_number, o.kitchen_queue_number,
                   t.transaction_id, t.amount, t.payment_method, t.payment_status,
                   t.reference_number AS payment_id, t.receipt_number
            FROM orders o
            JOIN transactions t ON t.order_id = o.order_id
            WHERE o.order_id = ? AND t.payment_method IN ('cash', 'qrph', 'maya', 'bank_payment')
            ORDER BY t.transaction_id DESC
            LIMIT 1
        ");
        $stmt->execute([(int) $orderId]);
        $payment = $stmt->fetch();
        if (!$payment || (in_array($payment['payment_method'], ['qrph', 'maya'], true) && empty($payment['payment_id']))) {
            throw new RuntimeException('Order payment status was not found.');
        }

        if ($payment['payment_status'] === 'pending' && in_array($payment['payment_method'], ['qrph', 'maya'], true)) {
            $payment['payment_status'] = refreshMayaPaymentStatus($pdo, $payment);
        }
        if ($payment['payment_status'] === 'paid') {
            $_SESSION['customer_order_confirmation_id'] = (int) $orderId;
        }

        echo json_encode([
            'success' => true,
            'payment_status' => $payment['payment_status'],
            'order_id' => (int) $orderId,
            'order_number' => (string) $payment['order_number'],
            'kitchen_queue_number' => $payment['kitchen_queue_number'],
        ], JSON_UNESCAPED_SLASHES);
    } catch (Throwable $e) {
        error_log('Customer QRPh payment status check failed: ' . $e->getMessage());
        http_response_code(400);
        echo json_encode(['success' => false, 'error' => 'Unable to verify payment status right now.']);
    }
    exit;
}

if ($_SERVER['REQUEST_METHOD'] === 'GET' && ($_GET['action'] ?? '') === 'maya_return') {
    try {
        $orderId = filter_var($_GET['order_id'] ?? null, FILTER_VALIDATE_INT);
        $returnToken = is_string($_GET['token'] ?? null) ? $_GET['token'] : '';
        if (!$orderId || !preg_match('/^[a-f0-9]{64}$/', $returnToken)) {
            throw new RuntimeException('The Maya payment return could not be matched to an order.');
        }

        $stmt = $pdo->prepare("
            SELECT o.order_id, t.transaction_id, t.amount, t.payment_status,
                   t.reference_number AS payment_id, t.receipt_number
            FROM orders o
            JOIN transactions t ON t.order_id = o.order_id
            WHERE o.order_id = ? AND t.maya_return_token_hash = ? AND t.payment_method IN ('qrph', 'maya')
            ORDER BY t.transaction_id DESC
            LIMIT 1
        ");
        $stmt->execute([(int) $orderId, hash('sha256', $returnToken)]);
        $payment = $stmt->fetch();
        if (!$payment || empty($payment['payment_id'])) {
            throw new RuntimeException('The Maya payment return could not be matched to an order.');
        }

        if ($payment['payment_status'] === 'pending') {
            refreshMayaPaymentStatus($pdo, $payment);
        }
        $_SESSION['customer_order_confirmation_id'] = (int) $orderId;
        header('Location: ' . BASE_URL . '/order/confirmation.php', true, 303);
    } catch (Throwable $e) {
        error_log('Customer Maya payment return could not be verified: ' . $e->getMessage());
        http_response_code(400);
        echo 'We could not verify the payment return. Please return to your checkout page and check the payment status.';
    }
    exit;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    header('Content-Type: application/json; charset=utf-8');

    $respond = static function (int $status, array $response): void {
        http_response_code($status);
        echo json_encode($response, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        exit;
    };

    try {
        $request = json_decode((string) file_get_contents('php://input'), true);
        if (!is_array($request)) {
            $respond(400, ['success' => false, 'error' => 'Invalid order request.']);
        }

        $csrfToken = is_string($request['csrf_token'] ?? null) ? $request['csrf_token'] : '';
        if (!hash_equals((string) $_SESSION['customer_order_csrf'], $csrfToken)) {
            $respond(403, ['success' => false, 'error' => 'Your session expired. Refresh checkout and try again.']);
        }

        $nonce = is_string($request['submission_nonce'] ?? null) ? $request['submission_nonce'] : '';
        if (!preg_match('/^[a-f0-9]{64}$/', $nonce)) {
            $respond(400, ['success' => false, 'error' => 'Invalid checkout session. Refresh checkout and try again.']);
        }

        $previousSubmission = $_SESSION['customer_order_submissions'][$nonce] ?? null;
        $previousOrderId = is_array($previousSubmission)
            ? (int) ($previousSubmission['order_id'] ?? 0)
            : (int) $previousSubmission;
        if ($previousOrderId > 0) {
            $_SESSION['customer_order_confirmation_id'] = $previousOrderId;
            if (is_array($previousSubmission) && in_array($previousSubmission['payment_method'] ?? '', ['qrph', 'maya'], true)) {
                $respond(200, $previousSubmission);
            }
            $respond(200, [
                'success' => true,
                'confirmation_url' => BASE_URL . '/order/confirmation.php',
            ]);
        }

        if (!isset($_SESSION['customer_order_nonces'][$nonce])) {
            $respond(409, ['success' => false, 'error' => 'This checkout session is no longer valid. Refresh checkout to try again.']);
        }

        $paymentChoice = is_string($request['payment_method'] ?? null) ? $request['payment_method'] : '';
        if (!in_array($paymentChoice, ['counter', 'bank_payment', 'qrph', 'maya'], true)) {
            $respond(422, ['success' => false, 'error' => 'Select a supported payment method.']);
        }

        $submittedItems = $request['items'] ?? null;
        if (!is_array($submittedItems) || count($submittedItems) < 1 || count($submittedItems) > 25) {
            $respond(422, ['success' => false, 'error' => 'Your cart is empty or contains too many different items.']);
        }

        $catalog = customerMenuCustomizationCatalog();
        $sizePrices = array_map(
            static fn(array $sizeOption): float => (float) $sizeOption['price'],
            $catalog['sizes']
        );
        $temperatures = array_keys($catalog['temperatures']);
        $sugarLevels = $catalog['sugar_levels'];
        $iceLevels = array_keys($catalog['ice_levels']);
        $addonCatalog = $catalog['addons'];
        $items = [];
        $subtotal = 0.0;

        $pdo->beginTransaction();
        $productLookup = $pdo->prepare("
            SELECT p.product_id, p.name, p.price, p.status,
                   COALESCE(NULLIF(c.name, ''), 'Other') AS category_name
            FROM products p
            LEFT JOIN categories c ON c.category_id = p.category_id
            WHERE p.product_id = ?
            LIMIT 1
            FOR UPDATE
        ");

        foreach ($submittedItems as $submittedItem) {
            if (!is_array($submittedItem)) {
                throw new DomainException('A cart item is invalid. Review your cart and try again.');
            }

            $productId = filter_var($submittedItem['id'] ?? null, FILTER_VALIDATE_INT);
            $quantity = filter_var($submittedItem['qty'] ?? null, FILTER_VALIDATE_INT);
            if ($productId === false || $productId < 1 || $quantity === false || $quantity < 1 || $quantity > 50) {
                throw new DomainException('A cart item has an invalid product or quantity.');
            }

            $productLookup->execute([$productId]);
            $product = $productLookup->fetch();
            if (!$product || $product['status'] !== 'available') {
                throw new DomainException('A selected item is no longer available. Update your cart and try again.');
            }

            $isDrink = isCustomerMenuDrink((string) $product['category_name']);
            $size = null;
            $temperature = null;
            $sugar = null;
            $ice = null;
            $sizePrice = 0.0;
            $selectedAddons = [];
            $addonTotal = 0.0;

            if ($isDrink) {
                $size = is_string($submittedItem['size'] ?? null) ? strtolower($submittedItem['size']) : '';
                $temperature = is_string($submittedItem['temperature'] ?? null) ? strtolower($submittedItem['temperature']) : '';
                $sugar = is_string($submittedItem['sugar'] ?? null) ? $submittedItem['sugar'] : '';
                $ice = is_string($submittedItem['ice'] ?? null) ? strtolower($submittedItem['ice']) : '';
                if (!isset($sizePrices[$size]) || !in_array($temperature, $temperatures, true)
                    || !in_array($sugar, $sugarLevels, true) || !in_array($ice, $iceLevels, true)) {
                    throw new DomainException('A drink variation is invalid. Update your cart and try again.');
                }
                $sizePrice = $sizePrices[$size];

                $rawAddons = $submittedItem['addons'] ?? ($submittedItem['addon_ids'] ?? []);
                if (!is_array($rawAddons)) {
                    throw new DomainException('A drink add-on selection is invalid. Update your cart and try again.');
                }
                $addonCounts = [];
                foreach ($rawAddons as $rawAddon) {
                    if (is_array($rawAddon)) {
                        $addonId = $rawAddon['id'] ?? '';
                        $addonQty = filter_var($rawAddon['qty'] ?? 0, FILTER_VALIDATE_INT);
                    } else {
                        $addonId = $rawAddon;
                        $addonQty = 1;
                    }
                    if (!is_string($addonId) || !isset($addonCatalog[$addonId]) || $addonQty === false || $addonQty < 0 || $addonQty > 99) {
                        throw new DomainException('A drink add-on selection is invalid. Update your cart and try again.');
                    }
                    if ($addonQty === 0) {
                        continue;
                    }
                    $addonCounts[$addonId] = min(99, ($addonCounts[$addonId] ?? 0) + $addonQty);
                }
                foreach ($addonCounts as $addonId => $addonQty) {
                    $selectedAddons[] = ['id' => $addonId, 'qty' => $addonQty];
                    $addonTotal += (float) $addonCatalog[$addonId]['price'] * $addonQty;
                }
            }

            $instructions = is_scalar($submittedItem['instructions'] ?? null)
                ? substr(trim((string) $submittedItem['instructions']), 0, 1000)
                : '';

            $unitPrice = round((float) $product['price'] + $sizePrice + $addonTotal, 2);
            $subtotal += $unitPrice * $quantity;
            $items[] = [
                'product_id' => (int) $product['product_id'],
                'product_name' => (string) $product['name'],
                'quantity' => $quantity,
                'price' => $unitPrice,
                'size' => $size,
                'temperature' => $temperature,
                'sugar_level' => $sugar,
                'ice_level' => $ice,
                'instructions' => $instructions !== '' ? $instructions : null,
                'addons' => $selectedAddons,
            ];
        }

        $subtotal = round($subtotal, 2);
        $insertOrder = $pdo->prepare("
            INSERT INTO orders (customer_name, customer_phone, order_notes, customer_id, user_id, total_amount, status, created_at)
            VALUES ('Walk-in Customer', NULL, NULL, NULL, NULL, ?, 'pending', NOW())
        ");
        $insertOrder->execute([$subtotal]);
        $orderId = (int) $pdo->lastInsertId();
        $orderNumber = 'ONL-' . str_pad((string) $orderId, 5, '0', STR_PAD_LEFT);
        $updateOrderNumber = $pdo->prepare('UPDATE orders SET order_number = ? WHERE order_id = ?');
        $updateOrderNumber->execute([$orderNumber, $orderId]);

        $insertItem = $pdo->prepare("
            INSERT INTO order_items (order_id, product_id, product_name, quantity, price, size, temperature, sugar_level, ice_level, instructions)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
        ");
        $insertAddon = $pdo->prepare("
            INSERT INTO order_addons (order_item_id, addon_name, price)
            VALUES (?, ?, ?)
        ");
        foreach ($items as $item) {
            $insertItem->execute([
                $orderId,
                $item['product_id'],
                $item['product_name'],
                $item['quantity'],
                $item['price'],
                $item['size'],
                $item['temperature'],
                $item['sugar_level'],
                $item['ice_level'],
                $item['instructions'],
            ]);
            $orderItemId = (int) $pdo->lastInsertId();
            foreach ($item['addons'] as $addonSelection) {
                $addonMeta = $addonCatalog[$addonSelection['id']] ?? null;
                if (!$addonMeta) {
                    continue;
                }
                for ($addonIndex = 0; $addonIndex < $addonSelection['qty']; $addonIndex++) {
                    $insertAddon->execute([
                        $orderItemId,
                        $addonMeta['db_name'],
                        (float) $addonMeta['price'],
                    ]);
                }
            }
        }

        $paymentMethod = $paymentChoice;
        if ($paymentMethod === 'counter') {
            $paymentMethod = 'cash';
        }
        $isTemporaryBankPayment = $paymentMethod === 'bank_payment';
        $paymentStatus = $isTemporaryBankPayment ? 'paid' : 'pending';
        $receiptNumber = $orderNumber;
        $paymentId = $isTemporaryBankPayment ? 'TEMP-MANUAL-BANK-' . $orderNumber : null;
        $qrCodeBody = null;
        $paymentUrl = null;
        $returnTokenHash = null;

        if (in_array($paymentMethod, ['qrph', 'maya'], true)) {
            $returnToken = bin2hex(random_bytes(32));
            $returnTokenHash = hash('sha256', $returnToken);
            $returnUrl = BASE_URL . '/order/checkout.php?action=maya_return&order_id='
                . rawurlencode((string) $orderId) . '&token=' . rawurlencode($returnToken);
            $paymentEndpoint = $paymentMethod === 'maya'
                ? '/payby/v2/paymaya/payments'
                : '/payments/v1/qr/payments';
            $payment = mayaApiRequest('POST', $paymentEndpoint, [
                'totalAmount' => [
                    'currency' => 'PHP',
                    'value' => number_format($subtotal, 2, '.', ''),
                ],
                'redirectUrl' => [
                    'success' => $returnUrl,
                    'failure' => $returnUrl,
                    'cancel' => $returnUrl,
                ],
                'requestReferenceNumber' => $orderNumber,
            ], true);

            $paymentId = trim((string) ($payment['paymentId'] ?? ''));
            $paymentUrl = trim((string) ($payment['redirectUrl'] ?? ''));
            if ($paymentId === '' || strlen($paymentId) > 50) {
                throw new RuntimeException('Maya did not return a valid payment session. Please try again.');
            }
            if ($paymentMethod === 'qrph') {
                $qrCodeBody = trim((string) ($payment['qrCodeBody'] ?? ''));
                if (
                    $qrCodeBody === ''
                    || strlen($qrCodeBody) > 2048
                    || preg_match('//u', $qrCodeBody) !== 1
                ) {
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
                error_log('Maya returned a customer payment URL outside the trusted HTTPS host policy (host: ' . ($redirectHost ?: 'missing') . ').');
                throw new RuntimeException('Maya returned an invalid QR payment address.');
            }
        }

        $insertTransaction = $pdo->prepare("
            INSERT INTO transactions (
                order_id, amount, subtotal_amount, payment_method, payment_status,
                maya_return_token_hash, reference_number, receipt_number
            ) VALUES (?, ?, ?, ?, ?, ?, ?, ?)
        ");
        $insertTransaction->execute([
            $orderId,
            $subtotal,
            $subtotal,
            $paymentMethod,
            $paymentStatus,
            $returnTokenHash,
            $paymentId,
            $receiptNumber,
        ]);

        $kitchenQueueNumber = $isTemporaryBankPayment
            ? assignKitchenQueueNumber($pdo, $orderId)
            : null;

        $pdo->commit();
        $_SESSION['customer_order_confirmation_id'] = $orderId;
        $submission = [
            'success' => true,
            'order_id' => $orderId,
            'order_number' => $orderNumber,
            'payment_method' => $paymentMethod,
            'payment_status' => $paymentStatus,
            'kitchen_queue_number' => $kitchenQueueNumber,
        ];
        if (in_array($paymentMethod, ['qrph', 'maya'], true)) {
            $submission['payment_pending'] = true;
            $submission['payment_url'] = $paymentUrl;
            $submission['receipt_number'] = $receiptNumber;
            $submission['total'] = $subtotal;
            if ($paymentMethod === 'qrph') {
                $submission['qr_code_body'] = $qrCodeBody;
            }
        } else {
            $submission['confirmation_url'] = BASE_URL . '/order/confirmation.php';
        }
        $_SESSION['customer_order_submissions'][$nonce] = $submission;
        $_SESSION['customer_order_submissions'] = array_slice($_SESSION['customer_order_submissions'], -10, null, true);

        $respond(201, $submission);
    } catch (DomainException $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        $respond(422, ['success' => false, 'error' => $e->getMessage()]);
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        error_log('Customer order placement failed: ' . $e->getMessage());
        $respond(500, ['success' => false, 'error' => 'We could not place your order right now. Please try again.']);
    }
}

$submissionNonce = bin2hex(random_bytes(32));
$_SESSION['customer_order_nonces'][$submissionNonce] = time();
$_SESSION['customer_order_nonces'] = array_slice($_SESSION['customer_order_nonces'], -10, null, true);

$cssVersion = @filemtime(__DIR__ . '/../assets/css/customer-menu.css') ?: '1';
$orderCssVersion = @filemtime(__DIR__ . '/../assets/css/customer-order.css') ?: '1';
$checkoutJsVersion = @filemtime(__DIR__ . '/../assets/js/customer-checkout.js') ?: '1';
$csrfToken = (string) $_SESSION['customer_order_csrf'];
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0, viewport-fit=cover">
    <meta name="theme-color" content="#2f1d13">
    <meta name="robots" content="noindex, nofollow">
    <title><?= htmlspecialchars(APP_NAME, ENT_QUOTES, 'UTF-8') ?> | Checkout</title>
<?php require __DIR__ . '/../includes/favicon.php'; ?>
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Outfit:wght@400;500;600;700;800&family=Playfair+Display:ital,wght@0,600;0,700;1,600&family=Plus+Jakarta+Sans:wght@400;500;600;700;800&display=swap" rel="stylesheet">
    <link rel="stylesheet" href="<?= BASE_URL ?>/assets/css/customer-menu.css?v=<?= $cssVersion ?>">
    <link rel="stylesheet" href="<?= BASE_URL ?>/assets/css/customer-order.css?v=<?= $orderCssVersion ?>">
</head>
<body class="customer-checkout-page">
    <main class="customer-order-page">
        <a class="customer-back-link" href="<?= BASE_URL ?>/order/">&larr; Back to menu</a>
        <header class="customer-order-page-heading">
            <span class="customer-order-kicker">Almost yours</span>
            <h1>Checkout</h1>
            <p>Review your order and choose how you would like to pay.</p>
        </header>

        <div class="customer-checkout-layout">
            <form class="customer-checkout-card" id="checkoutForm" novalidate>
                <input type="hidden" id="csrfToken" value="<?= htmlspecialchars($csrfToken, ENT_QUOTES, 'UTF-8') ?>">
                <input type="hidden" id="submissionNonce" value="<?= htmlspecialchars($submissionNonce, ENT_QUOTES, 'UTF-8') ?>">

                <section class="customer-checkout-summary customer-checkout-summary-inline">
                    <div class="customer-checkout-summary-head">
                        <h2>Order summary</h2>
                        <a href="<?= BASE_URL ?>/order/">Edit cart</a>
                    </div>
                    <div id="checkoutItems" class="customer-checkout-items"></div>
                    <p class="customer-checkout-empty" id="checkoutEmpty" hidden>Your cart is empty. Return to the menu to add items.</p>
                    <div class="customer-checkout-total"><span>Estimated total</span><strong id="checkoutTotal">₱0.00</strong></div>
                    <small class="customer-checkout-price-note">The final total is calculated from current product prices when you place the order.</small>
                </section>

                <section class="customer-checkout-section">
                    <h2>Payment method</h2>
                    <label class="customer-payment-choice is-selected">
                        <input type="radio" name="payment_method" value="counter" checked>
                        <span class="customer-payment-copy">
                            <strong>Pay at Counter</strong>
                            <small>Present your order number to the cashier to pay.</small>
                        </span>
                        <span class="customer-payment-state">Available</span>
                    </label>
                    <label class="customer-payment-choice">
                        <input type="radio" name="payment_method" value="bank_payment">
                        <span class="customer-payment-copy">
                            <strong>Bank Payment <small>(temporary/manual)</small></strong>
                            <small>Temporary mode records this order as paid without bank verification. Use only if your store has accepted the bank payment.</small>
                        </span>
                        <span class="customer-payment-state">Manual</span>
                    </label>
                    <label class="customer-payment-choice">
                        <input type="radio" name="payment_method" value="qrph">
                        <span class="customer-payment-copy">
                            <strong>Pay with QRPh</strong>
                            <small>Scan a Maya-generated QR code using a participating QRPh app.</small>
                        </span>
                        <span class="customer-payment-state">QRPh</span>
                    </label>
                    <label class="customer-payment-choice">
                        <input type="radio" name="payment_method" value="maya">
                        <span class="customer-payment-copy">
                            <strong>Pay with Maya</strong>
                            <small>Continue to Maya’s secure page to sign in and approve payment.</small>
                        </span>
                        <span class="customer-payment-state">Maya</span>
                    </label>
                </section>

                <p class="customer-checkout-message" id="checkoutMessage" role="alert" hidden></p>
                <button type="submit" class="customer-primary-button customer-place-order" id="placeOrderButton">Place order</button>
                <p class="customer-checkout-footnote">Bank Payment is a temporary manual mode and is not verified by a bank or payment provider. Only select it when payment has been received.</p>
            </form>
        </div>
        <dialog class="customer-order-dialog customer-qrph-dialog" id="qrphPaymentDialog" aria-labelledby="qrphDialogTitle">
            <div class="customer-order-dialog-head">
                <div>
                    <span class="customer-order-kicker">Secure QRPh payment</span>
                    <h2 id="qrphDialogTitle">Scan to pay</h2>
                </div>
            </div>
            <div class="customer-qrph-body">
                <p>Scan this QRPh code with Maya, GCash, or another participating QRPh banking or wallet app.</p>
                <div class="customer-qrph-code" id="qrphCode" aria-label="QRPh payment code"></div>
                <strong class="customer-qrph-total" id="qrphTotal">₱0.00</strong>
                <span class="customer-qrph-order" id="qrphOrderNumber"></span>
                <p class="customer-qrph-status" id="qrphStatus" role="status" aria-live="polite">Waiting for payment confirmation from Maya…</p>
                <a class="customer-primary-button customer-qrph-link" id="qrphPaymentLink" href="#" target="_blank" rel="noopener noreferrer">Open Maya payment page</a>
                <button type="button" class="customer-secondary-button customer-qrph-retry" id="qrphRetryButton" hidden>Start a new payment attempt</button>
            </div>
        </dialog>
        <footer class="customer-order-footer">&copy; <?= date('Y') ?> <?= htmlspecialchars(APP_NAME, ENT_QUOTES, 'UTF-8') ?></footer>
    </main>
    <script>
        window.customerOrderConfig = <?= json_encode([
            'baseUrl' => rtrim(BASE_URL, '/'),
            'cartStorageKey' => 'brewBeanCustomerCartV1',
            'csrfToken' => $csrfToken,
            'submissionNonce' => $submissionNonce,
            'customizationCatalog' => customerMenuCustomizationCatalog(),
        ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) ?>;
    </script>
    <script src="https://cdnjs.cloudflare.com/ajax/libs/qrcodejs/1.0.0/qrcode.min.js" integrity="sha384-3zSEDfvllQohrq0PHL1fOXJuC/jSOO34H46t6UQfobFOmxE5BpjjaIJY5F2/bMnU" crossorigin="anonymous"></script>
    <script src="<?= BASE_URL ?>/assets/js/customer-checkout.js?v=<?= $checkoutJsVersion ?>" defer></script>
</body>
</html>
