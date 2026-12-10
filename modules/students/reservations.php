<?php
require_once __DIR__ . '/../../core/bootstrap.php';
require_login();
require_any_permission(['students.reservations', 'students.manage']);

$pageTitle = 'حجز مقعد';
$activePage = 'students';
$breadcrumb = ['حجز مقعد', 'إضافة'];

if (!$pdo instanceof PDO) {
    include BASE_PATH . '/includes/header.php';
    include BASE_PATH . '/includes/footer.php';
    exit;
}

final class ReservationValidationException extends RuntimeException
{
}

function reservation_open_installment_allocations(PDO $pdo, int $studentId, int $academicYearId, float $amount): array
{
    $remainingPayment = $amount;
    $allocations = [];
    $installments = fetch_all(
        $pdo,
        "SELECT id, remaining_amount
         FROM installments
         WHERE student_id = ?
           AND academic_year_id = ?
           AND deleted_at IS NULL
           AND remaining_amount > 0
           AND status NOT IN ('void','full_exempt')
         ORDER BY due_date ASC, sequence_number ASC, id ASC",
        [$studentId, $academicYearId]
    );

    foreach ($installments as $installment) {
        if ($remainingPayment <= 0) {
            break;
        }
        $allocated = min((float) $installment['remaining_amount'], $remainingPayment);
        if ($allocated > 0) {
            $allocations[(int) $installment['id']] = $allocated;
            $remainingPayment -= $allocated;
        }
    }

    return $allocations;
}

function reservation_four_part_name(string $name): string
{
    $name = preg_replace('/\s+/u', ' ', trim(clean_string($name))) ?? '';
    $parts = preg_split('/\s+/u', $name, -1, PREG_SPLIT_NO_EMPTY) ?: [];
    if (count($parts) < 4) {
        throw new ReservationValidationException('اسم الطالب يجب أن يتكون من أربعة مقاطع على الأقل.');
    }

    return $name;
}

function reservation_phone_number(string $phone, string $label = 'رقم الهاتف'): string
{
    $phone = strtr($phone, [
        '٠' => '0', '١' => '1', '٢' => '2', '٣' => '3', '٤' => '4',
        '٥' => '5', '٦' => '6', '٧' => '7', '٨' => '8', '٩' => '9',
    ]);
    $phone = preg_replace('/\D+/', '', $phone) ?? '';
    if (!preg_match('/^\d{11}$/', $phone)) {
        throw new RuntimeException($label . ' يجب أن يتكون من 11 رقماً حصراً.');
    }

    return $phone;
}

function reservation_user_can_set_manual_date(?array $user): bool
{
    return is_system_administrator($user);
}

function reservation_assert_student_can_book_year(PDO $pdo, int $studentId, array $targetYear): void
{
    if ($studentId <= 0 || empty($targetYear['start_date'])) {
        return;
    }
    $currentYear = current_academic_year($pdo);
    if (!$currentYear || (string) $targetYear['start_date'] <= (string) $currentYear['start_date']) {
        return;
    }

    $outstanding = fetch_one(
        $pdo,
        "SELECT COALESCE(SUM(installments.remaining_amount), 0) AS remaining_amount,
                GROUP_CONCAT(DISTINCT academic_years.name ORDER BY academic_years.start_date SEPARATOR '، ') AS year_names
         FROM installments
         INNER JOIN academic_years ON academic_years.id = installments.academic_year_id
         WHERE installments.student_id = ?
           AND installments.deleted_at IS NULL
           AND installments.remaining_amount > 0.001
           AND installments.status NOT IN ('void', 'full_exempt')
           AND academic_years.deleted_at IS NULL
           AND academic_years.start_date < ?",
        [$studentId, (string) $targetYear['start_date']]
    ) ?? [];
    $remaining = max(0.0, (float) ($outstanding['remaining_amount'] ?? 0));
    if ($remaining > 0.001) {
        throw new RuntimeException(
            'لا يمكن حجز الطالب للسنة ' . $targetYear['name']
            . ' قبل تصفير ذمته للسنوات السابقة. المتبقي حالياً '
            . money_iqd($remaining)
            . (!empty($outstanding['year_names']) ? ' عن: ' . $outstanding['year_names'] : '')
            . '.'
        );
    }
}

function reservation_assert_not_duplicated(
    PDO $pdo,
    int $studentId,
    int $academicYearId,
    ?int $excludeReservationId = null
): void {
    $params = [$studentId, $academicYearId];
    $excludeSql = '';
    if ($excludeReservationId !== null && $excludeReservationId > 0) {
        $excludeSql = ' AND seat_reservations.id <> ?';
        $params[] = $excludeReservationId;
    }

    $duplicate = fetch_one(
        $pdo,
        "SELECT seat_reservations.id, seat_reservations.reservation_code, academic_years.name AS academic_year
         FROM seat_reservations
         LEFT JOIN academic_years ON academic_years.id = seat_reservations.academic_year_id
         WHERE seat_reservations.student_id = ?
           AND seat_reservations.academic_year_id = ?
           AND seat_reservations.deleted_at IS NULL
           AND seat_reservations.status <> 'cancelled'
           {$excludeSql}
         ORDER BY seat_reservations.id DESC
         LIMIT 1
         FOR UPDATE",
        $params
    );
    if ($duplicate) {
        throw new ReservationValidationException(
            'الطالب محجوز مسبقاً للسنة الدراسية '
            . ($duplicate['academic_year'] ?: '-')
            . ' برقم الحجز '
            . $duplicate['reservation_code']
            . '، ولا يمكن تكرار الحجز.'
        );
    }
}

function reservation_exception_detail(Throwable $exception): string
{
    $detail = $exception;
    while ($detail->getPrevious() instanceof Throwable) {
        $detail = $detail->getPrevious();
    }

    $message = trim(preg_replace('/\s+/', ' ', $detail->getMessage()) ?? '');
    return mb_substr($message, 0, 360);
}

function reservation_payment_link(PDO $pdo, int $reservationId, string $reservationCode): array
{
    if (database_column_exists($pdo, 'payments', 'seat_reservation_id')) {
        return [
            '(seat_reservation_id = ? OR (seat_reservation_id IS NULL AND notes LIKE ?))',
            [$reservationId, '%حجز مقعد رقم ' . $reservationCode . '%'],
        ];
    }

    return ['notes LIKE ?', ['%حجز مقعد رقم ' . $reservationCode . '%']];
}

function reservation_has_financial_activity(PDO $pdo, array $reservation): bool
{
    if (normalize_amount($reservation['deposit_amount'] ?? 0) > 0.001) {
        return true;
    }
    [$paymentCriteria, $paymentParams] = reservation_payment_link(
        $pdo,
        (int) $reservation['id'],
        (string) $reservation['reservation_code']
    );
    $paymentCount = (int) fetch_value(
        $pdo,
        "SELECT COUNT(*) FROM payments WHERE deleted_at IS NULL AND {$paymentCriteria}",
        $paymentParams,
        0
    );
    $voucherCount = (int) fetch_value(
        $pdo,
        "SELECT COUNT(*) FROM vouchers
         WHERE related_id = ?
           AND related_module IN ('seat_reservation_fee', 'seat_reservation_discount')
           AND status = 'posted' AND deleted_at IS NULL",
        [(int) $reservation['id']],
        0
    );

    return $paymentCount > 0 || $voucherCount > 0;
}

function reservation_linked_completed_payments(PDO $pdo, int $reservationId, string $reservationCode): array
{
    $notesPattern = '%حجز مقعد رقم ' . $reservationCode . '%';
    if (database_column_exists($pdo, 'payments', 'seat_reservation_id')) {
        $directExpression = "(payments.seat_reservation_id = ?
            OR (payments.seat_reservation_id IS NULL AND payments.notes LIKE ?))";
        $directParams = [$reservationId, $notesPattern];
    } else {
        $directExpression = 'payments.notes LIKE ?';
        $directParams = [$notesPattern];
    }

    return fetch_all(
        $pdo,
        "SELECT payments.*,
                CASE WHEN {$directExpression} THEN 1 ELSE 0 END AS is_reservation_deposit,
                (
                    SELECT COUNT(*)
                    FROM payment_allocations
                    WHERE payment_allocations.payment_id = payments.id
                      AND payment_allocations.deleted_at IS NULL
                ) AS active_allocation_count,
                (
                    SELECT COUNT(*)
                    FROM payment_allocations
                    INNER JOIN installments
                            ON installments.id = payment_allocations.installment_id
                    WHERE payment_allocations.payment_id = payments.id
                      AND payment_allocations.deleted_at IS NULL
                      AND installments.seat_reservation_id = ?
                ) AS reservation_allocation_count
         FROM payments
         WHERE payments.deleted_at IS NULL
           AND payments.payment_status = 'completed'
           AND (
               {$directExpression}
               OR EXISTS (
                   SELECT 1
                   FROM payment_allocations
                   INNER JOIN installments
                           ON installments.id = payment_allocations.installment_id
                   WHERE payment_allocations.payment_id = payments.id
                     AND payment_allocations.deleted_at IS NULL
                     AND installments.seat_reservation_id = ?
               )
           )
         ORDER BY payments.payment_date, payments.id
         FOR UPDATE",
        array_merge($directParams, [$reservationId], $directParams, [$reservationId])
    );
}

