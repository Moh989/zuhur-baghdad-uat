<?php
require_once __DIR__ . '/../../core/bootstrap.php';
require_login();
require_system_administrator();
require_permission('settings.manage');

$pageTitle = 'إعدادات النظام';
$activePage = 'system';
$breadcrumb = ['إدارة النظام', 'إعدادات النظام'];

if (!$pdo instanceof PDO) {
    include BASE_PATH . '/includes/header.php';
    include BASE_PATH . '/includes/footer.php';
    exit;
}

$factoryResetUser = current_user($pdo);
$canFactoryReset = factory_reset_can_execute($factoryResetUser);
$factoryResetCompleted = factory_reset_is_completed($pdo);
$canRestoreCoreStructure = initial_setup_can_execute($factoryResetUser);

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'restore_core_structure') {
    require_csrf();

    if (!$canRestoreCoreStructure) {
        set_flash('danger', 'تهيئة الحسابات والمدارس الأساسية متاحة لمدير النظام فقط.');
        redirect('modules/system/settings.php');
    }

    try {
        $result = restore_core_structure($pdo);
        set_flash(
            'success',
            'تمت تهيئة البنية الأساسية: ' . $result['account_types'] . ' أنواع حسابات، '
            . $result['accounts'] . ' حسابات، ' . $result['schools'] . ' مدارس، و'
            . $result['classes'] . ' صفوف جديدة.'
        );
    } catch (Throwable $exception) {
        set_flash('danger', 'تعذرت تهيئة الحسابات والمدارس: ' . safe_exception_message($exception));
    }
    redirect('modules/system/settings.php');
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'factory_reset_system_once') {
    require_csrf();

    if (!$canFactoryReset) {
        set_flash('danger', 'إعادة التهيئة النهائية متاحة لمدير النظام فقط.');
        redirect('modules/system/settings.php');
    }
    if (trim((string) ($_POST['factory_confirmation'] ?? '')) !== 'تهيئة النظام من الصفر') {
        set_flash('danger', 'اكتب عبارة "تهيئة النظام من الصفر" كاملة لتأكيد العملية.');
        redirect('modules/system/settings.php');
    }

    try {
        $result = factory_reset_system_once(
            $pdo,
            $factoryResetUser ?? [],
            clean_string($_POST['factory_reason'] ?? 'استلام نظام فارغ للعمل الفعلي')
        );
        refresh_session_permissions($pdo);
        set_flash('success', 'تمت إعادة تهيئة النظام بنجاح. بقي حساب المدير الحالي والأدوار والصلاحيات فقط.');
    } catch (Throwable $exception) {
        set_flash('danger', 'تعذر تنفيذ إعادة التهيئة: ' . safe_exception_message($exception));
    }
    redirect('modules/system/settings.php');
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    require_csrf();
    $currentYearId = (int) ($_POST['settings']['current_academic_year_id'] ?? 0);
    $selectedYear = null;
    if ($currentYearId > 0) {
        $selectedYear = fetch_one($pdo, "SELECT * FROM academic_years WHERE id = ? AND deleted_at IS NULL", [$currentYearId]);
        if (!$selectedYear) {
            throw new RuntimeException('السنة الدراسية المحددة غير موجودة.');
        }
        $yearStartDate = clean_string($_POST['settings']['current_academic_year_start_date'] ?? '');
        $yearEndDate = clean_string($_POST['settings']['current_academic_year_end_date'] ?? '');
        if (($yearStartDate === '') !== ($yearEndDate === '')) {
            throw new RuntimeException('حدد تاريخ بداية ونهاية السنة الدراسية معاً.');
        }
        if ($yearStartDate !== '' && $yearEndDate !== '') {
            if (strtotime($yearEndDate) < strtotime($yearStartDate)) {
                throw new RuntimeException('تاريخ نهاية السنة الدراسية يجب أن يكون بعد تاريخ البداية.');
            }
            $pdo->prepare(
                'UPDATE academic_years SET start_date = ?, end_date = ?, updated_at = NOW() WHERE id = ?'
            )->execute([$yearStartDate, $yearEndDate, $currentYearId]);
            $selectedYear['start_date'] = $yearStartDate;
            $selectedYear['end_date'] = $yearEndDate;
        }
    }
    $settingsMeta = [
        'school_name' => ['text', 'general', 1],
        'school_address' => ['text', 'general', 1],
        'session_lifetime_minutes' => ['number', 'security', 0],
        'currency' => ['text', 'general', 1],
        'financial_year_start_date' => ['text', 'finance', 0],
        'financial_year_end_date' => ['text', 'finance', 0],
        'receipt_format' => ['text', 'documents', 0],
        'voucher_format' => ['text', 'documents', 0],
        'notifications_due_days' => ['number', 'notifications', 0],
        'print_footer' => ['text', 'printing', 0],
    ];
    $financialYearStart = clean_string($_POST['settings']['financial_year_start_date'] ?? '');
    $financialYearEnd = clean_string($_POST['settings']['financial_year_end_date'] ?? '');
    if (($financialYearStart === '') !== ($financialYearEnd === '')) {
        throw new RuntimeException('حدد تاريخ بداية ونهاية السنة المالية معاً.');
    }
    if ($financialYearStart !== '' && $financialYearEnd !== '' && strtotime($financialYearEnd) < strtotime($financialYearStart)) {
        throw new RuntimeException('تاريخ نهاية السنة المالية يجب أن يكون بعد تاريخ البداية.');
    }
    $sessionLifetime = (int) ($_POST['settings']['session_lifetime_minutes'] ?? 480);
    if ($sessionLifetime < 5 || $sessionLifetime > 10080) {
        throw new RuntimeException('مدة الجلسة يجب أن تكون بين 5 دقائق و10080 دقيقة.');
    }
    $_POST['settings']['session_lifetime_minutes'] = (string) $sessionLifetime;

    $newLogoPath = null;
    $oldLogoPath = system_setting_value($pdo, 'school_logo_path');
    if (isset($_FILES['school_logo']) && (int) ($_FILES['school_logo']['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE) {
        try {
            $newLogoPath = save_school_logo_upload($_FILES['school_logo']);
        } catch (Throwable $exception) {
            set_flash('danger', $exception->getMessage());
            redirect('modules/system/settings.php');
        }
    }
    $saveSetting = $pdo->prepare(
        "INSERT INTO system_settings (setting_key, setting_value, setting_type, group_name, is_public, created_at)
         VALUES (?, ?, ?, ?, ?, NOW())
         ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value), updated_at = NOW()"
    );
    foreach (($_POST['settings'] ?? []) as $key => $value) {
        $key = clean_string((string) $key);
        if (!isset($settingsMeta[$key])) {
            continue;
        }
        [$type, $group, $isPublic] = $settingsMeta[$key];
        $saveSetting->execute([$key, clean_string((string) $value), $type, $group, $isPublic]);
    }
    if ($newLogoPath !== null) {
        $saveSetting->execute(['school_logo_path', $newLogoPath, 'text', 'branding', 1]);
        if (str_starts_with($oldLogoPath, 'uploads/system/') && is_file(BASE_PATH . '/' . $oldLogoPath)) {
            @unlink(BASE_PATH . '/' . $oldLogoPath);
        }
    }
    if ($selectedYear) {
        academic_year_set_current($pdo, $currentYearId);
        log_audit($pdo, 'set_current_academic_year', 'academic_years', $currentYearId, null, ['year_id' => $currentYearId]);
    }
    log_audit($pdo, 'update_system_settings', 'system_settings', null, null, [
        'school_name' => clean_string($_POST['settings']['school_name'] ?? ''),
        'school_address' => clean_string($_POST['settings']['school_address'] ?? ''),
        'session_lifetime_minutes' => $sessionLifetime,
        'logo_updated' => $newLogoPath !== null,
    ]);
    set_flash('success', 'تم حفظ إعدادات النظام وتطبيق الهوية ومدة الخمول.');
    redirect('modules/system/settings.php');
}

$settingsRows = fetch_all($pdo, "SELECT * FROM system_settings WHERE deleted_at IS NULL ORDER BY group_name, setting_key");
$settings = [];
foreach ($settingsRows as $row) {
    $settings[$row['setting_key']] = $row;
}
$years = fetch_all($pdo, "SELECT * FROM academic_years WHERE deleted_at IS NULL AND status = 'active' ORDER BY start_date DESC");
$currentYear = current_academic_year($pdo);

include BASE_PATH . '/includes/header.php';
?>
<section class="card">
    <div class="card-header"><h2>الإعدادات العامة</h2><div class="action-group"><a class="btn btn-primary" download href="<?= url('packages/zuhur-direct-printing-windows-v2.zip') ?>">تحميل الطباعة المباشرة لويندوز</a><a class="btn btn-light" href="<?= url('modules/system/academic_years.php') ?>">إدارة السنوات الدراسية</a></div></div>
    <form method="post" enctype="multipart/form-data" class="form-grid">
        <?= csrf_field() ?>
        <label><span>اسم المدرسة</span><input name="settings[school_name]" value="<?= e($settings['school_name']['setting_value'] ?? APP_NAME) ?>"></label>
        <label><span>عنوان المدرسة للطباعة</span><input name="settings[school_address]" value="<?= e($settings['school_address']['setting_value'] ?? 'بغداد - العراق') ?>" placeholder="مثال: بغداد - الكرادة"></label>
        <label><span>مهلة الخمول بالدقائق</span><input type="number" min="5" max="10080" step="1" name="settings[session_lifetime_minutes]" value="<?= e($settings['session_lifetime_minutes']['setting_value'] ?? '480') ?>" required><small class="muted">تبدأ من آخر نشاط فعلي. تبقى الجلسة مستمرة ما دام الموظف يعمل داخل النظام.</small></label>
        <label class="settings-logo-field"><span>شعار المدرسة</span><span class="settings-logo-preview"><img src="<?= e(school_logo_url($pdo)) ?>" alt="الشعار الحالي"><span>الشعار الحالي</span></span><input type="file" name="school_logo" accept="image/png,image/jpeg,image/webp"><small class="muted">PNG أو JPG أو WEBP، بحد أقصى 3 ميغابايت.</small></label>
        <label><span>عملة النظام</span><input name="settings[currency]" value="<?= e($settings['currency']['setting_value'] ?? 'دينار عراقي') ?>"></label>
        <label><span>السنة الدراسية الحالية</span><select name="settings[current_academic_year_id]" id="settingsCurrentAcademicYear"><?php foreach ($years as $year): ?><option value="<?= e((string) $year['id']) ?>" data-start-date="<?= e($year['start_date']) ?>" data-end-date="<?= e($year['end_date']) ?>" <?= (int) ($currentYear['id'] ?? 0) === (int) $year['id'] ? 'selected' : '' ?>><?= e($year['name']) ?> (<?= e(short_date($year['start_date'])) ?> - <?= e(short_date($year['end_date'])) ?>)</option><?php endforeach; ?></select></label>
        <label><span>تاريخ بداية السنة</span><input type="date" name="settings[current_academic_year_start_date]" id="settingsAcademicYearStart" value="<?= e($currentYear['start_date'] ?? '') ?>"></label>
        <label><span>تاريخ نهاية السنة</span><input type="date" name="settings[current_academic_year_end_date]" id="settingsAcademicYearEnd" value="<?= e($currentYear['end_date'] ?? '') ?>"></label>
        <label><span>بداية السنة المالية</span><input type="date" name="settings[financial_year_start_date]" value="<?= e($settings['financial_year_start_date']['setting_value'] ?? '2025-09-01') ?>"></label>
        <label><span>نهاية السنة المالية</span><input type="date" name="settings[financial_year_end_date]" value="<?= e($settings['financial_year_end_date']['setting_value'] ?? '2026-08-31') ?>"></label>
        <p class="muted full">تغيير السنة الحالية لا يرحّل الطلاب ولا ينقل الأقساط. استخدم صفحة طلاب السنوات السابقة لترحيل الناجحين وإنشاء أقساط السنة الجديدة.</p>
        <label><span>صيغة أرقام الوصولات</span><input name="settings[receipt_format]" value="<?= e($settings['receipt_format']['setting_value'] ?? 'REC-{YEAR}-{SEQ}') ?>"></label>
        <label><span>صيغة أرقام السندات</span><input name="settings[voucher_format]" value="<?= e($settings['voucher_format']['setting_value'] ?? 'VCH-{YEAR}-{SEQ}') ?>"></label>
        <label><span>تنبيه قبل الاستحقاق بالأيام</span><input type="number" name="settings[notifications_due_days]" value="<?= e($settings['notifications_due_days']['setting_value'] ?? '7') ?>"></label>
        <label><span>الأخضر المعتمد من الشعار</span><input type="color" value="#118C44" disabled></label>
        <label><span>الأصفر المعتمد من الشعار</span><input type="color" value="#FCDB06" disabled></label>
        <label class="full"><span>بيانات الطباعة</span><textarea name="settings[print_footer]"><?= e($settings['print_footer']['setting_value'] ?? '') ?></textarea></label>
        <div class="form-actions"><button class="btn btn-primary" type="submit">حفظ الإعدادات</button></div>
    </form>
</section>

<section class="card system-data-backup-card">
    <div class="card-header">
        <div>
            <h2>نسخة احتياطية لبيانات النظام</h2>
            <p>تنزيل ملف SQL قابل للاستعادة يضم جداول قاعدة البيانات وسجلاتها فقط، من دون ملفات الموقع أو المرفقات.</p>
        </div>
        <form method="post" action="<?= url('modules/system/backup.php') ?>" data-confirm="سيتم تجهيز وتنزيل نسخة من بيانات قاعدة النظام فقط. هل تريد المتابعة؟">
            <?= csrf_field() ?>
            <button class="btn btn-primary" type="submit">تنزيل نسخة بيانات النظام</button>
        </form>
    </div>
</section>

<?php if ($canRestoreCoreStructure): ?>
<section class="card initial-setup-card">
    <div class="card-header">
        <div>
            <h2>تهيئة الحسابات والمدارس الأساسية</h2>
            <p>يضيف العناصر الناقصة فقط، ولا ينشئ طلاباً أو وصولات أو أي حركات مالية.</p>
        </div>
    </div>
    <form method="post" class="form-actions" data-confirm="سيتم إضافة أنواع الحسابات والحسابات الأساسية والمدارس والصفوف فقط. هل تريد المتابعة؟">
        <?= csrf_field() ?>
        <input type="hidden" name="action" value="restore_core_structure">
        <button class="btn btn-primary" type="submit">إضافة الحسابات والمدارس الأساسية</button>
    </form>
</section>
<?php endif; ?>

<?php if ($canFactoryReset && !$factoryResetCompleted): ?>
<section class="factory-reset-control">
    <details>
        <summary>إعادة تهيئة نهائية: تسليم نظام فارغ ونظيف</summary>
        <form method="post" class="factory-reset-form" data-confirm="سيتم حذف كل البيانات من قاعدة النظام، بما فيها سجل التدقيق والملفات، مع الإبقاء على حسابك الحالي والأدوار والصلاحيات فقط. لا يمكن التراجع عن العملية. هل تريد المتابعة؟">
            <?= csrf_field() ?>
            <input type="hidden" name="action" value="factory_reset_system_once">
            <label><span>سبب إعادة التهيئة</span><input type="text" name="factory_reason" value="استلام نظام فارغ للعمل الفعلي" required></label>
            <label><span>التأكيد</span><input type="text" name="factory_confirmation" placeholder="اكتب: تهيئة النظام من الصفر" required></label>
            <button class="btn btn-danger" type="submit">حذف كل البيانات الآن</button>
        </form>
    </details>
</section>
<?php endif; ?>
<script>
document.addEventListener('DOMContentLoaded', () => {
    const year = document.getElementById('settingsCurrentAcademicYear');
    const start = document.getElementById('settingsAcademicYearStart');
    const end = document.getElementById('settingsAcademicYearEnd');
    year?.addEventListener('change', () => {
        const selected = year.options[year.selectedIndex];
        if (start) start.value = selected?.dataset.startDate || '';
        if (end) end.value = selected?.dataset.endDate || '';
    });
});
</script>
<?php include BASE_PATH . '/includes/footer.php'; ?>
