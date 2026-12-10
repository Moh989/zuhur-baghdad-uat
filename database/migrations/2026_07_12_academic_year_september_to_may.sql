-- توحيد التقويم الدراسي: أيلول إلى أيار.
-- يرحّل الطلاب النشطين والمحجوزين وأقساطهم فقط إلى السنة الحالية المحددة؛
-- لا يلمس الطلاب المتخرجين أو المنسحبين أو السجلات المحذوفة منطقياً.

SET NAMES utf8mb4 COLLATE utf8mb4_unicode_ci;

UPDATE academic_years
SET end_date = DATE_SUB(DATE_ADD(start_date, INTERVAL 9 MONTH), INTERVAL 1 DAY),
    updated_at = NOW()
WHERE deleted_at IS NULL
  AND MONTH(start_date) = 9
  AND DAY(start_date) = 1;

UPDATE classes
SET installments_count = LEAST(GREATEST(installments_count, 1), 12),
    updated_at = NOW()
WHERE deleted_at IS NULL;

SET @current_year_id = COALESCE(
    (
        SELECT CAST(setting_value AS UNSIGNED)
        FROM system_settings
        WHERE setting_key = 'current_academic_year_id'
          AND deleted_at IS NULL
        LIMIT 1
    ),
    (
        SELECT id
        FROM academic_years
        WHERE is_current = 1
          AND status = 'active'
          AND deleted_at IS NULL
        ORDER BY start_date DESC
        LIMIT 1
    )
);

UPDATE academic_years
SET is_current = CASE WHEN id = @current_year_id THEN 1 ELSE 0 END,
    status = CASE WHEN id = @current_year_id THEN 'active' ELSE status END,
    updated_at = NOW()
WHERE @current_year_id IS NOT NULL
  AND deleted_at IS NULL;

INSERT INTO system_settings (setting_key, setting_value, setting_type, group_name, is_public, created_at)
SELECT 'current_academic_year_id', CAST(@current_year_id AS CHAR), 'number', 'academic', 1, NOW()
WHERE @current_year_id IS NOT NULL
ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value), updated_at = NOW();

UPDATE students
SET academic_year_id = @current_year_id,
    updated_at = NOW()
WHERE @current_year_id IS NOT NULL
  AND deleted_at IS NULL
  AND status IN ('active', 'reserved');

UPDATE installments
INNER JOIN students ON students.id = installments.student_id
SET installments.academic_year_id = @current_year_id,
    installments.updated_at = NOW()
WHERE @current_year_id IS NOT NULL
  AND installments.deleted_at IS NULL
  AND students.deleted_at IS NULL
  AND students.status IN ('active', 'reserved');
