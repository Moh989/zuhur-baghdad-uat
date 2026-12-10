<?php
declare(strict_types=1);

require_once BASE_PATH . '/includes/functions/account_ledger_export_functions.php';

function attendance_report_school_name(PDO $pdo): string
{
    return $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite' ? APP_NAME : school_system_name($pdo);
}

function attendance_report_filters(array $input): array
{
    $dateFrom = array_key_exists('date_from', $input) ? trim((string) $input['date_from']) : date('Y-m-01');
    $dateTo = array_key_exists('date_to', $input) ? trim((string) $input['date_to']) : date('Y-m-d');
    $dateFrom = preg_match('/^\d{4}-\d{2}-\d{2}$/', $dateFrom) ? $dateFrom : '';
    $dateTo = preg_match('/^\d{4}-\d{2}-\d{2}$/', $dateTo) ? $dateTo : '';
    if ($dateFrom !== '' && $dateTo !== '' && $dateFrom > $dateTo) {
        [$dateFrom, $dateTo] = [$dateTo, $dateFrom];
    }

    $eventType = strtolower(trim((string) ($input['event_type'] ?? '')));
    $status = strtolower(trim((string) ($input['processing_status'] ?? '')));
    $employeeType = strtolower(trim((string) ($input['employee_type'] ?? '')));

    return [
        'employee_name' => mb_substr(trim((string) ($input['employee_name'] ?? '')), 0, 180),
        'date_from' => $dateFrom,
        'date_to' => $dateTo,
        'device_id' => max(0, (int) ($input['device_id'] ?? 0)),
        'building_id' => max(0, (int) ($input['building_id'] ?? 0)),
        'employee_type' => in_array($employeeType, ['teaching', 'driver'], true) ? $employeeType : '',
        'event_type' => in_array($eventType, ['in', 'out', 'auto'], true) ? $eventType : '',
        'processing_status' => in_array($status, ['pending', 'processed', 'rejected'], true) ? $status : '',
    ];
}

function attendance_report_where(PDO $pdo, array $filters, ?array $user = null): array
{
    $where = ['1=1'];
    $params = [];
    if ($filters['employee_name'] !== '') {
        $term = '%' . $filters['employee_name'] . '%';
        $where[] = '(employees.full_name LIKE ? OR employees.employee_code LIKE ? OR employees.biometric_code LIKE ? OR attendance_raw_events.employee_code LIKE ? OR attendance_raw_events.biometric_code LIKE ?)';
        array_push($params, $term, $term, $term, $term, $term);
    }
    if ($filters['date_from'] !== '') {
        $where[] = 'attendance_raw_events.event_at >= ?';
        $params[] = $filters['date_from'] . ' 00:00:00';
    }
    if ($filters['date_to'] !== '') {
        $where[] = 'attendance_raw_events.event_at < ?';
        $params[] = date('Y-m-d 00:00:00', strtotime($filters['date_to'] . ' +1 day'));
    }
    if ($filters['device_id'] > 0) {
        $where[] = 'attendance_raw_events.device_id = ?';
        $params[] = $filters['device_id'];
    }
    if ($filters['building_id'] > 0) {
        $where[] = 'attendance_devices.building_id = ?';
        $params[] = $filters['building_id'];
    }
    if ($filters['employee_type'] !== '') {
        $where[] = 'employees.employee_type = ?';
        $params[] = $filters['employee_type'];
    }
    if ($filters['event_type'] !== '') {
        $where[] = 'attendance_raw_events.event_type = ?';
        $params[] = $filters['event_type'];
    }
    if ($filters['processing_status'] !== '') {
        $where[] = 'attendance_raw_events.processing_status = ?';
        $params[] = $filters['processing_status'];
    }

    $schoolIds = cashbox_visible_school_ids($pdo, $user ?? current_user($pdo));
    if ($schoolIds !== null) {
        if (!$schoolIds) {
            $where[] = '1=0';
        } else {
            $where[] = 'employees.school_id IN (' . implode(',', array_fill(0, count($schoolIds), '?')) . ')';
            array_push($params, ...$schoolIds);
        }
    }

    return [' WHERE ' . implode(' AND ', $where), $params];
}

