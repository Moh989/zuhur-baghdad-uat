<?php
declare(strict_types=1);

require_once __DIR__ . '/../../core/bootstrap.php';
require_login();
require_any_permission(['reports.late_students', 'reports.installments', 'reports.finance']);
require_once BASE_PATH . '/includes/functions/late_students_report_export_functions.php';

$pageTitle = 'كشف الطلبة المتأخرين بالدفع';
$activePage = 'reports';
$breadcrumb = ['التقارير', 'الطلبة المتأخرون'];

if (!$pdo instanceof PDO) {
    include BASE_PATH . '/includes/header.php';
    include BASE_PATH . '/includes/footer.php';
    exit;
}

refresh_due_installment_statuses($pdo);

$currentUser = current_user($pdo);
$currentYear = current_academic_year($pdo);
$years = fetch_all(
    $pdo,
    "SELECT * FROM academic_years
     WHERE deleted_at IS NULL
     ORDER BY start_date DESC"
);
$schools = cashbox_visible_schools($pdo, $currentUser);
$visibleSchoolIds = array_map('intval', array_column($schools, 'id'));

$academicYearId = (int) ($_GET['academic_year_id'] ?? ($currentYear['id'] ?? ($years[0]['id'] ?? 0)));
$academicYear = $academicYearId > 0
    ? fetch_one($pdo, "SELECT * FROM academic_years WHERE id = ? AND deleted_at IS NULL", [$academicYearId])
    : null;
$reportScope = ($_GET['report_scope'] ?? 'month') === 'year' ? 'year' : 'month';

$installmentDueBounds = $academicYear
    ? fetch_one(
        $pdo,
        "SELECT MIN(due_date) AS first_due_date, MAX(due_date) AS last_due_date
         FROM installments
         WHERE academic_year_id = ?
           AND deleted_at IS NULL
           AND status <> 'void'",
        [$academicYearId]
    )
    : null;
$firstInstallmentDueDate = $installmentDueBounds['first_due_date'] ?? null;
$lastInstallmentDueDate = $installmentDueBounds['last_due_date'] ?? null;
$today = date('Y-m-d');
$defaultMonth = $academicYear
    ? late_students_report_default_month(
        $academicYear,
        $today,
        $firstInstallmentDueDate,
        $lastInstallmentDueDate
    )
    : date('Y-m');

$month = clean_string($_GET['month'] ?? $defaultMonth);
if (!preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $month)) {
    $month = $defaultMonth;
}
$schoolId = (int) ($_GET['school_id'] ?? 0);
if ($schoolId > 0 && !in_array($schoolId, $visibleSchoolIds, true)) {
    $schoolId = 0;
}

$period = $academicYear
    ? late_students_report_period(
        $academicYear,
        $reportScope,
        $month,
        $today,
        $firstInstallmentDueDate,
        $lastInstallmentDueDate
    )
    : [
        'month_start' => $month . '-01',
        'month_end' => date('Y-m-t', strtotime($month . '-01')),
        'month_within_schedule' => false,
        'period_start' => $month . '-01',
        'period_end' => min($today, date('Y-m-t', strtotime($month . '-01'))),
        'period_has_started' => false,
    ];
$monthStart = (string) $period['month_start'];
$monthEnd = (string) $period['month_end'];
$monthWithinSchedule = (bool) $period['month_within_schedule'];
$periodStart = (string) $period['period_start'];
$periodEnd = (string) $period['period_end'];
$periodHasStarted = (bool) $period['period_has_started'];

$conditions = [
    'installments.deleted_at IS NULL',
    'students.deleted_at IS NULL',
    "students.status IN ('active','reserved')",
    'installments.academic_year_id = ?',
    "installments.status NOT IN ('void', 'full_exempt')",
];
$params = [$academicYearId];
if ($schoolId > 0) {
    $conditions[] = 'COALESCE(year_placement.school_id, students.school_id) = ?';
    $params[] = $schoolId;
}
[$studentScopeSql, $studentScopeParams] = cashbox_scope_sql($pdo, 'COALESCE(year_placement.school_id, students.school_id)', $currentUser);

