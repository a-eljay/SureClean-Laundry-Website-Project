<?php
// ===== SECTION: Page Setup and Access Control =====
session_start();

require_once __DIR__ . '/includes/admin_portal_helpers.php';

requireAdminSession();

$conn = new mysqli('localhost', 'root', '', 'laundry_hub');
ensureAdminPortalSchema($conn);

$range = strtolower(trim((string) ($_GET['range'] ?? 'weekly')));
$allowedRanges = ['daily', 'weekly', 'monthly', 'custom'];
if (!in_array($range, $allowedRanges, true)) {
    $range = 'weekly';
}

$today = date('Y-m-d');
$startDate = $today;
$endDate = $today;

if ($range === 'daily') {
    $startDate = $today;
    $endDate = $today;
}

if ($range === 'weekly') {
    $startDate = date('Y-m-d', strtotime('-6 days'));
    $endDate = $today;
}

if ($range === 'monthly') {
    $startDate = date('Y-m-01');
    $endDate = date('Y-m-t');
}

if ($range === 'custom') {
    $startDate = trim((string) ($_GET['start'] ?? ''));
    $endDate = trim((string) ($_GET['end'] ?? ''));
}

$startTimestamp = strtotime($startDate ?: '');
$endTimestamp = strtotime($endDate ?: '');

if (!$startTimestamp || !$endTimestamp || $startTimestamp > $endTimestamp) {
    $startDate = date('Y-m-d', strtotime('-6 days'));
    $endDate = $today;
    $range = 'weekly';
    $startTimestamp = strtotime($startDate);
    $endTimestamp = strtotime($endDate);
}

$startSql = date('Y-m-d 00:00:00', $startTimestamp);
$endSql = date('Y-m-d 23:59:59', $endTimestamp);

$summaryResult = $conn->query(
    "SELECT
        COUNT(*) AS total_orders,
        SUM(CASE WHEN status = 'Completed' THEN 1 ELSE 0 END) AS completed_orders,
        COALESCE(SUM(CASE WHEN status = 'Completed' THEN total_price ELSE 0 END), 0) AS total_sales,
        COUNT(DISTINCT user_id) AS total_customers
     FROM orders
     WHERE COALESCE(order_date, due_date) BETWEEN '{$startSql}' AND '{$endSql}'"
);
$summary = $summaryResult instanceof mysqli_result ? $summaryResult->fetch_assoc() : [];

$ordersResult = $conn->query(
    "SELECT order_id, user_id, order_description, total_price, status, COALESCE(order_date, due_date) AS activity_date
     FROM orders
     WHERE COALESCE(order_date, due_date) BETWEEN '{$startSql}' AND '{$endSql}'
     ORDER BY COALESCE(order_date, due_date) ASC, order_id ASC"
);
$orders = $ordersResult instanceof mysqli_result ? $ordersResult->fetch_all(MYSQLI_ASSOC) : [];

$topServices = [];
$dailyRevenue = [];

foreach ($orders as $order) {
    $activityDate = !empty($order['activity_date']) ? date('M d', strtotime((string) $order['activity_date'])) : 'Unknown';

    if ((string) ($order['status'] ?? '') === 'Completed') {
        $dailyRevenue[$activityDate] = ($dailyRevenue[$activityDate] ?? 0) + (float) ($order['total_price'] ?? 0);
    }

    $service = parseOrderSummary((string) ($order['order_description'] ?? ''));
    $serviceName = $service['service_type'];

    if (!isset($topServices[$serviceName])) {
        $topServices[$serviceName] = [
            'service' => $serviceName,
            'orders' => 0,
            'sales' => 0,
        ];
    }

    $topServices[$serviceName]['orders']++;
    if ((string) ($order['status'] ?? '') === 'Completed') {
        $topServices[$serviceName]['sales'] += (float) ($order['total_price'] ?? 0);
    }
}

usort(
    $topServices,
    static fn (array $left, array $right): int => $right['orders'] <=> $left['orders']
);
$topServices = array_slice($topServices, 0, 5);

