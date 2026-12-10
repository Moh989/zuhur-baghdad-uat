<?php
require_once __DIR__ . '/../../core/bootstrap.php';
require_once BASE_PATH . '/includes/functions/student_profile_functions.php';
require_login();
require_any_permission(['students.financial', 'students.manage']);

$pageTitle = 'مدفوعات الطالب';
$activePage = 'students';
$breadcrumb = ['إدارة الطلاب', 'معلومات الطالب', 'مدفوعات الطالب'];

if (!$pdo instanceof PDO) {
    include BASE_PATH . '/includes/header.php';
    include BASE_PATH . '/includes/footer.php';
    exit;
}

$studentId = (int) ($_GET['id'] ?? $_GET['student'] ?? 0);
$student = student_profile_find($pdo, $studentId);
if (!$student) {
    set_flash('danger', 'الطالب المطلوب غير موجود.');
    redirect('modules/students/index.php');
}
if (!cashbox_user_can_access_student($pdo, $studentId, current_user($pdo))) {
    set_flash('danger', 'لا تملك صلاحية عرض مدفوعات هذا الطالب لأنه خارج المدارس المخصصة لك.');
    redirect('modules/students/index.php');
}

$financialData = student_profile_financial_data($pdo, $student);
$payments = $financialData['payments'];
$activeStudentProfileTab = 'payments';

include BASE_PATH . '/includes/header.php';
?>
<section class="student-profile-page student-payments-page">
    <?php include BASE_PATH . '/includes/student_profile_header.php'; ?>

    <div class="student-financial-toolbar">
        <div>
            <strong>مدفوعات السنة الدراسية <?= e($student['academic_year']) ?></strong>
            <span><?= e((string) count($payments)) ?> عملية دفع مسجلة للطالب</span>
        </div>
        <div class="student-report-actions">
            <?php if (can_any(['payments.create', 'payments.manage'])): ?>
                <button class="profile-row-action primary" type="button" data-open-payment-popup data-student-id="<?= e((string) $studentId) ?>">تسجيل دفعة</button>
            <?php endif; ?>
        </div>
    </div>

    <section class="student-profile-section">
        <div class="student-profile-section-head">
            <div>
                <h3>مدفوعات الطالب</h3>
                <span>الوصولات والمبالغ المستلمة مرتبة حسب تاريخ التسجيل</span>
            </div>
        </div>
        <div class="table-responsive">
            <table class="profile-table student-payments-table">
                <thead>
                <tr>
                    <th>الرقم التعريفي / رقم الوصل</th>
                    <th>قيمة الوصل المدفوع</th>
                    <th>الموظف المستلم</th>
                    <th>اسم الدافع</th>
                    <th>الحالة / طريقة الدفع</th>
                    <th>تاريخ الدفع</th>
                    <th>الإجراءات</th>
                </tr>
                </thead>
                <tbody>
                <?php foreach ($payments as $payment): ?>
                    <?php
                    $paymentStatus = (string) ($payment['payment_status'] ?? '');
                    $canCancelPayment = can_with_manage('payments.cancel', 'payments.manage')
                        && !in_array($paymentStatus, ['cancelled', 'reversed'], true);
                    $canViewPayment = can_with_manage('payments.view', 'payments.manage');
                    $canPrintPayment = can_with_manage('payments.print', 'payments.manage');
                    $hasPaymentActions = $canCancelPayment || $canViewPayment || $canPrintPayment;
                    ?>
                    <tr>
                        <td>
                            <strong><?= e($payment['payment_code']) ?></strong>
                            <span class="muted"><?= e($payment['receipt_number'] ?? '-') ?></span>
                        </td>
                        <td><strong><?= money_iqd($payment['total_amount']) ?></strong></td>
                        <td><?= e($payment['receiver'] ?? '-') ?></td>
                        <td><?= e($payment['payer_name'] ?: '-') ?></td>
                        <td>
                            <span class="payment-pills">
                                <span class="payment-pill payment-pill-status payment-status-<?= e($paymentStatus ?: 'unknown') ?>"><?= e(payment_table_status_label($paymentStatus)) ?></span>
                                <span class="payment-pill payment-pill-method payment-method-<?= e((string) ($payment['payment_method'] ?? 'unknown')) ?>"><?= e(payment_table_method_label((string) ($payment['payment_method'] ?? ''))) ?></span>
                            </span>
                        </td>
                        <td><?= e(short_datetime($payment['created_at'] ?? $payment['payment_date'])) ?></td>
                        <td>
                            <?php if ($hasPaymentActions): ?>
                                <div class="student-actions-dropdown" data-floating-actions>
                                    <button class="student-actions-trigger" type="button" aria-label="إجراءات المدفوعة <?= e($payment['payment_code']) ?>" aria-haspopup="menu" aria-expanded="false" data-floating-actions-trigger>
                                        <span></span><span></span><span></span>
                                    </button>
                                    <div class="student-actions-panel payment-actions-panel" role="menu" hidden data-floating-actions-panel>
                                        <div class="student-actions-head">
                                            <strong>إجراءات المدفوعة</strong>
                                            <span><?= e($payment['payment_code']) ?></span>
                                        </div>
                                        <?php if ($canViewPayment): ?>
                                            <a class="student-actions-item" role="menuitem" href="<?= url('modules/payments/show.php?id=' . (int) $payment['id']) ?>">
                                                <svg aria-hidden="true" viewBox="0 0 24 24"><path d="M2 12s3.5-7 10-7 10 7 10 7-3.5 7-10 7S2 12 2 12Z"/><circle cx="12" cy="12" r="3"/></svg>
                                                <span>عرض تفاصيل المدفوعة</span>
                                            </a>
                                        <?php endif; ?>
                                        <?php if ($canPrintPayment): ?>
                                            <a class="student-actions-item" role="menuitem" target="_blank" rel="noopener" href="<?= url('modules/payments/print_receipt.php?id=' . (int) $payment['id'] . '&autoprint=1') ?>">
                                                <svg aria-hidden="true" viewBox="0 0 24 24"><path d="M6 9V2h12v7"/><path d="M6 18H4a2 2 0 0 1-2-2v-5a2 2 0 0 1 2-2h16a2 2 0 0 1 2 2v5a2 2 0 0 1-2 2h-2"/><rect x="6" y="14" width="12" height="8"/></svg>
                                                <span>طباعة الوصل</span>
                                            </a>
                                        <?php endif; ?>
                                        <?php if ($canCancelPayment): ?>
                                            <a class="student-actions-item danger" role="menuitem" href="<?= url('modules/payments/delete.php?id=' . (int) $payment['id']) ?>">
                                                <svg aria-hidden="true" viewBox="0 0 24 24"><path d="M3 12a9 9 0 1 0 3-6.7L3 8"/><path d="M3 3v5h5"/><path d="m9 9 6 6M15 9l-6 6"/></svg>
                                                <span>إلغاء المدفوعة</span>
                                            </a>
                                        <?php endif; ?>
                                    </div>
                                </div>
                            <?php else: ?>
                                <span class="muted">-</span>
                            <?php endif; ?>
                        </td>
                    </tr>
                <?php endforeach; ?>
                <?php if (!$payments): ?>
                    <tr><td colspan="7"><div class="empty-state">لا توجد مدفوعات مسجلة لهذا الطالب.</div></td></tr>
                <?php endif; ?>
                </tbody>
            </table>
        </div>
    </section>
</section>
<?php include BASE_PATH . '/includes/footer.php'; ?>
