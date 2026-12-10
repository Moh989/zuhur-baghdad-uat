<?php
declare(strict_types=1);

require_once __DIR__ . '/../../core/bootstrap.php';
require_login();
require_any_permission(['students.previous', 'students.manage']);

$pageTitle = 'ترحيل الطلاب للسنة التالية';
$activePage = 'students';
$breadcrumb = ['إدارة الطلاب', 'ترحيل الطلاب'];

if (!$pdo instanceof PDO) {
    include BASE_PATH . '/includes/header.php';
    include BASE_PATH . '/includes/footer.php';
    exit;
}

$currentUser = current_user($pdo);
$currentYear = current_academic_year($pdo);
$years = fetch_all(
    $pdo,
    "SELECT * FROM academic_years
     WHERE deleted_at IS NULL AND status = 'active'
     ORDER BY start_date ASC"
);
$schools = cashbox_visible_schools($pdo, $currentUser);
$visibleSchoolIds = array_map('intval', array_column($schools, 'id'));

$sourceYearId = (int) ($_GET['source_academic_year_id'] ?? ($currentYear['id'] ?? 0));
$targetYearId = (int) ($_GET['target_academic_year_id'] ?? 0);
$schoolId = (int) ($_GET['school_id'] ?? 0);
$stageId = (int) ($_GET['stage_id'] ?? 0);
$classId = (int) ($_GET['class_id'] ?? 0);
$query = clean_string($_GET['q'] ?? '');

if ($schoolId > 0 && !in_array($schoolId, $visibleSchoolIds, true)) {
    $schoolId = 0;
}

$sourceYear = $sourceYearId > 0
    ? fetch_one($pdo, "SELECT * FROM academic_years WHERE id = ? AND deleted_at IS NULL AND status = 'active'", [$sourceYearId])
    : null;
$targetYear = $targetYearId > 0
    ? fetch_one($pdo, "SELECT * FROM academic_years WHERE id = ? AND deleted_at IS NULL AND status = 'active'", [$targetYearId])
    : null;
$targetYearIsLater = $sourceYear && $targetYear
    && strtotime((string) $targetYear['start_date']) > strtotime((string) $sourceYear['start_date']);

$filterValues = [
    'source_academic_year_id' => $sourceYearId,
    'target_academic_year_id' => $targetYearId,
    'school_id' => $schoolId,
    'stage_id' => $stageId,
    'class_id' => $classId,
    'q' => $query,
];

