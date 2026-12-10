<?php
require_once __DIR__ . '/../../core/bootstrap.php';
require_login();
require_permission('hr.attendance');

$pageTitle = 'كشف البصمة';
$activePage = 'hr';
$breadcrumb = ['الموارد البشرية', 'كشف البصمة'];

if (!$pdo instanceof PDO) {
    include BASE_PATH . '/includes/header.php';
    include BASE_PATH . '/includes/footer.php';
    exit;
}

attendance_ensure_schema($pdo);
$filters = attendance_report_filters($_GET);
$currentUser = current_user($pdo);
$summary = attendance_report_summary($pdo, $filters, $currentUser);
$export = strtolower(trim((string) ($_GET['export'] ?? '')));
$printMode = !empty($_GET['print']);

if ($export !== '' || $printMode) {
    try {
        $allRows = attendance_report_fetch_rows($pdo, $filters, null, 0, $currentUser);
        if ($export === 'excel') {
            attendance_report_stream_xlsx($pdo, $allRows, $filters, $summary);
        }
        if ($export === 'pdf') {
            attendance_report_stream_pdf($pdo, $allRows, $filters, $summary);
        }
        if ($printMode) {
            header('Content-Type: text/html; charset=utf-8');
            header('Cache-Control: private, no-store');
            ?><!doctype html>
            <html lang="ar" dir="rtl">
            <head>
                <meta charset="utf-8">
                <meta name="viewport" content="width=device-width, initial-scale=1">
                <title>كشف البصمة - <?= e(school_system_name($pdo)) ?></title>
                <style><?= attendance_report_document_css() ?></style>
            </head>
            <body>
                <?= attendance_report_document_body($pdo, $allRows, $filters, $summary) ?>
                <script>window.addEventListener('load',function(){setTimeout(function(){window.print();},250);});</script>
            </body>
            </html><?php
            exit;
        }
    } catch (Throwable $exception) {
        set_flash('danger', $export === 'pdf' ? pdf_output_failure_message($exception) : safe_exception_message($exception));
        $back = $filters;
        redirect('modules/hr/attendance_report.php?' . http_build_query($back));
    }
}

$perPage = 50;
$totalRows = (int) $summary['total_count'];
$totalPages = max(1, (int) ceil($totalRows / $perPage));
$page = max(1, min($totalPages, (int) ($_GET['page'] ?? 1)));
$rows = attendance_report_fetch_rows($pdo, $filters, $perPage, ($page - 1) * $perPage, $currentUser);
$dailyRows = attendance_report_daily_rows($pdo, $filters, $currentUser, 300);
$devices = fetch_all($pdo, "SELECT id,name,device_code,building_id,employee_group FROM attendance_devices WHERE deleted_at IS NULL ORDER BY name");
$buildings = fetch_all($pdo, "SELECT id,name FROM attendance_buildings WHERE deleted_at IS NULL AND status='active' ORDER BY id");
$employees = attendance_report_visible_employees($pdo, $currentUser);

$baseQuery = $filters;
$queryUrl = static function (array $changes = []) use ($baseQuery): string {
    return url('modules/hr/attendance_report.php?' . http_build_query(array_merge($baseQuery, $changes)));
};

include BASE_PATH . '/includes/header.php';
?>
<section class="attendance-report-toolbar">
    <div>
        <strong>سجل الحضور الفعلي</strong>
        <span>تجميع مركزي لكل الأجهزة: أول بصمة دخول وآخر بصمة خروج، والبصمات الوسطية محفوظة للتدقيق فقط.</span>
    </div>
    <div class="attendance-report-actions">
        <?php if (is_system_administrator()): ?><a class="btn btn-light" href="<?= url('modules/hr/attendance_devices.php') ?>">إعدادات البصمة</a><?php endif; ?>
        <?php if (can_any(['hr.attendance', 'hr.manage'])): ?><a class="btn btn-light" href="<?= url('modules/hr/attendance_calendar.php') ?>">الدوام والإجازات</a><?php endif; ?>
        <a class="btn btn-light" href="<?= e($queryUrl(['export' => 'excel'])) ?>">تصدير Excel</a>
        <a class="btn btn-light" href="<?= e($queryUrl(['export' => 'pdf'])) ?>">تصدير PDF</a>
        <a class="btn btn-primary" target="_blank" rel="noopener" href="<?= e($queryUrl(['print' => 1])) ?>">طباعة A4</a>
    </div>
