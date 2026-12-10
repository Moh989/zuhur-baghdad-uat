<?php
require_once __DIR__ . '/../../core/bootstrap.php';
require_login();
require_payment_permission('payments.view');

$pageTitle = 'تفاصيل المدفوعة';
$activePage = 'payments';
$breadcrumb = ['المدفوعات', 'تفاصيل المدفوعة'];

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
    set_flash('danger', 'لا تملك صلاحية عرض مدفوعة هذا الطالب لأنه خارج الصندوق/المدرسة المخصصة لك.');
    redirect('modules/payments/index.php');
}

$allocations = get_payment_allocations($pdo, (int) $payment['id']);
$paymentOperationMetadata = audit_record_metadata(
    $pdo,
    'payments',
    (int) $payment['id'],
    null,
    $payment['created_at'] ?? null
);

include BASE_PATH . '/includes/header.php';
?>
<section class="card">
    <div class="card-header">
        <h2>بيانات المدفوعة <?= e($payment['payment_code']) ?></h2>
        <div class="action-group">
            <?php if (can_with_manage('payments.print', 'payments.manage')): ?><a class="btn btn-primary" target="_blank" rel="noopener" href="<?= url('modules/payments/print_receipt.php?id=' . $payment['id'] . '&autoprint=1') ?>">طباعة</a><?php endif; ?>
            <?php if (can_with_manage('payments.edit', 'payments.manage') && $payment['payment_status'] !== 'cancelled'): ?><a class="btn btn-info" href="<?= url('modules/payments/edit.php?id=' . $payment['id']) ?>">تعديل</a><?php endif; ?>
            <?php if (can_with_manage('payments.cancel', 'payments.manage') && $payment['payment_status'] !== 'cancelled'): ?><a class="btn btn-danger" href="<?= url('modules/payments/delete.php?id=' . $payment['id']) ?>">إلغاء المدفوعة</a><?php endif; ?>
            <a class="btn btn-light" href="<?= url('modules/payments/index.php') ?>">عودة للقائمة</a>
        </div>
    </div>

    <?php if ($payment['payment_status'] === 'cancelled'): ?>
        <div class="alert alert-warning">
            هذه المدفوعة ملغاة. السبب: <?= e($payment['cancellation_reason'] ?? '-') ?>، تاريخ الإلغاء: <?= e($payment['cancelled_at'] ?? '-') ?>.
        </div>
    <?php endif; ?>

    <div class="operation-meta-strip payment-operation-meta" aria-label="بيانات تنفيذ المدفوعة">
        <div>
            <span>نفذ المدفوعة</span>
            <strong><?= e($paymentOperationMetadata['created_by']) ?></strong>
            <?php if ($paymentOperationMetadata['created_username']): ?><small><?= e('@' . $paymentOperationMetadata['created_username']) ?></small><?php endif; ?>
        </div>
        <div>
            <span>تاريخ ووقت التنفيذ</span>
            <strong><?= e(audit_datetime_label($paymentOperationMetadata['created_at'])) ?></strong>
        </div>
        <div>
            <span>آخر تعديل بواسطة</span>
            <strong><?= e($paymentOperationMetadata['updated_by'] ?: 'لم تُعدّل') ?></strong>
            <?php if ($paymentOperationMetadata['updated_action']): ?><small><?= e($paymentOperationMetadata['updated_action']) ?></small><?php endif; ?>
        </div>
        <div>
            <span>تاريخ ووقت آخر تعديل</span>
            <strong><?= e(audit_datetime_label($paymentOperationMetadata['updated_at'])) ?></strong>
        </div>
    </div>

    <div class="dashboard-grid three-columns">
        <div class="summary-row"><span>رقم المدفوعة</span><strong><?= e($payment['payment_code']) ?></strong></div>
        <div class="summary-row"><span>رقم الوصل</span><strong><?= e($payment['receipt_number'] ?? '-') ?></strong></div>
        <div class="summary-row"><span>تاريخ الدفع</span><strong><?= short_date($payment['payment_date']) ?></strong></div>
        <div class="summary-row"><span>اسم الطالب</span><strong><?= e($payment['full_name']) ?></strong></div>
        <div class="summary-row"><span>الرقم التعريفي</span><strong><?= e($payment['student_code']) ?></strong></div>
        <div class="summary-row"><span>المدرسة / الصف</span><strong><?= e($payment['school_name'] . ' / ' . $payment['class_name']) ?></strong></div>
        <div class="summary-row"><span>اسم الدافع</span><strong><?= e($payment['payer_name']) ?></strong></div>
        <div class="summary-row"><span>صلة الدافع</span><strong><?= e($payment['payer_relation'] ?: '-') ?></strong></div>
        <div class="summary-row"><span>الموظف المستلم</span><strong><?= e($payment['receiver_name']) ?></strong></div>
        <div class="summary-row"><span>طريقة الدفع</span><strong><?= e(payment_method_label($payment['payment_method'])) ?></strong></div>
        <div class="summary-row"><span>المبلغ</span><strong><?= money_iqd($payment['total_amount']) ?></strong></div>
        <div class="summary-row"><span>الحالة</span><strong><?= status_badge($payment['payment_status']) ?></strong></div>
    </div>
    <p><strong>ملاحظات:</strong> <?= e($payment['notes'] ?: 'لا توجد') ?></p>
    <?php if ($payment['attachment_path']): ?>
        <p><strong>المرفق:</strong> <a class="btn btn-light btn-sm" href="<?= url($payment['attachment_path']) ?>" target="_blank" rel="noopener">عرض المرفق</a></p>
    <?php endif; ?>
