-- TechBorrow mobile API - migration 001
-- Adds bearer-token storage for the Android/mobile REST API (api/v1).
-- Import AFTER database/techborrow_db.sql into the same database (phpMyAdmin > Import,
-- or: mysql -u root techborrow_db < database/migrations/001_create_api_tokens.sql).
-- Additive only: no existing table or column is changed. Safe to run more than once.
--
-- Only SHA-256 hashes of tokens are stored; plain tokens are never persisted.
-- Rollback: DROP TABLE api_tokens;

CREATE TABLE IF NOT EXISTS api_tokens (
    token_id INT AUTO_INCREMENT PRIMARY KEY,
    user_id INT NOT NULL,
    token_hash CHAR(64) NOT NULL,
    device_name VARCHAR(100) DEFAULT NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    last_used_at DATETIME DEFAULT NULL,
    expires_at DATETIME NOT NULL,
    revoked_at DATETIME DEFAULT NULL,
    UNIQUE KEY uq_api_tokens_hash (token_hash),
    KEY idx_api_tokens_user (user_id),
    KEY idx_api_tokens_expires (expires_at),
    CONSTRAINT fk_api_tokens_user FOREIGN KEY (user_id) REFERENCES users(user_id) ON DELETE CASCADE
);
