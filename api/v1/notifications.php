<?php
/**
 * Notifications (any authenticated role, own records only).
 * Marking as read mirrors actions/mark-notification-read.php
 * (UPDATE ... WHERE notification_id = :id AND user_id = :user_id).
 */

if (!defined('TECHBORROW_API')) {
    http_response_code(404);
    exit;
}

function apiNotificationsIndex(): void
{
    $user = apiAuthenticate();
    $db = apiDb();
    $userId = (int) $user['user_id'];

    $limit = apiQueryLimit('limit', 50, 200);
    $sql = 'SELECT * FROM notifications WHERE user_id = :user_id';
    if (apiQueryBool('unread_only')) {
        $sql .= ' AND is_read = 0';
    }
    $sql .= ' ORDER BY created_at DESC, notification_id DESC LIMIT :limit';

    $stmt = $db->prepare($sql);
    $stmt->bindValue('user_id', $userId, PDO::PARAM_INT);
    $stmt->bindValue('limit', $limit, PDO::PARAM_INT);
    $stmt->execute();

    $unread = $db->prepare('SELECT COUNT(*) FROM notifications WHERE user_id = :user_id AND is_read = 0');
    $unread->execute(['user_id' => $userId]);

    apiSuccess('Notifications retrieved successfully.', [
        'unread_count' => (int) $unread->fetchColumn(),
        'notifications' => array_map('apiNotificationResource', $stmt->fetchAll()),
    ]);
}

function apiNotificationsMarkRead(int $id): void
{
    $user = apiAuthenticate();
    $db = apiDb();
    $userId = (int) $user['user_id'];

    $stmt = $db->prepare('UPDATE notifications SET is_read = 1 WHERE notification_id = :id AND user_id = :user_id');
    $stmt->execute(['id' => $id, 'user_id' => $userId]);

    $fetch = $db->prepare('SELECT * FROM notifications WHERE notification_id = :id AND user_id = :user_id LIMIT 1');
    $fetch->execute(['id' => $id, 'user_id' => $userId]);
    $row = $fetch->fetch();
    if (!$row) {
        // Another user's notification is reported exactly like a missing one.
        apiError(404, 'Notification not found.');
    }

    apiSuccess('Notification marked as read.', apiNotificationResource($row));
}
