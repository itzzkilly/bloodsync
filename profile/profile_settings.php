<?php
session_start();

if (!isset($_SESSION['username'])) {
    header("Location: ../index.php");
    exit();
}

require_once "../config/db.php";

$username   = $_SESSION['username'];
$user_role  = $_SESSION['role'] ?? 'donor';
$page_title = "Account Profile & Settings";
$success_msg = '';
$error_msg = '';
$serial_template = '';
$serial_format_token = '';
$component_shelf_life_days = [];

if ($user_role === 'chapter') {
    require_once "../includes/blood_unit_helpers.php";
    require_once "../includes/blood_request_helpers.php";
    if (empty($_SESSION['serial_format_token'])) {
        $_SESSION['serial_format_token'] = bin2hex(random_bytes(32));
    }
    $serial_format_token = $_SESSION['serial_format_token'];

    try {
        bloodsync_ensure_serial_number_schema($pdo);
        $serial_template = bloodsync_get_serial_template($pdo, $username);
        $component_shelf_life_days = bloodsync_get_chapter_component_shelf_life_days($pdo, $username);

        $settings_action = $_POST['action'] ?? '';
        if ($_SERVER['REQUEST_METHOD'] === 'POST' && in_array($settings_action, ['save_serial_format', 'save_component_shelf_life'], true)) {
            $submitted_token = $_POST['csrf_token'] ?? '';
            if (!is_string($submitted_token) || !hash_equals($serial_format_token, $submitted_token)) {
                throw new InvalidArgumentException('Your session validation failed. Please reload the page and try again.');
            }
            if ($settings_action === 'save_serial_format') {
                $serial_template = bloodsync_save_serial_template($pdo, $username, $_POST['serial_template'] ?? '');
                $success_msg = 'Serial number format saved.';
            } else {
                $component_shelf_life_days = bloodsync_save_chapter_component_shelf_life_days(
                    $pdo,
                    $username,
                    $_POST['shelf_life_days'] ?? null
                );
                $success_msg = 'Component expiry settings saved. They will be used for new blood units.';
            }
        }
    } catch (InvalidArgumentException $e) {
        if (isset($_POST['serial_template']) && is_string($_POST['serial_template'])) {
            $serial_template = $_POST['serial_template'];
        }
        $error_msg = $e->getMessage();
    } catch (PDOException $e) {
        $error_msg = 'Database error: ' . $e->getMessage();
    } catch (RuntimeException $e) {
        $error_msg = $e->getMessage();
    }
}

// Dynamic role to table mapping
$table_map = [
    'chapter'  => 'chapters',
    'hospital' => 'hospitals',
    'donor'    => 'donors',
    'prc_admin' => 'prc_admins'
];
$target_table = $table_map[$user_role] ?? 'donors';

// FETCH USER DATA FROM DATABASE
// BUGFIX: this used to also query a "facilities" table keyed on a
// "facility_id" column, neither of which exist in the actual database
// schema (hospitals are self-contained rows with hospital_name/location).
// That dead lookup never ran (the guard was always false) but referenced a
// table that isn't part of the system, so it has been removed.
$user_data = [];

try {
    $stmt = $pdo->prepare("SELECT * FROM {$target_table} WHERE username = ?");
    $stmt->execute([$username]);
    $user_data = $stmt->fetch() ?: [];
} catch (PDOException $e) {
    $error_msg = "Database error: " . $e->getMessage();
}

// Fallback session avatar if path is missing in database query
if (empty($user_data['profile_pic']) && isset($_SESSION['profile_pic'])) {
    $user_data['profile_pic'] = $_SESSION['profile_pic'];
}

// BUGFIX: removed the duplicate <!DOCTYPE html><html><head><body> block
// that used to follow this include — header.php already renders the full
// document shell, top nav, and sidebar, and leaves <main> open for content.
include_once "../includes/header.php";
?>

