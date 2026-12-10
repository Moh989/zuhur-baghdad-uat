ALTER TABLE users
  ADD COLUMN IF NOT EXISTS assigned_school_id BIGINT UNSIGNED NULL AFTER role_id,
  ADD INDEX IF NOT EXISTS idx_users_assigned_school (assigned_school_id);

ALTER TABLE school_cashbox_movements
  ADD COLUMN IF NOT EXISTS cashbox_type ENUM('cash','pos') NOT NULL DEFAULT 'cash' AFTER direction,
  ADD INDEX IF NOT EXISTS idx_school_cashbox_type_date (school_id, cashbox_type, movement_date);

UPDATE school_cashbox_movements
LEFT JOIN payments ON payments.id = school_cashbox_movements.payment_id
SET school_cashbox_movements.cashbox_type = CASE
  WHEN payments.payment_method IN ('bank_transfer', 'card') THEN 'pos'
  ELSE 'cash'
END
WHERE school_cashbox_movements.deleted_at IS NULL;

INSERT INTO school_cashbox_movements
  (school_id, movement_date, direction, cashbox_type, amount, source_type, source_id, payment_id, voucher_id,
   student_id, description, created_by, created_at)
SELECT students.school_id,
       payments.payment_date,
       'in',
       'pos',
       payments.total_amount,
       'payment',
       payments.id,
       payments.id,
       payments.voucher_id,
       payments.student_id,
       CONCAT('قبض مدفوعة طالب ', payments.payment_code, ' - POS / دفع إلكتروني'),
       payments.received_by_user_id,
       COALESCE(payments.created_at, NOW())
FROM payments
INNER JOIN students ON students.id = payments.student_id
WHERE payments.deleted_at IS NULL
  AND students.deleted_at IS NULL
  AND payments.payment_status = 'completed'
  AND payments.payment_method IN ('bank_transfer', 'card')
  AND NOT EXISTS (
    SELECT 1
    FROM school_cashbox_movements existing
    WHERE existing.deleted_at IS NULL
      AND existing.source_type = 'payment'
      AND existing.source_id = payments.id
  );
