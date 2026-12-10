<?php
require_once __DIR__ . '/../../core/bootstrap.php';
require_login();
require_any_permission(['payments.create', 'payments.manage', 'installments.pay', 'installments.manage']);

$isEmbeddedPaymentForm = ($_GET['embed'] ?? '') === '1';
if (!$isEmbeddedPaymentForm) {
    $popupQuery = ['open_payment' => '1'];
    if ((int) ($_GET['student_id'] ?? 0) > 0) {
        $popupQuery['student_id'] = (string) (int) $_GET['student_id'];
    }
    if ((int) ($_GET['installment_id'] ?? 0) > 0) {
        $popupQuery['installment_id'] = (string) (int) $_GET['installment_id'];
    }
    redirect('modules/payments/index.php?' . http_build_query($popupQuery) . '#paymentCreateModal');
}

$fromInstallments = ($_GET['source'] ?? '') === 'installments';
$pageTitle = $fromInstallments ? 'تسديد قسط' : 'تسجيل دفعة';

if (!$pdo instanceof PDO) {
    echo '<div class="alert alert-danger">تعذر تحميل نموذج الدفع بسبب تعذر الاتصال بقاعدة البيانات.</div>';
    exit;
}

$currentPaymentUser = current_user($pdo);
$canChoosePaymentReceiver = is_system_administrator($currentPaymentUser);
$canChoosePaymentDate = is_system_administrator($currentPaymentUser);
$paymentReceivers = $canChoosePaymentReceiver
    ? fetch_all(
        $pdo,
        "SELECT id, name
         FROM users
         WHERE deleted_at IS NULL AND status = 'active' AND is_hidden = 0
         ORDER BY name"
    )
    : [[
        'id' => (int) ($currentPaymentUser['id'] ?? $_SESSION['user_id'] ?? 0),
        'name' => (string) ($currentPaymentUser['name'] ?? ''),
    ]];

$selectedStudent = null;
$selectedInstallmentId = (int) ($_GET['installment_id'] ?? 0);
$selectedStudentYearScope = 'current';
$currentPaymentAcademicYear = current_academic_year($pdo);
$previousPaymentAcademicYear = payment_academic_year_for_scope($pdo, 'previous');
$futurePaymentAcademicYear = payment_academic_year_for_scope($pdo, 'future');
if ($selectedInstallmentId > 0) {
    $selectedStudent = fetch_one(
        $pdo,
        "SELECT students.id, students.student_code, students.full_name, students.guardian_name,
                schools.name AS school_name, education_stages.name AS stage_name, classes.name AS class_name,
                students.guardian_phone, academic_years.id AS installment_academic_year_id
         FROM installments
         INNER JOIN students ON students.id = installments.student_id
         INNER JOIN schools ON schools.id = students.school_id
         INNER JOIN classes ON classes.id = students.class_id
         LEFT JOIN education_stages ON education_stages.id = classes.stage_id
         INNER JOIN academic_years ON academic_years.id = installments.academic_year_id
         WHERE installments.id = ? AND installments.deleted_at IS NULL",
        [$selectedInstallmentId]
    );
    if ($selectedStudent
        && (int) ($selectedStudent['installment_academic_year_id'] ?? 0) === (int) ($previousPaymentAcademicYear['id'] ?? 0)) {
        $selectedStudentYearScope = 'previous';
    } elseif ($selectedStudent
        && (int) ($selectedStudent['installment_academic_year_id'] ?? 0) === (int) ($futurePaymentAcademicYear['id'] ?? 0)) {
        $selectedStudentYearScope = 'future';
    }
} elseif (!empty($_GET['student_id'])) {
    $selectedStudent = fetch_one(
        $pdo,
        "SELECT students.id, students.student_code, students.full_name, students.guardian_name,
                schools.name AS school_name, education_stages.name AS stage_name, classes.name AS class_name,
                students.guardian_phone
         FROM students
         INNER JOIN schools ON schools.id = students.school_id
         INNER JOIN classes ON classes.id = students.class_id
         LEFT JOIN education_stages ON education_stages.id = classes.stage_id
         WHERE students.id = ? AND students.deleted_at IS NULL",
        [(int) $_GET['student_id']]
    );
    if ($selectedStudent) {
        $openAcademicYearIds = array_map(
            'intval',
            array_column(
                fetch_all(
                    $pdo,
                    "SELECT DISTINCT academic_year_id
                     FROM installments
                     WHERE student_id = ?
                       AND deleted_at IS NULL
                       AND remaining_amount > 0.001
                       AND status NOT IN ('void', 'full_exempt')",
                    [(int) $selectedStudent['id']]
                ),
                'academic_year_id'
            )
        );
        foreach ([
            'current' => (int) ($currentPaymentAcademicYear['id'] ?? 0),
            'future' => (int) ($futurePaymentAcademicYear['id'] ?? 0),
            'previous' => (int) ($previousPaymentAcademicYear['id'] ?? 0),
        ] as $scope => $academicYearId) {
            if ($academicYearId > 0 && in_array($academicYearId, $openAcademicYearIds, true)) {
                $selectedStudentYearScope = $scope;
                break;
            }
        }
    }
}

