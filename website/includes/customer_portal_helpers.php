<?php
// ===== SECTION: Shared Helper Setup =====

// ===== SECTION: Asset and Database Helpers =====
function portalAssetPath(string $relativePath): string
{
    return 'assets/' . ltrim($relativePath, '/');
}

function tableExists(mysqli $conn, string $table): bool
{
    $escapedTable = $conn->real_escape_string($table);
    $result = $conn->query("SHOW TABLES LIKE '{$escapedTable}'");

    return $result instanceof mysqli_result && $result->num_rows > 0;
}

function columnExists(mysqli $conn, string $table, string $column): bool
{
    if (!tableExists($conn, $table)) {
        return false;
    }

    $escapedColumn = $conn->real_escape_string($column);
    $result = $conn->query("SHOW COLUMNS FROM `{$table}` LIKE '{$escapedColumn}'");

    return $result instanceof mysqli_result && $result->num_rows > 0;
}

function indexExists(mysqli $conn, string $table, string $indexName): bool
{
    if (!tableExists($conn, $table)) {
        return false;
    }

    $escapedIndex = $conn->real_escape_string($indexName);
    $result = $conn->query("SHOW INDEX FROM `{$table}` WHERE Key_name = '{$escapedIndex}'");

    return $result instanceof mysqli_result && $result->num_rows > 0;
}

function ensureColumn(mysqli $conn, string $table, string $column, string $definition): void
{
    if (!columnExists($conn, $table, $column)) {
        $conn->query("ALTER TABLE `{$table}` ADD COLUMN {$definition}");
    }
}

function ensureIndex(mysqli $conn, string $table, string $indexName, string $definition): void
{
    if (!indexExists($conn, $table, $indexName)) {
        $conn->query("ALTER TABLE `{$table}` ADD {$definition}");
    }
}

function resolveOwnerColumn(mysqli $conn, string $table): ?string
{
    if (!tableExists($conn, $table)) {
        return null;
    }

    if (columnExists($conn, $table, 'customer_id')) {
        return 'customer_id';
    }

    if (columnExists($conn, $table, 'user_id')) {
        return 'user_id';
    }

    return null;
}

// ===== SECTION: Customer Schema Helpers =====
function ensureCustomerPortalSchema(mysqli $conn): void
{
    if (tableExists($conn, 'users')) {
        ensureColumn($conn, 'users', 'address', 'address VARCHAR(255) NULL');
        ensureColumn($conn, 'users', 'profile_picture', 'profile_picture VARCHAR(255) NULL');
        ensureColumn($conn, 'users', 'last_login', 'last_login DATETIME NULL');
    }

    $conn->query(
        "CREATE TABLE IF NOT EXISTS notifications (
            notification_id INT AUTO_INCREMENT PRIMARY KEY,
            customer_id INT NOT NULL,
            order_id INT NULL,
            title VARCHAR(150) NOT NULL,
            message TEXT NOT NULL,
            type VARCHAR(50) NOT NULL DEFAULT 'general',
            reference_key VARCHAR(190) DEFAULT NULL,
            is_read TINYINT(1) NOT NULL DEFAULT 0,
            created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
            updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4"
    );

    if (tableExists($conn, 'notifications')) {
        ensureColumn($conn, 'notifications', 'customer_id', 'customer_id INT NOT NULL DEFAULT 0');
        ensureColumn($conn, 'notifications', 'order_id', 'order_id INT NULL');
        ensureColumn($conn, 'notifications', 'title', 'title VARCHAR(150) NOT NULL DEFAULT \'Notification\'');
        ensureColumn($conn, 'notifications', 'message', 'message TEXT NOT NULL');
        ensureColumn($conn, 'notifications', 'type', 'type VARCHAR(50) NOT NULL DEFAULT \'general\'');
        ensureColumn($conn, 'notifications', 'reference_key', 'reference_key VARCHAR(190) NULL');
        ensureColumn($conn, 'notifications', 'is_read', 'is_read TINYINT(1) NOT NULL DEFAULT 0');
        ensureColumn($conn, 'notifications', 'created_at', 'created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP');
        ensureColumn($conn, 'notifications', 'updated_at', 'updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP');
        ensureIndex($conn, 'notifications', 'idx_notifications_customer_read_date', 'INDEX idx_notifications_customer_read_date (customer_id, is_read, created_at)');
        ensureIndex($conn, 'notifications', 'uniq_notifications_reference_key', 'UNIQUE KEY uniq_notifications_reference_key (reference_key)');
    }

    $conn->query(
        "CREATE TABLE IF NOT EXISTS feedback (
            feedback_id INT AUTO_INCREMENT PRIMARY KEY,
            customer_id INT NOT NULL,
            order_id INT NOT NULL,
            rating TINYINT NOT NULL,
            comment TEXT NOT NULL,
            created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
            updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4"
    );

    if (tableExists($conn, 'feedback')) {
        ensureColumn($conn, 'feedback', 'customer_id', 'customer_id INT NOT NULL DEFAULT 0');
        ensureColumn($conn, 'feedback', 'order_id', 'order_id INT NOT NULL DEFAULT 0');
        ensureColumn($conn, 'feedback', 'rating', 'rating TINYINT NOT NULL DEFAULT 5');
        ensureColumn($conn, 'feedback', 'comment', 'comment TEXT NOT NULL');
        ensureColumn($conn, 'feedback', 'created_at', 'created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP');
        ensureColumn($conn, 'feedback', 'updated_at', 'updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP');
        ensureIndex($conn, 'feedback', 'uniq_feedback_customer_order', 'UNIQUE KEY uniq_feedback_customer_order (customer_id, order_id)');
        ensureIndex($conn, 'feedback', 'idx_feedback_customer', 'INDEX idx_feedback_customer (customer_id)');
        ensureIndex($conn, 'feedback', 'idx_feedback_order', 'INDEX idx_feedback_order (order_id)');
    }
}

