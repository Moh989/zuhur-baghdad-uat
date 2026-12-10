<?php
require_once __DIR__ . '/../../core/bootstrap.php';

if (!$pdo instanceof PDO) {
    redirect('modules/installments/index.php');
}

$installmentId = (int) ($_GET['id'] ?? 0);
if (print_public_request()) {
    deny_public_print_access();
}
require_login();
require_any_permission(['installments.print', 'installments.manage']);

$installment = fetch_one(
    $pdo,
    "SELECT installments.*, students.full_name, students.student_code, students.guardian_name, students.guardian_phone,
            schools.name AS school_name, classes.name AS class_name, academic_years.name AS academic_year
     FROM installments
     INNER JOIN students ON students.id = installments.student_id
     INNER JOIN schools ON schools.id = students.school_id
     INNER JOIN classes ON classes.id = students.class_id
     INNER JOIN academic_years ON academic_years.id = installments.academic_year_id
     WHERE installments.id = ?",
    [$installmentId]
);

if (!$installment) {
    set_flash('danger', 'القسط المطلوب غير موجود.');
    redirect('modules/installments/index.php');
}
if (!cashbox_user_can_access_student($pdo, (int) $installment['student_id'], current_user($pdo))) {
    set_flash('danger', 'لا تملك صلاحية طباعة قسط هذا الطالب.');
    redirect('modules/installments/index.php');
}

$payments = fetch_all(
    $pdo,
    "SELECT payments.payment_code, payments.payment_date, payments.created_at AS payment_created_at, payments.payer_name, payments.payment_method,
            payment_allocations.allocated_amount, receipts.receipt_number
     FROM payment_allocations
     INNER JOIN payments ON payments.id = payment_allocations.payment_id
     LEFT JOIN receipts ON receipts.payment_id = payments.id
     WHERE payment_allocations.installment_id = ? AND payment_allocations.deleted_at IS NULL AND payments.deleted_at IS NULL
     ORDER BY payments.payment_date",
    [(int) $installment['id']]
);

$isAuthPage = true;
$pageTitle = 'طباعة كشف قسط';
include BASE_PATH . '/includes/header.php';
?>
<main class="print-page">
    <article class="print-document invoice-document">
        <header class="print-header">
            <table class="print-brand-row"><tbody><tr><td class="print-brand-logo" width="64"><img src="<?= e(print_logo_data_uri($pdo)) ?>" width="58" height="58" alt="شعار <?= e(school_system_name($pdo)) ?>"></td><td class="print-brand-title" align="center"><h1><?= e(school_system_name($pdo)) ?></h1><p>كشف قسط - الإدارة المالية</p><div class="print-school-address"><?= e(school_print_address($pdo)) ?></div></td><td class="print-brand-qr" width="92"></td></tr></tbody></table>
            <table class="print-meta-box"><tbody><tr><td><span>رقم القسط</span><strong><?= e($installment['installment_code']) ?></strong></td><td><span>تاريخ ووقت الطباعة</span><strong><?= short_datetime(date('Y-m-d H:i:s')) ?></strong></td><td><span>السنة الدراسية</span><strong><?= e($installment['academic_year']) ?></strong></td></tr></tbody></table>
        </header>

        <h2 class="print-section-title">بيانات الطالب والقسط</h2>
        <table class="print-info-grid"><tbody>
            <tr><td class="print-field"><span>اسم الطالب</span><strong><?= e($installment['full_name']) ?></strong></td><td class="print-field"><span>الرقم التعريفي</span><strong><?= e($installment['student_code']) ?></strong></td></tr>
            <tr><td class="print-field"><span>ولي الأمر</span><strong><?= e($installment['guardian_name'] ?: '-') ?></strong></td><td class="print-field"><span>رقم ولي الأمر</span><strong><?= e($installment['guardian_phone'] ?: '-') ?></strong></td></tr>
            <tr><td class="print-field"><span>المدرسة / القسم</span><strong><?= e($installment['school_name']) ?></strong></td><td class="print-field"><span>الصف</span><strong><?= e($installment['class_name']) ?></strong></td></tr>
            <tr><td class="print-field"><span>تاريخ الاستحقاق</span><strong><?= short_date($installment['due_date']) ?></strong></td><td class="print-field"><span>حالة القسط</span><strong><?= e(installment_table_status_label($installment['status'])) ?></strong></td></tr>
            <tr><td class="print-field full" colspan="2"><span>السنة الدراسية</span><strong><?= e($installment['academic_year']) ?></strong></td></tr>
        </tbody></table>

        <table class="print-total-box"><tbody><tr><td><span>المجموع رقماً</span><strong><?= money_iqd($installment['total_amount']) ?></strong></td><td class="amount-words"><span>المجموع كتابة</span><strong><?= amount_to_ar_words($installment['total_amount']) ?></strong></td></tr></tbody></table>

        <table class="print-mini-totals"><tbody><tr><td><span>المدفوع</span><strong><?= money_iqd($installment['paid_amount']) ?></strong></td><td><span>المتبقي</span><strong><?= money_iqd($installment['remaining_amount']) ?></strong></td><td><span>المعفى</span><strong><?= money_iqd($installment['waived_amount'] ?? 0) ?></strong></td></tr></tbody></table>

        <h2 class="print-section-title">سجل الدفعات على القسط</h2>
        <table class="print-table">
            <thead><tr><th>رقم الوصل</th><th>الدافع</th><th>طريقة الدفع</th><th>تاريخ ووقت الدفع</th><th>المبلغ</th></tr></thead>
            <tbody>
            <?php foreach ($payments as $payment): ?>
                <tr><td><?= e($payment['receipt_number'] ?? $payment['payment_code']) ?></td><td><?= e($payment['payer_name']) ?></td><td><?= e(payment_method_label($payment['payment_method'])) ?></td><td><?= short_datetime($payment['payment_created_at'] ?? $payment['payment_date']) ?></td><td><?= money_iqd($payment['allocated_amount']) ?></td></tr>
            <?php endforeach; ?>
            <?php if (!$payments): ?><tr><td colspan="5">لا توجد دفعات على هذا القسط.</td></tr><?php endif; ?>
            </tbody>
            <tfoot><tr><td colspan="4">إجمالي المدفوع على هذا القسط</td><td><?= money_iqd($installment['paid_amount']) ?></td></tr></tfoot>
        </table>

        <table class="signature-grid"><tbody><tr><td class="signature-box">المحاسب</td><td class="signature-box">ولي الأمر</td><td class="signature-box">ختم المدرسة</td></tr></tbody></table>
        <div class="form-actions no-print"><a class="btn btn-light" href="<?= url('modules/installments/show.php?id=' . (int) $installment['id']) ?>">رجوع</a><button class="btn btn-primary" type="button" onclick="return zuhurPrint()">طباعة</button></div>
    </article>
</main>
<?php if (($_GET['autoprint'] ?? '') === '1'): ?>
<script>window.addEventListener('load', () => window.setTimeout(() => window.zuhurAutoPrint?.(), 220), { once: true });</script>
<?php endif; ?>
<?php include BASE_PATH . '/includes/footer.php'; ?>