if ($selectedStudent && !cashbox_user_can_access_student($pdo, (int) $selectedStudent['id'], $currentPaymentUser)) {
    $selectedStudent = null;
    $selectedInstallmentId = 0;
}
?>
<section class="payment-create-embedded">
    <form
        method="post"
        action="<?= url('modules/payments/store.php') ?>"
        class="payment-compact-form"
        id="paymentForm"
        novalidate
    >
        <?= csrf_field() ?>
        <input type="hidden" name="source" value="<?= $fromInstallments ? 'installments' : 'payments' ?>">
        <input type="hidden" name="return_to" value="<?= $fromInstallments ? 'installments' : 'payments' ?>">
        <input type="hidden" name="student_id" id="studentId" value="<?= e((string) ($selectedStudent['id'] ?? '')) ?>">
        <input type="hidden" name="academic_year_scope" id="paymentAcademicYearScope" value="<?= e($selectedStudentYearScope) ?>">
        <input type="hidden" name="payer_relation" value="ولي الأمر">
        <?php if (!$canChoosePaymentDate): ?>
            <input type="hidden" name="payment_date" value="<?= date('Y-m-d') ?>">
        <?php endif; ?>
        <input type="hidden" id="preselectedInstallmentId" value="<?= e((string) $selectedInstallmentId) ?>">

        <div class="payment-student-picker payment-compact-student">
            <label class="payment-compact-field payment-student-lookup">
                <span>اختر الطالب</span>
                <input
                    type="search"
                    id="paymentStudentSearch"
                    value="<?= e($selectedStudent ? ($selectedStudent['full_name'] . ' - ' . $selectedStudent['student_code']) : '') ?>"
                    placeholder="اكتب اسم الطالب أو رقمه أو الهاتف"
                    autocomplete="off"
                    required
                >
                <div class="payment-student-results" id="paymentStudentResults" role="listbox"></div>
            </label>
            <div class="payment-year-scope-options">
                <label class="payment-previous-student-check payment-compact-previous">
                    <input
                        type="checkbox"
                        id="paymentPreviousStudentCheck"
                        <?= $selectedStudentYearScope === 'previous' ? 'checked' : '' ?>
                    >
                    <span>طالب سنوات سابقة</span>
                </label>
                <label class="payment-previous-student-check payment-compact-previous">
                    <input
                        type="checkbox"
                        id="paymentFutureStudentCheck"
                        <?= $selectedStudentYearScope === 'future' ? 'checked' : '' ?>
                    >
                    <span>طالب سنة قادمة</span>
                </label>
            </div>
        </div>

        <div class="payment-selected-student" id="studentSummary" <?= $selectedStudent ? '' : 'hidden' ?>>
            <div>
                <span>الرقم التعريفي</span>
                <strong id="studentCode"><?= e($selectedStudent['student_code'] ?? '-') ?></strong>
            </div>
            <div>
                <span>المدرسة</span>
                <strong id="schoolName"><?= e($selectedStudent['school_name'] ?? '-') ?></strong>
            </div>
            <div>
                <span>الهاتف</span>
                <strong id="guardianPhone"><?= e($selectedStudent['guardian_phone'] ?? '-') ?></strong>
            </div>
        </div>

        <div class="payment-installment-picker">
            <div class="payment-installment-picker-head">
                <div>
                    <span>اختر الأقساط</span>
                    <small id="paymentStudentScopeHint">
                        <?= match ($selectedStudentYearScope) {
                            'previous' => 'الأقساط المتبقية من السنة الدراسية السابقة فقط',
                            'future' => 'الأقساط المتبقية من السنة الدراسية القادمة فقط',
                            default => 'الأقساط الشهرية المتبقية في السنة الحالية',
                        } ?>
                    </small>
                </div>
                <strong id="selectedInstallmentsTotal">المحدد: 0 د.ع</strong>
            </div>
            <div class="payment-installment-list" id="installmentsBody">
                <div class="payment-installment-empty">اختر الطالب لعرض الأقساط المتبقية بذمته.</div>
            </div>
        </div>

        <div class="payment-amount-strip" aria-live="polite">
            <div>
                <span>المبلغ اللازم دفعه</span>
                <strong id="studentRequiredAmount">0 د.ع</strong>
            </div>
            <div>
                <span>المبلغ المدفوع</span>
                <strong id="studentPaidAmount">0 د.ع</strong>
            </div>
            <div>
                <span>المبلغ المتبقي</span>
                <strong id="studentRemainingAfter">0 د.ع</strong>
            </div>
        </div>

        <div class="payment-compact-grid">
            <label class="payment-compact-field">
                <span>المبلغ المدفوع</span>
                <input
                    type="text"
                    name="total_amount"
                    id="totalAmount"
                    data-money-input
                    inputmode="numeric"
                    placeholder="0"
                    required
                >
            </label>
            <label class="payment-compact-field">
                <span>الصف</span>
                <input
                    type="text"
                    id="stageClass"
                    value="<?= e(student_grade_label($selectedStudent['class_name'] ?? null, $selectedStudent['stage_name'] ?? null)) ?>"
                    placeholder="تظهر تلقائياً"
                    readonly
                >
            </label>
            <label class="payment-compact-field">
                <span>اسم الدافع</span>
                <input
                    type="text"
                    name="payer_name"
                    id="payerName"
                    value="<?= e($selectedStudent['guardian_name'] ?? '') ?>"
                    placeholder="اسم الدافع"
                    required
                >
            </label>
            <label class="payment-compact-field">
                <span>الموظف المستلم</span>
                <select name="received_by_user_id" required>
                    <?php foreach ($paymentReceivers as $receiver): ?>
                        <option
                            value="<?= e((string) $receiver['id']) ?>"
                            <?= (int) $receiver['id'] === (int) ($_SESSION['user_id'] ?? 0) ? 'selected' : '' ?>
                        ><?= e((string) $receiver['name']) ?></option>
                    <?php endforeach; ?>
                </select>
            </label>
            <?php if ($canChoosePaymentDate): ?>
                <label class="payment-compact-field">
                    <span>تاريخ الدفع</span>
                    <input type="date" name="payment_date" value="<?= date('Y-m-d') ?>" required>
                </label>
            <?php endif; ?>
            <label class="payment-compact-field <?= $canChoosePaymentDate ? '' : 'payment-method-field' ?>">
                <span>طريقة الدفع</span>
                <select name="payment_method" id="paymentMethod" required>
                    <option value="cash">نقدي</option>
                    <option value="bank_transfer">دفع إلكتروني</option>
                </select>
            </label>
            <label class="payment-compact-field" id="referenceField" hidden>
                <span>رقم العملية الإلكترونية</span>
                <input type="text" name="reference_number" placeholder="اختياري">
            </label>
            <label class="payment-compact-field payment-notes-field">
                <span>ملاحظات</span>
                <textarea name="notes" rows="3" placeholder="أدخل الملاحظات عند الحاجة"></textarea>
            </label>
        </div>

        <p class="payment-form-message" id="paymentFormMessage" aria-live="polite"></p>

        <div class="payment-compact-actions">
            <button class="btn btn-primary" type="submit">حفظ</button>
            <?php if (can_any(['payments.print', 'payments.manage'])): ?>
                <button class="btn btn-outline-primary" type="submit" name="print_after" value="1">حفظ وطباعة</button>
            <?php endif; ?>
            <button class="btn btn-light" type="button" data-close-payment-popup>إلغاء</button>
        </div>
    </form>
