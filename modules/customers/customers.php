<?php
require_once __DIR__ . '/../../config/session.php';
require_once __DIR__ . '/../../config/constants.php';
require_once __DIR__ . '/../../config/database.php';
require_once __DIR__ . '/../../includes/functions.php';
require_once __DIR__ . '/../../includes/auth.php';
requireLogin();

function setCustomerNotice(string $message, string $type = 'success'): void
{
    $_SESSION['customer_notice'] = ['message' => $message, 'type' => $type];
}

function pullCustomerNotice(): ?array
{
    if (!isset($_SESSION['customer_notice'])) {
        return null;
    }

    $notice = $_SESSION['customer_notice'];
    unset($_SESSION['customer_notice']);

    if (!is_array($notice) || !isset($notice['message'])) {
        return ['message' => (string) $notice, 'type' => 'success'];
    }

    return [
        'message' => (string) $notice['message'],
        'type' => ($notice['type'] ?? 'success') === 'error' ? 'error' : 'success',
    ];
}

function customerCsrfToken(): string
{
    if (empty($_SESSION['customer_csrf_token'])) {
        $_SESSION['customer_csrf_token'] = bin2hex(random_bytes(32));
    }

    return (string) $_SESSION['customer_csrf_token'];
}

function customerCsrfField(): string
{
    return '<input type="hidden" name="csrf_token" value="' . htmlspecialchars(customerCsrfToken(), ENT_QUOTES, 'UTF-8') . '">';
}

function verifyCustomerCsrf(string $token): bool
{
    return !empty($_SESSION['customer_csrf_token']) && hash_equals((string) $_SESSION['customer_csrf_token'], $token);
}

function customerRequestString(array $data, string $key, string $default = ''): string
{
    $value = $data[$key] ?? $default;
    return is_scalar($value) ? trim((string) $value) : $default;
}

function customerDate(?string $date, bool $includeTime = false): string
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

function customerMoney($amount): string
{
    return number_format((float) $amount, 2);
}

function validateCustomerForm(PDO $pdo, array $form, int $customerId): array
{
    $errors = [];

    if ($customerId > 0) {
        $stmt = $pdo->prepare("SELECT customer_id FROM customers WHERE customer_id = ? LIMIT 1");
        $stmt->execute([$customerId]);
        if (!$stmt->fetch()) {
            $errors[] = 'Customer not found.';
        }
    }

    if ($form['name'] === '') {
        $errors[] = 'Customer name is required.';
    } elseif (strlen($form['name']) > 100) {
        $errors[] = 'Customer name must not exceed 100 characters.';
    } else {
        $stmt = $pdo->prepare("SELECT customer_id FROM customers WHERE name = ? AND customer_id <> ? LIMIT 1");
        $stmt->execute([$form['name'], $customerId]);
        if ($stmt->fetch()) {
            $errors[] = 'A customer with this name already exists.';
        }
    }

    if ($form['email'] !== '') {
        if (strlen($form['email']) > 100) {
            $errors[] = 'Email address must not exceed 100 characters.';
        } elseif (!filter_var($form['email'], FILTER_VALIDATE_EMAIL)) {
            $errors[] = 'Email address must be valid.';
        } else {
            $stmt = $pdo->prepare("SELECT customer_id FROM customers WHERE email = ? AND customer_id <> ? LIMIT 1");
            $stmt->execute([$form['email'], $customerId]);
            if ($stmt->fetch()) {
                $errors[] = 'A customer with this email already exists.';
            }
        }
    }

    if ($form['phone'] !== '') {
        if (strlen($form['phone']) > 20) {
            $errors[] = 'Contact number must not exceed 20 characters.';
        } elseif (!preg_match('/^[0-9+\-().\s]+$/', $form['phone'])) {
            $errors[] = 'Contact number contains invalid characters.';
        } elseif (strlen(preg_replace('/\D/', '', $form['phone'])) < 7) {
            $errors[] = 'Contact number must contain at least 7 digits.';
        }
    }

    if (strlen($form['address']) > 500) {
        $errors[] = 'Address must not exceed 500 characters.';
    }

    if (strlen($form['notes']) > 2000) {
        $errors[] = 'Notes must not exceed 2000 characters.';
    }

    if (!in_array($form['status'], ['active', 'inactive'], true)) {
        $errors[] = 'Invalid customer status.';
    }

    return $errors;
}

