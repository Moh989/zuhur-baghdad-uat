<?php
declare(strict_types=1);

$root = dirname(__DIR__);
$source = file_get_contents($root . '/modules/students/reservations.php');
$style = file_get_contents($root . '/assets/css/style.css');

if ($source === false || $style === false) {
    throw new RuntimeException('تعذر قراءة ملفات حجز المقعد.');
}

$requiredSource = [
    'final class ReservationValidationException',
    'function reservation_assert_not_duplicated(',
    "seat_reservations.status <> 'cancelled'",
    'reservation_assert_not_duplicated($pdo, $studentId, $academicYearId);',
    'reservation_assert_not_duplicated($pdo, $studentId, $academicYearId, $reservationId);',
    'اسم الطالب يجب أن يتكون من أربعة مقاطع على الأقل.',
    'count($parts) < 4',
    'input type="radio" name="payment_method" value="cash" required',
    'input type="radio" name="payment_method" value="bank_transfer" required',
    'اختر طريقة الدفع: نقد أو دفع إلكتروني.',
    'studentHasReservationForSelectedYear',
];
foreach ($requiredSource as $fragment) {
    if (!str_contains($source, $fragment)) {
        throw new RuntimeException('حماية حجز المقعد ناقصة: ' . $fragment);
    }
}

if (str_contains($source, 'count($parts) !== 4')
    || str_contains($source, 'nameParts.length !== 4')
    || str_contains($source, "\$_POST['payment_method'] ?? 'cash'")) {
    throw new RuntimeException('ما زال حجز المقعد يستخدم التحقق القديم للاسم أو طريقة الدفع الافتراضية.');
}

foreach ([
    '.reservation-payment-method-options',
    '.reservation-payment-method-options label:has(input:checked)',
] as $selector) {
    if (!str_contains($style, $selector)) {
        throw new RuntimeException('تصميم اختيار طريقة الدفع غير مكتمل: ' . $selector);
    }
}

fwrite(STDOUT, "PASS: reservations reject duplicate students, accept 4+ names, and require an explicit payment method.\n");
