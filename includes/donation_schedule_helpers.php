<?php

function bloodsync_ensure_donation_schedule_schema(PDO $pdo): void
{
    $pdo->exec("CREATE TABLE IF NOT EXISTS donation_schedules (
        id INT UNSIGNED NOT NULL AUTO_INCREMENT,
        chapter_id INT NOT NULL,
        created_by VARCHAR(50) NOT NULL,
        title VARCHAR(150) NOT NULL,
        description TEXT NULL,
        venue VARCHAR(255) NOT NULL,
        starts_at DATETIME NOT NULL,
        ends_at DATETIME NOT NULL,
        capacity INT UNSIGNED NOT NULL,
        status ENUM('Scheduled','Cancelled','Completed') NOT NULL DEFAULT 'Scheduled',
        created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        PRIMARY KEY (id),
        KEY idx_donation_schedules_chapter_start (chapter_id, status, starts_at)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

    $pdo->exec("CREATE TABLE IF NOT EXISTS donation_schedule_bookings (
        id INT UNSIGNED NOT NULL AUTO_INCREMENT,
        schedule_id INT UNSIGNED NOT NULL,
        donor_id INT NOT NULL,
        status ENUM('Booked','Cancelled','Attended') NOT NULL DEFAULT 'Booked',
        booked_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        cancelled_at DATETIME NULL,
        PRIMARY KEY (id),
        UNIQUE KEY uq_donation_schedule_donor (schedule_id, donor_id),
        KEY idx_donation_schedule_bookings_donor (donor_id, status),
        CONSTRAINT fk_donation_schedule_booking_schedule
            FOREIGN KEY (schedule_id) REFERENCES donation_schedules(id) ON DELETE CASCADE
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

    $pdo->exec("CREATE TABLE IF NOT EXISTS chapter_donor_stock_alerts (
        id INT UNSIGNED NOT NULL AUTO_INCREMENT,
        chapter_id INT NOT NULL,
        blood_type ENUM('A+','A-','B+','B-','AB+','AB-','O+','O-') NOT NULL,
        active TINYINT(1) NOT NULL DEFAULT 0,
        available_units INT UNSIGNED NOT NULL DEFAULT 0,
        updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        PRIMARY KEY (id),
        UNIQUE KEY uq_chapter_donor_stock_alert (chapter_id, blood_type)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
}

function bloodsync_reconcile_chapter_donor_stock_alerts(PDO $pdo, int $chapterId, int $threshold = 10): array
{
    if ($chapterId <= 0 || $threshold < 1) {
        throw new InvalidArgumentException('A valid chapter and low-stock threshold are required.');
    }

    bloodsync_ensure_donation_schedule_schema($pdo);
    $bloodTypes = ['A+', 'A-', 'B+', 'B-', 'AB+', 'AB-', 'O+', 'O-'];
    $stock = [];
    $pdo->beginTransaction();

    try {
        $stockStmt = $pdo->prepare("
            SELECT COUNT(*)
            FROM blood_units bu
            WHERE bu.chapter_id = ?
              AND bu.blood_type = ?
              AND bu.status = 'Available'
              AND bu.expiration_date >= CURDATE()
              AND (
                    bu.donation_record_id IS NULL
                    OR EXISTS (
                        SELECT 1 FROM donation_records dr
                        WHERE dr.id = bu.donation_record_id
                          AND dr.approval_status = 'Approved'
                    )
              )
        ");
        $ensureState = $pdo->prepare("
            INSERT INTO chapter_donor_stock_alerts (chapter_id, blood_type, active, available_units)
            VALUES (?, ?, 0, 0)
            ON DUPLICATE KEY UPDATE id = LAST_INSERT_ID(id)
        ");
        $stateStmt = $pdo->prepare("
            SELECT active FROM chapter_donor_stock_alerts
            WHERE chapter_id = ? AND blood_type = ? FOR UPDATE
        ");
        $updateState = $pdo->prepare("
            UPDATE chapter_donor_stock_alerts
            SET active = ?, available_units = ?, updated_at = NOW()
            WHERE chapter_id = ? AND blood_type = ?
        ");
        $donorsStmt = $pdo->prepare("SELECT username FROM donors WHERE chapter_id = ? AND blood_type = ?");
        $notifyStmt = $pdo->prepare("
            INSERT INTO notifications (recipient_type, recipient_username, title, message, type)
            VALUES ('donor', ?, 'Urgent Blood Appeal', ?, 'alert')
        ");

        foreach ($bloodTypes as $bloodType) {
            $stockStmt->execute([$chapterId, $bloodType]);
            $availableUnits = (int)$stockStmt->fetchColumn();
            $ensureState->execute([$chapterId, $bloodType]);
            $stateStmt->execute([$chapterId, $bloodType]);
            $wasActive = (bool)$stateStmt->fetchColumn();
            $isActive = $availableUnits < $threshold;

            if ($isActive && !$wasActive) {
                $donorsStmt->execute([$chapterId, $bloodType]);
                $message = "Urgent appeal: your chapter has {$availableUnits} available unit(s) of type {$bloodType}, below its {$threshold}-unit low-stock level. Please check your donor dashboard for upcoming donation drives.";
                foreach ($donorsStmt->fetchAll(PDO::FETCH_COLUMN) as $donorUsername) {
                    $notifyStmt->execute([$donorUsername, $message]);
                }
            }

            $updateState->execute([$isActive ? 1 : 0, $availableUnits, $chapterId, $bloodType]);
            $stock[$bloodType] = $availableUnits;
        }

        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    }

    return $stock;
}
