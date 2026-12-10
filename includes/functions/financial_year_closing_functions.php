<?php
declare(strict_types=1);

function financial_year_closing_column_definitions(): array
{
    return [
        'academic_year_id' => 'BIGINT UNSIGNED NULL',
        'next_academic_year_id' => 'BIGINT UNSIGNED NULL',
        'closing_voucher_id' => 'BIGINT UNSIGNED NULL',
        'result_account_id' => 'BIGINT UNSIGNED NULL',
        'period_start' => 'DATE NULL',
        'period_end' => 'DATE NULL',
        'total_revenue' => 'DECIMAL(14,2) NOT NULL DEFAULT 0',
        'total_expenses' => 'DECIMAL(14,2) NOT NULL DEFAULT 0',
        'net_result' => 'DECIMAL(14,2) NOT NULL DEFAULT 0',
        'archived_students_count' => 'INT UNSIGNED NOT NULL DEFAULT 0',
        'opened_students_count' => 'INT UNSIGNED NOT NULL DEFAULT 0',
        'outstanding_students_count' => 'INT UNSIGNED NOT NULL DEFAULT 0',
        'outstanding_amount' => 'DECIMAL(14,2) NOT NULL DEFAULT 0',
        'status' => "ENUM('completed','reversed') NOT NULL DEFAULT 'completed'",
        'notes' => 'VARCHAR(500) NULL',
        'closed_by' => 'BIGINT UNSIGNED NULL',
        'closed_at' => 'DATETIME NULL',
        'created_at' => 'TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP',
        'updated_at' => 'TIMESTAMP NULL DEFAULT NULL ON UPDATE CURRENT_TIMESTAMP',
        'deleted_at' => 'TIMESTAMP NULL DEFAULT NULL',
    ];
}

function financial_year_closing_missing_columns(PDO $pdo): array
{
    if (!database_table_exists($pdo, 'financial_year_closures')) {
        return array_keys(financial_year_closing_column_definitions());
    }

    return array_values(array_filter(
        array_keys(financial_year_closing_column_definitions()),
        static fn(string $column): bool => !database_column_exists($pdo, 'financial_year_closures', $column)
    ));
}

function ensure_financial_year_closing_schema(PDO $pdo, bool $strict = false): void
{
    try {
        if (!database_table_exists($pdo, 'financial_year_closures')) {
            $pdo->exec(
                "CREATE TABLE IF NOT EXISTS financial_year_closures (
                    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                    academic_year_id BIGINT UNSIGNED NOT NULL,
                    next_academic_year_id BIGINT UNSIGNED NOT NULL,
                    closing_voucher_id BIGINT UNSIGNED NULL,
                    result_account_id BIGINT UNSIGNED NULL,
                    period_start DATE NOT NULL,
                    period_end DATE NOT NULL,
                    total_revenue DECIMAL(14,2) NOT NULL DEFAULT 0,
                    total_expenses DECIMAL(14,2) NOT NULL DEFAULT 0,
                    net_result DECIMAL(14,2) NOT NULL DEFAULT 0,
                    archived_students_count INT UNSIGNED NOT NULL DEFAULT 0,
                    opened_students_count INT UNSIGNED NOT NULL DEFAULT 0,
                    outstanding_students_count INT UNSIGNED NOT NULL DEFAULT 0,
                    outstanding_amount DECIMAL(14,2) NOT NULL DEFAULT 0,
                    status ENUM('completed','reversed') NOT NULL DEFAULT 'completed',
                    notes VARCHAR(500) NULL,
                    closed_by BIGINT UNSIGNED NULL,
                    closed_at DATETIME NOT NULL,
                    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
                    updated_at TIMESTAMP NULL DEFAULT NULL ON UPDATE CURRENT_TIMESTAMP,
                    deleted_at TIMESTAMP NULL DEFAULT NULL,
                    UNIQUE KEY uq_financial_closure_year (academic_year_id),
                    INDEX idx_financial_closure_next_year (next_academic_year_id),
                    INDEX idx_financial_closure_voucher (closing_voucher_id),
                    CONSTRAINT fk_financial_closure_year FOREIGN KEY (academic_year_id) REFERENCES academic_years(id),
                    CONSTRAINT fk_financial_closure_next_year FOREIGN KEY (next_academic_year_id) REFERENCES academic_years(id),
                    CONSTRAINT fk_financial_closure_voucher FOREIGN KEY (closing_voucher_id) REFERENCES vouchers(id) ON DELETE SET NULL,
                    CONSTRAINT fk_financial_closure_result_account FOREIGN KEY (result_account_id) REFERENCES accounts(id) ON DELETE SET NULL,
                    CONSTRAINT fk_financial_closure_user FOREIGN KEY (closed_by) REFERENCES users(id) ON DELETE SET NULL
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
            );
        } else {
            foreach (financial_year_closing_column_definitions() as $column => $definition) {
                if (!database_column_exists($pdo, 'financial_year_closures', $column)) {
                    $pdo->exec(
                        'ALTER TABLE `financial_year_closures` ADD COLUMN `' . $column . '` ' . $definition
                    );
                }
            }
            if (!database_index_exists($pdo, 'financial_year_closures', 'idx_financial_closure_next_year')) {
                $pdo->exec(
                    'ALTER TABLE `financial_year_closures` ADD INDEX `idx_financial_closure_next_year` (`next_academic_year_id`)'
                );
            }
            if (!database_index_exists($pdo, 'financial_year_closures', 'idx_financial_closure_voucher')) {
                $pdo->exec(
                    'ALTER TABLE `financial_year_closures` ADD INDEX `idx_financial_closure_voucher` (`closing_voucher_id`)'
                );
            }
        }
    } catch (Throwable $exception) {
        error_log('[financial-year-closing-schema] ' . $exception->getMessage());
        if ($strict) {
            throw new RuntimeException(
                'تعذر تحديث بنية إقفال السنة. استورد ملف التحديث '
                . 'database/migrations/2026_07_25_financial_year_closing_compat.sql ثم أعد المحاولة.',
                0,
                $exception
            );
        }
        return;
    }

    $missingColumns = financial_year_closing_missing_columns($pdo);
    if ($strict && $missingColumns) {
        throw new RuntimeException(
            'بنية جدول إقفال السنة ناقصة: ' . implode('، ', $missingColumns)
            . '. استورد ملف تحديث إقفال السنة ثم أعد المحاولة.'
        );
    }
}

