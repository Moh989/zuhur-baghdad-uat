<?php
require_once __DIR__ . '/../../core/bootstrap.php';
require_login();
require_system_administrator();
require_any_permission(['reports.movements', 'reports.finance', 'accounts.manage']);
require_once BASE_PATH . '/includes/functions/account_ledger_export_functions.php';

$pageTitle = 'كشف حساب';
$activePage = 'reports';
$breadcrumb = ['التقارير', 'كشف حساب'];

if (!$pdo instanceof PDO) {
    include BASE_PATH . '/includes/header.php';
    include BASE_PATH . '/includes/footer.php';
    exit;
}

function ledger_balance_details(float $balance, string $normalBalance): array
{
    $normalSide = $normalBalance === 'credit' ? 'دائن' : 'مدين';
    $oppositeSide = $normalBalance === 'credit' ? 'مدين' : 'دائن';

    return [
        'amount' => abs($balance),
        'side' => $balance < -0.001 ? $oppositeSide : $normalSide,
    ];
}

$accounts = fetch_all(
    $pdo,
    "SELECT accounts.id, accounts.code, accounts.name, accounts.status,
            account_types.name AS type_name, account_types.normal_balance
     FROM accounts
     INNER JOIN account_types ON account_types.id = accounts.account_type_id
     WHERE accounts.deleted_at IS NULL
     ORDER BY accounts.code, accounts.name"
);

$accountId = (int) ($_GET['account_id'] ?? 0);
$dateFrom = clean_string($_GET['date_from'] ?? '');
$dateTo = clean_string($_GET['date_to'] ?? '');
$dateFrom = preg_match('/^\d{4}-\d{2}-\d{2}$/', $dateFrom) ? $dateFrom : '';
$dateTo = preg_match('/^\d{4}-\d{2}-\d{2}$/', $dateTo) ? $dateTo : '';
if ($dateFrom !== '' && $dateTo !== '' && $dateFrom > $dateTo) {
    [$dateFrom, $dateTo] = [$dateTo, $dateFrom];
}

$hasInquiry = array_key_exists('account_id', $_GET) && $accountId > 0;
$selectedAccount = $hasInquiry ? fetch_one(
    $pdo,
    "SELECT accounts.*, account_types.name AS type_name, account_types.normal_balance
     FROM accounts
     INNER JOIN account_types ON account_types.id = accounts.account_type_id
     WHERE accounts.id = ? AND accounts.deleted_at IS NULL
     LIMIT 1",
    [$accountId]
) : null;

if ($hasInquiry && !$selectedAccount) {
    set_flash('danger', 'الحساب المحدد غير موجود أو تمت أرشفته.');
    redirect('modules/reports/account_ledger.php');
}

$openingDebit = 0.0;
$openingCredit = 0.0;
$openingBalance = 0.0;
$periodDebit = 0.0;
$periodCredit = 0.0;
$closingBalance = 0.0;
$ledgerRows = [];
$ledgerTotalRows = 0;
$ledgerPerPage = 50;
$ledgerTotalPages = 1;
$ledgerCurrentPage = 1;
$ledgerOffset = 0;
$requestedLedgerExport = in_array(($_GET['export'] ?? ''), ['pdf', 'excel'], true);

