<?php
declare(strict_types=1);

function factory_reset_is_completed(PDO $pdo): bool
{
    return database_table_exists($pdo, 'system_settings')
        && fetch_value(
            $pdo,
            "SELECT setting_value FROM system_settings
             WHERE setting_key = 'factory_reset_once_v1' AND deleted_at IS NULL
             LIMIT 1",
            [],
            ''
        ) === '1';
}

function factory_reset_can_execute(?array $user): bool
{
    return students_reset_can_execute($user);
}

function factory_reset_table_count(PDO $pdo, string $table): int
{
    if (!database_table_exists($pdo, $table)) {
        return 0;
    }

    return (int) fetch_value($pdo, 'SELECT COUNT(*) FROM `' . $table . '`', [], 0);
}

function factory_reset_clear_uploads(): int
{
    $removed = 0;
    foreach ([BASE_PATH . '/uploads/students', BASE_PATH . '/uploads/attachments'] as $directory) {
        if (!is_dir($directory)) {
            continue;
        }

        $iterator = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($directory, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST
        );
        foreach ($iterator as $item) {
            if (!$item->isFile() || $item->getFilename() === '.htaccess') {
                continue;
            }
            if (@unlink($item->getPathname())) {
                $removed++;
            }
        }
    }

    return $removed;
}

/**
 * Performs one explicitly-confirmed clean start while preserving the current administrator and RBAC catalog.
 */
function factory_reset_system_once(PDO $pdo, array $administrator, string $reason): array
{
    if (factory_reset_is_completed($pdo)) {
        throw new RuntimeException('تم تنفيذ إعادة التهيئة النهائية سابقاً ولا يمكن تكرارها.');
    }

    $administratorId = (int) ($administrator['id'] ?? 0);
    if ($administratorId <= 0 || !factory_reset_can_execute($administrator)) {
        throw new RuntimeException('لا تملك صلاحية تنفيذ إعادة التهيئة النهائية.');
    }

    $reason = clean_string($reason);
    if ($reason === '') {
        throw new RuntimeException('سبب إعادة التهيئة مطلوب.');
    }

    $superAdminRoleId = (int) fetch_value(
        $pdo,
        "SELECT id FROM roles WHERE slug = 'super_admin' AND deleted_at IS NULL LIMIT 1",
        [],
        0
    );
    if ($superAdminRoleId <= 0) {
        throw new RuntimeException('دور مدير النظام غير موجود، ولا يمكن متابعة إعادة التهيئة.');
    }

    $counts = [
        'users_removed' => database_table_exists($pdo, 'users')
            ? (int) fetch_value($pdo, 'SELECT COUNT(*) FROM users WHERE id <> ?', [$administratorId], 0)
            : 0,
        'students_removed' => factory_reset_table_count($pdo, 'students'),
        'financial_movements_removed' => factory_reset_table_count($pdo, 'financial_movements'),
        'audit_logs_removed' => factory_reset_table_count($pdo, 'audit_logs'),
    ];

    $pdo->exec('SET FOREIGN_KEY_CHECKS = 0');
    try {
        $pdo->beginTransaction();

        // Keep only the RBAC catalog and the administrator executing this irreversible clean start.
        foreach ([
            'school_cashbox_movements',
            'financial_movements',
            'financial_year_closures',
            'voucher_entries',
            'receipts',
            'payment_allocations',
            'payments',
            'discounts',
            'exemptions',
            'installments',
            'seat_reservations',
            'vouchers',
            'attachments',
            'notifications',
            'audit_logs',
            'user_school_assignments',
            'user_permissions',
            'student_academic_records',
            'students',
            'classes',
            'education_stages',
            'schools',
            'academic_years',
            'accounts',
            'account_types',
            'system_settings',
        ] as $table) {
            if (database_table_exists($pdo, $table)) {
                $pdo->exec('DELETE FROM `' . $table . '`');
            }
        }

        $pdo->prepare('DELETE FROM users WHERE id <> ?')->execute([$administratorId]);
        $pdo->prepare(
            "UPDATE users
             SET role_id = ?, assigned_school_id = NULL, status = 'active', deleted_at = NULL, updated_at = NOW()
             WHERE id = ?"
        )->execute([$superAdminRoleId, $administratorId]);

        // These flags keep bootstrap maintenance from re-seeding old records or changing preserved permissions.
        $setting = $pdo->prepare(
            "INSERT INTO system_settings (setting_key, setting_value, setting_type, group_name, created_at)
             VALUES (?, '1', 'boolean', 'system', NOW())"
        );
        foreach ([
            'uat_initialized',
            'factory_reset_once_v1',
            'students_reset_once_v1',
            'permissions_seeded_v2',
            'voucher_movements_backfilled_v1',
            'payment_movements_backfilled_v1',
            'school_cashboxes_backfilled_v1',
            'school_cashboxes_pos_backfilled_v1',
        ] as $settingKey) {
            $setting->execute([$settingKey]);
        }

        $restoredCore = restore_core_structure($pdo);

        $pdo->commit();
    } catch (Throwable $exception) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $exception;
    } finally {
        $pdo->exec('SET FOREIGN_KEY_CHECKS = 1');
    }

    $counts['uploads_removed'] = factory_reset_clear_uploads();
    @file_put_contents(BASE_PATH . '/storage/logs/app.log', '');

    return [
        ...$counts,
        'reason' => $reason,
        'administrator_id' => $administratorId,
        'reset_at' => date('Y-m-d H:i:s'),
        'restored_core' => $restoredCore ?? [],
    ];
}
