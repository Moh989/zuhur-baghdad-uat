<?php
declare(strict_types=1);

function operational_reset_table_count(PDO $pdo, string $table): int
{
    if (!database_table_exists($pdo, $table)) {
        return 0;
    }

    return (int) fetch_value($pdo, 'SELECT COUNT(*) FROM `' . $table . '`', [], 0);
}

function operational_reset_delete_table(PDO $pdo, string $table): int
{
    if (!database_table_exists($pdo, $table)) {
        return 0;
    }

    return (int) $pdo->exec('DELETE FROM `' . $table . '`');
}

function operational_reset_restore_academic_years(PDO $pdo): array
{
    $definitions = [
        ['name' => '2024-2025', 'start_date' => '2024-09-01', 'end_date' => '2025-05-31', 'is_current' => 0],
        ['name' => '2025-2026', 'start_date' => '2025-09-01', 'end_date' => '2026-05-31', 'is_current' => 1],
        ['name' => '2026-2027', 'start_date' => '2026-09-01', 'end_date' => '2027-05-31', 'is_current' => 0],
    ];

    $pdo->exec('UPDATE academic_years SET is_current = 0, updated_at = NOW()');
    $findYear = $pdo->prepare('SELECT id FROM academic_years WHERE name = ? LIMIT 1 FOR UPDATE');
    $insertYear = $pdo->prepare(
        "INSERT INTO academic_years
            (name, start_date, end_date, is_current, status, created_at)
         VALUES (?, ?, ?, ?, 'active', NOW())"
    );
    $updateYear = $pdo->prepare(
        "UPDATE academic_years
         SET start_date = ?, end_date = ?, is_current = ?, status = 'active',
             deleted_at = NULL, updated_at = NOW()
         WHERE id = ?"
    );

    $restored = [];
    $currentYearId = 0;
    foreach ($definitions as $definition) {
        $findYear->execute([$definition['name']]);
        $yearId = (int) $findYear->fetchColumn();
        if ($yearId > 0) {
            $updateYear->execute([
                $definition['start_date'],
                $definition['end_date'],
                $definition['is_current'],
                $yearId,
            ]);
        } else {
            $insertYear->execute([
                $definition['name'],
                $definition['start_date'],
                $definition['end_date'],
                $definition['is_current'],
            ]);
            $yearId = (int) $pdo->lastInsertId();
        }
        if ((int) $definition['is_current'] === 1) {
            $currentYearId = $yearId;
        }
        $restored[] = array_merge(['id' => $yearId], $definition);
    }

    if ($currentYearId <= 0) {
        throw new RuntimeException('تعذر تحديد السنة الدراسية الأساسية بعد التصفير.');
    }

    $pdo->prepare(
        "UPDATE academic_years
         SET is_current = 0, status = 'inactive', updated_at = NOW()
         WHERE deleted_at IS NULL
           AND name NOT IN ('2024-2025', '2025-2026', '2026-2027')"
    )->execute();

    $saveSetting = $pdo->prepare(
        "INSERT INTO system_settings
            (setting_key, setting_value, setting_type, group_name, is_public, created_at)
         VALUES (?, ?, ?, ?, ?, NOW())
         ON DUPLICATE KEY UPDATE
            setting_value = VALUES(setting_value),
            setting_type = VALUES(setting_type),
            group_name = VALUES(group_name),
            is_public = VALUES(is_public),
            deleted_at = NULL,
            updated_at = NOW()"
    );
    $saveSetting->execute(['current_academic_year_id', (string) $currentYearId, 'number', 'academic', 1]);
    $saveSetting->execute(['financial_year_start_date', '2025-09-01', 'text', 'finance', 0]);
    $saveSetting->execute(['financial_year_end_date', '2026-08-31', 'text', 'finance', 0]);

    return [
        'academic_years' => $restored,
        'current_year_id' => $currentYearId,
        'current_year_name' => '2025-2026',
    ];
}

/**
 * Removes operational data and closing history while preserving the accounting
 * catalog, school structure, users, permissions and academic-year records.
 * Trial years remain stored but inactive; the three base years are restored and
 * 2025-2026 becomes the open current year.
 * A complete backup is mandatory and is created before the transaction starts.
 */
