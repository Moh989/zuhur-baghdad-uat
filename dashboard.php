<?php
require_once __DIR__ . '/core/bootstrap.php';
require_login();
require_permission('dashboard.view');

$dashboardFunctionsPath = BASE_PATH . '/includes/functions/dashboard_functions.php';
if (is_file($dashboardFunctionsPath)) {
    require_once $dashboardFunctionsPath;
}
if (!function_exists('dashboard_late_students_statistics')) {
    function dashboard_late_students_statistics(array $rows): array
    {
        $students = [];
        $studentsByMonth = [];

        foreach ($rows as $row) {
            $studentId = (int) ($row['student_id'] ?? 0);
            $dueMonth = (string) ($row['due_month'] ?? '');
            if ($studentId <= 0 || !preg_match('/^\d{4}-\d{2}$/', $dueMonth)) {
                continue;
            }

            if (!isset($students[$studentId])) {
                $students[$studentId] = ['due' => 0.0, 'paid' => 0.0, 'remaining' => 0.0];
            }
            $students[$studentId]['due'] += max(0.0, (float) ($row['due_amount'] ?? 0));
            $students[$studentId]['paid'] += max(0.0, (float) ($row['paid_amount'] ?? 0));
            $students[$studentId]['remaining'] += max(0.0, (float) ($row['remaining_amount'] ?? 0));
            $studentsByMonth[$dueMonth][$studentId] = true;
        }

        $statusValues = [0, 0, 0];
        foreach ($students as $studentTotals) {
            $due = (float) $studentTotals['due'];
            $paid = min($due, (float) $studentTotals['paid']);
            $ratio = $due > 0.001 ? $paid / $due : 0.0;
            if ($paid <= 0.001) {
                $statusValues[0]++;
            } elseif ($ratio < 0.5) {
                $statusValues[1]++;
            } else {
                $statusValues[2]++;
            }
        }

        return [
            'students_total' => count($students),
            'status_values' => $statusValues,
            'month_values' => array_map('count', $studentsByMonth),
        ];
    }
}

$pageTitle = 'الرئيسيـــة';
$activePage = 'dashboard';
$breadcrumb = ['الرئيسيــــة'];
$hidePageHeading = true;

