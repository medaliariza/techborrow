<?php
/**
 * TechBorrow - create a new, empty SQLite database.
 *
 * Usage (from the project folder):
 *   php scripts/init-sqlite.php                     # uses 'path' from config/database.local.php
 *   php scripts/init-sqlite.php --path=/home/me/techborrow-data/techborrow.sqlite
 *   php scripts/init-sqlite.php --demo              # also add the demo accounts (TEST ONLY)
 *
 * The file must not exist yet: this script never overwrites or deletes data.
 * Afterwards create your admin:  php scripts/create-admin.php
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../config/sqlite.php';

$options = getopt('', ['path:', 'demo', 'help']);
if (isset($options['help'])) {
    echo "Usage: php scripts/init-sqlite.php [--path=FILE] [--demo]\n";
    exit(0);
}

if (!extension_loaded('pdo_sqlite')) {
    fwrite(STDERR, "The pdo_sqlite PHP extension is not enabled. Enable it in php.ini (extension=pdo_sqlite) and try again.\n");
    exit(1);
}

$config = techborrowDbLocalConfig() ?? [];
if (isset($options['path'])) {
    $config['path'] = (string) $options['path'];
} elseif (techborrowDbDriver() !== 'sqlite') {
    fwrite(STDERR, "config/database.local.php does not select SQLite yet.\n"
        . "Copy config/database.local.php.sqlite.example to config/database.local.php (or pass --path=FILE).\n");
    exit(1);
}

$path = techborrowSqlitePath($config);
if (file_exists($path)) {
    fwrite(STDERR, "Refusing to continue: $path already exists. Nothing was changed.\n");
    exit(1);
}

$folder = dirname($path);
if (!is_dir($folder) && !mkdir($folder, 0770, true) && !is_dir($folder)) {
    fwrite(STDERR, "Could not create the folder $folder\n");
    exit(1);
}

$schemaFile = __DIR__ . '/../database/techborrow_sqlite.sql';
$schema = file_get_contents($schemaFile);
if ($schema === false) {
    fwrite(STDERR, "Could not read $schemaFile\n");
    exit(1);
}

try {
    // Plain PDO: the schema is already SQLite syntax.
    $db = new PDO('sqlite:' . $path, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    $db->exec('PRAGMA foreign_keys = ON');
    $db->beginTransaction();
    $db->exec($schema);
    $db->commit();

    if (isset($options['demo'])) {
        $demo = file_get_contents(__DIR__ . '/../docs/demo-accounts.sql');
        $db->exec($demo);
        echo "Demo accounts added (TEST ONLY - password in docs/SUBMISSION.md).\n";
    }

    $tables = $db->query("SELECT COUNT(*) FROM sqlite_master WHERE type = 'table' AND name NOT LIKE 'sqlite_%'")->fetchColumn();
} catch (Throwable $e) {
    if (isset($db) && $db->inTransaction()) {
        $db->rollBack();
    }
    $db = null;
    if (is_file($path) && filesize($path) === 0) {
        @unlink($path);
    }
    fwrite(STDERR, 'Failed to create the database: ' . $e->getMessage() . "\n");
    exit(2);
}

echo "Created SQLite database with $tables tables: $path\n";
echo "Next steps:\n";
echo "  1. Make sure the web server user can write to this file AND its folder.\n";
echo "  2. Create an admin:  php scripts/create-admin.php\n";
exit(0);
