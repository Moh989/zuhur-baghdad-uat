<?php
declare(strict_types=1);

function app_absolute_url(string $path): string
{
    if (preg_match('#^https?://#i', $path)) {
        return $path;
    }

    $scheme = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https' : 'http';
    $host = $_SERVER['HTTP_HOST'] ?? 'localhost';

    return $scheme . '://' . $host . url($path);
}

function print_public_secret(PDO $pdo): string
{
    $secret = (string) fetch_value(
        $pdo,
        "SELECT setting_value FROM system_settings WHERE setting_key = 'print_public_secret' AND deleted_at IS NULL LIMIT 1",
        [],
        ''
    );

    if ($secret !== '') {
        return $secret;
    }

    $secret = bin2hex(random_bytes(32));
    $statement = $pdo->prepare(
        "INSERT INTO system_settings (setting_key, setting_value, setting_type, group_name, is_public, created_at)
         VALUES ('print_public_secret', ?, 'text', 'printing', 0, NOW())
         ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value), updated_at = NOW()"
    );
    $statement->execute([$secret]);

    return $secret;
}

function print_public_token(PDO $pdo, string $type, int $id, string $number): string
{
    $payload = $type . '|' . $id . '|' . $number;
    return substr(hash_hmac('sha256', $payload, print_public_secret($pdo)), 0, 40);
}

function print_public_token_valid(PDO $pdo, string $type, int $id, string $number, string $token): bool
{
    if ($token === '') {
        return false;
    }

    return hash_equals(print_public_token($pdo, $type, $id, $number), $token);
}

function print_public_url(PDO $pdo, string $path, string $type, int $id, string $number): string
{
    $separator = str_contains($path, '?') ? '&' : '?';
    $path .= $separator . http_build_query([
        'public' => '1',
        'token' => print_public_token($pdo, $type, $id, $number),
    ]);

    return app_absolute_url($path);
}

function print_qr_image_src(string $url, int $size = 220): string
{
    $size = max(120, min(360, $size));

    static $cache = [];
    $cacheKey = $url . '|' . $size;

    if (isset($cache[$cacheKey])) {
        return $cache[$cacheKey];
    }

    $autoload = BASE_PATH . '/vendor/autoload.php';
    if (is_file($autoload)) {
        require_once $autoload;
    }

    if (class_exists(\chillerlan\QRCode\QRCode::class) && class_exists(\chillerlan\QRCode\QROptions::class)) {
        $previousErrorReporting = error_reporting();
        error_reporting($previousErrorReporting & ~E_DEPRECATED);

        try {
            $options = new \chillerlan\QRCode\QROptions([
                'outputType' => \chillerlan\QRCode\QRCode::OUTPUT_IMAGE_PNG,
                'imageBase64' => true,
                'scale' => max(4, min(8, (int) floor($size / 42))),
                'eccLevel' => \chillerlan\QRCode\QRCode::ECC_M,
            ]);

            return $cache[$cacheKey] = (new \chillerlan\QRCode\QRCode($options))->render($url);
        } catch (Throwable) {
            // Keep a non-blocking fallback for installations without the image extension.
        } finally {
            error_reporting($previousErrorReporting);
        }
    }

    return 'https://api.qrserver.com/v1/create-qr-code/?' . http_build_query([
        'size' => $size . 'x' . $size,
        'margin' => 1,
        'format' => 'png',
        'data' => $url,
    ]);
}

function system_setting_value(?PDO $pdo, string $key, string $default = ''): string
{
    if (!$pdo || !database_table_exists($pdo, 'system_settings')) {
        return $default;
    }

    static $cache = [];
    $cacheKey = spl_object_id($pdo) . ':' . $key;
    if (array_key_exists($cacheKey, $cache)) {
        return $cache[$cacheKey];
    }

    try {
        $value = fetch_value(
            $pdo,
            'SELECT setting_value FROM system_settings WHERE setting_key = ? AND deleted_at IS NULL LIMIT 1',
            [$key],
            $default
        );
    } catch (Throwable) {
        return $default;
    }

    return $cache[$cacheKey] = trim((string) $value);
}

