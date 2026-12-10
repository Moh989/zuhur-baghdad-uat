<?php
require_once __DIR__ . '/../../core/bootstrap.php';
require_login();
require_system_administrator();
require_any_permission(['accounts.manage', 'settings.manage']);

$pageTitle = 'الحسابات';
$activePage = 'system';
$breadcrumb = ['إدارة النظام', 'الحسابات'];

if (!$pdo instanceof PDO) {
    include BASE_PATH . '/includes/header.php';
    include BASE_PATH . '/includes/footer.php';
    exit;
}

function account_parent_is_valid(PDO $pdo, int $accountId, ?int $parentId): bool
{
    if (!$parentId) {
        return true;
    }

    $visited = [];
    while ($parentId > 0 && !isset($visited[$parentId])) {
        if ($parentId === $accountId) {
            return false;
        }
        $visited[$parentId] = true;
        $parentId = (int) fetch_value($pdo, 'SELECT parent_id FROM accounts WHERE id = ? AND deleted_at IS NULL', [$parentId], 0);
    }

    return $parentId === 0;
}

function account_form_values(PDO $pdo, array $input): array
{
    $name = clean_string($input['name'] ?? '');
    $typeId = (int) ($input['account_type_id'] ?? 0);
    $parentId = !empty($input['parent_id']) ? (int) $input['parent_id'] : null;
    if ($name === '' || $typeId <= 0) {
        throw new RuntimeException('اسم الحساب ونوعه حقول مطلوبة.');
    }
    if (!fetch_value($pdo, 'SELECT id FROM account_types WHERE id = ? AND deleted_at IS NULL', [$typeId])) {
        throw new RuntimeException('نوع الحساب المحدد غير موجود.');
    }
    if ($parentId) {
        $parent = fetch_one(
            $pdo,
            'SELECT id, account_type_id FROM accounts WHERE id = ? AND deleted_at IS NULL',
            [$parentId]
        );
        if (!$parent) {
            throw new RuntimeException('الحساب الأب المحدد غير موجود.');
        }
        if ((int) $parent['account_type_id'] !== $typeId) {
            throw new RuntimeException('يجب أن يكون نوع الحساب الفرعي مطابقاً لنوع الحساب الأب.');
        }
    }

    return [$name, $typeId, $parentId];
}

function next_account_code(PDO $pdo, int $accountTypeId): string
{
    $slug = (string) fetch_value($pdo, 'SELECT slug FROM account_types WHERE id = ? AND deleted_at IS NULL', [$accountTypeId], '');
    $ranges = [
        'assets' => 1000,
        'liabilities' => 2000,
        'equity' => 3000,
        'revenue' => 4000,
        'expenses' => 5000,
    ];
    if (!isset($ranges[$slug])) {
        throw new RuntimeException('نوع الحساب غير متاح للإضافة اليدوية.');
    }

    $base = $ranges[$slug];
    $codes = fetch_all(
        $pdo,
        'SELECT code FROM accounts WHERE account_type_id = ? AND deleted_at IS NULL',
        [$accountTypeId]
    );
    $highest = $base - 10;
    foreach ($codes as $row) {
        $code = (string) ($row['code'] ?? '');
        if (preg_match('/^\d+$/', $code) && (int) $code >= $base && (int) $code < $base + 1000) {
            $highest = max($highest, (int) $code);
        }
    }

    $next = max($base, ((int) floor($highest / 10) + 1) * 10);
    while (!account_code_available($pdo, (string) $next)) {
        $next += 10;
    }

    return (string) $next;
}

function account_type_form_label(array $type): string
{
    return match ((string) ($type['slug'] ?? '')) {
        'assets' => 'أصول',
        'liabilities' => 'مطلوبات',
        'equity' => 'حقوق ملكية',
        'expenses' => 'مصاريف',
        'revenue' => 'إيرادات',
        default => (string) ($type['name'] ?? ''),
    };
}

