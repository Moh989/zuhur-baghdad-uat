<?php
declare(strict_types=1);

function is_logged_in(): bool
{
    return !empty($_SESSION['user_id']);
}

function require_login(): void
{
    if (!is_logged_in()) {
        redirect('login.php');
    }

    $pdo = $GLOBALS['pdo'] ?? null;
    if ($pdo instanceof PDO) {
        $sessionUserStatus = fetch_one(
            $pdo,
            "SELECT status, deleted_at
             FROM users
             WHERE id = ?
             LIMIT 1",
            [(int) $_SESSION['user_id']]
        );
        if (!$sessionUserStatus
            || $sessionUserStatus['deleted_at'] !== null
            || (string) $sessionUserStatus['status'] !== 'active') {
            $_SESSION = [];
            session_regenerate_id(true);
            set_flash('danger', 'تم إنهاء الجلسة لأن الحساب متوقف أو محذوف.');
            redirect('login.php');
        }

        $userId = (int) $_SESSION['user_id'];
        $cashboxCheckedAt = (int) ($_SESSION['_cashbox_accounts_checked_at'] ?? 0);
        if (
            $userId > 0
            && $cashboxCheckedAt < time() - 300
            && function_exists('ensure_user_cashbox_account')
        ) {
            try {
                if (function_exists('ensure_user_cashbox')) {
                    ensure_user_cashbox($pdo, $userId, 'cash', $userId);
                    ensure_user_cashbox($pdo, $userId, 'pos', $userId);
                }
                $cashAccountId = ensure_user_cashbox_account($pdo, $userId, 'cash', $userId);
                $posAccountId = ensure_user_cashbox_account($pdo, $userId, 'pos', $userId);
                if ($cashAccountId <= 0 || $posAccountId <= 0) {
                    throw new RuntimeException('لم يتم إنشاء حسابي صندوق المستخدم.');
                }
                $_SESSION['_cashbox_accounts_checked_at'] = time();
            } catch (Throwable $cashboxException) {
                error_log('[user-cashbox-login:' . $userId . '] ' . $cashboxException->getMessage());
            }
        }
    }

    if ($pdo instanceof PDO
        && function_exists('developer_maintenance_enabled')
        && developer_maintenance_enabled($pdo)
        && function_exists('developer_session_is_authorized')
        && !developer_session_is_authorized($pdo)
        && function_exists('developer_is_maintenance_allowed_path')
        && !developer_is_maintenance_allowed_path()) {
        redirect('maintenance.php');
    }
}

function current_user(?PDO $pdo = null): ?array
{
    if (!is_logged_in() || !$pdo) {
        return null;
    }

    static $user = null;
    if ($user !== null) {
        return $user;
    }

    $user = fetch_one(
        $pdo,
        "SELECT users.*, roles.name AS role_name, roles.slug AS role_slug
         FROM users
         LEFT JOIN roles ON roles.id = users.role_id
         WHERE users.id = ? AND users.deleted_at IS NULL
         LIMIT 1",
        [$_SESSION['user_id']]
    );

    return $user ?: null;
}

function load_permissions(PDO $pdo, int $roleId, ?int $userId = null): array
{
    if (!database_table_exists($pdo, 'role_permissions')
        || !database_table_exists($pdo, 'permissions')) {
        return [];
    }

    $rows = fetch_all(
        $pdo,
        "SELECT permissions.slug
         FROM role_permissions
         INNER JOIN permissions ON permissions.id = role_permissions.permission_id
         WHERE role_permissions.role_id = ?
           AND permissions.deleted_at IS NULL",
        [$roleId]
    );

    $permissions = array_fill_keys(array_column($rows, 'slug'), true);

    if ($userId && database_table_exists($pdo, 'user_permissions')) {
        $overrides = fetch_all(
            $pdo,
            "SELECT permissions.slug, user_permissions.allowed
             FROM user_permissions
             INNER JOIN permissions ON permissions.id = user_permissions.permission_id
             WHERE user_permissions.user_id = ?
               AND permissions.deleted_at IS NULL",
            [$userId]
        );

        foreach ($overrides as $override) {
            if ((int) $override['allowed'] === 1) {
                $permissions[(string) $override['slug']] = true;
            } else {
                unset($permissions[(string) $override['slug']]);
            }
        }
    }

    return array_keys($permissions);
}

