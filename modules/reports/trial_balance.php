<?php
require_once __DIR__ . '/../../core/bootstrap.php';
require_login();
require_system_administrator();
require_any_permission(['reports.movements', 'reports.finance', 'accounts.manage']);

$pageTitle = 'ميزان المراجعة';
$activePage = 'reports';
$breadcrumb = ['التقارير', 'ميزان المراجعة'];

if (!$pdo instanceof PDO) {
    include BASE_PATH . '/includes/header.php';
    include BASE_PATH . '/includes/footer.php';
    exit;
}

function trial_balance_split(float $naturalBalance, string $normalBalance): array
{
    if (abs($naturalBalance) < 0.001) {
        return ['debit' => 0.0, 'credit' => 0.0];
    }

    $isNormalSide = $naturalBalance > 0;
    $isDebit = ($normalBalance === 'debit' && $isNormalSide)
        || ($normalBalance === 'credit' && !$isNormalSide);

    return [
        'debit' => $isDebit ? abs($naturalBalance) : 0.0,
        'credit' => $isDebit ? 0.0 : abs($naturalBalance),
    ];
}

function trial_balance_is_balanced(float $debit, float $credit): bool
{
    return abs($debit - $credit) < 0.01;
}

$defaultFrom = (string) fetch_value(
    $pdo,
    "SELECT setting_value FROM system_settings WHERE setting_key = 'financial_year_start_date' AND deleted_at IS NULL LIMIT 1",
    [],
    ''
);
$defaultTo = (string) fetch_value(
    $pdo,
    "SELECT setting_value FROM system_settings WHERE setting_key = 'financial_year_end_date' AND deleted_at IS NULL LIMIT 1",
    [],
    ''
);
$dateFrom = clean_string($_GET['date_from'] ?? $defaultFrom);
$dateTo = clean_string($_GET['date_to'] ?? $defaultTo);
$dateFrom = preg_match('/^\d{4}-\d{2}-\d{2}$/', $dateFrom) ? $dateFrom : '';
$dateTo = preg_match('/^\d{4}-\d{2}-\d{2}$/', $dateTo) ? $dateTo : '';
if ($dateFrom !== '' && $dateTo !== '' && $dateFrom > $dateTo) {
    [$dateFrom, $dateTo] = [$dateTo, $dateFrom];
}

$accountTypeId = (int) ($_GET['account_type_id'] ?? 0);
$includeZero = !empty($_GET['include_zero']);
$accountTypes = fetch_all(
    $pdo,
    "SELECT id, name FROM account_types WHERE deleted_at IS NULL ORDER BY id"
);
$validTypeIds = array_map('intval', array_column($accountTypes, 'id'));
if ($accountTypeId > 0 && !in_array($accountTypeId, $validTypeIds, true)) {
    $accountTypeId = 0;
}

$params = [];
$openingSelect = '0 AS opening_debit, 0 AS opening_credit';
$openingJoin = '';
if ($dateFrom !== '') {
    $openingSelect = 'COALESCE(opening.total_debit, 0) AS opening_debit, COALESCE(opening.total_credit, 0) AS opening_credit';
    $openingJoin = "LEFT JOIN (
        SELECT account_id, SUM(debit) AS total_debit, SUM(credit) AS total_credit
        FROM financial_movements
        WHERE deleted_at IS NULL AND movement_date < ?
        GROUP BY account_id
    ) AS opening ON opening.account_id = accounts.id";
    $params[] = $dateFrom;
}

$periodConditions = ['deleted_at IS NULL'];
$periodParams = [];
if ($dateFrom !== '') {
    $periodConditions[] = 'movement_date >= ?';
    $periodParams[] = $dateFrom;
}
if ($dateTo !== '') {
    $periodConditions[] = 'movement_date <= ?';
    $periodParams[] = $dateTo;
}
$periodJoin = "LEFT JOIN (
    SELECT account_id, SUM(debit) AS total_debit, SUM(credit) AS total_credit, COUNT(*) AS movement_count
    FROM financial_movements
    WHERE " . implode(' AND ', $periodConditions) . "
    GROUP BY account_id
) AS period ON period.account_id = accounts.id";
array_push($params, ...$periodParams);

$where = ['accounts.deleted_at IS NULL'];
if ($accountTypeId > 0) {
    $where[] = 'accounts.account_type_id = ?';
    $params[] = $accountTypeId;
}

