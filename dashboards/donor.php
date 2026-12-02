<?php
session_start();

// 1. SECURITY CHECK: Verify the user is logged in as a donor
if (!isset($_SESSION['username']) || ($_SESSION['role'] ?? '') !== 'donor') {
    echo "<script>alert('Unauthorized access. Please log in as a donor.'); window.location='../index.php';</script>";
    exit();
}

// 2. RETRIEVE DONOR DETAILS FROM DATABASE OR SESSION
require_once "../config/db.php";
require_once "../includes/donor_helpers.php";
require_once "../includes/donation_schedule_helpers.php";
require_once "../includes/donation_approval_helpers.php";

$username = $_SESSION['username'];
$donor = null;
$donor_id = 0;
$chapter_id = 0;
$chapter_name = 'Registered Chapter';
$donation_history = [];
$donation_total = 0;
$upcoming_schedules = [];
$chapter_stock = [];
$dashboard_error = '';
$action_message = '';
$next_eligible_date = null;

try {
    $stmt = $pdo->prepare("SELECT * FROM donors WHERE username = ? LIMIT 1");
    $stmt->execute([$username]);
    $donor = $stmt->fetch();

    if ($donor) {
        $donor_id = (int)$donor['id'];
        $chapter_id = (int)($donor['chapter_id'] ?? 0);
        $full_name  = $donor['full_name'];
        $blood_type = $donor['blood_type'];
        $status = bloodsync_get_donor_eligibility($pdo, $donor['id'], $donor['status']);
        if ($status === 'Ineligible') {
            $next_eligible_date = bloodsync_next_eligible_date($pdo, $donor['id']);
        }
        if ($chapter_id > 0) {
            $chapterStmt = $pdo->prepare("SELECT chapter_name FROM chapters WHERE id = ? LIMIT 1");
            $chapterStmt->execute([$chapter_id]);
            $chapter_name = $chapterStmt->fetchColumn() ?: $chapter_name;
        }
    } else {
        $full_name  = $_SESSION['full_name'] ?? $username;
        $blood_type = $_SESSION['blood_type'] ?? 'N/A';
        $status     = $_SESSION['status'] ?? 'Eligible';
        $dashboard_error = 'Your donor profile could not be found. Contact your chapter for assistance.';
    }
} catch (PDOException $e) {
    error_log('Donor dashboard profile lookup failed: ' . $e->getMessage());
    $full_name  = $_SESSION['full_name'] ?? $username;
    $blood_type = $_SESSION['blood_type'] ?? 'N/A';
    $status     = $_SESSION['status'] ?? 'Eligible';
    $dashboard_error = 'Some dashboard information is temporarily unavailable.';
}

if (empty($_SESSION['donor_dashboard_csrf'])) {
    $_SESSION['donor_dashboard_csrf'] = bin2hex(random_bytes(32));
}
$csrf_token = $_SESSION['donor_dashboard_csrf'];

