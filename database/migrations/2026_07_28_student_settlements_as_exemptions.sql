-- Student settlements are exemptions, while registration discounts remain discounts.
-- The application also applies this repair idempotently for installations where
-- migrations are uploaded without being imported immediately.

START TRANSACTION;

INSERT INTO exemptions
    (student_id, installment_id, voucher_id, amount, exemption_type, reason,
     approved_by, status, created_by, created_at, updated_at)
SELECT discounts.student_id,
       discounts.installment_id,
       discounts.voucher_id,
       discounts.amount,
       'partial',
       discounts.reason,
       discounts.approved_by,
       'approved',
       discounts.created_by,
       discounts.created_at,
       NOW()
FROM discounts
INNER JOIN vouchers
   ON vouchers.id = discounts.voucher_id
  AND vouchers.related_module = 'student_settlements'
  AND vouchers.status = 'posted'
  AND vouchers.deleted_at IS NULL
WHERE discounts.status = 'approved'
  AND discounts.deleted_at IS NULL
  AND NOT EXISTS (
      SELECT 1
      FROM exemptions
      WHERE exemptions.voucher_id = discounts.voucher_id
        AND exemptions.installment_id = discounts.installment_id
        AND exemptions.amount = discounts.amount
        AND exemptions.status = 'approved'
        AND exemptions.deleted_at IS NULL
  );

UPDATE voucher_entries
INNER JOIN vouchers ON vouchers.id = voucher_entries.voucher_id
INNER JOIN accounts AS old_account ON old_account.id = voucher_entries.account_id AND old_account.code = '5100'
INNER JOIN accounts AS new_account ON new_account.code = '5200' AND new_account.deleted_at IS NULL
SET voucher_entries.account_id = new_account.id,
    voucher_entries.description = REPLACE(REPLACE(COALESCE(voucher_entries.description, ''), 'تخفيض جزئي', 'إعفاء جزئي'), 'تخفيض ذمم', 'إطفاء ذمم'),
    voucher_entries.statement = REPLACE(REPLACE(COALESCE(voucher_entries.statement, ''), 'تخفيض جزئي', 'إعفاء جزئي'), 'تخفيض ذمم', 'إطفاء ذمم'),
    voucher_entries.updated_at = NOW()
WHERE vouchers.related_module = 'student_settlements'
  AND vouchers.status = 'posted'
  AND vouchers.deleted_at IS NULL
  AND voucher_entries.debit > 0
  AND voucher_entries.deleted_at IS NULL;

UPDATE financial_movements
INNER JOIN vouchers
   ON vouchers.id = financial_movements.reference_id
  AND financial_movements.reference_type = 'vouchers'
INNER JOIN accounts AS old_account ON old_account.id = financial_movements.account_id AND old_account.code = '5100'
INNER JOIN accounts AS new_account ON new_account.code = '5200' AND new_account.deleted_at IS NULL
SET financial_movements.account_id = new_account.id,
    financial_movements.type = 'exemption',
    financial_movements.description = REPLACE(REPLACE(COALESCE(financial_movements.description, ''), 'تخفيض جزئي', 'إعفاء جزئي'), 'تخفيض ذمم', 'إطفاء ذمم'),
    financial_movements.updated_at = NOW()
WHERE vouchers.related_module = 'student_settlements'
  AND vouchers.status = 'posted'
  AND vouchers.deleted_at IS NULL
  AND financial_movements.debit > 0
  AND financial_movements.deleted_at IS NULL;

UPDATE discounts
INNER JOIN vouchers
   ON vouchers.id = discounts.voucher_id
  AND vouchers.related_module = 'student_settlements'
  AND vouchers.status = 'posted'
  AND vouchers.deleted_at IS NULL
SET discounts.deleted_at = NOW(),
    discounts.updated_at = NOW()
WHERE discounts.status = 'approved'
  AND discounts.deleted_at IS NULL;

COMMIT;
