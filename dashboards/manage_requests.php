<?php
// manage_requests.php
if (session_status() === PHP_SESSION_NONE) { session_start(); }

$user_role = $_SESSION['role'] ?? '';
if (!isset($_SESSION['username']) || !in_array($user_role, ['chapter', 'hospital'])) {
    echo "<script>alert('Unauthorized access. Please log in.'); window.location='../index.php';</script>";
    exit();
}

require_once "../config/db.php";
require_once "../includes/blood_request_helpers.php";
require_once "../includes/blood_unit_helpers.php";
require_once "../includes/guimaras_locations.php";
require_once "../includes/critical_stock_helpers.php";
require_once "../includes/address_helpers.php";
bloodsync_ensure_blood_request_approval_schema($pdo);
bloodsync_ensure_critical_stock_schema($pdo);

$username    = $_SESSION['username'];
$chapter_id  = $_SESSION['chapter_id'] ?? null;
$page_title  = "Manage Requests";
$blood_types = ['A+','A-','B+','B-','AB+','AB-','O+','O-'];
$guimaras_barangays = bloodsync_guimaras_barangays();
$uses_guimaras_addresses = false;
$success_msg = "";
$error_msg   = "";
if ($user_role === 'hospital' && empty($_SESSION['hospital_transfusion_csrf'])) {
    $_SESSION['hospital_transfusion_csrf'] = bin2hex(random_bytes(32));
}
$transfusion_csrf_token = $_SESSION['hospital_transfusion_csrf'] ?? '';

// Resolve chapter_id if missing from session
if (!$chapter_id) {
    try {
        $ch_stmt = $pdo->prepare("SELECT id FROM chapters WHERE username = ? OR name LIKE ? LIMIT 1");
        $ch_stmt->execute([$username, "%{$username}%"]);
        $ch_data = $ch_stmt->fetch();
        $chapter_id = $ch_data['id'] ?? 1;
    } catch (PDOException $e) {
        $chapter_id = 1;
    }
}

/* =========================================================================
   HOSPITAL VIEW — submit a request to your linked chapter, view own history
   ========================================================================= */
