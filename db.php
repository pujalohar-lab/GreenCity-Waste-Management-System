<?php
/* ------------------------------------------------------------------
   Database connection  (XAMPP default settings)
   Database name must match the one created by database.sql
------------------------------------------------------------------- */
declare(strict_types=1);

$DB_HOST = 'localhost';
$DB_NAME = 'greencity_smart_db';
$DB_USER = 'root';
$DB_PASS = '';            // XAMPP default is an empty password

try {
    $pdo = new PDO(
        "mysql:host={$DB_HOST};dbname={$DB_NAME};charset=utf8mb4",
        $DB_USER,
        $DB_PASS,
        [
            PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES   => false,
        ]
    );
} catch (PDOException $e) {
    http_response_code(500);
    exit('<h3>Database connection failed</h3>'
       . '<p>1) Start Apache and MySQL in XAMPP.<br>'
       . '2) Import <b>database.sql</b> in phpMyAdmin (it creates <b>greencity_smart_db</b>).<br>'
       . '3) Check the username/password in <b>config/db.php</b>.</p>'
       . '<p><small>' . htmlspecialchars($e->getMessage()) . '</small></p>');
}
