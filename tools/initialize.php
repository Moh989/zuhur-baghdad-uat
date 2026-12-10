<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

date_default_timezone_set('Asia/Baghdad');
define('BASE_PATH', dirname(__DIR__));
define('APP_NAME', 'مدارس زهور بغداد');

require BASE_PATH . '/config/database.php';
require BASE_PATH . '/core/functions.php';
require BASE_PATH . '/includes/functions/developer_functions.php';
require BASE_PATH . '/includes/functions/developer_tools_functions.php';

try {
    $pdo = Database::connect();
    if ($pdo->query('SHOW FULL TABLES')->fetchColumn() !== false) {
        throw new RuntimeException('Initialization is only allowed on an empty UAT database.');
    }
    developer_sql_dump_execute($pdo, BASE_PATH . '/database/schema.sql');
    developer_sql_dump_execute($pdo, BASE_PATH . '/database/seed.sql');

    $accounts = $pdo->query('SELECT id, username FROM users ORDER BY id')->fetchAll();
    $credentials = [];
    foreach ($accounts as $account) {
        $credentials[$account['username']] = bin2hex(random_bytes(12));
    }
    $credentials['uat_developer'] = bin2hex(random_bytes(12));
    developer_save_password_hash(password_hash($credentials['uat_developer'], PASSWORD_DEFAULT));

    $pdo->beginTransaction();
    $update = $pdo->prepare('UPDATE users SET password_hash = ? WHERE id = ?');
    foreach ($accounts as $account) {
        $update->execute([password_hash($credentials[$account['username']], PASSWORD_DEFAULT), $account['id']]);
    }
    ensure_developer_account($pdo);
    $pdo->exec("INSERT INTO system_settings (setting_key, setting_value, setting_type, group_name)
                VALUES ('uat_initialized', '1', 'boolean', 'uat')");
    $pdo->commit();

    fwrite(STDOUT, "UAT initialized with sample data. Test credentials (shown once):\n");
    foreach ($credentials as $username => $password) {
        fwrite(STDOUT, "{$username}: {$password}\n");
    }
} catch (Throwable $exception) {
    if (isset($pdo) && $pdo->inTransaction()) {
        $pdo->rollBack();
    }
    fwrite(STDERR, $exception->getMessage() . "\n");
    exit(1);
}
