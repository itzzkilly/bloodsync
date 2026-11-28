<?php
require_once __DIR__ . '/date_helpers.php';

/**
 * Shared donor eligibility helpers.
 *
 * BloodSync eligibility rule: a donor becomes eligible again once at least
 * 90 days (3 months) have passed since their last logged donation. A manual
 * "Deferred" status (set by chapter staff, e.g. for a health reason) always
 * takes precedence over the automatic 90-day calculation.
 *
 * These are pulled into their own include (mirroring includes/header.php
 * and includes/auth_check.php) because both dashboards/manage_donors.php
 * and dashboards/donor.php need the exact same calculation.
 */

if (!function_exists('bloodsync_get_donor_eligibility')) {
    function bloodsync_get_donor_eligibility(PDO $pdo, $donor_id, $stored_status) {
        if ($stored_status === 'Deferred') {
            return 'Deferred';
        }

        $last_date = null;
        try {
            $stmt = $pdo->prepare("SELECT MAX(donation_date) FROM donation_records WHERE donor_id = ?");
            $stmt->execute([$donor_id]);
            $last_date = $stmt->fetchColumn();
        } catch (PDOException $e) {
            $last_date = null;
        }

        if (!$last_date) {
            return 'Eligible'; // no donation history yet
        }

        $days_since = (strtotime(date('Y-m-d')) - strtotime($last_date)) / 86400;
        return $days_since >= 90 ? 'Eligible' : 'Ineligible';
    }
}

if (!function_exists('bloodsync_generate_prc_donor_number')) {
    function bloodsync_generate_prc_donor_number(PDO $pdo) {
        for ($attempt = 0; $attempt < 10; $attempt++) {
            $number = 'PRC-' . date('Ymd') . '-' . random_int(100000, 999999);
            $stmt = $pdo->prepare("SELECT COUNT(*) FROM donors WHERE prc_blood_donor_number = ?");
            $stmt->execute([$number]);
            if ((int)$stmt->fetchColumn() === 0) {
                return $number;
            }
        }

        throw new RuntimeException('Unable to generate a unique PRC donor number.');
    }
}

if (!function_exists('bloodsync_next_eligible_date')) {
    function bloodsync_next_eligible_date(PDO $pdo, $donor_id) {
        $last_date = null;
        try {
            $stmt = $pdo->prepare("SELECT MAX(donation_date) FROM donation_records WHERE donor_id = ?");
            $stmt->execute([$donor_id]);
            $last_date = $stmt->fetchColumn();
        } catch (PDOException $e) {
            $last_date = null;
        }

        if (!$last_date) {
            return null; // never donated - eligible now, no wait date to show
        }

        return bloodsync_format_date($last_date . ' +90 days');
    }
}

if (!function_exists('bloodsync_calculate_age')) {
    function bloodsync_calculate_age($birthdate) {
        if (empty($birthdate)) {
            return null;
        }
        try {
            $bd  = new DateTime($birthdate);
            $now = new DateTime('today');
            return (int)$bd->diff($now)->y;
        } catch (Exception $e) {
            return null;
        }
    }
}
