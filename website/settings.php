<?php
// ===== SECTION: Page Setup and Access Control =====
session_start();

require_once __DIR__ . '/includes/admin_portal_helpers.php';

requireAdminSession();

$conn = new mysqli('localhost', 'root', '', 'laundry_hub');
ensureAdminPortalSchema($conn);

$adminId = (int) $_SESSION['user_id'];

$settingDefaults = [
    'shop_name' => 'Sure Clean Laundry Hub',
    'contact_number' => '',
    'business_address' => '',
    'business_hours' => '',
    'notifications_enabled' => '1',
    'theme_mode' => 'dark',
    'logo_path' => 'assets/images/logo.png',
    'price_regular_up_to_8kg' => '190',
    'price_regular_up_to_9kg' => '240',
    'price_additional_8kg' => '190',
    'price_bedsheet' => '190',
    'price_comforter' => '200',
    'price_self_wash' => '60',
    'price_self_dry' => '65',
];

if (($_GET['action'] ?? '') === 'backup') {
    $settingsSnapshot = getSettingsMap($conn, $settingDefaults);
    $inventoryResult = $conn->query(
        "SELECT inventory_id, item_name, quantity, unit, low_stock_threshold, updated_at
         FROM inventory_items
         ORDER BY item_name ASC"
    );
    $inventorySnapshot = $inventoryResult instanceof mysqli_result ? $inventoryResult->fetch_all(MYSQLI_ASSOC) : [];

    header('Content-Type: application/json; charset=utf-8');
    header('Content-Disposition: attachment; filename=settings_backup_' . date('Ymd_His') . '.json');

    echo json_encode(
        [
            'generated_at' => date('c'),
            'settings' => $settingsSnapshot,
            'inventory_items' => $inventorySnapshot,
        ],
        JSON_PRETTY_PRINT
    );
    exit();
}

