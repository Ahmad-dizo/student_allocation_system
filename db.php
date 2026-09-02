<?php
// Kwa XAMPP, mfumo hutumia localhost. Kwenye Render, values huwekwa kama
// Environment Variables ili password isihifadhiwe kwenye GitHub.
$host = getenv('DB_HOST') ?: 'localhost';
$port = getenv('DB_PORT') ?: '3306';
$dbname = getenv('DB_NAME') ?: 'school_stream_allocation';
$username = getenv('DB_USER') ?: 'root';
$password = getenv('DB_PASSWORD') ?: '';
$isHostedDatabase = getenv('DB_HOST') !== false;

try {
    $options = [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    ];

    // TiDB Cloud inahitaji TLS. CA hii ni public certificate, si password.
    if ($isHostedDatabase) {
        $caFile = __DIR__ . '/isrgrootx1.pem';
        if (!is_readable($caFile)) {
            throw new RuntimeException('Database certificate is missing.');
        }
        $options[PDO::MYSQL_ATTR_SSL_CA] = $caFile;
        $options[PDO::MYSQL_ATTR_SSL_VERIFY_SERVER_CERT] = true;
    }

    if ($isHostedDatabase) {
        $dsn = "mysql:host=$host;port=$port;dbname=$dbname;charset=utf8mb4";
        $pdo = new PDO($dsn, $username, $password, $options);
    } else {
        // Rahisisha matumizi ya XAMPP: tengeneza database ya local ikiwa haipo.
        $pdo = new PDO("mysql:host=$host;port=$port;charset=utf8mb4", $username, $password, $options);
        $pdo->exec("CREATE DATABASE IF NOT EXISTS `$dbname` DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
        $pdo->exec("USE `$dbname`");
    }
} catch (Throwable $e) {
    error_log('Database connection failed: ' . $e->getMessage());
    die('Database connection failed. Please check the database configuration.');
}
?>
