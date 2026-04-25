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

syncOrderNotifications($conn, $userId);

$feedbackOwnerColumn = resolveOwnerColumn($conn, 'feedback') ?? 'customer_id';

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'save_feedback') {
    $orderId = (int) ($_POST['order_id'] ?? 0);
    $rating = (int) ($_POST['rating'] ?? 0);
    $comment = trim((string) ($_POST['comment'] ?? ''));

    $orderResult = $conn->query(
        "SELECT order_id
         FROM orders
         WHERE order_id = {$orderId}
           AND user_id = {$userId}
           AND status = 'Completed'
         LIMIT 1"
    );
    $order = $orderResult instanceof mysqli_result ? $orderResult->fetch_assoc() : null;

    if (!$order) {
        $_SESSION['portal_flash'] = ['type' => 'error', 'message' => 'Feedback is available for completed orders only.'];
        header('Location: feedback.php');
        exit();
    }

    if ($rating < 1 || $rating > 5) {
        $_SESSION['portal_flash'] = ['type' => 'error', 'message' => 'Rating must be between 1 and 5 stars.'];
        header('Location: feedback.php');
        exit();
    }

    if ($comment === '') {
        $_SESSION['portal_flash'] = ['type' => 'error', 'message' => 'Comment must not be empty.'];
        header('Location: feedback.php');
        exit();
    }

    $escapedComment = $conn->real_escape_string($comment);

    $conn->query(
        "INSERT INTO feedback ({$feedbackOwnerColumn}, order_id, rating, comment)
         VALUES ({$userId}, {$orderId}, {$rating}, '{$escapedComment}')
         ON DUPLICATE KEY UPDATE
            rating = VALUES(rating),
            comment = VALUES(comment),
            updated_at = CURRENT_TIMESTAMP"
    );

    $_SESSION['portal_flash'] = ['type' => 'success', 'message' => 'Feedback saved successfully.'];
    header('Location: feedback.php');
    exit();
}

$userResult = $conn->query("SELECT * FROM users WHERE user_id = {$userId} LIMIT 1");
$user = $userResult instanceof mysqli_result ? $userResult->fetch_assoc() : null;

$completedOrdersResult = $conn->query(
    "SELECT
        o.*,
        f.feedback_id,
        f.rating,
        f.comment,
        f.created_at AS feedback_created_at,
        f.updated_at AS feedback_updated_at
     FROM orders o
     LEFT JOIN feedback f
       ON f.order_id = o.order_id
      AND f.{$feedbackOwnerColumn} = {$userId}
     WHERE o.user_id = {$userId}
       AND o.status = 'Completed'
     ORDER BY COALESCE(o.order_date, o.due_date) DESC, o.order_id DESC"
);
$completedOrders = $completedOrdersResult instanceof mysqli_result ? $completedOrdersResult->fetch_all(MYSQLI_ASSOC) : [];

$userFeedbackHistory = array_values(array_filter($completedOrders, static function (array $order): bool {
    return isset($order['rating']) && $order['rating'] !== null;
}));

$systemSummaryResult = $conn->query(
    "SELECT
        COUNT(*) AS total_feedback,
        COALESCE(AVG(rating), 0) AS average_rating,
        SUM(CASE WHEN rating <= 2 THEN 1 ELSE 0 END) AS low_ratings
     FROM feedback"
);
$systemSummary = $systemSummaryResult instanceof mysqli_result ? $systemSummaryResult->fetch_assoc() : [];

$latestNotifications = fetchNotifications($conn, $userId, 'all', 5);
$unreadCount = getUnreadNotificationCount($conn, $userId);
// ===== SECTION: Page Data and HTML Output =====
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Feedback</title>
    <link rel="stylesheet" href="assets/css/dashboard.css">
