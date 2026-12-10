<?php
declare(strict_types=1);

if (!in_array('sqlite', PDO::getAvailableDrivers(), true)) {
    fwrite(STDOUT, "SKIP: pdo_sqlite is unavailable.\n");
    exit(0);
}

function fetch_all(PDO $pdo, string $sql, array $params = []): array
{
    $statement = $pdo->prepare($sql);
    $statement->execute($params);
    return $statement->fetchAll(PDO::FETCH_ASSOC);
}

function fetch_one(PDO $pdo, string $sql, array $params = []): ?array
{
    $statement = $pdo->prepare($sql);
    $statement->execute($params);
    $row = $statement->fetch(PDO::FETCH_ASSOC);
    return $row === false ? null : $row;
}

function database_table_exists(PDO $pdo, string $table): bool
{
    $statement = $pdo->prepare("SELECT COUNT(*) FROM sqlite_master WHERE type = 'table' AND name = ?");
    $statement->execute([$table]);
    return (int) $statement->fetchColumn() > 0;
}

function database_column_exists(PDO $pdo, string $table, string $column): bool
{
    $columns = $pdo->query('PRAGMA table_info(' . $table . ')')->fetchAll(PDO::FETCH_ASSOC);
    return in_array($column, array_column($columns, 'name'), true);
}

require_once dirname(__DIR__) . '/includes/functions/audit_functions.php';

$pdo = new PDO('sqlite::memory:');
$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$pdo->exec(
    "CREATE TABLE users (id INTEGER PRIMARY KEY, name TEXT);
     CREATE TABLE audit_logs (
        id INTEGER PRIMARY KEY, user_id INTEGER, action TEXT, table_name TEXT,
        record_id TEXT, created_at TEXT
     );
     INSERT INTO users VALUES (1, 'موظف التسجيل');
     INSERT INTO audit_logs VALUES (1, 1, 'create', 'students', '7', '2026-07-30 20:15:00');"
);

$metadata = audit_record_metadata($pdo, 'students', 7, 1, '2026-07-30 20:15:00');
if (($metadata['created_by'] ?? '') !== 'موظف التسجيل'
    || ($metadata['created_at'] ?? '') !== '2026-07-30 20:15:00') {
    throw new RuntimeException('هيدر ملف الطالب لا يدعم جدول audit_logs القديم.');
}

$header = (string) file_get_contents(dirname(__DIR__) . '/includes/student_profile_header.php');
foreach ([
    "function_exists('audit_record_metadata')",
    'Student profile audit metadata fallback',
    '$studentAuditDatetimeLabel',
] as $requiredFragment) {
    if (!str_contains($header, $requiredFragment)) {
        throw new RuntimeException('حماية هيدر ملف الطالب ناقصة: ' . $requiredFragment);
    }
}

fwrite(STDOUT, "PASS: student profile header supports legacy audit tables and missing audit helpers.\n");
