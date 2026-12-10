<?php
declare(strict_types=1);

function payment_method_label(?string $method): string
{
    return [
        'cash' => 'نقداً',
        'bank_transfer' => 'دفع إلكتروني',
        'card' => 'بطاقة',
        'cheque' => 'صك',
        'other' => 'أخرى',
    ][$method ?? ''] ?? (string) $method;
}

function payment_status_label(?string $status): string
{
    return [
        'completed' => 'مكتمل',
        'pending' => 'معلق',
        'cancelled' => 'ملغى',
        'reversed' => 'معكوس / مسترجع',
    ][$status ?? ''] ?? (string) $status;
}

function payment_table_status_label(?string $status): string
{
    return [
        'completed' => 'نشط',
        'pending' => 'معلق',
        'cancelled' => 'ملغى',
        'reversed' => 'معكوس',
    ][$status ?? ''] ?? (string) $status;
}

function payment_table_method_label(?string $method): string
{
    return [
        'cash' => 'نقد',
        'bank_transfer' => 'دفع إلكتروني',
        'card' => 'دفع إلكتروني',
        'cheque' => 'صك',
        'other' => 'أخرى',
    ][$method ?? ''] ?? (string) $method;
}

function payment_academic_year_for_scope(PDO $pdo, string $yearScope): ?array
{
    $yearScope = in_array($yearScope, ['current', 'previous', 'future'], true) ? $yearScope : 'current';
    $currentYear = current_academic_year($pdo);
    if (!$currentYear) {
        return null;
    }
    if ($yearScope === 'current') {
        return $currentYear;
    }

    $comparison = $yearScope === 'future' ? '>' : '<';
    $direction = $yearScope === 'future' ? 'ASC' : 'DESC';
    return fetch_one(
        $pdo,
        "SELECT academic_years.*
         FROM academic_years
         WHERE academic_years.deleted_at IS NULL
           AND academic_years.status = 'active'
           AND academic_years.start_date {$comparison} ?
         ORDER BY academic_years.start_date {$direction}, academic_years.id {$direction}
         LIMIT 1",
        [(string) $currentYear['start_date']]
    );
}

function payment_table_date(?string $date): string
{
    return $date ? date('Y/n/j', strtotime($date)) : '-';
}

function payment_table_row(array $payment): string
{
    $status = (string) ($payment['payment_status'] ?? '');
    $method = (string) ($payment['payment_method'] ?? '');
    $id = (int) ($payment['id'] ?? 0);
    $canCancel = can_with_manage('payments.cancel', 'payments.manage') && $status !== 'cancelled';
    $canPrint = can_with_manage('payments.print', 'payments.manage');

    $actions = '';
    if ($canCancel) {
        $actions .= '<a href="' . e(url('modules/payments/delete.php?id=' . $id)) . '">الغاء المدفوعه</a>';
    }
    $actions .= '<a href="' . e(url('modules/payments/show.php?id=' . $id)) . '">عرض</a>';
    if ($canPrint) {
        $actions .= '<a target="_blank" rel="noopener" href="' . e(url('modules/payments/print_receipt.php?id=' . $id . '&autoprint=1')) . '">طباعة</a>';
    }

    return '<tr>'
        . '<td><strong>' . e((string) ($payment['payment_code'] ?? '-')) . '</strong></td>'
        . '<td>' . e((string) ($payment['full_name'] ?? '-')) . '</td>'
        . '<td>' . e((string) ($payment['receiver_name'] ?? '-')) . '</td>'
        . '<td>' . e((string) ($payment['payer_name'] ?? '-')) . '</td>'
        . '<td><span class="payment-pills">'
        . '<span class="payment-pill payment-pill-status payment-status-' . e($status ?: 'unknown') . '">' . e(payment_table_status_label($status)) . '</span>'
        . '<span class="payment-pill payment-pill-method payment-method-' . e($method ?: 'unknown') . '">' . e(payment_table_method_label($method)) . '</span>'
        . '</span></td>'
        . '<td><span class="payment-amount">' . e(money_iqd($payment['total_amount'] ?? 0)) . '</span></td>'
        . '<td>' . e(payment_table_date($payment['payment_date'] ?? null)) . '</td>'
        . '<td class="payments-actions-cell">'
        . '<details class="row-actions" data-row-menu>'
        . '<summary aria-label="إجراءات المدفوعة"><span></span><span></span><span></span></summary>'
        . '<div class="row-actions-menu">' . $actions . '</div>'
        . '</details>'
        . '</td>'
        . '</tr>';
}

function deny_access(string $message = 'ليس لديك صلاحية لتنفيذ العملية.'): never
{
    http_response_code(403);
    set_flash('danger', $message);
    redirect('dashboard.php');
}

function require_payment_permission(string $permission): void
{
    if (!can_with_manage($permission, 'payments.manage')) {
        deny_access();
    }
}

function payment_can_view_all(): bool
{
    return can_with_manage('payments.view_all', 'payments.manage');
}

