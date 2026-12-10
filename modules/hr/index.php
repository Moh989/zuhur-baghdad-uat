<?php
require_once __DIR__ . '/../../core/bootstrap.php';
require_login();
require_any_permission(['hr.view', 'hr.manage', 'hr.payroll']);

$pageTitle = 'الموارد البشرية';
$activePage = 'hr';
$breadcrumb = ['الموارد البشرية', 'الموظفون'];

if (!$pdo instanceof PDO) {
    include BASE_PATH . '/includes/header.php';
    include BASE_PATH . '/includes/footer.php';
    exit;
}

hr_ensure_schema($pdo);

$query = clean_string($_GET['q'] ?? '');
$type = in_array($_GET['type'] ?? '', ['teaching', 'driver'], true) ? (string) $_GET['type'] : '';
$status = in_array($_GET['status'] ?? '', ['active', 'inactive'], true) ? (string) $_GET['status'] : '';
$schoolId = max(0, (int) ($_GET['school_id'] ?? 0));
$where = ['employees.deleted_at IS NULL'];
$params = [];
if ($query !== '') {
    $where[] = '(employees.full_name LIKE ? OR employees.employee_code LIKE ? OR employees.national_id LIKE ? OR employees.bank_account_number LIKE ?)';
    array_push($params, "%{$query}%", "%{$query}%", "%{$query}%", "%{$query}%");
}
if ($type !== '') {
    $where[] = 'employees.employee_type = ?';
    $params[] = $type;
}
if ($status !== '') {
    $where[] = 'employees.status = ?';
    $params[] = $status;
}
if ($schoolId > 0) {
    $where[] = 'employees.school_id = ?';
    $params[] = $schoolId;
}

$employees = fetch_all(
    $pdo,
    'SELECT employees.*, schools.name AS school_name FROM employees LEFT JOIN schools ON schools.id = employees.school_id WHERE '
        . implode(' AND ', $where) . ' ORDER BY employees.status, employees.employee_type, employees.full_name',
    $params
);
$schools = fetch_all($pdo, "SELECT id, name FROM schools WHERE deleted_at IS NULL AND status = 'active' ORDER BY sort_order, name");
$stats = fetch_one($pdo, "SELECT COUNT(*) total, SUM(employee_type='teaching') teaching_count, SUM(employee_type='driver') driver_count, SUM(status='active') active_count FROM employees WHERE deleted_at IS NULL") ?: [];

include BASE_PATH . '/includes/header.php';
?>
<section class="stats-grid hr-stats">
    <article class="stat-card"><span>إجمالي الموظفين</span><strong><?= e((string) ($stats['total'] ?? 0)) ?></strong></article>
    <article class="stat-card"><span>الكادر التدريسي</span><strong><?= e((string) ($stats['teaching_count'] ?? 0)) ?></strong></article>
    <article class="stat-card"><span>السائقون</span><strong><?= e((string) ($stats['driver_count'] ?? 0)) ?></strong></article>
    <article class="stat-card"><span>الموظفون النشطون</span><strong><?= e((string) ($stats['active_count'] ?? 0)) ?></strong></article>
</section>

<section class="card">
    <div class="card-header"><div><h2>سجل الموظفين</h2><p>الكادر التدريسي والسائقون ضمن سجل إداري مستقل عن الحسابات.</p></div><div class="action-group"><?php if (can_any(['hr.attendance', 'hr.manage'])): ?><a class="btn btn-light" href="<?= url('modules/hr/attendance_calendar.php') ?>">الدوام والإجازات</a><?php endif; ?><?php if (can('hr.payroll')): ?><a class="btn btn-light" href="<?= url('modules/hr/payroll.php') ?>">احتساب الرواتب</a><?php endif; ?><?php if (can('hr.manage')): ?><a class="btn btn-primary" href="<?= url('modules/hr/create.php') ?>">إضافة موظف</a><?php endif; ?></div></div>
    <form method="get" class="filter-grid hr-filter-grid">
        <label><span>بحث</span><input type="search" name="q" value="<?= e($query) ?>" placeholder="الاسم، الرقم الوظيفي، الهوية أو الحساب"></label>
        <label><span>نوع الموظف</span><select name="type"><option value="">الكل</option><option value="teaching" <?= $type === 'teaching' ? 'selected' : '' ?>>كادر تدريسي</option><option value="driver" <?= $type === 'driver' ? 'selected' : '' ?>>سائق</option></select></label>
        <label><span>المدرسة</span><select name="school_id"><option value="0">كل المدارس</option><?php foreach ($schools as $school): ?><option value="<?= e((string) $school['id']) ?>" <?= $schoolId === (int) $school['id'] ? 'selected' : '' ?>><?= e($school['name']) ?></option><?php endforeach; ?></select></label>
        <label><span>الحالة</span><select name="status"><option value="">الكل</option><option value="active" <?= $status === 'active' ? 'selected' : '' ?>>نشط</option><option value="inactive" <?= $status === 'inactive' ? 'selected' : '' ?>>غير نشط</option></select></label>
        <div class="form-actions"><button class="btn btn-primary" type="submit">بحث</button><a class="btn btn-light" href="<?= url('modules/hr/index.php') ?>">إعادة تعيين</a></div>
    </form>
    <div class="table-responsive"><table class="table" id="employeesTable" data-table data-page-size="15">
        <thead><tr><th>الرقم الوظيفي</th><th>اسم الموظف</th><th>النوع</th><th>العنوان الوظيفي</th><th>المدرسة</th><th>الحساب المصرفي</th><th>الراتب الشهري</th><th>الدوام</th><th>الحالة</th><th>الإجراءات</th></tr></thead>
        <tbody><?php foreach ($employees as $employee): ?><tr>
            <td><strong><?= e($employee['employee_code']) ?></strong></td><td><?= e($employee['full_name']) ?></td><td><span class="badge <?= $employee['employee_type'] === 'driver' ? 'badge-info' : 'badge-success' ?>"><?= e(hr_employee_type_label($employee['employee_type'])) ?></span></td><td><?= e($employee['job_title']) ?></td><td><?= e($employee['school_name'] ?: '-') ?></td><td class="ltr-cell"><?= e($employee['bank_account_number']) ?></td><td><?= money_iqd($employee['monthly_salary']) ?></td>
            <td><?php if ($employee['employee_type'] === 'driver'): ?><small><?= e(substr((string) $employee['first_shift_start'], 0, 5)) ?>–<?= e(substr((string) $employee['first_shift_end'], 0, 5)) ?><br><?= e(substr((string) $employee['second_shift_start'], 0, 5)) ?>–<?= e(substr((string) $employee['second_shift_end'], 0, 5)) ?></small><?php else: ?><span class="muted">دوام تدريسي</span><?php endif; ?></td>
            <td><?= status_badge($employee['status']) ?></td><td class="table-actions"><?php if (can('hr.manage')): ?><a class="btn btn-light btn-sm" href="<?= url('modules/hr/create.php?id=' . (int) $employee['id']) ?>">تعديل</a><?php endif; ?></td>
        </tr><?php endforeach; ?><?php if (!$employees): ?><tr><td colspan="10"><div class="empty-state">لا توجد بيانات موظفين مطابقة.</div></td></tr><?php endif; ?></tbody>
    </table></div><div class="pagination" data-table-pagination="employeesTable"></div>
</section>
<?php include BASE_PATH . '/includes/footer.php'; ?>
