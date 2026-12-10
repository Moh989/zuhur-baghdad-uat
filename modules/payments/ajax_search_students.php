<?php
require_once __DIR__ . '/../../core/bootstrap.php';
require_login();
require_any_permission(['payments.view', 'payments.create', 'payments.manage', 'installments.pay', 'installments.manage']);

header('Content-Type: application/json; charset=utf-8');

if (!$pdo instanceof PDO) {
    echo json_encode(['items' => []], JSON_UNESCAPED_UNICODE);
    exit;
}

$query = clean_string($_GET['q'] ?? '');
$requestedYearScope = (string) ($_GET['year_scope'] ?? 'current');
$yearScope = in_array($requestedYearScope, ['current', 'previous', 'future'], true)
    ? $requestedYearScope
    : 'current';
if (mb_strlen($query) < 2) {
    echo json_encode(['items' => []], JSON_UNESCAPED_UNICODE);
    exit;
}

$like = '%' . $query . '%';
$targetAcademicYear = payment_academic_year_for_scope($pdo, $yearScope);
$installmentYearSql = '';
$installmentYearParams = [];
if (!empty($targetAcademicYear['id'])) {
    $installmentYearSql = ' AND installments.academic_year_id = ?';
    $installmentYearParams[] = (int) $targetAcademicYear['id'];
} else {
    $installmentYearSql = ' AND 1 = 0';
}

[$studentScopeSql, $studentScopeParams] = cashbox_scope_sql($pdo, 'students.school_id', current_user($pdo));
$rows = fetch_all(
    $pdo,
    "SELECT students.id AS student_id, students.student_code, students.full_name AS student_name,
            schools.name AS school, education_stages.name AS stage, classes.name AS class,
            students.guardian_name, students.guardian_phone
     FROM students
     INNER JOIN schools ON schools.id = students.school_id
     INNER JOIN classes ON classes.id = students.class_id
     INNER JOIN education_stages ON education_stages.id = classes.stage_id
     WHERE students.deleted_at IS NULL
       AND (students.full_name LIKE ? OR students.student_code LIKE ? OR students.guardian_phone LIKE ?)
       AND EXISTS (
           SELECT 1
           FROM installments
           WHERE installments.student_id = students.id
             AND installments.deleted_at IS NULL
             AND installments.remaining_amount > 0
             AND installments.status NOT IN ('void','full_exempt')
             {$installmentYearSql}
       )" . $studentScopeSql . "
     ORDER BY students.full_name
     LIMIT 12",
    array_merge([$like, $like, $like], $installmentYearParams, $studentScopeParams)
);

echo json_encode([
    'items' => $rows,
    'year_scope' => $yearScope,
    'academic_year_id' => (int) ($targetAcademicYear['id'] ?? 0),
    'academic_year_name' => (string) ($targetAcademicYear['name'] ?? ''),
], JSON_UNESCAPED_UNICODE);
