<?php
require_once __DIR__ . '/../../core/bootstrap.php';
require_login();

$pageTitle = 'السندات';
$activePage = 'vouchers';
$breadcrumb = ['السندات'];

if (!$pdo instanceof PDO) {
    include BASE_PATH . '/includes/header.php';
    include BASE_PATH . '/includes/footer.php';
    exit;
}

function voucher_type_label(?string $type): string
{
    return [
        'receipt' => 'سند قبض',
        'payment' => 'سند صرف',
        'journal' => 'سند قيد',
        'adjustment' => 'سند تسوية',
    ][$type ?? ''] ?? 'السندات';
}

function voucher_type_prefix(string $type): string
{
    return [
        'receipt' => 'RV',
        'payment' => 'PV',
        'journal' => 'JV',
        'adjustment' => 'ADJ',
    ][$type] ?? 'VCH';
}

function voucher_allowed_type(?string $type): string
{
    return in_array($type, ['receipt', 'payment', 'journal', 'adjustment'], true) ? $type : '';
}

function voucher_type_path(?string $type): string
{
    return [
        'payment' => 'modules/vouchers/payment.php',
        'receipt' => 'modules/vouchers/receipt.php',
        'journal' => 'modules/vouchers/journal.php',
        'adjustment' => 'modules/vouchers/adjustment.php',
    ][voucher_allowed_type($type)] ?? 'modules/vouchers/index.php';
}

function voucher_raw_amount_is_negative(mixed $value): bool
{
    $raw = strtr((string) $value, [
        '−' => '-',
        '–' => '-',
        '—' => '-',
        '﹣' => '-',
        '－' => '-',
    ]);

    return preg_match('/-\s*[0-9٠-٩۰-۹]/u', $raw) === 1;
}

function voucher_positive_amount(mixed $value, string $fieldName): float
{
    if (voucher_raw_amount_is_negative($value)) {
        throw new RuntimeException($fieldName . ' لا يمكن أن يكون بالسالب.');
    }

    $amount = normalize_amount($value);
    if ($amount <= 0) {
        throw new RuntimeException($fieldName . ' يجب أن يكون أكبر من صفر.');
    }

    return $amount;
}

function voucher_account_exists(array $accountIds, int $accountId): bool
{
    return in_array($accountId, $accountIds, true);
}

function voucher_make_entry(int $accountId, float $debit, float $credit, string $statement): array
{
    return [
        'account_id' => $accountId,
        'debit' => $debit,
        'credit' => $credit,
        'statement' => $statement,
    ];
}

function voucher_account_balance(PDO $pdo, int $accountId, string $normalBalance): float
{
    $row = fetch_one(
        $pdo,
        "SELECT COALESCE(SUM(debit), 0) AS total_debit, COALESCE(SUM(credit), 0) AS total_credit
         FROM financial_movements
         WHERE deleted_at IS NULL
           AND account_id = ?",
        [$accountId]
    ) ?: ['total_debit' => 0, 'total_credit' => 0];

    $debit = (float) $row['total_debit'];
    $credit = (float) $row['total_credit'];
    return $normalBalance === 'credit' ? $credit - $debit : $debit - $credit;
}

function voucher_school_cashbox_balance(PDO $pdo, int $schoolId, string $cashboxType = 'cash'): float
{
    if ($schoolId <= 0 || !school_cashbox_table_ready($pdo)) {
        return 0.0;
    }

    return (float) fetch_value(
        $pdo,
        "SELECT COALESCE(SUM(CASE WHEN direction = 'in' THEN amount ELSE -amount END), 0)
         FROM school_cashbox_movements
         WHERE deleted_at IS NULL
           AND school_id = ?
           AND cashbox_type = ?",
        [$schoolId, $cashboxType === 'pos' ? 'pos' : 'cash'],
        0
    );
}

function voucher_save(PDO $pdo, array $data, array $entries): int
{
    ensure_balanced_entries($entries);
    if (!$entries) {
        throw new RuntimeException('يجب إدخال أطراف السند.');
    }

    $totalDebit = array_sum(array_map(static fn(array $entry): float => (float) $entry['debit'], $entries));
    $totalCredit = array_sum(array_map(static fn(array $entry): float => (float) $entry['credit'], $entries));
    $amount = (float) ($data['total_amount'] ?? $totalDebit);
    $date = $data['voucher_date'] ?: date('Y-m-d');
    assert_financial_period_is_open($pdo, $date);
    $type = $data['type'];
    $approvalStatus = $type === 'adjustment' && !can('adjustments.approve') ? 'pending' : 'approved';
    $approvedBy = $approvalStatus === 'approved' ? (int) ($_SESSION['user_id'] ?? 0) : null;
    $voucherNumber = generate_yearly_number($pdo, 'vouchers', 'voucher_number', voucher_type_prefix($type), (int) date('Y', strtotime($date)), 6);

    if (!empty($data['student_settlement']) && $approvalStatus !== 'approved') {
        throw new RuntimeException('لا تملك صلاحية اعتماد سند التسوية ليؤثر على ذمة الطالب.');
    }

    $pdo->beginTransaction();
    try {
        $statement = $pdo->prepare(
            "INSERT INTO vouchers
            (voucher_number, voucher_type, type, voucher_date, student_id, payment_id, school_id, party_name,
             total_debit, total_credit, description, related_module, related_id, created_by, total_amount,
             method, statement, organized_by, approved_by, approval_status, adjustment_reason, status, created_at)
             VALUES (
                ?, ?, ?, ?, ?, NULL,
                ?, ?, ?, ?, ?,
                ?, ?, ?, ?, ?,
                ?, ?, ?, ?, ?,
                'posted', NOW()
             )"
        );
        $statement->execute([
            $voucherNumber,
            $type,
            $type,
            $date,
            $data['student_id'] ?: null,
            $data['school_id'] ?: null,
            $data['party_name'] ?: null,
            $totalDebit,
            $totalCredit,
            $data['statement'],
            $data['related_module'] ?? 'vouchers',
            !empty($data['related_id']) ? (int) $data['related_id'] : null,
            (int) ($_SESSION['user_id'] ?? 0),
            $amount,
            $data['method'] ?: 'cash',
            $data['statement'],
            (int) $data['organized_by'],
            $approvedBy,
            $approvalStatus,
            $data['adjustment_reason'] ?: null,
        ]);
        $voucherId = (int) $pdo->lastInsertId();

        $entryStatement = $pdo->prepare(
            "INSERT INTO voucher_entries (voucher_id, account_id, debit, credit, description, statement, created_at)
             VALUES (?, ?, ?, ?, ?, ?, NOW())"
        );
        $movementStatement = $pdo->prepare(
            "INSERT INTO financial_movements
            (movement_date, type, reference_type, reference_id, student_id, account_id, debit, credit, description, created_by, created_at)
             VALUES (?, ?, 'vouchers', ?, ?, ?, ?, ?, ?, ?, NOW())"
        );

        foreach ($entries as $entry) {
            $entryStatement->execute([$voucherId, $entry['account_id'], $entry['debit'], $entry['credit'], $entry['statement'], $entry['statement']]);
            $movementStatement->execute([
                $date,
                $type,
                $voucherId,
                $data['student_id'] ?: null,
                $entry['account_id'],
                $entry['debit'],
                $entry['credit'],
                $entry['statement'] ?: $data['statement'],
                (int) $data['organized_by'],
            ]);
        }

        $settlementEffects = [];
        if (!empty($data['student_settlement'])) {
            $settlementEffects = apply_student_settlement_effect($pdo, $voucherId, $data['student_settlement']);
        }

        record_school_cashbox_from_entries($pdo, [
            'school_id' => $data['school_id'] ?: null,
            'student_id' => $data['student_id'] ?: null,
            'movement_date' => $date,
            'source_type' => 'voucher',
            'source_id' => $voucherId,
            'voucher_id' => $voucherId,
            'description' => $data['statement'],
            'created_by' => (int) $data['organized_by'],
        ], $entries);

        log_audit($pdo, 'create', 'vouchers', $voucherId, null, [
            'voucher_number' => $voucherNumber,
            'type' => $type,
            'amount' => $amount,
            'organized_by' => (int) $data['organized_by'],
            'settlement_effects' => $settlementEffects,
        ]);
        $pdo->commit();
        return $voucherId;
    } catch (Throwable $exception) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $exception;
    }
}

