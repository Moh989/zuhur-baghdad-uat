<?php
require_once __DIR__ . '/../../core/bootstrap.php';
require_login();
require_payment_permission('payments.view');

$pageTitle = 'المدفوعات';
$activePage = 'payments';
$breadcrumb = [];

if (!$pdo instanceof PDO) {
    include BASE_PATH . '/includes/header.php';
    include BASE_PATH . '/includes/footer.php';
    exit;
}

$currentPaymentsUser = current_user($pdo);
$schools = cashbox_visible_schools($pdo, $currentPaymentsUser);
[$stageScopeSql, $stageScopeParams] = cashbox_scope_sql($pdo, 'education_stages.school_id', $currentPaymentsUser);
$stages = fetch_all($pdo, "SELECT * FROM education_stages WHERE deleted_at IS NULL" . $stageScopeSql . " ORDER BY sort_order", $stageScopeParams);
$users = fetch_all($pdo, "SELECT id, name FROM users WHERE deleted_at IS NULL AND is_hidden = 0 ORDER BY name");
$paymentsPerPage = 50;
$paymentsTotal = count_payments($pdo, $_GET);
$paymentsTotalPages = max(1, (int) ceil($paymentsTotal / $paymentsPerPage));
$paymentsCurrentPage = max(1, min((int) ($_GET['page'] ?? 1), $paymentsTotalPages));
$paymentsOffset = ($paymentsCurrentPage - 1) * $paymentsPerPage;
$payments = fetch_payments($pdo, $_GET, $paymentsPerPage, $paymentsOffset);
$advancedFilterKeys = ['stage_id', 'school_id', 'payment_method', 'payment_status', 'voucher_status', 'date_from', 'date_to', 'received_by_user_id', 'amount_from', 'amount_to'];
$hasAdvancedFilters = array_reduce($advancedFilterKeys, static fn(bool $carry, string $key): bool => $carry || (($_GET[$key] ?? '') !== ''), false);

