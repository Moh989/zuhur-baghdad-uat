<?php
declare(strict_types=1);

function academic_year_month_count(string $startDate, ?string $endDate = null): int
{
    try {
        $start = new DateTimeImmutable($startDate);
        $end = new DateTimeImmutable($endDate ?: $startDate);
    } catch (Throwable) {
        return 1;
    }

    $months = (((int) $end->format('Y') - (int) $start->format('Y')) * 12)
        + (int) $end->format('n') - (int) $start->format('n') + 1;

    return max(1, min(12, $months));
}

function academic_month_installment_title(DateTimeInterface $date): string
{
    $months = [
        1 => 'كانون الثاني', 2 => 'شباط', 3 => 'آذار', 4 => 'نيسان',
        5 => 'أيار', 6 => 'حزيران', 7 => 'تموز', 8 => 'آب',
        9 => 'أيلول', 10 => 'تشرين الأول', 11 => 'تشرين الثاني', 12 => 'كانون الأول',
    ];

    return 'قسط شهر ' . ($months[(int) $date->format('n')] ?? $date->format('m'));
}

function reservation_schedule_start_date(string $academicYearStart, string $reservationDate): string
{
    $yearStart = DateTimeImmutable::createFromFormat('!Y-m-d', $academicYearStart);
    $bookedAt = DateTimeImmutable::createFromFormat('!Y-m-d', $reservationDate);
    if (!$yearStart || !$bookedAt) {
        return $academicYearStart;
    }

    return ($bookedAt > $yearStart ? $bookedAt : $yearStart)->format('Y-m-d');
}

function reservation_payment_plan_count(string $plan, string $academicYearStart, string $reservationDate): int
{
    return $plan === 'monthly' ? 12 : 4;
}

function reservation_selected_payment_plan_count(
    string $plan,
    string $academicYearStart,
    string $reservationDate,
    int $requestedCount
): int {
    $maximum = reservation_payment_plan_count($plan, $academicYearStart, $reservationDate);
    if ($requestedCount < 1 || $requestedCount > $maximum) {
        $planLabel = $plan === 'monthly' ? 'الشهرية' : 'المحددة يدوياً';
        throw new RuntimeException(
            'عدد الدفعات ' . $planLabel . ' يجب أن يكون بين 1 و' . $maximum . '.'
        );
    }
    return $requestedCount;
}

function installment_plan_due_dates(
    string $plan,
    string $startDate,
    int $count,
    ?string $endDate = null,
    ?int $dueDay = null
): array {
    $count = max(1, min(12, $count));
    $start = DateTimeImmutable::createFromFormat('!Y-m-d', $startDate);
    if (!$start) {
        throw new RuntimeException('تاريخ بداية جدول الأقساط غير صحيح.');
    }

    $dates = [];
    $isMonthly = $plan === 'monthly';
    $isManual = in_array($plan, ['custom', 'two_payments', 'three_payments'], true);

    for ($index = 0; $index < $count; $index++) {
        if ($isMonthly) {
            // A late collection never moves the schedule: every installment is
            // anchored to the original booking/start date in 30-day cycles.
            $date = $start->modify('+' . ($index * 30) . ' days');
        } elseif ($isManual && $count === 4) {
            $date = $start->modify('+' . ($index * 60) . ' days');
        } elseif ($isManual && $count === 3) {
            $date = $start->modify('+' . ($index * 75) . ' days');
        } elseif ($isManual && $count === 2) {
            if ($index === 0) {
                $date = $start;
            } else {
                $yearEnd = $endDate ? DateTimeImmutable::createFromFormat('!Y-m-d', $endDate) : false;
                $secondDueYear = $yearEnd ? (int) $yearEnd->format('Y') : ((int) $start->format('Y') + 1);
                $fixedSecondDate = new DateTimeImmutable(sprintf('%04d-01-01', $secondDueYear));
                // A student who books after 1 January cannot receive a due date
                // earlier than the booking itself.
                $date = $fixedSecondDate < $start ? $start : $fixedSecondDate;
            }
        } else {
            $yearMonths = academic_year_month_count($startDate, $endDate);
            $monthOffset = $plan === 'custom'
                ? (int) floor(($index * $yearMonths) / $count)
                : $index;
            $date = $start->modify('+' . $monthOffset . ' months');
            if ($dueDay !== null) {
                $targetDueDay = max(1, min(31, $dueDay));
                $date = $date->setDate(
                    (int) $date->format('Y'),
                    (int) $date->format('m'),
                    min($targetDueDay, (int) $date->format('t'))
                );
            }
        }

        $dates[] = $date->format('Y-m-d');
    }

    return $dates;
}