function get_payment(PDO $pdo, int $paymentId): ?array
{
    return fetch_one(
        $pdo,
        "SELECT payments.*, students.student_code, students.full_name, students.guardian_phone,
                schools.name AS school_name, education_stages.name AS stage_name, classes.name AS class_name,
                users.name AS receiver_name,
                receipts.receipt_number, receipts.printed_count, receipts.receipt_type,
                vouchers.voucher_number, vouchers.total_debit, vouchers.total_credit, vouchers.status AS voucher_status,
                vouchers.approval_status, vouchers.id AS linked_voucher_id
         FROM payments
         INNER JOIN students ON students.id = payments.student_id
         INNER JOIN schools ON schools.id = students.school_id
         INNER JOIN classes ON classes.id = students.class_id
         INNER JOIN education_stages ON education_stages.id = classes.stage_id
         INNER JOIN users ON users.id = payments.received_by_user_id
         LEFT JOIN receipts ON receipts.id = payments.receipt_id
         LEFT JOIN vouchers ON vouchers.id = payments.voucher_id
         WHERE payments.id = ? AND payments.deleted_at IS NULL",
        [$paymentId]
    );
}

function get_payment_allocations(PDO $pdo, int $paymentId): array
{
    return fetch_all(
        $pdo,
        "SELECT payment_allocations.*, installments.installment_code, installments.title, installments.total_amount,
                installments.paid_amount, installments.remaining_amount, installments.status, installments.due_date
         FROM payment_allocations
         INNER JOIN installments ON installments.id = payment_allocations.installment_id
         WHERE payment_allocations.payment_id = ?
           AND payment_allocations.deleted_at IS NULL
         ORDER BY installments.due_date, installments.id",
        [$paymentId]
    );
}

function payment_filters_sql(array $filters, array &$params, bool $restrictToCurrentUser = false): string
{
    $conditions = ["payments.deleted_at IS NULL"];

    if ($restrictToCurrentUser) {
        $conditions[] = "payments.received_by_user_id = ?";
        $params[] = (int) ($_SESSION['user_id'] ?? 0);
    }
    if (!empty($filters['payment_code'])) {
        $conditions[] = "payments.payment_code LIKE ?";
        $params[] = '%' . clean_string($filters['payment_code']) . '%';
    }
    if (!empty($filters['installment_code'])) {
        $conditions[] = "EXISTS (
            SELECT 1 FROM payment_allocations pa
            INNER JOIN installments ins ON ins.id = pa.installment_id
            WHERE pa.payment_id = payments.id
              AND pa.deleted_at IS NULL
              AND ins.installment_code LIKE ?
        )";
        $params[] = '%' . clean_string($filters['installment_code']) . '%';
    }
    if (!empty($filters['student_name'])) {
        $conditions[] = "students.full_name LIKE ?";
        $params[] = '%' . clean_string($filters['student_name']) . '%';
    }
    if (!empty($filters['student_code'])) {
        $conditions[] = "students.student_code LIKE ?";
        $params[] = '%' . clean_string($filters['student_code']) . '%';
    }
    if (!empty($filters['school_id'])) {
        $conditions[] = "students.school_id = ?";
        $params[] = (int) $filters['school_id'];
    }
    if (!empty($filters['stage_id'])) {
        $conditions[] = "EXISTS (
            SELECT 1
            FROM classes payment_stage_class
            WHERE payment_stage_class.id = students.class_id
              AND payment_stage_class.stage_id = ?
              AND payment_stage_class.deleted_at IS NULL
        )";
        $params[] = (int) $filters['stage_id'];
    }
    if (!empty($filters['payment_method'])) {
        $conditions[] = "payments.payment_method = ?";
        $params[] = $filters['payment_method'];
    }
    if (!empty($filters['payment_status'])) {
        $conditions[] = "payments.payment_status = ?";
        $params[] = $filters['payment_status'];
    }
    if (!empty($filters['voucher_status'])) {
        if ($filters['voucher_status'] === 'linked') {
            $conditions[] = "payments.voucher_id IS NOT NULL";
        } elseif ($filters['voucher_status'] === 'not_linked') {
            $conditions[] = "payments.voucher_id IS NULL";
        } else {
            $conditions[] = "vouchers.status = ?";
            $params[] = $filters['voucher_status'];
        }
    }
    if (!empty($filters['date_from'])) {
        $conditions[] = "payments.payment_date >= ?";
        $params[] = $filters['date_from'];
    }
    if (!empty($filters['date_to'])) {
        $conditions[] = "payments.payment_date <= ?";
        $params[] = $filters['date_to'];
    }
    if (!empty($filters['received_by_user_id'])) {
        $conditions[] = "payments.received_by_user_id = ?";
        $params[] = (int) $filters['received_by_user_id'];
    }
    if (!empty($filters['amount_from'])) {
        $conditions[] = "payments.total_amount >= ?";
        $params[] = normalize_amount($filters['amount_from']);
    }
    if (!empty($filters['amount_to'])) {
        $conditions[] = "payments.total_amount <= ?";
        $params[] = normalize_amount($filters['amount_to']);
    }

    return implode(' AND ', $conditions);
}

function count_payments(PDO $pdo, array $filters = []): int
{
    $params = [];
    $where = payment_filters_sql($filters, $params, !payment_can_view_all() && can('payments.view_own'));
    [$schoolScopeSql, $schoolScopeParams] = cashbox_scope_sql($pdo, 'students.school_id', current_user($pdo));
    $where .= $schoolScopeSql;
    $params = array_merge($params, $schoolScopeParams);

    return (int) fetch_value(
        $pdo,
        "SELECT COUNT(*)
         FROM payments
         INNER JOIN students ON students.id = payments.student_id
         LEFT JOIN vouchers ON vouchers.id = payments.voucher_id
         WHERE {$where}",
        $params,
        0
    );
}

