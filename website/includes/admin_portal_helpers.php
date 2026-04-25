<?php
// ===== SECTION: Shared Helper Setup =====

require_once __DIR__ . '/customer_portal_helpers.php';

// ===== SECTION: Admin Session and Navigation Helpers =====
function isAdminSessionRole(?string $role): bool
{
    return strtoupper(trim((string) $role)) === 'ADMIN';
}

function requireAdminSession(): void
{
    if (!isset($_SESSION['user_id']) || !isAdminSessionRole($_SESSION['role'] ?? null)) {
        header('Location: index.php');
        exit();
    }
}

function adminMenuItems(): array
{
    return [
        'admin_dashboard.php' => 'Dashboard',
        'manage_users.php' => 'Manage Users',
        'manage_orders.php' => 'Manage Orders',
        'reports.php' => 'Reports',
        'inventory.php' => 'Inventory',
        'settings.php' => 'Settings',
    ];
}

function renderAdminSidebar(string $activeFile): void
{
    $menuItems = adminMenuItems();
    ?>
    <div class="sidebar">
        <div class="logo">
            <img src="assets/images/logo.png" alt="Sure Clean Laundry Hub">
        </div>

        <div class="menu">
            <?php foreach ($menuItems as $file => $label): ?>
                <div
                    class="menu-item<?php echo $file === $activeFile ? ' active' : ''; ?>"
                    onclick="window.location.href='<?php echo htmlspecialchars($file); ?>'"
                >
                    <?php echo htmlspecialchars($label); ?>
                </div>
            <?php endforeach; ?>
        </div>

        <div class="logout" onclick="window.location.href='logout.php'">Log Out</div>
    </div>
    <?php
}

function adminSetFlash(string $type, string $message): void
{
    $_SESSION['admin_flash'] = [
        'type' => $type === 'error' ? 'error' : 'success',
        'message' => $message,
    ];
}

function adminGetFlash(): ?array
{
    $flash = $_SESSION['admin_flash'] ?? null;
    unset($_SESSION['admin_flash']);

    return is_array($flash) ? $flash : null;
}

function normalizeUserRole(?string $role): string
{
    return strtoupper(trim((string) $role)) === 'ADMIN' ? 'ADMIN' : 'CUSTOMER';
}

function normalizeAccountStatus(?string $status): string
{
    return strtolower(trim((string) $status)) === 'inactive' ? 'Inactive' : 'Active';
}