</section>

<section class="card attendance-report-filter-card">
    <div class="card-header">
        <div><h2>الفلترة الذكية</h2><p>ابحث بالاسم أو الرقم الوظيفي أو رقم البصمة، وحدد الفترة المطلوبة بدقة.</p></div>
        <span class="badge badge-info"><?= e((string) $totalRows) ?> سجل</span>
    </div>
    <form method="get" class="attendance-report-filter">
        <label class="attendance-employee-search"><span>اسم الموظف أو رقمه</span><input type="search" name="employee_name" list="attendanceEmployeeNames" value="<?= e($filters['employee_name']) ?>" placeholder="اكتب أي جزء من الاسم أو الرقم" autocomplete="off"></label>
        <datalist id="attendanceEmployeeNames"><?php foreach ($employees as $employee): ?><option value="<?= e($employee['full_name']) ?>"><?= e(($employee['employee_code'] ?? '-') . ' · ' . ($employee['school_name'] ?? 'بلا مدرسة')) ?></option><?php endforeach; ?></datalist>
        <label><span>من تاريخ</span><input type="date" name="date_from" value="<?= e($filters['date_from']) ?>"></label>
        <label><span>إلى تاريخ</span><input type="date" name="date_to" value="<?= e($filters['date_to']) ?>"></label>
        <label><span>الجهاز</span><select name="device_id"><option value="0">كل الأجهزة</option><?php foreach ($devices as $device): ?><option value="<?= e((string) $device['id']) ?>" <?= $filters['device_id'] === (int) $device['id'] ? 'selected' : '' ?>><?= e($device['name']) ?></option><?php endforeach; ?></select></label>
        <label><span>المبنى</span><select name="building_id"><option value="0">كل المباني</option><?php foreach ($buildings as $building): ?><option value="<?= e((string) $building['id']) ?>" <?= $filters['building_id'] === (int) $building['id'] ? 'selected' : '' ?>><?= e($building['name']) ?></option><?php endforeach; ?></select></label>
        <label><span>فئة الموظف</span><select name="employee_type"><option value="">كل الفئات</option><option value="driver" <?= $filters['employee_type'] === 'driver' ? 'selected' : '' ?>>السواق</option><option value="teaching" <?= $filters['employee_type'] === 'teaching' ? 'selected' : '' ?>>المحاضرون والإداريون</option></select></label>
        <label><span>نوع الحركة</span><select name="event_type"><option value="">كل الحركات</option><option value="in" <?= $filters['event_type'] === 'in' ? 'selected' : '' ?>>دخول</option><option value="out" <?= $filters['event_type'] === 'out' ? 'selected' : '' ?>>خروج</option><option value="auto" <?= $filters['event_type'] === 'auto' ? 'selected' : '' ?>>تلقائي</option></select></label>
        <label><span>حالة المطابقة</span><select name="processing_status"><option value="">كل الحالات</option><option value="processed" <?= $filters['processing_status'] === 'processed' ? 'selected' : '' ?>>تمت المطابقة</option><option value="pending" <?= $filters['processing_status'] === 'pending' ? 'selected' : '' ?>>قيد المعالجة</option><option value="rejected" <?= $filters['processing_status'] === 'rejected' ? 'selected' : '' ?>>تحتاج مطابقة</option></select></label>
        <div class="attendance-filter-buttons"><button class="btn btn-primary" type="submit">استعلام</button><a class="btn btn-light" href="<?= url('modules/hr/attendance_report.php') ?>">إعادة تعيين</a></div>
    </form>
