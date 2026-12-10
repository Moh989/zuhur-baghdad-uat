<?php
require_once __DIR__ . '/../../core/bootstrap.php';
require_login();
require_any_permission(['hr.attendance', 'hr.manage']);

$pageTitle = 'الدوام والإجازات';
$activePage = 'hr';
$breadcrumb = ['الموارد البشرية', 'الدوام والإجازات'];

if (!$pdo instanceof PDO) {
    include BASE_PATH . '/includes/header.php';
    include BASE_PATH . '/includes/footer.php';
    exit;
}

attendance_ensure_schema($pdo);

$validDate = static function (mixed $value, string $label): string {
    $date = trim((string) $value);
    $parsed = DateTimeImmutable::createFromFormat('!Y-m-d', $date);
    if (!$parsed || $parsed->format('Y-m-d') !== $date) {
        throw new RuntimeException($label . ' غير صحيح.');
    }
    return $date;
};

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    require_csrf();
    try {
        $action = (string) ($_POST['action'] ?? '');
        $userId = (int) ($_SESSION['user_id'] ?? 0);

        if ($action === 'save_holiday') {
            $date = $validDate($_POST['holiday_date'] ?? '', 'تاريخ العطلة');
            $name = clean_string($_POST['holiday_name'] ?? '');
            $notes = clean_string($_POST['notes'] ?? '');
            if ($name === '') {
                throw new RuntimeException('اكتب اسم العطلة الرسمية.');
            }
            $existing = fetch_one($pdo, 'SELECT * FROM hr_holidays WHERE holiday_date=? LIMIT 1', [$date]);
            if ($existing) {
                $pdo->prepare('UPDATE hr_holidays SET name=?,notes=?,created_by=?,deleted_at=NULL,updated_at=NOW() WHERE id=?')
                    ->execute([$name, $notes ?: null, $userId, (int) $existing['id']]);
                $holidayId = (int) $existing['id'];
            } else {
                $pdo->prepare('INSERT INTO hr_holidays (holiday_date,name,notes,created_by,created_at) VALUES (?,?,?,?,NOW())')
                    ->execute([$date, $name, $notes ?: null, $userId]);
                $holidayId = (int) $pdo->lastInsertId();
            }
            log_audit($pdo, 'save_hr_holiday', 'hr_holidays', $holidayId, $existing ?: null, ['holiday_date' => $date, 'name' => $name]);
            set_flash('success', 'تم اعتماد العطلة ولن تُحسب غياباً.');
        } elseif ($action === 'delete_holiday') {
            $holidayId = max(0, (int) ($_POST['holiday_id'] ?? 0));
            $holiday = fetch_one($pdo, 'SELECT * FROM hr_holidays WHERE id=? AND deleted_at IS NULL', [$holidayId]);
            if (!$holiday) {
                throw new RuntimeException('العطلة المطلوبة غير موجودة.');
            }
            $pdo->prepare('UPDATE hr_holidays SET deleted_at=NOW(),updated_at=NOW() WHERE id=?')->execute([$holidayId]);
            log_audit($pdo, 'delete_hr_holiday', 'hr_holidays', $holidayId, $holiday, ['deleted' => true]);
            set_flash('success', 'تم حذف العطلة من تقويم الدوام.');
        } elseif ($action === 'save_leave') {
            $employeeId = max(0, (int) ($_POST['employee_id'] ?? 0));
            $dateFrom = $validDate($_POST['date_from'] ?? '', 'تاريخ بداية الإجازة');
            $dateTo = $validDate($_POST['date_to'] ?? '', 'تاريخ نهاية الإجازة');
            $leaveType = in_array($_POST['leave_type'] ?? '', ['paid', 'unpaid', 'sick', 'other'], true)
                ? (string) $_POST['leave_type']
                : 'paid';
            $notes = clean_string($_POST['notes'] ?? '');
            if ($dateTo < $dateFrom) {
                throw new RuntimeException('تاريخ نهاية الإجازة يجب ألا يسبق تاريخ البداية.');
            }
            $employee = fetch_one($pdo, 'SELECT id,full_name FROM employees WHERE id=? AND deleted_at IS NULL', [$employeeId]);
            if (!$employee) {
                throw new RuntimeException('اختر موظفاً صحيحاً.');
            }
            $overlap = (int) fetch_value(
                $pdo,
                "SELECT COUNT(*) FROM employee_leaves
                 WHERE employee_id=? AND status IN ('approved','pending') AND deleted_at IS NULL
                   AND date_from<=? AND date_to>=?",
                [$employeeId, $dateTo, $dateFrom],
                0
            );
            if ($overlap > 0) {
                throw new RuntimeException('توجد إجازة مسجلة لهذا الموظف ضمن الفترة نفسها.');
            }
            $pdo->prepare(
                "INSERT INTO employee_leaves
                 (employee_id,date_from,date_to,leave_type,status,notes,created_by,approved_by,created_at)
                 VALUES (?,?,?,?,'approved',?,?,?,NOW())"
            )->execute([$employeeId, $dateFrom, $dateTo, $leaveType, $notes ?: null, $userId, $userId]);
            $leaveId = (int) $pdo->lastInsertId();
            log_audit($pdo, 'create_employee_leave', 'employee_leaves', $leaveId, null, [
                'employee_id' => $employeeId,
                'employee_name' => $employee['full_name'],
                'date_from' => $dateFrom,
                'date_to' => $dateTo,
                'leave_type' => $leaveType,
            ]);
            set_flash('success', 'تم اعتماد إجازة الموظف وإضافتها إلى احتساب البصمة.');
        } elseif ($action === 'delete_leave') {
            $leaveId = max(0, (int) ($_POST['leave_id'] ?? 0));
            $leave = fetch_one($pdo, 'SELECT * FROM employee_leaves WHERE id=? AND deleted_at IS NULL', [$leaveId]);
            if (!$leave) {
                throw new RuntimeException('الإجازة المطلوبة غير موجودة.');
            }
            $pdo->prepare("UPDATE employee_leaves SET status='rejected',deleted_at=NOW(),updated_at=NOW() WHERE id=?")
                ->execute([$leaveId]);
            log_audit($pdo, 'cancel_employee_leave', 'employee_leaves', $leaveId, $leave, ['status' => 'rejected']);
            set_flash('success', 'تم إلغاء الإجازة.');
        } else {
            throw new RuntimeException('نوع العملية غير صحيح.');
        }
    } catch (Throwable $exception) {
        set_flash('danger', safe_exception_message($exception, 'تعذر حفظ إعدادات الدوام.'));
    }
    redirect('modules/hr/attendance_calendar.php');
}