function dashboard_shortcut_catalog(): array
{
    return [
        'account_settings' => [
            'label' => 'إعدادات حسابي',
            'href' => 'modules/system/account.php',
            'icon' => 'settings',
            'group' => 'الحساب الشخصي',
            'permissions' => [],
        ],

        'payments' => [
            'label' => 'عرض المدفوعات',
            'href' => 'modules/payments/index.php',
            'icon' => 'cash',
            'group' => 'المدفوعات',
            'permissions' => ['payments.view', 'payments.manage'],
        ],
        'new_payment' => [
            'label' => 'تسجيل دفعة جديدة',
            'href' => 'modules/payments/index.php?open_payment=1#paymentCreateModal',
            'icon' => 'plus',
            'group' => 'المدفوعات',
            'permissions' => ['payments.create', 'payments.manage', 'installments.pay', 'installments.manage'],
            'permission_groups' => [
                ['payments.view', 'payments.manage'],
                ['payments.create', 'payments.manage', 'installments.pay', 'installments.manage'],
            ],
        ],

        'installments' => [
            'label' => 'قائمة الأقساط',
            'href' => 'modules/installments/index.php',
            'icon' => 'installment',
            'group' => 'الأقساط',
            'permissions' => ['installments.view', 'installments.manage'],
        ],
        'installment_payment' => [
            'label' => 'تسديد قسط',
            'href' => 'modules/installments/index.php?open_payment=1#paymentCreateModal',
            'icon' => 'cash',
            'group' => 'الأقساط',
            'permissions' => ['installments.pay', 'installments.manage', 'payments.create', 'payments.manage'],
            'permission_groups' => [
                ['installments.view', 'installments.manage'],
                ['installments.pay', 'installments.manage', 'payments.create', 'payments.manage'],
            ],
        ],
        'installment_discount' => [
            'label' => 'إضافة خصم',
            'href' => 'modules/installments/index.php#discountModal',
            'icon' => 'percent',
            'group' => 'الأقساط',
            'permissions' => ['installments.discount', 'installments.manage'],
            'permission_groups' => [
                ['installments.view', 'installments.manage'],
                ['installments.discount', 'installments.manage'],
            ],
        ],
        'installment_exemption' => [
            'label' => 'إضافة إعفاء',
            'href' => 'modules/installments/index.php#exemptionModal',
            'icon' => 'adjust',
            'group' => 'الأقساط',
            'permissions' => ['installments.exemption', 'installments.manage'],
            'permission_groups' => [
                ['installments.view', 'installments.manage'],
                ['installments.exemption', 'installments.manage'],
            ],
        ],
        'installment_reschedule' => [
            'label' => 'إعادة جدولة قسط',
            'href' => 'modules/installments/index.php#scheduleModal',
            'icon' => 'calendar',
            'group' => 'الأقساط',
            'permissions' => ['installments.reschedule', 'installments.manage'],
            'permission_groups' => [
                ['installments.view', 'installments.manage'],
                ['installments.reschedule', 'installments.manage'],
            ],
        ],

        'students' => [
            'label' => 'عرض الطلاب',
            'href' => 'modules/students/index.php',
            'icon' => 'students',
            'group' => 'الطلاب',
            'permissions' => ['students.view', 'students.manage'],
        ],
        'new_student' => [
            'label' => 'إضافة طالب جديد',
            'href' => 'modules/students/index.php#studentModal',
            'icon' => 'user-plus',
            'group' => 'الطلاب',
            'permissions' => ['students.create', 'students.manage'],
            'permission_groups' => [
                ['students.view', 'students.manage'],
                ['students.create', 'students.manage'],
            ],
        ],
        'reservation' => [
            'label' => 'حجز مقعد',
            'href' => 'modules/students/reservations.php',
            'icon' => 'chair',
            'group' => 'الطلاب',
            'permissions' => ['students.reservations', 'students.manage'],
        ],
        'previous_students' => [
            'label' => 'طلاب السنوات السابقة',
            'href' => 'modules/students/previous.php',
            'icon' => 'history',
            'group' => 'الطلاب',
            'permissions' => ['students.previous', 'students.manage'],
        ],
        'students_import' => [
            'label' => 'استيراد طلاب من Excel',
            'href' => 'modules/students/index.php#studentsImportModal',
            'icon' => 'plus',
            'group' => 'الطلاب',
            'permissions' => ['students.import', 'students.manage'],
            'permission_groups' => [
                ['students.view', 'students.manage'],
                ['students.import', 'students.manage'],
            ],
        ],
        'students_financial_import' => [
            'label' => 'استيراد تقرير الأقساط',
            'href' => 'modules/students/index.php#studentsFinancialImportModal',
            'icon' => 'report',
            'group' => 'الطلاب',
            'permissions' => ['students.import', 'students.manage'],
            'permission_groups' => [
                ['students.view', 'students.manage'],
                ['students.import', 'students.manage'],
            ],
            'admin_only' => true,
        ],

        'cashboxes' => [
            'label' => 'كشف حركات الصندوق',
            'href' => 'modules/cashboxes/index.php',
            'icon' => 'safe',
            'group' => 'الصناديق',
            'permissions' => ['cashboxes.view', 'cashboxes.manage', 'accounts.manage'],
        ],

        'hr_employees' => [
            'label' => 'سجل الموظفين',
            'href' => 'modules/hr/index.php',
            'icon' => 'students',
            'group' => 'الموارد البشرية',
            'permissions' => ['hr.view', 'hr.manage', 'hr.payroll'],
        ],
        'hr_new_employee' => [
            'label' => 'إضافة موظف',
            'href' => 'modules/hr/create.php',
            'icon' => 'user-plus',
            'group' => 'الموارد البشرية',
            'permissions' => ['hr.manage'],
        ],
        'hr_payroll' => [
            'label' => 'احتساب الرواتب',
            'href' => 'modules/hr/payroll.php',
            'icon' => 'cash',
            'group' => 'الموارد البشرية',
            'permissions' => ['hr.payroll'],
        ],
        'hr_attendance_calendar' => [
            'label' => 'الدوام والإجازات',
            'href' => 'modules/hr/attendance_calendar.php',
            'icon' => 'calendar',
            'group' => 'الموارد البشرية',
            'permissions' => ['hr.attendance', 'hr.manage'],
        ],
        'hr_attendance' => [
            'label' => 'كشف البصمة',
            'href' => 'modules/hr/attendance_report.php',
            'icon' => 'fingerprint',
            'group' => 'الموارد البشرية',
            'permissions' => ['hr.attendance'],
        ],

        'vouchers' => [
            'label' => 'سندات الصرف',
            'href' => 'modules/vouchers/payment.php',
            'icon' => 'arrow-up',
            'group' => 'السندات',
            'permissions' => ['vouchers.payment.view', 'vouchers.view', 'vouchers.manage'],
        ],
        'new_payment_voucher' => [
            'label' => 'سند صرف جديد',
            'href' => 'modules/vouchers/payment.php#voucherModal',
            'icon' => 'plus',
            'group' => 'السندات',
            'permissions' => ['vouchers.payment.create', 'vouchers.create', 'vouchers.manage'],
            'permission_groups' => [
                ['vouchers.payment.view', 'vouchers.view', 'vouchers.manage'],
                ['vouchers.payment.create', 'vouchers.create', 'vouchers.manage'],
            ],
        ],
        'journal_vouchers' => [
            'label' => 'سندات القيد',
            'href' => 'modules/vouchers/journal.php',
            'icon' => 'book',
            'group' => 'السندات',
            'permissions' => ['vouchers.journal.view'],
        ],
        'new_journal_voucher' => [
            'label' => 'سند قيد جديد',
            'href' => 'modules/vouchers/journal.php?new=1#journalCreateModal',
            'icon' => 'plus',
            'group' => 'السندات',
            'permissions' => ['vouchers.journal.create', 'vouchers.create', 'vouchers.manage'],
            'permission_groups' => [
                ['vouchers.journal.view'],
                ['vouchers.journal.create', 'vouchers.create', 'vouchers.manage'],
            ],
        ],
        'adjustment_vouchers' => [
            'label' => 'سندات التسوية',
            'href' => 'modules/vouchers/adjustment.php',
            'icon' => 'adjust',
            'group' => 'السندات',
            'permissions' => ['vouchers.adjustment.view', 'vouchers.view', 'vouchers.manage'],
        ],
        'new_adjustment_voucher' => [
            'label' => 'سند تسوية جديد',
            'href' => 'modules/vouchers/adjustment.php#voucherModal',
            'icon' => 'plus',
            'group' => 'السندات',
            'permissions' => ['vouchers.adjustment.create', 'vouchers.create', 'vouchers.manage'],
            'permission_groups' => [
                ['vouchers.adjustment.view', 'vouchers.view', 'vouchers.manage'],
                ['vouchers.adjustment.create', 'vouchers.create', 'vouchers.manage'],
            ],
        ],
        'receipt_vouchers' => [
            'label' => 'سندات القبض',
            'href' => 'modules/vouchers/receipt.php',
            'icon' => 'arrow-down',
            'group' => 'السندات',
            'permissions' => ['vouchers.receipt.view', 'vouchers.view', 'vouchers.manage'],
        ],
        'new_receipt_voucher' => [
            'label' => 'سند قبض جديد',
            'href' => 'modules/vouchers/receipt.php#voucherModal',
            'icon' => 'plus',
            'group' => 'السندات',
            'permissions' => ['vouchers.receipt.create', 'vouchers.create', 'vouchers.manage'],
            'permission_groups' => [
                ['vouchers.receipt.view', 'vouchers.view', 'vouchers.manage'],
                ['vouchers.receipt.create', 'vouchers.create', 'vouchers.manage'],
            ],
        ],

        'reports' => [
            'label' => 'مركز التقارير',
            'href' => 'modules/reports/index.php',
            'icon' => 'report',
            'group' => 'التقارير',
            'permissions' => ['reports.view', 'reports.finance'],
        ],
        'account_ledger' => [
            'label' => 'كشف حساب',
            'href' => 'modules/reports/account_ledger.php',
            'icon' => 'book',
            'group' => 'التقارير',
            'permissions' => ['reports.movements', 'reports.finance', 'accounts.manage'],
            'admin_only' => true,
        ],
        'trial_balance' => [
            'label' => 'ميزان المراجعة',
            'href' => 'modules/reports/trial_balance.php',
            'icon' => 'chart',
            'group' => 'التقارير',
            'permissions' => ['reports.movements', 'reports.finance', 'accounts.manage'],
            'admin_only' => true,
        ],
        'student_statement' => [
            'label' => 'كشف حساب الطالب',
            'href' => 'modules/reports/account_statement.php',
            'icon' => 'list',
            'group' => 'التقارير',
            'permissions' => ['reports.account_statement', 'reports.finance', 'students.financial', 'students.manage'],
        ],
        'installments_report' => [
            'label' => 'تقرير أقساط الطلاب',
            'href' => 'modules/reports/installments_report.php',
            'icon' => 'installment',
            'group' => 'التقارير',
            'permissions' => ['reports.installments', 'reports.finance'],
        ],
        'late_students_report' => [
            'label' => 'كشف الطلبة المتأخرين',
            'href' => 'modules/reports/late_students_report.php',
            'icon' => 'clock',
            'group' => 'التقارير',
            'permissions' => ['reports.late_students', 'reports.installments', 'reports.finance'],
        ],
        'movements_report' => [
            'label' => 'كشف الحركات المالية',
            'href' => 'modules/reports/movements_report.php',
            'icon' => 'cash',
            'group' => 'التقارير',
            'permissions' => ['reports.movements', 'reports.finance'],
            'admin_only' => true,
        ],
        'payments_report' => [
            'label' => 'تقرير المدفوعات',
            'href' => 'modules/reports/payments_report.php',
            'icon' => 'report',
            'group' => 'التقارير',
            'permissions' => ['reports.payments', 'payments.view_reports', 'reports.finance'],
        ],

        'system' => [
            'label' => 'إدارة النظام',
            'href' => 'modules/system/index.php',
            'icon' => 'settings',
            'group' => 'إدارة النظام',
            'permissions' => ['system.view', 'accounts.manage', 'schools.manage', 'users.manage', 'settings.manage'],
            'admin_only' => true,
        ],
        'accounts' => [
            'label' => 'شجرة الحسابات',
            'href' => 'modules/system/accounts.php',
            'icon' => 'book',
            'group' => 'إدارة النظام',
            'permissions' => ['accounts.manage', 'settings.manage'],
            'admin_only' => true,
        ],
        'new_account' => [
            'label' => 'إضافة حساب',
            'href' => 'modules/system/accounts.php#createAccount',
            'icon' => 'plus',
            'group' => 'إدارة النظام',
            'permissions' => ['accounts.manage', 'settings.manage'],
            'admin_only' => true,
        ],
        'schools' => [
            'label' => 'المدارس والصفوف',
            'href' => 'modules/system/schools.php',
            'icon' => 'grid',
            'group' => 'إدارة النظام',
            'permissions' => ['schools.manage', 'settings.manage'],
            'admin_only' => true,
        ],
        'academic_years' => [
            'label' => 'السنوات الدراسية',
            'href' => 'modules/system/academic_years.php',
            'icon' => 'calendar',
            'group' => 'إدارة النظام',
            'permissions' => ['settings.manage'],
            'admin_only' => true,
        ],
        'financial_year_closing' => [
            'label' => 'إقفال السنة المالية',
            'href' => 'modules/system/financial_year_closing.php',
            'icon' => 'lock',
            'group' => 'إدارة النظام',
            'permissions' => ['settings.manage'],
            'admin_only' => true,
        ],
        'users' => [
            'label' => 'المستخدمون والصلاحيات',
            'href' => 'modules/system/users.php',
            'icon' => 'students',
            'group' => 'إدارة النظام',
            'permissions' => ['users.manage'],
            'admin_only' => true,
        ],
        'attendance_devices' => [
            'label' => 'إعدادات البصمة',
            'href' => 'modules/hr/attendance_devices.php',
            'icon' => 'fingerprint',
            'group' => 'إدارة النظام',
            'permissions' => ['hr.attendance'],
            'admin_only' => true,
        ],
        'system_settings' => [
            'label' => 'إعدادات النظام',
            'href' => 'modules/system/settings.php',
            'icon' => 'settings',
            'group' => 'إدارة النظام',
            'permissions' => ['settings.manage'],
            'admin_only' => true,
        ],

        'developer' => [
            'label' => 'لوحة المطور',
            'href' => 'modules/developer/index.php',
            'icon' => 'settings',
            'group' => 'المطور',
            'permissions' => [],
            'developer_only' => true,
        ],
    ];
}