</head>
<body class="customer-portal page-feedback">
<div class="container">
    <div class="sidebar">
        <div class="logo">
            <img src="assets/images/logo.png" alt="Sure Clean Laundry Hub">
        </div>

        <div class="menu">
            <div class="menu-item" onclick="window.location.href='customer_dashboard.php'">Dashboard</div>
            <div class="menu-item" onclick="window.location.href='my_orders.php'">My Orders</div>
            <div class="menu-item" onclick="window.location.href='notifications.php'">Notifications</div>
            <div class="menu-item active" onclick="window.location.href='feedback.php'">Feedback</div>
            <div class="menu-item" onclick="window.location.href='my_profile.php'">My Profile</div>
        </div>

        <div class="logout" onclick="window.location.href='logout.php'">Log Out</div>
    </div>

    <div class="main">
        <div class="top top-with-tools">
            <div>
                <h1>Feedback</h1>
                <p>Rate completed orders, update past comments, and review your feedback history.</p>
            </div>

            <div class="top-tools">
                <div class="notif-dropdown">
                    <button type="button" class="notif-trigger" id="notifDropdownTrigger">
                        Notifications
                        <span class="notif-pill"><?php echo $unreadCount; ?></span>
                    </button>

                    <div class="notif-dropdown-menu" id="notifDropdownMenu">
                        <div class="notif-dropdown-head">
                            <div>
                                <strong>Recent Updates</strong>
                                <p><?php echo $unreadCount; ?> unread notifications</p>
                            </div>
                            <a href="notifications.php">View all</a>
                        </div>

                        <div class="notif-dropdown-list">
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
                <span>Average Rating</span>
                <strong><?php echo number_format((float) ($systemSummary['average_rating'] ?? 0), 1); ?>/5</strong>
                <p>Overall system score from all feedback records.</p>
            </div>

            <div class="stat-card">
                <span>Your Reviews</span>
                <strong><?php echo count($userFeedbackHistory); ?></strong>
                <p>Completed orders with submitted feedback.</p>
            </div>

            <div class="stat-card">
                <span>Completed Orders</span>
                <strong><?php echo count($completedOrders); ?></strong>
                <p>Orders eligible for feedback submission.</p>
            </div>

            <div class="stat-card">
                <span>Low Ratings</span>
                <strong><?php echo (int) ($systemSummary['low_ratings'] ?? 0); ?></strong>
                <p>Ratings of 1 or 2 stars across the system.</p>
            </div>
        </div>

        <div class="content module-layout">
            <div class="card large">
                <div class="section-head">
                    <div>
                        <h3>Completed Orders</h3>
                        <p class="section-copy">Each completed order can have one feedback record, and you can update it later.</p>
                    </div>
                </div>

                <?php if ($completedOrders): ?>
                    <div class="module-list">
                        <?php foreach ($completedOrders as $order): ?>
                            <?php
                            $summary = parseOrderSummary((string) $order['order_description']);
                            $isLowRating = isset($order['rating']) && (int) $order['rating'] <= 2;
                            $ratingValue = isset($order['rating']) ? (int) $order['rating'] : 0;
                            ?>
                            <div class="module-record feedback-record<?php echo $isLowRating ? ' low-rating' : ''; ?>">
                                <div class="module-record-head">
                                    <div>
                                        <span class="panel-label">Order #<?php echo (int) $order['order_id']; ?></span>
                                        <h4><?php echo htmlspecialchars($summary['service_type']); ?></h4>
                                        <p><?php echo htmlspecialchars($summary['description']); ?></p>
                                    </div>

                                    <div class="status status-stack">
                                        <span class="badge done">Completed</span>
                                        <?php if ($ratingValue > 0): ?>
                                            <span class="badge <?php echo $isLowRating ? 'cancelled' : 'progress'; ?>">
                                                <?php echo $ratingValue; ?> Star<?php echo $ratingValue > 1 ? 's' : ''; ?>
                                            </span>
                                        <?php else: ?>
                                            <span class="badge unpaid">No Feedback Yet</span>
                                        <?php endif; ?>
                                    </div>
                                </div>

                                <div class="detail-grid">
                                    <div class="detail-chip">
                                        <span>Completion Date</span>
                                        <strong><?php echo htmlspecialchars(formatPortalDate($order['due_date'] ?? null, 'Not available')); ?></strong>
                                    </div>
                                    <div class="detail-chip">
                                        <span>Total Amount</span>
                                        <strong><?php echo htmlspecialchars(formatPortalMoney($order['total_price'] ?? 0)); ?></strong>
                                    </div>
                                    <div class="detail-chip">
                                        <span>Weight</span>
                                        <strong><?php echo htmlspecialchars($summary['weight_display']); ?></strong>
                                    </div>
                                    <div class="detail-chip">
                                        <span>Feedback Status</span>
                                        <strong><?php echo $ratingValue > 0 ? 'Submitted' : 'Pending'; ?></strong>
                                    </div>
                                </div>

                                <?php if ($ratingValue > 0): ?>
                                    <div class="feedback-preview<?php echo $isLowRating ? ' low-rating' : ''; ?>">
                                        <div class="star-row static-stars" aria-label="Rating">
                                            <?php for ($star = 1; $star <= 5; $star++): ?>
                                                <span class="<?php echo $star <= $ratingValue ? 'filled' : ''; ?>">&#9733;</span>
                                            <?php endfor; ?>
                                        </div>
                                        <p><?php echo htmlspecialchars((string) $order['comment']); ?></p>
                                    </div>
                                <?php endif; ?>

                                <div class="record-actions">
                                    <button
                                        type="button"
                                        class="track-btn"
                                        data-feedback-button
                                        data-order-id="<?php echo (int) $order['order_id']; ?>"
                                        data-order-label="Order #<?php echo (int) $order['order_id']; ?>"
                                        data-service-type="<?php echo htmlspecialchars($summary['service_type'], ENT_QUOTES); ?>"
                                        data-rating="<?php echo $ratingValue; ?>"
                                        data-comment="<?php echo htmlspecialchars((string) ($order['comment'] ?? ''), ENT_QUOTES); ?>"
                                    >
                                        <?php echo $ratingValue > 0 ? 'Edit Feedback' : 'Write Feedback'; ?>
                                    </button>
                                </div>
                            </div>
                        <?php endforeach; ?>
                    </div>
                <?php else: ?>
                    <div class="empty-state">
                        <h4>No completed orders yet</h4>
                        <p>Feedback becomes available once one of your orders is marked as completed.</p>
                    </div>
                <?php endif; ?>
            </div>

            <div class="right">
                <div class="card">
                    <h3>Your Feedback History</h3>
                    <div class="mini-feed">
                        <?php if ($userFeedbackHistory): ?>
                            <?php foreach ($userFeedbackHistory as $entry): ?>
                                <?php $ratingValue = (int) ($entry['rating'] ?? 0); ?>
                                <div class="mini-feed-item<?php echo $ratingValue <= 2 ? ' low-rating' : ''; ?>">
                                    <strong>Order #<?php echo (int) $entry['order_id']; ?></strong>
                                    <p><?php echo htmlspecialchars((string) $entry['comment']); ?></p>
                                    <span><?php echo $ratingValue; ?> star<?php echo $ratingValue > 1 ? 's' : ''; ?> • <?php echo htmlspecialchars(formatPortalDate($entry['feedback_updated_at'] ?? $entry['feedback_created_at'] ?? null, 'Recently')); ?></span>
                                </div>
                            <?php endforeach; ?>
                        <?php else: ?>
                            <div class="empty-state compact">
                                <p>Your submitted feedback will appear here.</p>
                            </div>
                        <?php endif; ?>
                    </div>
                </div>

                <div class="card">
                    <h3>Feedback Rules</h3>
                    <div class="module-note-list">
                        <div class="module-note">
                            <strong>Completed orders only</strong>
                            <p>The form is limited to orders already marked as completed.</p>
                        </div>
                        <div class="module-note">
                            <strong>Valid rating</strong>
                            <p>Ratings must stay between 1 and 5 stars.</p>
                        </div>
                        <div class="module-note">
                            <strong>Required comment</strong>
                            <p>Each submission needs a comment so the record remains meaningful.</p>
                        </div>
                    </div>
                </div>
            </div>
        </div>
    </div>
