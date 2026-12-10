<?php
require_once __DIR__ . '/../../core/bootstrap.php';
require_login();
require_system_administrator();
require_any_permission(['schools.manage', 'settings.manage']);

$pageTitle = 'المدارس والصفوف';
$activePage = 'system';
$breadcrumb = ['إدارة النظام', 'المدارس والصفوف'];

if (!$pdo instanceof PDO) {
    include BASE_PATH . '/includes/header.php';
    include BASE_PATH . '/includes/footer.php';
    exit;
}

$schoolManagementUser = current_user($pdo);
$schoolManagementIsAdmin = is_system_administrator($schoolManagementUser);

function school_management_active_school(PDO $pdo, int $schoolId): ?array
{
    return fetch_one($pdo, 'SELECT * FROM schools WHERE id = ? AND deleted_at IS NULL LIMIT 1', [$schoolId]);
}

/**
 * The legacy schema requires a stage_id on classes and students. The stage is
 * maintained internally so the interface can stay School -> Class.
 */
function school_management_default_stage(PDO $pdo, int $schoolId): array
{
    $school = school_management_active_school($pdo, $schoolId);
    if (!$school) {
        throw new RuntimeException('المدرسة المحددة غير موجودة.');
    }

    $stageName = match ((string) ($school['level_type'] ?? '')) {
        'middle' => 'المرحلة المتوسطة',
        'preparatory' => 'المرحلة الإعدادية',
        default => 'المرحلة الابتدائية',
    };
    $stageName .= ($school['gender'] ?? 'boys') === 'girls' ? ' - بنات' : ' - بنين';

    $stage = fetch_one(
        $pdo,
        "SELECT * FROM education_stages
         WHERE school_id = ? AND name = ?
         ORDER BY (deleted_at IS NULL) DESC, id
         LIMIT 1",
        [$schoolId, $stageName]
    );
    if ($stage) {
        if (!empty($stage['deleted_at']) || ($stage['status'] ?? '') !== 'active') {
            $pdo->prepare(
                "UPDATE education_stages
                 SET deleted_at = NULL, status = 'active', sort_order = 1, updated_at = NOW()
                 WHERE id = ?"
            )->execute([(int) $stage['id']]);
            $stage['deleted_at'] = null;
            $stage['status'] = 'active';
            $stage['sort_order'] = 1;
        }
        return $stage;
    }

    $pdo->prepare(
        "INSERT INTO education_stages (school_id, name, sort_order, status, created_at)
         VALUES (?, ?, 1, 'active', NOW())"
    )->execute([$schoolId, $stageName]);

    return [
        'id' => (int) $pdo->lastInsertId(),
        'school_id' => $schoolId,
        'name' => $stageName,
        'sort_order' => 1,
        'status' => 'active',
    ];
}

function school_management_non_negative_fee(mixed $value): float
{
    $fee = normalize_amount($value);
    if ($fee < 0) {
        throw new RuntimeException('القسط السنوي لا يمكن أن يكون بالسالب.');
    }

    return $fee;
}

function school_management_installments_count(mixed $value): int
{
    $count = filter_var($value, FILTER_VALIDATE_INT, [
        'options' => ['min_range' => 1, 'max_range' => 12],
    ]);
    if ($count === false) {
        throw new RuntimeException('عدد الدفعات يجب أن يكون رقماً صحيحاً من 1 إلى 12.');
    }

    return (int) $count;
}

