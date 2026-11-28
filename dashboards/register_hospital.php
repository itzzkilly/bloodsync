<?php
if (session_status() === PHP_SESSION_NONE) { session_start(); }

if (!isset($_SESSION['username']) || ($_SESSION['role'] ?? '') !== 'chapter') {
    echo "<script>alert('Unauthorized access. Please log in as a Red Cross Chapter.'); window.location='../index.php';</script>";
    exit();
}

require_once "../config/db.php";

$username    = $_SESSION['username'];
$page_title  = "Hospital Networks";
$blood_types = ['A+','A-','B+','B-','AB+','AB-','O+','O-'];
$success_msg = "";
$error_msg   = "";

$chapter_stmt = $pdo->prepare("SELECT id, password FROM chapters WHERE LOWER(username) = LOWER(?) LIMIT 1");
$chapter_stmt->execute([$username]);
$chapter = $chapter_stmt->fetch();
$chapter_id = $chapter['id'] ?? null;
$red_cross_verified = false;

if ($_SERVER['REQUEST_METHOD'] !== 'POST' || ($_POST['action'] ?? '') !== 'verify_red_cross_access') {
    $_SESSION['red_cross_verified'] = false;
} else {
    $red_cross_verified = !empty($_SESSION['red_cross_verified']) && $_SESSION['red_cross_verified'] === true;
}

if ($chapter_id === null) {
    $error_msg = "Your chapter account is not linked to a valid chapter record.";
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'verify_red_cross_access') {
    $entered_red_cross_password = trim((string)($_POST['red_cross_password'] ?? ''));

    if ($entered_red_cross_password === '') {
        $error_msg = 'Red Cross password is required to view private hospital passwords.';
        $_SESSION['red_cross_verified'] = false;
        $red_cross_verified = false;
    } elseif ($chapter && (password_verify($entered_red_cross_password, $chapter['password']) || $entered_red_cross_password === $chapter['password'])) {
        $_SESSION['red_cross_verified'] = true;
        $red_cross_verified = true;
        $success_msg = 'Red Cross access verified.';
    } else {
        $error_msg = 'Incorrect Red Cross password. Please try again.';
        $_SESSION['red_cross_verified'] = false;
        $red_cross_verified = false;
    }
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'update_hospital_password') {
    $hospital_id = (int)($_POST['hospital_id'] ?? 0);
    $new_password = trim((string)($_POST['new_password'] ?? ''));

    if ($hospital_id <= 0 || $new_password === '') {
        $error_msg = "A hospital and a new password are required.";
    } else {
        try {
            $update_stmt = $pdo->prepare("UPDATE hospitals SET password = ? WHERE id = ? AND chapter_id = ?");
            $update_stmt->execute([$new_password, $hospital_id, $chapter_id]);

            if ($update_stmt->rowCount() > 0) {
                $success_msg = "Hospital password updated successfully.";
            } else {
                $error_msg = "Unable to update hospital password.";
            }
        } catch (PDOException $e) {
            $error_msg = "Password update failed: " . $e->getMessage();
        }
    }
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'register_hospital') {
    $h_username = trim($_POST['username'] ?? '');
    $h_password = $_POST['password'] ?? '';
    $h_name     = trim($_POST['hospital_name'] ?? '');
    $h_email    = trim($_POST['email'] ?? '');
    $h_location = trim($_POST['location'] ?? '');

    if ($chapter_id === null) {
        $error_msg = "Hospital registration is unavailable until your chapter record is configured.";
    } elseif ($h_username === '' || $h_password === '' || $h_name === '' || $h_location === '' || $h_email === '') {
        $error_msg = "Please fill in all hospital fields.";
    } elseif (!filter_var($h_email, FILTER_VALIDATE_EMAIL) || strlen($h_email) > 150) {
        $error_msg = "Enter a valid hospital recovery email address.";
    } else {
        try {
            $exists = false;
            foreach (['chapters','hospitals','donors'] as $tbl) {
                $chk = $pdo->prepare("SELECT COUNT(*) FROM {$tbl} WHERE username = ?");
                $chk->execute([$h_username]);
                if ($chk->fetchColumn() > 0) { $exists = true; break; }
            }

            if ($exists) {
                $error_msg = "Username '{$h_username}' is already taken.";
            } else {
                $stmt = $pdo->prepare("INSERT INTO hospitals (hospital_name, username, password, email, location, chapter_id) VALUES (?, ?, ?, ?, ?, ?)");
                $stmt->execute([$h_name, $h_username, $h_password, $h_email, $h_location, $chapter_id]);
                $success_msg = "Hospital '{$h_name}' registered and linked to this chapter.";
            }
        } catch (PDOException $e) {
            $error_msg = "Database error: " . $e->getMessage();
        }
    }
}

