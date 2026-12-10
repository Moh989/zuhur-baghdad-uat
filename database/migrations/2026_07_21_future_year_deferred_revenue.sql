-- فصل المقبوضات الخاصة بالسنوات الدراسية القادمة عن إيرادات السنة الحالية.
-- الحسابات الفرعية السنوية (2200-Y{id}) ينشئها التطبيق تلقائياً عند إنشاء السنة.

SET NAMES utf8mb4 COLLATE utf8mb4_unicode_ci;

INSERT INTO accounts (account_type_id, parent_id, code, name, status, created_at)
SELECT account_types.id, NULL, '1040', 'مقبوضات نقدية لسنوات دراسية قادمة', 'active', NOW()
FROM account_types
WHERE account_types.slug = 'assets' AND account_types.deleted_at IS NULL
  AND NOT EXISTS (SELECT 1 FROM accounts WHERE code = '1040')
LIMIT 1;

INSERT INTO accounts (account_type_id, parent_id, code, name, status, created_at)
SELECT account_types.id, NULL, '1041', 'مقبوضات إلكترونية لسنوات دراسية قادمة', 'active', NOW()
FROM account_types
WHERE account_types.slug = 'assets' AND account_types.deleted_at IS NULL
  AND NOT EXISTS (SELECT 1 FROM accounts WHERE code = '1041')
LIMIT 1;

UPDATE accounts
SET name = CASE code
        WHEN '1040' THEN 'مقبوضات نقدية لسنوات دراسية قادمة'
        WHEN '1041' THEN 'مقبوضات إلكترونية لسنوات دراسية قادمة'
    END,
    status = 'active', deleted_at = NULL, updated_at = NOW()
WHERE code IN ('1040', '1041');

UPDATE account_types
SET name = 'خصوم', normal_balance = 'credit', deleted_at = NULL, updated_at = NOW()
WHERE slug = 'liabilities';

INSERT INTO account_types (name, slug, normal_balance, created_at)
SELECT 'خصوم', 'liabilities', 'credit', NOW()
WHERE NOT EXISTS (
    SELECT 1 FROM account_types WHERE slug = 'liabilities'
);

INSERT INTO accounts (account_type_id, parent_id, code, name, status, created_at)
SELECT account_types.id, NULL, '2000', 'الحسابات الدائنة', 'active', NOW()
FROM account_types
WHERE account_types.slug = 'liabilities' AND account_types.deleted_at IS NULL
  AND NOT EXISTS (SELECT 1 FROM accounts WHERE code = '2000')
LIMIT 1;

UPDATE accounts
SET name = 'الحسابات الدائنة', status = 'active', deleted_at = NULL, updated_at = NOW()
WHERE code = '2000';

INSERT INTO accounts (account_type_id, parent_id, code, name, status, created_at)
SELECT account_types.id, parent.id, '2200', 'إيرادات مقبوضة مقدماً', 'active', NOW()
FROM account_types
INNER JOIN accounts AS parent ON parent.code = '2000'
WHERE account_types.slug = 'liabilities' AND account_types.deleted_at IS NULL
  AND NOT EXISTS (SELECT 1 FROM accounts WHERE code = '2200')
LIMIT 1;

UPDATE accounts AS deferred
INNER JOIN accounts AS parent ON parent.code = '2000'
SET deferred.parent_id = parent.id,
    deferred.name = 'إيرادات مقبوضة مقدماً',
    deferred.status = 'active',
    deferred.deleted_at = NULL,
    deferred.updated_at = NOW()
WHERE deferred.code = '2200';
