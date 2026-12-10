-- Creates a real cash and POS ledger account for every active application user.
-- Existing entries posted to the shared parent accounts are reclassified by
-- their owning/organizing user without changing either side of the journal.

SET @db_name := DATABASE();

SET @sql := IF(
    (
        SELECT COUNT(*)
        FROM information_schema.columns
        WHERE table_schema = @db_name
          AND table_name = 'user_cashboxes'
          AND column_name = 'account_id'
    ) = 0,
    'ALTER TABLE user_cashboxes ADD COLUMN account_id BIGINT UNSIGNED NULL AFTER name',
    'SELECT 1'
);
PREPARE statement FROM @sql;
EXECUTE statement;
DEALLOCATE PREPARE statement;

SET @sql := IF(
    (
        SELECT COUNT(*)
        FROM information_schema.statistics
        WHERE table_schema = @db_name
          AND table_name = 'user_cashboxes'
          AND index_name = 'idx_user_cashboxes_account'
    ) = 0,
    'ALTER TABLE user_cashboxes ADD INDEX idx_user_cashboxes_account (account_id)',
    'SELECT 1'
);
PREPARE statement FROM @sql;
EXECUTE statement;
DEALLOCATE PREPARE statement;

START TRANSACTION;

INSERT INTO user_cashboxes (user_id, cashbox_type, name, status, created_by, created_at)
SELECT users.id, 'cash', CONCAT('صندوق النقد - ', users.name), 'active', users.id, NOW()
FROM users
WHERE users.status = 'active'
  AND users.deleted_at IS NULL
  AND COALESCE(users.is_hidden, 0) = 0
ON DUPLICATE KEY UPDATE
    name = VALUES(name),
    status = 'active',
    deleted_at = NULL,
    updated_at = NOW();

INSERT INTO user_cashboxes (user_id, cashbox_type, name, status, created_by, created_at)
SELECT users.id, 'pos', CONCAT('صندوق POS - ', users.name), 'active', users.id, NOW()
FROM users
WHERE users.status = 'active'
  AND users.deleted_at IS NULL
  AND COALESCE(users.is_hidden, 0) = 0
ON DUPLICATE KEY UPDATE
    name = VALUES(name),
    status = 'active',
    deleted_at = NULL,
    updated_at = NOW();

INSERT INTO accounts (account_type_id, parent_id, code, name, status, created_at)
SELECT parent_accounts.account_type_id,
       parent_accounts.id,
       CONCAT('1000-U', users.id),
       CONCAT('صندوق النقد - ', users.name),
       'active',
       NOW()
FROM users
INNER JOIN accounts AS parent_accounts
        ON parent_accounts.code = '1000'
       AND parent_accounts.deleted_at IS NULL
WHERE users.status = 'active'
  AND users.deleted_at IS NULL
  AND COALESCE(users.is_hidden, 0) = 0
ON DUPLICATE KEY UPDATE
    account_type_id = VALUES(account_type_id),
    parent_id = VALUES(parent_id),
    name = VALUES(name),
    status = 'active',
    deleted_at = NULL,
    updated_at = NOW();

INSERT INTO accounts (account_type_id, parent_id, code, name, status, created_at)
SELECT parent_accounts.account_type_id,
       parent_accounts.id,
       CONCAT('1020-U', users.id),
       CONCAT('صندوق POS - ', users.name),
       'active',
       NOW()
FROM users
INNER JOIN accounts AS parent_accounts
        ON parent_accounts.code = '1020'
       AND parent_accounts.deleted_at IS NULL
WHERE users.status = 'active'
  AND users.deleted_at IS NULL
  AND COALESCE(users.is_hidden, 0) = 0
ON DUPLICATE KEY UPDATE
    account_type_id = VALUES(account_type_id),
    parent_id = VALUES(parent_id),
    name = VALUES(name),
    status = 'active',
    deleted_at = NULL,
    updated_at = NOW();

UPDATE user_cashboxes
INNER JOIN accounts
        ON accounts.code = CONCAT(
            CASE WHEN user_cashboxes.cashbox_type = 'pos' THEN '1020-U' ELSE '1000-U' END,
            user_cashboxes.user_id
        )
       AND accounts.deleted_at IS NULL
SET user_cashboxes.account_id = accounts.id,
    user_cashboxes.updated_at = NOW()
WHERE user_cashboxes.deleted_at IS NULL;

UPDATE financial_movements
INNER JOIN accounts AS parent_account
        ON parent_account.id = financial_movements.account_id
       AND parent_account.code IN ('1000', '1020')
INNER JOIN accounts AS user_account
        ON user_account.code = CONCAT(
            CASE WHEN parent_account.code = '1020' THEN '1020-U' ELSE '1000-U' END,
            financial_movements.created_by
        )
       AND user_account.deleted_at IS NULL
SET financial_movements.account_id = user_account.id,
    financial_movements.updated_at = NOW()
WHERE financial_movements.deleted_at IS NULL
  AND financial_movements.created_by IS NOT NULL;

-- Older electronic student payments could have been posted to the bank parent.
UPDATE financial_movements
INNER JOIN payments
        ON financial_movements.reference_type = 'payments'
       AND financial_movements.reference_id = payments.id
       AND payments.payment_method IN ('bank_transfer', 'card')
       AND payments.deleted_at IS NULL
INNER JOIN accounts AS parent_account
        ON parent_account.id = financial_movements.account_id
       AND parent_account.code = '1010'
INNER JOIN accounts AS user_account
        ON user_account.code = CONCAT('1020-U', financial_movements.created_by)
       AND user_account.deleted_at IS NULL
SET financial_movements.account_id = user_account.id,
    financial_movements.updated_at = NOW()
WHERE financial_movements.deleted_at IS NULL
  AND financial_movements.created_by IS NOT NULL;

UPDATE voucher_entries
INNER JOIN vouchers
        ON vouchers.id = voucher_entries.voucher_id
       AND vouchers.deleted_at IS NULL
INNER JOIN accounts AS parent_account
        ON parent_account.id = voucher_entries.account_id
       AND parent_account.code IN ('1000', '1020')
INNER JOIN accounts AS user_account
        ON user_account.code = CONCAT(
            CASE WHEN parent_account.code = '1020' THEN '1020-U' ELSE '1000-U' END,
            COALESCE(vouchers.created_by, vouchers.organized_by)
        )
       AND user_account.deleted_at IS NULL
SET voucher_entries.account_id = user_account.id,
    voucher_entries.updated_at = NOW()
WHERE voucher_entries.deleted_at IS NULL;

UPDATE voucher_entries
INNER JOIN vouchers
        ON vouchers.id = voucher_entries.voucher_id
       AND vouchers.method IN ('bank_transfer', 'card')
       AND vouchers.deleted_at IS NULL
INNER JOIN accounts AS parent_account
        ON parent_account.id = voucher_entries.account_id
       AND parent_account.code = '1010'
INNER JOIN accounts AS user_account
        ON user_account.code = CONCAT('1020-U', COALESCE(vouchers.created_by, vouchers.organized_by))
       AND user_account.deleted_at IS NULL
SET voucher_entries.account_id = user_account.id,
    voucher_entries.updated_at = NOW()
WHERE voucher_entries.deleted_at IS NULL;

COMMIT;
