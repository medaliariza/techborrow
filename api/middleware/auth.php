<?php
/**
 * Bearer-token authentication for the mobile API.
 *
 * - Tokens are 256-bit values from random_bytes(), prefixed "tb_".
 * - Only the SHA-256 hash is stored (api_tokens.token_hash); the plain token is
 *   returned to the client once at login and never stored or logged.
 * - Expiry and revocation are evaluated by MySQL (NOW()) to avoid PHP/MySQL
 *   timezone drift.
 * - Every request re-checks that the account is still active, mirroring
 *   currentUser() in includes/functions.php.
 */

if (!defined('TECHBORROW_API')) {
    http_response_code(404);
    exit;
}

const TECHBORROW_TOKEN_PREFIX = 'tb_';

function apiHashToken(string $plainToken): string
{
    return hash('sha256', $plainToken);
}

/**
 * Creates a token for the user and returns [plainToken, row].
 */
function apiIssueToken(PDO $db, int $userId, ?string $deviceName): array
{
    $ttlHours = max(1, (int) apiConfig('token_ttl_hours'));
    $plain = TECHBORROW_TOKEN_PREFIX . bin2hex(random_bytes(32));

    // Housekeeping: drop this user's long-dead tokens.
    $cleanup = $db->prepare('DELETE FROM api_tokens WHERE user_id = :user_id AND ((revoked_at IS NOT NULL AND revoked_at < NOW() - INTERVAL 30 DAY) OR expires_at < NOW() - INTERVAL 30 DAY)');
    $cleanup->execute(['user_id' => $userId]);

    $insert = $db->prepare('INSERT INTO api_tokens (user_id, token_hash, device_name, created_at, expires_at) VALUES (:user_id, :token_hash, :device_name, NOW(), NOW() + INTERVAL :ttl HOUR)');
    $insert->bindValue('user_id', $userId, PDO::PARAM_INT);
    $insert->bindValue('token_hash', apiHashToken($plain));
    $insert->bindValue('device_name', $deviceName !== null && $deviceName !== '' ? $deviceName : null, $deviceName ? PDO::PARAM_STR : PDO::PARAM_NULL);
    $insert->bindValue('ttl', $ttlHours, PDO::PARAM_INT);
    $insert->execute();
    $tokenId = (int) $db->lastInsertId();

    // Limit concurrent sessions per user: revoke the oldest active tokens beyond the limit.
    $maxActive = max(1, (int) apiConfig('max_active_tokens_per_user'));
    $active = $db->prepare('SELECT token_id FROM api_tokens WHERE user_id = :user_id AND revoked_at IS NULL AND expires_at > NOW() ORDER BY created_at DESC, token_id DESC');
    $active->execute(['user_id' => $userId]);
    $activeIds = array_map('intval', $active->fetchAll(PDO::FETCH_COLUMN));
    $excess = array_slice($activeIds, $maxActive);
    if ($excess) {
        $placeholders = implode(',', array_fill(0, count($excess), '?'));
        $revoke = $db->prepare('UPDATE api_tokens SET revoked_at = NOW() WHERE token_id IN (' . $placeholders . ')');
        $revoke->execute($excess);
    }

    $row = $db->prepare('SELECT token_id, created_at, expires_at, NOW() AS now_at FROM api_tokens WHERE token_id = :id');
    $row->execute(['id' => $tokenId]);
    $token = $row->fetch();
    // Seconds until expiry, measured on the database clock (portable: MySQL and SQLite).
    $token['expires_in'] = max(0, strtotime((string) $token['expires_at']) - strtotime((string) $token['now_at']));
    unset($token['now_at']);

    return [$plain, $token];
}

/**
 * Authenticates the request (header and token format are validated before any
 * database access). On success returns the user row (with
 * '_token_id' added). On failure sends a 401 JSON response and exits.
 */
function apiAuthenticate(): array
{
    $challenge = ['WWW-Authenticate' => 'Bearer realm="TechBorrow API"'];
    $header = apiAuthorizationHeader();

    if ($header === '') {
        apiError(401, 'Authentication token is missing. Send "Authorization: Bearer <token>".', null, $challenge);
    }

    if (!preg_match('/^Bearer\s+(tb_[a-f0-9]{64})$/i', $header, $matches)) {
        apiError(401, 'Invalid authentication token.', null, ['WWW-Authenticate' => 'Bearer realm="TechBorrow API", error="invalid_token"']);
    }

    // The token format is checked before the database is touched.
    $db = apiDb();
    $stmt = $db->prepare('SELECT t.token_id, t.revoked_at, (t.expires_at <= NOW()) AS is_expired, u.* FROM api_tokens t JOIN users u ON u.user_id = t.user_id WHERE t.token_hash = :hash LIMIT 1');
    $stmt->execute(['hash' => apiHashToken(strtolower($matches[1]))]);
    $row = $stmt->fetch();

    $invalid = ['WWW-Authenticate' => 'Bearer realm="TechBorrow API", error="invalid_token"'];
    if (!$row) {
        apiError(401, 'Invalid authentication token.', null, $invalid);
    }
    if ($row['revoked_at'] !== null) {
        apiError(401, 'Authentication token has been revoked. Please log in again.', null, $invalid);
    }
    if ((int) $row['is_expired'] === 1) {
        apiError(401, 'Authentication token has expired. Please log in again.', null, $invalid);
    }
    if ($row['account_status'] !== 'active') {
        apiError(401, 'This account is not active.', null, $invalid);
    }

    // Record usage (at most once a minute per token to limit writes).
    $touch = $db->prepare('UPDATE api_tokens SET last_used_at = NOW() WHERE token_id = :id AND (last_used_at IS NULL OR last_used_at < NOW() - INTERVAL 1 MINUTE)');
    $touch->execute(['id' => $row['token_id']]);

    $user = $row;
    $user['_token_id'] = (int) $row['token_id'];
    unset($user['token_id'], $user['revoked_at'], $user['is_expired']);

    return $user;
}

/** Sends 403 unless the user's role is one of $roles. */
function apiRequireRole(array $user, array $roles): void
{
    if (!in_array($user['role'], $roles, true)) {
        apiError(403, 'Your role (' . $user['role'] . ') is not allowed to access this resource.');
    }
}

function apiRevokeToken(PDO $db, int $tokenId): void
{
    $stmt = $db->prepare('UPDATE api_tokens SET revoked_at = NOW() WHERE token_id = :id AND revoked_at IS NULL');
    $stmt->execute(['id' => $tokenId]);
}

function apiRevokeOtherTokens(PDO $db, int $userId, int $keepTokenId): int
{
    $stmt = $db->prepare('UPDATE api_tokens SET revoked_at = NOW() WHERE user_id = :user_id AND token_id != :keep AND revoked_at IS NULL');
    $stmt->execute(['user_id' => $userId, 'keep' => $keepTokenId]);
    return $stmt->rowCount();
}
