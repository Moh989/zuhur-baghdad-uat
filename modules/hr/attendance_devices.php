<?php
require_once __DIR__ . '/../../core/bootstrap.php';
require_login();
require_system_administrator();
require_permission('hr.attendance');

$pageTitle = 'إعدادات البصمة';
$activePage = 'system';
$breadcrumb = ['إدارة النظام', 'إعدادات البصمة'];

if (!$pdo instanceof PDO) {
    include BASE_PATH . '/includes/header.php';
    include BASE_PATH . '/includes/footer.php';
    exit;
}
attendance_ensure_schema($pdo);

$deviceGroup = static function (mixed $value): string {
    $value = strtolower(trim((string) $value));
    return in_array($value, ['drivers', 'staff', 'all'], true) ? $value : 'all';
};
$deviceCode = static function (mixed $value): string {
    $code = strtoupper(trim((string) $value));
    if (!preg_match('/^[A-Z0-9_-]{2,80}$/', $code)) {
        throw new RuntimeException('رمز الجهاز يجب أن يكون إنجليزياً ويحتوي على أحرف أو أرقام أو - أو _.');
    }
    return $code;
};
$createDevice = static function (
    PDO $pdo,
    string $name,
    string $code,
    ?int $buildingId,
    string $group,
    ?string $allowedIp,
    int $userId
): array {
    if ($name === '') {
        throw new RuntimeException('اسم جهاز البصمة مطلوب.');
    }
    if ((int) fetch_value($pdo, 'SELECT COUNT(*) FROM attendance_devices WHERE device_code=? AND deleted_at IS NULL', [$code], 0) > 0) {
        throw new RuntimeException('رمز الجهاز ' . $code . ' مستخدم مسبقاً.');
    }
    $token = 'zb_att_' . bin2hex(random_bytes(32));
    $pdo->prepare(
        "INSERT INTO attendance_devices
         (name,device_code,token_hash,building_id,employee_group,allowed_ip,timezone,status,created_by,created_at)
         VALUES (?,?,?,?,?,?,'Asia/Baghdad','active',?,NOW())"
    )->execute([$name, $code, hash('sha256', $token), $buildingId, $group, $allowedIp, $userId]);
    return [
        'id' => (int) $pdo->lastInsertId(),
        'token' => $token,
        'device_code' => $code,
        'name' => $name,
        'building_id' => $buildingId,
        'employee_group' => $group,
    ];
};

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    require_csrf();
    try {
        $action = clean_string($_POST['action'] ?? '');
        if ($action === 'create_device') {
            $name = clean_string($_POST['name'] ?? '');
            $code = $deviceCode($_POST['device_code'] ?? '');
            $buildingId = max(0, (int) ($_POST['building_id'] ?? 0)) ?: null;
            $group = $deviceGroup($_POST['employee_group'] ?? 'all');
            $allowedIp = trim((string) ($_POST['allowed_ip'] ?? ''));
            if ($allowedIp !== '' && filter_var($allowedIp, FILTER_VALIDATE_IP) === false) {
                throw new RuntimeException('عنوان IP المسموح غير صحيح.');
            }
            if ($buildingId !== null && (int) fetch_value($pdo, 'SELECT COUNT(*) FROM attendance_buildings WHERE id=? AND deleted_at IS NULL', [$buildingId], 0) !== 1) {
                throw new RuntimeException('المبنى المحدد غير موجود.');
            }
            $created = $createDevice($pdo, $name, $code, $buildingId, $group, $allowedIp ?: null, (int) $_SESSION['user_id']);
            log_audit($pdo, 'create_attendance_device', 'attendance_devices', $created['id'], null, [
                'name' => $name,
                'device_code' => $code,
                'building_id' => $buildingId,
                'employee_group' => $group,
                'allowed_ip' => $allowedIp ?: null,
            ]);
            $_SESSION['attendance_device_tokens_once'] = [$created];
            set_flash('success', 'تم إنشاء الجهاز. انسخ Token الآن لأنه لن يظهر مرة أخرى.');
        } elseif ($action === 'create_four_device_topology') {
            $buildingNames = [
                1 => clean_string($_POST['building_1_name'] ?? ''),
                2 => clean_string($_POST['building_2_name'] ?? ''),
            ];
            if ($buildingNames[1] === '' || $buildingNames[2] === '') {
                throw new RuntimeException('اكتب اسم المبنى الأول واسم المبنى الثاني.');
            }
            $codes = [
                'b1_drivers' => $deviceCode($_POST['b1_drivers_code'] ?? ''),
                'b1_staff' => $deviceCode($_POST['b1_staff_code'] ?? ''),
                'b2_drivers' => $deviceCode($_POST['b2_drivers_code'] ?? ''),
                'b2_staff' => $deviceCode($_POST['b2_staff_code'] ?? ''),
            ];
            if (count(array_unique($codes)) !== 4) {
                throw new RuntimeException('يجب أن يكون لكل جهاز رمز مختلف.');
            }

            $pdo->beginTransaction();
            try {
                $buildingIds = [];
                foreach ($buildingNames as $number => $buildingName) {
                    $buildingCode = 'BUILDING-' . $number;
                    $building = fetch_one($pdo, 'SELECT * FROM attendance_buildings WHERE building_code=? LIMIT 1', [$buildingCode]);
                    if ($building) {
                        $pdo->prepare("UPDATE attendance_buildings SET name=?,status='active',deleted_at=NULL,updated_at=NOW() WHERE id=?")
                            ->execute([$buildingName, (int) $building['id']]);
                        $buildingIds[$number] = (int) $building['id'];
                    } else {
                        $pdo->prepare("INSERT INTO attendance_buildings (name,building_code,status,created_by,created_at) VALUES (?,?,'active',?,NOW())")
                            ->execute([$buildingName, $buildingCode, (int) $_SESSION['user_id']]);
                        $buildingIds[$number] = (int) $pdo->lastInsertId();
                    }
                }
                $definitions = [
                    ['key' => 'b1_drivers', 'building' => 1, 'group' => 'drivers', 'name' => 'جهاز السواق - ' . $buildingNames[1]],
                    ['key' => 'b1_staff', 'building' => 1, 'group' => 'staff', 'name' => 'جهاز الموظفين - ' . $buildingNames[1]],
                    ['key' => 'b2_drivers', 'building' => 2, 'group' => 'drivers', 'name' => 'جهاز السواق - ' . $buildingNames[2]],
                    ['key' => 'b2_staff', 'building' => 2, 'group' => 'staff', 'name' => 'جهاز الموظفين - ' . $buildingNames[2]],
                ];
                $createdDevices = [];
                foreach ($definitions as $definition) {
                    $createdDevices[] = $createDevice(
                        $pdo,
                        $definition['name'],
                        $codes[$definition['key']],
                        $buildingIds[$definition['building']],
                        $definition['group'],
                        null,
                        (int) $_SESSION['user_id']
                    );
                }
                log_audit($pdo, 'create_attendance_topology', 'attendance_devices', null, null, [
                    'buildings' => $buildingNames,
                    'devices' => array_map(static fn(array $device): array => [
                        'id' => $device['id'],
                        'device_code' => $device['device_code'],
                        'employee_group' => $device['employee_group'],
                    ], $createdDevices),
                ]);
                $pdo->commit();
                $_SESSION['attendance_device_tokens_once'] = $createdDevices;
                set_flash('success', 'تم إنشاء المبنيين والأجهزة الأربعة. نزّل ملف الربط الموحد الآن لأن Tokens لن تظهر مرة أخرى.');
            } catch (Throwable $topologyException) {
                if ($pdo->inTransaction()) {
                    $pdo->rollBack();
                }
                throw $topologyException;
            }
        } elseif ($action === 'rotate_token') {
            $deviceId = (int) ($_POST['device_id'] ?? 0);
            $device = fetch_one($pdo, 'SELECT * FROM attendance_devices WHERE id=? AND deleted_at IS NULL', [$deviceId]);
            if (!$device) {
                throw new RuntimeException('الجهاز غير موجود.');
            }
            $token = 'zb_att_' . bin2hex(random_bytes(32));
            $pdo->prepare('UPDATE attendance_devices SET token_hash=?,updated_at=NOW() WHERE id=?')->execute([hash('sha256', $token), $deviceId]);
            log_audit($pdo, 'rotate_attendance_device_token', 'attendance_devices', $deviceId, ['token_rotated' => false], ['token_rotated' => true]);
            $_SESSION['attendance_device_tokens_once'] = [[
                'token' => $token,
                'device_code' => $device['device_code'],
                'name' => $device['name'],
                'building_id' => $device['building_id'] ?? null,
                'employee_group' => $device['employee_group'] ?? 'all',
            ]];
            set_flash('success', 'تم إلغاء Token السابق وإنشاء Token جديد.');
        } elseif ($action === 'toggle_device') {
            $deviceId = (int) ($_POST['device_id'] ?? 0);
            $device = fetch_one($pdo, 'SELECT * FROM attendance_devices WHERE id=? AND deleted_at IS NULL', [$deviceId]);
            if (!$device) {
                throw new RuntimeException('الجهاز غير موجود.');
            }
            $status = $device['status'] === 'active' ? 'inactive' : 'active';
            $pdo->prepare('UPDATE attendance_devices SET status=?,updated_at=NOW() WHERE id=?')->execute([$status, $deviceId]);
            log_audit($pdo, 'toggle_attendance_device', 'attendance_devices', $deviceId, ['status' => $device['status']], ['status' => $status]);
            set_flash('success', $status === 'active' ? 'تم تفعيل الجهاز.' : 'تم إيقاف الجهاز ومنع اتصاله بالـAPI.');
        } elseif ($action === 'delete_device') {
            $deviceId = (int) ($_POST['device_id'] ?? 0);
            if ($deviceId <= 0) {
                throw new RuntimeException('الجهاز المحدد غير صالح.');
            }

            $pdo->beginTransaction();
            try {
                $device = fetch_one(
                    $pdo,
                    'SELECT * FROM attendance_devices WHERE id=? AND deleted_at IS NULL FOR UPDATE',
                    [$deviceId]
                );
                if (!$device) {
                    throw new RuntimeException('الجهاز غير موجود أو تم حذفه مسبقاً.');
                }

                $eventsCount = (int) fetch_value(
                    $pdo,
                    'SELECT COUNT(*) FROM attendance_raw_events WHERE device_id=?',
                    [$deviceId],
                    0
                );
                $pdo->prepare('DELETE FROM attendance_raw_events WHERE device_id=?')->execute([$deviceId]);
                $pdo->prepare('DELETE FROM attendance_devices WHERE id=?')->execute([$deviceId]);

                log_audit($pdo, 'delete_attendance_device_permanently', 'attendance_devices', $deviceId, [
                    'name' => $device['name'],
                    'device_code' => $device['device_code'],
                    'status' => $device['status'],
                    'events_count' => $eventsCount,
                ], [
                    'deleted_permanently' => true,
                    'deleted_events_count' => $eventsCount,
                ]);
                $pdo->commit();
                set_flash('success', 'تم حذف الجهاز نهائياً وحذف ' . $eventsCount . ' من سجلات الاستقبال التابعة له.');
            } catch (Throwable $deleteException) {
                if ($pdo->inTransaction()) {
                    $pdo->rollBack();
                }
                throw $deleteException;
            }
        } elseif ($action === 'retry_rejected') {
            $pdo->prepare("UPDATE attendance_raw_events SET processing_status='pending',error_message=NULL,processed_at=NULL,updated_at=NOW() WHERE processing_status='rejected'")->execute();
            $result = attendance_process_pending($pdo, 5000);
            set_flash('success', 'تمت إعادة المطابقة: ' . (int) $result['processed'] . ' معالجة، ' . (int) $result['rejected'] . ' تحتاج مراجعة.');
        } elseif ($action === 'process_pending') {
            $result = attendance_process_pending($pdo, 5000);
            set_flash('success', 'اكتملت المعالجة: ' . (int) $result['processed'] . ' معالجة، ' . (int) $result['rejected'] . ' غير مطابقة.');
        }
    } catch (Throwable $exception) {
        set_flash('danger', 'تعذر تنفيذ العملية: ' . safe_exception_message($exception));
    }
    redirect('modules/hr/attendance_devices.php');
}