$promotionUrl = static function (array $filters): string {
    return 'modules/students/previous.php?' . http_build_query(array_filter(
        $filters,
        static fn(mixed $value): bool => $value !== '' && $value !== 0 && $value !== null
    ));
};

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    require_csrf();
    require_any_permission(['students.previous', 'students.manage']);

    $postFilters = [
        'source_academic_year_id' => (int) ($_POST['source_academic_year_id'] ?? 0),
        'target_academic_year_id' => (int) ($_POST['target_academic_year_id'] ?? 0),
        'school_id' => (int) ($_POST['school_id'] ?? 0),
        'stage_id' => (int) ($_POST['stage_id'] ?? 0),
        'class_id' => (int) ($_POST['class_id'] ?? 0),
        'q' => clean_string($_POST['q'] ?? ''),
    ];
    $action = (string) ($_POST['action'] ?? '');

    try {
        if ($action === 'set_result') {
            $studentId = (int) ($_POST['student_id'] ?? 0);
            $academicYearId = (int) ($postFilters['source_academic_year_id'] ?? 0);
            if ($studentId <= 0 || $academicYearId <= 0) {
                throw new RuntimeException('تعذر تحديد الطالب أو السنة الدراسية.');
            }
            if (!cashbox_user_can_access_student($pdo, $studentId, $currentUser)) {
                throw new RuntimeException('لا تملك صلاحية تعديل نتيجة هذا الطالب.');
            }

            $record = set_student_academic_result($pdo, $studentId, $academicYearId, (string) ($_POST['result'] ?? ''));
            set_flash('success', 'تم اعتماد نتيجة الطالب ' . $record['full_name'] . ': ' . academic_record_result_label($record['result']) . '.');
        } elseif ($action === 'promote_selected') {
            $batchSourceYearId = (int) ($postFilters['source_academic_year_id'] ?? 0);
            $batchTargetYearId = (int) ($postFilters['target_academic_year_id'] ?? 0);
            $studentIds = array_values(array_unique(array_filter(
                array_map('intval', (array) ($_POST['student_ids'] ?? [])),
                static fn(int $id): bool => $id > 0
            )));

            if ($batchSourceYearId <= 0 || $batchTargetYearId <= 0) {
                throw new RuntimeException('اختر سنة المصدر والسنة الهدف قبل تنفيذ الترحيل.');
            }
            if (!$studentIds) {
                throw new RuntimeException('لا يوجد طلاب مؤهلون محددون للترحيل.');
            }

            $promoted = 0;
            $graduated = 0;
            $skipped = [];
            foreach ($studentIds as $studentId) {
                try {
                    if (!cashbox_user_can_access_student($pdo, $studentId, $currentUser)) {
                        throw new RuntimeException('الطالب خارج المدارس المخصصة للمستخدم.');
                    }
                    $currentStudentYear = (int) fetch_value(
                        $pdo,
                        "SELECT academic_year_id FROM students WHERE id = ? AND deleted_at IS NULL",
                        [$studentId],
                        0
                    );
                    if ($currentStudentYear !== $batchSourceYearId) {
                        throw new RuntimeException('الطالب لا ينتمي إلى السنة المصدر المحددة.');
                    }

                    $result = promote_student_to_academic_year($pdo, $studentId, $batchTargetYearId);
                    if ($result['graduated']) {
                        $graduated++;
                    } else {
                        $promoted++;
                    }
                } catch (Throwable $exception) {
                    $studentName = (string) fetch_value($pdo, "SELECT full_name FROM students WHERE id = ?", [$studentId], 'طالب');
                    $skipped[] = $studentName . ': ' . safe_exception_message($exception);
                }
            }

            log_audit($pdo, 'bulk_promote', 'student_academic_records', 0, null, [
                'source_academic_year_id' => $batchSourceYearId,
                'target_academic_year_id' => $batchTargetYearId,
                'requested_students' => count($studentIds),
                'promoted_students' => $promoted,
                'graduated_students' => $graduated,
                'skipped_students' => count($skipped),
            ]);

            $message = 'تم ترحيل ' . $promoted . ' طالب';
            if ($graduated > 0) {
                $message .= ' وتخريج ' . $graduated . ' طالب';
            }
            $message .= '.';
            if ($skipped) {
                $message .= ' تعذر ترحيل ' . count($skipped) . ' طالب لعدم استيفاء أحد الشروط.';
                set_flash($promoted || $graduated ? 'warning' : 'danger', $message);
            } else {
                set_flash('success', $message);
            }
        } else {
            throw new RuntimeException('الإجراء المطلوب غير معروف.');
        }
    } catch (Throwable $exception) {
        set_flash('danger', 'تعذر تنفيذ الإجراء: ' . safe_exception_message($exception));
    }

    redirect($promotionUrl($postFilters));
}

$stages = [];
$classes = [];
if ($visibleSchoolIds) {
    $schoolPlaceholders = implode(',', array_fill(0, count($visibleSchoolIds), '?'));
    $stages = fetch_all(
        $pdo,
        "SELECT * FROM education_stages
         WHERE deleted_at IS NULL AND status = 'active'
           AND school_id IN ({$schoolPlaceholders})
         ORDER BY school_id, sort_order, name",
        $visibleSchoolIds
    );
    $classes = fetch_all(
        $pdo,
        "SELECT * FROM classes
         WHERE deleted_at IS NULL AND status = 'active'
           AND school_id IN ({$schoolPlaceholders})
         ORDER BY school_id, stage_id, sort_order, name",
        $visibleSchoolIds
    );
}

$conditions = [
    'student_academic_records.deleted_at IS NULL',
    'students.deleted_at IS NULL',
    'students.status = \'active\'',
    'students.academic_year_id = student_academic_records.academic_year_id',
];
$params = [];
if ($sourceYearId > 0) {
    $conditions[] = 'student_academic_records.academic_year_id = ?';
    $params[] = $sourceYearId;
}
if ($schoolId > 0) {
    $conditions[] = 'student_academic_records.school_id = ?';
    $params[] = $schoolId;
}
if ($stageId > 0) {
    $conditions[] = 'classes.stage_id = ?';
    $params[] = $stageId;
}
if ($classId > 0) {
    $conditions[] = 'student_academic_records.class_id = ?';
    $params[] = $classId;
}
if ($query !== '') {
    $conditions[] = '(students.full_name LIKE ? OR students.student_code LIKE ? OR students.guardian_phone LIKE ?)';
    $like = '%' . $query . '%';
    array_push($params, $like, $like, $like);
}
[$studentScopeSql, $studentScopeParams] = cashbox_scope_sql($pdo, 'student_academic_records.school_id', $currentUser);

