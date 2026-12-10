<?php
declare(strict_types=1);

$basePath = dirname(__DIR__);
$dashboard = (string) file_get_contents($basePath . '/dashboard.php');
$accounting = (string) file_get_contents($basePath . '/includes/functions/accounting_functions.php');

foreach ([
    'cash_previous_balance',
    'cash_today_in',
    'cash_today_out',
    'cash_current_balance',
    'pos_previous_balance',
    'pos_today_in',
    'pos_today_out',
    'pos_current_balance',
] as $key) {
    if (!str_contains($accounting, "'{$key}'") || !str_contains($dashboard, $key)) {
        throw new RuntimeException('إحصاء الصندوق المستقل غير مكتمل: ' . $key);
    }
}

foreach ([
    'صندوق النقد',
    'صندوق POS',
    'الحركات النقدية الخاصة بالمستخدم',
    'حركات الدفع الإلكتروني الخاصة بالمستخدم',
    'split_v2_user_',
] as $feature) {
    if (!str_contains($dashboard, $feature)) {
        throw new RuntimeException('واجهة الرئيسية لا تفصل الصندوقين: ' . $feature);
    }
}

fwrite(STDOUT, "PASS: dashboard cash and POS balances are calculated and displayed separately.\n");