</section>

<section class="card">
    <div class="card-header"><h2>تفاصيل توزيع المدفوعة</h2></div>
    <div class="table-responsive">
        <table class="table">
            <thead><tr><th>رقم القسط</th><th>وصف القسط</th><th>المبلغ الكامل</th><th>المبلغ المخصص</th><th>المتبقي بعد الدفع</th><th>حالة القسط بعد الدفع</th></tr></thead>
            <tbody>
            <?php foreach ($allocations as $allocation): ?>
                <tr>
                    <td><?= e($allocation['installment_code']) ?></td>
                    <td><?= e($allocation['title']) ?></td>
                    <td><?= money_iqd($allocation['total_amount']) ?></td>
                    <td><?= money_iqd($allocation['allocated_amount']) ?></td>
                    <td><?= money_iqd($allocation['remaining_amount']) ?></td>
                    <td><?= status_badge($allocation['status']) ?></td>
                </tr>
            <?php endforeach; ?>
            <?php if (!$allocations): ?><tr><td colspan="6"><div class="empty-state">لا يوجد توزيع مرتبط بهذه المدفوعة.</div></td></tr><?php endif; ?>
            </tbody>
        </table>
    </div>
</section>

<section class="card">
    <div class="card-header">
        <h2>بيانات السند المرتبط</h2>
        <?php if ($payment['voucher_id'] && can_any(['vouchers.print', 'vouchers.view', 'vouchers.receipt.view', 'vouchers.manage'])): ?>
            <div class="action-group">
                <a class="btn btn-light" href="<?= url('modules/vouchers/print.php?id=' . $payment['voucher_id']) ?>">عرض السند</a>
                <?php if (can_any(['vouchers.print', 'vouchers.manage'])): ?><a class="btn btn-primary" target="_blank" rel="noopener" href="<?= url('modules/vouchers/print.php?id=' . $payment['voucher_id'] . '&autoprint=1') ?>">طباعة</a><?php endif; ?>
            </div>
        <?php endif; ?>
    </div>
    <?php if ($payment['voucher_id']): ?>
        <div class="dashboard-grid three-columns">
            <div class="summary-row"><span>رقم السند</span><strong><?= e($payment['voucher_number']) ?></strong></div>
            <div class="summary-row"><span>نوع السند</span><strong>سند قبض</strong></div>
            <div class="summary-row"><span>تاريخ السند</span><strong><?= short_date($payment['payment_date']) ?></strong></div>
            <div class="summary-row"><span>مجموع المدين</span><strong><?= money_iqd($payment['total_debit']) ?></strong></div>
            <div class="summary-row"><span>مجموع الدائن</span><strong><?= money_iqd($payment['total_credit']) ?></strong></div>
            <div class="summary-row"><span>حالة السند</span><strong><?= status_badge($payment['voucher_status'] ?? 'posted') ?></strong></div>
        </div>
    <?php else: ?>
        <div class="empty-state">لا يوجد سند مرتبط بهذه المدفوعة.</div>
    <?php endif; ?>
</section>
<?php include BASE_PATH . '/includes/footer.php'; ?>
