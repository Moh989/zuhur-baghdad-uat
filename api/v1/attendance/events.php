<?php
declare(strict_types=1);

require_once __DIR__ . '/../../../core/bootstrap.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Allow: POST');
    attendance_json_response(['ok' => false, 'message' => 'استخدم POST لإرسال البصمات.'], 405);
}
if (!$pdo instanceof PDO) {
    attendance_json_response(['ok' => false, 'message' => 'قاعدة البيانات غير متاحة مؤقتاً.'], 503);
}

try {
    attendance_ensure_schema($pdo);
    $device = attendance_authenticate_device($pdo, attendance_bearer_token());
} catch (Throwable $exception) {
    attendance_json_response(['ok' => false, 'message' => $exception->getMessage()], 401);
}

try {
    $contentLength = (int) ($_SERVER['CONTENT_LENGTH'] ?? 0);
    if ($contentLength > 2 * 1024 * 1024) {
        throw new RuntimeException('حجم الطلب يتجاوز 2MB.');
    }
    $raw = file_get_contents('php://input');
    $payload = is_string($raw) ? json_decode($raw, true) : null;
    if (!is_array($payload) || !isset($payload['events']) || !is_array($payload['events'])) {
        throw new RuntimeException('أرسل JSON يحتوي على مصفوفة events.');
    }
    if (!empty($payload['device_code']) && !hash_equals((string) $device['device_code'], trim((string) $payload['device_code']))) {
        throw new RuntimeException('رمز الجهاز في الطلب لا يطابق Token المستخدم.');
    }
    $result = attendance_ingest_events($pdo, $device, $payload['events']);
    try {
        $processing = attendance_process_pending($pdo, 1000);
    } catch (Throwable $processingException) {
        // Ingestion already succeeded. Keep the events queued for the minute
        // cron instead of reporting a false delivery failure to Windows.
        $processing = [
            'processed' => 0,
            'rejected' => 0,
            'queued' => (int) ($result['accepted'] ?? 0),
            'message' => 'تم الاستلام وستكتمل المطابقة في المعالجة التالية.',
        ];
        error_log('[attendance-live-processing] ' . $processingException->getMessage());
    }
    attendance_json_response([
        'ok' => true,
        'device_code' => $device['device_code'],
        'received_at' => date(DATE_ATOM),
        'result' => $result,
        'processing' => $processing,
    ], 202);
} catch (Throwable $exception) {
    $reference = app_error_reference();
    app_log_throwable($exception, $reference);
    attendance_json_response(['ok' => false, 'message' => safe_exception_message($exception), 'reference' => $reference], 422);
}