$employees = fetch_all(
    $pdo,
    "SELECT id,employee_code,full_name,employee_type
     FROM employees WHERE deleted_at IS NULL AND status='active'
     ORDER BY employee_type,full_name"
);
$holidays = fetch_all(
    $pdo,
    "SELECT hr_holidays.*,users.name AS creator_name
     FROM hr_holidays
     LEFT JOIN users ON users.id=hr_holidays.created_by
     WHERE hr_holidays.deleted_at IS NULL
     ORDER BY hr_holidays.holiday_date DESC LIMIT 100"
);
$leaves = fetch_all(
    $pdo,
    "SELECT employee_leaves.*,employees.full_name,employees.employee_code,users.name AS approver_name
     FROM employee_leaves
     INNER JOIN employees ON employees.id=employee_leaves.employee_id
     LEFT JOIN users ON users.id=employee_leaves.approved_by
     WHERE employee_leaves.deleted_at IS NULL
     ORDER BY employee_leaves.date_from DESC,employee_leaves.id DESC LIMIT 150"
);
$leaveLabels = [
    'paid' => 'إجازة مدفوعة',
    'unpaid' => 'إجازة بدون راتب',
    'sick' => 'إجازة مرضية',
    'other' => 'إجازة أخرى',
];

include BASE_PATH . '/includes/header.php';
?>
<section class="attendance-calendar-intro">
    <div>
        <span>مرجع احتساب الرواتب</span>
        <h2>تقويم الدوام والإجازات</h2>
        <p>العطلة والإجازة المدفوعة لا تُحسبان غياباً، أما الإجازة بدون راتب فتدخل ضمن أيام الخصم.</p>
    </div>
    <a class="btn btn-light" href="<?= url('modules/hr/payroll.php') ?>">احتساب الرواتب</a>
</section>

