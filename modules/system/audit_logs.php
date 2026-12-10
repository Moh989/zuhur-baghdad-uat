<?php
declare(strict_types=1);

require_once __DIR__ . '/../../core/bootstrap.php';
require_login();
require_system_administrator();

$pageTitle = 'سجل العمليات';
$activePage = 'system';
$breadcrumb = ['إدارة النظام', 'سجل العمليات'];

if (!$pdo instanceof PDO) {
    include BASE_PATH . '/includes/header.php';
    include BASE_PATH . '/includes/footer.php';
    exit;
}

$queryValue = static function (string $key): string {
    $value = $_GET[$key] ?? '';
    return is_scalar($value) ? (string) $value : '';
};
$dateFrom = $queryValue('date_from');
$dateTo = $queryValue('date_to');
$filters = [
    'search' => trim(clean_string($queryValue('search'))),
    'user_id' => max(0, (int) $queryValue('user_id')),
    'action' => trim(clean_string($queryValue('action'))),
    'module' => trim(clean_string($queryValue('module'))),
    'date_from' => preg_match('/^\d{4}-\d{2}-\d{2}$/', $dateFrom) ? $dateFrom : '',
    'date_to' => preg_match('/^\d{4}-\d{2}-\d{2}$/', $dateTo) ? $dateTo : '',
];

$auditModuleColumnSql = database_column_exists($pdo, 'audit_logs', 'module')
    ? "NULLIF(audit_logs.module, '')"
    : 'NULL';
$moduleSql = "COALESCE(
    {$auditModuleColumnSql},
    CASE
        WHEN audit_logs.table_name IN ('students', 'student_academic_records', 'seat_reservations') THEN 'students'
        WHEN audit_logs.table_name IN ('installments', 'discounts', 'exemptions') THEN 'installments'
        WHEN audit_logs.table_name IN ('payments', 'payment_allocations', 'receipts') THEN 'payments'
        WHEN audit_logs.table_name IN ('vouchers', 'voucher_entries', 'financial_movements') THEN 'vouchers'
        WHEN audit_logs.table_name IN ('accounts', 'account_types') THEN 'accounts'
        WHEN audit_logs.table_name IN ('employees', 'payroll_runs', 'payroll_items', 'employee_leaves', 'hr_holidays') THEN 'hr'
        WHEN audit_logs.table_name IN ('attendance_devices', 'attendance_events', 'attendance_daily_summary') THEN 'attendance'
        WHEN audit_logs.table_name IN ('schools', 'education_stages', 'classes', 'academic_years') THEN 'schools'
        WHEN audit_logs.table_name IN ('users', 'roles', 'permissions', 'role_permissions', 'user_permissions') THEN 'users'
        WHEN audit_logs.table_name IN ('system_settings', 'financial_year_closures', 'system') THEN 'system'
        ELSE audit_logs.table_name
    END
)";

$where = ['audit_logs.deleted_at IS NULL'];
$params = [];
if ($filters['search'] !== '') {
    $where[] = '(audit_logs.action LIKE ?
        OR audit_logs.table_name LIKE ?
        OR audit_logs.record_id LIKE ?
        OR users.name LIKE ?
        OR users.username LIKE ?)';
    $term = '%' . $filters['search'] . '%';
    array_push($params, $term, $term, $term, $term, $term);
}
if ($filters['user_id'] > 0) {
    $where[] = 'audit_logs.user_id = ?';
    $params[] = $filters['user_id'];
}
if ($filters['action'] !== '') {
    $where[] = 'audit_logs.action = ?';
    $params[] = $filters['action'];
}
if ($filters['module'] !== '') {
    $where[] = "{$moduleSql} = ?";
    $params[] = $filters['module'];
}
if ($filters['date_from'] !== '') {
    $where[] = 'audit_logs.created_at >= ?';
    $params[] = $filters['date_from'] . ' 00:00:00';
}
if ($filters['date_to'] !== '') {
    $where[] = 'audit_logs.created_at < DATE_ADD(?, INTERVAL 1 DAY)';
    $params[] = $filters['date_to'];
}

$whereSql = implode(' AND ', $where);
$perPage = 30;
$page = max(1, (int) $queryValue('page'));
$totalRows = (int) fetch_value(
    $pdo,
    "SELECT COUNT(*)
     FROM audit_logs
     LEFT JOIN users ON users.id = audit_logs.user_id
     WHERE {$whereSql}",
    $params,
    0
);
$totalPages = max(1, (int) ceil($totalRows / $perPage));
$page = min($page, $totalPages);
$offset = ($page - 1) * $perPage;

