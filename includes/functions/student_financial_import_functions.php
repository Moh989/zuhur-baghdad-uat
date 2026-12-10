<?php
declare(strict_types=1);

function student_financial_import_headers(): array
{
    return [
        'school' => ['المدرسة', 'المدرسة / القسم'],
        'class' => ['المرحلة', 'الصف', 'المرحلة / الصف'],
        'name' => ['الاسم', 'اسم الطالب', 'الاسم الرباعي'],
        'phone' => ['رقم الهاتف', 'رقم هاتف ولي الأمر'],
        'reservation_date' => ['تاريخ الحجز'],
        'employee' => ['موظف القبول'],
        'tuition_fee' => ['قيمة القسط الدراسي', 'قيمة القسط السنوي'],
        'installment_value' => ['قيمة الدفعة الواحدة'],
        'extinguishment' => ['اجمالي الاطفائ', 'إجمالي الإطفاء'],
        'discount' => ['الخصم'],
        'installment_1' => ['القسط الاول', 'القسط الأول'],
        'installment_2' => ['القسط الثاني'],
        'installment_3' => ['القسط الثالث'],
        'installment_4' => ['القسط الرابع'],
        'installment_5' => ['القسط الخامس'],
        'installment_6' => ['القسط السادس'],
        'installment_7' => ['القسط السابع'],
        'installment_8' => ['القسط الثامن'],
        'installment_9' => ['القسط التاسع'],
        'installment_10' => ['القسط العاشر'],
        'installment_11' => ['القسط الحادي عشر'],
        'installment_12' => ['القسط الثاني عشر'],
        'total_received' => ['اجمالي المستلم', 'إجمالي المستلم'],
        'remaining' => ['المبلغ المتبقي'],
        'wallet' => ['رصيد المحفظة'],
        'ratio' => ['نسبة السداد'],
        'academic_year' => ['السنة الدراسية'],
    ];
}

function student_financial_import_text_key(mixed $value): string
{
    $value = import_normalize((string) $value);
    $value = strtr($value, [
        'أ' => 'ا', 'إ' => 'ا', 'آ' => 'ا', 'ى' => 'ي', 'ة' => 'ه',
        'ؤ' => 'و', 'ئ' => 'ي',
    ]);
    $value = preg_replace('/[^\p{Arabic}\p{L}\p{N}]+/u', ' ', $value) ?? $value;
    return trim(preg_replace('/\s+/u', ' ', $value) ?? $value);
}

function student_financial_import_identity_key(mixed $name, mixed $phone): string
{
    $normalizedPhone = preg_replace('/\D+/u', '', strtr((string) $phone, [
        '٠' => '0', '١' => '1', '٢' => '2', '٣' => '3', '٤' => '4',
        '٥' => '5', '٦' => '6', '٧' => '7', '٨' => '8', '٩' => '9',
    ])) ?? '';
    return student_financial_import_text_key($name) . '|' . $normalizedPhone;
}

function student_financial_import_class_key(mixed $value): string
{
    $value = preg_replace('/\b20\d{2}\b/u', '', student_financial_import_text_key($value)) ?? '';
    $parts = preg_split('/\s+/u', trim($value), -1, PREG_SPLIT_NO_EMPTY) ?: [];
    $parts = array_map(static function (string $part): string {
        return str_starts_with($part, 'ال') && mb_strlen($part) > 4 ? mb_substr($part, 2) : $part;
    }, $parts);
    return implode(' ', $parts);
}

function student_financial_import_class_ordinal(mixed $value): string
{
    $key = student_financial_import_class_key($value);
    foreach (['اول', 'ثاني', 'ثالث', 'رابع', 'خامس', 'سادس'] as $ordinal) {
        if (preg_match('/(?:^|\s)' . preg_quote($ordinal, '/') . '(?:\s|$)/u', $key)) {
            return $ordinal;
        }
    }
    return '';
}

function student_financial_import_class_level(mixed $value): string
{
    $key = student_financial_import_text_key($value);
    if (str_contains($key, 'متوسط')) {
        return 'middle';
    }
    if (str_contains($key, 'اعداد') || str_contains($key, 'علمي') || str_contains($key, 'ادبي')) {
        return 'preparatory';
    }
    if (str_contains($key, 'ابتدا') || str_contains($key, 'اساس')) {
        return 'primary';
    }
    return '';
}

function student_financial_import_header_map(array $rows): array
{
    $accepted = [];
    foreach (student_financial_import_headers() as $key => $labels) {
        foreach ($labels as $label) {
            $accepted[student_financial_import_text_key($label)] = $key;
        }
    }

    foreach (array_slice($rows, 0, 12, true) as $rowIndex => $row) {
        $map = [];
        foreach ($row as $columnIndex => $header) {
            $key = $accepted[student_financial_import_text_key($header)] ?? null;
            if ($key !== null) {
                $map[$key] = (int) $columnIndex;
            }
        }
        if (isset($map['school'], $map['class'], $map['name'], $map['phone'], $map['tuition_fee'], $map['total_received'], $map['remaining'])) {
            return ['row_index' => (int) $rowIndex, 'columns' => $map];
        }
    }

    throw new RuntimeException('لم يتم العثور على ترويسة تقرير الأقساط المعتمدة في الورقة.');
}

