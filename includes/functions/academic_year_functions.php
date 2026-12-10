<?php
declare(strict_types=1);

function academic_year_set_current(PDO $pdo, int $academicYearId, bool $recognizeDeferred = true): void
{
    $year = fetch_one(
        $pdo,
        "SELECT * FROM academic_years WHERE id = ? AND deleted_at IS NULL AND status = 'active'",
        [$academicYearId]
    );
    if (!$year) {
        throw new RuntimeException('السنة الدراسية المحددة غير موجودة أو غير نشطة.');
    }

    $ownsTransaction = !$pdo->inTransaction();
    if ($ownsTransaction) {
        $pdo->beginTransaction();
    }
    try {
        $pdo->prepare('UPDATE academic_years SET is_current = 0, updated_at = NOW() WHERE deleted_at IS NULL')->execute();
        $pdo->prepare('UPDATE academic_years SET is_current = 1, updated_at = NOW() WHERE id = ?')->execute([$academicYearId]);
        $pdo->prepare(
            "INSERT INTO system_settings (setting_key, setting_value, setting_type, group_name, is_public, created_at)
             VALUES ('current_academic_year_id', ?, 'number', 'academic', 1, NOW())
             ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value), updated_at = NOW()"
        )->execute([(string) $academicYearId]);

        /*
         * A completed financial closing opens the successor immediately, even
         * before its first school day. A year selected manually without a
         * closing remains deferred until its official start date.
         */
        student_receivables_account_id($academicYearId, $pdo);
        academic_year_deferred_revenue_account_id($academicYearId, $pdo);
        $openedByClosing = function_exists('academic_year_opened_by_financial_closure')
            && academic_year_opened_by_financial_closure($pdo, $academicYearId);
        if ($recognizeDeferred && (
            empty($year['start_date'])
            || strcmp((string) $year['start_date'], date('Y-m-d')) <= 0
            || $openedByClosing
        )) {
            recognize_started_academic_year_deferred_revenue(
                $pdo,
                $academicYearId,
                (int) ($_SESSION['user_id'] ?? 0),
                $openedByClosing
            );
        }
        if ($ownsTransaction) {
            $pdo->commit();
        }
    } catch (Throwable $exception) {
        if ($ownsTransaction && $pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $exception;
    }
}

/**
 * Creates an academic year or restores its soft-deleted record. The year name
 * is unique in the database, including deleted rows, so a normal INSERT would
 * otherwise fail when a previously removed year is reused.
 */
function academic_year_create_or_restore(
    PDO $pdo,
    string $name,
    string $startDate,
    string $endDate,
    string $status = 'active'
): array {
    $name = clean_string($name);
    $status = $status === 'inactive' ? 'inactive' : 'active';
    if ($name === '' || $startDate === '' || $endDate === '') {
        throw new RuntimeException('بيانات السنة الدراسية الجديدة غير مكتملة.');
    }

    $databaseStage = 'البحث عن السنة بالاسم';
    try {
        $existing = fetch_one(
            $pdo,
            'SELECT * FROM academic_years WHERE name = ? LIMIT 1 FOR UPDATE',
            [$name]
        );
        if ($existing) {
            $isDeleted = !empty($existing['deleted_at']);
            $sameDates = (string) $existing['start_date'] === $startDate
                && (string) $existing['end_date'] === $endDate;
            if (!$isDeleted && !$sameDates) {
                throw new RuntimeException(
                    'توجد سنة بالاسم نفسه لكن تواريخها مختلفة. عدّل السنة الموجودة أولاً.'
                );
            }

            $databaseStage = $isDeleted ? 'استعادة السنة المحذوفة منطقياً' : 'تفعيل السنة الموجودة';
            $pdo->prepare(
                "UPDATE academic_years
                 SET start_date = ?, end_date = ?, status = ?,
                     is_current = CASE WHEN deleted_at IS NULL THEN is_current ELSE 0 END,
                     deleted_at = NULL,
                     updated_at = NOW()
                 WHERE id = ?"
            )->execute([$startDate, $endDate, $status, (int) $existing['id']]);

            return fetch_one($pdo, 'SELECT * FROM academic_years WHERE id = ?', [(int) $existing['id']])
                ?: array_merge($existing, [
                    'start_date' => $startDate,
                    'end_date' => $endDate,
                    'status' => $status,
                    'deleted_at' => null,
                ]);
        }

        $databaseStage = 'إنشاء سجل السنة الجديدة';
        $pdo->prepare(
            "INSERT INTO academic_years (name, start_date, end_date, is_current, status, created_at)
             VALUES (?, ?, ?, 0, ?, NOW())"
        )->execute([$name, $startDate, $endDate, $status]);

        return fetch_one($pdo, 'SELECT * FROM academic_years WHERE id = ?', [(int) $pdo->lastInsertId()])
            ?: [
                'id' => (int) $pdo->lastInsertId(),
                'name' => $name,
                'start_date' => $startDate,
                'end_date' => $endDate,
                'is_current' => 0,
                'status' => $status,
                'deleted_at' => null,
            ];
    } catch (PDOException $exception) {
        throw new RuntimeException(
            'تعذر إعداد السنة الدراسية الجديدة أثناء "' . $databaseStage . '".',
            0,
            $exception
        );
    }
}

