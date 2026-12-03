-- TEST ONLY: sample data for exercising the mobile REST API (api/v1) on a disposable/local database.
-- Import AFTER database/techborrow_db.sql, database/migrations/001_create_api_tokens.sql and docs/demo-accounts.sql.
-- Adds a second instructor (for cross-user access tests), two categories and four equipment items.
-- Password for the extra instructor is the same demo password as docs/demo-accounts.sql (BorrowDemo#2026).
-- Never import into a production database.

INSERT INTO users (full_name, email, password_hash, role, department, student_number, account_status)
VALUES ('TechBorrow Demo Instructor 2', 'demo.instructor2@example.test', '$2y$10$E7KUjW9c6nfhCh1reQZygudfXvAYIGHjH9b81NWeAB2SpOM80wN4G', 'instructor', 'DEMO', NULL, 'active');

INSERT INTO categories (name, description) VALUES
    ('API Test - Projectors', 'Sample category for API testing'),
    ('API Test - Microcontrollers', 'Sample category for API testing');

INSERT INTO equipment (category_id, equipment_code, name, brand, model, total_quantity, available_quantity, `condition`, status, location)
SELECT category_id, 'APITEST-PRJ-001', 'Epson EB-X51 Projector', 'Epson', 'EB-X51', 3, 3, 'good', 'available', 'Equipment Room A' FROM categories WHERE name = 'API Test - Projectors';
INSERT INTO equipment (category_id, equipment_code, name, brand, model, total_quantity, available_quantity, `condition`, status, location)
SELECT category_id, 'APITEST-ARD-001', 'Arduino Uno R3 Starter Kit', 'Arduino', 'Uno R3', 5, 5, 'excellent', 'available', 'Equipment Room B' FROM categories WHERE name = 'API Test - Microcontrollers';
INSERT INTO equipment (category_id, equipment_code, name, brand, model, total_quantity, available_quantity, `condition`, status, location)
SELECT category_id, 'APITEST-ARD-002', 'Raspberry Pi 4 Kit', 'Raspberry Pi', '4 Model B', 2, 0, 'good', 'maintenance', 'Repair Bench' FROM categories WHERE name = 'API Test - Microcontrollers';
INSERT INTO equipment (category_id, equipment_code, name, brand, model, total_quantity, available_quantity, `condition`, status, location)
SELECT category_id, 'APITEST-PRJ-OLD', 'Archived Overhead Projector', 'Generic', 'OHP-1', 1, 0, 'fair', 'archived', 'Storage' FROM categories WHERE name = 'API Test - Projectors';
