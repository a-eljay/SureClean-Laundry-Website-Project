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

// ===== SECTION: Helper Functions =====
function notificationPayload(array $notification): array
{
    return [
        'id' => (int) ($notification['notification_id'] ?? 0),
        'title' => (string) ($notification['title'] ?? 'Notification'),
        'message' => (string) ($notification['message'] ?? ''),
        'type' => (string) ($notification['type'] ?? 'general'),
        'is_read' => (int) ($notification['is_read'] ?? 0),
        'created_label' => formatPortalDate($notification['created_at'] ?? null, 'Just now'),
    ];
}

function respondWithNotificationFeed(mysqli $conn, int $userId, string $filter): void
{
    $list = array_map('notificationPayload', fetchNotifications($conn, $userId, $filter));
    $latest = array_map('notificationPayload', fetchNotifications($conn, $userId, 'all', 5));
    $totalCount = count(fetchNotifications($conn, $userId, 'all'));
    $unreadCount = getUnreadNotificationCount($conn, $userId);

    header('Content-Type: application/json');
    echo json_encode([
        'notifications' => $list,
        'latest_notifications' => $latest,
        'unread_count' => $unreadCount,
        'total_count' => $totalCount,
        'read_count' => max(0, $totalCount - $unreadCount),
        'latest_update' => $latest[0]['created_label'] ?? 'No updates yet',
    ]);
    exit();
}

// ===== SECTION: Form and AJAX Actions =====
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = $_POST['action'] ?? '';
    $notificationId = (int) ($_POST['notification_id'] ?? 0);
    $ownerColumn = resolveOwnerColumn($conn, 'notifications');

    if ($ownerColumn !== null) {
        if ($action === 'mark_read' && $notificationId > 0) {
            $conn->query(
                "UPDATE notifications
                 SET is_read = 1
                 WHERE notification_id = {$notificationId}
                   AND {$ownerColumn} = {$userId}"
            );
        }

        if ($action === 'delete_notification' && $notificationId > 0) {
            $conn->query(
                "DELETE FROM notifications
                 WHERE notification_id = {$notificationId}
                   AND {$ownerColumn} = {$userId}"
            );
        }

        if ($action === 'mark_all_read') {
            $conn->query(
                "UPDATE notifications
                 SET is_read = 1
                 WHERE {$ownerColumn} = {$userId}
                   AND is_read = 0"
            );
        }
    }

    if (isset($_GET['ajax']) && $_GET['ajax'] === 'action') {
        respondWithNotificationFeed($conn, $userId, $_GET['filter'] ?? 'all');
    }

    $_SESSION['portal_flash'] = ['type' => 'success', 'message' => 'Notification list updated.'];
    header('Location: notifications.php');
    exit();
}

$filter = strtolower(trim((string) ($_GET['filter'] ?? 'all')));
if (!in_array($filter, ['all', 'unread'], true)) {
    $filter = 'all';
}

if (isset($_GET['ajax']) && $_GET['ajax'] === 'feed') {
    respondWithNotificationFeed($conn, $userId, $filter);
}

$userResult = $conn->query("SELECT * FROM users WHERE user_id = {$userId} LIMIT 1");
$user = $userResult instanceof mysqli_result ? $userResult->fetch_assoc() : null;

$notifications = fetchNotifications($conn, $userId, $filter);
$latestNotifications = fetchNotifications($conn, $userId, 'all', 5);
$unreadCount = getUnreadNotificationCount($conn, $userId);
$totalNotifications = count(fetchNotifications($conn, $userId, 'all'));
$readNotifications = max(0, $totalNotifications - $unreadCount);
$latestUpdateLabel = $latestNotifications ? formatPortalDate($latestNotifications[0]['created_at'] ?? null, 'Just now') : 'No updates yet';
// ===== SECTION: Page Data and HTML Output =====
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Notifications</title>
    <link rel="stylesheet" href="assets/css/dashboard.css">
