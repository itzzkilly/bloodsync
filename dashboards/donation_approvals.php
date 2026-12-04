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
require_once "../includes/blood_unit_helpers.php";
require_once "../includes/donor_helpers.php";
require_once "../includes/donation_approval_helpers.php";
require_once "../includes/date_helpers.php";
bloodsync_ensure_donation_approval_schema($pdo);
bloodsync_ensure_serial_number_schema($pdo);
bloodsync_ensure_component_shelf_life_schema($pdo);

$username = $_SESSION['username'];
$chapter_stmt = $pdo->prepare("SELECT id, chapter_name, address FROM chapters WHERE LOWER(username) = LOWER(?) LIMIT 1");
$chapter_stmt->execute([$username]);
$chapter = $chapter_stmt->fetch(PDO::FETCH_ASSOC);
if (!$chapter) {
    echo "<script>alert('Unable to identify this Red Cross Chapter.'); window.location='../index.php';</script>";
    exit();
}

$chapter_id = (int)$chapter['id'];
$_SESSION['chapter_id'] = $chapter_id;
$page_title = "Donation Records";
$error_msg = '';
$open_log_donation_modal = false;
$success_msg = $_SESSION['donation_approval_flash'] ?? '';
unset($_SESSION['donation_approval_flash']);

if (empty($_SESSION['donation_approval_csrf'])) {
    $_SESSION['donation_approval_csrf'] = bin2hex(random_bytes(32));
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action_log_donation'])) {
    $open_log_donation_modal = true;
    $submitted_token = $_POST['csrf_token'] ?? '';
    if (!is_string($submitted_token) || !hash_equals($_SESSION['donation_approval_csrf'], $submitted_token)) {
        $error_msg = 'Your session validation failed. Reload the page and try again.';
    } else {
        $donor_id = filter_var($_POST['donor_id'] ?? null, FILTER_VALIDATE_INT);
        $blood_type = $_POST['blood_type'] ?? '';
        $component = $_POST['component'] ?? 'Whole Blood';
        $collection_date_input = $_POST['collection_date'] ?? bloodsync_manila_today();
        $collection_date = is_string($collection_date_input) ? trim($collection_date_input) : '';
        $units_donated = filter_var($_POST['units_donated'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 10]]);

        try {
            if ($donor_id === false || $donor_id === null || $donor_id <= 0) {
                throw new InvalidArgumentException('Select a valid donor.');
            }
            if ($units_donated === false) {
                throw new InvalidArgumentException('Enter a number of units from 1 to 10.');
            }
            if (!in_array($blood_type, ['A+','A-','B+','B-','AB+','AB-','O+','O-'], true)) {
                throw new InvalidArgumentException('Select a valid blood type.');
            }
            if (!in_array($component, bloodsync_request_components(), true)) {
                throw new InvalidArgumentException('Select a valid blood component.');
            }
            if (!bloodsync_valid_donation_date($collection_date)) {
                throw new InvalidArgumentException('Enter a valid collection date that is not in the future.');
            }
            $expiration_date = bloodsync_chapter_expiration_date($pdo, $username, $collection_date, $component);
            if (!$expiration_date) {
                throw new InvalidArgumentException('Unable to calculate an expiration date for this component.');
            }
            if ($chapter_id <= 0) {
                throw new RuntimeException('Your chapter account is not linked to a valid chapter record.');
            }

            $pdo->beginTransaction();
            $donor_stmt = $pdo->prepare("SELECT id, status FROM donors WHERE id = ?");
            $donor_stmt->execute([$donor_id]);
            $donor = $donor_stmt->fetch(PDO::FETCH_ASSOC);
            if (!$donor) {
                throw new RuntimeException('Donor record not found.');
            }

            $eligibility = bloodsync_get_donor_eligibility($pdo, $donor_id, $donor['status'] ?? '');
            if ($eligibility !== 'Eligible') {
                $next_date = bloodsync_next_eligible_date($pdo, $donor_id);
                throw new RuntimeException($eligibility === 'Deferred'
                    ? 'Donor is currently deferred.'
                    : 'Donor is not eligible yet. Next eligible date: ' . ($next_date ?: 'not available'));
            }

            $serial_numbers = [];
            for ($unit_number = 0; $unit_number < $units_donated; $unit_number++) {
                do {
                    $serial_number = bloodsync_generate_serial_number($pdo, $username);
                } while (in_array($serial_number, $serial_numbers, true));
                $serial_numbers[] = $serial_number;
            }

            $donation_stmt = $pdo->prepare("
                INSERT INTO donation_records
                    (donor_id, chapter_id, donation_date, blood_type, units, blood_unit_serial_number,
                     approval_status, component, collection_date, expiration_date)
                VALUES (?, ?, ?, ?, ?, ?, 'Pending Approval', ?, ?, ?)
            ");
            $donation_stmt->execute([$donor_id, $chapter_id, $collection_date, $blood_type, $units_donated, $serial_numbers[0], $component, $collection_date, $expiration_date]);
            $donation_record_id = $pdo->lastInsertId();

            $serial_stmt = $pdo->prepare("INSERT INTO donation_record_units (donation_record_id, serial_number) VALUES (?, ?)");
            foreach ($serial_numbers as $serial_number) {
                $serial_stmt->execute([$donation_record_id, $serial_number]);
            }

            $pdo->commit();
            $_SESSION['donation_approval_flash'] = "Donation recorded and pending chapter approval: {$units_donated} unit(s). Serial number(s): " . implode(', ', $serial_numbers);
            header('Location: donation_approvals.php?status=all');
            exit();
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            if ($e instanceof PDOException) {
                error_log('Donation logging failed: ' . $e->getMessage());
            }
            $error_msg = 'Donation logging failed: ' . $e->getMessage();
        }
    }
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && !isset($_POST['action_log_donation'])) {
    $submitted_token = $_POST['csrf_token'] ?? '';
    $donation_id = filter_var($_POST['donation_id'] ?? null, FILTER_VALIDATE_INT);
    $action = $_POST['action'] ?? '';

    if (!is_string($submitted_token) || !hash_equals($_SESSION['donation_approval_csrf'], $submitted_token)) {
        $error_msg = 'Your session validation failed. Reload the page and try again.';
    } elseif ($donation_id === false || $donation_id === null || $donation_id <= 0) {
        $error_msg = 'A valid donation record is required.';
    } elseif (!in_array($action, ['approve', 'reject'], true)) {
        $error_msg = 'Choose a valid donation review action.';
    } else {
        try {
            $pdo->beginTransaction();
            if ($action === 'approve') {
                $result = bloodsync_approve_donation($pdo, $donation_id, $chapter_id, $username);
                $_SESSION['donation_approval_flash'] = 'Donation approved. ' . (int)$result['units'] . ' unit(s) added to chapter inventory.';
            } else {
                $result = bloodsync_reject_donation($pdo, $donation_id, $chapter_id, $username, $_POST['rejection_reason'] ?? '');
                $donor_stmt = $pdo->prepare("SELECT d.full_name FROM donation_records dr JOIN donors d ON d.id = dr.donor_id WHERE dr.id = ? AND dr.chapter_id = ?");
                $donor_stmt->execute([$donation_id, $chapter_id]);
                $donor_name = $donor_stmt->fetchColumn() ?: 'A donor';
                $notification_stmt = $pdo->prepare("
                    INSERT INTO notifications (recipient_type, recipient_username, title, message, type)
                    VALUES ('chapter', ?, 'Donated Blood Rejected', ?, 'alert')
                ");
                $notification_stmt->execute([
                    $username,
                    "{$donor_name}'s donation #DON-{$donation_id} was rejected. Reason: " . $result['reason']
                ]);
                $_SESSION['donation_approval_flash'] = 'Donation rejected and recorded in the audit history.';
            }
            $pdo->commit();
            header('Location: donation_approvals.php?id=' . (int)$donation_id . '&status=all');
            exit();
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            if ($e instanceof PDOException) {
                error_log('Donation approval action failed: ' . $e->getMessage());
                $error_msg = 'Unable to save the donation decision because of a database error.';
            } else {
                $error_msg = $e->getMessage();
            }
        }
    }
}

$donor_stmt = $pdo->query("
    SELECT d.id, d.full_name, d.status, d.prc_blood_donor_number, d.blood_type,
           COALESCE(NULLIF(TRIM(c.chapter_name), ''), NULLIF(TRIM(c.username), ''), 'Unknown Chapter') AS registered_chapter_name
    FROM donors d
    LEFT JOIN chapters c ON c.id = d.chapter_id
    ORDER BY d.id DESC
");
$donors = $donor_stmt->fetchAll(PDO::FETCH_ASSOC);

$status_filter = isset($_GET['status']) && is_string($_GET['status']) ? $_GET['status'] : 'all';
$valid_statuses = ['Pending Approval', 'Approved', 'Rejected'];
if (!in_array($status_filter, $valid_statuses, true) && $status_filter !== 'all') {
    $status_filter = 'all';
}
$search_name = isset($_GET['donor']) && is_string($_GET['donor']) ? trim($_GET['donor']) : '';
$donor_id_filter = null;
if (array_key_exists('donor_id', $_GET)) {
    $donor_id_filter = is_string($_GET['donor_id'])
        ? filter_var($_GET['donor_id'], FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]])
        : false;
    if ($donor_id_filter === false) {
        $donor_id_filter = 0;
    }
}
$blood_type_filter = isset($_GET['blood_type']) && is_string($_GET['blood_type']) ? $_GET['blood_type'] : '';
if (!in_array($blood_type_filter, ['A+','A-','B+','B-','AB+','AB-','O+','O-'], true)) {
    $blood_type_filter = '';
}
$donation_date_filter = isset($_GET['donation_date']) && is_string($_GET['donation_date']) ? $_GET['donation_date'] : '';
if ($donation_date_filter !== '' && !bloodsync_valid_donation_date($donation_date_filter)) {
    $donation_date_filter = '';
}

