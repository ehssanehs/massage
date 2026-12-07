-- Extra services performed during a massage session (hot stones add-on, extra
-- 15 minutes, a scrub, ...). The price is added to the session's final amount.
CREATE TABLE IF NOT EXISTS session_addons (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  session_id BIGINT UNSIGNED NOT NULL,
  title VARCHAR(190) NOT NULL,
  duration_minutes INT NOT NULL DEFAULT 0,
  price DECIMAL(15,2) NOT NULL DEFAULT 0,
  created_at DATETIME NULL,
  updated_at DATETIME NULL,
  INDEX idx_addon_session (session_id),
  CONSTRAINT fk_addon_session FOREIGN KEY (session_id) REFERENCES massage_sessions(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

SET @sql = (SELECT IF(
  (SELECT COUNT(*) FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'massage_sessions' AND COLUMN_NAME = 'addons_total') = 0,
  'ALTER TABLE massage_sessions ADD COLUMN addons_total DECIMAL(15,2) NOT NULL DEFAULT 0 AFTER discount',
  'DO 0'));
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;