$issuedTokens = $_SESSION['attendance_device_tokens_once'] ?? [];
unset($_SESSION['attendance_device_tokens_once'], $_SESSION['attendance_device_token_once']);
$buildings = fetch_all(
    $pdo,
    "SELECT * FROM attendance_buildings WHERE deleted_at IS NULL ORDER BY id"
);
$devices = fetch_all(
    $pdo,
    "SELECT attendance_devices.*,attendance_buildings.name AS building_name,
            (SELECT COUNT(*) FROM attendance_raw_events WHERE device_id=attendance_devices.id AND processing_status='pending') pending_count,
            (SELECT COUNT(*) FROM attendance_raw_events WHERE device_id=attendance_devices.id AND processing_status='processed') processed_count,
            (SELECT COUNT(*) FROM attendance_raw_events WHERE device_id=attendance_devices.id AND processing_status='rejected') rejected_count
     FROM attendance_devices
     LEFT JOIN attendance_buildings ON attendance_buildings.id=attendance_devices.building_id
     WHERE attendance_devices.deleted_at IS NULL
     ORDER BY attendance_devices.status,attendance_devices.name"
);
$latestEvents = fetch_all(
    $pdo,
    "SELECT attendance_raw_events.*,attendance_devices.name device_name,attendance_devices.employee_group,
            attendance_buildings.name building_name,employees.full_name employee_name
     FROM attendance_raw_events
     INNER JOIN attendance_devices ON attendance_devices.id=attendance_raw_events.device_id
     LEFT JOIN attendance_buildings ON attendance_buildings.id=attendance_devices.building_id
     LEFT JOIN employees ON employees.id=attendance_raw_events.employee_id
     ORDER BY attendance_raw_events.id DESC LIMIT 40"
);
	$stats = fetch_one(
	    $pdo,
	    "SELECT COUNT(*) total,
	            SUM(CASE WHEN processing_status='pending' THEN 1 ELSE 0 END) pending_count,
	            SUM(CASE WHEN processing_status='processed' THEN 1 ELSE 0 END) processed_count,
	            SUM(CASE WHEN processing_status='rejected' THEN 1 ELSE 0 END) rejected_count
	     FROM attendance_raw_events"
	) ?: [];
