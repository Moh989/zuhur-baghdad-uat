START TRANSACTION;

UPDATE accounts
SET name = 'إيرادات عرضية', deleted_at = NULL, status = 'active', updated_at = NOW()
WHERE code = '4100';

INSERT INTO accounts (account_type_id, parent_id, code, name, status, created_at)
SELECT account_types.id, NULL, '4100', 'إيرادات عرضية', 'active', NOW()
FROM account_types
WHERE account_types.slug = 'revenue' AND account_types.deleted_at IS NULL
  AND NOT EXISTS (SELECT 1 FROM accounts WHERE accounts.code = '4100')
LIMIT 1;

COMMIT;
