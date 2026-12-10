<?php
declare(strict_types=1);

$source = (string) file_get_contents(dirname(__DIR__) . '/modules/students/reservations.php');

foreach ([
    'function openNewStudentModal(prefillName = "")',
    'String(prefillName || "").trim().replace(/\s+/g, " ")',
    'fullNameInput.value = cleanedName',
    'openNewStudentModal(studentSearch.value)',
] as $feature) {
    if (!str_contains($source, $feature)) {
        throw new RuntimeException('نقل اسم البحث إلى نموذج الطالب الجديد غير مكتمل: ' . $feature);
    }
}

fwrite(STDOUT, "PASS: reservation search name prefills the new student modal.\n");
