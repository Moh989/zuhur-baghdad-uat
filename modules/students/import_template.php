<?php
require_once __DIR__ . '/../../core/bootstrap.php';
require_once BASE_PATH . '/includes/functions/students_import_functions.php';

require_login();
require_any_permission(['students.import', 'students.manage']);

if (!$pdo instanceof PDO) {
    set_flash('danger', $databaseError ?: 'تعذر الاتصال بقاعدة البيانات.');
    redirect('modules/students/index.php');
}

send_students_import_template($pdo);
