<?php
require_once __DIR__ . '/../../core/bootstrap.php';
require_login();
require_system_administrator();
require_permission('users.manage');

$pageTitle = 'المستخدمون والصلاحيات';
$activePage = 'system';
$breadcrumb = ['إدارة النظام', 'المستخدمون والصلاحيات'];

if (!$pdo instanceof PDO) {
    include BASE_PATH . '/includes/header.php';
    include BASE_PATH . '/includes/footer.php';
    exit;
}

function permissions_grouped_by_module(array $permissions): array
{
    $groups = [];
    foreach ($permissions as $permission) {
        $groups[(string) $permission['module']][] = $permission;
    }

    return $groups;
}

function posted_school_assignment_ids(): array
{
    $raw = $_POST['assigned_school_ids'] ?? [];
    if (!is_array($raw)) {
        $raw = [$raw];
    }

    return array_values(array_unique(array_filter(array_map('intval', $raw), static fn(int $id): bool => $id > 0)));
}

function users_management_is_global_account(array $user): bool
{
    $roleSlug = strtolower(trim((string) ($user['role_slug'] ?? '')));
    $username = strtoupper(trim((string) ($user['username'] ?? '')));
    $roleId = (int) ($user['role_id'] ?? 0);

    return $roleId === 1
        || in_array($roleSlug, ['super_admin', 'admin', 'system_admin', 'administrator'], true)
        || $username === 'ADMIN';
}

function users_management_active_administrators(PDO $pdo, int $excludeUserId = 0): int
{
    $params = [];
    $exclude = '';
    if ($excludeUserId > 0) {
        $exclude = ' AND users.id <> ?';
        $params[] = $excludeUserId;
    }

    return (int) fetch_value(
        $pdo,
        "SELECT COUNT(*)
         FROM users
         INNER JOIN roles ON roles.id = users.role_id
         WHERE users.deleted_at IS NULL
           AND users.status = 'active'
           AND users.is_hidden = 0
           {$exclude}
           AND (
               users.role_id = 1
               OR LOWER(roles.slug) IN ('super_admin', 'admin', 'system_admin', 'administrator')
               OR UPPER(users.username) = 'ADMIN'
           )",
        $params,
        0
    );
}

