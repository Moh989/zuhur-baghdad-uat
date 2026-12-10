<?php
declare(strict_types=1);

function dashboard_late_students_statistics(array $rows): array
{
    $students = [];
    $studentsByMonth = [];

    foreach ($rows as $row) {
        $studentId = (int) ($row['student_id'] ?? 0);
        $dueMonth = (string) ($row['due_month'] ?? '');
        if ($studentId <= 0 || !preg_match('/^\d{4}-\d{2}$/', $dueMonth)) {
            continue;
        }

        if (!isset($students[$studentId])) {
            $students[$studentId] = ['due' => 0.0, 'paid' => 0.0, 'remaining' => 0.0];
        }
        $students[$studentId]['due'] += max(0.0, (float) ($row['due_amount'] ?? 0));
        $students[$studentId]['paid'] += max(0.0, (float) ($row['paid_amount'] ?? 0));
        $students[$studentId]['remaining'] += max(0.0, (float) ($row['remaining_amount'] ?? 0));
        $studentsByMonth[$dueMonth][$studentId] = true;
    }

    $statusValues = [0, 0, 0];
    foreach ($students as $studentTotals) {
        $due = (float) $studentTotals['due'];
        $paid = min($due, (float) $studentTotals['paid']);
        $ratio = $due > 0.001 ? $paid / $due : 0.0;
        if ($paid <= 0.001) {
            $statusValues[0]++;
        } elseif ($ratio < 0.5) {
            $statusValues[1]++;
        } else {
            $statusValues[2]++;
        }
    }

    return [
        'students_total' => count($students),
        'status_values' => $statusValues,
        'month_values' => array_map('count', $studentsByMonth),
    ];
}
