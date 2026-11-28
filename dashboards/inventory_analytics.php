<?php
// analytics.php
if (session_status() === PHP_SESSION_NONE) { session_start(); }

$user_role = $_SESSION['role'] ?? '';
if (!isset($_SESSION['username']) || !in_array($user_role, ['chapter', 'hospital'])) {
    echo "<script>alert('Unauthorized access. Please log in.'); window.location='../index.php';</script>";
    exit();
}

require_once "../config/db.php";
require_once "../includes/chart_helpers.php";

$username    = $_SESSION['username'];
$chapter_id  = $_SESSION['chapter_id'] ?? null;
$page_title  = "Inventory Analytics";
$blood_types = ['A+','A-','B+','B-','AB+','AB-','O+','O-'];

// Resolve chapter_id if missing from session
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

/* =========================================================================
   HOSPITAL VIEW — Read-only availability metrics
   ========================================================================= */
if ($user_role === 'hospital') {
    $page_title = "Blood Availability";

    $h_stmt = $pdo->prepare("SELECT * FROM hospitals WHERE username = ? LIMIT 1");
    $h_stmt->execute([$username]);
    $hospital = $h_stmt->fetch();

    $own_stock = array_fill_keys($blood_types, 0);
    $chapter_stock = array_fill_keys($blood_types, 0);

    if ($hospital) {
        $assigned_chapter_id = $hospital['chapter_id'] ?? $chapter_id;

        // Facility's Own Inventory
        try {
            $stmt = $pdo->prepare("SELECT blood_type, units AS total FROM hospital_inventory WHERE hospital_id = ?");
            $stmt->execute([$hospital['id']]);
            while ($row = $stmt->fetch()) { 
                if (isset($own_stock[$row['blood_type']])) {
                    $own_stock[$row['blood_type']] = (int)$row['total']; 
                }
            }
        } catch (PDOException $e) {}

        // Red Cross Chapter Stock Reference
        try {
            $stmt = $pdo->prepare("SELECT blood_type, COUNT(*) AS total FROM blood_units WHERE chapter_id = ? AND status = 'Available' GROUP BY blood_type");
            $stmt->execute([$assigned_chapter_id]);
            while ($row = $stmt->fetch()) { 
                if (isset($chapter_stock[$row['blood_type']])) {
                    $chapter_stock[$row['blood_type']] = (int)$row['total']; 
                }
            }
        } catch (PDOException $e) {}
    }

    include_once "../includes/header.php";
    ?>

    <div style="padding: 24px; flex: 1;">

        <div style="background:#fff; border:1px solid #e2e8f0; border-radius:8px; padding:20px; margin-bottom:24px;">
            <h3 style="margin:0 0 4px; font-size:15px; font-weight:800; color:#0f172a;">Facility and Chapter Stock by Blood Type</h3>
            <p style="margin:0 0 16px; font-size:12px; color:#64748b;">Compare your facility's recorded units with available units in your linked chapter.</p>
            <?php echo bloodsync_render_grouped_bar_chart($blood_types, [
                ['label' => 'Facility stock', 'color' => '#3b82f6', 'values' => array_values($own_stock)],
                ['label' => 'Chapter stock', 'color' => '#8b0000', 'values' => array_values($chapter_stock)],
            ], 'Facility and chapter blood stock by blood type'); ?>
        </div>

    </div>

    </main>
    </div>
    </body>
    </html>
    <?php
    exit();
}

/* =========================================================================
   CHAPTER VIEW — Chapter Analytics Metrics & Trends
   ========================================================================= */
$stock_by_type = array_fill_keys($blood_types, 0);
try {
    $stmt = $pdo->prepare("SELECT blood_type, COUNT(*) AS total FROM blood_units WHERE chapter_id = ? AND status = 'Available' GROUP BY blood_type");
    $stmt->execute([$chapter_id]);
    while ($row = $stmt->fetch()) { 
        if (isset($stock_by_type[$row['blood_type']])) {
            $stock_by_type[$row['blood_type']] = (int)$row['total']; 
        }
    }
} catch (PDOException $e) {}

