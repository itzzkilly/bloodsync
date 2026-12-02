<?php
session_start();

if (!isset($_SESSION['username'])) {
    header("Location: ../index.php");
    exit();
}

if (empty($_SESSION['profile_edit_csrf'])) {
    $_SESSION['profile_edit_csrf'] = bin2hex(random_bytes(32));
}
$profileCsrfToken = $_SESSION['profile_edit_csrf'];

require_once "../config/db.php";

$username   = $_SESSION['username'];
$user_role  = $_SESSION['role'] ?? 'donor';
$page_title = "Edit Profile";

$error_msg = "";

// Dynamic role to table mapping
$table_map = [
    'chapter'  => 'chapters',
    'hospital' => 'hospitals',
    'donor'    => 'donors'
];
$target_table = $table_map[$user_role] ?? 'donors';

// FETCH CURRENT USER DATA BEFORE PROCESSING
$user_data = [];
try {
    $stmt = $pdo->prepare("SELECT * FROM {$target_table} WHERE username = ?");
    $stmt->execute([$username]);
    $user_data = $stmt->fetch() ?: [];
} catch (PDOException $e) {
    $error_msg = "Database error: " . $e->getMessage();
}

// HANDLE FORM SUBMISSION & FILE UPLOAD
if ($_SERVER['REQUEST_METHOD'] === 'POST' &&
    (!isset($_POST['csrf_token']) || !is_string($_POST['csrf_token']) ||
        !hash_equals($profileCsrfToken, $_POST['csrf_token']))) {
    $error_msg = "Your form session expired. Please reload and try again.";
} elseif ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $new_username     = trim($_POST['username'] ?? '');
    $full_name        = trim($_POST['full_name'] ?? '');
    $email            = trim($_POST['email'] ?? '');
    $contact          = trim($_POST['contact'] ?? '');
    $contact_number   = trim($_POST['contact_number'] ?? '');
    $civil_status     = trim($_POST['civil_status'] ?? '');
    $education        = trim($_POST['education'] ?? '');
    $blood_type       = trim($_POST['blood_type'] ?? '');
    $hospital_name    = trim($_POST['hospital_name'] ?? '');
    $location         = trim($_POST['location'] ?? '');
    $current_password  = $_POST['current_password'] ?? '';
    $new_password     = $_POST['new_password'] ?? '';
    $confirm_password = $_POST['confirm_password'] ?? '';
    $profile_pic      = $_SESSION['profile_pic'] ?? '';

    // 1. USERNAME VALIDATION & DUPLICATE CHECK
    // BUGFIX: this used to only check for duplicates within the user's own
    // table (e.g. a donor changing their username only checked "donors").
    // Since login.php looks up accounts across chapters/hospitals/donors by
    // username, a collision with a different role's account could shadow
    // that account at login. Now checks across all three tables.
    if (empty($new_username)) {
        $error_msg = "Username cannot be empty.";
    } elseif (strlen($new_username) > 50) {
        $error_msg = "Username must be 50 characters or fewer.";
    } elseif ($new_username !== $username) {
        $all_tables = ['chapters', 'hospitals', 'donors'];
        foreach ($all_tables as $tbl) {
            $chk_stmt = $pdo->prepare("SELECT COUNT(*) FROM {$tbl} WHERE username = ?");
            $chk_stmt->execute([$new_username]);
            if ($chk_stmt->fetchColumn() > 0) {
                $error_msg = "Username '{$new_username}' is already taken. Please choose another.";
                break;
            }
        }
    }

    $email_max_length = $user_role === 'chapter' ? 100 : 150;
    if (empty($error_msg) && (
        ($user_role === 'chapter' && $email === '') ||
        ($email !== '' && (!filter_var($email, FILTER_VALIDATE_EMAIL) || strlen($email) > $email_max_length))
    )) {
        $error_msg = "Please enter a valid email address (maximum {$email_max_length} characters).";
    }
    if (empty($error_msg) && $user_role === 'donor') {
        $civil_statuses = ['Single', 'Married', 'Widowed', 'Separated', 'Divorced'];
        if ($civil_status !== '' && !in_array($civil_status, $civil_statuses, true)) {
            $error_msg = "Please select a valid civil status.";
        } elseif (strlen($education) > 100) {
            $error_msg = "Education must be 100 characters or fewer.";
        } elseif (strlen($contact_number) > 20) {
            $error_msg = "Contact number must be 20 characters or fewer.";
        }
    }

    // 2. PASSWORD VALIDATION & CURRENT PASSWORD VERIFICATION
    // BUGFIX: some seeded accounts (e.g. the fixed chapter logins) may store
    // a plain-text password rather than a bcrypt hash, just like login.php
    // already tolerates. password_verify() alone would always reject those,
    // permanently blocking a password change, so a plain-text fallback
    // comparison (mirroring login.php's behavior) was added.
    $password_hash = null;
    if (empty($error_msg) && (!empty($new_password) || !empty($current_password))) {
        $stored_password = $user_data['password'] ?? '';
        $current_ok = $current_password !== '' && (password_verify($current_password, $stored_password) || $current_password === $stored_password);
        if (empty($current_password)) {
            $error_msg = "Please enter your current password to confirm password changes.";
        } elseif (!$current_ok) {
            $error_msg = "The current password you entered is incorrect.";
        } elseif (empty($new_password)) {
            $error_msg = "Please enter a new password.";
        } elseif ($new_password !== $confirm_password) {
            $error_msg = "New password and confirmation password do not match.";
        } else {
            $password_hash = password_hash($new_password, PASSWORD_DEFAULT);
        }
    }

    // 3. IMAGE FILE UPLOAD PROCESSING
    if (empty($error_msg) && isset($_FILES['profile_pic_file']) && $_FILES['profile_pic_file']['error'] === UPLOAD_ERR_OK) {
        $file_tmp   = $_FILES['profile_pic_file']['tmp_name'];
        $file_name  = $_FILES['profile_pic_file']['name'];
        $file_ext   = strtolower(pathinfo($file_name, PATHINFO_EXTENSION));
        $allowed_ext = ['jpg', 'jpeg', 'png', 'webp'];

        if (in_array($file_ext, $allowed_ext)) {
            $upload_dir = "../uploads/avatars/";
            if (!is_dir($upload_dir)) {
                mkdir($upload_dir, 0755, true);
            }

            $new_file_name = "avatar_" . md5($new_username . time()) . "." . $file_ext;
            $destination   = $upload_dir . $new_file_name;

            if (move_uploaded_file($file_tmp, $destination)) {
                $profile_pic = "uploads/avatars/" . $new_file_name;
                $_SESSION['profile_pic'] = $profile_pic;
            } else {
                $error_msg = "Failed to upload image file.";
            }
        } else {
            $error_msg = "Invalid image format. Allowed formats: JPG, PNG, WEBP.";
        }
    }

    // 4. UPDATE DATABASE RECORD IF NO ERRORS
    // Hospitals gain an email column through the password-reset migration so
    // every account type can maintain a recovery address.
    if (empty($error_msg)) {
        try {
            if ($user_role === 'hospital') {
                if ($password_hash) {
                    $update_stmt = $pdo->prepare("
                        UPDATE hospitals 
                        SET username = ?, password = ?, email = ?, hospital_name = ?, location = ?, profile_pic = ? 
                        WHERE username = ?
                    ");
                    $update_stmt->execute([$new_username, $password_hash, $email ?: null, $hospital_name, $location, $profile_pic, $username]);
                } else {
                    $update_stmt = $pdo->prepare("
                        UPDATE hospitals 
                        SET username = ?, email = ?, hospital_name = ?, location = ?, profile_pic = ? 
                        WHERE username = ?
                    ");
                    $update_stmt->execute([$new_username, $email ?: null, $hospital_name, $location, $profile_pic, $username]);
                }
            } elseif ($user_role === 'donor') {
                if ($password_hash) {
                    $update_stmt = $pdo->prepare("
                        UPDATE donors 
                        SET username = ?, password = ?, email = ?, full_name = ?, civil_status = ?, education = ?, contact_number = ?, profile_pic = ?
                        WHERE username = ?
                    ");
                    $update_stmt->execute([$new_username, $password_hash, $email ?: null, $full_name, $civil_status ?: null, $education ?: null, $contact_number ?: null, $profile_pic, $username]);
                } else {
                    $update_stmt = $pdo->prepare("
                        UPDATE donors 
                        SET username = ?, email = ?, full_name = ?, civil_status = ?, education = ?, contact_number = ?, profile_pic = ?
                        WHERE username = ?
                    ");
                    $update_stmt->execute([$new_username, $email ?: null, $full_name, $civil_status ?: null, $education ?: null, $contact_number ?: null, $profile_pic, $username]);
                }
            } else { // Chapter / Red Cross
                if ($password_hash) {
                    $update_stmt = $pdo->prepare("
                        UPDATE chapters 
                        SET username = ?, password = ?, email = ?, contact_number = ?, profile_pic = ? 
                        WHERE username = ?
                    ");
                    $update_stmt->execute([$new_username, $password_hash, $email, $contact, $profile_pic, $username]);
                } else {
                    $update_stmt = $pdo->prepare("
                        UPDATE chapters 
                        SET username = ?, email = ?, contact_number = ?, profile_pic = ? 
                        WHERE username = ?
                    ");
                    $update_stmt->execute([$new_username, $email, $contact, $profile_pic, $username]);
                }
            }

            // Update session username if changed
            $_SESSION['username'] = $new_username;

            header("Location: profile_settings.php?updated=1");
            exit();
        } catch (PDOException $e) {
            $error_msg = "Database update error: " . $e->getMessage();
        }
    }
}

$pic_path = !empty($user_data['profile_pic']) ? '../' . ltrim($user_data['profile_pic'], '../') : '';

// BUGFIX: removed the duplicate <!DOCTYPE html><html><head><body> block
// that used to follow this include — header.php already renders the full
// document shell, top nav, and sidebar, and leaves <main> open for content.
include_once "../includes/header.php";
?>

<div style="max-width: 850px; margin: 30px auto; padding: 0 20px;">

    <!-- TOP HEADER BAR -->
    <div style="margin-bottom: 20px; display: flex; justify-content: space-between; align-items: center;">
        <div>
            <h2 style="color: #0f172a; margin: 0; font-size: 24px; font-weight: 800;">Edit Profile</h2>
            <p style="margin: 4px 0 0 0; font-size: 13px; color: #64748b;">Update your personal details, credentials, profile picture, and contact information.</p>
        </div>
        <a href="profile_settings.php" style="background: #cbd5e1; color: #1e293b; text-decoration: none; padding: 7px 15px; border-radius: 6px; font-size: 13px; font-weight: 700;">
            Cancel
        </a>
    </div>

    <!-- ERROR ALERT -->
    <?php if (!empty($error_msg)): ?>
        <div role="alert" style="background: #fef2f2; border-left: 4px solid #dc2626; color: #b91c1c; padding: 12px 16px; border-radius: 6px; margin-bottom: 20px; font-size: 14px; font-weight: 600;">
            ⚠ <?php echo htmlspecialchars($error_msg); ?>
        </div>
    <?php endif; ?>

    <!-- EDIT FORM -->
    <form action="edit_profile.php" method="POST" enctype="multipart/form-data">
        <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($profileCsrfToken, ENT_QUOTES, 'UTF-8'); ?>">
        
        <!-- SECTION 1: PROFILE DETAILS -->
        <div style="background: #ffffff; border-radius: 10px; border: 1px solid #e2e8f0; padding: 24px; box-shadow: 0 2px 6px rgba(0,0,0,0.04); margin-bottom: 24px;">
            <h3 style="margin-top: 0; font-size: 14px; font-weight: 800; color: #8b0000; text-transform: uppercase; letter-spacing: 0.5px; border-bottom: 1px solid #f1f5f9; padding-bottom: 12px; margin-bottom: 20px;">
                1. Account Details & Avatar
            </h3>

            <div style="display: flex; align-items: flex-start; gap: 24px; flex-wrap: wrap;">
                <!-- Profile Avatar Upload Block -->
                <div style="display: flex; flex-direction: column; align-items: center; gap: 10px;">
                    <div style="width: 100px; height: 100px; border-radius: 50%; background: #8b0000; color: #fff; display: flex; align-items: center; justify-content: center; font-size: 36px; font-weight: 800; overflow: hidden; border: 3px solid #e2e8f0; flex-shrink: 0;">
                        <?php if (!empty($pic_path) && file_exists($pic_path)): ?>
                            <img src="<?php echo htmlspecialchars($pic_path); ?>" alt="Profile Picture" style="width: 100%; height: 100%; object-fit: cover;">
                        <?php else: ?>
                            <?php echo strtoupper(substr($username, 0, 1)); ?>
                        <?php endif; ?>
                    </div>
                    
                    <label for="profile_pic_file" style="background: #f1f5f9; border: 1px solid #cbd5e1; color: #334155; padding: 6px 12px; border-radius: 6px; font-size: 11px; font-weight: 700; cursor: pointer; display: inline-block;">
                        Upload Picture
                    </label>
                    <input type="file" id="profile_pic_file" name="profile_pic_file" accept="image/*" style="display: none;" onchange="previewFileName(this)">
                    <span id="file-name-display" style="font-size: 10px; color: #64748b; font-weight: 600; max-width: 120px; text-align: center; word-wrap: break-word;"></span>
                </div>

                <!-- Form Fields -->
                <div style="flex: 1; display: grid; grid-template-columns: repeat(auto-fit, minmax(200px, 1fr)); gap: 16px;">
                    <div>
                        <label style="display: block; font-size: 11px; font-weight: 700; color: #64748b; text-transform: uppercase; margin-bottom: 4px;">Username</label>
                        <input type="text" name="username" value="<?php echo htmlspecialchars($username); ?>" required style="width: 100%; padding: 8px 12px; border: 1px solid #cbd5e1; border-radius: 6px; font-size: 14px; font-weight: 600; color: #0f172a; box-sizing: border-box;">
                    </div>

                    <div>
                        <label style="display: block; font-size: 11px; font-weight: 700; color: #64748b; text-transform: uppercase; margin-bottom: 4px;">Account Role</label>
                        <div style="padding: 6px 0;">
                            <span style="font-size: 12px; background: #fee2e2; color: #8b0000; padding: 4px 10px; border-radius: 12px; font-weight: 700; text-transform: uppercase;">
                                <?php echo htmlspecialchars($user_role); ?> Account
                            </span>
                        </div>
                    </div>

                    <?php if ($user_role === 'donor'): ?>
                        <div>
                            <label style="display: block; font-size: 11px; font-weight: 700; color: #64748b; text-transform: uppercase; margin-bottom: 4px;">Email Address</label>
                            <input type="email" name="email" value="<?php echo htmlspecialchars($user_data['email'] ?? ''); ?>" autocomplete="email" style="width: 100%; padding: 8px 12px; border: 1px solid #cbd5e1; border-radius: 6px; font-size: 14px; color: #0f172a; box-sizing: border-box;">
                        </div>
                        <div>
                            <label style="display: block; font-size: 11px; font-weight: 700; color: #64748b; text-transform: uppercase; margin-bottom: 4px;">Full Name</label>
                            <input type="text" name="full_name" value="<?php echo htmlspecialchars($user_data['full_name'] ?? ''); ?>" style="width: 100%; padding: 8px 12px; border: 1px solid #cbd5e1; border-radius: 6px; font-size: 14px; color: #0f172a; box-sizing: border-box;">
                        </div>
                        <div>
                            <label style="display: block; font-size: 11px; font-weight: 700; color: #64748b; text-transform: uppercase; margin-bottom: 4px;">Civil Status</label>
                            <select name="civil_status" style="width: 100%; padding: 8px 12px; border: 1px solid #cbd5e1; border-radius: 6px; font-size: 14px; color: #0f172a; box-sizing: border-box;">
                                <option value="">Select civil status</option>
                                <?php foreach (['Single', 'Married', 'Widowed', 'Separated', 'Divorced'] as $civil_status_option): ?>
                                    <option value="<?php echo htmlspecialchars($civil_status_option); ?>" <?php echo ($user_data['civil_status'] ?? '') === $civil_status_option ? 'selected' : ''; ?>><?php echo htmlspecialchars($civil_status_option); ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div>
                            <label style="display: block; font-size: 11px; font-weight: 700; color: #64748b; text-transform: uppercase; margin-bottom: 4px;">Education</label>
                            <input type="text" name="education" maxlength="100" value="<?php echo htmlspecialchars($user_data['education'] ?? ''); ?>" style="width: 100%; padding: 8px 12px; border: 1px solid #cbd5e1; border-radius: 6px; font-size: 14px; color: #0f172a; box-sizing: border-box;">
                        </div>
                        <div>
                            <label style="display: block; font-size: 11px; font-weight: 700; color: #64748b; text-transform: uppercase; margin-bottom: 4px;">Contact Number</label>
                            <input type="tel" name="contact_number" maxlength="20" value="<?php echo htmlspecialchars($user_data['contact_number'] ?? ''); ?>" autocomplete="tel" style="width: 100%; padding: 8px 12px; border: 1px solid #cbd5e1; border-radius: 6px; font-size: 14px; color: #0f172a; box-sizing: border-box;">
                        </div>

                        <div>
                            <label style="display: block; font-size: 11px; font-weight: 700; color: #64748b; text-transform: uppercase; margin-bottom: 4px;">Blood Type (managed by your chapter)</label>
                            <div style="padding: 9px 12px; border: 1px solid #e2e8f0; border-radius: 6px; background: #f8fafc; font-size: 14px; font-weight: 700; color: #0f172a;">
                                <?php echo htmlspecialchars($user_data['blood_type'] ?? 'Not set'); ?>
                            </div>
                        </div>
                    <?php elseif ($user_role === 'hospital'): ?>
                        <div>
                            <label style="display: block; font-size: 11px; font-weight: 700; color: #64748b; text-transform: uppercase; margin-bottom: 4px;">Recovery Email Address</label>
                            <input type="email" name="email" value="<?php echo htmlspecialchars($user_data['email'] ?? ''); ?>" autocomplete="email" style="width: 100%; padding: 8px 12px; border: 1px solid #cbd5e1; border-radius: 6px; font-size: 14px; color: #0f172a; box-sizing: border-box;">
                        </div>
                        <div>
                            <label style="display: block; font-size: 11px; font-weight: 700; color: #64748b; text-transform: uppercase; margin-bottom: 4px;">Hospital Name</label>
                            <input type="text" name="hospital_name" value="<?php echo htmlspecialchars($user_data['hospital_name'] ?? ''); ?>" style="width: 100%; padding: 8px 12px; border: 1px solid #cbd5e1; border-radius: 6px; font-size: 14px; color: #0f172a; box-sizing: border-box;">
                        </div>

                        <div>
                            <label style="display: block; font-size: 11px; font-weight: 700; color: #64748b; text-transform: uppercase; margin-bottom: 4px;">Location</label>
                            <input type="text" name="location" value="<?php echo htmlspecialchars($user_data['location'] ?? ''); ?>" style="width: 100%; padding: 8px 12px; border: 1px solid #cbd5e1; border-radius: 6px; font-size: 14px; color: #0f172a; box-sizing: border-box;">
                        </div>
                    <?php else: ?>
                        <!-- Chapter accounts: chapters table has real
                             email / contact_number columns. -->
                        <div>
                            <label style="display: block; font-size: 11px; font-weight: 700; color: #64748b; text-transform: uppercase; margin-bottom: 4px;">Email Address</label>
                            <input type="email" name="email" value="<?php echo htmlspecialchars($user_data['email'] ?? ''); ?>" style="width: 100%; padding: 8px 12px; border: 1px solid #cbd5e1; border-radius: 6px; font-size: 14px; color: #0f172a; box-sizing: border-box;">
                        </div>

                        <div>
                            <label style="display: block; font-size: 11px; font-weight: 700; color: #64748b; text-transform: uppercase; margin-bottom: 4px;">Contact Number</label>
                            <input type="text" name="contact" value="<?php echo htmlspecialchars($user_data['contact_number'] ?? ''); ?>" style="width: 100%; padding: 8px 12px; border: 1px solid #cbd5e1; border-radius: 6px; font-size: 14px; color: #0f172a; box-sizing: border-box;">
                        </div>
                    <?php endif; ?>
                </div>
            </div>
        </div>

        <!-- SECTION 2: CHANGE PASSWORD WITH CURRENT PASSWORD VERIFICATION -->
        <div style="background: #ffffff; border-radius: 10px; border: 1px solid #e2e8f0; padding: 24px; box-shadow: 0 2px 6px rgba(0,0,0,0.04); margin-bottom: 24px;">
            <h3 style="margin-top: 0; font-size: 14px; font-weight: 800; color: #8b0000; text-transform: uppercase; letter-spacing: 0.5px; border-bottom: 1px solid #f1f5f9; padding-bottom: 12px; margin-bottom: 8px;">
                2. Security & Password Update
            </h3>
            <p style="margin: 0 0 16px 0; font-size: 12px; color: #64748b;">
                To change your password, enter your current password followed by your new password. If you have lost access, use the forgot-password link on the login page.
            </p>
            <div style="display: grid; grid-template-columns: repeat(auto-fit, minmax(200px, 1fr)); gap: 16px;">
                <div>
                    <label style="display: block; font-size: 11px; font-weight: 700; color: #64748b; text-transform: uppercase; margin-bottom: 4px;">Current Password</label>
                    <input type="password" name="current_password" placeholder="••••••••" style="width: 100%; padding: 8px 12px; border: 1px solid #cbd5e1; border-radius: 6px; font-size: 14px; color: #0f172a; box-sizing: border-box;">
                </div>

                <div>
                    <label style="display: block; font-size: 11px; font-weight: 700; color: #64748b; text-transform: uppercase; margin-bottom: 4px;">New Password</label>
                    <input type="password" name="new_password" placeholder="••••••••" style="width: 100%; padding: 8px 12px; border: 1px solid #cbd5e1; border-radius: 6px; font-size: 14px; color: #0f172a; box-sizing: border-box;">
                </div>

                <div>
                    <label style="display: block; font-size: 11px; font-weight: 700; color: #64748b; text-transform: uppercase; margin-bottom: 4px;">Confirm New Password</label>
                    <input type="password" name="confirm_password" placeholder="••••••••" style="width: 100%; padding: 8px 12px; border: 1px solid #cbd5e1; border-radius: 6px; font-size: 14px; color: #0f172a; box-sizing: border-box;">
                </div>
            </div>
        </div>

        <!-- SAVE BUTTON -->
        <div style="display: flex; justify-content: flex-end; gap: 12px; margin-bottom: 40px;">
            <a href="profile_settings.php" style="background: #f1f5f9; color: #475569; text-decoration: none; padding: 10px 20px; border-radius: 6px; font-size: 14px; font-weight: 700; border: 1px solid #cbd5e1;">Cancel</a>
            <button type="submit" style="background: #8b0000; color: #ffffff; border: none; padding: 10px 24px; border-radius: 6px; font-size: 14px; font-weight: 700; cursor: pointer;">
                Save Profile
            </button>
        </div>
    </form>

</div>

<script>
    function previewFileName(input) {
        const display = document.getElementById('file-name-display');
        if (input.files && input.files[0]) {
            display.innerText = input.files[0].name;
        } else {
            display.innerText = '';
        }
    }
</script>

</main> <!-- Close Main Container opened in header.php -->
</div> <!-- Close Body Wrapper Container opened in header.php -->

</body>
</html>
