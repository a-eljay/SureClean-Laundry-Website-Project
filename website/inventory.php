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
    $inventoryId = (int) ($_POST['inventory_id'] ?? 0);

    if ($action === 'save_item') {
        $itemName = trim((string) ($_POST['item_name'] ?? ''));
        $unit = trim((string) ($_POST['unit'] ?? ''));
        $quantity = (float) ($_POST['quantity'] ?? 0);
        $threshold = (float) ($_POST['low_stock_threshold'] ?? 0);

        if ($itemName === '' || $unit === '') {
            adminSetFlash('error', 'Item name and unit are required.');
            header('Location: inventory.php' . ($inventoryId > 0 ? '?edit=' . $inventoryId : ''));
            exit();
        }

        if ($quantity < 0 || $threshold < 0) {
            adminSetFlash('error', 'Quantity and low-stock threshold cannot be negative.');
            header('Location: inventory.php' . ($inventoryId > 0 ? '?edit=' . $inventoryId : ''));
            exit();
        }

        $escapedName = $conn->real_escape_string($itemName);
        $escapedUnit = $conn->real_escape_string($unit);

        if ($inventoryId > 0) {
            $existingResult = $conn->query(
                "SELECT quantity
                 FROM inventory_items
                 WHERE inventory_id = {$inventoryId}
                 LIMIT 1"
            );
            $existingItem = $existingResult instanceof mysqli_result ? $existingResult->fetch_assoc() : null;
            $previousQuantity = (float) ($existingItem['quantity'] ?? 0);

            $conn->query(
                "UPDATE inventory_items
                 SET item_name = '{$escapedName}',
                     quantity = {$quantity},
                     unit = '{$escapedUnit}',
                     low_stock_threshold = {$threshold}
                 WHERE inventory_id = {$inventoryId}"
            );

            if (abs($previousQuantity - $quantity) > 0.0001) {
                recordInventoryHistory(
                    $conn,
                    $inventoryId,
                    $adminId,
                    'set_quantity',
                    $previousQuantity,
                    $quantity - $previousQuantity,
                    $quantity,
                    'Quantity updated from the inventory form.'
                );
            }

            adminSetFlash('success', 'Inventory item updated successfully.');
            header('Location: inventory.php?edit=' . $inventoryId);
            exit();
        }

        $conn->query(
            "INSERT INTO inventory_items (item_name, quantity, unit, low_stock_threshold)
             VALUES ('{$escapedName}', {$quantity}, '{$escapedUnit}', {$threshold})"
        );

        $newInventoryId = (int) $conn->insert_id;
        recordInventoryHistory(
            $conn,
            $newInventoryId,
            $adminId,
            'create',
            0,
            $quantity,
            $quantity,
            'Item created from the inventory module.'
        );

        adminSetFlash('success', 'Inventory item added successfully.');
        header('Location: inventory.php?edit=' . $newInventoryId);
        exit();
    }

    if ($action === 'adjust_stock' && $inventoryId > 0) {
        $adjustmentMode = trim((string) ($_POST['adjustment_mode'] ?? 'add'));
        $adjustmentAmount = (float) ($_POST['adjustment_amount'] ?? 0);
        $note = trim((string) ($_POST['note'] ?? ''));

        if ($adjustmentAmount <= 0) {
            adminSetFlash('error', 'Stock adjustments must be greater than zero.');
            header('Location: inventory.php?edit=' . $inventoryId);
            exit();
        }

        $itemResult = $conn->query(
            "SELECT quantity
             FROM inventory_items
             WHERE inventory_id = {$inventoryId}
             LIMIT 1"
        );
        $item = $itemResult instanceof mysqli_result ? $itemResult->fetch_assoc() : null;

        if (!$item) {
            adminSetFlash('error', 'Inventory item not found.');
            header('Location: inventory.php');
            exit();
        }

        $before = (float) ($item['quantity'] ?? 0);
        $change = $adjustmentMode === 'deduct' ? -$adjustmentAmount : $adjustmentAmount;
        $after = $before + $change;

        if ($after < 0) {
            adminSetFlash('error', 'Adjustment would reduce quantity below zero.');
            header('Location: inventory.php?edit=' . $inventoryId);
            exit();
        }

        $conn->query(
            "UPDATE inventory_items
             SET quantity = {$after}
             WHERE inventory_id = {$inventoryId}"
        );

        recordInventoryHistory(
            $conn,
            $inventoryId,
            $adminId,
            $adjustmentMode === 'deduct' ? 'usage' : 'restock',
            $before,
            $change,
            $after,
            $note !== '' ? $note : 'Inventory quantity adjusted.'
        );

        adminSetFlash('success', 'Stock level adjusted successfully.');
        header('Location: inventory.php?edit=' . $inventoryId);
        exit();
    }

    if ($action === 'delete_item' && $inventoryId > 0) {
        $conn->query("DELETE FROM inventory_history WHERE inventory_id = {$inventoryId}");
        $conn->query("DELETE FROM inventory_items WHERE inventory_id = {$inventoryId}");

        adminSetFlash('success', 'Inventory item deleted.');
        header('Location: inventory.php');
        exit();
    }
}

