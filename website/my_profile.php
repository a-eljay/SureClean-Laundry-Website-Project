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
function profileUploadPath(string $originalName): string
{
    $extension = strtolower(pathinfo($originalName, PATHINFO_EXTENSION));
    return 'uploads/profiles/profile_' . uniqid('', true) . '.' . $extension;
}

// ===== SECTION: Form and AJAX Actions =====
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = $_POST['action'] ?? '';

    if ($action === 'update_profile') {
        $name = trim((string) ($_POST['name'] ?? ''));
        $phone = trim((string) ($_POST['phone_number'] ?? ''));
        $address = trim((string) ($_POST['address'] ?? ''));

        if ($name === '' || $phone === '' || $address === '') {
            $_SESSION['portal_flash'] = ['type' => 'error', 'message' => 'Profile fields must not be empty.'];
            header('Location: my_profile.php');
            exit();
        }

        if (!preg_match('/^\d{11}$/', $phone)) {
            $_SESSION['portal_flash'] = ['type' => 'error', 'message' => 'Phone number must be exactly 11 digits.'];
            header('Location: my_profile.php');
            exit();
        }

        $duplicateResult = $conn->query(
            "SELECT user_id
             FROM users
             WHERE phone_number = '" . $conn->real_escape_string($phone) . "'
               AND user_id != {$userId}
             LIMIT 1"
        );
        if ($duplicateResult instanceof mysqli_result && $duplicateResult->num_rows > 0) {
            $_SESSION['portal_flash'] = ['type' => 'error', 'message' => 'That phone number is already in use.'];
            header('Location: my_profile.php');
            exit();
        }

        $profilePictureSql = '';

        if (isset($_FILES['profile_picture']) && is_array($_FILES['profile_picture']) && ($_FILES['profile_picture']['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE) {
            $allowedExtensions = ['jpg', 'jpeg', 'png', 'webp'];
            $fileError = (int) ($_FILES['profile_picture']['error'] ?? UPLOAD_ERR_NO_FILE);
            $originalName = (string) ($_FILES['profile_picture']['name'] ?? '');
            $tmpName = (string) ($_FILES['profile_picture']['tmp_name'] ?? '');
            $extension = strtolower(pathinfo($originalName, PATHINFO_EXTENSION));

            if ($fileError !== UPLOAD_ERR_OK || !in_array($extension, $allowedExtensions, true)) {
                $_SESSION['portal_flash'] = ['type' => 'error', 'message' => 'Profile picture must be a JPG, PNG, or WEBP image.'];
                header('Location: my_profile.php');
                exit();
            }

            $uploadDirectory = __DIR__ . '/uploads/profiles';
            if (!is_dir($uploadDirectory)) {
                mkdir($uploadDirectory, 0777, true);
            }

            $relativePath = profileUploadPath($originalName);
            $destination = __DIR__ . '/' . $relativePath;

            if (!move_uploaded_file($tmpName, $destination)) {
                $_SESSION['portal_flash'] = ['type' => 'error', 'message' => 'Unable to upload the profile picture.'];
                header('Location: my_profile.php');
                exit();
            }

            $profilePictureSql = ", profile_picture = '" . $conn->real_escape_string($relativePath) . "'";
        }

        $escapedName = $conn->real_escape_string($name);
        $escapedPhone = $conn->real_escape_string($phone);
        $escapedAddress = $conn->real_escape_string($address);

        $conn->query(
            "UPDATE users
             SET name = '{$escapedName}',
                 phone_number = '{$escapedPhone}',
                 address = '{$escapedAddress}'
                 {$profilePictureSql}
             WHERE user_id = {$userId}"
        );

        $_SESSION['name'] = $name;
        $_SESSION['portal_flash'] = ['type' => 'success', 'message' => 'Profile updated successfully.'];
        header('Location: my_profile.php');
        exit();
    }

    if ($action === 'change_password') {
        $currentPassword = (string) ($_POST['current_password'] ?? '');
        $newPassword = (string) ($_POST['new_password'] ?? '');
        $confirmPassword = (string) ($_POST['confirm_password'] ?? '');

        if ($currentPassword === '' || $newPassword === '' || $confirmPassword === '') {
            $_SESSION['portal_flash'] = ['type' => 'error', 'message' => 'Password fields must not be empty.'];
            header('Location: my_profile.php');
            exit();
        }

        if ($newPassword !== $confirmPassword) {
            $_SESSION['portal_flash'] = ['type' => 'error', 'message' => 'New password must match the confirmation field.'];
            header('Location: my_profile.php');
            exit();
        }

        if (strlen($newPassword) < 8) {
            $_SESSION['portal_flash'] = ['type' => 'error', 'message' => 'New password must be at least 8 characters long.'];
            header('Location: my_profile.php');
            exit();
        }

        $userResult = $conn->query("SELECT password FROM users WHERE user_id = {$userId} LIMIT 1");
        $userPassword = $userResult instanceof mysqli_result ? $userResult->fetch_assoc() : null;

        if (!$userPassword || !password_verify($currentPassword, (string) $userPassword['password'])) {
            $_SESSION['portal_flash'] = ['type' => 'error', 'message' => 'Current password verification failed.'];
            header('Location: my_profile.php');
            exit();
        }

        $hashedPassword = password_hash($newPassword, PASSWORD_DEFAULT);
        $conn->query(
            "UPDATE users
             SET password = '" . $conn->real_escape_string($hashedPassword) . "'
             WHERE user_id = {$userId}"
        );

        $_SESSION['portal_flash'] = ['type' => 'success', 'message' => 'Password changed successfully.'];
        header('Location: my_profile.php');
        exit();
    }

    if ($action === 'delete_account') {
        $deletePassword = (string) ($_POST['delete_password'] ?? '');

        $userResult = $conn->query("SELECT password FROM users WHERE user_id = {$userId} LIMIT 1");
        $userPassword = $userResult instanceof mysqli_result ? $userResult->fetch_assoc() : null;

        if (!$userPassword || !password_verify($deletePassword, (string) $userPassword['password'])) {
            $_SESSION['portal_flash'] = ['type' => 'error', 'message' => 'Password verification failed. Account was not deleted.'];
            header('Location: my_profile.php');
            exit();
        }

        $notificationOwnerColumn = resolveOwnerColumn($conn, 'notifications');
        $feedbackOwnerColumn = resolveOwnerColumn($conn, 'feedback');

        if ($notificationOwnerColumn !== null) {
            $conn->query("DELETE FROM notifications WHERE {$notificationOwnerColumn} = {$userId}");
        }

        if ($feedbackOwnerColumn !== null) {
            $conn->query("DELETE FROM feedback WHERE {$feedbackOwnerColumn} = {$userId}");
        }

        $conn->query("DELETE FROM orders WHERE user_id = {$userId}");
        $conn->query("DELETE FROM users WHERE user_id = {$userId}");

        session_destroy();
        header('Location: index.php');
        exit();
    }
}

$userResult = $conn->query("SELECT * FROM users WHERE user_id = {$userId} LIMIT 1");
$user = $userResult instanceof mysqli_result ? $userResult->fetch_assoc() : null;

$summaryResult = $conn->query(
    "SELECT
        COUNT(*) AS total_orders,
        COALESCE(SUM(total_price), 0) AS total_spending
     FROM orders
     WHERE user_id = {$userId}"
);
$summary = $summaryResult instanceof mysqli_result ? $summaryResult->fetch_assoc() : [];

$latestNotifications = fetchNotifications($conn, $userId, 'all', 5);
$unreadCount = getUnreadNotificationCount($conn, $userId);
$profilePicture = !empty($user['profile_picture']) ? (string) $user['profile_picture'] : '';
$profileInitial = strtoupper(substr((string) ($user['name'] ?? 'C'), 0, 1));
// ===== SECTION: Page Data and HTML Output =====
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>My Profile</title>
    <link rel="stylesheet" href="assets/css/dashboard.css">
</head>
<body class="customer-portal page-profile">
<div class="container">
    <div class="sidebar">
        <div class="logo">
            <img src="assets/images/logo.png" alt="Sure Clean Laundry Hub">
        </div>

        <div class="menu">
            <div class="menu-item" onclick="window.location.href='customer_dashboard.php'">Dashboard</div>
            <div class="menu-item" onclick="window.location.href='my_orders.php'">My Orders</div>
            <div class="menu-item" onclick="window.location.href='notifications.php'">Notifications</div>
            <div class="menu-item" onclick="window.location.href='feedback.php'">Feedback</div>
            <div class="menu-item active" onclick="window.location.href='my_profile.php'">My Profile</div>
        </div>

        <div class="logout" onclick="window.location.href='logout.php'">Log Out</div>
    </div>

    <div class="main">
        <div class="top top-with-tools">
            <div>
                <h1>My Profile</h1>
                <p>Manage your personal information, password, and account preferences.</p>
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
                <span>Total Orders</span>
                <strong><?php echo (int) ($summary['total_orders'] ?? 0); ?></strong>
                <p>Orders tied to your account.</p>
            </div>

            <div class="stat-card">
                <span>Total Spending</span>
                <strong><?php echo htmlspecialchars(formatPortalMoney($summary['total_spending'] ?? 0)); ?></strong>
                <p>Combined order value from your history.</p>
            </div>

            <div class="stat-card">
                <span>Role</span>
                <strong><?php echo htmlspecialchars((string) ($user['role'] ?? 'CUSTOMER')); ?></strong>
                <p>Current account access level.</p>
            </div>

            <div class="stat-card">
                <span>Last Login</span>
                <strong><?php echo htmlspecialchars(formatPortalDate($user['last_login'] ?? null, 'Not recorded yet')); ?></strong>
                <p>Last successful sign-in recorded by the system.</p>
            </div>
        </div>

        <div class="content module-layout">
            <div class="card large">
                <div class="profile-hero">
                    <div class="profile-avatar">
                        <?php if ($profilePicture !== ''): ?>
                            <img src="<?php echo htmlspecialchars($profilePicture); ?>" alt="Profile picture">
                        <?php else: ?>
                            <span><?php echo htmlspecialchars($profileInitial); ?></span>
                        <?php endif; ?>
                    </div>

                    <div class="profile-hero-copy">
                        <span class="panel-label">Account Overview</span>
                        <h3><?php echo htmlspecialchars((string) ($user['name'] ?? 'Customer')); ?></h3>
                        <p><?php echo htmlspecialchars((string) ($user['phone_number'] ?? '')); ?></p>
                        <p><?php echo htmlspecialchars((string) ($user['address'] ?? 'No address saved yet.')); ?></p>
                    </div>
                </div>

                <div class="dual-form-layout">
                    <form method="POST" enctype="multipart/form-data" class="service-panel profile-form">
                        <input type="hidden" name="action" value="update_profile">

                        <div class="order-form-section">
                            <label for="name">Name</label>
                            <input type="text" id="name" name="name" class="form-input" value="<?php echo htmlspecialchars((string) ($user['name'] ?? '')); ?>" required>
                        </div>

                        <div class="order-form-section">
                            <label for="phone_number">Phone Number</label>
                            <input type="text" id="phone_number" name="phone_number" class="form-input" maxlength="11" value="<?php echo htmlspecialchars((string) ($user['phone_number'] ?? '')); ?>" required>
                        </div>

                        <div class="order-form-section">
                            <label for="address">Address</label>
                            <input type="text" id="address" name="address" class="form-input" value="<?php echo htmlspecialchars((string) ($user['address'] ?? '')); ?>" required>
                        </div>

                        <div class="order-form-section">
                            <label for="profile_picture">Profile Picture</label>
                            <input type="file" id="profile_picture" name="profile_picture" class="form-input file-input" accept=".jpg,.jpeg,.png,.webp">
                        </div>

                        <button type="submit" class="form-btn">Save Profile</button>
                    </form>

                    <form method="POST" class="service-panel profile-form">
                        <input type="hidden" name="action" value="change_password">

                        <div class="order-form-section">
                            <label for="current_password">Current Password</label>
                            <input type="password" id="current_password" name="current_password" class="form-input" required>
                        </div>

                        <div class="order-form-section">
                            <label for="new_password">New Password</label>
                            <input type="password" id="new_password" name="new_password" class="form-input" required>
                        </div>

                        <div class="order-form-section">
                            <label for="confirm_password">Confirm Password</label>
                            <input type="password" id="confirm_password" name="confirm_password" class="form-input" required>
                        </div>

                        <button type="submit" class="form-btn">Change Password</button>
                    </form>
                </div>

                <div class="service-panel delete-panel">
                    <div class="section-head">
                        <div>
                            <span class="panel-label">Delete Account</span>
                            <h3>Remove this account permanently</h3>
                            <p class="section-copy">This deletes your orders, feedback, and notifications. Password verification is required.</p>
                        </div>
                    </div>

                    <form method="POST" class="delete-form">
                        <input type="hidden" name="action" value="delete_account">
                        <input type="password" name="delete_password" class="form-input" placeholder="Enter current password" required>
                        <button type="submit" class="secondary-btn danger-btn">Delete Account</button>
                    </form>
                </div>
            </div>

            <div class="right">
                <div class="card">
                    <h3>Quick Access</h3>
                    <div class="quick-links">
                        <a href="my_orders.php" class="quick-link-card">
                            <span class="panel-label">Orders</span>
                            <strong>Open My Orders</strong>
                            <p>Track, cancel, or reorder laundry requests.</p>
                        </a>

                        <a href="notifications.php" class="quick-link-card">
                            <span class="panel-label">Notifications</span>
                            <strong>Open Notifications</strong>
                            <p>Review unread updates and status changes.</p>
                        </a>
                    </div>
                </div>

                <div class="card">
                    <h3>Stored Details</h3>
                    <div class="module-note-list">
                        <div class="module-note">
                            <strong>Name</strong>
                            <p><?php echo htmlspecialchars((string) ($user['name'] ?? '')); ?></p>
                        </div>
                        <div class="module-note">
                            <strong>Phone Number</strong>
                            <p><?php echo htmlspecialchars((string) ($user['phone_number'] ?? '')); ?></p>
                        </div>
                        <div class="module-note">
                            <strong>Address</strong>
                            <p><?php echo htmlspecialchars((string) ($user['address'] ?? 'No address saved yet.')); ?></p>
                        </div>
                    </div>
                </div>
            </div>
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
</script>
</body>
</html>
