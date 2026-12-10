<?php
require_once __DIR__ . '/../../core/bootstrap.php';
require_login();
require_any_permission(['installments.view', 'installments.manage']);

$pageTitle = 'الأقساط';
$activePage = 'installments';
$breadcrumb = ['الأقساط'];

if (!$pdo instanceof PDO) {
    include BASE_PATH . '/includes/header.php';
    include BASE_PATH . '/includes/footer.php';
    exit;
}

$currentInstallmentsUser = current_user($pdo);

// Keeps the displayed status aligned with the due date even on days without a new payment.
refresh_due_installment_statuses($pdo);

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    require_csrf();
    $action = $_POST['action'] ?? '';

    try {
        if ($action === 'reschedule_installment') {
            require_any_permission(['installments.reschedule', 'installments.manage']);
            $installment = fetch_one($pdo, "SELECT * FROM installments WHERE id = ? AND deleted_at IS NULL", [(int) $_POST['installment_id']]);
            if (!$installment || !cashbox_user_can_access_student($pdo, (int) $installment['student_id'], current_user($pdo))) {
                throw new RuntimeException('القسط غير موجود أو خارج المدارس المخصصة لك.');
            }
            $pdo->prepare("UPDATE installments SET due_date = ?, notes = CONCAT(COALESCE(notes,''), ?), updated_at = NOW() WHERE id = ?")
                ->execute([$_POST['due_date'], "\nإعادة جدولة: " . clean_string($_POST['reason'] ?? ''), (int) $_POST['installment_id']]);
            recalculate_installment($pdo, (int) $_POST['installment_id']);
            log_audit($pdo, 'reschedule', 'installments', (int) $_POST['installment_id'], $installment, ['due_date' => $_POST['due_date']]);
            set_flash('success', 'تمت إعادة جدولة القسط.');
        }

        if ($action === 'add_discount') {
            require_any_permission(['installments.discount', 'installments.manage']);
            $installment = fetch_one($pdo, "SELECT * FROM installments WHERE id = ? AND deleted_at IS NULL", [(int) $_POST['installment_id']]);
            if (!$installment) {
                throw new RuntimeException('القسط غير موجود.');
            }
            if (!cashbox_user_can_access_student($pdo, (int) $installment['student_id'], current_user($pdo))) {
                throw new RuntimeException('لا تملك صلاحية إعفاء هذا الطالب.');
            }
            if (!cashbox_user_can_access_student($pdo, (int) $installment['student_id'], current_user($pdo))) {
                throw new RuntimeException('لا تملك صلاحية إضافة تخفيض لهذا الطالب.');
            }
            $amount = min(normalize_amount($_POST['amount'] ?? 0), (float) $installment['remaining_amount']);
            if ($amount <= 0) {
                throw new RuntimeException('مبلغ التخفيض يجب أن يكون أكبر من صفر وألا يتجاوز المتبقي.');
            }
            $student = fetch_one(
                $pdo,
                "SELECT students.full_name, students.school_id
                 FROM students WHERE students.id = ? AND students.deleted_at IS NULL",
                [(int) $installment['student_id']]
            );
            if (!$student) {
                throw new RuntimeException('الطالب المرتبط بالقسط غير موجود.');
            }
            $pdo->beginTransaction();
            $discountStatement = $pdo->prepare(
                "INSERT INTO discounts (student_id, installment_id, amount, reason, approved_by, status, created_by, created_at)
                 VALUES (?, ?, ?, ?, ?, 'approved', ?, NOW())"
            );
            $discountReason = clean_string($_POST['reason'] ?? '') ?: 'تخفيض قسط';
            $discountStatement->execute([(int) $installment['student_id'], (int) $installment['id'], $amount, $discountReason, (int) $_SESSION['user_id'], (int) $_SESSION['user_id']]);
            $discountId = (int) $pdo->lastInsertId();
            $pdo->prepare("UPDATE installments SET total_amount = total_amount - ?, remaining_amount = GREATEST(remaining_amount - ?, 0), status = IF(remaining_amount - ? <= 0, 'paid', status), updated_at = NOW() WHERE id = ?")
                ->execute([$amount, $amount, $amount, (int) $installment['id']]);
            $voucherId = create_student_discount_voucher($pdo, [
                'discount_id' => $discountId,
                'student_id' => (int) $installment['student_id'],
                'student_name' => $student['full_name'],
                'school_id' => (int) $student['school_id'],
                'academic_year_id' => (int) $installment['academic_year_id'],
                'amount' => $amount,
                'reason' => $discountReason,
                'created_by' => (int) $_SESSION['user_id'],
            ]);
            log_audit($pdo, 'discount', 'installments', (int) $installment['id'], $installment, ['amount' => $amount, 'discount_id' => $discountId, 'voucher_id' => $voucherId]);
            recalculate_installment($pdo, (int) $installment['id']);
            $pdo->commit();
            set_flash('success', 'تمت إضافة الخصم وتحديث القسط.');
        }

        if ($action === 'add_exemption') {
            require_any_permission(['installments.exemption', 'installments.manage']);
            $installment = fetch_one($pdo, "SELECT * FROM installments WHERE id = ? AND deleted_at IS NULL", [(int) $_POST['installment_id']]);
            if (!$installment) {
                throw new RuntimeException('القسط غير موجود.');
            }
            $amount = ($_POST['exemption_type'] ?? 'partial') === 'full' ? (float) $installment['remaining_amount'] : min(normalize_amount($_POST['amount'] ?? 0), (float) $installment['remaining_amount']);
            if ($amount <= 0) {
                throw new RuntimeException('مبلغ الإعفاء يجب أن يكون أكبر من صفر.');
            }
            $student = fetch_one(
                $pdo,
                'SELECT full_name, school_id FROM students WHERE id = ? AND deleted_at IS NULL',
                [(int) $installment['student_id']]
            );
            if (!$student) {
                throw new RuntimeException('الطالب المرتبط بالقسط غير موجود.');
            }
            $pdo->beginTransaction();
            $pdo->prepare(
                "INSERT INTO exemptions (student_id, installment_id, amount, exemption_type, reason, approved_by, status, created_by, created_at)
                 VALUES (?, ?, ?, ?, ?, ?, 'approved', ?, NOW())"
            )->execute([(int) $installment['student_id'], (int) $installment['id'], $amount, $_POST['exemption_type'] ?? 'partial', clean_string($_POST['reason'] ?? ''), (int) $_SESSION['user_id'], (int) $_SESSION['user_id']]);
            $exemptionId = (int) $pdo->lastInsertId();
            $newStatus = ($_POST['exemption_type'] ?? 'partial') === 'full' ? 'full_exempt' : 'partial_exempt';
            $pdo->prepare("UPDATE installments SET total_amount = total_amount - ?, remaining_amount = GREATEST(remaining_amount - ?, 0), status = ?, updated_at = NOW() WHERE id = ?")
                ->execute([$amount, $amount, $newStatus, (int) $installment['id']]);
            $exemptionReason = clean_string($_POST['reason'] ?? '') ?: 'إعفاء قسط';
            $voucherId = create_student_exemption_voucher($pdo, [
                'exemption_id' => $exemptionId,
                'student_id' => (int) $installment['student_id'],
                'student_name' => $student['full_name'],
                'school_id' => (int) $student['school_id'],
                'academic_year_id' => (int) $installment['academic_year_id'],
                'amount' => $amount,
                'reason' => $exemptionReason,
                'created_by' => (int) $_SESSION['user_id'],
            ]);
            log_audit($pdo, 'exemption', 'installments', (int) $installment['id'], $installment, ['amount' => $amount, 'type' => $_POST['exemption_type'] ?? 'partial', 'exemption_id' => $exemptionId, 'voucher_id' => $voucherId]);
            recalculate_installment($pdo, (int) $installment['id']);
            $pdo->commit();
            set_flash('success', 'تمت إضافة الإعفاء وتحديث القسط.');
        }
    } catch (Throwable $exception) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        set_flash('danger', 'تعذر تنفيذ الإجراء: ' . safe_exception_message($exception));
    }

    redirect('modules/installments/index.php');
}