<div style="max-width: 850px; margin: 30px auto; padding: 0 20px;">

    <!-- TOP HEADER -->
    <div style="margin-bottom: 20px; display: flex; justify-content: space-between; align-items: center;">
        <div>
            <h2 style="color: #0f172a; margin: 0; font-size: 24px; font-weight: 800;">Account Profile & Settings</h2>
            <p style="margin: 4px 0 0 0; font-size: 13px; color: #64748b;">View your account details and manage available settings.</p>
        </div>
        <a href="edit_profile.php" style="background: #8b0000; color: #ffffff; text-decoration: none; padding: 7px 15px; border-radius: 6px; font-size: 13px; font-weight: 700; display: inline-flex; align-items: center; gap: 8px;">
            Edit Profile
        </a>
    </div>

    <?php if ($success_msg): ?>
        <div role="status" aria-live="polite" style="background:#f0fdf4; border-left:4px solid #16a34a; color:#15803d; padding:12px 16px; border-radius:6px; margin-bottom:20px; font-size:14px; font-weight:600;">✓ <?php echo htmlspecialchars($success_msg); ?></div>
    <?php endif; ?>
    <?php if ($error_msg): ?>
        <div role="alert" style="background:#fef2f2; border-left:4px solid #dc2626; color:#b91c1c; padding:12px 16px; border-radius:6px; margin-bottom:20px; font-size:14px; font-weight:600;">⚠ <?php echo htmlspecialchars($error_msg); ?></div>
    <?php endif; ?>

    <!-- SUCCESS NOTIFICATION -->
    <?php if (isset($_GET['updated'])): ?>
        <div style="background: #f0fdf4; border-left: 4px solid #16a34a; color: #15803d; padding: 12px 16px; border-radius: 6px; margin-bottom: 20px; font-size: 14px; font-weight: 600;">
            ✓ Profile details updated successfully!
        </div>
    <?php endif; ?>

    <!-- SECTION 1: PERSONAL USER PROFILE -->
    <div style="background: #ffffff; border-radius: 10px; border: 1px solid #e2e8f0; padding: 24px; box-shadow: 0 2px 6px rgba(0,0,0,0.04); margin-bottom: 24px;">
        <h3 style="margin-top: 0; font-size: 14px; font-weight: 800; color: #8b0000; text-transform: uppercase; letter-spacing: 0.5px; border-bottom: 1px solid #f1f5f9; padding-bottom: 12px; margin-bottom: 20px;">
            1. User Account Details
        </h3>

        <div style="display: flex; align-items: center; gap: 24px; flex-wrap: wrap;">
            <!-- Profile Avatar Display -->
            <div style="width: 90px; height: 90px; border-radius: 50%; background: #8b0000; color: #fff; display: flex; align-items: center; justify-content: center; font-size: 36px; font-weight: 800; overflow: hidden; border: 3px solid #e2e8f0; flex-shrink: 0;">
                <?php
                    $pic_relative_path = ltrim(str_replace('\\', '/', (string)($user_data['profile_pic'] ?? '')), '/');
                    if (!preg_match('~^uploads/avatars/[A-Za-z0-9._-]+$~D', $pic_relative_path)) {
                        $pic_relative_path = '';
                    }
                    $pic_file_path = $pic_relative_path !== ''
                        ? dirname(__DIR__) . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $pic_relative_path)
                        : '';
                    $pic_url = $pic_relative_path !== '' ? $base_path . $pic_relative_path : '';
                    if ($pic_file_path !== '' && is_file($pic_file_path)):
                ?>
                    <img src="<?php echo htmlspecialchars($pic_url, ENT_QUOTES, 'UTF-8'); ?>" alt="Profile Picture" style="width: 100%; height: 100%; object-fit: cover;">
                <?php else: ?>
                    <?php echo strtoupper(substr($username, 0, 1)); ?>
                <?php endif; ?>
            </div>

            <!-- Profile Details Grid -->
            <div style="flex: 1; display: grid; grid-template-columns: repeat(auto-fit, minmax(200px, 1fr)); gap: 16px;">
                <div>
                    <span style="font-size: 11px; font-weight: 700; color: #64748b; text-transform: uppercase;">Username</span>
                    <div style="font-size: 16px; font-weight: 700; color: #0f172a; margin-top: 2px;"><?php echo htmlspecialchars($username); ?></div>
                </div>

                <div>
                    <span style="font-size: 11px; font-weight: 700; color: #64748b; text-transform: uppercase;">Account Role</span>
                    <div style="margin-top: 2px;">
                        <span style="font-size: 12px; background: #fee2e2; color: #8b0000; padding: 3px 10px; border-radius: 12px; font-weight: 700; text-transform: uppercase;">
                            <?php echo htmlspecialchars($user_role); ?> Account
                        </span>
                    </div>
                </div>

                <?php if ($user_role === 'donor' || !empty($user_data['email'])): ?>
                    <div>
                        <span style="font-size: 11px; font-weight: 700; color: #64748b; text-transform: uppercase;">Email Address</span>
                        <div style="font-size: 14px; font-weight: 600; color: #334155; margin-top: 2px;"><?php echo htmlspecialchars($user_data['email'] ?? '—') ?: '—'; ?></div>
                    </div>
                <?php endif; ?>

                <?php if ($user_role === 'donor' || !empty($user_data['contact']) || !empty($user_data['contact_number'])): ?>
                    <div>
                        <span style="font-size: 11px; font-weight: 700; color: #64748b; text-transform: uppercase;">Contact Number</span>
                        <div style="font-size: 14px; font-weight: 600; color: #334155; margin-top: 2px;"><?php echo htmlspecialchars($user_role === 'donor' ? ($user_data['contact_number'] ?? '') : ($user_data['contact'] ?? $user_data['contact_number'] ?? '')) ?: '—'; ?></div>
                    </div>
                <?php endif; ?>

                <?php if ($user_role === 'donor'): ?>
                    <div>
                        <span style="font-size: 11px; font-weight: 700; color: #64748b; text-transform: uppercase;">Civil Status</span>
                        <div style="font-size: 14px; font-weight: 600; color: #334155; margin-top: 2px;"><?php echo htmlspecialchars($user_data['civil_status'] ?? '—') ?: '—'; ?></div>
                    </div>
                    <div>
                        <span style="font-size: 11px; font-weight: 700; color: #64748b; text-transform: uppercase;">Education</span>
                        <div style="font-size: 14px; font-weight: 600; color: #334155; margin-top: 2px;"><?php echo htmlspecialchars($user_data['education'] ?? '—') ?: '—'; ?></div>
                    </div>
                <?php endif; ?>

                <?php if ($user_role === 'donor' && !empty($user_data['blood_type'])): ?>
                    <div>
                        <span style="font-size: 11px; font-weight: 700; color: #64748b; text-transform: uppercase;">Blood Type</span>
                        <div style="font-size: 16px; font-weight: 800; color: #dc2626; margin-top: 2px;"><?php echo htmlspecialchars($user_data['blood_type']); ?></div>
                    </div>
                <?php endif; ?>

                <div>
                    <span style="font-size: 11px; font-weight: 700; color: #64748b; text-transform: uppercase;">Account Status</span>
                    <div style="font-size: 13px; font-weight: 700; color: #16a34a; margin-top: 2px;">● Active</div>
                </div>
            </div>
        </div>
    </div>

    <?php if ($user_role !== 'donor'): ?>
    <!-- SECTION 2: ORGANIZATION DETAILS -->
    <div style="background: #ffffff; border-radius: 10px; border: 1px solid #e2e8f0; padding: 24px; box-shadow: 0 2px 6px rgba(0,0,0,0.04);">
        <h3 style="margin-top: 0; font-size: 14px; font-weight: 800; color: #8b0000; text-transform: uppercase; letter-spacing: 0.5px; border-bottom: 1px solid #f1f5f9; padding-bottom: 12px; margin-bottom: 20px;">
            2. Hospital & Facility Level Information
        </h3>

        <?php if ($user_role === 'hospital'): ?>
            <div style="display: grid; grid-template-columns: repeat(auto-fit, minmax(220px, 1fr)); gap: 18px;">
                <div>
                    <span style="font-size: 11px; font-weight: 700; color: #64748b; text-transform: uppercase;">Hospital Name</span>
                    <div style="font-size: 14px; font-weight: 700; color: #0f172a; margin-top: 2px;">
                        <?php echo htmlspecialchars($user_data['hospital_name'] ?? 'Partner Hospital Facility'); ?>
                    </div>
                </div>

                <div>
                    <!-- BUGFIX: this used to read a non-existent 'address'
                         key and therefore always showed the hard-coded
                         fallback. The hospitals table's real column is
                         'location'. -->
                    <span style="font-size: 11px; font-weight: 700; color: #64748b; text-transform: uppercase;">Location</span>
                    <div style="font-size: 14px; font-weight: 600; color: #334155; margin-top: 2px;">
                        <?php echo htmlspecialchars($user_data['location'] ?? 'Guimaras Province'); ?>
                    </div>
                </div>
            </div>
        <?php else: ?>
            <?php
                // BUGFIX: this used to hard-code "Guimaras Chapter" for
                // every chapter account, which was wrong for the Iloilo
                // (or any other) chapter viewing their own profile.
                $org_name = !empty($user_data['chapter_name'])
                    ? $user_data['chapter_name']
                    : (strtolower($username) === 'guimaras' ? 'Guimaras Chapter' : ucfirst($username) . ' Chapter');
            ?>
            <div style="display: grid; grid-template-columns: repeat(auto-fit, minmax(220px, 1fr)); gap: 18px;">
                <div>
                    <span style="font-size: 11px; font-weight: 700; color: #64748b; text-transform: uppercase;">Organization / Chapter</span>
                    <div style="font-size: 14px; font-weight: 700; color: #0f172a; margin-top: 2px;">Philippine Red Cross - <?php echo htmlspecialchars($org_name); ?></div>
                </div>

                <div>
                    <span style="font-size: 11px; font-weight: 700; color: #64748b; text-transform: uppercase;">System Node</span>
                    <div style="font-size: 14px; font-weight: 600; color: #334155; margin-top: 2px;">Central Blood Bank Coordinator</div>
                </div>
            </div>
        <?php endif; ?>
    </div>
    <?php endif; ?>

    <?php if ($user_role === 'chapter'): ?>
        <div style="background:#ffffff; border-radius:10px; border:1px solid #e2e8f0; padding:24px; box-shadow:0 2px 6px rgba(0,0,0,0.04); margin-top:24px;">
            <h3 style="margin:0 0 8px; font-size:14px; font-weight:800; color:#8b0000; text-transform:uppercase; letter-spacing:0.5px;">3. Component Expiry Settings</h3>
            <p style="margin:0 0 16px; color:#64748b; font-size:13px;">Set how many days each blood component remains valid after collection. These settings apply to new inventory and donation records; existing expiration dates will not change.</p>
            <form method="POST" style="display:grid; grid-template-columns:repeat(auto-fit,minmax(210px,1fr)); gap:14px; align-items:end;">
                <input type="hidden" name="action" value="save_component_shelf_life">
                <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($serial_format_token, ENT_QUOTES, 'UTF-8'); ?>">
                <?php foreach (bloodsync_request_components() as $component): ?>
                    <div>
                        <label for="shelfLife<?php echo md5($component); ?>" style="display:block; font-size:11px; font-weight:700; color:#475569; margin-bottom:5px;"><?php echo htmlspecialchars($component); ?> (days)</label>
                        <input type="number" id="shelfLife<?php echo md5($component); ?>" name="shelf_life_days[<?php echo htmlspecialchars($component, ENT_QUOTES, 'UTF-8'); ?>]" value="<?php echo (int)($component_shelf_life_days[$component] ?? 1); ?>" min="1" max="36500" step="1" required style="width:100%; padding:8px; border:1px solid #cbd5e1; border-radius:6px; box-sizing:border-box;">
                    </div>
                <?php endforeach; ?>
                <button type="submit" style="justify-self:start; background:#8b0000; color:#fff; border:none; padding:9px 18px; border-radius:6px; font-weight:700; cursor:pointer;">Save Expiry Settings</button>
            </form>
        </div>

        <div style="background:#ffffff; border-radius:10px; border:1px solid #e2e8f0; padding:24px; box-shadow:0 2px 6px rgba(0,0,0,0.04); margin-top:24px;">
            <h3 style="margin:0 0 8px; font-size:14px; font-weight:800; color:#8b0000; text-transform:uppercase; letter-spacing:0.5px;">4. Serial Number Format</h3>
            <p style="margin:0 0 16px; color:#64748b; font-size:13px;">Set the format for new donations, inventory units, and units received from another chapter. Existing serial numbers will not change.</p>
            <form method="POST" style="display:flex; flex-wrap:wrap; align-items:end; gap:12px;">
                <input type="hidden" name="action" value="save_serial_format">
                <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($serial_format_token); ?>">
                <div style="flex:1; min-width:260px;">
                    <label for="serialTemplate" style="display:block; font-size:11px; font-weight:700; color:#475569; margin-bottom:5px;">Format template</label>
                    <input type="text" id="serialTemplate" name="serial_template" value="<?php echo htmlspecialchars($serial_template); ?>" maxlength="100" required style="width:100%; padding:8px; border:1px solid #cbd5e1; border-radius:6px; box-sizing:border-box;">
                    <small style="display:block; margin-top:5px; color:#64748b;">Use <code>{DATE}</code> for MMDDYYYY and <code>{SEQ}</code> for a daily sequence starting at 001. Example: <code>PRC-ILO-{DATE}-{SEQ}</code>.</small>
                </div>
                <button type="submit" style="background:#8b0000; color:#fff; border:none; padding:9px 18px; border-radius:6px; font-weight:700; cursor:pointer;">Save Format</button>
            </form>
        </div>
    <?php endif; ?>

</div>

</main> <!-- Close Main Container opened in header.php -->
</div> <!-- Close Body Wrapper Container opened in header.php -->

</body>
</html>