$reportRows = [];
if ($academicYear && $periodHasStarted && ($reportScope === 'year' || $monthWithinSchedule)) {
    $scheduleStartSql = "GREATEST(
        report_year.start_date,
        COALESCE(schedule_reservation.reservation_date, report_year.start_date)
    )";
    $planModeSql = "CASE
        WHEN schedule_reservation.id IS NOT NULL
             AND schedule_reservation.notes LIKE '%خطة الدفعات: دفعات شهرية%' THEN 'monthly'
        WHEN schedule_reservation.id IS NOT NULL
             AND schedule_reservation.notes LIKE '%خطة الدفعات: دفعات محددة يدوياً%' THEN 'custom'
        WHEN COALESCE(schedule_totals.installments_count, 1) > 4 THEN 'monthly'
        WHEN students.payment_plan = 'monthly' THEN 'monthly'
        ELSE 'custom'
    END";
    $effectiveDueDateSql = "CASE
        WHEN schedule_reservation.id IS NULL THEN installments.due_date
        WHEN ({$planModeSql}) = 'monthly' THEN
            DATE_ADD({$scheduleStartSql}, INTERVAL ((GREATEST(installments.sequence_number, 1) - 1) * 30) DAY)
        WHEN COALESCE(schedule_totals.installments_count, 1) = 4 THEN
            DATE_ADD({$scheduleStartSql}, INTERVAL ((GREATEST(installments.sequence_number, 1) - 1) * 60) DAY)
        WHEN COALESCE(schedule_totals.installments_count, 1) = 3 THEN
            DATE_ADD({$scheduleStartSql}, INTERVAL ((GREATEST(installments.sequence_number, 1) - 1) * 75) DAY)
        WHEN COALESCE(schedule_totals.installments_count, 1) = 2 THEN
            CASE WHEN installments.sequence_number <= 1
                THEN {$scheduleStartSql}
                ELSE GREATEST(
                    {$scheduleStartSql},
                    STR_TO_DATE(CONCAT(YEAR(report_year.end_date), '-01-01'), '%Y-%m-%d')
                )
            END
        ELSE installments.due_date
    END";
    $conditions[] = "({$effectiveDueDateSql}) BETWEEN ? AND ?";
    $conditions[] = "({$effectiveDueDateSql}) >= COALESCE(
        schedule_reservation.reservation_date,
        reservation_enrollment.reservation_date,
        ({$effectiveDueDateSql})
    )";
    $params[] = $periodStart;
    $params[] = $periodEnd;
    $calculatedRemainingSql = "GREATEST(
        installments.total_amount
            - GREATEST(COALESCE(installments.paid_amount, 0), COALESCE(payment_totals.paid_amount, 0)),
        0
    )";
    $effectiveRemainingSql = "GREATEST(
        LEAST(
            COALESCE(installments.remaining_amount, installments.total_amount),
            {$calculatedRemainingSql}
        ),
        0
    )";
    $reportRows = fetch_all(
        $pdo,
        "SELECT students.id AS student_id, students.student_code, students.full_name, students.guardian_phone,
                schools.name AS school_name, education_stages.name AS stage_name, classes.name AS class_name,
                SUM(installments.total_amount) AS due_amount,
                SUM(GREATEST(installments.total_amount - ({$effectiveRemainingSql}), 0)) AS paid_amount,
                SUM({$effectiveRemainingSql}) AS remaining_amount,
                SUM(CASE
                    WHEN {$effectiveDueDateSql} < ? THEN
                        {$effectiveRemainingSql}
                    ELSE 0
                END) AS previous_remaining_amount,
                SUM(CASE
                    WHEN {$effectiveDueDateSql} BETWEEN ? AND ? THEN
                        {$effectiveRemainingSql}
                    ELSE 0
                END) AS selected_month_remaining_amount,
                MIN({$effectiveDueDateSql}) AS first_due_date,
                MAX({$effectiveDueDateSql}) AS last_due_date,
                COUNT(*) AS installments_count,
                COUNT(CASE
                    WHEN {$effectiveRemainingSql} > 0.001
                    THEN installments.id
                    ELSE NULL
                END) AS overdue_installments_count,
                GROUP_CONCAT(
                    CASE
                        WHEN {$effectiveRemainingSql} > 0.001
                        THEN DATE_FORMAT({$effectiveDueDateSql}, '%Y-%m-%d')
                        ELSE NULL
                    END
                    ORDER BY {$effectiveDueDateSql}, installments.sequence_number
                    SEPARATOR ','
                ) AS unpaid_due_dates,
                MAX({$planModeSql}) AS payment_plan_mode,
                MAX(COALESCE(schedule_totals.installments_count, 1)) AS plan_installments_count,
                MAX(payment_totals.last_payment_date) AS last_payment_date
         FROM installments
         LEFT JOIN (
            SELECT payment_allocations.installment_id,
                   SUM(payment_allocations.allocated_amount) AS paid_amount,
                   MAX(payments.payment_date) AS last_payment_date
            FROM payment_allocations
            INNER JOIN payments ON payments.id = payment_allocations.payment_id
            WHERE payment_allocations.deleted_at IS NULL
              AND payments.deleted_at IS NULL
              AND payments.payment_status = 'completed'
            GROUP BY payment_allocations.installment_id
         ) payment_totals ON payment_totals.installment_id = installments.id
         INNER JOIN students ON students.id = installments.student_id
         INNER JOIN academic_years AS report_year ON report_year.id = installments.academic_year_id
         LEFT JOIN seat_reservations AS schedule_reservation
            ON schedule_reservation.id = installments.seat_reservation_id
           AND schedule_reservation.deleted_at IS NULL
           AND schedule_reservation.status <> 'cancelled'
         LEFT JOIN (
            SELECT student_id, academic_year_id, seat_reservation_id, COUNT(*) AS installments_count
            FROM installments
            WHERE deleted_at IS NULL
              AND status <> 'void'
            GROUP BY student_id, academic_year_id, seat_reservation_id
         ) AS schedule_totals
            ON schedule_totals.student_id = installments.student_id
           AND schedule_totals.academic_year_id = installments.academic_year_id
           AND schedule_totals.seat_reservation_id <=> installments.seat_reservation_id
         LEFT JOIN (
            SELECT student_id, academic_year_id, MIN(reservation_date) AS reservation_date
            FROM seat_reservations
            WHERE deleted_at IS NULL
              AND status <> 'cancelled'
            GROUP BY student_id, academic_year_id
         ) AS reservation_enrollment
            ON reservation_enrollment.student_id = students.id
           AND reservation_enrollment.academic_year_id = installments.academic_year_id
         LEFT JOIN student_academic_records AS year_placement
            ON year_placement.student_id = students.id
           AND year_placement.academic_year_id = installments.academic_year_id
           AND year_placement.deleted_at IS NULL
         INNER JOIN schools ON schools.id = COALESCE(year_placement.school_id, students.school_id)
         LEFT JOIN classes ON classes.id = COALESCE(year_placement.class_id, students.class_id)
         LEFT JOIN education_stages ON education_stages.id = classes.stage_id
         WHERE " . implode(' AND ', $conditions) . $studentScopeSql . "
         GROUP BY students.id, students.student_code, students.full_name, students.guardian_phone,
                  schools.name, education_stages.name, classes.name
         HAVING SUM({$effectiveRemainingSql}) > 0.001
         ORDER BY schools.name, education_stages.name, students.full_name",
        array_merge([$monthStart, $monthStart, $monthEnd], $params, $studentScopeParams)
    );
}

