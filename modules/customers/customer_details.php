<?php
require_once __DIR__ . '/../../config/session.php';
require_once __DIR__ . '/../../config/constants.php';
require_once __DIR__ . '/../../config/database.php';
require_once __DIR__ . '/../../includes/functions.php';
require_once __DIR__ . '/../../includes/auth.php';
requireLogin();

function setCustomerDetailNotice(string $message, string $type = 'success'): void
{
    $_SESSION['customer_detail_notice'] = ['message' => $message, 'type' => $type];
}

function pullCustomerDetailNotice(): ?array
{
    if (!isset($_SESSION['customer_detail_notice'])) {
        return null;
    }

    $notice = $_SESSION['customer_detail_notice'];
    unset($_SESSION['customer_detail_notice']);

    if (!is_array($notice) || !isset($notice['message'])) {
        return ['message' => (string) $notice, 'type' => 'success'];
    }

    return [
        'message' => (string) $notice['message'],
        'type' => ($notice['type'] ?? 'success') === 'error' ? 'error' : 'success',
    ];
}

function customerDetailString(array $data, string $key, string $default = ''): string
{
    $value = $data[$key] ?? $default;
    return is_scalar($value) ? trim((string) $value) : $default;
}

function customerDetailDate(?string $date, bool $includeTime = false): string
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

function customerDetailText(?string $value): string
{
    $value = trim((string) $value);
    return $value !== '' ? nl2br(htmlspecialchars($value)) : '—';
}

$customerId = (int) customerDetailString($_GET, 'id');

if ($customerId <= 0) {
    setCustomerDetailNotice('Invalid customer.', 'error');
    redirect(BASE_URL . '/modules/customers/customers.php');
}

try {
    $stmt = $pdo->prepare("SELECT * FROM customers WHERE customer_id = ? LIMIT 1");
    $stmt->execute([$customerId]);
    $customer = $stmt->fetch();
} catch (PDOException $e) {
    error_log('Customer detail error: ' . $e->getMessage());
    setCustomerDetailNotice('Failed to load customer. Please try again.', 'error');
    redirect(BASE_URL . '/modules/customers/customers.php');
}

if (!$customer) {
    setCustomerDetailNotice('Customer not found.', 'error');
    redirect(BASE_URL . '/modules/customers/customers.php');
}

$search = customerDetailString($_GET, 'q');
$orderSql = "
    SELECT o.order_id,
           o.customer_name,
           o.total_amount,
           o.status,
           o.created_at,
           (SELECT COUNT(*) FROM order_items oi WHERE oi.order_id = o.order_id) AS item_count,
           (SELECT t.payment_method FROM transactions t WHERE t.order_id = o.order_id ORDER BY t.transaction_id DESC LIMIT 1) AS payment_method,
           (SELECT t.receipt_number FROM transactions t WHERE t.order_id = o.order_id ORDER BY t.transaction_id DESC LIMIT 1) AS receipt_number
    FROM orders o
    WHERE (o.customer_id = :customer_id OR (o.customer_id IS NULL AND o.customer_name = :customer_name))
";
$orderParams = [
    ':customer_id' => $customerId,
    ':customer_name' => $customer['name'],
];

if ($search !== '') {
    $orderSql .= " AND CONCAT_WS(' ', o.order_id, o.customer_name, o.status, (SELECT t.receipt_number FROM transactions t WHERE t.order_id = o.order_id ORDER BY t.transaction_id DESC LIMIT 1)) LIKE :search";
    $orderParams[':search'] = '%' . $search . '%';
}

$orderSql .= " ORDER BY o.created_at DESC, o.order_id DESC";

$allOrders = [];
try {
    $stmt = $pdo->prepare($orderSql);
    $stmt->execute($orderParams);
    $allOrders = $stmt->fetchAll();
} catch (PDOException $e) {
    error_log('Customer history error: ' . $e->getMessage());
    setCustomerDetailNotice('Failed to load purchase history. Please try again.', 'error');
}

$stats = [
    'orders' => count($allOrders),
    'spent' => 0.0,
    'last_order' => null,
];

foreach ($allOrders as $order) {
    $stats['spent'] += (float) $order['total_amount'];
    if ($stats['last_order'] === null || strtotime($order['created_at']) > strtotime($stats['last_order'])) {
        $stats['last_order'] = $order['created_at'];
    }
}

$filteredOrders = $search === '' ? $allOrders : array_values(array_filter($allOrders, function (array $order) use ($search): bool {
    $haystack = implode(' ', [
        (string) $order['order_id'],
        (string) $order['customer_name'],
        (string) $order['status'],
        (string) ($order['receipt_number'] ?? ''),
    ]);
    return stripos($haystack, $search) !== false;
}));

