<?php
require_once __DIR__ . '/critical_stock_helpers.php';
require_once __DIR__ . '/blood_request_helpers.php';

/**
 * Shared helpers for the blood_units ledger (unique per-unit serial
 * tracking). Mirrors the pattern of includes/donor_helpers.php and
 * includes/blood_request_helpers.php.
 */

if (!function_exists('bloodsync_serial_is_unique')) {
    function bloodsync_serial_is_unique(PDO $pdo, $serial, $exclude_unit_id = null) {
        if ($exclude_unit_id) {
            $stmt = $pdo->prepare("SELECT COUNT(*) FROM blood_units WHERE serial_number = ? AND id != ?");
            $stmt->execute([$serial, $exclude_unit_id]);
        } else {
            $stmt = $pdo->prepare("SELECT COUNT(*) FROM blood_units WHERE serial_number = ?");
            $stmt->execute([$serial]);
        }
        if ((int)$stmt->fetchColumn() > 0) {
            return false;
        }

        static $donation_unit_table_exists = null;
        if ($donation_unit_table_exists === null) {
            $table_stmt = $pdo->prepare("SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = 'donation_record_units'");
            $table_stmt->execute();
            $donation_unit_table_exists = (int)$table_stmt->fetchColumn() > 0;
        }
        if ($donation_unit_table_exists) {
            $pending_stmt = $pdo->prepare("SELECT COUNT(*) FROM donation_record_units WHERE serial_number = ?");
            $pending_stmt->execute([$serial]);
            if ((int)$pending_stmt->fetchColumn() > 0) {
                return false;
            }
        }

        return true;
    }
}

