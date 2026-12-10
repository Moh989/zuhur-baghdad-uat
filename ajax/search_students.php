<?php
require_once __DIR__ . '/../core/bootstrap.php';
require_login();

header('Content-Type: application/json; charset=utf-8');

if (!$pdo instanceof PDO) {
    echo json_encode(['items' => []], JSON_UNESCAPED_UNICODE);
    exit;
}

$query = clean_string($_GET['q'] ?? '');
if (mb_strlen($query) < 2) {
    echo json_encode(['items' => []], JSON_UNESCAPED_UNICODE);
    exit;
}

$like = '%' . $query . '%';
[$studentScopeSql, $studentScopeParams] = cashbox_scope_sql($pdo, 'students.school_id', current_user($pdo));
$rows = fetch_all(
    $pdo,
    "SELECT students.id, students.student_code, students.full_name, students.guardian_phone, schools.name AS school_name
     FROM students
     LEFT JOIN schools ON schools.id = students.school_id
     WHERE students.deleted_at IS NULL
       AND (students.full_name LIKE ? OR students.student_code LIKE ? OR students.guardian_phone LIKE ?)" . $studentScopeSql . "
     ORDER BY students.full_name
     LIMIT 8",
    array_merge([$like, $like, $like], $studentScopeParams)
);

echo json_encode(['items' => $rows], JSON_UNESCAPED_UNICODE);