if ($selectedAccount) {
    if ($dateFrom !== '') {
        $opening = fetch_one(
            $pdo,
            "SELECT COALESCE(SUM(debit), 0) AS total_debit,
                    COALESCE(SUM(credit), 0) AS total_credit
             FROM financial_movements
             WHERE account_id = ?
               AND deleted_at IS NULL
               AND movement_date < ?",
            [$accountId, $dateFrom]
        ) ?: ['total_debit' => 0, 'total_credit' => 0];
        $openingDebit = (float) $opening['total_debit'];
        $openingCredit = (float) $opening['total_credit'];
    }

    $normalBalance = (string) $selectedAccount['normal_balance'];
    $openingBalance = $normalBalance === 'credit'
        ? $openingCredit - $openingDebit
        : $openingDebit - $openingCredit;

    $conditions = [
        'financial_movements.account_id = ?',
        'financial_movements.deleted_at IS NULL',
    ];
    $params = [$accountId];
    if ($dateFrom !== '') {
        $conditions[] = 'financial_movements.movement_date >= ?';
        $params[] = $dateFrom;
    }
    if ($dateTo !== '') {
        $conditions[] = 'financial_movements.movement_date <= ?';
        $params[] = $dateTo;
    }

    $periodSummary = fetch_one(
        $pdo,
        "SELECT COUNT(*) AS movement_count,
                COALESCE(SUM(debit), 0) AS total_debit,
                COALESCE(SUM(credit), 0) AS total_credit
         FROM financial_movements
         WHERE " . implode(' AND ', $conditions),
        $params
    ) ?: ['movement_count' => 0, 'total_debit' => 0, 'total_credit' => 0];
    $ledgerTotalRows = (int) $periodSummary['movement_count'];
    $periodDebit = (float) $periodSummary['total_debit'];
    $periodCredit = (float) $periodSummary['total_credit'];
    $closingBalance = $openingBalance + ($normalBalance === 'credit'
        ? $periodCredit - $periodDebit
        : $periodDebit - $periodCredit);

    $runningBalance = $openingBalance;
    $ledgerLimitSql = '';
    if (!$requestedLedgerExport) {
        $ledgerTotalPages = max(1, (int) ceil($ledgerTotalRows / $ledgerPerPage));
        $ledgerCurrentPage = max(1, min((int) ($_GET['page'] ?? 1), $ledgerTotalPages));
        $ledgerOffset = ($ledgerCurrentPage - 1) * $ledgerPerPage;
        if ($ledgerOffset > 0) {
            $priorMovements = fetch_one(
                $pdo,
                "SELECT COALESCE(SUM(prior.debit), 0) AS total_debit,
                        COALESCE(SUM(prior.credit), 0) AS total_credit
                 FROM (
                    SELECT financial_movements.debit, financial_movements.credit
                    FROM financial_movements
                    WHERE " . implode(' AND ', $conditions) . "
                    ORDER BY financial_movements.movement_date, financial_movements.created_at, financial_movements.id
                    LIMIT {$ledgerOffset}
                 ) AS prior",
                $params
            ) ?: ['total_debit' => 0, 'total_credit' => 0];
            $priorDebit = (float) $priorMovements['total_debit'];
            $priorCredit = (float) $priorMovements['total_credit'];
            $runningBalance += $normalBalance === 'credit'
                ? $priorCredit - $priorDebit
                : $priorDebit - $priorCredit;
        }
        $ledgerLimitSql = " LIMIT {$ledgerPerPage} OFFSET {$ledgerOffset}";
    }

    $ledgerRows = fetch_all(
        $pdo,
        "SELECT financial_movements.*, users.name AS creator_name,
                COALESCE(students.full_name, movement_vouchers.party_name, payment_vouchers.party_name, movement_payments.payer_name) AS party_name,
                COALESCE(movement_vouchers.id, payment_vouchers.id) AS voucher_id,
                COALESCE(movement_vouchers.voucher_number, payment_vouchers.voucher_number, movement_payments.payment_code) AS reference_number,
                (
                    SELECT GROUP_CONCAT(
                        DISTINCT CONCAT(counter_accounts.code, ' - ', counter_accounts.name)
                        ORDER BY counter_accounts.code SEPARATOR '، '
                    )
                    FROM voucher_entries AS counter_entries
                    INNER JOIN accounts AS counter_accounts ON counter_accounts.id = counter_entries.account_id
                    WHERE counter_entries.voucher_id = COALESCE(movement_vouchers.id, payment_vouchers.id)
                      AND counter_entries.account_id <> financial_movements.account_id
                      AND counter_entries.deleted_at IS NULL
                      AND counter_accounts.deleted_at IS NULL
                ) AS counterpart_account
         FROM financial_movements
         LEFT JOIN students ON students.id = financial_movements.student_id
         LEFT JOIN users ON users.id = financial_movements.created_by
         LEFT JOIN vouchers AS movement_vouchers
            ON financial_movements.reference_type IN ('voucher', 'vouchers')
           AND movement_vouchers.id = financial_movements.reference_id
         LEFT JOIN payments AS movement_payments
            ON financial_movements.reference_type = 'payments'
           AND movement_payments.id = financial_movements.reference_id
         LEFT JOIN vouchers AS payment_vouchers ON payment_vouchers.id = movement_payments.voucher_id
         WHERE " . implode(' AND ', $conditions) . "
         ORDER BY financial_movements.movement_date, financial_movements.created_at, financial_movements.id" . $ledgerLimitSql,
        $params
    );

    foreach ($ledgerRows as &$row) {
        $debit = (float) $row['debit'];
        $credit = (float) $row['credit'];
        $runningBalance += $normalBalance === 'credit' ? $credit - $debit : $debit - $credit;
        $row['running_balance'] = $runningBalance;
        $row['balance_details'] = ledger_balance_details($runningBalance, $normalBalance);
    }
    unset($row);
}

$openingDetails = ledger_balance_details($openingBalance, (string) ($selectedAccount['normal_balance'] ?? 'debit'));
$closingDetails = ledger_balance_details($closingBalance, (string) ($selectedAccount['normal_balance'] ?? 'debit'));
$periodLabel = ($dateFrom !== '' || $dateTo !== '')
    ? (($dateFrom !== '' ? short_date($dateFrom) : 'البداية') . ' - ' . ($dateTo !== '' ? short_date($dateTo) : 'اليوم'))
    : 'كل الحركات';