function school_management_assert_saved_installments_count(PDO $pdo, int $classId, int $expectedCount): void
{
    $storedCount = (int) fetch_value(
        $pdo,
        'SELECT installments_count FROM classes WHERE id = ? AND deleted_at IS NULL',
        [$classId],
        0
    );
    if ($storedCount !== $expectedCount) {
        throw new RuntimeException(
            'قاعدة البيانات لم تثبت عدد الدفعات المطلوب. القيمة المطلوبة '
            . $expectedCount . ' والمحفوظة ' . $storedCount
            . '. طبّق تحديث حد الدفعات حتى 12 ثم أعد المحاولة.'
        );
    }
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    require_csrf();
    $action = (string) ($_POST['action'] ?? '');

    try {
        if ($action === 'restore_core_structure') {
            if (!initial_setup_can_execute(current_user($pdo))) {
                throw new RuntimeException('استعادة المدارس والصفوف الأساسية متاحة لمدير النظام فقط.');
            }
            $result = restore_core_structure($pdo);
            set_flash('success', 'تمت استعادة ' . $result['schools'] . ' مدارس و' . $result['classes'] . ' صفوف جديدة.');
        }

        if ($action === 'create_school' || $action === 'update_school') {
            $schoolId = (int) ($_POST['school_id'] ?? 0);
            $name = clean_string($_POST['name'] ?? '');
            $code = strtoupper(clean_string($_POST['code'] ?? ''));
            $gender = in_array($_POST['gender'] ?? '', ['boys', 'girls'], true) ? $_POST['gender'] : 'boys';
            $level = in_array($_POST['level_type'] ?? '', ['primary', 'middle', 'preparatory'], true)
                ? $_POST['level_type']
                : 'primary';
            $status = in_array($_POST['status'] ?? '', ['active', 'inactive'], true) ? $_POST['status'] : 'active';
            if ($name === '' || $code === '') {
                throw new RuntimeException('اسم المدرسة ورمزها مطلوبان.');
            }

            if ($action === 'create_school') {
                if (!$schoolManagementIsAdmin) {
                    throw new RuntimeException('إضافة مدرسة جديدة متاحة لمدير النظام فقط.');
                }
                $pdo->prepare(
                    "INSERT INTO schools (name, code, gender, level_type, sort_order, status, created_at)
                     VALUES (?, ?, ?, ?, ?, ?, NOW())"
                )->execute([$name, $code, $gender, $level, (int) ($_POST['sort_order'] ?? 0), $status]);
                $newId = (int) $pdo->lastInsertId();
                school_management_default_stage($pdo, $newId);
                log_audit($pdo, 'create', 'schools', $newId, null, ['name' => $name, 'code' => $code]);
                set_flash('success', 'تمت إضافة المدرسة.');
            } else {
                $old = school_management_active_school($pdo, $schoolId);
                if (!$old) {
                    throw new RuntimeException('المدرسة المطلوب تعديلها غير موجودة.');
                }
                if (!cashbox_user_can_access_school($pdo, $schoolId, $schoolManagementUser)) {
                    throw new RuntimeException('لا تملك صلاحية تعديل هذه المدرسة.');
                }
                $pdo->prepare(
                    'UPDATE schools SET name = ?, code = ?, gender = ?, level_type = ?, sort_order = ?, status = ?, updated_at = NOW() WHERE id = ?'
                )->execute([$name, $code, $gender, $level, (int) ($_POST['sort_order'] ?? 0), $status, $schoolId]);
                log_audit($pdo, 'update', 'schools', $schoolId, $old, ['name' => $name, 'code' => $code, 'status' => $status]);
                set_flash('success', 'تم تعديل بيانات المدرسة.');
            }
        }

        if ($action === 'delete_school') {
            $schoolId = (int) ($_POST['school_id'] ?? 0);
            $school = school_management_active_school($pdo, $schoolId);
            if (!$school) {
                throw new RuntimeException('المدرسة غير موجودة.');
            }
            if (!cashbox_user_can_access_school($pdo, $schoolId, $schoolManagementUser)) {
                throw new RuntimeException('لا تملك صلاحية حذف هذه المدرسة.');
            }
            $studentsCount = (int) fetch_value(
                $pdo,
                'SELECT COUNT(*) FROM students WHERE school_id = ? AND deleted_at IS NULL',
                [$schoolId],
                0
            );
            if ($studentsCount > 0) {
                throw new RuntimeException('لا يمكن حذف مدرسة مرتبطة بطلاب. انقل أو أرشف الطلاب أولاً.');
            }

            $pdo->beginTransaction();
            $pdo->prepare(
                "UPDATE classes SET deleted_at = NOW(), status = 'inactive', updated_at = NOW()
                 WHERE school_id = ? AND deleted_at IS NULL"
            )->execute([$schoolId]);
            $pdo->prepare(
                "UPDATE education_stages SET deleted_at = NOW(), status = 'inactive', updated_at = NOW()
                 WHERE school_id = ? AND deleted_at IS NULL"
            )->execute([$schoolId]);
            $pdo->prepare(
                "UPDATE schools SET deleted_at = NOW(), status = 'inactive', updated_at = NOW() WHERE id = ?"
            )->execute([$schoolId]);
            if (database_table_exists($pdo, 'user_school_assignments')) {
                $pdo->prepare('DELETE FROM user_school_assignments WHERE school_id = ?')->execute([$schoolId]);
            }
            log_audit($pdo, 'soft_delete', 'schools', $schoolId, $school, ['reason' => 'حذف المدرسة وصفوفها الفارغة']);
            $pdo->commit();
            set_flash('success', 'تم حذف المدرسة وصفوفها منطقياً.');
        }

        if ($action === 'create_class' || $action === 'update_class') {
            $classId = (int) ($_POST['class_id'] ?? 0);
            $schoolId = (int) ($_POST['school_id'] ?? 0);
            $name = clean_string($_POST['name'] ?? '');
            $fee = school_management_non_negative_fee($_POST['annual_fee'] ?? 0);
            $installmentsCount = school_management_installments_count($_POST['installments_count'] ?? null);
            $status = in_array($_POST['status'] ?? '', ['active', 'inactive'], true) ? $_POST['status'] : 'active';
            $school = school_management_active_school($pdo, $schoolId);
            if (!$school || $name === '') {
                throw new RuntimeException('اختر المدرسة وأدخل اسم الصف.');
            }
            if ($fee <= 0) {
                throw new RuntimeException('قيمة القسط السنوي يجب أن تكون أكبر من صفر.');
            }
            if (!cashbox_user_can_access_school($pdo, $schoolId, $schoolManagementUser)) {
                throw new RuntimeException('لا تملك صلاحية إدارة صفوف هذه المدرسة.');
            }
            $stage = school_management_default_stage($pdo, $schoolId);
            $stageId = (int) $stage['id'];
            $pdo->beginTransaction();

            if ($action === 'create_class') {
                $pdo->prepare(
                    "INSERT INTO classes
                        (school_id, stage_id, name, annual_fee, installments_count, sort_order, status, created_at)
                     VALUES (?, ?, ?, ?, ?, ?, ?, NOW())"
                )->execute([
                    $schoolId,
                    $stageId,
                    $name,
                    $fee,
                    $installmentsCount,
                    (int) ($_POST['sort_order'] ?? 0),
                    $status,
                ]);
                $newId = (int) $pdo->lastInsertId();
                school_management_assert_saved_installments_count($pdo, $newId, $installmentsCount);
                log_audit($pdo, 'create', 'classes', $newId, null, [
                    'school_id' => $schoolId,
                    'name' => $name,
                    'annual_fee' => $fee,
                    'installments_count' => $installmentsCount,
                ]);
                set_flash('success', 'تمت إضافة الصف واعتماد ' . $installmentsCount . ' دفعة.');
            } else {
                $old = fetch_one($pdo, 'SELECT * FROM classes WHERE id = ? AND deleted_at IS NULL', [$classId]);
                if (!$old) {
                    throw new RuntimeException('الصف المطلوب تعديله غير موجود.');
                }
                if (!cashbox_user_can_access_school($pdo, (int) $old['school_id'], $schoolManagementUser)) {
                    throw new RuntimeException('لا تملك صلاحية تعديل هذا الصف.');
                }
                if ((int) $old['school_id'] !== $schoolId) {
                    $studentsCount = (int) fetch_value(
                        $pdo,
                        'SELECT COUNT(*) FROM students WHERE class_id = ? AND deleted_at IS NULL',
                        [$classId],
                        0
                    );
                    if ($studentsCount > 0) {
                        throw new RuntimeException('لا يمكن نقل صف مرتبط بطلاب إلى مدرسة أخرى.');
                    }
                }
                $pdo->prepare(
                    "UPDATE classes
                     SET school_id = ?, stage_id = ?, name = ?, annual_fee = ?, installments_count = ?,
                         sort_order = ?, status = ?, updated_at = NOW()
                     WHERE id = ?"
                )->execute([
                    $schoolId,
                    $stageId,
                    $name,
                    $fee,
                    $installmentsCount,
                    (int) ($_POST['sort_order'] ?? 0),
                    $status,
                    $classId,
                ]);
                school_management_assert_saved_installments_count($pdo, $classId, $installmentsCount);
                log_audit($pdo, 'update', 'classes', $classId, $old, [
                    'school_id' => $schoolId,
                    'name' => $name,
                    'annual_fee' => $fee,
                    'installments_count' => $installmentsCount,
                    'status' => $status,
                ]);
                set_flash('success', 'تم تعديل الصف واعتماد ' . $installmentsCount . ' دفعة بنجاح.');
            }
            $pdo->commit();
        }

        if ($action === 'delete_class') {
            $classId = (int) ($_POST['class_id'] ?? 0);
            $class = fetch_one($pdo, 'SELECT * FROM classes WHERE id = ? AND deleted_at IS NULL', [$classId]);
            if (!$class) {
                throw new RuntimeException('الصف غير موجود.');
            }
            if (!cashbox_user_can_access_school($pdo, (int) $class['school_id'], $schoolManagementUser)) {
                throw new RuntimeException('لا تملك صلاحية حذف هذا الصف.');
            }
            $studentsCount = (int) fetch_value(
                $pdo,
                'SELECT COUNT(*) FROM students WHERE class_id = ? AND deleted_at IS NULL',
                [$classId],
                0
            );
            if ($studentsCount > 0) {
                throw new RuntimeException('لا يمكن حذف صف مرتبط بطلاب.');
            }
            $pdo->prepare(
                "UPDATE classes SET deleted_at = NOW(), status = 'inactive', updated_at = NOW() WHERE id = ?"
            )->execute([$classId]);
            log_audit($pdo, 'soft_delete', 'classes', $classId, $class, null);
            set_flash('success', 'تم حذف الصف منطقياً.');
        }
    } catch (Throwable $exception) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        set_flash('danger', 'تعذر حفظ البيانات: ' . safe_exception_message($exception));
    }

    redirect('modules/system/schools.php');
}

