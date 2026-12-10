<?php
require_once __DIR__ . '/../../core/bootstrap.php';
require_login();
require_any_permission(['reports.installments', 'reports.finance']);

$pageTitle = 'تقرير أقساط الطلاب';
$activePage = 'reports';
$breadcrumb = ['التقارير', 'أقساط الطلاب'];

if (!$pdo instanceof PDO) {
    include BASE_PATH . '/includes/header.php';
    include BASE_PATH . '/includes/footer.php';
    exit;
}

refresh_due_installment_statuses($pdo);

$installmentsReportUser = current_user($pdo);
$schools = cashbox_visible_schools($pdo, $installmentsReportUser);
[$reportClassScopeSql, $reportClassScopeParams] = cashbox_scope_sql($pdo, 'classes.school_id', $installmentsReportUser);
$classes = fetch_all($pdo, "SELECT * FROM classes WHERE deleted_at IS NULL" . $reportClassScopeSql . " ORDER BY school_id, sort_order", $reportClassScopeParams);
$years = fetch_all($pdo, "SELECT * FROM academic_years WHERE deleted_at IS NULL ORDER BY start_date DESC");
$schoolId = (int) ($_GET['school_id'] ?? 0);
$classId = (int) ($_GET['class_id'] ?? 0);
$visibleReportSchoolIds = array_map('intval', array_column($schools, 'id'));
$visibleReportClassIds = array_map('intval', array_column($classes, 'id'));
if ($schoolId > 0 && !in_array($schoolId, $visibleReportSchoolIds, true)) {
    $schoolId = 0;
}
if ($classId > 0 && !in_array($classId, $visibleReportClassIds, true)) {
    $classId = 0;
}
$yearId = (int) ($_GET['academic_year_id'] ?? 0);
$status = clean_string($_GET['status'] ?? '');
$dueFrom = clean_string($_GET['due_from'] ?? '');
$dueTo = clean_string($_GET['due_to'] ?? '');
[$reportStudentScopeSql, $reportStudentScopeParams] = cashbox_scope_sql(
    $pdo,
    'COALESCE(year_record.school_id, students.school_id)',
    $installmentsReportUser
);
$conditions = ["installments.deleted_at IS NULL" . $reportStudentScopeSql];
$params = $reportStudentScopeParams;
if ($schoolId > 0) { $conditions[] = "COALESCE(year_record.school_id, students.school_id) = ?"; $params[] = $schoolId; }
if ($classId > 0) { $conditions[] = "COALESCE(year_record.class_id, students.class_id) = ?"; $params[] = $classId; }
if ($yearId > 0) { $conditions[] = "installments.academic_year_id = ?"; $params[] = $yearId; }
if ($status !== '') { $conditions[] = "installments.status = ?"; $params[] = $status; }
if ($dueFrom !== '') { $conditions[] = "installments.due_date >= ?"; $params[] = $dueFrom; }
if ($dueTo !== '') { $conditions[] = "installments.due_date <= ?"; $params[] = $dueTo; }

$reportRows = fetch_all(
    $pdo,
    "SELECT students.full_name, students.student_code, schools.name AS school_name, classes.name AS class_name,
            academic_years.name AS academic_year_name,
            installments.total_amount, installments.paid_amount, installments.remaining_amount, installments.status,
            installments.due_date,
            (SELECT MAX(payment_date) FROM payments INNER JOIN payment_allocations ON payment_allocations.payment_id = payments.id WHERE payment_allocations.installment_id = installments.id AND payments.deleted_at IS NULL AND payments.payment_status = 'completed') AS last_payment,
            (SELECT MAX(payments.created_at) FROM payments INNER JOIN payment_allocations ON payment_allocations.payment_id = payments.id WHERE payment_allocations.installment_id = installments.id AND payments.deleted_at IS NULL AND payments.payment_status = 'completed') AS last_payment_at
     FROM installments
     INNER JOIN students ON students.id = installments.student_id
     LEFT JOIN student_academic_records year_record
       ON year_record.student_id = installments.student_id
      AND year_record.academic_year_id = installments.academic_year_id
      AND year_record.deleted_at IS NULL
     INNER JOIN schools ON schools.id = COALESCE(year_record.school_id, students.school_id)
     INNER JOIN classes ON classes.id = COALESCE(year_record.class_id, students.class_id)
     INNER JOIN academic_years ON academic_years.id = installments.academic_year_id
     WHERE " . implode(' AND ', $conditions) . "
     ORDER BY installments.due_date",
    $params
);
$totalAmount = array_sum(array_map(static fn(array $row): float => (float) $row['total_amount'], $reportRows));
$paidAmount = array_sum(array_map(static fn(array $row): float => (float) $row['paid_amount'], $reportRows));
$remainingAmount = array_sum(array_map(static fn(array $row): float => (float) $row['remaining_amount'], $reportRows));
$schoolLabel = $schoolId > 0 ? (string) fetch_value($pdo, "SELECT name FROM schools WHERE id = ?", [$schoolId], 'كل المدارس') : 'كل المدارس';
$classLabel = $classId > 0 ? (string) fetch_value($pdo, "SELECT name FROM classes WHERE id = ?", [$classId], 'كل الصفوف') : 'كل الصفوف';
$yearLabel = $yearId > 0 ? (string) fetch_value($pdo, "SELECT name FROM academic_years WHERE id = ?", [$yearId], 'كل السنوات') : 'كل السنوات';
$statusLabel = $status !== '' ? installment_table_status_label($status) : 'كل الحالات';
$periodLabel = ($dueFrom || $dueTo)
    ? (($dueFrom ? short_date($dueFrom) : 'البداية') . ' - ' . ($dueTo ? short_date($dueTo) : 'النهاية'))
    : 'كل التواريخ';
