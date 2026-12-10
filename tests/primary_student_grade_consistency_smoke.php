<?php
declare(strict_types=1);

$root = dirname(__DIR__);
$files = [
    'includes/functions/student_profile_functions.php',
    'includes/functions/payments_functions.php',
    'modules/installments/show.php',
    'modules/payments/ajax_search_students.php',
    'modules/payments/create.php',
    'modules/reports/late_students_report.php',
    'modules/students/index.php',
    'modules/students/previous.php',
    'modules/students/reservations.php',
    'includes/functions/installments_report_export_functions.php',
];

foreach ($files as $relativePath) {
    $source = file_get_contents($root . '/' . $relativePath);
    if ($source === false) {
        throw new RuntimeException('تعذر قراءة الملف: ' . $relativePath);
    }
    if (preg_match('/education_stages\\.id\\s*=\\s*(?:students|student_academic_records|records|year_placement)\\.stage_id/', $source)) {
        throw new RuntimeException('ما زال الملف يقرأ المرحلة القديمة من سجل الطالب: ' . $relativePath);
    }
}

$reportSource = file_get_contents($root . '/includes/functions/installments_report_export_functions.php');
if ($reportSource === false
    || !str_contains($reportSource, "student_grade_label(\$row['class_name'] ?? null, \$row['stage_name'] ?? null)")) {
    throw new RuntimeException('تقرير الأقساط لا يعرض الصف بوصفه المرجع الأكاديمي النهائي.');
}

$schoolsSource = file_get_contents($root . '/modules/system/schools.php');
if ($schoolsSource === false
    || !str_contains($schoolsSource, 'WHERE school_id = ? AND name = ?')
    || !str_contains($schoolsSource, "'المرحلة الابتدائية'")) {
    throw new RuntimeException('إدارة المدارس لا تنشئ المرحلة الداخلية القياسية للابتدائية.');
}

$migration = file_get_contents($root . '/database/migrations/2026_07_30_fix_primary_student_grade_links.sql');
foreach (['UPDATE classes', 'UPDATE students', 'UPDATE student_academic_records', 'UPDATE seat_reservations'] as $requiredUpdate) {
    if ($migration === false || !str_contains($migration, $requiredUpdate)) {
        throw new RuntimeException('ترحيل إصلاح بيانات المرحلة ناقص: ' . $requiredUpdate);
    }
}

fwrite(STDOUT, "OK: primary student grade links and labels are consistent.\n");
