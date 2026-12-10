<?php
require_once __DIR__ . '/../../core/bootstrap.php';
require_once BASE_PATH . '/includes/functions/student_profile_functions.php';
require_login();
require_any_permission(['students.financial', 'students.manage']);

$pageTitle = 'السجل المالي للطالب';
$activePage = 'students';
$breadcrumb = ['إدارة الطلاب', 'معلومات الطالب', 'السجل المالي'];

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
    set_flash('danger', 'لا تملك صلاحية عرض السجل المالي لهذا الطالب لأنه خارج المدارس المخصصة لك.');
    redirect('modules/students/index.php');
}

$financialData = student_profile_financial_data($pdo, $student);
$summary = $financialData['summary'];
$installments = $financialData['installments'];
$activeStudentProfileTab = 'financial';
$studentStatementUrl = url('modules/reports/account_statement.php?' . http_build_query([
    'student_id' => $studentId,
    'academic_year_id' => (int) $student['academic_year_id'],
]));

include BASE_PATH . '/includes/header.php';
?>
<section class="student-profile-page">
    <?php include BASE_PATH . '/includes/student_profile_header.php'; ?>

    <div class="student-finance-strip student-finance-summary">
        <div><span>حساب الطالب</span><strong><?= money_iqd($summary['student_account']) ?></strong></div>
        <div><span>إجمالي الرسوم</span><strong><?= money_iqd($summary['total_fees']) ?></strong></div>
        <div><span>المبلغ المدفوع</span><strong><?= money_iqd($summary['paid_amount']) ?></strong></div>
        <div><span>المبلغ المطفأ</span><strong><?= money_iqd($summary['waived_amount']) ?></strong></div>
        <div><span>المبلغ المتبقي</span><strong><?= money_iqd($summary['remaining_amount']) ?></strong></div>
        <div><span>عدد الأقساط</span><strong><?= e((string) $summary['installments_count']) ?></strong></div>
    </div>

    <div class="student-financial-toolbar">
        <div>
            <strong>السنة الدراسية <?= e($student['academic_year']) ?></strong>
            <span>جميع القيم بالدينار العراقي</span>
        </div>
        <div class="student-report-actions">
            <?php if (can_any(['reports.account_statement', 'reports.finance', 'students.financial', 'students.manage'])): ?>
                <a class="profile-row-action" href="<?= e($studentStatementUrl) ?>">كشف حساب</a>
            <?php endif; ?>
            <?php if (can_any(['payments.create', 'payments.manage'])): ?>
                <button class="profile-row-action primary" type="button" data-open-payment-popup data-student-id="<?= e((string) $studentId) ?>">تسجيل دفعة</button>
            <?php endif; ?>
        </div>
    </div>

    <section class="student-profile-section">
        <div class="student-profile-section-head">
            <div>
                <h3>أقساط الطالب</h3>
                <span><?= e((string) count($installments)) ?> قسط للسنة الدراسية الحالية</span>
            </div>
        </div>
        <div class="table-responsive">
            <table class="profile-table">
                <thead>
                <tr>
                    <th>الرقم التعريفي</th>
                    <th>المبلغ الكامل</th>
                    <th>المبلغ المدفوع</th>
                    <th>المبلغ المطفأ</th>
                    <th>المبلغ المتبقي</th>
                    <th>الحالة</th>
                    <th>تاريخ الاستحقاق</th>
                </tr>
                </thead>
                <tbody>
                <?php foreach ($installments as $installment): ?>
                    <tr>
                        <td><strong><?= e($installment['installment_code']) ?></strong><span class="muted"><?= e($installment['title']) ?></span></td>
                        <td><?= money_iqd($installment['original_amount']) ?></td>
                        <td><?= money_iqd($installment['paid_amount']) ?></td>
                        <td><?= money_iqd($installment['waived_amount']) ?></td>
                        <td><strong><?= money_iqd($installment['remaining_amount']) ?></strong></td>
                        <td><?= status_badge($installment['status']) ?></td>
                        <td><?= e(short_date($installment['due_date'])) ?></td>
                    </tr>
                <?php endforeach; ?>
                <?php if (!$installments): ?>
                    <tr><td colspan="7"><div class="empty-state">لا توجد أقساط مسجلة لهذا الطالب في السنة الدراسية الحالية.</div></td></tr>
                <?php endif; ?>
                </tbody>
            </table>
        </div>
    </section>

</section>
<?php include BASE_PATH . '/includes/footer.php'; ?>
