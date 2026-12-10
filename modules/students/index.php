<?php
require_once __DIR__ . '/../../core/bootstrap.php';
require_login();
require_any_permission(['students.view', 'students.manage']);

$pageTitle = 'الطلاب';
$activePage = 'students';
$breadcrumb = ['إدارة الطلاب', 'الطلاب'];

if (!$pdo instanceof PDO) {
    include BASE_PATH . '/includes/header.php';
    include BASE_PATH . '/includes/footer.php';
    exit;
}

// Keep large XLSX uploads on the exact URL already opened by the browser.
// Some hosting redirects module endpoints and converts POST to GET.
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_GET['financial_import_ajax'] ?? '') === '1') {
    require __DIR__ . '/financial_import.php';
    exit;
}

if ($_SERVER['REQUEST_METHOD'] === 'GET' && !empty($_GET['student'])) {
    redirect('modules/students/show.php?id=' . (int) $_GET['student']);
}

$studentResetUser = current_user($pdo);
$currentStudentsUser = $studentResetUser;
$canResetStudentsOnce = students_reset_can_execute($studentResetUser) && can('students.manage');
$studentsResetCompleted = students_reset_is_completed($pdo);
$studentFinancialImportResult = $_SESSION['student_financial_import_result'] ?? null;
unset($_SESSION['student_financial_import_result']);

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'reset_students_once') {
    require_csrf();
    require_permission('students.manage');

    if (!$canResetStudentsOnce) {
        set_flash('danger', 'تصفير الطلاب لمرة واحدة متاح لمدير النظام فقط.');
        redirect('modules/students/index.php');
    }
    if (trim((string) ($_POST['reset_confirmation'] ?? '')) !== 'تصفير جميع الطلاب') {
        set_flash('danger', 'اكتب عبارة "تصفير جميع الطلاب" كاملة لتأكيد العملية.');
        redirect('modules/students/index.php');
    }

    try {
        $result = reset_students_once($pdo, (int) ($studentResetUser['id'] ?? 0), clean_string($_POST['reason'] ?? 'بدء استيراد الطلاب الفعلي'));
        set_flash('success', 'تم تصفير بيانات ' . (int) $result['students'] . ' طالب بنجاح. يمكنك الآن استيراد ملف Excel الفعلي.');
    } catch (Throwable $exception) {
        set_flash('danger', 'تعذر تصفير الطلاب: ' . safe_exception_message($exception));
    }
    redirect('modules/students/index.php');
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    require_csrf();

    $action = $_POST['action'] ?? '';

    if ($action === 'create_student') {
        require_any_permission(['students.create', 'students.manage']);
        try {
            $pdo->beginTransaction();
            $registrationYear = current_academic_year($pdo);
            if (!$registrationYear) {
                throw new RuntimeException('حدد السنة الدراسية الحالية من إعدادات النظام أولاً.');
            }
            $academicYearId = (int) $registrationYear['id'];
            $studentCode = next_serial($pdo, 'students', 'student_code', 'STU');
            $classId = (int) $_POST['class_id'];
            $selectedClass = fetch_one(
                $pdo,
                "SELECT classes.id, classes.school_id, classes.stage_id, classes.annual_fee, classes.installments_count
                 FROM classes
                 INNER JOIN schools ON schools.id = classes.school_id
                 INNER JOIN education_stages ON education_stages.id = classes.stage_id
                 WHERE classes.id = ?
                   AND classes.deleted_at IS NULL AND classes.status = 'active'
                   AND schools.deleted_at IS NULL AND schools.status = 'active'
                   AND education_stages.deleted_at IS NULL AND education_stages.status = 'active'
                 LIMIT 1",
                [$classId]
            );
            if (!$selectedClass) {
                throw new RuntimeException('الصف المختار غير موجود أو غير نشط.');
            }
            $schoolId = (int) $selectedClass['school_id'];
            $stageId = (int) $selectedClass['stage_id'];
            if (!cashbox_user_can_access_school($pdo, $schoolId, $currentStudentsUser)) {
                throw new RuntimeException('لا تملك صلاحية إضافة طالب في هذه المدرسة.');
            }
            if ($schoolId !== (int) ($_POST['school_id'] ?? 0)) {
                throw new RuntimeException('المدرسة لا تتطابق مع الصف المختار. اختر الصف من القائمة المحدثة.');
            }
            $annualFee = (float) $selectedClass['annual_fee'];
            $installmentsCount = max(1, min(12, (int) $selectedClass['installments_count']));
            $paymentPlan = payment_plan_from_count($installmentsCount);
            if ($annualFee <= 0) {
                $annualFee = normalize_amount($_POST['annual_fee'] ?? 0);
            }
            if ($annualFee <= 0) {
                throw new RuntimeException('يجب تحديد القسط السنوي لهذا الصف من إدارة المدارس والصفوف.');
            }
            $statement = $pdo->prepare(
                "INSERT INTO students
                (student_code, full_name, birth_date, gender, national_id, address, guardian_name, guardian_phone, alternate_phone,
                 school_id, stage_id, class_id, academic_year_id, status, notes, annual_fee, payment_plan, created_by, created_at)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, NOW())"
            );
            $statement->execute([
                $studentCode,
                clean_string($_POST['full_name'] ?? ''),
                $_POST['birth_date'] ?: null,
                $_POST['gender'] ?? 'male',
                clean_string($_POST['national_id'] ?? ''),
                clean_string($_POST['address'] ?? ''),
                clean_string($_POST['guardian_name'] ?? ''),
                clean_string($_POST['guardian_phone'] ?? ''),
                clean_string($_POST['alternate_phone'] ?? ''),
                $schoolId,
                $stageId,
                $classId,
                $academicYearId,
                $_POST['status'] ?? 'active',
                clean_string($_POST['notes'] ?? ''),
                $annualFee,
                $paymentPlan,
                (int) $_SESSION['user_id'],
            ]);
            $studentId = (int) $pdo->lastInsertId();
            ensure_student_academic_record($pdo, $studentId);

            if (!empty($_POST['auto_installments']) && $annualFee > 0) {
                create_installments_for_student($pdo, $studentId, $academicYearId, $annualFee, $paymentPlan, $installmentsCount);
            }

            if (!empty($_FILES['photo']['name']) && is_uploaded_file($_FILES['photo']['tmp_name'])) {
                $extension = strtolower(pathinfo($_FILES['photo']['name'], PATHINFO_EXTENSION));
                if (in_array($extension, ['jpg', 'jpeg', 'png', 'webp'], true)) {
                    $path = 'uploads/students/' . $studentCode . '.' . $extension;
                    move_uploaded_file($_FILES['photo']['tmp_name'], BASE_PATH . '/' . $path);
                    $pdo->prepare("UPDATE students SET photo_path = ? WHERE id = ?")->execute([$path, $studentId]);
                }
            }

            log_audit($pdo, 'create', 'students', $studentId, null, ['student_code' => $studentCode]);
            $pdo->commit();
            set_flash('success', 'تم تسجيل الطالب وإنشاء البيانات المالية بنجاح.');
        } catch (Throwable $exception) {
            $pdo->rollBack();
            set_flash('danger', 'تعذر تسجيل الطالب: ' . safe_exception_message($exception));
        }

        redirect('modules/students/index.php');
    }

    if ($action === 'quick_update_student') {
        require_any_permission(['students.edit', 'students.manage']);
        $studentId = (int) ($_POST['student_id'] ?? 0);
        $student = fetch_one($pdo, "SELECT * FROM students WHERE id = ? AND deleted_at IS NULL", [$studentId]);
        if (!$student || !cashbox_user_can_access_student($pdo, $studentId, $currentStudentsUser)) {
            set_flash('danger', 'الطالب المطلوب غير موجود أو خارج المدارس المخصصة لك.');
            redirect('modules/students/index.php');
        }

        try {
            $fullName = preg_replace('/\s+/u', ' ', trim(clean_string($_POST['full_name'] ?? ''))) ?? '';
            $nameParts = preg_split('/\s+/u', $fullName, -1, PREG_SPLIT_NO_EMPTY) ?: [];
            if (count($nameParts) !== 4) {
                throw new RuntimeException('اسم الطالب يجب أن يتكون من أربعة مقاطع حصراً.');
            }

            $guardianPhone = strtr((string) ($_POST['guardian_phone'] ?? ''), [
                '٠' => '0', '١' => '1', '٢' => '2', '٣' => '3', '٤' => '4',
                '٥' => '5', '٦' => '6', '٧' => '7', '٨' => '8', '٩' => '9',
            ]);
            $guardianPhone = preg_replace('/\D+/', '', $guardianPhone) ?? '';
            if (!preg_match('/^\d{11}$/', $guardianPhone)) {
                throw new RuntimeException('رقم الهاتف يجب أن يتكون من 11 رقماً حصراً.');
            }

            $pdo->prepare(
                "UPDATE students
                 SET full_name = ?, guardian_phone = ?, updated_at = NOW()
                 WHERE id = ? AND deleted_at IS NULL"
            )->execute([$fullName, $guardianPhone, $studentId]);

            log_audit($pdo, 'update_student', 'students', $studentId, [
                'full_name' => $student['full_name'],
                'guardian_phone' => $student['guardian_phone'],
            ], [
                'full_name' => $fullName,
                'guardian_phone' => $guardianPhone,
            ]);
            set_flash('success', 'تم تحديث اسم الطالب ورقم الهاتف بنجاح.');
        } catch (Throwable $exception) {
            set_flash('danger', 'تعذر تحديث الطالب: ' . safe_exception_message($exception));
        }
        redirect('modules/students/index.php');
    }

    if ($action === 'delete_student') {
        require_any_permission(['students.delete', 'students.manage']);
        $studentId = (int) ($_POST['student_id'] ?? 0);
        $student = fetch_one($pdo, "SELECT * FROM students WHERE id = ? AND deleted_at IS NULL", [$studentId]);
        if ($student && cashbox_user_can_access_student($pdo, (int) $student['id'], $currentStudentsUser)) {
            $pdo->prepare("UPDATE students SET deleted_at = NOW(), updated_at = NOW() WHERE id = ?")->execute([$studentId]);
            log_audit($pdo, 'soft_delete', 'students', $studentId, $student, null);
            set_flash('success', 'تم حذف الطالب من الواجهة مع الاحتفاظ بسجلاته المالية.');
        }
        redirect('modules/students/index.php');
    }
}

