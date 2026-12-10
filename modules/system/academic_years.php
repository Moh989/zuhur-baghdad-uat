<?php
require_once __DIR__ . '/../../core/bootstrap.php';
require_login();
require_system_administrator();
require_permission('settings.manage');

$pageTitle = 'السنوات الدراسية';
$activePage = 'system';
$breadcrumb = ['إدارة النظام', 'السنوات الدراسية'];

if (!$pdo instanceof PDO) {
    include BASE_PATH . '/includes/header.php';
    include BASE_PATH . '/includes/footer.php';
    exit;
}

function academic_year_request_data(): array
{
    $name = clean_string($_POST['name'] ?? '');
    $startDate = (string) ($_POST['start_date'] ?? '');
    $endDate = (string) ($_POST['end_date'] ?? '');
    $status = ($_POST['status'] ?? 'active') === 'inactive' ? 'inactive' : 'active';

    if ($name === '' && $startDate !== '' && $endDate !== '') {
        $name = date('Y', strtotime($startDate)) . '-' . date('Y', strtotime($endDate));
    }
    if ($name === '' || $startDate === '' || $endDate === '') {
        throw new RuntimeException('أدخل اسم السنة وتاريخ البداية والنهاية.');
    }
    if (strtotime($endDate) < strtotime($startDate)) {
        throw new RuntimeException('تاريخ نهاية السنة يجب أن يكون بعد تاريخ البداية.');
    }

    return compact('name', 'startDate', 'endDate', 'status');
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    require_csrf();
    $action = (string) ($_POST['action'] ?? '');

    try {
        if ($action === 'create_year') {
            $data = academic_year_request_data();
            $pdo->beginTransaction();
            $year = academic_year_create_or_restore(
                $pdo,
                $data['name'],
                $data['startDate'],
                $data['endDate'],
                $data['status']
            );
            $yearId = (int) $year['id'];
            student_receivables_account_id($yearId, $pdo);
            academic_year_deferred_revenue_account_id($yearId, $pdo);
            if (!empty($_POST['is_current'])) {
                academic_year_set_current($pdo, $yearId);
            }
            log_audit($pdo, 'create_academic_year', 'academic_years', $yearId, null, [
                'name' => $data['name'],
                'start_date' => $data['startDate'],
                'end_date' => $data['endDate'],
                'status' => $data['status'],
            ]);
            $pdo->commit();
            set_flash('success', 'تمت إضافة السنة الدراسية بنجاح.');
        }

        if ($action === 'update_year') {
            $yearId = (int) ($_POST['academic_year_id'] ?? 0);
            $year = fetch_one($pdo, 'SELECT * FROM academic_years WHERE id = ? AND deleted_at IS NULL', [$yearId]);
            if (!$year) {
                throw new RuntimeException('السنة الدراسية غير موجودة.');
            }
            $data = academic_year_request_data();
            if ((int) $year['is_current'] === 1 && $data['status'] !== 'active') {
                throw new RuntimeException('لا يمكن تعطيل السنة الدراسية الحالية. اختر سنة حالية أخرى أولاً.');
            }
            $pdo->beginTransaction();
            $pdo->prepare(
                'UPDATE academic_years SET name = ?, start_date = ?, end_date = ?, status = ?, updated_at = NOW() WHERE id = ?'
            )->execute([$data['name'], $data['startDate'], $data['endDate'], $data['status'], $yearId]);
            student_receivables_account_id($yearId, $pdo);
            academic_year_deferred_revenue_account_id($yearId, $pdo);
            if (!empty($_POST['is_current'])) {
                academic_year_set_current($pdo, $yearId);
            }
            log_audit($pdo, 'update_academic_year', 'academic_years', $yearId, $year, [
                'name' => $data['name'],
                'start_date' => $data['startDate'],
                'end_date' => $data['endDate'],
                'status' => $data['status'],
            ]);
            $pdo->commit();
            set_flash('success', 'تم تحديث السنة الدراسية.');
        }

        if ($action === 'set_current_year') {
            $yearId = (int) ($_POST['academic_year_id'] ?? 0);
            $oldCurrent = current_academic_year($pdo);
            $pdo->beginTransaction();
            academic_year_set_current($pdo, $yearId);
            log_audit($pdo, 'set_current_academic_year', 'academic_years', $yearId, $oldCurrent, ['academic_year_id' => $yearId]);
            $pdo->commit();
            set_flash('success', 'تم تعيين السنة الدراسية الحالية. ترحيل الطلاب يتم من صفحة طلاب السنوات السابقة.');
        }

        if ($action === 'delete_year') {
            $yearId = (int) ($_POST['academic_year_id'] ?? 0);
            $year = fetch_one($pdo, 'SELECT * FROM academic_years WHERE id = ? AND deleted_at IS NULL', [$yearId]);
            if (!$year) {
                throw new RuntimeException('السنة الدراسية غير موجودة.');
            }
            if ((int) $year['is_current'] === 1) {
                throw new RuntimeException('لا يمكن حذف السنة الدراسية الحالية. عيّن سنة أخرى أولاً.');
            }
            $relatedRows = (int) fetch_value(
                $pdo,
                "SELECT
                    (SELECT COUNT(*) FROM students WHERE academic_year_id = ? AND deleted_at IS NULL)
                    + (SELECT COUNT(*) FROM installments WHERE academic_year_id = ? AND deleted_at IS NULL)
                    + (SELECT COUNT(*) FROM student_academic_records WHERE academic_year_id = ? AND deleted_at IS NULL)",
                [$yearId, $yearId, $yearId],
                0
            );
            if ($relatedRows > 0) {
                throw new RuntimeException('لا يمكن حذف سنة مرتبطة بطلاب أو أقساط أو سجل أكاديمي. عطّلها بدلاً من ذلك.');
            }
            $pdo->prepare('UPDATE academic_years SET deleted_at = NOW(), updated_at = NOW() WHERE id = ?')->execute([$yearId]);
            log_audit($pdo, 'delete_academic_year', 'academic_years', $yearId, $year, null);
            set_flash('success', 'تم حذف السنة الدراسية منطقياً.');
        }
    } catch (Throwable $exception) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        set_flash('danger', 'تعذر حفظ السنة الدراسية: ' . safe_exception_message($exception));
    }

    redirect('modules/system/academic_years.php');
}

