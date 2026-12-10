<?php
require_once __DIR__ . '/../../core/bootstrap.php';
require_login();
require_permission('vouchers.journal.view');

$pageTitle = 'سند قيد';
$activePage = 'vouchers';
$breadcrumb = ['السندات', 'سند قيد'];

if (!$pdo instanceof PDO) {
    include BASE_PATH . '/includes/header.php';
    include BASE_PATH . '/includes/footer.php';
    exit;
}

function journal_user_can_choose_date(?array $user): bool
{
    if (!$user) {
        return false;
    }

    return is_system_administrator($user);
}

function journal_valid_date(string $value): bool
{
    $date = DateTimeImmutable::createFromFormat('Y-m-d', $value);
    return $date instanceof DateTimeImmutable && $date->format('Y-m-d') === $value;
}

function journal_negative_amount(mixed $value): bool
{
    $raw = strtr((string) $value, ['−' => '-', '–' => '-', '—' => '-', '﹣' => '-', '－' => '-']);
    return preg_match('/-\s*[0-9٠-٩۰-۹]/u', $raw) === 1;
}

function journal_request_entries(array $input, array $accountIds, string $defaultStatement): array
{
    $entries = [];
    foreach ((array) ($input['account_id'] ?? []) as $index => $accountIdRaw) {
        $accountId = (int) $accountIdRaw;
        $debitRaw = $input['debit'][$index] ?? '';
        $creditRaw = $input['credit'][$index] ?? '';
        $lineStatement = clean_string($input['entry_statement'][$index] ?? '') ?: $defaultStatement;

        if ($accountId <= 0 && trim((string) $debitRaw) === '' && trim((string) $creditRaw) === '') {
            continue;
        }
        if (!in_array($accountId, $accountIds, true)) {
            throw new RuntimeException('اختر حساباً صحيحاً في كل سطر مستخدم.');
        }
        if (journal_negative_amount($debitRaw) || journal_negative_amount($creditRaw)) {
            throw new RuntimeException('لا يمكن إدخال مبلغ مدين أو دائن بالسالب.');
        }

        $debit = normalize_amount($debitRaw);
        $credit = normalize_amount($creditRaw);
        if ($debit < 0 || $credit < 0 || ($debit <= 0 && $credit <= 0)) {
            throw new RuntimeException('أدخل مبلغاً موجباً في المدين أو الدائن لكل سطر.');
        }
        if ($debit > 0 && $credit > 0) {
            throw new RuntimeException('لا يمكن أن يحتوي السطر نفسه على مبلغ مدين ودائن معاً.');
        }

        $entries[] = [
            'account_id' => $accountId,
            'debit' => $debit,
            'credit' => $credit,
            'statement' => $lineStatement,
        ];
    }

    if (count($entries) < 2) {
        throw new RuntimeException('أدخل طرفين محاسبيين على الأقل في سند القيد.');
    }
    ensure_balanced_entries($entries);

    return $entries;
}

