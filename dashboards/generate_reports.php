<?php
// reports.php
if (session_status() === PHP_SESSION_NONE) { session_start(); }

$user_role = $_SESSION['role'] ?? '';
if (!isset($_SESSION['username']) || !in_array($user_role, ['chapter', 'hospital'], true)) {
    echo "<script>alert('Unauthorized access. Please log in.'); window.location='../index.php';</script>";
    exit();
}

require_once "../config/db.php";
require_once "../includes/chart_helpers.php";
if ($user_role === 'chapter') {
    require_once "../includes/donation_approval_helpers.php";
    bloodsync_ensure_donation_approval_schema($pdo);
}

$username    = $_SESSION['username'];
$chapter_id  = $_SESSION['chapter_id'] ?? null;
$page_title  = "Generate Reports";
$blood_types = ['A+','A-','B+','B-','AB+','AB-','O+','O-'];

// Fetch chapter_id using username if not stored directly in session
if (!$chapter_id) {
    try {
        $ch_stmt = $pdo->prepare("SELECT id FROM chapters WHERE username = ? OR name = ? LIMIT 1");
        $ch_stmt->execute([$username, $username]);
        $ch_data = $ch_stmt->fetch();
        $chapter_id = $ch_data['id'] ?? 1;
    } catch (PDOException $e) {
        $chapter_id = 1;
    }
}

$chapter_province_code = null;
if ($user_role === 'chapter') {
    $province_stmt = $pdo->prepare("SELECT province_code FROM chapters WHERE id = ?");
    $province_stmt->execute([$chapter_id]);
    $chapter_province_code = $province_stmt->fetchColumn();
}

$period = ($_GET['period'] ?? 'weekly') === 'monthly' ? 'monthly' : 'weekly';
$interval_sql = $period === 'monthly' ? 'INTERVAL 30 DAY' : 'INTERVAL 7 DAY';
$period_label = $period === 'monthly' ? 'Monthly (Last 30 Days)' : 'Weekly (Last 7 Days)';
$municipality_rows = [];
$donor_location_rows = [];

if ($user_role === 'hospital') {
    $hospital_stmt = $pdo->prepare("SELECT id FROM hospitals WHERE username = ? LIMIT 1");
    $hospital_stmt->execute([$username]);
    $hospital_id = (int)($hospital_stmt->fetchColumn() ?: 0);
    if ($hospital_id > 0) {
        try {
            $stmt = $pdo->prepare("SELECT r.id AS patient_request_id, r.municipality, r.patient_name, COUNT(bu.id) AS transfused_units FROM hospital_patient_requests r JOIN blood_units bu ON bu.hospital_patient_request_id = r.id WHERE r.hospital_id = ? AND bu.status = 'Transfused' AND bu.transfused_at >= DATE_SUB(NOW(), $interval_sql) GROUP BY r.id, r.municipality, r.patient_name ORDER BY r.municipality ASC, r.patient_name ASC");
            $stmt->execute([$hospital_id]);
            $municipality_rows = $stmt->fetchAll();
        } catch (PDOException $e) {
            $municipality_rows = [];
        }
    }
} else {
    try {
        $donor_location_stmt = $pdo->prepare("SELECT COALESCE(NULLIF(TRIM(perm_town), ''), 'Unknown') AS municipality, COALESCE(NULLIF(TRIM(perm_brgy), ''), 'Unknown') AS barangay, COUNT(*) AS donor_count FROM donors WHERE chapter_id = ? AND province_code = ? GROUP BY COALESCE(NULLIF(TRIM(perm_town), ''), 'Unknown'), COALESCE(NULLIF(TRIM(perm_brgy), ''), 'Unknown') ORDER BY donor_count DESC, municipality ASC, barangay ASC");
        $donor_location_stmt->execute([$chapter_id, $chapter_province_code]);
        $donor_location_rows = $donor_location_stmt->fetchAll();
    } catch (PDOException $e) {
        $donor_location_rows = [];
    }

    try {
        $stmt = $pdo->prepare("SELECT r.municipality, COUNT(bu.id) AS transfused_units FROM blood_units bu JOIN hospital_patient_requests r ON r.id = bu.hospital_patient_request_id WHERE bu.chapter_id = ? AND r.province_code = ? AND bu.status = 'Transfused' AND r.municipality IS NOT NULL AND bu.transfused_at >= DATE_SUB(NOW(), $interval_sql) GROUP BY r.municipality ORDER BY r.municipality ASC");
        $stmt->execute([$chapter_id, $chapter_province_code]);
        $municipality_rows = $stmt->fetchAll();
    } catch (PDOException $e) {
        $municipality_rows = [];
    }
}

