<?php
declare(strict_types=1);

$basePath = dirname(__DIR__);
$installmentsPage = (string) file_get_contents($basePath . '/modules/installments/index.php');
$installmentShow = (string) file_get_contents($basePath . '/modules/installments/show.php');
$paymentsIndex = (string) file_get_contents($basePath . '/modules/payments/index.php');
$paymentPopup = (string) file_get_contents($basePath . '/includes/payment_popup.php');
$paymentCreate = (string) file_get_contents($basePath . '/modules/payments/create.php');
$paymentStore = (string) file_get_contents($basePath . '/modules/payments/store.php');

foreach (['record_installment_payment', 'id="payModal"', 'pay_installment_id'] as $legacyFlow) {
    if ($legacyFlow !== 'pay_installment_id' && (str_contains($installmentsPage, $legacyFlow) || str_contains($installmentShow, $legacyFlow))) {
        throw new RuntimeException('ما زال نموذج دفع الأقساط القديم موجوداً: ' . $legacyFlow);
    }
}
foreach ([
    'data-open-payment-popup',
    'data-installment-id=',
    "\$paymentPopupSource = 'installments'",
    "includes/payment_popup.php",
] as $feature) {
    if (!str_contains($installmentsPage, $feature)) {
        throw new RuntimeException('نافذة تسجيل دفعة القسط غير مكتملة: ' . $feature);
    }
}
if (!str_contains($installmentShow, 'data-open-payment-popup')
    || !str_contains($installmentShow, 'data-installment-id=')
    || !str_contains($installmentShow, "includes/payment_popup.php")) {
    throw new RuntimeException('صفحة تفاصيل القسط لا تفتح نافذة الدفع الموحدة داخل الصفحة.');
}

foreach ([$paymentCreate, $paymentStore] as $source) {
    foreach (["'installments.pay'", "'installments.manage'"] as $permission) {
        if (!str_contains($source, $permission)) {
            throw new RuntimeException('صلاحيات تسديد الأقساط غير مرتبطة بنموذج المدفوعات: ' . $permission);
        }
    }
}

foreach ([
    'id="paymentCreateModal"',
    'id="paymentCreatePopupBody"',
    'embed: "1"',
    'openPaymentPopup',
] as $feature) {
    if (!str_contains($paymentsIndex . $paymentPopup, $feature)) {
        throw new RuntimeException('نافذة الدفع داخل صفحة المدفوعات غير مكتملة: ' . $feature);
    }
}
if (!str_contains($paymentsIndex, 'data-open-payment-popup')) {
    throw new RuntimeException('زر تسجيل الدفعة لا يفتح النافذة الموحدة.');
}
foreach ([
    '$isEmbeddedPaymentForm',
    '$canChoosePaymentDate = is_system_administrator($currentPaymentUser)',
    'if (!$canChoosePaymentDate)',
    'if ($canChoosePaymentDate)',
    'type="date" name="payment_date"',
    "redirect('modules/payments/index.php?'",
    'name="return_to" value="<?= $fromInstallments ? \'installments\' : \'payments\' ?>"',
] as $feature) {
    if (!str_contains($paymentCreate, $feature)) {
        throw new RuntimeException('نموذج الدفع لا يعمل كنافذة منبثقة: ' . $feature);
    }
}
if (!str_contains($paymentStore, '$returnToPayments') || !str_contains($paymentStore, "'modules/payments/index.php'")) {
    throw new RuntimeException('حفظ الدفعة لا يعيد المستخدم إلى صفحة المدفوعات.');
}

foreach ([
    'preselectedInstallmentId',
    'allocations[',
    'autoAllocate',
    'id="paymentStudentSearch"',
    'ajax_search_students.php',
    'renderStudentResults',
    'id="paymentPreviousStudentCheck"',
    'طالب سنوات سابقة',
    'year_scope=',
    'id="selectedInstallmentsTotal"',
    'id="studentRequiredAmount"',
    'id="studentPaidAmount"',
    'id="studentRemainingAfter"',
    'updateAmounts',
    'name="print_after" value="1"',
    'حفظ وطباعة',
    'class="allocation-check"',
    'data-money-input',
] as $feature) {
    if (!str_contains($paymentCreate, $feature)) {
        throw new RuntimeException('نموذج الدفع الموحد يفتقد وظيفة مطلوبة: ' . $feature);
    }
}

$appJavascript = (string) file_get_contents($basePath . '/assets/js/app.js');
foreach ([
    'input[name$="_amount"]',
    'input[name^="allocations"]',
    'input[name^="monthly_salary"]',
    'input[name^="receive_amount"]',
    'input.type === "hidden"',
] as $moneySelector) {
    if (!str_contains($appJavascript, $moneySelector)) {
        throw new RuntimeException('مكوّن فواصل الآلاف لا يغطي الحقل المالي: ' . $moneySelector);
    }
}

foreach (['create_payment_transaction', "return_to'] ?? '') === 'installments'"] as $feature) {
    if (!str_contains($paymentStore, $feature)) {
        throw new RuntimeException('نافذة القسط لا تستخدم مسار المدفوعات المحاسبي الموحد: ' . $feature);
    }
}
foreach ([
    'if (is_system_administrator($currentPaymentUser))',
    "DateTimeImmutable::createFromFormat('!Y-m-d'",
    "'payment_date' => \$paymentDate",
] as $feature) {
    if (!str_contains($paymentStore, $feature)) {
        throw new RuntimeException('حماية تاريخ الدفع حسب صلاحية الادمن غير مكتملة: ' . $feature);
    }
}
if (!str_contains($paymentStore, "modules/payments/print_receipt.php?id=' . \$paymentId . '&autoprint=1")) {
    throw new RuntimeException('حفظ وطباعة لا يفتح وصل الدفعة المعتمد.');
}

fwrite(STDOUT, "PASS: installment payments use a simple popup backed by the unified accounting transaction.\n");
