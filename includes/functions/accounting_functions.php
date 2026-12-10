<?php
declare(strict_types=1);

function accounting_account_id_by_code(string $code, int $fallbackId): int
{
    $pdo = $GLOBALS['pdo'] ?? null;
    if ($pdo instanceof PDO) {
        static $cache = [];
        $cacheKey = spl_object_id($pdo) . ':' . $code;
        if (isset($cache[$cacheKey])) {
            return $cache[$cacheKey];
        }
        try {
            $accountId = (int) fetch_value(
                $pdo,
                "SELECT id FROM accounts WHERE code = ? AND deleted_at IS NULL LIMIT 1",
                [$code],
                0
            );
            if ($accountId > 0) {
                return $cache[$cacheKey] = $accountId;
            }
        } catch (Throwable) {
            return $fallbackId;
        }
    }

    return $fallbackId;
}

function payment_method_account_id(string $method): int
{
    [$code, $fallbackId] = match ($method) {
        // The Arabic interface exposes this method as "دفع إلكتروني"; it belongs to the POS collection account.
        'bank_transfer' => ['1020', 12],
        'card' => ['1020', 12],
        'cheque' => ['1030', 13],
        default => ['1000', 1],
    };

    return accounting_account_id_by_code($code, $fallbackId);
}

/**
 * Guarantees that a required system account exists before a student financial
 * operation is posted. This is important after a one-time data reset where
 * account IDs are no longer guaranteed to match legacy seed IDs.
 */
function ensure_system_account(PDO $pdo, string $code): int
{
    static $cache = [];
    $cacheKey = spl_object_id($pdo) . ':' . $code;
    if (isset($cache[$cacheKey])) {
        return $cache[$cacheKey];
    }

    $definitions = [
        '1000' => ['الصندوق النقدي', 'assets', 'debit'],
        '1020' => ['صندوق POS والتحصيل الإلكتروني', 'assets', 'debit'],
        '1030' => ['صكوك برسم التحصيل', 'assets', 'debit'],
        '1040' => ['مقبوضات نقدية لسنوات دراسية قادمة', 'assets', 'debit'],
        '1041' => ['مقبوضات إلكترونية لسنوات دراسية قادمة', 'assets', 'debit'],
        '1200' => ['ذمم الطلاب', 'assets', 'debit'],
        '2000' => ['الحسابات الدائنة', 'liabilities', 'credit'],
        '2200' => ['أقساط مستلمة مقدماً', 'liabilities', 'credit'],
        '4000' => ['إيرادات الأقساط الدراسية', 'revenue', 'credit'],
        '4100' => ['إيرادات عرضية', 'revenue', 'credit'],
        '5100' => ['مصروف تخفيض الأقساط', 'expenses', 'debit'],
        '5200' => ['إعفاءات دراسية', 'expenses', 'debit'],
        '6030' => ['أخرى', 'clearing', 'debit'],
    ];
    if (!isset($definitions[$code])) {
        throw new RuntimeException('رمز الحساب المالي المطلوب غير معرّف: ' . $code);
    }

    $account = fetch_one($pdo, 'SELECT id, deleted_at FROM accounts WHERE code = ? LIMIT 1', [$code]);
    if ($account) {
        $parentId = $code === '2200' ? ensure_system_account($pdo, '2000') : null;
        $pdo->prepare(
            "UPDATE accounts
             SET name = ?, parent_id = COALESCE(?, parent_id), deleted_at = NULL, status = 'active', updated_at = NOW()
             WHERE id = ?"
        )->execute([$definitions[$code][0], $parentId, (int) $account['id']]);
        return $cache[$cacheKey] = (int) $account['id'];
    }

    [$name, $typeSlug, $normalBalance] = $definitions[$code];
    $accountType = fetch_one(
        $pdo,
        'SELECT id, deleted_at FROM account_types WHERE slug = ? LIMIT 1',
        [$typeSlug]
    );
    $typeId = (int) ($accountType['id'] ?? 0);
    if ($typeId > 0 && !empty($accountType['deleted_at'])) {
        $pdo->prepare('UPDATE account_types SET deleted_at = NULL, updated_at = NOW() WHERE id = ?')->execute([$typeId]);
    }
    if ($typeId <= 0) {
        $typeLabels = [
            'assets' => 'أصول',
            'liabilities' => 'خصوم',
            'revenue' => 'إيرادات',
            'expenses' => 'مصروفات',
            'clearing' => 'حسابات وسيطة',
        ];
        $pdo->prepare(
            'INSERT INTO account_types (name, slug, normal_balance, created_at) VALUES (?, ?, ?, NOW())'
        )->execute([$typeLabels[$typeSlug], $typeSlug, $normalBalance]);
        $typeId = (int) $pdo->lastInsertId();
    }

    $parentId = null;
    if ($code === '6030') {
        $parentId = (int) fetch_value($pdo, "SELECT id FROM accounts WHERE code = '6000' AND deleted_at IS NULL LIMIT 1", [], 0) ?: null;
    } elseif ($code === '2200') {
        $parentId = ensure_system_account($pdo, '2000');
    }

    $pdo->prepare(
        "INSERT INTO accounts (account_type_id, parent_id, code, name, status, created_at)
         VALUES (?, ?, ?, ?, 'active', NOW())"
    )->execute([$typeId, $parentId, $code, $name]);

    return $cache[$cacheKey] = (int) $pdo->lastInsertId();
}

function ensure_student_finance_accounts(PDO $pdo, ?int $academicYearId = null): array
{
    // Create in deterministic order so no financial entry points to a legacy ID.
    foreach (['1000', '1020', '1030', '1200', '2000', '2200', '4000', '5100', '5200', '6030'] as $code) {
        ensure_system_account($pdo, $code);
    }

    return [
        'cash' => ensure_system_account($pdo, '1000'),
        'pos' => ensure_system_account($pdo, '1020'),
        'cheque' => ensure_system_account($pdo, '1030'),
        'receivables' => student_receivables_account_id($academicYearId, $pdo),
        'deferred_revenue' => academic_year_deferred_revenue_account_id((int) $academicYearId, $pdo),
        'tuition_revenue' => ensure_system_account($pdo, '4000'),
        'discount_expense' => ensure_system_account($pdo, '5100'),
        'exemption_expense' => ensure_system_account($pdo, '5200'),
        'other_clearing' => ensure_system_account($pdo, '6030'),
    ];
}

/**
 * Legacy holding accounts are retained only to correct previously posted
 * entries that kept future-year collections outside the receiving cashbox.
 */
function future_collection_account_id(PDO $pdo, string $paymentMethod): int
{
    return ensure_system_account(
        $pdo,
        in_array($paymentMethod, ['bank_transfer', 'card'], true) ? '1041' : '1040'
    );
}

function payment_collection_account_id(
    PDO $pdo,
    string $paymentMethod,
    bool $deferred,
    ?int $cashboxOwnerUserId = null
): int
{
    // A future-year collection is physically received now, so it belongs to
    // cash/POS now. Deferral applies only to the credit counterpart.
    $cashboxOwnerUserId = (int) ($cashboxOwnerUserId ?: ($_SESSION['user_id'] ?? 0));
    if ($cashboxOwnerUserId > 0 && in_array($paymentMethod, ['cash', 'bank_transfer', 'card'], true)) {
        return ensure_user_cashbox_account(
            $pdo,
            $cashboxOwnerUserId,
            in_array($paymentMethod, ['bank_transfer', 'card'], true) ? 'pos' : 'cash',
            $cashboxOwnerUserId
        );
    }

    $code = match ($paymentMethod) {
        'bank_transfer', 'card' => '1020',
        'cheque' => '1030',
        default => '1000',
    };
    return ensure_system_account($pdo, $code);
}

function academic_year_receivables_account_code(int $academicYearId): string
{
    return '1200-Y' . max(0, $academicYearId);
}

function academic_year_deferred_revenue_account_code(int $academicYearId): string
{
    return '2200-Y' . max(0, $academicYearId);
}

/**
 * A completed year closing is the formal accounting opening event for its
 * successor. This is intentionally independent from the official first school
 * day: collections can begin immediately after the administrator closes the
 * previous year.
 */
function academic_year_opened_by_financial_closure(PDO $pdo, int $academicYearId): bool
{
    if ($academicYearId <= 0) {
        return false;
    }
    if (function_exists('database_table_exists') && !database_table_exists($pdo, 'financial_year_closures')) {
        return false;
    }

    try {
        return (int) fetch_value(
            $pdo,
            "SELECT COUNT(*)
             FROM financial_year_closures
             WHERE next_academic_year_id = ?
               AND status = 'completed'
               AND deleted_at IS NULL",
            [$academicYearId],
            0
        ) > 0;
    } catch (Throwable) {
        // Installations that have not run their first closing do not have this
        // table yet and continue to use the official academic start date.
        return false;
    }
}

function academic_year_is_future(PDO $pdo, int $academicYearId): bool
{
    if ($academicYearId <= 0) {
        return false;
    }

    $targetYear = fetch_one(
        $pdo,
        'SELECT id, start_date FROM academic_years WHERE id = ? AND deleted_at IS NULL LIMIT 1',
        [$academicYearId]
    );
    if (!$targetYear) {
        return false;
    }

    /*
     * Closing the previous financial year formally opens this successor for
     * normal receivables/revenue posting. It therefore takes precedence over
     * the calendar start date.
     */
    if (academic_year_opened_by_financial_closure($pdo, $academicYearId)) {
        return false;
    }

    // Merely selecting an upcoming year in settings does not open its books.
    if (!empty($targetYear['start_date']) && strcmp((string) $targetYear['start_date'], date('Y-m-d')) > 0) {
        return true;
    }

    $currentYear = current_academic_year($pdo);
    if ($currentYear && (int) $currentYear['id'] === $academicYearId) {
        return false;
    }
    if ($currentYear && !empty($currentYear['start_date'])) {
        return strcmp((string) $targetYear['start_date'], (string) $currentYear['start_date']) > 0;
    }

    return strcmp((string) $targetYear['start_date'], date('Y-m-d')) > 0;
}

function academic_year_deferred_revenue_account_id(int $academicYearId, ?PDO $pdo = null): int
{
    $pdo ??= $GLOBALS['pdo'] ?? null;
    if (!$pdo instanceof PDO || $academicYearId <= 0) {
        return accounting_account_id_by_code('2200', 0);
    }
    static $cache = [];
    $cacheKey = spl_object_id($pdo) . ':' . $academicYearId;
    if (isset($cache[$cacheKey])) {
        return $cache[$cacheKey];
    }

    $year = fetch_one(
        $pdo,
        'SELECT id, name FROM academic_years WHERE id = ? AND deleted_at IS NULL LIMIT 1',
        [$academicYearId]
    );
    if (!$year) {
        throw new RuntimeException('السنة الدراسية الخاصة بالإيراد المقبوض مقدماً غير موجودة.');
    }

    $parentId = ensure_system_account($pdo, '2200');
    $parent = fetch_one($pdo, 'SELECT account_type_id FROM accounts WHERE id = ? LIMIT 1', [$parentId]);
    $code = academic_year_deferred_revenue_account_code($academicYearId);
    $yearName = (string) $year['name'];
    $displayYear = $yearName;
    if (preg_match('/(?<!\d)(\d{4})\D+(\d{4})(?!\d)/u', $yearName, $yearParts)) {
        $displayYear = $yearParts[1] . ' إلى ' . $yearParts[2];
    }
    $name = 'أقساط مستلمة مقدماً للعام الدراسي ' . $displayYear;
    $account = fetch_one($pdo, 'SELECT id FROM accounts WHERE code = ? LIMIT 1', [$code]);
    if ($account) {
        $pdo->prepare(
            "UPDATE accounts
             SET account_type_id = ?, parent_id = ?, name = ?, status = 'active', deleted_at = NULL, updated_at = NOW()
             WHERE id = ?"
        )->execute([(int) $parent['account_type_id'], $parentId, $name, (int) $account['id']]);
        return $cache[$cacheKey] = (int) $account['id'];
    }

    $pdo->prepare(
        "INSERT INTO accounts (account_type_id, parent_id, code, name, status, created_at)
         VALUES (?, ?, ?, ?, 'active', NOW())"
    )->execute([(int) $parent['account_type_id'], $parentId, $code, $name]);

    return $cache[$cacheKey] = (int) $pdo->lastInsertId();
}

function student_receivables_account_id(?int $academicYearId = null, ?PDO $pdo = null): int
{
    $pdo ??= $GLOBALS['pdo'] ?? null;
    if (!$pdo instanceof PDO) {
        return accounting_account_id_by_code('1200', 6);
    }

    /*
     * Existing installations may still have an older accounts table. A booking
     * must not be lost merely because its optional per-year child account could
     * not be created; in that case the parent receivables account remains valid.
     */
    try {
        if ((int) $academicYearId <= 0) {
            $academicYearId = (int) (current_academic_year($pdo)['id'] ?? 0);
        }
        if ((int) $academicYearId <= 0) {
            return accounting_account_id_by_code('1200', 6);
        }
        static $cache = [];
        $cacheKey = spl_object_id($pdo) . ':' . (int) $academicYearId;
        if (isset($cache[$cacheKey])) {
            return $cache[$cacheKey];
        }

        $year = fetch_one(
            $pdo,
            'SELECT id, name FROM academic_years WHERE id = ? AND deleted_at IS NULL LIMIT 1',
            [(int) $academicYearId]
        );
        $parent = fetch_one(
            $pdo,
            "SELECT id, account_type_id FROM accounts WHERE code = '1200' AND deleted_at IS NULL LIMIT 1"
        );
        if (!$year || !$parent || (int) ($parent['id'] ?? 0) <= 0 || (int) ($parent['account_type_id'] ?? 0) <= 0) {
            return accounting_account_id_by_code('1200', 6);
        }

        $baseAccountId = (int) $parent['id'];
        $code = academic_year_receivables_account_code((int) $year['id']);
        $name = 'ذمم الطلاب - ' . $year['name'];
        $account = fetch_one($pdo, 'SELECT id, deleted_at FROM accounts WHERE code = ? LIMIT 1', [$code]);
        if ($account) {
            $pdo->prepare(
                'UPDATE accounts
                 SET parent_id = ?, account_type_id = ?, name = ?, status = \'active\', deleted_at = NULL, updated_at = NOW()
                 WHERE id = ?'
            )->execute([$baseAccountId, (int) $parent['account_type_id'], $name, (int) $account['id']]);
            return $cache[$cacheKey] = (int) $account['id'];
        }

        $pdo->prepare(
            "INSERT INTO accounts (account_type_id, parent_id, code, name, status, created_at)
             VALUES (?, ?, ?, ?, 'active', NOW())"
        )->execute([(int) $parent['account_type_id'], $baseAccountId, $code, $name]);

        return $cache[$cacheKey] = (int) $pdo->lastInsertId();
    } catch (Throwable $exception) {
        error_log(sprintf(
            '[academic-year-receivables] Falling back to account 1200 for year %d: %s',
            (int) $academicYearId,
            $exception->getMessage()
        ));

        return accounting_account_id_by_code('1200', 6);
    }
}

function tuition_revenue_account_id(): int
{
    return accounting_account_id_by_code('4000', 3);
}

function discount_expense_account_id(): int
{
    return accounting_account_id_by_code('5100', 4);
}

function exemption_expense_account_id(): int
{
    return accounting_account_id_by_code('5200', 5);
}

function cancelled_reservations_revenue_account_id(PDO $pdo): int
{
    $account = fetch_one($pdo, "SELECT id, deleted_at FROM accounts WHERE code = '4020' LIMIT 1");
    if ($account) {
        if (!empty($account['deleted_at'])) {
            $pdo->prepare("UPDATE accounts SET deleted_at = NULL, status = 'active', updated_at = NOW() WHERE id = ?")
                ->execute([(int) $account['id']]);
        }
        return (int) $account['id'];
    }

    $revenueTypeId = (int) fetch_value(
        $pdo,
        "SELECT id FROM account_types WHERE slug = 'revenue' AND deleted_at IS NULL LIMIT 1",
        [],
        0
    );
    if ($revenueTypeId <= 0) {
        throw new RuntimeException('حسابات الإيرادات غير مهيأة. افتح صفحة الحسابات ثم أعد المحاولة.');
    }

    $parentId = (int) fetch_value($pdo, "SELECT id FROM accounts WHERE code = '4010' AND deleted_at IS NULL LIMIT 1", [], 0);
    $pdo->prepare(
        "INSERT INTO accounts (account_type_id, parent_id, code, name, status, created_at)
         VALUES (?, ?, '4020', 'إيرادات حجوزات المقاعد الملغاة', 'active', NOW())"
    )->execute([$revenueTypeId, $parentId ?: null]);

    return (int) $pdo->lastInsertId();
}

function incidental_revenue_account_id(PDO $pdo): int
{
    return ensure_system_account($pdo, '4100');
}

function future_reservation_cancellation_entries(
    int $deferredRevenueAccountId,
    int $refundAccountId,
    int $incidentalRevenueAccountId,
    float $collectedAmount,
    float $refundAmount,
    string $reservationCode
): array {
    $collectedAmount = max(0.0, $collectedAmount);
    $refundAmount = max(0.0, $refundAmount);
    if ($refundAmount > $collectedAmount + 0.001) {
        throw new RuntimeException('المبلغ المسترجع لا يمكن أن يتجاوز المبلغ المقبوض من الحجز.');
    }
    if ($collectedAmount <= 0.001) {
        return [];
    }
    if ($deferredRevenueAccountId <= 0 || ($refundAmount > 0.001 && $refundAccountId <= 0)) {
        throw new RuntimeException('حسابات عكس حجز السنة القادمة غير مكتملة.');
    }

    $entries = [[
        'account_id' => $deferredRevenueAccountId,
        'debit' => $collectedAmount,
        'credit' => 0,
        'description' => 'عكس أقساط مستلمة مقدماً للحجز - ' . $reservationCode,
    ]];
    if ($refundAmount > 0.001) {
        $entries[] = [
            'account_id' => $refundAccountId,
            'debit' => 0,
            'credit' => $refundAmount,
            'description' => 'استرجاع مبلغ الحجز للطالب - ' . $reservationCode,
        ];
    }
    $retainedAmount = max(0.0, $collectedAmount - $refundAmount);
    if ($retainedAmount > 0.001) {
        if ($incidentalRevenueAccountId <= 0) {
            throw new RuntimeException('حساب الإيرادات العرضية غير مهيأ.');
        }
        $entries[] = [
            'account_id' => $incidentalRevenueAccountId,
            'debit' => 0,
            'credit' => $retainedAmount,
            'description' => 'مبلغ غير مسترجع محول إلى إيرادات عرضية - ' . $reservationCode,
        ];
    }

    return $entries;
}

/**
 * Creates a posted, balanced accounting voucher and mirrors its entries in the financial ledger.
 * This is used for automated student accounting events that are not a cash collection by themselves.
 */
function create_automated_student_voucher(PDO $pdo, array $data, array $entries): int
{
    ensure_balanced_entries($entries);
    if (!$entries) {
        throw new RuntimeException('لا يمكن إنشاء قيد محاسبي بلا أطراف.');
    }

    $type = in_array($data['type'] ?? '', ['journal', 'adjustment'], true) ? $data['type'] : 'journal';
    $date = clean_string($data['voucher_date'] ?? '') ?: date('Y-m-d');
    $year = (int) date('Y', strtotime($date));
    $prefix = $type === 'adjustment' ? 'ADJ' : 'JV';
    $voucherNumber = generate_yearly_number($pdo, 'vouchers', 'voucher_number', $prefix, $year, 6);
    $totalDebit = array_sum(array_map(static fn(array $entry): float => (float) ($entry['debit'] ?? 0), $entries));
    $totalCredit = array_sum(array_map(static fn(array $entry): float => (float) ($entry['credit'] ?? 0), $entries));
    $studentId = !empty($data['student_id']) ? (int) $data['student_id'] : null;
    $schoolId = !empty($data['school_id']) ? (int) $data['school_id'] : null;
    $createdBy = (int) ($data['created_by'] ?? ($_SESSION['user_id'] ?? 0));
    $description = clean_string($data['description'] ?? 'قيد آلي للطالب');
    if (($data['related_module'] ?? '') !== 'financial_year_closures'
        && function_exists('assert_financial_period_is_open')) {
        assert_financial_period_is_open($pdo, $date);
    }
    $method = clean_string($data['method'] ?? 'cash');
    if (!in_array($method, ['cash', 'bank_transfer', 'card', 'cheque', 'other'], true)) {
        $method = 'cash';
    }

    /*
     * The live system may have been upgraded from an earlier vouchers schema.
     * Start from the same required fields used by the manual journal voucher,
     * then append student-specific fields only when they exist in that database.
     */
    $voucherColumns = [
        'voucher_number', 'voucher_type', 'type', 'voucher_date', 'total_debit', 'total_credit',
        'description', 'related_module', 'created_by', 'total_amount', 'method', 'statement',
        'organized_by', 'approved_by', 'approval_status', 'status',
    ];
    $voucherValues = [
        $voucherNumber,
        $type,
        $type,
        $date,
        $totalDebit,
        $totalCredit,
        $description,
        clean_string($data['related_module'] ?? 'students'),
        $createdBy ?: null,
        $totalDebit,
        $method,
        $description,
        $createdBy,
        $createdBy ?: null,
        'approved',
        'posted',
    ];
    $optionalVoucherValues = [
        'student_id' => $studentId,
        'school_id' => $schoolId,
        'payment_id' => !empty($data['payment_id']) ? (int) $data['payment_id'] : null,
        'party_name' => clean_string($data['party_name'] ?? ''),
        'related_id' => (int) ($data['related_id'] ?? 0) ?: null,
        'adjustment_reason' => clean_string($data['adjustment_reason'] ?? '') ?: null,
    ];
    foreach ($optionalVoucherValues as $column => $value) {
        if (database_column_exists($pdo, 'vouchers', $column)) {
            $voucherColumns[] = $column;
            $voucherValues[] = $value;
        }
    }
    $voucherStatement = $pdo->prepare(
        'INSERT INTO vouchers (' . implode(', ', $voucherColumns) . ', created_at) VALUES ('
        . implode(', ', array_fill(0, count($voucherColumns), '?')) . ', NOW())'
    );
    $voucherStatement->execute($voucherValues);
    $voucherId = (int) $pdo->lastInsertId();

    $entryStatement = $pdo->prepare(
        "INSERT INTO voucher_entries (voucher_id, account_id, debit, credit, description, statement, created_at)
         VALUES (?, ?, ?, ?, ?, ?, NOW())"
    );
    $movementColumns = [
        'movement_date', 'type', 'reference_type', 'reference_id', 'account_id',
        'debit', 'credit', 'description', 'created_by',
    ];
    $hasMovementStudent = database_column_exists($pdo, 'financial_movements', 'student_id');
    if ($hasMovementStudent) {
        array_splice($movementColumns, 4, 0, ['student_id']);
    }
    $movementStatement = $pdo->prepare(
        'INSERT INTO financial_movements (' . implode(', ', $movementColumns) . ', created_at) VALUES ('
        . implode(', ', array_fill(0, count($movementColumns), '?')) . ', NOW())'
    );
    foreach ($entries as $entry) {
        $entryDescription = clean_string($entry['description'] ?? $description);
        $entryStatement->execute([$voucherId, (int) $entry['account_id'], (float) $entry['debit'], (float) $entry['credit'], $entryDescription, $entryDescription]);
        $movementValues = [$date, $type, 'vouchers', $voucherId, (int) $entry['account_id'], (float) $entry['debit'], (float) $entry['credit'], $entryDescription, $createdBy ?: null];
        if ($hasMovementStudent) {
            array_splice($movementValues, 4, 0, [$studentId]);
        }
        $movementStatement->execute($movementValues);
    }

    log_audit($pdo, 'create_automated_voucher', 'vouchers', $voucherId, null, [
        'voucher_number' => $voucherNumber,
        'type' => $type,
        'related_module' => $data['related_module'] ?? 'students',
        'related_id' => $data['related_id'] ?? null,
        'amount' => $totalDebit,
    ]);

    return $voucherId;
}