function attendance_report_from_sql(): string
{
    return " FROM attendance_raw_events
             INNER JOIN attendance_devices ON attendance_devices.id = attendance_raw_events.device_id
             LEFT JOIN attendance_buildings ON attendance_buildings.id = attendance_devices.building_id
             LEFT JOIN employees ON employees.id = attendance_raw_events.employee_id
             LEFT JOIN schools ON schools.id = employees.school_id
             LEFT JOIN employee_attendance_days ON employee_attendance_days.employee_id = attendance_raw_events.employee_id
                  AND employee_attendance_days.attendance_date = DATE(attendance_raw_events.event_at) ";
}

function attendance_report_fetch_rows(PDO $pdo, array $filters, ?int $limit = null, int $offset = 0, ?array $user = null): array
{
    [$where, $params] = attendance_report_where($pdo, $filters, $user);
    $limitSql = $limit === null ? '' : ' LIMIT ' . max(1, min(500, $limit)) . ' OFFSET ' . max(0, $offset);

    return fetch_all(
        $pdo,
        "SELECT attendance_raw_events.id, attendance_raw_events.event_at, attendance_raw_events.event_type,
                attendance_raw_events.verification_method, attendance_raw_events.processing_status,
                attendance_raw_events.error_message, attendance_raw_events.employee_code AS source_employee_code,
                attendance_raw_events.biometric_code AS source_biometric_code,
                attendance_devices.name AS device_name, attendance_devices.device_code,
                attendance_devices.employee_group, attendance_buildings.id AS building_id,
                attendance_buildings.name AS building_name,
                CASE
                    WHEN employee_attendance_days.first_in_event_id=attendance_raw_events.id THEN 'first_in'
                    WHEN employee_attendance_days.last_out_event_id=attendance_raw_events.id THEN 'last_out'
                    WHEN attendance_raw_events.processing_status='processed' THEN 'ignored'
                    ELSE 'unprocessed'
                END AS daily_role,
                employees.id AS employee_id, employees.full_name AS employee_name,
                employees.employee_code, employees.biometric_code, employees.job_title, employees.employee_type,
                schools.name AS school_name"
        . attendance_report_from_sql() . $where
        . ' ORDER BY attendance_raw_events.event_at DESC, attendance_raw_events.id DESC' . $limitSql,
        $params
    );
}

function attendance_report_summary(PDO $pdo, array $filters, ?array $user = null): array
{
    [$where, $params] = attendance_report_where($pdo, $filters, $user);
    $row = fetch_one(
        $pdo,
        "SELECT COUNT(*) AS total_count,
                COUNT(DISTINCT CASE WHEN attendance_raw_events.employee_id IS NOT NULL THEN attendance_raw_events.employee_id END) AS employees_count,
                SUM(CASE WHEN attendance_raw_events.event_type='in' THEN 1 ELSE 0 END) AS in_count,
                SUM(CASE WHEN attendance_raw_events.event_type='out' THEN 1 ELSE 0 END) AS out_count,
                SUM(CASE WHEN attendance_raw_events.event_type='auto' THEN 1 ELSE 0 END) AS auto_count,
                SUM(CASE WHEN attendance_raw_events.processing_status='pending' THEN 1 ELSE 0 END) AS pending_count,
                SUM(CASE WHEN attendance_raw_events.processing_status='rejected' THEN 1 ELSE 0 END) AS rejected_count,
                SUM(CASE WHEN employee_attendance_days.first_in_event_id=attendance_raw_events.id THEN 1 ELSE 0 END) AS accepted_in_count,
                SUM(CASE WHEN employee_attendance_days.last_out_event_id=attendance_raw_events.id THEN 1 ELSE 0 END) AS accepted_out_count,
                SUM(CASE WHEN attendance_raw_events.processing_status='processed'
                              AND employee_attendance_days.first_in_event_id<>attendance_raw_events.id
                              AND COALESCE(employee_attendance_days.last_out_event_id,0)<>attendance_raw_events.id
                         THEN 1 ELSE 0 END) AS ignored_count"
        . attendance_report_from_sql() . $where,
        $params
    ) ?: [];

    foreach (['total_count', 'employees_count', 'in_count', 'out_count', 'auto_count', 'pending_count', 'rejected_count', 'accepted_in_count', 'accepted_out_count', 'ignored_count'] as $key) {
        $row[$key] = (int) ($row[$key] ?? 0);
    }
    return $row;
}

