<?php
/**
 * Borrowing request endpoints (instructor role, own records only).
 *
 * POST /requests applies the same rules as actions/submit-request.php:
 *  - purpose, location_room, start_datetime, due_datetime and at least one item are required;
 *  - location_room is at most 255 characters; start must be before due;
 *  - repeated equipment IDs in one request are merged by summing their quantities;
 *  - each item must be available for the period according to getEffectiveEquipmentAvailability();
 *  - the request is stored as "pending" with quantity_approved = 0, and the same
 *    "Borrowing request submitted" notification is created, all in one transaction.
 *
 * Cancelling is not offered: the web application has no cancellation workflow
 * (no code path sets status = 'cancelled'), so the API does not invent one.
 */

if (!defined('TECHBORROW_API')) {
    http_response_code(404);
    exit;
}

const TECHBORROW_REQUEST_STATUSES = ['pending', 'approved', 'borrowed', 'returned', 'unavailable', 'cancelled'];
const TECHBORROW_MAX_REQUEST_ITEMS = 50;

/** Loads items for the given request IDs, grouped by request_id. */
function apiLoadRequestItems(PDO $db, array $requestIds): array
{
    if (!$requestIds) {
        return [];
    }
    $placeholders = implode(',', array_fill(0, count($requestIds), '?'));
    $stmt = $db->prepare('SELECT ri.request_id, ri.request_item_id, ri.equipment_id, ri.quantity_requested, ri.quantity_approved, e.equipment_code, e.name AS equipment_name FROM request_items ri JOIN equipment e ON e.equipment_id = ri.equipment_id WHERE ri.request_id IN (' . $placeholders . ') ORDER BY ri.request_item_id');
    $stmt->execute(array_values($requestIds));

    $grouped = [];
    foreach ($stmt->fetchAll() as $row) {
        $grouped[(int) $row['request_id']][] = [
            'request_item_id' => (int) $row['request_item_id'],
            'equipment_id' => (int) $row['equipment_id'],
            'equipment_code' => (string) $row['equipment_code'],
            'equipment_name' => (string) $row['equipment_name'],
            'quantity_requested' => (int) $row['quantity_requested'],
            'quantity_approved' => (int) $row['quantity_approved'],
        ];
    }
    return $grouped;
}

function apiRequestsIndex(): void
{
    $user = apiAuthenticate();
    $db = apiDb();
    apiRequireRole($user, ['instructor']);

    $status = apiString($_GET, 'status');
    if ($status !== '' && !in_array($status, TECHBORROW_REQUEST_STATUSES, true)) {
        apiValidationError(['status' => 'Must be one of: ' . implode(', ', TECHBORROW_REQUEST_STATUSES) . '.']);
    }

    $sql = 'SELECT * FROM borrowing_requests WHERE user_id = :user_id';
    $params = ['user_id' => (int) $user['user_id']];
    if ($status !== '') {
        $sql .= ' AND status = :status';
        $params['status'] = $status;
    }
    $sql .= ' ORDER BY created_at DESC, request_id DESC';

    $stmt = $db->prepare($sql);
    $stmt->execute($params);
    $rows = $stmt->fetchAll();

    $items = apiLoadRequestItems($db, array_map(static function (array $row): int {
        return (int) $row['request_id'];
    }, $rows));

    apiSuccess('Borrowing requests retrieved successfully.', array_map(static function (array $row) use ($items): array {
        return apiRequestSummaryResource($row) + ['items' => $items[(int) $row['request_id']] ?? []];
    }, $rows));
}

/** Fetches a request owned by $userId and builds the detailed resource; null if not found / not owned. */
function apiFindOwnedRequest(PDO $db, int $requestId, int $userId): ?array
{
    // Ownership is part of the query: another user's request is indistinguishable from a missing one.
    $stmt = $db->prepare('SELECT * FROM borrowing_requests WHERE request_id = :id AND user_id = :user_id LIMIT 1');
    $stmt->execute(['id' => $requestId, 'user_id' => $userId]);
    $row = $stmt->fetch();
    if (!$row) {
        return null;
    }

    $items = apiLoadRequestItems($db, [$requestId]);

    $review = $db->prepare('SELECT decision, reason, reviewed_at FROM request_reviews WHERE request_id = :id ORDER BY reviewed_at DESC LIMIT 1');
    $review->execute(['id' => $requestId]);
    $reviewRow = $review->fetch();

    $resource = apiRequestSummaryResource($row);
    $resource['items'] = $items[$requestId] ?? [];
    $resource['review'] = $reviewRow ? [
        'decision' => (string) $reviewRow['decision'],
        'reason' => $reviewRow['reason'] !== null && $reviewRow['reason'] !== '' ? (string) $reviewRow['reason'] : null,
        'reviewed_at' => apiDateTime($reviewRow['reviewed_at']),
    ] : null;

    return $resource;
}

function apiRequestsShow(int $id): void
{
    $user = apiAuthenticate();
    $db = apiDb();
    apiRequireRole($user, ['instructor']);

    $resource = apiFindOwnedRequest($db, $id, (int) $user['user_id']);
    if ($resource === null) {
        apiError(404, 'Borrowing request not found.');
    }

    apiSuccess('Borrowing request retrieved successfully.', $resource);
}