$statusLabels = [
    'pending' => 'Pending',
    'preparing' => 'Preparing',
    'ready' => 'Ready',
    'completed' => 'Completed',
    'cancelled' => 'Cancelled',
];

require_once __DIR__ . '/../../includes/dashboard_header.php';
?>

<div class="page-header">
    <div class="page-header-left">
        <h1>Customer Details</h1>
        <p>Complete customer information and purchase history</p>
        <div class="page-header-accent"></div>
    </div>
    <div class="page-header-actions">
        <a href="<?= BASE_URL ?>/modules/customers/customers.php" class="btn-outline" style="width:auto;">Back to Customers</a>
    </div>
</div>

<?php if ($notice = pullCustomerDetailNotice()): ?>
    <div class="flash-message <?= $notice['type'] === 'error' ? 'error' : 'success' ?>">
        <span class="msg-icon">
            <?php if ($notice['type'] === 'error'): ?>
                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M10.29 3.86L1.82 18a2 2 0 0 0 1.71 3h16.94a2 2 0 0 0 1.71-3L13.71 3.86a2 2 0 0 0-3.42 0z"/><line x1="12" y1="9" x2="12" y2="13"/><line x1="12" y1="17" x2="12.01" y2="17"/></svg>
            <?php else: ?>
                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><polyline points="20 6 9 17 4 12"/></svg>
            <?php endif; ?>
        </span>
        <?= htmlspecialchars($notice['message']) ?>
    </div>
<?php endif; ?>

<div class="stats-grid">
    <div class="stat-card stat-sales">
        <div class="stat-icon">
            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M17 21v-2a4 4 0 0 0-4-4H5a4 4 0 0 0-4 4v2"/><circle cx="9" cy="7" r="4"/><path d="M23 21v-2a4 4 0 0 0-3-3.87"/><path d="M16 3.13a4 4 0 0 1 0 7.75"/></svg>
        </div>
        <div class="stat-info">
            <span class="stat-label">Total Orders</span>
            <span class="stat-value"><?= $stats['orders'] ?></span>
        </div>
    </div>
    <div class="stat-card stat-orders">
        <div class="stat-icon">
            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><line x1="12" y1="1" x2="12" y2="23"/><path d="M17 5H9.5a3.5 3.5 0 0 0 0 7h5a3.5 3.5 0 0 1 0 7H6"/></svg>
        </div>
        <div class="stat-info">
            <span class="stat-label">Total Spent</span>
            <span class="stat-value">₱<?= number_format($stats['spent'], 2) ?></span>
        </div>
    </div>
    <div class="stat-card stat-pending">
        <div class="stat-icon">
            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><circle cx="12" cy="12" r="10"/><polyline points="12 6 12 12 16 14"/></svg>
        </div>
        <div class="stat-info">
            <span class="stat-label">Last Purchase</span>
            <span class="stat-value" style="font-size:18px;"><?= customerDetailDate($stats['last_order']) ?></span>
        </div>
    </div>
</div>

<div class="card card-full">
    <div class="card-header">
        <div class="card-header-left">
            <span class="card-header-icon">
                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M20 21v-2a4 4 0 0 0-4-4H8a4 4 0 0 0-4 4v2"/><circle cx="12" cy="7" r="4"/></svg>
            </span>
            <h2>Customer Profile</h2>
        </div>
        <div class="card-header-right">
            <span class="badge <?= $customer['status'] === 'active' ? 'badge-instock' : 'badge-inactive' ?>"><?= $customer['status'] === 'active' ? 'Active' : 'Inactive' ?></span>
        </div>
    </div>
    <div class="card-body">
        <div class="supplier-profile-top customer-profile-top">
            <div>
                <h3><?= htmlspecialchars($customer['name']) ?></h3>
                <span class="supplier-category-badge">Customer #<?= (int) $customer['customer_id'] ?></span>
            </div>
            <div class="supplier-dates">
                <span>Added: <?= customerDetailDate($customer['created_at'], true) ?></span>
                <span>Updated: <?= customerDetailDate($customer['updated_at'], true) ?></span>
            </div>
        </div>

        <div class="supplier-info-grid customer-info-grid">
            <div class="supplier-info-item">
                <span class="supplier-info-label">Contact Number</span>
                <span class="supplier-info-value"><?= $customer['phone'] !== null && $customer['phone'] !== '' ? htmlspecialchars($customer['phone']) : '—' ?></span>
            </div>
            <div class="supplier-info-item">
                <span class="supplier-info-label">Email Address</span>
                <span class="supplier-info-value"><?= $customer['email'] !== null && $customer['email'] !== '' ? htmlspecialchars($customer['email']) : '—' ?></span>
            </div>
            <div class="supplier-info-item">
                <span class="supplier-info-label">Address</span>
                <span class="supplier-info-value"><?= customerDetailText($customer['address']) ?></span>
            </div>
            <div class="supplier-info-item">
                <span class="supplier-info-label">Status</span>
                <span class="supplier-info-value"><?= $customer['status'] === 'active' ? 'Active' : 'Inactive' ?></span>
            </div>
        </div>

        <div class="supplier-profile-block">
            <span class="supplier-info-label">Notes</span>
            <p><?= customerDetailText($customer['notes']) ?></p>
        </div>
    </div>
