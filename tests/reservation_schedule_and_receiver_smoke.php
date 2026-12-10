<?php
declare(strict_types=1);

$basePath = dirname(__DIR__);
require_once $basePath . '/core/finance.php';

$assertSame = static function (mixed $expected, mixed $actual, string $message): void {
    if ($expected !== $actual) {
        throw new RuntimeException($message . ' المتوقع: ' . var_export($expected, true) . '، الفعلي: ' . var_export($actual, true));
    }
};

$assertSame(4, reservation_payment_plan_count('custom', '2026-09-01', '2026-11-01'), 'الخطة اليدوية ليست أربع دفعات');
$assertSame(12, reservation_payment_plan_count('monthly', '2026-09-01', '2026-09-01'), 'الخطة الشهرية عند بداية السنة ليست 12 دفعة');
$assertSame(12, reservation_payment_plan_count('monthly', '2026-09-01', '2026-12-01'), 'تاريخ الحجز خفّض الحد الشهري عن 12 دفعة.');
$assertSame(12, reservation_payment_plan_count('monthly', '2026-09-01', '2027-05-01'), 'الحجز المتأخر خفّض الحد الشهري عن 12 دفعة.');
$assertSame(2, reservation_selected_payment_plan_count('custom', '2026-09-01', '2026-11-01', 2), 'لم يقبل الحجز عدداً يدوياً ضمن حد الأربع دفعات');
$assertSame(8, reservation_selected_payment_plan_count('monthly', '2026-09-01', '2026-12-01', 8), 'لم يقبل الحجز عدداً شهرياً ضمن الحد المتاح');
$assertSame(12, reservation_selected_payment_plan_count('monthly', '2026-09-01', '2027-05-01', 12), 'لم يقبل الحجز 12 دفعة شهرية.');
$invalidManualCountWasBlocked = false;
try {
    reservation_selected_payment_plan_count('custom', '2026-09-01', '2026-11-01', 5);
} catch (RuntimeException) {
    $invalidManualCountWasBlocked = true;
}
if (!$invalidManualCountWasBlocked) {
    throw new RuntimeException('تم قبول أكثر من أربع دفعات يدوية.');
}
$invalidMonthlyCountWasBlocked = false;
try {
    reservation_selected_payment_plan_count('monthly', '2026-09-01', '2026-11-01', 13);
} catch (RuntimeException) {
    $invalidMonthlyCountWasBlocked = true;
}
if (!$invalidMonthlyCountWasBlocked) {
    throw new RuntimeException('تم قبول أكثر من 12 دفعة شهرية.');
}
$assertSame('2026-11-20', reservation_schedule_start_date('2026-09-01', '2026-11-20'), 'جدول الاستحقاق لا يبدأ من تاريخ الحجز المتأخر');

$monthlyDueDates = array_column(installment_plan_parts('monthly', 400000, '2026-09-01', 4, '2027-05-31'), 'due_date');
$assertSame(
    ['2026-09-01', '2026-10-01', '2026-10-31', '2026-11-30'],
    $monthlyDueDates,
    'الخطة الشهرية لا تعتمد دورة ثابتة مقدارها 30 يوماً'
);
$assertSame(
    ['2026-09-01', '2026-10-31', '2026-12-30', '2027-02-28'],
    array_column(installment_plan_parts('custom', 400000, '2026-09-01', 4, '2027-05-31'), 'due_date'),
    'خطة الأربع دفعات لا تعتمد 60 يوماً بين الاستحقاقات'
);
$assertSame(
    ['2026-09-01', '2026-11-15', '2027-01-29'],
    array_column(installment_plan_parts('custom', 300000, '2026-09-01', 3, '2027-05-31'), 'due_date'),
    'خطة الثلاث دفعات لا تعتمد 75 يوماً بين الاستحقاقات'
);
$assertSame(
    ['2026-09-01', '2027-01-01'],
    array_column(installment_plan_parts('custom', 200000, '2026-09-01', 2, '2027-05-31'), 'due_date'),
    'خطة الدفعتين لا تثبت الدفعة الثانية في الأول من كانون الثاني'
);