function dashboard_preferences_key(int $userId): string
{
    return 'dashboard_shortcuts_user_' . $userId;
}

function dashboard_available_shortcuts(): array
{
    return array_filter(
        dashboard_shortcut_catalog(),
        static function (array $shortcut): bool {
            if (!empty($shortcut['developer_only']) && !is_developer_account()) {
                return false;
            }
            if (!empty($shortcut['admin_only']) && !is_system_administrator()) {
                return false;
            }

            foreach (($shortcut['permission_groups'] ?? []) as $permissionGroup) {
                if (!can_any($permissionGroup)) {
                    return false;
                }
            }

            $permissions = $shortcut['permissions'] ?? [];
            return !$permissions || can_any($permissions);
        }
    );
}

function dashboard_default_shortcut_ids(array $available): array
{
    $preferred = [
        'payments',
        'new_payment',
        'installments',
        'students',
        'reservation',
        'cashboxes',
        'vouchers',
        'reports',
        'accounts',
    ];

    return array_values(array_filter($preferred, static fn(string $id): bool => isset($available[$id])));
}

function dashboard_saved_shortcut_ids(PDO $pdo, int $userId, array $available): array
{
    if ($userId <= 0 || !database_table_exists($pdo, 'system_settings')) {
        return dashboard_default_shortcut_ids($available);
    }

    try {
        $raw = (string) fetch_value(
            $pdo,
            "SELECT setting_value FROM system_settings WHERE setting_key = ? AND deleted_at IS NULL LIMIT 1",
            [dashboard_preferences_key($userId)],
            ''
        );
    } catch (Throwable $exception) {
        error_log('[dashboard-shortcuts] ' . $exception->getMessage());
        return dashboard_default_shortcut_ids($available);
    }
    $saved = json_decode($raw, true);
    if (!is_array($saved)) {
        return dashboard_default_shortcut_ids($available);
    }

    return array_values(array_filter(array_unique(array_map('strval', $saved)), static fn(string $id): bool => isset($available[$id])));
}