$summary = [
    'students' => count($reportRows),
    'due' => 0.0,
    'paid' => 0.0,
    'remaining' => 0.0,
    'previous_remaining' => 0.0,
    'selected_month_remaining' => 0.0,
    'overdue_installments' => 0,
    'below_half' => 0,
    'unpaid' => 0,
];
foreach ($reportRows as &$row) {
    $row['due_amount'] = (float) $row['due_amount'];
    $row['paid_amount'] = (float) $row['paid_amount'];
    $row['remaining_amount'] = max(0.0, (float) $row['remaining_amount']);
    $row['previous_remaining_amount'] = max(0.0, (float) $row['previous_remaining_amount']);
    $row['selected_month_remaining_amount'] = max(0.0, (float) $row['selected_month_remaining_amount']);
    $row['payment_ratio'] = $row['due_amount'] > 0.001 ? $row['paid_amount'] / $row['due_amount'] : 1.0;
    $row['is_below_half'] = $row['payment_ratio'] < 0.5;
    $row['is_unpaid'] = $row['paid_amount'] <= 0.001;
    $row['is_overdue'] = $row['remaining_amount'] > 0.001;
    $dueDates = array_values(array_filter(
        explode(',', (string) ($row['unpaid_due_dates'] ?? '')),
        static fn(string $date): bool => preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) === 1
    ));
    $row['overdue_installments_count'] = max(0, (int) ($row['overdue_installments_count'] ?? count($dueDates)));
    $row['plan_installments_count'] = max(1, (int) ($row['plan_installments_count'] ?? 1));
    $row['due_dates_label'] = implode('، ', array_map('short_date', $dueDates)) ?: '-';
    if (($row['payment_plan_mode'] ?? 'custom') === 'monthly') {
        $row['notes_label'] = 'عدد الأشهر المستحقة: ' . $row['overdue_installments_count'] . ' - دورة كل 30 يوماً';
    } else {
        $intervalLabel = match ($row['plan_installments_count']) {
            4 => 'كل 60 يوماً',
            3 => 'كل 75 يوماً',
            2 => 'الأولى عند الحجز/بداية السنة والثانية في 1 كانون الثاني',
            default => 'حسب جدول الدفعات',
        };
        $row['notes_label'] = 'عدد الدفعات المستحقة: ' . $row['overdue_installments_count']
            . ' من أصل ' . $row['plan_installments_count'] . ' - ' . $intervalLabel;
    }
    if ($row['due_dates_label'] !== '-') {
        $row['notes_label'] .= ' - التواريخ: ' . $row['due_dates_label'];
    }

    if ($reportScope === 'month' && $row['previous_remaining_amount'] > 0.001) {
        $row['status_label'] = 'متأخر من أشهر سابقة';
        $row['status_class'] = 'danger';
    } elseif ($row['is_overdue'] && $row['is_unpaid']) {
        $row['status_label'] = 'متأخر - غير مسدد';
        $row['status_class'] = 'danger';
    } elseif ($row['is_overdue'] && $row['is_below_half']) {
        $row['status_label'] = 'متأخر - أقل من 50%';
        $row['status_class'] = 'danger';
    } elseif ($row['is_overdue']) {
        $row['status_label'] = 'متأخر جزئياً';
        $row['status_class'] = 'warning';
    } elseif ($row['is_below_half']) {
        $row['status_label'] = 'مستحق - أقل من 50%';
        $row['status_class'] = 'warning';
    } else {
        $row['status_label'] = 'مستحق دفع';
        $row['status_class'] = 'info';
    }

    $summary['due'] += $row['due_amount'];
    $summary['paid'] += $row['paid_amount'];
    $summary['remaining'] += $row['remaining_amount'];
    $summary['previous_remaining'] += $row['previous_remaining_amount'];
    $summary['selected_month_remaining'] += $row['selected_month_remaining_amount'];
    $summary['overdue_installments'] += $row['overdue_installments_count'];
    $summary['below_half'] += $row['is_below_half'] ? 1 : 0;
    $summary['unpaid'] += $row['is_unpaid'] ? 1 : 0;
}
unset($row);

