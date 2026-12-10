SET NAMES utf8mb4 COLLATE utf8mb4_unicode_ci;

SET @zuhur_vouchers_school_exists = (
  SELECT COUNT(*)
  FROM INFORMATION_SCHEMA.COLUMNS
  WHERE TABLE_SCHEMA = DATABASE()
    AND TABLE_NAME = 'vouchers'
    AND COLUMN_NAME = 'school_id'
);

SET @zuhur_vouchers_school_sql = IF(
  @zuhur_vouchers_school_exists = 0,
  'ALTER TABLE `vouchers` ADD COLUMN `school_id` BIGINT UNSIGNED NULL AFTER `payment_id`',
  'SELECT 1'
);
PREPARE zuhur_vouchers_school_statement FROM @zuhur_vouchers_school_sql;
EXECUTE zuhur_vouchers_school_statement;
DEALLOCATE PREPARE zuhur_vouchers_school_statement;

SET @zuhur_vouchers_school_index_exists = (
  SELECT COUNT(*)
  FROM INFORMATION_SCHEMA.STATISTICS
  WHERE TABLE_SCHEMA = DATABASE()
    AND TABLE_NAME = 'vouchers'
    AND INDEX_NAME = 'idx_vouchers_school'
);

SET @zuhur_vouchers_school_index_sql = IF(
  @zuhur_vouchers_school_index_exists = 0,
  'ALTER TABLE `vouchers` ADD INDEX `idx_vouchers_school` (`school_id`)',
  'SELECT 1'
);
PREPARE zuhur_vouchers_school_index_statement FROM @zuhur_vouchers_school_index_sql;
EXECUTE zuhur_vouchers_school_index_statement;
DEALLOCATE PREPARE zuhur_vouchers_school_index_statement;
