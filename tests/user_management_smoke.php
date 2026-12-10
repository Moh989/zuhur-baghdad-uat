<?php
declare(strict_types=1);

$basePath = dirname(__DIR__);
$usersPage = (string) file_get_contents($basePath . '/modules/system/users.php');
$auth = (string) file_get_contents($basePath . '/core/auth.php');

foreach ([
    'require_system_administrator()',
    "if (\$action === 'delete_user')",
    "in_array(\$action, ['update_user', 'update_user_role'], true)",
    'data-open-modal="editUserModal',
    'class="modal user-edit-modal"',
    'name="password"',
    'name="assigned_school_ids[]"',
    'cashbox_user_balance',
    'users_management_active_administrators',
    'لا يمكنك حذف الحساب الذي تعمل منه حالياً',
    'هذا حساب نظام محمي ولا يمكن حذفه',
    "SET username = ?, email = NULL, status = 'inactive', deleted_at = NOW()",
    "'soft_delete' => true",
] as $needle) {
    if (!str_contains($usersPage, $needle)) {
        throw new RuntimeException('إدارة المستخدمين تفتقد الحماية أو الواجهة: ' . $needle);
    }
}

if (preg_match('/DELETE\\s+FROM\\s+users\\b/i', $usersPage)) {
    throw new RuntimeException('حذف المستخدم يجب أن يبقى حذفاً منطقياً ولا يستخدم DELETE.');
}

foreach ([
    "SELECT status, deleted_at",
    "status'] !== 'active'",
    'تم إنهاء الجلسة لأن الحساب متوقف أو محذوف',
] as $needle) {
    if (!str_contains($auth, $needle)) {
        throw new RuntimeException('إبطال جلسة المستخدم المحذوف أو المتوقف غير مكتمل: ' . $needle);
    }
}

fwrite(STDOUT, "PASS: administrators can edit users in a modal and soft-delete them with financial safeguards.\n");