$canRecordInstallmentPayment = can_any(['installments.pay', 'installments.manage', 'payments.create', 'payments.manage']);

[$installmentScopeSql, $installmentScopeParams] = cashbox_scope_sql($pdo, 'students.school_id', $currentInstallmentsUser);
$conditions = ["installments.deleted_at IS NULL" . $installmentScopeSql];
$params = $installmentScopeParams;
if (!empty($_GET['q'])) {
    $conditions[] = "(students.full_name LIKE ? OR students.student_code LIKE ? OR installments.installment_code LIKE ?)";
    $term = '%' . clean_string($_GET['q']) . '%';
    array_push($params, $term, $term, $term);
}
if (!empty($_GET['installment_code'])) {
    $conditions[] = "installments.installment_code LIKE ?";
    $params[] = '%' . clean_string($_GET['installment_code']) . '%';
}
if (!empty($_GET['school_id'])) {
    $conditions[] = "students.school_id = ?";
    $params[] = (int) $_GET['school_id'];
}
if (!empty($_GET['status'])) {
    $conditions[] = "installments.status = ?";
    $params[] = $_GET['status'];
}
if (!empty($_GET['academic_year_id'])) {
    $conditions[] = "installments.academic_year_id = ?";
    $params[] = (int) $_GET['academic_year_id'];
}
if (!empty($_GET['due_from'])) {
    $conditions[] = "installments.due_date >= ?";
    $params[] = $_GET['due_from'];
}
if (!empty($_GET['due_to'])) {
    $conditions[] = "installments.due_date <= ?";
    $params[] = $_GET['due_to'];
}

