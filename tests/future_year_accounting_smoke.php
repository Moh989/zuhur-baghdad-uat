<?php
declare(strict_types=1);

date_default_timezone_set('Asia/Baghdad');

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

function current_academic_year(PDO $pdo): ?array
{
    return fetch_one($pdo, 'SELECT * FROM academic_years WHERE is_current = 1 AND deleted_at IS NULL LIMIT 1');
}

function money_iqd(mixed $amount): string
{
    return number_format((float) $amount, 0) . ' د.ع';
}

require_once dirname(__DIR__) . '/includes/functions/accounting_functions.php';
$accountingFunctionsSource = (string) file_get_contents(dirname(__DIR__) . '/includes/functions/accounting_functions.php');
if (!str_contains($accountingFunctionsSource, "(voucher_entries.account_id = ? OR accounts.code = '2200')")) {
    throw new RuntimeException('Deferred recognition can consume another academic year account.');
}
if (!str_contains($accountingFunctionsSource, 'function reconcile_prior_academic_year_deferred_accounts')
    || !str_contains($accountingFunctionsSource, "accounts.code = CONCAT('2200-Y', academic_years.id)")) {
    throw new RuntimeException('Prior annual deferred accounts are not reconciled after a year was already closed.');
}
$bootstrapSource = (string) file_get_contents(dirname(__DIR__) . '/core/bootstrap.php');
if (str_contains($bootstrapSource, 'repair_future_reservation_accounting($pdo)')
    || str_contains($bootstrapSource, 'recognize_started_academic_year_deferred_revenue(')
    || str_contains($bootstrapSource, 'reconcile_prior_academic_year_deferred_accounts(')) {
    throw new RuntimeException('Heavy accounting reconciliation must not run during normal page bootstrap.');
}
if (!str_contains($accountingFunctionsSource, 'function reservation_registration_posted_totals')
    || !str_contains($accountingFunctionsSource, 'function posted_account_net_credit_balance')
    || !str_contains($accountingFunctionsSource, 'function assert_academic_year_opening_recognition_complete')
    || !str_contains($accountingFunctionsSource, "'registration_mismatch_count'")
    || !str_contains($accountingFunctionsSource, "'amount_unmatched'")) {
    throw new RuntimeException('Strict reservation opening reconciliation is missing.');
}

$pdo = new PDO('sqlite::memory:');
$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$GLOBALS['pdo'] = $pdo;
@$pdo->sqliteCreateFunction('NOW', static fn(): string => '2026-07-21 12:00:00');
$pdo->exec("CREATE TABLE academic_years (id INTEGER PRIMARY KEY, name TEXT, start_date TEXT, is_current INTEGER, deleted_at TEXT)");
$pdo->exec("CREATE TABLE account_types (id INTEGER PRIMARY KEY AUTOINCREMENT, name TEXT, slug TEXT UNIQUE, normal_balance TEXT, created_at TEXT, updated_at TEXT, deleted_at TEXT)");
$pdo->exec("CREATE TABLE accounts (id INTEGER PRIMARY KEY AUTOINCREMENT, account_type_id INTEGER, parent_id INTEGER, code TEXT UNIQUE, name TEXT, status TEXT, created_at TEXT, updated_at TEXT, deleted_at TEXT)");
$pdo->exec("CREATE TABLE students (id INTEGER PRIMARY KEY, academic_year_id INTEGER, deleted_at TEXT)");
$pdo->exec("CREATE TABLE installments (id INTEGER PRIMARY KEY, student_id INTEGER, academic_year_id INTEGER, deleted_at TEXT)");
$pdo->exec("CREATE TABLE payments (id INTEGER PRIMARY KEY, student_id INTEGER, total_amount REAL, voucher_id INTEGER)");
$pdo->exec("CREATE TABLE payment_allocations (id INTEGER PRIMARY KEY, payment_id INTEGER, installment_id INTEGER, allocated_amount REAL, deleted_at TEXT)");
$pdo->exec("CREATE TABLE vouchers (id INTEGER PRIMARY KEY, related_module TEXT, related_id INTEGER, status TEXT, deleted_at TEXT)");
$pdo->exec("CREATE TABLE voucher_entries (id INTEGER PRIMARY KEY, voucher_id INTEGER, account_id INTEGER, credit REAL, deleted_at TEXT)");
$pdo->exec("CREATE TABLE financial_year_closures (
    id INTEGER PRIMARY KEY,
    academic_year_id INTEGER,
    next_academic_year_id INTEGER,
    status TEXT,
    deleted_at TEXT
)");
$futureStartDate = (new DateTimeImmutable('first day of January next year'))->format('Y-09-01');
$insertYears = $pdo->prepare('INSERT INTO academic_years VALUES (1, ?, ?, 1, NULL), (2, ?, ?, 0, NULL)');
$insertYears->execute(['2025-2026', '2000-09-01', '2026-2027', $futureStartDate]);
$pdo->exec("INSERT INTO students VALUES (1, 1, NULL)");
$pdo->exec("INSERT INTO installments VALUES (10, 1, 2, NULL)");
$pdo->exec("INSERT INTO payments VALUES (20, 1, 250000, NULL)");
$pdo->exec("INSERT INTO payment_allocations VALUES (30, 20, 10, 250000, NULL)");

