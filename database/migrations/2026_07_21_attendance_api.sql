-- Biometric attendance API, raw event queue, and daily employee summaries.

SET @biometric_exists := (
  SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS
  WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='employees' AND COLUMN_NAME='biometric_code'
);
SET @sql := IF(@biometric_exists=0, 'ALTER TABLE employees ADD COLUMN biometric_code VARCHAR(80) NULL AFTER employee_code', 'SELECT 1');
PREPARE statement FROM @sql; EXECUTE statement; DEALLOCATE PREPARE statement;

SET @biometric_index_exists := (
  SELECT COUNT(*) FROM INFORMATION_SCHEMA.STATISTICS
  WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='employees' AND INDEX_NAME='uq_employees_biometric_code'
);
SET @sql := IF(@biometric_index_exists=0, 'ALTER TABLE employees ADD UNIQUE INDEX uq_employees_biometric_code (biometric_code)', 'SELECT 1');
PREPARE statement FROM @sql; EXECUTE statement; DEALLOCATE PREPARE statement;

CREATE TABLE IF NOT EXISTS attendance_devices (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  name VARCHAR(160) NOT NULL,
  device_code VARCHAR(80) NOT NULL UNIQUE,
  token_hash CHAR(64) NOT NULL UNIQUE,
  allowed_ip VARCHAR(45) NULL,
  timezone VARCHAR(64) NOT NULL DEFAULT 'Asia/Baghdad',
  status ENUM('active','inactive') NOT NULL DEFAULT 'active',
  last_seen_at DATETIME NULL,
  last_ip VARCHAR(45) NULL,
  created_by BIGINT UNSIGNED NULL,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at TIMESTAMP NULL DEFAULT NULL ON UPDATE CURRENT_TIMESTAMP,
  deleted_at TIMESTAMP NULL DEFAULT NULL,
  CONSTRAINT fk_attendance_devices_creator FOREIGN KEY (created_by) REFERENCES users(id) ON DELETE SET NULL,
  INDEX idx_attendance_devices_status (status)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS attendance_raw_events (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  device_id BIGINT UNSIGNED NOT NULL,
  external_event_id VARCHAR(160) NOT NULL,
  employee_id BIGINT UNSIGNED NULL,
  employee_code VARCHAR(40) NULL,
  biometric_code VARCHAR(80) NULL,
  event_at DATETIME NOT NULL,
  event_type ENUM('in','out','auto') NOT NULL DEFAULT 'auto',
  verification_method VARCHAR(40) NULL,
  raw_payload LONGTEXT NULL,
  processing_status ENUM('pending','processed','rejected') NOT NULL DEFAULT 'pending',
  error_message VARCHAR(255) NULL,
  received_at DATETIME NOT NULL,
  processed_at DATETIME NULL,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at TIMESTAMP NULL DEFAULT NULL ON UPDATE CURRENT_TIMESTAMP,
  CONSTRAINT fk_attendance_events_device FOREIGN KEY (device_id) REFERENCES attendance_devices(id),
  CONSTRAINT fk_attendance_events_employee FOREIGN KEY (employee_id) REFERENCES employees(id) ON DELETE SET NULL,
  UNIQUE KEY uq_attendance_device_event (device_id, external_event_id),
  INDEX idx_attendance_events_processing (processing_status,id),
  INDEX idx_attendance_events_employee_date (employee_id,event_at),
  INDEX idx_attendance_events_biometric (biometric_code,event_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS employee_attendance_days (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  employee_id BIGINT UNSIGNED NOT NULL,
  attendance_date DATE NOT NULL,
  first_in DATETIME NULL,
  last_out DATETIME NULL,
  span_minutes INT UNSIGNED NOT NULL DEFAULT 0,
  punches_count SMALLINT UNSIGNED NOT NULL DEFAULT 0,
  attendance_status ENUM('present','incomplete') NOT NULL DEFAULT 'incomplete',
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at TIMESTAMP NULL DEFAULT NULL ON UPDATE CURRENT_TIMESTAMP,
  CONSTRAINT fk_attendance_days_employee FOREIGN KEY (employee_id) REFERENCES employees(id) ON DELETE CASCADE,
  UNIQUE KEY uq_employee_attendance_day (employee_id,attendance_date),
  INDEX idx_attendance_days_date (attendance_date,attendance_status)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT IGNORE INTO permissions (slug,name,module,description,created_at) VALUES
('hr.attendance','إدارة أجهزة البصمة','hr','إدارة أجهزة البصمة واستقبال ومعالجة سجلات الحضور والانصراف.',NOW());

INSERT IGNORE INTO role_permissions (role_id,permission_id)
SELECT roles.id,permissions.id FROM roles
INNER JOIN permissions ON permissions.slug='hr.attendance'
WHERE roles.slug IN ('super_admin','management');
