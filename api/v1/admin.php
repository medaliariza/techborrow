<?php
/**
 * Admin endpoints (role "admin" only). Each one mirrors a web page or form handler
 * and applies exactly the same rules, messages, notifications and audit entries:
 *
 *  Equipment     admin/equipment.php + actions/manage-equipment.php
 *  Categories    admin/categories.php + actions/manage-category.php (create only, like the web)
 *  Requests      admin/requests.php, admin/request-details.php + actions/review-request.php
 *  Release       admin/release-equipment.php + actions/release-item.php
 *  Returns       admin/returns.php + actions/process-return.php
 *  Maintenance   admin/maintenance.php + actions/manage-maintenance.php
 *  Users         admin/users.php + actions/update-user-status.php
 *  Reports       admin/reports.php
 *  Announcements admin/announcements.php + actions/create-announcement.php
 */

if (!defined('TECHBORROW_API')) {
    http_response_code(404);
    exit;
}

const TECHBORROW_EQUIPMENT_CONDITIONS = ['excellent', 'good', 'fair', 'damaged', 'maintenance'];
const TECHBORROW_RETURN_CONDITIONS = ['good', 'damaged', 'incomplete', 'maintenance'];
const TECHBORROW_MAINTENANCE_STATUSES = ['reported', 'in_progress', 'completed'];
const TECHBORROW_ACCOUNT_STATUSES = ['active', 'inactive', 'suspended'];

/** Authenticates and requires the admin role; returns the admin user row. */
function apiAdmin(): array
{
    $user = apiAuthenticate();
    apiRequireRole($user, ['admin']);
    return $user;
}

function apiAudit(PDO $db, int $userId, string $action, string $entityType, int $entityId, string $details): void
{
    $audit = $db->prepare('INSERT INTO audit_logs (user_id, action, entity_type, entity_id, details, created_at) VALUES (:user_id, :action, :entity_type, :entity_id, :details, NOW())');
    $audit->execute([
        'user_id' => $userId,
        'action' => $action,
        'entity_type' => $entityType,
        'entity_id' => $entityId,
        'details' => $details,
    ]);
}

function apiNotify(PDO $db, int $userId, string $title, string $message): void
{
    $stmt = $db->prepare('INSERT INTO notifications (user_id, title, message, is_read, created_at) VALUES (:user_id, :title, :message, 0, NOW())');
    $stmt->execute(['user_id' => $userId, 'title' => $title, 'message' => $message]);
}

/** Rolls back if needed and answers 422 for rule violations, 500 otherwise. */
function apiAdminFail(PDO $db, Throwable $e, string $genericMessage): void
{
    if ($db->inTransaction()) {
        $db->rollBack();
    }
    if ($e instanceof InvalidArgumentException) {
        apiError(422, $e->getMessage());
    }
    error_log('API admin action failed: ' . get_class($e) . ': ' . $e->getMessage());
    apiError(500, $genericMessage);
}

/* ------------------------------------------------------------------ Equipment */

function apiAdminEquipmentResource(array $row): array
{
    $resource = apiEquipmentResource($row);
    // Admin-only fields (the public serializer leaves serial numbers out).
    $resource['serial_number'] = $row['serial_number'] !== null && $row['serial_number'] !== '' ? (string) $row['serial_number'] : null;
    $resource['created_at'] = apiDateTime($row['created_at'] ?? null);
    return $resource;
}

function apiAdminEquipmentIndex(): void
{
    apiAdmin();
    $db = apiDb();

    // Same sort options as admin/equipment.php; archived items are listed too.
    $sortColumns = [
        'name' => 'e.name',
        'code' => 'e.equipment_code',
        'category' => 'c.name',
        'condition' => 'e.`condition`',
        'status' => 'e.status',
        'quantity' => 'e.available_quantity',
    ];
    $sort = apiString($_GET, 'sort');
    if (!isset($sortColumns[$sort])) {
        $sort = 'name';
    }
    $direction = strtoupper(apiString($_GET, 'direction')) === 'DESC' ? 'DESC' : 'ASC';

    $rows = $db->query('SELECT e.*, c.name AS category_name FROM equipment e LEFT JOIN categories c ON c.category_id = e.category_id ORDER BY ' . $sortColumns[$sort] . ' ' . $direction . ', e.name ASC')->fetchAll();
    apiSuccess('Equipment retrieved successfully.', array_map('apiAdminEquipmentResource', $rows));
}

function apiAdminFindEquipment(PDO $db, int $id): ?array
{
    $stmt = $db->prepare('SELECT e.*, c.name AS category_name FROM equipment e LEFT JOIN categories c ON c.category_id = e.category_id WHERE e.equipment_id = :id LIMIT 1');
    $stmt->execute(['id' => $id]);
    $row = $stmt->fetch();
    return $row ?: null;
}

function apiDeleteEquipmentPhoto(?string $storedPath): void
{
    $photoDirectory = realpath(dirname(__DIR__, 2) . '/uploads/equipment');
    if (!$storedPath || $photoDirectory === false) {
        return;
    }
    $fileName = basename(str_replace('\\', '/', $storedPath));
    $photoPath = $photoDirectory . DIRECTORY_SEPARATOR . $fileName;
    if ($fileName !== '' && is_file($photoPath)) {
        @unlink($photoPath);
    }
}