function load_denied_permissions(PDO $pdo, int $userId): array
{
    if (!database_table_exists($pdo, 'user_permissions')
        || !database_table_exists($pdo, 'permissions')) {
        return [];
    }

    $rows = fetch_all(
        $pdo,
        "SELECT permissions.slug
         FROM user_permissions
         INNER JOIN permissions ON permissions.id = user_permissions.permission_id
         WHERE user_permissions.user_id = ?
           AND user_permissions.allowed = 0
           AND permissions.deleted_at IS NULL",
        [$userId]
    );

    return array_column($rows, 'slug');
}

/**
 * مدير النظام فقط لا يتأثر بتخصيصات المدارس أو بمنع صلاحية فردية بالخطأ.
 * role_id=1 يبقى توافقاً مع قواعد البيانات القديمة التي كان فيها هذا الدور ثابتاً.
 */
function is_system_administrator(?array $user = null): bool
{
    if (function_exists('is_developer_account') && is_developer_account($user)) {
        return true;
    }
    $roleSlug = strtolower(trim((string) ($user['role_slug'] ?? $_SESSION['role_slug'] ?? '')));
    $roleName = trim((string) ($user['role_name'] ?? ''));
    $username = strtoupper(trim((string) ($user['username'] ?? '')));
    $roleId = (int) ($user['role_id'] ?? $_SESSION['role_id'] ?? 0);

    return in_array($roleSlug, ['super_admin', 'admin', 'system_admin', 'administrator'], true)
        || $username === 'ADMIN'
        || in_array($roleName, ['مدير النظام', 'System Administrator', 'Administrator'], true)
        || $roleId === 1;
}

function require_system_administrator(): void
{
    if (is_system_administrator()) {
        return;
    }

    http_response_code(403);
    set_flash('danger', 'هذه الصفحة متاحة لمدير النظام فقط.');
    redirect('dashboard.php');
}

function can(string $permission): bool
{
    if (is_system_administrator()) {
        return true;
    }

    if (in_array($permission, $_SESSION['denied_permissions'] ?? [], true)) {
        return false;
    }

    return in_array($permission, $_SESSION['permissions'] ?? [], true);
}

function can_any(array $permissions): bool
{
    foreach ($permissions as $permission) {
        if (can((string) $permission)) {
            return true;
        }
    }

    return false;
}

/**
 * A granular user denial must override a broad module permission. System
 * administrators and the protected developer account retain their existing
 * unrestricted access through is_system_administrator().
 */
function can_with_manage(string $permission, string $managePermission): bool
{
    if (is_system_administrator()) {
        return true;
    }

    if (in_array($permission, $_SESSION['denied_permissions'] ?? [], true)) {
        return false;
    }

    if (can($permission)) {
        return true;
    }

    if (!can($managePermission)) {
        return false;
    }

    /*
     * In a role that uses granular module permissions, omitting an action is
     * intentional and must not be reopened by the legacy "manage all" flag.
     * A genuinely legacy role that only has the manage flag keeps working.
     */
    $separator = strrpos($managePermission, '.');
    $modulePrefix = $separator === false ? '' : substr($managePermission, 0, $separator + 1);
    $hasGranularModulePermissions = $modulePrefix !== '' && array_filter(
        $_SESSION['permissions'] ?? [],
        static fn(mixed $granted): bool => is_string($granted)
            && $granted !== $managePermission
            && str_starts_with($granted, $modulePrefix)
    ) !== [];

    return !$hasGranularModulePermissions;
}

/**
 * Voucher types have independent view/create permissions. Once a role or user
 * uses any type-specific permission, a broad legacy permission must not expose
 * the remaining voucher types. Administrators and the developer stay exempt.
 */
