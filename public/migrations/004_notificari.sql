-- Ce notificare (din reminder.slots) a primit fiecare telefon, în fiecare zi.
CREATE TABLE IF NOT EXISTS `{P}push_sent` (
  sub_id INT UNSIGNED NOT NULL,
  slot VARCHAR(20) NOT NULL,
  day DATE NOT NULL,
  PRIMARY KEY (sub_id, slot, day)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
