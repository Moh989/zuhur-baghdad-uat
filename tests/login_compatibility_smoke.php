<?php
declare(strict_types=1);

session_start();

function fetch_value(PDO $pdo, string $sql, array $params = [], mixed $default = 0): mixed
{
    $statement = $pdo->prepare($sql);
    $statement->execute($params);
    $value = $statement->fetchColumn();
    return $value === false || $value === null ? $default : $value;
}

function fetch_one(PDO $pdo, string $sql, array $params = []): ?array
{
    $statement = $pdo->prepare($sql);
    $statement->execute($params);
    $row = $statement->fetch(PDO::FETCH_ASSOC);
    return $row ?: null;
}

function fetch_all(PDO $pdo, string $sql, array $params = []): array
{
    $statement = $pdo->prepare($sql);
    $statement->execute($params);
    return $statement->fetchAll(PDO::FETCH_ASSOC);
}

function database_table_exists(PDO $pdo, string $table): bool
{
    return (int) fetch_value(
        $pdo,
        "SELECT COUNT(*) FROM sqlite_master WHERE type = 'table' AND name = ?",
        [$table],
        0
    ) > 0;
}

function database_column_exists(PDO $pdo, string $table, string $column): bool
{
    foreach (fetch_all($pdo, 'PRAGMA table_info(' . $table . ')') as $definition) {
        if ((string) ($definition['name'] ?? '') === $column) {
            return true;
        }
    }
    return false;
}

require_once dirname(__DIR__) . '/core/auth.php';

$pdo = new PDO('sqlite::memory:');
$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
@$pdo->sqliteCreateFunction('NOW', static fn (): string => date('Y-m-d H:i:s'));
$pdo->exec(
    "CREATE TABLE roles (
        id INTEGER PRIMARY KEY,
        name TEXT NOT NULL,
        slug TEXT NOT NULL,
        deleted_at TEXT NULL
    )"
);
$pdo->exec(
    "CREATE TABLE users (
        id INTEGER PRIMARY KEY,
        role_id INTEGER NOT NULL,
        name TEXT NOT NULL,
        username TEXT NOT NULL,
        email TEXT NULL,
        password_hash TEXT NOT NULL,
        status TEXT NOT NULL,
        last_login_at TEXT NULL,
        updated_at TEXT NULL,
        deleted_at TEXT NULL
    )"
);
$pdo->prepare('INSERT INTO roles (id, name, slug) VALUES (1, ?, ?)')
    ->execute(['مدير النظام', 'super_admin']);
$pdo->prepare(
    'INSERT INTO users (id, role_id, name, username, email, password_hash, status)
     VALUES (1, 1, ?, ?, ?, ?, ?)'
)->execute([
    'مدير النظام',
    'admin',
    'admin@example.test',
    password_hash('Auth-Test-2026', PASSWORD_DEFAULT),
    'active',
]);

if (!attempt_login($pdo, 'admin', 'Auth-Test-2026')) {
    throw new RuntimeException('تعذر تسجيل الدخول على بنية المستخدمين المتوافقة.');
}
if ((int) ($_SESSION['user_id'] ?? 0) !== 1) {
    throw new RuntimeException('لم يتم تثبيت هوية المستخدم في الجلسة.');
}
if (fetch_value($pdo, 'SELECT last_login_at FROM users WHERE id = 1', [], null) === null) {
    throw new RuntimeException('لم يتم تحديث وقت آخر دخول.');
}

echo "login compatibility smoke: ok\n";
