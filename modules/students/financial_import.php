<?php
declare(strict_types=1);

require_once __DIR__ . '/../../core/bootstrap.php';
require_once BASE_PATH . '/includes/functions/students_import_functions.php';
require_once BASE_PATH . '/includes/functions/student_financial_import_functions.php';

$isAjax = strtolower((string) ($_SERVER['HTTP_X_REQUESTED_WITH'] ?? '')) === 'xmlhttprequest';
$jsonResponse = static function (array $payload, int $status = 200): never {
    http_response_code($status);
    header('Content-Type: application/json; charset=UTF-8');
    echo json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
};

if ($isAjax) {
    if (!$pdo instanceof PDO) {
        $jsonResponse(['ok' => false, 'message' => $databaseError ?: 'تعذر الاتصال بقاعدة البيانات.'], 503);
    }
    if (!is_logged_in()) {
        $jsonResponse(['ok' => false, 'message' => 'انتهت جلسة الدخول. حدّث الصفحة وسجّل الدخول ثم أعد المحاولة.'], 401);
    }
    $financialImportUser = current_user($pdo);
    if (!$financialImportUser || !is_system_administrator($financialImportUser)) {
        $jsonResponse(['ok' => false, 'message' => 'استيراد تقرير الأقساط المالي متاح لمدير النظام فقط.'], 403);
    }
    if (!can_any(['students.import', 'students.manage'])) {
        $jsonResponse(['ok' => false, 'message' => 'ليست لديك صلاحية استيراد الطلاب.'], 403);
    }
} else {
    require_login();
    require_system_administrator();
    require_any_permission(['students.import', 'students.manage']);
}

