<?php
declare(strict_types=1);

function installments_export_xml(mixed $value): string
{
    return htmlspecialchars((string) $value, ENT_XML1 | ENT_QUOTES, 'UTF-8');
}

function installments_export_column(int $number): string
{
    $column = '';
    while ($number > 0) {
        $number--;
        $column = chr(65 + ($number % 26)) . $column;
        $number = intdiv($number, 26);
    }
    return $column;
}

function installments_export_cell(string $reference, mixed $value, int $style = 0, string $type = 'text'): string
{
    $styleAttribute = $style > 0 ? ' s="' . $style . '"' : '';
    if ($type === 'number' || $type === 'date') {
        return '<c r="' . $reference . '"' . $styleAttribute . ' t="n"><v>' . (float) $value . '</v></c>';
    }
    return '<c r="' . $reference . '"' . $styleAttribute . ' t="inlineStr"><is><t xml:space="preserve">'
        . installments_export_xml($value) . '</t></is></c>';
}

function installments_export_excel_date(?string $date): float
{
    $timestamp = strtotime((string) $date);
    return $timestamp === false ? 0.0 : ($timestamp / 86400) + 25569;
}

function installments_export_payment_header(int $sequence): string
{
    return match ($sequence) {
        1 => 'القسط الأول', 2 => 'القسط الثاني', 3 => 'القسط الثالث', 4 => 'القسط الرابع',
        5 => 'القسط الخامس', 6 => 'القسط السادس', 7 => 'القسط السابع', 8 => 'القسط الثامن',
        9 => 'القسط التاسع', 10 => 'القسط العاشر', 11 => 'القسط الحادي عشر', 12 => 'القسط الثاني عشر',
        default => 'القسط رقم ' . $sequence,
    };
}

function installments_export_year_key(int $studentId, int $academicYearId): string
{
    return $studentId . ':' . $academicYearId;
}

function installments_export_reservation_receiver_select(PDO $pdo, bool $completedOnly = true): string
{
    if (!database_column_exists($pdo, 'payments', 'seat_reservation_id')
        || !database_column_exists($pdo, 'payments', 'received_by_user_id')) {
        return 'reservation_creators.name';
    }

    $statusCondition = $completedOnly
        ? "AND reservation_payments.payment_status = 'completed'"
        : '';

    return "COALESCE((
        SELECT receiver_users.name
        FROM payments AS reservation_payments
        INNER JOIN users AS receiver_users ON receiver_users.id = reservation_payments.received_by_user_id
        WHERE reservation_payments.seat_reservation_id = seat_reservations.id
          AND reservation_payments.deleted_at IS NULL
          {$statusCondition}
        ORDER BY reservation_payments.payment_date, reservation_payments.id
        LIMIT 1
    ), reservation_creators.name)";
}

function installments_export_finalize_row(array $row): array
{
    $installments = $row['installments'] ?? [];
    $paymentEvents = $row['payment_events'] ?? [];
    $installmentTotal = 0.0;
    $remaining = 0.0;
    $legacyInstallmentAmounts = array_fill(1, 12, 0.0);
    foreach ($installments as $installment) {
        $installmentTotal += (float) ($installment['total_amount'] ?? 0);
        $remaining += max(0.0, (float) ($installment['remaining_amount'] ?? 0));
        $sequence = max(1, min(12, (int) ($installment['sequence_number'] ?? 1)));
        $legacyInstallmentAmounts[$sequence] += (float) ($installment['paid_amount'] ?? 0);
    }

    usort($paymentEvents, static fn(array $left, array $right): int => [
        (string) ($left['payment_date'] ?? ''),
        (string) ($left['payment_created_at'] ?? ''),
        (int) ($left['payment_id'] ?? 0),
    ] <=> [
        (string) ($right['payment_date'] ?? ''),
        (string) ($right['payment_created_at'] ?? ''),
        (int) ($right['payment_id'] ?? 0),
    ]);
    $installmentAmounts = [];
    foreach ($paymentEvents as $index => $paymentEvent) {
        $installmentAmounts[$index + 1] = max(0.0, (float) ($paymentEvent['paid_amount'] ?? 0));
    }
    if (!$installmentAmounts) {
        $installmentAmounts = $legacyInstallmentAmounts;
    }
    $totalReceived = array_sum($installmentAmounts);

    $discount = max(0.0, (float) ($row['discount'] ?? 0));
    $initialDiscount = max(0.0, min($discount, (float) ($row['initial_discount'] ?? 0)));
    $settlementDiscount = max(0.0, $discount - $initialDiscount);
    $extinguishment = max(0.0, (float) ($row['extinguishment'] ?? 0));
    $scheduledNet = $installmentTotal + $settlementDiscount + $extinguishment;
    $reconstructedFee = $scheduledNet + $initialDiscount;
    $storedAnnualFee = max(0.0, (float) ($row['stored_annual_fee'] ?? 0));
    $classAnnualFee = max(0.0, (float) ($row['class_annual_fee'] ?? 0));
    $canUseClassFee = !$installments
        && (int) ($row['student_current_year_id'] ?? 0) === (int) ($row['academic_year_id'] ?? 0)
        && in_array((string) ($row['student_status'] ?? ''), ['active', 'reserved'], true);
    $tuitionFee = max($reconstructedFee, $storedAnnualFee, $canUseClassFee ? $classAnnualFee : 0.0);
    if (!$installments && $tuitionFee > 0.001) {
        $remaining = $tuitionFee;
    }

    $installmentCount = max(1, count($installments));
    $installmentValue = $scheduledNet > 0.001 ? $scheduledNet / $installmentCount : $tuitionFee / $installmentCount;
    $settledAmount = max(0.0, $tuitionFee - $remaining);
    $paymentRatio = $tuitionFee > 0.001 ? min(1.0, $settledAmount / $tuitionFee) : 0.0;

    return array_merge($row, [
        'stage_label' => student_grade_label($row['class_name'] ?? null, $row['stage_name'] ?? null),
        'tuition_fee' => $tuitionFee,
        'installment_value' => $installmentValue,
        'extinguishment' => $extinguishment,
        'discount' => $discount,
        'installment_amounts' => $installmentAmounts,
        'total_received' => $totalReceived,
        'remaining_amount' => max(0.0, $remaining),
        'payment_ratio' => $paymentRatio,
        'is_complete' => $tuitionFee > 0.001 && $remaining <= 0.001 && $paymentRatio >= 0.9999,
    ]);
}

