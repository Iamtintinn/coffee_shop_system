<?php
require_once __DIR__ . '/../../config/session.php';
require_once __DIR__ . '/../../config/constants.php';
require_once __DIR__ . '/../../config/database.php';
require_once __DIR__ . '/../../includes/functions.php';
require_once __DIR__ . '/../../includes/auth.php';
requireLogin();

function setSupplierDetailNotice(string $message, string $type = 'success'): void
{
    $_SESSION['supplier_detail_notice'] = ['message' => $message, 'type' => $type];
}

function pullSupplierDetailNotice(): ?array
{
    if (!isset($_SESSION['supplier_detail_notice'])) {
        return null;
    }

    $notice = $_SESSION['supplier_detail_notice'];
    unset($_SESSION['supplier_detail_notice']);

    if (!is_array($notice) || !isset($notice['message'])) {
        return ['message' => (string) $notice, 'type' => 'success'];
    }

    return $notice;
}

function supplierDetailDate(?string $date, bool $includeTime = false): string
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

function supplierDetailMultiline(?string $value): string
{
    if ($value === null || trim($value) === '') {
        return '—';
    }

    return nl2br(htmlspecialchars($value, ENT_QUOTES, 'UTF-8'));
}

function supplierIngredientStatus(float $stockQuantity, float $minStockLevel): array
{
    if ($stockQuantity <= 0) {
        return ['label' => 'Out of Stock', 'class' => 'badge-outstock'];
    }

    if ($stockQuantity <= $minStockLevel) {
        return ['label' => 'Low Stock', 'class' => 'badge-lowstock'];
    }

    return ['label' => 'In Stock', 'class' => 'badge-instock'];
}

$supplierId = filter_input(INPUT_GET, 'id', FILTER_VALIDATE_INT) ?: 0;
if ($supplierId <= 0) {
    setSupplierDetailNotice('Supplier not found.', 'error');
    redirect(BASE_URL . '/modules/inventory/suppliers.php');
}

$supplier = null;
try {
    $stmt = $pdo->prepare("SELECT * FROM suppliers WHERE supplier_id = ? LIMIT 1");
    $stmt->execute([$supplierId]);
    $supplier = $stmt->fetch();
} catch (PDOException $e) {
    setSupplierDetailNotice('Failed to load supplier: ' . $e->getMessage(), 'error');
    redirect(BASE_URL . '/modules/inventory/suppliers.php');
}

if (!$supplier) {
    setSupplierDetailNotice('Supplier not found.', 'error');
    redirect(BASE_URL . '/modules/inventory/suppliers.php');
}

