<?php
/**
 * CORS for browser-based API clients (e.g. a web dashboard on another port).
 *
 * - Only exact origins from api/config/api.php are echoed back; never "*".
 * - Access-Control-Allow-Credentials is never sent: the API uses bearer tokens,
 *   not cookies.
 * - OPTIONS preflight requests are answered with 204 and no body.
 *
 * CORS is a browser mechanism only. The native Android app is not subject to it;
 * Android needs the INTERNET permission and (for http://) a cleartext exception.
 */

if (!defined('TECHBORROW_API')) {
    http_response_code(404);
    exit;
}

function apiAllowedOrigins(): array
{
    $cors = (array) apiConfig('cors');
    $origins = (array) ($cors['production_origins'] ?? []);
    if (apiIsDevelopment()) {
        $origins = array_merge($origins, (array) ($cors['development_origins'] ?? []));
    }
    return array_values(array_unique(array_map('strtolower', array_filter($origins, 'is_string'))));
}

function apiHandleCors(): void
{
    $origin = (string) ($_SERVER['HTTP_ORIGIN'] ?? '');
    header('Vary: Origin', false);

    if ($origin !== '' && in_array(strtolower($origin), apiAllowedOrigins(), true)) {
        header('Access-Control-Allow-Origin: ' . $origin);
        header('Access-Control-Allow-Methods: GET, POST, PUT, DELETE, OPTIONS');
        header('Access-Control-Allow-Headers: Authorization, Content-Type, Accept');
        header('Access-Control-Max-Age: 600');
    }

    if (($_SERVER['REQUEST_METHOD'] ?? '') === 'OPTIONS') {
        $GLOBALS['techborrow_api_responded'] = true;
        if (ob_get_level() > 0) {
            ob_clean();
        }
        http_response_code(204);
        exit;
    }
}
