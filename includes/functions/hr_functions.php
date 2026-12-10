<?php
declare(strict_types=1);

require_once BASE_PATH . '/includes/functions/account_ledger_export_functions.php';

function hr_ensure_schema(PDO $pdo): void
{
    if (!database_table_exists($pdo, 'employees')) {
        $pdo->exec(
            "CREATE TABLE IF NOT EXISTS employees (
                id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                employee_code VARCHAR(40) NOT NULL UNIQUE,
                biometric_code VARCHAR(80) NULL,
                employee_type ENUM('teaching','driver') NOT NULL,
                school_id BIGINT UNSIGNED NULL,
                full_name VARCHAR(180) NOT NULL,
                address VARCHAR(255) NOT NULL,
                national_id VARCHAR(80) NOT NULL UNIQUE,
                bank_account_number VARCHAR(100) NOT NULL,
                job_title VARCHAR(140) NOT NULL,
                phone VARCHAR(30) NULL,
                hire_date DATE NULL,
                monthly_salary DECIMAL(14,2) NOT NULL DEFAULT 0,
                first_shift_start TIME NULL,
                first_shift_end TIME NULL,
                second_shift_start TIME NULL,
                second_shift_end TIME NULL,
                status ENUM('active','inactive') NOT NULL DEFAULT 'active',
                notes TEXT NULL,
                created_by BIGINT UNSIGNED NULL,
                created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
                updated_at TIMESTAMP NULL DEFAULT NULL ON UPDATE CURRENT_TIMESTAMP,
                deleted_at TIMESTAMP NULL DEFAULT NULL,
                CONSTRAINT fk_employees_school FOREIGN KEY (school_id) REFERENCES schools(id) ON DELETE SET NULL,
                CONSTRAINT fk_employees_creator FOREIGN KEY (created_by) REFERENCES users(id) ON DELETE SET NULL,
                INDEX idx_employees_type_status (employee_type, status),
                INDEX idx_employees_school (school_id),
                INDEX idx_employees_name (full_name),
                UNIQUE KEY uq_employees_biometric_code (biometric_code)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
        );
    }
    if (!database_column_exists($pdo, 'employees', 'biometric_code')) {
        $pdo->exec('ALTER TABLE employees ADD COLUMN biometric_code VARCHAR(80) NULL AFTER employee_code');
    }
    if (!database_index_exists($pdo, 'employees', 'uq_employees_biometric_code')) {
        $pdo->exec('ALTER TABLE employees ADD UNIQUE INDEX uq_employees_biometric_code (biometric_code)');
    }

    if (!database_table_exists($pdo, 'payroll_runs')) {
        $pdo->exec(
            "CREATE TABLE IF NOT EXISTS payroll_runs (
                id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                payroll_month DATE NOT NULL,
                standard_days TINYINT UNSIGNED NOT NULL DEFAULT 30,
                employees_count INT UNSIGNED NOT NULL DEFAULT 0,
                total_amount DECIMAL(16,2) NOT NULL DEFAULT 0,
                notes VARCHAR(255) NULL,
                status ENUM('draft','calculated','closed') NOT NULL DEFAULT 'draft',
                generated_by BIGINT UNSIGNED NULL,
                closed_by BIGINT UNSIGNED NULL,
                closed_at DATETIME NULL,
                carried_from_run_id BIGINT UNSIGNED NULL,
                created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
                updated_at TIMESTAMP NULL DEFAULT NULL ON UPDATE CURRENT_TIMESTAMP,
                deleted_at TIMESTAMP NULL DEFAULT NULL,
                CONSTRAINT fk_payroll_runs_user FOREIGN KEY (generated_by) REFERENCES users(id) ON DELETE SET NULL,
                UNIQUE KEY uq_payroll_runs_month (payroll_month),
                INDEX idx_payroll_runs_month (payroll_month),
                INDEX idx_payroll_runs_status (status)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
        );
    }
    if (!database_column_exists($pdo, 'payroll_runs', 'status')) {
        $pdo->exec("ALTER TABLE payroll_runs ADD COLUMN status ENUM('draft','calculated','closed') NOT NULL DEFAULT 'draft' AFTER notes");
    } else {
        $statusType = strtolower((string) fetch_value(
            $pdo,
            'SELECT COLUMN_TYPE FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=? AND COLUMN_NAME=? LIMIT 1',
            ['payroll_runs', 'status'],
            ''
        ));
        if (!str_contains($statusType, 'calculated')) {
            $pdo->exec("ALTER TABLE payroll_runs MODIFY COLUMN status ENUM('draft','calculated','closed') NOT NULL DEFAULT 'draft'");
        }
    }
    if (!database_column_exists($pdo, 'payroll_runs', 'closed_by')) {
        $pdo->exec('ALTER TABLE payroll_runs ADD COLUMN closed_by BIGINT UNSIGNED NULL AFTER generated_by');
    }
    if (!database_column_exists($pdo, 'payroll_runs', 'closed_at')) {
        $pdo->exec('ALTER TABLE payroll_runs ADD COLUMN closed_at DATETIME NULL AFTER closed_by');
    }
    if (!database_column_exists($pdo, 'payroll_runs', 'carried_from_run_id')) {
        $pdo->exec('ALTER TABLE payroll_runs ADD COLUMN carried_from_run_id BIGINT UNSIGNED NULL AFTER closed_at');
    }
    if (!database_index_exists($pdo, 'payroll_runs', 'idx_payroll_runs_status')) {
        $pdo->exec('ALTER TABLE payroll_runs ADD INDEX idx_payroll_runs_status (status)');
    }

    if (!database_table_exists($pdo, 'payroll_items')) {
        $pdo->exec(
            "CREATE TABLE IF NOT EXISTS payroll_items (
                id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                payroll_run_id BIGINT UNSIGNED NOT NULL,
                employee_id BIGINT UNSIGNED NOT NULL,
                employee_code VARCHAR(40) NOT NULL,
                employee_name VARCHAR(180) NOT NULL,
                employee_type ENUM('teaching','driver') NOT NULL,
                address VARCHAR(255) NOT NULL,
                national_id VARCHAR(80) NOT NULL,
                bank_account_number VARCHAR(100) NOT NULL,
                job_title VARCHAR(140) NOT NULL,
                school_name VARCHAR(180) NULL,
                monthly_salary DECIMAL(14,2) NOT NULL DEFAULT 0,
                attendance_days DECIMAL(5,2) NOT NULL DEFAULT 0,
                daily_rate DECIMAL(14,4) NOT NULL DEFAULT 0,
                calculated_salary DECIMAL(14,2) NOT NULL DEFAULT 0,
                created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
                updated_at TIMESTAMP NULL DEFAULT NULL ON UPDATE CURRENT_TIMESTAMP,
                deleted_at TIMESTAMP NULL DEFAULT NULL,
                CONSTRAINT fk_payroll_items_run FOREIGN KEY (payroll_run_id) REFERENCES payroll_runs(id) ON DELETE CASCADE,
                CONSTRAINT fk_payroll_items_employee FOREIGN KEY (employee_id) REFERENCES employees(id),
                UNIQUE KEY uq_payroll_items_run_employee (payroll_run_id, employee_id),
                INDEX idx_payroll_items_employee (employee_id)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
        );
    }
}

