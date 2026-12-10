<?php
declare(strict_types=1);

require_once __DIR__ . '/../../core/bootstrap.php';
require_login();
require_system_administrator();
require_permission('settings.manage');

$pageTitle = 'إقفال السنة المالية';
$activePage = 'system';
$breadcrumb = ['إدارة النظام', 'السنوات الدراسية', 'إقفال السنة المالية'];

if (!$pdo instanceof PDO) {
    include BASE_PATH . '/includes/header.php';
    include BASE_PATH . '/includes/footer.php';
    exit;
}

$currentYear = current_academic_year($pdo);
if (!$currentYear) {
    set_flash('danger', 'حدد السنة الدراسية الحالية قبل تنفيذ الإقفال.');
    redirect('modules/system/academic_years.php');
}
$runtimeDatabaseName = (string) fetch_value($pdo, 'SELECT DATABASE()', [], 'غير معروفة');
$configuredAcademicYearId = (int) fetch_value(
    $pdo,
    "SELECT setting_value
     FROM system_settings
     WHERE setting_key = 'current_academic_year_id' AND deleted_at IS NULL
     LIMIT 1",
    [],
    0
);
$currentYearSource = $configuredAcademicYearId === (int) $currentYear['id']
    ? 'system_settings.current_academic_year_id'
    : 'academic_years.is_current';

$defaults = financial_year_next_defaults($currentYear);
$form = [
    'next_name' => clean_string($_POST['next_name'] ?? $defaults['name']),
    'next_start_date' => clean_string($_POST['next_start_date'] ?? $defaults['start_date']),
    'next_end_date' => clean_string($_POST['next_end_date'] ?? $defaults['end_date']),
    'period_end' => clean_string($_POST['period_end'] ?? $defaults['period_end']),
    'notes' => clean_string($_POST['notes'] ?? ''),
];

$postAction = clean_string($_POST['action'] ?? 'close_year');
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    require_csrf();
    try {
        if ($postAction === 'reconcile_opening_reservations') {
            $pdo->beginTransaction();
            try {
                $recognition = recognize_started_academic_year_deferred_revenue(
                    $pdo,
                    (int) $currentYear['id'],
                    (int) ($_SESSION['user_id'] ?? 0),
                    true
                ) ?? [];
                assert_academic_year_opening_recognition_complete(
                    $recognition,
                    (string) $currentYear['name']
                );
                $reportingPeriod = sync_financial_year_reporting_settings($pdo, $currentYear);
                log_audit(
                    $pdo,
                    'reconcile_opening_reservations',
                    'academic_years',
                    (int) $currentYear['id'],
                    null,
                    array_merge($recognition, [
                        'financial_period_start' => $reportingPeriod['start_date'],
                        'financial_period_end' => $reportingPeriod['end_date'],
                    ])
                );
                $pdo->commit();
                invalidate_financial_ui_cache();
            } catch (Throwable $recognitionException) {
                if ($pdo->inTransaction()) {
                    $pdo->rollBack();
                }
                throw $recognitionException;
            }

            set_flash(
                'success',
                'اكتملت مطابقة حجوزات السنة ' . $currentYear['name']
                . ': ثُبتت الإيرادات والخصومات، ونُقل '
                . money_iqd((float) ($recognition['amount_recognized'] ?? 0))
                . ' من الأقساط المستلمة مقدماً إلى ذمم الطلاب، وحُدّث نطاق التقارير إلى '
                . short_date($reportingPeriod['start_date']) . ' - '
                . short_date($reportingPeriod['end_date']) . '.'
            );
            redirect('modules/system/financial_year_closing.php');
        }
        if (clean_string($_POST['confirmation'] ?? '') !== 'إقفال السنة') {
            throw new RuntimeException('اكتب عبارة "إقفال السنة" كما هي لتأكيد العملية.');
        }
        $result = close_financial_year_and_open_next($pdo, [
            'academic_year_id' => (int) $currentYear['id'],
            'next_name' => $form['next_name'],
            'next_start_date' => $form['next_start_date'],
            'next_end_date' => $form['next_end_date'],
            'period_end' => $form['period_end'],
            'notes' => $form['notes'],
        ], (int) ($_SESSION['user_id'] ?? 0));

        $message = 'تم إقفال السنة ' . $currentYear['name']
            . ' وفتح السنة ' . $form['next_name']
            . '. نُقل ' . number_format((int) $result['students_count'])
            . ' طالب إلى سجل السنوات السابقة';
        if ((int) $result['opened_students_count'] > 0) {
            $message .= '، وفُعّل ' . number_format((int) $result['opened_students_count'])
                . ' طالب مسجل مسبقاً للسنة الجديدة';
        }
        $closedYearRecognizedAmount = (float) ($result['closing_year_reconciliation']['amount_reconciled'] ?? 0);
        if ($closedYearRecognizedAmount > 0.001) {
            $message .= '، وصُفّر رصيد الأقساط المستلمة مقدماً للسنة المنتهية بمبلغ '
                . money_iqd($closedYearRecognizedAmount);
        }
        $recognizedAmount = (float) ($result['opening_recognition']['amount_recognized'] ?? 0);
        if ($recognizedAmount > 0.001) {
            $message .= '، وأُطفئ من الأقساط المستلمة مقدماً مبلغ '
                . money_iqd($recognizedAmount) . ' مقابل ذمم الطلاب';
        }
        $message .= '.';
        set_flash('success', $message);
        redirect('modules/system/academic_years.php');
    } catch (Throwable $exception) {
        $reference = app_error_reference();
        app_log_throwable($exception, $reference);
        $message = $exception instanceof PDOException
            ? 'حدث خطأ في قاعدة البيانات ولم يُحفظ أي جزء من الإقفال.'
            : ($exception->getMessage() ?: 'حدث خطأ غير متوقع أثناء تنفيذ العملية.');
        set_flash(
            'danger',
            ($postAction === 'reconcile_opening_reservations'
                ? 'تعذر مطابقة حجوزات السنة الحالية: '
                : 'تعذر إقفال السنة المالية: ')
            . $message . ' رقم المتابعة: ' . $reference
        );
    }
}

