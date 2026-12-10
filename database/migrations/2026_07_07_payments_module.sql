USE zuhur_baghdad;

DELIMITER //

DROP PROCEDURE IF EXISTS add_column_if_missing//
CREATE PROCEDURE add_column_if_missing(
    IN table_name_in VARCHAR(64),
    IN column_name_in VARCHAR(64),
    IN ddl_in TEXT
)
BEGIN
    IF NOT EXISTS (
        SELECT 1
        FROM information_schema.COLUMNS
        WHERE TABLE_SCHEMA = DATABASE()
          AND TABLE_NAME = table_name_in
          AND COLUMN_NAME = column_name_in
    ) THEN
        SET @sql = CONCAT('ALTER TABLE `', table_name_in, '` ADD COLUMN ', ddl_in);
        PREPARE stmt FROM @sql;
        EXECUTE stmt;
        DEALLOCATE PREPARE stmt;
    END IF;
END//

DROP PROCEDURE IF EXISTS add_index_if_missing//
CREATE PROCEDURE add_index_if_missing(
    IN table_name_in VARCHAR(64),
    IN index_name_in VARCHAR(64),
    IN ddl_in TEXT
)
BEGIN
    IF NOT EXISTS (
        SELECT 1
        FROM information_schema.STATISTICS
        WHERE TABLE_SCHEMA = DATABASE()
          AND TABLE_NAME = table_name_in
          AND INDEX_NAME = index_name_in
    ) THEN
        SET @sql = CONCAT('ALTER TABLE `', table_name_in, '` ADD INDEX `', index_name_in, '` ', ddl_in);
        PREPARE stmt FROM @sql;
        EXECUTE stmt;
        DEALLOCATE PREPARE stmt;
    END IF;
END//

DELIMITER ;

CALL add_column_if_missing('installments', 'last_payment_date', 'last_payment_date DATE NULL AFTER due_date');

CALL add_column_if_missing('payments', 'received_by_user_id', 'received_by_user_id BIGINT UNSIGNED NULL AFTER payer_relation');
CALL add_column_if_missing('payments', 'payment_method', "payment_method ENUM('cash','bank_transfer','card','cheque','other') NOT NULL DEFAULT 'cash' AFTER received_by_user_id");
CALL add_column_if_missing('payments', 'payment_status', "payment_status ENUM('completed','pending','cancelled','reversed') NOT NULL DEFAULT 'completed' AFTER payment_method");
CALL add_column_if_missing('payments', 'total_amount', 'total_amount DECIMAL(14,2) NULL AFTER payment_status');
CALL add_column_if_missing('payments', 'reference_number', 'reference_number VARCHAR(120) NULL AFTER total_amount');
CALL add_column_if_missing('payments', 'attachment_path', 'attachment_path VARCHAR(255) NULL AFTER reference_number');
CALL add_column_if_missing('payments', 'voucher_id', 'voucher_id BIGINT UNSIGNED NULL AFTER attachment_path');
CALL add_column_if_missing('payments', 'receipt_id', 'receipt_id BIGINT UNSIGNED NULL AFTER voucher_id');
CALL add_column_if_missing('payments', 'cancelled_by', 'cancelled_by BIGINT UNSIGNED NULL AFTER receipt_id');
CALL add_column_if_missing('payments', 'cancelled_at', 'cancelled_at DATETIME NULL AFTER cancelled_by');
CALL add_column_if_missing('payments', 'cancellation_reason', 'cancellation_reason VARCHAR(255) NULL AFTER cancelled_at');

CALL add_column_if_missing('payment_allocations', 'allocated_amount', 'allocated_amount DECIMAL(14,2) NULL AFTER installment_id');

CALL add_column_if_missing('receipts', 'student_id', 'student_id BIGINT UNSIGNED NULL AFTER payment_id');
CALL add_column_if_missing('receipts', 'receipt_date', 'receipt_date DATE NULL AFTER student_id');
CALL add_column_if_missing('receipts', 'amount', 'amount DECIMAL(14,2) NULL AFTER receipt_date');
CALL add_column_if_missing('receipts', 'amount_in_words', 'amount_in_words VARCHAR(255) NULL AFTER amount');
CALL add_column_if_missing('receipts', 'printed_count', 'printed_count INT UNSIGNED NOT NULL DEFAULT 0 AFTER amount_in_words');
CALL add_column_if_missing('receipts', 'created_by', 'created_by BIGINT UNSIGNED NULL AFTER printed_count');

CALL add_column_if_missing('vouchers', 'voucher_type', "voucher_type ENUM('receipt','payment','journal','adjustment') NOT NULL DEFAULT 'receipt' AFTER voucher_number");
CALL add_column_if_missing('vouchers', 'total_debit', 'total_debit DECIMAL(14,2) NOT NULL DEFAULT 0 AFTER party_name');
CALL add_column_if_missing('vouchers', 'total_credit', 'total_credit DECIMAL(14,2) NOT NULL DEFAULT 0 AFTER total_debit');
CALL add_column_if_missing('vouchers', 'description', 'description TEXT NULL AFTER total_credit');
CALL add_column_if_missing('vouchers', 'related_module', 'related_module VARCHAR(80) NULL AFTER description');
CALL add_column_if_missing('vouchers', 'related_id', 'related_id BIGINT UNSIGNED NULL AFTER related_module');
CALL add_column_if_missing('vouchers', 'created_by', 'created_by BIGINT UNSIGNED NULL AFTER related_id');