/**
 * Cancels a seat reservation without deleting its financial history. The entry
 * reverses the original entitlement/discount and records only the actual refund
 * from the relevant cashbox; the retained part becomes cancelled-reservation revenue.
 */
function create_seat_reservation_cancellation_voucher(PDO $pdo, array $data): ?int
{
    $reservationId = (int) ($data['reservation_id'] ?? 0);
    $studentId = (int) ($data['student_id'] ?? 0);
    $schoolId = (int) ($data['school_id'] ?? 0);
    $academicYearId = (int) ($data['academic_year_id'] ?? 0);
    $grossFee = max(0, normalize_amount($data['gross_fee'] ?? 0));
    $discountAmount = max(0, min(normalize_amount($data['discount_amount'] ?? 0), $grossFee));
    $collectedAmount = max(0, normalize_amount($data['collected_amount'] ?? 0));
    $refundAmount = max(0, normalize_amount($data['refund_amount'] ?? 0));
    $retainedAmount = max(0, $collectedAmount - $refundAmount);
    $method = in_array($data['payment_method'] ?? 'cash', ['cash', 'bank_transfer', 'card'], true)
        ? $data['payment_method']
        : 'cash';
    $date = clean_string($data['voucher_date'] ?? '') ?: date('Y-m-d');
    $reservationCode = clean_string($data['reservation_code'] ?? '');
    $reason = clean_string($data['reason'] ?? 'إلغاء حجز مقعد');
    $cashboxOwnerUserId = (int) ($data['created_by'] ?? ($_SESSION['user_id'] ?? 0));

    if ($reservationId <= 0 || $studentId <= 0 || $schoolId <= 0) {
        throw new RuntimeException('بيانات إلغاء الحجز غير مكتملة.');
    }
    if ($refundAmount > $collectedAmount + 0.001) {
        throw new RuntimeException('المبلغ المسترجع لا يمكن أن يتجاوز المبلغ المقبوض من الحجز.');
    }

    $isDeferredReservation = academic_year_is_future($pdo, $academicYearId);
    $receivablesAccountId = student_receivables_account_id($academicYearId, $pdo);
    $entries = [];
    if ($isDeferredReservation) {
        $entries = future_reservation_cancellation_entries(
            academic_year_deferred_revenue_account_id($academicYearId, $pdo),
            payment_collection_account_id($pdo, $method, false, $cashboxOwnerUserId),
            incidental_revenue_account_id($pdo),
            $collectedAmount,
            $refundAmount,
            $reservationCode
        );
    } else {
        if ($grossFee > 0) {
            $entries[] = ['account_id' => tuition_revenue_account_id(), 'debit' => $grossFee, 'credit' => 0, 'description' => 'عكس إيرادات القسط - ' . $reservationCode];
            $entries[] = ['account_id' => $receivablesAccountId, 'debit' => 0, 'credit' => $grossFee, 'description' => 'عكس ذمم الطالب - ' . $reservationCode];
        }
        if ($discountAmount > 0) {
            $entries[] = ['account_id' => $receivablesAccountId, 'debit' => $discountAmount, 'credit' => 0, 'description' => 'عكس تخفيض ذمم الطالب - ' . $reservationCode];
            $entries[] = ['account_id' => discount_expense_account_id(), 'debit' => 0, 'credit' => $discountAmount, 'description' => 'عكس مصروف التخفيض - ' . $reservationCode];
        }
        if ($collectedAmount > 0) {
            $entries[] = ['account_id' => $receivablesAccountId, 'debit' => $collectedAmount, 'credit' => 0, 'description' => 'تصفير تحصيل حجز المقعد - ' . $reservationCode];
        }
        if ($refundAmount > 0) {
            $entries[] = ['account_id' => payment_collection_account_id($pdo, $method, false, $cashboxOwnerUserId), 'debit' => 0, 'credit' => $refundAmount, 'description' => 'استرجاع مبلغ الحجز للطالب - ' . $reservationCode];
        }
        if ($retainedAmount > 0) {
            $entries[] = ['account_id' => cancelled_reservations_revenue_account_id($pdo), 'debit' => 0, 'credit' => $retainedAmount, 'description' => 'استقطاع حجز مقعد ملغى - ' . $reservationCode];
        }
    }
    if (!$entries) {
        return null;
    }

    $description = 'إلغاء حجز مقعد ' . $reservationCode . ' - ' . $reason;
    $voucherId = create_automated_student_voucher($pdo, [
        'type' => 'adjustment',
        'voucher_date' => $date,
        'student_id' => $studentId,
        'school_id' => $schoolId,
        'party_name' => clean_string($data['student_name'] ?? ''),
        'description' => $description,
        'related_module' => 'seat_reservation_cancellation',
        'related_id' => $reservationId,
        'method' => $method,
        'created_by' => $cashboxOwnerUserId,
        'adjustment_reason' => $reason,
    ], $entries);

    record_school_cashbox_from_entries($pdo, [
        'school_id' => $schoolId,
        'student_id' => $studentId,
        'movement_date' => $date,
        'source_type' => 'reservation_cancellation',
        'source_id' => $reservationId,
        'voucher_id' => $voucherId,
        'description' => $description,
        'created_by' => $cashboxOwnerUserId,
    ], $entries);

    return $voucherId;
}

function reservation_registration_entries(array $accounts, float $grossFee, float $discountAmount, string $reservationCode): array
{
    $grossFee = max(0.0, $grossFee);
    $discountAmount = max(0.0, min($discountAmount, $grossFee));
    $netReceivable = max(0.0, $grossFee - $discountAmount);
    $entries = [];
    if ($netReceivable > 0.001) {
        $entries[] = [
            'account_id' => (int) $accounts['receivables'],
            'debit' => $netReceivable,
            'credit' => 0,
            'description' => 'إثبات صافي ذمم الطالب - ' . $reservationCode,
        ];
    }
    if ($discountAmount > 0.001) {
        $entries[] = [
            'account_id' => (int) $accounts['discount_expense'],
            'debit' => $discountAmount,
            'credit' => 0,
            'description' => 'مصروف تخفيض معتمد - ' . $reservationCode,
        ];
    }
    if ($grossFee > 0.001) {
        $entries[] = [
            'account_id' => (int) $accounts['tuition_revenue'],
            'debit' => 0,
            'credit' => $grossFee,
            'description' => 'إيرادات الأقساط الدراسية - ' . $reservationCode,
        ];
    }
    return $entries;
}

/**
 * Registers the accounting impact of accepting a student reservation.
 * Gross tuition is receivable/revenue; an approved discount is expense/receivable.
 */
function register_reservation_financial_effects(PDO $pdo, array $data): array
{
    $reservationId = (int) ($data['reservation_id'] ?? 0);
    $studentId = (int) ($data['student_id'] ?? 0);
    $schoolId = (int) ($data['school_id'] ?? 0);
    $academicYearId = (int) ($data['academic_year_id'] ?? 0);
    $grossFee = max(0, (float) ($data['gross_fee'] ?? 0));
    $discountAmount = max(0, min((float) ($data['discount_amount'] ?? 0), $grossFee));
    $date = clean_string($data['voucher_date'] ?? '') ?: date('Y-m-d');
    $reservationCode = clean_string($data['reservation_code'] ?? '');
    $partyName = clean_string($data['student_name'] ?? '');
    $createdBy = (int) ($data['created_by'] ?? ($_SESSION['user_id'] ?? 0));
    $voucherIds = [];
    try {
        $accounts = ensure_student_finance_accounts($pdo, $academicYearId);
        $receivablesAccountId = (int) $accounts['receivables'];
    } catch (Throwable $exception) {
        error_log('[reservation-accounting:accounts] ' . $exception->getMessage());
        throw new RuntimeException('تعذر تهيئة حسابات الحجز الأساسية. تحقق من صفحة الحسابات وأنواع الحسابات.', 0, $exception);
    }

    $forceRecognition = !empty($data['force_recognition']);
    if (!$forceRecognition && academic_year_is_future($pdo, $academicYearId)) {
        $deferredAccountId = academic_year_deferred_revenue_account_id($academicYearId, $pdo);
        log_audit($pdo, 'defer_future_reservation_accounting', 'seat_reservations', $reservationId, null, [
            'academic_year_id' => $academicYearId,
            'deferred_revenue_account_id' => $deferredAccountId,
            'gross_fee' => $grossFee,
            'discount_amount' => $discountAmount,
        ]);
        return ['deferred_account_id' => $deferredAccountId];
    }

    $hasTuitionVoucher = (int) fetch_value(
        $pdo,
        "SELECT COUNT(*) FROM vouchers AS entitlement
         WHERE entitlement.related_module = 'seat_reservation_fee'
           AND entitlement.related_id = ?
           AND entitlement.status = 'posted'
           AND entitlement.deleted_at IS NULL
           AND NOT EXISTS (
               SELECT 1 FROM vouchers AS reversal
               WHERE reversal.related_module = 'future_reservation_entitlement_reversal'
                 AND reversal.related_id = entitlement.id
                 AND reversal.status = 'posted'
                 AND reversal.deleted_at IS NULL
           )",
        [$reservationId],
        0
    );
    $hasDiscountVoucher = (int) fetch_value(
        $pdo,
        "SELECT COUNT(*) FROM vouchers AS entitlement
         WHERE entitlement.related_module = 'seat_reservation_discount'
           AND entitlement.related_id = ?
           AND entitlement.status = 'posted'
           AND entitlement.deleted_at IS NULL
           AND NOT EXISTS (
               SELECT 1 FROM vouchers AS reversal
               WHERE reversal.related_module = 'future_reservation_entitlement_reversal'
                 AND reversal.related_id = entitlement.id
                 AND reversal.status = 'posted'
                 AND reversal.deleted_at IS NULL
           )",
        [$reservationId],
        0
    );
    if ($discountAmount > 0.001 && $hasDiscountVoucher === 0) {
        $hasDiscountVoucher = (int) fetch_value(
            $pdo,
            "SELECT COUNT(*)
             FROM vouchers AS entitlement
             INNER JOIN voucher_entries ON voucher_entries.voucher_id=entitlement.id AND voucher_entries.deleted_at IS NULL
             INNER JOIN accounts ON accounts.id=voucher_entries.account_id AND accounts.code='5100'
             WHERE entitlement.related_module='seat_reservation_fee'
               AND entitlement.related_id=?
               AND entitlement.status='posted'
               AND entitlement.deleted_at IS NULL
               AND voucher_entries.debit > 0.001",
            [$reservationId],
            0
        );
    }
    if ($grossFee > 0.001 && $hasTuitionVoucher === 0 && $hasDiscountVoucher === 0) {
        $description = 'قيد تسجيل الطالب لحجز المقعد ' . $reservationCode;
        try {
            $registrationVoucherId = create_automated_student_voucher($pdo, [
                'type' => 'journal',
                'voucher_date' => $date,
                'student_id' => $studentId,
                'school_id' => $schoolId,
                'party_name' => $partyName,
                'description' => $description,
                'related_module' => 'seat_reservation_fee',
                'related_id' => $reservationId,
                'created_by' => $createdBy,
            ], reservation_registration_entries($accounts, $grossFee, $discountAmount, $reservationCode));
            $voucherIds['tuition'] = $registrationVoucherId;
            if ($discountAmount > 0.001) {
                $voucherIds['discount'] = $registrationVoucherId;
            }
            return $voucherIds;
        } catch (Throwable $exception) {
            error_log('[reservation-accounting:registration-voucher] ' . $exception->getMessage());
            throw new RuntimeException('تعذر إنشاء قيد تسجيل الطالب للحجز.', 0, $exception);
        }
    }
    if ($grossFee > 0 && $hasTuitionVoucher === 0) {
        $description = 'إثبات استحقاق القسط السنوي لحجز المقعد ' . $reservationCode;
        try {
            $voucherIds['tuition'] = create_automated_student_voucher($pdo, [
                'type' => 'journal',
                'voucher_date' => $date,
                'student_id' => $studentId,
                'school_id' => $schoolId,
                'party_name' => $partyName,
                'description' => $description,
                'related_module' => 'seat_reservation_fee',
                'related_id' => $reservationId,
                'created_by' => $createdBy,
            ], [
                ['account_id' => $receivablesAccountId, 'debit' => $grossFee, 'credit' => 0, 'description' => 'إثبات ذمم الطالب - ' . $reservationCode],
                ['account_id' => (int) $accounts['tuition_revenue'], 'debit' => 0, 'credit' => $grossFee, 'description' => 'إيرادات الأقساط الدراسية - ' . $reservationCode],
            ]);
        } catch (Throwable $exception) {
            error_log('[reservation-accounting:tuition-voucher] ' . $exception->getMessage());
            throw new RuntimeException('تعذر إنشاء سند إثبات ذمة الطالب للحجز.', 0, $exception);
        }
    }

    if ($discountAmount > 0 && $hasDiscountVoucher === 0) {
        $description = 'تخفيض معتمد لحجز المقعد ' . $reservationCode;
        try {
            $voucherIds['discount'] = create_automated_student_voucher($pdo, [
                'type' => 'adjustment',
                'voucher_date' => $date,
                'student_id' => $studentId,
                'school_id' => $schoolId,
                'party_name' => $partyName,
                'description' => $description,
                'related_module' => 'seat_reservation_discount',
                'related_id' => $reservationId,
                'created_by' => $createdBy,
                'adjustment_reason' => 'تخفيض حجز مقعد',
            ], [
                ['account_id' => (int) $accounts['discount_expense'], 'debit' => $discountAmount, 'credit' => 0, 'description' => 'مصروف تخفيض - ' . $reservationCode],
                ['account_id' => $receivablesAccountId, 'debit' => 0, 'credit' => $discountAmount, 'description' => 'تخفيض ذمم الطالب - ' . $reservationCode],
            ]);
        } catch (Throwable $exception) {
            error_log('[reservation-accounting:discount-voucher] ' . $exception->getMessage());
            throw new RuntimeException('تعذر إنشاء سند تخفيض حجز المقعد.', 0, $exception);
        }
    }

    return $voucherIds;
}

/**
 * Posts only the difference between the reservation's currently posted
 * entitlement and its edited values. Original vouchers stay immutable and
 * the adjustment remains visible in the audit trail and account statements.
 */
function adjust_reservation_financial_effects(PDO $pdo, array $data): ?int
{
    $reservationId = (int) ($data['reservation_id'] ?? 0);
    $academicYearId = (int) ($data['academic_year_id'] ?? 0);
    $grossFee = max(0.0, (float) ($data['gross_fee'] ?? 0));
    $discountAmount = max(0.0, min((float) ($data['discount_amount'] ?? 0), $grossFee));
    $reservationCode = clean_string($data['reservation_code'] ?? '');
    if ($reservationId <= 0 || $academicYearId <= 0 || $grossFee <= 0.001) {
        throw new RuntimeException('بيانات الأثر المالي المعدل للحجز غير مكتملة.');
    }

    $currentNetByAccount = [];
    $postedRows = fetch_all(
        $pdo,
        "SELECT voucher_entries.account_id,
                COALESCE(SUM(voucher_entries.debit - voucher_entries.credit), 0) AS net_amount
         FROM vouchers
         INNER JOIN voucher_entries
                 ON voucher_entries.voucher_id = vouchers.id
                AND voucher_entries.deleted_at IS NULL
         WHERE vouchers.related_id = ?
           AND vouchers.related_module IN ('seat_reservation_fee', 'seat_reservation_discount', 'seat_reservation_edit')
           AND vouchers.status = 'posted'
           AND vouchers.deleted_at IS NULL
         GROUP BY voucher_entries.account_id",
        [$reservationId]
    );
    foreach ($postedRows as $row) {
        $currentNetByAccount[(int) $row['account_id']] = (float) $row['net_amount'];
    }

    $desiredNetByAccount = [];
    if (!academic_year_is_future($pdo, $academicYearId)) {
        $accounts = ensure_student_finance_accounts($pdo, $academicYearId);
        foreach (reservation_registration_entries($accounts, $grossFee, $discountAmount, $reservationCode) as $entry) {
            $accountId = (int) $entry['account_id'];
            $desiredNetByAccount[$accountId] = ($desiredNetByAccount[$accountId] ?? 0.0)
                + (float) $entry['debit'] - (float) $entry['credit'];
        }
    } else {
        academic_year_deferred_revenue_account_id($academicYearId, $pdo);
    }

    $entries = [];
    $accountIds = array_unique(array_merge(array_keys($currentNetByAccount), array_keys($desiredNetByAccount)));
    foreach ($accountIds as $accountId) {
        $difference = ($desiredNetByAccount[$accountId] ?? 0.0) - ($currentNetByAccount[$accountId] ?? 0.0);
        if (abs($difference) <= 0.001) {
            continue;
        }
        $entries[] = [
            'account_id' => (int) $accountId,
            'debit' => $difference > 0 ? $difference : 0,
            'credit' => $difference < 0 ? abs($difference) : 0,
            'description' => 'فرق تعديل حجز المقعد ' . $reservationCode,
        ];
    }
    if (!$entries) {
        return null;
    }

    ensure_balanced_entries($entries);
    $voucherId = create_automated_student_voucher($pdo, [
        'type' => 'adjustment',
        'voucher_date' => clean_string($data['voucher_date'] ?? '') ?: date('Y-m-d'),
        'student_id' => (int) ($data['student_id'] ?? 0),
        'school_id' => (int) ($data['school_id'] ?? 0),
        'party_name' => clean_string($data['student_name'] ?? ''),
        'description' => 'قيد فرق تعديل حجز المقعد ' . $reservationCode,
        'related_module' => 'seat_reservation_edit',
        'related_id' => $reservationId,
        'created_by' => (int) ($data['created_by'] ?? ($_SESSION['user_id'] ?? 0)),
        'adjustment_reason' => 'تعديل بيانات الحجز والاستحقاق المالي',
    ], $entries);

    audit_log_action($pdo, 'adjust_reservation_accounting', 'students', 'vouchers', $voucherId, [
        'posted_net_by_account' => $currentNetByAccount,
    ], [
        'reservation_id' => $reservationId,
        'gross_fee' => $grossFee,
        'discount_amount' => $discountAmount,
        'desired_net_by_account' => $desiredNetByAccount,
        'entries' => $entries,
    ]);

    return $voucherId;
}

function deferred_student_revenue_recognition_entries(
    int $deferredAccountId,
    int $receivablesAccountId,
    float $amount,
    string $paymentCode
): array {
    $amount = max(0.0, $amount);
    return [
        [
            'account_id' => $deferredAccountId,
            'debit' => $amount,
            'credit' => 0,
            'description' => 'إطفاء الأقساط المستلمة مقدماً - ' . $paymentCode,
        ],
        [
            'account_id' => $receivablesAccountId,
            'debit' => 0,
            'credit' => $amount,
            'description' => 'تسديد ذمم الطالب من المقبوض مقدماً - ' . $paymentCode,
        ],
    ];
}

function deferred_account_reconciliation_entries(
    int $deferredAccountId,
    int $receivablesAccountId,
    float $amount,
    string $academicYearName
): array {
    $amount = round(max(0.0, $amount), 2);
    if ($amount <= 0.001) {
        return [];
    }

    return [
        [
            'account_id' => $deferredAccountId,
            'debit' => $amount,
            'credit' => 0,
            'description' => 'تصفير الأقساط المستلمة مقدماً للعام الدراسي ' . $academicYearName,
        ],
        [
            'account_id' => $receivablesAccountId,
            'debit' => 0,
            'credit' => $amount,
            'description' => 'توزيع المقبوض مقدماً على ذمم طلاب العام الدراسي ' . $academicYearName,
        ],
    ];
}

/**
 * Clears legacy or unlinked balances that remain in an annual deferred account
 * after payment-level recognition. A debit balance is never hidden automatically.
 */
function reconcile_academic_year_deferred_account(
    PDO $pdo,
    int $academicYearId,
    int $createdBy,
    string $postingDate
): array {
    $year = fetch_one(
        $pdo,
        "SELECT id, name FROM academic_years
         WHERE id = ? AND status = 'active' AND deleted_at IS NULL
         LIMIT 1",
        [$academicYearId]
    );
    if (!$year) {
        throw new RuntimeException('تعذر تسوية الأقساط المستلمة مقدماً: السنة الدراسية غير موجودة.');
    }

    $deferredAccountId = academic_year_deferred_revenue_account_id($academicYearId, $pdo);
    $receivablesAccountId = student_receivables_account_id($academicYearId, $pdo);
    $netCreditBalance = round((float) fetch_value(
        $pdo,
        "SELECT COALESCE(SUM(voucher_entries.credit - voucher_entries.debit), 0)
         FROM voucher_entries
         INNER JOIN vouchers ON vouchers.id = voucher_entries.voucher_id
         WHERE voucher_entries.account_id = ?
           AND voucher_entries.deleted_at IS NULL
           AND vouchers.status = 'posted'
           AND vouchers.deleted_at IS NULL",
        [$deferredAccountId],
        0
    ), 2);

    if ($netCreditBalance < -0.001) {
        throw new RuntimeException(
            'حساب الأقساط المستلمة مقدماً للعام الدراسي ' . $year['name']
            . ' يحمل رصيداً مديناً غير طبيعي مقداره ' . money_iqd(abs($netCreditBalance))
            . '، ويجب مراجعته قبل إقفال السنة.'
        );
    }

    $voucherId = null;
    if ($netCreditBalance > 0.001) {
        $entries = deferred_account_reconciliation_entries(
            $deferredAccountId,
            $receivablesAccountId,
            $netCreditBalance,
            (string) $year['name']
        );
        ensure_balanced_entries($entries);
        $voucherId = create_automated_student_voucher($pdo, [
            'type' => 'journal',
            'voucher_date' => $postingDate,
            'description' => 'تسوية وتصفير الأقساط المستلمة مقدماً للعام الدراسي ' . $year['name'],
            'related_module' => 'deferred_account_reconciliation',
            'related_id' => $academicYearId,
            'created_by' => $createdBy,
            'method' => 'other',
        ], $entries);
    }

    $remainingBalance = round((float) fetch_value(
        $pdo,
        "SELECT COALESCE(SUM(voucher_entries.credit - voucher_entries.debit), 0)
         FROM voucher_entries
         INNER JOIN vouchers ON vouchers.id = voucher_entries.voucher_id
         WHERE voucher_entries.account_id = ?
           AND voucher_entries.deleted_at IS NULL
           AND vouchers.status = 'posted'
           AND vouchers.deleted_at IS NULL",
        [$deferredAccountId],
        0
    ), 2);
    if (abs($remainingBalance) > 0.001) {
        throw new RuntimeException(
            'لم يتم تصفير حساب الأقساط المستلمة مقدماً للعام الدراسي ' . $year['name']
            . '؛ الرصيد المتبقي ' . money_iqd($remainingBalance) . '.'
        );
    }

    return [
        'academic_year_id' => $academicYearId,
        'deferred_account_id' => $deferredAccountId,
        'receivables_account_id' => $receivablesAccountId,
        'amount_reconciled' => max(0.0, $netCreditBalance),
        'remaining_balance' => $remainingBalance,
        'voucher_id' => $voucherId,
    ];
}

