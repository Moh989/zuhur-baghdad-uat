<?php
declare(strict_types=1);

require_once __DIR__ . '/../../core/bootstrap.php';
require_login();
require_any_permission(['export', 'reports.installments', 'reports.finance']);
require_once BASE_PATH . '/includes/functions/installments_report_export_functions.php';

if (!$pdo instanceof PDO) {
    redirect('modules/reports/installments_report.php');
}

try {
    refresh_due_installment_statuses($pdo);
    $user = current_user($pdo);
    $visibleSchools = cashbox_visible_schools($pdo, $user);
    $visibleSchoolIds = array_map('intval', array_column($visibleSchools, 'id'));
    $schoolId = (int) ($_GET['school_id'] ?? 0);
    $classId = (int) ($_GET['class_id'] ?? 0);
    $academicYearId = (int) ($_GET['academic_year_id'] ?? 0);
    $status = clean_string($_GET['status'] ?? '');
    $dueFrom = clean_string($_GET['due_from'] ?? '');
    $dueTo = clean_string($_GET['due_to'] ?? '');
    $allowedStatuses = ['unpaid', 'partial', 'paid', 'overdue'];
    if ($status !== '' && !in_array($status, $allowedStatuses, true)) {
        throw new RuntimeException('حالة القسط المحددة غير صحيحة.');
    }
    foreach (['من تاريخ الاستحقاق' => $dueFrom, 'إلى تاريخ الاستحقاق' => $dueTo] as $label => $date) {
        if ($date !== '' && !preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)) {
            throw new RuntimeException($label . ' غير صحيح.');
        }
    }
    if ($dueFrom !== '' && $dueTo !== '' && $dueFrom > $dueTo) {
        throw new RuntimeException('تاريخ بداية الاستحقاق يجب أن يسبق تاريخ النهاية.');
    }
    if ($schoolId > 0 && !in_array($schoolId, $visibleSchoolIds, true)) {
        throw new RuntimeException('لا تملك صلاحية تصدير بيانات هذه المدرسة.');
    }
    if ($classId > 0) {
        $classSchoolId = (int) fetch_value($pdo, 'SELECT school_id FROM classes WHERE id = ? AND deleted_at IS NULL', [$classId], 0);
        if ($classSchoolId <= 0 || !in_array($classSchoolId, $visibleSchoolIds, true) || ($schoolId > 0 && $classSchoolId !== $schoolId)) {
            throw new RuntimeException('الصف المحدد غير متاح ضمن المدارس المخصصة لك.');
        }
    }
    if ($academicYearId > 0) {
        $yearExists = (int) fetch_value(
            $pdo,
            'SELECT COUNT(*) FROM academic_years WHERE id = ? AND deleted_at IS NULL',
            [$academicYearId],
            0
        );
        if ($yearExists !== 1) {
            throw new RuntimeException('السنة الدراسية المحددة غير موجودة.');
        }
    }

    $selectedYear = $academicYearId > 0
        ? fetch_one($pdo, 'SELECT * FROM academic_years WHERE id = ? AND deleted_at IS NULL', [$academicYearId])
        : current_academic_year($pdo);
    $rows = installments_export_collect_rows($pdo, $visibleSchoolIds, $schoolId, $classId, [
        'academic_year_id' => $academicYearId,
        'status' => $status,
        'due_from' => $dueFrom,
        'due_to' => $dueTo,
    ]);
    $systemCurrentYear = current_academic_year($pdo);
    $partitions = installments_export_partition_rows(
        $rows,
        (int) ($systemCurrentYear['id'] ?? 0),
        (string) ($systemCurrentYear['start_date'] ?? '')
    );
    $cancelled = ($status !== '' || $dueFrom !== '' || $dueTo !== '')
        ? []
        : installments_export_collect_cancelled_reservations($pdo, $visibleSchoolIds, $schoolId, $classId, $academicYearId);
    installments_export_stream_xlsx($pdo, [
        'current_year_name' => $selectedYear['name'] ?? 'كل السنوات الحالية المسجلة',
        'current' => $partitions['current'],
        'future' => $partitions['future'],
        'previous' => $partitions['previous'],
        'completed' => $partitions['completed'],
        'cancelled' => $cancelled,
    ]);
} catch (Throwable $exception) {
    set_flash('danger', 'تعذر تصدير تقرير الأقساط: ' . safe_exception_message($exception));
    $returnQuery = array_intersect_key($_GET, array_flip([
        'school_id', 'class_id', 'academic_year_id', 'status', 'due_from', 'due_to',
    ]));
    redirect('modules/reports/installments_report.php' . ($returnQuery ? '?' . http_build_query($returnQuery) : ''));
}
