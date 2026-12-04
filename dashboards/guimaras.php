<?php
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

if (!isset($_SESSION['username']) || ($_SESSION['role'] ?? '') !== 'chapter') {
    echo "<script>alert('Unauthorized access. Please log in as a Red Cross Chapter.'); window.location='../index.php';</script>";
    exit();
}

require_once "../config/db.php";
require_once "../includes/blood_request_helpers.php";
require_once "../includes/critical_stock_helpers.php";
require_once "../includes/donation_approval_helpers.php";
bloodsync_ensure_blood_request_approval_schema($pdo);
bloodsync_ensure_critical_stock_schema($pdo);
bloodsync_ensure_donation_approval_schema($pdo);

$username = $_SESSION['username'];
$chapter_id = 0;
$chapter_name = '';
$dashboard_error = "";

try {
    $chapter_stmt = $pdo->prepare("SELECT id, chapter_name FROM chapters WHERE username = ? LIMIT 1");
    $chapter_stmt->execute([$username]);
    $chapter = $chapter_stmt->fetch(PDO::FETCH_ASSOC);
    if ($chapter) {
        $chapter_id = (int)$chapter['id'];
        $chapter_name = $chapter['chapter_name'];
        $_SESSION['chapter_id'] = $chapter_id;
    } else {
        $dashboard_error = "Unable to identify this chapter. Please contact the system administrator.";
    }
} catch (PDOException $e) {
    $chapter_id = 0;
    $dashboard_error = "Unable to load chapter information. Please try again later.";
}

$chapter_name = $chapter_name !== '' ? $chapter_name : 'Chapter';
$page_title = "Red Cross " . $chapter_name . " Dashboard";

// Fetch Blood Group Availability
$blood_counts = ['A+' => 0, 'A-' => 0, 'B+' => 0, 'B-' => 0, 'AB+' => 0, 'AB-' => 0, 'O+' => 0, 'O-' => 0];
if ($chapter_id > 0) {
    try {
        $stmt = $pdo->prepare("SELECT blood_type, COUNT(*) AS total FROM blood_units WHERE chapter_id = ? AND status = 'Available' AND expiration_date IS NOT NULL AND expiration_date >= CURDATE() GROUP BY blood_type");
        $stmt->execute([$chapter_id]);
        while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
            if (array_key_exists($row['blood_type'], $blood_counts)) {
                $blood_counts[$row['blood_type']] = (int)$row['total'];
            }
        }
    } catch (PDOException $e) {
        $dashboard_error = "Unable to load inventory data. Please try again later.";
    }
}

// Keep the existing critical threshold and distinguish nearby low stock.
$critical_stock_threshold = 10;
$low_stock_threshold = 20;

// Calculate total overall units available
$total_available_units = array_sum($blood_counts);

