<?php
/**
 * Announcements (any authenticated role), mirroring announcements.php.
 */

if (!defined('TECHBORROW_API')) {
    http_response_code(404);
    exit;
}

function apiAnnouncementsIndex(): void
{
    apiAuthenticate();
    $db = apiDb();

    $limit = apiQueryLimit('limit', 100, 100);
    apiSuccess('Announcements retrieved successfully.', apiRecentAnnouncements($db, $limit));
}