function account_code_available(PDO $pdo, string $code, int $exceptId = 0): bool
{
    return !fetch_value(
        $pdo,
        'SELECT id FROM accounts WHERE code = ? AND id <> ? LIMIT 1',
        [$code, $exceptId],
        0
    );
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    require_csrf();
    try {
        if (($_POST['action'] ?? '') === 'restore_default_chart') {
            if (!initial_setup_can_execute(current_user($pdo))) {
                throw new RuntimeException('استعادة شجرة الحسابات متاحة لمدير النظام فقط.');
            }
            $result = restore_core_structure($pdo);
            set_flash('success', 'تمت استعادة شجرة الحسابات: ' . $result['account_types'] . ' أنواع و' . $result['accounts'] . ' حسابات جديدة.');
        }
        if (($_POST['action'] ?? '') === 'create_account') {
            [$name, $typeId, $parentId] = account_form_values($pdo, $_POST);
            $code = next_account_code($pdo, $typeId);
            $pdo->prepare("INSERT INTO accounts (account_type_id, parent_id, code, name, status, created_at) VALUES (?, ?, ?, ?, 'active', NOW())")
                ->execute([$typeId, $parentId, $code, $name]);
            log_audit($pdo, 'create_account', 'accounts', (int) $pdo->lastInsertId(), null, ['code' => $code, 'name' => $name, 'parent_id' => $parentId]);
            set_flash('success', 'تم إنشاء الحساب برمز ' . $code . '.');
        }
        if (($_POST['action'] ?? '') === 'update_account') {
            $accountId = (int) ($_POST['account_id'] ?? 0);
            $account = fetch_one($pdo, "SELECT * FROM accounts WHERE id = ? AND deleted_at IS NULL", [$accountId]);
            if (!$account) {
                throw new RuntimeException('الحساب المطلوب غير موجود.');
            }
            if (user_cashbox_account_metadata_from_code((string) $account['code'])) {
                throw new RuntimeException('حساب صندوق المستخدم نظامي، ويتم تحديث اسمه تلقائياً من بيانات المستخدم.');
            }
            $_POST['account_type_id'] = $account['account_type_id'];
            [$name, $typeId, $parentId] = account_form_values($pdo, $_POST);
            if ($accountId <= 0 || $accountId === $parentId || !account_parent_is_valid($pdo, $accountId, $parentId)) {
                throw new RuntimeException('بيانات الحساب الأب غير صحيحة.');
            }
            $oldValues = ['code' => $account['code'], 'name' => $account['name'], 'parent_id' => $account['parent_id'], 'status' => $account['status']];
            $code = (string) $account['code'];
            $pdo->prepare(
                "UPDATE accounts
                 SET account_type_id = ?, parent_id = ?, code = ?, name = ?, status = ?, updated_at = NOW()
                 WHERE id = ?"
            )->execute([
                $typeId,
                $parentId,
                $code,
                $name,
                ($_POST['status'] ?? 'active') === 'inactive' ? 'inactive' : 'active',
                $accountId,
            ]);
            log_audit($pdo, 'update_account', 'accounts', $accountId, $oldValues, ['code' => $code, 'name' => $name, 'parent_id' => $parentId, 'status' => $_POST['status'] ?? 'active']);
            set_flash('success', 'تم تحديث الحساب.');
        }
        if (($_POST['action'] ?? '') === 'archive_account') {
            $accountId = (int) ($_POST['account_id'] ?? 0);
            $account = fetch_one($pdo, "SELECT * FROM accounts WHERE id = ? AND deleted_at IS NULL", [$accountId]);
            if (!$account) {
                throw new RuntimeException('الحساب المطلوب غير موجود.');
            }
            if (user_cashbox_account_metadata_from_code((string) $account['code'])) {
                throw new RuntimeException('لا يمكن تعطيل أو أرشفة حساب صندوق مستخدم من شجرة الحسابات.');
            }
            $movementCount = (int) fetch_value($pdo, "SELECT COUNT(*) FROM financial_movements WHERE account_id = ? AND deleted_at IS NULL", [$accountId], 0);
            $childrenCount = (int) fetch_value($pdo, "SELECT COUNT(*) FROM accounts WHERE parent_id = ? AND deleted_at IS NULL", [$accountId], 0);
            if ($movementCount > 0 || $childrenCount > 0) {
                $pdo->prepare("UPDATE accounts SET status = 'inactive', updated_at = NOW() WHERE id = ?")->execute([$accountId]);
                set_flash('success', 'تم تعطيل الحساب. لا يمكن حذفه لارتباطه بحركات أو حسابات فرعية.');
            } else {
                $pdo->prepare("UPDATE accounts SET deleted_at = NOW(), updated_at = NOW() WHERE id = ?")->execute([$accountId]);
                set_flash('success', 'تمت أرشفة الحساب الفارغ.');
            }
            log_audit($pdo, 'archive_account', 'accounts', $accountId, ['status' => $account['status']], ['status' => $movementCount > 0 || $childrenCount > 0 ? 'inactive' : 'archived']);
        }
    } catch (Throwable $exception) {
        set_flash('danger', 'تعذر حفظ الحسابات: ' . safe_exception_message($exception));
    }
    redirect('modules/system/accounts.php');
}

