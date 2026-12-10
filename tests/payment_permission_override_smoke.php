<?php
declare(strict_types=1);

function is_developer_account(?array $user = null): bool
{
    return !empty($_SESSION['is_developer']);
}

require_once dirname(__DIR__) . '/core/auth.php';

$_SESSION = [
    'role_slug' => 'cashier',
    'role_id' => 4,
    'permissions' => ['payments.manage'],
    'denied_permissions' => ['payments.cancel'],
];
if (can_with_manage('payments.cancel', 'payments.manage')) {
    throw new RuntimeException('صلاحية إدارة المدفوعات تجاوزت المنع الصريح لإلغاء المدفوعة.');
}
if (!can_with_manage('payments.edit', 'payments.manage')) {
    throw new RuntimeException('الصلاحية العامة لم تعد تعمل عندما لا يوجد منع تفصيلي.');
}

$_SESSION['denied_permissions'] = [];
if (!can_with_manage('payments.cancel', 'payments.manage')) {
    throw new RuntimeException('دور التوافق القديم الذي يملك الإدارة العامة فقط لم يعد يعمل.');
}

$_SESSION = [
    'role_slug' => 'cashier',
    'role_id' => 4,
    'permissions' => ['payments.manage', 'payments.view', 'payments.create', 'payments.print'],
    'denied_permissions' => [],
];
if (can_with_manage('payments.cancel', 'payments.manage')) {
    throw new RuntimeException('غياب صلاحية الإلغاء من صلاحيات نوع الحساب لم يُحترم.');
}

$_SESSION['permissions'][] = 'payments.cancel';
if (!can_with_manage('payments.cancel', 'payments.manage')) {
    throw new RuntimeException('صلاحية الإلغاء الممنوحة صراحةً لم تعمل.');
}

$_SESSION = [
    'role_slug' => 'super_admin',
    'role_id' => 1,
    'permissions' => [],
    'denied_permissions' => ['payments.cancel'],
];
if (!can_with_manage('payments.cancel', 'payments.manage')) {
    throw new RuntimeException('تأثرت صلاحيات الأدمن المطلقة بالتعديل.');
}

$_SESSION = [
    'role_slug' => 'developer',
    'role_id' => 99,
    'is_developer' => 1,
    'permissions' => [],
    'denied_permissions' => ['payments.cancel'],
];
if (!can_with_manage('payments.cancel', 'payments.manage')) {
    throw new RuntimeException('تأثرت صلاحيات حساب المطور المطلقة بالتعديل.');
}

$basePath = dirname(__DIR__);
$sources = [
    $basePath . '/includes/functions/payments_functions.php',
    $basePath . '/modules/payments/show.php',
    $basePath . '/modules/students/payments.php',
];
foreach ($sources as $sourcePath) {
    $source = (string) file_get_contents($sourcePath);
    if (!str_contains($source, "can_with_manage('payments.cancel', 'payments.manage')")) {
        throw new RuntimeException('واجهة أو مسار مدفوعات لا يطبق المنع التفصيلي: ' . basename($sourcePath));
    }
}

$deleteSource = (string) file_get_contents($basePath . '/modules/payments/delete.php');
if (!str_contains($deleteSource, "require_payment_permission('payments.cancel')")) {
    throw new RuntimeException('ملف تنفيذ الإلغاء لا يتحقق من صلاحية إلغاء المدفوعة.');
}

fwrite(STDOUT, "PASS: explicit payment cancellation denial overrides module management for staff only.\n");