function create_manual_journal_voucher(PDO $pdo, string $voucherDate, string $statement, string $notes, array $entries, int $userId): int
{
    assert_financial_period_is_open($pdo, $voucherDate);
    ensure_balanced_entries($entries);
    $totalDebit = array_sum(array_map(static fn(array $entry): float => (float) $entry['debit'], $entries));
    $totalCredit = array_sum(array_map(static fn(array $entry): float => (float) $entry['credit'], $entries));
    if ($totalDebit <= 0 || $totalCredit <= 0) {
        throw new RuntimeException('مجموع سند القيد يجب أن يكون أكبر من صفر.');
    }

    $voucherNumber = generate_yearly_number($pdo, 'vouchers', 'voucher_number', 'JV', (int) date('Y', strtotime($voucherDate)), 6);
    $pdo->beginTransaction();
    try {
        $voucherStatement = $pdo->prepare(
            "INSERT INTO vouchers
                (voucher_number, voucher_type, type, voucher_date, total_debit, total_credit,
                 description, related_module, created_by, total_amount, method, statement,
                 organized_by, approved_by, approval_status, status, created_at)
             VALUES (?, 'journal', 'journal', ?, ?, ?, ?, 'vouchers', ?, ?, 'cash', ?, ?, ?, 'approved', 'posted', NOW())"
        );
        $voucherStatement->execute([
            $voucherNumber,
            $voucherDate,
            $totalDebit,
            $totalCredit,
            $notes ?: $statement,
            $userId,
            $totalDebit,
            $statement,
            $userId,
            $userId,
        ]);
        $voucherId = (int) $pdo->lastInsertId();

        $entryStatement = $pdo->prepare(
            "INSERT INTO voucher_entries (voucher_id, account_id, debit, credit, description, statement, created_at)
             VALUES (?, ?, ?, ?, ?, ?, NOW())"
        );
        $movementStatement = $pdo->prepare(
            "INSERT INTO financial_movements
                (movement_date, type, reference_type, reference_id, account_id, debit, credit, description, created_by, created_at)
             VALUES (?, 'journal', 'vouchers', ?, ?, ?, ?, ?, ?, NOW())"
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
                $voucherDate,
                $voucherId,
                $entry['account_id'],
                $entry['debit'],
                $entry['credit'],
                $entry['statement'],
                $userId,
            ]);
        }

        log_audit($pdo, 'create_journal_voucher', 'vouchers', $voucherId, null, [
            'voucher_number' => $voucherNumber,
            'voucher_date' => $voucherDate,
            'statement' => $statement,
            'notes' => $notes,
            'total_debit' => $totalDebit,
            'total_credit' => $totalCredit,
            'entries' => $entries,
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

function update_manual_journal_voucher(
    PDO $pdo,
    int $voucherId,
    string $voucherDate,
    string $statement,
    string $notes,
    array $entries,
    int $userId
): void {
    ensure_balanced_entries($entries);
    $totalDebit = array_sum(array_map(static fn(array $entry): float => (float) $entry['debit'], $entries));
    $totalCredit = array_sum(array_map(static fn(array $entry): float => (float) $entry['credit'], $entries));
    if ($voucherId <= 0 || $totalDebit <= 0 || $totalCredit <= 0) {
        throw new RuntimeException('بيانات سند القيد المعدل غير مكتملة.');
    }

    $pdo->beginTransaction();
    try {
        $voucher = fetch_one(
            $pdo,
            "SELECT * FROM vouchers
             WHERE id = ? AND deleted_at IS NULL
             FOR UPDATE",
            [$voucherId]
        );
        if (!$voucher || (string) $voucher['type'] !== 'journal') {
            throw new RuntimeException('سند القيد المطلوب غير موجود.');
        }
        if ((string) $voucher['status'] !== 'posted') {
            throw new RuntimeException('لا يمكن تعديل سند قيد ملغى أو غير مرحل.');
        }
        if (!empty($voucher['payment_id']) || !in_array((string) ($voucher['related_module'] ?? ''), ['', 'vouchers'], true)) {
            throw new RuntimeException('لا يمكن تعديل قيد آلي مرتبط بعملية أخرى من هذه الصفحة.');
        }

        assert_financial_period_is_open($pdo, (string) $voucher['voucher_date']);
        assert_financial_period_is_open($pdo, $voucherDate);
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

        $pdo->prepare(
            "UPDATE vouchers
             SET voucher_date = ?, total_debit = ?, total_credit = ?, total_amount = ?,
                 description = ?, statement = ?, approved_by = ?, updated_at = NOW()
             WHERE id = ?"
        )->execute([
            $voucherDate,
            $totalDebit,
            $totalCredit,
            $totalDebit,
            $notes ?: $statement,
            $statement,
            $userId,
            $voucherId,
        ]);

        $entryStatement = $pdo->prepare(
            "INSERT INTO voucher_entries (voucher_id, account_id, debit, credit, description, statement, created_at)
             VALUES (?, ?, ?, ?, ?, ?, NOW())"
        );
        $movementStatement = $pdo->prepare(
            "INSERT INTO financial_movements
                (movement_date, type, reference_type, reference_id, account_id, debit, credit, description, created_by, created_at)
             VALUES (?, 'journal', 'vouchers', ?, ?, ?, ?, ?, ?, NOW())"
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
                $voucherDate,
                $voucherId,
                $entry['account_id'],
                $entry['debit'],
                $entry['credit'],
                $entry['statement'],
                $userId,
            ]);
        }

        log_audit($pdo, 'update_journal_voucher', 'vouchers', $voucherId, [
            'voucher' => $voucher,
            'entries' => $oldEntries,
        ], [
            'voucher_date' => $voucherDate,
            'statement' => $statement,
            'notes' => $notes,
            'total_debit' => $totalDebit,
            'total_credit' => $totalCredit,
            'entries' => $entries,
            'updated_by' => $userId,
        ]);
        invalidate_financial_ui_cache();
        $pdo->commit();
    } catch (Throwable $exception) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $exception;
    }
}