// These are protected system accounts and must remain visible even after a data reset.
foreach (['1040', '1041', '2000', '2200'] as $requiredAccountCode) {
    ensure_system_account($pdo, $requiredAccountCode);
}
$types = fetch_all(
    $pdo,
    "SELECT * FROM account_types
     WHERE deleted_at IS NULL AND slug IN ('assets', 'liabilities', 'equity', 'expenses', 'revenue')
     ORDER BY FIELD(slug, 'assets', 'liabilities', 'equity', 'expenses', 'revenue')"
);
$accounts = fetch_all(
    $pdo,
    "SELECT accounts.*, account_types.name AS type_name, account_types.normal_balance, parent.name AS parent_name,
            COALESCE(movement_totals.total_debit, 0) AS total_debit,
            COALESCE(movement_totals.total_credit, 0) AS total_credit,
            COALESCE(movement_totals.movement_count, 0) AS movement_count
     FROM accounts
     INNER JOIN account_types ON account_types.id = accounts.account_type_id
     LEFT JOIN accounts parent ON parent.id = accounts.parent_id
     LEFT JOIN (
        SELECT account_id, SUM(debit) AS total_debit, SUM(credit) AS total_credit, COUNT(*) AS movement_count
        FROM financial_movements
        WHERE deleted_at IS NULL
        GROUP BY account_id
     ) movement_totals ON movement_totals.account_id = accounts.id
     WHERE accounts.deleted_at IS NULL
     ORDER BY accounts.code"
);
$accountsById = [];
foreach ($accounts as $account) {
    $accountsById[(int) $account['id']] = $account;
}
function account_tree_depth(array $account, array $accountsById): int
{
    $depth = 0;
    $parentId = (int) ($account['parent_id'] ?? 0);
    $visited = [];
    while ($parentId > 0 && isset($accountsById[$parentId]) && !isset($visited[$parentId]) && $depth < 5) {
        $visited[$parentId] = true;
        $depth++;
        $parentId = (int) ($accountsById[$parentId]['parent_id'] ?? 0);
    }
    return $depth;
}

$accountStats = [
    'total' => count($accounts),
    'active' => count(array_filter($accounts, static fn(array $account): bool => $account['status'] === 'active')),
    'debit' => array_sum(array_map(static fn(array $account): float => (float) $account['total_debit'], $accounts)),
    'credit' => array_sum(array_map(static fn(array $account): float => (float) $account['total_credit'], $accounts)),
];
$futureCollectionAccounts = array_values(array_filter(
    $accounts,
    static fn(array $account): bool => in_array((string) $account['code'], ['1040', '1041'], true)
        || str_starts_with((string) $account['code'], '2200-Y')
));
$nextAccountCodes = [];
foreach ($types as $type) {
    $nextAccountCodes[(int) $type['id']] = next_account_code($pdo, (int) $type['id']);
}

include BASE_PATH . '/includes/header.php';
?>
<section class="card accounts-restore-card">
    <div class="card-header">
        <div>
            <h2>شجرة الحسابات الأساسية</h2>
            <p>الصندوق النقدي وPOS والمصرف والذمم والإيرادات والمصاريف والحسابات المدينة والدائنة.</p>
        </div>
        <?php if (initial_setup_can_execute(current_user($pdo))): ?>
        <form method="post" data-confirm="سيتم استعادة الحسابات الأساسية والمدارس والصفوف الناقصة فقط، دون أي حركات مالية. هل تريد المتابعة؟">
            <?= csrf_field() ?>
            <input type="hidden" name="action" value="restore_default_chart">
            <button class="btn btn-primary" type="submit">استعادة الحسابات الأساسية</button>
        </form>
        <?php endif; ?>
    </div>
</section>
<section class="accounts-overview">
    <article><span>إجمالي الحسابات</span><strong><?= e((string) $accountStats['total']) ?></strong></article>
    <article><span>الحسابات النشطة</span><strong><?= e((string) $accountStats['active']) ?></strong></article>
    <article><span>إجمالي المدين</span><strong><?= money_iqd($accountStats['debit']) ?></strong></article>
    <article><span>إجمالي الدائن</span><strong><?= money_iqd($accountStats['credit']) ?></strong></article>
