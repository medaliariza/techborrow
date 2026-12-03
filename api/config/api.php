<?php
/**
 * TechBorrow mobile API configuration (defaults).
 *
 * Do NOT put production secrets here. Override values per machine in
 * api/config/api.local.php (copy api.local.php.example). That file is merged
 * over this one and should not be committed.
 */

return [
    // 'auto'        -> development when BOTH the Host header and the client IP are
    //                  loopback/private (XAMPP + emulator/LAN phone), otherwise production.
    // 'development' -> always development (local DB below, Swagger UI enabled).
    // 'production'  -> always production (existing getDbConnection(), Swagger UI disabled unless allowed below).
    'environment' => 'auto',

    // Local XAMPP database used by the API in development mode. Mirrors the local
    // branch of config/database.php (XAMPP defaults; not a production credential).
    'local_database' => [
        'host' => '127.0.0.1',
        'port' => 3306,
        'database' => 'techborrow_db',
        'username' => 'root',
        'password' => '',
    ],

    // Bearer token lifetime and limits.
    'token_ttl_hours' => 168,          // 7 days
    'max_active_tokens_per_user' => 10, // oldest active tokens are revoked beyond this

    // CORS: exact origins allowed for browser-based API clients (scheme://host[:port]).
    // Native Android apps do not use CORS. No wildcard is used; no cookies are accepted.
    'cors' => [
        'development_origins' => [
            'http://localhost',
            'http://127.0.0.1',
            'http://localhost:3000',
            'http://localhost:5173',
            'http://localhost:8080',
        ],
        'production_origins' => [
            // 'https://techborrow.vercel.app',
        ],
    ],

    // Swagger UI (api/docs). Always on in development. In production it is off
    // unless enabled here, and can be limited to specific client IP addresses.
    'docs' => [
        'enabled_in_production' => false,
        'allowed_ips' => [],
    ],
];
