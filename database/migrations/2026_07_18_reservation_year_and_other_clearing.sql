-- Run this migration once on installations that do not use the automatic schema updater.
ALTER TABLE seat_reservations
    ADD COLUMN academic_year_id BIGINT UNSIGNED NULL AFTER requested_class_id,
    ADD INDEX idx_reservations_year (academic_year_id);

UPDATE seat_reservations
INNER JOIN students ON students.id = seat_reservations.student_id
SET seat_reservations.academic_year_id = students.academic_year_id
WHERE seat_reservations.academic_year_id IS NULL;

INSERT IGNORE INTO accounts (account_type_id, parent_id, code, name, status, created_at)
SELECT clearing_type.id,
       clearing_parent.id,
       '6030',
       'أخرى',
       'active',
       NOW()
FROM account_types AS clearing_type
LEFT JOIN accounts AS clearing_parent
    ON clearing_parent.code = '6000' AND clearing_parent.deleted_at IS NULL
LEFT JOIN accounts AS existing_account
    ON existing_account.code = '6030'
WHERE clearing_type.slug = 'clearing'
  AND clearing_type.deleted_at IS NULL
  AND existing_account.id IS NULL;

INSERT INTO system_settings (setting_key, setting_value, setting_type, group_name, is_public, created_at)
VALUES
    ('financial_year_start_date', '2025-09-01', 'text', 'finance', 0, NOW()),
    ('financial_year_end_date', '2026-08-31', 'text', 'finance', 0, NOW())
ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value), updated_at = NOW();
