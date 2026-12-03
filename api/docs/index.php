<?php
/**
 * TechBorrow API documentation (Swagger UI).
 *
 * URL:  /api/docs   (rewritten here by api/.htaccess; /api/docs/ also works)
 * Spec: /api/openapi.yaml
 *
 * Swagger UI is only a client: "Try it out" calls the real API, which enforces
 * bearer-token authentication exactly as it does for the Android app.
 *
 * Access policy: always available in development (local network). In production
 * it returns 404 unless api/config/api.local.php sets docs.enabled_in_production,
 * optionally limited to docs.allowed_ips.
 *
 * Swagger UI is loaded from a pinned release (swagger-ui-dist 5.17.14). To
 * self-host instead, copy swagger-ui.css and swagger-ui-bundle.js from that
 * release into api/docs/vendor/ and they will be used automatically.
 */

define('TECHBORROW_API', true);
require_once __DIR__ . '/../helpers/response.php';
require_once __DIR__ . '/../helpers/request.php';
require_once __DIR__ . '/../helpers/config.php';

const TECHBORROW_SWAGGER_UI_VERSION = '5.17.14';

$docsConfig = (array) apiConfig('docs');
if (!apiIsDevelopment()) {
    $allowedIps = array_filter((array) ($docsConfig['allowed_ips'] ?? []), 'is_string');
    $clientIp = (string) ($_SERVER['REMOTE_ADDR'] ?? '');
    if (empty($docsConfig['enabled_in_production']) || ($allowedIps && !in_array($clientIp, $allowedIps, true))) {
        http_response_code(404);
        header('Content-Type: text/plain; charset=utf-8');
        echo 'Not found.';
        exit;
    }
}

$script = str_replace('\\', '/', (string) ($_SERVER['SCRIPT_NAME'] ?? '/api/docs/index.php'));
$apiBasePath = preg_replace('#/docs/index\.php$#', '', $script); // e.g. /techborrow/api
$specUrl = $apiBasePath . '/openapi.yaml';
$specVersion = is_file(__DIR__ . '/../openapi.yaml') ? (string) filemtime(__DIR__ . '/../openapi.yaml') : '1';

$useVendor = is_file(__DIR__ . '/vendor/swagger-ui-bundle.js') && is_file(__DIR__ . '/vendor/swagger-ui.css');
$assetBase = $useVendor
    ? $apiBasePath . '/docs/vendor'
    : 'https://cdn.jsdelivr.net/npm/swagger-ui-dist@' . TECHBORROW_SWAGGER_UI_VERSION;

$nonce = base64_encode(random_bytes(16));
$scriptSources = $useVendor ? "'self'" : "'self' https://cdn.jsdelivr.net";

header('Content-Type: text/html; charset=utf-8');
header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');
header('X-Frame-Options: DENY');
header('Referrer-Policy: no-referrer');
header("Content-Security-Policy: default-src 'self'; script-src {$scriptSources} 'nonce-{$nonce}'; style-src {$scriptSources} 'unsafe-inline'; img-src 'self' data: https:; connect-src 'self'; font-src 'self' data:; frame-ancestors 'none'; base-uri 'none'; form-action 'none'");

$h = static function (string $value): string {
    return htmlspecialchars($value, ENT_QUOTES, 'UTF-8');
};
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="robots" content="noindex, nofollow">
    <title>TechBorrow API v1 · Swagger UI</title>
    <link rel="stylesheet" href="<?php echo $h($assetBase . '/swagger-ui.css'); ?>" crossorigin="anonymous">
    <style>
        body { margin: 0; background: #fafafa; }
        .tb-banner { background: #132b4b; color: #fff; padding: 12px 20px; font: 14px/1.4 system-ui, sans-serif; }
        .tb-banner strong { font-size: 16px; }
        .tb-banner code { background: rgba(255,255,255,.15); padding: 1px 5px; border-radius: 3px; }
        .swagger-ui .topbar { display: none; }
    </style>
</head>
<body>
    <div class="tb-banner">
        <strong>TechBorrow API v1</strong> &middot;
        Sign in with <code>POST /auth/login</code>, copy <code>data.token</code>, then press <em>Authorize</em> and paste it.
        Requests made here run against the real database for this environment (<?php echo $h((string) apiConfig('environment')); ?>).
    </div>
    <div id="swagger-ui"></div>
    <script src="<?php echo $h($assetBase . '/swagger-ui-bundle.js'); ?>" crossorigin="anonymous"></script>
    <script nonce="<?php echo $h($nonce); ?>">
        window.addEventListener('load', function () {
            window.ui = SwaggerUIBundle({
                url: <?php echo json_encode($specUrl . '?v=' . $specVersion, JSON_UNESCAPED_SLASHES); ?>,
                dom_id: '#swagger-ui',
                deepLinking: true,
                docExpansion: 'list',
                defaultModelsExpandDepth: 1,
                displayRequestDuration: true,
                filter: true,
                tryItOutEnabled: false,
                persistAuthorization: false,
                validatorUrl: null,
                supportedSubmitMethods: ['get', 'post', 'put']
            });
        });
    </script>
</body>
</html>