function reservation_replace_discount(
    PDO $pdo,
    int $reservationId,
    int $studentId,
    float $discountAmount,
    string $reservationCode,
    int $userId
): void {
    if (!database_column_exists($pdo, 'discounts', 'seat_reservation_id')) {
        throw new RuntimeException('تحديث قاعدة البيانات الخاص بربط تخفيض الحجز غير مثبت.');
    }

    $pdo->prepare(
        "UPDATE discounts
         SET status = 'rejected', deleted_at = NOW(), updated_at = NOW()
         WHERE seat_reservation_id = ? AND status = 'approved' AND deleted_at IS NULL"
    )->execute([$reservationId]);

    if ($discountAmount <= 0.001) {
        return;
    }

    $pdo->prepare(
        "INSERT INTO discounts
         (student_id, installment_id, seat_reservation_id, amount, reason, approved_by, status, created_by, created_at)
         VALUES (?, NULL, ?, ?, ?, ?, 'approved', ?, NOW())"
    )->execute([
        $studentId,
        $reservationId,
        $discountAmount,
        'تخفيض معدل ومعتمد لحجز المقعد ' . $reservationCode,
        $userId,
        $userId,
    ]);
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    require_csrf();
    $action = $_POST['action'] ?? '';
    if ($action === 'cancel_reservation') {
        require_any_permission(['students.reservations.cancel', 'students.manage', 'payments.cancel']);
    } elseif (in_array($action, ['edit_reservation', 'correct_reservation_placement'], true)) {
        require_system_administrator();
    } else {
        require_any_permission(['students.reservations', 'students.manage']);
    }

    if ($action === 'create_reservation') {
        $paymentId = null;
        $reservationStep = 'التحقق من بيانات الحجز';
        try {
            $reservationUser = current_user($pdo);
            $schoolId = (int) $_POST['requested_school_id'];
            $stageId = (int) $_POST['requested_stage_id'];
            $classId = (int) $_POST['requested_class_id'];
            if (!cashbox_user_can_access_school($pdo, $schoolId, current_user($pdo))) {
                throw new RuntimeException('لا تملك صلاحية الحجز لهذه المدرسة.');
            }
            $academicYearId = (int) ($_POST['academic_year_id'] ?? 0);
            $registrationYear = fetch_one(
                $pdo,
                "SELECT * FROM academic_years WHERE id = ? AND deleted_at IS NULL AND status = 'active'",
                [$academicYearId]
            );
            if (!$registrationYear) {
                throw new RuntimeException('اختر سنة دراسية نشطة لحجز المقعد.');
            }
            $selectedClass = fetch_one(
                $pdo,
                "SELECT classes.id, classes.school_id, classes.stage_id, classes.annual_fee, classes.installments_count
                 FROM classes
                 WHERE classes.id = ? AND classes.deleted_at IS NULL AND classes.status = 'active'",
                [$classId]
            );
            if (!$selectedClass || (int) $selectedClass['school_id'] !== $schoolId) {
                throw new RuntimeException('الصف المختار غير موجود أو لا يتبع للمدرسة المحددة.');
            }
            $selectedClass = array_merge($selectedClass, class_finance_settings($pdo, $classId));
            $stageId = (int) $selectedClass['stage_id'];
            $originalFee = normalize_amount($selectedClass['annual_fee'] ?? 0);
            $classInstallmentsCount = max(1, min(12, (int) ($selectedClass['installments_count'] ?? 4)));
            $classPaymentPlan = $classInstallmentsCount > 4 ? 'monthly' : 'custom';
            $postedPaymentPlan = $_POST['payment_plan_mode'] ?? null;
            $paymentPlan = in_array($postedPaymentPlan, ['custom', 'monthly'], true)
                ? $postedPaymentPlan
                : $classPaymentPlan;
            if ($originalFee <= 0) {
                throw new RuntimeException('يجب تحديد القسط السنوي للصف من إدارة المدارس والصفوف قبل حجز المقعد.');
            }

            $discountAmount = max(0, min(normalize_amount($_POST['discount_amount'] ?? 0), $originalFee));
            $acceptanceAmount = max($originalFee - $discountAmount, 0);
            $firstPaymentAmount = normalize_amount($_POST['first_payment_amount'] ?? 0);
            if ($firstPaymentAmount > $acceptanceAmount) {
                throw new RuntimeException('المبلغ المستلم لحجز المقعد لا يمكن أن يتجاوز مبلغ القبول.');
            }
            $paymentMethod = (string) ($_POST['payment_method'] ?? '');
            if (!in_array($paymentMethod, ['cash', 'bank_transfer'], true)) {
                throw new ReservationValidationException('اختر طريقة الدفع: نقد أو دفع إلكتروني.');
            }
            $reservationTimestamp = time();
            if (reservation_user_can_set_manual_date($reservationUser)) {
                $reservationDateTime = clean_string($_POST['reservation_datetime'] ?? '');
                if ($reservationDateTime !== '') {
                    $manualTimestamp = strtotime($reservationDateTime);
                    if (!$manualTimestamp) {
                        throw new RuntimeException('تاريخ ووقت الحجز غير صحيح.');
                    }
                    $reservationTimestamp = $manualTimestamp;
                }
            }
            $reservationDate = date('Y-m-d', $reservationTimestamp);
            $reservationTime = date('H:i', $reservationTimestamp);
            $requestedPaymentsCount = (int) ($_POST['payments_count'] ?? 0);
            if ($requestedPaymentsCount <= 0) {
                $requestedPaymentsCount = $paymentPlan === $classPaymentPlan
                    ? $classInstallmentsCount
                    : reservation_payment_plan_count($paymentPlan, (string) $registrationYear['start_date'], $reservationDate);
            }
            $paymentsCount = reservation_selected_payment_plan_count(
                $paymentPlan,
                (string) $registrationYear['start_date'],
                $reservationDate,
                $requestedPaymentsCount
            );
            $studentMode = $_POST['student_mode'] ?? 'existing';
            $isNewStudent = $studentMode === 'new';
            $studentId = (int) ($_POST['student_id'] ?? 0);
            $payerName = clean_string($_POST['payer_name'] ?? '');
            if ($payerName === '') {
                throw new RuntimeException('اسم الدافع مطلوب لإكمال حجز المقعد.');
            }
            $paymentPlanLabel = $paymentPlan === 'monthly' ? 'دفعات شهرية' : 'دفعات محددة يدوياً';
            $notes = trim(clean_string($_POST['notes'] ?? '') . "\n" . 'وقت الحجز: ' . $reservationTime . "\n" . 'خطة الدفعات: ' . $paymentPlanLabel . ' / العدد: ' . $paymentsCount);

            $reservationStep = 'بدء عملية الحجز';
            $pdo->beginTransaction();

            // Ensure a dedicated receivables account exists even when this is
            // an existing student who already has installments for the year.
            ensure_system_account($pdo, '1200');
            student_receivables_account_id($academicYearId, $pdo);

            if ($studentMode === 'new') {
                $reservationStep = 'إضافة الطالب الجديد';
                if (clean_string($_POST['new_full_name'] ?? '') === '' || clean_string($_POST['new_guardian_phone'] ?? '') === '') {
                    throw new RuntimeException('أكمل الاسم الرباعي ورقم الهاتف للطالب الجديد.');
                }
                $newFullName = reservation_four_part_name((string) ($_POST['new_full_name'] ?? ''));
                $guardianPhone = reservation_phone_number((string) ($_POST['new_guardian_phone'] ?? ''), 'رقم هاتف ولي الأمر');
                $duplicateStudent = fetch_one(
                    $pdo,
                    "SELECT id, student_code, full_name
                     FROM students
                     WHERE full_name = ? AND deleted_at IS NULL
                     ORDER BY id
                     LIMIT 1
                     FOR UPDATE",
                    [$newFullName]
                );
                if ($duplicateStudent) {
                    throw new ReservationValidationException(
                        'الطالب ' . $duplicateStudent['full_name']
                        . ' موجود مسبقاً برقم ' . $duplicateStudent['student_code']
                        . '، اختره من قائمة الطلاب بدلاً من إضافته مرة أخرى.'
                    );
                }
                $guardianName = $payerName ?: 'ولي الأمر';
                $studentCode = next_serial($pdo, 'students', 'student_code', 'STU');
                $studentStatement = $pdo->prepare(
                    "INSERT INTO students
                    (student_code, full_name, birth_date, gender, national_id, address, guardian_name, guardian_phone, alternate_phone,
                     school_id, stage_id, class_id, academic_year_id, status, notes, annual_fee, payment_plan, created_by, created_at)
                     VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 'reserved', ?, ?, ?, ?, NOW())"
                );
                $studentStatement->execute([
                    $studentCode,
                    $newFullName,
                    null,
                    'male',
                    '',
                    '',
                    $guardianName,
                    $guardianPhone,
                    '',
                    $schoolId,
                    $stageId,
                    $classId,
                    $academicYearId,
                    'تمت إضافته من نافذة حجز مقعد.',
                    $originalFee,
                    $paymentPlan,
                    (int) $_SESSION['user_id'],
                ]);
                $studentId = (int) $pdo->lastInsertId();
                log_audit($pdo, 'create', 'students', $studentId, null, ['student_code' => $studentCode, 'status' => 'reserved']);
            }

            $reservationStep = 'التحقق من بيانات الطالب';
            $student = fetch_one(
                $pdo,
                "SELECT * FROM students WHERE id = ? AND deleted_at IS NULL FOR UPDATE",
                [$studentId]
            );
            if (!$student) {
                throw new RuntimeException('اختر طالباً مسجلاً أو أضف طالباً جديداً لإكمال الحجز.');
            }
            if (!cashbox_user_can_access_school($pdo, (int) $student['school_id'], current_user($pdo))) {
                throw new RuntimeException('لا تملك صلاحية استخدام هذا الطالب في حجز مقعد.');
            }
            reservation_assert_student_can_book_year($pdo, $studentId, $registrationYear);
            reservation_assert_not_duplicated($pdo, $studentId, $academicYearId);
            $reservationPhone = reservation_phone_number((string) ($student['guardian_phone'] ?? ''), 'رقم هاتف ولي الأمر');

            // The reservation may target a future year, so keep that placement
            // independently instead of overwriting the student's current year.
            ensure_student_academic_record_for_year(
                $pdo,
                $studentId,
                $academicYearId,
                $schoolId,
                $stageId,
                $classId,
                (int) ($_SESSION['user_id'] ?? 0)
            );

            $reservationStep = 'إنشاء سجل حجز المقعد';
            $reservationCode = next_serial($pdo, 'seat_reservations', 'reservation_code', 'RSV');
            $reservationStatement = $pdo->prepare(
                "INSERT INTO seat_reservations
                (reservation_code, student_id, student_name, guardian_name, phone, requested_school_id, requested_stage_id,
                 requested_class_id, academic_year_id, reservation_date, deposit_amount, status, notes, created_by, created_at)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, NOW())"
            );
            $reservationStatement->execute([
                $reservationCode,
                $studentId,
                $student['full_name'],
                $payerName,
                $reservationPhone,
                $schoolId,
                $stageId,
                $classId,
                $academicYearId,
                $reservationDate,
                $firstPaymentAmount,
                'confirmed',
                $notes,
                (int) $_SESSION['user_id'],
            ]);
            $reservationId = (int) $pdo->lastInsertId();

            $reservationStep = 'إنشاء الأقساط الدراسية';
            $existingInstallments = (int) fetch_value(
                $pdo,
                "SELECT COUNT(*)
                 FROM installments
                 WHERE student_id = ? AND academic_year_id = ?
                   AND deleted_at IS NULL
                   AND status <> 'void'",
                [$studentId, $academicYearId],
                0
            );
            if ($existingInstallments === 0 && $acceptanceAmount > 0) {
                create_installments_for_student(
                    $pdo,
                    $studentId,
                    $academicYearId,
                    $acceptanceAmount,
                    $paymentPlan,
                    $paymentsCount,
                    $reservationId,
                    $reservationDate,
                    $firstPaymentAmount
                );
            }

            $currentYear = current_academic_year($pdo);
            $shouldUpdateCurrentPlacement = $isNewStudent
                || (int) ($student['academic_year_id'] ?? 0) === $academicYearId
                || (int) ($currentYear['id'] ?? 0) === $academicYearId;
            if ($shouldUpdateCurrentPlacement) {
                $pdo->prepare(
                    "UPDATE students
                     SET school_id = ?, stage_id = ?, class_id = ?, academic_year_id = ?, annual_fee = ?, payment_plan = ?,
                         status = CASE WHEN status = 'withdrawn' THEN 'reserved' ELSE status END,
                         updated_at = NOW()
                     WHERE id = ?"
                )->execute([$schoolId, $stageId, $classId, $academicYearId, $originalFee, $paymentPlan, $studentId]);
            }

            $reservationStep = 'تسجيل الأثر المحاسبي للحجز';
            $financialVouchers = [];
            if ($existingInstallments === 0) {
                if ($discountAmount > 0) {
                    $hasReservationDiscountLink = database_column_exists($pdo, 'discounts', 'seat_reservation_id');
                    $discountStatement = $pdo->prepare($hasReservationDiscountLink
                        ? "INSERT INTO discounts (student_id, installment_id, seat_reservation_id, amount, reason, approved_by, status, created_by, created_at)
                           VALUES (?, NULL, ?, ?, ?, ?, 'approved', ?, NOW())"
                        : "INSERT INTO discounts (student_id, installment_id, amount, reason, approved_by, status, created_by, created_at)
                           VALUES (?, NULL, ?, ?, ?, 'approved', ?, NOW())"
                    );
                    $discountValues = [
                        $studentId,
                        $discountAmount,
                        'تخفيض معتمد عند حجز المقعد ' . $reservationCode,
                        (int) $_SESSION['user_id'],
                        (int) $_SESSION['user_id'],
                    ];
                    if ($hasReservationDiscountLink) {
                        array_splice($discountValues, 1, 0, [$reservationId]);
                    }
                    $discountStatement->execute($discountValues);
                }

                $financialVouchers = register_reservation_financial_effects($pdo, [
                    'reservation_id' => $reservationId,
                    'reservation_code' => $reservationCode,
                    'student_id' => $studentId,
                    'student_name' => $student['full_name'],
                    'school_id' => $schoolId,
                    'academic_year_id' => $academicYearId,
                    'gross_fee' => $originalFee,
                    'discount_amount' => $discountAmount,
                    'voucher_date' => $reservationDate,
                    'created_by' => (int) $_SESSION['user_id'],
                ]);
            }

            $reservationStep = 'تسجيل تدقيق الحجز';
            log_audit($pdo, 'create', 'seat_reservations', $reservationId, null, [
                'reservation_code' => $reservationCode,
                'student_id' => $studentId,
                'original_fee' => $originalFee,
                'discount_amount' => $discountAmount,
                'acceptance_amount' => $acceptanceAmount,
                'first_payment_amount' => $firstPaymentAmount,
                'payment_plan' => $paymentPlan,
                'payments_count' => $paymentsCount,
                'academic_year_id' => $academicYearId,
                'financial_vouchers' => $financialVouchers,
            ]);

            if ($firstPaymentAmount > 0) {
                $reservationStep = 'تسجيل الدفعة الأولى والوصل';
                $allocations = reservation_open_installment_allocations($pdo, $studentId, $academicYearId, $firstPaymentAmount);
                if ($allocations) {
                    $paymentId = create_student_payment($pdo, [
                        'student_id' => $studentId,
                        'payer_name' => $payerName,
                        'payer_relation' => 'ولي الأمر',
                        'payment_method' => $paymentMethod,
                        'amount' => array_sum($allocations),
                        'seat_reservation_id' => $reservationId,
                        'payment_date' => $reservationDate,
                        'received_by' => (int) ($_POST['received_by_user_id'] ?? $_SESSION['user_id']),
                        'allow_receiver_selection' => true,
                        'notes' => 'دفعة أولى لحجز مقعد للعام الدراسي ' . ($registrationYear['name'] ?? '-')
                            . ' رقم ' . $reservationCode
                            . ' - وقت وتاريخ الحجز ' . short_date($reservationDate) . ' ' . $reservationTime,
                    ], $allocations);
                    $pdo->prepare("UPDATE receipts SET receipt_type = 'reservation_deposit', updated_at = NOW() WHERE payment_id = ?")
                        ->execute([$paymentId]);
                }
            }

            $reservationStep = 'اعتماد الحجز';
            $pdo->commit();

            set_flash('success', $paymentId ? 'تم حجز المقعد وإنشاء الدفعة والوصل بنجاح.' : 'تم حجز المقعد بنجاح.');
            if (!empty($_POST['print_after']) && $paymentId) {
                redirect('modules/payments/print_receipt.php?id=' . $paymentId . '&autoprint=1');
            }
        } catch (Throwable $exception) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            $reference = app_error_reference();
            error_log(sprintf(
                '[%s] Reservation save failed at "%s". student_mode=%s school_id=%d class_id=%d. %s',
                $reference,
                $reservationStep,
                (string) ($_POST['student_mode'] ?? 'existing'),
                (int) ($_POST['requested_school_id'] ?? 0),
                (int) ($_POST['requested_class_id'] ?? 0),
                $exception->getMessage()
            ));
            app_log_throwable($exception, $reference);
            $message = $exception instanceof ReservationValidationException
                ? $exception->getMessage()
                : 'تعذر حفظ حجز المقعد في مرحلة: ' . $reservationStep . '. رقم المتابعة: ' . $reference;
            // Database structure is shown only to the system administrator, never to regular staff.
            if (!($exception instanceof ReservationValidationException)
                && (can('settings.manage') || reservation_user_can_set_manual_date($reservationUser ?? null))) {
                $detail = reservation_exception_detail($exception);
                if ($detail !== '') {
                    $message .= '. التشخيص: ' . $detail;
                }
            }
            set_flash('danger', $message);
        }

        redirect('modules/students/reservations.php');
    }

    if ($action === 'correct_reservation_placement') {
        $correctionStep = 'التحقق من بيانات التصحيح الإداري';
        try {
            require_system_administrator();
            $reservationId = (int) ($_POST['reservation_id'] ?? 0);
            $schoolId = (int) ($_POST['requested_school_id'] ?? 0);
            $classId = (int) ($_POST['requested_class_id'] ?? 0);
            $reason = clean_string($_POST['correction_reason'] ?? '');
            if ($reservationId <= 0 || $schoolId <= 0 || $classId <= 0) {
                throw new ReservationValidationException('حدد الحجز والمدرسة والصف بصورة صحيحة.');
            }
            if (mb_strlen($reason) < 5) {
                throw new ReservationValidationException('اكتب سبب التصحيح الإداري بوضوح، بخمسة أحرف على الأقل.');
            }

            $pdo->beginTransaction();
            $reservation = fetch_one(
                $pdo,
                "SELECT *
                 FROM seat_reservations
                 WHERE id = ? AND deleted_at IS NULL
                 FOR UPDATE",
                [$reservationId]
            );
            if (!$reservation) {
                throw new RuntimeException('الحجز المطلوب غير موجود.');
            }
            if ((string) $reservation['status'] === 'cancelled') {
                throw new RuntimeException('لا يمكن تصحيح حجز ملغى.');
            }

            $studentId = (int) ($reservation['student_id'] ?? 0);
            $student = fetch_one(
                $pdo,
                "SELECT id, school_id, stage_id, class_id, academic_year_id, status
                 FROM students
                 WHERE id = ? AND deleted_at IS NULL
                 FOR UPDATE",
                [$studentId]
            );
            if (!$student) {
                throw new RuntimeException('الطالب المرتبط بالحجز غير موجود.');
            }

            $correctionStep = 'التحقق من المدرسة والصف الجديدين';
            $targetClass = fetch_one(
                $pdo,
                "SELECT classes.id, classes.school_id, classes.stage_id, classes.name AS class_name,
                        schools.name AS school_name
                 FROM classes
                 INNER JOIN schools ON schools.id = classes.school_id
                 WHERE classes.id = ?
                   AND classes.school_id = ?
                   AND classes.deleted_at IS NULL
                   AND classes.status = 'active'
                   AND schools.deleted_at IS NULL
                   AND schools.status = 'active'
                 LIMIT 1",
                [$classId, $schoolId]
            );
            if (!$targetClass) {
                throw new ReservationValidationException('الصف المختار غير موجود أو لا يتبع للمدرسة المحددة.');
            }

            $oldSchoolId = (int) ($reservation['requested_school_id'] ?? 0);
            $oldStageId = (int) ($reservation['requested_stage_id'] ?? 0);
            $oldClassId = (int) ($reservation['requested_class_id'] ?? 0);
            $academicYearId = (int) ($reservation['academic_year_id'] ?? 0);
            $stageId = (int) $targetClass['stage_id'];
            if ($oldSchoolId === $schoolId && $oldClassId === $classId) {
                throw new ReservationValidationException('اختر مدرسة أو صفاً مختلفاً لإجراء التصحيح.');
            }
            if ($academicYearId <= 0) {
                throw new RuntimeException('لا توجد سنة دراسية مرتبطة بالحجز.');
            }

            $correctionStep = 'تحديث التصنيف الإداري للحجز والطالب';
            $pdo->prepare(
                "UPDATE seat_reservations
                 SET requested_school_id = ?, requested_stage_id = ?, requested_class_id = ?, updated_at = NOW()
                 WHERE id = ?"
            )->execute([$schoolId, $stageId, $classId, $reservationId]);

            ensure_student_academic_record_for_year(
                $pdo,
                $studentId,
                $academicYearId,
                $schoolId,
                $stageId,
                $classId,
                (int) ($_SESSION['user_id'] ?? 0)
            );

            $studentPlacementUpdated = (int) ($student['academic_year_id'] ?? 0) === $academicYearId;
            if ($studentPlacementUpdated) {
                $pdo->prepare(
                    "UPDATE students
                     SET school_id = ?, stage_id = ?, class_id = ?, updated_at = NOW()
                     WHERE id = ?"
                )->execute([$schoolId, $stageId, $classId, $studentId]);
            }

            log_audit($pdo, 'correct_reservation_placement', 'seat_reservations', $reservationId, [
                'student_id' => $studentId,
                'academic_year_id' => $academicYearId,
                'school_id' => $oldSchoolId,
                'stage_id' => $oldStageId,
                'class_id' => $oldClassId,
            ], [
                'student_id' => $studentId,
                'academic_year_id' => $academicYearId,
                'school_id' => $schoolId,
                'stage_id' => $stageId,
                'class_id' => $classId,
                'school_name' => (string) $targetClass['school_name'],
                'class_name' => (string) $targetClass['class_name'],
                'reason' => $reason,
                'administrative_only' => true,
                'student_current_placement_updated' => $studentPlacementUpdated,
                'financial_records_changed' => false,
            ]);

            $pdo->commit();
            invalidate_financial_ui_cache();
            set_flash(
                'success',
                'تم تصحيح مدرسة وصف الطالب إدارياً من دون تعديل الأقساط أو المدفوعات أو القيود المحاسبية.'
            );
        } catch (Throwable $exception) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            $reference = app_error_reference();
            app_log_throwable($exception, $reference);
            $message = $exception instanceof ReservationValidationException
                ? $exception->getMessage()
                : 'تعذر تصحيح المدرسة والصف عند مرحلة "' . $correctionStep . '": '
                    . safe_exception_message($exception)
                    . ' رقم المتابعة: ' . $reference;
            set_flash('danger', $message);
        }

        redirect('modules/students/reservations.php');
    }

    if ($action === 'edit_reservation') {
        $editStep = 'التحقق من بيانات التعديل';
        try {
            require_system_administrator();
            $reservationId = (int) ($_POST['reservation_id'] ?? 0);
            $studentName = reservation_four_part_name((string) ($_POST['student_name'] ?? ''));
            $guardianName = clean_string($_POST['guardian_name'] ?? '');
            $phone = reservation_phone_number((string) ($_POST['phone'] ?? ''), 'رقم هاتف ولي الأمر');
            $schoolId = (int) ($_POST['requested_school_id'] ?? 0);
            $classId = (int) ($_POST['requested_class_id'] ?? 0);
            $academicYearId = (int) ($_POST['academic_year_id'] ?? 0);
            $notes = clean_string($_POST['notes'] ?? '');
            $payerRelation = clean_string($_POST['payer_relation'] ?? 'ولي الأمر') ?: 'ولي الأمر';
            $paymentMethod = (string) ($_POST['payment_method'] ?? '');
            if (!in_array($paymentMethod, ['cash', 'bank_transfer'], true)) {
                throw new ReservationValidationException('اختر طريقة الدفع: نقد أو دفع إلكتروني.');
            }
            $receivedByUserId = (int) ($_POST['received_by_user_id'] ?? 0);
            $paymentPlan = in_array($_POST['payment_plan_mode'] ?? '', ['custom', 'monthly'], true)
                ? (string) $_POST['payment_plan_mode']
                : 'custom';
            $requestedPaymentsCount = (int) ($_POST['payments_count'] ?? 0);
            $originalFee = normalize_amount($_POST['original_fee'] ?? 0);
            $discountAmount = normalize_amount($_POST['discount_amount'] ?? 0);
            $firstPaymentAmount = normalize_amount($_POST['first_payment_amount'] ?? 0);
            if ($guardianName === '') {
                throw new RuntimeException('اسم ولي الأمر أو الدافع مطلوب.');
            }
            if ($originalFee <= 0.001) {
                throw new RuntimeException('قيمة القسط السنوي يجب أن تكون أكبر من صفر.');
            }
            if ($discountAmount < 0 || $discountAmount > $originalFee) {
                throw new RuntimeException('مبلغ التخفيض يجب أن يكون بين صفر وقيمة القسط السنوي.');
            }
            $acceptanceAmount = max(0.0, $originalFee - $discountAmount);
            if ($firstPaymentAmount < 0 || $firstPaymentAmount > $acceptanceAmount) {
                throw new RuntimeException('المبلغ المقبوض لا يمكن أن يتجاوز المبلغ المطلوب بعد التخفيض.');
            }

            $editStep = 'قفل الحجز وقراءة أثره المالي';
            $pdo->beginTransaction();
            $reservation = fetch_one(
                $pdo,
                "SELECT seat_reservations.*, students.full_name AS linked_student_name,
                        students.guardian_name AS linked_guardian_name, students.guardian_phone AS linked_guardian_phone,
                        students.school_id AS student_school_id, students.stage_id AS student_stage_id,
                        students.class_id AS student_class_id, students.academic_year_id AS student_academic_year_id,
                        students.status AS student_status, students.payment_plan AS student_payment_plan
                 FROM seat_reservations
                 LEFT JOIN students ON students.id = seat_reservations.student_id AND students.deleted_at IS NULL
                 WHERE seat_reservations.id = ? AND seat_reservations.deleted_at IS NULL
                 FOR UPDATE",
                [$reservationId]
            );
            if (!$reservation) {
                throw new RuntimeException('الحجز المطلوب غير موجود.');
            }
            if (in_array($reservation['status'], ['cancelled', 'converted'], true)) {
                throw new RuntimeException('لا يمكن تعديل حجز ملغى أو مكتمل.');
            }

            $editStep = 'التحقق من المدرسة والصف والسنة الدراسية';
            $targetClass = fetch_one(
                $pdo,
                "SELECT id, school_id, stage_id, annual_fee, installments_count
                 FROM classes WHERE id = ? AND deleted_at IS NULL AND status = 'active'",
                [$classId]
            );
            if (!$targetClass || (int) $targetClass['school_id'] !== $schoolId) {
                throw new RuntimeException('الصف المختار غير موجود أو لا يتبع للمدرسة المحددة.');
            }
            $targetClass = array_merge($targetClass, class_finance_settings($pdo, $classId));
            $targetYear = fetch_one(
                $pdo,
                "SELECT * FROM academic_years WHERE id = ? AND deleted_at IS NULL AND status = 'active'",
                [$academicYearId]
            );
            if (!$targetYear) {
                throw new RuntimeException('السنة الدراسية المختارة غير متاحة.');
            }

            $reservationDate = (string) $reservation['reservation_date'];
            $requestedDate = clean_string($_POST['reservation_date'] ?? '');
            if ($requestedDate !== '') {
                $dateObject = DateTimeImmutable::createFromFormat('!Y-m-d', $requestedDate);
                if (!$dateObject || $dateObject->format('Y-m-d') !== $requestedDate) {
                    throw new RuntimeException('تاريخ الحجز غير صحيح.');
                }
                $reservationDate = $requestedDate;
            }
            if (function_exists('assert_financial_period_is_open')) {
                assert_financial_period_is_open($pdo, (string) $reservation['reservation_date']);
                assert_financial_period_is_open($pdo, $reservationDate);
            }
            $paymentsCount = reservation_selected_payment_plan_count(
                $paymentPlan,
                (string) $targetYear['start_date'],
                $reservationDate,
                $requestedPaymentsCount
            );
            $paymentPlanLabel = $paymentPlan === 'monthly' ? 'دفعات شهرية' : 'دفعات محددة يدوياً';
            $notes = preg_replace('/(?:^|\R)خطة الدفعات:.*(?:\R|$)/u', "\n", $notes) ?? $notes;
            $notes = trim($notes) . "\n" . 'خطة الدفعات: ' . $paymentPlanLabel . ' / العدد: ' . $paymentsCount;

            $studentId = (int) ($reservation['student_id'] ?? 0);
            if ($studentId <= 0) {
                throw new RuntimeException('لا يوجد طالب مرتبط بهذا الحجز.');
            }
            reservation_assert_not_duplicated($pdo, $studentId, $academicYearId, $reservationId);
            $placementChanged = $schoolId !== (int) $reservation['requested_school_id']
                || $classId !== (int) $reservation['requested_class_id']
                || $academicYearId !== (int) $reservation['academic_year_id'];
            if ($placementChanged && $academicYearId !== (int) $reservation['academic_year_id']) {
                reservation_assert_student_can_book_year($pdo, $studentId, $targetYear);
            }

            if (!database_column_exists($pdo, 'installments', 'seat_reservation_id')
                || !database_column_exists($pdo, 'discounts', 'seat_reservation_id')) {
                throw new RuntimeException('تحديث قاعدة البيانات الخاص بربط الحجز بالأقساط غير مثبت.');
            }

            $oldInstallments = fetch_all(
                $pdo,
                "SELECT *
                 FROM installments
                 WHERE seat_reservation_id = ? AND deleted_at IS NULL
                 ORDER BY sequence_number, id
                 FOR UPDATE",
                [$reservationId]
            );
            $oldInstallmentIds = array_map(static fn(array $row): int => (int) $row['id'], $oldInstallments);
            if ($oldInstallmentIds) {
                $placeholders = implode(',', array_fill(0, count($oldInstallmentIds), '?'));
                $settlementCount = (int) fetch_value(
                    $pdo,
                    "SELECT
                        (SELECT COUNT(*) FROM exemptions
                         WHERE installment_id IN ({$placeholders})
                           AND status = 'approved' AND deleted_at IS NULL)
                        +
                        (SELECT COUNT(*) FROM discounts
                         WHERE installment_id IN ({$placeholders})
                           AND status = 'approved' AND deleted_at IS NULL)",
                    array_merge($oldInstallmentIds, $oldInstallmentIds),
                    0
                );
                if ($settlementCount > 0) {
                    throw new RuntimeException('لا يمكن إعادة بناء حجز عليه تسوية أو إعفاء لقسط. اعكس التسوية أولاً ثم أعد التعديل.');
                }
            }

            $linkedPayments = reservation_linked_completed_payments(
                $pdo,
                $reservationId,
                (string) $reservation['reservation_code']
            );
            $depositPayment = null;
            $otherPayments = [];
            foreach ($linkedPayments as $payment) {
                if ((int) $payment['active_allocation_count'] !== (int) $payment['reservation_allocation_count']
                    && (int) $payment['reservation_allocation_count'] > 0) {
                    throw new RuntimeException(
                        'المدفوعة ' . $payment['payment_code']
                        . ' موزعة على أكثر من حجز ولا يمكن تعديلها آلياً من شاشة الحجز.'
                    );
                }
                if ($depositPayment === null && (int) $payment['is_reservation_deposit'] === 1) {
                    $depositPayment = $payment;
                } else {
                    $otherPayments[] = $payment;
                }
            }
            $otherPaymentsAmount = array_sum(array_map(
                static fn(array $payment): float => (float) $payment['total_amount'],
                $otherPayments
            ));
            if ($firstPaymentAmount + $otherPaymentsAmount > $acceptanceAmount + 0.001) {
                throw new RuntimeException(
                    'المقبوضات بعد التعديل تتجاوز صافي القسط. المقبوضات الأخرى المرتبطة بالحجز: '
                    . money_iqd($otherPaymentsAmount)
                );
            }

            $otherTargetInstallments = (int) fetch_value(
                $pdo,
                "SELECT COUNT(*)
                 FROM installments
                 WHERE student_id = ? AND academic_year_id = ?
                   AND deleted_at IS NULL
                   AND status <> 'void'
                   AND (seat_reservation_id IS NULL OR seat_reservation_id <> ?)",
                [$studentId, $academicYearId, $reservationId],
                0
            );
            if ($otherTargetInstallments > 0) {
                throw new RuntimeException('للطالب أقساط نشطة أخرى في السنة الدراسية المختارة؛ لا يمكن إنشاء جدول أقساط مكرر.');
            }

            $editStep = 'تحديث بيانات الحجز والطالب';
            $stageId = (int) $targetClass['stage_id'];
            $pdo->prepare(
                "UPDATE seat_reservations
                 SET student_name = ?, guardian_name = ?, phone = ?, requested_school_id = ?, requested_stage_id = ?,
                     requested_class_id = ?, academic_year_id = ?, reservation_date = ?, deposit_amount = ?,
                     notes = ?, updated_at = NOW()
                 WHERE id = ?"
            )->execute([
                $studentName, $guardianName, $phone, $schoolId, $stageId,
                $classId, $academicYearId, $reservationDate, $firstPaymentAmount, $notes, $reservationId,
            ]);

            $updateCurrentPlacement = (int) ($reservation['student_academic_year_id'] ?? 0) === (int) $reservation['academic_year_id']
                || ($reservation['student_status'] ?? '') === 'reserved';
            if ($updateCurrentPlacement) {
                $pdo->prepare(
                    "UPDATE students
                     SET full_name = ?, guardian_name = ?, guardian_phone = ?, school_id = ?, stage_id = ?, class_id = ?,
                         academic_year_id = ?, annual_fee = ?, payment_plan = ?,
                         status = CASE WHEN status = 'withdrawn' THEN 'reserved' ELSE status END,
                         updated_at = NOW()
                     WHERE id = ?"
                )->execute([
                    $studentName, $guardianName, $phone, $schoolId, $stageId, $classId, $academicYearId,
                    $originalFee, $paymentPlan, $studentId,
                ]);
            } else {
                $pdo->prepare(
                    "UPDATE students
                     SET full_name = ?, guardian_name = ?, guardian_phone = ?, updated_at = NOW()
                     WHERE id = ?"
                )->execute([$studentName, $guardianName, $phone, $studentId]);
            }

            ensure_student_academic_record_for_year(
                $pdo,
                $studentId,
                $academicYearId,
                $schoolId,
                $stageId,
                $classId,
                (int) ($_SESSION['user_id'] ?? 0)
            );

            $oldAcademicYearId = (int) ($reservation['academic_year_id'] ?? 0);
            if ($placementChanged && $oldAcademicYearId > 0 && $oldAcademicYearId !== $academicYearId
                && database_table_exists($pdo, 'student_academic_records')) {
                $otherReservationsInOldYear = (int) fetch_value(
                    $pdo,
                    "SELECT COUNT(*) FROM seat_reservations
                     WHERE student_id = ? AND academic_year_id = ? AND id <> ?
                       AND status NOT IN ('cancelled', 'converted') AND deleted_at IS NULL",
                    [$studentId, $oldAcademicYearId, $reservationId],
                    0
                );
                if ($otherReservationsInOldYear === 0) {
                    $pdo->prepare(
                        "UPDATE student_academic_records
                         SET deleted_at = NOW(), updated_at = NOW()
                         WHERE student_id = ? AND academic_year_id = ? AND deleted_at IS NULL"
                    )->execute([$studentId, $oldAcademicYearId]);
                }
            }

            $editStep = 'إعادة بناء الأقساط والتخفيض';
            $pdo->prepare(
                "UPDATE installments
                 SET status = 'void', remaining_amount = 0,
                     notes = CONCAT(COALESCE(notes, ''), '\nأعيد بناء القسط بعد تعديل حجز المقعد'),
                     updated_at = NOW(), deleted_at = NOW()
                 WHERE seat_reservation_id = ? AND deleted_at IS NULL"
            )->execute([$reservationId]);
            reservation_replace_discount(
                $pdo,
                $reservationId,
                $studentId,
                $discountAmount,
                (string) $reservation['reservation_code'],
                (int) ($_SESSION['user_id'] ?? 0)
            );
            if ($acceptanceAmount > 0.001) {
                create_installments_for_student(
                    $pdo,
                    $studentId,
                    $academicYearId,
                    $acceptanceAmount,
                    $paymentPlan,
                    $paymentsCount,
                    $reservationId,
                    $reservationDate,
                    $firstPaymentAmount
                );
            }

            $editStep = 'تسجيل فرق الاستحقاق والتخفيض';
            $adjustmentVoucherId = adjust_reservation_financial_effects($pdo, [
                'reservation_id' => $reservationId,
                'reservation_code' => $reservation['reservation_code'],
                'student_id' => $studentId,
                'student_name' => $studentName,
                'school_id' => $schoolId,
                'academic_year_id' => $academicYearId,
                'gross_fee' => $originalFee,
                'discount_amount' => $discountAmount,
                'voucher_date' => $reservationDate,
                'created_by' => (int) ($_SESSION['user_id'] ?? 0),
            ]);

            $editStep = 'تحديث المقبوضات والوصولات والصندوق';
            $depositPaymentId = (int) ($depositPayment['id'] ?? 0);
            if ($depositPaymentId > 0 && $firstPaymentAmount <= 0.001) {
                cancel_payment_transaction(
                    $pdo,
                    $depositPaymentId,
                    'إلغاء مبلغ الحجز الأول ضمن تعديل إداري للحجز ' . $reservation['reservation_code']
                );
                $depositPaymentId = 0;
            } elseif ($firstPaymentAmount > 0.001) {
                $depositAllocations = reservation_open_installment_allocations(
                    $pdo,
                    $studentId,
                    $academicYearId,
                    $firstPaymentAmount
                );
                if (abs(array_sum($depositAllocations) - $firstPaymentAmount) > 0.001) {
                    throw new RuntimeException('تعذر توزيع المبلغ المقبوض المعدل على أقساط الطالب.');
                }
                $depositData = [
                    'student_id' => $studentId,
                    'payer_name' => $guardianName,
                    'payer_relation' => $payerRelation,
                    'payment_method' => $paymentMethod,
                    'payment_status' => 'completed',
                    'total_amount' => $firstPaymentAmount,
                    'payment_date' => $reservationDate,
                    'reference_number' => (string) ($depositPayment['reference_number'] ?? ''),
                    'notes' => 'دفعة أولى لحجز مقعد للعام الدراسي ' . ($targetYear['name'] ?? '-')
                        . ' رقم ' . $reservation['reservation_code'],
                    'received_by_user_id' => $receivedByUserId,
                    'allow_receiver_selection' => true,
                ];
                if ($depositPaymentId > 0) {
                    update_payment_transaction($pdo, $depositPaymentId, $depositData, $depositAllocations);
                } else {
                    $depositPaymentId = create_student_payment($pdo, array_merge($depositData, [
                        'amount' => $firstPaymentAmount,
                        'seat_reservation_id' => $reservationId,
                        'received_by' => $receivedByUserId,
                    ]), $depositAllocations);
                    $pdo->prepare(
                        "UPDATE receipts
                         SET receipt_type = 'reservation_deposit', updated_at = NOW()
                         WHERE payment_id = ?"
                    )->execute([$depositPaymentId]);
                }
            }

            foreach ($otherPayments as $payment) {
                $paymentAmount = (float) $payment['total_amount'];
                $allocations = reservation_open_installment_allocations(
                    $pdo,
                    $studentId,
                    $academicYearId,
                    $paymentAmount
                );
                if (abs(array_sum($allocations) - $paymentAmount) > 0.001) {
                    throw new RuntimeException('تعذر إعادة توزيع المدفوعة ' . $payment['payment_code'] . ' على الأقساط المعدلة.');
                }
                update_payment_transaction($pdo, (int) $payment['id'], [
                    'student_id' => $studentId,
                    'payer_name' => (string) $payment['payer_name'],
                    'payer_relation' => (string) $payment['payer_relation'],
                    'payment_method' => (string) $payment['payment_method'],
                    'total_amount' => $paymentAmount,
                    'payment_date' => (string) $payment['payment_date'],
                    'reference_number' => (string) ($payment['reference_number'] ?? ''),
                    'notes' => (string) ($payment['notes'] ?? ''),
                    'received_by_user_id' => (int) $payment['received_by_user_id'],
                ], $allocations);
            }

            $newValues = [
                'student_name' => $studentName,
                'guardian_name' => $guardianName,
                'phone' => $phone,
                'requested_school_id' => $schoolId,
                'requested_stage_id' => $stageId,
                'requested_class_id' => $classId,
                'academic_year_id' => $academicYearId,
                'reservation_date' => $reservationDate,
                'original_fee' => $originalFee,
                'discount_amount' => $discountAmount,
                'acceptance_amount' => $acceptanceAmount,
                'first_payment_amount' => $firstPaymentAmount,
                'payment_method' => $paymentMethod,
                'received_by_user_id' => $receivedByUserId,
                'payment_plan' => $paymentPlan,
                'payments_count' => $paymentsCount,
                'notes' => $notes,
                'installments_rebuilt' => true,
                'deposit_payment_id' => $depositPaymentId ?: null,
                'adjustment_voucher_id' => $adjustmentVoucherId,
            ];
            log_audit($pdo, 'edit_seat_reservation', 'seat_reservations', $reservationId, $reservation, $newValues);
            $pdo->commit();
            invalidate_financial_ui_cache();
            set_flash('success', 'تم تعديل الحجز وتحديث الأقساط والمقبوضات والوصل والسند والصندوق بنجاح.');
        } catch (Throwable $exception) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            $reference = app_error_reference();
            app_log_throwable($exception, $reference);
            $message = $exception instanceof ReservationValidationException
                ? $exception->getMessage()
                : 'تعذر تعديل الحجز عند مرحلة "' . $editStep . '": '
                    . safe_exception_message($exception)
                    . ' رقم المتابعة: ' . $reference;
            set_flash(
                'danger',
                $message
            );
        }

        redirect('modules/students/reservations.php');
    }

    if ($action === 'cancel_reservation') {
        try {
            $reservationId = (int) ($_POST['reservation_id'] ?? 0);
            $reason = clean_string($_POST['cancellation_reason'] ?? '');
            if ($reason === '') {
                throw new RuntimeException('سبب إلغاء الحجز مطلوب.');
            }

            $pdo->beginTransaction();
            $reservation = fetch_one(
                $pdo,
                "SELECT seat_reservations.*, students.id AS linked_student_id, students.full_name AS linked_student_name,
                        students.status AS student_status, students.annual_fee, students.academic_year_id AS student_academic_year_id,
                        students.school_id AS student_school_id
                 FROM seat_reservations
                 LEFT JOIN students ON students.id = seat_reservations.student_id AND students.deleted_at IS NULL
                 WHERE seat_reservations.id = ? AND seat_reservations.deleted_at IS NULL
                 FOR UPDATE",
                [$reservationId]
            );
            if (!$reservation) {
                throw new RuntimeException('الحجز المطلوب غير موجود.');
            }
            if (in_array($reservation['status'], ['cancelled', 'converted'], true)) {
                throw new RuntimeException('لا يمكن إلغاء هذا الحجز بعد إلغائه أو تحويله إلى طالب رسمي.');
            }
            if (!cashbox_user_can_access_school($pdo, (int) $reservation['requested_school_id'], current_user($pdo))) {
                throw new RuntimeException('لا تملك صلاحية إلغاء حجز هذه المدرسة.');
            }

            $studentId = (int) ($reservation['student_id'] ?: $reservation['linked_student_id']);
            if ($studentId <= 0) {
                throw new RuntimeException('لا يوجد طالب مرتبط بهذا الحجز لإتمام العكس المحاسبي.');
            }

            $paymentRows = reservation_linked_completed_payments(
                $pdo,
                $reservationId,
                (string) $reservation['reservation_code']
            );
            $collectedAmount = array_sum(array_map(static fn(array $payment): float => (float) $payment['total_amount'], $paymentRows));
            $refundAmount = normalize_amount($_POST['refund_amount'] ?? 0);
            if ($refundAmount > $collectedAmount + 0.001) {
                throw new RuntimeException('المبلغ المسترجع لا يمكن أن يتجاوز إجمالي المبلغ المقبوض من الحجز.');
            }
            $refundMethod = in_array($_POST['refund_method'] ?? 'cash', ['cash', 'bank_transfer', 'card'], true)
                ? $_POST['refund_method']
                : 'cash';

            $activeNetFee = normalize_amount(fetch_value(
                $pdo,
                "SELECT COALESCE(SUM(total_amount), 0)
                 FROM installments
                 WHERE seat_reservation_id = ?
                   AND status <> 'void'
                   AND deleted_at IS NULL",
                [$reservationId],
                0
            ));
            $hasDiscountReservationLink = database_column_exists($pdo, 'discounts', 'seat_reservation_id');
            $discountReservationCriteria = $hasDiscountReservationLink
                ? 'seat_reservation_id = ?'
                : "student_id = ? AND reason LIKE ?";
            $discountReservationParams = $hasDiscountReservationLink
                ? [$reservationId]
                : [$studentId, '%حجز المقعد ' . $reservation['reservation_code'] . '%'];
            $discountAmount = normalize_amount(fetch_value(
                $pdo,
                "SELECT COALESCE(SUM(amount), 0) FROM discounts
                 WHERE {$discountReservationCriteria} AND status = 'approved' AND deleted_at IS NULL",
                $discountReservationParams,
                0
            ));
            if ($discountAmount <= 0.001) {
                $discountAmount = normalize_amount(fetch_value(
                    $pdo,
                    "SELECT COALESCE(SUM(total_debit), 0)
                     FROM vouchers
                     WHERE related_module = 'seat_reservation_discount' AND related_id = ?
                       AND deleted_at IS NULL AND status = 'posted'",
                    [$reservationId],
                    0
                ));
            }
            $grossFee = $activeNetFee + $discountAmount;
            if ($grossFee <= 0.001) {
                $grossFee = normalize_amount($reservation['annual_fee'] ?? 0);
            }

            $voucherId = create_seat_reservation_cancellation_voucher($pdo, [
                'reservation_id' => $reservationId,
                'reservation_code' => $reservation['reservation_code'],
                'student_id' => $studentId,
                'student_name' => $reservation['linked_student_name'] ?: $reservation['student_name'],
                'school_id' => (int) $reservation['requested_school_id'],
                'academic_year_id' => (int) ($reservation['academic_year_id'] ?? $reservation['student_academic_year_id'] ?? 0),
                'gross_fee' => $grossFee,
                'discount_amount' => $discountAmount,
                'collected_amount' => $collectedAmount,
                'refund_amount' => $refundAmount,
                'payment_method' => $refundMethod,
                'voucher_date' => $_POST['cancellation_date'] ?? date('Y-m-d'),
                'reason' => $reason,
                'created_by' => (int) ($_SESSION['user_id'] ?? 0),
            ]);

            $affectedInstallmentIds = [];
            foreach ($paymentRows as $payment) {
                $paymentAllocations = fetch_all(
                    $pdo,
                    "SELECT installment_id
                     FROM payment_allocations
                     WHERE payment_id = ? AND deleted_at IS NULL
                     FOR UPDATE",
                    [(int) $payment['id']]
                );
                foreach ($paymentAllocations as $allocation) {
                    $affectedInstallmentIds[] = (int) $allocation['installment_id'];
                }
                $pdo->prepare("UPDATE payment_allocations SET deleted_at = NOW(), updated_at = NOW() WHERE payment_id = ? AND deleted_at IS NULL")
                    ->execute([(int) $payment['id']]);
                $pdo->prepare(
                    "UPDATE payments
                     SET payment_status = 'reversed', status = 'void', cancelled_by = ?, cancelled_at = NOW(),
                         cancellation_reason = ?, updated_at = NOW()
                     WHERE id = ?"
                )->execute([(int) ($_SESSION['user_id'] ?? 0), 'إلغاء حجز المقعد: ' . $reason, (int) $payment['id']]);
                $pdo->prepare("UPDATE receipts SET status = 'void', updated_at = NOW() WHERE payment_id = ?")
                    ->execute([(int) $payment['id']]);
                log_audit($pdo, 'reverse_payment_for_reservation', 'payments', (int) $payment['id'], [
                    'payment_code' => $payment['payment_code'],
                    'payment_status' => $payment['payment_status'],
                    'total_amount' => $payment['total_amount'],
                ], [
                    'payment_status' => 'reversed',
                    'reservation_id' => $reservationId,
                    'reason' => $reason,
                ]);
            }

            foreach (array_unique($affectedInstallmentIds) as $installmentId) {
                recalculate_payment_installment($pdo, (int) $installmentId);
            }

            if (database_column_exists($pdo, 'installments', 'seat_reservation_id')) {
                $pdo->prepare(
                    "UPDATE installments
                     SET paid_amount = 0, remaining_amount = 0, status = 'void',
                         notes = CONCAT(COALESCE(notes, ''), '\nتم إلغاء حجز المقعد ', ?), updated_at = NOW()
                     WHERE seat_reservation_id = ? AND deleted_at IS NULL"
                )->execute([$reservation['reservation_code'], $reservationId]);
            } elseif (($reservation['student_status'] ?? '') === 'reserved' && !empty($reservation['student_academic_year_id'])) {
                // A legacy reservation student has no other academic enrollment yet, so its current installments are safe to void.
                $pdo->prepare(
                    "UPDATE installments
                     SET paid_amount = 0, remaining_amount = 0, status = 'void',
                         notes = CONCAT(COALESCE(notes, ''), '\nتم إلغاء حجز المقعد ', ?), updated_at = NOW()
                     WHERE student_id = ? AND academic_year_id = ? AND deleted_at IS NULL"
                )->execute([$reservation['reservation_code'], $studentId, (int) ($reservation['academic_year_id'] ?? $reservation['student_academic_year_id'] ?? 0)]);
            }
            $discountUpdateCriteria = $hasDiscountReservationLink
                ? 'seat_reservation_id = ?'
                : "student_id = ? AND reason LIKE ?";
            $discountUpdateParams = $hasDiscountReservationLink
                ? [$reservationId]
                : [$studentId, '%حجز المقعد ' . $reservation['reservation_code'] . '%'];
            $pdo->prepare(
                "UPDATE discounts
                 SET status = 'rejected', updated_at = NOW()
                 WHERE {$discountUpdateCriteria} AND status = 'approved' AND deleted_at IS NULL"
            )->execute($discountUpdateParams);

            $hasCancellationDetails = true;
            foreach (['cancellation_reason', 'refund_amount', 'retained_amount', 'cancelled_at', 'cancelled_by', 'cancellation_voucher_id'] as $column) {
                if (!database_column_exists($pdo, 'seat_reservations', $column)) {
                    $hasCancellationDetails = false;
                    break;
                }
            }
            if ($hasCancellationDetails) {
                $pdo->prepare(
                    "UPDATE seat_reservations
                     SET status = 'cancelled', cancellation_reason = ?, refund_amount = ?, retained_amount = ?,
                         cancelled_at = NOW(), cancelled_by = ?, cancellation_voucher_id = ?, updated_at = NOW()
                     WHERE id = ?"
                )->execute([
                    $reason,
                    $refundAmount,
                    max(0, $collectedAmount - $refundAmount),
                    (int) ($_SESSION['user_id'] ?? 0),
                    $voucherId,
                    $reservationId,
                ]);
            } else {
                $legacyCancellationNote = sprintf(
                    "\nإلغاء الحجز: %s | المسترجع: %s | المستقطع: %s | سند العكس: %s",
                    $reason,
                    number_format($refundAmount, 0, '.', ','),
                    number_format(max(0, $collectedAmount - $refundAmount), 0, '.', ','),
                    $voucherId
                );
                $pdo->prepare(
                    "UPDATE seat_reservations
                     SET status = 'cancelled', notes = CONCAT(COALESCE(notes, ''), ?), updated_at = NOW()
                     WHERE id = ?"
                )->execute([$legacyCancellationNote, $reservationId]);
            }
            if (($reservation['student_status'] ?? '') === 'reserved') {
                $pdo->prepare("UPDATE students SET status = 'withdrawn', updated_at = NOW() WHERE id = ?")
                    ->execute([$studentId]);
            }

            log_audit($pdo, 'cancel_seat_reservation', 'seat_reservations', $reservationId, $reservation, [
                'student_id' => $studentId,
                'gross_fee' => $grossFee,
                'discount_amount' => $discountAmount,
                'collected_amount' => $collectedAmount,
                'refund_amount' => $refundAmount,
                'retained_amount' => max(0, $collectedAmount - $refundAmount),
                'refund_method' => $refundMethod,
                'cancellation_voucher_id' => $voucherId,
                'reason' => $reason,
            ]);
            $pdo->commit();
            set_flash('success', 'تم إلغاء الحجز وعكس القيود المالية وتسجيل الاسترجاع/الاستقطاع بنجاح.');
        } catch (Throwable $exception) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            set_flash('danger', 'تعذر إلغاء الحجز: ' . safe_exception_message($exception));
        }

        redirect('modules/students/reservations.php');
    }

}

