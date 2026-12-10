<?php
require_once __DIR__ . '/../../core/bootstrap.php';
require_developer_account();

$name = basename((string) ($_GET['file'] ?? ''));
$path = developer_backup_directory() . '/' . $name;
if (!developer_backup_name_is_valid($name) || !is_file($path)) {
    http_response_code(404);
    exit('النسخة غير موجودة.');
}
while (ob_get_level() > 0) {
    ob_end_clean();
}
header('Content-Type: application/zip');
header('Content-Disposition: attachment; filename="' . $name . '"');
header('Content-Length: ' . filesize($path));
header('X-Content-Type-Options: nosniff');
readfile($path);
exit;