// ===== SECTION: Admin Schema Helpers =====
function ensureAdminPortalSchema(mysqli $conn): void
{
    ensureCustomerPortalSchema($conn);

    if (tableExists($conn, 'users')) {
        ensureColumn($conn, 'users', 'role', "role VARCHAR(20) NOT NULL DEFAULT 'CUSTOMER'");
        ensureColumn($conn, 'users', 'status', "status VARCHAR(20) NOT NULL DEFAULT 'Active'");
        ensureColumn($conn, 'users', 'created_at', 'created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP');
        ensureColumn($conn, 'users', 'updated_at', 'updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP');

        $conn->query("UPDATE users SET role = 'CUSTOMER' WHERE role IS NULL OR TRIM(role) = ''");
        $conn->query("UPDATE users SET status = 'Active' WHERE status IS NULL OR TRIM(status) = ''");
    }

    if (tableExists($conn, 'orders')) {
        ensureColumn($conn, 'orders', 'order_date', 'order_date DATETIME NULL');
        ensureColumn($conn, 'orders', 'due_date', 'due_date DATETIME NULL');
        ensureColumn($conn, 'orders', 'status', "status VARCHAR(50) NOT NULL DEFAULT 'Placed'");
        ensureColumn($conn, 'orders', 'payment_status', "payment_status VARCHAR(50) NOT NULL DEFAULT 'Pending'");
        ensureColumn($conn, 'orders', 'payment_method', "payment_method VARCHAR(30) NOT NULL DEFAULT 'Cash'");
    }

    $conn->query(
        "CREATE TABLE IF NOT EXISTS inventory_items (
            inventory_id INT AUTO_INCREMENT PRIMARY KEY,
            item_name VARCHAR(120) NOT NULL,
            quantity DECIMAL(10,2) NOT NULL DEFAULT 0,
            unit VARCHAR(30) NOT NULL,
            low_stock_threshold DECIMAL(10,2) NOT NULL DEFAULT 5,
            created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
            updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4"
    );

    if (tableExists($conn, 'inventory_items')) {
        ensureColumn($conn, 'inventory_items', 'item_name', 'item_name VARCHAR(120) NOT NULL');
        ensureColumn($conn, 'inventory_items', 'quantity', 'quantity DECIMAL(10,2) NOT NULL DEFAULT 0');
        ensureColumn($conn, 'inventory_items', 'unit', 'unit VARCHAR(30) NOT NULL');
        ensureColumn($conn, 'inventory_items', 'low_stock_threshold', 'low_stock_threshold DECIMAL(10,2) NOT NULL DEFAULT 5');
        ensureColumn($conn, 'inventory_items', 'created_at', 'created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP');
        ensureColumn($conn, 'inventory_items', 'updated_at', 'updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP');
    }

    $conn->query(
        "CREATE TABLE IF NOT EXISTS inventory_history (
            history_id INT AUTO_INCREMENT PRIMARY KEY,
            inventory_id INT NOT NULL,
            admin_id INT NULL,
            action_type VARCHAR(30) NOT NULL,
            quantity_before DECIMAL(10,2) NOT NULL DEFAULT 0,
            quantity_change DECIMAL(10,2) NOT NULL DEFAULT 0,
            quantity_after DECIMAL(10,2) NOT NULL DEFAULT 0,
            note TEXT NULL,
            created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4"
    );

    if (tableExists($conn, 'inventory_history')) {
        ensureColumn($conn, 'inventory_history', 'inventory_id', 'inventory_id INT NOT NULL');
        ensureColumn($conn, 'inventory_history', 'admin_id', 'admin_id INT NULL');
        ensureColumn($conn, 'inventory_history', 'action_type', "action_type VARCHAR(30) NOT NULL DEFAULT 'adjustment'");
        ensureColumn($conn, 'inventory_history', 'quantity_before', 'quantity_before DECIMAL(10,2) NOT NULL DEFAULT 0');
        ensureColumn($conn, 'inventory_history', 'quantity_change', 'quantity_change DECIMAL(10,2) NOT NULL DEFAULT 0');
        ensureColumn($conn, 'inventory_history', 'quantity_after', 'quantity_after DECIMAL(10,2) NOT NULL DEFAULT 0');
        ensureColumn($conn, 'inventory_history', 'note', 'note TEXT NULL');
        ensureColumn($conn, 'inventory_history', 'created_at', 'created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP');
        ensureIndex($conn, 'inventory_history', 'idx_inventory_history_item_date', 'INDEX idx_inventory_history_item_date (inventory_id, created_at)');
    }

    $conn->query(
        "CREATE TABLE IF NOT EXISTS system_settings (
            setting_key VARCHAR(100) PRIMARY KEY,
            setting_value LONGTEXT NULL,
            updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4"
    );
}

function getSettingValue(mysqli $conn, string $key, string $default = ''): string
{
    if (!tableExists($conn, 'system_settings')) {
        return $default;
    }

    $escapedKey = $conn->real_escape_string($key);
    $result = $conn->query(
        "SELECT setting_value
         FROM system_settings
         WHERE setting_key = '{$escapedKey}'
         LIMIT 1"
    );

    if (!$result instanceof mysqli_result || $result->num_rows === 0) {
        return $default;
    }

    $row = $result->fetch_assoc();

    return isset($row['setting_value']) ? (string) $row['setting_value'] : $default;
}

// ===== SECTION: Settings Helpers =====
function getSettingsMap(mysqli $conn, array $defaults): array
{
    $settings = [];

    foreach ($defaults as $key => $default) {
        $settings[$key] = getSettingValue($conn, (string) $key, (string) $default);
    }

    return $settings;
}

function saveSettingValue(mysqli $conn, string $key, string $value): void
{
    $escapedKey = $conn->real_escape_string($key);
    $escapedValue = $conn->real_escape_string($value);

    $conn->query(
        "INSERT INTO system_settings (setting_key, setting_value)
         VALUES ('{$escapedKey}', '{$escapedValue}')
         ON DUPLICATE KEY UPDATE
            setting_value = VALUES(setting_value)"
    );
}

function adminOrderStatuses(): array
{
    return [
        'Placed' => 'Pending',
        'In Progress' => 'Washing',
        'Ready' => 'Ready',
        'Completed' => 'Completed',
        'Cancelled' => 'Cancelled',
    ];
}

