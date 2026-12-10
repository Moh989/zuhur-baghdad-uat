<?php
declare(strict_types=1);

$root = dirname(__DIR__);
$reservations = (string) file_get_contents($root . '/modules/students/reservations.php');
$studentSearch = (string) file_get_contents($root . '/modules/students/ajax_search_reservation_students.php');

foreach ([
    "ajax_search_reservation_students.php",
    '$reservationPerPage = 25',
    'LIMIT {$reservationPerPage} OFFSET {$reservationOffset}',
    "name=\"reservation_q\"",
    '$reservationTotalPages',
] as $feature) {
    if (!str_contains($reservations, $feature)) {
        throw new RuntimeException('تحسين أداء صفحة حجوزات المقاعد ناقص: ' . $feature);
    }
}

if (str_contains($reservations, '$students = fetch_all(')
    || str_contains($reservations, 'data-table-pagination="reservationsTable"')) {
    throw new RuntimeException('صفحة الحجوزات ما زالت تحمل جميع الطلاب أو تستخدم التقسيم المحلي القديم.');
}

foreach ([
    "require_any_permission(['students.reservations', 'students.manage'])",
    "cashbox_scope_sql(",
    "'students.school_id'",
    'LIMIT 12',
    "header('Cache-Control: no-store",
] as $feature) {
    if (!str_contains($studentSearch, $feature)) {
        throw new RuntimeException('بحث طلاب الحجوزات التدريجي ناقص: ' . $feature);
    }
}

fwrite(STDOUT, "PASS: reservations use scoped lazy student search and server-side pagination.\n");
