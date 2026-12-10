<?php
require_once __DIR__ . '/../../core/bootstrap.php';
require_login();
require_permission('hr.manage');

$pageTitle = 'إضافة موظف';
$activePage = 'hr';
$breadcrumb = ['الموارد البشرية', 'إضافة موظف'];

if (!$pdo instanceof PDO) {
    include BASE_PATH . '/includes/header.php';
    include BASE_PATH . '/includes/footer.php';
    exit;
}
attendance_ensure_schema($pdo);

$employeeId = max(0, (int) ($_GET['id'] ?? $_POST['employee_id'] ?? 0));
$employee = $employeeId > 0 ? fetch_one($pdo, 'SELECT * FROM employees WHERE id = ? AND deleted_at IS NULL', [$employeeId]) : null;
if ($employeeId > 0 && !$employee) {
    set_flash('danger', 'الموظف المطلوب غير موجود.');
    redirect('modules/hr/index.php');
}
$selectedWorkdays = attendance_employee_workday_numbers($pdo, $employee);

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    require_csrf();
    try {
        $type = in_array($_POST['employee_type'] ?? '', ['teaching', 'driver'], true) ? (string) $_POST['employee_type'] : '';
        $fullName = clean_string($_POST['full_name'] ?? '');
        $biometricCode = substr(trim((string) ($_POST['biometric_code'] ?? '')), 0, 80);
        $address = clean_string($_POST['address'] ?? '');
        $nationalId = clean_string($_POST['national_id'] ?? '');
        $bankAccount = clean_string($_POST['bank_account_number'] ?? '');
        $jobTitle = clean_string($_POST['job_title'] ?? '');
        $salary = normalize_amount($_POST['monthly_salary'] ?? 0);
        $schoolId = (int) ($_POST['school_id'] ?? 0) ?: null;
        $status = ($_POST['status'] ?? 'active') === 'inactive' ? 'inactive' : 'active';
        $workdays = array_values(array_unique(array_filter(
            array_map('intval', (array) ($_POST['work_days'] ?? [])),
            static fn(int $weekday): bool => $weekday >= 1 && $weekday <= 7
        )));
        if ($type === '' || $fullName === '' || $address === '' || $nationalId === '' || $bankAccount === '' || $jobTitle === '') {
            throw new RuntimeException('أكمل جميع الحقول الأساسية للموظف.');
        }
        if ($salary <= 0) {
            throw new RuntimeException('الراتب الشهري يجب أن يكون أكبر من صفر.');
        }
        $shiftValues = [];
        foreach (['first_shift_start', 'first_shift_end', 'second_shift_start', 'second_shift_end'] as $field) {
            $shiftValues[$field] = $type === 'driver' ? trim((string) ($_POST[$field] ?? '')) : null;
            if ($type === 'driver' && $shiftValues[$field] === '') {
                throw new RuntimeException('حدد وقت بداية ونهاية الشفت الأول والثاني للسائق.');
            }
        }
        $duplicate = (int) fetch_value($pdo, 'SELECT COUNT(*) FROM employees WHERE national_id = ? AND id <> ? AND deleted_at IS NULL', [$nationalId, $employeeId], 0);
        if ($duplicate > 0) {
            throw new RuntimeException('رقم الهوية الوطنية مسجل لموظف آخر.');
        }
        if ($biometricCode !== '' && (int) fetch_value($pdo, 'SELECT COUNT(*) FROM employees WHERE biometric_code=? AND id<>? AND deleted_at IS NULL', [$biometricCode, $employeeId], 0) > 0) {
            throw new RuntimeException('رقم الموظف في جهاز البصمة مرتبط بموظف آخر.');
        }

        $pdo->beginTransaction();
        if ($employee) {
            $pdo->prepare(
                'UPDATE employees SET biometric_code=?, employee_type=?, school_id=?, full_name=?, address=?, national_id=?, bank_account_number=?, job_title=?, phone=?, hire_date=?, monthly_salary=?, first_shift_start=?, first_shift_end=?, second_shift_start=?, second_shift_end=?, status=?, notes=?, updated_at=NOW() WHERE id=?'
            )->execute([$biometricCode ?: null, $type, $schoolId, $fullName, $address, $nationalId, $bankAccount, $jobTitle, clean_string($_POST['phone'] ?? '') ?: null, $_POST['hire_date'] ?: null, $salary, $shiftValues['first_shift_start'], $shiftValues['first_shift_end'], $shiftValues['second_shift_start'], $shiftValues['second_shift_end'], $status, clean_string($_POST['notes'] ?? ''), $employeeId]);
            log_audit($pdo, 'update_hr_employee', 'employees', $employeeId, $employee, ['full_name' => $fullName, 'employee_type' => $type, 'monthly_salary' => $salary]);
            $message = 'تم تحديث معلومات الموظف.';
        } else {
            $employeeCode = next_serial($pdo, 'employees', 'employee_code', 'EMP');
            $pdo->prepare(
                'INSERT INTO employees (employee_code,biometric_code,employee_type,school_id,full_name,address,national_id,bank_account_number,job_title,phone,hire_date,monthly_salary,first_shift_start,first_shift_end,second_shift_start,second_shift_end,status,notes,created_by,created_at) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,NOW())'
            )->execute([$employeeCode, $biometricCode ?: null, $type, $schoolId, $fullName, $address, $nationalId, $bankAccount, $jobTitle, clean_string($_POST['phone'] ?? '') ?: null, $_POST['hire_date'] ?: null, $salary, $shiftValues['first_shift_start'], $shiftValues['first_shift_end'], $shiftValues['second_shift_start'], $shiftValues['second_shift_end'], $status, clean_string($_POST['notes'] ?? ''), (int) $_SESSION['user_id']]);
            $employeeId = (int) $pdo->lastInsertId();
            log_audit($pdo, 'create_hr_employee', 'employees', $employeeId, null, ['employee_code' => $employeeCode, 'full_name' => $fullName, 'employee_type' => $type]);
            $message = 'تمت إضافة الموظف بنجاح.';
        }
        attendance_save_employee_schedule($pdo, $employeeId, $workdays, $type, $shiftValues);
        $pdo->commit();
        if ($biometricCode !== '' && database_table_exists($pdo, 'attendance_raw_events')) {
            try {
                $pdo->prepare(
                    "UPDATE attendance_raw_events
                     SET processing_status='pending', error_message=NULL, processed_at=NULL, updated_at=NOW()
                     WHERE processing_status='rejected'
                       AND (employee_code=? OR biometric_code=?)"
                )->execute([$biometricCode, $biometricCode]);
                $attendanceResult = attendance_process_pending($pdo, 5000);
                if ((int) $attendanceResult['processed'] > 0) {
                    $message .= ' وتم ربط ' . (int) $attendanceResult['processed'] . ' بصمة تلقائياً.';
                }
            } catch (Throwable $attendanceException) {
                error_log('[attendance-employee-match] ' . $attendanceException->getMessage());
                $message .= ' تم حفظ الموظف، وتحتاج البصمات القديمة إلى الضغط على معالجة الآن.';
            }
        }
        set_flash('success', $message);
        redirect('modules/hr/index.php');
    } catch (Throwable $exception) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        set_flash('danger', 'تعذر حفظ الموظف: ' . safe_exception_message($exception));
        redirect('modules/hr/create.php' . ($employeeId > 0 ? '?id=' . $employeeId : ''));
    }
}

