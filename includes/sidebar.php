<?php
$sidebarSchoolName = school_system_name($pdo instanceof PDO ? $pdo : null);

$menu = [
    ['key' => 'dashboard', 'label' => 'إحصائيات عامـــــة', 'href' => 'dashboard.php', 'icon' => 'chart', 'permissions' => ['dashboard.view']],
    [
        'key' => 'payments',
        'label' => 'المدفوعات',
        'href' => 'modules/payments/index.php',
        'icon' => 'cash',
        'permissions' => ['payments.view', 'payments.manage'],
    ],
    [
        'key' => 'cashboxes',
        'label' => 'الصناديق',
        'href' => 'modules/cashboxes/index.php',
        'icon' => 'safe',
        'permissions' => ['cashboxes.view', 'cashboxes.manage', 'accounts.manage'],
    ],
    [
        'key' => 'installments',
        'label' => 'أقساط',
        'href' => 'modules/installments/index.php',
        'icon' => 'installment',
        'permissions' => ['installments.view', 'installments.manage'],
    ],
    [
        'key' => 'students',
        'label' => 'إدارة الطلاب',
        'href' => 'modules/students/index.php',
        'icon' => 'students',
        'permissions' => ['students.view', 'students.manage'],
        'children' => [
            ['label' => 'الطلاب', 'href' => 'modules/students/index.php', 'icon' => 'graduation', 'permissions' => ['students.view', 'students.manage']],
            ['label' => 'حجز المقاعد', 'href' => 'modules/students/reservations.php', 'icon' => 'chair', 'permissions' => ['students.reservations', 'students.manage']],
        ],
    ],
    [
        'key' => 'hr',
        'label' => 'الموارد البشرية',
        'href' => 'modules/hr/index.php',
        'icon' => 'briefcase',
        'permissions' => ['hr.view', 'hr.manage', 'hr.payroll', 'hr.attendance'],
        'children' => [
            ['label' => 'الموظفون', 'href' => 'modules/hr/index.php', 'icon' => 'students', 'permissions' => ['hr.view', 'hr.manage', 'hr.payroll']],
            ['label' => 'إضافة موظف', 'href' => 'modules/hr/create.php', 'icon' => 'user-plus', 'permissions' => ['hr.manage']],
            ['label' => 'احتساب الرواتب', 'href' => 'modules/hr/payroll.php', 'icon' => 'cash', 'permissions' => ['hr.payroll']],
            ['label' => 'الدوام والإجازات', 'href' => 'modules/hr/attendance_calendar.php', 'icon' => 'calendar', 'permissions' => ['hr.attendance', 'hr.manage']],
            ['label' => 'تقرير الدوام والإجازات', 'href' => 'modules/hr/attendance_leave_report.php', 'icon' => 'report', 'permissions' => ['hr.attendance', 'hr.manage']],
            ['label' => 'كشف البصمة', 'href' => 'modules/hr/attendance_report.php', 'icon' => 'fingerprint', 'variant' => 'biometric', 'permissions' => ['hr.attendance']],
        ],
    ],
    [
        'key' => 'vouchers',
        'label' => 'السندات',
        'href' => 'modules/vouchers/index.php',
        'icon' => 'voucher',
        'permissions' => [
            'vouchers.view', 'vouchers.manage',
            'vouchers.payment.view', 'vouchers.receipt.view',
            'vouchers.adjustment.view', 'vouchers.journal.view',
        ],
        'children' => [
            ['label' => 'سند صرف', 'href' => 'modules/vouchers/payment.php', 'icon' => 'arrow-up', 'voucher_type' => 'payment', 'voucher_action' => 'view'],
            ['label' => 'سند قيد', 'href' => 'modules/vouchers/journal.php', 'icon' => 'book', 'permissions' => ['vouchers.journal.view']],
            ['label' => 'سند تسوية', 'href' => 'modules/vouchers/adjustment.php', 'icon' => 'adjust', 'voucher_type' => 'adjustment', 'voucher_action' => 'view'],
            ['label' => 'سند قبض', 'href' => 'modules/vouchers/receipt.php', 'icon' => 'arrow-down', 'voucher_type' => 'receipt', 'voucher_action' => 'view'],
        ],
    ],
    [
        'key' => 'reports',
        'label' => 'التقارير',
        'href' => 'modules/reports/index.php',
        'icon' => 'report',
        'permissions' => ['reports.view', 'reports.finance'],
        'children' => [
            ['label' => 'كشف حساب', 'href' => 'modules/reports/account_ledger.php', 'icon' => 'book', 'permissions' => ['reports.movements', 'reports.finance', 'accounts.manage']],
            ['label' => 'ميزان المراجعة', 'href' => 'modules/reports/trial_balance.php', 'icon' => 'chart', 'permissions' => ['reports.movements', 'reports.finance', 'accounts.manage']],
            ['label' => 'كشف حساب الطالب', 'href' => 'modules/reports/account_statement.php', 'icon' => 'list', 'permissions' => ['reports.account_statement', 'reports.finance']],
            ['label' => 'كشف حركات الصندوق', 'href' => 'modules/cashboxes/index.php', 'icon' => 'safe', 'permissions' => ['cashboxes.view', 'cashboxes.manage', 'accounts.manage']],
            ['label' => 'أقساط الطلاب', 'href' => 'modules/reports/installments_report.php', 'icon' => 'installment', 'permissions' => ['reports.installments', 'reports.finance']],
            ['label' => 'الطلبة المتأخرون', 'href' => 'modules/reports/late_students_report.php', 'icon' => 'clock', 'permissions' => ['reports.late_students', 'reports.installments', 'reports.finance']],
            ['label' => 'كشف الحركات المالية', 'href' => 'modules/reports/movements_report.php', 'icon' => 'cash', 'permissions' => ['reports.movements', 'reports.finance']],
            ['label' => 'تقارير المدفوعات', 'href' => 'modules/reports/payments_report.php', 'icon' => 'report', 'permissions' => ['reports.payments', 'payments.view_reports', 'reports.finance']],
        ],
    ],
    [
        'key' => 'system',
        'label' => 'إدارة النظام',
        'href' => 'modules/system/index.php',
        'icon' => 'settings',
        'permissions' => ['system.view', 'accounts.manage', 'schools.manage', 'users.manage', 'settings.manage'],
        'children' => [
            ['label' => 'الحسابات', 'href' => 'modules/system/accounts.php', 'icon' => 'book', 'permissions' => ['accounts.manage', 'settings.manage']],
            ['label' => 'المدارس والصفوف', 'href' => 'modules/system/schools.php', 'icon' => 'grid', 'permissions' => ['schools.manage', 'settings.manage']],
            ['label' => 'السنوات الدراسية', 'href' => 'modules/system/academic_years.php', 'icon' => 'calendar', 'permissions' => ['settings.manage']],
            ['label' => 'إقفال السنة المالية', 'href' => 'modules/system/financial_year_closing.php', 'icon' => 'lock', 'permissions' => ['settings.manage']],
            ['label' => 'المستخدمون', 'href' => 'modules/system/users.php', 'icon' => 'students', 'permissions' => ['users.manage']],
            ['label' => 'سجل العمليات', 'href' => 'modules/system/audit_logs.php', 'icon' => 'history', 'permissions' => ['system.view']],
            ['label' => 'إعدادات البصمة', 'href' => 'modules/hr/attendance_devices.php', 'icon' => 'fingerprint', 'permissions' => ['settings.manage', 'hr.attendance']],
            ['label' => 'إعدادات النظام', 'href' => 'modules/system/settings.php', 'icon' => 'settings', 'permissions' => ['settings.manage']],
        ],
    ],
];

