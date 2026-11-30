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
?>

