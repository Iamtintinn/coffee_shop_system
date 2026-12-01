<?php
require_once __DIR__ . '/../../config/session.php';
require_once __DIR__ . '/../../config/constants.php';
require_once __DIR__ . '/../../config/database.php';
require_once __DIR__ . '/../../includes/functions.php';
require_once __DIR__ . '/../../includes/auth.php';
require_once __DIR__ . '/../../includes/customer_discount_eligibility.php';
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
    return $value !== '' ? nl2br(htmlspecialchars($value)) : 'Not provided';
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
           COALESCE(items.item_count, 0) AS item_count,
           COALESCE(items.purchased_items, '') AS purchased_items,
           (SELECT t.payment_method FROM transactions t WHERE t.order_id = o.order_id ORDER BY t.transaction_id DESC LIMIT 1) AS payment_method,
           (SELECT t.payment_status FROM transactions t WHERE t.order_id = o.order_id ORDER BY t.transaction_id DESC LIMIT 1) AS payment_status,
           (SELECT t.receipt_number FROM transactions t WHERE t.order_id = o.order_id ORDER BY t.transaction_id DESC LIMIT 1) AS receipt_number,
           COALESCE(payment_summary.paid_amount, 0) AS paid_amount,
           COALESCE(payment_summary.transaction_count, 0) AS transaction_count
    FROM orders o
    LEFT JOIN (
        SELECT order_id,
               COUNT(*) AS item_count,
               GROUP_CONCAT(CONCAT(product_name, ' × ', quantity) ORDER BY order_item_id SEPARATOR ', ') AS purchased_items
        FROM order_items
        GROUP BY order_id
    ) items ON items.order_id = o.order_id
    LEFT JOIN (
        SELECT order_id,
               SUM(CASE WHEN payment_status = 'paid' AND amount > 0 THEN amount ELSE 0 END) AS paid_amount,
               COUNT(*) AS transaction_count
        FROM transactions
        GROUP BY order_id
    ) payment_summary ON payment_summary.order_id = o.order_id
    WHERE (o.customer_id = :customer_id OR (o.customer_id IS NULL AND o.customer_name = :customer_name))
";
$orderParams = [
    ':customer_id' => $customerId,
    ':customer_name' => $customer['name'],
];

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
    'purchases' => 0,
    'spent' => 0.0,
    'average_order_value' => 0.0,
    'last_purchase' => null,
];

foreach ($allOrders as $order) {
    $hasPaidAmount = (float) $order['paid_amount'] > 0;
    $isLegacyCompletedPurchase = (int) $order['transaction_count'] === 0 && $order['status'] === 'completed';
    if ($hasPaidAmount || $isLegacyCompletedPurchase) {
        $stats['purchases']++;
        $stats['spent'] += $hasPaidAmount ? (float) $order['paid_amount'] : (float) $order['total_amount'];
        if ($stats['last_purchase'] === null || strtotime($order['created_at']) > strtotime($stats['last_purchase'])) {
            $stats['last_purchase'] = $order['created_at'];
        }
    }
}
$stats['average_order_value'] = $stats['purchases'] > 0 ? $stats['spent'] / $stats['purchases'] : 0;

