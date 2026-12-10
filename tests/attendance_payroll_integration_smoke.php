<?php
declare(strict_types=1);

define('BASE_PATH', dirname(__DIR__));
define('APP_NAME', 'مدارس زهور بغداد');
define('APP_CURRENCY', 'د.ع');

require BASE_PATH . '/core/functions.php';
require BASE_PATH . '/includes/functions/hr_functions.php';
require BASE_PATH . '/includes/functions/attendance_functions.php';

if (!in_array('sqlite', PDO::getAvailableDrivers(), true)) {
    fwrite(STDOUT, "SKIP: SQLite is unavailable.\n");
    exit(0);
}

$pdo = new PDO('sqlite::memory:');
$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
if (method_exists($pdo, 'createFunction')) {
    $pdo->createFunction('NOW', static fn(): string => '2026-07-07 18:00:00');
} else {
    @$pdo->sqliteCreateFunction('NOW', static fn(): string => '2026-07-07 18:00:00');
}

$pdo->exec('CREATE TABLE employees (id INTEGER PRIMARY KEY,employee_code TEXT,biometric_code TEXT,employee_type TEXT,hire_date TEXT,first_shift_start TEXT,first_shift_end TEXT,second_shift_start TEXT,second_shift_end TEXT)');
$pdo->exec('CREATE TABLE employee_work_schedules (id INTEGER PRIMARY KEY AUTOINCREMENT,employee_id INTEGER,weekday INTEGER,is_working INTEGER,required_shifts INTEGER,first_shift_start TEXT,first_shift_end TEXT,second_shift_start TEXT,second_shift_end TEXT,created_at TEXT,updated_at TEXT,UNIQUE(employee_id,weekday))');
$pdo->exec('CREATE TABLE hr_holidays (id INTEGER PRIMARY KEY,holiday_date TEXT,name TEXT,notes TEXT,created_by INTEGER,created_at TEXT,updated_at TEXT,deleted_at TEXT)');
$pdo->exec('CREATE TABLE employee_leaves (id INTEGER PRIMARY KEY,employee_id INTEGER,date_from TEXT,date_to TEXT,leave_type TEXT,status TEXT,notes TEXT,created_by INTEGER,approved_by INTEGER,created_at TEXT,updated_at TEXT,deleted_at TEXT)');
$pdo->exec('CREATE TABLE employee_attendance_days (id INTEGER PRIMARY KEY,employee_id INTEGER,attendance_date TEXT,first_in TEXT,last_out TEXT,span_minutes INTEGER,punches_count INTEGER,attendance_status TEXT,created_at TEXT,updated_at TEXT)');
$pdo->exec('CREATE TABLE payroll_attendance_snapshots (id INTEGER PRIMARY KEY AUTOINCREMENT,payroll_run_id INTEGER,employee_id INTEGER,source TEXT,scheduled_days REAL,present_days REAL,calculated_absence_days REAL,applied_absence_days REAL,paid_leave_days REAL,unpaid_leave_days REAL,holiday_days REAL,incomplete_days REAL,details_json TEXT,created_at TEXT,updated_at TEXT,UNIQUE(payroll_run_id,employee_id))');

$employees = [
    ['id' => 1, 'employee_code' => 'EMP-1', 'biometric_code' => '11', 'employee_type' => 'teaching', 'hire_date' => '2026-01-01'],
    ['id' => 2, 'employee_code' => 'EMP-2', 'biometric_code' => '22', 'employee_type' => 'driver', 'hire_date' => '2026-01-01'],
    ['id' => 3, 'employee_code' => 'EMP-3', 'biometric_code' => '', 'employee_type' => 'teaching', 'hire_date' => '2026-01-01'],
];
foreach ($employees as $employee) {
    $pdo->prepare('INSERT INTO employees (id,employee_code,biometric_code,employee_type,hire_date) VALUES (?,?,?,?,?)')
        ->execute([$employee['id'], $employee['employee_code'], $employee['biometric_code'], $employee['employee_type'], $employee['hire_date']]);
}

