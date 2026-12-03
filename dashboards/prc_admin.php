<?php
if (session_status() === PHP_SESSION_NONE) { session_start(); }

if (!isset($_SESSION['username']) || ($_SESSION['role'] ?? '') !== 'prc_admin') {
    echo "<script>alert('Unauthorized access. Please log in as the Philippine Red Cross administrator.'); window.location='../index.php';</script>";
    exit();
}

require_once "../config/db.php";
require_once "../includes/address_helpers.php";

$page_title = "PRC Chapter Management";
$success_msg = "";
$error_msg = "";
$edit_chapter = null;
$chapter_password_verified = (int)($_SESSION['prc_verified_chapter_id'] ?? 0);
$password_verification_error = "";

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = $_POST['action'] ?? '';

    try {
        if ($action === 'verify_chapter_password') {
            $chapter_id = (int)($_POST['chapter_id'] ?? 0);
            $entered_admin_password = (string)($_POST['admin_password'] ?? '');
            $adminStmt = $pdo->prepare("SELECT password FROM prc_admins WHERE id = ?");
            $adminStmt->execute([(int)($_SESSION['admin_id'] ?? 0)]);
            $admin = $adminStmt->fetch();

            if ($chapter_id <= 0) {
                $password_verification_error = "A valid chapter is required.";
            } elseif ($entered_admin_password === '') {
                $password_verification_error = "Your PRC administrator password is required.";
            } elseif (!$admin || !password_verify($entered_admin_password, (string)$admin['password'])) {
                $password_verification_error = "Incorrect PRC administrator password.";
            } else {
                $ownerStmt = $pdo->prepare("SELECT id FROM chapters WHERE id = ?");
                $ownerStmt->execute([$chapter_id]);
                if (!$ownerStmt->fetchColumn()) {
                    $password_verification_error = "Chapter record not found.";
                } else {
                    $_SESSION['prc_verified_chapter_id'] = $chapter_id;
                    $chapter_password_verified = $chapter_id;
                }
            }
        } elseif ($action === 'update_chapter_password') {
            $chapter_id = (int)($_POST['chapter_id'] ?? 0);
            $new_password = (string)($_POST['new_password'] ?? '');
            $confirm_password = (string)($_POST['confirm_password'] ?? '');

            if ($chapter_password_verified !== $chapter_id || $chapter_id <= 0) {
                $error_msg = "PRC administrator verification is required before changing a chapter password.";
            } elseif (strlen($new_password) < 8) {
                $error_msg = "The chapter password must be at least 8 characters.";
            } elseif ($new_password !== $confirm_password) {
                $error_msg = "The new chapter passwords do not match.";
            } else {
                $stmt = $pdo->prepare("UPDATE chapters SET password = ?, password_reset_required = 0 WHERE id = ?");
                $stmt->execute([password_hash($new_password, PASSWORD_DEFAULT), $chapter_id]);
                unset($_SESSION['prc_verified_chapter_id']);
                $chapter_password_verified = 0;
                $success_msg = "Chapter password updated successfully.";
            }
        } elseif ($action === 'add_chapter') {
            $chapter_name = trim($_POST['chapter_name'] ?? '');
            $chapter_username = trim($_POST['chapter_username'] ?? '');
            $chapter_email = trim($_POST['chapter_email'] ?? '');
            $chapter_contact = trim($_POST['contact_number'] ?? '');
            $chapter_password = $_POST['password'] ?? '';
            $address_codes = [
                'region_code' => trim($_POST['region_code'] ?? ''),
                'province_code' => trim($_POST['province_code'] ?? ''),
                'citymun_code' => trim($_POST['citymun_code'] ?? ''),
                'barangay_code' => trim($_POST['barangay_code'] ?? ''),
            ];
            $chapter_location_type = $_POST['location_type'] ?? '';
            $chapter_address = trim($_POST['address'] ?? '');
            $addressValidation = bloodsync_validate_chapter_location($chapter_location_type, $address_codes);

            if ($chapter_name === '' || strlen($chapter_name) > 100 ||
                !preg_match('/^[a-zA-Z0-9._-]{3,50}$/', $chapter_username) ||
                !filter_var($chapter_email, FILTER_VALIDATE_EMAIL) || strlen($chapter_email) > 150 ||
                !$addressValidation['valid'] ||
                strlen($chapter_password) < 8) {
                $error_msg = $addressValidation['valid'] ? "Enter a chapter name, valid address, username, email, and a password of at least 8 characters." : $addressValidation['error'];
            } else {
                $username_exists = false;
                foreach (['prc_admins', 'chapters', 'hospitals', 'donors'] as $account_table) {
                    $check = $pdo->prepare("SELECT COUNT(*) FROM {$account_table} WHERE LOWER(username) = LOWER(?)");
                    $check->execute([$chapter_username]);
                    if ((int)$check->fetchColumn() > 0) {
                        $username_exists = true;
                        break;
                    }
                }

                if ($username_exists) {
                    $error_msg = "That username is already in use.";
                } else {
                    $stmt = $pdo->prepare("INSERT INTO chapters (username, chapter_name, email, password, contact_number, location_type, location_name, region_code, province_code, citymun_code, barangay_code, address) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)");
                    $stmt->execute([
                        $chapter_username,
                        $chapter_name,
                        $chapter_email,
                        password_hash($chapter_password, PASSWORD_DEFAULT),
                        $chapter_contact !== '' ? $chapter_contact : null,
                        $chapter_location_type,
                        $addressValidation['location_name'],
                        $address_codes['region_code'],
                        $address_codes['province_code'],
                        $address_codes['citymun_code'],
                        $address_codes['barangay_code'],
                        $chapter_address !== '' ? $chapter_address : null
                    ]);
                    $success_msg = "Red Cross chapter added successfully.";
                }
            }
        } elseif ($action === 'edit_chapter') {
            $chapter_id = (int)($_POST['chapter_id'] ?? 0);
            $chapter_name = trim($_POST['chapter_name'] ?? '');
            $chapter_username = trim($_POST['chapter_username'] ?? '');
            $chapter_email = trim($_POST['chapter_email'] ?? '');
            $chapter_contact = trim($_POST['contact_number'] ?? '');
            $address_codes = [
                'region_code' => trim($_POST['region_code'] ?? ''),
                'province_code' => trim($_POST['province_code'] ?? ''),
                'citymun_code' => trim($_POST['citymun_code'] ?? ''),
                'barangay_code' => trim($_POST['barangay_code'] ?? ''),
            ];
            $chapter_location_type = $_POST['location_type'] ?? '';
            $chapter_address = trim($_POST['address'] ?? '');
            $chapter_password = $_POST['password'] ?? '';
            $addressValidation = bloodsync_validate_chapter_location($chapter_location_type, $address_codes);

            if ($chapter_id <= 0 || $chapter_name === '' || strlen($chapter_name) > 100 ||
                !preg_match('/^[a-zA-Z0-9._-]{3,50}$/', $chapter_username) ||
                !filter_var($chapter_email, FILTER_VALIDATE_EMAIL) || strlen($chapter_email) > 150 ||
                !$addressValidation['valid'] ||
                ($chapter_password !== '' && strlen($chapter_password) < 8)) {
                $error_msg = $addressValidation['valid'] ? "Enter a valid address. Leave password blank to keep the current password." : $addressValidation['error'];
            } else {
                $exists = $pdo->prepare("SELECT COUNT(*) FROM chapters WHERE LOWER(username) = LOWER(?) AND id != ?");
                $exists->execute([$chapter_username, $chapter_id]);
                $used = (int)$exists->fetchColumn() > 0;
                if (!$used) {
                    foreach (['prc_admins', 'hospitals', 'donors'] as $account_table) {
                        $check = $pdo->prepare("SELECT COUNT(*) FROM {$account_table} WHERE LOWER(username) = LOWER(?)");
                        $check->execute([$chapter_username]);
                        if ((int)$check->fetchColumn() > 0) {
                            $used = true;
                            break;
                        }
                    }
                }

                if ($used) {
                    $error_msg = "That username is already in use.";
                } elseif ($chapter_password !== '') {
                    $stmt = $pdo->prepare("UPDATE chapters SET username = ?, chapter_name = ?, email = ?, password = ?, password_reset_required = 0, contact_number = ?, location_type = ?, location_name = ?, region_code = ?, province_code = ?, citymun_code = ?, barangay_code = ?, address = ? WHERE id = ?");
                    $stmt->execute([$chapter_username, $chapter_name, $chapter_email, password_hash($chapter_password, PASSWORD_DEFAULT), $chapter_contact !== '' ? $chapter_contact : null, $chapter_location_type, $addressValidation['location_name'], $address_codes['region_code'], $address_codes['province_code'], $address_codes['citymun_code'], $address_codes['barangay_code'], $chapter_address !== '' ? $chapter_address : null, $chapter_id]);
                    $success_msg = "Red Cross chapter updated successfully.";
                } else {
                    $stmt = $pdo->prepare("UPDATE chapters SET username = ?, chapter_name = ?, email = ?, contact_number = ?, location_type = ?, location_name = ?, region_code = ?, province_code = ?, citymun_code = ?, barangay_code = ?, address = ? WHERE id = ?");
                    $stmt->execute([$chapter_username, $chapter_name, $chapter_email, $chapter_contact !== '' ? $chapter_contact : null, $chapter_location_type, $addressValidation['location_name'], $address_codes['region_code'], $address_codes['province_code'], $address_codes['citymun_code'], $address_codes['barangay_code'], $chapter_address !== '' ? $chapter_address : null, $chapter_id]);
                    $success_msg = "Red Cross chapter updated successfully.";
                }
            }
        } elseif ($action === 'delete_chapter') {
            $chapter_id = (int)($_POST['chapter_id'] ?? 0);
            if ($chapter_id <= 0) {
                $error_msg = "Invalid chapter.";
            } else {
                $stmt = $pdo->prepare("DELETE FROM chapters WHERE id = ?");
                $stmt->execute([$chapter_id]);
                if ($stmt->rowCount() === 1) {
                    $success_msg = "Red Cross chapter deleted successfully.";
                } else {
                    $error_msg = "The chapter could not be deleted.";
                }
            }
        }
    } catch (PDOException $e) {
        $error_msg = "The chapter could not be saved or deleted because it is linked to existing hospitals, donors, inventory, requests, or other records.";
        error_log("PRC chapter CRUD failed: " . $e->getMessage());
    }
}