$rawRows = fetch_all(
    $pdo,
    "SELECT accounts.id, accounts.code, accounts.name, accounts.status,
            account_types.name AS type_name, account_types.normal_balance,
            {$openingSelect},
            COALESCE(period.total_debit, 0) AS period_debit,
            COALESCE(period.total_credit, 0) AS period_credit,
            COALESCE(period.movement_count, 0) AS movement_count
     FROM accounts
     INNER JOIN account_types ON account_types.id = accounts.account_type_id
     {$openingJoin}
     {$periodJoin}
     WHERE " . implode(' AND ', $where) . "
     ORDER BY accounts.code, accounts.name",
    $params
);

$trialRows = [];
$totals = [
    'opening_debit' => 0.0,
    'opening_credit' => 0.0,
    'period_debit' => 0.0,
    'period_credit' => 0.0,
    'closing_debit' => 0.0,
    'closing_credit' => 0.0,
];
foreach ($rawRows as $row) {
    $normalBalance = (string) $row['normal_balance'];
    $openingNatural = $normalBalance === 'credit'
        ? (float) $row['opening_credit'] - (float) $row['opening_debit']
        : (float) $row['opening_debit'] - (float) $row['opening_credit'];
    $closingNatural = $openingNatural + ($normalBalance === 'credit'
        ? (float) $row['period_credit'] - (float) $row['period_debit']
        : (float) $row['period_debit'] - (float) $row['period_credit']);
    $opening = trial_balance_split($openingNatural, $normalBalance);
    $closing = trial_balance_split($closingNatural, $normalBalance);
    $row['opening_debit_balance'] = $opening['debit'];
    $row['opening_credit_balance'] = $opening['credit'];
    $row['closing_debit_balance'] = $closing['debit'];
    $row['closing_credit_balance'] = $closing['credit'];

    $hasValue = array_sum([
        $opening['debit'], $opening['credit'], (float) $row['period_debit'],
        (float) $row['period_credit'], $closing['debit'], $closing['credit'],
    ]) > 0.001;
    if (!$includeZero && !$hasValue) {
        continue;
    }

    $totals['opening_debit'] += $opening['debit'];
    $totals['opening_credit'] += $opening['credit'];
    $totals['period_debit'] += (float) $row['period_debit'];
    $totals['period_credit'] += (float) $row['period_credit'];
    $totals['closing_debit'] += $closing['debit'];
    $totals['closing_credit'] += $closing['credit'];
    $trialRows[] = $row;
}

$openingDifference = abs($totals['opening_debit'] - $totals['opening_credit']);
$periodDifference = abs($totals['period_debit'] - $totals['period_credit']);
$closingDifference = abs($totals['closing_debit'] - $totals['closing_credit']);
$isPartialView = $accountTypeId > 0;
$periodLabel = ($dateFrom !== '' || $dateTo !== '')
    ? (($dateFrom !== '' ? short_date($dateFrom) : 'البداية') . ' - ' . ($dateTo !== '' ? short_date($dateTo) : 'اليوم'))
    : 'كل الحركات';
$typeLabel = $accountTypeId > 0
    ? (string) fetch_value($pdo, 'SELECT name FROM account_types WHERE id = ?', [$accountTypeId], 'نوع محدد')
    : 'كل أنواع الحسابات';

if (($_GET['export'] ?? '') === 'excel') {
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename=trial-balance-' . date('Ymd-His') . '.csv');
    $out = fopen('php://output', 'w');
    fprintf($out, chr(0xEF) . chr(0xBB) . chr(0xBF));
    fputcsv($out, [school_system_name($pdo), 'ميزان المراجعة', $periodLabel]);
    fputcsv($out, ['رمز الحساب', 'اسم الحساب', 'نوع الحساب', 'أول المدة مدين', 'أول المدة دائن', 'حركة الفترة مدين', 'حركة الفترة دائن', 'آخر المدة مدين', 'آخر المدة دائن']);
    foreach ($trialRows as $row) {
        fputcsv($out, [$row['code'], $row['name'], $row['type_name'], $row['opening_debit_balance'], $row['opening_credit_balance'], $row['period_debit'], $row['period_credit'], $row['closing_debit_balance'], $row['closing_credit_balance']]);
    }
    fputcsv($out, ['الإجمالي', '', '', $totals['opening_debit'], $totals['opening_credit'], $totals['period_debit'], $totals['period_credit'], $totals['closing_debit'], $totals['closing_credit']]);
    exit;
}

