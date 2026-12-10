<?php
require_once __DIR__ . '/../../core/bootstrap.php';
require_login();
require_any_permission(['reports.account_statement', 'reports.finance', 'students.financial', 'students.manage']);
require_once BASE_PATH . '/includes/functions/student_account_statement_export_functions.php';

$pageTitle = 'تقرير كشف حساب';
$activePage = 'reports';
$breadcrumb = ['التقارير', 'كشف حساب'];

if (!$pdo instanceof PDO) {
    include BASE_PATH . '/includes/header.php';
    include BASE_PATH . '/includes/footer.php';
    exit;
}

$accountReportUser = current_user($pdo);
[$accountStudentScopeSql, $accountStudentScopeParams] = cashbox_scope_sql($pdo, 'students.school_id', $accountReportUser);
$students = fetch_all($pdo, "SELECT id, student_code, full_name FROM students WHERE deleted_at IS NULL" . $accountStudentScopeSql . " ORDER BY full_name", $accountStudentScopeParams);
$years = fetch_all($pdo, "SELECT * FROM academic_years WHERE deleted_at IS NULL ORDER BY start_date DESC");
$studentId = (int) ($_GET['student_id'] ?? 0);
$yearId = (int) ($_GET['academic_year_id'] ?? 0);
$dateFrom = clean_string($_GET['date_from'] ?? '');
$dateTo = clean_string($_GET['date_to'] ?? '');

$student = $studentId ? fetch_one(
    $pdo,
    "SELECT students.*, schools.name AS school_name, classes.name AS class_name
     FROM students
     LEFT JOIN schools ON schools.id = students.school_id
     LEFT JOIN classes ON classes.id = students.class_id
     WHERE students.id = ?",
    [$studentId]
) : null;
if ($student && !cashbox_user_can_access_student($pdo, $studentId, $accountReportUser)) {
    set_flash('danger', 'لا تملك صلاحية عرض السجل المالي لهذا الطالب.');
    redirect('modules/students/index.php');
}
$conditions = ["student_id = ?", "deleted_at IS NULL"];
$params = [$studentId];
if ($yearId > 0) {
    $conditions[] = "academic_year_id = ?";
    $params[] = $yearId;
}
$summary = $student ? fetch_one(
    $pdo,
    "SELECT COALESCE(SUM(total_amount),0) AS total_fee, COALESCE(SUM(paid_amount),0) AS paid, COALESCE(SUM(remaining_amount),0) AS remaining
     FROM installments WHERE " . implode(' AND ', $conditions),
    $params
) : null;
$discounts = $student ? fetch_value($pdo, "SELECT COALESCE(SUM(amount),0) FROM discounts WHERE student_id = ? AND status = 'approved' AND deleted_at IS NULL", [$studentId]) : 0;
$exemptions = $student ? fetch_value($pdo, "SELECT COALESCE(SUM(amount),0) FROM exemptions WHERE student_id = ? AND status = 'approved' AND deleted_at IS NULL", [$studentId]) : 0;

