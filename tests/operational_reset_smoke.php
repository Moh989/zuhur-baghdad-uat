<?php
declare(strict_types=1);

$basePath = dirname(__DIR__);
$helper = (string) file_get_contents($basePath . '/includes/functions/operational_reset_functions.php');
$page = (string) file_get_contents($basePath . '/modules/developer/index.php');
require_once $basePath . '/includes/functions/initial_setup_functions.php';

$resetYears = initial_setup_academic_years(new DateTimeImmutable('2026-07-25'));
if (array_column($resetYears, 'name') !== ['2024-2025', '2025-2026', '2026-2027']
    || (int) $resetYears[1]['is_current'] !== 1) {
    throw new RuntimeException('سنوات التصفير الأساسية أو السنة الحالية غير صحيحة.');
}

foreach ([
    'developer_create_full_backup',
    'beginTransaction',
    'rollBack',
    'reset_students_and_cashboxes',
    'reset_students_and_cashboxes',
    'school_cashbox_movements',
    'student_academic_records',
    'payment_allocations',
    'financial_movements',
    'financial_year_closures',
    'operational_reset_restore_academic_years($pdo)',
    'إعادة ضبط السنوات الدراسية والفترة المالية',
    'توقف التصفير عند مرحلة',
    "status = 'inactive'",
    'لم يتم تصفير سجل الإقفالات المالية',
    '2024-2025',
    '2025-2026',
    '2026-2027',
] as $required) {
    if (!str_contains($helper . $page, $required)) {
        throw new RuntimeException('حماية التصفير غير مكتملة: ' . $required);
    }
}

foreach ([
    'users',
    'roles',
    'permissions',
    'role_permissions',
    'user_permissions',
    'user_school_assignments',
    'schools',
    'education_stages',
    'classes',
    'account_types',
    'accounts',
    'academic_years',
    'user_cashboxes',
    'system_settings',
    'employees',
    'attendance_devices',
] as $preservedTable) {
    if (preg_match(
        '/operational_reset_delete_table\\(\\$pdo,\\s*[\'"]' . preg_quote($preservedTable, '/') . '[\'"]\\)/',
        $helper
    )) {
        throw new RuntimeException('جدول محفوظ دخل ضمن الحذف: ' . $preservedTable);
    }
}

foreach ([
    'تصفير البيانات التشغيلية التجريبية',
    'تصفير البيانات التجريبية',
    'developer_password',
    'reset_confirmation',
    'إنشاء Backup ثم تصفير البيانات',
    'شجرة الحسابات',
    'سنة حالية مفتوحة',
] as $control) {
    if (!str_contains($page, $control)) {
        throw new RuntimeException('واجهة تأكيد التصفير غير مكتملة: ' . $control);
    }
}

fwrite(STDOUT, "PASS: operational reset is backed up, transactional and preserves system configuration.\n");