function installments_export_partition_rows(
    array $rows,
    ?int $systemCurrentYearId = null,
    ?string $systemCurrentYearStart = null
): array
{
    $current = [];
    $future = [];
    $previous = [];
    $completed = [];

    foreach ($rows as $row) {
        $rowYearId = (int) ($row['academic_year_id'] ?? 0);
        $rowYearStart = (string) ($row['academic_year_start'] ?? '');
        $belongsToFutureYear = false;
        if ($systemCurrentYearStart !== null && $systemCurrentYearStart !== '' && $rowYearStart !== '') {
            $belongsToPreviousYear = $rowYearStart < $systemCurrentYearStart;
            $belongsToFutureYear = $rowYearStart > $systemCurrentYearStart;
        } else {
            $currentYearId = $systemCurrentYearId !== null
                ? $systemCurrentYearId
                : (int) ($row['student_current_year_id'] ?? 0);
            $belongsToPreviousYear = $rowYearId !== $currentYearId;
        }
        if ($belongsToPreviousYear) {
            $previous[] = $row;
            continue;
        }
        if ($belongsToFutureYear) {
            $future[] = $row;
            continue;
        }

        if (!empty($row['is_complete'])) {
            $completed[] = $row;
            continue;
        }

        $current[] = $row;
    }

    return [
        'current' => array_values($current),
        'future' => array_values($future),
        'previous' => array_values($previous),
        'completed' => array_values($completed),
    ];
}

