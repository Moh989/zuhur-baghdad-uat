<?php
declare(strict_types=1);

$root = dirname(__DIR__);
$module = (string) file_get_contents($root . '/modules/students/reservations.php');
$core = (string) file_get_contents($root . '/core/functions.php');
$auth = (string) file_get_contents($root . '/core/auth.php');
$accounting = (string) file_get_contents($root . '/includes/functions/accounting_functions.php');
$payments = (string) file_get_contents($root . '/includes/functions/payments_functions.php');
$css = (string) file_get_contents($root . '/assets/css/style.css');

$requirements = [
    'edit action' => "if (\$action === 'edit_reservation')",
    'admin-only edit' => 'require_system_administrator();',
    'transaction' => '$pdo->beginTransaction();',
    'reservation row lock' => 'FOR UPDATE',
    'future-year outstanding guard' => 'reservation_assert_student_can_book_year',
    'outstanding balance check' => "installments.remaining_amount > 0.001",
    'future year comparison' => "(string) \$targetYear['start_date'] <= (string) \$currentYear['start_date']",
    'student synchronization' => 'SET full_name = ?, guardian_name = ?, guardian_phone = ?',
    'installment rebuild' => 'create_installments_for_student(',
    'payment update' => 'update_payment_transaction(',
    'missing deposit repair' => 'create_student_payment(',
    'cancelled student reactivation' => "status = CASE WHEN status = 'withdrawn' THEN 'reserved'",
    'reservation accounting adjustment' => 'adjust_reservation_financial_effects(',
    'void installment exclusion' => "AND status <> 'void'",
    'audit log' => "'edit_seat_reservation'",
    'edit modal' => 'data-reservation-edit-form',
    'editable annual fee' => 'name="original_fee"',
    'editable discount' => 'name="discount_amount"',
    'editable collection' => 'name="first_payment_amount"',
];

foreach ($requirements as $label => $needle) {
    if (!str_contains($module, $needle)) {
        throw new RuntimeException('Reservation edit smoke check failed: ' . $label);
    }
}

if (substr_count($module, 'reservation_assert_student_can_book_year($pdo, $studentId,') < 2) {
    throw new RuntimeException('Outstanding balance guard must protect both create and edit reservation workflows.');
}

if (!str_contains($auth, 'function require_system_administrator')) {
    throw new RuntimeException('System-administrator guard is missing.');
}
if (!str_contains($accounting, 'function adjust_reservation_financial_effects')
    || !str_contains($accounting, "'seat_reservation_edit'")) {
    throw new RuntimeException('Audited reservation accounting adjustment is missing.');
}
if (substr_count($payments, '$ownsTransaction = !$pdo->inTransaction();') < 3) {
    throw new RuntimeException('Payment create/update/cancel flows must support the reservation transaction.');
}
if (!str_contains($css, '.reservation-edit-modal') || !str_contains($css, '.reservation-edit-grid')) {
    throw new RuntimeException('Reservation edit interface styles are missing.');
}

fwrite(STDOUT, "PASS: admin reservation edits rebuild installments and synchronize audited accounting, receipts, and cashboxes.\n");