function reconcile_prior_academic_year_deferred_accounts(
    PDO $pdo,
    int $currentAcademicYearId,
    int $createdBy = 0
): array {
    $currentYear = fetch_one(
        $pdo,
        "SELECT id, start_date FROM academic_years
         WHERE id = ? AND status = 'active' AND deleted_at IS NULL
         LIMIT 1",
        [$currentAcademicYearId]
    );
    if (!$currentYear || empty($currentYear['start_date'])) {
        return ['years_checked' => 0, 'amount_reconciled' => 0.0, 'items' => []];
    }

    if ($createdBy <= 0) {
        $createdBy = (int) fetch_value(
            $pdo,
            "SELECT id FROM users
             WHERE status = 'active' AND deleted_at IS NULL
             ORDER BY id
             LIMIT 1",
            [],
            0
        );
    }
    if ($createdBy <= 0) {
        throw new RuntimeException('تعذر تحديد المستخدم المنظم لتسوية الأرصدة المقدمة القديمة.');
    }

    $priorYears = fetch_all(
        $pdo,
        "SELECT academic_years.id, academic_years.name
         FROM academic_years
         INNER JOIN accounts
           ON accounts.code = CONCAT('2200-Y', academic_years.id)
          AND accounts.deleted_at IS NULL
         WHERE academic_years.start_date < ?
           AND academic_years.status = 'active'
           AND academic_years.deleted_at IS NULL
         ORDER BY academic_years.start_date",
        [(string) $currentYear['start_date']]
    );
    $summary = [
        'years_checked' => count($priorYears),
        'amount_reconciled' => 0.0,
        'items' => [],
    ];
    if (!$priorYears) {
        return $summary;
    }

    $ownsTransaction = !$pdo->inTransaction();
    if ($ownsTransaction) {
        $pdo->beginTransaction();
    }
    try {
        foreach ($priorYears as $priorYear) {
            $item = reconcile_academic_year_deferred_account(
                $pdo,
                (int) $priorYear['id'],
                $createdBy,
                (string) $currentYear['start_date']
            );
            $summary['amount_reconciled'] += (float) ($item['amount_reconciled'] ?? 0);
            $summary['items'][] = $item;
        }
        log_audit(
            $pdo,
            'reconcile_prior_deferred_accounts',
            'academic_years',
            $currentAcademicYearId,
            null,
            $summary
        );
        if ($ownsTransaction) {
            $pdo->commit();
        }
    } catch (Throwable $exception) {
        if ($ownsTransaction && $pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $exception;
    }
    return $summary;
}

function deferred_payment_source_balances(PDO $pdo, int $paymentId, int $preferredAccountId): array
{
    if ($paymentId <= 0) {
        return [];
    }

    return fetch_all(
        $pdo,
        "SELECT voucher_entries.account_id, accounts.code, accounts.name,
                SUM(voucher_entries.credit - voucher_entries.debit) AS available_amount
         FROM voucher_entries
         INNER JOIN vouchers ON vouchers.id = voucher_entries.voucher_id
         INNER JOIN accounts ON accounts.id = voucher_entries.account_id
         WHERE (
                vouchers.payment_id = ?
                OR (vouchers.related_module = 'payments' AND vouchers.related_id = ?)
               )
           AND vouchers.status = 'posted'
           AND vouchers.deleted_at IS NULL
           AND voucher_entries.deleted_at IS NULL
           AND accounts.deleted_at IS NULL
           AND (voucher_entries.account_id = ? OR accounts.code = '2200')
         GROUP BY voucher_entries.account_id, accounts.code, accounts.name
         HAVING SUM(voucher_entries.credit - voucher_entries.debit) > 0.001
         ORDER BY CASE WHEN voucher_entries.account_id = ? THEN 0
                       WHEN accounts.code = '2200' THEN 1 ELSE 2 END,
                  voucher_entries.account_id",
        [$paymentId, $paymentId, $preferredAccountId, $preferredAccountId]
    );
}

function posted_account_net_credit_balance(PDO $pdo, int $accountId): float
{
    if ($accountId <= 0) {
        return 0.0;
    }

    return round((float) fetch_value(
        $pdo,
        "SELECT COALESCE(SUM(voucher_entries.credit - voucher_entries.debit), 0)
         FROM voucher_entries
         INNER JOIN vouchers ON vouchers.id = voucher_entries.voucher_id
         WHERE voucher_entries.account_id = ?
           AND voucher_entries.deleted_at IS NULL
           AND vouchers.status = 'posted'
           AND vouchers.deleted_at IS NULL",
        [$accountId],
        0
    ), 2);
}

function reservation_registration_posted_totals(
    PDO $pdo,
    int $reservationId,
    int $receivablesAccountId,
    int $discountExpenseAccountId,
    int $tuitionRevenueAccountId
): array {
    $totals = fetch_one(
        $pdo,
        "SELECT
            COALESCE(SUM(CASE WHEN voucher_entries.account_id = ?
                THEN voucher_entries.debit - voucher_entries.credit ELSE 0 END), 0) AS receivables,
            COALESCE(SUM(CASE WHEN voucher_entries.account_id = ?
                THEN voucher_entries.debit - voucher_entries.credit ELSE 0 END), 0) AS discount_expense,
            COALESCE(SUM(CASE WHEN voucher_entries.account_id = ?
                THEN voucher_entries.credit - voucher_entries.debit ELSE 0 END), 0) AS tuition_revenue
         FROM vouchers AS entitlement
         INNER JOIN voucher_entries
           ON voucher_entries.voucher_id = entitlement.id
          AND voucher_entries.deleted_at IS NULL
         WHERE entitlement.related_module IN ('seat_reservation_fee', 'seat_reservation_discount')
           AND entitlement.related_id = ?
           AND entitlement.status = 'posted'
           AND entitlement.deleted_at IS NULL
           AND NOT EXISTS (
               SELECT 1
               FROM vouchers AS reversal
               WHERE reversal.related_module = 'future_reservation_entitlement_reversal'
                 AND reversal.related_id = entitlement.id
                 AND reversal.status = 'posted'
                 AND reversal.deleted_at IS NULL
           )",
        [
            $receivablesAccountId,
            $discountExpenseAccountId,
            $tuitionRevenueAccountId,
            $reservationId,
        ]
    ) ?? [];

    return [
        'receivables' => round((float) ($totals['receivables'] ?? 0), 2),
        'discount_expense' => round((float) ($totals['discount_expense'] ?? 0), 2),
        'tuition_revenue' => round((float) ($totals['tuition_revenue'] ?? 0), 2),
    ];
}

function deferred_payment_recognition_entries(
    array $sourceBalances,
    int $receivablesAccountId,
    float $requiredAmount,
    string $paymentCode
): array {
    $remaining = max(0.0, $requiredAmount);
    $recognizedAmount = 0.0;
    $entries = [];
    foreach ($sourceBalances as $source) {
        if ($remaining <= 0.001) {
            break;
        }
        $available = max(0.0, (float) ($source['available_amount'] ?? 0));
        $sourceAccountId = (int) ($source['account_id'] ?? 0);
        $amount = min($remaining, $available);
        if ($sourceAccountId <= 0 || $amount <= 0.001) {
            continue;
        }
        $entries[] = [
            'account_id' => $sourceAccountId,
            'debit' => $amount,
            'credit' => 0,
            'description' => 'إطفاء الأقساط المستلمة مقدماً - ' . $paymentCode,
        ];
        $remaining -= $amount;
        $recognizedAmount += $amount;
    }

    if ($recognizedAmount > 0.001) {
        $entries[] = [
            'account_id' => $receivablesAccountId,
            'debit' => 0,
            'credit' => $recognizedAmount,
            'description' => 'تسديد ذمم الطالب من المقبوض مقدماً - ' . $paymentCode,
        ];
    }

    return [
        'entries' => $entries,
        'recognized_amount' => round($recognizedAmount, 2),
        'unmatched_amount' => round(max(0.0, $remaining), 2),
    ];
}

/**
 * Opens a school year's deferred reservations. Entitlement and approved
 * discounts are recognized first, then prior collections are moved from the
 * annual deferred-revenue liability to the annual student receivables account.
 */
function recognize_deferred_student_revenue_for_year(PDO $pdo, int $academicYearId, int $createdBy = 0): array
{
    if ($createdBy <= 0 && database_table_exists($pdo, 'users')) {
        $createdBy = (int) fetch_value(
            $pdo,
            "SELECT id FROM users
             WHERE status = 'active' AND deleted_at IS NULL
             ORDER BY id
             LIMIT 1",
            [],
            0
        );
    }
    if ($createdBy <= 0) {
        throw new RuntimeException('تعذر تحديد المستخدم المنظم لقيود فتح السنة الدراسية.');
    }

    $year = fetch_one(
        $pdo,
        "SELECT * FROM academic_years WHERE id = ? AND status = 'active' AND deleted_at IS NULL LIMIT 1",
        [$academicYearId]
    );
    if (!$year) {
        throw new RuntimeException('تعذر فتح الإيرادات المقدمة: السنة الدراسية غير موجودة أو غير نشطة.');
    }

    $deferredAccountId = academic_year_deferred_revenue_account_id($academicYearId, $pdo);
    $receivablesAccountId = student_receivables_account_id($academicYearId, $pdo);
    $discountExpression = database_column_exists($pdo, 'discounts', 'seat_reservation_id')
        ? "COALESCE((SELECT SUM(discounts.amount) FROM discounts
                    WHERE discounts.seat_reservation_id = seat_reservations.id
                      AND discounts.status = 'approved' AND discounts.deleted_at IS NULL), 0)"
        : '0';
    $reservations = fetch_all(
        $pdo,
        "SELECT seat_reservations.*,
                {$discountExpression} AS discount_amount,
                COALESCE((SELECT SUM(installments.total_amount) FROM installments
                          WHERE installments.seat_reservation_id = seat_reservations.id
                            AND installments.status <> 'void' AND installments.deleted_at IS NULL), 0) AS net_fee,
                COALESCE(students.annual_fee, 0) AS student_annual_fee,
                COALESCE(classes.annual_fee, 0) AS class_annual_fee
         FROM seat_reservations
         LEFT JOIN students ON students.id = seat_reservations.student_id
            AND students.deleted_at IS NULL
         LEFT JOIN classes ON classes.id = seat_reservations.requested_class_id
            AND classes.deleted_at IS NULL
         WHERE seat_reservations.academic_year_id = ?
           AND seat_reservations.status <> 'cancelled'
           AND seat_reservations.deleted_at IS NULL
         ORDER BY seat_reservations.id",
        [$academicYearId]
    );

    $summary = [
        'academic_year_id' => $academicYearId,
        'reservations_total' => count($reservations),
        'reservations_recognized' => 0,
        'reservations_without_fee' => 0,
        'registration_mismatch_count' => 0,
        'registration_mismatches' => [],
        'gross_tuition_expected' => 0.0,
        'discount_expense_expected' => 0.0,
        'receivables_expected' => 0.0,
        'payments_recognized' => 0,
        'amount_recognized' => 0.0,
        'amount_already_recognized' => 0.0,
        'amount_unmatched' => 0.0,
    ];
    $financeAccounts = ensure_student_finance_accounts($pdo, $academicYearId);
    foreach ($reservations as $reservation) {
        $netFee = max(0.0, (float) ($reservation['net_fee'] ?? 0));
        $discountAmount = max(0.0, (float) ($reservation['discount_amount'] ?? 0));
        $classAnnualFee = max(0.0, (float) ($reservation['class_annual_fee'] ?? 0));
        $storedAnnualFee = $classAnnualFee > 0.001
            ? $classAnnualFee
            : max(0.0, (float) ($reservation['student_annual_fee'] ?? 0));
        $grossFee = $netFee > 0.001
            ? $netFee + $discountAmount
            : max($storedAnnualFee, $discountAmount);
        if ($grossFee <= 0.001) {
            $summary['reservations_without_fee']++;
            continue;
        }
        $discountAmount = min($discountAmount, $grossFee);
        $expectedReceivable = max(0.0, $grossFee - $discountAmount);
        $summary['gross_tuition_expected'] += $grossFee;
        $summary['discount_expense_expected'] += $discountAmount;
        $summary['receivables_expected'] += $expectedReceivable;

        $voucherIds = register_reservation_financial_effects($pdo, [
            'reservation_id' => (int) $reservation['id'],
            'reservation_code' => (string) $reservation['reservation_code'],
            'student_id' => (int) $reservation['student_id'],
            'student_name' => (string) $reservation['student_name'],
            'school_id' => (int) $reservation['requested_school_id'],
            'academic_year_id' => $academicYearId,
            'gross_fee' => $grossFee,
            'discount_amount' => $discountAmount,
            'voucher_date' => (string) $year['start_date'],
            'created_by' => $createdBy,
            'force_recognition' => true,
        ]);
        if (!empty($voucherIds['tuition']) || !empty($voucherIds['discount'])) {
            $summary['reservations_recognized']++;
        }

        $posted = reservation_registration_posted_totals(
            $pdo,
            (int) $reservation['id'],
            (int) $financeAccounts['receivables'],
            (int) $financeAccounts['discount_expense'],
            (int) $financeAccounts['tuition_revenue']
        );
        if (abs($posted['receivables'] - $expectedReceivable) > 1.0
            || abs($posted['discount_expense'] - $discountAmount) > 1.0
            || abs($posted['tuition_revenue'] - $grossFee) > 1.0) {
            $summary['registration_mismatch_count']++;
            if (count($summary['registration_mismatches']) < 10) {
                $summary['registration_mismatches'][] = [
                    'reservation_id' => (int) $reservation['id'],
                    'reservation_code' => (string) $reservation['reservation_code'],
                    'expected' => [
                        'receivables' => $expectedReceivable,
                        'discount_expense' => $discountAmount,
                        'tuition_revenue' => $grossFee,
                    ],
                    'posted' => $posted,
                ];
            }
        }
    }
    $summary['gross_tuition_expected'] = round($summary['gross_tuition_expected'], 2);
    $summary['discount_expense_expected'] = round($summary['discount_expense_expected'], 2);
    $summary['receivables_expected'] = round($summary['receivables_expected'], 2);

    $payments = fetch_all(
        $pdo,
        "SELECT payments.*, year_allocations.year_amount
         FROM payments
         INNER JOIN (
             SELECT payment_allocations.payment_id, SUM(payment_allocations.allocated_amount) AS year_amount
             FROM payment_allocations
             INNER JOIN installments ON installments.id = payment_allocations.installment_id
                AND installments.deleted_at IS NULL
             WHERE installments.academic_year_id = ?
               AND payment_allocations.deleted_at IS NULL
             GROUP BY payment_allocations.payment_id
         ) AS year_allocations ON year_allocations.payment_id = payments.id
         WHERE payments.payment_status = 'completed'
           AND payments.deleted_at IS NULL
         ORDER BY payments.id",
        [$academicYearId]
    );
    $unmatchedPayments = [];
    foreach ($payments as $payment) {
        $module = deferred_revenue_recognition_module($academicYearId);
        $alreadyRecognizedAmount = max(0.0, (float) fetch_value(
            $pdo,
            "SELECT COALESCE(SUM(voucher_entries.credit - voucher_entries.debit), 0)
             FROM voucher_entries
             INNER JOIN vouchers ON vouchers.id = voucher_entries.voucher_id
             WHERE (
                    vouchers.payment_id = ?
                    OR (vouchers.related_module = 'payments' AND vouchers.related_id = ?)
                    OR (vouchers.related_module = ? AND vouchers.related_id = ?)
                   )
               AND vouchers.status = 'posted'
               AND vouchers.deleted_at IS NULL
               AND voucher_entries.account_id = ?
               AND voucher_entries.deleted_at IS NULL",
            [
                (int) $payment['id'],
                (int) $payment['id'],
                $module,
                (int) $payment['id'],
                $receivablesAccountId,
            ],
            0
        ));
        $requiredAmount = max(
            0.0,
            (float) $payment['year_amount'] - $alreadyRecognizedAmount
        );
        $summary['amount_already_recognized'] += min(
            (float) $payment['year_amount'],
            $alreadyRecognizedAmount
        );
        if ($requiredAmount <= 0.001) {
            continue;
        }

        $sourceBalances = deferred_payment_source_balances(
            $pdo,
            (int) $payment['id'],
            $deferredAccountId
        );
        $recognition = deferred_payment_recognition_entries(
            $sourceBalances,
            $receivablesAccountId,
            $requiredAmount,
            (string) $payment['payment_code']
        );
        $amount = (float) $recognition['recognized_amount'];
        if ($amount > 0.001 && !empty($recognition['entries'])) {
            create_automated_student_voucher($pdo, [
                'type' => 'journal',
                'voucher_date' => (string) $year['start_date'],
                'student_id' => (int) $payment['student_id'],
                'payment_id' => (int) $payment['id'],
                'school_id' => cashbox_school_id_for_student($pdo, (int) $payment['student_id']),
                'party_name' => (string) $payment['payer_name'],
                'description' => 'تحويل الإيراد المقبوض مقدماً إلى ذمم الطلاب للعام الدراسي ' . $year['name'],
                'related_module' => $module,
                'related_id' => (int) $payment['id'],
                'created_by' => $createdBy,
                'method' => 'other',
            ], $recognition['entries']);
            $summary['payments_recognized']++;
            $summary['amount_recognized'] += $amount;
        }
        if ((float) $recognition['unmatched_amount'] > 0.001) {
            $unmatchedPayments[] = [
                'payment' => $payment,
                'module' => $module,
                'amount' => (float) $recognition['unmatched_amount'],
            ];
        }
    }

    /*
     * Older imports can have a correct annual deferred balance without a
     * payment-level voucher link. Allocate that balance to the actual student
     * payments before using any aggregate reconciliation.
     */
    foreach ($unmatchedPayments as &$unmatchedPayment) {
        $availableAnnualDeferred = max(
            0.0,
            posted_account_net_credit_balance($pdo, $deferredAccountId)
        );
        $amount = min((float) $unmatchedPayment['amount'], $availableAnnualDeferred);
        if ($amount <= 0.001) {
            continue;
        }
        $payment = $unmatchedPayment['payment'];
        $entries = deferred_student_revenue_recognition_entries(
            $deferredAccountId,
            $receivablesAccountId,
            $amount,
            (string) $payment['payment_code']
        );
        create_automated_student_voucher($pdo, [
            'type' => 'journal',
            'voucher_date' => (string) $year['start_date'],
            'student_id' => (int) $payment['student_id'],
            'payment_id' => (int) $payment['id'],
            'school_id' => cashbox_school_id_for_student($pdo, (int) $payment['student_id']),
            'party_name' => (string) $payment['payer_name'],
            'description' => 'مطابقة المقبوض المقدم مع ذمم الطالب للعام الدراسي ' . $year['name'],
            'related_module' => (string) $unmatchedPayment['module'],
            'related_id' => (int) $payment['id'],
            'created_by' => $createdBy,
            'method' => 'other',
        ], $entries);
        $unmatchedPayment['amount'] = round((float) $unmatchedPayment['amount'] - $amount, 2);
        $summary['payments_recognized']++;
        $summary['amount_recognized'] += $amount;
    }
    unset($unmatchedPayment);
    $summary['amount_unmatched'] = round(array_sum(array_column($unmatchedPayments, 'amount')), 2);

    $accountReconciliation = reconcile_academic_year_deferred_account(
        $pdo,
        $academicYearId,
        $createdBy,
        (string) $year['start_date']
    );
    $summary['deferred_account_reconciliation'] = $accountReconciliation;
    $summary['residual_amount_recognized'] = (float) ($accountReconciliation['amount_reconciled'] ?? 0);
    $summary['amount_recognized'] += $summary['residual_amount_recognized'];
    $summary['deferred_account_remaining_balance'] = (float) ($accountReconciliation['remaining_balance'] ?? 0);

    log_audit($pdo, 'recognize_deferred_student_revenue', 'academic_years', $academicYearId, null, $summary);
    return $summary;
}

function assert_academic_year_opening_recognition_complete(
    array $summary,
    string $academicYearName,
    bool $requirePaymentMatching = true,
    bool $requireRegistrationMatching = true
): void
{
    $issues = [];
    if ($requireRegistrationMatching && (int) ($summary['registration_mismatch_count'] ?? 0) > 0) {
        $issues[] = 'قيود استحقاق أو تخفيض غير مطابقة لعدد '
            . (int) $summary['registration_mismatch_count'] . ' من الحجوزات';
    }
    if ($requirePaymentMatching && (float) ($summary['amount_unmatched'] ?? 0) > 1.0) {
        $issues[] = 'مقبوضات غير مرتبطة بذمم الطلاب بقيمة '
            . money_iqd((float) $summary['amount_unmatched']);
    }
    if (abs((float) ($summary['deferred_account_remaining_balance'] ?? 0)) > 1.0) {
        $issues[] = 'رصيد باقٍ في حساب الأقساط المستلمة مقدماً بقيمة '
            . money_iqd((float) $summary['deferred_account_remaining_balance']);
    }

    if ($issues) {
        throw new RuntimeException(
            'لم يكتمل تحويل حجوزات العام الدراسي ' . $academicYearName . ': '
            . implode('، ', $issues) . '. تم إلغاء الإقفال بالكامل لحماية الأرصدة.'
        );
    }
}

