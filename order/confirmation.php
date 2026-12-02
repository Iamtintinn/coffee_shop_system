<?php
require_once __DIR__ . '/../config/session.php';
require_once __DIR__ . '/../config/constants.php';
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../includes/customer_menu.php';

header('X-Robots-Tag: noindex, nofollow');
header('Cache-Control: no-store, private');

qrAccessRequire('Your menu session has expired. Please scan the official Brew & Bean QR code to view your order.');

$order = null;
$items = [];
$confirmationOrderId = filter_var($_SESSION['customer_order_confirmation_id'] ?? null, FILTER_VALIDATE_INT);

if ($confirmationOrderId !== false && $confirmationOrderId > 0) {
    $orderStmt = $pdo->prepare("
        SELECT o.order_id, o.order_number, o.kitchen_queue_number, o.customer_name, o.customer_phone, o.order_notes,
               o.total_amount, o.status, o.created_at, t.payment_method, t.payment_status
        FROM orders o
        LEFT JOIN transactions t ON t.transaction_id = (
            SELECT MAX(t2.transaction_id)
            FROM transactions t2
            WHERE t2.order_id = o.order_id
        )
        WHERE o.order_id = ?
        LIMIT 1
    ");
    $orderStmt->execute([$confirmationOrderId]);
    $order = $orderStmt->fetch() ?: null;

    if ($order) {
        $itemsStmt = $pdo->prepare("
            SELECT order_item_id, product_name, quantity, price, size, temperature, sugar_level, ice_level, instructions
            FROM order_items
            WHERE order_id = ?
            ORDER BY order_item_id ASC
        ");
        $itemsStmt->execute([$confirmationOrderId]);
        $items = $itemsStmt->fetchAll();

        $addonStmt = $pdo->prepare("
            SELECT addon_name, price
            FROM order_addons
            WHERE order_item_id = ?
            ORDER BY order_addon_id ASC
        ");
        foreach ($items as &$item) {
            $addonStmt->execute([(int) $item['order_item_id']]);
            $groupedAddons = [];
            foreach ($addonStmt->fetchAll() as $addonRow) {
                $addonName = (string) ($addonRow['addon_name'] ?? '');
                $addonPrice = (float) ($addonRow['price'] ?? 0);
                if (!isset($groupedAddons[$addonName])) {
                    $groupedAddons[$addonName] = ['name' => $addonName, 'qty' => 0, 'total' => 0.0];
                }
                $groupedAddons[$addonName]['qty']++;
                $groupedAddons[$addonName]['total'] += $addonPrice;
            }
            $item['addons'] = array_values($groupedAddons);
        }
        unset($item);
    }
}

$paymentMethod = (string) ($order['payment_method'] ?? 'cash');
$paymentStatus = (string) ($order['payment_status'] ?? 'pending');
$paymentMethodLabel = match ($paymentMethod) {
    'qrph' => 'QRPh',
    'maya' => 'Maya',
    'bank_payment' => 'Bank Payment (temporary/manual)',
    default => 'Pay at Counter',
};
$paymentStatusClass = match ($paymentStatus) {
    'paid' => 'customer-payment-paid',
    'failed' => 'customer-payment-failed',
    default => 'customer-payment-pending',
};
$cssVersion = @filemtime(__DIR__ . '/../assets/css/customer-order.css') ?: '1';
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0, viewport-fit=cover">
    <meta name="theme-color" content="#2f1d13">
    <meta name="robots" content="noindex, nofollow">
    <title><?= htmlspecialchars(APP_NAME, ENT_QUOTES, 'UTF-8') ?> | Order confirmation</title>
<?php require __DIR__ . '/../includes/favicon.php'; ?>
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Outfit:wght@400;500;600;700;800&family=Playfair+Display:ital,wght@0,600;0,700;1,600&family=Plus+Jakarta+Sans:wght@400;500;600;700;800&display=swap" rel="stylesheet">
    <link rel="stylesheet" href="<?= BASE_URL ?>/assets/css/customer-menu.css?v=<?= @filemtime(__DIR__ . '/../assets/css/customer-menu.css') ?: '1' ?>">
    <link rel="stylesheet" href="<?= BASE_URL ?>/assets/css/customer-order.css?v=<?= $cssVersion ?>">
</head>
<body class="customer-checkout-page">
    <main class="customer-order-page">
        <?php if ($order): ?>
            <section class="customer-confirmation-card" data-order-id="<?= (int) $order['order_id'] ?>" data-payment-method="<?= htmlspecialchars($paymentMethod, ENT_QUOTES, 'UTF-8') ?>" data-payment-status="<?= htmlspecialchars($paymentStatus, ENT_QUOTES, 'UTF-8') ?>">
                <div class="customer-confirmation-mark" aria-hidden="true">
                    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M20 6 9 17l-5-5"/></svg>
                </div>
                <span class="customer-order-kicker">Order received</span>
                <h1><?= $order['customer_name'] === 'Walk-in Customer'
                    ? 'Thank you for ordering.'
                    : 'Thank you, ' . htmlspecialchars((string) $order['customer_name'], ENT_QUOTES, 'UTF-8') . '.' ?></h1>
                <p class="customer-confirmation-intro"><?= $paymentMethod === 'bank_payment'
                    ? 'Your order has been recorded using temporary manual bank-payment mode.'
                    : (in_array($paymentMethod, ['qrph', 'maya'], true)
                        ? ($paymentStatus === 'paid'
                            ? 'Your online payment has been confirmed and your order is recorded.'
                            : 'Your order is recorded. The online payment status is ' . htmlspecialchars($paymentStatus, ENT_QUOTES, 'UTF-8') . '.')
                        : 'Your order has been recorded. Please present this number to our cashier.') ?></p>

                <div class="customer-order-number">
                    <span>Online Order ID</span>
                    <strong><?= htmlspecialchars((string) $order['order_number'], ENT_QUOTES, 'UTF-8') ?></strong>
                </div>
                <?php if (!empty($order['kitchen_queue_number'])): ?>
                    <div class="customer-order-number customer-kitchen-queue-number">
                        <span>Kitchen Queue ID · Watch this number when your order is ready</span>
                        <strong><?= htmlspecialchars((string) $order['kitchen_queue_number'], ENT_QUOTES, 'UTF-8') ?></strong>
                    </div>
                <?php endif; ?>

                <div class="customer-confirmation-items">
                    <h2>Items ordered</h2>
                    <?php foreach ($items as $item): ?>
                        <?php
                        $options = array_filter([
                            $item['size'] ? ucfirst((string) $item['size']) : null,
                            $item['temperature'] ? ucfirst((string) $item['temperature']) : null,
                            $item['sugar_level'] ? (string) $item['sugar_level'] . ' sugar' : null,
                            $item['ice_level'] ? ucfirst((string) $item['ice_level']) . ' ice' : null,
                        ]);
                        $addonLabels = array_map(
                            static fn(array $addon): string => ($addon['qty'] > 1
                                ? $addon['name'] . ' ×' . $addon['qty']
                                : $addon['name']) . ' (+₱' . number_format((float) $addon['total'], 2) . ')',
                            $item['addons'] ?? []
                        );
                        ?>
                        <div class="customer-confirmation-item">
                            <div>
                                <strong><?= htmlspecialchars((string) $item['product_name'], ENT_QUOTES, 'UTF-8') ?></strong>
                                <?php if ($options): ?>
                                    <small><?= htmlspecialchars(implode(' · ', $options), ENT_QUOTES, 'UTF-8') ?></small>
                                <?php endif; ?>
                                <?php if ($addonLabels): ?>
                                    <small>Add-ons: <?= htmlspecialchars(implode(', ', $addonLabels), ENT_QUOTES, 'UTF-8') ?></small>
                                <?php endif; ?>
                                <?php if (!empty($item['instructions'])): ?>
                                    <small>Note: <?= htmlspecialchars((string) $item['instructions'], ENT_QUOTES, 'UTF-8') ?></small>
                                <?php endif; ?>
                                <small>Qty <?= (int) $item['quantity'] ?> × ₱<?= number_format((float) $item['price'], 2) ?></small>
                            </div>
                            <strong>₱<?= number_format((float) $item['price'] * (int) $item['quantity'], 2) ?></strong>
                        </div>
                    <?php endforeach; ?>
                </div>

                <div class="customer-confirmation-total">
                    <span>Total amount</span>
                    <strong>₱<?= number_format((float) $order['total_amount'], 2) ?></strong>
                </div>

                <div class="customer-confirmation-payment">
                    <div><span>Payment method</span><strong><?= htmlspecialchars($paymentMethodLabel, ENT_QUOTES, 'UTF-8') ?></strong></div>
                    <div><span>Payment status</span><strong class="<?= $paymentStatusClass ?>"><?= htmlspecialchars(ucfirst($paymentStatus), ENT_QUOTES, 'UTF-8') ?></strong></div>
                </div>

                <?php if ($paymentMethod === 'bank_payment'): ?>
                    <p class="customer-counter-instruction">Temporary/manual mode records this payment as paid without bank verification. Your Online Order ID and assigned Kitchen Queue ID are shown above; watch for the Kitchen Queue ID when your order is ready.</p>
                <?php elseif (in_array($paymentMethod, ['qrph', 'maya'], true) && $paymentStatus === 'paid'): ?>
                    <p class="customer-counter-instruction"><?= !empty($order['kitchen_queue_number'])
                        ? 'Payment confirmed. Watch for your Kitchen Queue ID above when your order is ready.'
                        : 'Your online payment is confirmed. Your kitchen queue number will appear here once assigned.' ?></p>
                <?php elseif (in_array($paymentMethod, ['qrph', 'maya'], true) && $paymentStatus === 'failed'): ?>
                    <p class="customer-counter-instruction">The <?= $paymentMethod === 'maya' ? 'Maya' : 'QRPh' ?> payment was not completed. Please place a new order to try again.</p>
                <?php elseif (in_array($paymentMethod, ['qrph', 'maya'], true)): ?>
                    <p class="customer-counter-instruction">Your online payment is still being verified. The order will be sent to the kitchen only after payment is confirmed.</p>
                <?php else: ?>
                    <p class="customer-counter-instruction">Your order is not sent to the kitchen until your payment is received. Show your Online Order ID to the cashier. After payment, this page will show the Kitchen Queue ID to watch.</p>
                <?php endif; ?>
                <?php if (!empty($order['order_notes'])): ?>
                    <p class="customer-confirmation-note"><strong>Your note:</strong> <?= nl2br(htmlspecialchars((string) $order['order_notes'], ENT_QUOTES, 'UTF-8')) ?></p>
                <?php endif; ?>
                <a class="customer-primary-button customer-confirmation-button" href="<?= BASE_URL ?>/order/">Back to menu</a>
            </section>
        <?php else: ?>
            <section class="customer-confirmation-card customer-confirmation-empty">
                <span class="customer-order-kicker">Order confirmation</span>
                <h1>No recent order found</h1>
                <p>Place an order from the menu to see your confirmation details here.</p>
                <a class="customer-primary-button customer-confirmation-button" href="<?= BASE_URL ?>/order/">Browse the menu</a>
            </section>
        <?php endif; ?>
        <footer class="customer-order-footer">&copy; <?= date('Y') ?> <?= htmlspecialchars(APP_NAME, ENT_QUOTES, 'UTF-8') ?></footer>
    </main>
<?php if ($order && $paymentStatus === 'pending'): ?>
<script>
(() => {
    const card = document.querySelector('.customer-confirmation-card[data-order-id]');
    if (!card) return;
    const orderId = Number(card.dataset.orderId);
    const statusUrl = <?= json_encode(BASE_URL . '/order/checkout.php?action=payment_status&order_id=', JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?> + encodeURIComponent(orderId);
    const poll = async () => {
        try {
            const response = await fetch(statusUrl, { credentials: 'same-origin', headers: { Accept: 'application/json' } });
            const result = await response.json();
            if (response.ok && result.success && result.payment_status !== 'pending') {
                window.location.reload();
                return;
            }
        } catch (error) {
            console.error('Unable to refresh order payment status.', error);
        }
        window.setTimeout(poll, 5000);
    };
    window.setTimeout(poll, 5000);
})();
</script>
<?php endif; ?>
</body>
</html>
