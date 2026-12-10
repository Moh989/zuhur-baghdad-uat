<?php
require_once __DIR__ . '/../../core/bootstrap.php';
require_login();
require_any_permission(['installments.view', 'installments.manage']);

if (!$pdo instanceof PDO) {
    redirect('modules/installments/index.php');
}

$installmentId = (int) ($_GET['id'] ?? 0);
$installment = fetch_one(
    $pdo,
    "SELECT installments.*, students.full_name, students.student_code, students.guardian_name, students.guardian_phone,
            schools.name AS school_name, education_stages.name AS stage_name, classes.name AS class_name,
            academic_years.name AS academic_year,
            COALESCE(discount_totals.total_discount, 0) + COALESCE(exemption_totals.total_exemption, 0) AS waived_amount
     FROM installments
     INNER JOIN students ON students.id = installments.student_id
     INNER JOIN schools ON schools.id = students.school_id
     INNER JOIN classes ON classes.id = students.class_id
     INNER JOIN education_stages ON education_stages.id = classes.stage_id
     INNER JOIN academic_years ON academic_years.id = installments.academic_year_id
     LEFT JOIN (
        SELECT installment_id, SUM(amount) AS total_discount
        FROM discounts
        WHERE deleted_at IS NULL AND status = 'approved'
        GROUP BY installment_id
     ) discount_totals ON discount_totals.installment_id = installments.id
     LEFT JOIN (
        SELECT installment_id, SUM(amount) AS total_exemption
        FROM exemptions
        WHERE deleted_at IS NULL AND status = 'approved'
        GROUP BY installment_id
     ) exemption_totals ON exemption_totals.installment_id = installments.id
     WHERE installments.id = ? AND installments.deleted_at IS NULL",
    [$installmentId]
);

if (!$installment) {
    set_flash('danger', 'القسط المطلوب غير موجود.');
    redirect('modules/installments/index.php');
}
if (!cashbox_user_can_access_student($pdo, (int) $installment['student_id'], current_user($pdo))) {
    set_flash('danger', 'لا تملك صلاحية عرض قسط هذا الطالب.');
    redirect('modules/installments/index.php');
}

$payments = fetch_all(
    $pdo,
    "SELECT payments.id, payments.payment_code, payments.payment_date, payments.payer_name, payments.payment_method,
            payment_allocations.allocated_amount, receipts.receipt_number
     FROM payment_allocations
     INNER JOIN payments ON payments.id = payment_allocations.payment_id
     LEFT JOIN receipts ON receipts.id = payments.receipt_id
     WHERE payment_allocations.installment_id = ?
       AND payment_allocations.deleted_at IS NULL
       AND payments.deleted_at IS NULL
     ORDER BY payments.payment_date DESC, payments.id DESC",
    [$installmentId]
);

$pageTitle = 'القسط المرقم: ' . $installment['installment_code'];
$activePage = 'installments';
$breadcrumb = ['الأقساط', $installment['installment_code']];

include BASE_PATH . '/includes/header.php';
?>
<section class="installment-show-card">
    <div class="installment-show-head">
        <div>
            <span>الأقساط</span>
            <strong><?= e($installment['installment_code']) ?></strong>
        </div>
        <div class="installment-show-actions">
            <?php if ((float) $installment['remaining_amount'] > 0 && can_any(['installments.pay', 'installments.manage', 'payments.create', 'payments.manage'])): ?>
                <button class="installments-pay-button" type="button" data-open-payment-popup data-installment-id="<?= e((string) $installment['id']) ?>"><span>+</span> تسديد قسط</button>
            <?php endif; ?>
            <a class="btn btn-light btn-sm" href="<?= url('modules/installments/index.php') ?>">رجوع</a>
        </div>
    </div>
    <h2>دفع</h2>
    <div class="installment-show-grid">
        <label><span>المبلغ الكامل</span><input type="text" value="<?= e(money_iqd($installment['total_amount'])) ?>" readonly></label>
        <label><span>المبلغ المدفوع</span><input type="text" value="<?= e(money_iqd($installment['paid_amount'])) ?>" readonly></label>
        <label><span>المبلغ المتبقي</span><input type="text" value="<?= e(money_iqd($installment['remaining_amount'])) ?>" readonly></label>
        <label><span>تاريخ الاستحقاق</span><input type="text" value="<?= e(installment_table_date($installment['due_date'])) ?>" readonly></label>
        <label><span>اسم الطالب</span><input type="text" value="<?= e($installment['full_name']) ?>" readonly></label>
        <label><span>المبلغ المعفاء</span><input type="text" value="<?= e(money_iqd($installment['waived_amount'])) ?>" readonly></label>
        <label><span>المرحلة الدراسية</span><input type="text" value="<?= e($installment['school_name'] . ' - ' . $installment['class_name']) ?>" readonly></label>
        <label><span>الحالة</span><input type="text" value="<?= e(installment_table_status_label($installment['status'])) ?>" readonly></label>
        <label class="full"><span>الملاحظات</span><textarea readonly><?= e($installment['notes'] ?: '--') ?></textarea></label>
    </div>
</section>

<section class="card">
    <div class="card-header"><h2>المدفوعات المرتبطة</h2></div>
    <div class="table-responsive">
        <table class="table compact">
            <thead><tr><th>رقم الوصل</th><th>الدافع</th><th>طريقة الدفع</th><th>التاريخ</th><th>المبلغ</th><th>إجراء</th></tr></thead>
            <tbody>
            <?php foreach ($payments as $payment): ?>
                <tr>
                    <td><?= e($payment['receipt_number'] ?? $payment['payment_code']) ?></td>
                    <td><?= e($payment['payer_name']) ?></td>
                    <td><?= e(payment_method_label($payment['payment_method'])) ?></td>
                    <td><?= short_date($payment['payment_date']) ?></td>
                    <td><?= money_iqd($payment['allocated_amount']) ?></td>
                    <td><?php if (can_any(['payments.view', 'payments.manage'])): ?><a class="btn btn-light btn-sm" href="<?= url('modules/payments/show.php?id=' . $payment['id']) ?>">عرض</a><?php else: ?><span class="muted">-</span><?php endif; ?></td>
                </tr>
            <?php endforeach; ?>
            <?php if (!$payments): ?><tr><td colspan="6"><div class="empty-state">لا توجد دفعات على هذا القسط.</div></td></tr><?php endif; ?>
            </tbody>
        </table>
    </div>
</section>
<?php if ((float) $installment['remaining_amount'] > 0 && can_any(['installments.pay', 'installments.manage', 'payments.create', 'payments.manage'])): ?>
    <?php $paymentPopupSource = 'installments'; ?>
    <?php include BASE_PATH . '/includes/payment_popup.php'; ?>
<?php endif; ?>
<?php include BASE_PATH . '/includes/footer.php'; ?>