function can_voucher_action(string $type, string $action): bool
{
    if (is_system_administrator()) {
        return true;
    }

    $allowedTypes = ['payment', 'receipt', 'adjustment', 'journal'];
    $allowedActions = ['view', 'create'];
    if (!in_array($type, $allowedTypes, true) || !in_array($action, $allowedActions, true)) {
        return false;
    }

    $specificPermission = 'vouchers.' . $type . '.' . $action;
    $deniedPermissions = $_SESSION['denied_permissions'] ?? [];
    if (in_array($specificPermission, $deniedPermissions, true)) {
        return false;
    }
    if (can($specificPermission)) {
        return true;
    }

    $configuredPermissions = array_merge($_SESSION['permissions'] ?? [], $deniedPermissions);
    $hasTypeSpecificConfiguration = array_filter(
        $configuredPermissions,
        static fn(mixed $permission): bool => is_string($permission)
            && preg_match('/^vouchers\.(payment|receipt|adjustment|journal)\.' . preg_quote($action, '/') . '$/', $permission) === 1
    ) !== [];
    if ($hasTypeSpecificConfiguration) {
        return false;
    }

    $genericPermission = 'vouchers.' . $action;
    if (in_array($genericPermission, $deniedPermissions, true)) {
        return false;
    }
    if (can($genericPermission)) {
        return true;
    }

    return can_with_manage($specificPermission, 'vouchers.manage');
}

function require_voucher_action(string $type, string $action): void
{
    if (!can_voucher_action($type, $action)) {
        set_flash('danger', 'ليست لديك صلاحية لفتح هذا النوع من السندات أو تنفيذ الإجراء المطلوب.');
        redirect('modules/system/account.php');
    }
}

function require_with_manage(string $permission, string $managePermission): void
{
    if (!can_with_manage($permission, $managePermission)) {
        set_flash('danger', 'ليست لديك صلاحية لتنفيذ هذا الإجراء.');
        redirect('modules/system/account.php');
    }
}

function require_any_permission(array $permissions): void
{
    if (!can_any($permissions)) {
        set_flash('danger', 'ليست لديك صلاحية لفتح هذه الصفحة أو تنفيذ هذا الإجراء.');
        redirect('modules/system/account.php');
    }
}

function require_permission(string $permission): void
{
    if (!can($permission)) {
        set_flash('danger', 'ليست لديك صلاحية لتنفيذ هذا الإجراء.');
        redirect('modules/system/account.php');
    }
}

function refresh_session_permissions(PDO $pdo): void
{
    if (empty($_SESSION['user_id']) || empty($_SESSION['role_id'])) {
        return;
    }
    if ((int) ($_SESSION['_permissions_refreshed_at'] ?? 0) >= time() - 60) {
        return;
    }

    $developerSelect = database_column_exists($pdo, 'users', 'is_developer')
        ? 'users.is_developer'
        : '0 AS is_developer';
    $role = fetch_one(
        $pdo,
        "SELECT users.role_id, {$developerSelect}, roles.slug
         FROM users
         INNER JOIN roles ON roles.id = users.role_id
         WHERE users.id = ? AND users.deleted_at IS NULL
         LIMIT 1",
        [(int) $_SESSION['user_id']]
    );

    if (!$role) {
        return;
    }

    $_SESSION['role_id'] = (int) $role['role_id'];
    $_SESSION['role_slug'] = (string) $role['slug'];
    $_SESSION['is_developer'] = (int) ($role['is_developer'] ?? 0) === 1;
    $_SESSION['permissions'] = load_permissions($pdo, (int) $_SESSION['role_id'], (int) $_SESSION['user_id']);
    $_SESSION['denied_permissions'] = load_denied_permissions($pdo, (int) $_SESSION['user_id']);
    $_SESSION['_permissions_refreshed_at'] = time();
}

function touch_current_user_activity(PDO $pdo): void
{
    static $touched = false;

    if ($touched
        || empty($_SESSION['user_id'])
        || (int) ($_SESSION['_last_seen_touched_at'] ?? 0) >= time() - 60
        || !database_column_exists($pdo, 'users', 'last_seen_at')) {
        return;
    }

    $statement = $pdo->prepare(
        "UPDATE users
         SET last_seen_at = NOW(), updated_at = NOW()
         WHERE id = ?
           AND status = 'active'
           AND deleted_at IS NULL"
    );
    $statement->execute([(int) $_SESSION['user_id']]);
    $_SESSION['_last_seen_touched_at'] = time();
    $touched = true;
}

