<?php
/**
 * Shared reference data for the hospital Blood Request Form (component +
 * indication-code checklist) and the chapter's request-processing page.
 * Mirrors includes/donor_helpers.php's pattern.
 */

if (!function_exists('bloodsync_request_components')) {
    function bloodsync_request_components() {
        return [
            'Whole Blood',
            'Packed RBC',
            'Washed RBC',
            'Buffy Coat-Poor RBC',
            'Platelet Concentrate',
            'Apheresis Platelets',
            'Leukocyte-Poor Platelet Concentrate',
            'Fresh Frozen Plasma',
            'Leukocyte-Poor Fresh Frozen Plasma',
            'Cryoprecipitate',
        ];
    }
}

if (!function_exists('bloodsync_default_component_shelf_life_days')) {
    function bloodsync_default_component_shelf_life_days() {
        return [
            'Whole Blood' => 35,
            'Packed RBC' => 35,
            'Washed RBC' => 1,
            'Buffy Coat-Poor RBC' => 3,
            'Platelet Concentrate' => 5,
            'Apheresis Platelets' => 5,
            'Leukocyte-Poor Platelet Concentrate' => 5,
            'Fresh Frozen Plasma' => 365,
            'Leukocyte-Poor Fresh Frozen Plasma' => 365,
            'Cryoprecipitate' => 365,
        ];
    }
}

if (!function_exists('bloodsync_ensure_component_shelf_life_schema')) {
    function bloodsync_ensure_component_shelf_life_schema(PDO $pdo) {
        static $schema_ready = false;
        if ($schema_ready) {
            return;
        }

        $pdo->exec("CREATE TABLE IF NOT EXISTS chapter_component_shelf_life_settings (
            chapter_username VARCHAR(100) NOT NULL,
            component VARCHAR(60) NOT NULL,
            shelf_life_days SMALLINT UNSIGNED NOT NULL,
            updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            PRIMARY KEY (chapter_username, component)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
        $schema_ready = true;
    }
}

if (!function_exists('bloodsync_get_chapter_component_shelf_life_days')) {
    function bloodsync_get_chapter_component_shelf_life_days(PDO $pdo, $chapter_username) {
        $chapter_username = strtolower(trim((string)$chapter_username));
        if ($chapter_username === '') {
            throw new InvalidArgumentException('Unable to identify the chapter for component expiry settings.');
        }

        bloodsync_ensure_component_shelf_life_schema($pdo);
        $shelf_life_days = bloodsync_default_component_shelf_life_days();
        $stmt = $pdo->prepare("SELECT component, shelf_life_days FROM chapter_component_shelf_life_settings WHERE chapter_username = ?");
        $stmt->execute([$chapter_username]);
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $setting) {
            $component = $setting['component'];
            $days = (int)$setting['shelf_life_days'];
            if (array_key_exists($component, $shelf_life_days)) {
                if ($days < 1 || $days > 36500) {
                    throw new RuntimeException('A saved component expiry setting is outside the allowed range.');
                }
                $shelf_life_days[$component] = $days;
            }
        }

        return $shelf_life_days;
    }
}

if (!function_exists('bloodsync_save_chapter_component_shelf_life_days')) {
    function bloodsync_save_chapter_component_shelf_life_days(PDO $pdo, $chapter_username, $submitted_settings) {
        $chapter_username = strtolower(trim((string)$chapter_username));
        if ($chapter_username === '') {
            throw new InvalidArgumentException('Unable to identify the chapter for component expiry settings.');
        }
        if (!is_array($submitted_settings)) {
            throw new InvalidArgumentException('Enter an expiry duration for every blood component.');
        }

        $settings = [];
        foreach (bloodsync_request_components() as $component) {
            $days = filter_var($submitted_settings[$component] ?? null, FILTER_VALIDATE_INT);
            if ($days === false || $days < 1 || $days > 36500) {
                throw new InvalidArgumentException("Enter a whole number from 1 to 36500 days for {$component}.");
            }
            $settings[$component] = $days;
        }

        bloodsync_ensure_component_shelf_life_schema($pdo);
        $pdo->beginTransaction();
        try {
            $stmt = $pdo->prepare("INSERT INTO chapter_component_shelf_life_settings (chapter_username, component, shelf_life_days) VALUES (?, ?, ?) ON DUPLICATE KEY UPDATE shelf_life_days = VALUES(shelf_life_days)");
            foreach ($settings as $component => $days) {
                $stmt->execute([$chapter_username, $component, $days]);
            }
            $pdo->commit();
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }

        return $settings;
    }
}