if ($selectedAccount && $requestedLedgerExport) {
    try {
        $exportData = [
            'account' => $selectedAccount,
            'rows' => $ledgerRows,
            'period_label' => $periodLabel,
            'opening' => $openingDetails,
            'period_debit' => $periodDebit,
            'period_credit' => $periodCredit,
            'closing' => $closingDetails,
        ];
        if ($_GET['export'] === 'excel') {
            account_ledger_export_xlsx($pdo, $exportData);
        }
        account_ledger_export_pdf($pdo, $exportData);
    } catch (Throwable $exception) {
        error_log($exception->getMessage());
        set_flash('danger', 'تعذر تصدير كشف الحساب حالياً: ' . safe_exception_message($exception));
        $returnQuery = array_filter([
            'account_id' => $accountId,
            'date_from' => $dateFrom,
            'date_to' => $dateTo,
        ], static fn(mixed $value): bool => $value !== '' && $value !== null);
        redirect('modules/reports/account_ledger.php?' . http_build_query($returnQuery));
    }
}

include BASE_PATH . '/includes/header.php';
?>
<section class="card account-ledger-filter-card">
    <form class="account-ledger-filter" method="get">
        <label class="account-ledger-account-field">
            <span>اسم الحساب أو رقمه</span>
            <select name="account_id" data-account-search required>
                <option value="">اكتب اسم الحساب أو الرقم</option>
                <?php foreach ($accounts as $account): ?>
                    <option value="<?= e((string) $account['id']) ?>" <?= $accountId === (int) $account['id'] ? 'selected' : '' ?>>
                        <?= e($account['code'] . ' - ' . $account['name']) ?>
                    </option>
                <?php endforeach; ?>
            </select>
        </label>
        <label><span>من تاريخ</span><input type="date" name="date_from" value="<?= e($dateFrom) ?>"></label>
        <label><span>إلى تاريخ</span><input type="date" name="date_to" value="<?= e($dateTo) ?>"></label>
        <button class="btn btn-primary account-ledger-submit" type="submit">استعلام</button>
    </form>
    <?php if ($selectedAccount): ?>
        <?php $ledgerExportQuery = array_filter(['account_id' => $accountId, 'date_from' => $dateFrom, 'date_to' => $dateTo], static fn(mixed $value): bool => $value !== '' && $value !== null); ?>
        <div class="account-ledger-export-actions">
            <a class="btn btn-primary" href="<?= url('modules/reports/account_ledger.php?' . http_build_query(array_merge($ledgerExportQuery, ['export' => 'pdf']))) ?>">تصدير الكشف PDF</a>
            <a class="btn btn-light" href="<?= url('modules/reports/account_ledger.php?' . http_build_query(array_merge($ledgerExportQuery, ['export' => 'excel']))) ?>">تصدير الكشف XLSX</a>
        </div>
    <?php endif; ?>
</section>

<?php if ($selectedAccount): ?>
<section class="account-ledger-heading">
    <div>
        <span>الحساب المحدد</span>
        <h2><?= e($selectedAccount['code'] . ' - ' . $selectedAccount['name']) ?></h2>
        <p><?= e($selectedAccount['type_name']) ?> · <?= e($periodLabel) ?></p>
    </div>
    <span class="badge badge-<?= $selectedAccount['status'] === 'active' ? 'success' : 'muted' ?>"><?= $selectedAccount['status'] === 'active' ? 'نشط' : 'غير نشط' ?></span>
</section>

<section class="account-ledger-summary">
    <article><span>الرصيد الافتتاحي</span><strong><?= money_iqd($openingDetails['amount']) ?></strong><small><?= e($openingDetails['side']) ?></small></article>
    <article><span>إجمالي المدين خلال الفترة</span><strong><?= money_iqd($periodDebit) ?></strong><small><?= e((string) $ledgerTotalRows) ?> حركة</small></article>
    <article><span>إجمالي الدائن خلال الفترة</span><strong><?= money_iqd($periodCredit) ?></strong><small><?= e($periodLabel) ?></small></article>
    <article class="account-ledger-closing"><span>الرصيد الختامي</span><strong><?= money_iqd($closingDetails['amount']) ?></strong><small><?= e($closingDetails['side']) ?></small></article>
</section>