$apiUrl = app_absolute_url('api/v1/attendance/events.php');
$pingUrl = app_absolute_url('api/v1/attendance/ping.php');
$cronToken = attendance_cron_token($pdo);
$cronUrl = app_absolute_url('cron/process_attendance.php?token=' . rawurlencode($cronToken));
$cronCommand = '/usr/local/bin/php ' . BASE_PATH . '/cron/process_attendance.php';
$issuedConfig = $issuedTokens ? [
    'api_url' => $apiUrl,
    'timeout_seconds' => 45,
    'sources' => array_map(static fn(array $device): array => [
        'name' => $device['name'],
        'device_code' => $device['device_code'],
        'token' => $device['token'],
        'outbox_directory' => 'outbox/' . $device['device_code'],
        'archive_directory' => 'archive/' . $device['device_code'],
    ], $issuedTokens),
] : null;
$issuedConfigBase64 = $issuedConfig ? base64_encode((string) json_encode($issuedConfig, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT)) : '';

include BASE_PATH . '/includes/header.php';
?>
<?php if ($issuedTokens): ?>
<section class="attendance-token-reveal attendance-token-bundle">
    <div>
        <span>بيانات ربط جديدة — تظهر مرة واحدة</span>
        <h2><?= count($issuedTokens) > 1 ? 'تم تجهيز الربط الموحد للأجهزة الأربعة' : e($issuedTokens[0]['name']) ?></h2>
        <p>نزّل ملف الإعداد واحفظه باسم config.json داخل خدمة Windows، أو انسخ Token لكل جهاز.</p>
    </div>
    <div class="attendance-token-list">
        <?php foreach ($issuedTokens as $issuedToken): ?>
            <div class="attendance-secret"><strong><?= e($issuedToken['device_code']) ?></strong><code data-copy-value><?= e($issuedToken['token']) ?></code><button class="btn btn-light btn-sm" type="button" data-copy-target>نسخ</button></div>
        <?php endforeach; ?>
        <button class="btn btn-light" type="button" data-download-attendance-config="<?= e($issuedConfigBase64) ?>">تنزيل ملف الربط الموحد</button>
    </div>