function student_financial_import_value(array $row, array $map, string $key): string
{
    return trim((string) ($row[$map[$key] ?? -1] ?? ''));
}

function student_financial_import_amount(array $row, array $map, string $key): float
{
    $raw = student_financial_import_value($row, $map, $key);
    if ($raw === '') {
        return 0.0;
    }
    $amount = normalize_amount($raw);
    if ($amount < 0) {
        throw new RuntimeException('لا يمكن استيراد مبلغ سالب في خانة ' . $key . '.');
    }
    return round($amount, 2);
}

function student_financial_import_signed_amount(array $row, array $map, string $key): float
{
    $raw = student_financial_import_value($row, $map, $key);
    return $raw === '' ? 0.0 : round(normalize_amount($raw), 2);
}

function student_financial_import_date(string $value, string $fallback): string
{
    $date = import_date_value($value);
    if (!$date || $date < '2000-01-01' || $date > '2100-12-31') {
        return $fallback;
    }
    return $date;
}

function student_financial_import_sheet_kind(string $sheetName): string
{
    $name = student_financial_import_text_key($sheetName);
    if (str_contains($name, 'ملغي') || str_contains($name, 'بدون حجوزات')) {
        return 'excluded';
    }
    if (str_contains($name, 'سابق')) {
        return 'previous';
    }
    if (str_contains($name, 'قادم')) {
        return 'future';
    }
    if (str_contains($name, 'مكتمل') || str_contains($name, 'متكمل')) {
        return 'completed';
    }
    return 'current';
}

function student_financial_import_category_labels(): array
{
    return [
        'current' => 'طلاب السنة الحالية',
        'previous' => 'طلاب السنوات السابقة',
        'future' => 'طلاب السنوات القادمة',
        'completed' => 'الحجوزات المكتملة',
    ];
}

function student_financial_import_installment_count(string $sheetKind, int $classCount, int $lastPaidSequence): int
{
    if ($sheetKind === 'previous') {
        return 1;
    }
    return max(1, min(12, max($classCount, $lastPaidSequence)));
}

function student_financial_import_payment_schedule(array $data): array
{
    return ($data['sheet_kind'] ?? '') === 'previous'
        ? [1 => (float) ($data['received'] ?? 0)]
        : ($data['installment_payments'] ?? []);
}

function student_financial_import_year_for_row(
    PDO $pdo,
    array $row,
    array $map,
    string $sheetKind,
    array $options,
    array $yearsByName
): array {
    $rowYear = student_financial_import_value($row, $map, 'academic_year');
    if ($rowYear !== '') {
        $year = $yearsByName[student_financial_import_text_key($rowYear)] ?? null;
        if (!$year) {
            throw new RuntimeException('السنة الدراسية المكتوبة في الصف غير معرفة في النظام: ' . $rowYear);
        }
        return $year;
    }

    $optionKey = match ($sheetKind) {
        'previous' => 'previous_academic_year_id',
        'future' => 'future_academic_year_id',
        default => 'academic_year_id',
    };
    $yearId = (int) ($options[$optionKey] ?? 0);
    if ($yearId <= 0) {
        throw new RuntimeException('لم تُحدد سنة دراسية لورقة ' . $sheetKind . '.');
    }
    $year = fetch_one($pdo, 'SELECT * FROM academic_years WHERE id = ? AND deleted_at IS NULL', [$yearId]);
    if (!$year) {
        throw new RuntimeException('السنة الدراسية المحددة غير موجودة.');
    }
    return $year;
}

