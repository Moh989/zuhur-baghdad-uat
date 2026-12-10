<?php
declare(strict_types=1);

function is_developer_account(?array $user = null): bool
{
    if ($user !== null) {
        return (int) ($user['is_developer'] ?? 0) === 1;
    }

    return !empty($_SESSION['is_developer']);
}

function developer_session_is_authorized(PDO $pdo): bool
{
    $userId = (int) ($_SESSION['user_id'] ?? 0);
    if ($userId <= 0 || !is_developer_account()) {
        return false;
    }

    $credentials = developer_credentials();
    $username = trim((string) ($credentials['username'] ?? ''));
    if ($username === '') {
        return false;
    }

    return (int) fetch_value(
        $pdo,
        "SELECT COUNT(*)
         FROM users
         INNER JOIN roles ON roles.id = users.role_id
         WHERE users.id = ?
           AND users.username = ?
           AND users.is_developer = 1
           AND users.is_hidden = 1
           AND users.is_protected = 1
           AND users.status = 'active'
           AND users.deleted_at IS NULL
           AND roles.slug = 'developer'
           AND roles.deleted_at IS NULL",
        [$userId, $username],
        0
    ) === 1;
}

function require_developer_account(): void
{
    require_login();
    $pdo = $GLOBALS['pdo'] ?? null;
    if ($pdo instanceof PDO && developer_session_is_authorized($pdo)) {
        return;
    }

    http_response_code(403);
    set_flash('danger', 'هذه الصفحة خاصة بحساب المطور.');
    redirect('dashboard.php');
}

function developer_credentials(): array
{
    $configuration = require BASE_PATH . '/config/developer.php';
    $overridePath = BASE_PATH . '/storage/private/developer_auth.php';
    if (is_file($overridePath)) {
        $override = require $overridePath;
        if (is_array($override) && !empty($override['password_hash'])) {
            $configuration['password_hash'] = (string) $override['password_hash'];
        }
    }

    return is_array($configuration) ? $configuration : [];
}

function developer_save_password_hash(string $passwordHash): void
{
    if (!preg_match('/^\$2[ayb]\$|^\$argon2/i', $passwordHash)) {
        throw new RuntimeException('صيغة اعتماد حساب المطور غير صالحة.');
    }

    $directory = BASE_PATH . '/storage/private';
    if (!is_dir($directory) && !mkdir($directory, 0700, true) && !is_dir($directory)) {
        throw new RuntimeException('تعذر إنشاء مجلد اعتماد حساب المطور.');
    }

    $content = "<?php\ndeclare(strict_types=1);\n\nreturn " . var_export(['password_hash' => $passwordHash], true) . ";\n";
    $path = $directory . '/developer_auth.php';
    if (file_put_contents($path, $content, LOCK_EX) === false) {
        throw new RuntimeException('تعذر حفظ اعتماد حساب المطور المحمي.');
    }
    @chmod($path, 0600);
}

function ensure_developer_account(PDO $pdo): void
{
    if (!database_table_exists($pdo, 'users') || !database_table_exists($pdo, 'roles')) {
        return;
    }

    $pdo->exec(
        "INSERT IGNORE INTO roles (name, slug, description, created_at)
         VALUES ('حساب المطور', 'developer', 'حساب تشخيص وصيانة محمي بوضع محاكاة غير محفوظ', NOW())"
    );
    $pdo->exec(
        "UPDATE roles SET name = 'حساب المطور', description = 'حساب تشخيص وصيانة محمي بوضع محاكاة غير محفوظ', deleted_at = NULL
         WHERE slug = 'developer' AND (deleted_at IS NOT NULL OR name <> 'حساب المطور')"
    );
    $roleId = (int) fetch_value($pdo, "SELECT id FROM roles WHERE slug = 'developer' LIMIT 1", [], 0);
    if ($roleId <= 0) {
        throw new RuntimeException('تعذر تهيئة دور المطور.');
    }

    $configuration = developer_credentials();
    $username = trim((string) ($configuration['username'] ?? 'zuhur_developer'));
    $passwordHash = trim((string) ($configuration['password_hash'] ?? ''));
    if ($username === '' || $passwordHash === '') {
        throw new RuntimeException('إعدادات حساب المطور غير مكتملة.');
    }

    $developer = fetch_one(
        $pdo,
        "SELECT id, role_id, username, password_hash, status, is_developer, is_hidden, is_protected, deleted_at
         FROM users WHERE is_developer = 1 OR username = ? ORDER BY is_developer DESC, id LIMIT 1",
        [$username]
    );
    if ($developer) {
        $needsRepair = (int) $developer['role_id'] !== $roleId
            || (string) $developer['username'] !== $username
            || (string) $developer['status'] !== 'active'
            || (int) $developer['is_developer'] !== 1
            || (int) $developer['is_hidden'] !== 1
            || (int) $developer['is_protected'] !== 1
            || !hash_equals($passwordHash, (string) $developer['password_hash'])
            || $developer['deleted_at'] !== null;
        if ($needsRepair) {
            $pdo->prepare(
                "UPDATE users
                 SET role_id = ?, username = ?, password_hash = ?, status = 'active', is_developer = 1,
                     is_hidden = 1, is_protected = 1, deleted_at = NULL, updated_at = NOW()
                 WHERE id = ?"
            )->execute([$roleId, $username, $passwordHash, (int) $developer['id']]);
        }
        return;
    }

    $pdo->prepare(
        "INSERT INTO users
         (role_id, name, username, password_hash, status, is_developer, is_hidden, is_protected, created_at)
         VALUES (?, 'مطور النظام', ?, ?, 'active', 1, 1, 1, NOW())"
    )->execute([$roleId, $username, $passwordHash]);
}

