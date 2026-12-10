-- Ensures production databases accept the current 1..12 installment policy.
ALTER TABLE `classes`
  MODIFY COLUMN `installments_count` TINYINT UNSIGNED NOT NULL DEFAULT 3;

UPDATE `classes`
SET `installments_count` = LEAST(GREATEST(`installments_count`, 1), 12),
    `updated_at` = NOW()
WHERE `deleted_at` IS NULL
  AND (`installments_count` < 1 OR `installments_count` > 12);
