-- إصلاح السندات اليدوية القديمة التي لها قيود في voucher_entries
-- لكنها لا تملك حركات مقابلة في financial_movements.
-- لا يكرر مدفوعات الطلاب المرتبطة بجدول payments حتى لا يتضاعف رصيد الصندوق.

SET NAMES utf8mb4 COLLATE utf8mb4_unicode_ci;

INSERT INTO financial_movements
(movement_date, type, reference_type, reference_id, student_id, account_id, debit, credit, description, created_by, created_at)
SELECT vouchers.voucher_date,
       vouchers.type,
       'vouchers',
       vouchers.id,
       vouchers.student_id,
       voucher_entries.account_id,
       voucher_entries.debit,
       voucher_entries.credit,
       COALESCE(voucher_entries.statement, voucher_entries.description, vouchers.statement, vouchers.description),
       vouchers.organized_by,
       COALESCE(voucher_entries.created_at, vouchers.created_at, NOW())
FROM vouchers
INNER JOIN voucher_entries ON voucher_entries.voucher_id = vouchers.id
WHERE vouchers.deleted_at IS NULL
  AND voucher_entries.deleted_at IS NULL
  AND vouchers.payment_id IS NULL
  AND COALESCE(vouchers.related_module, '') <> 'payments'
  AND NOT EXISTS (
    SELECT 1
    FROM financial_movements existing
    WHERE existing.deleted_at IS NULL
      AND existing.reference_type = 'vouchers'
      AND existing.reference_id = vouchers.id
      AND existing.account_id <=> voucher_entries.account_id
      AND ABS(existing.debit - voucher_entries.debit) < 0.001
      AND ABS(existing.credit - voucher_entries.credit) < 0.001
  );