$filters = ['dr.chapter_id = ?'];
$filter_params = [$chapter_id];
if ($status_filter !== 'all') {
    $filters[] = 'dr.approval_status = ?';
    $filter_params[] = $status_filter;
}
if ($search_name !== '') {
    $filters[] = '(d.full_name LIKE ? OR d.prc_blood_donor_number LIKE ?)';
    $search_pattern = '%' . $search_name . '%';
    $filter_params[] = $search_pattern;
    $filter_params[] = $search_pattern;
}
if ($donor_id_filter !== null) {
    $filters[] = 'dr.donor_id = ?';
    $filter_params[] = $donor_id_filter;
}
if ($blood_type_filter !== '') {
    $filters[] = 'dr.blood_type = ?';
    $filter_params[] = $blood_type_filter;
}
if ($donation_date_filter !== '') {
    $filters[] = 'dr.donation_date = ?';
    $filter_params[] = $donation_date_filter;
}
$where_sql = implode(' AND ', $filters);

$donation_sql = "
    SELECT dr.id, dr.donor_id, dr.donation_date, dr.blood_type, dr.units, dr.blood_unit_serial_number,
           dr.approval_status, dr.component, dr.collection_date, dr.expiration_date, dr.created_at,
           d.full_name AS donor_name, d.prc_blood_donor_number,
           c.chapter_name AS donation_chapter_name, c.address AS donation_location,
           COALESCE(
               (SELECT GROUP_CONCAT(dru.serial_number ORDER BY dru.id SEPARATOR ', ')
                FROM donation_record_units dru WHERE dru.donation_record_id = dr.id),
               dr.blood_unit_serial_number
           ) AS serial_numbers
    FROM donation_records dr
    JOIN donors d ON d.id = dr.donor_id
    JOIN chapters c ON c.id = dr.chapter_id
    WHERE {$where_sql}
    ORDER BY dr.created_at DESC, dr.id DESC