function sync_user_school_assignments(PDO $pdo, int $userId, array $schoolIds): void
{
    $schoolIds = array_values(array_unique(array_filter(array_map('intval', $schoolIds), static fn(int $id): bool => $id > 0)));
    if (!database_table_exists($pdo, 'user_school_assignments')) {
        throw new RuntimeException('تحديث قاعدة بيانات تخصيص المدارس غير مكتمل.');
    }

    $targetUser = fetch_one(
        $pdo,
        "SELECT users.id, users.role_id, users.username, roles.slug AS role_slug
         FROM users
         INNER JOIN roles ON roles.id = users.role_id
         WHERE users.id = ? AND users.deleted_at IS NULL
         LIMIT 1",
        [$userId]
    );
    if (!$targetUser) {
        throw new RuntimeException('المستخدم المطلوب غير موجود.');
    }

    // Only administrator accounts are global; every other user is restricted to selected schools.
    if (users_management_is_global_account($targetUser)) {
        $schoolIds = [];
    }

    if ($schoolIds) {
        $placeholders = implode(',', array_fill(0, count($schoolIds), '?'));
        $validCount = (int) fetch_value(
            $pdo,
            "SELECT COUNT(*)
             FROM schools
             WHERE deleted_at IS NULL
               AND id IN ({$placeholders})",
            $schoolIds,
            0
        );
        if ($validCount !== count($schoolIds)) {
            throw new RuntimeException('توجد مدرسة غير صحيحة ضمن الاختيار.');
        }

    }

    $pdo->prepare("DELETE FROM user_school_assignments WHERE user_id = ?")->execute([$userId]);
    if ($schoolIds) {
        $insert = $pdo->prepare("INSERT INTO user_school_assignments (user_id, school_id, created_at) VALUES (?, ?, NOW())");
        foreach ($schoolIds as $schoolId) {
            $insert->execute([$userId, $schoolId]);
        }
    }

    $pdo->prepare("UPDATE users SET assigned_school_id = NULL, updated_at = NOW() WHERE id = ?")
        ->execute([$userId]);
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    require_csrf();
    $action = $_POST['action'] ?? '';

    try {
        if ($action === 'create_user') {
            $password = (string) ($_POST['password'] ?? '');
            if (strlen($password) < 6) {
                throw new RuntimeException('كلمة المرور يجب أن لا تقل عن 6 أحرف.');
            }

            $name = clean_string($_POST['name'] ?? '');
            $username = clean_string($_POST['username'] ?? '');
            $email = clean_string($_POST['email'] ?? '');
            $email = $email !== '' ? $email : null;
            $roleId = (int) ($_POST['role_id'] ?? 0);
            $status = in_array($_POST['status'] ?? '', ['active', 'inactive', 'suspended'], true)
                ? (string) $_POST['status']
                : 'active';
            if ($name === '' || $username === '') {
                throw new RuntimeException('اسم المستخدم واسم الدخول مطلوبان.');
            }
            if (mb_strlen($name) > 160 || mb_strlen($username) > 80) {
                throw new RuntimeException('الاسم أو اسم الدخول أطول من الحد المسموح.');
            }
            if ($email !== null && !filter_var($email, FILTER_VALIDATE_EMAIL)) {
                throw new RuntimeException('عنوان البريد الإلكتروني غير صحيح.');
            }
            $selectedRole = fetch_one($pdo, "SELECT id, slug AS role_slug FROM roles WHERE id = ? AND deleted_at IS NULL AND slug <> 'developer'", [$roleId]);
            if (!$selectedRole) {
                throw new RuntimeException('نوع الحساب المختار غير موجود.');
            }
            if ((int) fetch_value($pdo, "SELECT COUNT(*) FROM users WHERE username = ?", [$username], 0) > 0) {
                throw new RuntimeException('اسم الدخول مستخدم مسبقاً، اختر اسماً آخر.');
            }
            if ($email !== null && (int) fetch_value($pdo, "SELECT COUNT(*) FROM users WHERE email = ?", [$email], 0) > 0) {
                throw new RuntimeException('البريد الإلكتروني مستخدم مسبقاً.');
            }

            $assignedSchoolIds = posted_school_assignment_ids();
            if (!users_management_is_global_account(array_merge($selectedRole, ['role_id' => $roleId, 'username' => $username])) && !$assignedSchoolIds) {
                throw new RuntimeException('اختر مدرسة واحدة على الأقل لهذا الحساب.');
            }
            $pdo->beginTransaction();
            $pdo->prepare(
                "INSERT INTO users (role_id, assigned_school_id, name, username, email, password_hash, status, created_at)
                 VALUES (?, ?, ?, ?, ?, ?, ?, NOW())"
            )->execute([
                $roleId,
                null,
                $name,
                $username,
                $email,
                password_hash($password, PASSWORD_DEFAULT),
                $status,
            ]);
            $newUserId = (int) $pdo->lastInsertId();
            $cashboxId = ensure_user_cashbox($pdo, $newUserId, 'cash', (int) ($_SESSION['user_id'] ?? 0));
            $posCashboxId = ensure_user_cashbox($pdo, $newUserId, 'pos', (int) ($_SESSION['user_id'] ?? 0));
            if ($cashboxId <= 0 || $posCashboxId <= 0) {
                throw new RuntimeException('تحديث قاعدة بيانات صناديق المستخدمين غير مكتمل.');
            }
            if ($status !== 'active') {
                $pdo->prepare("UPDATE user_cashboxes SET status = 'inactive', updated_at = NOW() WHERE user_id = ?")
                    ->execute([$newUserId]);
            }
            sync_user_school_assignments($pdo, $newUserId, $assignedSchoolIds);
            $savedSchoolIds = cashbox_assigned_school_ids_for_user($pdo, $newUserId);
            log_audit($pdo, 'create', 'users', $newUserId, null, [
                'username' => $username,
                'assigned_school_ids' => $savedSchoolIds,
                'cashbox_id' => $cashboxId,
                'pos_cashbox_id' => $posCashboxId,
            ]);
            $pdo->commit();
            set_flash('success', 'تم إنشاء المستخدم.');
        }

        if (in_array($action, ['update_user', 'update_user_role'], true)) {
            $user = fetch_one(
                $pdo,
                "SELECT users.*, roles.slug AS role_slug
                 FROM users
                 INNER JOIN roles ON roles.id = users.role_id
                 WHERE users.id = ? AND users.deleted_at IS NULL",
                [(int) ($_POST['user_id'] ?? 0)]
            );
            if (!$user) {
                throw new RuntimeException('المستخدم غير موجود.');
            }
            if ((int) ($user['is_protected'] ?? 0) === 1) {
                throw new RuntimeException('هذا حساب نظام محمي ولا يمكن تعديله.');
            }

            $name = clean_string($_POST['name'] ?? $user['name']);
            $username = clean_string($_POST['username'] ?? $user['username']);
            $email = clean_string($_POST['email'] ?? ($user['email'] ?? ''));
            $email = $email !== '' ? $email : null;
            $password = (string) ($_POST['password'] ?? '');
            $newRoleId = (int) ($_POST['role_id'] ?? 0);
            $newStatus = in_array($_POST['status'] ?? '', ['active', 'inactive', 'suspended'], true)
                ? (string) $_POST['status']
                : 'active';
            if ($name === '' || $username === '') {
                throw new RuntimeException('الاسم واسم المستخدم مطلوبان.');
            }
            if (mb_strlen($name) > 160 || mb_strlen($username) > 80) {
                throw new RuntimeException('الاسم أو اسم المستخدم أطول من الحد المسموح.');
            }
            if ($email !== null && !filter_var($email, FILTER_VALIDATE_EMAIL)) {
                throw new RuntimeException('عنوان البريد الإلكتروني غير صحيح.');
            }
            if ($password !== '' && strlen($password) < 6) {
                throw new RuntimeException('كلمة المرور الجديدة يجب أن لا تقل عن 6 أحرف.');
            }
            $selectedRole = fetch_one($pdo, "SELECT id, slug AS role_slug FROM roles WHERE id = ? AND deleted_at IS NULL AND slug <> 'developer'", [$newRoleId]);
            if (!$selectedRole) {
                throw new RuntimeException('نوع الحساب المختار غير موجود.');
            }
            if ((int) fetch_value($pdo, "SELECT COUNT(*) FROM users WHERE username = ? AND id <> ?", [$username, (int) $user['id']], 0) > 0) {
                throw new RuntimeException('اسم الدخول مستخدم مسبقاً، اختر اسماً آخر.');
            }
            if ($email !== null && (int) fetch_value($pdo, "SELECT COUNT(*) FROM users WHERE email = ? AND id <> ?", [$email, (int) $user['id']], 0) > 0) {
                throw new RuntimeException('البريد الإلكتروني مستخدم مسبقاً.');
            }

            $assignedSchoolIds = posted_school_assignment_ids();
            $updatedAccount = array_merge($selectedRole, ['role_id' => $newRoleId, 'username' => $username]);
            $willBeGlobal = users_management_is_global_account($updatedAccount);
            if (!$willBeGlobal && !$assignedSchoolIds) {
                throw new RuntimeException('اختر مدرسة واحدة على الأقل لهذا الحساب.');
            }
            if ((int) $user['id'] === (int) ($_SESSION['user_id'] ?? 0)
                && (!$willBeGlobal || $newStatus !== 'active')) {
                throw new RuntimeException('لا يمكنك سحب صلاحية الإدارة أو تعطيل الحساب الذي تعمل منه حالياً.');
            }
            if (users_management_is_global_account($user)
                && (!$willBeGlobal || $newStatus !== 'active')
                && users_management_active_administrators($pdo, (int) $user['id']) === 0) {
                throw new RuntimeException('لا يمكن تعديل آخر حساب مدير نظام فعال.');
            }

            $oldSchoolIds = cashbox_assigned_school_ids_for_user($pdo, (int) $user['id']);
            $pdo->beginTransaction();
            $pdo->prepare(
                "UPDATE users
                 SET name = ?, username = ?, email = ?, role_id = ?, status = ?, updated_at = NOW()
                 WHERE id = ?"
            )->execute([$name, $username, $email, $newRoleId, $newStatus, (int) $user['id']]);
            if ($password !== '') {
                $pdo->prepare("UPDATE users SET password_hash = ?, updated_at = NOW() WHERE id = ?")
                    ->execute([password_hash($password, PASSWORD_DEFAULT), (int) $user['id']]);
            }
            $cashboxId = ensure_user_cashbox($pdo, (int) $user['id'], 'cash', (int) ($_SESSION['user_id'] ?? 0));
            $posCashboxId = ensure_user_cashbox($pdo, (int) $user['id'], 'pos', (int) ($_SESSION['user_id'] ?? 0));
            if ($cashboxId <= 0 || $posCashboxId <= 0) {
                throw new RuntimeException('تحديث قاعدة بيانات صناديق المستخدمين غير مكتمل.');
            }
            if ($newStatus !== 'active') {
                $pdo->prepare("UPDATE user_cashboxes SET status = 'inactive', updated_at = NOW() WHERE user_id = ?")
                    ->execute([(int) $user['id']]);
            }
            sync_user_school_assignments($pdo, (int) $user['id'], $assignedSchoolIds);
            $savedSchoolIds = cashbox_assigned_school_ids_for_user($pdo, (int) $user['id']);
            log_audit($pdo, 'update_user', 'users', (int) $user['id'], [
                'name' => $user['name'],
                'username' => $user['username'],
                'email' => $user['email'],
                'role_id' => $user['role_id'],
                'status' => $user['status'],
                'assigned_school_ids' => $oldSchoolIds,
            ], [
                'name' => $name,
                'username' => $username,
                'email' => $email,
                'role_id' => $newRoleId,
                'assigned_school_ids' => $savedSchoolIds,
                'status' => $newStatus,
                'password_changed' => $password !== '',
                'cashbox_id' => $cashboxId,
                'pos_cashbox_id' => $posCashboxId,
            ]);
            $pdo->commit();
            set_flash('success', 'تم تحديث بيانات المستخدم وصلاحيات المدارس بنجاح.');
        }

        if ($action === 'delete_user') {
            $userId = (int) ($_POST['user_id'] ?? 0);
            $user = fetch_one(
                $pdo,
                "SELECT users.*, roles.slug AS role_slug
                 FROM users
                 INNER JOIN roles ON roles.id = users.role_id
                 WHERE users.id = ? AND users.deleted_at IS NULL",
                [$userId]
            );
            if (!$user) {
                throw new RuntimeException('المستخدم غير موجود أو محذوف مسبقاً.');
            }
            if ((int) ($user['is_protected'] ?? 0) === 1 || (int) ($user['is_developer'] ?? 0) === 1) {
                throw new RuntimeException('هذا حساب نظام محمي ولا يمكن حذفه.');
            }
            if ($userId === (int) ($_SESSION['user_id'] ?? 0)) {
                throw new RuntimeException('لا يمكنك حذف الحساب الذي تعمل منه حالياً.');
            }
            if (users_management_is_global_account($user)
                && users_management_active_administrators($pdo, $userId) === 0) {
                throw new RuntimeException('لا يمكن حذف آخر حساب مدير نظام فعال.');
            }

            $cashBalance = cashbox_user_balance($pdo, $userId, 'cash');
            $posBalance = cashbox_user_balance($pdo, $userId, 'pos');
            if (abs($cashBalance) > 0.001 || abs($posBalance) > 0.001) {
                throw new RuntimeException(
                    'لا يمكن حذف المستخدم قبل تصفية صندوقه. رصيد النقد: '
                    . money_iqd($cashBalance) . '، ورصيد POS: ' . money_iqd($posBalance) . '.'
                );
            }

            $pdo->beginTransaction();
            $deletedUsername = 'deleted_' . $userId . '_' . date('YmdHis') . '_'
                . mb_substr((string) $user['username'], 0, 30);
            $pdo->prepare(
                "UPDATE users
                 SET username = ?, email = NULL, status = 'inactive', deleted_at = NOW(), updated_at = NOW()
                 WHERE id = ?"
            )->execute([$deletedUsername, $userId]);
            if (database_table_exists($pdo, 'user_school_assignments')) {
                $pdo->prepare("DELETE FROM user_school_assignments WHERE user_id = ?")->execute([$userId]);
            }
            if (database_table_exists($pdo, 'user_permissions')) {
                $pdo->prepare("DELETE FROM user_permissions WHERE user_id = ?")->execute([$userId]);
            }
            if (database_table_exists($pdo, 'user_cashboxes')) {
                $pdo->prepare("UPDATE user_cashboxes SET status = 'inactive', updated_at = NOW() WHERE user_id = ?")
                    ->execute([$userId]);
            }
            log_audit($pdo, 'delete_user', 'users', $userId, [
                'name' => $user['name'],
                'username' => $user['username'],
                'email' => $user['email'],
                'role_id' => $user['role_id'],
                'status' => $user['status'],
                'cash_balance' => $cashBalance,
                'pos_balance' => $posBalance,
            ], [
                'status' => 'inactive',
                'deleted_at' => date('Y-m-d H:i:s'),
                'soft_delete' => true,
            ]);
            $pdo->commit();
            set_flash('success', 'تم حذف المستخدم مع الاحتفاظ بسجلاته السابقة.');
        }

        if ($action === 'toggle_user') {
            $user = fetch_one($pdo, "SELECT * FROM users WHERE id = ? AND deleted_at IS NULL", [(int) $_POST['user_id']]);
            if (!$user) {
                throw new RuntimeException('المستخدم غير موجود.');
            }
            if ((int) ($user['is_protected'] ?? 0) === 1) {
                throw new RuntimeException('هذا حساب نظام محمي ولا يمكن تعطيله.');
            }
            $newStatus = $user['status'] === 'active' ? 'inactive' : 'active';
            $pdo->prepare("UPDATE users SET status = ?, updated_at = NOW() WHERE id = ?")->execute([$newStatus, (int) $user['id']]);
            log_audit($pdo, 'toggle_user_status', 'users', (int) $user['id'], ['status' => $user['status']], ['status' => $newStatus]);
            set_flash('success', 'تم تحديث حالة المستخدم.');
        }

        if ($action === 'update_role_permissions') {
            $roleId = (int) ($_POST['role_id'] ?? 0);
            $selected = array_values(array_unique(array_map('intval', (array) ($_POST['permission_ids'] ?? []))));
            if (!$roleId) {
                throw new RuntimeException('اختر نوع الحساب.');
            }
            if ((string) fetch_value($pdo, 'SELECT slug FROM roles WHERE id = ?', [$roleId], '') === 'developer') {
                throw new RuntimeException('صلاحيات دور المطور محمية ولا يمكن تعديلها.');
            }

            $pdo->beginTransaction();
            $old = fetch_all($pdo, "SELECT permission_id FROM role_permissions WHERE role_id = ?", [$roleId]);
            $pdo->prepare("DELETE FROM role_permissions WHERE role_id = ?")->execute([$roleId]);
            $insert = $pdo->prepare("INSERT IGNORE INTO role_permissions (role_id, permission_id, created_at) VALUES (?, ?, NOW())");
            foreach ($selected as $permissionId) {
                $insert->execute([$roleId, $permissionId]);
            }
            log_audit($pdo, 'update_role_permissions', 'roles', $roleId, $old, ['permission_ids' => $selected]);
            $pdo->commit();
            set_flash('success', 'تم تحديث الصلاحيات المحددة لنوع الحساب.');
        }

        if ($action === 'update_user_permissions') {
            $userId = (int) ($_POST['user_id'] ?? 0);
            $states = (array) ($_POST['permission_state'] ?? []);
            $target = fetch_one($pdo, "SELECT users.*, roles.slug AS role_slug FROM users INNER JOIN roles ON roles.id = users.role_id WHERE users.id = ? AND users.deleted_at IS NULL", [$userId]);
            if (!$target) {
                throw new RuntimeException('المستخدم غير موجود.');
            }
            if ((int) ($target['is_protected'] ?? 0) === 1) {
                throw new RuntimeException('صلاحيات حساب المطور مطلقة ومحمية.');
            }

            $pdo->beginTransaction();
            $old = fetch_all($pdo, "SELECT permission_id, allowed FROM user_permissions WHERE user_id = ?", [$userId]);
            $pdo->prepare("DELETE FROM user_permissions WHERE user_id = ?")->execute([$userId]);
            $insert = $pdo->prepare("INSERT INTO user_permissions (user_id, permission_id, allowed, created_at) VALUES (?, ?, ?, NOW())");
            foreach ($states as $permissionId => $state) {
                if (!in_array($state, ['allow', 'deny'], true)) {
                    continue;
                }
                $insert->execute([$userId, (int) $permissionId, $state === 'allow' ? 1 : 0]);
            }
            log_audit($pdo, 'update_user_permissions', 'users', $userId, $old, ['states' => $states]);
            $pdo->commit();
            set_flash('success', 'تم حفظ الصلاحيات المخصصة للمستخدم.');
        }
    } catch (Throwable $exception) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        if ($exception instanceof PDOException) {
            $reference = app_error_reference();
            app_log_throwable($exception, $reference);
            set_flash('danger', 'تعذر حفظ الحساب أو ربط المدارس. رقم المتابعة: ' . $reference);
        } else {
            set_flash('danger', 'تعذر تنفيذ العملية: ' . ($exception->getMessage() ?: 'حدث خطأ غير متوقع أثناء تنفيذ العملية.'));
        }
    }

    refresh_session_permissions($pdo);
    redirect('modules/system/users.php');
}

