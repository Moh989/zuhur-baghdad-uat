<?php
require_once __DIR__ . '/../../core/bootstrap.php';
require_login();
require_permission('hr.payroll');

$pageTitle = 'احتساب الرواتب';
$activePage = 'hr';
$breadcrumb = ['الموارد البشرية', 'احتساب الرواتب'];

if (!$pdo instanceof PDO) {
    include BASE_PATH . '/includes/header.php';
    include BASE_PATH . '/includes/footer.php';
    exit;
}
attendance_ensure_schema($pdo);

$monthInput = preg_match('/^\d{4}-\d{2}$/', (string) ($_GET['month'] ?? $_POST['payroll_month'] ?? ''))
    ? (string) ($_GET['month'] ?? $_POST['payroll_month'])
    : date('Y-m');
$payrollMonth = hr_payroll_month($monthInput);

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'rollover_payroll') {
    require_csrf();
    try {
        $run = hr_payroll_run($pdo, $payrollMonth);
        if (!$run) {
            throw new RuntimeException('احفظ احتساب رواتب الشهر الحالي أولاً.');
        }
        $nextRun = hr_rollover_payroll($pdo, $run, (int) $_SESSION['user_id']);
        $nextMonthInput = date('Y-m', strtotime((string) $nextRun['payroll_month']));
        set_flash('success', 'تم إقفال رواتب شهر ' . date('Y/m', strtotime($payrollMonth)) . ' وترحيل ' . (int) $nextRun['employees_count'] . ' موظفاً إلى شهر ' . date('Y/m', strtotime((string) $nextRun['payroll_month'])) . '.');
        redirect('modules/hr/payroll.php?month=' . rawurlencode($nextMonthInput));
    } catch (Throwable $exception) {
        set_flash('danger', 'تعذر ترحيل الرواتب: ' . safe_exception_message($exception));
        redirect('modules/hr/payroll.php?month=' . rawurlencode($monthInput));
    }
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'save_payroll') {
    require_csrf();
    try {
        $existingRun = hr_payroll_run($pdo, $payrollMonth);
        if ($existingRun && (string) ($existingRun['status'] ?? 'draft') === 'closed') {
            throw new RuntimeException('هذا الشهر مقفل بعد الترحيل ولا يمكن تعديل رواتبه.');
        }
        $employeeIds = array_values(array_unique(array_filter(array_map('intval', (array) ($_POST['employee_ids'] ?? [])))));
        if (!$employeeIds) {
            throw new RuntimeException('لا يوجد موظفون ضمن كشف الرواتب.');
        }
        $placeholders = implode(',', array_fill(0, count($employeeIds), '?'));
        $employees = fetch_all(
            $pdo,
            "SELECT employees.*, schools.name AS school_name FROM employees LEFT JOIN schools ON schools.id=employees.school_id WHERE employees.id IN ({$placeholders})",
            $employeeIds
        );
        if (count($employees) !== count($employeeIds)) {
            throw new RuntimeException('توجد بيانات موظفين غير مكتملة في الكشف.');
        }
        $salaryInputs = (array) ($_POST['monthly_salary'] ?? []);
        $absenceInputs = (array) ($_POST['absence_days'] ?? []);
        $attendanceSources = (array) ($_POST['attendance_source'] ?? []);
        $needsBiometricCalculation = false;
        foreach ($employeeIds as $employeeId) {
            if (($attendanceSources[$employeeId] ?? '') === 'biometric') {
                $needsBiometricCalculation = true;
                break;
            }
        }
        $biometricSummaries = $needsBiometricCalculation
            ? attendance_monthly_summaries($pdo, $employees, $payrollMonth)
            : [];
        $prepared = [];
        $total = 0.0;
        foreach ($employees as $employee) {
            $id = (int) $employee['id'];
            $salary = normalize_amount($salaryInputs[$id] ?? 0);
            $absence = (float) str_replace(',', '.', (string) ($absenceInputs[$id] ?? 0));
            $attendanceSource = ($attendanceSources[$id] ?? '') === 'biometric' ? 'biometric' : 'manual';
            $attendanceSummary = $biometricSummaries[$id] ?? null;
            if ($attendanceSource === 'biometric' && (!$attendanceSummary || empty($attendanceSummary['can_apply']))) {
                $attendanceSource = 'manual';
                $attendanceSummary = null;
            }
            if ($salary <= 0) {
                throw new RuntimeException('الراتب الشهري غير صحيح للموظف: ' . $employee['full_name']);
            }
            if ($absence < 0 || $absence > 30) {
                throw new RuntimeException('أيام الغياب يجب أن تكون بين صفر و30 للموظف: ' . $employee['full_name']);
            }
            $calculation = hr_calculate_salary_from_absence($salary, $absence, 30);
            $prepared[] = [$employee, $calculation, $attendanceSource, $attendanceSummary, $absence];
            $total += (float) $calculation['calculated_salary'];
        }

        $pdo->beginTransaction();
        $pdo->prepare(
            "INSERT INTO payroll_runs (payroll_month,standard_days,employees_count,total_amount,notes,status,generated_by,created_at)
             VALUES (?,30,?,?,?,'calculated',?,NOW())
             ON DUPLICATE KEY UPDATE standard_days=30,employees_count=VALUES(employees_count),total_amount=VALUES(total_amount),notes=VALUES(notes),status='calculated',generated_by=VALUES(generated_by),deleted_at=NULL,updated_at=NOW()"
        )->execute([$payrollMonth, count($prepared), $total, clean_string($_POST['notes'] ?? ''), (int) $_SESSION['user_id']]);
        $runId = (int) fetch_value($pdo, 'SELECT id FROM payroll_runs WHERE payroll_month=? LIMIT 1', [$payrollMonth], 0);
        if ($runId <= 0) {
            throw new RuntimeException('تعذر إنشاء كشف الرواتب.');
        }
        $pdo->prepare('UPDATE payroll_items SET deleted_at=NOW(),updated_at=NOW() WHERE payroll_run_id=?')->execute([$runId]);
        $itemStatement = $pdo->prepare(
            "INSERT INTO payroll_items (payroll_run_id,employee_id,employee_code,employee_name,employee_type,address,national_id,bank_account_number,job_title,school_name,monthly_salary,attendance_days,daily_rate,calculated_salary,created_at)
             VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,NOW())
             ON DUPLICATE KEY UPDATE employee_code=VALUES(employee_code),employee_name=VALUES(employee_name),employee_type=VALUES(employee_type),address=VALUES(address),national_id=VALUES(national_id),bank_account_number=VALUES(bank_account_number),job_title=VALUES(job_title),school_name=VALUES(school_name),monthly_salary=VALUES(monthly_salary),attendance_days=VALUES(attendance_days),daily_rate=VALUES(daily_rate),calculated_salary=VALUES(calculated_salary),deleted_at=NULL,updated_at=NOW()"
        );
        $salaryUpdate = $pdo->prepare('UPDATE employees SET monthly_salary=?,updated_at=NOW() WHERE id=?');
        $biometricEmployees = 0;
        $manualOverrides = 0;
        foreach ($prepared as [$employee, $calculation, $attendanceSource, $attendanceSummary, $appliedAbsence]) {
            $itemStatement->execute([$runId, (int) $employee['id'], $employee['employee_code'], $employee['full_name'], $employee['employee_type'], $employee['address'], $employee['national_id'], $employee['bank_account_number'], $employee['job_title'], $employee['school_name'], $calculation['monthly_salary'], $calculation['attendance_days'], $calculation['daily_rate'], $calculation['calculated_salary']]);
            $salaryUpdate->execute([$calculation['monthly_salary'], (int) $employee['id']]);
            attendance_save_payroll_snapshot(
                $pdo,
                $runId,
                (int) $employee['id'],
                $attendanceSource,
                $appliedAbsence,
                $attendanceSummary
            );
            if ($attendanceSource === 'biometric') {
                $biometricEmployees++;
                if (abs((float) ($attendanceSummary['absence_days'] ?? 0) - $appliedAbsence) > 0.001) {
                    $manualOverrides++;
                }
            }
        }
        log_audit($pdo, 'save_hr_payroll', 'payroll_runs', $runId, null, [
            'payroll_month' => $payrollMonth,
            'employees_count' => count($prepared),
            'total_amount' => $total,
            'biometric_employees' => $biometricEmployees,
            'manual_attendance_overrides' => $manualOverrides,
            'accounting_effect' => false,
        ]);
        $pdo->commit();
        set_flash('success', 'تم احتساب وحفظ كشف الرواتب دون إنشاء أي قيد أو حركة صندوق.');
        redirect('modules/hr/payroll.php?month=' . rawurlencode($monthInput));
    } catch (Throwable $exception) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        set_flash('danger', 'تعذر حفظ كشف الرواتب: ' . safe_exception_message($exception));
        redirect('modules/hr/payroll.php?month=' . rawurlencode($monthInput));
    }
}

