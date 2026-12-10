<?php
require_once __DIR__ . '/../../core/bootstrap.php';
require_login();
require_system_administrator();
require_any_permission(['system.view', 'accounts.manage', 'schools.manage', 'users.manage', 'settings.manage']);

$pageTitle = 'إدارة النظام';
$activePage = 'system';
$breadcrumb = ['إدارة النظام'];

include BASE_PATH . '/includes/header.php';
?>
<div class="dashboard-grid two-columns">
    <?php if (can_any(['accounts.manage', 'settings.manage'])): ?><a class="card" href="<?= url('modules/system/accounts.php') ?>"><div class="card-header"><h2>الحسابات</h2></div><p class="muted">شجرة حسابات المدرسة وأنواع الحسابات الأساسية.</p></a><?php endif; ?>
    <?php if (can_any(['schools.manage', 'settings.manage'])): ?><a class="card" href="<?= url('modules/system/schools.php') ?>"><div class="card-header"><h2>المدارس والصفوف</h2></div><p class="muted">إدارة المدارس والصفوف والأقساط السنوية.</p></a><?php endif; ?>
    <?php if (can('settings.manage')): ?><a class="card" href="<?= url('modules/system/academic_years.php') ?>"><div class="card-header"><h2>السنوات الدراسية</h2></div><p class="muted">إنشاء السنة الحالية وإدارة سنوات الدراسة والترحيل السنوي.</p></a><?php endif; ?>
    <?php if (can('users.manage')): ?><a class="card" href="<?= url('modules/system/users.php') ?>"><div class="card-header"><h2>المستخدمون والصلاحيات</h2></div><p class="muted">الأدوار، المستخدمون، ومن يستطيع الإضافة أو التعديل أو الحذف أو الطباعة.</p></a><?php endif; ?>
    <a class="card" href="<?= url('modules/system/audit_logs.php') ?>"><div class="card-header"><h2>سجل العمليات</h2></div><p class="muted">متابعة كل العمليات حسب المستخدم والتاريخ والقسم مع تفاصيل القيم قبل التعديل وبعده.</p></a>
    <?php if (can_any(['settings.manage', 'hr.attendance'])): ?><a class="card" href="<?= url('modules/hr/attendance_devices.php') ?>"><div class="card-header"><h2>إعدادات البصمة</h2></div><p class="muted">إدارة أجهزة البصمة، رموز الربط، المعالجة، وحالة الاتصال.</p></a><?php endif; ?>
    <?php if (can('settings.manage')): ?><a class="card" href="<?= url('modules/system/settings.php') ?>"><div class="card-header"><h2>إعدادات النظام</h2></div><p class="muted">اسم المدرسة، الشعار، السنة الحالية، ألوان النظام، الطباعة، والإشعارات.</p></a><?php endif; ?>
</div>
<?php include BASE_PATH . '/includes/footer.php'; ?>
