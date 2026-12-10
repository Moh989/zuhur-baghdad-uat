<?php
declare(strict_types=1);

$basePath = dirname(__DIR__);
require_once $basePath . '/includes/functions/audit_functions.php';

$sanitized = audit_sanitize_values([
    'name' => 'موظف',
    'password_hash' => 'should-not-appear',
    'nested' => ['api_token' => 'secret-token', 'amount' => 250000],
]);
if (($sanitized['password_hash'] ?? '') !== '[محجوب]'
    || ($sanitized['nested']['api_token'] ?? '') !== '[محجوب]'
    || (int) ($sanitized['nested']['amount'] ?? 0) !== 250000) {
    throw new RuntimeException('حجب القيم الحساسة في سجل العمليات غير صحيح.');
}
if (audit_module_for_table('payments') !== 'payments'
    || audit_module_for_table('seat_reservations') !== 'students') {
    throw new RuntimeException('تصنيف أقسام سجل العمليات غير صحيح.');
}

$auditPage = (string) file_get_contents($basePath . '/modules/system/audit_logs.php');
$coreFunctions = (string) file_get_contents($basePath . '/core/functions.php');
$auditFunctions = (string) file_get_contents($basePath . '/includes/functions/audit_functions.php');
$sidebar = (string) file_get_contents($basePath . '/includes/sidebar.php');
$systemIndex = (string) file_get_contents($basePath . '/modules/system/index.php');
$studentHeader = (string) file_get_contents($basePath . '/includes/student_profile_header.php');
$paymentShow = (string) file_get_contents($basePath . '/modules/payments/show.php');
$styles = (string) file_get_contents($basePath . '/assets/css/style.css');
$schema = (string) file_get_contents($basePath . '/database/schema.sql');
$migration = (string) file_get_contents($basePath . '/database/migrations/2026_07_30_audit_operations_log_indexes.sql');

foreach ([
    [$auditPage, 'require_system_administrator();'],
    [$auditPage, "name=\"user_id\""],
    [$auditPage, "name=\"date_from\""],
    [$auditPage, "name=\"date_to\""],
    [$auditPage, 'audit_pretty_values'],
    [$auditPage, 'القيم قبل العملية'],
    [$auditPage, 'القيم بعد العملية'],
    [$coreFunctions, 'INSERT INTO audit_logs (user_id, action, module, table_name'],
    [$auditFunctions, 'function audit_record_metadata('],
    [$auditFunctions, 'function audit_sanitize_values('],
    [$auditFunctions, 'function audit_datetime_label('],
    [$sidebar, "modules/system/audit_logs.php"],
    [$systemIndex, 'سجل العمليات'],
    [$studentHeader, "audit_record_metadata("],
    [$studentHeader, 'تاريخ ووقت الإضافة'],
    [$paymentShow, 'تاريخ ووقت التنفيذ'],
    [$paymentShow, 'آخر تعديل بواسطة'],
    [$styles, '.operation-meta-strip'],
    [$styles, '.audit-summary-grid'],
    [$schema, 'idx_audit_logs_user_created'],
    [$migration, 'ADD COLUMN module VARCHAR(100)'],
    [$migration, 'idx_audit_logs_module_created'],
] as [$source, $needle]) {
    if (!str_contains($source, $needle)) {
        throw new RuntimeException('سجل العمليات يفتقد المتطلب: ' . $needle);
    }
}

foreach ([
    $basePath . '/modules/payments/print_receipt.php',
    $basePath . '/modules/vouchers/print.php',
] as $printFile) {
    if (str_contains((string) file_get_contents($printFile), 'operation-meta-strip')) {
        throw new RuntimeException('بيانات منفذ العملية تسربت إلى قالب طباعة: ' . basename($printFile));
    }
}

fwrite(STDOUT, "PASS: administrator operations log and in-system record metadata are complete and print-safe.\n");
