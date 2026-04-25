<?php
// ===== SECTION: Page Setup and Access Control =====
session_start();

require_once __DIR__ . '/includes/admin_portal_helpers.php';

requireAdminSession();

$conn = new mysqli('localhost', 'root', '', 'laundry_hub');
ensureAdminPortalSchema($conn);

$adminId = (int) $_SESSION['user_id'];

// ===== SECTION: Form and AJAX Actions =====
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = $_POST['action'] ?? '';
    $targetUserId = (int) ($_POST['user_id'] ?? 0);

    if ($action === 'save_user') {
        $name = trim((string) ($_POST['name'] ?? ''));
        $phone = trim((string) ($_POST['phone_number'] ?? ''));
        $role = normalizeUserRole($_POST['role'] ?? 'CUSTOMER');
        $accountStatus = normalizeAccountStatus($_POST['status'] ?? 'Active');
        $password = (string) ($_POST['password'] ?? '');

        if ($name === '' || $phone === '') {
            adminSetFlash('error', 'Name and phone number are required.');
            header('Location: manage_users.php?create=1');
            exit();
        }

        if (!preg_match('/^\d{11}$/', $phone)) {
            adminSetFlash('error', 'Phone number must be exactly 11 digits.');
            header('Location: manage_users.php' . ($targetUserId > 0 ? '?edit=' . $targetUserId : ''));
            exit();
        }

        if ($targetUserId === $adminId && ($role !== 'ADMIN' || $accountStatus !== 'Active')) {
            adminSetFlash('error', 'You cannot remove your own admin access or deactivate your account.');
            header('Location: manage_users.php?edit=' . $targetUserId);
            exit();
        }

        $duplicateResult = $conn->query(
            "SELECT user_id
             FROM users
             WHERE phone_number = '" . $conn->real_escape_string($phone) . "'
               AND user_id != {$targetUserId}
             LIMIT 1"
        );

        if ($duplicateResult instanceof mysqli_result && $duplicateResult->num_rows > 0) {
            adminSetFlash('error', 'That phone number is already assigned to another user.');
            header('Location: manage_users.php' . ($targetUserId > 0 ? '?edit=' . $targetUserId : ''));
            exit();
        }

        $escapedName = $conn->real_escape_string($name);
        $escapedPhone = $conn->real_escape_string($phone);
        $escapedRole = $conn->real_escape_string($role);
        $escapedStatus = $conn->real_escape_string($accountStatus);

        if ($targetUserId > 0) {
            $passwordSql = '';

            if ($password !== '') {
                if (strlen($password) < 8) {
                    adminSetFlash('error', 'Password must be at least 8 characters long.');
                    header('Location: manage_users.php?edit=' . $targetUserId);
                    exit();
                }

                $passwordSql = ", password = '" . $conn->real_escape_string(password_hash($password, PASSWORD_DEFAULT)) . "'";
            }

            $conn->query(
                "UPDATE users
                 SET name = '{$escapedName}',
                     phone_number = '{$escapedPhone}',
                     role = '{$escapedRole}',
                     status = '{$escapedStatus}'
                     {$passwordSql}
                 WHERE user_id = {$targetUserId}"
            );

            if ($targetUserId === $adminId) {
                $_SESSION['name'] = $name;
                $_SESSION['role'] = $role;
            }

            adminSetFlash('success', 'User account updated successfully.');
            header('Location: manage_users.php?edit=' . $targetUserId);
            exit();
        }

        if (strlen($password) < 8) {
            adminSetFlash('error', 'New users need a password with at least 8 characters.');
            header('Location: manage_users.php?create=1');
            exit();
        }

        $hashedPassword = $conn->real_escape_string(password_hash($password, PASSWORD_DEFAULT));
        $conn->query(
            "INSERT INTO users (name, phone_number, password, role, status)
             VALUES ('{$escapedName}', '{$escapedPhone}', '{$hashedPassword}', '{$escapedRole}', '{$escapedStatus}')"
        );

        adminSetFlash('success', 'New user account created successfully.');
        header('Location: manage_users.php');
        exit();
    }

    if ($action === 'toggle_status' && $targetUserId > 0) {
        $nextStatus = normalizeAccountStatus($_POST['next_status'] ?? 'Active');

        if ($targetUserId === $adminId && $nextStatus !== 'Active') {
            adminSetFlash('error', 'You cannot deactivate your own admin account.');
            header('Location: manage_users.php?edit=' . $targetUserId);
            exit();
        }

        $conn->query(
            "UPDATE users
             SET status = '" . $conn->real_escape_string($nextStatus) . "'
             WHERE user_id = {$targetUserId}"
        );

        adminSetFlash('success', 'User account status updated.');
        header('Location: manage_users.php?edit=' . $targetUserId);
        exit();
    }

    if ($action === 'reset_password' && $targetUserId > 0) {
        $newPassword = (string) ($_POST['new_password'] ?? '');

        if (strlen($newPassword) < 8) {
            adminSetFlash('error', 'Reset password must be at least 8 characters long.');
            header('Location: manage_users.php?edit=' . $targetUserId);
            exit();
        }

        $conn->query(
            "UPDATE users
             SET password = '" . $conn->real_escape_string(password_hash($newPassword, PASSWORD_DEFAULT)) . "'
             WHERE user_id = {$targetUserId}"
        );

        adminSetFlash('success', 'Password reset completed.');
        header('Location: manage_users.php?edit=' . $targetUserId);
        exit();
    }

    if ($action === 'delete_user' && $targetUserId > 0) {
        if ($targetUserId === $adminId) {
            adminSetFlash('error', 'You cannot delete your own account.');
            header('Location: manage_users.php?edit=' . $targetUserId);
            exit();
        }

        $targetResult = $conn->query(
            "SELECT role
             FROM users
             WHERE user_id = {$targetUserId}
             LIMIT 1"
        );
        $targetUser = $targetResult instanceof mysqli_result ? $targetResult->fetch_assoc() : null;

        if ($targetUser && normalizeUserRole($targetUser['role'] ?? 'CUSTOMER') === 'ADMIN') {
            $adminCountResult = $conn->query(
                "SELECT COUNT(*) AS total_admins
                 FROM users
                 WHERE role = 'ADMIN'
                   AND status = 'Active'"
            );
            $adminCount = (int) (($adminCountResult instanceof mysqli_result ? $adminCountResult->fetch_assoc()['total_admins'] : 0) ?? 0);

            if ($adminCount <= 1) {
                adminSetFlash('error', 'At least one active admin account must remain.');
                header('Location: manage_users.php?edit=' . $targetUserId);
                exit();
            }
        }

        $notificationOwnerColumn = resolveOwnerColumn($conn, 'notifications');
        $feedbackOwnerColumn = resolveOwnerColumn($conn, 'feedback');

        if ($notificationOwnerColumn !== null) {
            $conn->query("DELETE FROM notifications WHERE {$notificationOwnerColumn} = {$targetUserId}");
        }

        if ($feedbackOwnerColumn !== null) {
            $conn->query("DELETE FROM feedback WHERE {$feedbackOwnerColumn} = {$targetUserId}");
        }

        $conn->query("DELETE FROM orders WHERE user_id = {$targetUserId}");
        $conn->query("DELETE FROM users WHERE user_id = {$targetUserId}");

        adminSetFlash('success', 'User account deleted.');
        header('Location: manage_users.php');
        exit();
    }
}

