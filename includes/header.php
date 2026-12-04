<?php
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

require_once __DIR__ . "/../config/db.php";
require_once __DIR__ . "/date_helpers.php";
require_once __DIR__ . "/critical_stock_helpers.php";

$page_title   = $page_title ?? "BloodSync Facility";
$session_user = htmlspecialchars($_SESSION['username'] ?? 'User');
$user_role    = $_SESSION['role'] ?? 'donor'; // 'chapter', 'hospital', or 'donor'

// FETCH PROFILE PICTURE FROM ROLE-SPECIFIC DATABASE TABLE IF NOT SET IN SESSION
if (!isset($_SESSION['profile_pic']) && !empty($_SESSION['username'])) {
    $table_map = [
        'chapter'  => 'chapters',
        'hospital' => 'hospitals',
        'donor'    => 'donors',
        'prc_admin' => 'prc_admins'
    ];
    $target_table = $table_map[$user_role] ?? 'donors';

    try {
        $avatar_stmt = $pdo->prepare("SELECT profile_pic FROM {$target_table} WHERE username = ?");
        $avatar_stmt->execute([$_SESSION['username']]);
        $_SESSION['profile_pic'] = $avatar_stmt->fetchColumn() ?: '';
    } catch (PDOException $e) {
        $_SESSION['profile_pic'] = '';
    }
}
$avatar_path = $_SESSION['profile_pic'] ?? '';

// Dynamic Path Resolution
// BUGFIX: the previous check (`file_exists` on a path relative to this file)
// always evaluated the same way no matter which script included header.php,
// so root-level pages (e.g. notifications.php) got an incorrect '../' prefix
// on every asset/link. Instead, compute the real depth of the calling script
// relative to the project root (the folder that contains this "includes/" dir).
$project_root = realpath(__DIR__ . '/..');
$caller_dir   = realpath(dirname($_SERVER['SCRIPT_FILENAME']));
$base_path    = './';
if ($project_root && $caller_dir) {
    $relative = ltrim(str_replace($project_root, '', $caller_dir), '\\/');
    $depth    = ($relative === '') ? 0 : (substr_count($relative, '/') + substr_count($relative, '\\') + 1);
    $base_path = $depth > 0 ? str_repeat('../', $depth) : './';
}
$avatar_relative_path = str_replace('\\', '/', ltrim((string)$avatar_path, '/\\'));
if (!preg_match('~^uploads/avatars/[A-Za-z0-9._-]+$~D', $avatar_relative_path)) {
    $avatar_relative_path = '';
}
$avatar_file_path = $avatar_relative_path !== ''
    ? dirname(__DIR__) . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $avatar_relative_path)
    : '';
$avatar_url = $avatar_relative_path !== '' ? $base_path . $avatar_relative_path : '';

// Determine correct home link based on user role
$home_link = $base_path . 'dashboards/donor.php'; // Default
if ($user_role === 'prc_admin') {
    $home_link = $base_path . 'dashboards/prc_admin.php';
} elseif ($user_role === 'chapter') {
    $home_link = $base_path . 'dashboards/guimaras.php';
} elseif ($user_role === 'hospital') {
    $home_link = $base_path . 'dashboards/hospital.php';
}