</section>
<?php endif; ?>

<section class="stats-grid attendance-stats">
    <article class="stat-card"><span>كل البصمات</span><strong><?= e((string) ($stats['total'] ?? 0)) ?></strong></article>
    <article class="stat-card"><span>بانتظار المعالجة</span><strong><?= e((string) ($stats['pending_count'] ?? 0)) ?></strong></article>
    <article class="stat-card"><span>تمت معالجتها</span><strong><?= e((string) ($stats['processed_count'] ?? 0)) ?></strong></article>
    <article class="stat-card"><span>تحتاج مطابقة</span><strong><?= e((string) ($stats['rejected_count'] ?? 0)) ?></strong></article>
</section>

<section class="card attendance-topology-card">
    <div class="card-header">
        <div><h2>إعداد المبنيين والأجهزة الأربعة</h2><p>ينشئ جهازاً للسواق وجهازاً للكادر في كل مبنى، وتعمل جميعها على ID موظف موحد.</p></div>
        <span class="badge badge-info">إعداد مرة واحدة</span>
    </div>
    <form method="post" class="attendance-topology-form">
        <?= csrf_field() ?><input type="hidden" name="action" value="create_four_device_topology">
        <fieldset>
            <legend>المبنى الأول</legend>
            <label><span>اسم المبنى</span><input name="building_1_name" value="المبنى الأول" required></label>
            <label><span>جهاز السواق</span><input name="b1_drivers_code" dir="ltr" value="BLD1-DRIVERS" pattern="[A-Za-z0-9_-]{2,80}" required></label>
            <label><span>جهاز الموظفين</span><input name="b1_staff_code" dir="ltr" value="BLD1-STAFF" pattern="[A-Za-z0-9_-]{2,80}" required></label>
        </fieldset>
        <fieldset>
            <legend>المبنى الثاني</legend>
            <label><span>اسم المبنى</span><input name="building_2_name" value="المبنى الثاني" required></label>
            <label><span>جهاز السواق</span><input name="b2_drivers_code" dir="ltr" value="BLD2-DRIVERS" pattern="[A-Za-z0-9_-]{2,80}" required></label>
            <label><span>جهاز الموظفين</span><input name="b2_staff_code" dir="ltr" value="BLD2-STAFF" pattern="[A-Za-z0-9_-]{2,80}" required></label>
        </fieldset>
        <div class="attendance-topology-note"><strong>قاعدة الاحتساب</strong><span>أول بصمة للموظف في اليوم هي الدخول، وآخر بصمة هي الخروج، مهما اختلف الجهاز أو المبنى.</span></div>
        <div class="form-actions"><button class="btn btn-primary" type="submit">إنشاء الربط الموحد</button></div>
    </form>