/** POST /admin/equipment (create) and POST /admin/equipment/{id} (update). Multipart when a photo is sent. */
function apiAdminEquipmentSave(int $equipmentId = 0): void
{
    apiAdmin();
    $db = apiDb();
    $body = apiRequestBody();
    $isUpdate = $equipmentId > 0;

    $equipmentCode = apiString($body, 'equipment_code');
    $name = apiString($body, 'name');
    $categoryId = apiPositiveInt(is_scalar($body['category_id'] ?? null) ? (string) $body['category_id'] : null) ?? 0;
    $condition = apiString($body, 'condition');
    if ($condition === '') {
        $condition = 'good';
    }
    $brand = apiString($body, 'brand');
    $model = apiString($body, 'model');
    $serialNumber = apiString($body, 'serial_number');
    $removePhoto = in_array(apiString($body, 'remove_photo'), ['1', 'true'], true) || ($body['remove_photo'] ?? null) === true;

    $errors = [];
    if ($equipmentCode === '') {
        $errors['equipment_code'] = 'Equipment code is required.';
    }
    if ($name === '') {
        $errors['name'] = 'Name is required.';
    }
    if ($categoryId <= 0) {
        $errors['category_id'] = 'Select a category.';
    }
    if (!in_array($condition, TECHBORROW_EQUIPMENT_CONDITIONS, true)) {
        $errors['condition'] = 'Invalid equipment condition.';
    }
    if ($errors) {
        apiValidationError($errors, 'Please fill in all required equipment fields.');
    }

    $oldPhoto = null;
    if ($isUpdate) {
        $lookup = $db->prepare('SELECT photo_url FROM equipment WHERE equipment_id = :id LIMIT 1');
        $lookup->execute(['id' => $equipmentId]);
        $oldPhoto = $lookup->fetchColumn();
        if ($oldPhoto === false) {
            apiError(404, 'Equipment item not found.');
        }
    }

    $uploadedPhoto = null;
    try {
        $photoUrl = $oldPhoto ?: null;
        if ($removePhoto) {
            $photoUrl = null;
        }

        if (isset($_FILES['photo']) && is_array($_FILES['photo']) && $_FILES['photo']['error'] !== UPLOAD_ERR_NO_FILE) {
            $photo = $_FILES['photo'];
            if ($photo['error'] !== UPLOAD_ERR_OK) {
                throw new InvalidArgumentException('The equipment photo could not be uploaded. Please try again.');
            }
            if ($photo['size'] > 5 * 1024 * 1024) {
                throw new InvalidArgumentException('Equipment photos must be 5 MB or smaller.');
            }
            $imageInfo = @getimagesize($photo['tmp_name']);
            $imageExtensions = [
                IMAGETYPE_JPEG => 'jpg',
                IMAGETYPE_PNG => 'png',
                IMAGETYPE_WEBP => 'webp',
                IMAGETYPE_GIF => 'gif',
            ];
            if ($imageInfo === false || !isset($imageExtensions[$imageInfo[2]])) {
                throw new InvalidArgumentException('Choose a valid JPG, PNG, GIF, or WEBP image.');
            }
            $uploadDirectory = dirname(__DIR__, 2) . '/uploads/equipment';
            if (!is_dir($uploadDirectory) && !mkdir($uploadDirectory, 0755, true) && !is_dir($uploadDirectory)) {
                throw new RuntimeException('The equipment photo folder could not be created.');
            }
            $fileName = bin2hex(random_bytes(16)) . '.' . $imageExtensions[$imageInfo[2]];
            $uploadedPhoto = $uploadDirectory . '/' . $fileName;
            if (!move_uploaded_file($photo['tmp_name'], $uploadedPhoto)) {
                $uploadedPhoto = null;
                throw new RuntimeException('The equipment photo could not be saved.');
            }
            $photoUrl = 'uploads/equipment/' . $fileName;
        }

        if ($isUpdate) {
            $stmt = $db->prepare('UPDATE equipment SET category_id = :category_id, equipment_code = :equipment_code, name = :name, brand = :brand, model = :model, serial_number = :serial_number, `condition` = :condition, photo_url = :photo_url, updated_at = NOW() WHERE equipment_id = :equipment_id');
            $stmt->execute([
                'category_id' => $categoryId,
                'equipment_code' => $equipmentCode,
                'name' => $name,
                'brand' => $brand,
                'model' => $model,
                'serial_number' => $serialNumber,
                'condition' => $condition,
                'photo_url' => $photoUrl,
                'equipment_id' => $equipmentId,
            ]);
            $id = $equipmentId;
            $message = 'Equipment item updated successfully.';
            $status = 200;
        } else {
            $existing = $db->prepare('SELECT equipment_id FROM equipment WHERE equipment_code = :equipment_code LIMIT 1');
            $existing->execute(['equipment_code' => $equipmentCode]);
            if ($existing->fetch()) {
                throw new InvalidArgumentException('An equipment code already exists.');
            }
            $isServiceable = !in_array($condition, ['damaged', 'maintenance'], true);
            $stmt = $db->prepare('INSERT INTO equipment (category_id, equipment_code, name, brand, model, serial_number, total_quantity, available_quantity, `condition`, status, photo_url, created_at) VALUES (:category_id, :equipment_code, :name, :brand, :model, :serial_number, 1, :available_quantity, :condition, :status, :photo_url, NOW())');
            $stmt->execute([
                'category_id' => $categoryId,
                'equipment_code' => $equipmentCode,
                'name' => $name,
                'brand' => $brand,
                'model' => $model,
                'serial_number' => $serialNumber,
                'available_quantity' => $isServiceable ? 1 : 0,
                'condition' => $condition,
                'status' => $isServiceable ? 'available' : 'maintenance',
                'photo_url' => $photoUrl,
            ]);
            $id = (int) $db->lastInsertId();
            $message = 'Equipment item added successfully.';
            $status = 201;
        }

        if ($oldPhoto && ($uploadedPhoto || !$photoUrl)) {
            apiDeleteEquipmentPhoto($oldPhoto);
        }
    } catch (Throwable $e) {
        if ($uploadedPhoto && is_file($uploadedPhoto)) {
            @unlink($uploadedPhoto);
        }
        if ($e instanceof PDOException && $e->getCode() === '23000') {
            apiError(422, 'An equipment code already exists.');
        }
        apiAdminFail($db, $e, 'The equipment item could not be saved.');
    }

    apiSuccess($message, apiAdminEquipmentResource(apiAdminFindEquipment($db, $id)), $status);
}

function apiAdminEquipmentCreate(): void
{
    apiAdminEquipmentSave(0);
}

function apiAdminEquipmentUpdate(int $id): void
{
    apiAdminEquipmentSave($id);
}

/** DELETE /admin/equipment/{id}: deletes, or archives when history exists (same as the web). */
function apiAdminEquipmentDelete(int $id): void
{
    apiAdmin();
    $db = apiDb();
    $photoToDelete = null;
    try {
        $db->beginTransaction();
        $check = $db->prepare('SELECT equipment_id, photo_url FROM equipment WHERE equipment_id = :id LIMIT 1 FOR UPDATE');
        $check->execute(['id' => $id]);
        $row = $check->fetch();
        if (!$row) {
            $db->rollBack();
            apiError(404, 'Equipment item not found.');
        }

        $references = $db->prepare('SELECT EXISTS(SELECT 1 FROM request_items WHERE equipment_id = :request_id) OR EXISTS(SELECT 1 FROM borrow_transaction_items WHERE equipment_id = :transaction_id) OR EXISTS(SELECT 1 FROM return_items WHERE equipment_id = :return_id) OR EXISTS(SELECT 1 FROM maintenance_records WHERE equipment_id = :maintenance_id)');
        $references->execute(['request_id' => $id, 'transaction_id' => $id, 'return_id' => $id, 'maintenance_id' => $id]);

        if ((int) $references->fetchColumn() > 0) {
            $db->prepare("UPDATE equipment SET status = 'archived', available_quantity = 0, updated_at = NOW() WHERE equipment_id = :id")->execute(['id' => $id]);
            $db->commit();
            apiSuccess('Equipment has linked records, so it was archived and removed from availability while its history was preserved.', ['equipment_id' => $id, 'result' => 'archived']);
        }

        $db->prepare('DELETE FROM equipment WHERE equipment_id = :id')->execute(['id' => $id]);
        $db->commit();
        $photoToDelete = $row['photo_url'];
    } catch (Throwable $e) {
        apiAdminFail($db, $e, 'The equipment item could not be deleted.');
    }
    apiDeleteEquipmentPhoto($photoToDelete);
    apiSuccess('Equipment item deleted successfully.', ['equipment_id' => $id, 'result' => 'deleted']);
}

