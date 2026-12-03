<?php
require_once __DIR__ . '/../../config/session.php';
require_once __DIR__ . '/../../config/constants.php';
require_once __DIR__ . '/../../config/database.php';
require_once __DIR__ . '/../../includes/functions.php';
require_once __DIR__ . '/../../includes/auth.php';
requireLogin();

$page_title = 'Daily Sales Report';

function reportRequestString(array $data, string $key, string $default = ''): string
{
    $value = $data[$key] ?? $default;
    return is_scalar($value) ? trim((string) $value) : $default;
}

function isValidReportDate(string $value): bool
{
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $value)) {
        return false;
    }

    $date = DateTime::createFromFormat('Y-m-d', $value);
    return $date !== false && $date->format('Y-m-d') === $value;
}

function databaseReportDate(): string
{
    global $pdo;

    try {
        $value = $pdo->query('SELECT CURDATE()')->fetchColumn();
        if (isValidReportDate((string) $value)) {
            return (string) $value;
        }
    } catch (Throwable $e) {
    }

    return date('Y-m-d');
}

function databaseReportNow(): string
{
    global $pdo;

    try {
        $value = $pdo->query('SELECT NOW()')->fetchColumn();
        if ($value) {
            return (string) $value;
        }
    } catch (Throwable $e) {
    }

    return date('Y-m-d H:i:s');
}

function reportMoney($value): string
{
    return '₱' . number_format((float) $value, 2);
}

function reportRangeLabel(string $start, string $end): string
{
    if ($start === $end) {
        return date('M j, Y', strtotime($start));
    }

    $startLabel = date('M j', strtotime($start));
    $endLabel = date('M j, Y', strtotime($end));

    if (date('Y', strtotime($start)) !== date('Y', strtotime($end))) {
        $startLabel = date('M j, Y', strtotime($start));
    }

    return $startLabel . ' – ' . $endLabel;
}

function previousReportRange(string $start, string $end): array
{
    $days = (int) round((strtotime($end) - strtotime($start)) / 86400) + 1;
    $previousEnd = date('Y-m-d', strtotime($start . ' -1 day'));
    $previousStart = date('Y-m-d', strtotime($previousEnd . ' -' . max(0, $days - 1) . ' days'));

    return [
        'start' => $previousStart,
        'end' => $previousEnd,
        'label' => reportRangeLabel($previousStart, $previousEnd),
        'days' => $days,
    ];
}

function reportTrend($current, $previous): array
{
    $current = (float) $current;
    $previous = (float) $previous;

    if ($previous <= 0) {
        if ($current <= 0) {
            return ['class' => 'flat', 'text' => '0%'];
        }
        return ['class' => 'up', 'text' => 'New'];
    }

    $percent = (($current - $previous) / $previous) * 100;
    if (abs($percent) < 0.05) {
        return ['class' => 'flat', 'text' => '0%'];
    }

    return [
        'class' => $percent > 0 ? 'up' : 'down',
        'text' => ($percent > 0 ? '+' : '') . number_format($percent, 1) . '%',
    ];
}

function reportUrl(array $overrides = []): string
{
    $keys = ['period', 'date', 'date_from', 'date_to', 'q', 'payment', 'cashier', 'top'];
    $params = [];

    foreach ($keys as $key) {
        if (isset($_GET[$key]) && is_scalar($_GET[$key])) {
            $params[$key] = (string) $_GET[$key];
        }
    }

    foreach ($overrides as $key => $value) {
        if ($value === null) {
            unset($params[$key]);
        } else {
            $params[$key] = (string) $value;
        }
    }

    $url = BASE_URL . '/modules/reports/daily_sales.php';
    return $url . ($params ? '?' . http_build_query($params) : '');
}

function buildSalesWhere(array $range, array $options = []): array
{
    $where = [
        "o.status <> 'cancelled'",
        't.amount > 0',
        "t.payment_status = 'paid'",
        't.created_at >= ?',
        't.created_at <= ?',
    ];
    $params = [
        $range['start'] . ' 00:00:00',
        $range['end'] . ' 23:59:59',
    ];

    if (!empty($options['payment'])) {
        $where[] = 't.payment_method = ?';
        $params[] = $options['payment'];
    }

    if (!empty($options['cashier'])) {
        $where[] = 'o.user_id = ?';
        $params[] = (int) $options['cashier'];
    }

    if (!empty($options['search'])) {
        $like = '%' . $options['search'] . '%';
        $where[] = "(
            CAST(t.transaction_id AS CHAR) LIKE ?
            OR t.receipt_number LIKE ?
            OR t.reference_number LIKE ?
            OR o.customer_name LIKE ?
            OR u.full_name LIKE ?
            OR EXISTS (
                SELECT 1 FROM order_items searchItem
                WHERE searchItem.order_id = t.order_id
                  AND searchItem.product_name LIKE ?
            )
        )";
        array_push($params, $like, $like, $like, $like, $like, $like);
    }

    return ['sql' => implode(' AND ', $where), 'params' => $params];
}

