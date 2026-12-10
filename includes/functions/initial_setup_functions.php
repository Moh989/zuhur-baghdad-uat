<?php
declare(strict_types=1);

function initial_setup_can_execute(?array $user): bool
{
    return factory_reset_can_execute($user);
}

function initial_setup_current_year(?DateTimeInterface $today = null): array
{
    $today ??= new DateTimeImmutable('now');
    $year = (int) $today->format('Y');
    $month = (int) $today->format('n');
    $startYear = $month >= 9 ? $year : $year - 1;

    return [
        'name' => $startYear . '-' . ($startYear + 1),
        'start_date' => $startYear . '-09-01',
        'end_date' => ($startYear + 1) . '-05-31',
    ];
}

function initial_setup_academic_years(?DateTimeInterface $today = null): array
{
    $current = initial_setup_current_year($today);
    $currentStartYear = (int) substr($current['start_date'], 0, 4);
    $years = [];
    foreach ([-1, 0, 1] as $offset) {
        $startYear = $currentStartYear + $offset;
        $years[] = [
            'name' => $startYear . '-' . ($startYear + 1),
            'start_date' => $startYear . '-09-01',
            'end_date' => ($startYear + 1) . '-05-31',
            'is_current' => $offset === 0 ? 1 : 0,
        ];
    }

    return $years;
}