include BASE_PATH . '/includes/header.php';
?>
<section class="card no-print trial-balance-filter-card">
    <form class="trial-balance-filter" method="get">
        <label><span>من تاريخ</span><input type="date" name="date_from" value="<?= e($dateFrom) ?>"></label>
        <label><span>إلى تاريخ</span><input type="date" name="date_to" value="<?= e($dateTo) ?>"></label>
        <label><span>نوع الحساب</span><select name="account_type_id"><option value="">كل أنواع الحسابات</option><?php foreach ($accountTypes as $type): ?><option value="<?= e((string) $type['id']) ?>" <?= $accountTypeId === (int) $type['id'] ? 'selected' : '' ?>><?= e($type['name']) ?></option><?php endforeach; ?></select></label>
        <label class="trial-balance-check"><input type="checkbox" name="include_zero" value="1" <?= $includeZero ? 'checked' : '' ?>><span>إظهار الحسابات الصفرية</span></label>
        <button class="btn btn-primary" type="submit">استعلام</button>
        <a class="btn btn-light" href="<?= url('modules/reports/trial_balance.php?' . http_build_query(array_merge($_GET, ['export' => 'excel']))) ?>">تصدير Excel</a>
        <button class="btn btn-light" type="button" onclick="return zuhurPrint()">طباعة</button>
    </form>
</section>

<section class="trial-balance-status no-print">
    <article class="<?= !$isPartialView && trial_balance_is_balanced($totals['opening_debit'], $totals['opening_credit']) ? 'is-balanced' : ($isPartialView ? 'is-partial' : 'is-unbalanced') ?>"><span>أرصدة أول المدة</span><strong><?= $isPartialView ? 'عرض جزئي' : (trial_balance_is_balanced($totals['opening_debit'], $totals['opening_credit']) ? 'متوازن' : 'غير متوازن') ?></strong><small>الفرق: <?= money_iqd($openingDifference) ?></small></article>
    <article class="<?= !$isPartialView && trial_balance_is_balanced($totals['period_debit'], $totals['period_credit']) ? 'is-balanced' : ($isPartialView ? 'is-partial' : 'is-unbalanced') ?>"><span>حركة الفترة</span><strong><?= $isPartialView ? 'عرض جزئي' : (trial_balance_is_balanced($totals['period_debit'], $totals['period_credit']) ? 'متوازن' : 'غير متوازن') ?></strong><small>الفرق: <?= money_iqd($periodDifference) ?></small></article>
    <article class="<?= !$isPartialView && trial_balance_is_balanced($totals['closing_debit'], $totals['closing_credit']) ? 'is-balanced' : ($isPartialView ? 'is-partial' : 'is-unbalanced') ?>"><span>أرصدة آخر المدة</span><strong><?= $isPartialView ? 'عرض جزئي' : (trial_balance_is_balanced($totals['closing_debit'], $totals['closing_credit']) ? 'متوازن' : 'غير متوازن') ?></strong><small>الفرق: <?= money_iqd($closingDifference) ?></small></article>
</section>

<section class="card no-print trial-balance-results">
    <div class="card-header"><div><h2>ميزان المراجعة بالأرصدة والمجاميع</h2><p class="muted"><?= e($periodLabel) ?> · <?= e($typeLabel) ?></p></div><span class="badge badge-info"><?= e((string) count($trialRows)) ?> حساب</span></div>
    <div class="table-responsive">
        <table class="table compact trial-balance-table" id="trialBalanceTable">
            <thead>
                <tr><th rowspan="2">ت</th><th rowspan="2">رمز الحساب</th><th rowspan="2">اسم الحساب</th><th rowspan="2">نوع الحساب</th><th colspan="2">أرصدة أول المدة</th><th colspan="2">حركة الفترة</th><th colspan="2">أرصدة آخر المدة</th></tr>
                <tr><th>مدين</th><th>دائن</th><th>مدين</th><th>دائن</th><th>مدين</th><th>دائن</th></tr>
            </thead>
            <tbody>
            <?php foreach ($trialRows as $index => $row): ?><tr><td><?= e((string) ($index + 1)) ?></td><td><strong><?= e($row['code']) ?></strong></td><td><?= e($row['name']) ?></td><td><?= e($row['type_name']) ?></td><td><?= (float) $row['opening_debit_balance'] > 0 ? money_iqd($row['opening_debit_balance']) : '-' ?></td><td><?= (float) $row['opening_credit_balance'] > 0 ? money_iqd($row['opening_credit_balance']) : '-' ?></td><td><?= (float) $row['period_debit'] > 0 ? money_iqd($row['period_debit']) : '-' ?></td><td><?= (float) $row['period_credit'] > 0 ? money_iqd($row['period_credit']) : '-' ?></td><td><?= (float) $row['closing_debit_balance'] > 0 ? money_iqd($row['closing_debit_balance']) : '-' ?></td><td><?= (float) $row['closing_credit_balance'] > 0 ? money_iqd($row['closing_credit_balance']) : '-' ?></td></tr><?php endforeach; ?>
            <?php if (!$trialRows): ?><tr><td colspan="10"><div class="empty-state">لا توجد حسابات بحركات أو أرصدة ضمن الفترة المحددة.</div></td></tr><?php endif; ?>
            </tbody>
            <tfoot><tr><td colspan="4">الإجمالي</td><td><?= money_iqd($totals['opening_debit']) ?></td><td><?= money_iqd($totals['opening_credit']) ?></td><td><?= money_iqd($totals['period_debit']) ?></td><td><?= money_iqd($totals['period_credit']) ?></td><td><?= money_iqd($totals['closing_debit']) ?></td><td><?= money_iqd($totals['closing_credit']) ?></td></tr></tfoot>
        </table>
    </div>
