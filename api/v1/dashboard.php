<?php
/**
 * Dashboard endpoint. Mirrors instructor/dashboard.php for instructors and
 * admin/dashboard.php (getDashboardStats) for admins. Students have no
 * dashboard in the web app (they are sent to the public request form), so they
 * receive 403.
 */

if (!defined('TECHBORROW_API')) {
    http_response_code(404);
    exit;
}

function apiRecentAnnouncements(PDO $db, int $limit): array
{
    $stmt = $db->prepare('SELECT a.announcement_id, a.title, a.message, a.created_at, u.full_name AS created_by_name FROM announcements a JOIN users u ON u.user_id = a.created_by ORDER BY a.created_at DESC, a.announcement_id DESC LIMIT :limit');
    $stmt->bindValue('limit', $limit, PDO::PARAM_INT);
    $stmt->execute();
    return array_map('apiAnnouncementResource', $stmt->fetchAll());
}

function apiDashboard(): void
{
    $user = apiAuthenticate();
    $db = apiDb();
    apiRequireRole($user, ['instructor', 'admin']);
    $userId = (int) $user['user_id'];

    $unread = $db->prepare('SELECT COUNT(*) FROM notifications WHERE user_id = :user_id AND is_read = 0');
    $unread->execute(['user_id' => $userId]);
    $unreadCount = (int) $unread->fetchColumn();

    if ($user['role'] === 'admin') {
        $recent = $db->query('SELECT r.request_id, r.purpose, r.activity_name, r.start_datetime, r.due_datetime, r.status, r.created_at, r.updated_at, u.full_name AS requester_name FROM borrowing_requests r JOIN users u ON u.user_id = r.user_id ORDER BY r.created_at DESC LIMIT 5')->fetchAll();
        apiSuccess('Dashboard retrieved successfully.', [
            'role' => 'admin',
            'stats' => getDashboardStats($db),
            'unread_notifications' => $unreadCount,
            'recent_requests' => array_map(static function (array $row): array {
                return apiRequestSummaryResource($row) + ['requester_name' => (string) $row['requester_name']];
            }, $recent),
            'announcements' => apiRecentAnnouncements($db, 5),
        ]);
    }

    $count = static function (string $sql) use ($db, $userId): int {
        $stmt = $db->prepare($sql);
        $stmt->execute(['user_id' => $userId]);
        return (int) $stmt->fetchColumn();
    };

    $stats = [
        'pending' => $count('SELECT COUNT(*) FROM borrowing_requests WHERE user_id = :user_id AND status = "pending"'),
        'approved' => $count('SELECT COUNT(*) FROM borrowing_requests WHERE user_id = :user_id AND status = "approved"'),
        'borrowed' => $count('SELECT COUNT(*) FROM borrow_transactions WHERE user_id = :user_id AND status = "borrowed"'),
        'returned' => $count('SELECT COUNT(*) FROM borrow_transactions WHERE user_id = :user_id AND status = "returned"'),
        'overdue' => $count('SELECT COUNT(*) FROM borrow_transactions WHERE user_id = :user_id AND status IN ("borrowed", "overdue") AND expected_return_datetime < NOW()'),
    ];

    $recentRequests = $db->prepare('SELECT * FROM borrowing_requests WHERE user_id = :user_id ORDER BY created_at DESC LIMIT 5');
    $recentRequests->execute(['user_id' => $userId]);

    $recentNotifications = $db->prepare('SELECT * FROM notifications WHERE user_id = :user_id ORDER BY created_at DESC LIMIT 5');
    $recentNotifications->execute(['user_id' => $userId]);

    apiSuccess('Dashboard retrieved successfully.', [
        'role' => 'instructor',
        'stats' => $stats,
        'unread_notifications' => $unreadCount,
        'recent_requests' => array_map('apiRequestSummaryResource', $recentRequests->fetchAll()),
        'recent_notifications' => array_map('apiNotificationResource', $recentNotifications->fetchAll()),
        'announcements' => apiRecentAnnouncements($db, 5),
    ]);
}