$flash = adminGetFlash();
$search = trim((string) ($_GET['search'] ?? ''));
$roleFilter = strtolower(trim((string) ($_GET['role'] ?? 'all')));
$statusFilter = strtolower(trim((string) ($_GET['account_status'] ?? 'all')));
$editUserId = (int) ($_GET['edit'] ?? 0);

$allowedRoleFilters = ['all', 'admin', 'customer'];
if (!in_array($roleFilter, $allowedRoleFilters, true)) {
    $roleFilter = 'all';
}

$allowedStatusFilters = ['all', 'active', 'inactive'];
if (!in_array($statusFilter, $allowedStatusFilters, true)) {
    $statusFilter = 'all';
}

$conditions = [];

if ($search !== '') {
    $escapedSearch = $conn->real_escape_string($search);
    $conditions[] = "(u.name LIKE '%{$escapedSearch}%' OR u.phone_number LIKE '%{$escapedSearch}%')";
}

if ($roleFilter === 'admin') {
    $conditions[] = "COALESCE(NULLIF(TRIM(u.role), ''), 'CUSTOMER') = 'ADMIN'";
}

if ($roleFilter === 'customer') {
    $conditions[] = "COALESCE(NULLIF(TRIM(u.role), ''), 'CUSTOMER') = 'CUSTOMER'";
}

if ($statusFilter === 'active') {
    $conditions[] = "COALESCE(NULLIF(TRIM(u.status), ''), 'Active') = 'Active'";
}

