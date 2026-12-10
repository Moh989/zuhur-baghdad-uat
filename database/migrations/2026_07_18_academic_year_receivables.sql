-- Creates one receivables child account per academic year.
-- The parent 1200 remains a grouping account and is never used for new student movements.

INSERT INTO accounts (account_type_id, parent_id, code, name, status, created_at)
SELECT parent.account_type_id,
       parent.id,
       CONCAT('1200-Y', academic_years.id),
       CONCAT('ذمم الطلاب - ', academic_years.name),
       'active',
       NOW()
FROM academic_years
INNER JOIN accounts parent ON parent.code = '1200' AND parent.deleted_at IS NULL
LEFT JOIN accounts yearly_account ON yearly_account.code = CONCAT('1200-Y', academic_years.id)
WHERE academic_years.deleted_at IS NULL
  AND yearly_account.id IS NULL;

UPDATE accounts yearly_account
INNER JOIN academic_years ON yearly_account.code = CONCAT('1200-Y', academic_years.id)
INNER JOIN accounts parent ON parent.code = '1200' AND parent.deleted_at IS NULL
SET yearly_account.account_type_id = parent.account_type_id,
    yearly_account.parent_id = parent.id,
    yearly_account.name = CONCAT('ذمم الطلاب - ', academic_years.name),
    yearly_account.status = 'active',
    yearly_account.deleted_at = NULL,
    yearly_account.updated_at = NOW()
WHERE academic_years.deleted_at IS NULL;