if ($user_role === 'hospital') {
    $page_title = "Request Blood Units";

    $h_stmt = $pdo->prepare("SELECT * FROM hospitals WHERE username = ? LIMIT 1");
    $h_stmt->execute([$username]);
    $hospital = $h_stmt->fetch();

    if (!$hospital) {
        $error_msg = "Hospital record not found.";
    } else {
        $hospital_id = $hospital['id'];
        bloodsync_ensure_hospital_patient_request_schema($pdo);
        // Use assigned chapter_id instead of chapter_username string
        $hospital_chapter_id = $hospital['chapter_id'] ?? $chapter_id;
        if (!empty($hospital['chapter_id'])) {
            try {
                $chapter_location_stmt = $pdo->prepare("SELECT username FROM chapters WHERE id = ? LIMIT 1");
                $chapter_location_stmt->execute([$hospital['chapter_id']]);
                $uses_guimaras_addresses = strtolower((string)$chapter_location_stmt->fetchColumn()) === 'guimaras';
            } catch (PDOException $e) {
                $error_msg = "Unable to determine the chapter address settings.";
            }
        }

        if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'submit_request') {
            $blood_type = $_POST['blood_type'] ?? '';
            $units      = $_POST['units'] ?? 0;
            $component  = $_POST['component'] ?? 'Whole Blood';
            $urgency    = $_POST['urgency'] ?? 'Routine';
            try {
                bloodsync_submit_chapter_requisition($pdo, $hospital_chapter_id, $hospital_id, $blood_type, $units, $component, $urgency);
                    // Retrieve destination chapter username for notification routing
                    $c_notif = $pdo->prepare("SELECT username FROM chapters WHERE id = ? LIMIT 1");
                    $c_notif->execute([$hospital_chapter_id]);
                    $dest_chapter_user = $c_notif->fetchColumn() ?: 'guimaras';

                    $notif = $pdo->prepare("INSERT INTO notifications (recipient_type, recipient_username, title, message, type) VALUES ('chapter', ?, 'New Blood Request', ?, 'request')");
                    $notif->execute([$dest_chapter_user, ($hospital['hospital_name'] ?? $username) . " submitted a {$urgency} request for {$units} unit(s) of {$blood_type}."]);

                    header("Location: manage_requests.php?submitted=1");
                    exit();
            } catch (InvalidArgumentException $e) {
                $error_msg = $e->getMessage();
            } catch (PDOException $e) {
                $error_msg = "Database error: " . $e->getMessage();
            }
        } elseif ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'create_patient_request') {
            try {
                $urgency = $_POST['urgency'] ?? 'Routine';
                $addressCodes = [
                    'region_code' => trim($_POST['region_code'] ?? ''),
                    'province_code' => trim($_POST['province_code'] ?? ''),
                    'citymun_code' => trim($_POST['citymun_code'] ?? ''),
                    'barangay_code' => trim($_POST['barangay_code'] ?? ''),
                ];
                $addressValidation = bloodsync_validate_address($addressCodes);
                if (!$addressValidation['valid']) {
                    throw new InvalidArgumentException($addressValidation['error']);
                }
                bloodsync_create_hospital_patient_request(
                    $pdo,
                    $hospital_id,
                    $_POST['patient_name'] ?? '',
                    $_POST['blood_type'] ?? '',
                    $_POST['quantity'] ?? 0,
                    $addressValidation['citymun_name'],
                    $addressValidation['barangay_name'],
                    $_POST['component'] ?? 'Whole Blood',
                    $_POST['patient_number'] ?? '',
                    $_POST['room_number'] ?? '',
                    $addressCodes,
                    $urgency
                );
                header("Location: manage_requests.php?patient_request=1");
                exit();
            } catch (InvalidArgumentException $e) {
                $error_msg = $e->getMessage();
            } catch (PDOException $e) {
                $error_msg = "Database error: " . $e->getMessage();
            }
        } elseif ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'record_transfusion') {
            try {
                $submitted_token = is_string($_POST['csrf_token'] ?? null) ? $_POST['csrf_token'] : '';
                if (!hash_equals($transfusion_csrf_token, $submitted_token)) {
                    throw new InvalidArgumentException('Your form session expired. Reload the page and try again.');
                }
                $bag_count = filter_var($_POST['bag_count'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
                $serial_numbers = $_POST['serial_numbers'] ?? null;
                if ($bag_count === false || !is_array($serial_numbers) || count($serial_numbers) !== $bag_count) {
                    throw new InvalidArgumentException('Choose a bag count and select exactly that many blood unit serial numbers.');
                }
                bloodsync_record_hospital_transfusions(
                    $pdo,
                    $hospital_id,
                    $_POST['patient_request_id'] ?? 0,
                    $serial_numbers,
                    $username
                );
                header("Location: manage_requests.php?transfused=1");
                exit();
            } catch (PDOException $e) {
                error_log('Hospital transfusion recording failed: ' . $e->getMessage());
                $error_msg = 'Unable to record the transfused bags. Please try again.';
            } catch (InvalidArgumentException $e) {
                $error_msg = $e->getMessage();
            } catch (RuntimeException $e) {
                $error_msg = $e->getMessage();
            }
        } elseif ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'mark_delivered') {
            $req_id = (int)($_POST['id'] ?? 0);
            try {
                $pdo->beginTransaction();
                $r_stmt = $pdo->prepare("SELECT * FROM blood_requests WHERE id = ? AND hospital_id = ? FOR UPDATE");
                $r_stmt->execute([$req_id, $hospital_id]);
                $req = $r_stmt->fetch();

                if (!$req || !in_array($req['status'], ['Shipped', 'Partially Approved'], true)) {
                    throw new RuntimeException("Only shipped units can be marked as delivered.");
                }

                $shipped_stmt = $pdo->prepare("SELECT id FROM blood_units WHERE blood_request_id = ? AND hospital_id = ? AND status = 'Shipped' FOR UPDATE");
                $shipped_stmt->execute([$req_id, $hospital_id]);
                $shipped_unit_ids = array_map('intval', $shipped_stmt->fetchAll(PDO::FETCH_COLUMN));
                $shipped_count = count($shipped_unit_ids);
                if ($shipped_count === 0) {
                    throw new RuntimeException("There are no shipped units awaiting delivery confirmation.");
                }

                $deliver_stmt = $pdo->prepare("UPDATE blood_units SET status = 'Delivered' WHERE blood_request_id = ? AND hospital_id = ? AND status = 'Shipped'");
                $deliver_stmt->execute([$req_id, $hospital_id]);
                if ($deliver_stmt->rowCount() !== $shipped_count) {
                    throw new RuntimeException("The shipped units changed before delivery could be confirmed. Please try again.");
                }

                $upsert = $pdo->prepare("
                    INSERT INTO hospital_inventory (hospital_id, blood_type, units) VALUES (?, ?, ?)
                    ON DUPLICATE KEY UPDATE units = units + VALUES(units)
                ");
                $upsert->execute([$hospital_id, $req['blood_type'], $shipped_count]);
                bloodsync_reconcile_hospital_critical_stock($pdo, $hospital_id);

                $remaining_stmt = $pdo->prepare("SELECT GREATEST(r.units - COALESCE(SUM(bru.quantity), 0), 0) FROM blood_requests r LEFT JOIN blood_request_units bru ON bru.request_id = r.id WHERE r.id = ? GROUP BY r.id, r.units");
                $remaining_stmt->execute([$req_id]);
                $remaining_units = (int)$remaining_stmt->fetchColumn();
                if ($remaining_units === 0) {
                    $pdo->prepare("UPDATE blood_requests SET status = 'Delivered' WHERE id = ? AND hospital_id = ?")
                        ->execute([$req_id, $hospital_id]);
                }

                $c_notif = $pdo->prepare("SELECT username FROM chapters WHERE id = ? LIMIT 1");
                $c_notif->execute([$req['chapter_id']]);
                $dest_chapter_user = $c_notif->fetchColumn() ?: 'guimaras';

                $notif = $pdo->prepare("INSERT INTO notifications (recipient_type, recipient_username, title, message, type) VALUES ('chapter', ?, 'Blood Delivered', ?, 'success')");
                $notif->execute([$dest_chapter_user, htmlspecialchars($hospital['hospital_name'] ?? $username) . " confirmed delivery of {$shipped_count} unit(s) of {$req['blood_type']}." . ($remaining_units > 0 ? " {$remaining_units} requested unit(s) remain pending." : '')]);

                $pdo->commit();
                header("Location: manage_requests.php?delivered=1");
                exit();
            } catch (Throwable $e) {
                if ($pdo->inTransaction()) {
                    $pdo->rollBack();
                }
                $error_msg = $e instanceof PDOException ? "Database error: " . $e->getMessage() : $e->getMessage();
            }
        }

        $my_requests = [];
        try {
            $stmt = $pdo->prepare("SELECT * FROM blood_requests WHERE hospital_id = ? ORDER BY created_at DESC");
            $stmt->execute([$hospital_id]);
            $my_requests = $stmt->fetchAll();
        } catch (PDOException $e) { $my_requests = []; }

        $request_serials = [];
        if (!empty($my_requests)) {
            try {
                $request_ids = array_map('intval', array_column($my_requests, 'id'));
                $request_placeholders = implode(',', array_fill(0, count($request_ids), '?'));
                $approval_stmt = $pdo->prepare("SELECT bru.request_id, COALESCE(SUM(bru.quantity), 0) AS approved_units, COALESCE(SUM(CASE WHEN bu.status = 'Shipped' THEN bru.quantity ELSE 0 END), 0) AS shipped_units FROM blood_request_units bru LEFT JOIN blood_units bu ON bu.id = bru.blood_unit_id WHERE bru.request_id IN ($request_placeholders) GROUP BY bru.request_id");
                $approval_stmt->execute($request_ids);
                while ($approval_row = $approval_stmt->fetch()) {
                    foreach ($my_requests as &$request_row) {
                        if ((int)$request_row['id'] === (int)$approval_row['request_id']) {
                            $request_row['approved_units'] = (int)$approval_row['approved_units'];
                            $request_row['shipped_units'] = (int)$approval_row['shipped_units'];
                            break;
                        }
                    }
                    unset($request_row);
                }
                foreach ($my_requests as &$request_row) {
                    $request_row['approved_units'] = (int)($request_row['approved_units'] ?? 0);
                    $request_row['shipped_units'] = (int)($request_row['shipped_units'] ?? 0);
                    $request_row['remaining_units'] = max(0, (int)$request_row['units'] - $request_row['approved_units']);
                }
                unset($request_row);

                $serial_stmt = $pdo->prepare("SELECT bru.request_id, bu.serial_number FROM blood_request_units bru JOIN blood_units bu ON bu.id = bru.blood_unit_id WHERE bru.request_id IN ($request_placeholders) ORDER BY bru.request_id, bru.id");
                $serial_stmt->execute($request_ids);
                while ($serial_row = $serial_stmt->fetch()) {
                    $request_serials[(int)$serial_row['request_id']][] = $serial_row['serial_number'];
                }
            } catch (PDOException $e) {
                $request_serials = [];
            }
        }

        $patient_requests = [];
        try {
            $stmt = $pdo->prepare("SELECT r.id, r.patient_name, r.patient_number, r.room_number, r.blood_type, r.quantity, r.component, r.urgency, r.municipality, r.barangay, r.created_at, SUM(CASE WHEN bu.status = 'Transfused' THEN 1 ELSE 0 END) AS transfused_units, SUM(CASE WHEN bu.status IN ('Delivered', 'Transfused') THEN 1 ELSE 0 END) AS received_units, GROUP_CONCAT(CASE WHEN bu.status IN ('Delivered', 'Transfused') THEN bu.serial_number END ORDER BY bu.serial_number SEPARATOR ',') AS serial_numbers FROM hospital_patient_requests r LEFT JOIN blood_units bu ON bu.hospital_patient_request_id = r.id WHERE r.hospital_id = ? GROUP BY r.id, r.patient_name, r.patient_number, r.room_number, r.blood_type, r.quantity, r.component, r.urgency, r.municipality, r.barangay, r.created_at ORDER BY r.created_at DESC");
            $stmt->execute([$hospital_id]);
            $patient_requests = $stmt->fetchAll();
        } catch (PDOException $e) { $patient_requests = []; }
        $previous_municipalities = [];
        $previous_barangays = [];
        foreach ($patient_requests as $patient_request) {
            $municipality = trim((string)($patient_request['municipality'] ?? ''));
            $barangay = trim((string)($patient_request['barangay'] ?? ''));
            if ($municipality !== '' && !in_array($municipality, $previous_municipalities, true)) {
                $previous_municipalities[] = $municipality;
            }
            if ($barangay !== '' && !in_array($barangay, $previous_barangays, true)) {
                $previous_barangays[] = $barangay;
            }
        }

        $delivered_units = [];
        try {
            $delivered_stmt = $pdo->prepare("SELECT serial_number, blood_type, component FROM blood_units WHERE hospital_id = ? AND status = 'Delivered' AND expiration_date >= CURDATE() ORDER BY serial_number ASC");
            $delivered_stmt->execute([$hospital_id]);
            $delivered_units = $delivered_stmt->fetchAll();
        } catch (PDOException $e) { $delivered_units = []; }
    }

    include_once "../includes/header.php";
    ?>

    <div style="padding: 24px; flex: 1;">

        <?php if ($success_msg || isset($_GET['submitted']) || isset($_GET['delivered']) || isset($_GET['transfused']) || isset($_GET['patient_request'])): ?>
            <div role="status" aria-live="polite" style="background:#f0fdf4; border-left:4px solid #16a34a; color:#15803d; padding:12px 16px; border-radius:6px; margin-bottom:20px; font-size:14px; font-weight:600;">
                ✓ <?php
                    if ($success_msg) {
                        echo htmlspecialchars($success_msg);
                    } elseif (isset($_GET['submitted'])) {
                        echo 'Blood request submitted to your Red Cross chapter.';
                    } elseif (isset($_GET['delivered'])) {
                        echo 'Delivery confirmed. Your facility stock has been updated.';
                    } elseif (isset($_GET['patient_request'])) {
                        echo 'Patient request recorded for the hospital blood station.';
                    } else {
                        echo 'Transfused blood unit recorded and hospital stock updated.';
                    }
                ?>
            </div>
        <?php endif; ?>
        <?php if ($error_msg): ?>
            <div role="alert" style="background:#fef2f2; border-left:4px solid #dc2626; color:#b91c1c; padding:12px 16px; border-radius:6px; margin-bottom:20px; font-size:14px; font-weight:600;">⚠ <?php echo htmlspecialchars($error_msg); ?></div>
        <?php endif; ?>

        <div style="background:#fff; border:1px solid #e2e8f0; border-radius:8px; padding:20px; margin-bottom:24px;">
            <h3 style="margin:0 0 14px; font-size:15px; font-weight:800; color:#0f172a;">Blood Station Patient Request</h3>
            <?php if (isset($_GET['patient_request'])): ?><p style="color:#15803d; font-size:13px; font-weight:700;">Patient request recorded.</p><?php endif; ?>
            <form method="POST" style="display:grid; grid-template-columns:repeat(auto-fit,minmax(170px,1fr)); gap:12px; align-items:end;">
                <input type="hidden" name="action" value="create_patient_request">
                <label style="font-size:11px; font-weight:700; color:#64748b; text-transform:uppercase;">Patient name
                    <input type="text" name="patient_name" maxlength="255" required style="display:block; width:100%; margin-top:4px; padding:8px; border:1px solid #cbd5e1; border-radius:6px; box-sizing:border-box;">
                </label>
                <label style="font-size:11px; font-weight:700; color:#64748b; text-transform:uppercase;">Patient number
                    <input type="text" name="patient_number" maxlength="100" required style="display:block; width:100%; margin-top:4px; padding:8px; border:1px solid #cbd5e1; border-radius:6px; box-sizing:border-box;">
                </label>
                <label style="font-size:11px; font-weight:700; color:#64748b; text-transform:uppercase;">Room number
                    <input type="text" name="room_number" maxlength="100" required style="display:block; width:100%; margin-top:4px; padding:8px; border:1px solid #cbd5e1; border-radius:6px; box-sizing:border-box;">
                </label>
                <label style="font-size:11px; font-weight:700; color:#64748b; text-transform:uppercase;">Blood type
                    <select name="blood_type" required style="display:block; width:100%; margin-top:4px; padding:8px; border:1px solid #cbd5e1; border-radius:6px;">
                        <?php foreach ($blood_types as $type): ?><option value="<?php echo $type; ?>"><?php echo $type; ?></option><?php endforeach; ?>
                    </select>
                </label>
                <label style="font-size:11px; font-weight:700; color:#64748b; text-transform:uppercase;">Quantity
                    <input type="number" name="quantity" min="1" required style="display:block; width:100%; margin-top:4px; padding:8px; border:1px solid #cbd5e1; border-radius:6px; box-sizing:border-box;">
                </label>
                <label style="font-size:11px; font-weight:700; color:#64748b; text-transform:uppercase;">Blood component
                    <select name="component" required style="display:block; width:100%; margin-top:4px; padding:8px; border:1px solid #cbd5e1; border-radius:6px;">
                        <?php foreach (bloodsync_request_components() as $component_option): ?><option value="<?php echo htmlspecialchars($component_option); ?>"><?php echo htmlspecialchars($component_option); ?></option><?php endforeach; ?>
                    </select>
                </label>
                <label style="font-size:11px; font-weight:700; color:#64748b; text-transform:uppercase;">Request urgency
                    <select name="urgency" required style="display:block; width:100%; margin-top:4px; padding:8px; border:1px solid #cbd5e1; border-radius:6px;">
                        <option value="Routine" selected>Routine</option>
                        <option value="Emergency">Emergency</option>
                    </select>
                </label>
                <label style="font-size:11px; font-weight:700; color:#64748b; text-transform:uppercase;">Region
                    <select id="patientRegion" name="region_code" required style="display:block;width:100%;margin-top:4px;padding:8px;border:1px solid #cbd5e1;border-radius:6px;"><option value="">Select Region</option></select>
                </label>
                <label style="font-size:11px; font-weight:700; color:#64748b; text-transform:uppercase;">Province
                    <select id="patientProvince" name="province_code" required disabled style="display:block;width:100%;margin-top:4px;padding:8px;border:1px solid #cbd5e1;border-radius:6px;"><option value="">Select Region First</option></select>
                </label>
                <label style="font-size:11px; font-weight:700; color:#64748b; text-transform:uppercase;">City / Municipality
                    <select id="patientCityMun" name="citymun_code" required disabled style="display:block;width:100%;margin-top:4px;padding:8px;border:1px solid #cbd5e1;border-radius:6px;"><option value="">Select Province First</option></select>
                </label>
                <label style="font-size:11px; font-weight:700; color:#64748b; text-transform:uppercase;">Barangay
                    <select id="patientBarangay" name="barangay_code" required disabled style="display:block;width:100%;margin-top:4px;padding:8px;border:1px solid #cbd5e1;border-radius:6px;"><option value="">Select City/Municipality First</option></select>
                </label>
                <button type="submit" style="background:#8b0000; color:#fff; border:0; padding:9px 18px; border-radius:6px; font-weight:700; cursor:pointer;">Save patient request</button>
            </form>
        </div>

        <script src="../assets/js/address_dropdowns.js"></script>
        <script>
        window.BloodSyncAddressBase = '../address/';
        initBloodSyncAddressDropdowns('patient').catch(function (error) {
            console.error(error);
            alert('Philippine address data could not be loaded.');
        });

        const deliveredTransfusionUnits = <?php echo json_encode($delivered_units, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP); ?>;
        document.addEventListener('DOMContentLoaded', function () {
            const patientRequestSelect = document.getElementById('patientRequestSelect');
            const transfusionSerialInput = document.getElementById('transfusionSerialInput');
            const transfusionSerialHint = document.getElementById('transfusionSerialHint');
            const patientRequestSearch = document.getElementById('patientRequestSearch');
            const transfusionBagCount = document.getElementById('transfusionBagCount');
            const transfusionForm = document.getElementById('recordTransfusionForm');
            const patientOptions = Array.from(patientRequestSelect.options).slice(1).map(function (option) {
                return {
                    value: option.value,
                    label: option.textContent,
                    bloodType: option.dataset.bloodType,
                    component: option.dataset.component,
                    remaining: parseInt(option.dataset.remaining || '0', 10),
                    search: option.dataset.search || ''
                };
            });
            function renderPatientOptions(query) {
                const normalizedQuery = query.trim().toLowerCase();
                patientRequestSelect.innerHTML = '<option value="">Select patient request</option>';
                patientOptions.filter(function (patient) {
                    return !normalizedQuery || patient.search.indexOf(normalizedQuery) !== -1;
                }).forEach(function (patient) {
                    const option = document.createElement('option');
                    option.value = patient.value;
                    option.textContent = patient.label;
                    option.dataset.bloodType = patient.bloodType;
                    option.dataset.component = patient.component;
                    option.dataset.remaining = String(patient.remaining);
                    patientRequestSelect.appendChild(option);
                });
            }
            patientRequestSearch.addEventListener('input', function () {
                renderPatientOptions(this.value);
                transfusionSerialInput.innerHTML = '';
                transfusionSerialInput.disabled = true;
                transfusionBagCount.value = '';
                transfusionBagCount.disabled = true;
                transfusionSerialHint.textContent = 'Select a patient request to see matching delivered serial numbers.';
            });
            patientRequestSelect.addEventListener('change', function () {
                const selectedOption = this.options[this.selectedIndex];
                const bloodType = selectedOption.dataset.bloodType || '';
                const component = selectedOption.dataset.component || '';
                const remaining = parseInt(selectedOption.dataset.remaining || '0', 10);
                const matchingUnits = deliveredTransfusionUnits.filter(function (unit) {
                    return unit.blood_type === bloodType && unit.component === component;
                });
                transfusionSerialInput.innerHTML = '';
                matchingUnits.forEach(function (unit) {
                    const option = document.createElement('option');
                    option.value = String(unit.serial_number);
                    option.textContent = String(unit.serial_number);
                    transfusionSerialInput.appendChild(option);
                });
                const maxBags = Math.min(matchingUnits.length, remaining);
                transfusionSerialInput.disabled = maxBags === 0;
                transfusionBagCount.max = String(maxBags);
                transfusionBagCount.disabled = maxBags === 0;
                transfusionSerialHint.textContent = maxBags
                    ? maxBags + ' matching delivered bag(s) available; select the same number of serials as the bag count.'
                    : 'No unassigned delivered unit matches this patient request.';
            });
            transfusionForm.addEventListener('submit', function (event) {
                if (transfusionSerialInput.selectedOptions.length !== parseInt(transfusionBagCount.value || '0', 10)) {
                    event.preventDefault();
                    alert('Select exactly the number of serials entered for the bag count.');
                }
            });
        });
        </script>

        <div style="background:#fff; border:1px solid #e2e8f0; border-radius:8px; padding:20px; margin-bottom:24px;">
            <h3 style="margin:0 0 14px 0; font-size:15px; font-weight:800; color:#0f172a;">Submit a Blood Requisition</h3>
            <form method="POST">
                <input type="hidden" name="action" value="submit_request">

                <h4 style="margin:0 0 10px 0; font-size:12px; font-weight:800; color:#8b0000; text-transform:uppercase;">Blood Needed</h4>
                <div style="display:grid; grid-template-columns: repeat(auto-fit, minmax(150px, 1fr)); gap:14px; align-items:end; margin-bottom:16px;">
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
                        <label style="display:block; font-size:11px; font-weight:700; color:#64748b; text-transform:uppercase; margin-bottom:4px;">Blood Component</label>
                        <select name="component" required style="width:100%; padding:8px; border:1px solid #cbd5e1; border-radius:6px;">
                            <?php foreach (bloodsync_request_components() as $component_option): ?><option value="<?php echo htmlspecialchars($component_option); ?>"><?php echo htmlspecialchars($component_option); ?></option><?php endforeach; ?>
                        </select>
                    </div>
                    <div>
                        <label style="display:block; font-size:11px; font-weight:700; color:#64748b; text-transform:uppercase; margin-bottom:4px;">Request Urgency</label>
                        <select name="urgency" required style="width:100%; padding:8px; border:1px solid #cbd5e1; border-radius:6px;">
                            <option value="Routine" selected>Routine</option>
                            <option value="Emergency">Emergency</option>
                        </select>
                    </div>
                </div>

                <button type="submit" style="background:#8b0000; color:#fff; border:none; padding:9px 18px; border-radius:6px; font-weight:700; cursor:pointer;">Submit Request</button>
            </form>
        </div>

        <div style="display:grid; grid-template-columns:repeat(auto-fit,minmax(280px,1fr)); gap:20px; margin-bottom:24px;">
            <section style="background:#fff; border:1px solid #e2e8f0; border-radius:8px; padding:20px;">
                <h3 style="margin:0 0 14px; font-size:15px; font-weight:800; color:#0f172a;">Record Transfused Bags</h3>
                <form method="POST" id="recordTransfusionForm" style="display:grid; gap:12px;">
                    <input type="hidden" name="action" value="record_transfusion">
                    <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($transfusion_csrf_token, ENT_QUOTES, 'UTF-8'); ?>">
                    <label style="font-size:12px; font-weight:700; color:#475569;">Search patient
                        <input type="search" id="patientRequestSearch" placeholder="Search by patient name or patient number" style="display:block; width:100%; margin-top:4px; padding:8px; border:1px solid #cbd5e1; border-radius:6px; box-sizing:border-box;">
                    </label>
                    <label style="font-size:12px; font-weight:700; color:#475569;">Patient request
                        <select name="patient_request_id" id="patientRequestSelect" required style="display:block; width:100%; margin-top:4px; padding:8px; border:1px solid #cbd5e1; border-radius:6px;">
                            <option value="">Select patient request</option>
                            <?php foreach ($patient_requests as $patient_request): if ((int)$patient_request['transfused_units'] < (int)$patient_request['quantity']): ?>
                                <option value="<?php echo (int)$patient_request['id']; ?>" data-blood-type="<?php echo htmlspecialchars($patient_request['blood_type'], ENT_QUOTES); ?>" data-component="<?php echo htmlspecialchars($patient_request['component'] ?? 'Whole Blood', ENT_QUOTES); ?>" data-remaining="<?php echo max(0, (int)$patient_request['quantity'] - (int)$patient_request['transfused_units']); ?>" data-search="<?php echo htmlspecialchars(strtolower($patient_request['patient_name'] . ' ' . ($patient_request['patient_number'] ?? '')), ENT_QUOTES); ?>"><?php echo htmlspecialchars($patient_request['patient_name'] . ' — ' . ($patient_request['patient_number'] ?: 'No patient number') . ' · ' . $patient_request['blood_type'] . ' (' . $patient_request['transfused_units'] . '/' . $patient_request['quantity'] . ')'); ?></option>
                            <?php endif; endforeach; ?>
                        </select>
                    </label>
                    <label style="font-size:12px; font-weight:700; color:#475569;">Number of bags
                        <input type="number" id="transfusionBagCount" name="bag_count" min="1" required disabled style="display:block; width:100%; margin-top:4px; padding:8px; border:1px solid #cbd5e1; border-radius:6px; box-sizing:border-box;">
                    </label>
                    <label style="font-size:12px; font-weight:700; color:#475569;">Select matching serial number(s)
                        <select name="serial_numbers[]" id="transfusionSerialInput" required multiple size="5" disabled style="display:block; width:100%; margin-top:4px; padding:8px; border:1px solid #cbd5e1; border-radius:6px; box-sizing:border-box;"></select>
                        <small id="transfusionSerialHint" style="display:block; margin-top:4px; color:#64748b; font-size:11px;">Select a patient request to see matching delivered serial numbers.</small>
                    </label>
                    <button type="submit" style="justify-self:start; background:#0369a1; color:#fff; border:0; padding:9px 18px; border-radius:6px; font-weight:700; cursor:pointer;">Record transfused bags</button>
                </form>
            </section>
        </div>

        <h3 style="margin:0 0 12px; font-size:16px; font-weight:800; color:#0f172a;">Hospital Patient Requests</h3>
        <div style="background:#fff; border:1px solid #e2e8f0; border-radius:8px; overflow-x:auto; margin-bottom:24px;">
            <table style="width:100%; border-collapse:collapse; text-align:left; font-size:13px;">
                <thead><tr style="background:#f8fafc; text-transform:uppercase; font-size:12px; color:#475569;"><th style="padding:10px 14px;">Patient</th><th style="padding:10px 14px;">Patient #</th><th style="padding:10px 14px;">Room #</th><th style="padding:10px 14px;">Municipality</th><th style="padding:10px 14px;">Barangay</th><th style="padding:10px 14px;">Type</th><th style="padding:10px 14px;">Component</th><th style="padding:10px 14px;">Urgency</th><th style="padding:10px 14px;">Units recorded / requested</th><th style="padding:10px 14px;">Action</th></tr></thead>
                <tbody>
                    <?php if (!$patient_requests): ?><tr><td colspan="10" style="padding:16px; text-align:center; color:#64748b;">No patient requests recorded.</td></tr>
                    <?php else: foreach ($patient_requests as $patient_request): ?>
                        <tr style="border-top:1px solid #f1f5f9;"><td style="padding:10px 14px;"><?php echo htmlspecialchars($patient_request['patient_name']); ?></td><td style="padding:10px 14px;"><?php echo htmlspecialchars($patient_request['patient_number'] ?? '—'); ?></td><td style="padding:10px 14px;"><?php echo htmlspecialchars($patient_request['room_number'] ?? '—'); ?></td><td style="padding:10px 14px;"><?php echo htmlspecialchars($patient_request['municipality']); ?></td><td style="padding:10px 14px;"><?php echo htmlspecialchars($patient_request['barangay']); ?></td><td style="padding:10px 14px; font-weight:700;"><?php echo htmlspecialchars($patient_request['blood_type']); ?></td><td style="padding:10px 14px;"><?php echo htmlspecialchars($patient_request['component'] ?? 'Whole Blood'); ?></td><td style="padding:10px 14px;"><span style="padding:3px 8px; border-radius:10px; font-size:11px; font-weight:700; background:<?php echo ($patient_request['urgency'] ?? 'Routine') === 'Emergency' ? '#fee2e2' : '#e2e8f0'; ?>; color:<?php echo ($patient_request['urgency'] ?? 'Routine') === 'Emergency' ? '#991b1b' : '#475569'; ?>;"><?php echo htmlspecialchars($patient_request['urgency'] ?? 'Routine'); ?></span></td><td style="padding:10px 14px;"><?php echo (int)$patient_request['transfused_units']; ?> / <?php echo (int)$patient_request['quantity']; ?></td><td style="padding:10px 14px;"><button type="button" onclick='showPatientRequestDetails(<?php echo json_encode([
                            'name' => $patient_request['patient_name'],
                            'patient_number' => $patient_request['patient_number'] ?? '',
                            'room_number' => $patient_request['room_number'] ?? '',
                            'municipality' => $patient_request['municipality'],
                            'barangay' => $patient_request['barangay'],
                            'blood_type' => $patient_request['blood_type'],
                            'component' => $patient_request['component'] ?? 'Whole Blood',
                            'urgency' => $patient_request['urgency'] ?? 'Routine',
                            'status' => (int)$patient_request['transfused_units'] >= (int)$patient_request['quantity'] ? 'Transfused' : ((int)$patient_request['received_units'] >= (int)$patient_request['quantity'] ? 'Received' : ((int)$patient_request['received_units'] > 0 ? 'Partially Received' : 'Pending')),
                            'serial_numbers' => array_values(array_filter(explode(',', $patient_request['serial_numbers'] ?? ''))),
                            'transfused_units' => $patient_request['transfused_units'],
                            'quantity' => $patient_request['quantity'],
                            'created_at' => $patient_request['created_at']
                        ], JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP); ?>)' style="background:#334155; color:#fff; border:none; padding:5px 10px; border-radius:4px; font-size:11px; font-weight:700; cursor:pointer;">View Details</button></td></tr>
                    <?php endforeach; endif; ?>
                </tbody>
            </table>
        </div>

        <div id="patientRequestDetailsModal" style="display:none; position:fixed; inset:0; background:rgba(15,23,42,0.4); z-index:1000; align-items:center; justify-content:center;">
            <div style="background:#fff; border-radius:8px; width:95%; max-width:620px; padding:24px; box-shadow:0 20px 25px -5px rgba(0,0,0,0.1);">
                <div style="display:flex; justify-content:space-between; align-items:center; margin-bottom:18px; border-bottom:1px solid #e2e8f0; padding-bottom:12px;">
                    <h3 style="margin:0; font-size:18px; color:#0f172a;">Patient Blood Request Details</h3>
                    <button type="button" onclick="document.getElementById('patientRequestDetailsModal').style.display='none'" style="background:none; border:none; font-size:20px; color:#64748b; cursor:pointer;">&times;</button>
                </div>
                <div id="patientRequestDetailsContent" style="display:grid; grid-template-columns:repeat(auto-fit,minmax(220px,1fr)); gap:14px; font-size:13px;"></div>
            </div>
        </div>
        <script>
        function showPatientRequestDetails(request) {
            const fields = [
                ['Patient Name', request.name],
                ['Patient Number', request.patient_number],
                ['Room Number', request.room_number],
                ['Municipality', request.municipality],
                ['Barangay', request.barangay],
                ['Blood Type', request.blood_type],
                ['Component', request.component],
                ['Request Status', request.status],
                ['Units Recorded / Requested', request.transfused_units + ' / ' + request.quantity],
                ['Request Date', window.bloodsyncFormatDate(request.created_at, true)]
            ];
            var detailsHtml = fields.map(function (field) {
                return '<div style="border-bottom:1px solid #f1f5f9; padding-bottom:8px;"><span style="display:block; color:#64748b; font-size:10px; font-weight:700; text-transform:uppercase; margin-bottom:3px;">' + escapePatientRequestHtml(field[0]) + '</span><strong style="color:#0f172a;">' + escapePatientRequestHtml(String(field[1] || '—')) + '</strong></div>';
            }).join('');
            var serials = request.serial_numbers || [];
            var serialHtml = '<div style="grid-column:1/-1; border-top:1px solid #e2e8f0; padding-top:14px;"><span style="display:block; color:#64748b; font-size:10px; font-weight:700; text-transform:uppercase; margin-bottom:6px;">Blood Unit Serial Numbers</span>' + (serials.length ? serials.map(function (serial, index) {
                return '<div style="padding:7px 9px; margin-bottom:4px; background:#f8fafc; border:1px solid #e2e8f0; border-radius:4px; font-family:monospace; font-size:12px;">Bag ' + (index + 1) + ': ' + escapePatientRequestHtml(serial) + '</div>';
            }).join('') : '<span style="color:#64748b; font-size:12px;">No blood units received yet.</span>') + '</div>';
            document.getElementById('patientRequestDetailsContent').innerHTML = detailsHtml + serialHtml;
            document.getElementById('patientRequestDetailsModal').style.display = 'flex';
        }

        function escapePatientRequestHtml(value) {
            return value.replace(/[&<>'"]/g, function (character) {
                return {'&':'&amp;','<':'&lt;','>':'&gt;',"'":'&#39;','"':'&quot;'}[character];
            });
        }
        </script>

        <h3 style="margin:0 0 12px 0; font-size:16px; font-weight:800; color:#0f172a;">Your Requisition History</h3>
        <div style="background:#fff; border:1px solid #e2e8f0; border-radius:8px; overflow-x:auto;">
            <table style="width:100%; border-collapse:collapse; text-align:left; font-size:13px;">
                <thead>
                    <tr style="background:#f8fafc; border-bottom:2px solid #e2e8f0; color:#475569; text-transform:uppercase; font-size:12px;">
                        <th style="padding:12px 16px;">Type</th>
                        <th style="padding:12px 16px;">Component</th>
                        <th style="padding:12px 16px;">Units</th>
                        <th style="padding:12px 16px;">Urgency</th>
                        <th style="padding:12px 16px;">Requested</th>
                        <th style="padding:12px 16px;">Status</th>
                        <th style="padding:12px 16px;">Action</th>
                    </tr>
                </thead>
                <tbody>
                <?php
                $bs_status_colors = [
                    'Pending'    => ['bg' => '#fef3c7', 'fg' => '#92400e'],
                    'Partially Approved' => ['bg' => '#ffedd5', 'fg' => '#9a3412'],
                    'Approved'   => ['bg' => '#dbeafe', 'fg' => '#1d4ed8'],
                    'Shipped'    => ['bg' => '#ede9fe', 'fg' => '#6d28d9'],
                    'Delivered'  => ['bg' => '#dcfce7', 'fg' => '#166534'],
                    'Transfused' => ['bg' => '#e0f2fe', 'fg' => '#075985'],
                    'Fulfilled'  => ['bg' => '#dcfce7', 'fg' => '#166534'],
                    'Rejected'   => ['bg' => '#fee2e2', 'fg' => '#991b1b'],
                ];
                ?>
                <?php if (empty($my_requests)): ?>
                    <tr><td colspan="7" style="padding:20px; text-align:center; color:#64748b;">You haven't submitted any requests yet.</td></tr>
                <?php else: foreach ($my_requests as $r):
                    $sc = $bs_status_colors[$r['status']] ?? ['bg' => '#e2e8f0', 'fg' => '#475569'];
                ?>
                    <tr style="border-bottom:1px solid #f1f5f9;">
                        <td style="padding:10px 16px; font-weight:700;"><?php echo htmlspecialchars($r['blood_type']); ?></td>
                        <td style="padding:10px 16px;"><?php echo htmlspecialchars($r['component'] ?? '') ?: '—'; ?></td>
                        <td style="padding:10px 16px; min-width:150px;">
                            <div>Requested: <strong><?php echo (int)$r['units']; ?></strong></div>
                            <div style="color:#166534;">Approved: <strong><?php echo (int)$r['approved_units']; ?></strong></div>
                            <div style="color:#92400e;">Remaining: <strong><?php echo (int)$r['remaining_units']; ?></strong></div>
                            <div style="height:5px; margin-top:5px; background:#e2e8f0; border-radius:4px; overflow:hidden;">
                                <div style="width:<?php echo $r['units'] > 0 ? min(100, (int)round($r['approved_units'] / $r['units'] * 100)) : 0; ?>%; height:100%; background:#16a34a;"></div>
                            </div>
                        </td>
                        <td style="padding:10px 16px;">
                            <span style="padding:3px 8px; border-radius:10px; font-size:11px; font-weight:700; background:<?php echo $r['urgency']==='Emergency'?'#fee2e2':'#e2e8f0'; ?>; color:<?php echo $r['urgency']==='Emergency'?'#991b1b':'#475569'; ?>;"><?php echo $r['urgency']; ?></span>
                        </td>
                        <td style="padding:10px 16px;"><?php echo htmlspecialchars(bloodsync_format_date($r['created_at'])); ?></td>
                        <td style="padding:10px 16px;">
                            <span style="padding:3px 8px; border-radius:10px; font-size:11px; font-weight:700; background:<?php echo $sc['bg']; ?>; color:<?php echo $sc['fg']; ?>;"><?php echo htmlspecialchars($r['status']); ?></span>
                        </td>
                        <td style="padding:10px 16px;">
                            <button type="button" onclick='showHospitalRequisitionDetails(<?php echo json_encode([
                                'blood_type' => $r['blood_type'],
                                'component' => $r['component'] ?? 'Whole Blood',
                                'units' => $r['units'],
                                'approved_units' => $r['approved_units'],
                                'remaining_units' => $r['remaining_units'],
                                'shipped_units' => $r['shipped_units'],
                                'urgency' => $r['urgency'],
                                'status' => $r['status'],
                                'created_at' => $r['created_at'],
                                'notes' => $r['notes'] ?? '',
                                'time_prepared' => $r['time_prepared'] ?? '',
                                'date_prepared' => $r['date_prepared'] ?? '',
                                'or_number' => $r['or_number'] ?? '',
                                'psi_number' => $r['psi_number'] ?? '',
                                'med_tech_on_duty' => $r['med_tech_on_duty'] ?? '',
                                'serial_numbers' => $request_serials[(int)$r['id']] ?? []
                            ], JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP); ?>)' style="background:#8b0000; color:#fff; border:none; padding:5px 10px; border-radius:4px; font-size:11px; font-weight:700; cursor:pointer; margin-right:5px;">View Details</button>
                            <?php if ($r['status'] === 'Shipped' || ($r['status'] === 'Partially Approved' && $r['shipped_units'] > 0)): ?>
                                <form method="POST" style="display:inline;">
                                    <input type="hidden" name="action" value="mark_delivered">
                                    <input type="hidden" name="id" value="<?php echo $r['id']; ?>">
                                    <button type="submit" style="background:#16a34a; color:#fff; border:none; padding:5px 10px; border-radius:4px; font-size:11px; font-weight:700; cursor:pointer;">Mark as Delivered</button>
                                </form>
                            <?php elseif ($r['status'] === 'Delivered'): ?>
                                <span style="color:#0369a1; font-size:12px;">Record serial above</span>
                            <?php else: ?>
                                <span style="color:#94a3b8; font-size:12px;">—</span>
                            <?php endif; ?>
                        </td>
                    </tr>
                <?php endforeach; endif; ?>
                </tbody>
            </table>
        </div>

        <div id="hospitalRequisitionDetailsModal" style="display:none; position:fixed; inset:0; background:rgba(15,23,42,0.4); z-index:1000; align-items:center; justify-content:center; overflow-y:auto; padding:20px; box-sizing:border-box;">
            <div style="background:#fff; border-radius:8px; width:95%; max-width:620px; max-height:calc(100vh - 40px); overflow-y:auto; padding:24px; box-sizing:border-box; box-shadow:0 20px 25px -5px rgba(0,0,0,0.1);">
                <div style="display:flex; justify-content:space-between; align-items:center; margin-bottom:18px; border-bottom:1px solid #e2e8f0; padding-bottom:12px;">
                    <h3 style="margin:0; font-size:18px; color:#0f172a;">Requisition Details</h3>
                    <button type="button" onclick="document.getElementById('hospitalRequisitionDetailsModal').style.display='none'" style="background:none; border:none; font-size:20px; color:#64748b; cursor:pointer;">&times;</button>
                </div>
                <div id="hospitalRequisitionDetailsContent" style="display:grid; grid-template-columns:repeat(auto-fit,minmax(220px,1fr)); gap:14px; font-size:13px;"></div>
            </div>
        </div>
        <script>
        function showHospitalRequisitionDetails(request) {
            const fields = [
                ['Blood Type', request.blood_type],
                ['Component', request.component],
                ['Total Requested Units', request.units],
                ['Total Approved Units', request.approved_units],
                ['Remaining Pending Units', request.remaining_units],
                ['Units Shipped, Awaiting Confirmation', request.shipped_units],
                ['Urgency', request.urgency],
                ['Status', request.status],
                ['Requested', window.bloodsyncFormatDate(request.created_at, true)],
                ['Time Prepared', request.time_prepared],
                ['Date Prepared', window.bloodsyncFormatDate(request.date_prepared)],
                ['O.R. Number', request.or_number],
                ['P.S.I. Number', request.psi_number],
                ['Medical Technologist on Duty', request.med_tech_on_duty],
                ['Notes', request.notes]
            ];
            var detailsHtml = fields.map(function (field) {
                return '<div style="border-bottom:1px solid #f1f5f9; padding-bottom:8px;"><span style="display:block; color:#64748b; font-size:10px; font-weight:700; text-transform:uppercase; margin-bottom:3px;">' + escapeHospitalRequisitionHtml(field[0]) + '</span><strong style="color:#0f172a;">' + escapeHospitalRequisitionHtml(String(field[1] || '—')) + '</strong></div>';
            }).join('');
            var progress = request.units > 0 ? Math.min(100, Math.round(request.approved_units / request.units * 100)) : 0;
            detailsHtml += '<div style="grid-column:1/-1;"><span style="display:block; color:#64748b; font-size:10px; font-weight:700; text-transform:uppercase; margin-bottom:6px;">Approval Progress</span><div style="height:8px; background:#e2e8f0; border-radius:6px; overflow:hidden;"><div style="width:' + progress + '%; height:100%; background:#16a34a;"></div></div><span style="display:block; margin-top:4px; color:#475569; font-size:12px;">' + request.approved_units + ' of ' + request.units + ' units approved</span></div>';
            var serials = request.serial_numbers || [];
            var serialHtml = '<div style="grid-column:1/-1; border-top:1px solid #e2e8f0; padding-top:14px;"><span style="display:block; color:#64748b; font-size:10px; font-weight:700; text-transform:uppercase; margin-bottom:6px;">Blood Unit Serial Numbers</span>' + (serials.length ? serials.map(function (serial, index) {
                return '<div style="padding:7px 9px; margin-bottom:4px; background:#f8fafc; border:1px solid #e2e8f0; border-radius:4px; font-family:monospace; font-size:12px;">Bag ' + (index + 1) + ': ' + escapeHospitalRequisitionHtml(serial) + '</div>';
            }).join('') : '<span style="color:#64748b; font-size:12px;">No blood units allocated yet.</span>') + '</div>';
            document.getElementById('hospitalRequisitionDetailsContent').innerHTML = detailsHtml + serialHtml;
            document.getElementById('hospitalRequisitionDetailsModal').style.display = 'flex';
        }

        function escapeHospitalRequisitionHtml(value) {
            return value.replace(/[&<>'"]/g, function (character) {
                return {'&':'&amp;','<':'&lt;','>':'&gt;',"'":'&#39;','"':'&quot;'}[character];
            });
        }
        </script>

    </div>

    </main>
    </div>

    </body>
    </html>
    <?php
    exit();
}

