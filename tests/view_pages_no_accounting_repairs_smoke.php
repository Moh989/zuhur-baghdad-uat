<?php
declare(strict_types=1);

$root = dirname(__DIR__);
$viewFiles = [
    'modules/vouchers/journal.php',
    'modules/vouchers/index.php',
    'modules/reports/trial_balance.php',
    'modules/reports/account_ledger.php',
    'modules/cashboxes/index.php',
    'modules/system/accounts.php',
    'modules/reports/installments_report.php',
    'modules/reports/installments_export.php',
];
$repairCalls = [
    'normalize_user_cashbox_accounting($pdo)',
    'normalize_student_settlement_accounting($pdo)',
];

foreach ($viewFiles as $relativePath) {
    $contents = (string) file_get_contents($root . '/' . $relativePath);
    foreach ($repairCalls as $repairCall) {
        if (str_contains($contents, $repairCall)) {
            throw new RuntimeException($relativePath . ' يشغل إصلاحاً محاسبياً أثناء العرض: ' . $repairCall);
        }
    }
}

$accounting = (string) file_get_contents($root . '/includes/functions/accounting_functions.php');
foreach (['function normalize_user_cashbox_accounting(', 'function normalize_student_settlement_accounting('] as $definition) {
    if (!str_contains($accounting, $definition)) {
        throw new RuntimeException('أداة الصيانة المحاسبية حذفت بدلاً من فصلها عن العرض: ' . $definition);
    }
}

$cashboxBalancesStart = strpos($accounting, 'function cashbox_user_balances(');
$cashboxBalancesEnd = strpos($accounting, 'function cashbox_main_accountant_can_view_all(', $cashboxBalancesStart ?: 0);
if ($cashboxBalancesStart === false || $cashboxBalancesEnd === false) {
    throw new RuntimeException('تعذر فحص مسار أرصدة الصناديق.');
}
$cashboxBalancesFunction = substr($accounting, $cashboxBalancesStart, $cashboxBalancesEnd - $cashboxBalancesStart);
if (str_contains($cashboxBalancesFunction, 'ensure_all_user_cashbox_accounts($pdo)')) {
    throw new RuntimeException('عرض أرصدة الصناديق ما زال ينشئ أو يحدث كل حسابات المستخدمين.');
}
if (!str_contains($cashboxBalancesFunction, 'cashbox_totals')) {
    throw new RuntimeException('أرصدة الصناديق لا تستخدم التجميع الموحد.');
}
if (!str_contains($accounting, 'function existing_user_cashbox_account_id(')) {
    throw new RuntimeException('مسار القراءة الخفيف لحساب صندوق المستخدم مفقود.');
}

fwrite(STDOUT, "PASS: normal page views do not run accounting repair jobs or rewrite cashbox accounts.\n");
