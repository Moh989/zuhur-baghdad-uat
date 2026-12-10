<?php
require_once __DIR__ . '/../../core/bootstrap.php';
require_login();
require_any_permission(['students.edit', 'students.manage']);

$pageTitle = 'تعديل معلومات الطالب';
$activePage = 'students';
$breadcrumb = ['إدارة الطلاب', 'تعديل معلومات الطالب'];

if (!$pdo instanceof PDO) {
    include BASE_PATH . '/includes/header.php';
    include BASE_PATH . '/includes/footer.php';
    exit;
}

$studentId = (int) ($_GET['id'] ?? $_POST['student_id'] ?? 0);
$student = fetch_one(
    $pdo,
    "SELECT students.*, academic_years.name AS academic_year
     FROM students
     INNER JOIN academic_years ON academic_years.id = students.academic_year_id
     WHERE students.id = ? AND students.deleted_at IS NULL",
    [$studentId]
);
if (!$student) {
    set_flash('danger', 'الطالب المطلوب غير موجود.');
    redirect('modules/students/index.php');
}
if (!cashbox_user_can_access_student($pdo, $studentId, current_user($pdo))) {
    set_flash('danger', 'لا تملك صلاحية تعديل هذا الطالب.');
    redirect('modules/students/index.php');
}

