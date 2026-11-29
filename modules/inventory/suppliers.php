<?php
require_once __DIR__ . '/../../config/session.php';
require_once __DIR__ . '/../../config/constants.php';
require_once __DIR__ . '/../../config/database.php';
require_once __DIR__ . '/../../includes/functions.php';
require_once __DIR__ . '/../../includes/auth.php';
requireLogin();

$supplierCategories = [
    'Coffee Beans',
    'Dairy Products',
    'Syrups',
    'Sweeteners',
    'Baking Supplies',
    'Packaging',
    'General Supplies',
    'Other',
];

function setSupplierNotice(string $message, string $type = 'success'): void
{
    $_SESSION['supplier_notice'] = ['message' => $message, 'type' => $type];
}

function pullSupplierNotice(): ?array
{
    if (!isset($_SESSION['supplier_notice'])) {
        return null;
    }

    $notice = $_SESSION['supplier_notice'];
    unset($_SESSION['supplier_notice']);

    if (!is_array($notice) || !isset($notice['message'])) {
        return ['message' => (string) $notice, 'type' => 'success'];
    }

    return [
        'message' => (string) $notice['message'],
        'type' => ($notice['type'] ?? 'success') === 'error' ? 'error' : 'success',
    ];
}

function supplierCsrfToken(): string
{
    if (empty($_SESSION['supplier_csrf_token'])) {
        $_SESSION['supplier_csrf_token'] = bin2hex(random_bytes(32));
    }

    return (string) $_SESSION['supplier_csrf_token'];
}

function supplierCsrfField(): string
{
    return '<input type="hidden" name="csrf_token" value="' . htmlspecialchars(supplierCsrfToken(), ENT_QUOTES, 'UTF-8') . '">';
}

function verifySupplierCsrf(string $token): bool
{
    return !empty($_SESSION['supplier_csrf_token']) && hash_equals((string) $_SESSION['supplier_csrf_token'], $token);
}

function supplierRequestString(array $data, string $key, string $default = ''): string
{
    $value = $data[$key] ?? $default;
    return is_scalar($value) ? trim((string) $value) : $default;
}

function supplierDate(?string $date, bool $includeTime = false): string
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

function validateSupplierForm(PDO $pdo, array $form, array $categories, int $supplierId): array
{
    $errors = [];

    if ($supplierId > 0) {
        $stmt = $pdo->prepare("SELECT supplier_id FROM suppliers WHERE supplier_id = ? LIMIT 1");
        $stmt->execute([$supplierId]);
        if (!$stmt->fetch()) {
            $errors[] = 'Supplier not found.';
        }
    }

    if ($form['name'] === '') {
        $errors[] = 'Supplier name is required.';
    } elseif (strlen($form['name']) > 100) {
        $errors[] = 'Supplier name must not exceed 100 characters.';
    }

    if (!in_array($form['category'], $categories, true)) {
        $errors[] = 'Invalid supplier category.';
    }

    if ($form['contact_person'] === '') {
        $errors[] = 'Contact person is required.';
    } elseif (strlen($form['contact_person']) > 100) {
        $errors[] = 'Contact person must not exceed 100 characters.';
    }

    if ($form['phone'] === '') {
        $errors[] = 'Phone number is required.';
    } elseif (strlen($form['phone']) > 20) {
        $errors[] = 'Phone number must not exceed 20 characters.';
    } elseif (!preg_match('/^[0-9+\-().\s]+$/', $form['phone'])) {
        $errors[] = 'Phone number contains invalid characters.';
    } elseif (strlen(preg_replace('/\D/', '', $form['phone'])) < 7) {
        $errors[] = 'Phone number must contain at least 7 digits.';
    }

    if ($form['email'] !== '') {
        if (strlen($form['email']) > 100) {
            $errors[] = 'Email address must not exceed 100 characters.';
        } elseif (!filter_var($form['email'], FILTER_VALIDATE_EMAIL)) {
            $errors[] = 'Email address must be a valid email.';
        }
    }

    if (strlen($form['address']) > 500) {
        $errors[] = 'Address must not exceed 500 characters.';
    }

    if (strlen($form['products_supplied']) > 1000) {
        $errors[] = 'Products supplied must not exceed 1000 characters.';
    }

    if (strlen($form['notes']) > 2000) {
        $errors[] = 'Notes must not exceed 2000 characters.';
    }

    if ($form['name'] !== '') {
        $stmt = $pdo->prepare("SELECT supplier_id FROM suppliers WHERE name = ? AND supplier_id <> ? LIMIT 1");
        $stmt->execute([$form['name'], $supplierId]);
        if ($stmt->fetch()) {
            $errors[] = 'A supplier with this name already exists.';
        }
    }

    return $errors;
}