$blankCustomerForm = [
    'name' => '',
    'email' => '',
    'phone' => '',
    'address' => '',
    'notes' => '',
    'status' => 'active',
];

$requestMethod = $_SERVER['REQUEST_METHOD'] ?? 'GET';
$action = customerRequestString($_POST, 'action', customerRequestString($_GET, 'action'));

if ($requestMethod === 'POST' && !verifyCustomerCsrf(customerRequestString($_POST, 'csrf_token'))) {
    setCustomerNotice('Your session expired. Please try again.', 'error');
    redirect(BASE_URL . '/modules/customers/customers.php');
}

if ($requestMethod === 'POST' && $action === 'delete_customer') {
    $customerId = (int) customerRequestString($_POST, 'customer_id');

    if ($customerId <= 0) {
        setCustomerNotice('Invalid customer.', 'error');
        redirect(BASE_URL . '/modules/customers/customers.php');
    }

    try {
        $stmt = $pdo->prepare("
            SELECT c.name,
                   (
                       SELECT COUNT(*) FROM orders o
                       WHERE o.customer_id = c.customer_id
                          OR (o.customer_id IS NULL AND o.customer_name = c.name)
                   ) AS order_count
            FROM customers c
            WHERE c.customer_id = ?
            LIMIT 1
        ");
        $stmt->execute([$customerId]);
        $customer = $stmt->fetch();

        if (!$customer) {
            setCustomerNotice('Customer not found.', 'error');
            redirect(BASE_URL . '/modules/customers/customers.php');
        }

        if ((int) $customer['order_count'] > 0) {
            setCustomerNotice(
                'Cannot delete ' . $customer['name'] . ' because ' . $customer['order_count'] . ' order(s) are linked to this customer. Deactivate the customer instead to preserve history.',
                'error'
            );
            redirect(BASE_URL . '/modules/customers/customers.php');
        }

        $pdo->beginTransaction();
        $stmt = $pdo->prepare("DELETE FROM customers WHERE customer_id = ?");
        $stmt->execute([$customerId]);
        $pdo->commit();

        setCustomerNotice('Customer ' . $customer['name'] . ' deleted successfully.');
    } catch (PDOException $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        error_log('Customer delete error: ' . $e->getMessage());
        setCustomerNotice('Failed to delete customer. Please try again.', 'error');
    }

    redirect(BASE_URL . '/modules/customers/customers.php');
}

if ($requestMethod === 'POST' && $action === 'toggle_customer_status') {
    $customerId = (int) customerRequestString($_POST, 'customer_id');
    $status = customerRequestString($_POST, 'status');

    if ($customerId <= 0 || !in_array($status, ['active', 'inactive'], true)) {
        setCustomerNotice('Invalid customer status request.', 'error');
        redirect(BASE_URL . '/modules/customers/customers.php');
    }

    try {
        $stmt = $pdo->prepare("UPDATE customers SET status = ? WHERE customer_id = ?");
        $stmt->execute([$status, $customerId]);

        if ($stmt->rowCount() === 0) {
            setCustomerNotice('Customer not found.', 'error');
        } else {
            setCustomerNotice($status === 'active' ? 'Customer activated successfully.' : 'Customer deactivated successfully.');
        }
    } catch (PDOException $e) {
        error_log('Customer status error: ' . $e->getMessage());
        setCustomerNotice('Failed to update customer status. Please try again.', 'error');
    }

    redirect(BASE_URL . '/modules/customers/customers.php');
}

if ($requestMethod === 'POST' && in_array($action, ['add_customer', 'update_customer'], true)) {
    $isEdit = $action === 'update_customer';
    $customerId = $isEdit ? (int) customerRequestString($_POST, 'customer_id') : 0;

    $form = [
        'customer_id' => $customerId,
        'name' => customerRequestString($_POST, 'name'),
        'email' => customerRequestString($_POST, 'email'),
        'phone' => customerRequestString($_POST, 'phone'),
        'address' => customerRequestString($_POST, 'address'),
        'notes' => customerRequestString($_POST, 'notes'),
        'status' => customerRequestString($_POST, 'status', 'active'),
    ];

    $errors = validateCustomerForm($pdo, $form, $customerId);

    if (empty($errors)) {
        $email = $form['email'] !== '' ? $form['email'] : null;
        $phone = $form['phone'] !== '' ? $form['phone'] : null;
        $address = $form['address'] !== '' ? $form['address'] : null;
        $notes = $form['notes'] !== '' ? $form['notes'] : null;

        try {
            if ($isEdit) {
                $stmt = $pdo->prepare("
                    UPDATE customers
                    SET name = ?, email = ?, phone = ?, address = ?, notes = ?, status = ?
                    WHERE customer_id = ?
                ");
                $stmt->execute([
                    $form['name'],
                    $email,
                    $phone,
                    $address,
                    $notes,
                    $form['status'],
                    $customerId,
                ]);
                setCustomerNotice('Customer updated successfully.');
            } else {
                $stmt = $pdo->prepare("
                    INSERT INTO customers (name, email, phone, address, notes, status)
                    VALUES (?, ?, ?, ?, ?, ?)
                ");
                $stmt->execute([
                    $form['name'],
                    $email,
                    $phone,
                    $address,
                    $notes,
                    $form['status'],
                ]);
                setCustomerNotice('Customer added successfully.');
            }

            redirect(BASE_URL . '/modules/customers/customers.php');
        } catch (PDOException $e) {
            error_log('Customer save error: ' . $e->getMessage());
            if ((string) $e->getCode() === '23000') {
                $errors[] = 'A customer with this name or email already exists.';
            } else {
                $errors[] = 'Failed to save customer. Please try again.';
            }
        }
    }

    $formKey = $isEdit ? 'edit' : 'add';
    $_SESSION['customer_form_errors'] = [$formKey => $errors];
    $_SESSION['customer_form_data'] = [$formKey => $form];
    setCustomerNotice('Please correct the highlighted fields.', 'error');
    redirect(BASE_URL . '/modules/customers/customers.php?open=' . $formKey);
}

$formErrors = $_SESSION['customer_form_errors'] ?? [];
$formData = $_SESSION['customer_form_data'] ?? [];
unset($_SESSION['customer_form_errors'], $_SESSION['customer_form_data']);

$addErrors = $formErrors['add'] ?? [];
$editErrors = $formErrors['edit'] ?? [];
$addForm = array_merge($blankCustomerForm, $formData['add'] ?? []);
$editForm = array_merge(['customer_id' => 0], $blankCustomerForm, $formData['edit'] ?? []);

$search = customerRequestString($_GET, 'q');
$statusFilter = customerRequestString($_GET, 'status');
if (!in_array($statusFilter, ['active', 'inactive'], true)) {
    $statusFilter = '';
}

$purchaseFilter = customerRequestString($_GET, 'purchase');
if (!in_array($purchaseFilter, ['with_orders', 'no_orders'], true)) {
    $purchaseFilter = '';
}

$hasFilters = $search !== '' || $statusFilter !== '' || $purchaseFilter !== '';
$statusOptions = ['active' => 'Active', 'inactive' => 'Inactive'];
$purchaseOptions = ['with_orders' => 'With Purchases', 'no_orders' => 'No Purchases'];

$stats = [
    'total' => 0,
    'active' => 0,
    'inactive' => 0,
    'with_orders' => 0,
];

try {
    $statusRows = $pdo->query("SELECT status FROM customers")->fetchAll();
    $stats['total'] = count($statusRows);

    foreach ($statusRows as $statusRow) {
        if ($statusRow['status'] === 'active') {
            $stats['active']++;
        } else {
            $stats['inactive']++;
        }
    }
} catch (PDOException $e) {
    error_log('Customer stats error: ' . $e->getMessage());
    setCustomerNotice('Failed to load customer statistics. Please try again.', 'error');
}

try {
    $stats['with_orders'] = (int) $pdo->query("
        SELECT COUNT(*)
        FROM customers c
        WHERE EXISTS (
            SELECT 1 FROM orders o
            WHERE o.customer_id = c.customer_id
               OR (o.customer_id IS NULL AND o.customer_name = c.name)
        )
    ")->fetchColumn();
} catch (PDOException $e) {
    error_log('Customer purchase stats error: ' . $e->getMessage());
    setCustomerNotice('Failed to load customer statistics. Please try again.', 'error');
}

$customerSql = "
    SELECT c.*,
           (
               SELECT COUNT(*) FROM orders o
               WHERE o.customer_id = c.customer_id
                  OR (o.customer_id IS NULL AND o.customer_name = c.name)
           ) AS order_count,
           (
               SELECT COALESCE(SUM(o.total_amount), 0) FROM orders o
               WHERE o.customer_id = c.customer_id
                  OR (o.customer_id IS NULL AND o.customer_name = c.name)
           ) AS total_spent,
           (
               SELECT MAX(o.created_at) FROM orders o
               WHERE o.customer_id = c.customer_id
                  OR (o.customer_id IS NULL AND o.customer_name = c.name)
           ) AS last_order_at
    FROM customers c
    WHERE 1 = 1
";
$customerParams = [];

if ($search !== '') {
    $customerSql .= " AND CONCAT_WS(' ', c.name, c.email, c.phone, c.address, c.notes, c.status) LIKE :search";
    $customerParams[':search'] = '%' . $search . '%';
}

if ($statusFilter !== '') {
    $customerSql .= " AND c.status = :status";
    $customerParams[':status'] = $statusFilter;
}

if ($purchaseFilter === 'with_orders') {
    $customerSql .= " HAVING order_count > 0";
} elseif ($purchaseFilter === 'no_orders') {
    $customerSql .= " HAVING order_count = 0";
}

$customerSql .= " ORDER BY c.status ASC, c.name ASC";

$filteredCustomers = [];
try {
    $stmt = $pdo->prepare($customerSql);
    $stmt->execute($customerParams);
    $filteredCustomers = $stmt->fetchAll();
} catch (PDOException $e) {
    error_log('Customer list error: ' . $e->getMessage());
    setCustomerNotice('Failed to load customers. Please try again.', 'error');
}

$openRequested = customerRequestString($_GET, 'open');
$openAddModal = $openRequested === 'add' || !empty($addErrors);
$openEditModal = $openRequested === 'edit' || !empty($editErrors);

require_once __DIR__ . '/../../includes/dashboard_header.php';
?>

<div class="page-header">
    <div class="page-header-left">
        <h1>Customers</h1>
        <p>Manage customer contacts, purchase activity, and account status</p>
        <div class="page-header-accent"></div>
    </div>
    <div class="page-header-actions">
        <button type="button" class="btn-primary" style="width:auto;" data-open-modal="addCustomerModal">
            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" style="width:16px;height:16px;"><line x1="12" y1="5" x2="12" y2="19"/><line x1="5" y1="12" x2="19" y2="12"/></svg>
            Add Customer
        </button>
    </div>
</div>

<?php if ($notice = pullCustomerNotice()): ?>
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
            <span class="stat-label">Total Customers</span>
            <span class="stat-value"><?= $stats['total'] ?></span>
        </div>
    </div>
    <div class="stat-card stat-orders">
        <div class="stat-icon">
            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><polyline points="20 6 9 17 4 12"/></svg>
        </div>
        <div class="stat-info">
            <span class="stat-label">Active Customers</span>
            <span class="stat-value"><?= $stats['active'] ?></span>
        </div>
    </div>
    <div class="stat-card stat-stock">
        <div class="stat-icon">
            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><circle cx="12" cy="12" r="10"/><line x1="15" y1="9" x2="9" y2="15"/><line x1="9" y1="9" x2="15" y2="15"/></svg>
        </div>
        <div class="stat-info">
            <span class="stat-label">Inactive Customers</span>
            <span class="stat-value"><?= $stats['inactive'] ?></span>
        </div>
    </div>
    <div class="stat-card stat-pending">
        <div class="stat-icon">
            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M21 16V8a2 2 0 0 0-1-1.73l-7-4a2 2 0 0 0-2 0l-7 4A2 2 0 0 0 3 8v8a2 2 0 0 0 1 1.73l7 4a2 2 0 0 0 2 0l7-4A2 2 0 0 0 21 16z"/></svg>
        </div>
        <div class="stat-info">
            <span class="stat-label">Customers With Purchases</span>
            <span class="stat-value"><?= $stats['with_orders'] ?></span>
        </div>
    </div>
</div>

<div class="card card-full">
    <div class="card-header">
        <div class="card-header-left">
            <span class="card-header-icon">
                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M17 21v-2a4 4 0 0 0-4-4H5a4 4 0 0 0-4 4v2"/><circle cx="9" cy="7" r="4"/><path d="M23 21v-2a4 4 0 0 0-3-3.87"/><path d="M16 3.13a4 4 0 0 1 0 7.75"/></svg>
            </span>
            <h2>Customer Directory</h2>
        </div>
        <div class="card-header-right">
            <span class="customer-result-count">Showing <?= count($filteredCustomers) ?> of <?= $stats['total'] ?></span>
        </div>
    </div>
    <div class="card-body">
        <form method="get" class="supplier-filters customer-filters" action="<?= BASE_URL ?>/modules/customers/customers.php" role="search">
            <div class="supplier-search customer-search">
                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><circle cx="11" cy="11" r="8"/><line x1="21" y1="21" x2="16.65" y2="16.65"/></svg>
                <input type="search" name="q" value="<?= htmlspecialchars($search) ?>" placeholder="Search name, phone, email, address..." aria-label="Search customers">
            </div>
            <select name="status" class="supplier-filter-select customer-filter-select" aria-label="Filter by status">
                <option value="">All Statuses</option>
                <?php foreach ($statusOptions as $statusValue => $statusLabel): ?>
                    <option value="<?= htmlspecialchars($statusValue) ?>" <?= $statusFilter === $statusValue ? 'selected' : '' ?>><?= htmlspecialchars($statusLabel) ?></option>
                <?php endforeach; ?>
            </select>
            <select name="purchase" class="supplier-filter-select customer-filter-select" aria-label="Filter by purchase history">
                <option value="">All Customers</option>
                <?php foreach ($purchaseOptions as $purchaseValue => $purchaseLabel): ?>
                    <option value="<?= htmlspecialchars($purchaseValue) ?>" <?= $purchaseFilter === $purchaseValue ? 'selected' : '' ?>><?= htmlspecialchars($purchaseLabel) ?></option>
                <?php endforeach; ?>
            </select>
            <div class="supplier-filter-actions customer-filter-actions">
                <button type="submit" class="btn-outline supplier-filter-btn customer-filter-btn">Filter</button>
                <?php if ($hasFilters): ?>
                    <a href="<?= BASE_URL ?>/modules/customers/customers.php" class="btn-outline supplier-filter-btn customer-filter-btn">Reset</a>
                <?php endif; ?>
            </div>
        </form>

        <?php if ($stats['total'] === 0): ?>
            <p class="empty-state">No customers registered yet. Add your first customer to get started.</p>
        <?php elseif (empty($filteredCustomers)): ?>
            <p class="empty-state">No customers match your search or filters. <a href="<?= BASE_URL ?>/modules/customers/customers.php" class="customer-clear-link">Clear filters</a></p>
        <?php else: ?>
            <div class="supplier-table-wrap customer-table-wrap">
                <table class="table supplier-table customer-table">
                    <thead>
                        <tr>
                            <th>ID</th>
                            <th>Customer</th>
                            <th>Contact</th>
                            <th>Address</th>
                            <th>Purchases</th>
                            <th>Status</th>
                            <th>Dates</th>
                            <th class="table-actions-heading">Actions</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($filteredCustomers as $customer): ?>
                            <?php
                            $isActive = $customer['status'] === 'active';
                            $orderCount = (int) $customer['order_count'];
                            $address = trim((string) ($customer['address'] ?? ''));
                            ?>
                            <tr>
                                <td><?= (int) $customer['customer_id'] ?></td>
                                <td>
                                    <div class="customer-name"><?= htmlspecialchars($customer['name']) ?></div>
                                    <div class="supplier-meta"><?= $customer['email'] !== null && $customer['email'] !== '' ? htmlspecialchars($customer['email']) : 'No email on file' ?></div>
                                </td>
                                <td>
                                    <div class="customer-contact">
                                        <span><?= $customer['phone'] !== null && $customer['phone'] !== '' ? htmlspecialchars($customer['phone']) : '—' ?></span>
                                        <span class="supplier-meta"><?= $orderCount > 0 ? 'Registered buyer' : 'No purchases yet' ?></span>
                                    </div>
                                </td>
                                <td>
                                    <span class="customer-address"><?= $address !== '' ? htmlspecialchars($address) : '—' ?></span>
                                </td>
                                <td>
                                    <div class="customer-purchases">
                                        <span class="supplier-ingredient-count"><?= $orderCount ?></span>
                                        <span class="supplier-meta">order<?= $orderCount === 1 ? '' : 's' ?> · ₱<?= customerMoney($customer['total_spent']) ?></span>
                                        <?php if ($customer['last_order_at']): ?>
                                            <span class="supplier-meta">Last: <?= customerDate($customer['last_order_at']) ?></span>
                                        <?php endif; ?>
                                    </div>
                                </td>
                                <td>
                                    <span class="badge <?= $isActive ? 'badge-instock' : 'badge-inactive' ?>"><?= $isActive ? 'Active' : 'Inactive' ?></span>
                                </td>
                                <td>
                                    <div class="supplier-dates">
                                        <span>Added: <?= customerDate($customer['created_at'], true) ?></span>
                                        <span>Updated: <?= customerDate($customer['updated_at'], true) ?></span>
                                    </div>
                                </td>
                                <td>
                                    <div class="row-actions">
                                        <a class="btn-icon" href="<?= BASE_URL ?>/modules/customers/customer_details.php?id=<?= (int) $customer['customer_id'] ?>" title="View customer details" aria-label="View <?= htmlspecialchars($customer['name']) ?>">
                                            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" style="width:15px;height:15px;"><path d="M1 12s4-8 11-8 11 8 11 8-4 8-11 8-11-8-11-8z"/><circle cx="12" cy="12" r="3"/></svg>
                                        </a>
                                        <button type="button" class="edit-row-btn" title="Edit customer" aria-label="Edit <?= htmlspecialchars($customer['name']) ?>" data-edit-customer data-id="<?= (int) $customer['customer_id'] ?>" data-name="<?= htmlspecialchars($customer['name'], ENT_QUOTES) ?>" data-email="<?= htmlspecialchars($customer['email'] ?? '', ENT_QUOTES) ?>" data-phone="<?= htmlspecialchars($customer['phone'] ?? '', ENT_QUOTES) ?>" data-address="<?= htmlspecialchars($customer['address'] ?? '', ENT_QUOTES) ?>" data-notes="<?= htmlspecialchars($customer['notes'] ?? '', ENT_QUOTES) ?>" data-status="<?= htmlspecialchars($customer['status'], ENT_QUOTES) ?>">
                                            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" style="width:15px;height:15px;"><path d="M12 20h9"/><path d="M16.5 3.5a2.121 2.121 0 0 1 3 3L7 19l-4 1 1-4 12.5-12.5z"/></svg>
                                        </button>
                                        <form method="post" class="inline-delete-form" action="<?= BASE_URL ?>/modules/customers/customers.php"<?= $isActive ? ' onsubmit="return confirm(\'Deactivate this customer? Existing orders and history will be preserved.\');"' : '' ?>>
                                            <?= customerCsrfField() ?>
                                            <input type="hidden" name="action" value="toggle_customer_status">
                                            <input type="hidden" name="customer_id" value="<?= (int) $customer['customer_id'] ?>">
                                            <input type="hidden" name="status" value="<?= $isActive ? 'inactive' : 'active' ?>">
                                            <button type="submit" class="btn-icon <?= $isActive ? 'customer-status-btn' : 'btn-icon-success' ?>" title="<?= $isActive ? 'Deactivate customer' : 'Activate customer' ?>" aria-label="<?= $isActive ? 'Deactivate' : 'Activate' ?> <?= htmlspecialchars($customer['name']) ?>">
                                                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" style="width:15px;height:15px;"><path d="M18.36 6.64a9 9 0 1 1-12.73 0"/><line x1="12" y1="2" x2="12" y2="12"/></svg>
                                            </button>
                                        </form>
                                        <form method="post" class="inline-delete-form" action="<?= BASE_URL ?>/modules/customers/customers.php" data-confirm="Delete &quot;<?= htmlspecialchars($customer['name'], ENT_QUOTES) ?>&quot;? Customers with orders cannot be deleted. This cannot be undone.">
                                            <?= customerCsrfField() ?>
                                            <input type="hidden" name="action" value="delete_customer">
                                            <input type="hidden" name="customer_id" value="<?= (int) $customer['customer_id'] ?>">
                                            <button type="submit" class="btn-icon btn-icon-danger" title="Delete customer" aria-label="Delete <?= htmlspecialchars($customer['name']) ?>">
                                                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" style="width:15px;height:15px;"><polyline points="3 6 5 6 21 6"/><path d="M19 6l-1 14a2 2 0 0 1-2 2H8a2 2 0 0 1-2-2L5 6"/><path d="M10 11v6M14 11v6"/><path d="M9 6V4a1 1 0 0 1 1-1h4a1 1 0 0 1 1 1v2"/></svg>
                                            </button>
                                        </form>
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

<div class="modal-overlay<?= $openAddModal ? ' open' : '' ?>" id="addCustomerModal">
    <div class="modal" role="dialog" aria-modal="true" aria-labelledby="addCustomerTitle">
        <div class="modal-header">
            <h2 id="addCustomerTitle">Add Customer</h2>
            <button type="button" class="modal-close" data-close-modal aria-label="Close">&times;</button>
        </div>
        <form method="post" class="modal-form" action="<?= BASE_URL ?>/modules/customers/customers.php">
            <?= customerCsrfField() ?>
            <input type="hidden" name="action" value="add_customer">
            <div class="modal-body">
                <?php if (!empty($addErrors)): ?>
                    <div class="form-errors">
                        <?php foreach ($addErrors as $error): ?>
                            <p><?= htmlspecialchars($error) ?></p>
                        <?php endforeach; ?>
                    </div>
                <?php endif; ?>

                <div class="form-grid">
                    <div class="form-group">
                        <label for="addCustomerName">Customer Name</label>
                        <input type="text" id="addCustomerName" name="name" maxlength="100" value="<?= htmlspecialchars($addForm['name']) ?>" required>
                    </div>
                    <div class="form-group">
                        <label for="addCustomerPhone">Contact Number</label>
                        <input type="tel" id="addCustomerPhone" name="phone" maxlength="20" value="<?= htmlspecialchars($addForm['phone']) ?>" placeholder="+63 912 345 6789">
                    </div>
                    <div class="form-group full">
                        <label for="addCustomerEmail">Email Address</label>
                        <input type="email" id="addCustomerEmail" name="email" maxlength="100" value="<?= htmlspecialchars($addForm['email']) ?>" placeholder="customer@example.com">
                    </div>
                    <div class="form-group full">
                        <label for="addCustomerAddress">Address</label>
                        <textarea id="addCustomerAddress" name="address" rows="2" maxlength="500"><?= htmlspecialchars($addForm['address']) ?></textarea>
                    </div>
                    <div class="form-group full">
                        <label for="addCustomerNotes">Notes</label>
                        <textarea id="addCustomerNotes" name="notes" rows="2" maxlength="2000"><?= htmlspecialchars($addForm['notes']) ?></textarea>
                    </div>
                </div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn-outline" data-close-modal>Cancel</button>
                <button type="submit" class="btn-primary">Add Customer</button>
            </div>
        </form>
    </div>
</div>

<div class="modal-overlay<?= $openEditModal ? ' open' : '' ?>" id="editCustomerModal">
    <div class="modal" role="dialog" aria-modal="true" aria-labelledby="editCustomerTitle">
        <div class="modal-header">
            <h2 id="editCustomerTitle">Edit Customer</h2>
            <button type="button" class="modal-close" data-close-modal aria-label="Close">&times;</button>
        </div>
        <form method="post" class="modal-form" action="<?= BASE_URL ?>/modules/customers/customers.php">
            <?= customerCsrfField() ?>
            <input type="hidden" name="action" value="update_customer">
            <input type="hidden" name="customer_id" value="<?= (int) ($editForm['customer_id'] ?? 0) ?>">
            <div class="modal-body">
                <?php if (!empty($editErrors)): ?>
                    <div class="form-errors">
                        <?php foreach ($editErrors as $error): ?>
                            <p><?= htmlspecialchars($error) ?></p>
                        <?php endforeach; ?>
                    </div>
                <?php endif; ?>

                <div class="form-grid">
                    <div class="form-group">
                        <label for="editCustomerName">Customer Name</label>
                        <input type="text" id="editCustomerName" name="name" maxlength="100" value="<?= htmlspecialchars($editForm['name'] ?? '') ?>" required>
                    </div>
                    <div class="form-group">
                        <label for="editCustomerPhone">Contact Number</label>
                        <input type="tel" id="editCustomerPhone" name="phone" maxlength="20" value="<?= htmlspecialchars($editForm['phone'] ?? '') ?>" placeholder="+63 912 345 6789">
                    </div>
                    <div class="form-group">
                        <label for="editCustomerEmail">Email Address</label>
                        <input type="email" id="editCustomerEmail" name="email" maxlength="100" value="<?= htmlspecialchars($editForm['email'] ?? '') ?>" placeholder="customer@example.com">
                    </div>
                    <div class="form-group">
                        <label for="editCustomerStatus">Status</label>
                        <select id="editCustomerStatus" name="status">
                            <?php foreach ($statusOptions as $statusValue => $statusLabel): ?>
                                <option value="<?= htmlspecialchars($statusValue) ?>" <?= ($editForm['status'] ?? 'active') === $statusValue ? 'selected' : '' ?>><?= htmlspecialchars($statusLabel) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="form-group full">
                        <label for="editCustomerAddress">Address</label>
                        <textarea id="editCustomerAddress" name="address" rows="2" maxlength="500"><?= htmlspecialchars($editForm['address'] ?? '') ?></textarea>
                    </div>
                    <div class="form-group full">
                        <label for="editCustomerNotes">Notes</label>
                        <textarea id="editCustomerNotes" name="notes" rows="2" maxlength="2000"><?= htmlspecialchars($editForm['notes'] ?? '') ?></textarea>
                    </div>
                </div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn-outline" data-close-modal>Cancel</button>
                <button type="submit" class="btn-primary">Save Changes</button>
            </div>
        </form>
    </div>
</div>

<script>
(function () {
    var setupModal = function (modal) {
        if (!modal) {
            return;
        }

        var openModal = function () {
            modal.classList.add('open');
            document.body.classList.add('modal-open');
        };

        var closeModal = function () {
            modal.classList.remove('open');
            document.body.classList.remove('modal-open');
        };

        modal.querySelectorAll('[data-close-modal]').forEach(function (button) {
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

        if (modal.classList.contains('open')) {
            document.body.classList.add('modal-open');
        }

        return {
            open: openModal,
            close: closeModal
        };
    };

    var addModal = document.getElementById('addCustomerModal');
    var addModalControls = setupModal(addModal);

    document.querySelectorAll('[data-open-modal="addCustomerModal"]').forEach(function (button) {
        button.addEventListener('click', function () {
            if (addModalControls) {
                addModalControls.open();
            }
        });
    });

    var editModal = document.getElementById('editCustomerModal');
    var editModalControls = setupModal(editModal);
    var editForm = editModal ? editModal.querySelector('form') : null;

    document.querySelectorAll('[data-edit-customer]').forEach(function (button) {
        button.addEventListener('click', function () {
            if (!editForm || !editModalControls) {
                return;
            }

            var fields = editForm.elements;
            fields['customer_id'].value = button.dataset.id || '';
            fields['name'].value = button.dataset.name || '';
            fields['phone'].value = button.dataset.phone || '';
            fields['email'].value = button.dataset.email || '';
            fields['address'].value = button.dataset.address || '';
            fields['notes'].value = button.dataset.notes || '';
            fields['status'].value = button.dataset.status || 'active';

            var errorBox = editModal.querySelector('.form-errors');
            if (errorBox) {
                errorBox.remove();
            }

            editModalControls.open();
        });
    });

    document.querySelectorAll('form[data-confirm]').forEach(function (form) {
        form.addEventListener('submit', function (event) {
            if (!window.confirm(form.dataset.confirm || 'Are you sure?')) {
                event.preventDefault();
            }
        });
    });

    document.querySelectorAll('form.modal-form, form.inline-delete-form').forEach(function (form) {
        form.addEventListener('submit', function (event) {
            if (event.defaultPrevented) {
                return;
            }

            var button = form.querySelector('[type="submit"]');
            if (button && !button.disabled) {
                button.disabled = true;
                button.textContent = 'Please wait...';
            }
        });
    });
})();
</script>

<?php require_once __DIR__ . '/../../includes/dashboard_footer.php'; ?>
