<?php
/**
 * API configuration loader.
 *
 * api/config/api.php holds the defaults (committed). Machine-specific overrides
 * go in api/config/api.local.php (not committed; see api.local.php.example).
 */

if (!defined('TECHBORROW_API')) {
    http_response_code(404);
    exit;
}

function apiConfig(?string $key = null)
{
    static $config = null;

    if ($config === null) {
        $config = require __DIR__ . '/../config/api.php';
        $localFile = __DIR__ . '/../config/api.local.php';
        if (is_file($localFile)) {
            $local = require $localFile;
            if (is_array($local)) {
                $config = array_replace_recursive($config, $local);
            }
        }

        if (!in_array($config['environment'] ?? 'auto', ['development', 'production'], true)) {
            $config['environment'] = apiIsLocalNetworkRequest() ? 'development' : 'production';
        }
    }

    return $key === null ? $config : ($config[$key] ?? null);
}

function apiIsDevelopment(): bool
{
    return apiConfig('environment') === 'development';
}

/** True for loopback and private (RFC 1918 / ULA) addresses, including the emulator's 10.0.2.2. */
function apiIsPrivateOrLoopbackIp(string $ip): bool
{
    if (!filter_var($ip, FILTER_VALIDATE_IP)) {
        return false;
    }
    return !filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE);
}

/**
 * A request counts as "local network" only when BOTH the Host header and the
 * client address are loopback/private. Checking the client address prevents a
 * spoofed Host header from switching a public server into development mode.
 */
function apiIsLocalNetworkRequest(): bool
{
    $host = strtolower((string) ($_SERVER['HTTP_HOST'] ?? ''));
    $host = preg_replace('/:\d+$/', '', $host);
    $host = trim((string) $host, '[]');
    $hostIsLocal = $host === 'localhost' || apiIsPrivateOrLoopbackIp($host);

    $remote = (string) ($_SERVER['REMOTE_ADDR'] ?? '');
    return $hostIsLocal && apiIsPrivateOrLoopbackIp($remote);
}