$donation_counts = ['Pending Approval' => 0, 'Approved' => 0, 'Rejected' => 0];
$approved_donation_units_in_inventory = 0;
$pending_donations_preview = [];
if ($chapter_id > 0) {
    try {
        $donation_count_stmt = $pdo->prepare("SELECT approval_status, COUNT(*) AS total FROM donation_records WHERE chapter_id = ? GROUP BY approval_status");
        $donation_count_stmt->execute([$chapter_id]);
        foreach ($donation_count_stmt->fetchAll(PDO::FETCH_ASSOC) as $donation_count) {
            if (isset($donation_counts[$donation_count['approval_status']])) {
                $donation_counts[$donation_count['approval_status']] = (int)$donation_count['total'];
            }
        }

        $approved_units_stmt = $pdo->prepare("
            SELECT COUNT(*)
            FROM blood_units bu
            JOIN donation_records dr ON dr.id = bu.donation_record_id AND dr.chapter_id = bu.chapter_id
            WHERE bu.chapter_id = ? AND dr.approval_status = 'Approved'
              AND bu.status = 'Available' AND bu.expiration_date IS NOT NULL
              AND bu.expiration_date >= CURDATE()
        ");
        $approved_units_stmt->execute([$chapter_id]);
        $approved_donation_units_in_inventory = (int)$approved_units_stmt->fetchColumn();

        $pending_preview_stmt = $pdo->prepare("
            SELECT dr.id, dr.donor_id, dr.donation_date, dr.blood_type, dr.units, dr.component,
                   d.full_name AS donor_name,
                   COALESCE(
                       (SELECT GROUP_CONCAT(dru.serial_number ORDER BY dru.id SEPARATOR ', ')
                        FROM donation_record_units dru WHERE dru.donation_record_id = dr.id),
                       dr.blood_unit_serial_number
                   ) AS serial_numbers
            FROM donation_records dr
            JOIN donors d ON d.id = dr.donor_id AND d.chapter_id = dr.chapter_id
            WHERE dr.chapter_id = ? AND dr.approval_status = 'Pending Approval'
            ORDER BY dr.created_at DESC, dr.id DESC
            LIMIT 5
        ");
        $pending_preview_stmt->execute([$chapter_id]);
        $pending_donations_preview = $pending_preview_stmt->fetchAll(PDO::FETCH_ASSOC);
    } catch (PDOException $e) {
        error_log('Chapter donation summary failed: ' . $e->getMessage());
        $dashboard_error = "Unable to load donation approval information. Please try again later.";
    }
}

// Fetch Active Requests
$recent_requests = [];
$urgent_requests = [];
$active_requisition_count = 0;
if ($chapter_id > 0) {
    try {
        $stmt = $pdo->prepare("SELECT r.*, h.hospital_name, (SELECT COALESCE(SUM(bru.quantity), 0) FROM blood_request_units bru WHERE bru.request_id = r.id) AS approved_units FROM blood_requests r LEFT JOIN hospitals h ON h.id = r.hospital_id AND h.chapter_id = r.chapter_id WHERE r.chapter_id = ? AND r.status IN ('Pending', 'Partially Approved', 'Approved', 'Shipped') ORDER BY r.created_at DESC");
        $stmt->execute([$chapter_id]);
        $recent_requests = $stmt->fetchAll(PDO::FETCH_ASSOC);
        $active_requisition_count = count($recent_requests);
        $urgent_requests = array_values(array_filter(
            $recent_requests,
            static function (array $request): bool {
                return ($request['urgency'] ?? '') === 'Emergency';
            }
        ));
    } catch (PDOException $e) {
        $dashboard_error = "Unable to load hospital requests. Please try again later.";
    }
}

$hospital_critical_alerts = [];
$hospital_critical_alert_count = 0;
if ($chapter_id > 0) {
    try {
        $hospital_ids_stmt = $pdo->prepare("SELECT id FROM hospitals WHERE chapter_id = ?");
        $hospital_ids_stmt->execute([$chapter_id]);
        foreach (array_map('intval', $hospital_ids_stmt->fetchAll(PDO::FETCH_COLUMN)) as $hospital_id) {
            bloodsync_reconcile_hospital_critical_stock($pdo, $hospital_id);
        }

        $alerts_stmt = $pdo->prepare("
            SELECT a.alert_id, a.hospital_id, a.blood_type, a.component, a.current_stock, a.buffer_quantity,
                   a.stock_deficit, a.alert_status, a.triggered_at, h.hospital_name
            FROM critical_stock_alerts a
            JOIN hospitals h ON h.id = a.hospital_id
            WHERE a.red_cross_chapter_id = ? AND h.chapter_id = ?
              AND a.alert_status IN ('Active', 'Acknowledged')
            ORDER BY a.triggered_at DESC, a.alert_id DESC
        ");
        $alerts_stmt->execute([$chapter_id, $chapter_id]);
        $hospital_critical_alerts = $alerts_stmt->fetchAll(PDO::FETCH_ASSOC);
        $alert_count_stmt = $pdo->prepare("
            SELECT COUNT(*)
            FROM critical_stock_alerts a
            JOIN hospitals h ON h.id = a.hospital_id
            WHERE a.red_cross_chapter_id = ? AND h.chapter_id = ?
              AND a.alert_status IN ('Active', 'Acknowledged')
        ");
        $alert_count_stmt->execute([$chapter_id, $chapter_id]);
        $hospital_critical_alert_count = (int)$alert_count_stmt->fetchColumn();
    } catch (Throwable $e) {
        error_log('Chapter hospital critical stock alerts failed: ' . $e->getMessage());
        $dashboard_error = "Unable to load hospital critical stock alerts. Please try again later.";
    }
}

include_once "../includes/header.php";
?>

<!-- MAIN CONTENT AREA (PARALLEL TO SIDEBAR) -->
<div style="padding: 24px; flex: 1;">

    <?php if ($dashboard_error !== ''): ?>
        <div role="alert" style="background:#fef2f2; border-left:4px solid #dc2626; color:#b91c1c; padding:12px 16px; border-radius:6px; margin-bottom:20px; font-size:14px; font-weight:600;"><?php echo htmlspecialchars($dashboard_error); ?></div>
    <?php endif; ?>

    <!-- TOP SYSTEM OVERVIEW CARD -->
    <div style="background: #ffffff; border-radius: 8px; padding: 24px; border: 1px solid #e2e8f0; box-shadow: 0 1px 3px rgba(0,0,0,0.05); margin-bottom: 24px;">
        <div style="display: flex; align-items: center; justify-content: space-between; gap: 10px; margin-bottom: 8px; flex-wrap: wrap;">
            <h2 style="margin: 0; font-size: 18px; color: #0f172a; font-weight: 800;">About BloodSync System</h2>
            <a href="<?php echo $base_path; ?>about.php" style="display: inline-flex; align-items: center; background: #8b0000; color: #ffffff; text-decoration: none; padding: 8px 14px; border-radius: 6px; font-size: 12px; font-weight: 700;">About System</a>
        </div>
        <p style="color: #475569; font-size: 14px; line-height: 1.6; margin-bottom: 0;">
            BloodSync is a centralized medical inventory platform connecting the Philippine Red Cross <?php echo htmlspecialchars($chapter_name); ?> with authorized regional healthcare facilities. The system monitors blood stock availability, tracks cross-matching workflows, processes inter-facility transfers, and verifies donor eligibility in real time.
        </p>
    </div>

    <!-- METRICS OVERVIEW CARDS -->
    <div style="display: grid; grid-template-columns: repeat(auto-fit, minmax(200px, 1fr)); gap: 16px; margin-bottom: 24px;">
        <a href="donation_approvals.php?status=Pending%20Approval" style="background:#fff; border-radius:8px; padding:18px; border:1px solid #e2e8f0; box-shadow:0 1px 2px rgba(0,0,0,0.03); text-decoration:none;">
            <span style="font-size:11px; font-weight:700; color:#64748b; text-transform:uppercase; display:block;">Total Pending Donations</span>
            <span style="font-size:24px; font-weight:800; color:#b45309; margin-top:4px; display:block;"><?= $donation_counts['Pending Approval'] ?> <span style="font-size:12px; font-weight:600; color:#64748b;">Review</span></span>
        </a>
        <div style="background:#fff; border-radius:8px; padding:18px; border:1px solid #e2e8f0; box-shadow:0 1px 2px rgba(0,0,0,0.03);">
            <span style="font-size:11px; font-weight:700; color:#64748b; text-transform:uppercase; display:block;">Total Approved Donations</span>
            <span style="font-size:24px; font-weight:800; color:#16a34a; margin-top:4px; display:block;"><?= $donation_counts['Approved'] ?></span>
        </div>
        <div style="background:#fff; border-radius:8px; padding:18px; border:1px solid #e2e8f0; box-shadow:0 1px 2px rgba(0,0,0,0.03);">
            <span style="font-size:11px; font-weight:700; color:#64748b; text-transform:uppercase; display:block;">Total Rejected Donations</span>
            <span style="font-size:24px; font-weight:800; color:#dc2626; margin-top:4px; display:block;"><?= $donation_counts['Rejected'] ?></span>
        </div>
        <div style="background:#fff; border-radius:8px; padding:18px; border:1px solid #e2e8f0; box-shadow:0 1px 2px rgba(0,0,0,0.03);">
            <span style="font-size:11px; font-weight:700; color:#64748b; text-transform:uppercase; display:block;">Total Approved Blood Units in Inventory</span>
            <span style="font-size:24px; font-weight:800; color:#0f172a; margin-top:4px; display:block;"><?= $approved_donation_units_in_inventory ?> <span style="font-size:12px; font-weight:600; color:#64748b;">Available</span></span>
        </div>
        <div style="background: #ffffff; border-radius: 8px; padding: 18px; border: 1px solid #e2e8f0; box-shadow: 0 1px 2px rgba(0,0,0,0.03);">
            <span style="font-size: 11px; font-weight: 700; color: #64748b; text-transform: uppercase; display: block;">Total Available Units</span>
            <span style="font-size: 24px; font-weight: 800; color: #0f172a; margin-top: 4px; display: block;"><?php echo $total_available_units; ?> <span style="font-size: 12px; font-weight: 600; color: #64748b;">Bags</span></span>
        </div>
        <div style="background: #ffffff; border-radius: 8px; padding: 18px; border: 1px solid #e2e8f0; box-shadow: 0 1px 2px rgba(0,0,0,0.03);">
            <span style="font-size: 11px; font-weight: 700; color: #64748b; text-transform: uppercase; display: block;">Active Requisitions</span>
            <span style="font-size: 24px; font-weight: 800; color: #8b0000; margin-top: 4px; display: block;"><?php echo $active_requisition_count; ?> <span style="font-size: 12px; font-weight: 600; color: #64748b;">Active</span></span>
        </div>
        <div style="background:#fff; border-radius:8px; padding:18px; border:1px solid #e2e8f0; box-shadow:0 1px 2px rgba(0,0,0,0.03);">
            <span style="font-size:11px; font-weight:700; color:#64748b; text-transform:uppercase; display:block;">Hospital Stock Alerts</span>
            <span style="font-size:24px; font-weight:800; color:<?php echo $hospital_critical_alerts ? '#dc2626' : '#16a34a'; ?>; margin-top:4px; display:block;">
                <?php echo $hospital_critical_alert_count; ?> <span style="font-size:12px; font-weight:600; color:#64748b;">Active / Acknowledged</span>
            </span>
        </div>
    </div>

    <!-- PENDING DONATED BLOOD -->
    <div style="margin-bottom:30px;">
        <div style="display:flex; justify-content:space-between; align-items:center; gap:12px; flex-wrap:wrap; margin-bottom:12px;">
            <h3 style="margin:0; font-size:16px; font-weight:800; color:#0f172a;">Pending Donated Blood</h3>
            <a href="donation_approvals.php" style="font-size:12px; color:#8b0000; text-decoration:none; font-weight:700;">Review Donations →</a>
        </div>
        <div style="background:#fff; border-radius:8px; border:1px solid #e2e8f0; max-height:300px; overflow:auto;">
            <table style="width:100%; min-width:750px; border-collapse:collapse; text-align:left; font-size:12px;">
                <thead><tr style="background:#f8fafc; border-bottom:1px solid #e2e8f0; color:#475569; text-transform:uppercase; font-size:10px;">
                    <th style="padding:10px 12px;">Donation ID</th><th style="padding:10px 12px;">Donor</th><th style="padding:10px 12px;">Blood Type / Component</th><th style="padding:10px 12px;">Serial Number(s)</th><th style="padding:10px 12px;">Donation Date</th><th style="padding:10px 12px;">Units</th><th style="padding:10px 12px;">Action</th>
                </tr></thead>
                <tbody>
                    <?php if (!$pending_donations_preview): ?>
                        <tr><td colspan="7" style="padding:20px; text-align:center; color:#64748b;">No donations are waiting for approval.</td></tr>
                    <?php else: foreach ($pending_donations_preview as $pending_donation): ?>
                        <tr style="border-bottom:1px solid #f1f5f9;">
                            <td style="padding:10px 12px; font-weight:700;">#DON-<?= (int)$pending_donation['id'] ?></td>
                            <td style="padding:10px 12px;"><?= htmlspecialchars($pending_donation['donor_name']) ?><br><span style="color:#64748b;">Donor #<?= (int)$pending_donation['donor_id'] ?></span></td>
                            <td style="padding:10px 12px;"><strong style="color:#8b0000;"><?= htmlspecialchars($pending_donation['blood_type']) ?></strong><br><?= htmlspecialchars($pending_donation['component']) ?></td>
                            <td style="padding:10px 12px; font-family:monospace;"><?= htmlspecialchars($pending_donation['serial_numbers'] ?: '—') ?></td>
                            <td style="padding:10px 12px;"><?= htmlspecialchars(bloodsync_format_date($pending_donation['donation_date'])) ?></td>
                            <td style="padding:10px 12px;"><?= (int)$pending_donation['units'] ?></td>
                            <td style="padding:10px 12px;"><a href="donation_approvals.php?id=<?= (int)$pending_donation['id'] ?>#decision" style="background:#8b0000; color:#fff; text-decoration:none; padding:6px 9px; border-radius:5px; font-size:10px; font-weight:700;">Review</a></td>
                        </tr>
                    <?php endforeach; endif; ?>
                </tbody>
            </table>
        </div>
    </div>

    <!-- BLOOD GROUP AVAILABILITY -->
    <div id="chapter-stock" style="margin-bottom: 30px;">
        <div style="display: flex; justify-content: space-between; align-items: center; margin-bottom: 12px;">
            <h3 style="margin: 0; font-size: 16px; font-weight: 800; color: #0f172a;">Blood Inventory Status by Type</h3>
            <span style="font-size: 12px; color: #64748b;">Live Aggregated Units</span>
        </div>

        <div style="display: grid; grid-template-columns: repeat(auto-fit, minmax(130px, 1fr)); gap: 12px;">
            <?php foreach ($blood_counts as $type => $units): ?>
                <?php
                    $is_critical = $units < $critical_stock_threshold;
                    $is_low = !$is_critical && $units < $low_stock_threshold;
                    $bg_color = $is_critical ? '#fef2f2' : ($is_low ? '#fffbeb' : '#ffffff');
                    $border_color = $is_critical ? '#fca5a5' : ($is_low ? '#fcd34d' : '#e2e8f0');
                    $badge_color = $is_critical ? '#dc2626' : ($is_low ? '#b45309' : '#16a34a');
                ?>
                <div style="background: <?php echo $bg_color; ?>; border: 1px solid <?php echo $border_color; ?>; border-radius: 8px; padding: 16px; text-align: center; box-shadow: 0 1px 2px rgba(0,0,0,0.03);">
                    <span style="display: inline-block; font-size: 14px; font-weight: 800; color: #8b0000; background: #fee2e2; width: 36px; height: 36px; line-height: 36px; border-radius: 50%; margin-bottom: 8px;"><?php echo $type; ?></span>
                    <div style="font-size: 22px; font-weight: 800; color: #0f172a;"><?php echo $units; ?></div>
                    <span style="font-size: 11px; font-weight: 700; color: <?php echo $badge_color; ?>;">
                        <?php echo $is_critical ? 'Critical Stock' : ($is_low ? 'Low Stock' : 'Sufficient'); ?>
                    </span>
                </div>
            <?php endforeach; ?>
        </div>
    </div>

    <!-- HOSPITAL CRITICAL STOCK ALERTS -->
    <div style="margin-bottom:30px;">
        <div style="display:flex; justify-content:space-between; align-items:center; gap:12px; flex-wrap:wrap; margin-bottom:12px;">
            <h3 style="margin:0; font-size:16px; font-weight:800; color:#0f172a;">Hospital Critical Stock Alerts</h3>
            <a href="critical_stock_alerts.php" style="font-size:12px; color:#8b0000; text-decoration:none; font-weight:700;">View Alert History →</a>
        </div>
        <div style="background:#fff; border-radius:8px; border:1px solid #e2e8f0; max-height:340px; overflow:auto;">
            <table style="width:100%; min-width:850px; border-collapse:collapse; text-align:left; font-size:12px;">
                <thead><tr style="background:#f8fafc; border-bottom:1px solid #e2e8f0; color:#475569; text-transform:uppercase; font-size:10px;">
                    <th style="padding:11px 14px;">Hospital</th><th style="padding:11px 14px;">Blood Type / Component</th><th style="padding:11px 14px;">Current / Buffer</th><th style="padding:11px 14px;">Deficit</th><th style="padding:11px 14px;">Triggered</th><th style="padding:11px 14px;">Status</th><th style="padding:11px 14px;">Action</th>
                </tr></thead>
                <tbody>
                    <?php if (!$hospital_critical_alerts): ?>
                        <tr><td colspan="7" style="padding:22px; text-align:center; color:#64748b;">No active or acknowledged hospital stock alerts.</td></tr>
                    <?php else: foreach ($hospital_critical_alerts as $stock_alert): ?>
                        <tr style="border-bottom:1px solid #f1f5f9;">
                            <td style="padding:10px 14px; font-weight:700;"><?php echo htmlspecialchars($stock_alert['hospital_name']); ?></td>
                            <td style="padding:10px 14px;"><strong style="color:#8b0000;"><?php echo htmlspecialchars($stock_alert['blood_type']); ?></strong><br><?php echo htmlspecialchars($stock_alert['component']); ?></td>
                            <td style="padding:10px 14px;"><?php echo (int)$stock_alert['current_stock']; ?> / <?php echo (int)$stock_alert['buffer_quantity']; ?> units</td>
                            <td style="padding:10px 14px; color:#b91c1c; font-weight:800;"><?php echo (int)$stock_alert['stock_deficit']; ?> units</td>
                            <td style="padding:10px 14px;"><?php echo htmlspecialchars(bloodsync_format_date($stock_alert['triggered_at'], true)); ?></td>
                            <td style="padding:10px 14px;"><span style="padding:3px 8px; border-radius:10px; background:<?php echo $stock_alert['alert_status'] === 'Acknowledged' ? '#dbeafe' : '#fee2e2'; ?>; color:<?php echo $stock_alert['alert_status'] === 'Acknowledged' ? '#1d4ed8' : '#991b1b'; ?>; font-size:10px; font-weight:700;"><?php echo htmlspecialchars($stock_alert['alert_status']); ?></span></td>
                            <td style="padding:10px 14px;"><a href="critical_stock_alerts.php?alert_id=<?php echo (int)$stock_alert['alert_id']; ?>" style="background:#334155; color:#fff; text-decoration:none; padding:6px 9px; border-radius:5px; font-size:10px; font-weight:700;">Open Alert</a></td>
                        </tr>
                    <?php endforeach; endif; ?>
                </tbody>
            </table>
        </div>
    </div>

    <!-- ACTIVE EMERGENCY BLOOD REQUESTS -->
    <div>
        <div style="display: flex; justify-content: space-between; align-items: center; margin-bottom: 12px;">
            <h3 style="margin: 0; font-size: 16px; font-weight: 800; color: #0f172a;">Urgent Hospital Blood Requests</h3>
            <a href="manage_requests.php" style="font-size: 12px; color: #8b0000; text-decoration: none; font-weight: 700;">View All Requisitions →</a>
        </div>

        <div style="background: #ffffff; border-radius: 8px; border: 1px solid #e2e8f0; max-height:340px; overflow:auto; box-shadow: 0 1px 3px rgba(0,0,0,0.05);">
            <table style="width: 100%; border-collapse: collapse; text-align: left; font-size: 13px;">
                <thead>
                    <tr style="background: #f8fafc; border-bottom: 2px solid #e2e8f0; color: #475569; font-size: 12px; text-transform: uppercase;">
                        <th style="padding: 14px 18px;">Request ID</th>
                        <th style="padding: 14px 18px;">Medical Facility</th>
                        <th style="padding: 14px 18px;">Blood Group</th>
                        <th style="padding: 14px 18px;">Units</th>
                        <th style="padding: 14px 18px;">Date</th>
                        <th style="padding: 14px 18px;">Urgency</th>
                        <th style="padding: 14px 18px;">Status</th>
                        <th style="padding: 14px 18px; text-align: center;">Action</th>
                    </tr>
                </thead>
                <tbody>
                    <?php if (!empty($urgent_requests)): ?>
                        <?php foreach ($urgent_requests as $req): ?>
                            <tr style="border-bottom: 1px solid #f1f5f9;">
                                <td style="padding: 14px 18px; font-weight: 800; color: #334155;">#REQ-<?php echo htmlspecialchars($req['id']); ?></td>
                                <td style="padding: 14px 18px; font-weight: 600; color: #0f172a;"><?php echo htmlspecialchars($req['hospital_name'] ?? 'Partner Hospital'); ?></td>
                                <td style="padding: 14px 18px;"><span style="background: #fee2e2; color: #991b1b; padding: 3px 10px; border-radius: 12px; font-weight: 800; font-size: 12px;"><?php echo htmlspecialchars($req['blood_type']); ?></span></td>
                                <td style="padding: 14px 18px; font-weight: 700;"><?php echo (int)$req['units']; ?> requested / <?php echo (int)$req['approved_units']; ?> approved</td>
                                <td style="padding: 14px 18px;"><?php echo htmlspecialchars(bloodsync_format_date($req['created_at'] ?? null, true)); ?></td>
                                <td style="padding: 14px 18px;">
                                    <?php if (($req['urgency'] ?? '') === 'Emergency'): ?>
                                        <span style="color: #dc2626; font-weight: 800;">⚠️ Emergency</span>
                                    <?php else: ?>
                                        <span style="color: #64748b; font-weight: 600;">Routine</span>
                                    <?php endif; ?>
                                </td>
                                <td style="padding: 14px 18px;">
                                    <?php
                                        $request_status_colors = [
                                            'Pending' => ['#fef3c7', '#92400e'],
                                            'Partially Approved' => ['#ffedd5', '#9a3412'],
                                            'Approved' => ['#dbeafe', '#1d4ed8'],
                                            'Shipped' => ['#ede9fe', '#6d28d9'],
                                        ];
                                        [$status_background, $status_foreground] = $request_status_colors[$req['status']] ?? ['#f1f5f9', '#475569'];
                                    ?>
                                    <span style="background: <?php echo $status_background; ?>; color: <?php echo $status_foreground; ?>; padding: 4px 8px; border-radius: 4px; font-size: 11px; font-weight: 700;"><?php echo htmlspecialchars($req['status']); ?></span>
                                </td>
                                <td style="padding: 14px 18px; text-align: center;">
                                    <a href="process_request.php?id=<?php echo (int)$req['id']; ?>" style="background: #8b0000; color: #ffffff; text-decoration: none; padding: 6px 12px; border-radius: 4px; font-size: 12px; font-weight: 700;">Process Requisition</a>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    <?php else: ?>
                        <tr>
                            <td colspan="8" style="padding: 24px; text-align: center; color: #64748b;">No active emergency hospital requisitions for this chapter.</td>
                        </tr>
                    <?php endif; ?>
                </tbody>
            </table>
        </div>
    </div>

</div>

</main> <!-- Close Main Container opened in header.php -->
</div> <!-- Close Body Wrapper Container opened in header.php -->

</body>
</html>
