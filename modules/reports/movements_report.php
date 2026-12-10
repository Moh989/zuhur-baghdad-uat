<?php
require_once __DIR__ . '/../../core/bootstrap.php';
require_login();
require_system_administrator();
require_any_permission(['reports.movements', 'reports.finance']);

$pageTitle = 'كشف الحركات المالية';
$activePage = 'reports';
$breadcrumb = ['التقارير', 'كشف الحركات المالية'];

if (!$pdo instanceof PDO) {
    include BASE_PATH . '/includes/header.php';
    include BASE_PATH . '/includes/footer.php';
    exit;
}

$conditions = ["financial_movements.deleted_at IS NULL"];
$params = [];
$movementsReportUser = current_user($pdo);
$visibleMovementSchoolIds = cashbox_visible_school_ids($pdo, $movementsReportUser);
if ($visibleMovementSchoolIds !== null) {
    if ($visibleMovementSchoolIds) {
        $movementSchoolPlaceholders = implode(',', array_fill(0, count($visibleMovementSchoolIds), '?'));
        $conditions[] = "((financial_movements.student_id IS NOT NULL AND students.school_id IN ({$movementSchoolPlaceholders}))
                         OR (financial_movements.student_id IS NULL AND financial_movements.created_by = ?))";
        $params = array_merge($params, $visibleMovementSchoolIds, [(int) ($movementsReportUser['id'] ?? 0)]);
    } else {
        $conditions[] = "financial_movements.created_by = ? AND financial_movements.student_id IS NULL";
        $params[] = (int) ($movementsReportUser['id'] ?? 0);
    }
}
$dateFrom = clean_string($_GET['date_from'] ?? '');
$dateTo = clean_string($_GET['date_to'] ?? '');
if ($dateFrom !== '' && $dateTo !== '' && $dateFrom > $dateTo) {
    [$dateFrom, $dateTo] = [$dateTo, $dateFrom];
}
if ($dateFrom !== '') { $conditions[] = "DATE(financial_movements.movement_date) >= ?"; $params[] = $dateFrom; }
if ($dateTo !== '') { $conditions[] = "DATE(financial_movements.movement_date) <= ?"; $params[] = $dateTo; }
if (!empty($_GET['type'])) { $conditions[] = "financial_movements.type = ?"; $params[] = $_GET['type']; }

$reportRows = fetch_all(
    $pdo,
    "SELECT financial_movements.*, accounts.code AS account_code, accounts.name AS account_name,
            students.full_name AS student_name, users.name AS creator,
            (
                SELECT GROUP_CONCAT(DISTINCT CONCAT(counter_accounts.code, ' - ', counter_accounts.name)
                                    ORDER BY counter_accounts.code SEPARATOR '، ')
                FROM voucher_entries AS counter_entries
                INNER JOIN accounts AS counter_accounts ON counter_accounts.id = counter_entries.account_id
                WHERE counter_entries.voucher_id = COALESCE(movement_vouchers.id, movement_payments.voucher_id)
                  AND counter_entries.account_id <> financial_movements.account_id
                  AND counter_entries.deleted_at IS NULL
                  AND counter_accounts.deleted_at IS NULL
            ) AS counterpart_account
     FROM financial_movements
     LEFT JOIN accounts ON accounts.id = financial_movements.account_id
     LEFT JOIN students ON students.id = financial_movements.student_id
     LEFT JOIN users ON users.id = financial_movements.created_by
     LEFT JOIN vouchers AS movement_vouchers
        ON financial_movements.reference_type IN ('vouchers', 'voucher')
       AND movement_vouchers.id = financial_movements.reference_id
     LEFT JOIN payments AS movement_payments
        ON financial_movements.reference_type = 'payments'
       AND movement_payments.id = financial_movements.reference_id
     WHERE " . implode(' AND ', $conditions) . "
     ORDER BY financial_movements.movement_date DESC, financial_movements.id DESC",
    $params
);
$totalDebit = array_sum(array_map(static fn(array $row): float => (float) $row['debit'], $reportRows));
$totalCredit = array_sum(array_map(static fn(array $row): float => (float) $row['credit'], $reportRows));
$periodLabel = ($dateFrom !== '' || $dateTo !== '')
    ? (($dateFrom !== '' ? short_date($dateFrom) : 'البداية') . ' - ' . ($dateTo !== '' ? short_date($dateTo) : 'اليوم'))
    : 'كل الفترات';
$movementLabel = !empty($_GET['type']) ? movement_type_label((string) $_GET['type']) : 'كل الحركات';
if (($_GET['export'] ?? '') === 'csv') {
    require_permission('export');
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename=financial-movements.csv');
    $out = fopen('php://output', 'w');
    fprintf($out, chr(0xEF) . chr(0xBB) . chr(0xBF));
    fputcsv($out, ['التاريخ', 'النوع', 'رقم الحساب', 'الحساب', 'الحساب المقابل', 'الطالب', 'مدين', 'دائن', 'الوصف']);
    foreach ($reportRows as $row) {
        fputcsv($out, [$row['movement_date'], movement_type_label($row['type']), $row['account_code'] ?? '', $row['account_name'], $row['counterpart_account'] ?? '', $row['student_name'], $row['debit'], $row['credit'], $row['description']]);
    }
    exit;
}