/* ----------------------------------------------------------------- Categories */

function apiAdminCategoryCreate(): void
{
    apiAdmin();
    $db = apiDb();
    $body = apiRequestBody();
    $name = apiString($body, 'name');
    $description = apiString($body, 'description');

    if ($name === '' || strlen($name) > 100 || strlen($description) > 1000) {
        apiValidationError(
            $name === '' || strlen($name) > 100 ? ['name' => 'Enter a category name of up to 100 characters.'] : ['description' => 'The description must be 1000 characters or fewer.'],
            'Enter a category name (up to 100 characters) and a description no longer than 1000 characters.'
        );
    }

    $duplicate = $db->prepare('SELECT category_id FROM categories WHERE name = :name LIMIT 1');
    $duplicate->execute(['name' => $name]);
    if ($duplicate->fetch()) {
        apiValidationError(['name' => 'A category with that name already exists.'], 'A category with that name already exists.');
    }

    try {
        $db->prepare('INSERT INTO categories (name, description) VALUES (:name, :description)')->execute([
            'name' => $name,
            'description' => $description !== '' ? $description : null,
        ]);
    } catch (PDOException $e) {
        if ($e->getCode() === '23000') {
            apiValidationError(['name' => 'A category with that name already exists.'], 'A category with that name already exists.');
        }
        throw $e;
    }
    $id = (int) $db->lastInsertId();

    apiSuccess('Category added. You can now add equipment in this category.', [
        'category_id' => $id,
        'name' => $name,
        'description' => $description !== '' ? $description : null,
        'equipment_count' => 0,
    ], 201);
}

/* ------------------------------------------------------------------- Requests */

function apiAdminRequestRow(array $row, array $items): array
{
    return apiRequestSummaryResource($row) + [
        'requester' => [
            'user_id' => (int) $row['user_id'],
            'full_name' => (string) $row['full_name'],
            'role' => (string) $row['role'],
            'student_number' => $row['student_number'] !== null && $row['student_number'] !== '' ? (string) $row['student_number'] : null,
        ],
        'has_student_photo' => !empty($row['student_face_path']),
        'items' => $items,
    ];
}

/** GET /admin/requests?status= - every request, newest first (admin/requests.php). */
function apiAdminRequestsIndex(): void
{
    apiAdmin();
    $db = apiDb();

    $status = apiString($_GET, 'status');
    if ($status !== '' && !in_array($status, TECHBORROW_REQUEST_STATUSES, true)) {
        apiValidationError(['status' => 'Must be one of: ' . implode(', ', TECHBORROW_REQUEST_STATUSES) . '.']);
    }

    $sql = 'SELECT r.*, u.full_name, u.role, u.student_number FROM borrowing_requests r JOIN users u ON u.user_id = r.user_id';
    $params = [];
    if ($status !== '') {
        $sql .= ' WHERE r.status = :status';
        $params['status'] = $status;
    }
    // Release list (approved) is ordered like release-equipment.php.
    $sql .= ' ORDER BY r.created_at DESC, r.request_id DESC';
    $stmt = $db->prepare($sql);
    $stmt->execute($params);
    $rows = $stmt->fetchAll();

    $items = apiLoadRequestItems($db, array_map(static function (array $r): int {
        return (int) $r['request_id'];
    }, $rows));

    apiSuccess('Borrowing requests retrieved successfully.', array_map(static function (array $row) use ($items): array {
        return apiAdminRequestRow($row, $items[(int) $row['request_id']] ?? []);
    }, $rows));
}

/** GET /admin/requests/{id} - admin/request-details.php. */
function apiAdminRequestsShow(int $id): void
{
    apiAdmin();
    $db = apiDb();

    $stmt = $db->prepare('SELECT r.*, u.full_name, u.email, u.role, u.student_number, u.department FROM borrowing_requests r JOIN users u ON u.user_id = r.user_id WHERE r.request_id = :id LIMIT 1');
    $stmt->execute(['id' => $id]);
    $row = $stmt->fetch();
    if (!$row) {
        apiError(404, 'Borrowing request not found.');
    }

    $items = apiLoadRequestItems($db, [$id])[$id] ?? [];
    foreach ($items as &$item) {
        $info = getEffectiveEquipmentAvailability($db, $item['equipment_id'], $row['start_datetime'], $row['due_datetime'], $id);
        $item['available_for_period'] = (int) $info['available'];
    }
    unset($item);

    $review = $db->prepare('SELECT rr.decision, rr.reason, rr.reviewed_at, u.full_name AS reviewer FROM request_reviews rr LEFT JOIN users u ON u.user_id = rr.reviewed_by WHERE rr.request_id = :id ORDER BY rr.reviewed_at DESC LIMIT 1');
    $review->execute(['id' => $id]);
    $reviewRow = $review->fetch();

    $transaction = $db->prepare('SELECT transaction_id, release_datetime, expected_return_datetime, status FROM borrow_transactions WHERE request_id = :id ORDER BY transaction_id DESC LIMIT 1');
    $transaction->execute(['id' => $id]);
    $transactionRow = $transaction->fetch();

    $returned = $db->prepare('SELECT MAX(COALESCE(ri.returned_at, rr.return_datetime)) FROM borrow_transactions bt JOIN return_records rr ON rr.transaction_id = bt.transaction_id LEFT JOIN return_items ri ON ri.return_id = rr.return_id WHERE bt.request_id = :id');
    $returned->execute(['id' => $id]);
    $actualReturn = $returned->fetchColumn();

    $resource = apiAdminRequestRow($row, $items);
    $resource['requester']['email'] = (string) $row['email'];
    $resource['requester']['department'] = $row['department'] !== null ? (string) $row['department'] : null;
    $resource['review'] = $reviewRow ? [
        'decision' => (string) $reviewRow['decision'],
        'reason' => $reviewRow['reason'] !== null && $reviewRow['reason'] !== '' ? (string) $reviewRow['reason'] : null,
        'reviewed_at' => apiDateTime($reviewRow['reviewed_at']),
        'reviewer' => $reviewRow['reviewer'] !== null ? (string) $reviewRow['reviewer'] : null,
    ] : null;
    $resource['transaction'] = $transactionRow ? [
        'transaction_id' => (int) $transactionRow['transaction_id'],
        'release_datetime' => apiDateTime($transactionRow['release_datetime']),
        'expected_return_datetime' => apiDateTime($transactionRow['expected_return_datetime']),
        'status' => (string) $transactionRow['status'],
    ] : null;
    $resource['actual_return_datetime'] = apiDateTime($actualReturn ?: null);

    apiSuccess('Borrowing request retrieved successfully.', $resource);
}

