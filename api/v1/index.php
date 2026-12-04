<?php
/**
 * TechBorrow REST API v1 front controller.
 *
 * Reached through api/.htaccess (mod_rewrite):  /api/v1/<path>
 * Fallback without mod_rewrite (PATH_INFO):      /api/v1/index.php/<path>
 */

define('TECHBORROW_API', true);
require_once __DIR__ . '/../bootstrap.php';

apiHandleCors();

require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/dashboard.php';
require_once __DIR__ . '/equipment.php';
require_once __DIR__ . '/requests.php';
require_once __DIR__ . '/student-requests.php';
require_once __DIR__ . '/admin.php';
require_once __DIR__ . '/borrowed.php';
require_once __DIR__ . '/announcements.php';
require_once __DIR__ . '/notifications.php';
require_once __DIR__ . '/profile.php';

/**
 * Route table: [method, pattern, handler]. {id} matches a positive integer.
 * Keep in sync with api/openapi.yaml.
 */
$routes = [
    ['POST', '/auth/login', 'apiAuthLogin'],
    ['POST', '/auth/register', 'apiAuthRegister'],
    ['POST', '/auth/logout', 'apiAuthLogout'],
    ['GET', '/auth/me', 'apiAuthMe'],

    ['GET', '/dashboard', 'apiDashboard'],

    ['GET', '/equipment', 'apiEquipmentIndex'],
    ['GET', '/equipment/{id}', 'apiEquipmentShow'],
    ['GET', '/categories', 'apiCategoriesIndex'],

    ['GET', '/requests', 'apiRequestsIndex'],
    ['POST', '/requests', 'apiRequestsStore'],
    ['GET', '/requests/{id}', 'apiRequestsShow'],

    // Public student borrowing (same flow as student-borrow.php, no account needed).
    ['GET', '/student-requests/equipment', 'apiStudentEquipmentIndex'],
    ['POST', '/student-requests', 'apiStudentRequestsStore'],

    ['GET', '/my-borrowed-items', 'apiBorrowedItems'],
    ['GET', '/return-history', 'apiReturnHistory'],

    ['GET', '/announcements', 'apiAnnouncementsIndex'],

    ['GET', '/notifications', 'apiNotificationsIndex'],
    ['POST', '/notifications/{id}/read', 'apiNotificationsMarkRead'],

    ['GET', '/profile', 'apiProfileShow'],
    ['PUT', '/profile', 'apiProfileUpdate'],

    // Admin (role admin only) - same rules as the admin web pages.
    ['GET', '/admin/equipment', 'apiAdminEquipmentIndex'],
    ['POST', '/admin/equipment', 'apiAdminEquipmentCreate'],
    ['POST', '/admin/equipment/{id}', 'apiAdminEquipmentUpdate'],
    ['DELETE', '/admin/equipment/{id}', 'apiAdminEquipmentDelete'],
    ['POST', '/admin/categories', 'apiAdminCategoryCreate'],
    ['GET', '/admin/requests', 'apiAdminRequestsIndex'],
    ['GET', '/admin/requests/{id}', 'apiAdminRequestsShow'],
    ['GET', '/admin/requests/{id}/photo', 'apiAdminRequestPhoto'],
    ['POST', '/admin/requests/{id}/review', 'apiAdminRequestReview'],
    ['POST', '/admin/requests/{id}/release', 'apiAdminRequestRelease'],
    ['GET', '/admin/returns', 'apiAdminReturnsIndex'],
    ['POST', '/admin/returns/{id}', 'apiAdminReturnProcess'],
    ['GET', '/admin/maintenance', 'apiAdminMaintenanceIndex'],
    ['POST', '/admin/maintenance', 'apiAdminMaintenanceCreate'],
    ['PUT', '/admin/maintenance/{id}', 'apiAdminMaintenanceUpdate'],
    ['GET', '/admin/users', 'apiAdminUsersIndex'],
    ['PUT', '/admin/users/{id}/status', 'apiAdminUserStatus'],
    ['GET', '/admin/reports', 'apiAdminReports'],
    ['POST', '/admin/announcements', 'apiAdminAnnouncementCreate'],
    ['PUT', '/admin/announcements/{id}', 'apiAdminAnnouncementUpdate'],
    ['DELETE', '/admin/announcements/{id}', 'apiAdminAnnouncementDelete'],
];

function apiResolvePath(): string
{
    $uri = (string) parse_url((string) ($_SERVER['REQUEST_URI'] ?? '/'), PHP_URL_PATH);
    $uri = rawurldecode($uri);

    if (preg_match('#/api/v1(?:/index\.php)?(/.*)?$#', $uri, $matches)) {
        $path = $matches[1] ?? '/';
    } elseif (!empty($_SERVER['PATH_INFO'])) {
        $path = (string) $_SERVER['PATH_INFO'];
    } else {
        $path = '/';
    }

    $path = '/' . trim($path, '/');
    return $path;
}

$method = strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'));
$path = apiResolvePath();

if ($path === '/') {
    apiSuccess('TechBorrow API v1 is running.', [
        'name' => 'TechBorrow API',
        'version' => 'v1',
        'environment' => apiConfig('environment'),
        'documentation' => apiIsDevelopment() || !empty(apiConfig('docs')['enabled_in_production']) ? apiAppBaseUrl() . '/api/docs' : null,
    ]);
}

$allowedMethods = [];
foreach ($routes as [$routeMethod, $pattern, $handler]) {
    $regex = '#^' . str_replace('\{id\}', '([1-9][0-9]{0,9})', preg_quote($pattern, '#')) . '$#';
    if (!preg_match($regex, $path, $params)) {
        continue;
    }

    if ($routeMethod !== $method && !($routeMethod === 'GET' && $method === 'HEAD')) {
        $allowedMethods[] = $routeMethod;
        continue;
    }

    array_shift($params);
    $handler(...array_map('intval', $params));
    // Handlers always respond; reaching here is a programming error.
    apiError(500, 'The endpoint did not produce a response.');
}

if ($allowedMethods) {
    apiError(405, 'Method ' . $method . ' is not allowed for this endpoint.', null, [
        'Allow' => implode(', ', array_unique(array_merge($allowedMethods, ['OPTIONS']))),
    ]);
}

apiError(404, 'Endpoint not found.');
