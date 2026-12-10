<?php
require_once __DIR__ . '/../../core/bootstrap.php';
require_once BASE_PATH . '/includes/functions/operational_reset_functions.php';
require_developer_account();

if (!$pdo instanceof PDO) {
    exit;
}

$pageTitle = 'لوحة المطور';
$activePage = 'developer';
$breadcrumb = ['لوحة المطور'];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    require_csrf();
    $action = clean_string($_POST['action'] ?? '');
    try {
        if ($action === 'save_maintenance') {
            $enableMaintenance = !empty($_POST['maintenance_mode']);
            developer_save_setting($pdo, 'maintenance_mode', $enableMaintenance ? '1' : '0', 'boolean');
            developer_save_maintenance_state($enableMaintenance);
            foreach (['maintenance_title', 'maintenance_message', 'maintenance_school_about', 'maintenance_system_about'] as $key) {
                developer_save_setting($pdo, $key, clean_string($_POST[$key] ?? ''));
            }
            if (developer_database_maintenance_enabled($pdo) !== $enableMaintenance) {
                throw new RuntimeException('لم تثبت حالة الصيانة في قاعدة البيانات.');
            }
            if (developer_maintenance_file_state() !== $enableMaintenance) {
                throw new RuntimeException('لم تثبت حالة الصيانة في ملف الخادم المحمي.');
            }
            log_audit($pdo, 'developer_maintenance_update', 'system_settings', null, null, ['enabled' => $enableMaintenance]);
            set_flash('success', $enableMaintenance
                ? 'تم تفعيل وضع الصيانة. الحسابات العادية ستنتقل إلى صفحة الانتظار، وحساب المطور مستثنى.'
                : 'تم إلغاء وضع الصيانة وإعادة فتح النظام للمستخدمين.');
        } elseif ($action === 'apply_security_protection') {
            $protection = developer_apply_private_storage_protection();
            log_audit($pdo, 'developer_apply_security_protection', 'system', null, null, $protection);
            set_flash(
                'success',
                'تمت حماية السجلات والنسخ الخاصة وضبط صلاحيات إعداد قاعدة البيانات بنجاح.'
            );
        } elseif ($action === 'create_backup') {
            $path = developer_create_full_backup($pdo);
            log_audit($pdo, 'developer_full_backup', 'system', basename($path));
            set_flash('success', 'تم إنشاء نسخة كاملة: ' . basename($path));
        } elseif ($action === 'change_developer_password') {
            $password = (string) ($_POST['new_password'] ?? '');
            if (strlen($password) < 12) {
                throw new RuntimeException('كلمة مرور المطور يجب ألا تقل عن 12 محرفاً.');
            }
            $passwordHash = password_hash($password, PASSWORD_DEFAULT);
            if (!is_string($passwordHash) || $passwordHash === '') {
                throw new RuntimeException('تعذر تشفير كلمة مرور المطور.');
            }
            developer_save_password_hash($passwordHash);
            $pdo->prepare("UPDATE users SET password_hash = ?, updated_at = NOW() WHERE id = ? AND is_developer = 1")
                ->execute([$passwordHash, (int) $_SESSION['user_id']]);
            log_audit($pdo, 'developer_password_change', 'users', (int) $_SESSION['user_id']);
            set_flash('success', 'تم تغيير كلمة مرور حساب المطور.');
        } elseif ($action === 'reset_students_cashboxes') {
            if (trim((string) ($_POST['reset_confirmation'] ?? '')) !== 'تصفير البيانات التجريبية') {
                throw new RuntimeException('اكتب عبارة "تصفير البيانات التجريبية" كاملة لتأكيد العملية.');
            }
            $developer = current_user($pdo);
            $passwordHash = (string) fetch_value(
                $pdo,
                "SELECT password_hash FROM users
                 WHERE id = ? AND is_developer = 1 AND deleted_at IS NULL
                 LIMIT 1",
                [(int) ($developer['id'] ?? 0)],
                ''
            );
            if ($passwordHash === '' || !password_verify((string) ($_POST['developer_password'] ?? ''), $passwordHash)) {
                throw new RuntimeException('كلمة مرور المطور غير صحيحة.');
            }
            $result = reset_students_and_cashboxes(
                $pdo,
                $developer,
                clean_string($_POST['reset_reason'] ?? 'بدء العمل الفعلي بقاعدة بيانات نظيفة')
            );
            set_flash(
                'success',
                'تم تصفير الطلاب والصناديق والقيود والسندات والإقفالات، وإعادة السنة 2025-2026 كسنة حالية مفتوحة مع إبقاء ثوابت النظام. النسخة الاحتياطية: '
                . $result['backup']
            );
        }
    } catch (Throwable $exception) {
        $reference = app_error_reference();
        app_log_throwable($exception, $reference);
        set_flash('danger', safe_exception_message($exception) . ' رقم المتابعة: ' . $reference);
    }
    redirect('modules/developer/index.php');
}

