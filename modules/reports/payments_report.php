<?php
require_once __DIR__ . '/../../core/bootstrap.php';
require_login();
require_any_permission(['reports.payments', 'payments.view_reports', 'reports.finance']);

$pageTitle = 'تقرير المدفوعات';
$activePage = 'reports';
$breadcrumb = ['التقارير', 'المدفوعات'];

if (!$pdo instanceof PDO) {
    include BASE_PATH . '/includes/header.php';
    include BASE_PATH . '/includes/footer.php';
    exit;
}

$paymentsReportUser = current_user($pdo);
$users = fetch_all($pdo, "SELECT id, name FROM users WHERE deleted_at IS NULL AND is_hidden = 0 ORDER BY name");
$schools = cashbox_visible_schools($pdo, $paymentsReportUser);
[$paymentsReportStudentScopeSql, $paymentsReportStudentScopeParams] = cashbox_scope_sql($pdo, 'students.school_id', $paymentsReportUser);
$students = fetch_all($pdo, "SELECT id, student_code, full_name FROM students WHERE deleted_at IS NULL" . $paymentsReportStudentScopeSql . " ORDER BY full_name", $paymentsReportStudentScopeParams);
$conditions = ["payments.deleted_at IS NULL" . $paymentsReportStudentScopeSql];
$params = $paymentsReportStudentScopeParams;
$dateFrom = clean_string($_GET['date_from'] ?? '');
$dateTo = clean_string($_GET['date_to'] ?? '');
if ($dateFrom !== '' && $dateTo !== '' && $dateFrom > $dateTo) {
    [$dateFrom, $dateTo] = [$dateTo, $dateFrom];
}
// payment_date may be DATE or DATETIME depending on the imported database.
// DATE() includes the whole final day, rather than only midnight.
if ($dateFrom !== '') { $conditions[] = "DATE(payments.payment_date) >= ?"; $params[] = $dateFrom; }
if ($dateTo !== '') { $conditions[] = "DATE(payments.payment_date) <= ?"; $params[] = $dateTo; }
if (!empty($_GET['received_by'])) { $conditions[] = "payments.received_by_user_id = ?"; $params[] = (int) $_GET['received_by']; }
if (!empty($_GET['method'])) { $conditions[] = "payments.payment_method = ?"; $params[] = $_GET['method']; }
if (!empty($_GET['school_id'])) { $conditions[] = "students.school_id = ?"; $params[] = (int) $_GET['school_id']; }
if (!empty($_GET['student_id'])) { $conditions[] = "payments.student_id = ?"; $params[] = (int) $_GET['student_id']; }

$reportRows = fetch_all(
    $pdo,
    "SELECT payments.*, students.student_code, students.full_name, schools.name AS school_name, users.name AS receiver, receipts.receipt_number
     FROM payments
     INNER JOIN students ON students.id = payments.student_id
     INNER JOIN schools ON schools.id = students.school_id
     INNER JOIN users ON users.id = payments.received_by_user_id
     LEFT JOIN receipts ON receipts.id = payments.receipt_id
     WHERE " . implode(' AND ', $conditions) . "
     ORDER BY payments.payment_date DESC",
    $params
);
$total = array_sum(array_map(static fn($row) => (float) $row['total_amount'], $reportRows));
$periodLabel = ($dateFrom !== '' || $dateTo !== '')
    ? (($dateFrom !== '' ? short_date($dateFrom) : 'البداية') . ' - ' . ($dateTo !== '' ? short_date($dateTo) : 'اليوم'))
    : 'كل الفترات';
$methodLabel = !empty($_GET['method']) ? payment_method_label((string) $_GET['method']) : 'كل طرق الدفع';
if (($_GET['export'] ?? '') === 'csv') {
    require_any_permission(['export', 'payments.export']);
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename=payments-report.csv');
    $out = fopen('php://output', 'w');
    fprintf($out, chr(0xEF) . chr(0xBB) . chr(0xBF));
    fputcsv($out, ['رقم الوصل', 'الطالب', 'القسم', 'الدافع', 'طريقة الدفع', 'المبلغ', 'تاريخ ووقت الدفع', 'الموظف']);
    foreach ($reportRows as $row) {
        fputcsv($out, [$row['receipt_number'], $row['full_name'], $row['school_name'], $row['payer_name'], payment_method_label($row['payment_method']), $row['total_amount'], short_datetime($row['created_at'] ?? $row['payment_date']), $row['receiver']]);
    }
    exit;
}