$roles = fetch_all($pdo, "SELECT * FROM roles WHERE deleted_at IS NULL AND slug <> 'developer' ORDER BY id");
$schools = fetch_all($pdo, "SELECT id, name FROM schools WHERE deleted_at IS NULL AND status = 'active' ORDER BY sort_order, name");
$users = fetch_all(
    $pdo,
    "SELECT users.*, roles.name AS role_name, roles.slug AS role_slug,
            user_cashboxes.id AS cashbox_id, user_cashboxes.name AS cashbox_name,
            pos_cashboxes.id AS pos_cashbox_id, pos_cashboxes.name AS pos_cashbox_name
     FROM users
     INNER JOIN roles ON roles.id = users.role_id
     LEFT JOIN user_cashboxes ON user_cashboxes.user_id = users.id
        AND user_cashboxes.cashbox_type = 'cash'
        AND user_cashboxes.status = 'active'
        AND user_cashboxes.deleted_at IS NULL
     LEFT JOIN user_cashboxes AS pos_cashboxes ON pos_cashboxes.user_id = users.id
        AND pos_cashboxes.cashbox_type = 'pos'
        AND pos_cashboxes.status = 'active'
        AND pos_cashboxes.deleted_at IS NULL
     WHERE users.deleted_at IS NULL AND users.is_hidden = 0
     ORDER BY users.id DESC"
);
$schoolAssignmentsTableReady = database_table_exists($pdo, 'user_school_assignments');
$schoolAssignmentRows = $schoolAssignmentsTableReady
    ? fetch_all(
        $pdo,
        "SELECT user_school_assignments.user_id, user_school_assignments.school_id, schools.name AS school_name,
                users.username, users.role_id, roles.slug AS role_slug
         FROM user_school_assignments
         INNER JOIN schools ON schools.id = user_school_assignments.school_id
         INNER JOIN users ON users.id = user_school_assignments.user_id AND users.deleted_at IS NULL AND users.is_hidden = 0
         INNER JOIN roles ON roles.id = users.role_id
         ORDER BY schools.sort_order, schools.name"
    )
    : [];