function dashboard_academic_months(string $startDate, string $endDate): array
{
    $months = [];
    $cursor = new DateTimeImmutable(date('Y-m-01', strtotime($startDate)));
    $last = new DateTimeImmutable(date('Y-m-01', strtotime($endDate)));
    while ($cursor <= $last) {
        $months[$cursor->format('Y-m')] = 0;
        $cursor = $cursor->modify('+1 month');
    }

    return $months;
}

$currentDashboardUser = $pdo instanceof PDO ? current_user($pdo) : null;
$dashboardUserId = (int) ($currentDashboardUser['id'] ?? ($_SESSION['user_id'] ?? 0));
$availableShortcuts = dashboard_available_shortcuts();
$availableShortcutGroups = [];
foreach ($availableShortcuts as $shortcutId => $shortcut) {
    $groupName = (string) ($shortcut['group'] ?? 'عام');
    $availableShortcutGroups[$groupName][$shortcutId] = $shortcut;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'save_dashboard_shortcuts') {
    require_csrf();
    try {
        if (!$pdo instanceof PDO || !database_table_exists($pdo, 'system_settings')) {
            throw new RuntimeException('تعذر حفظ إعدادات الرئيسية حالياً.');
        }
        $submitted = json_decode((string) ($_POST['shortcut_order'] ?? '[]'), true);
        if (!is_array($submitted)) {
            throw new RuntimeException('ترتيب الاختصارات غير صالح.');
        }
        $shortcutIds = array_values(array_filter(array_unique(array_map('strval', $submitted)), static fn(string $id): bool => isset($availableShortcuts[$id])));
        $pdo->prepare(
            "INSERT INTO system_settings (setting_key, setting_value, setting_type, group_name, created_at)
             VALUES (?, ?, 'json', 'user_dashboard', NOW())
             ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value), setting_type = 'json', group_name = 'user_dashboard', deleted_at = NULL, updated_at = NOW()"
        )->execute([dashboard_preferences_key($dashboardUserId), json_encode($shortcutIds, JSON_UNESCAPED_UNICODE)]);
        log_audit($pdo, 'save_dashboard_shortcuts', 'dashboard', $dashboardUserId, null, ['shortcuts' => $shortcutIds]);
        set_flash('success', 'تم حفظ ترتيب اختصاراتك.');
    } catch (Throwable $exception) {
        set_flash('danger', safe_exception_message($exception, 'تعذر حفظ اختصارات الرئيسية.'));
    }
    redirect('dashboard.php');
}

