<?php
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

if (!isset($_SESSION['username']) || ($_SESSION['role'] ?? '') !== 'hospital') {
    echo "<script>alert('Unauthorized access. Please log in as a hospital.'); window.location='../index.php';</script>";
    exit();
}

require_once "../config/db.php";
require_once "../includes/critical_stock_helpers.php";
bloodsync_ensure_critical_stock_schema($pdo);

$username = $_SESSION['username'];
$page_title = "Hospital Blood Availability";
$hospital_id = 0;
$hospital_name = 'Partner Hospital';
$blood_units = [];
$unit_status_history = [];
$load_error = '';

try {
    $hospital_stmt = $pdo->prepare("SELECT id, hospital_name FROM hospitals WHERE username = ? LIMIT 1");
    $hospital_stmt->execute([$username]);
    $hospital = $hospital_stmt->fetch();
    if ($hospital) {
        $hospital_id = (int)$hospital['id'];
        $hospital_name = $hospital['hospital_name'];
    }

    if ($hospital_id > 0) {
        bloodsync_reconcile_hospital_critical_stock($pdo, $hospital_id);
        $unit_stmt = $pdo->prepare("SELECT id, serial_number, blood_type, component, collection_date, expiration_date, status, created_at FROM blood_units WHERE hospital_id = ? AND status IN ('Delivered', 'Available', 'Transfused') AND (status = 'Transfused' OR (expiration_date IS NOT NULL AND expiration_date >= CURDATE())) ORDER BY (status = 'Transfused') ASC, expiration_date ASC, created_at ASC, serial_number ASC");
        $unit_stmt->execute([$hospital_id]);
        $blood_units = $unit_stmt->fetchAll();

        if ($blood_units) {
            $unit_ids = array_map('intval', array_column($blood_units, 'id'));
            $placeholders = implode(',', array_fill(0, count($unit_ids), '?'));
            $history_stmt = $pdo->prepare("SELECT blood_unit_id, status, notes, changed_by, created_at FROM blood_unit_status_log WHERE blood_unit_id IN ({$placeholders}) ORDER BY created_at ASC, id ASC");
            $history_stmt->execute($unit_ids);
            foreach ($history_stmt->fetchAll(PDO::FETCH_ASSOC) as $history_row) {
                $unit_status_history[(int)$history_row['blood_unit_id']][] = $history_row;
            }
        }
    }
} catch (Throwable $e) {
    error_log('Hospital blood availability load failed: ' . $e->getMessage());
    $load_error = 'Blood availability records are unavailable.';
}

$available_counts = [];
$available_component_counts = [];
foreach ($blood_units as $blood_unit) {
    if (in_array($blood_unit['status'], ['Delivered', 'Available'], true)) {
        $available_counts[$blood_unit['blood_type']] = ($available_counts[$blood_unit['blood_type']] ?? 0) + 1;
        $blood_type = (string)$blood_unit['blood_type'];
        $component = (string)($blood_unit['component'] ?: 'Whole Blood');
        $available_component_counts[$blood_type][$component] = ($available_component_counts[$blood_type][$component] ?? 0) + 1;
    }
}
$available_component_rows = [];
foreach ($available_component_counts as $blood_type => $components) {
    foreach ($components as $component => $unit_count) {
        $available_component_rows[] = [
            'blood_type' => $blood_type,
            'component' => $component,
            'units' => $unit_count
        ];
    }
}
$blood_type_order = ['A+','A-','B+','B-','AB+','AB-','O+','O-'];
usort($available_component_rows, function ($left, $right) use ($blood_type_order) {
    $type_comparison = array_search($left['blood_type'], $blood_type_order, true) <=> array_search($right['blood_type'], $blood_type_order, true);
    return $type_comparison !== 0 ? $type_comparison : strcasecmp($left['component'], $right['component']);
});
$transfused_count = count(array_filter($blood_units, function ($blood_unit) {
    return $blood_unit['status'] === 'Transfused';
}));

include_once "../includes/header.php";
?>

