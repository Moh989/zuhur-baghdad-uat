SET @db_name := DATABASE();

SET @sql := IF(
  (SELECT COUNT(*) FROM information_schema.statistics WHERE table_schema = @db_name AND table_name = 'vouchers' AND index_name = 'idx_vouchers_type_active_date') = 0,
  'ALTER TABLE vouchers ADD INDEX idx_vouchers_type_active_date (type, deleted_at, voucher_date, id)',
  'SELECT 1'
);
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @sql := IF(
  (SELECT COUNT(*) FROM information_schema.statistics WHERE table_schema = @db_name AND table_name = 'vouchers' AND index_name = 'idx_vouchers_organizer_type_active_date') = 0,
  'ALTER TABLE vouchers ADD INDEX idx_vouchers_organizer_type_active_date (organized_by, type, deleted_at, voucher_date, id)',
  'SELECT 1'
);
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @sql := IF(
  (SELECT COUNT(*) FROM information_schema.statistics WHERE table_schema = @db_name AND table_name = 'vouchers' AND index_name = 'idx_vouchers_school_type_active_date') = 0,
  'ALTER TABLE vouchers ADD INDEX idx_vouchers_school_type_active_date (school_id, type, deleted_at, voucher_date, id)',
  'SELECT 1'
);
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;
