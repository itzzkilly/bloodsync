<?php
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit();
}

require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../includes/critical_stock_helpers.php';

try {
    bloodsync_ensure_critical_stock_schema($pdo);
    $hospital_stmt = $pdo->query("SELECT id FROM hospitals WHERE chapter_id IS NOT NULL AND chapter_id > 0 ORDER BY id");
    $hospital_ids = array_map('intval', $hospital_stmt->fetchAll(PDO::FETCH_COLUMN));
    $checked = 0;
    $failures = [];

    foreach ($hospital_ids as $hospital_id) {
        try {
            bloodsync_reconcile_hospital_critical_stock($pdo, $hospital_id);
            $checked++;
        } catch (Throwable $e) {
            $failures[] = "Hospital {$hospital_id}: " . $e->getMessage();
        }
    }

    if ($failures) {
        foreach ($failures as $failure) {
            fwrite(STDERR, $failure . PHP_EOL);
            error_log('Critical stock monitor: ' . $failure);
        }
        exit(1);
    }

    fwrite(STDOUT, "Critical stock monitoring completed for {$checked} hospital(s)." . PHP_EOL);
} catch (Throwable $e) {
    fwrite(STDERR, 'Critical stock monitoring failed: ' . $e->getMessage() . PHP_EOL);
    error_log('Critical stock monitor failed: ' . $e->getMessage());
    exit(1);
}