function student_financial_import_indexes(PDO $pdo): array
{
    $schools = fetch_all($pdo, "SELECT * FROM schools WHERE deleted_at IS NULL AND status = 'active' ORDER BY sort_order, id");
    $schoolExact = [];
    $schoolByType = [];
    foreach ($schools as $school) {
        $schoolExact[student_financial_import_text_key($school['name'])] = $school;
        $schoolByType[(string) $school['level_type']][(string) $school['gender']] = $school;
    }

    $classes = [];
    $classOrdinals = [];
    foreach (fetch_all($pdo, "SELECT * FROM classes WHERE deleted_at IS NULL AND status = 'active' ORDER BY sort_order, id") as $class) {
        $schoolId = (int) $class['school_id'];
        $classes[$schoolId][student_financial_import_class_key($class['name'])] = $class;
        $ordinal = student_financial_import_class_ordinal($class['name']);
        if ($ordinal !== '') {
            if (array_key_exists($ordinal, $classOrdinals[$schoolId] ?? [])) {
                $classOrdinals[$schoolId][$ordinal] = null;
            } else {
                $classOrdinals[$schoolId][$ordinal] = $class;
            }
        }
    }

    $users = [];
    foreach (fetch_all($pdo, "SELECT id, name, username FROM users WHERE deleted_at IS NULL AND status = 'active'") as $user) {
        $users[student_financial_import_text_key($user['name'])] = $user;
        $users[student_financial_import_text_key($user['username'])] = $user;
    }

    $years = [];
    foreach (fetch_all($pdo, "SELECT * FROM academic_years WHERE deleted_at IS NULL") as $year) {
        $years[student_financial_import_text_key($year['name'])] = $year;
    }

    $studentIdentityIds = [];
    $studentYearKeys = [];
    foreach (fetch_all(
        $pdo,
        "SELECT id, full_name, guardian_phone, academic_year_id
         FROM students
         WHERE deleted_at IS NULL
         ORDER BY id"
    ) as $student) {
        $identityKey = student_financial_import_identity_key($student['full_name'], $student['guardian_phone']);
        if ($identityKey === '|') {
            continue;
        }
        $studentIdentityIds[$identityKey] ??= (int) $student['id'];
        if ((int) ($student['academic_year_id'] ?? 0) > 0) {
            $studentYearKeys[$identityKey . '|' . (int) $student['academic_year_id']] = true;
        }
    }

    if (database_table_exists($pdo, 'student_academic_records')) {
        foreach (fetch_all(
            $pdo,
            "SELECT students.full_name, students.guardian_phone, student_academic_records.academic_year_id
             FROM student_academic_records
             INNER JOIN students ON students.id = student_academic_records.student_id
                AND students.deleted_at IS NULL
             WHERE student_academic_records.deleted_at IS NULL"
        ) as $record) {
            $identityKey = student_financial_import_identity_key($record['full_name'], $record['guardian_phone']);
            $studentYearKeys[$identityKey . '|' . (int) $record['academic_year_id']] = true;
        }
    }

    foreach (fetch_all(
        $pdo,
        "SELECT students.full_name, students.guardian_phone, seat_reservations.academic_year_id
         FROM seat_reservations
         INNER JOIN students ON students.id = seat_reservations.student_id
            AND students.deleted_at IS NULL
         WHERE seat_reservations.status <> 'cancelled'
           AND seat_reservations.deleted_at IS NULL"
    ) as $reservation) {
        $identityKey = student_financial_import_identity_key($reservation['full_name'], $reservation['guardian_phone']);
        $studentYearKeys[$identityKey . '|' . (int) $reservation['academic_year_id']] = true;
    }

    return compact(
        'schoolExact',
        'schoolByType',
        'classes',
        'classOrdinals',
        'users',
        'years',
        'studentIdentityIds',
        'studentYearKeys'
    );
}

function student_financial_import_school(array $indexes, string $name): ?array
{
    $key = student_financial_import_text_key($name);
    if (isset($indexes['schoolExact'][$key])) {
        return $indexes['schoolExact'][$key];
    }

    $level = str_contains($key, 'متوسط') ? 'middle'
        : (str_contains($key, 'اعداد') ? 'preparatory'
            : (str_contains($key, 'اساس') || str_contains($key, 'ابتدا') ? 'primary' : ''));
    $gender = str_contains($key, 'بنات') ? 'girls' : (str_contains($key, 'بنين') ? 'boys' : '');
    return $level !== '' && $gender !== '' ? ($indexes['schoolByType'][$level][$gender] ?? null) : null;
}