function reset_students_and_cashboxes(PDO $pdo, array $developer, string $reason): array
{
    if (!is_developer_account($developer)) {
        throw new RuntimeException('هذه العملية متاحة لحساب المطور فقط.');
    }

    $reason = clean_string($reason);
    if ($reason === '') {
        throw new RuntimeException('سبب التصفير مطلوب.');
    }

    $preservedBefore = [
        'users' => operational_reset_table_count($pdo, 'users'),
        'roles' => operational_reset_table_count($pdo, 'roles'),
        'permissions' => operational_reset_table_count($pdo, 'permissions'),
        'role_permissions' => operational_reset_table_count($pdo, 'role_permissions'),
        'user_permissions' => operational_reset_table_count($pdo, 'user_permissions'),
        'user_school_assignments' => operational_reset_table_count($pdo, 'user_school_assignments'),
        'schools' => operational_reset_table_count($pdo, 'schools'),
        'education_stages' => operational_reset_table_count($pdo, 'education_stages'),
        'classes' => operational_reset_table_count($pdo, 'classes'),
        'account_types' => operational_reset_table_count($pdo, 'account_types'),
        'accounts' => operational_reset_table_count($pdo, 'accounts'),
        'academic_years' => operational_reset_table_count($pdo, 'academic_years'),
        'user_cashboxes' => operational_reset_table_count($pdo, 'user_cashboxes'),
        'system_settings' => operational_reset_table_count($pdo, 'system_settings'),
        'employees' => operational_reset_table_count($pdo, 'employees'),
        'attendance_devices' => operational_reset_table_count($pdo, 'attendance_devices'),
    ];
    $before = [
        'students' => operational_reset_table_count($pdo, 'students'),
        'academic_records' => operational_reset_table_count($pdo, 'student_academic_records'),
        'reservations' => operational_reset_table_count($pdo, 'seat_reservations'),
        'installments' => operational_reset_table_count($pdo, 'installments'),
        'payments' => operational_reset_table_count($pdo, 'payments'),
        'receipts' => operational_reset_table_count($pdo, 'receipts'),
        'vouchers' => operational_reset_table_count($pdo, 'vouchers'),
        'financial_movements' => operational_reset_table_count($pdo, 'financial_movements'),
        'cashbox_movements' => operational_reset_table_count($pdo, 'school_cashbox_movements'),
        'financial_year_closures' => operational_reset_table_count($pdo, 'financial_year_closures'),
    ];

    $stage = 'إنشاء النسخة الاحتياطية الكاملة';
    try {
        $backupPath = developer_create_full_backup($pdo);
        if (!is_file($backupPath) || filesize($backupPath) <= 0) {
            throw new RuntimeException('تعذر التحقق من ملف النسخة الاحتياطية.');
        }
    } catch (Throwable $exception) {
        throw new RuntimeException(
            'توقف التصفير عند مرحلة "' . $stage . '": ' . (
                $exception instanceof PDOException
                    ? $exception->getMessage()
                    : ($exception->getMessage() ?: 'تعذر إنشاء النسخة الاحتياطية.')
            ),
            0,
            $exception
        );
    }
    // Creating the backup updates its timestamp/file settings by design.
    $preservedBefore['system_settings'] = operational_reset_table_count($pdo, 'system_settings');

    $deleted = [];
    $stage = 'تعطيل فحص العلاقات مؤقتاً';
    try {
        $pdo->exec('SET FOREIGN_KEY_CHECKS = 0');
        $stage = 'بدء معاملة التصفير';
        $pdo->beginTransaction();

        $stage = 'حذف مرفقات البيانات التشغيلية';
        if (database_table_exists($pdo, 'attachments')) {
            $attachmentStatement = $pdo->prepare(
                "DELETE FROM attachments
                 WHERE owner_type IN ('student','students','payment','payments','receipt','receipts',
                                      'voucher','vouchers','installment','installments',
                                      'seat_reservation','seat_reservations','reservation')"
            );
            $attachmentStatement->execute();
            $deleted['attachments'] = $attachmentStatement->rowCount();
        }

        $stage = 'تصفير الإشعارات وحركات الصناديق';
        $deleted['notifications'] = operational_reset_delete_table($pdo, 'notifications');
        $deleted['cashbox_movements'] = operational_reset_delete_table($pdo, 'school_cashbox_movements');
        $stage = 'تصفير الحركات والإقفالات المالية';
        $deleted['financial_movements'] = operational_reset_delete_table($pdo, 'financial_movements');
        $deleted['financial_year_closures'] = operational_reset_delete_table($pdo, 'financial_year_closures');
        $stage = 'تصفير السندات والوصولات والمدفوعات';
        $deleted['voucher_entries'] = operational_reset_delete_table($pdo, 'voucher_entries');
        $deleted['payment_allocations'] = operational_reset_delete_table($pdo, 'payment_allocations');
        $deleted['receipts'] = operational_reset_delete_table($pdo, 'receipts');
        $deleted['discounts'] = operational_reset_delete_table($pdo, 'discounts');
        $deleted['exemptions'] = operational_reset_delete_table($pdo, 'exemptions');
        $deleted['installments'] = operational_reset_delete_table($pdo, 'installments');
        $deleted['reservations'] = operational_reset_delete_table($pdo, 'seat_reservations');
        $deleted['vouchers'] = operational_reset_delete_table($pdo, 'vouchers');
        $deleted['payments'] = operational_reset_delete_table($pdo, 'payments');
        $deleted['academic_records'] = operational_reset_delete_table($pdo, 'student_academic_records');
        $deleted['students'] = operational_reset_delete_table($pdo, 'students');

        $stage = 'تنظيف مؤشرات المعالجة المالية القديمة';
        if (database_table_exists($pdo, 'system_settings')) {
            $pdo->exec(
                "DELETE FROM system_settings
                 WHERE setting_key LIKE 'deferred_revenue_opened_y%'
                    OR setting_key LIKE 'future_reservation_accounting_repaired_%'
                    OR setting_key LIKE 'academic_year_recognition_%'"
            );
        }
        $stage = 'إعادة ضبط السنوات الدراسية والفترة المالية';
        $restoredCore = operational_reset_restore_academic_years($pdo);

        $stage = 'تصفير سجل التدقيق';
        if (database_table_exists($pdo, 'audit_logs')) {
            $deleted['audit_logs'] = operational_reset_delete_table($pdo, 'audit_logs');
        }

        $stage = 'حفظ مؤشرات اكتمال التصفير';
        $setting = $pdo->prepare(
            "INSERT INTO system_settings (setting_key, setting_value, setting_type, group_name, created_at)
             VALUES (?, ?, 'text', 'system', NOW())
             ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value), deleted_at = NULL, updated_at = NOW()"
        );
        $resetAt = date('Y-m-d H:i:s');
        $setting->execute(['operational_data_last_reset_at', $resetAt]);
        $setting->execute(['students_reset_once_v1', '1']);
        $setting->execute(['school_cashboxes_backfilled_v1', '1']);
        $setting->execute(['school_cashboxes_pos_backfilled_v1', '1']);

        $stage = 'التحقق من تصفير الجداول التشغيلية';
        foreach (array_keys($before) as $tableKey) {
            $table = match ($tableKey) {
                'academic_records' => 'student_academic_records',
                'reservations' => 'seat_reservations',
                'cashbox_movements' => 'school_cashbox_movements',
                'financial_year_closures' => 'financial_year_closures',
                default => $tableKey,
            };
            if (operational_reset_table_count($pdo, $table) !== 0) {
                throw new RuntimeException('لم يكتمل تصفير جدول ' . $table . '.');
            }
        }

        $stage = 'التحقق من السنة الحالية المفتوحة';
        $restoredYears = fetch_all(
            $pdo,
            "SELECT name, start_date, end_date, is_current
             FROM academic_years
             WHERE deleted_at IS NULL
               AND name IN ('2024-2025', '2025-2026', '2026-2027')
             ORDER BY start_date"
        );
        if (array_column($restoredYears, 'name') !== ['2024-2025', '2025-2026', '2026-2027']
            || array_sum(array_map(static fn(array $year): int => (int) $year['is_current'], $restoredYears)) !== 1
            || (string) ($restoredYears[1]['is_current'] ?? '0') !== '1') {
            throw new RuntimeException('لم تكتمل إعادة السنوات الدراسية الأساسية بعد التصفير.');
        }
        if ((int) fetch_value(
            $pdo,
            "SELECT COUNT(*)
             FROM academic_years
             WHERE deleted_at IS NULL
               AND name NOT IN ('2024-2025', '2025-2026', '2026-2027')
               AND (is_current = 1 OR status = 'active')",
            [],
            0
        ) !== 0) {
            throw new RuntimeException('لم يتم تعطيل السنوات الدراسية التجريبية الزائدة.');
        }
        if ((int) fetch_value(
            $pdo,
            'SELECT COUNT(*) FROM financial_year_closures',
            [],
            0
        ) !== 0) {
            throw new RuntimeException('لم يتم تصفير سجل الإقفالات المالية.');
        }

        $stage = 'التحقق من سلامة المستخدمين والصلاحيات والثوابت';
        foreach ($preservedBefore as $table => $count) {
            $currentCount = operational_reset_table_count($pdo, $table);
            $mayGrowWhenRepairingCore = $table === 'academic_years';
            if (($table === 'system_settings' && $currentCount <= 0)
                || ($mayGrowWhenRepairingCore && $currentCount < $count)
                || ($table !== 'system_settings' && !$mayGrowWhenRepairingCore && $currentCount !== $count)) {
                throw new RuntimeException('تغير جدول محفوظ أثناء التصفير: ' . $table . '.');
            }
        }

        $stage = 'تسجيل عملية التصفير في سجل التدقيق';
        log_audit($pdo, 'reset_students_and_cashboxes', 'system', null, $before, [
            'deleted' => $deleted,
            'reason' => $reason,
            'backup' => basename($backupPath),
            'reset_by' => (int) ($developer['id'] ?? 0),
            'reset_at' => $resetAt,
            'preserved' => array_keys($preservedBefore),
            'restored_core' => $restoredCore,
        ]);
        $stage = 'اعتماد عملية التصفير';
        $pdo->commit();
    } catch (Throwable $exception) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        $detail = $exception instanceof PDOException
            ? $exception->getMessage()
            : ($exception->getMessage() ?: 'حدث خطأ غير معروف.');
        throw new RuntimeException(
            'توقف التصفير عند مرحلة "' . $stage . '": ' . $detail
            . ' لم يتم حفظ أي جزء من التصفير.',
            0,
            $exception
        );
    } finally {
        try {
            $pdo->exec('SET FOREIGN_KEY_CHECKS = 1');
        } catch (Throwable $foreignKeyException) {
            error_log('[operational-reset-foreign-keys] ' . $foreignKeyException->getMessage());
        }
    }

    return [
        'before' => $before,
        'deleted' => $deleted,
        'preserved' => $preservedBefore,
        'restored_core' => $restoredCore,
        'backup' => basename($backupPath),
    ];
}
