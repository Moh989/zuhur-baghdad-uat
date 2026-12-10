<?php
declare(strict_types=1);

function students_import_columns(): array
{
    return [
        'full_name' => 'الاسم الرباعي',
        'birth_date' => 'تاريخ الميلاد',
        'gender' => 'الجنس',
        'national_id' => 'رقم الهوية أو البطاقة الوطنية',
        'address' => 'العنوان',
        'guardian_name' => 'اسم ولي الأمر',
        'guardian_phone' => 'رقم هاتف ولي الأمر',
        'alternate_phone' => 'هاتف بديل',
        'school' => 'المدرسة / القسم',
        'class' => 'الصف',
        'academic_year' => 'السنة الدراسية',
        'status' => 'حالة الطالب',
        'annual_fee' => 'قيمة القسط السنوي',
        'payment_plan' => 'خطة الدفع',
        'auto_installments' => 'إنشاء أقساط تلقائياً',
        'notes' => 'ملاحظات',
    ];
}

function import_normalize(?string $value): string
{
    $value = trim((string) $value);
    $value = preg_replace('/\x{FEFF}/u', '', $value) ?? $value;
    $value = preg_replace('/\s+/u', ' ', $value) ?? $value;
    return mb_strtolower($value, 'UTF-8');
}

function import_xml_escape(string|int|float|null $value): string
{
    return htmlspecialchars((string) $value, ENT_QUOTES | ENT_XML1, 'UTF-8');
}

function import_column_letter(int $index): string
{
    $letter = '';
    while ($index > 0) {
        $index--;
        $letter = chr(65 + ($index % 26)) . $letter;
        $index = intdiv($index, 26);
    }
    return $letter;
}

function import_column_index(string $letters): int
{
    $index = 0;
    foreach (str_split(strtoupper($letters)) as $letter) {
        $index = ($index * 26) + (ord($letter) - 64);
    }
    return $index;
}

function import_sheet_xml(array $rows): string
{
    $xml = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>';
    $xml .= '<worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">';
    $xml .= '<sheetViews><sheetView rightToLeft="1" workbookViewId="0"/></sheetViews>';
    $xml .= '<sheetFormatPr defaultRowHeight="20"/>';
    $xml .= '<cols>';
    $maxColumns = max(array_map('count', $rows));
    for ($column = 1; $column <= $maxColumns; $column++) {
        $xml .= '<col min="' . $column . '" max="' . $column . '" width="24" customWidth="1"/>';
    }
    $xml .= '</cols><sheetData>';

    foreach ($rows as $rowIndex => $row) {
        $rowNumber = $rowIndex + 1;
        $xml .= '<row r="' . $rowNumber . '">';
        foreach (array_values($row) as $columnIndex => $value) {
            $cell = import_column_letter($columnIndex + 1) . $rowNumber;
            $style = $rowNumber === 1 ? ' s="1"' : '';
            $xml .= '<c r="' . $cell . '" t="inlineStr"' . $style . '><is><t>' . import_xml_escape($value) . '</t></is></c>';
        }
        $xml .= '</row>';
    }

    return $xml . '</sheetData></worksheet>';
}