function normalizePaymentMethod(?string $paymentMethod): string
{
    return $paymentMethod === 'GCash' ? 'GCash' : 'Cash';
}

function stripPaymentMethodFromDescription(string $description): string
{
    return preg_replace('/\s*\[Payment:\s*(Cash|GCash)\]\s*$/i', '', $description) ?? $description;
}

function getOrderPaymentMethod(array $order): string
{
    if (!empty($order['payment_method'])) {
        return normalizePaymentMethod((string) $order['payment_method']);
    }

    if (!empty($order['order_description']) && preg_match('/\[Payment:\s*(Cash|GCash)\]/i', (string) $order['order_description'], $matches)) {
        return normalizePaymentMethod($matches[1]);
    }

    return 'Cash';
}

function describeOrderStatus(string $status): array
{
    $normalized = strtolower(trim($status));

    if ($normalized === 'placed') {
        return ['label' => 'Pending', 'class' => 'unpaid', 'detail' => 'Waiting for processing'];
    }

    if ($normalized === 'in progress' || $normalized === 'ready') {
        return ['label' => 'Ongoing', 'class' => 'progress', 'detail' => 'Laundry is being handled'];
    }

    if ($normalized === 'completed') {
        return ['label' => 'Completed', 'class' => 'done', 'detail' => 'Ready for review'];
    }

    if ($normalized === 'cancelled') {
        return ['label' => 'Cancelled', 'class' => 'cancelled', 'detail' => 'Order was cancelled'];
    }

    return ['label' => $status, 'class' => 'progress', 'detail' => 'Status updated'];
}

function describePaymentStatus(string $status): array
{
    $normalized = strtolower(trim($status));

    if ($normalized === 'paid') {
        return ['label' => 'Paid', 'class' => 'done'];
    }

    if ($normalized === 'failed' || $normalized === 'refunded') {
        return ['label' => ucfirst($normalized), 'class' => 'cancelled'];
    }

    return ['label' => 'Pending', 'class' => 'unpaid'];
}

// ===== SECTION: Formatting Helpers =====
function formatPortalDate(?string $value, string $fallback = 'Not available'): string
{
    if (empty($value)) {
        return $fallback;
    }

    $timestamp = strtotime($value);

    return $timestamp ? date('M d, Y h:i A', $timestamp) : $fallback;
}

function formatPortalMoney($amount): string
{
    return 'P' . number_format((float) $amount, 2);
}

function getEstimatedCompletionDate(array $order): string
{
    if (!empty($order['due_date'])) {
        return formatPortalDate((string) $order['due_date'], 'To be announced');
    }

    if (!empty($order['order_date'])) {
        $baseTime = strtotime((string) $order['order_date']);
        if ($baseTime) {
            return date('M d, Y h:i A', strtotime('+2 days', $baseTime));
        }
    }

    return 'To be announced';
}

function parseOrderSummary(string $description): array
{
    $cleanDescription = trim(stripPaymentMethodFromDescription($description));
    $serviceType = $cleanDescription;
    $weightDisplay = 'Not specified';
    $weightValue = null;

    if (preg_match('/^(.+?)(?:\s*-\s*|\s*\()/', $cleanDescription, $matches)) {
        $serviceType = trim($matches[1]);
    }

    if (preg_match('/(\d+(?:\.\d+)?)\s*kg/i', $cleanDescription, $matches)) {
        $weightValue = (float) $matches[1];
        $weightDisplay = rtrim(rtrim(number_format($weightValue, 1), '0'), '.') . ' kg';
    }

    return [
        'description' => $cleanDescription,
        'service_type' => $serviceType !== '' ? $serviceType : 'Laundry Service',
        'weight_display' => $weightDisplay,
        'weight_value' => $weightValue,
    ];
}

