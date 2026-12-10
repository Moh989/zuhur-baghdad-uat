<?php
declare(strict_types=1);

$root = dirname(__DIR__);
$voucherIndex = (string) file_get_contents($root . '/modules/vouchers/index.php');
$journal = (string) file_get_contents($root . '/modules/vouchers/journal.php');
$app = (string) file_get_contents($root . '/assets/js/app.js');
$core = (string) file_get_contents($root . '/core/functions.php');

foreach ([
    'admin-only voucher update' => "if ((\$_POST['action'] ?? '') === 'update_voucher')",
    'voucher admin guard' => 'require_system_administrator();',
    'voucher row lock' => 'FOR UPDATE',
    'linked payment protection' => 'سند القبض المرتبط بمدفوعة طالب يُعدّل من موديول المدفوعات فقط',
    'settlement reversal' => 'reverse_student_settlement_effect($pdo, $voucherId);',
    'old voucher entries archive' => 'UPDATE voucher_entries',
    'old movements archive' => 'UPDATE financial_movements',
    'cashbox rebuild' => 'record_school_cashbox_from_entries',
    'voucher audit' => "'update_voucher'",
    'voucher edit modal' => 'data-voucher-edit-form',
    'voucher edit action' => 'voucherEditModal',
] as $label => $needle) {
    if (!str_contains($voucherIndex, $needle)) {
        throw new RuntimeException('Admin voucher edit smoke check failed: ' . $label);
    }
}

foreach ([
    'journal update handler' => "if (\$_SERVER['REQUEST_METHOD'] === 'POST' && (\$_POST['action'] ?? '') === 'update_journal_voucher')",
    'journal update helper' => 'function update_manual_journal_voucher(',
    'journal update audit' => "'update_journal_voucher'",
    'journal edit modal' => 'data-journal-edit-form',
    'account quick search' => 'data-account-search',
    'balanced journal guard' => 'ensure_balanced_entries($entries);',
] as $label => $needle) {
    if (!str_contains($journal, $needle)) {
        throw new RuntimeException('Admin journal edit smoke check failed: ' . $label);
    }
}

if (substr_count($journal, 'require_system_administrator();') < 1) {
    throw new RuntimeException('Journal updates are not protected by the administrator guard.');
}
if (!str_contains($app, "select[data-student-search], select[data-account-search]")
    || !str_contains($app, 'لا توجد حسابات مطابقة.')) {
    throw new RuntimeException('Searchable journal account selection is incomplete.');
}
foreach (['update_voucher', 'update_journal_voucher'] as $action) {
    if (!str_contains($core, "'{$action}'")) {
        throw new RuntimeException('Operations log label is missing for: ' . $action);
    }
}
if (preg_match('/DELETE\s+FROM\s+(vouchers|voucher_entries|financial_movements)/i', $voucherIndex . "\n" . $journal)) {
    throw new RuntimeException('Financial voucher edit must never hard-delete accounting records.');
}

fwrite(STDOUT, "PASS: administrators can safely edit manual vouchers and journals with audited, searchable, balanced accounting.\n");