$run = hr_payroll_run($pdo, $payrollMonth);
$runId = (int) ($run['id'] ?? 0);
$employees = fetch_all(
    $pdo,
    "SELECT employees.*, schools.name AS school_name,
            payroll_items.monthly_salary AS saved_salary, payroll_items.attendance_days AS saved_attendance,
            payroll_items.daily_rate AS saved_daily_rate, payroll_items.calculated_salary AS saved_calculated
     FROM employees
     LEFT JOIN schools ON schools.id=employees.school_id
     LEFT JOIN payroll_items ON payroll_items.employee_id=employees.id AND payroll_items.payroll_run_id=? AND payroll_items.deleted_at IS NULL
     WHERE (employees.deleted_at IS NULL AND employees.status='active') OR payroll_items.id IS NOT NULL
     ORDER BY employees.employee_type, employees.full_name",
    [$runId]
);
$savedItems = $run ? hr_payroll_items($pdo, $runId) : [];
$runStatus = (string) ($run['status'] ?? 'draft');
$isClosed = $runStatus === 'closed';
$isCalculated = $runStatus === 'calculated';
$attendanceSnapshots = attendance_payroll_snapshots($pdo, $runId);
$loadAttendance = !$isClosed && ($_GET['load_attendance'] ?? '') === '1';
$liveAttendanceSummaries = $loadAttendance
    ? attendance_monthly_summaries($pdo, $employees, $payrollMonth)
    : [];
