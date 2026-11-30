<?php
require_once __DIR__ . '/../../config/session.php';
require_once __DIR__ . '/../../config/constants.php';
require_once __DIR__ . '/../../config/database.php';
require_once __DIR__ . '/../../includes/functions.php';

require_once __DIR__ . '/../../includes/auth.php';
requireLogin();

$today = date('Y-m-d');
$yesterday = date('Y-m-d', strtotime('-1 day'));
$hourNow = (int) date('G');
$greeting = $hourNow < 12 ? 'Morning' : ($hourNow < 17 ? 'Afternoon' : 'Evening');
$displayName = trim((string) ($_SESSION['full_name'] ?? $_SESSION['username'] ?? 'there'));
$displayName = $displayName === '' ? 'there' : $displayName;
$initial = strtoupper(substr($displayName, 0, 1));
$todayLabel = date('l, F j, Y');

$paidOrderSubquery = "
    SELECT t.order_id, MAX(t.transaction_id) AS transaction_id
    FROM transactions t
    WHERE t.payment_status = 'paid' AND t.amount > 0
    GROUP BY t.order_id
";

$trend = static function ($current, $previous): float {
    $current = (float) $current;
    $previous = (float) $previous;
    if ($previous <= 0) {
        return 0.0;
    }
    return round((($current - $previous) / $previous) * 100, 1);
};

$money = static function ($value): string {
    return '₱' . number_format((float) $value, 2);
};

