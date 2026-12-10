<?php
declare(strict_types=1);

function students_reset_is_completed(PDO $pdo): bool
{
    if (!database_table_exists($pdo, 'system_settings')) {
        return false;
    }

    return fetch_value(
        $pdo,
        "SELECT setting_value FROM system_settings
         WHERE setting_key = 'students_reset_once_v1' AND deleted_at IS NULL
         LIMIT 1",
        [],
        ''
    ) === '1';
}

function students_reset_can_execute(?array $user): bool
{
    if (!$user) {
        return false;
    }

    return is_system_administrator($user);
}

/**
 * Archives every current student and their student-related records once, preserving audit history.
 */
function reset_students_once(PDO $pdo, int $userId, string $reason): array
{
    if (students_reset_is_completed($pdo)) {
        throw new RuntimeException('تم تنفيذ تصفير الطلاب سابقاً ولا يمكن تكراره.');
    }

    $reason = clean_string($reason);
    if ($reason === '') {
        throw new RuntimeException('سبب تصفير الطلاب مطلوب.');
    }

    $before = [
        'students' => (int) fetch_value($pdo, "SELECT COUNT(*) FROM students WHERE deleted_at IS NULL", [], 0),
        'installments' => (int) fetch_value($pdo, "SELECT COUNT(*) FROM installments WHERE deleted_at IS NULL", [], 0),
        'payments' => (int) fetch_value($pdo, "SELECT COUNT(*) FROM payments WHERE deleted_at IS NULL", [], 0),
        'receipts' => (int) fetch_value($pdo, "SELECT COUNT(*) FROM receipts WHERE deleted_at IS NULL", [], 0),
        'vouchers' => (int) fetch_value($pdo, "SELECT COUNT(*) FROM vouchers WHERE deleted_at IS NULL AND student_id IS NOT NULL", [], 0),
        'reservations' => (int) fetch_value($pdo, "SELECT COUNT(*) FROM seat_reservations WHERE deleted_at IS NULL", [], 0),
        'cashbox_movements' => school_cashbox_table_ready($pdo)
            ? (int) fetch_value($pdo, "SELECT COUNT(*) FROM school_cashbox_movements WHERE deleted_at IS NULL", [], 0)
            : 0,
    ];

    $pdo->beginTransaction();
    try {
        // Archive dependent records before their students, keeping every financial record recoverable.
        $pdo->exec(
            "UPDATE payment_allocations
             INNER JOIN payments ON payments.id = payment_allocations.payment_id
             INNER JOIN students ON students.id = payments.student_id
             SET payment_allocations.deleted_at = NOW(), payment_allocations.updated_at = NOW()
             WHERE payment_allocations.deleted_at IS NULL AND students.deleted_at IS NULL"
        );
        $pdo->exec(
            "UPDATE receipts
             INNER JOIN students ON students.id = receipts.student_id
             SET receipts.deleted_at = NOW(), receipts.status = 'void', receipts.updated_at = NOW()
             WHERE receipts.deleted_at IS NULL AND students.deleted_at IS NULL"
        );
        $pdo->exec(
            "UPDATE discounts
             INNER JOIN students ON students.id = discounts.student_id
             SET discounts.deleted_at = NOW(), discounts.updated_at = NOW()
             WHERE discounts.deleted_at IS NULL AND students.deleted_at IS NULL"
        );
        $pdo->exec(
            "UPDATE exemptions
             INNER JOIN students ON students.id = exemptions.student_id
             SET exemptions.deleted_at = NOW(), exemptions.updated_at = NOW()
             WHERE exemptions.deleted_at IS NULL AND students.deleted_at IS NULL"
        );
        $pdo->exec(
            "UPDATE voucher_entries
             INNER JOIN vouchers ON vouchers.id = voucher_entries.voucher_id
             LEFT JOIN students ON students.id = vouchers.student_id
             LEFT JOIN payments ON payments.id = vouchers.payment_id
             LEFT JOIN students AS payment_students ON payment_students.id = payments.student_id
             SET voucher_entries.deleted_at = NOW(), voucher_entries.updated_at = NOW()
             WHERE voucher_entries.deleted_at IS NULL
               AND (
                    (students.id IS NOT NULL AND students.deleted_at IS NULL)
                    OR (payment_students.id IS NOT NULL AND payment_students.deleted_at IS NULL)
               )"
        );
        $pdo->exec(
            "UPDATE financial_movements
             LEFT JOIN students ON students.id = financial_movements.student_id
             LEFT JOIN payments ON financial_movements.reference_type = 'payments'
                AND payments.id = financial_movements.reference_id
             LEFT JOIN vouchers ON financial_movements.reference_type = 'vouchers'
                AND vouchers.id = financial_movements.reference_id
             LEFT JOIN students AS payment_students ON payment_students.id = payments.student_id
             LEFT JOIN students AS voucher_students ON voucher_students.id = vouchers.student_id
             SET financial_movements.deleted_at = NOW(), financial_movements.updated_at = NOW()
             WHERE financial_movements.deleted_at IS NULL
               AND (
                    (students.id IS NOT NULL AND students.deleted_at IS NULL)
                    OR (payment_students.id IS NOT NULL AND payment_students.deleted_at IS NULL)
                    OR (voucher_students.id IS NOT NULL AND voucher_students.deleted_at IS NULL)
               )"
        );
        $pdo->exec(
            "UPDATE vouchers
             LEFT JOIN students ON students.id = vouchers.student_id
             LEFT JOIN payments ON payments.id = vouchers.payment_id
             LEFT JOIN students AS payment_students ON payment_students.id = payments.student_id
             SET vouchers.deleted_at = NOW(), vouchers.status = 'void', vouchers.updated_at = NOW()
             WHERE vouchers.deleted_at IS NULL
               AND (
                    (students.id IS NOT NULL AND students.deleted_at IS NULL)
                    OR (payment_students.id IS NOT NULL AND payment_students.deleted_at IS NULL)
               )"
        );
        $pdo->exec(
            "UPDATE payments
             INNER JOIN students ON students.id = payments.student_id
             SET payments.deleted_at = NOW(), payments.payment_status = 'cancelled', payments.status = 'void',
                 payments.cancelled_by = " . (int) $userId . ", payments.cancelled_at = NOW(),
                 payments.cancellation_reason = 'تصفير بيانات الطلاب لبدء العمل الفعلي', payments.updated_at = NOW()
             WHERE payments.deleted_at IS NULL AND students.deleted_at IS NULL"
        );
        $pdo->exec(
            "UPDATE installments
             INNER JOIN students ON students.id = installments.student_id
             SET installments.deleted_at = NOW(), installments.status = 'void', installments.updated_at = NOW()
             WHERE installments.deleted_at IS NULL AND students.deleted_at IS NULL"
        );
        $pdo->exec(
            "UPDATE seat_reservations
             SET deleted_at = NOW(), updated_at = NOW()
             WHERE deleted_at IS NULL"
        );
        $pdo->exec(
            "UPDATE notifications
             SET deleted_at = NOW(), updated_at = NOW()
             WHERE deleted_at IS NULL AND related_type IN ('students', 'student', 'installments', 'payments')"
        );
        if (school_cashbox_table_ready($pdo)) {
            $pdo->exec(
                "UPDATE school_cashbox_movements
                 SET deleted_at = NOW(), updated_at = NOW()
                 WHERE deleted_at IS NULL"
            );
        }
        $pdo->exec(
            "UPDATE students
             SET deleted_at = NOW(), updated_at = NOW()
             WHERE deleted_at IS NULL"
        );

        $setting = $pdo->prepare(
            "INSERT INTO system_settings (setting_key, setting_value, setting_type, group_name, created_at)
             VALUES (?, ?, 'boolean', 'system', NOW())
             ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value), deleted_at = NULL, updated_at = NOW()"
        );
        $setting->execute(['students_reset_once_v1', '1']);
        $setting->execute(['school_cashboxes_backfilled_v1', '1']);
        $setting->execute(['school_cashboxes_pos_backfilled_v1', '1']);

        log_audit($pdo, 'reset_students_once', 'students', null, $before, [
            'reason' => $reason,
            'reset_by' => $userId,
            'reset_at' => date('Y-m-d H:i:s'),
            'message' => 'بدء العمل الفعلي عبر استيراد Excel',
        ]);
        $pdo->commit();

        return $before;
    } catch (Throwable $exception) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $exception;
    }
}
