<?php
declare(strict_types=1);

function developer_backup_directory(): string
{
    $directory = BASE_PATH . '/storage/backups';
    if (!is_dir($directory) && !mkdir($directory, 0700, true) && !is_dir($directory)) {
        throw new RuntimeException('تعذر إنشاء مجلد النسخ الاحتياطية.');
    }
    return $directory;
}

function developer_private_htaccess_contents(): string
{
    return <<<'HTACCESS'
Options -Indexes

<IfModule mod_authz_core.c>
    Require all denied
</IfModule>
<IfModule !mod_authz_core.c>
    Deny from all
</IfModule>
HTACCESS;
}

function developer_private_htaccess_is_valid(string $path): bool
{
    if (!is_file($path)) {
        return false;
    }
    $contents = (string) @file_get_contents($path);
    return str_contains($contents, 'Options -Indexes')
        && (str_contains($contents, 'Require all denied') || str_contains($contents, 'Deny from all'));
}

function developer_file_permission(string $path): ?int
{
    $permissions = @fileperms($path);
    return $permissions === false ? null : ($permissions & 0777);
}

function developer_database_config_is_protected(string $path): bool
{
    if (!is_file($path)) {
        return true;
    }
    $permissions = developer_file_permission($path);
    return $permissions !== null && ($permissions & 0077) === 0;
}

function developer_apply_private_storage_protection(): array
{
    $directories = [
        BASE_PATH . '/storage/logs',
        BASE_PATH . '/storage/backups',
        BASE_PATH . '/storage/private',
    ];
    $protectedFiles = [];
    foreach ($directories as $directory) {
        if (!is_dir($directory) && !mkdir($directory, 0750, true) && !is_dir($directory)) {
            throw new RuntimeException('تعذر إنشاء المجلد المحمي: ' . basename($directory));
        }

        $htaccessPath = $directory . '/.htaccess';
        if (@file_put_contents(
            $htaccessPath,
            developer_private_htaccess_contents() . PHP_EOL,
            LOCK_EX
        ) === false) {
            throw new RuntimeException('تعذر إنشاء ملف منع الوصول داخل ' . basename($directory) . '.');
        }
        @chmod($htaccessPath, 0644);
        if (!developer_private_htaccess_is_valid($htaccessPath)) {
            throw new RuntimeException('لم يتم تثبيت حماية الوصول داخل ' . basename($directory) . '.');
        }
        $protectedFiles[] = str_replace(BASE_PATH . '/', '', $htaccessPath);

        foreach (glob($directory . '/*') ?: [] as $privateFile) {
            if (is_file($privateFile)) {
                @chmod($privateFile, 0600);
            }
        }
    }

    $databaseConfigPath = BASE_PATH . '/config/database.local.php';
    if (is_file($databaseConfigPath)) {
        if (!@chmod($databaseConfigPath, 0600)
            || !developer_database_config_is_protected($databaseConfigPath)) {
            throw new RuntimeException(
                'تعذر ضبط صلاحية config/database.local.php على 0600. اضبطها من File Manager في الاستضافة.'
            );
        }
        $protectedFiles[] = 'config/database.local.php (0600)';
    }

    return [
        'protected_files' => $protectedFiles,
        'database_config_mode' => is_file($databaseConfigPath)
            ? sprintf('%04o', developer_file_permission($databaseConfigPath) ?? 0)
            : 'environment',
    ];
}

function developer_write_database_dump(PDO $pdo, string $path): void
{
    $handle = fopen($path, 'wb');
    if (!$handle) {
        throw new RuntimeException('تعذر إنشاء ملف نسخة قاعدة البيانات.');
    }

    fwrite($handle, "-- Zuhur Baghdad database backup\n-- Baghdad time: " . date('Y-m-d H:i:s') . "\nSET NAMES utf8mb4;\nSET FOREIGN_KEY_CHECKS=0;\n\n");
    try {
        $tables = $pdo->query('SHOW TABLES')->fetchAll(PDO::FETCH_COLUMN);
        foreach ($tables as $table) {
            $quotedTable = '`' . str_replace('`', '``', (string) $table) . '`';
            $create = $pdo->query('SHOW CREATE TABLE ' . $quotedTable)->fetch(PDO::FETCH_ASSOC);
            fwrite($handle, "DROP TABLE IF EXISTS {$quotedTable};\n" . ($create['Create Table'] ?? array_values($create)[1] ?? '') . ";\n\n");

            $statement = $pdo->query('SELECT * FROM ' . $quotedTable);
            while ($row = $statement->fetch(PDO::FETCH_ASSOC)) {
                $columns = array_map(static fn(string $column): string => '`' . str_replace('`', '``', $column) . '`', array_keys($row));
                $values = array_map(fn(mixed $value): string => $value === null ? 'NULL' : $pdo->quote((string) $value), array_values($row));
                fwrite($handle, 'INSERT INTO ' . $quotedTable . ' (' . implode(', ', $columns) . ') VALUES (' . implode(', ', $values) . ");\n");
            }
            fwrite($handle, "\n");
        }
        fwrite($handle, "SET FOREIGN_KEY_CHECKS=1;\n");
    } finally {
        fclose($handle);
    }
}

