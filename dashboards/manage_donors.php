<?php
// manage_donors.php
if (session_status() === PHP_SESSION_NONE) { session_start(); }

if (!isset($_SESSION['username']) || ($_SESSION['role'] ?? '') !== 'chapter') {
    echo "<script>alert('Unauthorized access. Please log in as a Red Cross Chapter.'); window.location='../index.php';</script>";
    exit();
}

$page_title = "Manage Donors";
require_once "../config/db.php";
require_once "../includes/donor_helpers.php";
require_once "../includes/blood_request_helpers.php";
require_once "../includes/blood_unit_helpers.php";
require_once "../includes/donation_approval_helpers.php";
bloodsync_ensure_donation_approval_schema($pdo);
bloodsync_ensure_serial_number_schema($pdo);

$message = '';
$error = '';
$verification_error = '';
if (empty($_SESSION['manage_donors_edit_csrf'])) {
    $_SESSION['manage_donors_edit_csrf'] = bin2hex(random_bytes(32));
}
$donor_edit_csrf = $_SESSION['manage_donors_edit_csrf'];
$is_guimaras_chapter = strtolower($_SESSION['username']) === 'guimaras';
$guimaras_barangays = [
    'Buenavista' => ['Agsanayan', 'Avila', 'Bacjao', 'Banban', 'Cansilayan', 'Dagsa-an', 'Daragan', 'East Valencia', 'Getulio', 'Mabini', 'Magsaysay', 'Mclain', 'Montpiller', 'Navalas', 'Nazaret', 'New Poblacion', 'Old Poblacion', 'Piña', 'Rizal', 'Salvacion', 'San Fernando', 'San Isidro', 'San Miguel', 'San Nicolas', 'San Pedro', 'San Roque', 'Santo Rosario', 'Sawang', 'Supang', 'Tacay', 'Taminla', 'Tanag', 'Tastasan', 'Tinadtaran', 'Umilig', 'Zaldivar'],
    'Jordan' => ['Alaguisoc', 'Balcon Maravilla', 'Balcon Melliza', 'Bugnay', 'Buluangan', 'Espinosa', 'Hoskyn', 'Lawi', 'Morobuan', 'Poblacion', 'Rizal', 'San Miguel', 'Santa Teresa', 'Sinapsapan'],
    'Nueva Valencia' => ['Cabalagnan', 'Calaya', 'Canhawan', 'Concordia Sur', 'Dolores', 'Guiwanon', 'Igang', 'Igdarapdap', 'La Paz', 'Lanipe', 'Lucmayan', 'Magamay', 'Napandong', 'Oracon Sur', 'Pandaraonan', 'Panobolon', 'Poblacion', 'Salvacion', 'San Antonio', 'San Roque', 'Santo Domingo', 'Tando'],
    'San Lorenzo' => ['Aguilar', 'Cabano', 'Cabungahan', 'Constancia', 'Gaban', 'Igcawayan', 'M. Chavez', 'San Enrique', 'Sapal', 'Sebario', 'Suclaran', 'Tamborong'],
    'Sibunag' => ['Alegria', 'Ayangan', 'Bubog', 'Concordia Norte', 'Dasal', 'Inampologan', 'Maabay', 'Millan', 'Oracon Norte', 'Ravina', 'Sabang', 'San Isidro', 'Sebaste', 'Tanglad']
];

$chapter_stmt = $pdo->prepare("SELECT id, username, password FROM chapters WHERE LOWER(username) = LOWER(?) LIMIT 1");
$chapter_stmt->execute([$_SESSION['username']]);
$chapter = $chapter_stmt->fetch();
$chapter_id = $chapter['id'] ?? null;
$address_suggestions = ['street' => [], 'province' => [], 'municipality' => [], 'barangay' => [], 'office' => []];
if ($chapter_id) {
    try {
        $address_stmt = $pdo->prepare("SELECT DISTINCT perm_no_street, perm_province, perm_town, perm_brgy, office_address FROM donors WHERE chapter_id = ?");
        $address_stmt->execute([$chapter_id]);
        foreach ($address_stmt->fetchAll() as $address) {
            foreach (['perm_no_street' => 'street', 'perm_province' => 'province', 'perm_town' => 'municipality', 'perm_brgy' => 'barangay', 'office_address' => 'office'] as $column => $suggestion_key) {
                $value = trim((string)($address[$column] ?? ''));
                if ($value !== '' && !in_array($value, $address_suggestions[$suggestion_key], true)) {
                    $address_suggestions[$suggestion_key][] = $value;
                }
            }
        }
    } catch (PDOException $e) {
        $error = 'Unable to load previous address suggestions.';
    }
}
$red_cross_verified = false;
$verified_donor_id = (int)($_SESSION['red_cross_verified_donor_id'] ?? 0);
$verification_attempted = false;
$show_password_management = false;
$password_management_donor_id = (int)($_SESSION['password_management_donor_id'] ?? 0);
unset($_SESSION['password_management_donor_id']);
$is_verification_post = $_SERVER['REQUEST_METHOD'] === 'POST'
    && ($_POST['action'] ?? '') === 'verify_red_cross_access';