/** GET /admin/requests/{id}/photo - the student portrait (admin/student-photo.php). */
function apiAdminRequestPhoto(int $id): void
{
    apiAdmin();
    $db = apiDb();
    $stmt = $db->prepare('SELECT student_face_path FROM borrowing_requests WHERE request_id = :id LIMIT 1');
    $stmt->execute(['id' => $id]);
    $relativePath = $stmt->fetchColumn();
    if (!$relativePath || !preg_match('~^uploads/student-faces/[a-f0-9]{32}\.(jpg|png|webp)$~', (string) $relativePath)) {
        apiError(404, 'No student photo for this request.');
    }

    $root = dirname(__DIR__, 2);
    $uploadRoot = realpath($root . '/uploads/student-faces');
    $imagePath = realpath($root . '/' . $relativePath);
    if ($uploadRoot === false || $imagePath === false || strpos($imagePath, $uploadRoot . DIRECTORY_SEPARATOR) !== 0 || !is_file($imagePath)) {
        apiError(404, 'No student photo for this request.');
    }
    $mimeType = class_exists('finfo') ? (new finfo(FILEINFO_MIME_TYPE))->file($imagePath) : '';
    if (!in_array($mimeType, ['image/jpeg', 'image/png', 'image/webp'], true)) {
        apiError(404, 'No student photo for this request.');
    }

    while (ob_get_level() > 0) {
        ob_end_clean();
    }
    $GLOBALS['techborrow_api_responded'] = true;
    http_response_code(200);
    header('Content-Type: ' . $mimeType);
    header('Content-Length: ' . filesize($imagePath));
    header('X-Content-Type-Options: nosniff');
    header('Cache-Control: private, no-store, max-age=0');
    readfile($imagePath);
    exit;
}

/** POST /admin/requests/{id}/review {decision: approve|reject, reason} - actions/review-request.php. */
function apiAdminRequestReview(int $id): void
{
    $admin = apiAdmin();
    $db = apiDb();
    $body = apiRequestBody();
    $decision = apiString($body, 'decision');
    $reason = apiString($body, 'reason');

    if (!in_array($decision, ['approve', 'reject'], true)) {
        apiValidationError(['decision' => 'Must be "approve" or "reject".'], 'Select a valid request and decision.');
    }
    $status = $decision === 'approve' ? 'approved' : 'unavailable';

    try {
        $db->beginTransaction();
        $request = $db->prepare('SELECT * FROM borrowing_requests WHERE request_id = :id LIMIT 1 FOR UPDATE');
        $request->execute(['id' => $id]);
        $requestRow = $request->fetch();
        if (!$requestRow) {
            $db->rollBack();
            apiError(404, 'Request not found.');
        }
        if ($requestRow['status'] !== 'pending') {
            throw new InvalidArgumentException('This request has already been reviewed and cannot be decided again.');
        }
        $existingReview = $db->prepare('SELECT review_id FROM request_reviews WHERE request_id = :id LIMIT 1');
        $existingReview->execute(['id' => $id]);
        if ($existingReview->fetch()) {
            throw new InvalidArgumentException('This request already has a recorded decision.');
        }

        $itemStmt = $db->prepare('SELECT * FROM request_items WHERE request_id = :id');
        $itemStmt->execute(['id' => $id]);
        $items = $itemStmt->fetchAll();
        if (!$items) {
            throw new InvalidArgumentException('This request has no equipment items to review.');
        }

        if ($decision === 'approve') {
            foreach ($items as $item) {
                $info = getEffectiveEquipmentAvailability($db, $item['equipment_id'], $requestRow['start_datetime'], $requestRow['due_datetime'], $id);
                if ($item['quantity_requested'] > $info['available']) {
                    $db->rollBack();
                    apiError(409, 'Approval blocked: one or more items exceed available inventory for the request period.');
                }
            }
        }

        $update = $db->prepare("UPDATE borrowing_requests SET status = :status, updated_at = NOW() WHERE request_id = :id AND status = 'pending'");
        $update->execute(['status' => $status, 'id' => $id]);
        if ($update->rowCount() !== 1) {
            throw new InvalidArgumentException('This request has already been reviewed.');
        }

        if ($decision === 'approve') {
            $approve = $db->prepare('UPDATE request_items SET quantity_approved = :approved WHERE request_item_id = :id');
            foreach ($items as $item) {
                $approve->execute(['approved' => (int) $item['quantity_requested'], 'id' => $item['request_item_id']]);
            }
        }

        $db->prepare('INSERT INTO request_reviews (request_id, reviewed_by, decision, reason, reviewed_at) VALUES (:request_id, :reviewed_by, :decision, :reason, NOW())')->execute([
            'request_id' => $id,
            'reviewed_by' => $admin['user_id'],
            'decision' => $decision,
            'reason' => $reason,
        ]);

        apiNotify(
            $db,
            (int) $requestRow['user_id'],
            $decision === 'approve' ? 'Request approved' : 'Request unavailable',
            $decision === 'approve' ? 'Your borrowing request has been approved and can be released by the admin.' : 'Your borrowing request is unavailable. Reason: ' . ($reason !== '' ? $reason : 'No reason provided.')
        );
        apiAudit($db, (int) $admin['user_id'], $decision === 'approve' ? 'approve_request' : 'reject_request', 'borrowing_requests', $id, $decision === 'approve' ? 'Approved borrowing request.' : 'Rejected borrowing request: ' . $reason);

        $db->commit();
    } catch (Throwable $e) {
        apiAdminFail($db, $e, 'Unable to save the request decision.');
    }

    apiSuccess('Request review saved successfully.', ['request_id' => $id, 'status' => $status]);
}