function attendance_daily_role_label(?string $role): string
{
    return match ($role) {
        'first_in' => 'أول دخول معتمد',
        'last_out' => 'آخر خروج معتمد',
        'ignored' => 'بصمة وسطية غير محتسبة',
        default => 'بانتظار المعالجة',
    };
}

function attendance_report_device_group_label(?string $group): string
{
    if (function_exists('attendance_device_group_label')) {
        return attendance_device_group_label($group);
    }
    return match ($group) {
        'drivers' => 'السواق',
        'staff' => 'المحاضرون والموظفون الإداريون',
        default => 'جميع الموظفين',
    };
}

function attendance_report_daily_rows(PDO $pdo, array $filters, ?array $user = null, int $limit = 300): array
{
    $where = ['employees.deleted_at IS NULL'];
    $params = [];
    if ($filters['employee_name'] !== '') {
        $term = '%' . $filters['employee_name'] . '%';
        $where[] = '(employees.full_name LIKE ? OR employees.employee_code LIKE ? OR employees.biometric_code LIKE ?)';
        array_push($params, $term, $term, $term);
    }
    if ($filters['date_from'] !== '') {
        $where[] = 'employee_attendance_days.attendance_date >= ?';
        $params[] = $filters['date_from'];
    }
    if ($filters['date_to'] !== '') {
        $where[] = 'employee_attendance_days.attendance_date <= ?';
        $params[] = $filters['date_to'];
    }
    if ($filters['employee_type'] !== '') {
        $where[] = 'employees.employee_type = ?';
        $params[] = $filters['employee_type'];
    }
    if ($filters['device_id'] > 0) {
        $where[] = '(employee_attendance_days.first_in_device_id=? OR employee_attendance_days.last_out_device_id=?)';
        array_push($params, $filters['device_id'], $filters['device_id']);
    }
    if ($filters['building_id'] > 0) {
        $where[] = '(entry_device.building_id=? OR exit_device.building_id=?)';
        array_push($params, $filters['building_id'], $filters['building_id']);
    }
    $schoolIds = cashbox_visible_school_ids($pdo, $user ?? current_user($pdo));
    if ($schoolIds !== null) {
        if (!$schoolIds) {
            $where[] = '1=0';
        } else {
            $where[] = 'employees.school_id IN (' . implode(',', array_fill(0, count($schoolIds), '?')) . ')';
            array_push($params, ...$schoolIds);
        }
    }
    $limit = max(1, min(1000, $limit));
    return fetch_all(
        $pdo,
        "SELECT employee_attendance_days.*,employees.full_name,employees.employee_code,
                employees.biometric_code,employees.employee_type,employees.job_title,
                schools.name AS school_name,
                entry_device.name AS entry_device_name,entry_building.name AS entry_building_name,
                exit_device.name AS exit_device_name,exit_building.name AS exit_building_name
         FROM employee_attendance_days
         INNER JOIN employees ON employees.id=employee_attendance_days.employee_id
         LEFT JOIN schools ON schools.id=employees.school_id
         LEFT JOIN attendance_devices entry_device ON entry_device.id=employee_attendance_days.first_in_device_id
         LEFT JOIN attendance_buildings entry_building ON entry_building.id=entry_device.building_id
         LEFT JOIN attendance_devices exit_device ON exit_device.id=employee_attendance_days.last_out_device_id
         LEFT JOIN attendance_buildings exit_building ON exit_building.id=exit_device.building_id
         WHERE " . implode(' AND ', $where) . "
         ORDER BY employee_attendance_days.attendance_date DESC,employee_attendance_days.first_in DESC
         LIMIT {$limit}",
        $params
    );
}

