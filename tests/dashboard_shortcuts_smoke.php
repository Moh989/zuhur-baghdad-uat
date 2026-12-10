<?php
declare(strict_types=1);

$root = dirname(__DIR__);
$dashboardPath = $root . '/dashboard.php';
$dashboard = (string) file_get_contents($dashboardPath);
$css = (string) file_get_contents($root . '/assets/css/style.css');

$catalogStart = strpos($dashboard, 'function dashboard_shortcut_catalog(): array');
$catalogEnd = strpos($dashboard, 'function dashboard_preferences_key', $catalogStart ?: 0);
if ($catalogStart === false || $catalogEnd === false) {
    throw new RuntimeException('تعذر العثور على كتالوج اختصارات الداشبورد.');
}
$catalog = substr($dashboard, $catalogStart, $catalogEnd - $catalogStart);

$requiredDestinations = [
    'modules/payments/index.php',
    'modules/installments/index.php',
    'modules/students/index.php',
    'modules/students/reservations.php',
    'modules/students/previous.php',
    'modules/cashboxes/index.php',
    'modules/hr/index.php',
    'modules/hr/create.php',
    'modules/hr/payroll.php',
    'modules/hr/attendance_calendar.php',
    'modules/hr/attendance_report.php',
    'modules/vouchers/payment.php',
    'modules/vouchers/journal.php',
    'modules/vouchers/adjustment.php',
    'modules/vouchers/receipt.php',
    'modules/reports/index.php',
    'modules/reports/account_ledger.php',
    'modules/reports/trial_balance.php',
    'modules/reports/account_statement.php',
    'modules/reports/installments_report.php',
    'modules/reports/late_students_report.php',
    'modules/reports/movements_report.php',
    'modules/reports/payments_report.php',
    'modules/system/index.php',
    'modules/system/accounts.php',
    'modules/system/schools.php',
    'modules/system/academic_years.php',
    'modules/system/financial_year_closing.php',
    'modules/system/users.php',
    'modules/hr/attendance_devices.php',
    'modules/system/settings.php',
    'modules/system/account.php',
    'modules/developer/index.php',
];

foreach ($requiredDestinations as $destination) {
    if (!str_contains($catalog, "'href' => '" . $destination)) {
        throw new RuntimeException('صفحة مفقودة من اختصارات الداشبورد: ' . $destination);
    }
    if (!is_file($root . '/' . $destination)) {
        throw new RuntimeException('رابط اختصار يشير إلى ملف غير موجود: ' . $destination);
    }
}

foreach ([
    'الحساب الشخصي',
    'المدفوعات',
    'الأقساط',
    'الطلاب',
    'الصناديق',
    'الموارد البشرية',
    'السندات',
    'التقارير',
    'إدارة النظام',
] as $group) {
    if (!str_contains($catalog, "'group' => '" . $group . "'")) {
        throw new RuntimeException('مجموعة اختصارات مفقودة: ' . $group);
    }
}

if (substr_count($catalog, "'href' =>") < 40) {
    throw new RuntimeException('كتالوج الاختصارات لا يغطي جميع صفحات النظام.');
}
if (!str_contains($dashboard, "'permission_groups' =>") || !str_contains($dashboard, "'admin_only' => true")) {
    throw new RuntimeException('حماية اختصارات الإنشاء أو صفحات الإدارة غير مكتملة.');
}
foreach ([
    'dashboardShortcutSearch',
    'data-select-visible-shortcuts',
    'data-clear-shortcuts',
    'dashboardShortcutSelectedCount',
    'dashboardShortcutSettingsOrder',
] as $control) {
    if (!str_contains($dashboard, $control)) {
        throw new RuntimeException('أداة تخصيص الاختصارات مفقودة: ' . $control);
    }
}
foreach ([
    '.dashboard-shortcuts-toolbar',
    '.dashboard-shortcut-option-group',
    '.dashboard-shortcut-option-grid',
] as $selector) {
    if (!str_contains($css, $selector)) {
        throw new RuntimeException('تنسيق واجهة الاختصارات مفقود: ' . $selector);
    }
}

fwrite(STDOUT, "PASS: dashboard shortcuts cover all system sections with permission-aware customization.\n");