/** POST /admin/requests/{id}/release - actions/release-item.php. */
function apiAdminRequestRelease(int $id): void
{
    $admin = apiAdmin();
    $db = apiDb();

    $request = $db->prepare('SELECT * FROM borrowing_requests WHERE request_id = :id LIMIT 1');
    $request->execute(['id' => $id]);
    $requestRow = $request->fetch();
    if (!$requestRow) {
        apiError(404, 'Request not found.');
    }
    if ($requestRow['status'] !== 'approved') {
        apiError(422, 'Only approved requests can be released.');
    }

    $itemsStmt = $db->prepare('SELECT * FROM request_items WHERE request_id = :id');
    $itemsStmt->execute(['id' => $id]);
    $items = $itemsStmt->fetchAll();
    foreach ($items as $item) {
        $info = getEffectiveEquipmentAvailability($db, $item['equipment_id'], $requestRow['start_datetime'], $requestRow['due_datetime'], $id);
        if ($item['quantity_approved'] > $info['available']) {
            apiError(409, 'Release blocked because the equipment is no longer available for the approved request period.');
        }
    }

    try {
        $db->beginTransaction();
        $db->prepare('INSERT INTO borrow_transactions (request_id, user_id, released_by, release_datetime, expected_return_datetime, status) VALUES (:request_id, :user_id, :released_by, NOW(), :expected_return_datetime, :status)')->execute([
            'request_id' => $id,
            'user_id' => $requestRow['user_id'],
            'released_by' => $admin['user_id'],
            'expected_return_datetime' => $requestRow['due_datetime'],
            'status' => 'borrowed',
        ]);
        $transactionId = (int) $db->lastInsertId();

        $transactionItem = $db->prepare('INSERT INTO borrow_transaction_items (transaction_id, equipment_id, quantity_released, quantity_returned) VALUES (:transaction_id, :equipment_id, :quantity_released, 0)');
        foreach ($items as $item) {
            $equipment = $db->prepare('SELECT * FROM equipment WHERE equipment_id = :id LIMIT 1');
            $equipment->execute(['id' => $item['equipment_id']]);
            $equipmentRow = $equipment->fetch();
            if (!$equipmentRow) {
                throw new RuntimeException('Equipment not found.');
            }
            $newAvailable = max(0, (int) $equipmentRow['available_quantity'] - (int) $item['quantity_approved']);
            $db->prepare('UPDATE equipment SET available_quantity = :available, status = :status WHERE equipment_id = :id')->execute([
                'available' => $newAvailable,
                'status' => $newAvailable > 0 ? 'available' : 'borrowed',
                'id' => $item['equipment_id'],
            ]);
            $transactionItem->execute([
                'transaction_id' => $transactionId,
                'equipment_id' => $item['equipment_id'],
                'quantity_released' => (int) $item['quantity_approved'],
            ]);
        }

        $db->prepare('UPDATE borrowing_requests SET status = :status, updated_at = NOW() WHERE request_id = :id')->execute(['status' => 'borrowed', 'id' => $id]);
        apiNotify($db, (int) $requestRow['user_id'], 'Equipment released', 'Your approved borrowing request has been released and is now active.');
        apiAudit($db, (int) $admin['user_id'], 'release_equipment', 'borrow_transactions', $transactionId, 'Equipment released to borrower.');
        $db->commit();
    } catch (Throwable $e) {
        apiAdminFail($db, $e, 'Release failed due to an inventory or database problem.');
    }

    apiSuccess('Equipment has been released and recorded as an active borrowing transaction.', [
        'request_id' => $id,
        'transaction_id' => $transactionId,
        'status' => 'borrowed',
    ]);
}

/* -------------------------------------------------------------------- Returns */

/** GET /admin/returns - transactions still out, earliest due first (admin/returns.php). */
function apiAdminReturnsIndex(): void
{
    apiAdmin();
    $db = apiDb();

    $rows = $db->query("SELECT bt.transaction_id, bt.request_id, bt.release_datetime, bt.expected_return_datetime, u.full_name, u.role, u.student_number FROM borrow_transactions bt JOIN users u ON u.user_id = bt.user_id WHERE bt.status = 'borrowed' ORDER BY bt.expected_return_datetime ASC")->fetchAll();
    $items = $db->query("SELECT bti.transaction_id, bti.equipment_id, bti.quantity_released, bti.quantity_returned, e.equipment_code, e.name FROM borrow_transaction_items bti JOIN equipment e ON e.equipment_id = bti.equipment_id JOIN borrow_transactions bt ON bt.transaction_id = bti.transaction_id WHERE bt.status = 'borrowed' ORDER BY e.name")->fetchAll();

    $byTransaction = [];
    foreach ($items as $item) {
        $remaining = max(0, (int) $item['quantity_released'] - (int) $item['quantity_returned']);
        $byTransaction[(int) $item['transaction_id']][] = [
            'equipment_id' => (int) $item['equipment_id'],
            'equipment_code' => (string) $item['equipment_code'],
            'equipment_name' => (string) $item['name'],
            'quantity_released' => (int) $item['quantity_released'],
            'remaining' => $remaining,
        ];
    }

    $now = strtotime((string) $db->query('SELECT NOW()')->fetchColumn());
    $result = [];
    foreach ($rows as $row) {
        $lines = $byTransaction[(int) $row['transaction_id']] ?? [];
        $outstanding = array_sum(array_column($lines, 'remaining'));
        if ($outstanding <= 0) {
            continue; // Same HAVING outstanding > 0 filter as the web page.
        }
        $result[] = [
            'transaction_id' => (int) $row['transaction_id'],
            'request_id' => $row['request_id'] !== null ? (int) $row['request_id'] : null,
            'borrower' => [
                'full_name' => (string) $row['full_name'],
                'role' => (string) $row['role'],
                'student_number' => $row['student_number'] !== null && $row['student_number'] !== '' ? (string) $row['student_number'] : null,
            ],
            'release_datetime' => apiDateTime($row['release_datetime']),
            'expected_return_datetime' => apiDateTime($row['expected_return_datetime']),
            'is_overdue' => strtotime((string) $row['expected_return_datetime']) < $now,
            'outstanding_quantity' => $outstanding,
            'items' => $lines,
        ];
    }

    // server_now is the clock the return form is validated against (PHP's, like
    // admin/returns.php), so the app can default to it and never send a "future" time.
    apiSuccess('Outstanding transactions retrieved successfully.', [
        'server_now' => date('Y-m-d\\TH:i'),
        'transactions' => $result,
    ]);
}