// Only hospitals registered by THIS chapter are ever shown here —
// this is what keeps one chapter's hospital data private from another.
$hospitals = [];
try {
    $stmt = $pdo->prepare("SELECT * FROM hospitals WHERE chapter_id = ? ORDER BY created_at DESC");
    $stmt->execute([$chapter_id]);
    $hospital_rows = $stmt->fetchAll();

    foreach ($hospital_rows as $h) {
        $inv_stmt = $pdo->prepare("SELECT blood_type, units FROM hospital_inventory WHERE hospital_id = ?");
        $inv_stmt->execute([$h['id']]);
        $h['stock'] = array_fill_keys($blood_types, 0);
        $h['total_units'] = 0;
        foreach ($inv_stmt->fetchAll() as $stock_row) {
            if (array_key_exists($stock_row['blood_type'], $h['stock'])) {
                $h['stock'][$stock_row['blood_type']] = (int)$stock_row['units'];
                $h['total_units'] += (int)$stock_row['units'];
            }
        }

        $req_stmt = $pdo->prepare("SELECT COUNT(*) FROM blood_requests WHERE hospital_id = ? AND status = 'Pending'");
        $req_stmt->execute([$h['id']]);
        $h['pending_requests'] = (int)$req_stmt->fetchColumn();

        $hospitals[] = $h;
    }
} catch (PDOException $e) { $hospitals = []; }

include_once "../includes/header.php";
?>

