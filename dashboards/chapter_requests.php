<?php
if (session_status() === PHP_SESSION_NONE) { session_start(); }

if (!isset($_SESSION['username']) || ($_SESSION['role'] ?? '') !== 'chapter') {
    echo "<script>alert('Unauthorized access. Please log in as a Red Cross Chapter.'); window.location='../index.php';</script>";
    exit();
}

require_once "../config/db.php";
require_once "../includes/chapter_helpers.php";
require_once "../includes/blood_request_helpers.php";
require_once "../includes/blood_unit_helpers.php";
require_once "../includes/donation_approval_helpers.php";
bloodsync_ensure_donation_approval_schema($pdo);

$username    = $_SESSION['username'];
$page_title  = "Inter-Chapter Requests";
$blood_types = ['A+','A-','B+','B-','AB+','AB-','O+','O-'];
$success_msg = "";
$error_msg   = "";
$chapter_error = "";
$can_add_chapter = strtolower($username) === 'guimaras';
if (empty($_SESSION['chapter_form_token'])) {
    $_SESSION['chapter_form_token'] = bin2hex(random_bytes(32));
}

// Fetch requesting chapter's numeric ID
$ch_stmt = $pdo->prepare("SELECT id FROM chapters WHERE LOWER(username) = LOWER(?) LIMIT 1");
$ch_stmt->execute([$username]);
$my_chapter_id = $ch_stmt->fetchColumn();

if (!$my_chapter_id) {
    // Fallback if chapter row uses username directly
    $my_chapter_id = $username;
}