$currentReservationUser = current_user($pdo);
$schools = cashbox_visible_schools($pdo, $currentReservationUser);
[$reservationStageScopeSql, $reservationStageScopeParams] = cashbox_scope_sql($pdo, 'education_stages.school_id', $currentReservationUser);
$stages = fetch_all($pdo, "SELECT * FROM education_stages WHERE deleted_at IS NULL AND status = 'active'" . $reservationStageScopeSql . " ORDER BY sort_order", $reservationStageScopeParams);
[$reservationClassScopeSql, $reservationClassScopeParams] = cashbox_scope_sql($pdo, 'classes.school_id', $currentReservationUser);
$classes = fetch_all(
    $pdo,
    "SELECT classes.*, schools.name AS school_name, education_stages.name AS stage_name
     FROM classes
     INNER JOIN schools ON schools.id = classes.school_id
     INNER JOIN education_stages ON education_stages.id = classes.stage_id
     WHERE classes.deleted_at IS NULL AND classes.status = 'active'" . $reservationClassScopeSql . "
     ORDER BY classes.school_id, classes.sort_order",
    $reservationClassScopeParams
);
$years = fetch_all($pdo, "SELECT * FROM academic_years WHERE deleted_at IS NULL AND status = 'active' ORDER BY start_date DESC");
$currentYear = current_academic_year($pdo);
$canManualReservationDate = reservation_user_can_set_manual_date(current_user($pdo));
$academicYearData = array_map(static fn(array $year): array => [
    'id' => (int) $year['id'],
    'start_date' => (string) $year['start_date'],
    'end_date' => (string) $year['end_date'],
    'months' => academic_year_month_count((string) $year['start_date'], (string) $year['end_date']),
], $years);
$users = fetch_all(
    $pdo,
    "SELECT id, name
     FROM users
     WHERE deleted_at IS NULL AND status = 'active' AND is_hidden = 0
     ORDER BY name"
);
$hasPaymentReservationLink = database_column_exists($pdo, 'payments', 'seat_reservation_id');
$reservationDepositPaymentCriteria = $hasPaymentReservationLink
    ? "(payments.seat_reservation_id = seat_reservations.id
        OR (payments.seat_reservation_id IS NULL
            AND payments.notes LIKE CONCAT('%حجز مقعد رقم ', seat_reservations.reservation_code, '%')))"
    : "payments.notes LIKE CONCAT('%حجز مقعد رقم ', seat_reservations.reservation_code, '%')";