function student_financial_import_validate_row(
    PDO $pdo,
    array $row,
    array $map,
    string $sheetName,
    string $sheetKind,
    array $options,
    array $indexes
): array {
    $name = preg_replace('/\s+/u', ' ', clean_string(student_financial_import_value($row, $map, 'name'))) ?? '';
    $phone = preg_replace('/\D+/u', '', strtr(student_financial_import_value($row, $map, 'phone'), [
        '٠' => '0', '١' => '1', '٢' => '2', '٣' => '3', '٤' => '4',
        '٥' => '5', '٦' => '6', '٧' => '7', '٨' => '8', '٩' => '9',
    ])) ?? '';
    $phoneWasPadded = strlen($phone) === 10 && str_starts_with($phone, '7');
    if ($phoneWasPadded) {
        $phone = '0' . $phone;
    }
    if ($name === '') {
        throw new RuntimeException('اسم الطالب فارغ.');
    }
    if (!$options['allow_legacy_identity'] && count(preg_split('/\s+/u', $name, -1, PREG_SPLIT_NO_EMPTY) ?: []) !== 4) {
        throw new RuntimeException('اسم الطالب يجب أن يتكون من أربعة مقاطع.');
    }
    if (!$options['allow_legacy_identity'] && !preg_match('/^\d{11}$/', $phone)) {
        throw new RuntimeException('رقم الهاتف يجب أن يتكون من 11 رقماً.');
    }
    if ($phone === '') {
        throw new RuntimeException('رقم الهاتف فارغ.');
    }

    $schoolName = student_financial_import_value($row, $map, 'school');
    $school = student_financial_import_school($indexes, $schoolName);
    if (!$school) {
        throw new RuntimeException('المدرسة غير معرفة في النظام: ' . ($schoolName ?: '-'));
    }
    $className = student_financial_import_value($row, $map, 'class');
    $classLevel = student_financial_import_class_level($className);
    $schoolAdjustment = '';
    if ($classLevel !== '' && $classLevel !== (string) ($school['level_type'] ?? '')) {
        $correctedSchool = $indexes['schoolByType'][$classLevel][(string) ($school['gender'] ?? '')] ?? null;
        if (!$correctedSchool) {
            throw new RuntimeException('المرحلة المكتوبة لا تتطابق مع المدرسة: ' . $schoolName . ' / ' . $className);
        }
        $schoolAdjustment = $schoolName . ' ← ' . $correctedSchool['name'] . ' بحسب الصف ' . $className;
        $school = $correctedSchool;
    }
    $schoolId = (int) $school['id'];
    $class = $indexes['classes'][$schoolId][student_financial_import_class_key($className)] ?? null;
    if (!$class) {
        $ordinal = student_financial_import_class_ordinal($className);
        $class = $ordinal !== '' ? ($indexes['classOrdinals'][$schoolId][$ordinal] ?? null) : null;
    }
    if (!$class) {
        throw new RuntimeException('الصف غير معرف داخل المدرسة: ' . ($className ?: '-'));
    }

    $year = student_financial_import_year_for_row($pdo, $row, $map, $sheetKind, $options, $indexes['years']);
    $reportedGrossFee = student_financial_import_amount($row, $map, 'tuition_fee');
    $sourceDiscount = student_financial_import_signed_amount($row, $map, 'discount');
    $negativeDiscountAdjustment = max(0, -$sourceDiscount);
    $grossFee = $reportedGrossFee + $negativeDiscountAdjustment;
    $discount = max(0, $sourceDiscount);
    $extinguishment = student_financial_import_amount($row, $map, 'extinguishment');
    $reportedReceived = student_financial_import_amount($row, $map, 'total_received');
    $reportedRemaining = student_financial_import_amount($row, $map, 'remaining');
    $wallet = student_financial_import_amount($row, $map, 'wallet');
    if ($grossFee <= 0) {
        throw new RuntimeException('قيمة القسط الدراسي يجب أن تكون أكبر من صفر.');
    }
    if ($discount + $extinguishment > $grossFee + 0.001) {
        throw new RuntimeException('مجموع الخصم والإطفاء أكبر من قيمة القسط.');
    }

    $installmentPayments = [];
    for ($sequence = 1; $sequence <= 12; $sequence++) {
        $installmentPayments[$sequence] = student_financial_import_amount($row, $map, 'installment_' . $sequence);
    }
    $columnsReceived = array_sum($installmentPayments);
    $netFee = $grossFee - $discount;
    $calculatedRemaining = $netFee - $columnsReceived - $extinguishment;
    if (abs($columnsReceived - $reportedReceived) > 1.0) {
        throw new RuntimeException('مجموع أعمدة الأقساط لا يساوي إجمالي المستلم.');
    }
    if ($calculatedRemaining < -1.0 || abs(max(0, $calculatedRemaining) - $reportedRemaining) > 1.0) {
        throw new RuntimeException('المعادلة المالية غير متوازنة: القسط ناقص الخصم والإطفاء لا يساوي المستلم والمتبقي.');
    }
    if ($sheetKind === 'completed' && $reportedRemaining > 1.0) {
        throw new RuntimeException('الطالب موجود في شيت الحجوزات المكتملة لكن ما زال بذمته مبلغ متبقٍ.');
    }

    $employeeName = student_financial_import_value($row, $map, 'employee');
    $employee = $indexes['users'][student_financial_import_text_key($employeeName)] ?? null;
    $receiverId = (int) ($employee['id'] ?? $options['default_user_id']);
    $lastPaidSequence = 0;
    foreach ($installmentPayments as $sequence => $amount) {
        if ($amount > 0.001) {
            $lastPaidSequence = (int) $sequence;
        }
    }
    $installmentCount = student_financial_import_installment_count(
        $sheetKind,
        (int) ($class['installments_count'] ?? 1),
        $lastPaidSequence
    );

    return [
        'sheet_name' => $sheetName,
        'sheet_kind' => $sheetKind,
        'name' => $name,
        'phone' => $phone,
        'phone_was_padded' => $phoneWasPadded,
        'school' => $school,
        'school_adjustment' => $schoolAdjustment,
        'class' => $class,
        'year' => $year,
        'reservation_date' => student_financial_import_date(
            student_financial_import_value($row, $map, 'reservation_date'),
            (string) $options['posting_date']
        ),
        'receiver_id' => $receiverId,
        'employee_name' => $employeeName,
        'reported_gross_fee' => $reportedGrossFee,
        'gross_fee' => $grossFee,
        'discount' => $discount,
        'negative_discount_adjustment' => $negativeDiscountAdjustment,
        'extinguishment' => $extinguishment,
        'net_fee' => $netFee,
        'received' => $columnsReceived,
        'remaining' => max(0, $calculatedRemaining),
        'reported_remaining' => $reportedRemaining,
        'wallet' => $wallet,
        'installment_payments' => $installmentPayments,
        'installment_count' => $installmentCount,
        'installment_value' => student_financial_import_amount($row, $map, 'installment_value'),
        'employee_matched' => $employee !== null,
    ];
}