$addForm = [
    'name' => '',
    'category' => 'Other',
    'contact_person' => '',
    'phone' => '',
    'email' => '',
    'address' => '',
    'products_supplied' => '',
    'notes' => '',
];
$addErrors = [];
$openAddModal = false;

$editForm = [];
$editErrors = [];
$openEditModal = false;

$requestMethod = $_SERVER['REQUEST_METHOD'] ?? 'GET';
$action = $_POST['action'] ?? '';

if ($requestMethod === 'POST' && !verifySupplierCsrf(supplierRequestString($_POST, 'csrf_token'))) {
    setSupplierNotice('Your session expired. Please try again.', 'error');
    redirect(BASE_URL . '/modules/inventory/suppliers.php');
}

if ($requestMethod === 'POST' && $action === 'delete_supplier') {
    $supplierId = (int) ($_POST['supplier_id'] ?? 0);

    if ($supplierId <= 0) {
        setSupplierNotice('Invalid supplier.', 'error');
    } else {
        try {
            $stmt = $pdo->prepare("
                SELECT s.name,
                       (SELECT COUNT(*) FROM ingredients i WHERE i.supplier_id = s.supplier_id) AS primary_count,
                       (SELECT COUNT(*) FROM supplier_ingredients si WHERE si.supplier_id = s.supplier_id) AS linked_count
                FROM suppliers s
                WHERE s.supplier_id = ?
                LIMIT 1
            ");
            $stmt->execute([$supplierId]);
            $supplier = $stmt->fetch();

            if (!$supplier) {
                setSupplierNotice('Supplier not found.', 'error');
            } else {
                $pdo->beginTransaction();

                $stmt = $pdo->prepare("DELETE FROM suppliers WHERE supplier_id = ?");
                $stmt->execute([$supplierId]);

                $pdo->commit();

                $details = [];
                if ((int) $supplier['primary_count'] > 0) {
                    $details[] = (int) $supplier['primary_count'] . ' primary ingredient link' . ((int) $supplier['primary_count'] === 1 ? '' : 's') . ' cleared';
                }
                if ((int) $supplier['linked_count'] > 0) {
                    $details[] = (int) $supplier['linked_count'] . ' secondary ingredient link' . ((int) $supplier['linked_count'] === 1 ? '' : 's') . ' removed';
                }

                $message = 'Supplier ' . $supplier['name'] . ' deleted successfully.';
                if (!empty($details)) {
                    $message .= ' ' . implode(' and ', $details) . '.';
                }
                setSupplierNotice($message);
            }
        } catch (PDOException $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            error_log('Supplier delete error: ' . $e->getMessage());
            setSupplierNotice('Failed to delete supplier. Please try again.', 'error');
        }
    }

    redirect(BASE_URL . '/modules/inventory/suppliers.php');
}

if ($requestMethod === 'POST' && $action === 'toggle_supplier_status') {
    $supplierId = (int) ($_POST['supplier_id'] ?? 0);
    $newStatus = $_POST['status'] ?? '';

    if ($supplierId <= 0 || !in_array($newStatus, ['active', 'inactive'], true)) {
        setSupplierNotice('Invalid supplier status request.', 'error');
    } else {
        try {
            $stmt = $pdo->prepare("SELECT name, status FROM suppliers WHERE supplier_id = ? LIMIT 1");
            $stmt->execute([$supplierId]);
            $supplier = $stmt->fetch();

            if (!$supplier) {
                setSupplierNotice('Supplier not found.', 'error');
            } elseif ($supplier['status'] === $newStatus) {
                setSupplierNotice('Supplier is already ' . $newStatus . '.');
            } else {
                $stmt = $pdo->prepare("UPDATE suppliers SET status = ? WHERE supplier_id = ?");
                $stmt->execute([$newStatus, $supplierId]);
                setSupplierNotice('Supplier ' . ($newStatus === 'inactive' ? 'deactivated' : 'activated') . ' successfully.');
            }
        } catch (PDOException $e) {
            error_log('Supplier status error: ' . $e->getMessage());
            setSupplierNotice('Failed to update supplier status. Please try again.', 'error');
        }
    }

    redirect(BASE_URL . '/modules/inventory/suppliers.php');
}

if ($requestMethod === 'POST' && in_array($action, ['add_supplier', 'update_supplier'], true)) {
    $isEdit = $action === 'update_supplier';
    $supplierId = $isEdit ? (int) ($_POST['supplier_id'] ?? 0) : 0;

    $form = [
        'supplier_id' => $supplierId,
        'name' => supplierRequestString($_POST, 'name'),
        'category' => supplierRequestString($_POST, 'category', 'Other'),
        'contact_person' => supplierRequestString($_POST, 'contact_person'),
        'phone' => supplierRequestString($_POST, 'phone'),
        'email' => supplierRequestString($_POST, 'email'),
        'address' => supplierRequestString($_POST, 'address'),
        'products_supplied' => supplierRequestString($_POST, 'products_supplied'),
        'notes' => supplierRequestString($_POST, 'notes'),
    ];

    $errors = validateSupplierForm($pdo, $form, $supplierCategories, $supplierId);

    if (empty($errors)) {
        try {
            $email = $form['email'] !== '' ? $form['email'] : null;
            $address = $form['address'] !== '' ? $form['address'] : null;
            $productsSupplied = $form['products_supplied'] !== '' ? $form['products_supplied'] : null;
            $notes = $form['notes'] !== '' ? $form['notes'] : null;

            if ($isEdit) {
                $stmt = $pdo->prepare("
                    UPDATE suppliers
                    SET name = ?, category = ?, contact_person = ?, phone = ?, email = ?,
                        address = ?, products_supplied = ?, notes = ?
                    WHERE supplier_id = ?
                ");
                $stmt->execute([
                    $form['name'],
                    $form['category'],
                    $form['contact_person'],
                    $form['phone'],
                    $email,
                    $address,
                    $productsSupplied,
                    $notes,
                    $supplierId,
                ]);
                setSupplierNotice('Supplier updated successfully.');
            } else {
                $stmt = $pdo->prepare("
                    INSERT INTO suppliers (name, category, contact_person, phone, email, address, products_supplied, notes)
                    VALUES (?, ?, ?, ?, ?, ?, ?, ?)
                ");
                $stmt->execute([
                    $form['name'],
                    $form['category'],
                    $form['contact_person'],
                    $form['phone'],
                    $email,
                    $address,
                    $productsSupplied,
                    $notes,
                ]);
                setSupplierNotice('Supplier added successfully.');
            }

            redirect(BASE_URL . '/modules/inventory/suppliers.php');
        } catch (PDOException $e) {
            error_log('Supplier save error: ' . $e->getMessage());
            if ((string) $e->getCode() === '23000' || stripos($e->getMessage(), 'uq_suppliers_name') !== false) {
                $errors[] = 'A supplier with this name already exists.';
            } else {
                $errors[] = 'Failed to save supplier. Please try again.';
            }
        }
    }

    if ($isEdit) {
        $editForm = $form;
        $editErrors = $errors;
        $openEditModal = true;
    } else {
        $addForm = $form;
        $addErrors = $errors;
        $openAddModal = true;
    }
}

$search = supplierRequestString($_GET, 'q');
$categoryFilter = supplierRequestString($_GET, 'category');
$statusFilter = supplierRequestString($_GET, 'status');
$statusOptions = ['active' => 'Active', 'inactive' => 'Inactive'];

if (!in_array($categoryFilter, $supplierCategories, true)) {
    $categoryFilter = '';
}

if (!array_key_exists($statusFilter, $statusOptions)) {
    $statusFilter = '';
}

$hasFilters = $search !== '' || $categoryFilter !== '' || $statusFilter !== '';

$allStatuses = [];
try {
    $allStatuses = $pdo->query("SELECT status FROM suppliers")->fetchAll();
} catch (PDOException $e) {
    error_log('Supplier stats error: ' . $e->getMessage());
    setSupplierNotice('Failed to load suppliers. Please try again.', 'error');
}

$stats = [
    'total' => count($allStatuses),
    'active' => 0,
    'inactive' => 0,
    'ingredients' => 0,
];

foreach ($allStatuses as $statusRow) {
    if ($statusRow['status'] === 'active') {
        $stats['active']++;
    } else {
        $stats['inactive']++;
    }
}

try {
    $stats['ingredients'] = (int) $pdo->query("
        SELECT COUNT(*) FROM (
            SELECT ingredient_id FROM ingredients WHERE supplier_id IS NOT NULL
            UNION
            SELECT ingredient_id FROM supplier_ingredients
        ) linked_ingredients
    ")->fetchColumn();
} catch (PDOException $e) {
    error_log('Supplier ingredient stats error: ' . $e->getMessage());
    $stats['ingredients'] = 0;
}

$supplierSql = "
    SELECT s.*,
           (
               (SELECT COUNT(*) FROM ingredients i WHERE i.supplier_id = s.supplier_id)
               +
               (SELECT COUNT(*) FROM supplier_ingredients si
                WHERE si.supplier_id = s.supplier_id
                  AND NOT EXISTS (
                      SELECT 1 FROM ingredients i2
                      WHERE i2.ingredient_id = si.ingredient_id
                        AND i2.supplier_id = s.supplier_id
                  ))
           ) AS ingredient_count
    FROM suppliers s
    WHERE 1 = 1
";
$supplierParams = [];

if ($search !== '') {
    $supplierSql .= " AND CONCAT_WS(' ', s.name, s.category, s.contact_person, s.phone, s.email, s.address, s.products_supplied, s.notes, s.status) LIKE :search";
    $supplierParams[':search'] = '%' . $search . '%';
}

if ($categoryFilter !== '') {
    $supplierSql .= " AND s.category = :category";
    $supplierParams[':category'] = $categoryFilter;
}

if ($statusFilter !== '') {
    $supplierSql .= " AND s.status = :status";
    $supplierParams[':status'] = $statusFilter;
}

$supplierSql .= " ORDER BY s.status ASC, s.name ASC";

$filteredSuppliers = [];
try {
    $stmt = $pdo->prepare($supplierSql);
    $stmt->execute($supplierParams);
    $filteredSuppliers = $stmt->fetchAll();
} catch (PDOException $e) {
    error_log('Supplier list error: ' . $e->getMessage());
    setSupplierNotice('Failed to load suppliers. Please try again.', 'error');
}

require_once __DIR__ . '/../../includes/dashboard_header.php';
?>

<div class="page-header">
    <div class="page-header-left">
        <h1>Suppliers</h1>
        <p>Manage supplier contacts, categories, and linked ingredients</p>
        <div class="page-header-accent"></div>
    </div>
    <div class="page-header-actions">
        <button type="button" class="btn-primary" style="width:auto;" data-open-modal="addSupplierModal">
            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" style="width:16px;height:16px;"><line x1="12" y1="5" x2="12" y2="19"/><line x1="5" y1="12" x2="19" y2="12"/></svg>
            Add Supplier
        </button>
    </div>
</div>

<?php if ($notice = pullSupplierNotice()): ?>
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
            <span class="stat-label">Total Suppliers</span>
            <span class="stat-value"><?= $stats['total'] ?></span>
        </div>
    </div>
    <div class="stat-card stat-orders">
        <div class="stat-icon">
            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><polyline points="20 6 9 17 4 12"/></svg>
        </div>
        <div class="stat-info">
            <span class="stat-label">Active Suppliers</span>
            <span class="stat-value"><?= $stats['active'] ?></span>
        </div>
    </div>
    <div class="stat-card stat-stock">
        <div class="stat-icon">
            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><circle cx="12" cy="12" r="10"/><line x1="15" y1="9" x2="9" y2="15"/><line x1="9" y1="9" x2="15" y2="15"/></svg>
        </div>
        <div class="stat-info">
            <span class="stat-label">Inactive Suppliers</span>
            <span class="stat-value"><?= $stats['inactive'] ?></span>
        </div>
    </div>
    <div class="stat-card stat-pending">
        <div class="stat-icon">
            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M21 16V8a2 2 0 0 0-1-1.73l-7-4a2 2 0 0 0-2 0l-7 4A2 2 0 0 0 3 8v8a2 2 0 0 0 1 1.73l7 4a2 2 0 0 0 2 0l7-4A2 2 0 0 0 21 16z"/></svg>
        </div>
        <div class="stat-info">
            <span class="stat-label">Total Ingredients Supplied</span>
            <span class="stat-value"><?= $stats['ingredients'] ?></span>
        </div>
    </div>
</div>

<div class="card card-full">
    <div class="card-header">
        <div class="card-header-left">
            <span class="card-header-icon">
                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M17 21v-2a4 4 0 0 0-4-4H5a4 4 0 0 0-4 4v2"/><circle cx="9" cy="7" r="4"/><path d="M23 21v-2a4 4 0 0 0-3-3.87"/><path d="M16 3.13a4 4 0 0 1 0 7.75"/></svg>
            </span>
            <h2>Supplier Directory</h2>
        </div>
        <div class="card-header-right">
            <span class="supplier-result-count">Showing <?= count($filteredSuppliers) ?> of <?= $stats['total'] ?></span>
        </div>
    </div>
    <div class="card-body">
        <form method="get" class="supplier-filters" action="<?= BASE_URL ?>/modules/inventory/suppliers.php" role="search">
            <div class="supplier-search">
                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><circle cx="11" cy="11" r="8"/><line x1="21" y1="21" x2="16.65" y2="16.65"/></svg>
                <input type="search" name="q" value="<?= htmlspecialchars($search) ?>" placeholder="Search name, contact, phone, email..." aria-label="Search suppliers">
            </div>
            <select name="category" class="supplier-filter-select" aria-label="Filter by category">
                <option value="">All Categories</option>
                <?php foreach ($supplierCategories as $category): ?>
                    <option value="<?= htmlspecialchars($category) ?>" <?= $categoryFilter === $category ? 'selected' : '' ?>><?= htmlspecialchars($category) ?></option>
                <?php endforeach; ?>
            </select>
            <select name="status" class="supplier-filter-select" aria-label="Filter by status">
                <option value="">All Statuses</option>
                <?php foreach ($statusOptions as $statusValue => $statusLabel): ?>
                    <option value="<?= htmlspecialchars($statusValue) ?>" <?= $statusFilter === $statusValue ? 'selected' : '' ?>><?= htmlspecialchars($statusLabel) ?></option>
                <?php endforeach; ?>
            </select>
            <div class="supplier-filter-actions">
                <button type="submit" class="btn-outline supplier-filter-btn">Filter</button>
                <?php if ($hasFilters): ?>
                    <a href="<?= BASE_URL ?>/modules/inventory/suppliers.php" class="btn-outline supplier-filter-btn">Reset</a>
                <?php endif; ?>
            </div>
        </form>

        <?php if ($stats['total'] === 0): ?>
            <p class="empty-state">No suppliers available yet. Add your first supplier to get started.</p>
        <?php elseif (empty($filteredSuppliers)): ?>
            <p class="empty-state">No suppliers match your search or filters. <a href="<?= BASE_URL ?>/modules/inventory/suppliers.php" class="supplier-clear-link">Clear filters</a></p>
        <?php else: ?>
            <div class="supplier-table-wrap">
                <table class="table supplier-table">
                    <thead>
                        <tr>
                            <th>ID</th>
                            <th>Supplier</th>
                            <th>Contact Person</th>
                            <th>Category</th>
                            <th>Ingredients</th>
                            <th>Status</th>
                            <th>Dates</th>
                            <th class="table-actions-heading">Actions</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($filteredSuppliers as $supplier): ?>
                            <?php
                            $isActive = $supplier['status'] === 'active';
                            $ingredientCount = (int) $supplier['ingredient_count'];
                            $productsSupplied = trim((string) ($supplier['products_supplied'] ?? ''));
                            ?>
                            <tr>
                                <td><?= (int) $supplier['supplier_id'] ?></td>
                                <td>
                                    <div class="supplier-name"><?= htmlspecialchars($supplier['name']) ?></div>
                                    <div class="supplier-meta"><?= $productsSupplied !== '' ? htmlspecialchars($productsSupplied) : 'No products listed' ?></div>
                                </td>
                                <td>
                                    <div class="supplier-contact">
                                        <span><?= htmlspecialchars($supplier['contact_person'] ?? '—') ?></span>
                                        <span class="supplier-meta"><?= htmlspecialchars($supplier['phone'] ?? '—') ?></span>
                                        <?php if (!empty($supplier['email'])): ?>
                                            <span class="supplier-meta"><?= htmlspecialchars($supplier['email']) ?></span>
                                        <?php endif; ?>
                                    </div>
                                </td>
                                <td><?= htmlspecialchars($supplier['category']) ?></td>
                                <td>
                                    <span class="supplier-ingredient-count"><?= $ingredientCount ?></span>
                                    <span class="supplier-meta">linked ingredient<?= $ingredientCount === 1 ? '' : 's' ?></span>
                                </td>
                                <td>
                                    <span class="badge <?= $isActive ? 'badge-instock' : 'badge-inactive' ?>"><?= $isActive ? 'Active' : 'Inactive' ?></span>
                                </td>
                                <td>
                                    <div class="supplier-dates">
                                        <span>Created: <?= supplierDate($supplier['created_at'], true) ?></span>
                                        <span>Updated: <?= supplierDate($supplier['updated_at'], true) ?></span>
                                    </div>
                                </td>
                                <td>
                                    <div class="row-actions">
                                        <a class="btn-icon" href="<?= BASE_URL ?>/modules/inventory/supplier_details.php?id=<?= (int) $supplier['supplier_id'] ?>" title="View supplier details" aria-label="View <?= htmlspecialchars($supplier['name']) ?>">
                                            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" style="width:15px;height:15px;"><path d="M1 12s4-8 11-8 11 8 11 8-4 8-11 8-11-8-11-8z"/><circle cx="12" cy="12" r="3"/></svg>
                                        </a>
                                        <button
                                            type="button"
                                            class="edit-row-btn"
                                            title="Edit supplier"
                                            aria-label="Edit <?= htmlspecialchars($supplier['name']) ?>"
                                            data-edit-supplier
                                            data-id="<?= (int) $supplier['supplier_id'] ?>"
                                            data-name="<?= htmlspecialchars($supplier['name'], ENT_QUOTES) ?>"
                                            data-category="<?= htmlspecialchars($supplier['category'], ENT_QUOTES) ?>"
                                            data-contact="<?= htmlspecialchars($supplier['contact_person'] ?? '', ENT_QUOTES) ?>"
                                            data-phone="<?= htmlspecialchars($supplier['phone'] ?? '', ENT_QUOTES) ?>"
                                            data-email="<?= htmlspecialchars($supplier['email'] ?? '', ENT_QUOTES) ?>"
                                            data-address="<?= htmlspecialchars($supplier['address'] ?? '', ENT_QUOTES) ?>"
                                            data-products="<?= htmlspecialchars($supplier['products_supplied'] ?? '', ENT_QUOTES) ?>"
                                            data-notes="<?= htmlspecialchars($supplier['notes'] ?? '', ENT_QUOTES) ?>"
                                        >
                                            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" style="width:15px;height:15px;"><path d="M12 20h9"/><path d="M16.5 3.5a2.121 2.121 0 0 1 3 3L7 19l-4 1 1-4 12.5-12.5z"/></svg>
                                        </button>
                                        <form method="post" class="inline-delete-form" action="<?= BASE_URL ?>/modules/inventory/suppliers.php"<?= $isActive ? ' onsubmit="return confirm(\'Deactivate this supplier? It will remain in records but will not be available for new ingredient assignments.\');"' : '' ?>>
                                            <?= supplierCsrfField() ?>
                                            <input type="hidden" name="action" value="toggle_supplier_status">
                                            <input type="hidden" name="supplier_id" value="<?= (int) $supplier['supplier_id'] ?>">
                                            <input type="hidden" name="status" value="<?= $isActive ? 'inactive' : 'active' ?>">
                                            <button type="submit" class="btn-icon <?= $isActive ? 'supplier-status-btn' : 'btn-icon-success' ?>" title="<?= $isActive ? 'Deactivate supplier' : 'Activate supplier' ?>" aria-label="<?= $isActive ? 'Deactivate' : 'Activate' ?> <?= htmlspecialchars($supplier['name']) ?>">
                                                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" style="width:15px;height:15px;"><path d="M18.36 6.64a9 9 0 1 1-12.73 0"/><line x1="12" y1="2" x2="12" y2="12"/></svg>
                                            </button>
                                        </form>
                                        <form method="post" class="inline-delete-form" action="<?= BASE_URL ?>/modules/inventory/suppliers.php" data-confirm="Delete &quot;<?= htmlspecialchars($supplier['name'], ENT_QUOTES) ?>&quot;? Ingredients will remain in inventory, but supplier links will be cleared or removed. This cannot be undone.">
                                            <?= supplierCsrfField() ?>
                                            <input type="hidden" name="action" value="delete_supplier">
                                            <input type="hidden" name="supplier_id" value="<?= (int) $supplier['supplier_id'] ?>">
                                            <button type="submit" class="btn-icon btn-icon-danger" title="Delete supplier" aria-label="Delete <?= htmlspecialchars($supplier['name']) ?>">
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

<div class="modal-overlay<?= $openAddModal ? ' open' : '' ?>" id="addSupplierModal">
    <div class="modal" role="dialog" aria-modal="true" aria-labelledby="addSupplierTitle">
        <div class="modal-header">
            <h2 id="addSupplierTitle">Add Supplier</h2>
            <button type="button" class="modal-close" data-close-modal aria-label="Close">&times;</button>
        </div>
        <form method="post" class="modal-form" action="<?= BASE_URL ?>/modules/inventory/suppliers.php">
            <?= supplierCsrfField() ?>
            <input type="hidden" name="action" value="add_supplier">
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
                        <label for="addSupplierName">Supplier Name</label>
                        <input type="text" id="addSupplierName" name="name" maxlength="100" value="<?= htmlspecialchars($addForm['name']) ?>" required>
                    </div>
                    <div class="form-group">
                        <label for="addSupplierCategory">Category</label>
                        <select id="addSupplierCategory" name="category" required>
                            <?php foreach ($supplierCategories as $category): ?>
                                <option value="<?= htmlspecialchars($category) ?>" <?= $addForm['category'] === $category ? 'selected' : '' ?>><?= htmlspecialchars($category) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="form-group">
                        <label for="addSupplierContact">Contact Person</label>
                        <input type="text" id="addSupplierContact" name="contact_person" maxlength="100" value="<?= htmlspecialchars($addForm['contact_person']) ?>" required>
                    </div>
                    <div class="form-group">
                        <label for="addSupplierPhone">Phone</label>
                        <input type="tel" id="addSupplierPhone" name="phone" maxlength="20" value="<?= htmlspecialchars($addForm['phone']) ?>" placeholder="+63 912 345 6789" required>
                    </div>
                    <div class="form-group full">
                        <label for="addSupplierEmail">Email</label>
                        <input type="email" id="addSupplierEmail" name="email" maxlength="100" value="<?= htmlspecialchars($addForm['email']) ?>">
                    </div>
                    <div class="form-group full">
                        <label for="addSupplierAddress">Address</label>
                        <textarea id="addSupplierAddress" name="address" rows="2" maxlength="500"><?= htmlspecialchars($addForm['address']) ?></textarea>
                    </div>
                    <div class="form-group full">
                        <label for="addSupplierProducts">Products Supplied</label>
                        <textarea id="addSupplierProducts" name="products_supplied" rows="2" maxlength="1000" placeholder="e.g. Coffee beans, milk, syrups"><?= htmlspecialchars($addForm['products_supplied']) ?></textarea>
                    </div>
                    <div class="form-group full">
                        <label for="addSupplierNotes">Notes</label>
                        <textarea id="addSupplierNotes" name="notes" rows="2" maxlength="2000"><?= htmlspecialchars($addForm['notes']) ?></textarea>
                    </div>
                </div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn-outline" data-close-modal>Cancel</button>
                <button type="submit" class="btn-primary">Add Supplier</button>
            </div>
        </form>
    </div>
</div>

<div class="modal-overlay<?= $openEditModal ? ' open' : '' ?>" id="editSupplierModal">
    <div class="modal" role="dialog" aria-modal="true" aria-labelledby="editSupplierTitle">
        <div class="modal-header">
            <h2 id="editSupplierTitle">Edit Supplier</h2>
            <button type="button" class="modal-close" data-close-modal aria-label="Close">&times;</button>
        </div>
        <form method="post" class="modal-form" action="<?= BASE_URL ?>/modules/inventory/suppliers.php">
            <?= supplierCsrfField() ?>
            <input type="hidden" name="action" value="update_supplier">
            <input type="hidden" name="supplier_id" value="<?= (int) ($editForm['supplier_id'] ?? 0) ?>">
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
                        <label for="editSupplierName">Supplier Name</label>
                        <input type="text" id="editSupplierName" name="name" maxlength="100" value="<?= htmlspecialchars($editForm['name'] ?? '') ?>" required>
                    </div>
                    <div class="form-group">
                        <label for="editSupplierCategory">Category</label>
                        <select id="editSupplierCategory" name="category" required>
                            <?php foreach ($supplierCategories as $category): ?>
                                <option value="<?= htmlspecialchars($category) ?>" <?= ($editForm['category'] ?? '') === $category ? 'selected' : '' ?>><?= htmlspecialchars($category) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="form-group">
                        <label for="editSupplierContact">Contact Person</label>
                        <input type="text" id="editSupplierContact" name="contact_person" maxlength="100" value="<?= htmlspecialchars($editForm['contact_person'] ?? '') ?>" required>
                    </div>
                    <div class="form-group">
                        <label for="editSupplierPhone">Phone</label>
                        <input type="tel" id="editSupplierPhone" name="phone" maxlength="20" value="<?= htmlspecialchars($editForm['phone'] ?? '') ?>" required>
                    </div>
                    <div class="form-group full">
                        <label for="editSupplierEmail">Email</label>
                        <input type="email" id="editSupplierEmail" name="email" maxlength="100" value="<?= htmlspecialchars($editForm['email'] ?? '') ?>">
                    </div>
                    <div class="form-group full">
                        <label for="editSupplierAddress">Address</label>
                        <textarea id="editSupplierAddress" name="address" rows="2" maxlength="500"><?= htmlspecialchars($editForm['address'] ?? '') ?></textarea>
                    </div>
                    <div class="form-group full">
                        <label for="editSupplierProducts">Products Supplied</label>
                        <textarea id="editSupplierProducts" name="products_supplied" rows="2" maxlength="1000"><?= htmlspecialchars($editForm['products_supplied'] ?? '') ?></textarea>
                    </div>
                    <div class="form-group full">
                        <label for="editSupplierNotes">Notes</label>
                        <textarea id="editSupplierNotes" name="notes" rows="2" maxlength="2000"><?= htmlspecialchars($editForm['notes'] ?? '') ?></textarea>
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

    var addModal = document.getElementById('addSupplierModal');
    var addModalControls = setupModal(addModal);

    document.querySelectorAll('[data-open-modal="addSupplierModal"]').forEach(function (button) {
        button.addEventListener('click', function () {
            if (addModalControls) {
                addModalControls.open();
            }
        });
    });

    var editModal = document.getElementById('editSupplierModal');
    var editModalControls = setupModal(editModal);
    var editForm = editModal ? editModal.querySelector('form') : null;

    document.querySelectorAll('[data-edit-supplier]').forEach(function (button) {
        button.addEventListener('click', function () {
            if (!editForm || !editModalControls) {
                return;
            }

            var fields = editForm.elements;
            fields['supplier_id'].value = button.dataset.id || '';
            fields['name'].value = button.dataset.name || '';
            fields['category'].value = button.dataset.category || 'Other';
            fields['contact_person'].value = button.dataset.contact || '';
            fields['phone'].value = button.dataset.phone || '';
            fields['email'].value = button.dataset.email || '';
            fields['address'].value = button.dataset.address || '';
            fields['products_supplied'].value = button.dataset.products || '';
            fields['notes'].value = button.dataset.notes || '';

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