$reservationPaymentCriteria = "({$reservationDepositPaymentCriteria}
    OR EXISTS (
        SELECT 1
        FROM payment_allocations AS reservation_payment_allocations
        INNER JOIN installments AS reservation_payment_installments
                ON reservation_payment_installments.id = reservation_payment_allocations.installment_id
        WHERE reservation_payment_allocations.payment_id = payments.id
          AND reservation_payment_allocations.deleted_at IS NULL
          AND reservation_payment_installments.seat_reservation_id = seat_reservations.id
    ))";
[$reservationListScopeSql, $reservationListScopeParams] = cashbox_scope_sql($pdo, 'seat_reservations.requested_school_id', $currentReservationUser);
$reservationSearch = mb_substr(clean_string($_GET['reservation_q'] ?? ''), 0, 100);
$reservationPage = max(1, (int) ($_GET['reservation_page'] ?? 1));
$reservationPerPage = 25;
$reservationWhereSql = 'seat_reservations.deleted_at IS NULL' . $reservationListScopeSql;
$reservationQueryParams = $reservationListScopeParams;
if ($reservationSearch !== '') {
    $reservationWhereSql .= " AND (
        seat_reservations.reservation_code LIKE ?
        OR seat_reservations.student_name LIKE ?
        OR seat_reservations.guardian_name LIKE ?
        OR seat_reservations.phone LIKE ?
        OR students.student_code LIKE ?
        OR schools.name LIKE ?
        OR classes.name LIKE ?
        OR academic_years.name LIKE ?
    )";
    $reservationLike = '%' . $reservationSearch . '%';
    array_push(
        $reservationQueryParams,
        $reservationLike,
        $reservationLike,
        $reservationLike,
        $reservationLike,
        $reservationLike,
        $reservationLike,
        $reservationLike,
        $reservationLike
    );
}
$reservationTotal = (int) fetch_value(
    $pdo,
    "SELECT COUNT(*)
     FROM seat_reservations
     INNER JOIN schools ON schools.id = seat_reservations.requested_school_id
     INNER JOIN classes ON classes.id = seat_reservations.requested_class_id
     LEFT JOIN academic_years ON academic_years.id = seat_reservations.academic_year_id
     LEFT JOIN students ON students.id = seat_reservations.student_id
     WHERE {$reservationWhereSql}",
    $reservationQueryParams
);
$reservationTotalPages = max(1, (int) ceil($reservationTotal / $reservationPerPage));
$reservationPage = min($reservationPage, $reservationTotalPages);
$reservationOffset = ($reservationPage - 1) * $reservationPerPage;
$reservations = fetch_all(
    $pdo,
    "SELECT seat_reservations.*, schools.name AS school_name, classes.name AS class_name,
            classes.annual_fee AS class_annual_fee, classes.installments_count AS class_installments_count,
            academic_years.name AS academic_year_name,
            students.student_code, students.status AS student_status, students.payment_plan AS student_payment_plan,
            COALESCE((
                SELECT SUM(payments.total_amount)
                FROM payments
                WHERE payments.deleted_at IS NULL
                  AND payments.payment_status = 'completed'
                  AND {$reservationPaymentCriteria}
            ), 0) AS collected_amount,
            COALESCE((
                SELECT GROUP_CONCAT(DISTINCT payments.payment_method ORDER BY payments.payment_method SEPARATOR ',')
                FROM payments
                WHERE payments.deleted_at IS NULL
                  AND payments.payment_status = 'completed'
                  AND {$reservationPaymentCriteria}
            ), 'cash') AS payment_methods,
            COALESCE((
                SELECT COUNT(*)
                FROM payments
                WHERE payments.deleted_at IS NULL
                  AND {$reservationPaymentCriteria}
            ), 0) AS reservation_payment_count,
            COALESCE((
                SELECT COUNT(*)
                FROM vouchers
                WHERE vouchers.related_id = seat_reservations.id
                  AND vouchers.related_module IN ('seat_reservation_fee', 'seat_reservation_discount')
                  AND vouchers.status = 'posted'
                  AND vouchers.deleted_at IS NULL
            ), 0) AS reservation_voucher_count,
            COALESCE((
                SELECT SUM(installments.total_amount)
                FROM installments
                WHERE installments.seat_reservation_id = seat_reservations.id
                  AND installments.deleted_at IS NULL
                  AND installments.status <> 'void'
            ), 0) AS reservation_net_fee,
            COALESCE((
                SELECT COUNT(*)
                FROM installments
                WHERE installments.seat_reservation_id = seat_reservations.id
                  AND installments.deleted_at IS NULL
                  AND installments.status <> 'void'
            ), 0) AS reservation_installments_count,
            COALESCE((
                SELECT SUM(discounts.amount)
                FROM discounts
                WHERE discounts.seat_reservation_id = seat_reservations.id
                  AND discounts.status = 'approved'
                  AND discounts.deleted_at IS NULL
            ), 0) AS reservation_discount_amount,
            COALESCE((
                SELECT payments.total_amount
                FROM payments
                WHERE payments.deleted_at IS NULL
                  AND payments.payment_status = 'completed'
                  AND {$reservationDepositPaymentCriteria}
                ORDER BY payments.payment_date, payments.id
                LIMIT 1
            ), seat_reservations.deposit_amount, 0) AS reservation_initial_payment,
            COALESCE((
                SELECT payments.payment_method
                FROM payments
                WHERE payments.deleted_at IS NULL
                  AND payments.payment_status = 'completed'
                  AND {$reservationDepositPaymentCriteria}
                ORDER BY payments.payment_date, payments.id
                LIMIT 1
            ), 'cash') AS reservation_payment_method,
            COALESCE((
                SELECT payments.payer_relation
                FROM payments
                WHERE payments.deleted_at IS NULL
                  AND payments.payment_status = 'completed'
                  AND {$reservationDepositPaymentCriteria}
                ORDER BY payments.payment_date, payments.id
                LIMIT 1
            ), 'ولي الأمر') AS reservation_payer_relation,
            COALESCE((
                SELECT payments.received_by_user_id
                FROM payments
                WHERE payments.deleted_at IS NULL
                  AND payments.payment_status = 'completed'
                  AND {$reservationDepositPaymentCriteria}
                ORDER BY payments.payment_date, payments.id
                LIMIT 1
            ), seat_reservations.created_by) AS reservation_received_by_user_id
     FROM seat_reservations
     INNER JOIN schools ON schools.id = seat_reservations.requested_school_id
     INNER JOIN classes ON classes.id = seat_reservations.requested_class_id
     LEFT JOIN academic_years ON academic_years.id = seat_reservations.academic_year_id
     LEFT JOIN students ON students.id = seat_reservations.student_id
     WHERE {$reservationWhereSql}
     ORDER BY seat_reservations.id DESC
     LIMIT {$reservationPerPage} OFFSET {$reservationOffset}",
    $reservationQueryParams
);
$canEditReservations = is_system_administrator($currentReservationUser);
$canCancelReservations = can_any(['students.reservations.cancel', 'students.manage', 'payments.cancel']);