include BASE_PATH . '/includes/header.php';
?>
<section class="card no-print">
    <form class="payments-report-filter" method="get">
        <div class="payments-report-filter-fields">
            <label><span>من تاريخ</span><input type="date" name="date_from" value="<?= e($dateFrom) ?>"></label>
            <label><span>إلى تاريخ</span><input type="date" name="date_to" value="<?= e($dateTo) ?>"></label>
            <label><span>الموظف المستلم</span><select name="received_by"><option value="">الكل</option><?php foreach ($users as $user): ?><option value="<?= e((string) $user['id']) ?>" <?= (int) ($_GET['received_by'] ?? 0) === (int) $user['id'] ? 'selected' : '' ?>><?= e($user['name']) ?></option><?php endforeach; ?></select></label>
            <label><span>طريقة الدفع</span><select name="method"><option value="">الكل</option><option value="cash" <?= ($_GET['method'] ?? '') === 'cash' ? 'selected' : '' ?>>نقد</option><option value="bank_transfer" <?= ($_GET['method'] ?? '') === 'bank_transfer' ? 'selected' : '' ?>>دفع إلكتروني</option></select></label>
            <label><span>المدرسة / القسم</span><select name="school_id"><option value="">الكل</option><?php foreach ($schools as $school): ?><option value="<?= e((string) $school['id']) ?>" <?= (int) ($_GET['school_id'] ?? 0) === (int) $school['id'] ? 'selected' : '' ?>><?= e($school['name']) ?></option><?php endforeach; ?></select></label>
            <label><span>الطالب</span><select name="student_id" data-student-search><option value="">ابحث باسم الطالب أو رقمه</option><?php foreach ($students as $student): ?><option value="<?= e((string) $student['id']) ?>" <?= (int) ($_GET['student_id'] ?? 0) === (int) $student['id'] ? 'selected' : '' ?>><?= e($student['student_code'] . ' - ' . $student['full_name']) ?></option><?php endforeach; ?></select></label>
        </div>
        <div class="payments-report-filter-actions">
            <button class="btn btn-primary" type="submit">عرض التقرير</button>
            <a class="btn btn-light" href="<?= url('modules/reports/payments_report.php') ?>">إعادة تعيين</a>
            <?php if (can_any(['export', 'payments.export'])): ?><a class="btn btn-light" href="<?= url('modules/reports/payments_report.php?' . http_build_query(array_merge($_GET, ['export' => 'csv']))) ?>">تصدير CSV</a><?php endif; ?>
            <?php if (can_any(['print', 'reports.finance'])): ?><button class="btn btn-secondary" type="button" onclick="return zuhurPrint()">طباعة</button><?php endif; ?>
        </div>
    </form>
</section>
<div class="dashboard-grid stats-grid no-print"><article class="stat-card green"><span>إجمالي المدفوعات</span><strong><?= money_iqd($total) ?></strong><small>حسب الفلترة الحالية</small></article><article class="stat-card blue"><span>عدد الوصولات</span><strong><?= e((string) count($reportRows)) ?></strong><small>وصل دفع</small></article></div>
<section class="card no-print"><div class="table-responsive"><table class="table" id="paymentsReportTable" data-table data-page-size="14">
    <thead><tr><th>رقم الوصل</th><th>الطالب</th><th>القسم</th><th>الدافع</th><th>طريقة الدفع</th><th>المبلغ</th><th>تاريخ ووقت الدفع</th><th>الموظف</th></tr></thead>
    <tbody><?php foreach ($reportRows as $row): ?><tr><td><?= e($row['receipt_number'] ?? $row['payment_code']) ?></td><td><?= e($row['student_code'] . ' - ' . $row['full_name']) ?></td><td><?= e($row['school_name']) ?></td><td><?= e($row['payer_name']) ?></td><td><?= status_badge($row['payment_method']) ?></td><td><?= money_iqd($row['total_amount']) ?></td><td><?= short_datetime($row['created_at'] ?? $row['payment_date']) ?></td><td><?= e($row['receiver']) ?></td></tr><?php endforeach; ?><?php if (!$reportRows): ?><tr><td colspan="8"><div class="empty-state">لا توجد مدفوعات مطابقة.</div></td></tr><?php endif; ?></tbody>