$maxRevenue = $dailyRevenue ? max($dailyRevenue) : 0;
$maxServiceOrders = $topServices ? max(array_column($topServices, 'orders')) : 0;

if (($_GET['export'] ?? '') === 'excel') {
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename=reports_' . $startDate . '_to_' . $endDate . '.csv');

    $output = fopen('php://output', 'w');
    fputcsv($output, ['Laundry Hub Report']);
    fputcsv($output, ['Date Range', $startDate . ' to ' . $endDate]);
    fputcsv($output, []);
    fputcsv($output, ['Metric', 'Value']);
    fputcsv($output, ['Total Orders', (int) ($summary['total_orders'] ?? 0)]);
    fputcsv($output, ['Completed Orders', (int) ($summary['completed_orders'] ?? 0)]);
    fputcsv($output, ['Total Sales', (float) ($summary['total_sales'] ?? 0)]);
    fputcsv($output, ['Active Customers', (int) ($summary['total_customers'] ?? 0)]);
    fputcsv($output, []);
    fputcsv($output, ['Top Services', 'Orders', 'Completed Sales']);

    foreach ($topServices as $service) {
        fputcsv($output, [$service['service'], $service['orders'], $service['sales']]);
    }

    fputcsv($output, []);
    fputcsv($output, ['Revenue Trend', 'Revenue']);

    foreach ($dailyRevenue as $label => $amount) {
        fputcsv($output, [$label, $amount]);
    }

    fclose($output);
    exit();
}

$printMode = ($_GET['print'] ?? '') === '1';
// ===== SECTION: Page Data and HTML Output =====
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Reports</title>
    <link rel="stylesheet" href="assets/css/dashboard.css">