$exportQuery = array_filter([
    'school_id' => $schoolId,
    'class_id' => $classId,
    'academic_year_id' => $yearId,
    'status' => $status,
    'due_from' => $dueFrom,
    'due_to' => $dueTo,
], static fn(mixed $value): bool => $value !== '' && $value !== 0 && $value !== null);
include BASE_PATH . '/includes/header.php';
?>
<section class="card no-print">
    <form class="toolbar" method="get">
        <div class="toolbar-filters">
            <select name="school_id"><option value="">المدرسة / القسم</option><?php foreach ($schools as $school): ?><option value="<?= e((string) $school['id']) ?>" <?= $schoolId === (int) $school['id'] ? 'selected' : '' ?>><?= e($school['name']) ?></option><?php endforeach; ?></select>
            <select name="class_id"><option value="">الصف</option><?php foreach ($classes as $class): ?><option value="<?= e((string) $class['id']) ?>" <?= $classId === (int) $class['id'] ? 'selected' : '' ?>><?= e($class['name']) ?></option><?php endforeach; ?></select>
            <select name="academic_year_id"><option value="">السنة الدراسية</option><?php foreach ($years as $year): ?><option value="<?= e((string) $year['id']) ?>" <?= $yearId === (int) $year['id'] ? 'selected' : '' ?>><?= e($year['name']) ?></option><?php endforeach; ?></select>
            <select name="status"><option value="">الحالة</option><option value="unpaid" <?= $status === 'unpaid' ? 'selected' : '' ?>>غير مدفوع</option><option value="partial" <?= $status === 'partial' ? 'selected' : '' ?>>جزئي</option><option value="paid" <?= $status === 'paid' ? 'selected' : '' ?>>مدفوع</option><option value="overdue" <?= $status === 'overdue' ? 'selected' : '' ?>>متأخر</option></select>
            <input type="date" name="due_from" value="<?= e($dueFrom) ?>"><input type="date" name="due_to" value="<?= e($dueTo) ?>">
            <button class="btn btn-info" type="submit">عرض</button><a class="btn btn-light" href="<?= url('modules/reports/installments_report.php') ?>">عرض الكل</a><?php if (can_any(['export', 'reports.installments', 'reports.finance'])): ?><a class="btn btn-light" href="<?= url('modules/reports/installments_export.php' . ($exportQuery ? '?' . http_build_query($exportQuery) : '')) ?>">تصدير النتائج Excel</a><?php endif; ?><?php if (can_any(['print', 'reports.finance'])): ?><button class="btn btn-primary" type="button" onclick="return zuhurPrint()">طباعة</button><?php endif; ?>
        </div>
    </form>