$shortcutIds = $pdo instanceof PDO
    ? dashboard_saved_shortcut_ids($pdo, $dashboardUserId, $availableShortcuts)
    : dashboard_default_shortcut_ids($availableShortcuts);
$dashboardShortcuts = [];
foreach ($shortcutIds as $shortcutId) {
    if (isset($availableShortcuts[$shortcutId])) {
        $dashboardShortcuts[$shortcutId] = $availableShortcuts[$shortcutId];
    }
}

$cashboxSummary = [
    'scope_label' => 'كــــل المــــدارس',
    'previous_balance' => 0,
    'today_in' => 0,
    'today_out' => 0,
    'current_balance' => 0,
    'cash_previous_balance' => 0,
    'cash_today_in' => 0,
    'cash_today_out' => 0,
    'cash_current_balance' => 0,
    'pos_previous_balance' => 0,
    'pos_today_in' => 0,
    'pos_today_out' => 0,
    'pos_current_balance' => 0,
];
$lateMonthLabels = ['غير مسدد', 'أقل من 50%', 'متأخر جزئياً'];
$lateMonthValues = [0, 0, 0];
$lateYearLabels = [];
$lateYearValues = [];
$lateMonthTotal = 0;
$lateAcademicYearTotal = 0;
$lateDataAsOf = date('Y-m-d');
$currentAcademicYear = null;
$dayNames = ['Saturday' => 'السبت', 'Sunday' => 'الأحد', 'Monday' => 'الاثنين', 'Tuesday' => 'الثلاثاء', 'Wednesday' => 'الأربعاء', 'Thursday' => 'الخميس', 'Friday' => 'الجمعة'];
$monthNames = [1 => 'كانون الثاني', 2 => 'شباط', 3 => 'آذار', 4 => 'نيسان', 5 => 'أيار', 6 => 'حزيران', 7 => 'تموز', 8 => 'آب', 9 => 'أيلول', 10 => 'تشرين الأول', 11 => 'تشرين الثاني', 12 => 'كانون الأول'];
$chartMonthNames = [1 => 'كانون 2', 2 => 'شباط', 3 => 'آذار', 4 => 'نيسان', 5 => 'أيار', 6 => 'حزيران', 7 => 'تموز', 8 => 'آب', 9 => 'أيلول', 10 => 'تشرين 1', 11 => 'تشرين 2', 12 => 'كانون 1'];