function recognize_started_academic_year_deferred_revenue(
    PDO $pdo,
    ?int $academicYearId = null,
    int $createdBy = 0,
    bool $force = false
): ?array
{
    $year = $academicYearId
        ? fetch_one($pdo, "SELECT * FROM academic_years WHERE id=? AND status='active' AND deleted_at IS NULL", [$academicYearId])
        : current_academic_year($pdo);
    if (!$year || empty($year['start_date'])) {
        return null;
    }

    $academicYearId = (int) $year['id'];
    $marker = 'deferred_revenue_opened_y' . $academicYearId;
    $previouslyMarked = (string) fetch_value(
        $pdo,
        "SELECT setting_value FROM system_settings WHERE setting_key=? AND deleted_at IS NULL LIMIT 1",
        [$marker],
        ''
    ) === '1';

    if (!$force && strcmp((string) $year['start_date'], date('Y-m-d')) > 0) {
        $openedByClosure = academic_year_opened_by_financial_closure($pdo, $academicYearId);
        if (!$openedByClosure) {
            return null;
        }
    }

    $ownsTransaction = !$pdo->inTransaction();
    if ($ownsTransaction) {
        $pdo->beginTransaction();
    }
    try {
        $summary = recognize_deferred_student_revenue_for_year($pdo, $academicYearId, $createdBy);
        $summary['previously_marked'] = $previouslyMarked;
        $pdo->prepare(
            "INSERT INTO system_settings (setting_key,setting_value,setting_type,group_name,is_public,created_at)
             VALUES (?, '1', 'boolean', 'accounting', 0, NOW())
             ON DUPLICATE KEY UPDATE setting_value='1',deleted_at=NULL,updated_at=NOW()"
        )->execute([$marker]);
        if ($ownsTransaction) {
            $pdo->commit();
        }
        return $summary;
    } catch (Throwable $exception) {
        if ($ownsTransaction && $pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $exception;
    }
}

function create_student_discount_voucher(PDO $pdo, array $data): int
{
    $amount = max(0, (float) ($data['amount'] ?? 0));
    if ($amount <= 0) {
        throw new RuntimeException('مبلغ التخفيض يجب أن يكون أكبر من صفر.');
    }

    return create_automated_student_voucher($pdo, [
        'type' => 'adjustment',
        'voucher_date' => $data['voucher_date'] ?? date('Y-m-d'),
        'student_id' => (int) ($data['student_id'] ?? 0),
        'school_id' => (int) ($data['school_id'] ?? 0),
        'party_name' => $data['student_name'] ?? '',
        'description' => 'تخفيض قسط الطالب - ' . clean_string($data['reason'] ?? ''),
        'related_module' => 'discounts',
        'related_id' => (int) ($data['discount_id'] ?? 0),
        'created_by' => (int) ($data['created_by'] ?? ($_SESSION['user_id'] ?? 0)),
        'adjustment_reason' => clean_string($data['reason'] ?? 'تخفيض قسط'),
    ], [
        ['account_id' => discount_expense_account_id(), 'debit' => $amount, 'credit' => 0, 'description' => 'مصروف تخفيض أقساط'],
        ['account_id' => student_receivables_account_id((int) ($data['academic_year_id'] ?? 0), $pdo), 'debit' => 0, 'credit' => $amount, 'description' => 'تخفيض ذمم الطلاب'],
    ]);
}

function create_student_exemption_voucher(PDO $pdo, array $data): int
{
    $amount = max(0, (float) ($data['amount'] ?? 0));
    if ($amount <= 0) {
        throw new RuntimeException('مبلغ الإعفاء يجب أن يكون أكبر من صفر.');
    }

    return create_automated_student_voucher($pdo, [
        'type' => 'adjustment',
        'voucher_date' => $data['voucher_date'] ?? date('Y-m-d'),
        'student_id' => (int) ($data['student_id'] ?? 0),
        'school_id' => (int) ($data['school_id'] ?? 0),
        'party_name' => $data['student_name'] ?? '',
        'description' => 'إعفاء من قسط الطالب - ' . clean_string($data['reason'] ?? ''),
        'related_module' => 'exemptions',
        'related_id' => (int) ($data['exemption_id'] ?? 0),
        'created_by' => (int) ($data['created_by'] ?? ($_SESSION['user_id'] ?? 0)),
        'adjustment_reason' => clean_string($data['reason'] ?? 'إعفاء قسط'),
    ], [
        ['account_id' => exemption_expense_account_id(), 'debit' => $amount, 'credit' => 0, 'description' => 'مصروف إعفاء أقساط'],
        ['account_id' => student_receivables_account_id((int) ($data['academic_year_id'] ?? 0), $pdo), 'debit' => 0, 'credit' => $amount, 'description' => 'تخفيض ذمم الطلاب بالإعفاء'],
    ]);
}

function student_outstanding_amounts_by_year(PDO $pdo, int $studentId, float $amount): array
{
    $left = max(0.0, $amount);
    $amounts = [];
    if ($studentId <= 0 || $left <= 0) {
        return $amounts;
    }

    $installments = fetch_all(
        $pdo,
        "SELECT academic_year_id, remaining_amount
         FROM installments
         WHERE student_id = ?
           AND deleted_at IS NULL
           AND remaining_amount > 0
           AND status NOT IN ('void', 'full_exempt')
         ORDER BY due_date ASC, sequence_number ASC, id ASC",
        [$studentId]
    );
    foreach ($installments as $installment) {
        if ($left <= 0.001) {
            break;
        }
        $allocated = min((float) $installment['remaining_amount'], $left);
        $yearId = (int) ($installment['academic_year_id'] ?? 0);
        if ($yearId > 0 && $allocated > 0) {
            $amounts[$yearId] = ($amounts[$yearId] ?? 0.0) + $allocated;
        }
        $left -= $allocated;
    }

    return $amounts;
}

/**
 * Applies an approved manual settlement across a student's oldest outstanding installments.
 * The caller must already be inside the voucher transaction.
 */
function apply_student_settlement_effect(PDO $pdo, int $voucherId, array $data): array
{
    $studentId = (int) ($data['student_id'] ?? 0);
    $amount = normalize_amount($data['amount'] ?? 0);
    $kind = ($data['kind'] ?? '') === 'full' ? 'full' : 'partial';
    $reason = clean_string($data['reason'] ?? '') ?: 'سند تسوية طالب';
    $createdBy = (int) ($data['created_by'] ?? ($_SESSION['user_id'] ?? 0));

    if ($voucherId <= 0 || $studentId <= 0 || $amount <= 0) {
        throw new RuntimeException('بيانات تسوية الطالب غير مكتملة.');
    }
    if (!database_column_exists($pdo, 'exemptions', 'voucher_id')) {
        throw new RuntimeException('تحديث قاعدة بيانات التسويات لم يكتمل. افتح النظام مرة أخرى لتطبيق التحديث التلقائي.');
    }

    $installments = fetch_all(
        $pdo,
        "SELECT id, installment_code, total_amount, paid_amount, remaining_amount
         FROM installments
         WHERE student_id = ?
           AND deleted_at IS NULL
           AND remaining_amount > 0
           AND status NOT IN ('void', 'full_exempt')
         ORDER BY due_date ASC, sequence_number ASC, id ASC
         FOR UPDATE",
        [$studentId]
    );
    $available = array_sum(array_map(static fn(array $installment): float => (float) $installment['remaining_amount'], $installments));
    if ($available <= 0.001) {
        throw new RuntimeException('لا توجد ذمة متبقية على الطالب لإجراء التسوية.');
    }
    if ($amount > $available + 0.001) {
        throw new RuntimeException('مبلغ التسوية أكبر من المتبقي بذمة الطالب.');
    }

    $exemptionStatement = $pdo->prepare(
        "INSERT INTO exemptions (student_id, installment_id, voucher_id, amount, exemption_type, reason, approved_by, status, created_by, created_at)
         VALUES (?, ?, ?, ?, ?, ?, ?, 'approved', ?, NOW())"
    );
    $installmentStatement = $pdo->prepare(
        "UPDATE installments
         SET total_amount = ?, remaining_amount = ?, updated_at = NOW()
         WHERE id = ? AND deleted_at IS NULL"
    );

    $left = $amount;
    $effects = [];
    foreach ($installments as $installment) {
        if ($left <= 0.001) {
            break;
        }

        $allocated = min((float) $installment['remaining_amount'], $left);
        if ($allocated <= 0) {
            continue;
        }

        $newTotal = max((float) $installment['paid_amount'], (float) $installment['total_amount'] - $allocated);
        $newRemaining = max(0, (float) $installment['remaining_amount'] - $allocated);
        $installmentStatement->execute([$newTotal, $newRemaining, (int) $installment['id']]);

        $lineReason = $reason . ' - ' . $installment['installment_code'];
        $exemptionStatement->execute([$studentId, (int) $installment['id'], $voucherId, $allocated, $kind, $lineReason, $createdBy ?: null, $createdBy ?: null]);
        $effectId = (int) $pdo->lastInsertId();

        recalculate_payment_installment($pdo, (int) $installment['id']);
        $effects[] = [
            'installment_id' => (int) $installment['id'],
            'installment_code' => $installment['installment_code'],
            'amount' => $allocated,
            'effect_type' => 'exemption',
            'effect_id' => $effectId,
        ];
        $left -= $allocated;
    }

    if ($left > 0.001) {
        throw new RuntimeException('تعذر توزيع مبلغ التسوية على أقساط الطالب.');
    }

    log_audit($pdo, 'apply_student_settlement', 'vouchers', $voucherId, null, [
        'student_id' => $studentId,
        'kind' => $kind,
        'amount' => $amount,
        'effects' => $effects,
    ]);

    return $effects;
}

/**
 * Moves legacy partial student settlements from discounts to exemptions.
 *
 * Older builds posted partial settlements to account 5100 and the discounts
 * table. This repair is idempotent and leaves genuine registration discounts
 * untouched because it only targets vouchers from student_settlements.
 */
function normalize_student_settlement_accounting(PDO $pdo): array
{
    $result = [
        'effects_moved' => 0,
        'voucher_entries_moved' => 0,
        'financial_movements_moved' => 0,
    ];

    foreach (['accounts', 'vouchers', 'voucher_entries', 'financial_movements', 'discounts', 'exemptions'] as $table) {
        if (!database_table_exists($pdo, $table)) {
            return $result;
        }
    }
    if (
        !database_column_exists($pdo, 'discounts', 'voucher_id')
        || !database_column_exists($pdo, 'exemptions', 'voucher_id')
    ) {
        return $result;
    }

    $discountAccountId = (int) fetch_value(
        $pdo,
        "SELECT id FROM accounts WHERE code = '5100' AND deleted_at IS NULL LIMIT 1",
        [],
        0
    );
    $exemptionAccountId = (int) fetch_value(
        $pdo,
        "SELECT id FROM accounts WHERE code = '5200' AND deleted_at IS NULL LIMIT 1",
        [],
        0
    );
    if ($discountAccountId <= 0 || $exemptionAccountId <= 0 || $discountAccountId === $exemptionAccountId) {
        return $result;
    }

    $legacyEffects = fetch_all(
        $pdo,
        "SELECT discounts.id,
                discounts.student_id,
                discounts.installment_id,
                discounts.voucher_id,
                discounts.amount,
                discounts.reason,
                discounts.approved_by,
                discounts.created_by,
                discounts.created_at
         FROM discounts
         INNER JOIN vouchers
            ON vouchers.id = discounts.voucher_id
           AND vouchers.related_module = 'student_settlements'
           AND vouchers.status = 'posted'
           AND vouchers.deleted_at IS NULL
         WHERE discounts.status = 'approved'
           AND discounts.deleted_at IS NULL
         ORDER BY discounts.id ASC"
    );
    if (!$legacyEffects) {
        return $result;
    }

    $ownsTransaction = !$pdo->inTransaction();
    if ($ownsTransaction) {
        $pdo->beginTransaction();
    }

    try {
        $now = date('Y-m-d H:i:s');
        $findExemption = $pdo->prepare(
            "SELECT id
             FROM exemptions
             WHERE voucher_id = ?
               AND installment_id = ?
               AND amount = ?
               AND status = 'approved'
               AND deleted_at IS NULL
             LIMIT 1"
        );
        $insertExemption = $pdo->prepare(
            "INSERT INTO exemptions
                (student_id, installment_id, voucher_id, amount, exemption_type, reason, approved_by, status, created_by, created_at, updated_at)
             VALUES (?, ?, ?, ?, 'partial', ?, ?, 'approved', ?, ?, ?)"
        );
        $archiveDiscount = $pdo->prepare(
            "UPDATE discounts SET deleted_at = ?, updated_at = ? WHERE id = ? AND deleted_at IS NULL"
        );
        $entryAssignments = ['account_id = ?'];
        if (database_column_exists($pdo, 'voucher_entries', 'description')) {
            $entryAssignments[] = "description = REPLACE(REPLACE(COALESCE(description, ''), 'تخفيض جزئي', 'إعفاء جزئي'), 'تخفيض ذمم', 'إطفاء ذمم')";
        }
        if (database_column_exists($pdo, 'voucher_entries', 'statement')) {
            $entryAssignments[] = "statement = REPLACE(REPLACE(COALESCE(statement, ''), 'تخفيض جزئي', 'إعفاء جزئي'), 'تخفيض ذمم', 'إطفاء ذمم')";
        }
        $entryHasUpdatedAt = database_column_exists($pdo, 'voucher_entries', 'updated_at');
        if ($entryHasUpdatedAt) {
            $entryAssignments[] = 'updated_at = ?';
        }
        $moveEntry = $pdo->prepare(
            'UPDATE voucher_entries SET ' . implode(', ', $entryAssignments)
            . ' WHERE voucher_id = ? AND account_id = ? AND debit > 0 AND deleted_at IS NULL'
        );

        $movementAssignments = ["account_id = ?", "type = 'exemption'"];
        if (database_column_exists($pdo, 'financial_movements', 'description')) {
            $movementAssignments[] = "description = REPLACE(REPLACE(COALESCE(description, ''), 'تخفيض جزئي', 'إعفاء جزئي'), 'تخفيض ذمم', 'إطفاء ذمم')";
        }
        $movementHasUpdatedAt = database_column_exists($pdo, 'financial_movements', 'updated_at');
        if ($movementHasUpdatedAt) {
            $movementAssignments[] = 'updated_at = ?';
        }
        $moveMovement = $pdo->prepare(
            'UPDATE financial_movements SET ' . implode(', ', $movementAssignments)
            . " WHERE reference_type = 'vouchers' AND reference_id = ? AND account_id = ? AND debit > 0 AND deleted_at IS NULL"
        );

        $processedVouchers = [];
        foreach ($legacyEffects as $effect) {
            $voucherId = (int) $effect['voucher_id'];
            $installmentId = (int) $effect['installment_id'];
            $amount = (float) $effect['amount'];

            $findExemption->execute([$voucherId, $installmentId, $amount]);
            if (!$findExemption->fetchColumn()) {
                $insertExemption->execute([
                    (int) $effect['student_id'],
                    $installmentId ?: null,
                    $voucherId,
                    $amount,
                    (string) $effect['reason'],
                    !empty($effect['approved_by']) ? (int) $effect['approved_by'] : null,
                    !empty($effect['created_by']) ? (int) $effect['created_by'] : null,
                    (string) ($effect['created_at'] ?: $now),
                    $now,
                ]);
            }

            $archiveDiscount->execute([$now, $now, (int) $effect['id']]);
            $result['effects_moved'] += $archiveDiscount->rowCount();

            if (!isset($processedVouchers[$voucherId])) {
                $entryParams = [$exemptionAccountId];
                if ($entryHasUpdatedAt) {
                    $entryParams[] = $now;
                }
                array_push($entryParams, $voucherId, $discountAccountId);
                $moveEntry->execute($entryParams);
                $result['voucher_entries_moved'] += $moveEntry->rowCount();

                $movementParams = [$exemptionAccountId];
                if ($movementHasUpdatedAt) {
                    $movementParams[] = $now;
                }
                array_push($movementParams, $voucherId, $discountAccountId);
                $moveMovement->execute($movementParams);
                $result['financial_movements_moved'] += $moveMovement->rowCount();
                $processedVouchers[$voucherId] = true;
            }
        }

        if (array_sum($result) > 0) {
            log_audit($pdo, 'normalize_student_settlements', 'accounting', 0, null, $result);
        }

        if ($ownsTransaction) {
            $pdo->commit();
        }
    } catch (Throwable $exception) {
        if ($ownsTransaction && $pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $exception;
    }

    return $result;
}

function reverse_student_settlement_effect(PDO $pdo, int $voucherId): array
{
    if ($voucherId <= 0 || !database_column_exists($pdo, 'discounts', 'voucher_id') || !database_column_exists($pdo, 'exemptions', 'voucher_id')) {
        return [];
    }

    $discounts = fetch_all(
        $pdo,
        "SELECT id, installment_id, amount FROM discounts
         WHERE voucher_id = ? AND status = 'approved' AND deleted_at IS NULL
         FOR UPDATE",
        [$voucherId]
    );
    $exemptions = fetch_all(
        $pdo,
        "SELECT id, installment_id, amount FROM exemptions
         WHERE voucher_id = ? AND status = 'approved' AND deleted_at IS NULL
         FOR UPDATE",
        [$voucherId]
    );
    $effects = array_merge(
        array_map(static fn(array $row): array => ['table' => 'discounts', ...$row], $discounts),
        array_map(static fn(array $row): array => ['table' => 'exemptions', ...$row], $exemptions)
    );
    if (!$effects) {
        return [];
    }

    $restoreInstallment = $pdo->prepare(
        "UPDATE installments
         SET total_amount = total_amount + ?, remaining_amount = remaining_amount + ?, updated_at = NOW()
         WHERE id = ? AND deleted_at IS NULL"
    );
    $deleteDiscount = $pdo->prepare("UPDATE discounts SET deleted_at = NOW(), updated_at = NOW() WHERE id = ?");
    $deleteExemption = $pdo->prepare("UPDATE exemptions SET deleted_at = NOW(), updated_at = NOW() WHERE id = ?");
    $installmentIds = [];

    foreach ($effects as $effect) {
        $installmentId = (int) ($effect['installment_id'] ?? 0);
        if ($installmentId > 0) {
            $restoreInstallment->execute([(float) $effect['amount'], (float) $effect['amount'], $installmentId]);
            $installmentIds[$installmentId] = true;
        }

        if ($effect['table'] === 'discounts') {
            $deleteDiscount->execute([(int) $effect['id']]);
        } else {
            $deleteExemption->execute([(int) $effect['id']]);
        }
    }

    foreach (array_keys($installmentIds) as $installmentId) {
        recalculate_payment_installment($pdo, (int) $installmentId);
    }

    log_audit($pdo, 'reverse_student_settlement', 'vouchers', $voucherId, ['effects' => $effects], null);
    return $effects;
}

function school_cashbox_table_ready(PDO $pdo): bool
{
    return database_table_exists($pdo, 'school_cashbox_movements');
}

function cashbox_type_label(?string $type): string
{
    return ($type ?? 'cash') === 'pos' ? 'POS / دفع إلكتروني' : 'نقدي';
}

function cashbox_type_for_payment_method(?string $method): string
{
    return in_array($method, ['bank_transfer', 'card'], true) ? 'pos' : 'cash';
}

function ensure_user_cashbox(PDO $pdo, int $userId, string $type = 'cash', ?int $createdBy = null): int
{
    if ($userId <= 0 || !database_table_exists($pdo, 'user_cashboxes')) {
        return 0;
    }

    $type = $type === 'pos' ? 'pos' : 'cash';
    static $cache = [];
    $cacheKey = spl_object_id($pdo) . ':' . $userId . ':' . $type;
    if (isset($cache[$cacheKey])) {
        return $cache[$cacheKey];
    }
    $userName = (string) fetch_value(
        $pdo,
        "SELECT name FROM users WHERE id = ? AND deleted_at IS NULL LIMIT 1",
        [$userId],
        ''
    );
    if ($userName === '') {
        throw new RuntimeException('المستخدم المطلوب إنشاء صندوق له غير موجود.');
    }

    $boxLabel = $type === 'pos' ? 'صندوق POS - ' : 'صندوق النقد - ';
    $cashboxSql = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite'
        ? "INSERT INTO user_cashboxes (user_id, cashbox_type, name, status, created_by, created_at)
           VALUES (?, ?, ?, 'active', ?, NOW())
           ON CONFLICT(user_id, cashbox_type) DO UPDATE SET
             name = excluded.name, status = 'active', deleted_at = NULL, updated_at = NOW()"
        : "INSERT INTO user_cashboxes (user_id, cashbox_type, name, status, created_by, created_at)
           VALUES (?, ?, ?, 'active', ?, NOW())
           ON DUPLICATE KEY UPDATE name = VALUES(name), status = 'active', deleted_at = NULL, updated_at = NOW()";
    $pdo->prepare($cashboxSql)->execute([$userId, $type, $boxLabel . $userName, $createdBy ?: null]);

    $cashboxId = (int) fetch_value(
        $pdo,
        "SELECT id FROM user_cashboxes WHERE user_id = ? AND cashbox_type = ? AND deleted_at IS NULL LIMIT 1",
        [$userId, $type],
        0
    );
    ensure_user_cashbox_account($pdo, $userId, $type, $createdBy, $cashboxId);

    return $cache[$cacheKey] = $cashboxId;
}

function user_cashbox_account_code(int $userId, string $type = 'cash'): string
{
    return ($type === 'pos' ? '1020-U' : '1000-U') . max(0, $userId);
}

function user_cashbox_account_metadata_from_code(?string $code): ?array
{
    if (!preg_match('/^(1000|1020)-U([1-9][0-9]*)$/', trim((string) $code), $matches)) {
        return null;
    }

    return [
        'user_id' => (int) $matches[2],
        'cashbox_type' => $matches[1] === '1020' ? 'pos' : 'cash',
    ];
}

function user_cashbox_account_metadata(PDO $pdo, int $accountId): ?array
{
    if ($accountId <= 0) {
        return null;
    }
    $code = (string) fetch_value(
        $pdo,
        'SELECT code FROM accounts WHERE id = ? AND deleted_at IS NULL LIMIT 1',
        [$accountId],
        ''
    );
    return user_cashbox_account_metadata_from_code($code);
}

function existing_user_cashbox_account_id(PDO $pdo, int $userId, string $type = 'cash'): int
{
    if ($userId <= 0 || !database_table_exists($pdo, 'accounts')) {
        return 0;
    }

    $type = $type === 'pos' ? 'pos' : 'cash';
    if (
        database_table_exists($pdo, 'user_cashboxes')
        && database_column_exists($pdo, 'user_cashboxes', 'account_id')
    ) {
        $linkedAccountId = (int) fetch_value(
            $pdo,
            "SELECT user_cashboxes.account_id
             FROM user_cashboxes
             INNER JOIN accounts ON accounts.id = user_cashboxes.account_id
                AND accounts.deleted_at IS NULL
                AND accounts.status = 'active'
             WHERE user_cashboxes.user_id = ?
               AND user_cashboxes.cashbox_type = ?
               AND user_cashboxes.status = 'active'
               AND user_cashboxes.deleted_at IS NULL
             LIMIT 1",
            [$userId, $type],
            0
        );
        if ($linkedAccountId > 0) {
            return $linkedAccountId;
        }
    }

    return (int) fetch_value(
        $pdo,
        "SELECT id FROM accounts WHERE code = ? AND status = 'active' AND deleted_at IS NULL LIMIT 1",
        [user_cashbox_account_code($userId, $type)],
        0
    );
}

function ensure_user_cashbox_account(
    PDO $pdo,
    int $userId,
    string $type = 'cash',
    ?int $createdBy = null,
    int $cashboxId = 0
): int {
    if ($userId <= 0 || !database_table_exists($pdo, 'accounts')) {
        return 0;
    }

    $type = $type === 'pos' ? 'pos' : 'cash';
    static $cache = [];
    $cacheKey = spl_object_id($pdo) . ':' . $userId . ':' . $type;
    if (isset($cache[$cacheKey])) {
        return $cache[$cacheKey];
    }

    $userName = (string) fetch_value(
        $pdo,
        "SELECT name FROM users WHERE id = ? AND deleted_at IS NULL LIMIT 1",
        [$userId],
        ''
    );
    if ($userName === '') {
        throw new RuntimeException('المستخدم المطلوب إنشاء حساب صندوق له غير موجود.');
    }

    if ($cashboxId <= 0 && database_table_exists($pdo, 'user_cashboxes')) {
        $cashboxId = ensure_user_cashbox($pdo, $userId, $type, $createdBy);
        if (isset($cache[$cacheKey])) {
            return $cache[$cacheKey];
        }
    }

    $parentCode = $type === 'pos' ? '1020' : '1000';
    $parentId = ensure_system_account($pdo, $parentCode);
    $parent = fetch_one(
        $pdo,
        'SELECT account_type_id FROM accounts WHERE id = ? AND deleted_at IS NULL LIMIT 1',
        [$parentId]
    );
    if (!$parent) {
        throw new RuntimeException('تعذر تحديد الحساب الأب لصندوق المستخدم.');
    }

    $accountCode = user_cashbox_account_code($userId, $type);
    $accountName = ($type === 'pos' ? 'صندوق POS - ' : 'صندوق النقد - ') . $userName;
    $accountId = (int) fetch_value(
        $pdo,
        'SELECT id FROM accounts WHERE code = ? LIMIT 1',
        [$accountCode],
        0
    );
    if ($accountId > 0) {
        $pdo->prepare(
            "UPDATE accounts
             SET account_type_id = ?, parent_id = ?, name = ?, status = 'active', deleted_at = NULL, updated_at = NOW()
             WHERE id = ?"
        )->execute([(int) $parent['account_type_id'], $parentId, $accountName, $accountId]);
    } else {
        $pdo->prepare(
            "INSERT INTO accounts (account_type_id, parent_id, code, name, status, created_at)
             VALUES (?, ?, ?, ?, 'active', NOW())"
        )->execute([(int) $parent['account_type_id'], $parentId, $accountCode, $accountName]);
        $accountId = (int) $pdo->lastInsertId();
    }

    if (
        $cashboxId > 0
        && database_table_exists($pdo, 'user_cashboxes')
        && database_column_exists($pdo, 'user_cashboxes', 'account_id')
    ) {
        $pdo->prepare(
            'UPDATE user_cashboxes SET account_id = ?, name = ?, status = \'active\', deleted_at = NULL, updated_at = NOW() WHERE id = ?'
        )->execute([$accountId, $accountName, $cashboxId]);
    }

    return $cache[$cacheKey] = $accountId;
}

function ensure_all_user_cashbox_accounts(PDO $pdo): array
{
    if (
        !database_table_exists($pdo, 'users')
        || !database_table_exists($pdo, 'accounts')
    ) {
        return [];
    }

    $hiddenCondition = database_column_exists($pdo, 'users', 'is_hidden') ? ' AND is_hidden = 0' : '';
    $users = fetch_all(
        $pdo,
        "SELECT id FROM users WHERE deleted_at IS NULL AND status = 'active'{$hiddenCondition} ORDER BY id"
    );
    $accounts = [];
    foreach ($users as $user) {
        $userId = (int) $user['id'];
        if (database_table_exists($pdo, 'user_cashboxes')) {
            ensure_user_cashbox($pdo, $userId, 'cash', $userId);
            ensure_user_cashbox($pdo, $userId, 'pos', $userId);
        }
        $accounts[$userId] = [
            'cash' => ensure_user_cashbox_account($pdo, $userId, 'cash', $userId),
            'pos' => ensure_user_cashbox_account($pdo, $userId, 'pos', $userId),
        ];
    }

    return $accounts;
}

/**
 * Reclassifies legacy entries from the shared cash/POS parent accounts to the
 * account of the user who owned the original transaction.
 */
function normalize_user_cashbox_accounting(PDO $pdo): array
{
    $result = [
        'users' => 0,
        'financial_movements' => 0,
        'voucher_entries' => 0,
    ];
    if (
        !database_table_exists($pdo, 'accounts')
        || !database_table_exists($pdo, 'users')
        || !database_table_exists($pdo, 'financial_movements')
        || !database_table_exists($pdo, 'voucher_entries')
        || !database_table_exists($pdo, 'vouchers')
    ) {
        return $result;
    }

    $accountMap = ensure_all_user_cashbox_accounts($pdo);
    if (!$accountMap) {
        return $result;
    }
    $result['users'] = count($accountMap);

    $parentAccounts = [
        'cash' => ensure_system_account($pdo, '1000'),
        'pos' => ensure_system_account($pdo, '1020'),
    ];
    $legacyBankAccountId = (int) fetch_value(
        $pdo,
        "SELECT id FROM accounts WHERE code = '1010' AND deleted_at IS NULL LIMIT 1",
        [],
        0
    );
    $voucherOwnerExpression = database_column_exists($pdo, 'vouchers', 'created_by')
        ? (database_column_exists($pdo, 'vouchers', 'organized_by') ? 'COALESCE(voucher.created_by, voucher.organized_by)' : 'voucher.created_by')
        : (database_column_exists($pdo, 'vouchers', 'organized_by') ? 'voucher.organized_by' : '0');
    $voucherOwnerParameter = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite'
        ? 'CAST(? AS INTEGER)'
        : '?';

    $ownsTransaction = !$pdo->inTransaction();
    if ($ownsTransaction) {
        $pdo->beginTransaction();
    }
    try {
        $moveFinancial = $pdo->prepare(
            'UPDATE financial_movements
             SET account_id = ?, updated_at = NOW()
             WHERE account_id = ? AND created_by = ? AND deleted_at IS NULL'
        );
        $moveVoucherEntries = $pdo->prepare(
            "UPDATE voucher_entries AS entry
             SET account_id = ?, updated_at = NOW()
             WHERE entry.account_id = ?
               AND entry.deleted_at IS NULL
               AND EXISTS (
                   SELECT 1 FROM vouchers AS voucher
                   WHERE voucher.id = entry.voucher_id
                     AND {$voucherOwnerExpression} = {$voucherOwnerParameter}
               )"
        );
        $moveLegacyElectronicMovements = $legacyBankAccountId > 0
            && database_table_exists($pdo, 'payments')
            && database_column_exists($pdo, 'payments', 'payment_method') ? $pdo->prepare(
            "UPDATE financial_movements
             SET account_id = ?, updated_at = NOW()
             WHERE account_id = ?
               AND created_by = ?
               AND deleted_at IS NULL
               AND reference_type = 'payments'
               AND reference_id IN (
                   SELECT id FROM payments
                   WHERE payment_method IN ('bank_transfer', 'card')
                     AND deleted_at IS NULL
               )"
        ) : null;
        $moveLegacyElectronicEntries = $legacyBankAccountId > 0
            && database_column_exists($pdo, 'vouchers', 'method') ? $pdo->prepare(
            "UPDATE voucher_entries AS entry
             SET account_id = ?, updated_at = NOW()
             WHERE entry.account_id = ?
               AND entry.deleted_at IS NULL
               AND EXISTS (
                   SELECT 1 FROM vouchers AS voucher
                   WHERE voucher.id = entry.voucher_id
                     AND voucher.method IN ('bank_transfer', 'card')
                     AND voucher.deleted_at IS NULL
                     AND {$voucherOwnerExpression} = {$voucherOwnerParameter}
               )"
        ) : null;
        foreach ($accountMap as $userId => $userAccounts) {
            foreach (['cash', 'pos'] as $type) {
                $moveFinancial->execute([(int) $userAccounts[$type], $parentAccounts[$type], (int) $userId]);
                $result['financial_movements'] += $moveFinancial->rowCount();

                $moveVoucherEntries->execute([(int) $userAccounts[$type], $parentAccounts[$type], (int) $userId]);
                $result['voucher_entries'] += $moveVoucherEntries->rowCount();
            }

            if ($moveLegacyElectronicMovements) {
                $moveLegacyElectronicMovements->execute([
                    (int) $userAccounts['pos'],
                    $legacyBankAccountId,
                    (int) $userId,
                ]);
                $result['financial_movements'] += $moveLegacyElectronicMovements->rowCount();
            }
            if ($moveLegacyElectronicEntries) {
                $moveLegacyElectronicEntries->execute([
                    (int) $userAccounts['pos'],
                    $legacyBankAccountId,
                    (int) $userId,
                ]);
                $result['voucher_entries'] += $moveLegacyElectronicEntries->rowCount();
            }
        }

        if ($result['financial_movements'] > 0 || $result['voucher_entries'] > 0) {
            log_audit($pdo, 'normalize_user_cashbox_accounts', 'accounts', 0, null, $result);
        }
        if ($ownsTransaction) {
            $pdo->commit();
        }
    } catch (Throwable $exception) {
        if ($ownsTransaction && $pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $exception;
    }

    return $result;
}

function resolve_financial_operator_user_id(
    PDO $pdo,
    mixed $requestedUserId = null,
    ?array $actor = null,
    bool $administratorMayChoose = false,
    bool $anyActorMayChoose = false
): int {
    $actor ??= current_user($pdo);
    $actorId = (int) ($actor['id'] ?? $_SESSION['user_id'] ?? 0);
    if ($actorId <= 0) {
        throw new RuntimeException('تعذر تحديد المستخدم المنفذ للعملية المالية.');
    }

    $operatorId = $actorId;
    if (($anyActorMayChoose || ($administratorMayChoose && is_system_administrator($actor)))
        && (int) $requestedUserId > 0) {
        $operatorId = (int) $requestedUserId;
    }

    static $cache = [];
    $cacheKey = spl_object_id($pdo) . ':' . $operatorId;
    if (isset($cache[$cacheKey])) {
        return $cache[$cacheKey];
    }

    $operator = fetch_one(
        $pdo,
        "SELECT id, name FROM users WHERE id = ? AND status = 'active' AND deleted_at IS NULL LIMIT 1",
        [$operatorId]
    );
    if (!$operator) {
        throw new RuntimeException('الموظف المحدد غير موجود أو أن حسابه غير نشط.');
    }

    ensure_user_cashbox($pdo, $operatorId, 'cash', $actorId);
    ensure_user_cashbox($pdo, $operatorId, 'pos', $actorId);

    return $cache[$cacheKey] = $operatorId;
}

function cashbox_owner_scope_sql(string $column, ?array $user = null): array
{
    if (cashbox_main_accountant_can_view_all($user)) {
        return ['', []];
    }

    $userId = (int) ($user['id'] ?? $_SESSION['user_id'] ?? 0);
    return $userId > 0 ? [' AND ' . $column . ' = ?', [$userId]] : [' AND 1 = 0', []];
}

function cashbox_user_balance(PDO $pdo, int $userId, string $type = 'cash'): float
{
    if ($userId <= 0) {
        return 0.0;
    }

    $type = $type === 'pos' ? 'pos' : 'cash';
    if (database_table_exists($pdo, 'accounts') && database_table_exists($pdo, 'financial_movements')) {
        $accountId = existing_user_cashbox_account_id($pdo, $userId, $type);
        if ($accountId <= 0) {
            $accountId = ensure_user_cashbox_account($pdo, $userId, $type, $userId);
        }
        if ($accountId > 0) {
            return (float) fetch_value(
                $pdo,
                "SELECT COALESCE(SUM(debit - credit), 0)
                 FROM financial_movements
                 WHERE account_id = ? AND deleted_at IS NULL",
                [$accountId],
                0
            );
        }
    }
    if (!school_cashbox_table_ready($pdo)) {
        return 0.0;
    }

    return (float) fetch_value(
        $pdo,
        "SELECT COALESCE(SUM(CASE WHEN direction = 'in' THEN amount ELSE -amount END), 0)
         FROM school_cashbox_movements
         WHERE deleted_at IS NULL AND created_by = ? AND cashbox_type = ?",
        [$userId, $type],
        0
    );
}

function cashbox_user_balances(PDO $pdo, ?array $viewer = null): array
{
    $viewer ??= current_user($pdo);
    if (database_table_exists($pdo, 'accounts') && database_table_exists($pdo, 'financial_movements')) {
        $params = [];
        $ownerCondition = '';
        if (!cashbox_main_accountant_can_view_all($viewer)) {
            $ownerCondition = ' AND users.id = ?';
            $params[] = (int) ($viewer['id'] ?? 0);
        }

        if (
            !database_table_exists($pdo, 'user_cashboxes')
            || !database_column_exists($pdo, 'user_cashboxes', 'account_id')
        ) {
            $driver = (string) $pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
            $cashAccountCode = $driver === 'sqlite'
                ? "'1000-U' || users.id"
                : "CONCAT('1000-U', users.id)";
            $posAccountCode = $driver === 'sqlite'
                ? "'1020-U' || users.id"
                : "CONCAT('1020-U', users.id)";

            return fetch_all(
                $pdo,
                "SELECT users.id AS user_id, users.name AS user_name, users.username,
                        user_cashboxes.name AS cashbox_name, pos_cashboxes.name AS pos_cashbox_name,
                        COALESCE(cash_totals.balance, 0) AS cash_balance,
                        COALESCE(pos_totals.balance, 0) AS pos_balance
                 FROM user_cashboxes
                 INNER JOIN users ON users.id = user_cashboxes.user_id AND users.deleted_at IS NULL
                 LEFT JOIN user_cashboxes AS pos_cashboxes ON pos_cashboxes.user_id = users.id
                    AND pos_cashboxes.cashbox_type = 'pos'
                    AND pos_cashboxes.status = 'active'
                    AND pos_cashboxes.deleted_at IS NULL
                 LEFT JOIN accounts AS cash_accounts ON cash_accounts.code = {$cashAccountCode} AND cash_accounts.deleted_at IS NULL
                 LEFT JOIN accounts AS pos_accounts ON pos_accounts.code = {$posAccountCode} AND pos_accounts.deleted_at IS NULL
                 LEFT JOIN (
                    SELECT account_id, SUM(debit - credit) AS balance
                    FROM financial_movements
                    WHERE deleted_at IS NULL
                    GROUP BY account_id
                 ) AS cash_totals ON cash_totals.account_id = cash_accounts.id
                 LEFT JOIN (
                    SELECT account_id, SUM(debit - credit) AS balance
                    FROM financial_movements
                    WHERE deleted_at IS NULL
                    GROUP BY account_id
                 ) AS pos_totals ON pos_totals.account_id = pos_accounts.id
                 WHERE user_cashboxes.cashbox_type = 'cash'
                   AND user_cashboxes.status = 'active'
                   AND user_cashboxes.deleted_at IS NULL" . $ownerCondition . "
                 ORDER BY users.name",
                $params
            );
        }

        return fetch_all(
            $pdo,
            "SELECT users.id AS user_id, users.name AS user_name, users.username,
                    user_cashboxes.name AS cashbox_name, pos_cashboxes.name AS pos_cashbox_name,
                    COALESCE(cashbox_totals.cash_balance, 0) AS cash_balance,
                    COALESCE(cashbox_totals.pos_balance, 0) AS pos_balance
             FROM user_cashboxes
             INNER JOIN users ON users.id = user_cashboxes.user_id AND users.deleted_at IS NULL
             LEFT JOIN user_cashboxes AS pos_cashboxes ON pos_cashboxes.user_id = users.id
                AND pos_cashboxes.cashbox_type = 'pos'
                AND pos_cashboxes.status = 'active'
                AND pos_cashboxes.deleted_at IS NULL
             LEFT JOIN (
                SELECT balance_cashboxes.user_id,
                       SUM(CASE WHEN balance_cashboxes.cashbox_type = 'cash'
                           THEN COALESCE(financial_movements.debit - financial_movements.credit, 0)
                           ELSE 0 END) AS cash_balance,
                       SUM(CASE WHEN balance_cashboxes.cashbox_type = 'pos'
                           THEN COALESCE(financial_movements.debit - financial_movements.credit, 0)
                           ELSE 0 END) AS pos_balance
                FROM user_cashboxes AS balance_cashboxes
                LEFT JOIN financial_movements
                  ON financial_movements.account_id = balance_cashboxes.account_id
                 AND financial_movements.deleted_at IS NULL
                WHERE balance_cashboxes.status = 'active'
                  AND balance_cashboxes.deleted_at IS NULL
                GROUP BY balance_cashboxes.user_id
             ) AS cashbox_totals ON cashbox_totals.user_id = users.id
             WHERE user_cashboxes.cashbox_type = 'cash'
               AND user_cashboxes.status = 'active'
               AND user_cashboxes.deleted_at IS NULL" . $ownerCondition . "
             ORDER BY users.name",
            $params
        );
    }

    $params = [];
    $ownerCondition = '';
    $movementSchoolCondition = '';
    $visibleSchoolIds = cashbox_visible_school_ids($pdo, $viewer);
    if ($visibleSchoolIds !== null) {
        if ($visibleSchoolIds) {
            $movementSchoolCondition = ' AND school_cashbox_movements.school_id IN (' . implode(',', array_fill(0, count($visibleSchoolIds), '?')) . ')';
            array_push($params, ...$visibleSchoolIds);
        } else {
            $movementSchoolCondition = ' AND 1 = 0';
        }
    }
    if (!cashbox_main_accountant_can_view_all($viewer)) {
        $ownerCondition = ' AND users.id = ?';
        $params[] = (int) ($viewer['id'] ?? 0);
    }

    return fetch_all(
        $pdo,
        "SELECT users.id AS user_id, users.name AS user_name, users.username,
                user_cashboxes.name AS cashbox_name, pos_cashboxes.name AS pos_cashbox_name,
                COALESCE(SUM(CASE WHEN school_cashbox_movements.cashbox_type = 'cash'
                    THEN CASE WHEN school_cashbox_movements.direction = 'in' THEN school_cashbox_movements.amount ELSE -school_cashbox_movements.amount END
                    ELSE 0 END), 0) AS cash_balance,
                COALESCE(SUM(CASE WHEN school_cashbox_movements.cashbox_type = 'pos'
                    THEN CASE WHEN school_cashbox_movements.direction = 'in' THEN school_cashbox_movements.amount ELSE -school_cashbox_movements.amount END
                    ELSE 0 END), 0) AS pos_balance
         FROM user_cashboxes
         INNER JOIN users ON users.id = user_cashboxes.user_id AND users.deleted_at IS NULL
         LEFT JOIN user_cashboxes AS pos_cashboxes ON pos_cashboxes.user_id = users.id
            AND pos_cashboxes.cashbox_type = 'pos'
            AND pos_cashboxes.status = 'active'
            AND pos_cashboxes.deleted_at IS NULL
         LEFT JOIN school_cashbox_movements ON school_cashbox_movements.created_by = users.id
            AND school_cashbox_movements.deleted_at IS NULL
            " . $movementSchoolCondition . "
         WHERE user_cashboxes.cashbox_type = 'cash'
           AND user_cashboxes.status = 'active'
           AND user_cashboxes.deleted_at IS NULL" . $ownerCondition . "
         GROUP BY users.id, users.name, users.username, user_cashboxes.name, pos_cashboxes.name
         ORDER BY users.name",
        $params
    );
}

function cashbox_main_accountant_can_view_all(?array $user): bool
{
    return is_system_administrator($user);
}

function cashbox_current_user(PDO $pdo): ?array
{
    return current_user($pdo);
}

function cashbox_assigned_school_ids_for_user(PDO $pdo, int $userId): array
{
    if ($userId <= 0 || !database_table_exists($pdo, 'user_school_assignments')) {
        return [];
    }

    static $cache = [];
    $cacheKey = spl_object_id($pdo) . ':' . $userId;
    if (isset($cache[$cacheKey])) {
        return $cache[$cacheKey];
    }

    $rows = fetch_all(
        $pdo,
        "SELECT school_id
         FROM user_school_assignments
         WHERE user_id = ?
         ORDER BY id",
        [$userId]
    );

    return $cache[$cacheKey] = array_values(array_unique(array_map('intval', array_column($rows, 'school_id'))));
}

function cashbox_visible_school_ids(PDO $pdo, ?array $user = null): ?array
{
    $user ??= cashbox_current_user($pdo);
    if (cashbox_main_accountant_can_view_all($user)) {
        return null;
    }

    return cashbox_assigned_school_ids_for_user($pdo, (int) ($user['id'] ?? 0));
}

function cashbox_scope_sql(PDO $pdo, string $column = 'school_cashbox_movements.school_id', ?array $user = null): array
{
    $schoolIds = cashbox_visible_school_ids($pdo, $user);
    if ($schoolIds === null) {
        return ['', []];
    }
    if (!$schoolIds) {
        return [' AND 1 = 0', []];
    }

    return [' AND ' . $column . ' IN (' . implode(',', array_fill(0, count($schoolIds), '?')) . ')', $schoolIds];
}

function cashbox_scope_label(PDO $pdo, ?array $user = null): string
{
    $user ??= cashbox_current_user($pdo);
    if (cashbox_main_accountant_can_view_all($user)) {
        return 'كل صناديق المستخدمين';
    }

    $cashboxName = (string) fetch_value(
        $pdo,
        "SELECT name FROM user_cashboxes WHERE user_id = ? AND cashbox_type = 'cash' AND status = 'active' AND deleted_at IS NULL LIMIT 1",
        [(int) ($user['id'] ?? 0)],
        ''
    );
    if ($cashboxName !== '') {
        return $cashboxName;
    }

    $schoolIds = cashbox_visible_school_ids($pdo, $user);
    if (!$schoolIds) {
        return 'لا يوجد صندوق مخصص';
    }

    $schools = cashbox_visible_schools($pdo, $user);
    $names = array_column($schools, 'name');
    if (count($names) <= 2) {
        return implode('، ', $names);
    }

    return count($names) . ' مدارس مخصصة';
}

function cashbox_visible_schools(PDO $pdo, ?array $user = null): array
{
    $user ??= cashbox_current_user($pdo);
    $schoolIds = cashbox_visible_school_ids($pdo, $user);
    if ($schoolIds === null) {
        return fetch_all($pdo, "SELECT id, name FROM schools WHERE deleted_at IS NULL ORDER BY sort_order, name");
    }
    if (!$schoolIds) {
        return [];
    }

    return fetch_all(
        $pdo,
        "SELECT id, name FROM schools WHERE deleted_at IS NULL AND id IN (" . implode(',', array_fill(0, count($schoolIds), '?')) . ") ORDER BY sort_order, name",
        $schoolIds
    );
}

/**
 * Builds the common, permission-aware filters used by the on-screen and printed cashbox statement.
 */
function cashbox_report_conditions(PDO $pdo, array $filters = [], ?array $user = null, string $alias = 'school_cashbox_movements'): array
{
    $user ??= cashbox_current_user($pdo);
    [$ownerSql, $ownerParams] = cashbox_owner_scope_sql($alias . '.created_by', $user);
    [$schoolScopeSql, $schoolScopeParams] = cashbox_scope_sql($pdo, $alias . '.school_id', $user);
    $conditions = [$alias . '.deleted_at IS NULL' . $ownerSql . $schoolScopeSql];
    $params = array_merge($ownerParams, $schoolScopeParams);

    if (!empty($filters['school_id'])) {
        $conditions[] = $alias . '.school_id = ?';
        $params[] = (int) $filters['school_id'];
    }
    if (!empty($filters['direction']) && in_array($filters['direction'], ['in', 'out'], true)) {
        $conditions[] = $alias . '.direction = ?';
        $params[] = $filters['direction'];
    }
    if (!empty($filters['cashbox_type']) && in_array($filters['cashbox_type'], ['cash', 'pos'], true)) {
        $conditions[] = $alias . '.cashbox_type = ?';
        $params[] = $filters['cashbox_type'];
    }
    if (!empty($filters['voucher_type'])) {
        $voucherType = clean_string($filters['voucher_type']);
        if ($voucherType === 'student_payment') {
            $conditions[] = $alias . ".source_type = 'payment'";
        } elseif (in_array($voucherType, ['receipt', 'payment', 'journal', 'adjustment'], true)) {
            $conditions[] = 'COALESCE(vouchers.type, payment_vouchers.type) = ?';
            $params[] = $voucherType;
        }
    }
    if (!empty($filters['date_from'])) {
        $conditions[] = $alias . '.movement_date >= ?';
        $params[] = clean_string($filters['date_from']);
    }
    if (!empty($filters['date_to'])) {
        $conditions[] = $alias . '.movement_date <= ?';
        $params[] = clean_string($filters['date_to']);
    }
    if (cashbox_main_accountant_can_view_all($user) && !empty($filters['created_by_user_id'])) {
        $conditions[] = $alias . '.created_by = ?';
        $params[] = (int) $filters['created_by_user_id'];
    }
    if (!empty($filters['q'])) {
        $term = '%' . clean_string($filters['q']) . '%';
        $conditions[] = "({$alias}.description LIKE ?
            OR payments.payment_code LIKE ?
            OR vouchers.voucher_number LIKE ?
            OR payment_vouchers.voucher_number LIKE ?
            OR students.full_name LIKE ?
            OR students.student_code LIKE ?)";
        array_push($params, $term, $term, $term, $term, $term, $term);
    }

    return [$conditions, $params];
}

function cashbox_report_from_sql(): string
{
    return "FROM school_cashbox_movements
            INNER JOIN schools ON schools.id = school_cashbox_movements.school_id
            LEFT JOIN students ON students.id = school_cashbox_movements.student_id
            LEFT JOIN users ON users.id = school_cashbox_movements.created_by
            LEFT JOIN payments ON payments.id = school_cashbox_movements.payment_id
            LEFT JOIN vouchers ON vouchers.id = school_cashbox_movements.voucher_id
               AND vouchers.deleted_at IS NULL
            LEFT JOIN vouchers AS payment_vouchers ON payment_vouchers.id = payments.voucher_id
               AND payment_vouchers.deleted_at IS NULL";
}

/**
 * Search and document filters narrow the visible rows only. They must not alter
 * the actual balance of the selected cashbox, otherwise a "receipts only" view
 * would incorrectly look like the physical cash balance.
 */
function cashbox_balance_filters(array $filters = []): array
{
    unset($filters['q'], $filters['direction'], $filters['voucher_type']);
    return $filters;
}

/**
 * The opening balance applies every active filter except the selected date range.
 * It makes a filtered cashbox statement reconcile with the actual box balance.
 */
function cashbox_statement_opening_balances(PDO $pdo, array $filters = [], ?array $user = null): array
{
    $dateFrom = clean_string($filters['date_from'] ?? '');
    if ($dateFrom === '') {
        return ['cash_opening' => 0.0, 'pos_opening' => 0.0];
    }

    $openingFilters = cashbox_balance_filters($filters);
    unset($openingFilters['date_from'], $openingFilters['date_to']);
    [$conditions, $params] = cashbox_report_conditions($pdo, $openingFilters, $user);
    $conditions[] = 'school_cashbox_movements.movement_date < ?';
    $params[] = $dateFrom;

    return fetch_one(
        $pdo,
        "SELECT
            COALESCE(SUM(CASE WHEN school_cashbox_movements.cashbox_type = 'cash'
                THEN CASE WHEN school_cashbox_movements.direction = 'in' THEN school_cashbox_movements.amount ELSE -school_cashbox_movements.amount END
                ELSE 0 END), 0) AS cash_opening,
            COALESCE(SUM(CASE WHEN school_cashbox_movements.cashbox_type = 'pos'
                THEN CASE WHEN school_cashbox_movements.direction = 'in' THEN school_cashbox_movements.amount ELSE -school_cashbox_movements.amount END
                ELSE 0 END), 0) AS pos_opening
         " . cashbox_report_from_sql() . "
         WHERE " . implode(' AND ', $conditions),
        $params,
        ['cash_opening' => 0.0, 'pos_opening' => 0.0]
    ) ?: ['cash_opening' => 0.0, 'pos_opening' => 0.0];
}

function cashbox_statement_count(PDO $pdo, array $filters = [], ?array $user = null): int
{
    [$conditions, $params] = cashbox_report_conditions($pdo, $filters, $user);

    return (int) fetch_value(
        $pdo,
        "SELECT COUNT(DISTINCT school_cashbox_movements.id)
         " . cashbox_report_from_sql() . "
         WHERE " . implode(' AND ', $conditions),
        $params,
        0
    );
}

/**
 * Returns cash/POS movements together with the corresponding debit and credit accounts.
 * The account sides are loaded only for vouchers present on the requested page.
 */
function cashbox_statement_rows(
    PDO $pdo,
    array $filters = [],
    ?array $user = null,
    int $limit = 5000,
    int $offset = 0
): array {
    [$conditions, $params] = cashbox_report_conditions($pdo, $filters, $user);
    $limit = max(1, min($limit, 5000));
    $offset = max(0, $offset);
    $opening = cashbox_statement_opening_balances($pdo, $filters, $user);

    $visibleRows = fetch_all(
        $pdo,
        "SELECT school_cashbox_movements.id, school_cashbox_movements.movement_date
         " . cashbox_report_from_sql() . "
         WHERE " . implode(' AND ', $conditions) . "
         ORDER BY school_cashbox_movements.movement_date DESC, school_cashbox_movements.id DESC
         LIMIT " . $limit . " OFFSET " . $offset,
        $params
    );
    if (!$visibleRows) {
        return [];
    }
    $visibleIds = array_fill_keys(array_map(static fn(array $row): int => (int) $row['id'], $visibleRows), true);

    [$balanceConditions, $balanceParams] = cashbox_report_conditions($pdo, cashbox_balance_filters($filters), $user);
    $balanceTotals = fetch_one(
        $pdo,
        "SELECT
            COALESCE(SUM(CASE WHEN school_cashbox_movements.cashbox_type = 'cash' AND school_cashbox_movements.direction = 'in' THEN school_cashbox_movements.amount ELSE 0 END), 0) AS cash_in,
            COALESCE(SUM(CASE WHEN school_cashbox_movements.cashbox_type = 'cash' AND school_cashbox_movements.direction = 'out' THEN school_cashbox_movements.amount ELSE 0 END), 0) AS cash_out,
            COALESCE(SUM(CASE WHEN school_cashbox_movements.cashbox_type = 'pos' AND school_cashbox_movements.direction = 'in' THEN school_cashbox_movements.amount ELSE 0 END), 0) AS pos_in,
            COALESCE(SUM(CASE WHEN school_cashbox_movements.cashbox_type = 'pos' AND school_cashbox_movements.direction = 'out' THEN school_cashbox_movements.amount ELSE 0 END), 0) AS pos_out
         " . cashbox_report_from_sql() . "
         WHERE " . implode(' AND ', $balanceConditions),
        $balanceParams,
        ['cash_in' => 0, 'cash_out' => 0, 'pos_in' => 0, 'pos_out' => 0]
    ) ?: ['cash_in' => 0, 'cash_out' => 0, 'pos_in' => 0, 'pos_out' => 0];
    $cashBalance = (float) ($opening['cash_opening'] ?? 0)
        + (float) $balanceTotals['cash_in'] - (float) $balanceTotals['cash_out'];
    $posBalance = (float) ($opening['pos_opening'] ?? 0)
        + (float) $balanceTotals['pos_in'] - (float) $balanceTotals['pos_out'];

    $oldestVisibleRow = $visibleRows[count($visibleRows) - 1];
    $balanceConditions[] = '(school_cashbox_movements.movement_date > ? OR (school_cashbox_movements.movement_date = ? AND school_cashbox_movements.id >= ?))';
    $balanceParams[] = (string) $oldestVisibleRow['movement_date'];
    $balanceParams[] = (string) $oldestVisibleRow['movement_date'];
    $balanceParams[] = (int) $oldestVisibleRow['id'];
    $allBalanceRows = fetch_all(
        $pdo,
        "SELECT school_cashbox_movements.*, schools.name AS school_name,
                students.student_code, students.full_name,
                users.name AS created_by_name,
                payments.payment_code,
                vouchers.voucher_number,
                COALESCE(vouchers.type, payment_vouchers.type) AS voucher_type,
                COALESCE(school_cashbox_movements.voucher_id, payments.voucher_id) AS accounting_voucher_id
         " . cashbox_report_from_sql() . "
         WHERE " . implode(' AND ', $balanceConditions) . "
         ORDER BY school_cashbox_movements.movement_date DESC, school_cashbox_movements.id DESC",
        $balanceParams
    );

    $rows = [];
    foreach ($allBalanceRows as $row) {
        $amount = (float) ($row['amount'] ?? 0);
        $isOut = ($row['direction'] ?? 'in') === 'out';

        if (($row['cashbox_type'] ?? 'cash') === 'pos') {
            $row['balance_after'] = $posBalance;
            $posBalance += $isOut ? $amount : -$amount;
        } else {
            $row['balance_after'] = $cashBalance;
            $cashBalance += $isOut ? $amount : -$amount;
        }

        if (!isset($visibleIds[(int) $row['id']])) {
            continue;
        }
        $row['receipt_amount'] = $isOut ? 0.0 : $amount;
        $row['payment_amount'] = $isOut ? $amount : 0.0;
        $row['debit_accounts'] = '';
        $row['credit_accounts'] = '';
        $rows[] = $row;
    }

    $voucherIds = array_values(array_unique(array_filter(array_map(
        static fn(array $row): int => (int) ($row['accounting_voucher_id'] ?? 0),
        $rows
    ))));
    if ($voucherIds) {
        $placeholders = implode(',', array_fill(0, count($voucherIds), '?'));
        $accountSideRows = fetch_all(
            $pdo,
            "SELECT voucher_entries.voucher_id,
                    GROUP_CONCAT(DISTINCT CASE WHEN voucher_entries.debit > 0 THEN accounts.name END ORDER BY accounts.code SEPARATOR '، ') AS debit_accounts,
                    GROUP_CONCAT(DISTINCT CASE WHEN voucher_entries.credit > 0 THEN accounts.name END ORDER BY accounts.code SEPARATOR '، ') AS credit_accounts
             FROM voucher_entries
             INNER JOIN accounts ON accounts.id = voucher_entries.account_id
             WHERE voucher_entries.voucher_id IN ({$placeholders})
               AND voucher_entries.deleted_at IS NULL
               AND accounts.deleted_at IS NULL
             GROUP BY voucher_entries.voucher_id",
            $voucherIds
        );
        $accountSidesByVoucher = [];
        foreach ($accountSideRows as $accountSideRow) {
            $accountSidesByVoucher[(int) $accountSideRow['voucher_id']] = $accountSideRow;
        }
        foreach ($rows as &$row) {
            $accountSides = $accountSidesByVoucher[(int) ($row['accounting_voucher_id'] ?? 0)] ?? [];
            $row['debit_accounts'] = (string) ($accountSides['debit_accounts'] ?? '');
            $row['credit_accounts'] = (string) ($accountSides['credit_accounts'] ?? '');
        }
        unset($row);
    }

    return $rows;
}

/**
 * Gives the concise totals displayed above the cashbox statement.
 */
function cashbox_statement_summary(PDO $pdo, array $filters = [], ?array $user = null): array
{
    [$conditions, $params] = cashbox_report_conditions($pdo, $filters, $user);
    $opening = cashbox_statement_opening_balances($pdo, $filters, $user);
    $summary = fetch_one(
        $pdo,
        "SELECT
            COALESCE(SUM(CASE WHEN school_cashbox_movements.direction = 'in' THEN school_cashbox_movements.amount ELSE 0 END), 0) AS total_in,
            COALESCE(SUM(CASE WHEN school_cashbox_movements.direction = 'out' THEN school_cashbox_movements.amount ELSE 0 END), 0) AS total_out,
            COALESCE(SUM(CASE WHEN school_cashbox_movements.cashbox_type = 'cash' AND school_cashbox_movements.direction = 'in' THEN school_cashbox_movements.amount ELSE 0 END), 0) AS cash_in,
            COALESCE(SUM(CASE WHEN school_cashbox_movements.cashbox_type = 'cash' AND school_cashbox_movements.direction = 'out' THEN school_cashbox_movements.amount ELSE 0 END), 0) AS cash_out,
            COALESCE(SUM(CASE WHEN school_cashbox_movements.cashbox_type = 'pos' AND school_cashbox_movements.direction = 'in' THEN school_cashbox_movements.amount ELSE 0 END), 0) AS pos_in,
            COALESCE(SUM(CASE WHEN school_cashbox_movements.cashbox_type = 'pos' AND school_cashbox_movements.direction = 'out' THEN school_cashbox_movements.amount ELSE 0 END), 0) AS pos_out,
            COALESCE(SUM(CASE WHEN school_cashbox_movements.direction = 'out' THEN school_cashbox_movements.amount ELSE 0 END), 0) AS expense_total,
            COALESCE(SUM(CASE WHEN COALESCE(vouchers.type, payment_vouchers.type) = 'journal' THEN school_cashbox_movements.amount ELSE 0 END), 0) AS journal_total,
            COALESCE(SUM(CASE WHEN COALESCE(vouchers.type, payment_vouchers.type) = 'payment' THEN school_cashbox_movements.amount ELSE 0 END), 0) AS payment_voucher_total,
            COALESCE(SUM(CASE WHEN COALESCE(vouchers.type, payment_vouchers.type) = 'receipt' THEN school_cashbox_movements.amount ELSE 0 END), 0) AS receipt_voucher_total,
            COALESCE(SUM(CASE WHEN COALESCE(vouchers.type, payment_vouchers.type) = 'adjustment' THEN school_cashbox_movements.amount ELSE 0 END), 0) AS adjustment_voucher_total
         " . cashbox_report_from_sql() . "
         WHERE " . implode(' AND ', $conditions),
        $params
    ) ?: [
        'total_in' => 0,
        'total_out' => 0,
        'cash_in' => 0,
        'cash_out' => 0,
        'pos_in' => 0,
        'pos_out' => 0,
        'expense_total' => 0,
        'journal_total' => 0,
        'payment_voucher_total' => 0,
        'receipt_voucher_total' => 0,
        'adjustment_voucher_total' => 0,
    ];

    [$balanceConditions, $balanceParams] = cashbox_report_conditions($pdo, cashbox_balance_filters($filters), $user);
    $balanceTotals = fetch_one(
        $pdo,
        "SELECT
            COALESCE(SUM(CASE WHEN school_cashbox_movements.cashbox_type = 'cash' AND school_cashbox_movements.direction = 'in' THEN school_cashbox_movements.amount ELSE 0 END), 0) AS cash_in,
            COALESCE(SUM(CASE WHEN school_cashbox_movements.cashbox_type = 'cash' AND school_cashbox_movements.direction = 'out' THEN school_cashbox_movements.amount ELSE 0 END), 0) AS cash_out,
            COALESCE(SUM(CASE WHEN school_cashbox_movements.cashbox_type = 'pos' AND school_cashbox_movements.direction = 'in' THEN school_cashbox_movements.amount ELSE 0 END), 0) AS pos_in,
            COALESCE(SUM(CASE WHEN school_cashbox_movements.cashbox_type = 'pos' AND school_cashbox_movements.direction = 'out' THEN school_cashbox_movements.amount ELSE 0 END), 0) AS pos_out
         " . cashbox_report_from_sql() . "
         WHERE " . implode(' AND ', $balanceConditions),
        $balanceParams,
        ['cash_in' => 0, 'cash_out' => 0, 'pos_in' => 0, 'pos_out' => 0]
    ) ?: ['cash_in' => 0, 'cash_out' => 0, 'pos_in' => 0, 'pos_out' => 0];

    $summary['cash_opening'] = (float) ($opening['cash_opening'] ?? 0);
    $summary['pos_opening'] = (float) ($opening['pos_opening'] ?? 0);
    $summary['cash_in'] = (float) $balanceTotals['cash_in'];
    $summary['cash_out'] = (float) $balanceTotals['cash_out'];
    $summary['pos_in'] = (float) $balanceTotals['pos_in'];
    $summary['pos_out'] = (float) $balanceTotals['pos_out'];
    $summary['cash_balance'] = $summary['cash_opening'] + $summary['cash_in'] - $summary['cash_out'];
    $summary['pos_balance'] = $summary['pos_opening'] + $summary['pos_in'] - $summary['pos_out'];
    $summary['opening_balance'] = $summary['cash_opening'] + $summary['pos_opening'];
    $summary['closing_balance'] = $summary['cash_balance'] + $summary['pos_balance'];

    return $summary;
}

/**
 * Starts a new cashbox opening balance without deleting any financial history.
 * The old movements remain available to audit through their soft-delete record.
 */
function reset_all_cashboxes(PDO $pdo, int $userId, string $reason): array
{
    if (!school_cashbox_table_ready($pdo)) {
        throw new RuntimeException('سجل حركات الصناديق غير متوفر.');
    }

    $reason = clean_string($reason);
    if ($reason === '') {
        throw new RuntimeException('سبب تصفير الصناديق مطلوب.');
    }

    $before = fetch_one(
        $pdo,
        "SELECT COUNT(*) AS movement_count,
                COALESCE(SUM(CASE WHEN direction = 'in' AND cashbox_type = 'cash' THEN amount ELSE 0 END), 0) AS cash_in,
                COALESCE(SUM(CASE WHEN direction = 'out' AND cashbox_type = 'cash' THEN amount ELSE 0 END), 0) AS cash_out,
                COALESCE(SUM(CASE WHEN direction = 'in' AND cashbox_type = 'pos' THEN amount ELSE 0 END), 0) AS pos_in,
                COALESCE(SUM(CASE WHEN direction = 'out' AND cashbox_type = 'pos' THEN amount ELSE 0 END), 0) AS pos_out
         FROM school_cashbox_movements
         WHERE deleted_at IS NULL"
    ) ?: [];

    $pdo->beginTransaction();
    try {
        $statement = $pdo->prepare(
            "UPDATE school_cashbox_movements
             SET deleted_at = NOW(), updated_at = NOW()
             WHERE deleted_at IS NULL"
        );
        $statement->execute();
        $affected = $statement->rowCount();

        if (database_table_exists($pdo, 'system_settings')) {
            $setting = $pdo->prepare(
                "INSERT INTO system_settings (setting_key, setting_value, setting_type, group_name, created_at)
                 VALUES (?, ?, 'text', 'cashboxes', NOW())
                 ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value), updated_at = NOW()"
            );
            $timestamp = date('Y-m-d H:i:s');
            $setting->execute(['cashboxes_last_reset_at', $timestamp]);
            $setting->execute(['school_cashboxes_backfilled_v1', '1']);
            $setting->execute(['school_cashboxes_pos_backfilled_v1', '1']);
        }

        log_audit($pdo, 'reset_cashboxes', 'school_cashbox_movements', null, $before, [
            'soft_deleted_movements' => $affected,
            'reason' => $reason,
            'reset_by' => $userId,
            'reset_at' => date('Y-m-d H:i:s'),
        ]);
        $pdo->commit();

        return ['affected' => $affected, 'before' => $before];
    } catch (Throwable $exception) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $exception;
    }
}

