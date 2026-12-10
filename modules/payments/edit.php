<?php
require_once __DIR__ . '/../../core/bootstrap.php';
require_login();
require_payment_permission('payments.edit');

$pageTitle = 'تعديل مدفوعة';
$activePage = 'payments';
$breadcrumb = ['المدفوعات', 'تعديل مدفوعة'];

if (!$pdo instanceof PDO) {
    include BASE_PATH . '/includes/header.php';
    include BASE_PATH . '/includes/footer.php';
    exit;
}

$payment = get_payment($pdo, (int) ($_GET['id'] ?? 0));
if (!$payment) {
    set_flash('danger', 'المدفوعة المطلوبة غير موجودة.');
    redirect('modules/payments/index.php');
}
if (!cashbox_user_can_access_student($pdo, (int) ($payment['student_id'] ?? 0), current_user($pdo))) {
    set_flash('danger', 'لا تملك صلاحية تعديل مدفوعة هذا الطالب لأنه خارج الصندوق/المدرسة المخصصة لك.');
    redirect('modules/payments/index.php');
}
if ($payment['payment_status'] === 'cancelled') {
    set_flash('danger', 'لا يمكن تعديل مدفوعة ملغاة.');
    redirect('modules/payments/show.php?id=' . $payment['id']);
}
if (($payment['approval_status'] ?? '') === 'approved' && !can('adjustments.approve') && !can('payments.manage')) {
    set_flash('danger', 'لا يمكن تعديل مدفوعة سندها معتمد نهائياً بدون صلاحية خاصة.');
    redirect('modules/payments/show.php?id=' . $payment['id']);
}

$installments = fetch_all(
    $pdo,
    "SELECT installments.*, COALESCE(payment_allocations.allocated_amount, 0) AS current_allocated
     FROM installments
     LEFT JOIN payment_allocations ON payment_allocations.installment_id = installments.id
       AND payment_allocations.payment_id = ?
       AND payment_allocations.deleted_at IS NULL
     WHERE installments.student_id = ?
       AND installments.deleted_at IS NULL
       AND (installments.status IN ('unpaid','partial','overdue') OR payment_allocations.id IS NOT NULL)
     ORDER BY installments.due_date, installments.id",
    [(int) $payment['id'], (int) $payment['student_id']]
);

include BASE_PATH . '/includes/header.php';
?>
<section class="card">
    <div class="card-header">
        <h2>تعديل المدفوعة <?= e($payment['payment_code']) ?></h2>
        <a class="btn btn-light" href="<?= url('modules/payments/show.php?id=' . $payment['id']) ?>">عودة للتفاصيل</a>
    </div>
    <form method="post" action="<?= url('modules/payments/update.php') ?>" enctype="multipart/form-data" class="form-grid">
        <?= csrf_field() ?>
        <input type="hidden" name="payment_id" value="<?= e((string) $payment['id']) ?>">
        <input type="hidden" name="student_id" value="<?= e((string) $payment['student_id']) ?>">

        <div class="dashboard-grid three-columns full">
            <div class="summary-row"><span>رقم المدفوعة</span><strong><?= e($payment['payment_code']) ?></strong></div>
            <div class="summary-row"><span>رقم الوصل</span><strong><?= e($payment['receipt_number'] ?? '-') ?></strong></div>
            <div class="summary-row"><span>الطالب</span><strong><?= e($payment['student_code'] . ' - ' . $payment['full_name']) ?></strong></div>
        </div>

        <label><span>اسم الدافع</span><input type="text" name="payer_name" value="<?= e($payment['payer_name']) ?>" required></label>
        <label><span>صلة الدافع بالطالب</span><input type="text" name="payer_relation" value="<?= e($payment['payer_relation']) ?>"></label>
        <label><span>طريقة الدفع</span>
            <select name="payment_method" required>
                <?php foreach (['cash' => 'نقداً', 'bank_transfer' => 'دفع إلكتروني'] as $value => $label): ?>
                    <option value="<?= e($value) ?>" <?= $payment['payment_method'] === $value ? 'selected' : '' ?>><?= e($label) ?></option>
                <?php endforeach; ?>
            </select>
        </label>
        <label><span>رقم مرجعي</span><input type="text" name="reference_number" value="<?= e($payment['reference_number']) ?>"></label>
        <label><span>تاريخ الدفع</span><input type="date" name="payment_date" value="<?= e($payment['payment_date']) ?>" required></label>
        <label><span>المبلغ المدفوع</span><input type="text" name="total_amount" data-money-input inputmode="numeric" value="<?= e(iqd_number($payment['total_amount'])) ?>" required></label>
        <?php if (can('payments.approve_overpayment') || can('payments.manage')): ?>
            <label class="field"><span><input type="checkbox" name="allow_overpayment" value="1"> السماح بالدفع الزائد</span></label>
        <?php endif; ?>
        <label><span>تحديث المرفق اختياري</span><input type="file" name="attachment" accept="image/png,image/jpeg,image/webp,application/pdf"></label>
        <label class="full"><span>ملاحظات</span><textarea name="notes"><?= e($payment['notes']) ?></textarea></label>

        <div class="field full">
            <span class="field-title">توزيع المدفوعة على الأقساط</span>
            <div class="table-responsive">
                <table class="table compact">
                    <thead><tr><th>اختيار</th><th>رقم القسط</th><th>الوصف</th><th>المبلغ الكامل</th><th>المدفوع الحالي</th><th>المتبقي الحالي</th><th>الحالة</th><th>المبلغ المخصص</th></tr></thead>
                    <tbody>
                    <?php foreach ($installments as $installment): ?>
                        <?php $max = (float) $installment['remaining_amount'] + (float) $installment['current_allocated']; ?>
                        <tr>
                            <td><input type="checkbox" <?= (float) $installment['current_allocated'] > 0 ? 'checked' : '' ?>></td>
                            <td><?= e($installment['installment_code']) ?></td>
                            <td><?= e($installment['title']) ?></td>
                            <td><?= money_iqd($installment['total_amount']) ?></td>
                            <td><?= money_iqd($installment['paid_amount']) ?></td>
                            <td><?= money_iqd($installment['remaining_amount']) ?></td>
                            <td><?= status_badge($installment['status']) ?></td>
                            <td><input type="text" name="allocations[<?= e((string) $installment['id']) ?>]" data-money-input inputmode="numeric" data-max-amount="<?= e((string) $max) ?>" value="<?= e(iqd_number($installment['current_allocated'])) ?>"></td>
                        </tr>
                    <?php endforeach; ?>
                    <?php if (!$installments): ?><tr><td colspan="8"><div class="empty-state">لا توجد أقساط قابلة للتوزيع.</div></td></tr><?php endif; ?>
                    </tbody>
                </table>
            </div>
        </div>

        <div class="form-actions">
            <button class="btn btn-primary" type="submit">حفظ التعديل</button>
            <a class="btn btn-light" href="<?= url('modules/payments/show.php?id=' . $payment['id']) ?>">إلغاء</a>
        </div>
    </form>
</section>
<?php include BASE_PATH . '/includes/footer.php'; ?>
