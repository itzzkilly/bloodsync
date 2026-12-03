<?php
if (session_status() === PHP_SESSION_NONE) { session_start(); }

// Chapter-only page. Inventory units remain assigned to the authenticated chapter.
if (!isset($_SESSION['username']) || ($_SESSION['role'] ?? '') !== 'chapter') {
    echo "<script>alert('Unauthorized access. Please log in as a Red Cross Chapter.'); window.location='../index.php';</script>";
    exit();
}

require_once "../config/db.php";
require_once "../includes/blood_request_helpers.php";
require_once "../includes/blood_unit_helpers.php";
require_once "../includes/address_helpers.php";

$username   = $_SESSION['username'];
$page_title = "Manage Inventory";
$blood_types = ['A+','A-','B+','B-','AB+','AB-','O+','O-'];
$component_shelf_life_days = bloodsync_get_chapter_component_shelf_life_days($pdo, $username);
$low_stock_threshold = 10;
$success_msg = "";
$error_msg   = "";

// Resolve the chapter's province so inventory is shared only within that province.
$ch_stmt = $pdo->prepare("SELECT id, chapter_name, location_type, location_name, region_code, province_code, citymun_code FROM chapters WHERE LOWER(username) = LOWER(?) LIMIT 1");
$ch_stmt->execute([$username]);
$chapter = $ch_stmt->fetch(PDO::FETCH_ASSOC);
$chapter_id = $chapter ? (int)$chapter['id'] : 0;
$region_code = $chapter['region_code'] ?? '';
$province_code = $chapter['province_code'] ?? '';
$chapter_location = $chapter
    ? bloodsync_validate_chapter_location((string)($chapter['location_type'] ?? ''), [
        'region_code' => $region_code,
        'province_code' => $province_code,
        'citymun_code' => $chapter['citymun_code'] ?? '',
    ])
    : ['valid' => false];
$province_name = $chapter_location['valid']
    ? $chapter_location['province_name']
    : '';

if (!$chapter_location['valid']) {
    $error_msg = "Your chapter's province is missing or invalid. Ask a PRC administrator to update the chapter's location before managing inventory.";
}

// Auto-expire serialized units whose expiration date has passed
if ($chapter_location['valid']) {
    try {
        $pdo->prepare("UPDATE blood_units SET status = 'Expired' WHERE chapter_id IN (SELECT id FROM chapters WHERE region_code = ? AND province_code = ?) AND status = 'Available' AND expiration_date IS NOT NULL AND expiration_date < CURDATE()")
            ->execute([$region_code, $province_code]);
    } catch (PDOException $e) { /* table may not exist yet until migration runs */ }
}