function cashbox_report_users(PDO $pdo, ?array $user = null): array
{
    $user ??= cashbox_current_user($pdo);
    if (!cashbox_main_accountant_can_view_all($user)) {
        return $user ? [['id' => (int) $user['id'], 'name' => (string) $user['name']]] : [];
    }

    return fetch_all($pdo, "SELECT id, name FROM users WHERE deleted_at IS NULL AND status = 'active' AND is_hidden = 0 ORDER BY name");
}

function cashbox_user_can_access_school(PDO $pdo, ?int $schoolId, ?array $user = null): bool
{
    $schoolId = (int) $schoolId;
    if ($schoolId <= 0) {
        return false;
    }

    $schoolIds = cashbox_visible_school_ids($pdo, $user);
    return $schoolIds === null || in_array($schoolId, $schoolIds, true);
}

function cashbox_user_can_access_student(PDO $pdo, int $studentId, ?array $user = null): bool
{
    if ($studentId <= 0) {
        return false;
    }

    $schoolId = (int) fetch_value(
        $pdo,
        "SELECT school_id FROM students WHERE id = ? AND deleted_at IS NULL",
        [$studentId],
        0
    );

    return cashbox_user_can_access_school($pdo, $schoolId, $user);
}

function cashbox_daily_summary(PDO $pdo, ?array $user = null, ?string $date = null): array
{
    $date ??= date('Y-m-d');
    $user ??= current_user($pdo);
    $userId = (int) ($user['id'] ?? $_SESSION['user_id'] ?? 0);
    if (
        $userId > 0
        && database_table_exists($pdo, 'accounts')
        && database_table_exists($pdo, 'financial_movements')
    ) {
        $cashAccountId = existing_user_cashbox_account_id($pdo, $userId, 'cash');
        $posAccountId = existing_user_cashbox_account_id($pdo, $userId, 'pos');
        if ($cashAccountId <= 0) {
            $cashAccountId = ensure_user_cashbox_account($pdo, $userId, 'cash', $userId);
        }
        if ($posAccountId <= 0) {
            $posAccountId = ensure_user_cashbox_account($pdo, $userId, 'pos', $userId);
        }
        $accountTotals = fetch_all(
            $pdo,
            "SELECT account_id,
                COALESCE(SUM(CASE WHEN movement_date < ? THEN debit - credit ELSE 0 END), 0) AS previous_balance,
                COALESCE(SUM(CASE WHEN movement_date = ? THEN debit ELSE 0 END), 0) AS today_in,
                COALESCE(SUM(CASE WHEN movement_date = ? THEN credit ELSE 0 END), 0) AS today_out
             FROM financial_movements
             WHERE deleted_at IS NULL
               AND account_id IN (?, ?)
               AND movement_date <= ?
             GROUP BY account_id",
            [$date, $date, $date, $cashAccountId, $posAccountId, $date]
        );
        $totalsByAccount = [];
        foreach ($accountTotals as $accountTotal) {
            $totalsByAccount[(int) $accountTotal['account_id']] = $accountTotal;
        }
        $cashTotals = $totalsByAccount[$cashAccountId] ?? [];
        $posTotals = $totalsByAccount[$posAccountId] ?? [];
        $cashPreviousBalance = (float) ($cashTotals['previous_balance'] ?? 0);
        $cashTodayIn = (float) ($cashTotals['today_in'] ?? 0);
        $cashTodayOut = (float) ($cashTotals['today_out'] ?? 0);
        $posPreviousBalance = (float) ($posTotals['previous_balance'] ?? 0);
        $posTodayIn = (float) ($posTotals['today_in'] ?? 0);
        $posTodayOut = (float) ($posTotals['today_out'] ?? 0);
        $previousBalance = $cashPreviousBalance + $posPreviousBalance;
        $todayIn = $cashTodayIn + $posTodayIn;
        $todayOut = $cashTodayOut + $posTodayOut;
        $cashboxName = (string) fetch_value(
            $pdo,
            "SELECT name FROM user_cashboxes
             WHERE user_id = ? AND cashbox_type = 'cash' AND status = 'active' AND deleted_at IS NULL
             LIMIT 1",
            [$userId],
            'صندوق المستخدم'
        );

        return [
            'scope_label' => $cashboxName,
            'previous_balance' => $previousBalance,
            'today_in' => $todayIn,
            'today_out' => $todayOut,
            'current_balance' => $previousBalance + $todayIn - $todayOut,
            'cash_previous_balance' => $cashPreviousBalance,
            'cash_today_in' => $cashTodayIn,
            'cash_today_out' => $cashTodayOut,
            'cash_current_balance' => $cashPreviousBalance + $cashTodayIn - $cashTodayOut,
            'pos_previous_balance' => $posPreviousBalance,
            'pos_today_in' => $posTodayIn,
            'pos_today_out' => $posTodayOut,
            'pos_current_balance' => $posPreviousBalance + $posTodayIn - $posTodayOut,
        ];
    }

    $ownerSql = $userId > 0 ? ' AND school_cashbox_movements.created_by = ?' : ' AND 1 = 0';
    $ownerParams = $userId > 0 ? [$userId] : [];
    [$schoolScopeSql, $schoolScopeParams] = cashbox_scope_sql($pdo, 'school_cashbox_movements.school_id', $user);
    $base = "FROM school_cashbox_movements
             WHERE deleted_at IS NULL" . $ownerSql . $schoolScopeSql;
    $baseParams = array_merge($ownerParams, $schoolScopeParams);

    $totals = fetch_one(
        $pdo,
        "SELECT
            COALESCE(SUM(CASE WHEN movement_date < ?
                THEN CASE WHEN direction = 'in' THEN amount ELSE -amount END ELSE 0 END), 0) AS previous_balance,
            COALESCE(SUM(CASE WHEN movement_date = ? AND direction = 'in' THEN amount ELSE 0 END), 0) AS today_in,
            COALESCE(SUM(CASE WHEN movement_date = ? AND direction = 'out' THEN amount ELSE 0 END), 0) AS today_out,
            COALESCE(SUM(CASE WHEN movement_date < ? AND cashbox_type = 'cash'
                THEN CASE WHEN direction = 'in' THEN amount ELSE -amount END ELSE 0 END), 0) AS cash_previous_balance,
            COALESCE(SUM(CASE WHEN movement_date = ? AND direction = 'out' AND cashbox_type = 'cash' THEN amount ELSE 0 END), 0) AS cash_today_out,
            COALESCE(SUM(CASE WHEN movement_date < ? AND cashbox_type = 'pos'
                THEN CASE WHEN direction = 'in' THEN amount ELSE -amount END ELSE 0 END), 0) AS pos_previous_balance,
            COALESCE(SUM(CASE WHEN movement_date = ? AND direction = 'out' AND cashbox_type = 'pos' THEN amount ELSE 0 END), 0) AS pos_today_out,
            COALESCE(SUM(CASE WHEN movement_date = ? AND direction = 'in' AND cashbox_type = 'pos' THEN amount ELSE 0 END), 0) AS pos_today_in,
            COALESCE(SUM(CASE WHEN movement_date = ? AND direction = 'in' AND cashbox_type = 'cash' THEN amount ELSE 0 END), 0) AS cash_today_in
         " . $base,
        array_merge([$date, $date, $date, $date, $date, $date, $date, $date, $date], $baseParams)
    ) ?? [];
    $previousBalance = (float) ($totals['previous_balance'] ?? 0);
    $todayIn = (float) ($totals['today_in'] ?? 0);
    $todayOut = (float) ($totals['today_out'] ?? 0);
    $posTodayIn = (float) ($totals['pos_today_in'] ?? 0);
    $cashTodayIn = (float) ($totals['cash_today_in'] ?? 0);
    $cashPreviousBalance = (float) ($totals['cash_previous_balance'] ?? 0);
    $cashTodayOut = (float) ($totals['cash_today_out'] ?? 0);
    $posPreviousBalance = (float) ($totals['pos_previous_balance'] ?? 0);
    $posTodayOut = (float) ($totals['pos_today_out'] ?? 0);

    $cashboxName = (string) fetch_value(
        $pdo,
        "SELECT name FROM user_cashboxes
         WHERE user_id = ? AND cashbox_type = 'cash' AND status = 'active' AND deleted_at IS NULL
         LIMIT 1",
        [$userId],
        'صندوق المستخدم'
    );

    return [
        'scope_label' => $cashboxName,
        'previous_balance' => $previousBalance,
        'today_in' => $todayIn,
        'today_out' => $todayOut,
        'current_balance' => $previousBalance + $todayIn - $todayOut,
        'cash_previous_balance' => $cashPreviousBalance,
        'cash_today_in' => $cashTodayIn,
        'cash_today_out' => $cashTodayOut,
        'cash_current_balance' => $cashPreviousBalance + $cashTodayIn - $cashTodayOut,
        'pos_previous_balance' => $posPreviousBalance,
        'pos_today_in' => $posTodayIn,
        'pos_today_out' => $posTodayOut,
        'pos_current_balance' => $posPreviousBalance + $posTodayIn - $posTodayOut,
    ];
}