</section>
<?php if ($futureCollectionAccounts): ?>
<section class="card future-collections-card">
    <div class="card-header">
        <div>
            <h2>طرف قبض السنوات الدراسية القادمة</h2>
            <p>القيد المعتمد: مدين المقبوضات المؤقتة حسب طريقة الدفع، ودائن الإيرادات المقبوضة مقدماً للسنة المحددة.</p>
        </div>
    </div>
    <div class="future-collections-grid">
        <?php foreach ($futureCollectionAccounts as $account): ?>
            <?php
            $debit = (float) $account['total_debit'];
            $credit = (float) $account['total_credit'];
            $balance = $account['normal_balance'] === 'credit' ? $credit - $debit : $debit - $credit;
            $isCollectionSide = in_array((string) $account['code'], ['1040', '1041'], true);
            ?>
            <article class="future-collection-account <?= $isCollectionSide ? 'is-debit' : 'is-credit' ?>">
                <div>
                    <span><?= $isCollectionSide ? 'الطرف المدين' : 'الطرف الدائن' ?></span>
                    <strong><?= e($account['code'] . ' - ' . $account['name']) ?></strong>
                </div>
                <dl>
                    <div><dt>إجمالي المدين</dt><dd><?= money_iqd($debit) ?></dd></div>
                    <div><dt>إجمالي الدائن</dt><dd><?= money_iqd($credit) ?></dd></div>
                    <div><dt>الرصيد</dt><dd><?= money_iqd(abs($balance)) ?> <small><?= $balance >= 0 ? ($account['normal_balance'] === 'credit' ? 'دائن' : 'مدين') : ($account['normal_balance'] === 'credit' ? 'مدين' : 'دائن') ?></small></dd></div>
                </dl>
                <a class="btn btn-light btn-sm" href="<?= url('modules/reports/account_ledger.php?account_id=' . (int) $account['id']) ?>">عرض كشف الحساب</a>
            </article>
        <?php endforeach; ?>
    </div>
</section>
<?php endif; ?>
<section class="card">
    <div class="card-header"><div><h2>شجرة الحسابات</h2><p>الرصيد محسوب من الحركات المالية المعتمدة فقط.</p></div><div class="action-group"><input type="search" data-table-search="accountsTable" placeholder="بحث برمز أو اسم حساب"><button class="btn btn-primary" type="button" data-open-modal="createAccount">إضافة حساب</button></div></div>
    <div class="table-responsive"><table class="table accounts-table" id="accountsTable" data-table data-page-size="14"><thead><tr><th>الرمز</th><th>الحساب</th><th>النوع</th><th>الطبيعة</th><th>الأب</th><th>إجمالي مدين</th><th>إجمالي دائن</th><th>الرصيد الحالي</th><th>الحالة</th><th>إجراءات</th></tr></thead><tbody>
        <?php foreach ($accounts as $account): ?>
            <?php
            $debit = (float) $account['total_debit'];
            $credit = (float) $account['total_credit'];
            $balance = $account['normal_balance'] === 'credit' ? $credit - $debit : $debit - $credit;
            $depth = account_tree_depth($account, $accountsById);
            $isUserCashboxAccount = user_cashbox_account_metadata_from_code((string) $account['code']) !== null;
            ?>
            <tr><td><strong><?= e($account['code']) ?></strong></td><td><span class="account-tree-name" style="--account-depth: <?= e((string) $depth) ?>"><?= e($account['name']) ?></span><?php if ($isUserCashboxAccount): ?> <span class="badge badge-info">صندوق مستخدم</span><?php endif; ?></td><td><?= e($account['type_name']) ?></td><td><?= $account['normal_balance'] === 'credit' ? 'دائن' : 'مدين' ?></td><td><?= e($account['parent_name'] ?? '-') ?></td><td><?= money_iqd($debit) ?></td><td><?= money_iqd($credit) ?></td><td><strong><?= money_iqd($balance) ?></strong></td><td><?= status_badge($account['status']) ?></td><td><div class="table-actions"><a class="btn btn-light btn-sm" href="<?= url('modules/reports/account_ledger.php?account_id=' . (int) $account['id']) ?>">كشف الحساب</a><?php if (!$isUserCashboxAccount): ?><button class="btn btn-light btn-sm" type="button" data-open-modal="editAccount<?= e((string) $account['id']) ?>">تعديل</button><form class="inline-form" method="post" data-confirm="سيتم تعطيل الحساب أو أرشفته إن لم يرتبط بحركات. هل تريد المتابعة؟"><?= csrf_field() ?><input type="hidden" name="action" value="archive_account"><input type="hidden" name="account_id" value="<?= e((string) $account['id']) ?>"><button class="btn btn-danger btn-sm" type="submit">تعطيل</button></form><?php endif; ?></div></td></tr>
        <?php endforeach; ?>
        <?php if (!$accounts): ?>
            <tr><td colspan="10"><div class="empty-state">لا توجد حسابات بعد. استخدم زر استعادة الحسابات الأساسية أعلاه.</div></td></tr>
        <?php endif; ?>
    </tbody></table></div><div class="pagination" data-table-pagination="accountsTable"></div>