function attendance_report_visible_employees(PDO $pdo, ?array $user = null): array
{
    $where = ["employees.deleted_at IS NULL", "employees.status='active'"];
    $params = [];
    $schoolIds = cashbox_visible_school_ids($pdo, $user ?? current_user($pdo));
    if ($schoolIds !== null) {
        if (!$schoolIds) {
            $where[] = '1=0';
        } else {
            $where[] = 'employees.school_id IN (' . implode(',', array_fill(0, count($schoolIds), '?')) . ')';
            array_push($params, ...$schoolIds);
        }
    }
    return fetch_all(
        $pdo,
        'SELECT employees.full_name, employees.employee_code, employees.biometric_code, schools.name AS school_name
         FROM employees LEFT JOIN schools ON schools.id=employees.school_id
         WHERE ' . implode(' AND ', $where) . ' ORDER BY employees.full_name',
        $params
    );
}

function attendance_event_type_label(string $type): string
{
    return match ($type) {
        'in' => 'دخول',
        'out' => 'خروج',
        default => 'تلقائي',
    };
}

function attendance_processing_status_label(string $status): string
{
    return match ($status) {
        'processed' => 'تمت المطابقة',
        'rejected' => 'تحتاج مطابقة',
        default => 'قيد المعالجة',
    };
}

function attendance_verification_label(?string $method): string
{
    return match (strtolower(trim((string) $method))) {
        'fingerprint', 'fp' => 'بصمة إصبع',
        'face' => 'بصمة وجه',
        'card' => 'بطاقة',
        'password', 'pin' => 'رمز سري',
        '' => '-',
        default => (string) $method,
    };
}

function attendance_report_period_label(array $filters): string
{
    if ($filters['date_from'] === '' && $filters['date_to'] === '') {
        return 'كل الفترات';
    }
    return ($filters['date_from'] !== '' ? short_date($filters['date_from']) : 'البداية')
        . ' إلى ' . ($filters['date_to'] !== '' ? short_date($filters['date_to']) : 'اليوم');
}