CALL add_column_if_missing('voucher_entries', 'description', 'description VARCHAR(255) NULL AFTER credit');
CALL add_column_if_missing('audit_logs', 'module', 'module VARCHAR(100) NULL AFTER action');

UPDATE payments
SET received_by_user_id = COALESCE(received_by_user_id, received_by),
    payment_method = COALESCE(payment_method, method),
    payment_status = CASE WHEN status = 'void' THEN 'cancelled' ELSE COALESCE(payment_status, 'completed') END,
    total_amount = COALESCE(total_amount, amount)
WHERE received_by_user_id IS NULL OR total_amount IS NULL;

UPDATE payment_allocations
SET allocated_amount = COALESCE(allocated_amount, amount)
WHERE allocated_amount IS NULL;

UPDATE receipts
INNER JOIN payments ON payments.id = receipts.payment_id
SET receipts.student_id = COALESCE(receipts.student_id, payments.student_id),
    receipts.receipt_date = COALESCE(receipts.receipt_date, payments.payment_date),
    receipts.amount = COALESCE(receipts.amount, payments.amount),
    receipts.amount_in_words = COALESCE(receipts.amount_in_words, CONCAT(FORMAT(payments.amount, 0), ' د.ع فقط لا غير')),
    receipts.created_by = COALESCE(receipts.created_by, receipts.issued_by);

UPDATE vouchers
SET voucher_type = COALESCE(voucher_type, type),
    total_debit = IF(total_debit = 0, total_amount, total_debit),
    total_credit = IF(total_credit = 0, total_amount, total_credit),
    description = COALESCE(description, statement),
    related_module = COALESCE(related_module, IF(payment_id IS NULL, NULL, 'payments')),
    related_id = COALESCE(related_id, payment_id),
    created_by = COALESCE(created_by, organized_by);

UPDATE voucher_entries
SET description = COALESCE(description, statement);

UPDATE payments
LEFT JOIN receipts ON receipts.payment_id = payments.id AND receipts.deleted_at IS NULL
LEFT JOIN vouchers ON vouchers.payment_id = payments.id AND vouchers.deleted_at IS NULL
SET payments.receipt_id = COALESCE(payments.receipt_id, receipts.id),
    payments.voucher_id = COALESCE(payments.voucher_id, vouchers.id);

CALL add_index_if_missing('payments', 'idx_payments_status', '(payment_status)');
CALL add_index_if_missing('payments', 'idx_payments_receipt', '(receipt_id)');
CALL add_index_if_missing('payments', 'idx_payments_voucher', '(voucher_id)');

INSERT IGNORE INTO accounts (id, account_type_id, parent_id, code, name, status, created_at) VALUES
(12, 1, NULL, '1020', 'بطاقات التحصيل', 'active', NOW()),
(13, 1, NULL, '1030', 'صكوك برسم التحصيل', 'active', NOW());

INSERT IGNORE INTO permissions (id, name, slug, module) VALUES
(14, 'عرض المدفوعات', 'payments.view', 'payments'),
(15, 'إنشاء مدفوعة', 'payments.create', 'payments'),
(16, 'تعديل مدفوعة', 'payments.edit', 'payments'),
(17, 'إلغاء مدفوعة', 'payments.cancel', 'payments'),
(18, 'طباعة وصولات المدفوعات', 'payments.print', 'payments'),
(19, 'تصدير المدفوعات', 'payments.export', 'payments'),
(20, 'عرض جميع المدفوعات', 'payments.view_all', 'payments'),
(21, 'عرض مدفوعات المستخدم فقط', 'payments.view_own', 'payments'),
(22, 'اعتماد الدفع الزائد', 'payments.approve_overpayment', 'payments'),
(23, 'عرض تقارير المدفوعات', 'payments.view_reports', 'payments');

INSERT IGNORE INTO role_permissions (role_id, permission_id)
SELECT 1, id FROM permissions WHERE slug LIKE 'payments.%';

INSERT IGNORE INTO role_permissions (role_id, permission_id)
SELECT 2, id FROM permissions WHERE slug IN ('payments.view','payments.create','payments.edit','payments.cancel','payments.print','payments.export','payments.view_all','payments.approve_overpayment','payments.view_reports');

INSERT IGNORE INTO role_permissions (role_id, permission_id)
SELECT 3, id FROM permissions WHERE slug IN ('payments.view','payments.create','payments.edit','payments.cancel','payments.print','payments.export','payments.view_all','payments.approve_overpayment','payments.view_reports');

INSERT IGNORE INTO role_permissions (role_id, permission_id)
SELECT 4, id FROM permissions WHERE slug IN ('payments.view','payments.create','payments.print','payments.view_all');

INSERT IGNORE INTO role_permissions (role_id, permission_id)
SELECT 6, id FROM permissions WHERE slug IN ('payments.view','payments.print','payments.view_own','payments.view_reports');

INSERT IGNORE INTO users (id, role_id, name, username, email, password_hash, status, created_at) VALUES
(4, 6, 'مشاهد التقارير', 'viewer', 'viewer@zuhur-baghdad.local', '$2y$12$tq21bMTwr3CfaiZDNMRsP.hKQu/tt2CLL9m3ZqiXkCyHuTldn/B.K', 'active', NOW());

DROP PROCEDURE IF EXISTS add_column_if_missing;
DROP PROCEDURE IF EXISTS add_index_if_missing;