$payment = fetch_one($pdo, 'SELECT * FROM payments WHERE id = 20');
$counterparts = payment_counterpart_amounts($pdo, $payment ?: []);
if (count($counterparts) !== 1 || empty($counterparts[0]['deferred'])) {
    throw new RuntimeException('Future-year payment was not routed to deferred revenue.');
}
$accountCode = (string) fetch_value($pdo, 'SELECT code FROM accounts WHERE id = ?', [(int) $counterparts[0]['account_id']], '');
$accountName = (string) fetch_value($pdo, 'SELECT name FROM accounts WHERE id = ?', [(int) $counterparts[0]['account_id']], '');
if ($accountCode !== '2200-Y2' || !str_contains($accountName, '2026 إلى 2027')) {
    throw new RuntimeException('Annual deferred-revenue account was not created correctly.');
}
$futureCollectionCode = (string) fetch_value(
    $pdo,
    'SELECT code FROM accounts WHERE id = ?',
    [payment_collection_account_id($pdo, 'cash', true)],
    ''
);
if ($futureCollectionCode !== '1000') {
    throw new RuntimeException('Future cash collection was not routed to the receiving cashbox account.');
}
$futurePosCode = (string) fetch_value(
    $pdo,
    'SELECT code FROM accounts WHERE id = ?',
    [payment_collection_account_id($pdo, 'bank_transfer', true)],
    ''
);
if ($futurePosCode !== '1020') {
    throw new RuntimeException('Future electronic collection was not routed to the POS cashbox account.');
}
$incidentalRevenueId = incidental_revenue_account_id($pdo);
$incidentalRevenue = fetch_one($pdo, 'SELECT code, name FROM accounts WHERE id = ?', [$incidentalRevenueId]);
if (($incidentalRevenue['code'] ?? '') !== '4100' || ($incidentalRevenue['name'] ?? '') !== 'إيرادات عرضية') {
    throw new RuntimeException('Incidental revenue account was not initialized correctly.');
}

$fullRefundEntries = future_reservation_cancellation_entries(22002, 1000, 4100, 250000, 250000, 'RSV-FULL');
if (count($fullRefundEntries) !== 2
    || (float) $fullRefundEntries[0]['debit'] !== 250000.0
    || (int) $fullRefundEntries[1]['account_id'] !== 1000
    || (float) $fullRefundEntries[1]['credit'] !== 250000.0
    || abs(array_sum(array_column($fullRefundEntries, 'debit')) - array_sum(array_column($fullRefundEntries, 'credit'))) > 0.001) {
    throw new RuntimeException('Full future reservation refund entry is incorrect.');
}