$schools = cashbox_visible_schools($pdo, $currentStudentsUser);
[$classScopeSql, $classScopeParams] = cashbox_scope_sql($pdo, 'classes.school_id', $currentStudentsUser);
$classes = fetch_all(
    $pdo,
    "SELECT classes.*, schools.name AS school_name, education_stages.name AS stage_name
     FROM classes
     INNER JOIN schools ON schools.id = classes.school_id
     INNER JOIN education_stages ON education_stages.id = classes.stage_id
     WHERE classes.deleted_at IS NULL AND classes.status = 'active'" . $classScopeSql . "
     ORDER BY classes.school_id, classes.sort_order",
    $classScopeParams
);
$years = fetch_all($pdo, "SELECT * FROM academic_years WHERE deleted_at IS NULL ORDER BY start_date DESC");
$currentYear = current_academic_year($pdo);
$previousAcademicYear = null;
$futureAcademicYear = null;
if ($currentYear) {
    foreach ($years as $year) {
        if ((string) $year['start_date'] < (string) $currentYear['start_date'] && $previousAcademicYear === null) {
            $previousAcademicYear = $year;
        }
    }
    foreach (array_reverse($years) as $year) {
        if ((string) $year['start_date'] > (string) $currentYear['start_date']) {
            $futureAcademicYear = $year;
            break;
        }
    }
}

[$studentScopeSql, $studentScopeParams] = cashbox_scope_sql($pdo, 'students.school_id', $currentStudentsUser);
$conditions = ["students.deleted_at IS NULL" . $studentScopeSql];
$params = $studentScopeParams;
$selectedAcademicYearId = array_key_exists('academic_year_id', $_GET)
    ? (int) ($_GET['academic_year_id'] ?? 0)
    : (int) ($currentYear['id'] ?? 0);

if (!empty($_GET['q'])) {
    $conditions[] = "(students.full_name LIKE ? OR students.student_code LIKE ? OR students.guardian_phone LIKE ?)";
    $term = '%' . clean_string($_GET['q']) . '%';
    array_push($params, $term, $term, $term);
}
if (!empty($_GET['school_id'])) {
    $conditions[] = "students.school_id = ?";
    $params[] = (int) $_GET['school_id'];
}
if (!empty($_GET['class_id'])) {
    $conditions[] = "students.class_id = ?";
    $params[] = (int) $_GET['class_id'];
}
if (!empty($_GET['status'])) {
    $conditions[] = "students.status = ?";
    $params[] = $_GET['status'];
}
if ($selectedAcademicYearId > 0) {
    $conditions[] = "students.academic_year_id = ?";
    $params[] = $selectedAcademicYearId;
}

$studentsPerPage = 50;
$studentsTotal = (int) fetch_value(
    $pdo,
    "SELECT COUNT(*) FROM students WHERE " . implode(' AND ', $conditions),
    $params,
    0
);
$studentsTotalPages = max(1, (int) ceil($studentsTotal / $studentsPerPage));
$studentsCurrentPage = max(1, min((int) ($_GET['page'] ?? 1), $studentsTotalPages));
$studentsOffset = ($studentsCurrentPage - 1) * $studentsPerPage;

