<?php
declare(strict_types=1);

function account_ledger_export_xml(mixed $value): string
{
    return htmlspecialchars((string) $value, ENT_XML1 | ENT_QUOTES, 'UTF-8');
}

function account_ledger_export_column(int $number): string
{
    $column = '';
    while ($number > 0) {
        $number--;
        $column = chr(65 + ($number % 26)) . $column;
        $number = intdiv($number, 26);
    }
    return $column;
}

function account_ledger_export_cell(string $reference, mixed $value, int $style = 0, string $type = 'text'): string
{
    $styleAttribute = $style > 0 ? ' s="' . $style . '"' : '';
    if ($type === 'number' || $type === 'date') {
        return '<c r="' . $reference . '"' . $styleAttribute . ' t="n"><v>' . (float) $value . '</v></c>';
    }

    return '<c r="' . $reference . '"' . $styleAttribute . ' t="inlineStr"><is><t xml:space="preserve">'
        . account_ledger_export_xml($value) . '</t></is></c>';
}

function account_ledger_export_excel_date(?string $date): float
{
    $timestamp = strtotime((string) $date);
    return $timestamp === false ? 0.0 : ($timestamp / 86400) + 25569;
}

function account_ledger_export_styles_xml(): string
{
    return <<<'XML'
<?xml version="1.0" encoding="UTF-8" standalone="yes"?>
<styleSheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">
  <numFmts count="2"><numFmt numFmtId="164" formatCode="#,##0 &quot;د.ع&quot;"/><numFmt numFmtId="165" formatCode="yyyy/mm/dd hh:mm"/></numFmts>
  <fonts count="5">
    <font><sz val="10"/><name val="Arial"/><family val="2"/></font>
    <font><b/><sz val="18"/><name val="Arial"/><color rgb="FFFFFFFF"/></font>
    <font><b/><sz val="12"/><name val="Arial"/><color rgb="FF173C2C"/></font>
    <font><b/><sz val="10"/><name val="Arial"/><color rgb="FFFFFFFF"/></font>
    <font><b/><sz val="10"/><name val="Arial"/><color rgb="FF173C2C"/></font>
  </fonts>
  <fills count="6">
    <fill><patternFill patternType="none"/></fill>
    <fill><patternFill patternType="gray125"/></fill>
    <fill><patternFill patternType="solid"><fgColor rgb="FF118C44"/><bgColor indexed="64"/></patternFill></fill>
    <fill><patternFill patternType="solid"><fgColor rgb="FFFCDB06"/><bgColor indexed="64"/></patternFill></fill>
    <fill><patternFill patternType="solid"><fgColor rgb="FFEAF5EE"/><bgColor indexed="64"/></patternFill></fill>
    <fill><patternFill patternType="solid"><fgColor rgb="FFF7FAF8"/><bgColor indexed="64"/></patternFill></fill>
  </fills>
  <borders count="2">
    <border><left/><right/><top/><bottom/><diagonal/></border>
    <border><left style="thin"><color rgb="FFD0DDD6"/></left><right style="thin"><color rgb="FFD0DDD6"/></right><top style="thin"><color rgb="FFD0DDD6"/></top><bottom style="thin"><color rgb="FFD0DDD6"/></bottom><diagonal/></border>
  </borders>
  <cellStyleXfs count="1"><xf numFmtId="0" fontId="0" fillId="0" borderId="0"/></cellStyleXfs>
  <cellXfs count="14">
    <xf numFmtId="0" fontId="0" fillId="0" borderId="0" xfId="0"><alignment readingOrder="2" vertical="center"/></xf>
    <xf numFmtId="0" fontId="1" fillId="2" borderId="0" xfId="0" applyFont="1" applyFill="1"><alignment horizontal="center" vertical="center" readingOrder="2"/></xf>
    <xf numFmtId="0" fontId="2" fillId="3" borderId="0" xfId="0" applyFont="1" applyFill="1"><alignment horizontal="center" vertical="center" readingOrder="2"/></xf>
    <xf numFmtId="0" fontId="4" fillId="4" borderId="1" xfId="0" applyFont="1" applyFill="1" applyBorder="1"><alignment horizontal="center" vertical="center" readingOrder="2"/></xf>
    <xf numFmtId="0" fontId="0" fillId="5" borderId="1" xfId="0" applyFill="1" applyBorder="1"><alignment horizontal="right" vertical="center" readingOrder="2" wrapText="1"/></xf>
    <xf numFmtId="0" fontId="3" fillId="2" borderId="1" xfId="0" applyFont="1" applyFill="1" applyBorder="1"><alignment horizontal="center" vertical="center" readingOrder="2" wrapText="1"/></xf>
    <xf numFmtId="0" fontId="0" fillId="0" borderId="1" xfId="0" applyBorder="1"><alignment horizontal="right" vertical="center" readingOrder="2" wrapText="1"/></xf>
    <xf numFmtId="164" fontId="0" fillId="0" borderId="1" xfId="0" applyNumberFormat="1" applyBorder="1"><alignment horizontal="center" vertical="center" readingOrder="2"/></xf>
    <xf numFmtId="165" fontId="0" fillId="0" borderId="1" xfId="0" applyNumberFormat="1" applyBorder="1"><alignment horizontal="center" vertical="center" readingOrder="2"/></xf>
    <xf numFmtId="0" fontId="3" fillId="2" borderId="1" xfId="0" applyFont="1" applyFill="1" applyBorder="1"><alignment horizontal="right" vertical="center" readingOrder="2"/></xf>
    <xf numFmtId="164" fontId="3" fillId="2" borderId="1" xfId="0" applyFont="1" applyFill="1" applyBorder="1" applyNumberFormat="1"><alignment horizontal="center" vertical="center" readingOrder="2"/></xf>
    <xf numFmtId="0" fontId="4" fillId="3" borderId="1" xfId="0" applyFont="1" applyFill="1" applyBorder="1"><alignment horizontal="center" vertical="center" readingOrder="2" wrapText="1"/></xf>
    <xf numFmtId="164" fontId="4" fillId="4" borderId="1" xfId="0" applyFont="1" applyFill="1" applyBorder="1" applyNumberFormat="1"><alignment horizontal="center" vertical="center" readingOrder="2"/></xf>
    <xf numFmtId="0" fontId="0" fillId="0" borderId="1" xfId="0" applyBorder="1"><alignment horizontal="center" vertical="center" readingOrder="2"/></xf>
  </cellXfs>
  <cellStyles count="1"><cellStyle name="Normal" xfId="0" builtinId="0"/></cellStyles>
</styleSheet>
XML;
}