$assignedSchoolIdsByUser = [];
$assignedSchoolNamesByUser = [];
foreach ($schoolAssignmentRows as $assignment) {
    if (users_management_is_global_account($assignment)) {
        continue;
    }
    $userId = (int) $assignment['user_id'];
    $schoolId = (int) $assignment['school_id'];
    $assignedSchoolIdsByUser[$userId][] = $schoolId;
    $assignedSchoolNamesByUser[$userId][] = (string) $assignment['school_name'];
}
$availableSchoolsForCreate = $schools;
$permissions = fetch_all(
    $pdo,
    "SELECT *
     FROM permissions
     WHERE deleted_at IS NULL
     ORDER BY FIELD(module, 'dashboard','students','hr','payments','installments','vouchers','reports','system','general'), id"
);
$permissionsByModule = permissions_grouped_by_module($permissions);

$rolePermissionRows = fetch_all($pdo, "SELECT role_id, permission_id FROM role_permissions");
$rolePermissions = [];
foreach ($rolePermissionRows as $row) {
    $rolePermissions[(int) $row['role_id']][(int) $row['permission_id']] = true;
}

$userPermissionRows = fetch_all($pdo, "SELECT user_id, permission_id, allowed FROM user_permissions");
$userPermissions = [];
foreach ($userPermissionRows as $row) {
    $userPermissions[(int) $row['user_id']][(int) $row['permission_id']] = (int) $row['allowed'];
}

