<?php
declare(strict_types=1);

require_once __DIR__ . '/../../core/bootstrap.php';
require_login();
require_system_administrator();
require_permission('settings.manage');

if (!$pdo instanceof PDO) {
    redirect('modules/system/settings.php');
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    set_flash('info', 'استخدم زر تنزيل نسخة بيانات النظام من صفحة الإعدادات.');
    redirect('modules/system/settings.php');
}

require_csrf();

$temporaryPath = tempnam(sys_get_temp_dir(), 'qist-system-data-');
if ($temporaryPath === false) {
    set_flash('danger', 'تعذر تجهيز مساحة مؤقتة للنسخة الاحتياطية.');
    redirect('modules/system/settings.php');
}

register_shutdown_function(static function () use ($temporaryPath): void {
    if (is_file($temporaryPath)) {
        @unlink($temporaryPath);
    }
});

try {
    // Database data and structure only. Application files and uploads are excluded.
    developer_write_database_dump($pdo, $temporaryPath);
    clearstatcache(true, $temporaryPath);
    $backupSize = (int) (filesize($temporaryPath) ?: 0);
    if ($backupSize <= 0) {
        throw new RuntimeException('تم إنشاء ملف نسخة احتياطية فارغ.');
    }

    $filename = 'qist-system-data-' . date('Ymd-His') . '.sql';
    log_audit($pdo, 'download_system_data_backup', 'system', null, null, [
        'filename' => $filename,
        'size_bytes' => $backupSize,
        'scope' => 'database_only',
    ], 'system');
} catch (Throwable $exception) {
    @unlink($temporaryPath);
    $reference = app_error_reference();
    app_log_throwable($exception, $reference);
    set_flash('danger', 'تعذر إنشاء نسخة بيانات النظام. رقم المتابعة: ' . $reference);
    redirect('modules/system/settings.php');
}

if (session_status() === PHP_SESSION_ACTIVE) {
    session_write_close();
}
while (ob_get_level() > 0) {
    ob_end_clean();
}

header('Content-Type: application/sql; charset=UTF-8');
header('Content-Disposition: attachment; filename="' . $filename . '"');
header('Content-Length: ' . $backupSize);
header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
header('Pragma: no-cache');
header('X-Content-Type-Options: nosniff');

readfile($temporaryPath);
@unlink($temporaryPath);
exit;