function hr_employee_type_label(?string $type): string
{
    return $type === 'driver' ? 'سائق' : 'كادر تدريسي';
}

function hr_calculate_salary(float $monthlySalary, float $attendanceDays, int $standardDays = 30): array
{
    $standardDays = max(1, $standardDays);
    $monthlySalary = max(0, $monthlySalary);
    $attendanceDays = max(0, min((float) $standardDays, $attendanceDays));
    $dailyRate = $monthlySalary / $standardDays;
    return [
        'monthly_salary' => round($monthlySalary, 2),
        'attendance_days' => round($attendanceDays, 2),
        'daily_rate' => round($dailyRate, 4),
        'calculated_salary' => round($dailyRate * $attendanceDays, 0),
    ];
}

function hr_calculate_salary_from_absence(float $monthlySalary, float $absenceDays, int $standardDays = 30): array
{
    $standardDays = max(1, $standardDays);
    $absenceDays = max(0, min((float) $standardDays, $absenceDays));
    $calculation = hr_calculate_salary($monthlySalary, $standardDays - $absenceDays, $standardDays);
    $calculation['absence_days'] = round($absenceDays, 2);
    return $calculation;
}

function hr_payroll_month(string $value): string
{
    if (!preg_match('/^\d{4}-\d{2}$/', $value)) {
        throw new RuntimeException('شهر كشف الرواتب غير صحيح.');
    }
    $date = DateTimeImmutable::createFromFormat('!Y-m-d', $value . '-01');
    if (!$date || $date->format('Y-m') !== $value) {
        throw new RuntimeException('شهر كشف الرواتب غير صحيح.');
    }
    return $date->format('Y-m-01');
}