if ($statusFilter === 'inactive') {
    $conditions[] = "COALESCE(NULLIF(TRIM(u.status), ''), 'Active') = 'Inactive'";
}

$whereSql = $conditions ? 'WHERE ' . implode(' AND ', $conditions) : '';

$usersResult = $conn->query(
    "SELECT
        u.*,
        COUNT(o.order_id) AS total_orders,
        COALESCE(MAX(o.order_date), MAX(o.due_date)) AS latest_order_date
     FROM users u
     LEFT JOIN orders o ON o.user_id = u.user_id
     {$whereSql}
     GROUP BY u.user_id
     ORDER BY
        CASE WHEN u.user_id = {$adminId} THEN 0 ELSE 1 END,
        u.user_id DESC"
);
$users = $usersResult instanceof mysqli_result ? $usersResult->fetch_all(MYSQLI_ASSOC) : [];

$selectedUser = null;
if ($editUserId > 0) {
    $selectedResult = $conn->query(
        "SELECT *
         FROM users
         WHERE user_id = {$editUserId}
         LIMIT 1"
    );
    $selectedUser = $selectedResult instanceof mysqli_result ? $selectedResult->fetch_assoc() : null;
}

$summaryResult = $conn->query(
    "SELECT
        COUNT(*) AS total_users,
        SUM(CASE WHEN COALESCE(NULLIF(TRIM(role), ''), 'CUSTOMER') = 'ADMIN' THEN 1 ELSE 0 END) AS total_admins,
        SUM(CASE WHEN COALESCE(NULLIF(TRIM(status), ''), 'Active') = 'Active' THEN 1 ELSE 0 END) AS active_users,
        SUM(CASE WHEN COALESCE(NULLIF(TRIM(status), ''), 'Active') = 'Inactive' THEN 1 ELSE 0 END) AS inactive_users
     FROM users"
);
$summary = $summaryResult instanceof mysqli_result ? $summaryResult->fetch_assoc() : [];

$formUser = $selectedUser ?: [
    'user_id' => 0,
    'name' => '',
    'phone_number' => '',
    'role' => 'CUSTOMER',
    'status' => 'Active',
];
$showCreateModal = isset($_GET['create']) && $_GET['create'] === '1';
// ===== SECTION: Page Data and HTML Output =====
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Manage Users</title>
    <link rel="stylesheet" href="assets/css/dashboard.css">