$classData = array_map(static fn(array $class): array => [
    'id' => (int) $class['id'],
    'school_id' => (int) $class['school_id'],
    'stage_id' => (int) $class['stage_id'],
    'name' => $class['name'],
    'school_name' => $class['school_name'],
    'stage_name' => $class['stage_name'],
    'annual_fee' => (int) $class['annual_fee'],
    'installments_count' => (int) ($class['installments_count'] ?? 3),
], $classes);
include BASE_PATH . '/includes/header.php';
?>
<section class="reservation-workspace">
    <form method="post" class="reservation-form" id="reservationForm">
        <?= csrf_field() ?>
        <input type="hidden" name="action" value="create_reservation">
        <input type="hidden" name="student_mode" id="reservationStudentMode" value="existing">
        <input type="hidden" name="requested_stage_id" id="reservationStageId" value="<?= e((string) ($classes[0]['stage_id'] ?? '')) ?>">

        <div class="reservation-top-grid">
            <div class="reservation-student-picker">
                <span>اختر طالب</span>
                <input type="hidden" name="student_id" id="reservationStudentId">
                <input type="search" id="reservationStudentSearch" placeholder="آخر 10 طلاب أو اكتب اسم الطالب" autocomplete="off">
                <div class="reservation-student-list" id="reservationStudentList"></div>
                <div class="reservation-selected-student" id="reservationSelectedStudent" hidden></div>
            </div>
            <label>
                <span>اختر السنة الدراسية</span>
                <select name="academic_year_id" id="reservationAcademicYear" required>
                    <?php foreach ($years as $year): ?>
                        <option value="<?= e((string) $year['id']) ?>" <?= (int) ($currentYear['id'] ?? 0) === (int) $year['id'] ? 'selected' : '' ?>><?= e($year['name']) ?> (<?= e(short_date($year['start_date'])) ?> - <?= e(short_date($year['end_date'])) ?>)</option>
                    <?php endforeach; ?>
                </select>
            </label>
            <label>
                <span>اختر المدرسة</span>
                <select name="requested_school_id" id="reservationSchoolSelect" required>
                    <?php foreach ($schools as $school): ?>
                        <option value="<?= e((string) $school['id']) ?>"><?= e($school['name']) ?></option>
                    <?php endforeach; ?>
                </select>
            </label>
            <label>
                <span>اختر الصف</span>
                <select name="requested_class_id" id="reservationClassSelect" required></select>
            </label>
        </div>

        <h2 class="reservation-section-title">تفاصيل حجز المقعد</h2>
        <div class="reservation-form-grid">
            <label><span>اسم الدافع</span><input type="text" name="payer_name" id="reservationPayerName" required></label>
            <?php if ($canManualReservationDate): ?>
                <label><span>التاريخ والوقت</span><input type="datetime-local" name="reservation_datetime" id="reservationDateTime" value="<?= date('Y-m-d\TH:i') ?>" required></label>
            <?php else: ?>
                <label><span>التاريخ والوقت</span><input type="text" id="reservationDateTime" data-date-value="<?= e(date('Y-m-d')) ?>" value="<?= e(date('Y/m/d H:i')) ?>" readonly></label>
            <?php endif; ?>
            <label><span>نظام الدفعات</span><select name="payment_plan_mode" id="reservationPaymentPlan"><option value="custom">دفعات محددة يدوياً</option><option value="monthly">دفعات شهرية</option></select></label>
            <label><span id="reservationPaymentsCountLabel">عدد الدفعات المحددة (الحد 4)</span><input type="number" name="payments_count" id="reservationPaymentsCount" min="1" max="4" value="4" required></label>
            <label><span>قيمة الدفعة الشهرية حسب الخطة</span><input type="text" id="reservationInstallmentAmount" readonly data-money-input></label>
            <label><span>المبلغ المستلم لحجز المقعد</span><input name="first_payment_amount" id="reservationFirstPayment" data-money-input placeholder="أدخل المبلغ المقبوض الآن" value="0"></label>
            <label><span>إجمالي المتبقي بعد الدفعة</span><input id="reservationRemainingAfterFirst" data-money-input readonly value="0"></label>
            <label><span>القسط الأصلي</span><input name="original_fee" id="reservationOriginalFee" data-money-input readonly value="0"></label>
            <label><span>التخفيض</span><input name="discount_amount" id="reservationDiscount" data-money-input value="0"></label>
            <label><span>مبلغ القبول</span><input name="acceptance_amount" id="reservationAcceptance" data-money-input readonly value="0"></label>
            <div class="alert alert-info full" id="reservationFinancialSummary">
                المتبقي = القسط الأصلي - التخفيض - المبلغ المستلم لحجز المقعد.
            </div>
            <fieldset class="reservation-payment-method full">
                <legend>اختر طريقة الدفع <span aria-hidden="true">*</span></legend>
                <div class="reservation-payment-method-options">
                    <label>
                        <input type="radio" name="payment_method" value="cash" required>
                        <span>نقد</span>
                    </label>
                    <label>
                        <input type="radio" name="payment_method" value="bank_transfer" required>
                        <span>دفع إلكتروني</span>
                    </label>
                </div>
            </fieldset>
            <label class="full"><span>موظف الاستلام</span>
                <select name="received_by_user_id" required><?php foreach ($users as $user): ?><option value="<?= e((string) $user['id']) ?>" <?= (int) $user['id'] === (int) ($_SESSION['user_id'] ?? 0) ? 'selected' : '' ?>><?= e($user['name']) ?></option><?php endforeach; ?></select>
            </label>
            <label class="full"><span>الملاحظات</span><textarea name="notes" placeholder="أدخل الوصف أو الملاحظات..."></textarea></label>
        </div>

        <div class="reservation-actions">
            <button class="btn btn-primary" type="submit">إضافة</button>
            <button class="btn btn-outline-primary" type="submit" name="print_after" value="1">حفظ وطباعة</button>
            <a class="btn btn-light" href="<?= url('modules/students/reservations.php') ?>">إلغاء</a>
        </div>
    </form>
