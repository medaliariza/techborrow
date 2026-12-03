-- TechBorrow schema for SQLite (equivalent of database/techborrow_db.sql + migrations/001_create_api_tokens.sql).
-- Create the database with:  php scripts/init-sqlite.php
-- Notes on the MySQL -> SQLite mapping:
--   ENUM(...)                      -> TEXT with a CHECK constraint
--   VARCHAR/TEXT                   -> TEXT COLLATE NOCASE (case-insensitive, like MySQL's default collation)
--   DEFAULT CURRENT_TIMESTAMP      -> DEFAULT (datetime('now','localtime'))  (MySQL stores local time; SQLite's CURRENT_TIMESTAMP is UTC)
--   ON UPDATE CURRENT_TIMESTAMP    -> AFTER UPDATE trigger
--   AUTO_INCREMENT                 -> INTEGER PRIMARY KEY AUTOINCREMENT
-- Foreign keys are enforced because the application enables PRAGMA foreign_keys on every connection.

PRAGMA foreign_keys = ON;

CREATE TABLE users (
    user_id INTEGER PRIMARY KEY AUTOINCREMENT,
    full_name TEXT COLLATE NOCASE NOT NULL,
    email TEXT COLLATE NOCASE NOT NULL UNIQUE,
    password_hash TEXT NOT NULL,
    role TEXT COLLATE NOCASE NOT NULL DEFAULT 'instructor' CHECK (role IN ('instructor', 'admin', 'student')),
    department TEXT COLLATE NOCASE DEFAULT NULL,
    student_number TEXT COLLATE NOCASE DEFAULT NULL UNIQUE,
    account_status TEXT COLLATE NOCASE NOT NULL DEFAULT 'active' CHECK (account_status IN ('active', 'inactive', 'suspended')),
    created_at DATETIME NOT NULL DEFAULT (datetime('now','localtime'))
);

CREATE TABLE categories (
    category_id INTEGER PRIMARY KEY AUTOINCREMENT,
    name TEXT COLLATE NOCASE NOT NULL UNIQUE,
    description TEXT,
    created_at DATETIME NOT NULL DEFAULT (datetime('now','localtime'))
);

CREATE TABLE equipment (
    equipment_id INTEGER PRIMARY KEY AUTOINCREMENT,
    category_id INTEGER REFERENCES categories(category_id),
    equipment_code TEXT COLLATE NOCASE NOT NULL UNIQUE,
    name TEXT COLLATE NOCASE NOT NULL,
    brand TEXT COLLATE NOCASE DEFAULT NULL,
    model TEXT COLLATE NOCASE DEFAULT NULL,
    serial_number TEXT COLLATE NOCASE DEFAULT NULL,
    total_quantity INTEGER NOT NULL DEFAULT 1,
    available_quantity INTEGER NOT NULL DEFAULT 1,
    `condition` TEXT COLLATE NOCASE NOT NULL DEFAULT 'good' CHECK (`condition` IN ('excellent', 'good', 'fair', 'damaged', 'maintenance')),
    status TEXT COLLATE NOCASE NOT NULL DEFAULT 'available' CHECK (status IN ('available', 'reserved', 'borrowed', 'maintenance', 'unavailable', 'archived')),
    location TEXT COLLATE NOCASE DEFAULT NULL,
    photo_url TEXT DEFAULT NULL,
    created_at DATETIME NOT NULL DEFAULT (datetime('now','localtime')),
    updated_at DATETIME DEFAULT (datetime('now','localtime'))
);

CREATE TABLE borrowing_requests (
    request_id INTEGER PRIMARY KEY AUTOINCREMENT,
    user_id INTEGER NOT NULL REFERENCES users(user_id),
    purpose TEXT COLLATE NOCASE NOT NULL,
    activity_name TEXT COLLATE NOCASE NOT NULL,
    start_datetime DATETIME NOT NULL,
    due_datetime DATETIME NOT NULL,
    student_face_path TEXT DEFAULT NULL,
    status TEXT COLLATE NOCASE NOT NULL DEFAULT 'pending' CHECK (status IN ('pending', 'approved', 'borrowed', 'returned', 'unavailable', 'cancelled')),
    created_at DATETIME NOT NULL DEFAULT (datetime('now','localtime')),
    updated_at DATETIME DEFAULT (datetime('now','localtime'))
);

CREATE TABLE request_items (
    request_item_id INTEGER PRIMARY KEY AUTOINCREMENT,
    request_id INTEGER NOT NULL REFERENCES borrowing_requests(request_id) ON DELETE CASCADE,
    equipment_id INTEGER NOT NULL REFERENCES equipment(equipment_id),
    quantity_requested INTEGER NOT NULL,
    quantity_approved INTEGER NOT NULL DEFAULT 0
);

CREATE TABLE request_reviews (
    review_id INTEGER PRIMARY KEY AUTOINCREMENT,
    request_id INTEGER NOT NULL REFERENCES borrowing_requests(request_id) ON DELETE CASCADE,
    reviewed_by INTEGER NOT NULL REFERENCES users(user_id),
    decision TEXT COLLATE NOCASE NOT NULL CHECK (decision IN ('approve', 'reject')),
    reason TEXT,
    reviewed_at DATETIME NOT NULL DEFAULT (datetime('now','localtime'))
);

CREATE TABLE borrow_transactions (
    transaction_id INTEGER PRIMARY KEY AUTOINCREMENT,
    request_id INTEGER DEFAULT NULL REFERENCES borrowing_requests(request_id),
    user_id INTEGER NOT NULL REFERENCES users(user_id),
    released_by INTEGER NOT NULL REFERENCES users(user_id),
    release_datetime DATETIME NOT NULL DEFAULT (datetime('now','localtime')),
    expected_return_datetime DATETIME NOT NULL,
    status TEXT COLLATE NOCASE NOT NULL DEFAULT 'borrowed' CHECK (status IN ('borrowed', 'returned', 'overdue')),
    created_at DATETIME NOT NULL DEFAULT (datetime('now','localtime'))
);

CREATE TABLE borrow_transaction_items (
    transaction_item_id INTEGER PRIMARY KEY AUTOINCREMENT,
    transaction_id INTEGER NOT NULL REFERENCES borrow_transactions(transaction_id) ON DELETE CASCADE,
    equipment_id INTEGER NOT NULL REFERENCES equipment(equipment_id),
    quantity_released INTEGER NOT NULL,
    quantity_returned INTEGER NOT NULL DEFAULT 0
);

CREATE TABLE return_records (
    return_id INTEGER PRIMARY KEY AUTOINCREMENT,
    transaction_id INTEGER NOT NULL REFERENCES borrow_transactions(transaction_id) ON DELETE CASCADE,
    user_id INTEGER NOT NULL REFERENCES users(user_id),
    inspected_by INTEGER NOT NULL REFERENCES users(user_id),
    return_datetime DATETIME NOT NULL DEFAULT (datetime('now','localtime')),
    `condition` TEXT COLLATE NOCASE NOT NULL DEFAULT 'good' CHECK (`condition` IN ('good', 'damaged', 'incomplete', 'maintenance')),
    remarks TEXT
);

CREATE TABLE return_items (
    return_item_id INTEGER PRIMARY KEY AUTOINCREMENT,
    return_id INTEGER NOT NULL REFERENCES return_records(return_id) ON DELETE CASCADE,
    equipment_id INTEGER NOT NULL REFERENCES equipment(equipment_id),
    quantity_returned INTEGER NOT NULL,
    returned_at DATETIME NOT NULL DEFAULT (datetime('now','localtime')),
    `condition` TEXT COLLATE NOCASE NOT NULL DEFAULT 'good' CHECK (`condition` IN ('good', 'damaged', 'incomplete', 'maintenance')),
    remarks TEXT
);

CREATE TABLE maintenance_records (
    maintenance_id INTEGER PRIMARY KEY AUTOINCREMENT,
    equipment_id INTEGER NOT NULL REFERENCES equipment(equipment_id),
    reported_by INTEGER NOT NULL REFERENCES users(user_id),
    issue_description TEXT NOT NULL,
    status TEXT COLLATE NOCASE NOT NULL DEFAULT 'reported' CHECK (status IN ('reported', 'in_progress', 'completed')),
    assigned_to TEXT COLLATE NOCASE DEFAULT NULL,
    reported_at DATETIME NOT NULL DEFAULT (datetime('now','localtime')),
    completed_at DATETIME DEFAULT NULL
);

CREATE TABLE notifications (
    notification_id INTEGER PRIMARY KEY AUTOINCREMENT,
    user_id INTEGER NOT NULL REFERENCES users(user_id),
    title TEXT COLLATE NOCASE NOT NULL,
    message TEXT NOT NULL,
    is_read INTEGER NOT NULL DEFAULT 0,
    created_at DATETIME NOT NULL DEFAULT (datetime('now','localtime'))
);

CREATE TABLE announcements (
    announcement_id INTEGER PRIMARY KEY AUTOINCREMENT,
    title TEXT COLLATE NOCASE NOT NULL,
    message TEXT NOT NULL,
    created_by INTEGER NOT NULL REFERENCES users(user_id),
    created_at DATETIME NOT NULL DEFAULT (datetime('now','localtime'))
);

CREATE TABLE audit_logs (
    audit_id INTEGER PRIMARY KEY AUTOINCREMENT,
    user_id INTEGER NOT NULL REFERENCES users(user_id),
    action TEXT COLLATE NOCASE NOT NULL,
    entity_type TEXT COLLATE NOCASE NOT NULL,
    entity_id INTEGER NOT NULL,
    details TEXT,
    created_at DATETIME NOT NULL DEFAULT (datetime('now','localtime'))
);

CREATE TABLE api_tokens (
    token_id INTEGER PRIMARY KEY AUTOINCREMENT,
    user_id INTEGER NOT NULL REFERENCES users(user_id) ON DELETE CASCADE,
    token_hash TEXT NOT NULL UNIQUE,
    device_name TEXT DEFAULT NULL,
    created_at DATETIME NOT NULL DEFAULT (datetime('now','localtime')),
    last_used_at DATETIME DEFAULT NULL,
    expires_at DATETIME NOT NULL,
    revoked_at DATETIME DEFAULT NULL
);

CREATE INDEX idx_equipment_category ON equipment (category_id);
CREATE INDEX idx_borrowing_requests_user ON borrowing_requests (user_id);
CREATE INDEX idx_borrowing_requests_status ON borrowing_requests (status);
CREATE INDEX idx_request_items_request ON request_items (request_id);
CREATE INDEX idx_request_items_equipment ON request_items (equipment_id);
CREATE INDEX idx_request_reviews_request ON request_reviews (request_id);
CREATE INDEX idx_borrow_transactions_user ON borrow_transactions (user_id);
CREATE INDEX idx_borrow_transactions_request ON borrow_transactions (request_id);
CREATE INDEX idx_borrow_transaction_items_tx ON borrow_transaction_items (transaction_id);
CREATE INDEX idx_return_records_tx ON return_records (transaction_id);
CREATE INDEX idx_return_items_return ON return_items (return_id);
CREATE INDEX idx_notifications_user ON notifications (user_id);
CREATE INDEX idx_api_tokens_user ON api_tokens (user_id);
CREATE INDEX idx_api_tokens_expires ON api_tokens (expires_at);

-- MySQL "ON UPDATE CURRENT_TIMESTAMP" equivalents (only when the statement did not set updated_at itself).
CREATE TRIGGER trg_equipment_updated_at AFTER UPDATE ON equipment
FOR EACH ROW WHEN NEW.updated_at IS OLD.updated_at
BEGIN
    UPDATE equipment SET updated_at = datetime('now','localtime') WHERE equipment_id = NEW.equipment_id;
END;

CREATE TRIGGER trg_borrowing_requests_updated_at AFTER UPDATE ON borrowing_requests
FOR EACH ROW WHEN NEW.updated_at IS OLD.updated_at
BEGIN
    UPDATE borrowing_requests SET updated_at = datetime('now','localtime') WHERE request_id = NEW.request_id;
END;
