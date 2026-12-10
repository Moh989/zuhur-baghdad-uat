<?php
declare(strict_types=1);

require_once BASE_PATH . '/includes/functions/account_ledger_export_functions.php';

function student_account_statement_sheet_xml(PDO $pdo, array $data): string
{
    $student = $data['student'];
    $summary = $data['summary'];
    $installments = $data['installments'];
    $payments = $data['payments'];
    $sheetRows = [];
    $merges = [
        'A1:H1', 'A2:H2', 'A3:H3',
        'B4:D4', 'F4:H4', 'B5:D5', 'F5:H5', 'B6:D6', 'F6:H6',
        'A8:B8', 'C8:D8', 'E8:F8', 'G8:H8',
        'A9:B9', 'C9:D9', 'E9:F9', 'G9:H9',
        'A11:H11',
    ];

    $sheetRows[] = '<row r="1" ht="34" customHeight="1">'
        . account_ledger_export_cell('A1', school_system_name($pdo), 1)
        . '</row>';
    $sheetRows[] = '<row r="2" ht="28" customHeight="1">'
        . account_ledger_export_cell('A2', 'تقرير كشف حساب الطالب', 2)
        . '</row>';
    $sheetRows[] = '<row r="3" ht="22" customHeight="1">'
        . account_ledger_export_cell('A3', school_print_address($pdo), 4)
        . '</row>';
    $sheetRows[] = '<row r="4" ht="25" customHeight="1">'
        . account_ledger_export_cell('A4', 'اسم الطالب', 3)
        . account_ledger_export_cell('B4', $student['full_name'] ?? '-', 4)
        . account_ledger_export_cell('E4', 'الرقم التعريفي', 3)
        . account_ledger_export_cell('F4', $student['student_code'] ?? '-', 4)
        . '</row>';
    $sheetRows[] = '<row r="5" ht="25" customHeight="1">'
        . account_ledger_export_cell('A5', 'المدرسة / الصف', 3)
        . account_ledger_export_cell('B5', ($student['school_name'] ?? '-') . ' / ' . ($student['class_name'] ?? '-'), 4)
        . account_ledger_export_cell('E5', 'السنة الدراسية', 3)
        . account_ledger_export_cell('F5', $data['year_label'] ?? 'كل السنوات', 4)
        . '</row>';
    $sheetRows[] = '<row r="6" ht="25" customHeight="1">'
        . account_ledger_export_cell('A6', 'الفترة', 3)
        . account_ledger_export_cell('B6', $data['period_label'] ?? 'كل الفترة', 4)
        . account_ledger_export_cell('E6', 'تاريخ الإصدار', 3)
        . account_ledger_export_cell('F6', date('Y/m/d H:i'), 4)
        . '</row>';
    $sheetRows[] = '<row r="7" ht="8" customHeight="1"/>';

    $sheetRows[] = '<row r="8" ht="23" customHeight="1">'
        . account_ledger_export_cell('A8', 'إجمالي القسط', 11)
        . account_ledger_export_cell('C8', 'إجمالي المدفوع', 11)
        . account_ledger_export_cell('E8', 'المتبقي بذمة الطالب', 11)
        . account_ledger_export_cell('G8', 'الخصومات والإعفاءات', 11)
        . '</row>';
    $sheetRows[] = '<row r="9" ht="28" customHeight="1">'
        . account_ledger_export_cell('A9', (float) ($summary['total_fee'] ?? 0), 12, 'number')
        . account_ledger_export_cell('C9', (float) ($summary['paid'] ?? 0), 12, 'number')
        . account_ledger_export_cell('E9', (float) ($summary['remaining'] ?? 0), 12, 'number')
        . account_ledger_export_cell('G9', (float) ($data['discounts'] ?? 0) + (float) ($data['exemptions'] ?? 0), 12, 'number')
        . '</row>';
    $sheetRows[] = '<row r="10" ht="9" customHeight="1"/>';

    $sheetRows[] = '<row r="11" ht="25" customHeight="1">'
        . account_ledger_export_cell('A11', 'الأقساط والمتبقي', 1)
        . '</row>';
    $installmentHeaders = ['رقم القسط', 'الوصف', 'المبلغ الكامل', 'المدفوع', 'المتبقي', 'الحالة', 'تاريخ الاستحقاق', 'آخر دفعة'];
    $installmentHeaderCells = '';
    foreach ($installmentHeaders as $index => $header) {
        $installmentHeaderCells .= account_ledger_export_cell(account_ledger_export_column($index + 1) . '12', $header, 5);
    }
    $sheetRows[] = '<row r="12" ht="29" customHeight="1">' . $installmentHeaderCells . '</row>';

    $excelRow = 13;
    foreach ($installments as $installment) {
        $sheetRows[] = '<row r="' . $excelRow . '" ht="25" customHeight="1">'
            . account_ledger_export_cell('A' . $excelRow, $installment['installment_code'] ?? '-', 6)
            . account_ledger_export_cell('B' . $excelRow, $installment['title'] ?? '-', 6)
            . account_ledger_export_cell('C' . $excelRow, (float) ($installment['total_amount'] ?? 0), 7, 'number')
            . account_ledger_export_cell('D' . $excelRow, (float) ($installment['paid_amount'] ?? 0), 7, 'number')
            . account_ledger_export_cell('E' . $excelRow, (float) ($installment['remaining_amount'] ?? 0), 7, 'number')
            . account_ledger_export_cell('F' . $excelRow, installment_table_status_label((string) ($installment['status'] ?? '')), 13)
            . account_ledger_export_cell('G' . $excelRow, short_date($installment['due_date'] ?? null), 13)
            . account_ledger_export_cell('H' . $excelRow, short_date($installment['last_payment_date'] ?? null), 13)
            . '</row>';
        $excelRow++;
    }
    if (!$installments) {
        $merges[] = 'A13:H13';
        $sheetRows[] = '<row r="13" ht="31" customHeight="1">'
            . account_ledger_export_cell('A13', 'لا توجد أقساط ضمن الفلاتر المحددة.', 4)
            . '</row>';
        $excelRow = 14;
    }

    $installmentTotalRow = $excelRow;
    $merges[] = 'A' . $installmentTotalRow . ':B' . $installmentTotalRow;
    $sheetRows[] = '<row r="' . $installmentTotalRow . '" ht="26" customHeight="1">'
        . account_ledger_export_cell('A' . $installmentTotalRow, 'إجمالي الأقساط', 9)
        . account_ledger_export_cell('C' . $installmentTotalRow, (float) ($summary['total_fee'] ?? 0), 10, 'number')
        . account_ledger_export_cell('D' . $installmentTotalRow, (float) ($summary['paid'] ?? 0), 10, 'number')
        . account_ledger_export_cell('E' . $installmentTotalRow, (float) ($summary['remaining'] ?? 0), 10, 'number')
        . account_ledger_export_cell('F' . $installmentTotalRow, count($installments) . ' قسط', 9)
        . '</row>';
    $excelRow++;
    $sheetRows[] = '<row r="' . $excelRow . '" ht="9" customHeight="1"/>';
    $excelRow++;

    $paymentsTitleRow = $excelRow;
    $merges[] = 'A' . $paymentsTitleRow . ':H' . $paymentsTitleRow;
    $sheetRows[] = '<row r="' . $paymentsTitleRow . '" ht="25" customHeight="1">'
        . account_ledger_export_cell('A' . $paymentsTitleRow, 'سجل مدفوعات الطالب', 1)
        . '</row>';
    $excelRow++;
    $paymentsHeaderRow = $excelRow;
    $paymentHeaders = ['رقم المدفوعة', 'رقم الوصل', 'الأقساط المسددة', 'طريقة الدفع', 'المبلغ', 'تاريخ ووقت الدفع', 'الموظف', 'الحالة'];
    $paymentHeaderCells = '';
    foreach ($paymentHeaders as $index => $header) {
        $paymentHeaderCells .= account_ledger_export_cell(account_ledger_export_column($index + 1) . $paymentsHeaderRow, $header, 5);
    }
    $sheetRows[] = '<row r="' . $paymentsHeaderRow . '" ht="29" customHeight="1">' . $paymentHeaderCells . '</row>';
    $excelRow++;
    $firstPaymentDataRow = $excelRow;
    $completedPaymentsTotal = 0.0;
    foreach ($payments as $payment) {
        if (($payment['payment_status'] ?? '') === 'completed') {
            $completedPaymentsTotal += (float) ($payment['total_amount'] ?? 0);
        }
        $paymentDate = ($payment['payment_date'] ?? '') . ' ' . date('H:i:s', strtotime((string) ($payment['created_at'] ?? 'now')));
        $sheetRows[] = '<row r="' . $excelRow . '" ht="25" customHeight="1">'
            . account_ledger_export_cell('A' . $excelRow, $payment['payment_code'] ?? '-', 6)
            . account_ledger_export_cell('B' . $excelRow, $payment['receipt_number'] ?? '-', 6)
            . account_ledger_export_cell('C' . $excelRow, $payment['installment_codes'] ?? '-', 6)
            . account_ledger_export_cell('D' . $excelRow, payment_method_label((string) ($payment['payment_method'] ?? '')), 13)
            . account_ledger_export_cell('E' . $excelRow, (float) ($payment['total_amount'] ?? 0), 7, 'number')
            . account_ledger_export_cell('F' . $excelRow, account_ledger_export_excel_date($paymentDate), 8, 'date')
            . account_ledger_export_cell('G' . $excelRow, $payment['receiver'] ?? '-', 6)
            . account_ledger_export_cell('H' . $excelRow, payment_status_label((string) ($payment['payment_status'] ?? '')), 13)
            . '</row>';
        $excelRow++;
    }
    if (!$payments) {
        $merges[] = 'A' . $excelRow . ':H' . $excelRow;
        $sheetRows[] = '<row r="' . $excelRow . '" ht="31" customHeight="1">'
            . account_ledger_export_cell('A' . $excelRow, 'لا توجد دفعات ضمن الفلاتر المحددة.', 4)
            . '</row>';
        $excelRow++;
    }
    $lastPaymentDataRow = max($firstPaymentDataRow, $excelRow - 1);

    $merges[] = 'A' . $excelRow . ':D' . $excelRow;
    $sheetRows[] = '<row r="' . $excelRow . '" ht="27" customHeight="1">'
        . account_ledger_export_cell('A' . $excelRow, 'إجمالي المدفوعات المكتملة ضمن الكشف', 9)
        . account_ledger_export_cell('E' . $excelRow, $completedPaymentsTotal, 10, 'number')
        . account_ledger_export_cell('F' . $excelRow, count($payments) . ' حركة', 9)
        . '</row>';

    $mergeXml = implode('', array_map(
        static fn(string $range): string => '<mergeCell ref="' . $range . '"/>',
        $merges
    ));
    $paymentFilter = $payments
        ? '<autoFilter ref="A' . $paymentsHeaderRow . ':H' . $lastPaymentDataRow . '"/>'
        : '';
    $lastRow = $excelRow;

    return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
        . '<worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships">'
        . '<sheetPr><pageSetUpPr fitToPage="1"/></sheetPr>'
        . '<dimension ref="A1:H' . $lastRow . '"/>'
        . '<sheetViews><sheetView rightToLeft="1" showGridLines="0" workbookViewId="0"><pane ySplit="12" topLeftCell="A13" activePane="bottomLeft" state="frozen"/></sheetView></sheetViews>'
        . '<sheetFormatPr defaultRowHeight="20"/>'
        . '<cols><col min="1" max="1" width="20" customWidth="1"/><col min="2" max="2" width="24" customWidth="1"/><col min="3" max="3" width="27" customWidth="1"/><col min="4" max="5" width="17" customWidth="1"/><col min="6" max="6" width="21" customWidth="1"/><col min="7" max="8" width="20" customWidth="1"/></cols>'
        . '<sheetData>' . implode('', $sheetRows) . '</sheetData>'
        . $paymentFilter
        . '<mergeCells count="' . count($merges) . '">' . $mergeXml . '</mergeCells>'
        . '<pageMargins left="0.25" right="0.25" top="0.45" bottom="0.45" header="0.2" footer="0.2"/>'
        . '<pageSetup paperSize="9" orientation="landscape" fitToWidth="1" fitToHeight="0"/>'
        . '</worksheet>';
}

