-- إصلاح المدفوعات القديمة التي لا تملك حركات مقابلة في financial_movements.
-- آمن ضد التكرار لأنه يفحص reference_type/reference_id/account_id قبل الإدخال.

SET NAMES utf8mb4 COLLATE utf8mb4_unicode_ci;

INSERT INTO financial_movements
(movement_date, type, reference_type, reference_id, student_id, account_id, debit, credit, description, created_by, created_at)
SELECT payments.payment_date,
       'student_payment',
       'payments',
       payments.id,
       payments.student_id,
       debit_account.id,
       payments.total_amount,
       0,
       'تحصيل مدفوعة طالب',
       payments.received_by_user_id,
       COALESCE(payments.created_at, NOW())
FROM payments
INNER JOIN accounts debit_account ON debit_account.code = CASE WHEN payments.payment_method = 'bank_transfer' THEN '1010' ELSE '1000' END
WHERE payments.deleted_at IS NULL
  AND payments.payment_status = 'completed'
  AND NOT EXISTS (
    SELECT 1
    FROM financial_movements existing
    WHERE existing.deleted_at IS NULL
      AND existing.reference_type = 'payments'
      AND existing.reference_id = payments.id
      AND existing.account_id = debit_account.id
      AND existing.debit > 0
  );

INSERT INTO financial_movements
(movement_date, type, reference_type, reference_id, student_id, account_id, debit, credit, description, created_by, created_at)
SELECT payments.payment_date,
       'student_payment',
       'payments',
       payments.id,
       payments.student_id,
       receivable_account.id,
       0,
       payments.total_amount,
       'تخفيض ذمم الطلاب',
       payments.received_by_user_id,
       COALESCE(payments.created_at, NOW())
FROM payments
INNER JOIN accounts receivable_account ON receivable_account.code = '1200'
WHERE payments.deleted_at IS NULL
  AND payments.payment_status = 'completed'
  AND NOT EXISTS (
    SELECT 1
    FROM financial_movements existing
    WHERE existing.deleted_at IS NULL
      AND existing.reference_type = 'payments'
      AND existing.reference_id = payments.id
      AND existing.account_id = receivable_account.id
      AND existing.credit > 0
  );