$students = fetch_all(
    $pdo,
    "SELECT students.*, schools.name AS school_name, education_stages.name AS stage_name,
            classes.name AS class_name, academic_years.name AS academic_year
     FROM students
     INNER JOIN schools ON schools.id = students.school_id
     INNER JOIN classes ON classes.id = students.class_id
     INNER JOIN education_stages ON education_stages.id = classes.stage_id
     INNER JOIN academic_years ON academic_years.id = students.academic_year_id
     WHERE " . implode(' AND ', $conditions) . "
     ORDER BY students.id DESC
     LIMIT {$studentsPerPage} OFFSET {$studentsOffset}",
    $params
);

$classData = array_map(static fn(array $class): array => [
    'id' => (int) $class['id'],
    'school_id' => (int) $class['school_id'],
    'stage_id' => (int) $class['stage_id'],
    'name' => $class['name'],
    'school_name' => $class['school_name'],
    'stage_name' => $class['stage_name'],
    'annual_fee' => (int) ($class['annual_fee'] ?? 0),
    'installments_count' => (int) ($class['installments_count'] ?? 3),
], $classes);
include BASE_PATH . '/includes/header.php';
?>
<?php if (is_array($studentFinancialImportResult)): ?>
<section class="card" id="financial-import-result">
    <div class="card-header">
        <div>
            <h2><?= ($studentFinancialImportResult['mode'] ?? '') === 'execute' ? 'نتيجة الاستيراد المالي' : 'نتيجة فحص ملف الأقساط' ?></h2>
            <p><?= e($studentFinancialImportResult['file_name'] ?? '') ?></p>
        </div>
    </div>
    <div class="dashboard-grid four-columns">
        <div class="summary-row"><span>السجلات المقروءة</span><strong><?= e((string) ($studentFinancialImportResult['scanned'] ?? 0)) ?></strong></div>
        <div class="summary-row"><span>الجاهزة</span><strong><?= e((string) ($studentFinancialImportResult['ready'] ?? 0)) ?></strong></div>
        <div class="summary-row"><span>المستوردة</span><strong><?= e((string) ($studentFinancialImportResult['imported'] ?? 0)) ?></strong></div>
        <div class="summary-row"><span>المتجاوزة</span><strong><?= e((string) ($studentFinancialImportResult['skipped'] ?? 0)) ?></strong></div>
    </div>
    <?php if (($studentFinancialImportResult['mode'] ?? '') === 'execute' && !empty($studentFinancialImportResult['reused_students'])): ?>
        <div class="alert alert-info">
            تم ربط <?= e((string) $studentFinancialImportResult['reused_students']) ?> سجل سنة دراسية بطلبة موجودين بدلاً من إنشاء طلبة مكررين.
        </div>
    <?php endif; ?>
    <div class="dashboard-grid two-columns">
        <div class="summary-row"><span><?= ($studentFinancialImportResult['mode'] ?? '') === 'execute' ? 'إجمالي المقبوض المسجل' : 'إجمالي المقبوض المتوقع' ?></span><strong><?= money_iqd($studentFinancialImportResult['received_total'] ?? 0) ?></strong></div>
        <div class="summary-row"><span><?= ($studentFinancialImportResult['mode'] ?? '') === 'execute' ? 'إجمالي الذمم المتبقية' : 'إجمالي الذمم المتوقع' ?></span><strong><?= money_iqd($studentFinancialImportResult['remaining_total'] ?? 0) ?></strong></div>
    </div>
    <?php if (!empty($studentFinancialImportResult['category_counts'])): ?>
        <div class="dashboard-grid four-columns financial-import-categories">
            <?php foreach ($studentFinancialImportResult['category_counts'] as $categoryKey => $category): ?>
                <?php if (empty($category['sheets'])) continue; ?>
                <div class="summary-row">
                    <span><?= e($category['label'] ?? '-') ?></span>
                    <strong><?= e((string) (($studentFinancialImportResult['mode'] ?? '') === 'execute' ? ($category['imported'] ?? 0) : ($category['ready'] ?? 0))) ?> طالب</strong>
                    <?php if (!empty($studentFinancialImportResult['year_assignments'][$categoryKey]['name'])): ?>
                        <small><?= e($studentFinancialImportResult['year_assignments'][$categoryKey]['name']) ?></small>
                    <?php endif; ?>
                    <small><?= money_iqd($category['received_total'] ?? 0) ?> مستلم</small>
                </div>
            <?php endforeach; ?>
        </div>
    <?php endif; ?>
    <?php if (($studentFinancialImportResult['mode'] ?? '') === 'validate'): ?>
        <div class="alert <?= !empty($studentFinancialImportResult['preflight_ready']) ? 'alert-success' : 'alert-warning' ?>">
            <?= !empty($studentFinancialImportResult['preflight_ready'])
                ? 'الفحص ناجح بالكامل. نفّذ الاستيراد من النافذة باستخدام الملف نفسه والإعدادات نفسها.'
                : 'لن يسمح النظام بالتنفيذ حتى تصبح جميع السجلات صالحة بلا أخطاء.' ?>
        </div>
    <?php endif; ?>
    <?php if (!empty($studentFinancialImportResult['excluded_sheets'])): ?>
        <div class="alert alert-info">الأوراق المستبعدة لعدم احتوائها حجوزات قابلة للاستيراد: <?= e(implode('، ', $studentFinancialImportResult['excluded_sheets'])) ?></div>
    <?php endif; ?>
    <?php if (!empty($studentFinancialImportResult['errors'])): ?>
        <details class="import-result-details" open>
            <summary>السجلات التي لم تُستورد</summary>
            <ul><?php foreach (array_slice($studentFinancialImportResult['errors'], 0, 30) as $error): ?><li><?= e($error) ?></li><?php endforeach; ?></ul>
        </details>
    <?php endif; ?>
    <?php if (!empty($studentFinancialImportResult['warnings'])): ?>
        <details class="import-result-details">
            <summary>تنبيهات المطابقة (<?= e((string) ($studentFinancialImportResult['warning_count'] ?? count($studentFinancialImportResult['warnings']))) ?>)</summary>
            <ul><?php foreach (array_slice($studentFinancialImportResult['warnings'], 0, 30) as $warning): ?><li><?= e($warning) ?></li><?php endforeach; ?></ul>
        </details>
    <?php endif; ?>