$editYear = null;
if (!empty($_GET['edit'])) {
    $editYear = fetch_one($pdo, 'SELECT * FROM academic_years WHERE id = ? AND deleted_at IS NULL', [(int) $_GET['edit']]);
}
$years = fetch_all(
    $pdo,
    "SELECT academic_years.*, financial_year_closures.id AS closure_id,
            financial_year_closures.closed_at, financial_year_closures.closing_voucher_id,
            (SELECT COUNT(*) FROM student_academic_records WHERE academic_year_id = academic_years.id AND deleted_at IS NULL) AS students_count,
            (SELECT COUNT(*) FROM installments WHERE academic_year_id = academic_years.id AND deleted_at IS NULL) AS installments_count
     FROM academic_years
     LEFT JOIN financial_year_closures
       ON financial_year_closures.academic_year_id = academic_years.id
      AND financial_year_closures.status = 'completed'
      AND financial_year_closures.deleted_at IS NULL
     WHERE academic_years.deleted_at IS NULL
     ORDER BY academic_years.start_date DESC"
);

include BASE_PATH . '/includes/header.php';
?>
<section class="card year-closing-callout">
    <div>
        <span class="eyebrow">للمدير فقط</span>
        <h2>إقفال السنة المالية وفتح سنة دراسية جديدة</h2>
        <p class="muted">ينشئ قيد إقفال للإيرادات والمصروفات، ويحفظ الطلاب والذمم المفتوحة ضمن السنوات السابقة.</p>
    </div>
    <a class="btn btn-primary" href="<?= url('modules/system/financial_year_closing.php') ?>">معاينة الإقفال</a>