if (!function_exists('bloodsync_ensure_blood_request_approval_schema')) {
    function bloodsync_ensure_blood_request_approval_schema(PDO $pdo) {
        $status_column = $pdo->query("SHOW COLUMNS FROM blood_requests LIKE 'status'")->fetch(PDO::FETCH_ASSOC);
        if (!$status_column) {
            throw new RuntimeException('The blood request status column could not be found.');
        }
        if (strpos($status_column['Type'], "'Partially Approved'") === false) {
            $pdo->exec("ALTER TABLE blood_requests MODIFY status ENUM('Pending','Partially Approved','Approved','Rejected','Shipped','Delivered','Transfused','Fulfilled') NOT NULL DEFAULT 'Pending'");
        }

        $pdo->exec("CREATE TABLE IF NOT EXISTS blood_request_approval_history (
            id INT NOT NULL AUTO_INCREMENT,
            request_id INT NOT NULL,
            approved_units INT NOT NULL,
            remaining_units INT NOT NULL,
            approved_by VARCHAR(100) NOT NULL,
            approved_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY (id),
            KEY idx_blood_request_approval_history_request (request_id),
            CONSTRAINT fk_blood_request_approval_history_request
                FOREIGN KEY (request_id) REFERENCES blood_requests (id) ON DELETE CASCADE
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    }
}

if (!function_exists('bloodsync_expiration_date')) {
    function bloodsync_expiration_date($collection_date, $component) {
        if (empty($collection_date) || empty($component)) {
            return null;
        }

        $shelf_life = [
            'Whole Blood'                          => '+35 days',
            'Packed RBC'                           => '+35 days',
            'Washed RBC'                           => '+24 hours',
            'Buffy Coat-Poor RBC'                  => '+3 days',
            'Platelet Concentrate'                 => '+5 days',
            'Apheresis Platelets'                  => '+5 days',
            'Leukocyte-Poor Platelet Concentrate'  => '+5 days',
            'Fresh Frozen Plasma'                  => '+1 year',
            'Leukocyte-Poor Fresh Frozen Plasma'   => '+1 year',
            'Cryoprecipitate'                      => '+1 year',
        ];

        if (!isset($shelf_life[$component])) {
            return null;
        }

        try {
            $timezone = new DateTimeZone('Asia/Manila');
            return (new DateTimeImmutable($collection_date, $timezone))->modify($shelf_life[$component])->format('Y-m-d');
        } catch (Exception $e) {
            return null;
        }
    }
}

if (!function_exists('bloodsync_chapter_expiration_date')) {
    function bloodsync_chapter_expiration_date(PDO $pdo, $chapter_username, $collection_date, $component) {
        if (empty($collection_date) || !is_string($component) || $component === '') {
            return null;
        }

        $shelf_life_days = bloodsync_get_chapter_component_shelf_life_days($pdo, $chapter_username);
        if (!isset($shelf_life_days[$component])) {
            return null;
        }

        try {
            $timezone = new DateTimeZone('Asia/Manila');
            return (new DateTimeImmutable($collection_date, $timezone))
                ->modify('+' . $shelf_life_days[$component] . ' days')
                ->format('Y-m-d');
        } catch (Exception $e) {
            return null;
        }
    }
}

if (!function_exists('bloodsync_component_code_group')) {
    function bloodsync_component_code_group() {
        return [
            'Whole Blood'                       => 'WB',
            'Packed RBC'                         => 'R',
            'Washed RBC'                          => 'WP',
            'Buffy Coat-Poor RBC'                 => 'WP',
            'Platelet Concentrate'                => 'P',
            'Apheresis Platelets'                 => 'P',
            'Leukocyte-Poor Platelet Concentrate' => 'P',
            'Fresh Frozen Plasma'                 => 'F',
            'Leukocyte-Poor Fresh Frozen Plasma'  => 'F',
            'Cryoprecipitate'                     => 'C',
        ];
    }
}

if (!function_exists('bloodsync_indication_codes')) {
    function bloodsync_indication_codes() {
        return [
            'WB' => [
                'WB1' => 'Active bleeding with at least one of: (a) loss of over 15% blood volume; (b) Hgb less than 9g/L; (c) BP decrease over 20% or less than 90mm Hg systolic.',
                'WB2' => 'Others (please specify)',
            ],
            'R' => [
                'R1' => 'Hgb less than 8g/L or Hct less than 24% (if not due to treatable cause).',
                'R2' => 'Receiving general anesthesia if: (a) pre-op Hgb less than 8g/L or Hct less than 24%; (b) major bloodletting operation and Hgb less than 10g/L or Hct less than 30%; (c) Hct less than 30%; (d) hemodynamic instability or inadequate oxygen carrying capacity.',
                'R3' => 'Symptomatic anemia regardless of Hgb level (dyspnea, syncope, postural hypotension, tachycardia, chest pains, TIA).',
                'R4' => 'Hgb less than 8g/L or Hct less than 24% with concomitant hemorrhage, COPD, CAD, hemoglobinopathy and sepsis.',
                'R5' => 'Others (please specify)',
            ],
            'WP' => [
                'WP1' => 'History of previous severe allergic/anaphylactoid transfusion reactions in immunocompromised patients.',
                'WP2' => 'Transfusion of group "O" blood during emergencies when specific blood is not immediately available.',
                'WP3' => 'Paroxysmal nocturnal hemoglobinuria.',
                'WP4' => 'Others (please specify)',
            ],
            'P' => [
                'P1' => 'Prophylactic administration with count ≤20,000 and not due to TTP, ITP and HUS.',
                'P2' => 'Active bleeding with count ≤50,000.',
                'P3' => 'Platelet count ≤50,000 and patient to undergo invasive procedure within 8 hrs.',
                'P4' => 'Platelet count ≤100,000 if surgery is on a critical area e.g. eye, brain, etc.',
                'P5' => 'Massive transfusion with diffuse microvascular bleeding and no time to obtain platelet count.',
                'P6' => 'Others (please specify)',
            ],
            'F' => [
                'F1' => 'PT or PTT >1.5x mid-normal range within 8 hrs. of transfusion (PT >17 secs. or PTT >47 secs.).',
                'F2' => 'Specific factor deficiencies not treatable with cryoprecipitate.',
                'F3' => 'Reversal of Coumadin anticoagulation in bleeding patients not treatable with Vitamin K.',
                'F4' => 'Treatment of TTP.',
                'F5' => 'Clinical coagulopathy with: (a) massive transfusion (≥20 units in 24 hrs.); (b) late pregnancy termination or abruption placentae.',
                'F6' => 'Others (please specify)',
            ],
            'C' => [
                'C1' => 'Significant hypofibrinogenemia (<100 mg/dl).',
                'C2' => 'Hemophilia.',
                'C3' => 'Von Willebrand disease or uremic bleeding with prolonged bleeding time.',
                'C4' => 'Others (please specify)',
            ],
        ];
    }
}

if (!function_exists('bloodsync_indication_description')) {
    function bloodsync_indication_description($code) {
        if (empty($code)) return '';
        foreach (bloodsync_indication_codes() as $group) {
            if (isset($group[$code])) return $group[$code];
        }
        return '';
    }
}

if (!function_exists('bloodsync_create_hospital_patient_request')) {
    function bloodsync_ensure_hospital_patient_request_schema(PDO $pdo) {
        $pdo->exec("CREATE TABLE IF NOT EXISTS hospital_patient_requests (
            id INT UNSIGNED NOT NULL AUTO_INCREMENT,
            hospital_id INT NOT NULL,
            patient_name VARCHAR(255) NOT NULL,
            patient_number VARCHAR(100) NOT NULL DEFAULT '',
            room_number VARCHAR(100) NOT NULL DEFAULT '',
            blood_type VARCHAR(3) NOT NULL,
            quantity INT NOT NULL,
            component VARCHAR(100) NOT NULL DEFAULT 'Whole Blood',
            urgency ENUM('Routine','Emergency') NOT NULL DEFAULT 'Routine',
            municipality VARCHAR(150) NOT NULL,
            barangay VARCHAR(150) NOT NULL DEFAULT '',
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY (id),
            INDEX idx_hospital_patient_requests_hospital (hospital_id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

        $request_columns = [];
        foreach ($pdo->query('SHOW COLUMNS FROM hospital_patient_requests') as $column) {
            $request_columns[$column['Field']] = true;
        }
        if (!isset($request_columns['component'])) {
            $pdo->exec("ALTER TABLE hospital_patient_requests ADD COLUMN component VARCHAR(100) NOT NULL DEFAULT 'Whole Blood' AFTER quantity");
        }
        if (!isset($request_columns['urgency'])) {
            $pdo->exec("ALTER TABLE hospital_patient_requests ADD COLUMN urgency ENUM('Routine','Emergency') NOT NULL DEFAULT 'Routine' AFTER component");
        }
        if (!isset($request_columns['patient_number'])) {
            $pdo->exec("ALTER TABLE hospital_patient_requests ADD COLUMN patient_number VARCHAR(100) NOT NULL DEFAULT '' AFTER patient_name");
        }
        if (!isset($request_columns['room_number'])) {
            $pdo->exec("ALTER TABLE hospital_patient_requests ADD COLUMN room_number VARCHAR(100) NOT NULL DEFAULT '' AFTER patient_number");
        }
        foreach ([
            'region_code' => 'VARCHAR(10) NULL AFTER barangay',
            'province_code' => 'VARCHAR(10) NULL AFTER region_code',
            'citymun_code' => 'VARCHAR(10) NULL AFTER province_code',
            'barangay_code' => 'VARCHAR(10) NULL AFTER citymun_code'
        ] as $columnName => $definition) {
            if (!isset($request_columns[$columnName])) {
                $pdo->exec("ALTER TABLE hospital_patient_requests ADD COLUMN {$columnName} {$definition}");
            }
        }

        $columns = [];
        foreach ($pdo->query('SHOW COLUMNS FROM blood_units') as $column) {
            $columns[$column['Field']] = true;
        }
        $unit_columns = [
            'hospital_patient_request_id' => 'INT NULL',
            'patient_name' => 'VARCHAR(255) NULL',
            'patient_municipality' => 'VARCHAR(150) NULL',
            'transfused_at' => 'DATETIME NULL'
        ];
        foreach ($unit_columns as $column => $definition) {
            if (!isset($columns[$column])) {
                $pdo->exec("ALTER TABLE blood_units ADD COLUMN {$column} {$definition}");
            }
        }
    }

    function bloodsync_create_hospital_patient_request(PDO $pdo, $hospital_id, $patient_name, $blood_type, $quantity, $municipality, $barangay = '', $component = 'Whole Blood', $patient_number = '', $room_number = '', array $addressCodes = [], $urgency = 'Routine') {
        $blood_types = ['A+','A-','B+','B-','AB+','AB-','O+','O-'];
        if (!is_string($patient_name) || !is_string($municipality) || !is_string($barangay) || !is_string($blood_type)) {
            throw new InvalidArgumentException('Enter a patient name, valid blood type, positive quantity, municipality, and barangay.');
        }
        $patient_name = trim($patient_name);
        $patient_number = trim($patient_number);
        $room_number = trim($room_number);
        $municipality = trim($municipality);
        $barangay = trim($barangay);
        $quantity = filter_var($quantity, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);

        if ((int)$hospital_id <= 0 || $patient_name === '' || $patient_number === '' || $room_number === '' || $municipality === '' || ($barangay !== '' && !preg_match("/^[\p{L}0-9 .'-]+$/u", $barangay)) || !in_array($blood_type, $blood_types, true) || !in_array($component, bloodsync_request_components(), true) || !is_string($urgency) || !in_array($urgency, ['Routine', 'Emergency'], true) || $quantity === false) {
            throw new InvalidArgumentException('Enter the patient details and select a valid blood type, component, urgency, and positive quantity.');
        }

        bloodsync_ensure_hospital_patient_request_schema($pdo);
        $hasAddressCodes = isset($addressCodes['region_code'], $addressCodes['province_code'], $addressCodes['citymun_code'], $addressCodes['barangay_code']);
        if ($hasAddressCodes) {
            $stmt = $pdo->prepare("INSERT INTO hospital_patient_requests (hospital_id, patient_name, patient_number, room_number, blood_type, quantity, component, urgency, municipality, barangay, region_code, province_code, citymun_code, barangay_code) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)");
            $stmt->execute([(int)$hospital_id, $patient_name, $patient_number, $room_number, $blood_type, $quantity, $component, $urgency, $municipality, $barangay,
                trim((string)$addressCodes['region_code']), trim((string)$addressCodes['province_code']), trim((string)$addressCodes['citymun_code']), trim((string)$addressCodes['barangay_code'])]);
        } else {
            $stmt = $pdo->prepare("INSERT INTO hospital_patient_requests (hospital_id, patient_name, patient_number, room_number, blood_type, quantity, component, urgency, municipality, barangay) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)");
            $stmt->execute([(int)$hospital_id, $patient_name, $patient_number, $room_number, $blood_type, $quantity, $component, $urgency, $municipality, $barangay]);
        }
        return (int)$pdo->lastInsertId();
    }
}

if (!function_exists('bloodsync_submit_chapter_requisition')) {
    function bloodsync_submit_chapter_requisition(PDO $pdo, $chapter_id, $hospital_id, $blood_type, $quantity, $component = 'Whole Blood', $urgency = 'Routine') {
        $blood_types = ['A+','A-','B+','B-','AB+','AB-','O+','O-'];
        $quantity = filter_var($quantity, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        if ((int)$chapter_id <= 0 || (int)$hospital_id <= 0 || !is_string($blood_type) || !in_array($blood_type, $blood_types, true) || !in_array($component, bloodsync_request_components(), true) || !is_string($urgency) || !in_array($urgency, ['Routine', 'Emergency'], true) || $quantity === false) {
            throw new InvalidArgumentException('Select a valid blood type, component, urgency, and positive quantity.');
        }

        $stmt = $pdo->prepare("INSERT INTO blood_requests (chapter_id, hospital_id, blood_type, units, urgency, notes, component, status) VALUES (?, ?, ?, ?, ?, NULL, ?, 'Pending')");
        $stmt->execute([(int)$chapter_id, (int)$hospital_id, $blood_type, $quantity, $urgency, $component]);
        return (int)$pdo->lastInsertId();
    }
}
