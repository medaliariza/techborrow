<?php
/**
 * Public student borrowing endpoints (no account / token needed).
 *
 * Mirrors the web flow student-borrow.php + actions/submit-student-request.php:
 *  GET  /student-requests/equipment  -> the same equipment list the web form offers
 *                                       (status not maintenance / unavailable / archived);
 *                                       with start_datetime + due_datetime it also
 *                                       returns how many units are free for that period.
 *  POST /student-requests            -> multipart/form-data, same fields and rules as
 *                                       the web form, including the portrait photo.
 *
 * Business rules kept exactly as on the web:
 *  - every field required; name/number/email/department <= 150 chars,
 *    purpose and location_room <= 255; start before due; photo_consent = 1;
 *  - each equipment item only once (duplicates are rejected, not merged), quantity >= 1;
 *  - items in maintenance / unavailable / archived are refused; quantity must fit
 *    getEffectiveEquipmentAvailability() for the period;
 *  - portrait JPEG / PNG / WebP, <= 5 MB, stored in uploads/student-faces/;
 *  - an existing student record is reused only when BOTH student number and email
 *    match it; otherwise a student user with an unusable random password is created;
 *  - the request is saved as "pending" with quantity_approved = 0 for admin review.
 */

if (!defined('TECHBORROW_API')) {
    http_response_code(404);
    exit;
}

const TECHBORROW_STUDENT_PHOTO_MAX_BYTES = 5 * 1024 * 1024;
const TECHBORROW_STUDENT_PHOTO_TYPES = [
    'image/jpeg' => 'jpg',
    'image/png' => 'png',
    'image/webp' => 'webp',
];

function apiStudentEquipmentIndex(): void
{
    $db = apiDb();

    $startInput = apiString($_GET, 'start_datetime');
    $dueInput = apiString($_GET, 'due_datetime');
    $start = null;
    $due = null;
    if ($startInput !== '' || $dueInput !== '') {
        $start = apiParseDateTime($startInput);
        $due = apiParseDateTime($dueInput);
        $errors = [];
        if ($start === null) {
            $errors['start_datetime'] = 'A valid start date and time is required (YYYY-MM-DDTHH:MM).';
        }
        if ($due === null) {
            $errors['due_datetime'] = 'A valid due date and time is required (YYYY-MM-DDTHH:MM).';
        }
        if ($start !== null && $due !== null && strtotime($start) >= strtotime($due)) {
            $errors['due_datetime'] = 'The start date must be before the due date.';
        }
        if ($errors) {
            apiValidationError($errors);
        }
    }

    // Same list as student-borrow.php.
    $rows = $db->query("SELECT equipment_id, equipment_code, name FROM equipment WHERE status NOT IN ('maintenance', 'unavailable', 'archived') ORDER BY name")->fetchAll();

    apiSuccess('Equipment retrieved successfully.', array_map(static function (array $row) use ($db, $start, $due): array {
        $item = [
            'equipment_id' => (int) $row['equipment_id'],
            'equipment_code' => (string) $row['equipment_code'],
            'name' => (string) $row['name'],
            'available' => null,
        ];
        if ($start !== null && $due !== null) {
            $info = getEffectiveEquipmentAvailability($db, (int) $row['equipment_id'], $start, $due);
            $item['available'] = (int) $info['available'];
        }
        return $item;
    }, $rows));
}

