INSERT INTO permissions (slug, name, module, description, created_at)
VALUES (
    'vouchers.journal.view',
    'عرض سندات القيد',
    'vouchers',
    'عرض قائمة سندات القيد وتفاصيلها وطباعتها. صلاحية مستقلة عن عرض السندات العامة.',
    NOW()
)
ON DUPLICATE KEY UPDATE
    name = VALUES(name),
    module = VALUES(module),
    description = VALUES(description),
    updated_at = NOW();

INSERT IGNORE INTO role_permissions (role_id, permission_id, created_at)
SELECT roles.id, permissions.id, NOW()
FROM roles
INNER JOIN permissions ON permissions.slug = 'vouchers.journal.view'
WHERE roles.slug IN ('super_admin', 'management', 'accountant');