if (is_developer_account()) {
    $menu[] = [
        'key' => 'developer',
        'label' => 'لوحة المطور',
        'href' => 'modules/developer/index.php',
        'icon' => 'settings',
        'permissions' => [],
    ];
}

if (!is_system_administrator()) {
    $menu = array_values(array_filter($menu, static fn(array $item): bool => ($item['key'] ?? '') !== 'system'));
    foreach ($menu as &$menuItem) {
        if (($menuItem['key'] ?? '') !== 'reports' || empty($menuItem['children'])) {
            continue;
        }
        $menuItem['children'] = array_values(array_filter(
            $menuItem['children'],
            static fn(array $child): bool => !in_array(($child['href'] ?? ''), [
                'modules/reports/account_ledger.php',
                'modules/reports/trial_balance.php',
                'modules/reports/movements_report.php',
            ], true)
        ));
    }
    unset($menuItem);
}

$currentPath = trim(parse_url($_SERVER['REQUEST_URI'] ?? '', PHP_URL_PATH) ?? '', '/');
$currentQuery = parse_url($_SERVER['REQUEST_URI'] ?? '', PHP_URL_QUERY) ?? '';

function sidebar_allowed(array $item): bool
{
    if (!empty($item['voucher_type'])) {
        return can_voucher_action(
            (string) $item['voucher_type'],
            (string) ($item['voucher_action'] ?? 'view')
        );
    }

    $permissions = $item['permissions'] ?? [];
    return !$permissions || can_any($permissions);
}

