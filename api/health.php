<?php
declare(strict_types=1);
header('Content-Type: text/plain; charset=utf-8');
try {
    mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
    $host = getenv('MYSQLHOST') ?: getenv('DB_HOST') ?: '127.0.0.1';
    $user = getenv('MYSQLUSER') ?: getenv('DB_USER') ?: 'root';
    $pass = getenv('MYSQLPASSWORD') ?: getenv('DB_PASSWORD') ?: '';
    $name = getenv('MYSQLDATABASE') ?: getenv('DB_NAME') ?: 'mashwary_volunteers';
    $port = (int)(getenv('MYSQLPORT') ?: getenv('DB_PORT') ?: 3306);
    $db = new mysqli($host, $user, $pass, $name, $port);
    $db->query('SELECT 1');
    $db->close();
    http_response_code(200);
    echo 'OK';
} catch (Throwable $e) {
    error_log('Meshwary health check failed: ' . $e->getMessage());
    http_response_code(503);
    echo 'Database unavailable';
}
