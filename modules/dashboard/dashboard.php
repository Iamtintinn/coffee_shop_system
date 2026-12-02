<?php
require_once __DIR__ . '/../../config/session.php';
require_once __DIR__ . '/../../config/constants.php';
require_once __DIR__ . '/../../config/database.php';
require_once __DIR__ . '/../../includes/functions.php';

require_once __DIR__ . '/../../includes/auth.php';
requireLogin();

$activeRole = currentRole();
if ($activeRole === 'cook' || $activeRole === 'cashier') {
    $page_title = $activeRole === 'cook' ? 'Cook Dashboard' : 'Cashier Dashboard';
    require_once __DIR__ . '/../../includes/dashboard_header.php';
    require __DIR__ . '/' . ($activeRole === 'cook' ? 'cook_dashboard.php' : 'cashier_dashboard.php');
    require_once __DIR__ . '/../../includes/dashboard_footer.php';
    exit;
}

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

$bestSellerMaxUnits = 1;
foreach ($bestSellers as $sellerRow) {
    $bestSellerMaxUnits = max($bestSellerMaxUnits, (int) $sellerRow['units']);
}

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

$weekOrders = (int) array_sum(array_column($chartData['week'], 'orders'));
$weekRevenue = (float) array_sum(array_column($chartData['week'], 'revenue'));
$weekMaxOrders = 1;
foreach ($chartData['week'] as $weekPoint) {
    $weekMaxOrders = max($weekMaxOrders, (int) $weekPoint['orders']);
}

$ordersToday = (int) $orderStats['orders_today'];
$completedToday = (int) $orderStats['completed_today'];
$orderPulsePercent = $ordersToday > 0 ? (int) round(($completedToday / $ordersToday) * 100) : 0;
$orderPulsePercent = max(0, min(100, $orderPulsePercent));
$ringCircumference = 2 * M_PI * 40;
$orderPulseDash = $ringCircumference * ($orderPulsePercent / 100);

$pantryTotal = (int) $inventoryStats['total_ingredients'];
$pantryIn = (int) $inventoryStats['in_stock'];
$pantryLow = (int) $inventoryStats['low_stock'];
$pantryOut = (int) $inventoryStats['out_of_stock'];
$pantryBase = max(1, $pantryTotal);
$pantryInPercent = $pantryTotal > 0 ? round(($pantryIn / $pantryBase) * 100, 1) : 0;
$pantryLowPercent = $pantryTotal > 0 ? round(($pantryLow / $pantryBase) * 100, 1) : 0;
$pantryOutPercent = $pantryTotal > 0 ? max(0, round(100 - $pantryInPercent - $pantryLowPercent, 1)) : 0;

