<?php
// ===== SECTION: Page Setup and Access Control =====
session_start();

$conn = new mysqli("localhost", "root", "", "laundry_hub");

if(!isset($_SESSION['user_id'])) {
    header("Location: index.php");
    exit();
}

require_once __DIR__ . "/includes/customer_portal_helpers.php";

ensureCustomerPortalSchema($conn);

// ===== SECTION: Helper Functions =====
function calculateRegularClothesPrice(float $kg): int {
    if($kg <= 0) {
        return 0;
    }

    if($kg <= 8) {
        return 190;
    }

    if($kg <= 9) {
        return 240;
    }

    return 240 + ((int)ceil(($kg - 9) / 8) * 190);
}

function fetchCustomerDashboardOrders(mysqli $conn, int $userId, bool $completedOnly, string $search): array {
    $sql = "
        SELECT *
        FROM orders
        WHERE user_id = ?
          AND status " . ($completedOnly ? "= 'Completed'" : "!= 'Completed'");
    $types = 'i';
    $params = [$userId];

    if($search !== '') {
        $sql .= " AND (CAST(order_id AS CHAR) LIKE ? OR order_description LIKE ?)";
        $types .= 'ss';
        $searchTerm = '%' . $search . '%';
        $params[] = $searchTerm;
        $params[] = $searchTerm;
    }

    $sql .= $completedOnly
        ? " ORDER BY COALESCE(due_date, order_date) DESC, order_id DESC"
        : " ORDER BY COALESCE(order_date, due_date) DESC, order_id DESC";

    $statement = $conn->prepare($sql);
    $statement->bind_param($types, ...$params);
    $statement->execute();
    $result = $statement->get_result();
    $orders = $result ? $result->fetch_all(MYSQLI_ASSOC) : [];
    $statement->close();

    return $orders;
}

$user_id = (int) $_SESSION['user_id'];
$dashboardSearch = trim((string) ($_GET['search'] ?? ''));
// USER
$userQuery = $conn->query("SELECT * FROM users WHERE user_id = $user_id");
$user = $userQuery->fetch_assoc();  

// ORDERS
$currentOrders = fetchCustomerDashboardOrders($conn, $user_id, false, $dashboardSearch);
$orderHistory = fetchCustomerDashboardOrders($conn, $user_id, true, $dashboardSearch);

// LOGOUT
// ===== SECTION: Form and AJAX Actions =====
if(isset($_POST['logout'])) {
    session_destroy();
    header("Location: index.php");
    exit();
}

