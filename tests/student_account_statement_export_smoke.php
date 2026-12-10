<?php
declare(strict_types=1);

define('BASE_PATH', dirname(__DIR__));

if (!class_exists(ZipArchive::class) || !in_array('sqlite', PDO::getAvailableDrivers(), true)) {
    fwrite(STDOUT, "SKIP: ZipArchive or pdo_sqlite is unavailable.\n");
    exit(0);
}

function school_system_name(?PDO $pdo = null): string { return 'مدارس زهور بغداد'; }
function school_print_address(?PDO $pdo = null): string { return 'بغداد - العراق'; }
function movement_type_label(?string $type): string { return (string) $type; }
function installment_table_status_label(?string $status): string
{
    return ['partial' => 'مدفوع جزئياً', 'paid' => 'مدفوع بالكامل'][$status ?? ''] ?? (string) $status;
}
function payment_method_label(?string $method): string
{
    return ['cash' => 'نقد', 'bank_transfer' => 'دفع إلكتروني'][$method ?? ''] ?? (string) $method;
}
function payment_status_label(?string $status): string
{
    return ['completed' => 'مكتمل', 'cancelled' => 'ملغى'][$status ?? ''] ?? (string) $status;
}
function short_date(?string $date): string { return $date ? date('Y/m/d', strtotime($date)) : '-'; }

require BASE_PATH . '/includes/functions/student_account_statement_export_functions.php';

$pdo = new PDO('sqlite::memory:');
$data = [
    'student' => [
        'student_code' => 'STU-2026-00015',
        'full_name' => 'طالب اختبار كشف حساب',
        'school_name' => 'ابتدائي بنين',
        'class_name' => 'الثالث الابتدائي',
    ],
    'summary' => ['total_fee' => 1500000, 'paid' => 650000, 'remaining' => 850000],
    'discounts' => 100000,
    'exemptions' => 50000,
    'period_label' => '2026/07/01 - 2026/07/31',
    'year_label' => '2026-2027',
    'installments' => [
        [
            'installment_code' => 'INS-2026-00001',
            'title' => 'الدفعة الأولى',
            'total_amount' => 500000,
            'paid_amount' => 500000,
            'remaining_amount' => 0,
            'status' => 'paid',
            'due_date' => '2026-09-15',
            'last_payment_date' => '2026-07-10',
        ],
        [
            'installment_code' => 'INS-2026-00002',
            'title' => 'الدفعة الثانية',
            'total_amount' => 500000,
            'paid_amount' => 150000,
            'remaining_amount' => 350000,
            'status' => 'partial',
            'due_date' => '2026-11-15',
            'last_payment_date' => '2026-07-20',
        ],
    ],
    'payments' => [
        [
            'payment_code' => 'PAY-2026-00001',
            'receipt_number' => 'REC-2026-00001',
            'installment_codes' => 'INS-2026-00001',
            'payment_method' => 'cash',
            'total_amount' => 500000,
            'payment_date' => '2026-07-10',
            'created_at' => '2026-07-10 10:30:00',
            'receiver' => 'موظف الصندوق',
            'payment_status' => 'completed',
        ],
        [
            'payment_code' => 'PAY-2026-00002',
            'receipt_number' => 'REC-2026-00002',
            'installment_codes' => 'INS-2026-00002',
            'payment_method' => 'bank_transfer',
            'total_amount' => 150000,
            'payment_date' => '2026-07-20',
            'created_at' => '2026-07-20 12:15:00',
            'receiver' => 'موظف الصندوق',
            'payment_status' => 'completed',
        ],
    ],
];

$file = student_account_statement_create_xlsx_file($pdo, $data);
$zip = new ZipArchive();
if ($zip->open($file) !== true) {
    throw new RuntimeException('ملف كشف حساب الطالب XLSX غير صالح.');
}
foreach ([
    '[Content_Types].xml',
    'xl/workbook.xml',
    'xl/styles.xml',
    'xl/worksheets/sheet1.xml',
] as $entry) {
    if ($zip->locateName($entry) === false) {
        throw new RuntimeException('ملف كشف حساب الطالب يفتقد المكوّن: ' . $entry);
    }
}
$workbook = (string) $zip->getFromName('xl/workbook.xml');
$styles = (string) $zip->getFromName('xl/styles.xml');
$sheet = (string) $zip->getFromName('xl/worksheets/sheet1.xml');
foreach ([
    'كشف حساب الطالب',
    'STU-2026-00015',
    'طالب اختبار كشف حساب',
    'الأقساط والمتبقي',
    'سجل مدفوعات الطالب',
    'PAY-2026-00002',
    'المتبقي بذمة الطالب',
] as $needle) {
    if (!str_contains($workbook . $sheet, $needle)) {
        throw new RuntimeException('بيانات كشف حساب الطالب غير موجودة: ' . $needle);
    }
}
foreach (['FF118C44', 'FFFCDB06'] as $brandColor) {
    if (!str_contains($styles, $brandColor)) {
        throw new RuntimeException('لون الهوية البصرية غير موجود في ملف XLSX: ' . $brandColor);
    }
}
$filterPosition = strpos($sheet, '<autoFilter');
$mergesPosition = strpos($sheet, '<mergeCells');
if ($filterPosition === false || $mergesPosition === false || $filterPosition > $mergesPosition) {
    throw new RuntimeException('ترتيب الفلترة ودمج الخلايا غير متوافق مع Excel.');
}
if (!str_contains($sheet, '<dimension ref="A1:H')) {
    throw new RuntimeException('نطاق ورقة كشف الحساب غير محدد بصورة صحيحة.');
}
$zip->close();
copy($file, sys_get_temp_dir() . '/student-account-statement-smoke.xlsx');
@unlink($file);

$page = (string) file_get_contents(BASE_PATH . '/modules/reports/account_statement.php');
if (!str_contains($page, 'student_account_statement_export_xlsx')
    || !str_contains($page, "['export' => 'xlsx']")) {
    throw new RuntimeException('صفحة تقرير كشف الحساب غير مرتبطة بمصدّر XLSX.');
}

fwrite(STDOUT, "PASS: student account statement XLSX is valid, branded, filtered and financially complete.\n");
fwrite(STDOUT, sys_get_temp_dir() . "/student-account-statement-smoke.xlsx\n");