$flash = adminGetFlash();
$search = trim((string) ($_GET['search'] ?? ''));
$filter = strtolower(trim((string) ($_GET['filter'] ?? 'all')));
$editInventoryId = (int) ($_GET['edit'] ?? 0);

$allowedFilters = ['all', 'low-stock'];
if (!in_array($filter, $allowedFilters, true)) {
    $filter = 'all';
}

$conditions = [];
if ($search !== '') {
    $escapedSearch = $conn->real_escape_string($search);
    $conditions[] = "i.item_name LIKE '%{$escapedSearch}%'";
}

if ($filter === 'low-stock') {
    $conditions[] = 'i.quantity <= i.low_stock_threshold';
}

$whereSql = $conditions ? 'WHERE ' . implode(' AND ', $conditions) : '';

$itemsResult = $conn->query(
    "SELECT
        i.*,
        (SELECT COUNT(*) FROM inventory_history h WHERE h.inventory_id = i.inventory_id) AS history_count
     FROM inventory_items i
     {$whereSql}
     ORDER BY
        CASE WHEN i.quantity <= i.low_stock_threshold THEN 0 ELSE 1 END,
        i.item_name ASC"
);
$items = $itemsResult instanceof mysqli_result ? $itemsResult->fetch_all(MYSQLI_ASSOC) : [];

$selectedItem = null;
if ($editInventoryId > 0) {
    $selectedResult = $conn->query(
        "SELECT *
         FROM inventory_items
         WHERE inventory_id = {$editInventoryId}
         LIMIT 1"
    );
    $selectedItem = $selectedResult instanceof mysqli_result ? $selectedResult->fetch_assoc() : null;
}

if (!$selectedItem && $items) {
    $selectedItem = $items[0];
}

$history = [];
if ($selectedItem) {
    $historyResult = $conn->query(
        "SELECT *
         FROM inventory_history
         WHERE inventory_id = " . (int) $selectedItem['inventory_id'] . "
         ORDER BY created_at DESC, history_id DESC
         LIMIT 8"
    );
    $history = $historyResult instanceof mysqli_result ? $historyResult->fetch_all(MYSQLI_ASSOC) : [];
}

$summaryResult = $conn->query(
    "SELECT
        COUNT(*) AS total_items,
        SUM(CASE WHEN quantity <= low_stock_threshold THEN 1 ELSE 0 END) AS low_stock_items,
        COALESCE(SUM(quantity), 0) AS total_units
     FROM inventory_items"
);
$summary = $summaryResult instanceof mysqli_result ? $summaryResult->fetch_assoc() : [];

$formItem = $selectedItem ?: [
    'inventory_id' => 0,
    'item_name' => '',
    'quantity' => 0,
    'unit' => '',
    'low_stock_threshold' => 5,
];
// ===== SECTION: Page Data and HTML Output =====
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Inventory</title>
    <link rel="stylesheet" href="assets/css/dashboard.css">