function voucher_replace_manual_effects(PDO $pdo, int $voucherId, array $data, array $entries): array
{
    ensure_balanced_entries($entries);
    $totalDebit = array_sum(array_map(static fn(array $entry): float => (float) $entry['debit'], $entries));
    $totalCredit = array_sum(array_map(static fn(array $entry): float => (float) $entry['credit'], $entries));
    if ($voucherId <= 0 || $totalDebit <= 0 || $totalCredit <= 0) {
        throw new RuntimeException('أطراف السند المعدل غير مكتملة.');
    }

    $pdo->prepare(
        "UPDATE vouchers
         SET voucher_date = ?, student_id = ?, school_id = ?, party_name = ?,
             total_debit = ?, total_credit = ?, description = ?, related_module = ?, related_id = ?,
             total_amount = ?, method = ?, statement = ?, approved_by = ?, approval_status = 'approved',
             adjustment_reason = ?, updated_at = NOW()
         WHERE id = ?"
    )->execute([
        $data['voucher_date'],
        $data['student_id'] ?: null,
        $data['school_id'] ?: null,
        $data['party_name'] ?: null,
        $totalDebit,
        $totalCredit,
        $data['statement'],
        $data['related_module'],
        $data['related_id'] ?: null,
        $data['total_amount'],
        $data['method'],
        $data['statement'],
        $data['updated_by'],
        $data['adjustment_reason'] ?: null,
        $voucherId,
    ]);

    $entryStatement = $pdo->prepare(
        "INSERT INTO voucher_entries (voucher_id, account_id, debit, credit, description, statement, created_at)
         VALUES (?, ?, ?, ?, ?, ?, NOW())"
    );
    $movementStatement = $pdo->prepare(
        "INSERT INTO financial_movements
        (movement_date, type, reference_type, reference_id, student_id, account_id, debit, credit, description, created_by, created_at)
         VALUES (?, ?, 'vouchers', ?, ?, ?, ?, ?, ?, ?, NOW())"
    );
    foreach ($entries as $entry) {
        $entryStatement->execute([
            $voucherId,
            $entry['account_id'],
            $entry['debit'],
            $entry['credit'],
            $entry['statement'],
            $entry['statement'],
        ]);
        $movementStatement->execute([
            $data['voucher_date'],
            $data['type'],
            $voucherId,
            $data['student_id'] ?: null,
            $entry['account_id'],
            $entry['debit'],
            $entry['credit'],
            $entry['statement'],
            $data['organized_by'],
        ]);
    }

    $settlementEffects = [];
    if (!empty($data['student_settlement'])) {
        $settlementEffects = apply_student_settlement_effect($pdo, $voucherId, $data['student_settlement']);
    }
    record_school_cashbox_from_entries($pdo, [
        'school_id' => $data['school_id'] ?: null,
        'student_id' => $data['student_id'] ?: null,
        'movement_date' => $data['voucher_date'],
        'source_type' => 'voucher',
        'source_id' => $voucherId,
        'voucher_id' => $voucherId,
        'description' => $data['statement'],
        'created_by' => $data['organized_by'],
    ], $entries);

    return $settlementEffects;
}

$lockedVoucherType = defined('VOUCHER_LOCK_TYPE') ? voucher_allowed_type((string) VOUCHER_LOCK_TYPE) : '';

if ($_SERVER['REQUEST_METHOD'] === 'GET' && $lockedVoucherType === '') {
    $requestedType = voucher_allowed_type($_GET['type'] ?? '');
    if ($requestedType !== '') {
        $query = $_GET;
        unset($query['type']);
        redirect(voucher_type_path($requestedType) . ($query ? '?' . http_build_query($query) : ''));
    }

    redirect(voucher_type_path('payment'));
}

function voucher_view_permissions(string $type): array
{
    if ($type === 'journal') {
        return ['vouchers.journal.view'];
    }

    return ['vouchers.' . $type . '.view'];
}

function voucher_create_permissions(string $type): array
{
    return ['vouchers.' . $type . '.create'];
}

if ($lockedVoucherType !== '') {
    require_voucher_action($lockedVoucherType, 'view');
}

$selectedType = $lockedVoucherType ?: voucher_allowed_type($_GET['type'] ?? '');
$modalType = $selectedType ?: 'payment';

// Manual receipts and payments pass through this controlled clearing account.
// Student payments keep their own receivables accounting workflow.
ensure_system_account($pdo, '6030');

$voucherPageUser = current_user($pdo);
$accounts = fetch_all(
    $pdo,
    "SELECT accounts.*, account_types.name AS type_name, account_types.normal_balance
     FROM accounts
     INNER JOIN account_types ON account_types.id = accounts.account_type_id
     WHERE accounts.deleted_at IS NULL
       AND accounts.status = 'active'
     ORDER BY accounts.code"
);
if (!is_system_administrator($voucherPageUser)) {
    $voucherPageUserId = (int) ($voucherPageUser['id'] ?? 0);
    $accounts = array_values(array_filter(
        $accounts,
        static function (array $account) use ($voucherPageUserId): bool {
            $cashboxAccount = user_cashbox_account_metadata_from_code((string) ($account['code'] ?? ''));
            return !$cashboxAccount || (int) $cashboxAccount['user_id'] === $voucherPageUserId;
        }
    ));
}
$accountIds = array_map(static fn(array $account): int => (int) $account['id'], $accounts);
$accountsByCode = [];
$accountBalances = [];
$movementBalancesByAccount = [];
$needsAccountBalances = $_SERVER['REQUEST_METHOD'] === 'POST'
    && voucher_allowed_type($_POST['type'] ?? '') === 'journal';
if ($needsAccountBalances) {
    $movementBalanceRows = fetch_all(
        $pdo,
        "SELECT account_id, COALESCE(SUM(debit), 0) AS total_debit, COALESCE(SUM(credit), 0) AS total_credit
         FROM financial_movements
         WHERE deleted_at IS NULL
           AND account_id IS NOT NULL
         GROUP BY account_id"
    );
    foreach ($movementBalanceRows as $movementBalanceRow) {
        $movementBalancesByAccount[(int) $movementBalanceRow['account_id']] = [
            'debit' => (float) $movementBalanceRow['total_debit'],
            'credit' => (float) $movementBalanceRow['total_credit'],
        ];
    }
}
foreach ($accounts as $account) {
    $accountsByCode[$account['code']] = (int) $account['id'];
    $movementBalance = $movementBalancesByAccount[(int) $account['id']] ?? ['debit' => 0.0, 'credit' => 0.0];
    $accountBalance = (string) $account['normal_balance'] === 'credit'
        ? $movementBalance['credit'] - $movementBalance['debit']
        : $movementBalance['debit'] - $movementBalance['credit'];
    $accountBalances[(int) $account['id']] = [
        'id' => (int) $account['id'],
        'code' => $account['code'],
        'name' => $account['name'],
        'balance' => $accountBalance,
    ];
}