$permissionCount = count($permissions);

include BASE_PATH . '/includes/header.php';
?>
<section class="permissions-hero">
    <div>
        <h2>الصلاحيات والحسابات</h2>
        <p>حدد الصلاحيات الأساسية حسب نوع الحساب، ثم خصص أي مستخدم بمنح أو منع صلاحية محددة.</p>
    </div>
    <div class="permissions-hero-tools">
        <form method="post" action="<?= e(url('modules/system/export_users_transfer.php')) ?>">
            <?= csrf_field() ?>
            <button class="btn btn-primary" type="submit">تصدير المستخدمين للنقل</button>
        </form>
        <div class="permissions-hero-stat">
            <span>عدد الصلاحيات</span>
            <strong><?= e((string) $permissionCount) ?></strong>
        </div>
    </div>
</section>

<section class="card">
    <div class="card-header"><h2>إضافة مستخدم</h2></div>
    <form method="post" class="form-grid">
        <?= csrf_field() ?><input type="hidden" name="action" value="create_user">
        <label><span>الاسم</span><input name="name" maxlength="160" required></label>
        <label><span>اسم المستخدم</span><input name="username" maxlength="80" required></label>
        <label><span>البريد</span><input type="email" name="email" maxlength="160"></label>
        <label><span>كلمة المرور</span><input type="password" name="password" minlength="6" required></label>
        <label><span>نوع الحساب</span><select name="role_id"><?php foreach ($roles as $role): ?><option value="<?= e((string) $role['id']) ?>"><?= e($role['name']) ?></option><?php endforeach; ?></select></label>
        <fieldset class="school-assignment-field full">
            <legend>المدارس المخصصة للحساب</legend>
            <?php if ($availableSchoolsForCreate): ?>
                <div class="school-assignment-grid">
                    <?php foreach ($availableSchoolsForCreate as $school): ?>
                        <label class="school-assignment-option">
                            <input type="checkbox" name="assigned_school_ids[]" value="<?= e((string) $school['id']) ?>">
                            <span><?= e($school['name']) ?></span>
                        </label>
                    <?php endforeach; ?>
                </div>
            <?php elseif (!$schools): ?>
                <div class="alert alert-info">لا توجد مدارس نشطة حالياً. أضف المدارس من <a href="<?= e(url('modules/system/schools.php')) ?>">إدارة المدارس والصفوف</a> أولاً.</div>
            <?php endif; ?>
            <small>ينشئ النظام صندوق نقد باسم المستخدم تلقائياً. يمكن تخصيص المدرسة نفسها لأكثر من مستخدم، ويشاهد كل مستخدم طلاب المدارس المحددة له فقط.</small>
        </fieldset>
        <label><span>الحالة</span><select name="status"><option value="active">نشط</option><option value="inactive">متوقف</option><option value="suspended">معلق</option></select></label>
        <div class="form-actions"><button class="btn btn-primary" type="submit">إضافة مستخدم</button></div>
    </form>