function ensure_student_academic_record(PDO $pdo, int $studentId): ?array
{
    $student = fetch_one(
        $pdo,
        "SELECT students.id, students.academic_year_id, students.class_id, students.status, students.created_by,
                classes.school_id, classes.stage_id
         FROM students
         INNER JOIN classes ON classes.id = students.class_id
         WHERE students.id = ? AND students.deleted_at IS NULL",
        [$studentId]
    );
    if (!$student) {
        return null;
    }

    $pdo->prepare(
        "INSERT IGNORE INTO student_academic_records
         (student_id, academic_year_id, school_id, stage_id, class_id, result, created_by, created_at)
         VALUES (?, ?, ?, ?, ?, ?, ?, NOW())"
    )->execute([
        $studentId,
        (int) $student['academic_year_id'],
        (int) $student['school_id'],
        (int) $student['stage_id'],
        (int) $student['class_id'],
        $student['status'] === 'graduated' ? 'graduated' : 'active',
        $student['created_by'] ?: null,
    ]);

    return fetch_one(
        $pdo,
        'SELECT * FROM student_academic_records WHERE student_id = ? AND academic_year_id = ? AND deleted_at IS NULL',
        [$studentId, (int) $student['academic_year_id']]
    );
}

/**
 * Stores the student's placement for a particular academic year without
 * changing the active placement on the students table. This is used for a
 * reservation made for an upcoming school year.
 */
function ensure_student_academic_record_for_year(
    PDO $pdo,
    int $studentId,
    int $academicYearId,
    int $schoolId,
    int $stageId,
    int $classId,
    ?int $createdBy = null
): void {
    if ($studentId <= 0 || $academicYearId <= 0 || !database_table_exists($pdo, 'student_academic_records')) {
        return;
    }

    $classPlacement = fetch_one(
        $pdo,
        "SELECT school_id, stage_id
         FROM classes
         WHERE id = ? AND deleted_at IS NULL",
        [$classId]
    );
    if (!$classPlacement) {
        throw new RuntimeException('تعذر حفظ السجل الأكاديمي لأن الصف المحدد غير موجود.');
    }
    $schoolId = (int) $classPlacement['school_id'];
    $stageId = (int) $classPlacement['stage_id'];

    $pdo->prepare(
        "INSERT INTO student_academic_records
         (student_id, academic_year_id, school_id, stage_id, class_id, result, created_by, created_at)
         VALUES (?, ?, ?, ?, ?, 'active', ?, NOW())
         ON DUPLICATE KEY UPDATE
            school_id = VALUES(school_id),
            stage_id = VALUES(stage_id),
            class_id = VALUES(class_id),
            deleted_at = NULL,
            updated_at = NOW()"
    )->execute([$studentId, $academicYearId, $schoolId, $stageId, $classId, $createdBy]);
}

