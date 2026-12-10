<?php
declare(strict_types=1);

define('BASE_PATH', dirname(__DIR__));
define('APP_NAME', 'مدارس زهور بغداد');
define('APP_CURRENCY', 'د.ع');

require BASE_PATH . '/core/functions.php';
require BASE_PATH . '/includes/functions/hr_functions.php';

$calculation = hr_calculate_salary_from_absence(3000000, 2, 30);
if ((float) $calculation['absence_days'] !== 2.0 || (float) $calculation['attendance_days'] !== 28.0 || (float) $calculation['daily_rate'] !== 100000.0 || (float) $calculation['calculated_salary'] !== 2800000.0) {
    fwrite(STDERR, "FAIL: payroll formula is incorrect.\n");
    exit(1);
}
if (hr_next_payroll_month('2026-12-01') !== '2027-01-01') {
    fwrite(STDERR, "FAIL: next payroll month is incorrect.\n");
    exit(1);
}

if (!in_array('sqlite', PDO::getAvailableDrivers(), true) || !class_exists(ZipArchive::class)) {
    fwrite(STDOUT, "SKIP: SQLite or ZipArchive is unavailable.\n");
    exit(0);
}

$pdo = new PDO('sqlite::memory:');
$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
if (method_exists($pdo, 'createFunction')) {
    $pdo->createFunction('DATABASE', static fn(): string => 'main');
} else {
    @$pdo->sqliteCreateFunction('DATABASE', static fn(): string => 'main');
}
$pdo->exec("ATTACH DATABASE ':memory:' AS INFORMATION_SCHEMA");
$pdo->exec('CREATE TABLE INFORMATION_SCHEMA.TABLES (TABLE_SCHEMA TEXT, TABLE_NAME TEXT)');
$pdo->exec("INSERT INTO INFORMATION_SCHEMA.TABLES VALUES ('main','system_settings')");
$pdo->exec('CREATE TABLE system_settings (setting_key TEXT, setting_value TEXT, deleted_at TEXT)');
$pdo->exec("INSERT INTO system_settings VALUES ('school_name','مدارس زهور بغداد',NULL)");

$run = ['payroll_month' => '2026-07-01', 'standard_days' => 30];
$items = [[
    'employee_code' => 'EMP-2026-00001',
    'employee_name' => 'موظف اختبار رباعي',
    'employee_type' => 'driver',
    'address' => 'بغداد',
    'national_id' => '0123456789',
    'bank_account_number' => 'IQ001234567890',
    'job_title' => 'سائق حافلة',
    'school_name' => 'ابتدائي بنين',
    'monthly_salary' => 3000000,
    'attendance_days' => 28,
    'daily_rate' => 100000,
    'calculated_salary' => 2800000,
]];

foreach (['full', 'bank', 'accountant'] as $type) {
    $path = hr_create_xlsx($pdo, $run, $items, $type);
    $zip = new ZipArchive();
    if ($zip->open($path) !== true) {
        fwrite(STDERR, "FAIL: cannot open {$type} workbook.\n");
        exit(1);
    }
    $requiredEntries = ['[Content_Types].xml', '_rels/.rels', 'xl/workbook.xml', 'xl/_rels/workbook.xml.rels', 'xl/styles.xml', 'xl/worksheets/sheet1.xml', 'docProps/core.xml', 'docProps/app.xml'];
    foreach ($requiredEntries as $entry) {
        if ($zip->locateName($entry) === false) {
            fwrite(STDERR, "FAIL: missing {$entry} in {$type} workbook.\n");
            exit(1);
        }
    }
    $sheet = (string) $zip->getFromName('xl/worksheets/sheet1.xml');
    $workbook = (string) $zip->getFromName('xl/workbook.xml');
    $zip->close();
    @unlink($path);
    if ($sheet === '' || $workbook === '' || simplexml_load_string($sheet) === false || simplexml_load_string($workbook) === false || !str_contains($sheet, 'rightToLeft="1"') || !str_contains($sheet, 'موظف اختبار رباعي')) {
        fwrite(STDERR, "FAIL: invalid {$type} workbook content.\n");
        exit(1);
    }
    if ($type === 'full' && (!str_contains($sheet, 'أيام الغياب') || !str_contains($sheet, '<v>2</v>'))) {
        fwrite(STDERR, "FAIL: absence data is missing from full workbook.\n");
        exit(1);
    }
}

$rollover = new PDO('sqlite::memory:');
$rollover->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
if (method_exists($rollover, 'createFunction')) {
    $rollover->createFunction('NOW', static fn(): string => '2026-07-21 12:00:00');
} else {
    @$rollover->sqliteCreateFunction('NOW', static fn(): string => '2026-07-21 12:00:00');
}
$rollover->exec("CREATE TABLE payroll_runs (id INTEGER PRIMARY KEY AUTOINCREMENT,payroll_month TEXT,standard_days INTEGER,employees_count INTEGER,total_amount REAL,notes TEXT,status TEXT,generated_by INTEGER,closed_by INTEGER,closed_at TEXT,carried_from_run_id INTEGER,created_at TEXT,updated_at TEXT,deleted_at TEXT)");
$rollover->exec("CREATE TABLE payroll_items (id INTEGER PRIMARY KEY AUTOINCREMENT,payroll_run_id INTEGER,employee_id INTEGER,employee_code TEXT,employee_name TEXT,employee_type TEXT,address TEXT,national_id TEXT,bank_account_number TEXT,job_title TEXT,school_name TEXT,monthly_salary REAL,attendance_days REAL,daily_rate REAL,calculated_salary REAL,created_at TEXT,updated_at TEXT,deleted_at TEXT)");
$rollover->exec("CREATE TABLE audit_logs (id INTEGER PRIMARY KEY AUTOINCREMENT,user_id INTEGER,action TEXT,table_name TEXT,record_id TEXT,old_values TEXT,new_values TEXT,ip_address TEXT,user_agent TEXT,created_at TEXT)");
$rollover->exec("INSERT INTO payroll_runs VALUES (1,'2026-07-01',30,1,2800000,'','calculated',1,NULL,NULL,NULL,'2026-07-21 12:00:00',NULL,NULL)");
$rollover->exec("INSERT INTO payroll_items VALUES (1,1,7,'EMP-7','موظف ترحيل','teaching','بغداد','N7','IQ7','مدرس','ابتدائي',3000000,28,100000,2800000,'2026-07-21 12:00:00',NULL,NULL)");
$_SESSION['user_id'] = 1;
$nextRun = hr_rollover_payroll($rollover, fetch_one($rollover, 'SELECT * FROM payroll_runs WHERE id=1'), 1);
$sourceStatus = (string) fetch_value($rollover, 'SELECT status FROM payroll_runs WHERE id=1', [], '');
$nextItem = fetch_one($rollover, 'SELECT attendance_days,calculated_salary FROM payroll_items WHERE payroll_run_id=?', [(int) $nextRun['id']]);
if ($nextRun['payroll_month'] !== '2026-08-01' || $sourceStatus !== 'closed' || (float) ($nextItem['attendance_days'] ?? 0) !== 30.0 || (float) ($nextItem['calculated_salary'] ?? 0) !== 3000000.0) {
    fwrite(STDERR, "FAIL: payroll rollover is incorrect.\n");
    exit(1);
}

fwrite(STDOUT, "PASS: HR salary formula, monthly rollover, and all XLSX exports are valid.\n");