$installments = $student ? fetch_all(
    $pdo,
    "SELECT installments.*,
            (SELECT MAX(payments.payment_date)
             FROM payment_allocations
             INNER JOIN payments ON payments.id = payment_allocations.payment_id
             WHERE payment_allocations.installment_id = installments.id
               AND payment_allocations.deleted_at IS NULL
               AND payments.deleted_at IS NULL
               AND payments.payment_status = 'completed') AS last_payment_date
     FROM installments
     WHERE " . implode(' AND ', $conditions) . "
     ORDER BY installments.due_date, installments.sequence_number, installments.id",
    $params
) : [];
$paymentConditions = ["payments.student_id = ?", "payments.deleted_at IS NULL"];
$paymentParams = [$studentId];
if ($dateFrom !== '') {
    $paymentConditions[] = 'payments.payment_date >= ?';
    $paymentParams[] = $dateFrom;
}
if ($dateTo !== '') {
    $paymentConditions[] = 'payments.payment_date <= ?';
    $paymentParams[] = $dateTo;
}
$payments = $student ? fetch_all(
    $pdo,
    "SELECT payments.*, receipts.receipt_number, users.name AS receiver,
            (SELECT GROUP_CONCAT(DISTINCT installments.installment_code ORDER BY installments.due_date SEPARATOR '، ')
             FROM payment_allocations
             INNER JOIN installments ON installments.id = payment_allocations.installment_id
             WHERE payment_allocations.payment_id = payments.id
               AND payment_allocations.deleted_at IS NULL) AS installment_codes
     FROM payments
     LEFT JOIN receipts ON receipts.id = payments.receipt_id
     LEFT JOIN users ON users.id = payments.received_by_user_id
     WHERE " . implode(' AND ', $paymentConditions) . "
     ORDER BY payments.payment_date, payments.id",
    $paymentParams
) : [];
$lastPaymentDate = $student ? (string) fetch_value(
    $pdo,
    "SELECT MAX(payment_date) FROM payments
     WHERE student_id = ? AND deleted_at IS NULL AND payment_status = 'completed'",
    [$studentId],
    ''
) : '';
$periodLabel = ($dateFrom || $dateTo)
    ? (($dateFrom ? short_date($dateFrom) : 'البداية') . ' - ' . ($dateTo ? short_date($dateTo) : 'اليوم'))
    : 'كل الفترة';
$yearLabel = $yearId > 0 ? (string) fetch_value($pdo, "SELECT name FROM academic_years WHERE id = ?", [$yearId], 'كل السنوات') : 'كل السنوات';
$reportQuery = array_filter($_GET, static fn(mixed $value, string $key): bool => !in_array($key, ['pdf', 'autoprint'], true) && $value !== '' && $value !== null, ARRAY_FILTER_USE_BOTH);

if ($student && in_array(($_GET['export'] ?? ''), ['excel', 'xlsx'], true)) {
    require_any_permission(['export', 'reports.finance', 'students.financial', 'students.manage']);
    student_account_statement_export_xlsx($pdo, [
        'student' => $student,
        'summary' => $summary ?: ['total_fee' => 0, 'paid' => 0, 'remaining' => 0],
        'discounts' => (float) $discounts,
        'exemptions' => (float) $exemptions,
        'installments' => $installments,
        'payments' => $payments,
        'period_label' => $periodLabel,
        'year_label' => $yearLabel,
    ]);
}

include BASE_PATH . '/includes/header.php';
?>
<section class="card no-print">
    <form class="toolbar" method="get">
        <div class="toolbar-filters">
            <select name="student_id" data-student-search required><option value="">اختر الطالب</option><?php foreach ($students as $item): ?><option value="<?= e((string) $item['id']) ?>" <?= $studentId === (int) $item['id'] ? 'selected' : '' ?>><?= e($item['student_code'] . ' - ' . $item['full_name']) ?></option><?php endforeach; ?></select>
            <select name="academic_year_id"><option value="">كل السنوات</option><?php foreach ($years as $year): ?><option value="<?= e((string) $year['id']) ?>" <?= $yearId === (int) $year['id'] ? 'selected' : '' ?>><?= e($year['name']) ?></option><?php endforeach; ?></select>
            <input type="date" name="date_from" value="<?= e($dateFrom) ?>">
            <input type="date" name="date_to" value="<?= e($dateTo) ?>">
            <button class="btn btn-info" type="submit">عرض التقرير</button>
            <?php if ($student && can_any(['export', 'reports.finance', 'students.financial', 'students.manage'])): ?><a class="btn btn-light" href="<?= url('modules/reports/account_statement.php?' . http_build_query(array_merge($reportQuery, ['export' => 'xlsx']))) ?>">تصدير XLSX</a><?php endif; ?>
            <?php if ($student && can_any(['print', 'reports.finance', 'students.financial', 'students.manage'])): ?><button class="btn btn-primary" type="button" onclick="return zuhurPrint()">طباعة</button><?php endif; ?>
        </div>
    </form>
</section>