</section>
<?php endif; ?>
<?php if ($canResetStudentsOnce && !$studentsResetCompleted): ?>
<section class="students-reset-control">
    <details>
        <summary>بدء العمل الفعلي: تصفير الطلاب والبيانات المرتبطة لمرة واحدة</summary>
        <form method="post" class="students-reset-form" data-confirm="سيتم أرشفة كل الطلاب والأقساط والمدفوعات والوصولات والحجوزات الحالية. لا يمكن تكرار هذه العملية. هل تريد المتابعة؟">
            <?= csrf_field() ?>
            <input type="hidden" name="action" value="reset_students_once">
            <label><span>سبب التصفير</span><input type="text" name="reason" value="بدء استيراد الطلاب الفعلي" required></label>
            <label><span>التأكيد</span><input type="text" name="reset_confirmation" placeholder="اكتب: تصفير جميع الطلاب" required></label>
            <button class="btn btn-danger" type="submit">تصفير الطلاب لمرة واحدة</button>
        </form>
    </details>
</section>
<?php endif; ?>

<section class="card">
    <div class="toolbar">
        <div class="toolbar-actions students-toolbar-actions">
            <?php if (is_system_administrator($currentStudentsUser) && can_any(['students.import', 'students.manage'])): ?><button class="btn btn-primary" type="button" data-open-modal="studentsFinancialImportModal">استيراد تقرير الأقساط المالي</button><?php endif; ?>
            <?php if (can_any(['students.import', 'students.manage'])): ?><button class="btn btn-primary" type="button" data-open-modal="studentsImportModal">استيراد طلاب من Excel</button><?php endif; ?>
            <?php if (can_any(['students.create', 'students.manage'])): ?><button class="btn btn-light" type="button" data-open-modal="studentModal">إضافة طالب جديد</button><?php endif; ?>
        </div>
        <form class="toolbar-filters" method="get">
            <input type="search" name="q" value="<?= e($_GET['q'] ?? '') ?>" placeholder="بحث باسم الطالب أو الرقم أو الهاتف">
            <select name="school_id">
                <option value="">كل المدارس / الأقسام</option>
                <?php foreach ($schools as $school): ?>
                    <option value="<?= e((string) $school['id']) ?>" <?= (string) ($_GET['school_id'] ?? '') === (string) $school['id'] ? 'selected' : '' ?>><?= e($school['name']) ?></option>
                <?php endforeach; ?>
            </select>
            <select name="class_id">
                <option value="">كل الصفوف</option>
                <?php foreach ($classes as $class): ?>
                    <option value="<?= e((string) $class['id']) ?>" <?= (string) ($_GET['class_id'] ?? '') === (string) $class['id'] ? 'selected' : '' ?>><?= e($class['school_name'] . ' - ' . $class['name']) ?></option>
                <?php endforeach; ?>
            </select>
            <select name="academic_year_id">
                <option value="">كل السنوات</option>
                <?php foreach ($years as $year): ?>
                    <option value="<?= e((string) $year['id']) ?>" <?= $selectedAcademicYearId === (int) $year['id'] ? 'selected' : '' ?>><?= e($year['name']) ?></option>
                <?php endforeach; ?>
            </select>
            <select name="status">
                <option value="">كل الحالات</option>
                <?php foreach (['active' => 'نشط', 'withdrawn' => 'منسحب', 'graduated' => 'متخرج', 'transferred' => 'منقول', 'reserved' => 'محجوز'] as $value => $label): ?>
                    <option value="<?= e($value) ?>" <?= ($_GET['status'] ?? '') === $value ? 'selected' : '' ?>><?= e($label) ?></option>
                <?php endforeach; ?>
            </select>
            <button class="btn btn-info" type="submit">فلترة</button>
            <a class="btn btn-light" href="<?= url('modules/students/index.php') ?>">مسح</a>
        </form>
    </div>
    <div class="table-responsive">
        <table class="table students-directory-table" id="studentsTable">
            <thead>
            <tr>
                <th>الرقم التعريفي</th>
                <th>الاسم الرباعي</th>
                <th>المدرسة</th>
                <th>رقم الهاتف</th>
                <th>الإجراءات</th>
            </tr>
            </thead>
            <tbody>
            <?php foreach ($students as $student): ?>
                <tr>
                    <td><strong class="student-code-cell"><?= e($student['student_code']) ?></strong></td>
                    <td>
                        <a class="student-name-cell" href="<?= url('modules/students/show.php?id=' . $student['id']) ?>">
                            <strong><?= e($student['full_name']) ?></strong>
                            <span><?= e($student['class_name']) ?></span>
                        </a>
                    </td>
                    <td><strong><?= e($student['school_name']) ?></strong></td>
                    <td><span class="student-phone-cell" dir="ltr"><?= e($student['guardian_phone']) ?></span></td>
                    <td>
                        <div class="student-actions-dropdown" data-floating-actions>
                            <button class="student-actions-trigger" type="button" aria-label="إجراءات <?= e($student['full_name']) ?>" aria-haspopup="menu" aria-expanded="false" data-floating-actions-trigger>
                                <span></span><span></span><span></span>
                            </button>
                            <div class="student-actions-panel" role="menu" hidden data-floating-actions-panel>
                                <div class="student-actions-head">
                                    <strong>إجراءات الطالب</strong>
                                    <span><?= e($student['student_code']) ?></span>
                                </div>
                                <?php if (can_any(['students.edit', 'students.manage'])): ?>
                                    <button
                                        class="student-actions-item student-action-edit"
                                        type="button"
                                        role="menuitem"
                                        data-open-modal="studentQuickEditModal"
                                        data-edit-student
                                        data-student-id="<?= e((string) $student['id']) ?>"
                                        data-student-code="<?= e($student['student_code']) ?>"
                                        data-student-name="<?= e($student['full_name']) ?>"
                                        data-student-phone="<?= e($student['guardian_phone']) ?>"
                                    >
                                        <svg aria-hidden="true" viewBox="0 0 24 24"><path d="M12 20h9"/><path d="M16.5 3.5a2.12 2.12 0 0 1 3 3L8 18l-4 1 1-4Z"/></svg>
                                        <span>تعديل</span>
                                    </button>
                                <?php endif; ?>
                                <a class="student-actions-item" role="menuitem" href="<?= url('modules/students/show.php?id=' . $student['id']) ?>">
                                    <svg aria-hidden="true" viewBox="0 0 24 24"><path d="M2 12s3.5-7 10-7 10 7 10 7-3.5 7-10 7S2 12 2 12Z"/><circle cx="12" cy="12" r="3"/></svg>
                                    <span>عرض معلومات الطالب</span>
                                </a>
                                <?php if (can_any(['students.delete', 'students.manage'])): ?><form method="post" data-confirm="سيتم حذف الطالب من القوائم فقط مع بقاء جميع سجلاته المالية. هل تريد المتابعة؟">
                                    <?= csrf_field() ?>
                                    <input type="hidden" name="action" value="delete_student">
                                    <input type="hidden" name="student_id" value="<?= e((string) $student['id']) ?>">
                                    <button class="student-actions-item danger" type="submit" role="menuitem">
                                        <svg aria-hidden="true" viewBox="0 0 24 24"><path d="M3 6h18"/><path d="M8 6V4h8v2"/><path d="m19 6-1 14H6L5 6"/><path d="M10 11v5M14 11v5"/></svg>
                                        <span>حذف</span>
                                    </button>
                                </form><?php endif; ?>
                            </div>
                        </div>
                    </td>
                </tr>
            <?php endforeach; ?>
            <?php if (!$students): ?>
                <tr><td colspan="5"><div class="empty-state">لا توجد بيانات طلاب مطابقة.</div></td></tr>
            <?php endif; ?>
            </tbody>
        </table>
    </div>
    <?php if ($studentsTotalPages > 1): ?>
        <nav class="attendance-report-pagination" aria-label="صفحات الطلاب">
            <?php
            $studentPageStart = max(1, $studentsCurrentPage - 2);
            $studentPageEnd = min($studentsTotalPages, $studentsCurrentPage + 2);
            $studentPageNumbers = array_values(array_unique(array_filter([
                1,
                ...range($studentPageStart, $studentPageEnd),
                $studentsTotalPages,
            ], static fn(int $pageNumber): bool => $pageNumber >= 1 && $pageNumber <= $studentsTotalPages)));
            sort($studentPageNumbers);
            ?>
            <?php foreach ($studentPageNumbers as $pageNumber): ?>
                <?php $studentPageQuery = array_merge($_GET, ['page' => $pageNumber]); ?>
                <a class="<?= $pageNumber === $studentsCurrentPage ? 'active' : '' ?>" href="?<?= e(http_build_query($studentPageQuery)) ?>"><?= e((string) $pageNumber) ?></a>
            <?php endforeach; ?>
        </nav>
    <?php endif; ?>
