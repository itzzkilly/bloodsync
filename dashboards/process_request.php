<?php
if (session_status() === PHP_SESSION_NONE) { session_start(); }

if (!isset($_SESSION['username']) || ($_SESSION['role'] ?? '') !== 'chapter') {
    echo "<script>alert('Unauthorized access. Please log in as a Red Cross Chapter.'); window.location='../index.php';</script>";
    exit();
}

require_once "../config/db.php";
require_once "../includes/blood_request_helpers.php";
require_once "../includes/blood_unit_helpers.php";
require_once "../includes/donation_approval_helpers.php";
bloodsync_ensure_blood_request_approval_schema($pdo);
bloodsync_ensure_donation_approval_schema($pdo);

$username    = $_SESSION['username'];
$chapter_id  = (int)($_SESSION['chapter_id'] ?? 0);
if ($chapter_id <= 0) {
    try {
        $chapter_stmt = $pdo->prepare("SELECT id FROM chapters WHERE LOWER(username) = LOWER(?) LIMIT 1");
        $chapter_stmt->execute([$username]);
        $chapter_id = (int)($chapter_stmt->fetchColumn() ?: 0);
        if ($chapter_id > 0) {
            $_SESSION['chapter_id'] = $chapter_id;
        }
    } catch (PDOException $e) {
        $chapter_id = 0;
    }
}
$chapter_scope = $chapter_id > 0 ? [$chapter_id] : [$username];
$page_title  = "Process Requisition";
$blood_types = ['A+','A-','B+','B-','AB+','AB-','O+','O-'];
$success_msg = "";
$error_msg   = "";

$id = (int)($_GET['id'] ?? $_POST['id'] ?? 0);

$stmt = $pdo->prepare("SELECT r.id, r.chapter_id, r.hospital_id, r.blood_type, r.units, r.component, r.urgency, r.status, r.notes, r.time_prepared, r.date_prepared, r.or_number, r.psi_number, r.med_tech_on_duty, r.created_at, h.hospital_name, h.location AS hospital_location FROM blood_requests r JOIN hospitals h ON r.hospital_id = h.id WHERE r.id = ? AND r.chapter_id = ?");
$stmt->execute([$id, $chapter_id]);
$req = $stmt->fetch();