include BASE_PATH . '/includes/header.php';
?>
<section class="payments-board">
    <div class="payments-searchbar">
        <?php if (can_any(['payments.create', 'payments.manage', 'installments.pay', 'installments.manage'])): ?>
            <button class="btn btn-primary payments-create-button" type="button" data-open-payment-popup>
                <span aria-hidden="true">+</span>
                تسجيل دفعة
            </button>
        <?php endif; ?>
        <details class="payments-filter-control" <?= $hasAdvancedFilters ? 'open' : '' ?>>
            <summary aria-label="فلترة المدفوعات">
                <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M4 5h16l-6 7v5l-4 2v-7L4 5Z"/></svg>
            </summary>
            <form class="payments-filter-panel" method="get">
                <label><span>اسم الطالب</span><input type="text" name="student_name" value="<?= e($_GET['student_name'] ?? '') ?>"></label>
                <label><span>الرقم التعريفي للطالب</span><input type="text" name="student_code" value="<?= e($_GET['student_code'] ?? '') ?>"></label>
                <label><span>المرحلة الدراسية</span><select name="stage_id"><option value="">الكل</option><?php foreach ($stages as $stage): ?><option value="<?= e((string) $stage['id']) ?>" <?= (string) ($_GET['stage_id'] ?? '') === (string) $stage['id'] ? 'selected' : '' ?>><?= e($stage['name']) ?></option><?php endforeach; ?></select></label>
                <label><span>المدرسة / القسم</span><select name="school_id"><option value="">الكل</option><?php foreach ($schools as $school): ?><option value="<?= e((string) $school['id']) ?>" <?= (string) ($_GET['school_id'] ?? '') === (string) $school['id'] ? 'selected' : '' ?>><?= e($school['name']) ?></option><?php endforeach; ?></select></label>
                <label><span>طريقة الدفع</span><select name="payment_method"><option value="">الكل</option><option value="cash">نقداً</option><option value="bank_transfer">دفع إلكتروني</option></select></label>
                <label><span>حالة الدفع</span><select name="payment_status"><option value="">الكل</option><option value="completed">نشط</option><option value="pending">معلق</option><option value="cancelled">ملغى</option><option value="reversed">معكوس</option></select></label>
                <label><span>حالة السند</span><select name="voucher_status"><option value="">الكل</option><option value="linked">مرتبط بسند</option><option value="not_linked">غير مرتبط بسند</option><option value="posted">مرحّل</option><option value="void">ملغى</option></select></label>
                <label><span>من تاريخ</span><input type="date" name="date_from" value="<?= e($_GET['date_from'] ?? '') ?>"></label>
                <label><span>إلى تاريخ</span><input type="date" name="date_to" value="<?= e($_GET['date_to'] ?? '') ?>"></label>
                <label><span>الموظف المستلم</span><select name="received_by_user_id"><option value="">الكل</option><?php foreach ($users as $user): ?><option value="<?= e((string) $user['id']) ?>" <?= (string) ($_GET['received_by_user_id'] ?? '') === (string) $user['id'] ? 'selected' : '' ?>><?= e($user['name']) ?></option><?php endforeach; ?></select></label>
                <label><span>المبلغ من</span><input type="text" name="amount_from" data-money-input inputmode="numeric" value="<?= e($_GET['amount_from'] ?? '') ?>"></label>
                <label><span>المبلغ إلى</span><input type="text" name="amount_to" data-money-input inputmode="numeric" value="<?= e($_GET['amount_to'] ?? '') ?>"></label>
                <div class="payments-filter-actions"><button class="btn btn-info btn-sm" type="submit">تطبيق</button><a class="btn btn-light btn-sm" href="<?= url('modules/payments/index.php') ?>">مسح</a></div>
            </form>
        </details>
        <form class="payments-quick-search" method="get">
            <input type="search" name="installment_code" value="<?= e($_GET['installment_code'] ?? '') ?>" placeholder="رقم التقسيط التعريفي">
            <input type="search" name="payment_code" value="<?= e($_GET['payment_code'] ?? '') ?>" placeholder="رقم المدفوع التعريفي">
        </form>
    </div>

    <div class="payments-table-wrap">
        <table class="payments-table" id="paymentsTable">
            <thead>
            <tr>
                <th>الرقم التعريفي</th>
                <th>اسم الطالب</th>
                <th>الموظف المستلم</th>
                <th>اسم الدافع</th>
                <th>حالة السند / طريقة الدفع</th>
                <th>قيمة الوصل المدفوع</th>
                <th>تاريخ الدفع</th>
                <th>الإجراءات</th>
            </tr>
            </thead>
            <tbody id="paymentsTableBody">
            <?php foreach ($payments as $payment): ?>
                <?= payment_table_row($payment) ?>
            <?php endforeach; ?>
            <?php if (!$payments): ?><tr><td colspan="8"><div class="empty-state">لا توجد مدفوعات مطابقة.</div></td></tr><?php endif; ?>
            </tbody>
        </table>
    </div>
    <?php if ($paymentsTotalPages > 1): ?>
        <nav class="attendance-report-pagination" aria-label="صفحات المدفوعات">
            <?php
            $paymentPageStart = max(1, $paymentsCurrentPage - 2);
            $paymentPageEnd = min($paymentsTotalPages, $paymentsCurrentPage + 2);
            $paymentPageNumbers = array_values(array_unique(array_filter([
                1,
                ...range($paymentPageStart, $paymentPageEnd),
                $paymentsTotalPages,
            ], static fn(int $pageNumber): bool => $pageNumber >= 1 && $pageNumber <= $paymentsTotalPages)));
            sort($paymentPageNumbers);
            ?>
            <?php foreach ($paymentPageNumbers as $pageNumber): ?>
                <?php $paymentPageQuery = array_merge($_GET, ['page' => $pageNumber]); ?>
                <a class="<?= $pageNumber === $paymentsCurrentPage ? 'active' : '' ?>" href="?<?= e(http_build_query($paymentPageQuery)) ?>"><?= e((string) $pageNumber) ?></a>
            <?php endforeach; ?>
        </nav>
    <?php endif; ?>
</section>

<?php if (can_any(['payments.create', 'payments.manage', 'installments.pay', 'installments.manage'])): ?>
    <?php $paymentPopupSource = 'payments'; ?>
    <?php include BASE_PATH . '/includes/payment_popup.php'; ?>
<?php endif; ?>
<?php include BASE_PATH . '/includes/footer.php'; ?>
