<?php
declare(strict_types=1);

function pdf_output_requested(): bool
{
    // Printing is intentionally handled by the native browser dialog. Older links
    // may still carry ?pdf=1, but must render the printable page rather than start
    // the mPDF pipeline that caused unstable A5 previews in Safari.
    return false;
}

function pdf_output_authorize(string $format = 'a4'): void
{
    if (!pdf_output_requested()) {
        return;
    }

    $GLOBALS['zuhur_pdf_output_authorized'] = true;
    $GLOBALS['isPdfOutput'] = true;
    $format = strtolower($format);
    $GLOBALS['zuhur_pdf_format'] = in_array($format, ['a5', 'a4', 'a4-landscape'], true) ? $format : 'a4';
}

function pdf_output_format(): string
{
    $format = strtolower((string) ($GLOBALS['zuhur_pdf_format'] ?? 'a4'));
    return in_array($format, ['a5', 'a4', 'a4-landscape'], true) ? $format : 'a4';
}

function pdf_output_filename(): string
{
    $script = pathinfo((string) ($_SERVER['SCRIPT_NAME'] ?? 'document'), PATHINFO_FILENAME);
    $script = preg_replace('/[^a-z0-9_-]+/i', '-', $script) ?: 'document';

    return 'zuhur-baghdad-' . strtolower($script) . '-' . date('Ymd-His') . '.pdf';
}

function pdf_print_heading_font_available(): bool
{
    return is_file(BASE_PATH . '/assets/fonts/thmanyahsans-regular.otf')
        && is_file(BASE_PATH . '/assets/fonts/thmanyahsans-bold.ttf');
}