</head>
<body class="customer-portal page-notifications">
<div class="container">
    <div class="sidebar">
        <div class="logo">
            <img src="assets/images/logo.png" alt="Sure Clean Laundry Hub">
        </div>

        <div class="menu">
            <div class="menu-item" onclick="window.location.href='customer_dashboard.php'">Dashboard</div>
            <div class="menu-item" onclick="window.location.href='my_orders.php'">My Orders</div>
            <div class="menu-item active" onclick="window.location.href='notifications.php'">Notifications</div>
            <div class="menu-item" onclick="window.location.href='feedback.php'">Feedback</div>
            <div class="menu-item" onclick="window.location.href='my_profile.php'">My Profile</div>
        </div>

        <div class="logout" onclick="window.location.href='logout.php'">Log Out</div>
    </div>

    <div class="main">
        <div class="top top-with-tools">
            <div>
                <h1>Notifications</h1>
                <p>Order activity and status changes update here in descending order.</p>
            </div>

            <div class="top-tools">
                <div class="notif-dropdown">
                    <button type="button" class="notif-trigger" id="notifDropdownTrigger">
                        Notifications
                        <span class="notif-pill" id="notifUnreadCount"><?php echo $unreadCount; ?></span>
                    </button>

                    <div class="notif-dropdown-menu" id="notifDropdownMenu">
                        <div class="notif-dropdown-head">
                            <div>
                                <strong>Recent Updates</strong>
                                <p><span id="notifUnreadSummary"><?php echo $unreadCount; ?></span> unread notifications</p>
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
            <div class="page-alert success">
                <?php echo htmlspecialchars((string) $flash['message']); ?>
            </div>
        <?php endif; ?>

        <div class="dashboard-stats">
            <div class="stat-card">
                <span>Unread</span>
                <strong id="statUnreadCount"><?php echo $unreadCount; ?></strong>
                <p>Notifications that still need attention.</p>
            </div>

            <div class="stat-card">
                <span>Total Notifications</span>
                <strong id="statTotalCount"><?php echo $totalNotifications; ?></strong>
                <p>All updates linked to your customer account.</p>
            </div>

            <div class="stat-card">
                <span>Read</span>
                <strong id="statReadCount"><?php echo $readNotifications; ?></strong>
                <p>Notifications you already reviewed.</p>
            </div>

            <div class="stat-card">
                <span>Latest Update</span>
                <strong id="statLatestUpdate"><?php echo htmlspecialchars($latestUpdateLabel); ?></strong>
                <p>Auto-refresh runs in the background.</p>
            </div>
        </div>

        <div class="content module-layout">
            <div class="card large">
                <div class="section-head">
                    <div>
                        <h3>Notification Feed</h3>
                        <p class="section-copy">The page refreshes automatically and tracks read or unread status in real time.</p>
                    </div>

                    <button type="button" class="secondary-btn" id="markAllReadButton">Mark All as Read</button>
                </div>

                <div class="filter-row">
                    <button type="button" class="filter-chip<?php echo $filter === 'all' ? ' active' : ''; ?>" data-filter-button="all">All</button>
                    <button type="button" class="filter-chip<?php echo $filter === 'unread' ? ' active' : ''; ?>" data-filter-button="unread">Unread</button>
                </div>

                <div class="module-list" id="notificationFeed">
                    <?php if ($notifications): ?>
                        <?php foreach ($notifications as $notification): ?>
                            <div class="module-record notification-record<?php echo empty($notification['is_read']) ? ' unread' : ''; ?>" data-id="<?php echo (int) $notification['notification_id']; ?>">
                                <div class="module-record-head">
                                    <div>
                                        <span class="panel-label"><?php echo htmlspecialchars((string) $notification['type']); ?></span>
                                        <h4><?php echo htmlspecialchars((string) $notification['title']); ?></h4>
                                        <p><?php echo htmlspecialchars((string) $notification['message']); ?></p>
                                    </div>

                                    <span class="badge <?php echo empty($notification['is_read']) ? 'unpaid' : 'done'; ?>">
                                        <?php echo empty($notification['is_read']) ? 'Unread' : 'Read'; ?>
                                    </span>
                                </div>

                                <div class="record-footer">
                                    <span class="record-date"><?php echo htmlspecialchars(formatPortalDate($notification['created_at'] ?? null, 'Just now')); ?></span>
                                    <div class="record-actions">
                                        <?php if (empty($notification['is_read'])): ?>
                                            <button type="button" class="secondary-btn" data-action="mark_read" data-id="<?php echo (int) $notification['notification_id']; ?>">Mark as Read</button>
                                        <?php endif; ?>
                                        <button type="button" class="secondary-btn danger-btn" data-action="delete_notification" data-id="<?php echo (int) $notification['notification_id']; ?>">Delete</button>
                                    </div>
                                </div>
                            </div>
                        <?php endforeach; ?>
                    <?php else: ?>
                        <div class="empty-state" id="notificationEmptyState">
                            <h4>No notifications found</h4>
                            <p>New order events will appear here automatically.</p>
                        </div>
                    <?php endif; ?>
                </div>
            </div>

            <div class="right">
                <div class="card">
                    <h3>How It Works</h3>
                    <div class="module-note-list">
                        <div class="module-note">
                            <strong>Order placement</strong>
                            <p>A notification is added when a new order is created.</p>
                        </div>
                        <div class="module-note">
                            <strong>Status updates</strong>
                            <p>Ongoing and completed orders are added to the feed automatically.</p>
                        </div>
                        <div class="module-note">
                            <strong>Live refresh</strong>
                            <p>The page polls for changes, updates the count, and plays a short sound for new unread items.</p>
                        </div>
                    </div>
                </div>

                <div class="card">
                    <h3>Unread Focus</h3>
                    <div class="highlight-panel">
                        <span class="panel-label">Current Filter</span>
                        <h4 id="currentFilterLabel"><?php echo $filter === 'unread' ? 'Unread Only' : 'All Notifications'; ?></h4>
                        <p>Use the filter above to review only unread updates or the full history.</p>
                    </div>
                </div>
            </div>
        </div>
    </div>
