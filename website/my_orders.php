<?php
// ===== SECTION: Page Setup and Access Control =====
session_start();

$conn = new mysqli('localhost', 'root', '', 'laundry_hub');

if (!isset($_SESSION['user_id'])) {
    header('Location: index.php');
    exit();
}

require_once __DIR__ . '/includes/customer_portal_helpers.php';

ensureCustomerPortalSchema($conn);

$userId = (int) $_SESSION['user_id'];
$flash = $_SESSION['portal_flash'] ?? null;
unset($_SESSION['portal_flash']);

// ===== SECTION: Form and AJAX Actions =====
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = $_POST['action'] ?? '';
    $orderId = (int) ($_POST['order_id'] ?? 0);

    if ($action === 'cancel_order' && $orderId > 0) {
        $orderResult = $conn->query(
            "SELECT order_id, status
             FROM orders
             WHERE order_id = {$orderId}
               AND user_id = {$userId}
             LIMIT 1"
        );
        $order = $orderResult instanceof mysqli_result ? $orderResult->fetch_assoc() : null;

        if ($order && ($order['status'] ?? '') === 'Placed') {
            $conn->query(
                "UPDATE orders
                 SET status = 'Cancelled'
                 WHERE order_id = {$orderId}
                   AND user_id = {$userId}
                   AND status = 'Placed'"
            );
            createNotificationEntry(
                $conn,
                $userId,
                $orderId,
                'Order cancelled',
                "Order #{$orderId} has been cancelled successfully.",
                'order_cancelled',
                "order:{$orderId}:cancelled"
            );
            $_SESSION['portal_flash'] = ['type' => 'success', 'message' => "Order #{$orderId} was cancelled."];
        } else {
            $_SESSION['portal_flash'] = ['type' => 'error', 'message' => 'Only pending orders can be cancelled.'];
        }

        header('Location: my_orders.php');
        exit();
    }

    if ($action === 'reorder_order' && $orderId > 0) {
        $orderResult = $conn->query(
            "SELECT order_description, total_price
             FROM orders
             WHERE order_id = {$orderId}
               AND user_id = {$userId}
             LIMIT 1"
        );
        $order = $orderResult instanceof mysqli_result ? $orderResult->fetch_assoc() : null;

        if ($order) {
            $description = $conn->real_escape_string((string) $order['order_description']);
            $totalPrice = (float) ($order['total_price'] ?? 0);

            $conn->query(
                "INSERT INTO orders (user_id, order_date, due_date, order_description, total_price, status, payment_status)
                 VALUES (
                    {$userId},
                    NOW(),
                    DATE_ADD(NOW(), INTERVAL 2 DAY),
                    '{$description}',
                    {$totalPrice},
                    'Placed',
                    'Pending'
                 )"
            );

            $_SESSION['portal_flash'] = ['type' => 'success', 'message' => 'Previous order copied into a new pending order.'];
        } else {
            $_SESSION['portal_flash'] = ['type' => 'error', 'message' => 'Unable to reorder that request.'];
        }

        header('Location: my_orders.php');
        exit();
    }
}

syncOrderNotifications($conn, $userId);

$userResult = $conn->query("SELECT * FROM users WHERE user_id = {$userId} LIMIT 1");
$user = $userResult instanceof mysqli_result ? $userResult->fetch_assoc() : null;

$search = trim((string) ($_GET['search'] ?? ''));
$statusFilter = strtolower(trim((string) ($_GET['status'] ?? 'all')));
$allowedFilters = ['all', 'pending', 'ongoing', 'completed', 'cancelled'];
if (!in_array($statusFilter, $allowedFilters, true)) {
    $statusFilter = 'all';
}

$sql = "SELECT * FROM orders WHERE user_id = ?";
$types = 'i';
$params = [$userId];

if ($statusFilter === 'pending') {
    $sql .= " AND status = 'Placed'";
}

if ($statusFilter === 'ongoing') {
    $sql .= " AND status IN ('In Progress', 'Ready')";
}

if ($statusFilter === 'completed') {
    $sql .= " AND status = 'Completed'";
}

