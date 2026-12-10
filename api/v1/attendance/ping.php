<?php
declare(strict_types=1);

require_once __DIR__ . '/../../../core/bootstrap.php';

if (!$pdo instanceof PDO) {
    attendance_json_response(['ok' => false, 'message' => 'قاعدة البيانات غير متاحة مؤقتاً.'], 503);
}
try {
    attendance_ensure_schema($pdo);
    $device = attendance_authenticate_device($pdo, attendance_bearer_token());
    $pdo->prepare('UPDATE attendance_devices SET last_seen_at=NOW(),last_ip=?,updated_at=NOW() WHERE id=?')
        ->execute([attendance_client_ip() ?: null, (int) $device['id']]);
    attendance_json_response(['ok' => true, 'device_code' => $device['device_code'], 'server_time' => date(DATE_ATOM)]);
} catch (Throwable $exception) {
    attendance_json_response(['ok' => false, 'message' => $exception->getMessage()], 401);
}