$installmentsPerPage = 50;
$installmentsTotal = (int) fetch_value(
    $pdo,
    "SELECT COUNT(*)
     FROM installments
     INNER JOIN students ON students.id = installments.student_id
     WHERE " . implode(' AND ', $conditions),
    $params,
    0
);
$installmentsTotalPages = max(1, (int) ceil($installmentsTotal / $installmentsPerPage));
$installmentsCurrentPage = max(1, min((int) ($_GET['page'] ?? 1), $installmentsTotalPages));
$installmentsOffset = ($installmentsCurrentPage - 1) * $installmentsPerPage;

$installments = fetch_all(
    $pdo,
    "SELECT installments.*, students.student_code, students.full_name, schools.name AS school_name,
            classes.name AS class_name, academic_years.name AS academic_year,
            COALESCE(discount_totals.total_discount, 0) + COALESCE(exemption_totals.total_exemption, 0) AS waived_amount
     FROM installments
     INNER JOIN students ON students.id = installments.student_id
     INNER JOIN schools ON schools.id = students.school_id
     INNER JOIN classes ON classes.id = students.class_id
     INNER JOIN academic_years ON academic_years.id = installments.academic_year_id
     LEFT JOIN (
        SELECT installment_id, SUM(amount) AS total_discount
        FROM discounts
        WHERE deleted_at IS NULL AND status = 'approved'
        GROUP BY installment_id
     ) discount_totals ON discount_totals.installment_id = installments.id
     LEFT JOIN (
        SELECT installment_id, SUM(amount) AS total_exemption
        FROM exemptions
        WHERE deleted_at IS NULL AND status = 'approved'
        GROUP BY installment_id
     ) exemption_totals ON exemption_totals.installment_id = installments.id
     WHERE " . implode(' AND ', $conditions) . "
     ORDER BY installments.due_date ASC, students.full_name
     LIMIT {$installmentsPerPage} OFFSET {$installmentsOffset}",
    $params
);
$installmentOptions = $installments;

