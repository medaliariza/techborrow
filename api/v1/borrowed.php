<?php
/**
 * Borrowed equipment and return history (instructor role, own records only).
 *
 * Uses the same query as instructor/my-borrowed-items.php (one row per
 * transaction item, with return details). The web page shows both lists on one
 * screen (instructor/return-history.php redirects there); the API splits them:
 *  - /my-borrowed-items : transactions still out (status borrowed or overdue)
 *  - /return-history    : items with at least one recorded return
 */

if (!defined('TECHBORROW_API')) {
    http_response_code(404);
    exit;
}

const TECHBORROW_BORROWED_SQL = 'SELECT bt.transaction_id, bt.request_id, bt.release_datetime, bt.expected_return_datetime, bt.status, (bt.status IN ("borrowed", "overdue") AND bt.expected_return_datetime < NOW()) AS is_overdue, e.equipment_id, e.equipment_code, e.name AS equipment_name, bti.quantity_released, CASE WHEN bt.status = "returned" THEN bti.quantity_released ELSE bti.quantity_returned END AS quantity_returned, return_details.return_datetime, return_details.return_condition, return_details.return_remarks FROM borrow_transactions bt JOIN borrow_transaction_items bti ON bti.transaction_id = bt.transaction_id JOIN equipment e ON e.equipment_id = bti.equipment_id LEFT JOIN (SELECT rr.transaction_id, COALESCE(ri.equipment_id, bti_return.equipment_id) AS equipment_id, MAX(COALESCE(ri.returned_at, rr.return_datetime)) AS return_datetime, GROUP_CONCAT(DISTINCT COALESCE(ri.`condition`, rr.`condition`) SEPARATOR ", ") AS return_condition, GROUP_CONCAT(DISTINCT COALESCE(NULLIF(ri.remarks, ""), rr.remarks) SEPARATOR "; ") AS return_remarks FROM return_records rr LEFT JOIN return_items ri ON ri.return_id = rr.return_id LEFT JOIN borrow_transaction_items bti_return ON bti_return.transaction_id = rr.transaction_id AND (ri.return_item_id IS NULL OR ri.equipment_id = bti_return.equipment_id) GROUP BY rr.transaction_id, COALESCE(ri.equipment_id, bti_return.equipment_id)) return_details ON return_details.transaction_id = bt.transaction_id AND return_details.equipment_id = bti.equipment_id WHERE bt.user_id = :user_id';

function apiBorrowedRowResource(array $row): array
{
    $released = (int) $row['quantity_released'];
    $returned = (int) $row['quantity_returned'];

    return [
        'transaction_id' => (int) $row['transaction_id'],
        'request_id' => $row['request_id'] !== null ? (int) $row['request_id'] : null,
        'equipment_id' => (int) $row['equipment_id'],
        'equipment_code' => (string) $row['equipment_code'],
        'equipment_name' => (string) $row['equipment_name'],
        'quantity_released' => $released,
        'quantity_returned' => $returned,
        'quantity_outstanding' => max(0, $released - $returned),
        'status' => (string) $row['status'],
        'is_overdue' => (int) $row['is_overdue'] === 1,
        'release_datetime' => apiDateTime($row['release_datetime']),
        'expected_return_datetime' => apiDateTime($row['expected_return_datetime']),
        'return_datetime' => apiDateTime($row['return_datetime']),
        'return_condition' => $row['return_condition'] !== null ? (string) $row['return_condition'] : null,
        'return_remarks' => $row['return_remarks'] !== null && $row['return_remarks'] !== '' ? (string) $row['return_remarks'] : null,
    ];
}

function apiBorrowedQuery(string $extraWhere, string $orderBy): array
{
    $user = apiAuthenticate();
    $db = apiDb();
    apiRequireRole($user, ['instructor']);

    $stmt = $db->prepare(TECHBORROW_BORROWED_SQL . $extraWhere . ' ORDER BY ' . $orderBy);
    $stmt->execute(['user_id' => (int) $user['user_id']]);
    return array_map('apiBorrowedRowResource', $stmt->fetchAll());
}

function apiBorrowedItems(): void
{
    $rows = apiBorrowedQuery(' AND bt.status IN ("borrowed", "overdue")', 'bt.expected_return_datetime ASC, bt.transaction_id DESC, e.name');
    apiSuccess('Borrowed items retrieved successfully.', $rows);
}

function apiReturnHistory(): void
{
    $rows = apiBorrowedQuery(' AND (bt.status = "returned" OR return_details.return_datetime IS NOT NULL)', 'COALESCE(return_details.return_datetime, bt.release_datetime) DESC, bt.transaction_id DESC, e.name');
    apiSuccess('Return history retrieved successfully.', $rows);
}