$action = $_POST['action'] ?? '';

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST' && $action === 'link_ingredient') {
    $ingredientId = (int) ($_POST['ingredient_id'] ?? 0);

    if ($supplier['status'] !== 'active') {
        setSupplierDetailNotice('Inactive suppliers cannot receive new ingredient links. Activate the supplier first.', 'error');
    } elseif ($ingredientId <= 0) {
        setSupplierDetailNotice('Select a valid ingredient.', 'error');
    } else {
        try {
            $stmt = $pdo->prepare("SELECT ingredient_id, name, supplier_id FROM ingredients WHERE ingredient_id = ? LIMIT 1");
            $stmt->execute([$ingredientId]);
            $ingredient = $stmt->fetch();

            if (!$ingredient) {
                setSupplierDetailNotice('Ingredient not found.', 'error');
            } else {
                $pdo->beginTransaction();

                $stmt = $pdo->prepare("INSERT IGNORE INTO supplier_ingredients (supplier_id, ingredient_id) VALUES (?, ?)");
                $stmt->execute([$supplierId, $ingredientId]);
                $inserted = $stmt->rowCount() > 0;

                $primaryAssigned = false;
                if ($ingredient['supplier_id'] === null) {
                    $stmt = $pdo->prepare("UPDATE ingredients SET supplier_id = ? WHERE ingredient_id = ? AND supplier_id IS NULL");
                    $stmt->execute([$supplierId, $ingredientId]);
                    $primaryAssigned = $stmt->rowCount() > 0;
                }

                $pdo->commit();

                if ($inserted || $primaryAssigned) {
                    setSupplierDetailNotice($ingredient['name'] . ' linked to this supplier.');
                } else {
                    setSupplierDetailNotice($ingredient['name'] . ' is already linked to this supplier.');
                }
            }
        } catch (PDOException $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            setSupplierDetailNotice('Failed to link ingredient: ' . $e->getMessage(), 'error');
        }
    }

    redirect(BASE_URL . '/modules/inventory/supplier_details.php?id=' . $supplierId);
}

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST' && $action === 'unlink_ingredient') {
    $ingredientId = (int) ($_POST['ingredient_id'] ?? 0);

    if ($ingredientId <= 0) {
        setSupplierDetailNotice('Invalid ingredient.', 'error');
    } else {
        try {
            $stmt = $pdo->prepare("SELECT ingredient_id, name, supplier_id FROM ingredients WHERE ingredient_id = ? LIMIT 1");
            $stmt->execute([$ingredientId]);
            $ingredient = $stmt->fetch();

            if (!$ingredient) {
                setSupplierDetailNotice('Ingredient not found.', 'error');
            } else {
                $pdo->beginTransaction();

                $stmt = $pdo->prepare("DELETE FROM supplier_ingredients WHERE supplier_id = ? AND ingredient_id = ?");
                $stmt->execute([$supplierId, $ingredientId]);
                $removed = $stmt->rowCount() > 0;

                $primaryCleared = false;
                if ((int) ($ingredient['supplier_id'] ?? 0) === $supplierId) {
                    $stmt = $pdo->prepare("UPDATE ingredients SET supplier_id = NULL WHERE ingredient_id = ?");
                    $stmt->execute([$ingredientId]);
                    $primaryCleared = $stmt->rowCount() > 0;
                }

                $pdo->commit();

                if ($removed || $primaryCleared) {
                    setSupplierDetailNotice($ingredient['name'] . ' removed from this supplier.');
                } else {
                    setSupplierDetailNotice($ingredient['name'] . ' was not linked to this supplier.', 'error');
                }
            }
        } catch (PDOException $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            setSupplierDetailNotice('Failed to remove ingredient: ' . $e->getMessage(), 'error');
        }
    }

    redirect(BASE_URL . '/modules/inventory/supplier_details.php?id=' . $supplierId);
}

$linkedIngredients = [];
$availableIngredients = [];
$stats = [
    'linked' => 0,
    'value' => 0.0,
    'low_stock' => 0,
];

