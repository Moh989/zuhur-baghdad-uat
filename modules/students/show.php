<?php
require_once __DIR__ . '/../../core/bootstrap.php';
require_once BASE_PATH . '/includes/functions/student_profile_functions.php';
require_login();
require_any_permission(['students.view', 'students.manage']);

$pageTitle = 'معلومات الطالب';
$activePage = 'students';
$breadcrumb = ['إدارة الطلاب', 'معلومات الطالب', 'السجل الأكاديمي'];

if (!$pdo instanceof PDO) {
    include BASE_PATH . '/includes/header.php';
    include BASE_PATH . '/includes/footer.php';
    exit;
}

$studentId = (int) ($_GET['id'] ?? $_GET['student'] ?? 0);
$student = student_profile_find($pdo, $studentId);
if (!$student) {
    set_flash('danger', 'الطالب المطلوب غير موجود.');
    redirect('modules/students/index.php');
}
if (!cashbox_user_can_access_student($pdo, $studentId, current_user($pdo))) {
    set_flash('danger', 'لا تملك صلاحية عرض هذا الطالب لأنه خارج المدارس المخصصة لك.');
    redirect('modules/students/index.php');
}

ensure_student_academic_record($pdo, $studentId);
$academicRecords = student_profile_academic_records($pdo, $studentId);
$activeStudentProfileTab = 'academic';

include BASE_PATH . '/includes/header.php';
?>
<section class="student-profile-page">
    <?php include BASE_PATH . '/includes/student_profile_header.php'; ?>

    <div class="student-profile-info student-academic-overview">
        <div><span>الرقم التعريفي</span><strong><?= e($student['student_code']) ?></strong></div>
        <div><span>المدرسة</span><strong><?= e($student['school_name']) ?></strong></div>
        <div><span>الصف</span><strong><?= e(student_grade_label($student['class_name'] ?? null, $student['stage_name'] ?? null)) ?></strong></div>
        <div><span>السنة الدراسية</span><strong><?= e($student['academic_year']) ?></strong></div>
        <div><span>رقم الهاتف</span><strong dir="ltr"><?= e($student['guardian_phone'] ?: '-') ?></strong></div>
        <div><span>حالة الطالب</span><strong><?= status_badge($student['status']) ?></strong></div>
    </div>

    <section class="student-profile-section">
        <div class="student-profile-section-head">
            <div>
                <h3>البيانات الأساسية</h3>
                <span>معلومات الطالب وولي الأمر المسجلة في النظام</span>
            </div>
        </div>
        <div class="student-details-grid">
            <div><span>اسم ولي الأمر</span><strong><?= e($student['guardian_name'] ?: '-') ?></strong></div>
            <div><span>الهاتف البديل</span><strong dir="ltr"><?= e($student['alternate_phone'] ?: '-') ?></strong></div>
            <div><span>الجنس</span><strong><?= $student['gender'] === 'female' ? 'أنثى' : 'ذكر' ?></strong></div>
            <div><span>تاريخ الميلاد</span><strong><?= e(short_date($student['birth_date'] ?: null)) ?></strong></div>
            <div><span>رقم الهوية الوطنية</span><strong><?= e($student['national_id'] ?: '-') ?></strong></div>
            <div><span>العنوان</span><strong><?= e($student['address'] ?: '-') ?></strong></div>
            <div class="full"><span>ملاحظات</span><strong><?= e($student['notes'] ?: '-') ?></strong></div>
        </div>
    </section>

    <section class="student-profile-section">
        <div class="student-profile-section-head">
            <div>
                <h3>السجل الأكاديمي</h3>
                <span><?= e((string) count($academicRecords)) ?> سنة دراسية مسجلة</span>
            </div>
        </div>
        <div class="table-responsive">
            <table class="profile-table">
                <thead>
                <tr>
                    <th>السنة الدراسية</th>
                    <th>المدرسة</th>
                    <th>المرحلة</th>
                    <th>الصف</th>
                    <th>النتيجة</th>
                    <th>الترحيل</th>
                    <th>تاريخ الترحيل</th>
                </tr>
                </thead>
                <tbody>
                <?php foreach ($academicRecords as $record): ?>
                    <tr>
                        <td><strong><?= e($record['academic_year']) ?></strong></td>
                        <td><?= e($record['school_name']) ?></td>
                        <td><?= e($record['stage_name']) ?></td>
                        <td><?= e($record['class_name']) ?></td>
                        <td><?= status_badge($record['result']) ?></td>
                        <td>
                            <?php if (!empty($record['promoted_year']) || !empty($record['promoted_class'])): ?>
                                <strong><?= e(($record['promoted_year'] ?? '-') . ' / ' . ($record['promoted_class'] ?? '-')) ?></strong>
                            <?php else: ?>
                                <span class="muted">غير مرحّل</span>
                            <?php endif; ?>
                        </td>
                        <td><?= e(short_date($record['promoted_at'] ?: null)) ?></td>
                    </tr>
                <?php endforeach; ?>
                <?php if (!$academicRecords): ?>
                    <tr><td colspan="7"><div class="empty-state">لا يوجد سجل أكاديمي لهذا الطالب.</div></td></tr>
                <?php endif; ?>
                </tbody>
            </table>
        </div>
    </section>
</section>
<?php include BASE_PATH . '/includes/footer.php'; ?>
