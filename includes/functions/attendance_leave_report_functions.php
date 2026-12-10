<?php
declare(strict_types=1);

require_once BASE_PATH . '/includes/functions/account_ledger_export_functions.php';

function attendance_leave_report_filters(array $input): array
{
    $dateFrom = trim((string) ($input['date_from'] ?? date('Y-m-01')));
    $dateTo = trim((string) ($input['date_to'] ?? date('Y-m-d')));
    $dateFrom = preg_match('/^\d{4}-\d{2}-\d{2}$/', $dateFrom) ? $dateFrom : date('Y-m-01');
    $dateTo = preg_match('/^\d{4}-\d{2}-\d{2}$/', $dateTo) ? $dateTo : date('Y-m-d');
    if ($dateFrom > $dateTo) {
        [$dateFrom, $dateTo] = [$dateTo, $dateFrom];
    }
    if ($dateTo > date('Y-m-d')) {
        $dateTo = date('Y-m-d');
    }
    $employeeType = strtolower(trim((string) ($input['employee_type'] ?? '')));

    return [
        'employee_name' => mb_substr(trim((string) ($input['employee_name'] ?? '')), 0, 180),
        'school_id' => max(0, (int) ($input['school_id'] ?? 0)),
        'employee_type' => in_array($employeeType, ['teaching', 'driver'], true) ? $employeeType : '',
        'date_from' => $dateFrom,
        'date_to' => $dateTo,
    ];
}

function attendance_leave_report_period_label(array $filters): string
{
    return short_date((string) $filters['date_from']) . ' إلى ' . short_date((string) $filters['date_to']);
}

function attendance_leave_type_label(string $type): string
{
    return match ($type) {
        'unpaid' => 'إجازة بدون راتب',
        'sick' => 'إجازة مرضية',
        'other' => 'إجازة أخرى',
        default => 'إجازة براتب',
    };
}

function attendance_leave_report_employees(PDO $pdo, array $filters, ?array $user = null): array
{
    $where = ["employees.deleted_at IS NULL", "employees.status = 'active'"];
    $params = [];
    $schoolIds = cashbox_visible_school_ids($pdo, $user ?? current_user($pdo));
    if ($schoolIds !== null) {
        if (!$schoolIds) {
            $where[] = '1 = 0';
        } else {
            $where[] = 'employees.school_id IN (' . implode(',', array_fill(0, count($schoolIds), '?')) . ')';
            array_push($params, ...$schoolIds);
        }
    }
    if ($filters['school_id'] > 0) {
        $where[] = 'employees.school_id = ?';
        $params[] = $filters['school_id'];
    }
    if ($filters['employee_type'] !== '') {
        $where[] = 'employees.employee_type = ?';
        $params[] = $filters['employee_type'];
    }
    if ($filters['employee_name'] !== '') {
        $term = '%' . $filters['employee_name'] . '%';
        $where[] = '(employees.full_name LIKE ? OR employees.employee_code LIKE ? OR employees.biometric_code LIKE ?)';
        array_push($params, $term, $term, $term);
    }

    return fetch_all(
        $pdo,
        "SELECT employees.*, schools.name AS school_name
         FROM employees
         LEFT JOIN schools ON schools.id = employees.school_id
         WHERE " . implode(' AND ', $where) . '
         ORDER BY schools.name, employees.full_name',
        $params
    );
}