<div style="padding: 24px; flex: 1;">

    <?php if ($success_msg): ?>
        <div role="status" aria-live="polite" style="background:#f0fdf4; border-left:4px solid #16a34a; color:#15803d; padding:12px 16px; border-radius:6px; margin-bottom:20px; font-size:14px; font-weight:600;">✓ <?php echo htmlspecialchars($success_msg); ?></div>
    <?php endif; ?>
    <?php if ($error_msg): ?>
        <div role="alert" style="background:#fef2f2; border-left:4px solid #dc2626; color:#b91c1c; padding:12px 16px; border-radius:6px; margin-bottom:20px; font-size:14px; font-weight:600;">⚠ <?php echo htmlspecialchars($error_msg); ?></div>
    <?php endif; ?>

    <!-- REGISTER HOSPITAL -->
    <div style="display:flex; justify-content:flex-end; margin-bottom:16px;">
        <button onclick="document.getElementById('regHospitalForm').style.display = document.getElementById('regHospitalForm').style.display === 'none' ? 'block' : 'none';" style="background:#8b0000; color:#fff; border:none; padding:10px 20px; border-radius:6px; font-weight:700; cursor:pointer;">+ Register a Hospital</button>
    </div>

    <div id="regHospitalForm" style="display:none; background:#fff; border:1px solid #e2e8f0; border-radius:8px; padding:20px; margin-bottom:24px;">
        <h3 style="margin:0 0 14px 0; font-size:15px; font-weight:800; color:#0f172a;">Register New Partner Hospital</h3>
        <form method="POST" style="display:grid; grid-template-columns: repeat(auto-fit, minmax(160px, 1fr)); gap:14px; align-items:end;">
            <input type="hidden" name="action" value="register_hospital">
            <div>
                <label style="display:block; font-size:11px; font-weight:700; color:#64748b; text-transform:uppercase; margin-bottom:4px;">Hospital Name</label>
                <input type="text" name="hospital_name" required style="width:100%; padding:8px; border:1px solid #cbd5e1; border-radius:6px; box-sizing:border-box;">
            </div>
            <div>
                <label style="display:block; font-size:11px; font-weight:700; color:#64748b; text-transform:uppercase; margin-bottom:4px;">Login Username</label>
                <input type="text" name="username" required style="width:100%; padding:8px; border:1px solid #cbd5e1; border-radius:6px; box-sizing:border-box;">
            </div>
            <div>
                <label style="display:block; font-size:11px; font-weight:700; color:#64748b; text-transform:uppercase; margin-bottom:4px;">Recovery Email</label>
                <input type="email" name="email" maxlength="150" autocomplete="email" required style="width:100%; padding:8px; border:1px solid #cbd5e1; border-radius:6px; box-sizing:border-box;">
            </div>
            <div>
                <label style="display:block; font-size:11px; font-weight:700; color:#64748b; text-transform:uppercase; margin-bottom:4px;">Password</label>
                <input type="password" name="password" required style="width:100%; padding:8px; border:1px solid #cbd5e1; border-radius:6px; box-sizing:border-box;">
            </div>
            <div>
                <label style="display:block; font-size:11px; font-weight:700; color:#64748b; text-transform:uppercase; margin-bottom:4px;">Location</label>
                <input type="text" name="location" required style="width:100%; padding:8px; border:1px solid #cbd5e1; border-radius:6px; box-sizing:border-box;">
            </div>
            <div>
                <button type="submit" style="background:#334155; color:#fff; border:none; padding:9px 18px; border-radius:6px; font-weight:700; cursor:pointer;">Register Hospital</button>
            </div>
        </form>
    </div>

    <!-- PARTNER HOSPITAL BLOOD STATUS -->
    <h3 style="margin:0 0 12px 0; font-size:16px; font-weight:800; color:#0f172a;">Partner Hospital Blood Status</h3>
    <?php if (empty($hospitals)): ?>
        <div style="background:#fff; border:1px solid #e2e8f0; border-radius:8px; padding:24px; text-align:center; color:#64748b;">No hospitals registered under this chapter yet.</div>
    <?php else: ?>
        <div style="display:grid; grid-template-columns: repeat(auto-fit, minmax(280px, 1fr)); gap:16px;">
            <?php foreach ($hospitals as $h): ?>
                <div style="background:#fff; border:1px solid #e2e8f0; border-radius:8px; padding:18px;">
                    <div style="display:flex; justify-content:space-between; align-items:start;">
                        <div>
                            <strong style="font-size:15px; color:#0f172a;"><?php echo htmlspecialchars($h['hospital_name']); ?></strong>
                            <div style="font-size:12px; color:#64748b; margin-top:2px;"><?php echo htmlspecialchars($h['location']); ?></div>
                        </div>
                        <?php if ($h['pending_requests'] > 0): ?>
                            <span style="background:#fef3c7; color:#92400e; font-size:11px; font-weight:700; padding:3px 8px; border-radius:10px;"><?php echo $h['pending_requests']; ?> pending</span>
                        <?php endif; ?>
                    </div>
                    <div style="margin-top:12px; display:flex; justify-content:space-between; font-size:12px; color:#475569;">
                        <span>Login: <strong><?php echo htmlspecialchars($h['username']); ?></strong></span>
                        <span>Registered: <?php echo htmlspecialchars(bloodsync_format_date($h['created_at'])); ?></span>
                    </div>
                    <div style="margin-top:12px; padding-top:12px; border-top:1px solid #f1f5f9; display:flex; justify-content:space-between; align-items:center;">
                        <span style="font-size:12px; color:#64748b;">Current Blood Stock</span>
                        <?php $hospital_critical = $h['total_units'] < 20; ?>
                        <span style="font-size:13px; font-weight:800; color:<?php echo $hospital_critical ? '#dc2626' : '#16a34a'; ?>;"><?php echo (int)$h['total_units']; ?> units<?php echo $hospital_critical ? ' (Critical)' : ''; ?></span>
                    </div>
                    <div style="display:grid; grid-template-columns:repeat(auto-fit,minmax(55px,1fr)); gap:8px; margin-top:10px;">
                        <?php foreach ($h['stock'] as $type => $units): ?>
                            <div style="text-align:center; background:#f8fafc; border-radius:6px; padding:8px;">
                                <div style="font-size:11px; font-weight:700; color:#8b0000;"><?php echo htmlspecialchars($type); ?></div>
                                <div style="font-size:15px; font-weight:800; color:#0f172a;"><?php echo (int)$units; ?></div>
                            </div>
                        <?php endforeach; ?>
                    </div>
                    <button type="button" onclick='bsShowHospitalDetails(<?php echo json_encode($h, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP); ?>)' data-hospital='<?php echo json_encode($h, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP); ?>' style="margin-top:16px; background:#334155; color:#fff; border:none; padding:8px 12px; border-radius:6px; font-weight:700; cursor:pointer; width:100%;">View Details</button>
                </div>
            <?php endforeach; ?>
        </div>
    <?php endif; ?>

