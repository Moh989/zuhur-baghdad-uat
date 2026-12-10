<?php
declare(strict_types=1);

$basePath = dirname(__DIR__);
$journal = (string) file_get_contents($basePath . '/modules/vouchers/journal.php');
$voucherIndex = (string) file_get_contents($basePath . '/modules/vouchers/index.php');
$voucherPrint = (string) file_get_contents($basePath . '/modules/vouchers/print.php');
$sidebar = (string) file_get_contents($basePath . '/includes/sidebar.php');
$users = (string) file_get_contents($basePath . '/modules/system/users.php');
$core = (string) file_get_contents($basePath . '/core/functions.php');

if (!str_contains($journal, "require_permission('vouchers.journal.view')")) {
    throw new RuntimeException('صفحة سندات القيد لا تستخدم صلاحية العرض المستقلة.');
}
if (!str_contains($voucherIndex, "if (\$type === 'journal')")) {
    throw new RuntimeException('مسار السندات العام لا يعزل صلاحية سند القيد.');
}
if (!str_contains($voucherPrint, "require_permission('vouchers.journal.view')")) {
    throw new RuntimeException('طباعة سند القيد لا تتحقق من صلاحية العرض المستقلة.');
}
if (!preg_match(
    "/\\['label' => 'سند قيد'.*?'permissions' => \\['vouchers\\.journal\\.view'\\]\\]/s",
    $sidebar
)) {
    throw new RuntimeException('عنصر سند القيد في القائمة الجانبية ما زال يقبل صلاحية السندات العامة.');
}
foreach (['عرض سندات القيد', 'صلاحية مستقلة عن عرض السندات العامة'] as $label) {
    if (!str_contains($core, $label)) {
        throw new RuntimeException('تعريف صلاحية سند القيد غير مكتمل: ' . $label);
    }
}
foreach (['permissionsByModule', 'permission_state', 'update_user_permissions'] as $feature) {
    if (!str_contains($users, $feature)) {
        throw new RuntimeException('واجهة تخصيص صلاحيات المستخدم غير مكتملة: ' . $feature);
    }
}

fwrite(STDOUT, "PASS: journal vouchers use an independent per-user view permission.\n");
