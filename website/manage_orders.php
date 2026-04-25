<?php
// ===== SECTION: Page Setup and Access Control =====
session_start();

require_once __DIR__ . '/includes/admin_portal_helpers.php';

requireAdminSession();

$conn = new mysqli('localhost', 'root', '', 'laundry_hub');
ensureAdminPortalSchema($conn);

// ===== SECTION: Form and AJAX Actions =====
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = $_POST['action'] ?? '';
    $orderId = (int) ($_POST['order_id'] ?? 0);

    if ($action === 'update_order_status' && $orderId > 0) {
        $nextStatus = trim((string) ($_POST['next_status'] ?? ''));
        $result = applyAdminOrderStatusUpdate($conn, $orderId, $nextStatus);
        adminSetFlash($result['ok'] ? 'success' : 'error', (string) $result['message']);
        header('Location: manage_orders.php?view=' . $orderId);
        exit();
    }

    if ($action === 'update_order_payment_status' && $orderId > 0) {
        $result = applyAdminOrderPaymentUpdate($conn, $orderId);
        adminSetFlash($result['ok'] ? 'success' : 'error', (string) $result['message']);
        header('Location: manage_orders.php?view=' . $orderId);
        exit();
    }
}

$flash = adminGetFlash();
$search = trim((string) ($_GET['search'] ?? ''));
$statusFilter = strtolower(trim((string) ($_GET['status'] ?? 'all')));
$viewOrderId = (int) ($_GET['view'] ?? 0);

$allowedFilters = ['all', 'pending', 'washing', 'ready', 'completed', 'cancelled'];
if (!in_array($statusFilter, $allowedFilters, true)) {
    $statusFilter = 'all';
}

$conditions = [];
if ($search !== '') {
    $escapedSearch = $conn->real_escape_string($search);
    $conditions[] = "(CAST(o.order_id AS CHAR) LIKE '%{$escapedSearch}%' OR u.name LIKE '%{$escapedSearch}%')";
}

$dbStatuses = adminUiFilterToDbStatuses($statusFilter);
if ($dbStatuses) {
    $escapedStatuses = array_map(
        static fn (string $status): string => "'" . $status . "'",
        $dbStatuses
    );
    $conditions[] = 'o.status IN (' . implode(', ', $escapedStatuses) . ')';
}

$whereSql = $conditions ? 'WHERE ' . implode(' AND ', $conditions) : '';

$ordersResult = $conn->query(
    "SELECT
        o.*,
        u.name AS customer_name,
        u.phone_number AS customer_phone
     FROM orders o
     LEFT JOIN users u ON u.user_id = o.user_id
     {$whereSql}
     ORDER BY COALESCE(o.order_date, o.due_date) DESC, o.order_id DESC"
);
$orders = $ordersResult instanceof mysqli_result ? $ordersResult->fetch_all(MYSQLI_ASSOC) : [];

$selectedOrder = null;
if ($viewOrderId > 0) {
    $selectedResult = $conn->query(
        "SELECT
            o.*,
            u.name AS customer_name,
            u.phone_number AS customer_phone
         FROM orders o
         LEFT JOIN users u ON u.user_id = o.user_id
         WHERE o.order_id = {$viewOrderId}
         LIMIT 1"
    );
    $selectedOrder = $selectedResult instanceof mysqli_result ? $selectedResult->fetch_assoc() : null;
}

$summaryResult = $conn->query(
    "SELECT
        COUNT(*) AS total_orders,
        SUM(CASE WHEN status = 'Placed' THEN 1 ELSE 0 END) AS pending_orders,
        SUM(CASE WHEN status = 'In Progress' THEN 1 ELSE 0 END) AS washing_orders,
        SUM(CASE WHEN status = 'Ready' THEN 1 ELSE 0 END) AS ready_orders,
        SUM(CASE WHEN status = 'Completed' THEN 1 ELSE 0 END) AS completed_orders
     FROM orders"
);
$summary = $summaryResult instanceof mysqli_result ? $summaryResult->fetch_assoc() : [];
// ===== SECTION: Page Data and HTML Output =====
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Manage Orders</title>
    <link rel="stylesheet" href="assets/css/dashboard.css">
