<?php
declare(strict_types=1);

$basePath = dirname(__DIR__);
$reservations = (string) file_get_contents($basePath . '/modules/students/reservations.php');
$core = (string) file_get_contents($basePath . '/core/functions.php');

$handlerStart = strpos($reservations, "if (\$action === 'correct_reservation_placement')");
$handlerEnd = $handlerStart === false
    ? false
    : strpos($reservations, "if (\$action === 'edit_reservation')", $handlerStart + 1);
if ($handlerStart === false || $handlerEnd === false || $handlerEnd <= $handlerStart) {
    throw new RuntimeException('مسار التصحيح الإداري للحجز غير موجود أو غير معزول عن التعديل المالي.');
}
$handler = substr($reservations, $handlerStart, $handlerEnd - $handlerStart);

foreach ([
    'require_system_administrator();',
    'UPDATE seat_reservations',
    'ensure_student_academic_record_for_year(',
    'UPDATE students',
    "log_audit(\$pdo, 'correct_reservation_placement'",
    "'financial_records_changed' => false",
] as $requiredFeature) {
    if (!str_contains($handler, $requiredFeature)) {
        throw new RuntimeException('التصحيح الإداري يفتقد الحماية أو التحديث المطلوب: ' . $requiredFeature);
    }
}

foreach ([
    'assert_financial_period_is_open',
    'create_installments_for_student',
    'adjust_reservation_financial_effects',
    'create_student_payment',
    'update_payment_transaction',
    'cancel_payment_transaction',
    'UPDATE installments',
    'UPDATE payments',
    'UPDATE vouchers',
    'financial_movements',
] as $forbiddenFinancialOperation) {
    if (str_contains($handler, $forbiddenFinancialOperation)) {
        throw new RuntimeException('التصحيح الإداري يمس العمليات المالية المحظورة: ' . $forbiddenFinancialOperation);
    }
}

foreach ([
    'تصحيح المدرسة/الصف',
    'data-reservation-placement-correction-form',
    'name="correction_reason"',
    'لا يغيّر القسط أو التخفيض أو المقبوضات أو السندات أو حركات الصندوق',
] as $interfaceFeature) {
    if (!str_contains($reservations, $interfaceFeature)) {
        throw new RuntimeException('واجهة التصحيح الإداري غير مكتملة: ' . $interfaceFeature);
    }
}

if (!str_contains($core, "'correct_reservation_placement' => 'تصحيح مدرسة وصف الطالب'")) {
    throw new RuntimeException('عملية تصحيح المدرسة والصف غير معرفة في سجل العمليات.');
}

fwrite(STDOUT, "PASS: admins can correct closed-year reservation placement without touching financial records.\n");
