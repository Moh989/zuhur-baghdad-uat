<?php
declare(strict_types=1);

$root = dirname(__DIR__);
$sidebar = (string) file_get_contents($root . '/includes/sidebar.php');
$report = (string) file_get_contents($root . '/modules/hr/attendance_report.php');
$css = (string) file_get_contents($root . '/assets/css/style.css');

$hrStart = strpos($sidebar, "'key' => 'hr'");
$vouchersStart = strpos($sidebar, "'key' => 'vouchers'");
$attendanceLink = strpos($sidebar, "'href' => 'modules/hr/attendance_report.php'");
if ($hrStart === false || $vouchersStart === false || $attendanceLink === false
    || $attendanceLink < $hrStart || $attendanceLink > $vouchersStart) {
    throw new RuntimeException('كشف البصمة ليس ضمن قائمة الموارد البشرية.');
}
if (str_contains($sidebar, "'key' => 'attendance'")) {
    throw new RuntimeException('ما زال كشف البصمة ظاهراً كقسم رئيسي مستقل.');
}
if (!str_contains($report, "\$activePage = 'hr';")) {
    throw new RuntimeException('صفحة كشف البصمة لا تفتح قائمة الموارد البشرية تلقائياً.');
}
foreach (['.side-sub-link-biometric.active::before', '.side-sub-link-biometric.active .sub-icon'] as $selector) {
    if (!str_contains($css, $selector)) {
        throw new RuntimeException('تأثير كشف البصمة النشط غير مكتمل: ' . $selector);
    }
}
if (str_contains($css, '.side-link-biometric::before')) {
    throw new RuntimeException('تأثير البصمة القديم ما زال يعمل خارج الصفحة النشطة.');
}

fwrite(STDOUT, "PASS: attendance report is nested under HR and animates only while active.\n");
