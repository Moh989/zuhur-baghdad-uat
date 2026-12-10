<?php
declare(strict_types=1);

function attendance_ensure_postgresql_schema(PDO $pdo): void
{
    foreach (['attendance_devices', 'attendance_raw_events', 'employee_attendance_days', 'employee_work_schedules'] as $table) {
        if (!database_table_exists($pdo, $table)) {
            throw new RuntimeException('جداول البصمة غير مهيأة. شغّل PostgreSQL migrations.');
        }
    }
    $pdo->exec(
        "CREATE TABLE IF NOT EXISTS attendance_buildings (
            id BIGSERIAL PRIMARY KEY,
            name VARCHAR(160) NOT NULL,
            building_code VARCHAR(40) NOT NULL UNIQUE,
            status VARCHAR(20) NOT NULL DEFAULT 'active' CHECK (status IN ('active','inactive')),
            created_by BIGINT NULL REFERENCES users(id) ON DELETE SET NULL DEFERRABLE INITIALLY IMMEDIATE,
            created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
            updated_at TIMESTAMP NULL DEFAULT NULL,
            deleted_at TIMESTAMP NULL DEFAULT NULL
        )"
    );
    $pdo->exec('CREATE INDEX IF NOT EXISTS idx_attendance_buildings_status ON attendance_buildings (status,deleted_at)');
    $pdo->exec('ALTER TABLE attendance_devices ADD COLUMN IF NOT EXISTS building_id BIGINT NULL');
    $pdo->exec("ALTER TABLE attendance_devices ADD COLUMN IF NOT EXISTS employee_group VARCHAR(20) NOT NULL DEFAULT 'all'");
    $pdo->exec('CREATE INDEX IF NOT EXISTS idx_attendance_devices_building_group ON attendance_devices (building_id,employee_group,status)');
    $constraintExists = (int) fetch_value(
        $pdo,
        "SELECT COUNT(*) FROM pg_constraint WHERE conname='fk_attendance_devices_building' AND conrelid='attendance_devices'::regclass",
        [],
        0
    );
    if ($constraintExists === 0) {
        $pdo->exec('ALTER TABLE attendance_devices ADD CONSTRAINT fk_attendance_devices_building FOREIGN KEY (building_id) REFERENCES attendance_buildings(id) ON DELETE SET NULL DEFERRABLE INITIALLY IMMEDIATE');
    }
    $pdo->exec('ALTER TABLE employee_attendance_days ADD COLUMN IF NOT EXISTS first_in_event_id BIGINT NULL');
    $pdo->exec('ALTER TABLE employee_attendance_days ADD COLUMN IF NOT EXISTS last_out_event_id BIGINT NULL');
    $pdo->exec('ALTER TABLE employee_attendance_days ADD COLUMN IF NOT EXISTS first_in_device_id BIGINT NULL');
    $pdo->exec('ALTER TABLE employee_attendance_days ADD COLUMN IF NOT EXISTS last_out_device_id BIGINT NULL');
    $pdo->exec('ALTER TABLE employee_attendance_days ADD COLUMN IF NOT EXISTS ignored_punches_count INTEGER NOT NULL DEFAULT 0');
    $pdo->exec('CREATE INDEX IF NOT EXISTS idx_attendance_days_source_devices ON employee_attendance_days (first_in_device_id,last_out_device_id)');
}