if ($statusFilter === 'cancelled') {
    $sql .= " AND status = 'Cancelled'";
}

if ($search !== '') {
    $sql .= " AND CAST(order_id AS CHAR) LIKE ?";
    $types .= 's';
    $params[] = '%' . $search . '%';
}

$sql .= ' ORDER BY COALESCE(order_date, due_date) DESC, order_id DESC';

$statement = $conn->prepare($sql);
$statement->bind_param($types, ...$params);
$statement->execute();
$ordersResult = $statement->get_result();
$orders = $ordersResult ? $ordersResult->fetch_all(MYSQLI_ASSOC) : [];
$statement->close();

$summaryResult = $conn->query(
    "SELECT
        COUNT(*) AS total_orders,
        SUM(CASE WHEN status = 'Placed' THEN 1 ELSE 0 END) AS pending_orders,
        SUM(CASE WHEN status IN ('In Progress', 'Ready') THEN 1 ELSE 0 END) AS ongoing_orders,
        SUM(CASE WHEN status = 'Completed' THEN 1 ELSE 0 END) AS completed_orders,
        COALESCE(SUM(total_price), 0) AS total_spending
     FROM orders
     WHERE user_id = {$userId}"
);
$summary = $summaryResult instanceof mysqli_result ? $summaryResult->fetch_assoc() : [];

$latestNotifications = fetchNotifications($conn, $userId, 'all', 5);
$unreadCount = getUnreadNotificationCount($conn, $userId);
// ===== SECTION: Page Data and HTML Output =====
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>My Orders</title>
    <link rel="stylesheet" href="assets/css/dashboard.css">
