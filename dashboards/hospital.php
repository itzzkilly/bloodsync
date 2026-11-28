<?php
session_start();

// 1. SECURITY CHECK: Verify user is logged in as a hospital
if (!isset($_SESSION['username']) || ($_SESSION['role'] ?? '') !== 'hospital') {
    echo "<script>alert('Unauthorized access. Please log in as a hospital.'); window.location='../index.php';</script>";
    exit();
}

// 2. FETCH HOSPITAL DETAILS FROM SESSION OR DATABASE
require_once "../config/db.php";
require_once "../includes/blood_request_helpers.php";
require_once "../includes/critical_stock_helpers.php";
bloodsync_ensure_critical_stock_schema($pdo);

$username = $_SESSION['username'];
$chapter_name = 'Red Cross Chapter';

try {
    $stmt = $pdo->prepare("
        SELECT h.*, c.chapter_name AS registered_chapter_name
        FROM hospitals h
        LEFT JOIN chapters c ON c.id = h.chapter_id
        WHERE h.username = ?
    ");
    $stmt->execute([$username]);
    $hospital = $stmt->fetch();

    if ($hospital) {
        $hospital_id   = $hospital['id'];
        $hospital_name = $hospital['hospital_name'];
        $location      = $hospital['location'];
        $chapter_name  = $hospital['registered_chapter_name'] ?: $chapter_name;
    } else {
        $hospital_id   = null;
        $hospital_name = $_SESSION['hospital_name'] ?? 'Partner Hospital';
        $location      = $_SESSION['location'] ?? 'Guimaras';
        $chapter_name  = $_SESSION['chapter_name'] ?? $chapter_name;
    }
} catch (PDOException $e) {
    $hospital_id   = null;
    $hospital_name = $_SESSION['hospital_name'] ?? 'Partner Hospital';
    $location      = $_SESSION['location'] ?? 'Guimaras';
    $chapter_name  = $_SESSION['chapter_name'] ?? $chapter_name;
}

// Set $page_title to the hospital name so header.php renders it in the facility heading
$page_title = $hospital_name;

?>


<?php
$buffer_stock_rows = [];
$available_stock = [];
$critical_stock_error = '';
$open_request_count = null;
$request_summary_error = '';
if ($hospital_id) {
    try {
        bloodsync_reconcile_hospital_critical_stock($pdo, $hospital_id);
        $available_stock = bloodsync_hospital_available_stock($pdo, $hospital_id);
        $buffer_stmt = $pdo->prepare("SELECT blood_type, component, buffer_quantity FROM hospital_buffer_stocks WHERE hospital_id = ? ORDER BY blood_type, component");
        $buffer_stmt->execute([$hospital_id]);
        $buffer_stock_rows = $buffer_stmt->fetchAll(PDO::FETCH_ASSOC);
    } catch (Throwable $e) {
        error_log('Hospital critical stock dashboard failed: ' . $e->getMessage());
        $critical_stock_error = 'Critical stock monitoring is currently unavailable. Please try again later.';
    }

    try {
        $request_count_stmt = $pdo->prepare("
            SELECT COUNT(*)
            FROM blood_requests
            WHERE hospital_id = ?
              AND status IN ('Pending', 'Partially Approved', 'Approved', 'Shipped')
        ");
        $request_count_stmt->execute([$hospital_id]);
        $open_request_count = (int)$request_count_stmt->fetchColumn();
    } catch (PDOException $e) {
        error_log('Hospital dashboard request summary failed: ' . $e->getMessage());
        $request_summary_error = 'Request summary is currently unavailable.';
    }
}
$total_available_units = 0;
foreach ($available_stock as $component_stock) {
    foreach ($component_stock as $unit_count) {
        $total_available_units += (int)$unit_count;
    }
}

// Render the shared page shell only after POST redirects have been handled.
include_once "../includes/header.php";
?>

<div class="admin-wrapper" style="max-width:1100px; width:100%; margin:0 auto; padding:24px;">
<section class="card" style="background:#fff; border:1px solid #e2e8f0; border-left:5px solid #8b0000; border-radius:10px; padding:20px; margin-bottom:24px;">
    <div style="display:flex; justify-content:space-between; align-items:center; gap:12px; flex-wrap:wrap; margin-bottom:12px;">
        <div>
            <h2 style="margin:0; font-size:18px; font-weight:800; color:#0f172a;">Buffer Stock Monitoring</h2>
            <p style="margin:4px 0 0; color:#475569; font-size:13px;">Available, unexpired units compared with your declared minimums.</p>
        </div>
        <a href="hospital_buffer_stock.php" style="background:#8b0000; color:#fff; text-decoration:none; padding:10px 14px; border-radius:6px; font-size:13px; font-weight:700;">Manage Buffer Stock</a>
    </div>
    <?php if ($critical_stock_error): ?>
        <div role="alert" style="background:#fef2f2; border-left:4px solid #dc2626; color:#b91c1c; padding:10px 12px; border-radius:6px; font-size:12px; font-weight:600;"><?php echo htmlspecialchars($critical_stock_error); ?></div>
    <?php elseif (!$buffer_stock_rows): ?>
        <p style="margin:0; color:#64748b; font-size:13px;">No buffer requirements configured. Set minimums to enable critical stock alerts.</p>
    <?php else: ?>
        <div style="overflow-x:auto;">
            <table style="width:100%; min-width:650px; border-collapse:collapse; text-align:left; font-size:12px;">
                <thead><tr style="background:#f8fafc; color:#475569; text-transform:uppercase; font-size:10px;">
                    <th style="padding:10px;">Blood Type</th><th style="padding:10px;">Component</th><th style="padding:10px;">Current Available</th><th style="padding:10px;">Buffer Stock</th><th style="padding:10px;">Deficit / Surplus</th><th style="padding:10px;">Condition</th>
                </tr></thead>
                <tbody>
                    <?php foreach ($buffer_stock_rows as $buffer_row):
                        $current_units = (int)($available_stock[$buffer_row['blood_type']][$buffer_row['component']] ?? 0);
                        $buffer_units = (int)$buffer_row['buffer_quantity'];
                        $deficit = max(0, $buffer_units - $current_units);
                        $is_critical = $deficit > 0;
                    ?>
                        <tr style="border-top:1px solid #f1f5f9;">
                            <td style="padding:10px; font-weight:800; color:#8b0000;"><?php echo htmlspecialchars($buffer_row['blood_type']); ?></td>
                            <td style="padding:10px;"><?php echo htmlspecialchars($buffer_row['component']); ?></td>
                            <td style="padding:10px;"><?php echo $current_units; ?> unit(s)</td>
                            <td style="padding:10px;"><?php echo $buffer_units; ?> unit(s)</td>
                            <td style="padding:10px; color:<?php echo $is_critical ? '#b91c1c' : '#166534'; ?>; font-weight:700;"><?php echo $is_critical ? 'Deficit: ' . $deficit : 'Surplus: ' . max(0, $current_units - $buffer_units); ?> unit(s)</td>
                            <td style="padding:10px;"><span style="padding:3px 8px; border-radius:10px; background:<?php echo $is_critical ? '#fee2e2' : '#dcfce7'; ?>; color:<?php echo $is_critical ? '#991b1b' : '#166534'; ?>; font-size:10px; font-weight:700;"><?php echo $is_critical ? 'Critical' : 'Normal'; ?></span></td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    <?php endif; ?>
</section>

    <section class="card" style="background:#fff; padding:20px; border-radius:10px; border-left:5px solid #2563eb; box-shadow:0 2px 8px rgba(15,23,42,0.06); margin-bottom:24px;">
        <h2 style="margin:0 0 6px; color:#0f172a; font-size:20px;">Hospital Overview</h2>
        <p style="margin:0; color:#475569; font-size:14px;">Location: <?php echo htmlspecialchars($location); ?> <span aria-hidden="true">|</span> Registered with <?php echo htmlspecialchars($chapter_name); ?></p>
    </section>

    <?php if ($request_summary_error): ?>
        <div role="alert" style="background:#fef2f2; border-left:4px solid #dc2626; color:#b91c1c; padding:12px 16px; border-radius:6px; margin-bottom:20px; font-size:14px; font-weight:600;"><?php echo htmlspecialchars($request_summary_error); ?></div>
    <?php endif; ?>

    <!-- STATS OVERVIEW -->
    <div style="display: grid; grid-template-columns: repeat(auto-fit, minmax(220px, 1fr)); gap: 20px; margin-bottom: 30px;">
        <div class="card" style="background: #fff; padding: 20px; border-radius: 8px; box-shadow: 0 2px 4px rgba(0,0,0,0.05);">
            <h3 style="margin: 0; color: #475569; font-size: 12px; text-transform: uppercase;">Open Requests</h3>
            <p style="font-size: 24px; font-weight: 800; color: #0f172a; margin: 8px 0 0 0;"><?php echo $open_request_count === null ? '—' : $open_request_count; ?></p>
        </div>

        <div class="card" style="background: #fff; padding: 20px; border-radius: 8px; box-shadow: 0 2px 4px rgba(0,0,0,0.05);">
            <h3 style="margin: 0; color: #475569; font-size: 12px; text-transform: uppercase;">Available Blood Units</h3>
            <p style="font-size: 24px; font-weight: 800; color: #166534; margin: 8px 0 0 0;"><?php echo ($critical_stock_error || !$hospital_id) ? '—' : $total_available_units; ?></p>
        </div>

        <div class="card" style="background: #fff; padding: 20px; border-radius: 8px; box-shadow: 0 2px 4px rgba(0,0,0,0.05);">
            <h3 style="margin: 0; color: #475569; font-size: 12px; text-transform: uppercase;">Registered Red Cross Chapter</h3>
            <p style="font-size: 18px; font-weight: 700; color: #8b0000; margin: 8px 0 0 0;"><?php echo htmlspecialchars($chapter_name); ?></p>
        </div>
    </div>

    <!-- ACTIONS GRID -->
    <h2 style="color:#0f172a; font-size:18px; margin:0 0 14px;">Quick Actions</h2>
    <div style="display: grid; grid-template-columns: repeat(auto-fit, minmax(280px, 1fr)); gap: 20px;">
        
        <div class="card" style="background: #fff; padding: 20px; border-radius: 8px; box-shadow: 0 2px 4px rgba(0,0,0,0.05);">
            <h4 style="margin-top: 0; color: #1e293b;">Request Blood Units</h4>
            <p style="font-size: 13px; color: #64748b; line-height: 1.5;">Submit an urgent or routine blood requisition to <?php echo htmlspecialchars($chapter_name); ?>.</p>
            <a href="manage_requests.php" style="display:inline-block; background-color:#8b0000; color:#fff; text-decoration:none; padding:9px 16px; border-radius:5px; font-weight:bold; font-size:13px;">Request Blood</a>
        </div>

        <div class="card" style="background: #fff; padding: 20px; border-radius: 8px; box-shadow: 0 2px 4px rgba(0,0,0,0.05);">
            <h4 style="margin-top: 0; color: #1e293b;">Requisition History</h4>
            <p style="font-size: 13px; color: #64748b; line-height: 1.5;">View approved requests, pending approvals, and past fulfillment reports.</p>
            <a href="manage_requests.php" style="display:inline-block; background-color:#475569; color:#fff; text-decoration:none; padding:9px 16px; border-radius:5px; font-weight:bold; font-size:13px;">View History</a>
        </div>

        <div class="card" style="background: #fff; padding: 20px; border-radius: 8px; box-shadow: 0 2px 4px rgba(0,0,0,0.05);">
            <h4 style="margin-top: 0; color: #1e293b;">Patients Who Need Blood</h4>
            <p style="font-size: 13px; color: #64748b; line-height: 1.5;">View all patient blood requests recorded by this hospital.</p>
            <a href="hospital_patients.php" style="display:inline-block; background-color:#075985; color:#fff; text-decoration:none; padding:9px 16px; border-radius:5px; font-weight:bold; font-size:13px;">View Patients</a>
        </div>

        <div class="card" style="background: #fff; padding: 20px; border-radius: 8px; box-shadow: 0 2px 4px rgba(0,0,0,0.05);">
            <h4 style="margin-top: 0; color: #1e293b;">Blood Availability</h4>
            <p style="font-size: 13px; color: #64748b; line-height: 1.5;">View available blood units, serial numbers, components, and expiration dates.</p>
            <a href="hospital_inventory.php" style="display:inline-block; background-color:#166534; color:#fff; text-decoration:none; padding:9px 16px; border-radius:5px; font-weight:bold; font-size:13px;">View Blood Units</a>
        </div>

    </div>

</div>

</main> <!-- Close Main Container opened in header.php -->
</div> <!-- Close Body Wrapper Container opened in header.php -->

</body>
</html>
