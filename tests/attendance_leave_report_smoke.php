<?php
declare(strict_types=1);

if (!in_array('sqlite', PDO::getAvailableDrivers(), true)) {
    fwrite(STDOUT, "SKIP: pdo_sqlite is unavailable.\n");
    exit(0);
}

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

require_once BASE_PATH . '/includes/functions/hr_functions.php';
require_once BASE_PATH . '/includes/functions/attendance_functions.php';
require_once BASE_PATH . '/includes/functions/attendance_report_functions.php';
require_once BASE_PATH . '/includes/functions/attendance_leave_report_functions.php';

$pdo = new PDO('sqlite::memory:');
$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
$pdo->exec("CREATE TABLE schools (id INTEGER PRIMARY KEY, name TEXT);
CREATE TABLE users (id INTEGER PRIMARY KEY, name TEXT);
CREATE TABLE employees (
    id INTEGER PRIMARY KEY, employee_code TEXT, biometric_code TEXT, employee_type TEXT,
    school_id INTEGER, full_name TEXT, job_title TEXT, hire_date TEXT, status TEXT,
    first_shift_start TEXT, first_shift_end TEXT, second_shift_start TEXT, second_shift_end TEXT,
    deleted_at TEXT
);
CREATE TABLE employee_work_schedules (
    id INTEGER PRIMARY KEY, employee_id INTEGER, weekday INTEGER, is_working INTEGER,
    required_shifts INTEGER, first_shift_start TEXT, first_shift_end TEXT,
    second_shift_start TEXT, second_shift_end TEXT
);
CREATE TABLE hr_holidays (id INTEGER PRIMARY KEY, holiday_date TEXT, name TEXT, deleted_at TEXT);
CREATE TABLE employee_leaves (
    id INTEGER PRIMARY KEY, employee_id INTEGER, date_from TEXT, date_to TEXT,
    leave_type TEXT, status TEXT, notes TEXT, approved_by INTEGER, deleted_at TEXT
);
CREATE TABLE employee_attendance_days (
    id INTEGER PRIMARY KEY, employee_id INTEGER, attendance_date TEXT,
    first_in TEXT, last_out TEXT, span_minutes INTEGER, punches_count INTEGER,
    attendance_status TEXT
);
INSERT INTO schools VALUES (1, 'ابتدائي بنين');
INSERT INTO users VALUES (1, 'مدير الموارد البشرية');
INSERT INTO employees VALUES
    (1, 'EMP-001', '77', 'teaching', 1, 'أحمد كريم سالم', 'مدرس', '2026-01-01', 'active', NULL, NULL, NULL, NULL, NULL);
INSERT INTO hr_holidays VALUES (1, '2026-07-21', 'عطلة رسمية', NULL);
INSERT INTO employee_leaves VALUES
    (1, 1, '2026-07-22', '2026-07-22', 'paid', 'approved', 'إجازة اعتيادية', 1, NULL);
INSERT INTO employee_attendance_days VALUES
    (1, 1, '2026-07-20', '2026-07-20 08:00:00', '2026-07-20 14:00:00', 360, 2, 'present');");

$filters = attendance_leave_report_filters([
    'date_from' => '2026-07-20',
    'date_to' => '2026-07-23',
]);
$data = attendance_leave_report_data($pdo, $filters, ['school_ids' => [1]]);
$row = $data['rows'][0] ?? null;
if (
    !$row
    || abs((float) $row['scheduled_days'] - 3.0) > 0.001
    || abs((float) $row['present_days'] - 1.0) > 0.001
    || abs((float) $row['paid_leave_days'] - 1.0) > 0.001
    || abs((float) $row['absence_days'] - 1.0) > 0.001
    || count($data['leaves']) !== 1
    || (int) $data['leaves'][0]['working_days'] !== 1
) {
    throw new RuntimeException('احتساب تقرير الدوام والإجازات غير صحيح.');
}

if (class_exists(ZipArchive::class)) {
    $file = attendance_leave_report_create_xlsx($pdo, $data, $filters);
    $zip = new ZipArchive();
    if (
        $zip->open($file) !== true
        || $zip->locateName('xl/worksheets/sheet1.xml') === false
        || $zip->locateName('xl/worksheets/sheet2.xml') === false
    ) {
        throw new RuntimeException('ملف Excel لتقرير الدوام والإجازات غير صالح.');
    }
    $workbook = (string) $zip->getFromName('xl/workbook.xml');
    $summarySheet = (string) $zip->getFromName('xl/worksheets/sheet1.xml');
    $leaveSheet = (string) $zip->getFromName('xl/worksheets/sheet2.xml');
    $zip->close();
    @unlink($file);
    if (
        !str_contains($workbook, 'ملخص الدوام')
        || !str_contains($workbook, 'تفاصيل الإجازات')
        || !str_contains($summarySheet, 'أحمد كريم سالم')
        || !str_contains($leaveSheet, 'إجازة اعتيادية')
    ) {
        throw new RuntimeException('محتوى Excel لتقرير الدوام والإجازات ناقص.');
    }
}

echo "attendance leave report smoke: ok\n";
