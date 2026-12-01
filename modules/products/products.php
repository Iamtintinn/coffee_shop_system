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

$body_class = 'products-page';
require_once __DIR__ . '/../../includes/dashboard_header.php';
?>

<style>
body.products-page .app-content.dashboard-content {
    background:
        radial-gradient(circle at 5% 0%, rgba(255, 255, 255, 0.88), transparent 30%),
        radial-gradient(circle at 96% 8%, rgba(201, 123, 80, 0.09), transparent 25%),
        var(--app-bg);
    font-family: 'Poppins', sans-serif;
}

body.products-page .page-header {
    align-items: center;
    margin-bottom: 22px;
}

body.products-page .page-header-left h1 {
    margin-bottom: 5px;
    color: var(--app-text);
    font-family: 'Plus Jakarta Sans', sans-serif;
    font-size: clamp(24px, 3vw, 32px);
    font-weight: 800;
    letter-spacing: -0.04em;
}

body.products-page .page-header-left p {
    color: var(--app-muted);
    font-size: 13px;
}

body.products-page .page-header-accent {
    width: 52px;
    height: 4px;
    margin-top: 12px;
    border-radius: 999px;
    background: linear-gradient(90deg, var(--app-accent), #e3b277);
    box-shadow: none;
}

body.products-page .page-header-actions .btn-primary {
    width: auto;
    padding: 11px 18px;
    border: 1px solid transparent;
    border-radius: 13px;
    background: linear-gradient(135deg, var(--app-accent), var(--app-accent-strong));
    box-shadow: 0 8px 18px rgba(141, 78, 42, 0.18);
    color: #fff;
    font-weight: 750;
}

body.products-page .page-header-actions .btn-primary:hover {
    background: linear-gradient(135deg, var(--app-accent-strong), var(--app-accent));
    box-shadow: 0 12px 24px rgba(141, 78, 42, 0.24);
}

body.products-page .products-panel {
    overflow: hidden;
    border: 1px solid var(--app-border);
    border-radius: 22px;
    background: var(--app-surface);
    box-shadow: 0 16px 38px rgba(69, 42, 24, 0.07);
}

body.products-page .products-panel > .card-header {
    min-height: 76px;
    padding: 18px 22px;
    border-bottom: 1px solid var(--app-border);
    background: var(--app-surface);
}

body.products-page .products-panel .card-header-left {
    gap: 12px;
}

body.products-page .products-panel .card-header-icon {
    display: inline-flex;
    align-items: center;
    justify-content: center;
    width: 40px;
    height: 40px;
    flex: 0 0 40px;
    border-radius: 13px;
    background: var(--app-accent-soft);
    color: var(--app-accent-strong);
}

body.products-page .products-panel .card-header-icon svg {
    width: 18px;
    height: 18px;
}

body.products-page .products-panel .card-header h2 {
    margin: 0;
    color: var(--app-text);
    font-family: 'Plus Jakarta Sans', sans-serif;
    font-size: 16px;
    font-weight: 800;
}

body.products-page .products-panel .card-body {
    padding: 22px;
}

body.products-page .menu-grid {
    grid-template-columns: repeat(auto-fill, minmax(min(100%, 230px), 1fr));
    gap: 18px;
}

body.products-page .menu-card {
    overflow: hidden;
    min-width: 0;
    border: 1px solid var(--app-border);
    border-radius: 20px;
    background: var(--app-surface);
    box-shadow: 0 8px 22px rgba(69, 42, 24, 0.045);
    transition: transform 180ms ease, border-color 180ms ease, box-shadow 180ms ease;
}

body.products-page .menu-card:hover {
    transform: translateY(-4px);
    border-color: var(--app-border-strong);
    box-shadow: 0 16px 34px rgba(69, 42, 24, 0.12);
}

body.products-page .menu-card-image {
    isolation: isolate;
    display: grid;
    place-items: center;
    height: clamp(190px, 19vw, 238px);
    margin: 10px 10px 0;
    overflow: hidden;
    border: 1px solid rgba(139, 105, 78, 0.08);
    border-radius: 16px;
    background:
        radial-gradient(circle at 50% 46%, rgba(255, 255, 255, 0.96) 0 35%, transparent 36%),
        radial-gradient(circle at 16% 18%, rgba(226, 178, 119, 0.24) 0 3px, transparent 4px),
        radial-gradient(circle at 85% 78%, rgba(125, 161, 132, 0.2) 0 4px, transparent 5px),
        linear-gradient(145deg, #fff8ef, #f3e7d8);
}

body.products-page .menu-card-image::before {
    position: absolute;
    z-index: -1;
    width: 66%;
    aspect-ratio: 1;
    border: 1px dashed rgba(159, 108, 72, 0.19);
    border-radius: 50%;
    content: "";
}

body.products-page .menu-card-image::after {
    position: absolute;
    z-index: 1;
    top: 14px;
    right: 16px;
    width: 10px;
    height: 14px;
    border: 1px solid rgba(137, 84, 51, 0.32);
    border-radius: 50%;
    background: rgba(201, 123, 80, 0.22);
    content: "";
    transform: rotate(35deg);
    pointer-events: none;
}

body.products-page .menu-card-image img {
    width: 100%;
    height: 100%;
    padding: 12px;
    object-fit: contain;
    filter: drop-shadow(0 10px 10px rgba(76, 48, 30, 0.16));
    transition: transform 220ms ease, filter 220ms ease;
}

body.products-page .menu-card:hover .menu-card-image img {
    transform: scale(1.035) rotate(-1deg);
    filter: drop-shadow(0 14px 12px rgba(76, 48, 30, 0.2));
}

body.products-page .menu-unavailable-badge {
    top: 12px;
    left: 12px;
    border: 1px solid rgba(255, 255, 255, 0.35);
    border-radius: 999px;
    background: rgba(57, 42, 33, 0.82);
    backdrop-filter: blur(8px);
}

body.products-page .menu-card-info {
    gap: 9px;
    padding: 15px 16px 12px;
}

body.products-page .menu-card-header {
    align-items: flex-start;
    gap: 10px;
    margin: 0;
}

body.products-page .menu-card-title {
    min-width: 0;
    color: var(--app-text);
    font-family: 'Plus Jakarta Sans', sans-serif;
    font-size: 14px;
    font-weight: 800;
    line-height: 1.4;
}

body.products-page .menu-card-price {
    flex: 0 0 auto;
    color: var(--app-accent-strong);
    font-family: 'Plus Jakarta Sans', sans-serif;
    font-size: 14px;
    font-weight: 800;
}

body.products-page .menu-card-description {
    display: -webkit-box;
    min-height: 32px;
    margin: 0;
    overflow: hidden;
    color: var(--app-muted);
    font-size: 11px;
    line-height: 1.5;
    -webkit-box-orient: vertical;
    -webkit-line-clamp: 2;
}

body.products-page .menu-card-meta {
    margin-top: auto;
}

body.products-page .menu-category {
    padding: 5px 9px;
    border: 1px solid var(--app-border);
    border-radius: 999px;
    background: var(--app-surface-soft);
    color: var(--app-text-soft);
    font-size: 9px;
    letter-spacing: 0.04em;
}

body.products-page .menu-card-actions {
    gap: 8px;
    padding: 10px 14px 12px;
    border-color: var(--app-border);
}

body.products-page .menu-card-actions .btn-icon {
    width: 34px;
    height: 34px;
    border: 1px solid var(--app-border);
    border-radius: 11px;
    background: var(--app-surface-soft);
    color: var(--app-text-soft);
}

body.products-page .menu-card-actions .btn-icon svg {
    width: 16px;
    height: 16px;
}

body.products-page .menu-card-actions .btn-icon:hover {
    border-color: var(--app-accent);
    background: var(--app-accent);
    color: #fff;
    box-shadow: none;
}

body.products-page .menu-card-actions .btn-icon-danger {
    border-color: rgba(180, 75, 68, 0.18);
    background: rgba(180, 75, 68, 0.08);
    color: var(--app-danger);
}

body.products-page .menu-card-actions .btn-icon-danger:hover {
    border-color: var(--app-danger);
    background: var(--app-danger);
    color: #fff;
}

body.products-page .menu-unavailable {
    opacity: 0.78;
    filter: none;
}

body.products-page .empty-state {
    margin: 0;
    padding: 48px 20px;
    border: 1px dashed var(--app-border-strong);
    border-radius: 16px;
    color: var(--app-muted);
    text-align: center;
}

body.products-page .modal-overlay .modal {
    overflow: hidden;
    border: 1px solid var(--app-border);
    border-radius: 20px;
    background: var(--app-surface);
    color: var(--app-text);
    box-shadow: var(--app-shadow);
}

body.products-page .modal-overlay .modal-header,
body.products-page .modal-overlay .modal-footer {
    border-color: var(--app-border);
    background: var(--app-surface-soft);
}

body.products-page .modal-overlay .modal-header h2 {
    color: var(--app-text);
    font-family: 'Plus Jakarta Sans', sans-serif;
}

body.products-page .modal-overlay .modal-close {
    border-radius: 10px;
    color: var(--app-muted);
}

body.products-page .modal-overlay .modal-close:hover {
    background: var(--app-accent-soft);
    color: var(--app-accent-strong);
}

body.products-page .form-group label,
body.products-page .field-hint {
    color: var(--app-muted);
}

body.products-page .form-group input,
body.products-page .form-group select,
body.products-page .form-group textarea {
    border-color: var(--app-border);
    border-radius: 11px;
    background: var(--app-surface-soft);
    color: var(--app-text);
}

body.products-page .form-group input:focus,
body.products-page .form-group select:focus,
body.products-page .form-group textarea:focus {
    border-color: var(--app-accent);
    box-shadow: 0 0 0 3px var(--app-accent-soft);
    outline: none;
}

body.products-page .modal-overlay .modal-footer .btn-primary {
    width: auto;
    border-radius: 11px;
    background: linear-gradient(135deg, var(--app-accent), var(--app-accent-strong));
    color: #fff;
}

body.products-page .modal-overlay .modal-footer .btn-outline {
    border-color: var(--app-border-strong);
    border-radius: 11px;
    background: var(--app-surface);
    color: var(--app-text-soft);
}

body.products-page.dark-mode .app-content.dashboard-content {
    background:
        radial-gradient(circle at 5% 0%, rgba(255, 255, 255, 0.025), transparent 30%),
        radial-gradient(circle at 96% 8%, rgba(201, 123, 80, 0.06), transparent 25%),
        var(--app-bg);
}

body.products-page.dark-mode .products-panel,
body.products-page.dark-mode .menu-card {
    background: var(--app-surface);
    box-shadow: 0 12px 30px rgba(0, 0, 0, 0.18);
}

body.products-page.dark-mode .products-panel > .card-header {
    background: var(--app-surface);
}

body.products-page.dark-mode .menu-card-image {
    border-color: var(--app-border);
    background:
        radial-gradient(circle at 50% 46%, rgba(62, 45, 34, 0.92) 0 35%, transparent 36%),
        radial-gradient(circle at 16% 18%, rgba(226, 178, 119, 0.12) 0 3px, transparent 4px),
        radial-gradient(circle at 85% 78%, rgba(125, 161, 132, 0.13) 0 4px, transparent 5px),
        linear-gradient(145deg, #30251d, #241c17);
}

body.products-page.dark-mode .menu-card-image::before {
    border-color: rgba(231, 205, 177, 0.16);
}

body.products-page.dark-mode .menu-card-image::after {
    border-color: rgba(239, 177, 132, 0.38);
    background: rgba(213, 139, 88, 0.22);
}

body.products-page.dark-mode .menu-card-image img {
    filter: drop-shadow(0 10px 12px rgba(0, 0, 0, 0.38));
}

body.products-page.dark-mode .menu-card:hover .menu-card-image img {
    filter: drop-shadow(0 14px 14px rgba(0, 0, 0, 0.48));
}

@media (max-width: 768px) {
    body.products-page .app-content.dashboard-content {
        padding: 20px 16px 28px;
    }

    body.products-page .page-header {
        align-items: stretch;
        margin-bottom: 18px;
    }

    body.products-page .page-header-actions,
    body.products-page .page-header-actions .btn-primary {
        width: 100% !important;
    }

    body.products-page .products-panel {
        border-radius: 18px;
    }

    body.products-page .products-panel .card-body {
        padding: 14px;
    }

    body.products-page .menu-grid {
        grid-template-columns: repeat(auto-fill, minmax(min(100%, 210px), 1fr));
        gap: 12px;
    }
}

@media (max-width: 480px) {
    body.products-page .menu-grid {
        grid-template-columns: repeat(2, minmax(0, 1fr));
        gap: 10px;
    }

    body.products-page .menu-card-image {
        height: 150px;
        margin: 7px 7px 0;
        border-radius: 13px;
    }

    body.products-page .menu-card-image img {
        padding: 7px;
    }

    body.products-page .menu-card-info {
        gap: 7px;
        padding: 11px 10px 9px;
    }

    body.products-page .menu-card-header {
        flex-direction: column;
        gap: 3px;
    }

    body.products-page .menu-card-title {
        font-size: 12px;
    }

    body.products-page .menu-card-price {
        font-size: 12px;
    }

    body.products-page .menu-card-description {
        font-size: 10px;
    }

    body.products-page .menu-card-actions {
        padding: 8px 10px 10px;
    }

    body.products-page .modal-overlay {
        align-items: flex-end;
        padding: 10px;
    }

    body.products-page .modal-overlay .modal {
        max-height: calc(100dvh - 20px);
        border-radius: 20px;
    }

    body.products-page .form-grid {
        grid-template-columns: minmax(0, 1fr);
    }
}

@media (prefers-reduced-motion: reduce) {
    body.products-page .menu-card,
    body.products-page .menu-card-image img {
        transition: none;
    }
}
</style>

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

<div class="card card-full products-panel">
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
                            <img src="<?= htmlspecialchars($img) ?>" alt="<?= htmlspecialchars($p['name']) ?>" loading="lazy" decoding="async">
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