$chapter_options = bloodsync_chapter_options($pdo, $my_chapter_id);

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = $_POST['action'] ?? '';

    try {
        if ($action === 'add_chapter') {
            if (!$can_add_chapter) {
                $chapter_error = "Only the Guimaras chapter can add a new chapter.";
            } else {
                $chapter_name = trim($_POST['chapter_name'] ?? '');
                $chapter_username = trim($_POST['chapter_username'] ?? '');
                $chapter_email = trim($_POST['chapter_email'] ?? '');
                $chapter_contact = trim($_POST['contact_number'] ?? '');
                $chapter_password = $_POST['password'] ?? '';
                $submitted_token = $_POST['csrf_token'] ?? '';

                if (!is_string($submitted_token) || !hash_equals($_SESSION['chapter_form_token'], $submitted_token)) {
                    $chapter_error = "Your session validation failed. Please reload the page and try again.";
                } elseif ($chapter_name === '' || strlen($chapter_name) > 100 ||
                    !preg_match('/^[a-zA-Z0-9._-]{3,50}$/', $chapter_username) ||
                    !filter_var($chapter_email, FILTER_VALIDATE_EMAIL) || strlen($chapter_email) > 100 ||
                    strlen($chapter_contact) > 20 || strlen($chapter_password) < 8) {
                    $chapter_error = "Enter a chapter name, a username (3–50 letters, numbers, dots, underscores or hyphens), a valid email, and a password of at least 8 characters.";
                } else {
                    $username_exists = false;
                    foreach (['chapters', 'hospitals', 'donors'] as $account_table) {
                        $check = $pdo->prepare("SELECT COUNT(*) FROM {$account_table} WHERE LOWER(username) = LOWER(?)");
                        $check->execute([$chapter_username]);
                        if ((int)$check->fetchColumn() > 0) {
                            $username_exists = true;
                            break;
                        }
                    }

                    if ($username_exists) {
                        $chapter_error = "That username is already in use. Please choose another.";
                    } else {
                        $stmt = $pdo->prepare("INSERT INTO chapters (username, chapter_name, email, password, contact_number) VALUES (?, ?, ?, ?, ?)");
                        $stmt->execute([
                            $chapter_username,
                            $chapter_name,
                            $chapter_email,
                            password_hash($chapter_password, PASSWORD_DEFAULT),
                            $chapter_contact !== '' ? $chapter_contact : null
                        ]);
                        header("Location: chapter_requests.php?chapter_added=1");
                        exit();
                    }
                }
            }
        } elseif ($action === 'submit_chapter_request') {
            $target_input = trim($_POST['fulfilling_chapter_id'] ?? '');
            $b_type       = $_POST['blood_type'] ?? '';
            $units        = (int)($_POST['units'] ?? 0);
            $urgency      = ($_POST['urgency'] ?? 'Routine') === 'Emergency' ? 'Emergency' : 'Routine';
            $notes        = trim($_POST['notes'] ?? '');

            $target_id = null;
            $target_username = null;
            if ($target_input !== '') {
                if (ctype_digit($target_input)) {
                    $target_id = (int)$target_input;
                    $target_stmt = $pdo->prepare("SELECT username FROM chapters WHERE id = ? AND id != ? LIMIT 1");
                    $target_stmt->execute([$target_id, $my_chapter_id]);
                    $target_username = $target_stmt->fetchColumn() ?: null;
                }
            }

            if (!in_array($b_type, $blood_types, true) || $units <= 0) {
                $error_msg = "Please provide a valid blood type and unit count.";
            } elseif ($target_input !== '' && $target_username === null) {
                $error_msg = "Please choose a valid chapter other than your own.";
            } else {
                $stmt = $pdo->prepare("INSERT INTO chapter_blood_requests (requesting_chapter_id, fulfilling_chapter_id, blood_type, units, urgency, notes, status) VALUES (?, ?, ?, ?, ?, ?, 'Pending')");
                $stmt->execute([$my_chapter_id, $target_id, $b_type, $units, $urgency, $notes ?: null]);

                $notif = $pdo->prepare("INSERT INTO notifications (recipient_type, recipient_username, title, message, type) VALUES ('chapter', ?, 'Inter-Chapter Blood Request', ?, 'request')");
                $notif->execute([$target_username, $username . " requested {$units} unit(s) of {$b_type}."]);

                header("Location: chapter_requests.php?submitted=1");
                exit();
            }
        } elseif ($action === 'approve_chapter_request') {
            $req_id = (int)($_POST['id'] ?? 0);
            $stmt = $pdo->prepare("SELECT * FROM chapter_blood_requests WHERE id = ? AND (fulfilling_chapter_id = ? OR fulfilling_chapter_id IS NULL) AND status = 'Pending'");
            $stmt->execute([$req_id, $my_chapter_id]);
            $creq = $stmt->fetch();

            if (!$creq) {
                $error_msg = "Request not found or already handled.";
            } else {
                $serials = array_values(array_filter(array_map('trim', $_POST['serial_number'] ?? [])));
                $unit_stmt = $pdo->prepare("SELECT bu.id, bu.serial_number FROM blood_units bu WHERE (bu.chapter_id = ? OR bu.chapter_id = ?) AND bu.blood_type = ? AND bu.component = 'Whole Blood' AND bu.status = 'Available' AND bu.expiration_date IS NOT NULL AND bu.expiration_date >= CURDATE() AND (bu.donation_record_id IS NULL OR EXISTS (SELECT 1 FROM donation_records dr WHERE dr.id = bu.donation_record_id AND dr.approval_status = 'Approved')) ORDER BY bu.expiration_date ASC, bu.created_at ASC");
                $unit_stmt->execute([$my_chapter_id, $username, $creq['blood_type']]);
                $available_units = $unit_stmt->fetchAll();
                $available_serials = array_column($available_units, 'serial_number');
                $available = count($available_units);

                if ($available < $creq['units']) {
                    $error_msg = "Cannot approve — only {$available} unit(s) of {$creq['blood_type']} available.";
                } elseif (count($serials) !== (int)$creq['units'] || count(array_unique($serials)) !== (int)$creq['units'] || count(array_diff($serials, $available_serials)) > 0) {
                    $error_msg = "Select exactly {$creq['units']} different available serial number(s).";
                } else {
                    $selected_ids = [];
                    foreach ($available_units as $unit) {
                        if (in_array($unit['serial_number'], $serials, true)) {
                            $selected_ids[] = (int)$unit['id'];
                        }
                    }
                    foreach ($selected_ids as $unit_id) {
                        $pdo->prepare("UPDATE blood_units SET status = 'Reserved' WHERE id = ?")->execute([$unit_id]);
                    }

                    $pdo->prepare("UPDATE chapter_blood_requests SET status = 'Approved', fulfilling_chapter_id = ? WHERE id = ?")->execute([$my_chapter_id, $req_id]);

                    $notif = $pdo->prepare("INSERT INTO notifications (recipient_type, recipient_username, title, message, type) VALUES ('chapter', ?, 'Inter-Chapter Request Approved', ?, 'success')");
                    $notif->execute([$creq['requesting_chapter_id'], htmlspecialchars($username) . " approved your request for {$creq['units']} unit(s) of {$creq['blood_type']}."]);

                    header("Location: chapter_requests.php?approved=1");
                    exit();
                }
            }
        } elseif ($action === 'reject_chapter_request') {
            $req_id = (int)($_POST['id'] ?? 0);
            $stmt = $pdo->prepare("SELECT * FROM chapter_blood_requests WHERE id = ? AND fulfilling_chapter_id = ? AND status = 'Pending'");
            $stmt->execute([$req_id, $my_chapter_id]);
            $creq = $stmt->fetch();

            if ($creq) {
                $pdo->prepare("UPDATE chapter_blood_requests SET status = 'Rejected' WHERE id = ?")->execute([$req_id]);
                $notif = $pdo->prepare("INSERT INTO notifications (recipient_type, recipient_username, title, message, type) VALUES ('chapter', ?, 'Inter-Chapter Request Rejected', ?, 'alert')");
                $notif->execute([$creq['requesting_chapter_id'], htmlspecialchars($username) . " could not fulfill your request for {$creq['units']} unit(s) of {$creq['blood_type']}."]);
                header("Location: chapter_requests.php?rejected=1");
                exit();
            }
        } elseif ($action === 'ship_chapter_request') {
            $req_id = (int)($_POST['id'] ?? 0);
            $stmt = $pdo->prepare("SELECT * FROM chapter_blood_requests WHERE id = ? AND fulfilling_chapter_id = ? AND status = 'Approved'");
            $stmt->execute([$req_id, $my_chapter_id]);
            $creq = $stmt->fetch();

            if ($creq) {
                $pdo->prepare("UPDATE chapter_blood_requests SET status = 'Shipped' WHERE id = ?")->execute([$req_id]);
                $notif = $pdo->prepare("INSERT INTO notifications (recipient_type, recipient_username, title, message, type) VALUES ('chapter', ?, 'Inter-Chapter Blood Shipped', ?, 'success')");
                $notif->execute([$creq['requesting_chapter_id'], htmlspecialchars($username) . " shipped {$creq['units']} unit(s) of {$creq['blood_type']}."]);
                header("Location: chapter_requests.php?shipped=1");
                exit();
            }
        } elseif ($action === 'receive_chapter_request') {
            $req_id = (int)($_POST['id'] ?? 0);
            $stmt = $pdo->prepare("SELECT * FROM chapter_blood_requests WHERE id = ? AND requesting_chapter_id = ? AND status = 'Shipped'");
            $stmt->execute([$req_id, $my_chapter_id]);
            $creq = $stmt->fetch();

            if ($creq) {
                $pdo->prepare("UPDATE chapter_blood_requests SET status = 'Received' WHERE id = ?")->execute([$req_id]);
                $collection_date = date('Y-m-d');
                $expiration_date = bloodsync_expiration_date($collection_date, 'Whole Blood');
                $unit_insert = $pdo->prepare("INSERT INTO blood_units (serial_number, donor_id, donation_record_id, blood_type, component, chapter_id, status, collection_date, expiration_date) VALUES (?, NULL, NULL, ?, 'Whole Blood', ?, 'Available', ?, ?)");
                for ($unit_number = 1; $unit_number <= (int)$creq['units']; $unit_number++) {
                    $serial_number = bloodsync_generate_serial_number($pdo, $username);
                    $unit_insert->execute([$serial_number, $creq['blood_type'], $my_chapter_id, $collection_date, $expiration_date]);
                }

                $notif = $pdo->prepare("INSERT INTO notifications (recipient_type, recipient_username, title, message, type) VALUES ('chapter', ?, 'Inter-Chapter Blood Received', ?, 'success')");
                $notif->execute([$creq['fulfilling_chapter_id'], htmlspecialchars($username) . " confirmed receipt of {$creq['units']} unit(s) of {$creq['blood_type']}."]);

                header("Location: chapter_requests.php?received=1");
                exit();
            }
        }
    } catch (InvalidArgumentException $e) {
        $error_msg = $e->getMessage();
    } catch (PDOException $e) {
        $error_msg = "Database error: " . $e->getMessage();
    } catch (RuntimeException $e) {
        $error_msg = $e->getMessage();
    }
}

