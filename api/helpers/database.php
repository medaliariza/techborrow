<?php
/**
 * Database access for the API.
 *
 * The existing config/database.php decides "local vs live" from the Host header
 * and treats every host other than localhost/127.0.0.1 as production. An Android
 * emulator (10.0.2.2) or a phone on the LAN (192.168.x.x) would therefore be sent
 * to the remote production database. In development mode the API connects to the
 * local XAMPP database configured in api/config/api.php instead; in production it
 * reuses the existing getDbConnection() unchanged. With SQLite configured, getDbConnection()
 * is always used.
 */

if (!defined('TECHBORROW_API')) {
    http_response_code(404);
    exit;
}

function apiDb(): PDO
{
    static $pdo = null;
    if ($pdo instanceof PDO) {
        return $pdo;
    }

    // SQLite mode (config/database.local.php 'driver' => 'sqlite'): one database file for every environment.
    if (techborrowDbDriver() === 'sqlite') {
        $pdo = getDbConnection();
        return $pdo;
    }

    if (apiIsDevelopment() && apiIsLocalNetworkRequest()) {
        $settings = (array) apiConfig('local_database');
        $dsn = sprintf(
            'mysql:host=%s;port=%d;dbname=%s;charset=utf8mb4',
            (string) ($settings['host'] ?? '127.0.0.1'),
            (int) ($settings['port'] ?? 3306),
            (string) ($settings['database'] ?? 'techborrow_db')
        );

        try {
            $pdo = new PDO($dsn, (string) ($settings['username'] ?? 'root'), (string) ($settings['password'] ?? ''), [
                PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                PDO::ATTR_EMULATE_PREPARES => false,
            ]);
        } catch (PDOException $e) {
            error_log('TechBorrow API: local database connection failed (' . $e->getCode() . ').');
            apiError(503, 'The database is currently unavailable.');
        }

        return $pdo;
    }

    // Production / standard path: reuse the application's own connection logic.
    $pdo = getDbConnection();
    return $pdo;
}