</head>
<body class="admin-portal manage-orders">
<div class="container">
    <?php renderAdminSidebar('manage_orders.php'); ?>

    <div class="main">
        <div class="top top-with-tools">
            <div>
                <h1>Manage Orders</h1>
                <p>Order management</p>
            </div>

            <div class="top-tools">
                <form method="GET" class="top-search">
                    <input type="text" name="search" value="<?php echo htmlspecialchars($search); ?>" placeholder="Search by Order ID or customer">
                    <input type="hidden" name="status" value="<?php echo htmlspecialchars($statusFilter); ?>">
                    <div class="top-search-actions">
                        <button type="submit" class="secondary-btn">Search</button>
                    </div>
                </form>
            </div>
        </div>

        <?php if ($flash): ?>
            <div class="page-alert <?php echo $flash['type'] === 'error' ? 'error' : 'success'; ?>">
                <?php echo htmlspecialchars((string) $flash['message']); ?>
            </div>
        <?php endif; ?>

        <div class="dashboard-stats">
            <div class="stat-card">
                <span>Total Orders</span>
                <strong><?php echo (int) ($summary['total_orders'] ?? 0); ?></strong>
                <p>All customer orders currently recorded in the database.</p>
            </div>

            <div class="stat-card">
                <span>Pending</span>
                <strong><?php echo (int) ($summary['pending_orders'] ?? 0); ?></strong>
                <p>Orders waiting to start the washing process.</p>
            </div>

            <div class="stat-card">
                <span>Washing</span>
                <strong><?php echo (int) ($summary['washing_orders'] ?? 0); ?></strong>
                <p>Orders actively being processed by the shop.</p>
            </div>

            <div class="stat-card">
                <span>Ready / Completed</span>
                <strong><?php echo (int) (($summary['ready_orders'] ?? 0) + ($summary['completed_orders'] ?? 0)); ?></strong>
                <p>Orders near release or already finalized.</p>
            </div>
        </div>

        <div class="filter-row">
            <?php $baseSearch = 'manage_orders.php?search=' . urlencode($search); ?>
            <a class="filter-chip<?php echo $statusFilter === 'all' ? ' active' : ''; ?>" href="<?php echo $baseSearch; ?>&status=all">All</a>
            <a class="filter-chip<?php echo $statusFilter === 'pending' ? ' active' : ''; ?>" href="<?php echo $baseSearch; ?>&status=pending">Pending</a>
            <a class="filter-chip<?php echo $statusFilter === 'washing' ? ' active' : ''; ?>" href="<?php echo $baseSearch; ?>&status=washing">Washing</a>
            <a class="filter-chip<?php echo $statusFilter === 'ready' ? ' active' : ''; ?>" href="<?php echo $baseSearch; ?>&status=ready">Ready</a>
            <a class="filter-chip<?php echo $statusFilter === 'completed' ? ' active' : ''; ?>" href="<?php echo $baseSearch; ?>&status=completed">Completed</a>
            <a class="filter-chip<?php echo $statusFilter === 'cancelled' ? ' active' : ''; ?>" href="<?php echo $baseSearch; ?>&status=cancelled">Cancelled</a>
        </div>

        <div class="content module-layout">
            <div class="card large">
                <div class="section-head">
                    <div>
                        <h3>Order Queue</h3>
                        <p class="section-copy">Order records stay in a structured table so customer, service, payment, and status details line up clearly.</p>
                    </div>
                </div>

                <?php if ($orders): ?>
                    <div class="admin-table-shell">
                        <table class="admin-table admin-orders-table">
                            <colgroup>
                                <col style="width: 12%;">
                                <col style="width: 20%;">
                                <col style="width: 16%;">
                                <col style="width: 10%;">
                                <col style="width: 13%;">
                                <col style="width: 10%;">
                                <col style="width: 9%;">
                                <col style="width: 10%;">
                            </colgroup>
                            <thead>
                                <tr>
                                    <th scope="col">Order</th>
                                    <th scope="col">Customer</th>
                                    <th scope="col">Service</th>
                                    <th scope="col">Amount</th>
                                    <th scope="col">Due Date</th>
                                    <th scope="col">Payment</th>
                                    <th scope="col">Status</th>
                                    <th scope="col">Action</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php foreach ($orders as $order): ?>
                                    <?php
                                    $summaryInfo = parseOrderSummary((string) ($order['order_description'] ?? ''));
                                    $statusMeta = describeOrderStatus((string) ($order['status'] ?? 'Placed'));
                                    $paymentMeta = describePaymentStatus((string) ($order['payment_status'] ?? 'Pending'));
                                    $isUrgent = !empty($order['due_date']) && strtotime((string) $order['due_date']) !== false
                                        && strtotime((string) $order['due_date']) < time()
                                        && !in_array((string) ($order['status'] ?? ''), ['Completed', 'Cancelled'], true);
                                    $isSelected = $selectedOrder && (int) ($order['order_id'] ?? 0) === (int) ($selectedOrder['order_id'] ?? 0);
                                    ?>
                                    <tr class="<?php echo $isSelected ? 'active-row' : ''; ?>">
                                        <td data-label="Order">
                                            <strong>#<?php echo (int) ($order['order_id'] ?? 0); ?></strong>
                                            <?php if ($isUrgent): ?>
                                                <span class="table-subtext">Urgent order</span>
                                            <?php endif; ?>
                                        </td>
                                        <td data-label="Customer">
                                            <strong><?php echo htmlspecialchars((string) ($order['customer_name'] ?? 'Unknown customer')); ?></strong>
                                            <span class="table-subtext"><?php echo htmlspecialchars((string) ($order['customer_phone'] ?? 'No phone')); ?></span>
                                        </td>
                                        <td data-label="Service">
                                            <strong><?php echo htmlspecialchars($summaryInfo['service_type']); ?></strong>
                                            <span class="table-subtext"><?php echo htmlspecialchars($summaryInfo['weight_display']); ?></span>
                                        </td>
                                        <td data-label="Amount">
                                            <?php echo htmlspecialchars(formatPortalMoney($order['total_price'] ?? 0)); ?>
                                        </td>
                                        <td data-label="Due Date">
                                            <?php echo htmlspecialchars(formatPortalDate($order['due_date'] ?? null, 'Not scheduled')); ?>
                                        </td>
                                        <td data-label="Payment">
                                            <span class="badge <?php echo htmlspecialchars($paymentMeta['class']); ?>">
                                                <?php echo htmlspecialchars($paymentMeta['label']); ?>
                                            </span>
                                        </td>
                                        <td data-label="Status">
                                            <span class="badge <?php echo htmlspecialchars($statusMeta['class']); ?>">
                                                <?php echo htmlspecialchars(adminOrderStatuses()[(string) ($order['status'] ?? 'Placed')] ?? $statusMeta['label']); ?>
                                            </span>
                                        </td>
                                        <td data-label="Action">
                                            <div class="table-actions">
                                                <a class="secondary-btn" href="manage_orders.php?search=<?php echo urlencode($search); ?>&status=<?php echo urlencode($statusFilter); ?>&view=<?php echo (int) ($order['order_id'] ?? 0); ?>">View Details</a>
                                            </div>
                                        </td>
                                    </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                <?php else: ?>
                    <div class="empty-state">
                        <h4>No orders found</h4>
                        <p>Try another filter or search term to review the order queue.</p>
                    </div>
                <?php endif; ?>
            </div>
        </div>
    </div>