// Initialize Summary array per blood type
$summary = [];
foreach ($blood_types as $t) {
    $summary[$t] = ['donated' => 0, 'distributed' => 0, 'remaining' => 0];
}
$total_donated = 0;
$total_distributed = 0;
$total_remaining = 0;
$distributions = [];

if ($user_role === 'chapter') {
// 1. Donated Units
try {
    $stmt = $pdo->prepare("
        SELECT blood_type, COUNT(*) AS total
        FROM blood_units
        WHERE chapter_id = ? AND collected_at >= DATE_SUB(CURDATE(), $interval_sql)
        GROUP BY blood_type
    ");
    $stmt->execute([$chapter_id]);
    while ($row = $stmt->fetch()) { 
        if (isset($summary[$row['blood_type']])) {
            $summary[$row['blood_type']]['donated'] = (int)$row['total']; 
        }
    }
} catch (PDOException $e) {
    // Fallback if schema uses donation_records table instead
    try {
        $stmt = $pdo->prepare("
            SELECT blood_type, SUM(units) AS total
            FROM donation_records
            WHERE (chapter_id = ? OR chapter_username = ?) AND donation_date >= DATE_SUB(CURDATE(), $interval_sql)
            GROUP BY blood_type
        ");
        $stmt->execute([$chapter_id, $username]);
        while ($row = $stmt->fetch()) {
            if (isset($summary[$row['blood_type']])) {
                $summary[$row['blood_type']]['donated'] = (int)$row['total'];
            }
        }
    } catch (PDOException $e2) {}
}

// 2. Distributed Units (hospital requests delivered to or received by the hospital)
try {
    $stmt = $pdo->prepare("
        SELECT blood_type, SUM(units) AS total
        FROM blood_requests
        WHERE chapter_id = ?
          AND status IN ('Delivered', 'Transfused', 'Fulfilled')
          AND COALESCE(updated_at, created_at) >= DATE_SUB(CURDATE(), $interval_sql)
        GROUP BY blood_type
    ");
    $stmt->execute([$chapter_id]);
    while ($row = $stmt->fetch()) { 
        if (isset($summary[$row['blood_type']])) {
            $summary[$row['blood_type']]['distributed'] = (int)$row['total']; 
        }
    }
} catch (PDOException $e) {
    // Leave the distributed totals at zero when the request table is unavailable.
}

// 3. Remaining Stock
try {
    $stmt = $pdo->prepare("
        SELECT blood_type, COUNT(*) AS total
        FROM blood_units
        WHERE chapter_id = ? AND status = 'Available' AND expiration_date >= CURDATE()
        GROUP BY blood_type
    ");
    $stmt->execute([$chapter_id]);
    while ($row = $stmt->fetch()) { 
        if (isset($summary[$row['blood_type']])) {
            $summary[$row['blood_type']]['remaining'] = (int)$row['total']; 
        }
    }
} catch (PDOException $e) {
    try {
        $stmt = $pdo->prepare("
            SELECT blood_type, COUNT(*) AS total
            FROM blood_units
            WHERE chapter_username = ? AND status = 'Available' AND expiration_date >= CURDATE()
            GROUP BY blood_type
        ");
        $stmt->execute([$username]);
        while ($row = $stmt->fetch()) { 
            if (isset($summary[$row['blood_type']])) {
                $summary[$row['blood_type']]['remaining'] = (int)$row['total']; 
            }
        }
    } catch (PDOException $e2) {}
}

$total_donated     = array_sum(array_column($summary, 'donated'));
$total_distributed = array_sum(array_column($summary, 'distributed'));
$total_remaining   = array_sum(array_column($summary, 'remaining'));

// 4. Detailed hospital distribution transactions
try {
    $stmt = $pdo->prepare("
         SELECT r.hospital_id, r.blood_type, r.units, r.created_at, r.updated_at,
             COALESCE(h.hospital_name, 'Unknown Hospital') AS hospital_name,
               COALESCE(r.updated_at, r.created_at) as tx_date,
               r.units AS tx_units
        FROM blood_requests r
        LEFT JOIN hospitals h ON r.hospital_id = h.id
        WHERE r.chapter_id = ?
          AND r.status IN ('Delivered', 'Transfused', 'Fulfilled')
          AND COALESCE(r.updated_at, r.created_at) >= DATE_SUB(CURDATE(), $interval_sql)
        ORDER BY COALESCE(r.updated_at, r.created_at) DESC
    ");
    $stmt->execute([$chapter_id]);
    $distributions = $stmt->fetchAll();
} catch (PDOException $e) {}
}

$donation_records = [];
$donation_records_error = '';
$donor_search = isset($_GET['donor_search']) && is_string($_GET['donor_search'])
? substr(trim($_GET['donor_search']), 0, 100)
: '';
$donation_blood_type = isset($_GET['donation_blood_type']) && is_string($_GET['donation_blood_type'])
? $_GET['donation_blood_type']
: '';
if (!in_array($donation_blood_type, $blood_types, true)) {
$donation_blood_type = '';
}

$parse_filter_date = function ($value) {
if (!is_string($value) || $value === '') {
    return '';
}

$date = DateTimeImmutable::createFromFormat('!Y-m-d', $value);
$date_errors = DateTimeImmutable::getLastErrors();
if (!$date || $date->format('Y-m-d') !== $value ||
    ($date_errors && ($date_errors['warning_count'] > 0 || $date_errors['error_count'] > 0))) {
    return false;
}
return $value;
};

$donation_from = $parse_filter_date($_GET['donation_from'] ?? '');
$donation_to = $parse_filter_date($_GET['donation_to'] ?? '');
if ($donation_from === false) {
$donation_records_error = 'Enter a valid start date for the donation filter.';
$donation_from = '';
}
if ($donation_to === false) {
$donation_records_error = 'Enter a valid end date for the donation filter.';
$donation_to = '';
}
if ($donation_from !== '' && $donation_to !== '' && $donation_from > $donation_to) {
$donation_records_error = 'The donation start date must be on or before the end date.';
$donation_from = '';
$donation_to = '';
}

if ($user_role === 'chapter' && $donation_records_error === '') {
$donation_conditions = ['dr.chapter_id = ?'];
$donation_params = [$chapter_id];
if ($donor_search !== '') {
    $donation_conditions[] = "(d.full_name LIKE ? OR d.username LIKE ? OR d.prc_blood_donor_number LIKE ? OR CAST(dr.donor_id AS CHAR) = ?)";
    $search_pattern = '%' . $donor_search . '%';
    array_push($donation_params, $search_pattern, $search_pattern, $search_pattern, $donor_search);
}
if ($donation_blood_type !== '') {
    $donation_conditions[] = 'dr.blood_type = ?';
    $donation_params[] = $donation_blood_type;
}
if ($donation_from !== '') {
    $donation_conditions[] = 'dr.donation_date >= ?';
    $donation_params[] = $donation_from;
}
if ($donation_to !== '') {
    $donation_conditions[] = 'dr.donation_date <= ?';
    $donation_params[] = $donation_to;
}

try {
    $donation_stmt = $pdo->prepare("
        SELECT dr.id, dr.donor_id, dr.donation_date, dr.blood_type, dr.units, dr.approval_status,
               dr.blood_unit_serial_number, d.full_name, d.username, d.prc_blood_donor_number,
               COALESCE(
                   NULLIF((SELECT GROUP_CONCAT(dru.serial_number ORDER BY dru.id SEPARATOR ', ')
                           FROM donation_record_units dru WHERE dru.donation_record_id = dr.id), ''),
                   NULLIF((SELECT GROUP_CONCAT(bu.serial_number ORDER BY bu.id SEPARATOR ', ')
                           FROM blood_units bu WHERE bu.donation_record_id = dr.id), ''),
                   NULLIF(dr.blood_unit_serial_number, ''),
                   '—'
               ) AS serial_numbers
        FROM donation_records dr
        LEFT JOIN donors d ON d.id = dr.donor_id
        WHERE " . implode(' AND ', $donation_conditions) . "
        ORDER BY dr.donation_date DESC, dr.id DESC
    ");
    $donation_stmt->execute($donation_params);
    $donation_records = $donation_stmt->fetchAll();
} catch (PDOException $e) {
    $donation_records_error = 'Unable to load donor donation records: ' . $e->getMessage();
}
}
$donation_filter_params = [
'donor_search' => $donor_search,
'donation_blood_type' => $donation_blood_type,
'donation_from' => $donation_from,
'donation_to' => $donation_to,
];
$weekly_report_url = '?' . http_build_query(array_merge($donation_filter_params, ['period' => 'weekly']));
$monthly_report_url = '?' . http_build_query(array_merge($donation_filter_params, ['period' => 'monthly']));
$summary_chart_series = [
    ['label' => 'Donated', 'color' => '#16a34a', 'values' => array_column($summary, 'donated')],
    ['label' => 'Distributed', 'color' => '#8b0000', 'values' => array_column($summary, 'distributed')],
    ['label' => 'Remaining stock', 'color' => '#3b82f6', 'values' => array_column($summary, 'remaining')],
];

$distribution_hospital_totals = [];
foreach ($distributions as $distribution) {
    $hospital_name = (string)($distribution['hospital_name'] ?? 'Unknown Hospital');
    $distribution_hospital_totals[$hospital_name] = ($distribution_hospital_totals[$hospital_name] ?? 0)
        + (int)($distribution['tx_units'] ?? 0);
}
arsort($distribution_hospital_totals);
$distribution_hospital_totals = array_slice($distribution_hospital_totals, 0, 10, true);

$donor_location_chart_rows = array_slice($donor_location_rows, 0, 10);
$donor_location_chart_labels = array_map(function ($row) {
    return $row['municipality'] . ' / ' . $row['barangay'];
}, $donor_location_chart_rows);
$donor_location_chart_values = array_map(function ($row) {
    return (int)$row['donor_count'];
}, $donor_location_chart_rows);

if ($user_role === 'hospital') {
    $transfusions_by_municipality = [];
    foreach ($municipality_rows as $row) {
        $municipality = (string)($row['municipality'] ?? 'Unknown');
        $transfusions_by_municipality[$municipality] = ($transfusions_by_municipality[$municipality] ?? 0)
            + (int)$row['transfused_units'];
    }
    $transfusion_chart_labels = array_keys($transfusions_by_municipality);
    $transfusion_chart_values = array_values($transfusions_by_municipality);
} else {
    $transfusion_chart_labels = array_map(function ($row) {
        return $row['municipality'] ?? 'Unknown';
    }, $municipality_rows);
    $transfusion_chart_values = array_map(function ($row) {
        return (int)$row['transfused_units'];
    }, $municipality_rows);
}

include_once "../includes/header.php";
?>

<div style="padding: 24px; flex: 1;">

    <!-- PERIOD TOGGLE & PRINT ACTION -->
    <div style="display:flex; justify-content:space-between; align-items:center; margin-bottom:20px;">
        <div style="display:flex; gap:8px;">
            <a href="<?php echo htmlspecialchars($weekly_report_url, ENT_QUOTES, 'UTF-8'); ?>" style="text-decoration:none; padding:8px 16px; border-radius:6px; font-size:13px; font-weight:700; <?php echo $period==='weekly' ? 'background:#8b0000; color:#fff;' : 'background:#fff; color:#334155; border:1px solid #cbd5e1;'; ?>">Weekly</a>
            <a href="<?php echo htmlspecialchars($monthly_report_url, ENT_QUOTES, 'UTF-8'); ?>" style="text-decoration:none; padding:8px 16px; border-radius:6px; font-size:13px; font-weight:700; <?php echo $period==='monthly' ? 'background:#8b0000; color:#fff;' : 'background:#fff; color:#334155; border:1px solid #cbd5e1;'; ?>">Monthly</a>
        </div>
        <button onclick="window.print()" style="background:#334155; color:#fff; border:none; padding:8px 16px; border-radius:6px; font-size:13px; font-weight:700; cursor:pointer;">🖨 Print Report</button>
    </div>

    <h2 style="margin:0 0 4px 0; font-size:18px; color:#0f172a;"><?php echo $period_label; ?> Blood Supply Report</h2>
    <p style="margin:0 0 20px 0; color:#64748b; font-size:13px;">Generated <?php echo htmlspecialchars(bloodsync_format_date(date('Y-m-d H:i:s'), true)); ?></p>

    <?php if ($user_role === 'chapter'): ?>
    <!-- METRIC CARDS -->
    <div style="display:grid; grid-template-columns: repeat(auto-fit, minmax(180px, 1fr)); gap:16px; margin-bottom:24px;">
        <div style="background:#fff; border:1px solid #e2e8f0; border-radius:8px; padding:16px;">
            <span style="font-size:11px; font-weight:700; color:#64748b; text-transform:uppercase;">Total Donated</span>
            <div style="font-size:22px; font-weight:800; color:#16a34a;"><?php echo $total_donated; ?> Units</div>
        </div>
        <div style="background:#fff; border:1px solid #e2e8f0; border-radius:8px; padding:16px;">
            <span style="font-size:11px; font-weight:700; color:#64748b; text-transform:uppercase;">Total Distributed</span>
            <div style="font-size:22px; font-weight:800; color:#8b0000;"><?php echo $total_distributed; ?> Units</div>
        </div>
        <div style="background:#fff; border:1px solid #e2e8f0; border-radius:8px; padding:16px;">
            <span style="font-size:11px; font-weight:700; color:#64748b; text-transform:uppercase;">Remaining Stock</span>
            <div style="font-size:22px; font-weight:800; color:#0f172a;"><?php echo $total_remaining; ?> Units</div>
        </div>
    </div>

    <!-- BREAKDOWN TABLE -->
    <div style="background:#fff; border:1px solid #e2e8f0; border-radius:8px; overflow-x:auto; margin-bottom:24px;">
        <table style="width:100%; border-collapse:collapse; text-align:left; font-size:13px;">
            <thead>
                <tr style="background:#f8fafc; border-bottom:2px solid #e2e8f0; color:#475569; text-transform:uppercase; font-size:12px;">
                    <th style="padding:12px 16px;">Blood Type</th>
                    <th style="padding:12px 16px;">Donated</th>
                    <th style="padding:12px 16px;">Distributed</th>
                    <th style="padding:12px 16px;">Remaining Stock</th>
                </tr>
            </thead>
            <tbody>
                <?php foreach ($summary as $type => $row): ?>
                    <tr style="border-bottom:1px solid #f1f5f9;">
                        <td style="padding:10px 16px; font-weight:700;"><?php echo $type; ?></td>
                        <td style="padding:10px 16px; color:#16a34a; font-weight:700;"><?php echo $row['donated']; ?></td>
                        <td style="padding:10px 16px; color:#8b0000; font-weight:700;"><?php echo $row['distributed']; ?></td>
                        <td style="padding:10px 16px; font-weight:700;"><?php echo $row['remaining']; ?></td>
                    </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
    </div>

    <div style="background:#fff; border:1px solid #e2e8f0; border-radius:8px; padding:20px; margin-bottom:24px;">
        <h3 style="margin:0 0 16px; font-size:15px; font-weight:800; color:#0f172a;">Donated, Distributed, and Remaining Units by Blood Type</h3>
        <?php echo bloodsync_render_grouped_bar_chart($blood_types, $summary_chart_series, 'Donated, distributed, and remaining units by blood type'); ?>
    </div>

    <h3 id="donor-donation-records" style="margin:24px 0 12px; font-size:16px; font-weight:800; color:#0f172a;">Donor Donation Records</h3>
    <p style="margin:-4px 0 12px; color:#64748b; font-size:12px;">Donors who have donated to this chapter, with donation dates, units, and serial numbers.</p>
    <?php if ($donation_records_error): ?>
        <div style="background:#fef2f2; border-left:4px solid #dc2626; color:#b91c1c; padding:12px 16px; border-radius:6px; margin-bottom:12px; font-size:13px; font-weight:600;">⚠ <?php echo htmlspecialchars($donation_records_error); ?></div>
    <?php endif; ?>
    <form method="GET" action="generate_reports.php#donor-donation-records" style="display:grid; grid-template-columns:repeat(auto-fit,minmax(170px,1fr)); gap:12px; align-items:end; padding:14px; margin-bottom:12px; background:#fff; border:1px solid #e2e8f0; border-radius:8px;">
        <input type="hidden" name="period" value="<?php echo htmlspecialchars($period); ?>">
        <div>
            <label for="donorDonationSearch" style="display:block; margin-bottom:4px; color:#475569; font-size:11px; font-weight:700;">Donor</label>
            <input type="search" id="donorDonationSearch" name="donor_search" value="<?php echo htmlspecialchars($donor_search); ?>" maxlength="100" placeholder="Name, donor number, or ID" style="width:100%; padding:8px; border:1px solid #cbd5e1; border-radius:6px; box-sizing:border-box;">
        </div>
        <div>
            <label for="donationBloodTypeFilter" style="display:block; margin-bottom:4px; color:#475569; font-size:11px; font-weight:700;">Blood Type</label>
            <select id="donationBloodTypeFilter" name="donation_blood_type" style="width:100%; padding:8px; border:1px solid #cbd5e1; border-radius:6px;">
                <option value="">All blood types</option>
                <?php foreach ($blood_types as $type): ?>
                    <option value="<?php echo htmlspecialchars($type); ?>" <?php echo $donation_blood_type === $type ? 'selected' : ''; ?>><?php echo htmlspecialchars($type); ?></option>
                <?php endforeach; ?>
            </select>
        </div>
        <div>
            <label for="donationDateFrom" style="display:block; margin-bottom:4px; color:#475569; font-size:11px; font-weight:700;">From Date</label>
            <input type="date" lang="en-US" id="donationDateFrom" name="donation_from" value="<?php echo htmlspecialchars($donation_from); ?>" style="width:100%; padding:7px; border:1px solid #cbd5e1; border-radius:6px; box-sizing:border-box;">
        </div>
        <div>
            <label for="donationDateTo" style="display:block; margin-bottom:4px; color:#475569; font-size:11px; font-weight:700;">To Date</label>
            <input type="date" lang="en-US" id="donationDateTo" name="donation_to" value="<?php echo htmlspecialchars($donation_to); ?>" style="width:100%; padding:7px; border:1px solid #cbd5e1; border-radius:6px; box-sizing:border-box;">
        </div>
        <div style="display:flex; gap:8px;">
            <button type="submit" style="flex:1; padding:9px 12px; border:none; border-radius:6px; background:#8b0000; color:#fff; font-weight:700; cursor:pointer;">Filter</button>
            <a href="?period=<?php echo urlencode($period); ?>#donor-donation-records" style="flex:1; display:inline-flex; justify-content:center; align-items:center; padding:9px 12px; border:1px solid #cbd5e1; border-radius:6px; background:#f8fafc; color:#334155; font-size:12px; font-weight:700; text-decoration:none;">Clear</a>
        </div>
    </form>
    <div style="background:#fff; border:1px solid #e2e8f0; border-radius:8px; overflow-x:auto; margin-bottom:24px;">
        <table style="width:100%; border-collapse:collapse; text-align:left; font-size:13px;">
            <thead>
                <tr style="background:#f8fafc; border-bottom:2px solid #e2e8f0; color:#475569; text-transform:uppercase; font-size:12px;">
                    <th style="padding:12px 16px;">Donor</th>
                    <th style="padding:12px 16px;">Donor Number</th>
                    <th style="padding:12px 16px;">Donation Date</th>
                    <th style="padding:12px 16px;">Blood Type</th>
                    <th style="padding:12px 16px;">Units</th>
                    <th style="padding:12px 16px;">Unit Serial Number(s)</th>
                    <th style="padding:12px 16px;">Approval Status</th>
                </tr>
            </thead>
            <tbody>
                <?php if (empty($donation_records)): ?>
                    <tr><td colspan="7" style="padding:20px; text-align:center; color:#64748b;"><?php echo $donation_records_error ? 'Unable to display donation records.' : 'No donor donation records match these filters.'; ?></td></tr>
                <?php else: foreach ($donation_records as $donation_record):
                    $donor_name = trim((string)($donation_record['full_name'] ?? ''));
                    if ($donor_name === '') {
                        $donor_name = trim((string)($donation_record['username'] ?? '')) ?: 'Donor #' . (int)$donation_record['donor_id'];
                    }
                    $donor_number = trim((string)($donation_record['prc_blood_donor_number'] ?? ''));
                ?>
                    <tr style="border-bottom:1px solid #f1f5f9;">
                        <td style="padding:10px 16px; font-weight:700;"><?php echo htmlspecialchars($donor_name); ?></td>
                        <td style="padding:10px 16px;"><?php echo htmlspecialchars($donor_number !== '' ? $donor_number : '—'); ?></td>
                        <td style="padding:10px 16px;"><?php echo htmlspecialchars(bloodsync_format_date($donation_record['donation_date'])); ?></td>
                        <td style="padding:10px 16px; font-weight:700;"><?php echo htmlspecialchars($donation_record['blood_type']); ?></td>
                        <td style="padding:10px 16px;"><?php echo (int)$donation_record['units']; ?></td>
                        <td style="padding:10px 16px; font-family:monospace; font-size:12px;"><?php echo htmlspecialchars($donation_record['serial_numbers']); ?></td>
                        <td style="padding:10px 16px;"><?php echo htmlspecialchars($donation_record['approval_status']); ?></td>
                    </tr>
                <?php endforeach; endif; ?>
            </tbody>
        </table>
    </div>

    <!-- TRANSACTION TABLE -->
    <div style="background:#fff; border:1px solid #e2e8f0; border-radius:8px; padding:20px; margin-bottom:24px;">
        <h3 style="margin:0 0 16px; font-size:15px; font-weight:800; color:#0f172a;">Units Distributed by Facility (This Period)</h3>
        <?php echo bloodsync_render_grouped_bar_chart(
            array_keys($distribution_hospital_totals),
            [['label' => 'Units distributed', 'color' => '#8b0000', 'values' => array_values($distribution_hospital_totals)]],
            'Units distributed by facility this period'
        ); ?>
    </div>

    <h3 style="margin:0 0 12px 0; font-size:16px; font-weight:800; color:#0f172a;">Distribution Transactions This Period</h3>
    <div style="background:#fff; border:1px solid #e2e8f0; border-radius:8px; overflow-x:auto;">
        <table style="width:100%; border-collapse:collapse; text-align:left; font-size:13px;">
            <thead>
                <tr style="background:#f8fafc; border-bottom:2px solid #e2e8f0; color:#475569; text-transform:uppercase; font-size:12px;">
                    <th style="padding:12px 16px;">Date</th>
                    <th style="padding:12px 16px;">Destination / Hospital</th>
                    <th style="padding:12px 16px;">Blood Type</th>
                    <th style="padding:12px 16px;">Units</th>
                </tr>
            </thead>
            <tbody>
                <?php if (empty($distributions)): ?>
                    <tr><td colspan="4" style="padding:20px; text-align:center; color:#64748b;">No distributions recorded for this period.</td></tr>
                <?php else: foreach ($distributions as $d): ?>
                    <tr style="border-bottom:1px solid #f1f5f9;">
                        <td style="padding:10px 16px;"><?php echo htmlspecialchars(bloodsync_format_date($d['tx_date'] ?? null)); ?></td>
                        <td style="padding:10px 16px; font-weight:600;"><?php echo htmlspecialchars($d['hospital_name'] ?? 'N/A'); ?></td>
                        <td style="padding:10px 16px;"><?php echo htmlspecialchars($d['blood_type']); ?></td>
                        <td style="padding:10px 16px; font-weight:700;"><?php echo (int)($d['tx_units'] ?? 1); ?></td>
                    </tr>
                <?php endforeach; endif; ?>
            </tbody>
        </table>
    </div>
    <?php endif; ?>

    <?php if ($user_role === 'chapter'): ?>
    <h3 style="margin:24px 0 12px; font-size:16px; font-weight:800; color:#0f172a;">Donors by Municipality and Barangay</h3>
    <div style="background:#fff; border:1px solid #e2e8f0; border-radius:8px; padding:20px; margin-bottom:16px;">
        <h4 style="margin:0 0 16px; font-size:14px; font-weight:800; color:#0f172a;">Top Donor Locations</h4>
        <?php echo bloodsync_render_grouped_bar_chart(
            $donor_location_chart_labels,
            [['label' => 'Registered donors', 'color' => '#3b82f6', 'values' => $donor_location_chart_values]],
            'Top donor locations by registered donor count'
        ); ?>
    </div>
    <div style="background:#fff; border:1px solid #e2e8f0; border-radius:8px; overflow-x:auto; margin-bottom:24px;">
        <table style="width:100%; border-collapse:collapse; text-align:left; font-size:13px;">
            <thead>
                <tr style="background:#f8fafc; border-bottom:2px solid #e2e8f0; color:#475569; text-transform:uppercase; font-size:12px;">
                    <th style="padding:12px 16px;">Rank</th>
                    <th style="padding:12px 16px;">Municipality</th>
                    <th style="padding:12px 16px;">Barangay</th>
                    <th style="padding:12px 16px;">Registered donors</th>
                </tr>
            </thead>
            <tbody>
                <?php if ($user_role !== 'chapter' || empty($donor_location_rows)): ?>
                    <tr><td colspan="4" style="padding:20px; text-align:center; color:#64748b;">No donor address data recorded for this chapter.</td></tr>
                <?php else: foreach ($donor_location_rows as $location_rank => $donor_location): ?>
                    <tr style="border-bottom:1px solid #f1f5f9;">
                        <td style="padding:10px 16px; font-weight:700; color:#64748b;"><?php echo $location_rank + 1; ?></td>
                        <td style="padding:10px 16px; font-weight:700;"><?php echo htmlspecialchars($donor_location['municipality']); ?></td>
                        <td style="padding:10px 16px;"><?php echo htmlspecialchars($donor_location['barangay']); ?></td>
                        <td style="padding:10px 16px; font-weight:700; color:#8b0000;"><?php echo (int)$donor_location['donor_count']; ?></td>
                    </tr>
                <?php endforeach; endif; ?>
            </tbody>
        </table>
    </div>
    <?php endif; ?>

    <h3 style="margin:24px 0 12px; font-size:16px; font-weight:800; color:#0f172a;">Transfusions by Patient Municipality</h3>
    <div style="background:#fff; border:1px solid #e2e8f0; border-radius:8px; padding:20px; margin-bottom:16px;">
        <h4 style="margin:0 0 16px; font-size:14px; font-weight:800; color:#0f172a;">Transfused Units by Municipality</h4>
        <?php echo bloodsync_render_grouped_bar_chart(
            $transfusion_chart_labels,
            [['label' => 'Transfused units', 'color' => '#dc2626', 'values' => $transfusion_chart_values]],
            'Transfused units by municipality'
        ); ?>
    </div>
    <div style="background:#fff; border:1px solid #e2e8f0; border-radius:8px; overflow-x:auto; margin-bottom:24px;">
        <table style="width:100%; border-collapse:collapse; text-align:left; font-size:13px;">
            <thead><tr style="background:#f8fafc; border-bottom:2px solid #e2e8f0; color:#475569; text-transform:uppercase; font-size:12px;"><th style="padding:12px 16px;">Municipality</th><?php if ($user_role === 'hospital'): ?><th style="padding:12px 16px;">Patient</th><?php endif; ?><th style="padding:12px 16px;">Transfused units</th></tr></thead>
            <tbody>
                <?php if (empty($municipality_rows)): ?>
                    <tr><td colspan="<?php echo $user_role === 'hospital' ? 3 : 2; ?>" style="padding:20px; text-align:center; color:#64748b;">No transfusions recorded for this period.</td></tr>
                <?php else: foreach ($municipality_rows as $municipality_row): ?>
                    <tr style="border-bottom:1px solid #f1f5f9;">
                        <td style="padding:10px 16px;"><?php echo htmlspecialchars($municipality_row['municipality']); ?></td>
                        <?php if ($user_role === 'hospital'): ?><td style="padding:10px 16px;"><?php echo htmlspecialchars($municipality_row['patient_name']); ?></td><?php endif; ?>
                        <td style="padding:10px 16px; font-weight:700;"><?php echo (int)$municipality_row['transfused_units']; ?></td>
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