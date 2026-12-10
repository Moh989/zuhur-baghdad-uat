-- ربط الأرصدة القديمة للمدفوعات بمدارسها وتوحيد اسم حساب مصروف التخفيض.
-- هذا التحديث لا يحذف أي بيانات مالية.

SET NAMES utf8mb4 COLLATE utf8mb4_unicode_ci;

UPDATE accounts
SET name = 'مصروف تخفيض الأقساط', updated_at = NOW()
WHERE code = '5100'
  AND deleted_at IS NULL;

UPDATE vouchers
INNER JOIN students ON students.id = vouchers.student_id
SET vouchers.school_id = students.school_id,
    vouchers.updated_at = NOW()
WHERE vouchers.school_id IS NULL
  AND vouchers.deleted_at IS NULL
  AND students.deleted_at IS NULL;
