<?php
require_once __DIR__ . '/../../core/bootstrap.php';
require_login();
require_payment_permission('payments.view');

header('Content-Type: application/json; charset=utf-8');

if (!$pdo instanceof PDO) {
    echo json_encode(['success' => false, 'message' => 'تعذر الاتصال بقاعدة البيانات.'], JSON_UNESCAPED_UNICODE);
    exit;
}

$payments = fetch_payments($pdo, $_GET);
$rows = '';
foreach ($payments as $payment) {
    $rows .= payment_table_row($payment);
}

if ($rows === '') {
    $rows = '<tr><td colspan="8"><div class="empty-state">لا توجد مدفوعات مطابقة.</div></td></tr>';
}

echo json_encode(['success' => true, 'html' => $rows, 'count' => count($payments)], JSON_UNESCAPED_UNICODE);
