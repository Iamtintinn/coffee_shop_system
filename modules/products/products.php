<?php
require_once __DIR__ . '/../../config/session.php';
require_once __DIR__ . '/../../config/constants.php';
require_once __DIR__ . '/../../config/database.php';
require_once __DIR__ . '/../../includes/functions.php';
require_once __DIR__ . '/../../includes/auth.php';
requireLogin();

$page_title = 'Menu';

$categories = [];
try {
    $categories = $pdo->query("SELECT category_id, name FROM categories ORDER BY name ASC")->fetchAll();
} catch (PDOException $e) {
    setMessage('Failed to load categories: ' . $e->getMessage());
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'delete_product') {
    $deleteProductId = (int) ($_POST['product_id'] ?? 0);

    if ($deleteProductId > 0) {
        try {
            $stmt = $pdo->prepare("DELETE FROM products WHERE product_id = ?");
            $stmt->execute([$deleteProductId]);
            setMessage($stmt->rowCount() > 0 ? 'Product deleted successfully.' : 'Product not found.');
        } catch (PDOException $e) {
            setMessage('Failed to delete product: ' . $e->getMessage());
        }
    }

    redirect(BASE_URL . '/modules/products/products.php');
}

$addForm = [
    'name' => '',
    'description' => '',
    'price' => '',
    'category_id' => '',
    'status' => 'available',
];
$addErrors = [];

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'add_product') {
    $addForm = [
        'name' => trim($_POST['name'] ?? ''),
        'description' => trim($_POST['description'] ?? ''),
        'price' => trim($_POST['price'] ?? ''),
        'category_id' => trim($_POST['category_id'] ?? ''),
        'status' => $_POST['status'] ?? 'available',
    ];

    if ($addForm['name'] === '') {
        $addErrors[] = 'Product name is required.';
    }
    if (!is_numeric($addForm['price']) || (float) $addForm['price'] < 0) {
        $addErrors[] = 'Price must be a valid number.';
    }
    if (!in_array($addForm['status'], ['available', 'unavailable'], true)) {
        $addErrors[] = 'Invalid product status.';
    }
    if ($addForm['category_id'] !== '' && !ctype_digit($addForm['category_id'])) {
        $addErrors[] = 'Invalid category selected.';
    }

    $uploadedImage = null;
    if (!empty($_FILES['image']['name'])) {
        if ($_FILES['image']['error'] !== UPLOAD_ERR_OK) {
            $addErrors[] = 'The product image could not be uploaded.';
        } else {
            $extension = strtolower(pathinfo($_FILES['image']['name'], PATHINFO_EXTENSION));
            $allowedExtensions = ['jpg', 'jpeg', 'png', 'webp'];

            if (!in_array($extension, $allowedExtensions, true)) {
                $addErrors[] = 'Product image must be a JPG, PNG, or WEBP file.';
            } elseif ($_FILES['image']['size'] > 5 * 1024 * 1024) {
                $addErrors[] = 'Product image must be smaller than 5MB.';
            } elseif (!getimagesize($_FILES['image']['tmp_name'])) {
                $addErrors[] = 'The uploaded file is not a valid image.';
            } else {
                $uploadedImage = 'product_new_' . time() . '_' . mt_rand(1000, 9999) . '.' . $extension;
            }
        }
    }

    if (empty($addErrors)) {
        try {
            if ($uploadedImage !== null) {
                $destination = __DIR__ . '/../../assets/images/' . $uploadedImage;
                if (!move_uploaded_file($_FILES['image']['tmp_name'], $destination)) {
                    throw new RuntimeException('Failed to save the uploaded image.');
                }
            }

            $stmt = $pdo->prepare("
                INSERT INTO products (name, description, price, category_id, image, status)
                VALUES (?, ?, ?, ?, ?, ?)
            ");
            $stmt->execute([
                $addForm['name'],
                $addForm['description'],
                (float) $addForm['price'],
                $addForm['category_id'] !== '' ? (int) $addForm['category_id'] : null,
                $uploadedImage !== null ? BASE_URL . '/assets/images/' . $uploadedImage : null,
                $addForm['status'],
            ]);

            setMessage('Product added successfully.');
            redirect(BASE_URL . '/modules/products/products.php');
        } catch (Throwable $e) {
            $addErrors[] = 'Failed to add product: ' . $e->getMessage();
        }
    }
}

$products = [];
try {
    $stmt = $pdo->prepare("
        SELECT p.product_id, p.name, p.description, p.price, p.image, p.status, c.name AS category_name
        FROM products p
        LEFT JOIN categories c ON p.category_id = c.category_id
        ORDER BY c.name ASC, p.name ASC
    ");
    $stmt->execute();
    $products = $stmt->fetchAll();
} catch (PDOException $e) {
    setMessage('Failed to load products: ' . $e->getMessage());
}

$openAddModal = !empty($addErrors) || isset($_GET['add']);

require_once __DIR__ . '/../../includes/dashboard_header.php';
?>

<div class="page-header">
    <div class="page-header-left">
        <h1>Menu</h1>
        <p>Browse our coffee shop offerings</p>
        <div class="page-header-accent"></div>
    </div>
    <div class="page-header-actions">
        <button type="button" class="btn-primary" style="width:auto;" data-open-modal="addProductModal">
            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" style="width:16px;height:16px;"><line x1="12" y1="5" x2="12" y2="19"/><line x1="5" y1="12" x2="19" y2="12"/></svg>
            Add Product
        </button>
    </div>
</div>

<?php if ($msg = displayMessage()): ?>
    <div class="flash-message success">
        <span class="msg-icon"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><polyline points="20 6 9 17 4 12"/></svg></span>
        <?= htmlspecialchars($msg) ?>
    </div>
<?php endif; ?>

<div class="card card-full">
    <div class="card-header">
        <div class="card-header-left">
            <span class="card-header-icon">
                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M5 12h14M12 5v14"/></svg>
            </span>
            <h2>Available Products</h2>
        </div>
    </div>
    <div class="card-body">
        <?php if (empty($products)): ?>
            <p class="empty-state">No products available yet. Add your first product to get started.</p>
        <?php else: ?>
            <div class="menu-grid">
                <?php foreach ($products as $p): ?>
                    <div class="menu-card<?= $p['status'] === 'unavailable' ? ' menu-unavailable' : '' ?>">
                        <div class="menu-card-image">
                            <?php $img = resolveProductImage($p['image'] ?? null, $p['name']); ?>
                            <img src="<?= htmlspecialchars($img) ?>" alt="<?= htmlspecialchars($p['name']) ?>">
                            <?php if ($p['status'] === 'unavailable'): ?>
                                <span class="menu-unavailable-badge">Unavailable</span>
                            <?php endif; ?>
                        </div>
                        <div class="menu-card-info">
                            <div class="menu-card-header">
                                <span class="menu-card-title"><?= htmlspecialchars($p['name']) ?></span>
                                <span class="menu-card-price">₱<?= number_format($p['price'], 2) ?></span>
                            </div>
                            <?php if (!empty($p['description'])): ?>
                                <p class="menu-card-description"><?= htmlspecialchars($p['description']) ?></p>
                            <?php endif; ?>
                            <div class="menu-card-meta">
                                <span class="menu-category"><?= htmlspecialchars($p['category_name'] ?? 'Uncategorized') ?></span>
                            </div>
                        </div>
                        <div class="menu-card-actions">
                            <a href="<?= BASE_URL ?>/modules/products/product_details.php?id=<?= $p['product_id'] ?>" class="btn-icon" title="Product details">
                                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><circle cx="12" cy="12" r="2"/><path d="M1 12h4m8 0h4m-4 4h4m-4-4h4m-4-8V7m0 0v4m0-4L9 7"/></svg>
                            </a>
                            <form method="post" class="menu-delete-form" action="<?= BASE_URL ?>/modules/products/products.php" onsubmit="return confirm('Delete <?= htmlspecialchars($p['name'], ENT_QUOTES) ?>? This cannot be undone.');">
                                <input type="hidden" name="action" value="delete_product">
                                <input type="hidden" name="product_id" value="<?= (int) $p['product_id'] ?>">
                                <button type="submit" class="btn-icon btn-icon-danger" title="Delete product" aria-label="Delete <?= htmlspecialchars($p['name']) ?>">
                                    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><polyline points="3 6 5 6 21 6"/><path d="M19 6l-1 14a2 2 0 0 1-2 2H8a2 2 0 0 1-2-2L5 6"/><path d="M10 11v6M14 11v6"/><path d="M9 6V4a1 1 0 0 1 1-1h4a1 1 0 0 1 1 1v2"/></svg>
                                </button>
                            </form>
                        </div>
                    </div>
                <?php endforeach; ?>
            </div>
        <?php endif; ?>
    </div>
</div>

<div class="modal-overlay<?= $openAddModal ? ' open' : '' ?>" id="addProductModal">
    <div class="modal" role="dialog" aria-modal="true" aria-labelledby="addProductTitle">
        <div class="modal-header">
            <h2 id="addProductTitle">Add Product</h2>
            <button type="button" class="modal-close" data-close-modal aria-label="Close">&times;</button>
        </div>
        <form method="post" enctype="multipart/form-data" class="modal-form" action="<?= BASE_URL ?>/modules/products/products.php">
            <input type="hidden" name="action" value="add_product">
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
                        <label for="addProductName">Product Name</label>
                        <input type="text" id="addProductName" name="name" value="<?= htmlspecialchars($addForm['name']) ?>" required>
                    </div>
                    <div class="form-group">
                        <label for="addProductPrice">Price (₱)</label>
                        <input type="number" id="addProductPrice" name="price" step="0.01" min="0" value="<?= htmlspecialchars((string) $addForm['price']) ?>" required>
                    </div>
                    <div class="form-group">
                        <label for="addProductCategory">Category</label>
                        <select id="addProductCategory" name="category_id">
                            <option value="">Uncategorized</option>
                            <?php foreach ($categories as $category): ?>
                                <option value="<?= (int) $category['category_id'] ?>" <?= (string) $addForm['category_id'] === (string) $category['category_id'] ? 'selected' : '' ?>>
                                    <?= htmlspecialchars($category['name']) ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="form-group">
                        <label for="addProductStatus">Status</label>
                        <select id="addProductStatus" name="status">
                            <option value="available" <?= $addForm['status'] === 'available' ? 'selected' : '' ?>>Available</option>
                            <option value="unavailable" <?= $addForm['status'] === 'unavailable' ? 'selected' : '' ?>>Unavailable</option>
                        </select>
                    </div>
                    <div class="form-group full">
                        <label for="addProductDescription">Description</label>
                        <textarea id="addProductDescription" name="description" rows="3"><?= htmlspecialchars($addForm['description']) ?></textarea>
                    </div>
                    <div class="form-group full">
                        <label for="addProductImage">Product Image</label>
                        <input type="file" id="addProductImage" name="image" accept="image/jpeg,image/png,image/webp">
                        <span class="field-hint">Optional. JPG, PNG, or WEBP. Max 5MB.</span>
                    </div>
                </div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn-outline" data-close-modal>Cancel</button>
                <button type="submit" class="btn-primary">Add Product</button>
            </div>
        </form>
    </div>
</div>

<script>
(function () {
    var modal = document.getElementById('addProductModal');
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

    document.querySelectorAll('[data-open-modal="addProductModal"]').forEach(function (button) {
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

<?php require_once __DIR__ . '/../../includes/dashboard_footer.php'; ?>