function fetch_payments(PDO $pdo, array $filters = [], ?int $limit = null, int $offset = 0): array
{
    $params = [];
    $where = payment_filters_sql($filters, $params, !payment_can_view_all() && can('payments.view_own'));
    [$schoolScopeSql, $schoolScopeParams] = cashbox_scope_sql($pdo, 'students.school_id', current_user($pdo));
    $where .= $schoolScopeSql;
    $params = array_merge($params, $schoolScopeParams);

    $limitSql = '';
    if ($limit !== null && $limit > 0) {
        $safeLimit = max(1, min(500, $limit));
        $safeOffset = max(0, $offset);
        $limitSql = " LIMIT {$safeLimit} OFFSET {$safeOffset}";
    }

    return fetch_all(
        $pdo,
        "SELECT payments.*, students.student_code, students.full_name, schools.name AS school_name,
                users.name AS receiver_name, receipts.receipt_number, vouchers.voucher_number,
                vouchers.status AS voucher_status
         FROM payments
         INNER JOIN students ON students.id = payments.student_id
         INNER JOIN schools ON schools.id = students.school_id
         INNER JOIN users ON users.id = payments.received_by_user_id
         LEFT JOIN receipts ON receipts.id = payments.receipt_id
         LEFT JOIN vouchers ON vouchers.id = payments.voucher_id
         WHERE {$where}
         ORDER BY payments.payment_date DESC, payments.id DESC" . $limitSql,
        $params
    );
}

function get_student_open_installments(PDO $pdo, int $studentId, string $yearScope = 'all'): array
{
    $params = [$studentId];
    $yearCondition = '';
    if (in_array($yearScope, ['current', 'previous', 'future'], true)) {
        $targetAcademicYear = payment_academic_year_for_scope($pdo, $yearScope);
        if (!empty($targetAcademicYear['id'])) {
            $yearCondition = ' AND installments.academic_year_id = ?';
            $params[] = (int) $targetAcademicYear['id'];
        } else {
            $yearCondition = ' AND 1 = 0';
        }
    }

    return fetch_all(
        $pdo,
        "SELECT id AS installment_id, installment_code, title AS description, total_amount, paid_amount,
                remaining_amount, due_date, status
         FROM installments
         WHERE student_id = ?
           AND deleted_at IS NULL
           AND remaining_amount > 0
           AND status NOT IN ('void','full_exempt')
           {$yearCondition}
         ORDER BY due_date, id",
        $params
    );
}

/**
 * The school collects dues chronologically. This keeps a newer installment from being paid
 * while an older installment is still outstanding, which makes late-student indicators reliable.
 */
function allocate_payment_to_oldest_installments(PDO $pdo, int $studentId, float $amount, array $selectedInstallmentIds): array
{
    $selectedInstallmentIds = array_values(array_unique(array_filter(array_map('intval', $selectedInstallmentIds))));
    if ($studentId <= 0 || $amount <= 0 || !$selectedInstallmentIds) {
        throw new RuntimeException('اختر دفعة واحدة على الأقل وأدخل مبلغاً صحيحاً.');
    }

    $selectedYearIds = array_map(
        'intval',
        array_column(fetch_all(
            $pdo,
            "SELECT DISTINCT academic_year_id
             FROM installments
             WHERE student_id = ?
               AND id IN (" . implode(',', array_fill(0, count($selectedInstallmentIds), '?')) . ")
               AND deleted_at IS NULL",
            array_merge([$studentId], $selectedInstallmentIds)
        ), 'academic_year_id')
    );
    if (count($selectedYearIds) !== 1) {
        throw new RuntimeException('يجب أن تكون الأقساط المختارة من سنة دراسية واحدة.');
    }

    $openInstallments = fetch_all(
        $pdo,
        "SELECT id, installment_code, remaining_amount
         FROM installments
         WHERE student_id = ?
           AND academic_year_id = ?
           AND deleted_at IS NULL
           AND remaining_amount > 0
           AND status NOT IN ('void','full_exempt')
         ORDER BY due_date ASC, sequence_number ASC, id ASC",
        [$studentId, $selectedYearIds[0]]
    );
    if (!$openInstallments) {
        throw new RuntimeException('لا توجد دفعات مفتوحة لهذا الطالب.');
    }

    $selectedMap = array_fill_keys($selectedInstallmentIds, true);
    $lastSelectedPosition = -1;
    foreach ($openInstallments as $position => $installment) {
        if (isset($selectedMap[(int) $installment['id']])) {
            $lastSelectedPosition = $position;
        }
    }
    if ($lastSelectedPosition < 0) {
        throw new RuntimeException('الدفعات المختارة غير متاحة للتسديد.');
    }

    for ($position = 0; $position <= $lastSelectedPosition; $position++) {
        $installment = $openInstallments[$position];
        if (!isset($selectedMap[(int) $installment['id']])) {
            throw new RuntimeException('لا يمكن تجاوز الدفعة الأقدم ' . $installment['installment_code'] . '. اخترها أولاً ليتم توزيع المبلغ بالتسلسل.');
        }
    }

    $selectedInstallments = array_slice($openInstallments, 0, $lastSelectedPosition + 1);
    $selectedRemaining = array_sum(array_map(static fn(array $installment): float => (float) $installment['remaining_amount'], $selectedInstallments));
    if ($amount > $selectedRemaining + 0.001) {
        throw new RuntimeException('المبلغ المدفوع أكبر من إجمالي المتبقي على الدفعات المختارة.');
    }

    $remainingPayment = $amount;
    $allocations = [];
    foreach ($selectedInstallments as $installment) {
        if ($remainingPayment <= 0.001) {
            break;
        }
        $allocated = min((float) $installment['remaining_amount'], $remainingPayment);
        if ($allocated > 0) {
            $allocations[(int) $installment['id']] = $allocated;
            $remainingPayment -= $allocated;
        }
    }

    if ($remainingPayment > 0.001) {
        throw new RuntimeException('تعذر توزيع مبلغ المدفوعة على الدفعات المختارة.');
    }

    return $allocations;
}

