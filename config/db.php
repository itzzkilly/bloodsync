<?php
$philippine_timezone = new DateTimeZone('Asia/Manila');
date_default_timezone_set($philippine_timezone->getName());

$host = getenv('BLOODSYNC_DB_HOST') ?: '';
$user = getenv('BLOODSYNC_DB_USER') ?: '';
$pass = getenv('BLOODSYNC_DB_PASSWORD') ?: '';
$dbname = getenv('BLOODSYNC_DB_NAME') ?: '';

if ($host === '' || $user === '' || $dbname === '') {
    $privateDbConfigPaths = [
        dirname(__DIR__) . '/bloodsync-db.php',
        dirname(__DIR__, 2) . '/bloodsync-db.php',
        dirname(__DIR__, 3) . '/bloodsync-db.php',
    ];
    foreach ($privateDbConfigPaths as $privateDbConfigPath) {
        if (is_readable($privateDbConfigPath)) {
            $privateDbConfig = require $privateDbConfigPath;
            $host = $host !== '' ? $host : ($privateDbConfig['host'] ?? 'localhost');
            $user = $user !== '' ? $user : ($privateDbConfig['username'] ?? '');
            $pass = $pass !== '' ? $pass : ($privateDbConfig['password'] ?? '');
            $dbname = $dbname !== '' ? $dbname : ($privateDbConfig['database'] ?? '');
            break;
        }
    }
}

if ($host === '' || $user === '' || $dbname === '') {
    $host = 'localhost';
    $user = 'root';
    $pass = '';
    $dbname = 'bloodsync';
}

try {
    $pdo = new PDO("mysql:host=$host;dbname=$dbname;charset=utf8mb4", $user, $pass, [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC
    ]);
    // Keep CURDATE(), NOW(), and timestamp columns aligned with Philippine Standard Time.
    $pdo->exec("SET time_zone = '+08:00'");
} catch (PDOException $e) {
    die("Database Connection Failed: " . $e->getMessage());
}

if (session_status() === PHP_SESSION_ACTIVE &&
    !empty($_SESSION['username']) &&
    !in_array(basename((string)($_SERVER['SCRIPT_FILENAME'] ?? '')), [
        'index.php',
        'login.php',
        'forgot_password.php',
        'reset_password.php',
    ], true)) {
    $accountTables = [
        'prc_admin' => 'prc_admins',
        'chapter' => 'chapters',
        'hospital' => 'hospitals',
        'donor' => 'donors',
    ];
    $role = (string)($_SESSION['role'] ?? '');

    if (isset($accountTables[$role])) {
        $statusStmt = $pdo->prepare(
            "SELECT password_reset_required FROM {$accountTables[$role]} WHERE username = ? LIMIT 1"
        );
        $statusStmt->execute([$_SESSION['username']]);
        $resetRequired = $statusStmt->fetchColumn();

        if ($resetRequired === false || (int)$resetRequired === 1) {
            $_SESSION = [];
            if (ini_get('session.use_cookies')) {
                $cookie = session_get_cookie_params();
                setcookie(session_name(), '', time() - 42000, $cookie['path'], $cookie['domain'], $cookie['secure'], $cookie['httponly']);
            }
            session_destroy();

            $projectRoot = realpath(__DIR__ . '/..');
            $scriptDirectory = realpath(dirname((string)($_SERVER['SCRIPT_FILENAME'] ?? '')));
            $relativeDirectory = ($projectRoot && $scriptDirectory)
                ? trim(str_replace($projectRoot, '', $scriptDirectory), '\\/')
                : '';
            $depth = $relativeDirectory === ''
                ? 0
                : substr_count($relativeDirectory, '/') + substr_count($relativeDirectory, '\\') + 1;
            header('Location: ' . str_repeat('../', $depth) . 'forgot_password.php');
            exit();
        }
    }
}
?>