/* =========================================================================
   CHAPTER VIEW — process_request.php handles approval; this page handles
   shipping approved blood units.
   ========================================================================= */
$status_filter = $_GET['status'] ?? 'Pending';
$allowed_filters = ['Pending','Partially Approved','Approved','Shipped','Delivered','Transfused','Rejected','All'];
if (!in_array($status_filter, $allowed_filters)) { $status_filter = 'Pending'; }

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = $_POST['action'] ?? '';
    $id = (int)($_POST['id'] ?? 0);

    try {
        $pdo->beginTransaction();
        $stmt = $pdo->prepare("SELECT id, chapter_id, hospital_id, blood_type, units, status FROM blood_requests WHERE id = ? AND chapter_id = ? FOR UPDATE");
        $stmt->execute([$id, $chapter_id]);
        $req = $stmt->fetch();

        if (!$req) {
            throw new RuntimeException("Request not found.");
        } elseif ($action === 'ship') {
            if (!in_array($req['status'], ['Approved', 'Partially Approved'], true)) {
                throw new RuntimeException("Only approved units can be marked as shipped.");
            }
            $reserved_stmt = $pdo->prepare("SELECT id FROM blood_units WHERE blood_request_id = ? AND status = 'Reserved' FOR UPDATE");
            $reserved_stmt->execute([$id]);
            $reserved_unit_ids = $reserved_stmt->fetchAll(PDO::FETCH_COLUMN);
            $reserved_count = count($reserved_unit_ids);
            if ($reserved_count === 0) {
                throw new RuntimeException("There are no reserved units awaiting shipment.");
            }

            $ship_stmt = $pdo->prepare("UPDATE blood_units SET status = 'Shipped' WHERE blood_request_id = ? AND status = 'Reserved'");
            $ship_stmt->execute([$id]);
            if ($ship_stmt->rowCount() !== $reserved_count) {
                throw new RuntimeException("The reserved units changed before shipment. Please try again.");
            }
            if ($req['status'] === 'Approved') {
                $pdo->prepare("UPDATE blood_requests SET status = 'Shipped' WHERE id = ? AND chapter_id = ?")
                    ->execute([$id, $chapter_id]);
            }

            $h_stmt = $pdo->prepare("SELECT username FROM hospitals WHERE id = ?");
            $h_stmt->execute([$req['hospital_id']]);
            $h_username = $h_stmt->fetchColumn();

            $notif = $pdo->prepare("INSERT INTO notifications (recipient_type, recipient_username, title, message, type) VALUES ('hospital', ?, 'Blood Shipped', ?, 'success')");
            $notif->execute([$h_username, "{$reserved_count} approved unit(s) of {$req['blood_type']} have been shipped to your facility."]);
            $pdo->commit();
            $success_msg = "{$reserved_count} approved unit(s) marked as shipped.";
        } else {
            throw new RuntimeException("This action is not available.");
        }
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        $error_msg = $e instanceof PDOException ? "Database error: " . $e->getMessage() : $e->getMessage();
    }
}

