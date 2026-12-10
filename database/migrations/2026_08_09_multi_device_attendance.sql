-- Centralized attendance for multiple buildings and biometric devices.

CREATE TABLE IF NOT EXISTS attendance_buildings (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  name VARCHAR(160) NOT NULL,
  building_code VARCHAR(40) NOT NULL UNIQUE,
  status ENUM('active','inactive') NOT NULL DEFAULT 'active',
  created_by BIGINT UNSIGNED NULL,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at TIMESTAMP NULL DEFAULT NULL ON UPDATE CURRENT_TIMESTAMP,
  deleted_at TIMESTAMP NULL DEFAULT NULL,
  CONSTRAINT fk_attendance_buildings_creator FOREIGN KEY (created_by) REFERENCES users(id) ON DELETE SET NULL,
  INDEX idx_attendance_buildings_status (status,deleted_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

SET @column_exists := (
  SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS
  WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='attendance_devices' AND COLUMN_NAME='building_id'
);
SET @sql := IF(@column_exists=0,
  'ALTER TABLE attendance_devices ADD COLUMN building_id BIGINT UNSIGNED NULL AFTER token_hash',
  'SELECT 1');
PREPARE statement FROM @sql; EXECUTE statement; DEALLOCATE PREPARE statement;

SET @column_exists := (
  SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS
  WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='attendance_devices' AND COLUMN_NAME='employee_group'
);
SET @sql := IF(@column_exists=0,
  'ALTER TABLE attendance_devices ADD COLUMN employee_group ENUM(''drivers'',''staff'',''all'') NOT NULL DEFAULT ''all'' AFTER building_id',
  'SELECT 1');
PREPARE statement FROM @sql; EXECUTE statement; DEALLOCATE PREPARE statement;

SET @index_exists := (
  SELECT COUNT(*) FROM INFORMATION_SCHEMA.STATISTICS
  WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='attendance_devices' AND INDEX_NAME='idx_attendance_devices_building_group'
);
SET @sql := IF(@index_exists=0,
  'ALTER TABLE attendance_devices ADD INDEX idx_attendance_devices_building_group (building_id,employee_group,status)',
  'SELECT 1');
PREPARE statement FROM @sql; EXECUTE statement; DEALLOCATE PREPARE statement;

SET @constraint_exists := (
  SELECT COUNT(*) FROM INFORMATION_SCHEMA.TABLE_CONSTRAINTS
  WHERE CONSTRAINT_SCHEMA=DATABASE() AND TABLE_NAME='attendance_devices' AND CONSTRAINT_NAME='fk_attendance_devices_building'
);
SET @sql := IF(@constraint_exists=0,
  'ALTER TABLE attendance_devices ADD CONSTRAINT fk_attendance_devices_building FOREIGN KEY (building_id) REFERENCES attendance_buildings(id) ON DELETE SET NULL',
  'SELECT 1');
PREPARE statement FROM @sql; EXECUTE statement; DEALLOCATE PREPARE statement;

SET @column_exists := (
  SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS
  WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='employee_attendance_days' AND COLUMN_NAME='first_in_event_id'
);
SET @sql := IF(@column_exists=0,
  'ALTER TABLE employee_attendance_days ADD COLUMN first_in_event_id BIGINT UNSIGNED NULL AFTER attendance_date',
  'SELECT 1');
PREPARE statement FROM @sql; EXECUTE statement; DEALLOCATE PREPARE statement;

SET @column_exists := (
  SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS
  WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='employee_attendance_days' AND COLUMN_NAME='last_out_event_id'
);
SET @sql := IF(@column_exists=0,
  'ALTER TABLE employee_attendance_days ADD COLUMN last_out_event_id BIGINT UNSIGNED NULL AFTER first_in_event_id',
  'SELECT 1');
PREPARE statement FROM @sql; EXECUTE statement; DEALLOCATE PREPARE statement;

SET @column_exists := (
  SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS
  WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='employee_attendance_days' AND COLUMN_NAME='first_in_device_id'
);
SET @sql := IF(@column_exists=0,
  'ALTER TABLE employee_attendance_days ADD COLUMN first_in_device_id BIGINT UNSIGNED NULL AFTER first_in',
  'SELECT 1');
PREPARE statement FROM @sql; EXECUTE statement; DEALLOCATE PREPARE statement;

SET @column_exists := (
  SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS
  WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='employee_attendance_days' AND COLUMN_NAME='last_out_device_id'
);
SET @sql := IF(@column_exists=0,
  'ALTER TABLE employee_attendance_days ADD COLUMN last_out_device_id BIGINT UNSIGNED NULL AFTER last_out',
  'SELECT 1');
PREPARE statement FROM @sql; EXECUTE statement; DEALLOCATE PREPARE statement;

SET @column_exists := (
  SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS
  WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='employee_attendance_days' AND COLUMN_NAME='ignored_punches_count'
);
SET @sql := IF(@column_exists=0,
  'ALTER TABLE employee_attendance_days ADD COLUMN ignored_punches_count SMALLINT UNSIGNED NOT NULL DEFAULT 0 AFTER punches_count',
  'SELECT 1');
PREPARE statement FROM @sql; EXECUTE statement; DEALLOCATE PREPARE statement;

SET @index_exists := (
  SELECT COUNT(*) FROM INFORMATION_SCHEMA.STATISTICS
  WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='employee_attendance_days' AND INDEX_NAME='idx_attendance_days_source_devices'
);
SET @sql := IF(@index_exists=0,
  'ALTER TABLE employee_attendance_days ADD INDEX idx_attendance_days_source_devices (first_in_device_id,last_out_device_id)',
  'SELECT 1');
PREPARE statement FROM @sql; EXECUTE statement; DEALLOCATE PREPARE statement;