/** POST /admin/returns/{transaction_id} {condition, remarks, return_datetime} - actions/process-return.php. */
function apiAdminReturnProcess(int $transactionId): void
{
    $admin = apiAdmin();
    $db = apiDb();
    $body = apiRequestBody();
    $condition = apiString($body, 'condition');
    $remarks = apiString($body, 'remarks');
    $returnInput = apiString($body, 'return_datetime');
    $returnAt = apiParseDateTime($returnInput);

    $errors = [];
    if (!in_array($condition, TECHBORROW_RETURN_CONDITIONS, true)) {
        $errors['condition'] = 'Must be one of: ' . implode(', ', TECHBORROW_RETURN_CONDITIONS) . '.';
    }
    if (strlen($remarks) > 5000) {
        $errors['remarks'] = 'Notes must be under 5000 characters.';
    }
    // Same clock as the web form handler (PHP's), which rejects future times.
    if ($returnAt === null) {
        $errors['return_datetime'] = 'Enter the actual return date and time (YYYY-MM-DDTHH:MM).';
    } elseif (new DateTimeImmutable($returnAt) > new DateTimeImmutable()) {
        $errors['return_datetime'] = 'The return time cannot be in the future.';
    }
    if ($errors) {
        apiValidationError($errors, 'Enter a valid actual return date and time that is not in the future, and select a valid condition. Notes must be under 5000 characters.');
    }

    try {
        $db->beginTransaction();
        $transaction = $db->prepare('SELECT * FROM borrow_transactions WHERE transaction_id = :id LIMIT 1 FOR UPDATE');
        $transaction->execute(['id' => $transactionId]);
        $transactionRow = $transaction->fetch();
        if (!$transactionRow) {
            $db->rollBack();
            apiError(404, 'Transaction not found.');
        }
        if ($transactionRow['status'] !== 'borrowed') {
            throw new InvalidArgumentException('This transaction is no longer awaiting return.');
        }

        $db->prepare('INSERT INTO return_records (transaction_id, user_id, inspected_by, return_datetime, `condition`, remarks) VALUES (:transaction_id, :user_id, :inspected_by, :return_datetime, :condition, :remarks)')->execute([
            'transaction_id' => $transactionId,
            'user_id' => $transactionRow['user_id'],
            'inspected_by' => $admin['user_id'],
            'return_datetime' => $returnAt,
            'condition' => $condition,
            'remarks' => $remarks !== '' ? $remarks : 'Returned and inspected through the technical return process.',
        ]);
        $returnId = (int) $db->lastInsertId();

        $itemsStmt = $db->prepare('SELECT * FROM borrow_transaction_items WHERE transaction_id = :id');
        $itemsStmt->execute(['id' => $transactionId]);
        $transactionItems = $itemsStmt->fetchAll();
        if (!$transactionItems) {
            throw new InvalidArgumentException('This transaction has no equipment items to return.');
        }

        $returnItem = $db->prepare('INSERT INTO return_items (return_id, equipment_id, quantity_returned, returned_at, `condition`, remarks) VALUES (:return_id, :equipment_id, :quantity_returned, :returned_at, :condition, :remarks)');
        $returnedCount = 0;
        foreach ($transactionItems as $item) {
            $quantity = max(0, (int) $item['quantity_released'] - (int) $item['quantity_returned']);
            if ($quantity === 0) {
                continue;
            }
            $returnedCount += $quantity;
            $returnItem->execute([
                'return_id' => $returnId,
                'equipment_id' => $item['equipment_id'],
                'quantity_returned' => $quantity,
                'returned_at' => $returnAt,
                'condition' => $condition,
                'remarks' => $remarks !== '' ? $remarks : null,
            ]);

            $equipment = $db->prepare('SELECT * FROM equipment WHERE equipment_id = :id LIMIT 1 FOR UPDATE');
            $equipment->execute(['id' => $item['equipment_id']]);
            $equipmentRow = $equipment->fetch();
            if (!$equipmentRow) {
                throw new RuntimeException('An equipment item in this transaction could not be found.');
            }
            if ($condition === 'good') {
                $db->prepare('UPDATE equipment SET available_quantity = :available, status = :status WHERE equipment_id = :id')->execute([
                    'available' => min((int) $equipmentRow['total_quantity'], (int) $equipmentRow['available_quantity'] + $quantity),
                    'status' => in_array($equipmentRow['status'], ['maintenance', 'unavailable', 'archived'], true) ? $equipmentRow['status'] : 'available',
                    'id' => $item['equipment_id'],
                ]);
            } else {
                $db->prepare("UPDATE equipment SET status = 'maintenance' WHERE equipment_id = :id")->execute(['id' => $item['equipment_id']]);
            }
            $db->prepare('UPDATE borrow_transaction_items SET quantity_returned = quantity_released WHERE transaction_item_id = :id')->execute(['id' => $item['transaction_item_id']]);
        }

        if ($returnedCount === 0) {
            throw new InvalidArgumentException('No outstanding equipment remains to be returned.');
        }

        $db->prepare("UPDATE borrow_transactions SET status = 'returned' WHERE transaction_id = :id")->execute(['id' => $transactionId]);
        if ($transactionRow['request_id'] !== null) {
            $db->prepare("UPDATE borrowing_requests SET status = 'returned', updated_at = NOW() WHERE request_id = :id")->execute(['id' => $transactionRow['request_id']]);
        }

        apiNotify($db, (int) $transactionRow['user_id'], 'Equipment returned', $condition === 'good'
            ? 'The equipment was returned and is ready for use.'
            : 'The returned equipment was flagged for maintenance inspection.');
        apiAudit($db, (int) $admin['user_id'], 'process_equipment_return', 'return_records', $returnId, 'Transaction ' . $transactionId . '; condition: ' . $condition . '; quantity: ' . $returnedCount);
        $db->commit();
    } catch (Throwable $e) {
        apiAdminFail($db, $e, 'An error occurred while processing the return. No inventory changes were saved.');
    }

    apiSuccess('Return recorded successfully.', [
        'transaction_id' => $transactionId,
        'return_id' => $returnId,
        'quantity_returned' => $returnedCount,
        'condition' => $condition,
    ]);
}

/* ---------------------------------------------------------------- Maintenance */

function apiMaintenanceResource(array $row): array
{
    return [
        'maintenance_id' => (int) $row['maintenance_id'],
        'equipment_id' => (int) $row['equipment_id'],
        'equipment_code' => (string) $row['equipment_code'],
        'equipment_name' => (string) $row['equipment_name'],
        'issue_description' => (string) $row['issue_description'],
        'status' => (string) $row['status'],
        'assigned_to' => $row['assigned_to'] !== null && $row['assigned_to'] !== '' ? (string) $row['assigned_to'] : null,
        'reported_by_name' => (string) $row['reported_by_name'],
        'reported_at' => apiDateTime($row['reported_at']),
        'completed_at' => apiDateTime($row['completed_at']),
    ];
}