function restore_core_structure(PDO $pdo, bool $restoreSchools = true): array
{
    $accountTypes = [
        ['assets', 'أصول', 'debit'],
        ['liabilities', 'خصوم', 'credit'],
        ['revenue', 'إيرادات', 'credit'],
        ['expenses', 'مصروفات', 'debit'],
        ['equity', 'حقوق ملكية', 'credit'],
        ['clearing', 'حسابات وسيطة', 'debit'],
    ];
    $accounts = [
        ['1000', 'صندوق النقد', 'assets', null],
        ['1010', 'المصرف', 'assets', null],
        ['1020', 'صندوق POS والتحصيل الإلكتروني', 'assets', null],
        ['1030', 'صكوك برسم التحصيل', 'assets', null],
        ['1100', 'الحسابات المدينة', 'assets', null],
        ['1200', 'ذمم الطلاب', 'assets', '1100'],
        ['1210', 'ذمم حجوزات المقاعد', 'assets', '1100'],
        ['1220', 'سلف الموظفين', 'assets', '1100'],
        ['1300', 'دفعات مقدمة للموردين', 'assets', '1100'],
        ['2000', 'الحسابات الدائنة', 'liabilities', null],
        ['2100', 'ذمم الموردين', 'liabilities', '2000'],
        ['2200', 'أقساط مستلمة مقدماً', 'liabilities', '2000'],
        ['2300', 'أمانات وتأمينات مستلمة', 'liabilities', '2000'],
        ['3000', 'حقوق الملكية', 'equity', null],
        ['3100', 'أرباح وخسائر مرحلة', 'equity', '3000'],
        ['4000', 'إيرادات الأقساط الدراسية', 'revenue', null],
        ['4010', 'إيرادات حجز المقاعد', 'revenue', '4000'],
        ['4020', 'إيرادات حجوزات المقاعد الملغاة', 'revenue', '4010'],
        ['4100', 'إيرادات عرضية', 'revenue', null],
        ['5000', 'مصاريف تشغيلية', 'expenses', null],
        ['5010', 'رواتب', 'expenses', '5000'],
        ['5020', 'مصاريف صيانة', 'expenses', '5000'],
        ['5030', 'مصاريف قرطاسية', 'expenses', '5000'],
        ['5040', 'مصاريف خدمات ومرافق', 'expenses', '5000'],
        ['5050', 'مصاريف نقل', 'expenses', '5000'],
        ['5060', 'مصاريف نظافة', 'expenses', '5000'],
        ['5070', 'مصاريف تسويق وإعلانات', 'expenses', '5000'],
        ['5100', 'مصروف تخفيض الأقساط', 'expenses', null],
        ['5200', 'إعفاءات دراسية', 'expenses', null],
        ['6000', 'حسابات وسيطة', 'clearing', null],
        ['6010', 'تسويات التحصيل الإلكتروني', 'clearing', '6000'],
        ['6020', 'فروقات وتسويات معلقة', 'clearing', '6000'],
        ['6030', 'أخرى', 'clearing', '6000'],
    ];
    $schools = [
        [
            'code' => 'PRIMARY-BOYS', 'name' => 'ابتدائي بنين', 'gender' => 'boys', 'level' => 'primary', 'order' => 1,
            'stage' => 'المرحلة الابتدائية - بنين', 'fee' => 1800000, 'classes' => ['الأول الابتدائي', 'الثاني الابتدائي', 'الثالث الابتدائي', 'الرابع الابتدائي', 'الخامس الابتدائي', 'السادس الابتدائي'],
        ],
        [
            'code' => 'PRIMARY-GIRLS', 'name' => 'ابتدائي بنات', 'gender' => 'girls', 'level' => 'primary', 'order' => 2,
            'stage' => 'المرحلة الابتدائية - بنات', 'fee' => 1900000, 'classes' => ['الأول الابتدائي', 'الثاني الابتدائي', 'الثالث الابتدائي', 'الرابع الابتدائي', 'الخامس الابتدائي', 'السادس الابتدائي'],
        ],
        [
            'code' => 'MIDDLE-BOYS', 'name' => 'متوسطة بنين', 'gender' => 'boys', 'level' => 'middle', 'order' => 3,
            'stage' => 'المرحلة المتوسطة - بنين', 'fee' => 2200000, 'classes' => ['الأول المتوسط', 'الثاني المتوسط', 'الثالث المتوسط'],
        ],
        [
            'code' => 'MIDDLE-GIRLS', 'name' => 'متوسطة بنات', 'gender' => 'girls', 'level' => 'middle', 'order' => 4,
            'stage' => 'المرحلة المتوسطة - بنات', 'fee' => 2200000, 'classes' => ['الأول المتوسط', 'الثاني المتوسط', 'الثالث المتوسط'],
        ],
        [
            'code' => 'PREP-BOYS', 'name' => 'إعدادية بنين', 'gender' => 'boys', 'level' => 'preparatory', 'order' => 5,
            'stage' => 'المرحلة الإعدادية - بنين', 'fee' => 2500000, 'classes' => ['الرابع الإعدادي', 'الخامس الإعدادي', 'السادس الإعدادي'],
        ],
        [
            'code' => 'PREP-GIRLS', 'name' => 'إعدادية بنات', 'gender' => 'girls', 'level' => 'preparatory', 'order' => 6,
            'stage' => 'المرحلة الإعدادية - بنات', 'fee' => 2500000, 'classes' => ['الرابع الإعدادي', 'الخامس الإعدادي', 'السادس الإعدادي'],
        ],
    ];

    $result = ['account_types' => 0, 'accounts' => 0, 'schools' => 0, 'stages' => 0, 'classes' => 0, 'academic_year' => false, 'academic_years' => 0];
    $ownsTransaction = !$pdo->inTransaction();
    if ($ownsTransaction) {
        $pdo->beginTransaction();
    }
    try {
        $findType = $pdo->prepare('SELECT id FROM account_types WHERE slug = ? LIMIT 1');
        $insertType = $pdo->prepare(
            "INSERT INTO account_types (name, slug, normal_balance, created_at)
             VALUES (?, ?, ?, NOW())"
        );
        $restoreType = $pdo->prepare('UPDATE account_types SET deleted_at = NULL WHERE id = ?');
        $typeIds = [];
        foreach ($accountTypes as [$slug, $name, $normalBalance]) {
            $findType->execute([$slug]);
            $typeId = (int) $findType->fetchColumn();
            if ($typeId <= 0) {
                $insertType->execute([$name, $slug, $normalBalance]);
                $typeId = (int) $pdo->lastInsertId();
                $result['account_types']++;
            } else {
                $restoreType->execute([$typeId]);
            }
            $typeIds[$slug] = $typeId;
        }

        $findAccount = $pdo->prepare('SELECT id FROM accounts WHERE code = ? LIMIT 1');
        $insertAccount = $pdo->prepare(
            "INSERT INTO accounts (account_type_id, parent_id, code, name, status, created_at)
             VALUES (?, ?, ?, ?, 'active', NOW())"
        );
        $restoreAccount = $pdo->prepare("UPDATE accounts SET deleted_at = NULL, status = 'active', updated_at = NOW() WHERE id = ?");
        $accountIds = [];
        foreach ($accounts as [$code, $name, $typeSlug, $parentCode]) {
            $findAccount->execute([$code]);
            $accountId = (int) $findAccount->fetchColumn();
            if ($accountId <= 0) {
                $insertAccount->execute([$typeIds[$typeSlug], $parentCode ? ($accountIds[$parentCode] ?? null) : null, $code, $name]);
                $accountId = (int) $pdo->lastInsertId();
                $result['accounts']++;
            } else {
                $restoreAccount->execute([$accountId]);
            }
            $accountIds[$code] = $accountId;
        }

        $pdo->exec('UPDATE academic_years SET is_current = 0');
        $yearId = 0;
        $currentYear = initial_setup_current_year();
        foreach (initial_setup_academic_years() as $year) {
            $existingYearId = (int) fetch_value(
                $pdo,
                'SELECT id FROM academic_years WHERE name = ? LIMIT 1',
                [$year['name']],
                0
            );
            if ($existingYearId <= 0) {
                $pdo->prepare(
                    "INSERT INTO academic_years
                        (name, start_date, end_date, is_current, status, created_at)
                     VALUES (?, ?, ?, ?, 'active', NOW())"
                )->execute([
                    $year['name'],
                    $year['start_date'],
                    $year['end_date'],
                    $year['is_current'],
                ]);
                $existingYearId = (int) $pdo->lastInsertId();
                $result['academic_years']++;
            } else {
                $pdo->prepare(
                    "UPDATE academic_years
                     SET start_date = ?, end_date = ?, is_current = ?, status = 'active',
                         deleted_at = NULL, updated_at = NOW()
                     WHERE id = ?"
                )->execute([
                    $year['start_date'],
                    $year['end_date'],
                    $year['is_current'],
                    $existingYearId,
                ]);
            }
            if ((int) $year['is_current'] === 1) {
                $yearId = $existingYearId;
            }
        }
        $result['academic_year'] = $result['academic_years'] > 0;

        if ($restoreSchools) {
            $findSchool = $pdo->prepare('SELECT id FROM schools WHERE code = ? LIMIT 1');
            $insertSchool = $pdo->prepare(
                "INSERT INTO schools (name, code, gender, level_type, sort_order, status, created_at)
                 VALUES (?, ?, ?, ?, ?, 'active', NOW())"
            );
            $restoreSchool = $pdo->prepare("UPDATE schools SET deleted_at = NULL, status = 'active', updated_at = NOW() WHERE id = ?");
            $findStage = $pdo->prepare(
                "SELECT id FROM education_stages
                 WHERE school_id = ? AND name = ?
                 ORDER BY (deleted_at IS NULL) DESC, id
                 LIMIT 1"
            );
            $insertStage = $pdo->prepare(
                "INSERT INTO education_stages (school_id, name, sort_order, status, created_at)
                 VALUES (?, ?, ?, 'active', NOW())"
            );
            $restoreStage = $pdo->prepare("UPDATE education_stages SET deleted_at = NULL, status = 'active', updated_at = NOW() WHERE id = ?");
            $findClass = $pdo->prepare('SELECT id FROM classes WHERE school_id = ? AND name = ? LIMIT 1');
            $insertClass = $pdo->prepare(
                "INSERT INTO classes (school_id, stage_id, name, annual_fee, installments_count, sort_order, status, created_at)
                 VALUES (?, ?, ?, ?, 3, ?, 'active', NOW())"
            );
            $restoreClass = $pdo->prepare(
                "UPDATE classes
                 SET stage_id = ?, deleted_at = NULL, status = 'active', updated_at = NOW()
                 WHERE id = ?"
            );

            foreach ($schools as $school) {
                $findSchool->execute([$school['code']]);
                $schoolId = (int) $findSchool->fetchColumn();
                if ($schoolId <= 0) {
                    $insertSchool->execute([$school['name'], $school['code'], $school['gender'], $school['level'], $school['order']]);
                    $schoolId = (int) $pdo->lastInsertId();
                    $result['schools']++;
                } else {
                    $restoreSchool->execute([$schoolId]);
                }

                $findStage->execute([$schoolId, $school['stage']]);
                $stageId = (int) $findStage->fetchColumn();
                if ($stageId <= 0) {
                    $insertStage->execute([$schoolId, $school['stage'], 1]);
                    $stageId = (int) $pdo->lastInsertId();
                    $result['stages']++;
                } else {
                    $restoreStage->execute([$stageId]);
                }

                foreach ($school['classes'] as $index => $className) {
                    $findClass->execute([$schoolId, $className]);
                    $classId = (int) $findClass->fetchColumn();
                    if ($classId <= 0) {
                        $insertClass->execute([$schoolId, $stageId, $className, $school['fee'], $index + 1]);
                        $result['classes']++;
                    } else {
                        $restoreClass->execute([$stageId, $classId]);
                    }
                }
            }
        }

        $pdo->prepare(
            "INSERT INTO system_settings (setting_key, setting_value, setting_type, group_name, is_public, created_at)
             VALUES ('current_academic_year_id', ?, 'number', 'academic', 1, NOW())
             ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value), updated_at = NOW()"
        )->execute([(string) $yearId]);
        student_receivables_account_id($yearId, $pdo);

        $insertDefaultSetting = $pdo->prepare(
            "INSERT IGNORE INTO system_settings
             (setting_key, setting_value, setting_type, group_name, is_public, created_at)
             VALUES (?, ?, ?, ?, ?, NOW())"
        );
        foreach ([
            ['school_name', APP_NAME, 'text', 'general', 1],
            ['school_address', 'بغداد - العراق', 'text', 'general', 1],
            ['session_lifetime_minutes', '480', 'number', 'security', 0],
            ['currency', 'دينار عراقي', 'text', 'general', 1],
            ['receipt_format', 'REC-{YEAR}-{SEQ}', 'text', 'documents', 0],
            ['voucher_format', 'VCH-{YEAR}-{SEQ}', 'text', 'documents', 0],
            ['notifications_due_days', '7', 'number', 'notifications', 0],
            ['primary_color', '#118C44', 'color', 'branding', 1],
            ['secondary_color', '#FCDB06', 'color', 'branding', 1],
            ['accent_color', '#FCDB06', 'color', 'branding', 1],
            ['print_footer', '', 'text', 'printing', 0],
            ['financial_year_start_date', '2025-09-01', 'text', 'finance', 0],
            ['financial_year_end_date', '2026-08-31', 'text', 'finance', 0],
        ] as [$key, $value, $type, $group, $isPublic]) {
            $insertDefaultSetting->execute([$key, $value, $type, $group, $isPublic]);
        }

        $financialEnd = (new DateTimeImmutable($currentYear['start_date']))
            ->modify('+1 year')
            ->modify('-1 day')
            ->format('Y-m-d');
        $upsertPeriodSetting = $pdo->prepare(
            "INSERT INTO system_settings
                (setting_key, setting_value, setting_type, group_name, is_public, created_at)
             VALUES (?, ?, 'date', 'finance', 0, NOW())
             ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value),
                 deleted_at = NULL, updated_at = NOW()"
        );
        $upsertPeriodSetting->execute(['financial_year_start_date', $currentYear['start_date']]);
        $upsertPeriodSetting->execute(['financial_year_end_date', $financialEnd]);

        if ($ownsTransaction) {
            $pdo->commit();
        }
        return $result;
    } catch (Throwable $exception) {
        if ($ownsTransaction && $pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $exception;
    }
}