[$managedSchoolScopeSql, $managedSchoolScopeParams] = cashbox_scope_sql($pdo, 'schools.id', $schoolManagementUser);
$schools = fetch_all(
    $pdo,
    'SELECT * FROM schools WHERE deleted_at IS NULL' . $managedSchoolScopeSql . ' ORDER BY sort_order, name',
    $managedSchoolScopeParams
);
[$managedClassScopeSql, $managedClassScopeParams] = cashbox_scope_sql($pdo, 'classes.school_id', $schoolManagementUser);
$classes = fetch_all(
    $pdo,
    "SELECT classes.*, schools.name AS school_name
     FROM classes
     INNER JOIN schools ON schools.id = classes.school_id
     WHERE classes.deleted_at IS NULL" . $managedClassScopeSql . '
     ORDER BY schools.sort_order, classes.sort_order, classes.name',
    $managedClassScopeParams
);

$editSchoolId = (int) ($_GET['edit_school'] ?? 0);
$editClassId = (int) ($_GET['edit_class'] ?? 0);
$editSchool = $editSchoolId > 0 && cashbox_user_can_access_school($pdo, $editSchoolId, $schoolManagementUser)
    ? school_management_active_school($pdo, $editSchoolId)
    : null;
$editClass = $editClassId > 0
    ? fetch_one(
        $pdo,
        'SELECT * FROM classes WHERE id = ? AND deleted_at IS NULL' . $managedClassScopeSql,
        array_merge([$editClassId], $managedClassScopeParams)
    )
    : null;

