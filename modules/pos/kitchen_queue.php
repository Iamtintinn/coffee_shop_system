<?php
require_once __DIR__ . '/../../config/session.php';
require_once __DIR__ . '/../../config/constants.php';
require_once __DIR__ . '/../../config/database.php';
require_once __DIR__ . '/../../includes/functions.php';
require_once __DIR__ . '/../../includes/auth.php';
require_once __DIR__ . '/../../includes/order_queue.php';
requireLogin();

if ($_SERVER['REQUEST_METHOD'] === 'GET' && isset($_GET['action']) && $_GET['action'] === 'get_kitchen_orders') {
    header('Content-Type: application/json');
    try {
        $stmt = $pdo->query("
            SELECT o.order_id, o.order_number, o.kitchen_queue_number, o.customer_name, o.total_amount, o.status, o.created_at, o.updated_at,
                   u.full_name AS cashier_name,
                   t.receipt_number, t.payment_method
            FROM orders o
            LEFT JOIN users u ON o.user_id = u.user_id
            LEFT JOIN transactions t ON o.order_id = t.order_id
            WHERE o.status IN ('pending', 'preparing', 'ready')
              AND t.payment_status = 'paid'
            ORDER BY o.created_at ASC
        ");
        $orders = $stmt->fetchAll();

        foreach ($orders as &$order) {
            $stmt = $pdo->prepare("SELECT * FROM order_items WHERE order_id = ?");
            $stmt->execute([$order['order_id']]);
            $items = $stmt->fetchAll();

            foreach ($items as &$item) {
                $stmt = $pdo->prepare("SELECT * FROM order_addons WHERE order_item_id = ?");
                $stmt->execute([$item['order_item_id']]);
                $item['addons'] = $stmt->fetchAll();
            }

            $order['items'] = $items;
        }
        unset($order, $item);

        echo json_encode(['success' => true, 'orders' => $orders]);
    } catch (Exception $e) {
        echo json_encode(['success' => false, 'error' => $e->getMessage()]);
    }
    exit;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_GET['action']) && $_GET['action'] === 'update_status') {
    header('Content-Type: application/json');
    try {
        $data = json_decode(file_get_contents('php://input'), true);
        $orderId = (int)($data['order_id'] ?? 0);
        $status = $data['status'] ?? '';
        $allowed = ['pending', 'preparing', 'ready', 'completed'];
        if (!$orderId || !in_array($status, $allowed)) {
            throw new Exception('Invalid parameters');
        }
        $pdo->beginTransaction();
        $orderLock = $pdo->prepare("SELECT order_id FROM orders WHERE order_id = ? FOR UPDATE");
        $orderLock->execute([$orderId]);
        if (!$orderLock->fetchColumn()) {
            throw new DomainException('Order not found.');
        }
        assignKitchenQueueNumber($pdo, $orderId);
        $stmt = $pdo->prepare("UPDATE orders SET status = ? WHERE order_id = ?");
        $stmt->execute([$status, $orderId]);
        $pdo->commit();
        echo json_encode(['success' => true]);
    } catch (DomainException $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        http_response_code(409);
        echo json_encode(['success' => false, 'error' => $e->getMessage()]);
    } catch (Exception $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        echo json_encode(['success' => false, 'error' => $e->getMessage()]);
    }
    exit;
}

