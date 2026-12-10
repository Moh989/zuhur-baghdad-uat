CREATE TABLE IF NOT EXISTS user_cashboxes (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  user_id BIGINT UNSIGNED NOT NULL,
  cashbox_type ENUM('cash','pos') NOT NULL DEFAULT 'cash',
  name VARCHAR(180) NOT NULL,
  status ENUM('active','inactive') NOT NULL DEFAULT 'active',
  created_by BIGINT UNSIGNED NULL,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at TIMESTAMP NULL DEFAULT NULL ON UPDATE CURRENT_TIMESTAMP,
  deleted_at TIMESTAMP NULL DEFAULT NULL,
  CONSTRAINT fk_user_cashboxes_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE,
  CONSTRAINT fk_user_cashboxes_creator FOREIGN KEY (created_by) REFERENCES users(id) ON DELETE SET NULL,
  UNIQUE KEY uq_user_cashboxes_user_type (user_id, cashbox_type),
  INDEX idx_user_cashboxes_status (status)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT IGNORE INTO user_cashboxes (user_id, cashbox_type, name, status, created_by, created_at)
SELECT users.id, 'cash', CONCAT('صندوق النقد - ', users.name), 'active', users.id, NOW()
FROM users
WHERE users.deleted_at IS NULL;

INSERT IGNORE INTO user_cashboxes (user_id, cashbox_type, name, status, created_by, created_at)
SELECT users.id, 'pos', CONCAT('صندوق POS - ', users.name), 'active', users.id, NOW()
FROM users
WHERE users.deleted_at IS NULL;