function financial_year_next_defaults(array $currentYear): array
{
    $start = new DateTimeImmutable((string) $currentYear['start_date']);
    $end = new DateTimeImmutable((string) $currentYear['end_date']);
    $nextStart = $start->modify('+1 year');
    $nextEnd = $end->modify('+1 year');

    return [
        'name' => $nextStart->format('Y') . '-' . $nextEnd->format('Y'),
        'start_date' => $nextStart->format('Y-m-d'),
        'end_date' => $nextEnd->format('Y-m-d'),
        'period_end' => $nextStart->modify('-1 day')->format('Y-m-d'),
    ];
}

function financial_year_reporting_period(array $academicYear): array
{
    $startDate = trim((string) ($academicYear['start_date'] ?? ''));
    $parsedStart = DateTimeImmutable::createFromFormat('!Y-m-d', $startDate);
    if (!$parsedStart || $parsedStart->format('Y-m-d') !== $startDate) {
        throw new RuntimeException('تعذر تحديد بداية الفترة المالية للسنة الدراسية.');
    }

    return [
        'start_date' => $parsedStart->format('Y-m-d'),
        'end_date' => $parsedStart->modify('+1 year -1 day')->format('Y-m-d'),
    ];
}

function sync_financial_year_reporting_settings(PDO $pdo, array $academicYear): array
{
    $period = financial_year_reporting_period($academicYear);
    $save = $pdo->prepare(
        "INSERT INTO system_settings
            (setting_key, setting_value, setting_type, group_name, is_public, created_at)
         VALUES (?, ?, 'text', 'finance', 0, NOW())
         ON DUPLICATE KEY UPDATE
            setting_value = VALUES(setting_value),
            setting_type = 'text',
            group_name = 'finance',
            is_public = 0,
            deleted_at = NULL,
            updated_at = NOW()"
    );
    $save->execute(['financial_year_start_date', $period['start_date']]);
    $save->execute(['financial_year_end_date', $period['end_date']]);

    return $period;
}

