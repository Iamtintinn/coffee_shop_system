<?php
require_once __DIR__ . '/../../config/session.php';
require_once __DIR__ . '/../../config/constants.php';
require_once __DIR__ . '/../../config/database.php';
require_once __DIR__ . '/../../includes/functions.php';
require_once __DIR__ . '/../../includes/auth.php';
require_once __DIR__ . '/../../includes/customer_discount_eligibility.php';
requireLogin();
$canManageCustomerDiscounts = hasRole('admin');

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

function isCustomerEligibilityDate(string $date): bool
{
    if ($date === '') {
        return true;
    }

    if (!preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $date, $matches)) {
        return false;
    }

    return checkdate((int) $matches[2], (int) $matches[3], (int) $matches[1]);
}

function validateCustomerForm(PDO $pdo, array $form, int $customerId, bool $isNew = false, ?array $currentCustomer = null): array
{
    $errors = [];

    if ($customerId > 0) {
        $stmt = $pdo->prepare("SELECT customer_id FROM customers WHERE customer_id = ? LIMIT 1");
        $stmt->execute([$customerId]);
        if (!$stmt->fetch()) {
            $errors[] = 'Customer not found.';
        }
    }

    if ($isNew) {
        if ($form['first_name'] === '') {
            $errors[] = 'First name is required.';
        } elseif (strlen($form['first_name']) > 50) {
            $errors[] = 'First name must not exceed 50 characters.';
        }
        if ($form['last_name'] === '') {
            $errors[] = 'Last name is required.';
        } elseif (strlen($form['last_name']) > 50) {
            $errors[] = 'Last name must not exceed 50 characters.';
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

    if (!array_key_exists($form['discount_category'], customerDiscountEligibilityCategories())) {
        $errors[] = 'Invalid discount category.';
    }

    if (!in_array($form['discount_verification_status'], ['verified', 'pending', 'not_verified'], true)) {
        $errors[] = 'Invalid discount verification status.';
    }

    if (strlen($form['discount_id_type']) > 50) {
        $errors[] = 'Discount ID type must not exceed 50 characters.';
    }

    if (strlen($form['discount_id_number']) > 100) {
        $errors[] = 'Discount ID number must not exceed 100 characters.';
    }

    if (!isCustomerEligibilityDate($form['discount_expires_at'])) {
        $errors[] = 'Discount eligibility expiration date is invalid.';
    }

    if (!isCustomerEligibilityDate($form['discount_verified_at'])) {
        $errors[] = 'Discount verification date is invalid.';
    }

    if ($form['discount_category'] === 'regular' && $form['discount_verification_status'] !== 'not_verified') {
        $errors[] = 'Regular customers cannot have verified discount eligibility.';
    }

    $hasStoredId = !empty($currentCustomer['discount_id_number_enc']);
    $categoryChanged = $currentCustomer && $form['discount_category'] !== $currentCustomer['discount_category'];
    if (
        $form['discount_category'] !== 'regular'
        && $form['discount_verification_status'] === 'verified'
        && ($form['discount_id_type'] === '' || ($form['discount_id_number'] === '' && (!$hasStoredId || $categoryChanged || !empty($form['clear_discount_id']))))
    ) {
        $errors[] = 'A discount ID type and ID number are required before verifying eligibility.';
    }

    return $errors;
}

$blankCustomerForm = [
    'name' => '',
    'first_name' => '',
    'last_name' => '',
    'email' => '',
    'phone' => '',
    'address' => '',
    'notes' => '',
    'status' => 'active',
    'discount_category' => 'regular',
    'discount_verification_status' => 'not_verified',
    'discount_id_type' => '',
    'discount_id_number' => '',
    'clear_discount_id' => false,
    'discount_verified_at' => '',
    'discount_expires_at' => '',
];

$requestMethod = $_SERVER['REQUEST_METHOD'] ?? 'GET';
$action = customerRequestString($_POST, 'action', customerRequestString($_GET, 'action'));

if ($requestMethod === 'POST' && !verifyCustomerCsrf(customerRequestString($_POST, 'csrf_token'))) {
    setCustomerNotice('Your session expired. Please try again.', 'error');
    redirect(BASE_URL . '/modules/customers/customers.php');
}

if (
    $requestMethod === 'POST'
    && (array_key_exists('discount_category', $_POST) || array_key_exists('discount_verification_status', $_POST))
    && !$canManageCustomerDiscounts
) {
    http_response_code(403);
    setCustomerNotice('Only an administrator can manage customer discount eligibility.', 'error');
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

        $exists = $pdo->prepare("SELECT 1 FROM customers WHERE customer_id = ? LIMIT 1");
        $exists->execute([$customerId]);
        if (!$exists->fetchColumn()) {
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
    $firstName = $isEdit ? '' : customerRequestString($_POST, 'first_name');
    $lastName = $isEdit ? '' : customerRequestString($_POST, 'last_name');

    $form = [
        'customer_id' => $customerId,
        'name' => $isEdit
            ? customerRequestString($_POST, 'name')
            : trim($firstName . ' ' . $lastName),
        'first_name' => $firstName,
        'last_name' => $lastName,
        'email' => customerRequestString($_POST, 'email'),
        'phone' => customerRequestString($_POST, 'phone'),
        'address' => customerRequestString($_POST, 'address'),
        'notes' => customerRequestString($_POST, 'notes'),
        'status' => customerRequestString($_POST, 'status', 'active'),
        'discount_category' => $canManageCustomerDiscounts
            ? customerRequestString($_POST, 'discount_category', 'regular')
            : 'regular',
        'discount_verification_status' => $canManageCustomerDiscounts
            ? customerRequestString($_POST, 'discount_verification_status', 'not_verified')
            : 'not_verified',
        'discount_id_type' => $canManageCustomerDiscounts ? customerRequestString($_POST, 'discount_id_type') : '',
        'discount_id_number' => $canManageCustomerDiscounts ? customerRequestString($_POST, 'discount_id_number') : '',
        'clear_discount_id' => $canManageCustomerDiscounts && customerRequestString($_POST, 'clear_discount_id') === '1',
        'discount_verified_at' => $canManageCustomerDiscounts ? customerRequestString($_POST, 'discount_verified_at') : '',
        'discount_expires_at' => $canManageCustomerDiscounts ? customerRequestString($_POST, 'discount_expires_at') : '',
    ];

    $currentCustomer = null;
    if ($isEdit) {
        $currentStmt = $pdo->prepare("SELECT * FROM customers WHERE customer_id = ? LIMIT 1");
        $currentStmt->execute([$customerId]);
        $currentCustomer = $currentStmt->fetch() ?: null;
        if (!$canManageCustomerDiscounts && $currentCustomer) {
            $form['discount_category'] = $currentCustomer['discount_category'];
            $form['discount_verification_status'] = $currentCustomer['discount_verification_status'];
            $form['discount_id_type'] = $currentCustomer['discount_id_type'] ?? '';
            $form['discount_verified_at'] = !empty($currentCustomer['discount_verified_at'])
                ? substr((string) $currentCustomer['discount_verified_at'], 0, 10)
                : '';
            $form['discount_expires_at'] = $currentCustomer['discount_expires_at'] ?? '';
        }
    }
    $errors = validateCustomerForm($pdo, $form, $customerId, !$isEdit, $currentCustomer);

    if (empty($errors)) {
        $email = $form['email'] !== '' ? $form['email'] : null;
        $phone = $form['phone'] !== '' ? $form['phone'] : null;
        $address = $form['address'] !== '' ? $form['address'] : null;
        $notes = $form['notes'] !== '' ? $form['notes'] : null;
        $discountCategory = $form['discount_category'];
        $discountVerificationStatus = $form['discount_verification_status'];
        $discountIdType = $form['discount_id_type'] !== '' ? $form['discount_id_type'] : null;
        $discountIdNumberEnc = $currentCustomer['discount_id_number_enc'] ?? null;
        $discountIdLast4 = $currentCustomer['discount_id_last4'] ?? null;
        $discountExpiresAt = $form['discount_expires_at'] !== '' ? $form['discount_expires_at'] : null;
        $discountVerifiedAt = $form['discount_verified_at'] !== ''
            ? $form['discount_verified_at'] . ' 00:00:00'
            : ($currentCustomer['discount_verified_at'] ?? null);

        if ($discountCategory === 'regular') {
            $discountVerificationStatus = 'not_verified';
            $discountIdType = null;
            $discountIdNumberEnc = null;
            $discountIdLast4 = null;
            $discountVerifiedAt = null;
            $discountExpiresAt = null;
        } elseif ($canManageCustomerDiscounts && $form['discount_id_number'] !== '') {
            try {
                $discountIdNumberEnc = encryptCustomerDiscountId($form['discount_id_number']);
            } catch (RuntimeException $e) {
                error_log('Customer eligibility ID encryption error: ' . $e->getMessage());
                $errors[] = $e->getMessage();
            }
            $discountIdLast4 = substr($form['discount_id_number'], -4);
        }

        if ($canManageCustomerDiscounts && !empty($form['clear_discount_id'])) {
            $discountIdNumberEnc = null;
            $discountIdLast4 = null;
        }

        if (empty($errors)) {
            try {
                if ($isEdit) {
                    $stmt = $pdo->prepare("
                        UPDATE customers
                        SET name = ?, email = ?, phone = ?, address = ?, notes = ?, status = ?,
                            discount_category = ?, discount_verification_status = ?, discount_id_type = ?,
                            discount_id_number_enc = ?, discount_id_last4 = ?, discount_verified_at = ?,
                            discount_expires_at = ?
                        WHERE customer_id = ?
                    ");
                    $stmt->execute([
                        $form['name'],
                        $email,
                        $phone,
                        $address,
                        $notes,
                        $form['status'],
                        $discountCategory,
                        $discountVerificationStatus,
                        $discountIdType,
                        $discountIdNumberEnc,
                        $discountIdLast4,
                        $discountVerificationStatus === 'verified' ? $discountVerifiedAt : null,
                        $discountExpiresAt,
                        $customerId,
                    ]);
                    setCustomerNotice('Customer updated successfully.');
                } else {
                    $stmt = $pdo->prepare("
                        INSERT INTO customers (
                            name, email, phone, address, notes, status,
                            discount_category, discount_verification_status, discount_id_type,
                            discount_id_number_enc, discount_id_last4, discount_verified_at, discount_expires_at
                        )
                        VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
                    ");
                    $stmt->execute([
                        $form['name'],
                        $email,
                        $phone,
                        $address,
                        $notes,
                        $form['status'],
                        $discountCategory,
                        $discountVerificationStatus,
                        $discountIdType,
                        $discountIdNumberEnc,
                        $discountIdLast4,
                        $discountVerificationStatus === 'verified' ? ($discountVerifiedAt ?? date('Y-m-d H:i:s')) : null,
                        $discountExpiresAt,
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
    }

    $formKey = $isEdit ? 'edit' : 'add';
    unset($form['discount_id_number']);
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

$discountCategoryFilter = customerRequestString($_GET, 'discount_category');
if (!array_key_exists($discountCategoryFilter, customerDiscountEligibilityCategories())) {
    $discountCategoryFilter = '';
}

$hasFilters = $search !== '' || $statusFilter !== '' || $purchaseFilter !== '' || $discountCategoryFilter !== '';
$statusOptions = ['active' => 'Active', 'inactive' => 'Inactive'];
$purchaseOptions = ['with_orders' => 'With Purchases', 'no_orders' => 'No Purchases'];
$discountCategoryOptions = customerDiscountEligibilityCategories();

$stats = [
    'total' => 0,
    'active' => 0,
    'inactive' => 0,
    'with_orders' => 0,
];

try {
    $statusStats = $pdo->query("
        SELECT COUNT(*) AS total,
               COALESCE(SUM(status = 'active'), 0) AS active,
               COALESCE(SUM(status = 'inactive'), 0) AS inactive
        FROM customers
    ")->fetch();
    $stats['total'] = (int) ($statusStats['total'] ?? 0);
    $stats['active'] = (int) ($statusStats['active'] ?? 0);
    $stats['inactive'] = (int) ($statusStats['inactive'] ?? 0);
} catch (PDOException $e) {
    error_log('Customer stats error: ' . $e->getMessage());
    setCustomerNotice('Failed to load customer statistics. Please try again.', 'error');
}

try {
    $stats['with_orders'] = (int) $pdo->query("
        SELECT COUNT(*)
        FROM customers c
        WHERE EXISTS (
            SELECT 1
            FROM orders o
            LEFT JOIN (
                SELECT order_id,
                       SUM(CASE WHEN payment_status = 'paid' AND amount > 0 THEN amount ELSE 0 END) AS paid_amount,
                       COUNT(*) AS transaction_count
                FROM transactions
                GROUP BY order_id
            ) payment_summary ON payment_summary.order_id = o.order_id
            WHERE (o.customer_id = c.customer_id
                   OR (o.customer_id IS NULL AND o.customer_name = c.name))
              AND (COALESCE(payment_summary.paid_amount, 0) > 0
                   OR (COALESCE(payment_summary.transaction_count, 0) = 0 AND o.status = 'completed'))
        )
    ")->fetchColumn();
} catch (PDOException $e) {
    error_log('Customer purchase stats error: ' . $e->getMessage());
    setCustomerNotice('Failed to load customer statistics. Please try again.', 'error');
}

$customerActivitySql = "
    SELECT COALESCE(o.customer_id, legacy_customer.customer_id) AS customer_id,
           COUNT(*) AS order_count,
           SUM(
               CASE
                   WHEN COALESCE(payment_summary.paid_amount, 0) > 0 THEN payment_summary.paid_amount
                   WHEN COALESCE(payment_summary.transaction_count, 0) = 0 AND o.status = 'completed' THEN o.total_amount
                   ELSE 0
               END
           ) AS total_spent,
           SUM(
               CASE
                   WHEN COALESCE(payment_summary.paid_amount, 0) > 0
                     OR (COALESCE(payment_summary.transaction_count, 0) = 0 AND o.status = 'completed')
                   THEN 1 ELSE 0
               END
           ) AS purchase_count,
           MAX(
               CASE
                   WHEN COALESCE(payment_summary.paid_amount, 0) > 0
                     OR (COALESCE(payment_summary.transaction_count, 0) = 0 AND o.status = 'completed')
                   THEN o.created_at
                   ELSE NULL
               END
           ) AS last_purchase_at
    FROM orders o
    LEFT JOIN customers legacy_customer
           ON o.customer_id IS NULL AND legacy_customer.name = o.customer_name
    LEFT JOIN (
        SELECT order_id,
               SUM(CASE WHEN payment_status = 'paid' AND amount > 0 THEN amount ELSE 0 END) AS paid_amount,
               COUNT(*) AS transaction_count
        FROM transactions
        GROUP BY order_id
    ) payment_summary ON payment_summary.order_id = o.order_id
    WHERE COALESCE(o.customer_id, legacy_customer.customer_id) IS NOT NULL
    GROUP BY COALESCE(o.customer_id, legacy_customer.customer_id)
";

$customerSql = "
    SELECT c.*,
           COALESCE(activity.order_count, 0) AS order_count,
           COALESCE(activity.total_spent, 0) AS total_spent,
           COALESCE(activity.purchase_count, 0) AS purchase_count,
           CASE WHEN COALESCE(activity.purchase_count, 0) > 0
                THEN activity.total_spent / activity.purchase_count
                ELSE 0
           END AS average_order_value,
           activity.last_purchase_at
    FROM customers c
    LEFT JOIN ($customerActivitySql) activity ON activity.customer_id = c.customer_id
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

if ($discountCategoryFilter !== '') {
    $customerSql .= " AND c.discount_category = :discount_category";
    $customerParams[':discount_category'] = $discountCategoryFilter;
}

if ($purchaseFilter === 'with_orders') {
    $customerSql .= " HAVING purchase_count > 0";
} elseif ($purchaseFilter === 'no_orders') {
    $customerSql .= " HAVING purchase_count = 0";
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
            <select name="discount_category" class="supplier-filter-select customer-filter-select" aria-label="Filter by discount category">
                <option value="">All Discount Categories</option>
                <?php foreach ($discountCategoryOptions as $categoryValue => $categoryLabel): ?>
                    <option value="<?= htmlspecialchars($categoryValue) ?>" <?= $discountCategoryFilter === $categoryValue ? 'selected' : '' ?>><?= htmlspecialchars($categoryLabel) ?></option>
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
                            <th>Customer</th>
                            <th>Contact Information</th>
                            <th>Total Orders</th>
                            <th>Total Amount Spent</th>
                            <th>Average Order Value</th>
                            <th>Last Purchase</th>
                            <th>Discount Category</th>
                            <th>Status</th>
                            <th class="table-actions-heading">Actions</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($filteredCustomers as $customer): ?>
                            <?php
                            $isActive = $customer['status'] === 'active';
                            $orderCount = (int) $customer['order_count'];
                            $phone = trim((string) ($customer['phone'] ?? ''));
                            $email = trim((string) ($customer['email'] ?? ''));
                            ?>
                            <tr>
                                <td>
                                    <div class="customer-name"><?= htmlspecialchars($customer['name']) ?></div>
                                    <div class="supplier-meta">Customer #<?= (int) $customer['customer_id'] ?></div>
                                </td>
                                <td>
                                    <div class="customer-contact">
                                        <span><?= $phone !== '' ? htmlspecialchars($phone) : 'Not provided' ?></span>
                                        <span class="supplier-meta"><?= $email !== '' ? htmlspecialchars($email) : 'Not provided' ?></span>
                                    </div>
                                </td>
                                <td>
                                    <span class="customer-metric"><?= $orderCount ?></span>
                                </td>
                                <td>
                                    <span class="customer-metric">₱<?= customerMoney($customer['total_spent']) ?></span>
                                </td>
                                <td>
                                    <span class="customer-metric">₱<?= customerMoney($customer['average_order_value']) ?></span>
                                    <span class="supplier-meta">per purchase</span>
                                </td>
                                <td>
                                    <span><?= $customer['last_purchase_at'] ? customerDate($customer['last_purchase_at']) : 'Not provided' ?></span>
                                </td>
                                <td>
                                    <span class="badge customer-discount-category"><?= htmlspecialchars($discountCategoryOptions[$customer['discount_category']] ?? 'Regular Customer') ?></span>
                                    <?php if ($customer['discount_category'] !== 'regular'): ?>
                                        <span class="supplier-meta"><?= htmlspecialchars(ucfirst(str_replace('_', ' ', $customer['discount_verification_status']))) ?></span>
                                    <?php endif; ?>
                                </td>
                                <td>
                                    <span class="badge <?= $isActive ? 'badge-instock' : 'badge-inactive' ?>"><?= $isActive ? 'Active' : 'Inactive' ?></span>
                                </td>
                                <td>
                                    <div class="row-actions">
                                        <a class="btn-icon" href="<?= BASE_URL ?>/modules/customers/customer_details.php?id=<?= (int) $customer['customer_id'] ?>" title="View customer details" aria-label="View <?= htmlspecialchars($customer['name']) ?>">
                                            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" style="width:15px;height:15px;"><path d="M1 12s4-8 11-8 11 8 11 8-4 8-11 8-11-8-11-8z"/><circle cx="12" cy="12" r="3"/></svg>
                                        </a>
                                        <button type="button" class="edit-row-btn" title="Edit customer" aria-label="Edit <?= htmlspecialchars($customer['name']) ?>" data-edit-customer data-id="<?= (int) $customer['customer_id'] ?>" data-name="<?= htmlspecialchars($customer['name'], ENT_QUOTES) ?>" data-email="<?= htmlspecialchars($customer['email'] ?? '', ENT_QUOTES) ?>" data-phone="<?= htmlspecialchars($customer['phone'] ?? '', ENT_QUOTES) ?>" data-address="<?= htmlspecialchars($customer['address'] ?? '', ENT_QUOTES) ?>" data-notes="<?= htmlspecialchars($customer['notes'] ?? '', ENT_QUOTES) ?>" data-status="<?= htmlspecialchars($customer['status'], ENT_QUOTES) ?>" data-discount-category="<?= htmlspecialchars($customer['discount_category'], ENT_QUOTES) ?>" data-discount-verification-status="<?= htmlspecialchars($customer['discount_verification_status'], ENT_QUOTES) ?>" data-discount-id-type="<?= htmlspecialchars($customer['discount_id_type'] ?? '', ENT_QUOTES) ?>" data-discount-id-last4="<?= htmlspecialchars($customer['discount_id_last4'] ?? '', ENT_QUOTES) ?>" data-discount-verified-at="<?= htmlspecialchars(!empty($customer['discount_verified_at']) ? substr((string) $customer['discount_verified_at'], 0, 10) : '', ENT_QUOTES) ?>" data-discount-expires-at="<?= htmlspecialchars($customer['discount_expires_at'] ?? '', ENT_QUOTES) ?>">
                                            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" style="width:15px;height:15px;"><path d="M12 20h9"/><path d="M16.5 3.5a2.121 2.121 0 0 1 3 3L7 19l-4 1 1-4 12.5-12.5z"/></svg>
                                        </button>
                                        <form method="post" class="inline-delete-form" action="<?= BASE_URL ?>/modules/customers/customers.php" data-confirm="<?= $isActive ? 'Deactivate this customer? Existing orders and purchase history will be preserved.' : 'Activate this customer?' ?>">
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
                        <label for="addCustomerFirstName">First Name</label>
                        <input type="text" id="addCustomerFirstName" name="first_name" maxlength="50" value="<?= htmlspecialchars($addForm['first_name'] ?? '') ?>" required>
                    </div>
                    <div class="form-group">
                        <label for="addCustomerLastName">Last Name</label>
                        <input type="text" id="addCustomerLastName" name="last_name" maxlength="50" value="<?= htmlspecialchars($addForm['last_name'] ?? '') ?>" required>
                    </div>
                    <div class="form-group">
                        <label for="addCustomerPhone">Phone Number</label>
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
                    <div class="form-group full customer-eligibility-section">
                        <h3>Discount Eligibility</h3>
                        <?php if ($canManageCustomerDiscounts): ?>
                            <p>Eligibility changes are administrator-only. ID numbers are encrypted at rest and never shown again after saving.</p>
                            <div class="form-grid">
                                <div class="form-group">
                                    <label for="addCustomerDiscountCategory">Discount Category</label>
                                    <select id="addCustomerDiscountCategory" name="discount_category">
                                        <?php foreach ($discountCategoryOptions as $categoryValue => $categoryLabel): ?>
                                            <option value="<?= htmlspecialchars($categoryValue) ?>" <?= ($addForm['discount_category'] ?? 'regular') === $categoryValue ? 'selected' : '' ?>><?= htmlspecialchars($categoryLabel) ?></option>
                                        <?php endforeach; ?>
                                    </select>
                                </div>
                                <div class="form-group">
                                    <label for="addCustomerVerificationStatus">Verification Status</label>
                                    <select id="addCustomerVerificationStatus" name="discount_verification_status">
                                        <?php foreach (['not_verified' => 'Not Verified', 'pending' => 'Pending', 'verified' => 'Verified'] as $verificationValue => $verificationLabel): ?>
                                            <option value="<?= $verificationValue ?>" <?= ($addForm['discount_verification_status'] ?? 'not_verified') === $verificationValue ? 'selected' : '' ?>><?= $verificationLabel ?></option>
                                        <?php endforeach; ?>
                                    </select>
                                </div>
                                <div class="form-group">
                                    <label for="addCustomerDiscountIdType">ID Type</label>
                                    <input type="text" id="addCustomerDiscountIdType" name="discount_id_type" maxlength="50" value="<?= htmlspecialchars($addForm['discount_id_type'] ?? '') ?>" placeholder="Senior Citizen ID, PWD ID...">
                                </div>
                                <div class="form-group">
                                    <label for="addCustomerDiscountIdNumber">ID Number (optional)</label>
                                    <input type="password" id="addCustomerDiscountIdNumber" name="discount_id_number" maxlength="100" autocomplete="new-password">
                                </div>
                                <div class="form-group">
                                    <label for="addCustomerVerifiedAt">Verification Date</label>
                                    <input type="date" id="addCustomerVerifiedAt" name="discount_verified_at" value="<?= htmlspecialchars($addForm['discount_verified_at'] ?? date('Y-m-d')) ?>">
                                </div>
                                <div class="form-group">
                                    <label for="addCustomerExpiresAt">Expiration Date (optional)</label>
                                    <input type="date" id="addCustomerExpiresAt" name="discount_expires_at" value="<?= htmlspecialchars($addForm['discount_expires_at'] ?? '') ?>">
                                </div>
                            </div>
                        <?php else: ?>
                            <p>New customers are added as Regular. An administrator can update discount eligibility after verifying the required documentation.</p>
                        <?php endif; ?>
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
                    <?php if ($canManageCustomerDiscounts): ?>
                        <div class="form-group full customer-eligibility-section">
                            <h3>Discount Eligibility</h3>
                            <p>Eligibility changes are administrator-only. ID numbers are encrypted at rest; leave the ID field blank to keep the current number<?= !empty($editForm['discount_id_last4']) ? ' (ending in ' . htmlspecialchars((string) $editForm['discount_id_last4']) . ')' : '' ?>.</p>
                            <div class="form-grid">
                                <div class="form-group">
                                    <label for="editCustomerDiscountCategory">Discount Category</label>
                                    <select id="editCustomerDiscountCategory" name="discount_category">
                                        <?php foreach ($discountCategoryOptions as $categoryValue => $categoryLabel): ?>
                                            <option value="<?= htmlspecialchars($categoryValue) ?>" <?= ($editForm['discount_category'] ?? 'regular') === $categoryValue ? 'selected' : '' ?>><?= htmlspecialchars($categoryLabel) ?></option>
                                        <?php endforeach; ?>
                                    </select>
                                </div>
                                <div class="form-group">
                                    <label for="editCustomerVerificationStatus">Verification Status</label>
                                    <select id="editCustomerVerificationStatus" name="discount_verification_status">
                                        <?php foreach (['not_verified' => 'Not Verified', 'pending' => 'Pending', 'verified' => 'Verified'] as $verificationValue => $verificationLabel): ?>
                                            <option value="<?= $verificationValue ?>" <?= ($editForm['discount_verification_status'] ?? 'not_verified') === $verificationValue ? 'selected' : '' ?>><?= $verificationLabel ?></option>
                                        <?php endforeach; ?>
                                    </select>
                                </div>
                                <div class="form-group">
                                    <label for="editCustomerDiscountIdType">ID Type</label>
                                    <input type="text" id="editCustomerDiscountIdType" name="discount_id_type" maxlength="50" value="<?= htmlspecialchars($editForm['discount_id_type'] ?? '') ?>">
                                </div>
                                <div class="form-group">
                                    <label for="editCustomerDiscountIdNumber">Replace ID Number (optional)</label>
                                    <input type="password" id="editCustomerDiscountIdNumber" name="discount_id_number" maxlength="100" autocomplete="new-password">
                                </div>
                                <div class="form-group">
                                    <label for="editCustomerVerifiedAt">Verification Date</label>
                                    <input type="date" id="editCustomerVerifiedAt" name="discount_verified_at" value="<?= htmlspecialchars(!empty($editForm['discount_verified_at']) ? substr((string) $editForm['discount_verified_at'], 0, 10) : date('Y-m-d')) ?>">
                                </div>
                                <div class="form-group">
                                    <label for="editCustomerExpiresAt">Expiration Date (optional)</label>
                                    <input type="date" id="editCustomerExpiresAt" name="discount_expires_at" value="<?= htmlspecialchars($editForm['discount_expires_at'] ?? '') ?>">
                                </div>
                                <?php if (!empty($editForm['discount_id_last4'])): ?>
                                    <label class="customer-clear-id"><input type="checkbox" name="clear_discount_id" value="1"> Clear saved ID number</label>
                                <?php endif; ?>
                            </div>
                        </div>
                    <?php endif; ?>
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
    var editStatusField = editForm ? editForm.elements['status'] : null;

    if (editStatusField) {
        editStatusField.dataset.previousStatus = editStatusField.value;
        editStatusField.addEventListener('change', function () {
            var previousStatus = editStatusField.dataset.previousStatus || 'active';
            var nextStatus = editStatusField.value;
            if (nextStatus === previousStatus) {
                return;
            }

            var confirmation = nextStatus === 'inactive'
                ? 'Deactivate this customer? Existing orders and purchase history will be preserved.'
                : 'Activate this customer?';
            if (!window.confirm(confirmation)) {
                editStatusField.value = previousStatus;
                return;
            }
            editStatusField.dataset.previousStatus = nextStatus;
        });
    }

    var addCustomerForm = addModal ? addModal.querySelector('form') : null;
    if (addCustomerForm) {
        addCustomerForm.addEventListener('submit', function (event) {
            var category = addCustomerForm.elements['discount_category']?.value || 'regular';
            var verification = addCustomerForm.elements['discount_verification_status']?.value || 'not_verified';
            if (category !== 'regular' && !window.confirm('Add this customer with ' + category + ' discount eligibility set to ' + verification + '?')) {
                event.preventDefault();
            }
        });
    }

    if (editForm) {
        editForm.addEventListener('submit', function (event) {
            var categoryField = editForm.elements['discount_category'];
            if (!categoryField || !editForm.dataset.originalDiscountCategory) {
                return;
            }
            var category = categoryField.value;
            var changed = category !== editForm.dataset.originalDiscountCategory
                || editForm.elements['discount_verification_status'].value !== editForm.dataset.originalDiscountStatus
                || editForm.elements['discount_id_type'].value !== editForm.dataset.originalDiscountIdType
                || editForm.elements['discount_verified_at'].value !== editForm.dataset.originalDiscountVerifiedAt
                || editForm.elements['discount_expires_at'].value !== editForm.dataset.originalDiscountExpiry
                || !!editForm.elements['discount_id_number'].value
                || !!editForm.elements['clear_discount_id']?.checked;
            if (changed && !window.confirm('Update this customer’s discount eligibility? Only verified, current eligibility can be used in POS.')) {
                event.preventDefault();
            }
        });
    }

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
            fields['status'].dataset.previousStatus = fields['status'].value;
            if (fields['discount_category']) fields['discount_category'].value = button.dataset.discountCategory || 'regular';
            if (fields['discount_verification_status']) fields['discount_verification_status'].value = button.dataset.discountVerificationStatus || 'not_verified';
            if (fields['discount_id_type']) fields['discount_id_type'].value = button.dataset.discountIdType || '';
            if (fields['discount_verified_at']) fields['discount_verified_at'].value = button.dataset.discountVerifiedAt || new Date().toISOString().slice(0, 10);
            if (fields['discount_expires_at']) fields['discount_expires_at'].value = button.dataset.discountExpiresAt || '';
            if (fields['clear_discount_id']) fields['clear_discount_id'].checked = false;
            editForm.dataset.originalDiscountCategory = button.dataset.discountCategory || 'regular';
            editForm.dataset.originalDiscountStatus = button.dataset.discountVerificationStatus || 'not_verified';
            editForm.dataset.originalDiscountIdType = button.dataset.discountIdType || '';
            editForm.dataset.originalDiscountVerifiedAt = button.dataset.discountVerifiedAt || '';
            editForm.dataset.originalDiscountExpiry = button.dataset.discountExpiresAt || '';
            var idHint = editModal.querySelector('.customer-eligibility-section p');
            if (idHint) {
                idHint.textContent = 'Eligibility changes are administrator-only. ID numbers are encrypted at rest; leave the ID field blank to keep the current number'
                    + (button.dataset.discountIdLast4 ? ' (ending in ' + button.dataset.discountIdLast4 + ')' : '')
                    + '.';
            }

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
