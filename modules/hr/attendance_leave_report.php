<?php
require_once __DIR__ . '/../../core/bootstrap.php';
require_login();
require_any_permission(['hr.attendance', 'hr.manage']);

$pageTitle = 'تقرير الدوام والإجازات';
$activePage = 'hr';
$breadcrumb = ['الموارد البشرية', 'تقرير الدوام والإجازات'];

if (!$pdo instanceof PDO) {
    include BASE_PATH . '/includes/header.php';
    include BASE_PATH . '/includes/footer.php';
    exit;
}

attendance_ensure_schema($pdo);
$currentUser = current_user($pdo);
$filters = attendance_leave_report_filters($_GET);
$visibleSchools = cashbox_visible_schools($pdo, $currentUser);
$visibleSchoolIds = array_map('intval', array_column($visibleSchools, 'id'));
if ($filters['school_id'] > 0 && !in_array($filters['school_id'], $visibleSchoolIds, true)) {
    $filters['school_id'] = 0;
}
$data = attendance_leave_report_data($pdo, $filters, $currentUser);
$export = strtolower(trim((string) ($_GET['export'] ?? '')));
if ($export !== '') {
    try {
        if ($export === 'excel') {
            attendance_leave_report_stream_xlsx($pdo, $data, $filters);
        }
        if ($export === 'pdf') {
            attendance_leave_report_stream_pdf($pdo, $data, $filters);
        }
    } catch (Throwable $exception) {
        set_flash('danger', $export === 'pdf' ? pdf_output_failure_message($exception) : safe_exception_message($exception));
        redirect('modules/hr/attendance_leave_report.php?' . http_build_query($filters));
    }
}

$allEmployees = attendance_leave_report_employees(
    $pdo,
    array_merge($filters, ['employee_name' => '', 'school_id' => 0, 'employee_type' => '']),
    $currentUser
);
$queryUrl = static function (array $changes = []) use ($filters): string {
    return url('modules/hr/attendance_leave_report.php?' . http_build_query(array_merge($filters, $changes)));
};
$summary = $data['summary'];

include BASE_PATH . '/includes/header.php';
?>
<section class="attendance-report-toolbar attendance-leave-toolbar">
    <div>
        <strong>تقرير الدوام والإجازات</strong>
        <span>ملخص فعلي من سجل البصمة والإجازات المعتمدة خلال الفترة المحددة.</span>
    </div>
    <div class="attendance-report-actions">
        <a class="btn btn-light" href="<?= url('modules/hr/attendance_calendar.php') ?>">إدارة الدوام والإجازات</a>
        <a class="btn btn-light" href="<?= e($queryUrl(['export' => 'excel'])) ?>">تصدير Excel</a>
        <a class="btn btn-primary" href="<?= e($queryUrl(['export' => 'pdf'])) ?>">تصدير PDF</a>
    </div>
</section>

<section class="card attendance-report-filter-card">
    <div class="card-header">
        <div><h2>فلترة التقرير</h2><p>حدد الموظف أو المدرسة أو الفئة والفترة المطلوبة.</p></div>
        <span class="badge badge-info"><?= e((string) $summary['employees_count']) ?> موظف</span>
    </div>
    <form method="get" class="attendance-leave-filter">
        <label><span>اسم الموظف أو رقمه</span><input type="search" name="employee_name" list="attendanceLeaveEmployees" value="<?= e($filters['employee_name']) ?>" placeholder="اكتب الاسم أو الرقم" autocomplete="off"></label>
        <datalist id="attendanceLeaveEmployees"><?php foreach ($allEmployees as $employee): ?><option value="<?= e($employee['full_name']) ?>"><?= e(($employee['employee_code'] ?? '-') . ' · ' . ($employee['school_name'] ?? 'بلا مدرسة')) ?></option><?php endforeach; ?></datalist>
        <label><span>المدرسة</span><select name="school_id"><option value="0">كل المدارس</option><?php foreach ($visibleSchools as $school): ?><option value="<?= e((string) $school['id']) ?>" <?= $filters['school_id'] === (int) $school['id'] ? 'selected' : '' ?>><?= e($school['name']) ?></option><?php endforeach; ?></select></label>
        <label><span>فئة الموظف</span><select name="employee_type"><option value="">كل الفئات</option><option value="teaching" <?= $filters['employee_type'] === 'teaching' ? 'selected' : '' ?>>كادر تدريسي</option><option value="driver" <?= $filters['employee_type'] === 'driver' ? 'selected' : '' ?>>سائقون</option></select></label>
        <label><span>من تاريخ</span><input type="date" name="date_from" value="<?= e($filters['date_from']) ?>"></label>
        <label><span>إلى تاريخ</span><input type="date" name="date_to" max="<?= e(date('Y-m-d')) ?>" value="<?= e($filters['date_to']) ?>"></label>
        <div class="attendance-filter-buttons"><button class="btn btn-primary" type="submit">استعلام</button><a class="btn btn-light" href="<?= url('modules/hr/attendance_leave_report.php') ?>">إعادة تعيين</a></div>
    </form>
</section>

