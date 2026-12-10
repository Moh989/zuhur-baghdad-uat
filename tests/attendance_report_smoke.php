<?php
declare(strict_types=1);

define('BASE_PATH', dirname(__DIR__));
define('APP_NAME', 'مدارس زهور بغداد');
define('APP_CURRENCY', 'د.ع');
date_default_timezone_set('Asia/Baghdad');

require_once BASE_PATH . '/core/functions.php';

function cashbox_visible_school_ids(PDO $pdo, ?array $user = null): ?array
{
    return $user['school_ids'] ?? null;
}

function current_user(?PDO $pdo = null): array
{
    return ['id' => 1, 'school_ids' => null];
}

function school_print_address(?PDO $pdo = null): string
{
    return 'بغداد - العراق';
}

function print_logo_data_uri(?PDO $pdo = null): string
{
    return '';
}

require_once BASE_PATH . '/includes/functions/attendance_report_functions.php';
require_once BASE_PATH . '/includes/functions/pdf_functions.php';

$pdo = new PDO('sqlite::memory:');
$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
$pdo->exec('CREATE TABLE schools (id INTEGER PRIMARY KEY, name TEXT)');
$pdo->exec('CREATE TABLE employees (id INTEGER PRIMARY KEY, employee_code TEXT, biometric_code TEXT, employee_type TEXT, full_name TEXT, job_title TEXT, school_id INTEGER, status TEXT, deleted_at TEXT)');
$pdo->exec('CREATE TABLE attendance_buildings (id INTEGER PRIMARY KEY, name TEXT)');
$pdo->exec('CREATE TABLE attendance_devices (id INTEGER PRIMARY KEY, name TEXT, device_code TEXT, building_id INTEGER, employee_group TEXT)');
$pdo->exec('CREATE TABLE attendance_raw_events (id INTEGER PRIMARY KEY, device_id INTEGER, employee_id INTEGER, employee_code TEXT, biometric_code TEXT, event_at TEXT, event_type TEXT, verification_method TEXT, processing_status TEXT, error_message TEXT)');
$pdo->exec('CREATE TABLE employee_attendance_days (id INTEGER PRIMARY KEY,employee_id INTEGER,attendance_date TEXT,first_in_event_id INTEGER,last_out_event_id INTEGER,first_in TEXT,first_in_device_id INTEGER,last_out TEXT,last_out_device_id INTEGER,span_minutes INTEGER,punches_count INTEGER,ignored_punches_count INTEGER,attendance_status TEXT)');
$pdo->exec("INSERT INTO schools VALUES (1,'ابتدائي بنين'),(2,'ابتدائي بنات')");
$pdo->exec("INSERT INTO employees VALUES (1,'EMP-1','77','teaching','أحمد كريم','مدرس',1,'active',NULL),(2,'EMP-2','88','teaching','سارة علي','مدرسة',2,'active',NULL)");
$pdo->exec("INSERT INTO attendance_buildings VALUES (1,'المبنى الأول')");
$pdo->exec("INSERT INTO attendance_devices VALUES (1,'جهاز الإدارة','PC-01',1,'staff')");
$pdo->exec("INSERT INTO attendance_raw_events VALUES
    (1,1,1,'EMP-1','77','2026-07-21 08:00:00','in','fingerprint','processed',NULL),
    (2,1,1,'EMP-1','77','2026-07-21 14:05:00','out','fingerprint','processed',NULL),
    (3,1,2,'EMP-2','88','2026-07-21 08:10:00','in','fingerprint','processed',NULL),
    (4,1,NULL,NULL,'999','2026-07-21 09:00:00','auto','fingerprint','rejected','لا يوجد موظف مطابق')");
$pdo->exec("INSERT INTO employee_attendance_days VALUES (1,1,'2026-07-21',1,2,'2026-07-21 08:00:00',1,'2026-07-21 14:05:00',1,365,2,0,'present'),(2,2,'2026-07-21',3,NULL,'2026-07-21 08:10:00',1,NULL,NULL,0,1,0,'incomplete')");

$filters = attendance_report_filters(['date_from' => '2026-07-21', 'date_to' => '2026-07-21', 'employee_name' => 'أحمد']);
$summary = attendance_report_summary($pdo, $filters, ['school_ids' => null]);
$rows = attendance_report_fetch_rows($pdo, $filters, null, 0, ['school_ids' => null]);
if ($summary['total_count'] !== 2 || $summary['in_count'] !== 1 || $summary['out_count'] !== 1 || count($rows) !== 2) {
    throw new RuntimeException('فشل فلتر الموظف أو إحصاءات كشف البصمة.');
}
if (($rows[0]['daily_role'] ?? '') !== 'last_out' || ($rows[1]['daily_role'] ?? '') !== 'first_in') {
    throw new RuntimeException('فشل تمييز أول دخول وآخر خروج في كشف البصمة.');
}
$dailyRows = attendance_report_daily_rows($pdo, $filters, ['school_ids' => null]);
if (count($dailyRows) !== 1 || (int) $dailyRows[0]['first_in_device_id'] !== 1 || (int) $dailyRows[0]['last_out_device_id'] !== 1) {
    throw new RuntimeException('فشل ملخص الحضور اليومي متعدد الأجهزة.');
}

$schoolFilters = attendance_report_filters(['date_from' => '2026-07-21', 'date_to' => '2026-07-21']);
$schoolSummary = attendance_report_summary($pdo, $schoolFilters, ['school_ids' => [1]]);
if ($schoolSummary['total_count'] !== 2 || $schoolSummary['employees_count'] !== 1) {
    throw new RuntimeException('فشل تقييد كشف البصمة حسب مدارس المستخدم.');
}

if (class_exists(ZipArchive::class)) {
    $file = attendance_report_create_xlsx($pdo, $rows, $filters, $summary);
    $zip = new ZipArchive();
    if ($zip->open($file) !== true || $zip->locateName('xl/worksheets/sheet1.xml') === false) {
        throw new RuntimeException('ملف Excel الناتج غير صالح.');
    }
    $sheet = (string) $zip->getFromName('xl/worksheets/sheet1.xml');
    $zip->close();
    @unlink($file);
    if (!str_contains($sheet, 'أحمد كريم') || !str_contains($sheet, 'كشف البصمة')) {
        throw new RuntimeException('بيانات كشف البصمة غير موجودة داخل Excel.');
    }
}

if (extension_loaded('mbstring') && is_file(BASE_PATH . '/vendor/autoload.php')) {
    $pdfHtml = '<!doctype html><html lang="ar" dir="rtl"><body>' . attendance_report_document_body($pdo, $rows, $filters, $summary) . '</body></html>';
    $GLOBALS['pdo'] = null;
    $GLOBALS['zuhur_pdf_format'] = 'a4-landscape';
    $pdf = pdf_output_binary($pdfHtml);
    if (!str_starts_with($pdf, '%PDF-')) {
        throw new RuntimeException('ملف PDF الناتج غير صالح.');
    }
    $keepPdf = trim((string) getenv('ATTENDANCE_REPORT_KEEP_PDF'));
    if ($keepPdf !== '') {
        file_put_contents($keepPdf, $pdf);
    }
}

echo "attendance report smoke: ok\n";
