<?php
// ===== SECTION: Page Setup and Access Control =====
session_start();

require_once __DIR__ . '/includes/admin_portal_helpers.php';

requireAdminSession();

$conn = new mysqli("localhost", "root", "", "laundry_hub");
ensureAdminPortalSchema($conn);

$dashboardSearch = trim((string) ($_GET['search'] ?? ''));

// ===== SECTION: Helper Functions =====
function adminCalculateRegularClothesPrice(float $kg): int
{
    if ($kg <= 0) {
        return 0;
    }

    if ($kg <= 8) {
        return 190;
    }

    if ($kg <= 9) {
        return 240;
    }

    return 240 + ((int) ceil(($kg - 9) / 8) * 190);
}

$showWalkInPopup = isset($_GET['walkin']) && $_GET['walkin'] === '1';

// ===== SECTION: Form and AJAX Actions =====
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (isset($_POST['quick_update_order_status'])) {
        $orderId = (int) ($_POST['order_id'] ?? 0);
        $nextStatus = trim((string) ($_POST['next_status'] ?? ''));
        $result = applyAdminOrderStatusUpdate($conn, $orderId, $nextStatus);
        adminSetFlash($result['ok'] ? 'success' : 'error', (string) $result['message']);

        $redirectUrl = 'admin_dashboard.php';
        if ($dashboardSearch !== '') {
            $redirectUrl .= '?search=' . urlencode($dashboardSearch);
        }

        header('Location: ' . $redirectUrl);
        exit();
    }

    if (isset($_POST['quick_mark_order_paid'])) {
        $orderId = (int) ($_POST['order_id'] ?? 0);
        $result = applyAdminOrderPaymentUpdate($conn, $orderId);
        adminSetFlash($result['ok'] ? 'success' : 'error', (string) $result['message']);

        $redirectUrl = 'admin_dashboard.php';
        if ($dashboardSearch !== '') {
            $redirectUrl .= '?search=' . urlencode($dashboardSearch);
        }

        header('Location: ' . $redirectUrl);
        exit();
    }
}

