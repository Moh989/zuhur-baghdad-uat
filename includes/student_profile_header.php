<?php
$activeStudentProfileTab = $activeStudentProfileTab ?? 'academic';
$avatar = !empty($student['photo_path']) ? url($student['photo_path']) : school_logo_url($pdo);
$canViewStudentFinancial = can_any(['students.financial', 'students.manage']);
$studentOperationMetadata = [
    'created_by' => 'غير معروف',
    'created_username' => null,
    'created_at' => $student['created_at'] ?? null,
    'updated_by' => null,
    'updated_username' => null,
    'updated_at' => null,
    'updated_action' => null,
];
if (function_exists('audit_record_metadata')) {
    try {
        $studentOperationMetadata = audit_record_metadata(
            $pdo,
            'students',
            (int) $student['id'],
            !empty($student['created_by']) ? (int) $student['created_by'] : null,
            $student['created_at'] ?? null
        );
    } catch (Throwable $exception) {
        error_log('Student profile audit metadata fallback: ' . $exception->getMessage());
    }
}
$studentAuditDatetimeLabel = static function (?string $datetime): string {
    if (function_exists('audit_datetime_label')) {
        return audit_datetime_label($datetime);
    }
    if (!$datetime) {
        return '-';
    }
    $timestamp = strtotime($datetime);
    return $timestamp ? date('Y/m/d - H:i:s', $timestamp) : '-';
};
?>
<div class="student-profile-hero">
    <div class="student-profile-cover">
        <img src="<?= e(school_logo_url($pdo)) ?>" alt="" aria-hidden="true">
    </div>
    <div class="student-profile-main">
        <img class="student-profile-avatar" src="<?= e($avatar) ?>" alt="صورة الطالب">
        <div class="student-profile-title">
            <span><?= e($student['student_code']) ?></span>
            <h2><?= e($student['full_name']) ?></h2>
            <p><?= e($student['school_name'] . ' / ' . student_grade_label($student['class_name'] ?? null, $student['stage_name'] ?? null)) ?></p>
            <?= status_badge($student['status']) ?>
        </div>
        <div class="student-profile-actions">
            <a class="profile-action" href="<?= url('modules/students/index.php') ?>">العودة للطلاب</a>
            <?php if (can_any(['payments.create', 'payments.manage'])): ?>
                <button class="profile-action primary" type="button" data-open-payment-popup data-student-id="<?= e((string) $student['id']) ?>">تسجيل دفعة</button>
            <?php endif; ?>
        </div>
    </div>
</div>

<nav class="student-profile-switch <?= $canViewStudentFinancial ? 'has-financial-tabs' : '' ?>" aria-label="أقسام ملف الطالب">
    <a class="<?= $activeStudentProfileTab === 'academic' ? 'is-active' : '' ?>" href="<?= url('modules/students/show.php?id=' . (int) $student['id']) ?>">السجل الأكاديمي</a>
    <?php if ($canViewStudentFinancial): ?>
        <a class="<?= $activeStudentProfileTab === 'financial' ? 'is-active' : '' ?>" href="<?= url('modules/students/financial.php?id=' . (int) $student['id']) ?>">السجل المالي</a>
        <a class="<?= $activeStudentProfileTab === 'payments' ? 'is-active' : '' ?>" href="<?= url('modules/students/payments.php?id=' . (int) $student['id']) ?>">مدفوعات الطالب</a>
    <?php endif; ?>
</nav>
<div class="operation-meta-strip" aria-label="بيانات تنفيذ سجل الطالب">
    <div>
        <span>أضيف بواسطة</span>
        <strong><?= e($studentOperationMetadata['created_by']) ?></strong>
        <?php if ($studentOperationMetadata['created_username']): ?><small><?= e('@' . $studentOperationMetadata['created_username']) ?></small><?php endif; ?>
    </div>
    <div>
        <span>تاريخ ووقت الإضافة</span>
        <strong><?= e($studentAuditDatetimeLabel($studentOperationMetadata['created_at'])) ?></strong>
    </div>
    <div>
        <span>آخر تعديل بواسطة</span>
        <strong><?= e($studentOperationMetadata['updated_by'] ?: 'لم يُعدّل') ?></strong>
        <?php if ($studentOperationMetadata['updated_action']): ?><small><?= e($studentOperationMetadata['updated_action']) ?></small><?php endif; ?>
    </div>
    <div>
        <span>تاريخ ووقت آخر تعديل</span>
        <strong><?= e($studentAuditDatetimeLabel($studentOperationMetadata['updated_at'])) ?></strong>
    </div>
</div>
<?php if (can_any(['payments.create', 'payments.manage', 'installments.pay', 'installments.manage'])): ?>
    <?php $paymentPopupSource = 'payments'; ?>
    <?php include BASE_PATH . '/includes/payment_popup.php'; ?>
<?php endif; ?>