</section>

<main class="print-page report-print-page print-only">
    <article class="print-document report-print-document">
        <header class="print-header">
            <div class="school-identity"><img src="<?= e(print_logo_data_uri($pdo)) ?>" width="64" height="64" alt="شعار <?= e(school_system_name($pdo)) ?>"><div><h1><?= e(school_system_name($pdo)) ?></h1><p>الإدارة المالية</p><div class="print-school-address"><?= e(school_print_address($pdo)) ?></div></div></div>
            <div class="print-doc-badge">ميزان المراجعة</div>
            <table class="print-meta-box"><tbody><tr><td><span>الفترة</span><strong><?= e($periodLabel) ?></strong></td><td><span>نوع الحساب</span><strong><?= e($typeLabel) ?></strong></td><td><span>تاريخ الطباعة</span><strong><?= short_datetime(date('Y-m-d H:i:s')) ?></strong></td></tr></tbody></table>
        </header>
        <table class="print-table report-print-table trial-balance-print-table"><thead><tr><th rowspan="2">الرمز</th><th rowspan="2">اسم الحساب</th><th colspan="2">أول المدة</th><th colspan="2">حركة الفترة</th><th colspan="2">آخر المدة</th></tr><tr><th>مدين</th><th>دائن</th><th>مدين</th><th>دائن</th><th>مدين</th><th>دائن</th></tr></thead><tbody>
        <?php foreach ($trialRows as $row): ?><tr><td><?= e($row['code']) ?></td><td><?= e($row['name']) ?></td><td><?= money_iqd($row['opening_debit_balance']) ?></td><td><?= money_iqd($row['opening_credit_balance']) ?></td><td><?= money_iqd($row['period_debit']) ?></td><td><?= money_iqd($row['period_credit']) ?></td><td><?= money_iqd($row['closing_debit_balance']) ?></td><td><?= money_iqd($row['closing_credit_balance']) ?></td></tr><?php endforeach; ?>
        <?php if (!$trialRows): ?><tr><td colspan="8">لا توجد حسابات ضمن الفترة المحددة.</td></tr><?php endif; ?></tbody><tfoot><tr><td colspan="2">الإجمالي</td><td><?= money_iqd($totals['opening_debit']) ?></td><td><?= money_iqd($totals['opening_credit']) ?></td><td><?= money_iqd($totals['period_debit']) ?></td><td><?= money_iqd($totals['period_credit']) ?></td><td><?= money_iqd($totals['closing_debit']) ?></td><td><?= money_iqd($totals['closing_credit']) ?></td></tr></tfoot></table>
        <div class="print-note"><strong>نتيجة المراجعة:</strong> <?= $isPartialView ? 'النتائج مفلترة حسب نوع حساب، لذلك لا تمثل ميزاناً كاملاً.' : (trial_balance_is_balanced($totals['closing_debit'], $totals['closing_credit']) ? 'إجمالي الأرصدة الختامية متوازن.' : 'يوجد فرق في الأرصدة الختامية مقداره ' . money_iqd($closingDifference) . '.') ?></div>
        <table class="signature-grid"><tbody><tr><td class="signature-box">المحاسب</td><td class="signature-box">مدير الحسابات</td><td class="signature-box">ختم المدرسة</td></tr></tbody></table>
    </article>
</main>
<?php include BASE_PATH . '/includes/footer.php'; ?>
