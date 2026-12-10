<?php
require_once __DIR__ . '/../../core/bootstrap.php';
require_login();
require_payment_permission('payments.edit');

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    redirect('modules/payments/index.php');
}

require_csrf();

if (!$pdo instanceof PDO) {
    set_flash('danger', $databaseError ?: 'تعذر الاتصال بقاعدة البيانات.');
    redirect('modules/payments/index.php');
}

$paymentId = (int) ($_POST['payment_id'] ?? 0);

try {
    $allowOverpayment = !empty($_POST['allow_overpayment']) && (can('payments.approve_overpayment') || can('payments.manage'));
    $studentId = (int) ($_POST['student_id'] ?? 0);
    if (!cashbox_user_can_access_student($pdo, $studentId, current_user($pdo))) {
        throw new RuntimeException('لا تملك صلاحية تعديل مدفوعة هذا الطالب لأنه خارج الصندوق/المدرسة المخصصة لك.');
    }
    update_payment_transaction($pdo, $paymentId, [
        'student_id' => $studentId,
        'payer_name' => clean_string($_POST['payer_name'] ?? ''),
        'payer_relation' => clean_string($_POST['payer_relation'] ?? ''),
        'payment_method' => $_POST['payment_method'] ?? 'cash',
        'total_amount' => normalize_amount($_POST['total_amount'] ?? 0),
        'payment_date' => $_POST['payment_date'] ?: date('Y-m-d'),
        'reference_number' => clean_string($_POST['reference_number'] ?? ''),
        'notes' => clean_string($_POST['notes'] ?? ''),
    ], normalize_payment_allocations($_POST['allocations'] ?? []), $_FILES['attachment'] ?? null, $allowOverpayment);

    set_flash('success', 'تم تعديل المدفوعة وتحديث الأقساط والسند والوصل بنجاح.');
    redirect('modules/payments/show.php?id=' . $paymentId);
} catch (Throwable $exception) {
    set_flash('danger', 'تعذر تعديل المدفوعة: ' . safe_exception_message($exception));
    redirect('modules/payments/edit.php?id=' . $paymentId);
}