$defaultAccounts = [
    'cash' => $accountsByCode['1000'] ?? 0,
    'bank' => $accountsByCode['1010'] ?? 0,
    'card_collection' => $accountsByCode['1020'] ?? 0,
    'pos' => $accountsByCode['1020'] ?? 0,
    'revenue' => $accountsByCode['4100'] ?? ($accountsByCode['4000'] ?? 0),
    'expense' => $accountsByCode['5000'] ?? 0,
    'discount' => $accountsByCode['5100'] ?? 0,
    'exemption' => $accountsByCode['5200'] ?? 0,
    'receivable' => $accountsByCode['1200'] ?? 0,
    'other' => $accountsByCode['6030'] ?? 0,
];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    require_csrf();

    if (($_POST['action'] ?? '') === 'update_voucher') {
        require_system_administrator();
        $voucherId = (int) ($_POST['voucher_id'] ?? 0);
        try {
            $pdo->beginTransaction();
            $voucher = fetch_one(
                $pdo,
                "SELECT * FROM vouchers
                 WHERE id = ? AND deleted_at IS NULL
                 FOR UPDATE",
                [$voucherId]
            );
            if (!$voucher || !in_array((string) $voucher['type'], ['payment', 'receipt', 'adjustment'], true)) {
                throw new RuntimeException('السند المطلوب غير موجود أو غير قابل للتعديل.');
            }
            $type = (string) $voucher['type'];
            if ($lockedVoucherType !== '' && $type !== $lockedVoucherType) {
                throw new RuntimeException('السند لا يتبع هذه الصفحة.');
            }
            if ((string) $voucher['status'] !== 'posted') {
                throw new RuntimeException('لا يمكن تعديل سند ملغى أو غير مرحل.');
            }
            if (!empty($voucher['payment_id']) || (string) ($voucher['related_module'] ?? '') === 'payments') {
                throw new RuntimeException('سند القبض المرتبط بمدفوعة طالب يُعدّل من موديول المدفوعات فقط.');
            }
            if ($type !== 'adjustment'
                && !in_array((string) ($voucher['related_module'] ?? ''), ['', 'vouchers'], true)) {
                throw new RuntimeException('لا يمكن تعديل سند آلي مرتبط بعملية أخرى.');
            }
            if ($type === 'adjustment'
                && !in_array((string) ($voucher['related_module'] ?? ''), ['', 'vouchers', 'student_settlements'], true)) {
                throw new RuntimeException('لا يمكن تعديل سند تسوية آلي مرتبط بعملية أخرى.');
            }

            $voucherDate = clean_string($_POST['voucher_date'] ?? '');
            $dateObject = DateTimeImmutable::createFromFormat('!Y-m-d', $voucherDate);
            if (!$dateObject || $dateObject->format('Y-m-d') !== $voucherDate) {
                throw new RuntimeException('تاريخ السند غير صحيح.');
            }
            assert_financial_period_is_open($pdo, (string) $voucher['voucher_date']);
            assert_financial_period_is_open($pdo, $voucherDate);
            $statementText = clean_string($_POST['statement'] ?? '');
            if ($statementText === '') {
                throw new RuntimeException('البيان مطلوب.');
            }

            $oldEntries = fetch_all(
                $pdo,
                "SELECT voucher_entries.*, accounts.code AS account_code, accounts.name AS account_name
                 FROM voucher_entries
                 LEFT JOIN accounts ON accounts.id = voucher_entries.account_id
                 WHERE voucher_entries.voucher_id = ?
                   AND voucher_entries.deleted_at IS NULL
                 ORDER BY voucher_entries.id
                 FOR UPDATE",
                [$voucherId]
            );
            if ($type === 'adjustment') {
                reverse_student_settlement_effect($pdo, $voucherId);
            }
            $pdo->prepare(
                "UPDATE voucher_entries
                 SET deleted_at = NOW(), updated_at = NOW()
                 WHERE voucher_id = ? AND deleted_at IS NULL"
            )->execute([$voucherId]);
            $pdo->prepare(
                "UPDATE financial_movements
                 SET deleted_at = NOW(), updated_at = NOW()
                 WHERE reference_type = 'vouchers' AND reference_id = ? AND deleted_at IS NULL"
            )->execute([$voucherId]);
            clear_school_cashbox_movements($pdo, 'voucher', $voucherId);

            $editor = current_user($pdo);
            $editorId = (int) ($editor['id'] ?? $_SESSION['user_id'] ?? 0);
            $organizedBy = (int) ($voucher['organized_by'] ?? $voucher['created_by'] ?? $editorId);
            $operatorCashAccountId = ensure_user_cashbox_account($pdo, $organizedBy, 'cash', $editorId);
            $operatorPosAccountId = ensure_user_cashbox_account($pdo, $organizedBy, 'pos', $editorId);
            $schoolId = (int) ($_POST['school_id'] ?? 0);
            $schoolName = $schoolId > 0
                ? (string) fetch_value($pdo, "SELECT name FROM schools WHERE id = ? AND deleted_at IS NULL", [$schoolId], '')
                : '';
            $partyName = clean_string($_POST['party_name'] ?? '');
            $method = (string) ($_POST['method'] ?? 'cash');
            $studentId = 0;
            $adjustmentReason = '';
            $studentSettlement = null;
            $entries = [];
            $amount = 0.0;

            if ($type === 'payment') {
                $amount = voucher_positive_amount($_POST['amount'] ?? 0, 'مبلغ سند الصرف');
                if ($schoolId <= 0 || $schoolName === '') {
                    throw new RuntimeException('اختر المدرسة لسند الصرف.');
                }
                if (empty($defaultAccounts['other']) || $operatorCashAccountId <= 0) {
                    throw new RuntimeException('الحسابات الأساسية لسند الصرف غير مكتملة.');
                }
                if ($amount > cashbox_user_balance($pdo, $organizedBy, 'cash') + 0.001) {
                    throw new RuntimeException('مبلغ سند الصرف أكبر من رصيد صندوق الموظف المنظم.');
                }
                $method = 'cash';
                $partyName = $partyName ?: 'مصروفات ' . $schoolName;
                $entries[] = voucher_make_entry($defaultAccounts['other'], $amount, 0, 'حساب وسيط - ' . $statementText);
                $entries[] = voucher_make_entry($operatorCashAccountId, 0, $amount, 'صرف من صندوق الموظف - ' . $statementText);
            } elseif ($type === 'receipt') {
                $amount = voucher_positive_amount($_POST['amount'] ?? 0, 'مبلغ سند القبض');
                if ($schoolId <= 0 || $schoolName === '') {
                    throw new RuntimeException('اختر المدرسة لسند القبض.');
                }
                if (!in_array($method, ['cash', 'bank_transfer'], true)) {
                    throw new RuntimeException('طريقة الدفع غير صحيحة.');
                }
                $debitAccountId = $method === 'bank_transfer' ? $operatorPosAccountId : $operatorCashAccountId;
                if ($debitAccountId <= 0 || empty($defaultAccounts['other'])) {
                    throw new RuntimeException('الحسابات الأساسية لسند القبض غير مكتملة.');
                }
                $partyName = $partyName ?: 'قبض لصالح ' . $schoolName;
                $entries[] = voucher_make_entry($debitAccountId, $amount, 0, 'قبض مبلغ - ' . $statementText);
                $entries[] = voucher_make_entry($defaultAccounts['other'], 0, $amount, 'حساب وسيط - ' . $statementText);
            } else {
                $studentId = (int) ($_POST['student_id'] ?? 0);
                $studentRecord = fetch_one(
                    $pdo,
                    "SELECT id, full_name, school_id
                     FROM students
                     WHERE id = ? AND deleted_at IS NULL
                     FOR UPDATE",
                    [$studentId]
                );
                if (!$studentRecord) {
                    throw new RuntimeException('اختر الطالب لسند التسوية.');
                }
                $schoolId = (int) $studentRecord['school_id'];
                $partyName = $partyName ?: (string) $studentRecord['full_name'];
                $openBalance = (float) fetch_value(
                    $pdo,
                    "SELECT COALESCE(SUM(remaining_amount), 0)
                     FROM installments
                     WHERE student_id = ? AND deleted_at IS NULL
                       AND remaining_amount > 0 AND status NOT IN ('void', 'full_exempt')",
                    [$studentId],
                    0
                );
                if ($openBalance <= 0.001) {
                    throw new RuntimeException('لا توجد ذمة متبقية على الطالب لإجراء التسوية.');
                }
                $adjustmentKind = ($_POST['adjustment_kind'] ?? '') === 'full' ? 'full' : 'partial';
                $amount = $adjustmentKind === 'full'
                    ? $openBalance
                    : voucher_positive_amount($_POST['settlement_amount'] ?? 0, 'مبلغ التسوية');
                if ($amount > $openBalance + 0.001) {
                    throw new RuntimeException('مبلغ التسوية أكبر من المتبقي بذمة الطالب.');
                }
                if (empty($defaultAccounts['exemption'])) {
                    throw new RuntimeException('حساب الإعفاءات الدراسية غير موجود.');
                }
                $adjustmentReason = ($adjustmentKind === 'full' ? 'إعفاء كامل' : 'إعفاء جزئي')
                    . ' - الذمة قبل التسوية ' . money_iqd($openBalance);
                $entries[] = voucher_make_entry($defaultAccounts['exemption'], $amount, 0, $adjustmentReason);
                $yearAmounts = student_outstanding_amounts_by_year($pdo, $studentId, $amount);
                if (abs(array_sum($yearAmounts) - $amount) > 0.001) {
                    throw new RuntimeException('تعذر تحديد حساب ذمم السنة الدراسية للتسوية.');
                }
                foreach ($yearAmounts as $academicYearId => $yearAmount) {
                    $entries[] = voucher_make_entry(
                        student_receivables_account_id((int) $academicYearId, $pdo),
                        0,
                        $yearAmount,
                        'إطفاء ذمم الطالب - ' . $statementText
                    );
                }
                $method = 'other';
                $studentSettlement = [
                    'student_id' => $studentId,
                    'kind' => $adjustmentKind,
                    'amount' => $amount,
                    'reason' => $statementText,
                    'created_by' => $editorId,
                ];
            }

            $settlementEffects = voucher_replace_manual_effects($pdo, $voucherId, [
                'type' => $type,
                'voucher_date' => $voucherDate,
                'school_id' => $schoolId,
                'student_id' => $studentId,
                'party_name' => $partyName,
                'total_amount' => $amount,
                'method' => $method,
                'statement' => $statementText,
                'organized_by' => $organizedBy,
                'updated_by' => $editorId,
                'adjustment_reason' => $adjustmentReason,
                'related_module' => $studentSettlement ? 'student_settlements' : 'vouchers',
                'related_id' => $studentSettlement ? $studentId : null,
                'student_settlement' => $studentSettlement,
            ], $entries);

            log_audit($pdo, 'update_voucher', 'vouchers', $voucherId, [
                'voucher' => $voucher,
                'entries' => $oldEntries,
            ], [
                'type' => $type,
                'voucher_date' => $voucherDate,
                'school_id' => $schoolId,
                'student_id' => $studentId ?: null,
                'party_name' => $partyName,
                'amount' => $amount,
                'method' => $method,
                'statement' => $statementText,
                'entries' => $entries,
                'settlement_effects' => $settlementEffects,
                'updated_by' => $editorId,
            ]);
            invalidate_financial_ui_cache();
            $pdo->commit();
            set_flash('success', 'تم تعديل ' . voucher_type_label($type) . ' وتحديث أثره المحاسبي بنجاح.');
            redirect(voucher_type_path($type));
        } catch (Throwable $exception) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            set_flash('danger', 'تعذر تعديل السند: ' . safe_exception_message($exception));
            redirect($lockedVoucherType ? voucher_type_path($lockedVoucherType) : 'modules/vouchers/index.php');
        }
    }

    if (($_POST['action'] ?? '') === 'create_voucher') {
        try {
            $type = $lockedVoucherType ?: voucher_allowed_type($_POST['type'] ?? '');
            if ($type === '') {
                throw new RuntimeException('نوع السند غير صحيح.');
            }
            require_voucher_action($type, 'create');

            $statementText = clean_string($_POST['statement'] ?? '');
            if ($statementText === '') {
                throw new RuntimeException('البيان مطلوب.');
            }

            $voucherDate = $_POST['voucher_date'] ?: date('Y-m-d');
            $schoolId = !empty($_POST['school_id']) ? (int) $_POST['school_id'] : null;
            $studentId = !empty($_POST['student_id']) ? (int) $_POST['student_id'] : null;
            $currentVoucherUser = current_user($pdo);
            if ($schoolId && !cashbox_user_can_access_school($pdo, $schoolId, $currentVoucherUser)) {
                throw new RuntimeException('لا تملك صلاحية إنشاء سند لهذه المدرسة.');
            }
            if ($studentId && !cashbox_user_can_access_student($pdo, $studentId, $currentVoucherUser)) {
                throw new RuntimeException('لا تملك صلاحية إنشاء سند لهذا الطالب.');
            }
            // سندا القبض والصرف يؤثران حصراً في صندوق المستخدم الذي نفذ العملية.
            $isPersonalCashboxVoucher = in_array($type, ['payment', 'receipt'], true);
            $organizedBy = resolve_financial_operator_user_id(
                $pdo,
                $isPersonalCashboxVoucher ? null : ($_POST['employee_id'] ?? null),
                $currentVoucherUser,
                !$isPersonalCashboxVoucher
            );
            $operatorCashAccountId = ensure_user_cashbox_account($pdo, $organizedBy, 'cash', (int) ($currentVoucherUser['id'] ?? 0));
            $operatorPosAccountId = ensure_user_cashbox_account($pdo, $organizedBy, 'pos', (int) ($currentVoucherUser['id'] ?? 0));
            $method = in_array($_POST['method'] ?? 'cash', ['cash', 'bank_transfer'], true) ? $_POST['method'] : 'cash';
            $entries = [];
            $amount = 0.0;
            $partyName = clean_string($_POST['party_name'] ?? '');
            $adjustmentReason = '';
            $studentSettlement = null;
            $schoolName = $schoolId ? (string) fetch_value($pdo, "SELECT name FROM schools WHERE id = ? AND deleted_at IS NULL", [$schoolId], '') : '';
            $studentRecord = $studentId ? fetch_one(
                $pdo,
                "SELECT id, full_name, school_id FROM students WHERE id = ? AND deleted_at IS NULL",
                [$studentId]
            ) : null;
            $studentName = $studentRecord['full_name'] ?? '';

            if ($type === 'payment') {
                $amount = voucher_positive_amount($_POST['amount'] ?? 0, 'مبلغ سند الصرف');
                if (!$schoolId || $schoolName === '') {
                    throw new RuntimeException('اختر المدرسة لسند الصرف.');
                }
                if (empty($defaultAccounts['other']) || $operatorCashAccountId <= 0) {
                    throw new RuntimeException('الحسابات الأساسية لسند الصرف غير مكتملة.');
                }
                $cashBalance = cashbox_user_balance($pdo, $organizedBy, 'cash');
                if ($amount > $cashBalance + 0.001) {
                    throw new RuntimeException('مبلغ سند الصرف أكبر من رصيد صندوق النقد الخاص بالمستخدم الحالي.');
                }
                $partyName = $partyName ?: ($schoolName ? 'مصروفات ' . $schoolName : 'مصروف تشغيلي');
                $entries[] = voucher_make_entry($defaultAccounts['other'], $amount, 0, 'حساب وسيط - ' . $statementText);
                $entries[] = voucher_make_entry($operatorCashAccountId, 0, $amount, 'صرف من صندوق ' . ($currentVoucherUser['name'] ?? '') . ' - ' . $statementText);
            }

            if ($type === 'receipt') {
                $amount = voucher_positive_amount($_POST['amount'] ?? 0, 'مبلغ سند القبض');
                if (!$schoolId || $schoolName === '') {
                    throw new RuntimeException('اختر المدرسة لسند القبض.');
                }
                $debitAccount = $method === 'bank_transfer' ? $operatorPosAccountId : $operatorCashAccountId;
                if (empty($debitAccount) || empty($defaultAccounts['other'])) {
                    throw new RuntimeException('الحسابات الأساسية لسند القبض غير مكتملة.');
                }
                $partyName = $partyName ?: ($schoolName ? 'قبض لصالح ' . $schoolName : 'قبض عام');
                $entries[] = voucher_make_entry($debitAccount, $amount, 0, 'قبض مبلغ - ' . $statementText);
                $entries[] = voucher_make_entry($defaultAccounts['other'], 0, $amount, 'حساب وسيط - ' . $statementText);
            }

            if ($type === 'adjustment') {
                if (!$studentId || !$studentRecord) {
                    throw new RuntimeException('اختر الطالب لسند التسوية.');
                }
                $studentOpenBalance = (float) fetch_value(
                    $pdo,
                    "SELECT COALESCE(SUM(remaining_amount), 0)
                     FROM installments
                     WHERE student_id = ?
                       AND deleted_at IS NULL
                       AND remaining_amount > 0
                       AND status NOT IN ('void', 'full_exempt')",
                    [$studentId],
                    0
                );
                if ($studentOpenBalance <= 0.001) {
                    throw new RuntimeException('لا توجد ذمة متبقية على الطالب لإجراء التسوية.');
                }

                $adjustmentKind = ($_POST['adjustment_kind'] ?? '') === 'full' ? 'full' : 'partial';
                $settlementRaw = $_POST['settlement_amount'] ?? '';
                $amount = $adjustmentKind === 'full'
                    ? $studentOpenBalance
                    : voucher_positive_amount($settlementRaw, 'مبلغ التسوية');
                if ($amount > $studentOpenBalance + 0.001) {
                    throw new RuntimeException('مبلغ التسوية أكبر من المتبقي بذمة الطالب.');
                }

                $schoolId = (int) $studentRecord['school_id'];
                $schoolName = (string) fetch_value($pdo, "SELECT name FROM schools WHERE id = ? AND deleted_at IS NULL", [$schoolId], '');
                $adjustmentAccount = $defaultAccounts['exemption'];
                if (empty($adjustmentAccount) || empty($defaultAccounts['receivable'])) {
                    throw new RuntimeException('حسابات التسوية الأساسية غير مكتملة.');
                }
                $partyName = $partyName ?: $studentName;
                $adjustmentLabel = $adjustmentKind === 'full' ? 'إعفاء كامل من المتبقي' : 'إعفاء جزئي من المتبقي';
                $adjustmentReason = $adjustmentLabel . ' - الذمة قبل التسوية ' . money_iqd($studentOpenBalance);
                $entries[] = voucher_make_entry($adjustmentAccount, $amount, 0, $adjustmentReason);
                $settlementYearAmounts = student_outstanding_amounts_by_year($pdo, $studentId, $amount);
                if (abs(array_sum($settlementYearAmounts) - $amount) > 0.001) {
                    throw new RuntimeException('تعذر تحديد السنة الدراسية للأقساط المراد تسويتها.');
                }
                foreach ($settlementYearAmounts as $academicYearId => $yearAmount) {
                    $entries[] = voucher_make_entry(
                        student_receivables_account_id((int) $academicYearId, $pdo),
                        0,
                        $yearAmount,
                        'إطفاء ذمم الطالب - ' . $statementText
                    );
                }
                $studentSettlement = [
                    'student_id' => $studentId,
                    'kind' => $adjustmentKind,
                    'amount' => $amount,
                    'reason' => $statementText,
                    'created_by' => $organizedBy,
                ];
            }

            if ($type === 'journal') {
                $sourceAccountId = (int) ($_POST['source_account_id'] ?? 0);
                if ($sourceAccountId === (int) ($defaultAccounts['cash'] ?? 0)) {
                    $sourceAccountId = $operatorCashAccountId;
                } elseif ($sourceAccountId === (int) ($defaultAccounts['pos'] ?? 0)) {
                    $sourceAccountId = $operatorPosAccountId;
                }
                if (!voucher_account_exists($accountIds, $sourceAccountId)) {
                    throw new RuntimeException('اختر حساب الإرسال.');
                }
                $sourceOwner = user_cashbox_account_metadata($pdo, $sourceAccountId);
                if (
                    $sourceOwner
                    && !is_system_administrator($currentVoucherUser)
                    && (int) $sourceOwner['user_id'] !== $organizedBy
                ) {
                    throw new RuntimeException('لا يمكنك إجراء حركة على صندوق مستخدم آخر.');
                }
                $receivers = [];
                foreach ((array) ($_POST['receive_account_id'] ?? []) as $index => $receiveAccountId) {
                    $receiveAccountId = (int) $receiveAccountId;
                    $lineAmountRaw = $_POST['receive_amount'][$index] ?? '';
                    if ($receiveAccountId <= 0 && trim((string) $lineAmountRaw) === '') {
                        continue;
                    }
                    $lineAmount = voucher_positive_amount($lineAmountRaw, 'مبلغ حساب الاستلام');
                    if ($receiveAccountId === (int) ($defaultAccounts['cash'] ?? 0)) {
                        $receiveAccountId = $operatorCashAccountId;
                    } elseif ($receiveAccountId === (int) ($defaultAccounts['pos'] ?? 0)) {
                        $receiveAccountId = $operatorPosAccountId;
                    }
                    if (!voucher_account_exists($accountIds, $receiveAccountId)) {
                        throw new RuntimeException('يوجد حساب استلام غير صحيح.');
                    }
                    $receiverOwner = user_cashbox_account_metadata($pdo, $receiveAccountId);
                    if (
                        $receiverOwner
                        && !is_system_administrator($currentVoucherUser)
                        && (int) $receiverOwner['user_id'] !== $organizedBy
                    ) {
                        throw new RuntimeException('لا يمكنك إجراء حركة على صندوق مستخدم آخر.');
                    }
                    if ($receiveAccountId === $sourceAccountId) {
                        throw new RuntimeException('لا يمكن أن يكون حساب الإرسال والاستلام نفس الحساب.');
                    }
                    $receivers[] = ['account_id' => $receiveAccountId, 'amount' => $lineAmount];
                }
                $amount = array_sum(array_map(static fn(array $row): float => (float) $row['amount'], $receivers));
                if ($amount <= 0 || !$receivers) {
                    throw new RuntimeException('أدخل حساب استلام واحد على الأقل مع مبلغ.');
                }
                $trackedCashboxAccounts = array_values(array_filter([
                    $operatorCashAccountId,
                    $operatorPosAccountId,
                    (int) ($defaultAccounts['bank'] ?? 0),
                ]));
                $journalTouchesCashbox = in_array($sourceAccountId, $trackedCashboxAccounts, true)
                    || array_reduce(
                        $receivers,
                        static fn(bool $carry, array $receiver): bool => $carry || in_array((int) $receiver['account_id'], $trackedCashboxAccounts, true),
                        false
                    );
                if ($journalTouchesCashbox && (!$schoolId || $schoolName === '')) {
                    throw new RuntimeException('اختر المدرسة حتى يتم تسجيل حركة صندوق المدرسة.');
                }
                $sourceCashboxType = '';
                $sourceCashboxMetadata = user_cashbox_account_metadata($pdo, $sourceAccountId);
                if ($sourceCashboxMetadata) {
                    $sourceCashboxType = (string) $sourceCashboxMetadata['cashbox_type'];
                } elseif ($sourceAccountId === (int) ($defaultAccounts['bank'] ?? 0)) {
                    $sourceCashboxType = 'pos';
                }
                $sourceBalance = (float) ($accountBalances[$sourceAccountId]['balance'] ?? 0);
                if ($sourceCashboxMetadata) {
                    $sourceBalance = cashbox_user_balance(
                        $pdo,
                        (int) $sourceCashboxMetadata['user_id'],
                        (string) $sourceCashboxMetadata['cashbox_type']
                    );
                }
                if ($amount > $sourceBalance + 0.001) {
                    throw new RuntimeException('مجموع مبالغ الاستلام أكبر من رصيد حساب الإرسال لهذه المدرسة.');
                }
                $partyName = $partyName ?: ('من حساب ' . ($accountBalances[$sourceAccountId]['name'] ?? '-'));
                foreach ($receivers as $receiver) {
                    $entries[] = voucher_make_entry((int) $receiver['account_id'], (float) $receiver['amount'], 0, 'استلام من حساب الإرسال - ' . $statementText);
                }
                $entries[] = voucher_make_entry($sourceAccountId, 0, $amount, 'إرسال إلى الحسابات المحددة - ' . $statementText);
            }

            $voucherId = voucher_save($pdo, [
                'type' => $type,
                'voucher_date' => $voucherDate,
                'school_id' => $schoolId,
                'student_id' => $studentId,
                'party_name' => $partyName,
                'total_amount' => $amount,
                'method' => $method,
                'statement' => $statementText,
                'organized_by' => $organizedBy,
                'adjustment_reason' => $adjustmentReason,
                'related_module' => $studentSettlement ? 'student_settlements' : 'vouchers',
                'related_id' => $studentSettlement ? $studentId : null,
                'student_settlement' => $studentSettlement,
            ], $entries);

            if (!empty($_POST['print_after'])) {
                redirect('modules/vouchers/print.php?id=' . $voucherId . '&autoprint=1');
            }
            set_flash('success', 'تم حفظ ' . voucher_type_label($type) . ' بنجاح.');
            redirect(voucher_type_path($type));
        } catch (Throwable $exception) {
            set_flash('danger', 'تعذر حفظ السند: ' . safe_exception_message($exception));
            $type = $lockedVoucherType ?: voucher_allowed_type($_POST['type'] ?? '');
            redirect(voucher_type_path($type));
        }
    }

    if (($_POST['action'] ?? '') === 'void_voucher') {
        require_with_manage('vouchers.cancel', 'vouchers.manage');
        $voucher = fetch_one($pdo, "SELECT * FROM vouchers WHERE id = ? AND deleted_at IS NULL", [(int) $_POST['voucher_id']]);
        if ($voucher) {
            require_voucher_action(voucher_allowed_type((string) $voucher['type']), 'view');
            if ($lockedVoucherType !== '' && voucher_allowed_type((string) $voucher['type']) !== $lockedVoucherType) {
                set_flash('danger', 'هذا السند لا يتبع هذه الصفحة.');
                redirect(voucher_type_path($lockedVoucherType));
            }
            if (!empty($voucher['payment_id']) || $voucher['related_module'] === 'payments') {
                set_flash('danger', 'لا يمكن إلغاء سند قبض مرتبط بمدفوعة من صفحة السندات. يجب إلغاء المدفوعة لإنشاء قيد عكسي.');
                redirect(voucher_type_path((string) $voucher['type']));
            }
            $pdo->beginTransaction();
            try {
                $pdo->prepare("UPDATE vouchers SET status = 'void', deleted_at = NOW(), updated_at = NOW() WHERE id = ?")->execute([(int) $_POST['voucher_id']]);
                $pdo->prepare("UPDATE financial_movements SET deleted_at = NOW(), updated_at = NOW() WHERE reference_type = 'vouchers' AND reference_id = ? AND deleted_at IS NULL")->execute([(int) $_POST['voucher_id']]);
                clear_school_cashbox_movements($pdo, 'voucher', (int) $_POST['voucher_id']);
                if ((string) $voucher['related_module'] === 'student_settlements') {
                    reverse_student_settlement_effect($pdo, (int) $_POST['voucher_id']);
                }
                log_audit($pdo, 'soft_delete', 'vouchers', (int) $_POST['voucher_id'], $voucher, null);
                $pdo->commit();
            } catch (Throwable $exception) {
                if ($pdo->inTransaction()) {
                    $pdo->rollBack();
                }
                throw $exception;
            }
            set_flash('success', 'تم إلغاء السند منطقياً.');
            redirect(voucher_type_path((string) $voucher['type']));
        }
        redirect($lockedVoucherType ? voucher_type_path($lockedVoucherType) : 'modules/vouchers/index.php');
    }
}

