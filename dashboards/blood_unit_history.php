<?php
if (session_status() === PHP_SESSION_NONE) { session_start(); }

if (!isset($_SESSION['username']) || ($_SESSION['role'] ?? '') !== 'chapter') {
    echo "<script>alert('Unauthorized access. Please log in as a Red Cross Chapter.'); window.location='../index.php';</script>";
    exit();
}

require_once "../config/db.php";
require_once "../includes/blood_request_helpers.php";

$username   = $_SESSION['username'];
$page_title = "Blood Unit History";
$statuses   = ['Available','Reserved','Shipped','Delivered','Transfused','Expired','Disposed'];
$chapter_stmt = $pdo->prepare("SELECT id FROM chapters WHERE LOWER(username) = LOWER(?) LIMIT 1");
$chapter_stmt->execute([$username]);
$chapter_id = $chapter_stmt->fetchColumn() ?: $username;

try {
    $pdo->prepare("UPDATE blood_units SET status = 'Expired' WHERE (chapter_id = ? OR chapter_id = ?) AND status = 'Available' AND expiration_date IS NOT NULL AND expiration_date < CURDATE()")
        ->execute([$chapter_id, $username]);
} catch (PDOException $e) { /* expiration columns may not exist in older installations */ }

$search_query  = trim($_GET['q'] ?? '');
$status_filter = $_GET['status'] ?? 'All';
if (!in_array($status_filter, $statuses) && $status_filter !== 'All') { $status_filter = 'All'; }

$sql = "SELECT bu.*, d.full_name AS donor_name, h.hospital_name FROM blood_units bu
        LEFT JOIN donors d ON bu.donor_id = d.id
        LEFT JOIN hospitals h ON bu.hospital_id = h.id
        WHERE (bu.chapter_id = ? OR bu.chapter_id = ?)";
    $params = [$chapter_id, $username];

if ($search_query !== '') {
    $sql .= " AND bu.serial_number LIKE ?";
    $params[] = '%' . $search_query . '%';
}
if ($status_filter !== 'All') {
    $sql .= " AND bu.status = ?";
    $params[] = $status_filter;
}
$sql .= " ORDER BY bu.created_at DESC";

$units = [];
try {
    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    $units = $stmt->fetchAll();
} catch (PDOException $e) { $units = []; }