$paymentColors = [
    'cash' => '#d8957a',
    'qrph' => '#91bfa9',
    'gcash' => '#e9c27e',
    'card' => '#ac9bd3',
    'maya' => '#e3a2a8',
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

<link href="<?= BASE_URL ?>/assets/payment-breakdown/payment-breakdown.css?v=<?= @filemtime(__DIR__ . '/../../assets/payment-breakdown/payment-breakdown.css') ?: '1' ?>" rel="stylesheet">

<style>
@import url('https://fonts.googleapis.com/css2?family=Baloo+2:wght@500;600;700;800&family=Poppins:wght@400;500;600;700&display=swap');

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
    --dash-lilac: #9a85bd;
    --dash-lilac-soft: #f0eafb;
    --dash-sky: #7f9fc4;
    --dash-sky-soft: #e8f1fb;
    --dash-pink: #d98fa4;
    --dash-pink-soft: #fbe9ef;
    --dash-mint: #8fbdae;
    --dash-mint-soft: #e8f5ef;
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

body.dashboard-page .dash-hero::before {
    animation: dashOrbit 28s linear infinite;
}

body.dashboard-page .dash-hero::after {
    position: absolute;
    top: -84px;
    right: 7%;
    width: 230px;
    height: 230px;
    border-radius: 50%;
    background: radial-gradient(circle, rgba(206, 188, 235, 0.42) 0%, rgba(255, 255, 255, 0) 68%);
    filter: blur(8px);
    content: '';
    pointer-events: none;
    animation: dashBlobFloat 10s ease-in-out infinite;
}

body.dashboard-page .dash-hero h1 span {
    transform-origin: 50% 80%;
    animation: dashCupBounce 3.6s ease-in-out infinite;
}

body.dashboard-page .dash-eyebrow svg {
    animation: dashIconFloat 4.8s ease-in-out infinite;
}

body.dashboard-page .dash-hero-actions {
    display: flex;
    align-items: center;
    justify-content: flex-end;
    gap: 18px;
}

body.dashboard-page .dash-hero-mascot {
    position: relative;
    display: grid;
    place-items: center;
    flex: 0 0 118px;
    width: 118px;
    height: 118px;
}

body.dashboard-page .dash-hero-mascot img {
    position: relative;
    z-index: 1;
    width: 92px;
    height: 92px;
    filter: drop-shadow(0 16px 22px rgba(94, 58, 34, 0.22));
    animation: dashMascotFloat 4.8s ease-in-out infinite;
}

body.dashboard-page .dash-mascot-halo {
    position: absolute;
    inset: 8px;
    border-radius: 50%;
    background: conic-gradient(from 0deg, rgba(246, 210, 180, 0.58), rgba(231, 215, 248, 0.5), rgba(210, 235, 222, 0.55), rgba(246, 210, 180, 0.58));
    filter: blur(10px);
    animation: dashHaloSpin 12s linear infinite;
}

body.dashboard-page .dash-hero-mascot::before {
    position: absolute;
    inset: 2px;
    border: 1px dashed rgba(201, 123, 80, 0.38);
    border-radius: 50%;
    content: '';
    animation: dashOrbit 20s linear infinite;
}

body.dashboard-page .dash-hero-mascot::after {
    position: absolute;
    top: 4px;
    right: 18px;
    width: 8px;
    height: 8px;
    border-radius: 50%;
    background: var(--dash-lilac);
    box-shadow: 0 0 0 5px rgba(154, 133, 189, 0.12);
    content: '';
    animation: dashTwinkle 3.2s ease-in-out infinite;
}

body.dashboard-page .dash-mascot-spark {
    position: absolute;
    z-index: 2;
    color: #cf9d58;
    font-size: 16px;
    line-height: 1;
    text-shadow: 0 2px 8px rgba(84, 49, 27, 0.14);
    animation: dashTwinkle 2.8s ease-in-out infinite;
}

body.dashboard-page .dash-mascot-spark--one {
    top: 12px;
    left: 10px;
    animation-delay: 0.3s;
}

body.dashboard-page .dash-mascot-spark--two {
    right: 8px;
    bottom: 14px;
    font-size: 12px;
    animation-delay: 1.1s;
}

body.dashboard-page .dash-signals {
    display: grid;
    grid-template-columns: repeat(3, minmax(0, 1fr));
    gap: 16px;
}

body.dashboard-page .dash-signal {
    position: relative;
    overflow: hidden;
    min-height: 192px;
    padding: 17px 18px;
    border: 1px solid rgba(255, 255, 255, 0.9);
    border-radius: 22px;
    box-shadow: var(--dash-shadow);
    animation: dashCardIn 0.55s cubic-bezier(0.2, 0.9, 0.25, 1) both;
    transition: transform 0.24s ease, box-shadow 0.24s ease;
}

body.dashboard-page .dash-signal--rhythm {
    background: linear-gradient(145deg, #fff7ef 0%, #f8ecf6 58%, #eef4f0 100%);
}

body.dashboard-page .dash-signal--pulse {
    background: linear-gradient(145deg, #f4f9f0 0%, #e9f2fb 58%, #f6f0fb 100%);
    animation-delay: 0.08s;
}

body.dashboard-page .dash-signal--pantry {
    background: linear-gradient(145deg, #fff8e9 0%, #fdeef2 60%, #f2eefb 100%);
    animation-delay: 0.16s;
}

body.dashboard-page .dash-signal:hover {
    box-shadow: 0 20px 42px rgba(88, 58, 36, 0.14);
    transform: translateY(-4px);
}

body.dashboard-page .dash-signal::before {
    position: absolute;
    top: -36px;
    right: -30px;
    width: 130px;
    height: 130px;
    border-radius: 50%;
    background: radial-gradient(circle, rgba(255, 255, 255, 0.85) 0%, rgba(255, 255, 255, 0) 70%);
    content: '';
    pointer-events: none;
}

body.dashboard-page .dash-signal::after {
    position: absolute;
    top: 14px;
    right: 16px;
    color: rgba(185, 113, 63, 0.58);
    font-size: 11px;
    content: '✦';
    animation: dashTwinkle 3.6s ease-in-out infinite;
}

body.dashboard-page .dash-signal-head {
    position: relative;
    z-index: 1;
    display: flex;
    align-items: center;
    gap: 8px;
    color: var(--dash-muted);
    font-size: 9.5px;
    font-weight: 700;
    letter-spacing: 0.13em;
    text-transform: uppercase;
}

body.dashboard-page .dash-signal-icon {
    display: inline-flex;
    align-items: center;
    justify-content: center;
    width: 30px;
    height: 30px;
    border: 1px solid rgba(255, 255, 255, 0.9);
    border-radius: 10px;
    background: rgba(255, 255, 255, 0.55);
    box-shadow: 0 5px 14px -10px rgba(88, 58, 36, 0.3);
    color: var(--dash-lilac);
    animation: dashIconFloat 5.6s ease-in-out infinite;
}

body.dashboard-page .dash-signal--pulse .dash-signal-icon {
    color: var(--dash-sage);
    animation-delay: 0.6s;
}

body.dashboard-page .dash-signal--pantry .dash-signal-icon {
    color: #b98645;
    animation-delay: 1.1s;
}

body.dashboard-page .dash-signal-icon svg {
    width: 15px;
    height: 15px;
}

body.dashboard-page .dash-signal-main {
    position: relative;
    z-index: 1;
    display: flex;
    align-items: baseline;
    gap: 5px;
    margin-top: 14px;
}

body.dashboard-page .dash-signal-main strong {
    color: var(--dash-ink);
    font-size: 28px;
    font-weight: 700;
    letter-spacing: -1px;
    line-height: 1;
}

body.dashboard-page .dash-signal-main span {
    color: var(--dash-muted);
    font-size: 10.5px;
    font-weight: 600;
}

body.dashboard-page .dash-signal-copy {
    position: relative;
    z-index: 1;
    margin: 5px 0 0;
    color: var(--dash-muted);
    font-size: 10.5px;
    line-height: 1.4;
}

body.dashboard-page .dash-signal-bars {
    position: relative;
    z-index: 1;
    display: grid;
    grid-template-columns: repeat(7, minmax(0, 1fr));
    align-items: end;
    gap: 5px;
    height: 70px;
    margin-top: 12px;
}

body.dashboard-page .dash-signal-bar-col {
    display: flex;
    flex-direction: column;
    align-items: center;
    justify-content: flex-end;
    gap: 5px;
    height: 100%;
}

body.dashboard-page .dash-signal-bar {
    width: 100%;
    max-width: 17px;
    height: var(--bar-height);
    max-height: calc(100% - 12px);
    flex-shrink: 0;
    border-radius: 999px 999px 4px 4px;
    background: linear-gradient(180deg, #e2b7e8, #d28fb4 48%, #c97b50);
    box-shadow: inset 0 1px rgba(255, 255, 255, 0.55), 0 3px 8px -5px rgba(88, 58, 36, 0.38);
    transform-origin: bottom;
    animation: dashBarGrow 0.8s cubic-bezier(0.2, 0.9, 0.25, 1.1) both;
    animation-delay: calc(0.25s + var(--bar-delay));
}

body.dashboard-page .dash-signal-bar-col small {
    color: var(--dash-muted);
    font-size: 7.5px;
    font-weight: 600;
    letter-spacing: 0.02em;
}

body.dashboard-page .dash-pulse-layout {
    position: relative;
    z-index: 1;
    display: flex;
    align-items: center;
    gap: 14px;
    margin-top: 12px;
}

body.dashboard-page .dash-signal-ring-wrap {
    position: relative;
    display: grid;
    place-items: center;
    flex: 0 0 110px;
    width: 110px;
    height: 110px;
}

body.dashboard-page .dash-signal-ring {
    position: absolute;
    inset: 0;
    width: 100%;
    height: 100%;
    transform: rotate(-90deg);
}

body.dashboard-page .dash-ring-track {
    stroke: rgba(125, 161, 132, 0.14);
}

body.dashboard-page .dash-ring-progress {
    animation: dashRingDraw 1.3s cubic-bezier(0.2, 0.9, 0.25, 1) 0.35s both;
}

body.dashboard-page .dash-signal-ring-value {
    position: relative;
    z-index: 1;
    color: var(--dash-ink);
    font-size: 22px;
    font-weight: 700;
    letter-spacing: -0.6px;
}

body.dashboard-page .dash-pulse-copy {
    display: flex;
    flex-direction: column;
    gap: 4px;
    min-width: 0;
}

body.dashboard-page .dash-pulse-copy strong {
    color: var(--dash-ink);
    font-size: 14px;
    font-weight: 700;
    letter-spacing: -0.2px;
}

body.dashboard-page .dash-pulse-copy span {
    color: var(--dash-muted);
    font-size: 10px;
    line-height: 1.5;
}

body.dashboard-page .dash-pantry-bar {
    position: relative;
    z-index: 1;
    display: flex;
    gap: 2px;
    height: 12px;
    padding: 2px;
    margin-top: 13px;
    overflow: hidden;
    border-radius: 999px;
    background: rgba(255, 255, 255, 0.55);
    box-shadow: inset 0 0 0 1px rgba(139, 105, 78, 0.08);
}

body.dashboard-page .dash-pantry-bar span {
    display: block;
    flex: 0 0 var(--seg);
    height: 100%;
    min-width: 0;
    border-radius: 999px;
    transform-origin: left;
    animation: dashSegmentGrow 0.8s cubic-bezier(0.2, 0.9, 0.25, 1) 0.3s both;
}

body.dashboard-page .dash-pantry-bar .in {
    background: linear-gradient(90deg, #a9d0ba, #7da184);
}

body.dashboard-page .dash-pantry-bar .low {
    background: linear-gradient(90deg, #f2d7a5, #e0b16a);
}

body.dashboard-page .dash-pantry-bar .out {
    background: linear-gradient(90deg, #f2b9b4, #d47c74);
}

body.dashboard-page .dash-pantry-legend {
    position: relative;
    z-index: 1;
    display: flex;
    flex-wrap: wrap;
    gap: 10px;
    margin-top: 10px;
    color: var(--dash-muted);
    font-size: 9px;
    font-weight: 600;
}

body.dashboard-page .dash-pantry-legend span {
    display: inline-flex;
    align-items: center;
    gap: 5px;
}

body.dashboard-page .dash-pantry-legend i {
    display: inline-block;
    width: 7px;
    height: 7px;
    border-radius: 50%;
}

body.dashboard-page .dash-pantry-legend i.in { background: var(--dash-sage); }
body.dashboard-page .dash-pantry-legend i.low { background: #e0b16a; }
body.dashboard-page .dash-pantry-legend i.out { background: var(--dash-danger); }

body.dashboard-page .dash-panel-icon--peach { background: linear-gradient(135deg, #fbe8dc, #f7d6e6); color: #b96f45; }
body.dashboard-page .dash-panel-icon--pink { background: linear-gradient(135deg, #fde9ef, #f4dff2); color: #b96f87; }
body.dashboard-page .dash-panel-icon--sage { background: linear-gradient(135deg, #e7f2e8, #e8f3ee); color: #5f805f; }
body.dashboard-page .dash-panel-icon--sky { background: linear-gradient(135deg, #e8f1fb, #eef0fb); color: #6484ad; }
body.dashboard-page .dash-panel-icon--butter { background: linear-gradient(135deg, #fbf0dc, #f9eadf); color: #a8843f; }
body.dashboard-page .dash-panel-icon--lilac { background: linear-gradient(135deg, #efeafb, #e8ecfb); color: #7b68ad; }
body.dashboard-page .dash-panel-icon--mint { background: linear-gradient(135deg, #e8f5ef, #edf4e6); color: #5f8f7c; }

body.dashboard-page .dash-kpi {
    animation: dashCardIn 0.55s cubic-bezier(0.2, 0.9, 0.25, 1) both;
}

body.dashboard-page .dash-kpi:nth-child(1) { animation-delay: 0.03s; }
body.dashboard-page .dash-kpi:nth-child(2) { animation-delay: 0.07s; }
body.dashboard-page .dash-kpi:nth-child(3) { animation-delay: 0.11s; }
body.dashboard-page .dash-kpi:nth-child(4) { animation-delay: 0.15s; }
body.dashboard-page .dash-kpi:nth-child(5) { animation-delay: 0.19s; }
body.dashboard-page .dash-kpi:nth-child(6) { animation-delay: 0.23s; }

body.dashboard-page .dash-kpi::after {
    animation: dashKpiBlob 8s ease-in-out infinite;
}

body.dashboard-page .dash-kpi:hover .dash-kpi-icon {
    animation: dashWiggle 0.55s ease;
}

body.dashboard-page .dash-panel {
    position: relative;
    animation: dashCardIn 0.55s cubic-bezier(0.2, 0.9, 0.25, 1) both;
}

body.dashboard-page .dash-panel::before {
    position: absolute;
    top: 0;
    right: 24px;
    left: 24px;
    height: 2px;
    border-radius: 999px;
    background: linear-gradient(90deg, transparent, rgba(201, 123, 80, 0.36), rgba(154, 133, 189, 0.28), transparent);
    content: '';
    opacity: 0.75;
    pointer-events: none;
}

body.dashboard-page .dash-chart-line {
    stroke-dasharray: 2400;
    stroke-dashoffset: 2400;
    animation: dashLineDraw 1.45s ease 0.25s forwards;
}

body.dashboard-page .dash-chart-area {
    animation: dashAreaIn 0.8s ease 0.45s both;
}

body.dashboard-page .dash-chart-bar {
    transform-box: fill-box;
    transform-origin: center bottom;
    animation: dashBarRise 0.75s cubic-bezier(0.2, 0.9, 0.25, 1) both;
}

body.dashboard-page .dash-chart-dot {
    transform-box: fill-box;
    transform-origin: center;
    animation: dashDotPop 0.45s cubic-bezier(0.2, 0.9, 0.25, 1.15) 0.95s both;
}

body.dashboard-page #paymentDonut {
    transform-origin: center;
    animation: dashDonutIn 0.85s cubic-bezier(0.2, 0.9, 0.25, 1) both;
}

body.dashboard-page .dash-status-card {
    animation: dashCardIn 0.5s cubic-bezier(0.2, 0.9, 0.25, 1) both;
}

body.dashboard-page .dash-status-card:nth-child(1) { animation-delay: 0.04s; }
body.dashboard-page .dash-status-card:nth-child(2) { animation-delay: 0.08s; }
body.dashboard-page .dash-status-card:nth-child(3) { animation-delay: 0.12s; }
body.dashboard-page .dash-status-card:nth-child(4) { animation-delay: 0.16s; }
body.dashboard-page .dash-status-card:nth-child(5) { animation-delay: 0.2s; }

body.dashboard-page .dash-status-icon {
    transition: transform 0.22s ease, box-shadow 0.22s ease;
}

body.dashboard-page .dash-status-card:hover .dash-status-icon {
    box-shadow: 0 8px 18px -12px currentColor;
    transform: rotate(-5deg) scale(1.08);
}

@keyframes dashCardIn {
    from { opacity: 0; transform: translateY(10px) scale(0.985); }
    to { opacity: 1; transform: translateY(0) scale(1); }
}

@keyframes dashOrbit {
    to { transform: rotate(360deg); }
}

@keyframes dashBlobFloat {
    0%, 100% { transform: translate3d(0, 0, 0) scale(1); }
    50% { transform: translate3d(-12px, 16px, 0) scale(1.08); }
}

@keyframes dashCupBounce {
    0%, 100% { transform: rotate(-12deg) translateY(0); }
    50% { transform: rotate(-6deg) translateY(-3px); }
}

@keyframes dashMascotFloat {
    0%, 100% { transform: translateY(0) rotate(-2deg); }
    50% { transform: translateY(-7px) rotate(2deg); }
}

@keyframes dashHaloSpin {
    to { transform: rotate(360deg); }
}

@keyframes dashTwinkle {
    0%, 100% { opacity: 0.3; transform: scale(0.85) rotate(0); }
    50% { opacity: 1; transform: scale(1.15) rotate(18deg); }
}

@keyframes dashIconFloat {
    0%, 100% { transform: translateY(0); }
    50% { transform: translateY(-3px); }
}

@keyframes dashBarGrow {
    from { opacity: 0.3; transform: scaleY(0); }
    to { opacity: 1; transform: scaleY(1); }
}

@keyframes dashRingDraw {
    from { stroke-dasharray: 0 252; }
}

@keyframes dashSegmentGrow {
    from { opacity: 0.35; transform: scaleX(0); }
    to { opacity: 1; transform: scaleX(1); }
}

@keyframes dashWiggle {
    0%, 100% { transform: rotate(0); }
    30% { transform: rotate(-7deg); }
    65% { transform: rotate(5deg); }
}

@keyframes dashLineDraw {
    to { stroke-dashoffset: 0; }
}

@keyframes dashAreaIn {
    from { opacity: 0; }
    to { opacity: 1; }
}

@keyframes dashBarRise {
    from { opacity: 0.25; transform: scaleY(0); }
    to { opacity: 1; transform: scaleY(1); }
}

@keyframes dashDotPop {
    from { opacity: 0; transform: scale(0.2); }
    to { opacity: 1; transform: scale(1); }
}

@keyframes dashDonutIn {
    from { opacity: 0; transform: rotate(-25deg) scale(0.92); }
    to { opacity: 1; transform: rotate(0) scale(1); }
}

@keyframes dashKpiBlob {
    0%, 100% { transform: scale(1) translate(0, 0); }
    50% { transform: scale(1.12) translate(-4px, -6px); }
}

body.dashboard-page.dark-mode .dash-signal {
    border-color: rgba(255, 255, 255, 0.08);
    background: linear-gradient(145deg, rgba(57, 42, 34, 0.96), rgba(41, 31, 26, 0.96));
}

body.dashboard-page.dark-mode .dash-signal-icon {
    border-color: rgba(255, 255, 255, 0.08);
    background: rgba(255, 255, 255, 0.07);
}

body.dashboard-page.dark-mode .dash-signal-main strong,
body.dashboard-page.dark-mode .dash-pulse-copy strong,
body.dashboard-page.dark-mode .dash-signal-ring-value {
    color: #fff4e8;
}

body.dashboard-page.dark-mode .dash-ring-track {
    stroke: rgba(255, 255, 255, 0.12);
}

body.dashboard-page.dark-mode .dash-pantry-bar {
    background: rgba(255, 255, 255, 0.07);
}

body.dashboard-page.dark-mode .dash-panel::before {
    opacity: 0.5;
}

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

@media (max-width: 1180px) {
    body.dashboard-page .dash-signals { grid-template-columns: repeat(2, minmax(0, 1fr)); }
    body.dashboard-page .dash-signal--pantry { grid-column: span 2; }
}

@media (max-width: 820px) {
    body.dashboard-page .dash-hero-actions { width: 100%; justify-content: space-between; }
    body.dashboard-page .dash-hero-actions .dash-quick-btn { flex: 1; width: auto; }
}

@media (max-width: 720px) {
    body.dashboard-page .dash-signals { grid-template-columns: 1fr; }
    body.dashboard-page .dash-signal--pantry { grid-column: auto; }
}

@media (max-width: 560px) {
    body.dashboard-page .dash-hero-actions { flex-direction: column; align-items: stretch; gap: 10px; }
    body.dashboard-page .dash-hero-mascot { align-self: center; flex-basis: 96px; width: 96px; height: 96px; }
    body.dashboard-page .dash-hero-mascot img { width: 76px; height: 76px; }
    body.dashboard-page .dash-hero-actions .dash-quick-btn { width: 100%; }
    body.dashboard-page .dash-signal { min-height: 182px; }
}

@media (prefers-reduced-motion: reduce) {
    body.dashboard-page .dash-hero::before,
    body.dashboard-page .dash-hero::after,
    body.dashboard-page .dash-hero h1 span,
    body.dashboard-page .dash-eyebrow svg,
    body.dashboard-page .dash-hero-mascot img,
    body.dashboard-page .dash-hero-mascot::before,
    body.dashboard-page .dash-hero-mascot::after,
    body.dashboard-page .dash-mascot-halo,
    body.dashboard-page .dash-mascot-spark,
    body.dashboard-page .dash-signal,
    body.dashboard-page .dash-signal::after,
    body.dashboard-page .dash-signal-icon,
    body.dashboard-page .dash-signal-bar,
    body.dashboard-page .dash-ring-progress,
    body.dashboard-page .dash-pantry-bar span,
    body.dashboard-page .dash-kpi,
    body.dashboard-page .dash-kpi::after,
    body.dashboard-page .dash-panel,
    body.dashboard-page .dash-chart-line,
    body.dashboard-page .dash-chart-area,
    body.dashboard-page .dash-chart-bar,
    body.dashboard-page .dash-chart-dot,
    body.dashboard-page #paymentDonut,
    body.dashboard-page .dash-status-card {
        animation: none !important;
    }

    body.dashboard-page .dash-chart-line { stroke-dasharray: none; stroke-dashoffset: 0; }
    body.dashboard-page .dash-wrap { animation: none; }
    body.dashboard-page .dash-kpi,
    body.dashboard-page .dash-product-row,
    body.dashboard-page .dash-status-card,
    body.dashboard-page .dash-quick-btn,
    body.dashboard-page .dash-signal { transition: none; }
    body.dashboard-page .dash-signal:hover,
    body.dashboard-page .dash-kpi:hover,
    body.dashboard-page .dash-product-row:hover,
    body.dashboard-page .dash-status-card:hover,
    body.dashboard-page .dash-quick-btn:hover { transform: none; }
    body.dashboard-page .dash-status-card:hover .dash-status-icon { transform: none; }
}


/* ============================================================
   Café scrapbook refresh — pastel paper, washi tape, stickers
   ============================================================ */

body.dashboard-page .dashboard-content {
    background:
        radial-gradient(circle at 0% 0%, rgba(255, 255, 255, 0.96), transparent 30%),
        radial-gradient(circle at 100% 2%, rgba(247, 196, 210, 0.2), transparent 30%),
        radial-gradient(circle at 78% 92%, rgba(186, 215, 198, 0.18), transparent 34%),
        radial-gradient(rgba(172, 139, 110, 0.11) 1px, transparent 1.3px) 0 0 / 22px 22px,
        linear-gradient(180deg, #fcf7f0, #f8f0e6);
    background-attachment: fixed;
}

body.dashboard-page .dash-wrap {
    gap: 26px;
}

body.dashboard-page .dash-hero {
    border: 1px dashed rgba(173, 124, 90, 0.34);
    border-radius: 34px 22px 30px 24px;
    background:
        radial-gradient(circle at 88% 16%, rgba(255, 255, 255, 0.9) 0 76px, transparent 77px),
        radial-gradient(circle at 92% 14%, rgba(247, 196, 210, 0.5) 0 106px, transparent 107px),
        repeating-linear-gradient(45deg, rgba(255, 255, 255, 0.34) 0 8px, transparent 8px 16px),
        linear-gradient(135deg, #fffaf2, #f8e5d6 56%, #f3e4f0);
    box-shadow:
        0 20px 44px -18px rgba(112, 74, 46, 0.4),
        inset 0 0 0 7px rgba(255, 255, 255, 0.42);
}

body.dashboard-page .dash-hero::before {
    top: -84px;
    left: auto;
    right: 12%;
    width: 214px;
    height: 214px;
    border: 2px dashed rgba(255, 255, 255, 0.62);
    background: none;
}

body.dashboard-page .dash-eyebrow {
    border: 1px dashed rgba(185, 111, 69, 0.28);
    background:
        repeating-linear-gradient(90deg, rgba(255, 255, 255, 0.36) 0 6px, transparent 6px 12px),
        rgba(255, 255, 255, 0.68);
    box-shadow: 0 4px 10px -6px rgba(88, 58, 36, 0.3);
}

body.dashboard-page .dash-hero h1 {
    font-family: 'Baloo 2', 'Poppins', sans-serif;
    font-weight: 800;
    letter-spacing: -0.6px;
}

body.dashboard-page .dash-quick-btn {
    border-radius: 18px 14px 18px 14px;
    background: linear-gradient(135deg, #e7a57f, #d28478);
    box-shadow: 0 14px 26px -12px rgba(185, 111, 69, 0.7), inset 0 1px rgba(255, 255, 255, 0.5);
    rotate: -1.2deg;
}

body.dashboard-page .dash-quick-btn:hover {
    rotate: 0.6deg;
    transform: translateY(-3px) scale(1.015);
}

body.dashboard-page .dash-mascot-steam {
    position: absolute;
    z-index: 0;
    top: -8px;
    display: flex;
    gap: 6px;
    pointer-events: none;
}

body.dashboard-page .dash-mascot-steam i {
    display: block;
    width: 6px;
    height: 26px;
    border-radius: 999px;
    background: linear-gradient(180deg, rgba(255, 255, 255, 0.95), rgba(255, 255, 255, 0));
    filter: blur(0.6px);
    opacity: 0;
    animation: dashScrapSteam 3.4s ease-in-out infinite;
}

body.dashboard-page .dash-mascot-steam i:nth-child(2) { animation-delay: 0.7s; }
body.dashboard-page .dash-mascot-steam i:nth-child(3) { animation-delay: 1.4s; }

body.dashboard-page .dash-kpi {
    border: 1px dashed rgba(173, 124, 90, 0.26);
    border-radius: 22px 30px 20px 28px / 26px 21px 29px 22px;
    background:
        radial-gradient(circle at 92% 4%, rgba(255, 255, 255, 0.9), transparent 26%),
        linear-gradient(150deg, #fffdf9 0%, #fffdf9 42%, var(--dash-kpi-soft, #f8e6d8) 155%);
    box-shadow: 0 16px 32px -16px rgba(105, 70, 45, 0.32);
}

body.dashboard-page .dash-kpi:nth-child(odd) { rotate: -0.5deg; }
body.dashboard-page .dash-kpi:nth-child(even) { rotate: 0.45deg; }
body.dashboard-page .dash-kpi:hover { rotate: 0deg; }

body.dashboard-page .dash-kpi-icon {
    border-radius: 50% 42% 50% 44%;
    rotate: -4deg;
}

body.dashboard-page .dash-kpi-value {
    font-family: 'Baloo 2', 'Poppins', sans-serif;
    font-weight: 700;
}

body.dashboard-page .dash-signal {
    border: 1px dashed rgba(255, 255, 255, 0.95);
    border-radius: 26px 18px 24px 20px / 20px 26px 19px 24px;
    box-shadow: 0 18px 34px -20px rgba(105, 70, 45, 0.42);
}

body.dashboard-page .dash-signal:nth-child(odd) { rotate: -0.45deg; }
body.dashboard-page .dash-signal:nth-child(even) { rotate: 0.4deg; }
body.dashboard-page .dash-signal:hover { rotate: 0deg; }

body.dashboard-page .dash-signal-main strong,
body.dashboard-page .dash-signal-ring-value {
    font-family: 'Baloo 2', 'Poppins', sans-serif;
    font-weight: 700;
}

body.dashboard-page .dash-panel {
    --tape: #efd0bb;
    --tape-rot: -2.2deg;
    border: 1px solid rgba(255, 255, 255, 0.95);
    border-radius: 30px 18px 28px 20px / 22px 30px 20px 28px;
    background:
        linear-gradient(180deg, rgba(255, 255, 255, 0.72), transparent 130px),
        var(--dash-paper);
    box-shadow:
        0 20px 44px -22px rgba(92, 59, 38, 0.38),
        inset 0 1px rgba(255, 255, 255, 0.9);
    transition: rotate 0.3s ease, box-shadow 0.3s ease;
}

body.dashboard-page .dash-panel:hover {
    box-shadow:
        0 26px 52px -22px rgba(92, 59, 38, 0.44),
        inset 0 1px rgba(255, 255, 255, 0.9);
}

body.dashboard-page .dash-panel--sales { --tape: #f3c9ad; --tape-rot: -2.4deg; }
body.dashboard-page .dash-panel--products { --tape: #e8bfd2; --tape-rot: 2.6deg; }
body.dashboard-page .dash-panel--orders { --tape: #cfe2c9; --tape-rot: -1.6deg; }
body.dashboard-page .dash-panel--transactions { --tape: #c5d8ec; --tape-rot: 2deg; }
body.dashboard-page .dash-panel--inventory { --tape: #f1dfa9; --tape-rot: -2.8deg; }
body.dashboard-page .dash-panel--payments { --tape: #d8ccef; --tape-rot: 2.4deg; }
body.dashboard-page .dash-panel--peak { --tape: #cbe6da; --tape-rot: -1.8deg; }

body.dashboard-page .dash-panel::before {
    top: -9px;
    right: auto;
    left: 28px;
    width: 86px;
    height: 20px;
    border-radius: 3px;
    background:
        repeating-linear-gradient(90deg, rgba(255, 255, 255, 0.34) 0 6px, transparent 6px 12px),
        var(--tape);
    box-shadow: 0 4px 9px -4px rgba(120, 85, 60, 0.42);
    opacity: 0.86;
    transform: rotate(var(--tape-rot));
    transition: transform 0.3s ease, opacity 0.3s ease;
}

body.dashboard-page .dash-panel:hover::before {
    opacity: 1;
    transform: rotate(calc(var(--tape-rot) * -0.55)) scale(1.03);
}

body.dashboard-page .dash-panel::after {
    position: absolute;
    right: -14px;
    bottom: -16px;
    width: 58px;
    height: 58px;
    border-radius: 50%;
    background: var(--tape);
    content: '';
    opacity: 0.16;
    pointer-events: none;
}

body.dashboard-page .dash-panel--orders { animation-delay: 0.06s; }
body.dashboard-page .dash-panel--transactions { animation-delay: 0.12s; }
body.dashboard-page .dash-panel--inventory { animation-delay: 0.16s; }
body.dashboard-page .dash-panel--payments { animation-delay: 0.2s; }
body.dashboard-page .dash-panel--peak { animation-delay: 0.24s; }

body.dashboard-page .dash-panel-head {
    border-bottom: 1px dashed rgba(173, 124, 90, 0.22);
}

body.dashboard-page .dash-panel h2 {
    font-family: 'Baloo 2', 'Poppins', sans-serif;
    font-size: 17px;
    font-weight: 700;
    letter-spacing: -0.2px;
}

body.dashboard-page .dash-panel-icon {
    border-radius: 14px 18px 13px 17px;
    rotate: -4deg;
    box-shadow: 0 6px 12px -8px currentColor;
}

body.dashboard-page .dash-chart-filters {
    border-style: dashed;
    background: #f7eee4;
}

body.dashboard-page .dash-filter-btn.active {
    background: linear-gradient(135deg, #fffdf9, #fbe9dc);
    box-shadow: 0 5px 12px -6px rgba(185, 111, 69, 0.45);
}

body.dashboard-page .dash-chart-metric strong {
    font-family: 'Baloo 2', 'Poppins', sans-serif;
    font-size: 24px;
    font-weight: 700;
}

body.dashboard-page .dash-chart-wrap {
    border: 1px dashed rgba(173, 124, 90, 0.24);
    border-radius: 24px 16px 22px 18px;
    background:
        radial-gradient(circle at 50% 0%, rgba(248, 230, 216, 0.5), transparent 54%),
        #fffdf8;
}

body.dashboard-page .dash-chart-bar { fill: rgba(125, 161, 132, 0.26); }
body.dashboard-page .dash-chart-line { stroke: #d08558; }
body.dashboard-page .dash-chart-dot { fill: #fffdf9; stroke: #d08558; }

body.dashboard-page .dash-product-list { gap: 12px; }

body.dashboard-page .dash-product-row {
    border: 1px dashed rgba(173, 124, 90, 0.24);
    border-radius: 18px 22px 16px 20px;
    background: linear-gradient(135deg, #fffdf9, #fdf7ef);
}

body.dashboard-page .dash-product-row:nth-child(1) {
    background:
        radial-gradient(circle at 96% 10%, rgba(255, 255, 255, 0.8), transparent 38%),
        linear-gradient(135deg, #fff9ef, #fbe7d8);
}

body.dashboard-page .dash-rank {
    border-radius: 50% 44% 50% 42%;
    rotate: -4deg;
}

body.dashboard-page .dash-product-thumb {
    border-radius: 50% 44% 50% 46%;
    rotate: -3deg;
}

body.dashboard-page .dash-product-meter {
    display: block;
    height: 7px;
    margin-top: 7px;
    overflow: hidden;
    border-radius: 999px;
    background: rgba(173, 124, 90, 0.13);
}

body.dashboard-page .dash-product-meter > span {
    display: block;
    width: var(--meter, 20%);
    height: 100%;
    border-radius: inherit;
    background: linear-gradient(90deg, #f0b6c6, #d98fa4 55%, #c97b50);
    box-shadow: inset 0 1px rgba(255, 255, 255, 0.55);
    transform-origin: left;
    animation: dashScrapMeter 0.9s cubic-bezier(0.2, 0.9, 0.25, 1) 0.2s both;
}

body.dashboard-page .dash-product-row:nth-child(2) .dash-product-meter > span { animation-delay: 0.28s; }
body.dashboard-page .dash-product-row:nth-child(3) .dash-product-meter > span { animation-delay: 0.36s; }
body.dashboard-page .dash-product-row:nth-child(4) .dash-product-meter > span { animation-delay: 0.44s; }
body.dashboard-page .dash-product-row:nth-child(5) .dash-product-meter > span { animation-delay: 0.52s; }

body.dashboard-page .dash-inv-tile,
body.dashboard-page .dash-peak-metric {
    border-style: dashed;
    border-radius: 16px 20px 14px 18px;
}

body.dashboard-page .dash-inv-row {
    border-style: dashed;
    border-radius: 16px 20px 14px 18px;
}

body.dashboard-page .dash-inv-meter {
    height: 8px;
    margin-top: 8px;
    overflow: hidden;
    border-radius: 999px;
    background: rgba(173, 124, 90, 0.12);
}

body.dashboard-page .dash-inv-meter > span {
    display: block;
    width: var(--stock, 0%);
    height: 100%;
    border-radius: inherit;
    transform-origin: left;
    animation: dashScrapMeter 0.95s cubic-bezier(0.2, 0.9, 0.25, 1) 0.3s both;
}

body.dashboard-page .dash-inv-row.ok .dash-inv-meter > span { min-width: 10px; background: linear-gradient(90deg, #bfe0cc, #7da184); }
body.dashboard-page .dash-inv-row.low .dash-inv-meter > span { min-width: 10px; background: linear-gradient(90deg, #f6e0b2, #e0b16a); }
body.dashboard-page .dash-inv-row.out .dash-inv-meter { background: repeating-linear-gradient(135deg, rgba(212, 124, 116, 0.22) 0 6px, rgba(212, 124, 116, 0.06) 6px 12px); }
body.dashboard-page .dash-inv-row.out .dash-inv-meter > span { background: linear-gradient(90deg, #f6c4c0, #d47c74); }

body.dashboard-page .dash-status-card {
    border: 1px dashed rgba(173, 124, 90, 0.22);
    border-radius: 20px 26px 18px 24px / 24px 19px 26px 20px;
    background:
        radial-gradient(circle at 90% 8%, rgba(255, 255, 255, 0.85), transparent 38%),
        linear-gradient(150deg, #fffdf9, var(--dash-status-soft, var(--dash-caramel-soft)) 165%);
    box-shadow: 0 14px 28px -18px rgba(92, 59, 38, 0.42);
}

body.dashboard-page .dash-status-card:nth-child(odd) { rotate: -0.6deg; }
body.dashboard-page .dash-status-card:nth-child(even) { rotate: 0.55deg; }
body.dashboard-page .dash-status-card:hover { rotate: 0deg; }

body.dashboard-page .dash-status-icon {
    border-radius: 14px 18px 13px 17px;
    rotate: -5deg;
}

body.dashboard-page .dash-status-count {
    font-family: 'Baloo 2', 'Poppins', sans-serif;
    font-weight: 700;
}

body.dashboard-page .dash-table {
    border-spacing: 0 9px;
}

body.dashboard-page .dash-table th {
    color: #9a8070;
    letter-spacing: 1.1px;
}

body.dashboard-page .dash-table td {
    border-top: 1px dashed rgba(173, 124, 90, 0.22);
    border-bottom: 1px dashed rgba(173, 124, 90, 0.22);
    background: #fffdf8;
}

body.dashboard-page .dash-table tbody tr:nth-child(even) td { background: #fffaf4; }
body.dashboard-page .dash-table tbody tr:hover td { background: #fff4e9; }

body.dashboard-page .dash-payment-row {
    padding: 7px 9px;
    border: 1px dashed rgba(173, 124, 90, 0.18);
    border-radius: 14px 18px 13px 16px;
    background: #fffdf8;
}

body.dashboard-page .dash-donut-wrap::before,
body.dashboard-page .dash-donut-wrap::after {
    position: absolute;
    z-index: 2;
    color: #cf9d58;
    font-size: 14px;
    line-height: 1;
    content: '✦';
    animation: dashTwinkle 3.4s ease-in-out infinite;
}

body.dashboard-page .dash-donut-wrap::before { top: 2px; left: 4px; }
body.dashboard-page .dash-donut-wrap::after { right: 2px; bottom: 6px; font-size: 10px; animation-delay: 1.2s; }

body.dashboard-page .dash-donut-center strong {
    font-family: 'Baloo 2', 'Poppins', sans-serif;
    font-weight: 700;
}

body.dashboard-page .dash-peak-hour {
    border: 1px dashed rgba(173, 124, 90, 0.24);
    border-radius: 20px 26px 18px 24px;
    background:
        radial-gradient(circle at 92% 12%, rgba(255, 255, 255, 0.82), transparent 38%),
        linear-gradient(135deg, #fff7ef, #f8e6d8);
}

body.dashboard-page .dash-peak-hour strong {
    font-family: 'Baloo 2', 'Poppins', sans-serif;
    font-weight: 700;
}

body.dashboard-page.dark-mode .dash-kpi {
    border-color: rgba(255, 255, 255, 0.12);
    background:
        radial-gradient(circle at 92% 4%, rgba(255, 255, 255, 0.06), transparent 26%),
        linear-gradient(150deg, rgba(48, 35, 28, 0.98), rgba(42, 31, 25, 0.98));
}

body.dashboard-page.dark-mode .dash-panel {
    border-color: rgba(255, 255, 255, 0.1);
    background:
        linear-gradient(180deg, rgba(255, 255, 255, 0.03), transparent 130px),
        rgba(42, 31, 25, 0.96);
}

body.dashboard-page.dark-mode .dash-chart-wrap {
    border-color: rgba(255, 255, 255, 0.12);
    background:
        radial-gradient(circle at 50% 0%, rgba(255, 255, 255, 0.04), transparent 54%),
        rgba(52, 38, 29, 0.9);
}

body.dashboard-page.dark-mode .dash-product-row,
body.dashboard-page.dark-mode .dash-product-row:nth-child(1) {
    border-color: rgba(255, 255, 255, 0.1);
    background: linear-gradient(135deg, rgba(54, 39, 30, 0.96), rgba(48, 35, 28, 0.96));
}

body.dashboard-page.dark-mode .dash-product-meter,
body.dashboard-page.dark-mode .dash-inv-meter {
    background: rgba(255, 255, 255, 0.1);
}

body.dashboard-page.dark-mode .dash-status-card {
    border-color: rgba(255, 255, 255, 0.1);
    background:
        radial-gradient(circle at 90% 8%, rgba(255, 255, 255, 0.05), transparent 38%),
        linear-gradient(150deg, rgba(48, 35, 28, 0.98), rgba(42, 31, 25, 0.98));
}

body.dashboard-page.dark-mode .dash-table td,
body.dashboard-page.dark-mode .dash-table tbody tr:nth-child(even) td {
    border-color: rgba(255, 255, 255, 0.1);
    background: rgba(52, 38, 29, 0.9);
}

body.dashboard-page.dark-mode .dash-table tbody tr:hover td { background: rgba(66, 48, 37, 0.96); }

body.dashboard-page.dark-mode .dash-payment-row { background: rgba(52, 38, 29, 0.9); border-color: rgba(255, 255, 255, 0.1); }
body.dashboard-page.dark-mode .dash-peak-hour { background: linear-gradient(135deg, rgba(66, 48, 37, 0.96), rgba(54, 39, 30, 0.96)); border-color: rgba(255, 255, 255, 0.1); }
body.dashboard-page.dark-mode .dash-panel::after { opacity: 0.08; }

body.dashboard-page.dark-mode .dash-chart-metric strong,
body.dashboard-page.dark-mode .dash-table td,
body.dashboard-page.dark-mode .dash-table td strong,
body.dashboard-page.dark-mode .dash-product-units strong,
body.dashboard-page.dark-mode .dash-inv-tile strong,
body.dashboard-page.dark-mode .dash-inv-name,
body.dashboard-page.dark-mode .dash-payment-name,
body.dashboard-page.dark-mode .dash-payment-value,
body.dashboard-page.dark-mode .dash-peak-metric strong,
body.dashboard-page.dark-mode .dash-donut-center strong {
    color: #f6e8d9;
}

body.dashboard-page.dark-mode .dash-table td strong,
body.dashboard-page.dark-mode .dash-payment-value { color: #f2c7a4; }

body.dashboard-page.dark-mode .dash-inv-tile.in strong { color: #b7dcae; }
body.dashboard-page.dark-mode .dash-inv-tile.low strong { color: #f0c177; }
body.dashboard-page.dark-mode .dash-inv-tile.out strong { color: #f0a8a3; }

body.dashboard-page.dark-mode .dash-chart-metric span,
body.dashboard-page.dark-mode .dash-chart-legend,
body.dashboard-page.dark-mode .dash-table th,
body.dashboard-page.dark-mode .dash-inv-tile span,
body.dashboard-page.dark-mode .dash-inv-meta,
body.dashboard-page.dark-mode .dash-payment-meta,
body.dashboard-page.dark-mode .dash-payment-percent,
body.dashboard-page.dark-mode .dash-donut-center span,
body.dashboard-page.dark-mode .dash-peak-hour span,
body.dashboard-page.dark-mode .dash-peak-metric span,
body.dashboard-page.dark-mode .dash-product-cat,
body.dashboard-page.dark-mode .dash-product-units {
    color: #c9b6a5;
}

@keyframes dashScrapMeter {
    from { opacity: 0.35; transform: scaleX(0); }
    to { opacity: 1; transform: scaleX(1); }
}

@keyframes dashScrapSteam {
    0% { opacity: 0; transform: translateY(8px) scale(0.75); }
    30% { opacity: 0.7; }
    100% { opacity: 0; transform: translateY(-24px) scale(1.25); }
}

@media (max-width: 560px) {
    body.dashboard-page .dash-panel { border-radius: 24px 18px 22px 16px; }
    body.dashboard-page .dash-panel::before { left: 16px; width: 64px; height: 16px; }
    body.dashboard-page .dash-kpi:nth-child(odd),
    body.dashboard-page .dash-kpi:nth-child(even),
    body.dashboard-page .dash-status-card:nth-child(odd),
    body.dashboard-page .dash-status-card:nth-child(even),
    body.dashboard-page .dash-signal:nth-child(odd),
    body.dashboard-page .dash-signal:nth-child(even) { rotate: 0deg; }
}

@media (prefers-reduced-motion: reduce) {
    body.dashboard-page .dash-mascot-steam i,
    body.dashboard-page .dash-product-meter > span,
    body.dashboard-page .dash-inv-meter > span,
    body.dashboard-page .dash-donut-wrap::before,
    body.dashboard-page .dash-donut-wrap::after {
        animation: none !important;
    }

    body.dashboard-page .dash-kpi,
    body.dashboard-page .dash-status-card,
    body.dashboard-page .dash-signal { rotate: 0deg !important; }
    body.dashboard-page .dash-quick-btn { rotate: 0deg !important; }
}

body.dashboard-page .dash-inv-name {
    min-width: 0;
    overflow: hidden;
    text-overflow: ellipsis;
    white-space: nowrap;
}

body.dashboard-page .dash-inv-state { flex-shrink: 0; }
body.dashboard-page .dash-status-copy { min-width: 0; }
body.dashboard-page .dash-status-label { line-height: 1.25; }

@media (min-width: 561px) and (max-width: 820px) {
    body.dashboard-page .dash-hero-actions { gap: 16px; }
    body.dashboard-page .dash-hero-actions .dash-quick-btn {
        flex: 0 1 300px;
        width: auto;
        margin-left: auto;
    }
}

@media (max-width: 640px) {
    body.dashboard-page .dash-table-wrap { overflow: visible; }

    body.dashboard-page .dash-table,
    body.dashboard-page .dash-table tbody,
    body.dashboard-page .dash-table tr {
        display: block;
        width: 100%;
    }

    body.dashboard-page .dash-table { border-spacing: 0; }
    body.dashboard-page .dash-table thead { display: none; }

    body.dashboard-page .dash-table tbody {
        display: flex;
        flex-direction: column;
        gap: 10px;
    }

    body.dashboard-page .dash-table tbody tr {
        padding: 8px 13px;
        border: 1px dashed rgba(173, 124, 90, 0.24);
        border-radius: 16px 20px 14px 18px;
        background: #fffdf8;
        box-shadow: 0 12px 24px -20px rgba(92, 59, 38, 0.5);
    }

    body.dashboard-page .dash-table td,
    body.dashboard-page .dash-table tbody tr:nth-child(even) td {
        display: flex;
        align-items: center;
        justify-content: space-between;
        gap: 14px;
        padding: 7px 0;
        border: 0;
        border-bottom: 1px dashed rgba(173, 124, 90, 0.18);
        border-radius: 0;
        background: transparent;
        font-size: 11.5px;
        text-align: right;
        white-space: normal;
    }

    body.dashboard-page .dash-table td:first-child,
    body.dashboard-page .dash-table td:last-child {
        border-right: 0;
        border-left: 0;
        border-radius: 0;
    }

    body.dashboard-page .dash-table td:first-child { padding-top: 0; }
    body.dashboard-page .dash-table td:last-child { padding-bottom: 0; border-bottom: 0; }

    body.dashboard-page .dash-table td::before {
        flex: 0 0 auto;
        color: #9a8070;
        font-size: 9.5px;
        font-weight: 700;
        letter-spacing: 1px;
        text-align: left;
        text-transform: uppercase;
        content: attr(data-label);
    }

    body.dashboard-page .dash-table td > * { text-align: right; }
    body.dashboard-page .dash-table tbody tr:hover { background: #fff4e9; }
    body.dashboard-page .dash-table tbody tr:hover td { background: transparent; }

    body.dashboard-page.dark-mode .dash-table tbody tr {
        border-color: rgba(255, 255, 255, 0.12);
        background: rgba(52, 38, 29, 0.9);
        box-shadow: none;
    }

    body.dashboard-page.dark-mode .dash-table td,
    body.dashboard-page.dark-mode .dash-table tbody tr:nth-child(even) td {
        border-color: rgba(255, 255, 255, 0.1);
        background: transparent;
    }

    body.dashboard-page.dark-mode .dash-table td::before { color: #c9b6a5; }
    body.dashboard-page.dark-mode .dash-table tbody tr:hover { background: rgba(66, 48, 37, 0.96); }
    body.dashboard-page.dark-mode .dash-table tbody tr:hover td { background: transparent; }
}

@media (max-width: 380px) {
    body.dashboard-page .dash-status-grid { gap: 10px; }
    body.dashboard-page .dash-status-card { gap: 9px; padding: 11px 10px; }
    body.dashboard-page .dash-status-icon { flex-basis: 34px; width: 34px; height: 34px; border-radius: 12px; }
    body.dashboard-page .dash-status-icon svg { width: 17px; height: 17px; }
    body.dashboard-page .dash-status-count { font-size: 20px; }
    body.dashboard-page .dash-status-label { font-size: 9.5px; }
}

body.dashboard-page.dark-mode .dash-hero-subtitle {
    color: #d8c4b1;
}

body.dashboard-page.dark-mode .dash-eyebrow {
    border-color: rgba(255, 255, 255, 0.45);
    background:
        repeating-linear-gradient(90deg, rgba(255, 255, 255, 0.36) 0 6px, transparent 6px 12px),
        rgba(255, 250, 244, 0.9);
    color: #8d4e2a;
}

body.dashboard-page.dark-mode .dash-panel-subtitle,
body.dashboard-page.dark-mode .dash-kpi-label,
body.dashboard-page.dark-mode .dash-kpi-note,
body.dashboard-page.dark-mode .dash-signal-head,
body.dashboard-page.dark-mode .dash-signal-main span,
body.dashboard-page.dark-mode .dash-signal-copy,
body.dashboard-page.dark-mode .dash-pulse-copy span,
body.dashboard-page.dark-mode .dash-signal-bar-col small,
body.dashboard-page.dark-mode .dash-pantry-legend,
body.dashboard-page.dark-mode .dash-status-label,
body.dashboard-page.dark-mode .dash-notif-time,
body.dashboard-page.dark-mode .dash-notif-body {
    color: #cbb7a4;
}

body.dashboard-page.dark-mode .dash-kpi-trend.up { color: #b7dcae; }
body.dashboard-page.dark-mode .dash-kpi-trend.down { color: #f0a8a3; }
body.dashboard-page.dark-mode .dash-product-revenue { color: #f2c7a4; }

body.dashboard-page.dark-mode .dash-inv-row.ok .dash-inv-state { color: #b7dcae; }
body.dashboard-page.dark-mode .dash-inv-row.low .dash-inv-state { color: #f0c177; }
body.dashboard-page.dark-mode .dash-inv-row.out .dash-inv-state { color: #f0a8a3; }

body.dashboard-page.dark-mode .dash-chart-filters {
    border-color: rgba(255, 255, 255, 0.12);
    background: rgba(255, 255, 255, 0.055);
}

body.dashboard-page.dark-mode .dash-filter-btn { color: #cbb7a4; }

body.dashboard-page.dark-mode .dash-filter-btn:hover {
    background: rgba(255, 255, 255, 0.09);
    color: #fff4e8;
}

body.dashboard-page.dark-mode .dash-filter-btn.active {
    background: rgba(255, 255, 255, 0.13);
    box-shadow: inset 0 0 0 1px rgba(255, 255, 255, 0.12);
    color: #f6e8d9;
}

body.dashboard-page.dark-mode .dash-empty {
    border-color: rgba(255, 255, 255, 0.12);
    background: rgba(255, 255, 255, 0.045);
    color: #cbb7a4;
}

body.dashboard-page {
    min-width: 0;
}

body.dashboard-page .dashboard-content,
body.dashboard-page .dash-wrap,
body.dashboard-page .dash-panel,
body.dashboard-page .dash-main-grid,
body.dashboard-page .dash-bottom-grid {
    min-width: 0;
}

body.dashboard-page.dark-mode {
    --dash-cream: #171310;
    --dash-paper: #211a15;
    --dash-ink: #f3e7d8;
    --dash-muted: #c9b6a5;
    --dash-brown: #e6d3bf;
    --dash-caramel: #e39b6d;
    --dash-caramel-soft: rgba(201, 123, 80, 0.2);
    --dash-sage-soft: rgba(125, 161, 132, 0.2);
    --dash-warn-soft: rgba(217, 144, 69, 0.2);
    --dash-danger-soft: rgba(207, 111, 104, 0.2);
    --dash-lilac-soft: rgba(154, 133, 189, 0.2);
    --dash-sky-soft: rgba(127, 159, 196, 0.2);
    --dash-pink-soft: rgba(217, 143, 164, 0.2);
    --dash-mint-soft: rgba(143, 189, 174, 0.2);
    --dash-line: rgba(231, 205, 177, 0.14);
    --dash-shadow: 0 14px 36px rgba(0, 0, 0, 0.24);
}

body.dashboard-page.dark-mode .dashboard-content {
    background:
        radial-gradient(circle at 4% 0%, rgba(255, 255, 255, 0.025), transparent 30%),
        radial-gradient(circle at 98% 8%, rgba(201, 123, 80, 0.07), transparent 28%),
        radial-gradient(rgba(231, 205, 177, 0.035) 1px, transparent 1.3px) 0 0 / 22px 22px,
        linear-gradient(180deg, #171310, #1d1713);
    background-attachment: fixed;
}

body.dashboard-page.dark-mode .dash-hero {
    border-color: rgba(231, 205, 177, 0.14);
    background:
        radial-gradient(circle at 90% 14%, rgba(201, 123, 80, 0.12) 0 90px, transparent 91px),
        linear-gradient(135deg, #34251d, #281d17 58%, #30241f);
    box-shadow: var(--dash-shadow), inset 0 1px rgba(255, 255, 255, 0.04);
}

body.dashboard-page.dark-mode .dash-eyebrow,
body.dashboard-page.dark-mode .dash-meta-pill,
body.dashboard-page.dark-mode .dash-kpi-tone {
    border-color: rgba(231, 205, 177, 0.17);
    background: rgba(255, 255, 255, 0.07);
    color: #f0bf98;
}

body.dashboard-page.dark-mode .dash-hero-subtitle,
body.dashboard-page.dark-mode .dash-panel-subtitle,
body.dashboard-page.dark-mode .dash-kpi-label,
body.dashboard-page.dark-mode .dash-kpi-note,
body.dashboard-page.dark-mode .dash-signal-head,
body.dashboard-page.dark-mode .dash-signal-copy,
body.dashboard-page.dark-mode .dash-pulse-copy span,
body.dashboard-page.dark-mode .dash-signal-bar-col small,
body.dashboard-page.dark-mode .dash-pantry-legend,
body.dashboard-page.dark-mode .dash-status-label,
body.dashboard-page.dark-mode .dash-notif-time,
body.dashboard-page.dark-mode .dash-notif-body,
body.dashboard-page.dark-mode .dash-chart-metric span,
body.dashboard-page.dark-mode .dash-chart-legend,
body.dashboard-page.dark-mode .dash-table th,
body.dashboard-page.dark-mode .dash-inv-tile span,
body.dashboard-page.dark-mode .dash-inv-meta,
body.dashboard-page.dark-mode .dash-payment-meta,
body.dashboard-page.dark-mode .dash-payment-percent,
body.dashboard-page.dark-mode .dash-donut-center span,
body.dashboard-page.dark-mode .dash-peak-hour span,
body.dashboard-page.dark-mode .dash-peak-metric span,
body.dashboard-page.dark-mode .dash-product-cat,
body.dashboard-page.dark-mode .dash-product-units {
    color: #c9b6a5;
}

body.dashboard-page.dark-mode .dash-meta-pill,
body.dashboard-page.dark-mode .dash-kpi,
body.dashboard-page.dark-mode .dash-panel,
body.dashboard-page.dark-mode .dash-status-card {
    border-color: rgba(231, 205, 177, 0.13);
}

body.dashboard-page.dark-mode .dash-kpi {
    background:
        radial-gradient(circle at 92% 4%, rgba(255, 255, 255, 0.04), transparent 26%),
        linear-gradient(150deg, #30231c, #251b16);
    box-shadow: var(--dash-shadow);
}

body.dashboard-page.dark-mode .dash-kpi::after {
    opacity: 0.12;
}

body.dashboard-page.dark-mode .dash-kpi-icon,
body.dashboard-page.dark-mode .dash-panel-icon,
body.dashboard-page.dark-mode .dash-status-icon {
    border-color: rgba(231, 205, 177, 0.15);
    background: rgba(255, 255, 255, 0.07);
}

body.dashboard-page.dark-mode .dash-panel-icon--peach,
body.dashboard-page.dark-mode .dash-panel-icon--pink,
body.dashboard-page.dark-mode .dash-panel-icon--sage,
body.dashboard-page.dark-mode .dash-panel-icon--sky,
body.dashboard-page.dark-mode .dash-panel-icon--butter,
body.dashboard-page.dark-mode .dash-panel-icon--lilac,
body.dashboard-page.dark-mode .dash-panel-icon--mint {
    color: #efb184;
}

body.dashboard-page.dark-mode .dash-status-card.warn { --dash-status-color: #f0c177; }
body.dashboard-page.dark-mode .dash-status-card.info { --dash-status-color: #a9c5e8; }
body.dashboard-page.dark-mode .dash-status-card.success { --dash-status-color: #b7dcae; }
body.dashboard-page.dark-mode .dash-status-card.danger { --dash-status-color: #f0a8a3; }

body.dashboard-page.dark-mode .dash-signal,
body.dashboard-page.dark-mode .dash-signal--rhythm,
body.dashboard-page.dark-mode .dash-signal--pulse,
body.dashboard-page.dark-mode .dash-signal--pantry {
    border-color: rgba(231, 205, 177, 0.13);
    background: linear-gradient(145deg, #392a22, #281e18);
}

body.dashboard-page.dark-mode .dash-signal-icon {
    border-color: rgba(231, 205, 177, 0.14);
    background: rgba(255, 255, 255, 0.07);
}

body.dashboard-page.dark-mode .dash-panel {
    background:
        linear-gradient(180deg, rgba(255, 255, 255, 0.025), transparent 130px),
        #211a15;
    box-shadow: var(--dash-shadow), inset 0 1px rgba(255, 255, 255, 0.025);
}

body.dashboard-page.dark-mode .dash-panel-head {
    border-bottom-color: var(--dash-line);
}

body.dashboard-page.dark-mode .dash-chart-filters,
body.dashboard-page.dark-mode .dash-chart-wrap,
body.dashboard-page.dark-mode .dash-product-row,
body.dashboard-page.dark-mode .dash-product-row:nth-child(1),
body.dashboard-page.dark-mode .dash-inv-tile,
body.dashboard-page.dark-mode .dash-inv-row,
body.dashboard-page.dark-mode .dash-peak-metric,
body.dashboard-page.dark-mode .dash-payment-row {
    border-color: var(--dash-line);
    background: #2a211b;
}

body.dashboard-page.dark-mode .dash-filter-btn {
    color: #c9b6a5;
}

body.dashboard-page.dark-mode .dash-filter-btn:hover,
body.dashboard-page.dark-mode .dash-filter-btn.active {
    background: #403026;
    color: #fff0e2;
}

body.dashboard-page.dark-mode .dash-chart-grid {
    stroke: rgba(231, 205, 177, 0.14);
}

body.dashboard-page.dark-mode .dash-chart-axis-text {
    fill: #c9b6a5;
}

body.dashboard-page.dark-mode .dash-chart-dot {
    fill: #2a211b;
}

body.dashboard-page.dark-mode .dash-table td,
body.dashboard-page.dark-mode .dash-table tbody tr:nth-child(even) td {
    border-color: var(--dash-line);
    background: #2a211b;
    color: #e6d3bf;
}

body.dashboard-page.dark-mode .dash-table tbody tr:hover td {
    background: #38291f;
}

body.dashboard-page.dark-mode .dash-table strong,
body.dashboard-page.dark-mode .dash-chart-metric strong,
body.dashboard-page.dark-mode .dash-product-name,
body.dashboard-page.dark-mode .dash-product-units strong,
body.dashboard-page.dark-mode .dash-inv-tile strong,
body.dashboard-page.dark-mode .dash-inv-name,
body.dashboard-page.dark-mode .dash-payment-name,
body.dashboard-page.dark-mode .dash-payment-value,
body.dashboard-page.dark-mode .dash-peak-hour strong,
body.dashboard-page.dark-mode .dash-peak-metric strong,
body.dashboard-page.dark-mode .dash-donut-center strong,
body.dashboard-page.dark-mode .dash-status-count,
body.dashboard-page.dark-mode .dash-panel h2,
body.dashboard-page.dark-mode .dash-hero h1,
body.dashboard-page.dark-mode .dash-notif-title,
body.dashboard-page.dark-mode .dash-signal-main strong,
body.dashboard-page.dark-mode .dash-pulse-copy strong,
body.dashboard-page.dark-mode .dash-signal-ring-value {
    color: #fff4e8;
}

body.dashboard-page.dark-mode .dash-product-revenue,
body.dashboard-page.dark-mode .dash-table td strong,
body.dashboard-page.dark-mode .dash-payment-value {
    color: #f2c7a4;
}

body.dashboard-page.dark-mode .dash-badge.cash,
body.dashboard-page.dark-mode .dash-badge.qrph,
body.dashboard-page.dark-mode .dash-badge.gcash,
body.dashboard-page.dark-mode .dash-badge.card,
body.dashboard-page.dark-mode .dash-badge.maya,
body.dashboard-page.dark-mode .dash-badge.paid {
    border: 1px solid rgba(231, 205, 177, 0.12);
    background: rgba(255, 255, 255, 0.08);
    color: #f0bf98;
}

body.dashboard-page.dark-mode .dash-peak-hour {
    border-color: var(--dash-line);
    background: linear-gradient(135deg, #38291f, #2c211a);
}

body.dashboard-page.dark-mode .dash-notif-panel {
    border-color: var(--dash-line);
    background: #211a15;
}

body.dashboard-page.dark-mode .dash-notif-head {
    border-bottom-color: var(--dash-line);
    background: #30231c;
    color: #fff4e8;
}

body.dashboard-page.dark-mode .dash-notif-item {
    border-bottom-color: var(--dash-line);
}

body.dashboard-page.dark-mode .dash-notif-item:hover {
    background: #30231c;
}

body.dashboard-page.dark-mode .dash-empty {
    border-color: var(--dash-line);
    background: rgba(255, 255, 255, 0.04);
    color: #c9b6a5;
}

@media (max-width: 1120px) {
    body.dashboard-page .dash-main-grid,
    body.dashboard-page .dash-bottom-grid {
        grid-template-columns: minmax(0, 1fr);
    }

    body.dashboard-page .dash-panel {
        width: 100%;
    }
}

@media (max-width: 820px) {
    body.dashboard-page .app-content.dashboard-content {
        padding: 22px 20px 30px;
    }

    body.dashboard-page .dash-panel-head {
        align-items: stretch;
    }

    body.dashboard-page .dash-panel-title {
        flex: 1 1 auto;
    }

    body.dashboard-page .dash-chart-filters {
        max-width: 100%;
        justify-content: center;
        border-radius: 16px;
    }

    body.dashboard-page .dash-filter-btn {
        flex: 1 1 auto;
        padding-inline: 9px;
    }
}

@media (max-width: 640px) {
    body.dashboard-page .app-content.dashboard-content {
        padding: 16px 14px 24px;
    }

    body.dashboard-page .dash-hero {
        padding: 20px 18px;
        border-radius: 26px 18px 24px 18px;
    }

    body.dashboard-page .dash-hero h1 {
        font-size: clamp(23px, 7vw, 29px);
        overflow-wrap: anywhere;
    }

    body.dashboard-page .dash-panel-head {
        gap: 12px;
        padding: 18px 16px 14px;
    }

    body.dashboard-page .dash-panel-title > div {
        min-width: 0;
    }

    body.dashboard-page .dash-panel-subtitle {
        overflow-wrap: anywhere;
    }

    body.dashboard-page .dash-link {
        align-self: flex-start;
        flex-shrink: 0;
        max-width: 100%;
        white-space: normal;
    }

    body.dashboard-page .dash-panel-body {
        padding: 16px;
    }

    body.dashboard-page .dash-chart-filters {
        display: grid;
        width: 100%;
        grid-template-columns: repeat(2, minmax(0, 1fr));
    }

    body.dashboard-page .dash-filter-btn {
        min-width: 0;
        white-space: normal;
    }

    body.dashboard-page #salesChart {
        height: 240px;
    }

    body.dashboard-page .dash-product-row {
        grid-template-columns: 24px 38px minmax(0, 1fr);
        gap: 8px;
    }

    body.dashboard-page .dash-product-revenue {
        grid-column: 3;
        justify-self: start;
    }
}

@media (max-width: 380px) {
    body.dashboard-page .app-content.dashboard-content {
        padding-inline: 10px;
    }

    body.dashboard-page .dash-hero {
        padding: 17px 14px;
    }

    body.dashboard-page .dash-hero-meta {
        gap: 7px;
    }

    body.dashboard-page .dash-meta-pill {
        max-width: 100%;
        font-size: 10px;
        overflow-wrap: anywhere;
    }

    body.dashboard-page .dash-kpi {
        padding: 15px;
    }

    body.dashboard-page .dash-panel-head,
    body.dashboard-page .dash-panel-body {
        padding-right: 13px;
        padding-left: 13px;
    }

    body.dashboard-page .dash-status-card {
        gap: 8px;
        padding: 10px 8px;
    }

    body.dashboard-page .dash-status-label {
        overflow-wrap: anywhere;
    }

    body.dashboard-page .dash-payment-layout {
        grid-template-columns: minmax(0, 1fr);
    }

    body.dashboard-page .dash-payment-row {
        grid-template-columns: 9px minmax(0, 1fr) auto;
        gap: 7px;
    }
}

body.dashboard-page {
    --dash-green: #4b7e38;
    --dash-green-deep: #315f2c;
    --dash-green-soft: #e4eedb;
}

body.dashboard-page .dash-hero {
    background:
        radial-gradient(circle at 88% 12%, rgba(201, 123, 80, 0.18) 0 90px, transparent 91px),
        radial-gradient(circle at 96% 92%, rgba(75, 126, 56, 0.28) 0 110px, transparent 111px),
        linear-gradient(135deg, #fffaf3, #f7e8d8);
}

body.dashboard-page .dash-hero::after {
    background: radial-gradient(circle, rgba(123, 163, 91, 0.3) 0%, rgba(255, 255, 255, 0) 68%);
}

body.dashboard-page .dash-eyebrow,
body.dashboard-page .dash-eyebrow svg,
body.dashboard-page .dash-meta-pill svg {
    color: var(--dash-green);
}

body.dashboard-page .dash-quick-btn {
    background: linear-gradient(135deg, #5d9147, var(--dash-green-deep));
    box-shadow: 0 12px 24px rgba(49, 95, 44, 0.24), inset 0 1px rgba(255, 255, 255, 0.4);
}

body.dashboard-page .dash-quick-btn:hover {
    background: linear-gradient(135deg, #6d9d59, #3c6d34);
    box-shadow: 0 16px 30px rgba(49, 95, 44, 0.3), inset 0 1px rgba(255, 255, 255, 0.4);
}

body.dashboard-page .dash-kpi--orders,
body.dashboard-page .dash-kpi--completed {
    --dash-kpi-soft: var(--dash-green-soft);
    --dash-kpi-color: var(--dash-green);
}

body.dashboard-page .dash-kpi--orders::after,
body.dashboard-page .dash-kpi--completed::after {
    opacity: 0.72;
}

body.dashboard-page .dash-filter-btn.active {
    background: linear-gradient(135deg, #fffdf9, #eaf1e2);
    color: var(--dash-green-deep);
    box-shadow: 0 5px 12px -6px rgba(75, 126, 56, 0.42);
}

body.dashboard-page .dash-chart-bar {
    fill: rgba(75, 126, 56, 0.3);
}

body.dashboard-page .dash-chart-line {
    stroke: var(--dash-green);
}

body.dashboard-page .dash-chart-dot {
    stroke: var(--dash-green);
}

body.dashboard-page .dash-inv-tile.in strong,
body.dashboard-page .dash-inv-row.ok .dash-inv-state,
body.dashboard-page .dash-status-card.success {
    color: var(--dash-green);
}

body.dashboard-page .dash-inv-row.ok .dash-state-dot,
body.dashboard-page .dash-status-card.success .dash-status-icon {
    background-color: var(--dash-green);
}

body.dashboard-page .dash-status-card.success .dash-status-icon {
    background: var(--dash-green-soft);
}

body.dashboard-page .dash-panel-icon--sage {
    background: linear-gradient(135deg, #e4eedb, #d5e5c7);
    color: var(--dash-green-deep);
}

body.dashboard-page.dark-mode .dash-hero {
    background:
        radial-gradient(circle at 96% 92%, rgba(105, 148, 77, 0.24) 0 110px, transparent 111px),
        linear-gradient(135deg, rgba(74, 52, 39, 0.96), rgba(58, 41, 31, 0.94));
}

body.dashboard-page.dark-mode .dash-quick-btn {
    background: linear-gradient(135deg, #5d8248, #3d6333);
}

body.dashboard-page.dark-mode .dash-filter-btn.active {
    background: linear-gradient(135deg, #34432d, #293a25);
    color: #c4dda9;
}

body.dashboard-page.dark-mode .dash-chart-bar {
    fill: rgba(180, 207, 152, 0.3);
}

body.dashboard-page.dark-mode .dash-chart-line,
body.dashboard-page.dark-mode .dash-chart-dot {
    stroke: #b4cf98;
}

body.dashboard-page.dark-mode .dash-kpi--orders,
body.dashboard-page.dark-mode .dash-kpi--completed {
    --dash-kpi-soft: rgba(106, 139, 77, 0.2);
    --dash-kpi-color: #b4cf98;
}

body.dashboard-page.dark-mode .dash-panel-icon--sage {
    background: rgba(106, 139, 77, 0.22);
    color: #b4cf98;
}

body.dashboard-page.dark-mode .dash-rank:not(.first) {
    background: #3a2b22;
    color: #d8c5b3;
}

body.dashboard-page.dark-mode .dash-status-card.success {
    color: var(--dash-ink);
}

body.dashboard-page.dark-mode .dash-status-card.success .dash-status-icon {
    background: rgba(106, 139, 77, 0.22);
    color: #b4cf98;
}

body.dashboard-page.dark-mode.app-shell-page .app-nav-link.active {
    background: linear-gradient(135deg, rgba(93, 145, 71, 0.3), rgba(49, 95, 44, 0.18));
    color: #dceccf;
    box-shadow: inset 0 0 0 1px rgba(183, 220, 174, 0.22);
}

body.dashboard-page.dark-mode.app-shell-page .app-nav-link.active .app-icon {
    color: #b7dcae;
}

</style>

<div class="dash-wrap">
    <section class="dash-hero">
        <div class="dash-hero-left">
            <span class="dash-eyebrow"><?= $icon('cup') ?> <?= htmlspecialchars(APP_NAME, ENT_QUOTES, 'UTF-8') ?> Overview</span>
            <h1>Good <?= htmlspecialchars($greeting, ENT_QUOTES, 'UTF-8') ?>! <span>☕</span></h1>
            <p class="dash-hero-subtitle">Here’s what’s brewing across your café today.</p>
            <div class="dash-hero-meta">
                <span class="dash-meta-pill"><?= $icon('calendar') ?> <?= htmlspecialchars($todayLabel, ENT_QUOTES, 'UTF-8') ?></span>
                <span class="dash-meta-pill"><span class="dash-avatar"><?= htmlspecialchars($initial, ENT_QUOTES, 'UTF-8') ?></span> <?= htmlspecialchars($displayName, ENT_QUOTES, 'UTF-8') ?></span>
            </div>
        </div>
        <div class="dash-hero-actions">
            <div class="dash-hero-mascot" aria-hidden="true">
                <span class="dash-mascot-halo"></span>
                <span class="dash-mascot-steam"><i></i><i></i><i></i></span>
                <img src="<?= BASE_URL ?>/assets/images/brew-bean-logo.svg?v=<?= @filemtime(__DIR__ . '/../../assets/images/brew-bean-logo.svg') ?: '1' ?>" alt="">
                <span class="dash-mascot-spark dash-mascot-spark--one">✦</span>
                <span class="dash-mascot-spark dash-mascot-spark--two">✦</span>
            </div>
            <a href="<?= BASE_URL ?>/modules/pos/pos.php" class="dash-quick-btn"><?= $icon('plus') ?> New Order</a>
        </div>
    </section>

    <section class="dash-signals" aria-label="Live café signals">
        <article class="dash-signal dash-signal--rhythm">
            <div class="dash-signal-head">
                <span class="dash-signal-icon"><?= $icon('chart') ?></span>
                <span>Last 7 days</span>
            </div>
            <div class="dash-signal-main">
                <strong><?= number_format($weekOrders) ?></strong>
                <span>orders</span>
            </div>
            <p class="dash-signal-copy"><?= $money($weekRevenue) ?> brewed this week</p>
            <div class="dash-signal-bars" aria-hidden="true">
                <?php foreach ($chartData['week'] as $index => $point): ?>
                    <?php $barHeight = max(8, (int) round(((int) $point['orders'] / $weekMaxOrders) * 100)); ?>
                    <span class="dash-signal-bar-col">
                        <span class="dash-signal-bar" style="--bar-height: <?= $barHeight ?>%; --bar-delay: <?= $index * 0.06 ?>s"></span>
                        <small><?= htmlspecialchars(substr((string) $point['label'], 0, 3), ENT_QUOTES, 'UTF-8') ?></small>
                    </span>
                <?php endforeach; ?>
            </div>
        </article>

        <article class="dash-signal dash-signal--pulse">
            <div class="dash-signal-head">
                <span class="dash-signal-icon"><?= $icon('check') ?></span>
                <span>Today</span>
            </div>
            <div class="dash-pulse-layout">
                <div class="dash-signal-ring-wrap">
                    <svg class="dash-signal-ring" viewBox="0 0 100 100" aria-hidden="true">
                        <defs>
                            <linearGradient id="pulseRingGradient" x1="12" y1="12" x2="88" y2="88" gradientUnits="userSpaceOnUse">
                                <stop stop-color="#7da184"/>
                                <stop offset="1" stop-color="#8f9fce"/>
                            </linearGradient>
                        </defs>
                        <circle class="dash-ring-track" cx="50" cy="50" r="40" fill="none" stroke-width="9"/>
                        <circle class="dash-ring-progress" cx="50" cy="50" r="40" fill="none" stroke="url(#pulseRingGradient)" stroke-width="9" stroke-linecap="round" stroke-dasharray="<?= number_format($orderPulseDash, 2, '.', '') ?> <?= number_format($ringCircumference, 2, '.', '') ?>"/>
                    </svg>
                    <span class="dash-signal-ring-value"><?= $orderPulsePercent ?>%</span>
                </div>
                <div class="dash-pulse-copy">
                    <strong>Order pulse</strong>
                    <span><?= $completedToday ?> of <?= $ordersToday ?> orders completed today</span>
                </div>
            </div>
        </article>

        <article class="dash-signal dash-signal--pantry">
            <div class="dash-signal-head">
                <span class="dash-signal-icon"><?= $icon('box') ?></span>
                <span>Inventory glow</span>
            </div>
            <div class="dash-signal-main">
                <strong><?= $pantryInPercent ?>%</strong>
                <span>in stock</span>
            </div>
            <p class="dash-signal-copy"><?= $pantryIn ?> ready · <?= $pantryLow ?> low · <?= $pantryOut ?> out</p>
            <div class="dash-pantry-bar" aria-hidden="true">
                <span class="in" style="--seg: <?= $pantryInPercent ?>%"></span>
                <span class="low" style="--seg: <?= $pantryLowPercent ?>%"></span>
                <span class="out" style="--seg: <?= $pantryOutPercent ?>%"></span>
            </div>
            <div class="dash-pantry-legend">
                <span><i class="in"></i>Ready</span>
                <span><i class="low"></i>Low</span>
                <span><i class="out"></i>Out</span>
            </div>
        </article>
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
        <section class="dash-panel dash-panel--sales">
            <div class="dash-panel-head">
                <div class="dash-panel-title">
                    <span class="dash-panel-icon dash-panel-icon--peach"><?= $icon('chart') ?></span>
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

        <section class="dash-panel dash-panel--products">
            <div class="dash-panel-head">
                <div class="dash-panel-title">
                    <span class="dash-panel-icon dash-panel-icon--pink"><?= $icon('star') ?></span>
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
                                $unitPercent = max(9, (int) round(((int) $product['units'] / $bestSellerMaxUnits) * 100));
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
                                    <span class="dash-product-meter" aria-hidden="true"><span style="--meter: <?= $unitPercent ?>%"></span></span>
                                </span>
                            </div>
                        <?php endforeach; ?>
                    </div>
                <?php endif; ?>
            </div>
        </section>
    </div>

    <section class="dash-panel dash-panel--orders">
        <div class="dash-panel-head">
            <div class="dash-panel-title">
                <span class="dash-panel-icon dash-panel-icon--sage"><?= $icon('bag') ?></span>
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
                        <span class="dash-status-copy">
                            <strong class="dash-status-count"><?= $statusCounts[$statusKey] ?></strong>
                            <span class="dash-status-label"><?= htmlspecialchars($meta['label'], ENT_QUOTES, 'UTF-8') ?></span>
                        </span>
                    </a>
                <?php endforeach; ?>
            </div>
        </div>
    </section>

    <div class="dash-main-grid">
        <section class="dash-panel dash-panel--transactions">
            <div class="dash-panel-head">
                <div class="dash-panel-title">
                    <span class="dash-panel-icon dash-panel-icon--sky"><?= $icon('card') ?></span>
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
                                        <td data-label="Order ID"><strong>#<?= (int) $transaction['order_id'] ?></strong></td>
                                        <td data-label="Customer"><?= htmlspecialchars((string) $transaction['customer_name'], ENT_QUOTES, 'UTF-8') ?></td>
                                        <td data-label="Date &amp; Time"><?= htmlspecialchars(date('M j, g:i A', strtotime((string) $transaction['created_at'])), ENT_QUOTES, 'UTF-8') ?></td>
                                        <td data-label="Total"><strong><?= $money($transaction['amount']) ?></strong></td>
                                        <td data-label="Payment"><span class="dash-badge <?= htmlspecialchars($payment['class'], ENT_QUOTES, 'UTF-8') ?>"><?= htmlspecialchars($payment['label'], ENT_QUOTES, 'UTF-8') ?></span></td>
                                        <td data-label="Status"><span class="dash-badge paid">Paid</span></td>
                                    </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                <?php endif; ?>
            </div>
        </section>

        <section class="dash-panel dash-panel--inventory">
            <div class="dash-panel-head">
                <div class="dash-panel-title">
                    <span class="dash-panel-icon dash-panel-icon--butter"><?= $icon('box') ?></span>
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
                                $stockPercent = $minimumStock > 0 ? max(0, min(100, ($currentStock / $minimumStock) * 100)) : ($currentStock > 0 ? 100 : 0);
                            ?>
                            <div class="dash-inv-row <?= htmlspecialchars($itemState, ENT_QUOTES, 'UTF-8') ?>">
                                <div class="dash-inv-row-top">
                                    <span class="dash-inv-name"><?= htmlspecialchars((string) $item['name'], ENT_QUOTES, 'UTF-8') ?></span>
                                    <span class="dash-inv-state"><span class="dash-state-dot"></span><?= $stateLabel ?></span>
                                </div>
                                <div class="dash-inv-meta"><?= number_format($currentStock, 1) ?> <?= htmlspecialchars((string) $item['unit'], ENT_QUOTES, 'UTF-8') ?> left · min <?= number_format($minimumStock, 1) ?> <?= htmlspecialchars((string) $item['unit'], ENT_QUOTES, 'UTF-8') ?></div>
                                <div class="dash-inv-meter" aria-hidden="true"><span style="--stock: <?= number_format($stockPercent, 1, '.', '') ?>%"></span></div>
                            </div>
                        <?php endforeach; ?>
                    </div>
                <?php endif; ?>
            </div>
        </section>
    </div>

    <div class="dash-bottom-grid">
        <section class="dash-panel dash-panel--payments">
            <div class="dash-panel-head">
                <div class="dash-panel-title">
                    <span class="dash-panel-icon dash-panel-icon--lilac"><?= $icon('chart') ?></span>
                    <div>
                        <h2>Payment Breakdown</h2>
                        <span class="dash-panel-subtitle">Confirmed payments by method</span>
                    </div>
                </div>
            </div>
            <div class="dash-panel-body">
                <div class="payment-breakdown-root" id="payment-breakdown-root">
                    <p class="dash-empty">Loading payment mix…</p>
                </div>
                <noscript><p class="dash-empty">Enable JavaScript to view the payment chart.</p></noscript>
            </div>
        </section>

        <section class="dash-panel dash-panel--peak">
            <div class="dash-panel-head">
                <div class="dash-panel-title">
                    <span class="dash-panel-icon dash-panel-icon--mint"><?= $icon('clock') ?></span>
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

<script>
window.__PAYMENT_BREAKDOWN__ = <?= $paymentJson ?>;
</script>
<script src="<?= BASE_URL ?>/assets/payment-breakdown/payment-breakdown.js?v=<?= @filemtime(__DIR__ . '/../../assets/payment-breakdown/payment-breakdown.js') ?: '1' ?>" defer></script>

<?php require_once __DIR__ . '/../../includes/dashboard_footer.php'; ?>