// ===== SECTION: Form and AJAX Actions =====
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = $_POST['action'] ?? '';

    if ($action === 'save_business_settings') {
        $shopName = trim((string) ($_POST['shop_name'] ?? ''));
        $contactNumber = trim((string) ($_POST['contact_number'] ?? ''));
        $businessAddress = trim((string) ($_POST['business_address'] ?? ''));
        $businessHours = trim((string) ($_POST['business_hours'] ?? ''));
        $notificationsEnabled = ($_POST['notifications_enabled'] ?? '0') === '1' ? '1' : '0';
        $themeMode = ($_POST['theme_mode'] ?? 'dark') === 'light' ? 'light' : 'dark';

        if ($shopName === '' || $contactNumber === '' || $businessAddress === '' || $businessHours === '') {
            adminSetFlash('error', 'Business settings fields must not be empty.');
            header('Location: settings.php');
            exit();
        }

        if (!preg_match('/^\d{11}$/', $contactNumber)) {
            adminSetFlash('error', 'Contact number must be exactly 11 digits.');
            header('Location: settings.php');
            exit();
        }

        saveSettingValue($conn, 'shop_name', $shopName);
        saveSettingValue($conn, 'contact_number', $contactNumber);
        saveSettingValue($conn, 'business_address', $businessAddress);
        saveSettingValue($conn, 'business_hours', $businessHours);
        saveSettingValue($conn, 'notifications_enabled', $notificationsEnabled);
        saveSettingValue($conn, 'theme_mode', $themeMode);

        if (isset($_FILES['logo_file']) && is_array($_FILES['logo_file']) && ($_FILES['logo_file']['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE) {
            $uploadedPath = uploadBrandAsset($_FILES['logo_file']);

            if ($uploadedPath === null) {
                adminSetFlash('error', 'Logo upload failed. Use JPG, PNG, or WEBP.');
                header('Location: settings.php');
                exit();
            }

            saveSettingValue($conn, 'logo_path', $uploadedPath);
        }

        adminSetFlash('success', 'Business settings saved successfully.');
        header('Location: settings.php');
        exit();
    }

    if ($action === 'save_pricing_settings') {
        $pricingKeys = [
            'price_regular_up_to_8kg',
            'price_regular_up_to_9kg',
            'price_additional_8kg',
            'price_bedsheet',
            'price_comforter',
            'price_self_wash',
            'price_self_dry',
        ];

        foreach ($pricingKeys as $key) {
            $value = trim((string) ($_POST[$key] ?? ''));
            if ($value === '' || !is_numeric($value)) {
                adminSetFlash('error', 'All pricing values must contain valid numbers.');
                header('Location: settings.php');
                exit();
            }

            saveSettingValue($conn, $key, (string) ((float) $value));
        }

        adminSetFlash('success', 'Pricing configuration updated.');
        header('Location: settings.php');
        exit();
    }

    if ($action === 'save_admin_profile') {
        $name = trim((string) ($_POST['admin_name'] ?? ''));
        $phone = trim((string) ($_POST['admin_phone_number'] ?? ''));

        if ($name === '' || $phone === '') {
            adminSetFlash('error', 'Admin profile fields must not be empty.');
            header('Location: settings.php');
            exit();
        }

        if (!preg_match('/^\d{11}$/', $phone)) {
            adminSetFlash('error', 'Phone number must be exactly 11 digits.');
            header('Location: settings.php');
            exit();
        }

        $duplicateResult = $conn->query(
            "SELECT user_id
             FROM users
             WHERE phone_number = '" . $conn->real_escape_string($phone) . "'
               AND user_id != {$adminId}
             LIMIT 1"
        );

        if ($duplicateResult instanceof mysqli_result && $duplicateResult->num_rows > 0) {
            adminSetFlash('error', 'That phone number is already used by another account.');
            header('Location: settings.php');
            exit();
        }

        $conn->query(
            "UPDATE users
             SET name = '" . $conn->real_escape_string($name) . "',
                 phone_number = '" . $conn->real_escape_string($phone) . "'
             WHERE user_id = {$adminId}"
        );

        $_SESSION['name'] = $name;

        adminSetFlash('success', 'Admin profile updated.');
        header('Location: settings.php');
        exit();
    }

    if ($action === 'change_admin_password') {
        $currentPassword = (string) ($_POST['current_password'] ?? '');
        $newPassword = (string) ($_POST['new_password'] ?? '');
        $confirmPassword = (string) ($_POST['confirm_password'] ?? '');

        if ($currentPassword === '' || $newPassword === '' || $confirmPassword === '') {
            adminSetFlash('error', 'Password fields must not be empty.');
            header('Location: settings.php');
            exit();
        }

        if ($newPassword !== $confirmPassword) {
            adminSetFlash('error', 'New password and confirmation must match.');
            header('Location: settings.php');
            exit();
        }

        if (strlen($newPassword) < 8) {
            adminSetFlash('error', 'New password must be at least 8 characters long.');
            header('Location: settings.php');
            exit();
        }

        $userResult = $conn->query(
            "SELECT password
             FROM users
             WHERE user_id = {$adminId}
             LIMIT 1"
        );
        $user = $userResult instanceof mysqli_result ? $userResult->fetch_assoc() : null;

        if (!$user || !password_verify($currentPassword, (string) $user['password'])) {
            adminSetFlash('error', 'Current password verification failed.');
            header('Location: settings.php');
            exit();
        }

        $conn->query(
            "UPDATE users
             SET password = '" . $conn->real_escape_string(password_hash($newPassword, PASSWORD_DEFAULT)) . "'
             WHERE user_id = {$adminId}"
        );

        adminSetFlash('success', 'Admin password changed successfully.');
        header('Location: settings.php');
        exit();
    }
}

$flash = adminGetFlash();
$settings = getSettingsMap($conn, $settingDefaults);
$adminResult = $conn->query(
    "SELECT *
     FROM users
     WHERE user_id = {$adminId}
     LIMIT 1"
);
$adminUser = $adminResult instanceof mysqli_result ? $adminResult->fetch_assoc() : null;
// ===== SECTION: Page Data and HTML Output =====
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Settings</title>
    <link rel="stylesheet" href="assets/css/dashboard.css">
</head>
<body class="admin-portal settings-page">
<div class="container">
    <?php renderAdminSidebar('settings.php'); ?>

    <div class="main">
        <div class="top top-with-tools">
            <div>
                <h1>Settings</h1>
                <p>System settings</p>
            </div>

            <div class="top-tools">
                <a class="secondary-btn" href="settings.php?action=backup">Download Backup</a>
            </div>
        </div>

        <?php if ($flash): ?>
            <div class="page-alert <?php echo $flash['type'] === 'error' ? 'error' : 'success'; ?>">
                <?php echo htmlspecialchars((string) $flash['message']); ?>
            </div>
        <?php endif; ?>

        <div class="dashboard-stats">
            <div class="stat-card">
                <span>Shop Name</span>
                <strong><?php echo htmlspecialchars($settings['shop_name']); ?></strong>
                <p>Primary business name used across the administrative settings layer.</p>
            </div>

            <div class="stat-card">
                <span>Notifications</span>
                <strong><?php echo $settings['notifications_enabled'] === '1' ? 'Enabled' : 'Disabled'; ?></strong>
                <p>Administrative preference stored for system-wide notification behavior.</p>
            </div>

            <div class="stat-card">
                <span>Theme Preference</span>
                <strong><?php echo htmlspecialchars(ucfirst($settings['theme_mode'])); ?></strong>
                <p>Saved theme selection for future presentation customization.</p>
            </div>

            <div class="stat-card">
                <span>Base Price</span>
                <strong><?php echo htmlspecialchars(formatPortalMoney($settings['price_regular_up_to_8kg'])); ?></strong>
                <p>Regular clothes pricing up to 8kg from the current configuration.</p>
            </div>
        </div>

        <div class="content module-layout">
            <div class="card large settings-stack">
                <div class="section-head">
                    <div>
                        <h3>Business Settings</h3>
                    </div>
                </div>

                <form method="POST" enctype="multipart/form-data" class="profile-form">
                    <input type="hidden" name="action" value="save_business_settings">

                    <div class="dual-form-layout">
                        <div class="order-form-section">
                            <label for="shopName">Shop Name</label>
                            <input class="form-input" id="shopName" type="text" name="shop_name" value="<?php echo htmlspecialchars($settings['shop_name']); ?>" required>
                        </div>

                        <div class="order-form-section">
                            <label for="contactNumber">Contact Number</label>
                            <input class="form-input" id="contactNumber" type="text" name="contact_number" maxlength="11" value="<?php echo htmlspecialchars($settings['contact_number']); ?>" required>
                        </div>

                        <div class="order-form-section">
                            <label for="businessAddress">Business Address</label>
                            <input class="form-input" id="businessAddress" type="text" name="business_address" value="<?php echo htmlspecialchars($settings['business_address']); ?>" required>
                        </div>

                        <div class="order-form-section">
                            <label for="businessHours">Business Hours</label>
                            <input class="form-input" id="businessHours" type="text" name="business_hours" value="<?php echo htmlspecialchars($settings['business_hours']); ?>" required>
                        </div>

                        <div class="order-form-section">
                            <label for="notificationsEnabled">Notifications</label>
                            <select class="form-input" id="notificationsEnabled" name="notifications_enabled">
                                <option value="1"<?php echo $settings['notifications_enabled'] === '1' ? ' selected' : ''; ?>>Enabled</option>
                                <option value="0"<?php echo $settings['notifications_enabled'] !== '1' ? ' selected' : ''; ?>>Disabled</option>
                            </select>
                        </div>

                        <div class="order-form-section">
                            <label for="themeMode">Theme Mode</label>
                            <select class="form-input" id="themeMode" name="theme_mode">
                                <option value="dark"<?php echo $settings['theme_mode'] !== 'light' ? ' selected' : ''; ?>>Dark</option>
                                <option value="light"<?php echo $settings['theme_mode'] === 'light' ? ' selected' : ''; ?>>Light</option>
                            </select>
                        </div>
                    </div>

                    <div class="order-form-section">
                        <label for="logoFile">System Logo</label>
                        <input class="form-input file-input" id="logoFile" type="file" name="logo_file" accept=".jpg,.jpeg,.png,.webp">
                    </div>

                    <button type="submit" class="form-btn">Save Business Settings</button>
                </form>

                <div class="section-head report-section-gap">
                    <div>
                        <h3>Pricing Configuration</h3>
                    </div>
                </div>

                <form method="POST" class="profile-form">
                    <input type="hidden" name="action" value="save_pricing_settings">

                    <div class="dual-form-layout">
                        <div class="order-form-section">
                            <label for="priceRegular8">Regular Clothes up to 8kg</label>
                            <input class="form-input" id="priceRegular8" type="number" step="0.01" min="0" name="price_regular_up_to_8kg" value="<?php echo htmlspecialchars($settings['price_regular_up_to_8kg']); ?>" required>
                        </div>

                        <div class="order-form-section">
                            <label for="priceRegular9">Regular Clothes up to 9kg</label>
                            <input class="form-input" id="priceRegular9" type="number" step="0.01" min="0" name="price_regular_up_to_9kg" value="<?php echo htmlspecialchars($settings['price_regular_up_to_9kg']); ?>" required>
                        </div>

                        <div class="order-form-section">
                            <label for="priceAdditional">Additional 8kg Block</label>
                            <input class="form-input" id="priceAdditional" type="number" step="0.01" min="0" name="price_additional_8kg" value="<?php echo htmlspecialchars($settings['price_additional_8kg']); ?>" required>
                        </div>

                        <div class="order-form-section">
                            <label for="priceBedsheet">Bedsheet Price</label>
                            <input class="form-input" id="priceBedsheet" type="number" step="0.01" min="0" name="price_bedsheet" value="<?php echo htmlspecialchars($settings['price_bedsheet']); ?>" required>
                        </div>

                        <div class="order-form-section">
                            <label for="priceComforter">Comforter Price</label>
                            <input class="form-input" id="priceComforter" type="number" step="0.01" min="0" name="price_comforter" value="<?php echo htmlspecialchars($settings['price_comforter']); ?>" required>
                        </div>

                        <div class="order-form-section">
                            <label for="priceSelfWash">Self Service Wash</label>
                            <input class="form-input" id="priceSelfWash" type="number" step="0.01" min="0" name="price_self_wash" value="<?php echo htmlspecialchars($settings['price_self_wash']); ?>" required>
                        </div>

                        <div class="order-form-section">
                            <label for="priceSelfDry">Self Service Dry</label>
                            <input class="form-input" id="priceSelfDry" type="number" step="0.01" min="0" name="price_self_dry" value="<?php echo htmlspecialchars($settings['price_self_dry']); ?>" required>
                        </div>
                    </div>

                    <button type="submit" class="form-btn">Save Pricing</button>
                </form>
            </div>

            <div class="right">
                <div class="card">
                    <h3>Admin Profile</h3>
                    <form method="POST" class="profile-form">
                        <input type="hidden" name="action" value="save_admin_profile">

                        <div class="order-form-section">
                            <label for="adminName">Admin Name</label>
                            <input class="form-input" id="adminName" type="text" name="admin_name" value="<?php echo htmlspecialchars((string) ($adminUser['name'] ?? '')); ?>" required>
                        </div>

                        <div class="order-form-section">
                            <label for="adminPhone">Phone Number</label>
                            <input class="form-input" id="adminPhone" type="text" name="admin_phone_number" maxlength="11" value="<?php echo htmlspecialchars((string) ($adminUser['phone_number'] ?? '')); ?>" required>
                        </div>

                        <button type="submit" class="form-btn">Save Profile</button>
                    </form>
                </div>

                <div class="card">
                    <h3>Change Password</h3>
                    <form method="POST" class="profile-form">
                        <input type="hidden" name="action" value="change_admin_password">

                        <div class="order-form-section">
                            <label for="currentPassword">Current Password</label>
                            <input class="form-input" id="currentPassword" type="password" name="current_password" required>
                        </div>

                        <div class="order-form-section">
                            <label for="newPassword">New Password</label>
                            <input class="form-input" id="newPassword" type="password" name="new_password" minlength="8" required>
                        </div>

                        <div class="order-form-section">
                            <label for="confirmPassword">Confirm Password</label>
                            <input class="form-input" id="confirmPassword" type="password" name="confirm_password" minlength="8" required>
                        </div>

                        <button type="submit" class="form-btn">Update Password</button>
                    </form>
                </div>

                <div class="card">
                    <h3>Backup & Branding</h3>
                    <div class="highlight-panel">
                        <span class="panel-label">Current Logo</span>
                        <h4><?php echo htmlspecialchars($settings['shop_name']); ?></h4>
                        <p>Backup available</p>
                    </div>

                    <div class="quick-links">
                        <a class="quick-link-card" href="settings.php?action=backup">
                            <strong>Download configuration backup</strong>
                        </a>
                    </div>
                </div>
            </div>
        </div>
    </div>
</div>
</body>
</html>
