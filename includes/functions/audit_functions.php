<?php
declare(strict_types=1);

function audit_log_action(PDO $pdo, string $action, string $module, string $table, int|string|null $recordId, ?array $oldValues = null, ?array $newValues = null): void
{
    log_audit($pdo, $action, $table, $recordId, $oldValues, $newValues, $module);
}

function audit_module_for_table(string $table): string
{
    return match ($table) {
        'students', 'student_academic_records', 'seat_reservations' => 'students',
        'installments', 'discounts', 'exemptions' => 'installments',
        'payments', 'payment_allocations', 'receipts' => 'payments',
        'vouchers', 'voucher_entries', 'financial_movements' => 'vouchers',
        'accounts', 'account_types' => 'accounts',
        'employees', 'payroll_runs', 'payroll_items', 'employee_leaves', 'hr_holidays' => 'hr',
        'attendance_devices', 'attendance_events', 'attendance_daily_summary' => 'attendance',
        'schools', 'education_stages', 'classes', 'academic_years' => 'schools',
        'users', 'roles', 'permissions', 'role_permissions', 'user_permissions' => 'users',
        'system_settings', 'financial_year_closures', 'system' => 'system',
        default => $table,
    };
}

function audit_module_label(?string $module, ?string $table = null): string
{
    $module = trim((string) $module);
    if ($module === '') {
        $module = audit_module_for_table((string) $table);
    }

    $labels = [
        'students' => 'الطلاب',
        'installments' => 'الأقساط',
        'payments' => 'المدفوعات',
        'vouchers' => 'السندات والمحاسبة',
        'accounts' => 'الحسابات',
        'cashboxes' => 'الصناديق',
        'hr' => 'الموارد البشرية',
        'attendance' => 'البصمة والدوام',
        'schools' => 'المدارس والسنوات',
        'users' => 'المستخدمون والصلاحيات',
        'system' => 'إدارة النظام',
    ];
    if (isset($labels[$module])) {
        return $labels[$module];
    }

    $derivedModule = audit_module_for_table($module);
    return $labels[$derivedModule] ?? $module;
}

function audit_table_label(string $table): string
{
    return [
        'students' => 'طالب',
        'student_academic_records' => 'سجل أكاديمي',
        'seat_reservations' => 'حجز مقعد',
        'installments' => 'قسط',
        'discounts' => 'خصم',
        'exemptions' => 'إعفاء',
        'payments' => 'مدفوعة',
        'payment_allocations' => 'توزيع مدفوعة',
        'receipts' => 'وصل',
        'vouchers' => 'سند',
        'voucher_entries' => 'طرف سند',
        'financial_movements' => 'حركة مالية',
        'accounts' => 'حساب',
        'employees' => 'موظف',
        'attendance_devices' => 'جهاز بصمة',
        'academic_years' => 'سنة دراسية',
        'schools' => 'مدرسة',
        'classes' => 'صف',
        'users' => 'مستخدم',
        'roles' => 'دور',
        'system_settings' => 'إعداد نظام',
        'system' => 'النظام',
    ][$table] ?? $table;
}

function audit_action_is_creation(string $action): bool
{
    return $action === 'create'
        || str_starts_with($action, 'create_')
        || str_starts_with($action, 'import_')
        || $action === 'financial_students_import_batch';
}

function audit_action_is_display_only(string $action): bool
{
    return str_starts_with($action, 'print_')
        || str_starts_with($action, 'export_')
        || in_array($action, ['login', 'logout', 'logout_idle'], true);
}

function audit_sanitize_values(mixed $value, ?string $key = null): mixed
{
    $normalizedKey = strtolower((string) $key);
    foreach (['password', 'passwd', 'password_hash', 'token', 'secret', 'csrf', 'api_key', 'authorization'] as $sensitive) {
        if ($normalizedKey !== '' && str_contains($normalizedKey, $sensitive)) {
            return '[محجوب]';
        }
    }

    if (!is_array($value)) {
        return $value;
    }

    $clean = [];
    foreach ($value as $itemKey => $itemValue) {
        $clean[$itemKey] = audit_sanitize_values($itemValue, (string) $itemKey);
    }
    return $clean;
}

function audit_decode_values(mixed $json): mixed
{
    if ($json === null || $json === '') {
        return null;
    }
    if (is_array($json)) {
        return audit_sanitize_values($json);
    }

    $decoded = json_decode((string) $json, true);
    return json_last_error() === JSON_ERROR_NONE
        ? audit_sanitize_values($decoded)
        : audit_sanitize_values((string) $json);
}

function audit_pretty_values(mixed $json): string
{
    $decoded = audit_decode_values($json);
    if ($decoded === null || $decoded === [] || $decoded === '') {
        return 'لا توجد بيانات';
    }
    if (!is_array($decoded)) {
        return (string) $decoded;
    }

    return (string) json_encode(
        $decoded,
        JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT
    );
}

function audit_datetime_label(?string $datetime): string
{
    if (!$datetime) {
        return '-';
    }

    $timestamp = strtotime($datetime);
    return $timestamp ? date('Y/m/d - H:i:s', $timestamp) : '-';
}

