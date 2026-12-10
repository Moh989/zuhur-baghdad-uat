<?php
require_once __DIR__ . '/../../core/bootstrap.php';

if (!$pdo instanceof PDO) {
    redirect('modules/vouchers/index.php');
}

function voucher_print_type_label(string $type): string
{
    return [
        'receipt' => 'سند قبض',
        'payment' => 'سند صرف',
        'journal' => 'سند قيد',
        'adjustment' => 'سند تسوية',
    ][$type] ?? $type;
}

function voucher_print_back_path(string $type): string
{
    return [
        'receipt' => 'modules/vouchers/receipt.php',
        'payment' => 'modules/vouchers/payment.php',
        'journal' => 'modules/vouchers/journal.php',
        'adjustment' => 'modules/vouchers/adjustment.php',
    ][$type] ?? 'modules/vouchers/index.php';
}

$voucher = fetch_one(
    $pdo,
    "SELECT vouchers.*, users.name AS organizer, approver.name AS approver_name,
            students.full_name AS student_name, students.student_code, schools.name AS school_name
     FROM vouchers
     INNER JOIN users ON users.id = vouchers.organized_by
     LEFT JOIN users approver ON approver.id = vouchers.approved_by
     LEFT JOIN students ON students.id = vouchers.student_id
     LEFT JOIN schools ON schools.id = vouchers.school_id
     WHERE vouchers.id = ?",
    [(int) ($_GET['id'] ?? 0)]
);

if (!$voucher) {
    if (print_public_request()) {
        deny_public_print_access();
    }
    set_flash('danger', 'السند المطلوب غير موجود.');
    redirect('modules/vouchers/index.php');
}

$isPublicPrint = print_public_request();
$documentNumber = (string) $voucher['voucher_number'];
$qrEligible = !empty($voucher['student_id'])
    && in_array((string) $voucher['type'], ['receipt', 'adjustment'], true);
if ($isPublicPrint) {
    if (!$qrEligible || !print_public_token_valid($pdo, 'voucher', (int) $voucher['id'], $documentNumber, (string) ($_GET['token'] ?? ''))) {
        deny_public_print_access();
    }
} else {
    require_login();
    if ((string) $voucher['type'] === 'journal') {
        require_permission('vouchers.journal.view');
    } else {
        require_voucher_action((string) $voucher['type'], 'view');
        require_with_manage('vouchers.print', 'vouchers.manage');
    }
    $voucherViewer = current_user($pdo);
    $isUnrestrictedAdministrator = cashbox_main_accountant_can_view_all($voucherViewer);
    $canAccessVoucherScope = $isUnrestrictedAdministrator
        || (!empty($voucher['school_id'])
            ? cashbox_user_can_access_school($pdo, (int) $voucher['school_id'], $voucherViewer)
            : (!empty($voucher['student_id']) && cashbox_user_can_access_student($pdo, (int) $voucher['student_id'], $voucherViewer)));
    if (!$canAccessVoucherScope) {
        set_flash('danger', 'لا تملك صلاحية عرض هذا السند لأنه خارج الصندوق/المدرسة المخصصة لك.');
        redirect('modules/vouchers/index.php');
    }
}

$backPath = voucher_print_back_path((string) $voucher['type']);

$studentBalance = null;
if (!empty($voucher['student_id'])) {
    $studentBalance = fetch_one(
        $pdo,
        "SELECT COALESCE(SUM(paid_amount), 0) AS paid_amount,
                COALESCE(SUM(remaining_amount), 0) AS remaining_amount
         FROM installments
         WHERE student_id = ? AND deleted_at IS NULL",
        [(int) $voucher['student_id']],
        ['paid_amount' => 0, 'remaining_amount' => 0]
    );
}

