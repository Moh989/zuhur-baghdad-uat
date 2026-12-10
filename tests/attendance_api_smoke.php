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
    $pdo->createFunction('NOW', static fn(): string => '2026-07-21 16:00:00');
} else {
    @$pdo->sqliteCreateFunction('NOW', static fn(): string => '2026-07-21 16:00:00');
}
$pdo->exec("CREATE TABLE employees (id INTEGER PRIMARY KEY,employee_code TEXT,biometric_code TEXT,status TEXT,deleted_at TEXT)");
$pdo->exec("CREATE TABLE attendance_devices (id INTEGER PRIMARY KEY,name TEXT,device_code TEXT,token_hash TEXT,building_id INTEGER,employee_group TEXT,allowed_ip TEXT,timezone TEXT,status TEXT,last_seen_at TEXT,last_ip TEXT,updated_at TEXT,deleted_at TEXT)");
$pdo->exec("CREATE TABLE attendance_raw_events (id INTEGER PRIMARY KEY AUTOINCREMENT,device_id INTEGER,external_event_id TEXT,employee_id INTEGER,employee_code TEXT,biometric_code TEXT,event_at TEXT,event_type TEXT,verification_method TEXT,raw_payload TEXT,processing_status TEXT,error_message TEXT,received_at TEXT,processed_at TEXT,created_at TEXT,updated_at TEXT,UNIQUE(device_id,external_event_id))");
$pdo->exec("CREATE TABLE employee_attendance_days (id INTEGER PRIMARY KEY AUTOINCREMENT,employee_id INTEGER,attendance_date TEXT,first_in_event_id INTEGER,last_out_event_id INTEGER,first_in TEXT,first_in_device_id INTEGER,last_out TEXT,last_out_device_id INTEGER,span_minutes INTEGER,punches_count INTEGER,ignored_punches_count INTEGER,attendance_status TEXT,created_at TEXT,updated_at TEXT,UNIQUE(employee_id,attendance_date))");

$token = 'zb_att_' . str_repeat('a', 64);
$token2 = 'zb_att_' . str_repeat('b', 64);
$pdo->prepare("INSERT INTO attendance_devices VALUES (1,'حاسبة اختبار','TEST-PC',?,NULL,'all',NULL,'Asia/Baghdad','active',NULL,NULL,NULL,NULL)")->execute([hash('sha256', $token)]);
$pdo->prepare("INSERT INTO attendance_devices VALUES (2,'جهاز المبنى الثاني','TEST-PC-2',?,NULL,'all',NULL,'Asia/Baghdad','active',NULL,NULL,NULL,NULL)")->execute([hash('sha256', $token2)]);
$pdo->exec("INSERT INTO employees VALUES (7,'EMP-7','25','active',NULL)");
$_SERVER['REMOTE_ADDR'] = '127.0.0.1';
$device = attendance_authenticate_device($pdo, $token);
$device2 = attendance_authenticate_device($pdo, $token2);
$events = [
    ['event_id' => '1001', 'biometric_code' => '25', 'timestamp' => '2026-07-21T08:03:12+03:00', 'type' => 'in'],
    ['event_id' => '1003', 'employee_code' => '25', 'timestamp' => '2026-07-21T12:00:00+03:00', 'type' => 'auto'],
];
$first = attendance_ingest_events($pdo, $device, $events);
$second = attendance_ingest_events($pdo, $device, $events);
$otherDevice = attendance_ingest_events($pdo, $device2, [
    ['event_id' => '2001', 'biometric_code' => '25', 'timestamp' => '2026-07-21T15:11:40+03:00', 'type' => 'auto'],
]);
$processed = attendance_process_pending($pdo, 100);
$day = fetch_one($pdo, 'SELECT * FROM employee_attendance_days WHERE employee_id=7 AND attendance_date=?', ['2026-07-21']);

if ((int) $first['accepted'] !== 2 || (int) $second['duplicates'] !== 2 || (int) $otherDevice['accepted'] !== 1 || (int) $processed['processed'] !== 3) {
    fwrite(STDERR, "FAIL: attendance ingestion or idempotency is incorrect.\n");
    exit(1);
}
if (!$day || $day['first_in'] !== '2026-07-21 08:03:12' || $day['last_out'] !== '2026-07-21 15:11:40' || (int) $day['span_minutes'] !== 428 || (int) $day['punches_count'] !== 3 || (int) $day['ignored_punches_count'] !== 1 || (int) $day['first_in_device_id'] !== 1 || (int) $day['last_out_device_id'] !== 2 || $day['attendance_status'] !== 'present') {
    fwrite(STDERR, "FAIL: attendance daily summary is incorrect.\n");
    exit(1);
}
if (attendance_normalize_event_type('check-out') !== 'out' || attendance_event_datetime('1784610000000') === '') {
    fwrite(STDERR, "FAIL: attendance normalization is incorrect.\n");
    exit(1);
}

fwrite(STDOUT, "PASS: attendance authentication, ingestion, idempotency, processing, and daily summary are valid.\n");
