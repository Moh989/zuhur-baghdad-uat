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
    'permissions' => [
        'vouchers.manage',
        'vouchers.view',
        'vouchers.print',
        'vouchers.receipt.view',
        'vouchers.receipt.create',
    ],
    'denied_permissions' => [],
];
if (!can_voucher_action('receipt', 'view') || !can_voucher_action('receipt', 'create')) {
    throw new RuntimeException('صلاحيات عرض أو إنشاء سند القبض الممنوحة لم تعمل.');
}
if (can_voucher_action('payment', 'view') || can_voucher_action('payment', 'create')) {
    throw new RuntimeException('صلاحية إدارة السندات فتحت سند الصرف لموظف القبض.');
}
if (can_with_manage('vouchers.cancel', 'vouchers.manage')) {
    throw new RuntimeException('صلاحية إدارة السندات تجاوزت غياب صلاحية إلغاء السند.');
}

$_SESSION['denied_permissions'] = ['vouchers.receipt.create'];
if (can_voucher_action('receipt', 'create')) {
    throw new RuntimeException('المنع الصريح لإنشاء سند القبض لم يُحترم.');
}

$_SESSION = [
    'role_slug' => 'legacy_voucher_manager',
    'role_id' => 8,
    'permissions' => ['vouchers.manage'],
    'denied_permissions' => [],
];
if (!can_voucher_action('payment', 'view') || !can_voucher_action('receipt', 'create')) {
    throw new RuntimeException('دور التوافق القديم الذي يملك إدارة السندات فقط لم يعد يعمل.');
}

$_SESSION = [
    'role_slug' => 'super_admin',
    'role_id' => 1,
    'permissions' => [],
    'denied_permissions' => [
        'vouchers.payment.view',
        'vouchers.receipt.create',
        'vouchers.cancel',
    ],
];
if (!can_voucher_action('payment', 'view')
    || !can_voucher_action('receipt', 'create')
    || !can_with_manage('vouchers.cancel', 'vouchers.manage')) {
    throw new RuntimeException('تأثرت صلاحيات الأدمن المطلقة بتعديل صلاحيات السندات.');
}

$_SESSION = [
    'role_slug' => 'developer',
    'role_id' => 99,
    'is_developer' => 1,
    'permissions' => [],
    'denied_permissions' => [
        'vouchers.payment.view',
        'vouchers.receipt.create',
        'vouchers.cancel',
    ],
];
if (!can_voucher_action('payment', 'view')
    || !can_voucher_action('receipt', 'create')
    || !can_with_manage('vouchers.cancel', 'vouchers.manage')) {
    throw new RuntimeException('تأثرت صلاحيات حساب المطور المطلقة بتعديل صلاحيات السندات.');
}

$basePath = dirname(__DIR__);
$voucherIndex = (string) file_get_contents($basePath . '/modules/vouchers/index.php');
$voucherPrint = (string) file_get_contents($basePath . '/modules/vouchers/print.php');
$sidebar = (string) file_get_contents($basePath . '/includes/sidebar.php');

foreach ([
    "require_voucher_action(\$lockedVoucherType, 'view')",
    "require_voucher_action(\$type, 'create')",
    "require_with_manage('vouchers.cancel', 'vouchers.manage')",
] as $guard) {
    if (!str_contains($voucherIndex, $guard)) {
        throw new RuntimeException('مسار السندات لا يطبق الحارس المطلوب: ' . $guard);
    }
}
foreach ([
    "require_voucher_action((string) \$voucher['type'], 'view')",
    "require_with_manage('vouchers.print', 'vouchers.manage')",
] as $guard) {
    if (!str_contains($voucherPrint, $guard)) {
        throw new RuntimeException('طباعة السند لا تطبق الحارس المطلوب: ' . $guard);
    }
}
foreach (["'voucher_type' => 'payment'", "'voucher_type' => 'receipt'"] as $menuGuard) {
    if (!str_contains($sidebar, $menuGuard)) {
        throw new RuntimeException('القائمة الجانبية لا تطبق صلاحية نوع السند: ' . $menuGuard);
    }
}

fwrite(STDOUT, "PASS: receipt and payment voucher permissions are independent for staff; admin and developer remain unrestricted.\n");
