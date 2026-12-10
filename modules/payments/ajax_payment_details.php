<?php
require_once __DIR__ . '/../../core/bootstrap.php';
require_login();
require_payment_permission('payments.view');

header('Content-Type: application/json; charset=utf-8');

if (!$pdo instanceof PDO) {
    echo json_encode(['success' => false, 'message' => 'تعذر الاتصال بقاعدة البيانات.'], JSON_UNESCAPED_UNICODE);
    exit;
}

$paymentId = (int) ($_GET['id'] ?? 0);
$payment = $paymentId > 0 ? get_payment($pdo, $paymentId) : null;
if (!$payment) {
    echo json_encode(['success' => false, 'message' => 'المدفوعة غير موجودة.'], JSON_UNESCAPED_UNICODE);
    exit;
}

if (!cashbox_user_can_access_student($pdo, (int) ($payment['student_id'] ?? 0), current_user($pdo))) {
    echo json_encode(['success' => false, 'message' => 'ليست لديك صلاحية لعرض هذه المدفوعة.'], JSON_UNESCAPED_UNICODE);
    exit;
}

echo json_encode([
    'success' => true,
    'payment' => $payment,
    'allocations' => get_payment_allocations($pdo, $paymentId),
], JSON_UNESCAPED_UNICODE);