function school_logo_relative_path(?PDO $pdo = null): string
{
    $pdo ??= ($GLOBALS['pdo'] ?? null);
    $configured = ltrim(system_setting_value($pdo instanceof PDO ? $pdo : null, 'school_logo_path'), '/');
    if (preg_match('#^uploads/system/[A-Za-z0-9._-]+\.(?:png|jpe?g|webp)$#i', $configured)
        && is_file(BASE_PATH . '/' . $configured)) {
        return $configured;
    }

    return 'assets/img/logo.png';
}

function school_logo_url(?PDO $pdo = null): string
{
    return url(school_logo_relative_path($pdo));
}

function school_print_address(?PDO $pdo = null): string
{
    $pdo ??= ($GLOBALS['pdo'] ?? null);
    return system_setting_value($pdo instanceof PDO ? $pdo : null, 'school_address', 'بغداد - العراق');
}

function save_school_logo_upload(array $file): string
{
    $error = (int) ($file['error'] ?? UPLOAD_ERR_NO_FILE);
    if ($error === UPLOAD_ERR_NO_FILE) {
        throw new RuntimeException('لم يتم اختيار ملف شعار.');
    }
    if ($error !== UPLOAD_ERR_OK || !is_uploaded_file((string) ($file['tmp_name'] ?? ''))) {
        throw new RuntimeException('تعذر رفع ملف الشعار. حاول مرة أخرى.');
    }
    if ((int) ($file['size'] ?? 0) <= 0 || (int) $file['size'] > 3 * 1024 * 1024) {
        throw new RuntimeException('حجم الشعار يجب ألا يتجاوز 3 ميغابايت.');
    }

    $mime = (new finfo(FILEINFO_MIME_TYPE))->file((string) $file['tmp_name']);
    $extensions = ['image/png' => 'png', 'image/jpeg' => 'jpg', 'image/webp' => 'webp'];
    if (!isset($extensions[$mime])) {
        throw new RuntimeException('صيغة الشعار غير مدعومة. استخدم PNG أو JPG أو WEBP.');
    }

    $relativeDirectory = 'uploads/system';
    $absoluteDirectory = BASE_PATH . '/' . $relativeDirectory;
    if (!is_dir($absoluteDirectory) && !mkdir($absoluteDirectory, 0755, true) && !is_dir($absoluteDirectory)) {
        throw new RuntimeException('تعذر إنشاء مجلد شعار النظام.');
    }

    $relativePath = $relativeDirectory . '/school-logo-' . date('YmdHis') . '-' . bin2hex(random_bytes(4)) . '.' . $extensions[$mime];
    if (!move_uploaded_file((string) $file['tmp_name'], BASE_PATH . '/' . $relativePath)) {
        throw new RuntimeException('تعذر حفظ الشعار على الخادم.');
    }

    return $relativePath;
}

function print_logo_data_uri(?PDO $pdo = null): string
{
    $relativePath = school_logo_relative_path($pdo);
    static $cache = [];
    if (isset($cache[$relativePath])) {
        return $cache[$relativePath];
    }

    $logoPath = BASE_PATH . '/' . $relativePath;
    $contents = is_file($logoPath) ? @file_get_contents($logoPath) : false;

    if ($contents === false || $contents === '') {
        return $cache[$relativePath] = '';
    }

    $mime = (new finfo(FILEINFO_MIME_TYPE))->buffer($contents) ?: 'image/png';
    return $cache[$relativePath] = 'data:' . $mime . ';base64,' . base64_encode($contents);
}

function print_public_request(): bool
{
    return ($_GET['public'] ?? '') === '1';
}

function deny_public_print_access(): never
{
    http_response_code(403);
    echo '<!doctype html><html lang="ar" dir="rtl"><head><meta charset="utf-8"><title>رابط غير صالح</title><style>body{font-family:Arial,sans-serif;margin:0;min-height:100vh;display:grid;place-items:center;background:#f6f6f6;color:#111}.box{background:#fff;border:1px solid #ddd;padding:28px;max-width:420px;text-align:center}</style></head><body><div class="box"><h1>رابط غير صالح</h1><p>لا يمكن فتح هذه الفاتورة من دون رمز تحقق صحيح.</p></div></body></html>';
    exit;
}