</div>

<div id="hospitalDetailsModal" style="display:none; position:fixed; top:0; left:0; width:100%; height:100%; background:rgba(15,23,42,0.4); backdrop-filter:blur(2px); z-index:1000; align-items:center; justify-content:center;">
    <div style="background:#fff; border-radius:8px; width:95%; max-width:820px; max-height:90vh; overflow-y:auto; padding:24px; box-shadow:0 20px 25px -5px rgba(0,0,0,0.1); position:relative;">
        <div style="display:flex; justify-content:space-between; align-items:center; margin-bottom:18px; border-bottom:1px solid #e2e8f0; padding-bottom:12px;">
            <h3 id="hospitalDetailsTitle" style="margin:0; font-size:18px; font-weight:800; color:#0f172a;">Hospital Details</h3>
            <button type="button" onclick="document.getElementById('hospitalDetailsModal').style.display='none'" style="background:none; border:none; font-size:20px; color:#64748b; cursor:pointer;">&times;</button>
        </div>
        <div id="hospitalDetailsContent" style="display:grid; grid-template-columns:repeat(auto-fit,minmax(220px,1fr)); gap:14px; font-size:13px;"></div>
        <div id="hospitalPasswordBox" style="display:none; margin-top:20px; border-top:1px solid #e2e8f0; padding-top:18px;">
            <?php if ($red_cross_verified): ?>
                <form method="POST" style="display:flex; gap:12px; align-items:end; flex-wrap:wrap; background:#f8fafc; border:1px solid #e2e8f0; border-radius:8px; padding:16px;">
                    <input type="hidden" name="action" value="update_hospital_password">
                    <input type="hidden" name="hospital_id" id="hospitalPasswordId" value="">
                    <div style="flex:1; min-width:180px;">
                        <label style="display:block; margin-bottom:4px; font-size:10px; font-weight:800; letter-spacing:0.5px; color:#64748b; text-transform:uppercase;">New Password</label>
                        <input type="text" name="new_password" id="hospitalPasswordInput" required style="width:100%; padding:8px 10px; border:1px solid #cbd5e1; border-radius:6px; font-size:14px; box-sizing:border-box;">
                    </div>
                    <button type="submit" style="background:#8b0000; color:#fff; border:none; padding:9px 16px; border-radius:6px; font-weight:700; cursor:pointer;">Save Password</button>
                </form>
            <?php else: ?>
                <form method="POST" style="display:flex; gap:12px; align-items:end; flex-wrap:wrap; background:#fff7ed; border:1px solid #fed7aa; border-radius:8px; padding:16px;">
                    <input type="hidden" name="action" value="verify_red_cross_access">
                    <div style="flex:1; min-width:180px;">
                        <label style="display:block; margin-bottom:4px; font-size:10px; font-weight:800; letter-spacing:0.5px; color:#7c2d12; text-transform:uppercase;">Verify Red Cross Access</label>
                        <input type="password" name="red_cross_password" placeholder="Enter Red Cross password" required style="width:100%; padding:8px 10px; border:1px solid #fdba74; border-radius:6px; font-size:14px; box-sizing:border-box;">
                    </div>
                    <button type="submit" style="background:#c2410c; color:#fff; border:none; padding:9px 16px; border-radius:6px; font-weight:700; cursor:pointer;">Verify</button>
                </form>
            <?php endif; ?>
        </div>
    </div>