$edit_chapter = null;
if (isset($_GET['edit'])) {
    $edit_id = (int)$_GET['edit'];
    $stmt = $pdo->prepare("SELECT * FROM chapters WHERE id = ?");
    $stmt->execute([$edit_id]);
    $edit_chapter = $stmt->fetch() ?: null;
}

$chapters = $pdo->query("SELECT * FROM chapters ORDER BY chapter_name")->fetchAll();

include_once "../includes/header.php";
?>

<div style="padding:24px; flex:1;">
    <?php if ($success_msg): ?>
        <div role="status" style="background:#f0fdf4; border-left:4px solid #16a34a; color:#15803d; padding:12px 16px; border-radius:6px; margin-bottom:20px; font-weight:700;"><?php echo htmlspecialchars($success_msg); ?></div>
    <?php endif; ?>
    <?php if ($error_msg): ?>
        <div role="alert" style="background:#fef2f2; border-left:4px solid #dc2626; color:#b91c1c; padding:12px 16px; border-radius:6px; margin-bottom:20px; font-weight:700;"><?php echo htmlspecialchars($error_msg); ?></div>
    <?php endif; ?>

    <div style="background:#fff; border:1px solid #e2e8f0; border-radius:8px; padding:20px; margin-bottom:24px;">
        <h2 style="margin:0 0 16px; font-size:16px;"><?php echo $edit_chapter ? 'Edit Chapter' : 'Add Red Cross Chapter'; ?></h2>
        <form method="POST" style="display:grid; grid-template-columns:repeat(auto-fit,minmax(180px,1fr)); gap:12px; align-items:end;">
            <input type="hidden" name="action" value="<?php echo $edit_chapter ? 'edit_chapter' : 'add_chapter'; ?>">
            <?php if ($edit_chapter): ?>
                <input type="hidden" name="chapter_id" value="<?php echo (int)$edit_chapter['id']; ?>">
            <?php endif; ?>
            <div><label>Chapter Name</label><input name="chapter_name" required value="<?php echo htmlspecialchars($edit_chapter['chapter_name'] ?? ''); ?>" style="width:100%; box-sizing:border-box; padding:8px;"></div>
            <div><label>Login Username</label><input name="chapter_username" required pattern="[a-zA-Z0-9._-]{3,50}" value="<?php echo htmlspecialchars($edit_chapter['username'] ?? ''); ?>" style="width:100%; box-sizing:border-box; padding:8px;"></div>
            <div><label>Email</label><input type="email" name="chapter_email" required value="<?php echo htmlspecialchars($edit_chapter['email'] ?? ''); ?>" style="width:100%; box-sizing:border-box; padding:8px;"></div>
            <div><label>Contact Number</label><input name="contact_number" value="<?php echo htmlspecialchars($edit_chapter['contact_number'] ?? ''); ?>" style="width:100%; box-sizing:border-box; padding:8px;"></div>
            <div><label>Location Type</label><select name="location_type" required style="width:100%;box-sizing:border-box;padding:8px;"><option value="">— Select —</option><option value="Province" <?php echo (($edit_chapter['location_type'] ?? '') === 'Province') ? 'selected' : ''; ?>>Province</option><option value="City" <?php echo (($edit_chapter['location_type'] ?? '') === 'City') ? 'selected' : ''; ?>>City</option></select></div>
            <div><label>Region</label><select id="chapterRegion" name="region_code" required style="width:100%; box-sizing:border-box; padding:8px;"><option value="">Loading regions...</option></select></div>
            <div><label>Province</label><select id="chapterProvince" name="province_code" required disabled style="width:100%; box-sizing:border-box; padding:8px;"><option value="">Select Region First</option></select></div>
            <div><label>City/Municipality</label><select id="chapterCityMun" name="citymun_code" disabled style="width:100%; box-sizing:border-box; padding:8px;"><option value="">Select Province First</option></select></div>
            <div><label>Barangay</label><select id="chapterBarangay" name="barangay_code" disabled style="width:100%; box-sizing:border-box; padding:8px;"><option value="">Select City/Municipality First</option></select></div>
            <div><label>Address</label><input name="address" value="<?php echo htmlspecialchars($edit_chapter['address'] ?? ''); ?>" style="width:100%; box-sizing:border-box; padding:8px;"></div>
            <div><label><?php echo $edit_chapter ? 'New Password (optional)' : 'Password'; ?></label><input type="password" name="password" <?php echo $edit_chapter ? '' : 'required'; ?> minlength="8" style="width:100%; box-sizing:border-box; padding:8px;"></div>
            <div>
                <button type="submit" style="background:#8b0000; color:#fff; border:none; padding:9px 18px; border-radius:6px; font-weight:700; cursor:pointer;"><?php echo $edit_chapter ? 'Save Changes' : 'Add Chapter'; ?></button>
                <?php if ($edit_chapter): ?><a href="prc_admin.php" style="margin-left:8px;">Cancel</a><?php endif; ?>
            </div>
        </form>
    </div>

    <div style="background:#fff; border:1px solid #e2e8f0; border-radius:8px; overflow:hidden;">
        <table style="width:100%; border-collapse:collapse;">
            <thead><tr style="background:#f8fafc; text-align:left;"><th style="padding:12px;">Chapter</th><th style="padding:12px;">Username</th><th style="padding:12px;">Province or City</th><th style="padding:12px;">Email</th><th style="padding:12px;">Contact</th><th style="padding:12px;">Actions</th></tr></thead>
            <tbody>
            <?php foreach ($chapters as $chapter): ?>
                <tr style="border-top:1px solid #e2e8f0;">
                    <td style="padding:12px;"><strong><?php echo htmlspecialchars($chapter['chapter_name']); ?></strong></td>
                    <td style="padding:12px;"><?php echo htmlspecialchars($chapter['username']); ?></td>
                    <td style="padding:12px;"><?php echo htmlspecialchars((($chapter['location_type'] && $chapter['location_name']) ? $chapter['location_type'] . ': ' : '') . ($chapter['location_name'] ?: '—')); ?></td>
                    <td style="padding:12px;"><?php echo htmlspecialchars($chapter['email']); ?></td>
                    <td style="padding:12px;"><?php echo htmlspecialchars($chapter['contact_number'] ?: '—'); ?></td>
                    <td style="padding:12px;">
                        <button type="button" onclick='openChapterDetails(<?php echo json_encode($chapter, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP); ?>)' style="border:none;background:none;color:#334155;font-weight:700;cursor:pointer;">View Details</button>
                        <a href="?edit=<?php echo (int)$chapter['id']; ?>" style="color:#1d4ed8; font-weight:700;">Edit</a>
                        <form method="POST" style="display:inline;" onsubmit="return confirm('Delete this chapter?');">
                            <input type="hidden" name="action" value="delete_chapter">
                            <input type="hidden" name="chapter_id" value="<?php echo (int)$chapter['id']; ?>">
                            <button type="submit" style="border:none;background:none;color:#dc2626;font-weight:700;cursor:pointer;">Delete</button>
                        </form>
                    </td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    </div>

    <div id="chapterDetailsModal" style="display:none; position:fixed; inset:0; background:rgba(15,23,42,.45); z-index:1200; align-items:center; justify-content:center; padding:20px;">
        <div style="background:#fff; width:min(520px,100%); border-radius:10px; padding:20px;">
            <div style="display:flex; justify-content:space-between; align-items:center;">
                <h2 style="margin:0;font-size:17px;">Chapter Details</h2>
                <button type="button" onclick="closeChapterDetails()" style="border:none;background:none;font-size:20px;cursor:pointer;">&times;</button>
            </div>
            <div id="chapterDetailsContent" style="margin-top:16px; display:grid; grid-template-columns:1fr 1fr; gap:10px; font-size:13px;"></div>
            <div style="margin-top:16px; display:flex; justify-content:flex-end;">
                <button type="button" id="chapterPasswordButton" style="background:#8b0000;color:#fff;border:none;padding:9px 14px;border-radius:6px;font-weight:700;cursor:pointer;">View / Reset Password</button>
            </div>
        </div>
    </div>

    <div id="chapterPasswordModal" style="display:none; position:fixed; inset:0; background:rgba(15,23,42,.45); z-index:1210; align-items:center; justify-content:center; padding:20px;">
        <div style="background:#fff; width:min(420px,100%); border-radius:10px; padding:20px;">
            <h2 style="margin:0 0 14px;font-size:17px;">Chapter Password Management</h2>
            <?php if ($password_verification_error): ?><div role="alert" style="color:#b91c1c;margin-bottom:12px;"><?php echo htmlspecialchars($password_verification_error); ?></div><?php endif; ?>
            <form method="POST" id="chapterVerifyForm" style="<?php echo $chapter_password_verified ? 'display:none;' : 'display:flex;'; ?> flex-direction:column; gap:12px;">
                <input type="hidden" name="action" value="verify_chapter_password">
                <input type="hidden" name="chapter_id" id="verifyChapterId" value="">
                <p style="margin:0;color:#64748b;font-size:13px;">Enter your PRC administrator password to authorize chapter password management.</p>
                <input type="password" name="admin_password" required style="padding:9px;border:1px solid #cbd5e1;border-radius:6px;">
                <button type="submit" style="background:#8b0000;color:#fff;border:none;padding:9px;border-radius:6px;font-weight:700;">Verify</button>
            </form>
            <form method="POST" style="<?php echo $chapter_password_verified ? 'display:flex;' : 'display:none;'; ?> flex-direction:column; gap:12px;">
                <input type="hidden" name="action" value="update_chapter_password">
                <input type="hidden" name="chapter_id" value="<?php echo (int)$chapter_password_verified; ?>">
                <p style="margin:0;color:#64748b;font-size:13px;">Chapter passwords are securely hashed and cannot be displayed. Set a new password below.</p>
                <input type="password" name="new_password" required minlength="8" placeholder="New password" style="padding:9px;border:1px solid #cbd5e1;border-radius:6px;">
                <input type="password" name="confirm_password" required minlength="8" placeholder="Confirm password" style="padding:9px;border:1px solid #cbd5e1;border-radius:6px;">
                <button type="submit" style="background:#8b0000;color:#fff;border:none;padding:9px;border-radius:6px;font-weight:700;">Update Password</button>
            </form>
            <button type="button" onclick="closeChapterPassword()" style="margin-top:12px;background:#f1f5f9;border:none;padding:8px 12px;border-radius:6px;">Close</button>
        </div>
    </div>

    <script src="../assets/js/address_dropdowns.js"></script>
    <script>
    window.BloodSyncAddressBase = '../address/';
    initBloodSyncAddressDropdowns('chapter', <?php echo json_encode([
        'region_code' => $edit_chapter['region_code'] ?? '',
        'province_code' => $edit_chapter['province_code'] ?? '',
        'citymun_code' => $edit_chapter['citymun_code'] ?? '',
        'barangay_code' => $edit_chapter['barangay_code'] ?? '',
    ], JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP); ?>).catch(function (error) {
        console.error(error);
        alert('Philippine address data could not be loaded.');
    });
    let selectedChapterId = 0;
    function openChapterDetails(chapter) {
        selectedChapterId = Number(chapter.id);
        const location = chapter.location_name ? (chapter.location_type + ': ' + chapter.location_name) : '—';
        const fields = [
            ['Chapter Name', chapter.chapter_name],
            ['Username', chapter.username],
            ['Location', location],
            ['Email', chapter.email],
            ['Contact', chapter.contact_number || '—'],
            ['Address', chapter.address || '—']
        ];
        document.getElementById('chapterDetailsContent').innerHTML = fields.map(function (field) {
            return '<div><strong style="color:#64748b;">' + escapeHtml(field[0]) + '</strong><div>' + escapeHtml(field[1]) + '</div></div>';
        }).join('');
        document.getElementById('chapterDetailsModal').style.display = 'flex';
    }
    function escapeHtml(value) {
        const div = document.createElement('div');
        div.textContent = value == null ? '' : String(value);
        return div.innerHTML;
    }
    function closeChapterDetails() { document.getElementById('chapterDetailsModal').style.display = 'none'; }
    function openChapterPassword() {
        document.getElementById('verifyChapterId').value = String(selectedChapterId);
        document.getElementById('chapterPasswordModal').style.display = 'flex';
    }
    function closeChapterPassword() { document.getElementById('chapterPasswordModal').style.display = 'none'; }
    document.getElementById('chapterPasswordButton').addEventListener('click', openChapterPassword);
    <?php if ($chapter_password_verified > 0 || $password_verification_error !== ''): ?>
    document.getElementById('verifyChapterId').value = '<?php echo (int)($chapter_password_verified ?: ($_POST['chapter_id'] ?? 0)); ?>';
    document.getElementById('chapterPasswordModal').style.display = 'flex';
    <?php endif; ?>
    </script>
</div>