function student_account_statement_create_xlsx_file(PDO $pdo, array $data): string
{
    if (!class_exists(ZipArchive::class)) {
        throw new RuntimeException('امتداد ZipArchive المطلوب لإنشاء ملف Excel غير مفعّل.');
    }
    $tempFile = tempnam(sys_get_temp_dir(), 'student-statement-');
    if ($tempFile === false) {
        throw new RuntimeException('تعذر إنشاء الملف المؤقت لكشف الحساب.');
    }
    $zip = new ZipArchive();
    if ($zip->open($tempFile, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
        @unlink($tempFile);
        throw new RuntimeException('تعذر إنشاء ملف كشف الحساب Excel.');
    }

    $zip->addFromString('[Content_Types].xml', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types"><Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/><Default Extension="xml" ContentType="application/xml"/><Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/><Override PartName="/xl/styles.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.styles+xml"/><Override PartName="/xl/worksheets/sheet1.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/><Override PartName="/docProps/core.xml" ContentType="application/vnd.openxmlformats-package.core-properties+xml"/><Override PartName="/docProps/app.xml" ContentType="application/vnd.openxmlformats-officedocument.extended-properties+xml"/></Types>');
    $zip->addFromString('_rels/.rels', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"><Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="xl/workbook.xml"/><Relationship Id="rId2" Type="http://schemas.openxmlformats.org/package/2006/relationships/metadata/core-properties" Target="docProps/core.xml"/><Relationship Id="rId3" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/extended-properties" Target="docProps/app.xml"/></Relationships>');
    $zip->addFromString('xl/workbook.xml', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships"><workbookPr/><bookViews><workbookView activeTab="0"/></bookViews><sheets><sheet name="كشف حساب الطالب" sheetId="1" r:id="rId1"/></sheets><calcPr calcId="191029" fullCalcOnLoad="1"/></workbook>');
    $zip->addFromString('xl/_rels/workbook.xml.rels', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"><Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/sheet1.xml"/><Relationship Id="rId2" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/styles" Target="styles.xml"/></Relationships>');
    $zip->addFromString('xl/styles.xml', account_ledger_export_styles_xml());
    $zip->addFromString('xl/worksheets/sheet1.xml', student_account_statement_sheet_xml($pdo, $data));
    $zip->addFromString('docProps/core.xml', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><cp:coreProperties xmlns:cp="http://schemas.openxmlformats.org/package/2006/metadata/core-properties" xmlns:dc="http://purl.org/dc/elements/1.1/" xmlns:dcterms="http://purl.org/dc/terms/" xmlns:xsi="http://www.w3.org/2001/XMLSchema-instance"><dc:title>تقرير كشف حساب الطالب</dc:title><dc:creator>' . account_ledger_export_xml(school_system_name($pdo)) . '</dc:creator><dcterms:created xsi:type="dcterms:W3CDTF">' . gmdate('Y-m-d\TH:i:s\Z') . '</dcterms:created></cp:coreProperties>');
    $zip->addFromString('docProps/app.xml', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><Properties xmlns="http://schemas.openxmlformats.org/officeDocument/2006/extended-properties"><Application>مدارس زهور بغداد</Application></Properties>');
    if (!$zip->close()) {
        @unlink($tempFile);
        throw new RuntimeException('تعذر إكمال ملف كشف الحساب Excel.');
    }

    return $tempFile;
}

function student_account_statement_export_xlsx(PDO $pdo, array $data): never
{
    $tempFile = student_account_statement_create_xlsx_file($pdo, $data);
    $studentCode = preg_replace('/[^A-Za-z0-9_-]+/', '-', (string) ($data['student']['student_code'] ?? 'student')) ?: 'student';
    $filename = 'student-account-statement-' . $studentCode . '-' . date('Ymd-His') . '.xlsx';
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