</section>

<section class="attendance-device-layout">
    <article class="card">
        <div class="card-header"><div><h2>إضافة حاسبة / جهاز</h2><p>كل حاسبة تحصل على Token مستقل يمكن إيقافه أو تغييره.</p></div></div>
        <form method="post" class="form-grid"><?= csrf_field() ?><input type="hidden" name="action" value="create_device">
            <label><span>اسم الجهاز</span><input name="name" placeholder="حاسبة البصمة - الإدارة" required></label>
            <label><span>رمز الجهاز</span><input name="device_code" dir="ltr" placeholder="BAGHDAD-PC-01" pattern="[A-Za-z0-9_-]{2,80}" required></label>
            <label><span>المبنى</span><select name="building_id"><option value="">بدون تحديد</option><?php foreach ($buildings as $building): ?><option value="<?= e((string) $building['id']) ?>"><?= e($building['name']) ?></option><?php endforeach; ?></select></label>
            <label><span>الفئة</span><select name="employee_group"><option value="all">جميع الموظفين</option><option value="drivers">السواق</option><option value="staff">المحاضرون والإداريون</option></select></label>
            <label class="full"><span>IP مسموح اختياري</span><input name="allowed_ip" dir="ltr" placeholder="اتركه فارغاً إذا كان IP يتغير"><small>عند تحديده تُرفض أي حاسبة تتصل من عنوان آخر.</small></label>
            <div class="form-actions"><button class="btn btn-primary" type="submit">إنشاء الجهاز وToken</button></div>
        </form>
    </article>
    <article class="card attendance-connection-card">
        <div class="card-header"><div><h2>بيانات الربط</h2><p>توقيت الاستقبال والمعالجة: Asia/Baghdad.</p></div></div>
        <label><span>رابط استقبال البصمات</span><div><code><?= e($apiUrl) ?></code><button type="button" data-copy-text="<?= e($apiUrl) ?>">نسخ</button></div></label>
        <label><span>اختبار الاتصال</span><div><code><?= e($pingUrl) ?></code><button type="button" data-copy-text="<?= e($pingUrl) ?>">نسخ</button></div></label>
        <label><span>Cron CLI — كل دقيقة</span><div><code>* * * * * <?= e($cronCommand) ?> >/dev/null 2>&1</code><button type="button" data-copy-text="* * * * * <?= e($cronCommand) ?> >/dev/null 2>&1">نسخ</button></div></label>
        <label><span>Cron عبر الرابط</span><div><code><?= e($cronUrl) ?></code><button type="button" data-copy-text="<?= e($cronUrl) ?>">نسخ</button></div></label>
    </article>