</section>
<section class="card no-print">
    <div class="card-header"><h2>نتائج التقرير</h2></div>
    <div class="table-responsive"><table class="table" id="installmentsReportTable" data-table data-page-size="14">
        <thead><tr><th>اسم الطالب</th><th>القسم</th><th>الصف</th><th>السنة الدراسية</th><th>إجمالي القسط</th><th>المدفوع</th><th>المتبقي</th><th>الحالة</th><th>تاريخ ووقت آخر دفعة</th><th>تاريخ الاستحقاق القادم</th></tr></thead>
        <tbody><?php foreach ($reportRows as $row): ?><tr><td><?= e($row['student_code'] . ' - ' . $row['full_name']) ?></td><td><?= e($row['school_name']) ?></td><td><?= e($row['class_name']) ?></td><td><span class="badge badge-info"><?= e($row['academic_year_name']) ?></span></td><td><?= money_iqd($row['total_amount']) ?></td><td><?= money_iqd($row['paid_amount']) ?></td><td><?= money_iqd($row['remaining_amount']) ?></td><td><?= status_badge($row['status']) ?></td><td><?= short_datetime($row['last_payment_at'] ?? $row['last_payment']) ?></td><td><?= short_date($row['due_date']) ?></td></tr><?php endforeach; ?><?php if (!$reportRows): ?><tr><td colspan="10"><div class="empty-state">لا توجد نتائج مطابقة.</div></td></tr><?php endif; ?></tbody>
    </table></div><div class="pagination" data-table-pagination="installmentsReportTable"></div>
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
            <div class="print-doc-badge">تقرير الأقساط</div>
            <table class="print-meta-box"><tbody><tr><td><span>تاريخ ووقت الطباعة</span><strong><?= short_datetime(date('Y-m-d H:i:s')) ?></strong></td><td><span>السنة الدراسية</span><strong><?= e($yearLabel) ?></strong></td><td><span>تاريخ الاستحقاق</span><strong><?= e($periodLabel) ?></strong></td></tr></tbody></table>
        </header>

        <h2 class="print-section-title">الفلاتر المعتمدة</h2>
        <table class="print-info-grid"><tbody><tr><td class="print-field"><span>المدرسة / القسم</span><strong><?= e($schoolLabel) ?></strong></td><td class="print-field"><span>الصف</span><strong><?= e($classLabel) ?></strong></td></tr><tr><td class="print-field full" colspan="2"><span>الحالة</span><strong><?= e($statusLabel) ?></strong></td></tr></tbody></table>

        <table class="print-total-box"><tbody><tr><td><span>إجمالي الأقساط رقماً</span><strong><?= money_iqd($totalAmount) ?></strong></td><td class="amount-words"><span>إجمالي الأقساط كتابة</span><strong><?= amount_to_ar_words($totalAmount) ?></strong></td></tr></tbody></table>

        <table class="print-mini-totals"><tbody><tr><td><span>عدد السجلات</span><strong><?= e((string) count($reportRows)) ?></strong></td><td><span>إجمالي المدفوع</span><strong><?= money_iqd($paidAmount) ?></strong></td><td><span>إجمالي المتبقي</span><strong><?= money_iqd($remainingAmount) ?></strong></td></tr></tbody></table>

        <h2 class="print-section-title">قائمة الأقساط حسب الفلترة</h2>
        <table class="print-table report-print-table installments-report-print-table">
            <thead><tr><th>الطالب</th><th>القسم</th><th>الصف</th><th>السنة الدراسية</th><th>الكامل</th><th>المدفوع</th><th>المتبقي</th><th>الحالة</th><th>تاريخ ووقت آخر دفعة</th><th>الاستحقاق</th></tr></thead>
            <tbody>
            <?php foreach ($reportRows as $row): ?>
                <tr>
                    <td><?= e($row['student_code'] . ' - ' . $row['full_name']) ?></td>
                    <td><?= e($row['school_name']) ?></td>
                    <td><?= e($row['class_name']) ?></td>
                    <td><?= e($row['academic_year_name']) ?></td>
                    <td><?= money_iqd($row['total_amount']) ?></td>
                    <td><?= money_iqd($row['paid_amount']) ?></td>
                    <td><?= money_iqd($row['remaining_amount']) ?></td>
                    <td><?= e(installment_table_status_label($row['status'])) ?></td>
                    <td><?= short_datetime($row['last_payment_at'] ?? $row['last_payment']) ?></td>
                    <td><?= short_date($row['due_date']) ?></td>
                </tr>
            <?php endforeach; ?>
            <?php if (!$reportRows): ?><tr><td colspan="10">لا توجد نتائج مطابقة للفلترة الحالية.</td></tr><?php endif; ?>
            </tbody>
            <tfoot><tr><td colspan="4">الإجمالي</td><td><?= money_iqd($totalAmount) ?></td><td><?= money_iqd($paidAmount) ?></td><td><?= money_iqd($remainingAmount) ?></td><td colspan="3"></td></tr></tfoot>
        </table>

        <table class="signature-grid"><tbody><tr><td class="signature-box">المحاسب</td><td class="signature-box">الإدارة</td><td class="signature-box">ختم المدرسة</td></tr></tbody></table>
    </article>
</main>
<?php include BASE_PATH . '/includes/footer.php'; ?>
