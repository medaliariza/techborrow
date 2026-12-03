<?php
/**
 * Authentication endpoints.
 *
 * Login rules mirror index.php: email + password, password_verify(), and only
 * accounts with account_status = 'active' may sign in.
 * Registration rules mirror register.php: public self-registration creates an
 * active *instructor* account (password >= 6 characters, must match confirmation).
 */

if (!defined('TECHBORROW_API')) {
    http_response_code(404);
    exit;
}

function apiAuthLogin(): void
{
    $body = apiRequestBody();
    $email = apiString($body, 'email');
    $password = apiRawString($body, 'password');
    $deviceName = apiString($body, 'device_name');

    $errors = [];
    if ($email === '') {
        $errors['email'] = 'Email is required.';
    }
    if ($password === '') {
        $errors['password'] = 'Password is required.';
    }
    if (strlen($deviceName) > 100) {
        $errors['device_name'] = 'Device name must be 100 characters or fewer.';
    }
    if ($errors) {
        apiValidationError($errors, 'Email and password are required.');
    }

    $db = apiDb();
    $stmt = $db->prepare('SELECT * FROM users WHERE email = :email LIMIT 1');
    $stmt->execute(['email' => $email]);
    $user = $stmt->fetch();

    // Verify against a dummy hash when the user does not exist to keep timing similar.
    $hash = $user ? (string) $user['password_hash'] : '$2y$10$N.LkZB6EUmRYd184gPWB9egUa8qMqQ89onDqRtPizbWdYiiaFZfRi';
    $passwordOk = password_verify($password, $hash);

    if (!$user || !$passwordOk || $user['account_status'] !== 'active') {
        apiError(401, 'Invalid login credentials or inactive account.');
    }

    [$token, $tokenRow] = apiIssueToken($db, (int) $user['user_id'], $deviceName !== '' ? $deviceName : null);

    apiSuccess('Login successful.', [
        'token' => $token,
        'token_type' => 'Bearer',
        'expires_at' => apiDateTime($tokenRow['expires_at']),
        'expires_in' => (int) $tokenRow['expires_in'],
        'user' => apiUserResource($user),
    ]);
}

function apiAuthRegister(): void
{
    $body = apiRequestBody();
    $fullName = apiString($body, 'full_name');
    $email = strtolower(apiString($body, 'email'));
    $department = apiString($body, 'department');
    $password = apiRawString($body, 'password');
    $confirm = apiRawString($body, 'confirm_password');

    // Same checks and messages as register.php.
    $errors = [];
    if ($fullName === '') {
        $errors['full_name'] = 'Full name is required.';
    } elseif (strlen($fullName) > 150) {
        $errors['full_name'] = 'Full name must be 150 characters or fewer.';
    }
    if ($email === '') {
        $errors['email'] = 'Email is required.';
    } elseif (!filter_var($email, FILTER_VALIDATE_EMAIL) || strlen($email) > 150) {
        $errors['email'] = 'Please enter a valid email address.';
    }
    if ($department === '') {
        $errors['department'] = 'Department is required.';
    } elseif (strlen($department) > 150) {
        $errors['department'] = 'Department must be 150 characters or fewer.';
    }
    if ($password === '') {
        $errors['password'] = 'Password is required.';
    } elseif (strlen($password) < 6) {
        $errors['password'] = 'Password must be at least 6 characters long.';
    }
    if ($password !== $confirm) {
        $errors['confirm_password'] = 'Passwords do not match.';
    }
    if ($errors) {
        apiValidationError($errors);
    }

    $db = apiDb();
    $exists = $db->prepare('SELECT user_id FROM users WHERE email = :email LIMIT 1');
    $exists->execute(['email' => $email]);
    if ($exists->fetch()) {
        apiError(409, 'An account with this email already exists.');
    }

    try {
        $stmt = $db->prepare('INSERT INTO users (full_name, email, password_hash, role, department, account_status, created_at) VALUES (:name, :email, :password_hash, :role, :department, :status, NOW())');
        $stmt->execute([
            'name' => $fullName,
            'email' => $email,
            'password_hash' => password_hash($password, PASSWORD_DEFAULT),
            'role' => 'instructor',
            'department' => $department,
            'status' => 'active',
        ]);
    } catch (PDOException $e) {
        if ($e->getCode() === '23000') {
            apiError(409, 'An account with this email already exists.');
        }
        throw $e;
    }

    $user = $db->prepare('SELECT * FROM users WHERE user_id = :id');
    $user->execute(['id' => (int) $db->lastInsertId()]);

    apiSuccess('Account created. You can now log in.', apiUserResource($user->fetch()), 201);
}

function apiAuthLogout(): void
{
    $user = apiAuthenticate();
    $db = apiDb();
    apiRevokeToken($db, $user['_token_id']);
    apiSuccess('Logged out. The token has been revoked.', null);
}

function apiAuthMe(): void
{
    $user = apiAuthenticate();
    apiSuccess('Authenticated user retrieved successfully.', apiUserResource($user));
}