<?php if ($student): ?>
<section class="card no-print">
    <div class="card-header"><h2>الأقساط والمتبقي</h2><span class="muted">آخر دفعة: <?= e(short_date($lastPaymentDate ?: null)) ?></span></div>
    <div class="table-responsive">
        <table class="table">
            <thead><tr><th>رقم القسط</th><th>الوصف</th><th>الكامل</th><th>المدفوع</th><th>المتبقي</th><th>الحالة</th><th>الاستحقاق</th><th>آخر دفعة</th></tr></thead>
            <tbody>
            <?php foreach ($installments as $installment): ?>
                <tr><td><?= e($installment['installment_code']) ?></td><td><?= e($installment['title']) ?></td><td><?= money_iqd($installment['total_amount']) ?></td><td><?= money_iqd($installment['paid_amount']) ?></td><td><?= money_iqd($installment['remaining_amount']) ?></td><td><?= status_badge($installment['status']) ?></td><td><?= short_date($installment['due_date']) ?></td><td><?= short_date($installment['last_payment_date']) ?></td></tr>
            <?php endforeach; ?>
            <?php if (!$installments): ?><tr><td colspan="8"><div class="empty-state">لا توجد أقساط ضمن الفلاتر المحددة.</div></td></tr><?php endif; ?>
            </tbody>
        </table>
    </div>
</section>

<section class="card no-print">
    <div class="card-header"><h2>سجل مدفوعات الطالب</h2><span class="muted"><?= e((string) count($payments)) ?> دفعة</span></div>
    <div class="table-responsive">
        <table class="table">
            <thead><tr><th>رقم المدفوعة</th><th>رقم الوصل</th><th>الأقساط المسددة</th><th>طريقة الدفع</th><th>المبلغ</th><th>تاريخ ووقت الدفع</th><th>الموظف</th><th>الحالة</th></tr></thead>
            <tbody>
            <?php foreach ($payments as $payment): ?>
                <tr><td><?= e($payment['payment_code']) ?></td><td><?= e($payment['receipt_number'] ?? '-') ?></td><td><?= e($payment['installment_codes'] ?? '-') ?></td><td><?= e(payment_method_label($payment['payment_method'])) ?></td><td><?= money_iqd($payment['total_amount']) ?></td><td><?= short_datetime($payment['created_at'] ?? $payment['payment_date']) ?></td><td><?= e($payment['receiver'] ?? '-') ?></td><td><?= status_badge($payment['payment_status']) ?></td></tr>
            <?php endforeach; ?>
            <?php if (!$payments): ?><tr><td colspan="8"><div class="empty-state">لا توجد دفعات ضمن الفلاتر المحددة.</div></td></tr><?php endif; ?>
            </tbody>
        </table>
    </div>
</section>