</section>

<section class="attendance-report-summary">
    <article><span>إجمالي البصمات</span><strong><?= e((string) $summary['total_count']) ?></strong><small><?= e(attendance_report_period_label($filters)) ?></small></article>
    <article><span>الموظفون</span><strong><?= e((string) $summary['employees_count']) ?></strong><small>موظف مطابق ضمن الكشف</small></article>
    <article class="is-entry"><span>الدخول المعتمد</span><strong><?= e((string) $summary['accepted_in_count']) ?></strong><small>أول بصمة في اليوم</small></article>
    <article class="is-exit"><span>الخروج المعتمد</span><strong><?= e((string) $summary['accepted_out_count']) ?></strong><small>آخر بصمة في اليوم</small></article>
    <article class="is-review"><span>وسطية / مراجعة</span><strong><?= e((string) ($summary['ignored_count'] + $summary['pending_count'] + $summary['rejected_count'])) ?></strong><small>محفوظة وغير محتسبة أو غير مطابقة</small></article>
</section>

<section class="card attendance-report-results attendance-daily-results">
    <div class="card-header"><div><h2>ملخص الحضور اليومي المعتمد</h2><p>يجمع حركة الموظف من كل الأجهزة والمباني وفق ID البصمة الموحد.</p></div><a class="btn btn-light btn-sm" href="<?= url('modules/hr/attendance_leave_report.php') ?>">كشف الحضور والغياب</a></div>
    <div class="table-responsive"><table class="table attendance-report-table"><thead><tr><th>التاريخ</th><th>الموظف</th><th>الفئة</th><th>أول دخول</th><th>جهاز الدخول</th><th>آخر خروج</th><th>جهاز الخروج</th><th>مدة الدوام</th><th>البصمات</th><th>الوسطية المهملة</th><th>الحالة</th></tr></thead><tbody>
    <?php foreach ($dailyRows as $day): ?>
        <tr>
            <td class="nowrap"><?= e(short_date($day['attendance_date'])) ?></td>
            <td><strong><?= e($day['full_name']) ?></strong><small class="ltr-cell"><?= e($day['biometric_code'] ?: $day['employee_code']) ?></small></td>
            <td><?= e(hr_employee_type_label($day['employee_type'])) ?></td>
            <td class="ltr-cell"><?= e($day['first_in'] ? date('H:i:s', strtotime((string) $day['first_in'])) : '-') ?></td>
            <td><strong><?= e($day['entry_building_name'] ?: '-') ?></strong><small><?= e($day['entry_device_name'] ?: '-') ?></small></td>
            <td class="ltr-cell"><?= e($day['last_out'] ? date('H:i:s', strtotime((string) $day['last_out'])) : '-') ?></td>
            <td><strong><?= e($day['exit_building_name'] ?: '-') ?></strong><small><?= e($day['exit_device_name'] ?: '-') ?></small></td>
            <td><?= e(sprintf('%02d:%02d', intdiv((int) $day['span_minutes'], 60), (int) $day['span_minutes'] % 60)) ?></td>
            <td><?= e((string) $day['punches_count']) ?></td>
            <td><?= e((string) $day['ignored_punches_count']) ?></td>
            <td><span class="badge <?= $day['attendance_status'] === 'present' ? 'badge-success' : 'badge-warning' ?>"><?= e($day['attendance_status'] === 'present' ? 'حاضر' : 'بصمة ناقصة') ?></span></td>
        </tr>
    <?php endforeach; ?>
    <?php if (!$dailyRows): ?><tr><td colspan="11"><div class="empty-state">لا توجد أيام حضور معالجة ضمن الفترة المحددة.</div></td></tr><?php endif; ?>
    </tbody></table></div>
</section>

