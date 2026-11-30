<?php
require_once __DIR__ . '/../../config/session.php';
require_once __DIR__ . '/../../config/constants.php';
require_once __DIR__ . '/../../config/database.php';
require_once __DIR__ . '/../../includes/functions.php';
require_once __DIR__ . '/../../includes/auth.php';
requireLogin();

function setDiscountNotice(string $message, string $type = 'success'): void
{
    $_SESSION['discount_notice'] = ['message' => $message, 'type' => $type];
}

function pullDiscountNotice(): ?array
{
    if (!isset($_SESSION['discount_notice'])) {
        return null;
    }

    $notice = $_SESSION['discount_notice'];
    unset($_SESSION['discount_notice']);

    if (!is_array($notice) || !isset($notice['message'])) {
        return ['message' => (string) $notice, 'type' => 'success'];
    }

    return [
        'message' => (string) $notice['message'],
        'type' => ($notice['type'] ?? 'success') === 'error' ? 'error' : 'success',
    ];
}

function discountCsrfToken(): string
{
    if (empty($_SESSION['discount_csrf_token'])) {
        $_SESSION['discount_csrf_token'] = bin2hex(random_bytes(32));
    }

    return (string) $_SESSION['discount_csrf_token'];
}

function discountCsrfField(): string
{
    return '<input type="hidden" name="csrf_token" value="' . htmlspecialchars(discountCsrfToken(), ENT_QUOTES, 'UTF-8') . '">';
}

function verifyDiscountCsrf(string $token): bool
{
    return !empty($_SESSION['discount_csrf_token']) && hash_equals((string) $_SESSION['discount_csrf_token'], $token);
}

function discountRequestString(array $data, string $key, string $default = ''): string
{
    $value = $data[$key] ?? $default;
    return is_scalar($value) ? trim((string) $value) : $default;
}

function discountDate(?string $date, bool $includeTime = false): string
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

function discountValueLabel(string $type, $value): string
{
    if ($type === 'percentage') {
        return rtrim(rtrim(number_format((float) $value, 2, '.', ''), '0'), '.') . '%';
    }

    return '₱' . number_format((float) $value, 2);
}

function isValidDiscountDate(string $date): bool
{
    if ($date === '') {
        return true;
    }

    if (!preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $date, $matches)) {
        return false;
    }

    return checkdate((int) $matches[2], (int) $matches[3], (int) $matches[1]);
}

function validateDiscountForm(PDO $pdo, array $form, int $discountId): array
{
    $errors = [];

    if ($discountId > 0) {
        $stmt = $pdo->prepare("SELECT discount_id FROM discounts WHERE discount_id = ? LIMIT 1");
        $stmt->execute([$discountId]);
        if (!$stmt->fetch()) {
            $errors[] = 'Discount not found.';
        }
    }

    if ($form['name'] === '') {
        $errors[] = 'Discount name is required.';
    } elseif (strlen($form['name']) > 100) {
        $errors[] = 'Discount name must not exceed 100 characters.';
    }

    if ($form['code'] === '') {
        $errors[] = 'Discount code is required.';
    } elseif (strlen($form['code']) > 40) {
        $errors[] = 'Discount code must not exceed 40 characters.';
    } elseif (!preg_match('/^[A-Z0-9_-]+$/', $form['code'])) {
        $errors[] = 'Discount code may only contain letters, numbers, hyphens, and underscores.';
    } else {
        $stmt = $pdo->prepare("SELECT discount_id FROM discounts WHERE UPPER(code) = ? AND discount_id <> ? LIMIT 1");
        $stmt->execute([$form['code'], $discountId]);
        if ($stmt->fetch()) {
            $errors[] = 'A discount with this code already exists.';
        }
    }

    if (!in_array($form['type'], ['percentage', 'fixed'], true)) {
        $errors[] = 'Invalid discount type.';
    }

    if (!is_numeric($form['value'])) {
        $errors[] = 'Discount value must be a number.';
    } elseif ((float) $form['value'] < 0) {
        $errors[] = 'Discount value cannot be negative.';
    } elseif ($form['type'] === 'percentage' && (float) $form['value'] > 100) {
        $errors[] = 'Percentage discount cannot exceed 100%.';
    }

    if (!is_numeric($form['minimum_purchase']) || (float) $form['minimum_purchase'] < 0) {
        $errors[] = 'Minimum purchase cannot be negative.';
    }

    if (!isValidDiscountDate($form['valid_from'])) {
        $errors[] = 'Start date is invalid.';
    }

    if (!isValidDiscountDate($form['valid_until'])) {
        $errors[] = 'End date is invalid.';
    }

    if ($form['valid_from'] !== '' && $form['valid_until'] !== '' && $form['valid_from'] > $form['valid_until']) {
        $errors[] = 'End date must be on or after the start date.';
    }

    if (!in_array($form['status'], ['active', 'inactive'], true)) {
        $errors[] = 'Invalid discount status.';
    }

    return $errors;
}