</head>
<body class="admin-portal manage-users">
<div class="container">
    <?php renderAdminSidebar('manage_users.php'); ?>

    <div class="main">
        <div class="top top-with-tools">
            <div>
                <h1>Manage Users</h1>
                <p>User management</p>
            </div>

            <div class="top-tools">
                <form method="GET" class="top-search">
                    <input type="text" name="search" value="<?php echo htmlspecialchars($search); ?>" placeholder="Search by name or phone">
                    <input type="hidden" name="role" value="<?php echo htmlspecialchars($roleFilter); ?>">
                    <input type="hidden" name="account_status" value="<?php echo htmlspecialchars($statusFilter); ?>">
                    <div class="top-search-actions">
                        <button type="submit" class="secondary-btn">Search</button>
                    </div>
                </form>
                <button type="button" class="secondary-btn" id="openAddUserModal">Add User</button>
            </div>
        </div>

        <?php if ($flash): ?>
            <div class="page-alert <?php echo $flash['type'] === 'error' ? 'error' : 'success'; ?>">
                <?php echo htmlspecialchars((string) $flash['message']); ?>
            </div>
        <?php endif; ?>

        <div class="dashboard-stats">
            <div class="stat-card">
                <span>Total Users</span>
                <strong><?php echo (int) ($summary['total_users'] ?? 0); ?></strong>
                <p>Every registered account currently stored in the platform.</p>
            </div>

            <div class="stat-card">
                <span>Admin Accounts</span>
                <strong><?php echo (int) ($summary['total_admins'] ?? 0); ?></strong>
                <p>Users with elevated access to operational modules.</p>
            </div>

            <div class="stat-card">
                <span>Active Accounts</span>
                <strong><?php echo (int) ($summary['active_users'] ?? 0); ?></strong>
                <p>Users who can currently log in and place or manage orders.</p>
            </div>

            <div class="stat-card">
                <span>Inactive Accounts</span>
                <strong><?php echo (int) ($summary['inactive_users'] ?? 0); ?></strong>
                <p>Accounts that have been temporarily disabled by an admin.</p>
            </div>
        </div>

        <div class="filter-row">
            <?php
            $filterBase = 'manage_users.php?search=' . urlencode($search) . '&account_status=' . urlencode($statusFilter);
            $statusBase = 'manage_users.php?search=' . urlencode($search) . '&role=' . urlencode($roleFilter);
            ?>
            <a class="filter-chip<?php echo $roleFilter === 'all' ? ' active' : ''; ?>" href="<?php echo $filterBase; ?>&role=all">All Roles</a>
            <a class="filter-chip<?php echo $roleFilter === 'admin' ? ' active' : ''; ?>" href="<?php echo $filterBase; ?>&role=admin">Admins</a>
            <a class="filter-chip<?php echo $roleFilter === 'customer' ? ' active' : ''; ?>" href="<?php echo $filterBase; ?>&role=customer">Customers</a>
            <a class="filter-chip<?php echo $statusFilter === 'all' ? ' active' : ''; ?>" href="<?php echo $statusBase; ?>&account_status=all">All Statuses</a>
            <a class="filter-chip<?php echo $statusFilter === 'active' ? ' active' : ''; ?>" href="<?php echo $statusBase; ?>&account_status=active">Active</a>
            <a class="filter-chip<?php echo $statusFilter === 'inactive' ? ' active' : ''; ?>" href="<?php echo $statusBase; ?>&account_status=inactive">Inactive</a>
        </div>

        <div class="content module-layout">
            <div class="card large">
                <div class="section-head">
                    <div>
                        <h3>User Directory</h3>
                        <p class="section-copy">User records stay in a structured table so roles, status, and actions line up clearly.</p>
                    </div>
                </div>

                <?php if ($users): ?>
                    <div class="admin-table-shell">
                        <table class="admin-table admin-users-table">
                            <colgroup>
                                <col style="width: 22%;">
                                <col style="width: 14%;">
                                <col style="width: 9%;">
                                <col style="width: 9%;">
                                <col style="width: 7%;">
                                <col style="width: 14%;">
                                <col style="width: 11%;">
                                <col style="width: 14%;">
                            </colgroup>
                            <thead>
                                <tr>
                                    <th scope="col">User</th>
                                    <th scope="col">Phone</th>
                                    <th scope="col">Role</th>
                                    <th scope="col">Status</th>
                                    <th scope="col">Orders</th>
                                    <th scope="col">Last Login</th>
                                    <th scope="col">Latest Order</th>
                                    <th scope="col">Actions</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php foreach ($users as $user): ?>
                                    <?php
                                    $roleValue = normalizeUserRole($user['role'] ?? 'CUSTOMER');
                                    $accountStatus = normalizeAccountStatus($user['status'] ?? 'Active');
                                    $statusBadgeClass = $accountStatus === 'Active' ? 'done' : 'cancelled';
                                    $roleBadgeClass = $roleValue === 'ADMIN' ? 'progress' : 'unpaid';
                                    $isSelected = (int) ($user['user_id'] ?? 0) === (int) ($selectedUser['user_id'] ?? 0);
                                    ?>
                                    <tr class="<?php echo $isSelected ? 'active-row' : ''; ?>">
                                        <td data-label="User">
                                            <strong><?php echo htmlspecialchars((string) ($user['name'] ?? 'Unnamed User')); ?></strong>
                                            <span class="table-subtext">User #<?php echo (int) ($user['user_id'] ?? 0); ?><?php echo (int) ($user['user_id'] ?? 0) === $adminId ? ' | You' : ''; ?></span>
                                        </td>
                                        <td data-label="Phone">
                                            <?php echo htmlspecialchars((string) ($user['phone_number'] ?? 'No phone number')); ?>
                                        </td>
                                        <td data-label="Role">
                                            <span class="badge <?php echo $roleBadgeClass; ?>"><?php echo htmlspecialchars($roleValue); ?></span>
                                        </td>
                                        <td data-label="Status">
                                            <span class="badge <?php echo $statusBadgeClass; ?>"><?php echo htmlspecialchars($accountStatus); ?></span>
                                        </td>
                                        <td data-label="Orders">
                                            <?php echo (int) ($user['total_orders'] ?? 0); ?>
                                        </td>
                                        <td data-label="Last Login">
                                            <?php echo htmlspecialchars(formatPortalDate($user['last_login'] ?? null, 'No login yet')); ?>
                                        </td>
                                        <td data-label="Latest Order">
                                            <?php echo htmlspecialchars(formatPortalDate($user['latest_order_date'] ?? null, 'No order activity')); ?>
                                        </td>
                                        <td data-label="Actions">
                                            <div class="table-actions">
                                                <a class="secondary-btn" href="manage_users.php?search=<?php echo urlencode($search); ?>&role=<?php echo urlencode($roleFilter); ?>&account_status=<?php echo urlencode($statusFilter); ?>&edit=<?php echo (int) ($user['user_id'] ?? 0); ?>">Edit Details</a>

                                                <form method="POST">
                                                    <input type="hidden" name="action" value="toggle_status">
                                                    <input type="hidden" name="user_id" value="<?php echo (int) ($user['user_id'] ?? 0); ?>">
                                                    <input type="hidden" name="next_status" value="<?php echo $accountStatus === 'Active' ? 'Inactive' : 'Active'; ?>">
                                                    <button type="submit" class="secondary-btn"><?php echo $accountStatus === 'Active' ? 'Deactivate' : 'Activate'; ?></button>
                                                </form>
                                            </div>
                                        </td>
                                    </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                <?php else: ?>
                    <div class="empty-state">
                        <h4>No users found</h4>
                        <p>Adjust the search term or filters to show more accounts.</p>
                    </div>
                <?php endif; ?>
            </div>

        </div>
    </div>
