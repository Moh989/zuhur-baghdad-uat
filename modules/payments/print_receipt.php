<?php
require_once __DIR__ . '/../../core/bootstrap.php';

if (!$pdo instanceof PDO) {
    redirect('modules/payments/index.php');
}

$paymentId = (int) ($_GET['id'] ?? 0);
$isPublicPrint = print_public_request();
if (!$isPublicPrint) {
    require_login();
    require_payment_permission('payments.print');
}

$payment = get_payment($pdo, $paymentId);
if (!$payment) {
    if ($isPublicPrint) {
        deny_public_print_access();
    }
    set_flash('danger', 'الوصل المطلوب غير موجود.');
    redirect('modules/payments/index.php');
}

if (!$isPublicPrint && !cashbox_user_can_access_student($pdo, (int) ($payment['student_id'] ?? 0), current_user($pdo))) {
    set_flash('danger', 'لا تملك صلاحية طباعة وصل هذا الطالب لأنه خارج الصندوق/المدرسة المخصصة لك.');
    redirect('modules/payments/index.php');
}

$documentNumber = (string) ($payment['receipt_number'] ?? $payment['payment_code']);
if ($isPublicPrint && !print_public_token_valid($pdo, 'payment_receipt', (int) $payment['id'], $documentNumber, (string) ($_GET['token'] ?? ''))) {
    deny_public_print_access();
}

$studentBalance = fetch_one(
    $pdo,
    "SELECT COALESCE(SUM(paid_amount), 0) AS paid_amount,
            COALESCE(SUM(remaining_amount), 0) AS remaining_amount
     FROM installments
     WHERE student_id = ? AND deleted_at IS NULL",
    [(int) $payment['student_id']],
    ['paid_amount' => 0, 'remaining_amount' => 0]
);
$reservation = null;
$reservationPaymentSummary = null;
if (database_column_exists($pdo, 'payments', 'seat_reservation_id') && !empty($payment['seat_reservation_id'])) {
    $reservation = fetch_one(
        $pdo,
        "SELECT seat_reservations.id, seat_reservations.reservation_code, seat_reservations.reservation_date,
                seat_reservations.notes, seat_reservations.created_at, academic_years.name AS academic_year_name,
                classes.annual_fee AS class_annual_fee, classes.installments_count AS class_installments_count
         FROM seat_reservations
         LEFT JOIN academic_years ON academic_years.id = seat_reservations.academic_year_id
         LEFT JOIN classes ON classes.id = seat_reservations.requested_class_id
         WHERE seat_reservations.id = ? AND seat_reservations.deleted_at IS NULL",
        [(int) $payment['seat_reservation_id']]
    );
}

$isReservationReceipt = (bool) $reservation || ($payment['receipt_type'] ?? '') === 'reservation_deposit';
if ($isReservationReceipt && $reservation) {
    $reservationId = (int) ($reservation['id'] ?? $payment['seat_reservation_id'] ?? 0);
    $reservationInstallments = [];
    if ($reservationId > 0 && database_column_exists($pdo, 'installments', 'seat_reservation_id')) {
        $reservationInstallments = fetch_all(
            $pdo,
            "SELECT total_amount, remaining_amount
             FROM installments
             WHERE seat_reservation_id = ?
               AND deleted_at IS NULL
               AND status <> 'void'
             ORDER BY sequence_number, due_date, id",
            [$reservationId]
        );
    }

    $installmentsCount = count($reservationInstallments);
    if ($installmentsCount > 0) {
        $scheduledTotal = array_sum(array_map(
            static fn(array $installment): float => (float) ($installment['total_amount'] ?? 0),
            $reservationInstallments
        ));
        $remainingPaymentsCount = $installmentsCount;
    } else {
        $requestedCount = 0;
        if (preg_match('/العدد\s*:\s*([0-9]+)/u', (string) ($reservation['notes'] ?? ''), $matches)) {
            $requestedCount = (int) $matches[1];
        }
        if ($requestedCount <= 0) {
            $requestedCount = (int) ($reservation['class_installments_count'] ?? 0);
        }
        $discountAmount = 0.0;
        if ($reservationId > 0 && database_column_exists($pdo, 'discounts', 'seat_reservation_id')) {
            $discountAmount = (float) fetch_value(
                $pdo,
                "SELECT COALESCE(SUM(amount), 0)
                 FROM discounts
                 WHERE seat_reservation_id = ?
                   AND status = 'approved'
                   AND deleted_at IS NULL",
                [$reservationId],
                0
            );
        }
        $scheduledTotal = max(0.0, (float) ($reservation['class_annual_fee'] ?? 0) - $discountAmount);
        $remainingPaymentsCount = max(0, min(12, $requestedCount));
    }

    $remainingTotal = max(0.0, $scheduledTotal - (float) $payment['total_amount']);
    if ($remainingTotal <= 0.001) {
        $remainingPaymentsCount = 0;
    }
    $plannedPaymentAmount = $remainingPaymentsCount > 0
        ? floor($remainingTotal / $remainingPaymentsCount)
        : 0.0;
    $remainingPaymentsLabel = money_iqd($remainingTotal);

    $reservationPaymentSummary = [
        'planned_payment_amount' => $plannedPaymentAmount,
        'first_payment_amount' => (float) $payment['total_amount'],
        'remaining_payments_count' => $remainingPaymentsCount,
        'remaining_payments_total' => $remainingTotal,
        'remaining_payments_label' => $remainingPaymentsLabel,
    ];
}

