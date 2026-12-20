-- Schema de bază, comună tuturor aplicațiilor. {P} = prefixul aplicației din config.php.
-- Toate tabelele sunt utf8mb4: serverul are latin1 ca implicit.

CREATE TABLE IF NOT EXISTS `{P}users` (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  pseudonym VARCHAR(20) NULL,
  email VARCHAR(190) NULL,
  code_hash CHAR(64) NULL,
  grp VARCHAR(50) NULL,
  created_at DATETIME NOT NULL,
  last_seen_at DATETIME NULL,
  deleted_at DATETIME NULL,
  UNIQUE KEY uq_code (code_hash),
  KEY ix_email (email)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `{P}sessions` (
  token_hash CHAR(64) PRIMARY KEY,
  user_id INT UNSIGNED NOT NULL,
  created_at DATETIME NOT NULL,
  expires_at DATETIME NOT NULL,
  KEY ix_user (user_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `{P}login_codes` (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  email VARCHAR(190) NOT NULL,
  code_hash CHAR(64) NOT NULL,
  attempts TINYINT UNSIGNED NOT NULL DEFAULT 0,
  created_at DATETIME NOT NULL,
  expires_at DATETIME NOT NULL,
  used_at DATETIME NULL,
  KEY ix_email (email)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `{P}consents` (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  user_id INT UNSIGNED NOT NULL,
  version VARCHAR(20) NOT NULL,
  accepted_at DATETIME NOT NULL,
  withdrawn_at DATETIME NULL,
  KEY ix_user (user_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `{P}entries` (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  user_id INT UNSIGNED NOT NULL,
  client_uuid CHAR(36) NOT NULL,
  type VARCHAR(40) NOT NULL,
  data LONGTEXT NOT NULL CHECK (JSON_VALID(data)),
  created_at DATETIME NOT NULL,
  received_at DATETIME NOT NULL,
  deleted_at DATETIME NULL,
  UNIQUE KEY uq_client (user_id, client_uuid),
  KEY ix_type (type, created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `{P}files` (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  user_id INT UNSIGNED NOT NULL,
  stored_name VARCHAR(80) NOT NULL,
  mime VARCHAR(40) NOT NULL,
  size INT UNSIGNED NOT NULL,
  created_at DATETIME NOT NULL,
  KEY ix_user (user_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `{P}ai_usage` (
  user_id INT UNSIGNED NOT NULL,
  day DATE NOT NULL,
  calls INT UNSIGNED NOT NULL DEFAULT 0,
  PRIMARY KEY (user_id, day)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `{P}rate_limits` (
  rkey VARCHAR(120) PRIMARY KEY,
  win BIGINT NOT NULL,
  hits INT UNSIGNED NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `{P}admin_log` (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  action VARCHAR(60) NOT NULL,
  detail VARCHAR(500) NULL,
  created_at DATETIME NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
