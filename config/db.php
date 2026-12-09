<?php
/**
 * db.php — Database connection (PDO)
 * Using PDO over mysqli: prepared statements,
 * consistent error handling, DB-agnostic interface.
 */

declare(strict_types=1);

require_once __DIR__ . '/constants.php';

try {
    $dsn = sprintf(
        'mysql:host=%s;port=%d;dbname=%s;charset=utf8mb4',
        DB_HOST,
        DB_PORT,
        DB_NAME
    );

    $pdo = new PDO($dsn, DB_USER, DB_PASS, [
        PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES   => false,   // real prepared statements
    ]);

} catch (PDOException $e) {
    // Never expose DB errors to browser in production
    if (APP_DEBUG) {
        die('DB connection failed: ' . $e->getMessage());
    }
    die('Service temporarily unavailable. Please try again later.');
}