function installments_export_collect_rows(
    PDO $pdo,
    array $allowedSchoolIds,
    int $schoolId = 0,
    int $classId = 0,
    array $filters = []
): array
{
    $allowedLookup = array_fill_keys(array_map('intval', $allowedSchoolIds), true);
    $academicYearId = max(0, (int) ($filters['academic_year_id'] ?? 0));
    $status = trim((string) ($filters['status'] ?? ''));
    $dueFrom = trim((string) ($filters['due_from'] ?? ''));
    $dueTo = trim((string) ($filters['due_to'] ?? ''));
    $hasInstallmentFilter = $status !== '' || $dueFrom !== '' || $dueTo !== '';
    $baseRows = fetch_all(
        $pdo,
        "SELECT records.student_id, records.academic_year_id, records.school_id, classes.stage_id, records.class_id,
                students.full_name, students.guardian_phone, students.status AS student_status,
                students.created_at AS student_created_at,
                students.created_by AS student_created_by, students.academic_year_id AS student_current_year_id,
                students.annual_fee AS student_annual_fee,
                academic_years.name AS academic_year_name, academic_years.start_date AS academic_year_start,
                schools.name AS school_name, education_stages.name AS stage_name, classes.name AS class_name,
                classes.annual_fee AS class_annual_fee, creators.name AS fallback_admission_employee
         FROM student_academic_records AS records
         INNER JOIN students ON students.id = records.student_id AND students.deleted_at IS NULL
         INNER JOIN academic_years ON academic_years.id = records.academic_year_id AND academic_years.deleted_at IS NULL
         INNER JOIN schools ON schools.id = records.school_id AND schools.deleted_at IS NULL
         INNER JOIN classes ON classes.id = records.class_id AND classes.deleted_at IS NULL
         INNER JOIN education_stages ON education_stages.id = classes.stage_id AND education_stages.deleted_at IS NULL
         LEFT JOIN users AS creators ON creators.id = students.created_by
         WHERE records.deleted_at IS NULL
         ORDER BY academic_years.start_date DESC, schools.name, education_stages.sort_order, classes.sort_order, students.full_name"
    );

    // Current placement comes directly from students so exports remain complete
    // even when an older database is missing a student_academic_records row.
    $currentStudentRows = fetch_all(
        $pdo,
        "SELECT students.id AS student_id, students.academic_year_id, students.school_id, classes.stage_id, students.class_id,
                students.full_name, students.guardian_phone, students.status AS student_status,
                students.created_at AS student_created_at,
                students.created_by AS student_created_by, students.academic_year_id AS student_current_year_id,
                students.annual_fee AS student_annual_fee,
                academic_years.name AS academic_year_name, academic_years.start_date AS academic_year_start,
                schools.name AS school_name, education_stages.name AS stage_name, classes.name AS class_name,
                classes.annual_fee AS class_annual_fee, creators.name AS fallback_admission_employee
         FROM students
         INNER JOIN academic_years ON academic_years.id = students.academic_year_id AND academic_years.deleted_at IS NULL
         INNER JOIN schools ON schools.id = students.school_id AND schools.deleted_at IS NULL
         INNER JOIN classes ON classes.id = students.class_id AND classes.deleted_at IS NULL
         INNER JOIN education_stages ON education_stages.id = classes.stage_id AND education_stages.deleted_at IS NULL
         LEFT JOIN users AS creators ON creators.id = students.created_by
         WHERE students.deleted_at IS NULL
         ORDER BY academic_years.start_date DESC, schools.name, education_stages.sort_order, classes.sort_order, students.full_name"
    );
    $baseRows = array_merge($baseRows, $currentStudentRows);

    $rows = [];
    foreach ($baseRows as $baseRow) {
        $rowSchoolId = (int) $baseRow['school_id'];
        if (!isset($allowedLookup[$rowSchoolId]) || ($schoolId > 0 && $rowSchoolId !== $schoolId)) {
            continue;
        }
        if ($classId > 0 && (int) $baseRow['class_id'] !== $classId) {
            continue;
        }
        if ($academicYearId > 0 && (int) $baseRow['academic_year_id'] !== $academicYearId) {
            continue;
        }
        $key = installments_export_year_key((int) $baseRow['student_id'], (int) $baseRow['academic_year_id']);
        $baseRow['stored_annual_fee'] = (int) $baseRow['student_current_year_id'] === (int) $baseRow['academic_year_id']
            ? (float) $baseRow['student_annual_fee']
            : 0.0;
        $baseRow['installments'] = [];
        $baseRow['payment_events'] = [];
        $baseRow['discount'] = 0.0;
        $baseRow['initial_discount'] = 0.0;
        $baseRow['extinguishment'] = 0.0;
        $baseRow['reservation_date'] = substr((string) $baseRow['student_created_at'], 0, 10);
        $baseRow['admission_employee'] = (string) ($baseRow['fallback_admission_employee'] ?? '-');
        $baseRow['_matches_installment_filter'] = !$hasInstallmentFilter;
        $rows[$key] = $baseRow;
    }

    if (!$rows) {
        return [];
    }

    $installments = fetch_all(
        $pdo,
        "SELECT id, student_id, academic_year_id, sequence_number, total_amount, paid_amount, remaining_amount,
                due_date, status
         FROM installments
         WHERE deleted_at IS NULL AND status <> 'void'
         ORDER BY student_id, academic_year_id, sequence_number, due_date, id"
    );
    foreach ($installments as $installment) {
        $key = installments_export_year_key((int) $installment['student_id'], (int) $installment['academic_year_id']);
        if (isset($rows[$key])) {
            $rows[$key]['installments'][] = $installment;
            $matchesStatus = $status === '' || (string) $installment['status'] === $status;
            $matchesFrom = $dueFrom === '' || (string) $installment['due_date'] >= $dueFrom;
            $matchesTo = $dueTo === '' || (string) $installment['due_date'] <= $dueTo;
            if ($matchesStatus && $matchesFrom && $matchesTo) {
                $rows[$key]['_matches_installment_filter'] = true;
            }
        }
    }
    if ($hasInstallmentFilter) {
        $rows = array_filter(
            $rows,
            static fn(array $row): bool => !empty($row['_matches_installment_filter'])
        );
        if (!$rows) {
            return [];
        }
    }

    $studentIds = array_values(array_unique(array_map(
        static fn(array $row): int => (int) ($row['student_id'] ?? 0),
        $rows
    )));
    $studentIds = array_values(array_filter($studentIds));
    if ($studentIds) {
        $studentPlaceholders = implode(',', array_fill(0, count($studentIds), '?'));
        $paymentCreatedAt = database_column_exists($pdo, 'payments', 'created_at')
            ? 'payments.created_at'
            : 'payments.payment_date';
        $paymentCreatedAtGroup = database_column_exists($pdo, 'payments', 'created_at')
            ? ', payments.created_at'
            : '';
        $allocatedPaymentEvents = fetch_all(
            $pdo,
            "SELECT payments.id AS payment_id, payments.student_id, installments.academic_year_id,
                    payments.payment_date, {$paymentCreatedAt} AS payment_created_at,
                    SUM(payment_allocations.allocated_amount) AS paid_amount
             FROM payments
             INNER JOIN payment_allocations
                     ON payment_allocations.payment_id = payments.id
                    AND payment_allocations.deleted_at IS NULL
             INNER JOIN installments
                     ON installments.id = payment_allocations.installment_id
                    AND installments.deleted_at IS NULL
                    AND installments.status <> 'void'
             WHERE payments.deleted_at IS NULL
               AND payments.payment_status = 'completed'
               AND payments.student_id IN ({$studentPlaceholders})
             GROUP BY payments.id, payments.student_id, installments.academic_year_id,
                      payments.payment_date{$paymentCreatedAtGroup}
             ORDER BY payments.payment_date, payment_created_at, payments.id",
            $studentIds
        );
        foreach ($allocatedPaymentEvents as $paymentEvent) {
            $key = installments_export_year_key(
                (int) $paymentEvent['student_id'],
                (int) $paymentEvent['academic_year_id']
            );
            if (isset($rows[$key]) && (float) ($paymentEvent['paid_amount'] ?? 0) > 0.001) {
                $rows[$key]['payment_events'][] = $paymentEvent;
            }
        }

        $hasPaymentReservationLink = database_column_exists($pdo, 'payments', 'seat_reservation_id');
        $paymentReservationJoin = $hasPaymentReservationLink
            ? 'LEFT JOIN seat_reservations ON seat_reservations.id = payments.seat_reservation_id'
            : 'LEFT JOIN seat_reservations ON 1 = 0';
        $paymentReservationYear = $hasPaymentReservationLink
            ? 'seat_reservations.academic_year_id'
            : 'NULL';
        $unallocatedPaymentEvents = fetch_all(
            $pdo,
            "SELECT payments.id AS payment_id, payments.student_id,
                    COALESCE({$paymentReservationYear}, students.academic_year_id) AS academic_year_id,
                    payments.payment_date, {$paymentCreatedAt} AS payment_created_at,
                    payments.total_amount AS paid_amount
             FROM payments
             INNER JOIN students ON students.id = payments.student_id
             {$paymentReservationJoin}
             WHERE payments.deleted_at IS NULL
               AND payments.payment_status = 'completed'
               AND payments.student_id IN ({$studentPlaceholders})
               AND NOT EXISTS (
                    SELECT 1
                    FROM payment_allocations
                    WHERE payment_allocations.payment_id = payments.id
                      AND payment_allocations.deleted_at IS NULL
               )
             ORDER BY payments.payment_date, payment_created_at, payments.id",
            $studentIds
        );
        foreach ($unallocatedPaymentEvents as $paymentEvent) {
            $key = installments_export_year_key(
                (int) $paymentEvent['student_id'],
                (int) $paymentEvent['academic_year_id']
            );
            if (isset($rows[$key]) && (float) ($paymentEvent['paid_amount'] ?? 0) > 0.001) {
                $rows[$key]['payment_events'][] = $paymentEvent;
            }
        }
    }

    $reservationReceiverSelect = installments_export_reservation_receiver_select($pdo);

    $reservations = fetch_all(
        $pdo,
        "SELECT COALESCE(student_id, converted_student_id) AS linked_student_id, academic_year_id,
                reservation_date, {$reservationReceiverSelect} AS admission_employee
         FROM seat_reservations
         LEFT JOIN users AS reservation_creators ON reservation_creators.id = seat_reservations.created_by
         WHERE seat_reservations.deleted_at IS NULL
           AND seat_reservations.status <> 'cancelled'
           AND COALESCE(student_id, converted_student_id) IS NOT NULL
         ORDER BY reservation_date, seat_reservations.id"
    );
    $seenReservations = [];
    foreach ($reservations as $reservation) {
        $key = installments_export_year_key((int) $reservation['linked_student_id'], (int) $reservation['academic_year_id']);
        if (isset($rows[$key]) && !isset($seenReservations[$key])) {
            $rows[$key]['reservation_date'] = (string) $reservation['reservation_date'];
            $rows[$key]['admission_employee'] = (string) ($reservation['admission_employee'] ?? '-');
            $seenReservations[$key] = true;
        }
    }

    $hasDiscountReservation = database_column_exists($pdo, 'discounts', 'seat_reservation_id');
    $reservationJoin = $hasDiscountReservation
        ? 'LEFT JOIN seat_reservations ON seat_reservations.id = discounts.seat_reservation_id'
        : 'LEFT JOIN seat_reservations ON 1 = 0';
    $reservationYear = $hasDiscountReservation ? 'seat_reservations.academic_year_id' : 'NULL';
    $initialDiscount = $hasDiscountReservation ? 'discounts.seat_reservation_id IS NOT NULL' : '0';
    $hasSettlementVoucherLink = database_column_exists($pdo, 'discounts', 'voucher_id')
        && database_column_exists($pdo, 'vouchers', 'related_module');
    $settlementVoucherJoin = $hasSettlementVoucherLink
        ? "LEFT JOIN vouchers AS settlement_vouchers
             ON settlement_vouchers.id = discounts.voucher_id
            AND settlement_vouchers.related_module = 'student_settlements'"
        : 'LEFT JOIN vouchers AS settlement_vouchers ON 1 = 0';
    $discountRows = fetch_all(
        $pdo,
        "SELECT discounts.student_id,
                COALESCE(installments.academic_year_id, {$reservationYear}, students.academic_year_id) AS academic_year_id,
                SUM(discounts.amount) AS amount,
                SUM(CASE WHEN {$initialDiscount} THEN discounts.amount ELSE 0 END) AS initial_amount
         FROM discounts
         LEFT JOIN installments ON installments.id = discounts.installment_id
         {$reservationJoin}
         {$settlementVoucherJoin}
         INNER JOIN students ON students.id = discounts.student_id
         WHERE discounts.deleted_at IS NULL
           AND discounts.status = 'approved'
           AND settlement_vouchers.id IS NULL
         GROUP BY discounts.student_id, COALESCE(installments.academic_year_id, {$reservationYear}, students.academic_year_id)"
    );
    foreach ($discountRows as $discountRow) {
        $key = installments_export_year_key((int) $discountRow['student_id'], (int) $discountRow['academic_year_id']);
        if (isset($rows[$key])) {
            $rows[$key]['discount'] += (float) $discountRow['amount'];
            $rows[$key]['initial_discount'] += (float) $discountRow['initial_amount'];
        }
    }

    $exemptionRows = fetch_all(
        $pdo,
        "SELECT exemptions.student_id,
                COALESCE(installments.academic_year_id, students.academic_year_id) AS academic_year_id,
                SUM(exemptions.amount) AS amount
         FROM exemptions
         LEFT JOIN installments ON installments.id = exemptions.installment_id
         INNER JOIN students ON students.id = exemptions.student_id
         WHERE exemptions.deleted_at IS NULL AND exemptions.status = 'approved'
         GROUP BY exemptions.student_id, COALESCE(installments.academic_year_id, students.academic_year_id)"
    );
    foreach ($exemptionRows as $exemptionRow) {
        $key = installments_export_year_key((int) $exemptionRow['student_id'], (int) $exemptionRow['academic_year_id']);
        if (isset($rows[$key])) {
            $rows[$key]['extinguishment'] += (float) $exemptionRow['amount'];
        }
    }

    // Compatibility fallback for legacy partial settlements that have not yet
    // been normalized from discounts into exemptions.
    $legacyVoucherActiveSql = database_column_exists($pdo, 'vouchers', 'status')
        ? " AND vouchers.status = 'posted'"
        : '';
    if (database_column_exists($pdo, 'vouchers', 'deleted_at')) {
        $legacyVoucherActiveSql .= ' AND vouchers.deleted_at IS NULL';
    }
    $legacySettlementRows = $hasSettlementVoucherLink ? fetch_all(
        $pdo,
        "SELECT discounts.student_id,
                COALESCE(installments.academic_year_id, students.academic_year_id) AS academic_year_id,
                SUM(discounts.amount) AS amount
         FROM discounts
         INNER JOIN vouchers
           ON vouchers.id = discounts.voucher_id
          AND vouchers.related_module = 'student_settlements'
          {$legacyVoucherActiveSql}
         LEFT JOIN installments ON installments.id = discounts.installment_id
         INNER JOIN students ON students.id = discounts.student_id
         WHERE discounts.deleted_at IS NULL
           AND discounts.status = 'approved'
         GROUP BY discounts.student_id, COALESCE(installments.academic_year_id, students.academic_year_id)"
    ) : [];
    foreach ($legacySettlementRows as $legacySettlementRow) {
        $key = installments_export_year_key((int) $legacySettlementRow['student_id'], (int) $legacySettlementRow['academic_year_id']);
        if (isset($rows[$key])) {
            $rows[$key]['extinguishment'] += (float) $legacySettlementRow['amount'];
        }
    }

    $finalRows = array_map('installments_export_finalize_row', array_values($rows));
    usort($finalRows, static fn(array $left, array $right): int => [
        $right['academic_year_start'], $left['school_name'], $left['stage_name'], $left['class_name'], $left['full_name'],
    ] <=> [
        $left['academic_year_start'], $right['school_name'], $right['stage_name'], $right['class_name'], $right['full_name'],
    ]);
    return $finalRows;
}

