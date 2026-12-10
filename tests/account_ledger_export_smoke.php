<?php
declare(strict_types=1);

define('BASE_PATH', dirname(__DIR__));

function school_system_name(?PDO $pdo = null): string { return 'مدارس زهور بغداد'; }
function movement_type_label(?string $type): string { return ['receipt' => 'قبض', 'payment' => 'صرف', 'journal' => 'قيد'][$type ?? ''] ?? (string) $type; }
function e(mixed $value): string { return htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8'); }
function short_date(?string $date): string { return $date ? date('Y/m/d', strtotime($date)) : '-'; }
function short_datetime(?string $date): string { return $date ? date('Y/m/d H:i', strtotime($date)) : '-'; }
function money_iqd(mixed $amount): string { return number_format((float) $amount, 0, '.', ',') . ' د.ع'; }
function print_logo_data_uri(): string
{
    $path = BASE_PATH . '/assets/img/logo.png';
    return is_file($path) ? 'data:image/png;base64,' . base64_encode((string) file_get_contents($path)) : '';
}

require BASE_PATH . '/includes/functions/pdf_functions.php';
require BASE_PATH . '/includes/functions/account_ledger_export_functions.php';

$ledgerPage = (string) file_get_contents(BASE_PATH . '/modules/reports/account_ledger.php');
if (!str_contains($ledgerPage, 'account_ledger_export_xlsx($pdo, $exportData)')) {
    throw new RuntimeException('زر كشف الحساب العام لا يستخدم مصدّر XLSX الحقيقي.');
}

$pdo = new PDO('sqlite::memory:');
$rows = [];
$balance = 250000.0;
for ($index = 1; $index <= 28; $index++) {
    $debit = $index % 3 === 0 ? 75000.0 : 0.0;
    $credit = $index % 3 === 0 ? 0.0 : 25000.0;
    $balance += $debit - $credit;
    $rows[] = [
        'movement_date' => '2026-07-' . str_pad((string) (($index % 18) + 1), 2, '0', STR_PAD_LEFT),
        'created_at' => '2026-07-19 12:' . str_pad((string) ($index % 60), 2, '0', STR_PAD_LEFT) . ':00',
        'reference_number' => 'RV-2026-' . str_pad((string) $index, 6, '0', STR_PAD_LEFT),
        'reference_type' => 'vouchers',
        'reference_id' => $index,
        'type' => $debit > 0 ? 'receipt' : 'payment',
        'counterpart_account' => '6030 - أخرى',
        'description' => 'حركة مالية تجريبية للتحقق من تنسيق الكشف',
        'party_name' => 'ولي أمر الطالب التجريبي',
        'debit' => $debit,
        'credit' => $credit,
        'balance_details' => ['amount' => abs($balance), 'side' => $balance >= 0 ? 'مدين' : 'دائن'],
        'creator_name' => 'مدير النظام',
    ];
}

$data = [
    'account' => ['code' => '1000', 'name' => 'صندوق النقد'],
    'rows' => $rows,
    'period_label' => '2026/07/01 - 2026/07/31',
    'opening' => ['amount' => 250000, 'side' => 'مدين'],
    'period_debit' => array_sum(array_column($rows, 'debit')),
    'period_credit' => array_sum(array_column($rows, 'credit')),
    'closing' => ['amount' => abs($balance), 'side' => $balance >= 0 ? 'مدين' : 'دائن'],
];

$xlsxPath = account_ledger_create_xlsx_file($pdo, $data);
$zip = new ZipArchive();
if ($zip->open($xlsxPath) !== true) {
    throw new RuntimeException('ملف XLSX لكشف الحساب العام غير صالح.');
}
$ledgerSheet = (string) $zip->getFromName('xl/worksheets/sheet1.xml');
$ledgerFilterPosition = strpos($ledgerSheet, '<autoFilter');
$ledgerMergesPosition = strpos($ledgerSheet, '<mergeCells');
if ($ledgerFilterPosition === false || $ledgerMergesPosition === false || $ledgerFilterPosition > $ledgerMergesPosition) {
    throw new RuntimeException('ترتيب عناصر XLSX لكشف الحساب العام غير متوافق مع Excel.');
}
$zip->close();
copy($xlsxPath, sys_get_temp_dir() . '/account-ledger-smoke.xlsx');
unlink($xlsxPath);
file_put_contents(sys_get_temp_dir() . '/account-ledger-smoke.xls', "\xEF\xBB\xBF" . account_ledger_export_excel_html($pdo, $data));

$GLOBALS['zuhur_pdf_format'] = 'a4-landscape';
$pdf = pdf_output_binary(account_ledger_export_pdf_html($pdo, $data));
file_put_contents(sys_get_temp_dir() . '/account-ledger-smoke.pdf', $pdf);

echo sys_get_temp_dir() . '/account-ledger-smoke.xlsx' . PHP_EOL;
echo sys_get_temp_dir() . '/account-ledger-smoke.xls' . PHP_EOL;
echo sys_get_temp_dir() . '/account-ledger-smoke.pdf' . PHP_EOL;