include BASE_PATH . '/includes/header.php';
?>
<?php if ((!$schools || !$classes) && initial_setup_can_execute(current_user($pdo))): ?>
<section class="card">
    <div class="card-header">
        <div>
            <h2>استعادة المدارس والصفوف الأساسية</h2>
            <p>ينشئ المدارس الست وصفوفها الأساسية فقط، دون إضافة أي طالب أو حركة مالية.</p>
        </div>
        <form method="post" data-confirm="سيتم إضافة المدارس والصفوف الأساسية الناقصة فقط. هل تريد المتابعة؟">
            <?= csrf_field() ?>
            <input type="hidden" name="action" value="restore_core_structure">
            <button class="btn btn-primary" type="submit">استعادة المدارس والصفوف</button>
        </form>
    </div>
</section>
<?php endif; ?>

<div class="layout-grid two-columns">
    <?php if ($schoolManagementIsAdmin || $editSchool): ?>
    <section class="card" id="school-form">
        <div class="card-header"><h2><?= $editSchool ? 'تعديل المدرسة' : 'إضافة مدرسة' ?></h2></div>
        <form method="post" class="form-grid">
            <?= csrf_field() ?>
            <input type="hidden" name="action" value="<?= $editSchool ? 'update_school' : 'create_school' ?>">
            <?php if ($editSchool): ?><input type="hidden" name="school_id" value="<?= e((string) $editSchool['id']) ?>"><?php endif; ?>
            <label><span>اسم المدرسة</span><input name="name" value="<?= e($editSchool['name'] ?? '') ?>" required></label>
            <label><span>الرمز</span><input name="code" value="<?= e($editSchool['code'] ?? '') ?>" required></label>
            <label><span>الجنس</span><select name="gender"><option value="boys" <?= ($editSchool['gender'] ?? '') === 'boys' ? 'selected' : '' ?>>بنين</option><option value="girls" <?= ($editSchool['gender'] ?? '') === 'girls' ? 'selected' : '' ?>>بنات</option></select></label>
            <label><span>نوع المدرسة</span><select name="level_type"><option value="primary" <?= ($editSchool['level_type'] ?? '') === 'primary' ? 'selected' : '' ?>>ابتدائية</option><option value="middle" <?= ($editSchool['level_type'] ?? '') === 'middle' ? 'selected' : '' ?>>متوسطة</option><option value="preparatory" <?= ($editSchool['level_type'] ?? '') === 'preparatory' ? 'selected' : '' ?>>إعدادية</option></select></label>
            <label><span>الترتيب</span><input type="number" name="sort_order" value="<?= e((string) ($editSchool['sort_order'] ?? 1)) ?>"></label>
            <label><span>الحالة</span><select name="status"><option value="active" <?= ($editSchool['status'] ?? 'active') === 'active' ? 'selected' : '' ?>>نشطة</option><option value="inactive" <?= ($editSchool['status'] ?? '') === 'inactive' ? 'selected' : '' ?>>متوقفة</option></select></label>
            <div class="form-actions">
                <button class="btn btn-primary" type="submit"><?= $editSchool ? 'حفظ التعديل' : 'إضافة المدرسة' ?></button>
                <?php if ($editSchool): ?><a class="btn btn-light" href="<?= url('modules/system/schools.php') ?>">إلغاء</a><?php endif; ?>
            </div>
        </form>
    </section>
    <?php endif; ?>

    <section class="card" id="class-form">
        <div class="card-header">
            <div>
                <h2><?= $editClass ? 'تعديل الصف' : 'إضافة صف' ?></h2>
                <p>القسط السنوي وعدد الدفعات يُحددان لكل صف مباشرة.</p>
            </div>
        </div>
        <form method="post" class="form-grid">
            <?= csrf_field() ?>
            <input type="hidden" name="action" value="<?= $editClass ? 'update_class' : 'create_class' ?>">
            <?php if ($editClass): ?><input type="hidden" name="class_id" value="<?= e((string) $editClass['id']) ?>"><?php endif; ?>
            <label><span>المدرسة</span><select name="school_id" required><?php foreach ($schools as $school): ?><option value="<?= e((string) $school['id']) ?>" <?= (int) ($editClass['school_id'] ?? 0) === (int) $school['id'] ? 'selected' : '' ?>><?= e($school['name']) ?></option><?php endforeach; ?></select></label>
            <label><span>اسم الصف</span><input name="name" value="<?= e($editClass['name'] ?? '') ?>" required></label>
            <label><span>القسط السنوي</span><input name="annual_fee" data-money-input inputmode="numeric" value="<?= e(iqd_number($editClass['annual_fee'] ?? 0)) ?>" required></label>
            <label><span>عدد الدفعات</span><input type="number" name="installments_count" min="1" max="12" value="<?= e((string) ($editClass['installments_count'] ?? 3)) ?>" required></label>
            <label><span>الترتيب</span><input type="number" name="sort_order" value="<?= e((string) ($editClass['sort_order'] ?? 1)) ?>"></label>
            <label><span>الحالة</span><select name="status"><option value="active" <?= ($editClass['status'] ?? 'active') === 'active' ? 'selected' : '' ?>>نشط</option><option value="inactive" <?= ($editClass['status'] ?? '') === 'inactive' ? 'selected' : '' ?>>متوقف</option></select></label>
            <div class="form-actions">
                <button class="btn btn-primary" type="submit"><?= $editClass ? 'حفظ التعديل' : 'إضافة الصف' ?></button>
                <?php if ($editClass): ?><a class="btn btn-light" href="<?= url('modules/system/schools.php') ?>">إلغاء</a><?php endif; ?>
            </div>
        </form>
    </section>
