<?php
declare(strict_types=1);

$basePath = dirname(__DIR__);
$paymentCreate = (string) file_get_contents($basePath . '/modules/payments/create.php');
$studentSearch = (string) file_get_contents($basePath . '/modules/payments/ajax_search_students.php');
$installmentSearch = (string) file_get_contents($basePath . '/modules/payments/ajax_get_student_installments.php');
$paymentFunctions = (string) file_get_contents($basePath . '/includes/functions/payments_functions.php');
$paymentStore = (string) file_get_contents($basePath . '/modules/payments/store.php');

foreach ([
    'id="paymentPreviousStudentCheck"',
    'طالب سنوات سابقة',
    'studentYearScope',
    'resetStudentSelection()',
    'studentSearch.focus()',
    'year_scope=${encodeURIComponent(studentYearScope)}',
] as $feature) {
    if (!str_contains($paymentCreate, $feature)) {
        throw new RuntimeException('واجهة تسديد القسط لا تدعم اختيار طالب سنة سابقة: ' . $feature);
    }
}

foreach ([$studentSearch, $installmentSearch] as $endpoint) {
    if (!str_contains($endpoint, "'previous'")
        || !str_contains($endpoint, "'current'")
        || !str_contains($endpoint, "'future'")
        || !str_contains($endpoint, 'year_scope')) {
        throw new RuntimeException('خدمة البحث لا تستقبل نطاقات السنوات الحالية والسابقة والقادمة.');
    }
}

foreach ([
    'function payment_academic_year_for_scope',
    "\$comparison = \$yearScope === 'future' ? '>' : '<'",
    "\$direction = \$yearScope === 'future' ? 'ASC' : 'DESC'",
    'LIMIT 1',
    'function get_student_open_installments',
    "installments.academic_year_id = ?",
] as $feature) {
    if (!str_contains($paymentFunctions, $feature)) {
        throw new RuntimeException('فلترة الأقساط السابقة غير مكتملة: ' . $feature);
    }
}
if (str_contains($studentSearch, 'installment_year.start_date < ?')
    || str_contains($paymentFunctions, 'installment_year.start_date < ?')) {
    throw new RuntimeException('اختيار السنة السابقة ما زال يجلب كل السنوات الأقدم بدلاً من سنة واحدة.');
}

foreach ([
    'name="academic_year_scope"',
    'id="paymentAcademicYearScope"',
    'السنة الدراسية السابقة فقط',
    'id="paymentFutureStudentCheck"',
    'طالب سنة قادمة',
    'السنة الدراسية القادمة فقط',
    'openAcademicYearIds',
] as $feature) {
    if (!str_contains($paymentCreate, $feature)) {
        throw new RuntimeException('واجهة الدفع لا تثبت نطاق السنة المختارة: ' . $feature);
    }
}
if (!str_contains($paymentStore, "['current', 'previous', 'future']")
    || !str_contains($paymentStore, "'future' => 'لا توجد سنة دراسية قادمة متاحة للتسديد.'")) {
    throw new RuntimeException('حفظ المدفوعة لا يقبل أقساط السنة الدراسية القادمة.');
}

fwrite(STDOUT, "PASS: previous and future-year students can be selected from the installment payment popup.\n");
