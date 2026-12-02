<?php
$hourNow = (int) date('G');
$greeting = $hourNow < 12 ? 'Morning' : ($hourNow < 17 ? 'Afternoon' : 'Evening');
$displayName = trim((string) ($_SESSION['full_name'] ?? $_SESSION['username'] ?? 'there'));
$displayName = $displayName === '' ? 'there' : $displayName;
$today = date('Y-m-d');

$paidJoin = "LEFT JOIN transactions t ON o.order_id = t.order_id AND t.payment_status = 'paid'";

$queueStmt = $pdo->prepare("
    SELECT
        COALESCE(SUM(CASE WHEN o.status = 'pending' THEN 1 ELSE 0 END), 0) AS pending_orders,
        COALESCE(SUM(CASE WHEN o.status = 'preparing' THEN 1 ELSE 0 END), 0) AS preparing_orders,
        COALESCE(SUM(CASE WHEN o.status = 'ready' THEN 1 ELSE 0 END), 0) AS ready_orders
    FROM orders o
    {$paidJoin}
    WHERE o.status IN ('pending', 'preparing', 'ready')
");
$queueStmt->execute();
$queueStats = $queueStmt->fetch();

$pendingCount = (int) $queueStats['pending_orders'];
$preparingCount = (int) $queueStats['preparing_orders'];
$readyCount = (int) $queueStats['ready_orders'];
$totalQueue = $pendingCount + $preparingCount + $readyCount;

$completedStmt = $pdo->prepare("
    SELECT COUNT(*) AS completed_today
    FROM orders o
    {$paidJoin}
    WHERE o.status = 'completed' AND DATE(o.created_at) = ?
");
$completedStmt->execute([$today]);
$completedToday = (int) $completedStmt->fetchColumn();

$recentStmt = $pdo->query("
    SELECT o.order_id, o.order_number, o.kitchen_queue_number, o.customer_name, o.status, o.created_at,
           u.full_name AS cashier_name
    FROM orders o
    {$paidJoin}
    LEFT JOIN users u ON o.user_id = u.user_id
    WHERE o.status IN ('pending', 'preparing', 'ready')
    ORDER BY o.created_at ASC
    LIMIT 8
");
$recentKitchenOrders = $recentStmt->fetchAll();

$statusRows = $pdo->query("
    SELECT o.status, COUNT(*) AS count
    FROM orders o
    {$paidJoin}
    GROUP BY o.status
")->fetchAll();
$statusCounts = ['pending' => 0, 'preparing' => 0, 'ready' => 0, 'completed' => 0, 'cancelled' => 0];
foreach ($statusRows as $row) {
    $key = (string) $row['status'];
    if (array_key_exists($key, $statusCounts)) {
        $statusCounts[$key] = (int) $row['count'];
    }
}

$statusMeta = [
    'pending' => ['label' => 'Pending', 'color' => '#e9c27e'],
    'preparing' => ['label' => 'Preparing', 'color' => '#7f9fc4'],
    'ready' => ['label' => 'Ready for Pickup', 'color' => '#91bfa9'],
    'completed' => ['label' => 'Completed', 'color' => '#7da184'],
    'cancelled' => ['label' => 'Cancelled', 'color' => '#cf6f68'],
];

$statusTotal = (int) array_sum($statusCounts);
$donutR = 54;
$donutC = 2 * M_PI * $donutR;
$donutSegments = [];
$offset = 0.0;
foreach ($statusMeta as $key => $meta) {
    $value = (int) $statusCounts[$key];
    $fraction = $statusTotal > 0 ? $value / $statusTotal : 0;
    $dash = $fraction * $donutC;
    $donutSegments[] = [
        'key' => $key,
        'label' => $meta['label'],
        'color' => $meta['color'],
        'value' => $value,
        'dash' => $dash,
        'gap' => $donutC - $dash,
        'offset' => -$offset,
        'percent' => round($fraction * 100, 1),
    ];
    $offset += $dash;
}

$dailyStmt = $pdo->query("
    SELECT DATE(created_at) AS day, COUNT(*) AS orders
    FROM orders
    WHERE status <> 'cancelled' AND created_at >= DATE_SUB(CURDATE(), INTERVAL 6 DAY)
    GROUP BY DATE(created_at)
");
$dailyMap = [];
foreach ($dailyStmt->fetchAll() as $row) {
    $dailyMap[(string) $row['day']] = (int) $row['orders'];
}
$weekSeries = [];
for ($i = 6; $i >= 0; $i--) {
    $key = date('Y-m-d', strtotime('-' . $i . ' days'));
    $weekSeries[] = [
        'label' => date('D j', strtotime($key)),
        'orders' => $dailyMap[$key] ?? 0,
    ];
}
$weekTotal = (int) array_sum(array_column($weekSeries, 'orders'));
$weekMax = 1;
foreach ($weekSeries as $point) {
    $weekMax = max($weekMax, (int) $point['orders']);
}

$chartW = 640;
$chartH = 240;
$padL = 40;
$padR = 16;
$padT = 16;
$padB = 30;
$plotW = $chartW - $padL - $padR;
$plotH = $chartH - $padT - $padB;
$baselineY = $padT + $plotH;
$slot = $plotW / count($weekSeries);
$barW = $slot * 0.54;
$bars = [];
foreach ($weekSeries as $i => $point) {
    $h = $weekMax > 0 ? ((int) $point['orders'] / $weekMax) * $plotH : 0;
    $x = $padL + $slot * $i + ($slot - $barW) / 2;
    $y = $baselineY - $h;
    $bars[] = ['x' => $x, 'y' => $y, 'w' => $barW, 'h' => $h, 'label' => $point['label'], 'orders' => (int) $point['orders']];
}
$gridLines = [];
for ($g = 0; $g <= 4; $g++) {
    $gy = $padT + ($plotH / 4) * $g;
    $gridLines[] = ['y' => $gy, 'value' => (int) round($weekMax * (1 - $g / 4))];
}
?>

<style>
.cook-dash {
    --ck-cream: #fbf7f1;
    --ck-paper: #fffdf9;
    --ck-ink: #3d2b21;
    --ck-muted: #8a7462;
    --ck-brown: #5d4037;
    --ck-caramel: #c97b50;
    --ck-caramel-soft: #f8e6d8;
    --ck-sage: #7da184;
    --ck-sage-soft: #e9f1e7;
    --ck-warn: #d99045;
    --ck-warn-soft: #fbedd9;
    --ck-sky: #7f9fc4;
    --ck-sky-soft: #e8f1fb;
    --ck-danger: #cf6f68;
    --ck-danger-soft: #f9e3e1;
    --ck-line: rgba(139, 105, 78, 0.13);
    --ck-shadow: 0 14px 36px rgba(88, 58, 36, 0.08);
    --ck-radius: 22px;
    display: flex;
    flex-direction: column;
    gap: 20px;
    font-family: 'Poppins', sans-serif;
    animation: ckFade 0.45s ease both;
}
@keyframes ckFade { from { opacity: 0; transform: translateY(8px); } to { opacity: 1; transform: translateY(0); } }

.cook-dash .ck-hero {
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
        radial-gradient(circle at 88% 12%, rgba(125, 161, 132, 0.26) 0 90px, transparent 91px),
        radial-gradient(circle at 96% 92%, rgba(231, 154, 118, 0.22) 0 110px, transparent 111px),
        linear-gradient(135deg, #f7fbf4, #e9f1e7);
    box-shadow: var(--ck-shadow), inset 0 1px rgba(255, 255, 255, 0.9);
}
.cook-dash .ck-hero::before {
    content: '';
    position: absolute;
    top: -42px;
    left: 44%;
    width: 180px;
    height: 180px;
    border: 1px dashed rgba(125, 161, 132, 0.4);
    border-radius: 50%;
    pointer-events: none;
    animation: ckOrbit 28s linear infinite;
}
@keyframes ckOrbit { to { transform: rotate(360deg); } }
.cook-dash .ck-hero-left { position: relative; z-index: 1; }
.cook-dash .ck-eyebrow {
    display: inline-flex;
    align-items: center;
    gap: 7px;
    padding: 5px 12px;
    border: 1px solid rgba(255, 255, 255, 0.9);
    border-radius: 999px;
    background: rgba(255, 255, 255, 0.66);
    color: #5f805f;
    font-size: 11px;
    font-weight: 700;
    letter-spacing: 1.1px;
    text-transform: uppercase;
}
.cook-dash .ck-eyebrow svg { width: 14px; height: 14px; }
.cook-dash .ck-hero h1 {
    margin: 14px 0 6px;
    color: var(--ck-ink);
    font-family: 'Poppins', sans-serif;
    font-size: clamp(24px, 2.3vw, 32px);
    font-weight: 700;
    letter-spacing: -1px;
    line-height: 1.15;
}
.cook-dash .ck-hero-sub { margin: 0; color: var(--ck-muted); font-size: 13px; }
.cook-dash .ck-hero-actions { position: relative; z-index: 1; display: flex; gap: 12px; flex-wrap: wrap; }
.cook-dash .ck-btn {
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
.cook-dash .ck-btn svg { width: 18px; height: 18px; }
.cook-dash .ck-btn-primary {
    background: linear-gradient(135deg, #7da184, #5f805f);
    box-shadow: 0 12px 24px rgba(95, 128, 95, 0.26), inset 0 1px rgba(255, 255, 255, 0.4);
    color: #f7fbf4;
}
.cook-dash .ck-btn-primary:hover { transform: translateY(-2px); box-shadow: 0 16px 30px rgba(95, 128, 95, 0.32); }
.cook-dash .ck-btn-ghost { background: rgba(255, 255, 255, 0.72); border: 1px solid rgba(255, 255, 255, 0.9); color: var(--ck-brown); }
.cook-dash .ck-btn-ghost:hover { transform: translateY(-2px); background: #fffdf9; }

.cook-dash .ck-kpis { display: grid; grid-template-columns: repeat(4, minmax(0, 1fr)); gap: 16px; }
.cook-dash .ck-kpi {
    position: relative;
    overflow: hidden;
    min-height: 150px;
    padding: 18px;
    border: 1px solid rgba(255, 255, 255, 0.92);
    border-radius: var(--ck-radius);
    background: var(--ck-paper);
    box-shadow: var(--ck-shadow);
    transition: transform 0.24s ease, box-shadow 0.24s ease, border-color 0.24s ease;
}
.cook-dash .ck-kpi::after {
    content: '';
    position: absolute;
    right: -30px;
    bottom: -38px;
    width: 110px;
    height: 110px;
    border-radius: 50%;
    background: var(--ck-kpi-soft, var(--ck-caramel-soft));
    opacity: 0.5;
    pointer-events: none;
}
.cook-dash .ck-kpi:hover { border-color: rgba(125, 161, 132, 0.5); box-shadow: 0 20px 42px rgba(88, 58, 36, 0.13); transform: translateY(-3px); }
.cook-dash .ck-kpi-top { position: relative; z-index: 1; display: flex; align-items: flex-start; justify-content: space-between; gap: 10px; }
.cook-dash .ck-kpi-icon {
    display: inline-flex;
    align-items: center;
    justify-content: center;
    width: 42px;
    height: 42px;
    border-radius: 14px;
    background: var(--ck-kpi-soft, var(--ck-caramel-soft));
    color: var(--ck-kpi-color, var(--ck-caramel));
    box-shadow: 0 6px 14px rgba(88, 58, 36, 0.08), inset 0 1px rgba(255, 255, 255, 0.9);
}
.cook-dash .ck-kpi-icon svg { width: 21px; height: 21px; }
.cook-dash .ck-kpi-label { position: relative; z-index: 1; display: block; margin-top: 15px; color: var(--ck-muted); font-size: 11.5px; font-weight: 600; }
.cook-dash .ck-kpi-value { position: relative; z-index: 1; display: block; margin-top: 3px; color: var(--ck-ink); font-size: 26px; font-weight: 700; letter-spacing: -0.8px; line-height: 1.2; }
.cook-dash .ck-kpi-note { position: relative; z-index: 1; display: block; margin-top: 8px; font-size: 10.5px; color: var(--ck-muted); }
.cook-dash .ck-kpi--queue { --ck-kpi-soft: #e9f1e7; --ck-kpi-color: #5f805f; }
.cook-dash .ck-kpi--pending { --ck-kpi-soft: #fbedd9; --ck-kpi-color: #c27d36; }
.cook-dash .ck-kpi--preparing { --ck-kpi-soft: #e8f1fb; --ck-kpi-color: #6a86ad; }
.cook-dash .ck-kpi--completed { --ck-kpi-soft: #e9f1e7; --ck-kpi-color: #5f805f; }

.cook-dash .ck-grid { display: grid; grid-template-columns: minmax(0, 1.6fr) minmax(300px, 0.9fr); gap: 20px; }
.cook-dash .ck-panel { min-width: 0; border: 1px solid rgba(255, 255, 255, 0.92); border-radius: 24px; background: var(--ck-paper); box-shadow: var(--ck-shadow); }
.cook-dash .ck-panel-head { display: flex; align-items: flex-start; justify-content: space-between; gap: 16px; padding: 18px 22px 14px; border-bottom: 1px solid var(--ck-line); }
.cook-dash .ck-panel-title { display: flex; align-items: center; gap: 11px; min-width: 0; }
.cook-dash .ck-panel-icon { display: inline-flex; align-items: center; justify-content: center; flex: 0 0 38px; width: 38px; height: 38px; border-radius: 13px; background: var(--ck-sage-soft); color: var(--ck-sage); }
.cook-dash .ck-panel-icon svg { width: 19px; height: 19px; }
.cook-dash .ck-panel h2 { margin: 0; color: var(--ck-ink); font-size: 15.5px; font-weight: 700; letter-spacing: -0.3px; }
.cook-dash .ck-panel-sub { display: block; margin-top: 2px; color: var(--ck-muted); font-size: 11px; }
.cook-dash .ck-link { display: inline-flex; align-items: center; gap: 5px; color: #5f805f; font-size: 11.5px; font-weight: 700; text-decoration: none; }
.cook-dash .ck-link:hover { color: var(--ck-brown); text-decoration: underline; }
.cook-dash .ck-panel-body { padding: 18px 22px 22px; }
.cook-dash .ck-chart-summary { display: flex; flex-wrap: wrap; gap: 24px; margin-bottom: 10px; }
.cook-dash .ck-chart-metric span { display: block; color: var(--ck-muted); font-size: 10.5px; font-weight: 600; }
.cook-dash .ck-chart-metric strong { color: var(--ck-ink); font-size: 21px; font-weight: 700; letter-spacing: -0.6px; }
.cook-dash .ck-chart-wrap { width: 100%; }
.cook-dash .ck-chart-wrap svg { display: block; width: 100%; height: auto; }
.cook-dash .ck-grid-line { stroke: rgba(139, 105, 78, 0.12); stroke-width: 1; }
.cook-dash .ck-axis-text { fill: #8a7462; font-family: 'Poppins', sans-serif; font-size: 10px; }
.cook-dash .ck-bar { fill: rgba(125, 161, 132, 0.55); transition: fill 0.2s ease; }
.cook-dash .ck-bar:hover { fill: #5f805f; }

.cook-dash .ck-donut-layout { display: grid; grid-template-columns: 150px minmax(0, 1fr); gap: 18px; align-items: center; }
.cook-dash .ck-donut-wrap { position: relative; width: 150px; height: 150px; }
.cook-dash .ck-donut-wrap svg { display: block; width: 150px; height: 150px; transform: rotate(-90deg); }
.cook-dash .ck-donut-center { position: absolute; inset: 0; display: flex; flex-direction: column; align-items: center; justify-content: center; pointer-events: none; }
.cook-dash .ck-donut-center span { color: var(--ck-muted); font-size: 10px; font-weight: 600; }
.cook-dash .ck-donut-center strong { color: var(--ck-ink); font-size: 18px; font-weight: 700; }
.cook-dash .ck-legend { display: flex; flex-direction: column; gap: 9px; }
.cook-dash .ck-legend-row { display: grid; grid-template-columns: 10px minmax(0, 1fr) auto; align-items: center; gap: 9px; font-size: 11px; }
.cook-dash .ck-legend-dot { width: 9px; height: 9px; border-radius: 3px; }
.cook-dash .ck-legend-name { color: var(--ck-ink); font-weight: 700; }
.cook-dash .ck-legend-meta { display: block; color: var(--ck-muted); font-size: 9.5px; font-weight: 500; }
.cook-dash .ck-legend-value { color: var(--ck-brown); font-weight: 700; text-align: right; }

.cook-dash .ck-table-wrap { overflow-x: auto; }
.cook-dash .ck-table { width: 100%; border-collapse: separate; border-spacing: 0 7px; font-family: 'Poppins', sans-serif; }
.cook-dash .ck-table th { padding: 0 12px 5px; color: var(--ck-muted); font-size: 10px; font-weight: 700; letter-spacing: 0.7px; text-align: left; text-transform: uppercase; white-space: nowrap; }
.cook-dash .ck-table td { padding: 11px 12px; border-top: 1px solid var(--ck-line); border-bottom: 1px solid var(--ck-line); background: rgba(255, 253, 249, 0.86); color: var(--ck-brown); font-size: 11.5px; white-space: nowrap; }
.cook-dash .ck-table td:first-child { border-left: 1px solid var(--ck-line); border-radius: 13px 0 0 13px; }
.cook-dash .ck-table td:last-child { border-right: 1px solid var(--ck-line); border-radius: 0 13px 13px 0; }
.cook-dash .ck-table tbody tr:hover td { background: #f4f9f0; }
.cook-dash .ck-table strong { color: var(--ck-ink); }
.cook-dash .ck-badge { display: inline-flex; align-items: center; padding: 4px 9px; border-radius: 999px; font-size: 10px; font-weight: 700; }
.cook-dash .ck-badge.pending { background: var(--ck-warn-soft); color: #c27d36; }
.cook-dash .ck-badge.preparing { background: var(--ck-sky-soft); color: #6a86ad; }
.cook-dash .ck-badge.ready, .cook-dash .ck-badge.completed { background: var(--ck-sage-soft); color: #5f805f; }
.cook-dash .ck-badge.cancelled { background: var(--ck-danger-soft); color: #b85f58; }

.cook-dash .ck-status-grid { display: grid; grid-template-columns: repeat(5, minmax(0, 1fr)); gap: 14px; }
.cook-dash .ck-status-card { display: flex; align-items: center; gap: 12px; padding: 15px; border: 1px solid rgba(255, 255, 255, 0.94); border-radius: 18px; background: var(--ck-paper); box-shadow: var(--ck-shadow); text-decoration: none; color: inherit; transition: transform 0.2s ease, box-shadow 0.2s ease; }
.cook-dash .ck-status-card:hover { transform: translateY(-3px); box-shadow: 0 16px 30px rgba(88, 58, 36, 0.12); }
.cook-dash .ck-status-dot { width: 10px; height: 10px; border-radius: 50%; flex: 0 0 10px; }
.cook-dash .ck-status-count { display: block; color: var(--ck-ink); font-size: 20px; font-weight: 700; line-height: 1.1; }
.cook-dash .ck-status-label { display: block; margin-top: 2px; color: var(--ck-muted); font-size: 10px; font-weight: 600; }

.cook-dash .ck-empty { padding: 26px 16px; border: 1px dashed rgba(139, 105, 78, 0.2); border-radius: 16px; background: rgba(255, 250, 243, 0.7); color: var(--ck-muted); font-size: 12px; text-align: center; }

@media (max-width: 1080px) {
    .cook-dash .ck-kpis { grid-template-columns: repeat(2, minmax(0, 1fr)); }
    .cook-dash .ck-grid { grid-template-columns: minmax(0, 1fr); }
    .cook-dash .ck-status-grid { grid-template-columns: repeat(3, minmax(0, 1fr)); }
}
@media (max-width: 560px) {
    .cook-dash .ck-kpis { grid-template-columns: minmax(0, 1fr); }
    .cook-dash .ck-donut-layout { grid-template-columns: minmax(0, 1fr); justify-items: center; }
    .cook-dash .ck-status-grid { grid-template-columns: repeat(2, minmax(0, 1fr)); }
    .cook-dash .ck-hero { flex-direction: column; align-items: flex-start; }
}
</style>

<div class="cook-dash">
    <div class="ck-hero">
        <div class="ck-hero-left">
            <span class="ck-eyebrow">
                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M3 8h15v8a5 5 0 0 1-5 5H8a5 5 0 0 1-5-5V8z"/><path d="M18 8h1a4 4 0 0 1 0 8h-1"/><line x1="7" y1="2" x2="7" y2="5"/><line x1="11" y1="2" x2="11" y2="5"/><line x1="15" y1="2" x2="15" y2="5"/></svg>
                Cook Dashboard
            </span>
            <h1><?= $greeting ?>, <?= htmlspecialchars($displayName) ?></h1>
            <p class="ck-hero-sub"><?= date('l, F j, Y') ?> &middot; Keep the kitchen queue moving.</p>
        </div>
        <div class="ck-hero-actions">
            <a href="<?= BASE_URL ?>/modules/pos/kitchen_queue.php" class="ck-btn ck-btn-primary">
                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M3 8h15v8a5 5 0 0 1-5 5H8a5 5 0 0 1-5-5V8z"/><path d="M18 8h1a4 4 0 0 1 0 8h-1"/></svg>
                Open Kitchen Queue
            </a>
            <a href="<?= BASE_URL ?>/modules/settings/settings.php" class="ck-btn ck-btn-ghost">
                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><circle cx="12" cy="12" r="3"/><path d="M19.4 15a1.65 1.65 0 0 0 .33 1.82l.06.06a2 2 0 1 1-2.83 2.83l-.06-.06a1.65 1.65 0 0 0-1.82-.33 1.65 1.65 0 0 0-1 1.51V21a2 2 0 0 1-4 0v-.09A1.65 1.65 0 0 0 9 19.4a1.65 1.65 0 0 0-1.82.33l-.06.06a2 2 0 1 1-2.83-2.83l.06-.06a1.65 1.65 0 0 0 .33-1.82 1.65 1.65 0 0 0-1.51-1H3a2 2 0 0 1 0-4h.09A1.65 1.65 0 0 0 4.6 9a1.65 1.65 0 0 0-.33-1.82l-.06-.06a2 2 0 1 1 2.83-2.83l.06.06a1.65 1.65 0 0 0 1.82.33H9a1.65 1.65 0 0 0 1-1.51V3a2 2 0 0 1 4 0v.09a1.65 1.65 0 0 0 1 1.51 1.65 1.65 0 0 0 1.82-.33l.06-.06a2 2 0 1 1 2.83 2.83l-.06.06a1.65 1.65 0 0 0-.33 1.82V9a1.65 1.65 0 0 0 1.51 1H21a2 2 0 0 1 0 4h-.09a1.65 1.65 0 0 0-1.51 1z"/></svg>
                Settings
            </a>
        </div>
    </div>

    <div class="ck-kpis">
        <div class="ck-kpi ck-kpi--queue">
            <div class="ck-kpi-top">
                <span class="ck-kpi-icon"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M3 8h15v8a5 5 0 0 1-5 5H8a5 5 0 0 1-5-5V8z"/><path d="M18 8h1a4 4 0 0 1 0 8h-1"/></svg></span>
            </div>
            <span class="ck-kpi-label">Total Orders In Queue</span>
            <span class="ck-kpi-value"><?= $totalQueue ?></span>
            <span class="ck-kpi-note">Pending, preparing &amp; ready</span>
        </div>
        <div class="ck-kpi ck-kpi--pending">
            <div class="ck-kpi-top">
                <span class="ck-kpi-icon"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><circle cx="12" cy="12" r="10"/><polyline points="12 6 12 12 16 14"/></svg></span>
            </div>
            <span class="ck-kpi-label">Pending Orders</span>
            <span class="ck-kpi-value"><?= $pendingCount ?></span>
            <span class="ck-kpi-note">Waiting to be started</span>
        </div>
        <div class="ck-kpi ck-kpi--preparing">
            <div class="ck-kpi-top">
                <span class="ck-kpi-icon"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M12 2v4"/><path d="M4.93 4.93l2.83 2.83"/><path d="M2 12h4"/><path d="M6.34 17.66l-2.83 2.83"/><path d="M12 22v-4"/><path d="M17.66 17.66l2.83 2.83"/><path d="M22 12h-4"/><path d="M17.66 6.34l2.83-2.83"/></svg></span>
            </div>
            <span class="ck-kpi-label">Preparing</span>
            <span class="ck-kpi-value"><?= $preparingCount ?></span>
            <span class="ck-kpi-note"><?= $readyCount ?> ready for pickup</span>
        </div>
        <div class="ck-kpi ck-kpi--completed">
            <div class="ck-kpi-top">
                <span class="ck-kpi-icon"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><polyline points="20 6 9 17 4 12"/></svg></span>
            </div>
            <span class="ck-kpi-label">Completed Today</span>
            <span class="ck-kpi-value"><?= $completedToday ?></span>
            <span class="ck-kpi-note">Fulfilled orders today</span>
        </div>
    </div>

    <div class="ck-grid">
        <div class="ck-panel">
            <div class="ck-panel-head">
                <div class="ck-panel-title">
                    <span class="ck-panel-icon"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><line x1="12" y1="20" x2="12" y2="10"/><line x1="18" y1="20" x2="18" y2="4"/><line x1="6" y1="20" x2="6" y2="16"/></svg></span>
                    <div>
                        <h2>Orders Received</h2>
                        <span class="ck-panel-sub">Last 7 days</span>
                    </div>
                </div>
                <a href="<?= BASE_URL ?>/modules/pos/kitchen_queue.php" class="ck-link">View queue</a>
            </div>
            <div class="ck-panel-body">
                <div class="ck-chart-summary">
                    <div class="ck-chart-metric"><span>7-day orders</span><strong><?= $weekTotal ?></strong></div>
                    <div class="ck-chart-metric"><span>Busiest day</span><strong><?= $weekMax ?> orders</strong></div>
                </div>
                <div class="ck-chart-wrap">
                    <svg viewBox="0 0 <?= $chartW ?> <?= $chartH ?>" role="img" aria-label="Orders received over the last 7 days">
                        <?php foreach ($gridLines as $grid): ?>
                            <line class="ck-grid-line" x1="<?= $padL ?>" y1="<?= round($grid['y'], 1) ?>" x2="<?= $padL + $plotW ?>" y2="<?= round($grid['y'], 1) ?>" />
                            <text class="ck-axis-text" x="4" y="<?= round($grid['y'] + 3, 1) ?>"><?= (int) $grid['value'] ?></text>
                        <?php endforeach; ?>
                        <?php foreach ($bars as $bar): ?>
                            <rect class="ck-bar" x="<?= round($bar['x'], 1) ?>" y="<?= round($bar['y'], 1) ?>" width="<?= round($bar['w'], 1) ?>" height="<?= round(max(0, $bar['h']), 1) ?>" rx="5">
                                <title><?= htmlspecialchars($bar['label']) ?>: <?= (int) $bar['orders'] ?> order<?= (int) $bar['orders'] === 1 ? '' : 's' ?></title>
                            </rect>
                            <text class="ck-axis-text" x="<?= round($bar['x'] + $bar['w'] / 2, 1) ?>" y="<?= $chartH - 8 ?>" text-anchor="middle"><?= htmlspecialchars($bar['label']) ?></text>
                        <?php endforeach; ?>
                    </svg>
                </div>
            </div>
        </div>

        <div class="ck-panel">
            <div class="ck-panel-head">
                <div class="ck-panel-title">
                    <span class="ck-panel-icon"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M21.21 15.89A10 10 0 1 1 8 2.83"/><path d="M22 12A10 10 0 0 0 12 2v10z"/></svg></span>
                    <div>
                        <h2>Order Status Overview</h2>
                        <span class="ck-panel-sub">All paid orders</span>
                    </div>
                </div>
            </div>
            <div class="ck-panel-body">
                <?php if ($statusTotal <= 0): ?>
                    <div class="ck-empty">No orders yet.</div>
                <?php else: ?>
                    <div class="ck-donut-layout">
                        <div class="ck-donut-wrap">
                            <svg viewBox="0 0 150 150" role="img" aria-label="Order status distribution">
                                <circle cx="75" cy="75" r="<?= $donutR ?>" fill="none" stroke="#f0e7dc" stroke-width="18" />
                                <?php foreach ($donutSegments as $seg): ?>
                                    <circle cx="75" cy="75" r="<?= $donutR ?>" fill="none" stroke="<?= $seg['color'] ?>" stroke-width="18"
                                            stroke-dasharray="<?= round($seg['dash'], 2) ?> <?= round($seg['gap'], 2) ?>"
                                            stroke-dashoffset="<?= round($seg['offset'], 2) ?>">
                                        <title><?= htmlspecialchars($seg['label']) ?>: <?= (int) $seg['value'] ?> (<?= $seg['percent'] ?>%)</title>
                                    </circle>
                                <?php endforeach; ?>
                            </svg>
                            <div class="ck-donut-center"><span>Total</span><strong><?= $statusTotal ?></strong></div>
                        </div>
                        <div class="ck-legend">
                            <?php foreach ($donutSegments as $seg): ?>
                                <div class="ck-legend-row">
                                    <span class="ck-legend-dot" style="background:<?= $seg['color'] ?>;"></span>
                                    <span>
                                        <span class="ck-legend-name"><?= htmlspecialchars($seg['label']) ?></span>
                                        <span class="ck-legend-meta"><?= $seg['percent'] ?>%</span>
                                    </span>
                                    <span class="ck-legend-value"><?= (int) $seg['value'] ?></span>
                                </div>
                            <?php endforeach; ?>
                        </div>
                    </div>
                <?php endif; ?>
            </div>
        </div>
    </div>

    <div class="ck-panel">
        <div class="ck-panel-head">
            <div class="ck-panel-title">
                <span class="ck-panel-icon"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M3 8h15v8a5 5 0 0 1-5 5H8a5 5 0 0 1-5-5V8z"/><path d="M18 8h1a4 4 0 0 1 0 8h-1"/></svg></span>
                <div>
                    <h2>Recent Kitchen Orders</h2>
                    <span class="ck-panel-sub">Oldest first &middot; in queue</span>
                </div>
            </div>
            <a href="<?= BASE_URL ?>/modules/pos/kitchen_queue.php" class="ck-link">Full queue</a>
        </div>
        <div class="ck-panel-body">
            <?php if (empty($recentKitchenOrders)): ?>
                <div class="ck-empty">No orders are currently in the kitchen queue.</div>
            <?php else: ?>
                <div class="ck-table-wrap">
                    <table class="ck-table">
                        <thead>
                            <tr><th>Queue #</th><th>Order</th><th>Customer</th><th>Cashier</th><th>Status</th><th>Received</th></tr>
                        </thead>
                        <tbody>
                            <?php foreach ($recentKitchenOrders as $order): ?>
                                <tr>
                                    <td><strong>#<?= htmlspecialchars($order['kitchen_queue_number'] ?? $order['order_number'] ?? (string) $order['order_id']) ?></strong></td>
                                    <td><?= htmlspecialchars($order['order_number'] ?? (string) $order['order_id']) ?></td>
                                    <td><?= htmlspecialchars($order['customer_name'] ?: 'Walk-in Customer') ?></td>
                                    <td><?= htmlspecialchars($order['cashier_name'] ?? '—') ?></td>
                                    <td><span class="ck-badge <?= htmlspecialchars((string) $order['status']) ?>"><?= htmlspecialchars(ucfirst((string) $order['status'])) ?></span></td>
                                    <td><?= date('M j, g:i A', strtotime((string) $order['created_at'])) ?></td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            <?php endif; ?>
        </div>
    </div>
</div>