</head>
<body class="customer-portal page-orders">
<div class="container">
    <div class="sidebar">
        <div class="logo">
            <img src="assets/images/logo.png" alt="Sure Clean Laundry Hub">
        </div>

        <div class="menu">
            <div class="menu-item" onclick="window.location.href='customer_dashboard.php'">Dashboard</div>
            <div class="menu-item active" onclick="window.location.href='my_orders.php'">My Orders</div>
            <div class="menu-item" onclick="window.location.href='notifications.php'">Notifications</div>
            <div class="menu-item" onclick="window.location.href='feedback.php'">Feedback</div>
            <div class="menu-item" onclick="window.location.href='my_profile.php'">My Profile</div>
        </div>

        <div class="logout" onclick="window.location.href='logout.php'">Log Out</div>
    </div>

    <div class="main">
        <div class="top top-with-tools">
            <div>
                <h1>My Orders</h1>
                <p>Track, search, and manage every laundry request in one place.</p>
            </div>

            <div class="top-tools">
                <form method="GET" class="top-search">
                    <input type="text" name="search" value="<?php echo htmlspecialchars($search); ?>" placeholder="Search by Order ID">
                    <input type="hidden" name="status" value="<?php echo htmlspecialchars($statusFilter); ?>">
                    <div class="top-search-actions">
                        <button type="submit" class="secondary-btn">Search</button>
                    </div>
                </form>

                <div class="notif-dropdown">
                    <button type="button" class="notif-trigger" id="notifDropdownTrigger">
                        Notifications
                        <span class="notif-pill" id="notifUnreadCount"><?php echo $unreadCount; ?></span>
                    </button>

                    <div class="notif-dropdown-menu" id="notifDropdownMenu">
                        <div class="notif-dropdown-head">
                            <div>
                                <strong>Recent Updates</strong>
                                <p><?php echo $unreadCount; ?> unread notifications</p>
                            </div>
                            <a href="notifications.php">View all</a>
                        </div>

                        <div class="notif-dropdown-list" id="notifDropdownList">
                            <?php if ($latestNotifications): ?>
                                <?php foreach ($latestNotifications as $notification): ?>
                                    <div class="notif-dropdown-item<?php echo empty($notification['is_read']) ? ' unread' : ''; ?>">
                                        <strong><?php echo htmlspecialchars((string) $notification['title']); ?></strong>
                                        <p><?php echo htmlspecialchars((string) $notification['message']); ?></p>
                                        <span><?php echo htmlspecialchars(formatPortalDate($notification['created_at'] ?? null, 'Just now')); ?></span>
                                    </div>
                                <?php endforeach; ?>
                            <?php else: ?>
                                <div class="notif-dropdown-empty">No notifications yet.</div>
                            <?php endif; ?>
                        </div>
                    </div>
                </div>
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
                <p>All requests linked to your account.</p>
            </div>

            <div class="stat-card">
                <span>Pending</span>
                <strong><?php echo (int) ($summary['pending_orders'] ?? 0); ?></strong>
                <p>Orders you can still cancel.</p>
            </div>

            <div class="stat-card">
                <span>Ongoing</span>
                <strong><?php echo (int) ($summary['ongoing_orders'] ?? 0); ?></strong>
                <p>Currently being processed by the shop.</p>
            </div>

            <div class="stat-card">
                <span>Total Spending</span>
                <strong><?php echo htmlspecialchars(formatPortalMoney($summary['total_spending'] ?? 0)); ?></strong>
                <p>Combined value of your laundry orders.</p>
            </div>
        </div>

        <div class="content module-layout">
            <div class="card large">
                <div class="section-head">
                    <div>
                        <h3>Order Directory</h3>
                        <p class="section-copy">Orders are shown for the logged-in user only and sorted by the latest order date.</p>
                    </div>
                </div>

                <div class="filter-row">
                    <a href="?status=all<?php echo $search !== '' ? '&search=' . urlencode($search) : ''; ?>" class="filter-chip<?php echo $statusFilter === 'all' ? ' active' : ''; ?>">All</a>
                    <a href="?status=pending<?php echo $search !== '' ? '&search=' . urlencode($search) : ''; ?>" class="filter-chip<?php echo $statusFilter === 'pending' ? ' active' : ''; ?>">Pending</a>
                    <a href="?status=ongoing<?php echo $search !== '' ? '&search=' . urlencode($search) : ''; ?>" class="filter-chip<?php echo $statusFilter === 'ongoing' ? ' active' : ''; ?>">Ongoing</a>
                    <a href="?status=completed<?php echo $search !== '' ? '&search=' . urlencode($search) : ''; ?>" class="filter-chip<?php echo $statusFilter === 'completed' ? ' active' : ''; ?>">Completed</a>
                    <a href="?status=cancelled<?php echo $search !== '' ? '&search=' . urlencode($search) : ''; ?>" class="filter-chip<?php echo $statusFilter === 'cancelled' ? ' active' : ''; ?>">Cancelled</a>
                </div>

                <?php if ($orders): ?>
                    <div class="orders-table-shell">
                        <table class="orders-table">
                            <thead>
                                <tr>
                                    <th scope="col">Order</th>
                                    <th scope="col">Date</th>
                                    <th scope="col">Service</th>
                                    <th scope="col">Weight</th>
                                    <th scope="col">Total</th>
                                    <th scope="col">Payment</th>
                                    <th scope="col">Status</th>
                                    <th scope="col">Estimated Completion</th>
                                    <th scope="col">Actions</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php foreach ($orders as $order): ?>
                                    <?php
                                    $orderSummary = parseOrderSummary((string) $order['order_description']);
                                    $serviceDescription = trim((string) $orderSummary['description']);
                                    if (stripos($serviceDescription, (string) $orderSummary['service_type']) === 0) {
                                        $serviceDescription = trim((string) preg_replace(
                                            '/^' . preg_quote((string) $orderSummary['service_type'], '/') . '\s*(?:-|–|\()?\s*/i',
                                            '',
                                            $serviceDescription,
                                            1
                                        ));
                                    }
                                    if ($serviceDescription === '') {
                                        $serviceDescription = (string) $orderSummary['description'];
                                    }
                                    $statusMeta = describeOrderStatus((string) $order['status']);
                                    $paymentMeta = describePaymentStatus((string) ($order['payment_status'] ?? 'Pending'));
                                    $estimatedCompletion = getEstimatedCompletionDate($order);
                                    $paymentMethod = getOrderPaymentMethod($order);
                                    $canCancel = ($order['status'] ?? '') === 'Placed';
                                    ?>
                                    <tr>
                                        <td class="order-id-cell" data-label="Order">
                                            <strong>#<?php echo (int) $order['order_id']; ?></strong>
                                        </td>
                                        <td data-label="Date">
                                            <?php echo htmlspecialchars(formatPortalDate($order['order_date'] ?? null, 'Not available')); ?>
                                        </td>
                                        <td class="service-cell" data-label="Service">
                                            <strong><?php echo htmlspecialchars($orderSummary['service_type']); ?></strong>
                                            <span><?php echo htmlspecialchars($serviceDescription); ?></span>
                                        </td>
                                        <td data-label="Weight">
                                            <?php echo htmlspecialchars($orderSummary['weight_display']); ?>
                                        </td>
                                        <td data-label="Total">
                                            <?php echo htmlspecialchars(formatPortalMoney($order['total_price'] ?? 0)); ?>
                                        </td>
                                        <td class="payment-cell" data-label="Payment">
                                            <div class="table-payment-cell">
                                                <strong><?php echo htmlspecialchars($paymentMethod); ?></strong>
                                                <span class="badge <?php echo $paymentMeta['class']; ?>"><?php echo htmlspecialchars($paymentMeta['label']); ?></span>
                                            </div>
                                        </td>
                                        <td class="status-cell" data-label="Status">
                                            <span class="badge <?php echo $statusMeta['class']; ?>"><?php echo htmlspecialchars($statusMeta['label']); ?></span>
                                        </td>
                                        <td class="completion-cell" data-label="Estimated Completion">
                                            <?php echo htmlspecialchars($estimatedCompletion); ?>
                                        </td>
                                        <td class="actions-cell" data-label="Actions">
                                            <div class="table-actions">
                                                <button
                                                    type="button"
                                                    class="track-btn"
                                                    data-order-detail
                                                    data-order-id="<?php echo (int) $order['order_id']; ?>"
                                                    data-order-date="<?php echo htmlspecialchars(formatPortalDate($order['order_date'] ?? null, 'Not available'), ENT_QUOTES); ?>"
                                                    data-service-type="<?php echo htmlspecialchars($orderSummary['service_type'], ENT_QUOTES); ?>"
                                                    data-weight="<?php echo htmlspecialchars($orderSummary['weight_display'], ENT_QUOTES); ?>"
                                                    data-total="<?php echo htmlspecialchars(formatPortalMoney($order['total_price'] ?? 0), ENT_QUOTES); ?>"
                                                    data-status="<?php echo htmlspecialchars($statusMeta['label'], ENT_QUOTES); ?>"
                                                    data-payment="<?php echo htmlspecialchars($paymentMethod, ENT_QUOTES); ?>"
                                                    data-estimated="<?php echo htmlspecialchars($estimatedCompletion, ENT_QUOTES); ?>"
                                                    data-breakdown="<?php echo htmlspecialchars($orderSummary['description'], ENT_QUOTES); ?>"
                                                >
                                                    View
                                                </button>

                                                <form method="POST">
                                                    <input type="hidden" name="action" value="reorder_order">
                                                    <input type="hidden" name="order_id" value="<?php echo (int) $order['order_id']; ?>">
                                                    <button type="submit" class="secondary-btn">Again</button>
                                                </form>

                                                <?php if ($canCancel): ?>
                                                    <form method="POST">
                                                        <input type="hidden" name="action" value="cancel_order">
                                                        <input type="hidden" name="order_id" value="<?php echo (int) $order['order_id']; ?>">
                                                        <button type="submit" class="secondary-btn danger-btn">Cancel</button>
                                                    </form>
                                                <?php endif; ?>
                                            </div>
                                        </td>
                                    </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                <?php else: ?>
                    <div class="empty-state">
                        <h4>No matching orders</h4>
                        <p>Try a different filter or search term, or place a new order from the dashboard.</p>
                    </div>
                <?php endif; ?>
            </div>

        </div>
    </div>