// Fetch unread notification count
// BUGFIX: use the raw session username (not the HTML-escaped $session_user)
// so the DB comparison always matches the stored value exactly.
$unread_count = 0;
try {
    $stmt = $pdo->prepare("
        SELECT COUNT(*) FROM notifications 
        WHERE (recipient_type = ? OR recipient_type = 'all')
          AND (recipient_username = ? OR recipient_username IS NULL)
          AND is_read = 0
    ");
    $stmt->execute([$user_role, $_SESSION['username'] ?? '']);
    $unread_count = (int)$stmt->fetchColumn();
} catch (PDOException $e) {
    $unread_count = 0;
}

// Show role-specific critical-stock status directly in the header.
$header_stock_status = null;
$header_chapter_stock_status = null;
try {
    bloodsync_ensure_critical_stock_schema($pdo);

    if ($user_role === 'hospital') {
        $hospital_stmt = $pdo->prepare("SELECT id FROM hospitals WHERE username = ? LIMIT 1");
        $hospital_stmt->execute([$_SESSION['username'] ?? '']);
        $header_hospital_id = (int)($hospital_stmt->fetchColumn() ?: 0);

        if ($header_hospital_id > 0) {
            bloodsync_reconcile_hospital_critical_stock($pdo, $header_hospital_id);
            $status_stmt = $pdo->prepare("
                SELECT COUNT(*)
                FROM critical_stock_alerts
                WHERE hospital_id = ? AND alert_status IN ('Active', 'Acknowledged')
            ");
            $status_stmt->execute([$header_hospital_id]);
            $header_stock_status = [
                'count' => (int)$status_stmt->fetchColumn(),
                'label' => 'critical stock condition',
                'link' => $base_path . 'dashboards/hospital_buffer_stock.php'
            ];
        }
    } elseif ($user_role === 'chapter') {
        $chapter_stmt = $pdo->prepare("SELECT id FROM chapters WHERE username = ? LIMIT 1");
        $chapter_stmt->execute([$_SESSION['username'] ?? '']);
        $header_chapter_id = (int)($chapter_stmt->fetchColumn() ?: 0);

        if ($header_chapter_id > 0) {
            $hospital_ids_stmt = $pdo->prepare("SELECT id FROM hospitals WHERE chapter_id = ?");
            $hospital_ids_stmt->execute([$header_chapter_id]);
            foreach (array_map('intval', $hospital_ids_stmt->fetchAll(PDO::FETCH_COLUMN)) as $header_hospital_id) {
                bloodsync_reconcile_hospital_critical_stock($pdo, $header_hospital_id);
            }

            $status_stmt = $pdo->prepare("
                SELECT COUNT(DISTINCT hospital_id)
                FROM critical_stock_alerts
                WHERE red_cross_chapter_id = ? AND alert_status IN ('Active', 'Acknowledged')
            ");
            $status_stmt->execute([$header_chapter_id]);
            $header_stock_status = [
                'count' => (int)$status_stmt->fetchColumn(),
                'label' => 'hospital',
                'suffix' => 'critical',
                'link' => $base_path . 'dashboards/critical_stock_alerts.php'
            ];

            try {
                $blood_types = ['A+', 'A-', 'B+', 'B-', 'AB+', 'AB-', 'O+', 'O-'];
                $blood_counts = array_fill_keys($blood_types, 0);
                $stock_stmt = $pdo->prepare("
                    SELECT blood_type, COUNT(*) AS total
                    FROM blood_units
                    WHERE chapter_id = ?
                      AND status = 'Available'
                      AND expiration_date IS NOT NULL
                      AND expiration_date >= CURDATE()
                    GROUP BY blood_type
                ");
                $stock_stmt->execute([$header_chapter_id]);
                foreach ($stock_stmt->fetchAll(PDO::FETCH_ASSOC) as $stock_row) {
                    if (array_key_exists($stock_row['blood_type'], $blood_counts)) {
                        $blood_counts[$stock_row['blood_type']] = (int)$stock_row['total'];
                    }
                }

                $header_chapter_stock_status = [
                    'count' => count(array_filter($blood_counts, function ($units) {
                        return $units < 10;
                    })),
                    'link' => $base_path . 'dashboards/guimaras.php#chapter-stock'
                ];
            } catch (PDOException $e) {
                error_log('Header chapter critical stock status failed: ' . $e->getMessage());
            }
        }
    }
} catch (Throwable $e) {
    error_log('Header critical stock status failed: ' . $e->getMessage());
    $header_stock_status = null;
}

// Role-aware sidebar labelling
$chapter_sidebar_name = ucfirst($_SESSION['username'] ?? 'Chapter') . ' Chapter';
if ($user_role === 'chapter') {
    try {
        $chapter_name_stmt = $pdo->prepare("SELECT chapter_name FROM chapters WHERE username = ? LIMIT 1");
        $chapter_name_stmt->execute([$_SESSION['username'] ?? '']);
        $chapter_sidebar_name = $chapter_name_stmt->fetchColumn() ?: $chapter_sidebar_name;
    } catch (PDOException $e) {
        // Keep the readable username-based label if the chapter lookup fails.
    }
}
$role_labels = [
    'chapter'  => $chapter_sidebar_name,
    'hospital' => 'Partner Hospital',
    'donor'    => 'Registered Donor',
    'prc_admin' => 'PRC Administrator'
];
$sidebar_role_label = $role_labels[$user_role] ?? 'BloodSync User';
?>

<!DOCTYPE html>
<html lang="en-US">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <script>
        window.bloodsyncFormatDate = function (value, includeTime) {
            var match = String(value || '').trim().match(/^(\d{4})-(\d{2})-(\d{2})(?:[ T](\d{2}):(\d{2})(?::\d{2})?)?/);
            if (!match) return value || '—';

            var formatted = match[2] + '/' + match[3] + '/' + match[1];
            if (includeTime && match[4]) {
                var hour = parseInt(match[4], 10);
                var meridiem = hour >= 12 ? 'PM' : 'AM';
                hour = hour % 12 || 12;
                formatted += ' ' + hour + ':' + match[5] + ' ' + meridiem;
            }
            return formatted;
        };
    </script>
    <title><?php echo htmlspecialchars($page_title); ?> - BloodSync Management System</title>
    <link rel="stylesheet" href="<?php echo $base_path; ?>assets/css/style.css">
</head>
<body style="background: #f1f5f9; font-family: -apple-system, BlinkMacSystemFont, 'Segoe UI', Roboto, sans-serif; margin: 0;">

<a class="skip-link" href="#main-content">Skip to main content</a>

<!-- ENTERPRISE TOP NAVIGATION HEADER -->
<header class="app-header" style="background: #ffffff; border-bottom: 2px solid #e2e8f0; position: sticky; top: 0; z-index: 1000; height: 65px;">
    <div class="header-container" style="display: flex; justify-content: space-between; align-items: center; width: 100%; max-width: 1440px; margin: 0 auto; padding: 12px 24px; height: 100%;">
        
        <!-- Left Group: Re-open Sidebar Toggle + Brand Identity -->
        <div style="display: flex; align-items: center; gap: 16px;">
            <!-- TOGGLE BUTTON TO RE-OPEN LEFT SIDEBAR IF CLOSED -->
            <button id="openSidebarBtn" type="button" onclick="toggleSidebar()" aria-label="Open navigation menu" aria-controls="leftSidebar" aria-expanded="false" style="display: none; background: #f8fafc; border: 1px solid #cbd5e1; padding: 8px 12px; border-radius: 6px; cursor: pointer; align-items: center; gap: 8px; color: #1e293b; font-weight: 700; font-size: 12px;">
                <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><line x1="3" y1="12" x2="21" y2="12"></line><line x1="3" y1="6" x2="21" y2="6"></line><line x1="3" y1="18" x2="21" y2="18"></line></svg>
            </button>

            <!-- Brand & System Identity -->
            <div class="brand-group" style="display: flex; align-items: center; gap: 12px;">
                <a href="<?php echo $home_link; ?>" class="brand-link" style="display: flex; align-items: center; gap: 12px; text-decoration: none;">
                    <img src="<?php echo $base_path; ?>assets/images/logo.png" alt="" class="brand-logo" style="height: 38px; width: auto;">
                    <div class="brand-text">
                        <span class="brand-title" style="display: block; font-size: 18px; font-weight: 800; color: #8b0000; letter-spacing: -0.3px;">BloodSync</span>
                        <span class="brand-sub" style="display: block; font-size: 11px; color: #64748b; font-weight: 600; text-transform: uppercase; letter-spacing: 0.5px;">Blood Inventory Network</span>
                    </div>
                </a>
            </div>
        </div>

        <!-- Right Group: Navigation & Profile Center -->
        <div class="header-right" style="display: flex; align-items: center; gap: 16px;">
            <?php if ($header_stock_status): ?>
                <?php
                    $header_stock_is_critical = $header_stock_status['count'] > 0;
                    if (!$header_stock_is_critical) {
                        $header_stock_text = 'No critical stock';
                    } elseif (($header_stock_status['suffix'] ?? '') === 'critical') {
                        $header_stock_text = $header_stock_status['count'] . ' ' . $header_stock_status['label']
                            . ($header_stock_status['count'] === 1 ? '' : 's') . ' critical';
                    } else {
                        $header_stock_text = $header_stock_status['count'] . ' ' . $header_stock_status['label']
                            . ($header_stock_status['count'] === 1 ? '' : 's');
                    }
                ?>
                <a href="<?php echo htmlspecialchars($header_stock_status['link']); ?>"
                   aria-label="<?php echo htmlspecialchars($header_stock_text); ?>"
                   title="View critical stock status"
                   style="display:flex; align-items:center; gap:7px; min-height:32px; padding:6px 10px; border-radius:999px; text-decoration:none; border:1px solid <?php echo $header_stock_is_critical ? '#fecaca' : '#bbf7d0'; ?>; background:<?php echo $header_stock_is_critical ? '#fef2f2' : '#f0fdf4'; ?>; color:<?php echo $header_stock_is_critical ? '#991b1b' : '#166534'; ?>; font-size:11px; font-weight:800; white-space:nowrap;">
                    <?php if ($user_role === 'chapter'): ?>
                        <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                            <path d="M3 21h18"></path>
                            <path d="M5 21V7l8-4v18"></path>
                            <path d="M19 21V11l-6-4"></path>
                            <path d="M9 9v.01M9 12v.01M9 15v.01M14 12v.01M14 15v.01"></path>
                        </svg>
                    <?php else: ?>
                        <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" aria-hidden="true">
                            <path d="M12 3 2 21h20L12 3Z"></path>
                            <path d="M12 9v4"></path>
                            <path d="M12 17h.01"></path>
                        </svg>
                    <?php endif; ?>
                    <?php echo htmlspecialchars($header_stock_text); ?>
                </a>
            <?php endif; ?>
            <?php if ($header_chapter_stock_status): ?>
                <?php
                    $header_chapter_stock_is_critical = $header_chapter_stock_status['count'] > 0;
                    $header_chapter_stock_text = $header_chapter_stock_is_critical
                        ? $header_chapter_stock_status['count'] . ' blood type' . ($header_chapter_stock_status['count'] === 1 ? '' : 's') . ' critical'
                        : 'No critical chapter stock';
                ?>
                <a href="<?php echo htmlspecialchars($header_chapter_stock_status['link']); ?>"
                   aria-label="<?php echo htmlspecialchars($header_chapter_stock_text); ?>"
                   title="View chapter critical stock level"
                   style="display:flex; align-items:center; gap:7px; min-height:32px; padding:6px 10px; border-radius:999px; text-decoration:none; border:1px solid <?php echo $header_chapter_stock_is_critical ? '#fecaca' : '#bbf7d0'; ?>; background:<?php echo $header_chapter_stock_is_critical ? '#fef2f2' : '#f0fdf4'; ?>; color:<?php echo $header_chapter_stock_is_critical ? '#991b1b' : '#166534'; ?>; font-size:11px; font-weight:800; white-space:nowrap;">
                    <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                        <path d="M12 3.5s-6.5 7.2-6.5 11.2a6.5 6.5 0 0 0 13 0C18.5 10.7 12 3.5 12 3.5Z"></path>
                        <path d="M9 15.5a3.2 3.2 0 0 0 3.2 3.2"></path>
                    </svg>
                    <?php echo htmlspecialchars($header_chapter_stock_text); ?>
                </a>
            <?php endif; ?>

            <!-- NOTIFICATION BUTTON -->
            <div class="notification-container" style="position: relative;">
                <a href="<?php echo $base_path; ?>notifications.php" class="notification-btn" aria-label="Notifications<?php echo $unread_count > 0 ? ', ' . $unread_count . ' unread' : ''; ?>" style="color: #475569; display: flex; align-items: center; padding: 6px;">
                    <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                        <path d="M18 8A6 6 0 0 0 6 8c0 7-3 9-3 9h18s-3-2-3-9"></path>
                        <path d="M13.73 21a2 2 0 0 1-3.46 0"></path>
                    </svg>
                    <?php if ($unread_count > 0): ?>
                        <span class="notification-badge" aria-hidden="true" style="position: absolute; top: 0; right: 0; background: #dc2626; color: #fff; font-size: 10px; font-weight: bold; padding: 2px 5px; border-radius: 10px;"><?php echo $unread_count > 99 ? '99+' : $unread_count; ?></span>
                    <?php endif; ?>
                </a>
            </div>

            <div class="divider" style="height: 24px; width: 1px; background: #cbd5e1;"></div>

            <!-- Logged-in User Profile Dropdown -->
            <div class="user-menu-container" style="position: relative;">
                <button class="user-profile-btn" type="button" onclick="toggleMenu()" id="userMenuBtn" aria-label="Account options for <?php echo $session_user; ?>" aria-controls="navDropdown" aria-expanded="false" style="background: none; border: none; cursor: pointer; display: flex; align-items: center; gap: 8px;">
                    
                    <!-- DYNAMIC PROFILE AVATAR DISPLAY -->
                    <div class="avatar-circle" style="width: 32px; height: 32px; background: #8b0000; color: #fff; border-radius: 50%; display: flex; align-items: center; justify-content: center; font-weight: bold; font-size: 13px; overflow: hidden; border: 1px solid #cbd5e1;">
                        <?php if ($avatar_file_path !== '' && is_file($avatar_file_path)): ?>
                            <img src="<?php echo htmlspecialchars($avatar_url, ENT_QUOTES, 'UTF-8'); ?>" alt="" style="width: 100%; height: 100%; object-fit: cover;">
                        <?php else: ?>
                            <?php echo strtoupper(substr($session_user, 0, 1)); ?>
                        <?php endif; ?>
                    </div>

                    <div class="user-info" style="text-align: left;">
                        <span class="user-name" style="display: block; font-size: 12px; font-weight: 700; color: #1e293b;"><?php echo $session_user; ?></span>
                        <span class="user-status" style="display: block; font-size: 10px; color: #16a34a; font-weight: 600;"><span class="status-dot" style="display: inline-block; width: 6px; height: 6px; background: #16a34a; border-radius: 50%; margin-right: 3px;"></span> Active</span>
                    </div>
                    <svg class="chevron-icon" width="12" height="12" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><path d="M6 9l6 6 6-6"/></svg>
                </button>

                <!-- FORMALIZED USER DROPDOWN MENU -->
                <div class="dropdown-menu" id="navDropdown" style="display: none; position: absolute; right: 0; top: 45px; background: #fff; border: 1px solid #e2e8f0; border-radius: 8px; box-shadow: 0 4px 12px rgba(0,0,0,0.1); width: 220px; padding: 8px 0; z-index: 1001;">
                    <div class="dropdown-header" style="padding: 8px 16px; font-size: 11px; color: #64748b; border-bottom: 1px solid #f1f5f9; text-transform: uppercase; font-weight: 700; letter-spacing: 0.5px;">
                        Signed in as <span style="color: #0f172a; text-transform: none; font-weight: 800; display: block; font-size: 12px;"><?php echo $session_user; ?></span>
                    </div>
                    <a href="<?php echo $home_link; ?>" style="display: flex; align-items: center; gap: 8px; padding: 10px 16px; font-size: 13px; color: #334155; text-decoration: none; font-weight: 500;">
                        <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M3 9l9-7 9 7v11a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2z"></path></svg>
                        Dashboard Overview
                    </a>
                    <a href="<?php echo $base_path; ?>notifications.php" style="display: flex; align-items: center; gap: 8px; padding: 10px 16px; font-size: 13px; color: #334155; text-decoration: none; font-weight: 500;">
                        <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M18 8A6 6 0 0 0 6 8c0 7-3 9-3 9h18s-3-2-3-9"></path></svg>
                        Notifications <?php echo $unread_count > 0 ? "($unread_count)" : ''; ?>
                    </a>
                    
                    <!-- FORMALIZED PROFILE SETTINGS ACTION ITEM -->
                    <a href="<?php echo $base_path; ?>profile/profile_settings.php" style="display: flex; align-items: center; gap: 8px; padding: 10px 16px; font-size: 13px; color: #334155; text-decoration: none; font-weight: 500;">
                        <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                            <circle cx="12" cy="12" r="3"></circle>
                            <path d="M19.4 15a1.65 1.65 0 0 0 .33 1.82l.06.06a2 2 0 0 1 0 2.83 2 2 0 0 1-2.83 0l-.06-.06a1.65 1.65 0 0 0-1.82-.33 1.65 1.65 0 0 0-1 1.51V21a2 2 0 0 1-2 2 2 2 0 0 1-2-2v-.09A1.65 1.65 0 0 0 9 19.4a1.65 1.65 0 0 0-1.82.33l-.06.06a2 2 0 0 1-2.83 0 2 2 0 0 1 0-2.83l.06-.06a1.65 1.65 0 0 0 .33-1.82 1.65 1.65 0 0 0-1.51-1H3a2 2 0 0 1-2-2 2 2 0 0 1 2-2h.09A1.65 1.65 0 0 0 4.6 9a1.65 1.65 0 0 0-.33-1.82l-.06-.06a2 2 0 0 1 0-2.83 2 2 0 0 1 2.83 0l.06.06a1.65 1.65 0 0 0 1.82.33H9a1.65 1.65 0 0 0 1-1.51V3a2 2 0 0 1 2-2 2 2 0 0 1 2 2v.09a1.65 1.65 0 0 0 1 1.51 1.65 1.65 0 0 0 1.82-.33l.06-.06a2 2 0 0 1 2.83 0 2 2 0 0 1 0 2.83l-.06.06a1.65 1.65 0 0 0-.33 1.82V9a1.65 1.65 0 0 0 1.51 1H21a2 2 0 0 1 2 2 2 2 0 0 1-2 2h-.09a1.65 1.65 0 0 0-1.51 1z"></path>
                        </svg>
                        Settings
                    </a>

                    <div style="height: 1px; background: #f1f5f9; margin: 4px 0;"></div>
                    <button type="button" onclick="window.location.href='<?php echo $base_path; ?>logout.php';" style="display: flex; align-items: center; gap: 8px; width: 100%; border: none; background: none; text-align: left; padding: 10px 16px; font-size: 13px; color: #dc2626; font-weight: 600; cursor: pointer;">
                        <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M9 21H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h4"></path><polyline points="16 17 21 12 16 7"></polyline><line x1="21" y1="12" x2="9" y2="12"></line></svg>
                        Sign Out
                    </button>
                </div>
            </div>
        </div>
    </div>
</header>

<!-- MAIN PAGE LAYOUT CONTAINING SIDEBAR & DASHBOARD IN SIDE-BY-SIDE FLEX -->
<div class="page-body-container" style="display: flex; min-height: calc(100vh - 65px); width: 100%; align-items: flex-start;">

    <!-- INTEGRATED FIXED-HEIGHT LEFT SIDEBAR COLUMN -->
    <aside id="leftSidebar" aria-label="Site navigation" style="width: 240px; flex-shrink: 0; background: #ffffff; border-right: 1px solid #e2e8f0; display: flex; flex-direction: column; position: sticky; top: 65px; height: calc(100vh - 65px); transition: margin-left 0.3s ease, width 0.3s ease;">
        
        <!-- Sidebar Header with Close Button -->
        <div style="padding: 18px 20px; border-bottom: 1px solid #e2e8f0; display: flex; justify-content: space-between; align-items: center; background: #f8fafc; flex-shrink: 0;">
            <div>
                <h3 style="margin: 0; font-size: 13px; font-weight: 800; color: #8b0000; text-transform: uppercase; letter-spacing: 0.5px;">Navigation</h3>
                <span style="font-size: 11px; color: #64748b; font-weight: 600;"><?php echo htmlspecialchars($sidebar_role_label); ?></span>
            </div>
            <!-- CLOSE BUTTON -->
            <button id="closeSidebarBtn" type="button" onclick="closeSidebar()" aria-label="Close navigation menu" aria-controls="leftSidebar" aria-expanded="true" style="background: #ffffff; border: 1px solid #cbd5e1; border-radius: 4px; padding: 4px 8px; font-size: 11px; font-weight: 700; cursor: pointer; color: #475569; display: flex; align-items: center; gap: 4px;">
                <span>Close</span> &times;
            </button>
        </div>

        <!-- Sidebar Links -->
        <!-- BUGFIX: this menu used to be hard-coded to the chapter-admin
             link set for every role. Hospitals and donors saw (and could
             click through to 404s on) chapter-only management pages.
             The menu is now built per $user_role. -->
        <?php
            $current_page = basename($_SERVER['SCRIPT_FILENAME']);
            $nav_item_style = 'display: flex; align-items: center; gap: 12px; padding: 10px 12px; text-decoration: none; color: #1e293b; font-size: 13px; font-weight: 600; border-radius: 6px; border: 1px solid #f1f5f9; background: #ffffff;';
            $nav_item_active_style = 'display: flex; align-items: center; gap: 12px; padding: 10px 12px; text-decoration: none; color: #8b0000; font-size: 13px; font-weight: 700; border-radius: 6px; border: 1px solid #fca5a5; background: #fef2f2; box-shadow: inset 0 0 0 1px #fecaca;';
            $is_active_nav = function ($target_page) use ($current_page) {
                return basename($target_page) === $current_page;
            };
        ?>
        <nav aria-label="Main navigation" style="padding: 16px 12px; display: flex; flex-direction: column; gap: 8px; flex: 1; overflow-y: auto;">

            <a href="<?php echo $home_link; ?>" style="<?php echo $is_active_nav($home_link) ? $nav_item_active_style : $nav_item_style; ?>">
                <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="#8b0000" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                    <path d="M3 9l9-7 9 7v11a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2z"></path>
                    <polyline points="9 22 9 12 15 12 15 22"></polyline>
                </svg>
                Dashboard
            </a>

            <?php if ($user_role === 'prc_admin'): ?>
                <a href="<?php echo $base_path; ?>dashboards/prc_admin.php" style="<?php echo $is_active_nav($base_path . 'dashboards/prc_admin.php') ? $nav_item_active_style : $nav_item_style; ?>">
                    <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="#8b0000" stroke-width="2"><circle cx="12" cy="7" r="4"></circle><path d="M5 21v-2a7 7 0 0 1 14 0v2"></path></svg>
                    Manage Chapters
                </a>

            <?php elseif ($user_role === 'chapter'): ?>

                <a href="<?php echo $base_path; ?>dashboards/manage_inventory.php" style="<?php echo $is_active_nav($base_path . 'dashboards/manage_inventory.php') ? $nav_item_active_style : $nav_item_style; ?>">
                    <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="#8b0000" stroke-width="2"><path d="M21 16V8a2 2 0 0 0-1-1.73l-7-4a2 2 0 0 0-2 0l-7 4A2 2 0 0 0 3 8v8a2 2 0 0 0 1 1.73l7 4a2 2 0 0 0 2 0l7-4A2 2 0 0 0 21 16z"></path></svg>
                    Manage Inventory
                </a>

                <a href="<?php echo $base_path; ?>dashboards/inventory_analytics.php" style="<?php echo $is_active_nav($base_path . 'dashboards/inventory_analytics.php') ? $nav_item_active_style : $nav_item_style; ?>">
                    <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="#8b0000" stroke-width="2"><line x1="18" y1="20" x2="18" y2="10"></line><line x1="12" y1="20" x2="12" y2="4"></line><line x1="6" y1="20" x2="6" y2="14"></line></svg>
                    Inventory Analytics
                </a>

                <a href="<?php echo $base_path; ?>dashboards/generate_reports.php" style="<?php echo $is_active_nav($base_path . 'dashboards/generate_reports.php') ? $nav_item_active_style : $nav_item_style; ?>">
                    <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="#8b0000" stroke-width="2"><path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8z"></path><polyline points="14 2 14 8 20 8"></polyline><line x1="16" y1="13" x2="8" y2="13"></line><line x1="16" y1="17" x2="8" y2="17"></line></svg>
                    Generate Reports
                </a>

                <a href="<?php echo $base_path; ?>dashboards/manage_requests.php" style="<?php echo $is_active_nav($base_path . 'dashboards/manage_requests.php') ? $nav_item_active_style : $nav_item_style; ?>">
                    <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="#8b0000" stroke-width="2"><polyline points="22 12 18 12 15 21 9 3 6 12 2 12"></polyline></svg>
                    Manage Requests
                </a>

                <a href="<?php echo $base_path; ?>dashboards/critical_stock_alerts.php" style="<?php echo $is_active_nav($base_path . 'dashboards/critical_stock_alerts.php') ? $nav_item_active_style : $nav_item_style; ?>">
                    <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="#8b0000" stroke-width="2"><path d="M12 3 2 21h20L12 3Z"></path><path d="M12 9v4"></path><path d="M12 17h.01"></path></svg>
                    Critical Stock Alerts
                </a>

                <a href="<?php echo $base_path; ?>dashboards/manage_donors.php" style="<?php echo $is_active_nav($base_path . 'dashboards/manage_donors.php') ? $nav_item_active_style : $nav_item_style; ?>">
                    <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="#8b0000" stroke-width="2"><path d="M17 21v-2a4 4 0 0 0-4-4H5a4 4 0 0 0-4 4v2"></path><circle cx="9" cy="7" r="4"></circle></svg>
                    Manage Donors
                </a>

                <a href="<?php echo $base_path; ?>dashboards/donation_schedules.php" style="<?php echo $is_active_nav($base_path . 'dashboards/donation_schedules.php') ? $nav_item_active_style : $nav_item_style; ?>">
                    <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="#8b0000" stroke-width="2"><rect x="3" y="4" width="18" height="17" rx="2"></rect><path d="M16 2v4M8 2v4M3 10h18"></path></svg>
                    Donation Schedules
                </a>

                <a href="<?php echo $base_path; ?>dashboards/donation_approvals.php" style="<?php echo $is_active_nav($base_path . 'dashboards/donation_approvals.php') ? $nav_item_active_style : $nav_item_style; ?>">
                    <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="#8b0000" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M9 12l2 2 4-4"></path><circle cx="12" cy="12" r="9"></circle></svg>
                    Donation Records
                </a>

                <a href="<?php echo $base_path; ?>dashboards/register_hospital.php" style="<?php echo $is_active_nav($base_path . 'dashboards/register_hospital.php') ? $nav_item_active_style : $nav_item_style; ?>">
                    <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="#8b0000" stroke-width="2"><path d="M3 21h18"></path><path d="M5 21V5a2 2 0 0 1 2-2h10a2 2 0 0 1 2 2v16"></path></svg>
                    Hospital Networks
                </a>
                
                <a href="<?php echo $base_path; ?>dashboards/chapter_requests.php" style="<?php echo $is_active_nav($base_path . 'dashboards/chapter_requests.php') ? $nav_item_active_style : $nav_item_style; ?>">
                    <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="#8b0000" stroke-width="2"><path d="M17 3a2.85 2.83 0 1 1 4 4L7.5 20.5 2 22l1.5-5.5Z"></path></svg>
                    Inter-Chapter Requests
                </a>

            <?php elseif ($user_role === 'hospital'): ?>

                <a href="<?php echo $base_path; ?>dashboards/manage_requests.php" style="<?php echo $is_active_nav($base_path . 'dashboards/manage_requests.php') ? $nav_item_active_style : $nav_item_style; ?>">
                    <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="#8b0000" stroke-width="2"><polyline points="22 12 18 12 15 21 9 3 6 12 2 12"></polyline></svg>
                    Request Blood Units
                </a>

                <a href="<?php echo $base_path; ?>dashboards/hospital_inventory.php" style="<?php echo $is_active_nav($base_path . 'dashboards/hospital_inventory.php') ? $nav_item_active_style : $nav_item_style; ?>">
                    <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="#8b0000" stroke-width="2"><line x1="18" y1="20" x2="18" y2="10"></line><line x1="12" y1="20" x2="12" y2="4"></line><line x1="6" y1="20" x2="6" y2="14"></line></svg>
                    Blood Availability
                </a>

                <a href="<?php echo $base_path; ?>dashboards/hospital_buffer_stock.php" style="<?php echo $is_active_nav($base_path . 'dashboards/hospital_buffer_stock.php') ? $nav_item_active_style : $nav_item_style; ?>">
                    <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="#8b0000" stroke-width="2"><path d="M12 3v18"></path><path d="M3 12h18"></path><circle cx="12" cy="12" r="9"></circle></svg>
                    Buffer Stock
                </a>

                <a href="<?php echo $base_path; ?>dashboards/generate_reports.php" style="<?php echo $is_active_nav($base_path . 'dashboards/generate_reports.php') ? $nav_item_active_style : $nav_item_style; ?>">
                    <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="#8b0000" stroke-width="2"><path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8z"></path><polyline points="14 2 14 8 20 8"></polyline><line x1="16" y1="13" x2="8" y2="13"></line><line x1="16" y1="17" x2="8" y2="17"></line></svg>
                    Transfusion Reports
                </a>

            <?php endif; ?>

        </nav>    

        <div style="padding: 16px; border-top: 1px solid #e2e8f0; background: #f8fafc; text-align: center; flex-shrink: 0;">
            <span style="font-size: 11px; color: #94a3b8; font-weight: 600;">BloodSync v2.4 Active</span>
        </div>
    </aside>

    <!-- RIGHT MAIN CONTENT WRAPPER -->
    <main id="main-content" tabindex="-1" style="flex: 1; display: flex; flex-direction: column; min-width: 0;">
        
        <!-- BREADCRUMB & FACILITY BAR -->
        <div class="page-title-bar" style="background: #f8fafc; border-bottom: 1px solid #e2e8f0; padding: 16px 24px;">
            <nav class="breadcrumb" aria-label="Breadcrumb" style="font-size: 12px; color: #64748b; margin-bottom: 4px;">
                <a href="<?php echo $home_link; ?>" style="color: inherit; text-decoration: none;">Portal</a> / <span class="active" aria-current="page" style="color: #8b0000; font-weight: 600;"><?php echo htmlspecialchars($page_title); ?></span>
            </nav>
            <h1 class="facility-heading" style="font-size: 20px; font-weight: 800; color: #0f172a; margin: 0;"><?php echo htmlspecialchars($page_title); ?></h1>
        </div>

<script>
    function toggleMenu() {
        const dropdown = document.getElementById('navDropdown');
        const button = document.getElementById('userMenuBtn');
        const isOpen = dropdown.style.display !== 'block';
        dropdown.style.display = isOpen ? 'block' : 'none';
        button.setAttribute('aria-expanded', String(isOpen));
    }

    function toggleSidebar() {
        const sidebar = document.getElementById('leftSidebar');
        setSidebarState(sidebar.classList.contains('sidebar-hidden') || !sidebar.classList.contains('sidebar-open'));
    }

    function closeSidebar() {
        setSidebarState(false);
    }

    function setSidebarState(isOpen) {
        const sidebar = document.getElementById('leftSidebar');
        const openBtn = document.getElementById('openSidebarBtn');
        const closeBtn = document.getElementById('closeSidebarBtn');
        sidebar.classList.toggle('sidebar-open', isOpen);
        sidebar.classList.toggle('sidebar-hidden', !isOpen);
        openBtn.style.setProperty('display', isOpen ? 'none' : 'inline-flex', 'important');
        openBtn.setAttribute('aria-expanded', String(isOpen));
        closeBtn.setAttribute('aria-expanded', String(isOpen));
        if (isOpen) {
            const firstLink = sidebar.querySelector('nav a');
            if (firstLink) firstLink.focus();
        } else {
            openBtn.focus();
        }
    }

    document.addEventListener('click', function(event) {
        if (!event.target.closest('.user-menu-container')) {
            const dropdown = document.getElementById('navDropdown');
            const button = document.getElementById('userMenuBtn');
            if (dropdown && dropdown.style.display === 'block') {
                dropdown.style.display = 'none';
                button.setAttribute('aria-expanded', 'false');
            }
        }
    });

    document.addEventListener('keydown', function(event) {
        if (event.key === 'Escape') {
            const dropdown = document.getElementById('navDropdown');
            const button = document.getElementById('userMenuBtn');
            if (dropdown.style.display === 'block') {
                dropdown.style.display = 'none';
                button.setAttribute('aria-expanded', 'false');
                button.focus();
            }
        }
    });
</script>
