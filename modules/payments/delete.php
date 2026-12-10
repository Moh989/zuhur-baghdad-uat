<?php
require_once __DIR__ . '/../../core/bootstrap.php';
require_login();
require_payment_permission('payments.cancel');

$pageTitle = 'إلغاء مدفوعة';
$activePage = 'payments';
$breadcrumb = ['المدفوعات', 'إلغاء مدفوعة'];

if (!$pdo instanceof PDO) {
    include BASE_PATH . '/includes/header.php';
    include BASE_PATH . '/includes/footer.php';
    exit;
}

$paymentId = (int) ($_POST['payment_id'] ?? $_GET['id'] ?? 0);
$payment = get_payment($pdo, $paymentId);
if (!$payment) {
    set_flash('danger', 'المدفوعة المطلوبة غير موجودة.');
    redirect('modules/payments/index.php');
}

if (!cashbox_user_can_access_student($pdo, (int) ($payment['student_id'] ?? 0), current_user($pdo))) {
    set_flash('danger', 'لا تملك صلاحية إلغاء مدفوعة هذا الطالب لأنه خارج الصندوق/المدرسة المخصصة لك.');
    redirect('modules/payments/index.php');
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    require_csrf();
    try {
        cancel_payment_transaction($pdo, $paymentId, clean_string($_POST['cancellation_reason'] ?? ''));
        set_flash('success', 'تم إلغاء المدفوعة وإنشاء القيد العكسي وتحديث الأقساط.');
        redirect('modules/payments/show.php?id=' . $paymentId);
    } catch (Throwable $exception) {
        set_flash('danger', 'تعذر إلغاء المدفوعة: ' . safe_exception_message($exception));
        redirect('modules/payments/delete.php?id=' . $paymentId);
    }
}

include BASE_PATH . '/includes/header.php';
?>
<section class="card">
    <div class="card-header">
        <h2>إلغاء المدفوعة <?= e($payment['payment_code']) ?></h2>
        <a class="btn btn-light" href="<?= url('modules/payments/show.php?id=' . $payment['id']) ?>">عودة للتفاصيل</a>
    </div>

    <?php if ($payment['payment_status'] === 'cancelled'): ?>
        <div class="alert alert-warning">هذه المدفوعة ملغاة مسبقاً.</div>
    <?php else: ?>
        <div class="alert alert-warning">لن يتم حذف المدفوعة نهائياً. سيتم عكس أثرها على الأقساط، وإلغاء الوصل، وإنشاء سند تسوية عكسي.</div>
        <div class="dashboard-grid three-columns">
            <div class="summary-row"><span>الطالب</span><strong><?= e($payment['full_name']) ?></strong></div>
            <div class="summary-row"><span>رقم الوصل</span><strong><?= e($payment['receipt_number'] ?? '-') ?></strong></div>
            <div class="summary-row"><span>المبلغ</span><strong><?= money_iqd($payment['total_amount']) ?></strong></div>
        </div>
        <form method="post" class="form-grid" data-confirm="سيتم إلغاء المدفوعة وعكس أثرها محاسبياً. هل تريد المتابعة؟">
            <?= csrf_field() ?>
            <input type="hidden" name="payment_id" value="<?= e((string) $payment['id']) ?>">
            <label class="full"><span>سبب الإلغاء</span><textarea name="cancellation_reason" required></textarea></label>
            <div class="form-actions">
                <button class="btn btn-danger" type="submit">تأكيد الإلغاء</button>
                <a class="btn btn-light" href="<?= url('modules/payments/show.php?id=' . $payment['id']) ?>">تراجع</a>
            </div>
        </form>
    <?php endif; ?>
</section>
<?php include BASE_PATH . '/includes/footer.php'; ?>