$currentStudentsUser = current_user($pdo);
$schools = cashbox_visible_schools($pdo, $currentStudentsUser);
[$classScopeSql, $classScopeParams] = cashbox_scope_sql($pdo, 'classes.school_id', $currentStudentsUser);
$classes = fetch_all(
    $pdo,
    "SELECT classes.*, schools.name AS school_name, education_stages.name AS stage_name
     FROM classes
     INNER JOIN schools ON schools.id = classes.school_id
     INNER JOIN education_stages ON education_stages.id = classes.stage_id
     WHERE classes.deleted_at IS NULL AND classes.status = 'active'" . $classScopeSql . "
     ORDER BY schools.sort_order, education_stages.sort_order, classes.sort_order, classes.name",
    $classScopeParams
);

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    require_csrf();
    try {
        $classId = (int) ($_POST['class_id'] ?? 0);
        $selectedClass = fetch_one(
            $pdo,
            "SELECT classes.*
             FROM classes
             INNER JOIN schools ON schools.id = classes.school_id
             INNER JOIN education_stages ON education_stages.id = classes.stage_id
             WHERE classes.id = ?
               AND classes.deleted_at IS NULL AND classes.status = 'active'
               AND schools.deleted_at IS NULL AND schools.status = 'active'
               AND education_stages.deleted_at IS NULL AND education_stages.status = 'active'",
            [$classId]
        );
        if (!$selectedClass) {
            throw new RuntimeException('اختر صفاً دراسياً نشطاً.');
        }
        if (!cashbox_user_can_access_school($pdo, (int) $selectedClass['school_id'], $currentStudentsUser)) {
            throw new RuntimeException('لا تملك صلاحية نقل الطالب إلى هذه المدرسة.');
        }
        if ((int) $selectedClass['school_id'] !== (int) ($_POST['school_id'] ?? 0)) {
            throw new RuntimeException('المدرسة لا تتطابق مع الصف المختار.');
        }

        $fullName = clean_string($_POST['full_name'] ?? '');
        $guardianName = clean_string($_POST['guardian_name'] ?? '');
        $guardianPhone = clean_string($_POST['guardian_phone'] ?? '');
        if ($fullName === '' || $guardianName === '' || $guardianPhone === '') {
            throw new RuntimeException('الاسم وبيانات ولي الأمر مطلوبة.');
        }

        $classChanged = (int) $student['class_id'] !== $classId;
        if ($classChanged) {
            $financialRecords = (int) fetch_value(
                $pdo,
                'SELECT COUNT(*) FROM installments WHERE student_id = ? AND deleted_at IS NULL',
                [$studentId],
                0
            );
            if ($financialRecords > 0) {
                throw new RuntimeException('لا يمكن تغيير الصف بعد إنشاء الأقساط. استخدم ترحيل الطلاب في نهاية السنة الدراسية.');
            }
        }

        $photoPath = $student['photo_path'];
        if (!empty($_FILES['photo']['name']) && is_uploaded_file($_FILES['photo']['tmp_name'])) {
            $extension = strtolower(pathinfo($_FILES['photo']['name'], PATHINFO_EXTENSION));
            if (!in_array($extension, ['jpg', 'jpeg', 'png', 'webp'], true)) {
                throw new RuntimeException('صيغة صورة الطالب غير مدعومة.');
            }
            $directory = BASE_PATH . '/uploads/students';
            if (!is_dir($directory) && !mkdir($directory, 0755, true) && !is_dir($directory)) {
                throw new RuntimeException('تعذر تجهيز مجلد صور الطلاب.');
            }
            $photoPath = 'uploads/students/' . $student['student_code'] . '-' . time() . '.' . $extension;
            if (!move_uploaded_file($_FILES['photo']['tmp_name'], BASE_PATH . '/' . $photoPath)) {
                throw new RuntimeException('تعذر رفع صورة الطالب.');
            }
        }

        $annualFee = $classChanged ? normalize_amount($selectedClass['annual_fee']) : (float) $student['annual_fee'];
        $installmentsCount = $classChanged ? class_installments_count($pdo, $classId) : null;
        $pdo->beginTransaction();
        $pdo->prepare(
            "UPDATE students SET
                full_name = ?, birth_date = ?, gender = ?, national_id = ?, address = ?, guardian_name = ?, guardian_phone = ?, alternate_phone = ?,
                school_id = ?, stage_id = ?, class_id = ?, status = ?, notes = ?, photo_path = ?, annual_fee = ?, payment_plan = ?, updated_at = NOW()
             WHERE id = ?"
        )->execute([
            $fullName,
            $_POST['birth_date'] ?: null,
            ($_POST['gender'] ?? 'male') === 'female' ? 'female' : 'male',
            clean_string($_POST['national_id'] ?? ''),
            clean_string($_POST['address'] ?? ''),
            $guardianName,
            $guardianPhone,
            clean_string($_POST['alternate_phone'] ?? ''),
            (int) $selectedClass['school_id'],
            (int) $selectedClass['stage_id'],
            $classId,
            $_POST['status'] ?? 'active',
            clean_string($_POST['notes'] ?? ''),
            $photoPath,
            $annualFee,
            $classChanged ? payment_plan_from_count((int) $installmentsCount) : $student['payment_plan'],
            $studentId,
        ]);
        if ($classChanged) {
            ensure_student_academic_record($pdo, $studentId);
            $pdo->prepare(
                "UPDATE student_academic_records
                 SET school_id = ?, stage_id = ?, class_id = ?, updated_at = NOW()
                 WHERE student_id = ? AND academic_year_id = ? AND deleted_at IS NULL"
            )->execute([(int) $selectedClass['school_id'], (int) $selectedClass['stage_id'], $classId, $studentId, (int) $student['academic_year_id']]);
        }
        log_audit($pdo, 'update_student', 'students', $studentId, $student, [
            'full_name' => $fullName,
            'school_id' => (int) $selectedClass['school_id'],
            'stage_id' => (int) $selectedClass['stage_id'],
            'class_id' => $classId,
            'status' => $_POST['status'] ?? 'active',
        ]);
        $pdo->commit();
        set_flash('success', 'تم تحديث معلومات الطالب بنجاح.');
        redirect('modules/students/show.php?id=' . $studentId);
    } catch (Throwable $exception) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        set_flash('danger', 'تعذر تحديث الطالب: ' . safe_exception_message($exception));
    }
}

