<?php
require_once __DIR__ . '/../../core/bootstrap.php';
require_login();
require_any_permission(['cashboxes.view', 'cashboxes.manage', 'accounts.manage']);

$pageTitle = 'كشف الصناديق';
$activePage = 'cashboxes';
$breadcrumb = ['الصناديق'];

if (!$pdo instanceof PDO) {
    include BASE_PATH . '/includes/header.php';
    include BASE_PATH . '/includes/footer.php';
    exit;
}

function cashbox_direction_badge(string $direction): string
{
    return $direction === 'out'
        ? '<span class="badge badge-danger">صرف</span>'
        : '<span class="badge badge-success">قبض</span>';
}

function cashbox_voucher_type_label(?string $type): string
{
    return [
        'receipt' => 'سند قبض',
        'payment' => 'سند صرف',
        'journal' => 'سند قيد',
        'adjustment' => 'سند تسوية',
    ][$type ?? ''] ?? 'سند';
}

function cashbox_source_text(array $movement): string
{
    if (($movement['source_type'] ?? '') === 'payment') {
        return 'مدفوعة طالب ' . ($movement['payment_code'] ?: ('#' . $movement['payment_id']));
    }

    if (($movement['source_type'] ?? '') === 'voucher') {
        return cashbox_voucher_type_label($movement['voucher_type'] ?? '') . ' ' . ($movement['voucher_number'] ?: ('#' . $movement['voucher_id']));
    }

    if (($movement['source_type'] ?? '') === 'reservation_cancellation') {
        return 'إلغاء حجز مقعد' . (!empty($movement['voucher_number']) ? ' - ' . $movement['voucher_number'] : '');
    }

    if (($movement['source_type'] ?? '') === 'cashbox_transfer') {
        return 'تحويل بين صناديق المستخدمين' . (!empty($movement['voucher_number']) ? ' - ' . $movement['voucher_number'] : '');
    }

    return (string) ($movement['source_type'] ?? '-');
}

function cashbox_source_url(array $movement): string
{
    if (($movement['source_type'] ?? '') === 'payment' && !empty($movement['payment_id'])) {
        return url('modules/payments/show.php?id=' . (int) $movement['payment_id']);
    }

    if (($movement['source_type'] ?? '') === 'voucher' && !empty($movement['voucher_id'])) {
        return url('modules/vouchers/print.php?id=' . (int) $movement['voucher_id']);
    }

    if (!empty($movement['voucher_id'])) {
        return url('modules/vouchers/print.php?id=' . (int) $movement['voucher_id']);
    }

    return '';
}

if (!school_cashbox_table_ready($pdo)) {
    set_flash('danger', 'سجل حركات الصناديق غير موجود. استورد ملف التحديث الخاص بالصناديق أولاً.');
}

$currentCashboxUser = current_user($pdo);
$canViewAllCashboxes = cashbox_main_accountant_can_view_all($currentCashboxUser);
$selectedCashboxId = (int) ($_GET['cashbox_id'] ?? 0);
$selectedCashboxLabel = $canViewAllCashboxes ? 'كل الصناديق' : 'صناديق المستخدم الحالية';
$cashboxOptions = [];
if ($canViewAllCashboxes) {
    $cashboxOptions = fetch_all(
        $pdo,
        "SELECT user_cashboxes.id, user_cashboxes.user_id, user_cashboxes.cashbox_type, user_cashboxes.name,
                users.name AS user_name, users.username
         FROM user_cashboxes
         INNER JOIN users ON users.id = user_cashboxes.user_id AND users.deleted_at IS NULL
         WHERE user_cashboxes.deleted_at IS NULL
           AND user_cashboxes.status = 'active'
         ORDER BY users.name, FIELD(user_cashboxes.cashbox_type, 'cash', 'pos')"
    );
    if ($selectedCashboxId > 0) {
        $selectedCashbox = null;
        foreach ($cashboxOptions as $cashboxOption) {
            if ((int) $cashboxOption['id'] === $selectedCashboxId) {
                $selectedCashbox = $cashboxOption;
                break;
            }
        }
        if ($selectedCashbox) {
            $_GET['created_by_user_id'] = (int) $selectedCashbox['user_id'];
            $_GET['cashbox_type'] = (string) $selectedCashbox['cashbox_type'];
            $selectedCashboxLabel = (string) $selectedCashbox['name'];
        } else {
            $selectedCashboxId = 0;
            unset($_GET['cashbox_id'], $_GET['created_by_user_id']);
        }
    }
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'reset_cashboxes') {
    require_csrf();
    require_any_permission(['cashboxes.manage', 'accounts.manage']);

    if (!$canViewAllCashboxes) {
        set_flash('danger', 'تصفير جميع الصناديق متاح لمدير النظام فقط.');
        redirect('modules/cashboxes/index.php');
    }

    if (trim((string) ($_POST['reset_confirmation'] ?? '')) !== 'تصفير الصناديق') {
        set_flash('danger', 'اكتب عبارة "تصفير الصناديق" كاملة لتأكيد العملية.');
        redirect('modules/cashboxes/index.php');
    }

    try {
        $result = reset_all_cashboxes($pdo, (int) ($currentCashboxUser['id'] ?? 0), clean_string($_POST['reason'] ?? 'بدء العمل الفعلي'));
        set_flash('success', 'تم تصفير صناديق النقد وPOS بنجاح. أُرشفت ' . (int) $result['affected'] . ' حركة سابقة في سجل التدقيق.');
    } catch (Throwable $exception) {
        set_flash('danger', 'تعذر تصفير الصناديق: ' . safe_exception_message($exception));
    }
    redirect('modules/cashboxes/index.php');
}

