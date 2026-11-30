<?php
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

if (!isset($_SESSION['username']) || ($_SESSION['role'] ?? '') !== 'chapter') {
    echo "<script>alert('Unauthorized access. Please log in as a Red Cross Chapter.'); window.location='../index.php';</script>";
    exit();
}

require_once "../config/db.php";
require_once "../includes/date_helpers.php";
require_once "../includes/critical_stock_helpers.php";

bloodsync_ensure_critical_stock_schema($pdo);
$page_title = "Critical Stock Alerts";
$username = $_SESSION['username'];
$chapter_stmt = $pdo->prepare("SELECT id, chapter_name FROM chapters WHERE LOWER(username) = LOWER(?) LIMIT 1");
$chapter_stmt->execute([$username]);
$chapter = $chapter_stmt->fetch(PDO::FETCH_ASSOC);
$chapter_id = (int)($chapter['id'] ?? 0);
$chapter_name = $chapter['chapter_name'] ?? $username;
$error_msg = '';
$success_msg = isset($_GET['acknowledged'])
    ? 'Alert acknowledged.'
    : (isset($_GET['resolved']) ? 'Alert resolved because the buffer requirement is now met.' : '');
$filter_error = '';
$blood_types = ['A+','A-','B+','B-','AB+','AB-','O+','O-'];
$statuses = ['Active', 'Acknowledged', 'Resolved'];
$alerts = [];
$selected_alert = null;
$hospital_options = [];

if ($chapter_id <= 0) {
    $error_msg = 'Your chapter account is not linked to a valid chapter record.';
}

if (empty($_SESSION['critical_stock_alerts_csrf_token'])) {
    $_SESSION['critical_stock_alerts_csrf_token'] = bin2hex(random_bytes(32));
}
$csrf_token = $_SESSION['critical_stock_alerts_csrf_token'];

if ($chapter_id > 0) {
    try {
        $hospital_stmt = $pdo->prepare("SELECT id FROM hospitals WHERE chapter_id = ? ORDER BY hospital_name");
        $hospital_stmt->execute([$chapter_id]);
        $hospital_ids = array_map('intval', $hospital_stmt->fetchAll(PDO::FETCH_COLUMN));
        $hospital_option_stmt = $pdo->prepare("SELECT id, hospital_name FROM hospitals WHERE chapter_id = ? ORDER BY hospital_name");
        $hospital_option_stmt->execute([$chapter_id]);
        $hospital_options = $hospital_option_stmt->fetchAll(PDO::FETCH_ASSOC);

        foreach ($hospital_ids as $hospital_id) {
            bloodsync_reconcile_hospital_critical_stock($pdo, $hospital_id);
        }
    } catch (Throwable $e) {
        error_log('Critical stock alert reconciliation failed: ' . $e->getMessage());
        $error_msg = 'Critical stock alerts could not be refreshed. Please try again later.';
    }
}