function financial_year_reporting_settings_match(PDO $pdo, array $academicYear): bool
{
    $period = financial_year_reporting_period($academicYear);
    $settings = fetch_all(
        $pdo,
        "SELECT setting_key, setting_value
         FROM system_settings
         WHERE setting_key IN ('financial_year_start_date', 'financial_year_end_date')
           AND deleted_at IS NULL"
    );
    $values = array_column($settings, 'setting_value', 'setting_key');

    return ($values['financial_year_start_date'] ?? '') === $period['start_date']
        && ($values['financial_year_end_date'] ?? '') === $period['end_date'];
}

function financial_period_is_opened_successor(array $closure, int $currentAcademicYearId, string $movementDate): bool
{
    $nextAcademicYearId = (int) ($closure['next_academic_year_id'] ?? 0);
    $closedAt = trim((string) ($closure['closed_at'] ?? ''));
    $closedDate = $closedAt !== '' ? substr($closedAt, 0, 10) : '';

    return $nextAcademicYearId > 0
        && $currentAcademicYearId === $nextAcademicYearId
        && preg_match('/^\d{4}-\d{2}-\d{2}$/', $closedDate) === 1
        && $movementDate >= $closedDate;
}

function assert_financial_period_is_open(PDO $pdo, string $movementDate): void
{
    if (!database_table_exists($pdo, 'financial_year_closures')) {
        return;
    }
    $closure = fetch_one(
        $pdo,
        "SELECT financial_year_closures.period_start, financial_year_closures.period_end,
                financial_year_closures.next_academic_year_id, financial_year_closures.closed_at,
                academic_years.name
         FROM financial_year_closures
         INNER JOIN academic_years ON academic_years.id = financial_year_closures.academic_year_id
         WHERE financial_year_closures.status = 'completed'
           AND financial_year_closures.deleted_at IS NULL
           AND ? BETWEEN financial_year_closures.period_start AND financial_year_closures.period_end
         ORDER BY financial_year_closures.period_end DESC
         LIMIT 1",
        [$movementDate]
    );
    if ($closure) {
        $currentAcademicYearId = (int) fetch_value(
            $pdo,
            "SELECT id FROM academic_years
             WHERE is_current = 1 AND status = 'active' AND deleted_at IS NULL
             ORDER BY start_date DESC, id DESC
             LIMIT 1",
            [],
            0
        );
        if (financial_period_is_opened_successor($closure, $currentAcademicYearId, $movementDate)) {
            return;
        }
        throw new RuntimeException(
            'الفترة المالية للسنة ' . $closure['name'] . ' مقفلة حتى '
            . short_date((string) $closure['period_end']) . '، ولا يمكن تسجيل حركة بهذا التاريخ.'
        );
    }
}

function financial_year_closing_account_balances(PDO $pdo, string $periodEnd): array
{
    $rows = fetch_all(
        $pdo,
        "SELECT accounts.id, accounts.code, accounts.name, account_types.slug,
                COALESCE(SUM(financial_movements.debit), 0) AS total_debit,
                COALESCE(SUM(financial_movements.credit), 0) AS total_credit
         FROM accounts
         INNER JOIN account_types ON account_types.id = accounts.account_type_id
         LEFT JOIN financial_movements
           ON financial_movements.account_id = accounts.id
          AND financial_movements.deleted_at IS NULL
          AND financial_movements.movement_date <= ?
         WHERE accounts.deleted_at IS NULL
           AND account_types.deleted_at IS NULL
           AND account_types.slug IN ('revenue', 'expenses')
         GROUP BY accounts.id, accounts.code, accounts.name, account_types.slug
         ORDER BY account_types.slug, accounts.code",
        [$periodEnd]
    );

    $balances = [];
    foreach ($rows as $row) {
        $debit = round((float) $row['total_debit'], 2);
        $credit = round((float) $row['total_credit'], 2);
        $naturalBalance = $row['slug'] === 'revenue' ? $credit - $debit : $debit - $credit;
        if (abs($naturalBalance) < 0.005) {
            continue;
        }
        $row['natural_balance'] = round($naturalBalance, 2);
        $balances[] = $row;
    }

    return $balances;
}