$userCashboxBalances = cashbox_user_balances($pdo, $currentCashboxUser);
$cashboxSchools = cashbox_visible_schools($pdo, $currentCashboxUser);
$printQuery = array_filter($_GET, static fn(mixed $value): bool => $value !== '' && $value !== null);
$summary = cashbox_statement_summary($pdo, $_GET, $currentCashboxUser);
$cashboxPerPage = 50;
$cashboxTotal = 0;
$cashboxTotalPages = 1;
$cashboxCurrentPage = 1;
$cashboxOffset = 0;
if (function_exists('cashbox_statement_count')) {
    $cashboxTotal = cashbox_statement_count($pdo, $_GET, $currentCashboxUser);
    $cashboxTotalPages = max(1, (int) ceil($cashboxTotal / $cashboxPerPage));
    $cashboxCurrentPage = max(1, min((int) ($_GET['page'] ?? 1), $cashboxTotalPages));
    $cashboxOffset = ($cashboxCurrentPage - 1) * $cashboxPerPage;
    $movements = cashbox_statement_rows($pdo, $_GET, $currentCashboxUser, $cashboxPerPage, $cashboxOffset);
} else {
    $movements = cashbox_statement_rows($pdo, $_GET, $currentCashboxUser, $cashboxPerPage);
    $cashboxTotal = count($movements);
}

