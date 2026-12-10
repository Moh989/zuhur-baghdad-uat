<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/core/finance.php';

$parts = installment_plan_parts('custom', 1_200_000, '2026-09-01', 12, '2027-05-31');
if (count($parts) !== 12) {
    throw new RuntimeException('خطة الصف لا تنشئ 12 دفعة كاملة.');
}
if (abs(array_sum(array_column($parts, 'amount')) - 1_200_000) > 0.001) {
    throw new RuntimeException('مجموع الدفعات الاثنتي عشرة لا يساوي القسط السنوي.');
}
if ((int) ($parts[11]['sequence'] ?? 0) !== 12) {
    throw new RuntimeException('تسلسل الدفعات لا يصل إلى الدفعة الثانية عشرة.');
}
$monthlyParts = installment_plan_parts('monthly', 1_200_000, '2026-09-01', 12, '2027-05-31');
if (count($monthlyParts) !== 12 || (int) ($monthlyParts[11]['sequence'] ?? 0) !== 12) {
    throw new RuntimeException('خطة حجز المقعد الشهرية تعيد تقليص 12 دفعة إلى عدد أشهر السنة.');
}

$basePath = dirname(__DIR__);
$schoolsPage = (string) file_get_contents($basePath . '/modules/system/schools.php');
$studentsPage = (string) file_get_contents($basePath . '/modules/students/index.php');
$reservationsPage = (string) file_get_contents($basePath . '/modules/students/reservations.php');
$finance = (string) file_get_contents($basePath . '/core/finance.php');

foreach ([
    [$schoolsPage, 'max="12"'],
    [$schoolsPage, 'school_management_installments_count'],
    [$schoolsPage, 'school_management_assert_saved_installments_count'],
    [$schoolsPage, 'القيمة المطلوبة '],
    [$studentsPage, 'min(12,'],
    [$finance, 'min(12, $customCount)'],
    [$reservationsPage, 'reservation_payment_plan_count('],
    [$finance, "return \$plan === 'monthly' ? 12 : 4;"],
    [$reservationsPage, 'return paymentPlan.value === "monthly" ? 12 : 4;'],
    [$reservationsPage, 'id="reservationPaymentsCount"'],
    [$reservationsPage, 'function configuredClassPaymentsCount()'],
    [$reservationsPage, 'function applyClassPaymentPlan()'],
    [$reservationsPage, 'paymentPlan.value = configured > 4 ? "monthly" : "custom";'],
    [$reservationsPage, 'paymentsCount.value = String(configured);'],
    [$reservationsPage, '$classInstallmentsCount = max(1, min(12,'],
] as [$source, $needle]) {
    if (!str_contains($source, $needle)) {
        throw new RuntimeException('حد الدفعات الجديد غير مطبق: ' . $needle);
    }
}

$academicYearMigration = (string) file_get_contents(
    $basePath . '/database/migrations/2026_07_12_academic_year_september_to_may.sql'
);
$installmentLimitMigration = (string) file_get_contents(
    $basePath . '/database/migrations/2026_07_29_classes_installments_limit_12.sql'
);
if (!str_contains($academicYearMigration, 'LEAST(GREATEST(installments_count, 1), 12)')
    || str_contains($academicYearMigration, 'LEAST(GREATEST(installments_count, 1), 9)')) {
    throw new RuntimeException('ترحيل السنة الدراسية ما زال يعيد عدد الدفعات إلى 9.');
}
if (!str_contains($installmentLimitMigration, 'TINYINT UNSIGNED')
    || !str_contains($installmentLimitMigration, 'installments_count`, 1), 12)')) {
    throw new RuntimeException('تحديث قاعدة البيانات لقبول 12 دفعة غير مكتمل.');
}
foreach ([
    [$schoolsPage, 'المدارس والصفوف'],
    [$schoolsPage, 'القسط السنوي وعدد الدفعات يُحددان لكل صف مباشرة'],
    [$schoolsPage, 'school_management_default_stage'],
    [$finance, 'SELECT annual_fee, installments_count'],
] as [$source, $needle]) {
    if (!str_contains($source, $needle)) {
        throw new RuntimeException('تعريف القسط على مستوى الصف غير مكتمل: ' . $needle);
    }
}
foreach (['update_level_finance', 'education_level_finance_settings', 'id="stage-form"', 'managementClassStage'] as $removedStageFeature) {
    if (str_contains($schoolsPage, $removedStageFeature) || str_contains($finance, $removedStageFeature)) {
        throw new RuntimeException('ما زال اعتماد المرحلة المالي أو المرئي موجوداً: ' . $removedStageFeature);
    }
}
foreach (['min($academicYearMonths, $requestedPaymentsCount)', 'selectedAcademicYearMonths()', 'حتى 4'] as $legacyLimit) {
    if (str_contains($reservationsPage, $legacyLimit)) {
        throw new RuntimeException('ما زال حد حجز المقعد القديم موجوداً: ' . $legacyLimit);
    }
}

fwrite(STDOUT, "PASS: classes support 12 installments and reservations enforce the approved 4/monthly schedule.\n");
