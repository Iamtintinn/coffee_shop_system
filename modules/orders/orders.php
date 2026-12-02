<?php
require_once __DIR__ . '/../../config/session.php';
require_once __DIR__ . '/../../config/constants.php';
require_once __DIR__ . '/../../config/database.php';
require_once __DIR__ . '/../../includes/functions.php';
require_once __DIR__ . '/../../includes/auth.php';
require_once __DIR__ . '/../../includes/order_queue.php';
requireLogin();

$orderPaymentCsrf = $_SESSION['order_payment_csrf'] ?? '';
if (!is_string($orderPaymentCsrf) || strlen($orderPaymentCsrf) !== 64) {
    $orderPaymentCsrf = bin2hex(random_bytes(32));
    $_SESSION['order_payment_csrf'] = $orderPaymentCsrf;
}

$orderStatusOptions = [
    'pending' => 'Pending',
    'preparing' => 'Preparing',
    'ready' => 'Ready',
    'completed' => 'Completed',
    'cancelled' => 'Cancelled',
];

$paymentOptions = [
    'cash' => 'Cash',
    'card' => 'Card',
    'gcash' => 'GCash (legacy)',
    'qrph' => 'QRPh',
    'maya' => 'Maya',
    'bank_payment' => 'Bank Payment (temporary/manual)',
];