$currentJournalUser = current_user($pdo);
$journalUserId = (int) ($currentJournalUser['id'] ?? $_SESSION['user_id'] ?? 0);
$journalCashAccountId = ensure_user_cashbox_account($pdo, $journalUserId, 'cash', $journalUserId);
$journalPosAccountId = ensure_user_cashbox_account($pdo, $journalUserId, 'pos', $journalUserId);
$sharedCashAccountId = ensure_system_account($pdo, '1000');
$sharedPosAccountId = ensure_system_account($pdo, '1020');
$canCreateJournal = can_voucher_action('journal', 'create');
$canChooseDate = journal_user_can_choose_date($currentJournalUser);
$canEditJournal = is_system_administrator($currentJournalUser);

$accounts = fetch_all(
    $pdo,
    "SELECT accounts.id, accounts.code, accounts.name
     FROM accounts
     WHERE accounts.deleted_at IS NULL AND accounts.status = 'active'
     ORDER BY accounts.code"
);
if (!is_system_administrator($currentJournalUser)) {
    $accounts = array_values(array_filter(
        $accounts,
        static function (array $account) use ($journalUserId): bool {
            $cashboxAccount = user_cashbox_account_metadata_from_code((string) ($account['code'] ?? ''));
            return !$cashboxAccount || (int) $cashboxAccount['user_id'] === $journalUserId;
        }
    ));
}
$accountIds = array_map(static fn(array $account): int => (int) $account['id'], $accounts);

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'create_journal_voucher') {
    require_csrf();
    require_voucher_action('journal', 'create');
    try {
        $statement = clean_string($_POST['statement'] ?? '');
        $notes = clean_string($_POST['notes'] ?? '');
        if ($statement === '') {
            throw new RuntimeException('البيان مطلوب لحفظ سند القيد.');
        }

        $voucherDate = date('Y-m-d');
        if ($canChooseDate) {
            $requestedDate = clean_string($_POST['voucher_date'] ?? $voucherDate);
            if (!journal_valid_date($requestedDate)) {
                throw new RuntimeException('تاريخ السند غير صحيح.');
            }
            $voucherDate = $requestedDate;
        }

        $entries = journal_request_entries($_POST, $accountIds, $statement);
        foreach ($entries as &$entry) {
            if ((int) $entry['account_id'] === $sharedCashAccountId) {
                $entry['account_id'] = $journalCashAccountId;
            } elseif ((int) $entry['account_id'] === $sharedPosAccountId) {
                $entry['account_id'] = $journalPosAccountId;
            }

            $cashboxOwner = user_cashbox_account_metadata($pdo, (int) $entry['account_id']);
            if (
                $cashboxOwner
                && !is_system_administrator($currentJournalUser)
                && (int) $cashboxOwner['user_id'] !== $journalUserId
            ) {
                throw new RuntimeException('لا يمكنك تسجيل قيد على صندوق مستخدم آخر.');
            }
        }
        unset($entry);
        ensure_balanced_entries($entries);
        $voucherId = create_manual_journal_voucher(
            $pdo,
            $voucherDate,
            $statement,
            $notes,
            $entries,
            $journalUserId
        );
        set_flash('success', 'تم حفظ سند القيد بنجاح.');
        redirect('modules/vouchers/journal.php');
    } catch (Throwable $exception) {
        set_flash('danger', 'تعذر حفظ سند القيد: ' . safe_exception_message($exception));
        redirect('modules/vouchers/journal.php?new=1');
    }
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'update_journal_voucher') {
    require_csrf();
    require_system_administrator();
    try {
        $voucherId = (int) ($_POST['voucher_id'] ?? 0);
        $statement = clean_string($_POST['statement'] ?? '');
        $notes = clean_string($_POST['notes'] ?? '');
        $voucherDate = clean_string($_POST['voucher_date'] ?? '');
        if ($statement === '') {
            throw new RuntimeException('البيان مطلوب لتعديل سند القيد.');
        }
        if (!journal_valid_date($voucherDate)) {
            throw new RuntimeException('تاريخ السند غير صحيح.');
        }
        $entries = journal_request_entries($_POST, $accountIds, $statement);
        update_manual_journal_voucher(
            $pdo,
            $voucherId,
            $voucherDate,
            $statement,
            $notes,
            $entries,
            $journalUserId
        );
        set_flash('success', 'تم تعديل سند القيد وتحديث الحركات المحاسبية بنجاح.');
    } catch (Throwable $exception) {
        set_flash('danger', 'تعذر تعديل سند القيد: ' . safe_exception_message($exception));
    }
    redirect('modules/vouchers/journal.php');
}