function attendance_report_excel_sheet(PDO $pdo, array $rows, array $filters, array $summary): string
{
    $headers = ['ت', 'التاريخ', 'الوقت', 'اسم الموظف', 'الرقم الوظيفي', 'رقم البصمة', 'المدرسة', 'المبنى', 'الجهاز', 'الفئة', 'الحركة الواردة', 'الاحتساب اليومي', 'طريقة التحقق', 'حالة المطابقة', 'الملاحظة'];
    $widths = [7, 14, 12, 28, 18, 16, 24, 20, 23, 25, 14, 23, 16, 18, 34];
    $lastColumn = account_ledger_export_column(count($headers));
    $sheetRows = [];
    $sheetRows[] = '<row r="1" ht="34" customHeight="1">' . account_ledger_export_cell('A1', attendance_report_school_name($pdo), 1) . '</row>';
    $sheetRows[] = '<row r="2" ht="27" customHeight="1">' . account_ledger_export_cell('A2', 'كشف البصمة والحضور', 2) . '</row>';
    $sheetRows[] = '<row r="3" ht="24" customHeight="1">' . account_ledger_export_cell('A3', 'الفترة: ' . attendance_report_period_label($filters) . ' | الموظف: ' . ($filters['employee_name'] ?: 'الكل') . ' | تاريخ الإصدار: ' . date('Y/m/d H:i'), 3) . '</row>';
    $sheetRows[] = '<row r="4" ht="24" customHeight="1">' . account_ledger_export_cell('A4', 'إجمالي البصمات: ' . $summary['total_count'] . ' | الموظفون: ' . $summary['employees_count'] . ' | دخول: ' . $summary['in_count'] . ' | خروج: ' . $summary['out_count'] . ' | تحتاج مطابقة: ' . ($summary['pending_count'] + $summary['rejected_count']), 3) . '</row>';
    $headerCells = '';
    foreach ($headers as $index => $header) {
        $headerCells .= account_ledger_export_cell(account_ledger_export_column($index + 1) . '6', $header, 5);
    }
    $sheetRows[] = '<row r="6" ht="29" customHeight="1">' . $headerCells . '</row>';
    $excelRow = 7;
    foreach ($rows as $index => $row) {
        $values = [
            $index + 1,
            date('Y/m/d', strtotime((string) $row['event_at'])),
            date('H:i:s', strtotime((string) $row['event_at'])),
            $row['employee_name'] ?: 'بانتظار المطابقة',
            $row['employee_code'] ?: $row['source_employee_code'] ?: '-',
            $row['biometric_code'] ?: $row['source_biometric_code'] ?: '-',
            $row['school_name'] ?: '-', $row['building_name'] ?: '-', $row['device_name'],
            attendance_report_device_group_label($row['employee_group']),
            attendance_event_type_label((string) $row['event_type']),
            attendance_daily_role_label($row['daily_role']),
            attendance_verification_label($row['verification_method']),
            attendance_processing_status_label((string) $row['processing_status']),
            $row['error_message'] ?: '-',
        ];
        $cells = '';
        foreach ($values as $column => $value) {
            $cells .= account_ledger_export_cell(account_ledger_export_column($column + 1) . $excelRow, $value, $column === 0 ? 13 : 6, $column === 0 ? 'number' : 'text');
        }
        $sheetRows[] = '<row r="' . $excelRow . '" ht="24" customHeight="1">' . $cells . '</row>';
        $excelRow++;
    }
    if (!$rows) {
        $sheetRows[] = '<row r="7" ht="30" customHeight="1">' . account_ledger_export_cell('A7', 'لا توجد بصمات ضمن الفلاتر المحددة.', 4) . '</row>';
    }
    $cols = '';
    foreach ($widths as $index => $width) {
        $number = $index + 1;
        $cols .= '<col min="' . $number . '" max="' . $number . '" width="' . $width . '" customWidth="1"/>';
    }
    $lastDataRow = max(6, $excelRow - 1);
    $merges = ['A1:' . $lastColumn . '1', 'A2:' . $lastColumn . '2', 'A3:' . $lastColumn . '3', 'A4:' . $lastColumn . '4'];
    if (!$rows) {
        $merges[] = 'A7:' . $lastColumn . '7';
    }
    $mergeXml = implode('', array_map(static fn(string $range): string => '<mergeCell ref="' . $range . '"/>', $merges));

    return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
        . '<worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">'
        . '<sheetPr><pageSetUpPr fitToPage="1"/></sheetPr><sheetViews><sheetView rightToLeft="1" showGridLines="0" workbookViewId="0"><pane ySplit="6" topLeftCell="A7" activePane="bottomLeft" state="frozen"/></sheetView></sheetViews>'
        . '<sheetFormatPr defaultRowHeight="21"/><cols>' . $cols . '</cols><sheetData>' . implode('', $sheetRows) . '</sheetData>'
        . ($rows ? '<autoFilter ref="A6:' . $lastColumn . $lastDataRow . '"/>' : '')
        . '<mergeCells count="' . count($merges) . '">' . $mergeXml . '</mergeCells>'
        . '<pageMargins left="0.2" right="0.2" top="0.35" bottom="0.35" header="0.2" footer="0.2"/><pageSetup paperSize="9" orientation="landscape" fitToWidth="1" fitToHeight="0"/>'
        . '</worksheet>';
}

