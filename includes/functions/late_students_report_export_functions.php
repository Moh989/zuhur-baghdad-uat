<?php
declare(strict_types=1);

require_once BASE_PATH . '/includes/functions/account_ledger_export_functions.php';

function late_students_report_schedule_bounds(
    array $academicYear,
    ?string $firstInstallmentDueDate = null,
    ?string $lastInstallmentDueDate = null
): array {
    $yearStart = (string) ($academicYear['start_date'] ?? '');
    $yearEnd = (string) ($academicYear['end_date'] ?? '');
    $validDate = static fn(?string $date): bool => is_string($date)
        && preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) === 1;

    $scheduleStart = $yearStart;
    if ($validDate($firstInstallmentDueDate) && ($scheduleStart === '' || $firstInstallmentDueDate < $scheduleStart)) {
        $scheduleStart = $firstInstallmentDueDate;
    }

    $scheduleEnd = $yearEnd;
    if ($validDate($lastInstallmentDueDate) && ($scheduleEnd === '' || $lastInstallmentDueDate > $scheduleEnd)) {
        $scheduleEnd = $lastInstallmentDueDate;
    }

    return [
        'year_start' => $yearStart,
        'year_end' => $yearEnd,
        'schedule_start' => $scheduleStart,
        'schedule_end' => $scheduleEnd,
    ];
}

function late_students_report_default_month(
    array $academicYear,
    string $today,
    ?string $firstInstallmentDueDate = null,
    ?string $lastInstallmentDueDate = null
): string {
    $bounds = late_students_report_schedule_bounds(
        $academicYear,
        $firstInstallmentDueDate,
        $lastInstallmentDueDate
    );
    $targetDate = $today;
    if ($bounds['schedule_start'] !== '' && $targetDate < $bounds['schedule_start']) {
        $targetDate = $bounds['schedule_start'];
    }
    if ($bounds['schedule_end'] !== '' && $targetDate > $bounds['schedule_end']) {
        $targetDate = $bounds['schedule_end'];
    }

    return preg_match('/^\d{4}-\d{2}-\d{2}$/', $targetDate) === 1
        ? substr($targetDate, 0, 7)
        : date('Y-m');
}

function late_students_report_period(
    array $academicYear,
    string $reportScope,
    string $month,
    string $today,
    ?string $firstInstallmentDueDate = null,
    ?string $lastInstallmentDueDate = null
): array {
    $bounds = late_students_report_schedule_bounds(
        $academicYear,
        $firstInstallmentDueDate,
        $lastInstallmentDueDate
    );
    $monthStart = preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $month) === 1
        ? $month . '-01'
        : substr($today, 0, 7) . '-01';
    $monthEnd = date('Y-m-t', strtotime($monthStart));
    $isAnnual = $reportScope === 'year';
    $rangeStart = $isAnnual ? $bounds['year_start'] : $bounds['schedule_start'];
    $monthWithinSchedule = $monthEnd >= $bounds['schedule_start']
        && $monthStart <= $bounds['schedule_end'];
    $requestedEnd = $isAnnual ? $bounds['year_end'] : $monthEnd;
    $periodEnd = min($today, $requestedEnd);

    return array_merge($bounds, [
        'month_start' => $monthStart,
        'month_end' => $monthEnd,
        'month_within_schedule' => $monthWithinSchedule,
        'period_start' => $rangeStart,
        'period_end' => $periodEnd,
        'period_has_started' => $rangeStart !== '' && $periodEnd >= $rangeStart,
    ]);
}

