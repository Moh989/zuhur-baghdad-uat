-- ربط سندات التسوية بسجلات الإعفاءات والتخفيضات الخاصة بالطالب.
-- شغّل هذا الملف على قاعدة بيانات قائمة مرة واحدة فقط عند عدم الاعتماد على التحديث التلقائي من التطبيق.

SET NAMES utf8mb4 COLLATE utf8mb4_unicode_ci;

SET @discount_voucher_column_exists = (
  SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS
  WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'discounts' AND COLUMN_NAME = 'voucher_id'
);
SET @add_discount_voucher_column = IF(
  @discount_voucher_column_exists = 0,
  'ALTER TABLE `discounts` ADD COLUMN `voucher_id` BIGINT UNSIGNED NULL AFTER `installment_id`, ADD INDEX `idx_discounts_voucher` (`voucher_id`)',
  'SELECT 1'
);
PREPARE add_discount_voucher_column FROM @add_discount_voucher_column;
EXECUTE add_discount_voucher_column;
DEALLOCATE PREPARE add_discount_voucher_column;

SET @exemption_voucher_column_exists = (
  SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS
  WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'exemptions' AND COLUMN_NAME = 'voucher_id'
);
SET @add_exemption_voucher_column = IF(
  @exemption_voucher_column_exists = 0,
  'ALTER TABLE `exemptions` ADD COLUMN `voucher_id` BIGINT UNSIGNED NULL AFTER `installment_id`, ADD INDEX `idx_exemptions_voucher` (`voucher_id`)',
  'SELECT 1'
);
PREPARE add_exemption_voucher_column FROM @add_exemption_voucher_column;
EXECUTE add_exemption_voucher_column;
DEALLOCATE PREPARE add_exemption_voucher_column;