if ($chapter_id > 0 && $_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'acknowledge_alert') {
    $submitted_token = isset($_POST['csrf_token']) && is_string($_POST['csrf_token']) ? $_POST['csrf_token'] : '';
    if (!hash_equals($csrf_token, $submitted_token)) {
        $error_msg = 'Your session expired. Refresh the page and try again.';
    } else {
        $alert_id = filter_var($_POST['alert_id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        if ($alert_id === false || $alert_id === null) {
            $error_msg = 'A valid alert is required.';
        } else {
            try {
                $pdo->beginTransaction();
                $alert_stmt = $pdo->prepare("SELECT alert_status FROM critical_stock_alerts WHERE alert_id = ? AND red_cross_chapter_id = ? FOR UPDATE");
                $alert_stmt->execute([$alert_id, $chapter_id]);
                $alert_status = $alert_stmt->fetchColumn();
                if ($alert_status !== 'Active') {
                    throw new RuntimeException('Only active alerts can be acknowledged.');
                }

                $ack_stmt = $pdo->prepare("UPDATE critical_stock_alerts SET alert_status = 'Acknowledged', acknowledged_at = NOW() WHERE alert_id = ? AND red_cross_chapter_id = ? AND alert_status = 'Active'");
                $ack_stmt->execute([$alert_id, $chapter_id]);
                if ($ack_stmt->rowCount() !== 1) {
                    throw new RuntimeException('The alert changed before it could be acknowledged. Refresh and try again.');
                }
                $pdo->commit();
                header('Location: critical_stock_alerts.php?acknowledged=1');
                exit();
            } catch (Throwable $e) {
                if ($pdo->inTransaction()) {
                    $pdo->rollBack();
                }
                if ($e instanceof PDOException) {
                    error_log('Critical stock alert acknowledgement failed: ' . $e->getMessage());
                }
                $error_msg = $e instanceof PDOException ? 'Unable to acknowledge the alert. Please try again.' : $e->getMessage();
            }
        }
    }
}

if ($chapter_id > 0 && $_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'resolve_alert') {
    $submitted_token = isset($_POST['csrf_token']) && is_string($_POST['csrf_token']) ? $_POST['csrf_token'] : '';
    if (!hash_equals($csrf_token, $submitted_token)) {
        $error_msg = 'Your session expired. Refresh the page and try again.';
    } else {
        $alert_id = filter_var($_POST['alert_id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        if ($alert_id === false || $alert_id === null) {
            $error_msg = 'A valid alert is required.';
        } else {
            try {
                $alert_owner_stmt = $pdo->prepare("
                    SELECT hospital_id, alert_status
                    FROM critical_stock_alerts
                    WHERE alert_id = ? AND red_cross_chapter_id = ?
                    LIMIT 1
                ");
                $alert_owner_stmt->execute([$alert_id, $chapter_id]);
                $alert_owner = $alert_owner_stmt->fetch(PDO::FETCH_ASSOC);

                if (!$alert_owner) {
                    throw new RuntimeException('The critical stock alert could not be found.');
                }
                if ($alert_owner['alert_status'] !== 'Acknowledged') {
                    throw new RuntimeException('Only acknowledged alerts can be resolved.');
                }

                bloodsync_reconcile_hospital_critical_stock($pdo, (int)$alert_owner['hospital_id']);
                $resolved_stmt = $pdo->prepare("
                    SELECT alert_status
                    FROM critical_stock_alerts
                    WHERE alert_id = ? AND red_cross_chapter_id = ?
                    LIMIT 1
                ");
                $resolved_stmt->execute([$alert_id, $chapter_id]);
                $resolved_status = $resolved_stmt->fetchColumn();

                if ($resolved_status !== 'Resolved') {
                    throw new RuntimeException('The alert cannot be resolved until the hospital stock meets the configured buffer requirement.');
                }

                header('Location: critical_stock_alerts.php?resolved=1');
                exit();
            } catch (Throwable $e) {
                if ($e instanceof PDOException) {
                    error_log('Critical stock alert resolution failed: ' . $e->getMessage());
                    $error_msg = 'Unable to resolve the alert. Please try again.';
                } else {
                    $error_msg = $e->getMessage();
                }
            }
        }
    }
}

$hospital_filter = filter_input(INPUT_GET, 'hospital_id', FILTER_VALIDATE_INT);
$hospital_filter = $hospital_filter && $hospital_filter > 0 ? $hospital_filter : 0;
$blood_type_filter = isset($_GET['blood_type']) && is_string($_GET['blood_type']) ? $_GET['blood_type'] : 'All';
if ($blood_type_filter !== 'All' && !in_array($blood_type_filter, $blood_types, true)) {
    $blood_type_filter = 'All';
}
$status_filter = isset($_GET['status']) && is_string($_GET['status']) ? $_GET['status'] : 'All';
if ($status_filter !== 'All' && !in_array($status_filter, $statuses, true)) {
    $status_filter = 'All';
}
$from_date = isset($_GET['from_date']) && is_string($_GET['from_date']) ? trim($_GET['from_date']) : '';
$to_date = isset($_GET['to_date']) && is_string($_GET['to_date']) ? trim($_GET['to_date']) : '';
foreach (['from_date', 'to_date'] as $date_key) {
    $date_filter = $date_key === 'from_date' ? $from_date : $to_date;
    if ($date_filter !== '') {
        $date_value = DateTimeImmutable::createFromFormat('!Y-m-d', $date_filter);
        if (!$date_value || $date_value->format('Y-m-d') !== $date_filter) {
            $filter_error = 'Enter valid dates for the alert date range.';
            $date_filter = '';
        }
    }
    if ($date_key === 'from_date') {
        $from_date = $date_filter;
    } else {
        $to_date = $date_filter;
    }
}

if ($hospital_filter > 0 && !in_array($hospital_filter, array_column($hospital_options, 'id'))) {
    $hospital_filter = 0;
}

if ($chapter_id > 0) {
    try {
        $sql = "
            SELECT a.*, h.hospital_name
            FROM critical_stock_alerts a
            JOIN hospitals h ON h.id = a.hospital_id
            WHERE a.red_cross_chapter_id = ?
        ";
        $params = [$chapter_id];
        if ($hospital_filter > 0) {
            $sql .= " AND a.hospital_id = ?";
            $params[] = $hospital_filter;
        }
        if ($blood_type_filter !== 'All') {
            $sql .= " AND a.blood_type = ?";
            $params[] = $blood_type_filter;
        }
        if ($status_filter !== 'All') {
            $sql .= " AND a.alert_status = ?";
            $params[] = $status_filter;
        }
        if ($from_date !== '') {
            $sql .= " AND a.triggered_at >= ?";
            $params[] = $from_date . ' 00:00:00';
        }
        if ($to_date !== '') {
            $sql .= " AND a.triggered_at < DATE_ADD(?, INTERVAL 1 DAY)";
            $params[] = $to_date;
        }
        $sql .= " ORDER BY a.triggered_at DESC, a.alert_id DESC";
        $alerts_stmt = $pdo->prepare($sql);
        $alerts_stmt->execute($params);
        $alerts = $alerts_stmt->fetchAll(PDO::FETCH_ASSOC);

        $requested_alert_id = filter_input(INPUT_GET, 'alert_id', FILTER_VALIDATE_INT);
        if ($requested_alert_id && $requested_alert_id > 0) {
            $detail_stmt = $pdo->prepare("
                SELECT a.*, h.hospital_name, h.location, c.chapter_name
                FROM critical_stock_alerts a
                JOIN hospitals h ON h.id = a.hospital_id
                JOIN chapters c ON c.id = a.red_cross_chapter_id
                WHERE a.alert_id = ? AND a.red_cross_chapter_id = ?
                LIMIT 1
            ");
            $detail_stmt->execute([$requested_alert_id, $chapter_id]);
            $selected_alert = $detail_stmt->fetch(PDO::FETCH_ASSOC) ?: null;
        }
    } catch (PDOException $e) {
        error_log('Critical stock alert query failed: ' . $e->getMessage());
        $error_msg = 'Critical stock alert records are unavailable.';
    }
}

include_once "../includes/header.php";
?>

<div style="padding:24px; flex:1;">
    <div style="display:flex; justify-content:space-between; align-items:center; gap:16px; flex-wrap:wrap; margin-bottom:20px;">
        <div>
            <h2 style="margin:0; color:#0f172a; font-size:20px;">Critical Stock Alerts</h2>
            <p style="margin:5px 0 0; color:#64748b; font-size:13px;">Hospitals registered to <?php echo htmlspecialchars($chapter_name); ?></p>
        </div>
        <a href="guimaras.php" style="background:#475569; color:#fff; text-decoration:none; padding:9px 16px; border-radius:6px; font-size:12px; font-weight:700;">Back to Chapter Dashboard</a>
    </div>

    <?php if ($success_msg): ?>
        <div role="status" style="background:#f0fdf4; border-left:4px solid #16a34a; color:#15803d; padding:12px 16px; border-radius:6px; margin-bottom:16px; font-size:13px; font-weight:600;">✓ <?php echo htmlspecialchars($success_msg); ?></div>
    <?php endif; ?>
    <?php if ($error_msg): ?>
        <div role="alert" style="background:#fef2f2; border-left:4px solid #dc2626; color:#b91c1c; padding:12px 16px; border-radius:6px; margin-bottom:16px; font-size:13px; font-weight:600;"><?php echo htmlspecialchars($error_msg); ?></div>
    <?php endif; ?>
    <?php if ($filter_error): ?>
        <div role="alert" style="background:#fff7ed; border-left:4px solid #f59e0b; color:#9a5b00; padding:12px 16px; border-radius:6px; margin-bottom:16px; font-size:13px; font-weight:600;"><?php echo htmlspecialchars($filter_error); ?></div>
    <?php endif; ?>

    <section aria-label="Critical stock status definitions" style="display:grid; grid-template-columns:repeat(auto-fit,minmax(220px,1fr)); gap:10px; margin-bottom:16px;">
        <div style="background:#fff1f2; border:1px solid #fecaca; border-radius:8px; padding:12px;">
            <strong style="display:block; color:#991b1b; font-size:12px;">Active</strong>
            <span style="display:block; color:#64748b; font-size:11px; margin-top:4px;">Stock is below its buffer requirement. Acknowledge to confirm the chapter is handling it.</span>
        </div>
        <div style="background:#eff6ff; border:1px solid #bfdbfe; border-radius:8px; padding:12px;">
            <strong style="display:block; color:#1d4ed8; font-size:12px;">Acknowledged</strong>
            <span style="display:block; color:#64748b; font-size:11px; margin-top:4px;">The chapter reviewed it. Resolve it after replenishment brings stock up to the required level.</span>
        </div>
        <div style="background:#f0fdf4; border:1px solid #bbf7d0; border-radius:8px; padding:12px;">
            <strong style="display:block; color:#166534; font-size:12px;">Resolved</strong>
            <span style="display:block; color:#64748b; font-size:11px; margin-top:4px;">Stock meets or exceeds the buffer requirement. This status is applied automatically.</span>
        </div>
    </section>

    <?php if ($selected_alert): ?>
        <section style="background:#fff; border:1px solid #fecaca; border-left:5px solid #dc2626; border-radius:8px; padding:18px; margin-bottom:20px;">
            <div style="display:flex; justify-content:space-between; align-items:center; gap:12px; flex-wrap:wrap; margin-bottom:12px;">
                <h3 style="margin:0; color:#991b1b; font-size:15px;">Alert Details — #<?php echo (int)$selected_alert['alert_id']; ?></h3>
                <a href="critical_stock_alerts.php" style="color:#475569; font-size:12px; font-weight:700;">Close details</a>
            </div>
            <div style="display:grid; grid-template-columns:repeat(auto-fit,minmax(190px,1fr)); gap:12px; font-size:13px;">
                <?php foreach ([
                    'Hospital' => $selected_alert['hospital_name'],
                    'Location' => $selected_alert['location'],
                    'Registered Chapter' => $selected_alert['chapter_name'],
                    'Blood Type' => $selected_alert['blood_type'],
                    'Component' => $selected_alert['component'],
                    'Current Available Stock' => (int)$selected_alert['current_stock'] . ' unit(s)',
                    'Required Buffer Stock' => (int)$selected_alert['buffer_quantity'] . ' unit(s)',
                    'Stock Deficit' => (int)$selected_alert['stock_deficit'] . ' unit(s)',
                    'Severity' => 'Critical',
                    'Status' => $selected_alert['alert_status'],
                    'Date Triggered' => bloodsync_format_date($selected_alert['triggered_at'], true),
                    'Date Acknowledged' => bloodsync_format_date($selected_alert['acknowledged_at'], true),
                    'Date Resolved' => bloodsync_format_date($selected_alert['resolved_at'], true)
                ] as $label => $value): ?>
                    <div style="border-bottom:1px solid #f1f5f9; padding-bottom:8px;">
                        <span style="display:block; color:#64748b; font-size:10px; font-weight:700; text-transform:uppercase; margin-bottom:3px;"><?php echo htmlspecialchars($label); ?></span>
                        <strong style="color:#0f172a;"><?php echo htmlspecialchars((string)($value ?? '—')); ?></strong>
                    </div>
                <?php endforeach; ?>
            </div>
            <?php if ($selected_alert['alert_status'] === 'Active'): ?>
                <form method="POST" style="margin-top:14px;">
                    <input type="hidden" name="action" value="acknowledge_alert">
                    <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($csrf_token, ENT_QUOTES); ?>">
                    <input type="hidden" name="alert_id" value="<?php echo (int)$selected_alert['alert_id']; ?>">
                    <button type="submit" style="background:#8b0000; color:#fff; border:0; padding:9px 14px; border-radius:6px; font-size:12px; font-weight:700; cursor:pointer;">Acknowledge Alert</button>
                </form>
            <?php elseif ($selected_alert['alert_status'] === 'Acknowledged'): ?>
                <form method="POST" style="margin-top:14px;">
                    <input type="hidden" name="action" value="resolve_alert">
                    <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($csrf_token, ENT_QUOTES); ?>">
                    <input type="hidden" name="alert_id" value="<?php echo (int)$selected_alert['alert_id']; ?>">
                    <button type="submit" style="background:#166534; color:#fff; border:0; padding:9px 14px; border-radius:6px; font-size:12px; font-weight:700; cursor:pointer;">Mark Resolved</button>
                </form>
            <?php endif; ?>
        </section>
    <?php endif; ?>

    <form method="GET" style="display:flex; align-items:end; flex-wrap:wrap; gap:10px; background:#fff; border:1px solid #e2e8f0; border-radius:8px; padding:14px; margin-bottom:16px;">
        <label style="min-width:170px; flex:1; font-size:10px; font-weight:700; color:#475569; text-transform:uppercase;">Hospital
            <select name="hospital_id" style="display:block; width:100%; margin-top:5px; padding:8px; border:1px solid #cbd5e1; border-radius:6px;">
                <option value="0">All Hospitals</option>
                <?php foreach ($hospital_options as $hospital_option): ?>
                    <option value="<?php echo (int)$hospital_option['id']; ?>" <?php echo $hospital_filter === (int)$hospital_option['id'] ? 'selected' : ''; ?>><?php echo htmlspecialchars($hospital_option['hospital_name']); ?></option>
                <?php endforeach; ?>
            </select>
        </label>
        <label style="min-width:110px; font-size:10px; font-weight:700; color:#475569; text-transform:uppercase;">Blood Type
            <select name="blood_type" style="display:block; width:100%; margin-top:5px; padding:8px; border:1px solid #cbd5e1; border-radius:6px;">
                <option value="All">All Types</option>
                <?php foreach ($blood_types as $type): ?><option value="<?php echo htmlspecialchars($type); ?>" <?php echo $blood_type_filter === $type ? 'selected' : ''; ?>><?php echo htmlspecialchars($type); ?></option><?php endforeach; ?>
            </select>
        </label>
        <label style="min-width:130px; font-size:10px; font-weight:700; color:#475569; text-transform:uppercase;">Status
            <select name="status" style="display:block; width:100%; margin-top:5px; padding:8px; border:1px solid #cbd5e1; border-radius:6px;">
                <option value="All">All Statuses</option>
                <?php foreach ($statuses as $status): ?><option value="<?php echo htmlspecialchars($status); ?>" <?php echo $status_filter === $status ? 'selected' : ''; ?>><?php echo htmlspecialchars($status); ?></option><?php endforeach; ?>
            </select>
        </label>
        <label style="font-size:10px; font-weight:700; color:#475569; text-transform:uppercase;">From
            <input type="date" name="from_date" value="<?php echo htmlspecialchars($from_date, ENT_QUOTES); ?>" style="display:block; margin-top:5px; padding:7px; border:1px solid #cbd5e1; border-radius:6px;">
        </label>
        <label style="font-size:10px; font-weight:700; color:#475569; text-transform:uppercase;">To
            <input type="date" name="to_date" value="<?php echo htmlspecialchars($to_date, ENT_QUOTES); ?>" style="display:block; margin-top:5px; padding:7px; border:1px solid #cbd5e1; border-radius:6px;">
        </label>
        <button type="submit" style="background:#334155; color:#fff; border:0; padding:9px 14px; border-radius:6px; font-size:12px; font-weight:700; cursor:pointer;">Filter</button>
        <a href="critical_stock_alerts.php" style="color:#64748b; text-decoration:none; font-size:12px; font-weight:700; padding:8px;">Clear</a>
    </form>

    <section style="background:#fff; border:1px solid #e2e8f0; border-radius:8px; overflow-x:auto;">
        <table style="width:100%; min-width:900px; border-collapse:collapse; text-align:left; font-size:12px;">
            <thead><tr style="background:#f8fafc; border-bottom:1px solid #e2e8f0; color:#475569; text-transform:uppercase; font-size:10px;">
                <th style="padding:12px;">Hospital</th>
                <th style="padding:12px;">Blood Type / Component</th>
                <th style="padding:12px;">Current Stock</th>
                <th style="padding:12px;">Buffer Stock</th>
                <th style="padding:12px;">Deficit</th>
                <th style="padding:12px;">Date Triggered</th>
                <th style="padding:12px;">Status</th>
                <th style="padding:12px;">Actions</th>
            </tr></thead>
            <tbody>
                <?php if (!$alerts): ?>
                    <tr><td colspan="8" style="padding:24px; text-align:center; color:#64748b;">No critical stock alerts match these filters.</td></tr>
                <?php else: foreach ($alerts as $alert):
                    $status_colors = $alert['alert_status'] === 'Resolved' ? ['#dcfce7', '#166534'] : ($alert['alert_status'] === 'Acknowledged' ? ['#dbeafe', '#1d4ed8'] : ['#fee2e2', '#991b1b']);
                ?>
                    <tr style="border-bottom:1px solid #f1f5f9;">
                        <td style="padding:11px 12px; font-weight:700;"><?php echo htmlspecialchars($alert['hospital_name']); ?></td>
                        <td style="padding:11px 12px;"><strong style="color:#8b0000;"><?php echo htmlspecialchars($alert['blood_type']); ?></strong><br><?php echo htmlspecialchars($alert['component']); ?></td>
                        <td style="padding:11px 12px;"><?php echo (int)$alert['current_stock']; ?> unit(s)</td>
                        <td style="padding:11px 12px;"><?php echo (int)$alert['buffer_quantity']; ?> unit(s)</td>
                        <td style="padding:11px 12px; color:<?php echo (int)$alert['stock_deficit'] > 0 ? '#b91c1c' : '#166534'; ?>; font-weight:700;"><?php echo (int)$alert['stock_deficit']; ?> unit(s)</td>
                        <td style="padding:11px 12px;"><?php echo htmlspecialchars(bloodsync_format_date($alert['triggered_at'], true)); ?></td>
                        <td style="padding:11px 12px;"><span style="padding:3px 8px; border-radius:10px; background:<?php echo $status_colors[0]; ?>; color:<?php echo $status_colors[1]; ?>; font-size:10px; font-weight:700;"><?php echo htmlspecialchars($alert['alert_status']); ?></span></td>
                        <td style="padding:11px 12px; white-space:nowrap;">
                            <a href="critical_stock_alerts.php?alert_id=<?php echo (int)$alert['alert_id']; ?>" style="display:inline-block; background:#334155; color:#fff; text-decoration:none; padding:6px 9px; border-radius:5px; font-size:10px; font-weight:700;">View Details</a>
                            <?php if ($alert['alert_status'] === 'Active'): ?>
                                <form method="POST" style="display:inline;">
                                    <input type="hidden" name="action" value="acknowledge_alert">
                                    <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($csrf_token, ENT_QUOTES); ?>">
                                    <input type="hidden" name="alert_id" value="<?php echo (int)$alert['alert_id']; ?>">
                                    <button type="submit" style="background:#8b0000; color:#fff; border:0; padding:6px 9px; border-radius:5px; font-size:10px; font-weight:700; cursor:pointer;">Acknowledge</button>
                                </form>
                            <?php elseif ($alert['alert_status'] === 'Acknowledged'): ?>
                                <form method="POST" style="display:inline;">
                                    <input type="hidden" name="action" value="resolve_alert">
                                    <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($csrf_token, ENT_QUOTES); ?>">
                                    <input type="hidden" name="alert_id" value="<?php echo (int)$alert['alert_id']; ?>">
                                    <button type="submit" style="background:#166534; color:#fff; border:0; padding:6px 9px; border-radius:5px; font-size:10px; font-weight:700; cursor:pointer;">Resolve</button>
                                </form>
                            <?php endif; ?>
                        </td>
                    </tr>
                <?php endforeach; endif; ?>
            </tbody>
        </table>
    </section>
</div>

</main>
</div>
</body>
</html>
