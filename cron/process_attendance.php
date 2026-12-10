<?php
declare(strict_types=1);

require_once __DIR__ . '/../core/bootstrap.php';

$isCli = PHP_SAPI === 'cli';
$respond = static function (array $payload, int $status = 200) use ($isCli): never {
    if ($isCli) {
        fwrite($status >= 400 ? STDERR : STDOUT, json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . PHP_EOL);
        exit($status >= 400 ? 1 : 0);
    }
    attendance_json_response($payload, $status);
};

if (!$pdo instanceof PDO) {
    $respond(['ok' => false, 'message' => 'database unavailable'], 503);
}

try {
    attendance_ensure_schema($pdo);
    if (!$isCli) {
        $provided = trim((string) ($_GET['token'] ?? $_SERVER['HTTP_X_CRON_TOKEN'] ?? ''));
        $expected = attendance_cron_token($pdo);
        if ($provided === '' || !hash_equals($expected, $provided)) {
            $respond(['ok' => false, 'message' => 'forbidden'], 403);
        }
    }
    $result = attendance_process_pending($pdo, 1000);
    $respond(['ok' => true, 'processed_at' => date(DATE_ATOM), 'result' => $result]);
} catch (Throwable $exception) {
    $reference = app_error_reference();
    app_log_throwable($exception, $reference);
    $respond(['ok' => false, 'message' => safe_exception_message($exception), 'reference' => $reference], 500);
}