if ($pdo instanceof PDO) {
    try {
        $cashboxCacheKey = 'split_v2_user_' . $dashboardUserId . '_date_' . date('Y-m-d');
        $cashboxCache = $_SESSION['_dashboard_cashbox_cache'][$cashboxCacheKey] ?? null;
        if (is_array($cashboxCache) && (int) ($cashboxCache['expires_at'] ?? 0) >= time()) {
            $cachedSummary = $cashboxCache['summary'] ?? null;
            if (is_array($cachedSummary)) {
                $cashboxSummary = array_merge($cashboxSummary, $cachedSummary);
            }
        } else {
            $cashboxSummary = cashbox_daily_summary($pdo, $currentDashboardUser, date('Y-m-d'));
            $_SESSION['_dashboard_cashbox_cache'] = [
                $cashboxCacheKey => [
                    'expires_at' => time() + 60,
                    'summary' => $cashboxSummary,
                ],
            ];
        }
    } catch (Throwable $exception) {
        error_log('[dashboard-cashbox-summary] ' . $exception->getMessage());
    }

    try {
        $currentAcademicYear = current_academic_year($pdo);
        if ($currentAcademicYear) {
            $today = date('Y-m-d');
            $yearStart = (string) $currentAcademicYear['start_date'];
            $yearEnd = (string) $currentAcademicYear['end_date'];
            $lateCutoff = min($today, $yearEnd);
            $lateDataAsOf = $lateCutoff;
            $lateCacheKey = 'user_' . $dashboardUserId
                . '_year_' . (int) $currentAcademicYear['id']
                . '_cutoff_' . $lateCutoff;
            $lateCache = $_SESSION['_dashboard_late_cache'][$lateCacheKey] ?? null;
            if (is_array($lateCache) && (int) ($lateCache['expires_at'] ?? 0) >= time()) {
                $lateStatistics = is_array($lateCache['statistics'] ?? null)
                    ? $lateCache['statistics']
                    : dashboard_late_students_statistics([]);
            } else {
                [$lateScopeSql, $lateScopeParams] = cashbox_scope_sql(
                    $pdo,
                    'COALESCE(year_placement.school_id, students.school_id)',
                    $currentDashboardUser
                );
                $lateRows = $lateCutoff >= $yearStart ? fetch_all(
                    $pdo,
                    "SELECT installments.student_id,
                            DATE_FORMAT(installments.due_date, '%Y-%m') AS due_month,
                            SUM(installments.total_amount) AS due_amount,
                            SUM(LEAST(
                                installments.total_amount,
                                GREATEST(COALESCE(installments.paid_amount, 0), 0)
                            )) AS paid_amount,
                            SUM(GREATEST(COALESCE(installments.remaining_amount, 0), 0)) AS remaining_amount
                     FROM installments
                     INNER JOIN students ON students.id = installments.student_id
                     LEFT JOIN (
                        SELECT student_id, academic_year_id, MIN(reservation_date) AS reservation_date
                        FROM seat_reservations
                        WHERE deleted_at IS NULL
                          AND status <> 'cancelled'
                        GROUP BY student_id, academic_year_id
                     ) AS reservation_enrollment
                        ON reservation_enrollment.student_id = students.id
                       AND reservation_enrollment.academic_year_id = installments.academic_year_id
                     LEFT JOIN student_academic_records AS year_placement
                        ON year_placement.student_id = students.id
                       AND year_placement.academic_year_id = installments.academic_year_id
                       AND year_placement.deleted_at IS NULL
                     WHERE installments.deleted_at IS NULL
                       AND students.deleted_at IS NULL
                       AND students.status IN ('active', 'reserved')
                       AND installments.academic_year_id = ?
                       AND installments.due_date BETWEEN ? AND ?
                       AND installments.due_date >= COALESCE(reservation_enrollment.reservation_date, installments.due_date)
                       AND installments.status NOT IN ('void', 'full_exempt')" . $lateScopeSql . "
                     GROUP BY installments.student_id, DATE_FORMAT(installments.due_date, '%Y-%m')
                     HAVING SUM(GREATEST(COALESCE(installments.remaining_amount, 0), 0)) > 0.001
                     ORDER BY due_month",
                    array_merge([
                        (int) $currentAcademicYear['id'],
                        $yearStart,
                        $lateCutoff,
                    ], $lateScopeParams)
                ) : [];
                $lateStatistics = dashboard_late_students_statistics($lateRows);
                $_SESSION['_dashboard_late_cache'] = [
                    $lateCacheKey => [
                        'expires_at' => time() + 180,
                        'statistics' => $lateStatistics,
                    ],
                ];
            }
            $academicMonths = dashboard_academic_months($yearStart, $yearEnd);
            $lateMonthValues = $lateStatistics['status_values'];
            $lateMonthTotal = (int) $lateStatistics['students_total'];
            $lateAcademicYearTotal = $lateMonthTotal;

            foreach (array_keys($academicMonths) as $monthKey) {
                $monthNumber = (int) substr($monthKey, 5, 2);
                $lateYearLabels[] = $chartMonthNames[$monthNumber] ?? $monthKey;
                $lateYearValues[] = (int) ($lateStatistics['month_values'][$monthKey] ?? 0);
            }
        }
    } catch (Throwable $exception) {
        error_log('[dashboard-overdue-summary] ' . $exception->getMessage());
        $currentAcademicYear = null;
    }
}

$todayBalance = (float) $cashboxSummary['today_in'] - (float) $cashboxSummary['today_out'];
$cashTodayBalance = (float) $cashboxSummary['cash_today_in'] - (float) $cashboxSummary['cash_today_out'];
$posTodayBalance = (float) $cashboxSummary['pos_today_in'] - (float) $cashboxSummary['pos_today_out'];
$todayName = $dayNames[date('l')] ?? date('l');
$monthName = $monthNames[(int) date('n')] ?? date('F');
$dashboardEntryAnimation = !empty($_SESSION['dashboard_entry_animation']);
unset($_SESSION['dashboard_entry_animation']);