$currentVoucherUser = current_user($pdo);
$schools = cashbox_visible_schools($pdo, $currentVoucherUser);
$students = [];
$studentOutstandingBalances = [];
if ($modalType === 'adjustment') {
    [$voucherStudentScopeSql, $voucherStudentScopeParams] = cashbox_scope_sql($pdo, 'students.school_id', $currentVoucherUser);
    $students = fetch_all(
        $pdo,
        "SELECT students.id, students.student_code, students.full_name, students.school_id
         FROM students
         WHERE students.deleted_at IS NULL
         " . $voucherStudentScopeSql . "
         ORDER BY students.full_name",
        $voucherStudentScopeParams
    );
    $studentOutstandingRows = fetch_all(
        $pdo,
        "SELECT installments.student_id, COALESCE(SUM(installments.remaining_amount), 0) AS remaining_amount
         FROM installments
         INNER JOIN students ON students.id = installments.student_id
         WHERE installments.deleted_at IS NULL
           AND installments.remaining_amount > 0
           AND installments.status NOT IN ('void', 'full_exempt')
           " . $voucherStudentScopeSql . "
         GROUP BY installments.student_id",
        $voucherStudentScopeParams
    );
    foreach ($studentOutstandingRows as $row) {
        $studentOutstandingBalances[(int) $row['student_id']] = (float) $row['remaining_amount'];
    }
}
$users = fetch_all($pdo, "SELECT id, name FROM users WHERE deleted_at IS NULL AND status = 'active' AND is_hidden = 0 ORDER BY name");

