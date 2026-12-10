<?php
declare(strict_types=1);

$basePath = dirname(__DIR__);
$report = (string) file_get_contents($basePath . '/modules/reports/installments_report.php');
$export = (string) file_get_contents($basePath . '/modules/reports/installments_export.php');

foreach (['school_id', 'class_id', 'academic_year_id', 'status', 'due_from', 'due_to'] as $filter) {
    if (!str_contains($report, "'" . $filter . "' =>")) {
        throw new RuntimeException('فلتر التصدير مفقود من صفحة التقرير: ' . $filter);
    }
    if (!str_contains($export, $filter)) {
        throw new RuntimeException('فلتر التصدير مفقود من معالج Excel: ' . $filter);
    }
}
if (!str_contains($report, 'تصدير النتائج Excel') || str_contains($report, 'installments_export.php?all=1')) {
    throw new RuntimeException('زر تصدير نتائج تقرير الأقساط لم يتم تحديثه.');
}
foreach (['installments_export_collect_rows', 'refresh_due_installment_statuses'] as $feature) {
    if (!str_contains($export, $feature)) {
        throw new RuntimeException('معالجة التصدير المفلتر غير مكتملة: ' . $feature);
    }
}

fwrite(STDOUT, "PASS: installments report exports the active filters.\n");
