<?php
require_once __DIR__ . '/blood_request_helpers.php';
require_once __DIR__ . '/blood_unit_helpers.php';

if (!function_exists('bloodsync_ensure_donation_approval_schema')) {
    function bloodsync_ensure_donation_approval_schema(PDO $pdo) {
        static $schema_ready = false;
        if ($schema_ready) {
            return;
        }

        $columns = [];
        foreach ($pdo->query('SHOW COLUMNS FROM donation_records') as $column) {
            $columns[$column['Field']] = true;
        }
        $new_columns = [
            'approval_status' => "ENUM('Pending Approval','Approved','Rejected') NOT NULL DEFAULT 'Pending Approval'",
            'component' => "VARCHAR(60) NOT NULL DEFAULT 'Whole Blood'",
            'collection_date' => 'DATE NULL',
            'expiration_date' => 'DATE NULL',
            'approved_by' => 'VARCHAR(100) NULL',
            'approved_at' => 'DATETIME NULL',
            'rejection_reason' => 'TEXT NULL'
        ];
        foreach ($new_columns as $column => $definition) {
            if (!isset($columns[$column])) {
                $pdo->exec("ALTER TABLE donation_records ADD COLUMN {$column} {$definition}");
            }
        }

        $pdo->exec("CREATE TABLE IF NOT EXISTS donation_record_units (
            id INT NOT NULL AUTO_INCREMENT,
            donation_record_id INT NOT NULL,
            serial_number VARCHAR(100) NOT NULL,
            blood_unit_id INT NULL,
            created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY (id),
            UNIQUE KEY uq_donation_record_units_serial (serial_number),
            UNIQUE KEY uq_donation_record_units_blood_unit (blood_unit_id),
            KEY idx_donation_record_units_record (donation_record_id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
        $pdo->exec("CREATE TABLE IF NOT EXISTS donation_approval_history (
            id INT NOT NULL AUTO_INCREMENT,
            donation_record_id INT NOT NULL,
            donor_id INT NOT NULL,
            serial_numbers TEXT NULL,
            previous_status VARCHAR(30) NOT NULL,
            new_status VARCHAR(30) NOT NULL,
            action VARCHAR(20) NOT NULL,
            performed_by VARCHAR(100) NOT NULL,
            performed_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            reason TEXT NULL,
            PRIMARY KEY (id),
            UNIQUE KEY uq_donation_approval_action (donation_record_id, action),
            KEY idx_donation_approval_history_record (donation_record_id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

        $pdo->exec("
            INSERT INTO donation_record_units (donation_record_id, serial_number, blood_unit_id)
            SELECT bu.donation_record_id, bu.serial_number, bu.id
            FROM blood_units bu
            WHERE bu.donation_record_id IS NOT NULL
              AND NOT EXISTS (
                  SELECT 1
                  FROM donation_record_units dru
                  WHERE dru.blood_unit_id = bu.id
              )
        ");
        $pdo->exec("
            UPDATE donation_records dr
            SET dr.approval_status = 'Approved',
                dr.approved_by = COALESCE(dr.approved_by, 'System migration'),
                dr.approved_at = COALESCE(dr.approved_at, dr.created_at)
            WHERE dr.approval_status = 'Pending Approval'
              AND EXISTS (
                  SELECT 1 FROM blood_units bu WHERE bu.donation_record_id = dr.id
              )
        ");
        $pdo->exec("
            UPDATE donation_records dr
            SET dr.collection_date = COALESCE(
                    dr.collection_date,
                    (SELECT MIN(bu.collection_date) FROM blood_units bu WHERE bu.donation_record_id = dr.id),
                    dr.donation_date
                ),
                dr.expiration_date = COALESCE(
                    dr.expiration_date,
                    (SELECT MAX(bu.expiration_date) FROM blood_units bu WHERE bu.donation_record_id = dr.id)
                )
            WHERE dr.collection_date IS NULL OR dr.expiration_date IS NULL
        ");

        $schema_ready = true;
    }
}

if (!function_exists('bloodsync_donation_transaction')) {
    function bloodsync_donation_transaction(PDO $pdo, callable $callback) {
        $owns_transaction = !$pdo->inTransaction();
        $savepoint = 'bloodsync_donation_action';
        if ($owns_transaction) {
            $pdo->beginTransaction();
        } else {
            $pdo->exec("SAVEPOINT {$savepoint}");
        }

        try {
            $result = $callback();
            if ($owns_transaction) {
                $pdo->commit();
            } else {
                $pdo->exec("RELEASE SAVEPOINT {$savepoint}");
            }
            return $result;
        } catch (Throwable $e) {
            if ($owns_transaction && $pdo->inTransaction()) {
                $pdo->rollBack();
            } elseif ($pdo->inTransaction()) {
                $pdo->exec("ROLLBACK TO SAVEPOINT {$savepoint}");
                $pdo->exec("RELEASE SAVEPOINT {$savepoint}");
            }
            throw $e;
        }
    }
}

if (!function_exists('bloodsync_manila_today')) {
    function bloodsync_manila_today() {
        return (new DateTimeImmutable('now', new DateTimeZone('Asia/Manila')))->format('Y-m-d');
    }
}

if (!function_exists('bloodsync_valid_donation_date')) {
    function bloodsync_valid_donation_date($date) {
        if (!is_string($date) || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)) {
            return false;
        }
        $parsed = DateTimeImmutable::createFromFormat('!Y-m-d', $date, new DateTimeZone('Asia/Manila'));
        $errors = DateTimeImmutable::getLastErrors();
        return $parsed !== false
            && ($errors === false || ($errors['warning_count'] === 0 && $errors['error_count'] === 0))
            && $parsed->format('Y-m-d') === $date
            && $date <= bloodsync_manila_today();
    }
}

if (!function_exists('bloodsync_approve_donation')) {
    function bloodsync_approve_donation(PDO $pdo, $donation_id, $chapter_id, $approved_by) {
        bloodsync_ensure_donation_approval_schema($pdo);
        $donation_id = filter_var($donation_id, FILTER_VALIDATE_INT);
        $chapter_id = filter_var($chapter_id, FILTER_VALIDATE_INT);
        if (!is_string($approved_by)) {
            throw new InvalidArgumentException('A valid approving user is required.');
        }
        $approved_by = trim($approved_by);
        if ($donation_id === false || $donation_id === null || $donation_id <= 0 ||
            $chapter_id === false || $chapter_id === null || $chapter_id <= 0 || $approved_by === '') {
            throw new InvalidArgumentException('A valid donation, chapter, and approving user are required.');
        }

        return bloodsync_donation_transaction($pdo, function () use ($pdo, $donation_id, $chapter_id, $approved_by) {
            $record_stmt = $pdo->prepare("
                SELECT id, donor_id, chapter_id, donation_date, blood_type, units, blood_unit_serial_number,
                       approval_status, component, collection_date, expiration_date
                FROM donation_records
                WHERE id = ? AND chapter_id = ?
                FOR UPDATE
            ");
            $record_stmt->execute([$donation_id, $chapter_id]);
            $record = $record_stmt->fetch(PDO::FETCH_ASSOC);
            if (!$record) {
                throw new RuntimeException('Donation record not found in this chapter.');
            }
            if ($record['approval_status'] !== 'Pending Approval') {
                throw new RuntimeException('Only pending donations can be approved.');
            }

            $component = trim((string)$record['component']);
            if (!in_array($component, bloodsync_request_components(), true)) {
                throw new RuntimeException('The donation has an unsupported blood component.');
            }
            $collection_date = $record['collection_date'] ?: $record['donation_date'];
            if (!bloodsync_valid_donation_date($collection_date)) {
                throw new RuntimeException('The donation has an invalid collection date.');
            }
            $expiration_date = $record['expiration_date'] ?: bloodsync_chapter_expiration_date($pdo, $approved_by, $collection_date, $component);
            if (!$expiration_date || $expiration_date < bloodsync_manila_today()) {
                throw new RuntimeException('This donation is expired or has no valid expiration date and cannot enter available inventory.');
            }

            $unit_stmt = $pdo->prepare("SELECT id, serial_number, blood_unit_id FROM donation_record_units WHERE donation_record_id = ? ORDER BY id ASC FOR UPDATE");
            $unit_stmt->execute([$donation_id]);
            $donation_units = $unit_stmt->fetchAll(PDO::FETCH_ASSOC);
            $expected_units = (int)$record['units'];
            if (!$donation_units) {
                $inventory_stmt = $pdo->prepare("SELECT COUNT(*) FROM blood_units WHERE donation_record_id = ?");
                $inventory_stmt->execute([$donation_id]);
                if ((int)$inventory_stmt->fetchColumn() > 0) {
                    throw new RuntimeException('Inventory is already linked to this donation; contact the administrator.');
                }

                $serials = [];
                $legacy_serial = trim((string)($record['blood_unit_serial_number'] ?? ''));
                if ($legacy_serial !== '') {
                    $serials[] = $legacy_serial;
                }
                while (count($serials) < $expected_units) {
                    $serials[] = bloodsync_generate_serial_number($pdo, $approved_by);
                }
                if (count($serials) !== $expected_units || count(array_unique($serials)) !== $expected_units) {
                    throw new RuntimeException('The donation does not have a complete set of unique blood bag serial numbers.');
                }

                $serial_stmt = $pdo->prepare("SELECT COUNT(*) FROM blood_units WHERE serial_number = ?");
                $insert_unit_stmt = $pdo->prepare("INSERT INTO donation_record_units (donation_record_id, serial_number) VALUES (?, ?)");
                foreach ($serials as $serial) {
                    $serial_stmt->execute([$serial]);
                    if ((int)$serial_stmt->fetchColumn() > 0 || !bloodsync_serial_is_unique($pdo, $serial)) {
                        throw new RuntimeException('A blood bag serial number is already in use. Please correct the record before approval.');
                    }
                    $insert_unit_stmt->execute([$donation_id, $serial]);
                }
                $unit_stmt->execute([$donation_id]);
                $donation_units = $unit_stmt->fetchAll(PDO::FETCH_ASSOC);
            }

            if (count($donation_units) !== $expected_units) {
                throw new RuntimeException('The number of recorded bag serials does not match the donation quantity.');
            }

            $inventory_serial_stmt = $pdo->prepare("SELECT COUNT(*) FROM blood_units WHERE serial_number = ?");
            $insert_inventory_stmt = $pdo->prepare("
                INSERT INTO blood_units
                    (serial_number, donor_id, donation_record_id, blood_type, component, chapter_id, status, collection_date, expiration_date)
                VALUES (?, ?, ?, ?, ?, ?, 'Available', ?, ?)
            ");
            $link_inventory_stmt = $pdo->prepare("UPDATE donation_record_units SET blood_unit_id = ? WHERE id = ? AND blood_unit_id IS NULL");
            foreach ($donation_units as $donation_unit) {
                if ($donation_unit['blood_unit_id'] !== null) {
                    throw new RuntimeException('This donation already has inventory units and cannot be approved again.');
                }
                $inventory_serial_stmt->execute([$donation_unit['serial_number']]);
                if ((int)$inventory_serial_stmt->fetchColumn() > 0) {
                    throw new RuntimeException('A blood bag serial number is already in inventory. No units were added.');
                }
                $insert_inventory_stmt->execute([
                    $donation_unit['serial_number'],
                    (int)$record['donor_id'],
                    $donation_id,
                    $record['blood_type'],
                    $component,
                    $chapter_id,
                    $collection_date,
                    $expiration_date
                ]);
                $blood_unit_id = (int)$pdo->lastInsertId();
                $link_inventory_stmt->execute([$blood_unit_id, (int)$donation_unit['id']]);
                if ($link_inventory_stmt->rowCount() !== 1) {
                    throw new RuntimeException('Unable to link the approved donation unit to inventory.');
                }
                bloodsync_log_unit_status($pdo, $blood_unit_id, 'Available', 'Added to inventory after donation approval', $approved_by);
            }

            $update_stmt = $pdo->prepare("
                UPDATE donation_records
                SET approval_status = 'Approved', approved_by = ?, approved_at = NOW(),
                    component = ?, collection_date = ?, expiration_date = ?
                WHERE id = ? AND chapter_id = ? AND approval_status = 'Pending Approval'
            ");
            $update_stmt->execute([$approved_by, $component, $collection_date, $expiration_date, $donation_id, $chapter_id]);
            if ($update_stmt->rowCount() !== 1) {
                throw new RuntimeException('The donation status changed before approval could be completed.');
            }

            $serial_numbers = array_column($donation_units, 'serial_number');
            $history_stmt = $pdo->prepare("
                INSERT INTO donation_approval_history
                    (donation_record_id, donor_id, serial_numbers, previous_status, new_status, action, performed_by, reason)
                VALUES (?, ?, ?, 'Pending Approval', 'Approved', 'Approved', ?, NULL)
            ");
            $history_stmt->execute([$donation_id, (int)$record['donor_id'], implode(', ', $serial_numbers), $approved_by]);

            return ['units' => $expected_units, 'serial_numbers' => $serial_numbers];
        });
    }
}

if (!function_exists('bloodsync_reject_donation')) {
    function bloodsync_reject_donation(PDO $pdo, $donation_id, $chapter_id, $rejected_by, $reason) {
        bloodsync_ensure_donation_approval_schema($pdo);
        $donation_id = filter_var($donation_id, FILTER_VALIDATE_INT);
        $chapter_id = filter_var($chapter_id, FILTER_VALIDATE_INT);
        if (!is_string($rejected_by)) {
            throw new InvalidArgumentException('A valid rejecting user is required.');
        }
        $rejected_by = trim($rejected_by);
        if (!is_string($reason)) {
            throw new InvalidArgumentException('Enter a rejection reason of no more than 4,000 characters.');
        }
        $reason = trim($reason);
        if ($donation_id === false || $donation_id === null || $donation_id <= 0 ||
            $chapter_id === false || $chapter_id === null || $chapter_id <= 0 || $rejected_by === '') {
            throw new InvalidArgumentException('A valid donation, chapter, and rejecting user are required.');
        }
        if ($reason === '' || strlen($reason) > 4000) {
            throw new InvalidArgumentException('Enter a rejection reason of no more than 4,000 characters.');
        }

        return bloodsync_donation_transaction($pdo, function () use ($pdo, $donation_id, $chapter_id, $rejected_by, $reason) {
            $record_stmt = $pdo->prepare("
                SELECT id, donor_id, approval_status, blood_unit_serial_number
                FROM donation_records
                WHERE id = ? AND chapter_id = ?
                FOR UPDATE
            ");
            $record_stmt->execute([$donation_id, $chapter_id]);
            $record = $record_stmt->fetch(PDO::FETCH_ASSOC);
            if (!$record) {
                throw new RuntimeException('Donation record not found in this chapter.');
            }
            if ($record['approval_status'] !== 'Pending Approval') {
                throw new RuntimeException('Only pending donations can be rejected.');
            }

            $inventory_stmt = $pdo->prepare("SELECT COUNT(*) FROM blood_units WHERE donation_record_id = ?");
            $inventory_stmt->execute([$donation_id]);
            if ((int)$inventory_stmt->fetchColumn() > 0) {
                throw new RuntimeException('This donation is already linked to inventory and cannot be rejected.');
            }

            $serial_stmt = $pdo->prepare("SELECT serial_number FROM donation_record_units WHERE donation_record_id = ? ORDER BY id ASC FOR UPDATE");
            $serial_stmt->execute([$donation_id]);
            $serial_numbers = $serial_stmt->fetchAll(PDO::FETCH_COLUMN);
            if (!$serial_numbers && !empty($record['blood_unit_serial_number'])) {
                $serial_numbers[] = $record['blood_unit_serial_number'];
            }

            $update_stmt = $pdo->prepare("
                UPDATE donation_records
                SET approval_status = 'Rejected', approved_by = ?, approved_at = NOW(), rejection_reason = ?
                WHERE id = ? AND chapter_id = ? AND approval_status = 'Pending Approval'
            ");
            $update_stmt->execute([$rejected_by, $reason, $donation_id, $chapter_id]);
            if ($update_stmt->rowCount() !== 1) {
                throw new RuntimeException('The donation status changed before rejection could be completed.');
            }

            $history_stmt = $pdo->prepare("
                INSERT INTO donation_approval_history
                    (donation_record_id, donor_id, serial_numbers, previous_status, new_status, action, performed_by, reason)
                VALUES (?, ?, ?, 'Pending Approval', 'Rejected', 'Rejected', ?, ?)
            ");
            $history_stmt->execute([
                $donation_id,
                (int)$record['donor_id'],
                implode(', ', $serial_numbers),
                $rejected_by,
                $reason
            ]);

            return ['serial_numbers' => $serial_numbers, 'reason' => $reason];
        });
    }
}