try {
    $stmt = $pdo->prepare("
        SELECT i.*, ps.name AS primary_supplier_name, (i.supplier_id = ?) AS is_primary
        FROM ingredients i
        LEFT JOIN suppliers ps ON ps.supplier_id = i.supplier_id
        WHERE i.supplier_id = ?
           OR EXISTS (
               SELECT 1 FROM supplier_ingredients si
               WHERE si.supplier_id = ? AND si.ingredient_id = i.ingredient_id
           )
        ORDER BY i.name ASC
    ");
    $stmt->execute([$supplierId, $supplierId, $supplierId]);
    $linkedIngredients = $stmt->fetchAll();

    $stmt = $pdo->prepare("
        SELECT i.ingredient_id, i.name, i.category, i.stock_quantity, i.unit, s.name AS current_supplier_name
        FROM ingredients i
        LEFT JOIN suppliers s ON s.supplier_id = i.supplier_id
        WHERE (i.supplier_id IS NULL OR i.supplier_id <> ?)
          AND NOT EXISTS (
              SELECT 1 FROM supplier_ingredients si
              WHERE si.supplier_id = ? AND si.ingredient_id = i.ingredient_id
          )
        ORDER BY i.name ASC
    ");
    $stmt->execute([$supplierId, $supplierId]);
    $availableIngredients = $stmt->fetchAll();
} catch (PDOException $e) {
    setSupplierDetailNotice('Failed to load supplier ingredients: ' . $e->getMessage(), 'error');
}

$stats['linked'] = count($linkedIngredients);
foreach ($linkedIngredients as $ingredient) {
    $stats['value'] += (float) $ingredient['stock_quantity'] * (float) $ingredient['cost_per_unit'];
    if ((float) $ingredient['stock_quantity'] <= (float) $ingredient['min_stock_level']) {
        $stats['low_stock']++;
    }
}

$search = trim($_GET['q'] ?? '');
$hasSearch = $search !== '';
$filteredLinkedIngredients = array_values(array_filter($linkedIngredients, function (array $ingredient) use ($search): bool {
    if ($search === '') {
        return true;
    }

    $haystack = $ingredient['name'] . ' ' . $ingredient['category'];
    return stripos($haystack, $search) !== false;
}));

require_once __DIR__ . '/../../includes/dashboard_header.php';
?>

<div class="page-header">
    <div class="page-header-left">
        <h1><?= htmlspecialchars($supplier['name']) ?></h1>
        <p>Supplier profile and linked ingredient inventory</p>
        <div class="page-header-accent"></div>
    </div>
    <div class="page-header-actions">
        <a href="<?= BASE_URL ?>/modules/inventory/suppliers.php" class="btn-outline" style="width:auto;">Back to Suppliers</a>
    </div>
</div>

<?php if ($notice = pullSupplierDetailNotice()): ?>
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
            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M21 16V8a2 2 0 0 0-1-1.73l-7-4a2 2 0 0 0-2 0l-7 4A2 2 0 0 0 3 8v8a2 2 0 0 0 1 1.73l7 4a2 2 0 0 0 2 0l7-4A2 2 0 0 0 21 16z"/></svg>
        </div>
        <div class="stat-info">
            <span class="stat-label">Linked Ingredients</span>
            <span class="stat-value"><?= $stats['linked'] ?></span>
        </div>
    </div>
    <div class="stat-card stat-orders">
        <div class="stat-icon">
            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><line x1="12" y1="1" x2="12" y2="23"/><path d="M17 5H9.5a3.5 3.5 0 0 0 0 7h5a3.5 3.5 0 0 1 0 7H6"/></svg>
        </div>
        <div class="stat-info">
            <span class="stat-label">Inventory Value</span>
            <span class="stat-value">₱<?= number_format($stats['value'], 2) ?></span>
        </div>
    </div>
    <div class="stat-card stat-pending">
        <div class="stat-icon">
            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M10.29 3.86L1.82 18a2 2 0 0 0 1.71 3h16.94a2 2 0 0 0 1.71-3L13.71 3.86a2 2 0 0 0-3.42 0z"/><line x1="12" y1="9" x2="12" y2="13"/><line x1="12" y1="17" x2="12.01" y2="17"/></svg>
        </div>
        <div class="stat-info">
            <span class="stat-label">Low Stock Items</span>
            <span class="stat-value"><?= $stats['low_stock'] ?></span>
        </div>
    </div>
</div>

<div class="card card-full">
    <div class="card-header">
        <div class="card-header-left">
            <span class="card-header-icon">
                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M20 21v-2a4 4 0 0 0-4-4H8a4 4 0 0 0-4 4v2"/><circle cx="12" cy="7" r="4"/></svg>
            </span>
            <h2>Supplier Profile</h2>
        </div>
        <div class="card-header-right">
            <span class="badge <?= $supplier['status'] === 'active' ? 'badge-instock' : 'badge-inactive' ?>"><?= $supplier['status'] === 'active' ? 'Active' : 'Inactive' ?></span>
        </div>
    </div>
    <div class="card-body">
        <div class="supplier-profile-top">
            <div>
                <h3><?= htmlspecialchars($supplier['name']) ?></h3>
                <span class="supplier-category-badge"><?= htmlspecialchars($supplier['category']) ?></span>
            </div>
            <div class="supplier-dates">
                <span>Created: <?= supplierDetailDate($supplier['created_at'], true) ?></span>
                <span>Updated: <?= supplierDetailDate($supplier['updated_at'], true) ?></span>
            </div>
        </div>

        <div class="supplier-info-grid">
            <div class="supplier-info-item">
                <span class="supplier-info-label">Contact Person</span>
                <span class="supplier-info-value"><?= htmlspecialchars($supplier['contact_person'] ?? '—') ?></span>
            </div>
            <div class="supplier-info-item">
                <span class="supplier-info-label">Phone</span>
                <span class="supplier-info-value"><?= htmlspecialchars($supplier['phone'] ?? '—') ?></span>
            </div>
            <div class="supplier-info-item">
                <span class="supplier-info-label">Email</span>
                <span class="supplier-info-value"><?= htmlspecialchars($supplier['email'] ?? '—') ?></span>
            </div>
            <div class="supplier-info-item">
                <span class="supplier-info-label">Address</span>
                <span class="supplier-info-value"><?= supplierDetailMultiline($supplier['address'] ?? null) ?></span>
            </div>
        </div>

        <div class="supplier-profile-block">
            <span class="supplier-info-label">Products Supplied</span>
            <p><?= supplierDetailMultiline($supplier['products_supplied'] ?? null) ?></p>
        </div>

        <div class="supplier-profile-block">
            <span class="supplier-info-label">Notes</span>
            <p><?= supplierDetailMultiline($supplier['notes'] ?? null) ?></p>
        </div>
    </div>
</div>

<div class="card card-full">
    <div class="card-header">
        <div class="card-header-left">
            <span class="card-header-icon">
                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M21 16V8a2 2 0 0 0-1-1.73l-7-4a2 2 0 0 0-2 0l-7 4A2 2 0 0 0 3 8v8a2 2 0 0 0 1 1.73l7 4a2 2 0 0 0 2 0l7-4A2 2 0 0 0 21 16z"/></svg>
            </span>
            <h2>Supplied Ingredients</h2>
        </div>
        <div class="card-header-right">
            <span class="supplier-result-count">Showing <?= count($filteredLinkedIngredients) ?> of <?= count($linkedIngredients) ?></span>
        </div>
    </div>
    <div class="card-body">
        <?php if ($supplier['status'] !== 'active'): ?>
            <p class="supplier-link-hint">This supplier is inactive. Activate it before linking new ingredients.</p>
        <?php elseif (!empty($availableIngredients)): ?>
            <form method="post" class="supplier-link-form" action="<?= BASE_URL ?>/modules/inventory/supplier_details.php?id=<?= $supplierId ?>">
                <input type="hidden" name="action" value="link_ingredient">
                <select name="ingredient_id" required aria-label="Select ingredient to link">
                    <option value="">Select an ingredient to link...</option>
                    <?php foreach ($availableIngredients as $ingredient): ?>
                        <option value="<?= (int) $ingredient['ingredient_id'] ?>">
                            <?= htmlspecialchars($ingredient['name']) ?> (<?= htmlspecialchars($ingredient['category']) ?>)
                            <?php if (!empty($ingredient['current_supplier_name'])): ?>
                                — current supplier: <?= htmlspecialchars($ingredient['current_supplier_name']) ?>
                            <?php endif; ?>
                        </option>
                    <?php endforeach; ?>
                </select>
                <button type="submit" class="btn-primary">Link Ingredient</button>
            </form>
        <?php else: ?>
            <p class="supplier-link-hint">All ingredients are already linked to this supplier or no ingredients are available.</p>
        <?php endif; ?>

        <?php if (!empty($linkedIngredients)): ?>
            <form method="get" class="supplier-filters" action="<?= BASE_URL ?>/modules/inventory/supplier_details.php" role="search">
                <input type="hidden" name="id" value="<?= $supplierId ?>">
                <div class="supplier-search">
                    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><circle cx="11" cy="11" r="8"/><line x1="21" y1="21" x2="16.65" y2="16.65"/></svg>
                    <input type="search" name="q" value="<?= htmlspecialchars($search) ?>" placeholder="Search linked ingredients..." aria-label="Search linked ingredients">
                </div>
                <div class="supplier-filter-actions">
                    <button type="submit" class="btn-outline supplier-filter-btn">Search</button>
                    <?php if ($hasSearch): ?>
                        <a href="<?= BASE_URL ?>/modules/inventory/supplier_details.php?id=<?= $supplierId ?>" class="btn-outline supplier-filter-btn">Reset</a>
                    <?php endif; ?>
                </div>
            </form>
        <?php endif; ?>

        <?php if (empty($linkedIngredients)): ?>
            <p class="empty-state">No ingredients are linked to this supplier yet. Use the selector above to link one.</p>
        <?php elseif (empty($filteredLinkedIngredients)): ?>
            <p class="empty-state">No linked ingredients match your search. <a href="<?= BASE_URL ?>/modules/inventory/supplier_details.php?id=<?= $supplierId ?>" class="supplier-clear-link">Clear search</a></p>
        <?php else: ?>
            <div class="supplier-table-wrap">
                <table class="table supplier-ingredient-table">
                    <thead>
                        <tr>
                            <th>Ingredient</th>
                            <th>Stock</th>
                            <th>Min Stock</th>
                            <th>Cost / Unit</th>
                            <th>Primary Supplier</th>
                            <th>Expiration</th>
                            <th>Status</th>
                            <th class="table-actions-heading">Actions</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($filteredLinkedIngredients as $ingredient): ?>
                            <?php
                            $status = supplierIngredientStatus((float) $ingredient['stock_quantity'], (float) $ingredient['min_stock_level']);
                            $isPrimary = (int) $ingredient['is_primary'] === 1;
                            ?>
                            <tr>
                                <td>
                                    <div class="supplier-name">
                                        <?= htmlspecialchars($ingredient['name']) ?>
                                        <?php if ($isPrimary): ?>
                                            <span class="supplier-primary-badge">Primary</span>
                                        <?php endif; ?>
                                    </div>
                                    <div class="supplier-meta"><?= htmlspecialchars($ingredient['category']) ?></div>
                                </td>
                                <td>
                                    <span class="supplier-stock"><?= number_format((float) $ingredient['stock_quantity'], 2) ?></span>
                                    <span class="supplier-meta"><?= htmlspecialchars($ingredient['unit']) ?></span>
                                </td>
                                <td><?= number_format((float) $ingredient['min_stock_level'], 2) ?></td>
                                <td>₱<?= number_format((float) $ingredient['cost_per_unit'], 2) ?></td>
                                <td><?= htmlspecialchars($ingredient['primary_supplier_name'] ?? 'Unassigned') ?></td>
                                <td><?= supplierDetailDate($ingredient['expiration_date'] ?? null) ?></td>
                                <td><span class="badge <?= $status['class'] ?>"><?= $status['label'] ?></span></td>
                                <td>
                                    <div class="row-actions">
                                        <form method="post" class="inline-delete-form" action="<?= BASE_URL ?>/modules/inventory/supplier_details.php?id=<?= $supplierId ?>" onsubmit="return confirm('Remove this ingredient from the supplier? If it is the primary supplier, the ingredient will become unassigned.');">
                                            <input type="hidden" name="action" value="unlink_ingredient">
                                            <input type="hidden" name="ingredient_id" value="<?= (int) $ingredient['ingredient_id'] ?>">
                                            <button type="submit" class="btn-icon btn-icon-danger" title="Remove ingredient from supplier" aria-label="Remove <?= htmlspecialchars($ingredient['name']) ?> from supplier">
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

<?php require_once __DIR__ . '/../../includes/dashboard_footer.php'; ?>