function hr_payroll_run(PDO $pdo, string $month): ?array
{
    return fetch_one($pdo, 'SELECT * FROM payroll_runs WHERE payroll_month = ? AND deleted_at IS NULL LIMIT 1', [$month]);
}

function hr_payroll_items(PDO $pdo, int $runId): array
{
    return fetch_all(
        $pdo,
        'SELECT * FROM payroll_items WHERE payroll_run_id = ? AND deleted_at IS NULL ORDER BY employee_type, employee_name',
        [$runId]
    );
}

function hr_next_payroll_month(string $payrollMonth): string
{
    $date = DateTimeImmutable::createFromFormat('!Y-m-d', $payrollMonth);
    if (!$date) {
        throw new RuntimeException('شهر كشف الرواتب غير صحيح.');
    }
    return $date->modify('first day of next month')->format('Y-m-01');
}

function hr_rollover_payroll(PDO $pdo, array $run, int $userId): array
{
    $runId = (int) ($run['id'] ?? 0);
    if ($runId <= 0 || (string) ($run['status'] ?? 'draft') !== 'calculated') {
        throw new RuntimeException('يجب احتساب وحفظ كشف الشهر قبل ترحيله، ولا يمكن ترحيل شهر مقفل.');
    }
    $items = hr_payroll_items($pdo, $runId);
    if (!$items) {
        throw new RuntimeException('احفظ احتساب الرواتب قبل تنفيذ الترحيل.');
    }
    $nextMonth = hr_next_payroll_month((string) $run['payroll_month']);
    if (hr_payroll_run($pdo, $nextMonth)) {
        throw new RuntimeException('يوجد كشف رواتب للشهر التالي مسبقاً. افتحه من اختيار الشهر.');
    }

    $pdo->beginTransaction();
    try {
        $total = array_sum(array_map(static fn(array $item): float => (float) $item['monthly_salary'], $items));
        $pdo->prepare(
            "INSERT INTO payroll_runs
             (payroll_month,standard_days,employees_count,total_amount,notes,status,generated_by,carried_from_run_id,created_at)
             VALUES (?,30,?,?,?,'draft',?,?,NOW())"
        )->execute([
            $nextMonth,
            count($items),
            $total,
            'تم ترحيل الموظفين والرواتب من شهر ' . date('Y/m', strtotime((string) $run['payroll_month'])),
            $userId,
            $runId,
        ]);
        $nextRunId = (int) $pdo->lastInsertId();
        $insert = $pdo->prepare(
            "INSERT INTO payroll_items
             (payroll_run_id,employee_id,employee_code,employee_name,employee_type,address,national_id,bank_account_number,job_title,school_name,monthly_salary,attendance_days,daily_rate,calculated_salary,created_at)
             VALUES (?,?,?,?,?,?,?,?,?,?,?,30,?,?,NOW())"
        );
        foreach ($items as $item) {
            $monthlySalary = (float) $item['monthly_salary'];
            $calculation = hr_calculate_salary_from_absence($monthlySalary, 0, 30);
            $insert->execute([
                $nextRunId,
                (int) $item['employee_id'],
                $item['employee_code'],
                $item['employee_name'],
                $item['employee_type'],
                $item['address'],
                $item['national_id'],
                $item['bank_account_number'],
                $item['job_title'],
                $item['school_name'],
                $monthlySalary,
                $calculation['daily_rate'],
                $calculation['calculated_salary'],
            ]);
        }
        $pdo->prepare("UPDATE payroll_runs SET status='closed',closed_by=?,closed_at=NOW(),updated_at=NOW() WHERE id=? AND status='calculated'")
            ->execute([$userId, $runId]);
        log_audit($pdo, 'close_hr_payroll_month', 'payroll_runs', $runId, ['status' => 'calculated'], ['status' => 'closed', 'next_run_id' => $nextRunId]);
        log_audit($pdo, 'rollover_hr_payroll', 'payroll_runs', $nextRunId, null, ['from_run_id' => $runId, 'payroll_month' => $nextMonth, 'employees_count' => count($items), 'accounting_effect' => false]);
        $pdo->commit();
        return ['id' => $nextRunId, 'payroll_month' => $nextMonth, 'employees_count' => count($items)];
    } catch (Throwable $exception) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $exception;
    }
}