$maintenance = developer_maintenance_enabled($pdo);
$systemChecks = developer_system_checks($pdo);
$databaseChecks = developer_database_checks($pdo);
$securityChecks = developer_security_checks();
$applicationErrors = developer_log_rows(false, 80);
$databaseErrors = developer_log_rows(true, 80);
$backups = developer_backup_files();

include BASE_PATH . '/includes/header.php';
?>
<section class="developer-hero">
    <div><span>حساب محمي</span><h2>مركز الصيانة والتشخيص</h2><p>صلاحية مشاهدة كاملة، بينما تعمل صفحات النظام المالية في وضع محاكاة يُلغى تلقائياً دون حفظ.</p></div>
    <div class="developer-live-state <?= $maintenance ? 'danger' : 'success' ?>"><span></span><?= $maintenance ? 'الصيانة مفعلة' : 'النظام متاح' ?></div>
</section>

<section class="developer-grid">
    <article class="card developer-maintenance-card">
        <div class="card-header"><div><h2>وضع الصيانة</h2><p>يظهر لكل المستخدمين بعد الدخول، باستثناء المطور.</p></div></div>
        <form method="post" class="form-grid">
            <?= csrf_field() ?><input type="hidden" name="action" value="save_maintenance">
            <label class="toggle-row full"><input type="checkbox" name="maintenance_mode" value="1" <?= $maintenance ? 'checked' : '' ?>><span>تعطيل النظام مؤقتاً للصيانة</span></label>
            <label><span>عنوان الرسالة</span><input name="maintenance_title" value="<?= e(developer_setting($pdo, 'maintenance_title', 'النظام قيد الصيانة')) ?>"></label>
            <label><span>نص الانتظار</span><input name="maintenance_message" value="<?= e(developer_setting($pdo, 'maintenance_message', 'الرجاء الانتظار قليلاً والمحاولة في وقت لاحق.')) ?>"></label>
            <label class="full"><span>نبذة عن المدرسة</span><textarea name="maintenance_school_about"><?= e(developer_setting($pdo, 'maintenance_school_about', 'مدارس زهور بغداد بيئة تعليمية تهتم بالطالب علمياً وتربوياً.')) ?></textarea></label>
            <label class="full"><span>وصف النظام وأعماله</span><textarea name="maintenance_system_about"><?= e(developer_setting($pdo, 'maintenance_system_about', 'نظام متكامل لإدارة الطلاب والأقساط والمدفوعات والحسابات والتقارير المالية.')) ?></textarea></label>
            <div class="form-actions"><button class="btn btn-primary" type="submit">حفظ حالة الصيانة</button><?php if ($maintenance): ?><a class="btn btn-light" href="<?= url('maintenance.php?preview=1') ?>">معاينة صفحة الصيانة</a><?php endif; ?></div>
        </form>
        <?php if ($maintenance): ?><div class="alert alert-warning developer-maintenance-note"><strong>تنبيه:</strong> أنت داخل حساب المطور، لذلك يبقى النظام متاحاً لك لإجراء الصيانة. جرّب بحساب موظف أو استخدم زر المعاينة أعلاه.</div><?php endif; ?>
    </article>

    <article class="card developer-backup-card">
        <div class="card-header"><div><h2>النسخ الاحتياطي الكامل</h2><p>ملفات التطبيق وقاعدة البيانات داخل ملف ZIP محمي.</p></div></div>
        <form method="post" class="form-actions"><?= csrf_field() ?><input type="hidden" name="action" value="create_backup"><button class="btn btn-primary" type="submit">إنشاء Backup كامل</button></form>
        <div class="developer-backup-list">
            <?php foreach ($backups as $backup): ?><div><span><strong><?= e($backup['name']) ?></strong><small><?= e(short_datetime($backup['created_at'])) ?> · <?= e(number_format($backup['size'] / 1048576, 2)) ?> MB</small></span><span class="action-group"><a class="btn btn-light btn-sm" href="<?= url('modules/developer/download_backup.php?file=' . rawurlencode($backup['name'])) ?>">تنزيل</a></span></div><?php endforeach; ?>
            <?php if (!$backups): ?><div class="empty-state">لم تُنشأ نسخة احتياطية بعد.</div><?php endif; ?>
        </div>
    </article>
</section>

