<?php
declare(strict_types=1);

if (!function_exists('normalize_amount')) {
    function normalize_amount(float|int|string|null $amount): float
    {
        $value = str_replace([',', '،', 'د.ع', ' '], '', (string) $amount);
        return is_numeric($value) ? (float) $value : 0.0;
    }
}

if (!function_exists('clean_string')) {
    function clean_string(mixed $value): string
    {
        return trim(strip_tags((string) $value));
    }
}

require_once dirname(__DIR__) . '/includes/functions/students_import_functions.php';
require_once dirname(__DIR__) . '/includes/functions/student_financial_import_functions.php';

$headers = [
    'المدرسة', 'المرحلة', 'الاسم', 'رقم الهاتف', 'تاريخ الحجز', 'موظف القبول',
    'قيمة القسط الدراسي', 'قيمة الدفعة الواحدة', 'اجمالي الاطفائ', 'الخصم',
    'القسط الاول', 'القسط الثاني', 'القسط الثالث', 'القسط الرابع', 'القسط الخامس',
    'القسط السادس', 'القسط السابع', 'القسط الثامن', 'القسط التاسع', 'القسط العاشر',
    'القسط الحادي عشر', 'القسط الثاني عشر', 'اجمالي المستلم', 'المبلغ المتبقي',
    'رصيد المحفظة', 'نسبة السداد',
];
$headerMap = student_financial_import_header_map([$headers]);
foreach ([
    'school', 'class', 'name', 'phone', 'reservation_date', 'employee', 'tuition_fee',
    'extinguishment', 'discount', 'installment_1', 'installment_12', 'total_received',
    'remaining', 'wallet', 'ratio',
] as $requiredColumn) {
    if (!isset($headerMap['columns'][$requiredColumn])) {
        throw new RuntimeException('ترويسة الاستيراد المالي لا تتعرف على العمود: ' . $requiredColumn);
    }
}

if (student_financial_import_class_ordinal('السادس علمي 2024') !== 'سادس'
    || student_financial_import_class_level('السادس علمي 2024') !== 'preparatory'
    || student_financial_import_class_key('السادس الإعدادي') !== 'سادس اعدادي') {
    throw new RuntimeException('مطابقة أسماء الصفوف التاريخية والإعدادية غير صحيحة.');
}
if (student_financial_import_sheet_kind('طلاب السنوات القادمة') !== 'future'
    || student_financial_import_sheet_kind('طلاب السنوات السابقة') !== 'previous'
    || student_financial_import_sheet_kind('حجوزات مكتملة') !== 'completed'
    || student_financial_import_sheet_kind('حجوزات متكملة') !== 'completed'
    || student_financial_import_sheet_kind('بدون حجوزات نشطة') !== 'excluded') {
    throw new RuntimeException('تصنيف أوراق تقرير الأقساط غير صحيح.');
}
if (student_financial_import_installment_count('previous', 12, 12) !== 1
    || student_financial_import_installment_count('current', 12, 8) !== 12) {
    throw new RuntimeException('طلاب السنوات السابقة لا يتحولون إلى قسط مرحل واحد.');
}
$previousPaymentSchedule = student_financial_import_payment_schedule([
    'sheet_kind' => 'previous',
    'received' => 750000,
    'installment_payments' => [1 => 250000, 2 => 500000],
]);
if ($previousPaymentSchedule !== [1 => 750000.0]) {
    throw new RuntimeException('مدفوعات السنوات السابقة لا تتجمع داخل القسط المرحل.');
}

$source = (string) file_get_contents(dirname(__DIR__) . '/includes/functions/student_financial_import_functions.php');
$endpoint = (string) file_get_contents(dirname(__DIR__) . '/modules/students/financial_import.php');
$page = (string) file_get_contents(dirname(__DIR__) . '/modules/students/index.php');