$attendanceView = [];
foreach ($employees as $employee) {
    $employeeId = (int) $employee['id'];
    $savedAttendance = $employee['saved_attendance'] !== null ? (float) $employee['saved_attendance'] : 30.0;
    $manualAbsence = max(0.0, 30.0 - $savedAttendance);
    if ($loadAttendance) {
        $summary = $liveAttendanceSummaries[$employeeId] ?? [];
        $source = !empty($summary['can_apply']) ? 'biometric' : 'manual';
        $attendanceView[$employeeId] = [
            'source' => $source,
            'absence' => $source === 'biometric' ? (float) ($summary['absence_days'] ?? 0) : $manualAbsence,
            'summary' => $summary,
        ];
        continue;
    }
    if (isset($attendanceSnapshots[$employeeId])) {
        $snapshot = $attendanceSnapshots[$employeeId];
        $attendanceView[$employeeId] = [
            'source' => (string) ($snapshot['source'] ?? 'manual'),
            'absence' => (float) ($snapshot['applied_absence_days'] ?? $manualAbsence),
            'summary' => [
                'linked' => ($snapshot['source'] ?? '') === 'biometric',
                'can_apply' => ($snapshot['source'] ?? '') === 'biometric',
                'scheduled_days' => (float) ($snapshot['scheduled_days'] ?? 0),
                'present_days' => (float) ($snapshot['present_days'] ?? 0),
                'absence_days' => (float) ($snapshot['calculated_absence_days'] ?? 0),
                'paid_leave_days' => (float) ($snapshot['paid_leave_days'] ?? 0),
                'unpaid_leave_days' => (float) ($snapshot['unpaid_leave_days'] ?? 0),
                'holiday_days' => (float) ($snapshot['holiday_days'] ?? 0),
                'incomplete_days' => (float) ($snapshot['incomplete_days'] ?? 0),
                'details' => $snapshot['details'] ?? [],
            ],
        ];
        continue;
    }
    $attendanceView[$employeeId] = ['source' => 'manual', 'absence' => $manualAbsence, 'summary' => []];
}
$attendanceTotals = ['present' => 0.0, 'absence' => 0.0, 'leave' => 0.0, 'incomplete' => 0.0, 'unlinked' => 0];
foreach ($attendanceView as $attendanceData) {
    $summary = $attendanceData['summary'];
    $attendanceTotals['present'] += (float) ($summary['present_days'] ?? 0);
    $attendanceTotals['absence'] += (float) $attendanceData['absence'];
    $attendanceTotals['leave'] += (float) ($summary['paid_leave_days'] ?? 0);
    $attendanceTotals['incomplete'] += (float) ($summary['incomplete_days'] ?? 0);
    if ($loadAttendance && empty($summary['can_apply'])) {
        $attendanceTotals['unlinked']++;
    }
}
$currentTotal = array_sum(array_map(static fn(array $row): float => (float) $row['calculated_salary'], $savedItems));
$nextPayrollMonth = hr_next_payroll_month($payrollMonth);