$parts = installment_plan_parts('custom', 1000000, '2026-11-20', 4, '2027-05-31', 20);
$assertSame(4, count($parts), 'جدول الحجز اليدوي لا يحتوي على أربع دفعات');
foreach ($parts as $part) {
    if ((string) $part['due_date'] < '2026-11-20') {
        throw new RuntimeException('تم إنشاء قسط قبل تاريخ حجز الطالب.');
    }
}
if (abs(array_sum(array_column($parts, 'amount')) - 1000000) > 0.001) {
    throw new RuntimeException('مجموع الدفعات لا يساوي صافي القسط بعد الخصم.');
}
$partsAfterInitialPayment = installment_plan_parts_after_initial_payment(
    'custom',
    2000000,
    500000,
    '2026-09-01',
    4,
    '2027-05-31'
);
$remainingShares = array_column($partsAfterInitialPayment, 'amount');
$remainingShares[0] -= 500000;
if (count($remainingShares) !== 4
    || count(array_unique(array_map('intval', $remainingShares))) !== 1
    || (int) $remainingShares[0] !== 375000
    || abs(array_sum(array_column($partsAfterInitialPayment, 'amount')) - 2000000) > 0.001) {
    throw new RuntimeException('لم تُقسم الدفعات على المتبقي بعد الدفعة الأولى بالتساوي.');
}

$reservation = (string) file_get_contents($basePath . '/modules/students/reservations.php');
foreach ([
    'reservation_payment_plan_count(',
    '$acceptanceAmount = max($originalFee - $discountAmount, 0);',
    'remainingAfterFirst',
    '$reservationDate',
    'id="reservationFinancialSummary"',
    'allow_receiver_selection',
    'قيمة الدفعة الشهرية حسب الخطة',
    'return paymentPlan.value === "monthly" ? 12 : 4;',
    'function configuredClassPaymentsCount()',
    'function applyClassPaymentPlan()',
    '$classPaymentPlan = $classInstallmentsCount > 4',
] as $fragment) {
    if (!str_contains($reservation, $fragment)) {
        throw new RuntimeException('حجز المقعد يفتقد منطقاً مالياً مطلوباً: ' . $fragment);
    }
}

$paymentFunctions = (string) file_get_contents($basePath . '/includes/functions/payments_functions.php');
$accountingFunctions = (string) file_get_contents($basePath . '/includes/functions/accounting_functions.php');
$paymentCreate = (string) file_get_contents($basePath . '/modules/payments/create.php');
$paymentStore = (string) file_get_contents($basePath . '/modules/payments/store.php');
foreach ([
    'الموظف المستلم',
    'cashbox_owner_user_id',
] as $fragment) {
    if (!str_contains($paymentCreate . $paymentStore . $paymentFunctions, $fragment)) {
        throw new RuntimeException('فصل الموظف المستلم عن الصندوق غير مكتمل: ' . $fragment);
    }
}
if (!str_contains($accountingFunctions, 'function payment_cashbox_owner_user_id')
    || !str_contains($accountingFunctions, "'created_by' => payment_cashbox_owner_user_id(\$pdo, \$payment)")) {
    throw new RuntimeException('حركة الصندوق ما زالت تعتمد اسم الموظف المختار بدلاً من المستخدم المنفذ.');
}

foreach ([
    $basePath . '/modules/reports/late_students_report.php',
    $basePath . '/dashboard.php',
    $basePath . '/includes/topbar.php',
] as $file) {
    $source = (string) file_get_contents($file);
    if (!str_contains($source, 'reservation_enrollment.reservation_date')
        || !str_contains($source, "status <> 'cancelled'")) {
        throw new RuntimeException('لم يتم منع احتساب أشهر ما قبل الحجز في ' . basename($file));
    }
}

fwrite(STDOUT, "PASS: reservation schedules, discounts, receiver names, and late-date guards are consistent.\n");