</section>

<section class="card">
    <div class="card-header">
        <div>
            <h2>المستخدمون</h2>
            <p>التعديل والحذف متاحان لمدير النظام فقط، وتبقى السجلات المالية محفوظة بعد حذف الحساب.</p>
        </div>
    </div>
    <div class="table-responsive">
        <table class="table users-management-table" id="usersTable" data-table data-page-size="12">
            <thead><tr><th>المستخدم</th><th>نوع الحساب</th><th>المدارس</th><th>الصناديق</th><th>الحالة</th><th>آخر دخول</th><th>الإجراءات</th></tr></thead>
            <tbody>
            <?php foreach ($users as $user): ?>
                <?php
                $userSchoolIds = $assignedSchoolIdsByUser[(int) $user['id']] ?? [];
                $userSchoolNames = $assignedSchoolNamesByUser[(int) $user['id']] ?? [];
                $isProtectedUser = (int) ($user['is_protected'] ?? 0) === 1;
                ?>
                <tr>
                    <td>
                        <div class="user-directory-identity">
                            <span class="user-directory-avatar"><?= e(mb_substr((string) $user['name'], 0, 1)) ?></span>
                            <span><strong><?= e($user['name']) ?></strong><small><?= e($user['username']) ?><?= !empty($user['email']) ? ' · ' . e($user['email']) : '' ?></small></span>
                        </div>
                    </td>
                    <td><strong><?= e($user['role_name']) ?></strong></td>
                    <td>
                        <?php if (users_management_is_global_account($user)): ?>
                            <span class="badge info">وصول شامل</span>
                        <?php elseif ($userSchoolNames): ?>
                            <div class="user-school-tags"><?php foreach ($userSchoolNames as $schoolName): ?><span><?= e($schoolName) ?></span><?php endforeach; ?></div>
                        <?php else: ?>
                            <span class="muted">غير محددة</span>
                        <?php endif; ?>
                    </td>
                    <td><div class="user-cashbox-summary"><span><?= e($user['cashbox_name'] ?: 'صندوق النقد - ' . $user['name']) ?></span><span><?= e($user['pos_cashbox_name'] ?: 'صندوق POS - ' . $user['name']) ?></span></div></td>
                    <td><span class="badge <?= $user['status'] === 'active' ? 'success' : ($user['status'] === 'suspended' ? 'warning' : 'muted') ?>"><?= e(match ($user['status']) { 'active' => 'نشط', 'suspended' => 'معلق', default => 'متوقف' }) ?></span></td>
                    <td><span class="user-last-login"><?= e($user['last_login_at'] ?? 'لم يسجل الدخول') ?></span></td>
                    <td>
                        <div class="table-row-actions users-row-actions">
                            <button class="btn btn-light btn-sm" type="button" data-open-modal="editUserModal<?= e((string) $user['id']) ?>" <?= $isProtectedUser ? 'disabled' : '' ?>>تعديل</button>
                            <?php if (!$isProtectedUser && (int) $user['id'] !== (int) ($_SESSION['user_id'] ?? 0)): ?>
                                <form method="post" data-confirm="سيتم حذف حساب <?= e($user['name']) ?> مع إبقاء جميع حركاته وسجلاته المالية. هل تريد المتابعة؟">
                                    <?= csrf_field() ?>
                                    <input type="hidden" name="action" value="delete_user">
                                    <input type="hidden" name="user_id" value="<?= e((string) $user['id']) ?>">
                                    <button class="btn btn-danger btn-sm" type="submit">حذف</button>
                                </form>
                            <?php endif; ?>
                        </div>
                    </td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    </div>
    <div class="pagination" data-table-pagination="usersTable"></div>