$currentDeferredAccountId = academic_year_deferred_revenue_account_id((int) $currentYear['id'], $pdo);
$currentDeferredBalance = max(
    0.0,
    posted_account_net_credit_balance($pdo, $currentDeferredAccountId)
);
$currentYearOpenedByClosure = academic_year_opened_by_financial_closure(
    $pdo,
    (int) $currentYear['id']
);
$reportingSettingsMismatch = !financial_year_reporting_settings_match($pdo, $currentYear);
$preview = financial_year_closing_preview($pdo, $currentYear, $form['period_end']);
$existingClosure = fetch_one(
    $pdo,
    "SELECT financial_year_closures.*, next_year.name AS next_year_name, vouchers.voucher_number,
            users.name AS closed_by_name
     FROM financial_year_closures
     INNER JOIN academic_years next_year ON next_year.id = financial_year_closures.next_academic_year_id
     LEFT JOIN vouchers ON vouchers.id = financial_year_closures.closing_voucher_id
     LEFT JOIN users ON users.id = financial_year_closures.closed_by
     WHERE financial_year_closures.academic_year_id = ?
       AND financial_year_closures.status = 'completed'
       AND financial_year_closures.deleted_at IS NULL
     LIMIT 1",
    [(int) $currentYear['id']]
);
$closureHistory = fetch_all(
    $pdo,
    "SELECT financial_year_closures.*, source_year.name AS source_year_name,
            next_year.name AS next_year_name, vouchers.voucher_number, users.name AS closed_by_name
     FROM financial_year_closures
     INNER JOIN academic_years source_year ON source_year.id = financial_year_closures.academic_year_id
     INNER JOIN academic_years next_year ON next_year.id = financial_year_closures.next_academic_year_id
     LEFT JOIN vouchers ON vouchers.id = financial_year_closures.closing_voucher_id
     LEFT JOIN users ON users.id = financial_year_closures.closed_by
     WHERE financial_year_closures.deleted_at IS NULL
     ORDER BY financial_year_closures.closed_at DESC"
);

include BASE_PATH . '/includes/header.php';
?>
<section class="page-heading year-closing-heading">
    <div>
        <span class="eyebrow">إجراء إداري ومحاسبي محمي</span>
        <h1>إقفال السنة المالية <?= e((string) $currentYear['name']) ?></h1>
        <p class="muted">تُحفظ الذمم والأقساط غير المسددة في السنة السابقة، ويُصفّر رصيد الأقساط المستلمة مقدماً للسنة المنتهية، ثم تُقفل الإيرادات والمصروفات بقيد متوازن وتُثبت أقساط وخصومات السنة الجديدة وتُطفأ المقبوضات المقدمة مقابل ذمم طلابها.</p>
    </div>
    <a class="btn btn-light" href="<?= url('modules/system/academic_years.php') ?>">رجوع إلى السنوات</a>