$typeTitle = $selectedType ? voucher_type_label($selectedType) : 'قائمة السندات';
$pageTitle = $selectedType ? $typeTitle : 'السندات';
$breadcrumb = ['السندات', $typeTitle];

[$voucherSchoolScopeSql, $voucherSchoolScopeParams] = cashbox_scope_sql($pdo, 'vouchers.school_id', $currentVoucherUser);
$conditions = ["vouchers.deleted_at IS NULL" . $voucherSchoolScopeSql];
$params = $voucherSchoolScopeParams;
if ($selectedType !== '') {
    $conditions[] = "vouchers.type = ?";
    $params[] = $selectedType;
}
if (!empty($_GET['voucher_number'])) {
    $conditions[] = "vouchers.voucher_number LIKE ?";
    $params[] = '%' . clean_string($_GET['voucher_number']) . '%';
}
$amountSearch = normalize_amount($_GET['amount'] ?? 0);
if ($amountSearch > 0) {
    $conditions[] = "ABS(vouchers.total_amount - ?) < 0.001";
    $params[] = $amountSearch;
}
if (!empty($_GET['date_from'])) {
    $conditions[] = "vouchers.voucher_date >= ?";
    $params[] = $_GET['date_from'];
}
if (!empty($_GET['date_to'])) {
    $conditions[] = "vouchers.voucher_date <= ?";
    $params[] = $_GET['date_to'];
}
if (!empty($_GET['statement'])) {
    $conditions[] = "(vouchers.statement LIKE ? OR vouchers.description LIKE ? OR vouchers.party_name LIKE ?)";
    $term = '%' . clean_string($_GET['statement']) . '%';
    array_push($params, $term, $term, $term);
}
if (!empty($_GET['school_id'])) {
    $conditions[] = "vouchers.school_id = ?";
    $params[] = (int) $_GET['school_id'];
}
if (!empty($_GET['method'])) {
    $conditions[] = "vouchers.method = ?";
    $params[] = $_GET['method'];
}
if (!empty($_GET['employee_id'])) {
    $conditions[] = "vouchers.organized_by = ?";
    $params[] = (int) $_GET['employee_id'];
}
if (!empty($_GET['status'])) {
    $conditions[] = "vouchers.status = ?";
    $params[] = $_GET['status'];
}

$voucherWhereSql = implode(' AND ', $conditions);
$voucherPerPage = 30;
$voucherTotal = (int) fetch_value(
    $pdo,
    "SELECT COUNT(*) FROM vouchers WHERE {$voucherWhereSql}",
    $params,
    0
);
$voucherTotalPages = max(1, (int) ceil($voucherTotal / $voucherPerPage));
$voucherCurrentPage = max(1, min((int) ($_GET['page'] ?? 1), $voucherTotalPages));
$voucherOffset = ($voucherCurrentPage - 1) * $voucherPerPage;