// ===== SECTION: Notification Helpers =====
function createNotificationEntry(
    mysqli $conn,
    int $userId,
    ?int $orderId,
    string $title,
    string $message,
    string $type,
    string $referenceKey
): void {
    if (!tableExists($conn, 'notifications')) {
        return;
    }

    $ownerColumn = resolveOwnerColumn($conn, 'notifications');
    if ($ownerColumn === null) {
        return;
    }

    $escapedTitle = $conn->real_escape_string($title);
    $escapedMessage = $conn->real_escape_string($message);
    $escapedType = $conn->real_escape_string($type);
    $escapedReference = $conn->real_escape_string($referenceKey);
    $orderIdSql = $orderId === null ? 'NULL' : (string) $orderId;

    $conn->query(
        "INSERT INTO notifications ({$ownerColumn}, order_id, title, message, type, reference_key, is_read)
         VALUES ({$userId}, {$orderIdSql}, '{$escapedTitle}', '{$escapedMessage}', '{$escapedType}', '{$escapedReference}', 0)
         ON DUPLICATE KEY UPDATE
            title = VALUES(title),
            message = VALUES(message),
            type = VALUES(type),
            order_id = VALUES(order_id)"
    );
}

function syncOrderNotifications(mysqli $conn, int $userId): void
{
    if (!tableExists($conn, 'orders') || !tableExists($conn, 'notifications')) {
        return;
    }

    $ordersResult = $conn->query(
        "SELECT order_id, order_date, due_date, order_description, status
         FROM orders
         WHERE user_id = {$userId}
         ORDER BY order_id DESC"
    );

    if (!$ordersResult instanceof mysqli_result) {
        return;
    }

    while ($order = $ordersResult->fetch_assoc()) {
        $orderId = (int) $order['order_id'];
        $service = parseOrderSummary((string) $order['order_description']);
        $serviceLabel = $service['service_type'];
        $formattedOrderDate = formatPortalDate($order['order_date'] ?? null, 'recently');
        $estimatedDate = getEstimatedCompletionDate($order);

        createNotificationEntry(
            $conn,
            $userId,
            $orderId,
            'Order placed',
            "Order #{$orderId} for {$serviceLabel} was placed on {$formattedOrderDate}.",
            'order_placed',
            "order:{$orderId}:placed"
        );

        $status = (string) ($order['status'] ?? '');

        if ($status === 'In Progress' || $status === 'Ready') {
            createNotificationEntry(
                $conn,
                $userId,
                $orderId,
                'Status updated',
                "Order #{$orderId} is ongoing. Estimated completion: {$estimatedDate}.",
                'status_update',
                "order:{$orderId}:ongoing"
            );
        }

        if ($status === 'Completed') {
            createNotificationEntry(
                $conn,
                $userId,
                $orderId,
                'Order completed',
                "Order #{$orderId} has been completed and is ready for feedback.",
                'order_completed',
                "order:{$orderId}:completed"
            );
        }

        if ($status === 'Cancelled') {
            createNotificationEntry(
                $conn,
                $userId,
                $orderId,
                'Order cancelled',
                "Order #{$orderId} has been cancelled.",
                'order_cancelled',
                "order:{$orderId}:cancelled"
            );
        }
    }
}

function fetchNotifications(mysqli $conn, int $userId, string $filter = 'all', ?int $limit = null): array
{
    if (!tableExists($conn, 'notifications')) {
        return [];
    }

    $ownerColumn = resolveOwnerColumn($conn, 'notifications');
    if ($ownerColumn === null) {
        return [];
    }

    $conditions = ["{$ownerColumn} = {$userId}"];

    if ($filter === 'unread' && columnExists($conn, 'notifications', 'is_read')) {
        $conditions[] = 'is_read = 0';
    }

    $sql = 'SELECT * FROM notifications WHERE ' . implode(' AND ', $conditions) . ' ORDER BY created_at DESC, notification_id DESC';

    if ($limit !== null) {
        $sql .= ' LIMIT ' . (int) $limit;
    }

    $result = $conn->query($sql);

    return $result instanceof mysqli_result ? $result->fetch_all(MYSQLI_ASSOC) : [];
}

function getUnreadNotificationCount(mysqli $conn, int $userId): int
{
    if (!tableExists($conn, 'notifications')) {
        return 0;
    }

    $ownerColumn = resolveOwnerColumn($conn, 'notifications');
    if ($ownerColumn === null) {
        return 0;
    }

    $result = $conn->query(
        "SELECT COUNT(*) AS total
         FROM notifications
         WHERE {$ownerColumn} = {$userId}
           AND is_read = 0"
    );

    $row = $result instanceof mysqli_result ? $result->fetch_assoc() : ['total' => 0];

    return (int) ($row['total'] ?? 0);
}