function installment_plan_parts(
    string $plan,
    float $annualFee,
    string $startDate,
    ?int $customCount = null,
    ?string $endDate = null,
    ?int $dueDay = null
): array
{
    $definitions = [
        'annual' => ['دفعة سنوية'],
        'two_payments' => ['دفعة أولى', 'دفعة ثانية'],
        'three_payments' => ['دفعة أولى', 'دفعة ثانية', 'دفعة ثالثة'],
        'monthly' => ['قسط شهر أيلول', 'قسط شهر تشرين الأول', 'قسط شهر تشرين الثاني', 'قسط شهر كانون الأول', 'قسط شهر كانون الثاني', 'قسط شهر شباط', 'قسط شهر آذار', 'قسط شهر نيسان', 'قسط شهر أيار'],
        'custom' => ['دفعة سنوية'],
    ];
    if ($plan === 'custom' && $customCount !== null && $customCount > 0) {
        $count = max(1, min(12, $customCount));
        $definitions['custom'] = array_map(
            static fn(int $index): string => 'دفعة ' . $index,
            range(1, $count)
        );
    }

    // Some schools collect up to 12 scheduled payments even when the teaching
    // year has fewer calendar months, so the configured count is authoritative.
    if ($plan === 'monthly' && $customCount !== null && $customCount > 0) {
        $count = max(1, min(12, $customCount));
        $definitions['monthly'] = array_fill(0, $count, '');
    }

    $titles = $definitions[$plan] ?? $definitions['annual'];
    $count = count($titles);
    $dueDates = installment_plan_due_dates($plan, $startDate, $count, $endDate, $dueDay);
    $baseAmount = floor($annualFee / $count);
    $parts = [];
    $allocated = 0;

    foreach ($titles as $index => $title) {
        $amount = $index === $count - 1 ? $annualFee - $allocated : $baseAmount;
        $allocated += $amount;
        $date = new DateTimeImmutable($dueDates[$index]);

        if ($plan === 'monthly') {
            $title = academic_month_installment_title($date);
        }

        $parts[] = [
            'title' => $title,
            'amount' => $amount,
            'due_date' => $date->format('Y-m-d'),
            'sequence' => $index + 1,
        ];
    }

    return $parts;
}

function installment_plan_parts_after_initial_payment(
    string $plan,
    float $annualFee,
    float $initialPaymentAmount,
    string $startDate,
    ?int $customCount = null,
    ?string $endDate = null,
    ?int $dueDay = null
): array {
    $annualFee = max(0.0, $annualFee);
    $initialPaymentAmount = max(0.0, min($initialPaymentAmount, $annualFee));
    $parts = installment_plan_parts(
        $plan,
        $annualFee - $initialPaymentAmount,
        $startDate,
        $customCount,
        $endDate,
        $dueDay
    );

    /*
     * Keep the reservation collection in the first installment's original
     * value. Once allocated, every open installment carries only its equal
     * share of the balance that remained after the initial collection.
     */
    if ($parts && $initialPaymentAmount > 0.001) {
        $parts[0]['amount'] += $initialPaymentAmount;
    }
    return $parts;
}

