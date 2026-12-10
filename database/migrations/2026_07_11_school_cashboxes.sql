-- صناديق المدارس: سجل تحليلي لكل حركة نقدية مرتبطة بمدرسة.
-- لا يضاعف القيد المحاسبي العام؛ فقط يربط أثر الصندوق بالمدرسة.

SET NAMES utf8mb4 COLLATE utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS school_cashbox_movements (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  school_id BIGINT UNSIGNED NOT NULL,
  movement_date DATE NOT NULL,
  direction ENUM('in','out') NOT NULL,
  amount DECIMAL(14,2) NOT NULL DEFAULT 0,
  source_type VARCHAR(80) NOT NULL,
  source_id BIGINT UNSIGNED NOT NULL,
  payment_id BIGINT UNSIGNED NULL,
  voucher_id BIGINT UNSIGNED NULL,
  student_id BIGINT UNSIGNED NULL,
  description VARCHAR(255) NULL,
  created_by BIGINT UNSIGNED NULL,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at TIMESTAMP NULL DEFAULT NULL ON UPDATE CURRENT_TIMESTAMP,
  deleted_at TIMESTAMP NULL DEFAULT NULL,
  CONSTRAINT fk_school_cashbox_school FOREIGN KEY (school_id) REFERENCES schools(id) ON DELETE CASCADE,
  CONSTRAINT fk_school_cashbox_payment FOREIGN KEY (payment_id) REFERENCES payments(id) ON DELETE SET NULL,
  CONSTRAINT fk_school_cashbox_voucher FOREIGN KEY (voucher_id) REFERENCES vouchers(id) ON DELETE SET NULL,
  CONSTRAINT fk_school_cashbox_student FOREIGN KEY (student_id) REFERENCES students(id) ON DELETE SET NULL,
  CONSTRAINT fk_school_cashbox_user FOREIGN KEY (created_by) REFERENCES users(id) ON DELETE SET NULL,
  INDEX idx_school_cashbox_school_date (school_id, movement_date),
  INDEX idx_school_cashbox_source (source_type, source_id),
  INDEX idx_school_cashbox_direction (direction)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT IGNORE INTO permissions (slug, name, module, description, created_at) VALUES
('cashboxes.view', 'عرض الصناديق', 'cashboxes', 'عرض صناديق المدارس وحركاتها.', NOW()),
('cashboxes.manage', 'إدارة الصناديق', 'cashboxes', 'متابعة وتصحيح حركات صناديق المدارس.', NOW());

INSERT IGNORE INTO role_permissions (role_id, permission_id)
SELECT roles.id, permissions.id
FROM roles
INNER JOIN permissions ON permissions.slug IN ('cashboxes.view', 'cashboxes.manage')
WHERE roles.slug IN ('super_admin', 'management', 'accountant');

INSERT IGNORE INTO role_permissions (role_id, permission_id)
SELECT roles.id, permissions.id
FROM roles
INNER JOIN permissions ON permissions.slug = 'cashboxes.view'
WHERE roles.slug IN ('cashier', 'report_viewer');

INSERT INTO school_cashbox_movements
(school_id, movement_date, direction, amount, source_type, source_id, payment_id, voucher_id,
 student_id, description, created_by, created_at)
SELECT students.school_id,
       payments.payment_date,
       'in',
       payments.total_amount,
       'payment',
       payments.id,
       payments.id,
       payments.voucher_id,
       payments.student_id,
       CONCAT('قبض مدفوعة طالب ', payments.payment_code),
       payments.received_by_user_id,
       COALESCE(payments.created_at, NOW())
FROM payments
INNER JOIN students ON students.id = payments.student_id
WHERE payments.deleted_at IS NULL
  AND students.deleted_at IS NULL
  AND payments.payment_status = 'completed'
  AND payments.payment_method = 'cash'
  AND NOT EXISTS (
    SELECT 1
    FROM school_cashbox_movements existing
    WHERE existing.deleted_at IS NULL
      AND existing.source_type = 'payment'
      AND existing.source_id = payments.id
  );

INSERT INTO school_cashbox_movements
(school_id, movement_date, direction, amount, source_type, source_id, payment_id, voucher_id,
 student_id, description, created_by, created_at)
SELECT COALESCE(vouchers.school_id, students.school_id),
       vouchers.voucher_date,
       CASE WHEN voucher_entries.debit > voucher_entries.credit THEN 'in' ELSE 'out' END,
       ABS(voucher_entries.debit - voucher_entries.credit),
       'voucher',
       vouchers.id,
       vouchers.payment_id,
       vouchers.id,
       vouchers.student_id,
       COALESCE(voucher_entries.statement, voucher_entries.description, vouchers.statement, vouchers.description),
       vouchers.organized_by,
       COALESCE(voucher_entries.created_at, vouchers.created_at, NOW())
FROM vouchers
INNER JOIN voucher_entries ON voucher_entries.voucher_id = vouchers.id
INNER JOIN accounts ON accounts.id = voucher_entries.account_id AND accounts.code = '1000'
LEFT JOIN students ON students.id = vouchers.student_id
WHERE vouchers.deleted_at IS NULL
  AND voucher_entries.deleted_at IS NULL
  AND COALESCE(vouchers.status, 'posted') = 'posted'
  AND ABS(voucher_entries.debit - voucher_entries.credit) > 0.001
  AND COALESCE(vouchers.school_id, students.school_id) IS NOT NULL
  AND NOT (
    vouchers.type = 'receipt'
    AND vouchers.payment_id IS NOT NULL
    AND COALESCE(vouchers.related_module, '') = 'payments'
  )
  AND NOT EXISTS (
    SELECT 1
    FROM school_cashbox_movements existing
    WHERE existing.deleted_at IS NULL
      AND existing.source_type = 'voucher'
      AND existing.source_id = vouchers.id
      AND existing.direction = CASE WHEN voucher_entries.debit > voucher_entries.credit THEN 'in' ELSE 'out' END
      AND ABS(existing.amount - ABS(voucher_entries.debit - voucher_entries.credit)) < 0.001
  );
