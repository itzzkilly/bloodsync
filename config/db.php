<?php
$philippine_timezone = new DateTimeZone('Asia/Manila');
date_default_timezone_set($philippine_timezone->getName());

$host = "localhost";
$user = "root";       // Your DB username
$pass = "";           // Your DB password
$dbname = "bloodsync"; // Your DB name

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