if (!$req) {
    echo "<script>alert('Request not found.'); window.location='manage_requests.php';</script>";
    exit();
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = $_POST['action'] ?? '';

    try {
        if ($action === 'approve') {
            $requested_approval = filter_var($_POST['approved_units'] ?? null, FILTER_VALIDATE_INT);
            if ($requested_approval === false || $requested_approval === null || $requested_approval <= 0) {
                throw new InvalidArgumentException('Enter a number of units greater than zero to approve.');
            }

            $pdo->beginTransaction();
            try {
                $lock_stmt = $pdo->prepare("SELECT id, chapter_id, hospital_id, blood_type, units, component, status FROM blood_requests WHERE id = ? AND chapter_id = ? FOR UPDATE");
                $lock_stmt->execute([$id, $chapter_id]);
                $locked_request = $lock_stmt->fetch();
                if (!$locked_request || !in_array($locked_request['status'], ['Pending', 'Partially Approved'], true)) {
                    throw new RuntimeException('This request is no longer available for approval.');
                }

                $approved_stmt = $pdo->prepare("SELECT quantity FROM blood_request_units WHERE request_id = ? FOR UPDATE");
                $approved_stmt->execute([$id]);
                $approved_before = array_sum(array_map('intval', $approved_stmt->fetchAll(PDO::FETCH_COLUMN)));
                $remaining_before = max(0, (int)$locked_request['units'] - $approved_before);
                if ($requested_approval > $remaining_before) {
                    throw new InvalidArgumentException("You can approve at most {$remaining_before} remaining unit(s).");
                }

                $serials_input = $_POST['lab_serial'] ?? [];
                if (!is_array($serials_input)) {
                    throw new InvalidArgumentException('Select a serial number for each approved unit.');
                }
                $serials = array_values(array_filter(array_map('trim', $serials_input), function ($serial) {
                    return $serial !== '';
                }));

                $available_stmt = $pdo->prepare("SELECT bu.* FROM blood_units bu WHERE (bu.chapter_id = ? OR bu.chapter_id = ?) AND bu.blood_type = ? AND bu.component = ? AND bu.status = 'Available' AND bu.expiration_date IS NOT NULL AND bu.expiration_date >= CURDATE() AND (bu.donation_record_id IS NULL OR EXISTS (SELECT 1 FROM donation_records dr WHERE dr.id = bu.donation_record_id AND dr.approval_status = 'Approved')) ORDER BY bu.expiration_date ASC, bu.created_at ASC FOR UPDATE");
                $available_stmt->execute([$chapter_id, $username, $locked_request['blood_type'], $locked_request['component']]);
                $available_units = $available_stmt->fetchAll();
                if ($requested_approval > count($available_units)) {
                    throw new RuntimeException('There are not enough matching blood units available for this approval.');
                }
                if (count($serials) !== $requested_approval || count(array_unique($serials)) !== $requested_approval) {
                    throw new InvalidArgumentException("Select exactly {$requested_approval} different serial number(s).");
                }

                $available_by_serial = [];
                foreach ($available_units as $available_unit) {
                    $available_by_serial[$available_unit['serial_number']] = $available_unit;
                }
                if (count(array_diff($serials, array_keys($available_by_serial))) > 0) {
                    throw new RuntimeException('One or more selected serial numbers are no longer available for this request.');
                }

                $time_prepared = trim($_POST['time_prepared'] ?? '');
                $time_prepared = $time_prepared !== '' ? $time_prepared : date('h:i A');
                $date_prepared = $_POST['date_prepared'] ?? '';
                $date_prepared = $date_prepared !== '' ? $date_prepared : date('Y-m-d');
                $or_number = trim($_POST['or_number'] ?? '');
                $psi_number = trim($_POST['psi_number'] ?? '');
                $med_tech_on_duty = trim($_POST['med_tech_on_duty'] ?? '');
                $lab_remarks = $_POST['lab_remarks'] ?? [];
                if (!is_array($lab_remarks)) {
                    $lab_remarks = [];
                }

                foreach ($serials as $i => $serial) {
                    $unit = $available_by_serial[$serial];
                    $blood_unit_id = (int)$unit['id'];

                    $pdo->prepare("
                        INSERT INTO blood_request_units
                            (request_id, blood_unit_id, blood_type, component, quantity, collection_date, expiration_date, remarks)
                        VALUES (?, ?, ?, ?, 1, ?, ?, ?)
                    ")->execute([
                        $id, $blood_unit_id, $locked_request['blood_type'], $locked_request['component'],
                        $unit['collection_date'], $unit['expiration_date'], trim($lab_remarks[$i] ?? '') ?: null,
                    ]);

                    $reserve_stmt = $pdo->prepare("UPDATE blood_units SET status = 'Reserved', hospital_id = ?, blood_request_id = ? WHERE id = ? AND status = 'Available'");
                    $reserve_stmt->execute([$locked_request['hospital_id'], $id, $blood_unit_id]);
                    if ($reserve_stmt->rowCount() !== 1) {
                        throw new RuntimeException('A selected blood unit is no longer available. Please try again.');
                    }
                    bloodsync_log_unit_status($pdo, $blood_unit_id, 'Reserved', "Allocated to request #REQ-{$id}", $username);
                }

                $approved_after = $approved_before + $requested_approval;
                $remaining_after = (int)$locked_request['units'] - $approved_after;
                $new_status = $remaining_after === 0 ? 'Approved' : 'Partially Approved';
                $pdo->prepare("
                    UPDATE blood_requests SET
                        status = ?, time_prepared = ?, date_prepared = ?, or_number = ?, psi_number = ?, med_tech_on_duty = ?
                    WHERE id = ? AND chapter_id = ?
                ")->execute([
                    $new_status, $time_prepared, $date_prepared, $or_number ?: null, $psi_number ?: null,
                    $med_tech_on_duty ?: null, $id, $chapter_id,
                ]);
                $pdo->prepare("INSERT INTO blood_request_approval_history (request_id, approved_units, remaining_units, approved_by) VALUES (?, ?, ?, ?)")
                    ->execute([$id, $requested_approval, $remaining_after, $username]);

                $hospital_user_stmt = $pdo->prepare("SELECT username FROM hospitals WHERE id = ?");
                $hospital_user_stmt->execute([(int)$locked_request['hospital_id']]);
                $h_username = $hospital_user_stmt->fetchColumn();
                $notification_title = $remaining_after > 0 ? 'Request Partially Approved' : 'Request Approved';
                $notif = $pdo->prepare("INSERT INTO notifications (recipient_type, recipient_username, title, message, type) VALUES ('hospital', ?, ?, ?, 'success')");
                $notif->execute([$h_username, $notification_title, "{$requested_approval} unit(s) of your {$locked_request['units']} requested {$locked_request['blood_type']} unit(s) were approved. {$remaining_after} unit(s) remain pending."]);

                $pdo->commit();
                $success_msg = "{$requested_approval} unit(s) approved and reserved. {$remaining_after} unit(s) remain pending.";
            } catch (Throwable $e) {
                if ($pdo->inTransaction()) {
                    $pdo->rollBack();
                }
                $error_msg = $e instanceof PDOException ? "Database error: " . $e->getMessage() : $e->getMessage();
            }
        } elseif ($action === 'reject') {
            $pdo->beginTransaction();
            try {
                $lock_stmt = $pdo->prepare("SELECT hospital_id, blood_type, units, status FROM blood_requests WHERE id = ? AND chapter_id = ? FOR UPDATE");
                $lock_stmt->execute([$id, $chapter_id]);
                $locked_request = $lock_stmt->fetch();
                if (!$locked_request || $locked_request['status'] !== 'Pending') {
                    throw new RuntimeException('Only requests with no approved units can be rejected.');
                }

                $reason = trim($_POST['reason'] ?? '');
                $pdo->prepare("UPDATE blood_requests SET status = 'Rejected', notes = ? WHERE id = ? AND chapter_id = ?")
                    ->execute([$reason, $id, $chapter_id]);

                $hospital_user_stmt = $pdo->prepare("SELECT username FROM hospitals WHERE id = ?");
                $hospital_user_stmt->execute([(int)$locked_request['hospital_id']]);
                $h_username = $hospital_user_stmt->fetchColumn();
                $notif = $pdo->prepare("INSERT INTO notifications (recipient_type, recipient_username, title, message, type) VALUES ('hospital', ?, 'Request Rejected', ?, 'alert')");
                $notif->execute([$h_username, "Your request for {$locked_request['units']} unit(s) of {$locked_request['blood_type']} was rejected." . ($reason ? " Reason: {$reason}" : '')]);

                $pdo->commit();
                $success_msg = "Request rejected.";
            } catch (Throwable $e) {
                if ($pdo->inTransaction()) {
                    $pdo->rollBack();
                }
                $error_msg = $e instanceof PDOException ? "Database error: " . $e->getMessage() : $e->getMessage();
            }
        } elseif ($action === 'ship') {
            $pdo->beginTransaction();
            try {
                $lock_stmt = $pdo->prepare("SELECT hospital_id, blood_type, status FROM blood_requests WHERE id = ? AND chapter_id = ? FOR UPDATE");
                $lock_stmt->execute([$id, $chapter_id]);
                $locked_request = $lock_stmt->fetch();
                if (!$locked_request || !in_array($locked_request['status'], ['Approved', 'Partially Approved'], true)) {
                    throw new RuntimeException('Only approved units can be marked as shipped.');
                }

                $reserved_stmt = $pdo->prepare("SELECT id FROM blood_units WHERE blood_request_id = ? AND status = 'Reserved' FOR UPDATE");
                $reserved_stmt->execute([$id]);
                $reserved_count = count($reserved_stmt->fetchAll(PDO::FETCH_COLUMN));
                if ($reserved_count === 0) {
                    throw new RuntimeException('There are no reserved units awaiting shipment.');
                }

                $ship_stmt = $pdo->prepare("UPDATE blood_units SET status = 'Shipped' WHERE blood_request_id = ? AND status = 'Reserved'");
                $ship_stmt->execute([$id]);
                if ($ship_stmt->rowCount() !== $reserved_count) {
                    throw new RuntimeException('The reserved units changed before shipment. Please try again.');
                }
                if ($locked_request['status'] === 'Approved') {
                    $pdo->prepare("UPDATE blood_requests SET status = 'Shipped' WHERE id = ? AND chapter_id = ?")
                        ->execute([$id, $chapter_id]);
                }

                $hospital_user_stmt = $pdo->prepare("SELECT username FROM hospitals WHERE id = ?");
                $hospital_user_stmt->execute([(int)$locked_request['hospital_id']]);
                $h_username = $hospital_user_stmt->fetchColumn();
                $notif = $pdo->prepare("INSERT INTO notifications (recipient_type, recipient_username, title, message, type) VALUES ('hospital', ?, 'Blood Shipped', ?, 'success')");
                $notif->execute([$h_username, "{$reserved_count} approved unit(s) of {$locked_request['blood_type']} have been shipped to your facility."]);

                $pdo->commit();
                $success_msg = "{$reserved_count} approved unit(s) marked as shipped.";
            } catch (Throwable $e) {
                if ($pdo->inTransaction()) {
                    $pdo->rollBack();
                }
                $error_msg = $e instanceof PDOException ? "Database error: " . $e->getMessage() : $e->getMessage();
            }
        } else {
            $error_msg = "This action is not available for the current request status.";
        }
    } catch (Throwable $e) {
        $error_msg = $e instanceof PDOException ? "Database error: " . $e->getMessage() : $e->getMessage();
    }

    // Refresh $req so the rest of this page reflects the change just made.
    $stmt = $pdo->prepare("SELECT r.id, r.chapter_id, r.hospital_id, r.blood_type, r.units, r.component, r.urgency, r.status, r.notes, r.time_prepared, r.date_prepared, r.or_number, r.psi_number, r.med_tech_on_duty, r.created_at, h.hospital_name, h.location AS hospital_location FROM blood_requests r JOIN hospitals h ON r.hospital_id = h.id WHERE r.id = ? AND r.chapter_id = ?");
    $stmt->execute([$id, $chapter_id]);
    $req = $stmt->fetch();
}

