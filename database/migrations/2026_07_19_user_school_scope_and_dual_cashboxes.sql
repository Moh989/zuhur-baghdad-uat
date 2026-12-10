-- تقييد جميع المستخدمين عدا مدير النظام بالمدارس المخصصة لهم.
-- إنشاء صندوق نقد وصندوق POS تلقائياً لكل حساب موجود.

SET NAMES utf8mb4 COLLATE utf8mb4_unicode_ci;

INSERT INTO user_cashboxes (user_id, cashbox_type, name, status, created_by, created_at)
SELECT users.id, 'cash', CONCAT('صندوق النقد - ', users.name), 'active', users.id, NOW()
FROM users
WHERE users.deleted_at IS NULL
ON DUPLICATE KEY UPDATE
  name = VALUES(name),
  status = 'active',
  deleted_at = NULL,
  updated_at = NOW();

INSERT INTO user_cashboxes (user_id, cashbox_type, name, status, created_by, created_at)
SELECT users.id, 'pos', CONCAT('صندوق POS - ', users.name), 'active', users.id, NOW()
FROM users
WHERE users.deleted_at IS NULL
ON DUPLICATE KEY UPDATE
  name = VALUES(name),
  status = 'active',
  deleted_at = NULL,
  updated_at = NOW();