<section class="card account-ledger-results">
    <div class="card-header">
        <div><h2>تفاصيل حركة الحساب</h2><p class="muted">مرتبة زمنياً من الأقدم إلى الأحدث مع الرصيد بعد كل حركة.</p></div>
    </div>
    <div class="table-responsive">
        <table class="table compact" id="accountLedgerTable">
            <thead><tr><th>التاريخ والوقت</th><th>المرجع</th><th>نوع الحركة</th><th>الحساب المقابل</th><th>البيان</th><th>الطالب / الطرف</th><th>مدين</th><th>دائن</th><th>الرصيد</th><th>الموظف</th><th>الإجراء</th></tr></thead>
            <tbody>
            <?php foreach ($ledgerRows as $row): ?>
                <tr>
                    <td><?= e(short_date($row['movement_date']) . ' ' . date('H:i', strtotime((string) ($row['created_at'] ?? 'now')))) ?></td>
                    <td><strong><?= e($row['reference_number'] ?? ($row['reference_type'] . '-' . $row['reference_id'])) ?></strong></td>
                    <td><?= e(movement_type_label((string) $row['type'])) ?></td>
                    <td><?= e($row['counterpart_account'] ?? '-') ?></td>
                    <td><?= e($row['description'] ?? '-') ?></td>
                    <td><?= e($row['party_name'] ?? '-') ?></td>
                    <td class="ledger-debit"><?= (float) $row['debit'] > 0 ? money_iqd($row['debit']) : '-' ?></td>
                    <td class="ledger-credit"><?= (float) $row['credit'] > 0 ? money_iqd($row['credit']) : '-' ?></td>
                    <td><strong><?= money_iqd($row['balance_details']['amount']) ?></strong><small class="ledger-balance-side"><?= e($row['balance_details']['side']) ?></small></td>
                    <td><?= e($row['creator_name'] ?? '-') ?></td>
                    <td><?php if (is_system_administrator() && !empty($row['voucher_id'])): ?><a class="btn btn-light btn-sm" href="<?= url('modules/vouchers/print.php?id=' . (int) $row['voucher_id']) ?>" target="_blank" rel="noopener">عرض السند</a><?php else: ?><span class="muted">-</span><?php endif; ?></td>
                </tr>
            <?php endforeach; ?>
            <?php if (!$ledgerRows): ?><tr><td colspan="11"><div class="empty-state">لا توجد حركات لهذا الحساب ضمن الفترة المحددة.</div></td></tr><?php endif; ?>
            </tbody>
            <tfoot><tr><td colspan="6">إجمالي حركة الفترة</td><td><?= money_iqd($periodDebit) ?></td><td><?= money_iqd($periodCredit) ?></td><td><?= money_iqd($closingDetails['amount']) ?> <?= e($closingDetails['side']) ?></td><td colspan="2"></td></tr></tfoot>
        </table>
    </div>
    <?php if ($ledgerTotalPages > 1): ?>
        <?php
        $ledgerPageQuery = array_filter([
            'account_id' => $accountId,
            'date_from' => $dateFrom,
            'date_to' => $dateTo,
        ], static fn(mixed $value): bool => $value !== '' && $value !== null);
        $ledgerPageStart = max(1, $ledgerCurrentPage - 2);
        $ledgerPageEnd = min($ledgerTotalPages, $ledgerCurrentPage + 2);
        $ledgerPageNumbers = array_values(array_unique(array_filter([
            1,
            ...range($ledgerPageStart, $ledgerPageEnd),
            $ledgerTotalPages,
        ], static fn(int $pageNumber): bool => $pageNumber >= 1 && $pageNumber <= $ledgerTotalPages)));
        sort($ledgerPageNumbers);
        ?>
        <nav class="attendance-report-pagination" aria-label="صفحات كشف الحساب">
            <?php $previousLedgerPage = 0; ?>
            <?php foreach ($ledgerPageNumbers as $pageNumber): ?>
                <?php if ($previousLedgerPage > 0 && $pageNumber > $previousLedgerPage + 1): ?><span class="pagination-gap">…</span><?php endif; ?>
                <a class="<?= $pageNumber === $ledgerCurrentPage ? 'active' : '' ?>" href="<?= e(url('modules/reports/account_ledger.php?' . http_build_query(array_merge($ledgerPageQuery, ['page' => $pageNumber])))) ?>"><?= e((string) $pageNumber) ?></a>
                <?php $previousLedgerPage = $pageNumber; ?>
            <?php endforeach; ?>
        </nav>
    <?php endif; ?>
</section>
<?php elseif (array_key_exists('account_id', $_GET)): ?>
<section class="card"><div class="empty-state">اختر حساباً صحيحاً ثم اضغط استعلام.</div></section>
<?php else: ?>
<section class="card account-ledger-welcome">
    <div class="empty-state"><strong>اختر الحساب والفترة</strong><span>ابحث باسم الحساب أو رقمه لعرض جميع الحركات والرصيد التراكمي.</span></div>
</section>
<?php endif; ?>

<?php include BASE_PATH . '/includes/footer.php'; ?>