function installment_table_row(array $installment): string
{
    $status = (string) ($installment['status'] ?? '');
    $id = (int) ($installment['id'] ?? 0);

    return '<tr>'
        . '<td><strong>' . e((string) ($installment['installment_code'] ?? '-')) . '</strong></td>'
        . '<td><span class="installment-amount">' . e(money_iqd($installment['total_amount'] ?? 0)) . '</span></td>'
        . '<td><span class="installment-amount">' . e(money_iqd($installment['paid_amount'] ?? 0)) . '</span></td>'
        . '<td>' . e((string) ($installment['full_name'] ?? '-')) . '</td>'
        . '<td><span class="installment-amount">' . e(money_iqd($installment['waived_amount'] ?? 0)) . '</span></td>'
        . '<td><span class="installment-amount">' . e(money_iqd($installment['remaining_amount'] ?? 0)) . '</span></td>'
        . '<td><span class="installment-status installment-status-' . e($status ?: 'unknown') . '">' . e(installment_table_status_label($status)) . '</span></td>'
        . '<td>' . e(installment_table_date($installment['due_date'] ?? null)) . '</td>'
        . '<td class="installments-actions-cell">'
        . '<details class="row-actions" data-row-menu>'
        . '<summary aria-label="إجراءات القسط"><span></span><span></span><span></span></summary>'
        . '<div class="row-actions-menu"><a href="' . e(url('modules/installments/show.php?id=' . $id)) . '">عرض</a>'
        . (can_any(['installments.pay', 'installments.manage', 'payments.create', 'payments.manage'])
            ? '<button class="installment-payment-menu-action" type="button" data-open-payment-popup data-installment-id="' . $id . '">تسديد قسط</button>'
            : '')
        . '</div>'
        . '</details>'
        . '</td>'
        . '</tr>';
}

include BASE_PATH . '/includes/header.php';
?>
<section class="installments-board">
    <div class="installments-searchbar">
        <?php if ($canRecordInstallmentPayment): ?><button class="installments-pay-button" type="button" data-open-payment-popup>
            <span>+</span>
            تسجيل دفعة
        </button><?php endif; ?>
        <form class="installments-quick-search" method="get">
            <input type="search" name="q" value="<?= e($_GET['q'] ?? '') ?>" placeholder="ابحث باسم الطالب أو الرقم التعريفي أو رقم القسط" autocomplete="off">
            <button class="installments-search-submit" type="submit">بحث</button>
        </form>
    </div>
    <div class="installments-table-wrap">
        <table class="installments-table" id="installmentsTable">
            <thead><tr><th>الرقم التعريفي</th><th>المبلغ الكامل</th><th>المبلغ المدفوع</th><th>اسم الطالب</th><th>المبلغ المعفاء</th><th>المبلغ المتبقي</th><th>الحالة</th><th>تاريخ الاستحقاق</th><th>الإجراءات</th></tr></thead>
            <tbody>
            <?php foreach ($installments as $installment): ?>
                <?= installment_table_row($installment) ?>
            <?php endforeach; ?>
            <?php if (!$installments): ?><tr><td colspan="9"><div class="empty-state">لا توجد أقساط مطابقة.</div></td></tr><?php endif; ?>
            </tbody>
        </table>
    </div>
    <?php if ($installmentsTotalPages > 1): ?>
        <nav class="attendance-report-pagination" aria-label="صفحات الأقساط">
            <?php
            $installmentPageStart = max(1, $installmentsCurrentPage - 2);
            $installmentPageEnd = min($installmentsTotalPages, $installmentsCurrentPage + 2);
            $installmentPageNumbers = array_values(array_unique(array_filter([
                1,
                ...range($installmentPageStart, $installmentPageEnd),
                $installmentsTotalPages,
            ], static fn(int $pageNumber): bool => $pageNumber >= 1 && $pageNumber <= $installmentsTotalPages)));
            sort($installmentPageNumbers);
            ?>
            <?php foreach ($installmentPageNumbers as $pageNumber): ?>
                <?php $installmentPageQuery = array_merge($_GET, ['page' => $pageNumber]); ?>
                <a class="<?= $pageNumber === $installmentsCurrentPage ? 'active' : '' ?>" href="?<?= e(http_build_query($installmentPageQuery)) ?>"><?= e((string) $pageNumber) ?></a>
            <?php endforeach; ?>
        </nav>
    <?php endif; ?>