</div>

<section class="card">
    <div class="card-header"><h2>المدارس</h2></div>
    <div class="table-responsive">
        <table class="table compact" id="schoolsTable" data-table data-page-size="10">
            <thead><tr><th>اسم المدرسة</th><th>الرمز</th><th>الجنس</th><th>النوع</th><th>الترتيب</th><th>الحالة</th><th>الإجراءات</th></tr></thead>
            <tbody>
            <?php foreach ($schools as $school): ?>
                <tr>
                    <td><?= e($school['name']) ?></td>
                    <td><?= e($school['code']) ?></td>
                    <td><?= $school['gender'] === 'boys' ? 'بنين' : 'بنات' ?></td>
                    <td><?= e(school_level_label($school['level_type'])) ?></td>
                    <td><?= e((string) $school['sort_order']) ?></td>
                    <td><?= status_badge($school['status']) ?></td>
                    <td class="table-actions">
                        <a class="btn btn-light btn-sm" href="<?= url('modules/system/schools.php?edit_school=' . (int) $school['id'] . '#school-form') ?>">تعديل</a>
                        <form method="post" class="inline-form" data-confirm="سيتم حذف المدرسة وصفوفها الفارغة منطقياً. هل تريد المتابعة؟">
                            <?= csrf_field() ?><input type="hidden" name="action" value="delete_school"><input type="hidden" name="school_id" value="<?= e((string) $school['id']) ?>">
                            <button class="btn btn-danger btn-sm" type="submit">حذف</button>
                        </form>
                    </td>
                </tr>
            <?php endforeach; ?>
            <?php if (!$schools): ?><tr><td colspan="7"><div class="empty-state">لا توجد مدارس. أضف مدرسة أو استخدم استعادة البنية الأساسية.</div></td></tr><?php endif; ?>
            </tbody>
        </table>
    </div>
    <div class="pagination" data-table-pagination="schoolsTable"></div>
