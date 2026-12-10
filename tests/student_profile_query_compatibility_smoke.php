<?php
declare(strict_types=1);

if (!in_array('sqlite', PDO::getAvailableDrivers(), true)) {
    fwrite(STDOUT, "SKIP: pdo_sqlite is unavailable.\n");
    exit(0);
}

function fetch_one(PDO $pdo, string $sql, array $params = []): ?array
{
    $statement = $pdo->prepare($sql);
    $statement->execute($params);
    $row = $statement->fetch(PDO::FETCH_ASSOC);
    return $row === false ? null : $row;
}

function fetch_all(PDO $pdo, string $sql, array $params = []): array
{
    $statement = $pdo->prepare($sql);
    $statement->execute($params);
    return $statement->fetchAll(PDO::FETCH_ASSOC);
}

require_once dirname(__DIR__) . '/includes/functions/student_profile_functions.php';

$pdo = new PDO('sqlite::memory:');
$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$pdo->exec(
    "CREATE TABLE schools (id INTEGER PRIMARY KEY, name TEXT);
     CREATE TABLE education_stages (id INTEGER PRIMARY KEY, name TEXT);
     CREATE TABLE classes (id INTEGER PRIMARY KEY, school_id INTEGER, stage_id INTEGER, name TEXT);
     CREATE TABLE academic_years (id INTEGER PRIMARY KEY, name TEXT, start_date TEXT);
     CREATE TABLE students (
        id INTEGER PRIMARY KEY, student_code TEXT, full_name TEXT, guardian_phone TEXT,
        school_id INTEGER, stage_id INTEGER, class_id INTEGER, academic_year_id INTEGER,
        deleted_at TEXT
     );
     CREATE TABLE student_academic_records (
        id INTEGER PRIMARY KEY, student_id INTEGER, academic_year_id INTEGER, school_id INTEGER,
        stage_id INTEGER, class_id INTEGER, result TEXT, promoted_to_academic_year_id INTEGER,
        promoted_to_class_id INTEGER, promoted_at TEXT, deleted_at TEXT
     );
     INSERT INTO schools VALUES (1, 'ابتدائي بنين');
     INSERT INTO education_stages VALUES (1, 'الثاني الابتدائي');
     INSERT INTO education_stages VALUES (2, 'المرحلة الابتدائية - بنين');
     INSERT INTO classes VALUES (1, 1, 2, 'الأول الابتدائي');
     INSERT INTO academic_years VALUES (1, '2025-2026', '2025-09-01');
     INSERT INTO students VALUES (1, 'STU-1', 'طالب اختبار رباعي الاسم', '07701234567', 1, 1, 1, 1, NULL);
     INSERT INTO students VALUES (2, 'STU-2', 'طالب قديم ناقص الصف', '07701234568', 1, 1, 99, 1, NULL);
     INSERT INTO student_academic_records VALUES (1, 1, 1, 1, 1, 1, 'active', NULL, NULL, NULL, NULL);
     INSERT INTO student_academic_records VALUES (2, 2, 1, 1, 1, 99, 'active', NULL, NULL, NULL, NULL);"
);

$linkedStudent = student_profile_find($pdo, 1);
if (!$linkedStudent
    || ($linkedStudent['class_name'] ?? '') !== 'الأول الابتدائي'
    || ($linkedStudent['stage_name'] ?? '') !== 'المرحلة الابتدائية - بنين') {
    throw new RuntimeException('ملف الطالب لا يعتمد المرحلة الصحيحة من الصف.');
}

$legacyStudent = student_profile_find($pdo, 2);
if (!$legacyStudent || ($legacyStudent['stage_name'] ?? '') !== 'الثاني الابتدائي') {
    throw new RuntimeException('ملف الطالب القديم لا يعمل عند فقدان ربط الصف.');
}

$records = student_profile_academic_records($pdo, 2);
if (count($records) !== 1 || ($records[0]['stage_name'] ?? '') !== 'الثاني الابتدائي') {
    throw new RuntimeException('السجل الأكاديمي القديم لا يعمل عند فقدان ربط الصف.');
}

fwrite(STDOUT, "PASS: student profiles support corrected and legacy class links.\n");
