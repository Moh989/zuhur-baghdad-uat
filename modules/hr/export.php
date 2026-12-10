<?php
require_once __DIR__ . '/../../core/bootstrap.php';
require_login();
require_permission('hr.export');

if (!$pdo instanceof PDO) {
    http_response_code(503);
    exit('تعذر الاتصال بقاعدة البيانات.');
}
hr_ensure_schema($pdo);

try {
    $monthInput = (string) ($_GET['month'] ?? '');
    $month = hr_payroll_month($monthInput);
    $type = in_array($_GET['type'] ?? '', ['full', 'bank', 'accountant'], true) ? (string) $_GET['type'] : 'full';
    $run = hr_payroll_run($pdo, $month);
    if (!$run) {
        throw new RuntimeException('احفظ كشف الرواتب لهذا الشهر قبل التصدير.');
    }
    $items = hr_payroll_items($pdo, (int) $run['id']);
    if (!$items) {
        throw new RuntimeException('كشف الرواتب لا يحتوي على موظفين.');
    }
    log_audit($pdo, 'export_hr_payroll_' . $type, 'payroll_runs', (int) $run['id'], null, ['payroll_month' => $month]);
    hr_export_xlsx($pdo, $run, $items, $type);
} catch (Throwable $exception) {
    set_flash('danger', 'تعذر تصدير كشف الرواتب: ' . safe_exception_message($exception));
    redirect('modules/hr/payroll.php?month=' . rawurlencode((string) ($_GET['month'] ?? date('Y-m'))));
}