$discountHistory = [];
try {
    $discountHistoryStmt = $pdo->prepare("
        SELECT t.transaction_id, t.discount_type, t.discount_amount, t.amount,
               t.subtotal_amount, t.created_at AS transaction_date,
               o.order_id, u.full_name AS cashier_name, d.name AS discount_name,
               d.category AS discount_category
        FROM transactions t
        JOIN orders o ON o.order_id = t.order_id
        LEFT JOIN users u ON u.user_id = o.user_id
        LEFT JOIN discounts d
               ON UPPER(d.code) = UPPER(
                   CASE
                       WHEN UPPER(t.discount_type) LIKE 'PROMO:%' THEN SUBSTRING(t.discount_type, 7)
                       ELSE t.discount_type
                   END
               )
        WHERE (o.customer_id = :customer_id
               OR (o.customer_id IS NULL AND o.customer_name = :customer_name))
          AND t.payment_status = 'paid'
          AND COALESCE(t.discount_amount, 0) > 0
        ORDER BY t.created_at DESC, t.transaction_id DESC
    ");
    $discountHistoryStmt->execute([
        ':customer_id' => $customerId,
        ':customer_name' => $customer['name'],
    ]);
    $discountHistory = $discountHistoryStmt->fetchAll();
} catch (PDOException $e) {
    error_log('Customer discount history error: ' . $e->getMessage());
    setCustomerDetailNotice('Failed to load customer discount history. Please try again.', 'error');
}

$filteredOrders = $search === '' ? $allOrders : array_values(array_filter($allOrders, function (array $order) use ($search): bool {
    $haystack = implode(' ', [
        (string) $order['order_id'],
        (string) $order['customer_name'],
        (string) $order['status'],
        (string) $order['purchased_items'],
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
    <div class="stat-card stat-stock">
        <div class="stat-icon">
            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><circle cx="12" cy="12" r="10"/><path d="M8 12h8"/><path d="M12 8v8"/></svg>
        </div>
        <div class="stat-info">
            <span class="stat-label">Average Order Value</span>
            <span class="stat-value">₱<?= number_format($stats['average_order_value'], 2) ?></span>
            <span class="supplier-meta"><?= $stats['purchases'] ?> paid/completed purchase<?= $stats['purchases'] === 1 ? '' : 's' ?></span>
        </div>
    </div>
    <div class="stat-card stat-pending">
        <div class="stat-icon">
            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><circle cx="12" cy="12" r="10"/><polyline points="12 6 12 12 16 14"/></svg>
        </div>
        <div class="stat-info">
            <span class="stat-label">Last Purchase</span>
            <span class="stat-value" style="font-size:18px;"><?= $stats['last_purchase'] ? customerDetailDate($stats['last_purchase']) : 'Not provided' ?></span>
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
                <span>Customer Since: <?= customerDetailDate($customer['created_at']) ?></span>
                <span>Updated: <?= customerDetailDate($customer['updated_at'], true) ?></span>
            </div>
        </div>

        <div class="supplier-info-grid customer-info-grid">
            <div class="supplier-info-item">
                <span class="supplier-info-label">Phone Number</span>
                <span class="supplier-info-value"><?= $customer['phone'] !== null && trim((string) $customer['phone']) !== '' ? htmlspecialchars($customer['phone']) : 'Not provided' ?></span>
            </div>
            <div class="supplier-info-item">
                <span class="supplier-info-label">Email Address</span>
                <span class="supplier-info-value"><?= $customer['email'] !== null && trim((string) $customer['email']) !== '' ? htmlspecialchars($customer['email']) : 'Not provided' ?></span>
            </div>
            <div class="supplier-info-item">
                <span class="supplier-info-label">Address</span>
                <span class="supplier-info-value"><?= customerDetailText($customer['address']) ?></span>
            </div>
            <div class="supplier-info-item">
                <span class="supplier-info-label">Status</span>
                <span class="supplier-info-value"><?= $customer['status'] === 'active' ? 'Active' : 'Inactive' ?></span>
            </div>
            <div class="supplier-info-item">
                <span class="supplier-info-label">Discount Category</span>
                <span class="supplier-info-value"><?= htmlspecialchars(customerDiscountEligibilityCategories()[$customer['discount_category']] ?? 'Regular Customer') ?></span>
            </div>
            <div class="supplier-info-item">
                <span class="supplier-info-label">Verification Status</span>
                <span class="supplier-info-value"><?= htmlspecialchars(ucfirst(str_replace('_', ' ', (string) $customer['discount_verification_status']))) ?></span>
            </div>
            <?php if ($customer['discount_category'] !== 'regular'): ?>
                <div class="supplier-info-item">
                    <span class="supplier-info-label">ID Type</span>
                    <span class="supplier-info-value"><?= !empty($customer['discount_id_type']) ? htmlspecialchars($customer['discount_id_type']) : 'Not provided' ?><?= !empty($customer['discount_id_last4']) ? ' · ending ' . htmlspecialchars((string) $customer['discount_id_last4']) : '' ?></span>
                </div>
                <div class="supplier-info-item">
                    <span class="supplier-info-label">Verification Date</span>
                    <span class="supplier-info-value"><?= customerDetailDate($customer['discount_verified_at'] ?? null) ?></span>
                </div>
                <div class="supplier-info-item">
                    <span class="supplier-info-label">Expiration Date</span>
                    <span class="supplier-info-value"><?= customerDetailDate($customer['discount_expires_at'] ?? null) ?></span>
                </div>
            <?php endif; ?>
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
                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M12 2v20M17 5H9.5a3.5 3.5 0 0 0 0 7h5a3.5 3.5 0 0 1 0 7H6"/></svg>
            </span>
            <h2>Discount History</h2>
        </div>
        <div class="card-header-right">
            <span class="customer-result-count"><?= count($discountHistory) ?> transaction<?= count($discountHistory) === 1 ? '' : 's' ?></span>
        </div>
    </div>
    <div class="card-body">
        <?php if (empty($discountHistory)): ?>
            <p class="empty-state">No paid transactions with discounts have been recorded for this customer.</p>
        <?php else: ?>
            <div class="supplier-table-wrap customer-table-wrap">
                <table class="table supplier-table customer-history-table">
                    <thead>
                        <tr>
                            <th>Transaction / Order</th>
                            <th>Date</th>
                            <th>Discount Category</th>
                            <th>Original Amount</th>
                            <th>Discount Amount</th>
                            <th>Final Amount</th>
                            <th>Cashier</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($discountHistory as $discountRow): ?>
                            <?php
                            $discountType = (string) ($discountRow['discount_type'] ?? '');
                            $discountCode = preg_replace('/^PROMO:/i', '', $discountType);
                            $category = $discountRow['discount_category'] ?? null;
                            if (!$category || $category === 'promo') {
                                $category = match (strtoupper($discountCode)) {
                                    'SENIOR' => 'senior',
                                    'PWD' => 'pwd',
                                    'STUDENT' => 'student',
                                    'EMPLOYEE' => 'employee',
                                    default => 'promo',
                                };
                            }
                            $categoryLabel = customerDiscountEligibilityCategories()[$category] ?? ($discountRow['discount_name'] ?: 'Promotion');
                            if ($category === 'promo' && $discountRow['discount_name']) {
                                $categoryLabel = $discountRow['discount_name'] . ' (' . $discountCode . ')';
                            }
                            $originalAmount = isset($discountRow['subtotal_amount']) && (float) $discountRow['subtotal_amount'] > 0
                                ? (float) $discountRow['subtotal_amount']
                                : (float) $discountRow['amount'] + (float) $discountRow['discount_amount'];
                            ?>
                            <tr>
                                <td><button type="button" class="customer-order-id customer-order-link" data-view-customer-order="<?= (int) $discountRow['order_id'] ?>">#<?= (int) $discountRow['order_id'] ?></button></td>
                                <td><?= customerDetailDate($discountRow['transaction_date'], true) ?></td>
                                <td><?= htmlspecialchars($categoryLabel) ?></td>
                                <td>₱<?= number_format($originalAmount, 2) ?></td>
                                <td>₱<?= number_format((float) $discountRow['discount_amount'], 2) ?></td>
                                <td>₱<?= number_format((float) $discountRow['amount'], 2) ?></td>
                                <td><?= !empty($discountRow['cashier_name']) ? htmlspecialchars($discountRow['cashier_name']) : 'Not provided' ?></td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        <?php endif; ?>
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
            <span class="customer-result-count">Showing <?= count($filteredOrders) ?> of <?= count($allOrders) ?> orders</span>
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
                                <th>Purchased Items</th>
                                <th>Payment</th>
                                <th>Status</th>
                                <th>Total</th>
                                <th>Details</th>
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
                                    <td class="customer-purchased-items"><?= $order['purchased_items'] !== '' ? htmlspecialchars($order['purchased_items']) : 'No items recorded' ?></td>
                                    <td>
                                        <span><?= $order['payment_method'] !== null && $order['payment_method'] !== '' ? htmlspecialchars(strtolower((string) $order['payment_method']) === 'qrph' ? 'QRPh' : ucfirst($order['payment_method'])) : 'Not provided' ?></span>
                                        <?php if ($order['payment_status'] !== null): ?>
                                            <span class="supplier-meta"><?= htmlspecialchars(ucfirst((string) $order['payment_status'])) ?></span>
                                        <?php endif; ?>
                                    </td>
                                    <td><span class="badge <?= $badgeClass ?>"><?= htmlspecialchars($statusLabels[$orderStatus] ?? ucfirst((string) $orderStatus)) ?></span></td>
                                    <td>₱<?= number_format((float) $order['total_amount'], 2) ?></td>
                                    <td>
                                        <button type="button" class="btn-icon" data-view-customer-order="<?= (int) $order['order_id'] ?>" title="View order details" aria-label="View order #<?= (int) $order['order_id'] ?>">
                                            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" style="width:15px;height:15px;"><path d="M1 12s4-8 11-8 11 8 11 8-4 8-11 8-11-8-11-8z"/><circle cx="12" cy="12" r="3"/></svg>
                                        </button>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            <?php endif; ?>
        <?php endif; ?>
    </div>
</div>

<div class="modal-overlay" id="customerOrderModal">
    <div class="modal customer-order-details-modal" role="dialog" aria-modal="true" aria-labelledby="customerOrderModalTitle">
        <div class="modal-header">
            <h2 id="customerOrderModalTitle">Order Details</h2>
            <button type="button" class="modal-close" data-close-customer-order aria-label="Close">&times;</button>
        </div>
        <div class="modal-body" id="customerOrderModalBody">
            <p class="empty-state">Select an order to view its details.</p>
        </div>
        <div class="modal-footer">
            <button type="button" class="btn-outline" data-close-customer-order>Close</button>
        </div>
    </div>
</div>

<script>
(function () {
    var modal = document.getElementById('customerOrderModal');
    var body = document.getElementById('customerOrderModalBody');
    if (!modal || !body) {
        return;
    }

    var closeModal = function () {
        modal.classList.remove('open');
        document.body.classList.remove('modal-open');
    };

    modal.querySelectorAll('[data-close-customer-order]').forEach(function (button) {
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

    var addText = function (parent, tag, text, className) {
        var element = document.createElement(tag);
        element.textContent = text;
        if (className) {
            element.className = className;
        }
        parent.appendChild(element);
        return element;
    };

    document.querySelectorAll('[data-view-customer-order]').forEach(function (button) {
        button.addEventListener('click', function () {
            var orderId = button.dataset.viewCustomerOrder;
            modal.classList.add('open');
            document.body.classList.add('modal-open');
            body.replaceChildren();
            addText(body, 'p', 'Loading order details...', 'empty-state');

            var url = <?= json_encode(BASE_URL . '/modules/orders/orders.php?action=get_order_details&id=') ?> + encodeURIComponent(orderId);
            fetch(url, { headers: { Accept: 'application/json' } })
                .then(function (response) {
                    if (!response.ok) {
                        throw new Error('Unable to load order details.');
                    }
                    return response.json();
                })
                .then(function (result) {
                    if (!result.success || !result.order) {
                        throw new Error(result.error || 'Unable to load order details.');
                    }

                    var order = result.order;
                    body.replaceChildren();
                    var summary = document.createElement('div');
                    summary.className = 'customer-order-modal-summary';
                    addText(summary, 'strong', 'Order #' + order.order_id);
                    addText(summary, 'span', order.customer_name || 'Walk-in Customer');
                    addText(summary, 'span', 'Date: ' + (order.created_at || 'Not provided'));
                    addText(summary, 'span', 'Status: ' + (order.status || 'Not provided'));
                    addText(summary, 'span', 'Payment: ' + (order.payment_method || 'Not provided'));
                    addText(summary, 'span', 'Total: ₱' + Number(order.total_amount || 0).toFixed(2));
                    body.appendChild(summary);

                    addText(body, 'h3', 'Purchased Items', 'customer-order-modal-heading');
                    if (!Array.isArray(order.items) || order.items.length === 0) {
                        addText(body, 'p', 'No item details recorded for this order.', 'empty-state');
                        return;
                    }

                    var list = document.createElement('div');
                    list.className = 'customer-order-modal-items';
                    order.items.forEach(function (item) {
                        var itemCard = document.createElement('div');
                        itemCard.className = 'customer-order-modal-item';
                        var itemTitle = (item.product_name || 'Product') + ' × ' + (item.quantity || 1);
                        addText(itemCard, 'strong', itemTitle);
                        addText(itemCard, 'span', '₱' + (Number(item.price || 0) * Number(item.quantity || 1)).toFixed(2));
                        var options = [item.size, item.temperature, item.sugar_level ? item.sugar_level + ' sugar' : '', item.ice_level ? item.ice_level + ' ice' : '', item.instructions]
                            .filter(Boolean)
                            .join(' · ');
                        if (options) {
                            addText(itemCard, 'p', options);
                        }
                        if (Array.isArray(item.addons) && item.addons.length) {
                            addText(itemCard, 'p', 'Add-ons: ' + item.addons.map(function (addon) {
                                return addon.addon_name;
                            }).join(', '));
                        }
                        list.appendChild(itemCard);
                    });
                    body.appendChild(list);
                })
                .catch(function (error) {
                    body.replaceChildren();
                    addText(body, 'p', error.message || 'Unable to load order details.', 'empty-state');
                });
        });
    });
})();
</script>

<?php require_once __DIR__ . '/../../includes/dashboard_footer.php'; ?>