$schools = fetch_all($pdo, "SELECT id,name FROM schools WHERE deleted_at IS NULL AND status='active' ORDER BY sort_order,name");
$value = static fn(string $key, mixed $default = ''): mixed => $employee[$key] ?? $default;
$pageTitle = $employee ? 'تعديل موظف' : 'إضافة موظف';
include BASE_PATH . '/includes/header.php';
?>
<section class="card hr-employee-form-card">
    <div class="card-header"><div><h2><?= e($pageTitle) ?></h2><p>هذه البيانات إدارية وتُستخدم في كشوف الرواتب فقط.</p></div><a class="btn btn-light" href="<?= url('modules/hr/index.php') ?>">رجوع</a></div>
    <form method="post" class="form-grid" id="hrEmployeeForm">
        <?= csrf_field() ?><?php if ($employee): ?><input type="hidden" name="employee_id" value="<?= e((string) $employee['id']) ?>"><?php endif; ?>
        <label><span>نوع الموظف</span><select name="employee_type" id="hrEmployeeType" required><option value="teaching" <?= $value('employee_type', 'teaching') === 'teaching' ? 'selected' : '' ?>>كادر تدريسي</option><option value="driver" <?= $value('employee_type') === 'driver' ? 'selected' : '' ?>>سائق</option></select></label>
        <label><span>الاسم الكامل</span><input name="full_name" value="<?= e($value('full_name')) ?>" required></label>
        <label><span>رقم الموظف في جهاز البصمة</span><input name="biometric_code" value="<?= e($value('biometric_code')) ?>" dir="ltr" placeholder="PIN / User ID"><small>يجب أن يطابق الرقم المسجل داخل جهاز البصمة.</small></label>
        <label><span>العنوان الوظيفي</span><input name="job_title" value="<?= e($value('job_title')) ?>" placeholder="مدرس، معاون، سائق..." required></label>
        <label><span>المدرسة</span><select name="school_id"><option value="">غير محددة</option><?php foreach ($schools as $school): ?><option value="<?= e((string) $school['id']) ?>" <?= (int) $value('school_id') === (int) $school['id'] ? 'selected' : '' ?>><?= e($school['name']) ?></option><?php endforeach; ?></select></label>
        <label class="full"><span>العنوان</span><input name="address" value="<?= e($value('address')) ?>" required></label>
        <label><span>رقم الهوية الوطنية</span><input name="national_id" value="<?= e($value('national_id')) ?>" required></label>
        <label><span>رقم الحساب المصرفي</span><input name="bank_account_number" value="<?= e($value('bank_account_number')) ?>" dir="ltr" required></label>
        <label><span>رقم الهاتف</span><input name="phone" value="<?= e($value('phone')) ?>" inputmode="tel"></label>
        <label><span>تاريخ المباشرة</span><input type="date" name="hire_date" value="<?= e($value('hire_date')) ?>"></label>
        <label><span>الراتب الشهري</span><input name="monthly_salary" value="<?= e(iqd_number($value('monthly_salary', 0))) ?>" data-money-input inputmode="numeric" required></label>
        <label><span>الحالة</span><select name="status"><option value="active" <?= $value('status', 'active') === 'active' ? 'selected' : '' ?>>نشط</option><option value="inactive" <?= $value('status') === 'inactive' ? 'selected' : '' ?>>غير نشط</option></select></label>
        <fieldset class="full hr-workdays">
            <legend>أيام الدوام الأسبوعية</legend>
            <div class="hr-workdays-options">
                <?php foreach (attendance_weekday_labels() as $weekday => $weekdayLabel): ?>
                    <label>
                        <input type="checkbox" name="work_days[]" value="<?= e((string) $weekday) ?>" <?= in_array($weekday, $selectedWorkdays, true) ? 'checked' : '' ?>>
                        <span><?= e($weekdayLabel) ?></span>
                    </label>
                <?php endforeach; ?>
            </div>
            <small>العطل الرسمية والإجازات المعتمدة تُستبعد تلقائياً من الغياب.</small>
        </fieldset>
        <fieldset class="full hr-shifts" id="hrDriverShifts"><legend>دوام السائق - شفتان يومياً</legend><div class="form-grid"><label><span>بداية الشفت الأول</span><input type="time" name="first_shift_start" value="<?= e(substr((string) $value('first_shift_start'), 0, 5)) ?>"></label><label><span>نهاية الشفت الأول</span><input type="time" name="first_shift_end" value="<?= e(substr((string) $value('first_shift_end'), 0, 5)) ?>"></label><label><span>بداية الشفت الثاني</span><input type="time" name="second_shift_start" value="<?= e(substr((string) $value('second_shift_start'), 0, 5)) ?>"></label><label><span>نهاية الشفت الثاني</span><input type="time" name="second_shift_end" value="<?= e(substr((string) $value('second_shift_end'), 0, 5)) ?>"></label></div></fieldset>
        <label class="full"><span>ملاحظات</span><textarea name="notes"><?= e($value('notes')) ?></textarea></label>
        <div class="form-actions"><button class="btn btn-primary" type="submit">حفظ الموظف</button><a class="btn btn-light" href="<?= url('modules/hr/index.php') ?>">إلغاء</a></div>
    </form>
</section>
<script>
(() => {
    const type = document.getElementById('hrEmployeeType');
    const shifts = document.getElementById('hrDriverShifts');
    const sync = () => {
        const driver = type.value === 'driver';
        shifts.hidden = !driver;
        shifts.querySelectorAll('input').forEach((input) => input.required = driver);
    };
    type.addEventListener('change', sync); sync();
})();
</script>
<?php include BASE_PATH . '/includes/footer.php'; ?>
