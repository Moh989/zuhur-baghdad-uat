<?php
declare(strict_types=1);

$root = dirname(__DIR__);
$ledger = (string) file_get_contents($root . '/modules/reports/account_ledger.php');
$cashboxes = (string) file_get_contents($root . '/modules/cashboxes/index.php');
$accounting = (string) file_get_contents($root . '/includes/functions/accounting_functions.php');

foreach ([
    '$ledgerPerPage = 50',
    '$ledgerTotalRows = (int) $periodSummary[\'movement_count\']',
    'LIMIT {$ledgerPerPage} OFFSET {$ledgerOffset}',
    'if (!$requestedLedgerExport)',
] as $feature) {
    if (!str_contains($ledger, $feature)) {
        throw new RuntimeException('كشف الحساب يفتقد حماية الأداء: ' . $feature);
    }
}
if (str_contains($ledger, 'data-table-pagination="accountLedgerTable"')) {
    throw new RuntimeException('كشف الحساب ما زال يحمل كل الحركات للترقيم داخل المتصفح.');
}

foreach ([
    '$cashboxPerPage = 50',
    'cashbox_statement_count($pdo, $_GET, $currentCashboxUser)',
    'cashbox_statement_rows($pdo, $_GET, $currentCashboxUser, $cashboxPerPage, $cashboxOffset)',
] as $feature) {
    if (!str_contains($cashboxes, $feature)) {
        throw new RuntimeException('كشف الصناديق يفتقد حماية الأداء: ' . $feature);
    }
}
if (str_contains($cashboxes, 'data-table-pagination="cashboxesTable"')) {
    throw new RuntimeException('كشف الصناديق ما زال يحمل كل الحركات للترقيم داخل المتصفح.');
}

foreach ([
    'function cashbox_statement_count(',
    'WHERE voucher_entries.voucher_id IN ({$placeholders})',
    'function existing_user_cashbox_account_id(',
] as $feature) {
    if (!str_contains($accounting, $feature)) {
        throw new RuntimeException('مسار قراءة الصناديق المحسن مفقود: ' . $feature);
    }
}
if (str_contains($accounting, 'voucher_account_sides') || str_contains($accounting, 'LIMIT 20000')) {
    throw new RuntimeException('كشف الصناديق ما زال يجمع كل قيود السندات أو يعتمد سقفاً ثابتاً للحركات.');
}

fwrite(STDOUT, "PASS: account ledger and cashbox statements use bounded server pages and scoped account-side queries.\n");
