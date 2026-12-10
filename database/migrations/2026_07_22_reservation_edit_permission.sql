START TRANSACTION;

INSERT INTO permissions (slug, name, module, description, created_at)
VALUES (
    'students.reservations.edit',
    'تعديل حجز مقعد',
    'students',
    'تصحيح بيانات حجز المقعد وتغيير تخصيصه قبل تسجيل حركة مالية.',
    NOW()
)
ON DUPLICATE KEY UPDATE
    name = VALUES(name),
    module = VALUES(module),
    description = VALUES(description),
    deleted_at = NULL,
    updated_at = NOW();

INSERT IGNORE INTO role_permissions (role_id, permission_id, created_at)
SELECT roles.id, permissions.id, NOW()
FROM roles
INNER JOIN permissions ON permissions.slug = 'students.reservations.edit'
WHERE roles.slug IN ('super_admin', 'management', 'accountant', 'registrar')
  AND roles.deleted_at IS NULL
  AND permissions.deleted_at IS NULL;

COMMIT;
