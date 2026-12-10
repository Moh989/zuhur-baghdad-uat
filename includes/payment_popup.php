<?php
declare(strict_types=1);

$paymentPopupSource = ($paymentPopupSource ?? '') === 'installments' ? 'installments' : 'payments';
$paymentPopupTitle = $paymentPopupSource === 'installments' ? 'تسديد قسط' : 'تسجيل دفعة';
?>
<div class="modal-backdrop payment-create-popup-backdrop" id="paymentCreateModal">
    <div class="modal payment-create-popup" role="dialog" aria-modal="true" aria-labelledby="paymentCreateModalTitle">
        <div class="modal-header payment-create-popup-header">
            <div>
                <h2 id="paymentCreateModalTitle"><?= e($paymentPopupTitle) ?></h2>
                <p>اختر الطالب والأقساط، ثم سجل المبلغ المستلم</p>
            </div>
            <button class="close-modal" type="button" data-close-modal aria-label="إغلاق">×</button>
        </div>
        <div class="modal-body payment-create-popup-body" id="paymentCreatePopupBody">
            <div class="empty-state">جار تحميل نموذج الدفع...</div>
        </div>
    </div>
</div>
<script>
(function () {
    const modal = document.getElementById("paymentCreateModal");
    const body = document.getElementById("paymentCreatePopupBody");
    if (!modal || !body) return;

    const endpoint = <?= json_encode(url('modules/payments/create.php'), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?>;
    const source = <?= json_encode($paymentPopupSource, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?>;
    let loadedUrl = "";

    function popupParameters(overrides = {}) {
        const current = new URLSearchParams(window.location.search);
        const params = new URLSearchParams({embed: "1", source});
        const studentId = overrides.studentId || current.get("student_id") || "";
        const installmentId = overrides.installmentId || current.get("installment_id") || "";
        if (studentId) params.set("student_id", studentId);
        if (installmentId) params.set("installment_id", installmentId);
        return params;
    }

    function runEmbeddedScripts(container) {
        container.querySelectorAll("script").forEach((oldScript) => {
            const script = document.createElement("script");
            Array.from(oldScript.attributes).forEach((attribute) => {
                script.setAttribute(attribute.name, attribute.value);
            });
            script.textContent = oldScript.textContent;
            oldScript.replaceWith(script);
        });
    }

    async function openPaymentPopup(overrides = {}) {
        const requestUrl = `${endpoint}?${popupParameters(overrides).toString()}`;
        modal.classList.add("active");
        document.body.classList.add("modal-open");
        modal.querySelector(".payment-create-popup")?.scrollTo({top: 0});
        if (loadedUrl === requestUrl && body.querySelector("#paymentForm")) {
            body.querySelector("#paymentStudentSearch")?.focus();
            return;
        }

        body.innerHTML = '<div class="empty-state">جار تحميل نموذج الدفع...</div>';
        loadedUrl = requestUrl;
        try {
            const response = await fetch(requestUrl, {
                credentials: "same-origin",
                headers: {"X-Requested-With": "XMLHttpRequest"}
            });
            if (!response.ok) throw new Error("تعذر تحميل نموذج الدفع.");
            body.innerHTML = await response.text();
            runEmbeddedScripts(body);
            window.zuhurFormatMoneyInputs?.(body);
            window.setTimeout(() => body.querySelector("#paymentStudentSearch")?.focus(), 60);
        } catch (error) {
            loadedUrl = "";
            body.innerHTML = '<div class="alert alert-danger">تعذر تحميل نموذج الدفع. حاول مرة أخرى.</div>';
        }
    }

    function closePaymentPopup() {
        modal.classList.remove("active");
        document.body.classList.remove("modal-open");
    }

    document.addEventListener("click", (event) => {
        const trigger = event.target.closest("[data-open-payment-popup]");
        if (!trigger) return;
        event.preventDefault();
        trigger.closest("[data-row-menu]")?.removeAttribute("open");
        openPaymentPopup({
            studentId: trigger.dataset.studentId || "",
            installmentId: trigger.dataset.installmentId || ""
        });
    });
    modal.addEventListener("click", (event) => {
        if (event.target === modal || event.target.closest("[data-close-modal], [data-close-payment-popup]")) {
            closePaymentPopup();
        }
    });
    document.addEventListener("keydown", (event) => {
        if (event.key === "Escape" && modal.classList.contains("active")) closePaymentPopup();
    });

    function openRequestedPopup() {
        const current = new URLSearchParams(window.location.search);
        if (current.get("open_payment") === "1" || window.location.hash === "#paymentCreateModal") {
            openPaymentPopup();
        }
    }

    if (document.readyState === "loading") {
        document.addEventListener("DOMContentLoaded", openRequestedPopup, {once: true});
    } else {
        openRequestedPopup();
    }
})();
</script>