$vouchers = fetch_all(
    $pdo,
    "SELECT vouchers.*, users.name AS organizer, students.full_name AS student_name,
            payments.payment_code, receipts.receipt_number, schools.name AS school_name,
            (
                SELECT exemptions.exemption_type
                FROM exemptions
                WHERE exemptions.voucher_id = vouchers.id
                  AND exemptions.status = 'approved'
                  AND exemptions.deleted_at IS NULL
                ORDER BY exemptions.id
                LIMIT 1
            ) AS adjustment_kind
     FROM vouchers
     INNER JOIN users ON users.id = vouchers.organized_by
     LEFT JOIN students ON students.id = vouchers.student_id
     LEFT JOIN payments ON payments.id = vouchers.payment_id
     LEFT JOIN receipts ON receipts.id = payments.receipt_id
     LEFT JOIN schools ON schools.id = vouchers.school_id
     WHERE {$voucherWhereSql}
     ORDER BY vouchers.voucher_date DESC, vouchers.id DESC
     LIMIT {$voucherPerPage} OFFSET {$voucherOffset}",
    $params
);

$addButtonText = [
    'payment' => 'إضافة سند صرف جديد',
    'receipt' => 'سند قبض جديد',
    'adjustment' => 'سند تسوية جديد',
    'journal' => 'إضافة سند جديد',
][$modalType] ?? 'إضافة سند جديد';
$canCreateVoucher = $selectedType !== '' && can_voucher_action($selectedType, 'create');
$canPrintVoucher = can_with_manage('vouchers.print', 'vouchers.manage');
$canCancelVoucher = can_with_manage('vouchers.cancel', 'vouchers.manage');
$canEditVoucher = is_system_administrator($currentVoucherUser);

include BASE_PATH . '/includes/header.php';
?>
<section class="vouchers-board">
    <?php if ($lockedVoucherType === ''): ?>
        <div class="voucher-type-tabs">
            <?php foreach (['payment', 'receipt', 'adjustment', 'journal'] as $type): ?>
                <a class="<?= $selectedType === $type ? 'active' : '' ?>" href="<?= url(voucher_type_path($type)) ?>"><?= e(voucher_type_label($type)) ?></a>
            <?php endforeach; ?>
        </div>
    <?php endif; ?>

    <div class="vouchers-searchbar">
        <?php if ($canCreateVoucher): ?><button class="vouchers-add-button" type="button" data-open-modal="voucherModal">
            <span>+</span>
            <?= e($addButtonText) ?>
        </button><?php endif; ?>
        <details class="vouchers-filter-control">
            <summary aria-label="فلترة ذكية">
                <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M4 5h16l-6 7v5l-4 2v-7L4 5Z"/></svg>
            </summary>
            <form class="vouchers-filter-panel" method="get">
                <?php if ($selectedType && $lockedVoucherType === ''): ?><input type="hidden" name="type" value="<?= e($selectedType) ?>"><?php endif; ?>
                <label><span>من تاريخ</span><input type="date" name="date_from" value="<?= e($_GET['date_from'] ?? '') ?>"></label>
                <label><span>إلى تاريخ</span><input type="date" name="date_to" value="<?= e($_GET['date_to'] ?? '') ?>"></label>
                <label><span>البيان</span><input type="search" name="statement" value="<?= e($_GET['statement'] ?? '') ?>" placeholder="كلمة من البيان"></label>
                <label><span>المدرسة</span><select name="school_id"><option value="">كل المدارس</option><?php foreach ($schools as $school): ?><option value="<?= e((string) $school['id']) ?>" <?= (string) ($_GET['school_id'] ?? '') === (string) $school['id'] ? 'selected' : '' ?>><?= e($school['name']) ?></option><?php endforeach; ?></select></label>
                <label><span>طريقة الدفع</span><select name="method"><option value="">الكل</option><option value="cash" <?= ($_GET['method'] ?? '') === 'cash' ? 'selected' : '' ?>>نقد</option><option value="bank_transfer" <?= ($_GET['method'] ?? '') === 'bank_transfer' ? 'selected' : '' ?>>دفع إلكتروني</option></select></label>
                <label><span>الموظف</span><select name="employee_id"><option value="">كل الموظفين</option><?php foreach ($users as $user): ?><option value="<?= e((string) $user['id']) ?>" <?= (string) ($_GET['employee_id'] ?? '') === (string) $user['id'] ? 'selected' : '' ?>><?= e($user['name']) ?></option><?php endforeach; ?></select></label>
                <label><span>حالة السند</span><select name="status"><option value="">الكل</option><option value="posted" <?= ($_GET['status'] ?? '') === 'posted' ? 'selected' : '' ?>>مرحل</option><option value="void" <?= ($_GET['status'] ?? '') === 'void' ? 'selected' : '' ?>>ملغى</option></select></label>
                <div class="vouchers-filter-actions"><button class="btn btn-info btn-sm" type="submit">تطبيق</button><a class="btn btn-light btn-sm" href="<?= url($selectedType ? voucher_type_path($selectedType) : 'modules/vouchers/index.php') ?>">إعادة تعيين</a></div>
            </form>
        </details>
        <form class="vouchers-quick-search" method="get">
            <?php if ($selectedType && $lockedVoucherType === ''): ?><input type="hidden" name="type" value="<?= e($selectedType) ?>"><?php endif; ?>
            <input type="search" name="voucher_number" value="<?= e($_GET['voucher_number'] ?? '') ?>" placeholder="بحث عن رقم السند">
            <input type="search" name="amount" data-money-input value="<?= e($_GET['amount'] ?? '') ?>" placeholder="بحث عن مبلغ">
        </form>
    </div>

    <div class="vouchers-table-wrap">
        <table class="vouchers-table" id="vouchersTable">
            <thead><tr><th>رقم السند</th><th>النوع</th><th>المدرسة</th><th>البيان</th><th>طريقة الدفع</th><th>التاريخ</th><th>الطرف / الطالب</th><th>المبلغ</th><th>الحالة</th><th>الموظف</th><th>إجراءات</th></tr></thead>
            <tbody>
            <?php foreach ($vouchers as $voucher): ?>
                <?php
                $voucherRelatedModule = (string) ($voucher['related_module'] ?? '');
                $voucherIsManual = empty($voucher['payment_id'])
                    && (string) $voucher['status'] === 'posted'
                    && (
                        ((string) $voucher['type'] === 'adjustment'
                            && in_array($voucherRelatedModule, ['', 'vouchers', 'student_settlements'], true))
                        || ((string) $voucher['type'] !== 'adjustment'
                            && in_array($voucherRelatedModule, ['', 'vouchers'], true))
                    );
                $voucherCanBeEdited = $canEditVoucher && $voucherIsManual;
                ?>
                <tr>
                    <td><strong><?= e($voucher['voucher_number']) ?></strong></td>
                    <td><?= e(voucher_type_label($voucher['type'])) ?></td>
                    <td><?= e($voucher['school_name'] ?: '-') ?></td>
                    <td class="voucher-statement-cell"><?= e($voucher['statement'] ?: ($voucher['description'] ?? '-')) ?></td>
                    <td><?= status_badge($voucher['method']) ?></td>
                    <td><?= short_date($voucher['voucher_date']) ?></td>
                    <td><?= e($voucher['party_name'] ?: ($voucher['student_name'] ?? '-')) ?></td>
                    <td><?= money_iqd($voucher['total_amount']) ?></td>
                    <td><?= status_badge($voucher['approval_status']) ?> <?= status_badge($voucher['status']) ?></td>
                    <td><?= e($voucher['organizer']) ?></td>
                    <?php $canActOnVoucher = $canPrintVoucher || $voucherCanBeEdited || ($canCancelVoucher && empty($voucher['payment_id']) && $voucher['related_module'] !== 'payments'); ?>
                    <td class="vouchers-actions-cell">
                        <?php if ($canActOnVoucher): ?>
                        <details class="row-actions" data-row-menu>
                            <summary aria-label="إجراءات السند"><span></span><span></span><span></span></summary>
                            <div class="row-actions-menu">
                                <?php if ($canPrintVoucher): ?><a target="_blank" rel="noopener" href="<?= url('modules/vouchers/print.php?id=' . $voucher['id'] . '&autoprint=1') ?>">طباعة</a><?php endif; ?>
                                <?php if ($voucherCanBeEdited): ?>
                                    <button class="student-action-edit" type="button" data-open-modal="voucherEditModal<?= e((string) $voucher['id']) ?>">تعديل</button>
                                <?php endif; ?>
                                <?php if ($canCancelVoucher && empty($voucher['payment_id']) && $voucher['related_module'] !== 'payments'): ?>
                                    <form method="post" data-confirm="سيتم إلغاء السند منطقياً مع بقاء السجل. هل تريد المتابعة؟">
                                        <?= csrf_field() ?><input type="hidden" name="action" value="void_voucher"><input type="hidden" name="voucher_id" value="<?= e((string) $voucher['id']) ?>">
                                        <button type="submit">إلغاء السند</button>
                                    </form>
                                <?php endif; ?>
                            </div>
                        </details>
                        <?php else: ?>
                            <span class="muted">-</span>
                        <?php endif; ?>
                    </td>
                </tr>
            <?php endforeach; ?>
            <?php if (!$vouchers): ?><tr><td colspan="11"><div class="empty-state">لا توجد سندات مطابقة.</div></td></tr><?php endif; ?>
            </tbody>
        </table>
    </div>
    <?php if ($voucherTotalPages > 1): ?>
        <?php
        $voucherPageQuery = $_GET;
        unset($voucherPageQuery['page']);
        $voucherPageStart = max(1, $voucherCurrentPage - 2);
        $voucherPageEnd = min($voucherTotalPages, $voucherCurrentPage + 2);
        $voucherPageNumbers = array_values(array_unique(array_filter([
            1,
            ...range($voucherPageStart, $voucherPageEnd),
            $voucherTotalPages,
        ], static fn(int $pageNumber): bool => $pageNumber >= 1 && $pageNumber <= $voucherTotalPages)));
        sort($voucherPageNumbers);
        ?>
        <nav class="attendance-report-pagination" aria-label="صفحات السندات">
            <?php $previousVoucherPage = 0; ?>
            <?php foreach ($voucherPageNumbers as $pageNumber): ?>
                <?php if ($previousVoucherPage > 0 && $pageNumber > $previousVoucherPage + 1): ?><span class="pagination-gap">…</span><?php endif; ?>
                <?php $voucherPageUrl = url(($selectedType ? voucher_type_path($selectedType) : 'modules/vouchers/index.php') . '?' . http_build_query(array_merge($voucherPageQuery, ['page' => $pageNumber]))); ?>
                <a class="<?= $pageNumber === $voucherCurrentPage ? 'active' : '' ?>" href="<?= e($voucherPageUrl) ?>"><?= e((string) $pageNumber) ?></a>
                <?php $previousVoucherPage = $pageNumber; ?>
            <?php endforeach; ?>
        </nav>
    <?php endif; ?>