/** GET /admin/maintenance?status=&from=YYYY-MM-DD&to=YYYY-MM-DD (admin/maintenance.php, report filters). */
function apiAdminMaintenanceIndex(): void
{
    apiAdmin();
    $db = apiDb();

    $status = apiString($_GET, 'status');
    if ($status !== '' && !in_array($status, TECHBORROW_MAINTENANCE_STATUSES, true)) {
        apiValidationError(['status' => 'Must be one of: ' . implode(', ', TECHBORROW_MAINTENANCE_STATUSES) . '.']);
    }
    $validDate = static function (string $value): string {
        if ($value === '') {
            return '';
        }
        $date = DateTimeImmutable::createFromFormat('!Y-m-d', $value);
        return $date && $date->format('Y-m-d') === $value ? $value : '';
    };
    $from = $validDate(apiString($_GET, 'from'));
    $to = $validDate(apiString($_GET, 'to'));
    if ($from !== '' && $to !== '' && $from > $to) {
        [$from, $to] = [$to, $from];
    }

    $sql = 'SELECT m.*, e.equipment_code, e.name AS equipment_name, u.full_name AS reported_by_name FROM maintenance_records m JOIN equipment e ON e.equipment_id = m.equipment_id JOIN users u ON u.user_id = m.reported_by';
    $conditions = [];
    $params = [];
    if ($status !== '') {
        $conditions[] = 'm.status = :status';
        $params['status'] = $status;
    }
    if ($from !== '') {
        $conditions[] = 'm.reported_at >= :from_start';
        $params['from_start'] = $from . ' 00:00:00';
    }
    if ($to !== '') {
        $conditions[] = 'm.reported_at < :to_end';
        $params['to_end'] = (new DateTimeImmutable($to))->modify('+1 day')->format('Y-m-d 00:00:00');
    }
    if ($conditions) {
        $sql .= ' WHERE ' . implode(' AND ', $conditions);
    }
    $sql .= ' ORDER BY m.reported_at DESC';
    $stmt = $db->prepare($sql);
    $stmt->execute($params);

    apiSuccess('Maintenance records retrieved successfully.', array_map('apiMaintenanceResource', $stmt->fetchAll()));
}

function apiAdminMaintenanceSave(int $maintenanceId): void
{
    $admin = apiAdmin();
    $db = apiDb();
    $body = apiRequestBody();
    $isUpdate = $maintenanceId > 0;

    $equipmentId = apiPositiveInt(is_scalar($body['equipment_id'] ?? null) ? (string) $body['equipment_id'] : null) ?? 0;
    $issue = apiString($body, 'issue_description');
    $status = apiString($body, 'status');
    if ($status === '') {
        $status = 'reported';
    }
    $assignedTo = apiString($body, 'assigned_to');

    $errors = [];
    if ($equipmentId <= 0) {
        $errors['equipment_id'] = 'Select equipment.';
    }
    if ($issue === '' || strlen($issue) > 5000) {
        $errors['issue_description'] = 'Enter an issue description of at most 5000 characters.';
    }
    if (!in_array($status, TECHBORROW_MAINTENANCE_STATUSES, true)) {
        $errors['status'] = 'Choose a valid maintenance status.';
    }
    if (strlen($assignedTo) > 150) {
        $errors['assigned_to'] = 'Assigned to must be 150 characters or fewer.';
    }
    if ($errors) {
        apiValidationError($errors, 'Select equipment and enter an issue description of at most 5000 characters.');
    }

    $check = $db->prepare('SELECT equipment_id FROM equipment WHERE equipment_id = :id LIMIT 1');
    $check->execute(['id' => $equipmentId]);
    if (!$check->fetch()) {
        apiValidationError(['equipment_id' => 'The selected equipment could not be found.'], 'The selected equipment could not be found.');
    }

    try {
        $db->beginTransaction();
        $completedAt = null;
        if ($isUpdate) {
            $record = $db->prepare('SELECT completed_at FROM maintenance_records WHERE maintenance_id = :id LIMIT 1 FOR UPDATE');
            $record->execute(['id' => $maintenanceId]);
            $existing = $record->fetch();
            if (!$existing) {
                $db->rollBack();
                apiError(404, 'The maintenance record could not be found.');
            }
            if ($status === 'completed') {
                $completedAt = $existing['completed_at'] ?: date('Y-m-d H:i:s');
            }
            $db->prepare('UPDATE maintenance_records SET equipment_id = :equipment_id, issue_description = :issue_description, status = :status, assigned_to = :assigned_to, completed_at = :completed_at WHERE maintenance_id = :maintenance_id')->execute([
                'equipment_id' => $equipmentId,
                'issue_description' => $issue,
                'status' => $status,
                'assigned_to' => $assignedTo !== '' ? $assignedTo : null,
                'completed_at' => $completedAt,
                'maintenance_id' => $maintenanceId,
            ]);
            $savedId = $maintenanceId;
            $auditAction = 'update_maintenance_record';
            $message = 'Maintenance record updated.';
        } else {
            if ($status === 'completed') {
                $completedAt = date('Y-m-d H:i:s');
            }
            $db->prepare('INSERT INTO maintenance_records (equipment_id, reported_by, issue_description, status, assigned_to, reported_at, completed_at) VALUES (:equipment_id, :reported_by, :issue_description, :status, :assigned_to, NOW(), :completed_at)')->execute([
                'equipment_id' => $equipmentId,
                'reported_by' => $admin['user_id'],
                'issue_description' => $issue,
                'status' => $status,
                'assigned_to' => $assignedTo !== '' ? $assignedTo : null,
                'completed_at' => $completedAt,
            ]);
            $savedId = (int) $db->lastInsertId();
            $auditAction = 'create_maintenance_record';
            $message = 'Maintenance issue logged.';
        }
        apiAudit($db, (int) $admin['user_id'], $auditAction, 'maintenance_records', $savedId, 'Status: ' . $status . '; Equipment ID: ' . $equipmentId);
        $db->commit();
    } catch (Throwable $e) {
        apiAdminFail($db, $e, 'The maintenance record could not be saved. Please try again.');
    }

    $row = $db->prepare('SELECT m.*, e.equipment_code, e.name AS equipment_name, u.full_name AS reported_by_name FROM maintenance_records m JOIN equipment e ON e.equipment_id = m.equipment_id JOIN users u ON u.user_id = m.reported_by WHERE m.maintenance_id = :id');
    $row->execute(['id' => $savedId]);
    apiSuccess($message, apiMaintenanceResource($row->fetch()), $isUpdate ? 200 : 201);
}

function apiAdminMaintenanceCreate(): void
{
    apiAdminMaintenanceSave(0);
}

function apiAdminMaintenanceUpdate(int $id): void
{
    apiAdminMaintenanceSave($id);
}

/* ---------------------------------------------------------------------- Users */

function apiAdminUsersIndex(): void
{
    apiAdmin();
    $db = apiDb();
    $rows = $db->query('SELECT * FROM users ORDER BY created_at DESC')->fetchAll();
    apiSuccess('Users retrieved successfully.', array_map('apiUserResource', $rows));
}