function installments_export_collect_cancelled_reservations(
    PDO $pdo,
    array $allowedSchoolIds,
    int $schoolId = 0,
    int $classId = 0,
    int $academicYearId = 0
): array
{
    $allowedSchoolIds = array_values(array_unique(array_filter(array_map('intval', $allowedSchoolIds))));
    if (!$allowedSchoolIds) {
        return [];
    }

    $where = [
        "seat_reservations.deleted_at IS NULL",
        "seat_reservations.status = 'cancelled'",
        'seat_reservations.requested_school_id IN (' . implode(',', array_fill(0, count($allowedSchoolIds), '?')) . ')',
    ];
    $params = $allowedSchoolIds;
    if ($schoolId > 0) {
        $where[] = 'seat_reservations.requested_school_id = ?';
        $params[] = $schoolId;
    }
    if ($classId > 0) {
        $where[] = 'seat_reservations.requested_class_id = ?';
        $params[] = $classId;
    }
    if ($academicYearId > 0) {
        $where[] = 'seat_reservations.academic_year_id = ?';
        $params[] = $academicYearId;
    }
    $reservationReceiverSelect = installments_export_reservation_receiver_select($pdo, false);

    return fetch_all(
        $pdo,
        "SELECT seat_reservations.id, seat_reservations.reservation_code,
                COALESCE(students.student_code, '-') AS student_code,
                COALESCE(students.full_name, seat_reservations.student_name) AS student_name,
                COALESCE(NULLIF(students.guardian_phone, ''), seat_reservations.phone) AS phone,
                schools.name AS school_name, education_stages.name AS stage_name, classes.name AS class_name,
                COALESCE(academic_years.name, '-') AS academic_year_name,
                seat_reservations.reservation_date,
                COALESCE(seat_reservations.cancelled_at, seat_reservations.updated_at) AS cancelled_at,
                COALESCE({$reservationReceiverSelect}, '-') AS admission_employee,
                COALESCE(cancellers.name, '-') AS cancelled_by_name,
                CASE
                    WHEN COALESCE(seat_reservations.refund_amount, 0) + COALESCE(seat_reservations.retained_amount, 0) > 0
                    THEN COALESCE(seat_reservations.refund_amount, 0) + COALESCE(seat_reservations.retained_amount, 0)
                    ELSE COALESCE(seat_reservations.deposit_amount, 0)
                END AS collected_amount,
                COALESCE(seat_reservations.refund_amount, 0) AS refund_amount,
                COALESCE(seat_reservations.retained_amount, 0) AS retained_amount,
                COALESCE(vouchers.voucher_number, '-') AS cancellation_voucher_number,
                COALESCE(NULLIF(seat_reservations.cancellation_reason, ''), '-') AS cancellation_reason
         FROM seat_reservations
         INNER JOIN schools ON schools.id = seat_reservations.requested_school_id
         INNER JOIN classes ON classes.id = seat_reservations.requested_class_id
         INNER JOIN education_stages ON education_stages.id = classes.stage_id
         LEFT JOIN academic_years ON academic_years.id = seat_reservations.academic_year_id
         LEFT JOIN students ON students.id = COALESCE(seat_reservations.student_id, seat_reservations.converted_student_id)
         LEFT JOIN users AS reservation_creators ON reservation_creators.id = seat_reservations.created_by
         LEFT JOIN users AS cancellers ON cancellers.id = seat_reservations.cancelled_by
         LEFT JOIN vouchers ON vouchers.id = seat_reservations.cancellation_voucher_id
         WHERE " . implode(' AND ', $where) . "
         ORDER BY COALESCE(seat_reservations.cancelled_at, seat_reservations.updated_at) DESC, seat_reservations.id DESC",
        $params
    );
}

