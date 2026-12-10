<?php
declare(strict_types=1);

if (!in_array('sqlite', PDO::getAvailableDrivers(), true)) {
    fwrite(STDOUT, "SKIP: pdo_sqlite is unavailable.\n");
    exit(0);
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

function fetch_value(PDO $pdo, string $sql, array $params = [], mixed $default = null): mixed
{
    $statement = $pdo->prepare($sql);
    $statement->execute($params);
    $value = $statement->fetchColumn();
    return $value === false ? $default : $value;
}

function database_table_exists(PDO $pdo, string $table): bool
{
    return (int) fetch_value($pdo, "SELECT COUNT(*) FROM sqlite_master WHERE type = 'table' AND name = ?", [$table], 0) > 0;
}

function database_column_exists(PDO $pdo, string $table, string $column): bool
{
    return in_array(
        $column,
        array_column($pdo->query('PRAGMA table_info(' . $table . ')')->fetchAll(PDO::FETCH_ASSOC), 'name'),
        true
    );
}

function log_audit(PDO $pdo, string $action, string $table, int|string|null $recordId, ?array $old = null, ?array $new = null): void
{
    $pdo->prepare(
        'INSERT INTO audit_logs (action, table_name, record_id, old_values, new_values, created_at)
         VALUES (?, ?, ?, ?, ?, NOW())'
    )->execute([
        $action,
        $table,
        (string) $recordId,
        $old ? json_encode($old, JSON_UNESCAPED_UNICODE) : null,
        $new ? json_encode($new, JSON_UNESCAPED_UNICODE) : null,
    ]);
}

require_once dirname(__DIR__) . '/includes/functions/accounting_functions.php';

$authSource = (string) file_get_contents(dirname(__DIR__) . '/core/auth.php');
if (
    !str_contains($authSource, "ensure_user_cashbox_account(\$pdo, \$userId, 'cash'")
    || !str_contains($authSource, "ensure_user_cashbox_account(\$pdo, \$userId, 'pos'")
) {
    throw new RuntimeException('تسجيل الدخول لا يضمن إنشاء حسابي صندوق المستخدم تلقائياً.');
}

$pdo = new PDO('sqlite::memory:');
$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
$pdo->sqliteCreateFunction('NOW', static fn(): string => '2026-07-28 12:00:00');
$pdo->exec("
CREATE TABLE users (
    id INTEGER PRIMARY KEY, name TEXT, status TEXT, is_hidden INTEGER DEFAULT 0, deleted_at TEXT
);
CREATE TABLE account_types (
    id INTEGER PRIMARY KEY AUTOINCREMENT, name TEXT, slug TEXT UNIQUE, normal_balance TEXT,
    created_at TEXT, updated_at TEXT, deleted_at TEXT
);
CREATE TABLE accounts (
    id INTEGER PRIMARY KEY AUTOINCREMENT, account_type_id INTEGER, parent_id INTEGER,
    code TEXT UNIQUE, name TEXT, status TEXT, created_at TEXT, updated_at TEXT, deleted_at TEXT
);
CREATE TABLE user_cashboxes (
    id INTEGER PRIMARY KEY AUTOINCREMENT, user_id INTEGER, cashbox_type TEXT, name TEXT,
    account_id INTEGER, status TEXT, created_by INTEGER, created_at TEXT, updated_at TEXT, deleted_at TEXT,
    UNIQUE(user_id, cashbox_type)
);
CREATE TABLE payments (
    id INTEGER PRIMARY KEY, payment_method TEXT, deleted_at TEXT
);
CREATE TABLE vouchers (
    id INTEGER PRIMARY KEY, created_by INTEGER, organized_by INTEGER, method TEXT, deleted_at TEXT
);
CREATE TABLE voucher_entries (
    id INTEGER PRIMARY KEY, voucher_id INTEGER, account_id INTEGER, debit REAL, credit REAL,
    updated_at TEXT, deleted_at TEXT
);
CREATE TABLE financial_movements (
    id INTEGER PRIMARY KEY, reference_type TEXT, reference_id INTEGER, account_id INTEGER,
    debit REAL, credit REAL, created_by INTEGER, updated_at TEXT, deleted_at TEXT
);
CREATE TABLE audit_logs (
    id INTEGER PRIMARY KEY AUTOINCREMENT, action TEXT, table_name TEXT, record_id TEXT,
    old_values TEXT, new_values TEXT, created_at TEXT
);

INSERT INTO users VALUES
    (1, 'الموظف الأول', 'active', 0, NULL),
    (2, 'الموظف الثاني', 'active', 0, NULL),
    (99, 'حساب مطور مخفي', 'active', 1, NULL);
INSERT INTO account_types VALUES (1, 'أصول', 'assets', 'debit', NOW(), NULL, NULL);
INSERT INTO accounts VALUES
    (1, 1, NULL, '1000', 'الصندوق النقدي', 'active', NOW(), NULL, NULL),
    (2, 1, NULL, '1020', 'صندوق POS', 'active', NOW(), NULL, NULL),
    (3, 1, NULL, '1010', 'المصرف', 'active', NOW(), NULL, NULL),
    (8, 1, NULL, '4000', 'الحساب المقابل', 'active', NOW(), NULL, NULL);
INSERT INTO payments VALUES (50, 'bank_transfer', NULL);
INSERT INTO vouchers VALUES
    (10, 1, 1, 'cash', NULL),
    (11, 2, 2, 'bank_transfer', NULL);
INSERT INTO voucher_entries VALUES
    (1, 10, 1, 500000, 0, NULL, NULL),
    (2, 11, 3, 300000, 0, NULL, NULL);
INSERT INTO financial_movements VALUES
    (1, 'vouchers', 10, 1, 500000, 0, 1, NULL, NULL),
    (2, 'vouchers', 11, 2, 300000, 0, 2, NULL, NULL),
    (3, 'payments', 50, 3, 200000, 0, 1, NULL, NULL),
    (4, 'vouchers', 10, 8, 0, 500000, 1, NULL, NULL),
    (5, 'vouchers', 11, 8, 0, 300000, 2, NULL, NULL),
    (6, 'payments', 50, 8, 0, 200000, 1, NULL, NULL);
");

$result = normalize_user_cashbox_accounting($pdo);
$user1Cash = (int) fetch_value($pdo, "SELECT id FROM accounts WHERE code = '1000-U1'", [], 0);
$user1Pos = (int) fetch_value($pdo, "SELECT id FROM accounts WHERE code = '1020-U1'", [], 0);
$user2Cash = (int) fetch_value($pdo, "SELECT id FROM accounts WHERE code = '1000-U2'", [], 0);
$user2Pos = (int) fetch_value($pdo, "SELECT id FROM accounts WHERE code = '1020-U2'", [], 0);

if (!$user1Cash || !$user1Pos || !$user2Cash || !$user2Pos) {
    throw new RuntimeException('لم يتم إنشاء حسابي النقد وPOS لكل مستخدم.');
}
if ((int) fetch_value($pdo, "SELECT COUNT(*) FROM accounts WHERE code IN ('1000-U99', '1020-U99')", [], 0) !== 0) {
    throw new RuntimeException('تم إنشاء صندوق للحساب المخفي.');
}
if (
    (int) fetch_value($pdo, 'SELECT account_id FROM financial_movements WHERE id = 1', [], 0) !== $user1Cash
    || (int) fetch_value($pdo, 'SELECT account_id FROM financial_movements WHERE id = 2', [], 0) !== $user2Pos
    || (int) fetch_value($pdo, 'SELECT account_id FROM financial_movements WHERE id = 3', [], 0) !== $user1Pos
) {
    throw new RuntimeException('لم تُرحّل الحركات القديمة إلى حسابات مستخدميها الصحيحة.');
}
$voucherEntry1Account = (int) fetch_value($pdo, 'SELECT account_id FROM voucher_entries WHERE id = 1', [], 0);
$voucherEntry2Account = (int) fetch_value($pdo, 'SELECT account_id FROM voucher_entries WHERE id = 2', [], 0);
if ($voucherEntry1Account !== $user1Cash || $voucherEntry2Account !== $user2Pos) {
    throw new RuntimeException(
        'لم تُرحّل قيود السندات القديمة إلى حسابات المستخدمين الصحيحة: '
        . $voucherEntry1Account . '/' . $user1Cash . '، ' . $voucherEntry2Account . '/' . $user2Pos
    );
}
if (
    abs(cashbox_user_balance($pdo, 1, 'cash') - 500000.0) > 0.001
    || abs(cashbox_user_balance($pdo, 1, 'pos') - 200000.0) > 0.001
    || abs(cashbox_user_balance($pdo, 2, 'pos') - 300000.0) > 0.001
) {
    throw new RuntimeException('رصيد صندوق المستخدم لا يطابق دفتر الأستاذ.');
}
if ($result['users'] !== 2 || $result['financial_movements'] !== 3 || $result['voucher_entries'] !== 2) {
    throw new RuntimeException('ملخص ترحيل حسابات الصناديق غير صحيح.');
}

$_SESSION['user_id'] = 1;
if (
    payment_collection_account_id($pdo, 'cash', false) !== $user1Cash
    || payment_collection_account_id($pdo, 'bank_transfer', false) !== $user1Pos
) {
    throw new RuntimeException('الحركات الجديدة لا تُوجّه إلى حساب صندوق المستخدم الحالي.');
}

$secondRun = normalize_user_cashbox_accounting($pdo);
if ($secondRun['financial_movements'] !== 0 || $secondRun['voucher_entries'] !== 0) {
    throw new RuntimeException('ترحيل حسابات الصناديق غير آمن عند تكرار التشغيل.');
}

$trialDebit = (float) fetch_value(
    $pdo,
    'SELECT COALESCE(SUM(debit), 0) FROM financial_movements WHERE account_id IN (?, ?, ?, ?)',
    [$user1Cash, $user1Pos, $user2Cash, $user2Pos],
    0
);
if (abs($trialDebit - 1000000.0) > 0.001) {
    throw new RuntimeException('مجموع صناديق المستخدمين في ميزان المراجعة غير صحيح.');
}
$trialTotals = fetch_one(
    $pdo,
    'SELECT COALESCE(SUM(debit), 0) AS debit, COALESCE(SUM(credit), 0) AS credit
     FROM financial_movements WHERE deleted_at IS NULL'
);
if (abs((float) $trialTotals['debit'] - (float) $trialTotals['credit']) > 0.001) {
    throw new RuntimeException('ميزان المراجعة لم يبق متوازناً بعد فصل صناديق المستخدمين.');
}

echo "user cashbox ledger accounts smoke: ok\n";