function developer_setting(PDO $pdo, string $key, string $default = ''): string
{
    try {
        return trim((string) fetch_value(
            $pdo,
            'SELECT setting_value FROM system_settings WHERE setting_key = ? AND deleted_at IS NULL LIMIT 1',
            [$key],
            $default
        ));
    } catch (Throwable) {
        return $default;
    }
}

function developer_save_setting(PDO $pdo, string $key, string $value, string $type = 'text'): void
{
    $pdo->prepare(
        "INSERT INTO system_settings (setting_key, setting_value, setting_type, group_name, is_public, created_at)
         VALUES (?, ?, ?, 'developer', 0, NOW())
         ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value), setting_type = VALUES(setting_type),
             group_name = 'developer', deleted_at = NULL, updated_at = NOW()"
    )->execute([$key, $value, $type]);
}

function developer_database_maintenance_enabled(PDO $pdo): bool
{
    return in_array(strtolower(developer_setting($pdo, 'maintenance_mode', '0')), ['1', 'true', 'yes', 'on'], true);
}

function developer_maintenance_file_state(): ?bool
{
    $statePath = BASE_PATH . '/storage/private/maintenance_state.json';
    if (!is_file($statePath)) {
        return null;
    }

    try {
        $state = json_decode((string) file_get_contents($statePath), true, 8, JSON_THROW_ON_ERROR);
        return is_array($state) && array_key_exists('enabled', $state) ? (bool) $state['enabled'] : null;
    } catch (Throwable) {
        return null;
    }
}

function developer_maintenance_enabled(PDO $pdo): bool
{
    $fileState = developer_maintenance_file_state();
    if ($fileState !== null) {
        return $fileState;
    }

    $enabled = developer_database_maintenance_enabled($pdo);
    if ($enabled) {
        try {
            developer_save_maintenance_state(true);
        } catch (Throwable) {
            // Database enforcement remains active even if the optional state file cannot be synchronized.
        }
    }
    return $enabled;
}

function developer_save_maintenance_state(bool $enabled): void
{
    $directory = BASE_PATH . '/storage/private';
    if (!is_dir($directory) && !mkdir($directory, 0700, true) && !is_dir($directory)) {
        throw new RuntimeException('تعذر إنشاء مجلد حالة الصيانة المحمي.');
    }

    $state = [
        'enabled' => $enabled,
        'updated_at' => date('Y-m-d H:i:s'),
        'updated_by' => (int) ($_SESSION['user_id'] ?? 0),
    ];
    $content = json_encode($state, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR) . "\n";
    $target = $directory . '/maintenance_state.json';
    $temporary = $target . '.tmp';
    if (file_put_contents($temporary, $content, LOCK_EX) === false || !rename($temporary, $target)) {
        @unlink($temporary);
        throw new RuntimeException('تعذر تثبيت حالة الصيانة على الخادم.');
    }
    @chmod($target, 0600);
    @unlink($directory . '/maintenance_state.php');
}

function developer_current_path(): string
{
    return str_replace('\\', '/', (string) ($_SERVER['SCRIPT_NAME'] ?? ''));
}

function developer_current_relative_path(): string
{
    $path = developer_current_path();
    $base = base_url();
    if ($base !== '' && str_starts_with($path, $base . '/')) {
        $path = substr($path, strlen($base) + 1);
    }
    return ltrim($path, '/');
}

function developer_is_control_path(): bool
{
    $path = ltrim(developer_current_path(), '/');
    return str_contains($path, 'modules/developer/')
        || str_ends_with($path, 'maintenance.php')
        || str_ends_with($path, 'logout.php');
}

function developer_is_maintenance_allowed_path(): bool
{
    $path = ltrim(developer_current_path(), '/');
    return str_ends_with($path, 'maintenance.php')
        || str_ends_with($path, 'logout.php');
}

function enforce_developer_maintenance(PDO $pdo): void
{
    if (!is_logged_in() || !developer_maintenance_enabled($pdo)) {
        return;
    }

    if (!headers_sent()) {
        header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
        header('Pragma: no-cache');
    }

    if (developer_session_is_authorized($pdo)) {
        $GLOBALS['developer_maintenance_bypass'] = true;
        return;
    }

    if (!developer_is_maintenance_allowed_path()) {
        redirect('maintenance.php');
    }
}

function developer_maintenance_bypass_active(): bool
{
    return !empty($GLOBALS['developer_maintenance_bypass']);
}

function developer_simulation_enabled(): bool
{
    return !empty($GLOBALS['developer_simulation_enabled']);
}

function enable_developer_simulation(PDO $pdo): void
{
    if (!developer_session_is_authorized($pdo) || developer_is_control_path()) {
        return;
    }

    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        foreach ($_FILES as $file) {
            if ((int) ($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE) {
                set_flash('warning', 'رفع الملفات معطل في وضع محاكاة المطور حتى لا يبقى ملف بلا سجل محفوظ.');
                redirect(developer_current_relative_path());
            }
        }
    }

    $blockedFragments = [
        '/modules/system/settings.php',
        '/modules/system/backup.php',
        '/modules/students/import',
    ];
    foreach ($blockedFragments as $fragment) {
        if ($_SERVER['REQUEST_METHOD'] === 'POST' && str_contains(developer_current_path(), $fragment)) {
            set_flash('warning', 'هذا الإجراء يغيّر ملفات الخادم ولا يعمل داخل وضع محاكاة المطور.');
            redirect(developer_current_relative_path());
        }
    }

    if ($pdo instanceof ApplicationPDO) {
        $pdo->enableSimulationMode();
        $GLOBALS['developer_simulation_enabled'] = true;
    }
}