function installments_export_styles_xml(): string
{
    return <<<'XML'
<?xml version="1.0" encoding="UTF-8" standalone="yes"?>
<styleSheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">
  <numFmts count="3"><numFmt numFmtId="164" formatCode="#,##0 &quot;د.ع&quot;"/><numFmt numFmtId="165" formatCode="yyyy/mm/dd"/><numFmt numFmtId="166" formatCode="0%"/></numFmts>
  <fonts count="5">
    <font><sz val="10"/><name val="Arial"/><family val="2"/></font>
    <font><b/><sz val="18"/><name val="Arial"/><color rgb="FFFFFFFF"/></font>
    <font><b/><sz val="12"/><name val="Arial"/><color rgb="FF173C2C"/></font>
    <font><b/><sz val="10"/><name val="Arial"/><color rgb="FF173C2C"/></font>
    <font><b/><sz val="9"/><name val="Arial"/><color rgb="FFFFFFFF"/></font>
  </fonts>
  <fills count="7">
    <fill><patternFill patternType="none"/></fill><fill><patternFill patternType="gray125"/></fill>
    <fill><patternFill patternType="solid"><fgColor rgb="FF118C44"/></patternFill></fill>
    <fill><patternFill patternType="solid"><fgColor rgb="FFFFD900"/></patternFill></fill>
    <fill><patternFill patternType="solid"><fgColor rgb="FFEAF5EE"/></patternFill></fill>
    <fill><patternFill patternType="solid"><fgColor rgb="FFF7FAF8"/></patternFill></fill>
    <fill><patternFill patternType="solid"><fgColor rgb="FFDDF3E4"/></patternFill></fill>
  </fills>
  <borders count="2"><border><left/><right/><top/><bottom/><diagonal/></border><border><left style="thin"><color rgb="FFD0DDD6"/></left><right style="thin"><color rgb="FFD0DDD6"/></right><top style="thin"><color rgb="FFD0DDD6"/></top><bottom style="thin"><color rgb="FFD0DDD6"/></bottom><diagonal/></border></borders>
  <cellStyleXfs count="1"><xf numFmtId="0" fontId="0" fillId="0" borderId="0"/></cellStyleXfs>
  <cellXfs count="15">
    <xf numFmtId="0" fontId="0" fillId="0" borderId="0" xfId="0"><alignment readingOrder="2" vertical="center"/></xf>
    <xf numFmtId="0" fontId="1" fillId="2" borderId="0" xfId="0" applyFont="1" applyFill="1"><alignment horizontal="center" vertical="center" readingOrder="2"/></xf>
    <xf numFmtId="0" fontId="2" fillId="3" borderId="0" xfId="0" applyFont="1" applyFill="1"><alignment horizontal="center" vertical="center" readingOrder="2"/></xf>
    <xf numFmtId="0" fontId="3" fillId="4" borderId="1" xfId="0" applyFont="1" applyFill="1" applyBorder="1"><alignment horizontal="center" vertical="center" readingOrder="2"/></xf>
    <xf numFmtId="0" fontId="4" fillId="2" borderId="1" xfId="0" applyFont="1" applyFill="1" applyBorder="1"><alignment horizontal="center" vertical="center" readingOrder="2" wrapText="1"/></xf>
    <xf numFmtId="0" fontId="0" fillId="0" borderId="1" xfId="0" applyBorder="1"><alignment horizontal="right" vertical="center" readingOrder="2" wrapText="1"/></xf>
    <xf numFmtId="0" fontId="0" fillId="5" borderId="1" xfId="0" applyFill="1" applyBorder="1"><alignment horizontal="right" vertical="center" readingOrder="2" wrapText="1"/></xf>
    <xf numFmtId="164" fontId="0" fillId="0" borderId="1" xfId="0" applyNumberFormat="1" applyBorder="1"><alignment horizontal="center" vertical="center" readingOrder="2"/></xf>
    <xf numFmtId="164" fontId="0" fillId="5" borderId="1" xfId="0" applyNumberFormat="1" applyFill="1" applyBorder="1"><alignment horizontal="center" vertical="center" readingOrder="2"/></xf>
    <xf numFmtId="165" fontId="0" fillId="0" borderId="1" xfId="0" applyNumberFormat="1" applyBorder="1"><alignment horizontal="center" vertical="center"/></xf>
    <xf numFmtId="166" fontId="3" fillId="4" borderId="1" xfId="0" applyNumberFormat="1" applyFont="1" applyFill="1" applyBorder="1"><alignment horizontal="center" vertical="center"/></xf>
    <xf numFmtId="0" fontId="3" fillId="3" borderId="1" xfId="0" applyFont="1" applyFill="1" applyBorder="1"><alignment horizontal="right" vertical="center" readingOrder="2"/></xf>
    <xf numFmtId="164" fontId="3" fillId="3" borderId="1" xfId="0" applyNumberFormat="1" applyFont="1" applyFill="1" applyBorder="1"><alignment horizontal="center" vertical="center" readingOrder="2"/></xf>
    <xf numFmtId="0" fontId="3" fillId="6" borderId="1" xfId="0" applyFont="1" applyFill="1" applyBorder="1"><alignment horizontal="right" vertical="center" readingOrder="2" wrapText="1"/></xf>
    <xf numFmtId="164" fontId="3" fillId="6" borderId="1" xfId="0" applyNumberFormat="1" applyFont="1" applyFill="1" applyBorder="1"><alignment horizontal="center" vertical="center" readingOrder="2"/></xf>
  </cellXfs>
  <cellStyles count="1"><cellStyle name="Normal" xfId="0" builtinId="0"/></cellStyles>
</styleSheet>
XML;
}