function account_ledger_export_sheet_xml(PDO $pdo, array $data): string
{
    $account = $data['account'];
    $rows = $data['rows'];
    $sheetRows = [];
    $merges = ['A1:K1', 'A2:K2', 'B3:D3', 'F3:H3', 'J3:K3', 'A5:B5', 'D5:E5', 'G5:H5', 'J5:K5', 'A6:B6', 'D6:E6', 'G6:H6', 'J6:K6'];

    $sheetRows[] = '<row r="1" ht="31" customHeight="1">' . account_ledger_export_cell('A1', school_system_name($pdo), 1) . '</row>';
    $sheetRows[] = '<row r="2" ht="24" customHeight="1">' . account_ledger_export_cell('A2', 'كشف حساب تفصيلي', 2) . '</row>';
    $sheetRows[] = '<row r="3" ht="25" customHeight="1">'
        . account_ledger_export_cell('A3', 'الحساب', 3)
        . account_ledger_export_cell('B3', $account['code'] . ' - ' . $account['name'], 4)
        . account_ledger_export_cell('E3', 'الفترة', 3)
        . account_ledger_export_cell('F3', $data['period_label'], 4)
        . account_ledger_export_cell('I3', 'تاريخ التصدير', 3)
        . account_ledger_export_cell('J3', date('Y/m/d H:i'), 4)
        . '</row>';
    $sheetRows[] = '<row r="4" ht="8" customHeight="1"/>';
    $sheetRows[] = '<row r="5" ht="22" customHeight="1">'
        . account_ledger_export_cell('A5', 'الرصيد الافتتاحي', 11)
        . account_ledger_export_cell('D5', 'إجمالي المدين', 11)
        . account_ledger_export_cell('G5', 'إجمالي الدائن', 11)
        . account_ledger_export_cell('J5', 'الرصيد الختامي', 11)
        . '</row>';
    $sheetRows[] = '<row r="6" ht="25" customHeight="1">'
        . account_ledger_export_cell('A6', (float) $data['opening']['amount'], 12, 'number')
        . account_ledger_export_cell('C6', $data['opening']['side'], 13)
        . account_ledger_export_cell('D6', (float) $data['period_debit'], 12, 'number')
        . account_ledger_export_cell('G6', (float) $data['period_credit'], 12, 'number')
        . account_ledger_export_cell('J6', (float) $data['closing']['amount'], 12, 'number')
        . account_ledger_export_cell('I6', $data['closing']['side'], 13)
        . '</row>';
    $sheetRows[] = '<row r="7" ht="8" customHeight="1"/>';

    $headers = ['التاريخ والوقت', 'المرجع', 'نوع الحركة', 'الحساب المقابل', 'البيان', 'الطالب / الطرف', 'مدين', 'دائن', 'الرصيد', 'طبيعة الرصيد', 'الموظف'];
    $headerCells = '';
    foreach ($headers as $index => $header) {
        $headerCells .= account_ledger_export_cell(account_ledger_export_column($index + 1) . '8', $header, 5);
    }
    $sheetRows[] = '<row r="8" ht="30" customHeight="1">' . $headerCells . '</row>';

    $excelRow = 9;
    foreach ($rows as $row) {
        $dateValue = account_ledger_export_excel_date(($row['movement_date'] ?? '') . ' ' . date('H:i:s', strtotime((string) ($row['created_at'] ?? 'now'))));
        $sheetRows[] = '<row r="' . $excelRow . '" ht="27" customHeight="1">'
            . account_ledger_export_cell('A' . $excelRow, $dateValue, 8, 'date')
            . account_ledger_export_cell('B' . $excelRow, $row['reference_number'] ?? ($row['reference_type'] . '-' . $row['reference_id']), 6)
            . account_ledger_export_cell('C' . $excelRow, movement_type_label((string) $row['type']), 13)
            . account_ledger_export_cell('D' . $excelRow, $row['counterpart_account'] ?? '-', 6)
            . account_ledger_export_cell('E' . $excelRow, $row['description'] ?? '-', 6)
            . account_ledger_export_cell('F' . $excelRow, $row['party_name'] ?? '-', 6)
            . account_ledger_export_cell('G' . $excelRow, (float) $row['debit'], 7, 'number')
            . account_ledger_export_cell('H' . $excelRow, (float) $row['credit'], 7, 'number')
            . account_ledger_export_cell('I' . $excelRow, (float) $row['balance_details']['amount'], 7, 'number')
            . account_ledger_export_cell('J' . $excelRow, $row['balance_details']['side'], 13)
            . account_ledger_export_cell('K' . $excelRow, $row['creator_name'] ?? '-', 6)
            . '</row>';
        $excelRow++;
    }

    if (!$rows) {
        $merges[] = 'A9:K9';
        $sheetRows[] = '<row r="9" ht="34" customHeight="1">' . account_ledger_export_cell('A9', 'لا توجد حركات ضمن الفترة المحددة.', 4) . '</row>';
        $excelRow = 10;
    }

    $lastDataRow = max(8, $excelRow - 1);
    $sheetRows[] = '<row r="' . $excelRow . '" ht="26" customHeight="1">'
        . account_ledger_export_cell('A' . $excelRow, 'إجمالي حركة الفترة', 9)
        . account_ledger_export_cell('G' . $excelRow, (float) $data['period_debit'], 10, 'number')
        . account_ledger_export_cell('H' . $excelRow, (float) $data['period_credit'], 10, 'number')
        . account_ledger_export_cell('I' . $excelRow, (float) $data['closing']['amount'], 10, 'number')
        . account_ledger_export_cell('J' . $excelRow, $data['closing']['side'], 9)
        . '</row>';
    $merges[] = 'A' . $excelRow . ':F' . $excelRow;

    $mergeXml = implode('', array_map(static fn(string $range): string => '<mergeCell ref="' . $range . '"/>', $merges));
    $autoFilter = $rows ? '<autoFilter ref="A8:K' . $lastDataRow . '"/>' : '';

    return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
        . '<worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships">'
        . '<sheetPr><pageSetUpPr fitToPage="1"/></sheetPr>'
        . '<sheetViews><sheetView rightToLeft="1" showGridLines="0" workbookViewId="0"><pane ySplit="8" topLeftCell="A9" activePane="bottomLeft" state="frozen"/></sheetView></sheetViews>'
        . '<sheetFormatPr defaultRowHeight="20"/>'
        . '<cols><col min="1" max="1" width="18" customWidth="1"/><col min="2" max="2" width="18" customWidth="1"/><col min="3" max="3" width="15" customWidth="1"/><col min="4" max="4" width="29" customWidth="1"/><col min="5" max="5" width="34" customWidth="1"/><col min="6" max="6" width="24" customWidth="1"/><col min="7" max="9" width="16" customWidth="1"/><col min="10" max="10" width="14" customWidth="1"/><col min="11" max="11" width="20" customWidth="1"/></cols>'
        . '<sheetData>' . implode('', $sheetRows) . '</sheetData>'
        . $autoFilter
        . '<mergeCells count="' . count($merges) . '">' . $mergeXml . '</mergeCells>'
        . '<pageMargins left="0.25" right="0.25" top="0.45" bottom="0.45" header="0.2" footer="0.2"/>'
        . '<pageSetup paperSize="9" orientation="landscape" fitToWidth="1" fitToHeight="0"/>'
        . '</worksheet>';
}