if ($_SERVER['REQUEST_METHOD'] === 'GET' && isset($_GET['action']) && $_GET['action'] === 'get_order_history') {
    header('Content-Type: application/json');
    try {
        $stmt = $pdo->query("
            SELECT o.order_id, o.order_number, o.kitchen_queue_number, o.customer_name, o.total_amount, o.status, o.created_at,
                   u.full_name AS cashier_name,
                   t.receipt_number, t.payment_method, t.discount_type, t.discount_amount
            FROM orders o
            LEFT JOIN users u ON o.user_id = u.user_id
            LEFT JOIN transactions t ON o.order_id = t.order_id
            WHERE o.status = 'completed'
              AND t.payment_status = 'paid'
            ORDER BY o.created_at DESC
            LIMIT 100
        ");
        $orders = $stmt->fetchAll();

        foreach ($orders as &$order) {
            $stmt = $pdo->prepare("SELECT * FROM order_items WHERE order_id = ?");
            $stmt->execute([$order['order_id']]);
            $items = $stmt->fetchAll();

            foreach ($items as &$item) {
                $stmt = $pdo->prepare("SELECT * FROM order_addons WHERE order_item_id = ?");
                $stmt->execute([$item['order_item_id']]);
                $item['addons'] = $stmt->fetchAll();
            }

            $order['items'] = $items;
        }
        unset($order, $item);

        echo json_encode(['success' => true, 'orders' => $orders]);
    } catch (Exception $e) {
        echo json_encode(['success' => false, 'error' => $e->getMessage()]);
    }
    exit;
}

$page_title = 'Kitchen Queue';
$body_class = 'kitchen-queue-page';
require_once __DIR__ . '/../../includes/dashboard_header.php';
?>
<link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.2/dist/css/bootstrap.min.css" rel="stylesheet">
<link href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.css" rel="stylesheet">

<style>
:root {
    --kq-bg: #1a0f0a;
    --kq-card-bg: #2c1810;
    --kq-border: rgba(255,255,255,0.06);
    --kq-text: #f5f0eb;
    --kq-muted: rgba(255,255,255,0.4);
    --kq-gold: #c8a96e;
    --kq-gold-light: rgba(200,169,110,0.15);
    --kq-pending: #f1c40f;
    --kq-preparing: #3498db;
    --kq-ready: #2ecc71;
}

* { box-sizing: border-box; }

html, body {
    height: 100%;
    margin: 0;
    font-family: 'Inter', sans-serif;
    background: var(--kq-bg);
    color: var(--kq-text);
}

.kq-header {
    background: linear-gradient(135deg, #2c1810, #3e2723);
    border-bottom: 1px solid rgba(255,255,255,0.06);
    padding: 16px 24px;
    display: flex;
    align-items: center;
    justify-content: space-between;
    position: sticky;
    top: 0;
    z-index: 100;
}
.kq-header-left {
    display: flex;
    align-items: center;
    gap: 14px;
}
.kq-header-left .kq-logo {
    width: 40px;
    height: 40px;
    background: var(--kq-gold);
    border-radius: 10px;
    display: flex;
    align-items: center;
    justify-content: center;
    color: #1a0f0a;
    font-size: 20px;
}
.kq-header-left h1 {
    font-family: 'Playfair Display', serif;
    font-size: 20px;
    font-weight: 700;
    color: var(--kq-text);
    margin: 0;
}
.kq-header-left .kq-sub {
    font-size: 11px;
    color: var(--kq-muted);
    margin: 0;
}
.kq-header-center {
    text-align: center;
}
.kq-header-center h2 {
    font-size: 22px;
    font-weight: 700;
    color: var(--kq-gold);
    margin: 0;
    letter-spacing: 1px;
}
.kq-header-center .kq-count {
    font-size: 12px;
    color: var(--kq-muted);
}
.kq-header-right {
    display: flex;
    align-items: center;
    gap: 10px;
}
.kq-header-right .kq-clock {
    font-size: 14px;
    font-weight: 600;
    color: var(--kq-muted);
    font-variant-numeric: tabular-nums;
}
.kq-back-btn {
    display: inline-flex;
    align-items: center;
    gap: 6px;
    padding: 8px 16px;
    border-radius: 8px;
    background: rgba(255,255,255,0.06);
    color: var(--kq-muted);
    text-decoration: none;
    font-size: 12px;
    font-weight: 500;
    transition: all 0.15s;
}
.kq-back-btn:hover {
    background: rgba(255,255,255,0.1);
    color: var(--kq-text);
}

.kq-container {
    max-width: 1600px;
    margin: 0 auto;
    padding: 20px 24px;
}

.kq-grid {
    display: grid;
    grid-template-columns: repeat(auto-fill, minmax(340px, 1fr));
    gap: 16px;
}

.kq-card {
    background: var(--kq-card-bg);
    border: 1px solid var(--kq-border);
    border-radius: 14px;
    padding: 20px;
    transition: all 0.15s;
    display: flex;
    flex-direction: column;
}
.kq-card:hover {
    border-color: rgba(200,169,110,0.2);
}
.kq-card-header {
    display: flex;
    justify-content: space-between;
    align-items: flex-start;
    margin-bottom: 10px;
}
.kq-order-num {
    font-size: 48px;
    font-weight: 900;
    color: var(--kq-gold);
    line-height: 1;
    letter-spacing: 1px;
}
.kq-receipt {
    font-size: 11px;
    color: var(--kq-muted);
    background: rgba(255,255,255,0.04);
    padding: 3px 10px;
    border-radius: 6px;
    font-weight: 500;
}
.kq-meta {
    display: flex;
    flex-wrap: wrap;
    gap: 6px 16px;
    margin-bottom: 12px;
    font-size: 12px;
    color: var(--kq-muted);
}
.kq-meta i {
    margin-right: 4px;
    color: rgba(255,255,255,0.2);
}
.kq-meta strong {
    color: rgba(255,255,255,0.6);
    font-weight: 600;
}
.kq-items {
    flex: 1;
    margin-bottom: 12px;
}
.kq-item {
    padding: 8px 0;
    border-bottom: 1px solid rgba(255,255,255,0.04);
}
.kq-item:last-child {
    border-bottom: none;
}
.kq-item-name {
    font-size: 16px;
    font-weight: 600;
    color: var(--kq-text);
}
.kq-item-qty {
    display: inline-flex;
    align-items: center;
    justify-content: center;
    min-width: 26px;
    height: 26px;
    padding: 0 6px;
    border-radius: 6px;
    background: var(--kq-gold-light);
    color: var(--kq-gold);
    font-size: 13px;
    font-weight: 700;
    margin-right: 8px;
}
.kq-item-cust {
    display: flex;
    flex-wrap: wrap;
    gap: 4px;
    margin-top: 4px;
    margin-left: 34px;
}
.kq-cust-tag {
    display: inline-block;
    padding: 2px 8px;
    border-radius: 5px;
    background: rgba(255,255,255,0.04);
    color: rgba(255,255,255,0.5);
    font-size: 12px;
    font-weight: 500;
}
.kq-addon-tag {
    display: inline-block;
    padding: 2px 8px;
    border-radius: 5px;
    background: rgba(200,169,110,0.08);
    color: var(--kq-gold);
    font-size: 12px;
    font-weight: 500;
}
.kq-card-footer {
    display: flex;
    justify-content: space-between;
    align-items: center;
    padding-top: 12px;
    border-top: 1px solid rgba(255,255,255,0.06);
}
.kq-total {
    font-size: 22px;
    font-weight: 800;
    color: var(--kq-gold);
}
.kq-status-group {
    display: flex;
    gap: 6px;
    align-items: center;
}
.kq-status-btn {
    padding: 6px 14px;
    border-radius: 8px;
    border: none;
    font-size: 12px;
    font-weight: 600;
    font-family: 'Inter', sans-serif;
    text-transform: uppercase;
    letter-spacing: 0.5px;
    cursor: pointer;
    transition: all 0.15s;
    background: rgba(255,255,255,0.04);
    color: var(--kq-muted);
}
.kq-status-btn:hover {
    background: rgba(255,255,255,0.08);
}
.kq-status-btn.active {
    cursor: default;
}
.kq-status-btn.active.pending {
    background: rgba(241,196,15,0.15);
    color: #f1c40f;
}
.kq-status-btn.active.preparing {
    background: rgba(52,152,219,0.15);
    color: #3498db;
}
.kq-status-btn.active.ready {
    background: rgba(46,204,113,0.15);
    color: #2ecc71;
}
.kq-status-btn.next {
    background: var(--kq-gold-light);
    color: var(--kq-gold);
}
.kq-status-btn.next:hover {
    background: rgba(200,169,110,0.25);
}

.kq-empty {
    grid-column: 1 / -1;
    text-align: center;
    padding: 80px 20px;
    color: var(--kq-muted);
}
.kq-empty i {
    font-size: 56px;
    display: block;
    margin-bottom: 16px;
    color: rgba(255,255,255,0.06);
}
.kq-empty h3 {
    font-size: 20px;
    color: rgba(255,255,255,0.3);
    margin-bottom: 6px;
}
.kq-empty p {
    font-size: 14px;
    color: rgba(255,255,255,0.15);
}

@media (max-width: 768px) {
    .kq-header {
        flex-direction: column;
        gap: 8px;
        padding: 12px 16px;
    }
    .kq-header-left h1 { font-size: 16px; }
    .kq-header-center h2 { font-size: 18px; }
    .kq-grid {
        grid-template-columns: 1fr;
    }
    .kq-order-num {
        font-size: 28px;
    }
    .kq-card {
        padding: 14px;
    }
}
.kq-modal-content {
    background: #2c1810;
    color: #f5f0eb;
    border: 1px solid rgba(255,255,255,0.06);
    border-radius: 14px;
}
.kq-modal-content .modal-header {
    border-bottom: 1px solid rgba(255,255,255,0.06);
    padding: 16px 20px;
}
.kq-modal-content .modal-title {
    font-size: 16px;
    font-weight: 700;
    color: var(--kq-gold);
}
.kq-modal-content .modal-body {
    padding: 16px 20px;
}
.kq-modal-content .btn-close-white {
    opacity: 0.5;
}
.hist-item {
    padding: 8px 0;
    border-bottom: 1px solid rgba(255,255,255,0.04);
}
.hist-item:last-child {
    border-bottom: none;
}
.hist-item-name {
    font-size: 13px;
    font-weight: 600;
}
.hist-item-qty {
    color: var(--kq-gold);
    font-weight: 700;
}
.hist-item-cust {
    font-size: 11px;
    color: rgba(255,255,255,0.45);
    margin-left: 8px;
    margin-top: 2px;
}
.hist-addon-tag {
    display: inline-block;
    padding: 1px 6px;
    border-radius: 4px;
    background: rgba(200,169,110,0.1);
    color: var(--kq-gold);
    font-size: 10px;
    font-weight: 500;
    margin-right: 4px;
}

body.kitchen-queue-page {
    --kq-bg: var(--app-bg);
    --kq-card-bg: var(--app-surface);
    --kq-border: var(--app-border);
    --kq-text: var(--app-text);
    --kq-muted: var(--app-muted);
    --kq-gold: var(--app-accent);
    --kq-gold-light: var(--app-accent-soft);
    height: auto;
    min-height: 100vh;
    background: var(--app-bg);
    color: var(--app-text);
    font-family: 'Plus Jakarta Sans', sans-serif;
}

body.kitchen-queue-page.dark-mode {
    --kq-pending: #e7bd53;
    --kq-preparing: #75b7e5;
    --kq-ready: #79c99a;
}

body.kitchen-queue-page .app-shell-main {
    min-height: 100vh;
}

body.kitchen-queue-page .app-content.dashboard-content {
    padding: 24px 28px 36px;
}

body.kitchen-queue-page .kq-header {
    position: static;
    display: grid;
    grid-template-columns: minmax(0, 1fr) auto minmax(0, 1fr);
    gap: 20px;
    padding: 20px 24px;
    border: 1px solid var(--app-border);
    border-radius: 20px;
    background: var(--app-surface);
    box-shadow: var(--app-shadow);
}

body.kitchen-queue-page .kq-header-left .kq-logo {
    flex: 0 0 44px;
    width: 44px;
    height: 44px;
    border-radius: 14px;
    background: var(--app-accent-soft);
    color: var(--app-accent-strong);
}

body.kitchen-queue-page .kq-header-left h1 {
    color: var(--app-text);
    font-family: 'Plus Jakarta Sans', sans-serif;
    font-size: 15px;
    font-weight: 800;
}

body.kitchen-queue-page .kq-header-left .kq-sub,
body.kitchen-queue-page .kq-header-center .kq-count,
body.kitchen-queue-page .kq-header-right .kq-clock {
    color: var(--app-muted);
}

body.kitchen-queue-page .kq-header-center h2 {
    color: var(--app-text);
    font-size: 19px;
    letter-spacing: -0.02em;
}

body.kitchen-queue-page .kq-header-right {
    justify-content: flex-end;
    flex-wrap: wrap;
}

body.kitchen-queue-page .kq-back-btn {
    border: 1px solid var(--app-border);
    border-radius: 11px;
    background: var(--app-surface-soft);
    color: var(--app-text-soft);
    font-size: 12px;
    font-weight: 700;
}

body.kitchen-queue-page .kq-back-btn:hover {
    border-color: var(--app-border-strong);
    background: var(--app-accent-soft);
    color: var(--app-accent-strong);
}

body.kitchen-queue-page .kq-container {
    max-width: none;
    padding: 20px 0 0;
}

body.kitchen-queue-page .kq-grid {
    grid-template-columns: repeat(auto-fill, minmax(min(100%, 320px), 1fr));
    gap: 18px;
}

body.kitchen-queue-page .kq-card {
    min-width: 0;
    padding: 20px;
    border-color: var(--app-border);
    border-radius: 18px;
    background: var(--app-surface);
    box-shadow: 0 10px 26px rgba(69, 42, 24, 0.06);
}

body.kitchen-queue-page .kq-card:hover {
    border-color: var(--app-border-strong);
    box-shadow: var(--app-shadow);
}

body.kitchen-queue-page .kq-order-num {
    color: var(--app-accent-strong);
    font-size: 40px;
}

body.kitchen-queue-page .kq-receipt,
body.kitchen-queue-page .kq-cust-tag {
    border: 1px solid var(--app-border);
    background: var(--app-surface-soft);
    color: var(--app-muted);
}

body.kitchen-queue-page .kq-meta,
body.kitchen-queue-page .kq-meta strong {
    color: var(--app-text-soft);
}

body.kitchen-queue-page .kq-meta i {
    color: var(--app-accent);
}

body.kitchen-queue-page .kq-item {
    border-color: var(--app-border);
}

body.kitchen-queue-page .kq-item-name {
    color: var(--app-text);
}

body.kitchen-queue-page .kq-item-qty,
body.kitchen-queue-page .kq-addon-tag {
    background: var(--app-accent-soft);
    color: var(--app-accent-strong);
}

body.kitchen-queue-page .kq-card-footer {
    border-color: var(--app-border);
}

body.kitchen-queue-page .kq-total {
    color: var(--app-accent-strong);
}

body.kitchen-queue-page .kq-status-btn {
    font-family: 'Plus Jakarta Sans', sans-serif;
}

body.kitchen-queue-page .kq-empty {
    padding: 72px 20px;
    border: 1px dashed var(--app-border-strong);
    border-radius: 18px;
    background: var(--app-surface);
}

body.kitchen-queue-page .kq-empty i {
    color: var(--app-accent);
}

body.kitchen-queue-page .kq-empty h3,
body.kitchen-queue-page .kq-empty p {
    color: var(--app-muted);
}

body.kitchen-queue-page .kq-modal-content {
    border-color: var(--app-border);
    border-radius: 18px;
    background: var(--app-surface);
    color: var(--app-text);
    box-shadow: var(--app-shadow);
}

body.kitchen-queue-page .kq-modal-content .modal-header {
    border-color: var(--app-border);
}

body.kitchen-queue-page .kq-modal-content .modal-title {
    color: var(--app-text);
}

body.kitchen-queue-page .kq-modal-content .btn-close-white {
    filter: none;
    opacity: 0.7;
}

body.kitchen-queue-page.dark-mode .kq-modal-content .btn-close-white {
    filter: invert(1) grayscale(100%) brightness(200%);
}

body.kitchen-queue-page .hist-item {
    border-color: var(--app-border);
}

body.kitchen-queue-page .hist-item-cust {
    color: var(--app-muted);
}

body.kitchen-queue-page .hist-addon-tag {
    background: var(--app-accent-soft);
    color: var(--app-accent-strong);
}

.kq-history-card {
    margin-bottom: 10px;
    padding: 14px;
    border: 1px solid var(--app-border);
    border-radius: 12px;
    background: var(--app-surface-soft);
}

.kq-history-receipt,
.kq-history-meta {
    color: var(--app-muted);
}

.kq-history-meta {
    display: flex;
    flex-wrap: wrap;
    gap: 12px;
    margin-bottom: 8px;
    font-size: 11px;
}

.kq-history-items,
.kq-history-footer {
    border-color: var(--app-border) !important;
}

.kq-history-empty {
    padding: 40px;
    color: var(--app-muted);
    text-align: center;
}

body.kitchen-queue-page .kq-toolbar,
body.kitchen-queue-page .kq-history-toolbar {
    display: flex;
    flex-wrap: wrap;
    align-items: center;
    gap: 12px;
}

body.kitchen-queue-page .kq-toolbar {
    margin-bottom: 18px;
    padding: 14px 16px;
    border: 1px solid var(--app-border);
    border-radius: 16px;
    background: var(--app-surface);
    box-shadow: 0 8px 20px rgba(69, 42, 24, 0.04);
}

body.kitchen-queue-page .kq-history-toolbar {
    padding: 12px 16px;
    border-bottom: 1px solid var(--app-border);
    background: var(--app-surface-soft);
}

body.kitchen-queue-page .kq-search-box {
    position: relative;
    flex: 1 1 260px;
    min-width: 0;
}

body.kitchen-queue-page .kq-search-box > i {
    position: absolute;
    top: 50%;
    left: 12px;
    transform: translateY(-50%);
    color: var(--app-muted);
    font-size: 13px;
    pointer-events: none;
}

body.kitchen-queue-page .kq-search-input {
    width: 100%;
    height: 38px;
    padding: 0 34px 0 34px;
    border: 1px solid var(--app-border);
    border-radius: 10px;
    background: var(--app-surface-soft);
    color: var(--app-text);
    font-family: 'Plus Jakarta Sans', sans-serif;
    font-size: 12.5px;
    font-weight: 600;
    outline: none;
    transition: border-color 0.16s ease, box-shadow 0.16s ease;
}

body.kitchen-queue-page .kq-history-toolbar .kq-search-input,
body.kitchen-queue-page .kq-history-toolbar .kq-sort-select {
    background: var(--app-surface);
}

body.kitchen-queue-page .kq-search-input::placeholder {
    color: var(--app-muted);
    font-weight: 500;
}

body.kitchen-queue-page .kq-search-input:focus,
body.kitchen-queue-page .kq-sort-select:focus {
    border-color: var(--app-accent);
    box-shadow: 0 0 0 3px rgba(169, 107, 67, 0.14);
}

body.kitchen-queue-page .kq-search-clear {
    position: absolute;
    top: 50%;
    right: 6px;
    display: inline-flex;
    align-items: center;
    justify-content: center;
    width: 26px;
    height: 26px;
    padding: 0;
    border: 0;
    border-radius: 7px;
    background: transparent;
    color: var(--app-muted);
    transform: translateY(-50%);
    cursor: pointer;
}

body.kitchen-queue-page .kq-search-clear:hover {
    background: var(--app-accent-soft);
    color: var(--app-accent-strong);
}

body.kitchen-queue-page .kq-sort-wrap {
    display: inline-flex;
    align-items: center;
    gap: 8px;
    flex: 0 0 auto;
}

body.kitchen-queue-page .kq-sort-label {
    color: var(--app-muted);
    font-size: 11px;
    font-weight: 700;
    letter-spacing: 0.04em;
    text-transform: uppercase;
    white-space: nowrap;
}

body.kitchen-queue-page .kq-sort-select {
    height: 38px;
    padding: 0 12px;
    border: 1px solid var(--app-border);
    border-radius: 10px;
    background: var(--app-surface-soft);
    color: var(--app-text);
    font-family: 'Plus Jakarta Sans', sans-serif;
    font-size: 12.5px;
    font-weight: 600;
    outline: none;
    cursor: pointer;
}

body.kitchen-queue-page .kq-filter-meta {
    margin-left: auto;
    color: var(--app-muted);
    font-size: 11.5px;
    font-weight: 600;
    white-space: nowrap;
}

@media (max-width: 768px) {
    body.kitchen-queue-page .kq-toolbar,
    body.kitchen-queue-page .kq-history-toolbar {
        align-items: stretch;
    }

    body.kitchen-queue-page .kq-sort-wrap {
        width: 100%;
    }

    body.kitchen-queue-page .kq-sort-select {
        flex: 1;
        min-width: 0;
    }

    body.kitchen-queue-page .kq-filter-meta {
        margin-left: 0;
    }
    body.kitchen-queue-page .app-content.dashboard-content {
        padding: 16px;
    }

    body.kitchen-queue-page .kq-header {
        grid-template-columns: 1fr;
        justify-items: start;
        gap: 14px;
        padding: 18px;
    }

    body.kitchen-queue-page .kq-header-center {
        text-align: left;
    }

    body.kitchen-queue-page .kq-header-right {
        justify-content: flex-start;
        width: 100%;
    }

    body.kitchen-queue-page .kq-container {
        padding-top: 16px;
    }
}

/* ── Delay alert styling ── */
.kq-delay-banner {
    display: flex;
    align-items: center;
    gap: 10px;
    margin-bottom: 14px;
    padding: 12px 16px;
    border-radius: 12px;
    background: rgba(231, 76, 60, 0.14);
    border: 1px solid rgba(231, 76, 60, 0.5);
    color: #ff8f80;
    font-size: 13px;
    font-weight: 600;
    animation: kqDelayPulse 2s ease-in-out infinite;
}
.kq-delay-banner[hidden] { display: none !important; }
.kq-delay-banner i { font-size: 18px; color: #ff6b5a; }
.kq-delay-banner strong { color: #fff; }
@keyframes kqDelayPulse {
    0%, 100% { box-shadow: 0 0 0 0 rgba(231, 76, 60, 0); }
    50% { box-shadow: 0 0 0 4px rgba(231, 76, 60, 0.12); }
}
.kq-card-delayed {
    border-color: rgba(231, 76, 60, 0.7) !important;
    box-shadow: 0 0 0 1px rgba(231, 76, 60, 0.5), 0 12px 30px -12px rgba(231, 76, 60, 0.5) !important;
}
.kq-delay-badge {
    margin-left: auto;
    display: inline-flex;
    align-items: center;
    gap: 5px;
    padding: 3px 9px;
    border-radius: 999px;
    background: rgba(231, 76, 60, 0.2);
    color: #ff8f80;
    font-size: 10px;
    font-weight: 800;
    text-transform: uppercase;
    letter-spacing: 0.5px;
    white-space: nowrap;
}
.kq-delay-elapsed {
    display: inline-flex;
    align-items: center;
    gap: 5px;
    color: #ff8f80;
    font-weight: 700;
    white-space: nowrap;
}
</style>

<div class="kq-header">
    <div class="kq-header-left">
        <div class="kq-logo"><i class="bi bi-cup-hot-fill"></i></div>
        <div>
            <h1>Brew & Bean</h1>
            <p class="kq-sub">Brewing Excellence</p>
        </div>
    </div>
    <div class="kq-header-center">
        <h2><i class="bi bi-clipboard-check me-2"></i>Kitchen Queue</h2>
        <div class="kq-count"><span id="kqCount">0</span> order(s) waiting</div>
    </div>
    <div class="kq-header-right">
        <span class="kq-clock" id="kqClock"></span>
        <button class="kq-back-btn" onclick="openOrderHistory()"><i class="bi bi-clock-history me-1"></i>Order History</button>
        <a href="<?= BASE_URL ?>/modules/dashboard/dashboard.php" class="kq-back-btn"><i class="bi bi-arrow-left"></i>Dashboard</a>
    </div>
</div>

<div class="kq-container">
    <div class="kq-delay-banner" id="kqDelayBanner" role="alert" aria-live="assertive" hidden>
        <i class="bi bi-exclamation-triangle-fill" aria-hidden="true"></i>
        <span id="kqDelayText"></span>
    </div>
    <div class="kq-toolbar" role="search" aria-label="Search and sort kitchen queue">
        <div class="kq-search-box">
            <i class="bi bi-search" aria-hidden="true"></i>
            <input type="search" class="kq-search-input" id="kqSearch" placeholder="Search queue #, order #, receipt, customer, item, or add-on..." aria-label="Search kitchen queue">
            <button type="button" class="kq-search-clear" id="kqSearchClear" aria-label="Clear queue search" hidden><i class="bi bi-x-lg"></i></button>
        </div>
        <div class="kq-sort-wrap">
            <label class="kq-sort-label" for="kqSort">Sort</label>
            <select class="kq-sort-select" id="kqSort" aria-label="Sort kitchen queue">
                <option value="oldest">Oldest first (FIFO)</option>
                <option value="newest">Newest first</option>
                <option value="queue_asc">Queue # (Low to High)</option>
                <option value="queue_desc">Queue # (High to Low)</option>
                <option value="status_asc">Status (Pending &rarr; Ready)</option>
                <option value="total_desc">Total (High to Low)</option>
                <option value="total_asc">Total (Low to High)</option>
            </select>
        </div>
        <span class="kq-filter-meta" id="kqFilterMeta" aria-live="polite"></span>
    </div>
    <div class="kq-grid" id="kqGrid"></div>
</div>

<div class="modal fade" id="orderHistoryModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-dialog-scrollable modal-lg">
        <div class="modal-content kq-modal-content">
            <div class="modal-header">
                <h5 class="modal-title"><i class="bi bi-clock-history me-2"></i>Order History</h5>
                <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal"></button>
            </div>
            <div class="kq-history-toolbar" role="search" aria-label="Search and sort order history">
                <div class="kq-search-box">
                    <i class="bi bi-search" aria-hidden="true"></i>
                    <input type="search" class="kq-search-input" id="historySearch" placeholder="Search queue #, order #, receipt, customer, cashier, item..." aria-label="Search order history">
                    <button type="button" class="kq-search-clear" id="historySearchClear" aria-label="Clear order history search" hidden><i class="bi bi-x-lg"></i></button>
                </div>
                <div class="kq-sort-wrap">
                    <label class="kq-sort-label" for="historySort">Sort</label>
                    <select class="kq-sort-select" id="historySort" aria-label="Sort order history">
                        <option value="newest">Newest first</option>
                        <option value="oldest">Oldest first</option>
                        <option value="queue_asc">Queue # (Low to High)</option>
                        <option value="queue_desc">Queue # (High to Low)</option>
                        <option value="total_desc">Total (High to Low)</option>
                        <option value="total_asc">Total (Low to High)</option>
                        <option value="customer_asc">Customer (A–Z)</option>
                    </select>
                </div>
                <span class="kq-filter-meta" id="historyFilterMeta" aria-live="polite"></span>
            </div>
            <div class="modal-body" id="orderHistoryBody"></div>
        </div>
    </div>
</div>

<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.2/dist/js/bootstrap.bundle.min.js"></script>
<script>
const statusLabels = { pending: 'Pending', preparing: 'Preparing', ready: 'Ready for Pickup', completed: 'Completed' };
const nextStatus = { pending: 'preparing', preparing: 'ready', ready: 'completed' };
const statusRank = { pending: 0, preparing: 1, ready: 2, completed: 3 };
let kitchenOrdersCache = [];
let orderHistoryCache = [];

/* ── Automatic order delay alerts ── */
const DELAY_THRESHOLDS = { pending: 5 * 60 * 1000, preparing: 15 * 60 * 1000 };
const DELAY_STORAGE_KEY = 'kq_delay_alerts_v1';
let delayAlerted = {};
try { delayAlerted = JSON.parse(sessionStorage.getItem(DELAY_STORAGE_KEY) || '{}') || {}; } catch (e) { delayAlerted = {}; }
let delayAudioContext = null;

function kqParseTs(value) {
    if (!value) return 0;
    const parsed = Date.parse(String(value).replace(' ', 'T'));
    return Number.isNaN(parsed) ? 0 : parsed;
}

function kqOrderStartTs(order) {
    if (order.status === 'preparing') {
        return kqParseTs(order.updated_at || order.created_at);
    }
    return kqParseTs(order.created_at);
}

function kqDelayInfo(order) {
    const limit = DELAY_THRESHOLDS[order.status];
    if (!limit) return null;
    const start = kqOrderStartTs(order);
    if (!start) return null;
    const elapsed = Date.now() - start;
    if (elapsed < limit) return null;
    return { start: start, elapsed: elapsed, limit: limit };
}

function kqGetDelayed() {
    return kitchenOrdersCache
        .map(function (o) { return { order: o, info: kqDelayInfo(o) }; })
        .filter(function (x) { return x.info; });
}

function kqFormatElapsed(ms) {
    const totalMinutes = Math.floor(ms / 60000);
    if (totalMinutes < 1) return 'less than a minute';
    return totalMinutes + (totalMinutes === 1 ? ' minute' : ' minutes');
}

function kqSaveAlerts() {
    try { sessionStorage.setItem(DELAY_STORAGE_KEY, JSON.stringify(delayAlerted)); } catch (e) {}
}

function kqBeep() {
    try {
        delayAudioContext = delayAudioContext || new (window.AudioContext || window.webkitAudioContext)();
        if (delayAudioContext.state === 'suspended') delayAudioContext.resume();
        const osc = delayAudioContext.createOscillator();
        const gain = delayAudioContext.createGain();
        osc.connect(gain);
        gain.connect(delayAudioContext.destination);
        osc.type = 'sine';
        osc.frequency.value = 880;
        const t = delayAudioContext.currentTime;
        gain.gain.setValueAtTime(0.0001, t);
        gain.gain.exponentialRampToValueAtTime(0.25, t + 0.02);
        gain.gain.exponentialRampToValueAtTime(0.0001, t + 0.5);
        osc.start(t);
        osc.stop(t + 0.55);
    } catch (e) {}
}

function kqTriggerAlerts(delayed) {
    let hasNew = false;
    delayed.forEach(function (item) {
        const key = item.order.order_id + ':' + item.order.status;
        if (!delayAlerted[key]) {
            delayAlerted[key] = Date.now();
            hasNew = true;
        }
    });
    if (hasNew) {
        kqSaveAlerts();
        kqBeep();
    }
}

function kqEnsureDelayBadge(card) {
    let badge = card.querySelector('.kq-delay-badge');
    if (!badge) {
        badge = document.createElement('span');
        badge.className = 'kq-delay-badge';
        const header = card.querySelector('.kq-card-header');
        if (header) header.appendChild(badge);
    }
    return badge;
}

function kqEnsureElapsed(card, order) {
    let el = card.querySelector('.kq-delay-elapsed');
    if (!el) {
        el = document.createElement('span');
        el.className = 'kq-delay-elapsed';
        el.dataset.start = String(kqOrderStartTs(order));
        const meta = card.querySelector('.kq-meta');
        if (meta) meta.appendChild(el);
    }
    return el;
}

function kqUpdateBanner(delayed) {
    const banner = document.getElementById('kqDelayBanner');
    const text = document.getElementById('kqDelayText');
    if (!banner || !text) return;
    if (!delayed.length) {
        banner.hidden = true;
        text.textContent = '';
        return;
    }
    banner.hidden = false;
    const numbers = delayed.slice(0, 4).map(function (x) {
        return x.order.kitchen_queue_number || ('KQ-' + String(x.order.order_id).padStart(3, '0'));
    });
    text.innerHTML = '<strong>' + delayed.length + '</strong> delayed order' + (delayed.length === 1 ? '' : 's')
        + ' need' + (delayed.length === 1 ? 's' : '') + ' attention &middot; '
        + kqEscape(numbers.join(', ')) + (delayed.length > 4 ? '…' : '');
}

function applyDelayVisuals() {
    const delayed = kqGetDelayed();
    const map = {};
    delayed.forEach(function (x) { map[x.order.order_id] = x; });

    kitchenOrdersCache.forEach(function (o) {
        const card = document.getElementById('kqCard-' + o.order_id);
        if (!card) return;
        const item = map[o.order_id];
        if (item) {
            card.classList.add('kq-card-delayed');
            const badge = kqEnsureDelayBadge(card);
            badge.textContent = o.status === 'preparing' ? 'Delayed Preparation' : 'Unnoticed Order';
            const el = kqEnsureElapsed(card, o);
            el.dataset.start = String(item.info.start);
            el.textContent = (statusLabels[o.status] || o.status) + ' for ' + kqFormatElapsed(item.info.elapsed);
        } else {
            card.classList.remove('kq-card-delayed');
            const badge = card.querySelector('.kq-delay-badge');
            if (badge) badge.remove();
            const el = card.querySelector('.kq-delay-elapsed');
            if (el) el.remove();
        }
    });

    kqUpdateBanner(delayed);
    kqTriggerAlerts(delayed);
}

function updateDelayTick() {
    if (!kitchenOrdersCache.length) {
        kqUpdateBanner([]);
        return;
    }
    const now = Date.now();
    const delayed = [];
    kitchenOrdersCache.forEach(function (o) {
        const info = kqDelayInfo(o);
        if (!info) return;
        delayed.push({ order: o, info: info });
        const el = document.querySelector('#kqCard-' + o.order_id + ' .kq-delay-elapsed');
        if (el) {
            const start = Number(el.dataset.start || info.start);
            el.textContent = (statusLabels[o.status] || o.status) + ' for ' + kqFormatElapsed(now - start);
        }
    });
    kqUpdateBanner(delayed);
    kqTriggerAlerts(delayed);
}

function normalizeSearchQuery(value) {
    return String(value || '').toLowerCase().replace(/\s+/g, ' ').trim();
}

function getOrderTimestamp(order) {
    const raw = String(order.created_at || '').replace(' ', 'T');
    const parsed = Date.parse(raw);
    return Number.isNaN(parsed) ? (Number(order.order_id) || 0) : parsed;
}

function getQueueSortNumber(order) {
    const label = String(order.kitchen_queue_number || '');
    const match = label.match(/(\d+)/);
    return match ? parseInt(match[1], 10) : (Number(order.order_id) || 0);
}

function buildOrderSearchText(order) {
    const queueNumber = order.kitchen_queue_number || ('KQ-' + String(order.order_id).padStart(3, '0'));
    const parts = [
        queueNumber,
        '#' + (order.order_id || ''),
        order.order_number || '',
        order.order_number ? 'qr customer order' : 'pos order',
        order.receipt_number || '',
        order.customer_name || 'walk-in',
        order.cashier_name || '',
        order.payment_method || '',
        order.status || '',
        statusLabels[order.status] || ''
    ];
    (order.items || []).forEach(item => {
        parts.push(
            item.product_name || '',
            item.size || '',
            item.temperature || '',
            item.sugar_level || '',
            item.ice_level || '',
            item.instructions || ''
        );
        (item.addons || []).forEach(addon => {
            parts.push(addon.addon_name || '');
        });
    });
    return normalizeSearchQuery(parts.join(' '));
}

function filterAndSortOrders(orders, query, sortMode) {
    const normalizedQuery = normalizeSearchQuery(query);
    const filtered = normalizedQuery === ''
        ? orders.slice()
        : orders.filter(order => buildOrderSearchText(order).indexOf(normalizedQuery) !== -1);

    filtered.sort((a, b) => {
        switch (sortMode) {
            case 'newest':
                return getOrderTimestamp(b) - getOrderTimestamp(a) || (Number(b.order_id) - Number(a.order_id));
            case 'oldest':
                return getOrderTimestamp(a) - getOrderTimestamp(b) || (Number(a.order_id) - Number(b.order_id));
            case 'queue_asc':
                return getQueueSortNumber(a) - getQueueSortNumber(b) || (Number(a.order_id) - Number(b.order_id));
            case 'queue_desc':
                return getQueueSortNumber(b) - getQueueSortNumber(a) || (Number(b.order_id) - Number(a.order_id));
            case 'status_asc':
                return (statusRank[a.status] ?? 99) - (statusRank[b.status] ?? 99)
                    || getOrderTimestamp(a) - getOrderTimestamp(b);
            case 'total_desc':
                return (parseFloat(b.total_amount) || 0) - (parseFloat(a.total_amount) || 0);
            case 'total_asc':
                return (parseFloat(a.total_amount) || 0) - (parseFloat(b.total_amount) || 0);
            case 'customer_asc':
                return String(a.customer_name || 'Walk-in').localeCompare(String(b.customer_name || 'Walk-in'));
            default:
                return 0;
        }
    });
    return filtered;
}

function applyKitchenFiltersAndRender() {
    const searchInput = document.getElementById('kqSearch');
    const clearBtn = document.getElementById('kqSearchClear');
    const sortSelect = document.getElementById('kqSort');
    const filterMeta = document.getElementById('kqFilterMeta');
    const query = searchInput ? searchInput.value : '';
    const sortMode = sortSelect ? sortSelect.value : 'oldest';

    if (clearBtn) {
        clearBtn.hidden = normalizeSearchQuery(query) === '';
    }

    const filtered = filterAndSortOrders(kitchenOrdersCache, query, sortMode);
    if (filterMeta) {
        if (!kitchenOrdersCache.length) {
            filterMeta.textContent = '';
        } else if (normalizeSearchQuery(query) !== '') {
            filterMeta.textContent = 'Showing ' + filtered.length + ' of ' + kitchenOrdersCache.length + ' order(s)';
        } else {
            filterMeta.textContent = kitchenOrdersCache.length + ' order(s)';
        }
    }

    renderKitchenOrders(filtered, kitchenOrdersCache.length, normalizeSearchQuery(query) !== '');
}

function fetchKitchenOrders() {
    fetch(window.location.pathname + '?action=get_kitchen_orders')
        .then(r => r.json())
        .then(data => {
            if (!data.success) return;
            kitchenOrdersCache = Array.isArray(data.orders) ? data.orders : [];
            applyKitchenFiltersAndRender();
        })
        .catch(() => {});
}

function renderKitchenOrders(orders, totalCount = orders.length, hasSearch = false) {
    const grid = document.getElementById('kqGrid');
    document.getElementById('kqCount').textContent = totalCount;

    if (!orders.length) {
        grid.innerHTML = hasSearch && totalCount > 0
            ? '<div class="kq-empty"><i class="bi bi-search"></i><h3>No matching orders</h3><p>No waiting orders matched your search.</p></div>'
            : '<div class="kq-empty"><i class="bi bi-emoji-smile"></i><h3>All caught up!</h3><p>No orders waiting in the queue.</p></div>';
        return;
    }

    let html = '';
    orders.forEach(o => {
        const items = o.items || [];
        const total = parseFloat(o.total_amount || 0).toFixed(2);
        const status = o.status || 'pending';
        const dt = o.created_at || '';
        const rec = kqEscape(o.receipt_number || '—');
        const queueNumber = kqEscape(o.kitchen_queue_number || ('KQ-' + String(o.order_id).padStart(3, '0')));
        const onlineOrderNumber = o.order_number ? kqEscape(o.order_number) : '';
        const orderSource = onlineOrderNumber ? 'QR customer order' : 'POS order';

        let itemsHtml = '';
        items.forEach(item => {
            const qty = item.quantity || 1;
            const name = kqEscape(item.product_name || 'Product');
            const custParts = [];
            if (item.size) custParts.push(kqEscape(item.size));
            if (item.temperature) custParts.push(kqEscape(item.temperature));
            if (item.sugar_level && item.sugar_level !== 'regular') custParts.push('Sugar: ' + kqEscape(item.sugar_level));
            if (item.ice_level && item.ice_level !== 'regular') custParts.push('Ice: ' + kqEscape(item.ice_level));
            if (item.instructions) custParts.push(kqEscape(item.instructions));

            itemsHtml += '<div class="kq-item">'
                + '<div class="kq-item-name"><span class="kq-item-qty">' + qty + '</span>' + name + '</div>';
            if (custParts.length) {
                itemsHtml += '<div class="kq-item-cust">';
                custParts.forEach(c => { itemsHtml += '<span class="kq-cust-tag">' + c + '</span>'; });
                itemsHtml += '</div>';
            }
            const addons = item.addons || [];
            if (addons.length) {
                itemsHtml += '<div class="kq-item-cust">';
                addons.forEach(a => { itemsHtml += '<span class="kq-addon-tag">+' + kqEscape(a.addon_name) + '</span>'; });
                itemsHtml += '</div>';
            }
            itemsHtml += '</div>';
        });

        const next = nextStatus[status];
        let statusHtml = '';
        if (status === 'ready') {
            statusHtml = '<button class="kq-status-btn active ready">Ready <i class="bi bi-check2-circle ms-1"></i></button>'
                + '<button class="kq-status-btn next" onclick="updateKitchenStatus(' + o.order_id + ', \'completed\')"><i class="bi bi-check2-all"></i></button>';
        } else if (status === 'preparing') {
            statusHtml = '<button class="kq-status-btn active preparing"><i class="bi bi-hourglass-split me-1"></i>Preparing</button>'
                + '<button class="kq-status-btn next" onclick="updateKitchenStatus(' + o.order_id + ', \'ready\')">Ready?</button>';
        } else {
            statusHtml = '<button class="kq-status-btn active pending">Pending</button>'
                + '<button class="kq-status-btn next" onclick="updateKitchenStatus(' + o.order_id + ', \'preparing\')">Start</button>';
        }

        html += '<div class="kq-card" id="kqCard-' + o.order_id + '">'
            + '<div class="kq-card-header">'
            + '<span class="kq-order-num">' + queueNumber + '</span>'
            + '<span class="kq-receipt">' + rec + '</span>'
            + '</div>'
            + '<div class="kq-meta">'
            + '<span><i class="bi bi-receipt"></i><strong>' + orderSource + '</strong></span>'
            + (onlineOrderNumber ? '<span><i class="bi bi-globe"></i>Online Order: <strong>' + onlineOrderNumber + '</strong></span>' : '')
            + '<span><i class="bi bi-person"></i><strong>' + kqEscape(o.customer_name || 'Walk-in') + '</strong></span>'
            + '<span><i class="bi bi-person-badge"></i>' + kqEscape(o.cashier_name || 'Unknown') + '</span>'
            + '<span><i class="bi bi-clock"></i>' + kqEscape(dt) + '</span>'
            + '</div>'
            + '<div class="kq-items">' + itemsHtml + '</div>'
            + '<div class="kq-card-footer">'
            + '<span class="kq-total">₱' + total + '</span>'
            + '<div class="kq-status-group">' + statusHtml + '</div>'
            + '</div>'
            + '</div>';
    });
    grid.innerHTML = html;
    applyDelayVisuals();
}

function kqEscape(value) {
    return String(value).replace(/[&<>"']/g, character => ({
        '&': '&amp;',
        '<': '&lt;',
        '>': '&gt;',
        '"': '&quot;',
        "'": '&#39;'
    }[character]));
}

function updateKitchenStatus(orderId, status) {
    const card = document.getElementById('kqCard-' + orderId);
    if (card) card.style.opacity = '0.4';

    fetch(window.location.pathname + '?action=update_status', {
        method: 'POST',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify({ order_id: orderId, status: status })
    })
    .then(r => r.json())
    .then(data => {
        if (data.success) {
            if (status === 'completed') {
                setTimeout(fetchKitchenOrders, 400);
            } else {
                if (card) card.style.opacity = '1';
                fetchKitchenOrders();
            }
        }
    })
    .catch(() => {});
}

function updateClock() {
    const now = new Date();
    const time = now.toLocaleTimeString('en-PH', { hour: '2-digit', minute: '2-digit', second: '2-digit', hour12: true });
    const date = now.toLocaleDateString('en-PH', { month: 'short', day: 'numeric', year: 'numeric' });
    document.getElementById('kqClock').textContent = date + ' ' + time;
}

/* ── Order History ── */
let historyModalInstance = null;

function openOrderHistory() {
    if (!historyModalInstance) {
        historyModalInstance = new bootstrap.Modal(document.getElementById('orderHistoryModal'));
    }
    const historyMeta = document.getElementById('historyFilterMeta');
    if (historyMeta) historyMeta.textContent = '';
    document.getElementById('orderHistoryBody').innerHTML = '<div class="kq-history-empty"><div class="spinner-border" role="status"></div><p class="mt-2">Loading history...</p></div>';
    historyModalInstance.show();
    fetchOrderHistory();
}

function applyHistoryFiltersAndRender() {
    const searchInput = document.getElementById('historySearch');
    const clearBtn = document.getElementById('historySearchClear');
    const sortSelect = document.getElementById('historySort');
    const filterMeta = document.getElementById('historyFilterMeta');
    const query = searchInput ? searchInput.value : '';
    const sortMode = sortSelect ? sortSelect.value : 'newest';

    if (clearBtn) {
        clearBtn.hidden = normalizeSearchQuery(query) === '';
    }

    const filtered = filterAndSortOrders(orderHistoryCache, query, sortMode);
    if (filterMeta) {
        if (!orderHistoryCache.length) {
            filterMeta.textContent = '';
        } else if (normalizeSearchQuery(query) !== '') {
            filterMeta.textContent = 'Showing ' + filtered.length + ' of ' + orderHistoryCache.length + ' order(s)';
        } else {
            filterMeta.textContent = orderHistoryCache.length + ' completed order(s)';
        }
    }

    renderOrderHistory(filtered, orderHistoryCache.length, normalizeSearchQuery(query) !== '');
}

function fetchOrderHistory() {
    fetch(window.location.pathname + '?action=get_order_history')
        .then(r => r.json())
        .then(data => {
            if (!data.success) return;
            orderHistoryCache = Array.isArray(data.orders) ? data.orders : [];
            applyHistoryFiltersAndRender();
        })
        .catch(() => {});
}

function formatCustomizations(item) {
    const parts = [];
    if (item.size) parts.push(kqEscape(item.size));
    if (item.temperature) parts.push(kqEscape(item.temperature));
    if (item.sugar_level && item.sugar_level !== 'regular') parts.push('Sugar: ' + kqEscape(item.sugar_level));
    if (item.ice_level && item.ice_level !== 'regular') parts.push('Ice: ' + kqEscape(item.ice_level));
    if (item.instructions) parts.push('Note: ' + kqEscape(item.instructions));
    return parts.length ? parts.join(' &middot; ') : '';
}

function renderOrderHistory(orders, totalCount = orders.length, hasSearch = false) {
    const container = document.getElementById('orderHistoryBody');
    if (!orders.length) {
        container.innerHTML = hasSearch && totalCount > 0
            ? '<div class="kq-history-empty"><i class="bi bi-search" style="font-size:36px;display:block;margin-bottom:10px;"></i><p>No completed orders matched your search.</p></div>'
            : '<div class="kq-history-empty"><i class="bi bi-inbox" style="font-size:36px;display:block;margin-bottom:10px;"></i><p>No completed orders yet.</p></div>';
        return;
    }
    let html = '';
    orders.forEach(o => {
        const items = o.items || [];
        const grandTotal = parseFloat(o.total_amount || 0).toFixed(2);
        const dt = o.created_at || '';
        const pmt = o.payment_method === 'qrph'
            ? 'QRPh'
            : (o.payment_method ? o.payment_method.charAt(0).toUpperCase() + o.payment_method.slice(1) : '—');
        const rec = o.receipt_number || '—';
        const cashier = o.cashier_name || 'Unknown';
        const customer = o.customer_name || 'Walk-in';
        const qnum = kqEscape(o.kitchen_queue_number || ('KQ-' + String(o.order_id).padStart(3, '0')));
        const onlineOrderNumber = o.order_number ? kqEscape(o.order_number) : '';

        let itemsHtml = '';
        items.forEach(item => {
            const qty = item.quantity || 1;
            const price = parseFloat(item.price || 0).toFixed(2);
            const cust = formatCustomizations(item);
            const addons = item.addons || [];
            let addonHtml = '';
            addons.forEach(a => {
                addonHtml += '<span class="hist-addon-tag">+' + kqEscape(a.addon_name) + ' (₱' + parseFloat(a.price || 0).toFixed(2) + ')</span>';
            });

            itemsHtml += '<div class="hist-item">'
                + '<div><span class="hist-item-name">' + kqEscape(item.product_name || 'Product') + ' <span class="hist-item-qty">x' + qty + '</span></span> <span style="float:right;font-weight:600;">₱' + (qty * price).toFixed(2) + '</span></div>';
            if (cust) {
                itemsHtml += '<div class="hist-item-cust">' + cust + '</div>';
            }
            if (addonHtml) {
                itemsHtml += '<div class="hist-item-cust">' + addonHtml + '</div>';
            }
            itemsHtml += '</div>';
        });

        html += '<div class="kq-history-card">'
            + '<div style="display:flex;justify-content:space-between;align-items:center;margin-bottom:6px;">'
            + '<div><span style="display:inline-flex;align-items:center;justify-content:center;min-width:36px;height:22px;padding:0 7px;border-radius:5px;background:var(--kq-gold);color:#1a0f0a;font-size:12px;font-weight:800;margin-right:8px;">' + qnum + '</span><span class="kq-history-receipt" style="font-size:11px;">' + kqEscape(rec) + '</span></div>'
            + '<span style="font-size:10px;font-weight:600;text-transform:uppercase;letter-spacing:0.5px;padding:2px 8px;border-radius:4px;background:rgba(46,204,113,0.15);color:#2ecc71;">Completed</span>'
            + '</div>'
            + '<div class="kq-history-meta">'
            + '<span><i class="bi bi-receipt me-1"></i>' + (onlineOrderNumber ? 'QR · Online Order: ' + onlineOrderNumber : 'POS order') + '</span>'
            + '<span><i class="bi bi-person me-1"></i>' + kqEscape(customer) + '</span>'
            + '<span><i class="bi bi-person-badge me-1"></i>' + kqEscape(cashier) + '</span>'
            + '<span><i class="bi bi-credit-card me-1"></i>' + kqEscape(pmt) + '</span>'
            + '<span><i class="bi bi-clock me-1"></i>' + kqEscape(dt) + '</span>'
            + '</div>'
            + '<div class="kq-history-items" style="border-top:1px solid;padding-top:8px;">' + itemsHtml + '</div>'
            + '<div class="kq-history-footer" style="display:flex;justify-content:space-between;align-items:center;margin-top:8px;padding-top:8px;border-top:1px solid;">'
            + '<span style="font-size:10px;font-weight:600;text-transform:uppercase;letter-spacing:0.5px;color:#2ecc71;padding:2px 8px;border-radius:4px;background:rgba(46,204,113,0.1);">Paid</span>'
            + '<span style="font-size:18px;font-weight:800;color:var(--kq-gold);">₱' + grandTotal + '</span>'
            + '</div>'
            + '</div>';
    });
    container.innerHTML = html;
}

function bindSearchAndSortToolbar(inputId, clearId, sortId, onChange) {
    const input = document.getElementById(inputId);
    const clearBtn = document.getElementById(clearId);
    const sortSelect = document.getElementById(sortId);

    input?.addEventListener('input', onChange);
    sortSelect?.addEventListener('change', onChange);
    clearBtn?.addEventListener('click', function() {
        if (!input) return;
        input.value = '';
        input.focus();
        onChange();
    });
}

document.addEventListener('DOMContentLoaded', function() {
    updateClock();
    setInterval(updateClock, 1000);
    bindSearchAndSortToolbar('kqSearch', 'kqSearchClear', 'kqSort', applyKitchenFiltersAndRender);
    bindSearchAndSortToolbar('historySearch', 'historySearchClear', 'historySort', applyHistoryFiltersAndRender);
    fetchKitchenOrders();
    setInterval(fetchKitchenOrders, 10000);
    setInterval(updateDelayTick, 1000);
});
</script>

<?php require_once __DIR__ . '/../../includes/dashboard_footer.php'; ?>