$lab_units = [];
try {
    $lu_stmt = $pdo->prepare("
        SELECT bru.*, bu.serial_number
        FROM blood_request_units bru
        LEFT JOIN blood_units bu ON bu.id = bru.blood_unit_id
        WHERE bru.request_id = ?
        ORDER BY bru.id ASC
    ");
    $lu_stmt->execute([$id]);
    $lab_units = $lu_stmt->fetchAll();
} catch (PDOException $e) { $lab_units = []; }

$approved_units = 0;
try {
    $approved_stmt = $pdo->prepare("SELECT COALESCE(SUM(quantity), 0) FROM blood_request_units WHERE request_id = ?");
    $approved_stmt->execute([$id]);
    $approved_units = (int)$approved_stmt->fetchColumn();
} catch (PDOException $e) {
    $error_msg = "Unable to load approved unit totals.";
}
$remaining_units = max(0, (int)$req['units'] - $approved_units);
$approval_history = [];
try {
    $history_stmt = $pdo->prepare("SELECT approved_units, remaining_units, approved_by, approved_at FROM blood_request_approval_history WHERE request_id = ? ORDER BY approved_at ASC, id ASC");
    $history_stmt->execute([$id]);
    $approval_history = $history_stmt->fetchAll();
} catch (PDOException $e) {
    $error_msg = "Unable to load approval history.";
}

$available_units = [];
if (in_array(($req['status'] ?? ''), ['Pending', 'Partially Approved'], true)) {
    try {
        $available_stmt = $pdo->prepare("SELECT bu.serial_number, bu.blood_type, bu.component, bu.collection_date, bu.expiration_date FROM blood_units bu WHERE (bu.chapter_id = ? OR bu.chapter_id = ?) AND bu.blood_type = ? AND bu.component = ? AND bu.status = 'Available' AND bu.expiration_date IS NOT NULL AND bu.expiration_date >= CURDATE() AND (bu.donation_record_id IS NULL OR EXISTS (SELECT 1 FROM donation_records dr WHERE dr.id = bu.donation_record_id AND dr.approval_status = 'Approved')) ORDER BY bu.expiration_date ASC, bu.created_at ASC");
        $available_stmt->execute([$chapter_id, $username, $req['blood_type'], $req['component']]);
        $available_units = $available_stmt->fetchAll();
    } catch (PDOException $e) { $available_units = []; }
}
$max_approvable_units = min($remaining_units, count($available_units));

include_once "../includes/header.php";

?>

<div style="padding: 24px; flex: 1;">

    <a href="manage_requests.php" style="display:inline-block; margin-bottom:16px; font-size:13px; color:#8b0000; font-weight:700; text-decoration:none;">← Back to Manage Requests</a>

    <?php if ($success_msg): ?>
        <div role="status" aria-live="polite" style="background:#f0fdf4; border-left:4px solid #16a34a; color:#15803d; padding:12px 16px; border-radius:6px; margin-bottom:20px; font-size:14px; font-weight:600;">✓ <?php echo htmlspecialchars($success_msg); ?></div>
    <?php endif; ?>
    <?php if ($error_msg): ?>
        <div role="alert" style="background:#fef2f2; border-left:4px solid #dc2626; color:#b91c1c; padding:12px 16px; border-radius:6px; margin-bottom:20px; font-size:14px; font-weight:600;">⚠ <?php echo htmlspecialchars($error_msg); ?></div>
    <?php endif; ?>

    <!-- REQUEST SUMMARY (Blood Request Form, Section C) -->
    <div style="background:#fff; border:1px solid #e2e8f0; border-radius:8px; padding:20px; margin-bottom:20px;">
        <div style="display:flex; justify-content:space-between; align-items:center; margin-bottom:14px;">
            <h3 style="margin:0; font-size:15px; font-weight:800; color:#0f172a;">Request #REQ-<?php echo $req['id']; ?></h3>
            <span style="padding:4px 10px; border-radius:10px; font-size:12px; font-weight:700; background:#f1f5f9; color:#334155;"><?php echo htmlspecialchars($req['status']); ?></span>
        </div>
        <div style="display:grid; grid-template-columns: repeat(auto-fit, minmax(180px, 1fr)); gap:12px; font-size:13px;">
            <div><span style="color:#64748b; font-size:11px; text-transform:uppercase; font-weight:700;">Hospital</span><br><?php echo htmlspecialchars($req['hospital_name']); ?></div>
            <div><span style="color:#64748b; font-size:11px; text-transform:uppercase; font-weight:700;">Blood Type</span><br><strong><?php echo htmlspecialchars($req['blood_type']); ?></strong></div>
            <div><span style="color:#64748b; font-size:11px; text-transform:uppercase; font-weight:700;">Total Requested Units</span><br><?php echo (int)$req['units']; ?></div>
            <div><span style="color:#64748b; font-size:11px; text-transform:uppercase; font-weight:700;">Total Approved Units</span><br><?php echo $approved_units; ?></div>
            <div><span style="color:#64748b; font-size:11px; text-transform:uppercase; font-weight:700;">Remaining Pending Units</span><br><?php echo $remaining_units; ?></div>
            <div><span style="color:#64748b; font-size:11px; text-transform:uppercase; font-weight:700;">Urgency</span><br><?php echo htmlspecialchars($req['urgency']); ?></div>
            <div><span style="color:#64748b; font-size:11px; text-transform:uppercase; font-weight:700;">Component</span><br><?php echo htmlspecialchars($req['component'] ?? '—'); ?></div>
        </div>
        <?php $approval_progress = (int)$req['units'] > 0 ? min(100, (int)round($approved_units / (int)$req['units'] * 100)) : 0; ?>
        <div style="margin-top:16px;" role="progressbar" aria-label="Request approval progress" aria-valuemin="0" aria-valuemax="<?php echo (int)$req['units']; ?>" aria-valuenow="<?php echo $approved_units; ?>">
            <div style="display:flex; justify-content:space-between; margin-bottom:5px; color:#475569; font-size:12px; font-weight:700;">
                <span>Approval Progress</span><span><?php echo $approved_units; ?> of <?php echo (int)$req['units']; ?> units</span>
            </div>
            <div style="height:8px; background:#e2e8f0; border-radius:6px; overflow:hidden;">
                <div style="width:<?php echo $approval_progress; ?>%; height:100%; background:#16a34a;"></div>
            </div>
        </div>
    </div>

    <div style="background:#fff; border:1px solid #e2e8f0; border-radius:8px; padding:20px; margin-bottom:20px;">
        <h3 style="margin:0 0 14px; font-size:15px; font-weight:800; color:#0f172a;">Complete Request Details</h3>
        <div style="display:grid; grid-template-columns:repeat(auto-fit,minmax(180px,1fr)); gap:14px; font-size:13px; margin-bottom:18px;">
            <div><span style="color:#64748b; font-size:11px; text-transform:uppercase; font-weight:700;">Request Number</span><br>REQ-<?php echo (int)$req['id']; ?></div>
            <div><span style="color:#64748b; font-size:11px; text-transform:uppercase; font-weight:700;">Hospital</span><br><?php echo htmlspecialchars($req['hospital_name']); ?></div>
            <div><span style="color:#64748b; font-size:11px; text-transform:uppercase; font-weight:700;">Hospital Location</span><br><?php echo htmlspecialchars($req['hospital_location'] ?? '—'); ?></div>
            <div><span style="color:#64748b; font-size:11px; text-transform:uppercase; font-weight:700;">Blood Type / Units</span><br><?php echo htmlspecialchars($req['blood_type']); ?> / <?php echo (int)$req['units']; ?></div>
            <div><span style="color:#64748b; font-size:11px; text-transform:uppercase; font-weight:700;">Component</span><br><?php echo htmlspecialchars($req['component'] ?? '—'); ?></div>
            <div><span style="color:#64748b; font-size:11px; text-transform:uppercase; font-weight:700;">Urgency</span><br><?php echo htmlspecialchars($req['urgency'] ?? '—'); ?></div>
            <div><span style="color:#64748b; font-size:11px; text-transform:uppercase; font-weight:700;">Request Created</span><br><?php echo htmlspecialchars(bloodsync_format_date($req['created_at'] ?? null, true)); ?></div>
            <div style="grid-column:1/-1;"><span style="color:#64748b; font-size:11px; text-transform:uppercase; font-weight:700;">Request Notes</span><br><?php echo nl2br(htmlspecialchars($req['notes'] ?? '—')); ?></div>
        </div>

        <h4 style="margin:0 0 10px; font-size:12px; font-weight:800; color:#8b0000; text-transform:uppercase;">A. Receptionist</h4>
        <div style="display:grid; grid-template-columns:repeat(auto-fit,minmax(160px,1fr)); gap:12px; font-size:13px; margin-bottom:18px;">
            <div><span style="color:#64748b; font-size:11px; font-weight:700;">Time Prepared</span><br><?php echo htmlspecialchars($req['time_prepared'] ?? '—'); ?></div>
            <div><span style="color:#64748b; font-size:11px; font-weight:700;">Date Prepared</span><br><?php echo htmlspecialchars(bloodsync_format_date($req['date_prepared'] ?? null)); ?></div>
            <div><span style="color:#64748b; font-size:11px; font-weight:700;">O.R. #</span><br><?php echo htmlspecialchars($req['or_number'] ?? '—'); ?></div>
            <div><span style="color:#64748b; font-size:11px; font-weight:700;">P.S.I. #</span><br><?php echo htmlspecialchars($req['psi_number'] ?? '—'); ?></div>
            <div><span style="color:#64748b; font-size:11px; font-weight:700;">Medical Technologist on Duty</span><br><?php echo htmlspecialchars($req['med_tech_on_duty'] ?? '—'); ?></div>
        </div>

        <h4 style="margin:0 0 10px; font-size:12px; font-weight:800; color:#8b0000; text-transform:uppercase;">Approval History</h4>
        <?php if (empty($approval_history)): ?>
            <p style="margin:0 0 18px; color:#64748b; font-size:12px;">No approval transactions have been recorded yet.</p>
        <?php else: ?>
            <div style="overflow-x:auto; margin-bottom:18px;">
                <table style="width:100%; border-collapse:collapse; font-size:12px; text-align:left;">
                    <thead><tr style="background:#f8fafc;"><th style="padding:8px;">Date and Time</th><th style="padding:8px;">Units Approved</th><th style="padding:8px;">Approved By</th><th style="padding:8px;">Remaining Pending</th></tr></thead>
                    <tbody>
                    <?php foreach ($approval_history as $approval): ?>
                        <tr style="border-bottom:1px solid #f1f5f9;">
                            <td style="padding:8px;"><?php echo htmlspecialchars(bloodsync_format_date($approval['approved_at'], true)); ?></td>
                            <td style="padding:8px;"><?php echo (int)$approval['approved_units']; ?></td>
                            <td style="padding:8px;"><?php echo htmlspecialchars($approval['approved_by']); ?></td>
                            <td style="padding:8px;"><?php echo (int)$approval['remaining_units']; ?></td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        <?php endif; ?>

        <h4 style="margin:0 0 10px; font-size:12px; font-weight:800; color:#8b0000; text-transform:uppercase;">B. Laboratory — Blood Units</h4>
        <?php if (empty($lab_units)): ?>
            <p style="margin:0; color:#64748b; font-size:12px;">No laboratory blood-unit records have been saved yet.</p>
        <?php else: ?>
            <div style="overflow-x:auto;">
                <table style="width:100%; border-collapse:collapse; font-size:12px; text-align:left;">
                    <thead><tr style="background:#f8fafc;"><th style="padding:8px;">Serial #</th><th style="padding:8px;">Type</th><th style="padding:8px;">Component</th><th style="padding:8px;">Qty</th><th style="padding:8px;">Collected</th><th style="padding:8px;">Expires</th><th style="padding:8px;">Remarks</th></tr></thead>
                    <tbody><?php foreach ($lab_units as $lab_unit): ?><tr style="border-bottom:1px solid #f1f5f9;"><td style="padding:8px; font-family:monospace;"><?php echo htmlspecialchars($lab_unit['serial_number'] ?? '—'); ?></td><td style="padding:8px;"><?php echo htmlspecialchars($lab_unit['blood_type']); ?></td><td style="padding:8px;"><?php echo htmlspecialchars($lab_unit['component']); ?></td><td style="padding:8px;"><?php echo (int)$lab_unit['quantity']; ?></td><td style="padding:8px;"><?php echo htmlspecialchars(bloodsync_format_date($lab_unit['collection_date'] ?? null)); ?></td><td style="padding:8px;"><?php echo htmlspecialchars(bloodsync_format_date($lab_unit['expiration_date'] ?? null)); ?></td><td style="padding:8px;"><?php echo htmlspecialchars($lab_unit['remarks'] ?? '—'); ?></td></tr><?php endforeach; ?></tbody>
                </table>
            </div>
        <?php endif; ?>
    </div>

    <?php if (in_array($req['status'], ['Pending', 'Partially Approved'], true)): ?>

        <div style="display:grid; grid-template-columns: 1.5fr 1fr; gap:20px;">
            <!-- APPROVE FORM: Receptionist + Laboratory sections -->
            <div style="background:#fff; border:1px solid #e2e8f0; border-radius:8px; padding:20px;">
                <h3 style="margin:0 0 16px 0; font-size:15px; font-weight:800; color:#0f172a;">Approve Requisition</h3>
                <form method="POST">
                    <input type="hidden" name="action" value="approve">
                    <input type="hidden" name="id" value="<?php echo $req['id']; ?>">

                    <div style="margin-bottom:14px; padding:12px; background:#f8fafc; border:1px solid #e2e8f0; border-radius:6px;">
                        <label for="approvedUnitsInput" style="display:block; font-size:11px; font-weight:700; color:#475569; margin-bottom:5px;">Units to Approve (<?php echo $remaining_units; ?> remaining)</label>
                        <input type="number" id="approvedUnitsInput" name="approved_units" min="1" max="<?php echo $max_approvable_units; ?>" value="<?php echo $max_approvable_units; ?>" required <?php echo $max_approvable_units === 0 ? 'disabled' : ''; ?> style="width:140px; padding:8px; border:1px solid #cbd5e1; border-radius:6px; box-sizing:border-box;">
                        <span style="margin-left:8px; color:#dc2626; font-size:12px; font-weight:700;">Maximum currently available: <?php echo $max_approvable_units; ?></span>
                    </div>

                    <h4 style="margin:0 0 10px 0; font-size:12px; font-weight:800; color:#8b0000; text-transform:uppercase;">A. Receptionist</h4>
                    <div style="display:grid; grid-template-columns: repeat(auto-fit, minmax(140px, 1fr)); gap:12px; margin-bottom:16px;">
                        <div>
                            <label style="display:block; font-size:11px; font-weight:700; color:#64748b; margin-bottom:4px;">Time Prepared</label>
                            <input type="text" name="time_prepared" value="<?php echo date('h:i A'); ?>" placeholder="e.g. 10:30 AM" style="width:100%; padding:8px; border:1px solid #cbd5e1; border-radius:6px; box-sizing:border-box;">
                        </div>
                        <div>
                            <label style="display:block; font-size:11px; font-weight:700; color:#64748b; margin-bottom:4px;">Date Prepared</label>
                            <input type="date" lang="en-US" name="date_prepared" value="<?php echo date('Y-m-d'); ?>" style="width:100%; padding:8px; border:1px solid #cbd5e1; border-radius:6px; box-sizing:border-box;">
                        </div>
                        <div>
                            <label style="display:block; font-size:11px; font-weight:700; color:#64748b; margin-bottom:4px;">O.R. #</label>
                            <input type="text" name="or_number" style="width:100%; padding:8px; border:1px solid #cbd5e1; border-radius:6px; box-sizing:border-box;">
                        </div>
                        <div>
                            <label style="display:block; font-size:11px; font-weight:700; color:#64748b; margin-bottom:4px;">P.S.I. #</label>
                            <input type="text" name="psi_number" style="width:100%; padding:8px; border:1px solid #cbd5e1; border-radius:6px; box-sizing:border-box;">
                        </div>
                        <div style="grid-column: 1 / -1;">
                            <label style="display:block; font-size:11px; font-weight:700; color:#64748b; margin-bottom:4px;">Medical Technologist on Duty</label>
                            <input type="text" name="med_tech_on_duty" style="width:100%; padding:8px; border:1px solid #cbd5e1; border-radius:6px; box-sizing:border-box;">
                        </div>
                    </div>

                    <h4 style="margin:0 0 10px 0; font-size:12px; font-weight:800; color:#8b0000; text-transform:uppercase;">B. Laboratory — Blood Units</h4>
                    <p style="margin:0 0 8px 0; font-size:11px; color:#dc2626;">Select one available serial number for each requested unit. The blood type and component are fixed from the hospital request.</p>
                    <table id="labUnitsTable" style="width:100%; border-collapse:collapse; font-size:12px; margin-bottom:10px;">
                        <thead>
                            <tr style="background:#f8fafc; text-align:left;">
                                <th style="padding:6px;">Serial #</th>
                                <th style="padding:6px;">Type</th>
                                <th style="padding:6px;">Component</th>
                                <th style="padding:6px;">Qty</th>
                                <th style="padding:6px;">Collected</th>
                                <th style="padding:6px;">Expires</th>
                                <th style="padding:6px;">Remarks</th>
                            </tr>
                        </thead>
                        <tbody id="labUnitsBody">
                            <?php for ($unit_index = 0; $unit_index < $max_approvable_units; $unit_index++): ?>
                                <tr>
                                    <td style="padding:4px;">
                                        <select name="lab_serial[]" class="approval-serial" required style="width:100%; padding:6px; border:1px solid #cbd5e1; border-radius:4px;">
                                            <option value="">Select serial</option>
                                            <?php foreach ($available_units as $available_unit): ?>
                                                <option value="<?php echo htmlspecialchars($available_unit['serial_number']); ?>"><?php echo htmlspecialchars($available_unit['serial_number']); ?></option>
                                            <?php endforeach; ?>
                                        </select>
                                    </td>
                                    <td style="padding:4px;"><input type="text" value="<?php echo htmlspecialchars($req['blood_type']); ?>" readonly style="width:100%; padding:6px; border:1px solid #cbd5e1; border-radius:4px; background:#f8fafc;"><input type="hidden" name="lab_blood_type[]" value="<?php echo htmlspecialchars($req['blood_type']); ?>"></td>
                                    <td style="padding:4px;"><input type="text" value="<?php echo htmlspecialchars($req['component']); ?>" readonly style="width:100%; padding:6px; border:1px solid #cbd5e1; border-radius:4px; background:#f8fafc;"><input type="hidden" name="lab_component[]" value="<?php echo htmlspecialchars($req['component']); ?>"></td>
                                    <td style="padding:4px; text-align:center;">1</td>
                                    <td style="padding:4px; color:#64748b;">From selected unit</td>
                                    <td style="padding:4px; color:#64748b;">From selected unit</td>
                                    <td style="padding:4px;"><input type="text" name="lab_remarks[]" class="approval-remark" style="width:100%; padding:6px; border:1px solid #cbd5e1; border-radius:4px; box-sizing:border-box;"></td>
                                </tr>
                            <?php endfor; ?>
                        </tbody>
                    </table>
                    <p style="margin:0 0 16px; font-size:11px; color:#dc2626;">Select one unique serial number for each unit approved. Only matching available units can be allocated.</p>
                    <button type="submit" <?php echo $max_approvable_units === 0 ? 'disabled' : ''; ?> style="background:#16a34a; color:#fff; border:none; padding:10px 20px; border-radius:6px; font-weight:700; cursor:pointer;">Approve Selected Units</button>
                </form>
            </div>

            <!-- REJECT FORM -->
            <div style="background:#fff; border:1px solid #e2e8f0; border-radius:8px; padding:20px; height:fit-content;">
                <?php if ($req['status'] === 'Pending'): ?>
                    <h3 style="margin:0 0 14px 0; font-size:15px; font-weight:800; color:#0f172a;">Reject Requisition</h3>
                    <form method="POST" onsubmit="return confirm('Reject this request?');">
                        <input type="hidden" name="action" value="reject">
                        <input type="hidden" name="id" value="<?php echo $req['id']; ?>">
                        <label style="display:block; font-size:11px; font-weight:700; color:#64748b; margin-bottom:4px;">Reason</label>
                        <textarea name="reason" rows="4" style="width:100%; padding:8px; border:1px solid #cbd5e1; border-radius:6px; box-sizing:border-box; margin-bottom:12px;"></textarea>
                        <button type="submit" style="background:#dc2626; color:#fff; border:none; padding:9px 18px; border-radius:6px; font-weight:700; cursor:pointer;">Reject Requisition</button>
                    </form>
                <?php else: ?>
                    <p style="margin:0; color:#64748b; font-size:13px;">The remaining <?php echo $remaining_units; ?> unit(s) stay pending and can be approved when supply becomes available.</p>
                <?php endif; ?>
            </div>
        </div>

    <?php elseif ($req['status'] === 'Approved'): ?>

        <div style="background:#fff; border:1px solid #e2e8f0; border-radius:8px; padding:20px; margin-bottom:20px;">
            <h3 style="margin:0 0 14px 0; font-size:15px; font-weight:800; color:#0f172a;">Receptionist & Laboratory Record</h3>
            <div style="display:grid; grid-template-columns: repeat(auto-fit, minmax(160px, 1fr)); gap:12px; font-size:13px; margin-bottom:18px;">
                <div><span style="color:#64748b; font-size:11px; text-transform:uppercase; font-weight:700;">Time / Date Prepared</span><br><?php echo htmlspecialchars($req['time_prepared'] ?? '—'); ?> — <?php echo htmlspecialchars(bloodsync_format_date($req['date_prepared'] ?? null)); ?></div>
                <div><span style="color:#64748b; font-size:11px; text-transform:uppercase; font-weight:700;">O.R. # / P.S.I. #</span><br><?php echo htmlspecialchars($req['or_number'] ?? '—'); ?> / <?php echo htmlspecialchars($req['psi_number'] ?? '—'); ?></div>
                <div><span style="color:#64748b; font-size:11px; text-transform:uppercase; font-weight:700;">Med Tech on Duty</span><br><?php echo htmlspecialchars($req['med_tech_on_duty'] ?? '—'); ?></div>
            </div>
            <table style="width:100%; border-collapse:collapse; font-size:12px;">
                <thead><tr style="background:#f8fafc; text-align:left;"><th style="padding:8px;">Serial #</th><th style="padding:8px;">Type</th><th style="padding:8px;">Component</th><th style="padding:8px;">Qty</th><th style="padding:8px;">Collected</th><th style="padding:8px;">Expires</th><th style="padding:8px;">Remarks</th></tr></thead>
                <tbody>
                <?php if (empty($lab_units)): ?>
                    <tr><td colspan="7" style="padding:12px; text-align:center; color:#64748b;">No units recorded.</td></tr>
                <?php else: foreach ($lab_units as $lu): ?>
                    <tr style="border-bottom:1px solid #f1f5f9;">
                        <td style="padding:8px;"><?php echo htmlspecialchars($lu['serial_number'] ?? '—'); ?></td>
                        <td style="padding:8px;"><?php echo htmlspecialchars($lu['blood_type']); ?></td>
                        <td style="padding:8px;"><?php echo htmlspecialchars($lu['component']); ?></td>
                        <td style="padding:8px;"><?php echo (int)$lu['quantity']; ?></td>
                        <td style="padding:8px;"><?php echo htmlspecialchars(bloodsync_format_date($lu['collection_date'] ?? null)); ?></td>
                        <td style="padding:8px;"><?php echo htmlspecialchars(bloodsync_format_date($lu['expiration_date'] ?? null)); ?></td>
                        <td style="padding:8px;"><?php echo htmlspecialchars($lu['remarks'] ?? '—'); ?></td>
                    </tr>
                <?php endforeach; endif; ?>
                </tbody>
            </table>
        </div>

        <form method="POST">
            <input type="hidden" name="action" value="ship">
            <input type="hidden" name="id" value="<?php echo $req['id']; ?>">
            <button type="submit" style="background:#334155; color:#fff; border:none; padding:10px 20px; border-radius:6px; font-weight:700; cursor:pointer;">Mark as Shipped</button>
        </form>

    <?php elseif ($req['status'] === 'Shipped'): ?>
        <div style="background:#fffbeb; border-left:4px solid #f59e0b; color:#92400e; padding:14px 18px; border-radius:6px; font-size:14px; font-weight:600;">
            Shipped — waiting for <?php echo htmlspecialchars($req['hospital_name']); ?> to confirm delivery.
        </div>

    <?php elseif ($req['status'] === 'Delivered' || $req['status'] === 'Transfused' || $req['status'] === 'Fulfilled'): ?>
        <div style="background:#f0fdf4; border-left:4px solid #16a34a; color:#15803d; padding:14px 18px; border-radius:6px; font-size:14px; font-weight:600;">
            ✓ Delivered and confirmed received by <?php echo htmlspecialchars($req['hospital_name']); ?><?php echo $req['status'] === 'Transfused' ? ' — units have since been transfused to the patient.' : '.'; ?>
        </div>

    <?php elseif ($req['status'] === 'Rejected'): ?>
        <div style="background:#fef2f2; border-left:4px solid #dc2626; color:#b91c1c; padding:14px 18px; border-radius:6px; font-size:14px; font-weight:600;">
            Rejected. <?php echo !empty($req['notes']) ? 'Reason: ' . htmlspecialchars($req['notes']) : ''; ?>
        </div>
    <?php endif; ?>

</div>

</main> <!-- Close Main Container opened in header.php -->
</div> <!-- Close Body Wrapper Container opened in header.php -->

<script>
(function () {
    var quantityInput = document.getElementById('approvedUnitsInput');
    var serialRows = Array.from(document.querySelectorAll('#labUnitsBody tr'));
    if (!quantityInput) {
        return;
    }

    function updateApprovalRows() {
        var quantity = parseInt(quantityInput.value, 10) || 0;
        serialRows.forEach(function (row, index) {
            var enabled = index < quantity;
            row.hidden = !enabled;
            row.querySelector('.approval-serial').disabled = !enabled;
            row.querySelector('.approval-serial').required = enabled;
            row.querySelector('.approval-remark').disabled = !enabled;
        });
    }

    quantityInput.addEventListener('input', updateApprovalRows);
    updateApprovalRows();
})();
</script>

</body>
</html>