</section>

<script>
(function () {
    const rootUrl = "<?= url('') ?>";
    const studentSearch = document.getElementById("paymentStudentSearch");
    const studentResults = document.getElementById("paymentStudentResults");
    const studentId = document.getElementById("studentId");
    const summary = document.getElementById("studentSummary");
    const totalAmount = document.getElementById("totalAmount");
    const installmentsBody = document.getElementById("installmentsBody");
    const selectedInstallmentId = document.getElementById("preselectedInstallmentId").value;
    const referenceField = document.getElementById("referenceField");
    const paymentMethod = document.getElementById("paymentMethod");
    const paymentForm = document.getElementById("paymentForm");
    const previousStudentCheck = document.getElementById("paymentPreviousStudentCheck");
    const futureStudentCheck = document.getElementById("paymentFutureStudentCheck");
    const academicYearScope = document.getElementById("paymentAcademicYearScope");
    const studentScopeHint = document.getElementById("paymentStudentScopeHint");
    const selectedInstallmentsTotal = document.getElementById("selectedInstallmentsTotal");
    const requiredAmount = document.getElementById("studentRequiredAmount");
    const paidAmount = document.getElementById("studentPaidAmount");
    const remainingAfter = document.getElementById("studentRemainingAfter");
    const formMessage = document.getElementById("paymentFormMessage");
    const parseMoney = (value) => window.zuhurParseMoney
        ? window.zuhurParseMoney(value)
        : Number(String(value || "0").replace(/,/g, ""));
    const formatMoney = (value) => `${Math.max(0, Math.floor(Number(value || 0))).toLocaleString("en-US")} د.ع`;
    let studentSearchTimer = 0;
    let studentSearchItems = [];
    let activeInstallments = [];
    let studentYearScope = "<?= e($selectedStudentYearScope) ?>";
    let searchRequest = null;
    let installmentRequest = null;

    function escapeHtml(value) {
        const div = document.createElement("div");
        div.textContent = value == null ? "" : String(value);
        return div.innerHTML;
    }

    function showMessage(message = "", type = "") {
        formMessage.textContent = message;
        formMessage.className = `payment-form-message${type ? ` is-${type}` : ""}`;
    }

    function scopeHint(scope) {
        if (scope === "previous") return "الأقساط المتبقية من السنة الدراسية السابقة فقط";
        if (scope === "future") return "الأقساط المتبقية من السنة الدراسية القادمة فقط";
        return "الأقساط الشهرية المتبقية في السنة الحالية";
    }

    function totalStudentRemaining() {
        return activeInstallments.reduce((total, item) => total + Number(item.remaining_amount || 0), 0);
    }

    function selectedRemaining() {
        return Array.from(installmentsBody.querySelectorAll("[data-installment-row]"))
            .filter((row) => row.querySelector(".allocation-check")?.checked)
            .reduce((total, row) => total + Number(row.dataset.remaining || 0), 0);
    }

    function allocatedTotal() {
        return Array.from(installmentsBody.querySelectorAll(".allocation-input"))
            .reduce((total, input) => total + parseMoney(input.value), 0);
    }

    function updateAmounts() {
        const required = totalStudentRemaining();
        const paid = parseMoney(totalAmount.value);
        const selected = selectedRemaining();
        requiredAmount.textContent = formatMoney(required);
        paidAmount.textContent = formatMoney(paid);
        remainingAfter.textContent = formatMoney(Math.max(required - paid, 0));
        selectedInstallmentsTotal.textContent = `المحدد: ${formatMoney(selected)}`;

        if (paid > required + 0.001) {
            showMessage("المبلغ المدفوع أكبر من إجمالي المبلغ المتبقي على الطالب.", "danger");
        } else if (paid > selected + 0.001) {
            showMessage("حدد أقساطاً تغطي كامل المبلغ المدفوع.", "danger");
        } else {
            showMessage("");
        }
    }

    function autoAllocate() {
        let unallocated = parseMoney(totalAmount.value);
        installmentsBody.querySelectorAll("[data-installment-row]").forEach((row) => {
            const checked = row.querySelector(".allocation-check")?.checked;
            const remaining = Number(row.dataset.remaining || 0);
            const value = checked ? Math.min(remaining, Math.max(unallocated, 0)) : 0;
            const input = row.querySelector(".allocation-input");
            input.value = value > 0 ? String(Math.floor(value)) : "0";
            row.classList.toggle("is-selected", Boolean(checked));
            row.classList.toggle("is-funded", value > 0);
            unallocated -= value;
        });
        updateAmounts();
    }

    function resetStudentSelection() {
        studentId.value = "";
        summary.hidden = true;
        activeInstallments = [];
        totalAmount.value = "";
        document.getElementById("payerName").value = "";
        document.getElementById("stageClass").value = "";
        installmentsBody.innerHTML = '<div class="payment-installment-empty">اختر الطالب لعرض الأقساط المتبقية بذمته.</div>';
        updateAmounts();
    }

    function selectStudent(item) {
        studentId.value = item.student_id;
        studentSearch.value = `${item.student_name} - ${item.student_code}`;
        studentSearch.setCustomValidity("");
        studentResults.classList.remove("active");
        document.getElementById("studentCode").textContent = item.student_code || "-";
        document.getElementById("guardianPhone").textContent = item.guardian_phone || "-";
        document.getElementById("schoolName").textContent = item.school || "-";
        document.getElementById("stageClass").value = [item.stage, item.class].filter(Boolean).join(" / ");
        document.getElementById("payerName").value = item.guardian_name || `ولي أمر ${item.student_name || ""}`;
        summary.hidden = false;
        totalAmount.value = "";
        loadInstallments(item.student_id);
    }

    function renderStudentResults(items) {
        studentSearchItems = items;
        studentResults.innerHTML = items.length
            ? items.map((item, index) => `
                <button type="button" class="payment-student-result" data-student-result="${index}">
                    <strong>${escapeHtml(item.student_name)}</strong>
                    <span>${escapeHtml(item.student_code)} · ${escapeHtml(item.guardian_phone || "-")}</span>
                    <small>${escapeHtml(item.school || "-")} · ${escapeHtml(item.class || "-")}${
                        studentYearScope === "previous"
                            ? " · سنوات سابقة"
                            : (studentYearScope === "future" ? " · سنة قادمة" : "")
                    }</small>
                </button>
            `).join("")
            : '<span class="student-select-search-empty">لا توجد أسماء مطابقة لها أقساط متبقية.</span>';
        studentResults.classList.add("active");
    }

    function selectThrough(index) {
        const rows = Array.from(installmentsBody.querySelectorAll("[data-installment-row]"));
        rows.forEach((row, rowIndex) => {
            row.querySelector(".allocation-check").checked = rowIndex <= index;
        });
        autoAllocate();
    }

    function renderInstallments(items) {
        activeInstallments = items;
        if (!items.length) {
            installmentsBody.innerHTML = '<div class="payment-installment-empty">لا توجد أقساط متبقية لهذا الطالب ضمن النطاق المحدد.</div>';
            updateAmounts();
            return;
        }

        installmentsBody.innerHTML = items.map((item) => `
            <label
                class="payment-installment-option"
                data-installment-row
                data-installment-id="${Number(item.installment_id)}"
                data-remaining="${Number(item.remaining_amount || 0)}"
            >
                <input type="checkbox" class="allocation-check">
                <span class="payment-installment-check" aria-hidden="true"></span>
                <span class="payment-installment-copy">
                    <strong>${escapeHtml(item.description || "قسط دراسي")}</strong>
                    <small>${escapeHtml(item.installment_code)} · استحقاق ${escapeHtml(item.due_date || "-")}</small>
                </span>
                <strong class="payment-installment-amount">${formatMoney(item.remaining_amount)}</strong>
                <input
                    type="hidden"
                    class="allocation-input"
                    name="allocations[${Number(item.installment_id)}]"
                    value="0"
                >
            </label>
        `).join("");

        const preferredIndex = selectedInstallmentId
            ? Math.max(0, items.findIndex((item) => String(item.installment_id) === selectedInstallmentId))
            : 0;
        selectThrough(preferredIndex);
    }

    function loadInstallments(id) {
        installmentRequest?.abort();
        installmentRequest = new AbortController();
        activeInstallments = [];
        installmentsBody.innerHTML = '<div class="payment-installment-empty is-loading">جار تحميل الأقساط...</div>';
        updateAmounts();
        fetch(
            `${rootUrl}modules/payments/ajax_get_student_installments.php?student_id=${encodeURIComponent(id)}&year_scope=${encodeURIComponent(studentYearScope)}`,
            {signal: installmentRequest.signal, credentials: "same-origin"}
        )
            .then((response) => response.json())
            .then((data) => renderInstallments(data.items || []))
            .catch((error) => {
                if (error.name === "AbortError") return;
                installmentsBody.innerHTML = '<div class="payment-installment-empty is-error">تعذر تحميل الأقساط.</div>';
                updateAmounts();
            });
    }

    paymentMethod.addEventListener("change", () => {
        referenceField.hidden = paymentMethod.value !== "bank_transfer";
    });

    function changeStudentYearScope(scope) {
        studentYearScope = scope;
        academicYearScope.value = studentYearScope;
        studentScopeHint.textContent = scopeHint(studentYearScope);
        studentSearch.value = "";
        totalAmount.value = "";
        resetStudentSelection();
        studentResults.classList.remove("active");
        studentSearch.focus();
    }

    previousStudentCheck.addEventListener("change", () => {
        if (previousStudentCheck.checked) {
            futureStudentCheck.checked = false;
            changeStudentYearScope("previous");
            return;
        }
        changeStudentYearScope(futureStudentCheck.checked ? "future" : "current");
    });

    futureStudentCheck.addEventListener("change", () => {
        if (futureStudentCheck.checked) {
            previousStudentCheck.checked = false;
            changeStudentYearScope("future");
            return;
        }
        changeStudentYearScope(previousStudentCheck.checked ? "previous" : "current");
    });

    studentSearch.addEventListener("input", () => {
        resetStudentSelection();
        studentSearch.setCustomValidity("اختر طالباً من نتائج البحث.");
        window.clearTimeout(studentSearchTimer);
        const query = studentSearch.value.trim();
        if (query.length < 2) {
            studentResults.classList.remove("active");
            return;
        }
        studentSearchTimer = window.setTimeout(() => {
            searchRequest?.abort();
            searchRequest = new AbortController();
            studentResults.innerHTML = '<span class="student-select-search-empty">جار البحث...</span>';
            studentResults.classList.add("active");
            fetch(
                `${rootUrl}modules/payments/ajax_search_students.php?q=${encodeURIComponent(query)}&open_installments=1&year_scope=${encodeURIComponent(studentYearScope)}`,
                {signal: searchRequest.signal, credentials: "same-origin"}
            )
                .then((response) => response.json())
                .then((data) => renderStudentResults(data.items || []))
                .catch((error) => {
                    if (error.name !== "AbortError") renderStudentResults([]);
                });
        }, 220);
    });
    studentResults.addEventListener("mousedown", (event) => {
        const button = event.target.closest("[data-student-result]");
        if (!button) return;
        event.preventDefault();
        const item = studentSearchItems[Number(button.dataset.studentResult)];
        if (item) selectStudent(item);
    });
    document.addEventListener("click", (event) => {
        if (!event.target.closest(".payment-student-lookup")) {
            studentResults.classList.remove("active");
        }
    });

    totalAmount.addEventListener("input", autoAllocate);
    installmentsBody.addEventListener("change", (event) => {
        if (!event.target.classList.contains("allocation-check")) return;
        const rows = Array.from(installmentsBody.querySelectorAll("[data-installment-row]"));
        const currentIndex = rows.indexOf(event.target.closest("[data-installment-row]"));
        if (event.target.checked) {
            rows.slice(0, currentIndex).forEach((row) => {
                row.querySelector(".allocation-check").checked = true;
            });
        } else {
            rows.slice(currentIndex).forEach((row) => {
                row.querySelector(".allocation-check").checked = false;
            });
        }
        autoAllocate();
    });

    paymentForm.addEventListener("submit", (event) => {
        const paid = parseMoney(totalAmount.value);
        const required = totalStudentRemaining();
        const selected = selectedRemaining();
        const allocated = allocatedTotal();
        if (!studentId.value) {
            event.preventDefault();
            studentSearch.setCustomValidity("اختر طالباً من نتائج البحث.");
            studentSearch.reportValidity();
            return;
        }
        if (!activeInstallments.length || selected <= 0) {
            event.preventDefault();
            showMessage("اختر قسطاً واحداً على الأقل.", "danger");
            return;
        }
        if (paid <= 0 || paid > required + 0.001 || paid > selected + 0.001) {
            event.preventDefault();
            showMessage("أدخل مبلغاً صحيحاً لا يتجاوز الأقساط المحددة والمتبقي على الطالب.", "danger");
            totalAmount.focus();
            return;
        }
        if (Math.abs(paid - allocated) > 0.001) {
            event.preventDefault();
            autoAllocate();
            showMessage("تحقق من توزيع المبلغ على الأقساط المحددة.", "danger");
            return;
        }
        if (!paymentForm.checkValidity()) {
            event.preventDefault();
            paymentForm.reportValidity();
            return;
        }
        if (event.submitter?.name === "print_after") {
            const printAfter = document.createElement("input");
            printAfter.type = "hidden";
            printAfter.name = "print_after";
            printAfter.value = "1";
            paymentForm.appendChild(printAfter);
        }
        paymentForm.querySelectorAll('button[type="submit"]').forEach((button) => {
            button.disabled = true;
        });
        showMessage("جار حفظ الدفعة وإنشاء الوصل...", "success");
    });

    <?php if ($selectedStudent): ?>
        loadInstallments(<?= (int) $selectedStudent['id'] ?>);
    <?php else: ?>
        updateAmounts();
    <?php endif; ?>
})();
</script>
