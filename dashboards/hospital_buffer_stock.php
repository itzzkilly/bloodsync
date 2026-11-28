<?php
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

if (!isset($_SESSION['username']) || ($_SESSION['role'] ?? '') !== 'hospital') {
    echo "<script>alert('Unauthorized access. Please log in as a hospital.'); window.location='../index.php';</script>";
    exit();
}

require_once "../config/db.php";
require_once "../includes/blood_request_helpers.php";
require_once "../includes/critical_stock_helpers.php";

bloodsync_ensure_critical_stock_schema($pdo);
$page_title = "Buffer Stock Management";
$username = $_SESSION['username'];
$blood_types = ['A+','A-','B+','B-','AB+','AB-','O+','O-'];
$components = bloodsync_request_components();
$error_msg = '';
$success_msg = isset($_GET['saved']) ? 'Buffer stock requirements saved.' : '';
$hospital = null;
$buffer_rows = [];
$available_stock = [];
$load_error = '';

if (empty($_SESSION['buffer_stock_csrf_token'])) {
    $_SESSION['buffer_stock_csrf_token'] = bin2hex(random_bytes(32));
}
$csrf_token = $_SESSION['buffer_stock_csrf_token'];

try {
    $hospital_stmt = $pdo->prepare("SELECT id, hospital_name, chapter_id FROM hospitals WHERE username = ? LIMIT 1");
    $hospital_stmt->execute([$username]);
    $hospital = $hospital_stmt->fetch(PDO::FETCH_ASSOC);

    if (!$hospital) {
        $load_error = 'Your hospital record could not be found.';
    } elseif ((int)$hospital['chapter_id'] <= 0) {
        $load_error = 'Your hospital is not linked to a Red Cross chapter. Contact your chapter administrator before configuring alerts.';
    }
} catch (PDOException $e) {
    $load_error = 'Hospital information is unavailable.';
}