function developer_create_full_backup(PDO $pdo): string
{
    if (!class_exists(ZipArchive::class)) {
        throw new RuntimeException('امتداد ZIP غير مفعل على الخادم.');
    }

    $directory = developer_backup_directory();
    $baseName = 'zuhur-full-' . date('Ymd-His');
    $sqlPath = $directory . '/' . $baseName . '.sql';
    $zipPath = $directory . '/' . $baseName . '.zip';
    developer_write_database_dump($pdo, $sqlPath);

    $zip = new ZipArchive();
    if ($zip->open($zipPath, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
        @unlink($sqlPath);
        throw new RuntimeException('تعذر إنشاء ملف النسخة الكاملة.');
    }

    $zip->addFile($sqlPath, 'database/database.sql');
    $manifest = [
        'format' => 'zuhur-full-backup',
        'version' => 2,
        'created_at' => date(DATE_ATOM),
        'timezone' => 'Asia/Baghdad',
        'database_file' => 'database/database.sql',
        'database_sha256' => hash_file('sha256', $sqlPath),
    ];
    $zip->addFromString('backup-manifest.json', (string) json_encode($manifest, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT));
    $iterator = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator(BASE_PATH, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::LEAVES_ONLY
    );
    foreach ($iterator as $file) {
        if (!$file->isFile() || $file->isLink()) {
            continue;
        }
        $absolute = str_replace('\\', '/', $file->getPathname());
        $relative = ltrim(substr($absolute, strlen(str_replace('\\', '/', BASE_PATH))), '/');
        if ($relative === ''
            || str_starts_with($relative, 'storage/backups/')
            || str_starts_with($relative, 'storage/mpdf/')
            || str_starts_with($relative, '.git/')) {
            continue;
        }
        $zip->addFile($file->getPathname(), 'application/' . $relative);
    }
    $zip->close();
    @unlink($sqlPath);

    developer_save_setting($pdo, 'last_full_backup_at', date('Y-m-d H:i:s'));
    developer_save_setting($pdo, 'last_full_backup_file', basename($zipPath));
    return $zipPath;
}

function developer_backup_files(): array
{
    $directory = developer_backup_directory();
    $files = glob($directory . '/zuhur-full-*.zip') ?: [];
    usort($files, static fn(string $a, string $b): int => filemtime($b) <=> filemtime($a));
    return array_map(static fn(string $path): array => [
        'name' => basename($path),
        'size' => filesize($path) ?: 0,
        'created_at' => date('Y-m-d H:i:s', filemtime($path) ?: time()),
    ], array_slice($files, 0, 20));
}

function developer_backup_name_is_valid(string $name): bool
{
    return preg_match('/^zuhur-full-[A-Za-z0-9-]+\.zip$/', basename($name)) === 1;
}

function developer_backup_path(string $name): string
{
    $name = basename($name);
    if (!developer_backup_name_is_valid($name)) {
        throw new RuntimeException('اسم ملف النسخة الاحتياطية غير صالح.');
    }
    $path = developer_backup_directory() . '/' . $name;
    if (!is_file($path)) {
        throw new RuntimeException('ملف النسخة الاحتياطية غير موجود.');
    }
    return $path;
}

function developer_backup_components(): array
{
    return [
        'database' => ['label' => 'قاعدة البيانات', 'description' => 'كل الجداول والبيانات والحسابات والمستخدمون والسجلات.'],
        'application' => ['label' => 'ملفات النظام', 'description' => 'PHP وCSS وJavaScript والخطوط وبقية ملفات التطبيق.'],
        'uploads' => ['label' => 'المرفقات والوسائط', 'description' => 'صور الطلاب والشعارات والوصولات والمرفقات المرفوعة.'],
        'settings' => ['label' => 'الإعدادات الخاصة', 'description' => 'ملفات الاتصال والاعتمادات وحالة النظام المحمية.'],
        'logs' => ['label' => 'سجلات الخادم', 'description' => 'ملفات الأخطاء والتشخيص المحفوظة وقت إنشاء النسخة.'],
    ];
}

function developer_zip_entry_is_safe(string $entry): bool
{
    if ($entry === '' || str_contains($entry, "\0") || str_contains($entry, '\\')) {
        return false;
    }
    if ($entry[0] === '/' || preg_match('/^[A-Za-z]:\//', $entry)) {
        return false;
    }
    foreach (explode('/', $entry) as $part) {
        if ($part === '..') {
            return false;
        }
    }
    return true;
}

function developer_backup_entry_component(string $entry): ?string
{
    $entry = ltrim($entry, '/');
    if ($entry === 'database/database.sql') {
        return 'database';
    }
    if (!str_starts_with($entry, 'application/')) {
        return null;
    }
    $relative = substr($entry, strlen('application/'));
    if ($relative === '' || str_ends_with($relative, '/')) {
        return null;
    }
    if (str_starts_with($relative, 'uploads/')) {
        return 'uploads';
    }
    if (str_starts_with($relative, 'storage/logs/')) {
        return 'logs';
    }
    if (str_starts_with($relative, 'config/') || str_starts_with($relative, 'storage/private/')) {
        return 'settings';
    }
    return 'application';
}

function developer_inspect_backup(string $path): array
{
    if (!class_exists(ZipArchive::class)) {
        throw new RuntimeException('امتداد ZIP غير مفعل على الخادم.');
    }
    $zip = new ZipArchive();
    if ($zip->open($path, ZipArchive::CHECKCONS) !== true) {
        throw new RuntimeException('ملف النسخة تالف أو ليس ملف ZIP صالحاً.');
    }
    $components = [];
    foreach (developer_backup_components() as $key => $definition) {
        $components[$key] = $definition + ['count' => 0, 'size' => 0, 'available' => false];
    }
    $totalSize = 0;
    try {
        if ($zip->numFiles > 100000) {
            throw new RuntimeException('عدد الملفات داخل النسخة يتجاوز الحد الآمن.');
        }
        for ($index = 0; $index < $zip->numFiles; $index++) {
            $stat = $zip->statIndex($index);
            $entry = (string) ($stat['name'] ?? '');
            if (!developer_zip_entry_is_safe($entry)) {
                throw new RuntimeException('النسخة تحتوي مساراً غير آمن: ' . $entry);
            }
            $size = max(0, (int) ($stat['size'] ?? 0));
            $totalSize += $size;
            if ($totalSize > 4 * 1024 * 1024 * 1024) {
                throw new RuntimeException('الحجم غير المضغوط للنسخة يتجاوز الحد الآمن.');
            }
            if (method_exists($zip, 'getExternalAttributesIndex')) {
                $operations = 0;
                $attributes = 0;
                if ($zip->getExternalAttributesIndex($index, $operations, $attributes)) {
                    $fileType = ($attributes >> 16) & 0170000;
                    if ($fileType === 0120000) {
                        throw new RuntimeException('النسخة تحتوي رابطاً رمزياً غير مسموح.');
                    }
                }
            }
            $component = developer_backup_entry_component($entry);
            if ($component !== null) {
                $components[$component]['count']++;
                $components[$component]['size'] += $size;
                $components[$component]['available'] = true;
            }
        }
        $manifest = [];
        $manifestJson = $zip->getFromName('backup-manifest.json');
        if (is_string($manifestJson)) {
            $decoded = json_decode($manifestJson, true);
            $manifest = is_array($decoded) ? $decoded : [];
        }
        if ($components['database']['available']) {
            $sqlStream = $zip->getStream('database/database.sql');
            if (!is_resource($sqlStream)) {
                throw new RuntimeException('تعذر قراءة ملف قاعدة البيانات داخل النسخة.');
            }
            $hash = hash_init('sha256');
            $signature = '';
            while (!feof($sqlStream)) {
                $chunk = fread($sqlStream, 65536);
                if ($chunk === false) {
                    fclose($sqlStream);
                    throw new RuntimeException('تعذر فحص ملف قاعدة البيانات داخل النسخة.');
                }
                if (strlen($signature) < 4096) {
                    $signature .= substr($chunk, 0, 4096 - strlen($signature));
                }
                hash_update($hash, $chunk);
            }
            fclose($sqlStream);
            if (!str_contains($signature, 'Zuhur Baghdad database backup')) {
                throw new RuntimeException('ملف قاعدة البيانات داخل النسخة غير معتمد.');
            }
            if (!empty($manifest['database_sha256']) && !hash_equals((string) $manifest['database_sha256'], hash_final($hash))) {
                throw new RuntimeException('بصمة قاعدة البيانات لا تطابق النسخة الأصلية.');
            }
        }
        if (!$components['database']['available'] && !$components['application']['available']) {
            throw new RuntimeException('النسخة لا تحتوي قاعدة بيانات أو ملفات نظام قابلة للاستعادة.');
        }
        return [
            'name' => basename($path),
            'size' => filesize($path) ?: 0,
            'created_at' => date('Y-m-d H:i:s', filemtime($path) ?: time()),
            'entries_count' => $zip->numFiles,
            'uncompressed_size' => $totalSize,
            'components' => $components,
            'manifest' => $manifest,
        ];
    } finally {
        $zip->close();
    }
}

function developer_store_uploaded_backup(array $file): string
{
    $error = (int) ($file['error'] ?? UPLOAD_ERR_NO_FILE);
    if ($error !== UPLOAD_ERR_OK) {
        throw new RuntimeException('تعذر رفع ملف النسخة الاحتياطية. رمز الرفع: ' . $error);
    }
    $temporary = (string) ($file['tmp_name'] ?? '');
    $size = (int) ($file['size'] ?? 0);
    if ($temporary === '' || $size <= 0) {
        throw new RuntimeException('ملف النسخة الاحتياطية فارغ.');
    }
    $name = 'zuhur-full-' . date('Ymd-His') . '-' . bin2hex(random_bytes(3)) . '.zip';
    $path = developer_backup_directory() . '/' . $name;
    if (!move_uploaded_file($temporary, $path)) {
        throw new RuntimeException('تعذر حفظ ملف النسخة في مجلد النسخ المحمي.');
    }
    @chmod($path, 0600);
    try {
        developer_inspect_backup($path);
    } catch (Throwable $exception) {
        @unlink($path);
        throw $exception;
    }
    return $name;
}

function developer_sql_dump_execute(PDO $pdo, string $path): int
{
    $handle = fopen($path, 'rb');
    if (!$handle) {
        throw new RuntimeException('تعذر فتح ملف قاعدة البيانات المستخرج.');
    }
    $statement = '';
    $quote = null;
    $escaped = false;
    $executed = 0;
    try {
        while (!feof($handle)) {
            $chunk = fread($handle, 65536);
            if ($chunk === false) {
                throw new RuntimeException('تعذر قراءة ملف قاعدة البيانات.');
            }
            $length = strlen($chunk);
            for ($index = 0; $index < $length; $index++) {
                $character = $chunk[$index];
                $statement .= $character;
                if ($quote !== null) {
                    if ($escaped) {
                        $escaped = false;
                    } elseif ($character === '\\') {
                        $escaped = true;
                    } elseif ($character === $quote) {
                        $quote = null;
                    }
                    continue;
                }
                if ($character === "'" || $character === '"' || $character === '`') {
                    $quote = $character;
                    continue;
                }
                if ($character === ';') {
                    $sql = trim($statement);
                    $statement = '';
                    if ($sql !== '' && $sql !== ';') {
                        $pdo->exec($sql);
                        $executed++;
                    }
                }
            }
        }
        $sql = trim($statement);
        if ($sql !== '') {
            $pdo->exec($sql);
            $executed++;
        }
    } finally {
        fclose($handle);
    }
    return $executed;
}

function developer_remove_directory(string $directory): void
{
    if (!is_dir($directory)) {
        return;
    }
    $iterator = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($directory, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::CHILD_FIRST
    );
    foreach ($iterator as $item) {
        $item->isDir() ? @rmdir($item->getPathname()) : @unlink($item->getPathname());
    }
    @rmdir($directory);
}

function developer_restore_file_components(ZipArchive $zip, array $selected): int
{
    $stage = sys_get_temp_dir() . '/zuhur-restore-' . bin2hex(random_bytes(8));
    if (!mkdir($stage, 0700, true) && !is_dir($stage)) {
        throw new RuntimeException('تعذر إنشاء مساحة الاستعادة المؤقتة.');
    }
    $files = [];
    try {
        for ($index = 0; $index < $zip->numFiles; $index++) {
            $stat = $zip->statIndex($index);
            $entry = (string) ($stat['name'] ?? '');
            $component = developer_backup_entry_component($entry);
            if ($component === null || $component === 'database' || !in_array($component, $selected, true)) {
                continue;
            }
            $relative = substr($entry, strlen('application/'));
            if (!developer_zip_entry_is_safe($relative)) {
                throw new RuntimeException('تم رفض مسار ملف غير آمن أثناء الاستعادة.');
            }
            $source = $zip->getStream($entry);
            if (!is_resource($source)) {
                throw new RuntimeException('تعذر قراءة الملف من النسخة: ' . $relative);
            }
            $stagedPath = $stage . '/' . $relative;
            $stagedDirectory = dirname($stagedPath);
            if (!is_dir($stagedDirectory) && !mkdir($stagedDirectory, 0700, true) && !is_dir($stagedDirectory)) {
                fclose($source);
                throw new RuntimeException('تعذر تجهيز مسار الملف: ' . $relative);
            }
            $target = fopen($stagedPath, 'wb');
            if (!$target) {
                fclose($source);
                throw new RuntimeException('تعذر تجهيز الملف: ' . $relative);
            }
            stream_copy_to_stream($source, $target);
            fclose($source);
            fclose($target);
            $files[$relative] = $stagedPath;
        }

        foreach ($files as $relative => $stagedPath) {
            $destination = BASE_PATH . '/' . $relative;
            $directory = dirname($destination);
            if (!is_dir($directory) && !mkdir($directory, str_starts_with($relative, 'storage/private/') ? 0700 : 0755, true) && !is_dir($directory)) {
                throw new RuntimeException('تعذر إنشاء مجلد الاستعادة: ' . $relative);
            }
            $temporaryDestination = $destination . '.restore-' . bin2hex(random_bytes(3));
            if (!copy($stagedPath, $temporaryDestination) || !rename($temporaryDestination, $destination)) {
                @unlink($temporaryDestination);
                throw new RuntimeException('تعذر استعادة الملف: ' . $relative);
            }
            @chmod($destination, str_starts_with($relative, 'storage/private/') || str_starts_with($relative, 'config/') ? 0600 : 0644);
        }
        return count($files);
    } finally {
        developer_remove_directory($stage);
    }
}

function developer_restore_database(PDO $pdo, ZipArchive $zip): int
{
    $stream = $zip->getStream('database/database.sql');
    if (!is_resource($stream)) {
        throw new RuntimeException('ملف قاعدة البيانات غير موجود داخل النسخة.');
    }
    $temporary = tempnam(sys_get_temp_dir(), 'zuhur-db-restore-');
    if ($temporary === false) {
        fclose($stream);
        throw new RuntimeException('تعذر تجهيز ملف قاعدة البيانات المؤقت.');
    }
    $target = fopen($temporary, 'wb');
    if (!$target) {
        fclose($stream);
        @unlink($temporary);
        throw new RuntimeException('تعذر كتابة ملف قاعدة البيانات المؤقت.');
    }
    stream_copy_to_stream($stream, $target);
    fclose($stream);
    fclose($target);

    try {
        $pdo->exec('SET FOREIGN_KEY_CHECKS=0');
        $objects = $pdo->query('SHOW FULL TABLES')->fetchAll(PDO::FETCH_NUM);
        foreach ($objects as $object) {
            if (strtoupper((string) ($object[1] ?? '')) === 'VIEW') {
                $pdo->exec('DROP VIEW IF EXISTS `' . str_replace('`', '``', (string) $object[0]) . '`');
            }
        }
        foreach ($objects as $object) {
            if (strtoupper((string) ($object[1] ?? 'BASE TABLE')) !== 'VIEW') {
                $pdo->exec('DROP TABLE IF EXISTS `' . str_replace('`', '``', (string) $object[0]) . '`');
            }
        }
        return developer_sql_dump_execute($pdo, $temporary);
    } finally {
        try {
            $pdo->exec('SET FOREIGN_KEY_CHECKS=1');
        } catch (Throwable) {
        }
        @unlink($temporary);
    }
}

function developer_restore_backup(PDO $pdo, string $path, array $selected): array
{
    throw new RuntimeException('استعادة النسخ عبر الويب معطلة في UAT.');
}

function developer_private_directory(): string
{
    $directory = BASE_PATH . '/storage/private';
    if (!is_dir($directory) && !mkdir($directory, 0700, true) && !is_dir($directory)) {
        throw new RuntimeException('تعذر إنشاء مجلد الإعدادات الخاصة.');
    }
    return $directory;
}

function developer_google_config(): array
{
    return [];
}

function developer_save_google_config(array $config): void
{
    throw new RuntimeException('رفع النسخ إلى Google Drive معطل في UAT.');
}

function developer_http_post(string $url, array $fields): array
{
    if (!function_exists('curl_init')) {
        throw new RuntimeException('امتداد cURL غير مفعل على الخادم.');
    }
    $curl = curl_init($url);
    curl_setopt_array($curl, [
        CURLOPT_POST => true,
        CURLOPT_POSTFIELDS => http_build_query($fields),
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT => 45,
        CURLOPT_HTTPHEADER => ['Content-Type: application/x-www-form-urlencoded'],
    ]);
    $body = curl_exec($curl);
    $status = (int) curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
    $error = curl_error($curl);
    curl_close($curl);
    $decoded = is_string($body) ? json_decode($body, true) : null;
    if ($status < 200 || $status >= 300 || !is_array($decoded)) {
        throw new RuntimeException('فشل اتصال Google: ' . ($decoded['error_description'] ?? $decoded['error'] ?? $error ?: 'HTTP ' . $status));
    }
    return $decoded;
}

function developer_google_access_token(array $config): string
{
    foreach (['client_id', 'client_secret', 'refresh_token'] as $key) {
        if (empty($config[$key])) {
            throw new RuntimeException('ربط Google Drive غير مكتمل.');
        }
    }
    $response = developer_http_post('https://oauth2.googleapis.com/token', [
        'client_id' => $config['client_id'],
        'client_secret' => $config['client_secret'],
        'refresh_token' => $config['refresh_token'],
        'grant_type' => 'refresh_token',
    ]);
    return (string) ($response['access_token'] ?? throw new RuntimeException('لم ترجع Google رمز وصول.'));
}

function developer_google_upload(string $path, array $config): string
{
    if (!is_file($path) || !function_exists('curl_init')) {
        throw new RuntimeException('ملف النسخة أو امتداد cURL غير متاح.');
    }
    $token = developer_google_access_token($config);
    $metadata = ['name' => basename($path)];
    if (!empty($config['folder_id'])) {
        $metadata['parents'] = [(string) $config['folder_id']];
    }

    $headers = [];
    $curl = curl_init('https://www.googleapis.com/upload/drive/v3/files?uploadType=resumable&fields=id,name');
    $metadataJson = json_encode($metadata, JSON_UNESCAPED_SLASHES);
    curl_setopt_array($curl, [
        CURLOPT_POST => true,
        CURLOPT_POSTFIELDS => $metadataJson,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_HEADERFUNCTION => static function ($curl, string $header) use (&$headers): int {
            $length = strlen($header);
            $parts = explode(':', $header, 2);
            if (count($parts) === 2) {
                $headers[strtolower(trim($parts[0]))] = trim($parts[1]);
            }
            return $length;
        },
        CURLOPT_TIMEOUT => 45,
        CURLOPT_HTTPHEADER => [
            'Authorization: Bearer ' . $token,
            'Content-Type: application/json; charset=UTF-8',
            'Content-Length: ' . strlen((string) $metadataJson),
            'X-Upload-Content-Type: application/zip',
            'X-Upload-Content-Length: ' . filesize($path),
        ],
    ]);
    curl_exec($curl);
    $status = (int) curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
    $error = curl_error($curl);
    curl_close($curl);
    $location = (string) ($headers['location'] ?? '');
    if ($status < 200 || $status >= 300 || $location === '') {
        throw new RuntimeException('تعذر بدء رفع Google Drive: ' . ($error ?: 'HTTP ' . $status));
    }

    $handle = fopen($path, 'rb');
    $curl = curl_init($location);
    curl_setopt_array($curl, [
        CURLOPT_UPLOAD => true,
        CURLOPT_INFILE => $handle,
        CURLOPT_INFILESIZE => filesize($path),
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT => 0,
        CURLOPT_HTTPHEADER => ['Authorization: Bearer ' . $token, 'Content-Type: application/zip'],
    ]);
    $body = curl_exec($curl);
    $status = (int) curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
    $error = curl_error($curl);
    curl_close($curl);
    fclose($handle);
    $result = is_string($body) ? json_decode($body, true) : null;
    if ($status < 200 || $status >= 300 || !is_array($result) || empty($result['id'])) {
        throw new RuntimeException('فشل رفع النسخة إلى Google Drive: ' . ($error ?: 'HTTP ' . $status));
    }
    return (string) $result['id'];
}

function developer_log_rows(bool $databaseOnly = false, int $limit = 120): array
{
    $path = app_log_path();
    if (!is_file($path)) {
        return [];
    }
    $lines = file($path, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [];
    if ($databaseOnly) {
        $lines = array_values(array_filter($lines, static fn(string $line): bool => str_contains($line, 'SQLSTATE') || str_contains($line, 'Database')));
    }
    return array_reverse(array_slice($lines, -$limit));
}

function developer_check(string $label, bool $passed, string $detail): array
{
    return ['label' => $label, 'passed' => $passed, 'detail' => $detail];
}

function developer_checked_call(string $label, callable $callback): array
{
    try {
        $result = $callback();
        if (is_array($result)) {
            return developer_check($label, (bool) ($result['passed'] ?? false), (string) ($result['detail'] ?? '-'));
        }
        return developer_check($label, (bool) $result, (bool) $result ? 'سليم' : 'فشل الاختبار');
    } catch (Throwable $exception) {
        return developer_check($label, false, 'تعذر الفحص: ' . $exception->getMessage());
    }
}

function developer_system_checks(PDO $pdo): array
{
    $mysqlTimeZone = developer_checked_call('توقيت MySQL', static function () use ($pdo): array {
        $value = (string) $pdo->query('SELECT @@session.time_zone')->fetchColumn();
        return ['passed' => $value === '+03:00', 'detail' => $value];
    });

    return [
        developer_check('إصدار PHP', version_compare(PHP_VERSION, '8.0.0', '>='), PHP_VERSION),
        developer_checked_call('اتصال قاعدة البيانات', static function () use ($pdo): array {
            $passed = (bool) $pdo->query('SELECT 1')->fetchColumn();
            return ['passed' => $passed, 'detail' => $passed ? 'الاتصال والاستعلام يعملان' : 'لم يُرجع الاستعلام نتيجة'];
        }),
        developer_check('توقيت PHP', date_default_timezone_get() === 'Asia/Baghdad', date_default_timezone_get()),
        $mysqlTimeZone,
        developer_check('مجلد السجلات', is_writable(dirname(app_log_path())), dirname(app_log_path())),
        developer_check('مجلد الرفع', is_dir(BASE_PATH . '/uploads') && is_writable(BASE_PATH . '/uploads'), BASE_PATH . '/uploads'),
        developer_check('امتداد ZIP', class_exists(ZipArchive::class), class_exists(ZipArchive::class) ? 'متاح' : 'غير مفعل'),
        developer_check('امتداد cURL', function_exists('curl_init'), function_exists('curl_init') ? 'متاح' : 'غير مفعل'),
        developer_check('خط ثمانية', is_file(BASE_PATH . '/assets/fonts/thmanyahsans-bold.ttf') && is_file(BASE_PATH . '/assets/fonts/thmanyahsans-regular.otf'), 'ملفات الخطوط'),
    ];
}

function developer_database_checks(PDO $pdo): array
{
    return [
        developer_checked_call('عدد الجداول', static function () use ($pdo): array {
            $count = (int) $pdo->query("SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE()")->fetchColumn();
            return ['passed' => $count >= 20, 'detail' => (string) $count];
        }),
        developer_checked_call('ترميز الاتصال', static function () use ($pdo): array {
            $charset = (string) $pdo->query('SELECT @@character_set_connection')->fetchColumn();
            return ['passed' => strtolower($charset) === 'utf8mb4', 'detail' => $charset];
        }),
        developer_checked_call('توازن السندات', static function () use ($pdo): array {
            if (!database_table_exists($pdo, 'vouchers')) {
                return ['passed' => false, 'detail' => 'جدول السندات غير موجود'];
            }
            $count = (int) fetch_value($pdo, 'SELECT COUNT(*) FROM vouchers WHERE deleted_at IS NULL AND ABS(total_debit-total_credit) > 0.01', [], 0);
            return ['passed' => $count === 0, 'detail' => $count === 0 ? 'كل السندات متوازنة' : $count . ' سند غير متوازن'];
        }),
        developer_checked_call('سلامة مدفوعات الطلاب', static function () use ($pdo): array {
            if (!database_table_exists($pdo, 'payments') || !database_table_exists($pdo, 'students')) {
                return ['passed' => false, 'detail' => 'جداول المدفوعات أو الطلاب غير مكتملة'];
            }
            $count = (int) fetch_value($pdo, 'SELECT COUNT(*) FROM payments LEFT JOIN students ON students.id=payments.student_id WHERE payments.deleted_at IS NULL AND students.id IS NULL', [], 0);
            return ['passed' => $count === 0, 'detail' => $count === 0 ? 'لا توجد مدفوعات يتيمة' : $count . ' مدفوعة يتيمة'];
        }),
        developer_checked_call('سلامة تخصيص المدفوعات', static function () use ($pdo): array {
            if (!database_table_exists($pdo, 'payment_allocations')) {
                return ['passed' => false, 'detail' => 'جدول تخصيص المدفوعات غير موجود'];
            }
            $count = (int) fetch_value(
                $pdo,
                'SELECT COUNT(*) FROM payment_allocations pa LEFT JOIN payments p ON p.id=pa.payment_id LEFT JOIN installments i ON i.id=pa.installment_id WHERE p.id IS NULL OR i.id IS NULL',
                [],
                0
            );
            return ['passed' => $count === 0, 'detail' => $count === 0 ? 'كل التخصيصات مرتبطة' : $count . ' تخصيص يتيم'];
        }),
    ];
}

function developer_security_checks(): array
{
    $secure = !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off';
    $cookie = session_get_cookie_params();
    $databaseConfigPath = BASE_PATH . '/config/database.local.php';
    $databaseConfigProtected = developer_database_config_is_protected($databaseConfigPath);
    $databaseConfigMode = developer_file_permission($databaseConfigPath);
    return [
        developer_check('اتصال HTTPS', $secure, $secure ? 'مفعل' : 'يجب تفعيل شهادة SSL وإجبار HTTPS'),
        developer_check('إخفاء أخطاء PHP', ini_get('display_errors') === '0', 'display_errors=' . ini_get('display_errors')),
        developer_check('Cookie HttpOnly', !empty($cookie['httponly']), !empty($cookie['httponly']) ? 'مفعل' : 'غير مفعل'),
        developer_check('Cookie SameSite', strtolower((string) ($cookie['samesite'] ?? '')) === 'lax', (string) ($cookie['samesite'] ?? '-')),
        developer_check('Session Strict Mode', ini_get('session.use_strict_mode') === '1', 'session.use_strict_mode=' . ini_get('session.use_strict_mode')),
        developer_check('حماية محاولات الدخول', function_exists('login_rate_limit_remaining'), 'قفل مؤقت بعد خمس محاولات فاشلة'),
        developer_check(
            'حماية مجلد السجلات',
            developer_private_htaccess_is_valid(BASE_PATH . '/storage/logs/.htaccess'),
            'ملف منع الوصول المباشر'
        ),
        developer_check(
            'حماية النسخ الخاصة',
            developer_private_htaccess_is_valid(BASE_PATH . '/storage/backups/.htaccess'),
            'ملف منع الوصول المباشر'
        ),
        developer_check(
            'صلاحيات إعداد قاعدة البيانات',
            $databaseConfigProtected,
            is_file($databaseConfigPath)
                ? sprintf('%04o', $databaseConfigMode ?? 0)
                : 'تُستخدم متغيرات البيئة أو الإعداد الافتراضي'
        ),
    ];
}
