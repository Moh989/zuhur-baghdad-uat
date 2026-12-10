<?php
declare(strict_types=1);

if (!extension_loaded('curl')) {
    fwrite(STDOUT, "SKIP: PHP cURL is unavailable.\n");
    exit(0);
}

$root = dirname(__DIR__);
$temporary = sys_get_temp_dir() . '/attendance-bridge-' . bin2hex(random_bytes(5));
if (!mkdir($temporary, 0700, true) && !is_dir($temporary)) {
    throw new RuntimeException('Cannot create temporary bridge directory.');
}

$removeTree = static function (string $directory) use (&$removeTree): void {
    if (!is_dir($directory)) {
        return;
    }
    foreach (scandir($directory) ?: [] as $entry) {
        if ($entry === '.' || $entry === '..') {
            continue;
        }
        $path = $directory . DIRECTORY_SEPARATOR . $entry;
        is_dir($path) ? $removeTree($path) : @unlink($path);
    }
    @rmdir($directory);
};

try {
    copy($root . '/integrations/attendance_bridge/bridge.php', $temporary . '/bridge.php');
    $config = [
        'api_url' => 'https://example.invalid/api/v1/attendance/events.php',
        'sources' => [
            ['device_code' => 'BLD1-DRIVERS', 'token' => 'token-1', 'outbox_directory' => 'outbox/BLD1-DRIVERS', 'archive_directory' => 'archive/BLD1-DRIVERS'],
            ['device_code' => 'BLD1-STAFF', 'token' => 'token-2', 'outbox_directory' => 'outbox/BLD1-STAFF', 'archive_directory' => 'archive/BLD1-STAFF'],
            ['device_code' => 'BLD2-DRIVERS', 'token' => 'token-3', 'outbox_directory' => 'outbox/BLD2-DRIVERS', 'archive_directory' => 'archive/BLD2-DRIVERS'],
            ['device_code' => 'BLD2-STAFF', 'token' => 'token-4', 'outbox_directory' => 'outbox/BLD2-STAFF', 'archive_directory' => 'archive/BLD2-STAFF'],
        ],
    ];
    file_put_contents($temporary . '/config.json', json_encode($config, JSON_UNESCAPED_SLASHES));
    $command = escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($temporary . '/bridge.php') . ' --prepare 2>&1';
    exec($command, $output, $status);
    $decoded = json_decode(implode("\n", $output), true);
    if ($status !== 0 || !is_array($decoded) || empty($decoded['ok']) || (int) ($decoded['sources'] ?? 0) !== 4) {
        throw new RuntimeException('The four-source bridge configuration was not prepared correctly.');
    }
    foreach ($config['sources'] as $source) {
        if (!is_dir($temporary . '/' . $source['outbox_directory']) || !is_dir($temporary . '/' . $source['archive_directory'])) {
            throw new RuntimeException('A device source directory is missing: ' . $source['device_code']);
        }
    }
    fwrite(STDOUT, "PASS: one Windows bridge supports four isolated biometric device sources.\n");
} finally {
    $removeTree($temporary);
}