if ($hospital && (int)$hospital['chapter_id'] > 0 && $_SERVER['REQUEST_METHOD'] === 'POST') {
    $submitted_token = isset($_POST['csrf_token']) && is_string($_POST['csrf_token']) ? $_POST['csrf_token'] : '';
    $blood_type = isset($_POST['blood_type']) && is_string($_POST['blood_type']) ? $_POST['blood_type'] : '';
    $component = isset($_POST['component']) && is_string($_POST['component']) ? $_POST['component'] : '';
    $quantity_input = $_POST['buffer_quantity'] ?? null;
    $buffer_quantity = is_scalar($quantity_input)
        ? filter_var($quantity_input, FILTER_VALIDATE_INT, ['options' => ['min_range' => 0, 'max_range' => 1000000]])
        : false;

    if (!hash_equals($csrf_token, $submitted_token)) {
        $error_msg = 'Your session expired. Refresh the page and try again.';
    } elseif (!in_array($blood_type, $blood_types, true) || !in_array($component, $components, true)) {
        $error_msg = 'Select a valid blood type and component.';
    } elseif ($buffer_quantity === false || $buffer_quantity === null) {
        $error_msg = 'Enter a whole-number buffer stock quantity of zero or more.';
    } else {
        try {
            $pdo->beginTransaction();
            $save_stmt = $pdo->prepare("
                INSERT INTO hospital_buffer_stocks (hospital_id, blood_type, component, buffer_quantity)
                VALUES (?, ?, ?, ?)
                ON DUPLICATE KEY UPDATE buffer_quantity = VALUES(buffer_quantity)
            ");
            $save_stmt->execute([(int)$hospital['id'], $blood_type, $component, $buffer_quantity]);
            bloodsync_reconcile_hospital_critical_stock($pdo, (int)$hospital['id']);
            $pdo->commit();
            header('Location: hospital_buffer_stock.php?saved=1');
            exit();
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            error_log('Buffer stock save failed: ' . $e->getMessage());
            $error_msg = 'Unable to save buffer stock requirements. Please try again.';
        }
    }
}

if ($hospital && (int)$hospital['chapter_id'] > 0) {
    try {
        bloodsync_reconcile_hospital_critical_stock($pdo, (int)$hospital['id']);
        $available_stock = bloodsync_hospital_available_stock($pdo, (int)$hospital['id']);
        $rows_stmt = $pdo->prepare("
            SELECT blood_type, component, buffer_quantity
            FROM hospital_buffer_stocks
            WHERE hospital_id = ?
            ORDER BY blood_type, component
        ");
        $rows_stmt->execute([(int)$hospital['id']]);
        $buffer_rows = $rows_stmt->fetchAll(PDO::FETCH_ASSOC);
    } catch (Throwable $e) {
        error_log('Buffer stock monitoring load failed: ' . $e->getMessage());
        $load_error = 'Buffer stock monitoring is unavailable. Please try again later.';
    }
}

include_once "../includes/header.php";
?>

<div style="padding:24px; flex:1;">
    <div style="display:flex; justify-content:space-between; align-items:center; gap:16px; flex-wrap:wrap; margin-bottom:20px;">
        <div>
            <h2 style="margin:0; color:#0f172a; font-size:20px;">Buffer Stock Management</h2>
            <p style="margin:5px 0 0; color:#64748b; font-size:13px;"><?php echo htmlspecialchars($hospital['hospital_name'] ?? 'Hospital'); ?> — configure minimum stock by blood type and component.</p>
        </div>
        <a href="hospital.php" style="background:#475569; color:#fff; text-decoration:none; padding:9px 16px; border-radius:6px; font-size:12px; font-weight:700;">Back to Hospital Dashboard</a>
    </div>

    <?php if ($success_msg): ?>
        <div role="status" style="background:#f0fdf4; border-left:4px solid #16a34a; color:#15803d; padding:12px 16px; border-radius:6px; margin-bottom:16px; font-size:13px; font-weight:600;">✓ <?php echo htmlspecialchars($success_msg); ?></div>
    <?php endif; ?>
    <?php if ($error_msg): ?>
        <div role="alert" style="background:#fef2f2; border-left:4px solid #dc2626; color:#b91c1c; padding:12px 16px; border-radius:6px; margin-bottom:16px; font-size:13px; font-weight:600;">⚠ <?php echo htmlspecialchars($error_msg); ?></div>
    <?php endif; ?>
    <?php if ($load_error): ?>
        <div role="alert" style="background:#fef2f2; border-left:4px solid #dc2626; color:#b91c1c; padding:12px 16px; border-radius:6px; margin-bottom:16px; font-size:13px; font-weight:600;"><?php echo htmlspecialchars($load_error); ?></div>
    <?php endif; ?>

    <?php if ($hospital && (int)$hospital['chapter_id'] > 0): ?>
        <section style="background:#fff; border:1px solid #e2e8f0; border-radius:8px; padding:20px; margin-bottom:20px;">
            <h3 style="margin:0 0 6px; font-size:15px; font-weight:800; color:#0f172a;">Add or Update a Requirement</h3>
            <p style="margin:0 0 14px; color:#64748b; font-size:12px;">A separate requirement is tracked for each blood type and component. Set the quantity to 0 to disable alerts for that combination.</p>
            <form method="POST" style="display:grid; grid-template-columns:repeat(auto-fit,minmax(170px,1fr)); gap:12px; align-items:end;">
                <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($csrf_token, ENT_QUOTES); ?>">
                <label style="font-size:11px; font-weight:700; color:#475569; text-transform:uppercase;">Blood Type
                    <select name="blood_type" required style="display:block; width:100%; margin-top:5px; padding:9px; border:1px solid #cbd5e1; border-radius:6px; background:#fff;">
                        <?php foreach ($blood_types as $type): ?><option value="<?php echo htmlspecialchars($type); ?>"><?php echo htmlspecialchars($type); ?></option><?php endforeach; ?>
                    </select>
                </label>
                <label style="font-size:11px; font-weight:700; color:#475569; text-transform:uppercase;">Component
                    <select name="component" required style="display:block; width:100%; margin-top:5px; padding:9px; border:1px solid #cbd5e1; border-radius:6px; background:#fff;">
                        <?php foreach ($components as $component_option): ?><option value="<?php echo htmlspecialchars($component_option, ENT_QUOTES); ?>"><?php echo htmlspecialchars($component_option); ?></option><?php endforeach; ?>
                    </select>
                </label>
                <label style="font-size:11px; font-weight:700; color:#475569; text-transform:uppercase;">Buffer Units
                    <input type="number" name="buffer_quantity" min="0" max="1000000" placeholder="Enter units" required style="display:block; width:100%; margin-top:5px; padding:9px; border:1px solid #cbd5e1; border-radius:6px; box-sizing:border-box;">
                </label>
                <button type="submit" style="background:#8b0000; color:#fff; border:0; padding:10px 16px; border-radius:6px; font-weight:700; cursor:pointer;">Save Requirement</button>
            </form>
        </section>

        <section style="background:#fff; border:1px solid #e2e8f0; border-radius:8px; overflow-x:auto;">
            <div style="padding:16px 18px; border-bottom:1px solid #e2e8f0;">
                <h3 style="margin:0; font-size:15px; font-weight:800; color:#0f172a;">Your Buffer Stock Monitoring</h3>
            </div>
            <table style="width:100%; border-collapse:collapse; text-align:left; font-size:13px; min-width:780px;">
                <thead><tr style="background:#f8fafc; border-bottom:1px solid #e2e8f0; color:#475569; text-transform:uppercase; font-size:10px;">
                    <th style="padding:12px 14px;">Blood Type</th>
                    <th style="padding:12px 14px;">Component</th>
                    <th style="padding:12px 14px;">Available Stock</th>
                    <th style="padding:12px 14px;">Buffer Stock</th>
                    <th style="padding:12px 14px;">Deficit / Surplus</th>
                    <th style="padding:12px 14px;">Condition</th>
                    <th style="padding:12px 14px;">Update</th>
                </tr></thead>
                <tbody>
                    <?php if (!$buffer_rows): ?>
                        <tr><td colspan="7" style="padding:24px; text-align:center; color:#64748b;">No buffer requirements configured yet.</td></tr>
                    <?php else: foreach ($buffer_rows as $buffer_row):
                        $current = (int)($available_stock[$buffer_row['blood_type']][$buffer_row['component']] ?? 0);
                        $buffer_quantity = (int)$buffer_row['buffer_quantity'];
                        $deficit = max(0, $buffer_quantity - $current);
                        $critical = $deficit > 0;
                    ?>
                        <tr style="border-bottom:1px solid #f1f5f9;">
                            <td style="padding:11px 14px; font-weight:800; color:#8b0000;"><?php echo htmlspecialchars($buffer_row['blood_type']); ?></td>
                            <td style="padding:11px 14px;"><?php echo htmlspecialchars($buffer_row['component']); ?></td>
                            <td style="padding:11px 14px; font-weight:700;"><?php echo $current; ?> unit(s)</td>
                            <td style="padding:11px 14px;"><?php echo $buffer_quantity; ?> unit(s)</td>
                            <td style="padding:11px 14px; color:<?php echo $critical ? '#b91c1c' : '#166534'; ?>; font-weight:700;">
                                <?php echo $critical ? 'Deficit: ' . $deficit : 'Surplus: ' . max(0, $current - $buffer_quantity); ?> unit(s)
                            </td>
                            <td style="padding:11px 14px;"><span style="padding:3px 8px; border-radius:10px; background:<?php echo $critical ? '#fee2e2' : '#dcfce7'; ?>; color:<?php echo $critical ? '#991b1b' : '#166534'; ?>; font-size:11px; font-weight:700;"><?php echo $critical ? 'Critical' : 'Normal'; ?></span></td>
                            <td style="padding:8px 14px;">
                                <form method="POST" style="display:flex; gap:6px; align-items:center;">
                                    <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($csrf_token, ENT_QUOTES); ?>">
                                    <input type="hidden" name="blood_type" value="<?php echo htmlspecialchars($buffer_row['blood_type'], ENT_QUOTES); ?>">
                                    <input type="hidden" name="component" value="<?php echo htmlspecialchars($buffer_row['component'], ENT_QUOTES); ?>">
                                    <input type="number" name="buffer_quantity" min="0" max="1000000" value="<?php echo $buffer_quantity; ?>" required aria-label="Buffer units for <?php echo htmlspecialchars($buffer_row['blood_type'] . ' ' . $buffer_row['component'], ENT_QUOTES); ?>" style="width:90px; padding:6px; border:1px solid #cbd5e1; border-radius:5px;">
                                    <button type="submit" style="background:#334155; color:#fff; border:0; padding:7px 10px; border-radius:5px; font-size:11px; font-weight:700; cursor:pointer;">Save</button>
                                </form>
                            </td>
                        </tr>
                    <?php endforeach; endif; ?>
                </tbody>
            </table>
        </section>
    <?php endif; ?>
</div>

</main>
</div>
</body>
</html>