include __DIR__ . '/includes/header.php';
?>
<section class="simple-dashboard personal-dashboard<?= $dashboardEntryAnimation ? ' dashboard-enter' : '' ?>" aria-label="الرئيسيـــــة">
    <div class="simple-dashboard-head">
        <div>
            <span><?= e($todayName . '، ' . date('d') . ' ' . $monthName . ' ' . date('Y')) ?></span>
            <h1>الرئيسيــــــة</h1>
            <p><?= e($cashboxSummary['scope_label']) ?></p>
        </div>
        <button class="btn btn-light dashboard-customize-button" type="button" data-open-modal="dashboardShortcutsModal">تخصيص الاختصارات</button>
    </div>

    <div class="dashboard-cashbox-balances">
        <section class="dashboard-cashbox-balance-group" aria-label="صندوق النقد">
            <header class="dashboard-cashbox-balance-heading">
                <div><h2>صندوق النقد</h2></div>
                <small>الحركات النقدية الخاصة بالمستخدم</small>
            </header>
            <div class="simple-balance-grid">
                <article class="simple-balance-card"><span>الرصيد السابق</span><strong><?= money_iqd($cashboxSummary['cash_previous_balance']) ?></strong></article>
                <article class="simple-balance-card today <?= $cashTodayBalance < 0 ? 'negative' : '' ?>"><span>رصيد اليوم</span><strong><?= money_iqd($cashTodayBalance) ?></strong></article>
                <article class="simple-balance-card current"><span>الرصيد الحالي</span><strong><?= money_iqd($cashboxSummary['cash_current_balance']) ?></strong></article>
            </div>
        </section>
        <section class="dashboard-cashbox-balance-group is-pos" aria-label="صندوق POS">
            <header class="dashboard-cashbox-balance-heading">
                <div><h2>صندوق POS</h2></div>
                <small>حركات الدفع الإلكتروني الخاصة بالمستخدم</small>
            </header>
            <div class="simple-balance-grid">
                <article class="simple-balance-card"><span>الرصيد السابق</span><strong><?= money_iqd($cashboxSummary['pos_previous_balance']) ?></strong></article>
                <article class="simple-balance-card today <?= $posTodayBalance < 0 ? 'negative' : '' ?>"><span>رصيد اليوم</span><strong><?= money_iqd($posTodayBalance) ?></strong></article>
                <article class="simple-balance-card current"><span>الرصيد الحالي</span><strong><?= money_iqd($cashboxSummary['pos_current_balance']) ?></strong></article>
            </div>
        </section>
    </div>

    <section class="dashboard-late-charts" aria-label="الطلاب المتأخرون بالدفع">
        <article class="dashboard-chart-panel">
            <header><div><span>حتى <?= e(short_date($lateDataAsOf)) ?></span><h2>الطلاب المتأخرون بالدفع</h2></div><strong><?= e((string) $lateMonthTotal) ?></strong></header>
            <canvas data-chart="bar" height="220" data-labels='<?= e(json_encode($lateMonthLabels, JSON_UNESCAPED_UNICODE)) ?>' data-values='<?= e(json_encode($lateMonthValues)) ?>'></canvas>
        </article>
        <article class="dashboard-chart-panel">
            <header><div><span><?= e($currentAcademicYear['name'] ?? 'السنة الدراسية الحالية') ?></span><h2>المتأخرون خلال العام الدراسي</h2></div><strong><?= e((string) $lateAcademicYearTotal) ?></strong></header>
            <canvas data-chart="bar" height="220" data-labels='<?= e(json_encode($lateYearLabels, JSON_UNESCAPED_UNICODE)) ?>' data-values='<?= e(json_encode($lateYearValues)) ?>'></canvas>
        </article>
    </section>

    <section class="dashboard-shortcuts-panel">
        <div class="dashboard-shortcuts-head"><div><h2>اختصاراتي</h2><p>اسحب الاختصارات لتغيير ترتيبها، ثم احفظ.</p></div></div>
        <form method="post" id="dashboardShortcutsForm">
            <?= csrf_field() ?>
            <input type="hidden" name="action" value="save_dashboard_shortcuts">
            <input type="hidden" name="shortcut_order" id="dashboardShortcutOrder" value="<?= e(json_encode(array_keys($dashboardShortcuts), JSON_UNESCAPED_UNICODE)) ?>">
            <div class="dashboard-shortcuts-grid" id="dashboardShortcutsGrid" data-dashboard-sortable>
                <?php foreach ($dashboardShortcuts as $shortcutId => $shortcut): ?>
                    <a class="dashboard-shortcut" href="<?= e(url($shortcut['href'])) ?>" draggable="true" data-shortcut-id="<?= e($shortcutId) ?>">
                        <span class="dashboard-shortcut-icon"><?= sidebar_icon($shortcut['icon']) ?></span>
                        <strong><?= e($shortcut['label']) ?></strong>
                        <span class="dashboard-shortcut-handle" aria-hidden="true">⋮⋮</span>
                    </a>
                <?php endforeach; ?>
                <?php if (!$dashboardShortcuts): ?><div class="empty-state dashboard-shortcuts-empty">لا توجد اختصارات مفعلة. استخدم زر التخصيص لإضافتها.</div><?php endif; ?>
            </div>
            <?php if ($dashboardShortcuts): ?><div class="dashboard-shortcuts-actions"><button class="btn btn-primary" type="submit">حفظ الترتيب</button></div><?php endif; ?>
        </form>
    </section>
</section>

<div class="modal-backdrop" id="dashboardShortcutsModal">
    <div class="modal dashboard-shortcuts-modal">
        <div class="modal-header">
            <div>
                <h2>تخصيص الاختصارات</h2>
                <p>اختر أي صفحة مسموحة لك داخل النظام.</p>
            </div>
            <button class="close-modal" type="button" data-close-modal aria-label="إغلاق">×</button>
        </div>
        <div class="modal-body">
            <form method="post" id="dashboardShortcutsSettingsForm">
                <?= csrf_field() ?>
                <input type="hidden" name="action" value="save_dashboard_shortcuts">
                <input type="hidden" name="shortcut_order" id="dashboardShortcutSettingsOrder">
                <div class="dashboard-shortcuts-toolbar">
                    <label class="dashboard-shortcuts-search">
                        <span><?= sidebar_icon('list') ?></span>
                        <input type="search" id="dashboardShortcutSearch" placeholder="ابحث عن أي صفحة..." autocomplete="off">
                    </label>
                    <div class="dashboard-shortcuts-bulk-actions">
                        <span class="dashboard-shortcuts-selected-count" id="dashboardShortcutSelectedCount"></span>
                        <button type="button" data-select-visible-shortcuts>تحديد الظاهر</button>
                        <button type="button" data-clear-shortcuts>إلغاء تحديد الكل</button>
                    </div>
                </div>
                <div class="dashboard-shortcuts-options" id="dashboardShortcutOptions">
                    <?php foreach ($availableShortcutGroups as $groupName => $groupShortcuts): ?>
                        <section class="dashboard-shortcut-option-group" data-shortcut-group>
                            <header>
                                <h3><?= e($groupName) ?></h3>
                                <span><?= e((string) count($groupShortcuts)) ?> صفحة</span>
                            </header>
                            <div class="dashboard-shortcut-option-grid">
                                <?php foreach ($groupShortcuts as $shortcutId => $shortcut): ?>
                                    <label data-shortcut-option data-search-text="<?= e($groupName . ' ' . $shortcut['label']) ?>">
                                        <input type="checkbox" value="<?= e($shortcutId) ?>" <?= isset($dashboardShortcuts[$shortcutId]) ? 'checked' : '' ?>>
                                        <span><?= sidebar_icon($shortcut['icon']) ?></span>
                                        <strong><?= e($shortcut['label']) ?></strong>
                                    </label>
                                <?php endforeach; ?>
                            </div>
                        </section>
                    <?php endforeach; ?>
                    <div class="empty-state dashboard-shortcut-search-empty" id="dashboardShortcutSearchEmpty" hidden>لا توجد صفحة مطابقة للبحث.</div>
                </div>
                <div class="form-actions"><button class="btn btn-primary" type="submit">حفظ الاختصارات</button><button class="btn btn-light" type="button" data-close-modal>إلغاء</button></div>
            </form>
        </div>
    </div>