</div>

<script>
const notifTrigger = document.getElementById('notifDropdownTrigger');
const notifMenu = document.getElementById('notifDropdownMenu');
const notifDropdownList = document.getElementById('notifDropdownList');
const notifUnreadCount = document.getElementById('notifUnreadCount');
const notifUnreadSummary = document.getElementById('notifUnreadSummary');
const statUnreadCount = document.getElementById('statUnreadCount');
const statTotalCount = document.getElementById('statTotalCount');
const statReadCount = document.getElementById('statReadCount');
const statLatestUpdate = document.getElementById('statLatestUpdate');
const currentFilterLabel = document.getElementById('currentFilterLabel');
const notificationFeed = document.getElementById('notificationFeed');
const markAllReadButton = document.getElementById('markAllReadButton');
const filterButtons = document.querySelectorAll('[data-filter-button]');

let currentFilter = <?php echo json_encode($filter); ?>;
let previousUnreadCount = <?php echo (int) $unreadCount; ?>;
let audioContext = null;

function ensureAudioContext() {
    if (!audioContext) {
        const AudioContextClass = window.AudioContext || window.webkitAudioContext;
        if (AudioContextClass) {
            audioContext = new AudioContextClass();
        }
    }
}

function playNotificationSound() {
    ensureAudioContext();
    if (!audioContext) {
        return;
    }

    const oscillator = audioContext.createOscillator();
    const gainNode = audioContext.createGain();

    oscillator.type = 'sine';
    oscillator.frequency.value = 880;
    gainNode.gain.value = 0.05;

    oscillator.connect(gainNode);
    gainNode.connect(audioContext.destination);

    oscillator.start();
    oscillator.stop(audioContext.currentTime + 0.15);
}

document.addEventListener('click', ensureAudioContext, { once: true });

function escapeHtml(value) {
    const div = document.createElement('div');
    div.textContent = value ?? '';
    return div.innerHTML;
}

function renderDropdown(notifications) {
    if (!notifications.length) {
        notifDropdownList.innerHTML = '<div class="notif-dropdown-empty">No notifications yet.</div>';
        return;
    }

    notifDropdownList.innerHTML = notifications.map((notification) => `
        <div class="notif-dropdown-item${notification.is_read ? '' : ' unread'}">
            <strong>${escapeHtml(notification.title)}</strong>
            <p>${escapeHtml(notification.message)}</p>
            <span>${escapeHtml(notification.created_label)}</span>
        </div>
    `).join('');
}