$receiptNotes = clean_string($payment['notes'] ?? '');
if ($reservation) {
    $reservationTime = '';
    if (preg_match('/وقت الحجز\s*:?\s*([0-9]{1,2}:[0-9]{2})/u', (string) ($reservation['notes'] ?? ''), $matches)) {
        $reservationTime = $matches[1];
    }
    if ($reservationTime === '') {
        $reservationTime = date('H:i', strtotime((string) ($reservation['created_at'] ?? 'now')));
    }
    $reservationDateTime = short_date($reservation['reservation_date'] ?? null) . ' ' . $reservationTime;
    $receiptNotes = 'دفعة أولى لحجز مقعد للعام الدراسي ' . ($reservation['academic_year_name'] ?? '-')
        . ' رقم ' . ($reservation['reservation_code'] ?? '-')
        . ' - وقت وتاريخ الحجز ' . $reservationDateTime;
}
if (!$isPublicPrint && !empty($payment['receipt_id'])) {
    $pdo->prepare("UPDATE receipts SET printed_count = printed_count + 1, updated_at = NOW() WHERE id = ?")
        ->execute([(int) $payment['receipt_id']]);
    audit_log_action($pdo, 'print_receipt', 'payments', 'receipts', (int) $payment['receipt_id'], null, [
        'payment_code' => $payment['payment_code'],
        'receipt_number' => $payment['receipt_number'],
    ]);
}

$printBackPath = $reservation
    ? 'modules/students/reservations.php'
    : 'modules/payments/show.php?id=' . (int) $payment['id'];
$verificationUrl = print_public_url($pdo, 'modules/payments/print_receipt.php?id=' . (int) $payment['id'], 'payment_receipt', (int) $payment['id'], $documentNumber);
$qrSrc = print_qr_image_src($verificationUrl);

