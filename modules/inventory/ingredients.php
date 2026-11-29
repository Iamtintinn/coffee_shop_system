<?php
require_once __DIR__ . '/../../config/session.php';
require_once __DIR__ . '/../../config/constants.php';
require_once __DIR__ . '/../../config/database.php';
require_once __DIR__ . '/../../includes/functions.php';
require_once __DIR__ . '/../../includes/auth.php';
requireLogin();

$ingredientCategories = [
    'Coffee Beans',
    'Dairy',
    'Syrups',
    'Sweeteners',
    'Powders',
    'Tea',
    'Fruits',
    'Bakery',
    'Packaging',
    'Other',
];

$ingredientUnits = ['g', 'kg', 'ml', 'L', 'pcs', 'bottle', 'pack', 'grams', 'pieces', 'bottles', 'packs', 'oz', 'tbsp', 'tsp'];
$expiryWarningDays = 7;

function ingredientStockStatus(float $stockQuantity, float $minStockLevel): array
{
    if ($stockQuantity <= 0) {
        return ['label' => 'Out of Stock', 'class' => 'badge-outstock'];
    }

    if ($stockQuantity <= $minStockLevel) {
        return ['label' => 'Low Stock', 'class' => 'badge-lowstock'];
    }

    return ['label' => 'In Stock', 'class' => 'badge-instock'];
}

function ingredientDate(?string $date, bool $includeTime = false): string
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

function ingredientExpirationStatus(?string $expirationDate, int $warningDays): array
{
    if (empty($expirationDate)) {
        return [
            'key' => 'none',
            'label' => 'No expiration',
            'class' => 'expiry-none',
            'days' => null,
            'detail' => 'No expiration date',
        ];
    }

    $expiry = DateTimeImmutable::createFromFormat('!Y-m-d', $expirationDate);
    if (!$expiry || $expiry->format('Y-m-d') !== $expirationDate) {
        return [
            'key' => 'none',
            'label' => 'No expiration',
            'class' => 'expiry-none',
            'days' => null,
            'detail' => 'No valid expiration date',
        ];
    }

    $days = (int) (new DateTimeImmutable('today'))->diff($expiry)->format('%r%a');

    if ($days < 0) {
        $daysAgo = abs($days);
        return [
            'key' => 'expired',
            'label' => 'Expired',
            'class' => 'expiry-expired',
            'days' => $days,
            'detail' => 'Expired ' . $daysAgo . ' day' . ($daysAgo === 1 ? '' : 's') . ' ago',
        ];
    }

    if ($days === 0) {
        return [
            'key' => 'expiring',
            'label' => 'Expires today',
            'class' => 'expiry-soon',
            'days' => 0,
            'detail' => 'Expires today',
        ];
    }

    if ($days <= $warningDays) {
        return [
            'key' => 'expiring',
            'label' => 'Expires in ' . $days . ' day' . ($days === 1 ? '' : 's'),
            'class' => 'expiry-soon',
            'days' => $days,
            'detail' => 'Expires in ' . $days . ' day' . ($days === 1 ? '' : 's'),
        ];
    }

    return [
        'key' => 'valid',
        'label' => 'Valid',
        'class' => 'expiry-valid',
        'days' => $days,
        'detail' => 'Expires in ' . $days . ' day' . ($days === 1 ? '' : 's'),
    ];
}

function setIngredientNotice(string $message, string $type = 'success'): void
{
    $_SESSION['ingredient_notice'] = ['message' => $message, 'type' => $type];
}

function pullIngredientNotice(): ?array
{
    if (!isset($_SESSION['ingredient_notice'])) {
        return null;
    }

    $notice = $_SESSION['ingredient_notice'];
    unset($_SESSION['ingredient_notice']);

    if (!is_array($notice) || !isset($notice['message'])) {
        return ['message' => (string) $notice, 'type' => 'success'];
    }

    return $notice;
}

$addForm = [
    'name' => '',
    'category' => 'Other',
    'stock_quantity' => '',
    'unit' => '',
    'min_stock_level' => '',
    'cost_per_unit' => '',
    'supplier_id' => '',
    'expiration_date' => '',
];
$addErrors = [];
$openAddModal = false;

$editForm = [];
$editErrors = [];
$openEditModal = false;

$requestMethod = $_SERVER['REQUEST_METHOD'];
$action = $_POST['action'] ?? '';