if ($_SERVER['REQUEST_METHOD'] === 'POST' && $donor_id > 0) {
    $submitted_token = is_string($_POST['csrf_token'] ?? null) ? $_POST['csrf_token'] : '';
    $schedule_id = filter_var($_POST['schedule_id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
    $action = is_string($_POST['action'] ?? null) ? $_POST['action'] : '';
    if (!hash_equals($csrf_token, $submitted_token)) {
        $dashboard_error = 'Your form session expired. Reload the page and try again.';
    } elseif ($schedule_id === false || !in_array($action, ['book_schedule', 'cancel_booking'], true)) {
        $dashboard_error = 'Select a valid donation drive action.';
    } elseif ($chapter_id <= 0) {
        $dashboard_error = 'Your donor account is not linked to a chapter.';
    } elseif ($action === 'book_schedule' && $status !== 'Eligible') {
        $dashboard_error = 'You can book a donation slot when your donor status is eligible.';
    } else {
        try {
            bloodsync_ensure_donation_schedule_schema($pdo);
            $pdo->beginTransaction();
            $scheduleStmt = $pdo->prepare("
                SELECT id, title, starts_at, capacity
                FROM donation_schedules
                WHERE id = ? AND chapter_id = ? AND status = 'Scheduled' AND starts_at > NOW()
                FOR UPDATE
            ");
            $scheduleStmt->execute([$schedule_id, $chapter_id]);
            $schedule = $scheduleStmt->fetch();
            if (!$schedule) {
                throw new RuntimeException('This donation drive is no longer available.');
            }

            $bookingStmt = $pdo->prepare("SELECT id, status FROM donation_schedule_bookings WHERE schedule_id = ? AND donor_id = ? FOR UPDATE");
            $bookingStmt->execute([$schedule_id, $donor_id]);
            $existingBooking = $bookingStmt->fetch();

            if ($action === 'book_schedule') {
                if ($existingBooking && $existingBooking['status'] !== 'Cancelled') {
                    throw new RuntimeException($existingBooking['status'] === 'Booked'
                        ? 'You already have a slot reserved for this drive.'
                        : 'This donation drive booking has already been completed.');
                }
                $capacityStmt = $pdo->prepare("SELECT COUNT(*) FROM donation_schedule_bookings WHERE schedule_id = ? AND status = 'Booked'");
                $capacityStmt->execute([$schedule_id]);
                if ((int)$capacityStmt->fetchColumn() >= (int)$schedule['capacity']) {
                    throw new RuntimeException('This donation drive is full. Please choose another time.');
                }

                if ($existingBooking) {
                    $pdo->prepare("UPDATE donation_schedule_bookings SET status = 'Booked', booked_at = NOW(), cancelled_at = NULL WHERE id = ?")
                        ->execute([(int)$existingBooking['id']]);
                } else {
                    $pdo->prepare("INSERT INTO donation_schedule_bookings (schedule_id, donor_id, status) VALUES (?, ?, 'Booked')")
                        ->execute([$schedule_id, $donor_id]);
                }
                $pdo->commit();
                header('Location: donor.php?booking=booked');
                exit();
            }

            if (!$existingBooking || $existingBooking['status'] !== 'Booked') {
                throw new RuntimeException('You do not have an active slot for this drive.');
            }
            $pdo->prepare("UPDATE donation_schedule_bookings SET status = 'Cancelled', cancelled_at = NOW() WHERE id = ?")
                ->execute([(int)$existingBooking['id']]);
            $pdo->commit();
            header('Location: donor.php?booking=cancelled');
            exit();
        } catch (PDOException $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            error_log('Donor donation booking failed: ' . $e->getMessage());
            $dashboard_error = 'Unable to update your donation booking. Please try again.';
        } catch (RuntimeException $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            $dashboard_error = $e->getMessage();
        }
    }
}

if (isset($_GET['booking']) && $_GET['booking'] === 'booked') {
    $action_message = 'Your donation slot has been reserved.';
} elseif (isset($_GET['booking']) && $_GET['booking'] === 'cancelled') {
    $action_message = 'Your donation slot reservation has been cancelled.';
}

if ($donor_id > 0) {
    try {
        bloodsync_ensure_donation_approval_schema($pdo);
        bloodsync_ensure_donation_schedule_schema($pdo);
    } catch (Throwable $e) {
        error_log('Donor dashboard schema initialization failed: ' . $e->getMessage());
        $dashboard_error = $dashboard_error ?: 'Some dashboard information is temporarily unavailable.';
    }

    if ($chapter_id > 0) {
        try {
            $chapter_stock = bloodsync_reconcile_chapter_donor_stock_alerts($pdo, $chapter_id);
        } catch (Throwable $e) {
            error_log('Donor stock alert reconciliation failed: ' . $e->getMessage());
            $dashboard_error = $dashboard_error ?: 'Urgent blood stock information is temporarily unavailable.';
        }

        try {
            $scheduleStmt = $pdo->prepare("
                SELECT s.*,
                    (SELECT COUNT(*) FROM donation_schedule_bookings b WHERE b.schedule_id = s.id AND b.status = 'Booked') AS booked_count,
                    (SELECT b.status FROM donation_schedule_bookings b WHERE b.schedule_id = s.id AND b.donor_id = ? LIMIT 1) AS booking_status
                FROM donation_schedules s
                WHERE s.chapter_id = ? AND s.status = 'Scheduled' AND s.ends_at > NOW()
                ORDER BY s.starts_at
            ");
            $scheduleStmt->execute([$donor_id, $chapter_id]);
            $upcoming_schedules = $scheduleStmt->fetchAll();
        } catch (PDOException $e) {
            error_log('Donor schedule lookup failed: ' . $e->getMessage());
            $dashboard_error = $dashboard_error ?: 'Upcoming donation schedules are temporarily unavailable.';
        }
    }

    try {
        $historyStmt = $pdo->prepare("
            SELECT dr.donation_date, dr.blood_type, dr.units, dr.component, dr.approval_status,
                   COALESCE(
                       (SELECT GROUP_CONCAT(dru.serial_number ORDER BY dru.id SEPARATOR ', ')
                        FROM donation_record_units dru WHERE dru.donation_record_id = dr.id),
                       (SELECT GROUP_CONCAT(bu.serial_number ORDER BY bu.id SEPARATOR ', ')
                        FROM blood_units bu WHERE bu.donation_record_id = dr.id),
                       dr.blood_unit_serial_number
                   ) AS serial_numbers
            FROM donation_records dr
            WHERE dr.donor_id = ?
            ORDER BY dr.donation_date DESC, dr.id DESC
        ");
        $historyStmt->execute([$donor_id]);
        $donation_history = $historyStmt->fetchAll();
        foreach ($donation_history as $record) {
            if (($record['approval_status'] ?? '') === 'Approved') {
                $donation_total += (int)$record['units'];
            }
        }
    } catch (PDOException $e) {
        error_log('Donor dashboard data lookup failed: ' . $e->getMessage());
        $dashboard_error = $dashboard_error ?: 'Donation history is temporarily unavailable.';
    }
}

// Set variables for header.php
$page_title = "Donor Portal";

// 3. INCLUDE YOUR EXISTING HEADER
// BUGFIX: this page used to open a brand new <!DOCTYPE html><html><body>
// after header.php had already opened one (header.php renders the full
// document shell, top nav, and sidebar, and leaves <main> open for the
// page content). The duplicated document caused invalid/broken markup
// and an inconsistent layout compared to the other dashboards.
include_once "../includes/header.php";
?>

<div class="admin-wrapper" style="max-width: 1100px; margin: 30px auto; padding: 0 20px;">

    <!-- WELCOME BANNER & BLOOD TYPE BADGE -->
    <div class="card donor-welcome-box" style="display: flex; justify-content: space-between; align-items: center; background: #fff; border-left: 6px solid #8b0000; padding: 20px; border-radius: 8px; box-shadow: 0 2px 5px rgba(0,0,0,0.05); margin-bottom: 25px;">
        <div class="welcome-text">
            <h2 style="margin: 0 0 5px 0; color: #1e293b;">Welcome back, <?php echo htmlspecialchars($full_name); ?>! 👋</h2>
            <p style="margin: 0; color: #64748b; font-size: 14px;">Registered through <?php echo htmlspecialchars($chapter_name); ?>. Thank you for helping save lives.</p>
        </div>                                                                                                                                                                                                 
        <div class="blood-badge" style="background-color: #8b0000; color: #ffffff; padding: 10px 22px; border-radius: 10px; text-align: center;">
            <span style="font-size: 11px; text-transform: uppercase; letter-spacing: 0.5px; opacity: 0.9; display: block;">Blood Type</span>
            <span style="font-size: 26px; font-weight: 800; line-height: 1.1;"><?php echo htmlspecialchars($blood_type); ?></span>
        </div>
    </div>

    <!-- METRICS GRID -->
    <div class="grid" style="display: grid; grid-template-columns: repeat(auto-fit, minmax(220px, 1fr)); gap: 20px; margin-bottom: 30px;">
        
        <div class="card" style="background: #fff; padding: 20px; border-radius: 8px; box-shadow: 0 2px 4px rgba(0,0,0,0.05);">
            <h4 style="margin: 0; color: #64748b; font-size: 13px; text-transform: uppercase;">Donor Status</h4>
            <p style="font-size: 22px; font-weight: 800; color: <?php echo $status === 'Eligible' ? '#16a34a' : ($status === 'Deferred' ? '#b45309' : '#dc2626'); ?>; margin: 10px 0 5px 0;">
                <?php echo htmlspecialchars($status); ?>
            </p>
            <span style="font-size: 12px; color: #94a3b8;">
                <?php if ($status === 'Eligible'): ?>
                    Cleared for donation
                <?php elseif ($status === 'Ineligible' && $next_eligible_date): ?>
                    Next eligible: <?php echo htmlspecialchars($next_eligible_date); ?>
                <?php else: ?>
                    Contact your chapter for details
                <?php endif; ?>
            </span>
        </div>

        <div class="card" style="background: #fff; padding: 20px; border-radius: 8px; box-shadow: 0 2px 4px rgba(0,0,0,0.05);">
            <h4 style="margin: 0; color: #64748b; font-size: 13px; text-transform: uppercase;">Total Donations</h4>
            <p style="font-size: 22px; font-weight: 800; color: #0f172a; margin: 10px 0 5px 0;"><?php echo $donation_total; ?> Unit<?php echo $donation_total === 1 ? '' : 's'; ?></p>
            <span style="font-size: 12px; color: #94a3b8;">Approved donations recorded</span>
        </div>

        <div class="card" style="background: #fff; padding: 20px; border-radius: 8px; box-shadow: 0 2px 4px rgba(0,0,0,0.05);">
            <h4 style="margin: 0; color: #64748b; font-size: 13px; text-transform: uppercase;">Primary Chapter</h4>
            <p style="font-size: 18px; font-weight: 700; color: #8b0000; margin: 10px 0 5px 0;"><?php echo htmlspecialchars($chapter_name); ?></p>
            <span style="font-size: 12px; color: #94a3b8;">Red Cross Philippine Chapter</span>
        </div>

        <div class="card" style="background: #fff; padding: 20px; border-radius: 8px; box-shadow: 0 2px 4px rgba(0,0,0,0.05);">
            <h4 style="margin: 0; color: #64748b; font-size: 13px; text-transform: uppercase;">Donor Username</h4>
            <p style="font-size: 18px; font-weight: 700; color: #0f172a; margin: 10px 0 5px 0;"><?php echo htmlspecialchars($username); ?></p>
            <span style="font-size: 12px; color: #94a3b8;">Verified System Account</span>
        </div>

    </div>

    <section aria-labelledby="donor-profile-heading" style="background:#fff; border:1px solid #e2e8f0; border-radius:8px; padding:20px; margin-bottom:25px; box-shadow:0 2px 4px rgba(0,0,0,0.05);">
        <div style="display:flex; justify-content:space-between; align-items:center; gap:12px; flex-wrap:wrap; margin-bottom:14px;">
            <div>
                <h3 id="donor-profile-heading" style="margin:0; color:#1e293b;">My Account Details</h3>
                <p style="margin:4px 0 0; color:#64748b; font-size:13px;">Review your personal details and keep your contact information up to date.</p>
            </div>
            <a href="../profile/profile_settings.php" style="background:#8b0000; color:#fff; text-decoration:none; padding:9px 14px; border-radius:6px; font-size:13px; font-weight:700;">View or edit profile</a>
        </div>
        <div style="display:grid; grid-template-columns:repeat(auto-fit, minmax(180px, 1fr)); gap:14px;">
            <?php foreach ([
                'Username' => $donor['username'] ?? $username,
                'Civil Status' => $donor['civil_status'] ?? '',
                'Education' => $donor['education'] ?? '',
                'Contact Number' => $donor['contact_number'] ?? '',
                'Email Address' => $donor['email'] ?? ''
            ] as $profile_label => $profile_value): ?>
                <div>
                    <div style="font-size:11px; font-weight:700; color:#64748b; text-transform:uppercase;"><?php echo htmlspecialchars($profile_label); ?></div>
                    <div style="font-size:14px; font-weight:600; color:#334155; margin-top:3px;"><?php echo htmlspecialchars($profile_value !== '' ? $profile_value : 'Not provided'); ?></div>
                </div>
            <?php endforeach; ?>
        </div>
    </section>

    <!-- URGENT BLOOD NEED ALERTS -->
    <?php if ($dashboard_error): ?>
        <div role="alert" style="background:#fff7ed; border-left:4px solid #f97316; color:#9a3412; padding:12px 16px; border-radius:6px; margin-bottom:18px;"><?php echo htmlspecialchars($dashboard_error); ?></div>
    <?php endif; ?>
    <?php if ($action_message): ?>
        <div role="status" style="background:#f0fdf4; border-left:4px solid #16a34a; color:#166534; padding:12px 16px; border-radius:6px; margin-bottom:18px;"><?php echo htmlspecialchars($action_message); ?></div>
    <?php endif; ?>

    <h3 style="color: #1e293b; margin-bottom: 15px;">Urgent Blood Appeals</h3>
    <?php if (isset($chapter_stock[$blood_type]) && $chapter_stock[$blood_type] < 10): ?>
        <div style="background-color:#fef2f2; border-left:4px solid #ef4444; padding:15px 20px; border-radius:6px; margin-bottom:25px;">
            <strong style="color:#991b1b; display:block; margin-bottom:3px;">Low stock: Type <?php echo htmlspecialchars($blood_type); ?></strong>
            <p style="margin:0; font-size:14px; color:#7f1d1d;"><?php echo (int)$chapter_stock[$blood_type]; ?> available unit(s) are recorded at <?php echo htmlspecialchars($chapter_name); ?>, below its 10-unit low-stock level.</p>
        </div>
    <?php elseif (!isset($chapter_stock[$blood_type])): ?>
        <div style="background-color:#fff7ed; border-left:4px solid #f97316; padding:15px 20px; border-radius:6px; margin-bottom:25px; color:#9a3412;">
            Blood stock for your type is currently unavailable.
        </div>
    <?php else: ?>
        <div style="background-color:#f0fdf4; border-left:4px solid #22c55e; padding:15px 20px; border-radius:6px; margin-bottom:25px; color:#166534;">
            No urgent <?php echo htmlspecialchars($blood_type); ?> blood appeal is active for your chapter.
        </div>
    <?php endif; ?>

    <section id="donation-schedules" style="margin-bottom:30px;">
        <h3 style="color:#1e293b; margin-bottom:15px;">Upcoming Blood Donation Schedules</h3>
        <?php if (!$upcoming_schedules): ?>
            <div style="padding:18px; background:#fff; border:1px solid #e2e8f0; border-radius:8px; color:#64748b;">Your chapter has no upcoming donation drives right now.</div>
        <?php else: ?>
            <div style="display:grid; gap:14px;">
                <?php foreach ($upcoming_schedules as $schedule):
                    $remaining_slots = max(0, (int)$schedule['capacity'] - (int)$schedule['booked_count']);
                    $has_booking = ($schedule['booking_status'] ?? '') === 'Booked';
                ?>
                    <article style="padding:18px; background:#fff; border:1px solid #e2e8f0; border-radius:8px; display:flex; justify-content:space-between; align-items:center; gap:16px; flex-wrap:wrap;">
                        <div style="flex:1; min-width:220px;">
                            <h4 style="margin:0 0 6px; color:#0f172a;"><?php echo htmlspecialchars($schedule['title']); ?></h4>
                            <div style="font-size:13px; color:#475569;"><?php echo htmlspecialchars(date('M j, Y g:i A', strtotime($schedule['starts_at']))); ?>–<?php echo htmlspecialchars(date('g:i A', strtotime($schedule['ends_at']))); ?></div>
                            <div style="margin-top:4px; font-size:13px; color:#64748b;"><?php echo htmlspecialchars($schedule['venue']); ?></div>
                            <?php if (!empty($schedule['description'])): ?><p style="margin:8px 0 0; font-size:13px; color:#475569;"><?php echo nl2br(htmlspecialchars($schedule['description'])); ?></p><?php endif; ?>
                        </div>
                        <div style="display:flex; align-items:center; gap:12px; flex-wrap:wrap;">
                            <span style="font-size:12px; color:<?php echo $remaining_slots > 0 ? '#475569' : '#b91c1c'; ?>;"><?php echo $has_booking ? 'Your slot is booked' : ($remaining_slots . ' slot(s) left'); ?></span>
                            <?php if ($has_booking): ?>
                                <form method="POST">
                                    <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($csrf_token, ENT_QUOTES, 'UTF-8'); ?>">
                                    <input type="hidden" name="action" value="cancel_booking">
                                    <input type="hidden" name="schedule_id" value="<?php echo (int)$schedule['id']; ?>">
                                    <button type="submit" style="background:#fff; color:#b91c1c; border:1px solid #fecaca; padding:9px 14px; border-radius:6px; font-weight:700; cursor:pointer;">Cancel slot</button>
                                </form>
                            <?php elseif ($remaining_slots > 0 && $status === 'Eligible'): ?>
                                <form method="POST">
                                    <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($csrf_token, ENT_QUOTES, 'UTF-8'); ?>">
                                    <input type="hidden" name="action" value="book_schedule">
                                    <input type="hidden" name="schedule_id" value="<?php echo (int)$schedule['id']; ?>">
                                    <button type="submit" style="background:#8b0000; color:#fff; border:0; padding:9px 14px; border-radius:6px; font-weight:700; cursor:pointer;">Book a slot</button>
                                </form>
                            <?php elseif ($remaining_slots === 0): ?>
                                <button type="button" disabled style="background:#e2e8f0; color:#64748b; border:0; padding:9px 14px; border-radius:6px; font-weight:700;">Fully booked</button>
                            <?php else: ?>
                                <span style="font-size:12px; color:#b45309;">Eligible donors can book a slot.</span>
                            <?php endif; ?>
                        </div>
                    </article>
                <?php endforeach; ?>
            </div>
        <?php endif; ?>
    </section>

    <section id="donation-history" style="margin-bottom:30px;">
        <h3 style="color:#1e293b; margin-bottom:15px;">My Donation History</h3>
        <div style="background:#fff; border:1px solid #e2e8f0; border-radius:8px; overflow-x:auto;">
            <table style="width:100%; min-width:680px; border-collapse:collapse; text-align:left; font-size:13px;">
                <thead><tr style="background:#f8fafc; color:#475569; text-transform:uppercase; font-size:11px;"><th style="padding:11px 14px;">Date</th><th style="padding:11px 14px;">Blood Type</th><th style="padding:11px 14px;">Component</th><th style="padding:11px 14px;">Units</th><th style="padding:11px 14px;">Serial Number(s)</th><th style="padding:11px 14px;">Status</th></tr></thead>
                <tbody>
                    <?php if (!$donation_history): ?>
                        <tr><td colspan="6" style="padding:18px; text-align:center; color:#64748b;">No donation history is recorded yet.</td></tr>
                    <?php else: foreach ($donation_history as $record): ?>
                        <tr style="border-top:1px solid #f1f5f9;">
                            <td style="padding:11px 14px;"><?php echo htmlspecialchars(date('M j, Y', strtotime($record['donation_date']))); ?></td>
                            <td style="padding:11px 14px; font-weight:700;"><?php echo htmlspecialchars($record['blood_type']); ?></td>
                            <td style="padding:11px 14px;"><?php echo htmlspecialchars($record['component'] ?: 'Whole Blood'); ?></td>
                            <td style="padding:11px 14px;"><?php echo (int)$record['units']; ?></td>
                            <td style="padding:11px 14px; font-family:monospace;"><?php echo htmlspecialchars($record['serial_numbers'] ?: '—'); ?></td>
                            <td style="padding:11px 14px;"><?php echo htmlspecialchars($record['approval_status'] ?: '—'); ?></td>
                        </tr>
                    <?php endforeach; endif; ?>
                </tbody>
            </table>
        </div>
    </section>

</div>

</main> <!-- Close Main Container opened in header.php -->
</div> <!-- Close Body Wrapper Container opened in header.php -->

</body>
</html>