</section>

<?php if (is_system_administrator($currentStudentsUser) && can_any(['students.import', 'students.manage'])): ?>
<div class="modal-backdrop" id="studentsFinancialImportModal">
    <div class="modal">
        <div class="modal-header">
            <div>
                <h2>استيراد تقرير الأقساط المالي</h2>
                <p class="muted">ينشئ الطلاب والحجوزات والأقساط والمدفوعات والوصولات والقيود المحاسبية.</p>
            </div>
            <button class="close-modal" type="button" data-close-modal aria-label="إغلاق">×</button>
        </div>
        <div class="modal-body">
            <div class="alert alert-warning full">
                استخدم «فحص الملف» أولاً. تاريخ القيد أدناه هو تاريخ إثبات الأرصدة الافتتاحية لأن الملف لا يحتوي تواريخ كل دفعة أو طريقة دفعها.
            </div>
            <form method="post" action="<?= url('modules/students/index.php?financial_import_ajax=1') ?>" enctype="multipart/form-data" class="form-grid" id="studentsFinancialImportForm">
                <?= csrf_field() ?>
                <input type="hidden" name="upload_token" value="">
                <label class="full"><span>ملف تقرير الأقساط XLSX</span><input type="file" name="students_financial_file" accept=".xlsx,application/vnd.openxmlformats-officedocument.spreadsheetml.sheet" required></label>
                <label><span>سنة شيت السنة الحالية والمكتملة</span>
                    <select name="academic_year_id" required>
                        <?php foreach ($years as $year): ?><option value="<?= e((string) $year['id']) ?>" <?= (int) ($currentYear['id'] ?? 0) === (int) $year['id'] ? 'selected' : '' ?>><?= e($year['name']) ?></option><?php endforeach; ?>
                    </select>
                </label>
                <label><span>سنة شيت السنوات السابقة</span>
                    <select name="previous_academic_year_id">
                        <option value="">تحديد تلقائي حسب السنة الأساسية</option>
                        <?php foreach ($years as $year): ?><option value="<?= e((string) $year['id']) ?>" <?= (int) ($previousAcademicYear['id'] ?? 0) === (int) $year['id'] ? 'selected' : '' ?>><?= e($year['name']) ?></option><?php endforeach; ?>
                    </select>
                </label>
                <label><span>سنة شيت السنوات القادمة</span>
                    <select name="future_academic_year_id">
                        <option value="">تحديد تلقائي حسب السنة الأساسية</option>
                        <?php foreach ($years as $year): ?><option value="<?= e((string) $year['id']) ?>" <?= (int) ($futureAcademicYear['id'] ?? 0) === (int) $year['id'] ? 'selected' : '' ?>><?= e($year['name']) ?></option><?php endforeach; ?>
                    </select>
                </label>
                <label><span>طريقة الدفع التاريخية الافتراضية</span><select name="payment_method"><option value="cash">نقد</option><option value="bank_transfer">دفع إلكتروني / POS</option></select></label>
                <label><span>تاريخ قيد الأرصدة الافتتاحية</span><input type="date" name="posting_date" value="<?= e((string) ($currentYear['start_date'] ?? date('Y-m-d'))) ?>" required></label>
                <label class="field full"><span><input type="checkbox" name="allow_legacy_identity" value="1" checked> السماح بأسماء أو أرقام هاتف قديمة غير مكتملة مع الاحتفاظ بها كما في الملف</span></label>
                <label class="field full"><span><input type="checkbox" name="confirm_financial_import" value="1"> أؤكد أن الاستيراد النهائي سينشئ قيوداً ووصولات وحركات صندوق فعلية</span></label>
                <div class="alert alert-info full" id="studentsFinancialImportFeedback" hidden aria-live="polite"></div>
                <div class="form-actions full">
                    <button class="btn btn-light" type="submit" name="import_mode" value="validate" id="studentsFinancialImportValidate">فحص الملف فقط</button>
                    <button class="btn btn-primary" type="submit" name="import_mode" value="execute" id="studentsFinancialImportExecute">تنفيذ الاستيراد النهائي</button>
                    <button class="btn btn-light" type="button" data-close-modal>إلغاء</button>
                </div>
            </form>
        </div>
    </div>
</div>
<?php endif; ?>

<?php if (can_any(['students.import', 'students.manage'])): ?><div class="modal-backdrop" id="studentsImportModal">
    <div class="modal">
        <div class="modal-header">
            <h2>استيراد طلاب من Excel</h2>
            <button class="close-modal" type="button" data-close-modal aria-label="إغلاق">×</button>
        </div>
        <div class="modal-body">
            <div class="import-template-card">
                <div>
                    <strong>الفورم المعتمد</strong>
                    <span>يحتوي على جميع تفاصيل الطالب والقيم المقبولة للمدرسة والصف.</span>
                </div>
                <a class="btn btn-info" href="<?= url('modules/students/import_template.php') ?>">تحميل الفورم المعتمد</a>
            </div>
            <form method="post" action="<?= url('modules/students/import.php') ?>" enctype="multipart/form-data" class="form-grid">
                <?= csrf_field() ?>
                <label class="full">
                    <span>ملف الطلاب</span>
                    <input type="file" name="students_file" accept=".xlsx,.csv,application/vnd.openxmlformats-officedocument.spreadsheetml.sheet,text/csv" required>
                </label>
                <div class="import-columns full">
                    <?php foreach (['الاسم الرباعي', 'تاريخ الميلاد', 'الجنس', 'رقم الهوية أو البطاقة الوطنية', 'العنوان', 'اسم ولي الأمر', 'رقم هاتف ولي الأمر', 'المدرسة / القسم', 'الصف', 'السنة الدراسية تحدد تلقائياً', 'حالة الطالب', 'خطة الدفع'] as $column): ?>
                        <span><?= e($column) ?></span>
                    <?php endforeach; ?>
                </div>
                <div class="form-actions">
                    <button class="btn btn-primary" type="submit">استيراد الطلاب</button>
                    <button class="btn btn-light" type="button" data-close-modal>إلغاء</button>
                </div>
            </form>
        </div>
    </div>