function late_students_report_sheet_xml(PDO $pdo, array $data): string
{
    $rows = $data['rows'] ?? [];
    $summary = $data['summary'] ?? [];
    $headers = ['المدرسة', 'الصف', 'اسم الطالب', 'رقم الهاتف', 'المبلغ المستحق', 'ملاحظات'];

    $lastColumn = account_ledger_export_column(count($headers));
    $sheetRows = [
        '<row r="1" ht="34" customHeight="1">' . account_ledger_export_cell('A1', school_system_name($pdo), 1) . '</row>',
        '<row r="2" ht="27" customHeight="1">' . account_ledger_export_cell('A2', 'كشف الطلبة المتأخرين بالدفع', 2) . '</row>',
        '<row r="3" ht="25" customHeight="1">'
            . account_ledger_export_cell('A3', 'السنة الدراسية: ' . ($data['year_label'] ?? '-'), 3)
            . account_ledger_export_cell('C3', 'نطاق الكشف: ' . ($data['period_label'] ?? '-'), 3)
            . account_ledger_export_cell('E3', 'المدرسة: ' . ($data['school_label'] ?? '-'), 3)
            . '</row>',
        '<row r="4" ht="8" customHeight="1"/>',
        '<row r="5" ht="23" customHeight="1">'
            . account_ledger_export_cell('A5', 'عدد الطلبة', 11)
            . account_ledger_export_cell('C5', 'إجمالي المبلغ المستحق', 11)
            . account_ledger_export_cell('E5', 'عدد الاستحقاقات المتأخرة', 11)
            . '</row>',
        '<row r="6" ht="27" customHeight="1">'
            . account_ledger_export_cell('A6', (int) ($summary['students'] ?? 0), 13, 'number')
            . account_ledger_export_cell('C6', (float) ($summary['remaining'] ?? 0), 12, 'number')
            . account_ledger_export_cell('E6', (int) ($summary['overdue_installments'] ?? 0), 13, 'number')
            . '</row>',
        '<row r="7" ht="8" customHeight="1"/>',
    ];

    $headerCells = '';
    foreach ($headers as $index => $header) {
        $headerCells .= account_ledger_export_cell(account_ledger_export_column($index + 1) . '8', $header, 5);
    }
    $sheetRows[] = '<row r="8" ht="38" customHeight="1">' . $headerCells . '</row>';

    $excelRow = 9;
    foreach ($rows as $row) {
        $classLabel = student_grade_label($row['class_name'] ?? null, $row['stage_name'] ?? null);
        $values = [
            [$row['school_name'] ?? '-', 'text'],
            [$classLabel, 'text'],
            [$row['full_name'] ?? '-', 'text'],
            [$row['guardian_phone'] ?? '-', 'text'],
            [(float) ($row['remaining_amount'] ?? 0), 'number'],
            [$row['notes_label'] ?? '-', 'text'],
        ];

        $cells = '';
        foreach ($values as $index => [$value, $type]) {
            $column = account_ledger_export_column($index + 1);
            $style = $type === 'number' ? 7 : 6;
            $cells .= account_ledger_export_cell(
                $column . $excelRow,
                $value,
                $style,
                in_array($type, ['number', 'integer'], true) ? 'number' : 'text'
            );
        }
        $sheetRows[] = '<row r="' . $excelRow . '" ht="28" customHeight="1">' . $cells . '</row>';
        $excelRow++;
    }

    $merges = [
        'A1:' . $lastColumn . '1',
        'A2:' . $lastColumn . '2',
        'A3:B3',
        'C3:D3',
        'E3:F3',
        'A5:B5',
        'C5:D5',
        'E5:F5',
        'A6:B6',
        'C6:D6',
        'E6:F6',
    ];
    if (!$rows) {
        $sheetRows[] = '<row r="9" ht="36" customHeight="1">' . account_ledger_export_cell('A9', 'لا توجد حالات متأخرة ضمن الفلاتر المحددة.', 4) . '</row>';
        $merges[] = 'A9:' . $lastColumn . '9';
        $excelRow = 10;
    }

    $lastDataRow = max(8, $excelRow - 1);
    $mergeXml = implode('', array_map(
        static fn(string $range): string => '<mergeCell ref="' . $range . '"/>',
        $merges
    ));

    return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
        . '<worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">'
        . '<sheetPr><pageSetUpPr fitToPage="1"/></sheetPr>'
        . '<sheetViews><sheetView rightToLeft="1" showGridLines="0" workbookViewId="0"><pane ySplit="8" topLeftCell="A9" activePane="bottomLeft" state="frozen"/></sheetView></sheetViews>'
        . '<sheetFormatPr defaultRowHeight="20"/>'
        . '<cols>'
        . '<col min="1" max="2" width="24" customWidth="1"/>'
        . '<col min="3" max="3" width="34" customWidth="1"/>'
        . '<col min="4" max="4" width="19" customWidth="1"/>'
        . '<col min="5" max="5" width="22" customWidth="1"/>'
        . '<col min="6" max="6" width="58" customWidth="1"/>'
        . '</cols>'
        . '<sheetData>' . implode('', $sheetRows) . '</sheetData>'
        . ($rows ? '<autoFilter ref="A8:' . $lastColumn . $lastDataRow . '"/>' : '')
        . '<mergeCells count="' . count($merges) . '">' . $mergeXml . '</mergeCells>'
        . '<pageMargins left="0.2" right="0.2" top="0.35" bottom="0.35" header="0.15" footer="0.15"/>'
        . '<pageSetup paperSize="9" orientation="landscape" fitToWidth="1" fitToHeight="0"/>'
        . '</worksheet>';
}