$sent_requests = [];
try {
    $stmt = $pdo->prepare("SELECT * FROM chapter_blood_requests WHERE requesting_chapter_id = ? ORDER BY created_at DESC");
    $stmt->execute([$my_chapter_id]);
    $sent_requests = $stmt->fetchAll();
} catch (PDOException $e) { $sent_requests = []; }

$incoming_requests = [];
try {
    $stmt = $pdo->prepare("SELECT * FROM chapter_blood_requests WHERE (fulfilling_chapter_id = ? OR fulfilling_chapter_id IS NULL) AND requesting_chapter_id != ? AND status IN ('Pending','Approved','Shipped') ORDER BY (urgency = 'Emergency') DESC, created_at DESC");
    $stmt->execute([$my_chapter_id, $my_chapter_id]);
    $incoming_requests = $stmt->fetchAll();
} catch (PDOException $e) { $incoming_requests = []; }

include_once "../includes/header.php";

$bs_ic_status_colors = [
    'Pending'  => ['bg' => '#fef3c7', 'fg' => '#92400e'],
    'Approved' => ['bg' => '#dbeafe', 'fg' => '#1d4ed8'],
    'Shipped'  => ['bg' => '#ede9fe', 'fg' => '#6d28d9'],
    'Received' => ['bg' => '#dcfce7', 'fg' => '#166534'],
    'Rejected' => ['bg' => '#fee2e2', 'fg' => '#991b1b'],
];
?>