function installments_export_sheet_xml(PDO $pdo, string $title, array $rows, bool $includeYearInStage = false): string
{
    $paymentColumnCount = 12;
    foreach ($rows as $row) {
        $paymentColumnCount = max($paymentColumnCount, count((array) ($row['installment_amounts'] ?? [])));
    }
    $totalReceivedColumnNumber = 12 + $paymentColumnCount;
    $remainingColumnNumber = $totalReceivedColumnNumber + 1;
    $ratioColumnNumber = $remainingColumnNumber + 1;
    $totalReceivedColumn = installments_export_column($totalReceivedColumnNumber);
    $remainingColumn = installments_export_column($remainingColumnNumber);
    $ratioColumn = installments_export_column($ratioColumnNumber);

    $headers = ['المدرسة', 'المرحلة', 'السنة الدراسية', 'الاسم', 'رقم الهاتف', 'تاريخ الحجز', 'موظف القبول', 'قيمة القسط الدراسي', 'قيمة القسط حسب الخطة', 'إجمالي الإطفاء', 'الخصم'];
    for ($sequence = 1; $sequence <= $paymentColumnCount; $sequence++) {
        $headers[] = installments_export_payment_header($sequence);
    }
    $headers = array_merge($headers, ['إجمالي المستلم', 'المبلغ المتبقي', 'نسبة السداد']);

    $sheetRows = [];
    $sheetRows[] = '<row r="1" ht="34" customHeight="1">' . installments_export_cell('A1', school_system_name($pdo), 1) . '</row>';
    $sheetRows[] = '<row r="2" ht="27" customHeight="1">' . installments_export_cell('A2', $title, 2) . '</row>';
    $sheetRows[] = '<row r="3" ht="23" customHeight="1">' . installments_export_cell('A3', 'عدد الطلاب: ' . count($rows) . ' | تاريخ التصدير: ' . date('Y/m/d H:i'), 3) . '</row>';
    $sheetRows[] = '<row r="4" ht="8" customHeight="1"/>';
    $headerCells = '';
    foreach ($headers as $index => $header) {
        $headerCells .= installments_export_cell(installments_export_column($index + 1) . '5', $header, 4);
    }
    $sheetRows[] = '<row r="5" ht="42" customHeight="1">' . $headerCells . '</row>';

    $excelRow = 6;
    foreach ($rows as $row) {
        $completed = !empty($row['is_complete']);
        $textStyle = $completed ? 13 : ($excelRow % 2 === 0 ? 5 : 6);
        $moneyStyle = $completed ? 14 : ($excelRow % 2 === 0 ? 7 : 8);
        $cells = installments_export_cell('A' . $excelRow, $row['school_name'], $textStyle)
            . installments_export_cell('B' . $excelRow, (string) $row['stage_label'], $textStyle)
            . installments_export_cell('C' . $excelRow, $row['academic_year_name'] ?? '-', $textStyle)
            . installments_export_cell('D' . $excelRow, $row['full_name'], $textStyle)
            . installments_export_cell('E' . $excelRow, $row['guardian_phone'], $textStyle)
            . installments_export_cell('F' . $excelRow, installments_export_excel_date($row['reservation_date']), 9, 'date')
            . installments_export_cell('G' . $excelRow, $row['admission_employee'] ?: '-', $textStyle)
            . installments_export_cell('H' . $excelRow, $row['tuition_fee'], $moneyStyle, 'number')
            . installments_export_cell('I' . $excelRow, $row['installment_value'], $moneyStyle, 'number')
            . installments_export_cell('J' . $excelRow, $row['extinguishment'], $moneyStyle, 'number')
            . installments_export_cell('K' . $excelRow, $row['discount'], $moneyStyle, 'number');
        for ($sequence = 1; $sequence <= $paymentColumnCount; $sequence++) {
            $cells .= installments_export_cell(installments_export_column(11 + $sequence) . $excelRow, $row['installment_amounts'][$sequence] ?? 0, $moneyStyle, 'number');
        }
        $cells .= installments_export_cell($totalReceivedColumn . $excelRow, $row['total_received'], $moneyStyle, 'number')
            . installments_export_cell($remainingColumn . $excelRow, $row['remaining_amount'], $moneyStyle, 'number')
            . installments_export_cell($ratioColumn . $excelRow, $row['payment_ratio'], 10, 'number');
        $sheetRows[] = '<row r="' . $excelRow . '" ht="28" customHeight="1">' . $cells . '</row>';
        $excelRow++;
    }

    if (!$rows) {
        $sheetRows[] = '<row r="6" ht="34" customHeight="1">' . installments_export_cell('A6', 'لا توجد بيانات ضمن هذا التصنيف.', 5) . '</row>';
        $excelRow = 7;
    }
    $lastDataRow = max(5, $excelRow - 1);
    $totalRow = $excelRow;
    $totalCells = installments_export_cell('A' . $totalRow, 'الإجمالي', 11);
    for ($columnNumber = 8; $columnNumber <= $remainingColumnNumber; $columnNumber++) {
        $column = installments_export_column($columnNumber);
        $cached = 0.0;
        $fieldMap = [8 => 'tuition_fee', 9 => 'installment_value', 10 => 'extinguishment', 11 => 'discount', $totalReceivedColumnNumber => 'total_received', $remainingColumnNumber => 'remaining_amount'];
        if (isset($fieldMap[$columnNumber])) {
            $cached = array_sum(array_map(static fn(array $row): float => (float) ($row[$fieldMap[$columnNumber]] ?? 0), $rows));
        } elseif ($columnNumber >= 12 && $columnNumber < $totalReceivedColumnNumber) {
            $sequence = $columnNumber - 11;
            $cached = array_sum(array_map(static fn(array $row): float => (float) ($row['installment_amounts'][$sequence] ?? 0), $rows));
        }
        $totalCells .= installments_export_cell($column . $totalRow, $cached, 12, 'number');
    }
    $averageRatio = $rows ? array_sum(array_column($rows, 'payment_ratio')) / count($rows) : 0.0;
    $totalCells .= installments_export_cell($ratioColumn . $totalRow, $averageRatio, 10, 'number');
    $sheetRows[] = '<row r="' . $totalRow . '" ht="28" customHeight="1">' . $totalCells . '</row>';

    $merges = ['A1:' . $ratioColumn . '1', 'A2:' . $ratioColumn . '2', 'A3:' . $ratioColumn . '3', 'A' . $totalRow . ':G' . $totalRow];
    if (!$rows) {
        $merges[] = 'A6:' . $ratioColumn . '6';
    }
    $mergeXml = implode('', array_map(static fn(string $range): string => '<mergeCell ref="' . $range . '"/>', $merges));
    $autoFilter = $rows ? '<autoFilter ref="A5:' . $ratioColumn . $lastDataRow . '"/>' : '';

    return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
        . '<worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">'
        . '<sheetPr><pageSetUpPr fitToPage="1"/></sheetPr>'
        . '<dimension ref="A1:' . $ratioColumn . $totalRow . '"/>'
        . '<sheetViews><sheetView rightToLeft="1" showGridLines="0" workbookViewId="0"><pane ySplit="5" topLeftCell="A6" activePane="bottomLeft" state="frozen"/><selection pane="bottomLeft" activeCell="A6" sqref="A6"/></sheetView></sheetViews>'
        . '<sheetFormatPr defaultRowHeight="20"/>'
        . '<cols><col min="1" max="1" width="23" customWidth="1"/><col min="2" max="2" width="27" customWidth="1"/><col min="3" max="3" width="16" customWidth="1"/><col min="4" max="4" width="28" customWidth="1"/><col min="5" max="5" width="16" customWidth="1"/><col min="6" max="6" width="14" customWidth="1"/><col min="7" max="7" width="21" customWidth="1"/><col min="8" max="11" width="17" customWidth="1"/><col min="12" max="' . (11 + $paymentColumnCount) . '" width="14" customWidth="1"/><col min="' . $totalReceivedColumnNumber . '" max="' . $remainingColumnNumber . '" width="17" customWidth="1"/><col min="' . $ratioColumnNumber . '" max="' . $ratioColumnNumber . '" width="13" customWidth="1"/></cols>'
        . '<sheetData>' . implode('', $sheetRows) . '</sheetData>'
        . $autoFilter
        . '<mergeCells count="' . count($merges) . '">' . $mergeXml . '</mergeCells>'
        . '<pageMargins left="0.2" right="0.2" top="0.35" bottom="0.35" header="0.15" footer="0.15"/>'
        . '<pageSetup paperSize="9" orientation="landscape" fitToWidth="1" fitToHeight="0"/>'
        . '</worksheet>';
}