if (isset($_POST['place_walkin_order'])) {
    $customerName = trim((string) ($_POST['customer_name'] ?? ''));
    $customerPhone = preg_replace('/\D+/', '', (string) ($_POST['customer_phone'] ?? ''));
    $service = trim((string) ($_POST['service'] ?? ''));
    $category = trim((string) ($_POST['category'] ?? ''));
    $kg = (float) ($_POST['kg'] ?? 0);
    $quantity = (int) ($_POST['quantity'] ?? 0);
    $dueDate = trim((string) ($_POST['due_date'] ?? ''));

    if ($customerName === '' || $customerPhone === '') {
        adminSetFlash('error', 'Customer name and phone number are required for walk-in orders.');
        header('Location: admin_dashboard.php?walkin=1');
        exit();
    }

    if (!preg_match('/^\d{11}$/', $customerPhone)) {
        adminSetFlash('error', 'Walk-in customer phone number must be exactly 11 digits.');
        header('Location: admin_dashboard.php?walkin=1');
        exit();
    }

    if ($service !== 'Full Service' && $service !== 'Self Service') {
        adminSetFlash('error', 'Please select a valid service.');
        header('Location: admin_dashboard.php?walkin=1');
        exit();
    }

    $totalPrice = 0;
    $description = $service;

    if ($service === 'Full Service') {
        if ($category === 'Regular Clothes') {
            $totalPrice = adminCalculateRegularClothesPrice($kg);
            $description .= " - Regular Clothes ({$kg} kg)";
        } elseif ($category === 'Bedsheet') {
            if ($kg <= 0 || $kg > 6) {
                adminSetFlash('error', 'Bedsheet or towel loads must be between 0.1kg and 6kg.');
                header('Location: admin_dashboard.php?walkin=1');
                exit();
            }

            $totalPrice = 190;
            $description .= " - Bedsheet ({$kg} kg)";
        } elseif ($category === 'Comforter') {
            if ($quantity < 1) {
                adminSetFlash('error', 'Comforter quantity must be at least 1.');
                header('Location: admin_dashboard.php?walkin=1');
                exit();
            }

            $totalPrice = 200 * $quantity;
            $description .= " - Comforter x{$quantity}";
        } else {
            adminSetFlash('error', 'Please select a full-service category.');
            header('Location: admin_dashboard.php?walkin=1');
            exit();
        }
    }

    if ($service === 'Self Service') {
        $selectedServices = $_POST['self_service'] ?? [];

        if (!is_array($selectedServices) || count($selectedServices) === 0) {
            adminSetFlash('error', 'Select at least one self-service option.');
            header('Location: admin_dashboard.php?walkin=1');
            exit();
        }

        if (in_array('Wash', $selectedServices, true)) {
            $totalPrice += 60;
        }

        if (in_array('Dry', $selectedServices, true)) {
            $totalPrice += 65;
        }

        $description .= " (" . implode(', ', $selectedServices) . ")";
    }

    if ($totalPrice <= 0) {
        adminSetFlash('error', 'Unable to calculate the walk-in order total.');
        header('Location: admin_dashboard.php?walkin=1');
        exit();
    }

    $customerPhoneEscaped = $conn->real_escape_string($customerPhone);
    $customerLookup = $conn->query(
        "SELECT user_id, role, name
         FROM users
         WHERE phone_number = '{$customerPhoneEscaped}'
         LIMIT 1"
    );
    $customerRecord = $customerLookup instanceof mysqli_result ? $customerLookup->fetch_assoc() : null;

    if ($customerRecord && normalizeUserRole($customerRecord['role'] ?? 'CUSTOMER') === 'ADMIN') {
        adminSetFlash('error', 'That phone number belongs to an admin account. Use a customer phone number instead.');
        header('Location: admin_dashboard.php?walkin=1');
        exit();
    }

    if ($customerRecord) {
        $customerId = (int) ($customerRecord['user_id'] ?? 0);
    } else {
        $generatedPassword = password_hash(bin2hex(random_bytes(8)), PASSWORD_DEFAULT);
        $escapedName = $conn->real_escape_string($customerName);
        $escapedGeneratedPassword = $conn->real_escape_string($generatedPassword);

        $conn->query(
            "INSERT INTO users (name, phone_number, password, role, status)
             VALUES (
                '{$escapedName}',
                '{$customerPhoneEscaped}',
                '{$escapedGeneratedPassword}',
                'CUSTOMER',
                'Active'
             )"
        );

        $customerId = (int) $conn->insert_id;
    }

    $escapedDescription = $conn->real_escape_string($description);
    $dueDateSql = $dueDate !== '' ? "'" . $conn->real_escape_string($dueDate) . "'" : "NULL";

    $conn->query(
        "INSERT INTO orders (user_id, order_description, total_price, status, payment_status, due_date, order_date)
         VALUES (
            {$customerId},
            '{$escapedDescription}',
            {$totalPrice},
            'Placed',
            'Pending',
            {$dueDateSql},
            NOW()
         )"
    );

    $orderId = (int) $conn->insert_id;

    if ($customerId > 0 && $orderId > 0) {
        createNotificationEntry(
            $conn,
            $customerId,
            $orderId,
            'Walk-in order placed',
            "Order #{$orderId} was placed by the shop for walk-in service.",
            'order_created',
            "order:{$orderId}:walkin_created"
        );
    }

    adminSetFlash('success', 'Walk-in order placed successfully.');
    header('Location: admin_dashboard.php');
    exit();
}

$flash = adminGetFlash();
$adminName = trim((string) ($_SESSION['name'] ?? 'Admin'));
$totalUsers = (int) (($conn->query("SELECT COUNT(*) AS total FROM users")->fetch_assoc()['total'] ?? 0));
$totalOrders = (int) (($conn->query("SELECT COUNT(*) AS total FROM orders")->fetch_assoc()['total'] ?? 0));
$pendingOrders = (int) (($conn->query("SELECT COUNT(*) AS total FROM orders WHERE status = 'Placed'")->fetch_assoc()['total'] ?? 0));
$washingOrders = (int) (($conn->query("SELECT COUNT(*) AS total FROM orders WHERE status = 'In Progress'")->fetch_assoc()['total'] ?? 0));
$readyOrders = (int) (($conn->query("SELECT COUNT(*) AS total FROM orders WHERE status = 'Ready'")->fetch_assoc()['total'] ?? 0));
$completedOrders = (int) (($conn->query("SELECT COUNT(*) AS total FROM orders WHERE status = 'Completed'")->fetch_assoc()['total'] ?? 0));
$lowStockItems = (int) (($conn->query("SELECT COUNT(*) AS total FROM inventory_items WHERE quantity <= low_stock_threshold")->fetch_assoc()['total'] ?? 0));
$weeklySales = (float) (($conn->query("SELECT COALESCE(SUM(total_price), 0) AS total FROM orders WHERE status = 'Completed' AND COALESCE(order_date, due_date) >= DATE_SUB(NOW(), INTERVAL 7 DAY)")->fetch_assoc()['total'] ?? 0));
$urgentOrders = (int) (($conn->query("SELECT COUNT(*) AS total FROM orders WHERE due_date IS NOT NULL AND due_date < NOW() AND status NOT IN ('Completed', 'Cancelled')")->fetch_assoc()['total'] ?? 0));
$recentOrdersConditions = [];
if ($dashboardSearch !== '') {
    $escapedDashboardSearch = $conn->real_escape_string($dashboardSearch);
    $recentOrdersConditions[] = "(CAST(o.order_id AS CHAR) LIKE '%{$escapedDashboardSearch}%' OR u.name LIKE '%{$escapedDashboardSearch}%')";
}

