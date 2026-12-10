<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli-server') {
    http_response_code(404);
    exit;
}

$root = dirname(__DIR__);
$path = rawurldecode((string) parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH));
$file = realpath($root . $path);
if ($path === '/') {
    return false;
}

if ($file !== false && is_file($file) && str_starts_with($file, $root . DIRECTORY_SEPARATOR)) {
    $relative = substr($file, strlen($root));
    if (preg_match('~^/(?:assets|uploads)/.*\.(?:css|js|png|jpe?g|webp|gif|svg|ico|woff2?|otf|ttf)$~i', $relative)
        || preg_match('~^/(?:index|login|logout|dashboard|maintenance)\.php$|^/(?:modules|ajax|api|cron)/.*\.php$~', $relative)) {
        return false;
    }
}

http_response_code(404);
echo 'Not found.';