if ($requestMethod === 'POST' && $action === 'delete_ingredient') {
    $ingredientId = (int) ($_POST['ingredient_id'] ?? 0);

    if ($ingredientId <= 0) {
        setIngredientNotice('Invalid ingredient.', 'error');
    } else {
        try {
            $stmt = $pdo->prepare("
                SELECT i.name,
                       (SELECT COUNT(*) FROM product_ingredients pi WHERE pi.ingredient_id = i.ingredient_id) AS recipe_count,
                       (SELECT COUNT(*) FROM stock_movements sm WHERE sm.ingredient_id = i.ingredient_id) AS movement_count
                FROM ingredients i
                WHERE i.ingredient_id = ?
                LIMIT 1
            ");
            $stmt->execute([$ingredientId]);
            $ingredient = $stmt->fetch();

            if (!$ingredient) {
                setIngredientNotice('Ingredient not found.', 'error');
            } elseif ((int) $ingredient['recipe_count'] > 0 || (int) $ingredient['movement_count'] > 0) {
                $references = [];
                if ((int) $ingredient['recipe_count'] > 0) {
                    $references[] = $ingredient['recipe_count'] . ' product recipe' . ((int) $ingredient['recipe_count'] === 1 ? '' : 's');
                }
                if ((int) $ingredient['movement_count'] > 0) {
                    $references[] = $ingredient['movement_count'] . ' inventory movement' . ((int) $ingredient['movement_count'] === 1 ? '' : 's');
                }
                setIngredientNotice('This ingredient cannot be deleted because it is referenced by ' . implode(' and ', $references) . '.', 'error');
            } else {
                $stmt = $pdo->prepare("DELETE FROM ingredients WHERE ingredient_id = ?");
                $stmt->execute([$ingredientId]);
                setIngredientNotice('Ingredient deleted successfully.');
            }
        } catch (PDOException $e) {
            setIngredientNotice('Failed to delete ingredient: ' . $e->getMessage(), 'error');
        }
    }

    redirect(BASE_URL . '/modules/inventory/ingredients.php');
}

if ($requestMethod === 'POST' && in_array($action, ['add_ingredient', 'update_ingredient'], true)) {
    $isEdit = $action === 'update_ingredient';
    $ingredientId = $isEdit ? (int) ($_POST['ingredient_id'] ?? 0) : 0;

    $form = [
        'ingredient_id' => $ingredientId,
        'name' => trim($_POST['name'] ?? ''),
        'category' => $_POST['category'] ?? 'Other',
        'stock_quantity' => trim($_POST['stock_quantity'] ?? ''),
        'unit' => trim($_POST['unit'] ?? ''),
        'min_stock_level' => trim($_POST['min_stock_level'] ?? ''),
        'cost_per_unit' => trim($_POST['cost_per_unit'] ?? ''),
        'supplier_id' => trim($_POST['supplier_id'] ?? ''),
        'expiration_date' => trim($_POST['expiration_date'] ?? ''),
    ];
    $errors = [];

    if ($isEdit && $ingredientId <= 0) {
        $errors[] = 'Invalid ingredient.';
    }

    if ($form['name'] === '') {
        $errors[] = 'Ingredient name is required.';
    } elseif (strlen($form['name']) > 100) {
        $errors[] = 'Ingredient name must not exceed 100 characters.';
    }

    if (!in_array($form['category'], $ingredientCategories, true)) {
        $errors[] = 'Invalid ingredient category.';
    }

    if (!is_numeric($form['stock_quantity']) || (float) $form['stock_quantity'] < 0) {
        $errors[] = 'Current stock quantity must be a valid non-negative number.';
    }

    if ($form['unit'] === '') {
        $errors[] = 'Unit of measurement is required.';
    } elseif (strlen($form['unit']) > 20) {
        $errors[] = 'Unit of measurement must not exceed 20 characters.';
    }

    if (!is_numeric($form['min_stock_level']) || (float) $form['min_stock_level'] < 0) {
        $errors[] = 'Minimum stock level must be a valid non-negative number.';
    }

    if (!is_numeric($form['cost_per_unit']) || (float) $form['cost_per_unit'] < 0) {
        $errors[] = 'Cost per unit must be a valid non-negative number.';
    }

    if ($form['supplier_id'] !== '') {
        if (!ctype_digit($form['supplier_id'])) {
            $errors[] = 'Invalid supplier selected.';
        } else {
            $stmt = $pdo->prepare("SELECT supplier_id FROM suppliers WHERE supplier_id = ? LIMIT 1");
            $stmt->execute([(int) $form['supplier_id']]);
            if (!$stmt->fetch()) {
                $errors[] = 'The selected supplier does not exist.';
            }
        }
    }

    if ($form['expiration_date'] !== '') {
        $parsedDate = DateTime::createFromFormat('Y-m-d', $form['expiration_date']);
        if (!$parsedDate || $parsedDate->format('Y-m-d') !== $form['expiration_date']) {
            $errors[] = 'Expiration date must be a valid date.';
        }
    }

    if ($form['name'] !== '') {
        $stmt = $pdo->prepare("SELECT ingredient_id FROM ingredients WHERE name = ? AND ingredient_id <> ? LIMIT 1");
        $stmt->execute([$form['name'], $ingredientId]);
        if ($stmt->fetch()) {
            $errors[] = 'An ingredient with this name already exists.';
        }
    }

    if (empty($errors)) {
        try {
            $supplierId = $form['supplier_id'] !== '' ? (int) $form['supplier_id'] : null;
            $expirationDate = $form['expiration_date'] !== '' ? $form['expiration_date'] : null;

            if ($isEdit) {
                $stmt = $pdo->prepare("
                    UPDATE ingredients
                    SET name = ?, category = ?, stock_quantity = ?, unit = ?, min_stock_level = ?,
                        cost_per_unit = ?, supplier_id = ?, expiration_date = ?
                    WHERE ingredient_id = ?
                ");
                $stmt->execute([
                    $form['name'],
                    $form['category'],
                    (float) $form['stock_quantity'],
                    $form['unit'],
                    (float) $form['min_stock_level'],
                    (float) $form['cost_per_unit'],
                    $supplierId,
                    $expirationDate,
                    $ingredientId,
                ]);
                setIngredientNotice('Ingredient updated successfully.');
            } else {
                $stmt = $pdo->prepare("
                    INSERT INTO ingredients (name, category, stock_quantity, unit, min_stock_level, cost_per_unit, supplier_id, expiration_date)
                    VALUES (?, ?, ?, ?, ?, ?, ?, ?)
                ");
                $stmt->execute([
                    $form['name'],
                    $form['category'],
                    (float) $form['stock_quantity'],
                    $form['unit'],
                    (float) $form['min_stock_level'],
                    (float) $form['cost_per_unit'],
                    $supplierId,
                    $expirationDate,
                ]);
                setIngredientNotice('Ingredient added successfully.');
            }

            redirect(BASE_URL . '/modules/inventory/ingredients.php');
        } catch (PDOException $e) {
            $errors[] = 'Failed to save ingredient: ' . $e->getMessage();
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

$search = trim($_GET['q'] ?? '');
$categoryFilter = trim($_GET['category'] ?? '');
$statusFilter = trim($_GET['status'] ?? '');
$expirationFilter = trim($_GET['expiration'] ?? '');
$statusOptions = ['In Stock', 'Low Stock', 'Out of Stock'];
$expirationOptions = ['Expired', 'Expiring Soon', 'Expired or Expiring Soon', 'No Expiration'];
$expirationFilterKeys = [
    'Expired' => 'expired',
    'Expiring Soon' => 'expiring',
    'Expired or Expiring Soon' => 'attention',
    'No Expiration' => 'none',
];

if (!in_array($categoryFilter, $ingredientCategories, true)) {
    $categoryFilter = '';
}

if (!in_array($statusFilter, $statusOptions, true)) {
    $statusFilter = '';
}

if (!array_key_exists($expirationFilter, $expirationFilterKeys)) {
    $expirationFilter = '';
}

$hasFilters = $search !== '' || $categoryFilter !== '' || $statusFilter !== '' || $expirationFilter !== '';

$suppliers = [];
try {
    $suppliers = $pdo->query("
        SELECT supplier_id, name, status
        FROM suppliers
        ORDER BY status ASC, name ASC
    ")->fetchAll();
} catch (PDOException $e) {
    setIngredientNotice('Failed to load suppliers: ' . $e->getMessage(), 'error');
}

$ingredients = [];
try {
    $ingredients = $pdo->query("
        SELECT i.*, s.name AS supplier_name,
               (SELECT COUNT(*) FROM product_ingredients pi WHERE pi.ingredient_id = i.ingredient_id) AS recipe_count,
               (SELECT COUNT(*) FROM stock_movements sm WHERE sm.ingredient_id = i.ingredient_id) AS movement_count
        FROM ingredients i
        LEFT JOIN suppliers s ON s.supplier_id = i.supplier_id
        ORDER BY i.name ASC
    ")->fetchAll();
} catch (PDOException $e) {
    setIngredientNotice('Failed to load ingredients: ' . $e->getMessage(), 'error');
}

$stats = [
    'total' => count($ingredients),
    'in_stock' => 0,
    'low_stock' => 0,
    'out_of_stock' => 0,
];
$expirationStats = [
    'expired' => 0,
    'expiring' => 0,
    'valid' => 0,
    'none' => 0,
];

foreach ($ingredients as $index => $ingredient) {
    $status = ingredientStockStatus((float) $ingredient['stock_quantity'], (float) $ingredient['min_stock_level']);

    if ($status['label'] === 'In Stock') {
        $stats['in_stock']++;
    } elseif ($status['label'] === 'Low Stock') {
        $stats['low_stock']++;
    } else {
        $stats['out_of_stock']++;
    }

    $expirationStatus = ingredientExpirationStatus($ingredient['expiration_date'], $expiryWarningDays);
    $ingredients[$index]['expiration_status'] = $expirationStatus;
    $expirationStats[$expirationStatus['key']]++;
}

$filteredIngredients = array_values(array_filter($ingredients, function (array $ingredient) use ($search, $categoryFilter, $statusFilter, $expirationFilter, $expirationFilterKeys): bool {
    if ($search !== '' && stripos($ingredient['name'], $search) === false) {
        return false;
    }

    if ($categoryFilter !== '' && $ingredient['category'] !== $categoryFilter) {
        return false;
    }

    if ($statusFilter !== '') {
        $status = ingredientStockStatus((float) $ingredient['stock_quantity'], (float) $ingredient['min_stock_level']);
        if ($status['label'] !== $statusFilter) {
            return false;
        }
    }

    if ($expirationFilter !== '') {
        $expirationKey = $expirationFilterKeys[$expirationFilter];
        if ($expirationKey === 'attention') {
            if (!in_array($ingredient['expiration_status']['key'], ['expired', 'expiring'], true)) {
                return false;
            }
        } elseif ($ingredient['expiration_status']['key'] !== $expirationKey) {
            return false;
        }
    }

    return true;
}));

require_once __DIR__ . '/../../includes/dashboard_header.php';
?>

<div class="page-header">
    <div class="page-header-left">
        <h1>Ingredients</h1>
        <p>Manage ingredient inventory, stock levels, expiration, and suppliers</p>
        <div class="page-header-accent"></div>
    </div>
    <div class="page-header-actions">
        <button type="button" class="btn-primary" style="width:auto;" data-open-modal="addIngredientModal">
            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" style="width:16px;height:16px;"><line x1="12" y1="5" x2="12" y2="19"/><line x1="5" y1="12" x2="19" y2="12"/></svg>
            Add Ingredient
        </button>
    </div>
</div>

<?php if ($notice = pullIngredientNotice()): ?>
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

<?php if ($expirationStats['expired'] > 0 || $expirationStats['expiring'] > 0): ?>
    <div class="ingredient-expiry-alert <?= $expirationStats['expired'] > 0 ? 'is-danger' : 'is-warning' ?>">
        <div class="ingredient-expiry-alert-icon">
            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M10.29 3.86L1.82 18a2 2 0 0 0 1.71 3h16.94a2 2 0 0 0 1.71-3L13.71 3.86a2 2 0 0 0-3.42 0z"/><line x1="12" y1="9" x2="12" y2="13"/><line x1="12" y1="17" x2="12.01" y2="17"/></svg>
        </div>
        <div class="ingredient-expiry-alert-content">
            <strong>Expiration warning</strong>
            <span>
                <?php if ($expirationStats['expired'] > 0): ?>
                    <?= $expirationStats['expired'] ?> ingredient<?= $expirationStats['expired'] === 1 ? '' : 's' ?> expired.
                <?php endif; ?>
                <?php if ($expirationStats['expiring'] > 0): ?>
                    <?= $expirationStats['expiring'] ?> ingredient<?= $expirationStats['expiring'] === 1 ? '' : 's' ?> expiring within <?= $expiryWarningDays ?> days.
                <?php endif; ?>
            </span>
        </div>
        <div class="ingredient-expiry-alert-actions">
            <?php if ($expirationStats['expired'] > 0): ?>
                <a href="<?= BASE_URL ?>/modules/inventory/ingredients.php?expiration=<?= urlencode('Expired') ?>">View expired</a>
            <?php endif; ?>
            <?php if ($expirationStats['expiring'] > 0): ?>
                <a href="<?= BASE_URL ?>/modules/inventory/ingredients.php?expiration=<?= urlencode('Expiring Soon') ?>">View expiring</a>
            <?php endif; ?>
        </div>
    </div>
<?php endif; ?>

<div class="stats-grid">
    <div class="stat-card stat-sales">
        <div class="stat-icon">
            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M21 16V8a2 2 0 0 0-1-1.73l-7-4a2 2 0 0 0-2 0l-7 4A2 2 0 0 0 3 8v8a2 2 0 0 0 1 1.73l7 4a2 2 0 0 0 2 0l7-4A2 2 0 0 0 21 16z"/></svg>
        </div>
        <div class="stat-info">
            <span class="stat-label">Total Ingredients</span>
            <span class="stat-value"><?= $stats['total'] ?></span>
        </div>
    </div>
    <div class="stat-card stat-orders">
        <div class="stat-icon">
            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><polyline points="20 6 9 17 4 12"/></svg>
        </div>
        <div class="stat-info">
            <span class="stat-label">In Stock</span>
            <span class="stat-value"><?= $stats['in_stock'] ?></span>
        </div>
    </div>
    <div class="stat-card stat-pending">
        <div class="stat-icon">
            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M10.29 3.86L1.82 18a2 2 0 0 0 1.71 3h16.94a2 2 0 0 0 1.71-3L13.71 3.86a2 2 0 0 0-3.42 0z"/><line x1="12" y1="9" x2="12" y2="13"/><line x1="12" y1="17" x2="12.01" y2="17"/></svg>
        </div>
        <div class="stat-info">
            <span class="stat-label">Low Stock</span>
            <span class="stat-value"><?= $stats['low_stock'] ?></span>
        </div>
    </div>
    <div class="stat-card stat-stock">
        <div class="stat-icon">
            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><circle cx="12" cy="12" r="10"/><line x1="15" y1="9" x2="9" y2="15"/><line x1="9" y1="9" x2="15" y2="15"/></svg>
        </div>
        <div class="stat-info">
            <span class="stat-label">Out of Stock</span>
            <span class="stat-value"><?= $stats['out_of_stock'] ?></span>
        </div>
    </div>
</div>

<div class="card card-full">
    <div class="card-header">
        <div class="card-header-left">
            <span class="card-header-icon">
                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M21 16V8a2 2 0 0 0-1-1.73l-7-4a2 2 0 0 0-2 0l-7 4A2 2 0 0 0 3 8v8a2 2 0 0 0 1 1.73l7 4a2 2 0 0 0 2 0l7-4A2 2 0 0 0 21 16z"/></svg>
            </span>
            <h2>Ingredient Inventory</h2>
        </div>
        <div class="card-header-right">
            <span class="ingredient-result-count">Showing <?= count($filteredIngredients) ?> of <?= count($ingredients) ?></span>
        </div>
    </div>
    <div class="card-body">
        <form method="get" class="ingredient-filters" action="<?= BASE_URL ?>/modules/inventory/ingredients.php" role="search">
            <div class="ingredient-search">
                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><circle cx="11" cy="11" r="8"/><line x1="21" y1="21" x2="16.65" y2="16.65"/></svg>
                <input type="search" name="q" value="<?= htmlspecialchars($search) ?>" placeholder="Search by ingredient name..." aria-label="Search by ingredient name">
            </div>
            <select name="category" class="ingredient-filter-select" aria-label="Filter by category">
                <option value="">All Categories</option>
                <?php foreach ($ingredientCategories as $category): ?>
                    <option value="<?= htmlspecialchars($category) ?>" <?= $categoryFilter === $category ? 'selected' : '' ?>><?= htmlspecialchars($category) ?></option>
                <?php endforeach; ?>
            </select>
            <select name="status" class="ingredient-filter-select" aria-label="Filter by stock status">
                <option value="">All Statuses</option>
                <?php foreach ($statusOptions as $statusOption): ?>
                    <option value="<?= htmlspecialchars($statusOption) ?>" <?= $statusFilter === $statusOption ? 'selected' : '' ?>><?= htmlspecialchars($statusOption) ?></option>
                <?php endforeach; ?>
            </select>
            <select name="expiration" class="ingredient-filter-select" aria-label="Filter by expiration status">
                <option value="">All Expiration</option>
                <?php foreach ($expirationOptions as $expirationOption): ?>
                    <option value="<?= htmlspecialchars($expirationOption) ?>" <?= $expirationFilter === $expirationOption ? 'selected' : '' ?>><?= htmlspecialchars($expirationOption) ?></option>
                <?php endforeach; ?>
            </select>
            <div class="ingredient-filter-actions">
                <button type="submit" class="btn-outline ingredient-filter-btn">Filter</button>
                <?php if ($hasFilters): ?>
                    <a href="<?= BASE_URL ?>/modules/inventory/ingredients.php" class="btn-outline ingredient-filter-btn">Reset</a>
                <?php endif; ?>
            </div>
        </form>

        <?php if (empty($ingredients)): ?>
            <p class="empty-state">No ingredients available yet. Add your first ingredient to get started.</p>
        <?php elseif (empty($filteredIngredients)): ?>
            <p class="empty-state">No ingredients match your search or filters. <a href="<?= BASE_URL ?>/modules/inventory/ingredients.php" class="ingredient-clear-link">Clear filters</a></p>
        <?php else: ?>
            <div class="ingredient-table-wrap">
                <table class="table ingredient-table">
                    <thead>
                        <tr>
                            <th>ID</th>
                            <th>Ingredient</th>
                            <th>Stock</th>
                            <th>Min Stock</th>
                            <th>Cost / Unit</th>
                            <th>Supplier</th>
                            <th>Expiration Status</th>
                            <th>Stock Status</th>
                            <th>Dates</th>
                            <th class="table-actions-heading">Actions</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($filteredIngredients as $ingredient): ?>
                            <?php
                            $status = ingredientStockStatus((float) $ingredient['stock_quantity'], (float) $ingredient['min_stock_level']);
                            $expirationStatus = $ingredient['expiration_status'];
                            $isExpired = $expirationStatus['key'] === 'expired';
                            $isExpiring = $expirationStatus['key'] === 'expiring';
                            $recipeCount = (int) $ingredient['recipe_count'];
                            $movementCount = (int) $ingredient['movement_count'];
                            $deleteBlocked = $recipeCount > 0 || $movementCount > 0;
                            $deleteBlockedTitle = 'Delete ingredient';

                            if ($deleteBlocked) {
                                $references = [];
                                if ($recipeCount > 0) {
                                    $references[] = $recipeCount . ' product recipe' . ($recipeCount === 1 ? '' : 's');
                                }
                                if ($movementCount > 0) {
                                    $references[] = $movementCount . ' inventory movement' . ($movementCount === 1 ? '' : 's');
                                }
                                $deleteBlockedTitle = 'Cannot delete: referenced by ' . implode(' and ', $references) . '.';
                            }
                            ?>
                            <tr>
                                <td><?= (int) $ingredient['ingredient_id'] ?></td>
                                <td>
                                    <div class="ingredient-name"><?= htmlspecialchars($ingredient['name']) ?></div>
                                    <div class="ingredient-meta"><?= htmlspecialchars($ingredient['category']) ?></div>
                                </td>
                                <td>
                                    <span class="ingredient-stock"><?= number_format((float) $ingredient['stock_quantity'], 2) ?></span>
                                    <span class="ingredient-meta"><?= htmlspecialchars($ingredient['unit']) ?></span>
                                </td>
                                <td><?= number_format((float) $ingredient['min_stock_level'], 2) ?></td>
                                <td>₱<?= number_format((float) $ingredient['cost_per_unit'], 2) ?></td>
                                <td><?= htmlspecialchars($ingredient['supplier_name'] ?? 'Unassigned') ?></td>
                                <td>
                                    <div class="ingredient-expiration">
                                        <span class="ingredient-expiration-date<?= $isExpired ? ' is-expired' : ($isExpiring ? ' is-expiring' : '') ?>" title="<?= htmlspecialchars($expirationStatus['detail']) ?>"><?= ingredientDate($ingredient['expiration_date']) ?></span>
                                        <span class="expiry-badge <?= $expirationStatus['class'] ?>" title="<?= htmlspecialchars($expirationStatus['detail']) ?>"><?= htmlspecialchars($expirationStatus['label']) ?></span>
                                    </div>
                                </td>
                                <td><span class="badge <?= $status['class'] ?>"><?= $status['label'] ?></span></td>
                                <td>
                                    <div class="ingredient-dates">
                                        <span>Created: <?= ingredientDate($ingredient['created_at'], true) ?></span>
                                        <span>Updated: <?= ingredientDate($ingredient['updated_at'], true) ?></span>
                                    </div>
                                </td>
                                <td>
                                    <div class="row-actions">
                                        <button
                                            type="button"
                                            class="edit-row-btn"
                                            title="Edit ingredient"
                                            aria-label="Edit <?= htmlspecialchars($ingredient['name']) ?>"
                                            data-edit-ingredient
                                            data-id="<?= (int) $ingredient['ingredient_id'] ?>"
                                            data-name="<?= htmlspecialchars($ingredient['name'], ENT_QUOTES) ?>"
                                            data-category="<?= htmlspecialchars($ingredient['category'], ENT_QUOTES) ?>"
                                            data-stock="<?= htmlspecialchars((string) $ingredient['stock_quantity'], ENT_QUOTES) ?>"
                                            data-unit="<?= htmlspecialchars($ingredient['unit'], ENT_QUOTES) ?>"
                                            data-min-stock="<?= htmlspecialchars((string) $ingredient['min_stock_level'], ENT_QUOTES) ?>"
                                            data-cost="<?= htmlspecialchars((string) $ingredient['cost_per_unit'], ENT_QUOTES) ?>"
                                            data-supplier="<?= htmlspecialchars((string) ($ingredient['supplier_id'] ?? ''), ENT_QUOTES) ?>"
                                            data-expiration="<?= htmlspecialchars((string) ($ingredient['expiration_date'] ?? ''), ENT_QUOTES) ?>"
                                        >
                                            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" style="width:15px;height:15px;"><path d="M12 20h9"/><path d="M16.5 3.5a2.121 2.121 0 0 1 3 3L7 19l-4 1 1-4 12.5-12.5z"/></svg>
                                        </button>
                                        <form method="post" class="inline-delete-form" action="<?= BASE_URL ?>/modules/inventory/ingredients.php" onsubmit="return confirm('Delete this ingredient? This action cannot be undone.');">
                                            <input type="hidden" name="action" value="delete_ingredient">
                                            <input type="hidden" name="ingredient_id" value="<?= (int) $ingredient['ingredient_id'] ?>">
                                            <button type="submit" class="btn-icon btn-icon-danger" title="<?= htmlspecialchars($deleteBlockedTitle) ?>" aria-label="Delete <?= htmlspecialchars($ingredient['name']) ?>" <?= $deleteBlocked ? 'disabled' : '' ?>>
                                                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><polyline points="3 6 5 6 21 6"/><path d="M19 6l-1 14a2 2 0 0 1-2 2H8a2 2 0 0 1-2-2L5 6"/><path d="M10 11v6M14 11v6"/><path d="M9 6V4a1 1 0 0 1 1-1h4a1 1 0 0 1 1 1v2"/></svg>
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

<datalist id="ingredientUnitOptions">
    <?php foreach ($ingredientUnits as $unit): ?>
        <option value="<?= htmlspecialchars($unit) ?>"></option>
    <?php endforeach; ?>
</datalist>

<div class="modal-overlay<?= $openAddModal ? ' open' : '' ?>" id="addIngredientModal">
    <div class="modal" role="dialog" aria-modal="true" aria-labelledby="addIngredientTitle">
        <div class="modal-header">
            <h2 id="addIngredientTitle">Add Ingredient</h2>
            <button type="button" class="modal-close" data-close-modal aria-label="Close">&times;</button>
        </div>
        <form method="post" class="modal-form" action="<?= BASE_URL ?>/modules/inventory/ingredients.php">
            <input type="hidden" name="action" value="add_ingredient">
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
                        <label for="addIngredientName">Ingredient Name</label>
                        <input type="text" id="addIngredientName" name="name" maxlength="100" value="<?= htmlspecialchars($addForm['name']) ?>" required>
                    </div>
                    <div class="form-group">
                        <label for="addIngredientCategory">Category</label>
                        <select id="addIngredientCategory" name="category" required>
                            <?php foreach ($ingredientCategories as $category): ?>
                                <option value="<?= htmlspecialchars($category) ?>" <?= $addForm['category'] === $category ? 'selected' : '' ?>><?= htmlspecialchars($category) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="form-group">
                        <label for="addIngredientStock">Current Stock Quantity</label>
                        <input type="number" id="addIngredientStock" name="stock_quantity" min="0" step="0.01" value="<?= htmlspecialchars($addForm['stock_quantity']) ?>" required>
                    </div>
                    <div class="form-group">
                        <label for="addIngredientUnit">Unit of Measurement</label>
                        <input type="text" id="addIngredientUnit" name="unit" list="ingredientUnitOptions" maxlength="20" value="<?= htmlspecialchars($addForm['unit']) ?>" placeholder="g, kg, ml, L, pcs..." required>
                    </div>
                    <div class="form-group">
                        <label for="addIngredientMinStock">Minimum Stock Level</label>
                        <input type="number" id="addIngredientMinStock" name="min_stock_level" min="0" step="0.01" value="<?= htmlspecialchars($addForm['min_stock_level']) ?>" required>
                    </div>
                    <div class="form-group">
                        <label for="addIngredientCost">Cost per Unit (₱)</label>
                        <input type="number" id="addIngredientCost" name="cost_per_unit" min="0" step="0.01" value="<?= htmlspecialchars($addForm['cost_per_unit']) ?>" required>
                    </div>
                    <div class="form-group">
                        <label for="addIngredientSupplier">Supplier</label>
                        <select id="addIngredientSupplier" name="supplier_id">
                            <option value="">No supplier assigned</option>
                            <?php foreach ($suppliers as $supplier): ?>
                                <option value="<?= (int) $supplier['supplier_id'] ?>" <?= (string) $addForm['supplier_id'] === (string) $supplier['supplier_id'] ? 'selected' : '' ?>>
                                    <?= htmlspecialchars($supplier['name']) ?><?= $supplier['status'] === 'inactive' ? ' (Inactive)' : '' ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="form-group">
                        <label for="addIngredientExpiration">Expiration Date</label>
                        <input type="date" id="addIngredientExpiration" name="expiration_date" value="<?= htmlspecialchars($addForm['expiration_date']) ?>">
                        <span class="field-hint">Optional</span>
                    </div>
                </div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn-outline" data-close-modal>Cancel</button>
                <button type="submit" class="btn-primary">Add Ingredient</button>
            </div>
        </form>
    </div>
</div>

<div class="modal-overlay<?= $openEditModal ? ' open' : '' ?>" id="editIngredientModal">
    <div class="modal" role="dialog" aria-modal="true" aria-labelledby="editIngredientTitle">
        <div class="modal-header">
            <h2 id="editIngredientTitle">Edit Ingredient</h2>
            <button type="button" class="modal-close" data-close-modal aria-label="Close">&times;</button>
        </div>
        <form method="post" class="modal-form" action="<?= BASE_URL ?>/modules/inventory/ingredients.php">
            <input type="hidden" name="action" value="update_ingredient">
            <input type="hidden" name="ingredient_id" value="<?= (int) ($editForm['ingredient_id'] ?? 0) ?>">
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
                        <label for="editIngredientName">Ingredient Name</label>
                        <input type="text" id="editIngredientName" name="name" maxlength="100" value="<?= htmlspecialchars($editForm['name'] ?? '') ?>" required>
                    </div>
                    <div class="form-group">
                        <label for="editIngredientCategory">Category</label>
                        <select id="editIngredientCategory" name="category" required>
                            <?php foreach ($ingredientCategories as $category): ?>
                                <option value="<?= htmlspecialchars($category) ?>" <?= ($editForm['category'] ?? '') === $category ? 'selected' : '' ?>><?= htmlspecialchars($category) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="form-group">
                        <label for="editIngredientStock">Current Stock Quantity</label>
                        <input type="number" id="editIngredientStock" name="stock_quantity" min="0" step="0.01" value="<?= htmlspecialchars($editForm['stock_quantity'] ?? '') ?>" required>
                    </div>
                    <div class="form-group">
                        <label for="editIngredientUnit">Unit of Measurement</label>
                        <input type="text" id="editIngredientUnit" name="unit" list="ingredientUnitOptions" maxlength="20" value="<?= htmlspecialchars($editForm['unit'] ?? '') ?>" placeholder="g, kg, ml, L, pcs..." required>
                    </div>
                    <div class="form-group">
                        <label for="editIngredientMinStock">Minimum Stock Level</label>
                        <input type="number" id="editIngredientMinStock" name="min_stock_level" min="0" step="0.01" value="<?= htmlspecialchars($editForm['min_stock_level'] ?? '') ?>" required>
                    </div>
                    <div class="form-group">
                        <label for="editIngredientCost">Cost per Unit (₱)</label>
                        <input type="number" id="editIngredientCost" name="cost_per_unit" min="0" step="0.01" value="<?= htmlspecialchars($editForm['cost_per_unit'] ?? '') ?>" required>
                    </div>
                    <div class="form-group">
                        <label for="editIngredientSupplier">Supplier</label>
                        <select id="editIngredientSupplier" name="supplier_id">
                            <option value="">No supplier assigned</option>
                            <?php foreach ($suppliers as $supplier): ?>
                                <option value="<?= (int) $supplier['supplier_id'] ?>" <?= (string) ($editForm['supplier_id'] ?? '') === (string) $supplier['supplier_id'] ? 'selected' : '' ?>>
                                    <?= htmlspecialchars($supplier['name']) ?><?= $supplier['status'] === 'inactive' ? ' (Inactive)' : '' ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="form-group">
                        <label for="editIngredientExpiration">Expiration Date</label>
                        <input type="date" id="editIngredientExpiration" name="expiration_date" value="<?= htmlspecialchars($editForm['expiration_date'] ?? '') ?>">
                        <span class="field-hint">Optional</span>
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

    var addModal = document.getElementById('addIngredientModal');
    var addModalControls = setupModal(addModal);

    document.querySelectorAll('[data-open-modal="addIngredientModal"]').forEach(function (button) {
        button.addEventListener('click', function () {
            if (addModalControls) {
                addModalControls.open();
            }
        });
    });

    var editModal = document.getElementById('editIngredientModal');
    var editModalControls = setupModal(editModal);
    var editForm = editModal ? editModal.querySelector('form') : null;

    document.querySelectorAll('[data-edit-ingredient]').forEach(function (button) {
        button.addEventListener('click', function () {
            if (!editForm || !editModalControls) {
                return;
            }

            var fields = editForm.elements;
            fields['ingredient_id'].value = button.dataset.id || '';
            fields['name'].value = button.dataset.name || '';
            fields['category'].value = button.dataset.category || 'Other';
            fields['stock_quantity'].value = button.dataset.stock || '';
            fields['unit'].value = button.dataset.unit || '';
            fields['min_stock_level'].value = button.dataset.minStock || '';
            fields['cost_per_unit'].value = button.dataset.cost || '';
            fields['supplier_id'].value = button.dataset.supplier || '';
            fields['expiration_date'].value = button.dataset.expiration || '';

            var errorBox = editModal.querySelector('.form-errors');
            if (errorBox) {
                errorBox.remove();
            }

            editModalControls.open();
        });
    });
})();
</script>

<?php require_once __DIR__ . '/../../includes/dashboard_footer.php'; ?>