$dateFrom = clean_string($_GET['date_from'] ?? '');
$dateTo = clean_string($_GET['date_to'] ?? '');
$journalSearch = mb_substr(clean_string($_GET['q'] ?? ''), 0, 120);
if ($dateFrom !== '' && $dateTo !== '' && journal_valid_date($dateFrom) && journal_valid_date($dateTo) && $dateFrom > $dateTo) {
    [$dateFrom, $dateTo] = [$dateTo, $dateFrom];
}
$journalConditions = ["vouchers.deleted_at IS NULL", "vouchers.type = 'journal'"];
$journalConditions[] = "COALESCE(vouchers.related_module, '') NOT IN (
    'seat_reservation_fee',
    'seat_reservation_discount',
    'seat_reservation_edit',
    'seat_reservation_cancellation',
    'future_reservation_entitlement_reversal'
)";
$journalParams = [];
if ($dateFrom !== '' && journal_valid_date($dateFrom)) {
    $journalConditions[] = 'vouchers.voucher_date >= ?';
    $journalParams[] = $dateFrom;
}
if ($dateTo !== '' && journal_valid_date($dateTo)) {
    $journalConditions[] = 'vouchers.voucher_date <= ?';
    $journalParams[] = $dateTo;
}
if ($journalSearch !== '') {
    $journalConditions[] = '(vouchers.voucher_number LIKE ? OR vouchers.statement LIKE ? OR vouchers.description LIKE ? OR users.name LIKE ?)';
    $journalLike = '%' . $journalSearch . '%';
    array_push($journalParams, $journalLike, $journalLike, $journalLike, $journalLike);
}
if (!cashbox_main_accountant_can_view_all($currentJournalUser)) {
    $journalConditions[] = 'vouchers.organized_by = ?';
    $journalParams[] = (int) ($currentJournalUser['id'] ?? 0);
}
$journalPerPage = 30;
$journalTotal = (int) fetch_value(
    $pdo,
    "SELECT COUNT(*)
     FROM vouchers
     INNER JOIN users ON users.id = vouchers.organized_by
     WHERE " . implode(' AND ', $journalConditions),
    $journalParams,
    0
);
$journalTotalPages = max(1, (int) ceil($journalTotal / $journalPerPage));
$journalCurrentPage = max(1, min((int) ($_GET['page'] ?? 1), $journalTotalPages));
$journalOffset = ($journalCurrentPage - 1) * $journalPerPage;
$journals = fetch_all(
    $pdo,
    "SELECT vouchers.*, users.name AS organizer
     FROM vouchers
     INNER JOIN users ON users.id = vouchers.organized_by
     WHERE " . implode(' AND ', $journalConditions) . "
     ORDER BY vouchers.voucher_date DESC, vouchers.id DESC
     LIMIT {$journalPerPage} OFFSET {$journalOffset}",
    $journalParams
);
$journalEntriesByVoucher = [];
if ($canEditJournal && $journals) {
    $journalIds = array_map(static fn(array $journal): int => (int) $journal['id'], $journals);
    $placeholders = implode(',', array_fill(0, count($journalIds), '?'));
    $journalEntryRows = fetch_all(
        $pdo,
        "SELECT voucher_entries.*
         FROM voucher_entries
         WHERE voucher_entries.voucher_id IN ({$placeholders})
           AND voucher_entries.deleted_at IS NULL
         ORDER BY voucher_entries.voucher_id, voucher_entries.id",
        $journalIds
    );
    foreach ($journalEntryRows as $entry) {
        $journalEntriesByVoucher[(int) $entry['voucher_id']][] = $entry;
    }
}

$today = date('Y-m-d');
$previewNumber = $canCreateJournal
    ? generate_yearly_number($pdo, 'vouchers', 'voucher_number', 'JV', (int) date('Y'), 6)
    : '';
$openNewForm = ($_GET['new'] ?? '') === '1';

