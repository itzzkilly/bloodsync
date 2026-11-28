ALTER TABLE hospitals
    ADD COLUMN email VARCHAR(150) NULL AFTER username;

CREATE TABLE IF NOT EXISTS password_resets (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    account_type ENUM('donor', 'hospital', 'chapter') NULL,
    account_id INT NULL,
    token_hash CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NULL,
    ip_address VARCHAR(45) NOT NULL,
    expires_at DATETIME NULL,
    used_at DATETIME NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_password_resets_token_hash (token_hash),
    KEY idx_password_resets_ip_created (ip_address, created_at),
    KEY idx_password_resets_account_created (account_type, account_id, created_at),
    KEY idx_password_resets_expiry (expires_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
