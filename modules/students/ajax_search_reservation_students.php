<?php
declare(strict_types=1);

require_once __DIR__ . '/../../core/bootstrap.php';
require_login();
require_any_permission(['students.reservations', 'students.manage']);

header('Content-Type: application/json; charset=UTF-8');
header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');

if (!$pdo instanceof PDO) {
    http_response_code(503);
    echo json_encode(['items' => [], 'message' => 'تعذر الاتصال بقاعدة البيانات.'], JSON_UNESCAPED_UNICODE);
    exit;
}

$query = mb_substr(clean_string($_GET['q'] ?? ''), 0, 100);
$conditions = ['students.deleted_at IS NULL'];
$params = [];
if ($query !== '') {
    $conditions[] = '(students.full_name LIKE ? OR students.student_code LIKE ? OR students.guardian_phone LIKE ?)';
    $like = '%' . $query . '%';
    array_push($params, $like, $like, $like);
}

[$studentScopeSql, $studentScopeParams] = cashbox_scope_sql(
    $pdo,
    'students.school_id',
    current_user($pdo)
);
$params = array_merge($params, $studentScopeParams);
$orderBy = $query === '' ? 'students.id DESC' : 'students.full_name, students.id DESC';

try {
    $rows = fetch_all(
        $pdo,
        "SELECT students.id, students.student_code, students.full_name, students.guardian_name,
                students.guardian_phone, students.school_id, classes.stage_id, students.class_id,
                schools.name AS school_name, education_stages.name AS stage_name, classes.name AS class_name,
                (
                    SELECT GROUP_CONCAT(DISTINCT active_reservations.academic_year_id ORDER BY active_reservations.academic_year_id)
                    FROM seat_reservations AS active_reservations
                    WHERE active_reservations.student_id = students.id
                      AND active_reservations.deleted_at IS NULL
                      AND active_reservations.status <> 'cancelled'
                ) AS active_reservation_year_ids
         FROM students
         INNER JOIN schools ON schools.id = students.school_id
         INNER JOIN classes ON classes.id = students.class_id
         INNER JOIN education_stages ON education_stages.id = classes.stage_id
         WHERE " . implode(' AND ', $conditions) . $studentScopeSql . "
         ORDER BY {$orderBy}
         LIMIT 12",
        $params
    );

    $items = array_map(static fn(array $student): array => [
        'id' => (int) $student['id'],
        'code' => (string) $student['student_code'],
        'name' => (string) $student['full_name'],
        'guardian_name' => (string) ($student['guardian_name'] ?? ''),
        'guardian_phone' => (string) ($student['guardian_phone'] ?? ''),
        'school_id' => (int) $student['school_id'],
        'stage_id' => (int) $student['stage_id'],
        'class_id' => (int) $student['class_id'],
        'school_name' => (string) $student['school_name'],
        'stage_name' => (string) $student['stage_name'],
        'class_name' => (string) $student['class_name'],
        'active_reservation_year_ids' => array_values(array_filter(
            array_map('intval', explode(',', (string) ($student['active_reservation_year_ids'] ?? '')))
        )),
    ], $rows);

    echo json_encode(['items' => $items], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
} catch (Throwable $exception) {
    $reference = app_error_reference();
    app_log_throwable($exception, $reference);
    http_response_code(500);
    echo json_encode([
        'items' => [],
        'message' => 'تعذر البحث عن الطلاب. رقم المتابعة: ' . $reference,
    ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
}
