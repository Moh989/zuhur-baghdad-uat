<?php
declare(strict_types=1);

function base_url(): string
{
    $script = str_replace('\\', '/', $_SERVER['SCRIPT_NAME'] ?? '');
    foreach (['/modules/', '/ajax/', '/api/', '/cron/'] as $marker) {
        $position = strpos($script, $marker);
        if ($position !== false) {
            $base = rtrim(substr($script, 0, $position), '/');
            return $base === '' ? '' : $base;
        }
    }

    $dir = rtrim(str_replace('\\', '/', dirname($script)), '/');
    return ($dir === '' || $dir === '.' || $dir === '/') ? '' : $dir;
}

function url(string $path = ''): string
{
    if (preg_match('#^https?://#i', $path)) {
        return $path;
    }

    return base_url() . '/' . ltrim($path, '/');
}

function asset(string $path): string
{
    return url('assets/' . ltrim($path, '/'));
}

function e(?string $value): string
{
    return htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function redirect(string $path): never
{
    header('Location: ' . url($path));
    exit;
}

function set_flash(string $type, string $message): void
{
    if ($type === 'success' && function_exists('developer_simulation_enabled') && developer_simulation_enabled()) {
        $type = 'info';
        $message = 'تم تنفيذ العملية في وضع المحاكاة فقط، ثم أُلغي أثرها ولن تُحفظ في قاعدة البيانات. ' . $message;
    }
    $_SESSION['flash'][] = ['type' => $type, 'message' => $message];
}

function get_flash(): array
{
    $messages = $_SESSION['flash'] ?? [];
    unset($_SESSION['flash']);
    return $messages;
}

function invalidate_financial_ui_cache(): void
{
    unset(
        $_SESSION['_dashboard_late_cache'],
        $_SESSION['_dashboard_cashbox_cache'],
        $_SESSION['_topbar_overdue_cache']
    );
}

function money_iqd(float|int|string|null $amount): string
{
    return number_format((float) $amount, 0) . ' ' . APP_CURRENCY;
}

function iqd_number(float|int|string|null $amount): string
{
    return number_format((float) $amount, 0);
}

function normalize_amount(float|int|string|null $amount): float
{
    if ($amount === null) {
        return 0.0;
    }

    $value = strtr((string) $amount, [
        '٠' => '0',
        '١' => '1',
        '٢' => '2',
        '٣' => '3',
        '٤' => '4',
        '٥' => '5',
        '٦' => '6',
        '٧' => '7',
        '٨' => '8',
        '٩' => '9',
        '٬' => '',
        ',' => '',
        ' ' => '',
        APP_CURRENCY => '',
    ]);

    $value = preg_replace('/[^\d.]/', '', $value) ?: '0';
    return (float) $value;
}

function short_date(?string $date): string
{
    if (!$date) {
        return '-';
    }

    return date('Y/m/d', strtotime($date));
}

function short_datetime(?string $datetime): string
{
    if (!$datetime) {
        return '-';
    }

    $timestamp = strtotime($datetime);
    return $timestamp ? date('Y/m/d - h:i A', $timestamp) : '-';
}

function status_badge(string $status): string
{
    $map = [
        'active' => ['نشط', 'success'],
        'passed' => ['ناجح', 'success'],
        'failed' => ['راسب', 'danger'],
        'inactive' => ['متوقف', 'muted'],
        'suspended' => ['معلق', 'warning'],
        'new' => ['جديد', 'info'],
        'confirmed' => ['مؤكد', 'success'],
        'cancelled' => ['ملغى', 'muted'],
        'converted' => ['محول إلى طالب', 'success'],
        'reserved' => ['محجوز', 'info'],
        'withdrawn' => ['منسحب', 'danger'],
        'graduated' => ['متخرج', 'success'],
        'transferred' => ['منقول', 'warning'],
        'unpaid' => ['غير مدفوع', 'muted'],
        'partial' => ['مدفوع جزئياً', 'warning'],
        'paid' => ['مدفوع بالكامل', 'success'],
        'overdue' => ['متأخر', 'danger'],
        'void' => ['ملغى', 'muted'],
        'partial_exempt' => ['معفى جزئياً', 'info'],
        'full_exempt' => ['معفى كلياً', 'success'],
        'posted' => ['مرحّل', 'success'],
        'draft' => ['مسودة', 'muted'],
        'approved' => ['معتمد', 'success'],
        'pending' => ['بانتظار الاعتماد', 'warning'],
        'rejected' => ['مرفوض', 'danger'],
        'completed' => ['مكتمل', 'success'],
        'cancelled' => ['ملغى', 'muted'],
        'reversed' => ['معكوس / مسترجع', 'danger'],
        'linked' => ['مرتبط بسند', 'info'],
        'not_linked' => ['غير مرتبط بسند', 'warning'],
        'cash' => ['نقد', 'success'],
        'bank_transfer' => ['دفع إلكتروني', 'info'],
        'card' => ['دفع إلكتروني', 'info'],
        'cheque' => ['صك', 'warning'],
        'other' => ['أخرى', 'muted'],
    ];

    [$label, $class] = $map[$status] ?? [$status, 'muted'];
    return '<span class="badge badge-' . e($class) . '">' . e($label) . '</span>';
}

function movement_type_label(?string $type): string
{
    return [
        'receipt' => 'قبض',
        'payment' => 'صرف',
        'journal' => 'قيد',
        'adjustment' => 'تسوية',
        'student_payment' => 'مدفوعة طالب',
        'discount' => 'خصم',
        'exemption' => 'إعفاء',
    ][$type ?? ''] ?? (string) $type;
}

function installment_table_date(?string $date): string
{
    return $date ? date('Y/n/j', strtotime($date)) : '-';
}

function installment_table_status_label(?string $status): string
{
    return [
        'unpaid' => 'غير مدفوع',
        'partial' => 'مدفوع جزئياً',
        'paid' => 'مدفوع',
        'overdue' => 'متأخر',
        'void' => 'ملغى',
        'partial_exempt' => 'معفى جزئياً',
        'full_exempt' => 'معفى كلياً',
    ][$status ?? ''] ?? (string) $status;
}

if (!function_exists('student_grade_label')) {
    function student_grade_label(?string $className, ?string $stageName = null): string
    {
        $className = trim((string) $className);
        if ($className !== '') {
            return $className;
        }

        $stageName = trim((string) $stageName);
        return $stageName !== '' ? $stageName : '-';
    }
}

function audit_action_label(?string $action): string
{
    return [
        'login' => 'تسجيل دخول',
        'logout' => 'تسجيل خروج',
        'logout_idle' => 'إنهاء جلسة بسبب الخمول',
        'create' => 'إضافة سجل',
        'soft_delete' => 'حذف منطقي',
        'update' => 'تعديل سجل',
        'update_student' => 'تعديل معلومات طالب',
        'import_student' => 'استيراد طالب',
        'import_student_financial_record' => 'استيراد السجل المالي لطالب',
        'financial_students_import_batch' => 'استيراد دفعة طلاب مالية',
        'create_payment' => 'إنشاء مدفوعة',
        'update_payment' => 'تعديل مدفوعة',
        'cancel_payment' => 'إلغاء مدفوعة',
        'print_receipt' => 'طباعة وصل',
        'create_receipt_voucher' => 'إنشاء سند قبض',
        'create_reversal_voucher' => 'إنشاء قيد عكسي',
        'create_automated_voucher' => 'إنشاء سند محاسبي تلقائي',
        'create_journal_voucher' => 'إنشاء سند قيد',
        'update_voucher' => 'تعديل سند محاسبي',
        'update_journal_voucher' => 'تعديل سند قيد',
        'edit_seat_reservation' => 'تعديل حجز مقعد',
        'correct_reservation_placement' => 'تصحيح مدرسة وصف الطالب',
        'adjust_reservation_accounting' => 'تعديل الأثر المحاسبي لحجز',
        'cancel_seat_reservation' => 'إلغاء حجز مقعد',
        'reverse_payment_for_reservation' => 'عكس مدفوعة حجز',
        'discount' => 'إضافة خصم',
        'exemption' => 'إضافة إعفاء',
        'reschedule' => 'إعادة جدولة',
        'promote' => 'ترحيل طالب',
        'promote_student' => 'ترحيل طالب',
        'bulk_promote' => 'ترحيل جماعي للطلاب',
        'set_academic_result' => 'اعتماد نتيجة الطالب',
        'close_financial_year' => 'إقفال السنة المالية',
        'convert' => 'تحويل حجز',
        'create_hr_employee' => 'إضافة موظف',
        'update_hr_employee' => 'تعديل موظف',
        'archive_hr_employee' => 'أرشفة موظف',
        'save_hr_payroll' => 'حفظ كشف رواتب',
        'export_hr_payroll_full' => 'تصدير كشف الرواتب',
        'export_hr_payroll_bank' => 'تصدير كشف البنك',
        'export_hr_payroll_accountant' => 'تصدير كشف المحاسب',
        'create_attendance_device' => 'إضافة جهاز بصمة',
        'delete_attendance_device_permanently' => 'حذف جهاز بصمة',
        'update_system_settings' => 'تعديل إعدادات النظام',
        'download_system_data_backup' => 'تنزيل نسخة احتياطية لبيانات النظام',
        'create_academic_year' => 'إضافة سنة دراسية',
        'update_academic_year' => 'تعديل سنة دراسية',
        'set_current_academic_year' => 'تحديد السنة الدراسية الحالية',
        'create_account' => 'إضافة حساب',
        'update_account' => 'تعديل حساب',
        'archive_account' => 'أرشفة حساب',
        'create_user' => 'إضافة مستخدم',
        'update_user' => 'تعديل مستخدم',
        'delete_user' => 'حذف مستخدم',
        'toggle_user_status' => 'تغيير حالة مستخدم',
        'update_role_permissions' => 'تعديل صلاحيات دور',
        'update_user_permissions' => 'تعديل صلاحيات مستخدم',
    ][$action ?? ''] ?? (string) $action;
}

function school_level_label(?string $type): string
{
    return [
        'primary' => 'ابتدائي',
        'middle' => 'متوسطة',
        'preparatory' => 'إعدادية',
    ][$type ?? ''] ?? (string) $type;
}

function fetch_value(PDO $pdo, string $sql, array $params = [], mixed $default = 0): mixed
{
    $statement = $pdo->prepare($sql);
    $statement->execute($params);
    $value = $statement->fetchColumn();
    return $value === false || $value === null ? $default : $value;
}

function fetch_all(PDO $pdo, string $sql, array $params = []): array
{
    $statement = $pdo->prepare($sql);
    $statement->execute($params);
    return $statement->fetchAll();
}

function fetch_one(PDO $pdo, string $sql, array $params = []): ?array
{
    $statement = $pdo->prepare($sql);
    $statement->execute($params);
    $row = $statement->fetch();
    return $row ?: null;
}

function school_system_name(?PDO $pdo = null): string
{
    if (!$pdo || !database_table_exists($pdo, 'system_settings')) {
        return 'UAT | ' . APP_NAME;
    }

    static $cache = [];
    $cacheKey = spl_object_id($pdo);
    if (isset($cache[$cacheKey])) {
        return $cache[$cacheKey];
    }

    try {
        $name = trim((string) fetch_value(
            $pdo,
            "SELECT setting_value FROM system_settings WHERE setting_key = 'school_name' AND deleted_at IS NULL LIMIT 1",
            [],
            ''
        ));
    } catch (Throwable) {
        $name = '';
    }

    return $cache[$cacheKey] = 'UAT | ' . ($name !== '' ? $name : APP_NAME);
}

function permission_module_label(string $module): string
{
    return [
        'dashboard' => 'الرئيسية',
        'students' => 'الطلاب',
        'payments' => 'المدفوعات',
        'installments' => 'الأقساط',
        'vouchers' => 'السندات',
        'reports' => 'التقارير',
        'cashboxes' => 'الصناديق',
        'hr' => 'الموارد البشرية',
        'system' => 'إدارة النظام',
        'general' => 'عام',
    ][$module] ?? $module;
}

function core_permission_definitions(): array
{
    return [
        ['dashboard.view', 'عرض الرئيسية', 'dashboard', 'الدخول إلى صفحة الإحصائيات العامة.'],
        ['students.view', 'عرض الطلاب', 'students', 'عرض قائمة الطلاب وملفاتهم.'],
        ['students.create', 'إضافة طالب', 'students', 'إنشاء طالب جديد.'],
        ['students.edit', 'تعديل طالب', 'students', 'تعديل بيانات الطالب.'],
        ['students.delete', 'حذف طالب منطقي', 'students', 'إخفاء الطالب دون حذف السجلات المالية.'],
        ['students.import', 'استيراد طلاب Excel', 'students', 'استيراد الطلاب من ملف Excel.'],
        ['students.reservations', 'حجز المقاعد', 'students', 'إدارة حجوزات المقاعد وتحويلها إلى طلاب.'],
        ['students.reservations.edit', 'تعديل حجز مقعد', 'students', 'تصحيح بيانات حجز المقعد وتغيير تخصيصه قبل تسجيل حركة مالية.'],
        ['students.reservations.cancel', 'إلغاء حجز مقعد مالياً', 'students', 'إلغاء الحجز وعكس قيوده المالية واسترجاع المبلغ عند الحاجة.'],
        ['students.previous', 'ترحيل الطلاب ونتائجهم', 'students', 'اعتماد نتائج الطلاب وترحيل المؤهلين للسنة التالية.'],
        ['students.financial', 'السجل المالي للطالب', 'students', 'عرض تبويب الطالب المالي والوصولات.'],
        ['payments.manage', 'إدارة المدفوعات بالكامل', 'payments', 'صلاحية إدارية تشمل عمليات المدفوعات.'],
        ['payments.view', 'عرض المدفوعات', 'payments', 'فتح قائمة المدفوعات وتفاصيلها.'],
        ['payments.create', 'إنشاء مدفوعة', 'payments', 'تسجيل مدفوعة جديدة.'],
        ['payments.edit', 'تعديل مدفوعة', 'payments', 'تعديل مدفوعة غير مقفلة.'],
        ['payments.cancel', 'إلغاء مدفوعة', 'payments', 'إلغاء/عكس مدفوعة.'],
        ['payments.print', 'طباعة وصولات المدفوعات', 'payments', 'طباعة وصل دفع.'],
        ['payments.export', 'تصدير المدفوعات', 'payments', 'تصدير بيانات المدفوعات.'],
        ['payments.view_all', 'عرض جميع المدفوعات', 'payments', 'عرض مدفوعات كل الموظفين.'],
        ['payments.view_own', 'عرض مدفوعاتي فقط', 'payments', 'عرض المدفوعات التي سجلها المستخدم فقط.'],
        ['payments.approve_overpayment', 'اعتماد الدفع الزائد', 'payments', 'السماح بمعالجة الدفع الزائد.'],
        ['payments.view_reports', 'عرض تقارير المدفوعات', 'payments', 'فتح تقارير المدفوعات.'],
        ['installments.manage', 'إدارة الأقساط بالكامل', 'installments', 'صلاحية إدارية تشمل عمليات الأقساط.'],
        ['installments.view', 'عرض الأقساط', 'installments', 'فتح قائمة الأقساط وتفاصيلها.'],
        ['installments.pay', 'تسديد قسط', 'installments', 'تسجيل دفعة على قسط.'],
        ['installments.discount', 'إضافة خصم', 'installments', 'إضافة خصم على قسط.'],
        ['installments.exemption', 'إضافة إعفاء', 'installments', 'إضافة إعفاء جزئي أو كلي.'],
        ['installments.reschedule', 'إعادة جدولة قسط', 'installments', 'تغيير تاريخ استحقاق القسط.'],
        ['installments.print', 'طباعة كشف قسط', 'installments', 'طباعة كشف/تفاصيل القسط.'],
        ['vouchers.manage', 'إدارة السندات بالكامل', 'vouchers', 'صلاحية إدارية تشمل كل السندات.'],
        ['vouchers.view', 'عرض السندات', 'vouchers', 'عرض قوائم السندات.'],
        ['vouchers.create', 'إنشاء سند', 'vouchers', 'إنشاء سند عام حسب نوع الصفحة.'],
        ['vouchers.cancel', 'إلغاء سند', 'vouchers', 'إلغاء سند غير مرتبط بمدفوعة.'],
        ['vouchers.print', 'طباعة سند', 'vouchers', 'عرض وطباعة السند.'],
        ['vouchers.payment.view', 'عرض سندات الصرف', 'vouchers', 'فتح صفحة سند صرف.'],
        ['vouchers.payment.create', 'إنشاء سند صرف', 'vouchers', 'تسجيل سند صرف جديد.'],
        ['vouchers.receipt.view', 'عرض سندات القبض', 'vouchers', 'فتح صفحة سند قبض.'],
        ['vouchers.receipt.create', 'إنشاء سند قبض', 'vouchers', 'تسجيل سند قبض جديد.'],
        ['vouchers.adjustment.view', 'عرض سندات التسوية', 'vouchers', 'فتح صفحة سند تسوية.'],
        ['vouchers.adjustment.create', 'إنشاء سند تسوية', 'vouchers', 'تسجيل سند تسوية جديد.'],
        ['vouchers.journal.view', 'عرض سندات القيد', 'vouchers', 'عرض قائمة سندات القيد وتفاصيلها وطباعتها. صلاحية مستقلة عن عرض السندات العامة.'],
        ['vouchers.journal.create', 'إنشاء سند قيد', 'vouchers', 'تسجيل سند قيد جديد.'],
        ['adjustments.approve', 'اعتماد التسويات', 'vouchers', 'اعتماد التسويات المالية.'],
        ['cashboxes.view', 'عرض الصناديق', 'cashboxes', 'عرض صناديق المدارس وحركاتها.'],
        ['cashboxes.manage', 'إدارة الصناديق', 'cashboxes', 'متابعة وتصحيح حركات صناديق المدارس.'],
        ['hr.view', 'عرض الموارد البشرية', 'hr', 'عرض سجل الكادر التدريسي والسائقين.'],
        ['hr.manage', 'إدارة الموظفين', 'hr', 'إضافة وتعديل بيانات موظفي الموارد البشرية.'],
        ['hr.payroll', 'احتساب الرواتب', 'hr', 'إنشاء وحفظ كشوف الرواتب الشهرية.'],
        ['hr.export', 'تصدير كشوف الرواتب', 'hr', 'تصدير كشوف البنك والمحاسب والرواتب إلى Excel.'],
        ['hr.attendance', 'كشف وإدارة البصمة', 'hr', 'عرض وتصدير كشف الحضور وإدارة أجهزة البصمة ومعالجة السجلات.'],
        ['reports.view', 'عرض التقارير', 'reports', 'فتح صفحة التقارير.'],
        ['reports.finance', 'رؤية التقارير المالية', 'reports', 'عرض التقارير المالية الحساسة.'],
        ['reports.account_statement', 'تقرير كشف حساب', 'reports', 'عرض كشف حساب الطالب.'],
        ['reports.installments', 'تقرير أقساط الطلاب', 'reports', 'عرض تقرير الأقساط.'],
        ['reports.movements', 'تقرير التحركات المالية', 'reports', 'عرض التحركات المالية.'],
        ['reports.payments', 'تقرير المدفوعات', 'reports', 'عرض تقرير المدفوعات.'],
        ['reports.late_students', 'كشف الطلاب المتأخرين', 'reports', 'عرض وتصدير كشف الطلاب المتأخرين والمستحقين للدفع.'],
        ['export', 'تصدير البيانات', 'reports', 'تصدير التقارير إلى ملفات.'],
        ['system.view', 'عرض إدارة النظام', 'system', 'فتح لوحة إدارة النظام.'],
        ['accounts.manage', 'إدارة الحسابات', 'system', 'إدارة شجرة الحسابات وأنواعها.'],
        ['schools.manage', 'إدارة المدارس والصفوف', 'system', 'إدارة المدارس والصفوف والقسط السنوي.'],
        ['users.manage', 'إدارة المستخدمين والصلاحيات', 'system', 'إنشاء المستخدمين وتخصيص الصلاحيات.'],
        ['settings.manage', 'إدارة الإعدادات', 'system', 'إدارة إعدادات النظام والنسخ الاحتياطي.'],
        ['create', 'إضافة عامة', 'general', 'صلاحية عامة قديمة للتوافق.'],
        ['edit', 'تعديل عام', 'general', 'صلاحية عامة قديمة للتوافق.'],
        ['delete', 'حذف منطقي عام', 'general', 'صلاحية عامة قديمة للتوافق.'],
        ['print', 'طباعة عامة', 'general', 'صلاحية عامة قديمة للتوافق.'],
    ];
}

function default_role_permission_slugs(string $roleSlug): array
{
    $all = array_column(core_permission_definitions(), 0);
    return match ($roleSlug) {
        'super_admin' => $all,
        'management' => array_values(array_diff($all, [])),
        'accountant' => [
            'dashboard.view',
            'students.view', 'students.financial', 'students.reservations', 'students.reservations.edit', 'students.reservations.cancel',
            'payments.manage', 'payments.view', 'payments.create', 'payments.edit', 'payments.cancel', 'payments.print', 'payments.export', 'payments.view_all', 'payments.approve_overpayment', 'payments.view_reports',
            'installments.manage', 'installments.view', 'installments.pay', 'installments.discount', 'installments.exemption', 'installments.reschedule', 'installments.print',
            'vouchers.manage', 'vouchers.view', 'vouchers.create', 'vouchers.cancel', 'vouchers.print', 'vouchers.payment.view', 'vouchers.payment.create', 'vouchers.receipt.view', 'vouchers.receipt.create', 'vouchers.adjustment.view', 'vouchers.adjustment.create', 'vouchers.journal.view', 'vouchers.journal.create', 'adjustments.approve',
            'cashboxes.view', 'cashboxes.manage',
            'reports.view', 'reports.finance', 'reports.account_statement', 'reports.installments', 'reports.movements', 'reports.payments', 'export',
            'accounts.manage',
            'create', 'edit', 'print',
        ],
        'cashier' => [
            'dashboard.view',
            'students.view',
            'payments.view', 'payments.create', 'payments.print', 'payments.view_all',
            'installments.view', 'installments.pay',
            'vouchers.view', 'vouchers.print', 'vouchers.receipt.view', 'vouchers.receipt.create',
            'cashboxes.view',
            'reports.view', 'reports.payments', 'payments.view_reports',
            'create', 'print',
        ],
        'registrar' => [
            'dashboard.view',
            'students.view', 'students.create', 'students.edit', 'students.import', 'students.reservations', 'students.reservations.edit', 'students.previous',
            'installments.view',
            'reports.view', 'reports.account_statement',
            'create', 'edit', 'print',
        ],
        'report_viewer' => [
            'dashboard.view',
            'students.view',
            'payments.view', 'payments.view_own', 'payments.print', 'payments.view_reports',
            'installments.view',
            'vouchers.view', 'vouchers.print',
            'cashboxes.view',
            'reports.view', 'reports.finance', 'reports.account_statement', 'reports.installments', 'reports.movements', 'reports.payments', 'export',
            'print',
        ],
        default => ['dashboard.view'],
    };
}

function database_table_exists(PDO $pdo, string $table): bool
{
    static $existing = [];
    $cacheKey = spl_object_id($pdo) . ':' . $table;
    if (isset($existing[$cacheKey])) {
        return true;
    }

    $exists = (int) fetch_value(
        $pdo,
        "SELECT COUNT(*)
         FROM INFORMATION_SCHEMA.TABLES
         WHERE TABLE_SCHEMA = DATABASE()
           AND TABLE_NAME = ?",
        [$table],
        0
    ) > 0;
    if ($exists) {
        $existing[$cacheKey] = true;
    }
    return $exists;
}

function database_column_exists(PDO $pdo, string $table, string $column): bool
{
    static $existing = [];
    $cacheKey = spl_object_id($pdo) . ':' . $table . ':' . $column;
    if (isset($existing[$cacheKey])) {
        return true;
    }

    $exists = (int) fetch_value(
        $pdo,
        "SELECT COUNT(*)
         FROM INFORMATION_SCHEMA.COLUMNS
         WHERE TABLE_SCHEMA = DATABASE()
           AND TABLE_NAME = ?
           AND COLUMN_NAME = ?",
        [$table, $column],
        0
    ) > 0;
    if ($exists) {
        $existing[$cacheKey] = true;
    }
    return $exists;
}

function database_index_exists(PDO $pdo, string $table, string $index): bool
{
    static $existing = [];
    $cacheKey = spl_object_id($pdo) . ':' . $table . ':' . $index;
    if (isset($existing[$cacheKey])) {
        return true;
    }

    $exists = (int) fetch_value(
        $pdo,
        "SELECT COUNT(*)
         FROM INFORMATION_SCHEMA.STATISTICS
         WHERE TABLE_SCHEMA = DATABASE()
           AND TABLE_NAME = ?
           AND INDEX_NAME = ?",
        [$table, $index],
        0
    ) > 0;
    if ($exists) {
        $existing[$cacheKey] = true;
    }
    return $exists;
}

function ensure_application_schema(PDO $pdo): void
{
    static $checked = false;
    if ($checked) {
        return;
    }
    $checked = true;

    // The application identity is locked to the colors sampled from the logo.
    if (database_table_exists($pdo, 'system_settings')) {
        $pdo->prepare(
            "UPDATE system_settings
             SET setting_value = CASE setting_key
                 WHEN 'primary_color' THEN '#118C44'
                 WHEN 'secondary_color' THEN '#FCDB06'
                 WHEN 'accent_color' THEN '#FCDB06'
                 ELSE setting_value
             END,
             updated_at = NOW()
             WHERE deleted_at IS NULL
               AND setting_key IN ('primary_color', 'secondary_color', 'accent_color')"
        )->execute();
    }

    if (database_table_exists($pdo, 'classes') && !database_column_exists($pdo, 'classes', 'installments_count')) {
        $pdo->exec("ALTER TABLE `classes` ADD COLUMN `installments_count` TINYINT UNSIGNED NOT NULL DEFAULT 3 AFTER `annual_fee`");
        $pdo->exec("UPDATE `classes` SET `installments_count` = 3 WHERE `installments_count` IS NULL OR `installments_count` = 0");
    }

    if (database_table_exists($pdo, 'seat_reservations')) {
        $reservationColumns = [
            'academic_year_id' => "ADD COLUMN `academic_year_id` BIGINT UNSIGNED NULL AFTER `requested_class_id`",
            'cancellation_reason' => "ADD COLUMN `cancellation_reason` VARCHAR(255) NULL AFTER `status`",
            'refund_amount' => "ADD COLUMN `refund_amount` DECIMAL(14,2) NOT NULL DEFAULT 0 AFTER `cancellation_reason`",
            'retained_amount' => "ADD COLUMN `retained_amount` DECIMAL(14,2) NOT NULL DEFAULT 0 AFTER `refund_amount`",
            'cancelled_at' => "ADD COLUMN `cancelled_at` DATETIME NULL AFTER `retained_amount`",
            'cancelled_by' => "ADD COLUMN `cancelled_by` BIGINT UNSIGNED NULL AFTER `cancelled_at`",
            'cancellation_voucher_id' => "ADD COLUMN `cancellation_voucher_id` BIGINT UNSIGNED NULL AFTER `cancelled_by`",
        ];
        foreach ($reservationColumns as $column => $definition) {
            if (!database_column_exists($pdo, 'seat_reservations', $column)) {
                $pdo->exec("ALTER TABLE `seat_reservations` {$definition}");
            }
        }

        if (database_column_exists($pdo, 'seat_reservations', 'academic_year_id')) {
            $pdo->exec(
                "UPDATE `seat_reservations`
                 INNER JOIN `students` ON students.id = seat_reservations.student_id
                 SET seat_reservations.academic_year_id = students.academic_year_id
                 WHERE seat_reservations.academic_year_id IS NULL"
            );
        }
    }

    if (database_table_exists($pdo, 'installments') && !database_column_exists($pdo, 'installments', 'seat_reservation_id')) {
        $pdo->exec("ALTER TABLE `installments` ADD COLUMN `seat_reservation_id` BIGINT UNSIGNED NULL AFTER `student_id`");
        $pdo->exec("ALTER TABLE `installments` ADD INDEX `idx_installments_reservation` (`seat_reservation_id`)");
    }

    $performanceIndexes = [
        ['students', 'idx_students_year_school_deleted', '`academic_year_id`, `school_id`, `deleted_at`, `id`'],
        ['installments', 'idx_installments_student_open_due', '`student_id`, `deleted_at`, `due_date`, `status`'],
        ['installments', 'idx_installments_year_due_open', '`academic_year_id`, `deleted_at`, `due_date`, `student_id`'],
        ['installments', 'idx_installments_due_open_student', '`deleted_at`, `due_date`, `student_id`, `status`'],
        ['payments', 'idx_payments_list_date', '`deleted_at`, `payment_date`, `id`'],
        ['payments', 'idx_payments_completed_active', '`payment_status`, `deleted_at`, `id`'],
        ['payment_allocations', 'idx_allocations_installment_active', '`installment_id`, `deleted_at`, `payment_id`, `allocated_amount`'],
        ['vouchers', 'idx_vouchers_related_status', '`related_module`, `related_id`, `status`, `deleted_at`'],
        ['vouchers', 'idx_vouchers_payment_status', '`payment_id`, `status`, `deleted_at`'],
        ['voucher_entries', 'idx_entries_account_active', '`account_id`, `deleted_at`, `voucher_id`'],
        ['financial_movements', 'idx_movements_account_active_date', '`account_id`, `deleted_at`, `movement_date`, `id`'],
        ['school_cashbox_movements', 'idx_cashbox_owner_active_date', '`created_by`, `deleted_at`, `movement_date`, `school_id`, `direction`, `cashbox_type`'],
        ['discounts', 'idx_discounts_installment_active', '`installment_id`, `status`, `deleted_at`'],
        ['exemptions', 'idx_exemptions_installment_active', '`installment_id`, `status`, `deleted_at`'],
    ];
    foreach ($performanceIndexes as [$table, $index, $columns]) {
        if (database_table_exists($pdo, $table) && !database_index_exists($pdo, $table, $index)) {
            try {
                $pdo->exec("ALTER TABLE `{$table}` ADD INDEX `{$index}` ({$columns})");
            } catch (Throwable $indexException) {
                // Missing ALTER permission must not take the school system offline.
                error_log("[performance-index:{$index}] " . $indexException->getMessage());
            }
        }
    }

    if (database_table_exists($pdo, 'payments') && !database_column_exists($pdo, 'payments', 'seat_reservation_id')) {
        $pdo->exec("ALTER TABLE `payments` ADD COLUMN `seat_reservation_id` BIGINT UNSIGNED NULL AFTER `student_id`");
        $pdo->exec("ALTER TABLE `payments` ADD INDEX `idx_payments_reservation` (`seat_reservation_id`)");
    }

    if (database_table_exists($pdo, 'discounts') && !database_column_exists($pdo, 'discounts', 'seat_reservation_id')) {
        $pdo->exec("ALTER TABLE `discounts` ADD COLUMN `seat_reservation_id` BIGINT UNSIGNED NULL AFTER `installment_id`");
        $pdo->exec("ALTER TABLE `discounts` ADD INDEX `idx_discounts_reservation` (`seat_reservation_id`)");
    }

    if (database_table_exists($pdo, 'discounts') && !database_column_exists($pdo, 'discounts', 'voucher_id')) {
        $pdo->exec("ALTER TABLE `discounts` ADD COLUMN `voucher_id` BIGINT UNSIGNED NULL AFTER `installment_id`");
        $pdo->exec("ALTER TABLE `discounts` ADD INDEX `idx_discounts_voucher` (`voucher_id`)");
    }

    if (database_table_exists($pdo, 'exemptions') && !database_column_exists($pdo, 'exemptions', 'voucher_id')) {
        $pdo->exec("ALTER TABLE `exemptions` ADD COLUMN `voucher_id` BIGINT UNSIGNED NULL AFTER `installment_id`");
        $pdo->exec("ALTER TABLE `exemptions` ADD INDEX `idx_exemptions_voucher` (`voucher_id`)");
    }

    if (database_table_exists($pdo, 'users') && !database_column_exists($pdo, 'users', 'assigned_school_id')) {
        $pdo->exec("ALTER TABLE `users` ADD COLUMN `assigned_school_id` BIGINT UNSIGNED NULL AFTER `role_id`");
        $pdo->exec("ALTER TABLE `users` ADD INDEX `idx_users_assigned_school` (`assigned_school_id`)");
    }

    if (database_table_exists($pdo, 'users') && !database_column_exists($pdo, 'users', 'last_seen_at')) {
        $pdo->exec("ALTER TABLE `users` ADD COLUMN `last_seen_at` DATETIME NULL AFTER `last_login_at`");
        $pdo->exec("ALTER TABLE `users` ADD INDEX `idx_users_last_seen` (`last_seen_at`)");
    }

    if (database_table_exists($pdo, 'users')) {
        foreach ([
            'is_developer' => "ADD COLUMN `is_developer` TINYINT(1) NOT NULL DEFAULT 0 AFTER `status`",
            'is_hidden' => "ADD COLUMN `is_hidden` TINYINT(1) NOT NULL DEFAULT 0 AFTER `is_developer`",
            'is_protected' => "ADD COLUMN `is_protected` TINYINT(1) NOT NULL DEFAULT 0 AFTER `is_hidden`",
        ] as $column => $definition) {
            if (!database_column_exists($pdo, 'users', $column)) {
                $pdo->exec("ALTER TABLE `users` {$definition}");
            }
        }
    }

    if (!database_table_exists($pdo, 'login_attempts')) {
        $pdo->exec(
            "CREATE TABLE `login_attempts` (
                `id` BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                `attempt_key` CHAR(64) NOT NULL,
                `attempts` SMALLINT UNSIGNED NOT NULL DEFAULT 0,
                `first_attempt_at` DATETIME NOT NULL,
                `last_attempt_at` DATETIME NOT NULL,
                `locked_until` DATETIME NULL,
                `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
                `updated_at` TIMESTAMP NULL DEFAULT NULL ON UPDATE CURRENT_TIMESTAMP,
                UNIQUE KEY `uq_login_attempts_key` (`attempt_key`),
                INDEX `idx_login_attempts_locked` (`locked_until`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
        );
    }

    if (database_table_exists($pdo, 'users') && !database_table_exists($pdo, 'user_cashboxes')) {
        $pdo->exec(
            "CREATE TABLE `user_cashboxes` (
                `id` BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                `user_id` BIGINT UNSIGNED NOT NULL,
                `cashbox_type` ENUM('cash','pos') NOT NULL DEFAULT 'cash',
                `name` VARCHAR(180) NOT NULL,
                `account_id` BIGINT UNSIGNED NULL,
                `status` ENUM('active','inactive') NOT NULL DEFAULT 'active',
                `created_by` BIGINT UNSIGNED NULL,
                `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
                `updated_at` TIMESTAMP NULL DEFAULT NULL ON UPDATE CURRENT_TIMESTAMP,
                `deleted_at` TIMESTAMP NULL DEFAULT NULL,
                CONSTRAINT `fk_user_cashboxes_user` FOREIGN KEY (`user_id`) REFERENCES `users`(`id`) ON DELETE CASCADE,
                CONSTRAINT `fk_user_cashboxes_creator` FOREIGN KEY (`created_by`) REFERENCES `users`(`id`) ON DELETE SET NULL,
                UNIQUE KEY `uq_user_cashboxes_user_type` (`user_id`, `cashbox_type`),
                INDEX `idx_user_cashboxes_status` (`status`),
                INDEX `idx_user_cashboxes_account` (`account_id`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
        );
    }

    if (database_table_exists($pdo, 'user_cashboxes')) {
        if (!database_column_exists($pdo, 'user_cashboxes', 'account_id')) {
            $pdo->exec("ALTER TABLE `user_cashboxes` ADD COLUMN `account_id` BIGINT UNSIGNED NULL AFTER `name`");
            $pdo->exec("ALTER TABLE `user_cashboxes` ADD INDEX `idx_user_cashboxes_account` (`account_id`)");
        }
        $pdo->exec(
            "INSERT IGNORE INTO user_cashboxes (user_id, cashbox_type, name, status, created_by, created_at)
             SELECT users.id, 'cash', CONCAT('صندوق النقد - ', users.name), 'active', users.id, NOW()
             FROM users
             WHERE users.deleted_at IS NULL AND users.is_hidden = 0"
        );
        $pdo->exec(
            "INSERT IGNORE INTO user_cashboxes (user_id, cashbox_type, name, status, created_by, created_at)
             SELECT users.id, 'pos', CONCAT('صندوق POS - ', users.name), 'active', users.id, NOW()
             FROM users
             WHERE users.deleted_at IS NULL AND users.is_hidden = 0"
        );
    }

    if (database_table_exists($pdo, 'users') && database_table_exists($pdo, 'schools') && !database_table_exists($pdo, 'user_school_assignments')) {
        $pdo->exec(
            "CREATE TABLE `user_school_assignments` (
                `id` BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                `user_id` BIGINT UNSIGNED NOT NULL,
                `school_id` BIGINT UNSIGNED NOT NULL,
                `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
                `updated_at` TIMESTAMP NULL DEFAULT NULL ON UPDATE CURRENT_TIMESTAMP,
                CONSTRAINT `fk_user_school_assignments_user` FOREIGN KEY (`user_id`) REFERENCES `users`(`id`) ON DELETE CASCADE,
                CONSTRAINT `fk_user_school_assignments_school` FOREIGN KEY (`school_id`) REFERENCES `schools`(`id`) ON DELETE CASCADE,
                UNIQUE KEY `uq_user_school_assignments_user_school` (`user_id`, `school_id`),
                INDEX `idx_user_school_assignments_user` (`user_id`),
                INDEX `idx_user_school_assignments_school` (`school_id`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
        );
    }

    if (database_table_exists($pdo, 'user_school_assignments')) {
        if (!database_index_exists($pdo, 'user_school_assignments', 'idx_user_school_assignments_school')) {
            $pdo->exec("ALTER TABLE `user_school_assignments` ADD INDEX `idx_user_school_assignments_school` (`school_id`)");
        }
        if (database_index_exists($pdo, 'user_school_assignments', 'uq_user_school_assignments_school')) {
            $pdo->exec("ALTER TABLE `user_school_assignments` DROP INDEX `uq_user_school_assignments_school`");
        }
    }

    if (
        database_table_exists($pdo, 'students')
        && database_table_exists($pdo, 'academic_years')
        && database_table_exists($pdo, 'schools')
        && database_table_exists($pdo, 'education_stages')
        && database_table_exists($pdo, 'classes')
        && database_table_exists($pdo, 'users')
        && !database_table_exists($pdo, 'student_academic_records')
    ) {
        $pdo->exec(
            "CREATE TABLE `student_academic_records` (
                `id` BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                `student_id` BIGINT UNSIGNED NOT NULL,
                `academic_year_id` BIGINT UNSIGNED NOT NULL,
                `school_id` BIGINT UNSIGNED NOT NULL,
                `stage_id` BIGINT UNSIGNED NOT NULL,
                `class_id` BIGINT UNSIGNED NOT NULL,
                `result` VARCHAR(20) NOT NULL DEFAULT 'active',
                `promoted_to_academic_year_id` BIGINT UNSIGNED NULL,
                `promoted_to_class_id` BIGINT UNSIGNED NULL,
                `promoted_at` DATETIME NULL,
                `created_by` BIGINT UNSIGNED NULL,
                `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
                `updated_at` TIMESTAMP NULL DEFAULT NULL ON UPDATE CURRENT_TIMESTAMP,
                `deleted_at` TIMESTAMP NULL DEFAULT NULL,
                CONSTRAINT `fk_student_record_student` FOREIGN KEY (`student_id`) REFERENCES `students`(`id`) ON DELETE CASCADE,
                CONSTRAINT `fk_student_record_year` FOREIGN KEY (`academic_year_id`) REFERENCES `academic_years`(`id`),
                CONSTRAINT `fk_student_record_school` FOREIGN KEY (`school_id`) REFERENCES `schools`(`id`),
                CONSTRAINT `fk_student_record_stage` FOREIGN KEY (`stage_id`) REFERENCES `education_stages`(`id`),
                CONSTRAINT `fk_student_record_class` FOREIGN KEY (`class_id`) REFERENCES `classes`(`id`),
                CONSTRAINT `fk_student_record_target_year` FOREIGN KEY (`promoted_to_academic_year_id`) REFERENCES `academic_years`(`id`) ON DELETE SET NULL,
                CONSTRAINT `fk_student_record_target_class` FOREIGN KEY (`promoted_to_class_id`) REFERENCES `classes`(`id`) ON DELETE SET NULL,
                CONSTRAINT `fk_student_record_user` FOREIGN KEY (`created_by`) REFERENCES `users`(`id`) ON DELETE SET NULL,
                UNIQUE KEY `uq_student_record_year` (`student_id`, `academic_year_id`),
                INDEX `idx_student_record_year` (`academic_year_id`),
                INDEX `idx_student_record_result` (`result`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
        );
    }

    if (database_table_exists($pdo, 'student_academic_records')) {
        $pdo->exec(
            "INSERT IGNORE INTO student_academic_records
             (student_id, academic_year_id, school_id, stage_id, class_id, result, created_by, created_at)
             SELECT students.id, students.academic_year_id, classes.school_id, classes.stage_id, students.class_id,
                    CASE WHEN students.status = 'graduated' THEN 'graduated' ELSE 'active' END,
                    students.created_by, COALESCE(students.created_at, NOW())
             FROM students
             INNER JOIN classes ON classes.id = students.class_id
             WHERE students.deleted_at IS NULL"
        );
    }

    if (database_table_exists($pdo, 'vouchers') && !database_column_exists($pdo, 'vouchers', 'school_id')) {
        $pdo->exec("ALTER TABLE `vouchers` ADD COLUMN `school_id` BIGINT UNSIGNED NULL AFTER `payment_id`");
        $pdo->exec("ALTER TABLE `vouchers` ADD INDEX `idx_vouchers_school` (`school_id`)");
    }

    if (database_table_exists($pdo, 'schools') && !database_table_exists($pdo, 'school_cashbox_movements')) {
        $pdo->exec(
            "CREATE TABLE `school_cashbox_movements` (
                `id` BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                `school_id` BIGINT UNSIGNED NOT NULL,
                `movement_date` DATE NOT NULL,
                `direction` ENUM('in','out') NOT NULL,
                `cashbox_type` ENUM('cash','pos') NOT NULL DEFAULT 'cash',
                `amount` DECIMAL(14,2) NOT NULL DEFAULT 0,
                `source_type` VARCHAR(80) NOT NULL,
                `source_id` BIGINT UNSIGNED NOT NULL,
                `payment_id` BIGINT UNSIGNED NULL,
                `voucher_id` BIGINT UNSIGNED NULL,
                `student_id` BIGINT UNSIGNED NULL,
                `description` VARCHAR(255) NULL,
                `created_by` BIGINT UNSIGNED NULL,
                `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
                `updated_at` TIMESTAMP NULL DEFAULT NULL ON UPDATE CURRENT_TIMESTAMP,
                `deleted_at` TIMESTAMP NULL DEFAULT NULL,
                CONSTRAINT `fk_school_cashbox_school` FOREIGN KEY (`school_id`) REFERENCES `schools`(`id`) ON DELETE CASCADE,
                CONSTRAINT `fk_school_cashbox_payment` FOREIGN KEY (`payment_id`) REFERENCES `payments`(`id`) ON DELETE SET NULL,
                CONSTRAINT `fk_school_cashbox_voucher` FOREIGN KEY (`voucher_id`) REFERENCES `vouchers`(`id`) ON DELETE SET NULL,
                CONSTRAINT `fk_school_cashbox_student` FOREIGN KEY (`student_id`) REFERENCES `students`(`id`) ON DELETE SET NULL,
                CONSTRAINT `fk_school_cashbox_user` FOREIGN KEY (`created_by`) REFERENCES `users`(`id`) ON DELETE SET NULL,
                INDEX `idx_school_cashbox_school_date` (`school_id`, `movement_date`),
                INDEX `idx_school_cashbox_type_date` (`school_id`, `cashbox_type`, `movement_date`),
                INDEX `idx_school_cashbox_source` (`source_type`, `source_id`),
                INDEX `idx_school_cashbox_direction` (`direction`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
        );
    }

    if (database_table_exists($pdo, 'school_cashbox_movements') && !database_column_exists($pdo, 'school_cashbox_movements', 'cashbox_type')) {
        $pdo->exec("ALTER TABLE `school_cashbox_movements` ADD COLUMN `cashbox_type` ENUM('cash','pos') NOT NULL DEFAULT 'cash' AFTER `direction`");
        $pdo->exec("ALTER TABLE `school_cashbox_movements` ADD INDEX `idx_school_cashbox_type_date` (`school_id`, `cashbox_type`, `movement_date`)");
    }

    if (database_table_exists($pdo, 'users') && database_table_exists($pdo, 'permissions') && !database_table_exists($pdo, 'user_permissions')) {
        $pdo->exec(
            "CREATE TABLE `user_permissions` (
                `user_id` BIGINT UNSIGNED NOT NULL,
                `permission_id` BIGINT UNSIGNED NOT NULL,
                `allowed` TINYINT(1) NOT NULL DEFAULT 1,
                `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
                `updated_at` TIMESTAMP NULL DEFAULT NULL ON UPDATE CURRENT_TIMESTAMP,
                PRIMARY KEY (`user_id`, `permission_id`),
                CONSTRAINT `fk_user_permissions_user` FOREIGN KEY (`user_id`) REFERENCES `users`(`id`) ON DELETE CASCADE,
                CONSTRAINT `fk_user_permissions_permission` FOREIGN KEY (`permission_id`) REFERENCES `permissions`(`id`) ON DELETE CASCADE,
                INDEX `idx_user_permissions_allowed` (`allowed`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
        );
    }

    if (database_table_exists($pdo, 'permissions')) {
        $statement = $pdo->prepare(
            "INSERT IGNORE INTO permissions (slug, name, module, description, created_at)
             VALUES (?, ?, ?, ?, NOW())"
        );
        foreach (core_permission_definitions() as [$slug, $name, $module, $description]) {
            $statement->execute([$slug, $name, $module, $description]);
        }

        $pdo->prepare(
            "UPDATE permissions
             SET name = ?, description = ?, updated_at = NOW()
             WHERE slug = ?"
        )->execute([
            'ترحيل الطلاب ونتائجهم',
            'اعتماد نتائج الطلاب وترحيل المؤهلين للسنة التالية.',
            'students.previous',
        ]);
        $pdo->prepare(
            "UPDATE permissions SET name=?, description=?, updated_at=NOW() WHERE slug=?"
        )->execute([
            'كشف وإدارة البصمة',
            'عرض وتصدير كشف الحضور وإدارة أجهزة البصمة ومعالجة السجلات.',
            'hr.attendance',
        ]);
    }

    if (database_table_exists($pdo, 'roles') && database_table_exists($pdo, 'permissions') && database_table_exists($pdo, 'role_permissions')) {
        $shouldSeedRolePermissions = true;
        if (database_table_exists($pdo, 'system_settings')) {
            $shouldSeedRolePermissions = fetch_value($pdo, "SELECT setting_value FROM system_settings WHERE setting_key = 'permissions_seeded_v2' LIMIT 1", [], '') !== '1';
        }

        if ($shouldSeedRolePermissions) {
            $roles = fetch_all($pdo, "SELECT id, slug FROM roles WHERE deleted_at IS NULL");
            $permissionIds = fetch_all($pdo, "SELECT id, slug FROM permissions WHERE deleted_at IS NULL");
            $idsBySlug = [];
            foreach ($permissionIds as $permission) {
                $idsBySlug[(string) $permission['slug']] = (int) $permission['id'];
            }
            $insert = $pdo->prepare("INSERT IGNORE INTO role_permissions (role_id, permission_id, created_at) VALUES (?, ?, NOW())");
            foreach ($roles as $role) {
                foreach (default_role_permission_slugs((string) $role['slug']) as $slug) {
                    if (isset($idsBySlug[$slug])) {
                        $insert->execute([(int) $role['id'], $idsBySlug[$slug]]);
                    }
                }
            }

            if (database_table_exists($pdo, 'system_settings')) {
                $pdo->prepare(
                    "INSERT INTO system_settings (setting_key, setting_value, setting_type, group_name, created_at)
                     VALUES ('permissions_seeded_v2', '1', 'boolean', 'system', NOW())
                     ON DUPLICATE KEY UPDATE setting_value = '1', updated_at = NOW()"
                )->execute();
            }
        }

        $pdo->exec(
            "INSERT IGNORE INTO role_permissions (role_id, permission_id)
             SELECT roles.id, permissions.id
             FROM roles
             INNER JOIN permissions ON permissions.slug IN (
                 'cashboxes.view', 'cashboxes.manage', 'students.reservations', 'students.reservations.edit', 'students.reservations.cancel'
             )
             WHERE roles.slug IN ('super_admin', 'management', 'accountant')"
        );
        $pdo->exec(
            "INSERT IGNORE INTO role_permissions (role_id, permission_id)
             SELECT roles.id, permissions.id
             FROM roles
             INNER JOIN permissions ON permissions.slug = 'students.reservations.edit'
             WHERE roles.slug = 'registrar'"
        );
        $pdo->exec(
            "INSERT IGNORE INTO role_permissions (role_id, permission_id)
             SELECT roles.id, permissions.id
             FROM roles
             INNER JOIN permissions ON permissions.slug = 'cashboxes.view'
             WHERE roles.slug IN ('cashier', 'report_viewer')"
        );
        $pdo->exec(
            "INSERT IGNORE INTO role_permissions (role_id, permission_id)
             SELECT roles.id, permissions.id
             FROM roles
             INNER JOIN permissions ON permissions.slug IN ('hr.view', 'hr.manage', 'hr.payroll', 'hr.export', 'hr.attendance')
             WHERE roles.slug IN ('super_admin', 'management')"
        );
    }

    if (
        database_table_exists($pdo, 'accounts')
        && database_table_exists($pdo, 'academic_years')
        && database_table_exists($pdo, 'system_settings')
    ) {
        $receivablesReady = fetch_value(
            $pdo,
            "SELECT setting_value FROM system_settings WHERE setting_key = 'academic_year_receivables_ready_v1' LIMIT 1",
            [],
            ''
        ) === '1';
        if (!$receivablesReady) {
            $years = fetch_all($pdo, 'SELECT id FROM academic_years WHERE deleted_at IS NULL');
            foreach ($years as $year) {
                student_receivables_account_id((int) $year['id'], $pdo);
            }
            $pdo->prepare(
                "INSERT INTO system_settings (setting_key, setting_value, setting_type, group_name, created_at)
                 VALUES ('academic_year_receivables_ready_v1', '1', 'boolean', 'accounting', NOW())
                 ON DUPLICATE KEY UPDATE setting_value = '1', updated_at = NOW()"
            )->execute();
        }
    }

    if (
        database_table_exists($pdo, 'vouchers')
        && database_table_exists($pdo, 'voucher_entries')
        && database_table_exists($pdo, 'financial_movements')
        && database_table_exists($pdo, 'system_settings')
    ) {
        $shouldBackfillVoucherMovements = fetch_value($pdo, "SELECT setting_value FROM system_settings WHERE setting_key = 'voucher_movements_backfilled_v1' LIMIT 1", [], '') !== '1';
        if ($shouldBackfillVoucherMovements) {
            $pdo->exec(
                "INSERT INTO financial_movements
                (movement_date, type, reference_type, reference_id, student_id, account_id, debit, credit, description, created_by, created_at)
                SELECT vouchers.voucher_date,
                       vouchers.type,
                       'vouchers',
                       vouchers.id,
                       vouchers.student_id,
                       voucher_entries.account_id,
                       voucher_entries.debit,
                       voucher_entries.credit,
                       COALESCE(voucher_entries.statement, voucher_entries.description, vouchers.statement, vouchers.description),
                       vouchers.organized_by,
                       COALESCE(voucher_entries.created_at, vouchers.created_at, NOW())
                FROM vouchers
                INNER JOIN voucher_entries ON voucher_entries.voucher_id = vouchers.id
                WHERE vouchers.deleted_at IS NULL
                  AND voucher_entries.deleted_at IS NULL
                  AND vouchers.payment_id IS NULL
                  AND COALESCE(vouchers.related_module, '') <> 'payments'
                  AND NOT EXISTS (
                    SELECT 1
                    FROM financial_movements existing
                    WHERE existing.deleted_at IS NULL
                      AND existing.reference_type = 'vouchers'
                      AND existing.reference_id = vouchers.id
                      AND existing.account_id <=> voucher_entries.account_id
                      AND ABS(existing.debit - voucher_entries.debit) < 0.001
                      AND ABS(existing.credit - voucher_entries.credit) < 0.001
                  )"
            );
            $pdo->prepare(
                "INSERT INTO system_settings (setting_key, setting_value, setting_type, group_name, created_at)
                 VALUES ('voucher_movements_backfilled_v1', '1', 'boolean', 'system', NOW())
                 ON DUPLICATE KEY UPDATE setting_value = '1', updated_at = NOW()"
            )->execute();
        }
    }

    if (
        database_table_exists($pdo, 'payments')
        && database_table_exists($pdo, 'accounts')
        && database_table_exists($pdo, 'financial_movements')
        && database_table_exists($pdo, 'system_settings')
    ) {
        $shouldBackfillPaymentMovements = fetch_value($pdo, "SELECT setting_value FROM system_settings WHERE setting_key = 'payment_movements_backfilled_v1' LIMIT 1", [], '') !== '1';
        if ($shouldBackfillPaymentMovements) {
            $pdo->exec(
                "INSERT INTO financial_movements
                (movement_date, type, reference_type, reference_id, student_id, account_id, debit, credit, description, created_by, created_at)
                SELECT payments.payment_date,
                       'student_payment',
                       'payments',
                       payments.id,
                       payments.student_id,
                       debit_account.id,
                       payments.total_amount,
                       0,
                       'تحصيل مدفوعة طالب',
                       payments.received_by_user_id,
                       COALESCE(payments.created_at, NOW())
                FROM payments
                INNER JOIN accounts debit_account ON debit_account.code = CASE WHEN payments.payment_method = 'bank_transfer' THEN '1010' ELSE '1000' END
                WHERE payments.deleted_at IS NULL
                  AND payments.payment_status = 'completed'
                  AND NOT EXISTS (
                    SELECT 1
                    FROM financial_movements existing
                    WHERE existing.deleted_at IS NULL
                      AND existing.reference_type = 'payments'
                      AND existing.reference_id = payments.id
                      AND existing.account_id = debit_account.id
                      AND existing.debit > 0
                  )"
            );
            $pdo->exec(
                "INSERT INTO financial_movements
                (movement_date, type, reference_type, reference_id, student_id, account_id, debit, credit, description, created_by, created_at)
                SELECT payments.payment_date,
                       'student_payment',
                       'payments',
                       payments.id,
                       payments.student_id,
                       receivable_account.id,
                       0,
                       payments.total_amount,
                       'تخفيض ذمم الطلاب',
                       payments.received_by_user_id,
                       COALESCE(payments.created_at, NOW())
                FROM payments
                INNER JOIN accounts receivable_account ON receivable_account.code = '1200'
                WHERE payments.deleted_at IS NULL
                  AND payments.payment_status = 'completed'
                  AND NOT EXISTS (
                    SELECT 1
                    FROM financial_movements existing
                    WHERE existing.deleted_at IS NULL
                      AND existing.reference_type = 'payments'
                      AND existing.reference_id = payments.id
                      AND existing.account_id = receivable_account.id
                      AND existing.credit > 0
                  )"
            );
            $pdo->prepare(
                "INSERT INTO system_settings (setting_key, setting_value, setting_type, group_name, created_at)
                 VALUES ('payment_movements_backfilled_v1', '1', 'boolean', 'system', NOW())
                 ON DUPLICATE KEY UPDATE setting_value = '1', updated_at = NOW()"
            )->execute();
        }
    }

    if (
        database_table_exists($pdo, 'school_cashbox_movements')
        && database_table_exists($pdo, 'payments')
        && database_table_exists($pdo, 'students')
        && database_table_exists($pdo, 'vouchers')
        && database_table_exists($pdo, 'voucher_entries')
        && database_table_exists($pdo, 'accounts')
        && database_table_exists($pdo, 'system_settings')
    ) {
        $shouldBackfillSchoolCashboxes = fetch_value($pdo, "SELECT setting_value FROM system_settings WHERE setting_key = 'school_cashboxes_backfilled_v1' LIMIT 1", [], '') !== '1';
        if ($shouldBackfillSchoolCashboxes) {
            $pdo->exec(
                "INSERT INTO school_cashbox_movements
                (school_id, movement_date, direction, cashbox_type, amount, source_type, source_id, payment_id, voucher_id,
                 student_id, description, created_by, created_at)
                SELECT students.school_id,
                       payments.payment_date,
                       'in',
                       'cash',
                       payments.total_amount,
                       'payment',
                       payments.id,
                       payments.id,
                       payments.voucher_id,
                       payments.student_id,
                       CONCAT('قبض مدفوعة طالب ', payments.payment_code),
                       payments.received_by_user_id,
                       COALESCE(payments.created_at, NOW())
                FROM payments
                INNER JOIN students ON students.id = payments.student_id
                WHERE payments.deleted_at IS NULL
                  AND students.deleted_at IS NULL
                  AND payments.payment_status = 'completed'
                  AND payments.payment_method = 'cash'
                  AND NOT EXISTS (
                    SELECT 1
                    FROM school_cashbox_movements existing
                    WHERE existing.deleted_at IS NULL
                      AND existing.source_type = 'payment'
                      AND existing.source_id = payments.id
                  )"
            );

            $pdo->exec(
                "INSERT INTO school_cashbox_movements
                (school_id, movement_date, direction, cashbox_type, amount, source_type, source_id, payment_id, voucher_id,
                 student_id, description, created_by, created_at)
                SELECT COALESCE(vouchers.school_id, students.school_id),
                       vouchers.voucher_date,
                       CASE WHEN voucher_entries.debit > voucher_entries.credit THEN 'in' ELSE 'out' END,
                       'cash',
                       ABS(voucher_entries.debit - voucher_entries.credit),
                       'voucher',
                       vouchers.id,
                       vouchers.payment_id,
                       vouchers.id,
                       vouchers.student_id,
                       COALESCE(voucher_entries.statement, voucher_entries.description, vouchers.statement, vouchers.description),
                       vouchers.organized_by,
                       COALESCE(voucher_entries.created_at, vouchers.created_at, NOW())
                FROM vouchers
                INNER JOIN voucher_entries ON voucher_entries.voucher_id = vouchers.id
                INNER JOIN accounts ON accounts.id = voucher_entries.account_id AND accounts.code = '1000'
                LEFT JOIN students ON students.id = vouchers.student_id
                WHERE vouchers.deleted_at IS NULL
                  AND voucher_entries.deleted_at IS NULL
                  AND COALESCE(vouchers.status, 'posted') = 'posted'
                  AND ABS(voucher_entries.debit - voucher_entries.credit) > 0.001
                  AND COALESCE(vouchers.school_id, students.school_id) IS NOT NULL
                  AND NOT (
                    vouchers.type = 'receipt'
                    AND vouchers.payment_id IS NOT NULL
                    AND COALESCE(vouchers.related_module, '') = 'payments'
                  )
                  AND NOT EXISTS (
                    SELECT 1
                    FROM school_cashbox_movements existing
                    WHERE existing.deleted_at IS NULL
                      AND existing.source_type = 'voucher'
                      AND existing.source_id = vouchers.id
                      AND existing.direction = CASE WHEN voucher_entries.debit > voucher_entries.credit THEN 'in' ELSE 'out' END
                      AND ABS(existing.amount - ABS(voucher_entries.debit - voucher_entries.credit)) < 0.001
                  )"
            );

            $pdo->prepare(
                "INSERT INTO system_settings (setting_key, setting_value, setting_type, group_name, created_at)
                 VALUES ('school_cashboxes_backfilled_v1', '1', 'boolean', 'system', NOW())
                 ON DUPLICATE KEY UPDATE setting_value = '1', updated_at = NOW()"
            )->execute();
        }

        $shouldBackfillPosCashboxes = fetch_value($pdo, "SELECT setting_value FROM system_settings WHERE setting_key = 'school_cashboxes_pos_backfilled_v1' LIMIT 1", [], '') !== '1';
        if ($shouldBackfillPosCashboxes) {
            $pdo->exec(
                "UPDATE school_cashbox_movements
                 INNER JOIN payments ON payments.id = school_cashbox_movements.payment_id
                 SET school_cashbox_movements.cashbox_type = 'pos',
                     school_cashbox_movements.updated_at = NOW()
                 WHERE school_cashbox_movements.deleted_at IS NULL
                   AND payments.deleted_at IS NULL
                   AND payments.payment_method IN ('bank_transfer', 'card')"
            );

            $pdo->exec(
                "INSERT INTO school_cashbox_movements
                (school_id, movement_date, direction, cashbox_type, amount, source_type, source_id, payment_id, voucher_id,
                 student_id, description, created_by, created_at)
                SELECT students.school_id,
                       payments.payment_date,
                       'in',
                       'pos',
                       payments.total_amount,
                       'payment',
                       payments.id,
                       payments.id,
                       payments.voucher_id,
                       payments.student_id,
                       CONCAT('قبض مدفوعة طالب ', payments.payment_code, ' - POS / دفع إلكتروني'),
                       payments.received_by_user_id,
                       COALESCE(payments.created_at, NOW())
                FROM payments
                INNER JOIN students ON students.id = payments.student_id
                WHERE payments.deleted_at IS NULL
                  AND students.deleted_at IS NULL
                  AND payments.payment_status = 'completed'
                  AND payments.payment_method IN ('bank_transfer', 'card')
                  AND NOT EXISTS (
                    SELECT 1
                    FROM school_cashbox_movements existing
                    WHERE existing.deleted_at IS NULL
                      AND existing.source_type = 'payment'
                      AND existing.source_id = payments.id
                  )"
            );

            $pdo->prepare(
                "INSERT INTO system_settings (setting_key, setting_value, setting_type, group_name, created_at)
                 VALUES ('school_cashboxes_pos_backfilled_v1', '1', 'boolean', 'system', NOW())
                 ON DUPLICATE KEY UPDATE setting_value = '1', updated_at = NOW()"
            )->execute();
        }
    }
}

function current_academic_year(PDO $pdo): ?array
{
    $configuredYearId = (int) fetch_value(
        $pdo,
        "SELECT setting_value FROM system_settings WHERE setting_key = 'current_academic_year_id' AND deleted_at IS NULL LIMIT 1",
        [],
        0
    );
    if ($configuredYearId > 0) {
        $configuredYear = fetch_one(
            $pdo,
            "SELECT * FROM academic_years WHERE id = ? AND status = 'active' AND deleted_at IS NULL LIMIT 1",
            [$configuredYearId]
        );
        if ($configuredYear) {
            return $configuredYear;
        }
    }

    return fetch_one($pdo, "SELECT * FROM academic_years WHERE is_current = 1 AND status = 'active' AND deleted_at IS NULL ORDER BY start_date DESC LIMIT 1");
}

function next_serial(PDO $pdo, string $table, string $column, string $prefix): string
{
    $year = date('Y');
    $like = $prefix . '-' . $year . '-%';
    $sql = "SELECT {$column} FROM {$table} WHERE {$column} LIKE ? ORDER BY id DESC LIMIT 1";
    $last = fetch_value($pdo, $sql, [$like], null);
    $number = 1;

    if ($last && preg_match('/(\d+)$/', (string) $last, $matches)) {
        $number = ((int) $matches[1]) + 1;
    }

    return sprintf('%s-%s-%05d', $prefix, $year, $number);
}

function log_audit(
    PDO $pdo,
    string $action,
    string $table,
    int|string|null $recordId,
    ?array $old = null,
    ?array $new = null,
    ?string $module = null
): void
{
    $userId = $_SESSION['user_id'] ?? null;
    $module ??= function_exists('audit_module_for_table')
        ? audit_module_for_table($table)
        : null;
    $commonValues = [
        $userId,
        $action,
        $table,
        $recordId,
        $old ? json_encode($old, JSON_UNESCAPED_UNICODE) : null,
        $new ? json_encode($new, JSON_UNESCAPED_UNICODE) : null,
        $_SERVER['REMOTE_ADDR'] ?? null,
        substr($_SERVER['HTTP_USER_AGENT'] ?? '', 0, 255),
    ];

    try {
        $statement = $pdo->prepare(
            "INSERT INTO audit_logs (user_id, action, module, table_name, record_id, old_values, new_values, ip_address, user_agent, created_at)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, NOW())"
        );
        $valuesWithModule = $commonValues;
        array_splice($valuesWithModule, 2, 0, [$module]);
        $statement->execute($valuesWithModule);
    } catch (PDOException $exception) {
        if (!str_contains(strtolower($exception->getMessage()), 'module')) {
            throw $exception;
        }

        $statement = $pdo->prepare(
            "INSERT INTO audit_logs (user_id, action, table_name, record_id, old_values, new_values, ip_address, user_agent, created_at)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, NOW())"
        );
        $statement->execute($commonValues);
    }
}

function arabic_triplet_to_words(int $number): string
{
    $number = max(0, min(999, $number));
    $ones = [
        1 => 'واحد',
        2 => 'اثنان',
        3 => 'ثلاثة',
        4 => 'أربعة',
        5 => 'خمسة',
        6 => 'ستة',
        7 => 'سبعة',
        8 => 'ثمانية',
        9 => 'تسعة',
        10 => 'عشرة',
        11 => 'أحد عشر',
        12 => 'اثنا عشر',
        13 => 'ثلاثة عشر',
        14 => 'أربعة عشر',
        15 => 'خمسة عشر',
        16 => 'ستة عشر',
        17 => 'سبعة عشر',
        18 => 'ثمانية عشر',
        19 => 'تسعة عشر',
    ];
    $tens = [
        20 => 'عشرون',
        30 => 'ثلاثون',
        40 => 'أربعون',
        50 => 'خمسون',
        60 => 'ستون',
        70 => 'سبعون',
        80 => 'ثمانون',
        90 => 'تسعون',
    ];
    $hundreds = [
        1 => 'مئة',
        2 => 'مئتان',
        3 => 'ثلاثمئة',
        4 => 'أربعمئة',
        5 => 'خمسمئة',
        6 => 'ستمئة',
        7 => 'سبعمئة',
        8 => 'ثمانمئة',
        9 => 'تسعمئة',
    ];

    if ($number === 0) {
        return '';
    }

    if ($number < 20) {
        return $ones[$number];
    }

    if ($number < 100) {
        $unit = $number % 10;
        $ten = $number - $unit;
        return $unit > 0 ? $ones[$unit] . ' و' . $tens[$ten] : $tens[$ten];
    }

    $hundred = intdiv($number, 100);
    $remainder = $number % 100;
    return $remainder > 0
        ? $hundreds[$hundred] . ' و' . arabic_triplet_to_words($remainder)
        : $hundreds[$hundred];
}

function arabic_scale_words(int $scaleIndex, int $group): string
{
    $scales = [
        1 => ['singular' => 'ألف', 'dual' => 'ألفان', 'plural' => 'آلاف'],
        2 => ['singular' => 'مليون', 'dual' => 'مليونان', 'plural' => 'ملايين'],
        3 => ['singular' => 'مليار', 'dual' => 'ملياران', 'plural' => 'مليارات'],
        4 => ['singular' => 'تريليون', 'dual' => 'تريليونان', 'plural' => 'تريليونات'],
    ];

    if (!isset($scales[$scaleIndex])) {
        return arabic_triplet_to_words($group);
    }

    if ($group === 1) {
        return $scales[$scaleIndex]['singular'];
    }

    if ($group === 2) {
        return $scales[$scaleIndex]['dual'];
    }

    $groupWords = arabic_triplet_to_words($group);
    if ($group === 200) {
        $groupWords = 'مئتا';
    }

    $scale = ($group >= 3 && $group <= 10)
        ? $scales[$scaleIndex]['plural']
        : $scales[$scaleIndex]['singular'];

    return $groupWords . ' ' . $scale;
}

function arabic_number_to_words(int $number): string
{
    if ($number === 0) {
        return 'صفر';
    }

    $isNegative = $number < 0;
    $number = abs($number);
    $parts = [];
    $scaleIndex = 0;

    while ($number > 0) {
        $group = $number % 1000;
        if ($group > 0) {
            $parts[] = $scaleIndex === 0
                ? arabic_triplet_to_words($group)
                : arabic_scale_words($scaleIndex, $group);
        }

        $number = intdiv($number, 1000);
        $scaleIndex++;
    }

    $words = implode(' و', array_reverse($parts));
    return $isNegative ? 'سالب ' . $words : $words;
}

function amount_to_ar_words(float|int|string $amount): string
{
    $number = (int) round(normalize_amount($amount));

    if ($number === 0) {
        return 'صفر دينار عراقي فقط لا غير';
    }

    if ($number === 1) {
        return 'دينار عراقي واحد فقط لا غير';
    }

    if ($number === 2) {
        return 'ديناران عراقيان فقط لا غير';
    }

    $currency = ($number >= 3 && $number <= 10) ? 'دنانير عراقية' : 'دينار عراقي';
    return arabic_number_to_words($number) . ' ' . $currency . ' فقط لا غير';
}

function safe_exception_message(Throwable $exception, string $fallback = 'حدث خطأ غير متوقع أثناء تنفيذ العملية.'): string
{
    error_log($exception->getMessage());
    if ($exception instanceof PDOException) {
        return $fallback;
    }

    return $exception->getMessage() ?: $fallback;
}