$partialRefundEntries = future_reservation_cancellation_entries(22002, 1020, 4100, 250000, 150000, 'RSV-PARTIAL');
if (count($partialRefundEntries) !== 3
    || (int) $partialRefundEntries[1]['account_id'] !== 1020
    || (float) $partialRefundEntries[1]['credit'] !== 150000.0
    || (int) $partialRefundEntries[2]['account_id'] !== 4100
    || (float) $partialRefundEntries[2]['credit'] !== 100000.0
    || abs(array_sum(array_column($partialRefundEntries, 'debit')) - array_sum(array_column($partialRefundEntries, 'credit'))) > 0.001) {
    throw new RuntimeException('Partial future reservation refund entry is incorrect.');
}

$noRefundEntries = future_reservation_cancellation_entries(22002, 1000, 4100, 250000, 0, 'RSV-NONE');
if (count($noRefundEntries) !== 2
    || (int) $noRefundEntries[1]['account_id'] !== 4100
    || (float) $noRefundEntries[1]['credit'] !== 250000.0
    || abs(array_sum(array_column($noRefundEntries, 'debit')) - array_sum(array_column($noRefundEntries, 'credit'))) > 0.001) {
    throw new RuntimeException('No-refund future reservation cancellation entry is incorrect.');
}
$deferredEntries = deferred_student_revenue_recognition_entries(
    (int) $counterparts[0]['account_id'],
    student_receivables_account_id(2, $pdo),
    250000,
    'PAY-2026-000001'
);
$deferredDebit = array_sum(array_column($deferredEntries, 'debit'));
$deferredCredit = array_sum(array_column($deferredEntries, 'credit'));
if (count($deferredEntries) !== 2
    || (int) $deferredEntries[0]['account_id'] !== (int) $counterparts[0]['account_id']
    || (float) $deferredEntries[0]['debit'] !== 250000.0
    || (float) $deferredEntries[1]['credit'] !== 250000.0
    || abs($deferredDebit - $deferredCredit) > 0.001) {
    throw new RuntimeException('Deferred-revenue recognition is not a balanced deferred-to-receivables entry.');
}
$reconciliationEntries = deferred_account_reconciliation_entries(
    (int) $counterparts[0]['account_id'],
    student_receivables_account_id(2, $pdo),
    250000,
    '2026-2027'
);
if (count($reconciliationEntries) !== 2
    || (float) $reconciliationEntries[0]['debit'] !== 250000.0
    || (float) $reconciliationEntries[1]['credit'] !== 250000.0
    || abs(
        array_sum(array_column($reconciliationEntries, 'debit'))
        - array_sum(array_column($reconciliationEntries, 'credit'))
    ) > 0.001) {
    throw new RuntimeException('Annual deferred-account reconciliation is not balanced.');
}
$mixedSourceRecognition = deferred_payment_recognition_entries([
    ['account_id' => 22001, 'available_amount' => 100000],
    ['account_id' => 22002, 'available_amount' => 150000],
], 12002, 250000, 'PAY-MIXED');
if ((float) $mixedSourceRecognition['recognized_amount'] !== 250000.0
    || (float) $mixedSourceRecognition['unmatched_amount'] !== 0.0
    || count($mixedSourceRecognition['entries']) !== 3
    || abs(
        array_sum(array_column($mixedSourceRecognition['entries'], 'debit'))
        - array_sum(array_column($mixedSourceRecognition['entries'], 'credit'))
    ) > 0.001) {
    throw new RuntimeException('Deferred recognition did not consume balances from their actual source accounts.');
}
$idempotentRecognition = deferred_payment_recognition_entries([], 12002, 250000, 'PAY-DONE');
if ((float) $idempotentRecognition['recognized_amount'] !== 0.0
    || (float) $idempotentRecognition['unmatched_amount'] !== 250000.0
    || $idempotentRecognition['entries'] !== []) {
    throw new RuntimeException('Deferred recognition is not idempotent after source balances are exhausted.');
}
$registrationEntries = reservation_registration_entries([
    'receivables' => 12002,
    'discount_expense' => 5100,
    'tuition_revenue' => 4000,
], 2000000, 500000, 'RSV-2026-000001');
if (count($registrationEntries) !== 3
    || (float) $registrationEntries[0]['debit'] !== 1500000.0
    || (float) $registrationEntries[1]['debit'] !== 500000.0
    || (float) $registrationEntries[2]['credit'] !== 2000000.0
    || abs(array_sum(array_column($registrationEntries, 'debit')) - array_sum(array_column($registrationEntries, 'credit'))) > 0.001) {
    throw new RuntimeException('Student registration entry does not match receivables + discount = tuition revenue.');
}
assert_academic_year_opening_recognition_complete([
    'registration_mismatch_count' => 0,
    'amount_unmatched' => 0,
    'deferred_account_remaining_balance' => 0,
], '2026-2027');
$incompleteOpeningWasBlocked = false;
try {
    assert_academic_year_opening_recognition_complete([
        'registration_mismatch_count' => 0,
        'amount_unmatched' => 250000,
        'deferred_account_remaining_balance' => 0,
    ], '2026-2027');
} catch (RuntimeException $exception) {
    $incompleteOpeningWasBlocked = str_contains($exception->getMessage(), 'تم إلغاء الإقفال بالكامل');
}
if (!$incompleteOpeningWasBlocked) {
    throw new RuntimeException('An incomplete future-reservation transfer did not block financial closing.');
}
$closedYearLegacyMismatchWasAllowed = true;
try {
    assert_academic_year_opening_recognition_complete([
        'registration_mismatch_count' => 2,
        'amount_unmatched' => 500000,
        'deferred_account_remaining_balance' => 0,
    ], '2025-2026', false, false);
} catch (RuntimeException) {
    $closedYearLegacyMismatchWasAllowed = false;
}
if (!$closedYearLegacyMismatchWasAllowed) {
    throw new RuntimeException('Legacy closing-year differences must not block an otherwise balanced closing.');
}

