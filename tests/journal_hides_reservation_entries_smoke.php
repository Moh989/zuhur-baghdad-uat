<?php
declare(strict_types=1);

$root = dirname(__DIR__);
$journal = (string) file_get_contents($root . '/modules/vouchers/journal.php');
$accounting = (string) file_get_contents($root . '/includes/functions/accounting_functions.php');

foreach ([
    'seat_reservation_fee',
    'seat_reservation_discount',
    'seat_reservation_edit',
    'seat_reservation_cancellation',
    'future_reservation_entitlement_reversal',
] as $reservationModule) {
    if (!str_contains($journal, "'{$reservationModule}'")) {
        throw new RuntimeException('سند القيد لا يخفي حركة الحجز: ' . $reservationModule);
    }
}

if (!str_contains($journal, "COALESCE(vouchers.related_module, '') NOT IN")) {
    throw new RuntimeException('فلتر قيود حجوزات المقاعد غير مربوط باستعلام سند القيد.');
}

foreach (['seat_reservation_fee', 'seat_reservation_discount', 'seat_reservation_cancellation'] as $reservationModule) {
    if (!str_contains($accounting, "'related_module' => '{$reservationModule}'")) {
        throw new RuntimeException('لا يجوز حذف إنشاء القيد المحاسبي للحجز: ' . $reservationModule);
    }
}

fwrite(STDOUT, "PASS: reservation vouchers stay in accounting but are hidden from the journal voucher screen.\n");
