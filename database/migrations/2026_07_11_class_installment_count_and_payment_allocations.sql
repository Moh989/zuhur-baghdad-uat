SET NAMES utf8mb4 COLLATE utf8mb4_unicode_ci;

SET @zuhur_column_exists = (
  SELECT COUNT(*)
  FROM INFORMATION_SCHEMA.COLUMNS
  WHERE TABLE_SCHEMA = DATABASE()
    AND TABLE_NAME = 'classes'
    AND COLUMN_NAME = 'installments_count'
);
SET @zuhur_add_column_sql = IF(
  @zuhur_column_exists = 0,
  'ALTER TABLE `classes` ADD COLUMN `installments_count` TINYINT UNSIGNED NOT NULL DEFAULT 3 AFTER `annual_fee`',
  'SELECT 1'
);
PREPARE zuhur_add_column_statement FROM @zuhur_add_column_sql;
EXECUTE zuhur_add_column_statement;
DEALLOCATE PREPARE zuhur_add_column_statement;

UPDATE `classes`
SET `installments_count` = 3
WHERE `installments_count` IS NULL OR `installments_count` = 0;