function refresh_due_installment_statuses(PDO $pdo, ?int $studentId = null): void
{
    $params = [];
    $studentClause = '';
    if ($studentId !== null && $studentId > 0) {
        $studentClause = ' AND student_id = ?';
        $params[] = $studentId;
    }

    $statement = $pdo->prepare(
        "UPDATE installments
         SET status = CASE
             WHEN status IN ('void','full_exempt') THEN status
             WHEN remaining_amount <= 0.001 THEN 'paid'
             WHEN due_date < CURDATE() THEN 'overdue'
             WHEN paid_amount > 0 THEN 'partial'
             ELSE 'unpaid'
         END,
         updated_at = NOW()
         WHERE deleted_at IS NULL
           AND status NOT IN ('void','full_exempt')
           AND (
               (remaining_amount <= 0.001 AND status <> 'paid')
               OR (remaining_amount > 0.001 AND due_date < CURDATE() AND status <> 'overdue')
               OR (remaining_amount > 0.001 AND due_date >= CURDATE() AND paid_amount > 0 AND status <> 'partial')
               OR (remaining_amount > 0.001 AND due_date >= CURDATE() AND paid_amount <= 0 AND status <> 'unpaid')
           )" . $studentClause
    );
    $statement->execute($params);
}

function recalculate_payment_installment(PDO $pdo, int $installmentId): void
{
    $installment = fetch_one($pdo, "SELECT * FROM installments WHERE id = ? AND deleted_at IS NULL", [$installmentId]);
    if (!$installment) {
        return;
    }

    $paid = (float) fetch_value(
        $pdo,
        "SELECT COALESCE(SUM(payment_allocations.allocated_amount), 0)
         FROM payment_allocations
         INNER JOIN payments ON payments.id = payment_allocations.payment_id
         WHERE payment_allocations.installment_id = ?
           AND payment_allocations.deleted_at IS NULL
           AND payments.deleted_at IS NULL
           AND payments.payment_status = 'completed'",
        [$installmentId],
        0
    );

    $lastPaymentDate = fetch_value(
        $pdo,
        "SELECT MAX(payments.payment_date)
         FROM payment_allocations
         INNER JOIN payments ON payments.id = payment_allocations.payment_id
         WHERE payment_allocations.installment_id = ?
           AND payment_allocations.deleted_at IS NULL
           AND payments.deleted_at IS NULL
           AND payments.payment_status = 'completed'",
        [$installmentId],
        null
    );

    $waivedAmount = (float) fetch_value(
        $pdo,
        "SELECT COALESCE(SUM(amount), 0) FROM discounts
         WHERE installment_id = ? AND status = 'approved' AND deleted_at IS NULL",
        [$installmentId],
        0
    ) + (float) fetch_value(
        $pdo,
        "SELECT COALESCE(SUM(amount), 0) FROM exemptions
         WHERE installment_id = ? AND status = 'approved' AND deleted_at IS NULL",
        [$installmentId],
        0
    );
    $hasFullExemption = (int) fetch_value(
        $pdo,
        "SELECT COUNT(*) FROM exemptions
         WHERE installment_id = ?
           AND exemption_type = 'full'
           AND status = 'approved'
           AND deleted_at IS NULL",
        [$installmentId],
        0
    ) > 0;

    $remaining = max(0, (float) $installment['total_amount'] - $paid);
    if ($hasFullExemption && $remaining <= 0.001) {
        $status = 'full_exempt';
    } elseif ($waivedAmount > 0.001 && $remaining <= 0.001) {
        $status = $paid <= 0.001 ? 'full_exempt' : 'partial_exempt';
    } elseif ($waivedAmount > 0.001) {
        $status = 'partial_exempt';
    } elseif ($remaining <= 0.001) {
        $status = 'paid';
    } elseif ($paid > 0) {
        $status = strtotime($installment['due_date']) < strtotime(date('Y-m-d')) ? 'overdue' : 'partial';
    } else {
        $status = strtotime($installment['due_date']) < strtotime(date('Y-m-d')) ? 'overdue' : 'unpaid';
    }

    $statement = $pdo->prepare(
        "UPDATE installments
         SET paid_amount = ?, remaining_amount = ?, last_payment_date = ?, status = ?, updated_at = NOW()
         WHERE id = ?"
    );
    $statement->execute([$paid, $remaining, $lastPaymentDate ?: null, $status, $installmentId]);
}

function normalize_payment_allocations(array $rawAllocations): array
{
    $allocations = [];
    foreach ($rawAllocations as $installmentId => $amount) {
        $amount = normalize_amount($amount);
        if ($amount > 0) {
            $allocations[(int) $installmentId] = $amount;
        }
    }

    return $allocations;
}

/**
 * Uses the selected installments when present; otherwise distributes the payment across all open installments.
 */