function adminUiStatusKey(string $dbStatus): string
{
    $normalized = strtolower(trim($dbStatus));

    return match ($normalized) {
        'placed' => 'pending',
        'in progress' => 'washing',
        'ready' => 'ready',
        'completed' => 'completed',
        'cancelled' => 'cancelled',
        default => 'all',
    };
}

function adminUiFilterToDbStatuses(string $filter): array
{
    return match (strtolower(trim($filter))) {
        'pending' => ['Placed'],
        'washing', 'ongoing' => ['In Progress'],
        'ready' => ['Ready'],
        'completed' => ['Completed'],
        'cancelled' => ['Cancelled'],
        default => [],
    };
}

function canTransitionOrderStatus(string $currentStatus, string $nextStatus): bool
{
    if ($currentStatus === $nextStatus) {
        return true;
    }

    $allowedTransitions = [
        'Placed' => ['In Progress', 'Cancelled'],
        'In Progress' => ['Ready'],
        'Ready' => ['Completed'],
        'Completed' => [],
        'Cancelled' => [],
    ];

    return in_array($nextStatus, $allowedTransitions[$currentStatus] ?? [], true);
}

function getAvailableNextStatuses(string $currentStatus): array
{
    $options = ['Placed', 'In Progress', 'Ready', 'Completed', 'Cancelled'];

    return array_values(
        array_filter(
            $options,
            static fn (string $status): bool => canTransitionOrderStatus($currentStatus, $status)
        )
    );
}

function getNextOrderStatuses(string $currentStatus): array
{
    $allowedTransitions = [
        'Placed' => ['In Progress', 'Cancelled'],
        'In Progress' => ['Ready'],
        'Ready' => ['Completed'],
        'Completed' => [],
        'Cancelled' => [],
    ];

    return $allowedTransitions[$currentStatus] ?? [];
}

function getAdminOrderActionLabel(string $nextStatus): string
{
    return match ($nextStatus) {
        'In Progress' => 'Start Washing',
        'Ready' => 'Mark Ready',
        'Completed' => 'Complete',
        'Cancelled' => 'Cancel',
        default => adminOrderStatuses()[$nextStatus] ?? $nextStatus,
    };
}

function applyAdminOrderStatusUpdate(mysqli $conn, int $orderId, string $nextStatus): array
{
    $allowedStatuses = array_keys(adminOrderStatuses());

    if (!in_array($nextStatus, $allowedStatuses, true)) {
        return ['ok' => false, 'message' => 'Status must match one of the predefined workflow values.'];
    }

    $orderResult = $conn->query(
        "SELECT order_id, user_id, status
         FROM orders
         WHERE order_id = {$orderId}
         LIMIT 1"
    );
    $order = $orderResult instanceof mysqli_result ? $orderResult->fetch_assoc() : null;

    if (!$order) {
        return ['ok' => false, 'message' => 'Order ID does not exist.'];
    }

    $currentStatus = (string) ($order['status'] ?? 'Placed');
    if (!canTransitionOrderStatus($currentStatus, $nextStatus) || $currentStatus === $nextStatus) {
        return ['ok' => false, 'message' => 'That status change is not allowed in the current workflow.'];
    }

    $conn->query(
        "UPDATE orders
         SET status = '" . $conn->real_escape_string($nextStatus) . "'
         WHERE order_id = {$orderId}"
    );

    $userId = (int) ($order['user_id'] ?? 0);
    if ($userId > 0) {
        $notificationTitle = 'Order updated';
        $notificationMessage = "Order #{$orderId} status is now " . (adminOrderStatuses()[$nextStatus] ?? $nextStatus) . '.';
        $notificationType = 'order_update';

        if ($nextStatus === 'In Progress') {
            $notificationTitle = 'Order is washing';
            $notificationMessage = "Order #{$orderId} is now being processed.";
            $notificationType = 'order_progress';
        }

        if ($nextStatus === 'Ready') {
            $notificationTitle = 'Order ready';
            $notificationMessage = "Order #{$orderId} is ready for pickup or completion.";
            $notificationType = 'order_ready';
        }

        if ($nextStatus === 'Completed') {
            $notificationTitle = 'Order completed';
            $notificationMessage = "Order #{$orderId} has been completed successfully.";
            $notificationType = 'order_completed';
        }

        if ($nextStatus === 'Cancelled') {
            $notificationTitle = 'Order cancelled';
            $notificationMessage = "Order #{$orderId} has been cancelled.";
            $notificationType = 'order_cancelled';
        }

        createNotificationEntry(
            $conn,
            $userId,
            $orderId,
            $notificationTitle,
            $notificationMessage,
            $notificationType,
            "order:{$orderId}:admin_status:" . strtolower(str_replace(' ', '_', $nextStatus))
        );
    }

    return ['ok' => true, 'message' => 'Order status updated successfully.', 'current_status' => $nextStatus];
}