</section>

<div class="modal-backdrop" id="reservationNewStudentModal">
    <div class="modal reservation-new-student-modal">
        <div class="modal-header"><h2>إضافة طالب جديد</h2><button class="close-modal" type="button" data-close-modal aria-label="إغلاق">×</button></div>
        <div class="modal-body">
            <div class="reservation-new-student-fields">
                <label><span>اسم الطالب (أربعة مقاطع فأكثر)</span><input form="reservationForm" type="text" name="new_full_name" id="reservationFullName" placeholder="الاسم الأول / الثاني / الثالث / الرابع أو أكثر" autocomplete="name"></label>
                <label><span>رقم الهاتف</span><input form="reservationForm" type="tel" name="new_guardian_phone" id="reservationGuardianPhone" inputmode="numeric" maxlength="11" pattern="[0-9٠-٩]{11}" data-iraq-phone placeholder="07XXXXXXXXX"></label>
            </div>
            <div class="form-actions"><button class="btn btn-primary" type="button" id="reservationConfirmNewStudent">حفظ ومتابعة الحجز</button><button class="btn btn-light" type="button" data-close-modal>إلغاء</button></div>
        </div>
    </div>
</div>

<section class="card">
    <div class="card-header">
        <div>
            <h2>حجوزات المقاعد</h2>
            <p class="muted">عدد النتائج: <?= e((string) $reservationTotal) ?></p>
        </div>
        <form method="get" class="action-group">
            <input type="search" name="reservation_q" value="<?= e($reservationSearch) ?>" placeholder="رقم الحجز، الطالب، الهاتف، المدرسة أو الصف">
            <button class="btn btn-primary btn-sm" type="submit">بحث</button>
            <?php if ($reservationSearch !== ''): ?>
                <a class="btn btn-light btn-sm" href="<?= url('modules/students/reservations.php') ?>">مسح</a>
            <?php endif; ?>
        </form>
    </div>
    <div class="table-responsive">
        <table class="table" id="reservationsTable">
            <thead><tr><th>رقم الحجز</th><th>رقم الطالب</th><th>اسم الطالب</th><th>ولي الأمر</th><th>الهاتف</th><th>المدرسة</th><th>الصف</th><th>السنة الدراسية</th><th>التاريخ</th><th>المقبوض</th><th>إجراء</th></tr></thead>
            <tbody>
            <?php foreach ($reservations as $reservation): ?>
                <tr>
                    <td><?= e($reservation['reservation_code']) ?></td>
                    <td><?= e($reservation['student_code'] ?? '-') ?></td>
                    <td><?= e($reservation['student_name']) ?></td>
                    <td><?= e($reservation['guardian_name']) ?></td>
                    <td><?= e($reservation['phone']) ?></td>
                    <td><?= e($reservation['school_name']) ?></td>
                    <td><?= e($reservation['class_name']) ?></td>
                    <td><?= e($reservation['academic_year_name'] ?? '-') ?></td>
                    <td><?= short_date($reservation['reservation_date']) ?></td>
                    <td><?= money_iqd($reservation['collected_amount']) ?></td>
                    <td>
                        <div class="table-row-actions">
                        <?php if ($canEditReservations && $reservation['status'] !== 'cancelled'): ?>
                            <button class="btn btn-light btn-sm" type="button" data-open-modal="correctReservationPlacement<?= e((string) $reservation['id']) ?>">تصحيح المدرسة/الصف</button>
                        <?php endif; ?>
                        <?php if (!in_array($reservation['status'], ['converted', 'cancelled'], true)): ?>
                            <?php if ($canEditReservations): ?>
                                <button class="btn btn-primary btn-sm" type="button" data-open-modal="editReservation<?= e((string) $reservation['id']) ?>">تعديل مالي</button>
                            <?php endif; ?>
                            <?php if ($canCancelReservations): ?>
                                <button class="btn btn-danger btn-sm" type="button" data-open-modal="cancelReservation<?= e((string) $reservation['id']) ?>">إلغاء الحجز</button>
                            <?php elseif (!$canEditReservations): ?>
                                <span class="muted">-</span>
                            <?php endif; ?>
                        <?php elseif ($reservation['status'] === 'cancelled'): ?>
                            <span class="badge badge-muted">ملغى</span>
                        <?php else: ?>
                            <span class="badge badge-success">مكتمل</span>
                        <?php endif; ?>
                        </div>
                    </td>
                </tr>
            <?php endforeach; ?>
            <?php if (!$reservations): ?><tr><td colspan="11"><div class="empty-state">لا توجد حجوزات مقاعد.</div></td></tr><?php endif; ?>
            </tbody>
        </table>
    </div>
    <?php if ($reservationTotalPages > 1): ?>
        <?php
        $reservationPageStart = max(1, $reservationPage - 2);
        $reservationPageEnd = min($reservationTotalPages, $reservationPage + 2);
        $reservationPageUrl = static function (int $page) use ($reservationSearch): string {
            $query = ['reservation_page' => $page];
            if ($reservationSearch !== '') {
                $query['reservation_q'] = $reservationSearch;
            }
            return url('modules/students/reservations.php?' . http_build_query($query));
        };
        ?>
        <nav class="pagination" aria-label="صفحات حجوزات المقاعد">
            <?php if ($reservationPage > 1): ?>
                <a class="btn btn-light btn-sm" href="<?= e($reservationPageUrl($reservationPage - 1)) ?>">السابق</a>
            <?php endif; ?>
            <?php for ($pageNumber = $reservationPageStart; $pageNumber <= $reservationPageEnd; $pageNumber++): ?>
                <a class="btn <?= $pageNumber === $reservationPage ? 'btn-primary' : 'btn-light' ?> btn-sm"
                   href="<?= e($reservationPageUrl($pageNumber)) ?>"
                   <?= $pageNumber === $reservationPage ? 'aria-current="page"' : '' ?>><?= e((string) $pageNumber) ?></a>
            <?php endfor; ?>
            <?php if ($reservationPage < $reservationTotalPages): ?>
                <a class="btn btn-light btn-sm" href="<?= e($reservationPageUrl($reservationPage + 1)) ?>">التالي</a>
            <?php endif; ?>
        </nav>
    <?php endif; ?>
</section>

<?php if ($canEditReservations): ?>
    <?php foreach ($reservations as $reservation): ?>
        <?php if ($reservation['status'] === 'cancelled'): continue; endif; ?>
        <div class="modal-backdrop" id="correctReservationPlacement<?= e((string) $reservation['id']) ?>">
            <div class="modal reservation-edit-modal">
                <div class="modal-header">
                    <div>
                        <h2>تصحيح المدرسة والصف</h2>
                        <p class="muted"><?= e($reservation['student_name']) ?> · <?= e($reservation['academic_year_name'] ?? '-') ?></p>
                    </div>
                    <button class="close-modal" type="button" data-close-modal aria-label="إغلاق">×</button>
                </div>
                <div class="modal-body">
                    <div class="reservation-edit-notice">
                        تصحيح إداري متاح بعد إقفال السنة. لا يغيّر القسط أو التخفيض أو المقبوضات أو السندات أو حركات الصندوق.
                    </div>
                    <form method="post"
                          class="reservation-edit-form"
                          data-reservation-placement-correction-form
                          data-original-school="<?= e((string) $reservation['requested_school_id']) ?>"
                          data-original-class="<?= e((string) $reservation['requested_class_id']) ?>"
                          data-confirm="سيتم تصحيح المدرسة والصف والسجل الأكاديمي فقط من دون تغيير أي حركة مالية. هل تريد المتابعة؟">
                        <?= csrf_field() ?>
                        <input type="hidden" name="action" value="correct_reservation_placement">
                        <input type="hidden" name="reservation_id" value="<?= e((string) $reservation['id']) ?>">
                        <div class="reservation-edit-grid">
                            <label>
                                <span>المدرسة الحالية</span>
                                <input type="text" value="<?= e($reservation['school_name']) ?>" readonly>
                            </label>
                            <label>
                                <span>الصف الحالي</span>
                                <input type="text" value="<?= e($reservation['class_name']) ?>" readonly>
                            </label>
                            <label>
                                <span>المدرسة الصحيحة</span>
                                <select name="requested_school_id" data-correction-school-select required>
                                    <?php foreach ($schools as $school): ?>
                                        <option value="<?= e((string) $school['id']) ?>" <?= (int) $school['id'] === (int) $reservation['requested_school_id'] ? 'selected' : '' ?>><?= e($school['name']) ?></option>
                                    <?php endforeach; ?>
                                </select>
                            </label>
                            <label>
                                <span>الصف الصحيح</span>
                                <select name="requested_class_id" data-correction-class-select data-selected-class="<?= e((string) $reservation['requested_class_id']) ?>" required>
                                    <?php foreach ($classes as $class): ?>
                                        <?php if ((int) $class['school_id'] !== (int) $reservation['requested_school_id']): continue; endif; ?>
                                        <option value="<?= e((string) $class['id']) ?>" <?= (int) $class['id'] === (int) $reservation['requested_class_id'] ? 'selected' : '' ?>><?= e($class['name']) ?></option>
                                    <?php endforeach; ?>
                                </select>
                            </label>
                            <label class="full">
                                <span>سبب التصحيح</span>
                                <textarea name="correction_reason" rows="3" minlength="5" required placeholder="مثال: تصحيح تسجيل الطالبة من مدرسة البنين إلى مدرسة البنات"></textarea>
                            </label>
                        </div>
                        <div class="form-actions">
                            <button class="btn btn-primary" type="submit">حفظ التصحيح الإداري</button>
                            <button class="btn btn-light" type="button" data-close-modal>رجوع</button>
                        </div>
                    </form>
                </div>
            </div>
        </div>
    <?php endforeach; ?>
<?php endif; ?>