function academic_record_result_label(?string $result): string
{
    return match ((string) $result) {
        'active' => 'بانتظار النتيجة',
        'passed' => 'ناجح',
        'failed' => 'راسب',
        'graduated' => 'متخرج',
        default => (string) $result ?: 'بانتظار النتيجة',
    };
}

function assert_student_promotion_scope(PDO $pdo, int $schoolId): void
{
    $visibleSchoolIds = cashbox_visible_school_ids($pdo, current_user($pdo));
    if ($visibleSchoolIds !== null && !in_array($schoolId, $visibleSchoolIds, true)) {
        throw new RuntimeException('لا تملك صلاحية إدارة طلاب هذه المدرسة.');
    }
}

function student_academic_financial_summary(PDO $pdo, int $studentId, int $academicYearId, float $annualFee = 0.0): array
{
    $summary = fetch_one(
        $pdo,
        "SELECT COUNT(*) AS installments_count,
                COALESCE(SUM(CASE WHEN status NOT IN ('void', 'full_exempt') THEN total_amount ELSE 0 END), 0) AS total_amount,
                COALESCE(SUM(CASE WHEN status NOT IN ('void', 'full_exempt') THEN paid_amount ELSE 0 END), 0) AS paid_amount,
                COALESCE(SUM(CASE WHEN status NOT IN ('void', 'full_exempt') THEN remaining_amount ELSE 0 END), 0) AS remaining_amount
         FROM installments
         WHERE student_id = ?
           AND academic_year_id = ?
           AND deleted_at IS NULL",
        [$studentId, $academicYearId]
    ) ?: [];

    $installmentsCount = (int) ($summary['installments_count'] ?? 0);
    $remainingAmount = max(0.0, (float) ($summary['remaining_amount'] ?? 0));
    $hasFinancialSetup = $annualFee <= 0.001 || $installmentsCount > 0;

    return [
        'installments_count' => $installmentsCount,
        'total_amount' => (float) ($summary['total_amount'] ?? 0),
        'paid_amount' => (float) ($summary['paid_amount'] ?? 0),
        'remaining_amount' => $remainingAmount,
        'has_financial_setup' => $hasFinancialSetup,
        'is_settled' => $hasFinancialSetup && $remainingAmount <= 0.001,
    ];
}

function set_student_academic_result(PDO $pdo, int $studentId, int $academicYearId, string $result): array
{
    if (!in_array($result, ['passed', 'failed'], true)) {
        throw new RuntimeException('اختر نتيجة أكاديمية صحيحة للطالب.');
    }

    $record = fetch_one(
        $pdo,
        "SELECT student_academic_records.*, students.academic_year_id AS current_academic_year_id,
                students.school_id AS current_school_id, students.full_name, students.student_code
         FROM student_academic_records
         INNER JOIN students ON students.id = student_academic_records.student_id
         WHERE student_academic_records.student_id = ?
           AND student_academic_records.academic_year_id = ?
           AND student_academic_records.deleted_at IS NULL
           AND students.deleted_at IS NULL
         LIMIT 1",
        [$studentId, $academicYearId]
    );
    if (!$record) {
        throw new RuntimeException('سجل الطالب للسنة الدراسية المحددة غير موجود.');
    }
    if ((int) $record['current_academic_year_id'] !== $academicYearId) {
        throw new RuntimeException('لا يمكن تعديل نتيجة سنة دراسية تم ترحيل الطالب منها.');
    }
    if (!empty($record['promoted_at']) || $record['result'] === 'graduated') {
        throw new RuntimeException('لا يمكن تعديل نتيجة طالب تم ترحيله أو تخريجه.');
    }

    assert_student_promotion_scope($pdo, (int) $record['current_school_id']);

    $oldRecord = $record;
    $pdo->prepare(
        "UPDATE student_academic_records
         SET result = ?, updated_at = NOW()
         WHERE id = ?"
    )->execute([$result, (int) $record['id']]);

    log_audit($pdo, 'set_academic_result', 'student_academic_records', (int) $record['id'], $oldRecord, [
        'student_id' => $studentId,
        'student_code' => $record['student_code'],
        'student_name' => $record['full_name'],
        'academic_year_id' => $academicYearId,
        'result' => $result,
    ]);

    $record['result'] = $result;
    return $record;
}