</div>

<div class="popup" id="orderDetailsModal" aria-hidden="true">
    <div class="popup-content pos module-modal">
        <div class="order-form-head">
            <div>
                <h3>Order Breakdown</h3>
                <p>Detailed order information for your selected laundry request.</p>
            </div>
            <button type="button" class="modal-close-btn" id="closeOrderDetailsModal" aria-label="Close order breakdown">&times;</button>
        </div>

        <div class="detail-grid detail-grid-modal">
            <div class="detail-chip"><span>Order ID</span><strong id="detailOrderId">-</strong></div>
            <div class="detail-chip"><span>Date</span><strong id="detailOrderDate">-</strong></div>
            <div class="detail-chip"><span>Service Type</span><strong id="detailServiceType">-</strong></div>
            <div class="detail-chip"><span>Weight</span><strong id="detailWeight">-</strong></div>
            <div class="detail-chip"><span>Total Amount</span><strong id="detailTotal">-</strong></div>
            <div class="detail-chip"><span>Status</span><strong id="detailStatus">-</strong></div>
            <div class="detail-chip"><span>Payment Method</span><strong id="detailPayment">-</strong></div>
            <div class="detail-chip"><span>Estimated Completion</span><strong id="detailEstimated">-</strong></div>
        </div>

        <div class="service-panel">
            <span class="panel-label">Detailed Breakdown</span>
            <p id="detailBreakdownText" class="breakdown-copy">-</p>
        </div>
    </div>