function attendance_ensure_schema(PDO $pdo): void
{
    hr_ensure_schema($pdo);
    if ($pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'pgsql') {
        attendance_ensure_postgresql_schema($pdo);
        return;
    }
    $isSqlite = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite';
    if (!database_table_exists($pdo, 'attendance_buildings')) {
        $pdo->exec(
            "CREATE TABLE attendance_buildings (
                id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                name VARCHAR(160) NOT NULL,
                building_code VARCHAR(40) NOT NULL UNIQUE,
                status ENUM('active','inactive') NOT NULL DEFAULT 'active',
                created_by BIGINT UNSIGNED NULL,
                created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
                updated_at TIMESTAMP NULL DEFAULT NULL ON UPDATE CURRENT_TIMESTAMP,
                deleted_at TIMESTAMP NULL DEFAULT NULL,
                CONSTRAINT fk_attendance_buildings_creator FOREIGN KEY (created_by) REFERENCES users(id) ON DELETE SET NULL,
                INDEX idx_attendance_buildings_status (status,deleted_at)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
        );
    }
    if (!database_table_exists($pdo, 'attendance_devices')) {
        $pdo->exec(
            "CREATE TABLE attendance_devices (
                id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                name VARCHAR(160) NOT NULL,
                device_code VARCHAR(80) NOT NULL UNIQUE,
                token_hash CHAR(64) NOT NULL UNIQUE,
                building_id BIGINT UNSIGNED NULL,
                employee_group ENUM('drivers','staff','all') NOT NULL DEFAULT 'all',
                allowed_ip VARCHAR(45) NULL,
                timezone VARCHAR(64) NOT NULL DEFAULT 'Asia/Baghdad',
                status ENUM('active','inactive') NOT NULL DEFAULT 'active',
                last_seen_at DATETIME NULL,
                last_ip VARCHAR(45) NULL,
                created_by BIGINT UNSIGNED NULL,
                created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
                updated_at TIMESTAMP NULL DEFAULT NULL ON UPDATE CURRENT_TIMESTAMP,
                deleted_at TIMESTAMP NULL DEFAULT NULL,
                CONSTRAINT fk_attendance_devices_building FOREIGN KEY (building_id) REFERENCES attendance_buildings(id) ON DELETE SET NULL,
                CONSTRAINT fk_attendance_devices_creator FOREIGN KEY (created_by) REFERENCES users(id) ON DELETE SET NULL,
                INDEX idx_attendance_devices_status (status),
                INDEX idx_attendance_devices_building_group (building_id,employee_group,status)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
        );
    }
    if (!database_table_exists($pdo, 'attendance_raw_events')) {
        $pdo->exec(
            "CREATE TABLE attendance_raw_events (
                id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                device_id BIGINT UNSIGNED NOT NULL,
                external_event_id VARCHAR(160) NOT NULL,
                employee_id BIGINT UNSIGNED NULL,
                employee_code VARCHAR(40) NULL,
                biometric_code VARCHAR(80) NULL,
                event_at DATETIME NOT NULL,
                event_type ENUM('in','out','auto') NOT NULL DEFAULT 'auto',
                verification_method VARCHAR(40) NULL,
                raw_payload LONGTEXT NULL,
                processing_status ENUM('pending','processed','rejected') NOT NULL DEFAULT 'pending',
                error_message VARCHAR(255) NULL,
                received_at DATETIME NOT NULL,
                processed_at DATETIME NULL,
                created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
                updated_at TIMESTAMP NULL DEFAULT NULL ON UPDATE CURRENT_TIMESTAMP,
                CONSTRAINT fk_attendance_events_device FOREIGN KEY (device_id) REFERENCES attendance_devices(id),
                CONSTRAINT fk_attendance_events_employee FOREIGN KEY (employee_id) REFERENCES employees(id) ON DELETE SET NULL,
                UNIQUE KEY uq_attendance_device_event (device_id, external_event_id),
                INDEX idx_attendance_events_processing (processing_status, id),
                INDEX idx_attendance_events_employee_date (employee_id, event_at),
                INDEX idx_attendance_events_biometric (biometric_code, event_at)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
        );
    }
    if (!database_table_exists($pdo, 'employee_attendance_days')) {
        $pdo->exec(
            "CREATE TABLE employee_attendance_days (
                id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                employee_id BIGINT UNSIGNED NOT NULL,
                attendance_date DATE NOT NULL,
                first_in_event_id BIGINT UNSIGNED NULL,
                last_out_event_id BIGINT UNSIGNED NULL,
                first_in DATETIME NULL,
                first_in_device_id BIGINT UNSIGNED NULL,
                last_out DATETIME NULL,
                last_out_device_id BIGINT UNSIGNED NULL,
                span_minutes INT UNSIGNED NOT NULL DEFAULT 0,
                punches_count SMALLINT UNSIGNED NOT NULL DEFAULT 0,
                ignored_punches_count SMALLINT UNSIGNED NOT NULL DEFAULT 0,
                attendance_status ENUM('present','incomplete') NOT NULL DEFAULT 'incomplete',
                created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
                updated_at TIMESTAMP NULL DEFAULT NULL ON UPDATE CURRENT_TIMESTAMP,
                CONSTRAINT fk_attendance_days_employee FOREIGN KEY (employee_id) REFERENCES employees(id) ON DELETE CASCADE,
                UNIQUE KEY uq_employee_attendance_day (employee_id, attendance_date),
                INDEX idx_attendance_days_date (attendance_date, attendance_status),
                INDEX idx_attendance_days_source_devices (first_in_device_id,last_out_device_id)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
        );
    }
    if (!$isSqlite) {
        $deviceColumns = [
            'building_id' => 'ALTER TABLE attendance_devices ADD COLUMN building_id BIGINT UNSIGNED NULL AFTER token_hash',
            'employee_group' => "ALTER TABLE attendance_devices ADD COLUMN employee_group ENUM('drivers','staff','all') NOT NULL DEFAULT 'all' AFTER building_id",
        ];
        foreach ($deviceColumns as $column => $sql) {
            if (!database_column_exists($pdo, 'attendance_devices', $column)) {
                $pdo->exec($sql);
            }
        }
        if (!database_index_exists($pdo, 'attendance_devices', 'idx_attendance_devices_building_group')) {
            $pdo->exec('ALTER TABLE attendance_devices ADD INDEX idx_attendance_devices_building_group (building_id,employee_group,status)');
        }
        $dayColumns = [
            'first_in_event_id' => 'ALTER TABLE employee_attendance_days ADD COLUMN first_in_event_id BIGINT UNSIGNED NULL AFTER attendance_date',
            'last_out_event_id' => 'ALTER TABLE employee_attendance_days ADD COLUMN last_out_event_id BIGINT UNSIGNED NULL AFTER first_in_event_id',
            'first_in_device_id' => 'ALTER TABLE employee_attendance_days ADD COLUMN first_in_device_id BIGINT UNSIGNED NULL AFTER first_in',
            'last_out_device_id' => 'ALTER TABLE employee_attendance_days ADD COLUMN last_out_device_id BIGINT UNSIGNED NULL AFTER last_out',
            'ignored_punches_count' => 'ALTER TABLE employee_attendance_days ADD COLUMN ignored_punches_count SMALLINT UNSIGNED NOT NULL DEFAULT 0 AFTER punches_count',
        ];
        foreach ($dayColumns as $column => $sql) {
            if (!database_column_exists($pdo, 'employee_attendance_days', $column)) {
                $pdo->exec($sql);
            }
        }
        if (!database_index_exists($pdo, 'employee_attendance_days', 'idx_attendance_days_source_devices')) {
            $pdo->exec('ALTER TABLE employee_attendance_days ADD INDEX idx_attendance_days_source_devices (first_in_device_id,last_out_device_id)');
        }
    }
    if (!database_table_exists($pdo, 'employee_work_schedules')) {
        $pdo->exec($isSqlite
            ? "CREATE TABLE employee_work_schedules (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                employee_id INTEGER NOT NULL,
                weekday INTEGER NOT NULL,
                is_working INTEGER NOT NULL DEFAULT 1,
                required_shifts INTEGER NOT NULL DEFAULT 1,
                first_shift_start TEXT NULL,
                first_shift_end TEXT NULL,
                second_shift_start TEXT NULL,
                second_shift_end TEXT NULL,
                created_at TEXT NOT NULL,
                updated_at TEXT NULL,
                UNIQUE(employee_id,weekday)
            )"
            : "CREATE TABLE employee_work_schedules (
                id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                employee_id BIGINT UNSIGNED NOT NULL,
                weekday TINYINT UNSIGNED NOT NULL,
                is_working TINYINT(1) NOT NULL DEFAULT 1,
                required_shifts TINYINT UNSIGNED NOT NULL DEFAULT 1,
                first_shift_start TIME NULL,
                first_shift_end TIME NULL,
                second_shift_start TIME NULL,
                second_shift_end TIME NULL,
                created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
                updated_at TIMESTAMP NULL DEFAULT NULL ON UPDATE CURRENT_TIMESTAMP,
                CONSTRAINT fk_employee_work_schedule_employee FOREIGN KEY (employee_id) REFERENCES employees(id) ON DELETE CASCADE,
                UNIQUE KEY uq_employee_work_schedule_day (employee_id,weekday),
                INDEX idx_employee_work_schedule_employee (employee_id,is_working)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
        );
    }
    if (!database_table_exists($pdo, 'hr_holidays')) {
        $pdo->exec($isSqlite
            ? "CREATE TABLE hr_holidays (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                holiday_date TEXT NOT NULL UNIQUE,
                name TEXT NOT NULL,
                notes TEXT NULL,
                created_by INTEGER NULL,
                created_at TEXT NOT NULL,
                updated_at TEXT NULL,
                deleted_at TEXT NULL
            )"
            : "CREATE TABLE hr_holidays (
                id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                holiday_date DATE NOT NULL,
                name VARCHAR(180) NOT NULL,
                notes VARCHAR(255) NULL,
                created_by BIGINT UNSIGNED NULL,
                created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
                updated_at TIMESTAMP NULL DEFAULT NULL ON UPDATE CURRENT_TIMESTAMP,
                deleted_at TIMESTAMP NULL DEFAULT NULL,
                CONSTRAINT fk_hr_holidays_creator FOREIGN KEY (created_by) REFERENCES users(id) ON DELETE SET NULL,
                UNIQUE KEY uq_hr_holidays_date (holiday_date),
                INDEX idx_hr_holidays_active_date (deleted_at,holiday_date)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
        );
    }
    if (!database_table_exists($pdo, 'employee_leaves')) {
        $pdo->exec($isSqlite
            ? "CREATE TABLE employee_leaves (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                employee_id INTEGER NOT NULL,
                date_from TEXT NOT NULL,
                date_to TEXT NOT NULL,
                leave_type TEXT NOT NULL DEFAULT 'paid',
                status TEXT NOT NULL DEFAULT 'approved',
                notes TEXT NULL,
                created_by INTEGER NULL,
                approved_by INTEGER NULL,
                created_at TEXT NOT NULL,
                updated_at TEXT NULL,
                deleted_at TEXT NULL
            )"
            : "CREATE TABLE employee_leaves (
                id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                employee_id BIGINT UNSIGNED NOT NULL,
                date_from DATE NOT NULL,
                date_to DATE NOT NULL,
                leave_type ENUM('paid','unpaid','sick','other') NOT NULL DEFAULT 'paid',
                status ENUM('approved','pending','rejected') NOT NULL DEFAULT 'approved',
                notes VARCHAR(255) NULL,
                created_by BIGINT UNSIGNED NULL,
                approved_by BIGINT UNSIGNED NULL,
                created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
                updated_at TIMESTAMP NULL DEFAULT NULL ON UPDATE CURRENT_TIMESTAMP,
                deleted_at TIMESTAMP NULL DEFAULT NULL,
                CONSTRAINT fk_employee_leaves_employee FOREIGN KEY (employee_id) REFERENCES employees(id) ON DELETE CASCADE,
                CONSTRAINT fk_employee_leaves_creator FOREIGN KEY (created_by) REFERENCES users(id) ON DELETE SET NULL,
                CONSTRAINT fk_employee_leaves_approver FOREIGN KEY (approved_by) REFERENCES users(id) ON DELETE SET NULL,
                INDEX idx_employee_leaves_period (employee_id,status,date_from,date_to)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
        );
    }
    if (!database_table_exists($pdo, 'payroll_attendance_snapshots')) {
        $pdo->exec($isSqlite
            ? "CREATE TABLE payroll_attendance_snapshots (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                payroll_run_id INTEGER NOT NULL,
                employee_id INTEGER NOT NULL,
                source TEXT NOT NULL DEFAULT 'manual',
                scheduled_days REAL NOT NULL DEFAULT 0,
                present_days REAL NOT NULL DEFAULT 0,
                calculated_absence_days REAL NOT NULL DEFAULT 0,
                applied_absence_days REAL NOT NULL DEFAULT 0,
                paid_leave_days REAL NOT NULL DEFAULT 0,
                unpaid_leave_days REAL NOT NULL DEFAULT 0,
                holiday_days REAL NOT NULL DEFAULT 0,
                incomplete_days REAL NOT NULL DEFAULT 0,
                details_json TEXT NULL,
                created_at TEXT NOT NULL,
                updated_at TEXT NULL,
                UNIQUE(payroll_run_id,employee_id)
            )"
            : "CREATE TABLE payroll_attendance_snapshots (
                id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                payroll_run_id BIGINT UNSIGNED NOT NULL,
                employee_id BIGINT UNSIGNED NOT NULL,
                source ENUM('manual','biometric') NOT NULL DEFAULT 'manual',
                scheduled_days DECIMAL(5,2) NOT NULL DEFAULT 0,
                present_days DECIMAL(5,2) NOT NULL DEFAULT 0,
                calculated_absence_days DECIMAL(5,2) NOT NULL DEFAULT 0,
                applied_absence_days DECIMAL(5,2) NOT NULL DEFAULT 0,
                paid_leave_days DECIMAL(5,2) NOT NULL DEFAULT 0,
                unpaid_leave_days DECIMAL(5,2) NOT NULL DEFAULT 0,
                holiday_days DECIMAL(5,2) NOT NULL DEFAULT 0,
                incomplete_days DECIMAL(5,2) NOT NULL DEFAULT 0,
                details_json LONGTEXT NULL,
                created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
                updated_at TIMESTAMP NULL DEFAULT NULL ON UPDATE CURRENT_TIMESTAMP,
                CONSTRAINT fk_payroll_attendance_run FOREIGN KEY (payroll_run_id) REFERENCES payroll_runs(id) ON DELETE CASCADE,
                CONSTRAINT fk_payroll_attendance_employee FOREIGN KEY (employee_id) REFERENCES employees(id),
                UNIQUE KEY uq_payroll_attendance_employee (payroll_run_id,employee_id),
                INDEX idx_payroll_attendance_source (payroll_run_id,source)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
        );
    }
}

