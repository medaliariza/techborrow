<?php
/**
 * TechBorrow mobile REST API bootstrap.
 *
 * Loads configuration, the existing TechBorrow helpers (config/database.php and
 * includes/functions.php) and the API helpers/middleware. The existing helpers
 * start a PHP session when included; the API is stateless, so a no-op session
 * handler is registered first and session cookies are disabled. Browser-based
 * authentication for the web application is not affected.
 */

if (!defined('TECHBORROW_API')) {
    define('TECHBORROW_API', true);
}

ini_set('display_errors', '0');
ini_set('html_errors', '0');

// Stateless API: never send or read a PHP session cookie.
ini_set('session.use_cookies', '0');
ini_set('session.use_only_cookies', '1');
ini_set('session.use_trans_sid', '0');
ini_set('session.cache_limiter', '');

final class TechBorrowApiNullSessionHandler implements SessionHandlerInterface
{
    public function open($path, $name): bool { return true; }
    public function close(): bool { return true; }
    #[\ReturnTypeWillChange]
    public function read($id) { return ''; }
    public function write($id, $data): bool { return true; }
    public function destroy($id): bool { return true; }
    #[\ReturnTypeWillChange]
    public function gc($max_lifetime) { return 0; }
}

if (session_status() === PHP_SESSION_NONE) {
    session_set_save_handler(new TechBorrowApiNullSessionHandler(), true);
}

require_once __DIR__ . '/helpers/response.php';
require_once __DIR__ . '/helpers/request.php';
require_once __DIR__ . '/helpers/config.php';
require_once __DIR__ . '/helpers/database.php';
require_once __DIR__ . '/helpers/serializers.php';
require_once __DIR__ . '/middleware/cors.php';
require_once __DIR__ . '/middleware/auth.php';

// Reuse the existing TechBorrow helpers (getDbConnection, getEffectiveEquipmentAvailability, getDashboardStats, ...).
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../includes/functions.php';

apiStartOutputGuard();