$recentOrdersWhereSql = $recentOrdersConditions ? 'WHERE ' . implode(' AND ', $recentOrdersConditions) : '';
$recentOrdersLimitSql = $dashboardSearch === '' ? 'LIMIT 5' : '';

$recentOrdersResult = $conn->query(
    "SELECT
        o.*,
        u.name AS customer_name
     FROM orders o
     LEFT JOIN users u ON u.user_id = o.user_id
     {$recentOrdersWhereSql}
     ORDER BY o.order_id DESC
     {$recentOrdersLimitSql}"
);
$recentOrders = $recentOrdersResult instanceof mysqli_result ? $recentOrdersResult->fetch_all(MYSQLI_ASSOC) : [];
// ===== SECTION: Page Data and HTML Output =====
?>

<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>Admin Dashboard</title>
<link rel="stylesheet" href="assets/css/dashboard.css">
</head>

<body class="admin-portal">

<div class="container">
    <?php renderAdminSidebar('admin_dashboard.php'); ?>

    <div class="main">
        <div class="top top-with-tools">
            <div>
                <h1>Welcome, <?php echo htmlspecialchars($adminName); ?>!</h1>
                <p>Admin overview</p>
            </div>

            <div class="top-tools">
                <form method="GET" class="top-search">
                    <input
                        type="text"
                        name="search"
                        value="<?php echo htmlspecialchars($dashboardSearch); ?>"
                        placeholder="Search by Order ID or customer"
                    >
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

        <div class="action">
            <div class="line"></div>
            <button type="button" class="order-btn" onclick="openWalkInOrderPopup()">Place Order</button>
            <div class="line"></div>
        </div>

        <div class="dashboard-stats">
            <div class="stat-card">
                <span>User Accounts</span>
                <strong><?php echo $totalUsers; ?></strong>
                <p>Registered accounts currently stored in the system.</p>
            </div>

            <div class="stat-card">
                <span>Total Orders</span>
                <strong><?php echo $totalOrders; ?></strong>
                <p>Combined order volume across all customer activity.</p>
            </div>

            <div class="stat-card">
                <span>Pending / Washing / Ready</span>
                <strong><?php echo $pendingOrders + $washingOrders + $readyOrders; ?></strong>
                <p>Orders still moving through the processing pipeline.</p>
            </div>

            <div class="stat-card">
                <span>Weekly Sales</span>
                <strong><?php echo htmlspecialchars(formatPortalMoney($weeklySales)); ?></strong>
                <p>Completed-order revenue during the last 7 days.</p>
            </div>
        </div>

        <div class="content module-layout">
            <div class="card large documentation-stack">
                <div class="detail-grid admin-snapshot-grid">
                    <div class="detail-chip">
                        <span>Pending Orders</span>
                        <strong><?php echo $pendingOrders; ?></strong>
                    </div>
                    <div class="detail-chip">
                        <span>Washing Orders</span>
                        <strong><?php echo $washingOrders; ?></strong>
                    </div>
                    <div class="detail-chip">
                        <span>Ready Orders</span>
                        <strong><?php echo $readyOrders; ?></strong>
                    </div>
                    <div class="detail-chip">
                        <span>Completed Orders</span>
                        <strong><?php echo $completedOrders; ?></strong>
                    </div>
                    <div class="detail-chip">
                        <span>Urgent Orders</span>
                        <strong><?php echo $urgentOrders; ?></strong>
                    </div>
                    <div class="detail-chip">
                        <span>Low Stock Items</span>
                        <strong><?php echo $lowStockItems; ?></strong>
                    </div>
                </div>

                <div>
                    <div class="section-head">
                        <div>
                            <h3>Recent Orders</h3>
                            <p class="section-copy">
                                <?php echo $dashboardSearch !== '' ? 'Showing search results for the current dashboard filter.' : 'The latest orders appear here for quick review.'; ?>
                            </p>
                        </div>
                    </div>

                    <?php if ($recentOrders): ?>
                        <div class="module-list">
                            <?php foreach ($recentOrders as $row): ?>
                                <?php
                                $summary = parseOrderSummary((string) ($row['order_description'] ?? ''));
                                $statusMeta = describeOrderStatus((string) ($row['status'] ?? 'Placed'));
                                $paymentMeta = describePaymentStatus((string) ($row['payment_status'] ?? 'Pending'));
                                $nextStatuses = getNextOrderStatuses((string) ($row['status'] ?? 'Placed'));
                                $canMarkPaid = strcasecmp((string) ($row['payment_status'] ?? 'Pending'), 'Paid') !== 0
                                    && strcasecmp((string) ($row['status'] ?? 'Placed'), 'Cancelled') !== 0;
                                ?>
                                <div class="module-record">
                                    <div class="module-record-head">
                                        <div>
                                            <span class="panel-label">Order #<?php echo (int) ($row['order_id'] ?? 0); ?></span>
                                            <h4><?php echo htmlspecialchars($summary['service_type']); ?></h4>
                                            <p><?php echo htmlspecialchars((string) ($row['customer_name'] ?? 'Unknown customer')); ?> | <?php echo htmlspecialchars($summary['description']); ?></p>
                                        </div>

                                        <span class="badge <?php echo htmlspecialchars($statusMeta['class']); ?>">
                                            <?php echo htmlspecialchars($statusMeta['label']); ?>
                                        </span>
                                    </div>

                                    <div class="detail-grid">
                                        <div class="detail-chip">
                                            <span>Customer ID</span>
                                            <strong><?php echo (int) ($row['user_id'] ?? 0); ?></strong>
                                        </div>
                                        <div class="detail-chip">
                                            <span>Total Amount</span>
                                            <strong><?php echo htmlspecialchars(formatPortalMoney($row['total_price'] ?? 0)); ?></strong>
                                        </div>
                                        <div class="detail-chip">
                                            <span>Due Date</span>
                                            <strong><?php echo htmlspecialchars(formatPortalDate($row['due_date'] ?? null, 'Not scheduled')); ?></strong>
                                        </div>
                                        <div class="detail-chip">
                                            <span>Payment</span>
                                            <strong><?php echo htmlspecialchars($paymentMeta['label']); ?></strong>
                                        </div>
                                    </div>

                                    <div class="record-actions">
                                        <?php if ($canMarkPaid): ?>
                                            <form method="POST" class="quick-status-form">
                                                <input type="hidden" name="order_id" value="<?php echo (int) ($row['order_id'] ?? 0); ?>">
                                                <button type="submit" name="quick_mark_order_paid" class="secondary-btn quick-status-btn">Mark Paid</button>
                                            </form>
                                        <?php endif; ?>

                                        <?php foreach ($nextStatuses as $statusOption): ?>
                                            <form method="POST" class="quick-status-form">
                                                <input type="hidden" name="order_id" value="<?php echo (int) ($row['order_id'] ?? 0); ?>">
                                                <input type="hidden" name="next_status" value="<?php echo htmlspecialchars($statusOption); ?>">
                                                <button type="submit" name="quick_update_order_status" class="secondary-btn quick-status-btn">
                                                    <?php echo htmlspecialchars(getAdminOrderActionLabel($statusOption)); ?>
                                                </button>
                                            </form>
                                        <?php endforeach; ?>

                                        <a class="secondary-btn" href="manage_orders.php?view=<?php echo (int) ($row['order_id'] ?? 0); ?>">Open in Manage Orders</a>
                                    </div>
                                </div>
                            <?php endforeach; ?>
                        </div>
                    <?php else: ?>
                        <div class="empty-state">
                            <h4><?php echo $dashboardSearch !== '' ? 'No matching orders' : 'No recent orders'; ?></h4>
                        </div>
                    <?php endif; ?>
                </div>
            </div>

            <div class="right">
                <div class="card">
                    <h3>Summary</h3>
                    <div class="highlight-panel">
                        <span class="panel-label">This Week</span>
                        <h4><?php echo $completedOrders; ?> completed overall</h4>
                        <p><?php echo $urgentOrders; ?> urgent orders | <?php echo $lowStockItems; ?> low-stock items</p>
                    </div>
                </div>
            </div>
        </div>
    </div>