</head>
<body class="admin-portal inventory-page">
<div class="container">
    <?php renderAdminSidebar('inventory.php'); ?>

    <div class="main">
        <div class="top top-with-tools">
            <div>
                <h1>Inventory</h1>
                <p>Inventory control</p>
            </div>

            <div class="top-tools">
                <form method="GET" class="top-search">
                    <input type="text" name="search" value="<?php echo htmlspecialchars($search); ?>" placeholder="Search inventory item">
                    <input type="hidden" name="filter" value="<?php echo htmlspecialchars($filter); ?>">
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
                <span>Total Items</span>
                <strong><?php echo (int) ($summary['total_items'] ?? 0); ?></strong>
                <p>Distinct supply records currently managed in the inventory table.</p>
            </div>

            <div class="stat-card">
                <span>Low Stock Alerts</span>
                <strong><?php echo (int) ($summary['low_stock_items'] ?? 0); ?></strong>
                <p>Items at or below the configured alert threshold.</p>
            </div>

            <div class="stat-card">
                <span>Total Units</span>
                <strong><?php echo htmlspecialchars(formatQuantityValue($summary['total_units'] ?? 0)); ?></strong>
                <p>Combined quantity across all inventory records.</p>
            </div>

            <div class="stat-card">
                <span>History Tracking</span>
                <strong><?php echo $selectedItem ? (int) count($history) : 0; ?></strong>
                <p>Recent stock movements logged for the selected item.</p>
            </div>
        </div>

        <div class="filter-row">
            <?php $baseSearch = 'inventory.php?search=' . urlencode($search); ?>
            <a class="filter-chip<?php echo $filter === 'all' ? ' active' : ''; ?>" href="<?php echo $baseSearch; ?>&filter=all">All Items</a>
            <a class="filter-chip<?php echo $filter === 'low-stock' ? ' active' : ''; ?>" href="<?php echo $baseSearch; ?>&filter=low-stock">Low Stock</a>
        </div>

        <div class="content module-layout">
            <div class="card large">
                <div class="section-head">
                    <div>
                        <h3>Inventory Items</h3>
                    </div>
                </div>

                <?php if ($items): ?>
                    <div class="module-list">
                        <?php foreach ($items as $item): ?>
                            <?php $isLowStock = (float) ($item['quantity'] ?? 0) <= (float) ($item['low_stock_threshold'] ?? 0); ?>
                            <div class="module-record<?php echo $isLowStock ? ' urgent-record' : ''; ?>">
                                <div class="module-record-head">
                                    <div>
                                        <span class="panel-label">Item #<?php echo (int) ($item['inventory_id'] ?? 0); ?><?php echo $isLowStock ? ' • Low Stock' : ''; ?></span>
                                        <h4><?php echo htmlspecialchars((string) ($item['item_name'] ?? 'Inventory Item')); ?></h4>
                                        <p><?php echo htmlspecialchars(formatQuantityValue($item['quantity'] ?? 0)); ?> <?php echo htmlspecialchars((string) ($item['unit'] ?? 'units')); ?> available</p>
                                    </div>

                                    <span class="badge <?php echo $isLowStock ? 'cancelled' : 'done'; ?>">
                                        <?php echo $isLowStock ? 'Low Stock' : 'In Stock'; ?>
                                    </span>
                                </div>

                                <div class="detail-grid">
                                    <div class="detail-chip">
                                        <span>Threshold</span>
                                        <strong><?php echo htmlspecialchars(formatQuantityValue($item['low_stock_threshold'] ?? 0)); ?> <?php echo htmlspecialchars((string) ($item['unit'] ?? 'units')); ?></strong>
                                    </div>
                                    <div class="detail-chip">
                                        <span>History Logs</span>
                                        <strong><?php echo (int) ($item['history_count'] ?? 0); ?></strong>
                                    </div>
                                    <div class="detail-chip">
                                        <span>Last Updated</span>
                                        <strong><?php echo htmlspecialchars(formatPortalDate($item['updated_at'] ?? null, 'Not available')); ?></strong>
                                    </div>
                                </div>

                                <div class="record-actions">
                                    <a class="secondary-btn" href="inventory.php?search=<?php echo urlencode($search); ?>&filter=<?php echo urlencode($filter); ?>&edit=<?php echo (int) ($item['inventory_id'] ?? 0); ?>">View / Edit</a>
                                </div>
                            </div>
                        <?php endforeach; ?>
                    </div>
                <?php else: ?>
                    <div class="empty-state">
                        <h4>No inventory items found</h4>
                        <p>Add a supply item to start tracking stock levels and adjustment history.</p>
                    </div>
                <?php endif; ?>
            </div>

            <div class="right">
                <div class="card">
                    <h3><?php echo $selectedItem ? 'Edit Item' : 'Add Item'; ?></h3>

                    <form method="POST" class="profile-form">
                        <input type="hidden" name="action" value="save_item">
                        <input type="hidden" name="inventory_id" value="<?php echo (int) ($formItem['inventory_id'] ?? 0); ?>">

                        <div class="order-form-section">
                            <label for="itemName">Item Name</label>
                            <input class="form-input" id="itemName" type="text" name="item_name" value="<?php echo htmlspecialchars((string) ($formItem['item_name'] ?? '')); ?>" required>
                        </div>

                        <div class="order-form-section">
                            <label for="itemQuantity">Quantity</label>
                            <input class="form-input" id="itemQuantity" type="number" step="0.01" min="0" name="quantity" value="<?php echo htmlspecialchars((string) ($formItem['quantity'] ?? '0')); ?>" required>
                        </div>

                        <div class="order-form-section">
                            <label for="itemUnit">Unit</label>
                            <input class="form-input" id="itemUnit" type="text" name="unit" value="<?php echo htmlspecialchars((string) ($formItem['unit'] ?? '')); ?>" required>
                        </div>

                        <div class="order-form-section">
                            <label for="itemThreshold">Low Stock Threshold</label>
                            <input class="form-input" id="itemThreshold" type="number" step="0.01" min="0" name="low_stock_threshold" value="<?php echo htmlspecialchars((string) ($formItem['low_stock_threshold'] ?? '5')); ?>" required>
                        </div>

                        <button type="submit" class="form-btn"><?php echo $selectedItem ? 'Save Item' : 'Add Item'; ?></button>
                    </form>
                </div>

                <?php if ($selectedItem): ?>
                    <div class="card">
                        <h3>Adjust Stock</h3>

                        <form method="POST" class="profile-form">
                            <input type="hidden" name="action" value="adjust_stock">
                            <input type="hidden" name="inventory_id" value="<?php echo (int) ($selectedItem['inventory_id'] ?? 0); ?>">

                            <div class="order-form-section">
                                <label for="adjustmentMode">Adjustment Type</label>
                                <select class="form-input" id="adjustmentMode" name="adjustment_mode">
                                    <option value="add">Restock / Add</option>
                                    <option value="deduct">Usage / Deduct</option>
                                </select>
                            </div>

                            <div class="order-form-section">
                                <label for="adjustmentAmount">Amount</label>
                                <input class="form-input" id="adjustmentAmount" type="number" step="0.01" min="0.01" name="adjustment_amount" required>
                            </div>

                            <div class="order-form-section">
                                <label for="adjustmentNote">Note</label>
                                <textarea class="form-input textarea-input" id="adjustmentNote" name="note" placeholder="Reason for the stock movement"></textarea>
                            </div>

                            <button type="submit" class="form-btn">Apply Adjustment</button>
                        </form>
                    </div>

                    <div class="card">
                        <h3>History Logs</h3>

                        <?php if ($history): ?>
                            <div class="module-note-list">
                                <?php foreach ($history as $entry): ?>
                                    <div class="module-note">
                                        <strong><?php echo htmlspecialchars((string) ($entry['action_type'] ?? 'adjustment')); ?></strong>
                                        <p>
                                            <?php echo htmlspecialchars(formatQuantityValue($entry['quantity_before'] ?? 0)); ?>
                                            → <?php echo htmlspecialchars(formatQuantityValue($entry['quantity_after'] ?? 0)); ?>
                                            (<?php echo htmlspecialchars(formatQuantityValue($entry['quantity_change'] ?? 0)); ?>)
                                        </p>
                                        <span class="record-date"><?php echo htmlspecialchars(formatPortalDate($entry['created_at'] ?? null, 'Just now')); ?></span>
                                    </div>
                                <?php endforeach; ?>
                            </div>
                        <?php else: ?>
                            <div class="empty-state compact">
                                <h4>No history yet</h4>
                                <p>Stock adjustments and initial item creation logs will appear here.</p>
                            </div>
                        <?php endif; ?>

                        <form method="POST" class="delete-form" onsubmit="return confirm('Delete this inventory item permanently?');">
                            <input type="hidden" name="action" value="delete_item">
                            <input type="hidden" name="inventory_id" value="<?php echo (int) ($selectedItem['inventory_id'] ?? 0); ?>">
                            <button type="submit" class="secondary-btn danger-btn">Delete Item</button>
                        </form>
                    </div>
                <?php endif; ?>
            </div>
        </div>
    </div>
</div>
</body>
</html>