function student_financial_import_create_installments(PDO $pdo, array $data, int $studentId, int $reservationId): array
{
    $count = (int) $data['installment_count'];
    $isPreviousBalance = ($data['sheet_kind'] ?? '') === 'previous';
    $payments = array_slice(student_financial_import_payment_schedule($data), 0, $count, true);
    $unpaidBeforeExtinguishment = max(0, (float) $data['remaining'] + (float) $data['extinguishment']);
    $baseExtra = floor($unpaidBeforeExtinguishment / $count);
    $extraAllocated = 0.0;
    $parts = $isPreviousBalance
        ? [[
            'title' => 'رصيد أقساط مرحل - ' . (string) $data['year']['name'],
            'due_date' => (string) $data['year']['end_date'],
        ]]
        : installment_plan_parts(
            'custom',
            (float) $data['net_fee'],
            (string) $data['year']['start_date'],
            $count,
            (string) $data['year']['end_date']
        );
    $statement = $pdo->prepare(
        "INSERT INTO installments
            (installment_code, student_id, seat_reservation_id, academic_year_id, title, sequence_number,
             total_amount, paid_amount, remaining_amount, due_date, status, notes, created_at)
         VALUES (?, ?, ?, ?, ?, ?, ?, 0, ?, ?, ?, ?, NOW())"
    );
    $ids = [];
    foreach ($parts as $index => $part) {
        $sequence = $index + 1;
        $extra = $sequence === $count ? $unpaidBeforeExtinguishment - $extraAllocated : $baseExtra;
        $extraAllocated += $extra;
        $total = (float) ($payments[$sequence] ?? 0) + max(0, $extra);
        $status = $part['due_date'] < date('Y-m-d') ? 'overdue' : 'unpaid';
        $statement->execute([
            next_serial($pdo, 'installments', 'installment_code', 'INS'),
            $studentId,
            $reservationId,
            (int) $data['year']['id'],
            $part['title'],
            $sequence,
            $total,
            $total,
            $part['due_date'],
            $status,
            $isPreviousBalance
                ? 'رصيد واحد مرحل لطالب من السنوات السابقة.'
                : 'تم إنشاؤه من استيراد تقرير الأقساط المالي.',
        ]);
        $ids[$sequence] = (int) $pdo->lastInsertId();
    }
    return $ids;
}

