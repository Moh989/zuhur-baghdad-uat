<?php
declare(strict_types=1);

require_once __DIR__ . '/../core/bootstrap.php';
require_login();

header('Content-Type: application/json; charset=utf-8');

if (!$pdo instanceof PDO) {
    http_response_code(503);
    echo json_encode(['ok' => false], JSON_UNESCAPED_UNICODE);
    exit;
}

touch_current_user_activity($pdo);

echo json_encode([
    'ok' => true,
    'idle_timeout_seconds' => session_lifetime_minutes($pdo) * 60,
    'server_time' => time(),
], JSON_UNESCAPED_UNICODE);
