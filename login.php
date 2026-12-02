<?php
session_start();
require_once "config/db.php";

// Fixed Red Cross Chapters (legacy fallback). These now also exist as real
// rows in the `chapters` table (seeded by the id-based-FK migration), purely
// so chapter_id resolves the same way for these two as for any other chapter.
$chapters = [
    "guimaras" => ["pass" => "gc123", "page" => "dashboards/guimaras.php"],
    "iloilo"   => ["pass" => "il123", "page" => "dashboards/iloilo.php"]
];

if ($_SERVER["REQUEST_METHOD"] === "POST") {
    $username = trim($_POST['username'] ?? '');
    $password = trim($_POST['password'] ?? '');

    // Philippine Red Cross administrator
    try {
        $adminStmt = $pdo->prepare("SELECT * FROM prc_admins WHERE username = ?");
        $adminStmt->execute([$username]);
        $admin = $adminStmt->fetch();

        if ($admin && (password_verify($password, $admin['password']) || $password === $admin['password'])) {
            $_SESSION['username'] = $admin['username'];
            $_SESSION['role'] = 'prc_admin';
            $_SESSION['admin_id'] = (int)$admin['id'];
            $_SESSION['profile_pic'] = $admin['profile_pic'] ?: '';
            header("Location: dashboards/prc_admin.php");
            exit();
        }
    } catch (PDOException $e) {
        // The migration may not have been applied yet.
    }

    // Load the chapter record before considering fixed legacy credentials.
    // Otherwise a reset chapter password would still be bypassed by the
    // hard-coded fallback password.
    $chapter = null;
    try {
        $c_stmt = $pdo->prepare("SELECT * FROM chapters WHERE username = ?");
        $c_stmt->execute([$username]);
        $chapter = $c_stmt->fetch() ?: null;
    } catch (PDOException $e) {
        // Keep the fixed legacy accounts available if the chapters table is absent.
    }

    // 1. CHECK FIXED CHAPTER ACCOUNTS ONLY WHEN NO CHAPTER ROW EXISTS.
    if (isset($chapters[$username]) && !$chapter && $chapters[$username]["pass"] === $password) {
        $_SESSION['username'] = $username;
        $_SESSION['role']     = 'chapter';

        // BUGFIX: chapter_id is now the FK used throughout the app (donors,
        // hospitals, blood_inventory, blood_requests, etc. all reference
        // chapters.id instead of the username string). The migration seeds
        // guimaras/iloilo as real chapters rows, so this always resolves.
        // Keep the legacy accounts usable on installations that have not yet
        // imported the optional chapters table.
        try {
            $c_id_stmt = $pdo->prepare("SELECT id FROM chapters WHERE username = ?");
            $c_id_stmt->execute([$username]);
            $chapter_id = $c_id_stmt->fetchColumn();
            $_SESSION['chapter_id'] = $chapter_id !== false ? (int)$chapter_id : null;
        } catch (PDOException $e) {
            $_SESSION['chapter_id'] = null;
        }

        header("Location: " . $chapters[$username]["page"]);
        exit();
    }

    // 1b. CHECK CHAPTERS TABLE
    // BUGFIX: the "chapters" database table (Guimaras, Iloilo, and any other
    // Red Cross chapter registered by an admin) was never actually queried
    // for login — only the two hard-coded accounts above worked, so any
    // chapter added through the database could never log in. Any chapter
    // account other than "guimaras" lands on the shared partner-chapter
    // dashboard (dashboards/iloilo.php).
    if ($chapter && (password_verify($password, $chapter['password']) || $password === $chapter['password'])) {
        $_SESSION['username']   = $chapter['username'];
        $_SESSION['role']       = 'chapter';
        $_SESSION['chapter_id'] = (int)$chapter['id'];

        $chapter_page = (strtolower($chapter['username']) === 'guimaras')
            ? "dashboards/guimaras.php"
            : "dashboards/iloilo.php";

        header("Location: " . $chapter_page);
        exit();
    }

    // 2. CHECK HOSPITALS TABLE
    $h_stmt = $pdo->prepare("SELECT * FROM hospitals WHERE username = ?");
    $h_stmt->execute([$username]);
    $hospital = $h_stmt->fetch();

    if ($hospital && (password_verify($password, $hospital['password']) || $password === $hospital['password'])) {
        $_SESSION['username']      = $hospital['username'];
        $_SESSION['hospital_id']   = $hospital['id'];
        $_SESSION['hospital_name'] = $hospital['hospital_name'];
        $_SESSION['location']      = $hospital['location'];
        // BUGFIX: hospitals.chapter_id (was chapter_id) is the hospital's
        // parent chapter — needed whenever the hospital submits a blood_requests
        // row, which now stores chapter_id rather than chapter_id.
        $_SESSION['chapter_id']    = $hospital['chapter_id'] !== null ? (int)$hospital['chapter_id'] : null;
        $_SESSION['role']          = 'hospital';

        header("Location: dashboards/hospital.php");
        exit();
    }

    // 3. CHECK DONORS TABLE
    $d_stmt = $pdo->prepare("SELECT * FROM donors WHERE username = ?");
    $d_stmt->execute([$username]);
    $donor = $d_stmt->fetch();

    if ($donor && (password_verify($password, $donor['password']) || $password === $donor['password'])) {
        $_SESSION['username']   = $donor['username'];
        $_SESSION['full_name']  = $donor['full_name'];
        $_SESSION['blood_type'] = $donor['blood_type'];
        $_SESSION['role']       = 'donor';

        header("Location: dashboards/donor.php");
        exit();
    }

    // INVALID CREDENTIALS
    $_SESSION['login_error'] = 'Incorrect username or password. Please try again.';
    header("Location: index.php");
    exit();
}
?>