$blankDiscountForm = [
    'name' => '',
    'code' => '',
    'description' => '',
    'type' => 'percentage',
    'value' => '',
    'minimum_purchase' => '0',
    'valid_from' => '',
    'valid_until' => '',
    'status' => 'active',
];

$requestMethod = $_SERVER['REQUEST_METHOD'] ?? 'GET';
$action = discountRequestString($_POST, 'action', discountRequestString($_GET, 'action'));

if ($requestMethod === 'POST' && !verifyDiscountCsrf(discountRequestString($_POST, 'csrf_token'))) {
    setDiscountNotice('Your session expired. Please try again.', 'error');
    redirect(BASE_URL . '/modules/discounts/discounts.php');
}

if ($requestMethod === 'POST' && $action === 'delete_discount') {
    $discountId = (int) discountRequestString($_POST, 'discount_id');

    if ($discountId <= 0) {
        setDiscountNotice('Invalid discount.', 'error');
        redirect(BASE_URL . '/modules/discounts/discounts.php');
    }

    try {
        $stmt = $pdo->prepare("
            SELECT d.name,
                   (
                       SELECT COUNT(*) FROM transactions t
                       WHERE t.payment_status = 'paid'
                         AND (UPPER(t.discount_type) = d.code
                          OR UPPER(t.discount_type) = CONCAT('PROMO:', d.code))
                   ) AS usage_count
            FROM discounts d
            WHERE d.discount_id = ?
            LIMIT 1
        ");
        $stmt->execute([$discountId]);
        $discount = $stmt->fetch();

        if (!$discount) {
            setDiscountNotice('Discount not found.', 'error');
            redirect(BASE_URL . '/modules/discounts/discounts.php');
        }

        if ((int) $discount['usage_count'] > 0) {
            setDiscountNotice(
                'Cannot delete ' . $discount['name'] . ' because it appears on ' . $discount['usage_count'] . ' transaction(s). Deactivate the discount instead to preserve sales history.',
                'error'
            );
            redirect(BASE_URL . '/modules/discounts/discounts.php');
        }

        $pdo->beginTransaction();
        $stmt = $pdo->prepare("DELETE FROM discounts WHERE discount_id = ?");
        $stmt->execute([$discountId]);
        $pdo->commit();

        setDiscountNotice('Discount ' . $discount['name'] . ' deleted successfully.');
    } catch (PDOException $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        error_log('Discount delete error: ' . $e->getMessage());
        setDiscountNotice('Failed to delete discount. Please try again.', 'error');
    }

    redirect(BASE_URL . '/modules/discounts/discounts.php');
}

if ($requestMethod === 'POST' && $action === 'toggle_discount_status') {
    $discountId = (int) discountRequestString($_POST, 'discount_id');
    $status = discountRequestString($_POST, 'status');

    if ($discountId <= 0 || !in_array($status, ['active', 'inactive'], true)) {
        setDiscountNotice('Invalid discount status request.', 'error');
        redirect(BASE_URL . '/modules/discounts/discounts.php');
    }

    try {
        $stmt = $pdo->prepare("UPDATE discounts SET status = ? WHERE discount_id = ?");
        $stmt->execute([$status, $discountId]);

        if ($stmt->rowCount() === 0) {
            setDiscountNotice('Discount not found.', 'error');
        } else {
            setDiscountNotice($status === 'active' ? 'Discount activated successfully.' : 'Discount deactivated successfully.');
        }
    } catch (PDOException $e) {
        error_log('Discount status error: ' . $e->getMessage());
        setDiscountNotice('Failed to update discount status. Please try again.', 'error');
    }

    redirect(BASE_URL . '/modules/discounts/discounts.php');
}

if ($requestMethod === 'POST' && in_array($action, ['add_discount', 'update_discount'], true)) {
    $isEdit = $action === 'update_discount';
    $discountId = $isEdit ? (int) discountRequestString($_POST, 'discount_id') : 0;

    $form = [
        'discount_id' => $discountId,
        'name' => discountRequestString($_POST, 'name'),
        'code' => strtoupper(discountRequestString($_POST, 'code')),
        'description' => discountRequestString($_POST, 'description'),
        'type' => discountRequestString($_POST, 'type', 'percentage'),
        'value' => discountRequestString($_POST, 'value'),
        'minimum_purchase' => discountRequestString($_POST, 'minimum_purchase', '0'),
        'valid_from' => discountRequestString($_POST, 'valid_from'),
        'valid_until' => discountRequestString($_POST, 'valid_until'),
        'status' => discountRequestString($_POST, 'status', 'active'),
    ];

    $errors = validateDiscountForm($pdo, $form, $discountId);

    if (empty($errors)) {
        $description = $form['description'] !== '' ? $form['description'] : null;
        $validFrom = $form['valid_from'] !== '' ? $form['valid_from'] : null;
        $validUntil = $form['valid_until'] !== '' ? $form['valid_until'] : null;

        try {
            if ($isEdit) {
                $stmt = $pdo->prepare("
                    UPDATE discounts
                    SET name = ?, code = ?, description = ?, type = ?, value = ?,
                        minimum_purchase = ?, valid_from = ?, valid_until = ?, status = ?
                    WHERE discount_id = ?
                ");
                $stmt->execute([
                    $form['name'],
                    $form['code'],
                    $description,
                    $form['type'],
                    (float) $form['value'],
                    (float) $form['minimum_purchase'],
                    $validFrom,
                    $validUntil,
                    $form['status'],
                    $discountId,
                ]);
                setDiscountNotice('Discount updated successfully.');
            } else {
                $stmt = $pdo->prepare("
                    INSERT INTO discounts (name, code, description, type, value, minimum_purchase, valid_from, valid_until, status)
                    VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)
                ");
                $stmt->execute([
                    $form['name'],
                    $form['code'],
                    $description,
                    $form['type'],
                    (float) $form['value'],
                    (float) $form['minimum_purchase'],
                    $validFrom,
                    $validUntil,
                    $form['status'],
                ]);
                setDiscountNotice('Discount added successfully.');
            }

            redirect(BASE_URL . '/modules/discounts/discounts.php');
        } catch (PDOException $e) {
            error_log('Discount save error: ' . $e->getMessage());
            if ((string) $e->getCode() === '23000') {
                $errors[] = 'A discount with this code already exists.';
            } else {
                $errors[] = 'Failed to save discount. Please try again.';
            }
        }
    }

    $formKey = $isEdit ? 'edit' : 'add';
    $_SESSION['discount_form_errors'] = [$formKey => $errors];
    $_SESSION['discount_form_data'] = [$formKey => $form];
    setDiscountNotice('Please correct the highlighted fields.', 'error');
    redirect(BASE_URL . '/modules/discounts/discounts.php?open=' . $formKey);
}

$formErrors = $_SESSION['discount_form_errors'] ?? [];
$formData = $_SESSION['discount_form_data'] ?? [];
unset($_SESSION['discount_form_errors'], $_SESSION['discount_form_data']);

$addErrors = $formErrors['add'] ?? [];
$editErrors = $formErrors['edit'] ?? [];
$addForm = array_merge($blankDiscountForm, $formData['add'] ?? []);
$editForm = array_merge(['discount_id' => 0], $blankDiscountForm, $formData['edit'] ?? []);

$search = discountRequestString($_GET, 'q');
$statusFilter = discountRequestString($_GET, 'status');
if (!in_array($statusFilter, ['active', 'inactive'], true)) {
    $statusFilter = '';
}

$typeFilter = discountRequestString($_GET, 'type');
if (!in_array($typeFilter, ['percentage', 'fixed'], true)) {
    $typeFilter = '';
}

$hasFilters = $search !== '' || $statusFilter !== '' || $typeFilter !== '';
$statusOptions = ['active' => 'Active', 'inactive' => 'Inactive'];
$typeOptions = ['percentage' => 'Percentage', 'fixed' => 'Fixed Amount'];
$today = date('Y-m-d');

$stats = [
    'total' => 0,
    'active' => 0,
    'inactive' => 0,
    'expired' => 0,
];

try {
    $discountRows = $pdo->query("SELECT status, valid_until FROM discounts")->fetchAll();
    $stats['total'] = count($discountRows);

    foreach ($discountRows as $discountRow) {
        if ($discountRow['status'] === 'active') {
            $stats['active']++;
            if (!empty($discountRow['valid_until']) && $discountRow['valid_until'] < $today) {
                $stats['expired']++;
            }
        } else {
            $stats['inactive']++;
        }
    }
} catch (PDOException $e) {
    error_log('Discount stats error: ' . $e->getMessage());
    setDiscountNotice('Failed to load discount statistics. Please try again.', 'error');
}

$discountSql = "
    SELECT d.*,
           (
               SELECT COUNT(*) FROM transactions t
               WHERE t.payment_status = 'paid'
                 AND (UPPER(t.discount_type) = d.code
                  OR UPPER(t.discount_type) = CONCAT('PROMO:', d.code))
           ) AS usage_count
    FROM discounts d
    WHERE 1 = 1
";
$discountParams = [];

if ($search !== '') {
    $discountSql .= " AND CONCAT_WS(' ', d.name, d.code, d.description, d.type, d.status) LIKE :search";
    $discountParams[':search'] = '%' . $search . '%';
}

if ($statusFilter !== '') {
    $discountSql .= " AND d.status = :status";
    $discountParams[':status'] = $statusFilter;
}

if ($typeFilter !== '') {
    $discountSql .= " AND d.type = :type";
    $discountParams[':type'] = $typeFilter;
}

$discountSql .= " ORDER BY d.status ASC, d.name ASC";

$filteredDiscounts = [];
try {
    $stmt = $pdo->prepare($discountSql);
    $stmt->execute($discountParams);
    $filteredDiscounts = $stmt->fetchAll();
} catch (PDOException $e) {
    error_log('Discount list error: ' . $e->getMessage());
    setDiscountNotice('Failed to load discounts. Please try again.', 'error');
}

$openRequested = discountRequestString($_GET, 'open');
$openAddModal = $openRequested === 'add' || !empty($addErrors);
$openEditModal = $openRequested === 'edit' || !empty($editErrors);

require_once __DIR__ . '/../../includes/dashboard_header.php';
?>

<div class="page-header">
    <div class="page-header-left">
        <h1>Discounts</h1>
        <p>Manage discount codes, values, validity periods, and POS availability</p>
        <div class="page-header-accent"></div>
    </div>
    <div class="page-header-actions">
        <button type="button" class="btn-primary" style="width:auto;" data-open-modal="addDiscountModal">
            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" style="width:16px;height:16px;"><line x1="12" y1="5" x2="12" y2="19"/><line x1="5" y1="12" x2="19" y2="12"/></svg>
            Add Discount
        </button>
    </div>
</div>

<?php if ($notice = pullDiscountNotice()): ?>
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
            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><line x1="20" y1="12" x2="4" y2="12"/><path d="M12 2a10 10 0 0 0-10 10 10 10 0 0 0 10 10 10 10 0 0 0 10-10A10 10 0 0 0 12 2z"/><path d="M9 9h.01"/><path d="M15 9h.01"/><path d="M9 15a3 3 0 0 0 6 0"/></svg>
        </div>
        <div class="stat-info">
            <span class="stat-label">Total Discounts</span>
            <span class="stat-value"><?= $stats['total'] ?></span>
        </div>
    </div>
    <div class="stat-card stat-orders">
        <div class="stat-icon">
            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><polyline points="20 6 9 17 4 12"/></svg>
        </div>
        <div class="stat-info">
            <span class="stat-label">Active Discounts</span>
            <span class="stat-value"><?= $stats['active'] ?></span>
        </div>
    </div>
    <div class="stat-card stat-stock">
        <div class="stat-icon">
            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><circle cx="12" cy="12" r="10"/><line x1="15" y1="9" x2="9" y2="15"/><line x1="9" y1="9" x2="15" y2="15"/></svg>
        </div>
        <div class="stat-info">
            <span class="stat-label">Inactive Discounts</span>
            <span class="stat-value"><?= $stats['inactive'] ?></span>
        </div>
    </div>
    <div class="stat-card stat-pending">
        <div class="stat-icon">
            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><circle cx="12" cy="12" r="10"/><polyline points="12 6 12 12 16 14"/></svg>
        </div>
        <div class="stat-info">
            <span class="stat-label">Expired Discounts</span>
            <span class="stat-value"><?= $stats['expired'] ?></span>
        </div>
    </div>
</div>

<div class="card card-full">
    <div class="card-header">
        <div class="card-header-left">
            <span class="card-header-icon">
                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M9 11l3 3L22 4"/><path d="M21 12v7a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h11"/></svg>
            </span>
            <h2>Discount Directory</h2>
        </div>
        <div class="card-header-right">
            <span class="discount-result-count">Showing <?= count($filteredDiscounts) ?> of <?= $stats['total'] ?></span>
        </div>
    </div>
    <div class="card-body">
        <form method="get" class="supplier-filters discount-filters" action="<?= BASE_URL ?>/modules/discounts/discounts.php" role="search">
            <div class="supplier-search discount-search">
                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><circle cx="11" cy="11" r="8"/><line x1="21" y1="21" x2="16.65" y2="16.65"/></svg>
                <input type="search" name="q" value="<?= htmlspecialchars($search) ?>" placeholder="Search name, code, description..." aria-label="Search discounts">
            </div>
            <select name="type" class="supplier-filter-select discount-filter-select" aria-label="Filter by type">
                <option value="">All Types</option>
                <?php foreach ($typeOptions as $typeValue => $typeLabel): ?>
                    <option value="<?= htmlspecialchars($typeValue) ?>" <?= $typeFilter === $typeValue ? 'selected' : '' ?>><?= htmlspecialchars($typeLabel) ?></option>
                <?php endforeach; ?>
            </select>
            <select name="status" class="supplier-filter-select discount-filter-select" aria-label="Filter by status">
                <option value="">All Statuses</option>
                <?php foreach ($statusOptions as $statusValue => $statusLabel): ?>
                    <option value="<?= htmlspecialchars($statusValue) ?>" <?= $statusFilter === $statusValue ? 'selected' : '' ?>><?= htmlspecialchars($statusLabel) ?></option>
                <?php endforeach; ?>
            </select>
            <div class="supplier-filter-actions discount-filter-actions">
                <button type="submit" class="btn-outline supplier-filter-btn discount-filter-btn">Filter</button>
                <?php if ($hasFilters): ?>
                    <a href="<?= BASE_URL ?>/modules/discounts/discounts.php" class="btn-outline supplier-filter-btn discount-filter-btn">Reset</a>
                <?php endif; ?>
            </div>
        </form>

        <?php if ($stats['total'] === 0): ?>
            <p class="empty-state">No discounts configured yet. Add your first discount to get started.</p>
        <?php elseif (empty($filteredDiscounts)): ?>
            <p class="empty-state">No discounts match your search or filters. <a href="<?= BASE_URL ?>/modules/discounts/discounts.php" class="discount-clear-link">Clear filters</a></p>
        <?php else: ?>
            <div class="supplier-table-wrap discount-table-wrap">
                <table class="table supplier-table discount-table">
                    <thead>
                        <tr>
                            <th>ID</th>
                            <th>Discount</th>
                            <th>Code</th>
                            <th>Type</th>
                            <th>Value</th>
                            <th>Minimum</th>
                            <th>Validity</th>
                            <th>Status</th>
                            <th class="table-actions-heading">Actions</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($filteredDiscounts as $discount): ?>
                            <?php
                            $isActive = $discount['status'] === 'active';
                            $isExpired = $isActive && !empty($discount['valid_until']) && $discount['valid_until'] < $today;
                            $isUpcoming = $isActive && !empty($discount['valid_from']) && $discount['valid_from'] > $today;
                            $validity = 'No date limit';
                            if (!empty($discount['valid_from']) && !empty($discount['valid_until'])) {
                                $validity = discountDate($discount['valid_from']) . ' – ' . discountDate($discount['valid_until']);
                            } elseif (!empty($discount['valid_from'])) {
                                $validity = 'From ' . discountDate($discount['valid_from']);
                            } elseif (!empty($discount['valid_until'])) {
                                $validity = 'Until ' . discountDate($discount['valid_until']);
                            }
                            ?>
                            <tr>
                                <td><?= (int) $discount['discount_id'] ?></td>
                                <td>
                                    <div class="discount-name"><?= htmlspecialchars($discount['name']) ?></div>
                                    <div class="supplier-meta"><?= $discount['description'] !== null && $discount['description'] !== '' ? htmlspecialchars($discount['description']) : 'No description' ?></div>
                                </td>
                                <td><span class="discount-code"><?= htmlspecialchars($discount['code']) ?></span></td>
                                <td>
                                    <span class="badge <?= $discount['type'] === 'percentage' ? 'badge-instock' : 'badge-type-fixed' ?>"><?= $discount['type'] === 'percentage' ? 'Percentage' : 'Fixed Amount' ?></span>
                                </td>
                                <td><span class="discount-value"><?= discountValueLabel($discount['type'], $discount['value']) ?></span></td>
                                <td><span class="discount-minimum">₱<?= number_format((float) $discount['minimum_purchase'], 2) ?></span></td>
                                <td>
                                    <span class="discount-validity"><?= htmlspecialchars($validity) ?></span>
                                    <span class="supplier-meta"><?= (int) $discount['usage_count'] ?> use<?= (int) $discount['usage_count'] === 1 ? '' : 's' ?></span>
                                </td>
                                <td>
                                    <?php if (!$isActive): ?>
                                        <span class="badge badge-inactive">Inactive</span>
                                    <?php elseif ($isExpired): ?>
                                        <span class="badge badge-inactive">Expired</span>
                                    <?php elseif ($isUpcoming): ?>
                                        <span class="badge badge-pending">Upcoming</span>
                                    <?php else: ?>
                                        <span class="badge badge-instock">Active</span>
                                    <?php endif; ?>
                                </td>
                                <td>
                                    <div class="row-actions">
                                        <button type="button" class="edit-row-btn" title="Edit discount" aria-label="Edit <?= htmlspecialchars($discount['name']) ?>" data-edit-discount data-id="<?= (int) $discount['discount_id'] ?>" data-name="<?= htmlspecialchars($discount['name'], ENT_QUOTES) ?>" data-code="<?= htmlspecialchars($discount['code'], ENT_QUOTES) ?>" data-description="<?= htmlspecialchars($discount['description'] ?? '', ENT_QUOTES) ?>" data-type="<?= htmlspecialchars($discount['type'], ENT_QUOTES) ?>" data-value="<?= htmlspecialchars($discount['value'], ENT_QUOTES) ?>" data-minimum="<?= htmlspecialchars($discount['minimum_purchase'], ENT_QUOTES) ?>" data-valid-from="<?= htmlspecialchars($discount['valid_from'] ?? '', ENT_QUOTES) ?>" data-valid-until="<?= htmlspecialchars($discount['valid_until'] ?? '', ENT_QUOTES) ?>" data-status="<?= htmlspecialchars($discount['status'], ENT_QUOTES) ?>">
                                            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" style="width:15px;height:15px;"><path d="M12 20h9"/><path d="M16.5 3.5a2.121 2.121 0 0 1 3 3L7 19l-4 1 1-4 12.5-12.5z"/></svg>
                                        </button>
                                        <form method="post" class="inline-delete-form" action="<?= BASE_URL ?>/modules/discounts/discounts.php"<?= $isActive ? ' onsubmit="return confirm(\'Deactivate this discount? It will no longer be available in POS.\');"' : '' ?>>
                                            <?= discountCsrfField() ?>
                                            <input type="hidden" name="action" value="toggle_discount_status">
                                            <input type="hidden" name="discount_id" value="<?= (int) $discount['discount_id'] ?>">
                                            <input type="hidden" name="status" value="<?= $isActive ? 'inactive' : 'active' ?>">
                                            <button type="submit" class="btn-icon <?= $isActive ? 'discount-status-btn' : 'btn-icon-success' ?>" title="<?= $isActive ? 'Deactivate discount' : 'Activate discount' ?>" aria-label="<?= $isActive ? 'Deactivate' : 'Activate' ?> <?= htmlspecialchars($discount['name']) ?>">
                                                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" style="width:15px;height:15px;"><path d="M18.36 6.64a9 9 0 1 1-12.73 0"/><line x1="12" y1="2" x2="12" y2="12"/></svg>
                                            </button>
                                        </form>
                                        <form method="post" class="inline-delete-form" action="<?= BASE_URL ?>/modules/discounts/discounts.php" data-confirm="Delete &quot;<?= htmlspecialchars($discount['name'], ENT_QUOTES) ?>&quot;? Discounts used on transactions cannot be deleted. This cannot be undone.">
                                            <?= discountCsrfField() ?>
                                            <input type="hidden" name="action" value="delete_discount">
                                            <input type="hidden" name="discount_id" value="<?= (int) $discount['discount_id'] ?>">
                                            <button type="submit" class="btn-icon btn-icon-danger" title="Delete discount" aria-label="Delete <?= htmlspecialchars($discount['name']) ?>">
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

<div class="modal-overlay<?= $openAddModal ? ' open' : '' ?>" id="addDiscountModal">
    <div class="modal" role="dialog" aria-modal="true" aria-labelledby="addDiscountTitle">
        <div class="modal-header">
            <h2 id="addDiscountTitle">Add Discount</h2>
            <button type="button" class="modal-close" data-close-modal aria-label="Close">&times;</button>
        </div>
        <form method="post" class="modal-form" action="<?= BASE_URL ?>/modules/discounts/discounts.php">
            <?= discountCsrfField() ?>
            <input type="hidden" name="action" value="add_discount">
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
                        <label for="addDiscountName">Discount Name</label>
                        <input type="text" id="addDiscountName" name="name" maxlength="100" value="<?= htmlspecialchars($addForm['name']) ?>" required>
                    </div>
                    <div class="form-group">
                        <label for="addDiscountCode">Discount Code</label>
                        <input type="text" id="addDiscountCode" name="code" maxlength="40" value="<?= htmlspecialchars($addForm['code']) ?>" placeholder="SENIOR, PROMO2026" required>
                    </div>
                    <div class="form-group">
                        <label for="addDiscountType">Type</label>
                        <select id="addDiscountType" name="type">
                            <?php foreach ($typeOptions as $typeValue => $typeLabel): ?>
                                <option value="<?= htmlspecialchars($typeValue) ?>" <?= $addForm['type'] === $typeValue ? 'selected' : '' ?>><?= htmlspecialchars($typeLabel) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="form-group">
                        <label for="addDiscountValue">Value</label>
                        <input type="number" id="addDiscountValue" name="value" min="0" step="0.01" value="<?= htmlspecialchars($addForm['value']) ?>" placeholder="10 or 50.00" required>
                    </div>
                    <div class="form-group">
                        <label for="addDiscountMinimum">Minimum Purchase</label>
                        <input type="number" id="addDiscountMinimum" name="minimum_purchase" min="0" step="0.01" value="<?= htmlspecialchars($addForm['minimum_purchase']) ?>">
                    </div>
                    <div class="form-group">
                        <label for="addDiscountStatus">Status</label>
                        <select id="addDiscountStatus" name="status">
                            <?php foreach ($statusOptions as $statusValue => $statusLabel): ?>
                                <option value="<?= htmlspecialchars($statusValue) ?>" <?= $addForm['status'] === $statusValue ? 'selected' : '' ?>><?= htmlspecialchars($statusLabel) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="form-group">
                        <label for="addDiscountValidFrom">Start Date</label>
                        <input type="date" id="addDiscountValidFrom" name="valid_from" value="<?= htmlspecialchars($addForm['valid_from']) ?>">
                    </div>
                    <div class="form-group">
                        <label for="addDiscountValidUntil">End Date</label>
                        <input type="date" id="addDiscountValidUntil" name="valid_until" value="<?= htmlspecialchars($addForm['valid_until']) ?>">
                    </div>
                    <div class="form-group full">
                        <label for="addDiscountDescription">Description</label>
                        <textarea id="addDiscountDescription" name="description" rows="2" maxlength="500"><?= htmlspecialchars($addForm['description']) ?></textarea>
                    </div>
                </div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn-outline" data-close-modal>Cancel</button>
                <button type="submit" class="btn-primary">Add Discount</button>
            </div>
        </form>
    </div>
</div>

<div class="modal-overlay<?= $openEditModal ? ' open' : '' ?>" id="editDiscountModal">
    <div class="modal" role="dialog" aria-modal="true" aria-labelledby="editDiscountTitle">
        <div class="modal-header">
            <h2 id="editDiscountTitle">Edit Discount</h2>
            <button type="button" class="modal-close" data-close-modal aria-label="Close">&times;</button>
        </div>
        <form method="post" class="modal-form" action="<?= BASE_URL ?>/modules/discounts/discounts.php">
            <?= discountCsrfField() ?>
            <input type="hidden" name="action" value="update_discount">
            <input type="hidden" name="discount_id" value="<?= (int) ($editForm['discount_id'] ?? 0) ?>">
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
                        <label for="editDiscountName">Discount Name</label>
                        <input type="text" id="editDiscountName" name="name" maxlength="100" value="<?= htmlspecialchars($editForm['name'] ?? '') ?>" required>
                    </div>
                    <div class="form-group">
                        <label for="editDiscountCode">Discount Code</label>
                        <input type="text" id="editDiscountCode" name="code" maxlength="40" value="<?= htmlspecialchars($editForm['code'] ?? '') ?>" required>
                    </div>
                    <div class="form-group">
                        <label for="editDiscountType">Type</label>
                        <select id="editDiscountType" name="type">
                            <?php foreach ($typeOptions as $typeValue => $typeLabel): ?>
                                <option value="<?= htmlspecialchars($typeValue) ?>" <?= ($editForm['type'] ?? 'percentage') === $typeValue ? 'selected' : '' ?>><?= htmlspecialchars($typeLabel) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="form-group">
                        <label for="editDiscountValue">Value</label>
                        <input type="number" id="editDiscountValue" name="value" min="0" step="0.01" value="<?= htmlspecialchars($editForm['value'] ?? '') ?>" required>
                    </div>
                    <div class="form-group">
                        <label for="editDiscountMinimum">Minimum Purchase</label>
                        <input type="number" id="editDiscountMinimum" name="minimum_purchase" min="0" step="0.01" value="<?= htmlspecialchars($editForm['minimum_purchase'] ?? '0') ?>">
                    </div>
                    <div class="form-group">
                        <label for="editDiscountStatus">Status</label>
                        <select id="editDiscountStatus" name="status">
                            <?php foreach ($statusOptions as $statusValue => $statusLabel): ?>
                                <option value="<?= htmlspecialchars($statusValue) ?>" <?= ($editForm['status'] ?? 'active') === $statusValue ? 'selected' : '' ?>><?= htmlspecialchars($statusLabel) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="form-group">
                        <label for="editDiscountValidFrom">Start Date</label>
                        <input type="date" id="editDiscountValidFrom" name="valid_from" value="<?= htmlspecialchars($editForm['valid_from'] ?? '') ?>">
                    </div>
                    <div class="form-group">
                        <label for="editDiscountValidUntil">End Date</label>
                        <input type="date" id="editDiscountValidUntil" name="valid_until" value="<?= htmlspecialchars($editForm['valid_until'] ?? '') ?>">
                    </div>
                    <div class="form-group full">
                        <label for="editDiscountDescription">Description</label>
                        <textarea id="editDiscountDescription" name="description" rows="2" maxlength="500"><?= htmlspecialchars($editForm['description'] ?? '') ?></textarea>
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

    var addModal = document.getElementById('addDiscountModal');
    var addModalControls = setupModal(addModal);

    document.querySelectorAll('[data-open-modal="addDiscountModal"]').forEach(function (button) {
        button.addEventListener('click', function () {
            if (addModalControls) {
                addModalControls.open();
            }
        });
    });

    var editModal = document.getElementById('editDiscountModal');
    var editModalControls = setupModal(editModal);
    var editForm = editModal ? editModal.querySelector('form') : null;

    document.querySelectorAll('[data-edit-discount]').forEach(function (button) {
        button.addEventListener('click', function () {
            if (!editForm || !editModalControls) {
                return;
            }

            var fields = editForm.elements;
            fields['discount_id'].value = button.dataset.id || '';
            fields['name'].value = button.dataset.name || '';
            fields['code'].value = button.dataset.code || '';
            fields['description'].value = button.dataset.description || '';
            fields['type'].value = button.dataset.type || 'percentage';
            fields['value'].value = button.dataset.value || '';
            fields['minimum_purchase'].value = button.dataset.minimum || '0';
            fields['valid_from'].value = button.dataset.validFrom || '';
            fields['valid_until'].value = button.dataset.validUntil || '';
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