function renderFeed(notifications) {
    if (!notifications.length) {
        notificationFeed.innerHTML = `
            <div class="empty-state" id="notificationEmptyState">
                <h4>No notifications found</h4>
                <p>New order events will appear here automatically.</p>
            </div>
        `;
        return;
    }

    notificationFeed.innerHTML = notifications.map((notification) => `
        <div class="module-record notification-record${notification.is_read ? '' : ' unread'}" data-id="${notification.id}">
            <div class="module-record-head">
                <div>
                    <span class="panel-label">${escapeHtml(notification.type)}</span>
                    <h4>${escapeHtml(notification.title)}</h4>
                    <p>${escapeHtml(notification.message)}</p>
                </div>
                <span class="badge ${notification.is_read ? 'done' : 'unpaid'}">${notification.is_read ? 'Read' : 'Unread'}</span>
            </div>
            <div class="record-footer">
                <span class="record-date">${escapeHtml(notification.created_label)}</span>
                <div class="record-actions">
                    ${notification.is_read ? '' : `<button type="button" class="secondary-btn" data-action="mark_read" data-id="${notification.id}">Mark as Read</button>`}
                    <button type="button" class="secondary-btn danger-btn" data-action="delete_notification" data-id="${notification.id}">Delete</button>
                </div>
            </div>
        </div>
    `).join('');
}

function updateDashboardStats(data) {
    notifUnreadCount.textContent = data.unread_count;
    notifUnreadSummary.textContent = data.unread_count;
    statUnreadCount.textContent = data.unread_count;
    statTotalCount.textContent = data.total_count;
    statReadCount.textContent = data.read_count;
    statLatestUpdate.textContent = data.latest_update;
    currentFilterLabel.textContent = currentFilter === 'unread' ? 'Unread Only' : 'All Notifications';
}

async function refreshNotifications(playSoundOnIncrease = false) {
    const response = await fetch(`notifications.php?ajax=feed&filter=${encodeURIComponent(currentFilter)}`, {
        headers: {
            'X-Requested-With': 'XMLHttpRequest'
        }
    });

    const data = await response.json();
    renderFeed(data.notifications);
    renderDropdown(data.latest_notifications);
    updateDashboardStats(data);

    if (playSoundOnIncrease && data.unread_count > previousUnreadCount) {
        playNotificationSound();
    }

    previousUnreadCount = data.unread_count;
}

async function postNotificationAction(action, notificationId = null) {
    const body = new URLSearchParams();
    body.set('action', action);
    if (notificationId) {
        body.set('notification_id', notificationId);
    }

    const response = await fetch(`notifications.php?ajax=action&filter=${encodeURIComponent(currentFilter)}`, {
        method: 'POST',
        headers: {
            'Content-Type': 'application/x-www-form-urlencoded',
            'X-Requested-With': 'XMLHttpRequest'
        },
        body: body.toString()
    });

    const data = await response.json();
    renderFeed(data.notifications);
    renderDropdown(data.latest_notifications);
    updateDashboardStats(data);
    previousUnreadCount = data.unread_count;
}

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

markAllReadButton.addEventListener('click', async () => {
    await postNotificationAction('mark_all_read');
});

filterButtons.forEach((button) => {
    button.addEventListener('click', async () => {
        currentFilter = button.dataset.filterButton;
        filterButtons.forEach((chip) => chip.classList.remove('active'));
        button.classList.add('active');
        await refreshNotifications(false);
    });
});

notificationFeed.addEventListener('click', async (event) => {
    const actionButton = event.target.closest('[data-action]');
    if (!actionButton) {
        return;
    }

    const action = actionButton.dataset.action;
    const id = actionButton.dataset.id;
    await postNotificationAction(action, id);
});

setInterval(() => {
    refreshNotifications(true).catch(() => {});
}, 20000);
</script>
</body>
</html>