</div>

<div class="popup" id="feedbackModal" aria-hidden="true">
    <div class="popup-content pos module-modal">
        <div class="order-form-head">
            <div>
                <h3 id="feedbackModalTitle">Submit Feedback</h3>
                <p>Tell the shop how the completed order turned out.</p>
            </div>
            <button type="button" class="modal-close-btn" id="closeFeedbackModal" aria-label="Close feedback form">&times;</button>
        </div>

        <form method="POST" id="feedbackForm" class="feedback-form">
            <input type="hidden" name="action" value="save_feedback">
            <input type="hidden" name="order_id" id="feedbackOrderId">

            <div class="service-panel">
                <span class="panel-label" id="feedbackOrderLabel">Order</span>
                <h4 id="feedbackServiceType">Laundry Service</h4>
            </div>

            <div class="star-input-group" role="radiogroup" aria-label="Feedback rating">
                <input type="radio" id="rating5" name="rating" value="5" required>
                <label for="rating5">&#9733;</label>
                <input type="radio" id="rating4" name="rating" value="4">
                <label for="rating4">&#9733;</label>
                <input type="radio" id="rating3" name="rating" value="3">
                <label for="rating3">&#9733;</label>
                <input type="radio" id="rating2" name="rating" value="2">
                <label for="rating2">&#9733;</label>
                <input type="radio" id="rating1" name="rating" value="1">
                <label for="rating1">&#9733;</label>
            </div>

            <div class="order-form-section">
                <label for="feedbackComment">Comment</label>
                <textarea name="comment" id="feedbackComment" class="form-input textarea-input" placeholder="Share what went well or what needs improvement." required></textarea>
            </div>

            <button type="submit" class="form-btn">Save Feedback</button>
        </form>
    </div>