function cashbox_school_id_for_student(PDO $pdo, ?int $studentId): ?int
{
    if (!$studentId) {
        return null;
    }

    $schoolId = (int) fetch_value(
        $pdo,
        "SELECT school_id FROM students WHERE id = ? AND deleted_at IS NULL",
        [$studentId],
        0
    );

    return $schoolId > 0 ? $schoolId : null;
}

function cashbox_cash_account_id(PDO $pdo): int
{
    return (int) fetch_value(
        $pdo,
        "SELECT id FROM accounts WHERE code = '1000' AND deleted_at IS NULL LIMIT 1",
        [],
        0
    );
}

function cashbox_tracked_account_types(PDO $pdo): array
{
    $accounts = fetch_all(
        $pdo,
        "SELECT id, code
         FROM accounts
         WHERE (
                code IN ('1000', '1010', '1020')
                OR code LIKE '1000-U%'
                OR code LIKE '1020-U%'
               )
           AND deleted_at IS NULL"
    );

    $types = [];
    foreach ($accounts as $account) {
        $code = (string) $account['code'];
        $types[(int) $account['id']] = ($code === '1000' || str_starts_with($code, '1000-U')) ? 'cash' : 'pos';
    }

    return $types;
}

function clear_school_cashbox_movements(PDO $pdo, string $sourceType, int $sourceId): void
{
    if (!school_cashbox_table_ready($pdo)) {
        return;
    }

    $statement = $pdo->prepare(
        "UPDATE school_cashbox_movements
         SET deleted_at = NOW(), updated_at = NOW()
         WHERE source_type = ? AND source_id = ? AND deleted_at IS NULL"
    );
    $statement->execute([$sourceType, $sourceId]);
    if ($statement->rowCount() > 0) {
        invalidate_financial_ui_cache();
    }
}