</section>

<?php foreach ($users as $user): ?>
    <?php
    if ((int) ($user['is_protected'] ?? 0) === 1) {
        continue;
    }
    $userSchoolIds = $assignedSchoolIdsByUser[(int) $user['id']] ?? [];
    ?>
    <div class="modal-backdrop" id="editUserModal<?= e((string) $user['id']) ?>">
        <div class="modal user-edit-modal">
            <div class="modal-header">
                <div>
                    <h2>تعديل المستخدم</h2>
                    <p><?= e($user['name']) ?> · <?= e($user['username']) ?></p>
                </div>
                <button class="close-modal" type="button" data-close-modal aria-label="إغلاق">×</button>
            </div>
            <div class="modal-body">
                <form method="post" class="form-grid">
                    <?= csrf_field() ?>
                    <input type="hidden" name="action" value="update_user">
                    <input type="hidden" name="user_id" value="<?= e((string) $user['id']) ?>">
                    <label><span>الاسم</span><input name="name" maxlength="160" value="<?= e($user['name']) ?>" required></label>
                    <label><span>اسم المستخدم</span><input name="username" maxlength="80" value="<?= e($user['username']) ?>" required autocomplete="off"></label>
                    <label><span>البريد الإلكتروني</span><input type="email" name="email" maxlength="160" value="<?= e($user['email'] ?? '') ?>"></label>
                    <label><span>كلمة مرور جديدة</span><input type="password" name="password" minlength="6" placeholder="اتركها فارغة دون تغيير" autocomplete="new-password"></label>
                    <label><span>نوع الحساب</span>
                        <select name="role_id" required>
                            <?php foreach ($roles as $role): ?><option value="<?= e((string) $role['id']) ?>" <?= (int) $role['id'] === (int) $user['role_id'] ? 'selected' : '' ?>><?= e($role['name']) ?></option><?php endforeach; ?>
                        </select>
                    </label>
                    <label><span>الحالة</span>
                        <select name="status">
                            <option value="active" <?= $user['status'] === 'active' ? 'selected' : '' ?>>نشط</option>
                            <option value="inactive" <?= $user['status'] === 'inactive' ? 'selected' : '' ?>>متوقف</option>
                            <option value="suspended" <?= $user['status'] === 'suspended' ? 'selected' : '' ?>>معلق</option>
                        </select>
                    </label>
                    <fieldset class="school-assignment-field full">
                        <legend>المدارس المخصصة للحساب</legend>
                        <?php if (users_management_is_global_account($user)): ?>
                            <div class="alert alert-info">الحساب الحالي يملك وصولاً شاملاً. تُستخدم المدارس المحددة هنا فقط إذا غُيّر نوع الحساب إلى موظف.</div>
                        <?php endif; ?>
                        <div class="school-assignment-grid">
                            <?php foreach ($schools as $school): ?>
                                <label class="school-assignment-option">
                                    <input type="checkbox" name="assigned_school_ids[]" value="<?= e((string) $school['id']) ?>" <?= in_array((int) $school['id'], $userSchoolIds, true) ? 'checked' : '' ?>>
                                    <span><?= e($school['name']) ?></span>
                                </label>
                            <?php endforeach; ?>
                        </div>
                    </fieldset>
                    <div class="user-edit-cashboxes full">
                        <span><strong>الصندوق النقدي</strong><?= e($user['cashbox_name'] ?: 'صندوق النقد - ' . $user['name']) ?></span>
                        <span><strong>صندوق POS</strong><?= e($user['pos_cashbox_name'] ?: 'صندوق POS - ' . $user['name']) ?></span>
                    </div>
                    <div class="form-actions full">
                        <button class="btn btn-primary" type="submit">حفظ التعديلات</button>
                        <button class="btn btn-light" type="button" data-close-modal>إلغاء</button>
                    </div>
                </form>
            </div>
        </div>
    </div>