</table></div><div class="pagination" data-table-pagination="paymentsReportTable"></div></section>
<?php if (can_any(['print', 'reports.finance'])): ?>
<main class="print-page report-print-page print-only">
    <article class="print-document report-print-document">
        <header class="print-header">
            <div class="school-identity"><img src="<?= e(print_logo_data_uri($pdo)) ?>" width="64" height="64" alt="شعار <?= e(school_system_name($pdo)) ?>"><div><h1><?= e(school_system_name($pdo)) ?></h1><p>الإدارة المالية</p><div class="print-school-address"><?= e(school_print_address($pdo)) ?></div></div></div>
            <div class="print-doc-badge">تقرير المدفوعات</div>
            <table class="print-meta-box"><tbody><tr><td><span>تاريخ ووقت الطباعة</span><strong><?= short_datetime(date('Y-m-d H:i:s')) ?></strong></td><td><span>الفترة</span><strong><?= e($periodLabel) ?></strong></td><td><span>طريقة الدفع</span><strong><?= e($methodLabel) ?></strong></td></tr></tbody></table>
        </header>
        <table class="print-total-box"><tbody><tr><td><span>إجمالي المدفوعات رقماً</span><strong><?= money_iqd($total) ?></strong></td><td class="amount-words"><span>إجمالي المدفوعات كتابة</span><strong><?= amount_to_ar_words($total) ?></strong></td></tr></tbody></table>
        <table class="print-mini-totals"><tbody><tr><td><span>عدد الوصولات</span><strong><?= e((string) count($reportRows)) ?></strong></td><td><span>الفلترة الحالية</span><strong><?= e($periodLabel) ?></strong></td><td><span>الطريقة</span><strong><?= e($methodLabel) ?></strong></td></tr></tbody></table>
        <h2 class="print-section-title">تفاصيل الوصولات</h2>
        <table class="print-table report-print-table"><thead><tr><th>الوصل</th><th>الطالب</th><th>القسم</th><th>الدافع</th><th>الطريقة</th><th>المبلغ</th><th>تاريخ ووقت الدفع</th><th>الموظف</th></tr></thead><tbody>
        <?php foreach ($reportRows as $row): ?><tr><td><?= e($row['receipt_number'] ?? $row['payment_code']) ?></td><td><?= e($row['student_code'] . ' - ' . $row['full_name']) ?></td><td><?= e($row['school_name']) ?></td><td><?= e($row['payer_name']) ?></td><td><?= e(payment_method_label($row['payment_method'])) ?></td><td><?= money_iqd($row['total_amount']) ?></td><td><?= short_datetime($row['created_at'] ?? $row['payment_date']) ?></td><td><?= e($row['receiver']) ?></td></tr><?php endforeach; ?>
        <?php if (!$reportRows): ?><tr><td colspan="8">لا توجد مدفوعات مطابقة للفلترة.</td></tr><?php endif; ?></tbody><tfoot><tr><td colspan="5">الإجمالي</td><td><?= money_iqd($total) ?></td><td colspan="2"></td></tr></tfoot></table>
        <table class="signature-grid"><tbody><tr><td class="signature-box">الموظف</td><td class="signature-box">المحاسب</td><td class="signature-box">ختم المدرسة</td></tr></tbody></table>
    </article>
</main>
<?php endif; ?>
<?php include BASE_PATH . '/includes/footer.php'; ?>