<section class="attendance-report-summary attendance-leave-summary">
    <article><span>الموظفون</span><strong><?= e((string) $summary['employees_count']) ?></strong><small><?= e(attendance_leave_report_period_label($filters)) ?></small></article>
    <article><span>أيام الدوام</span><strong><?= e((string) $summary['scheduled_days']) ?></strong><small>إجمالي الأيام المطلوبة</small></article>
    <article class="is-entry"><span>الحضور</span><strong><?= e((string) $summary['present_days']) ?></strong><small>أيام الحضور المحتسبة</small></article>
    <article class="is-exit"><span>الغياب</span><strong><?= e((string) $summary['absence_days']) ?></strong><small>غياب دون إجازة مدفوعة</small></article>
    <article class="is-review"><span>الإجازات</span><strong><?= e((string) $summary['leave_days']) ?></strong><small>مدفوعة وبدون راتب</small></article>
</section>

<section class="card attendance-report-results">
    <div class="card-header"><div><h2>ملخص الدوام</h2><p><?= e(attendance_leave_report_period_label($filters)) ?></p></div></div>
    <div class="table-responsive">
        <table class="table attendance-report-table attendance-leave-table">
            <thead><tr><th>ت</th><th>الموظف</th><th>الرقم الوظيفي</th><th>المدرسة</th><th>الفئة</th><th>أيام الدوام</th><th>الحضور</th><th>الغياب</th><th>إجازة بعذر</th><th>بدون راتب</th><th>دوام ناقص</th><th>نسبة الحضور</th></tr></thead>
            <tbody>
            <?php foreach ($data['rows'] as $index => $row): ?>
                <tr>
                    <td><?= e((string) ($index + 1)) ?></td>
                    <td><strong><?= e($row['full_name']) ?></strong><small><?= e($row['job_title'] ?: '-') ?></small></td>
                    <td class="ltr-cell"><?= e($row['employee_code']) ?></td>
                    <td><?= e($row['school_name'] ?: '-') ?></td>
                    <td><?= e(hr_employee_type_label($row['employee_type'])) ?></td>
                    <td><?= e((string) $row['scheduled_days']) ?></td>
                    <td><span class="badge badge-success"><?= e((string) $row['present_days']) ?></span></td>
                    <td><span class="badge <?= $row['absence_days'] > 0 ? 'badge-danger' : 'badge-muted' ?>"><?= e((string) $row['absence_days']) ?></span></td>
                    <td><?= e((string) $row['paid_leave_days']) ?></td>
                    <td><?= e((string) $row['unpaid_leave_days']) ?></td>
                    <td><?= e((string) $row['incomplete_days']) ?></td>
                    <td><strong><?= e((string) $row['attendance_rate']) ?>%</strong></td>
                </tr>
            <?php endforeach; ?>
            <?php if (!$data['rows']): ?><tr><td colspan="12"><div class="empty-state"><strong>لا توجد نتائج</strong><span>غيّر الموظف أو المدرسة أو الفترة ثم أعد الاستعلام.</span></div></td></tr><?php endif; ?>
            </tbody>
        </table>
    </div>
</section>

<section class="card attendance-report-results attendance-leave-details">
    <div class="card-header"><div><h2>تفاصيل الإجازات المعتمدة</h2><p>تُحتسب أيام العمل فقط داخل مدة الإجازة.</p></div><span class="badge badge-info"><?= e((string) count($data['leaves'])) ?> إجازة</span></div>
    <div class="table-responsive">
        <table class="table attendance-report-table">
            <thead><tr><th>ت</th><th>الموظف</th><th>الرقم الوظيفي</th><th>المدرسة</th><th>نوع الإجازة</th><th>من</th><th>إلى</th><th>أيام العمل</th><th>الملاحظات</th><th>المعتمد</th></tr></thead>
            <tbody>
            <?php foreach ($data['leaves'] as $index => $leave): ?>
                <tr><td><?= e((string) ($index + 1)) ?></td><td><strong><?= e($leave['full_name']) ?></strong></td><td class="ltr-cell"><?= e($leave['employee_code']) ?></td><td><?= e($leave['school_name'] ?: '-') ?></td><td><span class="badge <?= $leave['leave_type'] === 'unpaid' ? 'badge-warning' : 'badge-info' ?>"><?= e(attendance_leave_type_label((string) $leave['leave_type'])) ?></span></td><td><?= e(short_date((string) $leave['date_from'])) ?></td><td><?= e(short_date((string) $leave['date_to'])) ?></td><td><?= e((string) $leave['working_days']) ?></td><td><?= e($leave['notes'] ?: '-') ?></td><td><?= e($leave['approved_by_name'] ?: '-') ?></td></tr>
            <?php endforeach; ?>
            <?php if (!$data['leaves']): ?><tr><td colspan="10"><div class="empty-state"><strong>لا توجد إجازات</strong><span>لا توجد إجازات معتمدة ضمن الفترة المحددة.</span></div></td></tr><?php endif; ?>
            </tbody>
        </table>
    </div>
</section>
<?php include BASE_PATH . '/includes/footer.php'; ?>