function late_students_report_create_xlsx(PDO $pdo, array $data): string
{
    if (!class_exists(ZipArchive::class)) {
        throw new RuntimeException('امتداد ZipArchive المطلوب لإنشاء Excel غير مفعّل على الاستضافة.');
    }

    $tempFile = tempnam(sys_get_temp_dir(), 'late-students-');
    if ($tempFile === false) {
        throw new RuntimeException('تعذر إنشاء ملف Excel المؤقت.');
    }

    $zip = new ZipArchive();
    if ($zip->open($tempFile, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
        @unlink($tempFile);
        throw new RuntimeException('تعذر إنشاء ملف Excel.');
    }

    $zip->addFromString('[Content_Types].xml', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types"><Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/><Default Extension="xml" ContentType="application/xml"/><Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/><Override PartName="/xl/styles.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.styles+xml"/><Override PartName="/xl/worksheets/sheet1.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/><Override PartName="/docProps/core.xml" ContentType="application/vnd.openxmlformats-package.core-properties+xml"/><Override PartName="/docProps/app.xml" ContentType="application/vnd.openxmlformats-officedocument.extended-properties+xml"/></Types>');
    $zip->addFromString('_rels/.rels', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"><Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="xl/workbook.xml"/><Relationship Id="rId2" Type="http://schemas.openxmlformats.org/package/2006/relationships/metadata/core-properties" Target="docProps/core.xml"/><Relationship Id="rId3" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/extended-properties" Target="docProps/app.xml"/></Relationships>');
    $zip->addFromString('xl/workbook.xml', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships"><workbookPr/><bookViews><workbookView activeTab="0"/></bookViews><sheets><sheet name="الطلبة المتأخرون" sheetId="1" r:id="rId1"/></sheets><calcPr calcId="191029" fullCalcOnLoad="1"/></workbook>');
    $zip->addFromString('xl/_rels/workbook.xml.rels', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"><Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/sheet1.xml"/><Relationship Id="rId2" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/styles" Target="styles.xml"/></Relationships>');
    $zip->addFromString('xl/styles.xml', account_ledger_export_styles_xml());
    $zip->addFromString('xl/worksheets/sheet1.xml', late_students_report_sheet_xml($pdo, $data));
    $zip->addFromString('docProps/core.xml', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><cp:coreProperties xmlns:cp="http://schemas.openxmlformats.org/package/2006/metadata/core-properties" xmlns:dc="http://purl.org/dc/elements/1.1/" xmlns:dcterms="http://purl.org/dc/terms/" xmlns:xsi="http://www.w3.org/2001/XMLSchema-instance"><dc:title>كشف الطلبة المتأخرين بالدفع</dc:title><dc:creator>' . account_ledger_export_xml(school_system_name($pdo)) . '</dc:creator><dcterms:created xsi:type="dcterms:W3CDTF">' . gmdate('Y-m-d\TH:i:s\Z') . '</dcterms:created></cp:coreProperties>');
    $zip->addFromString('docProps/app.xml', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><Properties xmlns="http://schemas.openxmlformats.org/officeDocument/2006/extended-properties"><Application>' . account_ledger_export_xml(school_system_name($pdo)) . '</Application></Properties>');
    if (!$zip->close()) {
        @unlink($tempFile);
        throw new RuntimeException('تعذر إكمال ملف Excel.');
    }

    return $tempFile;
}

function late_students_report_export_xlsx(PDO $pdo, array $data): never
{
    $tempFile = late_students_report_create_xlsx($pdo, $data);
    $filename = 'late-students-' . date('Ymd-His') . '.xlsx';
    while (ob_get_level() > 0) {
        ob_end_clean();
    }
    header('Content-Type: application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
    header('Content-Disposition: attachment; filename="' . $filename . '"');
    header('Content-Length: ' . filesize($tempFile));
    header('Cache-Control: private, max-age=0, must-revalidate');
    header('X-Content-Type-Options: nosniff');
    readfile($tempFile);
    @unlink($tempFile);
    exit;
}

function late_students_report_pdf_html(PDO $pdo, array $data): string
{
    $bodyRows = '';
    foreach (($data['rows'] ?? []) as $row) {
        $bodyRows .= '<tr><td>' . e($row['school_name'] ?? '-') . '</td>'
            . '<td>' . e(student_grade_label($row['class_name'] ?? null, $row['stage_name'] ?? null)) . '</td>'
            . '<td>' . e($row['full_name'] ?? '-') . '</td>'
            . '<td>' . e($row['guardian_phone'] ?? '-') . '</td>'
            . '<td>' . money_iqd($row['remaining_amount'] ?? 0) . '</td>'
            . '<td>' . e($row['notes_label'] ?? '-') . '</td></tr>';
    }
    if ($bodyRows === '') {
        $bodyRows = '<tr><td colspan="6">لا توجد أقساط متأخرة ضمن الفلاتر المحددة.</td></tr>';
    }

    $logo = !empty($data['omit_logo']) ? '' : print_logo_data_uri($pdo);
    $logoCell = $logo !== ''
        ? '<img src="' . e($logo) . '" width="58" height="58" style="display:block;width:58px;height:58px;max-width:58px;max-height:58px;object-fit:contain" alt="شعار المدرسة">'
        : '';
    $summary = $data['summary'] ?? [];

    return '<!doctype html><html lang="ar" dir="rtl"><head><meta charset="utf-8"><title>كشف الطلبة المتأخرين بالدفع</title></head><body>'
        . '<main class="print-page report-print-page"><article class="print-document report-print-document invoice-document">'
        . '<header class="print-header"><table class="print-brand-row"><tbody><tr>'
        . '<td class="print-brand-logo" width="64">' . $logoCell . '</td>'
        . '<td class="print-brand-title"><h1>' . e(school_system_name($pdo)) . '</h1><p>كشف الطلبة المتأخرين بالدفع</p><div class="print-school-address">' . e(school_print_address($pdo)) . '</div></td>'
        . '<td class="print-brand-qr"><strong style="display:block;padding:3mm 1mm;border:.7pt solid #118C44;border-top:1.5mm solid #FCDB06;color:#0D6933">' . e($data['year_label'] ?? '-') . '</strong></td>'
        . '</tr></tbody></table>'
        . '<table class="print-meta-box"><tbody><tr><td><span>نطاق الكشف</span><strong>' . e($data['period_label'] ?? '-') . '</strong></td><td><span>المدرسة</span><strong>' . e($data['school_label'] ?? '-') . '</strong></td><td><span>تاريخ الإصدار</span><strong>' . e(short_datetime(date('Y-m-d H:i:s'))) . '</strong></td></tr></tbody></table></header>'
        . '<table class="print-mini-totals"><tbody><tr><td><span>عدد الطلبة</span><strong>' . e((string) ($summary['students'] ?? 0)) . '</strong></td><td><span>إجمالي المبلغ المستحق</span><strong>' . money_iqd($summary['remaining'] ?? 0) . '</strong></td><td><span>عدد الاستحقاقات</span><strong>' . e((string) ($summary['overdue_installments'] ?? 0)) . '</strong></td></tr></tbody></table>'
        . '<h2 class="print-section-title">تفاصيل الطلبة المتأخرين</h2>'
        . '<table class="print-table report-print-table"><thead><tr><th>المدرسة</th><th>الصف</th><th>اسم الطالب</th><th>رقم الهاتف</th><th>المبلغ المستحق</th><th>ملاحظات</th></tr></thead><tbody>' . $bodyRows . '</tbody></table>'
        . '<table class="signature-grid"><tbody><tr><td class="signature-box">المحاسب</td><td class="signature-box">مدير الحسابات</td><td class="signature-box">ختم المدرسة</td></tr></tbody></table>'
        . '</article></main></body></html>';
}

function late_students_report_export_pdf(PDO $pdo, array $data): never
{
    $GLOBALS['zuhur_pdf_format'] = 'a4-landscape';
    $GLOBALS['zuhur_pdf_hide_watermark'] = true;
    try {
        $pdf = pdf_output_binary(late_students_report_pdf_html($pdo, $data));
    } catch (Throwable $firstException) {
        // Some shared hosts cannot decode an uploaded logo format or register
        // the custom OTF font in mPDF. Retry with the same data and a neutral
        // PDF renderer before failing the whole report.
        $GLOBALS['zuhur_pdf_disable_custom_font'] = true;
        $fallbackData = $data;
        $fallbackData['omit_logo'] = true;
        try {
            $pdf = pdf_output_binary(late_students_report_pdf_html($pdo, $fallbackData));
        } catch (Throwable $fallbackException) {
            throw new RuntimeException(
                'تعذر إنشاء PDF كشف الطلبة المتأخرين بعد محاولة الاسترداد.',
                0,
                $fallbackException
            );
        } finally {
            unset($GLOBALS['zuhur_pdf_disable_custom_font']);
        }
    }
    $filename = 'late-students-' . date('Ymd-His') . '.pdf';
    while (ob_get_level() > 0) {
        ob_end_clean();
    }
    header('Content-Type: application/pdf');
    header('Content-Length: ' . strlen($pdf));
    header('Content-Disposition: attachment; filename="' . $filename . '"');
    header('Cache-Control: private, max-age=0, must-revalidate');
    echo $pdf;
    exit;
}