<?php if ($canEditReservations): ?>
    <?php foreach ($reservations as $reservation): ?>
        <?php if (in_array($reservation['status'], ['converted', 'cancelled'], true)): continue; endif; ?>
        <?php
        $editDiscountAmount = normalize_amount($reservation['reservation_discount_amount'] ?? 0);
        $editNetFee = normalize_amount($reservation['reservation_net_fee'] ?? 0);
        $editOriginalFee = $editNetFee + $editDiscountAmount;
        if ($editOriginalFee <= 0.001) {
            $editOriginalFee = normalize_amount($reservation['class_annual_fee'] ?? 0);
        }
        $editInitialPayment = normalize_amount($reservation['reservation_initial_payment'] ?? $reservation['deposit_amount'] ?? 0);
        $editInstallmentsCount = (int) ($reservation['reservation_installments_count'] ?? 0);
        if ($editInstallmentsCount <= 0) {
            $editInstallmentsCount = max(1, min(12, (int) ($reservation['class_installments_count'] ?? 4)));
        }
        $editPaymentPlan = $editInstallmentsCount > 4 ? 'monthly' : 'custom';
        ?>
        <div class="modal-backdrop" id="editReservation<?= e((string) $reservation['id']) ?>">
            <div class="modal reservation-edit-modal">
                <div class="modal-header">
                    <div>
                        <h2>تعديل مالي لحجز الطالب</h2>
                        <p class="muted">رقم الحجز: <?= e($reservation['reservation_code']) ?></p>
                    </div>
                    <button class="close-modal" type="button" data-close-modal aria-label="إغلاق">×</button>
                </div>
                <div class="modal-body">
                    <div class="reservation-edit-notice">
                        تعديل مالي خاص بالادمن. عند الحفظ يعيد النظام بناء الأقساط ويحدث المقبوض والوصل والسند والصندوق بقيد فرق مدقق.
                    </div>
                    <form method="post" class="reservation-edit-form" data-reservation-edit-form>
                        <?= csrf_field() ?>
                        <input type="hidden" name="action" value="edit_reservation">
                        <input type="hidden" name="reservation_id" value="<?= e((string) $reservation['id']) ?>">
                        <div class="reservation-edit-grid">
                            <label>
                                <span>اسم الطالب الرباعي</span>
                                <input type="text" name="student_name" value="<?= e($reservation['student_name']) ?>" required>
                            </label>
                            <label>
                                <span>اسم الدافع</span>
                                <input type="text" name="guardian_name" value="<?= e($reservation['guardian_name']) ?>" required>
                            </label>
                            <label>
                                <span>رقم هاتف ولي الأمر</span>
                                <input type="tel" name="phone" value="<?= e($reservation['phone']) ?>" inputmode="numeric" maxlength="11" pattern="[0-9٠-٩]{11}" data-iraq-phone required>
                            </label>
                            <label>
                                <span>صلة الدافع</span>
                                <input type="text" name="payer_relation" value="<?= e((string) ($reservation['reservation_payer_relation'] ?? 'ولي الأمر')) ?>" required>
                            </label>
                            <label>
                                <span>المدرسة</span>
                                <select name="requested_school_id" data-edit-school-select required>
                                    <?php foreach ($schools as $school): ?>
                                        <option value="<?= e((string) $school['id']) ?>" <?= (int) $school['id'] === (int) $reservation['requested_school_id'] ? 'selected' : '' ?>><?= e($school['name']) ?></option>
                                    <?php endforeach; ?>
                                </select>
                            </label>
                            <label>
                                <span>الصف</span>
                                <select name="requested_class_id" data-edit-class-select data-selected-class="<?= e((string) $reservation['requested_class_id']) ?>" required>
                                    <?php foreach ($classes as $class): ?>
                                        <?php if ((int) $class['school_id'] !== (int) $reservation['requested_school_id']): continue; endif; ?>
                                        <option value="<?= e((string) $class['id']) ?>" <?= (int) $class['id'] === (int) $reservation['requested_class_id'] ? 'selected' : '' ?>><?= e($class['name']) ?></option>
                                    <?php endforeach; ?>
                                </select>
                            </label>
                            <label>
                                <span>السنة الدراسية</span>
                                <select name="academic_year_id" required>
                                    <?php foreach ($years as $year): ?>
                                        <option value="<?= e((string) $year['id']) ?>" <?= (int) $year['id'] === (int) $reservation['academic_year_id'] ? 'selected' : '' ?>><?= e($year['name']) ?></option>
                                    <?php endforeach; ?>
                                </select>
                            </label>
                            <label>
                                <span>تاريخ الحجز</span>
                                <input type="date" name="reservation_date" value="<?= e((string) $reservation['reservation_date']) ?>" required>
                            </label>
                            <label>
                                <span>قيمة القسط السنوي</span>
                                <input type="text" name="original_fee" value="<?= e(iqd_number($editOriginalFee)) ?>" inputmode="numeric" data-money-input data-edit-original-fee required>
                            </label>
                            <label>
                                <span>مبلغ التخفيض</span>
                                <input type="text" name="discount_amount" value="<?= e(iqd_number($editDiscountAmount)) ?>" inputmode="numeric" data-money-input data-edit-discount>
                            </label>
                            <label>
                                <span>الصافي بعد التخفيض</span>
                                <input type="text" value="<?= e(iqd_number(max(0, $editOriginalFee - $editDiscountAmount))) ?>" data-edit-acceptance readonly>
                            </label>
                            <label>
                                <span>المبلغ المقبوض من الحجز</span>
                                <input type="text" name="first_payment_amount" value="<?= e(iqd_number($editInitialPayment)) ?>" inputmode="numeric" data-money-input data-edit-first-payment>
                            </label>
                            <label>
                                <span>نظام الدفعات</span>
                                <select name="payment_plan_mode" data-edit-payment-plan required>
                                    <option value="custom" <?= $editPaymentPlan === 'custom' ? 'selected' : '' ?>>دفعات محددة يدوياً</option>
                                    <option value="monthly" <?= $editPaymentPlan === 'monthly' ? 'selected' : '' ?>>دفعات شهرية</option>
                                </select>
                            </label>
                            <label>
                                <span>عدد الدفعات</span>
                                <input type="number" name="payments_count" min="1" max="<?= $editPaymentPlan === 'monthly' ? '12' : '4' ?>" value="<?= e((string) $editInstallmentsCount) ?>" data-edit-payments-count required>
                            </label>
                            <label>
                                <span>طريقة الدفع</span>
                                <select name="payment_method" required>
                                    <option value="cash" <?= ($reservation['reservation_payment_method'] ?? 'cash') === 'cash' ? 'selected' : '' ?>>نقد</option>
                                    <option value="bank_transfer" <?= ($reservation['reservation_payment_method'] ?? '') === 'bank_transfer' ? 'selected' : '' ?>>دفع إلكتروني</option>
                                </select>
                            </label>
                            <label>
                                <span>الموظف المستلم</span>
                                <select name="received_by_user_id" required>
                                    <?php foreach ($users as $user): ?>
                                        <option value="<?= e((string) $user['id']) ?>" <?= (int) $user['id'] === (int) ($reservation['reservation_received_by_user_id'] ?? $reservation['created_by']) ? 'selected' : '' ?>><?= e($user['name']) ?></option>
                                    <?php endforeach; ?>
                                </select>
                            </label>
                            <label class="full">
                                <span>الملاحظات</span>
                                <textarea name="notes" rows="4" placeholder="ملاحظات الحجز"><?= e($reservation['notes'] ?? '') ?></textarea>
                            </label>
                        </div>
                        <div class="form-actions">
                            <button class="btn btn-primary" type="submit">حفظ التعديلات</button>
                            <button class="btn btn-light" type="button" data-close-modal>رجوع</button>
                        </div>
                    </form>
                </div>
            </div>
        </div>
    <?php endforeach; ?>
<?php endif; ?>

<?php if ($canCancelReservations): ?>
    <?php foreach ($reservations as $reservation): ?>
        <?php if (in_array($reservation['status'], ['converted', 'cancelled'], true)): continue; endif; ?>
        <?php $collectedAmount = (float) ($reservation['collected_amount'] ?? 0); ?>
        <?php $isFutureReservationCancellation = academic_year_is_future($pdo, (int) ($reservation['academic_year_id'] ?? 0)); ?>
        <div class="modal-backdrop" id="cancelReservation<?= e((string) $reservation['id']) ?>">
            <div class="modal reservation-cancel-modal">
                <div class="modal-header">
                    <h2>إلغاء حجز مقعد</h2>
                    <button class="close-modal" type="button" data-close-modal aria-label="إغلاق">×</button>
                </div>
                <div class="modal-body">
                    <div class="reservation-cancel-summary">
                        <div><span>الطالب</span><strong><?= e($reservation['student_name']) ?></strong></div>
                        <div><span>المدرسة</span><strong><?= e($reservation['school_name']) ?></strong></div>
                        <div><span>المبلغ المقبوض للحجز</span><strong><?= money_iqd($collectedAmount) ?></strong></div>
                    </div>

                    <form method="post" class="form-grid" data-reservation-cancel-form data-collected="<?= e((string) $collectedAmount) ?>" data-confirm="سيتم عكس قيود الحجز وتسجيل مبلغ الاسترجاع. هل تريد المتابعة؟">
                        <?= csrf_field() ?>
                        <input type="hidden" name="action" value="cancel_reservation">
                        <input type="hidden" name="reservation_id" value="<?= e((string) $reservation['id']) ?>">
                        <label>
                            <span>تاريخ الإلغاء</span>
                            <input type="date" name="cancellation_date" value="<?= date('Y-m-d') ?>" required>
                        </label>
                        <label>
                            <span>صندوق الاسترجاع</span>
                            <select name="refund_method" required>
                                <option value="cash">صندوق النقد</option>
                                <option value="card">صندوق POS / دفع إلكتروني</option>
                            </select>
                        </label>
                        <label>
                            <span>المبلغ المسترجع للطالب</span>
                            <input type="text" name="refund_amount" value="0" inputmode="numeric" data-money-input data-refund-amount required>
                        </label>
                        <label>
                            <span><?= $isFutureReservationCancellation ? 'المبلغ المحول إلى إيرادات عرضية' : 'المبلغ المستقطع لحساب حجوزات ملغاة' ?></span>
                            <input type="text" value="<?= e(number_format($collectedAmount, 0, '.', ',')) ?>" readonly data-money-input data-retained-amount>
                        </label>
                        <label class="full">
                            <span>سبب الإلغاء</span>
                            <textarea name="cancellation_reason" required placeholder="اكتب سبب الإلغاء والاستقطاع إن وجد..."></textarea>
                        </label>
                        <div class="form-actions full">
                            <button class="btn btn-danger" type="submit">اعتماد الإلغاء والعكس المحاسبي</button>
                            <button class="btn btn-light" type="button" data-close-modal>إلغاء</button>
                        </div>
                    </form>
                </div>
            </div>
        </div>
    <?php endforeach; ?>
<?php endif; ?>