";
$donation_stmt = $pdo->prepare($donation_sql);
$donation_stmt->execute($filter_params);
$donations = $donation_stmt->fetchAll(PDO::FETCH_ASSOC);

$selected_id = filter_var($_GET['id'] ?? null, FILTER_VALIDATE_INT);
$selected_donation = null;
$selected_serials = [];
$selected_history = [];
if ($selected_id !== false && $selected_id !== null && $selected_id > 0) {
    $detail_stmt = $pdo->prepare("
        SELECT dr.*, d.full_name AS donor_name,
               d.prc_blood_donor_number, d.birthdate, d.contact_number, d.email AS donor_email,
               d.blood_type AS donor_blood_type,
               registered_chapter.chapter_name AS donor_registered_chapter,
               recorded_chapter.chapter_name AS donation_chapter_name,
               recorded_chapter.address AS donation_location
        FROM donation_records dr
        JOIN donors d ON d.id = dr.donor_id
        LEFT JOIN chapters registered_chapter ON registered_chapter.id = d.chapter_id
        JOIN chapters recorded_chapter ON recorded_chapter.id = dr.chapter_id
        WHERE dr.id = ? AND dr.chapter_id = ?
        LIMIT 1
    ");
    $detail_stmt->execute([$selected_id, $chapter_id]);
    $selected_donation = $detail_stmt->fetch(PDO::FETCH_ASSOC);
    if ($selected_donation) {
        $serial_stmt = $pdo->prepare("SELECT serial_number, blood_unit_id FROM donation_record_units WHERE donation_record_id = ? ORDER BY id ASC");
        $serial_stmt->execute([(int)$selected_donation['id']]);
        $selected_serials = $serial_stmt->fetchAll(PDO::FETCH_ASSOC);
        $history_stmt = $pdo->prepare("
            SELECT previous_status, new_status, action, performed_by, performed_at, reason, serial_numbers
            FROM donation_approval_history
            WHERE donation_record_id = ?
            ORDER BY performed_at ASC, id ASC
        ");
        $history_stmt->execute([(int)$selected_donation['id']]);
        $selected_history = $history_stmt->fetchAll(PDO::FETCH_ASSOC);
    }
}

include_once "../includes/header.php";
?>

<div style="padding:24px; flex:1;">
    <div style="display:flex; justify-content:space-between; align-items:center; gap:12px; flex-wrap:wrap; margin-bottom:18px;">
        <div>
            <h2 style="margin:0; color:#0f172a; font-size:20px; font-weight:800;">Donation Records</h2>
            <p style="margin:6px 0 0; color:#64748b; font-size:13px;">View and track all donations, including pending, approved, and rejected records.</p>
        </div>
        <div style="display:flex; gap:8px; align-items:center;">
            <button type="button" onclick="document.getElementById('logDonationModal').style.display='flex'" style="background:#16a34a; color:#fff; border:0; padding:9px 14px; border-radius:6px; font-size:12px; font-weight:700; cursor:pointer;">+ Log Donation</button>
            <a href="manage_donors.php" style="background:#8b0000; color:#fff; text-decoration:none; padding:9px 14px; border-radius:6px; font-size:12px; font-weight:700;">Manage Donors</a>
        </div>
    </div>

    <?php if ($success_msg !== ''): ?>
        <div role="status" style="background:#f0fdf4; border-left:4px solid #16a34a; color:#166534; padding:12px 15px; border-radius:6px; margin-bottom:16px; font-size:13px; font-weight:600;"><?= htmlspecialchars($success_msg) ?></div>
    <?php endif; ?>
    <?php if ($error_msg !== ''): ?>
        <div role="alert" style="background:#fef2f2; border-left:4px solid #dc2626; color:#b91c1c; padding:12px 15px; border-radius:6px; margin-bottom:16px; font-size:13px; font-weight:600;"><?= htmlspecialchars($error_msg) ?></div>
    <?php endif; ?>

    <div id="logDonationModal" style="display:<?= $open_log_donation_modal ? 'flex' : 'none' ?>; position:fixed; inset:0; background:rgba(15,23,42,0.4); backdrop-filter:blur(2px); z-index:1000; align-items:center; justify-content:center;">
        <div style="background:#fff; border-radius:8px; width:calc(100% - 32px); max-width:480px; max-height:90vh; overflow-y:auto; padding:24px; box-shadow:0 20px 25px -5px rgba(0,0,0,0.1);">
            <div style="display:flex; justify-content:space-between; align-items:center; margin-bottom:18px; border-bottom:1px solid #f1f5f9; padding-bottom:12px;">
                <h3 style="margin:0; font-size:16px; font-weight:800; color:#0f172a;">Log Donation Intake</h3>
                <button type="button" onclick="document.getElementById('logDonationModal').style.display='none'" style="background:none; border:0; font-size:18px; color:#64748b; cursor:pointer;">&times;</button>
            </div>
            <form method="POST">
                <input type="hidden" name="action_log_donation" value="1">
                <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($_SESSION['donation_approval_csrf'], ENT_QUOTES, 'UTF-8') ?>">
                <div style="margin-bottom:14px;">
                    <label for="donationDonorSelect" style="display:block; font-size:11px; font-weight:700; color:#64748b; text-transform:uppercase; margin-bottom:4px;">Select Donor *</label>
                    <input type="search" id="donorSearchInput" placeholder="Search name, PRC number, or chapter" oninput="filterDonationDonors()" style="width:100%; box-sizing:border-box; padding:8px; margin-bottom:6px; border:1px solid #cbd5e1; border-radius:6px; font-size:12px;">
                    <div id="donorSearchResult" style="display:none; margin-bottom:6px; color:#64748b; font-size:11px;"></div>
                    <select name="donor_id" id="donationDonorSelect" required style="width:100%; padding:8px; border:1px solid #cbd5e1; border-radius:6px;">
                        <option value="">-- Choose Donor --</option>
                        <?php foreach ($donors as $d):
                            if (bloodsync_get_donor_eligibility($pdo, $d['id'], $d['status'] ?? '') !== 'Eligible') {
                                continue;
                            }
                            $donor_name = (string)$d['full_name'];
                            $donor_chapter = (string)($d['registered_chapter_name'] ?? 'Unknown Chapter');
                            $donor_prc = (string)($d['prc_blood_donor_number'] ?? '—');
                            $donor_blood_type = (string)$d['blood_type'];
                            $donor_label = htmlspecialchars($donor_name) . ' (' . htmlspecialchars($donor_chapter) . ' | PRC: ' . htmlspecialchars($donor_prc) . ' - ' . htmlspecialchars($donor_blood_type) . ')';
                        ?>
                            <option value="<?= (int)$d['id'] ?>" data-search="<?= htmlspecialchars(strtolower($donor_name . ' ' . $donor_prc . ' ' . $donor_chapter), ENT_QUOTES) ?>" data-name="<?= htmlspecialchars($donor_name, ENT_QUOTES) ?>"><?= $donor_label ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div style="margin-bottom:18px;">
                    <label style="display:block; font-size:11px; font-weight:700; color:#64748b; text-transform:uppercase; margin-bottom:4px;">Blood Type Collected *</label>
                    <select name="blood_type" required style="width:100%; padding:8px; border:1px solid #cbd5e1; border-radius:6px;">
                        <option>A+</option><option>A-</option><option>B+</option><option>B-</option>
                        <option>AB+</option><option>AB-</option><option>O+</option><option>O-</option>
                    </select>
                </div>
                <div style="margin-bottom:18px;">
                    <label style="display:block; font-size:11px; font-weight:700; color:#64748b; text-transform:uppercase; margin-bottom:4px;">Blood Component *</label>
                    <select name="component" required style="width:100%; padding:8px; border:1px solid #cbd5e1; border-radius:6px;">
                        <?php foreach (bloodsync_request_components() as $component_option): ?>
                            <option value="<?= htmlspecialchars($component_option, ENT_QUOTES, 'UTF-8') ?>"><?= htmlspecialchars($component_option) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div style="margin-bottom:18px;">
                    <label for="donationCollectionDate" style="display:block; font-size:11px; font-weight:700; color:#64748b; text-transform:uppercase; margin-bottom:4px;">Collection Date *</label>
                    <input type="date" id="donationCollectionDate" name="collection_date" lang="en-US" max="<?= bloodsync_manila_today() ?>" value="<?= bloodsync_manila_today() ?>" required style="width:100%; box-sizing:border-box; padding:8px; border:1px solid #cbd5e1; border-radius:6px;">
                </div>
                <div style="margin-bottom:18px;">
                    <label for="unitsDonated" style="display:block; font-size:11px; font-weight:700; color:#64748b; text-transform:uppercase; margin-bottom:4px;">Units Donated *</label>
                    <input type="number" id="unitsDonated" name="units_donated" min="1" max="10" value="1" required style="width:100%; box-sizing:border-box; padding:8px; border:1px solid #cbd5e1; border-radius:6px;">
                    <small style="display:block; margin-top:4px; color:#64748b;">Each unit receives its own unique serial number.</small>
                </div>
                <div style="display:flex; gap:8px; justify-content:flex-end;">
                    <button type="button" onclick="document.getElementById('logDonationModal').style.display='none'" style="background:#f1f5f9; color:#475569; border:0; padding:8px 14px; border-radius:6px; font-weight:600; cursor:pointer;">Cancel</button>
                    <button type="submit" style="background:#16a34a; color:#fff; border:0; padding:8px 16px; border-radius:6px; font-weight:700; cursor:pointer;">Record Donation</button>
                </div>
            </form>
        </div>
    </div>

    <?php if ($selected_id !== false && $selected_id !== null && $selected_id > 0): ?>
        <?php if (!$selected_donation): ?>
            <div role="alert" style="background:#fef2f2; border-left:4px solid #dc2626; color:#b91c1c; padding:14px; border-radius:6px; margin-bottom:16px;">Donation record not found in this chapter.</div>
        <?php else: ?>
            <?php
                $display_collection_date = $selected_donation['collection_date'] ?: $selected_donation['donation_date'];
                $display_expiration_date = $selected_donation['expiration_date']
                    ?: bloodsync_chapter_expiration_date($pdo, $username, $display_collection_date, $selected_donation['component'] ?: 'Whole Blood');
                $is_pending = $selected_donation['approval_status'] === 'Pending Approval';
                $serial_list = array_column($selected_serials, 'serial_number');
                if (!$serial_list && !empty($selected_donation['blood_unit_serial_number'])) {
                    $serial_list[] = $selected_donation['blood_unit_serial_number'];
                }
                $interview_sheet_path = str_replace('\\', '/', trim((string)($selected_donation['interview_sheet_path'] ?? '')));
                $interview_sheet_segments = explode('/', $interview_sheet_path);
                $has_safe_interview_sheet = strpos($interview_sheet_path, 'uploads/') === 0
                    && preg_match('/^[A-Za-z0-9._\/-]+$/', $interview_sheet_path)
                    && !in_array('..', $interview_sheet_segments, true);
            ?>
            <section style="background:#fff; border:1px solid #e2e8f0; border-radius:8px; padding:20px; margin-bottom:20px;">
                <div style="display:flex; justify-content:space-between; gap:12px; flex-wrap:wrap; align-items:center; margin-bottom:16px;">
                    <h3 style="margin:0; color:#0f172a; font-size:16px;">Donation #DON-<?= (int)$selected_donation['id'] ?> Details</h3>
                    <span style="padding:5px 10px; border-radius:12px; background:<?= $is_pending ? '#fef3c7' : ($selected_donation['approval_status'] === 'Approved' ? '#dcfce7' : '#fee2e2') ?>; color:<?= $is_pending ? '#92400e' : ($selected_donation['approval_status'] === 'Approved' ? '#166534' : '#991b1b') ?>; font-size:11px; font-weight:800;"><?= htmlspecialchars($selected_donation['approval_status']) ?></span>
                </div>

                <h4 style="margin:0 0 10px; color:#8b0000; font-size:12px; text-transform:uppercase;">Donor Information</h4>
                <div style="display:grid; grid-template-columns:repeat(auto-fit,minmax(180px,1fr)); gap:12px; margin-bottom:18px; font-size:13px;">
                    <div><strong>Donor ID</strong><br><?= (int)$selected_donation['donor_id'] ?></div>
                    <div><strong>Donor Name</strong><br><?= htmlspecialchars($selected_donation['donor_name']) ?></div>
                    <div><strong>PRC Donor Number</strong><br><?= htmlspecialchars($selected_donation['prc_blood_donor_number'] ?: '—') ?></div>
                    <div><strong>Donor Blood Type</strong><br><?= htmlspecialchars($selected_donation['donor_blood_type']) ?></div>
                    <div><strong>Birthdate</strong><br><?= htmlspecialchars(bloodsync_format_date($selected_donation['birthdate'] ?? null)) ?></div>
                    <div><strong>Contact</strong><br><?= htmlspecialchars($selected_donation['contact_number'] ?: $selected_donation['donor_email'] ?: '—') ?></div>
                    <div><strong>Registered Chapter</strong><br><?= htmlspecialchars($selected_donation['donor_registered_chapter'] ?: 'Unknown Chapter') ?></div>
                </div>

                <h4 style="margin:0 0 10px; color:#8b0000; font-size:12px; text-transform:uppercase;">Donation Record</h4>
                <div style="display:grid; grid-template-columns:repeat(auto-fit,minmax(180px,1fr)); gap:12px; margin-bottom:18px; font-size:13px;">
                    <div><strong>Blood Type</strong><br><?= htmlspecialchars($selected_donation['blood_type']) ?></div>
                    <div><strong>Component</strong><br><?= htmlspecialchars($selected_donation['component'] ?: 'Whole Blood') ?></div>
                    <div><strong>Blood Bag Serial Number(s)</strong><br><span style="font-family:monospace;"><?= htmlspecialchars(implode(', ', $serial_list) ?: '—') ?></span></div>
                    <div><strong>Collection Date</strong><br><?= htmlspecialchars(bloodsync_format_date($display_collection_date)) ?></div>
                    <div><strong>Expiration Date</strong><br><?= htmlspecialchars(bloodsync_format_date($display_expiration_date)) ?></div>
                    <div><strong>Donation Quantity</strong><br><?= (int)$selected_donation['units'] ?> unit(s)</div>
                    <div><strong>Donation Date</strong><br><?= htmlspecialchars(bloodsync_format_date($selected_donation['donation_date'])) ?></div>
                    <div><strong>Date Recorded</strong><br><?= htmlspecialchars(bloodsync_format_date($selected_donation['created_at'], true)) ?></div>
                    <div><strong>Donation Location</strong><br><?= htmlspecialchars($selected_donation['donation_chapter_name']) ?><?= !empty($selected_donation['donation_location']) ? ' — ' . htmlspecialchars($selected_donation['donation_location']) : '' ?></div>
                    <?php if (!$is_pending): ?>
                        <div><strong><?= $selected_donation['approval_status'] === 'Approved' ? 'Approved By' : 'Reviewed By' ?></strong><br><?= htmlspecialchars($selected_donation['approved_by'] ?: '—') ?></div>
                        <div><strong>Decision Date</strong><br><?= htmlspecialchars(bloodsync_format_date($selected_donation['approved_at'] ?? null, true)) ?></div>
                    <?php endif; ?>
                    <?php if ($selected_donation['approval_status'] === 'Rejected'): ?>
                        <div style="grid-column:1/-1;"><strong>Rejection Reason</strong><br><?= nl2br(htmlspecialchars($selected_donation['rejection_reason'] ?? '—')) ?></div>
                    <?php endif; ?>
                </div>

                <h4 style="margin:0 0 10px; color:#8b0000; font-size:12px; text-transform:uppercase;">Screening and Documentation</h4>
                <div style="margin-bottom:18px; color:#475569; font-size:13px;">
                    <?php if (!empty($selected_donation['interview_sheet_path'])): ?>
                        Interview sheet on file:
                        <?php if ($has_safe_interview_sheet): ?>
                            <a href="../<?= htmlspecialchars(implode('/', array_map('rawurlencode', $interview_sheet_segments))) ?>" target="_blank" rel="noopener noreferrer">View interview sheet</a>
                        <?php else: ?>
                            <span style="font-family:monospace;"><?= htmlspecialchars($selected_donation['interview_sheet_path']) ?></span>
                        <?php endif; ?>
                    <?php else: ?>
                        No interview sheet, screening results, or testing documentation is attached to this donation record.
                    <?php endif; ?>
                </div>

                <?php if ($is_pending): ?>
                    <div id="decision" style="display:grid; grid-template-columns:repeat(auto-fit,minmax(260px,1fr)); gap:14px; border-top:1px solid #e2e8f0; padding-top:16px;">
                        <form method="POST" onsubmit="return confirm('Approve this donation and add its units to chapter inventory?');">
                            <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($_SESSION['donation_approval_csrf']) ?>">
                            <input type="hidden" name="donation_id" value="<?= (int)$selected_donation['id'] ?>">
                            <input type="hidden" name="action" value="approve">
                            <button type="submit" style="width:100%; background:#16a34a; color:#fff; border:0; border-radius:6px; padding:11px 14px; font-weight:800; cursor:pointer;">Approve Donation</button>
                        </form>
                        <form method="POST" onsubmit="return confirm('Reject this donation? The reason will be retained in the audit history.');">
                            <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($_SESSION['donation_approval_csrf']) ?>">
                            <input type="hidden" name="donation_id" value="<?= (int)$selected_donation['id'] ?>">
                            <input type="hidden" name="action" value="reject">
                            <label for="rejectionReason" style="display:block; margin-bottom:5px; font-size:12px; font-weight:700; color:#475569;">Rejection reason *</label>
                            <textarea id="rejectionReason" name="rejection_reason" rows="3" maxlength="4000" required style="width:100%; box-sizing:border-box; padding:9px; border:1px solid #cbd5e1; border-radius:6px; margin-bottom:8px;"></textarea>
                            <button type="submit" style="width:100%; background:#dc2626; color:#fff; border:0; border-radius:6px; padding:11px 14px; font-weight:800; cursor:pointer;">Reject Donation</button>
                        </form>
                    </div>
                <?php endif; ?>

                <?php if ($selected_history): ?>
                    <h4 style="margin:20px 0 10px; color:#8b0000; font-size:12px; text-transform:uppercase;">Approval History</h4>
                    <div style="overflow-x:auto;">
                        <table style="width:100%; border-collapse:collapse; text-align:left; font-size:12px;">
                            <thead><tr style="background:#f8fafc;"><th style="padding:8px;">Action</th><th style="padding:8px;">Previous / New Status</th><th style="padding:8px;">Personnel</th><th style="padding:8px;">Date and Time</th><th style="padding:8px;">Serial Number(s) / Reason</th></tr></thead>
                            <tbody>
                                <?php foreach ($selected_history as $event): ?>
                                    <tr style="border-bottom:1px solid #f1f5f9;">
                                        <td style="padding:8px;"><?= htmlspecialchars($event['action']) ?></td>
                                        <td style="padding:8px;"><?= htmlspecialchars($event['previous_status']) ?> → <?= htmlspecialchars($event['new_status']) ?></td>
                                        <td style="padding:8px;"><?= htmlspecialchars($event['performed_by']) ?></td>
                                        <td style="padding:8px;"><?= htmlspecialchars(bloodsync_format_date($event['performed_at'], true)) ?></td>
                                        <td style="padding:8px;"><?= htmlspecialchars(trim(($event['serial_numbers'] ?? '') . (!empty($event['reason']) ? ' — ' . $event['reason'] : '')) ?: '—') ?></td>
                                    </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                <?php endif; ?>
            </section>
        <?php endif; ?>
    <?php endif; ?>

    <form method="GET" style="display:flex; flex-wrap:wrap; align-items:end; gap:10px; padding:14px; background:#fff; border:1px solid #e2e8f0; border-radius:8px; margin-bottom:14px;">
        <?php if ($donor_id_filter !== null): ?>
            <input type="hidden" name="donor_id" value="<?= (int)$donor_id_filter ?>">
        <?php endif; ?>
        <div style="flex:1; min-width:180px;">
            <label for="donorFilter" style="display:block; margin-bottom:4px; font-size:11px; font-weight:700; color:#475569;">Donor Name</label>
            <input id="donorFilter" type="search" name="donor" value="<?= htmlspecialchars($search_name) ?>" placeholder="Search donor or PRC number" style="width:100%; box-sizing:border-box; padding:8px; border:1px solid #cbd5e1; border-radius:5px;">
        </div>
        <div>
            <label for="bloodTypeFilter" style="display:block; margin-bottom:4px; font-size:11px; font-weight:700; color:#475569;">Blood Type</label>
            <select id="bloodTypeFilter" name="blood_type" style="padding:8px; border:1px solid #cbd5e1; border-radius:5px;">
                <option value="">All blood types</option>
                <?php foreach (['A+','A-','B+','B-','AB+','AB-','O+','O-'] as $blood_type): ?>
                    <option value="<?= htmlspecialchars($blood_type) ?>" <?= $blood_type_filter === $blood_type ? 'selected' : '' ?>><?= htmlspecialchars($blood_type) ?></option>
                <?php endforeach; ?>
            </select>
        </div>
        <div>
            <label for="donationDateFilter" style="display:block; margin-bottom:4px; font-size:11px; font-weight:700; color:#475569;">Donation Date</label>
            <input id="donationDateFilter" type="date" lang="en-US" name="donation_date" value="<?= htmlspecialchars($donation_date_filter) ?>" style="padding:7px; border:1px solid #cbd5e1; border-radius:5px;">
        </div>
        <div>
            <label for="statusFilter" style="display:block; margin-bottom:4px; font-size:11px; font-weight:700; color:#475569;">Status</label>
            <select id="statusFilter" name="status" style="padding:8px; border:1px solid #cbd5e1; border-radius:5px;">
                <option value="Pending Approval" <?= $status_filter === 'Pending Approval' ? 'selected' : '' ?>>Pending Approval</option>
                <option value="Approved" <?= $status_filter === 'Approved' ? 'selected' : '' ?>>Approved</option>
                <option value="Rejected" <?= $status_filter === 'Rejected' ? 'selected' : '' ?>>Rejected</option>
                <option value="all" <?= $status_filter === 'all' ? 'selected' : '' ?>>All statuses</option>
            </select>
        </div>
        <button type="submit" style="background:#8b0000; color:#fff; border:0; border-radius:5px; padding:9px 14px; font-weight:700; cursor:pointer;">Filter</button>
        <a href="donation_approvals.php" style="background:#f1f5f9; color:#334155; text-decoration:none; border:1px solid #cbd5e1; border-radius:5px; padding:8px 12px; font-size:12px; font-weight:700;">Reset</a>
    </form>

    <div id="donationRecords" style="background:#fff; border:1px solid #e2e8f0; border-radius:8px; overflow-x:auto;">
        <table style="width:100%; min-width:1250px; border-collapse:collapse; text-align:left; font-size:12px;">
            <thead><tr style="background:#f8fafc; border-bottom:1px solid #e2e8f0; color:#475569; text-transform:uppercase; font-size:10px;">
                <th style="padding:10px;">Donation ID</th><th style="padding:10px;">Donor ID / Name</th><th style="padding:10px;">Blood Type</th><th style="padding:10px;">Component</th><th style="padding:10px;">Blood Bag Serial Number(s)</th><th style="padding:10px;">Collection</th><th style="padding:10px;">Expiration</th><th style="padding:10px;">Units</th><th style="padding:10px;">Donation Location</th><th style="padding:10px;">Date Recorded</th><th style="padding:10px;">Status</th><th style="padding:10px;">Action</th>
            </tr></thead>
            <tbody>
                <?php if (!$donations): ?>
                    <tr><td colspan="12" style="padding:24px; text-align:center; color:#64748b;">No donation records match these filters.</td></tr>
                <?php else: foreach ($donations as $donation): ?>
                    <?php
                        $row_collection_date = $donation['collection_date'] ?: $donation['donation_date'];
                        $row_expiration_date = $donation['expiration_date'] ?: bloodsync_chapter_expiration_date($pdo, $username, $row_collection_date, $donation['component'] ?: 'Whole Blood');
                        $details_url = 'donation_approvals.php?id=' . (int)$donation['id'] . '#' . ($donation['approval_status'] === 'Pending Approval' ? 'decision' : '');
                    ?>
                    <tr style="border-bottom:1px solid #f1f5f9;">
                        <td style="padding:10px; font-weight:700;">#DON-<?= (int)$donation['id'] ?></td>
                        <td style="padding:10px;"><strong><?= (int)$donation['donor_id'] ?></strong><br><?= htmlspecialchars($donation['donor_name']) ?></td>
                        <td style="padding:10px; color:#8b0000; font-weight:800;"><?= htmlspecialchars($donation['blood_type']) ?></td>
                        <td style="padding:10px;"><?= htmlspecialchars($donation['component'] ?: 'Whole Blood') ?></td>
                        <td style="padding:10px; font-family:monospace;"><?= htmlspecialchars($donation['serial_numbers'] ?: '—') ?></td>
                        <td style="padding:10px;"><?= htmlspecialchars(bloodsync_format_date($row_collection_date)) ?></td>
                        <td style="padding:10px;"><?= htmlspecialchars(bloodsync_format_date($row_expiration_date)) ?></td>
                        <td style="padding:10px;"><?= (int)$donation['units'] ?></td>
                        <td style="padding:10px;"><?= htmlspecialchars($donation['donation_chapter_name']) ?></td>
                        <td style="padding:10px;"><?= htmlspecialchars(bloodsync_format_date($donation['created_at'], true)) ?></td>
                        <td style="padding:10px;"><span style="padding:4px 8px; border-radius:10px; background:<?= $donation['approval_status'] === 'Pending Approval' ? '#fef3c7' : ($donation['approval_status'] === 'Approved' ? '#dcfce7' : '#fee2e2') ?>; color:<?= $donation['approval_status'] === 'Pending Approval' ? '#92400e' : ($donation['approval_status'] === 'Approved' ? '#166534' : '#991b1b') ?>; font-size:10px; font-weight:700;"><?= htmlspecialchars($donation['approval_status']) ?></span></td>
                        <td style="padding:10px; white-space:nowrap;">
                            <a href="<?= htmlspecialchars($details_url) ?>" style="display:inline-block; background:#334155; color:#fff; text-decoration:none; padding:6px 8px; border-radius:4px; font-weight:700;">View Details</a>
                            <?php if ($donation['approval_status'] === 'Pending Approval'): ?>
                                <a href="<?= htmlspecialchars($details_url) ?>" style="display:inline-block; background:#16a34a; color:#fff; text-decoration:none; padding:6px 8px; border-radius:4px; font-weight:700;">Approve</a>
                                <a href="<?= htmlspecialchars($details_url) ?>" style="display:inline-block; background:#dc2626; color:#fff; text-decoration:none; padding:6px 8px; border-radius:4px; font-weight:700;">Reject</a>
                            <?php endif; ?>
                        </td>
                    </tr>
                <?php endforeach; endif; ?>
            </tbody>
        </table>
    </div>
</div>

<script>
function filterDonationDonors() {
    const searchTerm = document.getElementById('donorSearchInput').value.trim().toLowerCase();
    const donorSelect = document.getElementById('donationDonorSelect');
    const result = document.getElementById('donorSearchResult');
    const matches = Array.from(donorSelect.options).filter(function (option, index) {
        return index > 0 && (option.dataset.search || '').includes(searchTerm);
    });

    result.textContent = searchTerm === '' ? '' : matches.length + ' donor(s) found.';
    result.style.display = searchTerm === '' ? 'none' : 'block';
    Array.from(donorSelect.options).forEach(function (option, index) {
        option.hidden = index > 0 && searchTerm !== '' && !(option.dataset.search || '').includes(searchTerm);
    });
    if (donorSelect.selectedOptions.length && donorSelect.selectedOptions[0].hidden) {
        donorSelect.value = '';
    }
}
</script>

</main>
</div>
</body>
</html>