if (($_GET['action'] ?? '') === 'confirm_counter_payment' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    header('Content-Type: application/json; charset=utf-8');
    $request = json_decode((string) file_get_contents('php://input'), true);
    $csrfToken = is_array($request) && is_string($request['csrf_token'] ?? null) ? $request['csrf_token'] : '';
    $orderId = is_array($request) ? filter_var($request['order_id'] ?? null, FILTER_VALIDATE_INT) : false;

    if (!in_array((string) ($_SESSION['role'] ?? ''), ['admin', 'manager', 'cashier'], true)) {
        http_response_code(403);
        echo json_encode(['success' => false, 'error' => 'You are not allowed to confirm counter payments.']);
        exit;
    }
    if (!hash_equals($orderPaymentCsrf, $csrfToken) || $orderId === false || $orderId < 1) {
        http_response_code(400);
        echo json_encode(['success' => false, 'error' => 'Invalid payment confirmation request. Refresh the Orders page and try again.']);
        exit;
    }

    try {
        $pdo->beginTransaction();
        $orderStmt = $pdo->prepare("SELECT order_number, status FROM orders WHERE order_id = ? AND order_number IS NOT NULL FOR UPDATE");
        $orderStmt->execute([$orderId]);
        $customerOrder = $orderStmt->fetch();
        $orderNumber = $customerOrder['order_number'] ?? false;
        $transactionStmt = $pdo->prepare("
            SELECT transaction_id, amount, payment_method, payment_status
            FROM transactions
            WHERE order_id = ?
            ORDER BY transaction_id DESC
            LIMIT 1
            FOR UPDATE
        ");
        $transactionStmt->execute([$orderId]);
        $transaction = $transactionStmt->fetch();

        if ($orderNumber === false || !$customerOrder || $customerOrder['status'] !== 'pending'
            || !$transaction || $transaction['payment_method'] !== 'cash' || $transaction['payment_status'] !== 'pending') {
            throw new DomainException('This customer order is not awaiting counter payment.');
        }

        $updatePayment = $pdo->prepare("
            UPDATE transactions
            SET payment_status = 'paid', cash_received = amount, change_due = 0, reference_number = ?
            WHERE transaction_id = ? AND payment_status = 'pending'
        ");
        $updatePayment->execute([$orderNumber, $transaction['transaction_id']]);
        if ($updatePayment->rowCount() !== 1) {
            throw new DomainException('This payment has already been processed.');
        }
        $queueNumber = assignKitchenQueueNumber($pdo, (int) $orderId);
        logActivity(
            $pdo,
            (int) $_SESSION['user_id'],
            'customer_order_payment_received',
            'Confirmed counter payment for customer order ' . $orderNumber . '; kitchen queue ' . $queueNumber . '.'
        );
        $pdo->commit();
        echo json_encode(['success' => true, 'order_number' => $orderNumber, 'kitchen_queue_number' => $queueNumber]);
    } catch (DomainException $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        http_response_code(409);
        echo json_encode(['success' => false, 'error' => $e->getMessage()]);
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        error_log('Counter payment confirmation failed: ' . $e->getMessage());
        http_response_code(500);
        echo json_encode(['success' => false, 'error' => 'Unable to confirm payment right now.']);
    }
    exit;
}

function orderDisplayDate(?string $date, bool $includeTime = true): string
{
    if (empty($date)) {
        return '—';
    }

    $timestamp = strtotime($date);
    if ($timestamp === false) {
        return '—';
    }

    return date($includeTime ? 'M j, Y g:i A' : 'M j, Y', $timestamp);
}

if (($_GET['action'] ?? '') === 'get_order_details') {
    header('Content-Type: application/json');

    $orderId = (int) ($_GET['id'] ?? 0);
    if ($orderId <= 0) {
        echo json_encode(['success' => false, 'error' => 'Invalid order.']);
        exit;
    }

    try {
        $stmt = $pdo->prepare("
            SELECT o.order_id, o.order_number, o.customer_name, o.customer_phone, o.order_notes,
                   o.user_id, o.total_amount, o.status,
                   o.created_at, o.updated_at,
                   u.full_name AS cashier_name,
                   t.transaction_id, t.amount AS paid_amount, t.payment_method, t.payment_status,
                   t.reference_number, t.cash_received, t.change_due,
                   t.discount_type, t.discount_amount, t.receipt_number,
                   t.created_at AS paid_at
            FROM orders o
            LEFT JOIN users u ON u.user_id = o.user_id
            LEFT JOIN transactions t ON t.transaction_id = (
                SELECT t2.transaction_id
                FROM transactions t2
                WHERE t2.order_id = o.order_id
                  AND t2.amount > 0
                ORDER BY t2.transaction_id DESC
                LIMIT 1
            )
            WHERE o.order_id = ?
            LIMIT 1
        ");
        $stmt->execute([$orderId]);
        $order = $stmt->fetch();

        if (!$order) {
            echo json_encode(['success' => false, 'error' => 'Order not found.']);
            exit;
        }

        $stmt = $pdo->prepare("SELECT * FROM order_items WHERE order_id = ? ORDER BY order_item_id ASC");
        $stmt->execute([$orderId]);
        $items = $stmt->fetchAll();

        foreach ($items as &$item) {
            $stmt = $pdo->prepare("SELECT * FROM order_addons WHERE order_item_id = ? ORDER BY order_addon_id ASC");
            $stmt->execute([$item['order_item_id']]);
            $item['addons'] = $stmt->fetchAll();
        }
        unset($item);

        $order['items'] = $items;
        echo json_encode(['success' => true, 'order' => $order]);
    } catch (Throwable $e) {
        echo json_encode(['success' => false, 'error' => 'Unable to load order details.']);
    }
    exit;
}

$search = is_string($_GET['q'] ?? '') ? trim($_GET['q']) : '';
$statusFilter = $_GET['status'] ?? '';
$paymentFilter = $_GET['payment'] ?? '';
$dateFrom = is_string($_GET['date_from'] ?? '') ? trim($_GET['date_from']) : '';
$dateTo = is_string($_GET['date_to'] ?? '') ? trim($_GET['date_to']) : '';

if (!is_string($statusFilter) || !array_key_exists($statusFilter, $orderStatusOptions)) {
    $statusFilter = '';
}

if (!is_string($paymentFilter) || !array_key_exists($paymentFilter, $paymentOptions)) {
    $paymentFilter = '';
}

$isValidDate = static function ($value): bool {
    if (!is_string($value) || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $value)) {
        return false;
    }

    $date = DateTime::createFromFormat('Y-m-d', $value);
    return $date !== false && $date->format('Y-m-d') === $value;
};

if (!$isValidDate($dateFrom)) {
    $dateFrom = '';
}

if (!$isValidDate($dateTo)) {
    $dateTo = '';
}

$hasFilters = $search !== '' || $statusFilter !== '' || $paymentFilter !== '' || $dateFrom !== '' || $dateTo !== '';

$summary = [
    'total' => 0,
    'completed' => 0,
    'pending' => 0,
    'cancelled' => 0,
    'sales' => 0.0,
];
$summaryError = '';

try {
    $summaryRow = $pdo->query("
        SELECT COUNT(*) AS total_orders,
               COALESCE(SUM(status = 'completed'), 0) AS completed_orders,
               COALESCE(SUM(status = 'pending'), 0) AS pending_orders,
               COALESCE(SUM(status = 'cancelled'), 0) AS cancelled_orders
        FROM orders
    ")->fetch();

    $summary['total'] = (int) ($summaryRow['total_orders'] ?? 0);
    $summary['completed'] = (int) ($summaryRow['completed_orders'] ?? 0);
    $summary['pending'] = (int) ($summaryRow['pending_orders'] ?? 0);
    $summary['cancelled'] = (int) ($summaryRow['cancelled_orders'] ?? 0);
    $summary['sales'] = (float) $pdo->query("
        SELECT COALESCE(SUM(t.amount), 0)
        FROM transactions t
        INNER JOIN orders o ON o.order_id = t.order_id
        WHERE o.status <> 'cancelled'
          AND t.amount > 0
          AND t.payment_status = 'paid'
          AND t.transaction_id = (
              SELECT MAX(t2.transaction_id)
              FROM transactions t2
              WHERE t2.order_id = t.order_id
                AND t2.amount > 0
                AND t2.payment_status = 'paid'
          )
    ")->fetchColumn();
} catch (Throwable $e) {
    $summaryError = 'Unable to load order summary.';
}

$where = [];
$params = [];

if ($search !== '') {
    $like = '%' . $search . '%';
    $where[] = "(CAST(o.order_id AS CHAR) LIKE ? OR o.order_number LIKE ? OR o.customer_name LIKE ? OR u.full_name LIKE ? OR t.receipt_number LIKE ? OR t.reference_number LIKE ?)";
    array_push($params, $like, $like, $like, $like, $like, $like);
}

if ($statusFilter !== '') {
    $where[] = 'o.status = ?';
    $params[] = $statusFilter;
}

if ($paymentFilter !== '') {
    $where[] = 't.payment_method = ?';
    $params[] = $paymentFilter;
}

if ($dateFrom !== '') {
    $where[] = 'o.created_at >= ?';
    $params[] = $dateFrom . ' 00:00:00';
}

if ($dateTo !== '') {
    $where[] = 'o.created_at <= ?';
    $params[] = $dateTo . ' 23:59:59';
}

$whereSql = !empty($where) ? 'WHERE ' . implode(' AND ', $where) : '';
$orders = [];
$ordersError = '';

try {
    $stmt = $pdo->prepare("
        SELECT o.order_id, o.order_number, o.kitchen_queue_number, o.customer_name, o.customer_phone,
               o.order_notes, o.user_id, o.total_amount, o.status,
               o.created_at, o.updated_at,
               u.full_name AS cashier_name,
               COALESCE(oi.item_count, 0) AS item_count,
               COALESCE(oi.total_quantity, 0) AS total_quantity,
               t.transaction_id, t.amount AS paid_amount, t.payment_method,
               t.receipt_number, t.reference_number, t.discount_type,
               t.discount_amount, t.payment_status, t.created_at AS paid_at
        FROM orders o
        LEFT JOIN users u ON u.user_id = o.user_id
        LEFT JOIN (
            SELECT order_id, COUNT(*) AS item_count, COALESCE(SUM(quantity), 0) AS total_quantity
            FROM order_items
            GROUP BY order_id
        ) oi ON oi.order_id = o.order_id
        LEFT JOIN (
            SELECT t1.*
            FROM transactions t1
            INNER JOIN (
                SELECT order_id, MAX(transaction_id) AS transaction_id
                FROM transactions
                GROUP BY order_id
            ) latest ON latest.transaction_id = t1.transaction_id
        ) t ON t.order_id = o.order_id
        $whereSql
        ORDER BY o.created_at DESC, o.order_id DESC
    ");
    $stmt->execute($params);
    $orders = $stmt->fetchAll();
} catch (Throwable $e) {
    $ordersError = 'Unable to load orders.';
}

$page_title = 'Orders';
require_once __DIR__ . '/../../includes/dashboard_header.php';
?>

<div class="page-header">
    <div class="page-header-left">
        <h1>Orders</h1>
        <p>View and monitor all customer transactions generated through the POS</p>
        <div class="page-header-accent"></div>
    </div>
</div>

<?php if (!empty($summaryError)): ?>
    <div class="flash-message error">
        <span class="msg-icon">
            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M10.29 3.86L1.82 18a2 2 0 0 0 1.71 3h16.94a2 2 0 0 0 1.71-3L13.71 3.86a2 2 0 0 0-3.42 0z"/><line x1="12" y1="9" x2="12" y2="13"/><line x1="12" y1="17" x2="12.01" y2="17"/></svg>
        </span>
        <?= htmlspecialchars($summaryError) ?>
    </div>
<?php endif; ?>

<?php if (!empty($ordersError)): ?>
    <div class="flash-message error">
        <span class="msg-icon">
            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M10.29 3.86L1.82 18a2 2 0 0 0 1.71 3h16.94a2 2 0 0 0 1.71-3L13.71 3.86a2 2 0 0 0-3.42 0z"/><line x1="12" y1="9" x2="12" y2="13"/><line x1="12" y1="17" x2="12.01" y2="17"/></svg>
        </span>
        <?= htmlspecialchars($ordersError) ?>
    </div>
<?php endif; ?>

<div class="stats-grid orders-stats-grid">
    <div class="stat-card stat-orders">
        <div class="stat-icon">
            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8z"/><polyline points="14 2 14 8 20 8"/><line x1="16" y1="13" x2="8" y2="13"/><line x1="16" y1="17" x2="8" y2="17"/></svg>
        </div>
        <div class="stat-info">
            <span class="stat-label">Total Orders</span>
            <span class="stat-value"><?= $summary['total'] ?></span>
        </div>
    </div>
    <div class="stat-card stat-completed">
        <div class="stat-icon">
            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M22 11.08V12a10 10 0 1 1-5.93-9.14"/><polyline points="22 4 12 14.01 9 11.01"/></svg>
        </div>
        <div class="stat-info">
            <span class="stat-label">Completed Orders</span>
            <span class="stat-value"><?= $summary['completed'] ?></span>
        </div>
    </div>
    <div class="stat-card stat-pending">
        <div class="stat-icon">
            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><circle cx="12" cy="12" r="10"/><polyline points="12 6 12 12 16 14"/></svg>
        </div>
        <div class="stat-info">
            <span class="stat-label">Pending Orders</span>
            <span class="stat-value"><?= $summary['pending'] ?></span>
        </div>
    </div>
    <div class="stat-card stat-cancelled">
        <div class="stat-icon">
            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><circle cx="12" cy="12" r="10"/><line x1="15" y1="9" x2="9" y2="15"/><line x1="9" y1="9" x2="15" y2="15"/></svg>
        </div>
        <div class="stat-info">
            <span class="stat-label">Cancelled Orders</span>
            <span class="stat-value"><?= $summary['cancelled'] ?></span>
        </div>
    </div>
    <div class="stat-card stat-sales">
        <div class="stat-icon">
            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><line x1="12" y1="1" x2="12" y2="23"/><path d="M17 5H9.5a3.5 3.5 0 0 0 0 7h5a3.5 3.5 0 0 1 0 7H6"/></svg>
        </div>
        <div class="stat-info">
            <span class="stat-label">Total Sales</span>
            <span class="stat-value">₱<?= number_format($summary['sales'], 2) ?></span>
        </div>
    </div>
</div>

<div class="card card-full">
    <div class="card-header">
        <div class="card-header-left">
            <span class="card-header-icon">
                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M9 11l3 3L22 4"/><path d="M21 12v7a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h11"/></svg>
            </span>
            <h2>Customer Transactions</h2>
        </div>
        <div class="card-header-right">
            <span class="order-result-count">Showing <?= count($orders) ?> of <?= $summary['total'] ?> orders</span>
        </div>
    </div>
    <div class="card-body">
        <form method="get" class="orders-filters" action="<?= BASE_URL ?>/modules/orders/orders.php" role="search">
            <div class="order-search">
                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><circle cx="11" cy="11" r="8"/><line x1="21" y1="21" x2="16.65" y2="16.65"/></svg>
                <input type="search" name="q" value="<?= htmlspecialchars($search) ?>" placeholder="Search order #, customer, receipt, reference..." aria-label="Search orders">
            </div>
            <select name="status" class="order-filter-select" aria-label="Filter by status">
                <option value="">All Statuses</option>
                <?php foreach ($orderStatusOptions as $statusValue => $statusLabel): ?>
                    <option value="<?= htmlspecialchars($statusValue) ?>" <?= $statusFilter === $statusValue ? 'selected' : '' ?>><?= htmlspecialchars($statusLabel) ?></option>
                <?php endforeach; ?>
            </select>
            <select name="payment" class="order-filter-select" aria-label="Filter by payment method">
                <option value="">All Payments</option>
                <?php foreach ($paymentOptions as $paymentValue => $paymentLabel): ?>
                    <option value="<?= htmlspecialchars($paymentValue) ?>" <?= $paymentFilter === $paymentValue ? 'selected' : '' ?>><?= htmlspecialchars($paymentLabel) ?></option>
                <?php endforeach; ?>
            </select>
            <input type="date" name="date_from" class="order-filter-date" value="<?= htmlspecialchars($dateFrom) ?>" aria-label="From date">
            <input type="date" name="date_to" class="order-filter-date" value="<?= htmlspecialchars($dateTo) ?>" aria-label="To date">
            <div class="order-filter-actions">
                <button type="submit" class="btn-outline order-filter-btn">Filter</button>
                <?php if ($hasFilters): ?>
                    <a href="<?= BASE_URL ?>/modules/orders/orders.php" class="btn-outline order-filter-btn">Reset</a>
                <?php endif; ?>
            </div>
        </form>

        <?php if (empty($orders) && $hasFilters): ?>
            <p class="empty-state">No orders match your search or filters. <a href="<?= BASE_URL ?>/modules/orders/orders.php" class="order-clear-link">Clear filters</a></p>
        <?php elseif (empty($orders)): ?>
            <p class="empty-state">No customer transactions yet. Orders created in the POS or customer menu will appear here.</p>
        <?php else: ?>
            <div class="orders-table-wrap">
                <table class="table orders-table">
                    <thead>
                        <tr>
                            <th>Order</th>
                            <th>Customer</th>
                            <th>Items</th>
                            <th>Total</th>
                            <th>Payment</th>
                            <th>Status</th>
                            <th>Date</th>
                            <th class="table-actions-heading">Actions</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($orders as $order): ?>
                            <?php
                            $status = $order['status'];
                            $statusLabel = $orderStatusOptions[$status] ?? ucfirst($status);
                            $isCancelled = $status === 'cancelled';
                            $paymentMethod = (string) ($order['payment_method'] ?? '');
                            $isCustomerOrder = !empty($order['order_number']);
                            $paymentLabel = $isCustomerOrder && $paymentMethod === 'cash'
                                ? 'Pay at Counter'
                                : ($paymentOptions[$paymentMethod] ?? '—');
                            $paidAmount = $order['paid_amount'] !== null ? (float) $order['paid_amount'] : null;
                            $hasPayment = !$isCancelled && $order['payment_status'] === 'paid' && $paidAmount !== null && $paidAmount > 0;
                            $itemCount = (int) $order['item_count'];
                            $totalQuantity = (int) $order['total_quantity'];
                            ?>
                            <tr>
                                <td>
                                    <div class="order-id">#<?= (int) $order['order_id'] ?></div>
                                    <div class="order-meta"><?= !empty($order['order_number']) ? htmlspecialchars($order['order_number']) : (!empty($order['receipt_number']) ? htmlspecialchars($order['receipt_number']) : 'No receipt') ?></div>
                                </td>
                                <td>
                                    <div class="order-customer"><?= htmlspecialchars($order['customer_name'] ?: 'Walk-in Customer') ?></div>
                                    <div class="order-meta"><?= $isCustomerOrder ? 'Customer order' : 'Cashier: ' . (!empty($order['cashier_name']) ? htmlspecialchars($order['cashier_name']) : '—') ?></div>
                                </td>
                                <td>
                                    <div class="order-items-count"><?= $itemCount ?> item<?= $itemCount === 1 ? '' : 's' ?></div>
                                    <div class="order-meta"><?= $totalQuantity ?> total qty</div>
                                </td>
                                <td>
                                    <div class="order-amount">₱<?= number_format((float) $order['total_amount'], 2) ?></div>
                                </td>
                                <td>
                                    <?php if ($isCancelled): ?>
                                        <span class="badge badge-inactive">Voided</span>
                                    <?php elseif ($hasPayment): ?>
                                        <span class="badge badge-<?= htmlspecialchars($paymentMethod) ?>"><?= htmlspecialchars($paymentLabel) ?></span>
                                        <div class="order-payment-amount">₱<?= number_format($paidAmount, 2) ?></div>
                                    <?php elseif ($order['payment_status'] === 'pending'): ?>
                                        <span class="badge badge-inactive">Pending payment</span>
                                        <div class="order-payment-amount"><?= htmlspecialchars($paymentLabel) ?> · ₱<?= number_format((float) $order['total_amount'], 2) ?> due</div>
                                    <?php else: ?>
                                        <span class="badge badge-inactive"><?= htmlspecialchars(ucfirst((string) ($order['payment_status'] ?? 'Unpaid'))) ?></span>
                                    <?php endif; ?>
                                </td>
                                <td>
                                    <span class="order-status order-status-<?= htmlspecialchars($status) ?>"><?= htmlspecialchars($statusLabel) ?></span>
                                </td>
                                <td>
                                    <div class="order-date"><?= orderDisplayDate($order['created_at'], true) ?></div>
                                    <div class="order-meta">Updated <?= orderDisplayDate($order['updated_at'], true) ?></div>
                                </td>
                                <td>
                                    <div class="row-actions">
                                        <button type="button" class="btn-icon" data-view-order="<?= (int) $order['order_id'] ?>" title="View order details" aria-label="View order #<?= (int) $order['order_id'] ?>">
                                            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" style="width:15px;height:15px;"><path d="M1 12s4-8 11-8 11 8 11 8-4 8-11 8-11-8-11-8z"/><circle cx="12" cy="12" r="3"/></svg>
                                        </button>
                                    </div>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        <?php endif; ?>
    </div>
</div>

<script>
(function () {
    var wrap = document.querySelector('.orders-table-wrap');
    if (!wrap) {
        return;
    }

    var rows = wrap.querySelectorAll('.orders-table tbody tr');
    var visibleRows = 15;

    var sizeToVisibleRows = function () {
        if (rows.length <= visibleRows) {
            wrap.style.maxHeight = '';
            return;
        }

        var height = 0;
        for (var i = 0; i < visibleRows; i++) {
            height += rows[i].getBoundingClientRect().height;
        }

        var head = wrap.querySelector('.orders-table thead');
        if (head) {
            height += head.getBoundingClientRect().height;
        }

        wrap.style.maxHeight = Math.ceil(height) + 'px';
    };

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', sizeToVisibleRows);
    } else {
        sizeToVisibleRows();
    }

    window.addEventListener('resize', sizeToVisibleRows);
})();
</script>

<div class="modal-overlay" id="orderDetailsModal">
    <div class="modal order-details-modal" role="dialog" aria-modal="true" aria-labelledby="orderDetailsTitle">
        <div class="modal-header">
            <h2 id="orderDetailsTitle">Order Details</h2>
            <button type="button" class="modal-close" data-close-order-modal aria-label="Close">&times;</button>
        </div>
        <div class="modal-body" id="orderDetailsBody">
            <p class="empty-state">Select an order to view its details.</p>
        </div>
        <div class="modal-footer">
            <button type="button" class="btn-outline" data-close-order-modal>Close</button>
        </div>
    </div>
</div>

<script>
(function () {
    var modal = document.getElementById('orderDetailsModal');
    if (!modal) {
        return;
    }

    var body = document.getElementById('orderDetailsBody');
    var detailsUrl = <?= json_encode(BASE_URL . '/modules/orders/orders.php') ?>;
    var statusLabels = <?= json_encode($orderStatusOptions) ?>;
    var paymentLabels = <?= json_encode($paymentOptions) ?>;
    var paymentCsrfToken = <?= json_encode($orderPaymentCsrf) ?>;
    var canConfirmCounterPayment = <?= in_array((string) ($_SESSION['role'] ?? ''), ['admin', 'manager', 'cashier'], true) ? 'true' : 'false' ?>;
    var statusClasses = {
        pending: 'pending',
        preparing: 'preparing',
        ready: 'ready',
        completed: 'completed',
        cancelled: 'cancelled'
    };

    var openModal = function () {
        modal.classList.add('open');
        document.body.classList.add('modal-open');
    };

    var closeModal = function () {
        modal.classList.remove('open');
        document.body.classList.remove('modal-open');
    };

    var escapeHtml = function (value) {
        return String(value == null ? '' : value).replace(/[&<>"']/g, function (character) {
            return {
                '&': '&amp;',
                '<': '&lt;',
                '>': '&gt;',
                '"': '&quot;',
                "'": '&#039;'
            }[character];
        });
    };

    var formatCurrency = function (value) {
        var amount = parseFloat(value);
        return '₱' + (isNaN(amount) ? '0.00' : amount.toFixed(2));
    };

    var formatDate = function (value) {
        if (!value) {
            return '—';
        }

        var date = new Date(String(value).replace(' ', 'T'));
        if (isNaN(date.getTime())) {
            return value;
        }

        return date.toLocaleString('en-PH', {
            month: 'short',
            day: 'numeric',
            year: 'numeric',
            hour: 'numeric',
            minute: '2-digit'
        });
    };

    var detailRow = function (label, value) {
        return '<div class="order-detail-item">'
            + '<span class="order-detail-label">' + escapeHtml(label) + '</span>'
            + '<span class="order-detail-value">' + value + '</span>'
            + '</div>';
    };

    var renderOrderDetails = function (order) {
        var status = order.status || 'pending';
        var statusLabel = statusLabels[status] || status;
        var statusClass = statusClasses[status] || 'pending';
        var isCancelled = status === 'cancelled';
        var paymentMethod = order.payment_method || '';
        var isCustomerOrder = Boolean(order.order_number);
        var paymentLabel = isCustomerOrder && paymentMethod === 'cash'
            ? 'Pay at Counter'
            : (paymentLabels[paymentMethod] || paymentMethod);
        var paidAmount = order.paid_amount !== null && order.paid_amount !== '' ? parseFloat(order.paid_amount) : null;
        var itemCount = (order.items || []).length;

        var paymentRows = detailRow('Order Total', formatCurrency(order.total_amount));
        if (isCancelled) {
            paymentRows += detailRow('Payment Status', '<span class="badge badge-inactive">Voided</span>');
        } else if (order.payment_status === 'paid' && paidAmount !== null && !isNaN(paidAmount) && paidAmount > 0) {
            paymentRows += detailRow('Amount Paid', formatCurrency(paidAmount));
        } else if (order.payment_status === 'pending') {
            paymentRows += detailRow('Payment Status', '<span class="badge badge-inactive">Pending payment</span>');
        } else {
            paymentRows += detailRow('Payment Status', '<span class="badge badge-inactive">' + escapeHtml(order.payment_status || 'Unpaid') + '</span>');
        }

        if (paymentMethod) {
            paymentRows += detailRow('Payment Method', escapeHtml(paymentLabel));
        }

        if (order.order_number || order.receipt_number) {
            paymentRows += detailRow(order.order_number ? 'Online Order ID' : 'Receipt Number', escapeHtml(order.order_number || order.receipt_number));
        }

        if (order.kitchen_queue_number) {
            paymentRows += detailRow('Kitchen Queue ID', escapeHtml(order.kitchen_queue_number));
        }

        if (order.reference_number) {
            paymentRows += detailRow('Reference Number', escapeHtml(order.reference_number));
        }

        if (order.discount_type || parseFloat(order.discount_amount) > 0) {
            var discountText = order.discount_type ? escapeHtml(order.discount_type) + ' — ' : '';
            discountText += formatCurrency(order.discount_amount);
            paymentRows += detailRow('Discount', discountText);
        }

        if (order.cash_received !== null && order.cash_received !== '') {
            paymentRows += detailRow('Cash Received', formatCurrency(order.cash_received));
        }

        if (order.change_due !== null && order.change_due !== '') {
            paymentRows += detailRow('Change Due', formatCurrency(order.change_due));
        }

        var itemsHtml = '';
        (order.items || []).forEach(function (item) {
            var quantity = parseInt(item.quantity, 10) || 0;
            var price = parseFloat(item.price) || 0;
            var options = [];

            if (item.size) {
                options.push('Size: ' + item.size);
            }
            if (item.temperature) {
                options.push('Temp: ' + item.temperature);
            }
            if (item.sugar_level) {
                options.push('Sugar: ' + item.sugar_level);
            }
            if (item.ice_level) {
                options.push('Ice: ' + item.ice_level);
            }
            if (item.instructions) {
                options.push('Note: ' + item.instructions);
            }

            var addons = (item.addons || []).map(function (addon) {
                return escapeHtml(addon.addon_name) + ' (+' + formatCurrency(addon.price) + ')';
            }).join(', ');

            itemsHtml += '<div class="order-detail-item-row">'
                + '<div class="order-detail-item-main">'
                + '<div class="order-detail-item-name">' + escapeHtml(item.product_name) + '</div>'
                + (options.length ? '<div class="order-detail-item-options">' + options.map(escapeHtml).join(' • ') + '</div>' : '')
                + (addons ? '<div class="order-detail-addons">Add-ons: ' + addons + '</div>' : '')
                + '</div>'
                + '<div class="order-detail-item-qty">x' + quantity + '</div>'
                + '<div class="order-detail-item-price">' + formatCurrency(price * quantity) + '</div>'
                + '</div>';
        });

        if (!itemsHtml) {
            itemsHtml = '<p class="empty-state">No items recorded for this order.</p>';
        }

        var notes = '';
        if (isCancelled) {
            notes += '<p class="order-detail-note">This order is cancelled and excluded from sales totals.</p>';
        }
        if (!isCancelled && !order.transaction_id) {
            notes += '<p class="order-detail-note">No payment transaction was recorded for this order.</p>';
        } else if (!isCancelled && order.payment_status === 'pending' && paymentMethod === 'cash') {
            notes += '<p class="order-detail-note">Customer order is awaiting payment at the counter.</p>';
        }

        body.innerHTML = '<div class="order-detail-top">'
            + '<div>'
            + '<div class="order-detail-title">Order ' + escapeHtml(order.order_number || ('#' + order.order_id)) + '</div>'
            + '<div class="order-detail-sub">' + escapeHtml(order.customer_name || 'Walk-in Customer') + ' • ' + formatDate(order.created_at) + '</div>'
            + '</div>'
            + '<span class="order-status order-status-' + statusClass + '">' + escapeHtml(statusLabel) + '</span>'
            + '</div>'
            + '<div class="order-detail-grid">'
            + detailRow('Customer Contact', escapeHtml(order.customer_phone || '—'))
            + detailRow('Cashier', escapeHtml(isCustomerOrder ? 'Customer order' : (order.cashier_name || '—')))
            + detailRow('Items', escapeHtml(itemCount + ' line' + (itemCount === 1 ? '' : 's')))
            + detailRow('Last Updated', formatDate(order.updated_at))
            + detailRow('Paid At', order.payment_status === 'paid' && order.paid_at ? formatDate(order.paid_at) : '—')
            + paymentRows
            + '</div>'
            + '<div class="order-detail-section">'
            + '<h3>Order Items</h3>'
            + '<div class="order-detail-items">' + itemsHtml + '</div>'
            + '</div>'
            + (order.order_notes ? '<div class="order-detail-note"><strong>Order note:</strong> ' + escapeHtml(order.order_notes) + '</div>' : '')
            + '<div class="order-detail-total"><span>Order Total</span><strong>' + formatCurrency(order.total_amount) + '</strong></div>'
            + notes
            + (canConfirmCounterPayment && isCustomerOrder && status === 'pending' && paymentMethod === 'cash' && order.payment_status === 'pending'
                ? '<button type="button" class="btn-primary order-payment-confirm" data-confirm-counter-payment="' + escapeHtml(order.order_id) + '">Confirm cash received</button>'
                : '');
    };

    body.addEventListener('click', async function (event) {
        var button = event.target.closest('[data-confirm-counter-payment]');
        if (!button || !canConfirmCounterPayment) {
            return;
        }
        if (!window.confirm('Confirm that the cashier has received the full payment for this order?')) {
            return;
        }

        button.disabled = true;
        try {
            var response = await fetch(detailsUrl + '?action=confirm_counter_payment', {
                method: 'POST',
                credentials: 'same-origin',
                headers: { 'Content-Type': 'application/json', 'Accept': 'application/json' },
                body: JSON.stringify({
                    order_id: Number(button.dataset.confirmCounterPayment),
                    csrf_token: paymentCsrfToken
                })
            });
            var result = await response.json();
            if (!response.ok || !result.success) {
                throw new Error(result.error || 'Unable to confirm cash payment.');
            }
            window.alert('Payment confirmed. Kitchen Queue ID: ' + result.kitchen_queue_number);
            window.location.reload();
        } catch (error) {
            window.alert(error.message || 'Unable to confirm cash payment.');
            button.disabled = false;
        }
    });

    modal.querySelectorAll('[data-close-order-modal]').forEach(function (button) {
        button.addEventListener('click', closeModal);
    });

    modal.addEventListener('click', function (event) {
        if (event.target === modal) {
            closeModal();
        }
    });

    document.addEventListener('keydown', function (event) {
        if (event.key === 'Escape' && modal.classList.contains('open')) {
            closeModal();
        }
    });

    document.querySelectorAll('[data-view-order]').forEach(function (button) {
        button.addEventListener('click', function () {
            var orderId = button.dataset.viewOrder;
            body.innerHTML = '<p class="empty-state">Loading order details...</p>';
            openModal();

            fetch(detailsUrl + '?action=get_order_details&id=' + encodeURIComponent(orderId))
                .then(function (response) {
                    return response.json();
                })
                .then(function (data) {
                    if (!data.success) {
                        throw new Error(data.error || 'Unable to load order details.');
                    }

                    renderOrderDetails(data.order);
                })
                .catch(function (error) {
                    body.innerHTML = '<p class="empty-state">' + escapeHtml(error.message) + '</p>';
                });
        });
    });
})();
</script>

<?php require_once __DIR__ . '/../../includes/dashboard_footer.php'; ?>