<?php endforeach; ?>

<section class="card">
    <div class="card-header"><h2>الصلاحيات المحددة حسب نوع الحساب</h2></div>
    <div class="permissions-role-list">
        <?php foreach ($roles as $role): ?>
            <details class="permission-panel">
                <summary>
                    <strong><?= e($role['name']) ?></strong>
                    <span><?= e($role['description'] ?? 'صلاحيات محددة حسب نوع الحساب') ?></span>
                </summary>
                <form method="post">
                    <?= csrf_field() ?><input type="hidden" name="action" value="update_role_permissions"><input type="hidden" name="role_id" value="<?= e((string) $role['id']) ?>">
                    <?php foreach ($permissionsByModule as $module => $modulePermissions): ?>
                        <div class="permission-module">
                            <h3><?= e(permission_module_label($module)) ?></h3>
                            <div class="permission-check-grid">
                                <?php foreach ($modulePermissions as $permission): ?>
                                    <label>
                                        <input type="checkbox" name="permission_ids[]" value="<?= e((string) $permission['id']) ?>" <?= !empty($rolePermissions[(int) $role['id']][(int) $permission['id']]) ? 'checked' : '' ?>>
                                        <span><?= e($permission['name']) ?></span>
                                    </label>
                                <?php endforeach; ?>
                            </div>
                        </div>
                    <?php endforeach; ?>
                    <div class="form-actions"><button class="btn btn-primary" type="submit">حفظ صلاحيات نوع الحساب</button></div>
                </form>
            </details>
        <?php endforeach; ?>
    </div>
</section>

<section class="card">
    <div class="card-header"><h2>صلاحيات مخصصة للمستخدمين</h2></div>
    <div class="permissions-user-list">
        <?php foreach ($users as $user): ?>
            <details class="permission-panel">
                <summary>
                    <strong><?= e($user['name']) ?></strong>
                    <span><?= e($user['role_name']) ?> - <?= e($user['username']) ?></span>
                </summary>
                <form method="post">
                    <?= csrf_field() ?><input type="hidden" name="action" value="update_user_permissions"><input type="hidden" name="user_id" value="<?= e((string) $user['id']) ?>">
                    <?php foreach ($permissionsByModule as $module => $modulePermissions): ?>
                        <div class="permission-module">
                            <h3><?= e(permission_module_label($module)) ?></h3>
                            <div class="permission-state-grid">
                                <?php foreach ($modulePermissions as $permission): ?>
                                    <?php
                                    $permissionId = (int) $permission['id'];
                                    $state = $userPermissions[(int) $user['id']][$permissionId] ?? null;
                                    ?>
                                    <label>
                                        <span><?= e($permission['name']) ?></span>
                                        <select name="permission_state[<?= e((string) $permissionId) ?>]">
                                            <option value="inherit" <?= $state === null ? 'selected' : '' ?>>وراثة من نوع الحساب</option>
                                            <option value="allow" <?= $state === 1 ? 'selected' : '' ?>>منح مخصص</option>
                                            <option value="deny" <?= $state === 0 ? 'selected' : '' ?>>منع مخصص</option>
                                        </select>
                                    </label>
                                <?php endforeach; ?>
                            </div>
                        </div>
                    <?php endforeach; ?>
                    <div class="form-actions"><button class="btn btn-primary" type="submit">حفظ الصلاحيات المخصصة</button></div>
                </form>
            </details>
        <?php endforeach; ?>
    </div>
</section>
<?php include BASE_PATH . '/includes/footer.php'; ?>