// Print documents never display application flash messages.
get_flash();
$isAuthPage = true;
$pageTitle = 'طباعة وصل دفع';
include BASE_PATH . '/includes/header.php';
?>
<main class="print-page" data-direct-print>
    <article class="print-document receipt-print invoice-document">
        <header class="print-header">
            <table class="print-brand-row"><tbody><tr><td class="print-brand-logo" width="64"><img src="<?= e(print_logo_data_uri($pdo)) ?>" width="58" height="58" alt="شعار <?= e(school_system_name($pdo)) ?>"></td><td class="print-brand-title" align="center"><h1><?= e(school_system_name($pdo)) ?></h1><p>وصل قبض - الإدارة المالية</p><div class="print-school-address"><?= e(school_print_address($pdo)) ?></div></td><td class="print-brand-qr" width="92"><div class="print-qr-box"><img src="<?= e($qrSrc) ?>" width="58" height="58" alt="QR"></div><div class="print-qr-caption">تحقق من المستند</div></td></tr></tbody></table>
            <table class="print-meta-box"><tbody><tr><td><span>رقم الوصل</span><strong><?= e($payment['receipt_number'] ?? '-') ?></strong></td><td><span>تاريخ الدفع</span><strong><?= short_date($payment['payment_date']) ?></strong></td><td><span>وقت التسجيل</span><strong><?= short_datetime($payment['created_at'] ?? null) ?></strong></td></tr></tbody></table>
        </header>

        <h2 class="print-section-title">بيانات الطالب</h2>
        <table class="print-info-grid"><tbody>
            <tr><td class="print-field"><span>اسم الطالب</span><strong><?= e($payment['full_name']) ?></strong></td><td class="print-field"><span>الرقم التعريفي</span><strong><?= e($payment['student_code']) ?></strong></td></tr>
            <tr><td class="print-field"><span>المدرسة / القسم</span><strong><?= e($payment['school_name']) ?></strong></td><td class="print-field"><span>الصف</span><strong><?= e($payment['class_name'] ?: '-') ?></strong></td></tr>
            <?php if ($reservation): ?><tr><td class="print-field"><span>اسم الدافع</span><strong><?= e($payment['payer_name'] ?: '-') ?></strong></td><td class="print-field"><span>صلة القرابة</span><strong><?= e($payment['payer_relation'] ?: '-') ?></strong></td></tr><?php endif; ?>
            <tr><td class="print-field"><span>طريقة الدفع</span><strong><?= e(payment_method_label($payment['payment_method'])) ?></strong></td><td class="print-field"><span>الموظف المنظم</span><strong><?= e($payment['receiver_name']) ?></strong></td></tr>
        </tbody></table>

        <table class="print-total-box"><tbody><tr><td><span>المجموع رقماً</span><strong><?= money_iqd($payment['total_amount']) ?></strong></td><td class="amount-words"><span>المجموع كتابة</span><strong><?= amount_to_ar_words($payment['total_amount']) ?></strong></td></tr></tbody></table>

        <?php if ($reservationPaymentSummary): ?>
            <table class="print-mini-totals reservation-receipt-plan-summary"><tbody><tr>
                <td><span>قيمة الدفعة الشهرية حسب الخطة</span><strong><?= money_iqd($reservationPaymentSummary['planned_payment_amount']) ?></strong></td>
                <td><span>قيمة الدفعة الأولى</span><strong><?= money_iqd($reservationPaymentSummary['first_payment_amount']) ?></strong></td>
                <td><span>إجمالي الدفعات المتبقية</span><strong><?= e($reservationPaymentSummary['remaining_payments_label']) ?></strong></td>
            </tr></tbody></table>
        <?php elseif (!$isReservationReceipt): ?>
            <table class="print-mini-totals receipt-balance-summary"><tbody><tr>
                <td><span>إجمالي مدفوعات الطالب</span><strong><?= money_iqd($studentBalance['paid_amount'] ?? 0) ?></strong></td>
                <td><span>المتبقي بذمة الطالب</span><strong><?= money_iqd($studentBalance['remaining_amount'] ?? 0) ?></strong></td>
            </tr></tbody></table>
        <?php endif; ?>

        <div class="print-note"><strong>ملاحظات:</strong> <?= e($receiptNotes ?: 'لا توجد') ?></div>

        <table class="signature-grid"><tbody><tr><td class="signature-box">توقيع المستلم</td><td class="signature-box">توقيع الدافع</td><td class="signature-box">الختم</td></tr></tbody></table>

        <?php if (!$isPublicPrint): ?>
            <div class="form-actions no-print">
                <a class="btn btn-light" href="<?= url($printBackPath) ?>">رجوع</a>
                <button class="btn btn-primary" type="button" onclick="return zuhurDirectPrint()">طباعة</button>
            </div>
        <?php endif; ?>
    </article>
</main>
<?php if (!$isPublicPrint && ($_GET['autoprint'] ?? '') === '1' && !pdf_output_requested()): ?>
<script>
window.addEventListener('load', () => window.setTimeout(() => window.zuhurAutoPrint?.(), 220), { once: true });
</script>
<?php endif; ?>
<?php include BASE_PATH . '/includes/footer.php'; ?>