function pdf_output_css(?bool $useThmanyahPrint = null): string
{
    $useThmanyahPrint ??= pdf_print_heading_font_available();
    $format = pdf_output_format();
    $isA5 = $format === 'a5';
    $isLandscape = $format === 'a4-landscape';
    $pageWidth = $isA5 ? '148mm' : ($isLandscape ? '297mm' : '210mm');
    $pageHeight = $isA5 ? '210mm' : ($isLandscape ? '210mm' : '297mm');
    $documentPadding = $isA5 ? '8mm' : '11mm';
    $watermarkPosition = $isA5 ? 'center 108mm' : 'center 145mm';
    $watermarkSize = $isA5 ? '72mm auto' : '90mm auto';
    $headerHeight = $isA5 ? '33mm' : '38mm';
    $headerSide = $isA5 ? '25mm' : '31mm';
    $qrBoxWidth = $isA5 ? '22mm' : '27mm';
    $qrImageSize = $isA5 ? '17.5mm' : '21mm';
    $tableFontSize = $isA5 ? '7.8pt' : '9pt';
    $tablePadding = $isA5 ? '1.35mm 1.2mm' : '1.8mm 1.65mm';
    $bodyFontSize = $isA5 ? '10pt' : '10.5pt';
    $schoolTitleSize = $isA5 ? '16pt' : '18pt';
    $headingFont = $useThmanyahPrint ? 'thmanyahprint, dejavusans' : 'dejavusans';
    $logo = function_exists('print_logo_data_uri') ? print_logo_data_uri() : '';
    $hideWatermark = !empty($GLOBALS['zuhur_pdf_hide_watermark']);
    $watermark = !$hideWatermark && $logo !== '' ? "background-image: url('{$logo}');" : '';

    return <<<CSS
@page { margin: 6mm; }
body { direction: rtl; font-family: arial, dejavusans; font-size: {$bodyFontSize}; color: #18241f; line-height: 1.55; }
.sidebar, .topbar, .page-heading, .toolbar, .btn, .no-print, script, .pagination, .print-qr-box, .school-identity img, .print-document::before, .print-document::after { display: none !important; }
.app-shell, .main-panel, .content-panel, .print-page, .print-document, .report-print-document { display: block; width: 100%; margin: 0; padding: 0; background: #fff; }
.print-header { display: block; border-bottom: 1.2pt solid #118C44; padding-bottom: 3mm; margin-bottom: 3mm; }
.school-identity { text-align: center; }
.school-identity h1 { margin: 0; color: #118C44; font-size: 17pt; font-weight: bold; }
.school-identity p { margin: 1mm 0 0; color: #61736a; font-size: 9pt; }
.print-doc-badge { float: left; margin-top: -11mm; border: .7pt solid #118C44; color: #118C44; padding: 2mm 3mm; font-size: 11pt; font-weight: bold; }
.print-meta-box, .print-info-grid, .print-mini-totals, .print-total-box, .signature-grid { width: 100%; clear: both; }
.print-meta-box { margin-top: 3mm; }
.print-meta-box div, .print-field, .print-mini-totals div { display: inline-block; width: 31%; min-height: 11mm; margin-left: 1%; margin-bottom: 2mm; padding: 1.8mm; vertical-align: top; border: .5pt solid #cfd8d3; background: #fff; }
.print-meta-box span, .print-field span, .print-mini-totals span { display: block; color: #65756c; font-size: 8pt; }
.print-meta-box strong, .print-field strong, .print-mini-totals strong { display: block; margin-top: 1mm; font-weight: bold; }
.print-field.wide { width: 64%; }
.print-field.full { width: 97%; }
.print-section-title { clear: both; margin: 3mm 0 2mm; color: #118C44; font-size: 12pt; font-weight: bold; }
.print-total-box { margin: 3mm 0; padding: 2.5mm; border: .8pt solid #118C44; background: #f3f8f5; }
.print-total-box > div { display: inline-block; width: 48%; vertical-align: top; }
.print-total-box span { display: block; color: #52665c; font-size: 8pt; }
.print-total-box strong { display: block; margin-top: 1mm; color: #103e34; font-size: 12pt; font-weight: bold; }
.print-table, .table { width: 100%; border-collapse: collapse; margin: 2mm 0 3mm; font-size: 8pt; }
.print-table th, .print-table td, .table th, .table td { border: .45pt solid #cdd7d1; padding: 1.45mm; text-align: right; vertical-align: middle; }
.print-table th, .table th { background: #118C44; color: #fff; font-weight: bold; }
.print-table tfoot td, .table tfoot td { background: #edf5f0; font-weight: bold; }
.print-note { clear: both; margin: 2mm 0; padding: 2mm; border: .5pt solid #cfd8d3; background: #fafcfb; }
.signature-grid { margin-top: 8mm; }
.signature-box { display: inline-block; width: 30%; min-height: 14mm; margin-left: 2%; padding-top: 2mm; border-top: .6pt solid #4c5b53; text-align: center; }
.card { margin: 0 0 4mm; padding: 0; border: 0; box-shadow: none; }
.card-header { margin-bottom: 2mm; }
.card-header h2, .section-title { margin: 0; color: #118C44; font-size: 12pt; }
.table-responsive { overflow: visible; }
.badge { display: inline-block; padding: .8mm 1.6mm; border: .4pt solid #cfd8d3; }
.empty-state { padding: 8mm 2mm; text-align: center; color: #687782; }

/* Each output type owns its page size. Padding is included in the document dimensions. */
@page { size: {$pageWidth} {$pageHeight}; margin: 0; }
html, body { width: {$pageWidth}; margin: 0; padding: 0; background: #fff; }
*, *::before, *::after { box-sizing: border-box; }
.app-shell, .main-panel, .content-panel, .print-page { width: {$pageWidth}; min-height: 0; margin: 0; padding: 0; background: #fff; }
.print-document { position: relative; width: {$pageWidth}; min-height: {$pageHeight}; margin: 0; padding: {$documentPadding}; overflow: hidden; border-top: 1.3mm solid #118C44; background: #fff; }
.report-print-document { min-height: {$pageHeight}; height: auto; overflow: visible; }
.print-document::after { display: block !important; content: ''; position: absolute; inset: 0; z-index: 0; background: #fff; opacity: 1; }
.print-document::before { display: block !important; content: ''; position: absolute; inset: 0; z-index: 1; {$watermark} background-repeat: no-repeat; background-position: {$watermarkPosition}; background-size: {$watermarkSize}; opacity: .08; }
.print-watermark { display: none !important; }
.print-document > * { position: relative; z-index: 2; }
.print-header { position: relative; min-height: {$headerHeight}; margin: 0 0 4mm; padding: 0 {$headerSide} 3.5mm; border-bottom: 1.2pt solid #118C44; text-align: center; }
.invoice-document .print-header { min-height: 0; padding: 0 0 3mm; }
.print-brand-row { width: 100%; table-layout: fixed; margin: 0 0 2mm; border-collapse: collapse; }
.print-brand-row td { vertical-align: middle; }
.print-brand-logo { width: 21mm; text-align: right; }
.print-brand-logo img { display: inline-block !important; width: 16mm; height: 16mm; object-fit: contain; }
.print-brand-title { text-align: center; }
.print-brand-title h1 { margin: 0; color: #0D6933; font-family: {$headingFont}; font-size: {$schoolTitleSize}; font-weight: bold; }
.print-brand-title p { margin: 1mm 0 0; color: #53645d; font-size: 8.2pt; font-weight: bold; }
.print-school-address { display: block !important; margin-top: 1mm; color: #344d42; font-family: arial, dejavusans; font-size: 7.5pt; font-weight: bold; line-height: 1.35; }
.print-brand-qr { width: 24mm; text-align: center; }
.print-brand-qr .print-qr-box { position: static; width: 19mm; margin: 0 auto; padding: 1mm; border: .8pt solid #118C44; border-top: 1.6mm solid #FCDB06; }
.print-brand-qr .print-qr-box img { display: block !important; width: 16mm; height: 16mm; margin: 0 auto; }
.print-brand-qr .print-qr-box span { display: none !important; }
.print-qr-caption { display: block; width: 24mm; margin: 1.1mm auto 0; color: #314a40; font-family: arial, dejavusans; font-size: 6.4pt; font-weight: bold; line-height: 1.2; text-align: center; white-space: nowrap; }
.school-identity { min-height: 19mm; text-align: center; white-space: nowrap; }
.school-identity img { display: inline-block !important; width: 16mm; height: 16mm; margin: 0 0 0 1.7mm; object-fit: contain; vertical-align: middle; }
.school-identity div { display: inline-block; vertical-align: middle; text-align: right; white-space: normal; }
.school-identity h1 { margin: 0; color: #0D6933; font-family: {$headingFont}; font-size: {$schoolTitleSize}; font-weight: bold; }
.school-identity p { margin: 1mm 0 0; color: #53645d; font-size: 8.5pt; font-weight: bold; }
.print-qr-box { display: block !important; position: absolute; top: 0; right: 0; width: {$qrBoxWidth}; padding: 1.4mm; border: .8pt solid #118C44; border-top: 1.6mm solid #FCDB06; background: #fff; text-align: center; }
.print-qr-box img { display: inline-block !important; width: {$qrImageSize}; height: {$qrImageSize}; object-fit: contain; }
.print-qr-box span { display: block; margin-top: 1mm; padding-top: .8mm; border-top: .35pt solid #d2ded8; color: #314a40; font-size: 6.5pt; font-weight: bold; white-space: nowrap; }
.print-doc-badge { position: absolute; top: 0; left: 0; width: {$qrBoxWidth}; min-height: 20mm; margin: 0; padding: 2.5mm 1mm; border: 0; border-bottom: 1.5mm solid #FCDB06; background: #118C44; color: #fff; text-align: center; font-size: 10.5pt; font-weight: bold; }
.print-meta-box { display: table; width: 100%; table-layout: fixed; margin: 0 0 3mm; border: .7pt solid #118C44; border-collapse: collapse; font-size: 8pt; }
.print-meta-box div, .print-meta-box td { display: table-cell; width: 33.333%; min-height: 11mm; padding: 1.7mm; border-left: .4pt solid #118C44; background: #fff; vertical-align: top; }
.print-meta-box td:last-child { border-left: 0; }
.print-meta-box span { display: block; margin: -1.7mm -1.7mm 1.3mm; padding: .9mm 1.7mm; background: #FCDB06; color: #193b31; font-size: 7.3pt; font-weight: bold; }
.print-meta-box strong { display: block; color: #172720; font-family: arial, dejavusans !important; font-size: 8.5pt; font-weight: normal !important; }
.print-info-grid { display: table; width: 100%; table-layout: fixed; border-collapse: separate; border-spacing: 1.5mm 0; }
.print-info-row { display: table; width: 100%; table-layout: fixed; margin: 0 0 1.7mm; border-collapse: separate; border-spacing: 1.5mm 0; }
.print-info-row .print-field, .print-info-grid td.print-field { display: table-cell; width: 50%; min-height: 10.5mm; padding: 1.7mm; border: .45pt solid #afc2ba; background: rgba(255,255,255,.96); vertical-align: top; }
.print-info-row .print-field.wide, .print-info-row .print-field.full, .print-info-grid td.print-field.wide, .print-info-grid td.print-field.full { width: 100%; }
.print-field strong, .print-mini-totals strong { font-family: arial, dejavusans !important; font-weight: normal !important; }
.print-mini-totals { display: table; width: 100%; table-layout: fixed; margin: -1mm 0 3mm; border-collapse: separate; border-spacing: 1.2mm 0; }
.print-section-title { margin: 3mm 0 1.8mm; padding: 1mm 2mm 1.2mm 0; border-right: 2.6mm solid #FCDB06; border-bottom: .45pt solid #118C44; color: #0D6933; font-family: {$headingFont}; font-size: 11.5pt; font-weight: bold; }
.print-total-box { display: table; width: 100%; table-layout: fixed; margin: 2mm 0 3mm; padding: 2.5mm 3mm; border: 0; border-right: 3mm solid #FCDB06; background: #118C44; color: #fff; }
.print-total-box > div, .print-total-box td { display: table-cell; width: 50%; vertical-align: top; }
.print-total-box span { color: #d7e7df; font-size: 7.5pt; }
.print-total-box strong { color: #fff; font-size: 13pt; }
.print-total-box .amount-words strong { font-size: 9pt; }
.print-table, .table { margin: 0 0 3mm; border: .7pt solid #118C44; font-size: {$tableFontSize}; }
.print-table th, .print-table td, .table th, .table td { padding: {$tablePadding}; border: .4pt solid #c8d7d0; }
.print-table th, .table th { border-top: 1.2mm solid #FCDB06; background: #118C44; color: #fff; }
.print-table td, .table td, .print-note, .signature-box, .signature-grid td { font-family: arial, dejavusans !important; font-weight: normal !important; }
.print-table tr { page-break-inside: avoid; }
.print-note { margin: 2mm 0; padding: 1.8mm 2mm; border-right: 2mm solid #FCDB06; border-top: .45pt solid #cad6d0; border-bottom: .45pt solid #cad6d0; border-left: .45pt solid #cad6d0; background: #f8fbf9; font-size: 8pt; }
.signature-grid { display: table; width: 100%; table-layout: fixed; margin-top: 8mm; border-collapse: separate; border-spacing: 3mm 0; }
.signature-box, .signature-grid td { display: table-cell; width: 33.333%; min-height: 13mm; padding-top: 2mm; font-size: 8pt; vertical-align: top; }
.print-verification { margin-top: 3mm; padding-top: 2mm; border-top: .45pt solid #d1dbd6; color: #586760; font-size: 7.5pt; }
.print-verification span { font-size: 6.5pt; }
.attendance-paper { width: 100%; padding: 8mm 9mm; border-top: 2mm solid #118C44; background: #fff; }
.attendance-paper-header { display: table; width: 100%; padding-bottom: 3mm; border-bottom: 1pt solid #118C44; text-align: center; }
.attendance-paper-header > div { display: table-cell; vertical-align: middle; }
.attendance-paper-logo { width: 22mm; text-align: right; }
.attendance-paper-logo img { width: 18mm; height: 18mm; }
.attendance-paper-header h1, .attendance-paper-header h2 { font-family: {$headingFont}; font-weight: bold; }
.attendance-paper-header h1 { margin: 0; color: #0D6933; font-size: 18pt; }
.attendance-paper-header h2 { margin: 1mm 0 0; font-size: 13pt; }
.attendance-paper-header p { margin: .7mm 0; color: #586B62; font-size: 8pt; }
.attendance-paper-code { width: 34mm; padding: 2mm; border-top: 1.3mm solid #FCDB06; background: #EDF6F0; }
.attendance-paper-code span, .attendance-paper-meta span, .attendance-paper-summary span { display: block; color: #66776F; font-size: 7pt; }
.attendance-paper-code strong, .attendance-paper-meta strong, .attendance-paper-summary strong { display: block; margin-top: .6mm; font-size: 8.5pt; }
.attendance-paper-meta, .attendance-paper-summary, .attendance-paper-table { width: 100%; border-collapse: collapse; }
.attendance-paper-meta { margin: 3mm 0 2mm; }
.attendance-paper-meta td { width: 33.33%; padding: 1.8mm; border: .5pt solid #C9D8D1; }
.attendance-paper-summary { margin-bottom: 3mm; }
.attendance-paper-summary td { padding: 1.5mm; border: .5pt solid #C9D8D1; background: #F3F8F5; text-align: center; }
.attendance-paper-summary strong { color: #0D6933; font-size: 10pt; }
.attendance-paper-table { font-size: 6.8pt; }
.attendance-paper-table th { padding: 1.35mm .8mm; border: .45pt solid #118C44; border-top: 1mm solid #FCDB06; background: #118C44; color: #fff; font-family: {$headingFont}; font-weight: bold; text-align: center; }
.attendance-paper-table td { padding: 1.2mm .8mm; border: .4pt solid #CBD7D1; text-align: center; }
.attendance-paper-table tr { page-break-inside: avoid; }
.attendance-paper-footer { width: 90%; margin: 9mm auto 0; border-collapse: separate; border-spacing: 12mm 0; }
.attendance-paper-footer td { width: 33.33%; padding: 2mm 5mm 0; border-top: .6pt solid #53645C; font-family: {$headingFont}; font-size: 8.5pt; font-weight: bold; text-align: center; }
CSS;
}

function pdf_output_body(string $html): string
{
    $html = preg_replace('#<script\b[^>]*>.*?</script>#is', '', $html) ?? $html;
    $html = preg_replace('#<link\b[^>]*>#is', '', $html) ?? $html;
    $html = preg_replace('#<style\b[^>]*>.*?</style>#is', '', $html) ?? $html;

    if (preg_match('#<body\b[^>]*>(.*)</body>#is', $html, $matches)) {
        return $matches[1];
    }

    return $html;
}

function pdf_prepare_temp_dir(string $directory): ?string
{
    if (!is_dir($directory) && !@mkdir($directory, 0700, true) && !is_dir($directory)) {
        return null;
    }

    return is_writable($directory) ? $directory : null;
}

function pdf_output_temp_dir(): string
{
    $directories = [BASE_PATH . '/storage/mpdf'];
    $systemTemp = rtrim((string) sys_get_temp_dir(), DIRECTORY_SEPARATOR);

    if ($systemTemp !== '') {
        $directories[] = $systemTemp . DIRECTORY_SEPARATOR . 'zuhur-baghdad-mpdf-' . substr(hash('sha256', BASE_PATH), 0, 12);
    }

    foreach ($directories as $directory) {
        $prepared = pdf_prepare_temp_dir($directory);
        if ($prepared !== null) {
            return $prepared;
        }
    }

    throw new RuntimeException('تعذر الوصول إلى مساحة التخزين المؤقت لملفات PDF.');
}

function pdf_output_binary(string $html): string
{
    if (!extension_loaded('mbstring')) {
        throw new RuntimeException('امتداد mbstring المطلوب لإنشاء ملفات PDF غير مفعّل على الاستضافة.');
    }

    $autoload = BASE_PATH . '/vendor/autoload.php';
    if (!is_file($autoload)) {
        throw new RuntimeException('مكتبة إنشاء ملفات PDF غير متوفرة. تأكد من رفع مجلد vendor كاملاً.');
    }

    require_once $autoload;

    if (!class_exists(\Mpdf\Mpdf::class)) {
        throw new RuntimeException('ملفات مكتبة PDF غير مكتملة. تأكد من رفع مجلد vendor كاملاً.');
    }

    $tempDir = pdf_output_temp_dir();
    $defaultConfig = (new \Mpdf\Config\ConfigVariables())->getDefaults();
    $defaultFontConfig = (new \Mpdf\Config\FontVariables())->getDefaults();
    $fontDirectories = $defaultConfig['fontDir'];
    $fontData = $defaultFontConfig['fontdata'];
    $useThmanyahPrint = pdf_print_heading_font_available()
        && empty($GLOBALS['zuhur_pdf_disable_custom_font']);

    $render = static function (bool $withThmanyah) use ($html, $tempDir, $fontDirectories, $fontData): string {
        $configuration = [
            'mode' => 'utf-8',
            'format' => match (pdf_output_format()) {
                'a5' => [148, 210],
                'a4-landscape' => [297, 210],
                default => [210, 297],
            },
            'margin_left' => 0,
            'margin_right' => 0,
            'margin_top' => 0,
            'margin_bottom' => 0,
            'default_font' => 'dejavusans',
            'default_font_size' => pdf_output_format() === 'a5' ? 10 : 11,
            'tempDir' => $tempDir,
            'autoScriptToLang' => false,
            'autoLangToFont' => false,
        ];

        if ($withThmanyah) {
            $configuration['fontDir'] = array_merge($fontDirectories, [BASE_PATH . '/assets/fonts']);
            $configuration['fontdata'] = $fontData + [
                'thmanyahprint' => [
                'R' => 'thmanyahsans-regular.otf',
                'B' => 'thmanyahsans-bold.ttf',
            ],
            ];
        }

        $mpdf = new \Mpdf\Mpdf($configuration);
        $mpdf->SetTitle(school_system_name($GLOBALS['pdo'] ?? null));
        $mpdf->SetDirectionality('rtl');
        $mpdf->WriteHTML(pdf_output_css($withThmanyah), \Mpdf\HTMLParserMode::HEADER_CSS);
        $mpdf->WriteHTML(pdf_output_body($html), \Mpdf\HTMLParserMode::HTML_BODY);

        return $mpdf->Output('', \Mpdf\Output\Destination::STRING_RETURN);
    };

    try {
        return $render($useThmanyahPrint);
    } catch (\Mpdf\Exception\FontException $exception) {
        if (!$useThmanyahPrint) {
            throw $exception;
        }

        return $render(false);
    }
}

function pdf_output_failure_message(Throwable $exception): string
{
    $message = $exception->getMessage();

    if (str_contains($message, 'vendor')) {
        return 'مكتبة PDF غير مكتملة على الاستضافة. ارفع مجلد vendor كاملاً.';
    }

    if (str_contains($message, 'mbstring')) {
        return 'امتداد PHP mbstring غير مفعّل على الاستضافة. فعّله من إعدادات PHP.';
    }

    if (str_contains($message, 'التخزين المؤقت')) {
        return 'تعذر الوصول إلى مساحة PDF المؤقتة على الاستضافة.';
    }

    return 'تعذر إنشاء ملف PDF حالياً.';
}

function pdf_output_buffer_start(): void
{
    if (!pdf_output_requested() || !empty($GLOBALS['zuhur_pdf_output_started'])) {
        return;
    }

    $GLOBALS['zuhur_pdf_output_started'] = true;
    ob_start();

    register_shutdown_function(static function (): void {
        if (empty($GLOBALS['zuhur_pdf_output_started'])) {
            return;
        }

        $headers = headers_list();
        foreach ($headers as $header) {
            if (str_starts_with(strtolower($header), 'location:')) {
                if (ob_get_level() > 0) {
                    ob_end_clean();
                }
                return;
            }
        }

        $html = ob_get_clean();
        if ($html === false) {
            return;
        }

        if (empty($GLOBALS['zuhur_pdf_output_authorized'])) {
            echo $html;
            return;
        }

        try {
            $pdf = pdf_output_binary($html);
            header_remove('Content-Length');
            header('Content-Type: application/pdf');
            // Force a download so Safari never enters its unstable A5 print preview path.
            header('Content-Disposition: attachment; filename="' . pdf_output_filename() . '"');
            header('Cache-Control: private, no-store, max-age=0');
            echo $pdf;
        } catch (Throwable $exception) {
            $reference = function_exists('app_error_reference') ? app_error_reference() : 'PDF-' . date('Ymd-His');
            if (function_exists('app_log_throwable')) {
                app_log_throwable($exception, $reference);
            } else {
                error_log('[' . $reference . '] PDF generation error: ' . $exception->getMessage());
            }
            http_response_code(500);
            header('Content-Type: text/html; charset=utf-8');
            echo '<!doctype html><html lang="ar" dir="rtl"><meta charset="utf-8"><title>تعذر إنشاء PDF</title><body style="font-family:Arial,sans-serif;padding:32px"><h1>تعذر إنشاء ملف PDF</h1><p>' . htmlspecialchars(pdf_output_failure_message($exception), ENT_QUOTES, 'UTF-8') . '</p><p style="color:#687782">رقم المتابعة: ' . htmlspecialchars($reference, ENT_QUOTES, 'UTF-8') . '</p></body></html>';
        }
    });
}