/** PUT /admin/users/{id}/status {account_status} - actions/update-user-status.php. */
function apiAdminUserStatus(int $id): void
{
    $admin = apiAdmin();
    $db = apiDb();
    $body = apiRequestBody();
    $status = apiString($body, 'account_status');

    if (!in_array($status, TECHBORROW_ACCOUNT_STATUSES, true)) {
        apiValidationError(['account_status' => 'Must be one of: ' . implode(', ', TECHBORROW_ACCOUNT_STATUSES) . '.'], 'Invalid user or account status.');
    }
    if ((int) $admin['user_id'] === $id && $status !== 'active') {
        apiError(422, 'You cannot change your own account status to inactive or suspended.');
    }

    $find = $db->prepare('SELECT * FROM users WHERE user_id = :id LIMIT 1');
    $find->execute(['id' => $id]);
    if (!$find->fetch()) {
        apiError(404, 'User not found.');
    }

    $db->prepare('UPDATE users SET account_status = :status WHERE user_id = :id')->execute(['status' => $status, 'id' => $id]);
    // A deactivated account must also lose app access immediately.
    if ($status !== 'active') {
        $db->prepare('UPDATE api_tokens SET revoked_at = NOW() WHERE user_id = :id AND revoked_at IS NULL')->execute(['id' => $id]);
    }

    $find->execute(['id' => $id]);
    apiSuccess('User account status updated successfully.', apiUserResource($find->fetch()));
}

/* -------------------------------------------------------------------- Reports */

/** GET /admin/reports?period=weekly|monthly - admin/reports.php. */
function apiAdminReports(): void
{
    apiAdmin();
    $db = apiDb();

    $stats = getDashboardStats($db);
    $period = apiString($_GET, 'period') === 'monthly' ? 'monthly' : 'weekly';
    $today = new DateTimeImmutable('today');
    $buckets = [];
    $labels = [];

    if ($period === 'weekly') {
        $start = $today->modify('-6 days');
        $end = $today->modify('+1 day');
        for ($day = $start; $day < $end; $day = $day->modify('+1 day')) {
            $buckets[$day->format('Y-m-d')] = 0;
            $labels[] = $day->format('D, M j');
        }
        $query = $db->prepare('SELECT DATE(created_at) AS period_key, COUNT(*) AS total FROM borrowing_requests WHERE created_at >= :period_start AND created_at < :period_end GROUP BY DATE(created_at) ORDER BY period_key');
    } else {
        $start = $today->modify('first day of this month')->modify('-11 months');
        $end = $today->modify('first day of next month');
        for ($month = $start; $month < $end; $month = $month->modify('+1 month')) {
            $buckets[$month->format('Y-m')] = 0;
            $labels[] = $month->format('M Y');
        }
        $query = $db->prepare("SELECT DATE_FORMAT(created_at, '%Y-%m') AS period_key, COUNT(*) AS total FROM borrowing_requests WHERE created_at >= :period_start AND created_at < :period_end GROUP BY YEAR(created_at), MONTH(created_at) ORDER BY period_key");
    }
    $query->execute([
        'period_start' => $start->format('Y-m-d 00:00:00'),
        'period_end' => $end->format('Y-m-d 00:00:00'),
    ]);
    foreach ($query->fetchAll() as $row) {
        if (array_key_exists($row['period_key'], $buckets)) {
            $buckets[$row['period_key']] = (int) $row['total'];
        }
    }

    $statusCounts = array_map(static function (array $row): array {
        return ['status' => (string) $row['status'], 'total' => (int) $row['total']];
    }, $db->query('SELECT status, COUNT(*) AS total FROM equipment GROUP BY status ORDER BY total DESC')->fetchAll());

    $values = array_values($buckets);
    $trend = [];
    foreach ($labels as $i => $label) {
        $trend[] = ['label' => $label, 'total' => $values[$i] ?? 0];
    }

    apiSuccess('Report retrieved successfully.', [
        'period' => $period,
        'inventory' => [
            'total_equipment' => (int) $stats['total_equipment'],
            'available_equipment' => (int) $stats['available_equipment'],
            'pending_requests' => (int) $stats['pending_requests'],
        ],
        'borrowing' => [
            'overdue' => (int) $stats['overdue'],
            'total_users' => (int) $stats['total_users'],
        ],
        'equipment_status' => $statusCounts,
        'request_trend' => $trend,
        'requests_in_period' => array_sum($values),
    ]);
}

/* -------------------------------------------------------------- Announcements */

function apiAdminAnnouncementSave(int $id): void
{
    $admin = apiAdmin();
    $db = apiDb();
    $body = apiRequestBody();
    $title = apiString($body, 'title');
    $message = apiString($body, 'message');

    $errors = [];
    if ($title === '' || strlen($title) > 200) {
        $errors['title'] = 'A title of up to 200 characters is required.';
    }
    if ($message === '') {
        $errors['message'] = 'A message is required.';
    }
    if ($errors) {
        apiValidationError($errors, 'Announcement title and message are required.');
    }

    if ($id > 0) {
        $exists = $db->prepare('SELECT announcement_id FROM announcements WHERE announcement_id = :id LIMIT 1');
        $exists->execute(['id' => $id]);
        if (!$exists->fetch()) {
            apiError(404, 'Announcement not found.');
        }
        $db->prepare('UPDATE announcements SET title = :title, message = :message WHERE announcement_id = :id')->execute(['title' => $title, 'message' => $message, 'id' => $id]);
        $text = 'Announcement updated for all accounts.';
        $status = 200;
    } else {
        $db->prepare('INSERT INTO announcements (title, message, created_by, created_at) VALUES (:title, :message, :created_by, NOW())')->execute([
            'title' => $title,
            'message' => $message,
            'created_by' => $admin['user_id'],
        ]);
        $id = (int) $db->lastInsertId();
        $text = 'Announcement published successfully.';
        $status = 201;
    }

    $row = $db->prepare('SELECT a.*, u.full_name AS created_by_name FROM announcements a JOIN users u ON u.user_id = a.created_by WHERE a.announcement_id = :id');
    $row->execute(['id' => $id]);
    apiSuccess($text, apiAnnouncementResource($row->fetch()), $status);
}

function apiAdminAnnouncementCreate(): void
{
    apiAdminAnnouncementSave(0);
}

function apiAdminAnnouncementUpdate(int $id): void
{
    apiAdminAnnouncementSave($id);
}

function apiAdminAnnouncementDelete(int $id): void
{
    apiAdmin();
    $db = apiDb();
    $delete = $db->prepare('DELETE FROM announcements WHERE announcement_id = :id');
    $delete->execute(['id' => $id]);
    if ($delete->rowCount() === 0) {
        apiError(404, 'Announcement was not found.');
    }
    apiSuccess('Announcement deleted.', ['announcement_id' => $id]);
}
