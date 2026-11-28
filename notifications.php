<?php
session_start();

if (!isset($_SESSION['username'])) {
    header("Location: index.php");
    exit();
}

require_once "config/db.php";

$username   = $_SESSION['username'];
$user_role  = $_SESSION['role'] ?? 'donor';
$page_title = "Notifications";

// Set Home Page destination based on user role
$dashboard_url = "dashboards/donor.php";
if ($user_role === 'chapter') {
    $dashboard_url = strtolower($username) === 'guimaras' ? "dashboards/guimaras.php" : "dashboards/iloilo.php";
} elseif ($user_role === 'hospital') {
    $dashboard_url = "dashboards/hospital.php";
}

$recipient_username = $username;

// Mark a clicked notification as read, then open its related workflow.
$notification_id = filter_input(INPUT_GET, 'notification_id', FILTER_VALIDATE_INT);
if ($notification_id) {
    $notification_stmt = $pdo->prepare("SELECT id, title FROM notifications WHERE id = ? AND (recipient_type = ? OR recipient_type = 'all') AND (recipient_username = ? OR recipient_username IS NULL) LIMIT 1");
    $notification_stmt->execute([$notification_id, $user_role, $recipient_username]);
    $notification = $notification_stmt->fetch();

    if ($notification) {
        $pdo->prepare("UPDATE notifications SET is_read = 1 WHERE id = ?")->execute([$notification_id]);

        $notification_url = $dashboard_url;
        if (in_array($notification['title'], [
            'Inter-Chapter Blood Request',
            'Inter-Chapter Request Approved',
            'Inter-Chapter Request Rejected',
            'Inter-Chapter Blood Shipped',
            'Inter-Chapter Blood Received'
        ], true)) {
            $notification_url = 'dashboards/chapter_requests.php';
        } elseif ($user_role === 'chapter' && $notification['title'] === 'Critical Stock Alert') {
            $notification_url = 'dashboards/critical_stock_alerts.php';
        } elseif ($user_role === 'hospital') {
            $notification_url = 'dashboards/manage_requests.php';
        }

        header('Location: ' . $notification_url);
        exit();
    }
}

// Mark All as Read
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['mark_all_read'])) {
    $mark_stmt =$pdo->prepare("
        UPDATE notifications 
        SET is_read = 1 
        WHERE (recipient_type = ? OR recipient_type = 'all')
            AND (recipient_username = ? OR recipient_username IS NULL)
    ");
        $mark_stmt->execute([$user_role, $recipient_username]);
    header("Location: notifications.php");
    exit();
}

// Fetch user role-specific notifications
$stmt =$pdo->prepare("
    SELECT * FROM notifications 
    WHERE (recipient_type = ? OR recipient_type = 'all')
            AND (recipient_username = ? OR recipient_username IS NULL)
    ORDER BY created_at DESC
");
$stmt->execute([$user_role, $recipient_username]);
$notifications = $stmt->fetchAll();

// BUGFIX: this page used to render its own <!DOCTYPE html><html><body> after
// header.php had already rendered the full document shell, nav, and sidebar,
// producing invalid nested markup and a broken layout.
include_once "includes/header.php";
?>

<div class="admin-wrapper" style="max-width: 900px; margin: 30px auto; padding: 0 20px;">

    <!-- BACK TO HOME NAVIGATION BAR -->
    <div style="margin-bottom: 20px;">
        <a href="<?php echo $dashboard_url; ?>" style="display: inline-flex; align-items: center; gap: 6px; text-decoration: none; color: #8b0000; font-weight: 700; font-size: 14px; background: #fff; padding: 8px 16px; border-radius: 6px; border: 1px solid #e2e8f0; box-shadow: 0 1px 2px rgba(0,0,0,0.05);">
            ← Back to Home
        </a>
    </div>

    <div style="display: flex; justify-content: space-between; align-items: center; margin-bottom: 20px;">
        <div>
            <h2 style="color: #1e293b; margin: 0;">Your Notifications</h2>
            <p style="color: #64748b; font-size: 13px; margin: 4px 0 0 0;">
                Role: <strong style="text-transform: capitalize; color: #8b0000;"><?php echo htmlspecialchars($user_role); ?> Portal</strong>
            </p>
        </div>

        <?php if (!empty($notifications)): ?>
            <form method="POST">
                <button type="submit" name="mark_all_read" style="background: transparent; border: 1px solid #cbd5e1; padding: 6px 14px; border-radius: 6px; color: #475569; font-size: 12px; font-weight: 600; cursor: pointer;">
                    Mark All as Read
                </button>
            </form>
        <?php endif; ?>
    </div>

    <?php if (empty($notifications)): ?>
        <div class="card" style="text-align: center; padding: 40px; color: #64748b;">
            <p style="margin: 0; font-size: 15px;">No notifications found for your account.</p>
        </div>
    <?php else: ?>
        <?php foreach ($notifications as $note): ?>
            <div class="notification-card type-<?php echo htmlspecialchars($note['type']); ?> <?php echo $note['is_read'] ? '' : 'unread'; ?>">
                <a href="notifications.php?notification_id=<?php echo (int)$note['id']; ?>" style="display: block; flex: 1; color: inherit; text-decoration: none;">
                    <div class="notification-title">
                        <?php echo htmlspecialchars($note['title']); ?>
                        <?php if (!$note['is_read']): ?>
                            <span style="font-size: 10px; background-color: #ef4444; color: white; padding: 2px 6px; border-radius: 10px; margin-left: 6px; vertical-align: middle;">NEW</span>
                        <?php endif; ?>
                    </div>
                    <div class="notification-message"><?php echo htmlspecialchars($note['message']); ?></div>
                    <div class="notification-time"><?php echo htmlspecialchars(bloodsync_format_date($note['created_at'], true)); ?></div>
                </a>
            </div>
        <?php endforeach; ?>
    <?php endif; ?>

</div>

</main> <!-- Close Main Container opened in header.php -->
</div> <!-- Close Body Wrapper Container opened in header.php -->

</body>
</html>