function apiRequestsStore(): void
{
    $user = apiAuthenticate();
    $db = apiDb();
    apiRequireRole($user, ['instructor']);

    $body = apiRequestBody();
    $purpose = apiString($body, 'purpose');
    // The web form field is "location_room" (stored in activity_name); "activity_name" is accepted as an alias like the web handler.
    $locationRoom = apiString($body, 'location_room');
    if ($locationRoom === '') {
        $locationRoom = apiString($body, 'activity_name');
    }
    $startInput = apiString($body, 'start_datetime');
    $dueInput = apiString($body, 'due_datetime');
    $rawItems = $body['items'] ?? null;

    $errors = [];
    if ($purpose === '') {
        $errors['purpose'] = 'Purpose is required.';
    } elseif (strlen($purpose) > 255) {
        $errors['purpose'] = 'Purpose must be 255 characters or fewer.';
    }
    if ($locationRoom === '') {
        $errors['location_room'] = 'Location / room is required.';
    } elseif (strlen($locationRoom) > 255) {
        $errors['location_room'] = 'Location / room must be 255 characters or fewer.';
    }
    $start = apiParseDateTime($startInput);
    $due = apiParseDateTime($dueInput);
    if ($start === null) {
        $errors['start_datetime'] = 'A valid start date and time is required (YYYY-MM-DDTHH:MM).';
    }
    if ($due === null) {
        $errors['due_datetime'] = 'A valid due date and time is required (YYYY-MM-DDTHH:MM).';
    }
    if ($start !== null && $due !== null && strtotime($start) >= strtotime($due)) {
        $errors['due_datetime'] = 'The start date must be before the due date.';
    }

    // Validate items and merge duplicates (same behaviour as the web handler).
    $itemsByEquipment = [];
    if (!is_array($rawItems) || count($rawItems) === 0) {
        $errors['items'] = 'Select at least one equipment item.';
    } elseif (count($rawItems) > TECHBORROW_MAX_REQUEST_ITEMS) {
        $errors['items'] = 'A request may contain at most ' . TECHBORROW_MAX_REQUEST_ITEMS . ' items.';
    } else {
        foreach (array_values($rawItems) as $index => $item) {
            $equipmentId = is_array($item) ? apiPositiveInt($item['equipment_id'] ?? null) : null;
            $quantity = is_array($item) ? apiPositiveInt($item['quantity'] ?? null) : null;
            if ($equipmentId === null || $quantity === null) {
                $errors['items.' . $index] = 'Each item needs a positive integer equipment_id and quantity.';
                continue;
            }
            if (!isset($itemsByEquipment[$equipmentId])) {
                $itemsByEquipment[$equipmentId] = ['equipment_id' => $equipmentId, 'quantity' => 0];
            }
            $itemsByEquipment[$equipmentId]['quantity'] += $quantity;
        }
    }

    if ($errors) {
        apiValidationError($errors, 'Please fill in all request fields and select at least one item.');
    }

    $itemsToInsert = array_values($itemsByEquipment);

    foreach ($itemsToInsert as $item) {
        $equipmentStmt = $db->prepare('SELECT name, equipment_code FROM equipment WHERE equipment_id = :id LIMIT 1');
        $equipmentStmt->execute(['id' => $item['equipment_id']]);
        $equipmentItem = $equipmentStmt->fetch();
        if (!$equipmentItem) {
            apiValidationError(['items' => 'Equipment #' . $item['equipment_id'] . ' does not exist.'], 'Equipment not found.');
        }

        $info = getEffectiveEquipmentAvailability($db, $item['equipment_id'], $start, $due);
        if ($item['quantity'] > $info['available']) {
            $itemName = $equipmentItem['name'] . ' (' . $equipmentItem['equipment_code'] . ')';
            apiError(409, $info['available'] === 0
                ? $itemName . ' is not available for the selected dates.'
                : 'Requested quantity for ' . $itemName . ' exceeds the available quantity of ' . $info['available'] . ' for the selected dates.');
        }
    }

    try {
        $db->beginTransaction();

        $stmt = $db->prepare('INSERT INTO borrowing_requests (user_id, purpose, activity_name, start_datetime, due_datetime, status, created_at) VALUES (:user_id, :purpose, :activity_name, :start_datetime, :due_datetime, :status, NOW())');
        $stmt->execute([
            'user_id' => $user['user_id'],
            'purpose' => $purpose,
            'activity_name' => $locationRoom,
            'start_datetime' => $start,
            'due_datetime' => $due,
            'status' => 'pending',
        ]);
        $requestId = (int) $db->lastInsertId();

        $itemStmt = $db->prepare('INSERT INTO request_items (request_id, equipment_id, quantity_requested, quantity_approved) VALUES (:request_id, :equipment_id, :quantity_requested, :quantity_approved)');
        foreach ($itemsToInsert as $item) {
            $itemStmt->execute([
                'request_id' => $requestId,
                'equipment_id' => $item['equipment_id'],
                'quantity_requested' => $item['quantity'],
                'quantity_approved' => 0,
            ]);
        }

        $notification = $db->prepare('INSERT INTO notifications (user_id, title, message, is_read, created_at) VALUES (:user_id, :title, :message, 0, NOW())');
        $notification->execute([
            'user_id' => $user['user_id'],
            'title' => 'Borrowing request submitted',
            'message' => 'Your request was submitted and is awaiting admin review.',
        ]);

        $db->commit();
    } catch (Throwable $e) {
        if ($db->inTransaction()) {
            $db->rollBack();
        }
        error_log('API instructor borrowing request failed: ' . $e->getMessage());
        apiError(500, 'There was a problem submitting your request.');
    }

    apiSuccess(
        'Your request was submitted successfully and is pending admin approval. Submission does not mean the equipment has been approved or released.',
        apiFindOwnedRequest($db, $requestId, (int) $user['user_id']),
        201
    );
}