function student_financial_import_save_row(PDO $pdo, array $data, array $options): array
{
    $ownsTransaction = !$pdo->inTransaction();
    if ($ownsTransaction) {
        $pdo->beginTransaction();
    }
    try {
        $studentId = (int) ($data['existing_student_id'] ?? 0);
        $studentReused = $studentId > 0;
        if ($studentReused) {
            $existingStudent = fetch_one(
                $pdo,
                "SELECT id, student_code FROM students WHERE id = ? AND deleted_at IS NULL FOR UPDATE",
                [$studentId]
            );
            if (!$existingStudent) {
                throw new RuntimeException('تعذر العثور على سجل الطالب المراد ربط السنة الدراسية الجديدة به.');
            }
            $studentCode = (string) $existingStudent['student_code'];
            if (in_array($data['sheet_kind'], ['current', 'completed'], true)) {
                $pdo->prepare(
                    "UPDATE students
                     SET school_id = ?, stage_id = ?, class_id = ?, academic_year_id = ?, status = 'reserved',
                         annual_fee = ?, payment_plan = 'custom', updated_at = NOW()
                     WHERE id = ?"
                )->execute([
                    (int) $data['school']['id'],
                    (int) $data['class']['stage_id'],
                    (int) $data['class']['id'],
                    (int) $data['year']['id'],
                    (float) $data['gross_fee'],
                    $studentId,
                ]);
            }
        } else {
            $studentCode = next_serial($pdo, 'students', 'student_code', 'STU');
            $pdo->prepare(
                "INSERT INTO students
                    (student_code, full_name, gender, guardian_name, guardian_phone, school_id, stage_id, class_id,
                     academic_year_id, status, notes, annual_fee, payment_plan, created_by, created_at)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, 'reserved', ?, ?, 'custom', ?, ?)"
            )->execute([
                $studentCode,
                $data['name'],
                ($data['school']['gender'] ?? 'boys') === 'girls' ? 'female' : 'male',
                'ولي أمر الطالب',
                $data['phone'],
                (int) $data['school']['id'],
                (int) $data['class']['stage_id'],
                (int) $data['class']['id'],
                (int) $data['year']['id'],
                'استيراد مالي من تقرير الأقساط - التصنيف: '
                    . (student_financial_import_category_labels()[$data['sheet_kind']] ?? $data['sheet_name'])
                    . ' - الورقة: ' . $data['sheet_name'],
                (float) $data['gross_fee'],
                (int) $data['receiver_id'],
                $data['reservation_date'] . ' 00:00:00',
            ]);
            $studentId = (int) $pdo->lastInsertId();
        }
        ensure_student_academic_record_for_year(
            $pdo,
            $studentId,
            (int) $data['year']['id'],
            (int) $data['school']['id'],
            (int) $data['class']['stage_id'],
            (int) $data['class']['id'],
            (int) $data['receiver_id']
        );

        $reservationCode = next_serial($pdo, 'seat_reservations', 'reservation_code', 'RSV');
        $firstPayment = 0.0;
        foreach ($data['installment_payments'] as $amount) {
            if ($amount > 0.001) {
                $firstPayment = (float) $amount;
                break;
            }
        }
        $pdo->prepare(
            "INSERT INTO seat_reservations
                (reservation_code, student_id, student_name, guardian_name, phone, requested_school_id,
                 requested_stage_id, requested_class_id, academic_year_id, reservation_date, deposit_amount,
                 status, notes, created_by, created_at)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 'confirmed', ?, ?, ?)"
        )->execute([
            $reservationCode,
            $studentId,
            $data['name'],
            'ولي أمر الطالب',
            $data['phone'],
            (int) $data['school']['id'],
            (int) $data['class']['stage_id'],
            (int) $data['class']['id'],
            (int) $data['year']['id'],
            $data['reservation_date'],
            $firstPayment,
            'حجز مستورد من تقرير الأقساط المالي - التصنيف: '
                . (student_financial_import_category_labels()[$data['sheet_kind']] ?? $data['sheet_name'])
                . '. رصيد المحفظة في المصدر: ' . iqd_number($data['wallet']),
            (int) $data['receiver_id'],
            $data['reservation_date'] . ' 00:00:00',
        ]);
        $reservationId = (int) $pdo->lastInsertId();

        if ($data['discount'] > 0.001) {
            $hasReservationLink = database_column_exists($pdo, 'discounts', 'seat_reservation_id');
            $statement = $pdo->prepare($hasReservationLink
                ? "INSERT INTO discounts
                    (student_id, installment_id, seat_reservation_id, amount, reason, approved_by, status, created_by, created_at)
                   VALUES (?, NULL, ?, ?, ?, ?, 'approved', ?, NOW())"
                : "INSERT INTO discounts
                    (student_id, installment_id, amount, reason, approved_by, status, created_by, created_at)
                   VALUES (?, NULL, ?, ?, ?, 'approved', ?, NOW())"
            );
            $values = [
                $studentId,
                (float) $data['discount'],
                'خصم مستورد مع حجز ' . $reservationCode,
                (int) $data['receiver_id'],
                (int) $data['receiver_id'],
            ];
            if ($hasReservationLink) {
                array_splice($values, 1, 0, [$reservationId]);
            }
            $statement->execute($values);
        }

        $installmentIds = student_financial_import_create_installments($pdo, $data, $studentId, $reservationId);
        $registrationVouchers = register_reservation_financial_effects($pdo, [
            'reservation_id' => $reservationId,
            'reservation_code' => $reservationCode,
            'student_id' => $studentId,
            'student_name' => $data['name'],
            'school_id' => (int) $data['school']['id'],
            'academic_year_id' => (int) $data['year']['id'],
            'gross_fee' => (float) $data['gross_fee'],
            'discount_amount' => (float) $data['discount'],
            'voucher_date' => (string) $options['posting_date'],
            'created_by' => (int) $data['receiver_id'],
        ]);

        $paymentIds = [];
        $paymentsToRegister = student_financial_import_payment_schedule($data);
        $importAllocations = [];
        foreach ($paymentsToRegister as $sequence => $amount) {
            if ($amount <= 0.001 || empty($installmentIds[$sequence])) {
                continue;
            }
            $importAllocations[(int) $installmentIds[$sequence]] = (float) $amount;
        }
        if ($importAllocations) {
            $paymentIds[] = create_payment_transaction($pdo, [
                'student_id' => $studentId,
                'seat_reservation_id' => $reservationId,
                'payer_name' => 'ولي أمر ' . $data['name'],
                'payer_relation' => 'ولي الأمر',
                'payment_method' => $options['payment_method'],
                'payment_status' => 'completed',
                'total_amount' => array_sum($importAllocations),
                'payment_date' => (string) $options['posting_date'],
                'reference_number' => '',
                'notes' => 'رصيد افتتاحي مجمع مستورد وموزع على الأقساط - حجز ' . $reservationCode,
                'received_by_user_id' => (int) $data['receiver_id'],
            ], $importAllocations, null, false, true);
        }
        if ($paymentIds) {
            $pdo->prepare(
                "UPDATE receipts SET receipt_type = 'reservation_deposit', updated_at = NOW() WHERE payment_id = ?"
            )->execute([(int) $paymentIds[0]]);
        }

        $settlementVoucherId = null;
        if ($data['extinguishment'] > 0.001) {
            if (academic_year_is_future($pdo, (int) $data['year']['id'])) {
                throw new RuntimeException('لا يمكن استيراد إطفاء على سنة دراسية لم تبدأ بعد.');
            }
            $settlementVoucherId = create_student_exemption_voucher($pdo, [
                'student_id' => $studentId,
                'student_name' => $data['name'],
                'school_id' => (int) $data['school']['id'],
                'academic_year_id' => (int) $data['year']['id'],
                'amount' => (float) $data['extinguishment'],
                'reason' => 'إطفاء مستورد من تقرير الأقساط',
                'voucher_date' => (string) $options['posting_date'],
                'created_by' => (int) $data['receiver_id'],
            ]);
            apply_student_settlement_effect($pdo, $settlementVoucherId, [
                'student_id' => $studentId,
                'kind' => 'full',
                'amount' => (float) $data['extinguishment'],
                'reason' => 'إطفاء مستورد من تقرير الأقساط',
                'created_by' => (int) $data['receiver_id'],
            ]);
        }

        $actualRemaining = (float) fetch_value(
            $pdo,
            "SELECT COALESCE(SUM(remaining_amount), 0) FROM installments
             WHERE student_id = ? AND academic_year_id = ? AND deleted_at IS NULL",
            [$studentId, (int) $data['year']['id']],
            0
        );
        if (abs($actualRemaining - (float) $data['reported_remaining']) > 1.0) {
            throw new RuntimeException('الرصيد الناتج بعد القيود لا يساوي المتبقي في ملف Excel.');
        }

        log_audit($pdo, 'import_student_financial_record', 'students', $studentId, null, [
            'source_sheet' => $data['sheet_name'],
            'source_category' => $data['sheet_kind'],
            'student_reused' => $studentReused,
            'student_code' => $studentCode,
            'reservation_id' => $reservationId,
            'reservation_code' => $reservationCode,
            'academic_year_id' => (int) $data['year']['id'],
            'gross_fee' => $data['gross_fee'],
            'reported_gross_fee' => $data['reported_gross_fee'],
            'discount' => $data['discount'],
            'negative_discount_adjustment' => $data['negative_discount_adjustment'],
            'extinguishment' => $data['extinguishment'],
            'received' => $data['received'],
            'source_installment_payments' => $data['installment_payments'],
            'remaining' => $actualRemaining,
            'payment_ids' => $paymentIds,
            'registration_vouchers' => $registrationVouchers,
            'settlement_voucher_id' => $settlementVoucherId,
        ]);
        if ($ownsTransaction) {
            $pdo->commit();
        }
        return [
            'student_id' => $studentId,
            'student_reused' => $studentReused,
            'received' => $data['received'],
            'remaining' => $actualRemaining,
        ];
    } catch (Throwable $exception) {
        if ($ownsTransaction && $pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $exception;
    }
}

