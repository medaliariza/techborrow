<?php
/**
 * JSON response helpers. Every API response uses the same envelope:
 * { "success": bool, "message": string, "data": mixed|null }
 * Validation errors (422) additionally carry an "errors" object keyed by field.
 */

if (!defined('TECHBORROW_API')) {
    http_response_code(404);
    exit;
}

$GLOBALS['techborrow_api_responded'] = false;

function apiSendJson(int $status, array $payload): void
{
    if (ob_get_level() > 0) {
        ob_clean();
    }

    if (!headers_sent()) {
        http_response_code($status);
        header('Content-Type: application/json; charset=utf-8');
        header('Cache-Control: no-store');
        header('X-Content-Type-Options: nosniff');
        header('Referrer-Policy: no-referrer');
    }

    $GLOBALS['techborrow_api_responded'] = true;
    echo json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION);

    if (ob_get_level() > 0) {
        ob_end_flush();
    }
    exit;
}

function apiSuccess(string $message, $data = null, int $status = 200): void
{
    apiSendJson($status, [
        'success' => true,
        'message' => $message,
        'data' => $data,
    ]);
}

function apiError(int $status, string $message, ?array $errors = null, array $headers = []): void
{
    if (!headers_sent()) {
        foreach ($headers as $name => $value) {
            header($name . ': ' . $value);
        }
    }

    $payload = [
        'success' => false,
        'message' => $message,
        'data' => null,
    ];
    if ($errors) {
        $payload['errors'] = $errors;
    }

    apiSendJson($status, $payload);
}

function apiValidationError(array $errors, string $message = 'The given data was invalid.'): void
{
    apiError(422, $message, $errors);
}

/**
 * Buffers output so stray notices or the plain-text die() messages of the existing
 * database helper never leak to clients, and converts fatal errors / uncaught
 * exceptions into the standard JSON error envelope.
 */
function apiStartOutputGuard(): void
{
    ob_start();

    set_exception_handler(static function (Throwable $e): void {
        error_log('TechBorrow API error: ' . get_class($e) . ': ' . $e->getMessage() . ' in ' . $e->getFile() . ':' . $e->getLine());
        apiError(500, 'An unexpected server error occurred.');
    });

    register_shutdown_function(static function (): void {
        if (!empty($GLOBALS['techborrow_api_responded'])) {
            return;
        }

        $error = error_get_last();
        if ($error && in_array($error['type'], [E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR], true)) {
            error_log('TechBorrow API fatal error: ' . $error['message'] . ' in ' . $error['file'] . ':' . $error['line']);
        }

        $buffer = '';
        while (ob_get_level() > 0) {
            $buffer .= (string) ob_get_clean();
        }

        // The existing getDbConnection() stops with a plain-text message when the database is unreachable.
        $isDatabaseFailure = stripos($buffer, 'database') !== false;
        if (!headers_sent()) {
            http_response_code($isDatabaseFailure ? 503 : 500);
            header('Content-Type: application/json; charset=utf-8');
            header('Cache-Control: no-store');
        }
        echo json_encode([
            'success' => false,
            'message' => $isDatabaseFailure ? 'The database is currently unavailable.' : 'An unexpected server error occurred.',
            'data' => null,
        ]);
    });
}
