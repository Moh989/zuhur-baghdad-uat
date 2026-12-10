<?php
declare(strict_types=1);

$basePath = dirname(__DIR__);
$bootstrap = (string) file_get_contents($basePath . '/core/bootstrap.php');
$paymentFunctions = (string) file_get_contents($basePath . '/includes/functions/payments_functions.php');
$paymentCreate = (string) file_get_contents($basePath . '/modules/payments/create.php');
$paymentsIndex = (string) file_get_contents($basePath . '/modules/payments/index.php');
$studentsIndex = (string) file_get_contents($basePath . '/modules/students/index.php');
$installmentsIndex = (string) file_get_contents($basePath . '/modules/installments/index.php');
$reservationsIndex = (string) file_get_contents($basePath . '/modules/students/reservations.php');
$reservationStudentSearch = (string) file_get_contents($basePath . '/modules/students/ajax_search_reservation_students.php');
$journalIndex = (string) file_get_contents($basePath . '/modules/vouchers/journal.php');
$vouchersIndex = (string) file_get_contents($basePath . '/modules/vouchers/index.php');
$schema = (string) file_get_contents($basePath . '/database/schema.sql');

foreach ([
    'ensure_application_schema($pdo)',
    'ensure_financial_year_closing_schema($pdo)',
    'ensure_developer_account($pdo)',
    'repair_future_reservation_accounting($pdo)',
    'recognize_started_academic_year_deferred_revenue(',
    'reconcile_prior_academic_year_deferred_accounts(',
] as $heavyBootstrapCall) {
    if (str_contains($bootstrap, $heavyBootstrapCall)) {
        throw new RuntimeException('معالجة محاسبية ثقيلة موجودة في مسار فتح الصفحات: ' . $heavyBootstrapCall);
    }
}
if (str_contains($bootstrap, "require_once BASE_PATH . '/includes/functions/dashboard_functions.php'")) {
    throw new RuntimeException('ملف الإقلاع لا يجب أن يعتمد على مساعد الداشبورد.');
}

$dashboard = (string) file_get_contents($basePath . '/dashboard.php');
foreach ([
    "is_file(\$dashboardFunctionsPath)",
    "function_exists('dashboard_late_students_statistics')",
] as $dashboardFallback) {
    if (!str_contains($dashboard, $dashboardFallback)) {
        throw new RuntimeException('الداشبورد لا يملك حماية من ملف مساعد ناقص: ' . $dashboardFallback);
    }
}

foreach ([
    'id="paymentStudentSearch"',
    'ajax_search_students.php',
] as $feature) {
    if (!str_contains($paymentCreate, $feature)) {
        throw new RuntimeException('بحث الدفع لا يعمل بالتحميل التدريجي: ' . $feature);
    }
}
if (str_contains($paymentCreate, '$paymentStudentOptions = fetch_all')) {
    throw new RuntimeException('نموذج الدفع ما زال يحمّل قائمة الطلاب كاملة.');
}

foreach ([
    '$paymentsPerPage = 50',
    'count_payments($pdo, $_GET)',
] as $feature) {
    if (!str_contains($paymentsIndex, $feature)) {
        throw new RuntimeException('قائمة المدفوعات لا تستخدم Pagination من قاعدة البيانات: ' . $feature);
    }
}
foreach ([
    '$studentsPerPage = 50',
    'LIMIT {$studentsPerPage} OFFSET {$studentsOffset}',
] as $feature) {
    if (!str_contains($studentsIndex, $feature)) {
        throw new RuntimeException('قائمة الطلاب لا تستخدم Pagination من قاعدة البيانات: ' . $feature);
    }
}
foreach ([
    '$installmentsPerPage = 50',
    'LIMIT {$installmentsPerPage} OFFSET {$installmentsOffset}',
] as $feature) {
    if (!str_contains($installmentsIndex, $feature)) {
        throw new RuntimeException('قائمة الأقساط لا تستخدم Pagination من قاعدة البيانات: ' . $feature);
    }
}
foreach ([
    '$reservationPerPage = 25',
    'LIMIT {$reservationPerPage} OFFSET {$reservationOffset}',
    'ajax_search_reservation_students.php',
] as $feature) {
    if (!str_contains($reservationsIndex, $feature)) {
        throw new RuntimeException('قائمة حجوزات المقاعد لا تستخدم التحميل التدريجي وتقسيم قاعدة البيانات: ' . $feature);
    }
}
if (str_contains($reservationsIndex, '$students = fetch_all(')
    || !str_contains($reservationStudentSearch, 'LIMIT 12')) {
    throw new RuntimeException('بحث طلاب حجز المقعد ما زال يحمل بيانات الطلاب كاملة.');
}

foreach ([
    [$journalIndex, '$journalPerPage = 30', 'سند القيد'],
    [$journalIndex, 'LIMIT {$journalPerPage} OFFSET {$journalOffset}', 'سند القيد'],
    [$vouchersIndex, '$voucherPerPage = 30', 'قائمة السندات'],
    [$vouchersIndex, 'LIMIT {$voucherPerPage} OFFSET {$voucherOffset}', 'قائمة السندات'],
] as [$contents, $feature, $label]) {
    if (!str_contains($contents, $feature)) {
        throw new RuntimeException($label . ' لا يستخدم Pagination من قاعدة البيانات: ' . $feature);
    }
}

if (!str_contains($paymentFunctions, "status NOT IN ('void','full_exempt')")) {
    throw new RuntimeException('تحديث حالات الأقساط غير مقيّد بالحالات القابلة للتغيير.');
}

foreach ([
    'idx_students_year_school_deleted',
    'idx_installments_student_open_due',
    'idx_installments_year_due_open',
    'idx_payments_list_date',
    'idx_payments_completed_active',
    'idx_allocations_installment_active',
    'idx_vouchers_related_status',
    'idx_vouchers_type_active_date',
    'idx_vouchers_organizer_type_active_date',
    'idx_vouchers_school_type_active_date',
    'idx_entries_account_active',
    'idx_movements_account_active_date',
    'idx_cashbox_owner_active_date',
] as $index) {
    if (!str_contains($schema, $index)) {
        throw new RuntimeException('فهرس الأداء غير موجود في schema.sql: ' . $index);
    }
}

fwrite(STDOUT, "PASS: large student, installment and payment datasets use lazy search, indexed queries and server pagination.\n");