if (!function_exists('bloodsync_ensure_serial_number_schema')) {
    function bloodsync_ensure_serial_number_schema(PDO $pdo) {
        static $schema_ready = false;
        if ($schema_ready) {
            return;
        }

        $pdo->exec("CREATE TABLE IF NOT EXISTS blood_unit_serial_settings (
            chapter_username VARCHAR(100) NOT NULL,
            serial_template VARCHAR(100) NOT NULL,
            updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            PRIMARY KEY (chapter_username)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
        $pdo->exec("CREATE TABLE IF NOT EXISTS blood_unit_serial_sequences (
            serial_template VARCHAR(100) NOT NULL,
            serial_day DATE NOT NULL,
            last_sequence INT UNSIGNED NOT NULL DEFAULT 0,
            PRIMARY KEY (serial_template, serial_day)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
        $schema_ready = true;
    }
}

if (!function_exists('bloodsync_validate_serial_template')) {
    function bloodsync_validate_serial_template($template) {
        if (!is_string($template)) {
            throw new InvalidArgumentException('Enter the serial format as text.');
        }
        $template = trim($template);
        if (strlen($template) > 100 ||
            substr_count($template, '{DATE}') !== 1 ||
            substr_count($template, '{SEQ}') !== 1) {
            throw new InvalidArgumentException('Use {DATE} and {SEQ} exactly once in the serial format.');
        }

        $literal_text = str_replace(['{DATE}', '{SEQ}'], '', $template);
        if ($template === '' || preg_match('/[{}\\x00-\\x1F\\x7F]/', $literal_text)) {
            throw new InvalidArgumentException('The serial format contains unsupported characters.');
        }
        if (strlen(str_replace(['{DATE}', '{SEQ}'], ['00000000', '4294967295'], $template)) > 100) {
            throw new InvalidArgumentException('The generated serial number must fit within 100 characters.');
        }

        return $template;
    }
}

if (!function_exists('bloodsync_get_serial_template')) {
    function bloodsync_get_serial_template(PDO $pdo, $chapter_username) {
        bloodsync_ensure_serial_number_schema($pdo);
        $chapter_username = strtolower(trim((string)$chapter_username));
        if ($chapter_username === '') {
            return 'BSU-{DATE}-{SEQ}';
        }

        $stmt = $pdo->prepare("SELECT serial_template FROM blood_unit_serial_settings WHERE chapter_username = ?");
        $stmt->execute([$chapter_username]);
        $template = $stmt->fetchColumn();
        return $template === false ? 'PRC-ILO-{DATE}-{SEQ}' : $template;
    }
}

if (!function_exists('bloodsync_save_serial_template')) {
    function bloodsync_save_serial_template(PDO $pdo, $chapter_username, $template) {
        $chapter_username = strtolower(trim((string)$chapter_username));
        if ($chapter_username === '') {
            throw new InvalidArgumentException('Unable to identify the chapter for this serial format.');
        }

        $template = bloodsync_validate_serial_template($template);
        bloodsync_ensure_serial_number_schema($pdo);
        $stmt = $pdo->prepare("INSERT INTO blood_unit_serial_settings (chapter_username, serial_template) VALUES (?, ?) ON DUPLICATE KEY UPDATE serial_template = VALUES(serial_template)");
        $stmt->execute([$chapter_username, $template]);
        return $template;
    }
}

if (!function_exists('bloodsync_generate_serial_number')) {
    function bloodsync_generate_serial_number(PDO $pdo, $chapter_username = null) {
        bloodsync_ensure_serial_number_schema($pdo);
        $template = bloodsync_validate_serial_template(
            $chapter_username === null ? 'BSU-{DATE}-{SEQ}' : bloodsync_get_serial_template($pdo, $chapter_username)
        );
        $serial_day = date('Y-m-d');
        $pdo->prepare("INSERT INTO blood_unit_serial_sequences (serial_template, serial_day, last_sequence) VALUES (?, ?, 0) ON DUPLICATE KEY UPDATE last_sequence = last_sequence")
            ->execute([$template, $serial_day]);

        for ($attempt = 0; $attempt < 100; $attempt++) {
            $sequence_stmt = $pdo->prepare("UPDATE blood_unit_serial_sequences SET last_sequence = LAST_INSERT_ID(last_sequence + 1) WHERE serial_template = ? AND serial_day = ?");
            $sequence_stmt->execute([$template, $serial_day]);
            $sequence = (int)$pdo->lastInsertId();
            $serial = str_replace(
                ['{DATE}', '{SEQ}'],
                [date('mdY'), str_pad((string)$sequence, 3, '0', STR_PAD_LEFT)],
                $template
            );
            if (bloodsync_serial_is_unique($pdo, $serial)) {
                return $serial;
            }
        }

        throw new RuntimeException('Unable to generate a unique blood unit serial number.');
    }
}

if (!function_exists('bloodsync_log_unit_status')) {
    function bloodsync_log_unit_status(PDO $pdo, $unit_id, $status, $notes = null, $changed_by = null) {
        $pdo->prepare("INSERT INTO blood_unit_status_log (blood_unit_id, status, notes, changed_by) VALUES (?, ?, ?, ?)")
            ->execute([$unit_id, $status, $notes, $changed_by]);
    }
}

if (!function_exists('bloodsync_record_hospital_transfusions')) {
    function bloodsync_record_hospital_transfusions(PDO $pdo, $hospital_id, $request_id, array $serial_numbers, $changed_by = null) {
        $hospital_id = filter_var($hospital_id, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        $request_id = filter_var($request_id, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        $serial_numbers = array_map(function ($serial_number) {
            return is_string($serial_number) ? trim($serial_number) : '';
        }, $serial_numbers);
        if ($hospital_id === false || $request_id === false || !$serial_numbers || in_array('', $serial_numbers, true)) {
            throw new InvalidArgumentException('Select a patient request and one or more blood unit serial numbers.');
        }
        if (count($serial_numbers) !== count(array_unique($serial_numbers))) {
            throw new InvalidArgumentException('A blood unit serial number can only be selected once.');
        }

        bloodsync_ensure_hospital_patient_request_schema($pdo);
        bloodsync_ensure_critical_stock_schema($pdo);
        $pdo->beginTransaction();
        try {
            $request_stmt = $pdo->prepare("SELECT id, patient_name, blood_type, quantity, component, municipality FROM hospital_patient_requests WHERE id = ? AND hospital_id = ? FOR UPDATE");
            $request_stmt->execute([$request_id, $hospital_id]);
            $request = $request_stmt->fetch();
            if (!$request) {
                throw new RuntimeException('Patient request not found for this hospital.');
            }

            $count_stmt = $pdo->prepare("SELECT COUNT(*) FROM blood_units WHERE hospital_patient_request_id = ? AND status = 'Transfused'");
            $count_stmt->execute([$request_id]);
            $already_transfused = (int)$count_stmt->fetchColumn();
            if ($already_transfused + count($serial_numbers) > (int)$request['quantity']) {
                throw new RuntimeException('The number of bags exceeds the remaining patient request quantity.');
            }

            $unit_stmt = $pdo->prepare("SELECT id, donor_id, blood_type, component, status, expiration_date FROM blood_units WHERE serial_number = ? AND hospital_id = ? FOR UPDATE");
            $stock_stmt = $pdo->prepare("UPDATE hospital_inventory SET units = GREATEST(units - 1, 0) WHERE hospital_id = ? AND blood_type = ?");
            $notification_stmt = $pdo->prepare("INSERT INTO notifications (recipient_type, recipient_username, title, message, type) VALUES ('donor', ?, 'Your Blood Unit Was Transfused', ?, 'success')");

            foreach ($serial_numbers as $serial_number) {
                $unit_stmt->execute([$serial_number, $hospital_id]);
                $unit = $unit_stmt->fetch();
                if (!$unit) {
                    throw new RuntimeException('A selected serial number is not in this hospital\'s stock.');
                }
                if ($unit['blood_type'] !== $request['blood_type']) {
                    throw new RuntimeException('A selected unit blood type does not match this patient request.');
                }
                if ($unit['component'] !== $request['component']) {
                    throw new RuntimeException('A selected unit component does not match this patient request.');
                }
                if ($unit['status'] !== 'Delivered') {
                    throw new RuntimeException('A selected unit is not eligible for transfusion.');
                }
                if (empty($unit['expiration_date']) || $unit['expiration_date'] < date('Y-m-d')) {
                    throw new RuntimeException('Expired units cannot be transfused.');
                }

                $update_stmt = $pdo->prepare("UPDATE blood_units SET status = 'Transfused', patient_name = ?, patient_municipality = ?, hospital_patient_request_id = ?, transfused_at = NOW() WHERE id = ? AND hospital_id = ? AND status = 'Delivered' AND expiration_date >= CURDATE()");
                $update_stmt->execute([$request['patient_name'], $request['municipality'], $request_id, $unit['id'], $hospital_id]);
                if ($update_stmt->rowCount() !== 1) {
                    throw new RuntimeException('A selected unit changed before it could be recorded. Please try again.');
                }

                $stock_stmt->execute([$hospital_id, $request['blood_type']]);
                bloodsync_log_unit_status($pdo, $unit['id'], 'Transfused', 'Recorded for patient request #' . $request_id, $changed_by);

                if (!empty($unit['donor_id'])) {
                    $donor_stmt = $pdo->prepare("SELECT username FROM donors WHERE id = ? LIMIT 1");
                    $donor_stmt->execute([(int)$unit['donor_id']]);
                    $donor_username = $donor_stmt->fetchColumn();
                    if ($donor_username) {
                        $notification_stmt->execute([$donor_username, 'Your donated blood unit has been transfused to help a patient.']);
                    }
                }
            }

            bloodsync_reconcile_hospital_critical_stock($pdo, $hospital_id);
            $pdo->commit();
            return count($serial_numbers);
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }
    }

    if (!function_exists('bloodsync_record_hospital_transfusion')) {
        function bloodsync_record_hospital_transfusion(PDO $pdo, $hospital_id, $request_id, $serial_number, $changed_by = null) {
            return bloodsync_record_hospital_transfusions($pdo, $hospital_id, $request_id, [$serial_number], $changed_by);
        }
    }
}
