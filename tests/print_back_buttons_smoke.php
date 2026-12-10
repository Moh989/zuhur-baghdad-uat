<?php
declare(strict_types=1);

$basePath = dirname(__DIR__);
$printFiles = [
    'payment' => (string) file_get_contents($basePath . '/modules/payments/print_receipt.php'),
    'voucher' => (string) file_get_contents($basePath . '/modules/vouchers/print.php'),
    'installment' => (string) file_get_contents($basePath . '/modules/installments/print.php'),
    'cashbox' => (string) file_get_contents($basePath . '/modules/cashboxes/print_report.php'),
];

foreach ($printFiles as $name => $source) {
    if (!str_contains($source, '>رجوع</a>')) {
        throw new RuntimeException('زر الرجوع مفقود من شاشة الطباعة: ' . $name);
    }
    if (!str_contains($source, 'form-actions no-print')) {
        throw new RuntimeException('أزرار شاشة الطباعة قد تظهر على الورق: ' . $name);
    }
}

foreach (['payment', 'voucher'] as $publicDocument) {
    if (!str_contains($printFiles[$publicDocument], 'if (!$isPublicPrint)')) {
        throw new RuntimeException('زر الرجوع قد يظهر في صفحة تحقق QR العامة: ' . $publicDocument);
    }
}

if (!str_contains($printFiles['payment'], '<span>الصف</span>')
    || !str_contains($printFiles['payment'], "\$payment['class_name'] ?: '-'")
    || str_contains($printFiles['payment'], "\$payment['stage_name'] . ' / ' . \$payment['class_name']")) {
    throw new RuntimeException('وصل الدفع ما زال يدمج المرحلة مع الصف بدلاً من عرض الصف وحده.');
}

foreach ([
    'قيمة الدفعة الشهرية حسب الخطة',
    'قيمة الدفعة الأولى',
    'إجمالي الدفعات المتبقية',
    'reservation-receipt-plan-summary',
] as $reservationReceiptFragment) {
    if (!str_contains($printFiles['payment'], $reservationReceiptFragment)) {
        throw new RuntimeException('ملخص خطة دفع حجز المقعد مفقود من وصل الطباعة.');
    }
}

$reservationSummaryStart = strpos($printFiles['payment'], 'reservation-receipt-plan-summary');
$reservationSummaryEnd = $reservationSummaryStart === false ? false : strpos($printFiles['payment'], '<?php else: ?>', $reservationSummaryStart);
$reservationSummarySource = ($reservationSummaryStart !== false && $reservationSummaryEnd !== false)
    ? substr($printFiles['payment'], $reservationSummaryStart, $reservationSummaryEnd - $reservationSummaryStart)
    : '';
if (str_contains($reservationSummarySource, 'receipt-balance-summary')
    || str_contains($reservationSummarySource, 'المتبقي بذمة الطالب')) {
    throw new RuntimeException('وصل حجز المقعد ما زال يكرر المتبقي بذمة الطالب مع إجمالي الدفعات المتبقية.');
}

if (str_contains($printFiles['payment'], "' دفعة / '")) {
    throw new RuntimeException('وصل حجز المقعد يعرض الدفعات المتبقية كتفصيل عدد دفعات بدلاً من المجموع فقط.');
}

fwrite(STDOUT, "PASS: private print views have non-printing back buttons.\n");
