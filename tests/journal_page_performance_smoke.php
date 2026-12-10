<?php
declare(strict_types=1);

$root = dirname(__DIR__);
$journal = (string) file_get_contents($root . '/modules/vouchers/journal.php');
$vouchers = (string) file_get_contents($root . '/modules/vouchers/index.php');
$schema = (string) file_get_contents($root . '/database/schema.sql');

foreach ([
    '$journalPerPage = 30',
    'LIMIT {$journalPerPage} OFFSET {$journalOffset}',
    '$journalTotal = (int) fetch_value(',
    '$journalSearch = mb_substr(',
] as $feature) {
    if (!str_contains($journal, $feature)) {
        throw new RuntimeException('صفحة سند القيد تفتقد حماية الأداء: ' . $feature);
    }
}

foreach ([
    '$voucherPerPage = 30',
    'LIMIT {$voucherPerPage} OFFSET {$voucherOffset}',
    '$voucherTotal = (int) fetch_value(',
    "if (\$modalType === 'adjustment')",
] as $feature) {
    if (!str_contains($vouchers, $feature)) {
        throw new RuntimeException('قائمة السندات تفتقد حماية الأداء: ' . $feature);
    }
}

foreach ([
    'data-table-pagination="journalVouchersTable"',
    'data-table-pagination="vouchersTable"',
    'normalize_user_cashbox_accounting($pdo)',
] as $legacyPattern) {
    if (str_contains($journal, $legacyPattern) || str_contains($vouchers, $legacyPattern)) {
        throw new RuntimeException('بقي تحميل أو إصلاح محاسبي ثقيل في صفحات السندات: ' . $legacyPattern);
    }
}

foreach ([
    'idx_vouchers_type_active_date',
    'idx_vouchers_organizer_type_active_date',
    'idx_vouchers_school_type_active_date',
] as $index) {
    if (!str_contains($schema, $index)) {
        throw new RuntimeException('فهرس السندات مفقود: ' . $index);
    }
}

fwrite(STDOUT, "PASS: journal and voucher pages use bounded database pagination and indexed list queries.\n");
