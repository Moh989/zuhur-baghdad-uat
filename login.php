<?php
require_once __DIR__ . '/core/bootstrap.php';

if (is_logged_in()) {
    redirect(is_developer_account() ? 'modules/developer/index.php' : 'dashboard.php');
}

$pageTitle = 'تسجيل الدخول';
$isAuthPage = true;
$schoolSystemName = school_system_name($pdo instanceof PDO ? $pdo : null);

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    try {
        require_csrf();

        if (!$pdo instanceof PDO) {
            set_flash('danger', $databaseError ?: 'لا يوجد اتصال بقاعدة البيانات.');
            redirect('login.php');
        }
        $login = clean_string($_POST['login'] ?? '');
        $password = (string) ($_POST['password'] ?? '');

        $remaining = login_rate_limit_remaining($pdo, $login);
        if ($remaining > 0) {
            set_flash('danger', 'تم إيقاف محاولات الدخول مؤقتاً للحماية. حاول مرة أخرى بعد ' . max(1, (int) ceil($remaining / 60)) . ' دقيقة.');
            redirect('login.php');
        }

        if (attempt_login($pdo, $login, $password)) {
            set_flash('success', 'مرحباً بك في نظام ' . $schoolSystemName . '.');
            if (developer_session_is_authorized($pdo)) {
                redirect('modules/developer/index.php');
            }
            if (developer_maintenance_enabled($pdo)) {
                redirect('maintenance.php');
            }
            redirect('dashboard.php');
        }

        $remaining = login_rate_limit_remaining($pdo, $login);
        set_flash('danger', $remaining > 0
            ? 'تم إيقاف محاولات الدخول مؤقتاً للحماية. حاول مرة أخرى بعد 15 دقيقة.'
            : 'بيانات الدخول غير صحيحة أو أن الحساب غير نشط.');
        redirect('login.php');
    } catch (Throwable $loginException) {
        foreach ([
            'user_id',
            'role_id',
            'role_slug',
            'is_developer',
            'permissions',
            'denied_permissions',
            'login_started_at',
            'last_activity_at',
            'dashboard_entry_animation',
        ] as $sessionKey) {
            unset($_SESSION[$sessionKey]);
        }

        $reference = app_error_reference();
        app_log_throwable($loginException, $reference);
        set_flash(
            'danger',
            'تعذر إكمال تسجيل الدخول بسبب عدم توافق بنية قاعدة البيانات. رقم المتابعة: ' . $reference
        );
        redirect('login.php');
    }
}

include __DIR__ . '/includes/header.php';
?>
<main class="auth-layout">
    <section class="login-card">
        <div class="login-brand">
            <img src="<?= e(school_logo_url($pdo instanceof PDO ? $pdo : null)) ?>" alt="شعار <?= e($schoolSystemName) ?>">
            <div>
                <h1><?= e($schoolSystemName) ?></h1>
                <p>نظام الإدارة المالية والإدارية</p>
            </div>
        </div>
        <?php if ($databaseError): ?>
            <div class="alert alert-danger"><?= e($databaseError) ?></div>
        <?php endif; ?>
        <form method="post" class="form-grid">
            <?= csrf_field() ?>
            <label>
                <span>اسم المستخدم أو البريد</span>
                <input type="text" name="login" autocomplete="username" required autofocus>
            </label>
            <label>
                <span>كلمة المرور</span>
                <input type="password" name="password" autocomplete="current-password" required>
            </label>
            <button class="btn btn-primary btn-block" type="submit">دخول إلى النظام</button>
        </form>
        <div class="login-hint">
            <span>في حال نسيت كلمة المرور:</span>
            <strong>تواصل مع الادارة</strong>
            <span>/</span>
            <strong>......</strong>
        </div>
    </section>
</main>
<?php include __DIR__ . '/includes/footer.php'; ?>