$orderStmt = $pdo->prepare("
    SELECT
        COALESCE(SUM(CASE WHEN DATE(o.created_at) = ? AND o.status <> 'cancelled' THEN 1 ELSE 0 END), 0) AS orders_today,
        COALESCE(SUM(CASE WHEN DATE(o.created_at) = ? AND o.status <> 'cancelled' THEN 1 ELSE 0 END), 0) AS orders_yesterday,
        COALESCE(SUM(CASE WHEN o.status = 'pending' THEN 1 ELSE 0 END), 0) AS pending_orders,
        COALESCE(SUM(CASE WHEN o.status = 'completed' THEN 1 ELSE 0 END), 0) AS completed_all,
        COALESCE(SUM(CASE WHEN o.status = 'completed' AND DATE(o.created_at) = ? THEN 1 ELSE 0 END), 0) AS completed_today,
        COALESCE(SUM(CASE WHEN o.status = 'completed' AND DATE(o.created_at) = ? THEN 1 ELSE 0 END), 0) AS completed_yesterday
    FROM orders o
");
$orderStmt->execute([$today, $yesterday, $today, $yesterday]);
$orderStats = $orderStmt->fetch();

$salesStmt = $pdo->prepare("
    SELECT
        COALESCE(SUM(CASE WHEN DATE(t.created_at) = ? THEN t.amount ELSE 0 END), 0) AS sales_today,
        COALESCE(SUM(CASE WHEN DATE(t.created_at) = ? THEN t.amount ELSE 0 END), 0) AS sales_yesterday,
        COALESCE(SUM(CASE WHEN DATE(t.created_at) = ? THEN 1 ELSE 0 END), 0) AS paid_orders_today,
        COALESCE(SUM(CASE WHEN DATE(t.created_at) = ? THEN 1 ELSE 0 END), 0) AS paid_orders_yesterday,
        COALESCE(SUM(t.amount), 0) AS sales_all
    FROM ({$paidOrderSubquery}) pt
    JOIN transactions t ON t.transaction_id = pt.transaction_id
    JOIN orders o ON o.order_id = t.order_id
    WHERE o.status <> 'cancelled'
");
$salesStmt->execute([$today, $yesterday, $today, $yesterday]);
$salesStats = $salesStmt->fetch();

$salesToday = (float) $salesStats['sales_today'];
$salesYesterday = (float) $salesStats['sales_yesterday'];
$paidOrdersToday = (int) $salesStats['paid_orders_today'];
$paidOrdersYesterday = (int) $salesStats['paid_orders_yesterday'];
$aovToday = $paidOrdersToday > 0 ? $salesToday / $paidOrdersToday : 0.0;
$aovYesterday = $paidOrdersYesterday > 0 ? $salesYesterday / $paidOrdersYesterday : 0.0;

$salesTrendValue = $trend($salesToday, $salesYesterday);
$ordersTrendValue = $trend($orderStats['orders_today'], $orderStats['orders_yesterday']);
$aovTrendValue = $trend($aovToday, $aovYesterday);
$completedTrendValue = $trend($orderStats['completed_today'], $orderStats['completed_yesterday']);

$inventoryStats = $pdo->query("
    SELECT
        (SELECT COUNT(*) FROM products) AS total_products,
        COUNT(*) AS total_ingredients,
        COALESCE(SUM(CASE WHEN stock_quantity > min_stock_level THEN 1 ELSE 0 END), 0) AS in_stock,
        COALESCE(SUM(CASE WHEN stock_quantity <= min_stock_level AND stock_quantity > 0 THEN 1 ELSE 0 END), 0) AS low_stock,
        COALESCE(SUM(CASE WHEN stock_quantity <= 0 THEN 1 ELSE 0 END), 0) AS out_of_stock
    FROM ingredients
")->fetch();

$lowStockCount = (int) $inventoryStats['low_stock'] + (int) $inventoryStats['out_of_stock'];

$restockItems = $pdo->query("
    SELECT name, stock_quantity, unit, min_stock_level,
           CASE WHEN stock_quantity <= 0 THEN 'out' ELSE 'low' END AS state
    FROM ingredients
    WHERE stock_quantity <= min_stock_level
    ORDER BY (stock_quantity <= 0) DESC, stock_quantity ASC, name ASC
    LIMIT 5
")->fetchAll();

$statusRows = $pdo->query("SELECT status, COUNT(*) AS count FROM orders GROUP BY status")->fetchAll();
$statusCounts = ['pending' => 0, 'preparing' => 0, 'ready' => 0, 'completed' => 0, 'cancelled' => 0];
foreach ($statusRows as $row) {
    $statusKey = (string) $row['status'];
    if (array_key_exists($statusKey, $statusCounts)) {
        $statusCounts[$statusKey] = (int) $row['count'];
    }
}

$recentStmt = $pdo->prepare("
    SELECT t.transaction_id, t.order_id, t.amount, t.payment_method, t.payment_status, t.created_at,
           COALESCE(NULLIF(o.customer_name, ''), 'Walk-in Customer') AS customer_name
    FROM ({$paidOrderSubquery}) pt
    JOIN transactions t ON t.transaction_id = pt.transaction_id
    JOIN orders o ON o.order_id = t.order_id
    WHERE o.status <> 'cancelled'
    ORDER BY t.created_at DESC
    LIMIT 6
");
$recentStmt->execute();
$recentTransactions = $recentStmt->fetchAll();

$bestSellers = $pdo->query("
    SELECT COALESCE(p.name, oi.product_name) AS name,
           p.image AS image,
           c.name AS category,
           SUM(oi.quantity) AS units,
           SUM(oi.quantity * oi.price) AS revenue
    FROM ({$paidOrderSubquery}) pt
    JOIN orders o ON o.order_id = pt.order_id
    JOIN order_items oi ON oi.order_id = o.order_id
    LEFT JOIN products p ON p.product_id = oi.product_id
    LEFT JOIN categories c ON c.category_id = p.category_id
    WHERE o.status <> 'cancelled'
    GROUP BY oi.product_id, oi.product_name, p.name, p.image, c.name
    ORDER BY units DESC, revenue DESC
    LIMIT 5
")->fetchAll();

$chartRows = $pdo->query("
    SELECT DATE(t.created_at) AS day, SUM(t.amount) AS revenue, COUNT(DISTINCT t.order_id) AS orders
    FROM ({$paidOrderSubquery}) pt
    JOIN transactions t ON t.transaction_id = pt.transaction_id
    JOIN orders o ON o.order_id = t.order_id
    WHERE o.status <> 'cancelled' AND t.created_at >= DATE_SUB(CURDATE(), INTERVAL 365 DAY)
    GROUP BY DATE(t.created_at)
    ORDER BY day ASC
")->fetchAll();

$dailyMap = [];
foreach ($chartRows as $row) {
    $dailyMap[(string) $row['day']] = ['revenue' => (float) $row['revenue'], 'orders' => (int) $row['orders']];
}

$hourStmt = $pdo->prepare("
    SELECT HOUR(t.created_at) AS hour, SUM(t.amount) AS revenue, COUNT(DISTINCT t.order_id) AS orders
    FROM ({$paidOrderSubquery}) pt
    JOIN transactions t ON t.transaction_id = pt.transaction_id
    JOIN orders o ON o.order_id = t.order_id
    WHERE o.status <> 'cancelled' AND DATE(t.created_at) = ?
    GROUP BY HOUR(t.created_at)
    ORDER BY hour ASC
");
$hourStmt->execute([$today]);
$hourMap = [];
foreach ($hourStmt->fetchAll() as $row) {
    $hourMap[(int) $row['hour']] = ['revenue' => (float) $row['revenue'], 'orders' => (int) $row['orders']];
}

$chartData = ['today' => [], 'week' => [], 'month' => [], 'year' => []];

for ($h = 0; $h < 24; $h++) {
    $point = $hourMap[$h] ?? ['revenue' => 0.0, 'orders' => 0];
    $chartData['today'][] = [
        'label' => date('g A', mktime($h, 0, 0)),
        'revenue' => $point['revenue'],
        'orders' => $point['orders'],
    ];
}

for ($i = 6; $i >= 0; $i--) {
    $dateKey = date('Y-m-d', strtotime('-' . $i . ' days'));
    $point = $dailyMap[$dateKey] ?? ['revenue' => 0.0, 'orders' => 0];
    $chartData['week'][] = [
        'label' => date('D j', strtotime($dateKey)),
        'revenue' => $point['revenue'],
        'orders' => $point['orders'],
    ];
}

$monthKey = date('Y-m');
$daysInMonth = (int) date('t');
for ($d = 1; $d <= $daysInMonth; $d++) {
    $dateKey = sprintf('%s-%02d', $monthKey, $d);
    $point = $dailyMap[$dateKey] ?? ['revenue' => 0.0, 'orders' => 0];
    $chartData['month'][] = [
        'label' => (string) $d,
        'revenue' => $point['revenue'],
        'orders' => $point['orders'],
    ];
}

$yearKey = date('Y');
for ($m = 1; $m <= 12; $m++) {
    $monthPrefix = sprintf('%s-%02d', $yearKey, $m);
    $revenue = 0.0;
    $orders = 0;
    foreach ($dailyMap as $dayKey => $point) {
        if (strpos($dayKey, $monthPrefix) === 0) {
            $revenue += $point['revenue'];
            $orders += $point['orders'];
        }
    }
    $chartData['year'][] = [
        'label' => date('M', mktime(0, 0, 0, $m, 1)),
        'revenue' => $revenue,
        'orders' => $orders,
    ];
}

$paymentColors = [
    'cash' => '#c97b50',
    'qrph' => '#7da184',
    'gcash' => '#d8a64b',
    'card' => '#8f7bb3',
    'maya' => '#cf6f68',
];
$paymentLabels = [
    'cash' => 'Cash',
    'qrph' => 'QR Ph',
    'gcash' => 'GCash',
    'card' => 'Card',
    'maya' => 'Maya',
];

$paymentRows = $pdo->query("
    SELECT LOWER(t.payment_method) AS method, SUM(t.amount) AS total, COUNT(DISTINCT t.order_id) AS orders
    FROM ({$paidOrderSubquery}) pt
    JOIN transactions t ON t.transaction_id = pt.transaction_id
    JOIN orders o ON o.order_id = t.order_id
    WHERE o.status <> 'cancelled'
    GROUP BY LOWER(t.payment_method)
    ORDER BY total DESC
")->fetchAll();

$paymentBreakdown = [];
foreach ($paymentColors as $method => $color) {
    $paymentBreakdown[$method] = [
        'method' => $method,
        'label' => $paymentLabels[$method],
        'color' => $color,
        'total' => 0.0,
        'orders' => 0,
    ];
}
foreach ($paymentRows as $row) {
    $method = (string) $row['method'];
    if (!array_key_exists($method, $paymentBreakdown)) {
        $paymentBreakdown[$method] = [
            'method' => $method,
            'label' => ucfirst($method),
            'color' => '#9b8b7d',
            'total' => 0.0,
            'orders' => 0,
        ];
    }
    $paymentBreakdown[$method]['total'] = (float) $row['total'];
    $paymentBreakdown[$method]['orders'] = (int) $row['orders'];
}
$paymentBreakdown = array_values($paymentBreakdown);

$peakRow = $pdo->query("
    SELECT HOUR(t.created_at) AS hour, COUNT(DISTINCT t.order_id) AS orders, SUM(t.amount) AS revenue
    FROM ({$paidOrderSubquery}) pt
    JOIN transactions t ON t.transaction_id = pt.transaction_id
    JOIN orders o ON o.order_id = t.order_id
    WHERE o.status <> 'cancelled'
    GROUP BY HOUR(t.created_at)
    ORDER BY orders DESC, revenue DESC
    LIMIT 1
")->fetch();

$peakHour = $peakRow ? (int) $peakRow['hour'] : null;
$peakHourLabel = $peakHour === null ? 'No data yet' : date('g A', mktime($peakHour, 0, 0));
$peakOrders = $peakRow ? (int) $peakRow['orders'] : 0;
$peakRevenue = $peakRow ? (float) $peakRow['revenue'] : 0.0;

$failedPayments = (int) $pdo->query("
    SELECT COUNT(*) FROM transactions
    WHERE payment_status = 'failed' AND created_at >= DATE_SUB(NOW(), INTERVAL 7 DAY)
")->fetchColumn();

$notifications = [];
if ((int) $orderStats['pending_orders'] > 0) {
    $notifications[] = [
        'title' => 'Orders waiting',
        'body' => $orderStats['pending_orders'] . ' order' . ((int) $orderStats['pending_orders'] === 1 ? '' : 's') . ' need preparation.',
        'url' => BASE_URL . '/modules/orders/orders.php?status=pending',
        'tone' => 'warn',
        'time' => 'Now',
    ];
}
if ($lowStockCount > 0) {
    $notifications[] = [
        'title' => 'Restock needed',
        'body' => $lowStockCount . ' ingredient' . ($lowStockCount === 1 ? '' : 's') . ' are at or below minimum stock.',
        'url' => BASE_URL . '/modules/inventory/ingredients.php',
        'tone' => 'danger',
        'time' => 'Now',
    ];
}
if ($failedPayments > 0) {
    $notifications[] = [
        'title' => 'Payment attention',
        'body' => $failedPayments . ' failed payment' . ($failedPayments === 1 ? '' : 's') . ' in the last 7 days.',
        'url' => BASE_URL . '/modules/orders/orders.php?payment=failed',
        'tone' => 'danger',
        'time' => 'Last 7 days',
    ];
}
if ((int) $orderStats['completed_today'] > 0) {
    $notifications[] = [
        'title' => 'Today’s progress',
        'body' => $orderStats['completed_today'] . ' order' . ((int) $orderStats['completed_today'] === 1 ? '' : 's') . ' completed today.',
        'url' => BASE_URL . '/modules/orders/orders.php?status=completed',
        'tone' => 'success',
        'time' => 'Today',
    ];
}

$activityRows = $pdo->query("
    SELECT description, created_at FROM activity_logs
    WHERE status = 'success' AND description <> ''
    ORDER BY created_at DESC
    LIMIT 2
")->fetchAll();

foreach ($activityRows as $activity) {
    $notifications[] = [
        'title' => 'System activity',
        'body' => (string) $activity['description'],
        'url' => BASE_URL . '/modules/settings/settings.php#activity-log',
        'tone' => 'info',
        'time' => date('M j, g:i A', strtotime((string) $activity['created_at'])),
    ];
}

$icons = [
    'cup' => '<path d="M18 8h1a4 4 0 0 1 0 8h-1"/><path d="M3 8h15v8a5 5 0 0 1-5 5H8a5 5 0 0 1-5-5V8z"/><line x1="7" y1="2" x2="7" y2="5"/><line x1="11" y1="2" x2="11" y2="5"/><line x1="15" y1="2" x2="15" y2="5"/>',
    'sales' => '<line x1="12" y1="2" x2="12" y2="22"/><path d="M17 6H9.5a3.5 3.5 0 0 0 0 7h5a3.5 3.5 0 0 1 0 7H6"/>',
    'bag' => '<path d="M6 2h12l2 20H4L6 2z"/><line x1="8" y1="7" x2="16" y2="7"/><line x1="9" y1="11" x2="15" y2="11"/>',
    'average' => '<circle cx="12" cy="12" r="9"/><path d="M8 16l8-8"/><circle cx="9" cy="9" r="1"/><circle cx="15" cy="15" r="1"/>',
    'clock' => '<circle cx="12" cy="12" r="9"/><polyline points="12 7 12 12 16 14"/>',
    'check' => '<path d="M4 12l5 5L20 6"/>',
    'alert' => '<path d="M12 3l10 18H2L12 3z"/><line x1="12" y1="9" x2="12" y2="14"/><line x1="12" y1="17" x2="12" y2="17"/>',
    'plus' => '<line x1="12" y1="5" x2="12" y2="19"/><line x1="5" y1="12" x2="19" y2="12"/>',
    'calendar' => '<rect x="3" y="5" width="18" height="16" rx="2"/><line x1="8" y1="3" x2="8" y2="7"/><line x1="16" y1="3" x2="16" y2="7"/><line x1="3" y1="10" x2="21" y2="10"/>',
    'user' => '<circle cx="12" cy="8" r="4"/><path d="M4 21a8 8 0 0 1 16 0"/>',
    'chart' => '<path d="M3 3v18h18"/><polyline points="7 14 11 10 15 13 20 6"/>',
    'star' => '<polygon points="12 2 15 9 22 9 16 14 18 21 12 17 6 21 8 14 2 9 9 9"/>',
    'arrow' => '<line x1="5" y1="12" x2="19" y2="12"/><polyline points="13 6 19 12 13 18"/>',
    'box' => '<path d="M21 16V8l-9-5-9 5v8l9 5 9-5z"/><polyline points="3 8 12 13 21 8"/><line x1="12" y1="22" x2="12" y2="13"/>',
    'card' => '<rect x="2" y="5" width="20" height="14" rx="2"/><line x1="2" y1="10" x2="22" y2="10"/>',
];

$icon = static function (string $name) use ($icons): string {
    return '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">' . ($icons[$name] ?? '') . '</svg>';
};

$trendMarkup = static function (float $trend) use ($icon): string {
    if (abs($trend) < 0.05) {
        return '<span class="dash-kpi-note">No change vs yesterday</span>';
    }
    $direction = $trend >= 0 ? 'up' : 'down';
    return '<span class="dash-kpi-trend ' . $direction . '">' . $icon('arrow') . number_format(abs($trend), 1) . '% vs yesterday</span>';
};

$kpis = [
    ['tone' => 'sales', 'icon' => 'sales', 'label' => "Today's Sales", 'value' => $money($salesToday), 'note' => 'Successful payments today', 'trend' => $salesTrendValue],
    ['tone' => 'orders', 'icon' => 'bag', 'label' => 'Total Orders', 'value' => (string) (int) $orderStats['orders_today'], 'note' => 'Orders received today', 'trend' => $ordersTrendValue],
    ['tone' => 'average', 'icon' => 'average', 'label' => 'Average Order Value', 'value' => $money($aovToday), 'note' => 'Per paid order today', 'trend' => $aovTrendValue],
    ['tone' => 'pending', 'icon' => 'clock', 'label' => 'Pending Orders', 'value' => (string) (int) $orderStats['pending_orders'], 'note' => 'Waiting to be processed', 'trend' => null],
    ['tone' => 'completed', 'icon' => 'check', 'label' => 'Completed Orders', 'value' => (string) (int) $orderStats['completed_today'], 'note' => 'Today · ' . (int) $orderStats['completed_all'] . ' all-time', 'trend' => $completedTrendValue],
    ['tone' => 'stock', 'icon' => 'alert', 'label' => 'Low Stock Items', 'value' => (string) $lowStockCount, 'note' => 'Ingredients at or below minimum', 'trend' => null],
];

$statusMeta = [
    'pending' => ['label' => 'Pending', 'icon' => 'clock', 'tone' => 'warn'],
    'preparing' => ['label' => 'Preparing', 'icon' => 'cup', 'tone' => 'info'],
    'ready' => ['label' => 'Ready for Pickup', 'icon' => 'check', 'tone' => 'success'],
    'completed' => ['label' => 'Completed', 'icon' => 'star', 'tone' => 'success'],
    'cancelled' => ['label' => 'Cancelled', 'icon' => 'alert', 'tone' => 'danger'],
];

$paymentMeta = static function (string $method) use ($paymentLabels): array {
    $key = strtolower($method);
    return [
        'label' => $paymentLabels[$key] ?? ucfirst($key),
        'class' => $key === 'qrph' ? 'qrph' : ($paymentLabels[$key] ?? 'cash'),
    ];
};

$chartJson = json_encode($chartData, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_SLASHES);
$paymentJson = json_encode($paymentBreakdown, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_SLASHES);
$notificationJson = json_encode($notifications, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_SLASHES);

$page_title = 'Dashboard';
require_once __DIR__ . '/../../includes/dashboard_header.php';
?>

<style>
@import url('https://fonts.googleapis.com/css2?family=Poppins:wght@400;500;600;700&display=swap');

body.dashboard-page {
    --dash-cream: #fbf7f1;
    --dash-paper: #fffdf9;
    --dash-ink: #3d2b21;
    --dash-muted: #8a7462;
    --dash-brown: #5d4037;
    --dash-caramel: #c97b50;
    --dash-caramel-soft: #f8e6d8;
    --dash-sage: #7da184;
    --dash-sage-soft: #e9f1e7;
    --dash-warn: #d99045;
    --dash-warn-soft: #fbedd9;
    --dash-danger: #cf6f68;
    --dash-danger-soft: #f9e3e1;
    --dash-line: rgba(139, 105, 78, 0.13);
    --dash-shadow: 0 14px 36px rgba(88, 58, 36, 0.08);
    --dash-radius: 22px;
}

body.dashboard-page .dashboard-content {
    font-family: 'Poppins', sans-serif;
    background:
        radial-gradient(circle at 4% 0%, rgba(255, 255, 255, 0.95), transparent 28%),
        radial-gradient(circle at 98% 8%, rgba(231, 154, 118, 0.1), transparent 26%),
        var(--dash-cream);
}

body.dashboard-page .navbar-right {
    position: relative;
}

body.dashboard-page .dash-wrap {
    display: flex;
    flex-direction: column;
    gap: 22px;
    animation: dashFade 0.45s ease both;
}

@keyframes dashFade {
    from { opacity: 0; transform: translateY(8px); }
    to { opacity: 1; transform: translateY(0); }
}

body.dashboard-page .dash-hero {
    position: relative;
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: 24px;
    overflow: hidden;
    padding: 28px 30px;
    border: 1px solid rgba(255, 255, 255, 0.9);
    border-radius: 28px;
    background:
        radial-gradient(circle at 88% 12%, rgba(231, 154, 118, 0.24) 0 90px, transparent 91px),
        radial-gradient(circle at 96% 92%, rgba(125, 161, 132, 0.22) 0 110px, transparent 111px),
        linear-gradient(135deg, #fffaf3, #f7e8d8);
    box-shadow: var(--dash-shadow), inset 0 1px rgba(255, 255, 255, 0.9);
}

body.dashboard-page .dash-hero::before {
    position: absolute;
    top: -42px;
    left: 44%;
    width: 180px;
    height: 180px;
    border: 1px dashed rgba(201, 123, 80, 0.24);
    border-radius: 50%;
    content: '';
    pointer-events: none;
}

body.dashboard-page .dash-hero-left,
body.dashboard-page .dash-hero-actions {
    position: relative;
    z-index: 1;
}

body.dashboard-page .dash-eyebrow {
    display: inline-flex;
    align-items: center;
    gap: 7px;
    padding: 5px 12px;
    border: 1px solid rgba(255, 255, 255, 0.9);
    border-radius: 999px;
    background: rgba(255, 255, 255, 0.62);
    color: var(--dash-caramel);
    font-size: 11px;
    font-weight: 700;
    letter-spacing: 1.1px;
    text-transform: uppercase;
}

body.dashboard-page .dash-eyebrow svg {
    width: 14px;
    height: 14px;
}

body.dashboard-page .dash-hero h1 {
    margin: 14px 0 6px;
    color: var(--dash-ink);
    font-family: 'Poppins', sans-serif;
    font-size: clamp(25px, 2.4vw, 34px);
    font-weight: 700;
    letter-spacing: -1px;
    line-height: 1.15;
}

body.dashboard-page .dash-hero h1 span {
    display: inline-block;
    margin-left: 4px;
    transform: rotate(-12deg);
}

body.dashboard-page .dash-hero-subtitle {
    margin: 0 0 18px;
    color: var(--dash-muted);
    font-size: 13.5px;
    line-height: 1.6;
}

body.dashboard-page .dash-hero-meta {
    display: flex;
    flex-wrap: wrap;
    gap: 10px;
}

body.dashboard-page .dash-meta-pill {
    display: inline-flex;
    align-items: center;
    gap: 8px;
    padding: 7px 12px;
    border: 1px solid rgba(255, 255, 255, 0.92);
    border-radius: 999px;
    background: rgba(255, 255, 255, 0.66);
    color: var(--dash-brown);
    font-size: 12px;
    font-weight: 600;
    box-shadow: 0 5px 14px rgba(88, 58, 36, 0.06);
}

body.dashboard-page .dash-meta-pill svg {
    width: 15px;
    height: 15px;
    color: var(--dash-caramel);
}

body.dashboard-page .dash-avatar {
    display: inline-flex;
    align-items: center;
    justify-content: center;
    width: 26px;
    height: 26px;
    border-radius: 50%;
    background: linear-gradient(135deg, var(--dash-caramel-soft), #eec7aa);
    color: var(--dash-brown);
    font-size: 12px;
}

body.dashboard-page .dash-quick-btn {
    display: inline-flex;
    align-items: center;
    justify-content: center;
    gap: 9px;
    min-height: 46px;
    padding: 0 20px;
    border: 1px solid rgba(255, 255, 255, 0.46);
    border-radius: 15px;
    background: linear-gradient(135deg, #d98860, #b96f45);
    box-shadow: 0 12px 24px rgba(185, 111, 69, 0.24), inset 0 1px rgba(255, 255, 255, 0.4);
    color: #fffaf4;
    font-family: 'Poppins', sans-serif;
    font-size: 13px;
    font-weight: 700;
    text-decoration: none;
    transition: transform 0.22s ease, box-shadow 0.22s ease;
}

body.dashboard-page .dash-quick-btn:hover {
    box-shadow: 0 16px 30px rgba(185, 111, 69, 0.3), inset 0 1px rgba(255, 255, 255, 0.4);
    color: #fffaf4;
    transform: translateY(-2px);
}

body.dashboard-page .dash-quick-btn svg {
    width: 18px;
    height: 18px;
}

body.dashboard-page .dash-kpis {
    display: grid;
    grid-template-columns: repeat(6, minmax(0, 1fr));
    gap: 16px;
}

body.dashboard-page .dash-kpi {
    position: relative;
    overflow: hidden;
    min-height: 164px;
    padding: 18px;
    border: 1px solid rgba(255, 255, 255, 0.92);
    border-radius: var(--dash-radius);
    background: var(--dash-paper);
    box-shadow: var(--dash-shadow);
    transition: transform 0.24s ease, box-shadow 0.24s ease, border-color 0.24s ease;
}

body.dashboard-page .dash-kpi::after {
    position: absolute;
    right: -30px;
    bottom: -38px;
    width: 110px;
    height: 110px;
    border-radius: 50%;
    background: var(--dash-kpi-soft, var(--dash-caramel-soft));
    content: '';
    opacity: 0.5;
    pointer-events: none;
}

body.dashboard-page .dash-kpi:hover {
    border-color: rgba(201, 123, 80, 0.36);
    box-shadow: 0 20px 42px rgba(88, 58, 36, 0.13);
    transform: translateY(-3px);
}

body.dashboard-page .dash-kpi-top {
    position: relative;
    z-index: 1;
    display: flex;
    align-items: flex-start;
    justify-content: space-between;
    gap: 10px;
}

body.dashboard-page .dash-kpi-icon {
    display: inline-flex;
    align-items: center;
    justify-content: center;
    width: 42px;
    height: 42px;
    border: 1px solid rgba(255, 255, 255, 0.94);
    border-radius: 14px;
    background: var(--dash-kpi-soft, var(--dash-caramel-soft));
    color: var(--dash-kpi-color, var(--dash-caramel));
    box-shadow: 0 6px 14px rgba(88, 58, 36, 0.08), inset 0 1px rgba(255, 255, 255, 0.9);
}

body.dashboard-page .dash-kpi-icon svg {
    width: 21px;
    height: 21px;
}

body.dashboard-page .dash-kpi-tone {
    padding: 4px 9px;
    border-radius: 999px;
    background: rgba(255, 255, 255, 0.72);
    color: var(--dash-kpi-color, var(--dash-caramel));
    font-size: 9px;
    font-weight: 700;
    letter-spacing: 0.8px;
    text-transform: uppercase;
}

body.dashboard-page .dash-kpi--sales { --dash-kpi-soft: #f8e6d8; --dash-kpi-color: #b96f45; }
body.dashboard-page .dash-kpi--orders { --dash-kpi-soft: #e9f1e7; --dash-kpi-color: #5f805f; }
body.dashboard-page .dash-kpi--average { --dash-kpi-soft: #f2ecda; --dash-kpi-color: #a8843f; }
body.dashboard-page .dash-kpi--pending { --dash-kpi-soft: #fbedd9; --dash-kpi-color: #c27d36; }
body.dashboard-page .dash-kpi--completed { --dash-kpi-soft: #e9f1e7; --dash-kpi-color: #5f805f; }
body.dashboard-page .dash-kpi--stock { --dash-kpi-soft: #f9e3e1; --dash-kpi-color: #b85f58; }

body.dashboard-page .dash-kpi-label {
    position: relative;
    z-index: 1;
    display: block;
    margin-top: 15px;
    color: var(--dash-muted);
    font-size: 11.5px;
    font-weight: 600;
}

body.dashboard-page .dash-kpi-value {
    position: relative;
    z-index: 1;
    display: block;
    margin-top: 3px;
    color: var(--dash-ink);
    font-family: 'Poppins', sans-serif;
    font-size: 26px;
    font-weight: 700;
    letter-spacing: -0.8px;
    line-height: 1.25;
}

body.dashboard-page .dash-kpi-footer {
    position: relative;
    z-index: 1;
    display: flex;
    flex-direction: column;
    gap: 3px;
    margin-top: 10px;
}

body.dashboard-page .dash-kpi-note {
    color: var(--dash-muted);
    font-size: 10.5px;
}

body.dashboard-page .dash-kpi-trend {
    display: inline-flex;
    align-items: center;
    gap: 4px;
    font-size: 10.5px;
    font-weight: 600;
}

body.dashboard-page .dash-kpi-trend.up { color: #5f805f; }
body.dashboard-page .dash-kpi-trend.down { color: #b85f58; }
body.dashboard-page .dash-kpi-trend.down svg { transform: rotate(180deg); }
body.dashboard-page .dash-kpi-trend svg { width: 12px; height: 12px; }

body.dashboard-page .dash-main-grid,
body.dashboard-page .dash-bottom-grid {
    display: grid;
    grid-template-columns: minmax(0, 1.65fr) minmax(310px, 0.85fr);
    gap: 20px;
    align-items: stretch;
}

body.dashboard-page .dash-panel {
    min-width: 0;
    border: 1px solid rgba(255, 255, 255, 0.92);
    border-radius: 26px;
    background: var(--dash-paper);
    box-shadow: var(--dash-shadow);
}

body.dashboard-page .dash-panel-head {
    display: flex;
    align-items: flex-start;
    justify-content: space-between;
    gap: 16px;
    padding: 20px 22px 16px;
    border-bottom: 1px solid var(--dash-line);
}

body.dashboard-page .dash-panel-title {
    display: flex;
    align-items: center;
    gap: 11px;
    min-width: 0;
}

body.dashboard-page .dash-panel-icon {
    display: inline-flex;
    align-items: center;
    justify-content: center;
    flex: 0 0 38px;
    width: 38px;
    height: 38px;
    border: 1px solid rgba(255, 255, 255, 0.94);
    border-radius: 13px;
    background: var(--dash-caramel-soft);
    color: var(--dash-caramel);
}

body.dashboard-page .dash-panel-icon svg { width: 19px; height: 19px; }

body.dashboard-page .dash-panel h2 {
    margin: 0;
    color: var(--dash-ink);
    font-family: 'Poppins', sans-serif;
    font-size: 15.5px;
    font-weight: 700;
    letter-spacing: -0.3px;
}

body.dashboard-page .dash-panel-subtitle {
    display: block;
    margin-top: 2px;
    color: var(--dash-muted);
    font-size: 11px;
}

body.dashboard-page .dash-link {
    display: inline-flex;
    align-items: center;
    gap: 5px;
    color: var(--dash-caramel);
    font-size: 11.5px;
    font-weight: 700;
    text-decoration: none;
}

body.dashboard-page .dash-link:hover { color: var(--dash-brown); text-decoration: underline; }
body.dashboard-page .dash-link svg { width: 13px; height: 13px; }

body.dashboard-page .dash-panel-body { padding: 20px 22px 22px; }

body.dashboard-page .dash-chart-filters {
    display: inline-flex;
    flex-wrap: wrap;
    gap: 5px;
    padding: 4px;
    border: 1px solid var(--dash-line);
    border-radius: 999px;
    background: #f8f2ea;
}

body.dashboard-page .dash-filter-btn {
    padding: 7px 13px;
    border: 0;
    border-radius: 999px;
    background: transparent;
    color: var(--dash-muted);
    font-family: 'Poppins', sans-serif;
    font-size: 11px;
    font-weight: 600;
    cursor: pointer;
    transition: background-color 0.2s ease, color 0.2s ease, box-shadow 0.2s ease;
}

body.dashboard-page .dash-filter-btn:hover { background: rgba(255, 255, 255, 0.75); color: var(--dash-ink); }

body.dashboard-page .dash-filter-btn.active {
    background: #fffdf9;
    box-shadow: 0 4px 12px rgba(88, 58, 36, 0.1);
    color: var(--dash-caramel);
}

body.dashboard-page .dash-chart-summary {
    display: flex;
    flex-wrap: wrap;
    gap: 24px;
    margin-bottom: 14px;
}

body.dashboard-page .dash-chart-metric { display: flex; flex-direction: column; gap: 2px; }
body.dashboard-page .dash-chart-metric span { color: var(--dash-muted); font-size: 10.5px; font-weight: 600; }
body.dashboard-page .dash-chart-metric strong { color: var(--dash-ink); font-size: 21px; font-weight: 700; letter-spacing: -0.6px; }

body.dashboard-page .dash-chart-legend {
    display: flex;
    gap: 14px;
    margin-left: auto;
    align-items: center;
    color: var(--dash-muted);
    font-size: 10.5px;
}

body.dashboard-page .dash-legend-item { display: inline-flex; align-items: center; gap: 6px; }
body.dashboard-page .dash-legend-dot { width: 9px; height: 9px; border-radius: 3px; }
body.dashboard-page .dash-legend-dot.revenue { background: var(--dash-caramel); }
body.dashboard-page .dash-legend-dot.orders { background: var(--dash-sage); }

body.dashboard-page .dash-chart-wrap {
    position: relative;
    width: 100%;
    min-height: 300px;
    border: 1px solid var(--dash-line);
    border-radius: 18px;
    background:
        radial-gradient(circle at 50% 0%, rgba(248, 230, 216, 0.42), transparent 52%),
        #fffdf9;
}

body.dashboard-page #salesChart { display: block; width: 100%; height: 300px; }
body.dashboard-page .dash-chart-grid { stroke: rgba(139, 105, 78, 0.12); stroke-width: 1; }
body.dashboard-page .dash-chart-axis-text { fill: #8a7462; font-family: 'Poppins', sans-serif; font-size: 10px; }
body.dashboard-page .dash-chart-bar { fill: rgba(125, 161, 132, 0.32); }
body.dashboard-page .dash-chart-area { fill: rgba(201, 123, 80, 0.14); }
body.dashboard-page .dash-chart-line { fill: none; stroke: #c97b50; stroke-width: 3; stroke-linejoin: round; stroke-linecap: round; }
body.dashboard-page .dash-chart-dot { fill: #fffdf9; stroke: #c97b50; stroke-width: 2.5; }
body.dashboard-page .dash-chart-hit { cursor: crosshair; }

body.dashboard-page .dash-chart-tooltip {
    position: absolute;
    z-index: 3;
    min-width: 148px;
    padding: 10px 12px;
    border: 1px solid rgba(255, 255, 255, 0.94);
    border-radius: 13px;
    background: rgba(61, 43, 33, 0.94);
    box-shadow: 0 10px 24px rgba(43, 29, 20, 0.24);
    color: #fffaf4;
    font-family: 'Poppins', sans-serif;
    font-size: 11px;
    line-height: 1.55;
    pointer-events: none;
}

body.dashboard-page .dash-chart-tooltip strong { display: block; font-size: 11.5px; }
body.dashboard-page .dash-chart-tooltip span { display: block; }

body.dashboard-page .dash-empty {
    padding: 28px 16px;
    border: 1px dashed rgba(139, 105, 78, 0.2);
    border-radius: 16px;
    background: rgba(255, 250, 243, 0.7);
    color: var(--dash-muted);
    font-size: 12px;
    text-align: center;
}

body.dashboard-page .dash-empty-wrap { padding: 22px; }
body.dashboard-page [hidden] { display: none !important; }

body.dashboard-page .dash-product-list { display: flex; flex-direction: column; gap: 11px; }

body.dashboard-page .dash-product-row {
    display: grid;
    grid-template-columns: 28px 44px minmax(0, 1fr) auto;
    align-items: center;
    gap: 11px;
    padding: 10px;
    border: 1px solid var(--dash-line);
    border-radius: 16px;
    background: rgba(255, 253, 249, 0.9);
    transition: transform 0.2s ease, box-shadow 0.2s ease, border-color 0.2s ease;
}

body.dashboard-page .dash-product-row:hover {
    border-color: rgba(201, 123, 80, 0.35);
    box-shadow: 0 8px 20px rgba(88, 58, 36, 0.08);
    transform: translateY(-2px);
}

body.dashboard-page .dash-rank {
    display: inline-flex;
    align-items: center;
    justify-content: center;
    width: 26px;
    height: 26px;
    border-radius: 9px;
    background: #f1e9df;
    color: var(--dash-muted);
    font-size: 11px;
    font-weight: 700;
}

body.dashboard-page .dash-rank.first {
    background: linear-gradient(135deg, #d8a64b, #c97b50);
    box-shadow: 0 5px 12px rgba(201, 123, 80, 0.24);
    color: #fffaf4;
}

body.dashboard-page .dash-product-thumb {
    display: inline-flex;
    align-items: center;
    justify-content: center;
    width: 44px;
    height: 44px;
    overflow: hidden;
    border: 1px solid rgba(255, 255, 255, 0.94);
    border-radius: 13px;
    background: linear-gradient(145deg, #fdf5ea, #f0e4d7);
    color: var(--dash-caramel);
    font-size: 18px;
    font-weight: 700;
}

body.dashboard-page .dash-product-thumb img { width: 100%; height: 100%; object-fit: cover; }

body.dashboard-page .dash-product-info { min-width: 0; }
body.dashboard-page .dash-product-name { display: block; overflow: hidden; color: var(--dash-ink); font-size: 12.5px; font-weight: 700; text-overflow: ellipsis; white-space: nowrap; }
body.dashboard-page .dash-product-cat { display: block; color: var(--dash-muted); font-size: 10px; }
body.dashboard-page .dash-product-units { color: var(--dash-muted); font-size: 10px; }
body.dashboard-page .dash-product-revenue { display: block; margin-top: 2px; color: #b96f45; font-size: 12px; font-weight: 700; }
body.dashboard-page .dash-product-units strong { color: var(--dash-ink); font-size: 12px; }

body.dashboard-page .dash-table-wrap { overflow-x: auto; }

body.dashboard-page .dash-table {
    width: 100%;
    border-collapse: separate;
    border-spacing: 0 7px;
    font-family: 'Poppins', sans-serif;
}

body.dashboard-page .dash-table th {
    padding: 0 12px 5px;
    color: var(--dash-muted);
    font-size: 10px;
    font-weight: 700;
    letter-spacing: 0.7px;
    text-align: left;
    text-transform: uppercase;
    white-space: nowrap;
}

body.dashboard-page .dash-table td {
    padding: 11px 12px;
    border-top: 1px solid var(--dash-line);
    border-bottom: 1px solid var(--dash-line);
    background: rgba(255, 253, 249, 0.86);
    color: var(--dash-brown);
    font-size: 11.5px;
    white-space: nowrap;
}

body.dashboard-page .dash-table td:first-child { border-left: 1px solid var(--dash-line); border-radius: 13px 0 0 13px; }
body.dashboard-page .dash-table td:last-child { border-right: 1px solid var(--dash-line); border-radius: 0 13px 13px 0; }
body.dashboard-page .dash-table tbody tr:hover td { background: #fff8f1; }
body.dashboard-page .dash-table strong { color: var(--dash-ink); }

body.dashboard-page .dash-badge {
    display: inline-flex;
    align-items: center;
    padding: 4px 9px;
    border-radius: 999px;
    font-size: 10px;
    font-weight: 700;
}

body.dashboard-page .dash-badge.cash { background: var(--dash-caramel-soft); color: #a35f3a; }
body.dashboard-page .dash-badge.qrph,
body.dashboard-page .dash-badge.gcash { background: var(--dash-sage-soft); color: #5f805f; }
body.dashboard-page .dash-badge.card { background: #efeafb; color: #6d5a98; }
body.dashboard-page .dash-badge.maya { background: var(--dash-danger-soft); color: #a85d57; }
body.dashboard-page .dash-badge.paid { background: var(--dash-sage-soft); color: #5f805f; }

body.dashboard-page .dash-inv-strip {
    display: grid;
    grid-template-columns: repeat(2, minmax(0, 1fr));
    gap: 10px;
    margin-bottom: 16px;
}

body.dashboard-page .dash-inv-tile {
    padding: 13px;
    border: 1px solid var(--dash-line);
    border-radius: 15px;
    background: rgba(255, 253, 249, 0.9);
}

body.dashboard-page .dash-inv-tile span { display: block; color: var(--dash-muted); font-size: 10px; font-weight: 600; }
body.dashboard-page .dash-inv-tile strong { display: block; margin-top: 2px; color: var(--dash-ink); font-size: 20px; font-weight: 700; }
body.dashboard-page .dash-inv-tile.in strong { color: #5f805f; }
body.dashboard-page .dash-inv-tile.low strong { color: #c27d36; }
body.dashboard-page .dash-inv-tile.out strong { color: #b85f58; }

body.dashboard-page .dash-inv-list { display: flex; flex-direction: column; gap: 9px; }

body.dashboard-page .dash-inv-row {
    padding: 10px 12px;
    border: 1px solid var(--dash-line);
    border-radius: 14px;
    background: rgba(255, 253, 249, 0.88);
}

body.dashboard-page .dash-inv-row-top { display: flex; align-items: center; justify-content: space-between; gap: 10px; }
body.dashboard-page .dash-inv-name { color: var(--dash-ink); font-size: 11.5px; font-weight: 700; }
body.dashboard-page .dash-inv-state { display: inline-flex; align-items: center; gap: 5px; font-size: 9.5px; font-weight: 700; }
body.dashboard-page .dash-state-dot { width: 7px; height: 7px; border-radius: 50%; }
body.dashboard-page .dash-inv-row.ok .dash-inv-state { color: #5f805f; }
body.dashboard-page .dash-inv-row.ok .dash-state-dot { background: var(--dash-sage); }
body.dashboard-page .dash-inv-row.low .dash-inv-state { color: #c27d36; }
body.dashboard-page .dash-inv-row.low .dash-state-dot { background: var(--dash-warn); }
body.dashboard-page .dash-inv-row.out .dash-inv-state { color: #b85f58; }
body.dashboard-page .dash-inv-row.out .dash-state-dot { background: var(--dash-danger); }

body.dashboard-page .dash-inv-meta { margin-top: 4px; color: var(--dash-muted); font-size: 10px; }

body.dashboard-page .dash-status-grid {
    display: grid;
    grid-template-columns: repeat(5, minmax(0, 1fr));
    gap: 14px;
}

body.dashboard-page .dash-status-card {
    display: flex;
    align-items: center;
    gap: 12px;
    padding: 16px;
    border: 1px solid rgba(255, 255, 255, 0.94);
    border-radius: 18px;
    background: var(--dash-paper);
    box-shadow: var(--dash-shadow);
    color: inherit;
    text-decoration: none;
    transition: transform 0.22s ease, box-shadow 0.22s ease;
}

body.dashboard-page .dash-status-card:hover {
    box-shadow: 0 16px 30px rgba(88, 58, 36, 0.12);
    color: inherit;
    text-decoration: none;
    transform: translateY(-3px);
}

body.dashboard-page .dash-status-icon {
    display: inline-flex;
    align-items: center;
    justify-content: center;
    flex: 0 0 40px;
    width: 40px;
    height: 40px;
    border-radius: 13px;
    background: var(--dash-status-soft);
    color: var(--dash-status-color);
}

body.dashboard-page .dash-status-icon svg { width: 20px; height: 20px; }
body.dashboard-page .dash-status-card.warn { --dash-status-soft: var(--dash-warn-soft); --dash-status-color: #c27d36; }
body.dashboard-page .dash-status-card.info { --dash-status-soft: #e8eef8; --dash-status-color: #6a86ad; }
body.dashboard-page .dash-status-card.success { --dash-status-soft: var(--dash-sage-soft); --dash-status-color: #5f805f; }
body.dashboard-page .dash-status-card.danger { --dash-status-soft: var(--dash-danger-soft); --dash-status-color: #b85f58; }

body.dashboard-page .dash-status-count { display: block; color: var(--dash-ink); font-size: 22px; font-weight: 700; line-height: 1.1; }
body.dashboard-page .dash-status-label { display: block; margin-top: 2px; color: var(--dash-muted); font-size: 10.5px; font-weight: 600; }

body.dashboard-page .dash-payment-layout {
    display: grid;
    grid-template-columns: 160px minmax(0, 1fr);
    gap: 20px;
    align-items: center;
}

body.dashboard-page .dash-donut-wrap { position: relative; width: 160px; height: 160px; }
body.dashboard-page #paymentDonut { display: block; width: 160px; height: 160px; }

body.dashboard-page .dash-donut-center {
    position: absolute;
    inset: 0;
    display: flex;
    flex-direction: column;
    align-items: center;
    justify-content: center;
    pointer-events: none;
}

body.dashboard-page .dash-donut-center span { color: var(--dash-muted); font-size: 10px; font-weight: 600; }
body.dashboard-page .dash-donut-center strong { color: var(--dash-ink); font-size: 18px; font-weight: 700; }

body.dashboard-page .dash-payment-list { display: flex; flex-direction: column; gap: 10px; }

body.dashboard-page .dash-payment-row {
    display: grid;
    grid-template-columns: 10px minmax(0, 1fr) auto;
    align-items: center;
    gap: 9px;
    font-size: 11px;
}

body.dashboard-page .dash-payment-dot { width: 9px; height: 9px; border-radius: 3px; }
body.dashboard-page .dash-payment-name { color: var(--dash-ink); font-weight: 700; }
body.dashboard-page .dash-payment-meta { display: block; color: var(--dash-muted); font-size: 9.5px; font-weight: 500; }
body.dashboard-page .dash-payment-value { color: var(--dash-brown); font-weight: 700; }
body.dashboard-page .dash-payment-percent { display: block; color: var(--dash-muted); font-size: 9.5px; font-weight: 500; text-align: right; }

body.dashboard-page .dash-peak-body { display: flex; flex-direction: column; gap: 14px; }

body.dashboard-page .dash-peak-hour {
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: 18px;
    padding: 18px;
    border: 1px solid rgba(255, 255, 255, 0.94);
    border-radius: 18px;
    background: linear-gradient(135deg, #fff7ef, #f8e6d8);
}

body.dashboard-page .dash-peak-hour span { display: block; color: var(--dash-muted); font-size: 10.5px; font-weight: 600; }
body.dashboard-page .dash-peak-hour strong { display: block; margin-top: 2px; color: var(--dash-ink); font-size: 27px; font-weight: 700; letter-spacing: -0.8px; }
body.dashboard-page .dash-peak-hour svg { width: 38px; height: 38px; color: var(--dash-caramel); opacity: 0.65; }

body.dashboard-page .dash-peak-metrics { display: grid; grid-template-columns: 1fr 1fr; gap: 12px; }
body.dashboard-page .dash-peak-metric { padding: 13px; border: 1px solid var(--dash-line); border-radius: 15px; background: rgba(255, 253, 249, 0.9); }
body.dashboard-page .dash-peak-metric span { display: block; color: var(--dash-muted); font-size: 10px; font-weight: 600; }
body.dashboard-page .dash-peak-metric strong { display: block; margin-top: 3px; color: var(--dash-ink); font-size: 17px; font-weight: 700; }

body.dashboard-page .dash-notif-panel {
    position: absolute;
    top: calc(100% + 14px);
    right: 0;
    z-index: 120;
    width: min(330px, calc(100vw - 32px));
    overflow: hidden;
    border: 1px solid rgba(255, 255, 255, 0.94);
    border-radius: 18px;
    background: var(--dash-paper);
    box-shadow: 0 22px 52px rgba(43, 29, 20, 0.24);
    font-family: 'Poppins', sans-serif;
}

body.dashboard-page .dash-notif-head {
    padding: 14px 16px;
    border-bottom: 1px solid var(--dash-line);
    background: linear-gradient(135deg, #fff7ef, #f8e6d8);
    color: var(--dash-ink);
    font-size: 12px;
    font-weight: 700;
}

body.dashboard-page .dash-notif-item {
    display: block;
    padding: 12px 16px;
    border-bottom: 1px solid var(--dash-line);
    color: inherit;
    text-decoration: none;
    transition: background-color 0.2s ease;
}

body.dashboard-page .dash-notif-item:last-child { border-bottom: 0; }
body.dashboard-page .dash-notif-item:hover { background: #fff8f1; color: inherit; text-decoration: none; }
body.dashboard-page .dash-notif-title { display: flex; align-items: center; justify-content: space-between; gap: 8px; color: var(--dash-ink); font-size: 11.5px; font-weight: 700; }
body.dashboard-page .dash-notif-time { color: var(--dash-muted); font-size: 9px; font-weight: 500; }
body.dashboard-page .dash-notif-body { display: block; margin-top: 3px; color: var(--dash-muted); font-size: 10.5px; line-height: 1.5; }
body.dashboard-page .dash-notif-tone { display: inline-block; width: 7px; height: 7px; border-radius: 50%; background: var(--dash-sage); }
body.dashboard-page .dash-notif-tone.warn { background: var(--dash-warn); }
body.dashboard-page .dash-notif-tone.danger { background: var(--dash-danger); }
body.dashboard-page .dash-notif-tone.info { background: #6a86ad; }

body.dashboard-page.dark-mode .dash-hero,
body.dashboard-page.dark-mode .dash-panel,
body.dashboard-page.dark-mode .dash-kpi,
body.dashboard-page.dark-mode .dash-status-card {
    border-color: rgba(255, 255, 255, 0.08);
    background: rgba(42, 31, 25, 0.94);
}

body.dashboard-page.dark-mode .dash-hero {
    background: linear-gradient(135deg, rgba(74, 52, 39, 0.96), rgba(58, 41, 31, 0.94));
}

body.dashboard-page.dark-mode .dash-kpi-value,
body.dashboard-page.dark-mode .dash-product-name,
body.dashboard-page.dark-mode .dash-inv-name,
body.dashboard-page.dark-mode .dash-status-count,
body.dashboard-page.dark-mode .dash-peak-hour strong,
body.dashboard-page.dark-mode .dash-panel h2,
body.dashboard-page.dark-mode .dash-hero h1,
body.dashboard-page.dark-mode .dash-notif-title {
    color: #fff4e8;
}

body.dashboard-page.dark-mode .dash-chart-wrap,
body.dashboard-page.dark-mode .dash-product-row,
body.dashboard-page.dark-mode .dash-inv-tile,
body.dashboard-page.dark-mode .dash-inv-row,
body.dashboard-page.dark-mode .dash-table td,
body.dashboard-page.dark-mode .dash-peak-metric {
    background: rgba(52, 38, 29, 0.9);
    border-color: rgba(255, 255, 255, 0.08);
}

body.dashboard-page.dark-mode .dash-chart-axis-text { fill: #c9b6a5; }
body.dashboard-page.dark-mode .dash-chart-grid { stroke: rgba(255, 255, 255, 0.1); }

@media (max-width: 1450px) {
    body.dashboard-page .dash-kpis { grid-template-columns: repeat(3, minmax(0, 1fr)); }
}

@media (max-width: 1120px) {
    body.dashboard-page .dash-main-grid,
    body.dashboard-page .dash-bottom-grid { grid-template-columns: 1fr; }
    body.dashboard-page .dash-status-grid { grid-template-columns: repeat(3, minmax(0, 1fr)); }
}

@media (max-width: 820px) {
    body.dashboard-page .dash-hero { align-items: flex-start; flex-direction: column; padding: 22px; }
    body.dashboard-page .dash-quick-btn { width: 100%; }
    body.dashboard-page .dash-kpis { grid-template-columns: repeat(2, minmax(0, 1fr)); }
    body.dashboard-page .dash-panel-head { flex-direction: column; }
    body.dashboard-page .dash-chart-legend { margin-left: 0; }
}

@media (max-width: 560px) {
    body.dashboard-page .dash-wrap { gap: 16px; }
    body.dashboard-page .dash-kpis { grid-template-columns: 1fr; }
    body.dashboard-page .dash-kpi { min-height: auto; }
    body.dashboard-page .dash-hero h1 { font-size: 25px; }
    body.dashboard-page .dash-status-grid { grid-template-columns: repeat(2, minmax(0, 1fr)); }
    body.dashboard-page .dash-payment-layout { grid-template-columns: 1fr; justify-items: center; }
    body.dashboard-page .dash-payment-list { width: 100%; }
    body.dashboard-page .dash-panel-body { padding: 16px; }
    body.dashboard-page .dash-product-row { grid-template-columns: 26px 40px minmax(0, 1fr); }
    body.dashboard-page .dash-product-revenue { grid-column: 3; }
    body.dashboard-page .dash-chart-summary { gap: 14px; }
    body.dashboard-page .dash-chart-metric strong { font-size: 18px; }
    body.dashboard-page #salesChart { height: 260px; }
}

@media (prefers-reduced-motion: reduce) {
    body.dashboard-page .dash-wrap { animation: none; }
    body.dashboard-page .dash-kpi,
    body.dashboard-page .dash-product-row,
    body.dashboard-page .dash-status-card,
    body.dashboard-page .dash-quick-btn { transition: none; }
    body.dashboard-page .dash-kpi:hover,
    body.dashboard-page .dash-product-row:hover,
    body.dashboard-page .dash-status-card:hover,
    body.dashboard-page .dash-quick-btn:hover { transform: none; }
}
</style>

<div class="dash-wrap">
    <section class="dash-hero">
        <div class="dash-hero-left">
            <span class="dash-eyebrow"><?= $icon('cup') ?> Coffee Shop Overview</span>
            <h1>Good <?= htmlspecialchars($greeting, ENT_QUOTES, 'UTF-8') ?>! <span>☕</span></h1>
            <p class="dash-hero-subtitle">Here’s what’s happening in your coffee shop today.</p>
            <div class="dash-hero-meta">
                <span class="dash-meta-pill"><?= $icon('calendar') ?> <?= htmlspecialchars($todayLabel, ENT_QUOTES, 'UTF-8') ?></span>
                <span class="dash-meta-pill"><span class="dash-avatar"><?= htmlspecialchars($initial, ENT_QUOTES, 'UTF-8') ?></span> <?= htmlspecialchars($displayName, ENT_QUOTES, 'UTF-8') ?></span>
            </div>
        </div>
        <div class="dash-hero-actions">
            <a href="<?= BASE_URL ?>/modules/pos/pos.php" class="dash-quick-btn"><?= $icon('plus') ?> New Order</a>
        </div>
    </section>

    <section class="dash-kpis" aria-label="Business overview">
        <?php foreach ($kpis as $kpi): ?>
            <article class="dash-kpi dash-kpi--<?= htmlspecialchars($kpi['tone'], ENT_QUOTES, 'UTF-8') ?>">
                <div class="dash-kpi-top">
                    <span class="dash-kpi-icon"><?= $icon($kpi['icon']) ?></span>
                    <span class="dash-kpi-tone">Live</span>
                </div>
                <span class="dash-kpi-label"><?= htmlspecialchars($kpi['label'], ENT_QUOTES, 'UTF-8') ?></span>
                <strong class="dash-kpi-value"><?= htmlspecialchars($kpi['value'], ENT_QUOTES, 'UTF-8') ?></strong>
                <div class="dash-kpi-footer">
                    <span class="dash-kpi-note"><?= htmlspecialchars($kpi['note'], ENT_QUOTES, 'UTF-8') ?></span>
                    <?= $kpi['trend'] === null ? '' : $trendMarkup((float) $kpi['trend']) ?>
                </div>
            </article>
        <?php endforeach; ?>
    </section>

    <div class="dash-main-grid">
        <section class="dash-panel">
            <div class="dash-panel-head">
                <div class="dash-panel-title">
                    <span class="dash-panel-icon"><?= $icon('chart') ?></span>
                    <div>
                        <h2>Sales Overview</h2>
                        <span class="dash-panel-subtitle">Revenue and order volume from successful payments</span>
                    </div>
                </div>
                <div class="dash-chart-filters" role="group" aria-label="Sales period">
                    <button type="button" class="dash-filter-btn active" data-chart-range="today">Today</button>
                    <button type="button" class="dash-filter-btn" data-chart-range="week">This Week</button>
                    <button type="button" class="dash-filter-btn" data-chart-range="month">This Month</button>
                    <button type="button" class="dash-filter-btn" data-chart-range="year">This Year</button>
                </div>
            </div>
            <div class="dash-panel-body">
                <div class="dash-chart-summary">
                    <div class="dash-chart-metric">
                        <span>Revenue</span>
                        <strong id="chartRevenue"><?= $money(array_sum(array_column($chartData['today'], 'revenue'))) ?></strong>
                    </div>
                    <div class="dash-chart-metric">
                        <span>Orders</span>
                        <strong id="chartOrders"><?= array_sum(array_column($chartData['today'], 'orders')) ?></strong>
                    </div>
                    <div class="dash-chart-legend">
                        <span class="dash-legend-item"><span class="dash-legend-dot revenue"></span> Revenue</span>
                        <span class="dash-legend-item"><span class="dash-legend-dot orders"></span> Orders</span>
                    </div>
                </div>
                <div class="dash-chart-wrap">
                    <svg id="salesChart" viewBox="0 0 900 300" preserveAspectRatio="none" role="img" aria-label="Sales and orders chart"></svg>
                    <div class="dash-chart-tooltip" id="chartTooltip" hidden></div>
                </div>
                <div class="dash-empty dash-empty-wrap" id="chartEmpty" hidden>No successful payments for this period yet.</div>
            </div>
        </section>

        <section class="dash-panel">
            <div class="dash-panel-head">
                <div class="dash-panel-title">
                    <span class="dash-panel-icon"><?= $icon('star') ?></span>
                    <div>
                        <h2>Best-Selling Products</h2>
                        <span class="dash-panel-subtitle">Top 5 by units sold from paid orders</span>
                    </div>
                </div>
            </div>
            <div class="dash-panel-body">
                <?php if (empty($bestSellers)): ?>
                    <p class="dash-empty">No product sales recorded yet.</p>
                <?php else: ?>
                    <div class="dash-product-list">
                        <?php foreach ($bestSellers as $index => $product): ?>
                            <?php
                                $productImage = resolveProductImage(($product['image'] ?? null) ?: null, (string) $product['name'], false);
                                $categoryLabel = trim((string) ($product['category'] ?? ''));
                            ?>
                            <div class="dash-product-row">
                                <span class="dash-rank <?= $index === 0 ? 'first' : '' ?>"><?= $index + 1 ?></span>
                                <span class="dash-product-thumb">
                                    <?php if ($productImage): ?>
                                        <img src="<?= htmlspecialchars($productImage, ENT_QUOTES, 'UTF-8') ?>" alt="">
                                    <?php else: ?>
                                        <?= htmlspecialchars(strtoupper(substr((string) $product['name'], 0, 1)), ENT_QUOTES, 'UTF-8') ?>
                                    <?php endif; ?>
                                </span>
                                <span class="dash-product-info">
                                    <span class="dash-product-name"><?= htmlspecialchars((string) $product['name'], ENT_QUOTES, 'UTF-8') ?></span>
                                    <span class="dash-product-cat"><?= $categoryLabel === '' ? 'Uncategorized' : htmlspecialchars($categoryLabel, ENT_QUOTES, 'UTF-8') ?></span>
                                    <span class="dash-product-units"><strong><?= (int) $product['units'] ?></strong> units sold</span>
                                    <span class="dash-product-revenue"><?= $money($product['revenue']) ?></span>
                                </span>
                            </div>
                        <?php endforeach; ?>
                    </div>
                <?php endif; ?>
            </div>
        </section>
    </div>

    <section class="dash-panel">
        <div class="dash-panel-head">
            <div class="dash-panel-title">
                <span class="dash-panel-icon"><?= $icon('bag') ?></span>
                <div>
                    <h2>Order Status Overview</h2>
                    <span class="dash-panel-subtitle">Current order pipeline · click a status to view orders</span>
                </div>
            </div>
            <a href="<?= BASE_URL ?>/modules/orders/orders.php" class="dash-link">View Orders <?= $icon('arrow') ?></a>
        </div>
        <div class="dash-panel-body">
            <div class="dash-status-grid">
                <?php foreach ($statusMeta as $statusKey => $meta): ?>
                    <a class="dash-status-card <?= htmlspecialchars($meta['tone'], ENT_QUOTES, 'UTF-8') ?>" href="<?= BASE_URL ?>/modules/orders/orders.php?status=<?= htmlspecialchars($statusKey, ENT_QUOTES, 'UTF-8') ?>">
                        <span class="dash-status-icon"><?= $icon($meta['icon']) ?></span>
                        <span>
                            <strong class="dash-status-count"><?= $statusCounts[$statusKey] ?></strong>
                            <span class="dash-status-label"><?= htmlspecialchars($meta['label'], ENT_QUOTES, 'UTF-8') ?></span>
                        </span>
                    </a>
                <?php endforeach; ?>
            </div>
        </div>
    </section>

    <div class="dash-main-grid">
        <section class="dash-panel">
            <div class="dash-panel-head">
                <div class="dash-panel-title">
                    <span class="dash-panel-icon"><?= $icon('card') ?></span>
                    <div>
                        <h2>Recent Transactions</h2>
                        <span class="dash-panel-subtitle">Latest confirmed payments</span>
                    </div>
                </div>
                <a href="<?= BASE_URL ?>/modules/orders/orders.php" class="dash-link">View All Transactions <?= $icon('arrow') ?></a>
            </div>
            <div class="dash-panel-body">
                <?php if (empty($recentTransactions)): ?>
                    <p class="dash-empty">No confirmed transactions yet.</p>
                <?php else: ?>
                    <div class="dash-table-wrap">
                        <table class="dash-table">
                            <thead>
                                <tr>
                                    <th>Order ID</th>
                                    <th>Customer</th>
                                    <th>Date &amp; Time</th>
                                    <th>Total</th>
                                    <th>Payment</th>
                                    <th>Status</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php foreach ($recentTransactions as $transaction): ?>
                                    <?php $payment = $paymentMeta((string) $transaction['payment_method']); ?>
                                    <tr>
                                        <td><strong>#<?= (int) $transaction['order_id'] ?></strong></td>
                                        <td><?= htmlspecialchars((string) $transaction['customer_name'], ENT_QUOTES, 'UTF-8') ?></td>
                                        <td><?= htmlspecialchars(date('M j, g:i A', strtotime((string) $transaction['created_at'])), ENT_QUOTES, 'UTF-8') ?></td>
                                        <td><strong><?= $money($transaction['amount']) ?></strong></td>
                                        <td><span class="dash-badge <?= htmlspecialchars($payment['class'], ENT_QUOTES, 'UTF-8') ?>"><?= htmlspecialchars($payment['label'], ENT_QUOTES, 'UTF-8') ?></span></td>
                                        <td><span class="dash-badge paid">Paid</span></td>
                                    </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                <?php endif; ?>
            </div>
        </section>

        <section class="dash-panel">
            <div class="dash-panel-head">
                <div class="dash-panel-title">
                    <span class="dash-panel-icon"><?= $icon('box') ?></span>
                    <div>
                        <h2>Inventory Overview</h2>
                        <span class="dash-panel-subtitle">Stock health and restock alerts</span>
                    </div>
                </div>
                <a href="<?= BASE_URL ?>/modules/inventory/ingredients.php" class="dash-link">Manage Inventory <?= $icon('arrow') ?></a>
            </div>
            <div class="dash-panel-body">
                <div class="dash-inv-strip">
                    <div class="dash-inv-tile"><span>Total Products</span><strong><?= (int) $inventoryStats['total_products'] ?></strong></div>
                    <div class="dash-inv-tile in"><span>In Stock</span><strong><?= (int) $inventoryStats['in_stock'] ?></strong></div>
                    <div class="dash-inv-tile low"><span>Low Stock</span><strong><?= (int) $inventoryStats['low_stock'] ?></strong></div>
                    <div class="dash-inv-tile out"><span>Out of Stock</span><strong><?= (int) $inventoryStats['out_of_stock'] ?></strong></div>
                </div>
                <?php if (empty($restockItems)): ?>
                    <p class="dash-empty">Everything is well-stocked right now.</p>
                <?php else: ?>
                    <div class="dash-inv-list">
                        <?php foreach ($restockItems as $item): ?>
                            <?php
                                $itemState = (string) $item['state'];
                                $stateLabel = $itemState === 'out' ? 'Out of Stock' : 'Low Stock';
                                $currentStock = (float) $item['stock_quantity'];
                                $minimumStock = (float) $item['min_stock_level'];
                            ?>
                            <div class="dash-inv-row <?= htmlspecialchars($itemState, ENT_QUOTES, 'UTF-8') ?>">
                                <div class="dash-inv-row-top">
                                    <span class="dash-inv-name"><?= htmlspecialchars((string) $item['name'], ENT_QUOTES, 'UTF-8') ?></span>
                                    <span class="dash-inv-state"><span class="dash-state-dot"></span><?= $stateLabel ?></span>
                                </div>
                                <div class="dash-inv-meta"><?= number_format($currentStock, 1) ?> <?= htmlspecialchars((string) $item['unit'], ENT_QUOTES, 'UTF-8') ?> left · min <?= number_format($minimumStock, 1) ?> <?= htmlspecialchars((string) $item['unit'], ENT_QUOTES, 'UTF-8') ?></div>
                            </div>
                        <?php endforeach; ?>
                    </div>
                <?php endif; ?>
            </div>
        </section>
    </div>

    <div class="dash-bottom-grid">
        <section class="dash-panel">
            <div class="dash-panel-head">
                <div class="dash-panel-title">
                    <span class="dash-panel-icon"><?= $icon('chart') ?></span>
                    <div>
                        <h2>Payment Breakdown</h2>
                        <span class="dash-panel-subtitle">Confirmed payments by method</span>
                    </div>
                </div>
            </div>
            <div class="dash-panel-body">
                <div class="dash-payment-layout">
                    <div class="dash-donut-wrap">
                        <svg id="paymentDonut" viewBox="0 0 140 140" role="img" aria-label="Payment method breakdown"></svg>
                        <div class="dash-donut-center">
                            <span>Total</span>
                            <strong id="paymentTotal">₱0.00</strong>
                        </div>
                    </div>
                    <div class="dash-payment-list" id="paymentLegend"></div>
                </div>
                <div class="dash-empty" id="paymentEmpty" hidden>No confirmed payments yet.</div>
            </div>
        </section>

        <section class="dash-panel">
            <div class="dash-panel-head">
                <div class="dash-panel-title">
                    <span class="dash-panel-icon"><?= $icon('clock') ?></span>
                    <div>
                        <h2>Peak Business Hours</h2>
                        <span class="dash-panel-subtitle">Busiest hour from historical orders</span>
                    </div>
                </div>
            </div>
            <div class="dash-panel-body dash-peak-body">
                <div class="dash-peak-hour">
                    <div>
                        <span>Busiest Hour</span>
                        <strong><?= htmlspecialchars($peakHourLabel, ENT_QUOTES, 'UTF-8') ?></strong>
                    </div>
                    <?= $icon('cup') ?>
                </div>
                <div class="dash-peak-metrics">
                    <div class="dash-peak-metric"><span>Orders</span><strong><?= $peakOrders ?></strong></div>
                    <div class="dash-peak-metric"><span>Sales</span><strong><?= $money($peakRevenue) ?></strong></div>
                </div>
                <?php if ($peakOrders === 0): ?>
                    <p class="dash-empty">Peak hour insights appear after your first paid order.</p>
                <?php else: ?>
                    <p class="dash-panel-subtitle">Plan staffing and prep around this high-traffic window.</p>
                <?php endif; ?>
            </div>
        </section>
    </div>
</div>

<script>
(function () {
    const chartData = <?= $chartJson ?>;
    const paymentData = <?= $paymentJson ?>;
    const notifications = <?= $notificationJson ?>;
    const svg = document.getElementById('salesChart');
    const tooltip = document.getElementById('chartTooltip');
    const emptyState = document.getElementById('chartEmpty');
    const revenueLabel = document.getElementById('chartRevenue');
    const ordersLabel = document.getElementById('chartOrders');
    const buttons = Array.from(document.querySelectorAll('[data-chart-range]'));
    const ns = 'http://www.w3.org/2000/svg';
    const width = 900;
    const height = 300;
    const pad = { left: 62, right: 22, top: 18, bottom: 42 };

    function make(name, attrs, text) {
        const node = document.createElementNS(ns, name);
        Object.keys(attrs || {}).forEach(function (key) {
            node.setAttribute(key, String(attrs[key]));
        });
        if (text !== undefined) node.textContent = String(text);
        return node;
    }

    function currency(value) {
        return '₱' + Number(value || 0).toLocaleString('en-PH', { minimumFractionDigits: 2, maximumFractionDigits: 2 });
    }

    function compact(value) {
        const amount = Number(value || 0);
        if (amount >= 1000000) return '₱' + (amount / 1000000).toFixed(1) + 'm';
        if (amount >= 1000) return '₱' + (amount / 1000).toFixed(1) + 'k';
        return '₱' + amount.toFixed(0);
    }

    function showTooltip(event, point) {
        tooltip.replaceChildren();
        const title = document.createElement('strong');
        title.textContent = point.label;
        const revenue = document.createElement('span');
        revenue.textContent = 'Revenue: ' + currency(point.revenue);
        const orders = document.createElement('span');
        orders.textContent = 'Orders: ' + point.orders;
        tooltip.append(title, revenue, orders);
        tooltip.hidden = false;
        const wrap = svg.parentElement.getBoundingClientRect();
        const left = Math.max(8, Math.min(wrap.width - 165, event.clientX - wrap.left + 12));
        const top = Math.max(8, event.clientY - wrap.top - 70);
        tooltip.style.left = left + 'px';
        tooltip.style.top = top + 'px';
    }

    function renderChart(range) {
        const data = chartData[range] || [];
        const plotWidth = width - pad.left - pad.right;
        const plotHeight = height - pad.top - pad.bottom;
        const maxRevenue = Math.max(1, ...data.map(function (item) { return Number(item.revenue) || 0; }));
        const maxOrders = Math.max(1, ...data.map(function (item) { return Number(item.orders) || 0; }));
        const totalRevenue = data.reduce(function (sum, item) { return sum + (Number(item.revenue) || 0); }, 0);
        const totalOrders = data.reduce(function (sum, item) { return sum + (Number(item.orders) || 0); }, 0);

        revenueLabel.textContent = currency(totalRevenue);
        ordersLabel.textContent = String(totalOrders);
        emptyState.hidden = totalRevenue > 0 || totalOrders > 0;
        svg.replaceChildren();
        if (!data.length) return;

        for (let i = 0; i <= 4; i++) {
            const y = pad.top + (plotHeight * i / 4);
            svg.appendChild(make('line', {
                x1: pad.left, y1: y, x2: width - pad.right, y2: y,
                class: 'dash-chart-grid'
            }));
            svg.appendChild(make('text', {
                x: pad.left - 10, y: y + 3.5, 'text-anchor': 'end', class: 'dash-chart-axis-text'
            }, compact(maxRevenue * (1 - i / 4))));
        }

        const slot = plotWidth / data.length;
        const barWidth = Math.max(3, Math.min(18, slot * 0.28));

        data.forEach(function (item, index) {
            const barHeight = (Number(item.orders) / maxOrders) * plotHeight;
            const barX = pad.left + slot * index + (slot - barWidth) / 2;
            svg.appendChild(make('rect', {
                x: barX, y: height - pad.bottom - barHeight, width: barWidth, height: barHeight,
                rx: Math.min(5, barWidth / 2), class: 'dash-chart-bar'
            }));
        });

        const points = data.map(function (item, index) {
            return {
                x: pad.left + slot * index + slot / 2,
                y: height - pad.bottom - (Number(item.revenue) / maxRevenue) * plotHeight
            };
        });

        const linePath = points.map(function (point, index) {
            return (index === 0 ? 'M' : 'L') + ' ' + point.x.toFixed(1) + ' ' + point.y.toFixed(1);
        }).join(' ');
        const areaPath = 'M ' + pad.left + ' ' + (height - pad.bottom) + ' ' +
            points.map(function (point) { return 'L ' + point.x.toFixed(1) + ' ' + point.y.toFixed(1); }).join(' ') +
            ' L ' + points[points.length - 1].x.toFixed(1) + ' ' + (height - pad.bottom) + ' Z';

        svg.appendChild(make('path', { d: areaPath, class: 'dash-chart-area' }));
        svg.appendChild(make('path', { d: linePath, class: 'dash-chart-line' }));

        const labelStep = Math.max(1, Math.ceil(data.length / 8));
        data.forEach(function (item, index) {
            if (index % labelStep === 0 || index === data.length - 1) {
                svg.appendChild(make('text', {
                    x: points[index].x, y: height - pad.bottom + 20, 'text-anchor': 'middle',
                    class: 'dash-chart-axis-text'
                }, item.label));
            }
        });

        data.forEach(function (item, index) {
            svg.appendChild(make('circle', {
                cx: points[index].x, cy: points[index].y, r: 3.5, class: 'dash-chart-dot'
            }));
            const hit = make('circle', {
                cx: points[index].x, cy: points[index].y, r: 13, fill: 'transparent', class: 'dash-chart-hit'
            });
            hit.addEventListener('mouseenter', function (event) { showTooltip(event, item); });
            hit.addEventListener('mousemove', function (event) { showTooltip(event, item); });
            hit.addEventListener('mouseleave', function () { tooltip.hidden = true; });
            svg.appendChild(hit);
        });
    }

    buttons.forEach(function (button) {
        button.addEventListener('click', function () {
            buttons.forEach(function (item) { item.classList.remove('active'); });
            button.classList.add('active');
            tooltip.hidden = true;
            renderChart(button.dataset.chartRange);
        });
    });

    renderChart('today');

    const donut = document.getElementById('paymentDonut');
    const legend = document.getElementById('paymentLegend');
    const paymentTotal = document.getElementById('paymentTotal');
    const paymentEmpty = document.getElementById('paymentEmpty');
    const totalPayment = paymentData.reduce(function (sum, item) { return sum + (Number(item.total) || 0); }, 0);

    donut.replaceChildren();
    legend.replaceChildren();
    paymentTotal.textContent = currency(totalPayment);
    paymentEmpty.hidden = totalPayment > 0;

    donut.appendChild(make('circle', {
        cx: 70, cy: 70, r: 52, fill: 'none', stroke: '#f1e8dd', 'stroke-width': 16
    }));

    if (totalPayment > 0) {
        const circumference = 2 * Math.PI * 52;
        let offset = 0;
        paymentData.forEach(function (item) {
            const amount = Number(item.total) || 0;
            if (amount <= 0) return;
            const length = (amount / totalPayment) * circumference;
            donut.appendChild(make('circle', {
                cx: 70, cy: 70, r: 52, fill: 'none', stroke: item.color,
                'stroke-width': 16, 'stroke-dasharray': length + ' ' + (circumference - length),
                'stroke-dashoffset': -offset, transform: 'rotate(-90 70 70)'
            }));
            offset += length;

            const row = document.createElement('div');
            row.className = 'dash-payment-row';
            const dot = document.createElement('span');
            dot.className = 'dash-payment-dot';
            dot.style.background = item.color;
            const info = document.createElement('span');
            const name = document.createElement('span');
            name.className = 'dash-payment-name';
            name.textContent = item.label;
            const meta = document.createElement('span');
            meta.className = 'dash-payment-meta';
            meta.textContent = item.orders + (item.orders === 1 ? ' order' : ' orders');
            info.append(name, meta);
            const value = document.createElement('span');
            value.className = 'dash-payment-value';
            value.textContent = currency(amount);
            const percent = document.createElement('span');
            percent.className = 'dash-payment-percent';
            percent.textContent = ((amount / totalPayment) * 100).toFixed(1) + '%';
            value.appendChild(percent);
            row.append(dot, info, value);
            legend.appendChild(row);
        });
    }

    const bell = document.querySelector('.navbar-notif');
    if (bell && notifications.length) {
        const panel = document.createElement('div');
        panel.className = 'dash-notif-panel';
        panel.hidden = true;
        const head = document.createElement('div');
        head.className = 'dash-notif-head';
        head.textContent = 'Notifications';
        panel.appendChild(head);

        notifications.forEach(function (item) {
            const link = document.createElement('a');
            link.className = 'dash-notif-item';
            link.href = item.url;
            const title = document.createElement('span');
            title.className = 'dash-notif-title';
            const tone = document.createElement('span');
            tone.className = 'dash-notif-tone ' + (item.tone || 'info');
            const label = document.createElement('span');
            label.textContent = item.title;
            title.append(label, tone);
            const body = document.createElement('span');
            body.className = 'dash-notif-body';
            body.textContent = item.body;
            const time = document.createElement('span');
            time.className = 'dash-notif-time';
            time.textContent = item.time;
            link.append(title, body, time);
            panel.appendChild(link);
        });

        bell.parentElement.appendChild(panel);
        bell.addEventListener('click', function (event) {
            event.preventDefault();
            panel.hidden = !panel.hidden;
        });
        document.addEventListener('click', function (event) {
            if (!bell.contains(event.target) && !panel.contains(event.target)) {
                panel.hidden = true;
            }
        });
    }
})();
</script>

<?php require_once __DIR__ . '/../../includes/dashboard_footer.php'; ?>
