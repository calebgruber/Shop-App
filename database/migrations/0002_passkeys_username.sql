-- Passkeys (WebAuthn) and optional usernames for sign-in.
-- Safe to re-run on MySQL 5.7+/8 and MariaDB.

SET @s = (SELECT IF(COUNT(*) = 0, 'ALTER TABLE users ADD COLUMN username VARCHAR(50) NULL AFTER email, ADD UNIQUE KEY uq_users_username (username)', 'SELECT 1') FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = 'users' AND column_name = 'username');
PREPARE st FROM @s;
EXECUTE st;
DEALLOCATE PREPARE st;

SET @s = (SELECT IF(COUNT(*) = 0, 'ALTER TABLE users ADD COLUMN passkey_handle CHAR(32) NULL AFTER password_hash', 'SELECT 1') FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = 'users' AND column_name = 'passkey_handle');
PREPARE st FROM @s;
EXECUTE st;
DEALLOCATE PREPARE st;

CREATE TABLE IF NOT EXISTS user_passkeys (
  id             INT UNSIGNED NOT NULL AUTO_INCREMENT,
  user_id        INT UNSIGNED NOT NULL,
  name           VARCHAR(100) NOT NULL,
  credential_id  VARCHAR(400) CHARACTER SET ascii COLLATE ascii_bin NOT NULL COMMENT 'base64url',
  public_key     TEXT         NOT NULL COMMENT 'PEM (SPKI)',
  sign_count     INT UNSIGNED NOT NULL DEFAULT 0,
  transports     VARCHAR(100) NULL,
  created_at     DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  last_used_at   DATETIME     NULL,
  PRIMARY KEY (id),
  UNIQUE KEY uq_passkey_credential (credential_id),
  KEY idx_passkey_user (user_id),
  CONSTRAINT fk_passkey_user FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