// Handle actions
if ($_SERVER['REQUEST_METHOD'] === 'POST' && $chapter_location['valid']) {
    $action = $_POST['action'] ?? '';

    try {
        if ($action === 'add_stock') {
            $blood_type      = $_POST['blood_type'] ?? '';
            $component       = $_POST['component'] ?? 'Whole Blood';
            $collection_date = $_POST['collection_date'] ?? null;
            $quantity        = filter_var($_POST['quantity'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
            $expiration_date = bloodsync_chapter_expiration_date($pdo, $username, $collection_date, $component);

            if (!in_array($blood_type, $blood_types, true) || !$collection_date || !$expiration_date || $quantity === false) {
                $error_msg = "Please provide a valid blood type, collection date, component, and quantity of at least one unit.";
            } else {
                bloodsync_ensure_serial_number_schema($pdo);
                $pdo->beginTransaction();
                try {
                    $stmt = $pdo->prepare("INSERT INTO blood_units (serial_number, donor_id, donation_record_id, blood_type, component, chapter_id, status, collection_date, expiration_date) VALUES (?, NULL, NULL, ?, ?, ?, 'Available', ?, ?)");
                    for ($unit_index = 0; $unit_index < $quantity; $unit_index++) {
                        $serial_number = bloodsync_generate_serial_number($pdo, $username);
                        $stmt->execute([$serial_number, $blood_type, $component, $chapter_id, $collection_date, $expiration_date]);
                    }
                    $pdo->commit();
                    $success_msg = "{$quantity} serialized blood unit(s) added to inventory. Their auto-generated serial numbers are listed below.";
                } catch (Throwable $e) {
                    if ($pdo->inTransaction()) {
                        $pdo->rollBack();
                    }
                    throw $e;
                }
            }
        } elseif ($action === 'dispose_stock') {
            $id = (int)($_POST['id'] ?? 0);
            $stmt = $pdo->prepare("UPDATE blood_units SET status = 'Disposed' WHERE id = ? AND chapter_id IN (SELECT id FROM chapters WHERE region_code = ? AND province_code = ?) AND status IN ('Available', 'Expired')");
            $stmt->execute([$id, $region_code, $province_code]);
            $success_msg = $stmt->rowCount() > 0 ? "Blood unit marked as disposed." : "This blood unit cannot be disposed in its current status.";
        }
    } catch (InvalidArgumentException $e) {
        $error_msg = $e->getMessage();
    } catch (PDOException $e) {
        $error_msg = "Database error: " . $e->getMessage();
    } catch (RuntimeException $e) {
        $error_msg = $e->getMessage();
    }
} elseif ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $error_msg = "Inventory actions are unavailable until your chapter's province is configured.";
}

// Aggregate stock by blood type
$blood_counts = array_fill_keys($blood_types, 0);
if ($chapter_location['valid']) {
    try {
        $stmt = $pdo->prepare("SELECT blood_type, COUNT(*) AS total FROM blood_units WHERE chapter_id IN (SELECT id FROM chapters WHERE region_code = ? AND province_code = ?) AND status = 'Available' GROUP BY blood_type");
        $stmt->execute([$region_code, $province_code]);
        while ($row = $stmt->fetch()) {
            $blood_counts[$row['blood_type']] = (int)$row['total'];
        }
    } catch (PDOException $e) { /* leave zeros if table doesn't exist yet */ }
}

$component_stock = [];
if ($chapter_location['valid']) {
    try {
        $stmt = $pdo->prepare("SELECT blood_type, component, COUNT(*) AS total FROM blood_units WHERE chapter_id IN (SELECT id FROM chapters WHERE region_code = ? AND province_code = ?) AND status = 'Available' GROUP BY blood_type, component ORDER BY blood_type, component");
        $stmt->execute([$region_code, $province_code]);
        $component_stock = $stmt->fetchAll();
    } catch (PDOException $e) { $component_stock = []; }
}


// Individual serialized units (for expiration tracking / editing)
$batches = [];
if ($chapter_location['valid']) {
    try {
        $stmt = $pdo->prepare("SELECT bu.*, c.chapter_name AS owner_chapter_name, d.full_name AS donor_name, d.prc_blood_donor_number AS donor_prc_number, d.contact_number AS donor_contact_number, d.email AS donor_email, d.perm_brgy AS donor_barangay, d.perm_town AS donor_municipality, d.perm_province AS donor_province FROM blood_units bu JOIN chapters c ON c.id = bu.chapter_id LEFT JOIN donors d ON d.id = bu.donor_id WHERE c.region_code = ? AND c.province_code = ? ORDER BY (bu.expiration_date IS NULL), bu.expiration_date ASC, bu.created_at DESC");
        $stmt->execute([$region_code, $province_code]);
        $batches = $stmt->fetchAll();
    } catch (PDOException $e) { $batches = []; }
}

include_once "../includes/header.php";
?>

<div style="padding: 24px; flex: 1;">

    <?php if ($success_msg): ?>
        <div role="status" aria-live="polite" style="background: #f0fdf4; border-left: 4px solid #16a34a; color: #15803d; padding: 12px 16px; border-radius: 6px; margin-bottom: 20px; font-size: 14px; font-weight: 600;">✓ <?php echo htmlspecialchars($success_msg); ?></div>
    <?php endif; ?>
    <?php if ($error_msg): ?>
        <div role="alert" style="background: #fef2f2; border-left: 4px solid #dc2626; color: #b91c1c; padding: 12px 16px; border-radius: 6px; margin-bottom: 20px; font-size: 14px; font-weight: 600;">⚠ <?php echo htmlspecialchars($error_msg); ?></div>
    <?php endif; ?>

    <!-- CHAPTER STOCK BY BLOOD TYPE -->
    <div style="margin-bottom: 24px;">
        <div style="display:flex; justify-content:space-between; align-items:center; margin-bottom: 12px;">
            <h3 style="margin: 0; font-size: 16px; font-weight: 800; color: #0f172a;">Province-wide Blood Stock by Type — <?php echo htmlspecialchars($province_name); ?></h3>
            <a href="chapter_requests.php" style="font-size:12px; color:#8b0000; text-decoration:none; font-weight:700;">Request from Another Chapter →</a>
        </div>
        <div style="display: grid; grid-template-columns: repeat(auto-fit, minmax(130px, 1fr)); gap: 12px;">
            <?php foreach ($blood_counts as $type => $units): ?>
                <?php $is_critical = $units < $low_stock_threshold; ?>
                <div style="background: <?php echo $is_critical ? '#fef2f2' : '#ffffff'; ?>; border: 1px solid <?php echo $is_critical ? '#fca5a5' : '#e2e8f0'; ?>; border-radius: 8px; padding: 16px; text-align: center;">
                    <span style="display: inline-block; font-size: 14px; font-weight: 800; color: #8b0000; background: #fee2e2; width: 36px; height: 36px; line-height: 36px; border-radius: 50%; margin-bottom: 8px;"><?php echo $type; ?></span>
                    <div style="font-size: 22px; font-weight: 800; color: #0f172a;"><?php echo $units; ?></div>
                    <span style="font-size: 11px; font-weight: 700; color: <?php echo $is_critical ? '#dc2626' : '#16a34a'; ?>;"><?php echo $is_critical ? 'Critical Stock' : 'Sufficient'; ?></span>
                </div>
            <?php endforeach; ?>
        </div>
    </div>

    <!-- COMPONENT AVAILABILITY BY BLOOD TYPE -->
    <div style="margin-bottom: 24px;">
        <h3 style="margin: 0 0 12px 0; font-size: 16px; font-weight: 800; color: #0f172a;">Province-wide Component Availability by Blood Type</h3>
        <div style="background:#fff; border:1px solid #e2e8f0; border-radius:8px; max-height:260px; overflow:auto;">
            <table style="width:100%; border-collapse:collapse; text-align:left; font-size:13px;">
                <thead style="position:sticky; top:0; z-index:1;">
                    <tr style="background:#f8fafc; border-bottom:2px solid #e2e8f0; color:#475569; text-transform:uppercase; font-size:12px;">
                        <th style="padding:10px 16px;">Blood Type</th>
                        <th style="padding:10px 16px;">Component</th>
                        <th style="padding:10px 16px;">Available Units</th>
                    </tr>
                </thead>
                <tbody>
                <?php if (empty($component_stock)): ?>
                    <tr><td colspan="3" style="padding:16px; text-align:center; color:#64748b;">No component data yet.</td></tr>
                <?php else: foreach ($component_stock as $cs): ?>
                    <tr style="border-bottom:1px solid #f1f5f9;">
                        <td style="padding:8px 16px; font-weight:700;"><?php echo htmlspecialchars($cs['blood_type']); ?></td>
                        <td style="padding:8px 16px;"><?php echo htmlspecialchars($cs['component']); ?></td>
                        <td style="padding:8px 16px; font-weight:700;"><?php echo (int)$cs['total']; ?></td>
                    </tr>
                <?php endforeach; endif; ?>
                </tbody>
            </table>
        </div>
    </div>

    <!-- ADD NEW SERIALIZED UNIT -->
    <div style="background: #ffffff; border-radius: 8px; border: 1px solid #e2e8f0; padding: 20px; margin-bottom: 24px;">
        <h3 style="margin: 0 0 14px 0; font-size: 15px; font-weight: 800; color: #0f172a;">Add Blood Supply Unit</h3>
        <p style="margin: -6px 0 14px; color: #64748b; font-size: 12px;">New units are assigned to <?php echo htmlspecialchars($chapter['chapter_name'] ?? 'this chapter'); ?> and appear in the province-wide inventory.</p>
        <form method="POST" style="display: grid; grid-template-columns: repeat(auto-fit, minmax(150px, 1fr)); gap: 14px; align-items: end;">
            <input type="hidden" name="action" value="add_stock">
            <div>
                <label style="display:block; font-size:11px; font-weight:700; color:#64748b; text-transform:uppercase; margin-bottom:4px;">Blood Type</label>
                <select name="blood_type" required style="width:100%; padding:8px; border:1px solid #cbd5e1; border-radius:6px;">
                    <?php foreach ($blood_types as $t): ?><option value="<?php echo $t; ?>"><?php echo $t; ?></option><?php endforeach; ?>
                </select>
            </div>

            <div>
                <label style="display:block; font-size:11px; font-weight:700; color:#64748b; text-transform:uppercase; margin-bottom:4px;">Component</label>
                <select name="component" required style="width:100%; padding:8px; border:1px solid #cbd5e1; border-radius:6px;">
                    <?php foreach (bloodsync_request_components() as $comp): ?>
                        <option value="<?php echo htmlspecialchars($comp); ?>" <?php echo $comp === 'Whole Blood' ? 'selected' : ''; ?>><?php echo htmlspecialchars($comp); ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            
            <div>
                <label style="display:block; font-size:11px; font-weight:700; color:#64748b; text-transform:uppercase; margin-bottom:4px;">Collection Date</label>
                <input type="date" lang="en-US" name="collection_date" required style="width:100%; padding:8px; border:1px solid #cbd5e1; border-radius:6px; box-sizing:border-box;">
            </div>
            <div>
                <label style="display:block; font-size:11px; font-weight:700; color:#64748b; text-transform:uppercase; margin-bottom:4px;">Number of Units</label>
                <input type="number" name="quantity" min="1" step="1" value="1" required style="width:100%; padding:8px; border:1px solid #cbd5e1; border-radius:6px; box-sizing:border-box;">
            </div>
            <div>
                <label style="display:block; font-size:11px; font-weight:700; color:#64748b; text-transform:uppercase; margin-bottom:4px;">Expiration Date</label>
                <input type="date" lang="en-US" name="expiration_date" readonly aria-readonly="true" style="width:100%; padding:8px; border:1px solid #cbd5e1; border-radius:6px; box-sizing:border-box; background:#f8fafc;">
            </div>
            <div>
                <button type="submit" style="background:#8b0000; color:#fff; border:none; padding:9px 18px; border-radius:6px; font-weight:700; cursor:pointer;">+ Add Unit</button>
            </div>
        </form>
    </div>

    <script>
        (function () {
            const componentShelfLifeDays = <?php echo json_encode($component_shelf_life_days, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP); ?>;

            function updateInventoryExpiration() {
                const collection = document.querySelector('input[name="collection_date"]');
                const component = document.querySelector('select[name="component"]');
                const expiration = document.querySelector('input[name="expiration_date"]');
                if (!collection || !component || !expiration) return;

                const shelfLifeDays = componentShelfLifeDays[component.value];
                if (!collection.value || typeof shelfLifeDays !== 'number') {
                    expiration.value = '';
                    return;
                }

                const [year, month, day] = collection.value.split('-').map(Number);
                const date = new Date(Date.UTC(year, month - 1, day + shelfLifeDays));
                expiration.value = date.toISOString().slice(0, 10);
            }

            document.querySelector('input[name="collection_date"]')?.addEventListener('change', updateInventoryExpiration);
            document.querySelector('select[name="component"]')?.addEventListener('change', updateInventoryExpiration);
            updateInventoryExpiration();
        }());
    </script>

    <!-- SERIALIZED UNIT LIST WITH EXPIRATION TRACKING -->
    <div style="margin-bottom: 30px;">
        <h3 style="margin: 0 0 12px 0; font-size: 16px; font-weight: 800; color: #0f172a;">Blood Units &amp; Expiration Tracking — <?php echo htmlspecialchars($province_name); ?></h3>
        <?php
            $unit_statuses = array_values(array_unique(array_column($batches, 'status')));
            sort($unit_statuses);
        ?>
        <div style="display:grid; grid-template-columns:repeat(auto-fit,minmax(170px,1fr)); gap:12px; padding:14px; margin-bottom:12px; background:#fff; border:1px solid #e2e8f0; border-radius:8px;">
            <div>
                <label for="inventoryFilterSerialNumber" style="display:block; margin-bottom:4px; color:#475569; font-size:11px; font-weight:700;">Serial Number</label>
                <input type="search" id="inventoryFilterSerialNumber" placeholder="Search serial number" autocomplete="off" style="width:100%; padding:8px; border:1px solid #cbd5e1; border-radius:6px; box-sizing:border-box;">
            </div>
            <div>
                <label for="inventoryFilterBloodType" style="display:block; margin-bottom:4px; color:#475569; font-size:11px; font-weight:700;">Blood Type</label>
                <select id="inventoryFilterBloodType" style="width:100%; padding:8px; border:1px solid #cbd5e1; border-radius:6px;">
                    <option value="">All blood types</option>
                    <?php foreach ($blood_types as $type): ?>
                        <option value="<?php echo htmlspecialchars($type); ?>"><?php echo htmlspecialchars($type); ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div>
                <label for="inventoryFilterComponent" style="display:block; margin-bottom:4px; color:#475569; font-size:11px; font-weight:700;">Component</label>
                <select id="inventoryFilterComponent" style="width:100%; padding:8px; border:1px solid #cbd5e1; border-radius:6px;">
                    <option value="">All components</option>
                    <?php foreach (bloodsync_request_components() as $component): ?>
                        <option value="<?php echo htmlspecialchars($component); ?>"><?php echo htmlspecialchars($component); ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div>
                <label for="inventoryFilterCollectionDate" style="display:block; margin-bottom:4px; color:#475569; font-size:11px; font-weight:700;">Collection Date</label>
                <input type="date" lang="en-US" id="inventoryFilterCollectionDate" style="width:100%; padding:7px; border:1px solid #cbd5e1; border-radius:6px; box-sizing:border-box;">
            </div>
            <div>
                <label for="inventoryFilterStatus" style="display:block; margin-bottom:4px; color:#475569; font-size:11px; font-weight:700;">Status</label>
                <select id="inventoryFilterStatus" style="width:100%; padding:8px; border:1px solid #cbd5e1; border-radius:6px;">
                    <option value="">All statuses</option>
                    <?php foreach ($unit_statuses as $status): ?>
                        <option value="<?php echo htmlspecialchars($status); ?>"><?php echo htmlspecialchars($status); ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div style="display:flex; align-items:end;">
                <button type="button" id="resetInventoryFilters" style="width:100%; padding:9px 12px; border:1px solid #cbd5e1; border-radius:6px; background:#f8fafc; color:#334155; font-weight:700; cursor:pointer;">Clear Filters</button>
            </div>
            <div id="inventoryFilterCount" aria-live="polite" style="grid-column:1/-1; color:#64748b; font-size:12px;"></div>
        </div>
        <div style="background: #ffffff; border-radius: 8px; border: 1px solid #e2e8f0; height: 360px; overflow-x: auto; overflow-y: auto;">
            <table style="width: 100%; border-collapse: collapse; text-align: left; font-size: 13px;">
                <thead style="position:sticky; top:0; z-index:1;">
                    <tr style="background: #f8fafc; border-bottom: 2px solid #e2e8f0; color: #475569; text-transform: uppercase; font-size: 12px;">
                        <th style="padding: 12px 16px;">Serial #</th>
                        <th style="padding: 12px 16px;">Chapter</th>
                        <th style="padding: 12px 16px;">Type</th>
                        <th style="padding: 12px 16px;">Component</th>
                        <th style="padding: 12px 16px;">Collected</th>
                        <th style="padding: 12px 16px;">Expires</th>
                        <th style="padding: 12px 16px;">Status</th>
                        <th style="padding: 12px 16px;">Donor Details</th>
                    </tr>
                </thead>
                <tbody>
                <?php if (empty($batches)): ?>
                    <tr><td colspan="8" style="padding: 20px; text-align: center; color: #64748b;">No blood units recorded yet.</td></tr>
                <?php else: foreach ($batches as $b):
                    $days_left = $b['expiration_date'] ? (strtotime($b['expiration_date']) - strtotime(date('Y-m-d'))) / 86400 : null;
                    $expiring_soon = $days_left !== null && $days_left >= 0 && $days_left <= 7 && $b['status'] === 'Available';
                ?>
                    <tr class="inventory-unit-row" data-serial-number="<?php echo htmlspecialchars($b['serial_number'], ENT_QUOTES, 'UTF-8'); ?>" data-blood-type="<?php echo htmlspecialchars($b['blood_type'], ENT_QUOTES, 'UTF-8'); ?>" data-component="<?php echo htmlspecialchars($b['component'], ENT_QUOTES, 'UTF-8'); ?>" data-collection-date="<?php echo htmlspecialchars($b['collection_date'] ?? '', ENT_QUOTES, 'UTF-8'); ?>" data-status="<?php echo htmlspecialchars($b['status'], ENT_QUOTES, 'UTF-8'); ?>" style="border-bottom: 1px solid #f1f5f9; <?php echo $expiring_soon ? 'background:#fffbeb;' : ''; ?>">
                        <td style="padding: 10px 16px; font-weight: 700;"><?php echo htmlspecialchars($b['serial_number']); ?></td>
                        <td style="padding: 10px 16px;"><?php echo htmlspecialchars($b['owner_chapter_name']); ?></td>
                        <td style="padding: 10px 16px; font-weight: 700;"><?php echo htmlspecialchars($b['blood_type']); ?></td>
                        <td style="padding: 10px 16px;"><?php echo htmlspecialchars($b['component']); ?></td>
                        <td style="padding: 10px 16px;"><?php echo htmlspecialchars(bloodsync_format_date($b['collection_date'] ?? null)); ?></td>
                        <td style="padding: 10px 16px;">
                            <?php echo htmlspecialchars(bloodsync_format_date($b['expiration_date'] ?? null)); ?>
                            <?php if ($expiring_soon): ?><span style="color:#b45309; font-weight:700; font-size:11px;"> (Expiring Soon)</span><?php endif; ?>
                        </td>
                        <td style="padding: 10px 16px;">
                            <span style="padding:3px 8px; border-radius:10px; font-size:11px; font-weight:700; background:<?php
                                echo $b['status']==='Available'?'#dcfce7':($b['status']==='Expired'?'#fee2e2':($b['status']==='Reserved'?'#fef3c7':'#e2e8f0')); ?>; color:<?php
                                echo $b['status']==='Available'?'#166534':($b['status']==='Expired'?'#991b1b':($b['status']==='Reserved'?'#92400e':'#475569')); ?>;">
                                <?php echo htmlspecialchars($b['status']); ?>
                            </span>
                        </td>
                        <td style="padding: 10px 16px;">
                            <?php if (!empty($b['donor_id'])): ?>
                                <button type="button" onclick='showInventoryDonorDetails(<?php echo json_encode([
                                    'full_name' => $b['donor_name'] ?? '',
                                    'prc_number' => $b['donor_prc_number'] ?? '',
                                    'blood_type' => $b['blood_type'] ?? '',
                                    'contact_number' => $b['donor_contact_number'] ?? '',
                                    'email' => $b['donor_email'] ?? '',
                                    'barangay' => $b['donor_barangay'] ?? '',
                                    'municipality' => $b['donor_municipality'] ?? '',
                                    'province' => $b['donor_province'] ?? ''
                                ], JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP); ?>)' style="background:#334155; color:#fff; border:none; padding:5px 10px; border-radius:4px; font-size:11px; font-weight:700; cursor:pointer;">View Donor</button>
                            <?php else: ?>
                                <span style="color:#94a3b8; font-size:11px;">No donor linked</span>
                            <?php endif; ?>
                            <form method="POST" onsubmit="return confirm('Mark this blood unit as disposed? This will preserve its history but remove it from available stock.');" style="display:inline;">
                                <input type="hidden" name="action" value="dispose_stock">
                                <input type="hidden" name="id" value="<?php echo $b['id']; ?>">
                                <button type="submit" style="background:none; border:none; color:#dc2626; font-size:11px; font-weight:700; cursor:pointer; margin-top:4px;" <?php echo in_array($b['status'], ['Available', 'Expired'], true) ? '' : 'disabled'; ?>>Dispose</button>
                            </form>
                        </td>
                    </tr>
                <?php endforeach; endif; ?>
                    <tr id="inventoryNoFilterResults" style="display:none;">
                        <td colspan="8" style="padding:20px; text-align:center; color:#64748b;">No blood units match your search or filters.</td>
                    </tr>
                </tbody>
            </table>
        </div>
    </div>