$classData = array_map(static fn(array $class): array => [
    'id' => (int) $class['id'], 'school_id' => (int) $class['school_id'], 'stage_id' => (int) $class['stage_id'],
    'name' => $class['name'], 'annual_fee' => (int) $class['annual_fee'], 'installments_count' => (int) $class['installments_count'],
], $classes);
include BASE_PATH . '/includes/header.php';
?>
<section class="card">
    <div class="card-header"><div><h2><?= e($student['full_name']) ?></h2><p class="muted"><?= e($student['student_code']) ?> - السنة الدراسية: <?= e($student['academic_year']) ?></p></div><a class="btn btn-light" href="<?= url('modules/students/show.php?id=' . $studentId) ?>">عودة إلى ملف الطالب</a></div>
    <form method="post" enctype="multipart/form-data" class="form-grid" id="studentEditForm">
        <?= csrf_field() ?><input type="hidden" name="student_id" value="<?= e((string) $studentId) ?>">
        <label><span>الاسم الرباعي</span><input type="text" name="full_name" value="<?= e($student['full_name']) ?>" required></label>
        <label><span>تاريخ الميلاد</span><input type="date" name="birth_date" value="<?= e($student['birth_date'] ?? '') ?>"></label>
        <label><span>الجنس</span><select name="gender"><option value="male" <?= $student['gender'] === 'male' ? 'selected' : '' ?>>ذكر</option><option value="female" <?= $student['gender'] === 'female' ? 'selected' : '' ?>>أنثى</option></select></label>
        <label><span>رقم الهوية أو البطاقة الوطنية</span><input type="text" name="national_id" value="<?= e($student['national_id'] ?? '') ?>"></label>
        <label class="full"><span>العنوان</span><input type="text" name="address" value="<?= e($student['address'] ?? '') ?>"></label>
        <label><span>اسم ولي الأمر</span><input type="text" name="guardian_name" value="<?= e($student['guardian_name']) ?>" required></label>
        <label><span>رقم هاتف ولي الأمر</span><input type="text" name="guardian_phone" value="<?= e($student['guardian_phone']) ?>" required></label>
        <label><span>هاتف بديل</span><input type="text" name="alternate_phone" value="<?= e($student['alternate_phone'] ?? '') ?>"></label>
        <label><span>المدرسة / القسم</span><select name="school_id" id="editStudentSchool" required><?php foreach ($schools as $school): ?><option value="<?= e((string) $school['id']) ?>" <?= (int) $student['school_id'] === (int) $school['id'] ? 'selected' : '' ?>><?= e($school['name']) ?></option><?php endforeach; ?></select></label>
        <label><span>الصف</span><select name="class_id" id="editStudentClass" required></select></label>
        <label><span>حالة الطالب</span><select name="status"><?php foreach (['active' => 'نشط', 'withdrawn' => 'منسحب', 'graduated' => 'متخرج', 'transferred' => 'منقول', 'reserved' => 'محجوز'] as $status => $label): ?><option value="<?= e($status) ?>" <?= $student['status'] === $status ? 'selected' : '' ?>><?= e($label) ?></option><?php endforeach; ?></select></label>
        <label><span>القسط السنوي</span><input type="text" id="editStudentAnnualFee" value="<?= e(money_iqd($student['annual_fee'])) ?>" readonly></label>
        <label><span>صورة الطالب</span><input type="file" name="photo" accept="image/png,image/jpeg,image/webp"></label>
        <label class="full"><span>ملاحظات</span><textarea name="notes"><?= e($student['notes'] ?? '') ?></textarea></label>
        <div class="form-actions"><button class="btn btn-primary" type="submit">حفظ التعديل</button><a class="btn btn-light" href="<?= url('modules/students/show.php?id=' . $studentId) ?>">إلغاء</a></div>
    </form>
</section>
<script>
document.addEventListener('DOMContentLoaded', () => {
    const classes = <?= json_encode($classData, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?>;
    const selectedClass = <?= (int) $student['class_id'] ?>;
    const school = document.getElementById('editStudentSchool');
    const classInput = document.getElementById('editStudentClass');
    const fee = document.getElementById('editStudentAnnualFee');
    const format = (value) => `${Number(value || 0).toLocaleString('en-US')} د.ع`;
    function updateFee() {
        const item = classes.find((row) => String(row.id) === String(classInput.value));
        fee.value = item ? format(item.annual_fee) : '';
    }
    function fillClasses(preserve = false) {
        const items = classes.filter((item) => String(item.school_id) === String(school.value));
        classInput.innerHTML = items.map((item) => `<option value="${item.id}">${item.name}</option>`).join('');
        if (preserve) classInput.value = String(selectedClass);
        updateFee();
    }
    school.addEventListener('change', () => fillClasses(false));
    classInput.addEventListener('change', updateFee);
    fillClasses(true);
});
</script>
<?php include BASE_PATH . '/includes/footer.php'; ?>