function promotion_target_class(PDO $pdo, array $student): ?array
{
    $sameSchoolClass = fetch_one(
        $pdo,
        "SELECT classes.*, schools.id AS school_id, education_stages.id AS stage_id
         FROM classes
         INNER JOIN schools ON schools.id = classes.school_id
         INNER JOIN education_stages ON education_stages.id = classes.stage_id
         WHERE classes.school_id = ?
           AND classes.stage_id = ?
           AND classes.sort_order > ?
           AND classes.deleted_at IS NULL AND classes.status = 'active'
           AND schools.deleted_at IS NULL AND schools.status = 'active'
           AND education_stages.deleted_at IS NULL AND education_stages.status = 'active'
         ORDER BY classes.sort_order ASC, classes.id ASC
         LIMIT 1",
        [(int) $student['school_id'], (int) $student['stage_id'], (int) $student['class_sort_order']]
    );
    if ($sameSchoolClass) {
        return $sameSchoolClass;
    }

    $nextLevel = match ((string) $student['level_type']) {
        'primary' => 'middle',
        'middle' => 'preparatory',
        default => null,
    };
    if ($nextLevel === null) {
        return null;
    }

    return fetch_one(
        $pdo,
        "SELECT classes.*, schools.id AS school_id, education_stages.id AS stage_id
         FROM schools
         INNER JOIN education_stages ON education_stages.school_id = schools.id
         INNER JOIN classes ON classes.school_id = schools.id AND classes.stage_id = education_stages.id
         WHERE schools.gender = ?
           AND schools.level_type = ?
           AND schools.deleted_at IS NULL AND schools.status = 'active'
           AND education_stages.deleted_at IS NULL AND education_stages.status = 'active'
           AND classes.deleted_at IS NULL AND classes.status = 'active'
         ORDER BY education_stages.sort_order ASC, classes.sort_order ASC, classes.id ASC
         LIMIT 1",
        [$student['gender'], $nextLevel]
    );
}

