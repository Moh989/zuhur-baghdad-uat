<?php
declare(strict_types=1);

require_once __DIR__ . '/../../core/bootstrap.php';

header('Content-Type: application/json; charset=UTF-8');

$respond = static function (array $payload, int $status = 200): never {
    http_response_code($status);
    echo json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
};

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    $respond(['ok' => false, 'message' => 'طريقة رفع الملف غير صحيحة.'], 405);
}
if (!$pdo instanceof PDO) {
    $respond(['ok' => false, 'message' => $databaseError ?: 'تعذر الاتصال بقاعدة البيانات.'], 503);
}
if (!is_logged_in()) {
    $respond(['ok' => false, 'message' => 'انتهت جلسة الدخول. حدّث الصفحة وسجّل الدخول ثم أعد المحاولة.'], 401);
}

$actor = current_user($pdo);
if (!$actor || !is_system_administrator($actor) || !can_any(['students.import', 'students.manage'])) {
    $respond(['ok' => false, 'message' => 'ليست لديك صلاحية استيراد تقرير الأقساط المالي.'], 403);
}
if (!verify_csrf()) {
    $respond(['ok' => false, 'message' => 'انتهت صلاحية الطلب. حدّث الصفحة ثم أعد المحاولة.'], 419);
}

$maximumBytes = 12 * 1024 * 1024;
$maximumChunkBytes = 192 * 1024;
$uploadDirectory = BASE_PATH . '/storage/private/student-financial-imports';
if (!is_dir($uploadDirectory) && !mkdir($uploadDirectory, 0700, true) && !is_dir($uploadDirectory)) {
    $respond(['ok' => false, 'message' => 'تعذر تهيئة مساحة رفع ملف الاستيراد.'], 500);
}

foreach (glob($uploadDirectory . '/*.{part,xlsx}', GLOB_BRACE) ?: [] as $expiredPath) {
    if (is_file($expiredPath) && filemtime($expiredPath) < time() - 2 * 60 * 60) {
        @unlink($expiredPath);
    }
}

$uploads = $_SESSION['student_financial_import_uploads'] ?? [];
if (!is_array($uploads)) {
    $uploads = [];
}
foreach ($uploads as $storedToken => $upload) {
    if (!is_array($upload) || (int) ($upload['uploaded_at'] ?? 0) < time() - 2 * 60 * 60) {
        $oldPath = is_array($upload) ? (string) ($upload['path'] ?? '') : '';
        if ($oldPath !== '' && is_file($oldPath)) {
            @unlink($oldPath);
        }
        unset($uploads[$storedToken]);
    }
}

$action = clean_string($_POST['action'] ?? '');
if ($action === 'start') {
    $originalName = clean_string($_POST['file_name'] ?? '');
    $expectedSize = (int) ($_POST['file_size'] ?? 0);
    if ($originalName === '' || strtolower(pathinfo($originalName, PATHINFO_EXTENSION)) !== 'xlsx') {
        $respond(['ok' => false, 'message' => 'الاستيراد المالي يقبل ملفات XLSX فقط.'], 422);
    }
    if ($expectedSize <= 0) {
        $respond(['ok' => false, 'message' => 'ملف Excel المختار فارغ.'], 422);
    }
    if ($expectedSize > $maximumBytes) {
        $respond(['ok' => false, 'message' => 'حجم ملف الاستيراد أكبر من 12MB.'], 413);
    }

    $uploadToken = bin2hex(random_bytes(24));
    $partPath = $uploadDirectory . '/' . $uploadToken . '.part';
    if (file_put_contents($partPath, '', LOCK_EX) === false) {
        $respond(['ok' => false, 'message' => 'تعذر بدء رفع ملف الاستيراد.'], 500);
    }
    @chmod($partPath, 0600);
    $uploads[$uploadToken] = [
        'path' => $partPath,
        'name' => basename($originalName),
        'size' => 0,
        'expected_size' => $expectedSize,
        'next_index' => 0,
        'uploaded_at' => time(),
        'complete' => false,
    ];
    $_SESSION['student_financial_import_uploads'] = $uploads;
    $respond(['ok' => true, 'upload_token' => $uploadToken]);
}

$uploadToken = preg_replace('/[^a-f0-9]/', '', strtolower((string) ($_POST['upload_token'] ?? ''))) ?? '';
$upload = $uploadToken !== '' && isset($uploads[$uploadToken]) && is_array($uploads[$uploadToken])
    ? $uploads[$uploadToken]
    : null;
