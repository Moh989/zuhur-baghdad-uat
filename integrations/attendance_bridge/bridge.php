<?php
declare(strict_types=1);

function bridge_fail(string $message, int $code = 1): never
{
    fwrite(STDERR, '[' . date('Y-m-d H:i:s') . '] ' . $message . PHP_EOL);
    exit($code);
}

function bridge_config(): array
{
    $phpPath = __DIR__ . '/config.php';
    $jsonPath = __DIR__ . '/config.json';
    if (is_file($jsonPath)) {
        $decoded = json_decode((string) file_get_contents($jsonPath), true);
        $config = is_array($decoded) ? $decoded : [];
    } elseif (is_file($phpPath)) {
        $config = require $phpPath;
    } else {
        bridge_fail('Missing config.php or config.json. Run setup-service.bat first.');
    }
    $hasSingleSource = is_array($config) && !empty($config['api_url']) && !empty($config['token']) && !empty($config['device_code']);
    $hasMultipleSources = is_array($config) && !empty($config['api_url']) && !empty($config['sources']) && is_array($config['sources']);
    if (!$hasSingleSource && !$hasMultipleSources) {
        bridge_fail('Attendance bridge configuration is incomplete.');
    }
    return $config;
}

function bridge_absolute_path(string $path): string
{
    $path = trim($path);
    if ($path === '') {
        return __DIR__;
    }
    if (preg_match('~^(?:[A-Za-z]:[\\\\/]|/|\\\\\\\\)~', $path)) {
        return $path;
    }
    return __DIR__ . DIRECTORY_SEPARATOR . str_replace(['/', '\\'], DIRECTORY_SEPARATOR, $path);
}

function bridge_sources(array $config): array
{
    $sourceRows = !empty($config['sources']) && is_array($config['sources']) ? $config['sources'] : [$config];
    $sources = [];
    foreach ($sourceRows as $index => $source) {
        if (!is_array($source)) {
            bridge_fail('Invalid source at index ' . $index . '.');
        }
        $normalized = array_merge($config, $source);
        unset($normalized['sources']);
        $code = trim((string) ($normalized['device_code'] ?? ''));
        $token = trim((string) ($normalized['token'] ?? ''));
        $apiUrl = trim((string) ($normalized['api_url'] ?? ''));
        if ($code === '' || $token === '' || $apiUrl === '') {
            bridge_fail('Source ' . ($index + 1) . ' is missing api_url, token, or device_code.');
        }
        $normalized['outbox_directory'] = bridge_absolute_path((string) ($normalized['outbox_directory'] ?? ('outbox/' . $code)));
        $normalized['archive_directory'] = bridge_absolute_path((string) ($normalized['archive_directory'] ?? ('archive/' . $code)));
        $normalized['name'] = trim((string) ($normalized['name'] ?? $code));
        $sources[] = $normalized;
    }
    return $sources;
}

function bridge_header_key(string $value): string
{
    $value = preg_replace('/^\xEF\xBB\xBF/', '', trim($value)) ?? trim($value);
    $value = strtolower($value);
    return trim((string) preg_replace('/[^a-z0-9]+/', '_', $value), '_');
}

function bridge_first(array $row, array $keys): string
{
    foreach ($keys as $key) {
        if (isset($row[$key]) && trim((string) $row[$key]) !== '') {
            return trim((string) $row[$key]);
        }
    }
    return '';
}

