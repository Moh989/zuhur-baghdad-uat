<?php
declare(strict_types=1);

define('BASE_PATH', dirname(__DIR__));
define('APP_NAME', 'مدارس زهور بغداد');
define('APP_CURRENCY', 'د.ع');

require BASE_PATH . '/core/functions.php';
require BASE_PATH . '/includes/functions/developer_tools_functions.php';

if (!class_exists(ZipArchive::class) || !in_array('sqlite', PDO::getAvailableDrivers(), true)) {
    fwrite(STDOUT, "SKIP: ZipArchive or SQLite is unavailable.\n");
    exit(0);
}

$validZip = tempnam(sys_get_temp_dir(), 'restore-valid-');
$zip = new ZipArchive();
$zip->open($validZip, ZipArchive::CREATE | ZipArchive::OVERWRITE);
$zip->addFromString('database/database.sql', "-- Zuhur Baghdad database backup\nCREATE TABLE example (id INT);\n");
$zip->addFromString('application/modules/example.php', '<?php echo 1;');
$zip->addFromString('application/uploads/student/photo.jpg', 'image');
$zip->addFromString('application/config/database.local.php', '<?php return [];');
$zip->addFromString('application/storage/logs/app.log', 'log');
$zip->close();

$inspection = developer_inspect_backup($validZip);
foreach (array_keys(developer_backup_components()) as $component) {
    if (empty($inspection['components'][$component]['available'])) {
        fwrite(STDERR, "FAIL: {$component} was not detected.\n");
        exit(1);
    }
}

$invalidZip = tempnam(sys_get_temp_dir(), 'restore-invalid-');
$zip = new ZipArchive();
$zip->open($invalidZip, ZipArchive::CREATE | ZipArchive::OVERWRITE);
$zip->addFromString('../outside.php', 'blocked');
$zip->addFromString('database/database.sql', "-- Zuhur Baghdad database backup\n");
$zip->close();
$blocked = false;
try {
    developer_inspect_backup($invalidZip);
} catch (RuntimeException) {
    $blocked = true;
}
if (!$blocked) {
    fwrite(STDERR, "FAIL: unsafe ZIP path was accepted.\n");
    exit(1);
}

$sqlPath = tempnam(sys_get_temp_dir(), 'restore-sql-');
file_put_contents($sqlPath, "CREATE TABLE notes (id INTEGER PRIMARY KEY, body TEXT);\nINSERT INTO notes (body) VALUES ('نص; يحتوي فاصلة');\nINSERT INTO notes (body) VALUES ('سطر ثان');\n");
$pdo = new PDO('sqlite::memory:');
$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$executed = developer_sql_dump_execute($pdo, $sqlPath);
$count = (int) $pdo->query('SELECT COUNT(*) FROM notes')->fetchColumn();
$body = (string) $pdo->query('SELECT body FROM notes WHERE id = 1')->fetchColumn();

@unlink($validZip);
@unlink($invalidZip);
@unlink($sqlPath);

if ($executed !== 3 || $count !== 2 || $body !== 'نص; يحتوي فاصلة') {
    fwrite(STDERR, "FAIL: SQL restore parser produced incorrect data.\n");
    exit(1);
}

fwrite(STDOUT, "PASS: backup inspection, component detection, ZIP safety, and SQL parsing are valid.\n");