<section class="card developer-operational-reset">
    <div class="card-header">
        <div>
            <h2>تصفير البيانات التشغيلية التجريبية</h2>
            <p>بدء قاعدة تشغيلية نظيفة مع إبقاء المستخدمين والصلاحيات والمدارس والصفوف وشجرة الحسابات والسنوات كبيانات ثابتة.</p>
        </div>
        <span class="badge badge-danger">إجراء نهائي</span>
    </div>
    <div class="developer-reset-scope">
        <div><strong>يُحذف</strong><span>الطلاب، الحجوزات، الأقساط، المدفوعات، الوصولات، السندات، القيود وحركات صناديق النقد وPOS.</span></div>
        <div><strong>يُصفّر</strong><span>كل أرصدة الحسابات عبر حذف الحركات، وتُزال جميع الإقفالات، وتصبح 2025-2026 سنة حالية مفتوحة.</span></div>
        <div><strong>يُحفظ</strong><span>شجرة الحسابات، السنوات الدراسية، المستخدمون، أدوارهم وصلاحياتهم المخصصة، المدارس المرتبطة بكل مستخدم، الصفوف، إعدادات النظام والهوية البصرية.</span></div>
        <div><strong>الحماية</strong><span>ينشئ النظام Backup كاملاً تلقائياً قبل الحذف، وأي خطأ يلغي العملية بالكامل.</span></div>
    </div>
    <form method="post" class="form-grid developer-reset-form" data-confirm="سيتم حذف الطلاب وجميع البيانات المالية التجريبية وتصفير الصناديق والقيود والإقفالات. هل تريد المتابعة بعد إنشاء النسخة الاحتياطية؟">
        <?= csrf_field() ?>
        <input type="hidden" name="action" value="reset_students_cashboxes">
        <label>
            <span>سبب التصفير</span>
            <input type="text" name="reset_reason" value="بدء العمل الفعلي بقاعدة بيانات نظيفة" required>
        </label>
        <label>
            <span>كلمة مرور المطور</span>
            <input type="password" name="developer_password" autocomplete="current-password" required>
        </label>
        <label class="full">
            <span>عبارة التأكيد</span>
            <input type="text" name="reset_confirmation" placeholder="اكتب: تصفير البيانات التجريبية" required>
        </label>
        <div class="form-actions">
            <button class="btn btn-danger" type="submit">إنشاء Backup ثم تصفير البيانات</button>
        </div>
    </form>
</section>

<section class="card developer-security-action">
    <div class="card-header">
        <div>
            <h2>حماية الملفات الخاصة</h2>
            <p>ينشئ ملفات منع الوصول المباشر داخل السجلات والنسخ الاحتياطية، ويضبط ملف إعداد قاعدة البيانات على 0600.</p>
        </div>
        <form method="post">
            <?= csrf_field() ?>
            <input type="hidden" name="action" value="apply_security_protection">
            <button class="btn btn-primary" type="submit">تطبيق الحماية تلقائياً</button>
        </form>
    </div>
</section>

<section class="developer-checks-grid">
    <?php foreach ([['فحص شامل للنظام', $systemChecks], ['فحص قاعدة البيانات', $databaseChecks], ['اختبار أمني دفاعي', $securityChecks]] as [$heading, $checks]): ?>
        <article class="card developer-check-card"><div class="card-header"><h2><?= e($heading) ?></h2></div><?php foreach ($checks as $check): ?><div class="developer-check-row <?= $check['passed'] ? 'passed' : 'failed' ?>"><span><?= $check['passed'] ? 'سليم' : 'تنبيه' ?></span><div><strong><?= e($check['label']) ?></strong><small><?= e($check['detail']) ?></small></div></div><?php endforeach; ?></article>
    <?php endforeach; ?>
</section>

<section class="developer-grid">
    <article class="card"><div class="card-header"><h2>أمان حساب المطور</h2></div><form method="post" class="form-grid"><?= csrf_field() ?><input type="hidden" name="action" value="change_developer_password"><label class="full"><span>كلمة مرور جديدة</span><input type="password" name="new_password" minlength="12" autocomplete="new-password" required></label><div class="form-actions"><button class="btn btn-primary" type="submit">تغيير كلمة المرور</button></div></form><div class="alert alert-info">حساب المطور مخفي من إدارة المستخدمين ولا يمكن تعطيله أو حذف دوره. العمليات داخل صفحات النظام تعمل بوضع محاكاة غير محفوظ.</div></article>
</section>

<section class="developer-grid">
    <article class="card developer-log-card"><div class="card-header"><h2>كشف أخطاء النظام</h2><span><?= count($applicationErrors) ?> سطر</span></div><div class="developer-log"><?php foreach ($applicationErrors as $line): ?><code><?= e($line) ?></code><?php endforeach; ?><?php if (!$applicationErrors): ?><div class="empty-state">لا توجد أخطاء مسجلة.</div><?php endif; ?></div></article>
    <article class="card developer-log-card"><div class="card-header"><h2>أخطاء الاتصال بقاعدة البيانات</h2><span><?= count($databaseErrors) ?> سطر</span></div><div class="developer-log"><?php foreach ($databaseErrors as $line): ?><code><?= e($line) ?></code><?php endforeach; ?><?php if (!$databaseErrors): ?><div class="empty-state">لا توجد أخطاء اتصال مسجلة.</div><?php endif; ?></div></article>
</section>
<?php include BASE_PATH . '/includes/footer.php'; ?>