</div>

<?php if ($selectedOrder): ?>
    <?php
    $selectedSummary = parseOrderSummary((string) ($selectedOrder['order_description'] ?? ''));
    $currentStatus = (string) ($selectedOrder['status'] ?? 'Placed');
    $currentPaymentStatus = (string) ($selectedOrder['payment_status'] ?? 'Pending');
    $paymentMeta = describePaymentStatus($currentPaymentStatus);
    $canMarkPaid = strcasecmp($currentPaymentStatus, 'Paid') !== 0 && strcasecmp($currentStatus, 'Cancelled') !== 0;
    $nextStatuses = getNextOrderStatuses($currentStatus);
    ?>
    <div class="popup open" id="orderDetailsModal" aria-hidden="false">
        <div class="popup-content pos module-modal">
            <div class="order-form-head">
                <div>
                    <h3>Order Detail</h3>
                    <p>Review the full order information and update the current workflow status.</p>
                </div>
                <button type="button" class="modal-close-btn" id="closeOrderDetailsModal" aria-label="Close order detail">&times;</button>
            </div>

            <div class="highlight-panel">
                <span class="panel-label">Selected Order</span>
                <h4>#<?php echo (int) ($selectedOrder['order_id'] ?? 0); ?> | <?php echo htmlspecialchars($selectedSummary['service_type']); ?></h4>
                <p><?php echo htmlspecialchars((string) ($selectedOrder['order_description'] ?? 'No description')); ?></p>
            </div>

            <div class="module-note-list">
                <div class="module-note">
                    <strong>Customer</strong>
                    <p><?php echo htmlspecialchars((string) ($selectedOrder['customer_name'] ?? 'Unknown customer')); ?> | <?php echo htmlspecialchars((string) ($selectedOrder['customer_phone'] ?? 'No phone number')); ?></p>
                </div>
                <div class="module-note">
                    <strong>Current Status</strong>
                    <p><?php echo htmlspecialchars(adminOrderStatuses()[$currentStatus] ?? $currentStatus); ?></p>
                </div>
                <div class="module-note">
                    <strong>Payment Status</strong>
                    <p><?php echo htmlspecialchars($paymentMeta['label']); ?></p>
                </div>
                <div class="module-note">
                    <strong>Order Date</strong>
                    <p><?php echo htmlspecialchars(formatPortalDate($selectedOrder['order_date'] ?? null, 'Not available')); ?></p>
                </div>
                <div class="module-note">
                    <strong>Due Date</strong>
                    <p><?php echo htmlspecialchars(formatPortalDate($selectedOrder['due_date'] ?? null, 'Not scheduled')); ?></p>
                </div>
            </div>

            <?php if ($canMarkPaid): ?>
                <form method="POST" class="profile-form">
                    <input type="hidden" name="action" value="update_order_payment_status">
                    <input type="hidden" name="order_id" value="<?php echo (int) ($selectedOrder['order_id'] ?? 0); ?>">
                    <button type="submit" class="form-btn">Mark as Paid</button>
                </form>
            <?php endif; ?>

                        <?php if ($nextStatuses): ?>
                            <form method="POST" class="profile-form">
                                <input type="hidden" name="action" value="update_order_status">
                                <input type="hidden" name="order_id" value="<?php echo (int) ($selectedOrder['order_id'] ?? 0); ?>">

                                <div class="order-form-section">
                                    <label for="nextStatus">Update Status</label>
                                    <select class="form-input" id="nextStatus" name="next_status" required>
                                        <?php foreach ($nextStatuses as $statusOption): ?>
                                            <option value="<?php echo htmlspecialchars($statusOption); ?>">
                                                <?php echo htmlspecialchars(adminOrderStatuses()[$statusOption] ?? $statusOption); ?>
                                            </option>
                                        <?php endforeach; ?>
                                    </select>
                                </div>

                                <button type="submit" class="form-btn">Apply Status Update</button>
                            </form>
                        <?php else: ?>
                            <div class="empty-state compact">
                                <h4>No further actions</h4>
                            </div>
                        <?php endif; ?>

            <div class="service-panel">
                <span class="panel-label">Workflow Rules</span>
                <div class="module-note-list">
                    <div class="module-note">
                        <strong>Pending -> Washing</strong>
                        <p>Start processing.</p>
                    </div>
                    <div class="module-note">
                        <strong>Washing -> Ready</strong>
                        <p>Mark as ready.</p>
                    </div>
                    <div class="module-note">
                        <strong>Ready -> Completed</strong>
                        <p>Finish the order.</p>
                    </div>
                </div>
            </div>
        </div>
    </div>

    <script>
    const orderDetailsModal = document.getElementById('orderDetailsModal');
    const closeOrderDetailsModal = document.getElementById('closeOrderDetailsModal');

    // ===== SECTION: Client-Side Helper Functions =====
    function closeOrderDetailsModalState() {
        if (!orderDetailsModal) {
            return;
        }

        orderDetailsModal.classList.remove('open');
        orderDetailsModal.setAttribute('aria-hidden', 'true');
        document.body.classList.remove('modal-open');

        const url = new URL(window.location.href);
        url.searchParams.delete('view');
        window.history.replaceState({}, '', url.toString());
    }

    if (orderDetailsModal) {
        document.body.classList.add('modal-open');

        orderDetailsModal.addEventListener('click', (event) => {
            if (event.target === orderDetailsModal) {
                closeOrderDetailsModalState();
            }
        });
    }

    if (closeOrderDetailsModal) {
        closeOrderDetailsModal.addEventListener('click', closeOrderDetailsModalState);
    }

    document.addEventListener('keydown', (event) => {
        if (event.key === 'Escape') {
            closeOrderDetailsModalState();
        }
    });
    </script>
<?php endif; ?>
</body>
</html>