function applyAdminOrderPaymentUpdate(mysqli $conn, int $orderId, string $nextPaymentStatus = 'Paid'): array
{
    $normalizedStatus = strtolower(trim($nextPaymentStatus));

    if ($normalizedStatus !== 'paid') {
        return ['ok' => false, 'message' => 'Only the Paid payment status can be applied from the admin dashboard.'];
    }

    $orderResult = $conn->query(
        "SELECT order_id, user_id, status, payment_status
         FROM orders
         WHERE order_id = {$orderId}
         LIMIT 1"
    );
    $order = $orderResult instanceof mysqli_result ? $orderResult->fetch_assoc() : null;

    if (!$order) {
        return ['ok' => false, 'message' => 'Order ID does not exist.'];
    }

    $currentPaymentStatus = strtolower(trim((string) ($order['payment_status'] ?? 'Pending')));
    $currentOrderStatus = (string) ($order['status'] ?? 'Placed');

    if ($currentPaymentStatus === 'paid') {
        return ['ok' => false, 'message' => 'Order is already marked as paid.'];
    }

    if ($currentOrderStatus === 'Cancelled') {
        return ['ok' => false, 'message' => 'Cancelled orders cannot be marked as paid.'];
    }

    $conn->query(
        "UPDATE orders
         SET payment_status = 'Paid'
         WHERE order_id = {$orderId}"
    );

    $userId = (int) ($order['user_id'] ?? 0);
    if ($userId > 0) {
        createNotificationEntry(
            $conn,
            $userId,
            $orderId,
            'Payment confirmed',
            "Payment for Order #{$orderId} has been marked as paid by the shop.",
            'payment_update',
            "order:{$orderId}:admin_payment_paid"
        );
    }

    return ['ok' => true, 'message' => 'Order payment marked as paid successfully.', 'payment_status' => 'Paid'];
}

function recordInventoryHistory(
    mysqli $conn,
    int $inventoryId,
    ?int $adminId,
    string $actionType,
    float $before,
    float $change,
    float $after,
    string $note = ''
): void {
    if (!tableExists($conn, 'inventory_history')) {
        return;
    }

    $escapedAction = $conn->real_escape_string($actionType);
    $escapedNote = $conn->real_escape_string($note);
    $adminIdSql = $adminId === null ? 'NULL' : (string) $adminId;

    $conn->query(
        "INSERT INTO inventory_history (
            inventory_id,
            admin_id,
            action_type,
            quantity_before,
            quantity_change,
            quantity_after,
            note
        ) VALUES (
            {$inventoryId},
            {$adminIdSql},
            '{$escapedAction}',
            {$before},
            {$change},
            {$after},
            '{$escapedNote}'
        )"
    );
}

function formatQuantityValue($value): string
{
    $formatted = number_format((float) $value, 2);

    return rtrim(rtrim($formatted, '0'), '.');
}

function uploadBrandAsset(array $file): ?string
{
    $allowedExtensions = ['jpg', 'jpeg', 'png', 'webp'];
    $fileError = (int) ($file['error'] ?? UPLOAD_ERR_NO_FILE);
    $originalName = (string) ($file['name'] ?? '');
    $tmpName = (string) ($file['tmp_name'] ?? '');
    $extension = strtolower(pathinfo($originalName, PATHINFO_EXTENSION));

    if ($fileError !== UPLOAD_ERR_OK || !in_array($extension, $allowedExtensions, true)) {
        return null;
    }

    $directory = __DIR__ . '/uploads/branding';
    if (!is_dir($directory)) {
        mkdir($directory, 0777, true);
    }

    $relativePath = 'uploads/branding/logo_' . uniqid('', true) . '.' . $extension;
    $destination = __DIR__ . '/' . $relativePath;

    if (!move_uploaded_file($tmpName, $destination)) {
        return null;
    }

    return $relativePath;
}