$pdo->exec('UPDATE academic_years SET is_current = CASE WHEN id = 2 THEN 1 ELSE 0 END');
$currentCounterparts = payment_counterpart_amounts($pdo, $payment ?: []);
if (count($currentCounterparts) !== 1 || empty($currentCounterparts[0]['deferred'])) {
    throw new RuntimeException('A future year selected early was recognized before its official start date.');
}

$pdo->exec("INSERT INTO financial_year_closures
    (id, academic_year_id, next_academic_year_id, status, deleted_at)
    VALUES (1, 1, 2, 'completed', NULL)");
$openedByClosingCounterparts = payment_counterpart_amounts($pdo, $payment ?: []);
if (count($openedByClosingCounterparts) !== 1 || !empty($openedByClosingCounterparts[0]['deferred'])) {
    throw new RuntimeException('A year formally opened by financial closing still posted to deferred revenue.');
}
$openedReceivableCode = (string) fetch_value(
    $pdo,
    'SELECT code FROM accounts WHERE id = ?',
    [(int) $openedByClosingCounterparts[0]['account_id']],
    ''
);
if ($openedReceivableCode !== '1200-Y2') {
    throw new RuntimeException('A formally opened year did not post to its annual student receivables account.');
}

$pdo->exec("UPDATE academic_years SET start_date = '2000-07-01' WHERE id = 2");
$currentCounterparts = payment_counterpart_amounts($pdo, $payment ?: []);
if (count($currentCounterparts) !== 1 || !empty($currentCounterparts[0]['deferred'])) {
    throw new RuntimeException('Opened school-year payment did not return to student receivables.');
}
$receivableCode = (string) fetch_value($pdo, 'SELECT code FROM accounts WHERE id = ?', [(int) $currentCounterparts[0]['account_id']], '');
if ($receivableCode !== '1200-Y2') {
    throw new RuntimeException('Annual student receivables account was not selected.');
}
$operationalCollectionCode = (string) fetch_value(
    $pdo,
    'SELECT code FROM accounts WHERE id = ?',
    [payment_collection_account_id($pdo, 'cash', false)],
    ''
);
if ($operationalCollectionCode !== '1000') {
    throw new RuntimeException('Opened-year cash collection was not routed to the live cashbox.');
}

fwrite(STDOUT, "PASS: future-year collections and all full/partial/no-refund cancellation entries are balanced and correctly routed.\n");
