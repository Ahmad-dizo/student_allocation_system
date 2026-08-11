<?php
// Mipangilio ya kuunganisha mfumo na MySQL ya XAMPP.
$host = 'localhost';
$dbname = 'school_stream_allocation';
$username = 'root';
$password = '';

try {
    // Unganisha na server, tengeneza database ikiwa haipo, kisha ichague kwa matumizi.
    $pdo = new PDO("mysql:host=$host;charset=utf8mb4", $username, $password);
    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $pdo->exec("CREATE DATABASE IF NOT EXISTS `$dbname` DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
    $pdo->exec("USE `$dbname`");
    $pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
} catch (PDOException $e) {
    // Onyesha ujumbe rafiki bila kufichua taarifa za ndani za database.
    die("Database connection failed. Start MySQL in XAMPP and refresh the page.");
}
?>