include BASE_PATH . '/includes/header.php';
?>
<section class="journal-board">
    <div class="journal-page-head">
        <div><h2>سندات القيد</h2><p>قيود محاسبية متوازنة، مع تسجيل كامل في الحركات المالية وسجل التدقيق.</p></div>
        <div class="journal-primary-actions">
            <button class="btn btn-light" type="button" data-open-modal="journalQueryModal">استعلام بتاريخ</button>
            <?php if ($canCreateJournal): ?><button class="btn btn-primary" type="button" data-open-modal="journalCreateModal">سند قيد جديد</button><?php endif; ?>
        </div>
    </div>

    <div class="journal-query-summary">
        <span>الفترة المعروضة: <strong><?= e(($dateFrom ?: 'البداية') . ' - ' . ($dateTo ?: 'اليوم')) ?></strong></span>
        <span>عدد السندات: <strong><?= e((string) $journalTotal) ?></strong></span>
    </div>

    <div class="vouchers-table-wrap">
        <table class="vouchers-table journal-vouchers-table" id="journalVouchersTable">
            <thead><tr><th>رقم السند</th><th>تاريخ السند</th><th>البيان</th><th>الملاحظات</th><th>إجمالي المدين</th><th>إجمالي الدائن</th><th>الموظف</th><th>الحالة</th><th>إجراء</th></tr></thead>
            <tbody>
            <?php foreach ($journals as $journal): ?>
                <?php
                $journalIsManual = empty($journal['payment_id'])
                    && in_array((string) ($journal['related_module'] ?? ''), ['', 'vouchers'], true)
                    && (string) $journal['status'] === 'posted';
                ?>
                <tr>
                    <td><strong><?= e($journal['voucher_number']) ?></strong></td>
                    <td><?= short_date($journal['voucher_date']) ?></td>
                    <td class="voucher-statement-cell"><?= e($journal['statement']) ?></td>
                    <td class="voucher-statement-cell"><?= e($journal['description'] ?: '-') ?></td>
                    <td><?= money_iqd($journal['total_debit']) ?></td>
                    <td><?= money_iqd($journal['total_credit']) ?></td>
                    <td><?= e($journal['organizer']) ?></td>
                    <td><?= status_badge($journal['status']) ?></td>
                    <td>
                        <details class="row-actions" data-row-menu>
                            <summary aria-label="إجراءات سند القيد"><span></span><span></span><span></span></summary>
                            <div class="row-actions-menu">
                                <a target="_blank" rel="noopener" href="<?= url('modules/vouchers/print.php?id=' . (int) $journal['id'] . '&autoprint=1') ?>">طباعة</a>
                                <?php if ($canEditJournal && $journalIsManual): ?>
                                    <button type="button" data-open-modal="journalEditModal<?= e((string) $journal['id']) ?>">تعديل</button>
                                <?php endif; ?>
                            </div>
                        </details>
                    </td>
                </tr>
            <?php endforeach; ?>
            <?php if (!$journals): ?><tr><td colspan="9"><div class="empty-state">لا توجد سندات قيد ضمن الفترة المحددة.</div></td></tr><?php endif; ?>
            </tbody>
        </table>
    </div>
    <?php if ($journalTotalPages > 1): ?>
        <nav class="attendance-report-pagination" aria-label="صفحات سندات القيد">
            <?php
            $journalPageStart = max(1, $journalCurrentPage - 2);
            $journalPageEnd = min($journalTotalPages, $journalCurrentPage + 2);
            $journalPageNumbers = array_values(array_unique(array_filter([
                1,
                ...range($journalPageStart, $journalPageEnd),
                $journalTotalPages,
            ], static fn(int $pageNumber): bool => $pageNumber >= 1 && $pageNumber <= $journalTotalPages)));
            sort($journalPageNumbers);
            $journalBaseQuery = array_filter([
                'date_from' => $dateFrom,
                'date_to' => $dateTo,
                'q' => $journalSearch,
            ], static fn(mixed $value): bool => $value !== '' && $value !== null);
            $previousJournalPage = 0;
            ?>
            <?php foreach ($journalPageNumbers as $pageNumber): ?>
                <?php if ($previousJournalPage > 0 && $pageNumber > $previousJournalPage + 1): ?><span class="pagination-gap">…</span><?php endif; ?>
                <a class="<?= $pageNumber === $journalCurrentPage ? 'active' : '' ?>"
                   href="<?= e(url('modules/vouchers/journal.php?' . http_build_query(array_merge($journalBaseQuery, ['page' => $pageNumber])))) ?>"
                   <?= $pageNumber === $journalCurrentPage ? 'aria-current="page"' : '' ?>><?= e((string) $pageNumber) ?></a>
                <?php $previousJournalPage = $pageNumber; ?>
            <?php endforeach; ?>
        </nav>
    <?php endif; ?>
</section>

<div class="modal-backdrop" id="journalQueryModal">
    <div class="modal journal-query-modal">
        <div class="modal-header"><h2>استعلام سندات القيد</h2><button class="close-modal" type="button" data-close-modal>×</button></div>
        <div class="modal-body">
            <form method="get" class="journal-date-query-form">
                <label><span>بحث</span><input type="search" name="q" value="<?= e($journalSearch) ?>" placeholder="رقم السند، البيان أو الموظف"></label>
                <label><span>من تاريخ</span><input type="date" name="date_from" value="<?= e($dateFrom) ?>"></label>
                <label><span>إلى تاريخ</span><input type="date" name="date_to" value="<?= e($dateTo) ?>"></label>
                <div class="form-actions"><button class="btn btn-primary" type="submit">استعلام</button><a class="btn btn-light" href="<?= url('modules/vouchers/journal.php') ?>">إعادة تعيين</a></div>
            </form>
        </div>
    </div>