function sidebar_visible_menu(array $menu): array
{
    $visible = [];
    foreach ($menu as $item) {
        if (!empty($item['children'])) {
            $item['children'] = array_values(array_filter($item['children'], 'sidebar_allowed'));
            if (!$item['children'] && !sidebar_allowed($item)) {
                continue;
            }
            $visible[] = $item;
            continue;
        }

        if (sidebar_allowed($item)) {
            $visible[] = $item;
        }
    }

    return $visible;
}

$menu = sidebar_visible_menu($menu);

function sidebar_icon(string $name): string
{
    $icons = [
        'grid' => '<rect x="3" y="3" width="7" height="7" rx="1.5"/><rect x="14" y="3" width="7" height="7" rx="1.5"/><rect x="3" y="14" width="7" height="7" rx="1.5"/><rect x="14" y="14" width="7" height="7" rx="1.5"/>',
        'cash' => '<rect x="3" y="6" width="18" height="12" rx="2"/><circle cx="12" cy="12" r="3"/><path d="M6 9v.01M18 15v.01"/>',
        'safe' => '<rect x="4" y="4" width="16" height="16" rx="2.5"/><circle cx="12" cy="12" r="3"/><path d="M12 9v6M9 12h6M7 7h.01M17 17h.01"/>',
        'installment' => '<path d="M4 7h12a3 3 0 0 1 0 6H8a3 3 0 0 0 0 6h12"/><path d="M8 11 4 7l4-4M16 21l4-4-4-4"/>',
        'calendar' => '<rect x="3" y="5" width="18" height="16" rx="2"/><path d="M16 3v4M8 3v4M3 10h18"/>',
        'students' => '<path d="M22 10 12 5 2 10l10 5 10-5Z"/><path d="M6 12.5v4.5c2.8 2 9.2 2 12 0v-4.5"/><path d="M22 10v6"/>',
        'graduation' => '<path d="M22 10 12 5 2 10l10 5 10-5Z"/><path d="M6 12.5v4.5c2.8 2 9.2 2 12 0v-4.5"/><path d="M22 10v6"/>',
        'chair' => '<path d="M7 5a4 4 0 0 1 8 0v5H7V5Z"/><path d="M5 10h14M7 10v9M17 10v9M7 15h10"/>',
        'voucher' => '<path d="M6 2h12a2 2 0 0 1 2 2v18l-4-2-4 2-4-2-4 2V4a2 2 0 0 1 2-2Z"/><path d="M8 8h8M8 12h8M8 16h5"/>',
        'chart' => '<path d="M3 3v18h18"/><rect x="7" y="12" width="3" height="5" rx="1"/><rect x="12" y="8" width="3" height="9" rx="1"/><rect x="17" y="5" width="3" height="12" rx="1"/>',
        'report' => '<path d="M4 19.5V4a2 2 0 0 1 2-2h9l5 5v12.5a2 2 0 0 1-2 2H6a2 2 0 0 1-2-2Z"/><path d="M14 2v6h6M8 13h8M8 17h6"/>',
        'settings' => '<path d="M12 15.5a3.5 3.5 0 1 0 0-7 3.5 3.5 0 0 0 0 7Z"/><path d="M19.4 15a1.7 1.7 0 0 0 .34 1.88l.05.05a2 2 0 1 1-2.83 2.83l-.05-.05A1.7 1.7 0 0 0 15 19.4a1.7 1.7 0 0 0-1 .6 1.7 1.7 0 0 0-.4 1.1V21a2 2 0 1 1-4 0v-.07A1.7 1.7 0 0 0 8.6 19.4a1.7 1.7 0 0 0-1.88.34l-.05.05a2 2 0 1 1-2.83-2.83l.05-.05A1.7 1.7 0 0 0 4.6 15a1.7 1.7 0 0 0-1.6-1H3a2 2 0 1 1 0-4h.07A1.7 1.7 0 0 0 4.6 8.6a1.7 1.7 0 0 0-.34-1.88l-.05-.05a2 2 0 1 1 2.83-2.83l.05.05A1.7 1.7 0 0 0 9 4.6a1.7 1.7 0 0 0 1-1.6V3a2 2 0 1 1 4 0v.07A1.7 1.7 0 0 0 15.4 4.6a1.7 1.7 0 0 0 1.88-.34l.05-.05a2 2 0 1 1 2.83 2.83l-.05.05A1.7 1.7 0 0 0 19.4 9c.2.6.76 1 1.6 1H21a2 2 0 1 1 0 4h-.07A1.7 1.7 0 0 0 19.4 15Z"/>',
        'list' => '<path d="M8 6h13M8 12h13M8 18h13M3 6h.01M3 12h.01M3 18h.01"/>',
        'plus' => '<path d="M12 5v14M5 12h14"/>',
        'percent' => '<path d="M19 5 5 19"/><circle cx="7" cy="7" r="2"/><circle cx="17" cy="17" r="2"/>',
        'clock' => '<circle cx="12" cy="12" r="9"/><path d="M12 7v5l3 2"/>',
        'lock' => '<rect x="5" y="10" width="14" height="11" rx="2"/><path d="M8 10V7a4 4 0 0 1 8 0v3M12 14v3"/>',
        'arrow-up' => '<path d="M12 19V5M5 12l7-7 7 7"/>',
        'arrow-down' => '<path d="M12 5v14M19 12l-7 7-7-7"/>',
        'book' => '<path d="M4 19.5A2.5 2.5 0 0 1 6.5 17H20"/><path d="M4 4.5A2.5 2.5 0 0 1 6.5 2H20v20H6.5A2.5 2.5 0 0 1 4 19.5v-15Z"/>',
        'adjust' => '<path d="M4 7h10M4 17h16M18 7h2"/><circle cx="16" cy="7" r="2"/><circle cx="8" cy="17" r="2"/>',
        'bookmark' => '<path d="M6 3h12a1 1 0 0 1 1 1v17l-7-4-7 4V4a1 1 0 0 1 1-1Z"/>',
        'history' => '<path d="M3 12a9 9 0 1 0 3-6.7L3 8"/><path d="M3 4v4h4M12 7v5l4 2"/>',
        'user-plus' => '<path d="M16 21v-2a4 4 0 0 0-4-4H6a4 4 0 0 0-4 4v2"/><circle cx="9" cy="7" r="4"/><path d="M19 8v6M22 11h-6"/>',
        'briefcase' => '<rect x="3" y="7" width="18" height="13" rx="2"/><path d="M8 7V5a2 2 0 0 1 2-2h4a2 2 0 0 1 2 2v2M3 12h18M10 12v2h4v-2"/>',
        'fingerprint' => '<path d="M12 11a2 2 0 0 1 2 2c0 4-1 7-3 9M8 13a4 4 0 0 1 8 0c0 3-.4 6-1.7 8.5M5 13a7 7 0 0 1 14 0c0 2.8-.2 5.2-1 7.5M4.5 8A9 9 0 0 1 20 9M7.5 20c1.1-2.2 1.5-4.6 1.5-7"/>',
    ];

    $path = $icons[$name] ?? $icons['list'];
    return '<svg class="nav-svg" aria-hidden="true" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round">' . $path . '</svg>';
}
?>
<aside class="sidebar" id="sidebar">
    <div class="brand-block">
        <img src="<?= e(school_logo_url($pdo instanceof PDO ? $pdo : null)) ?>" alt="شعار <?= e($sidebarSchoolName) ?>" class="brand-logo">
        <div>
            <strong><?= e($sidebarSchoolName) ?></strong>
            <span>الإدارة المالية</span>
        </div>
    </div>
    <nav class="side-nav" aria-label="القائمة الرئيسية">
        <div class="side-section">القائمــــــة</div>
        <?php $generalSectionPrinted = false; ?>
        <?php foreach ($menu as $item): ?>
            <?php if (!$generalSectionPrinted && in_array($item['key'] ?? '', ['reports', 'system'], true)): ?>
                <div class="side-section">عام</div>
                <?php $generalSectionPrinted = true; ?>
            <?php endif; ?>
            <?php if (!empty($item['section'])): ?>
                <div class="side-section"><?= e($item['section']) ?></div>
                <?php continue; ?>
            <?php endif; ?>
            <?php if (!empty($item['children'])): ?>
                <details class="side-group <?= $activePage === $item['key'] ? 'active' : '' ?>" <?= $activePage === $item['key'] ? 'open' : '' ?>>
                    <summary class="side-link <?= $activePage === $item['key'] ? 'active' : '' ?>" title="<?= e($item['label']) ?>">
                        <span class="nav-icon"><?= sidebar_icon($item['icon']) ?></span>
                        <span><?= e($item['label']) ?></span>
                        <span class="submenu-arrow">⌄</span>
                    </summary>
                    <div class="side-submenu">
                        <?php foreach ($item['children'] as $child): ?>
                            <?php
                            $childUrl = url($child['href']);
                            $childPath = trim(parse_url($childUrl, PHP_URL_PATH) ?? '', '/');
                            $childQuery = parse_url($childUrl, PHP_URL_QUERY) ?? '';
                            $childFragment = parse_url($childUrl, PHP_URL_FRAGMENT) ?? '';
                            $isChildActive = $childFragment === '' && $childPath !== '' && $childPath === $currentPath && ($childQuery === '' || $childQuery === $currentQuery);
                            ?>
                            <a class="side-sub-link <?= $isChildActive ? 'active' : '' ?> <?= ($child['variant'] ?? '') === 'biometric' ? 'side-sub-link-biometric' : '' ?>" href="<?= url($child['href']) ?>" title="<?= e($child['label']) ?>">
                                <span class="sub-icon"><?= sidebar_icon($child['icon'] ?? 'list') ?></span>
                                <span><?= e($child['label']) ?></span>
                            </a>
                        <?php endforeach; ?>
                    </div>
                </details>
            <?php else: ?>
                <a class="side-link <?= $activePage === $item['key'] ? 'active' : '' ?> <?= ($item['variant'] ?? '') === 'biometric' ? 'side-link-biometric' : '' ?>" href="<?= url($item['href']) ?>" title="<?= e($item['label']) ?>">
                    <span class="nav-icon"><?= sidebar_icon($item['icon']) ?></span>
                    <span><?= e($item['label']) ?></span>
                </a>
            <?php endif; ?>
        <?php endforeach; ?>
    </nav>
    <div class="sidebar-foot">
        <span>السنة الدراسية</span>
        <strong><?= $pdo instanceof PDO ? e(current_academic_year($pdo)['name'] ?? 'غير محددة') : 'غير محددة' ?></strong>
        <?php if (is_system_administrator() && can_any(['settings.manage', 'schools.manage'])): ?>
            <a href="<?= url('modules/system/settings.php') ?>">إعدادات النظام</a>
        <?php endif; ?>
    </div>
</aside>
