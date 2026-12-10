<?php
declare(strict_types=1);

define('BASE_PATH', dirname(__DIR__));
require_once BASE_PATH . '/includes/functions/dashboard_functions.php';

$statistics = dashboard_late_students_statistics([
    ['student_id' => 1, 'due_month' => '2026-09', 'due_amount' => 300000, 'paid_amount' => 0, 'remaining_amount' => 300000],
    ['student_id' => 1, 'due_month' => '2026-10', 'due_amount' => 300000, 'paid_amount' => 0, 'remaining_amount' => 300000],
    ['student_id' => 2, 'due_month' => '2026-09', 'due_amount' => 300000, 'paid_amount' => 100000, 'remaining_amount' => 200000],
    ['student_id' => 3, 'due_month' => '2026-09', 'due_amount' => 300000, 'paid_amount' => 200000, 'remaining_amount' => 100000],
]);

if ($statistics['students_total'] !== 3) {
    throw new RuntimeException('الداشبورد كرر الطالب الذي لديه أكثر من شهر متأخر.');
}
if ($statistics['status_values'] !== [1, 1, 1]) {
    throw new RuntimeException('تصنيف المتأخرين حسب نسبة السداد غير صحيح.');
}
if (($statistics['month_values']['2026-09'] ?? 0) !== 3 || ($statistics['month_values']['2026-10'] ?? 0) !== 1) {
    throw new RuntimeException('تجميع الطلاب المتأخرين حسب شهر الاستحقاق غير صحيح.');
}

$source = (string) file_get_contents(BASE_PATH . '/dashboard.php');
foreach ([
    'GREATEST(COALESCE(installments.paid_amount, 0), 0)',
    'GREATEST(COALESCE(installments.remaining_amount, 0), 0)',
    'COALESCE(year_placement.school_id, students.school_id)',
    'dashboard_late_students_statistics',
] as $fragment) {
    if (!str_contains($source, $fragment)) {
        throw new RuntimeException('الداشبورد لا يستخدم مصدر المتأخرات الحقيقي: ' . $fragment);
    }
}
if (str_contains($source, 'FROM payment_allocations')) {
    throw new RuntimeException('الداشبورد ما زال يعيد تجميع كل المدفوعات عند كل فتح.');
}

fwrite(STDOUT, "dashboard late students smoke: ok\n");