</section>
<div class="modal-backdrop" id="createAccount">
    <div class="modal account-create-modal">
        <div class="modal-header"><h2>إضافة حساب جديد</h2><button class="close-modal" type="button" data-close-modal aria-label="إغلاق">×</button></div>
        <div class="modal-body">
            <form method="post" class="form-grid" id="createAccountForm">
                <?= csrf_field() ?><input type="hidden" name="action" value="create_account">
                <label><span>رمز الحساب</span><input type="text" id="newAccountCodePreview" value="<?= e((string) ($nextAccountCodes[(int) ($types[0]['id'] ?? 0)] ?? '')) ?>" readonly></label>
                <label><span>اسم الحساب</span><input type="text" name="name" required autofocus></label>
                <label><span>نوع الحساب</span><select name="account_type_id" id="newAccountType" required><?php foreach ($types as $type): ?><option value="<?= e((string) $type['id']) ?>"><?= e(account_type_form_label($type)) ?></option><?php endforeach; ?></select></label>
                <label><span>الحساب الأب</span><select name="parent_id"><option value="">حساب رئيسي</option><?php foreach ($accounts as $account): ?><?php if ($account['status'] === 'active'): ?><option value="<?= e((string) $account['id']) ?>" data-account-type="<?= e((string) $account['account_type_id']) ?>"><?= e($account['code'] . ' - ' . $account['name']) ?></option><?php endif; ?><?php endforeach; ?></select></label>
                <p class="muted full">يتم تكوين رمز الحساب تلقائياً عند الحفظ. الحساب الفرعي يجب أن يتبع نوع الحساب الأب نفسه.</p>
                <div class="form-actions"><button class="btn btn-primary" type="submit">حفظ الحساب</button><button class="btn btn-light" type="button" data-close-modal>إلغاء</button></div>
            </form>
        </div>
    </div>
</div>
<?php foreach ($accounts as $account): ?>
<?php if (user_cashbox_account_metadata_from_code((string) $account['code'])) { continue; } ?>
<div class="modal-backdrop" id="editAccount<?= e((string) $account['id']) ?>"><div class="modal"><div class="modal-header"><h2>تعديل الحساب</h2><button class="close-modal" type="button" data-close-modal>×</button></div><div class="modal-body"><form method="post" class="form-grid"><?= csrf_field() ?><input type="hidden" name="action" value="update_account"><input type="hidden" name="account_id" value="<?= e((string) $account['id']) ?>"><label><span>رمز الحساب</span><input type="text" value="<?= e($account['code']) ?>" readonly></label><label><span>اسم الحساب</span><input type="text" name="name" value="<?= e($account['name']) ?>" required></label><label><span>نوع الحساب</span><input type="text" value="<?= e($account['type_name']) ?>" readonly></label><label><span>الحساب الأب</span><select name="parent_id"><option value="">حساب رئيسي</option><?php foreach ($accounts as $parent): ?><?php if ((int) $parent['id'] !== (int) $account['id'] && (int) $parent['account_type_id'] === (int) $account['account_type_id']): ?><option value="<?= e((string) $parent['id']) ?>" <?= (int) $parent['id'] === (int) $account['parent_id'] ? 'selected' : '' ?>><?= e($parent['code'] . ' - ' . $parent['name']) ?></option><?php endif; ?><?php endforeach; ?></select></label><label><span>الحالة</span><select name="status"><option value="active" <?= $account['status'] === 'active' ? 'selected' : '' ?>>نشط</option><option value="inactive" <?= $account['status'] === 'inactive' ? 'selected' : '' ?>>معطل</option></select></label><div class="form-actions"><button class="btn btn-primary" type="submit">حفظ التعديل</button><button class="btn btn-light" type="button" data-close-modal>إلغاء</button></div></form></div></div></div>
<?php endforeach; ?>
<script>
document.addEventListener('DOMContentLoaded', () => {
    const codes = <?= json_encode($nextAccountCodes, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?>;
    const type = document.getElementById('newAccountType');
    const preview = document.getElementById('newAccountCodePreview');
    const parent = document.querySelector('#createAccountForm select[name="parent_id"]');
    if (!type || !preview || !parent) return;
    const sync = () => {
        preview.value = codes[type.value] || '';
        Array.from(parent.options).forEach((option) => {
            if (!option.value) return;
            option.hidden = option.dataset.accountType !== type.value;
            option.disabled = option.hidden;
        });
        if (parent.selectedOptions[0]?.disabled) parent.value = '';
    };
    type?.addEventListener('change', sync);
    sync();
});
</script>
<?php include BASE_PATH . '/includes/footer.php'; ?>