$is_password_update_post = $_SERVER['REQUEST_METHOD'] === 'POST'
    && isset($_POST['action_update_donor_password']);

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action_update_donor_info'])) {
    $submitted_token = is_string($_POST['csrf_token'] ?? null) ? $_POST['csrf_token'] : '';
    $donor_id = filter_var($_POST['donor_id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
    $edit_values = [];
    foreach ([
        'surname' => 100, 'first_name' => 100, 'middle_name' => 100,
        'nationality' => 50, 'religion' => 50, 'education' => 100,
        'contact_number' => 20, 'telephone_number' => 20, 'mobile_number' => 20,
        'email' => 150, 'perm_no_street' => 150, 'perm_brgy' => 100,
        'perm_town' => 100, 'perm_province' => 100, 'perm_zip' => 10,
        'office_address' => 255, 'id_number' => 100
    ] as $field => $maxLength) {
        $value = $_POST[$field] ?? '';
        if (!is_string($value)) {
            $error = $error ?: ucfirst(str_replace('_', ' ', $field)) . ' must be a text value.';
            $edit_values[$field] = '';
            continue;
        }
        $edit_values[$field] = trim($value);
        if (strlen($edit_values[$field]) > $maxLength) {
            $error = $error ?: ucfirst(str_replace('_', ' ', $field)) . " must be no more than {$maxLength} characters.";
        }
    }

    foreach (['blood_type', 'birthdate', 'civil_status', 'sex', 'occupation', 'id_type'] as $field) {
        $value = $_POST[$field] ?? '';
        if (!is_string($value)) {
            $error = $error ?: ucfirst(str_replace('_', ' ', $field)) . ' must be a text value.';
            $value = '';
        }
        $edit_values[$field] = $field === 'birthdate' ? trim($value) : $value;
    }

    $blood_types = ['A+', 'A-', 'B+', 'B-', 'AB+', 'AB-', 'O+', 'O-'];
    $civil_statuses = ['Single', 'Married', 'Widowed', 'Separated', 'Divorced'];
    $sexes = ['Male', 'Female'];
    $occupations = ['Student', 'Employed', 'Self-Employed', 'Unemployed', 'Retired', 'Government Employee', 'Private Employee', 'Others'];
    $id_types = ['School', 'Company', 'PRC', 'Drivers License', 'SSS/GSIS/BIR', 'Others'];

    if (!hash_equals($donor_edit_csrf, $submitted_token)) {
        $error = 'Your session validation failed. Reload the page and try again.';
    } elseif ($donor_id === false || $chapter_id === null) {
        $error = 'A valid donor from your chapter is required.';
    } elseif ($error === '' && ($edit_values['surname'] === '' || $edit_values['first_name'] === '')) {
        $error = 'Donor surname and first name are required.';
    } elseif ($error === '' && !in_array($edit_values['blood_type'], $blood_types, true)) {
        $error = 'Select a valid blood type.';
    } elseif ($error === '' && $edit_values['civil_status'] !== '' && !in_array($edit_values['civil_status'], $civil_statuses, true)) {
        $error = 'Select a valid civil status.';
    } elseif ($error === '' && $edit_values['sex'] !== '' && !in_array($edit_values['sex'], $sexes, true)) {
        $error = 'Select a valid sex.';
    } elseif ($error === '' && $edit_values['occupation'] !== '' && !in_array($edit_values['occupation'], $occupations, true)) {
        $error = 'Select a valid occupation.';
    } elseif ($error === '' && $edit_values['id_type'] !== '' && !in_array($edit_values['id_type'], $id_types, true)) {
        $error = 'Select a valid ID type.';
    } elseif ($error === '' && $edit_values['email'] !== '' && !filter_var($edit_values['email'], FILTER_VALIDATE_EMAIL)) {
        $error = 'Enter a valid email address.';
    }

    $age = null;
    if ($error === '' && $edit_values['birthdate'] !== '') {
        $birthdate = DateTimeImmutable::createFromFormat('!Y-m-d', $edit_values['birthdate']);
        $dateErrors = DateTimeImmutable::getLastErrors();
        if (!$birthdate || $birthdate->format('Y-m-d') !== $edit_values['birthdate']
            || ($dateErrors !== false && ($dateErrors['warning_count'] > 0 || $dateErrors['error_count'] > 0))
            || $birthdate > new DateTimeImmutable('today')) {
            $error = 'Enter a valid birthdate that is not in the future.';
        } else {
            $age = $birthdate->diff(new DateTimeImmutable('today'))->y;
        }
    }

    $full_name = trim($edit_values['surname'] . ', ' . $edit_values['first_name'] . ' ' . $edit_values['middle_name']);
    if ($error === '' && strlen($full_name) > 100) {
        $error = 'The combined donor name must be no more than 100 characters.';
    }

    if ($error === '') {
        try {
            $update_stmt = $pdo->prepare("
                UPDATE donors
                SET full_name = ?, surname = ?, first_name = ?, middle_name = ?, birthdate = ?, age = ?,
                    civil_status = ?, sex = ?, nationality = ?, religion = ?, education = ?, occupation = ?,
                    contact_number = ?, telephone_number = ?, mobile_number = ?, email = ?,
                    perm_no_street = ?, perm_brgy = ?, perm_town = ?, perm_province = ?, perm_zip = ?,
                    office_address = ?, id_type = ?, id_number = ?, blood_type = ?
                WHERE id = ? AND chapter_id = ?
            ");
            $update_stmt->execute([
                $full_name,
                $edit_values['surname'],
                $edit_values['first_name'],
                $edit_values['middle_name'] ?: null,
                $edit_values['birthdate'] ?: null,
                $age,
                $edit_values['civil_status'] ?: null,
                $edit_values['sex'] ?: null,
                $edit_values['nationality'] ?: null,
                $edit_values['religion'] ?: null,
                $edit_values['education'] ?: null,
                $edit_values['occupation'] ?: null,
                $edit_values['contact_number'] ?: null,
                $edit_values['telephone_number'] ?: null,
                $edit_values['mobile_number'] ?: null,
                $edit_values['email'] ?: null,
                $edit_values['perm_no_street'] ?: null,
                $edit_values['perm_brgy'] ?: null,
                $edit_values['perm_town'] ?: null,
                $edit_values['perm_province'] ?: null,
                $edit_values['perm_zip'] ?: null,
                $edit_values['office_address'] ?: null,
                $edit_values['id_type'] ?: null,
                $edit_values['id_number'] ?: null,
                $edit_values['blood_type'],
                $donor_id,
                $chapter_id,
            ]);
            if ($update_stmt->rowCount() > 0) {
                $message = 'Donor information updated successfully.';
            } else {
                $owner_stmt = $pdo->prepare("SELECT id FROM donors WHERE id = ? AND chapter_id = ? LIMIT 1");
                $owner_stmt->execute([$donor_id, $chapter_id]);
                $message = $owner_stmt->fetchColumn() ? 'Donor information is already up to date.' : '';
                if ($message === '') {
                    $error = 'Donor record not found in your chapter.';
                }
            }
        } catch (PDOException $e) {
            error_log('Donor information update failed: ' . $e->getMessage());
            $error = 'Unable to update donor information. Please check the entered values and try again.';
        }
    }
}

if (!$is_verification_post && !$is_password_update_post) {
    unset($_SESSION['red_cross_verified_donor_id']);
    $verified_donor_id = 0;
    if ($password_management_donor_id > 0 && $chapter_id !== null) {
        $owner_stmt = $pdo->prepare("SELECT id FROM donors WHERE id = ? AND chapter_id = ? LIMIT 1");
        $owner_stmt->execute([$password_management_donor_id, $chapter_id]);
        if ($owner_stmt->fetchColumn()) {
            $verified_donor_id = $password_management_donor_id;
            $red_cross_verified = true;
            $show_password_management = true;
        }
    }
}

if ($is_verification_post) {
    $verification_attempted = true;
    $show_password_management = true;
    unset($_SESSION['red_cross_verified_donor_id']);
    $verified_donor_id = 0;
    $requested_donor_id = (int)($_POST['donor_id'] ?? 0);
    $entered_red_cross_password = (string)($_POST['red_cross_password'] ?? '');

    if ($requested_donor_id <= 0) {
        $verification_error = 'A valid donor is required.';
        $verified_donor_id = 0;
    } elseif ($entered_red_cross_password === '') {
        $verification_error = 'Red Cross password is required to view private user passwords.';
        $verified_donor_id = 0;
    } elseif (!$chapter) {
        $verification_error = 'Unable to verify the Red Cross account.';
        $verified_donor_id = 0;
    } elseif (
        !password_verify($entered_red_cross_password, $chapter['password'])
        && !hash_equals((string)$chapter['password'], $entered_red_cross_password)
    ) {
        $verification_error = 'Incorrect Red Cross password. Please try again.';
        $verified_donor_id = 0;
    } else {
        if (!password_get_info((string)$chapter['password'])['algo']) {
            $upgrade_stmt = $pdo->prepare("UPDATE chapters SET password = ? WHERE id = ?");
            $upgrade_stmt->execute([
                password_hash($entered_red_cross_password, PASSWORD_DEFAULT),
                $chapter['id']
            ]);
        }
        $donor_access_stmt = $pdo->prepare("SELECT id FROM donors WHERE id = ? AND chapter_id = ? LIMIT 1");
        $donor_access_stmt->execute([$requested_donor_id, $chapter_id]);
        if (!$donor_access_stmt->fetchColumn()) {
            $verification_error = 'Donor record not found.';
            $verified_donor_id = 0;
        } else {
            $_SESSION['red_cross_verified_donor_id'] = $requested_donor_id;
            $_SESSION['password_management_donor_id'] = $requested_donor_id;
            $verified_donor_id = $requested_donor_id;
            header('Location: manage_donors.php');
            exit();
        }
    }
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action_update_donor_password'])) {
    $donor_id = (int)($_POST['donor_id'] ?? 0);
    $new_password = trim((string)($_POST['new_password'] ?? ''));
    $confirm_password = trim((string)($_POST['confirm_password'] ?? ''));

    $red_cross_verified = $donor_id > 0
        && $verified_donor_id === $donor_id
        && $chapter_id !== null;
    if ($red_cross_verified) {
        $owner_stmt = $pdo->prepare("SELECT id FROM donors WHERE id = ? AND chapter_id = ? LIMIT 1");
        $owner_stmt->execute([$donor_id, $chapter_id]);
        $red_cross_verified = (bool)$owner_stmt->fetchColumn();
    }

    if (!$red_cross_verified) {
        $error = 'Red Cross password verification is required before changing a donor password.';
    } elseif ($donor_id <= 0) {
        $error = 'A valid donor is required.';
    } elseif ($new_password === '' || $confirm_password === '') {
        $error = 'A new password and confirmation are required.';
    } elseif (strlen($new_password) < 6) {
        $error = 'The donor password must be at least 6 characters.';
    } elseif ($new_password !== $confirm_password) {
        $error = 'The new password and confirmation do not match.';
    } else {
        try {
            $hashed_password = password_hash($new_password, PASSWORD_DEFAULT);
            $update_stmt = $pdo->prepare("UPDATE donors SET password = ? WHERE id = ? AND chapter_id = ?");
            $update_stmt->execute([$hashed_password, $donor_id, $chapter_id]);

            if ($update_stmt->rowCount() > 0) {
                $message = 'Donor password updated successfully.';
                unset($_SESSION['red_cross_verified_donor_id']);
                $red_cross_verified = false;
                $verified_donor_id = 0;
            } else {
                $error = 'Unable to update donor password.';
            }
        } catch (PDOException $e) {
            $error = 'Password update failed. Please try again.';
        }
    }
}

// Add New Donor
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action_add_donor'])) {
    // 1. Account Credentials
    $username   = trim($_POST['username'] ?? '');
    $password   = $_POST['password'] ?? '';

    // 2. Personal Data
    $surname     = trim($_POST['surname'] ?? '');
    $first_name  = trim($_POST['first_name'] ?? '');
    $middle_name = trim($_POST['middle_name'] ?? '');
    $birthdate   = trim($_POST['birthdate'] ?? '');
    $civil_status= $_POST['civil_status'] ?? '';
    $sex         = $_POST['sex'] ?? '';
    $nationality = trim($_POST['nationality'] ?? '');
    $religion    = trim($_POST['religion'] ?? '');
    $education   = trim($_POST['education'] ?? '');
    $occupation  = $_POST['occupation'] ?? '';

    // Combine Full Name for display/table sorting
    $full_name = trim("$surname, $first_name $middle_name");

    // 3. Contact Information
    $contact_number   = trim($_POST['contact_number'] ?? '');
    $telephone_number = trim($_POST['telephone_number'] ?? '');
    $mobile_number    = trim($_POST['mobile_number'] ?? '');
    $email_address    = trim($_POST['email_address'] ?? '');

    // 4. Permanent Address
    $no_street          = trim($_POST['no_street'] ?? '');
    $barangay           = trim($_POST['barangay'] ?? '');
    $town_municipality  = trim($_POST['town_municipality'] ?? '');
    $province_selection = trim($_POST['province_city'] ?? '');
    $manual_address     = !$is_guimaras_chapter || $province_selection === 'Other';
    $province_city      = $is_guimaras_chapter && $province_selection === 'Other'
        ? trim($_POST['other_province'] ?? '')
        : $province_selection;
    $zip_code           = trim($_POST['zip_code'] ?? '');
    $office_address     = trim($_POST['office_address'] ?? '');

    // 5. Identification & Blood Info
    $id_type          = $_POST['id_type'] ?? '';
    $id_number        = trim($_POST['id_number'] ?? '');
    $blood_type       = $_POST['blood_type'] ?? 'A+';

    if (!$chapter_id) {
        $error = "Your chapter account is not linked to a valid chapter record.";
    } elseif ($username === '' || $password === '' || $surname === '' || $first_name === '') {
        $error = "Username, password, surname, and first name are required.";
    } elseif (strlen($password) < 6) {
        $error = "The donor password must be at least 6 characters.";
    } elseif ($is_guimaras_chapter && !in_array($province_selection, ['Guimaras', 'Other'], true)) {
        $error = "Please select a valid province.";
    } elseif ($is_guimaras_chapter && $province_selection === 'Guimaras' && (!isset($guimaras_barangays[$town_municipality]) || !in_array($barangay, $guimaras_barangays[$town_municipality], true))) {
        $error = "Please select a valid Guimaras municipality and barangay.";
    } elseif ($manual_address && ($province_city === '' || $town_municipality === '' || $barangay === '')) {
        $error = "Please provide the province, municipality, and barangay.";
    } elseif ($manual_address &&
        (strlen($province_city) > 100 || strlen($town_municipality) > 100 || strlen($barangay) > 100 ||
        !preg_match("/^[\p{L}0-9 .'-]+$/u", $province_city) || !preg_match("/^[\p{L}0-9 .'-]+$/u", $town_municipality) || !preg_match("/^[\p{L}0-9 .'-]+$/u", $barangay))) {
        $error = "Province, municipality, and barangay may only contain letters, numbers, spaces, periods, apostrophes, and hyphens.";
    } else {
        try {
            $duplicate_stmt = $pdo->prepare("SELECT username FROM donors WHERE username = ? LIMIT 1");
            $duplicate_stmt->execute([$username]);
            $duplicate = $duplicate_stmt->fetch();

            if ($duplicate) {
                $error = "Registration failed: that username is already in use.";
            } else {
                $prc_donor_number = bloodsync_generate_prc_donor_number($pdo);
                $hashed_password = password_hash($password, PASSWORD_DEFAULT);
                $stmt = $pdo->prepare("INSERT INTO donors (
                    username, password, full_name, surname, first_name, middle_name, birthdate, civil_status, sex, nationality, religion, education, occupation,
                    contact_number, telephone_number, mobile_number, email,
                    perm_no_street, perm_brgy, perm_town, perm_province, perm_zip, office_address,
                    id_type, id_number, prc_blood_donor_number, blood_type, chapter_id, status, created_at
                ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 'Eligible', NOW())");

                $stmt->execute([
                    $username, $hashed_password, $full_name, $surname, $first_name, $middle_name, $birthdate ?: null, $civil_status, $sex, $nationality, $religion, $education, $occupation,
                    $contact_number, $telephone_number, $mobile_number, $email_address,
                    $no_street, $barangay, $town_municipality, $province_city, $zip_code, $office_address,
                    $id_type, $id_number, $prc_donor_number ?: null, $blood_type, $chapter_id
                ]);

                $message = "Donor registered successfully!";
            }
        } catch (PDOException $e) {
            $error = "Registration failed: " . $e->getMessage();
        }
    }
}

// Log Donation
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action_log_donation'])) {
    $donor_id      = filter_var($_POST['donor_id'] ?? null, FILTER_VALIDATE_INT);
    $blood_type    = $_POST['blood_type'] ?? '';
    $component     = $_POST['component'] ?? 'Whole Blood';
    $collection_date_input = $_POST['collection_date'] ?? bloodsync_manila_today();
    $collection_date = is_string($collection_date_input) ? trim($collection_date_input) : '';
    $units_donated = filter_var($_POST['units_donated'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 10]]);

    try {
        if ($donor_id === false || $donor_id === null || $donor_id <= 0) {
            throw new InvalidArgumentException("Select a valid donor.");
        }
        if ($units_donated === false) {
            throw new InvalidArgumentException("Enter a number of units from 1 to 10.");
        }
        if (!in_array($blood_type, ['A+','A-','B+','B-','AB+','AB-','O+','O-'], true)) {
            throw new InvalidArgumentException("Select a valid blood type.");
        }
        if (!in_array($component, bloodsync_request_components(), true)) {
            throw new InvalidArgumentException("Select a valid blood component.");
        }
        if (!bloodsync_valid_donation_date($collection_date)) {
            throw new InvalidArgumentException("Enter a valid collection date that is not in the future.");
        }
        $expiration_date = bloodsync_expiration_date($collection_date, $component);
        if (!$expiration_date) {
            throw new InvalidArgumentException("Unable to calculate an expiration date for this component.");
        }

        $pdo->beginTransaction();

        if (!$chapter_id) {
            throw new Exception("Your chapter account is not linked to a valid chapter record.");
        }

        $stmt = $pdo->prepare("SELECT id, status FROM donors WHERE id = ?");
        $stmt->execute([$donor_id]);
        $donor = $stmt->fetch();
        
        if (!$donor) {
            throw new Exception("Donor record not found.");
        }

        $eligibility = bloodsync_get_donor_eligibility($pdo, $donor_id, $donor['status'] ?? '');
        if ($eligibility !== 'Eligible') {
            $next_date = bloodsync_next_eligible_date($pdo, $donor_id);
            throw new Exception($eligibility === 'Deferred'
                ? 'Donor is currently deferred.'
                : 'Donor is not eligible yet. Next eligible date: ' . ($next_date ?: 'not available'));
        }

        $serial_numbers = [];
        for ($unit_number = 0; $unit_number < $units_donated; $unit_number++) {
            do {
                $serial_number = bloodsync_generate_serial_number($pdo, $_SESSION['username']);
            } while (in_array($serial_number, $serial_numbers, true));
            $serial_numbers[] = $serial_number;
        }

        $stmt = $pdo->prepare("
            INSERT INTO donation_records
                (donor_id, chapter_id, donation_date, blood_type, units, blood_unit_serial_number,
                 approval_status, component, collection_date, expiration_date)
            VALUES (?, ?, ?, ?, ?, ?, 'Pending Approval', ?, ?, ?)
        ");
        $stmt->execute([$donor_id, $chapter_id, $collection_date, $blood_type, $units_donated, $serial_numbers[0], $component, $collection_date, $expiration_date]);
        $donation_record_id = $pdo->lastInsertId();

        $serial_stmt = $pdo->prepare("INSERT INTO donation_record_units (donation_record_id, serial_number) VALUES (?, ?)");
        foreach ($serial_numbers as $serial_number) {
            $serial_stmt->execute([$donation_record_id, $serial_number]);
        }

        $pdo->commit();
        $message = "Donation recorded and pending chapter approval: {$units_donated} unit(s). Serial number(s): " . implode(', ', $serial_numbers);
    } catch (Exception $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        $error = "Donation logging failed: " . $e->getMessage();
    }
}