</section>

<div class="alert alert-info">
    <strong>مصدر بيانات السنة الظاهرة:</strong>
    قاعدة البيانات <bdi><?= e($runtimeDatabaseName) ?></bdi>،
    جدول <bdi>academic_years</bdi>، السجل رقم <bdi><?= e((string) $currentYear['id']) ?></bdi>
    باسم <strong><?= e((string) $currentYear['name']) ?></strong>،
    وتم اختياره بواسطة <bdi><?= e($currentYearSource) ?></bdi>.
</div>

<?php if ($currentDeferredBalance > 1.0 || $reportingSettingsMismatch || $currentYearOpenedByClosure): ?>
<section class="card">
    <div class="card-header">
        <div>
            <h2>مطابقة وفتح أرصدة السنة الحالية</h2>
            <p class="muted">
                <?php if ($currentDeferredBalance > 1.0): ?>
                    يوجد رصيد مقدم باقٍ بقيمة <?= money_iqd($currentDeferredBalance) ?>. ستُثبت ذمم الطلاب وإيرادات الأقساط ومصروف التخفيض، ثم يُطفأ هذا الرصيد على مدفوعات الطلاب.
                <?php elseif ($reportingSettingsMismatch): ?>
                    قيود الحجوزات متطابقة، لكن نطاق التقارير ما زال يشير إلى سنة مالية أخرى. سيتم تحديثه إلى السنة الحالية دون تكرار القيود.
                <?php else: ?>
                    السنة الحالية فُتحت بواسطة إقفال مالي سابق. يمكنك إعادة فحص قيود الإيراد والذمم والمقبوضات المقدمة؛ العملية آمنة ولا تكرر السندات المسجلة.
                <?php endif; ?>
            </p>
        </div>
        <form method="post" data-confirm="سيتم توزيع المقبوضات المقدمة على ذمم الطلاب والتحقق من توازن جميع القيود. متابعة؟">
            <?= csrf_field() ?>
            <input type="hidden" name="action" value="reconcile_opening_reservations">
            <button class="btn btn-primary" type="submit">مطابقة وتحويل الحجوزات</button>
        </form>
    </div>
</section>
<?php endif; ?>

<?php if ($existingClosure): ?>
<section class="card">
    <div class="empty-state">
        <h2>هذه السنة مقفلة بالفعل</h2>
        <p>تم الإقفال بتاريخ <?= e(short_datetime($existingClosure['closed_at'])) ?> بواسطة <?= e($existingClosure['closed_by_name'] ?? 'مدير النظام') ?>.</p>
        <?php if (!empty($existingClosure['voucher_number'])): ?>
            <a class="btn btn-primary" target="_blank" rel="noopener" href="<?= url('modules/vouchers/print.php?id=' . (int) $existingClosure['closing_voucher_id']) ?>">عرض قيد الإقفال <?= e($existingClosure['voucher_number']) ?></a>
        <?php endif; ?>
    </div>
</section>
<?php else: ?>
<section class="stats-grid year-closing-stats">
    <article class="stat-card"><span>طلاب السنة الحالية</span><strong><?= number_format((int) $preview['students_count']) ?></strong><small>سينتقلون إلى السنوات السابقة</small></article>
    <article class="stat-card stat-warning"><span>طلاب بذمم مفتوحة</span><strong><?= number_format((int) $preview['outstanding_students_count']) ?></strong><small><?= money_iqd($preview['outstanding_amount']) ?></small></article>
    <article class="stat-card"><span>الإيرادات غير المقفلة</span><strong><?= money_iqd($preview['total_revenue']) ?></strong><small>حتى تاريخ الإقفال</small></article>
    <article class="stat-card"><span>المصروفات غير المقفلة</span><strong><?= money_iqd($preview['total_expenses']) ?></strong><small>حتى تاريخ الإقفال</small></article>
    <article class="stat-card <?= $preview['net_result'] < 0 ? 'stat-danger' : 'stat-success' ?>"><span>صافي نتيجة السنة</span><strong><?= money_iqd(abs($preview['net_result'])) ?></strong><small><?= $preview['net_result'] < 0 ? 'خسارة' : 'فائض' ?></small></article>
</section>