</div>

<div id="walkInOrderPopup" class="popup<?php echo $showWalkInPopup ? ' open' : ''; ?>" aria-hidden="<?php echo $showWalkInPopup ? 'false' : 'true'; ?>">
    <div class="popup-content pos">
        <div class="order-form-head">
            <div>
                <h3>Place Order</h3>
                <p>Create a walk-in order using the same service builder as the customer dashboard.</p>
            </div>
            <button type="button" class="modal-close-btn" onclick="closeWalkInOrderPopup()" aria-label="Close walk-in order form">&times;</button>
        </div>

        <form method="POST" id="walkInOrderForm">
            <div class="order-form-grid">
                <div class="order-form-section">
                    <label for="customer_name">Customer Name</label>
                    <input type="text" name="customer_name" id="customer_name" class="form-input" required>
                </div>

                <div class="order-form-section">
                    <label for="customer_phone">Phone Number</label>
                    <input type="text" name="customer_phone" id="customer_phone" class="form-input" maxlength="11" inputmode="numeric" required>
                </div>
            </div>

            <div class="order-form-grid">
                <div class="order-form-section">
                    <label for="service">Service</label>
                    <select name="service" id="service" class="form-input" required>
                        <option value="">Select a service</option>
                        <option value="Full Service">Full Service</option>
                        <option value="Self Service">Self Service</option>
                    </select>
                </div>

                <div class="order-form-section">
                    <label for="due_date">Pick Up Date</label>
                    <input type="datetime-local" name="due_date" id="due_date" class="form-input">
                </div>
            </div>

            <div id="fullServiceOptions" class="service-panel" style="display:none;">
                <div class="order-form-section">
                    <label for="category">Category</label>
                    <select name="category" id="category" class="form-input">
                        <option value="Regular Clothes">Regular Clothes (P190 up to 8kg, +P50 up to 9kg, then +P190 every additional 8kg)</option>
                        <option value="Bedsheet">Bedsheet/Towel (P190 / 6kg)</option>
                        <option value="Comforter">Comforter</option>
                    </select>
                </div>

                <div class="order-form-grid compact">
                    <div class="order-form-section">
                        <label for="kg">Weight</label>
                        <input type="number" name="kg" id="kg" placeholder="Enter weight in kg" class="form-input" min="1" step="0.1">
                        <span class="field-help">Required for regular clothes and bedsheet loads.</span>
                    </div>

                    <div id="quantityField" class="order-form-section" style="display:none;">
                        <label for="quantity">Quantity</label>
                        <input type="number" name="quantity" id="quantity" placeholder="Comforter quantity" class="form-input" min="1">
                        <span class="field-help">Only used when the selected category is comforter.</span>
                    </div>
                </div>
            </div>

            <div id="selfServiceOptions" class="service-panel" style="display:none;">
                <p class="panel-label">Self Service Options</p>
                <label><input type="checkbox" name="self_service[]" value="Wash" data-price="60"> Wash P60</label>
                <label><input type="checkbox" name="self_service[]" value="Dry" data-price="65"> Dry P65</label>
            </div>

            <div class="receipt">
                <div>
                    <span class="panel-label">Order Summary</span>
                    <p id="breakdown">No items yet</p>
                </div>
                <h2 id="total">P0.00</h2>
            </div>

            <input type="hidden" name="total_price" id="total_price">

            <button type="submit" name="place_walkin_order" class="form-btn">Submit Order</button>
        </form>
    </div>