$optionsSignature = static function (array $options): string {
    $signed = [
        'academic_year_id' => (int) ($options['academic_year_id'] ?? 0),
        'previous_academic_year_id' => (int) ($options['previous_academic_year_id'] ?? 0),
        'future_academic_year_id' => (int) ($options['future_academic_year_id'] ?? 0),
        'posting_date' => (string) ($options['posting_date'] ?? ''),
        'payment_method' => (string) ($options['payment_method'] ?? ''),
        'default_user_id' => (int) ($options['default_user_id'] ?? 0),
        'allow_legacy_identity' => !empty($options['allow_legacy_identity']),
    ];
    return hash('sha256', json_encode($signed, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
};

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    if ($isAjax) {
        $jsonResponse(['ok' => false, 'message' => 'طريقة طلب الاستيراد غير صحيحة.'], 405);
    }
    redirect('modules/students/index.php');
}
if ($isAjax && !verify_csrf()) {
    $jsonResponse(['ok' => false, 'message' => 'انتهت صلاحية الطلب. حدّث الصفحة ثم أعد فحص الملف.'], 419);
}
require_csrf();

if (!$pdo instanceof PDO) {
    if ($isAjax) {
        $jsonResponse(['ok' => false, 'message' => $databaseError ?: 'تعذر الاتصال بقاعدة البيانات.'], 503);
    }
    set_flash('danger', $databaseError ?: 'تعذر الاتصال بقاعدة البيانات.');
    redirect('modules/students/index.php');
}

$mode = ($_POST['import_mode'] ?? '') === 'execute' ? 'execute' : 'validate';
try {
    if (function_exists('set_time_limit')) {
        @set_time_limit(0);
    }
    $postingDate = clean_string($_POST['posting_date'] ?? date('Y-m-d'));
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $postingDate)) {
        throw new RuntimeException('تاريخ القيد الافتتاحي غير صحيح.');
    }
    if (function_exists('assert_financial_period_is_open')) {
        assert_financial_period_is_open($pdo, $postingDate);
    }
    if ($mode === 'execute' && empty($_POST['confirm_financial_import'])) {
        throw new RuntimeException('فعّل مربع التأكيد قبل تنفيذ الاستيراد المالي النهائي.');
    }

    $uploadToken = preg_replace('/[^a-f0-9]/', '', strtolower((string) ($_POST['upload_token'] ?? ''))) ?? '';
    $storedUpload = null;
    if ($uploadToken !== '') {
        $uploads = $_SESSION['student_financial_import_uploads'] ?? [];
        $storedUpload = is_array($uploads) && isset($uploads[$uploadToken]) && is_array($uploads[$uploadToken])
            ? $uploads[$uploadToken]
            : null;
        $storedPath = (string) ($storedUpload['path'] ?? '');
        $storedAt = (int) ($storedUpload['uploaded_at'] ?? 0);
        if (!$storedUpload
            || !hash_equals($uploadToken, basename($storedPath, '.xlsx'))
            || !is_file($storedPath)
            || $storedAt < time() - 2 * 60 * 60) {
            throw new RuntimeException('انتهت صلاحية ملف الاستيراد المرفوع. اختر الملف وأعد رفعه.');
        }
        $storedHash = (string) ($storedUpload['hash'] ?? '');
        $currentHash = hash_file('sha256', $storedPath);
        if ($storedHash === '' || !is_string($currentHash) || !hash_equals($storedHash, $currentHash)) {
            throw new RuntimeException('فشل التحقق من سلامة ملف الاستيراد المرفوع.');
        }
        $file = [
            'error' => UPLOAD_ERR_OK,
            'name' => (string) ($storedUpload['name'] ?? 'financial-import.xlsx'),
            'size' => (int) ($storedUpload['size'] ?? filesize($storedPath)),
            'tmp_name' => $storedPath,
        ];
    } else {
        $file = $_FILES['students_financial_file'] ?? [];
    }
    if (($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
        throw new RuntimeException('اختر ملف تقرير الأقساط بصيغة XLSX.');
    }
    if (($file['size'] ?? 0) > 12 * 1024 * 1024) {
        throw new RuntimeException('حجم ملف الاستيراد أكبر من 12MB.');
    }
    if (strtolower(pathinfo((string) ($file['name'] ?? ''), PATHINFO_EXTENSION)) !== 'xlsx') {
        throw new RuntimeException('الاستيراد المالي يقبل ملفات XLSX فقط.');
    }

    $actor = current_user($pdo);
    $options = [
        'academic_year_id' => (int) ($_POST['academic_year_id'] ?? 0),
        'previous_academic_year_id' => (int) ($_POST['previous_academic_year_id'] ?? 0),
        'future_academic_year_id' => (int) ($_POST['future_academic_year_id'] ?? 0),
        'posting_date' => $postingDate,
        'payment_method' => ($_POST['payment_method'] ?? '') === 'bank_transfer' ? 'bank_transfer' : 'cash',
        'default_user_id' => (int) ($actor['id'] ?? $_SESSION['user_id'] ?? 0),
        'allow_legacy_identity' => !empty($_POST['allow_legacy_identity']),
    ];
    if ($options['academic_year_id'] <= 0) {
        throw new RuntimeException('حدد السنة الدراسية الأساسية للملف.');
    }
    $baseYear = fetch_one(
        $pdo,
        'SELECT id, name, start_date, end_date FROM academic_years WHERE id = ? AND deleted_at IS NULL LIMIT 1',
        [$options['academic_year_id']]
    );
    if (!$baseYear) {
        throw new RuntimeException('السنة الدراسية الأساسية المحددة غير موجودة.');
    }
    $baseStartDate = DateTimeImmutable::createFromFormat('!Y-m-d', (string) $baseYear['start_date']);
    $baseEndDate = DateTimeImmutable::createFromFormat('!Y-m-d', (string) $baseYear['end_date']);
    if (!$baseStartDate || !$baseEndDate) {
        throw new RuntimeException('تواريخ السنة الدراسية الأساسية غير صحيحة.');
    }
    if ($options['previous_academic_year_id'] <= 0) {
        $options['previous_academic_year_id'] = (int) fetch_value(
            $pdo,
            "SELECT id FROM academic_years
             WHERE deleted_at IS NULL AND start_date < ?
             ORDER BY start_date DESC LIMIT 1",
            [(string) $baseYear['start_date']],
            0
        );
        if ($options['previous_academic_year_id'] <= 0) {
            $previousStart = $baseStartDate->modify('-1 year');
            $previousEnd = $baseEndDate->modify('-1 year');
            $previousYear = academic_year_create_or_restore(
                $pdo,
                $previousStart->format('Y') . '-' . $previousEnd->format('Y'),
                $previousStart->format('Y-m-d'),
                $previousEnd->format('Y-m-d'),
                'active'
            );
            $options['previous_academic_year_id'] = (int) $previousYear['id'];
            log_audit($pdo, 'auto_create_previous_academic_year_for_import', 'academic_years', (int) $previousYear['id'], null, [
                'base_academic_year_id' => (int) $baseYear['id'],
                'name' => $previousYear['name'],
            ]);
        }
    }
    if ($options['future_academic_year_id'] <= 0) {
        $options['future_academic_year_id'] = (int) fetch_value(
            $pdo,
            "SELECT id FROM academic_years
             WHERE deleted_at IS NULL AND start_date > ?
             ORDER BY start_date ASC LIMIT 1",
            [(string) $baseYear['start_date']],
            0
        );
        if ($options['future_academic_year_id'] <= 0) {
            $futureStart = $baseStartDate->modify('+1 year');
            $futureEnd = $baseEndDate->modify('+1 year');
            $futureYear = academic_year_create_or_restore(
                $pdo,
                $futureStart->format('Y') . '-' . $futureEnd->format('Y'),
                $futureStart->format('Y-m-d'),
                $futureEnd->format('Y-m-d'),
                'active'
            );
            $options['future_academic_year_id'] = (int) $futureYear['id'];
            log_audit($pdo, 'auto_create_future_academic_year_for_import', 'academic_years', (int) $futureYear['id'], null, [
                'base_academic_year_id' => (int) $baseYear['id'],
                'name' => $futureYear['name'],
            ]);
        }
    }
    $distinctYearIds = array_values(array_filter([
        $options['previous_academic_year_id'],
        $options['academic_year_id'],
        $options['future_academic_year_id'],
    ], static fn(int $yearId): bool => $yearId > 0));
    if (count($distinctYearIds) !== count(array_unique($distinctYearIds))) {
        throw new RuntimeException('يجب اختيار سنة مختلفة لكل من السنوات السابقة والحالية والقادمة.');
    }
    $selectedYears = [];
    foreach ([
        'current' => $options['academic_year_id'],
        'completed' => $options['academic_year_id'],
        'previous' => $options['previous_academic_year_id'],
        'future' => $options['future_academic_year_id'],
    ] as $category => $yearId) {
        if ($yearId <= 0) {
            $selectedYears[$category] = null;
            continue;
        }
        $selectedYears[$category] = fetch_one(
            $pdo,
            'SELECT id, name, start_date, end_date FROM academic_years WHERE id = ? AND deleted_at IS NULL LIMIT 1',
            [$yearId]
        );
    }

    $temporaryPath = (string) $file['tmp_name'];
    $fileHash = hash_file('sha256', $temporaryPath);
    if (!is_string($fileHash) || $fileHash === '') {
        throw new RuntimeException('تعذر التحقق من سلامة ملف Excel المرفوع.');
    }
    $signature = $optionsSignature($options);

    if ($mode === 'execute') {
        $preflight = $_SESSION['student_financial_import_preflight'] ?? null;
        $preflightExpired = !is_array($preflight)
            || time() - (int) ($preflight['validated_at'] ?? 0) > 30 * 60;
        $sameFile = is_array($preflight)
            && hash_equals((string) ($preflight['file_hash'] ?? ''), $fileHash);
        $sameOptions = is_array($preflight)
            && hash_equals((string) ($preflight['options_signature'] ?? ''), $signature);
        $preflightPassed = is_array($preflight)
            && (int) ($preflight['ready'] ?? 0) > 0
            && (int) ($preflight['skipped'] ?? 1) === 0;
        if ($preflightExpired || !$sameFile || !$sameOptions || !$preflightPassed) {
            throw new RuntimeException('يجب فحص نفس الملف بنجاح وبنفس خيارات السنوات وطريقة الدفع قبل تنفيذ الاستيراد النهائي.');
        }
    }

    $sheets = read_xlsx_sheets($temporaryPath);
    $result = import_students_financial_workbook($pdo, $sheets, $options, $mode !== 'execute');
    $result['mode'] = $mode;
    $result['file_name'] = clean_string($file['name'] ?? '');
    $result['year_assignments'] = $selectedYears;
    $result['preflight_ready'] = $mode === 'validate'
        && (int) $result['ready'] > 0
        && (int) $result['skipped'] === 0;
    $_SESSION['student_financial_import_result'] = $result;

    if ($mode === 'execute') {
        unset($_SESSION['student_financial_import_preflight']);
        if ($uploadToken !== '' && is_array($storedUpload)) {
            $storedPath = (string) ($storedUpload['path'] ?? '');
            if ($storedPath !== '' && is_file($storedPath)) {
                @unlink($storedPath);
            }
            unset($_SESSION['student_financial_import_uploads'][$uploadToken]);
        }
        log_audit($pdo, 'financial_students_import_batch', 'students', 0, null, [
            'file_name' => $result['file_name'],
            'scanned' => $result['scanned'],
            'imported' => $result['imported'],
            'skipped' => $result['skipped'],
            'category_counts' => $result['category_counts'],
            'received_total' => $result['received_total'],
            'remaining_total' => $result['remaining_total'],
            'posting_date' => $postingDate,
            'payment_method' => $options['payment_method'],
        ]);
        if (!$isAjax) {
            set_flash(
                'success',
                'اكتمل الاستيراد المالي: تم تسجيل ' . $result['imported']
                . ' طالب، وتجاوز ' . $result['skipped'] . ' سجل غير صالح أو مكرر.'
            );
        }
    } else {
        if ($result['preflight_ready']) {
            $_SESSION['student_financial_import_preflight'] = [
                'file_hash' => $fileHash,
                'options_signature' => $signature,
                'ready' => (int) $result['ready'],
                'skipped' => (int) $result['skipped'],
                'validated_at' => time(),
            ];
        } else {
            unset($_SESSION['student_financial_import_preflight']);
        }
        if (!$isAjax) {
            set_flash(
                $result['preflight_ready'] ? 'success' : 'warning',
                'اكتمل فحص الملف: ' . $result['ready'] . ' سجل جاهز للاستيراد و'
                . $result['skipped'] . ' سجل يحتاج معالجة. لم تُحفظ أي بيانات.'
            );
        }
    }

    if ($isAjax) {
        $jsonResponse([
            'ok' => true,
            'message' => $mode === 'execute'
                ? 'اكتمل الاستيراد المالي بنجاح.'
                : ($result['preflight_ready']
                    ? 'نجح فحص الملف بالكامل. يمكنك الآن تنفيذ الاستيراد النهائي.'
                    : 'اكتمل الفحص، لكن يجب معالجة السجلات غير الصالحة قبل التنفيذ.'),
            'result' => $result,
        ]);
    }
} catch (Throwable $exception) {
    $reference = app_error_reference();
    app_log_throwable($exception, $reference);
    $message = 'تعذر معالجة الاستيراد المالي: ' . safe_exception_message($exception)
        . ' رقم المتابعة: ' . $reference;
    if ($isAjax) {
        $jsonResponse(['ok' => false, 'message' => $message], 422);
    }
    set_flash('danger', $message);
}

redirect('modules/students/index.php#financial-import-result');