function attendance_report_create_xlsx(PDO $pdo, array $rows, array $filters, array $summary): string
{
    if (!class_exists(ZipArchive::class)) {
        throw new RuntimeException('امتداد ZipArchive المطلوب لإنشاء Excel غير مفعّل على الاستضافة.');
    }
    $temp = tempnam(sys_get_temp_dir(), 'attendance-report-');
    if ($temp === false) {
        throw new RuntimeException('تعذر إنشاء ملف Excel المؤقت.');
    }
    $zip = new ZipArchive();
    if ($zip->open($temp, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
        @unlink($temp);
        throw new RuntimeException('تعذر إنشاء ملف Excel.');
    }
    $sheetName = 'كشف البصمة';
    $zip->addFromString('[Content_Types].xml', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types"><Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/><Default Extension="xml" ContentType="application/xml"/><Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/><Override PartName="/xl/styles.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.styles+xml"/><Override PartName="/xl/worksheets/sheet1.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/><Override PartName="/docProps/core.xml" ContentType="application/vnd.openxmlformats-package.core-properties+xml"/><Override PartName="/docProps/app.xml" ContentType="application/vnd.openxmlformats-officedocument.extended-properties+xml"/></Types>');
    $zip->addFromString('_rels/.rels', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"><Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="xl/workbook.xml"/><Relationship Id="rId2" Type="http://schemas.openxmlformats.org/package/2006/relationships/metadata/core-properties" Target="docProps/core.xml"/><Relationship Id="rId3" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/extended-properties" Target="docProps/app.xml"/></Relationships>');
    $zip->addFromString('xl/workbook.xml', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships"><bookViews><workbookView activeTab="0"/></bookViews><sheets><sheet name="' . account_ledger_export_xml($sheetName) . '" sheetId="1" r:id="rId1"/></sheets></workbook>');
    $zip->addFromString('xl/_rels/workbook.xml.rels', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"><Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/sheet1.xml"/><Relationship Id="rId2" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/styles" Target="styles.xml"/></Relationships>');
    $zip->addFromString('xl/styles.xml', account_ledger_export_styles_xml());
    $zip->addFromString('xl/worksheets/sheet1.xml', attendance_report_excel_sheet($pdo, $rows, $filters, $summary));
    $zip->addFromString('docProps/core.xml', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><cp:coreProperties xmlns:cp="http://schemas.openxmlformats.org/package/2006/metadata/core-properties" xmlns:dc="http://purl.org/dc/elements/1.1/" xmlns:dcterms="http://purl.org/dc/terms/" xmlns:xsi="http://www.w3.org/2001/XMLSchema-instance"><dc:title>' . account_ledger_export_xml($sheetName) . '</dc:title><dc:creator>' . account_ledger_export_xml(attendance_report_school_name($pdo)) . '</dc:creator><dcterms:created xsi:type="dcterms:W3CDTF">' . gmdate('Y-m-d\TH:i:s\Z') . '</dcterms:created></cp:coreProperties>');
    $zip->addFromString('docProps/app.xml', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><Properties xmlns="http://schemas.openxmlformats.org/officeDocument/2006/extended-properties"><Application>مدارس زهور بغداد</Application></Properties>');
    if (!$zip->close()) {
        @unlink($temp);
        throw new RuntimeException('تعذر إكمال ملف Excel.');
    }
    return $temp;
}

function attendance_report_stream_xlsx(PDO $pdo, array $rows, array $filters, array $summary): never
{
    $temp = attendance_report_create_xlsx($pdo, $rows, $filters, $summary);
    while (ob_get_level() > 0) {
        ob_end_clean();
    }
    $filename = 'attendance-report-' . date('Ymd-His') . '.xlsx';
    header('Content-Type: application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
    header('Content-Disposition: attachment; filename="' . $filename . '"');
    header('Content-Length: ' . filesize($temp));
    header('Cache-Control: private, max-age=0, must-revalidate');
    header('X-Content-Type-Options: nosniff');
    readfile($temp);
    @unlink($temp);
    exit;
}

function attendance_report_document_body(PDO $pdo, array $rows, array $filters, array $summary): string
{
    $bodyRows = '';
    foreach ($rows as $index => $row) {
        $eventTimestamp = strtotime((string) $row['event_at']);
        $bodyRows .= '<tr><td>' . ($index + 1) . '</td><td>' . e(date('Y/m/d', $eventTimestamp)) . '</td><td>' . e(date('H:i:s', $eventTimestamp)) . '</td>'
            . '<td>' . e($row['employee_name'] ?: 'بانتظار المطابقة') . '</td><td>' . e($row['employee_code'] ?: $row['source_employee_code'] ?: '-') . '</td>'
            . '<td>' . e($row['biometric_code'] ?: $row['source_biometric_code'] ?: '-') . '</td><td>' . e($row['school_name'] ?: '-') . '</td>'
            . '<td>' . e($row['building_name'] ?: '-') . '</td><td>' . e($row['device_name']) . '</td>'
            . '<td>' . e(attendance_event_type_label((string) $row['event_type'])) . '</td><td>' . e(attendance_daily_role_label($row['daily_role'])) . '</td>'
            . '<td>' . e(attendance_processing_status_label((string) $row['processing_status'])) . '</td></tr>';
    }
    if ($bodyRows === '') {
        $bodyRows = '<tr><td colspan="12">لا توجد بصمات ضمن الفلاتر المحددة.</td></tr>';
    }
    $logo = print_logo_data_uri($pdo);
    $logoCell = $logo !== '' ? '<img src="' . e($logo) . '" width="58" height="58" alt="شعار المدرسة">' : '';

    return '<main class="attendance-paper"><header class="attendance-paper-header"><div class="attendance-paper-logo">' . $logoCell . '</div><div><h1>' . e(attendance_report_school_name($pdo)) . '</h1><p>' . e(school_print_address($pdo)) . '</p><h2>كشف البصمة والحضور</h2></div><div class="attendance-paper-code"><span>تاريخ الإصدار</span><strong>' . e(date('Y/m/d H:i')) . '</strong></div></header>'
        . '<table class="attendance-paper-meta"><tr><td><span>الفترة</span><strong>' . e(attendance_report_period_label($filters)) . '</strong></td><td><span>الموظف</span><strong>' . e($filters['employee_name'] ?: 'كل الموظفين') . '</strong></td><td><span>عدد السجلات</span><strong>' . e((string) $summary['total_count']) . '</strong></td></tr></table>'
        . '<table class="attendance-paper-summary"><tr><td><span>الموظفون</span><strong>' . e((string) $summary['employees_count']) . '</strong></td><td><span>الدخول المعتمد</span><strong>' . e((string) $summary['accepted_in_count']) . '</strong></td><td><span>الخروج المعتمد</span><strong>' . e((string) $summary['accepted_out_count']) . '</strong></td><td><span>وسطية</span><strong>' . e((string) $summary['ignored_count']) . '</strong></td><td><span>تحتاج مطابقة</span><strong>' . e((string) ($summary['pending_count'] + $summary['rejected_count'])) . '</strong></td></tr></table>'
        . '<table class="attendance-paper-table"><thead><tr><th>ت</th><th>التاريخ</th><th>الوقت</th><th>الموظف</th><th>الرقم الوظيفي</th><th>رقم البصمة</th><th>المدرسة</th><th>المبنى</th><th>الجهاز</th><th>الحركة</th><th>الاحتساب</th><th>الحالة</th></tr></thead><tbody>' . $bodyRows . '</tbody></table>'
        . '<table class="attendance-paper-footer"><tr><td>مسؤول البصمة</td><td>مدير الإدارة</td><td>ختم المدرسة</td></tr></table></main>';
}

function attendance_report_document_css(): string
{
    return '@font-face{font-family:Thmanyah;src:url("' . e(asset('fonts/thmanyahsans-regular.otf')) . '")}@font-face{font-family:Thmanyah;src:url("' . e(asset('fonts/thmanyahsans-bold.ttf')) . '");font-weight:700}'
        . '@page{size:A4 landscape;margin:0}*{box-sizing:border-box}html,body{width:297mm;margin:0;background:#fff;color:#18241f;direction:rtl;font-family:Arial,sans-serif}.attendance-paper{width:297mm;min-height:210mm;padding:9mm 10mm;background:#fff;border-top:2.2mm solid #118c44}.attendance-paper-header{display:grid;grid-template-columns:24mm 1fr 36mm;align-items:center;gap:4mm;padding-bottom:4mm;border-bottom:1px solid #118c44;text-align:center}.attendance-paper-logo img{display:block;width:20mm;height:20mm;object-fit:contain}.attendance-paper-header h1,.attendance-paper-header h2{font-family:Thmanyah,Arial,sans-serif;font-weight:700}.attendance-paper-header h1{margin:0;color:#0d6933;font-size:20pt}.attendance-paper-header h2{margin:2mm 0 0;font-size:14pt}.attendance-paper-header p{margin:1mm 0;color:#586b62;font-size:8.5pt}.attendance-paper-code{padding:2mm;border-top:1.4mm solid #fcdb06;background:#edf6f0;text-align:center}.attendance-paper-code span,.attendance-paper-meta span,.attendance-paper-summary span{display:block;color:#66776f;font-size:7.5pt}.attendance-paper-code strong,.attendance-paper-meta strong,.attendance-paper-summary strong{display:block;margin-top:.7mm;font-size:9pt}.attendance-paper-meta,.attendance-paper-summary,.attendance-paper-table{width:100%;border-collapse:collapse}.attendance-paper-meta{margin:3mm 0 2mm}.attendance-paper-meta td{width:33.33%;padding:2mm;border:1px solid #c9d8d1}.attendance-paper-summary{margin-bottom:3mm}.attendance-paper-summary td{padding:1.7mm;border:1px solid #c9d8d1;background:#f3f8f5;text-align:center}.attendance-paper-summary strong{color:#0d6933;font-size:11pt}.attendance-paper-table{font-size:7.2pt}.attendance-paper-table th{padding:1.55mm 1mm;border:1px solid #118c44;border-top:1.2mm solid #fcdb06;background:#118c44;color:#fff;font-family:Thmanyah,Arial,sans-serif;font-weight:700}.attendance-paper-table td{padding:1.35mm 1mm;border:1px solid #cbd7d1;text-align:center}.attendance-paper-table tbody tr:nth-child(even) td{background:#f7faf8}.attendance-paper-table thead{display:table-header-group}.attendance-paper-table tr{break-inside:avoid;page-break-inside:avoid}.attendance-paper-footer{width:calc(100% - 24mm);margin:10mm 12mm 0;border-collapse:separate;border-spacing:15mm 0;text-align:center}.attendance-paper-footer td{width:33.33%;padding-top:2mm;border-top:1px solid #53645c;font-family:Thmanyah,Arial,sans-serif;font-weight:700;font-size:9pt}@media screen{body{background:#e9efec}.attendance-paper{margin:10mm auto;box-shadow:0 12px 34px rgba(24,36,31,.14)}}@media print{html,body{width:297mm!important;min-width:297mm!important}.attendance-paper{margin:0;box-shadow:none}}';
}

function attendance_report_stream_pdf(PDO $pdo, array $rows, array $filters, array $summary): never
{
    $GLOBALS['zuhur_pdf_format'] = 'a4-landscape';
    $GLOBALS['zuhur_pdf_hide_watermark'] = true;
    $html = '<!doctype html><html lang="ar" dir="rtl"><head><meta charset="utf-8"><title>كشف البصمة</title></head><body>'
        . attendance_report_document_body($pdo, $rows, $filters, $summary) . '</body></html>';
    $binary = pdf_output_binary($html);
    while (ob_get_level() > 0) {
        ob_end_clean();
    }
    header('Content-Type: application/pdf');
    header('Content-Disposition: attachment; filename="attendance-report-' . date('Ymd-His') . '.pdf"');
    header('Content-Length: ' . strlen($binary));
    header('Cache-Control: private, max-age=0, must-revalidate');
    echo $binary;
    exit;
}
