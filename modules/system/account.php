<?php
require_once __DIR__ . '/../../core/bootstrap.php';
require_login();

$pageTitle = 'إعدادات الحساب';
$activePage = 'system';
$breadcrumb = ['إدارة النظام', 'إعدادات الحساب'];

if (!$pdo instanceof PDO) {
    include BASE_PATH . '/includes/header.php';
    include BASE_PATH . '/includes/footer.php';
    exit;
}

$user = current_user($pdo);
if (!$user) {
    redirect('login.php');
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    require_csrf();

    try {
        $old = $user;
        $name = clean_string($_POST['name'] ?? '');
        $email = clean_string($_POST['email'] ?? '');
        $password = (string) ($_POST['password'] ?? '');

        if ($name === '' || $email === '') {
            throw new RuntimeException('الاسم والبريد مطلوبان.');
        }

        if ($password !== '') {
            if (mb_strlen($password) < 6) {
                throw new RuntimeException('كلمة المرور يجب أن تكون 6 أحرف على الأقل.');
            }
            $statement = $pdo->prepare("UPDATE users SET name = ?, email = ?, password_hash = ?, updated_at = NOW() WHERE id = ?");
            $statement->execute([$name, $email, password_hash($password, PASSWORD_DEFAULT), (int) $user['id']]);
        } else {
            $statement = $pdo->prepare("UPDATE users SET name = ?, email = ?, updated_at = NOW() WHERE id = ?");
            $statement->execute([$name, $email, (int) $user['id']]);
        }

        log_audit($pdo, 'update_account', 'users', (int) $user['id'], $old, ['name' => $name, 'email' => $email]);
        set_flash('success', 'تم تحديث إعدادات الحساب بنجاح.');
        redirect('modules/system/account.php');
    } catch (Throwable $exception) {
        set_flash('danger', safe_exception_message($exception));
        redirect('modules/system/account.php');
    }
}

$user = current_user($pdo);

include BASE_PATH . '/includes/header.php';
?>
<section class="card account-settings-card">
    <div class="card-header">
        <h2>بيانات الحساب</h2>
    </div>
    <form method="post" class="form-grid">
        <?= csrf_field() ?>
        <label><span>الاسم</span><input type="text" name="name" value="<?= e($user['name'] ?? '') ?>" required></label>
        <label><span>اسم المستخدم</span><input type="text" value="<?= e($user['username'] ?? '') ?>" readonly></label>
        <label><span>البريد</span><input type="email" name="email" value="<?= e($user['email'] ?? '') ?>" required></label>
        <label><span>الدور</span><input type="text" value="<?= e($user['role_name'] ?? '-') ?>" readonly></label>
        <label class="full"><span>كلمة مرور جديدة</span><input type="password" name="password" autocomplete="new-password" placeholder="اتركها فارغة إذا لا تريد تغييرها"></label>
        <div class="form-actions">
            <button class="btn btn-primary" type="submit">حفظ التغييرات</button>
            <a class="btn btn-light" href="<?= url('dashboard.php') ?>">رجوع</a>
        </div>
    </form>
</section>
<?php include BASE_PATH . '/includes/footer.php'; ?>
