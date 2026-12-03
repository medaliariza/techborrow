<?php
/**
 * Equipment and category endpoints (read-only, any authenticated role).
 *
 * Listing mirrors instructor/equipment.php (archived items hidden; search on name,
 * code and category). Availability uses the existing
 * getEffectiveEquipmentAvailability() from includes/functions.php.
 */

if (!defined('TECHBORROW_API')) {
    http_response_code(404);
    exit;
}

const TECHBORROW_EQUIPMENT_SELECT = 'SELECT e.equipment_id, e.category_id, e.equipment_code, e.name, e.brand, e.model, e.total_quantity, e.available_quantity, e.`condition`, e.status, e.location, e.photo_url, e.updated_at, c.name AS category_name FROM equipment e LEFT JOIN categories c ON c.category_id = e.category_id';

function apiEquipmentIndex(): void
{
    apiAuthenticate();
    $db = apiDb();

    $search = apiString($_GET, 'search');
    $categoryParam = $_GET['category_id'] ?? null;
    $categoryId = null;
    if ($categoryParam !== null && $categoryParam !== '') {
        $categoryId = apiPositiveInt(is_string($categoryParam) ? $categoryParam : null);
        if ($categoryId === null) {
            apiValidationError(['category_id' => 'Must be a positive integer.']);
        }
    }
    if (strlen($search) > 100) {
        apiValidationError(['search' => 'Search must be 100 characters or fewer.']);
    }

    $sql = TECHBORROW_EQUIPMENT_SELECT . ' WHERE e.status != "archived"';
    $params = [];
    if ($search !== '') {
        $sql .= " AND (e.name LIKE :search_name ESCAPE '!' OR e.equipment_code LIKE :search_code ESCAPE '!' OR c.name LIKE :search_category ESCAPE '!')";
        // Treat % and _ typed by the user literally. '!' is used as the escape character because it works the same in MySQL and SQLite.
        $like = '%' . str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $search) . '%';
        $params['search_name'] = $like;
        $params['search_code'] = $like;
        $params['search_category'] = $like;
    }
    if ($categoryId !== null) {
        $sql .= ' AND e.category_id = :category_id';
        $params['category_id'] = $categoryId;
    }
    if (apiQueryBool('requestable_only')) {
        $sql .= ' AND e.status NOT IN ("maintenance", "unavailable", "archived") AND e.`condition` NOT IN ("damaged", "maintenance")';
    }
    $sql .= ' ORDER BY e.name';

    $stmt = $db->prepare($sql);
    $stmt->execute($params);

    apiSuccess('Equipment retrieved successfully.', array_map('apiEquipmentResource', $stmt->fetchAll()));
}

function apiEquipmentShow(int $id): void
{
    apiAuthenticate();
    $db = apiDb();

    $stmt = $db->prepare(TECHBORROW_EQUIPMENT_SELECT . ' WHERE e.equipment_id = :id LIMIT 1');
    $stmt->execute(['id' => $id]);
    $row = $stmt->fetch();
    if (!$row) {
        apiError(404, 'Equipment not found.');
    }

    // Optional date range (e.g. before submitting a request). Defaults to "now", as on equipment-details.php.
    $startInput = apiString($_GET, 'start_datetime');
    $dueInput = apiString($_GET, 'due_datetime');
    if ($startInput !== '' || $dueInput !== '') {
        $start = apiParseDateTime($startInput);
        $due = apiParseDateTime($dueInput);
        $errors = [];
        if ($start === null) {
            $errors['start_datetime'] = 'Use the format YYYY-MM-DDTHH:MM or YYYY-MM-DD HH:MM:SS.';
        }
        if ($due === null) {
            $errors['due_datetime'] = 'Use the format YYYY-MM-DDTHH:MM or YYYY-MM-DD HH:MM:SS.';
        }
        if (!$errors && strtotime($start) >= strtotime($due)) {
            $errors['due_datetime'] = 'The start date must be before the due date.';
        }
        if ($errors) {
            apiValidationError($errors);
        }
    } else {
        // "Now" comes from MySQL, the same clock that stamps requests and transactions
        // (PHP's date.timezone can differ from MySQL's on XAMPP).
        $now = $db->query('SELECT NOW() AS start_at, NOW() + INTERVAL 1 MINUTE AS due_at')->fetch();
        $start = (string) $now['start_at'];
        $due = (string) $now['due_at'];
    }

    $availability = getEffectiveEquipmentAvailability($db, $id, $start, $due);

    $resource = apiEquipmentResource($row);
    $resource['availability'] = [
        'start_datetime' => apiDateTime($start),
        'due_datetime' => apiDateTime($due),
        'available' => (int) $availability['available'],
        'total' => (int) $availability['total'],
        'is_available' => (int) $availability['available'] > 0,
        'message' => (string) $availability['message'],
    ];

    apiSuccess('Equipment retrieved successfully.', $resource);
}

function apiCategoriesIndex(): void
{
    apiAuthenticate();
    $db = apiDb();

    $rows = $db->query('SELECT c.category_id, c.name, c.description, COUNT(e.equipment_id) AS equipment_count FROM categories c LEFT JOIN equipment e ON e.category_id = c.category_id AND e.status != "archived" GROUP BY c.category_id, c.name, c.description ORDER BY c.name')->fetchAll();

    apiSuccess('Categories retrieved successfully.', array_map(static function (array $row): array {
        return [
            'category_id' => (int) $row['category_id'],
            'name' => (string) $row['name'],
            'description' => $row['description'] !== null ? (string) $row['description'] : null,
            'equipment_count' => (int) $row['equipment_count'],
        ];
    }, $rows));
}