function record_school_cashbox_movement(PDO $pdo, array $data): void
{
    if (!school_cashbox_table_ready($pdo)) {
        return;
    }

    $schoolId = (int) ($data['school_id'] ?? 0);
    $studentId = !empty($data['student_id']) ? (int) $data['student_id'] : null;
    if ($schoolId <= 0 && $studentId) {
        $schoolId = (int) cashbox_school_id_for_student($pdo, $studentId);
    }
    if ($schoolId <= 0) {
        return;
    }

    $amount = (float) ($data['amount'] ?? 0);
    if ($amount <= 0) {
        return;
    }

    $direction = ($data['direction'] ?? 'in') === 'out' ? 'out' : 'in';
    $cashboxType = ($data['cashbox_type'] ?? 'cash') === 'pos' ? 'pos' : 'cash';
    $sourceType = clean_string($data['source_type'] ?? '');
    $sourceId = (int) ($data['source_id'] ?? 0);
    if ($sourceType === '' || $sourceId <= 0) {
        return;
    }

    $exists = (int) fetch_value(
        $pdo,
        "SELECT COUNT(*)
         FROM school_cashbox_movements
         WHERE deleted_at IS NULL
           AND school_id = ?
           AND source_type = ?
           AND source_id = ?
           AND direction = ?
           AND cashbox_type = ?
           AND ABS(amount - ?) < 0.001",
        [$schoolId, $sourceType, $sourceId, $direction, $cashboxType, $amount],
        0
    );
    if ($exists > 0) {
        return;
    }

    $statement = $pdo->prepare(
        "INSERT INTO school_cashbox_movements
        (school_id, movement_date, direction, cashbox_type, amount, source_type, source_id, payment_id, voucher_id,
         student_id, description, created_by, created_at)
         VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, NOW())"
    );
    $statement->execute([
        $schoolId,
        ($data['movement_date'] ?? '') ?: date('Y-m-d'),
        $direction,
        $cashboxType,
        $amount,
        $sourceType,
        $sourceId,
        !empty($data['payment_id']) ? (int) $data['payment_id'] : null,
        !empty($data['voucher_id']) ? (int) $data['voucher_id'] : null,
        $studentId,
        clean_string($data['description'] ?? ''),
        !empty($data['created_by']) ? (int) $data['created_by'] : (int) ($_SESSION['user_id'] ?? 0),
    ]);
    invalidate_financial_ui_cache();
}

function record_school_cashbox_from_entries(PDO $pdo, array $context, array $entries): void
{
    $trackedAccounts = cashbox_tracked_account_types($pdo);
    if (!$trackedAccounts) {
        return;
    }

    foreach ($entries as $entry) {
        $accountId = (int) ($entry['account_id'] ?? 0);
        if (!isset($trackedAccounts[$accountId])) {
            continue;
        }

        $debit = (float) ($entry['debit'] ?? 0);
        $credit = (float) ($entry['credit'] ?? 0);
        if ($debit > $credit) {
            $direction = 'in';
            $amount = $debit - $credit;
        } elseif ($credit > $debit) {
            $direction = 'out';
            $amount = $credit - $debit;
        } else {
            continue;
        }

        record_school_cashbox_movement($pdo, array_merge($context, [
            'direction' => $direction,
            'cashbox_type' => $trackedAccounts[$accountId],
            'amount' => $amount,
            'description' => ($entry['statement'] ?? $entry['description'] ?? $context['description'] ?? ''),
            'created_by' => (int) (user_cashbox_account_metadata($pdo, $accountId)['user_id'] ?? ($context['created_by'] ?? 0)),
        ]));
    }
}

function payment_cashbox_owner_user_id(PDO $pdo, array $payment): int
{
    $explicitOwner = (int) ($payment['cashbox_owner_user_id'] ?? 0);
    if ($explicitOwner > 0) {
        return $explicitOwner;
    }

    $paymentId = (int) ($payment['id'] ?? 0);
    if ($paymentId > 0 && school_cashbox_table_ready($pdo)) {
        $storedOwner = (int) fetch_value(
            $pdo,
            "SELECT created_by
             FROM school_cashbox_movements
             WHERE source_type = 'payment'
               AND source_id = ?
               AND deleted_at IS NULL
             ORDER BY id
             LIMIT 1",
            [$paymentId],
            0
        );
        if ($storedOwner > 0) {
            return $storedOwner;
        }
    }

    return (int) ($_SESSION['user_id'] ?? $payment['received_by_user_id'] ?? 0);
}

function record_school_cashbox_for_payment(PDO $pdo, array $payment, string $descriptionPrefix = 'قبض مدفوعة طالب'): void
{
    $cashboxType = cashbox_type_for_payment_method($payment['payment_method'] ?? 'cash');
    if (!in_array(($payment['payment_method'] ?? 'cash'), ['cash', 'bank_transfer', 'card'], true)) {
        return;
    }

    // Deferral changes the credit account, not the fact that cash/POS was
    // received by this user now.
    $operationalAmount = array_sum(array_map(
        static fn(array $counterpart): float => (float) ($counterpart['amount'] ?? 0),
        payment_counterpart_amounts($pdo, $payment)
    ));
    if ($operationalAmount <= 0.001) {
        return;
    }

    record_school_cashbox_movement($pdo, [
        'school_id' => cashbox_school_id_for_student($pdo, (int) $payment['student_id']),
        'movement_date' => $payment['payment_date'] ?: date('Y-m-d'),
        'direction' => 'in',
        'cashbox_type' => $cashboxType,
        'amount' => $operationalAmount,
        'source_type' => 'payment',
        'source_id' => (int) $payment['id'],
        'payment_id' => (int) $payment['id'],
        'student_id' => (int) $payment['student_id'],
        'description' => trim($descriptionPrefix . ' ' . ($payment['payment_code'] ?? '') . ' - ' . cashbox_type_label($cashboxType)),
        'created_by' => payment_cashbox_owner_user_id($pdo, $payment),
    ]);
}

function cashbox_default_school_for_user(PDO $pdo, int $userId): int
{
    $schoolId = (int) fetch_value(
        $pdo,
        "SELECT school_id FROM user_school_assignments WHERE user_id = ? ORDER BY id LIMIT 1",
        [$userId],
        0
    );
    if ($schoolId > 0) {
        return $schoolId;
    }

    return (int) fetch_value(
        $pdo,
        "SELECT id FROM schools WHERE deleted_at IS NULL AND status = 'active' ORDER BY sort_order, id LIMIT 1",
        [],
        0
    );
}

function transfer_user_cashbox_balance(PDO $pdo, array $data, ?array $actor = null): array
{
    $actor ??= current_user($pdo);
    if (!cashbox_main_accountant_can_view_all($actor)) {
        throw new RuntimeException('التحويل بين صناديق المستخدمين متاح للمحاسب الرئيسي أو مدير النظام فقط.');
    }

    $sourceUserId = (int) ($data['source_user_id'] ?? 0);
    $destinationUserId = (int) ($data['destination_user_id'] ?? 0);
    $amount = normalize_amount($data['amount'] ?? 0);
    $date = clean_string($data['movement_date'] ?? '') ?: date('Y-m-d');
    $statement = clean_string($data['statement'] ?? 'تحويل بين صناديق المستخدمين');
    if ($sourceUserId <= 0 || $destinationUserId <= 0 || $sourceUserId === $destinationUserId) {
        throw new RuntimeException('اختر صندوق إرسال وصندوق استلام مختلفين.');
    }
    if ($amount <= 0) {
        throw new RuntimeException('مبلغ التحويل يجب أن يكون أكبر من صفر.');
    }
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)) {
        throw new RuntimeException('تاريخ التحويل غير صحيح.');
    }

    $startedTransaction = !$pdo->inTransaction();
    if ($startedTransaction) {
        $pdo->beginTransaction();
    }
    try {
        $users = fetch_all(
            $pdo,
            "SELECT id, name FROM users WHERE id IN (?, ?) AND status = 'active' AND deleted_at IS NULL FOR UPDATE",
            [$sourceUserId, $destinationUserId]
        );
        $usersById = [];
        foreach ($users as $user) {
            $usersById[(int) $user['id']] = $user;
        }
        if (!isset($usersById[$sourceUserId], $usersById[$destinationUserId])) {
            throw new RuntimeException('أحد صناديق المستخدمين غير موجود أو غير نشط.');
        }

        ensure_user_cashbox($pdo, $sourceUserId, 'cash', (int) ($actor['id'] ?? 0));
        ensure_user_cashbox($pdo, $destinationUserId, 'cash', (int) ($actor['id'] ?? 0));
        $sourceBalance = cashbox_user_balance($pdo, $sourceUserId, 'cash');
        if ($amount > $sourceBalance + 0.001) {
            throw new RuntimeException('مبلغ التحويل أكبر من رصيد صندوق الإرسال المتاح.');
        }

        $sourceCashAccountId = ensure_user_cashbox_account($pdo, $sourceUserId, 'cash', (int) ($actor['id'] ?? 0));
        $destinationCashAccountId = ensure_user_cashbox_account($pdo, $destinationUserId, 'cash', (int) ($actor['id'] ?? 0));
        $intermediaryAccountId = ensure_system_account($pdo, '6030');
        $description = sprintf(
            'تحويل صندوق من %s إلى %s عبر حساب أخرى - %s',
            $usersById[$sourceUserId]['name'],
            $usersById[$destinationUserId]['name'],
            $statement
        );

        $voucherId = create_automated_student_voucher($pdo, [
            'type' => 'journal',
            'voucher_date' => $date,
            'description' => $description,
            'related_module' => 'cashbox_user_transfer',
            'method' => 'cash',
            'created_by' => (int) ($actor['id'] ?? $_SESSION['user_id'] ?? 0),
        ], [
            ['account_id' => $intermediaryAccountId, 'debit' => $amount, 'credit' => 0, 'description' => 'إخراج من صندوق ' . $usersById[$sourceUserId]['name']],
            ['account_id' => $sourceCashAccountId, 'debit' => 0, 'credit' => $amount, 'description' => 'تحويل إلى الحساب الوسيط'],
            ['account_id' => $destinationCashAccountId, 'debit' => $amount, 'credit' => 0, 'description' => 'استلام صندوق ' . $usersById[$destinationUserId]['name']],
            ['account_id' => $intermediaryAccountId, 'debit' => 0, 'credit' => $amount, 'description' => 'إقفال الحساب الوسيط'],
        ]);

        $sourceSchoolId = cashbox_default_school_for_user($pdo, $sourceUserId);
        $destinationSchoolId = cashbox_default_school_for_user($pdo, $destinationUserId) ?: $sourceSchoolId;
        if ($sourceSchoolId <= 0 || $destinationSchoolId <= 0) {
            throw new RuntimeException('لا توجد مدرسة نشطة لربط حركة التحويل بالصندوق.');
        }

        record_school_cashbox_movement($pdo, [
            'school_id' => $sourceSchoolId,
            'movement_date' => $date,
            'direction' => 'out',
            'cashbox_type' => 'cash',
            'amount' => $amount,
            'source_type' => 'cashbox_transfer',
            'source_id' => $voucherId,
            'voucher_id' => $voucherId,
            'description' => $description,
            'created_by' => $sourceUserId,
        ]);
        record_school_cashbox_movement($pdo, [
            'school_id' => $destinationSchoolId,
            'movement_date' => $date,
            'direction' => 'in',
            'cashbox_type' => 'cash',
            'amount' => $amount,
            'source_type' => 'cashbox_transfer',
            'source_id' => $voucherId,
            'voucher_id' => $voucherId,
            'description' => $description,
            'created_by' => $destinationUserId,
        ]);

        log_audit($pdo, 'transfer_user_cashbox', 'user_cashboxes', $voucherId, null, [
            'source_user_id' => $sourceUserId,
            'destination_user_id' => $destinationUserId,
            'amount' => $amount,
            'voucher_id' => $voucherId,
            'statement' => $statement,
        ]);
        if ($startedTransaction) {
            $pdo->commit();
        }

        return [
            'voucher_id' => $voucherId,
            'source_balance' => $sourceBalance - $amount,
            'destination_balance' => cashbox_user_balance($pdo, $destinationUserId, 'cash'),
        ];
    } catch (Throwable $exception) {
        if ($startedTransaction && $pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $exception;
    }
}

function payment_receivable_amounts_by_year(PDO $pdo, array $payment): array
{
    $paymentId = (int) ($payment['id'] ?? 0);
    $studentId = (int) ($payment['student_id'] ?? 0);
    $totalAmount = max(0.0, (float) ($payment['total_amount'] ?? 0));
    $amounts = [];

    if ($paymentId > 0) {
        $rows = fetch_all(
            $pdo,
            "SELECT installments.academic_year_id, SUM(payment_allocations.allocated_amount) AS amount
             FROM payment_allocations
             INNER JOIN installments ON installments.id = payment_allocations.installment_id
             WHERE payment_allocations.payment_id = ?
               AND payment_allocations.deleted_at IS NULL
               AND installments.deleted_at IS NULL
             GROUP BY installments.academic_year_id",
            [$paymentId]
        );
        foreach ($rows as $row) {
            $yearId = (int) ($row['academic_year_id'] ?? 0);
            $amount = max(0.0, (float) ($row['amount'] ?? 0));
            if ($yearId > 0 && $amount > 0.001) {
                $amounts[$yearId] = ($amounts[$yearId] ?? 0.0) + $amount;
            }
        }
    }

    $allocated = array_sum($amounts);
    if ($allocated < $totalAmount - 0.001) {
        $fallbackYearId = (int) fetch_value(
            $pdo,
            'SELECT academic_year_id FROM students WHERE id = ? AND deleted_at IS NULL',
            [$studentId],
            0
        );
        if ($fallbackYearId <= 0) {
            $fallbackYearId = (int) (current_academic_year($pdo)['id'] ?? 0);
        }
        if ($fallbackYearId > 0) {
            $amounts[$fallbackYearId] = ($amounts[$fallbackYearId] ?? 0.0) + ($totalAmount - $allocated);
        }
    }

    return $amounts;
}

function deferred_revenue_recognition_module(int $academicYearId): string
{
    return 'deferred_payment_recognition_y' . max(0, $academicYearId);
}

/**
 * Resolves the credit side of a student collection. Future-year collections
 * belong to a liability until that school year is formally opened.
 */
function payment_counterpart_amounts(PDO $pdo, array $payment, bool $forReversal = false): array
{
    $counterparts = [];
    foreach (payment_receivable_amounts_by_year($pdo, $payment) as $academicYearId => $allocatedAmount) {
        $academicYearId = (int) $academicYearId;
        $deferred = academic_year_is_future($pdo, $academicYearId);

        if ($forReversal && !$deferred && !empty($payment['id'])) {
            $recognized = (int) fetch_value(
                $pdo,
                "SELECT COUNT(*) FROM vouchers
                 WHERE related_module = ? AND related_id = ?
                   AND status = 'posted' AND deleted_at IS NULL",
                [deferred_revenue_recognition_module($academicYearId), (int) $payment['id']],
                0
            ) > 0;
            if (!$recognized && !empty($payment['voucher_id'])) {
                $deferredAccountId = academic_year_deferred_revenue_account_id($academicYearId, $pdo);
                $deferred = (float) fetch_value(
                    $pdo,
                    "SELECT COALESCE(SUM(credit), 0) FROM voucher_entries
                     WHERE voucher_id = ? AND account_id = ? AND deleted_at IS NULL",
                    [(int) $payment['voucher_id'], $deferredAccountId],
                    0
                ) > 0.001;
            }
        }

        if ($deferred) {
            $accountId = academic_year_deferred_revenue_account_id($academicYearId, $pdo);
        } else {
            ensure_system_account($pdo, '1200');
            $accountId = student_receivables_account_id($academicYearId, $pdo);
        }

        $counterparts[] = [
            'academic_year_id' => $academicYearId,
            'amount' => (float) $allocatedAmount,
            'deferred' => $deferred,
            'account_id' => $accountId,
        ];
    }

    return $counterparts;
}