function hr_excel_columns(string $type): array
{
    return match ($type) {
        'bank' => [
            ['employee_name', 'اسم الموظف', 'text', 32],
            ['calculated_salary', 'الراتب الشهري', 'money', 20],
            ['bank_account_number', 'رقم الحساب المصرفي', 'text', 28],
        ],
        'accountant' => [
            ['employee_name', 'اسم الموظف', 'text', 30],
            ['address', 'العنوان', 'text', 38],
            ['national_id', 'رقم الهوية الوطنية', 'text', 25],
            ['bank_account_number', 'رقم الحساب المصرفي', 'text', 28],
            ['job_title', 'العنوان الوظيفي', 'text', 25],
        ],
        default => [
            ['employee_code', 'الرقم الوظيفي', 'text', 18],
            ['employee_name', 'اسم الموظف', 'text', 30],
            ['employee_type_label', 'نوع الموظف', 'text', 18],
            ['job_title', 'العنوان الوظيفي', 'text', 24],
            ['school_name', 'المدرسة', 'text', 24],
            ['monthly_salary', 'الراتب الشهري', 'money', 18],
            ['absence_days', 'أيام الغياب', 'number', 14],
            ['attendance_days', 'أيام الدوام الفعلية', 'number', 18],
            ['daily_rate', 'الأجر اليومي', 'money', 18],
            ['calculated_salary', 'الراتب المستحق', 'money', 20],
            ['bank_account_number', 'رقم الحساب المصرفي', 'text', 26],
        ],
    };
}

