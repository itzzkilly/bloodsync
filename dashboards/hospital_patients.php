<?php
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

if (!isset($_SESSION['username']) || ($_SESSION['role'] ?? '') !== 'hospital') {
    echo "<script>alert('Unauthorized access. Please log in as a hospital.'); window.location='../index.php';</script>";
    exit();
}

require_once "../config/db.php";
require_once "../includes/blood_request_helpers.php";

$username = $_SESSION['username'];
$page_title = "Hospital Patients";
$hospital_id = 0;
$hospital_name = 'Partner Hospital';
$patient_requests = [];
$load_error = '';

try {
    $hospital_stmt = $pdo->prepare("SELECT id, hospital_name FROM hospitals WHERE username = ? LIMIT 1");
    $hospital_stmt->execute([$username]);
    $hospital = $hospital_stmt->fetch();
    if ($hospital) {
        $hospital_id = (int)$hospital['id'];
        $hospital_name = $hospital['hospital_name'];
    }

    if ($hospital_id > 0) {
        bloodsync_ensure_hospital_patient_request_schema($pdo);
        $patient_stmt = $pdo->prepare("SELECT r.id, r.patient_name, r.patient_number, r.room_number, r.blood_type, r.quantity, r.component, r.urgency, r.municipality, r.barangay, r.created_at, COUNT(bu.id) AS transfused_units FROM hospital_patient_requests r LEFT JOIN blood_units bu ON bu.hospital_patient_request_id = r.id WHERE r.hospital_id = ? GROUP BY r.id, r.patient_name, r.patient_number, r.room_number, r.blood_type, r.quantity, r.component, r.urgency, r.municipality, r.barangay, r.created_at ORDER BY r.created_at DESC");
        $patient_stmt->execute([$hospital_id]);
        $patient_requests = $patient_stmt->fetchAll();
    }
} catch (PDOException $e) {
    $load_error = 'Patient records are unavailable. Check that the patient-request database migration has been applied.';
}

include_once "../includes/header.php";
?>

<div style="padding:24px; flex:1;">
    <div style="display:flex; justify-content:space-between; align-items:center; gap:16px; flex-wrap:wrap; margin-bottom:20px;">
        <div>
            <h2 style="margin:0; color:#0f172a; font-size:20px;">Patients Who Need Blood</h2>
            <p style="margin:5px 0 0; color:#64748b; font-size:13px;"><?php echo htmlspecialchars($hospital_name); ?> patient request records</p>
        </div>
        <a href="hospital.php" style="background:#475569; color:#fff; text-decoration:none; padding:9px 16px; border-radius:6px; font-size:12px; font-weight:700;">Back to Hospital Dashboard</a>
    </div>

    <?php if ($load_error): ?>
        <div style="background:#fef2f2; border-left:4px solid #dc2626; color:#b91c1c; padding:12px 16px; border-radius:6px; font-size:13px; font-weight:600;">
            <?php echo htmlspecialchars($load_error); ?>
        </div>
    <?php else: ?>
        <div style="background:#fff; border:1px solid #e2e8f0; border-radius:8px; overflow-x:auto;">
            <table style="width:100%; border-collapse:collapse; text-align:left; font-size:13px;">
                <thead>
                    <tr style="background:#f8fafc; border-bottom:2px solid #e2e8f0; color:#475569; text-transform:uppercase; font-size:11px;">
                        <th style="padding:12px 16px;">Patient</th>
                        <th style="padding:12px 16px;">Patient #</th>
                        <th style="padding:12px 16px;">Room #</th>
                        <th style="padding:12px 16px;">Municipality</th>
                        <th style="padding:12px 16px;">Barangay</th>
                        <th style="padding:12px 16px;">Blood Type</th>
                        <th style="padding:12px 16px;">Component</th>
                        <th style="padding:12px 16px;">Urgency</th>
                        <th style="padding:12px 16px;">Units Recorded / Needed</th>
                        <th style="padding:12px 16px;">Request Date</th>
                    </tr>
                </thead>
                <tbody>
                    <?php if (empty($patient_requests)): ?>
                        <tr><td colspan="10" style="padding:24px; text-align:center; color:#64748b;">No patient blood requests recorded.</td></tr>
                    <?php else: foreach ($patient_requests as $patient): ?>
                        <tr style="border-bottom:1px solid #f1f5f9;">
                            <td style="padding:11px 16px; font-weight:700; color:#0f172a;"><?php echo htmlspecialchars($patient['patient_name']); ?></td>
                            <td style="padding:11px 16px;"><?php echo htmlspecialchars($patient['patient_number'] ?? '—'); ?></td>
                            <td style="padding:11px 16px;"><?php echo htmlspecialchars($patient['room_number'] ?? '—'); ?></td>
                            <td style="padding:11px 16px;"><?php echo htmlspecialchars($patient['municipality']); ?></td>
                            <td style="padding:11px 16px;"><?php echo htmlspecialchars($patient['barangay']); ?></td>
                            <td style="padding:11px 16px; font-weight:800; color:#8b0000;"><?php echo htmlspecialchars($patient['blood_type']); ?></td>
                            <td style="padding:11px 16px;"><?php echo htmlspecialchars($patient['component'] ?? 'Whole Blood'); ?></td>
                            <td style="padding:11px 16px;"><span style="padding:3px 8px; border-radius:10px; font-size:11px; font-weight:700; background:<?php echo ($patient['urgency'] ?? 'Routine') === 'Emergency' ? '#fee2e2' : '#e2e8f0'; ?>; color:<?php echo ($patient['urgency'] ?? 'Routine') === 'Emergency' ? '#991b1b' : '#475569'; ?>;"><?php echo htmlspecialchars($patient['urgency'] ?? 'Routine'); ?></span></td>
                            <td style="padding:11px 16px;"><?php echo (int)$patient['transfused_units']; ?> / <?php echo (int)$patient['quantity']; ?></td>
                            <td style="padding:11px 16px; color:#64748b;"><?php echo htmlspecialchars(bloodsync_format_date($patient['created_at'] ?? null, true)); ?></td>
                        </tr>
                    <?php endforeach; endif; ?>
                </tbody>
            </table>
        </div>
    <?php endif; ?>
</div>

</main>
</div>
</body>
</html>