$students = fetch_all(
    $pdo,
    "SELECT student_academic_records.*, students.student_code, students.full_name, students.guardian_phone,
            students.annual_fee, schools.name AS school_name, schools.gender, schools.level_type,
            education_stages.name AS stage_name, classes.name AS class_name, classes.sort_order AS class_sort_order,
            COALESCE((SELECT SUM(installments.remaining_amount)
                      FROM installments
                      WHERE installments.student_id = student_academic_records.student_id
                        AND installments.academic_year_id = student_academic_records.academic_year_id
                        AND installments.deleted_at IS NULL
                        AND installments.status NOT IN ('void', 'full_exempt')), 0) AS remaining_balance,
            (SELECT COUNT(*)
             FROM installments
             WHERE installments.student_id = student_academic_records.student_id
               AND installments.academic_year_id = student_academic_records.academic_year_id
               AND installments.deleted_at IS NULL) AS installments_count
     FROM student_academic_records
     INNER JOIN students ON students.id = student_academic_records.student_id
     INNER JOIN schools ON schools.id = student_academic_records.school_id
     INNER JOIN classes ON classes.id = student_academic_records.class_id
     INNER JOIN education_stages ON education_stages.id = classes.stage_id
     WHERE " . implode(' AND ', $conditions) . $studentScopeSql . "
     ORDER BY schools.sort_order, education_stages.sort_order, classes.sort_order, students.full_name",
    array_merge($params, $studentScopeParams)
);

$targetClassesBySourceClass = [];
$summary = [
    'total' => count($students),
    'passed' => 0,
    'settled' => 0,
    'eligible' => 0,
    'waiting_finance' => 0,
];
foreach ($students as &$student) {
    $sourceClassId = (int) $student['class_id'];
    if (!array_key_exists($sourceClassId, $targetClassesBySourceClass)) {
        $targetClassesBySourceClass[$sourceClassId] = promotion_target_class($pdo, $student);
    }
    $targetClass = $targetClassesBySourceClass[$sourceClassId];
    $remainingBalance = max(0.0, (float) $student['remaining_balance']);
    $hasFinancialSetup = (float) $student['annual_fee'] <= 0.001 || (int) $student['installments_count'] > 0;
    $isSettled = $hasFinancialSetup && $remainingBalance <= 0.001;
    $isPassed = $student['result'] === 'passed';
    $hasTargetFinance = !$targetClass || (float) $targetClass['annual_fee'] > 0.001;
    $isEligible = $isPassed && $isSettled && $hasTargetFinance;

    $student['_target_class'] = $targetClass;
    $student['_has_financial_setup'] = $hasFinancialSetup;
    $student['_is_settled'] = $isSettled;
    $student['_is_passed'] = $isPassed;
    $student['_is_eligible'] = $isEligible;

    if ($isPassed) {
        $summary['passed']++;
    }
    if ($isSettled) {
        $summary['settled']++;
    }
    if ($isEligible) {
        $summary['eligible']++;
    }
    if ($isPassed && !$isSettled) {
        $summary['waiting_finance']++;
    }
}
unset($student);

include BASE_PATH . '/includes/header.php';
?>
<section class="card promotion-intro">
    <div class="card-header">
        <div>
            <h2>ترحيل الطلاب للسنة التالية</h2>
            <p class="muted">يُرحَّل فقط الطالب الناجح والمستوفي لجميع أقساط سنة المصدر. الطالب الناجح مع ذمة متبقية يبقى بانتظار التسديد.</p>
        </div>
    </div>
    <form method="get" class="toolbar promotion-filter-form">
        <div class="toolbar-filters">
            <label><span>السنة المصدر</span><select name="source_academic_year_id" required>
                <?php foreach ($years as $year): ?><option value="<?= e((string) $year['id']) ?>" <?= $sourceYearId === (int) $year['id'] ? 'selected' : '' ?>><?= e($year['name']) ?><?= (int) $year['id'] === (int) ($currentYear['id'] ?? 0) ? ' - الحالية' : '' ?></option><?php endforeach; ?>
            </select></label>
            <label><span>السنة الهدف</span><select name="target_academic_year_id">
                <option value="">اختر السنة الهدف</option>
                <?php foreach ($years as $year): ?><?php if ((int) $year['id'] !== $sourceYearId): ?><option value="<?= e((string) $year['id']) ?>" <?= $targetYearId === (int) $year['id'] ? 'selected' : '' ?>><?= e($year['name']) ?></option><?php endif; ?><?php endforeach; ?>
            </select></label>
            <label><span>المدرسة</span><select name="school_id"><option value="">كل المدارس المسموح بها</option><?php foreach ($schools as $school): ?><option value="<?= e((string) $school['id']) ?>" <?= $schoolId === (int) $school['id'] ? 'selected' : '' ?>><?= e($school['name']) ?></option><?php endforeach; ?></select></label>
            <label><span>المرحلة</span><select name="stage_id"><option value="">كل المراحل</option><?php foreach ($stages as $stage): ?><option value="<?= e((string) $stage['id']) ?>" <?= $stageId === (int) $stage['id'] ? 'selected' : '' ?>><?= e($stage['name']) ?></option><?php endforeach; ?></select></label>
            <label><span>الصف</span><select name="class_id"><option value="">كل الصفوف</option><?php foreach ($classes as $class): ?><option value="<?= e((string) $class['id']) ?>" <?= $classId === (int) $class['id'] ? 'selected' : '' ?>><?= e($class['name']) ?></option><?php endforeach; ?></select></label>
            <label><span>بحث عن طالب</span><input type="search" name="q" value="<?= e($query) ?>" placeholder="الاسم أو الرقم التعريفي أو الهاتف"></label>
            <div class="form-actions"><button class="btn btn-info" type="submit">فحص الأهلية</button><a class="btn btn-light" href="<?= url('modules/students/previous.php') ?>">إعادة تعيين</a></div>
        </div>
    </form>
    <?php if ($targetYearId > 0 && !$targetYearIsLater): ?><div class="alert alert-danger">السنة الهدف يجب أن تكون لاحقة لسنة المصدر.</div><?php endif; ?>