function fetchSalesSummary(PDO $pdo, array $range, array $options = []): array
{
    $filter = buildSalesWhere($range, $options);
    $whereSql = $filter['sql'];
    $params = $filter['params'];

    $stmt = $pdo->prepare("
        SELECT COUNT(*) AS transactions,
               COALESCE(SUM(t.amount), 0) AS net_sales,
               COALESCE(SUM(t.discount_amount), 0) AS discounts
        FROM transactions t
        INNER JOIN orders o ON o.order_id = t.order_id
        LEFT JOIN users u ON u.user_id = o.user_id
        WHERE $whereSql
    ");
    $stmt->execute($params);
    $row = $stmt->fetch() ?: [];

    $net = (float) ($row['net_sales'] ?? 0);
    $discounts = (float) ($row['discounts'] ?? 0);

    $stmt = $pdo->prepare("
        SELECT COALESCE(SUM(oi.quantity), 0)
        FROM order_items oi
        INNER JOIN (
            SELECT DISTINCT t.order_id
            FROM transactions t
            INNER JOIN orders o ON o.order_id = t.order_id
            LEFT JOIN users u ON u.user_id = o.user_id
            WHERE $whereSql
        ) filtered ON filtered.order_id = oi.order_id
    ");
    $stmt->execute($params);
    $itemsSold = (int) $stmt->fetchColumn();

    return [
        'transactions' => (int) ($row['transactions'] ?? 0),
        'net_sales' => $net,
        'discounts' => $discounts,
        'gross_sales' => $net + $discounts,
        'items_sold' => $itemsSold,
        'average' => (int) ($row['transactions'] ?? 0) > 0 ? $net / (int) $row['transactions'] : 0,
    ];
}

function fetchHourlySales(PDO $pdo, array $range, array $options = []): array
{
    $filter = buildSalesWhere($range, $options);
    $whereSql = $filter['sql'];

    $stmt = $pdo->prepare("
        SELECT HOUR(t.created_at) AS sales_hour,
               COUNT(*) AS transactions,
               COALESCE(SUM(t.amount), 0) AS total
        FROM transactions t
        INNER JOIN orders o ON o.order_id = t.order_id
        LEFT JOIN users u ON u.user_id = o.user_id
        WHERE $whereSql
        GROUP BY HOUR(t.created_at)
        ORDER BY sales_hour ASC
    ");
    $stmt->execute($filter['params']);

    $hours = [];
    foreach ($stmt->fetchAll() as $row) {
        $hours[(int) $row['sales_hour']] = [
            'transactions' => (int) $row['transactions'],
            'total' => (float) $row['total'],
        ];
    }

    return $hours;
}

function fetchPaymentBreakdown(PDO $pdo, array $range, array $options = []): array
{
    $filter = buildSalesWhere($range, $options);
    $whereSql = $filter['sql'];

    $stmt = $pdo->prepare("
        SELECT t.payment_method,
               COUNT(*) AS transactions,
               COALESCE(SUM(t.amount), 0) AS total
        FROM transactions t
        INNER JOIN orders o ON o.order_id = t.order_id
        LEFT JOIN users u ON u.user_id = o.user_id
        WHERE $whereSql
        GROUP BY t.payment_method
        ORDER BY total DESC
    ");
    $stmt->execute($filter['params']);

    $buckets = [
        'cash' => ['label' => 'Cash', 'total' => 0.0, 'transactions' => 0, 'methods' => []],
        'ewallet' => ['label' => 'E-Wallet', 'total' => 0.0, 'transactions' => 0, 'methods' => []],
        'card' => ['label' => 'Card', 'total' => 0.0, 'transactions' => 0, 'methods' => []],
        'other' => ['label' => 'Other', 'total' => 0.0, 'transactions' => 0, 'methods' => []],
    ];

    foreach ($stmt->fetchAll() as $row) {
        $method = strtolower((string) $row['payment_method']);

        if ($method === 'cash') {
            $bucket = 'cash';
        } elseif (in_array($method, ['gcash', 'qrph', 'maya', 'ewallet'], true)) {
            $bucket = 'ewallet';
        } elseif (in_array($method, ['card', 'credit_card', 'debit_card'], true)) {
            $bucket = 'card';
        } else {
            $bucket = 'other';
        }

        $buckets[$bucket]['total'] += (float) $row['total'];
        $buckets[$bucket]['transactions'] += (int) $row['transactions'];
        if ($method !== '' && !in_array($method, $buckets[$bucket]['methods'], true)) {
            $buckets[$bucket]['methods'][] = $method;
        }
    }

    return $buckets;
}

function fetchTopProducts(PDO $pdo, array $range, int $limit, array $options = []): array
{
    $filter = buildSalesWhere($range, $options);
    $whereSql = $filter['sql'];

    $stmt = $pdo->prepare("
        SELECT COALESCE(oi.product_name, 'Unknown product') AS product_name,
               SUM(oi.quantity) AS quantity,
               SUM(oi.quantity * oi.price) AS total
        FROM order_items oi
        INNER JOIN (
            SELECT DISTINCT t.order_id
            FROM transactions t
            INNER JOIN orders o ON o.order_id = t.order_id
            LEFT JOIN users u ON u.user_id = o.user_id
            WHERE $whereSql
        ) filtered ON filtered.order_id = oi.order_id
        GROUP BY oi.product_id, oi.product_name
        ORDER BY quantity DESC, total DESC, product_name ASC
        LIMIT ?
    ");
    $params = $filter['params'];
    $params[] = $limit;
    $stmt->execute($params);

    return $stmt->fetchAll();
}

function countReportTransactions(PDO $pdo, array $range, array $options = []): int
{
    $filter = buildSalesWhere($range, $options);
    $whereSql = $filter['sql'];

    $stmt = $pdo->prepare("
        SELECT COUNT(*)
        FROM transactions t
        INNER JOIN orders o ON o.order_id = t.order_id
        LEFT JOIN users u ON u.user_id = o.user_id
        WHERE $whereSql
    ");
    $stmt->execute($filter['params']);

    return (int) $stmt->fetchColumn();
}

function fetchTransactionRows(PDO $pdo, array $range, array $options, int $page, int $perPage): array
{
    $filter = buildSalesWhere($range, $options);
    $whereSql = $filter['sql'];

    $stmt = $pdo->prepare("
        SELECT t.transaction_id, t.order_id, t.amount, t.discount_amount,
               t.discount_type, t.payment_method, t.created_at AS paid_at, t.receipt_number,
               t.reference_number, t.cash_received, t.change_due,
               o.customer_name, o.status AS order_status,
               u.full_name AS cashier_name,
               COALESCE(items.quantity, 0) AS items_quantity,
               COALESCE(items.subtotal, t.amount + t.discount_amount) AS subtotal,
               COALESCE(items.items_text, '—') AS items_text
        FROM transactions t
        INNER JOIN orders o ON o.order_id = t.order_id
        LEFT JOIN users u ON u.user_id = o.user_id
        LEFT JOIN (
            SELECT order_id,
                   SUM(quantity) AS quantity,
                   SUM(quantity * price) AS subtotal,
                   GROUP_CONCAT(CONCAT(quantity, '× ', product_name) ORDER BY order_item_id SEPARATOR ', ') AS items_text
            FROM order_items
            GROUP BY order_id
        ) items ON items.order_id = t.order_id
        WHERE $whereSql
        ORDER BY t.created_at DESC, t.transaction_id DESC
        LIMIT ? OFFSET ?
    ");
    $params = $filter['params'];
    $params[] = $perPage;
    $params[] = ($page - 1) * $perPage;
    $stmt->execute($params);

    return $stmt->fetchAll();
}

function loadTransactionItems(PDO $pdo, array $orderIds): array
{
    $orderIds = array_values(array_unique(array_map('intval', $orderIds)));
    if (empty($orderIds)) {
        return [];
    }

    $placeholders = implode(',', array_fill(0, count($orderIds), '?'));
    $stmt = $pdo->prepare("SELECT * FROM order_items WHERE order_id IN ($placeholders) ORDER BY order_id ASC, order_item_id ASC");
    $stmt->execute($orderIds);
    $items = $stmt->fetchAll();

    $addonsByItem = [];
    $addonIds = [];
    foreach ($items as $item) {
        $addonIds[] = (int) $item['order_item_id'];
    }

    if (!empty($addonIds)) {
        $addonPlaceholders = implode(',', array_fill(0, count($addonIds), '?'));
        $addonStmt = $pdo->prepare("SELECT * FROM order_addons WHERE order_item_id IN ($addonPlaceholders) ORDER BY order_addon_id ASC");
        $addonStmt->execute($addonIds);

        foreach ($addonStmt->fetchAll() as $addon) {
            $addonsByItem[(int) $addon['order_item_id']][] = $addon;
        }
    }

    $grouped = [];
    foreach ($items as $item) {
        $itemId = (int) $item['order_item_id'];
        $item['addons'] = $addonsByItem[$itemId] ?? [];
        $grouped[(int) $item['order_id']][] = $item;
    }

    return $grouped;
}

function paymentLabel(string $method): string
{
    $labels = [
        'cash' => 'Cash',
        'card' => 'Card',
        'credit_card' => 'Credit Card',
        'debit_card' => 'Debit Card',
        'gcash' => 'GCash',
        'qrph' => 'QRPh',
        'maya' => 'Maya',
        'bank_payment' => 'Bank Payment (temporary/manual)',
        'ewallet' => 'E-Wallet',
    ];

    return $labels[strtolower($method)] ?? ucfirst(str_replace('_', ' ', $method));
}

function paymentBadgeClass(string $method): string
{
    $classes = [
        'cash' => 'badge-cash',
        'card' => 'badge-card',
        'credit_card' => 'badge-card',
        'debit_card' => 'badge-card',
        'gcash' => 'badge-gcash',
        'qrph' => 'badge-gcash',
        'maya' => 'badge-maya',
        'bank_payment' => 'badge-inactive',
    ];

    return $classes[strtolower($method)] ?? 'badge-inactive';
}

function reportPeriod(array $get): array
{
    $today = databaseReportDate();
    $yesterday = date('Y-m-d', strtotime($today . ' -1 day'));
    $period = reportRequestString($get, 'period', 'today');

    if (!in_array($period, ['today', 'yesterday', 'date', 'custom'], true)) {
        $period = 'today';
    }

    $specificDate = reportRequestString($get, 'date', $today);
    if (!isValidReportDate($specificDate)) {
        $specificDate = $today;
    }

    $dateFrom = reportRequestString($get, 'date_from', $today);
    $dateTo = reportRequestString($get, 'date_to', $today);
    if (!isValidReportDate($dateFrom)) {
        $dateFrom = $today;
    }
    if (!isValidReportDate($dateTo)) {
        $dateTo = $today;
    }
    if ($dateFrom > $dateTo) {
        $swap = $dateFrom;
        $dateFrom = $dateTo;
        $dateTo = $swap;
    }

    if ($period === 'today') {
        $start = $end = $today;
    } elseif ($period === 'yesterday') {
        $start = $end = $yesterday;
    } elseif ($period === 'date') {
        $start = $end = $specificDate;
    } else {
        $start = $dateFrom;
        $end = $dateTo;
    }

    return [
        'period' => $period,
        'specific_date' => $specificDate,
        'date_from' => $dateFrom,
        'date_to' => $dateTo,
        'start' => $start,
        'end' => $end,
        'label' => reportRangeLabel($start, $end),
        'days' => (int) round((strtotime($end) - strtotime($start)) / 86400) + 1,
    ];
}

$range = reportPeriod($_GET);
$previousRange = previousReportRange($range['start'], $range['end']);
$comparisonLabel = $range['days'] === 1 ? 'vs previous day' : 'vs previous period';

$search = reportRequestString($_GET, 'q');
$paymentFilter = reportRequestString($_GET, 'payment');
if (!in_array($paymentFilter, ['cash', 'card', 'gcash', 'qrph', 'maya', 'bank_payment'], true)) {
    $paymentFilter = '';
}

$cashierFilter = (int) reportRequestString($_GET, 'cashier');
if ($cashierFilter <= 0) {
    $cashierFilter = 0;
}

$topLimit = (int) reportRequestString($_GET, 'top', '5');
if (!in_array($topLimit, [5, 10], true)) {
    $topLimit = 5;
}

$page = max(1, (int) reportRequestString($_GET, 'page', '1'));
$perPage = 20;

$reportFilters = [
    'search' => $search,
    'payment' => $paymentFilter,
    'cashier' => $cashierFilter,
];

$summary = [
    'transactions' => 0,
    'net_sales' => 0.0,
    'discounts' => 0.0,
    'gross_sales' => 0.0,
    'items_sold' => 0,
    'average' => 0.0,
];
$previousSummary = $summary;
$hourlySales = [];
$paymentBreakdown = [];
$topProducts = [];
$transactions = [];
$transactionItems = [];
$totalFilteredTransactions = 0;
$reportError = '';

try {
    $summary = fetchSalesSummary($pdo, $range, $reportFilters);
    $previousSummary = fetchSalesSummary($pdo, $previousRange);
    $hourlySales = fetchHourlySales($pdo, $range, $reportFilters);
    $paymentBreakdown = fetchPaymentBreakdown($pdo, $range, $reportFilters);
    $topProducts = fetchTopProducts($pdo, $range, $topLimit, $reportFilters);
    $totalFilteredTransactions = countReportTransactions($pdo, $range, $reportFilters);
    $totalPages = max(1, (int) ceil($totalFilteredTransactions / $perPage));
    if ($page > $totalPages) {
        $page = $totalPages;
    }
    $transactions = fetchTransactionRows($pdo, $range, $reportFilters, $page, $perPage);
    $transactionItems = loadTransactionItems($pdo, array_column($transactions, 'order_id'));
} catch (Throwable $e) {
    error_log('Daily sales report error: ' . $e->getMessage());
    $reportError = 'Unable to load sales report data. Please try again.';
    $totalPages = 1;
}

$cashiers = [];
$actualPaymentMethods = [];
try {
    $cashiers = $pdo->query("SELECT user_id, full_name FROM users WHERE status = 'active' ORDER BY full_name ASC")->fetchAll();
    $actualPaymentMethods = $pdo->query("SELECT DISTINCT payment_method FROM transactions ORDER BY payment_method ASC")->fetchAll(PDO::FETCH_COLUMN);
} catch (Throwable $e) {
    error_log('Daily sales report options error: ' . $e->getMessage());
}

function fetchExportItemRows(PDO $pdo, array $range, array $options): array
{
    $filter = buildSalesWhere($range, $options);

    $stmt = $pdo->prepare("
        SELECT t.transaction_id, t.receipt_number, t.created_at AS paid_at,
               t.amount, t.subtotal_amount, t.discount_type, t.discount_amount,
               t.vat_amount, t.payment_method, t.payment_status, t.reference_number,
               t.cash_received, t.change_due,
               o.order_id, o.order_number, o.status AS order_status, o.customer_name,
               COALESCE(NULLIF(o.customer_phone, ''), NULLIF(cust.phone, '')) AS customer_phone,
               u.full_name AS cashier_name,
               oi.product_name, oi.quantity, oi.price,
               COALESCE(c.name, 'Uncategorized') AS category_name
        FROM transactions t
        INNER JOIN orders o ON o.order_id = t.order_id
        LEFT JOIN users u ON u.user_id = o.user_id
        LEFT JOIN customers cust ON cust.customer_id = o.customer_id
        LEFT JOIN order_items oi ON oi.order_id = t.order_id
        LEFT JOIN products p ON p.product_id = oi.product_id
        LEFT JOIN categories c ON c.category_id = p.category_id
        WHERE {$filter['sql']}
        ORDER BY t.created_at DESC, t.transaction_id DESC, oi.order_item_id ASC
    ");
    $stmt->execute($filter['params']);

    return $stmt->fetchAll();
}

function fetchExportStatusCounts(PDO $pdo, array $range): array
{
    $start = $range['start'] . ' 00:00:00';
    $end = $range['end'] . ' 23:59:59';

    $stmt = $pdo->prepare("
        SELECT
            COALESCE(SUM(CASE WHEN t.payment_status = 'paid' THEN 1 ELSE 0 END), 0) AS paid_tx,
            COALESCE(SUM(CASE WHEN t.payment_status = 'pending' THEN 1 ELSE 0 END), 0) AS pending_tx,
            COALESCE(SUM(CASE WHEN t.payment_status = 'failed' THEN 1 ELSE 0 END), 0) AS failed_tx
        FROM transactions t
        INNER JOIN orders o ON o.order_id = t.order_id
        WHERE o.status <> 'cancelled' AND t.created_at >= ? AND t.created_at <= ?
    ");
    $stmt->execute([$start, $end]);
    $row = $stmt->fetch() ?: [];

    $cancelledStmt = $pdo->prepare("
        SELECT COUNT(*) FROM orders WHERE status = 'cancelled' AND created_at >= ? AND created_at <= ?
    ");
    $cancelledStmt->execute([$start, $end]);

    return [
        'paid' => (int) ($row['paid_tx'] ?? 0),
        'pending' => (int) ($row['pending_tx'] ?? 0),
        'failed' => (int) ($row['failed_tx'] ?? 0),
        'cancelled_orders' => (int) $cancelledStmt->fetchColumn(),
    ];
}

function fetchExportAmountExtremes(PDO $pdo, array $range, array $options): array
{
    $filter = buildSalesWhere($range, $options);

    $stmt = $pdo->prepare("
        SELECT COALESCE(MAX(t.amount), 0) AS highest, COALESCE(MIN(t.amount), 0) AS lowest
        FROM transactions t
        INNER JOIN orders o ON o.order_id = t.order_id
        LEFT JOIN users u ON u.user_id = o.user_id
        WHERE {$filter['sql']}
    ");
    $stmt->execute($filter['params']);
    $row = $stmt->fetch() ?: [];

    return [
        'highest' => (float) ($row['highest'] ?? 0),
        'lowest' => (float) ($row['lowest'] ?? 0),
    ];
}

function fetchExportProductPerformance(PDO $pdo, array $range, array $options): array
{
    $filter = buildSalesWhere($range, $options);

    $stmt = $pdo->prepare("
        SELECT COALESCE(oi.product_name, 'Unknown product') AS product_name,
               COALESCE(c.name, 'Uncategorized') AS category,
               SUM(oi.quantity) AS quantity,
               SUM(oi.quantity * oi.price) AS revenue
        FROM order_items oi
        INNER JOIN (
            SELECT DISTINCT t.order_id
            FROM transactions t
            INNER JOIN orders o ON o.order_id = t.order_id
            LEFT JOIN users u ON u.user_id = o.user_id
            WHERE {$filter['sql']}
        ) filtered ON filtered.order_id = oi.order_id
        LEFT JOIN products p ON p.product_id = oi.product_id
        LEFT JOIN categories c ON c.category_id = p.category_id
        GROUP BY oi.product_id, oi.product_name, category
        ORDER BY quantity DESC, revenue DESC, product_name ASC
    ");
    $stmt->execute($filter['params']);

    return $stmt->fetchAll();
}

function fetchExportCategoryPerformance(PDO $pdo, array $range, array $options): array
{
    $filter = buildSalesWhere($range, $options);

    $stmt = $pdo->prepare("
        SELECT COALESCE(c.name, 'Uncategorized') AS category,
               SUM(oi.quantity) AS quantity,
               SUM(oi.quantity * oi.price) AS revenue
        FROM order_items oi
        INNER JOIN (
            SELECT DISTINCT t.order_id
            FROM transactions t
            INNER JOIN orders o ON o.order_id = t.order_id
            LEFT JOIN users u ON u.user_id = o.user_id
            WHERE {$filter['sql']}
        ) filtered ON filtered.order_id = oi.order_id
        LEFT JOIN products p ON p.product_id = oi.product_id
        LEFT JOIN categories c ON c.category_id = p.category_id
        GROUP BY category
        ORDER BY revenue DESC, quantity DESC, category ASC
    ");
    $stmt->execute($filter['params']);

    return $stmt->fetchAll();
}

if (reportRequestString($_GET, 'export') === 'csv') {
    $exportRows = [];
    $exportSummary = $summary;
    $exportPayments = $paymentBreakdown;
    $exportStatus = ['paid' => 0, 'pending' => 0, 'failed' => 0, 'cancelled_orders' => 0];
    $exportExtremes = ['highest' => 0.0, 'lowest' => 0.0];
    $exportProducts = [];
    $exportCategories = [];

    try {
        $exportRows = fetchExportItemRows($pdo, $range, $reportFilters);
        $exportStatus = fetchExportStatusCounts($pdo, $range);
        $exportExtremes = fetchExportAmountExtremes($pdo, $range, $reportFilters);
        $exportProducts = fetchExportProductPerformance($pdo, $range, $reportFilters);
        $exportCategories = fetchExportCategoryPerformance($pdo, $range, $reportFilters);
    } catch (Throwable $e) {
        error_log('Daily sales CSV export error: ' . $e->getMessage());
    }

    $onlineTotal = (float) $exportPayments['ewallet']['total']
        + (float) $exportPayments['card']['total']
        + (float) $exportPayments['other']['total'];
    $cashTotal = (float) $exportPayments['cash']['total'];

    $filename = 'brew-and-bean-sales-report-' . $range['start'] . '-to-' . $range['end'] . '.csv';

    while (ob_get_level() > 0) {
        ob_end_clean();
    }

    header('Content-Type: text/csv; charset=UTF-8');
    header('Content-Disposition: attachment; filename="' . $filename . '"');
    header('Cache-Control: no-store, no-cache, must-revalidate');

    $output = fopen('php://output', 'w');
    fwrite($output, "\xEF\xBB\xBF");

    fputcsv($output, ['Brew & Bean — Daily Sales Report']);
    fputcsv($output, ['Reporting Period', $range['label']]);
    fputcsv($output, ['Date From', $range['start']]);
    fputcsv($output, ['Date To', $range['end']]);
    fputcsv($output, ['Generated At', databaseReportNow()]);
    fputcsv($output, []);

    fputcsv($output, ['SALES SUMMARY']);
    fputcsv($output, ['Metric', 'Value']);
    fputcsv($output, ['Total Transactions', $exportSummary['transactions']]);
    fputcsv($output, ['Total Gross Sales', number_format((float) $exportSummary['gross_sales'], 2, '.', '')]);
    fputcsv($output, ['Total Discounts', number_format((float) $exportSummary['discounts'], 2, '.', '')]);
    fputcsv($output, ['Total Net Sales', number_format((float) $exportSummary['net_sales'], 2, '.', '')]);
    fputcsv($output, ['Total Cash Sales', number_format($cashTotal, 2, '.', '')]);
    fputcsv($output, ['Total Online Payments', number_format($onlineTotal, 2, '.', '')]);
    fputcsv($output, ['Average Transaction Value', number_format((float) $exportSummary['average'], 2, '.', '')]);
    fputcsv($output, ['Highest Transaction Amount', number_format($exportExtremes['highest'], 2, '.', '')]);
    fputcsv($output, ['Lowest Transaction Amount', number_format($exportExtremes['lowest'], 2, '.', '')]);
    fputcsv($output, ['Paid Transactions', $exportStatus['paid']]);
    fputcsv($output, ['Pending Transactions', $exportStatus['pending']]);
    fputcsv($output, ['Failed Transactions', $exportStatus['failed']]);
    fputcsv($output, ['Cancelled Orders', $exportStatus['cancelled_orders']]);
    fputcsv($output, []);

    fputcsv($output, ['DETAILED TRANSACTIONS (itemized)']);
    fputcsv($output, [
        'Receipt Number', 'Order ID', 'Transaction Date', 'Transaction Time', 'Order Type', 'Order Status',
        'Customer Name', 'Customer Contact Number', 'Cashier Name',
        'Product Name', 'Product Category', 'Quantity', 'Unit Price', 'Item Total',
        'Subtotal', 'Discount Name', 'Discount Type', 'Discount Percentage or Value', 'Discount Amount',
        'Tax Amount', 'Final Amount',
        'Payment Method', 'Payment Reference Number', 'Payment Status', 'Amount Paid', 'Change Given',
    ]);

    foreach ($exportRows as $row) {
        $paidAt = strtotime((string) $row['paid_at']);
        $subtotal = (float) $row['subtotal_amount'];
        if ($subtotal <= 0) {
            $subtotal = (float) $row['amount'] + (float) $row['discount_amount'];
        }
        $discountAmount = (float) $row['discount_amount'];
        $discountType = trim((string) $row['discount_type']);
        $discountValue = '';
        if ($discountAmount > 0) {
            if ($discountType !== '' && stripos($discountType, 'percent') !== false && $subtotal > 0) {
                $discountValue = number_format(($discountAmount / $subtotal) * 100, 2, '.', '') . '%';
            } else {
                $discountValue = number_format($discountAmount, 2, '.', '');
            }
        }

        $isCash = strtolower((string) $row['payment_method']) === 'cash';
        $amountPaid = $isCash && $row['cash_received'] !== null
            ? (float) $row['cash_received']
            : (float) $row['amount'];
        $changeGiven = $row['change_due'] !== null ? (float) $row['change_due'] : 0.0;
        $orderType = $row['order_number'] ? 'Online (QR)' : 'POS';

        fputcsv($output, [
            $row['receipt_number'] ?: 'TRX-' . str_pad((string) $row['transaction_id'], 6, '0', STR_PAD_LEFT),
            (int) $row['order_id'],
            $paidAt ? date('Y-m-d', $paidAt) : '',
            $paidAt ? date('H:i:s', $paidAt) : '',
            $orderType,
            ucfirst((string) $row['order_status']),
            $row['customer_name'] ?: 'Walk-in Customer',
            $row['customer_phone'] ?: '',
            $row['cashier_name'] ?: '',
            $row['product_name'] ?: '',
            $row['category_name'] ?: 'Uncategorized',
            (int) $row['quantity'],
            number_format((float) $row['price'], 2, '.', ''),
            number_format((int) $row['quantity'] * (float) $row['price'], 2, '.', ''),
            number_format($subtotal, 2, '.', ''),
            '',
            $discountType,
            $discountValue,
            number_format($discountAmount, 2, '.', ''),
            number_format((float) $row['vat_amount'], 2, '.', ''),
            number_format((float) $row['amount'], 2, '.', ''),
            paymentLabel((string) $row['payment_method']),
            $row['reference_number'] ?: '',
            'Paid',
            number_format($amountPaid, 2, '.', ''),
            number_format($changeGiven, 2, '.', ''),
        ]);
    }

    fputcsv($output, []);
    fputcsv($output, ['PRODUCT PERFORMANCE (best-selling first)']);
    fputcsv($output, ['Product Name', 'Category', 'Quantity Sold', 'Total Revenue']);
    foreach ($exportProducts as $product) {
        fputcsv($output, [
            $product['product_name'],
            $product['category'],
            (int) $product['quantity'],
            number_format((float) $product['revenue'], 2, '.', ''),
        ]);
    }

    $leastSelling = array_slice($exportProducts, 5);
    if (!empty($leastSelling)) {
        fputcsv($output, []);
        fputcsv($output, ['LEAST-SELLING PRODUCTS']);
        fputcsv($output, ['Product Name', 'Category', 'Quantity Sold', 'Total Revenue']);
        foreach ($leastSelling as $product) {
            fputcsv($output, [
                $product['product_name'],
                $product['category'],
                (int) $product['quantity'],
                number_format((float) $product['revenue'], 2, '.', ''),
            ]);
        }
    }

    fputcsv($output, []);
    fputcsv($output, ['SALES PER CATEGORY']);
    fputcsv($output, ['Category', 'Quantity Sold', 'Total Revenue']);
    foreach ($exportCategories as $category) {
        fputcsv($output, [
            $category['category'],
            (int) $category['quantity'],
            number_format((float) $category['revenue'], 2, '.', ''),
        ]);
    }

    fputcsv($output, []);
    fputcsv($output, ['PAYMENT BREAKDOWN']);
    fputcsv($output, ['Payment Group', 'Transactions', 'Total Amount']);
    foreach ($exportPayments as $bucketKey => $bucket) {
        fputcsv($output, [
            $bucket['label'],
            (int) $bucket['transactions'],
            number_format((float) $bucket['total'], 2, '.', ''),
        ]);
    }

    fclose($output);
    exit;
}

$trends = [
    'sales' => reportTrend($summary['net_sales'], $previousSummary['net_sales']),
    'transactions' => reportTrend($summary['transactions'], $previousSummary['transactions']),
    'items' => reportTrend($summary['items_sold'], $previousSummary['items_sold']),
    'average' => reportTrend($summary['average'], $previousSummary['average']),
    'discounts' => reportTrend($summary['discounts'], $previousSummary['discounts']),
    'net' => reportTrend($summary['net_sales'], $previousSummary['net_sales']),
];

$peakSalesHour = null;
$peakTransactionHour = null;
$maxHourlyTotal = 0.0;
foreach ($hourlySales as $hour => $data) {
    if ($data['total'] > $maxHourlyTotal) {
        $maxHourlyTotal = $data['total'];
    }
    if ($peakSalesHour === null || $data['total'] > $hourlySales[$peakSalesHour]['total']) {
        $peakSalesHour = $hour;
    }
    if ($peakTransactionHour === null || $data['transactions'] > $hourlySales[$peakTransactionHour]['transactions']) {
        $peakTransactionHour = $hour;
    }
}

require_once __DIR__ . '/../../includes/dashboard_header.php';
?>
<style>
.reports-stats-grid { grid-template-columns: repeat(3, minmax(0, 1fr)); }
.report-comparison { display: flex; align-items: center; justify-content: space-between; flex-wrap: wrap; gap: 8px; margin: -12px 0 24px; padding: 12px 16px; border: 1px solid var(--border-light); border-radius: var(--radius-md); background: var(--coffee-foam); color: var(--text-body); font-size: 13px; }
.report-comparison strong { color: var(--coffee-dark); }
.report-trend-text { margin-left: 6px; font-size: 11px; font-weight: 700; }
.report-filters { display: flex; align-items: flex-end; flex-wrap: wrap; gap: 12px; }
.report-field { display: flex; flex-direction: column; gap: 6px; min-width: 160px; flex: 1; }
.report-field label { font-size: 11px; font-weight: 700; color: var(--text-muted); text-transform: uppercase; letter-spacing: 0.4px; }
.report-field input, .report-field select { width: 100%; padding: 10px 12px; border: 1px solid var(--border-med); border-radius: var(--radius-sm); background: #FFFFFF; color: var(--text-dark); font-family: inherit; font-size: 13px; }
.report-field input:focus, .report-field select:focus { outline: none; border-color: var(--coffee-gold); box-shadow: 0 0 0 3px rgba(198,142,78,0.14); }
.report-filter-actions { display: flex; gap: 8px; align-items: center; }
.report-filter-actions .btn-outline, .report-filter-actions .btn-primary { width: auto; min-width: 96px; }
.report-analytics-grid { display: grid; grid-template-columns: minmax(0, 2fr) minmax(0, 1fr); gap: 20px; margin-bottom: 28px; }
.report-analytics-grid .card:last-child { grid-column: 1 / -1; }
.hourly-chart { display: flex; align-items: flex-end; gap: 5px; height: 220px; padding: 12px 4px 0; overflow-x: auto; border-bottom: 1px solid var(--border-light); }
.chart-bar-wrap { min-width: 34px; height: 100%; display: flex; flex-direction: column; justify-content: flex-end; align-items: center; gap: 4px; }
.chart-bar { width: 22px; min-height: 4px; border-radius: 6px 6px 2px 2px; background: linear-gradient(180deg, var(--coffee-gold), var(--coffee-caramel)); transition: opacity 0.2s; }
.chart-bar-wrap:hover .chart-bar { opacity: 0.75; }
.chart-bar.peak { background: linear-gradient(180deg, var(--accent-sage), #66BB6A); }
.chart-count { font-size: 10px; color: var(--text-muted); font-weight: 600; }
.chart-hour { font-size: 10px; color: var(--text-muted); font-weight: 500; }
.chart-legend { display: flex; flex-wrap: wrap; gap: 14px; margin-top: 12px; font-size: 12px; color: var(--text-muted); }
.chart-legend-dot { display: inline-block; width: 10px; height: 10px; border-radius: 3px; margin-right: 5px; background: var(--coffee-gold); }
.chart-legend-dot.peak { background: #66BB6A; }
.payment-list { display: flex; flex-direction: column; gap: 16px; }
.payment-row { display: grid; grid-template-columns: 1fr auto; gap: 6px 12px; }
.payment-name { font-size: 13px; font-weight: 700; color: var(--coffee-dark); }
.payment-amount { font-size: 13px; font-weight: 700; color: var(--coffee-dark); }
.payment-meta { grid-column: 1 / -1; display: flex; justify-content: space-between; gap: 8px; font-size: 11px; color: var(--text-muted); }
.payment-track { grid-column: 1 / -1; height: 7px; border-radius: 999px; background: #F0EBE5; overflow: hidden; }
.payment-fill { height: 100%; border-radius: 999px; background: linear-gradient(90deg, var(--coffee-medium), var(--coffee-gold)); }
.report-table-wrap { width: 100%; overflow-x: auto; }
.report-table { min-width: 1160px; }
.report-table td { vertical-align: top; font-size: 12px; }
.transaction-receipt { font-weight: 700; color: var(--coffee-medium); font-family: 'Courier New', monospace; }
.transaction-sub { color: var(--text-muted); font-size: 11px; }
.transaction-items { max-width: 260px; color: var(--text-body); line-height: 1.5; }
.transaction-amount { font-weight: 700; color: var(--coffee-dark); white-space: nowrap; }
.transaction-discount { color: #C62828; white-space: nowrap; }
.row-details-btn { padding: 6px 10px; border: 1px solid var(--border-med); border-radius: 7px; background: #FFFFFF; color: var(--coffee-medium); font-size: 11px; font-weight: 700; cursor: pointer; white-space: nowrap; }
.row-details-btn:hover { border-color: var(--coffee-medium); background: rgba(78,52,46,0.06); }
.pagination { display: flex; align-items: center; justify-content: flex-end; flex-wrap: wrap; gap: 6px; margin-top: 16px; }
.pagination a, .pagination span { min-width: 32px; padding: 7px 10px; border: 1px solid var(--border-med); border-radius: 7px; background: #FFFFFF; color: var(--coffee-medium); font-size: 12px; font-weight: 700; text-align: center; text-decoration: none; }
.pagination .active { background: var(--coffee-medium); border-color: var(--coffee-medium); color: #FFFFFF; }
.pagination .disabled { opacity: 0.45; pointer-events: none; }
.transaction-modal-overlay { position: fixed; inset: 0; background: rgba(28,16,10,0.55); display: none; align-items: center; justify-content: center; padding: 20px; z-index: 2000; }
.transaction-modal-overlay.open { display: flex; }
.transaction-modal { width: min(620px, 100%); max-height: 90vh; overflow-y: auto; background: #FFFFFF; border-radius: var(--radius-lg); box-shadow: var(--shadow-lg); }
.transaction-modal-header { display: flex; align-items: center; justify-content: space-between; padding: 18px 22px; border-bottom: 1px solid var(--border-light); }
.transaction-modal-header h2 { font-family: 'Outfit', sans-serif; font-size: 18px; color: var(--coffee-dark); }
.transaction-modal-close { border: none; background: transparent; font-size: 24px; color: var(--text-muted); cursor: pointer; line-height: 1; }
.transaction-modal-body { padding: 20px 22px; }
.detail-meta-grid { display: grid; grid-template-columns: repeat(2, minmax(0, 1fr)); gap: 12px; margin-bottom: 18px; }
.detail-meta { display: flex; flex-direction: column; gap: 3px; }
.detail-meta span:first-child { font-size: 11px; color: var(--text-muted); text-transform: uppercase; letter-spacing: 0.4px; font-weight: 700; }
.detail-meta span:last-child { font-size: 13px; color: var(--coffee-dark); font-weight: 600; }
.detail-items { border-top: 1px solid var(--border-light); }
.detail-item { display: grid; grid-template-columns: 1fr auto; gap: 4px 12px; padding: 12px 0; border-bottom: 1px solid var(--border-light); }
.detail-item-name { font-weight: 700; color: var(--coffee-dark); font-size: 13px; }
.detail-item-total { font-weight: 700; color: var(--coffee-dark); font-size: 13px; }
.detail-item-meta, .detail-addon { grid-column: 1 / -1; font-size: 11px; color: var(--text-muted); }
.detail-addon { color: var(--coffee-medium); }
.detail-totals { margin-top: 16px; margin-left: auto; width: min(280px, 100%); }
.detail-total-row { display: flex; justify-content: space-between; gap: 12px; padding: 5px 0; font-size: 13px; color: var(--text-body); }
.detail-total-row.final { border-top: 2px solid var(--border-light); margin-top: 6px; padding-top: 10px; font-weight: 800; color: var(--coffee-dark); font-size: 15px; }
@media (max-width: 1024px) {
    .reports-stats-grid { grid-template-columns: repeat(2, minmax(0, 1fr)); }
    .report-analytics-grid { grid-template-columns: 1fr; }
    .report-analytics-grid .card:last-child { grid-column: auto; }
}
@media (max-width: 640px) {
    .reports-stats-grid { grid-template-columns: 1fr; }
    .report-field { flex: 1 1 100%; }
    .report-filter-actions { width: 100%; }
    .report-filter-actions .btn-outline, .report-filter-actions .btn-primary { flex: 1; }
    .detail-meta-grid { grid-template-columns: 1fr; }
    .report-comparison { align-items: flex-start; }
}
@media print {
    @page { size: A4 landscape; margin: 10mm; }
    body.dashboard-page { background: #FFFFFF !important; }
    .navbar, .sidebar, .page-header-actions, .report-filters, .pagination, .transaction-modal-overlay, .flash-message { display: none !important; }
    .dashboard-layout, .dashboard-body, .dashboard-content { display: block !important; width: 100% !important; margin: 0 !important; padding: 0 !important; background: #FFFFFF !important; }
    .card, .stat-card, .report-comparison { box-shadow: none !important; border: 1px solid #DDD !important; break-inside: avoid; }
    .report-analytics-grid { display: block !important; }
    .report-analytics-grid .card { margin-bottom: 12px; }
    .report-table { min-width: 0; }
    .chart-bar, .payment-fill { -webkit-print-color-adjust: exact; print-color-adjust: exact; }
    .print-only { display: block !important; }
}
.print-only { display: none; margin-bottom: 16px; }
.print-only h2 { font-family: 'Outfit', sans-serif; font-size: 20px; color: var(--coffee-dark); }
.print-only p { font-size: 12px; color: var(--text-muted); }
</style>

<div class="print-only">
    <h2><?= APP_NAME ?> — Daily Sales Report</h2>
    <p>Period: <?= htmlspecialchars($range['label']) ?> · Generated <?= date('M j, Y g:i A', strtotime(databaseReportNow())) ?></p>
</div>

<div class="page-header">
    <div class="page-header-left">
        <h1>Daily Sales Report</h1>
        <p>Sales performance and transaction history for <?= htmlspecialchars($range['label']) ?></p>
        <div class="page-header-accent"></div>
    </div>
    <div class="page-header-actions">
        <button type="button" class="btn-outline" id="printReportBtn" style="width:auto;">Print Report</button>
        <a class="btn-primary" href="<?= htmlspecialchars(reportUrl(['export' => 'csv', 'page' => null])) ?>" style="width:auto;">Export CSV</a>
    </div>
</div>

<?php if ($reportError !== ''): ?>
    <div class="flash-message error">
        <span class="msg-icon">
            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><circle cx="12" cy="12" r="10"/><line x1="12" y1="8" x2="12" y2="12"/><line x1="12" y1="16" x2="12.01" y2="16"/></svg>
        </span>
        <?= htmlspecialchars($reportError) ?>
    </div>
<?php endif; ?>

<div class="report-comparison">
    <span>
        Previous period (<?= htmlspecialchars($previousRange['label']) ?>):
        <strong><?= reportMoney($previousSummary['net_sales']) ?></strong> net sales ·
        <strong><?= $previousSummary['transactions'] ?></strong> transactions
    </span>
    <span>
        Net sales <?= htmlspecialchars($comparisonLabel) ?>
        <span class="report-trend-text stat-trend <?= $trends['sales']['class'] ?>"><?= htmlspecialchars($trends['sales']['text']) ?></span>
    </span>
</div>

<div class="card card-full">
    <div class="card-header">
        <div class="card-header-left">
            <span class="card-header-icon">
                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M4 6h16M7 12h10M10 18h4"/></svg>
            </span>
            <h2>Report Filters</h2>
        </div>
    </div>
    <div class="card-body">
        <form method="get" class="report-filters" action="<?= BASE_URL ?>/modules/reports/daily_sales.php" role="search">
            <div class="report-field">
                <label for="period">Date Filter</label>
                <select id="period" name="period" onchange="toggleReportDateFields()">
                    <option value="today" <?= $range['period'] === 'today' ? 'selected' : '' ?>>Today</option>
                    <option value="yesterday" <?= $range['period'] === 'yesterday' ? 'selected' : '' ?>>Yesterday</option>
                    <option value="date" <?= $range['period'] === 'date' ? 'selected' : '' ?>>Specific Date</option>
                    <option value="custom" <?= $range['period'] === 'custom' ? 'selected' : '' ?>>Custom Date Range</option>
                </select>
            </div>
            <div class="report-field" data-date-field="date">
                <label for="reportDate">Specific Date</label>
                <input type="date" id="reportDate" name="date" value="<?= htmlspecialchars($range['specific_date']) ?>">
            </div>
            <div class="report-field" data-date-field="date_from">
                <label for="dateFrom">From</label>
                <input type="date" id="dateFrom" name="date_from" value="<?= htmlspecialchars($range['date_from']) ?>">
            </div>
            <div class="report-field" data-date-field="date_to">
                <label for="dateTo">To</label>
                <input type="date" id="dateTo" name="date_to" value="<?= htmlspecialchars($range['date_to']) ?>">
            </div>
            <div class="report-field">
                <label for="payment">Payment Method</label>
                <select id="payment" name="payment">
                    <option value="">All Methods</option>
                    <?php foreach (['cash' => 'Cash', 'card' => 'Card', 'gcash' => 'GCash (legacy)', 'qrph' => 'QRPh', 'maya' => 'Maya', 'bank_payment' => 'Bank Payment (temporary/manual)'] as $value => $label): ?>
                        <option value="<?= htmlspecialchars($value) ?>" <?= $paymentFilter === $value ? 'selected' : '' ?>><?= htmlspecialchars($label) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="report-field">
                <label for="cashier">Cashier</label>
                <select id="cashier" name="cashier">
                    <option value="">All Cashiers</option>
                    <?php foreach ($cashiers as $cashier): ?>
                        <option value="<?= (int) $cashier['user_id'] ?>" <?= $cashierFilter === (int) $cashier['user_id'] ? 'selected' : '' ?>>
                            <?= htmlspecialchars($cashier['full_name'] ?: 'Unknown') ?>
                        </option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="report-field">
                <label for="reportSearch">Search Transactions</label>
                <input type="search" id="reportSearch" name="q" value="<?= htmlspecialchars($search) ?>" placeholder="Receipt, item, customer, cashier...">
            </div>
            <div class="report-filter-actions">
                <button type="submit" class="btn-primary">Apply</button>
                <a class="btn-outline" href="<?= BASE_URL ?>/modules/reports/daily_sales.php">Reset</a>
            </div>
        </form>
    </div>
</div>

<div class="stats-grid reports-stats-grid">
    <div class="stat-card stat-sales">
        <div class="stat-icon">
            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><line x1="12" y1="1" x2="12" y2="23"/><path d="M17 5H9.5a3.5 3.5 0 0 0 0 7h5a3.5 3.5 0 0 1 0 7H6"/></svg>
        </div>
        <div class="stat-info">
            <span class="stat-label">Total Sales</span>
            <span class="stat-value"><?= reportMoney($summary['gross_sales']) ?></span>
            <span class="stat-trend <?= $trends['sales']['class'] ?>"><?= htmlspecialchars($trends['sales']['text']) ?> <?= htmlspecialchars($comparisonLabel) ?></span>
        </div>
    </div>
    <div class="stat-card stat-orders">
        <div class="stat-icon">
            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M9 11l3 3L22 4"/><path d="M21 12v7a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h11"/></svg>
        </div>
        <div class="stat-info">
            <span class="stat-label">Total Transactions</span>
            <span class="stat-value"><?= $summary['transactions'] ?></span>
            <span class="stat-trend <?= $trends['transactions']['class'] ?>"><?= htmlspecialchars($trends['transactions']['text']) ?> <?= htmlspecialchars($comparisonLabel) ?></span>
        </div>
    </div>
    <div class="stat-card stat-pending">
        <div class="stat-icon">
            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M6 2L3 6v14a2 2 0 0 0 2 2h14a2 2 0 0 0 2-2V6l-3-4z"/><line x1="3" y1="6" x2="21" y2="6"/><path d="M16 10a4 4 0 0 1-8 0"/></svg>
        </div>
        <div class="stat-info">
            <span class="stat-label">Total Items Sold</span>
            <span class="stat-value"><?= $summary['items_sold'] ?></span>
            <span class="stat-trend <?= $trends['items']['class'] ?>"><?= htmlspecialchars($trends['items']['text']) ?> <?= htmlspecialchars($comparisonLabel) ?></span>
        </div>
    </div>
    <div class="stat-card stat-stock">
        <div class="stat-icon">
            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><circle cx="12" cy="12" r="10"/><polyline points="12 6 12 12 16 14"/></svg>
        </div>
        <div class="stat-info">
            <span class="stat-label">Average Transaction Value</span>
            <span class="stat-value"><?= reportMoney($summary['average']) ?></span>
            <span class="stat-trend <?= $trends['average']['class'] ?>"><?= htmlspecialchars($trends['average']['text']) ?> <?= htmlspecialchars($comparisonLabel) ?></span>
        </div>
    </div>
    <div class="stat-card stat-pending">
        <div class="stat-icon">
            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M12 2a10 10 0 0 0-10 10 10 10 0 0 0 10 10 10 10 0 0 0 10-10A10 10 0 0 0 12 2z"/><line x1="20" y1="12" x2="4" y2="12"/></svg>
        </div>
        <div class="stat-info">
            <span class="stat-label">Total Discounts</span>
            <span class="stat-value"><?= reportMoney($summary['discounts']) ?></span>
            <span class="stat-trend <?= $trends['discounts']['class'] ?>"><?= htmlspecialchars($trends['discounts']['text']) ?> <?= htmlspecialchars($comparisonLabel) ?></span>
        </div>
    </div>
    <div class="stat-card stat-sales">
        <div class="stat-icon">
            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><polyline points="20 6 9 17 4 12"/></svg>
        </div>
        <div class="stat-info">
            <span class="stat-label">Net Sales</span>
            <span class="stat-value"><?= reportMoney($summary['net_sales']) ?></span>
            <span class="stat-trend <?= $trends['net']['class'] ?>"><?= htmlspecialchars($trends['net']['text']) ?> <?= htmlspecialchars($comparisonLabel) ?></span>
        </div>
    </div>
</div>

<div class="report-analytics-grid">
    <div class="card">
        <div class="card-header">
            <div class="card-header-left">
                <span class="card-header-icon">
                    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M3 3v18h18"/><path d="M7 16l4-5 4 3 5-7"/></svg>
                </span>
                <h2>Hourly Sales Performance</h2>
            </div>
            <div class="card-header-right">
                <?php if ($peakSalesHour !== null): ?>
                    <span class="badge badge-instock">Peak: <?= sprintf('%02d:00', $peakSalesHour) ?></span>
                <?php else: ?>
                    <span class="badge badge-inactive">No sales</span>
                <?php endif; ?>
            </div>
        </div>
        <div class="card-body">
            <?php if (empty($hourlySales)): ?>
                <p class="empty-state">No transactions recorded for the selected period.</p>
            <?php else: ?>
                <div class="hourly-chart">
                    <?php for ($hour = 0; $hour < 24; $hour++): ?>
                        <?php
                        $data = $hourlySales[$hour] ?? ['transactions' => 0, 'total' => 0.0];
                        $height = $maxHourlyTotal > 0 ? max(3, round(($data['total'] / $maxHourlyTotal) * 100)) : 3;
                        $isPeak = $peakSalesHour !== null && $hour === (int) $peakSalesHour;
                        $label = sprintf('%02d:00–%02d:59', $hour, $hour);
                        ?>
                        <div class="chart-bar-wrap" title="<?= $label ?> · <?= $data['transactions'] ?> transaction(s) · <?= reportMoney($data['total']) ?>">
                            <div class="chart-bar<?= $isPeak ? ' peak' : '' ?>" style="height: <?= $height ?>%;"></div>
                            <span class="chart-count"><?= $data['transactions'] ?></span>
                            <span class="chart-hour"><?= $hour % 3 === 0 ? sprintf('%02d', $hour) : '' ?></span>
                        </div>
                    <?php endfor; ?>
                </div>
                <div class="chart-legend">
                    <span><span class="chart-legend-dot"></span>Sales by hour</span>
                    <span><span class="chart-legend-dot peak"></span>Peak sales hour</span>
                    <?php if ($peakTransactionHour !== null): ?>
                        <span>Busiest hour: <?= sprintf('%02d:00', $peakTransactionHour) ?> (<?= $hourlySales[$peakTransactionHour]['transactions'] ?> transactions)</span>
                    <?php endif; ?>
                </div>
            <?php endif; ?>
        </div>
    </div>

    <div class="card">
        <div class="card-header">
            <div class="card-header-left">
                <span class="card-header-icon">
                    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><rect x="2" y="5" width="20" height="14" rx="2"/><line x1="2" y1="10" x2="22" y2="10"/></svg>
                </span>
                <h2>Payment Method Breakdown</h2>
            </div>
        </div>
        <div class="card-body">
            <?php if ($summary['net_sales'] <= 0): ?>
                <p class="empty-state">No payments recorded for the selected period.</p>
            <?php else: ?>
                <div class="payment-list">
                    <?php foreach ($paymentBreakdown as $bucket): ?>
                        <?php
                        $percent = $summary['net_sales'] > 0 ? ($bucket['total'] / $summary['net_sales']) * 100 : 0;
                        $methods = $bucket['methods'];
                        $methodText = !empty($methods) ? implode(', ', array_map('paymentLabel', $methods)) : 'None';
                        ?>
                        <div class="payment-row">
                            <span class="payment-name"><?= htmlspecialchars($bucket['label']) ?></span>
                            <span class="payment-amount"><?= reportMoney($bucket['total']) ?></span>
                            <div class="payment-meta">
                                <span><?= number_format($percent, 1) ?>% · <?= $bucket['transactions'] ?> transaction<?= $bucket['transactions'] === 1 ? '' : 's' ?></span>
                                <span><?= htmlspecialchars($methodText) ?></span>
                            </div>
                            <div class="payment-track"><div class="payment-fill" style="width: <?= max(0, min(100, $percent)) ?>%;"></div></div>
                        </div>
                    <?php endforeach; ?>
                </div>
            <?php endif; ?>
        </div>
    </div>

    <div class="card">
        <div class="card-header">
            <div class="card-header-left">
                <span class="card-header-icon">
                    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M6 2L3 6v14a2 2 0 0 0 2 2h14a2 2 0 0 0 2-2V6l-3-4z"/><line x1="3" y1="6" x2="21" y2="6"/><path d="M16 10a4 4 0 0 1-8 0"/></svg>
                </span>
                <h2>Top-Selling Products</h2>
            </div>
            <div class="card-header-right">
                <a class="badge <?= $topLimit === 5 ? 'badge-instock' : 'badge-inactive' ?>" href="<?= htmlspecialchars(reportUrl(['top' => 5, 'page' => null])) ?>">Top 5</a>
                <a class="badge <?= $topLimit === 10 ? 'badge-instock' : 'badge-inactive' ?>" href="<?= htmlspecialchars(reportUrl(['top' => 10, 'page' => null])) ?>">Top 10</a>
            </div>
        </div>
        <div class="card-body">
            <?php if (empty($topProducts)): ?>
                <p class="empty-state">No products sold in the selected period.</p>
            <?php else: ?>
                <div class="report-table-wrap">
                    <table class="table report-table" style="min-width: 620px;">
                        <thead>
                            <tr>
                                <th style="width:70px;">Rank</th>
                                <th>Product</th>
                                <th style="width:140px;">Quantity</th>
                                <th style="width:180px;">Total Sales</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($topProducts as $index => $product): ?>
                                <tr>
                                    <td><span class="badge badge-instock">#<?= $index + 1 ?></span></td>
                                    <td><strong><?= htmlspecialchars($product['product_name']) ?></strong></td>
                                    <td><?= (int) $product['quantity'] ?></td>
                                    <td class="transaction-amount"><?= reportMoney($product['total']) ?></td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            <?php endif; ?>
        </div>
    </div>
</div>

<div class="card card-full">
    <div class="card-header">
        <div class="card-header-left">
            <span class="card-header-icon">
                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8z"/><polyline points="14 2 14 8 20 8"/><line x1="16" y1="13" x2="8" y2="13"/><line x1="16" y1="17" x2="8" y2="17"/></svg>
            </span>
            <h2>Transaction Summary</h2>
        </div>
        <div class="card-header-right">
            <span class="order-result-count">Showing <?= count($transactions) ?> of <?= $totalFilteredTransactions ?></span>
        </div>
    </div>
    <div class="card-body">
        <?php if (empty($transactions)): ?>
            <p class="empty-state">
                No transactions match the selected filters.
                <a href="<?= BASE_URL ?>/modules/reports/daily_sales.php" class="discount-clear-link">Clear filters</a>
            </p>
        <?php else: ?>
            <div class="report-table-wrap">
                <table class="table report-table">
                    <thead>
                        <tr>
                            <th>Receipt</th>
                            <th>Date &amp; Time</th>
                            <th>Cashier</th>
                            <th>Customer</th>
                            <th>Items Purchased</th>
                            <th>Subtotal</th>
                            <th>Discount</th>
                            <th>Final Amount</th>
                            <th>Payment</th>
                            <th>Status</th>
                            <th style="width:90px;">Details</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($transactions as $transaction): ?>
                            <?php
                            $receiptLabel = $transaction['receipt_number'] ?: 'TRX-' . str_pad((string) $transaction['transaction_id'], 6, '0', STR_PAD_LEFT);
                            $method = (string) $transaction['payment_method'];
                            $detailData = [
                                'receipt' => $receiptLabel,
                                'date' => date('M j, Y g:i A', strtotime($transaction['paid_at'])),
                                'cashier' => $transaction['cashier_name'] ?: 'Unknown',
                                'customer' => $transaction['customer_name'] ?: 'Walk-in Customer',
                                'order_id' => (int) $transaction['order_id'],
                                'payment' => paymentLabel($method),
                                'status' => 'Paid',
                                'subtotal' => reportMoney($transaction['subtotal']),
                                'discount' => reportMoney($transaction['discount_amount']),
                                'discount_value' => (float) $transaction['discount_amount'],
                                'discount_type' => $transaction['discount_type'] ?? null,
                                'amount' => reportMoney($transaction['amount']),
                                'cash_received' => $transaction['cash_received'] !== null ? reportMoney($transaction['cash_received']) : '—',
                                'change_due' => $transaction['change_due'] !== null ? reportMoney($transaction['change_due']) : '—',
                                'items' => $transactionItems[(int) $transaction['order_id']] ?? [],
                            ];
                            $detailJson = json_encode($detailData, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT);
                            ?>
                            <tr>
                                <td>
                                    <span class="transaction-receipt"><?= htmlspecialchars($receiptLabel) ?></span>
                                    <div class="transaction-sub">#<?= (int) $transaction['transaction_id'] ?> · Order #<?= (int) $transaction['order_id'] ?></div>
                                </td>
                                <td>
                                    <?= date('M j, Y', strtotime($transaction['paid_at'])) ?>
                                    <div class="transaction-sub"><?= date('g:i A', strtotime($transaction['paid_at'])) ?></div>
                                </td>
                                <td><?= htmlspecialchars($transaction['cashier_name'] ?: 'Unknown') ?></td>
                                <td>
                                    <?= htmlspecialchars($transaction['customer_name'] ?: 'Walk-in Customer') ?>
                                    <div class="transaction-sub"><?= (int) $transaction['items_quantity'] ?> item<?= (int) $transaction['items_quantity'] === 1 ? '' : 's' ?></div>
                                </td>
                                <td class="transaction-items"><?= htmlspecialchars(mb_strlen((string) $transaction['items_text']) > 110 ? mb_substr((string) $transaction['items_text'], 0, 110) . '…' : (string) $transaction['items_text']) ?></td>
                                <td class="transaction-amount"><?= reportMoney($transaction['subtotal']) ?></td>
                                <td class="transaction-discount"><?= $transaction['discount_amount'] > 0 ? '-' . reportMoney($transaction['discount_amount']) : reportMoney(0) ?></td>
                                <td class="transaction-amount"><?= reportMoney($transaction['amount']) ?></td>
                                <td><span class="badge <?= paymentBadgeClass($method) ?>"><?= htmlspecialchars(paymentLabel($method)) ?></span></td>
                                <td><span class="badge badge-instock">Paid</span></td>
                                <td>
                                    <button type="button" class="row-details-btn" data-transaction-details="<?= htmlspecialchars((string) $detailJson, ENT_QUOTES, 'UTF-8') ?>">View</button>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>

            <?php if ($totalPages > 1): ?>
                <nav class="pagination" aria-label="Transaction pages">
                    <?php if ($page > 1): ?>
                        <a href="<?= htmlspecialchars(reportUrl(['page' => $page - 1])) ?>">&laquo; Prev</a>
                    <?php else: ?>
                        <span class="disabled">&laquo; Prev</span>
                    <?php endif; ?>

                    <?php
                    $pageWindow = [];
                    for ($i = 1; $i <= $totalPages; $i++) {
                        if ($i === 1 || $i === $totalPages || abs($i - $page) <= 2) {
                            $pageWindow[] = $i;
                        }
                    }
                    $previousPage = 0;
                    foreach ($pageWindow as $pageNumber):
                        if ($previousPage && $pageNumber - $previousPage > 1): ?>
                            <span class="disabled">…</span>
                        <?php endif; ?>
                        <a class="<?= $pageNumber === $page ? 'active' : '' ?>" href="<?= htmlspecialchars(reportUrl(['page' => $pageNumber])) ?>"><?= $pageNumber ?></a>
                        <?php $previousPage = $pageNumber;
                    endforeach;
                    ?>

                    <?php if ($page < $totalPages): ?>
                        <a href="<?= htmlspecialchars(reportUrl(['page' => $page + 1])) ?>">Next &raquo;</a>
                    <?php else: ?>
                        <span class="disabled">Next &raquo;</span>
                    <?php endif; ?>
                </nav>
            <?php endif; ?>
        <?php endif; ?>
    </div>
</div>

<div class="transaction-modal-overlay" id="transactionModal">
    <div class="transaction-modal" role="dialog" aria-modal="true" aria-labelledby="transactionModalTitle">
        <div class="transaction-modal-header">
            <h2 id="transactionModalTitle">Transaction Details</h2>
            <button type="button" class="transaction-modal-close" data-close-transaction-modal aria-label="Close">&times;</button>
        </div>
        <div class="transaction-modal-body" id="transactionModalBody"></div>
    </div>
</div>

<script>
function toggleReportDateFields() {
    const period = document.getElementById('period');
    if (!period) return;

    const specificDate = document.querySelector('[data-date-field="date"]');
    const dateFrom = document.querySelector('[data-date-field="date_from"]');
    const dateTo = document.querySelector('[data-date-field="date_to"]');

    if (specificDate) specificDate.style.display = period.value === 'date' ? 'flex' : 'none';
    if (dateFrom) dateFrom.style.display = period.value === 'custom' ? 'flex' : 'none';
    if (dateTo) dateTo.style.display = period.value === 'custom' ? 'flex' : 'none';
}

function escapeReportHtml(value) {
    return String(value ?? '')
        .replace(/&/g, '&amp;')
        .replace(/</g, '&lt;')
        .replace(/>/g, '&gt;')
        .replace(/"/g, '&quot;')
        .replace(/'/g, '&#039;');
}

function renderTransactionDetailItems(items) {
    if (!Array.isArray(items) || items.length === 0) {
        return '<p class="empty-state">No item records found for this transaction.</p>';
    }

    return items.map(function (item) {
        const quantity = parseInt(item.quantity || 1, 10);
        const price = parseFloat(item.price || 0);
        const lineTotal = quantity * price;
        const customizations = [item.size, item.temperature, item.sugar_level, item.ice_level].filter(Boolean);
        let html = '<div class="detail-item">'
            + '<span class="detail-item-name">' + escapeReportHtml(item.product_name || 'Product') + ' ×' + quantity + '</span>'
            + '<span class="detail-item-total">₱' + lineTotal.toFixed(2) + '</span>';

        if (customizations.length > 0) {
            html += '<span class="detail-item-meta">' + escapeReportHtml(customizations.join(' · ')) + '</span>';
        }

        if (item.instructions) {
            html += '<span class="detail-item-meta">Note: ' + escapeReportHtml(item.instructions) + '</span>';
        }

        (item.addons || []).forEach(function (addon) {
            html += '<span class="detail-addon">+ ' + escapeReportHtml(addon.addon_name || 'Add-on') + ' (₱' + parseFloat(addon.price || 0).toFixed(2) + ')</span>';
        });

        return html + '</div>';
    }).join('');
}

function openTransactionDetails(button) {
    const modal = document.getElementById('transactionModal');
    const body = document.getElementById('transactionModalBody');
    if (!modal || !body) return;

    let data;
    try {
        data = JSON.parse(button.dataset.transactionDetails || '{}');
    } catch (error) {
        data = {};
    }

    const discountValue = Number(data.discount_value || 0);
    const discountType = discountValue > 0 && data.discount_type ? ' (' + escapeReportHtml(data.discount_type) + ')' : '';
    const discountAmount = discountValue > 0 ? '-' + escapeReportHtml(data.discount || '₱0.00') : escapeReportHtml(data.discount || '₱0.00');
    body.innerHTML = '<div class="detail-meta-grid">'
        + '<div class="detail-meta"><span>Receipt</span><span>' + escapeReportHtml(data.receipt || '—') + '</span></div>'
        + '<div class="detail-meta"><span>Date</span><span>' + escapeReportHtml(data.date || '—') + '</span></div>'
        + '<div class="detail-meta"><span>Cashier</span><span>' + escapeReportHtml(data.cashier || 'Unknown') + '</span></div>'
        + '<div class="detail-meta"><span>Customer</span><span>' + escapeReportHtml(data.customer || 'Walk-in Customer') + '</span></div>'
        + '<div class="detail-meta"><span>Order</span><span>#' + escapeReportHtml(data.order_id || '—') + '</span></div>'
        + '<div class="detail-meta"><span>Payment</span><span>' + escapeReportHtml(data.payment || '—') + ' · ' + escapeReportHtml(data.status || 'Paid') + '</span></div>'
        + '<div class="detail-meta"><span>Cash Received</span><span>' + escapeReportHtml(data.cash_received || '—') + '</span></div>'
        + '<div class="detail-meta"><span>Change</span><span>' + escapeReportHtml(data.change_due || '—') + '</span></div>'
        + '</div>'
        + '<div class="detail-items">' + renderTransactionDetailItems(data.items) + '</div>'
        + '<div class="detail-totals">'
        + '<div class="detail-total-row"><span>Subtotal</span><span>' + escapeReportHtml(data.subtotal || '₱0.00') + '</span></div>'
        + '<div class="detail-total-row"><span>Discount' + discountType + '</span><span>' + discountAmount + '</span></div>'
        + '<div class="detail-total-row final"><span>Final Amount</span><span>' + escapeReportHtml(data.amount || '₱0.00') + '</span></div>'
        + '</div>';

    modal.classList.add('open');
}

document.addEventListener('DOMContentLoaded', function () {
    toggleReportDateFields();

    const printButton = document.getElementById('printReportBtn');
    if (printButton) {
        printButton.addEventListener('click', function () {
            window.print();
        });
    }

    document.querySelectorAll('[data-transaction-details]').forEach(function (button) {
        button.addEventListener('click', function () {
            openTransactionDetails(button);
        });
    });

    const modal = document.getElementById('transactionModal');
    document.querySelectorAll('[data-close-transaction-modal]').forEach(function (button) {
        button.addEventListener('click', function () {
            if (modal) modal.classList.remove('open');
        });
    });

    if (modal) {
        modal.addEventListener('click', function (event) {
            if (event.target === modal) {
                modal.classList.remove('open');
            }
        });
    }

    document.addEventListener('keydown', function (event) {
        if (event.key === 'Escape' && modal && modal.classList.contains('open')) {
            modal.classList.remove('open');
        }
    });
});
</script>

<?php require_once __DIR__ . '/../../includes/dashboard_footer.php'; ?>