</div>

<script>
document.addEventListener('DOMContentLoaded', () => {
    const grid = document.getElementById('dashboardShortcutsGrid');
    const orderField = document.getElementById('dashboardShortcutOrder');
    const settingsForm = document.getElementById('dashboardShortcutsSettingsForm');
    const settingsOrderField = document.getElementById('dashboardShortcutSettingsOrder');
    const searchField = document.getElementById('dashboardShortcutSearch');
    const optionsContainer = document.getElementById('dashboardShortcutOptions');
    const selectedCount = document.getElementById('dashboardShortcutSelectedCount');
    const searchEmpty = document.getElementById('dashboardShortcutSearchEmpty');
    let dragged = null;

    const currentOrder = () => Array.from(grid?.querySelectorAll('[data-shortcut-id]') || []).map((item) => item.dataset.shortcutId);
    const syncOrder = () => { if (orderField) orderField.value = JSON.stringify(currentOrder()); };
    const optionCheckboxes = () => Array.from(settingsForm?.querySelectorAll('[data-shortcut-option] input[type="checkbox"]') || []);
    const syncSelectedCount = () => {
        if (!selectedCount) return;
        const total = optionCheckboxes().length;
        const checked = optionCheckboxes().filter((input) => input.checked).length;
        selectedCount.textContent = `${checked} من ${total} محدد`;
    };
    const filterShortcutOptions = () => {
        const query = (searchField?.value || '').trim().toLocaleLowerCase('ar');
        let visibleOptions = 0;
        optionsContainer?.querySelectorAll('[data-shortcut-group]').forEach((group) => {
            let groupVisible = 0;
            group.querySelectorAll('[data-shortcut-option]').forEach((option) => {
                const matches = query === '' || (option.dataset.searchText || '').toLocaleLowerCase('ar').includes(query);
                option.hidden = !matches;
                if (matches) {
                    groupVisible++;
                    visibleOptions++;
                }
            });
            group.hidden = groupVisible === 0;
        });
        if (searchEmpty) searchEmpty.hidden = visibleOptions !== 0;
    };

    grid?.addEventListener('dragstart', (event) => {
        dragged = event.target.closest('[data-shortcut-id]');
        if (dragged) {
            dragged.classList.add('dragging');
            event.dataTransfer.effectAllowed = 'move';
        }
    });
    grid?.addEventListener('dragend', () => { dragged?.classList.remove('dragging'); dragged = null; syncOrder(); });
    grid?.addEventListener('dragover', (event) => {
        event.preventDefault();
        const target = event.target.closest('[data-shortcut-id]');
        if (!dragged || !target || target === dragged) return;
        const box = target.getBoundingClientRect();
        grid.insertBefore(dragged, event.clientX < box.left + box.width / 2 ? target : target.nextSibling);
    });

    settingsForm?.addEventListener('submit', () => {
        const selected = Array.from(settingsForm.querySelectorAll('input[type="checkbox"]:checked')).map((input) => input.value);
        const ordered = currentOrder().filter((id) => selected.includes(id));
        selected.forEach((id) => { if (!ordered.includes(id)) ordered.push(id); });
        settingsOrderField.value = JSON.stringify(ordered);
    });
    settingsForm?.addEventListener('change', (event) => {
        if (event.target.matches('[data-shortcut-option] input[type="checkbox"]')) syncSelectedCount();
    });
    searchField?.addEventListener('input', filterShortcutOptions);
    settingsForm?.querySelector('[data-select-visible-shortcuts]')?.addEventListener('click', () => {
        optionsContainer?.querySelectorAll('[data-shortcut-option]:not([hidden]) input[type="checkbox"]').forEach((input) => {
            input.checked = true;
        });
        syncSelectedCount();
    });
    settingsForm?.querySelector('[data-clear-shortcuts]')?.addEventListener('click', () => {
        optionCheckboxes().forEach((input) => { input.checked = false; });
        syncSelectedCount();
    });
    syncOrder();
    syncSelectedCount();
    filterShortcutOptions();
});
</script>
<?php include __DIR__ . '/includes/footer.php'; ?>