// 6-Month hospital distribution trend. Delivery confirmation updates updated_at.
$monthly_distributed = [];
try {
    $stmt = $pdo->prepare("
        SELECT DATE_FORMAT(COALESCE(updated_at, created_at), '%Y-%m') AS ym, SUM(units) AS total
        FROM blood_requests
        WHERE chapter_id = ?
          AND status IN ('Delivered', 'Transfused', 'Fulfilled')
          AND COALESCE(updated_at, created_at) >= DATE_SUB(CURDATE(), INTERVAL 6 MONTH)
        GROUP BY ym ORDER BY ym ASC
    ");
    $stmt->execute([$chapter_id]);
    while ($row = $stmt->fetch()) { $monthly_distributed[$row['ym']] = (int)$row['total']; }
} catch (PDOException $e) {}

// 6-Month Donation Trend
$monthly_donated = [];
try {
    $stmt = $pdo->prepare("
        SELECT DATE_FORMAT(collected_at, '%Y-%m') AS ym, COUNT(*) AS total
        FROM blood_units
        WHERE chapter_id = ? AND collected_at >= DATE_SUB(CURDATE(), INTERVAL 6 MONTH)
        GROUP BY ym ORDER BY ym ASC
    ");
    $stmt->execute([$chapter_id]);
    while ($row = $stmt->fetch()) { $monthly_donated[$row['ym']] = (int)$row['total']; }
} catch (PDOException $e) {
    try {
        $stmt = $pdo->prepare("
            SELECT DATE_FORMAT(donation_date, '%Y-%m') AS ym, SUM(units) AS total
            FROM donation_records
            WHERE chapter_id = ? AND donation_date >= DATE_SUB(CURDATE(), INTERVAL 6 MONTH)
            GROUP BY ym ORDER BY ym ASC
        ");
        $stmt->execute([$chapter_id]);
        while ($row = $stmt->fetch()) { $monthly_donated[$row['ym']] = (int)$row['total']; }
    } catch (PDOException $e2) {}
}

// Top Recipient Facilities
$top_hospitals = [];
try {
    $stmt = $pdo->prepare("
        SELECT COALESCE(h.hospital_name, 'Unknown Hospital') AS hospital_name, SUM(r.units) AS total
        FROM blood_requests r
        LEFT JOIN hospitals h ON r.hospital_id = h.id
        WHERE r.chapter_id = ?
          AND r.status IN ('Delivered', 'Transfused', 'Fulfilled')
        GROUP BY r.hospital_id, h.hospital_name ORDER BY total DESC LIMIT 5
    ");
    $stmt->execute([$chapter_id]);
    $top_hospitals = $stmt->fetchAll();
} catch (PDOException $e) {}
$month_chart_labels = [];
$monthly_donated_chart = [];
$monthly_distributed_chart = [];
$current_month = new DateTimeImmutable('first day of this month');
for ($months_ago = 5; $months_ago >= 0; $months_ago--) {
    $month = $current_month->modify('-' . $months_ago . ' months');
    $month_key = $month->format('Y-m');
    $month_chart_labels[] = $month->format('M Y');
    $monthly_donated_chart[] = (int)($monthly_donated[$month_key] ?? 0);
    $monthly_distributed_chart[] = (int)($monthly_distributed[$month_key] ?? 0);
}

include_once "../includes/header.php";
?>

<div style="padding: 24px; flex: 1;">

    <!-- CURRENT STOCK BREAKDOWN -->
    <div style="background:#fff; border:1px solid #e2e8f0; border-radius:8px; padding:20px; margin-bottom:24px;">
        <h3 style="margin:0 0 16px 0; font-size:15px; font-weight:800; color:#0f172a;">Current Stock Distribution by Blood Type</h3>
        <?php echo bloodsync_render_grouped_bar_chart($blood_types, [
            ['label' => 'Available units', 'color' => '#8b0000', 'values' => array_values($stock_by_type)],
        ], 'Available inventory by blood type'); ?>
    </div>

    <div style="background:#fff; border:1px solid #e2e8f0; border-radius:8px; padding:20px; margin-bottom:24px;">
        <h3 style="margin:0 0 16px; font-size:15px; font-weight:800; color:#0f172a;">Donations and Distributions by Month</h3>
        <?php if (empty($monthly_donated) && empty($monthly_distributed)): ?>
            <p style="margin:0 0 12px; color:#64748b; font-size:13px;">No donation or distribution records were found for the last six months; the chart displays zero values.</p>
        <?php endif; ?>
        <?php echo bloodsync_render_grouped_bar_chart($month_chart_labels, [
            ['label' => 'Donated units', 'color' => '#16a34a', 'values' => $monthly_donated_chart],
            ['label' => 'Distributed units', 'color' => '#dc2626', 'values' => $monthly_distributed_chart],
        ], 'Units donated and distributed in the last six months'); ?>
    </div>

    <!-- TOP DESTINATION HOSPITALS / CHAPTERS -->
    <div style="background:#fff; border:1px solid #e2e8f0; border-radius:8px; padding:20px;">
        <h3 style="margin:0 0 16px 0; font-size:15px; font-weight:800; color:#0f172a;">Top Facilities by Units Received</h3>
        <?php echo bloodsync_render_grouped_bar_chart(
            array_column($top_hospitals, 'hospital_name'),
            [['label' => 'Units received', 'color' => '#3b82f6', 'values' => array_map('intval', array_column($top_hospitals, 'total'))]],
            'Top facilities by units received'
        ); ?>
    </div>

</div>

</main>
</div>
</body>
</html>