function apiStudentRequestsStore(): void
{
    $method = strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? ''));
    $contentType = strtolower((string) ($_SERVER['CONTENT_TYPE'] ?? $_SERVER['HTTP_CONTENT_TYPE'] ?? ''));
    if ($method === 'POST' && strpos($contentType, 'multipart/form-data') === 0 && empty($_POST) && empty($_FILES)
        && (int) ($_SERVER['CONTENT_LENGTH'] ?? 0) > 0) {
        // PHP drops the whole body when it exceeds post_max_size.
        apiError(413, 'The upload is too large. Use a smaller portrait photo.');
    }
    if (strpos($contentType, 'multipart/form-data') !== 0) {
        apiError(415, 'Send this request as multipart/form-data (it includes a photo).');
    }

    $db = apiDb();
    $body = $_POST;

    $fullName = apiString($body, 'full_name');
    $studentNumber = apiString($body, 'student_number');
    $email = strtolower(apiString($body, 'email'));
    $department = apiString($body, 'department');
    $purpose = apiString($body, 'purpose');
    $locationRoom = apiString($body, 'location_room');
    $start = apiParseDateTime(apiString($body, 'start_datetime'));
    $due = apiParseDateTime(apiString($body, 'due_datetime'));
    $photoConsent = apiString($body, 'photo_consent');
    $equipmentIds = $body['equipment_id'] ?? [];
    $quantities = $body['quantity'] ?? [];
    $photo = $_FILES['student_photo'] ?? null;

    $errors = [];
    $required = static function (string $key, string $value, int $max, string $label) use (&$errors): void {
        if ($value === '') {
            $errors[$key] = $label . ' is required.';
        } elseif (strlen($value) > $max) {
            $errors[$key] = $label . ' must be ' . $max . ' characters or fewer.';
        }
    };
    $required('full_name', $fullName, 150, 'Full name');
    $required('student_number', $studentNumber, 50, 'Student number');
    if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
        $errors['email'] = 'A valid email address is required.';
    } elseif (strlen($email) > 150) {
        $errors['email'] = 'Email must be 150 characters or fewer.';
    }
    $required('department', $department, 150, 'Department');
    $required('purpose', $purpose, 255, 'Purpose');
    $required('location_room', $locationRoom, 255, 'Location / room');
    if ($start === null) {
        $errors['start_datetime'] = 'A valid start date and time is required (YYYY-MM-DDTHH:MM).';
    }
    if ($due === null) {
        $errors['due_datetime'] = 'A valid due date and time is required (YYYY-MM-DDTHH:MM).';
    }
    if ($start !== null && $due !== null && strtotime($start) >= strtotime($due)) {
        $errors['due_datetime'] = 'The start date must be before the due date.';
    }
    if ($photoConsent !== '1') {
        $errors['photo_consent'] = 'Consent to the portrait review is required.';
    }
    if (!is_array($equipmentIds) || !is_array($quantities) || count($equipmentIds) === 0) {
        $errors['items'] = 'Select at least one equipment item.';
    } elseif (count($equipmentIds) > TECHBORROW_MAX_REQUEST_ITEMS) {
        $errors['items'] = 'A request may contain at most ' . TECHBORROW_MAX_REQUEST_ITEMS . ' items.';
    }

    if (!$photo || !is_array($photo) || is_array($photo['error'] ?? null)) {
        $errors['student_photo'] = 'Upload a portrait photo smaller than 5 MB.';
    } elseif (in_array($photo['error'], [UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE], true)) {
        $errors['student_photo'] = 'The portrait is larger than the server allows. Use a smaller photo.';
    } elseif ($photo['error'] !== UPLOAD_ERR_OK || $photo['size'] <= 0 || $photo['size'] > TECHBORROW_STUDENT_PHOTO_MAX_BYTES || !is_uploaded_file($photo['tmp_name'])) {
        $errors['student_photo'] = 'Upload a portrait photo smaller than 5 MB.';
    }

    if ($errors) {
        apiValidationError($errors, 'Please complete every field with valid information, consent to the portrait review, and select at least one equipment item.');
    }

    if (!class_exists('finfo')) {
        apiError(500, 'Photo validation is unavailable on the server. Please contact the administrator.');
    }
    $mimeType = (new finfo(FILEINFO_MIME_TYPE))->file($photo['tmp_name']);
    if (!isset(TECHBORROW_STUDENT_PHOTO_TYPES[$mimeType])) {
        apiValidationError(['student_photo' => 'Portrait must be a JPEG, PNG, or WebP image.'], 'Portrait must be a JPEG, PNG, or WebP image.');
    }

    $itemsToInsert = [];
    $seenEquipment = [];
    foreach (array_values($equipmentIds) as $index => $rawEquipmentId) {
        $rawQuantity = array_values($quantities)[$index] ?? null;
        $equipmentId = apiPositiveInt(is_scalar($rawEquipmentId) ? (string) $rawEquipmentId : null);
        $quantity = apiPositiveInt(is_scalar($rawQuantity) ? (string) $rawQuantity : null);
        if ($equipmentId === null || $quantity === null || isset($seenEquipment[$equipmentId])) {
            apiValidationError(['items' => 'Select each equipment item only once and enter a quantity of at least one.'], 'Select each equipment item only once and enter a quantity of at least one.');
        }

        $check = $db->prepare('SELECT name, equipment_code, status FROM equipment WHERE equipment_id = :id LIMIT 1');
        $check->execute(['id' => $equipmentId]);
        $equipmentRow = $check->fetch();
        if (!$equipmentRow || in_array($equipmentRow['status'], ['maintenance', 'unavailable', 'archived'], true)) {
            apiValidationError(['items' => 'One of the selected equipment items is not available for requests.'], 'One of the selected equipment items is not available for requests.');
        }

        $availability = getEffectiveEquipmentAvailability($db, $equipmentId, $start, $due);
        if ($quantity > $availability['available']) {
            $itemName = $equipmentRow['name'] . ' (' . $equipmentRow['equipment_code'] . ')';
            apiError(409, $availability['available'] === 0
                ? $itemName . ' is not available for the selected dates.'
                : 'Requested quantity for ' . $itemName . ' exceeds the available quantity of ' . $availability['available'] . ' for the selected dates.');
        }

        $seenEquipment[$equipmentId] = true;
        $itemsToInsert[] = ['equipment_id' => $equipmentId, 'quantity' => $quantity];
    }

    $uploadDirectory = dirname(__DIR__, 2) . '/uploads/student-faces';
    if (!is_dir($uploadDirectory) && !mkdir($uploadDirectory, 0750, true) && !is_dir($uploadDirectory)) {
        error_log('API student request: could not create uploads/student-faces');
        apiError(500, 'The portrait upload folder could not be created. Please contact the administrator.');
    }

    $fileName = bin2hex(random_bytes(16)) . '.' . TECHBORROW_STUDENT_PHOTO_TYPES[$mimeType];
    $photoFilePath = $uploadDirectory . '/' . $fileName;
    $photoDatabasePath = 'uploads/student-faces/' . $fileName;
    if (!move_uploaded_file($photo['tmp_name'], $photoFilePath)) {
        error_log('API student request: could not save portrait (check folder permissions)');
        apiError(500, 'The portrait could not be saved. Please try again.');
    }

    try {
        $db->beginTransaction();
        $existing = $db->prepare('SELECT user_id, role, email, student_number FROM users WHERE student_number = :student_number OR email = :email LIMIT 1 FOR UPDATE');
        $existing->execute(['student_number' => $studentNumber, 'email' => $email]);
        $existingUser = $existing->fetch();

        if ($existingUser) {
            if ($existingUser['role'] !== 'student' || $existingUser['student_number'] !== $studentNumber || strcasecmp($existingUser['email'], $email) !== 0) {
                throw new InvalidArgumentException('That email or student number is already associated with a different account. Contact the administrator.');
            }
            $userId = (int) $existingUser['user_id'];
        } else {
            $userInsert = $db->prepare("INSERT INTO users (full_name, email, password_hash, role, department, student_number, account_status, created_at) VALUES (:full_name, :email, :password_hash, 'student', :department, :student_number, 'active', NOW())");
            $userInsert->execute([
                'full_name' => $fullName,
                'email' => $email,
                'password_hash' => password_hash(bin2hex(random_bytes(32)), PASSWORD_DEFAULT),
                'department' => $department,
                'student_number' => $studentNumber,
            ]);
            $userId = (int) $db->lastInsertId();
        }

        $requestInsert = $db->prepare("INSERT INTO borrowing_requests (user_id, purpose, activity_name, start_datetime, due_datetime, student_face_path, status, created_at) VALUES (:user_id, :purpose, :activity_name, :start_datetime, :due_datetime, :student_face_path, 'pending', NOW())");
        $requestInsert->execute([
            'user_id' => $userId,
            'purpose' => $purpose,
            'activity_name' => $locationRoom,
            'start_datetime' => $start,
            'due_datetime' => $due,
            'student_face_path' => $photoDatabasePath,
        ]);
        $requestId = (int) $db->lastInsertId();

        $itemInsert = $db->prepare('INSERT INTO request_items (request_id, equipment_id, quantity_requested, quantity_approved) VALUES (:request_id, :equipment_id, :quantity_requested, 0)');
        foreach ($itemsToInsert as $item) {
            $itemInsert->execute([
                'request_id' => $requestId,
                'equipment_id' => $item['equipment_id'],
                'quantity_requested' => $item['quantity'],
            ]);
        }

        $db->commit();
    } catch (InvalidArgumentException $e) {
        if ($db->inTransaction()) {
            $db->rollBack();
        }
        @unlink($photoFilePath);
        apiError(409, $e->getMessage());
    } catch (Throwable $e) {
        if ($db->inTransaction()) {
            $db->rollBack();
        }
        @unlink($photoFilePath);
        error_log('API student borrowing request failed: ' . $e->getMessage());
        apiError(500, 'The request could not be saved. Please try again or contact the administrator.');
    }

    // Only non-sensitive confirmation data: no user ID, email or photo path.
    apiSuccess(
        'Request #' . $requestId . ' submitted. An administrator will review it and mark it approved or unavailable.',
        [
            'request_id' => $requestId,
            'status' => 'pending',
            'start_datetime' => apiDateTime($start),
            'due_datetime' => apiDateTime($due),
            'items' => apiLoadRequestItems($db, [$requestId])[$requestId] ?? [],
        ],
        201
    );
}