function login_attempt_key(string $login): string
{
    $ipAddress = (string) ($_SERVER['REMOTE_ADDR'] ?? 'unknown');
    $normalizedLogin = trim($login);
    $normalizedLogin = function_exists('mb_strtolower')
        ? mb_strtolower($normalizedLogin, 'UTF-8')
        : strtolower($normalizedLogin);

    return hash('sha256', $ipAddress . '|' . $normalizedLogin);
}

function login_rate_limit_remaining(PDO $pdo, string $login): int
{
    if (!database_table_exists($pdo, 'login_attempts')) {
        return 0;
    }

    return max(0, (int) fetch_value(
        $pdo,
        'SELECT TIMESTAMPDIFF(SECOND, NOW(), locked_until) FROM login_attempts WHERE attempt_key = ? AND locked_until > NOW() LIMIT 1',
        [login_attempt_key($login)],
        0
    ));
}

function register_failed_login(PDO $pdo, string $login): void
{
    if (!database_table_exists($pdo, 'login_attempts')) {
        return;
    }

    $key = login_attempt_key($login);
    $row = fetch_one($pdo, 'SELECT id, attempts, last_attempt_at FROM login_attempts WHERE attempt_key = ? LIMIT 1', [$key]);
    $attempts = 1;
    if ($row && strtotime((string) $row['last_attempt_at']) >= time() - 900) {
        $attempts = (int) $row['attempts'] + 1;
    }
    $lockedUntil = $attempts >= 5 ? date('Y-m-d H:i:s', time() + 900) : null;

    $pdo->prepare(
        "INSERT INTO login_attempts (attempt_key, attempts, first_attempt_at, last_attempt_at, locked_until, created_at)
         VALUES (?, ?, NOW(), NOW(), ?, NOW())
         ON DUPLICATE KEY UPDATE attempts = VALUES(attempts),
             first_attempt_at = IF(VALUES(attempts) = 1, NOW(), first_attempt_at),
             last_attempt_at = NOW(), locked_until = VALUES(locked_until), updated_at = NOW()"
    )->execute([$key, $attempts, $lockedUntil]);
}

function clear_failed_logins(PDO $pdo, string $login): void
{
    if (database_table_exists($pdo, 'login_attempts')) {
        $pdo->prepare('DELETE FROM login_attempts WHERE attempt_key = ?')->execute([login_attempt_key($login)]);
    }
}

function attempt_login(PDO $pdo, string $login, string $password): bool
{
    if (login_rate_limit_remaining($pdo, $login) > 0) {
        return false;
    }

    $user = fetch_one(
        $pdo,
        "SELECT users.*, roles.slug AS role_slug
         FROM users
         INNER JOIN roles ON roles.id = users.role_id
         WHERE (users.username = ? OR users.email = ?)
           AND users.status = 'active'
           AND users.deleted_at IS NULL
         LIMIT 1",
        [$login, $login]
    );

    if (!$user || !password_verify($password, $user['password_hash'])) {
        register_failed_login($pdo, $login);
        return false;
    }

    clear_failed_logins($pdo, $login);

    session_regenerate_id(true);
    $_SESSION['user_id'] = (int) $user['id'];
    $_SESSION['role_id'] = (int) $user['role_id'];
    $_SESSION['role_slug'] = $user['role_slug'];
    $_SESSION['is_developer'] = (int) ($user['is_developer'] ?? 0) === 1;
    $_SESSION['permissions'] = load_permissions($pdo, (int) $user['role_id'], (int) $user['id']);
    $_SESSION['denied_permissions'] = load_denied_permissions($pdo, (int) $user['id']);
    $_SESSION['login_started_at'] = time();
    $_SESSION['last_activity_at'] = time();
    $_SESSION['dashboard_entry_animation'] = true;

    $loginUpdates = [];
    if (database_column_exists($pdo, 'users', 'last_login_at')) {
        $loginUpdates[] = 'last_login_at = NOW()';
    }
    if (database_column_exists($pdo, 'users', 'last_seen_at')) {
        $loginUpdates[] = 'last_seen_at = NOW()';
    }
    if (database_column_exists($pdo, 'users', 'updated_at')) {
        $loginUpdates[] = 'updated_at = NOW()';
    }
    if ($loginUpdates !== []) {
        $statement = $pdo->prepare(
            'UPDATE users SET ' . implode(', ', $loginUpdates) . ' WHERE id = ?'
        );
        $statement->execute([$user['id']]);
    }

    try {
        if (database_table_exists($pdo, 'audit_logs')) {
            log_audit($pdo, 'login', 'users', (int) $user['id']);
        }
    } catch (Throwable $auditException) {
        error_log('[login-audit:' . (int) $user['id'] . '] ' . $auditException->getMessage());
    }
    return true;
}