</div>

<div class="popup<?php echo $showCreateModal ? ' open' : ''; ?>" id="addUserModal" aria-hidden="<?php echo $showCreateModal ? 'false' : 'true'; ?>">
    <div class="popup-content pos">
        <div class="order-form-head">
            <div>
                <h3>Add User</h3>
                <p>Create a new admin or customer account.</p>
            </div>
            <button type="button" class="modal-close-btn" id="closeAddUserModal" aria-label="Close add user form">&times;</button>
        </div>

        <form method="POST" class="profile-form">
            <input type="hidden" name="action" value="save_user">
            <input type="hidden" name="user_id" value="0">

            <div class="order-form-section">
                <label for="createUserName">Name</label>
                <input class="form-input" id="createUserName" type="text" name="name" required>
            </div>

            <div class="order-form-section">
                <label for="createUserPhone">Phone Number</label>
                <input class="form-input" id="createUserPhone" type="text" name="phone_number" maxlength="11" required>
            </div>

            <div class="order-form-section">
                <label for="createUserRole">Role</label>
                <select class="form-input" id="createUserRole" name="role">
                    <option value="CUSTOMER">Customer</option>
                    <option value="ADMIN">Admin</option>
                </select>
            </div>

            <div class="order-form-section">
                <label for="createUserStatus">Account Status</label>
                <select class="form-input" id="createUserStatus" name="status">
                    <option value="Active">Active</option>
                    <option value="Inactive">Inactive</option>
                </select>
            </div>

            <div class="order-form-section">
                <label for="createUserPassword">Password</label>
                <input class="form-input" id="createUserPassword" type="password" name="password" minlength="8" required>
            </div>

            <button type="submit" class="form-btn">Create User</button>
        </form>
    </div>
</div>

