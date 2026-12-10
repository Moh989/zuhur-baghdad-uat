<?php
declare(strict_types=1);

if (!in_array('sqlite', PDO::getAvailableDrivers(), true)) {
    fwrite(STDOUT, "SKIP: pdo_sqlite is unavailable.\n");
    exit(0);
}

define('BASE_PATH', dirname(__DIR__));
define('APP_NAME', 'مدارس زهور بغداد');
define('APP_CURRENCY', 'د.ع');
date_default_timezone_set('Asia/Baghdad');

function fetch_value(PDO $pdo, string $sql, array $params = [], mixed $default = null): mixed
{
    $statement = $pdo->prepare($sql);
    $statement->execute($params);
    $value = $statement->fetchColumn();
    return $value === false ? $default : $value;
}

function fetch_all(PDO $pdo, string $sql, array $params = []): array
{
    $statement = $pdo->prepare($sql);
    $statement->execute($params);
    return $statement->fetchAll(PDO::FETCH_ASSOC);
}

function database_table_exists(PDO $pdo, string $table): bool
{
    return (int) fetch_value($pdo, "SELECT COUNT(*) FROM sqlite_master WHERE type='table' AND name=?", [$table], 0) > 0;
}

function database_column_exists(PDO $pdo, string $table, string $column): bool
{
    $columns = $pdo->query('PRAGMA table_info(' . $table . ')')->fetchAll(PDO::FETCH_ASSOC);
    return in_array($column, array_column($columns, 'name'), true);
}

function log_audit(PDO $pdo, string $action, string $table, int|string|null $recordId, ?array $old = null, ?array $new = null): void
{
    $pdo->prepare(
        'INSERT INTO audit_logs (user_id,action,table_name,record_id,old_values,new_values,ip_address,user_agent,created_at)
         VALUES (NULL,?,?,?,?,?,NULL,NULL,NOW())'
    )->execute([
        $action,
        $table,
        (string) $recordId,
        $old ? json_encode($old, JSON_UNESCAPED_UNICODE) : null,
        $new ? json_encode($new, JSON_UNESCAPED_UNICODE) : null,
    ]);
}

require_once BASE_PATH . '/includes/functions/accounting_functions.php';

$pdo = new PDO('sqlite::memory:');
$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
@$pdo->sqliteCreateFunction('NOW', static fn(): string => '2026-07-28 12:00:00');
$pdo->exec("CREATE TABLE accounts (id INTEGER PRIMARY KEY, code TEXT, deleted_at TEXT);
CREATE TABLE vouchers (id INTEGER PRIMARY KEY, related_module TEXT, status TEXT, deleted_at TEXT);
CREATE TABLE voucher_entries (
    id INTEGER PRIMARY KEY, voucher_id INTEGER, account_id INTEGER, debit REAL, credit REAL,
    description TEXT, statement TEXT, updated_at TEXT, deleted_at TEXT
);
CREATE TABLE financial_movements (
    id INTEGER PRIMARY KEY, reference_type TEXT, reference_id INTEGER, account_id INTEGER,
    debit REAL, credit REAL, type TEXT, description TEXT, updated_at TEXT, deleted_at TEXT
);
CREATE TABLE discounts (
    id INTEGER PRIMARY KEY, student_id INTEGER, installment_id INTEGER, voucher_id INTEGER,
    amount REAL, reason TEXT, approved_by INTEGER, status TEXT, created_by INTEGER,
    created_at TEXT, updated_at TEXT, deleted_at TEXT
);
CREATE TABLE exemptions (
    id INTEGER PRIMARY KEY AUTOINCREMENT, student_id INTEGER, installment_id INTEGER,
    voucher_id INTEGER, amount REAL, exemption_type TEXT, reason TEXT, approved_by INTEGER,
    status TEXT, created_by INTEGER, created_at TEXT, updated_at TEXT, deleted_at TEXT
);
CREATE TABLE audit_logs (
    id INTEGER PRIMARY KEY AUTOINCREMENT, user_id INTEGER, action TEXT, table_name TEXT,
    record_id TEXT, old_values TEXT, new_values TEXT, ip_address TEXT, user_agent TEXT,
    created_at TEXT
);
INSERT INTO accounts VALUES (1, '5100', NULL), (2, '5200', NULL);
INSERT INTO vouchers VALUES (10, 'student_settlements', 'posted', NULL);
INSERT INTO voucher_entries VALUES (1, 10, 1, 100000, 0, 'تخفيض جزئي من الذمة', 'تخفيض ذمم الطالب', NULL, NULL);
INSERT INTO financial_movements VALUES (1, 'vouchers', 10, 1, 100000, 0, 'discount', 'تخفيض جزئي من الذمة', NULL, NULL);
INSERT INTO discounts VALUES (1, 7, 70, 10, 100000, 'تسوية جزئية', 1, 'approved', 1, '2026-07-20 10:00:00', NULL, NULL);");

$result = normalize_student_settlement_accounting($pdo);
if (
    $result['effects_moved'] !== 1
    || (int) fetch_value($pdo, 'SELECT account_id FROM voucher_entries WHERE id = 1', [], 0) !== 2
    || (int) fetch_value($pdo, 'SELECT account_id FROM financial_movements WHERE id = 1', [], 0) !== 2
    || fetch_value($pdo, 'SELECT type FROM financial_movements WHERE id = 1', [], '') !== 'exemption'
    || (int) fetch_value($pdo, "SELECT COUNT(*) FROM exemptions WHERE voucher_id = 10 AND exemption_type = 'partial' AND deleted_at IS NULL", [], 0) !== 1
    || (int) fetch_value($pdo, 'SELECT COUNT(*) FROM discounts WHERE id = 1 AND deleted_at IS NULL', [], 0) !== 0
) {
    throw new RuntimeException('لم تُنقل التسوية القديمة إلى حساب الإعفاءات بصورة صحيحة.');
}

$secondRun = normalize_student_settlement_accounting($pdo);
if (array_sum($secondRun) !== 0 || (int) fetch_value($pdo, 'SELECT COUNT(*) FROM exemptions WHERE voucher_id = 10', [], 0) !== 1) {
    throw new RuntimeException('مصحح التسويات ليس آمناً عند تكرار التشغيل.');
}

echo "student settlement exemption smoke: ok\n";
