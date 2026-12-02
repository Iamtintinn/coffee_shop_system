<?php
$hourNow = (int) date('G');
$greeting = $hourNow < 12 ? 'Morning' : ($hourNow < 17 ? 'Afternoon' : 'Evening');
$displayName = trim((string) ($_SESSION['full_name'] ?? $_SESSION['username'] ?? 'there'));
$displayName = $displayName === '' ? 'there' : $displayName;
$today = date('Y-m-d');
$yesterday = date('Y-m-d', strtotime('-1 day'));
$money = static function ($value): string {
    return '₱' . number_format((float) $value, 2);
};

$paidOrderSubquery = "
    SELECT t.order_id, MAX(t.transaction_id) AS transaction_id
    FROM transactions t
    WHERE t.payment_status = 'paid' AND t.amount > 0
    GROUP BY t.order_id
";

$salesStmt = $pdo->prepare("
    SELECT
        COALESCE(SUM(CASE WHEN DATE(t.created_at) = ? THEN t.amount ELSE 0 END), 0) AS sales_today,
        COALESCE(SUM(CASE WHEN DATE(t.created_at) = ? THEN t.amount ELSE 0 END), 0) AS sales_yesterday,
        COALESCE(SUM(CASE WHEN DATE(t.created_at) = ? THEN 1 ELSE 0 END), 0) AS transactions_today,
        COALESCE(SUM(CASE WHEN DATE(t.created_at) = ? THEN 1 ELSE 0 END), 0) AS transactions_yesterday
    FROM ({$paidOrderSubquery}) pt
    JOIN transactions t ON t.transaction_id = pt.transaction_id
    JOIN orders o ON o.order_id = t.order_id
    WHERE o.status <> 'cancelled'
");
$salesStmt->execute([$today, $yesterday, $today, $yesterday]);
$salesStats = $salesStmt->fetch();
$salesToday = (float) $salesStats['sales_today'];
$salesYesterday = (float) $salesStats['sales_yesterday'];
$transactionsToday = (int) $salesStats['transactions_today'];
$transactionsYesterday = (int) $salesStats['transactions_yesterday'];
$aovToday = $transactionsToday > 0 ? $salesToday / $transactionsToday : 0.0;
$salesTrend = $salesYesterday > 0 ? round((($salesToday - $salesYesterday) / $salesYesterday) * 100, 1) : 0.0;
$txTrend = $transactionsYesterday > 0 ? round((($transactionsToday - $transactionsYesterday) / $transactionsYesterday) * 100, 1) : 0.0;

$kitchenStmt = $pdo->prepare("
    SELECT
        COALESCE(SUM(CASE WHEN o.status = 'pending' THEN 1 ELSE 0 END), 0) AS pending_orders,
        COALESCE(SUM(CASE WHEN o.status = 'preparing' THEN 1 ELSE 0 END), 0) AS preparing_orders,
        COALESCE(SUM(CASE WHEN o.status = 'ready' THEN 1 ELSE 0 END), 0) AS ready_orders
    FROM orders o
    LEFT JOIN transactions t ON o.order_id = t.order_id AND t.payment_status = 'paid'
    WHERE o.status IN ('pending', 'preparing', 'ready')
");
$kitchenStmt->execute();
$kitchenStats = $kitchenStmt->fetch();
$pendingCount = (int) $kitchenStats['pending_orders'];
$preparingCount = (int) $kitchenStats['preparing_orders'];
$readyCount = (int) $kitchenStats['ready_orders'];

$orderStmt = $pdo->prepare("
    SELECT
        COALESCE(SUM(CASE WHEN o.status = 'completed' AND DATE(o.created_at) = ? THEN 1 ELSE 0 END), 0) AS completed_today,
        COALESCE(SUM(CASE WHEN DATE(o.created_at) = ? AND o.status <> 'cancelled' THEN 1 ELSE 0 END), 0) AS orders_today
    FROM orders o
");
$orderStmt->execute([$today, $today]);
$orderStats = $orderStmt->fetch();
$completedToday = (int) $orderStats['completed_today'];
$ordersToday = (int) $orderStats['orders_today'];

$recentTxStmt = $pdo->prepare("
    SELECT t.transaction_id, t.order_id, t.amount, t.payment_method, t.payment_status, t.created_at, o.status AS order_status,
           COALESCE(NULLIF(o.customer_name, ''), 'Walk-in Customer') AS customer_name
    FROM ({$paidOrderSubquery}) pt
    JOIN transactions t ON t.transaction_id = pt.transaction_id
    JOIN orders o ON o.order_id = t.order_id
    WHERE o.status <> 'cancelled'
    ORDER BY t.created_at DESC
    LIMIT 6
");
$recentTxStmt->execute();
$recentTransactions = $recentTxStmt->fetchAll();

$itemsByOrder = [];
$txOrderIds = [];
foreach ($recentTransactions as $tx) {
    $txOrderIds[] = (int) $tx['order_id'];
}
if (!empty($txOrderIds)) {
    $placeholders = implode(',', array_fill(0, count($txOrderIds), '?'));
    $itemsStmt = $pdo->prepare("SELECT order_id, product_name, quantity FROM order_items WHERE order_id IN ({$placeholders})");
    $itemsStmt->execute($txOrderIds);
    foreach ($itemsStmt->fetchAll() as $item) {
        $itemsByOrder[(int) $item['order_id']][] = ((int) $item['quantity']) . '× ' . $item['product_name'];
    }
}

$lowStockStmt = $pdo->query("
    SELECT name, stock_quantity, unit, min_stock_level,
           CASE WHEN stock_quantity <= 0 THEN 'out' ELSE 'low' END AS state
    FROM ingredients
    WHERE stock_quantity <= min_stock_level
    ORDER BY (stock_quantity <= 0) DESC, stock_quantity ASC, name ASC
    LIMIT 6
");
$lowStockItems = $lowStockStmt->fetchAll();
$lowStockCount = (int) $pdo->query("
    SELECT COUNT(*) FROM ingredients WHERE stock_quantity <= min_stock_level
")->fetchColumn();
$outStockCount = (int) $pdo->query("
    SELECT COUNT(*) FROM ingredients WHERE stock_quantity <= 0
")->fetchColumn();

$paymentColors = [
    'cash' => '#d8957a',
    'qrph' => '#91bfa9',
    'gcash' => '#e9c27e',
    'card' => '#ac9bd3',
    'maya' => '#e3a2a8',
    'bank_payment' => '#9b8b7d',
];
$paymentLabels = [
    'cash' => 'Cash',
    'qrph' => 'QR Ph',
    'gcash' => 'GCash',
    'card' => 'Card',
    'maya' => 'Maya',
    'bank_payment' => 'Bank',
];

$paymentRows = $pdo->prepare("
    SELECT LOWER(t.payment_method) AS method, SUM(t.amount) AS total, COUNT(DISTINCT t.order_id) AS orders
    FROM ({$paidOrderSubquery}) pt
    JOIN transactions t ON t.transaction_id = pt.transaction_id
    JOIN orders o ON o.order_id = t.order_id
    WHERE o.status <> 'cancelled' AND DATE(t.created_at) = ?
    GROUP BY LOWER(t.payment_method)
    ORDER BY total DESC
");
$paymentRows->execute([$today]);
$paymentBreakdown = [];
$paymentTotal = 0.0;
foreach ($paymentRows->fetchAll() as $row) {
    $method = (string) $row['method'];
    $paymentBreakdown[] = [
        'method' => $method,
        'label' => $paymentLabels[$method] ?? ucfirst($method),
        'color' => $paymentColors[$method] ?? '#9b8b7d',
        'total' => (float) $row['total'],
        'orders' => (int) $row['orders'],
    ];
    $paymentTotal += (float) $row['total'];
}

$dailyStmt = $pdo->prepare("
    SELECT DATE(t.created_at) AS day, SUM(t.amount) AS revenue
    FROM ({$paidOrderSubquery}) pt
    JOIN transactions t ON t.transaction_id = pt.transaction_id
    JOIN orders o ON o.order_id = t.order_id
    WHERE o.status <> 'cancelled' AND t.created_at >= DATE_SUB(CURDATE(), INTERVAL 62 DAY)
    GROUP BY DATE(t.created_at)
");
$dailyStmt->execute();
$dailyMap = [];
foreach ($dailyStmt->fetchAll() as $row) {
    $dailyMap[(string) $row['day']] = (float) $row['revenue'];
}

$cdSeries = static function (array $dates) use ($dailyMap): array {
    $out = [];
    foreach ($dates as $date) {
        $out[] = ['label' => date('M j', strtotime($date)), 'value' => $dailyMap[$date] ?? 0.0];
    }
    return $out;
};

$last7 = [];
for ($i = 6; $i >= 0; $i--) {
    $last7[] = date('Y-m-d', strtotime('-' . $i . ' days'));
}
$prev7 = [];
for ($i = 13; $i >= 7; $i--) {
    $prev7[] = date('Y-m-d', strtotime('-' . $i . ' days'));
}

$weekStart = strtotime('monday this week');
$weekDates = [];
for ($i = 0; $i < 7; $i++) {
    $weekDates[] = date('Y-m-d', $weekStart + $i * 86400);
}
$prevWeekStart = strtotime('monday last week');
$prevWeekDates = [];
for ($i = 0; $i < 7; $i++) {
    $prevWeekDates[] = date('Y-m-d', $prevWeekStart + $i * 86400);
}

$monthDays = (int) date('t');
$monthDates = [];
for ($d = 1; $d <= $monthDays; $d++) {
    $monthDates[] = sprintf('%s-%02d', date('Y-m'), $d);
}
$prevMonthStart = strtotime('first day of last month');
$prevMonthDays = (int) date('t', $prevMonthStart);
$prevMonthDates = [];
for ($d = 1; $d <= $prevMonthDays; $d++) {
    $prevMonthDates[] = sprintf('%s-%02d', date('Y-m', $prevMonthStart), $d);
}

$chartCache = [];
$cdBuildChart = static function (array $series) use (&$chartCache): array {
    $key = md5(json_encode($series));
    if (isset($chartCache[$key])) {
        return $chartCache[$key];
    }
    $chartW = 640;
    $chartH = 240;
    $padL = 48;
    $padR = 16;
    $padT = 16;
    $padB = 30;
    $plotW = $chartW - $padL - $padR;
    $plotH = $chartH - $padT - $padB;
    $baselineY = $padT + $plotH;
    $max = 1.0;
    $total = 0.0;
    $best = 0.0;
    $bestLabel = '—';
    foreach ($series as $p) {
        $value = (float) $p['value'];
        $max = max($max, $value);
        $total += $value;
        if ($value > $best) {
            $best = $value;
            $bestLabel = (string) $p['label'];
        }
    }
    $n = count($series);
    $points = [];
    foreach ($series as $i => $p) {
        $x = $n > 1 ? $padL + ($i * $plotW / ($n - 1)) : ($padL + $plotW / 2);
        $y = $baselineY - ((float) $p['value'] / $max) * $plotH;
        $points[] = ['x' => $x, 'y' => $y, 'label' => (string) $p['label'], 'value' => (float) $p['value']];
    }
    $linePoints = implode(' ', array_map(static fn ($pt) => round($pt['x'], 1) . ',' . round($pt['y'], 1), $points));
    $areaPoints = $padL . ',' . $baselineY . ' ' . $linePoints . ' ' . round($padL + $plotW, 1) . ',' . $baselineY;

    $grid = '';
    for ($g = 0; $g <= 4; $g++) {
        $gy = $padT + ($plotH / 4) * $g;
        $gv = $max * (1 - $g / 4);
        $grid .= '<line class="cd-grid-line" x1="' . $padL . '" y1="' . round($gy, 1) . '" x2="' . ($padL + $plotW) . '" y2="' . round($gy, 1) . '" />'
            . '<text class="cd-axis-text" x="4" y="' . round($gy + 3, 1) . '">₱' . number_format($gv) . '</text>';
    }

    $labelStep = $n > 12 ? (int) ceil($n / 7) : 1;
    $dots = '';
    foreach ($points as $i => $pt) {
        $dots .= '<circle class="cd-dot" cx="' . round($pt['x'], 1) . '" cy="' . round($pt['y'], 1) . '" r="3.5"><title>' . htmlspecialchars($pt['label']) . ': ₱' . number_format($pt['value'], 2) . '</title></circle>';
        if ($i % $labelStep === 0 || $i === $n - 1) {
            $dots .= '<text class="cd-axis-text" x="' . round($pt['x'], 1) . '" y="' . ($chartH - 8) . '" text-anchor="middle">' . htmlspecialchars($pt['label']) . '</text>';
        }
    }

    $svg = '<svg viewBox="0 0 ' . $chartW . ' ' . $chartH . '" role="img" aria-label="Sales trend">' . $grid
        . '<polygon class="cd-area" points="' . $areaPoints . '" />'
        . '<polyline class="cd-line" points="' . $linePoints . '" />' . $dots . '</svg>';

    $result = ['svg' => $svg, 'total' => $total, 'best' => $best, 'bestLabel' => $bestLabel];
    $chartCache[$key] = $result;
    return $result;
};

$periods = [
    '7d' => [
        'label' => 'Last 7 days',
        'series' => $cdSeries($last7),
        'prevTotal' => (float) array_sum(array_map(static fn ($d) => $dailyMap[$d] ?? 0.0, $prev7)),
    ],
    'week' => [
        'label' => 'This week',
        'series' => $cdSeries($weekDates),
        'prevTotal' => (float) array_sum(array_map(static fn ($d) => $dailyMap[$d] ?? 0.0, $prevWeekDates)),
    ],
    'month' => [
        'label' => 'This month',
        'series' => $cdSeries($monthDates),
        'prevTotal' => (float) array_sum(array_map(static fn ($d) => $dailyMap[$d] ?? 0.0, $prevMonthDates)),
    ],
];
$periodCharts = [];
foreach ($periods as $pk => $pdata) {
    $chart = $cdBuildChart($pdata['series']);
    $prevTotal = (float) $pdata['prevTotal'];
    $change = $prevTotal > 0 ? round((($chart['total'] - $prevTotal) / $prevTotal) * 100, 1) : 0.0;
    $periodCharts[$pk] = [
        'label' => $pdata['label'],
        'svg' => $chart['svg'],
        'total' => $chart['total'],
        'best' => $chart['best'],
        'bestLabel' => $chart['bestLabel'],
        'prevTotal' => $prevTotal,
        'change' => $change,
    ];
}

$donutR = 54;
$donutC = 2 * M_PI * $donutR;
$donutSegments = [];
$offset = 0.0;
foreach ($paymentBreakdown as $seg) {
    $fraction = $paymentTotal > 0 ? $seg['total'] / $paymentTotal : 0;
    $dash = $fraction * $donutC;
    $donutSegments[] = [
        'color' => $seg['color'],
        'dash' => $dash,
        'gap' => $donutC - $dash,
        'offset' => -$offset,
        'label' => $seg['label'],
        'total' => $seg['total'],
        'orders' => $seg['orders'],
        'percent' => round($fraction * 100, 1),
    ];
    $offset += $dash;
}

$paymentMeta = static function (string $method): array {
    $key = strtolower($method);
    $labels = ['cash' => 'Cash', 'qrph' => 'QR Ph', 'gcash' => 'GCash', 'card' => 'Card', 'maya' => 'Maya', 'bank_payment' => 'Bank'];
    return [
        'label' => $labels[$key] ?? ucfirst($key),
        'class' => $key,
    ];
};

$orderOverview = [
    ['key' => 'pending', 'label' => 'Pending', 'count' => $pendingCount, 'class' => 'pending'],
    ['key' => 'preparing', 'label' => 'Preparing', 'count' => $preparingCount, 'class' => 'preparing'],
    ['key' => 'ready', 'label' => 'Ready for Pickup', 'count' => $readyCount, 'class' => 'ready'],
    ['key' => 'completed', 'label' => 'Completed', 'count' => $completedToday, 'class' => 'completed'],
];
?>

<style>
.cashier-dash {
    --cd-cream: #fbf7f1;
    --cd-paper: #fffdf9;
    --cd-ink: #3d2b21;
    --cd-muted: #8a7462;
    --cd-brown: #5d4037;
    --cd-caramel: #c97b50;
    --cd-caramel-soft: #f8e6d8;
    --cd-sage: #7da184;
    --cd-sage-soft: #e9f1e7;
    --cd-warn: #d99045;
    --cd-warn-soft: #fbedd9;
    --cd-danger: #cf6f68;
    --cd-danger-soft: #f9e3e1;
    --cd-line: rgba(139, 105, 78, 0.13);
    --cd-shadow: 0 14px 36px rgba(88, 58, 36, 0.08);
    --cd-radius: 22px;
    display: flex;
    flex-direction: column;
    gap: 20px;
    font-family: 'Poppins', sans-serif;
    animation: cdFade 0.45s ease both;
}
@keyframes cdFade { from { opacity: 0; transform: translateY(8px); } to { opacity: 1; transform: translateY(0); } }

.cashier-dash .cd-hero {
    position: relative;
    overflow: hidden;
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: 24px;
    padding: 26px 30px;
    border: 1px solid rgba(255, 255, 255, 0.9);
    border-radius: 26px;
    background:
        radial-gradient(circle at 88% 12%, rgba(231, 154, 118, 0.24) 0 90px, transparent 91px),
        radial-gradient(circle at 96% 92%, rgba(125, 161, 132, 0.22) 0 110px, transparent 111px),
        linear-gradient(135deg, #fffaf3, #f7e8d8);
    box-shadow: var(--cd-shadow), inset 0 1px rgba(255, 255, 255, 0.9);
}
.cashier-dash .cd-hero::before {
    content: '';
    position: absolute;
    top: -42px;
    left: 44%;
    width: 180px;
    height: 180px;
    border: 1px dashed rgba(201, 123, 80, 0.24);
    border-radius: 50%;
    pointer-events: none;
    animation: cdOrbit 28s linear infinite;
}
@keyframes cdOrbit { to { transform: rotate(360deg); } }
.cashier-dash .cd-hero-left { position: relative; z-index: 1; }
.cashier-dash .cd-eyebrow {
    display: inline-flex;
    align-items: center;
    gap: 7px;
    padding: 5px 12px;
    border: 1px solid rgba(255, 255, 255, 0.9);
    border-radius: 999px;
    background: rgba(255, 255, 255, 0.62);
    color: var(--cd-caramel);
    font-size: 11px;
    font-weight: 700;
    letter-spacing: 1.1px;
    text-transform: uppercase;
}
.cashier-dash .cd-eyebrow svg { width: 14px; height: 14px; }
.cashier-dash .cd-hero h1 {
    margin: 14px 0 6px;
    color: var(--cd-ink);
    font-family: 'Poppins', sans-serif;
    font-size: clamp(24px, 2.3vw, 32px);
    font-weight: 700;
    letter-spacing: -1px;
    line-height: 1.15;
}
.cashier-dash .cd-hero-sub { margin: 0; color: var(--cd-muted); font-size: 13px; }
.cashier-dash .cd-hero-actions { position: relative; z-index: 1; display: flex; gap: 12px; flex-wrap: wrap; }
.cashier-dash .cd-btn {
    display: inline-flex;
    align-items: center;
    gap: 9px;
    min-height: 46px;
    padding: 0 20px;
    border-radius: 15px;
    font-size: 13px;
    font-weight: 700;
    text-decoration: none;
    transition: transform 0.2s ease, box-shadow 0.2s ease;
}
.cashier-dash .cd-btn svg { width: 18px; height: 18px; }
.cashier-dash .cd-btn-primary {
    background: linear-gradient(135deg, #d98860, #b96f45);
    box-shadow: 0 12px 24px rgba(185, 111, 69, 0.24), inset 0 1px rgba(255, 255, 255, 0.4);
    color: #fffaf4;
}
.cashier-dash .cd-btn-primary:hover { transform: translateY(-2px); box-shadow: 0 16px 30px rgba(185, 111, 69, 0.3); }
.cashier-dash .cd-btn-ghost { background: rgba(255, 255, 255, 0.7); border: 1px solid rgba(255, 255, 255, 0.9); color: var(--cd-brown); }
.cashier-dash .cd-btn-ghost:hover { transform: translateY(-2px); background: #fffdf9; }

.cashier-dash .cd-kpis { display: grid; grid-template-columns: repeat(4, minmax(0, 1fr)); gap: 16px; }
.cashier-dash .cd-kpi {
    position: relative;
    overflow: hidden;
    min-height: 150px;
    padding: 18px;
    border: 1px solid rgba(255, 255, 255, 0.92);
    border-radius: var(--cd-radius);
    background: var(--cd-paper);
    box-shadow: var(--cd-shadow);
    transition: transform 0.24s ease, box-shadow 0.24s ease, border-color 0.24s ease;
}
.cashier-dash .cd-kpi::after {
    content: '';
    position: absolute;
    right: -30px;
    bottom: -38px;
    width: 110px;
    height: 110px;
    border-radius: 50%;
    background: var(--cd-kpi-soft, var(--cd-caramel-soft));
    opacity: 0.5;
    pointer-events: none;
}
.cashier-dash .cd-kpi:hover { border-color: rgba(201, 123, 80, 0.36); box-shadow: 0 20px 42px rgba(88, 58, 36, 0.13); transform: translateY(-3px); }
.cashier-dash .cd-kpi-top { position: relative; z-index: 1; display: flex; align-items: flex-start; justify-content: space-between; gap: 10px; }
.cashier-dash .cd-kpi-icon {
    display: inline-flex;
    align-items: center;
    justify-content: center;
    width: 42px;
    height: 42px;
    border-radius: 14px;
    background: var(--cd-kpi-soft, var(--cd-caramel-soft));
    color: var(--cd-kpi-color, var(--cd-caramel));
    box-shadow: 0 6px 14px rgba(88, 58, 36, 0.08), inset 0 1px rgba(255, 255, 255, 0.9);
}
.cashier-dash .cd-kpi-icon svg { width: 21px; height: 21px; }
.cashier-dash .cd-kpi-label { position: relative; z-index: 1; display: block; margin-top: 15px; color: var(--cd-muted); font-size: 11.5px; font-weight: 600; }
.cashier-dash .cd-kpi-value { position: relative; z-index: 1; display: block; margin-top: 3px; color: var(--cd-ink); font-size: 26px; font-weight: 700; letter-spacing: -0.8px; line-height: 1.2; }
.cashier-dash .cd-kpi-note { position: relative; z-index: 1; display: flex; align-items: center; flex-wrap: wrap; gap: 6px; margin-top: 8px; font-size: 10.5px; color: var(--cd-muted); }
.cashier-dash .cd-trend { display: inline-flex; align-items: center; gap: 4px; font-size: 10.5px; font-weight: 700; }
.cashier-dash .cd-trend.up { color: #5f805f; }
.cashier-dash .cd-trend.down { color: #b85f58; }
.cashier-dash .cd-trend svg { width: 12px; height: 12px; }
.cashier-dash .cd-trend.down svg { transform: rotate(180deg); }
.cashier-dash .cd-kpi--sales { --cd-kpi-soft: #f8e6d8; --cd-kpi-color: #b96f45; }
.cashier-dash .cd-kpi--orders { --cd-kpi-soft: #e9f1e7; --cd-kpi-color: #5f805f; }
.cashier-dash .cd-kpi--pending { --cd-kpi-soft: #fbedd9; --cd-kpi-color: #c27d36; }
.cashier-dash .cd-kpi--completed { --cd-kpi-soft: #e9f1e7; --cd-kpi-color: #5f805f; }

.cashier-dash .cd-grid { display: grid; grid-template-columns: minmax(0, 1.6fr) minmax(300px, 0.9fr); gap: 20px; }
.cashier-dash .cd-panel { min-width: 0; border: 1px solid rgba(255, 255, 255, 0.92); border-radius: 24px; background: var(--cd-paper); box-shadow: var(--cd-shadow); }
.cashier-dash .cd-panel-head { display: flex; align-items: flex-start; justify-content: space-between; gap: 16px; padding: 18px 22px 14px; border-bottom: 1px solid var(--cd-line); }
.cashier-dash .cd-panel-title { display: flex; align-items: center; gap: 11px; min-width: 0; }
.cashier-dash .cd-panel-icon { display: inline-flex; align-items: center; justify-content: center; flex: 0 0 38px; width: 38px; height: 38px; border-radius: 13px; background: var(--cd-caramel-soft); color: var(--cd-caramel); }
.cashier-dash .cd-panel-icon svg { width: 19px; height: 19px; }
.cashier-dash .cd-panel h2 { margin: 0; color: var(--cd-ink); font-size: 15.5px; font-weight: 700; letter-spacing: -0.3px; }
.cashier-dash .cd-panel-sub { display: block; margin-top: 2px; color: var(--cd-muted); font-size: 11px; }
.cashier-dash .cd-link { display: inline-flex; align-items: center; gap: 5px; color: var(--cd-caramel); font-size: 11.5px; font-weight: 700; text-decoration: none; }
.cashier-dash .cd-link:hover { color: var(--cd-brown); text-decoration: underline; }
.cashier-dash .cd-panel-body { padding: 18px 22px 22px; }

.cashier-dash .cd-filters { display: inline-flex; flex-wrap: wrap; gap: 5px; padding: 4px; border: 1px solid var(--cd-line); border-radius: 999px; background: #f8f2ea; }
.cashier-dash .cd-filter-btn { padding: 7px 14px; border: 0; border-radius: 999px; background: transparent; color: var(--cd-muted); font-family: 'Poppins', sans-serif; font-size: 11px; font-weight: 600; cursor: pointer; transition: background-color 0.2s ease, color 0.2s ease, box-shadow 0.2s ease; }
.cashier-dash .cd-filter-btn:hover { background: rgba(255, 255, 255, 0.75); color: var(--cd-ink); }
.cashier-dash .cd-filter-btn.active { background: #fffdf9; box-shadow: 0 4px 12px rgba(88, 58, 36, 0.1); color: var(--cd-caramel); }

.cashier-dash .cd-chart-summary { display: flex; flex-wrap: wrap; gap: 24px; margin-bottom: 10px; }
.cashier-dash .cd-chart-metric span { display: block; color: var(--cd-muted); font-size: 10.5px; font-weight: 600; }
.cashier-dash .cd-chart-metric strong { color: var(--cd-ink); font-size: 21px; font-weight: 700; letter-spacing: -0.6px; }
.cashier-dash .cd-chart-wrap { width: 100%; }
.cashier-dash .cd-chart-wrap svg { display: block; width: 100%; height: auto; }
.cashier-dash .cd-grid-line { stroke: rgba(139, 105, 78, 0.12); stroke-width: 1; }
.cashier-dash .cd-axis-text { fill: #8a7462; font-family: 'Poppins', sans-serif; font-size: 10px; }
.cashier-dash .cd-area { fill: rgba(201, 123, 80, 0.14); }
.cashier-dash .cd-line { fill: none; stroke: #c97b50; stroke-width: 3; stroke-linejoin: round; stroke-linecap: round; }
.cashier-dash .cd-dot { fill: #fffdf9; stroke: #c97b50; stroke-width: 2.5; }
.cashier-dash .cd-period[hidden] { display: none !important; }

.cashier-dash .cd-donut-layout { display: grid; grid-template-columns: 150px minmax(0, 1fr); gap: 18px; align-items: center; }
.cashier-dash .cd-donut-wrap { position: relative; width: 150px; height: 150px; }
.cashier-dash .cd-donut-wrap svg { display: block; width: 150px; height: 150px; transform: rotate(-90deg); }
.cashier-dash .cd-donut-center { position: absolute; inset: 0; display: flex; flex-direction: column; align-items: center; justify-content: center; pointer-events: none; }
.cashier-dash .cd-donut-center span { color: var(--cd-muted); font-size: 10px; font-weight: 600; }
.cashier-dash .cd-donut-center strong { color: var(--cd-ink); font-size: 16px; font-weight: 700; }
.cashier-dash .cd-pay-list { display: flex; flex-direction: column; gap: 10px; }
.cashier-dash .cd-pay-row { display: grid; grid-template-columns: 10px minmax(0, 1fr) auto; align-items: center; gap: 9px; font-size: 11px; }
.cashier-dash .cd-pay-dot { width: 9px; height: 9px; border-radius: 3px; }
.cashier-dash .cd-pay-name { color: var(--cd-ink); font-weight: 700; }
.cashier-dash .cd-pay-meta { display: block; color: var(--cd-muted); font-size: 9.5px; font-weight: 500; }
.cashier-dash .cd-pay-value { color: var(--cd-brown); font-weight: 700; text-align: right; }
.cashier-dash .cd-pay-percent { display: block; color: var(--cd-muted); font-size: 9.5px; text-align: right; }
.cashier-dash .cd-progress { height: 6px; margin-top: 5px; border-radius: 999px; background: #f0e7dc; overflow: hidden; }
.cashier-dash .cd-progress > span { display: block; height: 100%; border-radius: 999px; }

.cashier-dash .cd-status-grid { display: grid; grid-template-columns: repeat(4, minmax(0, 1fr)); gap: 14px; }
.cashier-dash .cd-status-card { display: flex; align-items: center; gap: 12px; padding: 15px; border: 1px solid rgba(255, 255, 255, 0.94); border-radius: 18px; background: var(--cd-paper); box-shadow: var(--cd-shadow); text-decoration: none; color: inherit; transition: transform 0.2s ease, box-shadow 0.2s ease; }
.cashier-dash .cd-status-card:hover { transform: translateY(-3px); box-shadow: 0 16px 30px rgba(88, 58, 36, 0.12); color: inherit; }
.cashier-dash .cd-status-dot { width: 10px; height: 10px; border-radius: 50%; flex: 0 0 10px; }
.cashier-dash .cd-status-card.pending .cd-status-dot { background: var(--cd-warn); }
.cashier-dash .cd-status-card.preparing .cd-status-dot { background: #7f9fc4; }
.cashier-dash .cd-status-card.ready .cd-status-dot { background: var(--cd-sage); }
.cashier-dash .cd-status-card.completed .cd-status-dot { background: #5f805f; }
.cashier-dash .cd-status-count { display: block; color: var(--cd-ink); font-size: 20px; font-weight: 700; line-height: 1.1; }
.cashier-dash .cd-status-label { display: block; margin-top: 2px; color: var(--cd-muted); font-size: 10px; font-weight: 600; }

.cashier-dash .cd-table-wrap { overflow-x: auto; }
.cashier-dash .cd-table { width: 100%; border-collapse: separate; border-spacing: 0 7px; font-family: 'Poppins', sans-serif; }
.cashier-dash .cd-table th { padding: 0 12px 5px; color: var(--cd-muted); font-size: 10px; font-weight: 700; letter-spacing: 0.7px; text-align: left; text-transform: uppercase; white-space: nowrap; }
.cashier-dash .cd-table td { padding: 11px 12px; border-top: 1px solid var(--cd-line); border-bottom: 1px solid var(--cd-line); background: rgba(255, 253, 249, 0.86); color: var(--cd-brown); font-size: 11.5px; white-space: nowrap; }
.cashier-dash .cd-table td:first-child { border-left: 1px solid var(--cd-line); border-radius: 13px 0 0 13px; }
.cashier-dash .cd-table td:last-child { border-right: 1px solid var(--cd-line); border-radius: 0 13px 13px 0; }
.cashier-dash .cd-table tbody tr:hover td { background: #fff8f1; }
.cashier-dash .cd-table strong { color: var(--cd-ink); }
.cashier-dash .cd-badge { display: inline-flex; align-items: center; padding: 4px 9px; border-radius: 999px; font-size: 10px; font-weight: 700; }
.cashier-dash .cd-badge.cash { background: var(--cd-caramel-soft); color: #a35f3a; }
.cashier-dash .cd-badge.qrph, .cashier-dash .cd-badge.gcash { background: var(--cd-sage-soft); color: #5f805f; }
.cashier-dash .cd-badge.card { background: #efeafb; color: #6d5a98; }
.cashier-dash .cd-badge.maya { background: var(--cd-danger-soft); color: #a85d57; }
.cashier-dash .cd-badge.bank_payment { background: #efe7dc; color: #6d5a48; }
.cashier-dash .cd-badge.pending { background: var(--cd-warn-soft); color: #c27d36; }
.cashier-dash .cd-badge.preparing { background: #e8eef8; color: #6a86ad; }
.cashier-dash .cd-badge.ready, .cashier-dash .cd-badge.completed { background: var(--cd-sage-soft); color: #5f805f; }
.cashier-dash .cd-badge.cancelled { background: var(--cd-danger-soft); color: #b85f58; }
.cashier-dash .cd-items { max-width: 220px; white-space: normal; color: var(--cd-muted); font-size: 10.5px; line-height: 1.4; }

.cashier-dash .cd-empty { padding: 26px 16px; border: 1px dashed rgba(139, 105, 78, 0.2); border-radius: 16px; background: rgba(255, 250, 243, 0.7); color: var(--cd-muted); font-size: 12px; text-align: center; }

@media (max-width: 1080px) {
    .cashier-dash .cd-kpis { grid-template-columns: repeat(2, minmax(0, 1fr)); }
    .cashier-dash .cd-grid { grid-template-columns: minmax(0, 1fr); }
    .cashier-dash .cd-status-grid { grid-template-columns: repeat(2, minmax(0, 1fr)); }
}
@media (max-width: 560px) {
    .cashier-dash .cd-kpis { grid-template-columns: minmax(0, 1fr); }
    .cashier-dash .cd-donut-layout { grid-template-columns: minmax(0, 1fr); justify-items: center; }
    .cashier-dash .cd-status-grid { grid-template-columns: minmax(0, 1fr); }
    .cashier-dash .cd-hero { flex-direction: column; align-items: flex-start; }
}
</style>

<div class="cashier-dash">
    <div class="cd-hero">
        <div class="cd-hero-left">
            <span class="cd-eyebrow">
                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><rect x="2" y="4" width="20" height="16" rx="2"/><line x1="2" y1="10" x2="22" y2="10"/><line x1="6" y1="14" x2="10" y2="14"/></svg>
                Cashier Dashboard
            </span>
            <h1><?= $greeting ?>, <?= htmlspecialchars($displayName) ?></h1>
            <p class="cd-hero-sub"><?= date('l, F j, Y') ?> &middot; Here&rsquo;s how today is shaping up.</p>
        </div>
        <div class="cd-hero-actions">
            <a href="<?= BASE_URL ?>/modules/pos/pos.php" class="cd-btn cd-btn-primary">
                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><line x1="12" y1="5" x2="12" y2="19"/><line x1="5" y1="12" x2="19" y2="12"/></svg>
                New Sale
            </a>
            <a href="<?= BASE_URL ?>/modules/pos/kitchen_queue.php" class="cd-btn cd-btn-ghost">
                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M3 8h15v8a5 5 0 0 1-5 5H8a5 5 0 0 1-5-5V8z"/><path d="M18 8h1a4 4 0 0 1 0 8h-1"/></svg>
                Kitchen Queue
            </a>
        </div>
    </div>

    <div class="cd-kpis">
        <div class="cd-kpi cd-kpi--sales">
            <div class="cd-kpi-top">
                <span class="cd-kpi-icon"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><line x1="12" y1="2" x2="12" y2="22"/><path d="M17 6H9.5a3.5 3.5 0 0 0 0 7h5a3.5 3.5 0 0 1 0 7H6"/></svg></span>
            </div>
            <span class="cd-kpi-label">Today&rsquo;s Total Sales</span>
            <span class="cd-kpi-value"><?= $money($salesToday) ?></span>
            <span class="cd-kpi-note">
                <span class="cd-trend <?= $salesTrend >= 0 ? 'up' : 'down' ?>">
                    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round"><line x1="5" y1="12" x2="19" y2="12"/><polyline points="13 6 19 12 13 18"/></svg>
                    <?= ($salesTrend > 0 ? '+' : '') . number_format($salesTrend, 1) ?>%
                </span>
                vs yesterday
            </span>
        </div>
        <div class="cd-kpi cd-kpi--orders">
            <div class="cd-kpi-top">
                <span class="cd-kpi-icon"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><rect x="2" y="5" width="20" height="14" rx="2"/><line x1="2" y1="10" x2="22" y2="10"/></svg></span>
            </div>
            <span class="cd-kpi-label">Transactions Today</span>
            <span class="cd-kpi-value"><?= $transactionsToday ?></span>
            <span class="cd-kpi-note">
                <span class="cd-trend <?= $txTrend >= 0 ? 'up' : 'down' ?>">
                    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round"><line x1="5" y1="12" x2="19" y2="12"/><polyline points="13 6 19 12 13 18"/></svg>
                    <?= ($txTrend > 0 ? '+' : '') . number_format($txTrend, 1) ?>%
                </span>
                &middot; avg <?= $money($aovToday) ?>
            </span>
        </div>
        <div class="cd-kpi cd-kpi--pending">
            <div class="cd-kpi-top">
                <span class="cd-kpi-icon"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><circle cx="12" cy="12" r="10"/><polyline points="12 6 12 12 16 14"/></svg></span>
            </div>
            <span class="cd-kpi-label">Pending Orders</span>
            <span class="cd-kpi-value"><?= $pendingCount ?></span>
            <span class="cd-kpi-note"><?= $ordersToday ?> order<?= $ordersToday === 1 ? '' : 's' ?> received today</span>
        </div>
        <div class="cd-kpi cd-kpi--completed">
            <div class="cd-kpi-top">
                <span class="cd-kpi-icon"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><polyline points="20 6 9 17 4 12"/></svg></span>
            </div>
            <span class="cd-kpi-label">Completed Today</span>
            <span class="cd-kpi-value"><?= $completedToday ?></span>
            <span class="cd-kpi-note"><?= $preparingCount + $readyCount ?> order<?= ($preparingCount + $readyCount) === 1 ? '' : 's' ?> in progress</span>
        </div>
    </div>

    <div class="cd-grid">
        <div class="cd-panel">
            <div class="cd-panel-head">
                <div class="cd-panel-title">
                    <span class="cd-panel-icon"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M3 3v18h18"/><polyline points="7 14 11 10 15 13 20 6"/></svg></span>
                    <div>
                        <h2>Sales Trend</h2>
                        <span class="cd-panel-sub">Paid &amp; completed transactions</span>
                    </div>
                </div>
                <div class="cd-filters" role="tablist" aria-label="Sales period">
                    <button type="button" class="cd-filter-btn active" data-period="7d">7 days</button>
                    <button type="button" class="cd-filter-btn" data-period="week">Week</button>
                    <button type="button" class="cd-filter-btn" data-period="month">Month</button>
                </div>
            </div>
            <div class="cd-panel-body">
                <?php foreach ($periodCharts as $pk => $chart): ?>
                    <div class="cd-period" data-period-panel="<?= htmlspecialchars($pk) ?>" <?= $pk === '7d' ? '' : 'hidden' ?>>
                        <div class="cd-chart-summary">
                            <div class="cd-chart-metric"><span><?= htmlspecialchars($chart['label']) ?> revenue</span><strong><?= $money($chart['total']) ?></strong></div>
                            <div class="cd-chart-metric"><span>Best day</span><strong><?= $money($chart['best']) ?></strong></div>
                            <div class="cd-chart-metric"><span>vs previous period</span><strong><span class="cd-trend <?= $chart['change'] >= 0 ? 'up' : 'down' ?>"><?= ($chart['change'] > 0 ? '+' : '') . number_format($chart['change'], 1) ?>%</span></strong></div>
                        </div>
                        <div class="cd-chart-wrap"><?= $chart['svg'] ?></div>
                    </div>
                <?php endforeach; ?>
            </div>
        </div>

        <div class="cd-panel">
            <div class="cd-panel-head">
                <div class="cd-panel-title">
                    <span class="cd-panel-icon"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M21.21 15.89A10 10 0 1 1 8 2.83"/><path d="M22 12A10 10 0 0 0 12 2v10z"/></svg></span>
                    <div>
                        <h2>Payment Breakdown</h2>
                        <span class="cd-panel-sub">Today</span>
                    </div>
                </div>
            </div>
            <div class="cd-panel-body">
                <?php if (empty($paymentBreakdown)): ?>
                    <div class="cd-empty">No payments recorded today.</div>
                <?php else: ?>
                    <div class="cd-donut-layout">
                        <div class="cd-donut-wrap">
                            <svg viewBox="0 0 150 150" role="img" aria-label="Payment method breakdown">
                                <circle cx="75" cy="75" r="<?= $donutR ?>" fill="none" stroke="#f0e7dc" stroke-width="18" />
                                <?php foreach ($donutSegments as $seg): ?>
                                    <circle cx="75" cy="75" r="<?= $donutR ?>" fill="none" stroke="<?= $seg['color'] ?>" stroke-width="18"
                                            stroke-dasharray="<?= round($seg['dash'], 2) ?> <?= round($seg['gap'], 2) ?>"
                                            stroke-dashoffset="<?= round($seg['offset'], 2) ?>">
                                        <title><?= htmlspecialchars($seg['label']) ?>: <?= $money($seg['total']) ?> (<?= $seg['percent'] ?>%)</title>
                                    </circle>
                                <?php endforeach; ?>
                            </svg>
                            <div class="cd-donut-center"><span>Total</span><strong><?= $money($paymentTotal) ?></strong></div>
                        </div>
                        <div class="cd-pay-list">
                            <?php foreach ($donutSegments as $seg): ?>
                                <div>
                                    <div class="cd-pay-row">
                                        <span class="cd-pay-dot" style="background:<?= $seg['color'] ?>;"></span>
                                        <span>
                                            <span class="cd-pay-name"><?= htmlspecialchars($seg['label']) ?></span>
                                            <span class="cd-pay-meta"><?= (int) $seg['orders'] ?> txns &middot; <?= $seg['percent'] ?>%</span>
                                        </span>
                                        <span class="cd-pay-value"><?= $money($seg['total']) ?></span>
                                    </div>
                                    <div class="cd-progress"><span style="width:<?= $seg['percent'] ?>%;background:<?= $seg['color'] ?>;"></span></div>
                                </div>
                            <?php endforeach; ?>
                        </div>
                    </div>
                <?php endif; ?>
            </div>
        </div>
    </div>

    <div class="cd-panel">
        <div class="cd-panel-head">
            <div class="cd-panel-title">
                <span class="cd-panel-icon"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M6 2h12l2 20H4L6 2z"/><line x1="8" y1="7" x2="16" y2="7"/><line x1="9" y1="11" x2="15" y2="11"/></svg></span>
                <div>
                    <h2>Order Overview</h2>
                    <span class="cd-panel-sub">Tap a status to open the kitchen queue</span>
                </div>
            </div>
            <a href="<?= BASE_URL ?>/modules/pos/kitchen_queue.php" class="cd-link">Kitchen queue</a>
        </div>
        <div class="cd-panel-body">
            <div class="cd-status-grid">
                <?php foreach ($orderOverview as $ov): ?>
                    <a href="<?= BASE_URL ?>/modules/pos/kitchen_queue.php" class="cd-status-card <?= htmlspecialchars($ov['class']) ?>">
                        <span class="cd-status-dot"></span>
                        <span>
                            <span class="cd-status-count"><?= (int) $ov['count'] ?></span>
                            <span class="cd-status-label"><?= htmlspecialchars($ov['label']) ?></span>
                        </span>
                    </a>
                <?php endforeach; ?>
            </div>
        </div>
    </div>

    <div class="cd-panel">
        <div class="cd-panel-head">
            <div class="cd-panel-title">
                <span class="cd-panel-icon"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M12 3l10 18H2L12 3z"/><line x1="12" y1="9" x2="12" y2="14"/><line x1="12" y1="17" x2="12.01" y2="17"/></svg></span>
                <div>
                    <h2>Inventory Alerts</h2>
                    <span class="cd-panel-sub"><?= $lowStockCount ?> low &middot; <?= $outStockCount ?> out of stock</span>
                </div>
            </div>
            <a href="<?= BASE_URL ?>/modules/inventory/ingredients.php" class="cd-link">Inventory</a>
        </div>
        <div class="cd-panel-body">
            <?php if (empty($lowStockItems)): ?>
                <div class="cd-empty">All ingredients are above their minimum stock levels.</div>
            <?php else: ?>
                <div class="cd-table-wrap">
                    <table class="cd-table">
                        <thead><tr><th>Ingredient</th><th>In Stock</th><th>Minimum</th><th>Status</th></tr></thead>
                        <tbody>
                            <?php foreach ($lowStockItems as $item): ?>
                                <tr>
                                    <td><strong><?= htmlspecialchars($item['name']) ?></strong></td>
                                    <td><?= number_format((float) $item['stock_quantity']) ?> <?= htmlspecialchars($item['unit']) ?></td>
                                    <td><?= number_format((float) $item['min_stock_level']) ?> <?= htmlspecialchars($item['unit']) ?></td>
                                    <td><span class="cd-badge <?= $item['state'] === 'out' ? 'cancelled' : 'pending' ?>"><?= $item['state'] === 'out' ? 'Out of stock' : 'Low stock' ?></span></td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            <?php endif; ?>
        </div>
    </div>

    <div class="cd-panel">
        <div class="cd-panel-head">
            <div class="cd-panel-title">
                <span class="cd-panel-icon"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><rect x="2" y="5" width="20" height="14" rx="2"/><line x1="2" y1="10" x2="22" y2="10"/></svg></span>
                <div>
                    <h2>Recent Transactions</h2>
                    <span class="cd-panel-sub">Latest paid sales</span>
                </div>
            </div>
            <a href="<?= BASE_URL ?>/modules/pos/kitchen_queue.php" class="cd-link">View all</a>
        </div>
        <div class="cd-panel-body">
            <?php if (empty($recentTransactions)): ?>
                <div class="cd-empty">No paid transactions yet.</div>
            <?php else: ?>
                <div class="cd-table-wrap">
                    <table class="cd-table">
                        <thead>
                            <tr><th>Order</th><th>Customer</th><th>Items</th><th>Payment</th><th>Amount</th><th>Date</th><th>Status</th></tr>
                        </thead>
                        <tbody>
                            <?php foreach ($recentTransactions as $tx):
                                $pm = $paymentMeta((string) $tx['payment_method']);
                                $items = $itemsByOrder[(int) $tx['order_id']] ?? []; ?>
                                <tr>
                                    <td><strong>#<?= htmlspecialchars((string) $tx['order_id']) ?></strong></td>
                                    <td><?= htmlspecialchars($tx['customer_name']) ?></td>
                                    <td class="cd-items"><?= htmlspecialchars(implode(', ', $items) ?: '—') ?></td>
                                    <td><span class="cd-badge <?= htmlspecialchars($pm['class']) ?>"><?= htmlspecialchars($pm['label']) ?></span></td>
                                    <td><?= $money($tx['amount']) ?></td>
                                    <td><?= date('M j, g:i A', strtotime((string) $tx['created_at'])) ?></td>
                                    <td><span class="cd-badge <?= htmlspecialchars((string) $tx['order_status']) ?>"><?= htmlspecialchars(ucfirst((string) $tx['order_status'])) ?></span></td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            <?php endif; ?>
        </div>
    </div>
</div>

<script>
(function () {
    var root = document.querySelector('.cashier-dash');
    if (!root) return;
    var buttons = root.querySelectorAll('.cd-filter-btn');
    var panels = root.querySelectorAll('.cd-period');
    buttons.forEach(function (btn) {
        btn.addEventListener('click', function () {
            var target = btn.getAttribute('data-period');
            buttons.forEach(function (b) { b.classList.toggle('active', b === btn); });
            panels.forEach(function (panel) {
                panel.hidden = panel.getAttribute('data-period-panel') !== target;
            });
        });
    });
})();
</script>