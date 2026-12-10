<?php
require_once __DIR__ . '/../../core/bootstrap.php';
require_login();
require_any_permission(['reports.view', 'reports.finance']);

$pageTitle = 'التقارير';
$activePage = 'reports';
$breadcrumb = ['التقارير'];

include BASE_PATH . '/includes/header.php';
?>
<div class="dashboard-grid two-columns">
    <?php if (is_system_administrator() && can_any(['reports.movements', 'reports.finance', 'accounts.manage'])): ?><a class="card" href="<?= url('modules/reports/account_ledger.php') ?>">
        <div class="card-header"><h2>كشف حساب</h2></div>
        <p class="muted">اختر أي حساب واعرض رصيده الافتتاحي وكل الحركات والمدين والدائن والرصيد خلال فترة محددة.</p>
    </a><?php endif; ?>
    <?php if (is_system_administrator() && can_any(['reports.movements', 'reports.finance', 'accounts.manage'])): ?><a class="card" href="<?= url('modules/reports/trial_balance.php') ?>">
        <div class="card-header"><h2>ميزان المراجعة</h2></div>
        <p class="muted">أرصدة أول المدة وحركة الفترة وأرصدة آخر المدة مع فحص توازن المدين والدائن.</p>
    </a><?php endif; ?>
    <?php if (can_any(['reports.account_statement', 'reports.finance'])): ?><a class="card" href="<?= url('modules/reports/account_statement.php') ?>">
        <div class="card-header"><h2>كشف حساب الطالب</h2></div>
        <p class="muted">إجمالي القسط، المدفوع، المتبقي، الخصومات، الإعفاءات، وكل الحركات المالية لطالب محدد.</p>
    </a><?php endif; ?>
    <?php if (can_any(['cashboxes.view', 'cashboxes.manage', 'accounts.manage'])): ?><a class="card" href="<?= url('modules/cashboxes/index.php') ?>">
        <div class="card-header"><h2>كشف حركات الصندوق</h2></div>
        <p class="muted">كشف دقيق للقبض والصرف وصندوق النقد وPOS، مع الحساب المدين والدائن والرصيد بعد كل حركة.</p>
    </a><?php endif; ?>
    <?php if (can_any(['reports.installments', 'reports.finance'])): ?><a class="card" href="<?= url('modules/reports/installments_report.php') ?>">
        <div class="card-header"><h2>تقرير أقساط الطلاب</h2></div>
        <p class="muted">فلترة حسب المدرسة والمرحلة والصف والسنة والحالة وتواريخ الاستحقاق.</p>
    </a><?php endif; ?>
    <?php if (can_any(['reports.late_students', 'reports.installments', 'reports.finance'])): ?><a class="card" href="<?= url('modules/reports/late_students_report.php') ?>">
        <div class="card-header"><h2>كشف الطلبة المتأخرين</h2></div>
        <p class="muted">متأخرو الشهر والمستحقون للدفع أو من سددوا أقل من 50%، مع تصدير Excel.</p>
    </a><?php endif; ?>
    <?php if (is_system_administrator() && can_any(['reports.movements', 'reports.finance'])): ?><a class="card" href="<?= url('modules/reports/movements_report.php') ?>">
        <div class="card-header"><h2>كشف الحركات المالية</h2></div>
        <p class="muted">كل القيود والسندات والمدفوعات والتسويات خلال فترة معينة مع تصدير CSV.</p>
    </a><?php endif; ?>
    <?php if (can_any(['reports.payments', 'payments.view_reports', 'reports.finance'])): ?><a class="card" href="<?= url('modules/reports/payments_report.php') ?>">
        <div class="card-header"><h2>تقارير المدفوعات</h2></div>
        <p class="muted">إجمالي المدفوعات وعدد الوصولات وتفاصيل كل وصل حسب الموظف والطريقة والمرحلة.</p>
    </a><?php endif; ?>
</div>
<?php include BASE_PATH . '/includes/footer.php'; ?>
