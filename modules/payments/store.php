<?php
require_once __DIR__ . '/../../core/bootstrap.php';
require_login();
require_any_permission(['payments.create', 'payments.manage', 'installments.pay', 'installments.manage']);

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    redirect('modules/payments/index.php?open_payment=1#paymentCreateModal');
}

require_csrf();

if (!$pdo instanceof PDO) {
    set_flash('danger', $databaseError ?: 'تعذر الاتصال بقاعدة البيانات.');
    redirect(($_POST['return_to'] ?? '') === 'installments'
        ? 'modules/installments/index.php'
        : 'modules/payments/index.php?open_payment=1#paymentCreateModal');
}

$returnToInstallments = ($_POST['return_to'] ?? '') === 'installments';
$returnToPayments = ($_POST['return_to'] ?? '') === 'payments';
$studentId = (int) ($_POST['student_id'] ?? 0);
try {
    $currentPaymentUser = current_user($pdo);
    $paymentDate = date('Y-m-d');
    if (is_system_administrator($currentPaymentUser)) {
        $submittedPaymentDate = clean_string($_POST['payment_date'] ?? '');
        $parsedPaymentDate = DateTimeImmutable::createFromFormat('!Y-m-d', $submittedPaymentDate);
        if (!$parsedPaymentDate || $parsedPaymentDate->format('Y-m-d') !== $submittedPaymentDate) {
            throw new RuntimeException('تاريخ الدفع المحدد غير صحيح.');
        }
        $paymentDate = $submittedPaymentDate;
    }
    $receivedByUserId = resolve_financial_operator_user_id(
        $pdo,
        $_POST['received_by_user_id'] ?? null,
        $currentPaymentUser,
        true
    );
    $allocations = normalize_payment_allocations($_POST['allocations'] ?? []);
    $submittedAcademicYearScope = (string) ($_POST['academic_year_scope'] ?? 'current');
    $academicYearScope = in_array($submittedAcademicYearScope, ['current', 'previous', 'future'], true)
        ? $submittedAcademicYearScope
        : 'current';
    $targetAcademicYear = payment_academic_year_for_scope($pdo, $academicYearScope);
    if (!$targetAcademicYear) {
        throw new RuntimeException(match ($academicYearScope) {
            'previous' => 'لا توجد سنة دراسية سابقة متاحة للتسديد.',
            'future' => 'لا توجد سنة دراسية قادمة متاحة للتسديد.',
            default => 'لم يتم تحديد السنة الدراسية الحالية.',
        });
    }
    if ($allocations) {
        $allocationIds = array_map('intval', array_keys($allocations));
        $validAllocationCount = (int) fetch_value(
            $pdo,
            "SELECT COUNT(*)
             FROM installments
             WHERE student_id = ?
               AND academic_year_id = ?
               AND id IN (" . implode(',', array_fill(0, count($allocationIds), '?')) . ")
               AND deleted_at IS NULL
               AND remaining_amount > 0.001
               AND status NOT IN ('void', 'full_exempt')",
            array_merge([$studentId, (int) $targetAcademicYear['id']], $allocationIds),
            0
        );
        if ($validAllocationCount !== count($allocationIds)) {
            throw new RuntimeException('الأقساط المختارة لا تتبع السنة الدراسية المحددة أو لم تعد متاحة للتسديد.');
        }
    }
    $allowOverpayment = !empty($_POST['allow_overpayment']) && (can('payments.approve_overpayment') || can('payments.manage'));
    if (!cashbox_user_can_access_student($pdo, $studentId, current_user($pdo))) {
        throw new RuntimeException('لا تملك صلاحية تسجيل دفعة لهذا الطالب لأنه خارج الصندوق/المدرسة المخصصة لك.');
    }
    $paymentId = create_payment_transaction($pdo, [
        'student_id' => $studentId,
        'payer_name' => clean_string($_POST['payer_name'] ?? ''),
        'payer_relation' => clean_string($_POST['payer_relation'] ?? ''),
        'payment_method' => $_POST['payment_method'] ?? 'cash',
        'payment_status' => 'completed',
        'total_amount' => normalize_amount($_POST['total_amount'] ?? 0),
        'payment_date' => $paymentDate,
        'reference_number' => clean_string($_POST['reference_number'] ?? ''),
        'notes' => clean_string($_POST['notes'] ?? ''),
        'received_by_user_id' => $receivedByUserId,
        'cashbox_owner_user_id' => (int) ($currentPaymentUser['id'] ?? $_SESSION['user_id'] ?? 0),
    ], $allocations, $_FILES['attachment'] ?? null, $allowOverpayment);

    unset($_SESSION['_topbar_overdue_cache']);
    set_flash('success', 'تم حفظ المدفوعة بنجاح. تم إنشاء الوصل وسند القبض وتحديث الأقساط.');
    if (!empty($_POST['print_after']) && can_any(['payments.print', 'payments.manage'])) {
        redirect('modules/payments/print_receipt.php?id=' . $paymentId . '&autoprint=1');
    }
    redirect($returnToInstallments
        ? 'modules/installments/index.php'
        : ($returnToPayments ? 'modules/payments/index.php' : 'modules/payments/show.php?id=' . $paymentId));
} catch (Throwable $exception) {
    set_flash('danger', 'حدث خطأ أثناء الحفظ: ' . safe_exception_message($exception));
    if ($returnToInstallments) {
        $failedAllocations = (array) ($_POST['allocations'] ?? []);
        $failedInstallmentId = (int) (array_key_first($failedAllocations) ?? 0);
        $query = ['open_payment' => '1'];
        if ($studentId > 0) {
            $query['student_id'] = (string) $studentId;
        }
        if ($failedInstallmentId > 0) {
            $query['installment_id'] = (string) $failedInstallmentId;
        }
        redirect('modules/installments/index.php?' . http_build_query($query) . '#paymentCreateModal');
    }
    $query = ['open_payment' => '1'];
    if ($studentId > 0) {
        $query['student_id'] = (string) $studentId;
    }
    redirect('modules/payments/index.php?' . http_build_query($query) . '#paymentCreateModal');
}