// ================= PLACE ORDER =================
// ✅ PLACE ORDER
if(isset($_POST['place_order'])) {

    $service = $_POST['service'];
    $category = $_POST['category'] ?? '';
    $kg = (float)($_POST['kg'] ?? 0);
    $quantity = (int)($_POST['quantity'] ?? 0);
    $due_date = $_POST['due_date'] ?? NULL;
    $total_price = 0;

    $description = $service;

    if($service == "Full Service") {

        if($category == "Regular Clothes") {
            $total_price = calculateRegularClothesPrice($kg);
            $description .= " - Regular Clothes ($kg kg)";
        }

        elseif($category == "Bedsheet") {
            if($kg > 6) die("Max 6kg only");
            $total_price = 190;
            $description .= " - Bedsheet ($kg kg)";
        }

        elseif($category == "Comforter") {
            if($quantity < 1) die("Comforter quantity must be at least 1");
            $total_price = 200 * $quantity;
            $description .= " - Comforter x$quantity";
        }
    }

    if($service == "Self Service") {
        $selected_services = $_POST['self_service'] ?? [];
        if(in_array("Wash", $selected_services)) {
            $total_price += 60;
        }
        if(in_array("Dry", $selected_services)) {
            $total_price += 65;
        }
        $description .= " (" . implode(", ", $selected_services) . ")";
    }

    $escapedDescription = $conn->real_escape_string($description);
    $dueDateSql = $due_date ? "'" . $conn->real_escape_string($due_date) . "'" : "NULL";

    $conn->query("
        INSERT INTO orders (user_id, order_description, total_price, status, payment_status, due_date)
        VALUES (
            $user_id,
            '$escapedDescription',
            '$total_price',
            'Placed',
            'Pending',
            $dueDateSql
        )
    ");

    header("Location: customer_dashboard.php");
    exit();
}

syncOrderNotifications($conn, $user_id);

$latestNotifications = fetchNotifications($conn, $user_id, 'all', 5);
$unreadCount = getUnreadNotificationCount($conn, $user_id);

// ===== SECTION: Page Data and HTML Output =====
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>Customer Dashboard</title>
<link rel="stylesheet" href="assets/css/dashboard.css">
</head>

<body class="customer-portal page-dashboard">

<div class="container">

    <!-- SIDEBAR -->
    <div class="sidebar">
        <div class="logo">
            <img src="assets/images/logo.png">
        </div>

        <div class="menu">
            <div class="menu-item active" onclick="window.location.href='customer_dashboard.php'">Dashboard</div>
            <div class="menu-item" onclick="window.location.href='my_orders.php'">My Orders</div>
            <div class="menu-item" onclick="window.location.href='notifications.php'">Notifications</div>
            <div class="menu-item" onclick="window.location.href='feedback.php'">Feedback</div>
            <div class="menu-item" onclick="window.location.href='my_profile.php'">My Profile</div>
        </div>

        <div class="logout" onclick="window.location.href='logout.php'">Log Out</div>
    </div>

    <!-- MAIN -->
    <div class="main">

        <!-- TOP -->
        <div class="top top-with-tools">
            <div>
                <h1>Welcome, <?php echo htmlspecialchars((string) $user['name']); ?>!</h1>
                <p>Manage your laundry orders easily.</p>
            </div>

            <div class="top-tools">
                <form method="GET" class="top-search">
                    <input
                        type="text"
                        name="search"
                        value="<?php echo htmlspecialchars($dashboardSearch); ?>"
                        placeholder="Search by Order ID or service"
                    >
                    <div class="top-search-actions">
                        <button type="submit" class="secondary-btn">Search</button>
                        <?php if($dashboardSearch !== ''): ?>
                            <a href="customer_dashboard.php" class="secondary-btn">Clear</a>
                        <?php endif; ?>
                    </div>
                </form>
            </div>
        </div>

        <!-- ACTION -->
        <div class="action">
            <div class="line"></div>
            <form method="POST">
                <button type="button" class="order-btn" onclick="openOrderPopup()">📄 Place Order</button>
            </form>
            <div class="line"></div>
        </div>

        <!-- CONTENT -->
        <div class="content">

            <!-- LEFT -->
            <div class="card large">
                <div class="section-head">
                    <h3>Current Orders</h3>
                    <?php if(count($currentOrders) > 3 && $dashboardSearch === ''): ?>
                        <button type="button" class="see-all-btn" id="toggleCurrentOrders">
                            See all orders
                        </button>
                    <?php endif; ?>
                </div>

                <?php if(count($currentOrders) > 0): ?>
                <p class="section-copy">
                    <?php echo $dashboardSearch !== '' ? 'Showing active orders that match your search.' : 'Your latest active orders stay pinned here. Open the full list only when you need more detail.'; ?>
                </p>
                <div class="orders-list <?php echo count($currentOrders) > 3 && $dashboardSearch === '' ? 'collapsed' : ''; ?>" id="currentOrdersList">

    <?php foreach($currentOrders as $order): 
        
        $statusClass = "progress";
        $paymentMethod = getOrderPaymentMethod($order);
        $displayDescription = stripPaymentMethodFromDescription($order['order_description']);
        $paymentBadgeClass = strcasecmp($order['payment_status'], 'Paid') === 0 ? 'done' : 'unpaid';

        if($order['status'] == "Placed") $statusClass = "unpaid";
        if($order['status'] == "Ready") $statusClass = "progress";
        if($order['status'] == "Completed") $statusClass = "done";
    ?>

                <div class="order-box">
                    <div class="order-main">
                        <p><?php echo htmlspecialchars($displayDescription); ?></p>
                        <span class="order-meta">
                            Order #<?php echo (int)$order['order_id']; ?>
                            <?php if(!empty($order['due_date'])): ?>
                                • Due <?php echo date("M d, Y h:i A", strtotime($order['due_date'])); ?>
                            <?php endif; ?>
                            | Payment via <?php echo htmlspecialchars($paymentMethod); ?>
                        </span>
                    </div>

                    <div class="status">
                        <span class="badge <?php echo $statusClass; ?>">
                            <?php echo htmlspecialchars($order['status']); ?>
                        </span>

                        <span class="badge <?php echo $paymentBadgeClass; ?>">
                            <?php echo htmlspecialchars($order['payment_status']); ?>
                        </span>
                    </div>

                    <button
                        type="button"
                        class="track-btn"
                        data-track-order
                        data-order-id="<?php echo (int)$order['order_id']; ?>"
                        data-order-description="<?php echo htmlspecialchars($displayDescription, ENT_QUOTES); ?>"
                        data-order-status="<?php echo htmlspecialchars($order['status'], ENT_QUOTES); ?>"
                        data-payment-status="<?php echo htmlspecialchars($order['payment_status'], ENT_QUOTES); ?>"
                        data-payment-method="<?php echo htmlspecialchars($paymentMethod, ENT_QUOTES); ?>"
                        data-due-date="<?php echo !empty($order['due_date']) ? htmlspecialchars(date('M d, Y h:i A', strtotime($order['due_date'])), ENT_QUOTES) : 'Not scheduled yet'; ?>"
                    >
                        Track Order
                    </button>

                </div>

                <?php endforeach; ?>
                </div>

            <?php else: ?>
                <div class="empty-state">
                    <h4><?php echo $dashboardSearch !== '' ? 'No matching active orders' : 'No current orders'; ?></h4>
                    <p><?php echo $dashboardSearch !== '' ? 'Try a different order ID or service name.' : 'Your active laundry requests will appear here after you place a new order.'; ?></p>
                </div>
            <?php endif; ?>

            </div>

            <!-- RIGHT -->
            <div class="right">

                <div class="card">
                    <h3>Notifications</h3>

                    <div class="mini-feed">
                        <?php if(count($latestNotifications) > 0): ?>
                            <?php foreach($latestNotifications as $notification): ?>
                                <div class="mini-feed-item<?php echo empty($notification['is_read']) ? ' unread' : ''; ?>">
                                    <strong><?php echo htmlspecialchars((string)$notification['title']); ?></strong>
                                    <p><?php echo htmlspecialchars((string)$notification['message']); ?></p>
                                    <span>
                                        <?php echo htmlspecialchars(formatPortalDate($notification['created_at'] ?? null, 'Just now')); ?>
                                        <?php if(empty($notification['is_read'])): ?>
                                            · Unread
                                        <?php endif; ?>
                                    </span>
                                </div>
                            <?php endforeach; ?>
                        <?php else: ?>
                            <div class="empty-state compact">
                                <p>No notifications yet.</p>
                            </div>
                        <?php endif; ?>
                    </div>
                </div>

            </div>

        </div>

    </div>

</div>

<?php if(count($currentOrders) > 3 && $dashboardSearch === ''): ?>
<div class="orders-modal" id="allOrdersModal" aria-hidden="true">
    <div class="orders-modal-dialog">
        <div class="orders-modal-head">
            <div>
                <h3>All Current Orders</h3>
                <p>Review every active order without stretching the dashboard layout.</p>
            </div>
            <button type="button" class="modal-close-btn" id="closeAllOrdersModal" aria-label="Close current orders list">&times;</button>
        </div>

        <div class="orders-modal-list">
            <?php foreach($currentOrders as $order): 
                $statusClass = "progress";
                $paymentMethod = getOrderPaymentMethod($order);
                $displayDescription = stripPaymentMethodFromDescription($order['order_description']);
                $paymentBadgeClass = strcasecmp($order['payment_status'], 'Paid') === 0 ? 'done' : 'unpaid';

                if($order['status'] == "Placed") $statusClass = "unpaid";
                if($order['status'] == "Ready") $statusClass = "progress";
                if($order['status'] == "Completed") $statusClass = "done";
            ?>
                <div class="order-box modal-order-box">
                    <div class="order-main">
                        <p><?php echo htmlspecialchars($displayDescription); ?></p>
                        <span class="order-meta">
                            Order #<?php echo (int)$order['order_id']; ?>
                            <?php if(!empty($order['due_date'])): ?>
                                • Due <?php echo date("M d, Y h:i A", strtotime($order['due_date'])); ?>
                            <?php endif; ?>
                        </span>
                    </div>

                    <div class="status">
                        <span class="badge <?php echo $statusClass; ?>">
                            <?php echo htmlspecialchars($order['status']); ?>
                        </span>

                        <span class="badge <?php echo $paymentBadgeClass; ?>">
                            <?php echo htmlspecialchars($order['payment_status']); ?>
                        </span>
                    </div>

                    <button
                        type="button"
                        class="track-btn"
                        data-track-order
                        data-order-id="<?php echo (int)$order['order_id']; ?>"
                        data-order-description="<?php echo htmlspecialchars($displayDescription, ENT_QUOTES); ?>"
                        data-order-status="<?php echo htmlspecialchars($order['status'], ENT_QUOTES); ?>"
                        data-payment-status="<?php echo htmlspecialchars($order['payment_status'], ENT_QUOTES); ?>"
                        data-payment-method="<?php echo htmlspecialchars($paymentMethod, ENT_QUOTES); ?>"
                        data-due-date="<?php echo !empty($order['due_date']) ? htmlspecialchars(date('M d, Y h:i A', strtotime($order['due_date'])), ENT_QUOTES) : 'Not scheduled yet'; ?>"
                    >
                        Track Order
                    </button>

                </div>
            <?php endforeach; ?>
        </div>
    </div>
</div>
<?php endif; ?>

<div id="trackOrderModal" class="popup" aria-hidden="true">
    <div class="popup-content pos track-popup-content">
        <div class="order-form-head">
            <div>
                <h3>Track Order</h3>
                <p>Review the current status and next step for this laundry request.</p>
            </div>
            <button type="button" class="modal-close-btn" id="closeTrackOrderModal" aria-label="Close track order modal">&times;</button>
        </div>

        <div class="track-order-summary">
            <div>
                <span class="panel-label">Order</span>
                <h4 id="trackOrderTitle">Order #</h4>
                <p id="trackOrderDescription">Order details</p>
            </div>

            <div class="track-order-badges">
                <span class="badge progress" id="trackOrderStatusBadge">Status</span>
                <span class="badge unpaid" id="trackOrderPaymentBadge">Payment</span>
            </div>
        </div>

        <div class="track-order-details">
            <div class="track-detail-card">
                <span class="panel-label">Expected Pickup</span>
                <p id="trackOrderDueDate">Not scheduled yet</p>
            </div>

            <div class="track-detail-card">
                <span class="panel-label">Payment Method</span>
                <p id="trackOrderPaymentMethod">Cash</p>
            </div>

            <div class="track-detail-card">
                <span class="panel-label">Current Update</span>
                <p id="trackOrderStatusMessage">Waiting for status update.</p>
            </div>
        </div>

        <div class="track-timeline" id="trackOrderTimeline">
            <div class="track-step" data-step="placed">
                <span class="track-step-dot"></span>
                <div>
                    <strong>Order Placed</strong>
                    <p>Your laundry request was received and queued.</p>
                </div>
            </div>

            <div class="track-step" data-step="processing">
                <span class="track-step-dot"></span>
                <div>
                    <strong>In Cleaning</strong>
                    <p>The shop is preparing or cleaning your items.</p>
                </div>
            </div>

            <div class="track-step" data-step="ready">
                <span class="track-step-dot"></span>
                <div>
                    <strong>Ready for Pickup</strong>
                    <p>Your order is ready for collection or handoff.</p>
                </div>
            </div>
        </div>
    </div>
</div>

<!-- ORDER POPUP -->
<div id="orderPopup" class="popup" aria-hidden="true">
    <div class="popup-content pos">
        <div class="order-form-head">
            <div>
                <h3>Place Order</h3>
                <p>Build your laundry request in the same clean layout as your orders list.</p>
            </div>
            <button type="button" class="modal-close-btn" onclick="closeOrderPopup()" aria-label="Close place order form">&times;</button>
        </div>

        <form method="POST" id="orderForm">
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

        <!-- FULL SERVICE OPTIONS -->
        <div id="fullServiceOptions" class="service-panel" style="display:none;">

            <div class="order-form-section">
            <label for="category">Category</label>
            <select name="category" id="category" class="form-input">
                <option value="Regular Clothes">Regular Clothes (&#8369;190 up to 8kg, +&#8369;50 up to 9kg, then +&#8369;190 every additional 8kg)</option>
                <option value="Bedsheet">Bedsheet/Towel (&#8369;190 / 6kg)</option>
                <option value="Comforter">Comforter</option>
            </select>
            </div>

            <div class="order-form-grid compact">
            <div class="order-form-section">
                <label for="kg">Weight</label>
            <input type="number" name="kg" id="kg" 
                    placeholder="Enter weight in kg" 
                    class="form-input"
                    min="1" step="0.1">
                <span class="field-help">Required for regular clothes and bedsheet loads.</span>
            </div>

            <div id="quantityField" class="order-form-section" style="display:none;">
                <label for="quantity">Quantity</label>
                <input type="number" name="quantity" id="quantity" placeholder="Comforter quantity" class="form-input" min="1">
                <span class="field-help">Only used when the selected category is comforter.</span>
            </div>
            </div>

        </div>

        <!-- SELF SERVICE -->
        <div id="selfServiceOptions" class="service-panel" style="display:none;">
            <p class="panel-label">Self Service Options</p>
            <label><input type="checkbox" name="self_service[]" value="Wash" data-price="60"> Wash ₱60</label>
            <label><input type="checkbox" name="self_service[]" value="Dry" data-price="65"> Dry ₱65</label>
        </div>

        <!-- RECEIPT -->
        <div class="receipt">
            <div>
                <span class="panel-label">Order Summary</span>
                <p id="breakdown">No items yet</p>
            </div>
            <h2 id="total">₱0.00</h2>
        </div>

        <input type="hidden" name="total_price" id="total_price">

        <button type="submit" name="place_order" class="form-btn">
            Submit Order
        </button>

        </form>
    </div>
</div>

<script>
function openOrderPopup() {
    const orderPopupEl = document.getElementById("orderPopup");
    orderPopupEl.classList.add("open");
    orderPopupEl.setAttribute("aria-hidden", "false");
    document.body.classList.add("modal-open");
}

function closeOrderPopup() {
    const orderPopupEl = document.getElementById("orderPopup");
    orderPopupEl.classList.remove("open");
    orderPopupEl.setAttribute("aria-hidden", "true");
    document.body.classList.remove("modal-open");
}

let selectedService = "";
let pricePerKg = 0;

const servicePrices = {
    "Full Service": 190,
    "Wash Only": 60,
    "Dry Only": 65
};

const serviceEl = document.getElementById("service");
const categoryEl = document.getElementById("category");
const kgEl = document.getElementById("kg");
const qtyEl = document.getElementById("quantity");
const quantityFieldEl = document.getElementById("quantityField");

function syncFullServiceFields() {
    const isComforter = categoryEl.value === "Comforter";
    quantityFieldEl.style.display = isComforter ? "block" : "none";

    if(!isComforter) {
        qtyEl.value = "";
    }
}

serviceEl.addEventListener("change", () => {

    document.getElementById("fullServiceOptions").style.display = "none";
    document.getElementById("selfServiceOptions").style.display = "none";

    if(serviceEl.value === "Full Service") {
        document.getElementById("fullServiceOptions").style.display = "block";
        syncFullServiceFields();
    }

    if(serviceEl.value === "Self Service") {
        document.getElementById("selfServiceOptions").style.display = "block";
    }

    calculateTotal();
});

[categoryEl, kgEl, qtyEl].forEach(el => {
    el.addEventListener("input", calculateTotal);
});

categoryEl.addEventListener("change", () => {
    syncFullServiceFields();
    calculateTotal();
});

document.querySelectorAll("#selfServiceOptions input").forEach(el => {
    el.addEventListener("change", calculateTotal);
});

const submitBtn = document.querySelector('button[name="place_order"]');

function validateForm() {
    let total = parseFloat(document.getElementById("total_price").value) || 0;

    if(total <= 0) {
        submitBtn.disabled = true;
        submitBtn.style.opacity = "0.5";
    } else {
        submitBtn.disabled = false;
        submitBtn.style.opacity = "1";
    }
}



function calculateTotal() {

    let service = serviceEl.value;
    let total = 0;
    let breakdown = "";
    if(service === "Full Service") {

        let category = categoryEl.value;
        let kg = parseFloat(kgEl.value) || 0;
        let qty = parseInt(qtyEl.value) || 0;

        if(category === "Regular Clothes") {
            if(kg > 9) {
                total = 240 + (Math.ceil((kg - 9) / 8) * 190);
                breakdown = "Regular Clothes (>9kg, +PHP 190 every additional 8kg)";
            } else if(kg > 8) {
                total = 240;
                breakdown = "Regular Clothes (>8kg up to 9kg)";
            } else if(kg > 0) {
                total = 190;
                breakdown = "Regular Clothes (up to 8kg)";
            } else {
                total = 0;
                breakdown = "Regular Clothes";
            }
        }

        if(category === "Bedsheet") {
            total = 190;
            breakdown = "Bedsheet (max 6kg)";
        }

        if(category === "Comforter") {

            let price = 200; // default single

            total = price * qty;
            breakdown = qty > 0 ? "Comforter x" + qty : "Comforter";
        }
    }

    if(service === "Self Service") {

        breakdown = "Self Service: ";
        document.querySelectorAll("#selfServiceOptions input:checked").forEach(el => {
            total += parseFloat(el.dataset.price);
            breakdown += el.value + " ";
        });
    }

    document.getElementById("breakdown").innerText = breakdown;
    document.getElementById("total").innerText = "₱" + total.toFixed(2);
    document.getElementById("total").innerText = "P" + total.toFixed(2);
    document.getElementById("total_price").value = total;

    validateForm();
}

syncFullServiceFields();
calculateTotal();

const orderPopupEl = document.getElementById("orderPopup");

if(orderPopupEl) {
    orderPopupEl.addEventListener("click", (event) => {
        if(event.target === orderPopupEl) {
            closeOrderPopup();
        }
    });

    document.addEventListener("keydown", (event) => {
        if(event.key === "Escape" && orderPopupEl.classList.contains("open")) {
            closeOrderPopup();
        }
    });
}

const toggleCurrentOrdersEl = document.getElementById("toggleCurrentOrders");
const allOrdersModalEl = document.getElementById("allOrdersModal");
const closeAllOrdersModalEl = document.getElementById("closeAllOrdersModal");
const trackOrderModalEl = document.getElementById("trackOrderModal");
const closeTrackOrderModalEl = document.getElementById("closeTrackOrderModal");
const trackOrderButtons = document.querySelectorAll("[data-track-order]");
const trackOrderTitleEl = document.getElementById("trackOrderTitle");
const trackOrderDescriptionEl = document.getElementById("trackOrderDescription");
const trackOrderStatusBadgeEl = document.getElementById("trackOrderStatusBadge");
const trackOrderPaymentBadgeEl = document.getElementById("trackOrderPaymentBadge");
const trackOrderPaymentMethodEl = document.getElementById("trackOrderPaymentMethod");
const trackOrderDueDateEl = document.getElementById("trackOrderDueDate");
const trackOrderStatusMessageEl = document.getElementById("trackOrderStatusMessage");
const trackOrderTimelineSteps = document.querySelectorAll("#trackOrderTimeline .track-step");

function getStatusBadgeClass(status) {
    if(status === "Placed") return "unpaid";
    if(status === "Ready") return "progress";
    if(status === "Completed") return "done";
    return "progress";
}

function getStatusMessage(status, dueDate) {
    if(status === "Placed") {
        return dueDate === "Not scheduled yet"
            ? "Your order is queued. The shop will update the pickup schedule soon."
            : "Your order is queued and waiting for processing before " + dueDate + ".";
    }

    if(status === "Ready") {
        return "Your laundry is ready. You can prepare for pickup now.";
    }

    if(status === "Completed") {
        return "This order has been completed.";
    }

    return "Your order is currently being processed.";
}

function updateTrackTimeline(status) {
    let currentStep = "processing";

    if(status === "Placed") currentStep = "placed";
    if(status === "Ready") currentStep = "ready";
    if(status === "Completed") currentStep = "ready";

    const stepOrder = ["placed", "processing", "ready"];
    const activeIndex = stepOrder.indexOf(currentStep);

    trackOrderTimelineSteps.forEach((stepEl) => {
        const stepIndex = stepOrder.indexOf(stepEl.dataset.step);
        stepEl.classList.remove("is-complete", "is-current");

        if(stepIndex < activeIndex) {
            stepEl.classList.add("is-complete");
        } else if(stepIndex === activeIndex) {
            stepEl.classList.add("is-current");
        }
    });
}

function openTrackOrderModal(buttonEl) {
    const orderId = buttonEl.dataset.orderId || "";
    const description = buttonEl.dataset.orderDescription || "Order details unavailable";
    const status = buttonEl.dataset.orderStatus || "Processing";
    const paymentStatus = buttonEl.dataset.paymentStatus || "Pending";
    const paymentMethod = buttonEl.dataset.paymentMethod || "Cash";
    const dueDate = buttonEl.dataset.dueDate || "Not scheduled yet";

    if(allOrdersModalEl && allOrdersModalEl.classList.contains("open")) {
        closeAllOrdersModal();
    }

    trackOrderTitleEl.textContent = "Order #" + orderId;
    trackOrderDescriptionEl.textContent = description;
    trackOrderPaymentMethodEl.textContent = paymentMethod;
    trackOrderDueDateEl.textContent = dueDate;
    trackOrderStatusMessageEl.textContent = getStatusMessage(status, dueDate);

    trackOrderStatusBadgeEl.textContent = status;
    trackOrderStatusBadgeEl.className = "badge " + getStatusBadgeClass(status);

    trackOrderPaymentBadgeEl.textContent = paymentStatus;
    trackOrderPaymentBadgeEl.className = "badge " + (paymentStatus === "Paid" ? "done" : "unpaid");

    updateTrackTimeline(status);

    trackOrderModalEl.classList.add("open");
    trackOrderModalEl.setAttribute("aria-hidden", "false");
    document.body.classList.add("modal-open");
}

function closeTrackOrderModal() {
    trackOrderModalEl.classList.remove("open");
    trackOrderModalEl.setAttribute("aria-hidden", "true");
    document.body.classList.remove("modal-open");
}

if(toggleCurrentOrdersEl && allOrdersModalEl && closeAllOrdersModalEl) {
    toggleCurrentOrdersEl.addEventListener("click", () => {
        allOrdersModalEl.classList.add("open");
        allOrdersModalEl.setAttribute("aria-hidden", "false");
        document.body.classList.add("modal-open");
    });

    closeAllOrdersModalEl.addEventListener("click", closeAllOrdersModal);

    allOrdersModalEl.addEventListener("click", (event) => {
        if(event.target === allOrdersModalEl) {
            closeAllOrdersModal();
        }
    });

    document.addEventListener("keydown", (event) => {
        if(event.key === "Escape" && allOrdersModalEl.classList.contains("open")) {
            closeAllOrdersModal();
        }
    });
}

function closeAllOrdersModal() {
    allOrdersModalEl.classList.remove("open");
    allOrdersModalEl.setAttribute("aria-hidden", "true");
    document.body.classList.remove("modal-open");
}

trackOrderButtons.forEach((buttonEl) => {
    buttonEl.addEventListener("click", () => {
        openTrackOrderModal(buttonEl);
    });
});

if(trackOrderModalEl && closeTrackOrderModalEl) {
    closeTrackOrderModalEl.addEventListener("click", closeTrackOrderModal);

    trackOrderModalEl.addEventListener("click", (event) => {
        if(event.target === trackOrderModalEl) {
            closeTrackOrderModal();
        }
    });

    document.addEventListener("keydown", (event) => {
        if(event.key === "Escape" && trackOrderModalEl.classList.contains("open")) {
            closeTrackOrderModal();
        }
    });
}

document.getElementById("orderForm").addEventListener("submit", function(e){
    let total = parseFloat(document.getElementById("total_price").value) || 0;

    if(total <= 0){
        e.preventDefault();
        alert("Please complete your order before submitting.");
    }
});
</script>

</body>
</html>