function attendance_leave_report_data(PDO $pdo, array $filters, ?array $user = null): array
{
    $employees = attendance_leave_report_employees($pdo, $filters, $user);
    $rows = [];
    foreach ($employees as $employee) {
        $employeeId = (int) $employee['id'];
        $rows[$employeeId] = [
            'employee_id' => $employeeId,
            'employee_code' => (string) $employee['employee_code'],
            'full_name' => (string) $employee['full_name'],
            'employee_type' => (string) $employee['employee_type'],
            'job_title' => (string) ($employee['job_title'] ?? ''),
            'school_name' => (string) ($employee['school_name'] ?? ''),
            'biometric_code' => (string) ($employee['biometric_code'] ?? ''),
            'linked' => false,
            'scheduled_days' => 0.0,
            'present_days' => 0.0,
            'absence_days' => 0.0,
            'paid_leave_days' => 0.0,
            'unpaid_leave_days' => 0.0,
            'holiday_days' => 0.0,
            'incomplete_days' => 0.0,
            'attendance_rate' => 0.0,
        ];
    }

    if ($employees) {
        $periodStart = new DateTimeImmutable((string) $filters['date_from']);
        $periodEnd = new DateTimeImmutable((string) $filters['date_to']);
        for (
            $month = $periodStart->modify('first day of this month');
            $month <= $periodEnd;
            $month = $month->modify('first day of next month')
        ) {
            $monthEnd = $month->modify('last day of this month');
            if ($monthEnd > $periodEnd) {
                $monthEnd = $periodEnd;
            }
            $monthEmployees = array_map(
                static function (array $employee) use ($periodStart): array {
                    $hireDate = trim((string) ($employee['hire_date'] ?? ''));
                    if ($hireDate === '' || $hireDate < $periodStart->format('Y-m-d')) {
                        $employee['hire_date'] = $periodStart->format('Y-m-d');
                    }
                    return $employee;
                },
                $employees
            );
            $monthSummaries = attendance_monthly_summaries(
                $pdo,
                $monthEmployees,
                $month->format('Y-m-d'),
                $monthEnd->format('Y-m-d')
            );
            foreach ($monthSummaries as $employeeId => $summary) {
                if (!isset($rows[$employeeId])) {
                    continue;
                }
                $rows[$employeeId]['linked'] = $rows[$employeeId]['linked'] || !empty($summary['linked']);
                foreach (['scheduled_days', 'present_days', 'absence_days', 'paid_leave_days', 'unpaid_leave_days', 'holiday_days', 'incomplete_days'] as $field) {
                    $rows[$employeeId][$field] += (float) ($summary[$field] ?? 0);
                }
            }
        }
    }

    foreach ($rows as &$row) {
        foreach (['scheduled_days', 'present_days', 'absence_days', 'paid_leave_days', 'unpaid_leave_days', 'holiday_days', 'incomplete_days'] as $field) {
            $row[$field] = round((float) $row[$field], 2);
        }
        $row['attendance_rate'] = $row['scheduled_days'] > 0
            ? round(($row['present_days'] / $row['scheduled_days']) * 100, 1)
            : 0.0;
    }
    unset($row);

    $employeeIds = array_keys($rows);
    $leaveRows = [];
    if ($employeeIds) {
        $placeholders = implode(',', array_fill(0, count($employeeIds), '?'));
        $leaveRows = fetch_all(
            $pdo,
            "SELECT employee_leaves.*, employees.full_name, employees.employee_code,
                    employees.employee_type, employees.hire_date,
                    schools.name AS school_name, users.name AS approved_by_name
             FROM employee_leaves
             INNER JOIN employees ON employees.id = employee_leaves.employee_id
             LEFT JOIN schools ON schools.id = employees.school_id
             LEFT JOIN users ON users.id = employee_leaves.approved_by
             WHERE employee_leaves.employee_id IN ({$placeholders})
               AND employee_leaves.status = 'approved'
               AND employee_leaves.deleted_at IS NULL
               AND employee_leaves.date_from <= ?
               AND employee_leaves.date_to >= ?
             ORDER BY employee_leaves.date_from DESC, employees.full_name",
            [...$employeeIds, $filters['date_to'], $filters['date_from']]
        );

        $scheduleRows = fetch_all(
            $pdo,
            "SELECT * FROM employee_work_schedules WHERE employee_id IN ({$placeholders})",
            $employeeIds
        );
        $scheduleMap = [];
        foreach ($scheduleRows as $scheduleRow) {
            $scheduleMap[(int) $scheduleRow['employee_id']][(int) $scheduleRow['weekday']] = $scheduleRow;
        }
        $holidays = fetch_all(
            $pdo,
            'SELECT holiday_date FROM hr_holidays WHERE deleted_at IS NULL AND holiday_date BETWEEN ? AND ?',
            [$filters['date_from'], $filters['date_to']]
        );
        $holidayMap = array_fill_keys(array_map('strval', array_column($holidays, 'holiday_date')), true);

        foreach ($leaveRows as &$leave) {
            $from = new DateTimeImmutable(max($filters['date_from'], (string) $leave['date_from']));
            $to = new DateTimeImmutable(min($filters['date_to'], (string) $leave['date_to']));
            $employeeId = (int) $leave['employee_id'];
            $employee = $rows[$employeeId] ?? [];
            $schedule = $scheduleMap[$employeeId] ?? attendance_default_schedule($employee);
            $workingDays = 0;
            for ($cursor = $from; $cursor <= $to; $cursor = $cursor->modify('+1 day')) {
                $date = $cursor->format('Y-m-d');
                $weekday = (int) $cursor->format('N');
                if ((int) ($schedule[$weekday]['is_working'] ?? 0) === 1 && !isset($holidayMap[$date])) {
                    $workingDays++;
                }
            }
            $leave['working_days'] = $workingDays;
        }
        unset($leave);
    }

    $summary = [
        'employees_count' => count($rows),
        'scheduled_days' => 0.0,
        'present_days' => 0.0,
        'absence_days' => 0.0,
        'leave_days' => 0.0,
        'incomplete_days' => 0.0,
    ];
    foreach ($rows as $row) {
        $summary['scheduled_days'] += $row['scheduled_days'];
        $summary['present_days'] += $row['present_days'];
        $summary['absence_days'] += $row['absence_days'];
        $summary['leave_days'] += $row['paid_leave_days'] + $row['unpaid_leave_days'];
        $summary['incomplete_days'] += $row['incomplete_days'];
    }
    foreach (array_keys($summary) as $key) {
        if ($key !== 'employees_count') {
            $summary[$key] = round((float) $summary[$key], 2);
        }
    }

    return ['rows' => array_values($rows), 'leaves' => $leaveRows, 'summary' => $summary];
}