</div>

<script>
window.redCrossVerified = <?php echo $red_cross_verified ? 'true' : 'false'; ?>;
window.refreshHospitalDetailsAfterVerification = function () {
    var modal = document.getElementById('hospitalDetailsModal');
    if (modal.style.display !== 'flex') return;
    var title = document.getElementById('hospitalDetailsTitle').textContent;
    if (title && title !== 'Hospital Details') {
        var buttons = document.querySelectorAll('button[onclick^="bsShowHospitalDetails"]');
        for (var i = 0; i < buttons.length; i++) {
            var onclick = buttons[i].getAttribute('onclick');
            if (onclick && onclick.indexOf(title) !== -1) {
                var hospitalData = buttons[i].getAttribute('data-hospital');
                if (hospitalData) {
                    bsShowHospitalDetails(JSON.parse(hospitalData));
                    break;
                }
            }
        }
    }
};
function bsShowHospitalDetails(hospital) {
    var fields = [
        ['Hospital Name', hospital.hospital_name],
        ['Username', hospital.username],
        ['Current Password', hospital.password],
        ['Location', hospital.location],
        ['Registered', window.bloodsyncFormatDate(hospital.created_at, true)],
        ['Current Blood Stock', hospital.total_units + ' units'],
        ['Pending Requests', hospital.pending_requests]
    ];

    if (!window.redCrossVerified) {
        fields = fields.map(function (field) {
            if (field[0] === 'Current Password') {
                return ['Current Password', 'Hidden — verify Red Cross access to view'];
            }
            return field;
        });
    }

    var detailsHtml = fields.map(function (field) {
        var value = field[1] === null || field[1] === undefined || field[1] === '' ? '—' : String(field[1]);
        return '<div style="border-bottom:1px solid #f1f5f9; padding-bottom:8px;"><span style="display:block; color:#64748b; font-size:10px; font-weight:700; text-transform:uppercase; margin-bottom:3px;">' + bsEscapeHtml(field[0]) + '</span><strong style="color:#0f172a;">' + bsEscapeHtml(value) + '</strong></div>';
    }).join('');

    document.getElementById('hospitalDetailsTitle').textContent = hospital.hospital_name || 'Hospital Details';
    document.getElementById('hospitalDetailsContent').innerHTML = detailsHtml;
    if (window.redCrossVerified) {
        document.getElementById('hospitalPasswordId').value = hospital.id;
        document.getElementById('hospitalPasswordInput').value = hospital.password || '';
    }
    document.getElementById('hospitalPasswordBox').style.display = 'block';
    document.getElementById('hospitalDetailsModal').style.display = 'flex';
}

function bsEscapeHtml(value) {
    return String(value).replace(/[&<>"']/g, function (character) {
        return {'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;','\'':'&#39;'}[character];
    });
}
</script>

</main> <!-- Close Main Container opened in header.php -->
</div> <!-- Close Body Wrapper Container opened in header.php -->

</body>
</html>