<div class="attendance-calendar-layout">
    <section class="card">
        <div class="card-header"><div><h2>إضافة عطلة رسمية</h2><p>تُطبق على جميع الموظفين في التاريخ المحدد.</p></div></div>
        <form method="post" class="form-grid">
            <?= csrf_field() ?><input type="hidden" name="action" value="save_holiday">
            <label><span>التاريخ</span><input type="date" name="holiday_date" required></label>
            <label><span>اسم العطلة</span><input name="holiday_name" placeholder="مثال: عطلة رسمية" required></label>
            <label class="full"><span>ملاحظات</span><input name="notes" placeholder="اختياري"></label>
            <div class="form-actions"><button class="btn btn-primary" type="submit">اعتماد العطلة</button></div>
        </form>
    </section>

    <section class="card">
        <div class="card-header"><div><h2>إجازة موظف</h2><p>تظهر مباشرة في نتيجة السحب من البصمة.</p></div></div>
        <form method="post" class="form-grid">
            <?= csrf_field() ?><input type="hidden" name="action" value="save_leave">
            <label class="full"><span>الموظف</span><select name="employee_id" required><option value="">اختر الموظف</option><?php foreach ($employees as $employee): ?><option value="<?= e((string) $employee['id']) ?>"><?= e($employee['full_name'] . ' - ' . $employee['employee_code']) ?></option><?php endforeach; ?></select></label>
            <label><span>من تاريخ</span><input type="date" name="date_from" required></label>
            <label><span>إلى تاريخ</span><input type="date" name="date_to" required></label>
            <label><span>نوع الإجازة</span><select name="leave_type"><option value="paid">مدفوعة</option><option value="sick">مرضية</option><option value="unpaid">بدون راتب</option><option value="other">أخرى</option></select></label>
            <label><span>ملاحظات</span><input name="notes" placeholder="اختياري"></label>
            <div class="form-actions"><button class="btn btn-primary" type="submit">اعتماد الإجازة</button></div>
        </form>
    </section>
</div>

<section class="card attendance-calendar-table">
    <div class="card-header"><div><h2>العطل الرسمية</h2><p><?= e((string) count($holidays)) ?> عطلة مسجلة</p></div></div>
    <div class="table-responsive"><table class="table"><thead><tr><th>التاريخ</th><th>العطلة</th><th>الملاحظات</th><th>الموظف المنظم</th><th>الإجراء</th></tr></thead><tbody>
    <?php foreach ($holidays as $holiday): ?><tr><td><?= e(short_date($holiday['holiday_date'])) ?></td><td><strong><?= e($holiday['name']) ?></strong></td><td><?= e($holiday['notes'] ?: '-') ?></td><td><?= e($holiday['creator_name'] ?: '-') ?></td><td><form method="post" data-confirm="حذف هذه العطلة من تقويم الدوام؟"><?= csrf_field() ?><input type="hidden" name="action" value="delete_holiday"><input type="hidden" name="holiday_id" value="<?= e((string) $holiday['id']) ?>"><button class="btn btn-danger btn-sm" type="submit">حذف</button></form></td></tr><?php endforeach; ?>
    <?php if (!$holidays): ?><tr><td colspan="5"><div class="empty-state">لا توجد عطل رسمية مسجلة.</div></td></tr><?php endif; ?>
    </tbody></table></div>
</section>

<section class="card attendance-calendar-table">
    <div class="card-header"><div><h2>إجازات الموظفين</h2><p><?= e((string) count($leaves)) ?> إجازة معتمدة</p></div></div>
    <div class="table-responsive"><table class="table"><thead><tr><th>الموظف</th><th>النوع</th><th>من</th><th>إلى</th><th>الملاحظات</th><th>المعتمد</th><th>الإجراء</th></tr></thead><tbody>
    <?php foreach ($leaves as $leave): ?><tr><td><strong><?= e($leave['full_name']) ?></strong><small><?= e($leave['employee_code']) ?></small></td><td><span class="badge <?= $leave['leave_type'] === 'unpaid' ? 'badge-danger' : 'badge-success' ?>"><?= e($leaveLabels[$leave['leave_type']] ?? 'إجازة') ?></span></td><td><?= e(short_date($leave['date_from'])) ?></td><td><?= e(short_date($leave['date_to'])) ?></td><td><?= e($leave['notes'] ?: '-') ?></td><td><?= e($leave['approver_name'] ?: '-') ?></td><td><form method="post" data-confirm="إلغاء إجازة هذا الموظف؟"><?= csrf_field() ?><input type="hidden" name="action" value="delete_leave"><input type="hidden" name="leave_id" value="<?= e((string) $leave['id']) ?>"><button class="btn btn-danger btn-sm" type="submit">إلغاء</button></form></td></tr><?php endforeach; ?>
    <?php if (!$leaves): ?><tr><td colspan="7"><div class="empty-state">لا توجد إجازات معتمدة.</div></td></tr><?php endif; ?>
    </tbody></table></div>
</section>
<?php include BASE_PATH . '/includes/footer.php'; ?>