$storedPath = (string) ($upload['path'] ?? '');
if (!$upload
    || !hash_equals($uploadToken, pathinfo(basename($storedPath), PATHINFO_FILENAME))
    || !is_file($storedPath)
    || (int) ($upload['uploaded_at'] ?? 0) < time() - 2 * 60 * 60) {
    $respond(['ok' => false, 'message' => 'انتهت صلاحية جلسة رفع الملف. اختر الملف وأعد المحاولة.'], 422);
}

if ($action === 'chunk') {
    if (!empty($upload['complete'])) {
        $respond(['ok' => false, 'message' => 'اكتمل رفع هذا الملف مسبقاً.'], 409);
    }
    $chunkIndex = (int) ($_POST['chunk_index'] ?? -1);
    if ($chunkIndex !== (int) ($upload['next_index'] ?? 0)) {
        $respond(['ok' => false, 'message' => 'وصل جزء الملف بترتيب غير صحيح. أعد رفع الملف.'], 409);
    }
    $encodedChunk = (string) ($_POST['chunk_data'] ?? '');
    $decodedChunk = base64_decode($encodedChunk, true);
    if (!is_string($decodedChunk) || $decodedChunk === '') {
        $respond(['ok' => false, 'message' => 'تعذر قراءة جزء من ملف Excel.'], 422);
    }
    if (strlen($decodedChunk) > $maximumChunkBytes) {
        $respond(['ok' => false, 'message' => 'حجم جزء ملف Excel أكبر من الحد المسموح.'], 413);
    }
    $newSize = (int) ($upload['size'] ?? 0) + strlen($decodedChunk);
    if ($newSize > (int) ($upload['expected_size'] ?? 0) || $newSize > $maximumBytes) {
        $respond(['ok' => false, 'message' => 'حجم ملف Excel المستلم غير مطابق.'], 422);
    }
    if (file_put_contents($storedPath, $decodedChunk, FILE_APPEND | LOCK_EX) === false) {
        $respond(['ok' => false, 'message' => 'تعذر حفظ جزء من ملف Excel.'], 500);
    }
    $uploads[$uploadToken]['size'] = $newSize;
    $uploads[$uploadToken]['next_index'] = $chunkIndex + 1;
    $uploads[$uploadToken]['uploaded_at'] = time();
    $_SESSION['student_financial_import_uploads'] = $uploads;
    $respond([
        'ok' => true,
        'received_size' => $newSize,
        'expected_size' => (int) $upload['expected_size'],
    ]);
}

if ($action === 'finish') {
    if ((int) ($upload['size'] ?? 0) !== (int) ($upload['expected_size'] ?? 0)) {
        $respond(['ok' => false, 'message' => 'لم تصل جميع أجزاء ملف Excel. أعد المحاولة.'], 422);
    }
    $signatureHandle = fopen($storedPath, 'rb');
    $signature = $signatureHandle ? fread($signatureHandle, 4) : false;
    if (is_resource($signatureHandle)) {
        fclose($signatureHandle);
    }
    if ($signature !== "PK\x03\x04") {
        @unlink($storedPath);
        unset($uploads[$uploadToken]);
        $_SESSION['student_financial_import_uploads'] = $uploads;
        $respond(['ok' => false, 'message' => 'الملف المرفوع ليس ملف XLSX صالحاً.'], 422);
    }

    $completedPath = $uploadDirectory . '/' . $uploadToken . '.xlsx';
    if (!rename($storedPath, $completedPath)) {
        $respond(['ok' => false, 'message' => 'تعذر اعتماد ملف Excel بعد اكتمال رفعه.'], 500);
    }
    @chmod($completedPath, 0600);
    $hash = hash_file('sha256', $completedPath);
    if (!is_string($hash) || $hash === '') {
        @unlink($completedPath);
        $respond(['ok' => false, 'message' => 'تعذر التحقق من سلامة ملف Excel.'], 500);
    }

    $uploads[$uploadToken] = [
        'path' => $completedPath,
        'name' => (string) $upload['name'],
        'size' => (int) $upload['size'],
        'expected_size' => (int) $upload['expected_size'],
        'hash' => $hash,
        'uploaded_at' => time(),
        'complete' => true,
    ];
    $_SESSION['student_financial_import_uploads'] = $uploads;
    $respond([
        'ok' => true,
        'message' => 'تم رفع ملف Excel بأمان.',
        'upload_token' => $uploadToken,
        'file_name' => (string) $upload['name'],
        'file_size' => (int) $upload['size'],
    ]);
}

$respond(['ok' => false, 'message' => 'إجراء رفع الملف غير معروف.'], 400);