include BASE_PATH . '/includes/header.php';
?>
<section class="card hr-payroll-toolbar">
    <div class="card-header">
        <div><h2>كشف الرواتب الشهري</h2><p>الاحتساب إداري فقط، ولا ينشئ سنداً أو قيداً أو حركة صندوق.</p></div>
        <div class="action-group">
            <?php if (can_any(['hr.attendance', 'hr.manage'])): ?><a class="btn btn-light" href="<?= url('modules/hr/attendance_calendar.php') ?>">الدوام والإجازات</a><?php endif; ?>
            <a class="btn btn-light" href="<?= url('modules/hr/index.php') ?>">سجل الموظفين</a>
        </div>
    </div>
    <form method="get" class="form-grid"><label><span>شهر الراتب</span><input type="month" name="month" value="<?= e($monthInput) ?>" required></label><div class="form-actions"><button class="btn btn-primary" type="submit">عرض الكشف</button></div></form>
</section>

<?php if ($run): ?><section class="stats-grid hr-payroll-summary"><article class="stat-card"><span>الشهر</span><strong><?= e(date('Y/m', strtotime($run['payroll_month']))) ?></strong></article><article class="stat-card"><span>عدد الموظفين</span><strong><?= e((string) $run['employees_count']) ?></strong></article><article class="stat-card"><span>حالة الكشف</span><strong><?= $isClosed ? 'مقفل' : ($isCalculated ? 'محتسب' : 'قيد الإعداد') ?></strong></article><article class="stat-card featured"><span>إجمالي الرواتب المستحقة</span><strong><?= money_iqd($currentTotal) ?></strong></article></section><?php endif; ?>

<?php if ($isClosed): ?><div class="alert alert-info"><strong>تم إقفال هذا الشهر.</strong> لا يمكن تعديل الرواتب بعد ترحيلها إلى الشهر التالي.</div><?php endif; ?>
<?php if ($loadAttendance): ?>
    <div class="alert alert-info hr-attendance-load-alert">
        <strong>تم سحب الحضور من جهاز البصمة حتى <?= e(short_date(date('Y-m-d'))) ?>.</strong>
        راجع البصمات الناقصة والموظفين غير المرتبطين، ثم اضغط احتساب وحفظ الكشف.
    </div>
<?php endif; ?>
<?php if ($loadAttendance || $attendanceSnapshots): ?>
    <section class="hr-attendance-payroll-summary">
        <article><span>الحضور الفعلي</span><strong><?= e(rtrim(rtrim(number_format($attendanceTotals['present'], 2, '.', ''), '0'), '.')) ?></strong></article>
        <article><span>الغياب المعتمد</span><strong><?= e(rtrim(rtrim(number_format($attendanceTotals['absence'], 2, '.', ''), '0'), '.')) ?></strong></article>
        <article><span>الإجازات المدفوعة</span><strong><?= e(rtrim(rtrim(number_format($attendanceTotals['leave'], 2, '.', ''), '0'), '.')) ?></strong></article>
        <article class="<?= $attendanceTotals['incomplete'] > 0 ? 'needs-review' : '' ?>"><span>بصمات تحتاج مراجعة</span><strong><?= e(rtrim(rtrim(number_format($attendanceTotals['incomplete'], 2, '.', ''), '0'), '.')) ?></strong></article>
    </section>
<?php endif; ?>

