<?php
require_once __DIR__ . '/../../core/bootstrap.php';
require_once BASE_PATH . '/includes/functions/students_import_functions.php';

require_login();
require_any_permission(['students.import', 'students.manage']);

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    redirect('modules/students/index.php');
}

require_csrf();

if (!$pdo instanceof PDO) {
    set_flash('danger', $databaseError ?: 'تعذر الاتصال بقاعدة البيانات.');
    redirect('modules/students/index.php');
}

try {
    $rows = read_students_import_rows($_FILES['students_file'] ?? []);
    $result = import_students($pdo, $rows);
    set_flash('success', 'تم استيراد ' . $result['imported'] . ' طالب بنجاح.');
    if ($result['skipped'] > 0) {
        $details = implode(' / ', array_slice($result['errors'], 0, 6));
        set_flash('warning', 'تم تجاوز ' . $result['skipped'] . ' صف. ' . $details);
    }
} catch (Throwable $exception) {
    set_flash('danger', 'تعذر استيراد الطلاب: ' . safe_exception_message($exception));
}

redirect('modules/students/index.php');