</section>

<section class="card">
    <div class="card-header"><div><h2>الأجهزة المسجلة</h2><p>الحالة وآخر اتصال ونتيجة مزامنة كل جهاز.</p></div><div class="table-actions"><?php if ((int) ($stats['pending_count'] ?? 0) > 0): ?><form method="post"><?= csrf_field() ?><input type="hidden" name="action" value="process_pending"><button class="btn btn-primary" type="submit">معالجة الآن</button></form><?php endif; ?><?php if ((int) ($stats['rejected_count'] ?? 0) > 0): ?><form method="post" data-confirm="تأكد أولاً من إضافة رقم البصمة الصحيح للموظفين."><?= csrf_field() ?><input type="hidden" name="action" value="retry_rejected"><button class="btn btn-light" type="submit">إعادة مطابقة المرفوضة</button></form><?php endif; ?></div></div>
    <div class="table-responsive"><table class="table"><thead><tr><th>الجهاز</th><th>المبنى</th><th>الفئة</th><th>رمز الجهاز</th><th>الحالة</th><th>آخر اتصال</th><th>معلقة</th><th>معالجة</th><th>مرفوضة</th><th>الإجراءات</th></tr></thead><tbody>
    <?php foreach ($devices as $device): ?>
        <?php $deviceEventsCount = (int) ($device['pending_count'] ?? 0) + (int) ($device['processed_count'] ?? 0) + (int) ($device['rejected_count'] ?? 0); ?>
        <tr>
            <td><strong><?= e($device['name']) ?></strong></td>
            <td><?= e($device['building_name'] ?: '-') ?></td>
            <td><span class="badge badge-info"><?= e(attendance_device_group_label($device['employee_group'])) ?></span></td>
            <td class="ltr-cell"><?= e($device['device_code']) ?></td>
            <td><?= status_badge($device['status']) ?></td>
            <td><?= e($device['last_seen_at'] ? short_datetime($device['last_seen_at']) : 'لم يتصل') ?><small class="ltr-cell"><?= e($device['last_ip'] ?: '-') ?></small></td>
            <td><?= e((string) ($device['pending_count'] ?? 0)) ?></td>
            <td><?= e((string) ($device['processed_count'] ?? 0)) ?></td>
            <td><?= e((string) ($device['rejected_count'] ?? 0)) ?></td>
            <td class="table-actions">
                <form method="post" data-confirm="سيتم إلغاء Token السابق فوراً.">
                    <?= csrf_field() ?>
                    <input type="hidden" name="action" value="rotate_token">
                    <input type="hidden" name="device_id" value="<?= e((string) $device['id']) ?>">
                    <button class="btn btn-light btn-sm" type="submit">Token جديد</button>
                </form>
                <form method="post">
                    <?= csrf_field() ?>
                    <input type="hidden" name="action" value="toggle_device">
                    <input type="hidden" name="device_id" value="<?= e((string) $device['id']) ?>">
                    <button class="btn btn-light btn-sm" type="submit"><?= $device['status'] === 'active' ? 'إيقاف' : 'تفعيل' ?></button>
                </form>
                <form method="post" data-confirm="سيتم حذف الجهاز <?= e($device['name']) ?> نهائياً مع <?= e((string) $deviceEventsCount) ?> من سجلات الاستقبال التابعة له. لا يمكن التراجع. هل أنت متأكد؟">
                    <?= csrf_field() ?>
                    <input type="hidden" name="action" value="delete_device">
                    <input type="hidden" name="device_id" value="<?= e((string) $device['id']) ?>">
                    <button class="btn btn-danger btn-sm" type="submit">حذف جهاز</button>
                </form>
            </td>
        </tr>
    <?php endforeach; ?>
    <?php if (!$devices): ?><tr><td colspan="10"><div class="empty-state">لم تتم إضافة أي جهاز بصمة بعد.</div></td></tr><?php endif; ?></tbody></table></div>