<section class="year-closing-layout">
    <article class="card">
        <div class="card-header">
            <div><h2>بيانات الإقفال والسنة الجديدة</h2><p class="muted">راجع التواريخ بعناية. لا يمكن تكرار الإقفال بعد اعتماده.</p></div>
        </div>
        <form method="post" class="form-grid" data-confirm="سيُنشأ قيد إقفال نهائي، وتصبح السنة الجديدة هي الحالية. هل أنت متأكد؟">
            <?= csrf_field() ?>
            <input type="hidden" name="academic_year_id" value="<?= e((string) $currentYear['id']) ?>">
            <label><span>السنة التي سيتم إقفالها</span><input value="<?= e($currentYear['name']) ?>" readonly></label>
            <label><span>تاريخ نهاية الفترة المالية</span><input type="date" name="period_end" value="<?= e($form['period_end']) ?>" required></label>
            <label><span>اسم السنة الدراسية الجديدة</span><input name="next_name" value="<?= e($form['next_name']) ?>" required></label>
            <label><span>بداية السنة الجديدة</span><input type="date" name="next_start_date" value="<?= e($form['next_start_date']) ?>" required></label>
            <label><span>نهاية السنة الجديدة</span><input type="date" name="next_end_date" value="<?= e($form['next_end_date']) ?>" required></label>
            <label class="form-span-2"><span>ملاحظات الإقفال</span><textarea name="notes" rows="3" placeholder="اختياري"><?= e($form['notes']) ?></textarea></label>
            <label class="form-span-2 closing-confirmation">
                <span>تأكيد نهائي</span>
                <input name="confirmation" autocomplete="off" placeholder="اكتب: إقفال السنة" required>
                <small>الذمم غير المسددة لن تُحذف، وستبقى قابلة للكشف والتحصيل ضمن السنة السابقة.</small>
                <small>مقبوضات السنة الجديدة ستُنقل من الأقساط المستلمة مقدماً إلى ذمم الطالب بتاريخ بداية السنة الجديدة.</small>
            </label>
            <div class="form-actions form-span-2">
                <button class="btn btn-danger" type="submit">إقفال السنة وفتح السنة الجديدة</button>
                <a class="btn btn-light" href="<?= url('modules/system/academic_years.php') ?>">إلغاء</a>
            </div>
        </form>
    </article>

    <aside class="card">
        <div class="card-header"><h2>الحسابات التي ستُقفل</h2><span class="badge badge-info"><?= number_format(count($preview['accounts'])) ?> حساب</span></div>
        <div class="closing-accounts-list">
            <?php foreach ($preview['accounts'] as $account): ?>
                <div>
                    <span><bdi><?= e($account['code']) ?></bdi> - <?= e($account['name']) ?></span>
                    <strong><?= money_iqd(abs((float) $account['natural_balance'])) ?></strong>
                </div>
            <?php endforeach; ?>
            <?php if (!$preview['accounts']): ?><div class="empty-state">لا توجد أرصدة إيرادات أو مصروفات تحتاج إلى إقفال.</div><?php endif; ?>
        </div>
    </aside>
</section>
<?php endif; ?>

<?php if ($closureHistory): ?>
<section class="card">
    <div class="card-header"><h2>سجل الإقفالات السابقة</h2></div>
    <div class="table-responsive">
        <table class="table">
            <thead><tr><th>السنة المقفلة</th><th>السنة الجديدة</th><th>تاريخ الإقفال</th><th>الطلاب</th><th>ذمم مفتوحة</th><th>صافي النتيجة</th><th>قيد الإقفال</th><th>المنفذ</th></tr></thead>
            <tbody>
            <?php foreach ($closureHistory as $closure): ?>
                <tr>
                    <td><strong><?= e($closure['source_year_name']) ?></strong></td>
                    <td><?= e($closure['next_year_name']) ?></td>
                    <td><?= e(short_date($closure['period_end'])) ?></td>
                    <td><?= number_format((int) $closure['archived_students_count']) ?></td>
                    <td><?= number_format((int) $closure['outstanding_students_count']) ?> / <?= money_iqd($closure['outstanding_amount']) ?></td>
                    <td><?= money_iqd($closure['net_result']) ?></td>
                    <td><?php if (!empty($closure['closing_voucher_id'])): ?><a target="_blank" rel="noopener" href="<?= url('modules/vouchers/print.php?id=' . (int) $closure['closing_voucher_id']) ?>"><?= e($closure['voucher_number'] ?? 'عرض السند') ?></a><?php else: ?>لا يوجد رصيد للإقفال<?php endif; ?></td>
                    <td><?= e($closure['closed_by_name'] ?? '-') ?></td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    </div>
</section>
<?php endif; ?>
<?php include BASE_PATH . '/includes/footer.php'; ?>