$schoolLabel = $schoolId > 0
    ? (string) fetch_value($pdo, "SELECT name FROM schools WHERE id = ? AND deleted_at IS NULL", [$schoolId], 'كل المدارس')
    : 'كل المدارس المسموح بها';
$yearLabel = $academicYear['name'] ?? 'غير محددة';
$monthLabel = $reportScope === 'year'
    ? 'كامل العام حتى ' . short_date($periodEnd)
    : date('Y/m', strtotime($monthStart));
$reportQuery = array_filter([
    'report_scope' => $reportScope,
    'academic_year_id' => $academicYearId,
    'month' => $month,
    'school_id' => $schoolId,
], static fn(mixed $value): bool => $value !== '' && $value !== 0 && $value !== null);

if (($_GET['export'] ?? '') === 'excel') {
    require_any_permission(['export', 'reports.late_students', 'reports.finance']);
    late_students_report_export_xlsx($pdo, [
        'report_scope' => $reportScope,
        'year_label' => $yearLabel,
        'period_label' => $monthLabel,
        'school_label' => $schoolLabel,
        'summary' => $summary,
        'rows' => $reportRows,
    ]);
}
if (($_GET['export'] ?? '') === 'pdf') {
    require_any_permission(['print', 'export', 'reports.late_students', 'reports.finance']);
    late_students_report_export_pdf($pdo, [
        'report_scope' => $reportScope,
        'year_label' => $yearLabel,
        'period_label' => $monthLabel,
        'school_label' => $schoolLabel,
        'summary' => $summary,
        'rows' => $reportRows,
    ]);
}