</div>

<script>
const notifTrigger = document.getElementById('notifDropdownTrigger');
const notifMenu = document.getElementById('notifDropdownMenu');

if (notifTrigger && notifMenu) {
    notifTrigger.addEventListener('click', () => {
        notifMenu.classList.toggle('open');
    });

    document.addEventListener('click', (event) => {
        if (!notifMenu.contains(event.target) && !notifTrigger.contains(event.target)) {
            notifMenu.classList.remove('open');
        }
    });
}

const orderDetailsModal = document.getElementById('orderDetailsModal');
const closeOrderDetailsModal = document.getElementById('closeOrderDetailsModal');

// ===== SECTION: Helper Functions =====
function openOrderDetails(button) {
    document.getElementById('detailOrderId').textContent = '#' + (button.dataset.orderId || '-');
    document.getElementById('detailOrderDate').textContent = button.dataset.orderDate || '-';
    document.getElementById('detailServiceType').textContent = button.dataset.serviceType || '-';
    document.getElementById('detailWeight').textContent = button.dataset.weight || '-';
    document.getElementById('detailTotal').textContent = button.dataset.total || '-';
    document.getElementById('detailStatus').textContent = button.dataset.status || '-';
    document.getElementById('detailPayment').textContent = button.dataset.payment || '-';
    document.getElementById('detailEstimated').textContent = button.dataset.estimated || '-';
    document.getElementById('detailBreakdownText').textContent = button.dataset.breakdown || '-';

    orderDetailsModal.classList.add('open');
    orderDetailsModal.setAttribute('aria-hidden', 'false');
    document.body.classList.add('modal-open');
}

function closeOrderDetails() {
    orderDetailsModal.classList.remove('open');
    orderDetailsModal.setAttribute('aria-hidden', 'true');
    document.body.classList.remove('modal-open');
}

document.querySelectorAll('[data-order-detail]').forEach((button) => {
    button.addEventListener('click', () => openOrderDetails(button));
});

if (closeOrderDetailsModal) {
    closeOrderDetailsModal.addEventListener('click', closeOrderDetails);
}

if (orderDetailsModal) {
    orderDetailsModal.addEventListener('click', (event) => {
        if (event.target === orderDetailsModal) {
            closeOrderDetails();
        }
    });
}

document.addEventListener('keydown', (event) => {
    if (event.key === 'Escape') {
        closeOrderDetails();
        if (notifMenu) {
            notifMenu.classList.remove('open');
        }
    }
});
</script>
</body>
</html>