function bridge_csv_events(string $file): array
{
    $handle = fopen($file, 'rb');
    if (!$handle) {
        throw new RuntimeException('cannot read CSV');
    }
    try {
        $headers = fgetcsv($handle, null, ',', '"', '\\');
        if (!is_array($headers)) {
            throw new RuntimeException('CSV header is missing');
        }
        $headers = array_map(static fn(mixed $header): string => bridge_header_key((string) $header), $headers);
        $events = [];
        $line = 1;
        while (($values = fgetcsv($handle, null, ',', '"', '\\')) !== false) {
            $line++;
            if (count(array_filter($values, static fn(mixed $value): bool => trim((string) $value) !== '')) === 0) {
                continue;
            }
            $values = array_pad($values, count($headers), '');
            $row = array_combine($headers, array_slice($values, 0, count($headers)));
            if (!is_array($row)) {
                continue;
            }
            $timestamp = bridge_first($row, ['timestamp', 'event_at', 'datetime', 'date_time', 'punch_time', 'time']);
            if ($timestamp === '' && isset($row['date'], $row['time'])) {
                $timestamp = trim((string) $row['date'] . ' ' . (string) $row['time']);
            }
            $biometric = bridge_first($row, ['biometric_code', 'user_id', 'userid', 'pin', 'enroll_id', 'enroll_number', 'ac_no', 'no']);
            $employeeCode = bridge_first($row, ['employee_code', 'employee_id']);
            $eventId = bridge_first($row, ['event_id', 'log_id', 'record_id', 'id']);
            if ($eventId === '') {
                $eventId = hash('sha256', basename($file) . '|' . $line . '|' . $biometric . '|' . $employeeCode . '|' . $timestamp);
            }
            $events[] = [
                'event_id' => $eventId,
                'biometric_code' => $biometric,
                'employee_code' => $employeeCode,
                'timestamp' => $timestamp,
                'type' => bridge_first($row, ['type', 'state', 'punch_state', 'direction']) ?: 'auto',
                'method' => bridge_first($row, ['method', 'verify_mode', 'verification_method']) ?: 'fingerprint',
            ];
        }
        return $events;
    } finally {
        fclose($handle);
    }
}

function bridge_file_events(string $file): array
{
    if (strtolower(pathinfo($file, PATHINFO_EXTENSION)) === 'csv') {
        return bridge_csv_events($file);
    }
    $decoded = json_decode((string) file_get_contents($file), true);
    if (!is_array($decoded)) {
        throw new RuntimeException('invalid JSON');
    }
    return isset($decoded['events']) && is_array($decoded['events']) ? $decoded['events'] : $decoded;
}

function bridge_send(array $config, array $events): array
{
    $body = json_encode(['device_code' => $config['device_code'], 'events' => $events], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    $curl = curl_init((string) $config['api_url']);
    curl_setopt_array($curl, [
        CURLOPT_POST => true,
        CURLOPT_POSTFIELDS => $body,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_CONNECTTIMEOUT => 15,
        CURLOPT_TIMEOUT => max(15, (int) ($config['timeout_seconds'] ?? 45)),
        CURLOPT_HTTPHEADER => [
            'Authorization: Bearer ' . $config['token'],
            'Content-Type: application/json; charset=utf-8',
            'Accept: application/json',
        ],
    ]);
    $response = curl_exec($curl);
    $status = (int) curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
    $error = curl_error($curl);
    curl_close($curl);
    $result = is_string($response) ? json_decode($response, true) : null;
    if ($status < 200 || $status >= 300 || !is_array($result) || empty($result['ok'])) {
        return ['ok' => false, 'message' => $error ?: 'HTTP ' . $status . ' ' . (string) $response];
    }
    return ['ok' => true, 'result' => $result];
}

function bridge_ping(array $source): array
{
    $url = preg_replace('~events\.php(?:\?.*)?$~', 'ping.php', (string) $source['api_url']) ?: '';
    $curl = curl_init($url);
    curl_setopt_array($curl, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_CONNECTTIMEOUT => 15,
        CURLOPT_TIMEOUT => 30,
        CURLOPT_HTTPHEADER => [
            'Authorization: Bearer ' . $source['token'],
            'Accept: application/json',
        ],
    ]);
    $response = curl_exec($curl);
    $status = (int) curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
    $error = curl_error($curl);
    curl_close($curl);
    $decoded = is_string($response) ? json_decode($response, true) : null;
    if ($status < 200 || $status >= 300 || !is_array($decoded) || empty($decoded['ok'])) {
        return ['ok' => false, 'message' => $error ?: 'HTTP ' . $status];
    }
    return ['ok' => true, 'device_code' => $decoded['device_code'] ?? $source['device_code']];
}

