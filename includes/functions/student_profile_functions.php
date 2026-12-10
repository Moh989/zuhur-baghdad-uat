<?php
declare(strict_types=1);

// Keeps student profile pages compatible when application files are deployed
// incrementally and core/functions.php is still on an older revision.
if (!function_exists('student_grade_label')) {
    function student_grade_label(?string $className, ?string $stageName = null): string
    {
        $className = trim((string) $className);
        if ($className !== '') {
            return $className;
        }

        $stageName = trim((string) $stageName);
        return $stageName !== '' ? $stageName : '-';
    }
}

function student_profile_find(PDO $pdo, int $studentId): ?array
{
    if ($studentId <= 0) {
        return null;
    }

    return fetch_one(
        $pdo,
        "SELECT students.*, schools.name AS school_name, education_stages.name AS stage_name,
                classes.name AS class_name, academic_years.name AS academic_year
         FROM students
         INNER JOIN schools ON schools.id = students.school_id
         LEFT JOIN classes ON classes.id = students.class_id
         LEFT JOIN education_stages ON education_stages.id = COALESCE(classes.stage_id, students.stage_id)
         INNER JOIN academic_years ON academic_years.id = students.academic_year_id
         WHERE students.id = ?
           AND students.deleted_at IS NULL",
        [$studentId]
    );
}

function student_profile_academic_records(PDO $pdo, int $studentId): array
{
    return fetch_all(
        $pdo,
        "SELECT student_academic_records.*, academic_years.name AS academic_year,
                schools.name AS school_name, education_stages.name AS stage_name,
                classes.name AS class_name, target_year.name AS promoted_year,
                target_class.name AS promoted_class
         FROM student_academic_records
         INNER JOIN academic_years ON academic_years.id = student_academic_records.academic_year_id
         INNER JOIN schools ON schools.id = student_academic_records.school_id
         LEFT JOIN classes ON classes.id = student_academic_records.class_id
         LEFT JOIN education_stages ON education_stages.id = COALESCE(classes.stage_id, student_academic_records.stage_id)
         LEFT JOIN academic_years target_year ON target_year.id = student_academic_records.promoted_to_academic_year_id
         LEFT JOIN classes target_class ON target_class.id = student_academic_records.promoted_to_class_id
         WHERE student_academic_records.student_id = ?
           AND student_academic_records.deleted_at IS NULL
         ORDER BY academic_years.start_date DESC, student_academic_records.id DESC",
        [$studentId]
    );
}

function student_profile_financial_data(PDO $pdo, array $student): array
{
    $studentId = (int) $student['id'];
    $academicYearId = (int) $student['academic_year_id'];
    refresh_due_installment_statuses($pdo, $studentId);

    $installments = fetch_all(
        $pdo,
        "SELECT installments.*,
                COALESCE(discount_totals.total_discount, 0) AS discount_amount,
                COALESCE(exemption_totals.total_exemption, 0) AS exemption_amount,
                COALESCE(discount_totals.total_discount, 0) + COALESCE(exemption_totals.total_exemption, 0) AS waived_amount,
                installments.total_amount
                    + COALESCE(discount_totals.total_discount, 0)
                    + COALESCE(exemption_totals.total_exemption, 0) AS original_amount
         FROM installments
         LEFT JOIN (
            SELECT installment_id, SUM(amount) AS total_discount
            FROM discounts
            WHERE deleted_at IS NULL AND status = 'approved'
            GROUP BY installment_id
         ) discount_totals ON discount_totals.installment_id = installments.id
         LEFT JOIN (
            SELECT installment_id, SUM(amount) AS total_exemption
            FROM exemptions
            WHERE deleted_at IS NULL AND status = 'approved'
            GROUP BY installment_id
         ) exemption_totals ON exemption_totals.installment_id = installments.id
         WHERE installments.student_id = ?
           AND installments.academic_year_id = ?
           AND installments.deleted_at IS NULL
         ORDER BY installments.due_date, installments.sequence_number, installments.id",
        [$studentId, $academicYearId]
    );

    $totalFees = array_sum(array_map(static fn(array $row): float => (float) $row['total_amount'], $installments));
    $paidAmount = array_sum(array_map(static fn(array $row): float => (float) $row['paid_amount'], $installments));
    $waivedAmount = array_sum(array_map(static fn(array $row): float => (float) $row['waived_amount'], $installments));
    $remainingAmount = array_sum(array_map(static fn(array $row): float => (float) $row['remaining_amount'], $installments));

    $payments = fetch_all(
        $pdo,
        "SELECT payments.*, receipts.receipt_number, users.name AS receiver
         FROM payments
         LEFT JOIN receipts ON receipts.id = payments.receipt_id
         LEFT JOIN users ON users.id = payments.received_by_user_id
         WHERE payments.student_id = ?
           AND payments.deleted_at IS NULL
           AND (
                EXISTS (
                    SELECT 1
                    FROM payment_allocations
                    INNER JOIN installments allocation_installment
                        ON allocation_installment.id = payment_allocations.installment_id
                    WHERE payment_allocations.payment_id = payments.id
                      AND payment_allocations.deleted_at IS NULL
                      AND allocation_installment.deleted_at IS NULL
                      AND allocation_installment.academic_year_id = ?
                )
                OR NOT EXISTS (
                    SELECT 1 FROM payment_allocations
                    WHERE payment_allocations.payment_id = payments.id
                      AND payment_allocations.deleted_at IS NULL
                )
           )
         ORDER BY payments.payment_date DESC, payments.created_at DESC, payments.id DESC",
        [$studentId, $academicYearId]
    );

    return [
        'summary' => [
            'student_account' => (float) ($student['annual_fee'] ?? 0),
            'total_fees' => $totalFees,
            'paid_amount' => $paidAmount,
            'waived_amount' => $waivedAmount,
            'remaining_amount' => $remainingAmount,
            'installments_count' => count($installments),
        ],
        'installments' => $installments,
        'payments' => $payments,
    ];
}
