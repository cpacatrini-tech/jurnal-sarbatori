-- Abonamentele la notificări push (un rând pentru fiecare telefon). {P} = prefixul aplicației.
CREATE TABLE IF NOT EXISTS `{P}push_subs` (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  user_id INT UNSIGNED NOT NULL,
  endpoint VARCHAR(1000) NOT NULL,
  endpoint_hash CHAR(64) NOT NULL,
  created_at DATETIME NOT NULL,
  last_sent_day DATE NULL,
  UNIQUE KEY uq_endpoint (endpoint_hash),
  KEY ix_user (user_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