<script>
document.addEventListener("DOMContentLoaded", () => {
    const classes = <?= json_encode($classData, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?>;
    const academicYears = <?= json_encode($academicYearData, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?>;
    const reservationStudentSearchUrl = <?= json_encode(url('modules/students/ajax_search_reservation_students.php'), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?>;
    let students = [];
    let studentSearchTimer = 0;
    let studentSearchController = null;
    let studentSearchRequest = 0;
    const studentSearch = document.getElementById("reservationStudentSearch");
    const studentList = document.getElementById("reservationStudentList");
    const studentIdInput = document.getElementById("reservationStudentId");
    const selectedStudentBox = document.getElementById("reservationSelectedStudent");
    const studentMode = document.getElementById("reservationStudentMode");
    const newStudentModal = document.getElementById("reservationNewStudentModal");
    const newStudentFields = newStudentModal?.querySelectorAll("input, textarea, select") || [];
    const confirmNewStudent = document.getElementById("reservationConfirmNewStudent");
    const schoolSelect = document.getElementById("reservationSchoolSelect");
    const classSelect = document.getElementById("reservationClassSelect");
    const academicYearSelect = document.getElementById("reservationAcademicYear");
    const reservationDateTime = document.getElementById("reservationDateTime");
    const stageInput = document.getElementById("reservationStageId");
    const payerInput = document.getElementById("reservationPayerName");
    const originalFee = document.getElementById("reservationOriginalFee");
    const discount = document.getElementById("reservationDiscount");
    const acceptance = document.getElementById("reservationAcceptance");
    const firstPayment = document.getElementById("reservationFirstPayment");
    const paymentsCount = document.getElementById("reservationPaymentsCount");
    const paymentPlan = document.getElementById("reservationPaymentPlan");
    const paymentCountLabel = document.getElementById("reservationPaymentsCountLabel");
    const installmentAmount = document.getElementById("reservationInstallmentAmount");
    const remainingAfterFirst = document.getElementById("reservationRemainingAfterFirst");
    const financialSummary = document.getElementById("reservationFinancialSummary");
    const parseMoney = (value) => window.zuhurParseMoney ? window.zuhurParseMoney(value) : Number(String(value || "0").replace(/,/g, ""));
    const format = (value) => Number(value || 0).toLocaleString("en-US");
    const normalize = (value) => String(value || "")
        .toLowerCase()
        .replace(/[أإآ]/g, "ا")
        .replace(/ة/g, "ه")
        .trim()
        .replace(/\s+/g, " ");

    function studentHasReservationForSelectedYear(student) {
        const selectedYearId = Number.parseInt(academicYearSelect?.value || "0", 10);
        return selectedYearId > 0
            && Array.isArray(student?.active_reservation_year_ids)
            && student.active_reservation_year_ids.includes(selectedYearId);
    }

    function duplicateReservationMessage(student) {
        const yearLabel = academicYearSelect?.selectedOptions?.[0]?.textContent?.trim() || "السنة المحددة";
        return `الطالب ${student.name} محجوز مسبقاً في ${yearLabel}، ولا يمكن تكرار الحجز.`;
    }

    function selectedClass() {
        return classes.find((item) => String(item.id) === String(classSelect.value));
    }

    function reservationDateValue() {
        return String(reservationDateTime?.dataset.dateValue || reservationDateTime?.value || "")
            .slice(0, 10);
    }

    function maximumScheduledPaymentsCount() {
        return paymentPlan.value === "monthly" ? 12 : 4;
    }

    function configuredClassPaymentsCount() {
        const configured = Number.parseInt(selectedClass()?.installments_count, 10);
        return Number.isFinite(configured)
            ? Math.max(1, Math.min(12, configured))
            : 4;
    }

    function applyClassPaymentPlan() {
        const configured = configuredClassPaymentsCount();
        paymentPlan.value = configured > 4 ? "monthly" : "custom";
        paymentsCount.value = String(configured);
        selectedPaymentsCount();
    }

    function selectedPaymentsCount(resetToMaximum = false) {
        const maximum = maximumScheduledPaymentsCount();
        let selected = Number.parseInt(paymentsCount.value, 10);
        if (resetToMaximum || !Number.isFinite(selected)) {
            selected = maximum;
        }
        selected = Math.max(1, Math.min(maximum, selected));
        paymentsCount.min = "1";
        paymentsCount.max = String(maximum);
        paymentsCount.value = String(selected);
        paymentCountLabel.textContent = paymentPlan.value === "monthly"
            ? `عدد الدفعات الشهرية (الحد ${maximum})`
            : "عدد الدفعات المحددة (الحد 4)";
        return selected;
    }

    function recalculateAmounts(resetCount = false) {
        const classItem = selectedClass();
        const fee = classItem ? Number(classItem.annual_fee || 0) : 0;
        const discountValue = Math.min(parseMoney(discount.value), fee);
        const accepted = Math.max(fee - discountValue, 0);
        const first = Math.min(parseMoney(firstPayment.value), accepted);
        const remaining = Math.max(accepted - first, 0);
        const count = selectedPaymentsCount(resetCount);
        const plannedPayment = count > 0 ? Math.floor(remaining / count) : 0;
        originalFee.value = format(fee);
        acceptance.value = format(accepted);
        installmentAmount.value = format(plannedPayment);
        remainingAfterFirst.value = format(remaining);
        financialSummary.textContent = `المتبقي بعد الدفعة الأولى ${format(remaining)} د.ع، مقسم على ${count} دفعات بقيمة تقريبية ${format(plannedPayment)} د.ع لكل دفعة.`;
        window.zuhurFormatMoneyInputs?.();
    }

    function fillClasses(preferredClassId = null) {
        const items = classes.filter((item) => String(item.school_id) === String(schoolSelect.value));
        classSelect.innerHTML = items.map((item) => `<option value="${item.id}">${item.name}</option>`).join("");
        if (preferredClassId && items.some((item) => String(item.id) === String(preferredClassId))) {
            classSelect.value = String(preferredClassId);
        }
        const classItem = selectedClass();
        stageInput.value = classItem ? classItem.stage_id : "";
        applyClassPaymentPlan();
        recalculateAmounts();
    }

    function setNewStudentRequired(isNew) {
        newStudentFields.forEach((field) => {
            field.required = isNew && ["new_full_name", "new_guardian_name", "new_guardian_phone"].includes(field.name);
        });
    }

    function escapeHtml(value) {
        const div = document.createElement("div");
        div.textContent = value == null ? "" : String(value);
        return div.innerHTML;
    }

    function renderStudentSearchResults(source, query = "") {
        const cleaned = normalize(query);
        studentList.innerHTML = `
            <div class="reservation-student-list-head">${cleaned.length ? "نتائج البحث" : "آخر 12 طالباً"}</div>
            ${source.map((student) => `
                <button type="button" class="reservation-student-option" data-id="${student.id}">
                    <strong>${escapeHtml(student.name)}</strong>
                    <span>${escapeHtml(student.code)} - ${escapeHtml(student.school_name || "")} / ${escapeHtml(student.class_name || "")}</span>
                </button>
            `).join("")}
            ${source.length ? "" : '<div class="reservation-student-empty">لا توجد نتائج مطابقة.</div>'}
            <button type="button" class="reservation-student-option add-new" data-add-new="1">
                <strong>إضافة طالب جديد</strong>
                <span>فتح نموذج إضافة طالب ضمن حجز المقعد</span>
            </button>
        `;
        studentList.classList.add("active");
    }

    async function loadReservationStudents(query, requestId) {
        studentSearchController = new AbortController();
        try {
            const response = await fetch(`${reservationStudentSearchUrl}?q=${encodeURIComponent(query)}`, {
                headers: {"Accept": "application/json"},
                credentials: "same-origin",
                signal: studentSearchController.signal,
            });
            const payload = await response.json();
            if (!response.ok) {
                throw new Error(payload.message || "تعذر البحث عن الطلاب.");
            }
            if (requestId !== studentSearchRequest) return;
            students = Array.isArray(payload.items) ? payload.items : [];
            renderStudentSearchResults(students, query);
        } catch (error) {
            if (error.name === "AbortError" || requestId !== studentSearchRequest) return;
            studentList.innerHTML = `
                <div class="reservation-student-empty">${escapeHtml(error.message || "تعذر البحث عن الطلاب.")}</div>
                <button type="button" class="reservation-student-option add-new" data-add-new="1">
                    <strong>إضافة طالب جديد</strong>
                    <span>فتح نموذج إضافة طالب ضمن حجز المقعد</span>
                </button>
            `;
            studentList.classList.add("active");
        }
    }

    function renderStudentList(query = "") {
        const cleanedQuery = String(query || "").trim();
        window.clearTimeout(studentSearchTimer);
        studentSearchController?.abort();
        studentSearchRequest += 1;
        const requestId = studentSearchRequest;
        studentList.innerHTML = '<div class="reservation-student-empty">جاري البحث...</div>';
        studentList.classList.add("active");
        studentSearchTimer = window.setTimeout(
            () => loadReservationStudents(cleanedQuery, requestId),
            cleanedQuery === "" ? 0 : 220
        );
    }

    function openNewStudentModal(prefillName = "") {
        const fullNameInput = document.getElementById("reservationFullName");
        const cleanedName = String(prefillName || "").trim().replace(/\s+/g, " ");
        if (fullNameInput && cleanedName && cleanedName !== "إضافة طالب جديد") {
            fullNameInput.value = cleanedName;
        }
        studentList.classList.remove("active");
        newStudentModal?.classList.add("active");
        window.setTimeout(() => fullNameInput?.focus(), 80);
    }

    function selectNewStudent() {
        const fullName = document.getElementById("reservationFullName");
        const phone = document.getElementById("reservationGuardianPhone");
        const nameParts = String(fullName?.value || "").trim().split(/\s+/).filter(Boolean);
        if (nameParts.length < 4) {
            fullName?.focus();
            alert("اسم الطالب يجب أن يتكون من أربعة مقاطع على الأقل.");
            return false;
        }
        if (!/^\d{11}$/.test(String(phone?.value || ""))) {
            phone?.focus();
            alert("رقم الهاتف يجب أن يتكون من 11 رقماً حصراً.");
            return false;
        }
        const duplicateStudent = students.find((student) => normalize(student.name) === normalize(fullName?.value));
        if (duplicateStudent) {
            alert(`الطالب ${duplicateStudent.name} موجود مسبقاً برقم ${duplicateStudent.code}. تم اختياره من القائمة بدلاً من إنشاء سجل مكرر.`);
            selectExistingStudent(duplicateStudent);
            newStudentModal?.classList.remove("active");
            return false;
        }
        studentMode.value = "new";
        studentIdInput.value = "";
        studentSearch.value = fullName.value.trim();
        setNewStudentRequired(true);
        selectedStudentBox.hidden = false;
        selectedStudentBox.innerHTML = `<strong>${escapeHtml(fullName.value.trim())}</strong><span>طالب جديد - أكمل المدرسة والصف وتفاصيل الحجز</span>`;
        payerInput.value = "";
        fillClasses();
        studentList.classList.remove("active");
        newStudentModal?.classList.remove("active");
        return true;
    }

    function selectExistingStudent(student) {
        studentMode.value = "existing";
        studentIdInput.value = String(student.id);
        studentSearch.value = student.name;
        setNewStudentRequired(false);
        selectedStudentBox.hidden = false;
        selectedStudentBox.innerHTML = `<strong>${escapeHtml(student.name)}</strong><span>${escapeHtml(student.code)} - ${escapeHtml(student.school_name || "-")} / ${escapeHtml(student.class_name || "-")}</span>`;
        schoolSelect.value = String(student.school_id);
        payerInput.value = student.guardian_name || "";
        fillClasses(student.class_id);
        studentList.classList.remove("active");
        if (studentHasReservationForSelectedYear(student)) {
            alert(duplicateReservationMessage(student));
        }
    }

    studentList.addEventListener("click", (event) => {
        const addNew = event.target.closest("[data-add-new]");
        if (addNew) {
            openNewStudentModal(studentSearch.value);
            return;
        }
        const button = event.target.closest("[data-id]");
        if (!button) return;
        const student = students.find((item) => String(item.id) === String(button.dataset.id));
        if (student) {
            selectExistingStudent(student);
        }
    });

    studentSearch.addEventListener("focus", () => renderStudentList(studentSearch.value === "إضافة طالب جديد" ? "" : studentSearch.value));
    studentSearch.addEventListener("input", () => {
        studentIdInput.value = "";
        studentMode.value = "existing";
        setNewStudentRequired(false);
        selectedStudentBox.hidden = true;
        renderStudentList(studentSearch.value);
    });
    document.addEventListener("click", (event) => {
        if (event.target.closest(".reservation-student-picker")) return;
        studentList.classList.remove("active");
    });
    schoolSelect.addEventListener("change", () => fillClasses());
    classSelect.addEventListener("change", () => {
        const classItem = selectedClass();
        stageInput.value = classItem ? classItem.stage_id : "";
        applyClassPaymentPlan();
        recalculateAmounts();
    });
    [discount, firstPayment].forEach((field) => field.addEventListener("input", () => recalculateAmounts()));
    paymentsCount.addEventListener("input", () => recalculateAmounts());
    paymentPlan.addEventListener("change", () => recalculateAmounts(true));
    academicYearSelect?.addEventListener("change", () => {
        recalculateAmounts();
        const selectedStudent = students.find((student) => String(student.id) === String(studentIdInput.value));
        if (selectedStudent && studentHasReservationForSelectedYear(selectedStudent)) {
            alert(duplicateReservationMessage(selectedStudent));
        }
    });
    reservationDateTime?.addEventListener("change", () => recalculateAmounts());
    document.querySelectorAll("[data-iraq-phone]").forEach((input) => {
        input.addEventListener("input", () => {
            const digits = String(input.value || "").replace(/[٠-٩]/g, (digit) => "0123456789"["٠١٢٣٤٥٦٧٨٩".indexOf(digit)]).replace(/\D/g, "").slice(0, 11);
            input.value = digits;
        });
    });
    document.querySelectorAll("[data-reservation-placement-correction-form]").forEach((form) => {
        const correctionSchool = form.querySelector("[data-correction-school-select]");
        const correctionClass = form.querySelector("[data-correction-class-select]");
        const renderCorrectionClasses = (preferredClassId = "") => {
            if (!correctionSchool || !correctionClass) return;
            const available = classes.filter((item) => String(item.school_id) === String(correctionSchool.value));
            correctionClass.innerHTML = available
                .map((item) => `<option value="${item.id}">${escapeHtml(item.name)}</option>`)
                .join("");
            if (available.some((item) => String(item.id) === String(preferredClassId))) {
                correctionClass.value = String(preferredClassId);
            }
        };
        if (correctionSchool && correctionClass) {
            renderCorrectionClasses(correctionClass.dataset.selectedClass || correctionClass.value);
            correctionSchool.addEventListener("change", () => renderCorrectionClasses());
        }
        form.addEventListener("submit", (event) => {
            const unchanged = String(correctionSchool?.value || "") === String(form.dataset.originalSchool || "")
                && String(correctionClass?.value || "") === String(form.dataset.originalClass || "");
            if (unchanged) {
                event.preventDefault();
                correctionSchool?.focus();
                alert("اختر مدرسة أو صفاً مختلفاً لإجراء التصحيح.");
            }
        });
    });
    document.querySelectorAll("[data-reservation-edit-form]").forEach((form) => {
        const editSchool = form.querySelector("[data-edit-school-select]");
        const editClass = form.querySelector("[data-edit-class-select]");
        const editOriginalFee = form.querySelector("[data-edit-original-fee]");
        const editDiscount = form.querySelector("[data-edit-discount]");
        const editAcceptance = form.querySelector("[data-edit-acceptance]");
        const editFirstPayment = form.querySelector("[data-edit-first-payment]");
        const editPaymentPlan = form.querySelector("[data-edit-payment-plan]");
        const editPaymentsCount = form.querySelector("[data-edit-payments-count]");
        const selectedEditClass = () => classes.find((item) => String(item.id) === String(editClass?.value));
        const refreshEditAmounts = () => {
            const fee = Math.max(0, parseMoney(editOriginalFee?.value));
            const discountAmount = Math.max(0, Math.min(parseMoney(editDiscount?.value), fee));
            const netAmount = Math.max(0, fee - discountAmount);
            if (editAcceptance) editAcceptance.value = format(netAmount);
            if (editFirstPayment && parseMoney(editFirstPayment.value) > netAmount) {
                editFirstPayment.value = format(netAmount);
            }
            window.zuhurFormatMoneyInputs?.();
        };
        const refreshEditPlanLimit = (resetCount = false) => {
            if (!editPaymentPlan || !editPaymentsCount) return;
            const maximum = editPaymentPlan.value === "monthly" ? 12 : 4;
            let count = Number.parseInt(editPaymentsCount.value, 10);
            if (resetCount || !Number.isFinite(count)) count = maximum;
            editPaymentsCount.min = "1";
            editPaymentsCount.max = String(maximum);
            editPaymentsCount.value = String(Math.max(1, Math.min(maximum, count)));
        };
        const applyEditClassFinance = () => {
            const selected = selectedEditClass();
            if (!selected) return;
            const configured = Math.max(1, Math.min(12, Number.parseInt(selected.installments_count, 10) || 4));
            editOriginalFee.value = format(Number(selected.annual_fee || 0));
            editPaymentPlan.value = configured > 4 ? "monthly" : "custom";
            editPaymentsCount.value = String(configured);
            refreshEditPlanLimit();
            refreshEditAmounts();
        };
        const renderEditClasses = (preferredClassId = "") => {
            if (!editSchool || !editClass) return;
            const available = classes.filter((item) => String(item.school_id) === String(editSchool.value));
            editClass.innerHTML = available.map((item) => `<option value="${item.id}">${escapeHtml(item.name)}</option>`).join("");
            if (available.some((item) => String(item.id) === String(preferredClassId))) {
                editClass.value = String(preferredClassId);
            }
        };
        if (editSchool && editClass) {
            renderEditClasses(editClass.dataset.selectedClass || editClass.value);
            editSchool.addEventListener("change", () => {
                renderEditClasses();
                applyEditClassFinance();
            });
            editClass.addEventListener("change", applyEditClassFinance);
        }
        [editOriginalFee, editDiscount, editFirstPayment].forEach((field) => field?.addEventListener("input", refreshEditAmounts));
        editPaymentPlan?.addEventListener("change", () => refreshEditPlanLimit(true));
        editPaymentsCount?.addEventListener("input", () => refreshEditPlanLimit());
        refreshEditPlanLimit();
        refreshEditAmounts();
        form.addEventListener("submit", (event) => {
            const fullName = form.querySelector('[name="student_name"]');
            const parts = String(fullName?.value || "").trim().split(/\s+/).filter(Boolean);
            if (parts.length < 4) {
                event.preventDefault();
                fullName?.focus();
                alert("اسم الطالب يجب أن يتكون من أربعة مقاطع على الأقل.");
                return;
            }
            const fee = parseMoney(editOriginalFee?.value);
            const discountAmount = parseMoney(editDiscount?.value);
            const firstAmount = parseMoney(editFirstPayment?.value);
            if (fee <= 0 || discountAmount > fee || firstAmount > fee - discountAmount) {
                event.preventDefault();
                editOriginalFee?.focus();
                alert("تحقق من القسط السنوي والتخفيض والمبلغ المقبوض قبل الحفظ.");
            }
        });
    });
    document.getElementById("reservationForm").addEventListener("submit", (event) => {
        if (studentMode.value !== "new" && !studentIdInput.value) {
            event.preventDefault();
            studentSearch.focus();
            renderStudentList(studentSearch.value);
            alert("اختر طالباً من القائمة أو استخدم خيار إضافة طالب جديد.");
            return;
        }
        if (studentMode.value === "new") {
            const fullName = document.getElementById("reservationFullName");
            const nameParts = String(fullName.value || "").trim().split(/\s+/).filter(Boolean);
            if (nameParts.length < 4) {
                event.preventDefault();
                fullName.focus();
                alert("اسم الطالب يجب أن يتكون من أربعة مقاطع على الأقل.");
                return;
            }
            const invalidPhone = Array.from(newStudentFields).find((field) => field.matches?.("[data-iraq-phone]") && field.value && !/^\d{11}$/.test(field.value));
            if (invalidPhone) {
                event.preventDefault();
                invalidPhone.focus();
                alert("رقم الهاتف يجب أن يتكون من 11 رقماً حصراً.");
                return;
            }
        } else {
            const selectedStudent = students.find((student) => String(student.id) === String(studentIdInput.value));
            if (selectedStudent && studentHasReservationForSelectedYear(selectedStudent)) {
                event.preventDefault();
                studentSearch.focus();
                alert(duplicateReservationMessage(selectedStudent));
                return;
            }
        }
        if (!document.querySelector('#reservationForm input[name="payment_method"]:checked')) {
            event.preventDefault();
            document.querySelector('#reservationForm input[name="payment_method"]')?.focus();
            alert("اختر طريقة الدفع: نقد أو دفع إلكتروني.");
            return;
        }
        if (parseMoney(firstPayment.value) > parseMoney(acceptance.value)) {
            event.preventDefault();
            firstPayment.focus();
            alert("المبلغ المستلم لحجز المقعد لا يمكن أن يتجاوز مبلغ القبول.");
        }
    });

    confirmNewStudent?.addEventListener("click", selectNewStudent);

    document.querySelectorAll("[data-reservation-cancel-form]").forEach((form) => {
        const collected = Number(form.dataset.collected || 0);
        const refund = form.querySelector("[data-refund-amount]");
        const retained = form.querySelector("[data-retained-amount]");
        const refreshRetained = () => {
            const refundAmount = Math.max(0, Math.min(parseMoney(refund.value), collected));
            retained.value = format(Math.max(collected - refundAmount, 0));
            window.zuhurFormatMoneyInputs?.();
        };
        refund.addEventListener("input", refreshRetained);
        form.addEventListener("submit", (event) => {
            if (parseMoney(refund.value) > collected) {
                event.preventDefault();
                refund.focus();
                alert("المبلغ المسترجع لا يمكن أن يتجاوز المبلغ المقبوض من الحجز.");
            }
        });
        refreshRetained();
    });

    fillClasses();
    setNewStudentRequired(false);
    renderStudentList();
    studentList.classList.remove("active");
    window.zuhurFormatMoneyInputs?.();
});
</script>
<?php include BASE_PATH . '/includes/footer.php'; ?>