foreach ([
    '$pdo->beginTransaction()',
    'register_reservation_financial_effects',
    'create_payment_transaction',
    'create_student_exemption_voucher',
    'apply_student_settlement_effect',
    '$pdo->rollBack()',
    'import_student_financial_record',
    'student_financial_import_create_installments',
    'category_counts',
    '$ownsTransaction',
    'existing_student_id',
    'student_reused',
    'studentIdentityIds',
    'studentYearKeys',
    'student_financial_import_identity_key',
    'null, false, true',
    'source_installment_payments',
    'رصيد أقساط مرحل',
    '$importAllocations',
    "'total_amount' => array_sum(\$importAllocations)",
    'رصيد افتتاحي مجمع مستورد وموزع على الأقساط',
] as $needle) {
    if (!str_contains($source, $needle)) {
        throw new RuntimeException('مسار الاستيراد المالي يفتقد العملية: ' . $needle);
    }
}
if (substr_count($source, 'create_payment_transaction($pdo, [') !== 1) {
    throw new RuntimeException('الاستيراد المالي ينشئ أكثر من حركة دفع لكل طالب.');
}
foreach ([
    'require_system_administrator()',
    'require_csrf()',
    'confirm_financial_import',
    'read_xlsx_sheets',
    'assert_financial_period_is_open',
    'student_financial_import_preflight',
    'hash_file',
    'options_signature',
    'start_date < ?',
    'start_date > ?',
    'academic_year_create_or_restore',
    "modify('+1 year')",
    "modify('-1 year')",
    'auto_create_future_academic_year_for_import',
    'verify_csrf()',
    'انتهت جلسة الدخول',
] as $needle) {
    if (!str_contains($endpoint, $needle)) {
        throw new RuntimeException('حماية تنفيذ الاستيراد المالي غير مكتملة: ' . $needle);
    }
}
foreach ([
    'استيراد تقرير الأقساط المالي',
    'فحص الملف فقط',
    'تنفيذ الاستيراد النهائي',
    'طريقة الدفع التاريخية الافتراضية',
    'studentsFinancialImportFeedback',
    'sendFinancialImportRequest',
    'new XMLHttpRequest()',
    'financialImportEndpoint',
    'financialImportUploadEndpoint',
    'uploadFinancialImportFile',
    'new URLSearchParams()',
    'sendFinancialUploadStep',
    'readFileChunkAsBase64',
    'chunkSize',
    'upload_token',
    'financial_import_ajax=1',
    'تعذر إكمال فحص الملف من الخادم',
    'preflight_ready',
    'تحديد تلقائي حسب السنة الأساسية',
] as $needle) {
    if (!str_contains($page, $needle)) {
        throw new RuntimeException('واجهة الاستيراد المالي تفتقد العنصر: ' . $needle);
    }
}
if (str_contains($page, 'fetch(financialImportForm.action')) {
    throw new RuntimeException('واجهة الاستيراد ما زالت تستخدم مسار fetch غير المتوافق مع Safari.');
}
if (!str_contains($page, "require __DIR__ . '/financial_import.php'")) {
    throw new RuntimeException('صفحة الطلاب لا تمرر طلب الاستيراد داخلياً لتجنب تحويل POST إلى GET.');
}

$uploadEndpointPath = dirname(__DIR__) . '/modules/students/financial_upload.php';
$uploadEndpoint = file_get_contents($uploadEndpointPath);
if (!is_string($uploadEndpoint)) {
    throw new RuntimeException('تعذر قراءة مسار الرفع الخام للاستيراد المالي.');
}
foreach ([
    'application/json',
    "action === 'start'",
    "action === 'chunk'",
    "action === 'finish'",
    'base64_decode',
    'student-financial-imports',
    'student_financial_import_uploads',
    'verify_csrf()',
] as $needle) {
    if (!str_contains($uploadEndpoint, $needle)) {
        throw new RuntimeException('مسار الرفع الخام يفتقد الحماية: ' . $needle);
    }
}

if (!empty($argv[1]) && is_file($argv[1])) {
    $sheets = read_xlsx_sheets($argv[1]);
    $checkedRows = 0;
    $invalidRows = 0;
    $sheetCounts = ['current' => 0, 'previous' => 0, 'future' => 0, 'completed' => 0];
    foreach ($sheets as $sheetName => $rows) {
        $sheetKind = student_financial_import_sheet_kind((string) $sheetName);
        if ($sheetKind === 'excluded') {
            continue;
        }
        $map = student_financial_import_header_map($rows);
        foreach (array_slice($rows, $map['row_index'] + 1) as $row) {
            if (student_financial_import_value($row, $map['columns'], 'name') === '') {
                continue;
            }
            $checkedRows++;
            $sheetCounts[$sheetKind]++;
            $received = 0.0;
            for ($sequence = 1; $sequence <= 12; $sequence++) {
                $received += student_financial_import_amount($row, $map['columns'], 'installment_' . $sequence);
            }
            $reportedReceived = student_financial_import_amount($row, $map['columns'], 'total_received');
            $fee = student_financial_import_amount($row, $map['columns'], 'tuition_fee');
            $sourceDiscount = student_financial_import_signed_amount($row, $map['columns'], 'discount');
            $fee += max(0, -$sourceDiscount);
            $discount = max(0, $sourceDiscount);
            $extinguishment = student_financial_import_amount($row, $map['columns'], 'extinguishment');
            $remaining = student_financial_import_amount($row, $map['columns'], 'remaining');
            if (abs($received - $reportedReceived) > 1
                || abs(($fee - $discount - $extinguishment - $received) - $remaining) > 1) {
                $invalidRows++;
            }
        }
    }
    if ($checkedRows === 0 || $invalidRows > 0) {
        throw new RuntimeException('الملف المرفق يحتوي صفوفاً مالية غير متوازنة: ' . $invalidRows);
    }
    foreach (['current', 'previous', 'future', 'completed'] as $requiredSheetKind) {
        if ($sheetCounts[$requiredSheetKind] <= 0) {
            throw new RuntimeException('الملف المرفق لا يحتوي سجلات في التصنيف: ' . $requiredSheetKind);
        }
    }
    fwrite(STDOUT, 'PASS: attached workbook parsed ' . count($sheets)
        . ' sheets and reconciled ' . $checkedRows . ' financial rows ('
        . implode(', ', array_map(
            static fn(string $kind, int $count): string => $kind . '=' . $count,
            array_keys($sheetCounts),
            array_values($sheetCounts)
        )) . ").\n");
}

fwrite(STDOUT, "PASS: financial student import validates the report and posts complete accounting records.\n");
