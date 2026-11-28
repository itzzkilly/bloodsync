<?php
session_start();

if (!isset($_SESSION['username']) || ($_SESSION['role'] ?? '') !== 'chapter') {
    header('Location: ../index.php');
    exit();
}

require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../includes/donation_schedule_helpers.php';

bloodsync_ensure_donation_schedule_schema($pdo);
$username = (string)$_SESSION['username'];
$chapterStmt = $pdo->prepare('SELECT id, chapter_name FROM chapters WHERE username = ? LIMIT 1');
$chapterStmt->execute([$username]);
$chapter = $chapterStmt->fetch();
if (!$chapter) {
    http_response_code(403);
    exit('Your account is not linked to a chapter record.');
}

$chapterId = (int)$chapter['id'];
$message = '';
$error = '';
if (empty($_SESSION['donation_schedule_csrf'])) {
    $_SESSION['donation_schedule_csrf'] = bin2hex(random_bytes(32));
}
$csrfToken = $_SESSION['donation_schedule_csrf'];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $submittedToken = is_string($_POST['csrf_token'] ?? null) ? $_POST['csrf_token'] : '';
    if (!hash_equals($csrfToken, $submittedToken)) {
        $error = 'Your form session expired. Reload the page and try again.';
    } elseif (($_POST['action'] ?? '') === 'create_schedule') {
        $title = is_string($_POST['title'] ?? null) ? trim($_POST['title']) : '';
        $venue = is_string($_POST['venue'] ?? null) ? trim($_POST['venue']) : '';
        $description = is_string($_POST['description'] ?? null) ? trim($_POST['description']) : '';
        $startInput = is_string($_POST['starts_at'] ?? null) ? $_POST['starts_at'] : '';
        $endInput = is_string($_POST['ends_at'] ?? null) ? $_POST['ends_at'] : '';
        $capacity = filter_var($_POST['capacity'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 500]]);
        $startsAt = DateTime::createFromFormat('Y-m-d\TH:i', $startInput);
        $startErrors = DateTime::getLastErrors();
        $endsAt = DateTime::createFromFormat('Y-m-d\TH:i', $endInput);
        $endErrors = DateTime::getLastErrors();
        $validDates = $startsAt && $endsAt
            && ($startErrors === false || ($startErrors['warning_count'] === 0 && $startErrors['error_count'] === 0))
            && ($endErrors === false || ($endErrors['warning_count'] === 0 && $endErrors['error_count'] === 0));

        if ($title === '' || strlen($title) > 150 || $venue === '' || strlen($venue) > 255 || strlen($description) > 2000) {
            $error = 'Enter a title and venue. Keep the title under 150 characters and description under 2,000 characters.';
        } elseif ($capacity === false) {
            $error = 'Set the donor capacity between 1 and 500.';
        } elseif (!$validDates || $startsAt <= new DateTime() || $endsAt <= $startsAt) {
            $error = 'Choose a future start and an end time after the start.';
        } else {
            try {
                $pdo->beginTransaction();
                $insert = $pdo->prepare("
                    INSERT INTO donation_schedules
                        (chapter_id, created_by, title, description, venue, starts_at, ends_at, capacity)
                    VALUES (?, ?, ?, ?, ?, ?, ?, ?)
                ");
                $insert->execute([
                    $chapterId,
                    $username,
                    $title,
                    $description !== '' ? $description : null,
                    $venue,
                    $startsAt->format('Y-m-d H:i:s'),
                    $endsAt->format('Y-m-d H:i:s'),
                    $capacity,
                ]);
                $donorStmt = $pdo->prepare('SELECT username FROM donors WHERE chapter_id = ?');
                $donorStmt->execute([$chapterId]);
                $notice = $pdo->prepare("
                    INSERT INTO notifications (recipient_type, recipient_username, title, message, type)
                    VALUES ('donor', ?, 'Blood Donation Drive Scheduled', ?, 'info')
                ");
                $noticeMessage = "{$title} is scheduled for " . $startsAt->format('M j, Y g:i A') . " at {$venue}. Sign in to book a slot.";
                foreach ($donorStmt->fetchAll(PDO::FETCH_COLUMN) as $donorUsername) {
                    $notice->execute([$donorUsername, $noticeMessage]);
                }
                $pdo->commit();
                header('Location: donation_schedules.php?created=1');
                exit();
            } catch (PDOException $e) {
                if ($pdo->inTransaction()) {
                    $pdo->rollBack();
                }
                error_log('Donation schedule creation failed: ' . $e->getMessage());
                $error = 'Unable to save the donation schedule. Please try again.';
            }
        }
    } elseif (($_POST['action'] ?? '') === 'cancel_schedule') {
        $scheduleId = filter_var($_POST['schedule_id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        if ($scheduleId === false) {
            $error = 'Select a valid schedule to cancel.';
        } else {
            try {
                $pdo->beginTransaction();
                $lock = $pdo->prepare("SELECT id, title FROM donation_schedules WHERE id = ? AND chapter_id = ? AND status = 'Scheduled' FOR UPDATE");
                $lock->execute([$scheduleId, $chapterId]);
                $schedule = $lock->fetch();
                if (!$schedule) {
                    throw new RuntimeException('This schedule is no longer available to cancel.');
                }

                $bookedDonors = $pdo->prepare("
                    SELECT d.username FROM donation_schedule_bookings b
                    JOIN donors d ON d.id = b.donor_id
                    WHERE b.schedule_id = ? AND b.status = 'Booked'
                ");
                $bookedDonors->execute([$scheduleId]);
                $donorUsernames = $bookedDonors->fetchAll(PDO::FETCH_COLUMN);
                $pdo->prepare("UPDATE donation_schedules SET status = 'Cancelled' WHERE id = ?")->execute([$scheduleId]);
                $pdo->prepare("UPDATE donation_schedule_bookings SET status = 'Cancelled', cancelled_at = NOW() WHERE schedule_id = ? AND status = 'Booked'")->execute([$scheduleId]);
                $notice = $pdo->prepare("
                    INSERT INTO notifications (recipient_type, recipient_username, title, message, type)
                    VALUES ('donor', ?, 'Donation Drive Cancelled', ?, 'alert')
                ");
                foreach ($donorUsernames as $donorUsername) {
                    $notice->execute([$donorUsername, "The donation drive “{$schedule['title']}” has been cancelled by your chapter."]);
                }
                $pdo->commit();
                header('Location: donation_schedules.php?cancelled=1');
                exit();
            } catch (PDOException $e) {
                if ($pdo->inTransaction()) {
                    $pdo->rollBack();
                }
                error_log('Donation schedule cancellation failed: ' . $e->getMessage());
                $error = 'Unable to cancel the donation schedule. Please try again.';
            } catch (RuntimeException $e) {
                if ($pdo->inTransaction()) {
                    $pdo->rollBack();
                }
                $error = $e->getMessage();
            }
        }
    }
}

if (isset($_GET['created'])) {
    $message = 'Donation schedule created. Registered donors were notified.';
} elseif (isset($_GET['cancelled'])) {
    $message = 'Donation schedule cancelled. Booked donors were notified.';
}

$scheduleStmt = $pdo->prepare("
    SELECT s.*,
        (SELECT COUNT(*) FROM donation_schedule_bookings b WHERE b.schedule_id = s.id AND b.status = 'Booked') AS booked_count
    FROM donation_schedules s
    WHERE s.chapter_id = ?
    ORDER BY s.starts_at DESC
");
$scheduleStmt->execute([$chapterId]);
$schedules = $scheduleStmt->fetchAll();
$page_title = 'Donation Schedules';
include_once __DIR__ . '/../includes/header.php';
?>
<div style="padding:24px; flex:1;">
    <?php if ($message): ?><div role="status" style="padding:12px 16px; margin-bottom:16px; border-left:4px solid #16a34a; background:#f0fdf4; color:#166534;"><?php echo htmlspecialchars($message); ?></div><?php endif; ?>
    <?php if ($error): ?><div role="alert" style="padding:12px 16px; margin-bottom:16px; border-left:4px solid #dc2626; background:#fef2f2; color:#991b1b;"><?php echo htmlspecialchars($error); ?></div><?php endif; ?>

    <section style="padding:20px; margin-bottom:24px; background:#fff; border:1px solid #e2e8f0; border-radius:10px;">
        <h2 style="margin:0 0 6px; font-size:18px; color:#0f172a;">Create a donation drive</h2>
        <p style="margin:0 0 16px; color:#64748b; font-size:13px;">Registered donors receive an in-app notification and can reserve one slot each.</p>
        <form method="POST" style="display:grid; grid-template-columns:repeat(auto-fit,minmax(210px,1fr)); gap:14px; align-items:end;">
            <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($csrfToken, ENT_QUOTES, 'UTF-8'); ?>">
            <input type="hidden" name="action" value="create_schedule">
            <label style="font-size:12px; font-weight:700; color:#475569;">Drive title
                <input name="title" maxlength="150" required style="display:block; width:100%; margin-top:5px; padding:9px; border:1px solid #cbd5e1; border-radius:6px; box-sizing:border-box;">
            </label>
            <label style="font-size:12px; font-weight:700; color:#475569;">Venue
                <input name="venue" maxlength="255" required style="display:block; width:100%; margin-top:5px; padding:9px; border:1px solid #cbd5e1; border-radius:6px; box-sizing:border-box;">
            </label>
            <label style="font-size:12px; font-weight:700; color:#475569;">Starts
                <input type="datetime-local" name="starts_at" required style="display:block; width:100%; margin-top:5px; padding:9px; border:1px solid #cbd5e1; border-radius:6px; box-sizing:border-box;">
            </label>
            <label style="font-size:12px; font-weight:700; color:#475569;">Ends
                <input type="datetime-local" name="ends_at" required style="display:block; width:100%; margin-top:5px; padding:9px; border:1px solid #cbd5e1; border-radius:6px; box-sizing:border-box;">
            </label>
            <label style="font-size:12px; font-weight:700; color:#475569;">Donor capacity
                <input type="number" name="capacity" min="1" max="500" required style="display:block; width:100%; margin-top:5px; padding:9px; border:1px solid #cbd5e1; border-radius:6px; box-sizing:border-box;">
            </label>
            <label style="grid-column:1/-1; font-size:12px; font-weight:700; color:#475569;">Details (optional)
                <textarea name="description" maxlength="2000" rows="3" style="display:block; width:100%; margin-top:5px; padding:9px; border:1px solid #cbd5e1; border-radius:6px; box-sizing:border-box;"></textarea>
            </label>
            <button type="submit" style="justify-self:start; background:#8b0000; color:#fff; border:0; padding:10px 18px; border-radius:6px; font-weight:700; cursor:pointer;">Publish drive and notify donors</button>
        </form>
    </section>

    <h2 style="font-size:18px; color:#0f172a;">Chapter donation drives</h2>
    <?php if (!$schedules): ?>
        <p style="padding:24px; text-align:center; color:#64748b; background:#fff; border:1px solid #e2e8f0; border-radius:8px;">No donation drives have been scheduled.</p>
    <?php else: ?>
        <div style="display:grid; gap:12px;">
            <?php foreach ($schedules as $schedule): ?>
                <article style="padding:18px; background:#fff; border:1px solid #e2e8f0; border-radius:8px;">
                    <div style="display:flex; justify-content:space-between; gap:14px; flex-wrap:wrap;">
                        <div>
                            <h3 style="margin:0 0 5px; color:#0f172a;"><?php echo htmlspecialchars($schedule['title']); ?></h3>
                            <p style="margin:0; color:#64748b; font-size:13px;"><?php echo htmlspecialchars($schedule['venue']); ?> · <?php echo htmlspecialchars(date('M j, Y g:i A', strtotime($schedule['starts_at']))); ?>–<?php echo htmlspecialchars(date('g:i A', strtotime($schedule['ends_at']))); ?></p>
                            <?php if (!empty($schedule['description'])): ?><p style="margin:8px 0 0; color:#475569; font-size:13px;"><?php echo nl2br(htmlspecialchars($schedule['description'])); ?></p><?php endif; ?>
                        </div>
                        <div style="text-align:right;">
                            <strong><?php echo (int)$schedule['booked_count']; ?> / <?php echo (int)$schedule['capacity']; ?> booked</strong>
                            <div style="margin-top:5px; color:#64748b; font-size:12px;"><?php echo htmlspecialchars($schedule['status']); ?></div>
                            <?php if ($schedule['status'] === 'Scheduled'): ?>
                                <form method="POST" style="margin-top:10px;">
                                    <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($csrfToken, ENT_QUOTES, 'UTF-8'); ?>">
                                    <input type="hidden" name="action" value="cancel_schedule">
                                    <input type="hidden" name="schedule_id" value="<?php echo (int)$schedule['id']; ?>">
                                    <button type="submit" style="background:#fff; color:#b91c1c; border:1px solid #fecaca; padding:7px 11px; border-radius:5px; font-weight:700; cursor:pointer;">Cancel drive</button>
                                </form>
                            <?php endif; ?>
                        </div>
                    </div>
                </article>
            <?php endforeach; ?>
        </div>
    <?php endif; ?>
</div>
</main></div></body></html>