</div>

<script>
(function () {
    const filterIds = [
        'inventoryFilterBloodType',
        'inventoryFilterComponent',
        'inventoryFilterCollectionDate',
        'inventoryFilterStatus'
    ];
    const filters = filterIds.map(function (id) {
        return document.getElementById(id);
    });
    const serialSearch = document.getElementById('inventoryFilterSerialNumber');
    const rows = Array.from(document.querySelectorAll('.inventory-unit-row'));
    const noResults = document.getElementById('inventoryNoFilterResults');
    const count = document.getElementById('inventoryFilterCount');

    function applyInventoryFilters() {
        const selected = filters.map(function (filter) {
            return filter.value;
        });
        const serialQuery = serialSearch.value.trim().toLowerCase();
        let visibleCount = 0;

        rows.forEach(function (row) {
            const matches = (!serialQuery || row.dataset.serialNumber.toLowerCase().includes(serialQuery)) &&
                (!selected[0] || row.dataset.bloodType === selected[0]) &&
                (!selected[1] || row.dataset.component === selected[1]) &&
                (!selected[2] || row.dataset.collectionDate === selected[2]) &&
                (!selected[3] || row.dataset.status === selected[3]);
            row.style.display = matches ? '' : 'none';
            if (matches) visibleCount++;
        });

        noResults.style.display = rows.length > 0 && visibleCount === 0 ? 'table-row' : 'none';
        count.textContent = 'Showing ' + visibleCount + ' of ' + rows.length + ' blood unit(s).';
    }

    filters.forEach(function (filter) {
        filter.addEventListener('change', applyInventoryFilters);
    });
    serialSearch.addEventListener('input', applyInventoryFilters);
    document.getElementById('resetInventoryFilters').addEventListener('click', function () {
        serialSearch.value = '';
        filters.forEach(function (filter) {
            filter.value = '';
        });
        applyInventoryFilters();
    });
    applyInventoryFilters();
}());
</script>