</section>
<section class="card" id="academic-year-form">
    <div class="card-header"><h2><?= $editYear ? 'تعديل السنة الدراسية' : 'إضافة سنة دراسية' ?></h2></div>
    <form method="post" class="form-grid">
        <?= csrf_field() ?>
        <input type="hidden" name="action" value="<?= $editYear ? 'update_year' : 'create_year' ?>">
        <?php if ($editYear): ?><input type="hidden" name="academic_year_id" value="<?= e((string) $editYear['id']) ?>"><?php endif; ?>
        <label><span>اسم السنة الدراسية</span><input name="name" value="<?= e($editYear['name'] ?? '') ?>" placeholder="2026-2027" required></label>
        <label><span>تاريخ البداية</span><input type="date" name="start_date" value="<?= e($editYear['start_date'] ?? '') ?>" required></label>
        <label><span>تاريخ النهاية</span><input type="date" name="end_date" value="<?= e($editYear['end_date'] ?? '') ?>" required></label>
        <label><span>الحالة</span><select name="status"><option value="active" <?= ($editYear['status'] ?? 'active') === 'active' ? 'selected' : '' ?>>نشطة</option><option value="inactive" <?= ($editYear['status'] ?? '') === 'inactive' ? 'selected' : '' ?>>غير نشطة</option></select></label>
        <label class="field"><span><input type="checkbox" name="is_current" value="1" <?= !empty($editYear['is_current']) ? 'checked' : '' ?>> تعيين كسنة دراسية حالية</span></label>
        <div class="form-actions"><button class="btn btn-primary" type="submit"><?= $editYear ? 'حفظ التعديل' : 'إضافة السنة' ?></button><?php if ($editYear): ?><a class="btn btn-light" href="<?= url('modules/system/academic_years.php') ?>">إلغاء</a><?php endif; ?></div>
    </form>
</section>

<section class="card">
    <div class="card-header"><h2>قائمة السنوات الدراسية</h2><span class="muted">تغيير السنة الحالية لا يرحّل الطلاب تلقائياً.</span></div>
    <div class="table-responsive"><table class="table" id="academicYearsTable" data-table data-page-size="12">
        <thead><tr><th>السنة</th><th>البداية</th><th>النهاية</th><th>الحالة</th><th>الحالية</th><th>الطلاب</th><th>الأقساط</th><th>إجراءات</th></tr></thead>
        <tbody><?php foreach ($years as $year): ?><tr>
            <td><strong><?= e($year['name']) ?></strong></td><td><?= e(short_date($year['start_date'])) ?></td><td><?= e(short_date($year['end_date'])) ?></td><td><?= !empty($year['closure_id']) ? '<span class="badge badge-muted">مقفلة مالياً</span>' : status_badge($year['status']) ?></td><td><?= (int) $year['is_current'] === 1 ? '<span class="badge badge-success">الحالية</span>' : '<span class="muted">-</span>' ?></td><td><?= e((string) $year['students_count']) ?></td><td><?= e((string) $year['installments_count']) ?></td>
            <td class="table-actions"><a class="btn btn-light btn-sm" href="<?= url('modules/system/academic_years.php?edit=' . (int) $year['id'] . '#academic-year-form') ?>">تعديل</a><?php if ((int) $year['is_current'] !== 1 && $year['status'] === 'active' && empty($year['closure_id'])): ?><form method="post" class="inline-form" data-confirm="سيتم تعيين هذه السنة كسنة حالية فقط، ولن يتم ترحيل الطلاب تلقائياً."><?= csrf_field() ?><input type="hidden" name="action" value="set_current_year"><input type="hidden" name="academic_year_id" value="<?= e((string) $year['id']) ?>"><button class="btn btn-info btn-sm" type="submit">تعيين الحالية</button></form><?php endif; ?><form method="post" class="inline-form" data-confirm="سيتم حذف السنة منطقياً فقط إن لم تكن مرتبطة ببيانات."><?= csrf_field() ?><input type="hidden" name="action" value="delete_year"><input type="hidden" name="academic_year_id" value="<?= e((string) $year['id']) ?>"><button class="btn btn-danger btn-sm" type="submit">حذف</button></form></td>
        </tr><?php endforeach; ?><?php if (!$years): ?><tr><td colspan="8"><div class="empty-state">لا توجد سنوات دراسية. أضف سنة جديدة أولاً.</div></td></tr><?php endif; ?></tbody>
    </table></div><div class="pagination" data-table-pagination="academicYearsTable"></div>
</section>
<?php include BASE_PATH . '/includes/footer.php'; ?>