</section>

<?php
function installment_select(array $installments): void
{
    foreach ($installments as $item) {
        echo '<option value="' . e((string) $item['id']) . '"'
            . ' data-student-id="' . e((string) $item['student_id']) . '"'
            . ' data-student-code="' . e((string) $item['student_code']) . '"'
            . ' data-student-name="' . e((string) $item['full_name']) . '"'
            . ' data-payer-name="' . e((string) ($item['guardian_name'] ?? '')) . '"'
            . ' data-school="' . e((string) $item['school_name']) . '"'
            . ' data-class="' . e((string) $item['class_name']) . '"'
            . ' data-total="' . e((string) $item['total_amount']) . '"'
            . ' data-paid="' . e((string) $item['paid_amount']) . '"'
            . ' data-remaining="' . e((string) $item['remaining_amount']) . '"'
            . ' data-due-date="' . e((string) $item['due_date']) . '">'
            . e($item['installment_code'] . ' - ' . $item['full_name'] . ' - المتبقي ' . money_iqd($item['remaining_amount']))
            . '</option>';
    }
}
?>

<?php if (can_any(['installments.discount', 'installments.manage'])): ?><div class="modal-backdrop" id="discountModal"><div class="modal"><div class="modal-header"><h2>إضافة خصم</h2><button class="close-modal" type="button" data-close-modal>×</button></div><div class="modal-body">
    <form method="post" class="form-grid">
        <?= csrf_field() ?><input type="hidden" name="action" value="add_discount">
        <label class="full"><span>القسط</span><select name="installment_id" required><?php installment_select($installmentOptions); ?></select></label>
        <label><span>مبلغ الخصم</span><input type="text" name="amount" data-money-input inputmode="numeric" placeholder="0" required></label>
        <label class="full"><span>سبب الخصم</span><textarea name="reason" required></textarea></label>
        <div class="form-actions"><button class="btn btn-primary" type="submit">حفظ الخصم</button><button class="btn btn-light" type="button" data-close-modal>إلغاء</button></div>
    </form>
</div></div></div><?php endif; ?>

<?php if (can_any(['installments.exemption', 'installments.manage'])): ?><div class="modal-backdrop" id="exemptionModal"><div class="modal"><div class="modal-header"><h2>إضافة إعفاء</h2><button class="close-modal" type="button" data-close-modal>×</button></div><div class="modal-body">
    <form method="post" class="form-grid">
        <?= csrf_field() ?><input type="hidden" name="action" value="add_exemption">
        <label class="full"><span>القسط</span><select name="installment_id" required><?php installment_select($installmentOptions); ?></select></label>
        <label><span>نوع الإعفاء</span><select name="exemption_type"><option value="partial">جزئي</option><option value="full">كلي</option></select></label>
        <label><span>المبلغ للإعفاء الجزئي</span><input type="text" name="amount" data-money-input inputmode="numeric" value="0"></label>
        <label class="full"><span>سبب الإعفاء</span><textarea name="reason" required></textarea></label>
        <div class="form-actions"><button class="btn btn-primary" type="submit">حفظ الإعفاء</button><button class="btn btn-light" type="button" data-close-modal>إلغاء</button></div>
    </form>
</div></div></div><?php endif; ?>

