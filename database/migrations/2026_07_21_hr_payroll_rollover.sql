-- Monthly HR payroll rollover. Safe for installations that already imported
-- 2026_07_21_hr_payroll.sql; runtime schema checks apply the same additions.

SET @status_exists := (
  SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS
  WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'payroll_runs' AND COLUMN_NAME = 'status'
);
SET @sql := IF(
  @status_exists = 0,
  "ALTER TABLE payroll_runs ADD COLUMN status ENUM('draft','calculated','closed') NOT NULL DEFAULT 'draft' AFTER notes",
  "ALTER TABLE payroll_runs MODIFY COLUMN status ENUM('draft','calculated','closed') NOT NULL DEFAULT 'draft'"
);
PREPARE statement FROM @sql; EXECUTE statement; DEALLOCATE PREPARE statement;

SET @closed_by_exists := (
  SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS
  WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'payroll_runs' AND COLUMN_NAME = 'closed_by'
);
SET @sql := IF(@closed_by_exists = 0, 'ALTER TABLE payroll_runs ADD COLUMN closed_by BIGINT UNSIGNED NULL AFTER generated_by', 'SELECT 1');
PREPARE statement FROM @sql; EXECUTE statement; DEALLOCATE PREPARE statement;

SET @closed_at_exists := (
  SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS
  WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'payroll_runs' AND COLUMN_NAME = 'closed_at'
);
SET @sql := IF(@closed_at_exists = 0, 'ALTER TABLE payroll_runs ADD COLUMN closed_at DATETIME NULL AFTER closed_by', 'SELECT 1');
PREPARE statement FROM @sql; EXECUTE statement; DEALLOCATE PREPARE statement;

SET @carried_from_exists := (
  SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS
  WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'payroll_runs' AND COLUMN_NAME = 'carried_from_run_id'
);
SET @sql := IF(@carried_from_exists = 0, 'ALTER TABLE payroll_runs ADD COLUMN carried_from_run_id BIGINT UNSIGNED NULL AFTER closed_at', 'SELECT 1');
PREPARE statement FROM @sql; EXECUTE statement; DEALLOCATE PREPARE statement;

SET @status_index_exists := (
  SELECT COUNT(*) FROM INFORMATION_SCHEMA.STATISTICS
  WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'payroll_runs' AND INDEX_NAME = 'idx_payroll_runs_status'
);
SET @sql := IF(@status_index_exists = 0, 'ALTER TABLE payroll_runs ADD INDEX idx_payroll_runs_status (status)', 'SELECT 1');
PREPARE statement FROM @sql; EXECUTE statement; DEALLOCATE PREPARE statement;