function import_students_financial_workbook(PDO $pdo, array $sheets, array $options, bool $dryRun = false): array
{
    $indexes = student_financial_import_indexes($pdo);
    $categoryLabels = student_financial_import_category_labels();
    $categoryCounts = [];
    foreach ($categoryLabels as $key => $label) {
        $categoryCounts[$key] = [
            'label' => $label,
            'sheets' => [],
            'scanned' => 0,
            'ready' => 0,
            'imported' => 0,
            'skipped' => 0,
            'received_total' => 0.0,
            'remaining_total' => 0.0,
        ];
    }
    $result = [
        'scanned' => 0,
        'ready' => 0,
        'imported' => 0,
        'skipped' => 0,
        'excluded_sheets' => [],
        'errors' => [],
        'warnings' => [],
        'warning_count' => 0,
        'reused_students' => 0,
        'received_total' => 0.0,
        'remaining_total' => 0.0,
        'category_counts' => $categoryCounts,
    ];
    $seen = [];
    $importedStudentIds = [];
    $addWarning = static function (string $warning) use (&$result): void {
        $result['warning_count']++;
        if (count($result['warnings']) < 100) {
            $result['warnings'][] = $warning;
        }
    };

    $ownsTransaction = !$dryRun && !$pdo->inTransaction();
    if ($ownsTransaction) {
        $pdo->beginTransaction();
    }
    try {
        foreach ($sheets as $sheetName => $rows) {
            $sheetKind = student_financial_import_sheet_kind((string) $sheetName);
            if ($sheetKind === 'excluded') {
                $result['excluded_sheets'][] = (string) $sheetName;
                continue;
            }
            if (($sheetKind === 'previous' && (int) ($options['previous_academic_year_id'] ?? 0) <= 0)
                || ($sheetKind === 'future' && (int) ($options['future_academic_year_id'] ?? 0) <= 0)) {
                $label = $categoryLabels[$sheetKind] ?? (string) $sheetName;
                throw new RuntimeException('حدد السنة الدراسية الخاصة بشيت "' . $label . '" قبل الفحص.');
            }
            $result['category_counts'][$sheetKind]['sheets'][] = (string) $sheetName;
            try {
                $header = student_financial_import_header_map($rows);
            } catch (Throwable $exception) {
                throw new RuntimeException(
                    'تعذر قراءة ورقة "' . $sheetName . '": ' . safe_exception_message($exception),
                    0,
                    $exception
                );
            }

            foreach (array_slice($rows, $header['row_index'] + 1, null, true) as $rowIndex => $row) {
                $name = student_financial_import_value($row, $header['columns'], 'name');
                if ($name === '') {
                    continue;
                }
                $result['scanned']++;
                $result['category_counts'][$sheetKind]['scanned']++;
                $lineLabel = 'ورقة "' . $sheetName . '"، السطر ' . ($rowIndex + 1);
                try {
                    $data = student_financial_import_validate_row(
                        $pdo,
                        $row,
                        $header['columns'],
                        (string) $sheetName,
                        $sheetKind,
                        $options,
                        $indexes
                    );
                    $identityKey = student_financial_import_identity_key($data['name'], $data['phone']);
                    $key = $identityKey . '|' . (int) $data['year']['id'];
                    if (isset($seen[$key])) {
                        throw new RuntimeException('السجل مكرر داخل ملف Excel.');
                    }
                    $seen[$key] = true;
                    if (!empty($indexes['studentYearKeys'][$key])) {
                        throw new RuntimeException('الطالب موجود مسبقاً بنفس الاسم والهاتف والسنة الدراسية.');
                    }
                    $data['existing_student_id'] = (int) (
                        $importedStudentIds[$identityKey]
                        ?? $indexes['studentIdentityIds'][$identityKey]
                        ?? 0
                    );
                    if (!$data['employee_matched'] && $data['employee_name'] !== '') {
                        $addWarning($lineLabel . ': موظف القبول "' . $data['employee_name']
                            . '" غير موجود كمستخدم؛ استُخدم المستخدم الافتراضي.');
                    }
                    if ($data['phone_was_padded']) {
                        $addWarning($lineLabel
                            . ': أُعيد الصفر الأول تلقائياً لرقم الهاتف الذي خزنه Excel كرقم.');
                    }
                    if ($data['school_adjustment'] !== '') {
                        $addWarning($lineLabel . ': صُححت مطابقة المدرسة تلقائياً: '
                            . $data['school_adjustment'] . '.');
                    }
                    if ($data['negative_discount_adjustment'] > 0.001) {
                        $addWarning($lineLabel . ': قيمة الخصم سالبة في المصدر؛ عوملت الزيادة '
                            . iqd_number($data['negative_discount_adjustment'])
                            . ' كزيادة على القسط حتى يبقى القيد متوازناً ولا تنشأ مدفوعة زائدة.');
                    }
                    $result['ready']++;
                    $result['category_counts'][$sheetKind]['ready']++;
                    $result['received_total'] += (float) $data['received'];
                    $result['remaining_total'] += (float) $data['remaining'];
                    $result['category_counts'][$sheetKind]['received_total'] += (float) $data['received'];
                    $result['category_counts'][$sheetKind]['remaining_total'] += (float) $data['remaining'];
                    if (!$dryRun) {
                        $saved = student_financial_import_save_row($pdo, $data, $options);
                        $importedStudentIds[$identityKey] = (int) $saved['student_id'];
                        if (!empty($saved['student_reused'])) {
                            $result['reused_students']++;
                        }
                        $result['imported']++;
                        $result['category_counts'][$sheetKind]['imported']++;
                    }
                } catch (Throwable $exception) {
                    $result['skipped']++;
                    $result['category_counts'][$sheetKind]['skipped']++;
                    if (!$dryRun) {
                        throw new RuntimeException($lineLabel . ': ' . safe_exception_message($exception), 0, $exception);
                    }
                    if (count($result['errors']) < 100) {
                        $result['errors'][] = $lineLabel . ': ' . safe_exception_message($exception);
                    }
                }
            }
        }

        if ($ownsTransaction) {
            $pdo->commit();
        }
        if (!$dryRun && $result['imported'] > 0) {
            invalidate_financial_ui_cache();
        }
        return $result;
    } catch (Throwable $exception) {
        if ($ownsTransaction && $pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $exception;
    }
}
