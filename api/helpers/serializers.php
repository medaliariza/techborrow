<?php
/**
 * Convert database rows into public API objects. Sensitive columns (password_hash,
 * student_face_path, serial numbers, internal user IDs of other users) are never
 * included.
 */

if (!defined('TECHBORROW_API')) {
    http_response_code(404);
    exit;
}

function apiDateTime($value): ?string
{
    if ($value === null || $value === '') {
        return null;
    }
    return str_replace(' ', 'T', (string) $value);
}

function apiUserResource(array $user): array
{
    return [
        'user_id' => (int) $user['user_id'],
        'full_name' => (string) $user['full_name'],
        'email' => (string) $user['email'],
        'role' => (string) $user['role'],
        'role_label' => getRoleLabel($user['role']),
        'department' => $user['department'] !== null ? (string) $user['department'] : null,
        'student_number' => $user['role'] === 'student' && $user['student_number'] !== null ? (string) $user['student_number'] : null,
        'account_status' => (string) $user['account_status'],
        'created_at' => apiDateTime($user['created_at']),
    ];
}

function apiPhotoUrl(?string $photoPath): ?string
{
    if ($photoPath === null || trim($photoPath) === '') {
        return null;
    }
    if (preg_match('#^https?://#i', $photoPath)) {
        return $photoPath;
    }
    return apiAppBaseUrl() . '/' . ltrim($photoPath, '/');
}

/** Mirrors the "blocked" rule used by instructor/request-form.php. */
function apiEquipmentIsRequestable(array $row): bool
{
    return !in_array($row['status'], ['maintenance', 'unavailable', 'archived'], true)
        && !in_array($row['condition'], ['damaged', 'maintenance'], true);
}

function apiEquipmentResource(array $row): array
{
    return [
        'equipment_id' => (int) $row['equipment_id'],
        'equipment_code' => (string) $row['equipment_code'],
        'name' => (string) $row['name'],
        'brand' => $row['brand'] !== null ? (string) $row['brand'] : null,
        'model' => $row['model'] !== null ? (string) $row['model'] : null,
        'category' => $row['category_id'] !== null ? [
            'category_id' => (int) $row['category_id'],
            'name' => $row['category_name'] !== null ? (string) $row['category_name'] : null,
        ] : null,
        'total_quantity' => (int) $row['total_quantity'],
        'available_quantity' => (int) $row['available_quantity'],
        'condition' => (string) $row['condition'],
        'status' => (string) $row['status'],
        'location' => $row['location'] !== null ? (string) $row['location'] : null,
        'photo_url' => apiPhotoUrl($row['photo_url']),
        'is_requestable' => apiEquipmentIsRequestable($row),
        'updated_at' => apiDateTime($row['updated_at'] ?? null),
    ];
}

function apiNotificationResource(array $row): array
{
    return [
        'notification_id' => (int) $row['notification_id'],
        'title' => (string) $row['title'],
        'message' => (string) $row['message'],
        'is_read' => (int) $row['is_read'] === 1,
        'created_at' => apiDateTime($row['created_at']),
    ];
}

function apiAnnouncementResource(array $row): array
{
    return [
        'announcement_id' => (int) $row['announcement_id'],
        'title' => (string) $row['title'],
        'message' => (string) $row['message'],
        'created_by_name' => (string) $row['created_by_name'],
        'created_at' => apiDateTime($row['created_at']),
    ];
}

function apiRequestSummaryResource(array $row): array
{
    return [
        'request_id' => (int) $row['request_id'],
        'purpose' => (string) $row['purpose'],
        // Stored in borrowing_requests.activity_name; labelled "Location / Room" in the web app.
        'location_room' => (string) $row['activity_name'],
        'start_datetime' => apiDateTime($row['start_datetime']),
        'due_datetime' => apiDateTime($row['due_datetime']),
        'status' => (string) $row['status'],
        'created_at' => apiDateTime($row['created_at']),
        'updated_at' => apiDateTime($row['updated_at'] ?? null),
    ];
}