include BASE_PATH . '/includes/header.php';
?>
<section class="cashboxes-page">
    <div class="cashbox-user-balances" aria-label="أرصدة صناديق المستخدمين">
        <?php foreach ($userCashboxBalances as $box): ?>
            <article>
                <div><span><?= e($box['cashbox_name']) ?></span><small>@<?= e($box['username']) ?></small></div>
                <strong><?= money_iqd($box['cash_balance']) ?></strong>
                <em>صندوق نقدي</em>
            </article>
            <article>
                <div><span><?= e($box['pos_cashbox_name'] ?: 'صندوق POS - ' . $box['user_name']) ?></span><small>@<?= e($box['username']) ?></small></div>
                <strong><?= money_iqd($box['pos_balance']) ?></strong>
                <em>دفع إلكتروني</em>
            </article>
        <?php endforeach; ?>
    </div>

    <div class="cashboxes-overview">
        <article class="metric-card">
            <span class="metric-icon metric-balance"></span>
            <div><span>الرصيد الافتتاحي</span><strong><?= money_iqd($summary['opening_balance']) ?></strong></div>
        </article>
        <article class="metric-card green">
            <span class="metric-icon metric-cash"></span>
            <div><span>رصيد صندوق النقد</span><strong><?= money_iqd($summary['cash_balance']) ?></strong></div>
        </article>
        <article class="metric-card blue">
            <span class="metric-icon metric-balance"></span>
            <div><span>رصيد صندوق POS</span><strong><?= money_iqd($summary['pos_balance']) ?></strong></div>
        </article>
        <article class="metric-card green">
            <span class="metric-icon metric-cash"></span>
            <div><span>إجمالي القبض</span><strong><?= money_iqd($summary['total_in']) ?></strong></div>
        </article>
        <article class="metric-card red">
            <span class="metric-icon metric-late"></span>
            <div><span>إجمالي الصرف</span><strong><?= money_iqd($summary['total_out']) ?></strong></div>
        </article>
        <article class="metric-card green">
            <span class="metric-icon metric-cash"></span>
            <div><span>الرصيد الختامي</span><strong><?= money_iqd($summary['closing_balance']) ?></strong></div>
        </article>
    </div>

    <div class="cashboxes-board">
        <div class="cashboxes-board-head">
            <div><h2>كشف حركات الصندوق</h2><p>النطاق الحالي: <?= e($selectedCashboxLabel) ?>. كل حركة مرتبطة بسندها وحسابها المدين والدائن.</p></div>
            <div class="cashboxes-board-actions">
                <div class="cashboxes-reconciliation"><span>نقد: <?= money_iqd($summary['cash_opening']) ?> + <?= money_iqd($summary['cash_in']) ?> - <?= money_iqd($summary['cash_out']) ?></span><strong><?= money_iqd($summary['cash_balance']) ?></strong></div>
            </div>
        </div>
        <form class="cashboxes-filterbar" method="get">
            <input type="search" name="q" value="<?= e($_GET['q'] ?? '') ?>" placeholder="بحث برقم سند، مدفوعة، طالب أو بيان">
            <select name="school_id">
                <option value="">كل المدارس المسموح بها</option>
                <?php foreach ($cashboxSchools as $school): ?>
                    <option value="<?= e((string) $school['id']) ?>" <?= (string) ($_GET['school_id'] ?? '') === (string) $school['id'] ? 'selected' : '' ?>><?= e($school['name']) ?></option>
                <?php endforeach; ?>
            </select>
            <?php if ($canViewAllCashboxes): ?>
                <select name="cashbox_id">
                    <option value="">كل الصناديق</option>
                    <?php foreach ($cashboxOptions as $cashboxOption): ?>
                        <option value="<?= e((string) $cashboxOption['id']) ?>" <?= $selectedCashboxId === (int) $cashboxOption['id'] ? 'selected' : '' ?>><?= e($cashboxOption['name'] . ' (@' . $cashboxOption['username'] . ')') ?></option>
                    <?php endforeach; ?>
                </select>
            <?php endif; ?>
            <select name="direction">
                <option value="">كل الحركات</option>
                <option value="in" <?= ($_GET['direction'] ?? '') === 'in' ? 'selected' : '' ?>>قبض</option>
                <option value="out" <?= ($_GET['direction'] ?? '') === 'out' ? 'selected' : '' ?>>صرف</option>
            </select>
            <?php if (!$canViewAllCashboxes): ?>
                <select name="cashbox_type">
                    <option value="">كل صناديقي</option>
                    <option value="cash" <?= ($_GET['cashbox_type'] ?? '') === 'cash' ? 'selected' : '' ?>>صندوق النقد</option>
                    <option value="pos" <?= ($_GET['cashbox_type'] ?? '') === 'pos' ? 'selected' : '' ?>>صندوق POS</option>
                </select>
            <?php endif; ?>
            <select name="voucher_type">
                <option value="">كل المستندات</option>
                <option value="student_payment" <?= ($_GET['voucher_type'] ?? '') === 'student_payment' ? 'selected' : '' ?>>مدفوعة طالب</option>
                <option value="receipt" <?= ($_GET['voucher_type'] ?? '') === 'receipt' ? 'selected' : '' ?>>سند قبض</option>
                <option value="payment" <?= ($_GET['voucher_type'] ?? '') === 'payment' ? 'selected' : '' ?>>سند صرف</option>
                <option value="journal" <?= ($_GET['voucher_type'] ?? '') === 'journal' ? 'selected' : '' ?>>سند قيد</option>
                <option value="adjustment" <?= ($_GET['voucher_type'] ?? '') === 'adjustment' ? 'selected' : '' ?>>سند تسوية</option>
            </select>
            <input type="date" name="date_from" value="<?= e($_GET['date_from'] ?? '') ?>">
            <input type="date" name="date_to" value="<?= e($_GET['date_to'] ?? '') ?>">
            <button class="btn btn-primary" type="submit">تطبيق</button>
            <a class="btn btn-info" target="_blank" rel="noopener" href="<?= e(url('modules/cashboxes/print_report.php?' . http_build_query(array_merge($printQuery, ['autoprint' => '1'])))) ?>">طباعة الكشف</a>
            <a class="btn btn-light" href="<?= url('modules/cashboxes/index.php') ?>">إعادة تعيين</a>
        </form>

        <div class="cashboxes-table-wrap">
            <table class="cashboxes-table" id="cashboxesTable">
                <thead>
                    <tr>
                        <th>التاريخ</th>
                        <th>نوع الحركة</th>
                        <th>الصندوق</th>
                        <th>الحساب المدين</th>
                        <th>الحساب الدائن</th>
                        <th>قبض</th>
                        <th>صرف</th>
                        <th>الرصيد بعد الحركة</th>
                        <th>المصدر</th>
                        <th>الطالب</th>
                        <th>البيان</th>
                        <th>الموظف</th>
                        <th>إجراءات</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($movements as $movement): ?>
                        <?php $sourceUrl = cashbox_source_url($movement); ?>
                        <tr>
                            <td><?= short_date($movement['movement_date']) ?></td>
                            <td><?= cashbox_direction_badge((string) $movement['direction']) ?></td>
                            <td><span class="cashbox-type-badge <?= e((string) $movement['cashbox_type']) ?>"><?= e(cashbox_type_label($movement['cashbox_type'] ?? 'cash')) ?></span></td>
                            <td class="cashbox-account"><?= e($movement['debit_accounts'] ?: '-') ?></td>
                            <td class="cashbox-account"><?= e($movement['credit_accounts'] ?: '-') ?></td>
                            <td class="cashbox-amount in"><?= (float) $movement['receipt_amount'] > 0 ? money_iqd($movement['receipt_amount']) : '—' ?></td>
                            <td class="cashbox-amount out"><?= (float) $movement['payment_amount'] > 0 ? money_iqd($movement['payment_amount']) : '—' ?></td>
                            <td class="cashbox-running-balance"><?= money_iqd($movement['balance_after']) ?></td>
                            <td><?= e(cashbox_source_text($movement)) ?></td>
                            <td><?= e(trim(($movement['student_code'] ? $movement['student_code'] . ' - ' : '') . ($movement['full_name'] ?? '')) ?: '-') ?></td>
                            <td class="cashbox-description"><?= e($movement['description'] ?: '-') ?></td>
                            <td><?= e($movement['created_by_name'] ?? '-') ?></td>
                            <td>
                                <?php if ($sourceUrl): ?>
                                    <a class="btn btn-light btn-sm" href="<?= e($sourceUrl) ?>">عرض المصدر</a>
                                <?php else: ?>
                                    <span class="muted">-</span>
                                <?php endif; ?>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                    <?php if (!$movements): ?>
                        <tr><td colspan="13"><div class="empty-state">لا توجد حركات صندوق مطابقة.</div></td></tr>
                    <?php endif; ?>
                </tbody>
            </table>
        </div>
        <?php if ($cashboxTotalPages > 1): ?>
            <?php
            $cashboxPageQuery = $_GET;
            unset($cashboxPageQuery['page']);
            $cashboxPageStart = max(1, $cashboxCurrentPage - 2);
            $cashboxPageEnd = min($cashboxTotalPages, $cashboxCurrentPage + 2);
            $cashboxPageNumbers = array_values(array_unique(array_filter([
                1,
                ...range($cashboxPageStart, $cashboxPageEnd),
                $cashboxTotalPages,
            ], static fn(int $pageNumber): bool => $pageNumber >= 1 && $pageNumber <= $cashboxTotalPages)));
            sort($cashboxPageNumbers);
            ?>
            <nav class="attendance-report-pagination" aria-label="صفحات حركات الصندوق">
                <?php $previousCashboxPage = 0; ?>
                <?php foreach ($cashboxPageNumbers as $pageNumber): ?>
                    <?php if ($previousCashboxPage > 0 && $pageNumber > $previousCashboxPage + 1): ?><span class="pagination-gap">…</span><?php endif; ?>
                    <a class="<?= $pageNumber === $cashboxCurrentPage ? 'active' : '' ?>" href="<?= e(url('modules/cashboxes/index.php?' . http_build_query(array_merge($cashboxPageQuery, ['page' => $pageNumber])))) ?>"><?= e((string) $pageNumber) ?></a>
                    <?php $previousCashboxPage = $pageNumber; ?>
                <?php endforeach; ?>
            </nav>
        <?php endif; ?>
    </div>
</section>

<?php include BASE_PATH . '/includes/footer.php'; ?>