</div>

<?php if ($canEditJournal): ?>
    <?php foreach ($journals as $journal): ?>
        <?php
        $journalIsManual = empty($journal['payment_id'])
            && in_array((string) ($journal['related_module'] ?? ''), ['', 'vouchers'], true)
            && (string) $journal['status'] === 'posted';
        if (!$journalIsManual) {
            continue;
        }
        $editEntries = $journalEntriesByVoucher[(int) $journal['id']] ?? [];
        ?>
        <div class="modal-backdrop journal-create-backdrop" id="journalEditModal<?= e((string) $journal['id']) ?>">
            <div class="modal journal-create-modal">
                <div class="modal-header">
                    <h2>تعديل سند القيد <?= e($journal['voucher_number']) ?></h2>
                    <button class="close-modal" type="button" data-close-modal>×</button>
                </div>
                <div class="modal-body">
                    <form method="post" class="journal-voucher-form" data-journal-edit-form>
                        <?= csrf_field() ?>
                        <input type="hidden" name="action" value="update_journal_voucher">
                        <input type="hidden" name="voucher_id" value="<?= e((string) $journal['id']) ?>">
                        <div class="journal-form-meta">
                            <label><span>رقم السند</span><input type="text" value="<?= e($journal['voucher_number']) ?>" readonly></label>
                            <label><span>تاريخ السند</span><input type="date" name="voucher_date" value="<?= e($journal['voucher_date']) ?>" required></label>
                            <label class="journal-statement-field"><span>البيان</span><input type="text" name="statement" value="<?= e($journal['statement']) ?>" required></label>
                            <label class="journal-notes-field"><span>ملاحظات</span><input type="text" name="notes" value="<?= e($journal['description']) ?>"></label>
                        </div>
                        <div class="journal-entry-wrap">
                            <table class="journal-entry-table">
                                <thead><tr><th>ت</th><th>الحساب</th><th>المدين</th><th>الدائن</th><th>البيان</th><th></th></tr></thead>
                                <tbody data-journal-edit-rows>
                                <?php foreach ($editEntries as $index => $entry): ?>
                                    <tr>
                                        <td class="journal-line-number"><?= e((string) ($index + 1)) ?></td>
                                        <td><select name="account_id[]" data-account-search required><option value="">اكتب اسم الحساب أو الرقم</option><?php foreach ($accounts as $account): ?><option value="<?= e((string) $account['id']) ?>" <?= (int) $account['id'] === (int) $entry['account_id'] ? 'selected' : '' ?>><?= e($account['code'] . ' - ' . $account['name']) ?></option><?php endforeach; ?></select></td>
                                        <td><input type="text" name="debit[]" data-money-input inputmode="numeric" value="<?= e(number_format((float) $entry['debit'], 0, '.', ',')) ?>"></td>
                                        <td><input type="text" name="credit[]" data-money-input inputmode="numeric" value="<?= e(number_format((float) $entry['credit'], 0, '.', ',')) ?>"></td>
                                        <td><input type="text" name="entry_statement[]" value="<?= e($entry['statement'] ?: $entry['description']) ?>"></td>
                                        <td><button class="journal-remove-entry" type="button" data-remove-journal-entry aria-label="حذف السطر">×</button></td>
                                    </tr>
                                <?php endforeach; ?>
                                </tbody>
                                <tfoot>
                                    <tr><td colspan="2">المجموع</td><td data-journal-edit-debit-total>0 د.ع</td><td data-journal-edit-credit-total>0 د.ع</td><td colspan="2"></td></tr>
                                    <tr class="journal-difference-row"><td colspan="2">الفرق بين المدين والدائن</td><td colspan="4" data-journal-edit-difference>0 د.ع</td></tr>
                                </tfoot>
                            </table>
                            <button class="btn btn-light btn-sm journal-add-entry" type="button" data-add-journal-edit-entry>إضافة سطر</button>
                        </div>
                        <div class="form-actions journal-form-actions">
                            <button class="btn btn-primary" type="submit">حفظ التعديل</button>
                            <button class="btn btn-light" type="button" data-close-modal>رجوع</button>
                        </div>
                    </form>
                </div>
            </div>
        </div>
    <?php endforeach; ?>
<?php endif; ?>

