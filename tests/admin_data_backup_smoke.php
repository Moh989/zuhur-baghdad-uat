<?php
declare(strict_types=1);

$basePath = dirname(__DIR__);
$backup = (string) file_get_contents($basePath . '/modules/system/backup.php');
$settings = (string) file_get_contents($basePath . '/modules/system/settings.php');
$core = (string) file_get_contents($basePath . '/core/functions.php');

foreach ([
    'require_system_administrator();',
    "if (\$_SERVER['REQUEST_METHOD'] !== 'POST')",
    'require_csrf();',
    'developer_write_database_dump($pdo, $temporaryPath);',
    "log_audit(\$pdo, 'download_system_data_backup'",
    "'scope' => 'database_only'",
] as $requiredGuard) {
    if (!str_contains($backup, $requiredGuard)) {
        throw new RuntimeException('نسخة بيانات الأدمن تفتقد الحماية أو السلوك المطلوب: ' . $requiredGuard);
    }
}

foreach (['developer_create_full_backup', 'ZipArchive', 'storage/backups'] as $forbiddenFullBackupFeature) {
    if (str_contains($backup, $forbiddenFullBackupFeature)) {
        throw new RuntimeException('نسخة بيانات الأدمن تضم وظيفة من النسخة الكاملة: ' . $forbiddenFullBackupFeature);
    }
}

foreach ([
    'نسخة احتياطية لبيانات النظام',
    'جداول قاعدة البيانات وسجلاتها فقط',
    "method=\"post\" action=\"<?= url('modules/system/backup.php') ?>\"",
    'تنزيل نسخة بيانات النظام',
] as $settingsFeature) {
    if (!str_contains($settings, $settingsFeature)) {
        throw new RuntimeException('واجهة إعدادات الأدمن تفتقد ميزة النسخ: ' . $settingsFeature);
    }
}

if (!str_contains($core, "'download_system_data_backup' => 'تنزيل نسخة احتياطية لبيانات النظام'")) {
    throw new RuntimeException('عملية النسخ الاحتياطي غير معرفة باسم عربي في سجل العمليات.');
}

fwrite(STDOUT, "PASS: administrators can download an audited, CSRF-protected database-only SQL backup.\n");