$logs = fetch_all(
    $pdo,
    "SELECT audit_logs.*, users.name AS user_name, users.username
     FROM audit_logs
     LEFT JOIN users ON users.id = audit_logs.user_id
     WHERE {$whereSql}
     ORDER BY audit_logs.id DESC
     LIMIT {$perPage} OFFSET {$offset}",
    $params
);

$users = fetch_all(
    $pdo,
    "SELECT users.id, users.name, users.username
     FROM users
     WHERE users.deleted_at IS NULL
     ORDER BY users.name"
);
$actions = fetch_all(
    $pdo,
    "SELECT DISTINCT action
     FROM audit_logs
     WHERE deleted_at IS NULL
     ORDER BY action"
);
$modules = fetch_all(
    $pdo,
    "SELECT DISTINCT {$moduleSql} AS module_key
     FROM audit_logs
     WHERE audit_logs.deleted_at IS NULL
     ORDER BY module_key"
);

$todayStart = date('Y-m-d') . ' 00:00:00';
$todayEnd = date('Y-m-d', strtotime('+1 day')) . ' 00:00:00';
$todayOperations = (int) fetch_value(
    $pdo,
    'SELECT COUNT(*) FROM audit_logs WHERE deleted_at IS NULL AND created_at >= ? AND created_at < ?',
    [$todayStart, $todayEnd],
    0
);
$todayUsers = (int) fetch_value(
    $pdo,
    'SELECT COUNT(DISTINCT user_id) FROM audit_logs WHERE deleted_at IS NULL AND created_at >= ? AND created_at < ?',
    [$todayStart, $todayEnd],
    0
);
$todayFinancial = (int) fetch_value(
    $pdo,
    "SELECT COUNT(*)
     FROM audit_logs
     WHERE deleted_at IS NULL
       AND created_at >= ? AND created_at < ?
       AND {$moduleSql} IN ('payments', 'installments', 'vouchers', 'accounts', 'cashboxes')",
    [$todayStart, $todayEnd],
    0
);

include BASE_PATH . '/includes/header.php';
?>
<section class="audit-summary-grid">
    <div class="audit-summary-card"><span>عمليات اليوم</span><strong><?= e(number_format($todayOperations)) ?></strong></div>
    <div class="audit-summary-card"><span>المستخدمون المنفذون اليوم</span><strong><?= e(number_format($todayUsers)) ?></strong></div>
    <div class="audit-summary-card"><span>الحركات المالية اليوم</span><strong><?= e(number_format($todayFinancial)) ?></strong></div>
    <div class="audit-summary-card"><span>نتائج الاستعلام</span><strong><?= e(number_format($totalRows)) ?></strong></div>
</section>

<section class="card audit-filter-card">
    <div class="card-header">
        <div>
            <h2>البحث والفلترة</h2>
            <p class="muted">توقيت جميع العمليات حسب مدينة بغداد.</p>
        </div>
        <a class="btn btn-light" href="<?= e(url('modules/system/audit_logs.php')) ?>">إعادة تعيين</a>
    </div>
    <form method="get" class="audit-filter-grid">
        <label>
            <span>بحث عام</span>
            <input type="search" name="search" value="<?= e($filters['search']) ?>" placeholder="العملية، المستخدم أو رقم السجل">
        </label>
        <label>
            <span>المستخدم</span>
            <select name="user_id">
                <option value="">كل المستخدمين</option>
                <?php foreach ($users as $user): ?>
                    <option value="<?= e((string) $user['id']) ?>" <?= $filters['user_id'] === (int) $user['id'] ? 'selected' : '' ?>>
                        <?= e($user['name'] . ' (' . $user['username'] . ')') ?>
                    </option>
                <?php endforeach; ?>
            </select>
        </label>
        <label>
            <span>نوع العملية</span>
            <select name="action">
                <option value="">كل العمليات</option>
                <?php foreach ($actions as $action): ?>
                    <option value="<?= e($action['action']) ?>" <?= $filters['action'] === $action['action'] ? 'selected' : '' ?>>
                        <?= e(audit_action_label($action['action'])) ?>
                    </option>
                <?php endforeach; ?>
            </select>
        </label>
        <label>
            <span>القسم</span>
            <select name="module">
                <option value="">كل الأقسام</option>
                <?php foreach ($modules as $module): ?>
                    <option value="<?= e($module['module_key']) ?>" <?= $filters['module'] === $module['module_key'] ? 'selected' : '' ?>>
                        <?= e(audit_module_label($module['module_key'])) ?>
                    </option>
                <?php endforeach; ?>
            </select>
        </label>
        <label><span>من تاريخ</span><input type="date" name="date_from" value="<?= e($filters['date_from']) ?>"></label>
        <label><span>إلى تاريخ</span><input type="date" name="date_to" value="<?= e($filters['date_to']) ?>"></label>
        <button class="btn btn-primary" type="submit">استعلام</button>
    </form>