<?php if ($canCreateJournal): ?>
<div class="modal-backdrop journal-create-backdrop" id="journalCreateModal">
    <div class="modal journal-create-modal">
        <div class="modal-header"><h2>سند قيد جديد</h2><button class="close-modal" type="button" data-close-modal>×</button></div>
        <div class="modal-body">
            <form method="post" id="journalVoucherForm" class="journal-voucher-form">
                <?= csrf_field() ?>
                <input type="hidden" name="action" value="create_journal_voucher">
                <div class="journal-form-meta">
                    <label><span>رقم السند</span><input id="journalVoucherNumber" type="text" value="<?= e($previewNumber) ?>" readonly></label>
                    <label><span>تاريخ السند<?= $canChooseDate ? '' : ' (تاريخ اليوم)' ?></span><input id="journalVoucherDate" type="date" name="voucher_date" value="<?= e($today) ?>" <?= $canChooseDate ? '' : 'readonly' ?>></label>
                    <label class="journal-statement-field"><span>البيان</span><input type="text" name="statement" required placeholder="اكتب بيان سند القيد"></label>
                    <label class="journal-notes-field"><span>ملاحظات (اختياري)</span><input type="text" name="notes" placeholder="ملاحظات إضافية"></label>
                </div>

                <div class="journal-entry-wrap">
                    <table class="journal-entry-table">
                        <thead><tr><th>ت</th><th>الحساب</th><th>المدين</th><th>الدائن</th><th>البيان</th><th></th></tr></thead>
                        <tbody id="journalEntryRows"></tbody>
                        <tfoot>
                            <tr><td colspan="2">المجموع</td><td id="journalDebitTotal">0 د.ع</td><td id="journalCreditTotal">0 د.ع</td><td colspan="2"></td></tr>
                            <tr class="journal-difference-row"><td colspan="2">الفرق بين المدين والدائن</td><td colspan="4" id="journalDifference">0 د.ع</td></tr>
                        </tfoot>
                    </table>
                    <button class="btn btn-light btn-sm journal-add-entry" type="button" id="addJournalEntry">إضافة سطر</button>
                </div>

                <div class="form-actions journal-form-actions">
                    <button class="btn btn-primary" type="submit">حفظ</button>
                    <a class="btn btn-light" href="<?= url('modules/vouchers/journal.php') ?>">رجوع</a>
                    <button class="btn btn-light" type="reset" id="newJournalVoucher">جديد</button>
                </div>
            </form>
        </div>
    </div>
</div>

<template id="journalEntryTemplate">
    <tr>
        <td class="journal-line-number"></td>
        <td><select name="account_id[]" data-account-search required><option value="">اكتب اسم الحساب أو الرقم</option><?php foreach ($accounts as $account): ?><option value="<?= e((string) $account['id']) ?>"><?= e($account['code'] . ' - ' . $account['name']) ?></option><?php endforeach; ?></select></td>
        <td><input type="text" name="debit[]" data-money-input inputmode="numeric" placeholder="0"></td>
        <td><input type="text" name="credit[]" data-money-input inputmode="numeric" placeholder="0"></td>
        <td><input type="text" name="entry_statement[]" placeholder="بيان السطر"></td>
        <td><button class="journal-remove-entry" type="button" data-remove-journal-entry aria-label="حذف السطر">×</button></td>
    </tr>
</template>
<template id="journalEditEntryTemplate">
    <tr>
        <td class="journal-line-number"></td>
        <td><select name="account_id[]" data-account-search required><option value="">اكتب اسم الحساب أو الرقم</option><?php foreach ($accounts as $account): ?><option value="<?= e((string) $account['id']) ?>"><?= e($account['code'] . ' - ' . $account['name']) ?></option><?php endforeach; ?></select></td>
        <td><input type="text" name="debit[]" data-money-input inputmode="numeric" placeholder="0"></td>
        <td><input type="text" name="credit[]" data-money-input inputmode="numeric" placeholder="0"></td>
        <td><input type="text" name="entry_statement[]" placeholder="بيان السطر"></td>
        <td><button class="journal-remove-entry" type="button" data-remove-journal-entry aria-label="حذف السطر">×</button></td>
    </tr>