function hr_excel_sheet_xml(PDO $pdo, array $run, array $items, string $type): string
{
    $columns = hr_excel_columns($type);
    $columnCount = count($columns);
    $lastColumn = account_ledger_export_column($columnCount);
    $title = match ($type) {
        'bank' => 'كشف رواتب البنك',
        'accountant' => 'بيانات الموظفين للمحاسب',
        default => 'كشف احتساب الرواتب',
    };
    $monthLabel = date('Y/m', strtotime((string) $run['payroll_month']));
    $rows = [];
    $rows[] = '<row r="1" ht="34" customHeight="1">' . account_ledger_export_cell('A1', school_system_name($pdo), 1) . '</row>';
    $rows[] = '<row r="2" ht="28" customHeight="1">' . account_ledger_export_cell('A2', $title . ' - ' . $monthLabel, 2) . '</row>';
    $rows[] = '<row r="3">' . account_ledger_export_cell('A3', 'تاريخ الإصدار: ' . date('Y/m/d H:i') . ' | أساس الاحتساب: ' . (int) $run['standard_days'] . ' يوماً', 3) . '</row>';
    $headerCells = '';
    foreach ($columns as $index => $column) {
        $headerCells .= account_ledger_export_cell(account_ledger_export_column($index + 1) . '5', $column[1], 5);
    }
    $rows[] = '<row r="5" ht="27" customHeight="1">' . $headerCells . '</row>';

    $excelRow = 6;
    $salaryColumns = [];
    foreach ($items as $item) {
        $item['employee_type_label'] = hr_employee_type_label((string) $item['employee_type']);
        $item['absence_days'] = max(0, (float) $run['standard_days'] - (float) $item['attendance_days']);
        $cells = '';
        foreach ($columns as $index => $column) {
            [$key, , $dataType] = $column;
            $reference = account_ledger_export_column($index + 1) . $excelRow;
            $isNumeric = in_array($dataType, ['number', 'money'], true);
            $style = $dataType === 'money' ? 7 : 6;
            $cells .= account_ledger_export_cell($reference, $item[$key] ?? '', $style, $isNumeric ? 'number' : 'text');
            if ($dataType === 'money' && in_array($key, ['monthly_salary', 'calculated_salary'], true)) {
                $salaryColumns[$index + 1] = $key;
            }
        }
        $rows[] = '<row r="' . $excelRow . '" ht="23" customHeight="1">' . $cells . '</row>';
        $excelRow++;
    }

    if ($items && $salaryColumns) {
        $cells = account_ledger_export_cell('A' . $excelRow, 'الإجمالي', 9);
        foreach ($salaryColumns as $index => $key) {
            $sum = array_sum(array_map(static fn(array $row): float => (float) ($row[$key] ?? 0), $items));
            $cells .= account_ledger_export_cell(account_ledger_export_column($index) . $excelRow, $sum, 10, 'number');
        }
        $rows[] = '<row r="' . $excelRow . '" ht="26" customHeight="1">' . $cells . '</row>';
    }

    $cols = '';
    foreach ($columns as $index => $column) {
        $number = $index + 1;
        $cols .= '<col min="' . $number . '" max="' . $number . '" width="' . (int) $column[3] . '" customWidth="1"/>';
    }
    $lastDataRow = max(5, $excelRow - 1);
    return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
        . '<worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">'
        . '<sheetPr><pageSetUpPr fitToPage="1"/></sheetPr><sheetViews><sheetView rightToLeft="1" showGridLines="0" workbookViewId="0"><pane ySplit="5" topLeftCell="A6" activePane="bottomLeft" state="frozen"/></sheetView></sheetViews>'
        . '<sheetFormatPr defaultRowHeight="21"/><cols>' . $cols . '</cols><sheetData>' . implode('', $rows) . '</sheetData>'
        . ($items ? '<autoFilter ref="A5:' . $lastColumn . $lastDataRow . '"/>' : '')
        . '<mergeCells count="3"><mergeCell ref="A1:' . $lastColumn . '1"/><mergeCell ref="A2:' . $lastColumn . '2"/><mergeCell ref="A3:' . $lastColumn . '3"/></mergeCells>'
        . '<pageMargins left="0.25" right="0.25" top="0.4" bottom="0.4" header="0.2" footer="0.2"/><pageSetup paperSize="9" orientation="landscape" fitToWidth="1" fitToHeight="0"/>'
        . '</worksheet>';
}

