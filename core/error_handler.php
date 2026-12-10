<?php
declare(strict_types=1);

function app_log_path(): string
{
    return BASE_PATH . '/storage/logs/app.log';
}

function app_boot_error_logger(): void
{
    $logDirectory = dirname(app_log_path());
    if (!is_dir($logDirectory)) {
        @mkdir($logDirectory, 0755, true);
    }

    ini_set('log_errors', '1');
    ini_set('error_log', app_log_path());
    ini_set('display_errors', '0');
    error_reporting(E_ALL);
}

function app_error_reference(): string
{
    return 'ERR-' . date('Ymd-His') . '-' . bin2hex(random_bytes(3));
}

function app_log_throwable(Throwable $exception, string $reference): void
{
    $previousDetails = '';
    $previous = $exception->getPrevious();
    while ($previous instanceof Throwable) {
        $previousDetails .= sprintf(
            '%sCaused by: %s in %s:%d',
            PHP_EOL,
            $previous->getMessage(),
            $previous->getFile(),
            $previous->getLine()
        );
        $previous = $previous->getPrevious();
    }

    error_log(sprintf(
        '[%s] %s in %s:%d%s%s%s',
        $reference,
        $exception->getMessage(),
        $exception->getFile(),
        $exception->getLine(),
        PHP_EOL,
        $exception->getTraceAsString(),
        $previousDetails
    ));
}

function app_render_fatal_page(string $reference): void
{
    if (!headers_sent()) {
        http_response_code(500);
        header('Content-Type: text/html; charset=UTF-8');
    }

    echo '<!doctype html><html lang="ar" dir="rtl"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">';
    echo '<title>خطأ في النظام</title><style>body{margin:0;font-family:Cairo,Tahoma,Arial,sans-serif;background:#f4f7f7;color:#1f2933;display:grid;place-items:center;min-height:100vh}.box{width:min(92%,560px);background:#fff;border:1px solid #d8e0e3;border-radius:10px;padding:28px;text-align:center;box-shadow:0 16px 34px rgba(31,41,51,.08)}h1{margin:0 0 10px;color:#0D6933;font-size:24px}p{margin:8px 0;color:#687782}.ref{display:inline-block;margin-top:14px;padding:8px 12px;border-radius:6px;background:#f4f8f7;color:#0D6933;font-weight:700}</style></head><body>';
    echo '<main class="box"><h1>حدث خطأ أثناء فتح النظام</h1><p>تم تسجيل الخطأ في ملف السجل، يرجى مراجعة الاستضافة أو إرسال الرقم المرجعي للمطور.</p><span class="ref">' . htmlspecialchars($reference, ENT_QUOTES, 'UTF-8') . '</span></main>';
    echo '</body></html>';
}

function app_register_error_handlers(): void
{
    set_exception_handler(static function (Throwable $exception): void {
        $reference = app_error_reference();
        app_log_throwable($exception, $reference);
        app_render_fatal_page($reference);
    });

    register_shutdown_function(static function (): void {
        $error = error_get_last();
        if (!$error) {
            return;
        }

        $fatalTypes = [E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR, E_USER_ERROR];
        if (!in_array((int) $error['type'], $fatalTypes, true)) {
            return;
        }

        $reference = app_error_reference();
        error_log(sprintf(
            '[%s] Fatal error: %s in %s:%d',
            $reference,
            $error['message'] ?? 'Unknown fatal error',
            $error['file'] ?? 'unknown',
            $error['line'] ?? 0
        ));

        if (headers_sent() && ob_get_length() !== false) {
            return;
        }

        app_render_fatal_page($reference);
    });
}
