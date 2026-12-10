<?php
require_once __DIR__ . '/../../core/bootstrap.php';
require_login();
require_any_permission(['cashboxes.view', 'cashboxes.manage', 'accounts.manage']);

if (!$pdo instanceof PDO) {
    redirect('modules/cashboxes/index.php');
}

function cashbox_print_source(array $movement): string
{
    if (($movement['source_type'] ?? '') === 'payment') {
        return 'مدفوعة طالب ' . ($movement['payment_code'] ?: ('#' . $movement['payment_id']));
    }
    if (($movement['source_type'] ?? '') === 'voucher') {
        return cashbox_print_voucher_type_label($movement['voucher_type'] ?? '') . ' ' . ($movement['voucher_number'] ?: ('#' . $movement['voucher_id']));
    }
    if (($movement['source_type'] ?? '') === 'reservation_cancellation') {
        return 'إلغاء حجز مقعد' . (!empty($movement['voucher_number']) ? ' - ' . $movement['voucher_number'] : '');
    }
    if (($movement['source_type'] ?? '') === 'cashbox_transfer') {
        return 'تحويل بين صناديق المستخدمين' . (!empty($movement['voucher_number']) ? ' - ' . $movement['voucher_number'] : '');
    }

    return (string) ($movement['source_type'] ?? '-');
}

function cashbox_print_voucher_type_label(?string $type): string
{
    return [
        'receipt' => 'سند قبض',
        'payment' => 'سند صرف',
        'journal' => 'سند قيد',
        'adjustment' => 'سند تسوية',
    ][$type ?? ''] ?? 'مدفوعة طالب';
}

$currentCashboxUser = current_user($pdo);
$summary = cashbox_statement_summary($pdo, $_GET, $currentCashboxUser);
$movements = cashbox_statement_rows($pdo, $_GET, $currentCashboxUser, 5000);
$totalIn = (float) $summary['total_in'];
$totalOut = (float) $summary['total_out'];

$selectedUserLabel = 'كل الحركات';
if (cashbox_main_accountant_can_view_all($currentCashboxUser) && !empty($_GET['created_by_user_id'])) {
    $selectedUserLabel = (string) fetch_value($pdo, 'SELECT name FROM users WHERE id = ? AND deleted_at IS NULL', [(int) $_GET['created_by_user_id']], $selectedUserLabel);
}
$periodLabel = (!empty($_GET['date_from']) || !empty($_GET['date_to']))
    ? ((!empty($_GET['date_from']) ? short_date((string) $_GET['date_from']) : 'البداية') . ' - ' . (!empty($_GET['date_to']) ? short_date((string) $_GET['date_to']) : 'اليوم'))
    : 'كل الفترات';
$cashboxLabel = !empty($_GET['cashbox_type']) ? cashbox_type_label((string) $_GET['cashbox_type']) : 'كل الصناديق';
$voucherTypeLabel = !empty($_GET['voucher_type'])
    ? cashbox_print_voucher_type_label((string) $_GET['voucher_type'])
    : 'كل المستندات';