function installments_export_cancelled_sheet_xml(PDO $pdo, array $rows): string
{
    $headers = [
        'رقم الحجز', 'الرقم التعريفي', 'اسم الطالب', 'رقم الهاتف', 'المدرسة', 'المرحلة / الصف',
        'السنة الدراسية', 'تاريخ الحجز', 'تاريخ ووقت الإلغاء', 'موظف القبول', 'المبلغ المقبوض',
        'المبلغ المسترجع', 'المبلغ المستقطع', 'ألغاه', 'سند العكس', 'سبب الإلغاء',
    ];
    $sheetRows = [
        '<row r="1" ht="34" customHeight="1">' . installments_export_cell('A1', school_system_name($pdo), 1) . '</row>',
        '<row r="2" ht="27" customHeight="1">' . installments_export_cell('A2', 'الحجوزات الملغية', 2) . '</row>',
        '<row r="3" ht="23" customHeight="1">' . installments_export_cell('A3', 'عدد الحجوزات الملغية: ' . count($rows) . ' | تاريخ التصدير: ' . date('Y/m/d H:i'), 3) . '</row>',
        '<row r="4" ht="8" customHeight="1"/>',
    ];
    $headerCells = '';
    foreach ($headers as $index => $header) {
        $headerCells .= installments_export_cell(installments_export_column($index + 1) . '5', $header, 4);
    }
    $sheetRows[] = '<row r="5" ht="42" customHeight="1">' . $headerCells . '</row>';

    $excelRow = 6;
    foreach ($rows as $row) {
        $textStyle = $excelRow % 2 === 0 ? 5 : 6;
        $moneyStyle = $excelRow % 2 === 0 ? 7 : 8;
        $stageLabel = student_grade_label($row['class_name'] ?? null, $row['stage_name'] ?? null);
        $cells = installments_export_cell('A' . $excelRow, $row['reservation_code'] ?? '-', $textStyle)
            . installments_export_cell('B' . $excelRow, $row['student_code'] ?? '-', $textStyle)
            . installments_export_cell('C' . $excelRow, $row['student_name'] ?? '-', $textStyle)
            . installments_export_cell('D' . $excelRow, $row['phone'] ?? '-', $textStyle)
            . installments_export_cell('E' . $excelRow, $row['school_name'] ?? '-', $textStyle)
            . installments_export_cell('F' . $excelRow, $stageLabel, $textStyle)
            . installments_export_cell('G' . $excelRow, $row['academic_year_name'] ?? '-', $textStyle)
            . installments_export_cell('H' . $excelRow, $row['reservation_date'] ?? '-', $textStyle)
            . installments_export_cell('I' . $excelRow, $row['cancelled_at'] ?? '-', $textStyle)
            . installments_export_cell('J' . $excelRow, $row['admission_employee'] ?? '-', $textStyle)
            . installments_export_cell('K' . $excelRow, $row['collected_amount'] ?? 0, $moneyStyle, 'number')
            . installments_export_cell('L' . $excelRow, $row['refund_amount'] ?? 0, $moneyStyle, 'number')
            . installments_export_cell('M' . $excelRow, $row['retained_amount'] ?? 0, $moneyStyle, 'number')
            . installments_export_cell('N' . $excelRow, $row['cancelled_by_name'] ?? '-', $textStyle)
            . installments_export_cell('O' . $excelRow, $row['cancellation_voucher_number'] ?? '-', $textStyle)
            . installments_export_cell('P' . $excelRow, $row['cancellation_reason'] ?? '-', $textStyle);
        $sheetRows[] = '<row r="' . $excelRow . '" ht="30" customHeight="1">' . $cells . '</row>';
        $excelRow++;
    }

    if (!$rows) {
        $sheetRows[] = '<row r="6" ht="34" customHeight="1">' . installments_export_cell('A6', 'لا توجد حجوزات ملغية ضمن النطاق المحدد.', 5) . '</row>';
        $excelRow = 7;
    }
    $lastDataRow = max(5, $excelRow - 1);
    $totalRow = $excelRow;
    $sheetRows[] = '<row r="' . $totalRow . '" ht="28" customHeight="1">'
        . installments_export_cell('A' . $totalRow, 'الإجمالي', 11)
        . installments_export_cell('K' . $totalRow, array_sum(array_column($rows, 'collected_amount')), 12, 'number')
        . installments_export_cell('L' . $totalRow, array_sum(array_column($rows, 'refund_amount')), 12, 'number')
        . installments_export_cell('M' . $totalRow, array_sum(array_column($rows, 'retained_amount')), 12, 'number')
        . '</row>';

    $merges = ['A1:P1', 'A2:P2', 'A3:P3', 'A' . $totalRow . ':J' . $totalRow];
    if (!$rows) {
        $merges[] = 'A6:P6';
    }
    $mergeXml = implode('', array_map(static fn(string $range): string => '<mergeCell ref="' . $range . '"/>', $merges));
    $autoFilter = $rows ? '<autoFilter ref="A5:P' . $lastDataRow . '"/>' : '';

    return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
        . '<worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">'
        . '<sheetPr><pageSetUpPr fitToPage="1"/></sheetPr>'
        . '<dimension ref="A1:P' . $totalRow . '"/>'
        . '<sheetViews><sheetView rightToLeft="1" showGridLines="0" workbookViewId="0"><pane ySplit="5" topLeftCell="A6" activePane="bottomLeft" state="frozen"/><selection pane="bottomLeft" activeCell="A6" sqref="A6"/></sheetView></sheetViews>'
        . '<sheetFormatPr defaultRowHeight="20"/>'
        . '<cols><col min="1" max="2" width="18" customWidth="1"/><col min="3" max="3" width="29" customWidth="1"/><col min="4" max="4" width="16" customWidth="1"/><col min="5" max="7" width="23" customWidth="1"/><col min="8" max="9" width="20" customWidth="1"/><col min="10" max="10" width="21" customWidth="1"/><col min="11" max="13" width="18" customWidth="1"/><col min="14" max="15" width="21" customWidth="1"/><col min="16" max="16" width="38" customWidth="1"/></cols>'
        . '<sheetData>' . implode('', $sheetRows) . '</sheetData>'
        . $autoFilter
        . '<mergeCells count="' . count($merges) . '">' . $mergeXml . '</mergeCells>'
        . '<pageMargins left="0.2" right="0.2" top="0.35" bottom="0.35" header="0.15" footer="0.15"/>'
        . '<pageSetup paperSize="9" orientation="landscape" fitToWidth="1" fitToHeight="0"/>'
        . '</worksheet>';
}

