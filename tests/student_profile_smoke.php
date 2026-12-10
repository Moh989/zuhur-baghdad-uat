<?php
declare(strict_types=1);

$basePath = dirname(__DIR__);
$index = (string) file_get_contents($basePath . '/modules/students/index.php');
$academic = (string) file_get_contents($basePath . '/modules/students/show.php');
$financial = (string) file_get_contents($basePath . '/modules/students/financial.php');
$payments = (string) file_get_contents($basePath . '/modules/students/payments.php');
$profileHelper = (string) file_get_contents($basePath . '/includes/functions/student_profile_functions.php');
$appJs = (string) file_get_contents($basePath . '/assets/js/app.js');

foreach (['الرقم التعريفي', 'الاسم الرباعي', 'المدرسة', 'رقم الهاتف', 'الإجراءات'] as $heading) {
    if (!str_contains($index, '<th>' . $heading . '</th>')) {
        throw new RuntimeException('عمود قائمة الطلاب مفقود: ' . $heading);
    }
}
foreach (['quick_update_student', 'studentQuickEditModal', 'data-edit-student', 'delete_student'] as $feature) {
    if (!str_contains($index, $feature)) {
        throw new RuntimeException('إجراء قائمة الطلاب غير مكتمل: ' . $feature);
    }
}
foreach (['student-actions-trigger', 'student-actions-panel', 'data-floating-actions', 'aria-haspopup="menu"'] as $feature) {
    if (!str_contains($index, $feature)) {
        throw new RuntimeException('قائمة إجراءات الطلاب العائمة غير مكتملة: ' . $feature);
    }
}
if (str_contains($index, '<details class="row-actions student-row-actions"')) {
    throw new RuntimeException('ما زالت قائمة الإجراءات القديمة موجودة في جدول الطلاب.');
}
foreach (['البيانات الأساسية', 'السجل الأكاديمي', 'student_profile_academic_records'] as $feature) {
    if (!str_contains($academic, $feature)) {
        throw new RuntimeException('السجل الأكاديمي غير مكتمل: ' . $feature);
    }
}
foreach ([
    'حساب الطالب',
    'إجمالي الرسوم',
    'المبلغ المدفوع',
    'المبلغ المطفأ',
    'المبلغ المتبقي',
    'عدد الأقساط',
    'أقساط الطالب',
] as $feature) {
    if (!str_contains($financial, $feature)) {
        throw new RuntimeException('السجل المالي غير مكتمل: ' . $feature);
    }
}
foreach (['مدفوعات الطالب', "modules/students/payments.php?id=", 'has-financial-tabs'] as $feature) {
    if (!str_contains((string) file_get_contents($basePath . '/includes/student_profile_header.php'), $feature)) {
        throw new RuntimeException('تبويب مدفوعات الطالب غير مكتمل: ' . $feature);
    }
}
if (str_contains($financial, '<h3>مدفوعات الطالب</h3>') || str_contains($financial, 'student-payments-table')) {
    throw new RuntimeException('مدفوعات الطالب ما زالت مكررة داخل السجل المالي.');
}
foreach ([
    'مدفوعات الطالب',
    'إلغاء المدفوعة',
    'print_receipt.php',
    'payment-actions-panel',
    'data-floating-actions',
    "\$activeStudentProfileTab = 'payments'",
] as $feature) {
    if (!str_contains($payments, $feature)) {
        throw new RuntimeException('صفحة مدفوعات الطالب غير مكتملة: ' . $feature);
    }
}
if (str_contains($payments, '<details class="row-actions"')) {
    throw new RuntimeException('ما زالت قائمة الإجراءات القديمة موجودة في السجل المالي.');
}
foreach (['positionFloatingActions', 'closeFloatingActions', 'data-floating-actions-trigger'] as $feature) {
    if (!str_contains($appJs, $feature)) {
        throw new RuntimeException('سلوك قائمة الإجراءات العائمة غير مكتمل: ' . $feature);
    }
}
foreach (['cashbox_user_can_access_student', 'require_any_permission'] as $guard) {
    if (!str_contains($financial, $guard) || !str_contains($academic, $guard) || !str_contains($payments, $guard)) {
        throw new RuntimeException('حماية ملف الطالب غير مكتملة: ' . $guard);
    }
}
foreach (['academic_year_id = ?', 'payment_allocations', 'waived_amount', 'original_amount'] as $calculation) {
    if (!str_contains($profileHelper, $calculation)) {
        throw new RuntimeException('حسابات الملف المالي غير مكتملة: ' . $calculation);
    }
}

require_once $basePath . '/includes/functions/student_profile_functions.php';
if (!function_exists('student_grade_label')
    || student_grade_label('الأول الابتدائي', 'الثاني الابتدائي') !== 'الأول الابتدائي') {
    throw new RuntimeException('توافق دالة عرض صف الطالب غير مكتمل.');
}

fwrite(STDOUT, "PASS: student directory, academic profile and financial profile are complete.\n");