</div><?php endif; ?>

<?php if (can_any(['students.edit', 'students.manage'])): ?><div class="modal-backdrop" id="studentQuickEditModal">
    <div class="modal student-quick-edit-modal">
        <div class="modal-header">
            <div>
                <h2>تعديل معلومات الطالب</h2>
                <p class="muted" id="studentQuickEditCode">-</p>
            </div>
            <button class="close-modal" type="button" data-close-modal aria-label="إغلاق">×</button>
        </div>
        <div class="modal-body">
            <form method="post" class="form-grid" id="studentQuickEditForm">
                <?= csrf_field() ?>
                <input type="hidden" name="action" value="quick_update_student">
                <input type="hidden" name="student_id" id="studentQuickEditId">
                <label class="full">
                    <span>الاسم الرباعي</span>
                    <input type="text" name="full_name" id="studentQuickEditName" autocomplete="name" placeholder="الاسم الأول الثاني الثالث الرابع" required>
                </label>
                <label class="full">
                    <span>رقم الهاتف</span>
                    <input type="tel" name="guardian_phone" id="studentQuickEditPhone" inputmode="numeric" maxlength="11" pattern="[0-9٠-٩]{11}" placeholder="07XXXXXXXXX" required>
                </label>
                <div class="form-actions">
                    <button class="btn btn-primary" type="submit">حفظ التعديل</button>
                    <button class="btn btn-light" type="button" data-close-modal>إلغاء</button>
                </div>
            </form>
        </div>
    </div>
</div><?php endif; ?>

<?php if (can_any(['students.create', 'students.manage'])): ?><div class="modal-backdrop" id="studentModal">
    <div class="modal">
        <div class="modal-header">
            <h2>إضافة طالب جديد</h2>
            <button class="close-modal" type="button" data-close-modal aria-label="إغلاق">×</button>
        </div>
        <div class="modal-body">
            <form method="post" enctype="multipart/form-data" class="form-grid">
                <?= csrf_field() ?>
                <input type="hidden" name="action" value="create_student">
                <label><span>الاسم الرباعي</span><input type="text" name="full_name" required></label>
                <label><span>تاريخ الميلاد</span><input type="date" name="birth_date"></label>
                <label><span>الجنس</span><select name="gender" required><option value="male">ذكر</option><option value="female">أنثى</option></select></label>
                <label><span>رقم الهوية أو البطاقة الوطنية</span><input type="text" name="national_id"></label>
                <label class="full"><span>العنوان</span><input type="text" name="address"></label>
                <label><span>اسم ولي الأمر</span><input type="text" name="guardian_name" required></label>
                <label><span>رقم هاتف ولي الأمر</span><input type="text" name="guardian_phone" required></label>
                <label><span>هاتف بديل</span><input type="text" name="alternate_phone"></label>
                <label><span>المدرسة / القسم</span>
                    <select name="school_id" id="studentSchoolSelect" required>
                        <option value="">اختر المدرسة / القسم</option>
                        <?php foreach ($schools as $school): ?><option value="<?= e((string) $school['id']) ?>"><?= e($school['name']) ?></option><?php endforeach; ?>
                    </select>
                </label>
                <label><span>الصف</span>
                    <select name="class_id" id="studentClassSelect" required disabled><option value="">اختر المدرسة أولاً</option></select>
                </label>
                <label><span>السنة الدراسية</span>
                    <input type="text" value="<?= e(($currentYear['name'] ?? 'غير محددة') . ' - أيلول إلى أيار') ?>" readonly>
                    <input type="hidden" name="academic_year_id" value="<?= e((string) ($currentYear['id'] ?? '')) ?>">
                </label>
                <label><span>حالة الطالب</span>
                    <select name="status">
                        <option value="active">نشط</option><option value="withdrawn">منسحب</option><option value="graduated">متخرج</option><option value="transferred">منقول</option><option value="reserved">محجوز</option>
                    </select>
                </label>
                <label><span>قيمة القسط السنوي حسب الصف</span><input type="text" name="annual_fee" id="studentAnnualFee" data-money-input readonly required></label>
                <label><span>عدد الدفعات حسب الصف</span><input type="text" id="studentInstallmentsCount" readonly></label>
                <label><span>صورة الطالب اختيارية</span><input type="file" name="photo" accept="image/png,image/jpeg,image/webp"></label>
                <label class="full"><span>ملاحظات</span><textarea name="notes"></textarea></label>
                <label class="field full"><span><input type="checkbox" name="auto_installments" value="1" checked> إنشاء أقساط تلقائياً عند تسجيل الطالب</span></label>
                <div class="form-actions">
                    <button class="btn btn-primary" type="submit">حفظ الطالب</button>
                    <button class="btn btn-light" type="button" data-close-modal>إلغاء</button>
                </div>
            </form>
        </div>
    </div>