function installments_export_create_xlsx(PDO $pdo, array $workbookData): string
{
    if (!class_exists(ZipArchive::class)) {
        throw new RuntimeException('امتداد ZipArchive المطلوب لإنشاء Excel غير مفعّل على الاستضافة.');
    }
    $temp = tempnam(sys_get_temp_dir(), 'student-installments-');
    if ($temp === false) {
        throw new RuntimeException('تعذر إنشاء ملف Excel المؤقت.');
    }
    $zip = new ZipArchive();
    if ($zip->open($temp, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
        @unlink($temp);
        throw new RuntimeException('تعذر إنشاء ملف Excel.');
    }

    $sheetNames = ['طلاب السنة الحالية', 'طلاب السنوات القادمة', 'طلاب السنوات السابقة', 'حجوزات مكتملة', 'الحجوزات الملغية'];
    $contentOverrides = '';
    $workbookSheets = '';
    $workbookRelationships = '';
    foreach ($sheetNames as $index => $sheetName) {
        $sheetNumber = $index + 1;
        $contentOverrides .= '<Override PartName="/xl/worksheets/sheet' . $sheetNumber . '.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/>';
        $workbookSheets .= '<sheet name="' . installments_export_xml($sheetName) . '" sheetId="' . $sheetNumber . '" r:id="rId' . $sheetNumber . '"/>';
        $workbookRelationships .= '<Relationship Id="rId' . $sheetNumber . '" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/sheet' . $sheetNumber . '.xml"/>';
    }

    $zip->addFromString('[Content_Types].xml', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types"><Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/><Default Extension="xml" ContentType="application/xml"/><Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/><Override PartName="/xl/styles.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.styles+xml"/>' . $contentOverrides . '<Override PartName="/docProps/core.xml" ContentType="application/vnd.openxmlformats-package.core-properties+xml"/><Override PartName="/docProps/app.xml" ContentType="application/vnd.openxmlformats-officedocument.extended-properties+xml"/></Types>');
    $zip->addFromString('_rels/.rels', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"><Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="xl/workbook.xml"/><Relationship Id="rId2" Type="http://schemas.openxmlformats.org/package/2006/relationships/metadata/core-properties" Target="docProps/core.xml"/><Relationship Id="rId3" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/extended-properties" Target="docProps/app.xml"/></Relationships>');
    $zip->addFromString('xl/workbook.xml', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships"><workbookPr/><bookViews><workbookView activeTab="0"/></bookViews><sheets>' . $workbookSheets . '</sheets><calcPr calcId="191029" fullCalcOnLoad="1" forceFullCalc="1"/></workbook>');
    $stylesRelationshipId = count($sheetNames) + 1;
    $zip->addFromString('xl/_rels/workbook.xml.rels', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">' . $workbookRelationships . '<Relationship Id="rId' . $stylesRelationshipId . '" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/styles" Target="styles.xml"/></Relationships>');
    $zip->addFromString('xl/styles.xml', installments_export_styles_xml());
    $zip->addFromString('xl/worksheets/sheet1.xml', installments_export_sheet_xml($pdo, 'طلاب السنة الدراسية الحالية - ' . ($workbookData['current_year_name'] ?? '-'), $workbookData['current'] ?? []));
    $zip->addFromString('xl/worksheets/sheet2.xml', installments_export_sheet_xml($pdo, 'طلاب السنوات الدراسية القادمة', $workbookData['future'] ?? [], true));
    $zip->addFromString('xl/worksheets/sheet3.xml', installments_export_sheet_xml($pdo, 'طلاب السنوات الدراسية السابقة', $workbookData['previous'] ?? [], true));
    $zip->addFromString('xl/worksheets/sheet4.xml', installments_export_sheet_xml($pdo, 'الحجوزات المكتملة بنسبة 100% - ' . ($workbookData['current_year_name'] ?? '-'), $workbookData['completed'] ?? []));
    $zip->addFromString('xl/worksheets/sheet5.xml', installments_export_cancelled_sheet_xml($pdo, $workbookData['cancelled'] ?? []));
    $zip->addFromString('docProps/core.xml', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><cp:coreProperties xmlns:cp="http://schemas.openxmlformats.org/package/2006/metadata/core-properties" xmlns:dc="http://purl.org/dc/elements/1.1/" xmlns:dcterms="http://purl.org/dc/terms/" xmlns:xsi="http://www.w3.org/2001/XMLSchema-instance"><dc:title>تقرير أقساط الطلاب</dc:title><dc:creator>' . installments_export_xml(school_system_name($pdo)) . '</dc:creator><dcterms:created xsi:type="dcterms:W3CDTF">' . gmdate('Y-m-d\TH:i:s\Z') . '</dcterms:created></cp:coreProperties>');
    $zip->addFromString('docProps/app.xml', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><Properties xmlns="http://schemas.openxmlformats.org/officeDocument/2006/extended-properties"><Application>مدارس زهور بغداد</Application></Properties>');
    if (!$zip->close()) {
        @unlink($temp);
        throw new RuntimeException('تعذر إكمال ملف Excel.');
    }
    return $temp;
}

function installments_export_stream_xlsx(PDO $pdo, array $workbookData): never
{
    $temp = installments_export_create_xlsx($pdo, $workbookData);
    $filename = 'student-installments-' . date('Ymd-His') . '.xlsx';
    while (ob_get_level() > 0) {
        ob_end_clean();
    }
    header('Content-Type: application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
    header('Content-Disposition: attachment; filename="' . $filename . '"');
    header('Content-Length: ' . filesize($temp));
    header('Cache-Control: private, max-age=0, must-revalidate');
    header('X-Content-Type-Options: nosniff');
    readfile($temp);
    @unlink($temp);
    exit;
}