function attendance_leave_report_excel_sheet(
    PDO $pdo,
    string $title,
    string $subtitle,
    array $headers,
    array $rows,
    array $widths
): string {
    $lastColumn = account_ledger_export_column(count($headers));
    $sheetRows = [
        '<row r="1" ht="34" customHeight="1">' . account_ledger_export_cell('A1', attendance_report_school_name($pdo), 1) . '</row>',
        '<row r="2" ht="27" customHeight="1">' . account_ledger_export_cell('A2', $title, 2) . '</row>',
        '<row r="3" ht="24" customHeight="1">' . account_ledger_export_cell('A3', $subtitle, 3) . '</row>',
    ];
    $headerCells = '';
    foreach ($headers as $index => $header) {
        $headerCells .= account_ledger_export_cell(account_ledger_export_column($index + 1) . '5', $header, 5);
    }
    $sheetRows[] = '<row r="5" ht="29" customHeight="1">' . $headerCells . '</row>';
    $excelRow = 6;
    foreach ($rows as $row) {
        $cells = '';
        foreach (array_values($row) as $column => $value) {
            $numeric = is_int($value) || is_float($value);
            $cells .= account_ledger_export_cell(
                account_ledger_export_column($column + 1) . $excelRow,
                $value,
                $numeric ? 13 : 6,
                $numeric ? 'number' : 'text'
            );
        }
        $sheetRows[] = '<row r="' . $excelRow . '" ht="24" customHeight="1">' . $cells . '</row>';
        $excelRow++;
    }
    if (!$rows) {
        $sheetRows[] = '<row r="6" ht="30" customHeight="1">' . account_ledger_export_cell('A6', 'لا توجد نتائج ضمن الفلاتر المحددة.', 4) . '</row>';
    }
    $cols = '';
    foreach ($widths as $index => $width) {
        $number = $index + 1;
        $cols .= '<col min="' . $number . '" max="' . $number . '" width="' . $width . '" customWidth="1"/>';
    }
    $merges = ['A1:' . $lastColumn . '1', 'A2:' . $lastColumn . '2', 'A3:' . $lastColumn . '3'];
    if (!$rows) {
        $merges[] = 'A6:' . $lastColumn . '6';
    }
    $mergeXml = implode('', array_map(static fn(string $range): string => '<mergeCell ref="' . $range . '"/>', $merges));
    $lastDataRow = max(5, $excelRow - 1);

    return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
        . '<worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">'
        . '<sheetPr><pageSetUpPr fitToPage="1"/></sheetPr><sheetViews><sheetView rightToLeft="1" showGridLines="0" workbookViewId="0"><pane ySplit="5" topLeftCell="A6" activePane="bottomLeft" state="frozen"/></sheetView></sheetViews>'
        . '<sheetFormatPr defaultRowHeight="21"/><cols>' . $cols . '</cols><sheetData>' . implode('', $sheetRows) . '</sheetData>'
        . ($rows ? '<autoFilter ref="A5:' . $lastColumn . $lastDataRow . '"/>' : '')
        . '<mergeCells count="' . count($merges) . '">' . $mergeXml . '</mergeCells>'
        . '<pageMargins left="0.2" right="0.2" top="0.35" bottom="0.35" header="0.2" footer="0.2"/><pageSetup paperSize="9" orientation="landscape" fitToWidth="1" fitToHeight="0"/>'
        . '</worksheet>';
}

