-- Every SMS the system sends (manual or automatic) is logged here, so the panel
-- can show what went out, to whom, and why a send failed.
CREATE TABLE IF NOT EXISTS sms_log (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  phone VARCHAR(20) NOT NULL,
  body TEXT NULL,
  provider VARCHAR(20) NULL,
  status VARCHAR(20) NOT NULL DEFAULT 'sent',
  error VARCHAR(255) NULL,
  trigger_name VARCHAR(30) NULL,
  customer_id BIGINT UNSIGNED NULL,
  user_id BIGINT UNSIGNED NULL,
  created_at DATETIME NULL,
  INDEX idx_sms_created (created_at),
  INDEX idx_sms_phone (phone)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
