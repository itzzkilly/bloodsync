<?php

if (!function_exists('bloodsync_ensure_critical_stock_schema')) {
    function bloodsync_ensure_critical_stock_schema(PDO $pdo) {
        static $schema_ready = false;
        if ($schema_ready) {
            return;
        }

        $pdo->exec("CREATE TABLE IF NOT EXISTS hospital_buffer_stocks (
            id INT UNSIGNED NOT NULL AUTO_INCREMENT,
            hospital_id INT NOT NULL,
            blood_type ENUM('A+','A-','B+','B-','AB+','AB-','O+','O-') NOT NULL,
            component VARCHAR(60) NOT NULL DEFAULT 'Whole Blood',
            buffer_quantity INT UNSIGNED NOT NULL DEFAULT 0,
            created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
            updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            PRIMARY KEY (id),
            UNIQUE KEY uniq_hospital_buffer_stock (hospital_id, blood_type, component),
            KEY idx_hospital_buffer_stock_hospital (hospital_id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

        $pdo->exec("CREATE TABLE IF NOT EXISTS critical_stock_alerts (
            alert_id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            hospital_id INT NOT NULL,
            red_cross_chapter_id INT NOT NULL,
            blood_type ENUM('A+','A-','B+','B-','AB+','AB-','O+','O-') NOT NULL,
            component VARCHAR(60) NOT NULL,
            current_stock INT UNSIGNED NOT NULL,
            buffer_quantity INT UNSIGNED NOT NULL,
            stock_deficit INT UNSIGNED NOT NULL,
            alert_status ENUM('Active','Acknowledged','Resolved') NOT NULL DEFAULT 'Active',
            triggered_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            acknowledged_at DATETIME NULL,
            resolved_at DATETIME NULL,
            updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            PRIMARY KEY (alert_id),
            KEY idx_critical_stock_alert_chapter (red_cross_chapter_id, alert_status, triggered_at),
            KEY idx_critical_stock_alert_hospital (hospital_id, blood_type, component, alert_status)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
        $schema_ready = true;
    }
}

if (!function_exists('bloodsync_hospital_available_stock')) {
    function bloodsync_hospital_available_stock(PDO $pdo, $hospital_id) {
        $hospital_id = (int)$hospital_id;
        if ($hospital_id <= 0) {
            throw new InvalidArgumentException('A valid hospital is required to calculate available stock.');
        }

        $stock = [];
        $stmt = $pdo->prepare("
            SELECT blood_type, component, COUNT(*) AS units
            FROM blood_units
            WHERE hospital_id = ?
              AND status IN ('Delivered', 'Available')
              AND expiration_date IS NOT NULL
              AND expiration_date >= CURDATE()
            GROUP BY blood_type, component
        ");
        $stmt->execute([$hospital_id]);
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $stock[$row['blood_type']][$row['component']] = (int)$row['units'];
        }

        return $stock;
    }
}

if (!function_exists('bloodsync_reconcile_hospital_critical_stock')) {
    function bloodsync_reconcile_hospital_critical_stock(PDO $pdo, $hospital_id) {
        $hospital_id = (int)$hospital_id;
        if ($hospital_id <= 0) {
            throw new InvalidArgumentException('A valid hospital is required to monitor critical stock.');
        }

        $owns_transaction = !$pdo->inTransaction();
        if ($owns_transaction) {
            $pdo->beginTransaction();
        }

        try {
            $hospital_stmt = $pdo->prepare("SELECT id, hospital_name, chapter_id FROM hospitals WHERE id = ? FOR UPDATE");
            $hospital_stmt->execute([$hospital_id]);
            $hospital = $hospital_stmt->fetch(PDO::FETCH_ASSOC);
            if (!$hospital) {
                throw new RuntimeException('The hospital record could not be found for critical stock monitoring.');
            }
            if ((int)$hospital['chapter_id'] <= 0) {
                throw new RuntimeException('The hospital is not linked to a Red Cross chapter, so critical stock alerts cannot be routed.');
            }

            $chapter_stmt = $pdo->prepare("SELECT username FROM chapters WHERE id = ? LIMIT 1");
            $chapter_stmt->execute([(int)$hospital['chapter_id']]);
            $chapter_username = $chapter_stmt->fetchColumn();
            if (!$chapter_username) {
                throw new RuntimeException('The hospital’s registered Red Cross chapter could not be found.');
            }

            $reassign_stmt = $pdo->prepare("
                UPDATE critical_stock_alerts
                SET alert_status = 'Resolved', resolved_at = NOW()
                WHERE hospital_id = ?
                  AND red_cross_chapter_id <> ?
                  AND alert_status IN ('Active', 'Acknowledged')
            ");
            $reassign_stmt->execute([$hospital_id, (int)$hospital['chapter_id']]);

            $buffer_stmt = $pdo->prepare("
                SELECT id, blood_type, component, buffer_quantity
                FROM hospital_buffer_stocks
                WHERE hospital_id = ?
                ORDER BY blood_type, component
                FOR UPDATE
            ");
            $buffer_stmt->execute([$hospital_id]);
            $buffer_stocks = $buffer_stmt->fetchAll(PDO::FETCH_ASSOC);
            $available_stock = bloodsync_hospital_available_stock($pdo, $hospital_id);

            $open_alert_stmt = $pdo->prepare("
                SELECT alert_id
                FROM critical_stock_alerts
                WHERE hospital_id = ?
                  AND red_cross_chapter_id = ?
                  AND blood_type = ?
                  AND component = ?
                  AND alert_status IN ('Active', 'Acknowledged')
                ORDER BY alert_id DESC
                LIMIT 1
                FOR UPDATE
            ");
            $summary = [];

            foreach ($buffer_stocks as $buffer) {
                $blood_type = $buffer['blood_type'];
                $component = $buffer['component'];
                $buffer_quantity = (int)$buffer['buffer_quantity'];
                $current_stock = (int)($available_stock[$blood_type][$component] ?? 0);
                $deficit = max(0, $buffer_quantity - $current_stock);

                $open_alert_stmt->execute([$hospital_id, (int)$hospital['chapter_id'], $blood_type, $component]);
                $open_alert_id = $open_alert_stmt->fetchColumn();

                if ($deficit > 0) {
                    if ($open_alert_id !== false) {
                        $update_alert = $pdo->prepare("
                            UPDATE critical_stock_alerts
                            SET current_stock = ?, buffer_quantity = ?, stock_deficit = ?
                            WHERE alert_id = ? AND alert_status IN ('Active', 'Acknowledged')
                        ");
                        $update_alert->execute([$current_stock, $buffer_quantity, $deficit, $open_alert_id]);
                        $alert_id = (int)$open_alert_id;
                    } else {
                        $insert_alert = $pdo->prepare("
                            INSERT INTO critical_stock_alerts
                                (hospital_id, red_cross_chapter_id, blood_type, component, current_stock, buffer_quantity, stock_deficit, alert_status)
                            VALUES (?, ?, ?, ?, ?, ?, ?, 'Active')
                        ");
                        $insert_alert->execute([
                            $hospital_id,
                            (int)$hospital['chapter_id'],
                            $blood_type,
                            $component,
                            $current_stock,
                            $buffer_quantity,
                            $deficit
                        ]);
                        $alert_id = (int)$pdo->lastInsertId();

                        $triggered_at_stmt = $pdo->prepare("SELECT DATE_FORMAT(triggered_at, '%m/%d/%Y %h:%i %p') FROM critical_stock_alerts WHERE alert_id = ?");
                        $triggered_at_stmt->execute([$alert_id]);
                        $triggered_at = $triggered_at_stmt->fetchColumn();
                        $message = "CRITICAL STOCK ALERT\n"
                            . "Hospital: {$hospital['hospital_name']}\n"
                            . "Blood Type: {$blood_type}\n"
                            . "Blood Component: {$component}\n"
                            . "Current Available Stock: {$current_stock} unit(s)\n"
                            . "Required Buffer Stock: {$buffer_quantity} unit(s)\n"
                            . "Stock Deficit: {$deficit} unit(s)\n"
                            . "Date and Time Generated: {$triggered_at}\n"
                            . "Severity: Critical\n"
                            . "Status: Active — Below Buffer Stock\n\n"
                            . "Please coordinate with the hospital regarding possible blood replenishment.";
                        $notification_stmt = $pdo->prepare("
                            INSERT INTO notifications (recipient_type, recipient_username, title, message, type)
                            VALUES ('chapter', ?, 'Critical Stock Alert', ?, 'alert')
                        ");
                        $notification_stmt->execute([$chapter_username, $message]);
                    }

                    $status_stmt = $pdo->prepare("SELECT alert_status FROM critical_stock_alerts WHERE alert_id = ?");
                    $status_stmt->execute([$alert_id]);
                    $alert_status = $status_stmt->fetchColumn() ?: 'Active';
                } else {
                    $resolve_stmt = $pdo->prepare("
                        UPDATE critical_stock_alerts
                        SET alert_status = 'Resolved', current_stock = ?, buffer_quantity = ?, stock_deficit = 0, resolved_at = NOW()
                        WHERE hospital_id = ?
                          AND red_cross_chapter_id = ?
                          AND blood_type = ?
                          AND component = ?
                          AND alert_status IN ('Active', 'Acknowledged')
                    ");
                    $resolve_stmt->execute([$current_stock, $buffer_quantity, $hospital_id, (int)$hospital['chapter_id'], $blood_type, $component]);
                    $alert_status = 'Resolved';
                }

                $summary[] = [
                    'blood_type' => $blood_type,
                    'component' => $component,
                    'current_stock' => $current_stock,
                    'buffer_quantity' => $buffer_quantity,
                    'stock_deficit' => $deficit,
                    'alert_status' => $alert_status
                ];
            }

            if ($owns_transaction) {
                $pdo->commit();
            }

            return $summary;
        } catch (Throwable $e) {
            if ($owns_transaction && $pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }
    }
}