include BASE_PATH . '/includes/header.php';
?>
<section class="card no-print">
    <div class="card-header"><div><h2>كشف الطلبة المتأخرين بالدفع</h2><p class="muted">كشف تراكمي يعتمد تواريخ استحقاق الأقساط والمدفوعات الفعلية، ويمنع تكرار الطالب عند وجود أكثر من قسط متأخر.</p></div></div>
    <form class="toolbar" method="get"><div class="toolbar-filters">
        <label><span>إعداد الكشف</span><select name="report_scope" id="lateReportScope"><option value="month" <?= $reportScope === 'month' ? 'selected' : '' ?>>حسب الشهر</option><option value="year" <?= $reportScope === 'year' ? 'selected' : '' ?>>حسب العام الدراسي</option></select></label>
        <label><span>السنة الدراسية</span><select name="academic_year_id"><?php foreach ($years as $year): ?><option value="<?= e((string) $year['id']) ?>" <?= $academicYearId === (int) $year['id'] ? 'selected' : '' ?>><?= e($year['name']) ?></option><?php endforeach; ?></select></label>
        <label id="lateReportMonthField" <?= $reportScope === 'year' ? 'hidden' : '' ?>><span>الشهر</span><input type="month" name="month" value="<?= e($month) ?>" <?= $reportScope === 'year' ? 'disabled' : '' ?>></label>
        <label><span>المدرسة / القسم</span><select name="school_id"><option value="">كل المدارس المسموح بها</option><?php foreach ($schools as $school): ?><option value="<?= e((string) $school['id']) ?>" <?= $schoolId === (int) $school['id'] ? 'selected' : '' ?>><?= e($school['name']) ?></option><?php endforeach; ?></select></label>
        <div class="form-actions"><button class="btn btn-primary" type="submit">استعلام</button><?php if (can_any(['export', 'reports.late_students', 'reports.finance'])): ?><a class="btn btn-light" href="<?= url('modules/reports/late_students_report.php?' . http_build_query(array_merge($reportQuery, ['export' => 'excel']))) ?>">تصدير Excel</a><a class="btn btn-light" href="<?= url('modules/reports/late_students_report.php?' . http_build_query(array_merge($reportQuery, ['export' => 'pdf']))) ?>">تصدير PDF</a><?php endif; ?></div>
    </div></form>
    <?php if ($reportScope === 'month' && !$monthWithinSchedule): ?><div class="alert alert-warning">الشهر المحدد خارج نطاق جدول أقساط السنة الدراسية المختارة.</div><?php endif; ?>
    <?php if (!$periodHasStarted): ?><div class="alert alert-info">السنة الدراسية المحددة لم تبدأ بعد، لذلك لا توجد أقساط متأخرة حتى اليوم.</div><?php endif; ?>
</section>

<section class="stats-grid no-print">
    <article class="metric-card red"><div><span>عدد الطلبة</span><strong><?= e((string) $summary['students']) ?></strong></div></article>
    <article class="metric-card gold"><div><span>إجمالي الاستحقاقات المتأخرة</span><strong><?= e((string) $summary['overdue_installments']) ?></strong></div></article>
    <?php if ($reportScope === 'month'): ?><article class="metric-card blue"><div><span>متأخرات الأشهر السابقة</span><strong><?= money_iqd($summary['previous_remaining']) ?></strong></div></article><?php else: ?><article class="metric-card blue"><div><span>إجمالي المسدد</span><strong><?= money_iqd($summary['paid']) ?></strong></div></article><?php endif; ?>
    <article class="metric-card green"><div><span>إجمالي المتبقي</span><strong><?= money_iqd($summary['remaining']) ?></strong></div></article>
</section>

<section class="card no-print">
    <div class="card-header"><h2>تفاصيل المتأخرات</h2><span class="muted">السنة: <?= e($yearLabel) ?> | النطاق: <?= e($monthLabel) ?> | المدرسة: <?= e($schoolLabel) ?></span></div>
    <div class="table-responsive"><table class="table" id="lateStudentsReportTable" data-table data-page-size="16">
        <thead><tr><th>المدرسة</th><th>الصف</th><th>اسم الطالب</th><th>رقم الهاتف</th><th>المبلغ المستحق</th><th>ملاحظات</th></tr></thead>
        <tbody><?php foreach ($reportRows as $row): ?><tr>
            <td><?= e($row['school_name']) ?></td><td><?= e(student_grade_label($row['class_name'] ?? null, $row['stage_name'] ?? null)) ?></td><td><a href="<?= url('modules/students/show.php?id=' . (int) $row['student_id']) ?>"><strong><?= e($row['full_name']) ?></strong></a></td><td><?= e($row['guardian_phone']) ?></td><td><strong><?= money_iqd($row['remaining_amount']) ?></strong></td><td><?= e($row['notes_label']) ?></td>
        </tr><?php endforeach; ?><?php if (!$reportRows): ?><tr><td colspan="6"><div class="empty-state">لا توجد أقساط متأخرة ضمن الفلاتر المحددة.</div></td></tr><?php endif; ?></tbody>
    </table></div><div class="pagination" data-table-pagination="lateStudentsReportTable"></div>
</section>
<script>
(() => {
    const scope = document.getElementById('lateReportScope');
    const monthField = document.getElementById('lateReportMonthField');
    if (!scope || !monthField) return;
    const syncMonth = () => {
        const annual = scope.value === 'year';
        monthField.hidden = annual;
        const input = monthField.querySelector('input');
        if (input) input.disabled = annual;
    };
    scope.addEventListener('change', syncMonth);
    syncMonth();
})();
</script>
<?php include BASE_PATH . '/includes/footer.php'; ?>