<div style="padding:24px; flex:1;">
    <div style="display:flex; justify-content:space-between; align-items:center; gap:16px; flex-wrap:wrap; margin-bottom:20px;">
        <div>
            <h2 style="margin:0; color:#0f172a; font-size:20px;">Hospital Blood Availability</h2>
            <p style="margin:5px 0 0; color:#64748b; font-size:13px;"><?php echo htmlspecialchars($hospital_name); ?> unit-level inventory</p>
        </div>
        <a href="hospital.php" style="background:#475569; color:#fff; text-decoration:none; padding:9px 16px; border-radius:6px; font-size:12px; font-weight:700;">Back to Hospital Dashboard</a>
    </div>

    <?php if ($load_error): ?>
        <div style="background:#fef2f2; border-left:4px solid #dc2626; color:#b91c1c; padding:12px 16px; border-radius:6px; font-size:13px; font-weight:600;">
            <?php echo htmlspecialchars($load_error); ?>
        </div>
    <?php else: ?>
        <div style="display:grid; grid-template-columns:repeat(auto-fit,minmax(150px,1fr)); gap:12px; margin-bottom:20px;">
            <div style="background:#fff; border:1px solid #e2e8f0; border-radius:8px; padding:16px;"><span style="display:block; color:#64748b; font-size:11px; font-weight:700; text-transform:uppercase;">Available Units</span><strong style="display:block; margin-top:5px; font-size:24px; color:#0f172a;"><?php echo array_sum($available_counts); ?></strong></div>
            <div style="background:#fff; border:1px solid #e2e8f0; border-radius:8px; padding:16px;"><span style="display:block; color:#64748b; font-size:11px; font-weight:700; text-transform:uppercase;">Transfused Units</span><strong style="display:block; margin-top:5px; font-size:24px; color:#0369a1;"><?php echo $transfused_count; ?></strong></div>
            <?php foreach ($available_counts as $blood_type => $count): ?>
                <div style="background:#fff; border:1px solid #e2e8f0; border-radius:8px; padding:16px;"><span style="display:block; color:#64748b; font-size:11px; font-weight:700; text-transform:uppercase;">Type <?php echo htmlspecialchars($blood_type); ?></span><strong style="display:block; margin-top:5px; font-size:24px; color:#8b0000;"><?php echo (int)$count; ?></strong></div>
            <?php endforeach; ?>
        </div>

        <section style="background:#fff; border:1px solid #e2e8f0; border-radius:8px; overflow:hidden; margin-bottom:20px;">
            <div style="padding:14px 16px; border-bottom:1px solid #e2e8f0;">
                <h3 style="margin:0; color:#0f172a; font-size:15px;">Available Stock by Blood Type and Component</h3>
                <p style="margin:4px 0 0; color:#64748b; font-size:12px;">Counts include delivered or available units that have not expired.</p>
            </div>
            <div style="overflow-x:auto;">
                <table style="width:100%; border-collapse:collapse; text-align:left; font-size:13px;">
                    <thead><tr style="background:#f8fafc; color:#475569; text-transform:uppercase; font-size:11px;"><th style="padding:10px 16px;">Blood Type</th><th style="padding:10px 16px;">Component</th><th style="padding:10px 16px;">Available Units</th></tr></thead>
                    <tbody>
                        <?php if (!$available_component_rows): ?>
                            <tr><td colspan="3" style="padding:20px; text-align:center; color:#64748b;">No available stock recorded.</td></tr>
                        <?php else: foreach ($available_component_rows as $stock_row): ?>
                            <tr style="border-top:1px solid #f1f5f9;"><td style="padding:10px 16px; color:#8b0000; font-weight:800;"><?php echo htmlspecialchars($stock_row['blood_type']); ?></td><td style="padding:10px 16px;"><?php echo htmlspecialchars($stock_row['component']); ?></td><td style="padding:10px 16px; font-weight:700;"><?php echo (int)$stock_row['units']; ?></td></tr>
                        <?php endforeach; endif; ?>
                    </tbody>
                </table>
            </div>
        </section>

        <div style="background:#fff; border:1px solid #e2e8f0; border-radius:8px; overflow-x:auto;">
            <table style="width:100%; border-collapse:collapse; text-align:left; font-size:13px;">
                <thead><tr style="background:#f8fafc; border-bottom:2px solid #e2e8f0; color:#475569; text-transform:uppercase; font-size:11px;"><th style="padding:12px 16px;">Serial Number</th><th style="padding:12px 16px;">Blood Type</th><th style="padding:12px 16px;">Component</th><th style="padding:12px 16px;">Collected</th><th style="padding:12px 16px;">Expires</th><th style="padding:12px 16px;">Status</th><th style="padding:12px 16px;">Action</th></tr></thead>
                <tbody>
                    <?php if (!$blood_units): ?>
                        <tr><td colspan="7" style="padding:24px; text-align:center; color:#64748b;">No available blood units recorded.</td></tr>
                    <?php else: foreach ($blood_units as $blood_unit): ?>
                        <?php $blood_unit['status_history'] = $unit_status_history[(int)$blood_unit['id']] ?? []; ?>
                        <?php $status_style = $blood_unit['status'] === 'Transfused' ? ['#e0f2fe', '#075985'] : ['#dcfce7', '#166534']; ?>
                        <tr style="border-bottom:1px solid #f1f5f9;"><td style="padding:11px 16px; font-family:monospace; font-weight:700;"><?php echo htmlspecialchars($blood_unit['serial_number']); ?></td><td style="padding:11px 16px; font-weight:800; color:#8b0000;"><?php echo htmlspecialchars($blood_unit['blood_type']); ?></td><td style="padding:11px 16px;"><?php echo htmlspecialchars($blood_unit['component']); ?></td><td style="padding:11px 16px;"><?php echo htmlspecialchars(bloodsync_format_date($blood_unit['collection_date'] ?? null)); ?></td><td style="padding:11px 16px;"><?php echo htmlspecialchars(bloodsync_format_date($blood_unit['expiration_date'] ?? null)); ?></td><td style="padding:11px 16px;"><span style="padding:3px 8px; border-radius:10px; background:<?php echo $status_style[0]; ?>; color:<?php echo $status_style[1]; ?>; font-size:11px; font-weight:700;"><?php echo htmlspecialchars($blood_unit['status']); ?></span></td><td style="padding:11px 16px;"><button type="button" onclick='showHospitalUnitDetails(<?php echo json_encode($blood_unit, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP); ?>)' style="background:#334155; color:#fff; border:none; padding:5px 10px; border-radius:4px; font-size:11px; font-weight:700; cursor:pointer;">Track Unit</button></td></tr>
                    <?php endforeach; endif; ?>
                </tbody>
            </table>
        </div>

        <div id="hospitalUnitDetailsModal" style="display:none; position:fixed; inset:0; background:rgba(15,23,42,0.4); z-index:1000; align-items:center; justify-content:center;">
            <div style="background:#fff; border-radius:8px; width:95%; max-width:560px; max-height:90vh; overflow-y:auto; padding:24px; box-shadow:0 20px 25px -5px rgba(0,0,0,0.1);">
                <div style="display:flex; justify-content:space-between; align-items:center; margin-bottom:18px; border-bottom:1px solid #e2e8f0; padding-bottom:12px;"><h3 style="margin:0; font-size:18px; color:#0f172a;">Blood Unit Tracking</h3><button type="button" onclick="document.getElementById('hospitalUnitDetailsModal').style.display='none'" style="background:none; border:none; font-size:20px; color:#64748b; cursor:pointer;">&times;</button></div>
                <div id="hospitalUnitDetailsContent" style="display:grid; grid-template-columns:repeat(auto-fit,minmax(220px,1fr)); gap:14px; font-size:13px;"></div>
                <div id="hospitalUnitStatusTimeline" style="margin-top:20px; border-top:1px solid #e2e8f0; padding-top:14px;"></div>
            </div>
        </div>
        <script>
        function showHospitalUnitDetails(unit) {
            const fields = [['Serial Number', unit.serial_number], ['Blood Type', unit.blood_type], ['Component', unit.component], ['Collection Date', window.bloodsyncFormatDate(unit.collection_date)], ['Expiration Date', window.bloodsyncFormatDate(unit.expiration_date)], ['Status', unit.status], ['Record Created', window.bloodsyncFormatDate(unit.created_at, true)]];
            document.getElementById('hospitalUnitDetailsContent').innerHTML = fields.map(function (field) {
                return '<div style="border-bottom:1px solid #f1f5f9; padding-bottom:8px;"><span style="display:block; color:#64748b; font-size:10px; font-weight:700; text-transform:uppercase; margin-bottom:3px;">' + escapeHospitalUnitHtml(field[0]) + '</span><strong style="color:#0f172a;">' + escapeHospitalUnitHtml(String(field[1] || '—')) + '</strong></div>';
            }).join('');
            const history = unit.status_history || [];
            document.getElementById('hospitalUnitStatusTimeline').innerHTML = '<h4 style="margin:0 0 10px; color:#0f172a; font-size:14px;">Unit Status Tracking</h4>' + (history.length ? history.map(function (entry) {
                return '<div style="display:flex; justify-content:space-between; gap:12px; padding:8px 0; border-bottom:1px solid #f1f5f9; font-size:12px;"><div><strong>' + escapeHospitalUnitHtml(entry.status || '') + '</strong><div style="color:#64748b; margin-top:3px;">' + escapeHospitalUnitHtml(entry.notes || 'Status updated') + (entry.changed_by ? ' · ' + escapeHospitalUnitHtml(entry.changed_by) : '') + '</div></div><span style="color:#64748b; white-space:nowrap;">' + escapeHospitalUnitHtml(window.bloodsyncFormatDate(entry.created_at, true)) + '</span></div>';
            }).join('') : '<p style="margin:0; color:#64748b; font-size:12px;">No status history recorded for this unit.</p>');
            document.getElementById('hospitalUnitDetailsModal').style.display = 'flex';
        }
        function escapeHospitalUnitHtml(value) { return String(value).replace(/[&<>'"]/g, function (character) { return {'&':'&amp;','<':'&lt;','>':'&gt;',"'":'&#39;','"':'&quot;'}[character]; }); }
        </script>
    <?php endif; ?>
</div>

</main>
</div>
</body>
</html>