function financial_year_closing_preview(PDO $pdo, array $currentYear, string $periodEnd): array
{
    $yearId = (int) $currentYear['id'];
    $balances = financial_year_closing_account_balances($pdo, $periodEnd);
    $totalRevenue = 0.0;
    $totalExpenses = 0.0;
    foreach ($balances as $account) {
        if ($account['slug'] === 'revenue') {
            $totalRevenue += (float) $account['natural_balance'];
        } else {
            $totalExpenses += (float) $account['natural_balance'];
        }
    }

    $studentsCount = (int) fetch_value(
        $pdo,
        'SELECT COUNT(*) FROM students WHERE academic_year_id = ? AND deleted_at IS NULL',
        [$yearId],
        0
    );
    $outstanding = fetch_one(
        $pdo,
        "SELECT COUNT(DISTINCT student_id) AS students_count,
                COALESCE(SUM(GREATEST(remaining_amount, 0)), 0) AS amount
         FROM installments
         WHERE academic_year_id = ?
           AND deleted_at IS NULL
           AND status NOT IN ('void', 'full_exempt')
           AND remaining_amount > 0",
        [$yearId]
    ) ?? [];

    return [
        'accounts' => $balances,
        'students_count' => $studentsCount,
        'outstanding_students_count' => (int) ($outstanding['students_count'] ?? 0),
        'outstanding_amount' => round((float) ($outstanding['amount'] ?? 0), 2),
        'total_revenue' => round($totalRevenue, 2),
        'total_expenses' => round($totalExpenses, 2),
        'net_result' => round($totalRevenue - $totalExpenses, 2),
    ];
}

function ensure_financial_result_account(PDO $pdo, int $academicYearId, string $yearName): int
{
    $equityType = fetch_one($pdo, "SELECT id FROM account_types WHERE slug = 'equity' AND deleted_at IS NULL LIMIT 1");
    if (!$equityType) {
        $pdo->prepare(
            "INSERT INTO account_types (name, slug, normal_balance, created_at)
             VALUES ('حقوق ملكية', 'equity', 'credit', NOW())"
        )->execute();
        $equityTypeId = (int) $pdo->lastInsertId();
    } else {
        $equityTypeId = (int) $equityType['id'];
    }

    $root = fetch_one($pdo, "SELECT id FROM accounts WHERE code = '3000' LIMIT 1");
    if (!$root) {
        $pdo->prepare(
            "INSERT INTO accounts (account_type_id, parent_id, code, name, status, created_at)
             VALUES (?, NULL, '3000', 'حقوق الملكية', 'active', NOW())"
        )->execute([$equityTypeId]);
        $rootId = (int) $pdo->lastInsertId();
    } else {
        $rootId = (int) $root['id'];
        $pdo->prepare("UPDATE accounts SET deleted_at = NULL, status = 'active', updated_at = NOW() WHERE id = ?")
            ->execute([$rootId]);
    }

    $carried = fetch_one($pdo, "SELECT id FROM accounts WHERE code = '3100' LIMIT 1");
    if (!$carried) {
        $pdo->prepare(
            "INSERT INTO accounts (account_type_id, parent_id, code, name, status, created_at)
             VALUES (?, ?, '3100', 'أرباح وخسائر مرحلة', 'active', NOW())"
        )->execute([$equityTypeId, $rootId]);
        $carriedId = (int) $pdo->lastInsertId();
    } else {
        $carriedId = (int) $carried['id'];
        $pdo->prepare(
            "UPDATE accounts SET account_type_id = ?, parent_id = ?, deleted_at = NULL, status = 'active', updated_at = NOW()
             WHERE id = ?"
        )->execute([$equityTypeId, $rootId, $carriedId]);
    }

    $code = '3100-Y' . $academicYearId;
    $annual = fetch_one($pdo, 'SELECT id FROM accounts WHERE code = ? LIMIT 1', [$code]);
    if ($annual) {
        $pdo->prepare(
            "UPDATE accounts SET name = ?, account_type_id = ?, parent_id = ?, deleted_at = NULL, status = 'active', updated_at = NOW()
             WHERE id = ?"
        )->execute(['نتيجة السنة المالية ' . $yearName, $equityTypeId, $carriedId, (int) $annual['id']]);
        return (int) $annual['id'];
    }

    $pdo->prepare(
        "INSERT INTO accounts (account_type_id, parent_id, code, name, status, created_at)
         VALUES (?, ?, ?, ?, 'active', NOW())"
    )->execute([$equityTypeId, $carriedId, $code, 'نتيجة السنة المالية ' . $yearName]);

    return (int) $pdo->lastInsertId();
}