</section>

<section class="card audit-log-card">
    <div class="card-header">
        <div>
            <h2>الحركات المسجلة</h2>
            <p class="muted">يعرض المنفذ، وقت التنفيذ، السجل المتأثر، والقيم قبل العملية وبعدها.</p>
        </div>
    </div>
    <div class="table-responsive">
        <table class="table audit-log-table">
            <thead>
            <tr>
                <th>التاريخ والوقت</th>
                <th>المستخدم</th>
                <th>العملية</th>
                <th>القسم</th>
                <th>السجل</th>
                <th>عنوان الاتصال</th>
                <th>التفاصيل</th>
            </tr>
            </thead>
            <tbody>
            <?php foreach ($logs as $log): ?>
                <tr>
                    <td><time datetime="<?= e((string) $log['created_at']) ?>"><?= e(audit_datetime_label($log['created_at'])) ?></time></td>
                    <td>
                        <strong><?= e($log['user_name'] ?: 'مستخدم محذوف أو غير معروف') ?></strong>
                        <small><?= $log['username'] ? e('@' . $log['username']) : '-' ?></small>
                    </td>
                    <td><span class="badge badge-info"><?= e(audit_action_label($log['action'])) ?></span></td>
                    <td><?= e(audit_module_label($log['module'] ?? null, $log['table_name'])) ?></td>
                    <td>
                        <strong><?= e(audit_table_label($log['table_name'])) ?></strong>
                        <small>#<?= e((string) ($log['record_id'] ?: '-')) ?></small>
                    </td>
                    <td dir="ltr"><?= e($log['ip_address'] ?: '-') ?></td>
                    <td>
                        <details class="audit-row-details">
                            <summary>عرض</summary>
                            <div class="audit-details-panel">
                                <div class="audit-request-meta">
                                    <span><b>العملية الأصلية:</b> <?= e($log['action']) ?></span>
                                    <span><b>الجدول:</b> <?= e($log['table_name']) ?></span>
                                    <span><b>المتصفح:</b> <?= e($log['user_agent'] ?: '-') ?></span>
                                </div>
                                <div class="audit-values-grid">
                                    <section>
                                        <h3>القيم قبل العملية</h3>
                                        <pre><?= e(audit_pretty_values($log['old_values'])) ?></pre>
                                    </section>
                                    <section>
                                        <h3>القيم بعد العملية</h3>
                                        <pre><?= e(audit_pretty_values($log['new_values'])) ?></pre>
                                    </section>
                                </div>
                            </div>
                        </details>
                    </td>
                </tr>
            <?php endforeach; ?>
            <?php if (!$logs): ?>
                <tr><td colspan="7"><div class="empty-state">لا توجد عمليات تطابق الفلاتر المحددة.</div></td></tr>
            <?php endif; ?>
            </tbody>
        </table>
    </div>

    <?php if ($totalPages > 1): ?>
        <nav class="pagination audit-pagination" aria-label="صفحات سجل العمليات">
            <?php
            $pageQuery = array_filter(
                $filters,
                static fn(mixed $value): bool => $value !== '' && $value !== 0
            );
            $visiblePages = array_values(array_unique(array_filter([
                1,
                $page - 2,
                $page - 1,
                $page,
                $page + 1,
                $page + 2,
                $totalPages,
            ], static fn(int $number): bool => $number >= 1 && $number <= $totalPages)));
            sort($visiblePages);
            $previousPageNumber = null;
            foreach ($visiblePages as $pageNumber):
                if ($previousPageNumber !== null && $pageNumber > $previousPageNumber + 1):
            ?>
                    <span class="muted">…</span>
            <?php
                endif;
                $pageQuery['page'] = $pageNumber;
            ?>
                <a class="<?= $pageNumber === $page ? 'active' : '' ?>" href="<?= e(url('modules/system/audit_logs.php?' . http_build_query($pageQuery))) ?>">
                    <?= e((string) $pageNumber) ?>
                </a>
            <?php
                $previousPageNumber = $pageNumber;
            endforeach;
            ?>
        </nav>
    <?php endif; ?>
</section>
<?php include BASE_PATH . '/includes/footer.php'; ?>