if (($argv[1] ?? '') === '--validate') {
    $file = (string) ($argv[2] ?? '');
    if ($file === '' || !is_file($file)) {
        bridge_fail('Usage: php bridge.php --validate attendance-file.json|csv');
    }
    try {
        $events = bridge_file_events($file);
        fwrite(STDOUT, json_encode(['ok' => true, 'file' => basename($file), 'events' => count($events)], JSON_UNESCAPED_UNICODE) . PHP_EOL);
        exit(0);
    } catch (Throwable $exception) {
        bridge_fail($exception->getMessage());
    }
}

$config = bridge_config();
if (!function_exists('curl_init')) {
    bridge_fail('PHP cURL extension is required.');
}
$sources = bridge_sources($config);
$logs = __DIR__ . '/logs';
$directories = [$logs];
foreach ($sources as $source) {
    $directories[] = $source['outbox_directory'];
    $directories[] = $source['archive_directory'];
}
foreach (array_unique($directories) as $directory) {
    if (!is_dir($directory) && !mkdir($directory, 0700, true) && !is_dir($directory)) {
        bridge_fail('Cannot create directory: ' . $directory);
    }
}

if (($argv[1] ?? '') === '--prepare') {
    fwrite(STDOUT, json_encode(['ok' => true, 'sources' => count($sources), 'directories' => count(array_unique($directories))], JSON_UNESCAPED_UNICODE) . PHP_EOL);
    exit(0);
}
if (($argv[1] ?? '') === '--test') {
    $failedTests = 0;
    foreach ($sources as $source) {
        $result = bridge_ping($source);
        fwrite(STDOUT, '[' . ($result['ok'] ? 'OK' : 'FAIL') . '] ' . $source['device_code'] . ($result['ok'] ? '' : ': ' . $result['message']) . PHP_EOL);
        $failedTests += $result['ok'] ? 0 : 1;
    }
    exit($failedTests === 0 ? 0 : 1);
}

$lock = fopen(__DIR__ . '/bridge.lock', 'c+');
if (!$lock || !flock($lock, LOCK_EX | LOCK_NB)) {
    fwrite(STDOUT, "Another attendance bridge process is running.\n");
    exit(0);
}

$sent = 0;
$failed = 0;
$eventsSent = 0;
$sourceResults = [];
foreach ($sources as $source) {
    $files = array_merge(
        glob(rtrim((string) $source['outbox_directory'], '/\\') . DIRECTORY_SEPARATOR . '*.json') ?: [],
        glob(rtrim((string) $source['outbox_directory'], '/\\') . DIRECTORY_SEPARATOR . '*.csv') ?: []
    );
    sort($files, SORT_NATURAL);
    $sourceSent = 0;
    $sourceFailed = 0;
    foreach ($files as $file) {
        try {
            $events = bridge_file_events($file);
            if (!$events) {
                throw new RuntimeException('file has no attendance events');
            }
            foreach (array_chunk($events, 1000) as $chunk) {
                $result = bridge_send($source, $chunk);
                if (empty($result['ok'])) {
                    throw new RuntimeException((string) ($result['message'] ?? 'send failed'));
                }
                $eventsSent += count($chunk);
            }
            $destination = rtrim((string) $source['archive_directory'], '/\\') . DIRECTORY_SEPARATOR . date('Ymd-His') . '-' . substr(hash_file('sha256', $file), 0, 8) . '-' . basename($file);
            if (!rename($file, $destination)) {
                throw new RuntimeException('sent but cannot archive file');
            }
            $sent++;
            $sourceSent++;
        } catch (Throwable $exception) {
            fwrite(STDERR, '[' . date('Y-m-d H:i:s') . '] ' . $source['device_code'] . '/' . basename($file) . ': ' . $exception->getMessage() . PHP_EOL);
            $failed++;
            $sourceFailed++;
        }
    }
    $sourceResults[] = ['device_code' => $source['device_code'], 'sent_files' => $sourceSent, 'failed_files' => $sourceFailed];
}

flock($lock, LOCK_UN);
fclose($lock);
fwrite(STDOUT, json_encode(['ok' => $failed === 0, 'sources' => $sourceResults, 'sent_files' => $sent, 'sent_events' => $eventsSent, 'failed_files' => $failed], JSON_UNESCAPED_UNICODE) . PHP_EOL);
exit($failed === 0 ? 0 : 1);