function financial_year_closing_entries(array $accountBalances, int $resultAccountId, string $yearName): array
{
    $entries = [];
    $totalDebit = 0.0;
    $totalCredit = 0.0;
    foreach ($accountBalances as $account) {
        $balance = round((float) $account['natural_balance'], 2);
        if (abs($balance) < 0.005) {
            continue;
        }
        $debit = 0.0;
        $credit = 0.0;
        if ($account['slug'] === 'revenue') {
            $debit = max(0.0, $balance);
            $credit = max(0.0, -$balance);
        } else {
            $credit = max(0.0, $balance);
            $debit = max(0.0, -$balance);
        }
        $entries[] = [
            'account_id' => (int) $account['id'],
            'debit' => $debit,
            'credit' => $credit,
            'description' => 'إقفال ' . $account['name'] . ' للسنة ' . $yearName,
        ];
        $totalDebit += $debit;
        $totalCredit += $credit;
    }

    $difference = round($totalDebit - $totalCredit, 2);
    if (abs($difference) >= 0.005) {
        $entries[] = [
            'account_id' => $resultAccountId,
            'debit' => $difference < 0 ? abs($difference) : 0,
            'credit' => $difference > 0 ? $difference : 0,
            'description' => 'صافي نتيجة السنة المالية ' . $yearName,
        ];
    }

    if ($entries) {
        ensure_balanced_entries($entries);
    }
    return $entries;
}