<div id="inventoryDonorDetailsModal" style="display:none; position:fixed; inset:0; background:rgba(15,23,42,0.4); z-index:1000; align-items:center; justify-content:center;">
    <div style="background:#fff; border-radius:8px; width:95%; max-width:560px; max-height:90vh; overflow-y:auto; padding:24px; box-shadow:0 20px 25px -5px rgba(0,0,0,0.1);">
        <div style="display:flex; justify-content:space-between; align-items:center; margin-bottom:18px; border-bottom:1px solid #e2e8f0; padding-bottom:12px;">
            <h3 style="margin:0; font-size:18px; font-weight:800; color:#0f172a;">Donor Details</h3>
            <button type="button" onclick="document.getElementById('inventoryDonorDetailsModal').style.display='none'" style="background:none; border:none; font-size:20px; color:#64748b; cursor:pointer;">&times;</button>
        </div>
        <div id="inventoryDonorDetailsContent" style="display:grid; grid-template-columns:repeat(auto-fit,minmax(220px,1fr)); gap:14px; font-size:13px;"></div>
    </div>
</div>

<script>
function showInventoryDonorDetails(donor) {
    var fields = [
        ['Full Name', donor.full_name],
        ['PRC Donor Number', donor.prc_number],
        ['Blood Type', donor.blood_type],
        ['Contact Number', donor.contact_number],
        ['Email', donor.email],
        ['Barangay', donor.barangay],
        ['Municipality', donor.municipality],
        ['Province', donor.province]
    ];
    var content = document.getElementById('inventoryDonorDetailsContent');
    content.innerHTML = fields.map(function (field) {
        var value = field[1] === null || field[1] === undefined || field[1] === '' ? '—' : String(field[1]);
        return '<div style="border-bottom:1px solid #f1f5f9; padding-bottom:8px;"><span style="display:block; color:#64748b; font-size:10px; font-weight:700; text-transform:uppercase; margin-bottom:3px;">' + inventoryEscapeHtml(field[0]) + '</span><strong style="color:#0f172a;">' + inventoryEscapeHtml(value) + '</strong></div>';
    }).join('');
    document.getElementById('inventoryDonorDetailsModal').style.display = 'flex';
}

function inventoryEscapeHtml(value) {
    return value.replace(/[&<>'"]/g, function (character) {
        return {'&':'&amp;','<':'&lt;','>':'&gt;',"'":'&#39;','"':'&quot;'}[character];
    });
}
</script>

</main> <!-- Close Main Container opened in header.php -->
</div> <!-- Close Body Wrapper Container opened in header.php -->

</body>
</html>