include BASE_PATH . '/includes/header.php';
?>
<section class="card no-print">
    <form class="toolbar" method="get"><div class="toolbar-filters">
        <input type="date" name="date_from" value="<?= e($dateFrom) ?>"><input type="date" name="date_to" value="<?= e($dateTo) ?>">
        <select name="type"><option value="">كل الحركات</option><?php foreach (['receipt' => 'قبض', 'payment' => 'صرف', 'journal' => 'قيد', 'adjustment' => 'تسوية', 'student_payment' => 'مدفوعة طالب', 'discount' => 'خصم', 'exemption' => 'إعفاء'] as $movementType => $movementName): ?><option value="<?= e($movementType) ?>" <?= ($_GET['type'] ?? '') === $movementType ? 'selected' : '' ?>><?= e($movementName) ?></option><?php endforeach; ?></select>
        <button class="btn btn-info" type="submit">عرض</button><?php if (can('export')): ?><a class="btn btn-light" href="<?= url('modules/reports/movements_report.php?' . http_build_query(array_merge($_GET, ['export' => 'csv']))) ?>">تصدير CSV</a><?php endif; ?><?php if (can_any(['print', 'reports.finance'])): ?><button class="btn btn-primary" type="button" onclick="return zuhurPrint()">طباعة</button><?php endif; ?>
    </div></form>
</section>
<section class="card no-print"><div class="table-responsive"><table class="table" id="movementsTable" data-table data-page-size="14">
    <thead><tr><th>التاريخ</th><th>نوع الحركة</th><th>رقم الحساب</th><th>الحساب</th><th>الحساب المقابل</th><th>الطالب</th><th>مدين</th><th>دائن</th><th>الوصف</th><th>الموظف</th></tr></thead>
    <tbody><?php foreach ($reportRows as $row): ?><tr><td><?= short_date($row['movement_date']) ?></td><td><?= e(movement_type_label($row['type'])) ?></td><td><?= e($row['account_code'] ?? '-') ?></td><td><?= e($row['account_name'] ?? '-') ?></td><td><?= e($row['counterpart_account'] ?? '-') ?></td><td><?= e($row['student_name'] ?? '-') ?></td><td><?= money_iqd($row['debit']) ?></td><td><?= money_iqd($row['credit']) ?></td><td><?= e($row['description']) ?></td><td><?= e($row['creator'] ?? '-') ?></td></tr><?php endforeach; ?><?php if (!$reportRows): ?><tr><td colspan="10"><div class="empty-state">لا توجد حركات مالية مطابقة.</div></td></tr><?php endif; ?></tbody>
</table></div><div class="pagination" data-table-pagination="movementsTable"></div></section>
<?php if (can_any(['print', 'reports.finance'])): ?>
<main class="print-page report-print-page print-only">
    <article class="print-document report-print-document">
        <header class="print-header">
            <div class="school-identity"><img src="<?= e(print_logo_data_uri($pdo)) ?>" width="64" height="64" alt="شعار <?= e(school_system_name($pdo)) ?>"><div><h1><?= e(school_system_name($pdo)) ?></h1><p>الإدارة المالية</p><div class="print-school-address"><?= e(school_print_address($pdo)) ?></div></div></div>
            <div class="print-doc-badge">كشف الحركات المالية</div>
            <table class="print-meta-box"><tbody><tr><td><span>تاريخ الطباعة</span><strong><?= date('Y/m/d') ?></strong></td><td><span>الفترة</span><strong><?= e($periodLabel) ?></strong></td><td><span>نوع الحركة</span><strong><?= e($movementLabel) ?></strong></td></tr></tbody></table>
        </header>
        <table class="print-mini-totals"><tbody><tr><td><span>عدد الحركات</span><strong><?= e((string) count($reportRows)) ?></strong></td><td><span>إجمالي المدين</span><strong><?= money_iqd($totalDebit) ?></strong></td><td><span>إجمالي الدائن</span><strong><?= money_iqd($totalCredit) ?></strong></td></tr></tbody></table>
        <h2 class="print-section-title">تفاصيل الحركات المالية</h2>
        <table class="print-table report-print-table"><thead><tr><th>التاريخ</th><th>النوع</th><th>رقم الحساب</th><th>الحساب</th><th>الحساب المقابل</th><th>الطالب</th><th>مدين</th><th>دائن</th><th>البيان</th><th>الموظف</th></tr></thead><tbody>
        <?php foreach ($reportRows as $row): ?><tr><td><?= short_date($row['movement_date']) ?></td><td><?= e(movement_type_label($row['type'])) ?></td><td><?= e($row['account_code'] ?? '-') ?></td><td><?= e($row['account_name'] ?? '-') ?></td><td><?= e($row['counterpart_account'] ?? '-') ?></td><td><?= e($row['student_name'] ?? '-') ?></td><td><?= money_iqd($row['debit']) ?></td><td><?= money_iqd($row['credit']) ?></td><td><?= e($row['description']) ?></td><td><?= e($row['creator'] ?? '-') ?></td></tr><?php endforeach; ?>
        <?php if (!$reportRows): ?><tr><td colspan="10">لا توجد حركات مالية مطابقة للفلترة.</td></tr><?php endif; ?></tbody><tfoot><tr><td colspan="6">الإجمالي</td><td><?= money_iqd($totalDebit) ?></td><td><?= money_iqd($totalCredit) ?></td><td colspan="2"></td></tr></tfoot></table>
        <table class="signature-grid"><tbody><tr><td class="signature-box">الموظف</td><td class="signature-box">المحاسب</td><td class="signature-box">ختم المدرسة</td></tr></tbody></table>
    </article>
</main>
<?php endif; ?>
<?php include BASE_PATH . '/includes/footer.php'; ?>