function create_installments_for_student(
    PDO $pdo,
    int $studentId,
    int $academicYearId,
    float $annualFee,
    string $plan,
    ?int $customCount = null,
    ?int $seatReservationId = null,
    ?string $scheduleStartDate = null,
    float $initialPaymentAmount = 0.0
): void
{
    $year = fetch_one($pdo, "SELECT * FROM academic_years WHERE id = ?", [$academicYearId]);
    $startDate = $year['start_date'] ?? date('Y-m-d');
    $dueDay = null;
    if ($scheduleStartDate !== null && $scheduleStartDate !== '') {
        $startDate = reservation_schedule_start_date($startDate, $scheduleStartDate);
        $dueDay = (int) date('j', strtotime($scheduleStartDate));
    }
    $parts = installment_plan_parts_after_initial_payment(
        $plan,
        $annualFee,
        $initialPaymentAmount,
        $startDate,
        $customCount,
        $year['end_date'] ?? null,
        $dueDay
    );
    $hasReservationLink = $seatReservationId !== null && database_column_exists($pdo, 'installments', 'seat_reservation_id');
    $statement = $pdo->prepare($hasReservationLink
        ? "INSERT INTO installments (installment_code, student_id, seat_reservation_id, academic_year_id, title, sequence_number, total_amount, paid_amount, remaining_amount, due_date, status, created_at)
           VALUES (?, ?, ?, ?, ?, ?, ?, 0, ?, ?, ?, NOW())"
        : "INSERT INTO installments (installment_code, student_id, academic_year_id, title, sequence_number, total_amount, paid_amount, remaining_amount, due_date, status, created_at)
           VALUES (?, ?, ?, ?, ?, ?, 0, ?, ?, ?, NOW())"
    );

    foreach ($parts as $part) {
        $status = (float) $part['amount'] <= 0.001
            ? 'paid'
            : (strtotime($part['due_date']) < strtotime(date('Y-m-d')) ? 'overdue' : 'unpaid');
        $values = [
            next_serial($pdo, 'installments', 'installment_code', 'INS'),
            $studentId,
            $academicYearId,
            $part['title'],
            $part['sequence'],
            $part['amount'],
            $part['amount'],
            $part['due_date'],
            $status,
        ];
        if ($hasReservationLink) {
            array_splice($values, 2, 0, [$seatReservationId]);
        }
        $statement->execute($values);
    }
}

function payment_plan_from_count(int $count): string
{
    return match ($count) {
        2 => 'two_payments',
        3 => 'three_payments',
        9 => 'monthly',
        default => $count <= 1 ? 'annual' : 'custom',
    };
}

function class_annual_fee(PDO $pdo, int $classId): float
{
    return (float) class_finance_settings($pdo, $classId)['annual_fee'];
}

function class_installments_count(PDO $pdo, int $classId): int
{
    return (int) class_finance_settings($pdo, $classId)['installments_count'];
}

function class_finance_settings(PDO $pdo, int $classId): array
{
    $class = fetch_one(
        $pdo,
        "SELECT annual_fee, installments_count
         FROM classes
         WHERE id = ? AND deleted_at IS NULL",
        [$classId]
    );
    if (!$class) {
        return ['annual_fee' => 0.0, 'installments_count' => 3];
    }

    return [
        'annual_fee' => max(0, normalize_amount($class['annual_fee'] ?? 0)),
        'installments_count' => max(1, min(12, (int) ($class['installments_count'] ?? 3))),
    ];
}

function recalculate_installment(PDO $pdo, int $installmentId): void
{
    recalculate_payment_installment($pdo, $installmentId);
}

function create_student_payment(PDO $pdo, array $data, array $allocations): int
{
    return create_payment_transaction($pdo, [
        'student_id' => (int) $data['student_id'],
        'seat_reservation_id' => !empty($data['seat_reservation_id']) ? (int) $data['seat_reservation_id'] : null,
        'payer_name' => $data['payer_name'] ?? '',
        'payer_relation' => $data['payer_relation'] ?? '',
        'payment_method' => $data['payment_method'] ?? $data['method'] ?? 'cash',
        'payment_status' => 'completed',
        'total_amount' => (float) ($data['total_amount'] ?? $data['amount'] ?? 0),
        'payment_date' => $data['payment_date'] ?? date('Y-m-d'),
        'reference_number' => $data['reference_number'] ?? '',
        'notes' => $data['notes'] ?? '',
        'received_by_user_id' => (int) ($data['received_by_user_id'] ?? $data['received_by'] ?? ($_SESSION['user_id'] ?? 0)),
        'allow_receiver_selection' => !empty($data['allow_receiver_selection']),
    ], $allocations, null, can('payments.approve_overpayment'));
}

function ensure_balanced_entries(array $entries): void
{
    $debit = 0;
    $credit = 0;
    foreach ($entries as $entry) {
        $debit += (float) ($entry['debit'] ?? 0);
        $credit += (float) ($entry['credit'] ?? 0);
    }

    if (abs($debit - $credit) > 0.001) {
        throw new RuntimeException('لا يمكن حفظ سند قيد غير متوازن. مجموع المدين يجب أن يساوي مجموع الدائن.');
    }
}