function attendance_json_response(array $payload, int $status = 200): never
{
    while (ob_get_level() > 0) {
        ob_end_clean();
    }
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    header('X-Content-Type-Options: nosniff');
    echo json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

function attendance_bearer_token(): string
{
    $authorization = (string) ($_SERVER['HTTP_AUTHORIZATION'] ?? $_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ?? '');
    if (preg_match('/^Bearer\s+(.+)$/i', trim($authorization), $matches)) {
        return trim($matches[1]);
    }
    return trim((string) ($_SERVER['HTTP_X_ATTENDANCE_TOKEN'] ?? ''));
}

function attendance_client_ip(): string
{
    return substr(trim((string) ($_SERVER['REMOTE_ADDR'] ?? '')), 0, 45);
}

function attendance_authenticate_device(PDO $pdo, string $token): array
{
    if ($token === '' || strlen($token) < 32) {
        throw new RuntimeException('رمز API غير صالح.');
    }
    $device = fetch_one(
        $pdo,
        "SELECT * FROM attendance_devices WHERE token_hash=? AND status='active' AND deleted_at IS NULL LIMIT 1",
        [hash('sha256', $token)]
    );
    if (!$device) {
        throw new RuntimeException('جهاز البصمة غير مصرح له.');
    }
    $ip = attendance_client_ip();
    if (!empty($device['allowed_ip']) && !hash_equals((string) $device['allowed_ip'], $ip)) {
        throw new RuntimeException('عنوان الحاسبة غير مسموح لهذا الجهاز.');
    }
    return $device;
}

function attendance_normalize_event_type(mixed $value): string
{
    $value = strtolower(trim((string) $value));
    return match ($value) {
        'in', 'check_in', 'check-in', 'entry' => 'in',
        'out', 'check_out', 'check-out', 'exit' => 'out',
        default => 'auto',
    };
}

function attendance_device_group_label(?string $group): string
{
    return match ($group) {
        'drivers' => 'السواق',
        'staff' => 'المحاضرون والموظفون الإداريون',
        default => 'جميع الموظفين',
    };
}

function attendance_event_datetime(mixed $value, string $timezone = 'Asia/Baghdad'): string
{
    $value = trim((string) $value);
    if ($value === '') {
        throw new RuntimeException('وقت البصمة مطلوب.');
    }
    try {
        if (ctype_digit($value) && in_array(strlen($value), [10, 13], true)) {
            $seconds = strlen($value) === 13 ? (int) floor(((int) $value) / 1000) : (int) $value;
            $date = (new DateTimeImmutable('@' . $seconds))->setTimezone(new DateTimeZone($timezone ?: 'Asia/Baghdad'));
        } else {
            $date = new DateTimeImmutable($value, new DateTimeZone($timezone ?: 'Asia/Baghdad'));
        }
    } catch (Throwable) {
        throw new RuntimeException('صيغة وقت البصمة غير صحيحة.');
    }
    $baghdad = $date->setTimezone(new DateTimeZone('Asia/Baghdad'));
    $minimum = new DateTimeImmutable('2015-01-01 00:00:00', new DateTimeZone('Asia/Baghdad'));
    $maximum = new DateTimeImmutable('+1 day', new DateTimeZone('Asia/Baghdad'));
    if ($baghdad < $minimum || $baghdad > $maximum) {
        throw new RuntimeException('وقت البصمة خارج النطاق المقبول.');
    }
    return $baghdad->format('Y-m-d H:i:s');
}

function attendance_ingest_events(PDO $pdo, array $device, array $events): array
{
    if (!$events || count($events) > 1000) {
        throw new RuntimeException('يجب إرسال من 1 إلى 1000 بصمة في الطلب الواحد.');
    }
    $insertPrefix = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite' ? 'INSERT OR IGNORE' : 'INSERT IGNORE';
    $insert = $pdo->prepare(
        $insertPrefix . " INTO attendance_raw_events
         (device_id,external_event_id,employee_code,biometric_code,event_at,event_type,verification_method,raw_payload,processing_status,received_at,created_at)
         VALUES (?,?,?,?,?,?,?,?, 'pending',NOW(),NOW())"
    );
    $accepted = 0;
    $duplicates = 0;
    $errors = [];
    $pdo->beginTransaction();
    try {
        foreach ($events as $index => $event) {
            if (!is_array($event)) {
                $errors[] = ['index' => $index, 'message' => 'صيغة البصمة ليست كائناً JSON.'];
                continue;
            }
            try {
                $employeeCode = substr(trim((string) ($event['employee_code'] ?? '')), 0, 40);
                $biometricCode = substr(trim((string) ($event['biometric_code'] ?? $event['user_id'] ?? '')), 0, 80);
                if ($employeeCode === '' && $biometricCode === '') {
                    throw new RuntimeException('أرسل employee_code أو biometric_code.');
                }
                $eventAt = attendance_event_datetime($event['timestamp'] ?? $event['event_at'] ?? '', (string) ($device['timezone'] ?? 'Asia/Baghdad'));
                $type = attendance_normalize_event_type($event['type'] ?? 'auto');
                $externalId = substr(trim((string) ($event['event_id'] ?? $event['id'] ?? '')), 0, 160);
                if ($externalId === '') {
                    $externalId = hash('sha256', (int) $device['id'] . '|' . $employeeCode . '|' . $biometricCode . '|' . $eventAt . '|' . $type);
                }
                $method = substr(trim((string) ($event['method'] ?? 'fingerprint')), 0, 40) ?: 'fingerprint';
                $payload = json_encode($event, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
                $insert->execute([(int) $device['id'], $externalId, $employeeCode ?: null, $biometricCode ?: null, $eventAt, $type, $method, $payload]);
                if ($insert->rowCount() > 0) {
                    $accepted++;
                } else {
                    $duplicates++;
                }
            } catch (Throwable $exception) {
                if (count($errors) < 50) {
                    $errors[] = ['index' => $index, 'message' => $exception->getMessage()];
                }
            }
        }
        $pdo->prepare('UPDATE attendance_devices SET last_seen_at=NOW(),last_ip=?,updated_at=NOW() WHERE id=?')
            ->execute([attendance_client_ip() ?: null, (int) $device['id']]);
        $pdo->commit();
    } catch (Throwable $exception) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $exception;
    }
    return ['accepted' => $accepted, 'duplicates' => $duplicates, 'rejected' => count($errors), 'errors' => $errors];
}

function attendance_rebuild_day(PDO $pdo, int $employeeId, string $date): void
{
    $events = fetch_all(
        $pdo,
        "SELECT id,device_id,event_at,event_type FROM attendance_raw_events
         WHERE employee_id=? AND processing_status='processed' AND DATE(event_at)=?
         ORDER BY event_at,id",
        [$employeeId, $date]
    );
    if (!$events) {
        return;
    }
    // All devices are one logical attendance source. The first punch is entry,
    // the last is exit, and middle punches remain in the raw audit trail only.
    $firstEvent = $events[0];
    $lastEvent = count($events) > 1 ? $events[count($events) - 1] : null;
    $firstIn = (string) $firstEvent['event_at'];
    $lastOut = $lastEvent ? (string) $lastEvent['event_at'] : null;
    if ($lastOut !== null && strtotime($lastOut) <= strtotime($firstIn)) {
        $lastOut = null;
        $lastEvent = null;
    }
    $minutes = $lastOut ? max(0, (int) floor((strtotime($lastOut) - strtotime($firstIn)) / 60)) : 0;
    $status = $lastOut ? 'present' : 'incomplete';
    $ignoredPunches = max(0, count($events) - ($lastEvent ? 2 : 1));
    if (in_array($pdo->getAttribute(PDO::ATTR_DRIVER_NAME), ['sqlite', 'pgsql'], true)) {
        $sql = "INSERT INTO employee_attendance_days
                (employee_id,attendance_date,first_in_event_id,last_out_event_id,first_in,first_in_device_id,last_out,last_out_device_id,span_minutes,punches_count,ignored_punches_count,attendance_status,created_at)
                VALUES (?,?,?,?,?,?,?,?,?,?,?,?,NOW())
                ON CONFLICT(employee_id,attendance_date) DO UPDATE SET first_in_event_id=excluded.first_in_event_id,last_out_event_id=excluded.last_out_event_id,first_in=excluded.first_in,first_in_device_id=excluded.first_in_device_id,last_out=excluded.last_out,last_out_device_id=excluded.last_out_device_id,span_minutes=excluded.span_minutes,punches_count=excluded.punches_count,ignored_punches_count=excluded.ignored_punches_count,attendance_status=excluded.attendance_status,updated_at=NOW()";
    } else {
        $sql = "INSERT INTO employee_attendance_days
                (employee_id,attendance_date,first_in_event_id,last_out_event_id,first_in,first_in_device_id,last_out,last_out_device_id,span_minutes,punches_count,ignored_punches_count,attendance_status,created_at)
                VALUES (?,?,?,?,?,?,?,?,?,?,?,?,NOW())
                ON DUPLICATE KEY UPDATE first_in_event_id=VALUES(first_in_event_id),last_out_event_id=VALUES(last_out_event_id),first_in=VALUES(first_in),first_in_device_id=VALUES(first_in_device_id),last_out=VALUES(last_out),last_out_device_id=VALUES(last_out_device_id),span_minutes=VALUES(span_minutes),punches_count=VALUES(punches_count),ignored_punches_count=VALUES(ignored_punches_count),attendance_status=VALUES(attendance_status),updated_at=NOW()";
    }
    $pdo->prepare($sql)->execute([
        $employeeId,
        $date,
        (int) $firstEvent['id'],
        $lastEvent ? (int) $lastEvent['id'] : null,
        $firstIn,
        (int) $firstEvent['device_id'],
        $lastOut,
        $lastEvent ? (int) $lastEvent['device_id'] : null,
        $minutes,
        count($events),
        $ignoredPunches,
        $status,
    ]);
}

function attendance_backfill_daily_sources(PDO $pdo, int $limit = 500): int
{
    $limit = max(1, min(5000, $limit));
    try {
        $rows = fetch_all(
            $pdo,
            "SELECT employee_id,attendance_date
             FROM employee_attendance_days
             WHERE first_in IS NOT NULL AND first_in_event_id IS NULL
             ORDER BY attendance_date,id LIMIT {$limit}"
        );
    } catch (Throwable) {
        return 0;
    }
    foreach ($rows as $row) {
        attendance_rebuild_day($pdo, (int) $row['employee_id'], (string) $row['attendance_date']);
    }
    return count($rows);
}

function attendance_process_pending(PDO $pdo, int $limit = 1000): array
{
    $limit = max(1, min(5000, $limit));
    $mysql = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql';
    if ($mysql && (int) fetch_value($pdo, "SELECT GET_LOCK('zuhur_attendance_processor',0)", [], 0) !== 1) {
        throw new RuntimeException('معالج البصمة يعمل حالياً في عملية أخرى.');
    }
    $processed = 0;
    $rejected = 0;
    $days = [];
    try {
        $events = fetch_all($pdo, "SELECT * FROM attendance_raw_events WHERE processing_status='pending' ORDER BY id LIMIT {$limit}");
        $processedStatement = $pdo->prepare("UPDATE attendance_raw_events SET employee_id=?,processing_status='processed',error_message=NULL,processed_at=NOW(),updated_at=NOW() WHERE id=?");
        $rejectedStatement = $pdo->prepare("UPDATE attendance_raw_events SET processing_status='rejected',error_message=?,processed_at=NOW(),updated_at=NOW() WHERE id=?");
        foreach ($events as $event) {
            $where = [];
            $params = [];
            $identifiers = array_values(array_unique(array_filter([
                trim((string) ($event['employee_code'] ?? '')),
                trim((string) ($event['biometric_code'] ?? '')),
            ], static fn(string $value): bool => $value !== '')));
            foreach ($identifiers as $identifier) {
                // PIN/User ID may arrive under either field depending on the
                // biometric device export format.
                $where[] = 'employee_code=?';
                $params[] = $identifier;
                $where[] = 'biometric_code=?';
                $params[] = $identifier;
            }
            $matches = $where ? fetch_all($pdo, "SELECT id FROM employees WHERE deleted_at IS NULL AND status='active' AND (" . implode(' OR ', $where) . ') ORDER BY id LIMIT 2', $params) : [];
            if (count($matches) !== 1) {
                $message = count($matches) > 1
                    ? 'الرقم الوظيفي ورقم البصمة يشيران إلى موظفين مختلفين.'
                    : 'لم يتم العثور على موظف مطابق لرقم البصمة أو الرقم الوظيفي.';
                $rejectedStatement->execute([$message, (int) $event['id']]);
                $rejected++;
                continue;
            }
            $employeeId = (int) $matches[0]['id'];
            $processedStatement->execute([$employeeId, (int) $event['id']]);
            $date = substr((string) $event['event_at'], 0, 10);
            $days[$employeeId . '|' . $date] = [$employeeId, $date];
            $processed++;
        }
        foreach ($days as [$employeeId, $date]) {
            attendance_rebuild_day($pdo, $employeeId, $date);
        }
        $backfilled = attendance_backfill_daily_sources($pdo, $limit);
        return [
            'processed' => $processed,
            'rejected' => $rejected,
            'days_updated' => count($days),
            'days_backfilled' => $backfilled,
            'pending_before' => count($events),
        ];
    } finally {
        if ($mysql) {
            try {
                $pdo->query("SELECT RELEASE_LOCK('zuhur_attendance_processor')");
            } catch (Throwable) {
            }
        }
    }
}

function attendance_cron_token(PDO $pdo): string
{
    $token = trim((string) fetch_value($pdo, "SELECT setting_value FROM system_settings WHERE setting_key='attendance_cron_token' AND deleted_at IS NULL LIMIT 1", [], ''));
    if ($token !== '') {
        return $token;
    }
    $token = bin2hex(random_bytes(32));
    $pdo->prepare(
        "INSERT INTO system_settings (setting_key,setting_value,setting_type,group_name,is_public,created_at)
         VALUES ('attendance_cron_token',?,'text','hr',0,NOW())
         ON DUPLICATE KEY UPDATE setting_value=VALUES(setting_value),deleted_at=NULL,updated_at=NOW()"
    )->execute([$token]);
    return $token;
}

function attendance_weekday_labels(): array
{
    return [
        7 => 'الأحد',
        1 => 'الاثنين',
        2 => 'الثلاثاء',
        3 => 'الأربعاء',
        4 => 'الخميس',
        5 => 'الجمعة',
        6 => 'السبت',
    ];
}

function attendance_default_workdays(): array
{
    return [7, 1, 2, 3, 4];
}

function attendance_default_schedule(array $employee): array
{
    $requiredShifts = ($employee['employee_type'] ?? '') === 'driver' ? 2 : 1;
    $schedule = [];
    foreach (attendance_weekday_labels() as $weekday => $_label) {
        $schedule[$weekday] = [
            'weekday' => $weekday,
            'is_working' => in_array($weekday, attendance_default_workdays(), true) ? 1 : 0,
            'required_shifts' => $requiredShifts,
            'first_shift_start' => $employee['first_shift_start'] ?? null,
            'first_shift_end' => $employee['first_shift_end'] ?? null,
            'second_shift_start' => $employee['second_shift_start'] ?? null,
            'second_shift_end' => $employee['second_shift_end'] ?? null,
        ];
    }
    return $schedule;
}

function attendance_employee_schedule(PDO $pdo, array $employee): array
{
    $employeeId = (int) ($employee['id'] ?? 0);
    $rows = $employeeId > 0
        ? fetch_all($pdo, 'SELECT * FROM employee_work_schedules WHERE employee_id=? ORDER BY weekday', [$employeeId])
        : [];
    if ($rows) {
        $schedule = [];
        foreach ($rows as $row) {
            $schedule[(int) $row['weekday']] = $row;
        }
        return $schedule;
    }

    return attendance_default_schedule($employee);
}

function attendance_employee_workday_numbers(PDO $pdo, ?array $employee = null): array
{
    if (!$employee) {
        return attendance_default_workdays();
    }
    $schedule = attendance_employee_schedule($pdo, $employee);
    return array_values(array_map(
        'intval',
        array_keys(array_filter($schedule, static fn(array $day): bool => (int) ($day['is_working'] ?? 0) === 1))
    ));
}

function attendance_save_employee_schedule(
    PDO $pdo,
    int $employeeId,
    array $workdays,
    string $employeeType,
    array $shiftValues = []
): void {
    if ($employeeId <= 0) {
        throw new RuntimeException('تعذر حفظ جدول دوام الموظف.');
    }
    $workdays = array_values(array_unique(array_filter(
        array_map('intval', $workdays),
        static fn(int $weekday): bool => $weekday >= 1 && $weekday <= 7
    )));
    if (!$workdays) {
        throw new RuntimeException('حدد يوم دوام واحداً على الأقل للموظف.');
    }

    $pdo->prepare('DELETE FROM employee_work_schedules WHERE employee_id=?')->execute([$employeeId]);
    $statement = $pdo->prepare(
        'INSERT INTO employee_work_schedules
         (employee_id,weekday,is_working,required_shifts,first_shift_start,first_shift_end,second_shift_start,second_shift_end,created_at)
         VALUES (?,?,?,?,?,?,?,?,NOW())'
    );
    $requiredShifts = $employeeType === 'driver' ? 2 : 1;
    foreach (array_keys(attendance_weekday_labels()) as $weekday) {
        $statement->execute([
            $employeeId,
            $weekday,
            in_array($weekday, $workdays, true) ? 1 : 0,
            $requiredShifts,
            $shiftValues['first_shift_start'] ?? null,
            $shiftValues['first_shift_end'] ?? null,
            $shiftValues['second_shift_start'] ?? null,
            $shiftValues['second_shift_end'] ?? null,
        ]);
    }
}

function attendance_month_bounds(string $payrollMonth, ?string $asOf = null): array
{
    $month = DateTimeImmutable::createFromFormat('!Y-m-d', $payrollMonth);
    if (!$month || $month->format('Y-m-d') !== $payrollMonth) {
        throw new RuntimeException('شهر الحضور غير صحيح.');
    }
    $start = $month->modify('first day of this month');
    $end = $month->modify('last day of this month');
    $limit = new DateTimeImmutable($asOf ?: date('Y-m-d'));
    if ($limit < $end) {
        $end = $limit;
    }
    return [$start, $end];
}

function attendance_monthly_summaries(PDO $pdo, array $employees, string $payrollMonth, ?string $asOf = null): array
{
    if (!$employees) {
        return [];
    }
    [$monthStart, $monthEnd] = attendance_month_bounds($payrollMonth, $asOf);
    $employeeIds = array_values(array_unique(array_filter(array_map(
        static fn(array $employee): int => (int) ($employee['id'] ?? 0),
        $employees
    ))));
    if (!$employeeIds) {
        return [];
    }

    $placeholders = implode(',', array_fill(0, count($employeeIds), '?'));
    $scheduleRows = fetch_all(
        $pdo,
        "SELECT * FROM employee_work_schedules WHERE employee_id IN ({$placeholders}) ORDER BY employee_id,weekday",
        $employeeIds
    );
    $scheduleByEmployee = [];
    foreach ($scheduleRows as $row) {
        $scheduleByEmployee[(int) $row['employee_id']][(int) $row['weekday']] = $row;
    }

    $rangeStart = $monthStart->format('Y-m-d');
    $rangeEnd = $monthEnd->format('Y-m-d');
    $holidays = $monthEnd >= $monthStart
        ? fetch_all(
            $pdo,
            'SELECT holiday_date,name FROM hr_holidays WHERE deleted_at IS NULL AND holiday_date BETWEEN ? AND ? ORDER BY holiday_date',
            [$rangeStart, $rangeEnd]
        )
        : [];
    $holidayMap = [];
    foreach ($holidays as $holiday) {
        $holidayMap[(string) $holiday['holiday_date']] = (string) $holiday['name'];
    }

    $leaveRows = $monthEnd >= $monthStart
        ? fetch_all(
            $pdo,
            "SELECT * FROM employee_leaves
             WHERE employee_id IN ({$placeholders}) AND status='approved' AND deleted_at IS NULL
               AND date_from<=? AND date_to>=?
             ORDER BY CASE WHEN leave_type='unpaid' THEN 0 ELSE 1 END,id",
            [...$employeeIds, $rangeEnd, $rangeStart]
        )
        : [];
    $leaveMap = [];
    foreach ($leaveRows as $leave) {
        $from = new DateTimeImmutable(max($rangeStart, (string) $leave['date_from']));
        $to = new DateTimeImmutable(min($rangeEnd, (string) $leave['date_to']));
        for ($cursor = $from; $cursor <= $to; $cursor = $cursor->modify('+1 day')) {
            $key = (int) $leave['employee_id'] . '|' . $cursor->format('Y-m-d');
            if (!isset($leaveMap[$key]) || ($leave['leave_type'] ?? '') === 'unpaid') {
                $leaveMap[$key] = $leave;
            }
        }
    }

    $attendanceRows = $monthEnd >= $monthStart
        ? fetch_all(
            $pdo,
            "SELECT * FROM employee_attendance_days
             WHERE employee_id IN ({$placeholders}) AND attendance_date BETWEEN ? AND ?",
            [...$employeeIds, $rangeStart, $rangeEnd]
        )
        : [];
    $attendanceMap = [];
    $employeesWithEvents = [];
    foreach ($attendanceRows as $row) {
        $employeeId = (int) $row['employee_id'];
        $attendanceMap[$employeeId . '|' . $row['attendance_date']] = $row;
        $employeesWithEvents[$employeeId] = true;
    }

    $summaries = [];
    foreach ($employees as $employee) {
        $employeeId = (int) ($employee['id'] ?? 0);
        if ($employeeId <= 0) {
            continue;
        }
        $schedule = $scheduleByEmployee[$employeeId] ?? attendance_default_schedule($employee);
        $linked = trim((string) ($employee['biometric_code'] ?? '')) !== '' || isset($employeesWithEvents[$employeeId]);
        $summary = [
            'employee_id' => $employeeId,
            'linked' => $linked,
            'can_apply' => $linked,
            'scheduled_days' => 0.0,
            'present_days' => 0.0,
            'absence_days' => 0.0,
            'paid_leave_days' => 0.0,
            'unpaid_leave_days' => 0.0,
            'holiday_days' => 0.0,
            'incomplete_days' => 0.0,
            'details' => [],
            'period_to' => $rangeEnd,
        ];
        $employeeStart = $monthStart;
        $hireDate = trim((string) ($employee['hire_date'] ?? ''));
        if ($hireDate !== '' && preg_match('/^\d{4}-\d{2}-\d{2}$/', $hireDate) && $hireDate > $employeeStart->format('Y-m-d')) {
            $employeeStart = new DateTimeImmutable($hireDate);
        }
        if ($monthEnd < $employeeStart) {
            $summaries[$employeeId] = $summary;
            continue;
        }

        for ($cursor = $employeeStart; $cursor <= $monthEnd; $cursor = $cursor->modify('+1 day')) {
            $date = $cursor->format('Y-m-d');
            $weekday = (int) $cursor->format('N');
            $daySchedule = $schedule[$weekday] ?? ['is_working' => 0, 'required_shifts' => 1];
            if ((int) ($daySchedule['is_working'] ?? 0) !== 1) {
                continue;
            }
            if (isset($holidayMap[$date])) {
                $summary['holiday_days']++;
                $summary['details'][] = ['date' => $date, 'status' => 'holiday', 'label' => $holidayMap[$date]];
                continue;
            }

            $summary['scheduled_days']++;
            $leave = $leaveMap[$employeeId . '|' . $date] ?? null;
            if ($leave) {
                if (($leave['leave_type'] ?? '') === 'unpaid') {
                    $summary['unpaid_leave_days']++;
                    if ($linked) {
                        $summary['absence_days']++;
                    }
                    $summary['details'][] = ['date' => $date, 'status' => 'unpaid_leave'];
                } else {
                    $summary['paid_leave_days']++;
                    $summary['details'][] = ['date' => $date, 'status' => 'paid_leave'];
                }
                continue;
            }

            $day = $attendanceMap[$employeeId . '|' . $date] ?? null;
            if (!$day) {
                if ($linked) {
                    $summary['absence_days']++;
                    $summary['details'][] = ['date' => $date, 'status' => 'absent'];
                } else {
                    $summary['details'][] = ['date' => $date, 'status' => 'unlinked'];
                }
                continue;
            }

            $punches = max(0, (int) ($day['punches_count'] ?? 0));
            $requiredShifts = max(1, min(2, (int) ($daySchedule['required_shifts'] ?? 1)));
            if ($requiredShifts === 2) {
                $completedShifts = min(2.0, floor($punches / 2));
                $credit = $completedShifts / 2;
                if ($credit < 1.0) {
                    $summary['incomplete_days']++;
                    $credit = max(0.5, $credit);
                }
                $summary['present_days'] += $credit;
                if ($linked) {
                    $summary['absence_days'] += 1 - $credit;
                }
                $summary['details'][] = [
                    'date' => $date,
                    'status' => $credit >= 1 ? 'present' : 'partial',
                    'punches' => $punches,
                    'credit' => $credit,
                ];
                continue;
            }

            $summary['present_days']++;
            $incomplete = ($day['attendance_status'] ?? '') !== 'present' || $punches < 2;
            if ($incomplete) {
                $summary['incomplete_days']++;
            }
            $summary['details'][] = [
                'date' => $date,
                'status' => $incomplete ? 'incomplete' : 'present',
                'punches' => $punches,
                'credit' => 1,
            ];
        }

        foreach (['scheduled_days', 'present_days', 'absence_days', 'paid_leave_days', 'unpaid_leave_days', 'holiday_days', 'incomplete_days'] as $field) {
            $summary[$field] = round((float) $summary[$field], 2);
        }
        $summaries[$employeeId] = $summary;
    }
    return $summaries;
}

function attendance_payroll_snapshots(PDO $pdo, int $runId): array
{
    if ($runId <= 0) {
        return [];
    }
    $rows = fetch_all($pdo, 'SELECT * FROM payroll_attendance_snapshots WHERE payroll_run_id=?', [$runId]);
    $snapshots = [];
    foreach ($rows as $row) {
        $row['details'] = json_decode((string) ($row['details_json'] ?? ''), true) ?: [];
        $snapshots[(int) $row['employee_id']] = $row;
    }
    return $snapshots;
}

function attendance_save_payroll_snapshot(
    PDO $pdo,
    int $runId,
    int $employeeId,
    string $source,
    float $appliedAbsence,
    ?array $summary = null
): void {
    $source = $source === 'biometric' ? 'biometric' : 'manual';
    $summary ??= [];
    $values = [
        $runId,
        $employeeId,
        $source,
        (float) ($summary['scheduled_days'] ?? 0),
        (float) ($summary['present_days'] ?? 0),
        (float) ($summary['absence_days'] ?? $appliedAbsence),
        $appliedAbsence,
        (float) ($summary['paid_leave_days'] ?? 0),
        (float) ($summary['unpaid_leave_days'] ?? 0),
        (float) ($summary['holiday_days'] ?? 0),
        (float) ($summary['incomplete_days'] ?? 0),
        json_encode($summary['details'] ?? [], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
    ];
    if ($pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite') {
        $sql = "INSERT INTO payroll_attendance_snapshots
                (payroll_run_id,employee_id,source,scheduled_days,present_days,calculated_absence_days,applied_absence_days,paid_leave_days,unpaid_leave_days,holiday_days,incomplete_days,details_json,created_at)
                VALUES (?,?,?,?,?,?,?,?,?,?,?,?,NOW())
                ON CONFLICT(payroll_run_id,employee_id) DO UPDATE SET
                source=excluded.source,scheduled_days=excluded.scheduled_days,present_days=excluded.present_days,
                calculated_absence_days=excluded.calculated_absence_days,applied_absence_days=excluded.applied_absence_days,
                paid_leave_days=excluded.paid_leave_days,unpaid_leave_days=excluded.unpaid_leave_days,
                holiday_days=excluded.holiday_days,incomplete_days=excluded.incomplete_days,
                details_json=excluded.details_json,updated_at=NOW()";
    } else {
        $sql = "INSERT INTO payroll_attendance_snapshots
                (payroll_run_id,employee_id,source,scheduled_days,present_days,calculated_absence_days,applied_absence_days,paid_leave_days,unpaid_leave_days,holiday_days,incomplete_days,details_json,created_at)
                VALUES (?,?,?,?,?,?,?,?,?,?,?,?,NOW())
                ON DUPLICATE KEY UPDATE
                source=VALUES(source),scheduled_days=VALUES(scheduled_days),present_days=VALUES(present_days),
                calculated_absence_days=VALUES(calculated_absence_days),applied_absence_days=VALUES(applied_absence_days),
                paid_leave_days=VALUES(paid_leave_days),unpaid_leave_days=VALUES(unpaid_leave_days),
                holiday_days=VALUES(holiday_days),incomplete_days=VALUES(incomplete_days),
                details_json=VALUES(details_json),updated_at=NOW()";
    }
    $pdo->prepare($sql)->execute($values);
}