</div>

<script>
setTimeout(() => {
    window.location.reload();
}, 60000);

function openWalkInOrderPopup() {
    const popupEl = document.getElementById("walkInOrderPopup");
    popupEl.classList.add("open");
    popupEl.setAttribute("aria-hidden", "false");
    document.body.classList.add("modal-open");
}

function closeWalkInOrderPopup() {
    const popupEl = document.getElementById("walkInOrderPopup");
    popupEl.classList.remove("open");
    popupEl.setAttribute("aria-hidden", "true");
    document.body.classList.remove("modal-open");
}

const walkInPopupEl = document.getElementById("walkInOrderPopup");
if (walkInPopupEl && walkInPopupEl.classList.contains("open")) {
    document.body.classList.add("modal-open");
}

if (walkInPopupEl) {
    walkInPopupEl.addEventListener("click", (event) => {
        if (event.target === walkInPopupEl) {
            closeWalkInOrderPopup();
        }
    });
}

document.addEventListener("keydown", (event) => {
    if (event.key === "Escape" && walkInPopupEl && walkInPopupEl.classList.contains("open")) {
        closeWalkInOrderPopup();
    }
});

const walkInServiceEl = document.getElementById("service");
const walkInCategoryEl = document.getElementById("category");
const walkInKgEl = document.getElementById("kg");
const walkInQtyEl = document.getElementById("quantity");
const walkInQuantityFieldEl = document.getElementById("quantityField");
const walkInSubmitBtn = document.querySelector('button[name="place_walkin_order"]');
const walkInPhoneEl = document.getElementById("customer_phone");

