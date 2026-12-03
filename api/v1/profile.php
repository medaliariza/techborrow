<?php
/**
 * Profile endpoints (any authenticated role). PUT mirrors actions/update-profile.php:
 *  - full_name required (<= 150), email valid (<= 150) and unique;
 *  - department required (<= 150) for instructors only; ignored for other roles;
 *  - optional new_password: >= 8 characters and must equal confirm_password.
 * The web form does not ask for the current password, so neither does the API.
 * API-only addition: after a password change, the user's other API tokens are revoked.
 */

if (!defined('TECHBORROW_API')) {
    http_response_code(404);
    exit;
}

function apiProfileShow(): void
{
    $user = apiAuthenticate();
    apiSuccess('Profile retrieved successfully.', apiUserResource($user));
}

function apiProfileUpdate(): void
{
    $user = apiAuthenticate();
    $db = apiDb();
    $userId = (int) $user['user_id'];
    $body = apiRequestBody();

    $fullName = apiString($body, 'full_name');
    $email = apiString($body, 'email');
    $department = apiString($body, 'department');
    $newPassword = apiRawString($body, 'new_password');
    $confirmPassword = apiRawString($body, 'confirm_password');

    $errors = [];
    if ($fullName === '' || strlen($fullName) > 150) {
        $errors['full_name'] = 'Enter a valid name (150 characters or fewer).';
    }
    if (strlen($email) > 150 || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
        $errors['email'] = 'Enter a valid email address.';
    }
    if ($user['role'] === 'instructor' && ($department === '' || strlen($department) > 150)) {
        $errors['department'] = 'Enter a department with no more than 150 characters.';
    }
    if ($newPassword !== '' && (strlen($newPassword) < 8 || $newPassword !== $confirmPassword)) {
        $errors['new_password'] = 'New passwords must match and contain at least 8 characters.';
    }
    if ($errors) {
        apiValidationError($errors);
    }

    $emailCheck = $db->prepare('SELECT user_id FROM users WHERE email = :email AND user_id != :user_id LIMIT 1');
    $emailCheck->execute(['email' => $email, 'user_id' => $userId]);
    if ($emailCheck->fetch()) {
        apiError(409, 'That email address is already used by another account.');
    }

    $fields = ['full_name = :full_name', 'email = :email'];
    $parameters = ['full_name' => $fullName, 'email' => $email, 'user_id' => $userId];
    if ($user['role'] === 'instructor') {
        $fields[] = 'department = :department';
        $parameters['department'] = $department;
    }
    if ($newPassword !== '') {
        $fields[] = 'password_hash = :password_hash';
        $parameters['password_hash'] = password_hash($newPassword, PASSWORD_DEFAULT);
    }

    try {
        $update = $db->prepare('UPDATE users SET ' . implode(', ', $fields) . ' WHERE user_id = :user_id');
        $update->execute($parameters);
    } catch (PDOException $e) {
        if ($e->getCode() === '23000') {
            apiError(409, 'That email address is already used by another account.');
        }
        error_log('API profile update failed: ' . $e->getMessage());
        apiError(500, 'Your profile could not be updated. Please try again.');
    }

    $revoked = 0;
    if ($newPassword !== '') {
        $revoked = apiRevokeOtherTokens($db, $userId, $user['_token_id']);
    }

    $fresh = $db->prepare('SELECT * FROM users WHERE user_id = :id');
    $fresh->execute(['id' => $userId]);

    apiSuccess(
        $newPassword !== '' && $revoked > 0
            ? 'Your profile was updated successfully. Other signed-in devices were logged out.'
            : 'Your profile was updated successfully.',
        apiUserResource($fresh->fetch())
    );
}
