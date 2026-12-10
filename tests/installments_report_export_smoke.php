<?php
declare(strict_types=1);

date_default_timezone_set('Asia/Baghdad');

if (!class_exists(ZipArchive::class) || !in_array('sqlite', PDO::getAvailableDrivers(), true)) {
    fwrite(STDOUT, "SKIP: ZipArchive or pdo_sqlite is unavailable.\n");
    exit(0);
}

function school_system_name(PDO $pdo): string
{
    return 'مدارس زهور بغداد';
}

function fetch_all(PDO $pdo, string $sql, array $params = []): array
{
    $statement = $pdo->prepare($sql);
    $statement->execute($params);
    return $statement->fetchAll(PDO::FETCH_ASSOC);
}

function database_column_exists(PDO $pdo, string $table, string $column): bool
{
    $columns = $pdo->query('PRAGMA table_info(' . $table . ')')->fetchAll(PDO::FETCH_ASSOC);
    return in_array($column, array_column($columns, 'name'), true);
}

function student_grade_label(?string $className, ?string $stageName = null): string
{
    $className = trim((string) $className);
    return $className !== '' ? $className : (trim((string) $stageName) ?: '-');
}

require_once dirname(__DIR__) . '/includes/functions/installments_report_export_functions.php';

$pdo = new PDO('sqlite::memory:');
$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$pdo->exec("CREATE TABLE users (id INTEGER PRIMARY KEY, name TEXT);
CREATE TABLE academic_years (id INTEGER PRIMARY KEY, name TEXT, start_date TEXT, deleted_at TEXT);
CREATE TABLE schools (id INTEGER PRIMARY KEY, name TEXT, deleted_at TEXT);
CREATE TABLE education_stages (id INTEGER PRIMARY KEY, school_id INTEGER, name TEXT, sort_order INTEGER, deleted_at TEXT);
CREATE TABLE classes (id INTEGER PRIMARY KEY, school_id INTEGER, stage_id INTEGER, name TEXT, annual_fee REAL, sort_order INTEGER, deleted_at TEXT);
CREATE TABLE students (id INTEGER PRIMARY KEY, student_code TEXT, full_name TEXT, guardian_phone TEXT, status TEXT, created_at TEXT, created_by INTEGER, academic_year_id INTEGER, school_id INTEGER, stage_id INTEGER, class_id INTEGER, annual_fee REAL, deleted_at TEXT);
CREATE TABLE student_academic_records (id INTEGER PRIMARY KEY, student_id INTEGER, academic_year_id INTEGER, school_id INTEGER, stage_id INTEGER, class_id INTEGER, deleted_at TEXT);
CREATE TABLE installments (id INTEGER PRIMARY KEY, student_id INTEGER, academic_year_id INTEGER, sequence_number INTEGER, total_amount REAL, paid_amount REAL, remaining_amount REAL, due_date TEXT, status TEXT, deleted_at TEXT);
CREATE TABLE seat_reservations (id INTEGER PRIMARY KEY, reservation_code TEXT, student_id INTEGER, converted_student_id INTEGER, student_name TEXT, phone TEXT, requested_school_id INTEGER, requested_stage_id INTEGER, requested_class_id INTEGER, academic_year_id INTEGER, reservation_date TEXT, deposit_amount REAL, created_by INTEGER, status TEXT, cancellation_reason TEXT, refund_amount REAL, retained_amount REAL, cancelled_at TEXT, cancelled_by INTEGER, cancellation_voucher_id INTEGER, updated_at TEXT, deleted_at TEXT);
CREATE TABLE discounts (id INTEGER PRIMARY KEY, student_id INTEGER, installment_id INTEGER, seat_reservation_id INTEGER, amount REAL, status TEXT, deleted_at TEXT);
CREATE TABLE exemptions (id INTEGER PRIMARY KEY, student_id INTEGER, installment_id INTEGER, amount REAL, status TEXT, deleted_at TEXT);
CREATE TABLE payments (id INTEGER PRIMARY KEY, student_id INTEGER, seat_reservation_id INTEGER, received_by_user_id INTEGER, total_amount REAL, payment_date TEXT, payment_status TEXT, deleted_at TEXT);
CREATE TABLE payment_allocations (id INTEGER PRIMARY KEY, payment_id INTEGER, installment_id INTEGER, allocated_amount REAL, deleted_at TEXT);
CREATE TABLE vouchers (id INTEGER PRIMARY KEY, voucher_number TEXT);
INSERT INTO users VALUES (1, 'موظف القبول');
INSERT INTO users VALUES (2, 'مدير الإلغاء');
INSERT INTO users VALUES (3, 'موظف الاستلام');
INSERT INTO academic_years VALUES (2, '2026-2027', '2026-09-01', NULL);
INSERT INTO schools VALUES (1, 'ابتدائي بنين', NULL);
INSERT INTO education_stages VALUES (1, 1, 'الثاني الابتدائي', 2, NULL);
INSERT INTO education_stages VALUES (2, 1, 'المرحلة الابتدائية - بنين', 1, NULL);
INSERT INTO classes VALUES (1, 1, 2, 'الأول الابتدائي', 1000000, 1, NULL);
INSERT INTO students VALUES (1, 'STU-2026-000001', 'طالب اختبار رباعي الاسم', '07701234567', 'active', '2026-07-20 10:00:00', 1, 2, 1, 1, 1, 1000000, NULL);
INSERT INTO student_academic_records VALUES (1, 1, 2, 1, 1, 1, NULL);
INSERT INTO seat_reservations VALUES (1, 'RSV-2026-000001', 1, NULL, 'طالب اختبار رباعي الاسم', '07701234567', 1, 1, 1, 2, '2026-07-21', 800000, 1, 'confirmed', NULL, 0, 0, NULL, NULL, NULL, '2026-07-21 10:00:00', NULL);
INSERT INTO seat_reservations VALUES (2, 'RSV-2026-000002', 1, NULL, 'طالب اختبار رباعي الاسم', '07701234567', 1, 1, 1, 2, '2026-07-19', 200000, 1, 'cancelled', 'انتقال الطالب إلى مدرسة أخرى', 100000, 100000, '2026-07-21 12:30:00', 2, 7, '2026-07-21 12:30:00', NULL);
INSERT INTO vouchers VALUES (7, 'REV-2026-000007');
INSERT INTO installments VALUES (1, 1, 2, 1, 400000, 400000, 0, '2026-09-01', 'paid', NULL), (2, 1, 2, 2, 400000, 400000, 0, '2026-10-01', 'paid', NULL);
INSERT INTO discounts VALUES (1, 1, NULL, 1, 100000, 'approved', NULL);
INSERT INTO exemptions VALUES (1, 1, 2, 100000, 'approved', NULL);");
$pdo->exec("INSERT INTO payments VALUES (1, 1, 1, 3, 800000, '2026-07-21', 'completed', NULL);
INSERT INTO payment_allocations VALUES (1, 1, 1, 400000, NULL);
INSERT INTO payment_allocations VALUES (2, 1, 2, 400000, NULL);");

$collectedRows = installments_export_collect_rows($pdo, [1]);
if (count($collectedRows) !== 1 || ($collectedRows[0]['admission_employee'] ?? '') !== 'موظف الاستلام' || empty($collectedRows[0]['is_complete'])) {
    throw new RuntimeException('تجميع بيانات الطالب والحجز والسداد الكامل من قاعدة البيانات غير صحيح.');
}
if (abs((float) ($collectedRows[0]['installment_amounts'][1] ?? 0) - 800000) > 0.001
    || abs((float) ($collectedRows[0]['installment_amounts'][2] ?? 0)) > 0.001) {
    throw new RuntimeException('عملية القبض الواحدة يجب أن تظهر دفعة مستقلة ولا تتجزأ حسب الأقساط المخصصة لها.');
}
if (($collectedRows[0]['stage_label'] ?? '') !== 'الأول الابتدائي') {
    throw new RuntimeException('تقرير الأقساط لا يعتمد الصف الصحيح عند اختلاف stage_id القديم للطالب.');
}
$paidFilteredRows = installments_export_collect_rows($pdo, [1], 0, 0, [
    'academic_year_id' => 2,
    'status' => 'paid',
    'due_from' => '2026-09-01',
    'due_to' => '2026-09-30',
]);
if (count($paidFilteredRows) !== 1) {
    throw new RuntimeException('فلترة تصدير الأقساط حسب السنة والحالة وتاريخ الاستحقاق لا تعمل.');
}
$unpaidFilteredRows = installments_export_collect_rows($pdo, [1], 0, 0, [
    'academic_year_id' => 2,
    'status' => 'unpaid',
]);
if ($unpaidFilteredRows !== []) {
    throw new RuntimeException('تصدير الأقساط يتضمن طالباً لا يطابق حالة القسط المحددة.');
}
$pdo->exec('DELETE FROM student_academic_records');
$fallbackRows = installments_export_collect_rows($pdo, [1]);
if (count($fallbackRows) !== 1 || (int) $fallbackRows[0]['student_id'] !== 1) {
    throw new RuntimeException('لم يتم تضمين الطالب عند غياب سجل السنة الأكاديمي المساند.');
}

$row = installments_export_finalize_row([
    'student_id' => 1,
    'academic_year_name' => '2026-2027',
    'academic_year_id' => 2,
    'academic_year_start' => '2026-09-01',
    'student_current_year_id' => 2,
    'student_status' => 'active',
    'school_name' => 'ابتدائي بنين',
    'stage_name' => 'المرحلة الابتدائية',
    'class_name' => 'الأول الابتدائي',
    'full_name' => 'طالب اختبار رباعي الاسم',
    'guardian_phone' => '07701234567',
    'reservation_date' => '2026-07-21',
    'admission_employee' => 'موظف الاستلام',
    'stored_annual_fee' => 1000000,
    'class_annual_fee' => 1000000,
    'discount' => 100000,
    'initial_discount' => 100000,
    'extinguishment' => 100000,
    'installments' => [
        ['sequence_number' => 1, 'total_amount' => 400000, 'paid_amount' => 400000, 'remaining_amount' => 0],
        ['sequence_number' => 2, 'total_amount' => 400000, 'paid_amount' => 400000, 'remaining_amount' => 0],
    ],
]);

if (abs((float) $row['tuition_fee'] - 1000000) > 0.001 || abs((float) $row['payment_ratio'] - 1.0) > 0.0001 || empty($row['is_complete'])) {
    throw new RuntimeException('احتساب السداد الكامل أو التسوية غير صحيح.');
}
if (abs((float) $row['total_received'] - 800000) > 0.001 || abs((float) $row['extinguishment'] - 100000) > 0.001) {
    throw new RuntimeException('تجميع المقبوضات أو الإطفاء غير صحيح.');
}

$separatePaymentsRow = installments_export_finalize_row([
    'student_id' => 9,
    'academic_year_id' => 2,
    'academic_year_start' => '2026-09-01',
    'student_current_year_id' => 2,
    'student_status' => 'active',
    'school_name' => 'ابتدائي بنين',
    'stage_name' => 'المرحلة الابتدائية',
    'class_name' => 'الأول الابتدائي',
    'full_name' => 'طالب دفعات مستقلة اختبار',
    'guardian_phone' => '07700000000',
    'stored_annual_fee' => 500000,
    'class_annual_fee' => 500000,
    'installments' => [
        ['sequence_number' => 1, 'total_amount' => 500000, 'paid_amount' => 250000, 'remaining_amount' => 250000],
    ],
    'payment_events' => [
        ['payment_id' => 11, 'payment_date' => '2026-09-01', 'payment_created_at' => '2026-09-01 09:00:00', 'paid_amount' => 100000],
        ['payment_id' => 12, 'payment_date' => '2026-09-03', 'payment_created_at' => '2026-09-03 10:00:00', 'paid_amount' => 150000],
    ],
]);
if (abs((float) ($separatePaymentsRow['installment_amounts'][1] ?? 0) - 100000) > 0.001
    || abs((float) ($separatePaymentsRow['installment_amounts'][2] ?? 0) - 150000) > 0.001
    || abs((float) ($separatePaymentsRow['total_received'] ?? 0) - 250000) > 0.001) {
    throw new RuntimeException('دفعات الطالب المنفصلة اندمجت بدلاً من عرض كل عملية قبض في عمود مستقل.');
}

$partialPlannedInstallmentRow = installments_export_finalize_row([
    'student_id' => 10,
    'academic_year_id' => 2,
    'academic_year_start' => '2026-09-01',
    'student_current_year_id' => 2,
    'student_status' => 'active',
    'school_name' => 'ابتدائي بنين',
    'stage_name' => 'المرحلة الابتدائية',
    'class_name' => 'الأول الابتدائي',
    'full_name' => 'طالب قسط جزئي اختبار',
    'guardian_phone' => '07700000001',
    'stored_annual_fee' => 350000,
    'class_annual_fee' => 350000,
    'installments' => [
        ['sequence_number' => 1, 'total_amount' => 50000, 'paid_amount' => 10000, 'remaining_amount' => 40000],
    ],
    'payment_events' => [
        ['payment_id' => 21, 'payment_date' => '2026-09-01', 'payment_created_at' => '2026-09-01 09:00:00', 'paid_amount' => 10000],
    ],
]);
if (abs((float) ($partialPlannedInstallmentRow['installment_amounts'][1] ?? 0) - 10000) > 0.001
    || abs((float) ($partialPlannedInstallmentRow['total_received'] ?? 0) - 10000) > 0.001) {
    throw new RuntimeException('المبلغ المقبوض الجزئي يجب أن يظهر قسطاً مستقلاً بقيمته الفعلية في الكشف.');
}

$thirteenPaymentRow = array_merge($separatePaymentsRow, [
    'academic_year_name' => '2026-2027',
    'reservation_date' => '2026-08-20',
    'admission_employee' => 'موظف الاستلام',
    'installment_amounts' => array_fill(1, 13, 10000),
    'total_received' => 130000,
]);
$dynamicSheet = installments_export_sheet_xml($pdo, 'اختبار الدفعات المستقلة', [$thirteenPaymentRow]);
if (!str_contains($dynamicSheet, 'القسط رقم 13') || !str_contains($dynamicSheet, '<dimension ref="A1:AA7"/>')) {
    throw new RuntimeException('تقرير Excel لا يوسّع أعمدة الدفعات عند وجود أكثر من 12 عملية قبض مستقلة.');
}

$outstandingRow = array_merge($row, [
    'student_id' => 2,
    'full_name' => 'طالب حالي غير مكتمل',
    'remaining_amount' => 200000,
    'payment_ratio' => 0.8,
    'is_complete' => false,
]);
$previousRow = array_merge($row, [
    'student_id' => 3,
    'academic_year_id' => 1,
    'academic_year_name' => '2025-2026',
    'academic_year_start' => '2025-09-01',
    'student_current_year_id' => 2,
]);
$futureReservationRow = array_merge($outstandingRow, [
    'student_id' => 4,
    'full_name' => 'طالب حاجز للسنة القادمة',
    'academic_year_id' => 3,
    'academic_year_name' => '2027-2028',
    'academic_year_start' => '2027-09-01',
]);
$partitions = installments_export_partition_rows(
    [$row, $outstandingRow, $previousRow, $futureReservationRow],
    2,
    '2026-09-01'
);
if (count($partitions['completed']) !== 1
    || count($partitions['current']) !== 1
    || count($partitions['future']) !== 1
    || count($partitions['previous']) !== 1
    || (int) $partitions['completed'][0]['student_id'] !== (int) $row['student_id']
    || (int) $partitions['current'][0]['student_id'] !== 2
    || (int) $partitions['future'][0]['student_id'] !== 4) {
    throw new RuntimeException('تصنيف الطلاب بين السنوات الحالية والقادمة والسابقة والحجوزات المكتملة ليس حصرياً.');
}

$cancelledRows = installments_export_collect_cancelled_reservations($pdo, [1]);
if (count($cancelledRows) !== 1
    || ($cancelledRows[0]['reservation_code'] ?? '') !== 'RSV-2026-000002'
    || abs((float) ($cancelledRows[0]['collected_amount'] ?? 0) - 200000) > 0.001
    || abs((float) ($cancelledRows[0]['refund_amount'] ?? 0) - 100000) > 0.001
    || abs((float) ($cancelledRows[0]['retained_amount'] ?? 0) - 100000) > 0.001) {
    throw new RuntimeException('تجميع بيانات الحجوزات الملغية والاسترجاع والاستقطاع غير صحيح.');
}

$file = installments_export_create_xlsx($pdo, [
    'current_year_name' => '2026-2027',
    'current' => [$row],
    'future' => [$futureReservationRow],
    'previous' => [array_merge($row, ['academic_year_name' => '2025-2026'])],
    'completed' => [$row],
    'cancelled' => $cancelledRows,
]);
$zip = new ZipArchive();
if ($zip->open($file) !== true) {
    throw new RuntimeException('ملف Excel الناتج غير صالح.');
}
$required = [
    '[Content_Types].xml', 'xl/workbook.xml', 'xl/styles.xml',
    'xl/worksheets/sheet1.xml', 'xl/worksheets/sheet2.xml', 'xl/worksheets/sheet3.xml',
    'xl/worksheets/sheet4.xml', 'xl/worksheets/sheet5.xml',
];
foreach ($required as $entry) {
    if ($zip->locateName($entry) === false) {
        throw new RuntimeException('ملف Excel يفتقد المكوّن: ' . $entry);
    }
}
$workbook = (string) $zip->getFromName('xl/workbook.xml');
$sheetOne = (string) $zip->getFromName('xl/worksheets/sheet1.xml');
$sheetTwo = (string) $zip->getFromName('xl/worksheets/sheet2.xml');
$sheetFive = (string) $zip->getFromName('xl/worksheets/sheet5.xml');
if (!str_contains($workbook, 'طلاب السنة الحالية') || !str_contains($workbook, 'طلاب السنوات القادمة') || !str_contains($workbook, 'طلاب السنوات السابقة') || !str_contains($workbook, 'حجوزات مكتملة') || !str_contains($workbook, 'الحجوزات الملغية')) {
    throw new RuntimeException('أسماء أوراق Excel المطلوبة غير موجودة.');
}
foreach (['RSV-2026-000002', 'المبلغ المسترجع', 'المبلغ المستقطع', 'انتقال الطالب إلى مدرسة أخرى', 'REV-2026-000007'] as $needle) {
    if (!str_contains($sheetFive, $needle)) {
        throw new RuntimeException('بيانات شيت الحجوزات الملغية غير موجودة: ' . $needle);
    }
}
foreach (['طلاب السنوات الدراسية القادمة', 'طالب حاجز للسنة القادمة', '2027-2028'] as $needle) {
    if (!str_contains($sheetTwo, $needle)) {
        throw new RuntimeException('بيانات شيت طلاب السنوات القادمة غير موجودة: ' . $needle);
    }
}
foreach (['السنة الدراسية', '2026-2027', 'قيمة القسط الدراسي', 'قيمة القسط حسب الخطة', 'القسط الثاني عشر', 'موظف الاستلام', 'نسبة السداد', '<dimension ref="A1:Z7"/>'] as $needle) {
    if (!str_contains($sheetOne, $needle)) {
        throw new RuntimeException('محتوى Excel المطلوب غير موجود: ' . $needle);
    }
}
if (str_contains($sheetOne, 'رصيد المحفظة')) {
    throw new RuntimeException('عمود رصيد المحفظة ما زال موجوداً في تقرير الأقساط.');
}
if (str_contains($sheetOne, '<f>')) {
    throw new RuntimeException('يجب أن يحتوي التصدير على قيم مالية جاهزة دون صيغ قد يحذفها Excel أثناء الإصلاح.');
}
$filterPosition = strpos($sheetOne, '<autoFilter');
$mergesPosition = strpos($sheetOne, '<mergeCells');
if ($filterPosition === false || $mergesPosition === false || $filterPosition > $mergesPosition) {
    throw new RuntimeException('ترتيب عناصر ورقة Excel غير متوافق مع SpreadsheetML.');
}
$zip->close();
copy($file, sys_get_temp_dir() . '/installments-report-smoke.xlsx');
@unlink($file);

fwrite(STDOUT, "PASS: five-sheet installments workbook is valid and separates future-year students.\n");
fwrite(STDOUT, sys_get_temp_dir() . "/installments-report-smoke.xlsx\n");