<?php if ($selectedUser): ?>
<div class="popup open" id="editUserModal" aria-hidden="false">
    <div class="popup-content pos">
        <div class="order-form-head">
            <div>
                <h3>Edit User</h3>
                <p>Update account details, reset the password, or remove the account.</p>
            </div>
            <button type="button" class="modal-close-btn" id="closeEditUserModal" aria-label="Close edit user form">&times;</button>
        </div>

        <form method="POST" class="profile-form">
            <input type="hidden" name="action" value="save_user">
            <input type="hidden" name="user_id" value="<?php echo (int) ($formUser['user_id'] ?? 0); ?>">

            <div class="order-form-section">
                <label for="userName">Name</label>
                <input class="form-input" id="userName" type="text" name="name" value="<?php echo htmlspecialchars((string) ($formUser['name'] ?? '')); ?>" required>
            </div>

            <div class="order-form-section">
                <label for="userPhone">Phone Number</label>
                <input class="form-input" id="userPhone" type="text" name="phone_number" maxlength="11" value="<?php echo htmlspecialchars((string) ($formUser['phone_number'] ?? '')); ?>" required>
            </div>

            <div class="order-form-section">
                <label for="userRole">Role</label>
                <select class="form-input" id="userRole" name="role">
                    <option value="CUSTOMER"<?php echo normalizeUserRole($formUser['role'] ?? 'CUSTOMER') === 'CUSTOMER' ? ' selected' : ''; ?>>Customer</option>
                    <option value="ADMIN"<?php echo normalizeUserRole($formUser['role'] ?? 'CUSTOMER') === 'ADMIN' ? ' selected' : ''; ?>>Admin</option>
                </select>
            </div>

            <div class="order-form-section">
                <label for="userStatus">Account Status</label>
                <select class="form-input" id="userStatus" name="status">
                    <option value="Active"<?php echo normalizeAccountStatus($formUser['status'] ?? 'Active') === 'Active' ? ' selected' : ''; ?>>Active</option>
                    <option value="Inactive"<?php echo normalizeAccountStatus($formUser['status'] ?? 'Active') === 'Inactive' ? ' selected' : ''; ?>>Inactive</option>
                </select>
            </div>

            <div class="order-form-section">
                <label for="userPassword">New Password (Optional)</label>
                <input class="form-input" id="userPassword" type="password" name="password" minlength="8">
            </div>

            <button type="submit" class="form-btn">Save Changes</button>
        </form>

        <div class="service-panel">
            <span class="panel-label">Password Reset</span>
            <form method="POST" class="profile-form">
                <input type="hidden" name="action" value="reset_password">
                <input type="hidden" name="user_id" value="<?php echo (int) ($selectedUser['user_id'] ?? 0); ?>">

                <div class="order-form-section">
                    <label for="resetPassword">Replacement Password</label>
                    <input class="form-input" id="resetPassword" type="password" name="new_password" minlength="8" required>
                </div>

                <button type="submit" class="form-btn">Reset Password</button>
            </form>
        </div>

        <div class="service-panel">
            <span class="panel-label">Delete Account</span>
            <form method="POST" class="delete-form" onsubmit="return confirm('Delete this user account permanently?');">
                <input type="hidden" name="action" value="delete_user">
                <input type="hidden" name="user_id" value="<?php echo (int) ($selectedUser['user_id'] ?? 0); ?>">
                <button type="submit" class="secondary-btn danger-btn">Delete User</button>
            </form>
        </div>
    </div>
</div>
<?php endif; ?>

<script>
const addUserModal = document.getElementById('addUserModal');
const openAddUserModalButton = document.getElementById('openAddUserModal');
const closeAddUserModalButton = document.getElementById('closeAddUserModal');
const editUserModal = document.getElementById('editUserModal');
const closeEditUserModalButton = document.getElementById('closeEditUserModal');

// ===== SECTION: Helper Functions =====
function clearModalQueryParam(paramName) {
    const url = new URL(window.location.href);
    url.searchParams.delete(paramName);
    window.history.replaceState({}, '', url.toString());
}

function openAddUserModal() {
    if (!addUserModal) {
        return;
    }

    addUserModal.classList.add('open');
    addUserModal.setAttribute('aria-hidden', 'false');
    document.body.classList.add('modal-open');
}

function closeAddUserModal() {
    if (!addUserModal) {
        return;
    }

    addUserModal.classList.remove('open');
    addUserModal.setAttribute('aria-hidden', 'true');
    if (!editUserModal || !editUserModal.classList.contains('open')) {
        document.body.classList.remove('modal-open');
    }
    clearModalQueryParam('create');
}

function closeEditUserModal() {
    if (!editUserModal) {
        return;
    }

    editUserModal.classList.remove('open');
    editUserModal.setAttribute('aria-hidden', 'true');
    if (!addUserModal || !addUserModal.classList.contains('open')) {
        document.body.classList.remove('modal-open');
    }
    clearModalQueryParam('edit');
}

if (openAddUserModalButton) {
    openAddUserModalButton.addEventListener('click', openAddUserModal);
}

if (closeAddUserModalButton) {
    closeAddUserModalButton.addEventListener('click', closeAddUserModal);
}

if (closeEditUserModalButton) {
    closeEditUserModalButton.addEventListener('click', closeEditUserModal);
}

if ((addUserModal && addUserModal.classList.contains('open')) || (editUserModal && editUserModal.classList.contains('open'))) {
    document.body.classList.add('modal-open');
}

if (addUserModal) {
    addUserModal.addEventListener('click', (event) => {
        if (event.target === addUserModal) {
            closeAddUserModal();
        }
    });
}

if (editUserModal) {
    editUserModal.addEventListener('click', (event) => {
        if (event.target === editUserModal) {
            closeEditUserModal();
        }
    });
}

document.addEventListener('keydown', (event) => {
    if (event.key === 'Escape') {
        closeAddUserModal();
        closeEditUserModal();
    }
});
</script>
</body>
</html>
