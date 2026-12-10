<?php
require_once __DIR__ . '/../../core/bootstrap.php';
require_login();
require_any_permission(['payments.view', 'payments.create', 'payments.manage', 'installments.pay', 'installments.manage']);

header('Content-Type: application/json; charset=utf-8');

if (!$pdo instanceof PDO) {
    echo json_encode(['items' => []], JSON_UNESCAPED_UNICODE);
    exit;
}

$studentId = (int) ($_GET['student_id'] ?? 0);
$requestedYearScope = (string) ($_GET['year_scope'] ?? 'current');
$yearScope = in_array($requestedYearScope, ['current', 'previous', 'future'], true)
    ? $requestedYearScope
    : 'current';
if ($studentId <= 0) {
    echo json_encode(['items' => []], JSON_UNESCAPED_UNICODE);
    exit;
}

if (!cashbox_user_can_access_student($pdo, $studentId, current_user($pdo))) {
    echo json_encode(['items' => []], JSON_UNESCAPED_UNICODE);
    exit;
}

refresh_due_installment_statuses($pdo, $studentId);

$targetAcademicYear = payment_academic_year_for_scope($pdo, $yearScope);
$items = array_map(static function (array $row): array {
    $row['status_label'] = strip_tags(status_badge($row['status']));
    return $row;
}, get_student_open_installments($pdo, $studentId, $yearScope));

echo json_encode([
    'items' => $items,
    'year_scope' => $yearScope,
    'academic_year_id' => (int) ($targetAcademicYear['id'] ?? 0),
    'academic_year_name' => (string) ($targetAcademicYear['name'] ?? ''),
], JSON_UNESCAPED_UNICODE);