function resolve_payment_allocations(PDO $pdo, array $data, array $submittedAllocations, bool $allowOverpayment = false): array
{
    if ($allowOverpayment) {
        return $submittedAllocations;
    }

    $studentId = (int) ($data['student_id'] ?? 0);
    $amount = (float) ($data['total_amount'] ?? 0);
    $selectedInstallmentIds = array_keys($submittedAllocations);

    if (!$selectedInstallmentIds) {
        $selectedInstallmentIds = array_map(
            static fn(array $installment): int => (int) $installment['installment_id'],
            get_student_open_installments($pdo, $studentId)
        );
    }

    return allocate_payment_to_oldest_installments($pdo, $studentId, $amount, $selectedInstallmentIds);
}

function validate_payment_data(PDO $pdo, array $data, array $allocations, bool $allowOverpayment = false): array
{
    $errors = [];
    $student = fetch_one(
        $pdo,
        "SELECT students.*, schools.name AS school_name, classes.name AS class_name
         FROM students
         INNER JOIN schools ON schools.id = students.school_id
         INNER JOIN classes ON classes.id = students.class_id
         WHERE students.id = ? AND students.deleted_at IS NULL",
        [(int) ($data['student_id'] ?? 0)]
    );

    if (!$student) {
        $errors[] = 'الطالب غير موجود.';
    }
    if (clean_string($data['payer_name'] ?? '') === '') {
        $errors[] = 'اسم الدافع مطلوب.';
    }
    if (!in_array($data['payment_method'] ?? '', ['cash','bank_transfer'], true)) {
        $errors[] = 'طريقة الدفع غير صحيحة.';
    }
    if ((float) ($data['total_amount'] ?? 0) <= 0) {
        $errors[] = 'المبلغ المدفوع يجب أن يكون أكبر من صفر.';
    }
    if (!$allocations) {
        $errors[] = 'يجب اختيار قسط واحد على الأقل.';
    }

    $allocationTotal = array_sum(array_map('floatval', $allocations));
    if (abs($allocationTotal - (float) ($data['total_amount'] ?? 0)) > 0.001) {
        $errors[] = 'مجموع المبالغ المخصصة يجب أن يساوي إجمالي المبلغ المدفوع.';
    }

    $installments = [];
    $remainingTotal = 0;
    foreach ($allocations as $installmentId => $amount) {
        $installment = fetch_one(
            $pdo,
            "SELECT * FROM installments WHERE id = ? AND student_id = ? AND deleted_at IS NULL",
            [(int) $installmentId, (int) ($data['student_id'] ?? 0)]
        );
        if (!$installment) {
            $errors[] = 'يوجد قسط غير موجود أو غير مرتبط بالطالب.';
            continue;
        }
        if ($installment['status'] === 'paid' || (float) $installment['remaining_amount'] <= 0) {
            $errors[] = 'لا يمكن تخصيص مبلغ على قسط مدفوع بالكامل: ' . $installment['installment_code'];
        }
        if (!$allowOverpayment && (float) $amount > (float) $installment['remaining_amount'] + 0.001) {
            $errors[] = 'المبلغ المدفوع أكبر من المتبقي على القسط ' . $installment['installment_code'] . '.';
        }
        $remainingTotal += (float) $installment['remaining_amount'];
        $installments[(int) $installmentId] = $installment;
    }

    if (!$allowOverpayment && (float) ($data['total_amount'] ?? 0) > $remainingTotal + 0.001) {
        $errors[] = 'المبلغ المدفوع أكبر من إجمالي المتبقي على الأقساط المختارة.';
    }

    if ($errors) {
        throw new RuntimeException(implode(' ', $errors));
    }

    return ['student' => $student, 'installments' => $installments];
}

function save_uploaded_payment_attachment(array $file, string $paymentCode): ?string
{
    if (empty($file['name']) || !is_uploaded_file($file['tmp_name'])) {
        return null;
    }

    $extension = strtolower(pathinfo($file['name'], PATHINFO_EXTENSION));
    if (!in_array($extension, ['jpg', 'jpeg', 'png', 'webp', 'pdf'], true)) {
        throw new RuntimeException('نوع المرفق غير مسموح.');
    }

    $fileName = $paymentCode . '-' . time() . '.' . $extension;
    $path = 'uploads/attachments/' . $fileName;
    if (!move_uploaded_file($file['tmp_name'], BASE_PATH . '/' . $path)) {
        throw new RuntimeException('تعذر رفع المرفق.');
    }

    return $path;
}

/**
 * $preserveSubmittedAllocations is reserved for audited historical imports whose
 * installment columns must remain unchanged; normal payments still enforce oldest-first.
 */