</section>

<?php if ($canEditVoucher): ?>
    <?php foreach ($vouchers as $voucher): ?>
        <?php
        $voucherRelatedModule = (string) ($voucher['related_module'] ?? '');
        $voucherIsManual = empty($voucher['payment_id'])
            && (string) $voucher['status'] === 'posted'
            && (
                ((string) $voucher['type'] === 'adjustment'
                    && in_array($voucherRelatedModule, ['', 'vouchers', 'student_settlements'], true))
                || ((string) $voucher['type'] !== 'adjustment'
                    && in_array($voucherRelatedModule, ['', 'vouchers'], true))
            );
        if (!$voucherIsManual) {
            continue;
        }
        $voucherType = (string) $voucher['type'];
        $adjustmentKind = (string) ($voucher['adjustment_kind'] ?? '') === 'full' ? 'full' : 'partial';
        ?>
        <div class="modal-backdrop" id="voucherEditModal<?= e((string) $voucher['id']) ?>">
            <div class="modal voucher-modal">
                <div class="modal-header">
                    <h2>تعديل <?= e(voucher_type_label($voucherType)) ?> <?= e($voucher['voucher_number']) ?></h2>
                    <button class="close-modal" type="button" data-close-modal>×</button>
                </div>
                <div class="modal-body">
                    <form method="post" class="voucher-form" data-voucher-edit-form>
                        <?= csrf_field() ?>
                        <input type="hidden" name="action" value="update_voucher">
                        <input type="hidden" name="voucher_id" value="<?= e((string) $voucher['id']) ?>">
                        <div class="voucher-form-grid">
                            <label><span>رقم السند</span><input type="text" value="<?= e($voucher['voucher_number']) ?>" readonly></label>
                            <label><span>تاريخ السند</span><input type="date" name="voucher_date" value="<?= e($voucher['voucher_date']) ?>" required></label>
                            <label><span>الموظف المنظم</span><input type="text" value="<?= e($voucher['organizer']) ?>" readonly></label>
                            <div class="voucher-fixed-type"><span>نوع السند</span><strong><?= e(voucher_type_label($voucherType)) ?></strong></div>
                        </div>

                        <?php if (in_array($voucherType, ['payment', 'receipt'], true)): ?>
                            <div class="voucher-dynamic-section">
                                <label><span>المبلغ</span><input name="amount" data-money-input inputmode="numeric" value="<?= e(number_format((float) $voucher['total_amount'], 0, '.', ',')) ?>" required></label>
                                <label><span>المدرسة</span><select name="school_id" required><option value="">اختر المدرسة</option><?php foreach ($schools as $school): ?><option value="<?= e((string) $school['id']) ?>" <?= (int) $school['id'] === (int) $voucher['school_id'] ? 'selected' : '' ?>><?= e($school['name']) ?></option><?php endforeach; ?></select></label>
                                <label><span><?= $voucherType === 'payment' ? 'المستفيد' : 'الطرف الدافع' ?></span><input type="text" name="party_name" value="<?= e((string) $voucher['party_name']) ?>"></label>
                                <?php if ($voucherType === 'receipt'): ?>
                                    <label><span>طريقة الدفع</span><select name="method" required><option value="cash" <?= (string) $voucher['method'] === 'cash' ? 'selected' : '' ?>>نقد</option><option value="bank_transfer" <?= (string) $voucher['method'] === 'bank_transfer' ? 'selected' : '' ?>>دفع إلكتروني</option></select></label>
                                <?php endif; ?>
                            </div>
                        <?php else: ?>
                            <div class="voucher-dynamic-section" data-adjustment-edit-fields>
                                <label><span>الطالب</span><select name="student_id" data-student-search required><option value="">ابحث باسم الطالب أو رقمه التعريفي</option><?php foreach ($students as $student): ?><option value="<?= e((string) $student['id']) ?>" <?= (int) $student['id'] === (int) $voucher['student_id'] ? 'selected' : '' ?>><?= e($student['student_code'] . ' - ' . $student['full_name']) ?></option><?php endforeach; ?></select></label>
                                <label><span>نوع التسوية</span><select name="adjustment_kind" data-adjustment-edit-kind><option value="full" <?= $adjustmentKind === 'full' ? 'selected' : '' ?>>إعفاء كامل من المتبقي</option><option value="partial" <?= $adjustmentKind === 'partial' ? 'selected' : '' ?>>إعفاء جزئي من المتبقي</option></select></label>
                                <label><span>مبلغ التسوية</span><input name="settlement_amount" data-adjustment-edit-amount data-money-input inputmode="numeric" value="<?= e(number_format((float) $voucher['total_amount'], 0, '.', ',')) ?>" required></label>
                                <label><span>الطالب الحالي</span><input type="text" value="<?= e((string) ($voucher['student_name'] ?? '-')) ?>" readonly></label>
                            </div>
                        <?php endif; ?>

                        <label class="full"><span>البيان / الملاحظات</span><textarea name="statement" required><?= e((string) ($voucher['statement'] ?: $voucher['description'])) ?></textarea></label>
                        <p class="voucher-edit-accounting-note full">سيُعاد بناء القيد والحركات المالية وأثر الصندوق أو ذمة الطالب تلقائياً عند الحفظ.</p>
                        <div class="form-actions full">
                            <button class="btn btn-primary" type="submit">حفظ التعديل</button>
                            <button class="btn btn-light" type="button" data-close-modal>رجوع</button>
                        </div>
                    </form>
                </div>
            </div>
        </div>
    <?php endforeach; ?>
<?php endif; ?>

