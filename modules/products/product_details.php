<?php
require_once __DIR__ . '/../../config/session.php';
require_once __DIR__ . '/../../config/constants.php';
require_once __DIR__ . '/../../config/database.php';
require_once __DIR__ . '/../../includes/functions.php';
require_once __DIR__ . '/../../includes/auth.php';
requireLogin();

$productId = filter_input(INPUT_GET, 'id', FILTER_VALIDATE_INT) ?: 0;
if ($productId <= 0) {
    setMessage('Product not found.');
    redirect(BASE_URL . '/modules/products/products.php');
}

$product = null;
$categories = [];
$ingredients = [];
$errors = [];
$form = [];

try {
    $stmt = $pdo->prepare("
        SELECT p.product_id, p.name, p.description, p.price, p.category_id, p.image, p.status, p.created_at,
               c.name AS category_name
        FROM products p
        LEFT JOIN categories c ON p.category_id = c.category_id
        WHERE p.product_id = ?
        LIMIT 1
    ");
    $stmt->execute([$productId]);
    $product = $stmt->fetch();

    if (!$product) {
        setMessage('Product not found.');
        redirect(BASE_URL . '/modules/products/products.php');
    }

    $categories = $pdo->query("SELECT category_id, name FROM categories ORDER BY name ASC")->fetchAll();

    $stmt = $pdo->prepare("
        SELECT i.ingredient_id, i.name, i.unit, i.stock_quantity, pi.quantity
        FROM product_ingredients pi
        JOIN ingredients i ON i.ingredient_id = pi.ingredient_id
        WHERE pi.product_id = ?
        ORDER BY i.name ASC
    ");
    $stmt->execute([$productId]);
    $ingredients = $stmt->fetchAll();
} catch (PDOException $e) {
    setMessage('Failed to load product details: ' . $e->getMessage());
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'delete_ingredient') {
    $ingredientId = (int) ($_POST['ingredient_id'] ?? 0);

    if ($ingredientId > 0) {
        try {
            $stmt = $pdo->prepare("DELETE FROM product_ingredients WHERE product_id = ? AND ingredient_id = ?");
            $stmt->execute([$productId, $ingredientId]);
            setMessage($stmt->rowCount() > 0 ? 'Ingredient removed from product.' : 'Ingredient was not linked to this product.');
        } catch (PDOException $e) {
            setMessage('Failed to remove ingredient: ' . $e->getMessage());
        }
    }

    redirect(BASE_URL . '/modules/products/product_details.php?id=' . $productId);
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'update_ingredient') {
    $ingredientId = (int) ($_POST['ingredient_id'] ?? 0);
    $ingredientName = trim($_POST['name'] ?? '');
    $unit = trim($_POST['unit'] ?? '');
    $stockQuantity = $_POST['stock_quantity'] ?? '';
    $quantity = (float) ($_POST['quantity'] ?? 0);

    if ($ingredientId <= 0) {
        setMessage('Invalid ingredient.');
    } elseif ($ingredientName === '') {
        setMessage('Ingredient name is required.');
    } elseif ($unit === '') {
        setMessage('Ingredient unit is required.');
    } elseif (!is_numeric($stockQuantity) || (float) $stockQuantity < 0) {
        setMessage('Stock quantity must be a valid number.');
    } elseif ($quantity <= 0) {
        setMessage('Ingredient quantity must be greater than zero.');
    } else {
        try {
            $pdo->beginTransaction();

            $stmt = $pdo->prepare("UPDATE ingredients SET name = ?, unit = ?, stock_quantity = ? WHERE ingredient_id = ?");
            $stmt->execute([$ingredientName, $unit, (float) $stockQuantity, $ingredientId]);

            $stmt = $pdo->prepare("UPDATE product_ingredients SET quantity = ? WHERE product_id = ? AND ingredient_id = ?");
            $stmt->execute([$quantity, $productId, $ingredientId]);

            $pdo->commit();
            setMessage('Ingredient updated successfully.');
        } catch (PDOException $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            setMessage('Failed to update ingredient: ' . $e->getMessage());
        }
    }

    redirect(BASE_URL . '/modules/products/product_details.php?id=' . $productId);
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'add_ingredient') {
    $ingredientName = trim($_POST['name'] ?? '');
    $unit = trim($_POST['unit'] ?? '');
    $stockQuantity = $_POST['stock_quantity'] ?? '';
    $quantity = (float) ($_POST['quantity'] ?? 0);

    if ($ingredientName === '') {
        setMessage('Ingredient name is required.');
    } elseif ($unit === '') {
        setMessage('Ingredient unit is required.');
    } elseif (!is_numeric($stockQuantity) || (float) $stockQuantity < 0) {
        setMessage('Stock quantity must be a valid number.');
    } elseif ($quantity <= 0) {
        setMessage('Ingredient quantity must be greater than zero.');
    } else {
        try {
            $pdo->beginTransaction();

            $stmt = $pdo->prepare("SELECT ingredient_id FROM ingredients WHERE name = ? LIMIT 1");
            $stmt->execute([$ingredientName]);
            $ingredient = $stmt->fetch();

            if ($ingredient) {
                $ingredientId = (int) $ingredient['ingredient_id'];
                $stmt = $pdo->prepare("UPDATE ingredients SET unit = ?, stock_quantity = ? WHERE ingredient_id = ?");
                $stmt->execute([$unit, (float) $stockQuantity, $ingredientId]);
            } else {
                $stmt = $pdo->prepare("INSERT INTO ingredients (name, stock_quantity, unit, min_stock_level) VALUES (?, ?, ?, 10)");
                $stmt->execute([$ingredientName, (float) $stockQuantity, $unit]);
                $ingredientId = (int) $pdo->lastInsertId();
            }

            $stmt = $pdo->prepare("SELECT product_ingredient_id FROM product_ingredients WHERE product_id = ? AND ingredient_id = ? LIMIT 1");
            $stmt->execute([$productId, $ingredientId]);

            if ($stmt->fetch()) {
                $stmt = $pdo->prepare("UPDATE product_ingredients SET quantity = ? WHERE product_id = ? AND ingredient_id = ?");
                $stmt->execute([$quantity, $productId, $ingredientId]);
                setMessage($ingredientName . ' updated for this product.');
            } else {
                $stmt = $pdo->prepare("INSERT INTO product_ingredients (product_id, ingredient_id, quantity) VALUES (?, ?, ?)");
                $stmt->execute([$productId, $ingredientId, $quantity]);
                setMessage($ingredientName . ' added to the product.');
            }

            $pdo->commit();
        } catch (PDOException $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            setMessage('Failed to add ingredient: ' . $e->getMessage());
        }
    }

    redirect(BASE_URL . '/modules/products/product_details.php?id=' . $productId);
}

$form = [
    'name' => $product['name'],
    'description' => $product['description'] ?? '',
    'price' => $product['price'],
    'category_id' => $product['category_id'] ?? '',
    'status' => $product['status'],
];

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'update_product') {
    $form = [
        'name' => trim($_POST['name'] ?? ''),
        'description' => trim($_POST['description'] ?? ''),
        'price' => trim($_POST['price'] ?? ''),
        'category_id' => trim($_POST['category_id'] ?? ''),
        'status' => $_POST['status'] ?? 'available',
    ];
    if ($form['name'] === '') {
        $errors[] = 'Product name is required.';
    }
    if (!is_numeric($form['price']) || (float) $form['price'] < 0) {
        $errors[] = 'Price must be a valid number.';
    }
    if (!in_array($form['status'], ['available', 'unavailable'], true)) {
        $errors[] = 'Invalid product status.';
    }
    if ($form['category_id'] !== '' && !ctype_digit($form['category_id'])) {
        $errors[] = 'Invalid category selected.';
    }

    $uploadedImage = null;
    if (!empty($_FILES['image']['name'])) {
        if ($_FILES['image']['error'] !== UPLOAD_ERR_OK) {
            $errors[] = 'The product image could not be uploaded.';
        } else {
            $extension = strtolower(pathinfo($_FILES['image']['name'], PATHINFO_EXTENSION));
            $allowedExtensions = ['jpg', 'jpeg', 'png', 'webp'];

            if (!in_array($extension, $allowedExtensions, true)) {
                $errors[] = 'Product image must be a JPG, PNG, or WEBP file.';
            } elseif ($_FILES['image']['size'] > 5 * 1024 * 1024) {
                $errors[] = 'Product image must be smaller than 5MB.';
            } elseif (!getimagesize($_FILES['image']['tmp_name'])) {
                $errors[] = 'The uploaded file is not a valid image.';
            } else {
                $uploadedImage = 'product_' . $productId . '_' . time() . '.' . $extension;
            }
        }
    }

    if (empty($errors)) {
        try {
            $pdo->beginTransaction();

            if ($uploadedImage !== null) {
                $destination = __DIR__ . '/../../assets/images/' . $uploadedImage;
                if (!move_uploaded_file($_FILES['image']['tmp_name'], $destination)) {
                    throw new RuntimeException('Failed to save the uploaded image.');
                }
                $newImagePath = BASE_URL . '/assets/images/' . $uploadedImage;
                $stmt = $pdo->prepare("
                    UPDATE products
                    SET name = ?, description = ?, price = ?, category_id = ?, status = ?, image = ?
                    WHERE product_id = ?
                ");
                $stmt->execute([
                    $form['name'],
                    $form['description'],
                    (float) $form['price'],
                    $form['category_id'] !== '' ? (int) $form['category_id'] : null,
                    $form['status'],
                    $newImagePath,
                    $productId,
                ]);
            } else {
                $stmt = $pdo->prepare("
                    UPDATE products
                    SET name = ?, description = ?, price = ?, category_id = ?, status = ?
                    WHERE product_id = ?
                ");
                $stmt->execute([
                    $form['name'],
                    $form['description'],
                    (float) $form['price'],
                    $form['category_id'] !== '' ? (int) $form['category_id'] : null,
                    $form['status'],
                    $productId,
                ]);
            }

            $pdo->commit();
            setMessage('Product updated successfully.');
            redirect(BASE_URL . '/modules/products/product_details.php?id=' . $productId);
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            $errors[] = 'Failed to update product: ' . $e->getMessage();
        }
    }
}

$page_title = $form['name'] !== '' ? $form['name'] : $product['name'];

$img = resolveProductImage($product['image'] ?? null, $product['name']);

$openEditModal = !empty($errors) || isset($_GET['edit']);

require_once __DIR__ . '/../../includes/dashboard_header.php';
?>

<div class="page-header">
    <div class="page-header-left">
        <h1><?= htmlspecialchars($product['name']) ?></h1>
        <p>Product information and ingredient breakdown</p>
        <div class="page-header-accent"></div>
    </div>
    <div class="page-header-actions">
        <a href="<?= BASE_URL ?>/modules/products/products.php" class="btn-outline" style="width:auto;">
            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" style="width:16px;height:16px;"><line x1="19" y1="12" x2="5" y2="12"/><polyline points="12 19 5 12 12 5"/></svg>
            Back to Menu
        </a>
        <button type="button" class="btn-primary" style="width:auto;" data-open-modal="editProductModal">
            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" style="width:16px;height:16px;"><path d="M11 4H4a2 2 0 0 0-2 2v14a2 2 0 0 0 2 2h14a2 2 0 0 0 2-2v-7"/><path d="M18.5 2.5a2.121 2.121 0 0 1 3 3L12 15l-4 1 1-4 9.5-9.5z"/></svg>
            Edit Product
        </button>
    </div>
</div>

<?php if ($msg = displayMessage()): ?>
    <div class="flash-message success">
        <span class="msg-icon"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><polyline points="20 6 9 17 4 12"/></svg></span>
        <?= htmlspecialchars($msg) ?>
    </div>
<?php endif; ?>

<div class="product-detail-grid">
    <div class="card product-detail-media">
        <img src="<?= htmlspecialchars($img) ?>" alt="<?= htmlspecialchars($product['name']) ?>">
        <span class="status-pill <?= $product['status'] === 'available' ? 'status-available' : 'status-unavailable' ?>">
            <?= $product['status'] === 'available' ? 'Available' : 'Unavailable' ?>
        </span>
    </div>

    <div class="card">
        <div class="card-header">
            <div class="card-header-left">
                <span class="card-header-icon">
                    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><circle cx="12" cy="12" r="10"/><line x1="12" y1="16" x2="12" y2="12"/><line x1="12" y1="8" x2="12.01" y2="8"/></svg>
                </span>
                <h2>Product Information</h2>
            </div>
        </div>
        <div class="card-body">
            <div class="product-detail-heading">
                <div>
                    <span class="menu-category"><?= htmlspecialchars($product['category_name'] ?? 'Uncategorized') ?></span>
                    <h3><?= htmlspecialchars($product['name']) ?></h3>
                </div>
                <span class="product-detail-price">₱<?= number_format((float) $product['price'], 2) ?></span>
            </div>

            <p class="product-detail-description">
                <?= !empty($product['description']) ? htmlspecialchars($product['description']) : 'No description available for this product.' ?>
            </p>

            <dl class="product-detail-meta">
                <div>
                    <dt>Category</dt>
                    <dd><?= htmlspecialchars($product['category_name'] ?? 'Uncategorized') ?></dd>
                </div>
                <div>
                    <dt>Status</dt>
                    <dd><?= ucfirst(htmlspecialchars($product['status'])) ?></dd>
                </div>
                <div>
                    <dt>Product ID</dt>
                    <dd>#<?= (int) $product['product_id'] ?></dd>
                </div>
                <div>
                    <dt>Added On</dt>
                    <dd><?= !empty($product['created_at']) ? date('M j, Y', strtotime($product['created_at'])) : '—' ?></dd>
                </div>
            </dl>
        </div>
    </div>
</div>

<div class="card">
    <div class="card-header">
        <div class="card-header-left">
            <span class="card-header-icon">
                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M12 2v20M2 12h20"/><circle cx="12" cy="12" r="10"/></svg>
            </span>
            <h2>Ingredients</h2>
        </div>
        <div class="card-header-right">
            <span class="ingredient-count"><?= count($ingredients) ?> item<?= count($ingredients) === 1 ? '' : 's' ?></span>
            <button type="button" class="add-ingredient-btn" data-open-add-ingredient>
                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" style="width:14px;height:14px;"><line x1="12" y1="5" x2="12" y2="19"/><line x1="5" y1="12" x2="19" y2="12"/></svg>
                Add Ingredient
            </button>
        </div>
    </div>
    <div class="card-body">
        <?php if (empty($ingredients)): ?>
            <p class="empty-state">No ingredients have been linked to this product yet.</p>
        <?php else: ?>
            <table class="table">
                <thead>
                    <tr>
                        <th>Ingredient</th>
                        <th>Quantity per Serving</th>
                        <th>Unit</th>
                        <th>In Stock</th>
                        <th class="table-actions-heading">Action</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($ingredients as $ingredient): ?>
                        <tr>
                            <td><?= htmlspecialchars($ingredient['name']) ?></td>
                            <td><?= rtrim(rtrim(number_format((float) $ingredient['quantity'], 2, '.', ''), '0'), '.') ?></td>
                            <td><?= htmlspecialchars($ingredient['unit']) ?></td>
                            <td><?= rtrim(rtrim(number_format((float) $ingredient['stock_quantity'], 2, '.', ''), '0'), '.') ?> <?= htmlspecialchars($ingredient['unit']) ?></td>
                            <td class="table-actions-heading">
                                <div class="row-actions">
                                    <button type="button" class="edit-row-btn" title="Edit ingredient quantity" aria-label="Edit <?= htmlspecialchars($ingredient['name']) ?>"
                                        data-edit-ingredient
                                        data-ingredient-id="<?= (int) $ingredient['ingredient_id'] ?>"
                                        data-ingredient-name="<?= htmlspecialchars($ingredient['name'], ENT_QUOTES) ?>"
                                        data-ingredient-unit="<?= htmlspecialchars($ingredient['unit'], ENT_QUOTES) ?>"
                                        data-ingredient-quantity="<?= htmlspecialchars(rtrim(rtrim(number_format((float) $ingredient['quantity'], 2, '.', ''), '0'), '.'), ENT_QUOTES) ?>"
                                        data-ingredient-stock="<?= htmlspecialchars(rtrim(rtrim(number_format((float) $ingredient['stock_quantity'], 2, '.', ''), '0'), '.'), ENT_QUOTES) ?>">
                                        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" style="width:14px;height:14px;"><path d="M11 4H4a2 2 0 0 0-2 2v14a2 2 0 0 0 2 2h14a2 2 0 0 0 2-2v-7"/><path d="M18.5 2.5a2.121 2.121 0 0 1 3 3L12 15l-4 1 1-4 9.5-9.5z"/></svg>
                                    </button>
                                    <form method="post" class="inline-delete-form" action="<?= BASE_URL ?>/modules/products/product_details.php?id=<?= (int) $product['product_id'] ?>" onsubmit="return confirm('Remove <?= htmlspecialchars($ingredient['name'], ENT_QUOTES) ?> from this product?');">
                                        <input type="hidden" name="action" value="delete_ingredient">
                                        <input type="hidden" name="ingredient_id" value="<?= (int) $ingredient['ingredient_id'] ?>">
                                        <button type="submit" class="remove-ingredient" title="Remove ingredient" aria-label="Remove <?= htmlspecialchars($ingredient['name']) ?>">
                                            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" style="width:14px;height:14px;"><polyline points="3 6 5 6 21 6"/><path d="M19 6l-1 14a2 2 0 0 1-2 2H8a2 2 0 0 1-2-2L5 6"/><path d="M10 11v6M14 11v6"/><path d="M9 6V4a1 1 0 0 1 1-1h4a1 1 0 0 1 1 1v2"/></svg>
                                        </button>
                                    </form>
                                </div>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        <?php endif; ?>
    </div>
</div>

<div class="modal-overlay<?= $openEditModal ? ' open' : '' ?>" id="editProductModal">
    <div class="modal" role="dialog" aria-modal="true" aria-labelledby="editProductTitle">
        <div class="modal-header">
            <h2 id="editProductTitle">Edit Product</h2>
            <button type="button" class="modal-close" data-close-modal aria-label="Close">&times;</button>
        </div>
        <form method="post" enctype="multipart/form-data" class="modal-form" action="<?= BASE_URL ?>/modules/products/product_details.php?id=<?= (int) $product['product_id'] ?>">
            <input type="hidden" name="action" value="update_product">
            <div class="modal-body">
                <?php if (!empty($errors)): ?>
                    <div class="form-errors">
                        <?php foreach ($errors as $error): ?>
                            <p><?= htmlspecialchars($error) ?></p>
                        <?php endforeach; ?>
                    </div>
                <?php endif; ?>

                <div class="form-grid">
                    <div class="form-group">
                        <label for="editName">Product Name</label>
                        <input type="text" id="editName" name="name" value="<?= htmlspecialchars($form['name']) ?>" required>
                    </div>
                    <div class="form-group">
                        <label for="editPrice">Price (₱)</label>
                        <input type="number" id="editPrice" name="price" step="0.01" min="0" value="<?= htmlspecialchars((string) $form['price']) ?>" required>
                    </div>
                    <div class="form-group">
                        <label for="editCategory">Category</label>
                        <select id="editCategory" name="category_id">
                            <option value="">Uncategorized</option>
                            <?php foreach ($categories as $category): ?>
                                <option value="<?= (int) $category['category_id'] ?>" <?= (string) $form['category_id'] === (string) $category['category_id'] ? 'selected' : '' ?>>
                                    <?= htmlspecialchars($category['name']) ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="form-group">
                        <label for="editStatus">Status</label>
                        <select id="editStatus" name="status">
                            <option value="available" <?= $form['status'] === 'available' ? 'selected' : '' ?>>Available</option>
                            <option value="unavailable" <?= $form['status'] === 'unavailable' ? 'selected' : '' ?>>Unavailable</option>
                        </select>
                    </div>
                    <div class="form-group full">
                        <label for="editDescription">Description</label>
                        <textarea id="editDescription" name="description" rows="3"><?= htmlspecialchars($form['description']) ?></textarea>
                    </div>
                    <div class="form-group full">
                        <label for="editImage">Replace Image</label>
                        <input type="file" id="editImage" name="image" accept="image/jpeg,image/png,image/webp">
                        <span class="field-hint">Leave empty to keep the current image. Max 5MB.</span>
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

<div class="modal-overlay" id="editIngredientModal">
    <div class="modal modal-sm" role="dialog" aria-modal="true" aria-labelledby="editIngredientTitle">
        <div class="modal-header">
            <h2 id="editIngredientTitle">Edit Ingredient</h2>
            <button type="button" class="modal-close" data-close-edit-ingredient aria-label="Close">&times;</button>
        </div>
        <form method="post" class="modal-form" action="<?= BASE_URL ?>/modules/products/product_details.php?id=<?= (int) $product['product_id'] ?>">
            <input type="hidden" name="action" value="update_ingredient">
            <input type="hidden" name="ingredient_id" id="editIngredientId">
            <div class="modal-body">
                <div class="form-grid">
                    <div class="form-group full">
                        <label for="editIngredientName">Ingredient</label>
                        <input type="text" id="editIngredientName" name="name" required>
                    </div>
                    <div class="form-group">
                        <label for="editIngredientQuantity">Quantity per Serving</label>
                        <input type="number" id="editIngredientQuantity" name="quantity" min="0.01" step="0.01" required>
                    </div>
                    <div class="form-group">
                        <label for="editIngredientUnit">Unit</label>
                        <input type="text" id="editIngredientUnit" name="unit" list="ingredientUnitOptions" required>
                    </div>
                    <div class="form-group full">
                        <label for="editIngredientStock">In Stock</label>
                        <input type="number" id="editIngredientStock" name="stock_quantity" min="0" step="0.01" required>
                    </div>
                </div>
                <datalist id="ingredientUnitOptions">
                    <?php foreach (['grams', 'ml', 'pieces', 'tablespoons', 'teaspoons', 'cups', 'ounces'] as $unitOption): ?>
                        <option value="<?= $unitOption ?>"></option>
                    <?php endforeach; ?>
                </datalist>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn-outline" data-close-edit-ingredient>Cancel</button>
                <button type="submit" class="btn-primary">Save Changes</button>
            </div>
        </form>
    </div>
</div>

<div class="modal-overlay" id="addIngredientModal">
    <div class="modal modal-sm" role="dialog" aria-modal="true" aria-labelledby="addIngredientTitle">
        <div class="modal-header">
            <h2 id="addIngredientTitle">Add Ingredient</h2>
            <button type="button" class="modal-close" data-close-add-ingredient aria-label="Close">&times;</button>
        </div>
        <form method="post" class="modal-form" action="<?= BASE_URL ?>/modules/products/product_details.php?id=<?= (int) $product['product_id'] ?>">
            <input type="hidden" name="action" value="add_ingredient">
            <div class="modal-body">
                <div class="form-grid">
                    <div class="form-group full">
                        <label for="addIngredientName">Ingredient</label>
                        <input type="text" id="addIngredientName" name="name" placeholder="e.g. Condensed Milk" required>
                    </div>
                    <div class="form-group">
                        <label for="addIngredientQuantity">Quantity per Serving</label>
                        <input type="number" id="addIngredientQuantity" name="quantity" min="0.01" step="0.01" placeholder="e.g. 15" required>
                    </div>
                    <div class="form-group">
                        <label for="addIngredientUnit">Unit</label>
                        <input type="text" id="addIngredientUnit" name="unit" list="addIngredientUnitOptions" placeholder="e.g. grams" required>
                    </div>
                    <div class="form-group full">
                        <label for="addIngredientStock">In Stock</label>
                        <input type="number" id="addIngredientStock" name="stock_quantity" min="0" step="0.01" placeholder="e.g. 500" required>
                    </div>
                </div>
                <datalist id="addIngredientUnitOptions">
                    <?php foreach (['grams', 'ml', 'pieces', 'tablespoons', 'teaspoons', 'cups', 'ounces'] as $unitOption): ?>
                        <option value="<?= $unitOption ?>"></option>
                    <?php endforeach; ?>
                </datalist>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn-outline" data-close-add-ingredient>Cancel</button>
                <button type="submit" class="btn-primary">Add Ingredient</button>
            </div>
        </form>
    </div>
</div>

<script>
(function () {
    var modal = document.getElementById('editProductModal');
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

    document.querySelectorAll('[data-open-modal="editProductModal"]').forEach(function (button) {
        button.addEventListener('click', openModal);
    });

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
})();
</script>

<script>
(function () {
    var modal = document.getElementById('editIngredientModal');
    if (!modal) {
        return;
    }

    var ingredientId = document.getElementById('editIngredientId');
    var ingredientName = document.getElementById('editIngredientName');
    var quantityInput = document.getElementById('editIngredientQuantity');
    var unitInput = document.getElementById('editIngredientUnit');
    var stockInput = document.getElementById('editIngredientStock');

    var openModal = function (button) {
        ingredientId.value = button.dataset.ingredientId;
        ingredientName.value = button.dataset.ingredientName;
        quantityInput.value = button.dataset.ingredientQuantity;
        unitInput.value = button.dataset.ingredientUnit;
        stockInput.value = button.dataset.ingredientStock;
        modal.classList.add('open');
        document.body.classList.add('modal-open');
        ingredientName.focus();
    };

    var closeModal = function () {
        modal.classList.remove('open');
        document.body.classList.remove('modal-open');
    };

    document.querySelectorAll('[data-edit-ingredient]').forEach(function (button) {
        button.addEventListener('click', function () {
            openModal(button);
        });
    });

    modal.querySelectorAll('[data-close-edit-ingredient]').forEach(function (button) {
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
})();
</script>

<script>
(function () {
    var modal = document.getElementById('addIngredientModal');
    if (!modal) {
        return;
    }

    var openModal = function () {
        modal.classList.add('open');
        document.body.classList.add('modal-open');
        var nameInput = document.getElementById('addIngredientName');
        if (nameInput) {
            nameInput.focus();
        }
    };

    var closeModal = function () {
        modal.classList.remove('open');
        document.body.classList.remove('modal-open');
    };

    document.querySelectorAll('[data-open-add-ingredient]').forEach(function (button) {
        button.addEventListener('click', openModal);
    });

    modal.querySelectorAll('[data-close-add-ingredient]').forEach(function (button) {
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
})();
</script>

<?php require_once __DIR__ . '/../../includes/dashboard_footer.php'; ?>