<?php if (can_any(['installments.reschedule', 'installments.manage'])): ?><div class="modal-backdrop" id="scheduleModal"><div class="modal"><div class="modal-header"><h2>إعادة جدولة قسط</h2><button class="close-modal" type="button" data-close-modal>×</button></div><div class="modal-body">
    <form method="post" class="form-grid">
        <?= csrf_field() ?><input type="hidden" name="action" value="reschedule_installment">
        <label class="full"><span>القسط</span><select name="installment_id" required><?php installment_select($installmentOptions); ?></select></label>
        <label><span>تاريخ الاستحقاق الجديد</span><input type="date" name="due_date" required></label>
        <label class="full"><span>سبب إعادة الجدولة</span><textarea name="reason" required></textarea></label>
        <div class="form-actions"><button class="btn btn-primary" type="submit">حفظ الجدولة</button><button class="btn btn-light" type="button" data-close-modal>إلغاء</button></div>
    </form>
</div></div></div><?php endif; ?>
<?php if (false && $canRecordInstallmentPayment && $installmentOptions): ?>
<script>
(function () {
    const modal = document.getElementById("installmentPaymentModal");
    const form = document.getElementById("installmentPopupForm");
    const studentSelect = document.getElementById("installmentPopupStudentSelect");
    const studentId = document.getElementById("installmentPopupStudentId");
    const amount = document.getElementById("installmentPopupAmount");
    const openItems = document.getElementById("installmentPopupOpenItems");
    const payAll = document.getElementById("installmentPopupPayAll");
    const method = document.getElementById("installmentPopupMethod");
    const referenceField = document.getElementById("installmentPopupReferenceField");
    const parseMoney = (value) => window.zuhurParseMoney
        ? window.zuhurParseMoney(value)
        : Number(String(value || "0").replace(/,/g, ""));
    const installmentOptions = <?= json_encode(array_map(static fn(array $item): array => [
        'id' => (int) $item['id'],
        'student_id' => (int) $item['student_id'],
        'student_code' => (string) $item['student_code'],
        'student_name' => (string) $item['full_name'],
        'payer_name' => (string) ($item['guardian_name'] ?? ''),
        'school' => (string) $item['school_name'],
        'class' => (string) $item['class_name'],
        'installment_code' => (string) $item['installment_code'],
        'title' => (string) $item['title'],
        'status' => (string) $item['status'],
        'total' => (float) $item['total_amount'],
        'paid' => (float) $item['paid_amount'],
        'remaining' => (float) $item['remaining_amount'],
        'due_date' => (string) $item['due_date'],
        'label' => (string) ($item['installment_code'] . ' - المتبقي ' . money_iqd($item['remaining_amount'])),
    ], $installmentOptions), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;
    let activeInstallments = [];
    const formatMoney = (value) => `${Number(value || 0).toLocaleString("en-US")} د.ع`;
    const escapeHtml = (value) => String(value ?? "")
        .replace(/&/g, "&amp;")
        .replace(/</g, "&lt;")
        .replace(/>/g, "&gt;")
        .replace(/"/g, "&quot;")
        .replace(/'/g, "&#039;");

    function syncStudentSearchLabel() {
        const option = studentSelect.options[studentSelect.selectedIndex];
        const input = studentSelect.closest(".student-select-search")?.querySelector(".student-select-search-input");
        if (input) {
            input.value = option?.value ? option.textContent.trim() : "";
            input.setCustomValidity(option?.value ? "" : "اختر طالباً من القائمة.");
        }
    }

    function clearStudentSummary() {
        studentId.value = "";
        document.getElementById("installmentPopupStudent").textContent = "-";
        document.getElementById("installmentPopupStudentCode").textContent = "-";
        document.getElementById("installmentPopupSchool").textContent = "-";
        document.getElementById("installmentPopupClass").textContent = "-";
        document.getElementById("installmentPopupRemaining").textContent = "0 د.ع";
        document.getElementById("installmentPopupDueDate").textContent = "0 أقساط مفتوحة";
        document.getElementById("installmentPopupPayer").value = "";
        amount.value = "";
        amount.removeAttribute("max");
    }

    function allocateAmount() {
        let unallocated = parseMoney(amount.value);
        openItems.querySelectorAll("[data-open-installment]").forEach((row) => {
            const remaining = Number(row.dataset.remaining || 0);
            const selected = Boolean(row.querySelector("[data-installment-check]")?.checked);
            const allocated = selected ? Math.max(0, Math.min(remaining, unallocated)) : 0;
            const input = row.querySelector("input[data-allocation-input]");
            const display = row.querySelector("[data-allocation-display]");
            input.value = String(Math.floor(allocated));
            display.textContent = formatMoney(allocated);
            row.classList.toggle("is-selected", selected);
            row.classList.toggle("is-allocated", allocated > 0);
            unallocated -= allocated;
        });
    }

    function selectedRemaining() {
        return Array.from(openItems.querySelectorAll("[data-open-installment]"))
            .filter((row) => row.querySelector("[data-installment-check]")?.checked)
            .reduce((total, row) => total + Number(row.dataset.remaining || 0), 0);
    }

    function selectThrough(index) {
        const rows = Array.from(openItems.querySelectorAll("[data-open-installment]"));
        rows.forEach((row, rowIndex) => {
            const checkbox = row.querySelector("[data-installment-check]");
            if (checkbox) checkbox.checked = rowIndex <= index;
        });
        allocateAmount();
    }

    function renderStudentInstallments(preferredInstallmentId = "") {
        const selectedStudentId = studentSelect.value;
        activeInstallments = installmentOptions.filter(
            (item) => String(item.student_id) === String(selectedStudentId)
        );
        if (!activeInstallments.length) {
            clearStudentSummary();
            openItems.innerHTML = `<div class="empty-state">${
                selectedStudentId ? "لا توجد أقساط مفتوحة لهذا الطالب." : "اختر الطالب لعرض جميع الأقساط المتبقية."
            }</div>`;
            return;
        }

        const first = activeInstallments[0];
        const totalRemaining = activeInstallments.reduce((total, item) => total + Number(item.remaining || 0), 0);
        studentId.value = String(first.student_id);
        document.getElementById("installmentPopupStudent").textContent = first.student_name || "-";
        document.getElementById("installmentPopupStudentCode").textContent = first.student_code || "-";
        document.getElementById("installmentPopupSchool").textContent = first.school || "-";
        document.getElementById("installmentPopupClass").textContent = first.class || "-";
        document.getElementById("installmentPopupRemaining").textContent = formatMoney(totalRemaining);
        document.getElementById("installmentPopupDueDate").textContent =
            `${activeInstallments.length.toLocaleString("en-US")} أقساط مفتوحة`;
        document.getElementById("installmentPopupPayer").value =
            first.payer_name || `ولي أمر ${first.student_name || ""}`;
        amount.value = "";
        amount.dataset.maxAmount = String(Math.floor(totalRemaining));
        const preferredIndex = Math.max(
            0,
            activeInstallments.findIndex((item) => String(item.id) === String(preferredInstallmentId))
        );
        openItems.innerHTML = activeInstallments.map((item) => `
            <div class="installment-popup-open-row${String(item.id) === String(preferredInstallmentId) ? " is-requested" : ""}"
                 data-open-installment data-installment-id="${Number(item.id)}" data-remaining="${Number(item.remaining || 0)}">
                <div class="installment-popup-open-main">
                    <label class="installment-popup-open-check">
                        <input type="checkbox" data-installment-check>
                        <span aria-hidden="true"></span>
                        <span class="installment-popup-open-copy">
                            <strong>${escapeHtml(item.installment_code)}</strong>
                            <small>${escapeHtml(item.title || "قسط دراسي")}</small>
                        </span>
                    </label>
                </div>
                <div><span>تاريخ الاستحقاق</span><strong>${escapeHtml(item.due_date || "-")}</strong></div>
                <div><span>المتبقي</span><strong>${formatMoney(item.remaining)}</strong></div>
                <div><span>من هذه الدفعة</span><strong data-allocation-display>${formatMoney(0)}</strong></div>
                <input type="hidden" name="allocations[${Number(item.id)}]" value="0" data-allocation-input>
            </div>
        `).join("");
        selectThrough(preferredIndex);
        window.zuhurFormatMoneyInputs?.(form);
    }

    function openPopup(installmentId = "") {
        if (installmentId) {
            const installment = installmentOptions.find((item) => String(item.id) === String(installmentId));
            if (installment) {
                studentSelect.value = String(installment.student_id);
                syncStudentSearchLabel();
                renderStudentInstallments(installmentId);
            }
        } else {
            studentSelect.value = "";
            syncStudentSearchLabel();
            renderStudentInstallments();
        }
        modal.classList.add("active");
        modal.querySelector(".installment-payment-popup")?.scrollTo({top: 0});
    }

    document.querySelectorAll("[data-open-installment-payment]").forEach((button) => {
        button.addEventListener("click", () => {
            button.closest("[data-row-menu]")?.removeAttribute("open");
            openPopup(button.dataset.installmentId || "");
        });
    });
    studentSelect.addEventListener("change", () => renderStudentInstallments());
    amount.addEventListener("input", allocateAmount);
    openItems.addEventListener("change", (event) => {
        if (!event.target.matches("[data-installment-check]")) return;
        const rows = Array.from(openItems.querySelectorAll("[data-open-installment]"));
        const currentIndex = rows.indexOf(event.target.closest("[data-open-installment]"));
        if (event.target.checked) {
            rows.slice(0, currentIndex).forEach((row) => {
                row.querySelector("[data-installment-check]").checked = true;
            });
        } else {
            rows.slice(currentIndex).forEach((row) => {
                row.querySelector("[data-installment-check]").checked = false;
            });
        }
        allocateAmount();
    });
    payAll.addEventListener("click", () => {
        const totalRemaining = activeInstallments.reduce((total, item) => total + Number(item.remaining || 0), 0);
        if (totalRemaining <= 0) return;
        selectThrough(activeInstallments.length - 1);
        amount.value = Math.floor(totalRemaining).toLocaleString("en-US");
        allocateAmount();
        amount.focus();
    });
    method.addEventListener("change", () => {
        referenceField.hidden = method.value !== "bank_transfer";
    });
    form.addEventListener("submit", (event) => {
        const entered = parseMoney(amount.value);
        const totalRemaining = selectedRemaining();
        const selectedCount = openItems.querySelectorAll("[data-installment-check]:checked").length;
        const allocated = Array.from(openItems.querySelectorAll("[data-allocation-input]"))
            .reduce((total, input) => total + parseMoney(input.value), 0);
        if (!studentSelect.value || !activeInstallments.length || !selectedCount || entered <= 0 || entered > totalRemaining) {
            event.preventDefault();
            window.alert("اختر الطالب والقسط أو الأقساط، ثم أدخل مبلغاً صحيحاً لا يتجاوز المتبقي عليها.");
            return;
        }
        if (Math.abs(entered - allocated) > 0.001) {
            event.preventDefault();
            window.alert("تعذر توزيع مبلغ الدفعة على الأقساط المتبقية.");
        }
    });

    const requestedInstallmentId = "<?= e((string) $requestedPaymentInstallmentId) ?>";
    if (requestedInstallmentId && requestedInstallmentId !== "0") {
        openPopup(requestedInstallmentId);
    }
})();
</script>
<?php endif; ?>
<?php if ($canRecordInstallmentPayment): ?>
    <?php $paymentPopupSource = 'installments'; ?>
    <?php include BASE_PATH . '/includes/payment_popup.php'; ?>
<?php endif; ?>
<?php include BASE_PATH . '/includes/footer.php'; ?>