<?php if ($canCreateVoucher): ?><div class="modal-backdrop" id="voucherModal">
    <div class="modal voucher-modal">
        <div class="modal-header">
            <h2 id="voucherModalTitle">إضافة سند</h2>
            <button class="close-modal" type="button" data-close-modal>×</button>
        </div>
        <div class="modal-body">
            <form method="post" class="voucher-form" id="voucherForm">
                <?= csrf_field() ?><input type="hidden" name="action" value="create_voucher">
                <div class="voucher-form-grid">
                    <?php if ($lockedVoucherType !== ''): ?>
                        <input type="hidden" name="type" id="voucherTypeFixed" value="<?= e($lockedVoucherType) ?>">
                        <div class="voucher-fixed-type"><span>نوع السند</span><strong><?= e(voucher_type_label($lockedVoucherType)) ?></strong></div>
                    <?php else: ?>
                        <label><span>نوع السند</span><select name="type" id="voucherTypeSelect">
                            <?php foreach (['payment', 'receipt', 'adjustment', 'journal'] as $type): ?>
                                <option value="<?= e($type) ?>" <?= $modalType === $type ? 'selected' : '' ?>><?= e(voucher_type_label($type)) ?></option>
                            <?php endforeach; ?>
                        </select></label>
                    <?php endif; ?>
                    <label><span>التاريخ</span><input type="date" name="voucher_date" value="<?= date('Y-m-d') ?>" required></label>
                </div>

                <div class="voucher-dynamic-section" data-voucher-section="payment">
                    <label><span>المبلغ</span><input name="amount" data-money-input inputmode="numeric" placeholder="المبلغ"></label>
                    <label><span>المدرسة</span><select name="school_id"><option value="">اختر المدرسة</option><?php foreach ($schools as $school): ?><option value="<?= e((string) $school['id']) ?>"><?= e($school['name']) ?></option><?php endforeach; ?></select></label>
                    <label><span>صاحب صندوق الصرف</span><input type="text" value="<?= e((string) ($currentVoucherUser['name'] ?? '')) ?>" readonly></label>
                </div>

                <div class="voucher-dynamic-section" data-voucher-section="receipt">
                    <label><span>المبلغ</span><input name="amount" data-money-input inputmode="numeric" placeholder="المبلغ"></label>
                    <label><span>المدرسة</span><select name="school_id"><option value="">اختر المدرسة</option><?php foreach ($schools as $school): ?><option value="<?= e((string) $school['id']) ?>"><?= e($school['name']) ?></option><?php endforeach; ?></select></label>
                    <label><span>طريقة الدفع</span><select name="method"><option value="cash">نقد</option><option value="bank_transfer">دفع إلكتروني</option></select></label>
                    <label><span>صاحب صندوق القبض</span><input type="text" value="<?= e((string) ($currentVoucherUser['name'] ?? '')) ?>" readonly></label>
                </div>

                <div class="voucher-dynamic-section" data-voucher-section="adjustment">
                    <label><span>الطالب</span><select name="student_id" id="adjustmentStudent" data-student-search><option value="">اختر الطالب</option><?php foreach ($students as $student): ?><option value="<?= e((string) $student['id']) ?>"><?= e($student['student_code'] . ' - ' . $student['full_name']) ?></option><?php endforeach; ?></select></label>
                    <label><span>نوع التسوية</span><select name="adjustment_kind" id="adjustmentKind"><option value="full">إعفاء كامل من المتبقي</option><option value="partial">إعفاء جزئي من المتبقي</option></select></label>
                    <label><span>إجمالي المتبقي بذمة الطالب</span><input type="text" id="adjustmentOutstanding" value="0 د.ع" readonly></label>
                    <input type="hidden" id="adjustmentBaseAmount" value="0">
                    <label><span>مبلغ التسوية</span><input name="settlement_amount" id="adjustmentAmount" data-money-input inputmode="numeric" placeholder="اختر الطالب أولاً"></label>
                    <label><span>الموظف</span><select name="employee_id"><?php foreach ($users as $user): ?><option value="<?= e((string) $user['id']) ?>" <?= (int) $user['id'] === (int) ($_SESSION['user_id'] ?? 0) ? 'selected' : '' ?>><?= e($user['name']) ?></option><?php endforeach; ?></select></label>
                </div>

                <div class="voucher-dynamic-section journal-section" data-voucher-section="journal">
                    <label><span>المدرسة</span><select name="school_id"><option value="">اختر المدرسة عند تأثير الصندوق</option><?php foreach ($schools as $school): ?><option value="<?= e((string) $school['id']) ?>"><?= e($school['name']) ?></option><?php endforeach; ?></select></label>
                    <label><span>حساب الإرسال</span><select name="source_account_id" id="journalSourceAccount"><option value="">اختر الحساب</option><?php foreach ($accounts as $account): ?><option value="<?= e((string) $account['id']) ?>"><?= e($account['code'] . ' - ' . $account['name']) ?></option><?php endforeach; ?></select></label>
                    <label><span>الرصيد الحالي</span><input type="text" id="journalSourceBalance" value="0 د.ع" readonly></label>
                    <label><span>الرصيد المتبقي</span><input type="text" id="journalRemainingBalance" value="0 د.ع" readonly></label>
                    <div class="journal-receivers full">
                        <div class="journal-receivers-head">
                            <strong>حساب الاستلام</strong>
                            <button class="btn btn-light btn-sm" type="button" id="addJournalReceiver">إضافة حساب استلام</button>
                        </div>
                        <div id="journalReceiversList"></div>
                    </div>
                </div>

                <label class="full"><span>البيان / الملاحظات</span><textarea name="statement" placeholder="اكتب البيان..." required></textarea></label>

                <div class="form-actions full">
                    <button class="btn btn-primary" type="submit" name="print_after" value="0">موافقة وحفظ</button>
                    <button class="btn btn-info" type="submit" name="print_after" value="1">موافقة وطباعة</button>
                    <button class="btn btn-light" type="button" data-close-modal>إلغاء</button>
                </div>
            </form>
        </div>
    </div>
</div>

<template id="journalReceiverTemplate">
    <div class="journal-receiver-row">
        <select name="receive_account_id[]"><option value="">اختر حساب الاستلام</option><?php foreach ($accounts as $account): ?><option value="<?= e((string) $account['id']) ?>"><?= e($account['code'] . ' - ' . $account['name']) ?></option><?php endforeach; ?></select>
        <input name="receive_amount[]" data-money-input inputmode="numeric" placeholder="المبلغ">
        <button type="button" data-remove-journal-row>حذف</button>
    </div>
</template>

<script>
document.addEventListener("DOMContentLoaded", () => {
    const accountBalances = <?= json_encode($accountBalances, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?>;
    const studentOutstandingBalances = <?= json_encode($studentOutstandingBalances, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?>;
    const typeControl = document.getElementById("voucherTypeSelect") || document.getElementById("voucherTypeFixed");
    const modalTitle = document.getElementById("voucherModalTitle");
    const sections = Array.from(document.querySelectorAll("[data-voucher-section]"));
    const sourceSelect = document.getElementById("journalSourceAccount");
    const sourceBalanceInput = document.getElementById("journalSourceBalance");
    const remainingBalanceInput = document.getElementById("journalRemainingBalance");
    const receiversList = document.getElementById("journalReceiversList");
    const receiverTemplate = document.getElementById("journalReceiverTemplate");
    const addReceiverButton = document.getElementById("addJournalReceiver");
    const adjustmentStudent = document.getElementById("adjustmentStudent");
    const adjustmentKind = document.getElementById("adjustmentKind");
    const adjustmentOutstanding = document.getElementById("adjustmentOutstanding");
    const adjustmentBaseAmount = document.getElementById("adjustmentBaseAmount");
    const adjustmentAmount = document.getElementById("adjustmentAmount");
    let previousAdjustmentKind = adjustmentKind?.value || "full";
    const titles = {
        payment: "إضافة سند صرف جديد",
        receipt: "سند قبض جديد",
        adjustment: "سند تسوية جديد",
        journal: "إضافة سند قيد جديد",
    };

    const parseMoney = (value) => window.zuhurParseMoney ? window.zuhurParseMoney(value) : Number(String(value || "0").replace(/[^\d.]/g, ""));
    const formatMoney = (value) => `${Number(value || 0).toLocaleString("ar-IQ")} د.ع`;

    function switchVoucherType() {
        const selected = typeControl?.value || "payment";
        if (modalTitle) modalTitle.textContent = titles[selected] || "إضافة سند";
        sections.forEach((section) => {
            const active = section.dataset.voucherSection === selected;
            section.hidden = !active;
            section.querySelectorAll("input, select, textarea, button").forEach((field) => {
                field.disabled = !active;
            });
        });
        if (selected === "journal" && receiversList && !receiversList.children.length) {
            addJournalReceiver();
        }
        window.zuhurFormatMoneyInputs?.();
        updateJournalBalance();
        updateStudentSettlement();
    }

    function addJournalReceiver() {
        if (!receiverTemplate || !receiversList) return;
        receiversList.appendChild(receiverTemplate.content.cloneNode(true));
        window.zuhurFormatMoneyInputs?.(receiversList);
        updateJournalBalance();
    }

    function selectedSourceBalance() {
        const id = sourceSelect?.value || "";
        return Number(accountBalances[id]?.balance || 0);
    }

    function receiverTotal() {
        return Array.from(receiversList?.querySelectorAll('input[name="receive_amount[]"]') || [])
            .reduce((sum, input) => sum + parseMoney(input.value), 0);
    }

    function updateJournalBalance() {
        if (!sourceBalanceInput || !remainingBalanceInput) return;
        const balance = selectedSourceBalance();
        const remaining = balance - receiverTotal();
        sourceBalanceInput.value = formatMoney(balance);
        remainingBalanceInput.value = formatMoney(remaining);
    }

    function updateStudentSettlement() {
        if (!adjustmentStudent || !adjustmentOutstanding || !adjustmentBaseAmount || !adjustmentAmount) return;
        const outstanding = Number(studentOutstandingBalances[adjustmentStudent.value] || 0);
        const isFullSettlement = adjustmentKind?.value === "full";
        adjustmentOutstanding.value = formatMoney(outstanding);
        adjustmentBaseAmount.value = String(outstanding);
        adjustmentAmount.readOnly = isFullSettlement;
        adjustmentAmount.placeholder = outstanding > 0
            ? (isFullSettlement ? "يُعتمد كامل المتبقي تلقائياً" : "أدخل مبلغ الإعفاء")
            : "اختر الطالب أولاً";

        if (isFullSettlement) {
            adjustmentAmount.value = outstanding > 0 ? outstanding.toLocaleString("en-US") : "";
        } else if (!adjustmentStudent.value || previousAdjustmentKind === "full") {
            adjustmentAmount.value = "";
        }
        previousAdjustmentKind = adjustmentKind?.value || "full";
        window.zuhurFormatMoneyInputs?.(adjustmentAmount.parentElement);
    }

    typeControl?.addEventListener("change", switchVoucherType);
    sourceSelect?.addEventListener("change", updateJournalBalance);
    adjustmentStudent?.addEventListener("change", updateStudentSettlement);
    adjustmentKind?.addEventListener("change", updateStudentSettlement);
    addReceiverButton?.addEventListener("click", addJournalReceiver);
    receiversList?.addEventListener("input", updateJournalBalance);
    receiversList?.addEventListener("change", updateJournalBalance);
    receiversList?.addEventListener("click", (event) => {
        const button = event.target.closest("[data-remove-journal-row]");
        if (!button) return;
        button.closest(".journal-receiver-row")?.remove();
        if (!receiversList.children.length) addJournalReceiver();
        updateJournalBalance();
    });

    switchVoucherType();
});
</script>
<?php endif; ?>
<?php if ($canEditVoucher): ?>
<script>
document.addEventListener("DOMContentLoaded", () => {
    document.querySelectorAll("[data-adjustment-edit-fields]").forEach((section) => {
        const kind = section.querySelector("[data-adjustment-edit-kind]");
        const amount = section.querySelector("[data-adjustment-edit-amount]");
        if (!kind || !amount) return;
        const syncAmount = () => {
            const isFull = kind.value === "full";
            amount.readOnly = isFull;
            amount.title = isFull ? "يحتسب النظام كامل المتبقي بعد عكس التسوية السابقة." : "";
        };
        kind.addEventListener("change", syncAmount);
        syncAmount();
    });
});
</script>
<?php endif; ?>
<?php include BASE_PATH . '/includes/footer.php'; ?>