function account_ledger_create_xlsx_file(PDO $pdo, array $data): string
{
    if (!class_exists(ZipArchive::class)) {
        throw new RuntimeException('امتداد ZipArchive المطلوب لإنشاء ملف Excel غير مفعّل.');
    }

    $tempFile = tempnam(sys_get_temp_dir(), 'account-ledger-');
    if ($tempFile === false) {
        throw new RuntimeException('تعذر إنشاء الملف المؤقت لتصدير Excel.');
    }

    $zip = new ZipArchive();
    if ($zip->open($tempFile, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
        @unlink($tempFile);
        throw new RuntimeException('تعذر إنشاء ملف Excel.');
    }

    $zip->addFromString('[Content_Types].xml', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types"><Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/><Default Extension="xml" ContentType="application/xml"/><Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/><Override PartName="/xl/styles.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.styles+xml"/><Override PartName="/xl/worksheets/sheet1.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/><Override PartName="/docProps/core.xml" ContentType="application/vnd.openxmlformats-package.core-properties+xml"/><Override PartName="/docProps/app.xml" ContentType="application/vnd.openxmlformats-officedocument.extended-properties+xml"/></Types>');
    $zip->addFromString('_rels/.rels', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"><Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="xl/workbook.xml"/><Relationship Id="rId2" Type="http://schemas.openxmlformats.org/package/2006/relationships/metadata/core-properties" Target="docProps/core.xml"/><Relationship Id="rId3" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/extended-properties" Target="docProps/app.xml"/></Relationships>');
    $zip->addFromString('xl/workbook.xml', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships"><workbookPr/><bookViews><workbookView activeTab="0"/></bookViews><sheets><sheet name="كشف الحساب" sheetId="1" r:id="rId1"/></sheets><calcPr calcId="191029" fullCalcOnLoad="1"/></workbook>');
    $zip->addFromString('xl/_rels/workbook.xml.rels', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"><Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/sheet1.xml"/><Relationship Id="rId2" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/styles" Target="styles.xml"/></Relationships>');
    $zip->addFromString('xl/styles.xml', account_ledger_export_styles_xml());
    $zip->addFromString('xl/worksheets/sheet1.xml', account_ledger_export_sheet_xml($pdo, $data));
    $zip->addFromString('docProps/core.xml', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><cp:coreProperties xmlns:cp="http://schemas.openxmlformats.org/package/2006/metadata/core-properties" xmlns:dc="http://purl.org/dc/elements/1.1/" xmlns:dcterms="http://purl.org/dc/terms/" xmlns:xsi="http://www.w3.org/2001/XMLSchema-instance"><dc:title>كشف حساب</dc:title><dc:creator>' . account_ledger_export_xml(school_system_name($pdo)) . '</dc:creator><dcterms:created xsi:type="dcterms:W3CDTF">' . gmdate('Y-m-d\TH:i:s\Z') . '</dcterms:created></cp:coreProperties>');
    $zip->addFromString('docProps/app.xml', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><Properties xmlns="http://schemas.openxmlformats.org/officeDocument/2006/extended-properties" xmlns:vt="http://schemas.openxmlformats.org/officeDocument/2006/docPropsVTypes"><Application>مدارس زهور بغداد</Application></Properties>');
    $zip->close();

    return $tempFile;
}

function account_ledger_export_xlsx(PDO $pdo, array $data): never
{
    $tempFile = account_ledger_create_xlsx_file($pdo, $data);
    $accountCode = preg_replace('/[^A-Za-z0-9_-]+/', '-', (string) ($data['account']['code'] ?? 'account')) ?: 'account';
    $filename = 'account-ledger-' . $accountCode . '-' . date('Ymd-His') . '.xlsx';
    header('Content-Type: application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
    header('Content-Disposition: attachment; filename="' . $filename . '"');
    header('Content-Length: ' . filesize($tempFile));
    header('Cache-Control: private, max-age=0, must-revalidate');
    readfile($tempFile);
    @unlink($tempFile);
    exit;
}

function account_ledger_export_excel_html(PDO $pdo, array $data): string
{
    $account = $data['account'];
    $bodyRows = '';
    foreach ($data['rows'] as $row) {
        $movementDate = short_date($row['movement_date'] ?? null) . ' ' . date('H:i', strtotime((string) ($row['created_at'] ?? 'now')));
        $bodyRows .= '<tr>'
            . '<td>' . e($movementDate) . '</td>'
            . '<td>' . e($row['reference_number'] ?? ($row['reference_type'] . '-' . $row['reference_id'])) . '</td>'
            . '<td>' . e(movement_type_label((string) $row['type'])) . '</td>'
            . '<td>' . e($row['counterpart_account'] ?? '-') . '</td>'
            . '<td>' . e($row['description'] ?? '-') . '</td>'
            . '<td>' . e($row['party_name'] ?? '-') . '</td>'
            . '<td class="amount" x:num="' . e((string) (float) $row['debit']) . '">' . e(number_format((float) $row['debit'], 0)) . '</td>'
            . '<td class="amount" x:num="' . e((string) (float) $row['credit']) . '">' . e(number_format((float) $row['credit'], 0)) . '</td>'
            . '<td class="amount" x:num="' . e((string) (float) $row['balance_details']['amount']) . '">' . e(number_format((float) $row['balance_details']['amount'], 0)) . '</td>'
            . '<td>' . e($row['balance_details']['side']) . '</td>'
            . '<td>' . e($row['creator_name'] ?? '-') . '</td>'
            . '</tr>';
    }

    if ($bodyRows === '') {
        $bodyRows = '<tr><td colspan="11" class="empty">لا توجد حركات ضمن الفترة المحددة.</td></tr>';
    }

    return '<!doctype html><html lang="ar" dir="rtl" xmlns:x="urn:schemas-microsoft-com:office:excel"><head><meta charset="utf-8"><style>'
        . 'body{direction:rtl;font-family:Arial,sans-serif;color:#172720;margin:18px}.title{padding:12px;background:#118C44;color:#fff;font-size:22px;font-weight:bold;text-align:center}.subtitle{padding:8px;background:#FCDB06;color:#173c2c;font-size:14px;font-weight:bold;text-align:center}.meta,.summary,.report{width:100%;border-collapse:collapse;margin-top:12px}.meta td,.summary td,.report th,.report td{border:1px solid #cbdad2;padding:8px}.meta .label,.summary .label{background:#eaf5ee;color:#173c2c;font-weight:bold}.summary .amount{background:#f7faf8;color:#0d6933;font-size:15px;font-weight:bold}.report th{background:#118C44;color:#fff;font-weight:bold;text-align:center}.report td{text-align:right;vertical-align:middle}.report tr:nth-child(even) td{background:#f7faf8}.report .amount,.amount{mso-number-format:"#,##0";white-space:nowrap;text-align:center}.total td{background:#eaf5ee!important;color:#173c2c;font-weight:bold}.empty{text-align:center!important;padding:20px!important}.footer{margin-top:12px;color:#607269;font-size:11px}</style></head><body>'
        . '<div class="title">' . e(school_system_name($pdo)) . '</div><div class="subtitle">كشف حساب تفصيلي - الإدارة المالية</div>'
        . '<table class="meta"><tr><td class="label">الحساب</td><td>' . e($account['code'] . ' - ' . $account['name']) . '</td><td class="label">الفترة</td><td>' . e($data['period_label']) . '</td><td class="label">تاريخ التصدير</td><td>' . e(date('Y/m/d H:i')) . '</td></tr></table>'
        . '<table class="summary"><tr><td class="label">الرصيد الافتتاحي</td><td class="amount">' . e(number_format((float) $data['opening']['amount'], 0)) . ' ' . e($data['opening']['side']) . '</td><td class="label">إجمالي المدين</td><td class="amount" x:num="' . e((string) (float) $data['period_debit']) . '">' . e(number_format((float) $data['period_debit'], 0)) . '</td><td class="label">إجمالي الدائن</td><td class="amount" x:num="' . e((string) (float) $data['period_credit']) . '">' . e(number_format((float) $data['period_credit'], 0)) . '</td><td class="label">الرصيد الختامي</td><td class="amount">' . e(number_format((float) $data['closing']['amount'], 0)) . ' ' . e($data['closing']['side']) . '</td></tr></table>'
        . '<table class="report"><thead><tr><th>التاريخ والوقت</th><th>المرجع</th><th>نوع الحركة</th><th>الحساب المقابل</th><th>البيان</th><th>الطالب / الطرف</th><th>مدين</th><th>دائن</th><th>الرصيد</th><th>طبيعة الرصيد</th><th>الموظف</th></tr></thead><tbody>' . $bodyRows . '</tbody><tfoot><tr class="total"><td colspan="6">إجمالي حركة الفترة</td><td class="amount" x:num="' . e((string) (float) $data['period_debit']) . '">' . e(number_format((float) $data['period_debit'], 0)) . '</td><td class="amount" x:num="' . e((string) (float) $data['period_credit']) . '">' . e(number_format((float) $data['period_credit'], 0)) . '</td><td class="amount" x:num="' . e((string) (float) $data['closing']['amount']) . '">' . e(number_format((float) $data['closing']['amount'], 0)) . '</td><td>' . e($data['closing']['side']) . '</td><td></td></tr></tfoot></table>'
        . '<div class="footer">جميع المبالغ بالدينار العراقي.</div></body></html>';
}

function account_ledger_export_excel(PDO $pdo, array $data): never
{
    $accountCode = preg_replace('/[^A-Za-z0-9_-]+/', '-', (string) ($data['account']['code'] ?? 'account')) ?: 'account';
    $filename = 'account-ledger-' . $accountCode . '-' . date('Ymd-His') . '.xls';
    $content = "\xEF\xBB\xBF" . account_ledger_export_excel_html($pdo, $data);
    header('Content-Type: application/vnd.ms-excel; charset=utf-8');
    header('Content-Disposition: attachment; filename="' . $filename . '"');
    header('Content-Length: ' . strlen($content));
    header('Cache-Control: private, max-age=0, must-revalidate');
    echo $content;
    exit;
}

function account_ledger_export_pdf_html(PDO $pdo, array $data): string
{
    $account = $data['account'];
    $rows = $data['rows'];
    $bodyRows = '';
    foreach ($rows as $row) {
        $movementDate = short_date($row['movement_date'] ?? null) . ' ' . date('H:i', strtotime((string) ($row['created_at'] ?? 'now')));
        $bodyRows .= '<tr><td>' . e($movementDate) . '</td><td>' . e($row['reference_number'] ?? ($row['reference_type'] . '-' . $row['reference_id']))
            . '</td><td>' . e(movement_type_label((string) $row['type'])) . '</td><td>' . e($row['counterpart_account'] ?? '-')
            . '</td><td>' . e($row['description'] ?? '-') . '</td><td>' . e($row['party_name'] ?? '-')
            . '</td><td>' . money_iqd($row['debit']) . '</td><td>' . money_iqd($row['credit'])
            . '</td><td>' . money_iqd($row['balance_details']['amount']) . ' ' . e($row['balance_details']['side'])
            . '</td><td>' . e($row['creator_name'] ?? '-') . '</td></tr>';
    }
    if ($bodyRows === '') {
        $bodyRows = '<tr><td colspan="10">لا توجد حركات ضمن الفترة المحددة.</td></tr>';
    }

    $logo = print_logo_data_uri($pdo);
    $schoolAddress = function_exists('school_print_address') ? school_print_address($pdo) : 'بغداد - العراق';
    $logoCell = $logo !== ''
        ? '<img src="' . e($logo) . '" width="58" height="58" style="display:block;width:58px;height:58px;max-width:58px;max-height:58px;object-fit:contain;" alt="شعار المدرسة">'
        : '';
    return '<!doctype html><html lang="ar" dir="rtl"><head><meta charset="utf-8"><title>كشف حساب</title></head><body>'
        . '<main class="print-page report-print-page"><article class="print-document report-print-document invoice-document">'
        . '<header class="print-header"><table class="print-brand-row"><tbody><tr>'
        . '<td class="print-brand-logo" width="64" style="width:64px;max-width:64px;">' . $logoCell . '</td>'
        . '<td class="print-brand-title"><h1>' . e(school_system_name($pdo)) . '</h1><p>كشف حساب تفصيلي - الإدارة المالية</p><div class="print-school-address">' . e($schoolAddress) . '</div></td>'
        . '<td class="print-brand-qr"><strong style="display:block;padding:3mm 1mm;border:0.7pt solid #118C44;border-top:1.5mm solid #FCDB06;color:#0D6933;font-size:9pt;">' . e((string) $account['code']) . '</strong></td>'
        . '</tr></tbody></table>'
        . '<table class="print-meta-box"><tbody><tr><td><span>الحساب</span><strong>' . e($account['code'] . ' - ' . $account['name']) . '</strong></td><td><span>الفترة</span><strong>' . e($data['period_label']) . '</strong></td><td><span>تاريخ التصدير</span><strong>' . e(short_datetime(date('Y-m-d H:i:s'))) . '</strong></td></tr></tbody></table></header>'
        . '<table class="print-mini-totals"><tbody><tr><td><span>الرصيد الافتتاحي</span><strong>' . money_iqd($data['opening']['amount']) . ' ' . e($data['opening']['side']) . '</strong></td><td><span>إجمالي المدين</span><strong>' . money_iqd($data['period_debit']) . '</strong></td><td><span>إجمالي الدائن</span><strong>' . money_iqd($data['period_credit']) . '</strong></td><td><span>الرصيد الختامي</span><strong>' . money_iqd($data['closing']['amount']) . ' ' . e($data['closing']['side']) . '</strong></td></tr></tbody></table>'
        . '<h2 class="print-section-title">تفاصيل حركة الحساب</h2><table class="print-table report-print-table"><thead><tr><th>التاريخ</th><th>المرجع</th><th>النوع</th><th>الحساب المقابل</th><th>البيان</th><th>الطرف</th><th>مدين</th><th>دائن</th><th>الرصيد</th><th>الموظف</th></tr></thead><tbody>' . $bodyRows . '</tbody><tfoot><tr><td colspan="6">الإجمالي</td><td>' . money_iqd($data['period_debit']) . '</td><td>' . money_iqd($data['period_credit']) . '</td><td>' . money_iqd($data['closing']['amount']) . ' ' . e($data['closing']['side']) . '</td><td></td></tr></tfoot></table>'
        . '<table class="signature-grid"><tbody><tr><td class="signature-box">المحاسب</td><td class="signature-box">مدير الحسابات</td><td class="signature-box">ختم المدرسة</td></tr></tbody></table>'
        . '</article></main></body></html>';
}

function account_ledger_export_pdf(PDO $pdo, array $data): never
{
    $GLOBALS['zuhur_pdf_format'] = 'a4-landscape';
    $GLOBALS['zuhur_pdf_hide_watermark'] = true;
    $pdf = pdf_output_binary(account_ledger_export_pdf_html($pdo, $data));
    $accountCode = preg_replace('/[^A-Za-z0-9_-]+/', '-', (string) ($data['account']['code'] ?? 'account')) ?: 'account';
    $filename = 'account-ledger-' . $accountCode . '-' . date('Ymd-His') . '.pdf';
    header('Content-Type: application/pdf');
    header('Content-Length: ' . strlen($pdf));
    header('Content-Disposition: attachment; filename="' . $filename . '"');
    header('Cache-Control: private, max-age=0, must-revalidate');
    echo $pdf;
    exit;
}