$cashboxBackQuery = $_GET;
unset($cashboxBackQuery['autoprint'], $cashboxBackQuery['pdf'], $cashboxBackQuery['token']);
$cashboxBackPath = 'modules/cashboxes/index.php' . ($cashboxBackQuery ? '?' . http_build_query($cashboxBackQuery) : '');
$isAuthPage = true;
$pageTitle = 'طباعة كشف الصناديق';
include BASE_PATH . '/includes/header.php';
?>
<main class="print-page report-print-page">
    <article class="print-document report-print-document">
        <header class="print-header">
            <div class="school-identity">
                <img src="<?= e(print_logo_data_uri($pdo)) ?>" width="64" height="64" alt="شعار <?= e(school_system_name($pdo)) ?>">
                <div><h1><?= e(school_system_name($pdo)) ?></h1><p>الإدارة المالية</p><div class="print-school-address"><?= e(school_print_address($pdo)) ?></div></div>
            </div>
            <div class="print-doc-badge">كشف الصناديق</div>
            <table class="print-meta-box"><tbody><tr><td><span>تاريخ الطباعة</span><strong><?= date('Y/m/d') ?></strong></td><td><span>الفترة</span><strong><?= e($periodLabel) ?></strong></td><td><span>عدد الحركات</span><strong><?= e((string) count($movements)) ?></strong></td></tr></tbody></table>
        </header>

        <h2 class="print-section-title">الفلاتر المعتمدة</h2>
        <table class="print-info-grid"><tbody><tr><td class="print-field"><span>الموظف</span><strong><?= e($selectedUserLabel) ?></strong></td><td class="print-field"><span>الصندوق</span><strong><?= e($cashboxLabel) ?></strong></td></tr><tr><td class="print-field full" colspan="2"><span>نوع المستند</span><strong><?= e($voucherTypeLabel) ?></strong></td></tr></tbody></table>

        <table class="print-mini-totals"><tbody><tr><td><span>الرصيد الافتتاحي</span><strong><?= money_iqd($summary['opening_balance']) ?></strong></td><td><span>إجمالي القبض</span><strong><?= money_iqd($totalIn) ?></strong></td><td><span>إجمالي الصرف</span><strong><?= money_iqd($totalOut) ?></strong></td><td><span>الرصيد الختامي</span><strong><?= money_iqd($summary['closing_balance']) ?></strong></td></tr></tbody></table>
        <table class="print-mini-totals"><tbody><tr><td><span>افتتاحي النقد</span><strong><?= money_iqd($summary['cash_opening']) ?></strong></td><td><span>رصيد النقد</span><strong><?= money_iqd($summary['cash_balance']) ?></strong></td><td><span>رصيد POS</span><strong><?= money_iqd($summary['pos_balance']) ?></strong></td><td><span>صافي الفترة</span><strong><?= money_iqd($totalIn - $totalOut) ?></strong></td></tr></tbody></table>

        <h2 class="print-section-title">حركات الصندوق</h2>
        <table class="print-table report-print-table cashbox-report-print-table">
            <thead><tr><th>التاريخ</th><th>الصندوق</th><th>الحساب المدين</th><th>الحساب الدائن</th><th>قبض</th><th>صرف</th><th>الرصيد</th><th>المصدر</th><th>الطالب</th><th>الموظف</th></tr></thead>
            <tbody>
            <?php foreach ($movements as $movement): ?>
                <tr>
                    <td><?= short_date($movement['movement_date']) ?></td>
                    <td><?= e(cashbox_type_label($movement['cashbox_type'] ?? 'cash')) ?></td>
                    <td><?= e($movement['debit_accounts'] ?: '-') ?></td>
                    <td><?= e($movement['credit_accounts'] ?: '-') ?></td>
                    <td><?= (float) $movement['receipt_amount'] > 0 ? money_iqd($movement['receipt_amount']) : '-' ?></td>
                    <td><?= (float) $movement['payment_amount'] > 0 ? money_iqd($movement['payment_amount']) : '-' ?></td>
                    <td><strong><?= money_iqd($movement['balance_after']) ?></strong></td>
                    <td><?= e(cashbox_print_source($movement)) ?></td>
                    <td><?= e(trim(($movement['student_code'] ? $movement['student_code'] . ' - ' : '') . ($movement['full_name'] ?? '')) ?: '-') ?></td>
                    <td><?= e($movement['created_by_name'] ?? '-') ?></td>
                </tr>
            <?php endforeach; ?>
            <?php if (!$movements): ?><tr><td colspan="10">لا توجد حركات ضمن الفلاتر المحددة.</td></tr><?php endif; ?>
            </tbody>
            <tfoot><tr><td colspan="4">الإجمالي</td><td><?= money_iqd($totalIn) ?></td><td><?= money_iqd($totalOut) ?></td><td><?= money_iqd($summary['closing_balance']) ?></td><td colspan="3">الرصيد الافتتاحي <?= money_iqd($summary['opening_balance']) ?></td></tr></tfoot>
        </table>

        <table class="signature-grid"><tbody><tr><td class="signature-box">الموظف</td><td class="signature-box">المحاسب</td><td class="signature-box">ختم المدرسة</td></tr></tbody></table>
        <div class="form-actions no-print"><a class="btn btn-light" href="<?= url($cashboxBackPath) ?>">رجوع</a><button class="btn btn-primary" type="button" onclick="return zuhurPrint()">طباعة</button></div>
    </article>
</main>
<?php if (($_GET['autoprint'] ?? '') === '1'): ?>
<script>window.addEventListener('load', () => window.setTimeout(() => window.zuhurAutoPrint?.(), 220), { once: true });</script>
<?php endif; ?>
<?php include BASE_PATH . '/includes/footer.php'; ?>