<section class="card">
    <div class="card-header">
        <div><h2>تفاصيل الاحتساب</h2><p>أيام الدوام الفعلية = 30 - أيام الغياب، ويُحسب الراتب المستحق تلقائياً.</p></div>
        <div class="action-group">
            <?php if (!$isClosed): ?><a class="btn btn-primary" href="<?= url('modules/hr/payroll.php?month=' . rawurlencode($monthInput) . '&load_attendance=1') ?>">سحب من البصمة</a><?php endif; ?>
            <?php if ($run && can('hr.export')): ?><a class="btn btn-light" href="<?= url('modules/hr/export.php?month=' . rawurlencode($monthInput) . '&type=full') ?>">Excel كامل</a><a class="btn btn-light" href="<?= url('modules/hr/export.php?month=' . rawurlencode($monthInput) . '&type=bank') ?>">Excel البنك</a><a class="btn btn-light" href="<?= url('modules/hr/export.php?month=' . rawurlencode($monthInput) . '&type=accountant') ?>">Excel المحاسب</a><?php endif; ?>
        </div>
    </div>
    <form method="post" id="hrPayrollForm">
        <?= csrf_field() ?><input type="hidden" name="action" value="save_payroll"><input type="hidden" name="payroll_month" value="<?= e($monthInput) ?>">
        <div class="table-responsive"><table class="table hr-payroll-table"><thead><tr><th>الموظف</th><th>النوع</th><th>العنوان الوظيفي</th><th>الراتب الشهري</th><th>نتيجة البصمة</th><th>أيام الغياب</th><th>أيام الدوام الفعلية</th><th>الأجر اليومي</th><th>الراتب المستحق</th></tr></thead><tbody>
        <?php foreach ($employees as $employee): ?>
            <?php
            $employeeId = (int) $employee['id'];
            $salary = $employee['saved_salary'] !== null ? (float) $employee['saved_salary'] : (float) $employee['monthly_salary'];
            $attendanceData = $attendanceView[$employeeId] ?? ['source' => 'manual', 'absence' => 0, 'summary' => []];
            $absence = (float) $attendanceData['absence'];
            $attendanceSummary = $attendanceData['summary'];
            $attendanceSource = (string) $attendanceData['source'];
            $calc = hr_calculate_salary_from_absence($salary, $absence);
            $dayValue = static fn(float $value): string => rtrim(rtrim(number_format($value, 2, '.', ''), '0'), '.');
            ?>
            <tr data-payroll-row>
                <td>
                    <input type="hidden" name="employee_ids[]" value="<?= e((string) $employeeId) ?>">
                    <input type="hidden" name="attendance_source[<?= e((string) $employeeId) ?>]" value="<?= e($attendanceSource) ?>">
                    <strong><?= e($employee['full_name']) ?></strong>
                    <small><?= e($employee['employee_code']) ?> · <?= e($employee['school_name'] ?: 'غير محددة') ?></small>
                </td>
                <td><?= e(hr_employee_type_label($employee['employee_type'])) ?><?php if ($employee['employee_type'] === 'driver'): ?><small>اليوم يشمل الشفتين</small><?php endif; ?></td>
                <td><?= e($employee['job_title']) ?></td>
                <td><input class="table-money-input" name="monthly_salary[<?= e((string) $employeeId) ?>]" value="<?= e(iqd_number($salary)) ?>" data-money-input data-payroll-salary required <?= $isClosed ? 'readonly' : '' ?>></td>
                <td>
                    <?php if ($attendanceSource === 'biometric'): ?>
                        <div class="payroll-attendance-result">
                            <span class="is-present">حضور <?= e($dayValue((float) ($attendanceSummary['present_days'] ?? 0))) ?></span>
                            <span class="is-absent">غياب <?= e($dayValue((float) ($attendanceSummary['absence_days'] ?? 0))) ?></span>
                            <?php if ((float) ($attendanceSummary['paid_leave_days'] ?? 0) > 0): ?><span>إجازة <?= e($dayValue((float) $attendanceSummary['paid_leave_days'])) ?></span><?php endif; ?>
                            <?php if ((float) ($attendanceSummary['incomplete_days'] ?? 0) > 0): ?><span class="is-review">ناقص <?= e($dayValue((float) $attendanceSummary['incomplete_days'])) ?></span><?php endif; ?>
                        </div>
                    <?php elseif ($loadAttendance && empty($attendanceSummary['can_apply'])): ?>
                        <span class="badge badge-warning">غير مربوط بالبصمة</span>
                    <?php else: ?>
                        <span class="muted">إدخال يدوي</span>
                    <?php endif; ?>
                </td>
                <td><input type="number" name="absence_days[<?= e((string) $employeeId) ?>]" min="0" max="30" step="0.5" value="<?= e($dayValue($absence)) ?>" data-payroll-absence required <?= $isClosed ? 'readonly' : '' ?>></td>
                <td data-payroll-attendance><?= e($dayValue((float) $calc['attendance_days'])) ?> يوم</td>
                <td data-payroll-daily><?= money_iqd($calc['daily_rate']) ?></td>
                <td data-payroll-result><strong><?= money_iqd($calc['calculated_salary']) ?></strong></td>
            </tr>
        <?php endforeach; ?><?php if (!$employees): ?><tr><td colspan="9"><div class="empty-state">لا يوجد موظفون نشطون. أضف موظفاً أولاً.</div></td></tr><?php endif; ?></tbody><tfoot><tr><th colspan="8">إجمالي الرواتب المستحقة</th><th id="hrPayrollTotal"><?= money_iqd($run['total_amount'] ?? 0) ?></th></tr></tfoot></table></div>
        <?php if ($employees): ?><div class="form-grid hr-payroll-notes"><label class="full"><span>ملاحظات الكشف</span><input name="notes" value="<?= e($run['notes'] ?? '') ?>" placeholder="اختياري" <?= $isClosed ? 'readonly' : '' ?>></label><?php if (!$isClosed): ?><div class="form-actions"><button class="btn btn-primary" type="submit">احتساب وحفظ الكشف</button></div><?php endif; ?></div><?php endif; ?>
    </form>
