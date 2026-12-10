<?php
declare(strict_types=1);

define('BASE_PATH', dirname(__DIR__));
define('APP_NAME', 'مدارس زهور بغداد');
date_default_timezone_set('Asia/Baghdad');

function school_system_name(?PDO $pdo = null): string
{
    return APP_NAME;
}

function short_date(?string $date): string
{
    $timestamp = strtotime((string) $date);
    return $timestamp === false ? '-' : date('Y/m/d', $timestamp);
}

function student_grade_label(?string $className, ?string $stageName = null): string
{
    $className = trim((string) $className);
    return $className !== '' ? $className : (trim((string) $stageName) ?: '-');
}

function e(mixed $value): string
{
    return htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function money_iqd(mixed $amount): string
{
    return number_format((float) $amount, 0) . ' د.ع';
}

function short_datetime(?string $date): string
{
    return $date ? date('Y/m/d H:i', strtotime($date)) : '-';
}

function print_logo_data_uri(?PDO $pdo = null): string
{
    return '';
}

function school_print_address(?PDO $pdo = null): string
{
    return 'بغداد - العراق';
}

require_once BASE_PATH . '/includes/functions/pdf_functions.php';
require_once BASE_PATH . '/includes/functions/late_students_report_export_functions.php';

$source = (string) file_get_contents(BASE_PATH . '/modules/reports/late_students_report.php');
$requiredSourceFragments = [
    "\$reportScope = (\$_GET['report_scope'] ?? 'month') === 'year' ? 'year' : 'month';",
    'late_students_report_default_month',
    'late_students_report_period',
    '$effectiveDueDateSql',
    "* 30) DAY",
    "* 60) DAY",
    "* 75) DAY",
    "'-01-01'",
    'COALESCE(installments.remaining_amount, installments.total_amount)',
    'GREATEST(COALESCE(installments.paid_amount, 0), COALESCE(payment_totals.paid_amount, 0))',
    'unpaid_due_dates',
    'notes_label',
    'عدد الأشهر المستحقة',
    'عدد الدفعات المستحقة',
    'previous_remaining_amount',
    'selected_month_remaining_amount',
    'lateReportScope',
    'حسب الشهر',
    'حسب العام الدراسي',
    'late_students_report_export_xlsx',
    'late_students_report_export_pdf',
];
foreach ($requiredSourceFragments as $fragment) {
    if (!str_contains($source, $fragment)) {
        throw new RuntimeException('كشف المتأخرين يفتقد المتطلب: ' . $fragment);
    }
}
if (str_contains($source, 'payments.payment_date <= ?')) {
    throw new RuntimeException('الكشف يعامل المدفوعة اللاحقة كمتأخرات قائمة، وهذا غير صحيح.');
}

$academicYear = [
    'start_date' => '2025-09-01',
    'end_date' => '2026-05-31',
];
if (late_students_report_default_month($academicYear, '2026-07-29', '2025-09-15', '2026-08-15') !== '2026-07') {
    throw new RuntimeException('الشهر الافتراضي لا يتبع جدول الأقساط الممتد بعد نهاية الدراسة.');
}
$monthlyPeriod = late_students_report_period(
    $academicYear,
    'month',
    '2026-07',
    '2026-07-29',
    '2025-09-15',
    '2026-08-15'
);
if (!$monthlyPeriod['month_within_schedule']
    || $monthlyPeriod['period_start'] !== '2025-09-01'
    || $monthlyPeriod['period_end'] !== '2026-07-29') {
    throw new RuntimeException('حدود كشف الشهر لا تشمل خطة الأقساط الفعلية.');
}
$annualPeriod = late_students_report_period(
    $academicYear,
    'year',
    '2026-07',
    '2026-07-29',
    '2025-09-15',
    '2026-08-15'
);
if ($annualPeriod['period_start'] !== '2025-09-01' || $annualPeriod['period_end'] !== '2026-05-31') {
    throw new RuntimeException('إصلاح الشهر غيّر حدود كشف العام الدراسي.');
}
$outsidePeriod = late_students_report_period(
    $academicYear,
    'month',
    '2025-08',
    '2026-07-29',
    '2025-09-15',
    '2026-08-15'
);
if ($outsidePeriod['month_within_schedule']) {
    throw new RuntimeException('كشف الشهر يقبل شهراً يسبق جدول الاستحقاق.');
}

$pdo = new PDO('sqlite::memory:');
$row = [
    'student_code' => 'STU-2026-000001',
    'school_name' => 'ابتدائي بنين',
    'stage_name' => 'المرحلة الابتدائية',
    'class_name' => 'الثالث الابتدائي',
    'full_name' => 'طالب اختبار رباعي الاسم',
    'guardian_phone' => '07701234567',
    'notes_label' => 'عدد الأشهر المستحقة: 2 - دورة كل 30 يوماً - التواريخ: 2026/09/10، 2026/10/10',
    'previous_remaining_amount' => 100000,
    'selected_month_remaining_amount' => 150000,
    'due_amount' => 500000,
    'paid_amount' => 250000,
    'remaining_amount' => 250000,
    'overdue_installments_count' => 2,
    'first_due_date' => '2026-09-10',
    'last_due_date' => '2026-10-10',
    'last_payment_date' => '2026-10-05',
    'payment_ratio' => 0.5,
    'status_label' => 'متأخر من أشهر سابقة',
];
$summary = [
    'students' => 1,
    'due' => 500000,
    'paid' => 250000,
    'remaining' => 250000,
    'overdue_installments' => 2,
];

$monthlyXml = late_students_report_sheet_xml($pdo, [
    'report_scope' => 'month',
    'year_label' => '2026-2027',
    'period_label' => '2026/10',
    'school_label' => 'ابتدائي بنين',
    'summary' => $summary,
    'rows' => [$row],
]);
foreach (['المدرسة', 'الصف', 'اسم الطالب', 'رقم الهاتف', 'المبلغ المستحق', 'ملاحظات', 'عدد الأشهر المستحقة: 2', '250000', 'طالب اختبار رباعي الاسم', 'autoFilter'] as $fragment) {
    if (!str_contains($monthlyXml, $fragment)) {
        throw new RuntimeException('تصدير الكشف الشهري يفتقد: ' . $fragment);
    }
}

$annualXml = late_students_report_sheet_xml($pdo, [
    'report_scope' => 'year',
    'year_label' => '2026-2027',
    'period_label' => 'كامل العام حتى 2027/05/31',
    'school_label' => 'كل المدارس',
    'summary' => $summary,
    'rows' => [$row],
]);
foreach (['المبلغ المستحق', 'ملاحظات', 'عدد الأشهر المستحقة: 2', '250000'] as $fragment) {
    if (!str_contains($annualXml, $fragment)) {
        throw new RuntimeException('تصدير الكشف السنوي يفتقد: ' . $fragment);
    }
}
foreach (['إجمالي المسدد', 'نسبة السداد', 'الرقم التعريفي'] as $removedColumn) {
    if (str_contains($annualXml, $removedColumn)) {
        throw new RuntimeException('تصدير الكشف يعرض عموداً غير مطلوب: ' . $removedColumn);
    }
}

$pdfHtml = late_students_report_pdf_html($pdo, [
    'year_label' => '2026-2027',
    'period_label' => 'حتى 2026/10/31',
    'school_label' => 'كل المدارس',
    'summary' => $summary,
    'rows' => [$row],
]);
foreach (['كشف الطلبة المتأخرين بالدفع', 'المبلغ المستحق', 'عدد الأشهر المستحقة: 2', 'طالب اختبار رباعي الاسم'] as $fragment) {
    if (!str_contains($pdfHtml, $fragment)) {
        throw new RuntimeException('تصدير PDF يفتقد: ' . $fragment);
    }
}
if (extension_loaded('mbstring') && is_file(BASE_PATH . '/vendor/autoload.php')) {
    $GLOBALS['zuhur_pdf_format'] = 'a4-landscape';
    $GLOBALS['zuhur_pdf_hide_watermark'] = true;
    $renderedPdf = pdf_output_binary($pdfHtml);
    if (!str_starts_with($renderedPdf, '%PDF-') || strlen($renderedPdf) < 1000) {
        throw new RuntimeException('ملف PDF الناتج عن كشف المتأخرين غير صالح.');
    }
}

if (function_exists('simplexml_load_string')) {
    if (simplexml_load_string($monthlyXml) === false || simplexml_load_string($annualXml) === false) {
        throw new RuntimeException('XML الخاص بتصدير كشف المتأخرين غير صالح.');
    }
}

if (class_exists(ZipArchive::class)) {
    $file = late_students_report_create_xlsx($pdo, [
        'report_scope' => 'month',
        'year_label' => '2026-2027',
        'period_label' => '2026/10',
        'school_label' => 'ابتدائي بنين',
        'summary' => $summary,
        'rows' => [$row],
    ]);
    $zip = new ZipArchive();
    if ($zip->open($file, ZipArchive::CHECKCONS) !== true) {
        throw new RuntimeException('ملف XLSX الخاص بكشف المتأخرين معطوب.');
    }
    foreach (['[Content_Types].xml', 'xl/workbook.xml', 'xl/styles.xml', 'xl/worksheets/sheet1.xml'] as $entry) {
        if ($zip->locateName($entry) === false) {
            throw new RuntimeException('ملف XLSX يفتقد المكون: ' . $entry);
        }
    }
    $zip->close();
    @unlink($file);
}

fwrite(STDOUT, "late students report smoke: ok\n");