$requests = [];
try {
    $sql = "SELECT r.id, r.hospital_id, r.blood_type, r.units, r.urgency, r.created_at, r.status, h.hospital_name, (SELECT COALESCE(SUM(bru.quantity), 0) FROM blood_request_units bru WHERE bru.request_id = r.id) AS approved_units, (SELECT COUNT(*) FROM blood_units bu WHERE bu.blood_request_id = r.id AND bu.status = 'Reserved') AS reserved_units FROM blood_requests r JOIN hospitals h ON r.hospital_id = h.id WHERE r.chapter_id = ?";
    $params = [$chapter_id];
    if ($status_filter !== 'All') {
        $sql .= " AND r.status = ?";
        $params[] = $status_filter;
    }
    $sql .= " ORDER BY (r.urgency = 'Emergency') DESC, r.created_at DESC";
    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    $requests = $stmt->fetchAll();
} catch (PDOException $e) { $requests = []; }

include_once "../includes/header.php";

$bs_status_colors = [
    'Pending'    => ['bg' => '#fef3c7', 'fg' => '#92400e'],
    'Partially Approved' => ['bg' => '#ffedd5', 'fg' => '#9a3412'],
    'Approved'   => ['bg' => '#dbeafe', 'fg' => '#1d4ed8'],
    'Shipped'    => ['bg' => '#ede9fe', 'fg' => '#6d28d9'],
    'Delivered'  => ['bg' => '#dcfce7', 'fg' => '#166534'],
    'Transfused' => ['bg' => '#e0f2fe', 'fg' => '#075985'],
    'Fulfilled'  => ['bg' => '#dcfce7', 'fg' => '#166534'],
    'Rejected'   => ['bg' => '#fee2e2', 'fg' => '#991b1b'],
];
?>