</head>
<body class="admin-portal reports-page"<?php echo $printMode ? ' onload="window.print()"' : ''; ?>>
<div class="container">
    <?php renderAdminSidebar('reports.php'); ?>

    <div class="main">
        <div class="top top-with-tools">
            <div>
                <h1>Reports</h1>
                <p>Business reports</p>
            </div>

            <div class="top-tools">
                <a class="secondary-btn" href="reports.php?range=<?php echo urlencode($range); ?>&start=<?php echo urlencode($startDate); ?>&end=<?php echo urlencode($endDate); ?>&export=excel">Export Excel</a>
                <a class="secondary-btn" href="reports.php?range=<?php echo urlencode($range); ?>&start=<?php echo urlencode($startDate); ?>&end=<?php echo urlencode($endDate); ?>&print=1">Print / Save PDF</a>
            </div>
        </div>

        <form method="GET" class="filter-row">
            <button type="submit" name="range" value="daily" class="filter-chip<?php echo $range === 'daily' ? ' active' : ''; ?>">Daily</button>
            <button type="submit" name="range" value="weekly" class="filter-chip<?php echo $range === 'weekly' ? ' active' : ''; ?>">Weekly</button>
            <button type="submit" name="range" value="monthly" class="filter-chip<?php echo $range === 'monthly' ? ' active' : ''; ?>">Monthly</button>
            <button type="submit" name="range" value="custom" class="filter-chip<?php echo $range === 'custom' ? ' active' : ''; ?>">Custom</button>

            <input class="form-input filter-date-input" type="date" name="start" value="<?php echo htmlspecialchars($startDate); ?>">
            <input class="form-input filter-date-input" type="date" name="end" value="<?php echo htmlspecialchars($endDate); ?>">
        </form>

        <div class="dashboard-stats">
            <div class="stat-card">
                <span>Total Orders</span>
                <strong><?php echo (int) ($summary['total_orders'] ?? 0); ?></strong>
                <p>Orders recorded during the selected date range.</p>
            </div>

            <div class="stat-card">
                <span>Completed Orders</span>
                <strong><?php echo (int) ($summary['completed_orders'] ?? 0); ?></strong>
                <p>Finished orders contributing to operational throughput.</p>
            </div>

            <div class="stat-card">
                <span>Total Sales</span>
                <strong><?php echo htmlspecialchars(formatPortalMoney($summary['total_sales'] ?? 0)); ?></strong>
                <p>Revenue calculated only from completed orders.</p>
            </div>

            <div class="stat-card">
                <span>Active Customers</span>
                <strong><?php echo (int) ($summary['total_customers'] ?? 0); ?></strong>
                <p>Customers with order activity inside the selected period.</p>
            </div>
        </div>

        <div class="content module-layout">
            <div class="card large">
                <div class="section-head">
                    <div>
                        <h3>Revenue Trend</h3>
                    </div>
                </div>

                <?php if ($dailyRevenue): ?>
                    <div class="chart-list">
                        <?php foreach ($dailyRevenue as $label => $amount): ?>
                            <?php $width = $maxRevenue > 0 ? max(12, (int) round(($amount / $maxRevenue) * 100)) : 0; ?>
                            <div class="chart-row">
                                <div class="chart-row-head">
                                    <strong><?php echo htmlspecialchars($label); ?></strong>
                                    <span><?php echo htmlspecialchars(formatPortalMoney($amount)); ?></span>
                                </div>
                                <div class="chart-track">
                                    <div class="chart-bar" style="width: <?php echo $width; ?>%;"></div>
                                </div>
                            </div>
                        <?php endforeach; ?>
                    </div>
                <?php else: ?>
                    <div class="empty-state">
                        <h4>No completed sales in this range</h4>
                        <p>Completed-order revenue bars will appear once matching records exist.</p>
                    </div>
                <?php endif; ?>

                <div class="section-head report-section-gap">
                    <div>
                        <h3>Top Services</h3>
                    </div>
                </div>

                <?php if ($topServices): ?>
                    <div class="chart-list">
                        <?php foreach ($topServices as $service): ?>
                            <?php $width = $maxServiceOrders > 0 ? max(12, (int) round(($service['orders'] / $maxServiceOrders) * 100)) : 0; ?>
                            <div class="chart-row">
                                <div class="chart-row-head">
                                    <strong><?php echo htmlspecialchars($service['service']); ?></strong>
                                    <span><?php echo (int) $service['orders']; ?> orders</span>
                                </div>
                                <div class="chart-track">
                                    <div class="chart-bar secondary" style="width: <?php echo $width; ?>%;"></div>
                                </div>
                                <p class="chart-caption">Completed sales: <?php echo htmlspecialchars(formatPortalMoney($service['sales'])); ?></p>
                            </div>
                        <?php endforeach; ?>
                    </div>
                <?php else: ?>
                    <div class="empty-state">
                        <h4>No services to rank yet</h4>
                        <p>Top-service reporting starts once orders exist within the selected dates.</p>
                    </div>
                <?php endif; ?>
            </div>

            <div class="right">
                <div class="card">
                    <h3>Reporting Rules</h3>
                    <div class="module-note-list">
                        <div class="module-note">
                            <strong>Sales Scope</strong>
                            <p>Completed orders only.</p>
                        </div>
                        <div class="module-note">
                            <strong>Date Validation</strong>
                            <p>Invalid dates use weekly view.</p>
                        </div>
                        <div class="module-note">
                            <strong>Exports</strong>
                            <p>CSV export and print view available.</p>
                        </div>
                    </div>
                </div>

                <div class="card">
                    <h3>Selected Range</h3>
                    <div class="highlight-panel">
                        <span class="panel-label"><?php echo htmlspecialchars(ucfirst($range)); ?> Report</span>
                        <h4><?php echo htmlspecialchars(date('M d, Y', $startTimestamp)); ?> to <?php echo htmlspecialchars(date('M d, Y', $endTimestamp)); ?></h4>
                        <p>Selected range</p>
                    </div>
                </div>
            </div>
        </div>
    </div>
</div>
</body>
</html>