<main class="print-page report-print-page print-only">
    <article class="print-document report-print-document">
        <header class="print-header">
            <div class="school-identity">
                <img src="<?= e(print_logo_data_uri($pdo)) ?>" width="64" height="64" alt="شعار <?= e(school_system_name($pdo)) ?>">
                <div>
                    <h1><?= e(school_system_name($pdo)) ?></h1>
                    <p>الإدارة المالية</p>
                    <div class="print-school-address"><?= e(school_print_address($pdo)) ?></div>
                </div>
            </div>
            <div class="print-doc-badge">كشف حساب</div>
            <table class="print-meta-box"><tbody><tr><td><span>تاريخ ووقت الطباعة</span><strong><?= short_datetime(date('Y-m-d H:i:s')) ?></strong></td><td><span>السنة الدراسية</span><strong><?= e($yearLabel) ?></strong></td><td><span>الفترة</span><strong><?= e($periodLabel) ?></strong></td></tr></tbody></table>
        </header>

        <h2 class="print-section-title">بيانات الطالب</h2>
        <table class="print-info-grid"><tbody>
            <tr><td class="print-field"><span>اسم الطالب</span><strong><?= e($student['full_name']) ?></strong></td><td class="print-field"><span>الرقم التعريفي</span><strong><?= e($student['student_code']) ?></strong></td></tr>
            <tr><td class="print-field"><span>المدرسة / الصف</span><strong><?= e(($student['school_name'] ?? '-') . ' / ' . ($student['class_name'] ?? '-')) ?></strong></td><td class="print-field"><span>إجمالي القسط</span><strong><?= money_iqd($summary['total_fee'] ?? 0) ?></strong></td></tr>
            <tr><td class="print-field"><span>المدفوع</span><strong><?= money_iqd($summary['paid'] ?? 0) ?></strong></td><td class="print-field"><span>الخصومات / الإعفاءات</span><strong><?= money_iqd((float) $discounts + (float) $exemptions) ?></strong></td></tr>
        </tbody></table>

        <table class="print-total-box"><tbody><tr><td><span>المتبقي رقماً</span><strong><?= money_iqd($summary['remaining'] ?? 0) ?></strong></td><td class="amount-words"><span>المتبقي كتابة</span><strong><?= amount_to_ar_words($summary['remaining'] ?? 0) ?></strong></td></tr></tbody></table>

        <table class="print-mini-totals"><tbody><tr><td><span>عدد الدفعات</span><strong><?= e((string) count($payments)) ?></strong></td><td><span>إجمالي المدفوع</span><strong><?= money_iqd($summary['paid'] ?? 0) ?></strong></td><td><span>المتبقي بذمة الطالب</span><strong><?= money_iqd($summary['remaining'] ?? 0) ?></strong></td></tr></tbody></table>

        <h2 class="print-section-title">الأقساط والمتبقي</h2>
        <table class="print-table report-print-table">
            <thead><tr><th>القسط</th><th>الكامل</th><th>المدفوع</th><th>المتبقي</th><th>الحالة</th><th>الاستحقاق</th><th>آخر دفعة</th></tr></thead>
            <tbody>
            <?php foreach ($installments as $installment): ?><tr><td><?= e($installment['installment_code']) ?></td><td><?= money_iqd($installment['total_amount']) ?></td><td><?= money_iqd($installment['paid_amount']) ?></td><td><?= money_iqd($installment['remaining_amount']) ?></td><td><?= e(installment_table_status_label($installment['status'])) ?></td><td><?= short_date($installment['due_date']) ?></td><td><?= short_date($installment['last_payment_date']) ?></td></tr><?php endforeach; ?>
            <?php if (!$installments): ?><tr><td colspan="7">لا توجد أقساط ضمن الفلاتر المحددة.</td></tr><?php endif; ?>
            </tbody>
        </table>

        <h2 class="print-section-title">سجل مدفوعات الطالب</h2>
        <table class="print-table report-print-table">
            <thead><tr><th>المدفوعة</th><th>الوصل</th><th>الأقساط</th><th>الطريقة</th><th>المبلغ</th><th>تاريخ ووقت الدفع</th></tr></thead>
            <tbody>
            <?php foreach ($payments as $payment): ?><tr><td><?= e($payment['payment_code']) ?></td><td><?= e($payment['receipt_number'] ?? '-') ?></td><td><?= e($payment['installment_codes'] ?? '-') ?></td><td><?= e(payment_method_label($payment['payment_method'])) ?></td><td><?= money_iqd($payment['total_amount']) ?></td><td><?= short_datetime($payment['created_at'] ?? $payment['payment_date']) ?></td></tr><?php endforeach; ?>
            <?php if (!$payments): ?><tr><td colspan="6">لا توجد دفعات ضمن الفلاتر المحددة.</td></tr><?php endif; ?>
            </tbody>
        </table>

        <table class="signature-grid"><tbody><tr><td class="signature-box">المحاسب</td><td class="signature-box">الإدارة</td><td class="signature-box">ختم المدرسة</td></tr></tbody></table>
    </article>
</main>
<?php endif; ?>
<?php if ($student && ($_GET['autoprint'] ?? '') === '1'): ?>
<script>window.addEventListener('load', () => window.setTimeout(() => window.zuhurAutoPrint?.(), 220), { once: true });</script>
<?php endif; ?>
<?php include BASE_PATH . '/includes/footer.php'; ?>