function create_payment_transaction(
    PDO $pdo,
    array $data,
    array $allocations,
    ?array $attachment = null,
    bool $allowOverpayment = false,
    bool $preserveSubmittedAllocations = false
): int
{
    if (function_exists('assert_financial_period_is_open')) {
        assert_financial_period_is_open($pdo, (string) ($data['payment_date'] ?? date('Y-m-d')));
    }
    // Reservation registration calls this within its own transaction so all financial effects succeed or fail together.
    $ownsTransaction = !$pdo->inTransaction();
    if ($ownsTransaction) {
        $pdo->beginTransaction();
    }
    try {
        if (!$allowOverpayment && !$preserveSubmittedAllocations) {
            $allocations = resolve_payment_allocations($pdo, $data, $allocations);
        }
        validate_payment_data($pdo, $data, $allocations, $allowOverpayment);

        foreach (array_keys($allocations) as $installmentId) {
            fetch_one($pdo, "SELECT id FROM installments WHERE id = ? FOR UPDATE", [(int) $installmentId]);
        }

        $year = (int) date('Y', strtotime($data['payment_date'] ?? date('Y-m-d')));
        $paymentCode = generate_payment_code($pdo, $year);
        $attachmentPath = $attachment ? save_uploaded_payment_attachment($attachment, $paymentCode) : null;
        $amount = (float) $data['total_amount'];
        $receivedBy = resolve_financial_operator_user_id(
            $pdo,
            $data['received_by_user_id'] ?? null,
            current_user($pdo),
            true,
            !empty($data['allow_receiver_selection'])
        );
        $cashboxOwnerUserId = resolve_financial_operator_user_id(
            $pdo,
            $data['cashbox_owner_user_id'] ?? null,
            current_user($pdo),
            false
        );
        $paymentStatus = $data['payment_status'] ?? 'completed';
        $legacyStatus = $paymentStatus === 'completed' ? 'posted' : 'void';

        $hasReservationLink = database_column_exists($pdo, 'payments', 'seat_reservation_id');
        $paymentColumns = [
            'payment_code', 'student_id', 'payer_name', 'payer_relation', 'received_by_user_id', 'payment_method', 'payment_status',
            'total_amount', 'payment_date', 'reference_number', 'attachment_path', 'method', 'amount', 'received_by', 'notes', 'status',
        ];
        $paymentValues = [
            $paymentCode,
            (int) $data['student_id'],
            clean_string($data['payer_name'] ?? ''),
            clean_string($data['payer_relation'] ?? ''),
            $receivedBy,
            $data['payment_method'],
            $paymentStatus,
            $amount,
            $data['payment_date'] ?: date('Y-m-d'),
            clean_string($data['reference_number'] ?? ''),
            $attachmentPath,
            $data['payment_method'],
            $amount,
            $receivedBy,
            clean_string($data['notes'] ?? ''),
            $legacyStatus,
        ];
        if ($hasReservationLink) {
            array_splice($paymentColumns, 2, 0, ['seat_reservation_id']);
            array_splice($paymentValues, 2, 0, [!empty($data['seat_reservation_id']) ? (int) $data['seat_reservation_id'] : null]);
        }
        $statement = $pdo->prepare(
            "INSERT INTO payments (" . implode(', ', $paymentColumns) . ", created_at)
             VALUES (" . implode(', ', array_fill(0, count($paymentColumns), '?')) . ", NOW())"
        );
        $statement->execute($paymentValues);
        $paymentId = (int) $pdo->lastInsertId();

        $allocationStatement = $pdo->prepare(
            "INSERT INTO payment_allocations (payment_id, installment_id, allocated_amount, amount, created_at)
             VALUES (?, ?, ?, ?, NOW())"
        );
        foreach ($allocations as $installmentId => $allocatedAmount) {
            $allocationStatement->execute([$paymentId, (int) $installmentId, (float) $allocatedAmount, (float) $allocatedAmount]);
        }

        foreach (array_keys($allocations) as $installmentId) {
            recalculate_payment_installment($pdo, (int) $installmentId);
        }

        $receiptNumber = generate_receipt_number($pdo, $year);
        $amountInWords = amount_to_ar_words($amount);
        $receiptStatement = $pdo->prepare(
            "INSERT INTO receipts
            (receipt_number, payment_id, student_id, receipt_date, amount, amount_in_words, printed_count, created_by,
             receipt_type, print_size, status, issued_by, issued_at, created_at)
             VALUES (?, ?, ?, ?, ?, ?, 0, ?, 'student_payment', 'a5', 'posted', ?, NOW(), NOW())"
        );
        $receiptStatement->execute([
            $receiptNumber,
            $paymentId,
            (int) $data['student_id'],
            $data['payment_date'] ?: date('Y-m-d'),
            $amount,
            $amountInWords,
            $cashboxOwnerUserId,
            $receivedBy,
        ]);
        $receiptId = (int) $pdo->lastInsertId();

        $payment = fetch_one($pdo, "SELECT * FROM payments WHERE id = ?", [$paymentId]);
        $paymentContext = array_merge($payment, [
            'id' => $paymentId,
            'cashbox_owner_user_id' => $cashboxOwnerUserId,
        ]);
        $voucherId = create_payment_receipt_voucher($pdo, $paymentContext, $receiptNumber);

        $pdo->prepare("UPDATE payments SET receipt_id = ?, voucher_id = ?, updated_at = NOW() WHERE id = ?")
            ->execute([$receiptId, $voucherId, $paymentId]);

        record_payment_financial_movements($pdo, $paymentContext, 'إنشاء مدفوعة طالب');
        record_school_cashbox_for_payment($pdo, $paymentContext, 'قبض مدفوعة طالب');
        audit_log_action($pdo, 'create_payment', 'payments', 'payments', $paymentId, null, [
            'payment_code' => $paymentCode,
            'student_id' => (int) $data['student_id'],
            'amount' => $amount,
            'received_by_user_id' => $receivedBy,
            'cashbox_owner_user_id' => $cashboxOwnerUserId,
            'allocations' => $allocations,
            'receipt_number' => $receiptNumber,
            'voucher_id' => $voucherId,
        ]);

        if ($ownsTransaction) {
            $pdo->commit();
        }
        invalidate_financial_ui_cache();
        return $paymentId;
    } catch (Throwable $exception) {
        if ($ownsTransaction && $pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $exception;
    }
}

function update_payment_transaction(PDO $pdo, int $paymentId, array $data, array $allocations, ?array $attachment = null, bool $allowOverpayment = false): void
{
    $ownsTransaction = !$pdo->inTransaction();
    if ($ownsTransaction) {
        $pdo->beginTransaction();
    }
    try {
        $oldPayment = fetch_one($pdo, "SELECT * FROM payments WHERE id = ? AND deleted_at IS NULL FOR UPDATE", [$paymentId]);
        if (!$oldPayment) {
            throw new RuntimeException('المدفوعة غير موجودة.');
        }
        if ($oldPayment['payment_status'] === 'cancelled') {
            throw new RuntimeException('لا يمكن تعديل مدفوعة ملغاة.');
        }
        $cashboxOwnerUserId = payment_cashbox_owner_user_id($pdo, $oldPayment);
        if (function_exists('assert_financial_period_is_open')) {
            assert_financial_period_is_open($pdo, (string) $oldPayment['payment_date']);
            assert_financial_period_is_open($pdo, (string) ($data['payment_date'] ?? date('Y-m-d')));
        }

        $oldAllocations = get_payment_allocations($pdo, $paymentId);
        $affectedInstallments = array_map(static fn($row) => (int) $row['installment_id'], $oldAllocations);
        $affectedInstallments = array_unique(array_merge($affectedInstallments, array_keys($allocations)));

        $pdo->prepare("UPDATE payment_allocations SET deleted_at = NOW(), updated_at = NOW() WHERE payment_id = ? AND deleted_at IS NULL")
            ->execute([$paymentId]);
        foreach ($affectedInstallments as $installmentId) {
            recalculate_payment_installment($pdo, (int) $installmentId);
        }

        if (!$allowOverpayment) {
            $allocations = resolve_payment_allocations($pdo, $data, $allocations);
        }
        $affectedInstallments = array_values(array_unique(array_merge($affectedInstallments, array_keys($allocations))));
        validate_payment_data($pdo, $data, $allocations, $allowOverpayment);

        $attachmentPath = $oldPayment['attachment_path'];
        if ($attachment && !empty($attachment['name'])) {
            $attachmentPath = save_uploaded_payment_attachment($attachment, $oldPayment['payment_code']);
        }

        $amount = (float) $data['total_amount'];
        // اسم الموظف المستلم قابل للتصحيح، بينما يبقى أثر الصندوق لصاحب المدفوعة الأصلي.
        $receivedBy = !empty($data['allow_receiver_selection'])
            ? resolve_financial_operator_user_id(
                $pdo,
                $data['received_by_user_id'] ?? null,
                current_user($pdo),
                true,
                true
            )
            : (int) $oldPayment['received_by_user_id'];
        $pdo->prepare(
            "UPDATE payments
             SET student_id = ?, payer_name = ?, payer_relation = ?, received_by_user_id = ?, payment_method = ?,
                 payment_status = 'completed', total_amount = ?, payment_date = ?, reference_number = ?,
                 attachment_path = ?, method = ?, amount = ?, received_by = ?, notes = ?, status = 'posted', updated_at = NOW()
             WHERE id = ?"
        )->execute([
            (int) $data['student_id'],
            clean_string($data['payer_name'] ?? ''),
            clean_string($data['payer_relation'] ?? ''),
            $receivedBy,
            $data['payment_method'],
            $amount,
            $data['payment_date'] ?: date('Y-m-d'),
            clean_string($data['reference_number'] ?? ''),
            $attachmentPath,
            $data['payment_method'],
            $amount,
            $receivedBy,
            clean_string($data['notes'] ?? ''),
            $paymentId,
        ]);

        $allocationStatement = $pdo->prepare(
            "INSERT INTO payment_allocations (payment_id, installment_id, allocated_amount, amount, created_at)
             VALUES (?, ?, ?, ?, NOW())"
        );
        foreach ($allocations as $installmentId => $allocatedAmount) {
            $allocationStatement->execute([$paymentId, (int) $installmentId, (float) $allocatedAmount, (float) $allocatedAmount]);
        }
        foreach ($affectedInstallments as $installmentId) {
            recalculate_payment_installment($pdo, (int) $installmentId);
        }

        $payment = fetch_one($pdo, "SELECT * FROM payments WHERE id = ?", [$paymentId]);
        $payment['cashbox_owner_user_id'] = $cashboxOwnerUserId;
        $receipt = fetch_one($pdo, "SELECT * FROM receipts WHERE id = ?", [(int) $payment['receipt_id']]);
        if ($receipt) {
            $pdo->prepare("UPDATE receipts SET student_id = ?, receipt_date = ?, amount = ?, amount_in_words = ?, created_by = ?, issued_by = ?, updated_at = NOW() WHERE id = ?")
                ->execute([
                    (int) $data['student_id'],
                    $payment['payment_date'],
                    $amount,
                    amount_to_ar_words($amount),
                    $cashboxOwnerUserId,
                    $receivedBy,
                    (int) $receipt['id'],
                ]);
        }

        if (!empty($payment['voucher_id'])) {
            $pdo->prepare(
                "UPDATE vouchers
                 SET voucher_date = ?, student_id = ?, school_id = ?, party_name = ?, total_debit = ?, total_credit = ?,
                     total_amount = ?, method = ?, description = ?, statement = ?, created_by = ?, organized_by = ?, updated_at = NOW()
                 WHERE id = ?"
            )->execute([
                $payment['payment_date'],
                (int) $data['student_id'],
                cashbox_school_id_for_student($pdo, (int) $data['student_id']),
                clean_string($data['payer_name'] ?? ''),
                $amount,
                $amount,
                $amount,
                $data['payment_method'],
                'تحديث سند قبض مدفوعة ' . $payment['payment_code'],
                'تحديث سند قبض مدفوعة ' . $payment['payment_code'],
                $cashboxOwnerUserId,
                $receivedBy,
                (int) $payment['voucher_id'],
            ]);
            $pdo->prepare("UPDATE voucher_entries SET deleted_at = NOW(), updated_at = NOW() WHERE voucher_id = ? AND deleted_at IS NULL")
                ->execute([(int) $payment['voucher_id']]);
            $entryStatement = $pdo->prepare(
                "INSERT INTO voucher_entries (voucher_id, account_id, debit, credit, description, statement, created_at)
                 VALUES (?, ?, ?, ?, ?, ?, NOW())"
            );
            foreach (payment_counterpart_amounts($pdo, $payment) as $counterpart) {
                $collectionDescription = $counterpart['deferred']
                    ? 'مبلغ مستلم في الصندوق لسنة دراسية قادمة بعد التعديل'
                    : 'إثبات مبلغ مستلم بعد التعديل';
                $entryStatement->execute([
                    (int) $payment['voucher_id'],
                    payment_collection_account_id(
                        $pdo,
                        (string) $data['payment_method'],
                        !empty($counterpart['deferred']),
                        $cashboxOwnerUserId
                    ),
                    (float) $counterpart['amount'],
                    0,
                    $collectionDescription,
                    $collectionDescription,
                ]);
                $entryStatement->execute([
                    (int) $payment['voucher_id'],
                    (int) $counterpart['account_id'],
                    0,
                    (float) $counterpart['amount'],
                    $counterpart['deferred'] ? 'أقساط مستلمة مقدماً بعد التعديل' : 'تخفيض ذمم الطلاب بعد التعديل',
                    $counterpart['deferred'] ? 'أقساط مستلمة مقدماً بعد التعديل' : 'تخفيض ذمم الطلاب بعد التعديل',
                ]);
            }
        }

        $pdo->prepare("UPDATE financial_movements SET deleted_at = NOW(), updated_at = NOW() WHERE reference_type = 'payments' AND reference_id = ? AND deleted_at IS NULL")
            ->execute([$paymentId]);
        clear_school_cashbox_movements($pdo, 'payment', $paymentId);
        record_payment_financial_movements($pdo, $payment, 'تعديل مدفوعة طالب');
        record_school_cashbox_for_payment($pdo, $payment, 'تعديل مدفوعة طالب');

        audit_log_action($pdo, 'update_payment', 'payments', 'payments', $paymentId, [
            'payment' => $oldPayment,
            'allocations' => $oldAllocations,
        ], [
            'payment' => $payment,
            'allocations' => $allocations,
        ]);

        if ($ownsTransaction) {
            $pdo->commit();
        }
        invalidate_financial_ui_cache();
    } catch (Throwable $exception) {
        if ($ownsTransaction && $pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $exception;
    }
}

function cancel_payment_transaction(PDO $pdo, int $paymentId, string $reason): void
{
    $reason = clean_string($reason);
    if ($reason === '') {
        throw new RuntimeException('سبب الإلغاء مطلوب.');
    }

    $ownsTransaction = !$pdo->inTransaction();
    if ($ownsTransaction) {
        $pdo->beginTransaction();
    }
    try {
        $payment = fetch_one($pdo, "SELECT * FROM payments WHERE id = ? AND deleted_at IS NULL FOR UPDATE", [$paymentId]);
        if (!$payment) {
            throw new RuntimeException('المدفوعة غير موجودة.');
        }
        if ($payment['payment_status'] === 'cancelled') {
            throw new RuntimeException('المدفوعة ملغاة مسبقاً.');
        }

        $allocations = get_payment_allocations($pdo, $paymentId);
        $pdo->prepare(
            "UPDATE payments
             SET payment_status = 'cancelled', status = 'void', cancelled_by = ?, cancelled_at = NOW(),
                 cancellation_reason = ?, updated_at = NOW()
             WHERE id = ?"
        )->execute([(int) ($_SESSION['user_id'] ?? 0), $reason, $paymentId]);

        $pdo->prepare("UPDATE receipts SET status = 'void', updated_at = NOW() WHERE id = ?")
            ->execute([(int) $payment['receipt_id']]);

        foreach ($allocations as $allocation) {
            recalculate_payment_installment($pdo, (int) $allocation['installment_id']);
        }

        $reverseVoucherId = create_payment_reversal_voucher($pdo, $payment, $reason);
        audit_log_action($pdo, 'cancel_payment', 'payments', 'payments', $paymentId, [
            'payment' => $payment,
            'allocations' => $allocations,
        ], [
            'payment_status' => 'cancelled',
            'reason' => $reason,
            'reverse_voucher_id' => $reverseVoucherId,
        ]);
        if ($ownsTransaction) {
            $pdo->commit();
        }
        invalidate_financial_ui_cache();
    } catch (Throwable $exception) {
        if ($ownsTransaction && $pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $exception;
    }
}