$selected_unit = null;
$unit_timeline = [];
if (!empty($_GET['view'])) {
    $vid = (int)$_GET['view'];
    $vs = $pdo->prepare("SELECT bu.*, d.full_name AS donor_name, h.hospital_name FROM blood_units bu
                          LEFT JOIN donors d ON bu.donor_id = d.id
                          LEFT JOIN hospitals h ON bu.hospital_id = h.id
                          WHERE bu.id = ? AND (bu.chapter_id = ? OR bu.chapter_id = ?)");
    $vs->execute([$vid, $chapter_id, $username]);
    $selected_unit = $vs->fetch();

    if ($selected_unit) {
        $tl = $pdo->prepare("SELECT * FROM blood_unit_status_log WHERE blood_unit_id = ? ORDER BY created_at ASC");
        $tl->execute([$vid]);
        $unit_timeline = $tl->fetchAll();
    }
}

include_once "../includes/header.php";

$bs_unit_status_colors = [
    'Available'  => ['bg' => '#dcfce7', 'fg' => '#166534'],
    'Reserved'   => ['bg' => '#fef3c7', 'fg' => '#92400e'],
    'Shipped'    => ['bg' => '#ede9fe', 'fg' => '#6d28d9'],
    'Delivered'  => ['bg' => '#dbeafe', 'fg' => '#1d4ed8'],
    'Transfused' => ['bg' => '#e0f2fe', 'fg' => '#075985'],
    'Expired'    => ['bg' => '#fee2e2', 'fg' => '#991b1b'],
    'Disposed'   => ['bg' => '#f1f5f9', 'fg' => '#475569'],
];
?>

<div style="padding: 24px; flex: 1;">

    <?php if ($selected_unit): ?>
        <a href="blood_unit_history.php" style="display:inline-block; margin-bottom:16px; font-size:13px; color:#8b0000; font-weight:700; text-decoration:none;">← Back to Blood Unit History</a>

        <div style="background:#fff; border:1px solid #e2e8f0; border-radius:8px; padding:20px; margin-bottom:20px;">
            <div style="display:flex; justify-content:space-between; align-items:center; margin-bottom:14px;">
                <h3 style="margin:0; font-size:15px; font-weight:800; color:#0f172a;">Unit <?php echo htmlspecialchars($selected_unit['serial_number']); ?></h3>
                <?php $sc = $bs_unit_status_colors[$selected_unit['status']] ?? ['bg'=>'#e2e8f0','fg'=>'#475569']; ?>
                <span style="padding:4px 10px; border-radius:10px; font-size:12px; font-weight:700; background:<?php echo $sc['bg']; ?>; color:<?php echo $sc['fg']; ?>;"><?php echo htmlspecialchars($selected_unit['status']); ?></span>
            </div>
            <div style="display:grid; grid-template-columns: repeat(auto-fit, minmax(180px, 1fr)); gap:12px; font-size:13px;">
                <div><span style="color:#64748b; font-size:11px; text-transform:uppercase; font-weight:700;">Blood Type / Component</span><br><strong><?php echo htmlspecialchars($selected_unit['blood_type']); ?></strong> / <?php echo htmlspecialchars($selected_unit['component']); ?></div>
                <div><span style="color:#64748b; font-size:11px; text-transform:uppercase; font-weight:700;">Donor</span><br><?php echo htmlspecialchars($selected_unit['donor_name'] ?? '—'); ?></div>
                <div><span style="color:#64748b; font-size:11px; text-transform:uppercase; font-weight:700;">Collected / Expires</span><br><?php echo htmlspecialchars(bloodsync_format_date($selected_unit['collection_date'] ?? null)); ?> / <?php echo htmlspecialchars(bloodsync_format_date($selected_unit['expiration_date'] ?? null)); ?></div>
                <div><span style="color:#64748b; font-size:11px; text-transform:uppercase; font-weight:700;">Hospital</span><br><?php echo htmlspecialchars($selected_unit['hospital_name'] ?? '—'); ?></div>
                <?php if ($selected_unit['status'] === 'Transfused'): ?>
                    <div><span style="color:#64748b; font-size:11px; text-transform:uppercase; font-weight:700;">Patient</span><br><?php echo htmlspecialchars($selected_unit['patient_name'] ?? '—'); ?></div>
                <?php endif; ?>
            </div>
        </div>

        <div style="background:#fff; border:1px solid #e2e8f0; border-radius:8px; padding:20px;">
            <h3 style="margin:0 0 14px 0; font-size:15px; font-weight:800; color:#0f172a;">Status Timeline</h3>
            <?php if (empty($unit_timeline)): ?>
                <p style="color:#64748b; font-size:13px;">No status history recorded.</p>
            <?php else: ?>
                <?php foreach ($unit_timeline as $t): $tc = $bs_unit_status_colors[$t['status']] ?? ['bg'=>'#e2e8f0','fg'=>'#475569']; ?>
                    <div style="display:flex; justify-content:space-between; padding:8px 0; border-bottom:1px solid #f1f5f9; font-size:13px;">
                        <span><span style="padding:2px 8px; border-radius:8px; font-size:11px; font-weight:700; background:<?php echo $tc['bg']; ?>; color:<?php echo $tc['fg']; ?>;"><?php echo htmlspecialchars($t['status']); ?></span> <?php echo htmlspecialchars($t['notes'] ?? ''); ?></span>
                        <span style="color:#64748b; font-size:12px;"><?php echo htmlspecialchars(bloodsync_format_date($t['created_at'], true)); ?></span>
                    </div>
                <?php endforeach; ?>
            <?php endif; ?>
        </div>

    <?php else: ?>

        <div style="display:flex; justify-content:space-between; align-items:center; margin-bottom:16px; gap:12px; flex-wrap:wrap;">
            <form method="GET" style="display:flex; gap:8px; flex:1; max-width:360px;">
                <input type="text" name="q" value="<?php echo htmlspecialchars($search_query); ?>" placeholder="Search by serial number" style="flex:1; padding:8px 12px; border:1px solid #cbd5e1; border-radius:6px; box-sizing:border-box; font-size:13px;">
                <button type="submit" style="background:#334155; color:#fff; border:none; padding:8px 14px; border-radius:6px; font-weight:700; font-size:13px; cursor:pointer;">Search</button>
            </form>
            <div style="display:flex; gap:8px; flex-wrap:wrap;">
                <?php foreach (array_merge(['All'], $statuses) as $f): ?>
                    <a href="?status=<?php echo $f; ?><?php echo $search_query !== '' ? '&q=' . urlencode($search_query) : ''; ?>" style="text-decoration:none; padding:6px 12px; border-radius:6px; font-size:12px; font-weight:700; <?php echo $status_filter===$f ? 'background:#8b0000; color:#fff;' : 'background:#fff; color:#334155; border:1px solid #cbd5e1;'; ?>"><?php echo $f; ?></a>
                <?php endforeach; ?>
            </div>
        </div>

        <div style="background:#fff; border:1px solid #e2e8f0; border-radius:8px; overflow-x:auto;">
            <table style="width:100%; border-collapse:collapse; text-align:left; font-size:13px;">
                <thead>
                    <tr style="background:#f8fafc; border-bottom:2px solid #e2e8f0; color:#475569; text-transform:uppercase; font-size:12px;">
                        <th style="padding:12px 16px;">Serial #</th>
                        <th style="padding:12px 16px;">Type</th>
                        <th style="padding:12px 16px;">Component</th>
                        <th style="padding:12px 16px;">Donor</th>
                        <th style="padding:12px 16px;">Collected</th>
                        <th style="padding:12px 16px;">Expires</th>
                        <th style="padding:12px 16px;">Status</th>
                        <th style="padding:12px 16px;">Patient</th>
                        <th style="padding:12px 16px;"></th>
                    </tr>
                </thead>
                <tbody>
                <?php if (empty($units)): ?>
                    <tr><td colspan="9" style="padding:20px; text-align:center; color:#64748b;">No blood units found.</td></tr>
                <?php else: foreach ($units as $u): $sc = $bs_unit_status_colors[$u['status']] ?? ['bg'=>'#e2e8f0','fg'=>'#475569']; ?>
                    <tr style="border-bottom:1px solid #f1f5f9;">
                        <td style="padding:10px 16px; font-weight:700;"><?php echo htmlspecialchars($u['serial_number']); ?></td>
                        <td style="padding:10px 16px;"><?php echo htmlspecialchars($u['blood_type']); ?></td>
                        <td style="padding:10px 16px;"><?php echo htmlspecialchars($u['component']); ?></td>
                        <td style="padding:10px 16px;"><?php echo htmlspecialchars($u['donor_name'] ?? '—'); ?></td>
                        <td style="padding:10px 16px;"><?php echo htmlspecialchars(bloodsync_format_date($u['collection_date'] ?? null)); ?></td>
                        <td style="padding:10px 16px;"><?php echo htmlspecialchars(bloodsync_format_date($u['expiration_date'] ?? null)); ?></td>
                        <td style="padding:10px 16px;"><span style="padding:3px 8px; border-radius:10px; font-size:11px; font-weight:700; background:<?php echo $sc['bg']; ?>; color:<?php echo $sc['fg']; ?>;"><?php echo htmlspecialchars($u['status']); ?></span></td>
                        <td style="padding:10px 16px;"><?php echo $u['status'] === 'Transfused' ? htmlspecialchars($u['patient_name'] ?? '—') : '—'; ?></td>
                        <td style="padding:10px 16px;"><a href="?view=<?php echo $u['id']; ?>" style="color:#8b0000; font-weight:700; font-size:12px; text-decoration:none;">View →</a></td>
                    </tr>
                <?php endforeach; endif; ?>
                </tbody>
            </table>
        </div>

    <?php endif; ?>

</div>

</main> <!-- Close Main Container opened in header.php -->
</div> <!-- Close Body Wrapper Container opened in header.php -->

</body>
</html>