<div style="padding: 24px; flex: 1;">

    <?php if ($success_msg || isset($_GET['submitted']) || isset($_GET['approved']) || isset($_GET['rejected']) || isset($_GET['shipped']) || isset($_GET['received']) || isset($_GET['chapter_added'])): ?>
        <div role="status" aria-live="polite" style="background:#f0fdf4; border-left:4px solid #16a34a; color:#15803d; padding:12px 16px; border-radius:6px; margin-bottom:20px; font-size:14px; font-weight:600;">✓ Action completed successfully.</div>
    <?php endif; ?>
    <?php if ($chapter_error): ?>
        <div role="alert" style="background:#fef2f2; border-left:4px solid #dc2626; color:#b91c1c; padding:12px 16px; border-radius:6px; margin-bottom:20px; font-size:14px; font-weight:600;">⚠ <?php echo htmlspecialchars($chapter_error); ?></div>
    <?php endif; ?>
    <?php if ($error_msg): ?>
        <div role="alert" style="background:#fef2f2; border-left:4px solid #dc2626; color:#b91c1c; padding:12px 16px; border-radius:6px; margin-bottom:20px; font-size:14px; font-weight:600;">⚠ <?php echo htmlspecialchars($error_msg); ?></div>
    <?php endif; ?>

    <?php if ($can_add_chapter): ?>
    <div style="background:#fff; border:1px solid #e2e8f0; border-radius:8px; padding:20px; margin-bottom:24px;">
        <h3 style="margin:0 0 6px; font-size:16px; font-weight:800; color:#0f172a;">Add a Red Cross Chapter</h3>
        <p style="margin:0 0 16px; color:#64748b; font-size:13px;">New chapters can sign in and participate in inter-chapter blood requests.</p>
        <form method="POST" style="display:grid; grid-template-columns:repeat(auto-fit, minmax(180px, 1fr)); gap:12px; align-items:end;">
            <input type="hidden" name="action" value="add_chapter">
            <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($_SESSION['chapter_form_token']); ?>">
            <div>
                <label for="chapter_name" style="display:block; font-size:11px; font-weight:700; color:#64748b; text-transform:uppercase; margin-bottom:4px;">Chapter Name</label>
                <input id="chapter_name" type="text" name="chapter_name" maxlength="100" required style="width:100%; box-sizing:border-box; padding:8px; border:1px solid #cbd5e1; border-radius:6px;">
            </div>
            <div>
                <label for="chapter_username" style="display:block; font-size:11px; font-weight:700; color:#64748b; text-transform:uppercase; margin-bottom:4px;">Login Username</label>
                <input id="chapter_username" type="text" name="chapter_username" minlength="3" maxlength="50" pattern="[A-Za-z0-9._-]+" required autocomplete="username" style="width:100%; box-sizing:border-box; padding:8px; border:1px solid #cbd5e1; border-radius:6px;">
            </div>
            <div>
                <label for="chapter_email" style="display:block; font-size:11px; font-weight:700; color:#64748b; text-transform:uppercase; margin-bottom:4px;">Email</label>
                <input id="chapter_email" type="email" name="chapter_email" maxlength="100" required style="width:100%; box-sizing:border-box; padding:8px; border:1px solid #cbd5e1; border-radius:6px;">
            </div>
            <div>
                <label for="contact_number" style="display:block; font-size:11px; font-weight:700; color:#64748b; text-transform:uppercase; margin-bottom:4px;">Contact Number (optional)</label>
                <input id="contact_number" type="text" name="contact_number" maxlength="20" style="width:100%; box-sizing:border-box; padding:8px; border:1px solid #cbd5e1; border-radius:6px;">
            </div>
            <div>
                <label for="chapter_password" style="display:block; font-size:11px; font-weight:700; color:#64748b; text-transform:uppercase; margin-bottom:4px;">Temporary Password</label>
                <input id="chapter_password" type="password" name="password" minlength="8" required autocomplete="new-password" style="width:100%; box-sizing:border-box; padding:8px; border:1px solid #cbd5e1; border-radius:6px;">
            </div>
            <div>
                <button type="submit" style="background:#8b0000; color:#fff; border:none; padding:9px 18px; border-radius:6px; font-weight:700; cursor:pointer;">Add Chapter</button>
            </div>
        </form>
    </div>
    <?php endif; ?>

    <div style="background:#fff; border:1px solid #e2e8f0; border-radius:8px; padding:20px; margin-bottom:24px;">
        <h3 style="margin:0 0 14px 0; font-size:15px; font-weight:800; color:#0f172a;">Request Blood from Another Chapter</h3>
        <form method="POST" style="display:grid; grid-template-columns: repeat(auto-fit, minmax(160px, 1fr)); gap:14px; align-items:end;">
            <input type="hidden" name="action" value="submit_chapter_request">
            <div>
                <label style="display:block; font-size:11px; font-weight:700; color:#64748b; text-transform:uppercase; margin-bottom:4px;">Chapter</label>
                <select name="fulfilling_chapter_id" style="width:100%; padding:8px; border:1px solid #cbd5e1; border-radius:6px;">
                    <option value="">Any Chapter (broadcast)</option>
                    <?php foreach ($chapter_options as $u => $label): ?>
                        <option value="<?php echo htmlspecialchars($u); ?>"><?php echo htmlspecialchars($label); ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div>
                <label style="display:block; font-size:11px; font-weight:700; color:#64748b; text-transform:uppercase; margin-bottom:4px;">Blood Type</label>
                <select name="blood_type" required style="width:100%; padding:8px; border:1px solid #cbd5e1; border-radius:6px;">
                    <?php foreach ($blood_types as $t): ?><option value="<?php echo $t; ?>"><?php echo $t; ?></option><?php endforeach; ?>
                </select>
            </div>
            <div>
                <label style="display:block; font-size:11px; font-weight:700; color:#64748b; text-transform:uppercase; margin-bottom:4px;">Units Needed</label>
                <input type="number" name="units" min="1" required style="width:100%; padding:8px; border:1px solid #cbd5e1; border-radius:6px; box-sizing:border-box;">
            </div>
            <div>
                <label style="display:block; font-size:11px; font-weight:700; color:#64748b; text-transform:uppercase; margin-bottom:4px;">Urgency</label>
                <select name="urgency" style="width:100%; padding:8px; border:1px solid #cbd5e1; border-radius:6px;">
                    <option value="Routine">Routine</option>
                    <option value="Emergency">Emergency</option>
                </select>
            </div>
            <div>
                <label style="display:block; font-size:11px; font-weight:700; color:#64748b; text-transform:uppercase; margin-bottom:4px;">Notes (optional)</label>
                <input type="text" name="notes" style="width:100%; padding:8px; border:1px solid #cbd5e1; border-radius:6px; box-sizing:border-box;">
            </div>
            <div>
                <button type="submit" style="background:#8b0000; color:#fff; border:none; padding:9px 18px; border-radius:6px; font-weight:700; cursor:pointer;">Submit Request</button>
            </div>
        </form>
    </div>

    <h3 style="margin:0 0 12px 0; font-size:16px; font-weight:800; color:#0f172a;">Requests You've Sent</h3>
    <div style="background:#fff; border:1px solid #e2e8f0; border-radius:8px; overflow-x:auto; margin-bottom:28px;">
        <table style="width:100%; border-collapse:collapse; text-align:left; font-size:13px;">
            <thead>
                <tr style="background:#f8fafc; border-bottom:2px solid #e2e8f0; color:#475569; text-transform:uppercase; font-size:12px;">
                    <th style="padding:12px 16px;">To Chapter</th>
                    <th style="padding:12px 16px;">Type</th>
                    <th style="padding:12px 16px;">Units</th>
                    <th style="padding:12px 16px;">Urgency</th>
                    <th style="padding:12px 16px;">Requested</th>
                    <th style="padding:12px 16px;">Status</th>
                    <th style="padding:12px 16px;">Action</th>
                </tr>
            </thead>
            <tbody>
            <?php if (empty($sent_requests)): ?>
                <tr><td colspan="7" style="padding:20px; text-align:center; color:#64748b;">You haven't requested blood from another chapter yet.</td></tr>
            <?php else: foreach ($sent_requests as $r): $sc = $bs_ic_status_colors[$r['status']] ?? ['bg' => '#e2e8f0', 'fg' => '#475569']; ?>
                <tr style="border-bottom:1px solid #f1f5f9;">
                    <td style="padding:10px 16px; font-weight:600;"><?php echo htmlspecialchars($chapter_options[$r['fulfilling_chapter_id']] ?? ($r['fulfilling_chapter_id'] ?: 'Any Chapter')); ?></td>
                    <td style="padding:10px 16px; font-weight:700;"><?php echo htmlspecialchars($r['blood_type']); ?></td>
                    <td style="padding:10px 16px;"><?php echo (int)$r['units']; ?></td>
                    <td style="padding:10px 16px;"><?php echo htmlspecialchars($r['urgency']); ?></td>
                    <td style="padding:10px 16px;"><?php echo htmlspecialchars(bloodsync_format_date($r['created_at'])); ?></td>
                    <td style="padding:10px 16px;"><span style="padding:3px 8px; border-radius:10px; font-size:11px; font-weight:700; background:<?php echo $sc['bg']; ?>; color:<?php echo $sc['fg']; ?>;"><?php echo htmlspecialchars($r['status']); ?></span></td>
                    <td style="padding:10px 16px;">
                        <?php if ($r['status'] === 'Shipped'): ?>
                            <form method="POST" style="display:inline;">
                                <input type="hidden" name="action" value="receive_chapter_request">
                                <input type="hidden" name="id" value="<?php echo $r['id']; ?>">
                                <button type="submit" style="background:#16a34a; color:#fff; border:none; padding:5px 10px; border-radius:4px; font-size:11px; font-weight:700; cursor:pointer;">Mark as Received</button>
                            </form>
                        <?php else: ?><span style="color:#94a3b8; font-size:12px;">—</span><?php endif; ?>
                    </td>
                </tr>
            <?php endforeach; endif; ?>
            </tbody>
        </table>
    </div>

    <h3 style="margin:0 0 12px 0; font-size:16px; font-weight:800; color:#0f172a;">Incoming Requests From Other Chapters</h3>
    <div style="background:#fff; border:1px solid #e2e8f0; border-radius:8px; overflow-x:auto;">
        <table style="width:100%; border-collapse:collapse; text-align:left; font-size:13px;">
            <thead>
                <tr style="background:#f8fafc; border-bottom:2px solid #e2e8f0; color:#475569; text-transform:uppercase; font-size:12px;">
                    <th style="padding:12px 16px;">From Chapter</th>
                    <th style="padding:12px 16px;">Type</th>
                    <th style="padding:12px 16px;">Units</th>
                    <th style="padding:12px 16px;">Urgency</th>
                    <th style="padding:12px 16px;">Requested</th>
                    <th style="padding:12px 16px;">Status</th>
                    <th style="padding:12px 16px;">Action</th>
                </tr>
            </thead>
            <tbody>
            <?php if (empty($incoming_requests)): ?>
                <tr><td colspan="7" style="padding:20px; text-align:center; color:#64748b;">No incoming requests right now.</td></tr>
            <?php else: foreach ($incoming_requests as $r): $sc = $bs_ic_status_colors[$r['status']] ?? ['bg' => '#e2e8f0', 'fg' => '#475569']; ?>
                <tr style="border-bottom:1px solid #f1f5f9;">
                    <td style="padding:10px 16px; font-weight:600;"><?php echo htmlspecialchars($chapter_options[$r['requesting_chapter_id']] ?? $r['requesting_chapter_id']); ?></td>
                    <td style="padding:10px 16px; font-weight:700;"><?php echo htmlspecialchars($r['blood_type']); ?></td>
                    <td style="padding:10px 16px;"><?php echo (int)$r['units']; ?></td>
                    <td style="padding:10px 16px;"><?php echo htmlspecialchars($r['urgency']); ?></td>
                    <td style="padding:10px 16px;"><?php echo htmlspecialchars(bloodsync_format_date($r['created_at'])); ?></td>
                    <td style="padding:10px 16px;"><span style="padding:3px 8px; border-radius:10px; font-size:11px; font-weight:700; background:<?php echo $sc['bg']; ?>; color:<?php echo $sc['fg']; ?>;"><?php echo htmlspecialchars($r['status']); ?></span></td>
                    <td style="padding:10px 16px;">
                        <?php if ($r['status'] === 'Pending'): ?>
                            <form method="POST" style="display:inline;">
                                <input type="hidden" name="action" value="approve_chapter_request">
                                <input type="hidden" name="id" value="<?php echo $r['id']; ?>">
                                <?php
                                    $available_for_request = [];
                                    try {
                                        $available_stmt = $pdo->prepare("SELECT bu.serial_number FROM blood_units bu WHERE (bu.chapter_id = ? OR bu.chapter_id = ?) AND bu.blood_type = ? AND bu.component = 'Whole Blood' AND bu.status = 'Available' AND bu.expiration_date IS NOT NULL AND bu.expiration_date >= CURDATE() AND (bu.donation_record_id IS NULL OR EXISTS (SELECT 1 FROM donation_records dr WHERE dr.id = bu.donation_record_id AND dr.approval_status = 'Approved')) ORDER BY bu.expiration_date ASC, bu.created_at ASC");
                                        $available_stmt->execute([$my_chapter_id, $username, $r['blood_type']]);
                                        $available_for_request = $available_stmt->fetchAll();
                                    } catch (PDOException $e) {}
                                ?>
                                <?php for ($serial_index = 0; $serial_index < (int)$r['units']; $serial_index++): ?>
                                    <select name="serial_number[]" required style="max-width:120px; padding:4px; margin:2px; border:1px solid #cbd5e1; border-radius:4px; font-size:11px;">
                                        <option value="">Serial</option>
                                        <?php foreach ($available_for_request as $available_unit): ?>
                                            <option value="<?php echo htmlspecialchars($available_unit['serial_number']); ?>"><?php echo htmlspecialchars($available_unit['serial_number']); ?></option>
                                        <?php endforeach; ?>
                                    </select>
                                <?php endfor; ?>
                                <button type="submit" style="background:#16a34a; color:#fff; border:none; padding:5px 10px; border-radius:4px; font-size:11px; font-weight:700; cursor:pointer;">Approve</button>
                            </form>
                            <?php if ((string)$r['fulfilling_chapter_id'] === (string)$my_chapter_id): ?>
                            <form method="POST" style="display:inline;" onsubmit="return confirm('Reject this request?');">
                                <input type="hidden" name="action" value="reject_chapter_request">
                                <input type="hidden" name="id" value="<?php echo $r['id']; ?>">
                                <button type="submit" style="background:#dc2626; color:#fff; border:none; padding:5px 10px; border-radius:4px; font-size:11px; font-weight:700; cursor:pointer;">Reject</button>
                            </form>
                            <?php endif; ?>
                        <?php elseif ($r['status'] === 'Approved' && (string)$r['fulfilling_chapter_id'] === (string)$my_chapter_id): ?>
                            <form method="POST" style="display:inline;">
                                <input type="hidden" name="action" value="ship_chapter_request">
                                <input type="hidden" name="id" value="<?php echo $r['id']; ?>">
                                <button type="submit" style="background:#334155; color:#fff; border:none; padding:5px 10px; border-radius:4px; font-size:11px; font-weight:700; cursor:pointer;">Mark as Shipped</button>
                            </form>
                        <?php else: ?><span style="color:#94a3b8; font-size:12px;">—</span><?php endif; ?>
                    </td>
                </tr>
            <?php endforeach; endif; ?>
            </tbody>
        </table>
    </div>

</div>

</main>
</div>

</body>
</html>