$qrSrc = '';
if ($qrEligible) {
    $verificationUrl = print_public_url($pdo, 'modules/vouchers/print.php?id=' . (int) $voucher['id'], 'voucher', (int) $voucher['id'], $documentNumber);
    $qrSrc = print_qr_image_src($verificationUrl);
}
// A print document must contain the document only, never application toasts.
get_flash();
$isAuthPage = true;
$pageTitle = 'طباعة سند';
include BASE_PATH . '/includes/header.php';
?>
<main class="print-page">
    <article class="print-document invoice-document">
        <header class="print-header">
            <table class="print-brand-row"><tbody><tr><td class="print-brand-logo" width="64"><img src="<?= e(print_logo_data_uri($pdo)) ?>" width="58" height="58" alt="شعار <?= e(school_system_name($pdo)) ?>"></td><td class="print-brand-title" align="center"><h1><?= e(school_system_name($pdo)) ?></h1><p><?= e(voucher_print_type_label($voucher['type'])) ?> - الإدارة المالية</p><div class="print-school-address"><?= e(school_print_address($pdo)) ?></div></td><td class="print-brand-qr" width="92"><?php if ($qrEligible): ?><div class="print-qr-box"><img src="<?= e($qrSrc) ?>" width="58" height="58" alt="QR"></div><div class="print-qr-caption">تحقق من المستند</div><?php endif; ?></td></tr></tbody></table>
            <table class="print-meta-box"><tbody><tr><td><span>رقم السند</span><strong><?= e($voucher['voucher_number']) ?></strong></td><td><span>تاريخ السند</span><strong><?= short_date($voucher['voucher_date']) ?></strong></td><td><span>وقت التسجيل</span><strong><?= short_datetime($voucher['created_at'] ?? null) ?></strong></td></tr></tbody></table>
        </header>

        <h2 class="print-section-title">بيانات السند</h2>
        <table class="print-info-grid"><tbody>
            <tr><td class="print-field wide" colspan="2"><span>الطرف / المستفيد</span><strong><?= e($voucher['party_name'] ?: ($voucher['student_name'] ?? '-')) ?></strong></td></tr>
            <tr><td class="print-field"><span>المدرسة</span><strong><?= e($voucher['school_name'] ?? '-') ?></strong></td><td class="print-field"><span>رقم الطالب</span><strong><?= e($voucher['student_code'] ?? '-') ?></strong></td></tr>
            <tr><td class="print-field"><span>طريقة الدفع</span><strong><?= e($voucher['method'] ? payment_method_label($voucher['method']) : '-') ?></strong></td><td class="print-field"><span>الموظف المنظم</span><strong><?= e($voucher['organizer']) ?></strong></td></tr>
            <tr><td class="print-field full" colspan="2"><span>المعتمد</span><strong><?= e($voucher['approver_name'] ?? '-') ?></strong></td></tr>
        </tbody></table>

        <table class="print-total-box"><tbody><tr><td><span>المجموع رقماً</span><strong><?= money_iqd($voucher['total_amount']) ?></strong></td><td class="amount-words"><span>المجموع كتابة</span><strong><?= amount_to_ar_words($voucher['total_amount']) ?></strong></td></tr></tbody></table>

        <div class="print-note"><strong>البيان:</strong> <?= e($voucher['statement']) ?></div>
        <?php if ($voucher['adjustment_reason']): ?><div class="print-note"><strong>سبب التسوية:</strong> <?= e($voucher['adjustment_reason']) ?></div><?php endif; ?>

        <?php if ($studentBalance): ?>
            <h2 class="print-section-title">ملخص حساب الطالب</h2>
            <table class="print-mini-totals"><tbody><tr>
                <td><span>المدفوع</span><strong><?= money_iqd($studentBalance['paid_amount'] ?? 0) ?></strong></td>
                <td><span>المتبقي بذمة الطالب</span><strong><?= money_iqd($studentBalance['remaining_amount'] ?? 0) ?></strong></td>
                <td><span>قيمة المستند</span><strong><?= money_iqd($voucher['total_amount']) ?></strong></td>
            </tr></tbody></table>
        <?php endif; ?>

        <table class="signature-grid"><tbody><tr><td class="signature-box">الموظف المنظم<br><?= e($voucher['organizer']) ?></td><td class="signature-box">المعتمد<br><?= e($voucher['approver_name'] ?? '-') ?></td><td class="signature-box">ختم المدرسة</td></tr></tbody></table>
        <?php if (!$isPublicPrint): ?><div class="form-actions no-print"><a class="btn btn-light" href="<?= url($backPath) ?>">رجوع</a><button class="btn btn-primary" type="button" onclick="return zuhurPrint()">طباعة</button></div><?php endif; ?>
    </article>
</main>
<?php if (!$isPublicPrint && ($_GET['autoprint'] ?? '') === '1'): ?>
<script>window.addEventListener('load', () => window.setTimeout(() => window.zuhurAutoPrint?.(), 220), { once: true });</script>
<?php endif; ?>
<?php include BASE_PATH . '/includes/footer.php'; ?>