</section>
<?php if ($run && !$isClosed): ?>
<section class="card hr-payroll-rollover">
    <div><span>إقفال الشهر</span><h2>ترحيل رواتب الموظفين إلى الشهر التالي</h2><p><?= $isCalculated ? 'سيُقفل كشف ' . e(date('Y/m', strtotime($payrollMonth))) . ' ويُفتح كشف ' . e(date('Y/m', strtotime($nextPayrollMonth))) . ' بنفس الموظفين والرواتب، ويبدأ الغياب بصفر.' : 'احفظ احتساب رواتب هذا الشهر أولاً، وبعدها يصبح الترحيل متاحاً.' ?></p></div>
    <?php if ($isCalculated): ?><form method="post" data-confirm="سيتم إقفال الشهر الحالي وفتح الشهر التالي. لا يمكن تعديل الشهر بعد الترحيل."><?= csrf_field() ?><input type="hidden" name="action" value="rollover_payroll"><input type="hidden" name="payroll_month" value="<?= e($monthInput) ?>"><button class="btn btn-primary" type="submit">ترحيل الموظفين وفتح رواتب شهر <?= e(date('Y/m', strtotime($nextPayrollMonth))) ?></button></form><?php else: ?><button class="btn btn-light" type="button" disabled>احفظ الكشف لتفعيل الترحيل</button><?php endif; ?>
</section>
<?php endif; ?>
<script>
(() => {
    const rows = [...document.querySelectorAll('[data-payroll-row]')];
    const total = document.getElementById('hrPayrollTotal');
    const number = (value) => Number(String(value || '').replace(/,/g, '')) || 0;
    const money = (value) => `${Math.round(value).toLocaleString('en-US')} د.ع`;
    const update = () => {
        let sum = 0;
        rows.forEach((row) => {
            const salary = number(row.querySelector('[data-payroll-salary]').value);
            const absence = Math.max(0, Math.min(30, number(row.querySelector('[data-payroll-absence]').value)));
            const days = 30 - absence;
            const daily = salary / 30;
            const result = Math.round(daily * days);
            row.querySelector('[data-payroll-attendance]').textContent = `${days.toLocaleString('en-US')} يوم`;
            row.querySelector('[data-payroll-daily]').textContent = money(daily);
            row.querySelector('[data-payroll-result]').innerHTML = `<strong>${money(result)}</strong>`;
            sum += result;
        });
        if (total) total.textContent = money(sum);
    };
    rows.forEach((row) => row.addEventListener('input', update)); update();
})();
</script>
<?php include BASE_PATH . '/includes/footer.php'; ?>