</div><?php endif; ?>
<script>
document.addEventListener("DOMContentLoaded", () => {
    const classes = <?= json_encode($classData, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;
    const schoolSelect = document.getElementById("studentSchoolSelect");
    const classSelect = document.getElementById("studentClassSelect");
    const feeInput = document.getElementById("studentAnnualFee");
    const countInput = document.getElementById("studentInstallmentsCount");

    function format(value) {
        return Number(value || 0).toLocaleString("en-US");
    }

    function fillClasses() {
        if (!schoolSelect || !classSelect) return;
        const items = classes.filter((item) => String(item.school_id) === String(schoolSelect.value));
        classSelect.innerHTML = items.length
            ? `<option value="">اختر الصف</option>${items.map((item) => `<option value="${item.id}">${item.name}</option>`).join("")}`
            : '<option value="">لا توجد صفوف نشطة لهذه المدرسة</option>';
        classSelect.disabled = !items.length;
        updateFee();
    }

    function updateFee() {
        const selected = classes.find((item) => String(item.id) === String(classSelect?.value));
        if (feeInput) feeInput.value = selected ? format(selected.annual_fee) : "";
        if (countInput) countInput.value = selected ? `${selected.installments_count || 1} دفعات` : "";
    }

    schoolSelect?.addEventListener("change", fillClasses);
    classSelect?.addEventListener("change", updateFee);
    fillClasses();

    const quickEditId = document.getElementById("studentQuickEditId");
    const quickEditCode = document.getElementById("studentQuickEditCode");
    const quickEditName = document.getElementById("studentQuickEditName");
    const quickEditPhone = document.getElementById("studentQuickEditPhone");
    document.querySelectorAll("[data-edit-student]").forEach((button) => {
        button.addEventListener("click", () => {
            if (quickEditId) quickEditId.value = button.dataset.studentId || "";
            if (quickEditCode) quickEditCode.textContent = button.dataset.studentCode || "";
            if (quickEditName) quickEditName.value = button.dataset.studentName || "";
            if (quickEditPhone) quickEditPhone.value = button.dataset.studentPhone || "";
        });
    });

    document.getElementById("studentQuickEditForm")?.addEventListener("submit", (event) => {
        const normalizedName = (quickEditName?.value || "").trim().replace(/\s+/g, " ");
        const phone = (quickEditPhone?.value || "")
            .replace(/[٠-٩]/g, (digit) => "٠١٢٣٤٥٦٧٨٩".indexOf(digit))
            .replace(/\D/g, "");
        if (normalizedName.split(" ").filter(Boolean).length !== 4) {
            event.preventDefault();
            window.alert("اسم الطالب يجب أن يتكون من أربعة مقاطع حصراً.");
            quickEditName?.focus();
            return;
        }
        if (!/^\d{11}$/.test(phone)) {
            event.preventDefault();
            window.alert("رقم الهاتف يجب أن يتكون من 11 رقماً حصراً.");
            quickEditPhone?.focus();
            return;
        }
        if (quickEditName) quickEditName.value = normalizedName;
        if (quickEditPhone) quickEditPhone.value = phone;
    });

    const financialImportForm = document.getElementById("studentsFinancialImportForm");
    const financialImportValidate = document.getElementById("studentsFinancialImportValidate");
    const financialImportExecute = document.getElementById("studentsFinancialImportExecute");
    const financialImportFeedback = document.getElementById("studentsFinancialImportFeedback");
    const financialImportEndpoint = <?= json_encode(url('modules/students/index.php?financial_import_ajax=1'), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?>;
    const financialImportUploadEndpoint = <?= json_encode(url('modules/students/financial_upload.php'), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?>;
    const financialImportResultUrl = <?= json_encode(url('modules/students/index.php#financial-import-result'), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?>;
    let financialImportReady = false;
    let financialImportUploadToken = "";
    let financialImportUploadedFileKey = "";

    function setFinancialImportReady(ready) {
        financialImportReady = Boolean(ready);
        if (financialImportExecute) {
            financialImportExecute.disabled = !financialImportReady;
            financialImportExecute.title = financialImportReady
                ? "تم فحص الملف وهو جاهز للتنفيذ"
                : "افحص الملف نفسه بنجاح أولاً";
        }
    }

    function showFinancialImportFeedback(message, type, result = null) {
        if (!financialImportFeedback) return;
        financialImportFeedback.hidden = false;
        financialImportFeedback.className = `alert alert-${type} full`;
        financialImportFeedback.textContent = "";
        const title = document.createElement("strong");
        title.textContent = message;
        financialImportFeedback.appendChild(title);
        if (!result) return;

        const counts = document.createElement("div");
        counts.className = "financial-import-inline-summary";
        Object.entries(result.category_counts || {}).forEach(([categoryKey, category]) => {
            if (!Array.isArray(category.sheets) || category.sheets.length === 0) return;
            const item = document.createElement("span");
            const year = result.year_assignments?.[categoryKey]?.name;
            item.textContent = `${category.label}: ${Number(category.ready || 0).toLocaleString("en-US")} سجل${year ? ` - ${year}` : ""}`;
            counts.appendChild(item);
        });
        const total = document.createElement("span");
        total.textContent = `الإجمالي الجاهز: ${Number(result.ready || 0).toLocaleString("en-US")}`;
        counts.appendChild(total);
        financialImportFeedback.appendChild(counts);

        if (Array.isArray(result.excluded_sheets) && result.excluded_sheets.length) {
            const excluded = document.createElement("small");
            excluded.textContent = `الشيتات المستبعدة: ${result.excluded_sheets.join("، ")}`;
            financialImportFeedback.appendChild(excluded);
        }
        if (Array.isArray(result.errors) && result.errors.length) {
            const errors = document.createElement("ul");
            result.errors.slice(0, 8).forEach((error) => {
                const item = document.createElement("li");
                item.textContent = error;
                errors.appendChild(item);
            });
            financialImportFeedback.appendChild(errors);
        }
    }

    function sendFinancialImportRequest(payload) {
        return new Promise((resolve, reject) => {
            const request = new XMLHttpRequest();
            try {
                request.open("POST", financialImportEndpoint, true);
            } catch (error) {
                reject(new Error("تعذر فتح مسار استيراد تقرير الأقساط. حدّث الصفحة وحاول مرة أخرى."));
                return;
            }
            request.setRequestHeader("X-Requested-With", "XMLHttpRequest");
            request.setRequestHeader("Accept", "application/json");
            request.setRequestHeader("Content-Type", "application/x-www-form-urlencoded;charset=UTF-8");
            request.withCredentials = true;
            request.onload = () => {
                let data = null;
                try {
                    data = JSON.parse(request.responseText || "{}");
                } catch (error) {
                    const loginResponse = /\/(?:login|maintenance)\.php(?:$|[?#])/i.test(request.responseURL || "");
                    const errorReference = (request.responseText || "").match(/ERR-\d{8}-\d{6}-[a-f0-9]+/i)?.[0] || "";
                    const statusMessage = request.status === 413
                        ? "رفض الخادم الملف بسبب حد الرفع المسموح في الاستضافة."
                        : `تعذر إكمال فحص الملف من الخادم (HTTP ${request.status || 0}).`;
                    reject(new Error(loginResponse
                        ? "انتهت جلسة الدخول. حدّث الصفحة وسجّل الدخول ثم أعد المحاولة."
                        : `${statusMessage}${errorReference ? ` رقم المتابعة: ${errorReference}` : " راجع سجل الأخطاء."}`));
                    return;
                }
                resolve({
                    ok: request.status >= 200 && request.status < 300,
                    status: request.status,
                    data,
                });
            };
            request.onerror = () => reject(new Error("تعذر الاتصال بخادم الاستيراد. تحقق من الاتصال وحاول مرة أخرى."));
            request.onabort = () => reject(new Error("تم إلغاء رفع ملف تقرير الأقساط."));
            request.send(payload.toString());
        });
    }

    function sendFinancialUploadStep(values) {
        return new Promise((resolve, reject) => {
            const request = new XMLHttpRequest();
            request.open("POST", financialImportUploadEndpoint, true);
            request.setRequestHeader("Accept", "application/json");
            request.setRequestHeader("Content-Type", "application/x-www-form-urlencoded;charset=UTF-8");
            request.withCredentials = true;
            const payload = new URLSearchParams(values);
            payload.set(
                "csrf_token",
                financialImportForm?.querySelector('input[name="csrf_token"]')?.value || ""
            );
            request.onload = () => {
                let data = null;
                try {
                    data = JSON.parse(request.responseText || "{}");
                } catch (error) {
                    reject(new Error(`استجاب خادم رفع الملف بصيغة غير صالحة (HTTP ${request.status || 0}).`));
                    return;
                }
                if (request.status < 200 || request.status >= 300 || !data.ok) {
                    reject(new Error(data.message || `تعذر رفع الملف (HTTP ${request.status || 0}).`));
                    return;
                }
                resolve(data);
            };
            request.onerror = () => reject(new Error("قطع الخادم اتصال رفع الملف. أعد المحاولة بعد تحديث ملفات النظام."));
            request.onabort = () => reject(new Error("تم إلغاء رفع ملف Excel."));
            request.send(payload.toString());
        });
    }

    function readFileChunkAsBase64(blob) {
        return new Promise((resolve, reject) => {
            const reader = new FileReader();
            reader.onload = () => {
                const result = String(reader.result || "");
                const separator = result.indexOf(",");
                if (separator < 0) {
                    reject(new Error("تعذر تجهيز جزء من ملف Excel."));
                    return;
                }
                resolve(result.slice(separator + 1));
            };
            reader.onerror = () => reject(new Error("تعذر قراءة ملف Excel من الجهاز."));
            reader.readAsDataURL(blob);
        });
    }

    function uploadFinancialImportFile() {
        const fileInput = financialImportForm?.querySelector('input[name="students_financial_file"]');
        const tokenInput = financialImportForm?.querySelector('input[name="upload_token"]');
        const file = fileInput?.files?.[0];
        if (!file) {
            return Promise.reject(new Error("اختر ملف تقرير الأقساط بصيغة XLSX."));
        }

        const fileKey = `${file.name}:${file.size}:${file.lastModified}`;
        if (financialImportUploadToken && financialImportUploadedFileKey === fileKey) {
            if (tokenInput) tokenInput.value = financialImportUploadToken;
            return Promise.resolve(financialImportUploadToken);
        }

        return (async () => {
            const start = await sendFinancialUploadStep({
                action: "start",
                file_name: file.name,
                file_size: String(file.size),
            });
            const uploadToken = String(start.upload_token || "");
            if (!uploadToken) {
                throw new Error("لم يُصدر الخادم رمز رفع صالحاً.");
            }

            const chunkSize = 128 * 1024;
            let chunkIndex = 0;
            for (let offset = 0; offset < file.size; offset += chunkSize) {
                const chunk = file.slice(offset, Math.min(offset + chunkSize, file.size));
                const chunkData = await readFileChunkAsBase64(chunk);
                await sendFinancialUploadStep({
                    action: "chunk",
                    upload_token: uploadToken,
                    chunk_index: String(chunkIndex),
                    chunk_data: chunkData,
                });
                chunkIndex += 1;
                const progress = Math.min(100, Math.round(((offset + chunk.size) / file.size) * 100));
                showFinancialImportFeedback(`جارٍ رفع ملف Excel: ${progress}%`, "info");
            }

            const completed = await sendFinancialUploadStep({
                action: "finish",
                upload_token: uploadToken,
            });
            financialImportUploadToken = String(completed.upload_token || uploadToken);
            financialImportUploadedFileKey = fileKey;
            if (tokenInput) tokenInput.value = financialImportUploadToken;
            return financialImportUploadToken;
        })();
    }

    setFinancialImportReady(false);
    financialImportForm?.addEventListener("input", (event) => {
        if (event.target?.name === "confirm_financial_import") return;
        if (event.target?.name === "students_financial_file") {
            financialImportUploadToken = "";
            financialImportUploadedFileKey = "";
            const tokenInput = financialImportForm.querySelector('input[name="upload_token"]');
            if (tokenInput) tokenInput.value = "";
        }
        if (financialImportReady) {
            setFinancialImportReady(false);
            showFinancialImportFeedback("تغيّرت بيانات الاستيراد؛ أعد فحص الملف قبل التنفيذ.", "warning");
        }
    });
    financialImportForm?.addEventListener("submit", async (event) => {
        const submitter = event.submitter;
        const mode = submitter?.value || "";
        if (mode === "execute") {
            if (!financialImportReady) {
                event.preventDefault();
                showFinancialImportFeedback("يجب فحص الملف نفسه بنجاح قبل التنفيذ.", "warning");
                return;
            }
        }
        if (mode !== "validate" && mode !== "execute") return;

        event.preventDefault();
        if (!financialImportForm.reportValidity()) return;
        if (mode === "validate") setFinancialImportReady(false);
        financialImportValidate.disabled = true;
        financialImportExecute.disabled = true;
        showFinancialImportFeedback(
            mode === "execute"
                ? "جارٍ تنفيذ الاستيراد وتسجيل الطلاب والقيود المالية..."
                : "جارٍ رفع الملف وفحص جميع الشيتات ومطابقة الأرصدة والحسابات...",
            "info"
        );
        try {
            const uploadToken = await uploadFinancialImportFile();
            const payload = new URLSearchParams();
            new FormData(financialImportForm).forEach((value, key) => {
                if (key !== "students_financial_file" && typeof value === "string") {
                    payload.append(key, value);
                }
            });
            payload.set("upload_token", uploadToken);
            payload.set("import_mode", mode);
            const response = await sendFinancialImportRequest(payload);
            const data = response.data;
            if (!response.ok || !data.ok) {
                throw new Error(data.message || (mode === "execute" ? "تعذر تنفيذ الاستيراد." : "تعذر فحص الملف."));
            }
            setFinancialImportReady(mode === "validate" && Boolean(data.result?.preflight_ready));
            showFinancialImportFeedback(
                data.message,
                mode === "execute" || data.result?.preflight_ready ? "success" : "warning",
                data.result
            );
            if (mode === "execute") {
                window.setTimeout(() => {
                    window.location.assign(financialImportResultUrl);
                }, 700);
            }
        } catch (error) {
            showFinancialImportFeedback(error.message || "تعذر فحص الملف.", "danger");
        } finally {
            financialImportValidate.disabled = false;
            financialImportExecute.disabled = !financialImportReady;
        }
    });

    window.zuhurFormatMoneyInputs?.();
});
</script>
<?php include BASE_PATH . '/includes/footer.php'; ?>