<div style="padding: 24px; flex: 1;">

    <?php if ($success_msg): ?>
        <div role="status" aria-live="polite" style="background:#f0fdf4; border-left:4px solid #16a34a; color:#15803d; padding:12px 16px; border-radius:6px; margin-bottom:20px; font-size:14px; font-weight:600;">✓ <?php echo htmlspecialchars($success_msg); ?></div>
    <?php endif; ?>
    <?php if ($error_msg): ?>
        <div role="alert" style="background:#fef2f2; border-left:4px solid #dc2626; color:#b91c1c; padding:12px 16px; border-radius:6px; margin-bottom:20px; font-size:14px; font-weight:600;">⚠ <?php echo htmlspecialchars($error_msg); ?></div>
    <?php endif; ?>

    <div style="display:flex; gap:8px; margin-bottom:20px; flex-wrap:wrap;">
        <?php foreach (['Pending','Partially Approved','Approved','Shipped','Delivered','Transfused','Rejected','All'] as $f): ?>
            <a href="?status=<?php echo $f; ?>" style="text-decoration:none; padding:7px 14px; border-radius:6px; font-size:13px; font-weight:700; <?php echo $status_filter===$f ? 'background:#8b0000; color:#fff;' : 'background:#fff; color:#334155; border:1px solid #cbd5e1;'; ?>"><?php echo $f; ?></a>
        <?php endforeach; ?>
    </div>

    <div style="background:#fff; border:1px solid #e2e8f0; border-radius:8px; overflow-x:auto;">
        <table style="width:100%; border-collapse:collapse; text-align:left; font-size:13px;">
            <thead>
                <tr style="background:#f8fafc; border-bottom:2px solid #e2e8f0; color:#475569; text-transform:uppercase; font-size:12px;">
                    <th style="padding:12px 16px;">Hospital</th>
                    <th style="padding:12px 16px;">Type</th>
                    <th style="padding:12px 16px;">Units</th>
                    <th style="padding:12px 16px;">Urgency</th>
                    <th style="padding:12px 16px;">Requested</th>
                    <th style="padding:12px 16px;">Status</th>
                    <th style="padding:12px 16px;">Actions</th>
                </tr>
            </thead>
            <tbody>
            <?php if (empty($requests)): ?>
                <tr><td colspan="7" style="padding:20px; text-align:center; color:#64748b;">No requests found.</td></tr>
            <?php else: foreach ($requests as $r): $sc = $bs_status_colors[$r['status']] ?? ['bg' => '#e2e8f0', 'fg' => '#475569']; ?>
                <tr style="border-bottom:1px solid #f1f5f9;">
                    <td style="padding:10px 16px; font-weight:600;"><?php echo htmlspecialchars($r['hospital_name']); ?></td>
                    <td style="padding:10px 16px; font-weight:700;"><?php echo htmlspecialchars($r['blood_type']); ?></td>
                    <td style="padding:10px 16px; min-width:150px;">
                        <div>Requested: <strong><?php echo (int)$r['units']; ?></strong></div>
                        <div style="color:#166534;">Approved: <strong><?php echo (int)$r['approved_units']; ?></strong></div>
                        <div style="color:#92400e;">Remaining: <strong><?php echo max(0, (int)$r['units'] - (int)$r['approved_units']); ?></strong></div>
                        <div style="height:5px; margin-top:5px; background:#e2e8f0; border-radius:4px; overflow:hidden;">
                            <div style="width:<?php echo $r['units'] > 0 ? min(100, (int)round($r['approved_units'] / $r['units'] * 100)) : 0; ?>%; height:100%; background:#16a34a;"></div>
                        </div>
                    </td>
                    <td style="padding:10px 16px;">
                        <span style="padding:3px 8px; border-radius:10px; font-size:11px; font-weight:700; background:<?php echo $r['urgency']==='Emergency'?'#fee2e2':'#e2e8f0'; ?>; color:<?php echo $r['urgency']==='Emergency'?'#991b1b':'#475569'; ?>;"><?php echo $r['urgency']; ?></span>
                    </td>
                    <td style="padding:10px 16px;"><?php echo htmlspecialchars(bloodsync_format_date($r['created_at'])); ?></td>
                    <td style="padding:10px 16px;">
                        <span style="padding:3px 8px; border-radius:10px; font-size:11px; font-weight:700; background:<?php echo $sc['bg']; ?>; color:<?php echo $sc['fg']; ?>;">
                            <?php echo htmlspecialchars($r['status']); ?>
                        </span>
                    </td>
                    <td style="padding:10px 16px;">
                        <a href="process_request.php?id=<?php echo (int)$r['id']; ?>" style="display:inline-block; background:#8b0000; color:#fff; text-decoration:none; padding:5px 10px; border-radius:4px; font-size:11px; font-weight:700; margin-right:6px;">View Details</a>
                        <?php if (in_array($r['status'], ['Pending', 'Partially Approved'], true)): ?>
                            <a href="process_request.php?id=<?php echo (int)$r['id']; ?>" style="display:inline-block; color:#8b0000; font-weight:700; font-size:11px; text-decoration:none;">Process →</a>
                        <?php endif; ?>
                        <?php if (in_array($r['status'], ['Approved', 'Partially Approved'], true) && (int)$r['reserved_units'] > 0): ?>
                            <form method="POST" style="display:inline;">
                                <input type="hidden" name="action" value="ship">
                                <input type="hidden" name="id" value="<?php echo $r['id']; ?>">
                                <button type="submit" style="background:#334155; color:#fff; border:none; padding:5px 10px; border-radius:4px; font-size:11px; font-weight:700; cursor:pointer;">Ship Approved Units</button>
                            </form>
                        <?php endif; ?>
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