// Show all chapters' donors, but keep donor ownership scoped to their registered chapter.
$search_query = isset($_GET['search']) && is_string($_GET['search']) ? trim($_GET['search']) : '';
$donor_sql = "
    SELECT d.*, COALESCE(NULLIF(TRIM(c.chapter_name), ''), NULLIF(TRIM(c.username), ''), 'Unknown Chapter') AS registered_chapter_name
    FROM donors d
    LEFT JOIN chapters c ON c.id = d.chapter_id
";
$donor_params = [];
if ($search_query !== '') {
    $donor_sql .= " WHERE d.full_name LIKE ? OR d.prc_blood_donor_number LIKE ? OR d.username LIKE ? OR c.chapter_name LIKE ?";
    $search_pattern = '%' . $search_query . '%';
    $donor_params = [$search_pattern, $search_pattern, $search_pattern, $search_pattern];
}
$donor_sql .= " ORDER BY d.id DESC";
$stmt = $pdo->prepare($donor_sql);
$stmt->execute($donor_params);
$donors = $stmt->fetchAll();

foreach ($donors as &$donor_row) {
    unset($donor_row['password']);
}
unset($donor_row);

$donation_history_by_donor = [];
if (!empty($donors)) {
    try {
        $donor_ids = array_map('intval', array_column($donors, 'id'));
        $placeholders = implode(',', array_fill(0, count($donor_ids), '?'));
        $history_stmt = $pdo->prepare("
            SELECT dr.donor_id, dr.donation_date, dr.blood_type, dr.units, dr.component, dr.approval_status,
                   COALESCE(
                       (SELECT GROUP_CONCAT(dru.serial_number ORDER BY dru.id SEPARATOR ', ')
                        FROM donation_record_units dru WHERE dru.donation_record_id = dr.id),
                       (SELECT GROUP_CONCAT(bu.serial_number ORDER BY bu.id SEPARATOR ', ')
                        FROM blood_units bu WHERE bu.donation_record_id = dr.id),
                       dr.blood_unit_serial_number
                   ) AS blood_unit_serial_number
            FROM donation_records dr
            WHERE dr.donor_id IN ($placeholders)
            ORDER BY dr.donation_date DESC, dr.id DESC
        ");
        $history_stmt->execute($donor_ids);
        while ($history_row = $history_stmt->fetch()) {
            $donation_history_by_donor[(int)$history_row['donor_id']][] = $history_row;
        }
    } catch (PDOException $e) {
        $donation_history_by_donor = [];
    }
}

require_once "../includes/header.php";
?>

<style>
    .modal-section-title {
        color: #8b0000;
        font-size: 11px;
        font-weight: 800;
        text-transform: uppercase;
        letter-spacing: 0.5px;
        margin-top: 16px;
        margin-bottom: 12px;
        border-bottom: 1px solid #f1f5f9;
        padding-bottom: 4px;
    }
    .form-grid-2 { display: grid; grid-template-columns: repeat(2, 1fr); gap: 12px; }
    .form-grid-3 { display: grid; grid-template-columns: repeat(3, 1fr); gap: 12px; }
    .form-grid-4 { display: grid; grid-template-columns: repeat(4, 1fr); gap: 12px; }
    .form-grid-6 { display: grid; grid-template-columns: repeat(6, 1fr); gap: 12px; }
    .form-group { margin-bottom: 10px; }
    .form-group label { display: block; font-size: 10px; font-weight: 700; color: #475569; text-transform: uppercase; margin-bottom: 4px; }
    .form-group input, .form-group select { width: 100%; padding: 7px 9px; border: 1px solid #cbd5e1; border-radius: 6px; font-size: 12px; box-sizing: border-box; outline: none; }
    .form-group input:focus, .form-group select:focus { border-color: #8b0000; }
    .donor-filter-section { display: flex; align-items: flex-end; flex-wrap: wrap; gap: 14px; padding: 16px; margin-bottom: 16px; background: #fff; border: 1px solid #e2e8f0; border-radius: 8px; }
    .donor-filter-field { flex: 1 1 220px; max-width: 320px; }
    .donor-filter-field label { display: block; margin-bottom: 6px; color: #475569; font-size: 11px; font-weight: 700; text-transform: uppercase; }
    .donor-filter-field select { width: 100%; padding: 9px 10px; border: 1px solid #cbd5e1; border-radius: 6px; background: #fff; color: #0f172a; font-size: 13px; }
    .donor-filter-count { margin-left: auto; padding: 9px 0; color: #475569; font-size: 13px; white-space: nowrap; }
    .donor-table-scroll { max-height: 70vh; overflow: auto; }
    .donor-table-scroll table { min-width: 1120px; }
    .donor-table-scroll th { position: sticky; top: 0; z-index: 1; }
    @media (max-width: 800px) {
        .form-grid-2, .form-grid-3, .form-grid-4 { grid-template-columns: repeat(2, minmax(0, 1fr)); }
    }
    @media (max-width: 600px) {
        .form-grid-2, .form-grid-3, .form-grid-4 { grid-template-columns: 1fr; }
        .donor-filter-field { flex-basis: 100%; max-width: none; }
        .donor-filter-count { margin-left: 0; }
    }
</style>

<div style="padding: 24px; flex: 1; background-color: #f8fafc;">

    <!-- Alert Notifications -->
    <?php if ($message): ?>
        <div role="status" aria-live="polite" style="background:#f0fdf4; border-left:4px solid #16a34a; color:#15803d; padding:12px 16px; border-radius:6px; margin-bottom:20px; font-size:14px; font-weight:600;">
            ✓ <?= htmlspecialchars($message) ?>
        </div>
    <?php endif; ?>
    <?php if ($error): ?>
        <div role="alert" style="background:#fef2f2; border-left:4px solid #dc2626; color:#b91c1c; padding:12px 16px; border-radius:6px; margin-bottom:20px; font-size:14px; font-weight:600;">
            ⚠ <?= htmlspecialchars($error) ?>
        </div>
    <?php endif; ?>

    <!-- Controls Row: Search Bar & Action Buttons -->
    <div style="display: flex; justify-content: space-between; align-items: center; flex-wrap: wrap; gap: 16px; margin-bottom: 24px;">
        
        <!-- Search Form -->
        <form method="GET" style="display: flex; gap: 8px; align-items: center;">
            <input type="text" name="search" value="<?= htmlspecialchars($search_query) ?>" 
                   placeholder="Search donor, PRC #, or registered chapter" 
                   style="width: 280px; padding: 9px 12px; border: 1px solid #cbd5e1; border-radius: 6px; font-size: 13px; outline: none; background: #fff;">
            <button type="submit" style="background: #2d3748; color: #fff; border: none; padding: 9px 18px; border-radius: 6px; font-size: 13px; font-weight: 700; cursor: pointer;">
                Search
            </button>
            <?php if ($search_query !== ''): ?>
                <a href="manage_donors.php" style="color: #64748b; font-size: 13px; text-decoration: none; font-weight: 600; margin-left: 4px;">Clear</a>
            <?php endif; ?>
        </form>

        <!-- Modal Trigger Buttons -->
        <div style="display: flex; gap: 10px;">
            <button onclick="document.getElementById('logDonationModal').style.display='flex'" 
                    style="background: #16a34a; color: #fff; border: none; padding: 10px 18px; border-radius: 6px; font-size: 13px; font-weight: 700; cursor: pointer;">
                + Log Donation
            </button>
            <button onclick="document.getElementById('registerDonorModal').style.display='flex'" 
                    style="background: #8b0000; color: #fff; border: none; padding: 10px 18px; border-radius: 6px; font-size: 13px; font-weight: 700; cursor: pointer;">
                + Register a Donor
            </button>
        </div>
    </div>

    <section class="donor-filter-section" aria-label="Filter donors">
        <div class="donor-filter-field">
            <label for="eligibilityFilter">Donor Eligibility Status</label>
            <select id="eligibilityFilter">
                <option value="all">All Donors</option>
                <option value="eligible">Eligible Donors</option>
                <option value="ineligible">Ineligible Donors</option>
            </select>
        </div>
        <div class="donor-filter-field">
            <label for="bloodTypeFilter">Blood Type</label>
            <select id="bloodTypeFilter">
                <option value="all">All Blood Types</option>
                <option value="A+">A+</option>
                <option value="A-">A-</option>
                <option value="B+">B+</option>
                <option value="B-">B-</option>
                <option value="AB+">AB+</option>
                <option value="AB-">AB-</option>
                <option value="O+">O+</option>
                <option value="O-">O-</option>
            </select>
        </div>
        <button type="button" id="resetDonorFilters" style="background:#f1f5f9; color:#334155; border:1px solid #cbd5e1; padding:9px 14px; border-radius:6px; font-size:13px; font-weight:700; cursor:pointer;">
            Reset Filters
        </button>
        <div class="donor-filter-count" aria-live="polite">
            Showing <strong id="filteredDonorCount"><?= count($donors) ?></strong> of <strong id="totalDonorCount"><?= count($donors) ?></strong> donors
        </div>
    </section>

    <!-- Donors Table -->
    <div class="donor-table-scroll" style="background: #fff; border: 1px solid #e2e8f0; border-radius: 8px; box-shadow: 0 1px 3px rgba(0,0,0,0.02);">
        <table style="width: 100%; border-collapse: collapse; text-align: left; font-size: 13px;">
            <thead>
                <tr style="background: #f8fafc; border-bottom: 2px solid #e2e8f0; color: #475569; font-size: 11px; font-weight: 800; text-transform: uppercase; letter-spacing: 0.5px;">
                    <th style="padding: 14px 16px;">FULL NAME</th>
                    <th style="padding: 14px 16px;">USERNAME</th>
                    <th style="padding: 14px 16px;">BLOOD TYPE</th>
                    <th style="padding: 14px 16px;">PRC #</th>
                    <th style="padding: 14px 16px;">REGISTERED CHAPTER</th>
                    <th style="padding: 14px 16px;">ELIGIBILITY</th>
                    <th style="padding: 14px 16px;">REGISTERED</th>
                    <th style="padding: 14px 16px;">ACTION</th>
                </tr>
            </thead>
            <tbody>
                <?php if (empty($donors)): ?>
                    <tr>
                        <td id="donorFilterEmptyState" colspan="8" style="padding: 32px 16px; text-align: center; color: #64748b; font-size: 14px; font-weight: 500;">
                            No donors registered yet.
                        </td>
                    </tr>
                <?php else: foreach ($donors as $d): 
                    $eligibility = bloodsync_get_donor_eligibility($pdo, $d['id'], $d['status'] ?? '');
                    $next_date = bloodsync_next_eligible_date($pdo, $d['id']);
                    $reg_date = bloodsync_format_date($d['created_at'] ?? null);
                    $is_registered_chapter = $chapter_id !== null && (string)$d['chapter_id'] === (string)$chapter_id;
                    $d['donation_history'] = $donation_history_by_donor[(int)$d['id']] ?? [];
                    $donor_payload = $d;
                ?>
                    <tr class="donor-record-row" data-eligibility="<?= $eligibility === 'Eligible' ? 'eligible' : 'ineligible' ?>" data-blood-type="<?= htmlspecialchars($d['blood_type'] ?? '', ENT_QUOTES, 'UTF-8') ?>" style="border-bottom: 1px solid #f1f5f9;">
                        <td style="padding: 12px 16px; font-weight: 700; color: #0f172a;">
                            <?= htmlspecialchars($d['full_name']) ?>
                        </td>
                        <td style="padding: 12px 16px; color: #475569;">
                            <?= !empty($d['username']) ? htmlspecialchars($d['username']) : '—' ?>
                        </td>
                        <td style="padding: 12px 16px; font-weight: 800; color: #8b0000;">
                            <?= htmlspecialchars($d['blood_type']) ?>
                        </td>
                        <td style="padding: 12px 16px; color: #334155; font-family: monospace; font-size: 12px;">
                            <?= htmlspecialchars($d['prc_blood_donor_number'] ?? '—') ?>
                        </td>
                        <td style="padding: 12px 16px; color: #475569;">
                            <?= htmlspecialchars($d['registered_chapter_name'] ?? 'Unknown Chapter') ?>
                        </td>
                        <td style="padding: 12px 16px;">
                            <?php if ($eligibility === 'Eligible'): ?>
                                <span style="background: #dcfce7; color: #166534; padding: 4px 10px; border-radius: 12px; font-size: 11px; font-weight: 700; display: inline-block;">
                                    Eligible Now
                                </span>
                            <?php elseif ($eligibility === 'Deferred'): ?>
                                <span style="background: #fee2e2; color: #991b1b; padding: 4px 10px; border-radius: 12px; font-size: 11px; font-weight: 700; display: inline-block;">
                                    Deferred
                                </span>
                            <?php else: ?>
                                <span style="background: #fef3c7; color: #92400e; padding: 4px 10px; border-radius: 12px; font-size: 11px; font-weight: 700; display: inline-block;">
                                    Eligible <?= htmlspecialchars($next_date ?: 'date unavailable') ?>
                                </span>
                            <?php endif; ?>
                        </td>
                        <td style="padding: 12px 16px; color: #64748b;">
                            <?= $reg_date ?>
                        </td>
                        <td style="padding: 12px 16px;">
                            <button type="button" onclick='bsShowDonorDetails(<?= json_encode($donor_payload, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP) ?>, <?= json_encode($eligibility) ?>, <?= json_encode($next_date) ?>, <?= $is_registered_chapter ? 'true' : 'false' ?>)' style="background:#334155; color:#fff; border:none; padding:6px 10px; border-radius:5px; font-size:11px; font-weight:700; cursor:pointer; white-space:nowrap;" data-donor='<?= json_encode($donor_payload, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP) ?>' data-eligibility='<?= htmlspecialchars($eligibility, ENT_QUOTES, 'UTF-8') ?>' data-nextdate='<?= htmlspecialchars($next_date ?: '', ENT_QUOTES, 'UTF-8') ?>'>
                                View Details
                            </button>
                        </td>
                    </tr>
                <?php endforeach; endif; ?>
                <?php if (!empty($donors)): ?>
                    <tr id="donorFilterEmptyState" hidden>
                        <td colspan="8" style="padding: 32px 16px; text-align: center; color: #64748b; font-size: 14px; font-weight: 500;">
                            No donors match the selected filters.
                        </td>
                    </tr>
                <?php endif; ?>
            </tbody>
        </table>
    </div>

</div>

<!-- Modal: Donor Details -->
<div id="donorDetailsModal" style="display:none; position:fixed; top:0; left:0; width:100%; height:100%; background:rgba(15,23,42,0.4); backdrop-filter:blur(2px); z-index:1000; align-items:center; justify-content:center;">
    <div style="background:#fff; border-radius:8px; width:95%; max-width:860px; max-height:90vh; overflow-y:auto; padding:24px; box-shadow:0 20px 25px -5px rgba(0,0,0,0.1); position:relative;">
        <div style="display:flex; justify-content:space-between; align-items:center; margin-bottom:18px; border-bottom:1px solid #e2e8f0; padding-bottom:12px;">
            <h3 id="donorDetailsTitle" style="margin:0; font-size:18px; font-weight:800; color:#0f172a;">Donor Details</h3>
            <button type="button" onclick="document.getElementById('donorDetailsModal').style.display='none'" style="background:none; border:none; font-size:20px; color:#64748b; cursor:pointer;">&times;</button>
        </div>
        <div id="donorDetailsContent" style="display:grid; grid-template-columns:repeat(auto-fit,minmax(220px,1fr)); gap:14px; font-size:13px;"></div>

        <div id="donorEditAction" style="margin-top:20px; display:none; justify-content:flex-end;">
            <button type="button" onclick="bsOpenDonorEdit()" style="background:#8b0000; color:#fff; border:none; padding:10px 18px; border-radius:6px; font-size:13px; font-weight:700; cursor:pointer;">Edit Donor Information</button>
        </div>
        <div id="donorPasswordManagementAction" style="margin-top:20px; display:none; justify-content:flex-end;">
            <button type="button" onclick="openDonorPasswordVerification()" style="background:#8b0000; color:#fff; border:none; padding:10px 18px; border-radius:6px; font-size:13px; font-weight:700; cursor:pointer;">
                View or Change Password
            </button>
        </div>
    </div>
</div>

<!-- Modal: Edit Donor Information -->
<div id="donorEditModal" style="display:none; position:fixed; inset:0; background:rgba(15,23,42,0.5); z-index:1200; align-items:center; justify-content:center; padding:20px; box-sizing:border-box;">
    <div style="background:#fff; border-radius:10px; width:100%; max-width:980px; max-height:90vh; overflow-y:auto; padding:24px; box-shadow:0 20px 25px -5px rgba(0,0,0,0.1);">
        <div style="display:flex; justify-content:space-between; align-items:center; margin-bottom:18px; border-bottom:1px solid #e2e8f0; padding-bottom:12px;">
            <h3 style="margin:0; font-size:18px; color:#0f172a;">Edit Donor Information</h3>
            <button type="button" onclick="document.getElementById('donorEditModal').style.display='none'" aria-label="Close edit donor form" style="background:none; border:none; font-size:22px; color:#64748b; cursor:pointer;">&times;</button>
        </div>
        <form method="POST" id="donorEditForm">
            <input type="hidden" name="action_update_donor_info" value="1">
            <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($donor_edit_csrf, ENT_QUOTES, 'UTF-8') ?>">
            <input type="hidden" name="donor_id" id="editDonorId">
            <div class="form-grid-3">
                <div class="form-group"><label>SURNAME *</label><input name="surname" id="editDonorSurname" maxlength="100" required></div>
                <div class="form-group"><label>FIRST NAME *</label><input name="first_name" id="editDonorFirstName" maxlength="100" required></div>
                <div class="form-group"><label>MIDDLE NAME</label><input name="middle_name" id="editDonorMiddleName" maxlength="100"></div>
            </div>
            <div class="form-grid-4">
                <div class="form-group"><label>BIRTHDATE</label><input type="date" name="birthdate" id="editDonorBirthdate"></div>
                <div class="form-group"><label>CIVIL STATUS</label><select name="civil_status" id="editDonorCivilStatus"><option value="">— Select —</option><option>Single</option><option>Married</option><option>Widowed</option><option>Separated</option><option>Divorced</option></select></div>
                <div class="form-group"><label>SEX</label><select name="sex" id="editDonorSex"><option value="">— Select —</option><option>Male</option><option>Female</option></select></div>
                <div class="form-group"><label>NATIONALITY</label><input name="nationality" id="editDonorNationality" maxlength="50"></div>
            </div>
            <div class="form-grid-4">
                <div class="form-group"><label>RELIGION</label><input name="religion" id="editDonorReligion" maxlength="50"></div>
                <div class="form-group"><label>EDUCATION</label><input name="education" id="editDonorEducation" maxlength="100"></div>
                <div class="form-group"><label>OCCUPATION</label><select name="occupation" id="editDonorOccupation"><option value="">— Select —</option><option>Student</option><option>Employed</option><option>Self-Employed</option><option>Unemployed</option><option>Retired</option><option>Government Employee</option><option>Private Employee</option><option>Others</option></select></div>
                <div class="form-group"><label>BLOOD TYPE *</label><select name="blood_type" id="editDonorBloodType" required><option>A+</option><option>A-</option><option>B+</option><option>B-</option><option>AB+</option><option>AB-</option><option>O+</option><option>O-</option></select></div>
            </div>
            <div class="form-grid-4">
                <div class="form-group"><label>CONTACT NUMBER</label><input name="contact_number" id="editDonorContact" maxlength="20"></div>
                <div class="form-group"><label>TELEPHONE NUMBER</label><input name="telephone_number" id="editDonorTelephone" maxlength="20"></div>
                <div class="form-group"><label>MOBILE NUMBER</label><input name="mobile_number" id="editDonorMobile" maxlength="20"></div>
                <div class="form-group"><label>EMAIL ADDRESS</label><input type="email" name="email" id="editDonorEmail" maxlength="150"></div>
            </div>
            <div class="form-grid-4">
                <div class="form-group"><label>NO. / STREET</label><input name="perm_no_street" id="editDonorStreet" maxlength="150"></div>
                <div class="form-group"><label>BARANGAY</label><input name="perm_brgy" id="editDonorBarangay" maxlength="100"></div>
                <div class="form-group"><label>MUNICIPALITY</label><input name="perm_town" id="editDonorTown" maxlength="100"></div>
                <div class="form-group"><label>PROVINCE</label><input name="perm_province" id="editDonorProvince" maxlength="100"></div>
            </div>
            <div class="form-grid-3">
                <div class="form-group"><label>ZIP CODE</label><input name="perm_zip" id="editDonorZip" maxlength="10"></div>
                <div class="form-group"><label>OFFICE ADDRESS</label><input name="office_address" id="editDonorOffice" maxlength="255"></div>
                <div class="form-group"><label>ID TYPE</label><select name="id_type" id="editDonorIdType"><option value="">— None —</option><option value="School">School</option><option value="Company">Company</option><option value="PRC">PRC</option><option value="Drivers License">Driver's License</option><option value="SSS/GSIS/BIR">SSS/GSIS/BIR</option><option value="Others">Others</option></select></div>
            </div>
            <div class="form-grid-2">
                <div class="form-group"><label>ID NUMBER</label><input name="id_number" id="editDonorIdNumber" maxlength="100"></div>
            </div>
            <div style="display:flex; justify-content:flex-end; gap:10px; margin-top:18px;">
                <button type="button" onclick="document.getElementById('donorEditModal').style.display='none'" style="background:#f1f5f9; color:#475569; border:0; padding:10px 16px; border-radius:6px; font-weight:700; cursor:pointer;">Cancel</button>
                <button type="submit" style="background:#8b0000; color:#fff; border:0; padding:10px 18px; border-radius:6px; font-weight:700; cursor:pointer;">Save Donor Information</button>
            </div>
        </form>
    </div>
</div>

<!-- Modal: Password Verification & Management -->
<div id="donorPasswordVerificationModal" style="display:none; position:fixed; top:0; left:0; width:100%; height:100%; background:rgba(15,23,42,0.4); backdrop-filter:blur(2px); z-index:1100; align-items:center; justify-content:center;">
    <div style="background:#fff; border-radius:8px; width:95%; max-width:520px; padding:24px; box-shadow:0 20px 25px -5px rgba(0,0,0,0.1); position:relative;">
        <div style="display:flex; justify-content:space-between; align-items:center; margin-bottom:18px; border-bottom:1px solid #e2e8f0; padding-bottom:12px;">
            <h3 style="margin:0; font-size:18px; font-weight:800; color:#0f172a;">Password Management</h3>
            <button type="button" onclick="closeDonorPasswordVerification()" style="background:none; border:none; font-size:20px; color:#64748b; cursor:pointer;">&times;</button>
        </div>

        <form id="donorPasswordManagementForm" method="POST" style="display:<?= $red_cross_verified ? 'flex' : 'none' ?>; flex-direction:column; gap:16px;">
                <input type="hidden" name="action_update_donor_password" value="1">
                <input type="hidden" name="donor_id" id="donorPasswordId" value="<?= $red_cross_verified ? (int)$verified_donor_id : '' ?>">
                <div role="status" aria-live="polite" style="background:#f0fdf4; border-left:4px solid #16a34a; color:#166534; padding:12px 14px; border-radius:6px; font-size:13px; font-weight:600;">
                    ✓ Red Cross verification succeeded.
                </div>
                <div style="display:flex; flex-direction:column; gap:12px;">
                    <div style="background:#f8fafc; border:1px solid #e2e8f0; border-radius:6px; padding:10px 12px; color:#475569; font-size:13px;">
                        Donor passwords are securely hashed and cannot be viewed. Set a new password below to reset it.
                    </div>
                    <div>
                <label style="display:block; margin-bottom:6px; font-size:10px; font-weight:800; letter-spacing:0.5px; color:#64748b; text-transform:uppercase;">New Password</label>
                <input type="password" name="new_password" id="donorPasswordInput" required placeholder="Enter new password" style="width:100%; padding:10px 12px; border:1px solid #cbd5e1; border-radius:6px; font-size:14px; box-sizing:border-box;">
                    </div>
            <div>
                <label style="display:block; margin-bottom:6px; font-size:10px; font-weight:800; letter-spacing:0.5px; color:#64748b; text-transform:uppercase;">Confirm Password</label>
                <input type="password" name="confirm_password" id="donorPasswordConfirm" required placeholder="Confirm new password" style="width:100%; padding:10px 12px; border:1px solid #cbd5e1; border-radius:6px; font-size:14px; box-sizing:border-box;">
            </div>
                </div>
        <div style="display:flex; justify-content:flex-end; gap:10px; flex-wrap:wrap;">
            <button type="button" onclick="closeDonorPasswordVerification()" style="background:#f1f5f9; color:#475569; border:none; padding:9px 16px; border-radius:6px; font-weight:700; cursor:pointer;">Cancel</button>
            <button type="submit" style="background:#8b0000; color:#fff; border:none; padding:9px 16px; border-radius:6px; font-weight:700; cursor:pointer;">Save Password</button>
        </div>
            </form>
        <form id="donorPasswordVerificationForm" method="POST" style="display:<?= $red_cross_verified ? 'none' : 'flex' ?>; flex-direction:column; gap:16px;">
                <input type="hidden" name="action" value="verify_red_cross_access">
                <input type="hidden" name="donor_id" id="donorVerificationId" value="<?= $verification_attempted ? (int)($_POST['donor_id'] ?? 0) : '' ?>">
                <?php if ($verification_error): ?>
                    <div role="alert" style="background:#fef2f2; border-left:4px solid #dc2626; color:#b91c1c; padding:12px 14px; border-radius:6px; font-size:13px; font-weight:600;">
                        ⚠ <?= htmlspecialchars($verification_error) ?>
                    </div>
                <?php endif; ?>
                <div style="background:#fff7ed; border-left:4px solid #f59e0b; color:#9a5b00; padding:12px 14px; border-radius:6px; font-size:13px; line-height:1.5;">
                    Enter your Red Cross account password to continue. Verification is required for every password-management attempt.
                </div>
                <div>
                    <label style="display:block; margin-bottom:6px; font-size:10px; font-weight:800; letter-spacing:0.5px; color:#7c2d12; text-transform:uppercase;">Red Cross Password</label>
                    <input type="password" name="red_cross_password" id="redCrossPasswordInput" placeholder="Enter Red Cross password" required style="width:100%; padding:10px 12px; border:1px solid #fdba74; border-radius:6px; font-size:14px; box-sizing:border-box;">
                </div>
                <div style="display:flex; justify-content:flex-end; gap:10px; flex-wrap:wrap;">
                    <button type="button" onclick="closeDonorPasswordVerification()" style="background:#f1f5f9; color:#475569; border:none; padding:9px 16px; border-radius:6px; font-weight:700; cursor:pointer;">Cancel</button>
                    <button type="submit" style="background:#c2410c; color:#fff; border:none; padding:9px 16px; border-radius:6px; font-weight:700; cursor:pointer;">Verify</button>
                </div>
            </form>
    </div>
</div>

<script>
function applyDonorFilters() {
    var eligibilityFilter = document.getElementById('eligibilityFilter').value;
    var bloodTypeFilter = document.getElementById('bloodTypeFilter').value;
    var donorRows = Array.from(document.querySelectorAll('.donor-record-row'));
    var visibleCount = 0;

    donorRows.forEach(function (row) {
        var matchesEligibility = eligibilityFilter === 'all' || row.dataset.eligibility === eligibilityFilter;
        var matchesBloodType = bloodTypeFilter === 'all' || row.dataset.bloodType === bloodTypeFilter;
        var isVisible = matchesEligibility && matchesBloodType;
        row.hidden = !isVisible;
        if (isVisible) {
            visibleCount++;
        }
    });

    document.getElementById('filteredDonorCount').textContent = visibleCount;
    var emptyState = document.getElementById('donorFilterEmptyState');
    if (emptyState) {
        emptyState.hidden = visibleCount > 0;
        if (donorRows.length > 0) {
            emptyState.querySelector('td').textContent = 'No donors match the selected filters.';
        }
    }
}

document.getElementById('eligibilityFilter').addEventListener('change', applyDonorFilters);
document.getElementById('bloodTypeFilter').addEventListener('change', applyDonorFilters);
document.getElementById('resetDonorFilters').addEventListener('click', function () {
    document.getElementById('eligibilityFilter').value = 'all';
    document.getElementById('bloodTypeFilter').value = 'all';
    applyDonorFilters();
});
applyDonorFilters();

window.redCrossVerified = <?php echo $red_cross_verified ? 'true' : 'false'; ?>;
function openDonorPasswordVerification() {
    var modal = document.getElementById('donorPasswordVerificationModal');
    if (!modal) return;
    document.getElementById('donorPasswordManagementForm').style.display = 'none';
    document.getElementById('donorPasswordVerificationForm').style.display = 'flex';
    document.getElementById('redCrossPasswordInput').value = '';
    document.getElementById('donorVerificationId').value = document.getElementById('donorPasswordId').value;
    modal.style.display = 'flex';
    var input = document.getElementById('redCrossPasswordInput');
    if (input) {
        input.focus();
    }
}
function closeDonorPasswordVerification() {
    var modal = document.getElementById('donorPasswordVerificationModal');
    if (modal) {
        modal.style.display = 'none';
    }
    document.getElementById('donorPasswordManagementForm').style.display = 'none';
    document.getElementById('donorPasswordVerificationForm').style.display = 'flex';
}
var bsCurrentDonorForEdit = null;
function bsOpenDonorEdit() {
    if (!bsCurrentDonorForEdit) {
        return;
    }
    var donor = bsCurrentDonorForEdit;
    var values = {
        editDonorId: donor.id,
        editDonorSurname: donor.surname,
        editDonorFirstName: donor.first_name,
        editDonorMiddleName: donor.middle_name,
        editDonorBirthdate: donor.birthdate,
        editDonorCivilStatus: donor.civil_status,
        editDonorSex: donor.sex,
        editDonorNationality: donor.nationality,
        editDonorReligion: donor.religion,
        editDonorEducation: donor.education,
        editDonorOccupation: donor.occupation,
        editDonorBloodType: donor.blood_type,
        editDonorContact: donor.contact_number,
        editDonorTelephone: donor.telephone_number,
        editDonorMobile: donor.mobile_number,
        editDonorEmail: donor.email || donor.email_address,
        editDonorStreet: donor.perm_no_street || donor.no_street,
        editDonorBarangay: donor.perm_brgy || donor.barangay,
        editDonorTown: donor.perm_town || donor.town_municipality,
        editDonorProvince: donor.perm_province || donor.province_city,
        editDonorZip: donor.perm_zip || donor.zip_code,
        editDonorOffice: donor.office_address,
        editDonorIdType: donor.id_type,
        editDonorIdNumber: donor.id_number
    };
    Object.keys(values).forEach(function (elementId) {
        var element = document.getElementById(elementId);
        if (element) {
            element.value = values[elementId] || '';
        }
    });
    document.getElementById('donorDetailsModal').style.display = 'none';
    document.getElementById('donorEditModal').style.display = 'flex';
}
function bsShowDonorDetails(donor, eligibility, nextDate, canManageDonor) {
    var fields = [
        ['Registered Chapter', donor.registered_chapter_name],
        ['Full Name', donor.full_name],
        ['Username', donor.username],
        ['Surname', donor.surname],
        ['First Name', donor.first_name],
        ['Middle Name', donor.middle_name],
        ['Birthdate', window.bloodsyncFormatDate(donor.birthdate)],
        ['Age', donor.age],
        ['Civil Status', donor.civil_status],
        ['Sex', donor.sex],
        ['Nationality', donor.nationality],
        ['Religion', donor.religion],
        ['Education', donor.education],
        ['Occupation', donor.occupation],
        ['Contact Number', donor.contact_number],
        ['Telephone Number', donor.telephone_number],
        ['Mobile Number', donor.mobile_number],
        ['Email Address', donor.email || donor.email_address],
        ['No. / Street', donor.perm_no_street || donor.no_street],
        ['Barangay', donor.perm_brgy || donor.barangay],
        ['Town / Municipality', donor.perm_town || donor.town_municipality],
        ['Province / City', donor.perm_province || donor.province_city],
        ['ZIP Code', donor.perm_zip || donor.zip_code],
        ['Office Address', donor.office_address],
        ['ID Type', donor.id_type],
        ['ID Number', donor.id_number],
        ['PRC Donor Number', donor.prc_blood_donor_number],
        ['Blood Type', donor.blood_type],
        ['Eligibility', eligibility === 'Ineligible' && nextDate ? 'Eligible ' + nextDate : eligibility],
        ['Registered', window.bloodsyncFormatDate(donor.created_at, true)]
    ];
    var content = document.getElementById('donorDetailsContent');
    document.getElementById('donorDetailsTitle').textContent = donor.full_name || 'Donor Details';
    document.getElementById('donorPasswordManagementAction').style.display = canManageDonor ? 'flex' : 'none';
    document.getElementById('donorEditAction').style.display = canManageDonor ? 'flex' : 'none';
    bsCurrentDonorForEdit = canManageDonor ? donor : null;
    var donorPasswordInput = document.getElementById('donorPasswordId');
    if (donorPasswordInput) {
        donorPasswordInput.value = donor.id;
    }
    closeDonorPasswordVerification();
    var detailsHtml = fields.map(function (field) {
        var value = field[1] === null || field[1] === undefined || field[1] === '' ? '—' : String(field[1]);
        return '<div style="border-bottom:1px solid #f1f5f9; padding-bottom:8px;"><span style="display:block; color:#64748b; font-size:10px; font-weight:700; text-transform:uppercase; margin-bottom:3px;">' + bsEscapeHtml(field[0]) + '</span><strong style="color:#0f172a;">' + bsEscapeHtml(value) + '</strong></div>';
    }).join('');

    var history = donor.donation_history || [];
    var historyRows = history.map(function (donation) {
        return '<tr style="border-bottom:1px solid #f1f5f9;">' +
            '<td style="padding:8px 10px;">' + bsEscapeHtml(window.bloodsyncFormatDate(donation.donation_date)) + '</td>' +
            '<td style="padding:8px 10px; font-weight:700;">' + bsEscapeHtml(donation.blood_type || '—') + '</td>' +
            '<td style="padding:8px 10px;">' + bsEscapeHtml(donation.component || 'Whole Blood') + '</td>' +
            '<td style="padding:8px 10px;">' + bsEscapeHtml(String(donation.units || 0)) + '</td>' +
            '<td style="padding:8px 10px; font-family:monospace; font-size:11px;">' + bsEscapeHtml(donation.blood_unit_serial_number || '—') + '</td>' +
            '<td style="padding:8px 10px;">' + bsEscapeHtml(donation.approval_status || 'Approved') + '</td>' +
            '</tr>';
    }).join('');
    var historyHtml = '<div style="grid-column:1/-1; margin-top:8px; border-top:1px solid #e2e8f0; padding-top:14px;">' +
        '<h4 style="margin:0 0 10px; color:#0f172a; font-size:14px;">Donation History</h4>' +
        (historyRows ? '<div style="overflow-x:auto;"><table style="width:100%; border-collapse:collapse; text-align:left; font-size:12px;"><thead><tr style="background:#f8fafc; color:#475569; text-transform:uppercase; font-size:10px;"><th style="padding:8px 10px;">Date</th><th style="padding:8px 10px;">Blood Type</th><th style="padding:8px 10px;">Component</th><th style="padding:8px 10px;">Units</th><th style="padding:8px 10px;">Serial Number(s)</th><th style="padding:8px 10px;">Approval Status</th></tr></thead><tbody>' + historyRows + '</tbody></table></div>' : '<p style="margin:0; color:#64748b;">No donations recorded yet.</p>') +
        '</div>';
    content.innerHTML = detailsHtml + historyHtml;
    var donorPasswordId = document.getElementById('donorPasswordId');
    if (donorPasswordId) {
        donorPasswordId.value = donor.id;
    }
    var donorVerificationId = document.getElementById('donorVerificationId');
    if (donorVerificationId) {
        donorVerificationId.value = donor.id;
    }
    document.getElementById('donorDetailsModal').style.display = 'flex';
}

function bsEscapeHtml(value) {
    return String(value).replace(/[&<>"']/g, function (character) {
        return {'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;','\'':'&#39;'}[character];
    });
}
<?php if ($show_password_management): ?>
document.getElementById('donorPasswordVerificationModal').style.display = 'flex';
<?php endif; ?>
</script>

<!-- Modal: Register Donor -->
<div id="registerDonorModal" style="display: none; position: fixed; top: 0; left: 0; width: 100%; height: 100%; background: rgba(15,23,42,0.4); backdrop-filter: blur(2px); z-index: 1000; align-items: center; justify-content: center;">
    <div style="background: #fff; border-radius: 8px; width: 95%; max-width: 960px; max-height: 90vh; overflow-y: auto; padding: 24px; box-shadow: 0 20px 25px -5px rgba(0,0,0,0.1); position: relative;">
        
        <div style="display: flex; justify-content: space-between; align-items: center; margin-bottom: 12px; border-bottom: 1px solid #e2e8f0; padding-bottom: 12px;">
            <h3 style="margin: 0; font-size: 18px; font-weight: 800; color: #0f172a;">Register New Donor</h3>
            <button onclick="document.getElementById('registerDonorModal').style.display='none'" style="background: none; border: none; font-size: 20px; color: #64748b; cursor: pointer;">&times;</button>
        </div>

        <form method="POST">
            <input type="hidden" name="action_add_donor" value="1">

            <!-- ACCOUNT CREDENTIALS -->
            <div class="modal-section-title">ACCOUNT CREDENTIALS</div>
            <div class="form-grid-2">
                <div class="form-group">
                    <label>USERNAME</label>
                    <input type="text" name="username" required>
                </div>
                <div class="form-group">
                    <label>PASSWORD</label>
                    <input type="password" name="password" minlength="6" required>
                </div>
            </div>

            <!-- PERSONAL DATA -->
            <div class="modal-section-title">PERSONAL DATA</div>
            <div class="form-grid-3">
                <div class="form-group"><label>SURNAME</label><input type="text" name="surname" required></div>
                <div class="form-group"><label>FIRST NAME</label><input type="text" name="first_name" required></div>
                <div class="form-group"><label>MIDDLE NAME</label><input type="text" name="middle_name"></div>
            </div>
            <div class="form-grid-4">
                <div class="form-group"><label>BIRTHDATE</label><input type="date" lang="en-US" name="birthdate"></div>
                <div class="form-group">
                    <label>CIVIL STATUS</label>
                    <select name="civil_status">
                        <option value="">— Select —</option>
                        <option value="Single">Single</option>
                        <option value="Married">Married</option>
                        <option value="Widowed">Widowed</option>
                        <option value="Separated">Separated</option>
                    </select>
                </div>
                <div class="form-group">
                    <label>SEX</label>
                    <select name="sex">
                        <option value="">— Select —</option>
                        <option value="Male">Male</option>
                        <option value="Female">Female</option>
                    </select>
                </div>
                <div class="form-group"><label>NATIONALITY</label><input type="text" name="nationality"></div>
            </div>
            <div class="form-grid-3">
                <div class="form-group">
                    <label>RELIGION</label>
                    <select name="religion">
                        <option value="">— Select —</option>
                        <option value="Roman Catholic">Roman Catholic</option>
                        <option value="Iglesia ni Cristo">Iglesia ni Cristo</option>
                        <option value="Protestant">Protestant</option>
                        <option value="Islam">Islam</option>
                        <option value="Buddhism">Buddhism</option>
                        <option value="Hinduism">Hinduism</option>
                        <option value="Other">Other</option>
                        <option value="Prefer not to say">Prefer not to say</option>
                    </select>
                </div>
                <div class="form-group">
                    <label>EDUCATION</label>
                    <select name="education">
                        <option value="">— Select —</option>
                        <option value="No formal education">No formal education</option>
                        <option value="Elementary">Elementary</option>
                        <option value="Junior High School">Junior High School</option>
                        <option value="Senior High School">Senior High School</option>
                        <option value="Vocational / Technical">Vocational / Technical</option>
                        <option value="College">College</option>
                        <option value="Graduate Studies">Graduate Studies</option>
                        <option value="Postgraduate">Postgraduate</option>
                        <option value="Prefer not to say">Prefer not to say</option>
                    </select>
                </div>
                <div class="form-group">
                    <label>OCCUPATION</label>
                    <select name="occupation">
                        <option value="">— Select —</option>
                        <option value="Employed">Employed</option>
                        <option value="Self-Employed">Self-Employed</option>
                        <option value="Student">Student</option>
                        <option value="Unemployed">Unemployed</option>
                    </select>
                </div>
            </div>

            <!-- CONTACT INFORMATION -->
            <div class="modal-section-title">CONTACT INFORMATION</div>
            <div class="form-grid-4">
                <div class="form-group"><label>CONTACT NUMBER</label><input type="text" name="contact_number"></div>
                <div class="form-group"><label>TELEPHONE NUMBER</label><input type="text" name="telephone_number"></div>
                <div class="form-group"><label>MOBILE NUMBER</label><input type="text" name="mobile_number"></div>
                <div class="form-group"><label>EMAIL ADDRESS</label><input type="email" name="email_address"></div>
            </div>

            <!-- PERMANENT ADDRESS -->
            <div class="modal-section-title">PERMANENT ADDRESS</div>
            <div class="form-grid-6">
                <div class="form-group"><label>NO. / STREET</label><input type="text" name="no_street" <?php if (!$is_guimaras_chapter): ?>list="previousStreetAddresses"<?php endif; ?>><datalist id="previousStreetAddresses"><?php foreach ($address_suggestions['street'] as $address): ?><option value="<?php echo htmlspecialchars($address); ?>"><?php endforeach; ?></datalist></div>
                <?php if ($is_guimaras_chapter): ?>
                <div class="form-group"><label>PROVINCE / CITY</label><select name="province_city" id="provinceSelect" required><option value="Guimaras">Guimaras</option><option value="Other">Other Philippine Provinces</option></select></div>
                <div class="form-group" id="otherProvinceGroup" style="display:none;"><label>PROVINCE NAME</label><input type="text" name="other_province" id="otherProvince" maxlength="100" disabled></div>
                <div class="form-group" id="guimarasMunicipalityGroup"><label>MUNICIPALITY</label><select name="town_municipality" id="municipalitySelect" required><option value="">— Select Municipality —</option><?php foreach (array_keys($guimaras_barangays) as $municipality): ?><option value="<?php echo htmlspecialchars($municipality); ?>"><?php echo htmlspecialchars($municipality); ?></option><?php endforeach; ?></select></div>
                <div class="form-group" id="guimarasBarangayGroup"><label>BARANGAY</label><select name="barangay" id="barangaySelect" required disabled><option value="">— Select Municipality First —</option></select></div>
                <div class="form-group" id="otherMunicipalityGroup" style="display:none;"><label>MUNICIPALITY</label><input type="text" name="town_municipality" id="otherMunicipality" maxlength="100" disabled></div>
                <div class="form-group" id="otherBarangayGroup" style="display:none;"><label>BARANGAY</label><input type="text" name="barangay" id="otherBarangay" maxlength="100" disabled></div>
                <?php else: ?>
                <div class="form-group"><label>PROVINCE / CITY</label><input type="text" name="province_city" maxlength="100" list="previousProvinceAddresses" required><datalist id="previousProvinceAddresses"><?php foreach ($address_suggestions['province'] as $address): ?><option value="<?php echo htmlspecialchars($address); ?>"><?php endforeach; ?></datalist></div>
                <div class="form-group"><label>MUNICIPALITY</label><input type="text" name="town_municipality" maxlength="100" list="previousMunicipalityAddresses" required><datalist id="previousMunicipalityAddresses"><?php foreach ($address_suggestions['municipality'] as $address): ?><option value="<?php echo htmlspecialchars($address); ?>"><?php endforeach; ?></datalist></div>
                <div class="form-group"><label>BARANGAY</label><input type="text" name="barangay" maxlength="100" list="previousBarangayAddresses" required><datalist id="previousBarangayAddresses"><?php foreach ($address_suggestions['barangay'] as $address): ?><option value="<?php echo htmlspecialchars($address); ?>"><?php endforeach; ?></datalist></div>
                <?php endif; ?>
                <div class="form-group"><label>ZIP CODE</label><input type="text" name="zip_code"></div>
                <div class="form-group"><label>OFFICE ADDRESS (IF APPLICABLE)</label><input type="text" name="office_address" <?php if (!$is_guimaras_chapter): ?>list="previousOfficeAddresses"<?php endif; ?>><datalist id="previousOfficeAddresses"><?php foreach ($address_suggestions['office'] as $address): ?><option value="<?php echo htmlspecialchars($address); ?>"><?php endforeach; ?></datalist></div>
            </div>

            <!-- IDENTIFICATION & BLOOD INFO -->
            <div class="modal-section-title">IDENTIFICATION & BLOOD INFO</div>
            <div class="form-grid-4" style="align-items: flex-end;">
                <div class="form-group">
                    <label>ID TYPE (OPTIONAL)</label>
                    <select name="id_type">
                        <option value="">— None —</option>
                        <option value="Driver License">Driver's License</option>
                        <option value="Passport">Passport</option>
                        <option value="SSS">SSS</option>
                        <option value="UMID">UMID</option>
                        <option value="PhilHealth">PhilHealth</option>
                    </select>
                </div>
                <div class="form-group"><label>ID NUMBER (OPTIONAL)</label><input type="text" name="id_number"></div>
                <div class="form-group"><label>PRC BLOOD DONOR NUMBER</label><input type="text" value="Generated automatically" readonly></div>
                <div class="form-group">
                    <label>BLOOD TYPE</label>
                    <select name="blood_type">
                        <option value="A+">A+</option><option value="A-">A-</option>
                        <option value="B+">B+</option><option value="B-">B-</option>
                        <option value="AB+">AB+</option><option value="AB-">AB-</option>
                        <option value="O+">O+</option><option value="O-">O-</option>
                    </select>
                </div>
            </div>

            <div style="display: flex; gap: 8px; justify-content: flex-end; margin-top: 20px;">
                <button type="button" onclick="document.getElementById('registerDonorModal').style.display='none'" style="background: #f1f5f9; color: #475569; border: none; padding: 10px 18px; border-radius: 6px; font-weight: 600; cursor: pointer;">Cancel</button>
                <button type="submit" style="background: #2d3748; color: #fff; border: none; padding: 10px 24px; border-radius: 6px; font-weight: 700; cursor: pointer;">Register</button>
            </div>
        </form>
    </div>
</div>

<!-- Modal: Log Donation -->
<div id="logDonationModal" style="display: none; position: fixed; top: 0; left: 0; width: 100%; height: 100%; background: rgba(15,23,42,0.4); backdrop-filter: blur(2px); z-index: 1000; align-items: center; justify-content: center;">
    <div style="background: #fff; border-radius: 8px; width: 100%; max-width: 480px; padding: 24px; box-shadow: 0 20px 25px -5px rgba(0,0,0,0.1); position: relative;">
        <div style="display: flex; justify-content: space-between; align-items: center; margin-bottom: 18px; border-bottom: 1px solid #f1f5f9; padding-bottom: 12px;">
            <h3 style="margin: 0; font-size: 16px; font-weight: 800; color: #0f172a;">Log Donation Intake</h3>
            <button onclick="document.getElementById('logDonationModal').style.display='none'" style="background: none; border: none; font-size: 18px; color: #64748b; cursor: pointer;">&times;</button>
        </div>
        <form method="POST">
            <input type="hidden" name="action_log_donation" value="1">
            <div style="margin-bottom: 14px;">
                <label style="display: block; font-size: 11px; font-weight: 700; color: #64748b; text-transform: uppercase; margin-bottom: 4px;">Select Donor *</label>
                <div style="display:flex; gap:6px; margin-bottom:6px;">
                    <input type="search" id="donorSearchInput" placeholder="Search name, PRC number, or chapter" onkeydown="if(event.key === 'Enter'){event.preventDefault(); filterDonationDonors();}" style="flex:1; padding:8px; border:1px solid #cbd5e1; border-radius:6px; font-size:12px; box-sizing:border-box;">
                    <button type="button" onclick="filterDonationDonors(); return false;" style="background:#334155; color:#fff; border:none; padding:8px 12px; border-radius:6px; font-size:12px; font-weight:700; cursor:pointer;">Search</button>
                </div>
                <div id="donorSearchResult" style="display:none; margin-bottom:6px; color:#64748b; font-size:11px;"></div>
                <select name="donor_id" id="donationDonorSelect" required style="width: 100%; padding: 8px; border: 1px solid #cbd5e1; border-radius: 6px;">
                    <option value="">-- Choose Donor --</option>
                    <?php foreach ($donors as $d):
                        $donor_eligibility = bloodsync_get_donor_eligibility($pdo, $d['id'], $d['status'] ?? '');
                        if ($donor_eligibility !== 'Eligible') {
                            continue;
                        }
                        $donor_label = htmlspecialchars($d['full_name']) . ' (' . htmlspecialchars($d['registered_chapter_name'] ?? 'Unknown Chapter') . ' | PRC: ' . htmlspecialchars($d['prc_blood_donor_number'] ?? '—') . ' - ' . htmlspecialchars($d['blood_type']) . ')';
                    ?>
                        <option value="<?= (int)$d['id'] ?>" data-search="<?= htmlspecialchars(strtolower($d['full_name'] . ' ' . ($d['prc_blood_donor_number'] ?? '') . ' ' . ($d['registered_chapter_name'] ?? '')), ENT_QUOTES) ?>" data-name="<?= htmlspecialchars($d['full_name'], ENT_QUOTES) ?>" data-prc="<?= htmlspecialchars($d['prc_blood_donor_number'] ?? '—', ENT_QUOTES) ?>" data-blood-type="<?= htmlspecialchars($d['blood_type'], ENT_QUOTES) ?>" data-chapter="<?= htmlspecialchars($d['registered_chapter_name'] ?? 'Unknown Chapter', ENT_QUOTES) ?>"><?= $donor_label ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div style="margin-bottom: 18px;">
                <label style="display: block; font-size: 11px; font-weight: 700; color: #64748b; text-transform: uppercase; margin-bottom: 4px;">Blood Type Collected *</label>
                <select name="blood_type" required style="width: 100%; padding: 8px; border: 1px solid #cbd5e1; border-radius: 6px;">
                    <option value="A+">A+</option><option value="A-">A-</option>
                    <option value="B+">B+</option><option value="B-">B-</option>
                    <option value="AB+">AB+</option><option value="AB-">AB-</option>
                    <option value="O+">O+</option><option value="O-">O-</option>
                </select>
            </div>
            <div style="margin-bottom: 18px;">
                <label style="display: block; font-size: 11px; font-weight: 700; color: #64748b; text-transform: uppercase; margin-bottom: 4px;">Blood Component *</label>
                <select name="component" required style="width: 100%; padding: 8px; border: 1px solid #cbd5e1; border-radius: 6px;">
                    <?php foreach (bloodsync_request_components() as $component_option): ?>
                        <option value="<?= htmlspecialchars($component_option, ENT_QUOTES, 'UTF-8') ?>"><?= htmlspecialchars($component_option) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div style="margin-bottom: 18px;">
                <label for="donationCollectionDate" style="display: block; font-size: 11px; font-weight: 700; color: #64748b; text-transform: uppercase; margin-bottom: 4px;">Collection Date *</label>
                <input type="date" id="donationCollectionDate" name="collection_date" lang="en-US" max="<?= bloodsync_manila_today() ?>" value="<?= bloodsync_manila_today() ?>" required style="width: 100%; padding: 8px; border: 1px solid #cbd5e1; border-radius: 6px; box-sizing: border-box;">
            </div>
            <div style="margin-bottom: 18px;">
                <label for="unitsDonated" style="display: block; font-size: 11px; font-weight: 700; color: #64748b; text-transform: uppercase; margin-bottom: 4px;">Units Donated *</label>
                <input type="number" id="unitsDonated" name="units_donated" min="1" max="10" value="1" required style="width: 100%; padding: 8px; border: 1px solid #cbd5e1; border-radius: 6px; box-sizing: border-box;">
                <small style="display:block; margin-top:4px; color:#64748b;">Each unit receives its own unique serial number.</small>
            </div>
            <div style="display: flex; gap: 8px; justify-content: flex-end;">
                <button type="button" onclick="document.getElementById('logDonationModal').style.display='none'" style="background: #f1f5f9; color: #475569; border: none; padding: 8px 14px; border-radius: 6px; font-weight: 600; cursor: pointer;">Cancel</button>
                <button type="submit" style="background: #16a34a; color: #fff; border: none; padding: 8px 16px; border-radius: 6px; font-weight: 700; cursor: pointer;">Record Donation</button>
            </div>
        </form>
    </div>
</div>

<script>
<?php if ($is_guimaras_chapter): ?>
const guimarasBarangays = <?php echo json_encode($guimaras_barangays, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP); ?>;
const provinceSelect = document.getElementById('provinceSelect');
const municipalitySelect = document.getElementById('municipalitySelect');
const barangaySelect = document.getElementById('barangaySelect');
const otherProvince = document.getElementById('otherProvince');
const otherMunicipality = document.getElementById('otherMunicipality');
const otherBarangay = document.getElementById('otherBarangay');

function filterDonationDonors() {
    const searchTerm = document.getElementById('donorSearchInput').value.trim().toLowerCase();
    const donorSelect = document.getElementById('donationDonorSelect');
    const result = document.getElementById('donorSearchResult');
    result.innerHTML = '';
    result.style.display = searchTerm === '' ? 'none' : 'block';
    if (searchTerm === '') {
        donorSelect.value = '';
        return;
    }

    let matchingDonors = [];
    Array.from(donorSelect.options).forEach(function (option, index) {
        if (index === 0) {
            option.hidden = false;
            option.style.display = '';
            return;
        }
        const matches = searchTerm === '' || (option.dataset.search || '').includes(searchTerm);
        option.hidden = !matches;
        option.style.display = matches ? '' : 'none';
        if (matches) {
            matchingDonors.push(option);
        }
    });
    donorSelect.value = '';

    if (matchingDonors.length === 0) {
        result.textContent = 'No donor found.';
        return;
    }

    const resultLabel = document.createElement('div');
    resultLabel.textContent = matchingDonors.length + ' donor(s) found. Select a donor:';
    resultLabel.style.marginBottom = '5px';
    result.appendChild(resultLabel);

    matchingDonors.forEach(function (option) {
        const donorButton = document.createElement('button');
        donorButton.type = 'button';
        donorButton.disabled = option.disabled;
        donorButton.textContent = option.dataset.name + ' | ' + option.dataset.chapter + ' | PRC: ' + option.dataset.prc + ' | Blood Type: ' + option.dataset.bloodType + (option.disabled ? ' | Not eligible' : ' | Select');
        donorButton.style.cssText = 'display:block; width:100%; margin-bottom:4px; padding:8px 10px; text-align:left; border:1px solid #cbd5e1; border-radius:5px; background:' + (option.disabled ? '#f1f5f9' : '#fff') + '; color:' + (option.disabled ? '#94a3b8' : '#334155') + '; font-size:11px; cursor:' + (option.disabled ? 'not-allowed' : 'pointer') + ';';
        donorButton.addEventListener('click', function () {
            selectDonationDonor(option.value, option.dataset.name);
        });
        result.appendChild(donorButton);
    });
}

function selectDonationDonor(donorId, donorName) {
    document.getElementById('donationDonorSelect').value = donorId;
    const result = document.getElementById('donorSearchResult');
    result.textContent = donorName + ' selected. Click Record Donation to continue.';
}

function setAddressMode() {
    const isOther = provinceSelect.value === 'Other';
    document.getElementById('otherProvinceGroup').style.display = isOther ? 'block' : 'none';
    document.getElementById('otherMunicipalityGroup').style.display = isOther ? 'block' : 'none';
    document.getElementById('otherBarangayGroup').style.display = isOther ? 'block' : 'none';
    document.getElementById('guimarasMunicipalityGroup').style.display = isOther ? 'none' : 'block';
    document.getElementById('guimarasBarangayGroup').style.display = isOther ? 'none' : 'block';

    otherProvince.disabled = !isOther;
    otherProvince.required = isOther;
    otherMunicipality.disabled = !isOther;
    otherMunicipality.required = isOther;
    otherBarangay.disabled = !isOther;
    otherBarangay.required = isOther;
    municipalitySelect.disabled = isOther;
    municipalitySelect.required = !isOther;
    barangaySelect.disabled = isOther || !municipalitySelect.value;
    barangaySelect.required = !isOther;
}

municipalitySelect.addEventListener('change', function () {
    const barangays = guimarasBarangays[this.value] || [];
    barangaySelect.innerHTML = '<option value="">— Select Barangay —</option>';
    barangays.forEach(function (barangay) {
        const option = document.createElement('option');
        option.value = barangay;
        option.textContent = barangay;
        barangaySelect.appendChild(option);
    });
    barangaySelect.disabled = barangays.length === 0;
});
provinceSelect.addEventListener('change', setAddressMode);
setAddressMode();
<?php endif; ?>
</script>

</main>
</div>

</body>
</html>