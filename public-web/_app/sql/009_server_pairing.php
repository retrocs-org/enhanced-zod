<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
return <<<'SQL'
ALTER TABLE server_keys ADD COLUMN IF NOT EXISTS credential_expires_at DATETIME(6) NULL;

ALTER TABLE server_owners
 ADD COLUMN IF NOT EXISTS requested_mode ENUM('normal','conquest','hybrid') NOT NULL DEFAULT 'normal';

CREATE TABLE IF NOT EXISTS server_pairing_pins (
 pin_hash CHAR(64) CHARACTER SET ascii COLLATE ascii_bin PRIMARY KEY,
 account_id CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
 server_id VARCHAR(64) CHARACTER SET ascii COLLATE ascii_bin NULL,
 server_name VARCHAR(80) NOT NULL,
 requested_mode ENUM('normal','conquest','hybrid') NOT NULL,
 expires_at DATETIME(6) NOT NULL,
 FOREIGN KEY (account_id) REFERENCES accounts(id) ON DELETE CASCADE,
 FOREIGN KEY (server_id) REFERENCES server_keys(id) ON DELETE CASCADE,
 INDEX pairing_expiry (expires_at),
 INDEX pairing_owner (account_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

INSERT IGNORE INTO schema_migrations (version) VALUES (9);
SQL;