</div>

<div class="card card-full">
    <div class="card-header">
        <div class="card-header-left">
            <span class="card-header-icon">
                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M9 11l3 3L22 4"/><path d="M21 12v7a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h11"/></svg>
            </span>
            <h2>Purchase History</h2>
        </div>
        <div class="card-header-right">
            <span class="customer-result-count">Showing <?= count($filteredOrders) ?> of <?= count($allOrders) ?></span>
        </div>
    </div>
    <div class="card-body">
        <?php if (empty($allOrders)): ?>
            <p class="empty-state">This customer has no recorded purchases yet.</p>
        <?php else: ?>
            <form method="get" class="supplier-filters customer-filters" action="<?= BASE_URL ?>/modules/customers/customer_details.php" role="search">
                <input type="hidden" name="id" value="<?= (int) $customerId ?>">
                <div class="supplier-search customer-search">
                    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><circle cx="11" cy="11" r="8"/><line x1="21" y1="21" x2="16.65" y2="16.65"/></svg>
                    <input type="search" name="q" value="<?= htmlspecialchars($search) ?>" placeholder="Search order ID, status, receipt..." aria-label="Search purchase history">
                </div>
                <div class="supplier-filter-actions customer-filter-actions">
                    <button type="submit" class="btn-outline supplier-filter-btn customer-filter-btn">Search</button>
                    <?php if ($search !== ''): ?>
                        <a href="<?= BASE_URL ?>/modules/customers/customer_details.php?id=<?= (int) $customerId ?>" class="btn-outline supplier-filter-btn customer-filter-btn">Reset</a>
                    <?php endif; ?>
                </div>
            </form>

            <?php if (empty($filteredOrders)): ?>
                <p class="empty-state">No orders match this search. <a href="<?= BASE_URL ?>/modules/customers/customer_details.php?id=<?= (int) $customerId ?>" class="customer-clear-link">Clear search</a></p>
            <?php else: ?>
                <div class="supplier-table-wrap customer-table-wrap">
                    <table class="table supplier-table customer-history-table">
                        <thead>
                            <tr>
                                <th>Order</th>
                                <th>Date</th>
                                <th>Items</th>
                                <th>Payment</th>
                                <th>Receipt</th>
                                <th>Status</th>
                                <th>Total</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($filteredOrders as $order): ?>
                                <?php
                                $orderStatus = $order['status'];
                                $badgeClass = $orderStatus === 'completed' ? 'badge-instock' : ($orderStatus === 'cancelled' ? 'badge-inactive' : 'badge-pending');
                                ?>
                                <tr>
                                    <td><span class="customer-order-id">#<?= (int) $order['order_id'] ?></span></td>
                                    <td><?= customerDetailDate($order['created_at'], true) ?></td>
                                    <td><?= (int) $order['item_count'] ?> item<?= (int) $order['item_count'] === 1 ? '' : 's' ?></td>
                                    <td><?= $order['payment_method'] !== null && $order['payment_method'] !== '' ? htmlspecialchars(strtolower((string) $order['payment_method']) === 'qrph' ? 'QRPh' : ucfirst($order['payment_method'])) : '—' ?></td>
                                    <td><?= $order['receipt_number'] !== null && $order['receipt_number'] !== '' ? htmlspecialchars($order['receipt_number']) : '—' ?></td>
                                    <td><span class="badge <?= $badgeClass ?>"><?= htmlspecialchars($statusLabels[$orderStatus] ?? ucfirst((string) $orderStatus)) ?></span></td>
                                    <td>₱<?= number_format((float) $order['total_amount'], 2) ?></td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            <?php endif; ?>
        <?php endif; ?>
    </div>
</div>

<?php require_once __DIR__ . '/../../includes/dashboard_footer.php'; ?>