/**
 * Repairs reservations collected for school years that have not started yet.
 * Posted history remains intact; balanced correction vouchers reclassify it,
 * and only the operational cashbox mirror is soft-deleted/rebuilt.
 */
function repair_future_reservation_accounting(PDO $pdo): array
{
    $summary = [
        'reservations' => 0,
        'entitlements_reversed' => 0,
        'payments_reclassified' => 0,
        'cashboxes_rebuilt' => 0,
        'financial_movements_rebuilt' => 0,
        'installments_recalculated' => 0,
    ];
    $requiredTables = ['system_settings', 'academic_years', 'seat_reservations', 'payments', 'payment_allocations', 'installments', 'vouchers', 'voucher_entries'];
    foreach ($requiredTables as $table) {
        if (!database_table_exists($pdo, $table)) {
            return $summary;
        }
    }

    $marker = 'future_reservation_accounting_repaired_v6';
    if ((string) fetch_value($pdo, "SELECT setting_value FROM system_settings WHERE setting_key=? AND deleted_at IS NULL LIMIT 1", [$marker], '') === '1') {
        return $summary;
    }

    $ownsTransaction = !$pdo->inTransaction();
    if ($ownsTransaction) {
        $pdo->beginTransaction();
    }
    try {
        $reservations = fetch_all(
            $pdo,
            "SELECT seat_reservations.*, academic_years.name AS academic_year_name
             FROM seat_reservations
             INNER JOIN academic_years ON academic_years.id=seat_reservations.academic_year_id
             WHERE seat_reservations.deleted_at IS NULL
               AND seat_reservations.status <> 'cancelled'
               AND academic_years.deleted_at IS NULL
               AND academic_years.start_date > CURDATE()
             ORDER BY seat_reservations.id"
        );

        foreach ($reservations as $reservation) {
            $reservationId = (int) $reservation['id'];
            $academicYearId = (int) $reservation['academic_year_id'];
            $studentId = (int) $reservation['student_id'];
            $schoolId = (int) $reservation['requested_school_id'];
            $createdBy = (int) ($reservation['created_by'] ?? 0);
            $summary['reservations']++;

            $entitlementVouchers = fetch_all(
                $pdo,
                "SELECT * FROM vouchers
                 WHERE related_module IN ('seat_reservation_fee','seat_reservation_discount')
                   AND related_id=? AND status='posted' AND deleted_at IS NULL
                 ORDER BY id",
                [$reservationId]
            );
            foreach ($entitlementVouchers as $originalVoucher) {
                $correctionExists = (int) fetch_value(
                    $pdo,
                    "SELECT COUNT(*) FROM vouchers
                     WHERE related_module='future_reservation_entitlement_reversal'
                       AND related_id=? AND status='posted' AND deleted_at IS NULL",
                    [(int) $originalVoucher['id']],
                    0
                );
                if ($correctionExists > 0) {
                    continue;
                }
                $originalEntries = fetch_all(
                    $pdo,
                    "SELECT account_id,debit,credit,description FROM voucher_entries
                     WHERE voucher_id=? AND deleted_at IS NULL ORDER BY id",
                    [(int) $originalVoucher['id']]
                );
                $reverseEntries = [];
                foreach ($originalEntries as $entry) {
                    $reverseEntries[] = [
                        'account_id' => (int) $entry['account_id'],
                        'debit' => (float) $entry['credit'],
                        'credit' => (float) $entry['debit'],
                        'description' => 'عكس استحقاق مبكر لسنة قادمة - ' . $reservation['reservation_code'],
                    ];
                }
                if ($reverseEntries) {
                    create_automated_student_voucher($pdo, [
                        'type' => 'adjustment',
                        'voucher_date' => date('Y-m-d'),
                        'student_id' => $studentId,
                        'school_id' => $schoolId,
                        'party_name' => (string) $reservation['student_name'],
                        'description' => 'عكس إثبات حجز مبكر للعام الدراسي ' . $reservation['academic_year_name'],
                        'related_module' => 'future_reservation_entitlement_reversal',
                        'related_id' => (int) $originalVoucher['id'],
                        'created_by' => $createdBy,
                        'adjustment_reason' => 'إعادة تصنيف حجز سنة دراسية قادمة',
                    ], $reverseEntries);
                    $summary['entitlements_reversed']++;
                }
            }

            $payments = fetch_all(
                $pdo,
                "SELECT payments.*, SUM(payment_allocations.allocated_amount) AS future_amount
                 FROM payments
                 INNER JOIN payment_allocations ON payment_allocations.payment_id=payments.id AND payment_allocations.deleted_at IS NULL
                 INNER JOIN installments ON installments.id=payment_allocations.installment_id
                    AND installments.deleted_at IS NULL AND installments.academic_year_id=?
                 WHERE (payments.seat_reservation_id=?
                        OR installments.seat_reservation_id=?
                        OR (payments.seat_reservation_id IS NULL AND payments.notes LIKE ?))
                   AND payments.payment_status='completed' AND payments.deleted_at IS NULL
                 GROUP BY payments.id
                 ORDER BY payments.id",
                [$academicYearId, $reservationId, $reservationId, '%حجز مقعد رقم ' . $reservation['reservation_code'] . '%']
            );
            foreach ($payments as $payment) {
                $paymentId = (int) $payment['id'];
                $futureAmount = max(0.0, (float) $payment['future_amount']);
                $deferredAccountId = academic_year_deferred_revenue_account_id($academicYearId, $pdo);
                $deferredNetCredit = (float) fetch_value(
                    $pdo,
                    "SELECT COALESCE(SUM(voucher_entries.credit - voucher_entries.debit),0)
                     FROM voucher_entries
                     INNER JOIN vouchers ON vouchers.id=voucher_entries.voucher_id
                     WHERE vouchers.payment_id=? AND vouchers.status='posted' AND vouchers.deleted_at IS NULL
                       AND voucher_entries.account_id=? AND voucher_entries.deleted_at IS NULL",
                    [$paymentId, $deferredAccountId],
                    0
                );
                $amountToReclassify = max(0.0, $futureAmount - $deferredNetCredit);
                $futureCollectionAccountId = future_collection_account_id($pdo, (string) $payment['payment_method']);
                $legacyHeldNetDebit = max(0.0, (float) fetch_value(
                    $pdo,
                    "SELECT COALESCE(SUM(voucher_entries.debit - voucher_entries.credit),0)
                     FROM voucher_entries
                     INNER JOIN vouchers ON vouchers.id=voucher_entries.voucher_id
                     WHERE vouchers.payment_id=? AND vouchers.status='posted' AND vouchers.deleted_at IS NULL
                       AND voucher_entries.account_id=? AND voucher_entries.deleted_at IS NULL",
                    [$paymentId, $futureCollectionAccountId],
                    0
                ));
                $paymentCashboxOwnerId = payment_cashbox_owner_user_id($pdo, $payment);
                $operationalAccountId = payment_collection_account_id(
                    $pdo,
                    (string) $payment['payment_method'],
                    false,
                    $paymentCashboxOwnerId
                );
                $operationalNetDebit = (float) fetch_value(
                    $pdo,
                    "SELECT COALESCE(SUM(voucher_entries.debit - voucher_entries.credit),0)
                     FROM voucher_entries
                     INNER JOIN vouchers ON vouchers.id=voucher_entries.voucher_id
                     WHERE vouchers.payment_id=? AND vouchers.status='posted' AND vouchers.deleted_at IS NULL
                       AND voucher_entries.account_id=? AND voucher_entries.deleted_at IS NULL",
                    [$paymentId, $operationalAccountId],
                    0
                );
                $amountToRestoreToCashbox = max(0.0, $futureAmount - $operationalNetDebit);
                if ($amountToReclassify > 0.001 || $amountToRestoreToCashbox > 0.001) {
                    $module = 'future_payment_cashbox_restore_y' . $academicYearId;
                    $correctionExists = (int) fetch_value(
                        $pdo,
                        "SELECT COUNT(*) FROM vouchers WHERE related_module=? AND related_id=? AND status='posted' AND deleted_at IS NULL",
                        [$module, $paymentId],
                        0
                    );
                    if ($correctionExists === 0) {
                        $correctionEntries = [];
                        if ($amountToReclassify > 0.001) {
                            $correctionEntries[] = [
                                'account_id' => student_receivables_account_id($academicYearId, $pdo),
                                'debit' => $amountToReclassify,
                                'credit' => 0,
                                'description' => 'عكس تخفيض ذمم سنة لم تبدأ - ' . $payment['payment_code'],
                            ];
                            $correctionEntries[] = [
                                'account_id' => $deferredAccountId,
                                'debit' => 0,
                                'credit' => $amountToReclassify,
                                'description' => 'أقساط مستلمة مقدماً - ' . $payment['payment_code'],
                            ];
                        }
                        if ($amountToRestoreToCashbox > 0.001) {
                            $fromLegacyHolding = min($amountToRestoreToCashbox, $legacyHeldNetDebit);
                            $fromReceivables = max(0.0, $amountToRestoreToCashbox - $fromLegacyHolding);
                            $correctionEntries[] = [
                                'account_id' => $operationalAccountId,
                                'debit' => $amountToRestoreToCashbox,
                                'credit' => 0,
                                'description' => 'إثبات المقبوض الفعلي في الصندوق - ' . $payment['payment_code'],
                            ];
                            if ($fromLegacyHolding > 0.001) {
                                $correctionEntries[] = [
                                    'account_id' => $futureCollectionAccountId,
                                    'debit' => 0,
                                    'credit' => $fromLegacyHolding,
                                    'description' => 'إقفال حساب عزل المقبوضات القديم - ' . $payment['payment_code'],
                                ];
                            }
                            if ($fromReceivables > 0.001) {
                                $correctionEntries[] = [
                                    'account_id' => student_receivables_account_id($academicYearId, $pdo),
                                    'debit' => 0,
                                    'credit' => $fromReceivables,
                                    'description' => 'تصحيح طرف قبض قديم إلى الصندوق - ' . $payment['payment_code'],
                                ];
                            }
                        }
                        create_automated_student_voucher($pdo, [
                            'type' => 'adjustment',
                            'voucher_date' => date('Y-m-d'),
                            'student_id' => $studentId,
                            'payment_id' => $paymentId,
                            'school_id' => $schoolId,
                            'party_name' => (string) $payment['payer_name'],
                            'description' => 'تصحيح قبض سنة قادمة إلى الصندوق والأقساط المستلمة مقدماً',
                            'related_module' => $module,
                            'related_id' => $paymentId,
                            'method' => (string) $payment['payment_method'],
                            'created_by' => (int) $payment['received_by_user_id'],
                            'adjustment_reason' => 'مطابقة قبض حجز للعام الدراسي ' . $reservation['academic_year_name'],
                        ], $correctionEntries);
                        $summary['payments_reclassified']++;
                    }
                }

                clear_school_cashbox_movements($pdo, 'payment', $paymentId);
                record_school_cashbox_for_payment($pdo, $payment, 'قبض مدفوعة طالب');
                $summary['cashboxes_rebuilt']++;
                if (database_table_exists($pdo, 'financial_movements')) {
                    $pdo->prepare(
                        "UPDATE financial_movements
                         SET deleted_at=NOW(), updated_at=NOW()
                         WHERE reference_type='payments' AND reference_id=? AND deleted_at IS NULL"
                    )->execute([$paymentId]);
                    record_payment_financial_movements($pdo, $payment, 'تصحيح مدفوعة سنة دراسية قادمة');
                    $summary['financial_movements_rebuilt']++;
                }
                $installmentIds = fetch_all(
                    $pdo,
                    "SELECT installment_id FROM payment_allocations
                     WHERE payment_id=? AND deleted_at IS NULL",
                    [$paymentId]
                );
                foreach ($installmentIds as $installmentRow) {
                    recalculate_payment_installment($pdo, (int) $installmentRow['installment_id']);
                    $summary['installments_recalculated']++;
                }
            }
        }

        $pdo->prepare(
            "INSERT INTO system_settings (setting_key,setting_value,setting_type,group_name,is_public,created_at)
             VALUES (?, '1', 'boolean', 'accounting', 0, NOW())
             ON DUPLICATE KEY UPDATE setting_value='1',deleted_at=NULL,updated_at=NOW()"
        )->execute([$marker]);
        log_audit($pdo, 'repair_future_reservation_accounting', 'system_settings', null, null, $summary);
        if ($ownsTransaction) {
            $pdo->commit();
        }
        return $summary;
    } catch (Throwable $exception) {
        if ($ownsTransaction && $pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $exception;
    }
}

function create_payment_receipt_voucher(PDO $pdo, array $payment, string $receiptNumber): int
{
    $amount = (float) $payment['total_amount'];
    $schoolId = cashbox_school_id_for_student($pdo, (int) $payment['student_id']);
    $voucherNumber = generate_receipt_voucher_number($pdo, (int) date('Y', strtotime($payment['payment_date'])));
    $description = 'سند قبض مدفوعة طالب ' . $payment['payment_code'] . ' بموجب وصل ' . $receiptNumber;
    $cashboxOwnerUserId = payment_cashbox_owner_user_id($pdo, $payment);

    $entries = [];
    foreach (payment_counterpart_amounts($pdo, $payment) as $counterpart) {
        $entries[] = [
            'account_id' => payment_collection_account_id(
                $pdo,
                (string) $payment['payment_method'],
                !empty($counterpart['deferred']),
                $cashboxOwnerUserId
            ),
            'debit' => (float) $counterpart['amount'],
            'credit' => 0,
            'description' => $counterpart['deferred']
                ? 'إثبات مبلغ مستلم في الصندوق لحساب سنة دراسية قادمة'
                : 'إثبات مبلغ مستلم في الصندوق التشغيلي',
        ];
        $entries[] = [
            'account_id' => (int) $counterpart['account_id'],
            'debit' => 0,
            'credit' => (float) $counterpart['amount'],
            'description' => $counterpart['deferred']
                ? 'أقساط مستلمة مقدماً لسنة دراسية قادمة'
                : 'تخفيض ذمم الطلاب للسنة الدراسية',
        ];
    }
    ensure_balanced_entries($entries);

    $statement = $pdo->prepare(
        "INSERT INTO vouchers
        (voucher_number, voucher_type, type, voucher_date, student_id, payment_id, school_id, party_name, total_debit, total_credit,
         description, related_module, related_id, created_by, total_amount, method, statement, organized_by, approval_status, status, created_at)
         VALUES (?, 'receipt', 'receipt', ?, ?, ?, ?, ?, ?, ?, ?, 'payments', ?, ?, ?, ?, ?, ?, 'approved', 'posted', NOW())"
    );
    $statement->execute([
        $voucherNumber,
        $payment['payment_date'],
        (int) $payment['student_id'],
        (int) $payment['id'],
        $schoolId,
        $payment['payer_name'],
        $amount,
        $amount,
        $description,
        (int) $payment['id'],
        $cashboxOwnerUserId,
        $amount,
        $payment['payment_method'],
        $description,
        (int) $payment['received_by_user_id'],
    ]);
    $voucherId = (int) $pdo->lastInsertId();

    $entryStatement = $pdo->prepare(
        "INSERT INTO voucher_entries (voucher_id, account_id, debit, credit, description, statement, created_at)
         VALUES (?, ?, ?, ?, ?, ?, NOW())"
    );
    foreach ($entries as $entry) {
        $entryStatement->execute([$voucherId, $entry['account_id'], $entry['debit'], $entry['credit'], $entry['description'], $entry['description']]);
    }

    audit_log_action($pdo, 'create_receipt_voucher', 'payments', 'vouchers', $voucherId, null, [
        'voucher_number' => $voucherNumber,
        'payment_code' => $payment['payment_code'],
        'amount' => $amount,
    ]);

    return $voucherId;
}

function create_payment_reversal_voucher(PDO $pdo, array $payment, string $reason): int
{
    $amount = (float) $payment['total_amount'];
    $schoolId = cashbox_school_id_for_student($pdo, (int) $payment['student_id']);
    $voucherNumber = generate_adjustment_voucher_number($pdo, (int) date('Y'));
    $description = 'قيد عكسي لإلغاء المدفوعة ' . $payment['payment_code'] . ' - ' . $reason;
    $cashboxOwnerUserId = payment_cashbox_owner_user_id($pdo, $payment);
    $entries = [];
    foreach (payment_counterpart_amounts($pdo, $payment, true) as $counterpart) {
        $entries[] = [
            'account_id' => (int) $counterpart['account_id'],
            'debit' => (float) $counterpart['amount'],
            'credit' => 0,
            'description' => $counterpart['deferred']
                ? 'عكس أقساط مستلمة مقدماً بعد إلغاء المدفوعة'
                : 'إعادة ذمم الطالب بعد إلغاء المدفوعة',
        ];
        $entries[] = [
            'account_id' => payment_collection_account_id(
                $pdo,
                (string) $payment['payment_method'],
                !empty($counterpart['deferred']),
                $cashboxOwnerUserId
            ),
            'debit' => 0,
            'credit' => (float) $counterpart['amount'],
            'description' => $counterpart['deferred']
                ? 'استرجاع مقبوض سنة دراسية قادمة من الصندوق'
                : 'عكس مبلغ التحصيل من الصندوق التشغيلي',
        ];
    }
    ensure_balanced_entries($entries);

    $statement = $pdo->prepare(
        "INSERT INTO vouchers
        (voucher_number, voucher_type, type, voucher_date, student_id, payment_id, school_id, party_name, total_debit, total_credit,
         description, related_module, related_id, created_by, total_amount, method, statement, organized_by, approval_status, adjustment_reason, status, created_at)
         VALUES (?, 'adjustment', 'adjustment', CURDATE(), ?, ?, ?, ?, ?, ?, ?, 'payments', ?, ?, ?, ?, ?, ?, 'approved', ?, 'posted', NOW())"
    );
    $statement->execute([
        $voucherNumber,
        (int) $payment['student_id'],
        (int) $payment['id'],
        $schoolId,
        $payment['payer_name'],
        $amount,
        $amount,
        $description,
        (int) $payment['id'],
        (int) ($_SESSION['user_id'] ?? $payment['received_by_user_id']),
        $amount,
        $payment['payment_method'],
        $description,
        (int) ($_SESSION['user_id'] ?? $payment['received_by_user_id']),
        $reason,
    ]);
    $voucherId = (int) $pdo->lastInsertId();

    $entryStatement = $pdo->prepare(
        "INSERT INTO voucher_entries (voucher_id, account_id, debit, credit, description, statement, created_at)
         VALUES (?, ?, ?, ?, ?, ?, NOW())"
    );
    foreach ($entries as $entry) {
        $entryStatement->execute([$voucherId, $entry['account_id'], $entry['debit'], $entry['credit'], $entry['description'], $entry['description']]);
    }

    $movementStatement = $pdo->prepare(
        "INSERT INTO financial_movements
        (movement_date, type, reference_type, reference_id, student_id, account_id, debit, credit, description, created_by, created_at)
         VALUES (CURDATE(), 'adjustment', 'vouchers', ?, ?, ?, ?, ?, ?, ?, NOW())"
    );
    foreach ($entries as $entry) {
        $movementStatement->execute([
            $voucherId,
            (int) $payment['student_id'],
            (int) $entry['account_id'],
            (float) $entry['debit'],
            (float) $entry['credit'],
            $entry['description'],
            (int) ($_SESSION['user_id'] ?? $payment['received_by_user_id']),
        ]);
    }

    $operationalAmount = 0.0;
    foreach (payment_counterpart_amounts($pdo, $payment, true) as $counterpart) {
        if (empty($counterpart['deferred'])) {
            $operationalAmount += (float) ($counterpart['amount'] ?? 0);
        }
    }
    if ($operationalAmount > 0.001) {
        record_school_cashbox_movement($pdo, [
            'school_id' => cashbox_school_id_for_student($pdo, (int) $payment['student_id']),
            'student_id' => (int) $payment['student_id'],
            'movement_date' => date('Y-m-d'),
            'direction' => 'out',
            'cashbox_type' => cashbox_type_for_payment_method($payment['payment_method'] ?? 'cash'),
            'amount' => $operationalAmount,
            'source_type' => 'voucher',
            'source_id' => $voucherId,
            'voucher_id' => $voucherId,
            'payment_id' => (int) $payment['id'],
            'description' => $description,
            'created_by' => $cashboxOwnerUserId,
        ]);
    }

    audit_log_action($pdo, 'create_reversal_voucher', 'payments', 'vouchers', $voucherId, null, [
        'voucher_number' => $voucherNumber,
        'payment_code' => $payment['payment_code'],
        'amount' => $amount,
        'reason' => $reason,
    ]);

    return $voucherId;
}

function record_payment_financial_movements(PDO $pdo, array $payment, string $descriptionPrefix = 'مدفوعة طالب'): void
{
    $cashboxOwnerUserId = payment_cashbox_owner_user_id($pdo, $payment);
    $statement = $pdo->prepare(
        "INSERT INTO financial_movements
        (movement_date, type, reference_type, reference_id, student_id, account_id, debit, credit, description, created_by, created_at)
        VALUES (?, 'student_payment', 'payments', ?, ?, ?, ?, ?, ?, ?, NOW())"
    );
    foreach (payment_counterpart_amounts($pdo, $payment) as $counterpart) {
        $statement->execute([
            $payment['payment_date'],
            (int) $payment['id'],
            (int) $payment['student_id'],
            payment_collection_account_id(
                $pdo,
                (string) $payment['payment_method'],
                !empty($counterpart['deferred']),
                $cashboxOwnerUserId
            ),
            (float) $counterpart['amount'],
            0,
            $descriptionPrefix . ($counterpart['deferred']
                ? ' - مدين الصندوق عن قبض سنة دراسية قادمة'
                : ' - مدين الصندوق التشغيلي'),
            $cashboxOwnerUserId,
        ]);
        $statement->execute([
            $payment['payment_date'],
            (int) $payment['id'],
            (int) $payment['student_id'],
            (int) $counterpart['account_id'],
            0,
            (float) $counterpart['amount'],
            $descriptionPrefix . ($counterpart['deferred']
                ? ' - أقساط مستلمة مقدماً'
                : ' - تخفيض ذمم السنة الدراسية'),
            $cashboxOwnerUserId,
        ]);
    }
}