<section class="card attendance-report-results">
    <div class="card-header"><div><h2>تفاصيل سجل البصمات</h2><p><?= e(attendance_report_period_label($filters)) ?><?= $filters['employee_name'] !== '' ? ' · ' . e($filters['employee_name']) : '' ?></p></div><span class="attendance-page-count">صفحة <?= e((string) $page) ?> من <?= e((string) $totalPages) ?></span></div>
    <div class="table-responsive">
        <table class="table attendance-report-table">
            <thead><tr><th>ت</th><th>التاريخ</th><th>الوقت</th><th>الموظف</th><th>رقم البصمة</th><th>المبنى</th><th>الجهاز</th><th>الحركة الواردة</th><th>الاحتساب اليومي</th><th>طريقة التحقق</th><th>الحالة</th><th>الملاحظة</th></tr></thead>
            <tbody>
            <?php foreach ($rows as $index => $row): ?>
                <?php $timestamp = strtotime((string) $row['event_at']); ?>
                <tr>
                    <td><?= e((string) ((($page - 1) * $perPage) + $index + 1)) ?></td>
                    <td class="nowrap"><?= e(date('Y/m/d', $timestamp)) ?></td>
                    <td class="nowrap ltr-cell"><?= e(date('H:i:s', $timestamp)) ?></td>
                    <td><strong><?= e($row['employee_name'] ?: 'بانتظار المطابقة') ?></strong><?php if (!empty($row['job_title'])): ?><small><?= e($row['job_title']) ?></small><?php endif; ?></td>
                    <td class="ltr-cell"><?= e($row['biometric_code'] ?: $row['source_biometric_code'] ?: '-') ?></td>
                    <td><?= e($row['building_name'] ?: '-') ?></td>
                    <td><strong><?= e($row['device_name']) ?></strong><small class="ltr-cell"><?= e($row['device_code']) ?></small></td>
                    <td><span class="attendance-event attendance-event-<?= e($row['event_type']) ?>"><?= e(attendance_event_type_label((string) $row['event_type'])) ?></span></td>
                    <td><span class="badge <?= $row['daily_role'] === 'ignored' ? 'badge-muted' : ($row['daily_role'] === 'last_out' ? 'badge-info' : 'badge-success') ?>"><?= e(attendance_daily_role_label($row['daily_role'])) ?></span></td>
                    <td><?= e(attendance_verification_label($row['verification_method'])) ?></td>
                    <td><span class="badge <?= $row['processing_status'] === 'processed' ? 'badge-success' : ($row['processing_status'] === 'rejected' ? 'badge-danger' : 'badge-warning') ?>"><?= e(attendance_processing_status_label((string) $row['processing_status'])) ?></span></td>
                    <td class="attendance-note"><?= e($row['error_message'] ?: '-') ?></td>
                </tr>
            <?php endforeach; ?>
            <?php if (!$rows): ?><tr><td colspan="12"><div class="empty-state"><strong>لا توجد بصمات</strong><span>غيّر الاسم أو الفترة أو حالة المطابقة ثم أعد الاستعلام.</span></div></td></tr><?php endif; ?>
            </tbody>
        </table>
    </div>
    <?php if ($totalPages > 1): ?>
        <nav class="attendance-report-pagination" aria-label="صفحات كشف البصمة">
            <?php if ($page > 1): ?><a href="<?= e($queryUrl(['page' => $page - 1])) ?>">السابق</a><?php endif; ?>
            <?php for ($number = max(1, $page - 2); $number <= min($totalPages, $page + 2); $number++): ?><a class="<?= $number === $page ? 'active' : '' ?>" href="<?= e($queryUrl(['page' => $number])) ?>"><?= e((string) $number) ?></a><?php endfor; ?>
            <?php if ($page < $totalPages): ?><a href="<?= e($queryUrl(['page' => $page + 1])) ?>">التالي</a><?php endif; ?>
        </nav>
    <?php endif; ?>
</section>
<?php include BASE_PATH . '/includes/footer.php'; ?>