function hr_create_xlsx(PDO $pdo, array $run, array $items, string $type): string
{
    if (!class_exists(ZipArchive::class)) {
        throw new RuntimeException('امتداد ZipArchive المطلوب لإنشاء Excel غير مفعل.');
    }
    $temp = tempnam(sys_get_temp_dir(), 'hr-payroll-');
    if ($temp === false) {
        throw new RuntimeException('تعذر إنشاء ملف Excel المؤقت.');
    }
    $zip = new ZipArchive();
    if ($zip->open($temp, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
        @unlink($temp);
        throw new RuntimeException('تعذر إنشاء ملف Excel.');
    }
    $sheetName = $type === 'bank' ? 'كشف البنك' : ($type === 'accountant' ? 'كشف المحاسب' : 'كشف الرواتب');
    $zip->addFromString('[Content_Types].xml', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types"><Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/><Default Extension="xml" ContentType="application/xml"/><Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/><Override PartName="/xl/styles.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.styles+xml"/><Override PartName="/xl/worksheets/sheet1.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/><Override PartName="/docProps/core.xml" ContentType="application/vnd.openxmlformats-package.core-properties+xml"/><Override PartName="/docProps/app.xml" ContentType="application/vnd.openxmlformats-officedocument.extended-properties+xml"/></Types>');
    $zip->addFromString('_rels/.rels', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"><Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="xl/workbook.xml"/><Relationship Id="rId2" Type="http://schemas.openxmlformats.org/package/2006/relationships/metadata/core-properties" Target="docProps/core.xml"/><Relationship Id="rId3" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/extended-properties" Target="docProps/app.xml"/></Relationships>');
    $zip->addFromString('xl/workbook.xml', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships"><workbookPr/><bookViews><workbookView activeTab="0"/></bookViews><sheets><sheet name="' . account_ledger_export_xml($sheetName) . '" sheetId="1" r:id="rId1"/></sheets><calcPr calcId="191029" fullCalcOnLoad="1"/></workbook>');
    $zip->addFromString('xl/_rels/workbook.xml.rels', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"><Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/sheet1.xml"/><Relationship Id="rId2" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/styles" Target="styles.xml"/></Relationships>');
    $zip->addFromString('xl/styles.xml', account_ledger_export_styles_xml());
    $zip->addFromString('xl/worksheets/sheet1.xml', hr_excel_sheet_xml($pdo, $run, $items, $type));
    $zip->addFromString('docProps/core.xml', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><cp:coreProperties xmlns:cp="http://schemas.openxmlformats.org/package/2006/metadata/core-properties" xmlns:dc="http://purl.org/dc/elements/1.1/" xmlns:dcterms="http://purl.org/dc/terms/" xmlns:xsi="http://www.w3.org/2001/XMLSchema-instance"><dc:title>' . account_ledger_export_xml($sheetName) . '</dc:title><dc:creator>' . account_ledger_export_xml(school_system_name($pdo)) . '</dc:creator><dcterms:created xsi:type="dcterms:W3CDTF">' . gmdate('Y-m-d\TH:i:s\Z') . '</dcterms:created></cp:coreProperties>');
    $zip->addFromString('docProps/app.xml', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><Properties xmlns="http://schemas.openxmlformats.org/officeDocument/2006/extended-properties" xmlns:vt="http://schemas.openxmlformats.org/officeDocument/2006/docPropsVTypes"><Application>مدارس زهور بغداد</Application></Properties>');
    if (!$zip->close()) {
        @unlink($temp);
        throw new RuntimeException('تعذر إكمال ملف Excel.');
    }
    return $temp;
}

function hr_export_xlsx(PDO $pdo, array $run, array $items, string $type): never
{
    $temp = hr_create_xlsx($pdo, $run, $items, $type);
    $prefix = $type === 'bank' ? 'bank-payroll' : ($type === 'accountant' ? 'accountant-employees' : 'payroll-report');
    $filename = $prefix . '-' . date('Y-m', strtotime((string) $run['payroll_month'])) . '.xlsx';
    while (ob_get_level() > 0) {
        ob_end_clean();
    }
    header('Content-Type: application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
    header('Content-Disposition: attachment; filename="' . $filename . '"');
    header('Content-Length: ' . filesize($temp));
    header('Cache-Control: private, max-age=0, must-revalidate');
    header('X-Content-Type-Options: nosniff');
    readfile($temp);
    @unlink($temp);
    exit;
}