function send_students_import_template(PDO $pdo): never
{
    $columns = array_values(students_import_columns());
    $currentYear = current_academic_year($pdo)['name'] ?? '';
    [$templateClassScopeSql, $templateClassScopeParams] = cashbox_scope_sql($pdo, 'classes.school_id', current_user($pdo));
    $sampleClass = fetch_one(
        $pdo,
        "SELECT classes.*, schools.name AS school_name
         FROM classes
         INNER JOIN schools ON schools.id = classes.school_id
         WHERE classes.deleted_at IS NULL" . $templateClassScopeSql . "
         ORDER BY schools.sort_order, classes.sort_order
         LIMIT 1",
        $templateClassScopeParams
    );

    $sample = [
        'أحمد علي عبد سلم',
        '2014-03-15',
        'ذكر',
        '300000000001',
        'بغداد - الكرادة',
        'علي عبد سلم',
        '07700000000',
        '07800000000',
        $sampleClass['school_name'] ?? 'ابتدائي بنين',
        $sampleClass['name'] ?? 'الأول الابتدائي',
        $currentYear,
        'نشط',
        iqd_number($sampleClass['annual_fee'] ?? 0),
        'ثلاث دفعات',
        'نعم',
        'ملاحظات اختيارية',
    ];

    $classRows = [['المدرسة / القسم', 'الصف', 'قيمة القسط السنوي', 'عدد الدفعات']];
    foreach (fetch_all(
        $pdo,
        "SELECT schools.name AS school_name, classes.name AS class_name,
                classes.annual_fee, classes.installments_count
         FROM classes
         INNER JOIN schools ON schools.id = classes.school_id
         WHERE classes.deleted_at IS NULL" . $templateClassScopeSql . "
         ORDER BY schools.sort_order, classes.sort_order",
        $templateClassScopeParams
    ) as $class) {
        $classRows[] = [
            $class['school_name'],
            $class['class_name'],
            iqd_number($class['annual_fee']),
            (int) ($class['installments_count'] ?? 3),
        ];
    }
    $classRows[] = [];
    $classRows[] = ['القيم المعتمدة', 'الجنس', 'ذكر / أنثى', ''];
    $classRows[] = ['القيم المعتمدة', 'حالة الطالب', 'نشط / منسحب / متخرج / منقول / محجوز', ''];
    $classRows[] = ['القيم المعتمدة', 'خطة الدفع', 'سنوي / دفعتان / ثلاث دفعات / شهري / مخصص', ''];
    $classRows[] = ['القيم المعتمدة', 'إنشاء أقساط تلقائياً', 'نعم / لا', ''];

    $tempFile = tempnam(sys_get_temp_dir(), 'students-template-');
    $zip = new ZipArchive();
    if ($tempFile === false || $zip->open($tempFile, ZipArchive::OVERWRITE) !== true) {
        throw new RuntimeException('تعذر إنشاء ملف القالب.');
    }

    $zip->addFromString('[Content_Types].xml', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types"><Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/><Default Extension="xml" ContentType="application/xml"/><Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/><Override PartName="/xl/styles.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.styles+xml"/><Override PartName="/xl/worksheets/sheet1.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/><Override PartName="/xl/worksheets/sheet2.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/></Types>');
    $zip->addFromString('_rels/.rels', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"><Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="xl/workbook.xml"/></Relationships>');
    $zip->addFromString('xl/workbook.xml', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships"><sheets><sheet name="الطلاب" sheetId="1" r:id="rId1"/><sheet name="القيم المعتمدة" sheetId="2" r:id="rId2"/></sheets></workbook>');
    $zip->addFromString('xl/_rels/workbook.xml.rels', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"><Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/sheet1.xml"/><Relationship Id="rId2" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/sheet2.xml"/><Relationship Id="rId3" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/styles" Target="styles.xml"/></Relationships>');
    $zip->addFromString('xl/styles.xml', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><styleSheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"><fonts count="2"><font><sz val="11"/><name val="Cairo"/></font><font><b/><sz val="11"/><name val="Cairo"/><color rgb="FFFFFFFF"/></font></fonts><fills count="3"><fill><patternFill patternType="none"/></fill><fill><patternFill patternType="gray125"/></fill><fill><patternFill patternType="solid"><fgColor rgb="FF6B9B73"/><bgColor indexed="64"/></patternFill></fill></fills><borders count="1"><border><left/><right/><top/><bottom/><diagonal/></border></borders><cellStyleXfs count="1"><xf numFmtId="0" fontId="0" fillId="0" borderId="0"/></cellStyleXfs><cellXfs count="2"><xf numFmtId="0" fontId="0" fillId="0" borderId="0" xfId="0"/><xf numFmtId="0" fontId="1" fillId="2" borderId="0" xfId="0" applyFont="1" applyFill="1"/></cellXfs><cellStyles count="1"><cellStyle name="Normal" xfId="0" builtinId="0"/></cellStyles></styleSheet>');
    $zip->addFromString('xl/worksheets/sheet1.xml', import_sheet_xml([$columns, $sample]));
    $zip->addFromString('xl/worksheets/sheet2.xml', import_sheet_xml($classRows));
    $zip->close();

    header('Content-Type: application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
    header('Content-Disposition: attachment; filename="students-import-template.xlsx"');
    header('Content-Length: ' . filesize($tempFile));
    readfile($tempFile);
    unlink($tempFile);
    exit;
}

function import_xml_text(SimpleXMLElement $node): string
{
    $text = '';
    $node->registerXPathNamespace('main', 'http://schemas.openxmlformats.org/spreadsheetml/2006/main');
    foreach ($node->xpath('.//main:t') ?: [] as $part) {
        $text .= (string) $part;
    }
    return $text !== '' ? $text : (string) $node;
}

function read_xlsx_rows(string $path): array
{
    $sheets = read_xlsx_sheets($path);
    return $sheets ? array_values($sheets)[0] : [];
}

function read_xlsx_sheets(string $path): array
{
    $zip = new ZipArchive();
    if ($zip->open($path) !== true) {
        throw new RuntimeException('تعذر قراءة ملف Excel.');
    }

    $sharedStrings = [];
    $sharedXml = $zip->getFromName('xl/sharedStrings.xml');
    if ($sharedXml !== false) {
        $shared = simplexml_load_string($sharedXml);
        $shared?->registerXPathNamespace('main', 'http://schemas.openxmlformats.org/spreadsheetml/2006/main');
        foreach ($shared->si ?? [] as $item) {
            $sharedStrings[] = import_xml_text($item);
        }
    }

    $workbookXml = $zip->getFromName('xl/workbook.xml');
    $relationshipsXml = $zip->getFromName('xl/_rels/workbook.xml.rels');
    if ($workbookXml === false || $relationshipsXml === false) {
        $zip->close();
        throw new RuntimeException('ملف Excel لا يحتوي بنية أوراق صالحة.');
    }

    $relationships = [];
    $rels = simplexml_load_string($relationshipsXml);
    foreach ($rels?->Relationship ?? [] as $relationship) {
        $relationships[(string) $relationship['Id']] = (string) $relationship['Target'];
    }

    $workbook = simplexml_load_string($workbookXml);
    $workbook?->registerXPathNamespace('main', 'http://schemas.openxmlformats.org/spreadsheetml/2006/main');
    $workbook?->registerXPathNamespace('r', 'http://schemas.openxmlformats.org/officeDocument/2006/relationships');
    $sheetDefinitions = [];
    foreach ($workbook?->xpath('//main:sheets/main:sheet') ?: [] as $sheetNode) {
        $attributes = $sheetNode->attributes('http://schemas.openxmlformats.org/officeDocument/2006/relationships');
        $relationshipId = (string) ($attributes['id'] ?? '');
        $target = $relationships[$relationshipId] ?? '';
        if ($target === '') {
            continue;
        }
        $target = str_starts_with($target, '/') ? ltrim($target, '/') : 'xl/' . ltrim($target, '/');
        $sheetDefinitions[] = [
            'name' => (string) ($sheetNode['name'] ?? 'ورقة'),
            'path' => $target,
        ];
    }

    $sheets = [];
    foreach ($sheetDefinitions as $definition) {
        $sheetXml = $zip->getFromName($definition['path']);
        if ($sheetXml === false) {
            continue;
        }
        $sheets[$definition['name']] = parse_xlsx_sheet_rows($sheetXml, $sharedStrings);
    }
    $zip->close();
    if (!$sheets) {
        throw new RuntimeException('ملف Excel لا يحتوي صفحة الطلاب.');
    }

    return $sheets;
}

function parse_xlsx_sheet_rows(string $sheetXml, array $sharedStrings): array
{
    $sheet = simplexml_load_string($sheetXml);
    $sheet?->registerXPathNamespace('main', 'http://schemas.openxmlformats.org/spreadsheetml/2006/main');
    $rows = [];
    foreach ($sheet->sheetData->row ?? [] as $row) {
        $values = [];
        foreach ($row->c ?? [] as $cell) {
            $reference = (string) ($cell['r'] ?? '');
            $column = import_column_index(preg_replace('/\d+/', '', $reference) ?: 'A');
            $type = (string) ($cell['t'] ?? '');
            if ($type === 's') {
                $value = $sharedStrings[(int) ($cell->v ?? 0)] ?? '';
            } elseif ($type === 'inlineStr') {
                $value = import_xml_text($cell->is);
            } else {
                $value = (string) ($cell->v ?? '');
            }
            $values[$column - 1] = trim($value);
        }
        if ($values) {
            ksort($values);
            $rows[] = array_values(array_replace(array_fill(0, max(array_keys($values)) + 1, ''), $values));
        }
    }

    return array_values($rows);
}

function read_csv_rows(string $path): array
{
    $handle = fopen($path, 'rb');
    if (!$handle) {
        throw new RuntimeException('تعذر قراءة ملف CSV.');
    }
    $rows = [];
    while (($row = fgetcsv($handle)) !== false) {
        if (isset($row[0])) {
            $row[0] = preg_replace('/^\xEF\xBB\xBF/', '', (string) $row[0]);
        }
        $rows[] = array_map('trim', $row);
    }
    fclose($handle);
    return $rows;
}

function read_students_import_rows(array $file): array
{
    if (($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
        throw new RuntimeException('اختر ملف Excel للاستيراد.');
    }
    if (($file['size'] ?? 0) > 6 * 1024 * 1024) {
        throw new RuntimeException('حجم ملف الاستيراد أكبر من المسموح.');
    }

    $extension = strtolower(pathinfo($file['name'] ?? '', PATHINFO_EXTENSION));
    return match ($extension) {
        'xlsx' => read_xlsx_rows($file['tmp_name']),
        'csv' => read_csv_rows($file['tmp_name']),
        default => throw new RuntimeException('صيغة الملف غير مدعومة. استخدم XLSX أو CSV.'),
    };
}

function import_header_map(array $headerRow): array
{
    $accepted = [];
    foreach (students_import_columns() as $key => $label) {
        $accepted[import_normalize($label)] = $key;
    }

    $map = [];
    foreach ($headerRow as $index => $header) {
        $key = $accepted[import_normalize($header)] ?? null;
        if ($key) {
            $map[$key] = $index;
        }
    }

    return $map;
}

function import_row_value(array $row, array $map, string $key): string
{
    return isset($map[$key]) ? clean_string((string) ($row[$map[$key]] ?? '')) : '';
}

function import_gender(string $value): string
{
    return in_array(import_normalize($value), ['female', 'أنثى', 'انثى', 'بنت'], true) ? 'female' : 'male';
}

function import_status(string $value): string
{
    return [
        'active' => 'active',
        'نشط' => 'active',
        'withdrawn' => 'withdrawn',
        'منسحب' => 'withdrawn',
        'graduated' => 'graduated',
        'متخرج' => 'graduated',
        'transferred' => 'transferred',
        'منقول' => 'transferred',
        'reserved' => 'reserved',
        'محجوز' => 'reserved',
    ][import_normalize($value)] ?? 'active';
}

function import_payment_plan(string $value): string
{
    return [
        'annual' => 'annual',
        'سنوي' => 'annual',
        'two_payments' => 'two_payments',
        'دفعتان' => 'two_payments',
        'three_payments' => 'three_payments',
        'ثلاث دفعات' => 'three_payments',
        'monthly' => 'monthly',
        'شهري' => 'monthly',
        'custom' => 'custom',
        'مخصص' => 'custom',
    ][import_normalize($value)] ?? 'annual';
}

function import_yes(string $value): bool
{
    return in_array(import_normalize($value), ['1', 'yes', 'نعم', 'true', 'صح'], true);
}

function import_date_value(string $value): ?string
{
    $value = trim($value);
    if ($value === '') {
        return null;
    }
    if (is_numeric($value) && (float) $value > 20000) {
        $timestamp = ((int) $value - 25569) * 86400;
        return gmdate('Y-m-d', $timestamp);
    }
    $timestamp = strtotime($value);
    return $timestamp ? date('Y-m-d', $timestamp) : null;
}

function import_student_indexes(PDO $pdo): array
{
    $schools = [];
    foreach (fetch_all($pdo, "SELECT * FROM schools WHERE deleted_at IS NULL") as $school) {
        $schools[import_normalize($school['name'])] = $school;
        $schools[import_normalize($school['code'])] = $school;
    }

    $classes = [];
    foreach (fetch_all($pdo, "SELECT * FROM classes WHERE deleted_at IS NULL") as $class) {
        $classes[(int) $class['school_id']][import_normalize($class['name'])] = $class;
    }

    $years = [];
    foreach (fetch_all($pdo, "SELECT * FROM academic_years WHERE deleted_at IS NULL") as $year) {
        $years[import_normalize($year['name'])] = $year;
    }

    return compact('schools', 'classes', 'years');
}

function import_students(PDO $pdo, array $rows): array
{
    if (count($rows) < 2) {
        throw new RuntimeException('ملف الاستيراد لا يحتوي بيانات طلاب.');
    }

    $map = import_header_map($rows[0]);
    foreach (['full_name', 'guardian_name', 'guardian_phone', 'school', 'class'] as $required) {
        if (!isset($map[$required])) {
            throw new RuntimeException('النموذج غير مطابق. يرجى تحميل الفورم المعتمد من النظام.');
        }
    }

    $indexes = import_student_indexes($pdo);
    $currentYear = current_academic_year($pdo);
    if (!$currentYear) {
        throw new RuntimeException('حدد السنة الدراسية الحالية من إعدادات النظام قبل استيراد الطلاب.');
    }
    $imported = 0;
    $skipped = 0;
    $errors = [];
    $importUser = current_user($pdo);

    foreach (array_slice($rows, 1) as $rowIndex => $row) {
        $line = $rowIndex + 2;
        $fullName = import_row_value($row, $map, 'full_name');
        if ($fullName === '') {
            continue;
        }

        try {
            $school = $indexes['schools'][import_normalize(import_row_value($row, $map, 'school'))] ?? null;
            if (!$school) {
                throw new RuntimeException('المدرسة غير معروفة.');
            }
            if (!cashbox_user_can_access_school($pdo, (int) $school['id'], $importUser)) {
                throw new RuntimeException('المدرسة خارج المدارس المخصصة للمستخدم.');
            }
            $class = $indexes['classes'][(int) $school['id']][import_normalize(import_row_value($row, $map, 'class'))] ?? null;
            if (!$class) {
                throw new RuntimeException('الصف غير مرتبط بهذه المدرسة.');
            }
            // The configured current school year is the single source for every imported student.
            $year = $currentYear;

            $guardianName = import_row_value($row, $map, 'guardian_name');
            $guardianPhone = import_row_value($row, $map, 'guardian_phone');
            $nationalId = import_row_value($row, $map, 'national_id');
            if ($guardianName === '' || $guardianPhone === '') {
                throw new RuntimeException('اسم ولي الأمر ورقم الهاتف مطلوبان.');
            }
            if ($nationalId !== '' && fetch_value($pdo, "SELECT COUNT(*) FROM students WHERE national_id = ? AND deleted_at IS NULL", [$nationalId], 0) > 0) {
                $skipped++;
                $errors[] = "السطر {$line}: الطالب موجود مسبقاً بنفس رقم الهوية.";
                continue;
            }
            if (fetch_value($pdo, "SELECT COUNT(*) FROM students WHERE full_name = ? AND guardian_phone = ? AND academic_year_id = ? AND deleted_at IS NULL", [$fullName, $guardianPhone, (int) $year['id']], 0) > 0) {
                $skipped++;
                $errors[] = "السطر {$line}: الطالب موجود مسبقاً بنفس الاسم والهاتف والسنة.";
                continue;
            }

            $annualFee = (float) $class['annual_fee'];
            if ($annualFee <= 0) {
                $annualFee = normalize_amount(import_row_value($row, $map, 'annual_fee'));
            }
            if ($annualFee <= 0) {
                throw new RuntimeException('القسط السنوي للصف غير محدد.');
            }

            $paymentPlan = import_payment_plan(import_row_value($row, $map, 'payment_plan'));
            $autoInstallments = import_yes(import_row_value($row, $map, 'auto_installments'));
            $pdo->beginTransaction();
            $studentCode = next_serial($pdo, 'students', 'student_code', 'STU');
            $statement = $pdo->prepare(
                "INSERT INTO students
                (student_code, full_name, birth_date, gender, national_id, address, guardian_name, guardian_phone,
                 alternate_phone, school_id, stage_id, class_id, academic_year_id, status, notes, annual_fee,
                 payment_plan, created_by, created_at)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, NOW())"
            );
            $statement->execute([
                $studentCode,
                $fullName,
                import_date_value(import_row_value($row, $map, 'birth_date')),
                import_gender(import_row_value($row, $map, 'gender')),
                $nationalId,
                import_row_value($row, $map, 'address'),
                $guardianName,
                $guardianPhone,
                import_row_value($row, $map, 'alternate_phone'),
                (int) $school['id'],
                (int) $class['stage_id'],
                (int) $class['id'],
                (int) $year['id'],
                import_status(import_row_value($row, $map, 'status')),
                import_row_value($row, $map, 'notes'),
                $annualFee,
                $paymentPlan,
                (int) ($_SESSION['user_id'] ?? 0),
            ]);
            $studentId = (int) $pdo->lastInsertId();
            if ($autoInstallments) {
                create_installments_for_student($pdo, $studentId, (int) $year['id'], $annualFee, $paymentPlan);
            }
            log_audit($pdo, 'import_student', 'students', $studentId, null, ['student_code' => $studentCode, 'source' => 'excel']);
            $pdo->commit();
            $imported++;
        } catch (Throwable $exception) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            $skipped++;
            $errors[] = "السطر {$line}: " . safe_exception_message($exception);
        }
    }

    return ['imported' => $imported, 'skipped' => $skipped, 'errors' => $errors];
}