</section>

<section class="card">
    <div class="card-header">
        <div>
            <h2>الصفوف والأقساط السنوية</h2>
            <p>كل صف مرتبط بمدرسة مباشرة، وقيمه هي المصدر المعتمد عند تسجيل الطالب أو حجز المقعد.</p>
        </div>
    </div>
    <div class="table-responsive">
        <table class="table" id="classesTable" data-table data-page-size="14">
            <thead><tr><th>المدرسة</th><th>الصف</th><th>القسط السنوي</th><th>عدد الدفعات</th><th>الترتيب</th><th>الحالة</th><th>الإجراءات</th></tr></thead>
            <tbody>
            <?php foreach ($classes as $class): ?>
                <tr>
                    <td><?= e($class['school_name']) ?></td>
                    <td><?= e($class['name']) ?></td>
                    <td><?= money_iqd($class['annual_fee']) ?></td>
                    <td><?= e((string) $class['installments_count']) ?></td>
                    <td><?= e((string) $class['sort_order']) ?></td>
                    <td><?= status_badge($class['status']) ?></td>
                    <td class="table-actions">
                        <a class="btn btn-light btn-sm" href="<?= url('modules/system/schools.php?edit_class=' . (int) $class['id'] . '#class-form') ?>">تعديل</a>
                        <form method="post" class="inline-form" data-confirm="سيتم حذف الصف منطقياً. هل تريد المتابعة؟">
                            <?= csrf_field() ?><input type="hidden" name="action" value="delete_class"><input type="hidden" name="class_id" value="<?= e((string) $class['id']) ?>">
                            <button class="btn btn-danger btn-sm" type="submit">حذف</button>
                        </form>
                    </td>
                </tr>
            <?php endforeach; ?>
            <?php if (!$classes): ?><tr><td colspan="7"><div class="empty-state">لا توجد صفوف. أضف مدرسة ثم أضف صفوفها.</div></td></tr><?php endif; ?>
            </tbody>
        </table>
    </div>
    <div class="pagination" data-table-pagination="classesTable"></div>
</section>
<?php include BASE_PATH . '/includes/footer.php'; ?>
