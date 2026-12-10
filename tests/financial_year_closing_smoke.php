<?php
declare(strict_types=1);

function ensure_balanced_entries(array $entries): void
{
    $debit = array_sum(array_map(static fn(array $entry): float => (float) ($entry['debit'] ?? 0), $entries));
    $credit = array_sum(array_map(static fn(array $entry): float => (float) ($entry['credit'] ?? 0), $entries));
    if (abs($debit - $credit) > 0.001) {
        throw new RuntimeException('Unbalanced test entry.');
    }
}

require_once dirname(__DIR__) . '/includes/functions/financial_year_closing_functions.php';
require_once dirname(__DIR__) . '/includes/functions/installments_report_export_functions.php';

$academicYearFunctions = file_get_contents(
    dirname(__DIR__) . '/includes/functions/academic_year_functions.php'
);
if (!str_contains($academicYearFunctions, 'function academic_year_create_or_restore')
    || !str_contains($academicYearFunctions, 'deleted_at = NULL')) {
    throw new RuntimeException('Academic-year soft-delete restoration is missing.');
}

$requiredClosingColumns = financial_year_closing_column_definitions();
foreach ([
    'academic_year_id',
    'next_academic_year_id',
    'closing_voucher_id',
    'result_account_id',
    'opened_students_count',
    'outstanding_amount',
    'closed_at',
    'deleted_at',
] as $requiredColumn) {
    if (!array_key_exists($requiredColumn, $requiredClosingColumns)) {
        throw new RuntimeException('Missing compatibility definition for closing column: ' . $requiredColumn);
    }
}

$defaults = financial_year_next_defaults([
    'start_date' => '2025-09-01',
    'end_date' => '2026-05-31',
]);
if ($defaults !== [
    'name' => '2026-2027',
    'start_date' => '2026-09-01',
    'end_date' => '2027-05-31',
    'period_end' => '2026-08-31',
]) {
    throw new RuntimeException('Next academic/financial year dates are incorrect.');
}

$reportingPeriod = financial_year_reporting_period([
    'start_date' => '2026-09-01',
]);
if ($reportingPeriod !== [
    'start_date' => '2026-09-01',
    'end_date' => '2027-08-31',
]) {
    throw new RuntimeException('New financial reporting period is not aligned with the opened academic year.');
}

if (!financial_period_is_opened_successor([
    'next_academic_year_id' => 2,
    'closed_at' => '2026-07-26 22:15:00',
], 2, '2026-07-28')) {
    throw new RuntimeException('Movements after an early closing are not accepted in the newly opened year.');
}
if (financial_period_is_opened_successor([
    'next_academic_year_id' => 2,
    'closed_at' => '2026-07-26 22:15:00',
], 1, '2026-07-28') || financial_period_is_opened_successor([
    'next_academic_year_id' => 2,
    'closed_at' => '2026-07-26 22:15:00',
], 2, '2026-07-25')) {
    throw new RuntimeException('Closed-period backdating guard is no longer strict.');
}

foreach ([[1_000_000, 300_000], [200_000, 900_000]] as [$revenue, $expenses]) {
    $entries = financial_year_closing_entries([
        ['id' => 40, 'name' => 'Revenue', 'slug' => 'revenue', 'natural_balance' => $revenue],
        ['id' => 50, 'name' => 'Expense', 'slug' => 'expenses', 'natural_balance' => $expenses],
    ], 31, '2025-2026');
    ensure_balanced_entries($entries);
    if (count($entries) !== 3) {
        throw new RuntimeException('Closing entry must include revenue, expense and annual result.');
    }
}

$partitions = installments_export_partition_rows([
    ['academic_year_id' => 1, 'academic_year_start' => '2025-09-01', 'student_current_year_id' => 1, 'is_complete' => false],
    ['academic_year_id' => 2, 'academic_year_start' => '2026-09-01', 'student_current_year_id' => 1, 'is_complete' => false],
    ['academic_year_id' => 3, 'academic_year_start' => '2027-09-01', 'student_current_year_id' => 3, 'is_complete' => false],
    ['academic_year_id' => 2, 'academic_year_start' => '2026-09-01', 'student_current_year_id' => 2, 'is_complete' => true],
], 2, '2026-09-01');
if (count($partitions['previous']) !== 1
    || count($partitions['current']) !== 1
    || count($partitions['future']) !== 1
    || count($partitions['completed']) !== 1) {
    throw new RuntimeException('Closed-year report partitioning is incorrect.');
}

$page = file_get_contents(dirname(__DIR__) . '/modules/system/financial_year_closing.php');
if (!str_contains($page, 'require_system_administrator()')
    || !str_contains($page, 'require_csrf()')
    || !str_contains($page, 'app_error_reference()')
    || !str_contains($page, 'reconcile_opening_reservations')
    || !str_contains($page, 'إقفال السنة')) {
    throw new RuntimeException('Year-closing page is missing an administrator or CSRF guard.');
}

$closingFunctions = file_get_contents(dirname(__DIR__) . '/includes/functions/financial_year_closing_functions.php');
if (!str_contains($closingFunctions, 'ensure_financial_year_closing_schema($pdo, true)')
    || !str_contains($closingFunctions, 'academic_year_create_or_restore(')
    || !str_contains($closingFunctions, "'استكمال قيود السنة المنتهية وتصفير المقبوضات المقدمة'")
    || !str_contains($closingFunctions, '$closingYearRecognition')
    || !str_contains($closingFunctions, 'recognize_started_academic_year_deferred_revenue(')
    || !str_contains($closingFunctions, 'assert_academic_year_opening_recognition_complete(')
    || !str_contains($closingFunctions, '            false')
    || !str_contains($closingFunctions, 'sync_financial_year_reporting_settings(')
    || !str_contains($closingFunctions, 'academic_year_set_current($pdo, $nextYearId, false)')
    || !str_contains($closingFunctions, "'next_academic_year_operational' => true")
    || !str_contains($closingFunctions, "تعذر اعتماد السنة الدراسية الجديدة كسنة تشغيلية")
    || !str_contains($closingFunctions, "'التحقق من توزيع حجوزات السنة الجديدة'")
    || !str_contains($closingFunctions, 'new_year_deferred_amount_recognized')
    || !str_contains($closingFunctions, 'لم يُحفظ أي جزء من الإقفال')
    || !str_contains($closingFunctions, "status NOT IN ('void', 'full_exempt')")) {
    throw new RuntimeException('Year-closing compatibility, rollback diagnostics or open-balance query is missing.');
}

echo "PASS: financial year closing is balanced, guarded and reports prior-year students correctly.\n";