function session_lifetime_minutes(PDO $pdo): int
{
    $minutes = (int) fetch_value(
        $pdo,
        "SELECT setting_value FROM system_settings WHERE setting_key = 'session_lifetime_minutes' AND deleted_at IS NULL LIMIT 1",
        [],
        480
    );

    return max(5, min(10080, $minutes));
}

function session_idle_expired(int $lastActivityAt, int $now, int $idleMinutes): bool
{
    if ($lastActivityAt <= 0 || $now < $lastActivityAt) {
        return false;
    }

    return ($now - $lastActivityAt) >= (max(5, min(10080, $idleMinutes)) * 60);
}

function enforce_session_lifetime(PDO $pdo): void
{
    if (!is_logged_in()) {
        return;
    }

    $now = time();
    $lastActivityAt = (int) ($_SESSION['last_activity_at'] ?? $_SESSION['login_started_at'] ?? 0);
    if ($lastActivityAt <= 0) {
        $_SESSION['last_activity_at'] = $now;
        return;
    }

    $idleMinutes = session_lifetime_minutes($pdo);
    if (!session_idle_expired($lastActivityAt, $now, $idleMinutes)) {
        // Every real page request is activity. Background heartbeats are sent
        // from the browser only after an actual user interaction.
        $_SESSION['last_activity_at'] = $now;
        return;
    }

    $userId = (int) ($_SESSION['user_id'] ?? 0);
    if ($userId > 0) {
        try {
            log_audit($pdo, 'logout_idle', 'users', $userId, [
                'last_activity_at' => date('Y-m-d H:i:s', $lastActivityAt),
            ], [
                'idle_minutes' => $idleMinutes,
                'expired_at' => date('Y-m-d H:i:s', $now),
            ]);
        } catch (Throwable) {
        }
        if (database_column_exists($pdo, 'users', 'last_seen_at')) {
            $pdo->prepare("UPDATE users SET last_seen_at = NULL, updated_at = NOW() WHERE id = ?")
                ->execute([$userId]);
        }
    }

    $_SESSION = [];
    session_regenerate_id(true);
    $_SESSION['flash'] = [[
        'type' => 'warning',
        'message' => 'تم إنهاء الجلسة بسبب عدم وجود نشاط لمدة ' . $idleMinutes . ' دقيقة. يرجى تسجيل الدخول مرة أخرى.',
    ]];
}

function logout_user(PDO $pdo): void
{
    if (is_logged_in()) {
        if (database_column_exists($pdo, 'users', 'last_seen_at')) {
            $pdo->prepare("UPDATE users SET last_seen_at = NULL, updated_at = NOW() WHERE id = ?")
                ->execute([(int) $_SESSION['user_id']]);
        }
        log_audit($pdo, 'logout', 'users', (int) $_SESSION['user_id']);
    }

    $_SESSION = [];
    if (ini_get('session.use_cookies')) {
        $params = session_get_cookie_params();
        setcookie(session_name(), '', time() - 42000, $params['path'], $params['domain'], (bool) $params['secure'], (bool) $params['httponly']);
    }
    session_destroy();
}