function audit_record_metadata(
    PDO $pdo,
    string $table,
    int|string $recordId,
    ?int $fallbackCreatedBy = null,
    ?string $fallbackCreatedAt = null
): array {
    $events = [];
    try {
        $auditReady = !function_exists('database_table_exists')
            || database_table_exists($pdo, 'audit_logs');
        $hasTableName = !function_exists('database_column_exists')
            || database_column_exists($pdo, 'audit_logs', 'table_name');
        $hasRecordId = !function_exists('database_column_exists')
            || database_column_exists($pdo, 'audit_logs', 'record_id');
        if ($auditReady && $hasTableName && $hasRecordId) {
            $hasDeletedAt = function_exists('database_column_exists')
                && database_column_exists($pdo, 'audit_logs', 'deleted_at');
            $hasUserId = !function_exists('database_column_exists')
                || database_column_exists($pdo, 'audit_logs', 'user_id');
            $hasCreatedAt = !function_exists('database_column_exists')
                || database_column_exists($pdo, 'audit_logs', 'created_at');
            $hasAction = !function_exists('database_column_exists')
                || database_column_exists($pdo, 'audit_logs', 'action');
            $usersReady = $hasUserId
                && (!function_exists('database_table_exists') || database_table_exists($pdo, 'users'));
            $hasUserName = $usersReady
                && (!function_exists('database_column_exists') || database_column_exists($pdo, 'users', 'name'));
            $hasUsername = $usersReady
                && (!function_exists('database_column_exists') || database_column_exists($pdo, 'users', 'username'));

            $events = fetch_all(
                $pdo,
                "SELECT "
                . ($hasAction ? 'audit_logs.action' : "'' AS action") . ', '
                . ($hasCreatedAt ? 'audit_logs.created_at' : 'NULL AS created_at') . ', '
                . ($hasUserId ? 'audit_logs.user_id' : 'NULL AS user_id') . ', '
                . ($hasUserName ? 'users.name AS user_name' : 'NULL AS user_name') . ', '
                . ($hasUsername ? 'users.username' : 'NULL AS username') . "
                 FROM audit_logs "
                . ($usersReady ? 'LEFT JOIN users ON users.id = audit_logs.user_id ' : '')
                . "WHERE audit_logs.table_name = ?
                   AND audit_logs.record_id = ?"
                . ($hasDeletedAt ? ' AND audit_logs.deleted_at IS NULL' : '')
                . ' ORDER BY audit_logs.id ASC',
                [$table, (string) $recordId]
            );
        }
    } catch (Throwable $exception) {
        error_log('Audit metadata fallback for ' . $table . '#' . $recordId . ': ' . $exception->getMessage());
        $events = [];
    }

    $createdEvent = null;
    foreach ($events as $event) {
        if (audit_action_is_creation((string) $event['action'])) {
            $createdEvent = $event;
            break;
        }
    }
    if (!$createdEvent && !$fallbackCreatedBy && !$fallbackCreatedAt) {
        $createdEvent = $events[0] ?? null;
    }

    $updatedEvent = null;
    foreach (array_reverse($events) as $event) {
        $action = (string) $event['action'];
        if (!audit_action_is_creation($action) && !audit_action_is_display_only($action)) {
            $updatedEvent = $event;
            break;
        }
    }

    $fallbackCreator = null;
    if (!$createdEvent && $fallbackCreatedBy) {
        try {
            $usersReady = !function_exists('database_table_exists') || database_table_exists($pdo, 'users');
            if ($usersReady) {
                $hasUserName = !function_exists('database_column_exists')
                    || database_column_exists($pdo, 'users', 'name');
                $hasUsername = !function_exists('database_column_exists')
                    || database_column_exists($pdo, 'users', 'username');
                $fallbackCreator = fetch_one(
                    $pdo,
                    'SELECT id AS user_id, '
                    . ($hasUserName ? 'name AS user_name' : 'NULL AS user_name') . ', '
                    . ($hasUsername ? 'username' : 'NULL AS username')
                    . ' FROM users WHERE id = ?',
                    [$fallbackCreatedBy]
                );
            }
        } catch (Throwable $exception) {
            error_log('Audit creator fallback for user#' . $fallbackCreatedBy . ': ' . $exception->getMessage());
            $fallbackCreator = null;
        }
    }

    return [
        'created_by' => $createdEvent['user_name'] ?? $fallbackCreator['user_name'] ?? 'غير معروف',
        'created_username' => $createdEvent['username'] ?? $fallbackCreator['username'] ?? null,
        'created_at' => $createdEvent['created_at'] ?? $fallbackCreatedAt,
        'updated_by' => $updatedEvent['user_name'] ?? null,
        'updated_username' => $updatedEvent['username'] ?? null,
        'updated_at' => $updatedEvent['created_at'] ?? null,
        'updated_action' => isset($updatedEvent['action'])
            ? audit_action_label((string) $updatedEvent['action'])
            : null,
    ];
}
