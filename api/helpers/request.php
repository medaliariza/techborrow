<?php
/**
 * Request parsing and validation helpers.
 */

if (!defined('TECHBORROW_API')) {
    http_response_code(404);
    exit;
}

const TECHBORROW_API_MAX_BODY_BYTES = 1048576; // 1 MB

/**
 * Returns the decoded request body. JSON is the documented format; form-encoded
 * bodies (application/x-www-form-urlencoded, multipart/form-data) are accepted too.
 */
function apiRequestBody(): array
{
    static $body = null;
    if ($body !== null) {
        return $body;
    }

    $contentType = strtolower((string) ($_SERVER['CONTENT_TYPE'] ?? $_SERVER['HTTP_CONTENT_TYPE'] ?? ''));
    $method = $_SERVER['REQUEST_METHOD'] ?? 'GET';

    if ($method === 'POST' && (strpos($contentType, 'application/x-www-form-urlencoded') === 0 || strpos($contentType, 'multipart/form-data') === 0)) {
        $body = $_POST;
        return $body;
    }

    $raw = file_get_contents('php://input', false, null, 0, TECHBORROW_API_MAX_BODY_BYTES + 1);
    if ($raw === false || trim($raw) === '') {
        $body = [];
        return $body;
    }

    if (strlen($raw) > TECHBORROW_API_MAX_BODY_BYTES) {
        apiError(413, 'The request body is too large.');
    }

    if (strpos($contentType, 'application/x-www-form-urlencoded') === 0) {
        parse_str($raw, $parsed);
        $body = is_array($parsed) ? $parsed : [];
        return $body;
    }

    $decoded = json_decode($raw, true);
    if (json_last_error() !== JSON_ERROR_NONE || !is_array($decoded)) {
        apiError(400, 'The request body must be a valid JSON object.');
    }

    $body = $decoded;
    return $body;
}

/** Returns a trimmed string field, or '' if missing / not a string. */
function apiString(array $source, string $key): string
{
    $value = $source[$key] ?? '';
    if (is_int($value) || is_float($value)) {
        $value = (string) $value;
    }
    return is_string($value) ? trim($value) : '';
}

/** Returns a raw (untrimmed) string field, used for passwords. */
function apiRawString(array $source, string $key): string
{
    $value = $source[$key] ?? '';
    return is_string($value) ? $value : '';
}

function apiPositiveInt($value): ?int
{
    if (is_int($value)) {
        return $value > 0 ? $value : null;
    }
    if (is_string($value) && preg_match('/^[0-9]{1,10}$/', $value)) {
        $int = (int) $value;
        return $int > 0 ? $int : null;
    }
    return null;
}

function apiQueryBool(string $key): bool
{
    $value = $_GET[$key] ?? null;
    if (!is_string($value)) {
        return false;
    }
    return in_array(strtolower($value), ['1', 'true', 'yes'], true);
}

function apiQueryLimit(string $key, int $default, int $max): int
{
    $value = $_GET[$key] ?? null;
    if ($value === null || $value === '') {
        return $default;
    }
    $int = apiPositiveInt(is_string($value) ? $value : null);
    if ($int === null) {
        apiValidationError([$key => 'Must be a positive integer.']);
    }
    return min($int, $max);
}

/**
 * Parses a date-time value. Accepted formats: "Y-m-d H:i:s", "Y-m-d H:i",
 * "Y-m-d\TH:i" (the web form's datetime-local format) and "Y-m-d\TH:i:s".
 * Returns a MySQL DATETIME string or null if invalid.
 */
function apiParseDateTime(string $value): ?string
{
    if ($value === '') {
        return null;
    }

    foreach (['!Y-m-d H:i:s', '!Y-m-d H:i', '!Y-m-d\TH:i', '!Y-m-d\TH:i:s'] as $format) {
        $date = DateTimeImmutable::createFromFormat($format, $value);
        $errors = DateTimeImmutable::getLastErrors();
        $clean = $errors === false || ($errors['warning_count'] === 0 && $errors['error_count'] === 0);
        if ($date && $clean && $date->format(substr($format, 1)) === $value) {
            return $date->format('Y-m-d H:i:s');
        }
    }

    return null;
}

/** Reads the bearer token from the Authorization header (never logged). */
function apiAuthorizationHeader(): string
{
    $candidates = [
        $_SERVER['HTTP_AUTHORIZATION'] ?? null,
        $_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ?? null,
    ];

    if (function_exists('getallheaders')) {
        foreach ((array) getallheaders() as $name => $value) {
            if (strcasecmp((string) $name, 'Authorization') === 0) {
                $candidates[] = $value;
            }
        }
    }

    foreach ($candidates as $candidate) {
        if (is_string($candidate) && trim($candidate) !== '') {
            return trim($candidate);
        }
    }

    return '';
}

/** Absolute base URL of the TechBorrow web root, e.g. http://192.168.1.20/techborrow */
function apiAppBaseUrl(): string
{
    $https = (!empty($_SERVER['HTTPS']) && strtolower((string) $_SERVER['HTTPS']) !== 'off')
        || (string) ($_SERVER['SERVER_PORT'] ?? '') === '443';
    $scheme = $https ? 'https' : 'http';
    $host = (string) ($_SERVER['HTTP_HOST'] ?? 'localhost');
    if (!preg_match('/^[A-Za-z0-9.\-]+(:[0-9]{1,5})?$|^\[[0-9a-fA-F:]+\](:[0-9]{1,5})?$/', $host)) {
        $host = 'localhost';
    }

    $script = str_replace('\\', '/', (string) ($_SERVER['SCRIPT_NAME'] ?? ''));
    $apiPosition = strpos($script, '/api/');
    $basePath = $apiPosition === false ? '' : substr($script, 0, $apiPosition);

    return $scheme . '://' . $host . $basePath;
}