function syncWalkInFullServiceFields() {
    const isComforter = walkInCategoryEl.value === "Comforter";
    walkInQuantityFieldEl.style.display = isComforter ? "block" : "none";

    if (!isComforter) {
        walkInQtyEl.value = "";
    }
}

function adminFormatMoney(value) {
    return "P" + Number(value).toFixed(2);
}

function calculateWalkInTotal() {
    const service = walkInServiceEl.value;
    const category = walkInCategoryEl.value;
    const kg = parseFloat(walkInKgEl.value || "0");
    const quantity = parseInt(walkInQtyEl.value || "0", 10);
    let total = 0;
    let summary = "No items yet";

    document.getElementById("fullServiceOptions").style.display = service === "Full Service" ? "block" : "none";
    document.getElementById("selfServiceOptions").style.display = service === "Self Service" ? "block" : "none";

    if (service === "Full Service") {
        syncWalkInFullServiceFields();

        if (category === "Regular Clothes" && kg > 0) {
            if (kg <= 8) {
                total = 190;
            } else if (kg <= 9) {
                total = 240;
            } else {
                total = 240 + (Math.ceil((kg - 9) / 8) * 190);
            }

            summary = "Full Service - Regular Clothes (" + kg + " kg)";
        } else if (category === "Bedsheet" && kg > 0) {
            total = 190;
            summary = "Full Service - Bedsheet (" + kg + " kg)";
        } else if (category === "Comforter" && quantity > 0) {
            total = quantity * 200;
            summary = "Full Service - Comforter x" + quantity;
        }
    }

    if (service === "Self Service") {
        const selectedServices = [];
        document.querySelectorAll('#selfServiceOptions input[type="checkbox"]:checked').forEach((checkbox) => {
            selectedServices.push(checkbox.value);
            total += Number(checkbox.dataset.price || 0);
        });

        if (selectedServices.length > 0) {
            summary = "Self Service (" + selectedServices.join(", ") + ")";
        }
    }

    document.getElementById("breakdown").textContent = summary;
    document.getElementById("total").textContent = adminFormatMoney(total);
    document.getElementById("total_price").value = total.toFixed(2);

    if (walkInSubmitBtn) {
        walkInSubmitBtn.disabled = total <= 0;
        walkInSubmitBtn.style.opacity = total <= 0 ? "0.5" : "1";
    }
}

if (walkInServiceEl) {
    walkInServiceEl.addEventListener("change", calculateWalkInTotal);
}

if (walkInCategoryEl) {
    walkInCategoryEl.addEventListener("change", calculateWalkInTotal);
}

if (walkInKgEl) {
    walkInKgEl.addEventListener("input", calculateWalkInTotal);
}

if (walkInQtyEl) {
    walkInQtyEl.addEventListener("input", calculateWalkInTotal);
}

document.querySelectorAll('#selfServiceOptions input[type="checkbox"]').forEach((el) => {
    el.addEventListener("change", calculateWalkInTotal);
});

if (walkInPhoneEl) {
    walkInPhoneEl.addEventListener("input", () => {
        walkInPhoneEl.value = walkInPhoneEl.value.replace(/\D/g, '').slice(0, 11);
    });
}

calculateWalkInTotal();
</script>

</body>
</html>