</div>

<script>
const notifTrigger = document.getElementById('notifDropdownTrigger');
const notifMenu = document.getElementById('notifDropdownMenu');
const feedbackModal = document.getElementById('feedbackModal');
const closeFeedbackModal = document.getElementById('closeFeedbackModal');
const feedbackButtons = document.querySelectorAll('[data-feedback-button]');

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

function openFeedbackModal(button) {
    document.getElementById('feedbackOrderId').value = button.dataset.orderId || '';
    document.getElementById('feedbackOrderLabel').textContent = button.dataset.orderLabel || 'Order';
    document.getElementById('feedbackServiceType').textContent = button.dataset.serviceType || 'Laundry Service';
    document.getElementById('feedbackModalTitle').textContent = (button.dataset.rating && button.dataset.rating !== '0') ? 'Update Feedback' : 'Submit Feedback';
    document.getElementById('feedbackComment').value = button.dataset.comment || '';

    document.querySelectorAll('.star-input-group input').forEach((input) => {
        input.checked = input.value === (button.dataset.rating || '');
    });

    feedbackModal.classList.add('open');
    feedbackModal.setAttribute('aria-hidden', 'false');
    document.body.classList.add('modal-open');
}

function closeFeedbackForm() {
    feedbackModal.classList.remove('open');
    feedbackModal.setAttribute('aria-hidden', 'true');
    document.body.classList.remove('modal-open');
}

feedbackButtons.forEach((button) => {
    button.addEventListener('click', () => openFeedbackModal(button));
});

if (closeFeedbackModal) {
    closeFeedbackModal.addEventListener('click', closeFeedbackForm);
}

if (feedbackModal) {
    feedbackModal.addEventListener('click', (event) => {
        if (event.target === feedbackModal) {
            closeFeedbackForm();
        }
    });
}

document.addEventListener('keydown', (event) => {
    if (event.key === 'Escape') {
        closeFeedbackForm();
        if (notifMenu) {
            notifMenu.classList.remove('open');
        }
    }
});
</script>
</body>
</html>
