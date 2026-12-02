<?php
session_start();
require_once __DIR__ . "/config/db.php";

if ($_SERVER["REQUEST_METHOD"] === "POST") {
    $username = trim(is_string($_POST['username'] ?? null) ? $_POST['username'] : '');
    $password = is_string($_POST['password'] ?? null) ? $_POST['password'] : '';
    $accountQueries = [
        [
            "SELECT * FROM prc_admins WHERE username = ? LIMIT 1",
            'prc_admin',
        ],
        [
            "SELECT * FROM chapters WHERE username = ? LIMIT 1",
            'chapter',
        ],
        [
            "SELECT * FROM hospitals WHERE username = ? LIMIT 1",
            'hospital',
        ],
        [
            "SELECT * FROM donors WHERE username = ? LIMIT 1",
            'donor',
        ],
    ];

    foreach ($accountQueries as [$query, $role]) {
        $stmt = $pdo->prepare($query);
        $stmt->execute([$username]);
        $account = $stmt->fetch();

        if (!$account ||
            !empty($account['password_reset_required']) ||
            !password_verify($password, (string)$account['password'])) {
            continue;
        }

        session_regenerate_id(true);
        $_SESSION = [];
        $_SESSION['username'] = $account['username'];
        $_SESSION['role'] = $role;

        if ($role === 'prc_admin') {
            $_SESSION['admin_id'] = (int)$account['id'];
            $_SESSION['profile_pic'] = $account['profile_pic'] ?: '';
            $destination = "dashboards/prc_admin.php";
        } elseif ($role === 'chapter') {
            $_SESSION['chapter_id'] = (int)$account['id'];
            $destination = strtolower($account['username']) === 'guimaras'
                ? "dashboards/guimaras.php"
                : "dashboards/iloilo.php";
        } elseif ($role === 'hospital') {
            $_SESSION['hospital_id'] = (int)$account['id'];
            $_SESSION['hospital_name'] = $account['hospital_name'];
            $_SESSION['location'] = $account['location'];
            $_SESSION['chapter_id'] = $account['chapter_id'] !== null
                ? (int)$account['chapter_id']
                : null;
            $destination = "dashboards/hospital.php";
        } else {
            $_SESSION['full_name'] = $account['full_name'];
            $_SESSION['blood_type'] = $account['blood_type'];
            $destination = "dashboards/donor.php";
        }

        header("Location: " . $destination);
        exit();
    }

    $_SESSION['login_error'] = 'Incorrect username or password. Please try again. If your account requires a password reset, use the forgot-password link.';
    header("Location: index.php");
    exit();
}
?>