</section>

<section class="card">
    <div class="card-header"><div><h2>آخر سجلات الاستقبال</h2><p>السجل الخام كما وصل من الحاسبة قبل وبعد المعالجة.</p></div></div>
    <div class="table-responsive"><table class="table"><thead><tr><th>الوقت</th><th>المبنى / الجهاز</th><th>الفئة</th><th>رقم البصمة</th><th>الموظف</th><th>الحركة الواردة</th><th>الحالة</th><th>الملاحظة</th></tr></thead><tbody><?php foreach ($latestEvents as $event): ?><tr><td><?= e(short_datetime($event['event_at'])) ?></td><td><strong><?= e($event['building_name'] ?: '-') ?></strong><small><?= e($event['device_name']) ?></small></td><td><?= e(attendance_device_group_label($event['employee_group'])) ?></td><td class="ltr-cell"><?= e($event['biometric_code'] ?: $event['employee_code']) ?></td><td><?= e($event['employee_name'] ?: 'بانتظار المطابقة') ?></td><td><?= e($event['event_type'] === 'in' ? 'دخول' : ($event['event_type'] === 'out' ? 'خروج' : 'تلقائي')) ?></td><td><span class="badge <?= $event['processing_status'] === 'processed' ? 'badge-success' : ($event['processing_status'] === 'rejected' ? 'badge-danger' : 'badge-warning') ?>"><?= e($event['processing_status'] === 'processed' ? 'معالج' : ($event['processing_status'] === 'rejected' ? 'مرفوض' : 'معلق')) ?></span></td><td><?= e($event['error_message'] ?: '-') ?></td></tr><?php endforeach; ?><?php if (!$latestEvents): ?><tr><td colspan="8"><div class="empty-state">لم تصل بصمات حتى الآن.</div></td></tr><?php endif; ?></tbody></table></div>
</section>

<script>
document.addEventListener('click', async (event) => {
    const download = event.target.closest('[data-download-attendance-config]');
    if (download) {
        const json = decodeURIComponent(escape(atob(download.dataset.downloadAttendanceConfig || '')));
        const blob = new Blob([json], {type: 'application/json;charset=utf-8'});
        const link = document.createElement('a');
        link.href = URL.createObjectURL(blob);
        link.download = 'config.json';
        link.click();
        setTimeout(() => URL.revokeObjectURL(link.href), 1000);
        return;
    }
    const direct = event.target.closest('[data-copy-text]');
    const target = event.target.closest('[data-copy-target]');
    const value = direct?.dataset.copyText || target?.parentElement.querySelector('[data-copy-value]')?.textContent || '';
    if (!value) return;
    await navigator.clipboard.writeText(value.trim());
    const button = direct || target; const old = button.textContent; button.textContent = 'تم النسخ'; setTimeout(() => button.textContent = old, 1400);
});
</script>
<?php include BASE_PATH . '/includes/footer.php'; ?>