$schedule = $pdo->prepare('INSERT INTO employee_work_schedules (employee_id,weekday,is_working,required_shifts,created_at) VALUES (?,?,?,?,NOW())');
foreach (range(1, 7) as $weekday) {
    $schedule->execute([1, $weekday, 1, 1]);
    $schedule->execute([2, $weekday, $weekday === 1 ? 1 : 0, 2]);
    $schedule->execute([3, $weekday, $weekday === 2 ? 1 : 0, 1]);
}

$pdo->exec("INSERT INTO hr_holidays VALUES (1,'2026-07-02','عطلة اختبار',NULL,1,'2026-07-01',NULL,NULL)");
$pdo->exec("INSERT INTO employee_leaves VALUES (1,1,'2026-07-03','2026-07-03','paid','approved',NULL,1,1,'2026-07-01',NULL,NULL)");
$pdo->exec("INSERT INTO employee_leaves VALUES (2,1,'2026-07-04','2026-07-04','unpaid','approved',NULL,1,1,'2026-07-01',NULL,NULL)");
$pdo->exec("INSERT INTO employee_attendance_days VALUES (1,1,'2026-07-01','2026-07-01 08:00:00','2026-07-01 15:00:00',420,2,'present','2026-07-01',NULL)");
$pdo->exec("INSERT INTO employee_attendance_days VALUES (2,1,'2026-07-06','2026-07-06 08:00:00',NULL,0,1,'incomplete','2026-07-06',NULL)");
$pdo->exec("INSERT INTO employee_attendance_days VALUES (3,1,'2026-07-07','2026-07-07 08:00:00','2026-07-07 15:00:00',420,2,'present','2026-07-07',NULL)");
$pdo->exec("INSERT INTO employee_attendance_days VALUES (4,2,'2026-07-06','2026-07-06 06:00:00','2026-07-06 09:00:00',180,2,'present','2026-07-06',NULL)");

$summaries = attendance_monthly_summaries($pdo, $employees, '2026-07-01', '2026-07-07');
$teacher = $summaries[1] ?? [];
$driver = $summaries[2] ?? [];
$unlinked = $summaries[3] ?? [];

if (
    (float) ($teacher['scheduled_days'] ?? -1) !== 6.0
    || (float) ($teacher['present_days'] ?? -1) !== 3.0
    || (float) ($teacher['absence_days'] ?? -1) !== 2.0
    || (float) ($teacher['paid_leave_days'] ?? -1) !== 1.0
    || (float) ($teacher['unpaid_leave_days'] ?? -1) !== 1.0
    || (float) ($teacher['holiday_days'] ?? -1) !== 1.0
    || (float) ($teacher['incomplete_days'] ?? -1) !== 1.0
) {
    throw new RuntimeException('احتساب حضور الكادر التدريسي غير صحيح: ' . json_encode($teacher, JSON_UNESCAPED_UNICODE));
}
if (
    (float) ($driver['present_days'] ?? -1) !== 0.5
    || (float) ($driver['absence_days'] ?? -1) !== 0.5
    || (float) ($driver['incomplete_days'] ?? -1) !== 1.0
) {
    throw new RuntimeException('احتساب شفتات السائق غير صحيح: ' . json_encode($driver, JSON_UNESCAPED_UNICODE));
}
if (!empty($unlinked['can_apply']) || (float) ($unlinked['absence_days'] ?? -1) !== 0.0) {
    throw new RuntimeException('الموظف غير المرتبط بالبصمة يجب ألا يُخصم منه تلقائياً.');
}

attendance_save_payroll_snapshot($pdo, 9, 1, 'biometric', 1.5, $teacher);
$snapshot = attendance_payroll_snapshots($pdo, 9)[1] ?? null;
if (!$snapshot || $snapshot['source'] !== 'biometric' || (float) $snapshot['calculated_absence_days'] !== 2.0 || (float) $snapshot['applied_absence_days'] !== 1.5) {
    throw new RuntimeException('حفظ لقطة البصمة مع التعديل اليدوي غير صحيح.');
}

fwrite(STDOUT, "PASS: biometric payroll handles workdays, holidays, leaves, absence, incomplete punches, driver shifts, and manual review.\n");