function attendance_leave_report_create_xlsx(PDO $pdo, array $data, array $filters): string
{
    if (!class_exists(ZipArchive::class)) {
        throw new RuntimeException('امتداد ZipArchive المطلوب لإنشاء Excel غير مفعّل على الاستضافة.');
    }
    $summaryRows = [];
    foreach ($data['rows'] as $index => $row) {
        $summaryRows[] = [
            $index + 1,
            $row['full_name'],
            $row['employee_code'],
            $row['school_name'] ?: '-',
            hr_employee_type_label($row['employee_type']),
            $row['scheduled_days'],
            $row['present_days'],
            $row['absence_days'],
            $row['paid_leave_days'],
            $row['unpaid_leave_days'],
            $row['holiday_days'],
            $row['incomplete_days'],
            $row['attendance_rate'] . '%',
        ];
    }
    $leaveRows = [];
    foreach ($data['leaves'] as $index => $leave) {
        $leaveRows[] = [
            $index + 1,
            $leave['full_name'],
            $leave['employee_code'],
            $leave['school_name'] ?: '-',
            attendance_leave_type_label((string) $leave['leave_type']),
            short_date((string) $leave['date_from']),
            short_date((string) $leave['date_to']),
            (int) $leave['working_days'],
            $leave['notes'] ?: '-',
            $leave['approved_by_name'] ?: '-',
        ];
    }

    $temp = tempnam(sys_get_temp_dir(), 'attendance-leave-report-');
    if ($temp === false) {
        throw new RuntimeException('تعذر إنشاء ملف Excel المؤقت.');
    }
    $zip = new ZipArchive();
    if ($zip->open($temp, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
        @unlink($temp);
        throw new RuntimeException('تعذر إنشاء ملف Excel.');
    }
    $sheetNames = ['ملخص الدوام', 'تفاصيل الإجازات'];
    $period = 'الفترة: ' . attendance_leave_report_period_label($filters)
        . ' | الموظف: ' . ($filters['employee_name'] ?: 'الكل')
        . ' | تاريخ الإصدار: ' . date('Y/m/d H:i');
    $sheet1 = attendance_leave_report_excel_sheet(
        $pdo,
        'تقرير الدوام والإجازات',
        $period,
        ['ت', 'الموظف', 'الرقم الوظيفي', 'المدرسة', 'الفئة', 'أيام الدوام', 'الحضور', 'الغياب', 'إجازة بعذر', 'بدون راتب', 'العطل', 'دوام ناقص', 'نسبة الحضور'],
        $summaryRows,
        [7, 27, 17, 24, 15, 14, 12, 12, 14, 14, 12, 14, 14]
    );
    $sheet2 = attendance_leave_report_excel_sheet(
        $pdo,
        'تفاصيل إجازات الموظفين',
        $period,
        ['ت', 'الموظف', 'الرقم الوظيفي', 'المدرسة', 'نوع الإجازة', 'من', 'إلى', 'أيام العمل', 'الملاحظات', 'المعتمد'],
        $leaveRows,
        [7, 27, 17, 24, 18, 14, 14, 14, 36, 22]
    );
    $zip->addFromString('[Content_Types].xml', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types"><Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/><Default Extension="xml" ContentType="application/xml"/><Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/><Override PartName="/xl/styles.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.styles+xml"/><Override PartName="/xl/worksheets/sheet1.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/><Override PartName="/xl/worksheets/sheet2.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/><Override PartName="/docProps/core.xml" ContentType="application/vnd.openxmlformats-package.core-properties+xml"/><Override PartName="/docProps/app.xml" ContentType="application/vnd.openxmlformats-officedocument.extended-properties+xml"/></Types>');
    $zip->addFromString('_rels/.rels', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"><Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="xl/workbook.xml"/><Relationship Id="rId2" Type="http://schemas.openxmlformats.org/package/2006/relationships/metadata/core-properties" Target="docProps/core.xml"/><Relationship Id="rId3" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/extended-properties" Target="docProps/app.xml"/></Relationships>');
    $zip->addFromString('xl/workbook.xml', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships"><bookViews><workbookView activeTab="0"/></bookViews><sheets><sheet name="' . account_ledger_export_xml($sheetNames[0]) . '" sheetId="1" r:id="rId1"/><sheet name="' . account_ledger_export_xml($sheetNames[1]) . '" sheetId="2" r:id="rId2"/></sheets></workbook>');
    $zip->addFromString('xl/_rels/workbook.xml.rels', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"><Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/sheet1.xml"/><Relationship Id="rId2" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/sheet2.xml"/><Relationship Id="rId3" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/styles" Target="styles.xml"/></Relationships>');
    $zip->addFromString('xl/styles.xml', account_ledger_export_styles_xml());
    $zip->addFromString('xl/worksheets/sheet1.xml', $sheet1);
    $zip->addFromString('xl/worksheets/sheet2.xml', $sheet2);
    $zip->addFromString('docProps/core.xml', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><cp:coreProperties xmlns:cp="http://schemas.openxmlformats.org/package/2006/metadata/core-properties" xmlns:dc="http://purl.org/dc/elements/1.1/" xmlns:dcterms="http://purl.org/dc/terms/" xmlns:xsi="http://www.w3.org/2001/XMLSchema-instance"><dc:title>تقرير الدوام والإجازات</dc:title><dc:creator>' . account_ledger_export_xml(attendance_report_school_name($pdo)) . '</dc:creator><dcterms:created xsi:type="dcterms:W3CDTF">' . gmdate('Y-m-d\TH:i:s\Z') . '</dcterms:created></cp:coreProperties>');
    $zip->addFromString('docProps/app.xml', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><Properties xmlns="http://schemas.openxmlformats.org/officeDocument/2006/extended-properties"><Application>مدارس زهور بغداد</Application></Properties>');
    if (!$zip->close()) {
        @unlink($temp);
        throw new RuntimeException('تعذر إكمال ملف Excel.');
    }
    return $temp;
}

function attendance_leave_report_stream_xlsx(PDO $pdo, array $data, array $filters): never
{
    $temp = attendance_leave_report_create_xlsx($pdo, $data, $filters);
    while (ob_get_level() > 0) {
        ob_end_clean();
    }
    header('Content-Type: application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
    header('Content-Disposition: attachment; filename="attendance-leave-report-' . date('Ymd-His') . '.xlsx"');
    header('Content-Length: ' . filesize($temp));
    header('Cache-Control: private, max-age=0, must-revalidate');
    header('X-Content-Type-Options: nosniff');
    readfile($temp);
    @unlink($temp);
    exit;
}

function attendance_leave_report_document_body(PDO $pdo, array $data, array $filters): string
{
    $summaryRows = '';
    foreach ($data['rows'] as $index => $row) {
        $summaryRows .= '<tr><td>' . ($index + 1) . '</td><td>' . e($row['full_name']) . '</td><td>' . e($row['employee_code']) . '</td>'
            . '<td>' . e($row['school_name'] ?: '-') . '</td><td>' . e(hr_employee_type_label($row['employee_type'])) . '</td>'
            . '<td>' . e((string) $row['scheduled_days']) . '</td><td>' . e((string) $row['present_days']) . '</td>'
            . '<td>' . e((string) $row['absence_days']) . '</td><td>' . e((string) $row['paid_leave_days']) . '</td>'
            . '<td>' . e((string) $row['unpaid_leave_days']) . '</td><td>' . e((string) $row['incomplete_days']) . '</td>'
            . '<td>' . e((string) $row['attendance_rate']) . '%</td></tr>';
    }
    if ($summaryRows === '') {
        $summaryRows = '<tr><td colspan="12">لا توجد بيانات ضمن الفلاتر المحددة.</td></tr>';
    }
    $leaveRows = '';
    foreach ($data['leaves'] as $index => $leave) {
        $leaveRows .= '<tr><td>' . ($index + 1) . '</td><td>' . e($leave['full_name']) . '</td><td>' . e($leave['employee_code']) . '</td>'
            . '<td>' . e($leave['school_name'] ?: '-') . '</td><td>' . e(attendance_leave_type_label((string) $leave['leave_type'])) . '</td>'
            . '<td>' . e(short_date((string) $leave['date_from'])) . '</td><td>' . e(short_date((string) $leave['date_to'])) . '</td>'
            . '<td>' . e((string) $leave['working_days']) . '</td><td>' . e($leave['notes'] ?: '-') . '</td></tr>';
    }
    if ($leaveRows === '') {
        $leaveRows = '<tr><td colspan="9">لا توجد إجازات معتمدة ضمن الفترة المحددة.</td></tr>';
    }
    $logo = print_logo_data_uri($pdo);
    $logoCell = $logo !== '' ? '<img src="' . e($logo) . '" alt="شعار المدرسة">' : '';
    $summary = $data['summary'];

    return '<main class="attendance-leave-paper"><header><div class="logo">' . $logoCell . '</div><div><h1>' . e(attendance_report_school_name($pdo)) . '</h1><p>' . e(school_print_address($pdo)) . '</p><h2>تقرير الدوام والإجازات</h2></div><div class="issued"><span>تاريخ الإصدار</span><strong>' . e(date('Y/m/d H:i')) . '</strong></div></header>'
        . '<table class="meta"><tr><td><span>الفترة</span><strong>' . e(attendance_leave_report_period_label($filters)) . '</strong></td><td><span>الموظف</span><strong>' . e($filters['employee_name'] ?: 'كل الموظفين') . '</strong></td><td><span>عدد الموظفين</span><strong>' . e((string) $summary['employees_count']) . '</strong></td></tr></table>'
        . '<table class="totals"><tr><td><span>أيام الدوام</span><strong>' . e((string) $summary['scheduled_days']) . '</strong></td><td><span>الحضور</span><strong>' . e((string) $summary['present_days']) . '</strong></td><td><span>الغياب</span><strong>' . e((string) $summary['absence_days']) . '</strong></td><td><span>الإجازات</span><strong>' . e((string) $summary['leave_days']) . '</strong></td><td><span>دوام ناقص</span><strong>' . e((string) $summary['incomplete_days']) . '</strong></td></tr></table>'
        . '<h3>ملخص الدوام</h3><table class="data"><thead><tr><th>ت</th><th>الموظف</th><th>الرقم</th><th>المدرسة</th><th>الفئة</th><th>الدوام</th><th>الحضور</th><th>الغياب</th><th>إجازة بعذر</th><th>بدون راتب</th><th>ناقص</th><th>النسبة</th></tr></thead><tbody>' . $summaryRows . '</tbody></table>'
        . '<h3 class="leave-title">تفاصيل الإجازات</h3><table class="data leave-data"><thead><tr><th>ت</th><th>الموظف</th><th>الرقم</th><th>المدرسة</th><th>نوع الإجازة</th><th>من</th><th>إلى</th><th>أيام العمل</th><th>الملاحظات</th></tr></thead><tbody>' . $leaveRows . '</tbody></table>'
        . '<footer><span>مسؤول الموارد البشرية</span><span>مدير الإدارة</span><span>ختم المدرسة</span></footer></main>';
}

function attendance_leave_report_document_css(): string
{
    return '@font-face{font-family:Thmanyah;src:url("' . e(asset('fonts/thmanyahsans-regular.otf')) . '")}@font-face{font-family:Thmanyah;src:url("' . e(asset('fonts/thmanyahsans-bold.ttf')) . '");font-weight:700}'
        . '@page{size:A4 landscape;margin:0}*{box-sizing:border-box}html,body{width:297mm;margin:0;background:#fff;color:#1b2922;direction:rtl;font-family:Arial,sans-serif}.attendance-leave-paper{width:297mm;min-height:210mm;padding:8mm 9mm;border-top:2.2mm solid #118c44}.attendance-leave-paper header{display:grid;grid-template-columns:24mm 1fr 38mm;align-items:center;gap:4mm;padding-bottom:3mm;border-bottom:1px solid #118c44;text-align:center}.attendance-leave-paper .logo img{display:block;width:20mm;height:20mm;object-fit:contain}.attendance-leave-paper h1,.attendance-leave-paper h2,.attendance-leave-paper h3,.attendance-leave-paper footer{font-family:Thmanyah,Arial,sans-serif;font-weight:700}.attendance-leave-paper h1{margin:0;color:#0d6933;font-size:19pt}.attendance-leave-paper h2{margin:1.5mm 0 0;font-size:13pt}.attendance-leave-paper header p{margin:1mm 0;color:#63736b;font-size:8pt}.issued{padding:2mm;border-top:1.3mm solid #fcdb06;background:#eff7f2}.issued span,.meta span,.totals span{display:block;color:#677a70;font-size:7.4pt}.issued strong,.meta strong,.totals strong{display:block;margin-top:.7mm;font-size:9pt}.meta,.totals,.data{width:100%;border-collapse:collapse}.meta{margin:2.5mm 0 2mm}.meta td{width:33.33%;padding:1.8mm;border:1px solid #cbd9d2}.totals{margin-bottom:2.5mm}.totals td{padding:1.6mm;border:1px solid #cbd9d2;background:#f1f8f4;text-align:center}.totals strong{color:#0d6933;font-size:10.5pt}.attendance-leave-paper h3{margin:2.2mm 0 1.3mm;color:#0d6933;font-size:10.5pt}.data{font-size:6.9pt}.data th{padding:1.3mm .8mm;border:1px solid #118c44;border-top:1mm solid #fcdb06;background:#118c44;color:#fff;font-family:Thmanyah,Arial,sans-serif;font-weight:700}.data td{padding:1.15mm .8mm;border:1px solid #ccd8d2;text-align:center}.data tbody tr:nth-child(even) td{background:#f7faf8}.data thead{display:table-header-group}.data tr{break-inside:avoid;page-break-inside:avoid}.leave-title{break-before:auto;margin-top:4mm!important}.leave-data{font-size:7pt}.attendance-leave-paper footer{display:grid;grid-template-columns:repeat(3,1fr);gap:16mm;margin:8mm 10mm 0;text-align:center;font-size:8.5pt}.attendance-leave-paper footer span{padding-top:2mm;border-top:1px solid #5f7067}@media print{html,body{width:297mm!important}.attendance-leave-paper{margin:0}}';
}

function attendance_leave_report_stream_pdf(PDO $pdo, array $data, array $filters): never
{
    $GLOBALS['zuhur_pdf_format'] = 'a4-landscape';
    $GLOBALS['zuhur_pdf_hide_watermark'] = true;
    $html = '<!doctype html><html lang="ar" dir="rtl"><head><meta charset="utf-8"><title>تقرير الدوام والإجازات</title><style>'
        . attendance_leave_report_document_css()
        . '</style></head><body>'
        . attendance_leave_report_document_body($pdo, $data, $filters)
        . '</body></html>';
    $binary = pdf_output_binary($html);
    while (ob_get_level() > 0) {
        ob_end_clean();
    }
    header('Content-Type: application/pdf');
    header('Content-Disposition: attachment; filename="attendance-leave-report-' . date('Ymd-His') . '.pdf"');
    header('Content-Length: ' . strlen($binary));
    header('Cache-Control: private, max-age=0, must-revalidate');
    echo $binary;
    exit;
}