function close_financial_year_and_open_next(PDO $pdo, array $data, int $userId): array
{
    $currentYearId = (int) ($data['academic_year_id'] ?? 0);
    $nextName = clean_string($data['next_name'] ?? '');
    $nextStart = clean_string($data['next_start_date'] ?? '');
    $nextEnd = clean_string($data['next_end_date'] ?? '');
    $periodEnd = clean_string($data['period_end'] ?? '');
    $notes = clean_string($data['notes'] ?? '');

    if ($currentYearId <= 0 || $nextName === '' || $nextStart === '' || $nextEnd === '' || $periodEnd === '') {
        throw new RuntimeException('بيانات الإقفال وفتح السنة الجديدة غير مكتملة.');
    }
    foreach ([$nextStart, $nextEnd, $periodEnd] as $date) {
        $parsed = DateTimeImmutable::createFromFormat('!Y-m-d', $date);
        if (!$parsed || $parsed->format('Y-m-d') !== $date) {
            throw new RuntimeException('أحد تواريخ الإقفال أو السنة الجديدة غير صحيح.');
        }
    }
    if ($nextEnd < $nextStart) {
        throw new RuntimeException('نهاية السنة الجديدة يجب أن تكون بعد بدايتها.');
    }

    // DDL may implicitly commit in MySQL, so schema preparation must finish
    // before the atomic closing transaction starts.
    ensure_financial_year_closing_schema($pdo, true);
    $stage = 'بدء المعاملة';
    $pdo->beginTransaction();
    try {
        $stage = 'قراءة السنة الحالية';
        $currentYear = fetch_one(
            $pdo,
            'SELECT * FROM academic_years WHERE id = ? AND is_current = 1 AND deleted_at IS NULL FOR UPDATE',
            [$currentYearId]
        );
        if (!$currentYear) {
            throw new RuntimeException('السنة المحددة لم تعد السنة الحالية. حدّث الصفحة وأعد المحاولة.');
        }
        if ($nextStart <= (string) $currentYear['start_date'] || $periodEnd < (string) $currentYear['start_date']) {
            throw new RuntimeException('تاريخ الإقفال والسنة الجديدة يجب أن يكونا بعد بداية السنة الحالية.');
        }
        if ($periodEnd >= $nextStart) {
            throw new RuntimeException('تاريخ الإقفال يجب أن يسبق بداية السنة الجديدة.');
        }
        if ((int) fetch_value(
            $pdo,
            "SELECT COUNT(*) FROM financial_year_closures
             WHERE academic_year_id = ? AND status = 'completed' AND deleted_at IS NULL",
            [$currentYearId],
            0
        ) > 0) {
            throw new RuntimeException('تم إقفال هذه السنة سابقاً، ولا يمكن تكرار الإقفال.');
        }

        $stage = 'إعداد السنة الدراسية الجديدة';
        $nextYear = academic_year_create_or_restore(
            $pdo,
            $nextName,
            $nextStart,
            $nextEnd,
            'active'
        );
        $nextYearId = (int) $nextYear['id'];

        $stage = 'استكمال قيود السنة المنتهية وتصفير المقبوضات المقدمة';
        $closingYearRecognition = recognize_started_academic_year_deferred_revenue(
            $pdo,
            $currentYearId,
            $userId,
            true
        ) ?? [];
        assert_academic_year_opening_recognition_complete(
            $closingYearRecognition,
            (string) $currentYear['name'],
            false,
            false
        );
        $closingYearReconciliation = $closingYearRecognition['deferred_account_reconciliation'] ?? [
            'amount_reconciled' => 0.0,
            'remaining_balance' => 0.0,
            'voucher_id' => null,
        ];

        $stage = 'احتساب أرصدة الإيرادات والمصروفات';
        $preview = financial_year_closing_preview($pdo, $currentYear, $periodEnd);
        $stage = 'إنشاء حساب نتيجة السنة';
        $resultAccountId = ensure_financial_result_account($pdo, $currentYearId, (string) $currentYear['name']);

        $stage = 'تسجيل عملية إقفال السنة';
        $pdo->prepare(
            "INSERT INTO financial_year_closures
                (academic_year_id, next_academic_year_id, result_account_id, period_start, period_end,
                 total_revenue, total_expenses, net_result, archived_students_count,
                 outstanding_students_count, outstanding_amount, notes, closed_by, closed_at, created_at)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, NOW(), NOW())"
        )->execute([
            $currentYearId,
            $nextYearId,
            $resultAccountId,
            (string) $currentYear['start_date'],
            $periodEnd,
            $preview['total_revenue'],
            $preview['total_expenses'],
            $preview['net_result'],
            $preview['students_count'],
            $preview['outstanding_students_count'],
            $preview['outstanding_amount'],
            $notes ?: null,
            $userId ?: null,
        ]);
        $closureId = (int) $pdo->lastInsertId();

        $stage = 'إعداد قيد الإقفال المحاسبي';
        $entries = financial_year_closing_entries(
            $preview['accounts'],
            $resultAccountId,
            (string) $currentYear['name']
        );
        $voucherId = null;
        if ($entries) {
            $stage = 'حفظ قيد الإقفال المحاسبي';
            $voucherId = create_automated_student_voucher($pdo, [
                'type' => 'journal',
                'voucher_date' => $periodEnd,
                'description' => 'قيد إقفال السنة المالية ' . $currentYear['name'],
                'related_module' => 'financial_year_closures',
                'related_id' => $closureId,
                'created_by' => $userId,
                'method' => 'other',
            ], $entries);
            $pdo->prepare('UPDATE financial_year_closures SET closing_voucher_id = ?, updated_at = NOW() WHERE id = ?')
                ->execute([$voucherId, $closureId]);
        }

        $stage = 'أرشفة سجلات الطلاب للسنة الحالية';
        // Preserve a historical placement for every student before changing the active year.
        $pdo->prepare(
            "INSERT INTO student_academic_records
                (student_id, academic_year_id, school_id, stage_id, class_id, result, created_by, created_at)
             SELECT students.id, students.academic_year_id, classes.school_id, classes.stage_id, students.class_id,
                    'active', students.created_by, NOW()
             FROM students
             INNER JOIN classes ON classes.id = students.class_id
             WHERE students.academic_year_id = ? AND students.deleted_at IS NULL
             ON DUPLICATE KEY UPDATE deleted_at = NULL, updated_at = NOW()"
        )->execute([$currentYearId]);

        $stage = 'تفعيل الطلاب المسجلين مسبقاً للسنة الجديدة';
        // Only students already registered/reserved for the new year become current.
        $openStudents = $pdo->prepare(
            "UPDATE students
             INNER JOIN student_academic_records next_record
               ON next_record.student_id = students.id
              AND next_record.academic_year_id = ?
              AND next_record.deleted_at IS NULL
             INNER JOIN classes next_class ON next_class.id = next_record.class_id
             SET students.academic_year_id = next_record.academic_year_id,
                 students.school_id = next_class.school_id,
                 students.stage_id = next_class.stage_id,
                 students.class_id = next_record.class_id,
                 students.updated_at = NOW()
             WHERE students.academic_year_id = ?
               AND students.deleted_at IS NULL"
        );
        $openStudents->execute([$nextYearId, $currentYearId]);
        $openedStudentsCount = $openStudents->rowCount();

        $stage = 'تفعيل السنة الدراسية الجديدة';
        // The opening recognition is executed once below so its full result can
        // be validated and included in the closing audit record.
        academic_year_set_current($pdo, $nextYearId, false);
        $activatedYear = current_academic_year($pdo);
        if ((int) ($activatedYear['id'] ?? 0) !== $nextYearId) {
            throw new RuntimeException('تعذر اعتماد السنة الدراسية الجديدة كسنة تشغيلية بعد الإقفال.');
        }
        $stage = 'إنشاء حسابات السنة الدراسية الجديدة';
        student_receivables_account_id($nextYearId, $pdo);
        academic_year_deferred_revenue_account_id($nextYearId, $pdo);

        $stage = 'إثبات أقساط وخصومات السنة الجديدة وإطفاء المقبوضات المقدمة';
        $openingRecognition = recognize_started_academic_year_deferred_revenue(
            $pdo,
            $nextYearId,
            $userId,
            true
        ) ?? [];
        $stage = 'التحقق من توزيع حجوزات السنة الجديدة';
        assert_academic_year_opening_recognition_complete($openingRecognition, $nextName);

        $stage = 'تحديث نطاق السنة المالية في التقارير';
        $newReportingPeriod = sync_financial_year_reporting_settings($pdo, $activatedYear);

        $stage = 'إنهاء سجل الإقفال';
        $pdo->prepare(
            'UPDATE financial_year_closures SET opened_students_count = ?, updated_at = NOW() WHERE id = ?'
        )->execute([$openedStudentsCount, $closureId]);

        $stage = 'تسجيل سجل التدقيق';
        log_audit($pdo, 'close_financial_year', 'financial_year_closures', $closureId, null, [
            'closed_academic_year_id' => $currentYearId,
            'closed_academic_year' => $currentYear['name'],
            'next_academic_year_id' => $nextYearId,
            'next_academic_year' => $nextName,
            'next_academic_year_operational' => true,
            'closing_voucher_id' => $voucherId,
            'period_end' => $periodEnd,
            'archived_students_count' => $preview['students_count'],
            'opened_students_count' => $openedStudentsCount,
            'outstanding_students_count' => $preview['outstanding_students_count'],
            'outstanding_amount' => $preview['outstanding_amount'],
            'total_revenue' => $preview['total_revenue'],
            'total_expenses' => $preview['total_expenses'],
            'net_result' => $preview['net_result'],
            'closed_year_deferred_amount_reconciled' => (float) ($closingYearReconciliation['amount_reconciled'] ?? 0),
            'closed_year_deferred_remaining_balance' => (float) ($closingYearReconciliation['remaining_balance'] ?? 0),
            'new_year_reservations_recognized' => (int) ($openingRecognition['reservations_recognized'] ?? 0),
            'new_year_payments_recognized' => (int) ($openingRecognition['payments_recognized'] ?? 0),
            'new_year_deferred_amount_recognized' => (float) ($openingRecognition['amount_recognized'] ?? 0),
            'new_year_gross_tuition' => (float) ($openingRecognition['gross_tuition_expected'] ?? 0),
            'new_year_discount_expense' => (float) ($openingRecognition['discount_expense_expected'] ?? 0),
            'new_year_receivables' => (float) ($openingRecognition['receivables_expected'] ?? 0),
            'new_year_unmatched_amount' => (float) ($openingRecognition['amount_unmatched'] ?? 0),
            'new_financial_period_start' => $newReportingPeriod['start_date'],
            'new_financial_period_end' => $newReportingPeriod['end_date'],
        ]);

        $pdo->commit();
        invalidate_financial_ui_cache();
        return array_merge($preview, [
            'closure_id' => $closureId,
            'voucher_id' => $voucherId,
            'next_year_id' => $nextYearId,
            'opened_students_count' => $openedStudentsCount,
            'closing_year_reconciliation' => $closingYearReconciliation,
            'opening_recognition' => $openingRecognition,
            'new_reporting_period' => $newReportingPeriod,
        ]);
    } catch (Throwable $exception) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        if ($exception instanceof PDOException) {
            throw new RuntimeException(
                'توقفت العملية عند مرحلة "' . $stage . '". لم يُحفظ أي جزء من الإقفال.',
                0,
                $exception
            );
        }
        throw $exception;
    }
}
