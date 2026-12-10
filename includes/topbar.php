<?php
$overdueNotifications = [];
$overdueCount = 0;
$onlineUsers = [];
$isSystemAdmin = is_system_administrator($currentUser);

if ($pdo instanceof PDO && $currentUser) {
    try {
        $topbarYear = current_academic_year($pdo);
        $topbarYearId = (int) ($topbarYear['id'] ?? 0);
        $topbarCutoff = $topbarYear
            ? min(date('Y-m-d'), (string) $topbarYear['end_date'])
            : date('Y-m-d');
        $topbarCacheKey = 'user_' . (int) ($currentUser['id'] ?? 0) . '_year_' . $topbarYearId;
        $topbarCache = $_SESSION['_topbar_overdue_cache'][$topbarCacheKey] ?? null;
        if (is_array($topbarCache) && (int) ($topbarCache['expires_at'] ?? 0) >= time()) {
            $overdueCount = (int) ($topbarCache['count'] ?? 0);
            $overdueNotifications = is_array($topbarCache['items'] ?? null) ? $topbarCache['items'] : [];
        } elseif ($topbarYearId > 0 && $topbarCutoff >= (string) $topbarYear['start_date']) {
            [$topbarStudentScopeSql, $topbarStudentScopeParams] = cashbox_scope_sql($pdo, 'COALESCE(year_placement.school_id, students.school_id)', $currentUser);
            $topbarParams = array_merge([
                $topbarYearId,
                (string) $topbarYear['start_date'],
                $topbarCutoff,
            ], $topbarStudentScopeParams);
            $overdueCount = (int) fetch_value(
                $pdo,
                "SELECT COUNT(DISTINCT students.id)
                 FROM installments
                 INNER JOIN students ON students.id = installments.student_id
                 LEFT JOIN (
                    SELECT student_id, academic_year_id, MIN(reservation_date) AS reservation_date
                    FROM seat_reservations
                    WHERE deleted_at IS NULL
                      AND status <> 'cancelled'
                    GROUP BY student_id, academic_year_id
                 ) AS reservation_enrollment
                    ON reservation_enrollment.student_id = students.id
                   AND reservation_enrollment.academic_year_id = installments.academic_year_id
                 LEFT JOIN student_academic_records AS year_placement
                    ON year_placement.student_id = students.id
                   AND year_placement.academic_year_id = installments.academic_year_id
                   AND year_placement.deleted_at IS NULL
                 WHERE installments.deleted_at IS NULL
                   AND students.deleted_at IS NULL
                   AND students.status IN ('active','reserved')
                   AND installments.academic_year_id = ?
                   AND installments.remaining_amount > 0
                   AND installments.status NOT IN ('void','full_exempt')
                   AND installments.due_date BETWEEN ? AND ?
                   AND installments.due_date >= COALESCE(reservation_enrollment.reservation_date, installments.due_date)" . $topbarStudentScopeSql,
                $topbarParams,
                0
            );
            $overdueNotifications = fetch_all(
                $pdo,
                "SELECT students.id AS student_id, students.student_code, students.full_name,
                        MIN(installments.due_date) AS due_date,
                        SUM(installments.remaining_amount) AS remaining_amount,
                        COUNT(*) AS overdue_installments_count
                 FROM installments
                 INNER JOIN students ON students.id = installments.student_id
                 LEFT JOIN (
                    SELECT student_id, academic_year_id, MIN(reservation_date) AS reservation_date
                    FROM seat_reservations
                    WHERE deleted_at IS NULL
                      AND status <> 'cancelled'
                    GROUP BY student_id, academic_year_id
                 ) AS reservation_enrollment
                    ON reservation_enrollment.student_id = students.id
                   AND reservation_enrollment.academic_year_id = installments.academic_year_id
                 LEFT JOIN student_academic_records AS year_placement
                    ON year_placement.student_id = students.id
                   AND year_placement.academic_year_id = installments.academic_year_id
                   AND year_placement.deleted_at IS NULL
                 WHERE installments.deleted_at IS NULL
                   AND students.deleted_at IS NULL
                   AND students.status IN ('active','reserved')
                   AND installments.academic_year_id = ?
                   AND installments.remaining_amount > 0
                   AND installments.status NOT IN ('void','full_exempt')
                   AND installments.due_date BETWEEN ? AND ?
                   AND installments.due_date >= COALESCE(reservation_enrollment.reservation_date, installments.due_date)" . $topbarStudentScopeSql . "
                 GROUP BY students.id, students.student_code, students.full_name
                 ORDER BY due_date ASC
                 LIMIT 6",
                $topbarParams
            );
            $_SESSION['_topbar_overdue_cache'][$topbarCacheKey] = [
                'expires_at' => time() + 300,
                'count' => $overdueCount,
                'items' => $overdueNotifications,
            ];
        }

        if ($isSystemAdmin) {
            $onlineUsers = fetch_all(
                $pdo,
                "SELECT users.id, users.name, users.username, users.last_seen_at, roles.name AS role_name
                 FROM users
                 LEFT JOIN roles ON roles.id = users.role_id
                 WHERE users.deleted_at IS NULL
                   AND users.is_hidden = 0
                   AND users.status = 'active'
                   AND users.last_seen_at >= DATE_SUB(NOW(), INTERVAL 3 MINUTE)
                 ORDER BY users.last_seen_at DESC, users.name ASC
                 LIMIT 20"
            );
        }
    } catch (Throwable $exception) {
        error_log('[topbar-notifications] ' . $exception->getMessage());
    }
}
$notificationCount = $overdueCount;
?>
<header class="topbar">
    <button class="icon-button sidebar-toggle" type="button" data-toggle-sidebar aria-label="طي وفتح القائمة">
        <span class="top-icon top-icon-menu"></span>
    </button>
    <div class="global-search">
        <span class="search-icon"></span>
        <input type="search" id="globalStudentSearch" placeholder="ابحث عن طالب بالاسم، الرقم التعريفي، أو رقم الهاتف">
        <div class="search-results" id="globalSearchResults"></div>
    </div>
    <div class="top-actions">
        <?php if (is_developer_account()): ?><a class="developer-simulation-badge<?= developer_maintenance_bypass_active() ? ' maintenance-active' : '' ?>" href="<?= url('modules/developer/index.php') ?>"><span></span><?= developer_maintenance_bypass_active() ? 'الصيانة مفعلة - المطور مستثنى' : 'وضع المحاكاة' ?></a><?php endif; ?>
        <div class="dropdown-menu notifications-menu" data-dropdown>
            <button class="notification-button" type="button" data-dropdown-toggle aria-label="الإشعارات" aria-expanded="false">
                <span class="top-icon top-icon-bell"></span>
                <?php if ($notificationCount > 0): ?>
                    <span class="notification-badge"><?= e((string) min($notificationCount, 99)) ?></span>
                <?php endif; ?>
            </button>
            <div class="dropdown-panel notification-panel">
                <div class="dropdown-head">
                    <strong>الإشعارات</strong>
                    <span><?= e((string) $notificationCount) ?> تنبيه متأخر</span>
                </div>
                <div class="notification-section">
                    <h3>طلاب متأخرون بالدفع</h3>
                    <?php foreach ($overdueNotifications as $item): ?>
                        <a class="notification-item danger" href="<?= url('modules/students/show.php?id=' . $item['student_id']) ?>">
                            <span class="notification-dot"></span>
                            <span>
                                <strong><?= e($item['full_name']) ?></strong>
                                <small><?= e((string) $item['overdue_installments_count']) ?> دفعة متأخرة - <?= money_iqd($item['remaining_amount']) ?> - أقدم استحقاق <?= short_date($item['due_date']) ?></small>
                            </span>
                        </a>
                    <?php endforeach; ?>
                    <?php if (!$overdueNotifications): ?>
                        <div class="notification-empty">لا توجد أقساط متأخرة حالياً.</div>
                    <?php endif; ?>
                </div>
                <?php if ($isSystemAdmin): ?>
                    <div class="notification-section">
                        <h3>المستخدمون المتصلون الآن <span class="online-count"><?= e((string) count($onlineUsers)) ?></span></h3>
                        <?php foreach ($onlineUsers as $onlineUser): ?>
                            <div class="notification-item online-user">
                                <span class="notification-dot success"></span>
                                <span>
                                    <strong><?= e($onlineUser['name']) ?><?= (int) $onlineUser['id'] === (int) $currentUser['id'] ? ' (أنت)' : '' ?></strong>
                                    <small><?= e($onlineUser['role_name'] ?? $onlineUser['username']) ?> - متصل الآن</small>
                                </span>
                            </div>
                        <?php endforeach; ?>
                        <?php if (!$onlineUsers): ?>
                            <div class="notification-empty">لا يوجد مستخدمون متصلون حالياً.</div>
                        <?php endif; ?>
                    </div>
                <?php endif; ?>
            </div>
        </div>
        <div class="user-menu" data-dropdown>
            <button class="user-chip" type="button" data-dropdown-toggle aria-expanded="false">
                <img src="<?= e(school_logo_url($pdo instanceof PDO ? $pdo : null)) ?>" alt="الصورة الرمزية">
                <div>
                    <strong><?= e($currentUser['name'] ?? 'مستخدم النظام') ?></strong>
                    <span><?= e($currentUser['role_name'] ?? 'بدون دور') ?></span>
                </div>
                <span class="top-icon top-icon-chevron"></span>
            </button>
            <div class="dropdown-panel user-dropdown">
                <div class="user-card-head">
                    <img src="<?= e(school_logo_url($pdo instanceof PDO ? $pdo : null)) ?>" alt="الصورة الرمزية">
                    <div>
                        <strong><?= e($currentUser['name'] ?? 'مستخدم النظام') ?></strong>
                        <span><?= e($currentUser['role_name'] ?? 'بدون دور') ?></span>
                    </div>
                </div>
                <div class="user-details">
                    <span>اسم المستخدم</span><strong><?= e($currentUser['username'] ?? '-') ?></strong>
                    <span>البريد</span><strong><?= e($currentUser['email'] ?? '-') ?></strong>
                    <span>آخر دخول</span><strong><?= e($currentUser['last_login_at'] ?? '-') ?></strong>
                </div>
                <div class="user-menu-actions">
                    <a class="btn btn-light btn-sm" href="<?= url('modules/system/account.php') ?>">إعدادات الحساب</a>
                    <a class="btn btn-danger btn-sm" href="<?= url('logout.php') ?>">تسجيل خروج</a>
                </div>
            </div>
        </div>
    </div>
</header>