function promote_student_to_academic_year(PDO $pdo, int $studentId, int $targetAcademicYearId): array
{
    $student = fetch_one(
        $pdo,
        "SELECT students.*, schools.gender, schools.level_type, classes.sort_order AS class_sort_order
         FROM students
         INNER JOIN schools ON schools.id = students.school_id
         INNER JOIN classes ON classes.id = students.class_id
         WHERE students.id = ? AND students.deleted_at IS NULL",
        [$studentId]
    );
    if (!$student) {
        throw new RuntimeException('الطالب المطلوب غير موجود.');
    }
    assert_student_promotion_scope($pdo, (int) $student['school_id']);
    if ((int) $student['academic_year_id'] === $targetAcademicYearId) {
        throw new RuntimeException('الطالب موجود بالفعل في السنة الدراسية المحددة.');
    }

    $targetYear = fetch_one(
        $pdo,
        "SELECT * FROM academic_years WHERE id = ? AND deleted_at IS NULL AND status = 'active'",
        [$targetAcademicYearId]
    );
    if (!$targetYear) {
        throw new RuntimeException('اختر سنة دراسية نشطة للترحيل.');
    }

    $sourceYear = fetch_one($pdo, 'SELECT * FROM academic_years WHERE id = ? AND deleted_at IS NULL', [(int) $student['academic_year_id']]);
    if (!$sourceYear || strtotime((string) $targetYear['start_date']) <= strtotime((string) $sourceYear['start_date'])) {
        throw new RuntimeException('يجب أن تكون السنة الهدف لاحقة للسنة الدراسية الحالية للطالب.');
    }

    $sourceRecord = ensure_student_academic_record($pdo, $studentId);
    if (!$sourceRecord || $sourceRecord['result'] !== 'passed') {
        throw new RuntimeException('لا يمكن ترحيل الطالب قبل اعتماد نتيجة النجاح.');
    }

    $financialSummary = student_academic_financial_summary(
        $pdo,
        $studentId,
        (int) $student['academic_year_id'],
        (float) $student['annual_fee']
    );
    if (!$financialSummary['has_financial_setup']) {
        throw new RuntimeException('لا يمكن ترحيل الطالب لأن أقساط السنة السابقة غير منشأة.');
    }
    if (!$financialSummary['is_settled']) {
        throw new RuntimeException('لا يمكن ترحيل الطالب قبل تسوية ذمة السنة السابقة: ' . money_iqd($financialSummary['remaining_amount']));
    }

    $targetClass = promotion_target_class($pdo, $student);
    $oldStudent = $student;
    $pdo->beginTransaction();
    try {
        if ($targetClass === null) {
            $pdo->prepare(
                "UPDATE student_academic_records
                 SET result = 'graduated', updated_at = NOW()
                 WHERE id = ?"
            )->execute([(int) $sourceRecord['id']]);
            $pdo->prepare("UPDATE students SET status = 'graduated', updated_at = NOW() WHERE id = ?")->execute([$studentId]);
            log_audit($pdo, 'graduate_student', 'students', $studentId, $oldStudent, ['status' => 'graduated']);
            $pdo->commit();

            return ['graduated' => true, 'target_class' => null];
        }

        $existingTarget = fetch_value(
            $pdo,
            'SELECT COUNT(*) FROM student_academic_records WHERE student_id = ? AND academic_year_id = ? AND deleted_at IS NULL',
            [$studentId, $targetAcademicYearId],
            0
        );
        if ((int) $existingTarget > 0) {
            throw new RuntimeException('يوجد سجل سابق لهذا الطالب في السنة المختارة.');
        }

        $annualFee = normalize_amount($targetClass['annual_fee'] ?? 0);
        $installmentsCount = class_installments_count($pdo, (int) $targetClass['id']);
        if ($annualFee <= 0) {
            throw new RuntimeException('حدد القسط السنوي للصف الجديد قبل ترحيل الطالب.');
        }

        $pdo->prepare(
            "UPDATE student_academic_records
             SET result = 'passed', promoted_to_academic_year_id = ?, promoted_to_class_id = ?, promoted_at = NOW(), updated_at = NOW()
             WHERE id = ?"
        )->execute([$targetAcademicYearId, (int) $targetClass['id'], (int) $sourceRecord['id']]);
        $pdo->prepare(
            "INSERT INTO student_academic_records
             (student_id, academic_year_id, school_id, stage_id, class_id, result, created_by, created_at)
             VALUES (?, ?, ?, ?, ?, 'active', ?, NOW())"
        )->execute([
            $studentId,
            $targetAcademicYearId,
            (int) $targetClass['school_id'],
            (int) $targetClass['stage_id'],
            (int) $targetClass['id'],
            (int) ($_SESSION['user_id'] ?? 0) ?: null,
        ]);
        $pdo->prepare(
            "UPDATE students
             SET academic_year_id = ?, school_id = ?, stage_id = ?, class_id = ?, annual_fee = ?, payment_plan = ?, status = 'active', updated_at = NOW()
             WHERE id = ?"
        )->execute([
            $targetAcademicYearId,
            (int) $targetClass['school_id'],
            (int) $targetClass['stage_id'],
            (int) $targetClass['id'],
            $annualFee,
            payment_plan_from_count($installmentsCount),
            $studentId,
        ]);
        create_installments_for_student(
            $pdo,
            $studentId,
            $targetAcademicYearId,
            $annualFee,
            payment_plan_from_count($installmentsCount),
            $installmentsCount
        );
        log_audit($pdo, 'promote_student', 'students', $studentId, $oldStudent, [
            'academic_year_id' => $targetAcademicYearId,
            'school_id' => (int) $targetClass['school_id'],
            'stage_id' => (int) $targetClass['stage_id'],
            'class_id' => (int) $targetClass['id'],
        ]);
        $pdo->commit();

        return ['graduated' => false, 'target_class' => $targetClass];
    } catch (Throwable $exception) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $exception;
    }
}