</template>
<script>
document.addEventListener('DOMContentLoaded', () => {
    const form = document.getElementById('journalVoucherForm');
    const rows = document.getElementById('journalEntryRows');
    const template = document.getElementById('journalEntryTemplate');
    const addButton = document.getElementById('addJournalEntry');
    const debitTotal = document.getElementById('journalDebitTotal');
    const creditTotal = document.getElementById('journalCreditTotal');
    const difference = document.getElementById('journalDifference');
    const dateField = document.getElementById('journalVoucherDate');
    const numberField = document.getElementById('journalVoucherNumber');
    if (!form || !rows || !template) return;

    const parseMoney = (value) => window.zuhurParseMoney ? window.zuhurParseMoney(value) : Number(String(value || '').replace(/[^\d.]/g, ''));
    const formatMoney = (value) => `${Number(value || 0).toLocaleString('ar-IQ')} د.ع`;

    function updateTotals() {
        let debit = 0;
        let credit = 0;
        rows.querySelectorAll('tr').forEach((row, index) => {
            row.querySelector('.journal-line-number').textContent = String(index + 1);
            debit += parseMoney(row.querySelector('[name="debit[]"]')?.value);
            credit += parseMoney(row.querySelector('[name="credit[]"]')?.value);
        });
        const gap = Math.abs(debit - credit);
        debitTotal.textContent = formatMoney(debit);
        creditTotal.textContent = formatMoney(credit);
        difference.textContent = formatMoney(gap);
        difference.classList.toggle('is-balanced', gap < 0.001 && debit > 0);
        difference.classList.toggle('is-unbalanced', gap >= 0.001);
    }

    function addRow() {
        rows.appendChild(template.content.cloneNode(true));
        window.zuhurFormatMoneyInputs?.(rows);
        window.zuhurInitStudentSearchSelects?.();
        updateTotals();
    }

    rows.addEventListener('input', updateTotals);
    rows.addEventListener('click', (event) => {
        const remove = event.target.closest('[data-remove-journal-entry]');
        if (!remove) return;
        if (rows.querySelectorAll('tr').length <= 2) return;
        remove.closest('tr')?.remove();
        updateTotals();
    });
    addButton?.addEventListener('click', addRow);
    dateField?.addEventListener('change', () => {
        const year = String(dateField.value || '').slice(0, 4);
        if (year && numberField) numberField.value = numberField.value.replace(/^JV-\d{4}-/, `JV-${year}-`);
    });
    form.addEventListener('reset', () => window.setTimeout(() => {
        rows.innerHTML = '';
        addRow();
        addRow();
        updateTotals();
    }, 0));
    form.addEventListener('submit', (event) => {
        updateTotals();
        if (difference.classList.contains('is-unbalanced') || debitTotal.textContent === formatMoney(0)) {
            event.preventDefault();
            window.alert('يجب أن يتساوى مجموع المدين مع مجموع الدائن قبل الحفظ.');
        }
    });
    addRow();
    addRow();
    window.zuhurInitStudentSearchSelects?.();
    <?= $openNewForm ? "document.getElementById('journalCreateModal')?.classList.add('active');" : '' ?>

    const editTemplate = document.getElementById('journalEditEntryTemplate');
    document.querySelectorAll('[data-journal-edit-form]').forEach((editForm) => {
        const editRows = editForm.querySelector('[data-journal-edit-rows]');
        const editDebitTotal = editForm.querySelector('[data-journal-edit-debit-total]');
        const editCreditTotal = editForm.querySelector('[data-journal-edit-credit-total]');
        const editDifference = editForm.querySelector('[data-journal-edit-difference]');
        const updateEditTotals = () => {
            let debit = 0;
            let credit = 0;
            editRows.querySelectorAll('tr').forEach((row, index) => {
                row.querySelector('.journal-line-number').textContent = String(index + 1);
                debit += parseMoney(row.querySelector('[name="debit[]"]')?.value);
                credit += parseMoney(row.querySelector('[name="credit[]"]')?.value);
            });
            const gap = Math.abs(debit - credit);
            editDebitTotal.textContent = formatMoney(debit);
            editCreditTotal.textContent = formatMoney(credit);
            editDifference.textContent = formatMoney(gap);
            editDifference.classList.toggle('is-balanced', gap < 0.001 && debit > 0);
            editDifference.classList.toggle('is-unbalanced', gap >= 0.001);
        };
        editForm.querySelector('[data-add-journal-edit-entry]')?.addEventListener('click', () => {
            editRows.appendChild(editTemplate.content.cloneNode(true));
            window.zuhurFormatMoneyInputs?.(editRows);
            window.zuhurInitStudentSearchSelects?.();
            updateEditTotals();
        });
        editRows.addEventListener('input', updateEditTotals);
        editRows.addEventListener('click', (event) => {
            const remove = event.target.closest('[data-remove-journal-entry]');
            if (!remove || editRows.querySelectorAll('tr').length <= 2) return;
            remove.closest('tr')?.remove();
            updateEditTotals();
        });
        editForm.addEventListener('submit', (event) => {
            updateEditTotals();
            if (editDifference.classList.contains('is-unbalanced') || editDebitTotal.textContent === formatMoney(0)) {
                event.preventDefault();
                window.alert('يجب أن يتساوى مجموع المدين مع مجموع الدائن قبل حفظ التعديل.');
            }
        });
        updateEditTotals();
    });
});
</script>
<?php endif; ?>
<?php include BASE_PATH . '/includes/footer.php'; ?>