</section>

<section class="stats-grid promotion-summary">
    <article class="metric-card"><div><span>طلاب الصف المحدد</span><strong><?= e((string) $summary['total']) ?></strong></div></article>
    <article class="metric-card green"><div><span>الناجحون</span><strong><?= e((string) $summary['passed']) ?></strong></div></article>
    <article class="metric-card blue"><div><span>مستوفون مالياً</span><strong><?= e((string) $summary['settled']) ?></strong></div></article>
    <article class="metric-card gold"><div><span>بانتظار التسديد</span><strong><?= e((string) $summary['waiting_finance']) ?></strong></div></article>
    <article class="metric-card green"><div><span>مؤهلون للترحيل</span><strong><?= e((string) $summary['eligible']) ?></strong></div></article>
</section>

<section class="card">
    <div class="card-header promotion-table-head">
        <div><h2>نتائج وأهلية الترحيل</h2><p class="muted">تُحدد جميع الحالات المؤهلة تلقائياً. يمكن إلغاء تحديد أي طالب قبل تنفيذ الترحيل.</p></div>
        <form method="post" id="bulkPromotionForm" class="inline-form" data-confirm="سيتم ترحيل الطلاب المحددين فقط. لا يمكن التراجع عن الترحيل إلا بإجراء إداري موثق.">
            <?= csrf_field() ?>
            <input type="hidden" name="action" value="promote_selected">
            <?php foreach ($filterValues as $key => $value): ?><input type="hidden" name="<?= e($key) ?>" value="<?= e((string) $value) ?>"><?php endforeach; ?>
            <button class="btn btn-primary" type="submit" <?= !$targetYearIsLater || $summary['eligible'] === 0 ? 'disabled' : '' ?>>ترحيل الطلاب المؤهلين</button>
        </form>
    </div>
    <div class="table-responsive"><table class="table promotion-table" id="promotionStudentsTable" data-table data-page-size="15">
        <thead><tr><th>ترحيل</th><th>الطالب</th><th>المدرسة / الصف</th><th>النتيجة</th><th>الحالة المالية</th><th>وجهة الترحيل</th><th>حالة الأهلية</th><th>إجراءات النتيجة</th></tr></thead>
        <tbody>
        <?php foreach ($students as $student): ?>
            <?php
            $targetClass = $student['_target_class'];
            $resultClass = match ($student['result']) {
                'passed', 'graduated' => 'success',
                'failed' => 'danger',
                default => 'warning',
            };
            $eligibilityLabel = '';
            $eligibilityClass = 'muted';
            if (!$student['_is_passed']) {
                $eligibilityLabel = $student['result'] === 'failed' ? 'راسب - لا يرحل' : 'بانتظار اعتماد النجاح';
                $eligibilityClass = $student['result'] === 'failed' ? 'danger' : 'warning';
            } elseif (!$student['_has_financial_setup']) {
                $eligibilityLabel = 'خطة الأقساط غير منشأة';
                $eligibilityClass = 'danger';
            } elseif (!$student['_is_settled']) {
                $eligibilityLabel = 'ناجح بانتظار التسديد';
                $eligibilityClass = 'danger';
            } elseif ($targetClass && (float) $targetClass['annual_fee'] <= 0.001) {
                $eligibilityLabel = 'قسط الصف الهدف غير محدد';
                $eligibilityClass = 'warning';
            } elseif (!$targetYearIsLater) {
                $eligibilityLabel = 'اختر سنة هدف لاحقة';
                $eligibilityClass = 'warning';
            } else {
                $eligibilityLabel = $targetClass ? 'مؤهل للترحيل' : 'مؤهل للتخريج';
                $eligibilityClass = 'success';
            }
            ?>
            <tr>
                <td><?php if ($student['_is_eligible'] && $targetYearIsLater): ?><input form="bulkPromotionForm" type="checkbox" name="student_ids[]" value="<?= e((string) $student['student_id']) ?>" checked aria-label="تحديد <?= e($student['full_name']) ?> للترحيل"><?php else: ?><span class="muted">-</span><?php endif; ?></td>
                <td><a href="<?= url('modules/students/show.php?id=' . (int) $student['student_id']) ?>"><strong><?= e($student['full_name']) ?></strong><span class="muted"><?= e($student['student_code']) ?> - <?= e($student['guardian_phone']) ?></span></a></td>
                <td><strong><?= e($student['school_name']) ?></strong><span class="muted"><?= e(student_grade_label($student['class_name'] ?? null, $student['stage_name'] ?? null)) ?></span></td>
                <td><span class="badge badge-<?= e($resultClass) ?>"><?= e(academic_record_result_label($student['result'])) ?></span></td>
                <td><?php if (!$student['_has_financial_setup']): ?><span class="badge badge-danger">الأقساط غير منشأة</span><?php elseif ($student['_is_settled']): ?><span class="badge badge-success">مستوفي - <?= money_iqd(0) ?></span><?php else: ?><span class="badge badge-danger">المتبقي <?= money_iqd($student['remaining_balance']) ?></span><?php endif; ?></td>
                <td><?php if ($targetClass): ?><strong><?= e($targetClass['name']) ?></strong><span class="muted"><?= money_iqd($targetClass['annual_fee']) ?> / <?= e((string) class_installments_count($pdo, (int) $targetClass['id'])) ?> دفعات</span><?php else: ?><span class="badge badge-info">تخريج</span><?php endif; ?></td>
                <td><span class="badge badge-<?= e($eligibilityClass) ?>"><?= e($eligibilityLabel) ?></span></td>
                <td class="table-actions">
                    <?php if (empty($student['promoted_at']) && $student['result'] !== 'graduated'): ?>
                        <?php if ($student['result'] !== 'passed'): ?>
                            <form method="post" class="inline-form" data-confirm="سيتم اعتماد الطالب ناجحاً لهذه السنة الدراسية.">
                                <?= csrf_field() ?><input type="hidden" name="action" value="set_result"><input type="hidden" name="student_id" value="<?= e((string) $student['student_id']) ?>"><input type="hidden" name="result" value="passed">
                                <?php foreach ($filterValues as $key => $value): ?><input type="hidden" name="<?= e($key) ?>" value="<?= e((string) $value) ?>"><?php endforeach; ?>
                                <button class="btn btn-primary btn-sm" type="submit">اعتماد ناجح</button>
                            </form>
                        <?php endif; ?>
                        <?php if ($student['result'] !== 'failed'): ?>
                            <form method="post" class="inline-form" data-confirm="سيتم تثبيت نتيجة الطالب راسباً ولن يكون مؤهلاً للترحيل.">
                                <?= csrf_field() ?><input type="hidden" name="action" value="set_result"><input type="hidden" name="student_id" value="<?= e((string) $student['student_id']) ?>"><input type="hidden" name="result" value="failed">
                                <?php foreach ($filterValues as $key => $value): ?><input type="hidden" name="<?= e($key) ?>" value="<?= e((string) $value) ?>"><?php endforeach; ?>
                                <button class="btn btn-light btn-sm" type="submit">تثبيت راسب</button>
                            </form>
                        <?php endif; ?>
                    <?php else: ?><span class="muted">تمت المعالجة</span><?php endif; ?>
                </td>
            </tr>
        <?php endforeach; ?>
        <?php if (!$students): ?><tr><td colspan="8"><div class="empty-state">لا توجد سجلات مطابقة للفلاتر المحددة.</div></td></tr><?php endif; ?>
        </tbody>
    </table></div>
    <div class="pagination" data-table-pagination="promotionStudentsTable"></div>
</section>
<?php include BASE_PATH . '/includes/footer.php'; ?>
