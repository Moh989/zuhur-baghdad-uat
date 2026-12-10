-- بيانات تجريبية/أساسية فقط.
-- لا يفرغ الجداول ولا يحذف بيانات. لا تستخدمه على قاعدة إنتاج إلا إذا كنت متأكد.

-- اختر قاعدة zhoumuxv_system من phpMyAdmin قبل الاستيراد.
-- لا يحتوي الملف عمداً على USE ليتوافق مع صلاحيات cPanel.

SET NAMES utf8mb4 COLLATE utf8mb4_unicode_ci;

INSERT IGNORE INTO roles (id, name, slug, description) VALUES
(1, 'مدير النظام', 'super_admin', 'صلاحيات كاملة على النظام'),
(2, 'الإدارة العليا', 'management', 'إدارة ومراجعة مالية وإدارية'),
(3, 'المحاسب', 'accountant', 'إدارة الحسابات والسندات والتقارير'),
(4, 'أمين الصندوق', 'cashier', 'استلام المدفوعات وطباعة الوصولات'),
(5, 'موظف التسجيل', 'registrar', 'إدارة الطلاب وحجوزات المقاعد'),
(6, 'مشاهد تقارير فقط', 'report_viewer', 'عرض التقارير دون تعديل');

INSERT IGNORE INTO permissions (id, name, slug, module) VALUES
(1, 'إضافة', 'create', 'general'),
(2, 'تعديل', 'edit', 'general'),
(3, 'حذف منطقي', 'delete', 'general'),
(4, 'طباعة', 'print', 'general'),
(5, 'إدارة الطلاب', 'students.manage', 'students'),
(6, 'إدارة المدفوعات', 'payments.manage', 'payments'),
(7, 'إدارة الأقساط', 'installments.manage', 'installments'),
(8, 'إدارة السندات', 'vouchers.manage', 'vouchers'),
(9, 'اعتماد التسويات', 'adjustments.approve', 'vouchers'),
(10, 'رؤية التقارير المالية', 'reports.finance', 'reports'),
(11, 'إدارة المستخدمين', 'users.manage', 'system'),
(12, 'إدارة الإعدادات', 'settings.manage', 'system'),
(13, 'تصدير البيانات', 'export', 'reports'),
(14, 'عرض المدفوعات', 'payments.view', 'payments'),
(15, 'إنشاء مدفوعة', 'payments.create', 'payments'),
(16, 'تعديل مدفوعة', 'payments.edit', 'payments'),
(17, 'إلغاء مدفوعة', 'payments.cancel', 'payments'),
(18, 'طباعة وصولات المدفوعات', 'payments.print', 'payments'),
(19, 'تصدير المدفوعات', 'payments.export', 'payments'),
(20, 'عرض جميع المدفوعات', 'payments.view_all', 'payments'),
(21, 'عرض مدفوعات المستخدم فقط', 'payments.view_own', 'payments'),
(22, 'اعتماد الدفع الزائد', 'payments.approve_overpayment', 'payments'),
(23, 'عرض تقارير المدفوعات', 'payments.view_reports', 'payments');

INSERT IGNORE INTO permissions (slug, name, module, description, created_at) VALUES
('dashboard.view', 'عرض الرئيسية', 'dashboard', 'الدخول إلى صفحة الإحصائيات العامة.', NOW()),
('students.view', 'عرض الطلاب', 'students', 'عرض قائمة الطلاب وملفاتهم.', NOW()),
('students.create', 'إضافة طالب', 'students', 'إنشاء طالب جديد.', NOW()),
('students.edit', 'تعديل طالب', 'students', 'تعديل بيانات الطالب.', NOW()),
('students.delete', 'حذف طالب منطقي', 'students', 'إخفاء الطالب دون حذف السجلات المالية.', NOW()),
('students.import', 'استيراد طلاب Excel', 'students', 'استيراد الطلاب من ملف Excel.', NOW()),
('students.reservations', 'حجز المقاعد', 'students', 'إدارة حجوزات المقاعد وتحويلها إلى طلاب.', NOW()),
('students.reservations.edit', 'تعديل حجز مقعد', 'students', 'تصحيح بيانات حجز المقعد وتغيير تخصيصه قبل تسجيل حركة مالية.', NOW()),
('students.previous', 'ترحيل الطلاب ونتائجهم', 'students', 'اعتماد نتائج الطلاب وترحيل المؤهلين للسنة التالية.', NOW()),
('students.financial', 'السجل المالي للطالب', 'students', 'عرض تبويب الطالب المالي والوصولات.', NOW()),
('installments.view', 'عرض الأقساط', 'installments', 'فتح قائمة الأقساط وتفاصيلها.', NOW()),
('installments.pay', 'تسديد قسط', 'installments', 'تسجيل دفعة على قسط.', NOW()),
('installments.discount', 'إضافة خصم', 'installments', 'إضافة خصم على قسط.', NOW()),
('installments.exemption', 'إضافة إعفاء', 'installments', 'إضافة إعفاء جزئي أو كلي.', NOW()),
('installments.reschedule', 'إعادة جدولة قسط', 'installments', 'تغيير تاريخ استحقاق القسط.', NOW()),
('installments.print', 'طباعة كشف قسط', 'installments', 'طباعة كشف/تفاصيل القسط.', NOW()),
('vouchers.view', 'عرض السندات', 'vouchers', 'عرض قوائم السندات.', NOW()),
('vouchers.create', 'إنشاء سند', 'vouchers', 'إنشاء سند عام حسب نوع الصفحة.', NOW()),
('vouchers.cancel', 'إلغاء سند', 'vouchers', 'إلغاء سند غير مرتبط بمدفوعة.', NOW()),
('vouchers.print', 'طباعة سند', 'vouchers', 'عرض وطباعة السند.', NOW()),
('vouchers.payment.view', 'عرض سندات الصرف', 'vouchers', 'فتح صفحة سند صرف.', NOW()),
('vouchers.payment.create', 'إنشاء سند صرف', 'vouchers', 'تسجيل سند صرف جديد.', NOW()),
('vouchers.receipt.view', 'عرض سندات القبض', 'vouchers', 'فتح صفحة سند قبض.', NOW()),
('vouchers.receipt.create', 'إنشاء سند قبض', 'vouchers', 'تسجيل سند قبض جديد.', NOW()),
('vouchers.adjustment.view', 'عرض سندات التسوية', 'vouchers', 'فتح صفحة سند تسوية.', NOW()),
('vouchers.adjustment.create', 'إنشاء سند تسوية', 'vouchers', 'تسجيل سند تسوية جديد.', NOW()),
('vouchers.journal.view', 'عرض سندات القيد', 'vouchers', 'عرض قائمة سندات القيد وتفاصيلها وطباعتها. صلاحية مستقلة عن عرض السندات العامة.', NOW()),
('vouchers.journal.create', 'إنشاء سند قيد', 'vouchers', 'تسجيل سند قيد جديد.', NOW()),
('reports.view', 'عرض التقارير', 'reports', 'فتح صفحة التقارير.', NOW()),
('reports.account_statement', 'تقرير كشف حساب', 'reports', 'عرض كشف حساب الطالب.', NOW()),
('reports.installments', 'تقرير أقساط الطلاب', 'reports', 'عرض تقرير الأقساط.', NOW()),
('reports.movements', 'تقرير التحركات المالية', 'reports', 'عرض التحركات المالية.', NOW()),
('reports.payments', 'تقرير المدفوعات', 'reports', 'عرض تقرير المدفوعات.', NOW()),
('cashboxes.view', 'عرض الصناديق', 'cashboxes', 'عرض صناديق المدارس وحركاتها.', NOW()),
('cashboxes.manage', 'إدارة الصناديق', 'cashboxes', 'متابعة وتصحيح حركات صناديق المدارس.', NOW()),
('system.view', 'عرض إدارة النظام', 'system', 'فتح لوحة إدارة النظام.', NOW()),
('accounts.manage', 'إدارة الحسابات', 'system', 'إدارة شجرة الحسابات وأنواعها.', NOW()),
('schools.manage', 'إدارة المدارس والصفوف', 'system', 'إدارة المدارس والصفوف والقسط السنوي.', NOW());

INSERT IGNORE INTO permissions (slug, name, module, description, created_at) VALUES
('reports.late_students', 'كشف الطلاب المتأخرين', 'reports', 'عرض وتصدير كشف الطلاب المتأخرين والمستحقين للدفع.', NOW()),
('students.reservations.cancel', 'إلغاء حجز مقعد مالياً', 'students', 'إلغاء الحجز وعكس قيوده المالية واسترجاع المبلغ عند الحاجة.', NOW());

INSERT IGNORE INTO permissions (slug, name, module, description, created_at) VALUES
('hr.view', 'عرض الموارد البشرية', 'hr', 'عرض سجل الكادر التدريسي والسائقين.', NOW()),
('hr.manage', 'إدارة الموظفين', 'hr', 'إضافة وتعديل بيانات موظفي الموارد البشرية.', NOW()),
('hr.payroll', 'احتساب الرواتب', 'hr', 'إنشاء وحفظ كشوف الرواتب الشهرية.', NOW()),
('hr.export', 'تصدير كشوف الرواتب', 'hr', 'تصدير كشوف البنك والمحاسب والرواتب إلى Excel.', NOW()),
('hr.attendance', 'كشف وإدارة البصمة', 'hr', 'عرض وتصدير كشف الحضور وإدارة أجهزة البصمة ومعالجة السجلات.', NOW());

INSERT IGNORE INTO role_permissions (role_id, permission_id)
SELECT 1, id FROM permissions;

INSERT IGNORE INTO role_permissions (role_id, permission_id) VALUES
(2,1),(2,2),(2,4),(2,5),(2,6),(2,7),(2,8),(2,9),(2,10),(2,13),(2,14),(2,15),(2,16),(2,17),(2,18),(2,19),(2,20),(2,22),(2,23),
(3,1),(3,2),(3,4),(3,6),(3,7),(3,8),(3,10),(3,13),(3,14),(3,15),(3,16),(3,17),(3,18),(3,19),(3,20),(3,22),(3,23),
(4,1),(4,2),(4,4),(4,6),(4,7),(4,14),(4,15),(4,18),(4,20),
(5,1),(5,2),(5,4),(5,5),(5,7),
(6,4),(6,10),(6,13),(6,14),(6,18),(6,21),(6,23);

INSERT IGNORE INTO role_permissions (role_id, permission_id)
SELECT roles.id, permissions.id
FROM roles
INNER JOIN permissions ON permissions.slug IN (
  'cashboxes.view', 'cashboxes.manage', 'students.reservations', 'students.reservations.edit', 'students.reservations.cancel'
)
WHERE roles.slug IN ('super_admin', 'management', 'accountant');

INSERT IGNORE INTO role_permissions (role_id, permission_id)
SELECT roles.id, permissions.id
FROM roles
INNER JOIN permissions ON permissions.slug = 'students.reservations.edit'
WHERE roles.slug = 'registrar';

INSERT IGNORE INTO role_permissions (role_id, permission_id)
SELECT roles.id, permissions.id
FROM roles
INNER JOIN permissions ON permissions.slug = 'cashboxes.view'
WHERE roles.slug IN ('cashier', 'report_viewer');

INSERT IGNORE INTO role_permissions (role_id, permission_id)
SELECT roles.id, permissions.id
FROM roles
INNER JOIN permissions ON permissions.slug IN ('hr.view','hr.manage','hr.payroll','hr.export','hr.attendance')
WHERE roles.slug IN ('super_admin','management');

INSERT IGNORE INTO users (id, role_id, name, username, email, password_hash, status) VALUES
(1, 1, 'مدير النظام', 'admin', 'admin@zuhur-baghdad.local', '$2y$12$tq21bMTwr3CfaiZDNMRsP.hKQu/tt2CLL9m3ZqiXkCyHuTldn/B.K', 'active'),
(2, 4, 'أمين الصندوق', 'cashier', 'cashier@zuhur-baghdad.local', '$2y$12$tq21bMTwr3CfaiZDNMRsP.hKQu/tt2CLL9m3ZqiXkCyHuTldn/B.K', 'active'),
(3, 3, 'محاسب المدرسة', 'accountant', 'accountant@zuhur-baghdad.local', '$2y$12$tq21bMTwr3CfaiZDNMRsP.hKQu/tt2CLL9m3ZqiXkCyHuTldn/B.K', 'active'),
(4, 6, 'مشاهد التقارير', 'viewer', 'viewer@zuhur-baghdad.local', '$2y$12$tq21bMTwr3CfaiZDNMRsP.hKQu/tt2CLL9m3ZqiXkCyHuTldn/B.K', 'active'),
(5, 3, 'المحاسب الرئيسي', 'MN', 'mn@zuhur-baghdad.local', '$2y$12$tq21bMTwr3CfaiZDNMRsP.hKQu/tt2CLL9m3ZqiXkCyHuTldn/B.K', 'active');

INSERT IGNORE INTO user_cashboxes (user_id, cashbox_type, name, status, created_by, created_at)
SELECT users.id, 'cash', CONCAT('صندوق النقد - ', users.name), 'active', users.id, NOW()
FROM users
WHERE users.deleted_at IS NULL;

INSERT IGNORE INTO user_cashboxes (user_id, cashbox_type, name, status, created_by, created_at)
SELECT users.id, 'pos', CONCAT('صندوق POS - ', users.name), 'active', users.id, NOW()
FROM users
WHERE users.deleted_at IS NULL;

INSERT IGNORE INTO academic_years (id, name, start_date, end_date, is_current, status) VALUES
(1, '2025-2026', '2025-09-01', '2026-05-31', 1, 'active'),
(2, '2024-2025', '2024-09-01', '2025-05-31', 0, 'inactive');

INSERT IGNORE INTO schools (id, name, code, gender, level_type, sort_order) VALUES
(1, 'ابتدائي بنين', 'PRIMARY-BOYS', 'boys', 'primary', 1),
(2, 'ابتدائي بنات', 'PRIMARY-GIRLS', 'girls', 'primary', 2),
(3, 'متوسطة بنين', 'MIDDLE-BOYS', 'boys', 'middle', 3),
(4, 'متوسطة بنات', 'MIDDLE-GIRLS', 'girls', 'middle', 4),
(5, 'إعدادية بنين', 'PREP-BOYS', 'boys', 'preparatory', 5),
(6, 'إعدادية بنات', 'PREP-GIRLS', 'girls', 'preparatory', 6);

INSERT IGNORE INTO education_stages (id, school_id, name, sort_order) VALUES
(1, 1, 'المرحلة الابتدائية - بنين', 1),
(2, 2, 'المرحلة الابتدائية - بنات', 2),
(3, 3, 'المرحلة المتوسطة - بنين', 3),
(4, 4, 'المرحلة المتوسطة - بنات', 4),
(5, 5, 'المرحلة الإعدادية - بنين', 5),
(6, 6, 'المرحلة الإعدادية - بنات', 6);

INSERT IGNORE INTO classes (school_id, stage_id, name, annual_fee, installments_count, sort_order) VALUES
(1,1,'الأول الابتدائي',1800000,3,1),(1,1,'الثاني الابتدائي',1800000,3,2),(1,1,'الثالث الابتدائي',1800000,3,3),(1,1,'الرابع الابتدائي',1800000,3,4),(1,1,'الخامس الابتدائي',1800000,3,5),(1,1,'السادس الابتدائي',1800000,3,6),
(2,2,'الأول الابتدائي',1900000,3,1),(2,2,'الثاني الابتدائي',1900000,3,2),(2,2,'الثالث الابتدائي',1900000,3,3),(2,2,'الرابع الابتدائي',1900000,3,4),(2,2,'الخامس الابتدائي',1900000,3,5),(2,2,'السادس الابتدائي',1900000,3,6),
(3,3,'الأول المتوسط',2200000,3,1),(3,3,'الثاني المتوسط',2200000,3,2),(3,3,'الثالث المتوسط',2200000,3,3),
(4,4,'الأول المتوسط',2200000,3,1),(4,4,'الثاني المتوسط',2200000,3,2),(4,4,'الثالث المتوسط',2200000,3,3),
(5,5,'الرابع الإعدادي',2500000,3,1),(5,5,'الخامس الإعدادي',2500000,3,2),(5,5,'السادس الإعدادي',2500000,3,3),
(6,6,'الرابع الإعدادي',2500000,3,1),(6,6,'الخامس الإعدادي',2500000,3,2),(6,6,'السادس الإعدادي',2500000,3,3);

INSERT IGNORE INTO account_types (id, name, slug, normal_balance) VALUES
(1, 'أصول', 'assets', 'debit'),
(2, 'خصوم', 'liabilities', 'credit'),
(3, 'إيرادات', 'revenue', 'credit'),
(4, 'مصروفات', 'expenses', 'debit'),
(5, 'حقوق ملكية', 'equity', 'credit'),
(6, 'حسابات وسيطة', 'clearing', 'debit');

INSERT IGNORE INTO accounts (id, account_type_id, parent_id, code, name) VALUES
(1, 1, NULL, '1000', 'الصندوق'),
(2, 1, NULL, '1010', 'المصرف'),
(3, 3, NULL, '4000', 'إيرادات الأقساط الدراسية'),
(4, 4, NULL, '5100', 'مصروف تخفيض الأقساط'),
(5, 4, NULL, '5200', 'إعفاءات دراسية'),
(6, 1, NULL, '1200', 'ذمم الطلاب'),
(7, 4, NULL, '5000', 'مصاريف تشغيلية'),
(8, 4, 7, '5010', 'رواتب'),
(9, 4, 7, '5020', 'مصاريف صيانة'),
(10, 4, 7, '5030', 'مصاريف قرطاسية'),
(11, 3, NULL, '4100', 'إيرادات عرضية'),
(12, 1, NULL, '1020', 'بطاقات التحصيل'),
(13, 1, NULL, '1030', 'صكوك برسم التحصيل'),
(14, 3, 3, '4020', 'إيرادات حجوزات المقاعد الملغاة'),
(15, 6, NULL, '6000', 'حسابات وسيطة'),
(16, 6, 15, '6030', 'أخرى');

INSERT IGNORE INTO accounts (account_type_id, parent_id, code, name, status, created_at)
SELECT parent_accounts.account_type_id,
       parent_accounts.id,
       CONCAT('1000-U', users.id),
       CONCAT('صندوق النقد - ', users.name),
       'active',
       NOW()
FROM users
INNER JOIN accounts AS parent_accounts ON parent_accounts.code = '1000'
WHERE users.deleted_at IS NULL;

INSERT IGNORE INTO accounts (account_type_id, parent_id, code, name, status, created_at)
SELECT parent_accounts.account_type_id,
       parent_accounts.id,
       CONCAT('1020-U', users.id),
       CONCAT('صندوق POS - ', users.name),
       'active',
       NOW()
FROM users
INNER JOIN accounts AS parent_accounts ON parent_accounts.code = '1020'
WHERE users.deleted_at IS NULL;

UPDATE user_cashboxes
INNER JOIN accounts ON accounts.code = CONCAT(
    CASE WHEN user_cashboxes.cashbox_type = 'pos' THEN '1020-U' ELSE '1000-U' END,
    user_cashboxes.user_id
)
SET user_cashboxes.account_id = accounts.id,
    user_cashboxes.updated_at = NOW()
WHERE user_cashboxes.deleted_at IS NULL;

INSERT IGNORE INTO students (id, student_code, full_name, birth_date, gender, national_id, address, guardian_name, guardian_phone, alternate_phone, school_id, stage_id, class_id, academic_year_id, status, annual_fee, payment_plan, created_by) VALUES
(1, 'STU-2026-00001', 'علي أحمد حسن كريم', '2014-03-15', 'male', '199012345678', 'بغداد - الكرادة', 'أحمد حسن', '07701234567', '07801234567', 1, 1, 3, 1, 'active', 1800000, 'three_payments', 1),
(2, 'STU-2026-00002', 'مريم سامي عبد الله', '2012-11-04', 'female', '199087654321', 'بغداد - المنصور', 'سامي عبد الله', '07709876543', NULL, 2, 2, 10, 1, 'active', 1900000, 'two_payments', 1),
(3, 'STU-2026-00003', 'حسين قاسم جبار مهدي', '2010-07-21', 'male', '199055544433', 'بغداد - زيونة', 'قاسم جبار', '07805554443', NULL, 3, 3, 14, 1, 'active', 2200000, 'monthly', 1);

INSERT IGNORE INTO seat_reservations (id, reservation_code, student_name, guardian_name, phone, requested_school_id, requested_stage_id, requested_class_id, academic_year_id, reservation_date, deposit_amount, status, notes, created_by) VALUES
(1, 'RSV-2026-00001', 'زهراء نبيل حامد', 'نبيل حامد', '07701110000', 2, 2, 7, 1, '2026-07-01', 150000, 'confirmed', 'بانتظار إكمال المستمسكات', 1),
(2, 'RSV-2026-00002', 'محمد علاء كاظم', 'علاء كاظم', '07802220000', 1, 1, 1, 1, '2026-07-05', 0, 'new', NULL, 1);

INSERT IGNORE INTO installments (id, installment_code, student_id, academic_year_id, title, sequence_number, total_amount, paid_amount, remaining_amount, due_date, last_payment_date, status) VALUES
(1, 'INS-2026-00001', 1, 1, 'دفعة أولى', 1, 600000, 600000, 0, '2025-09-15', '2025-09-14', 'paid'),
(2, 'INS-2026-00002', 1, 1, 'دفعة ثانية', 2, 600000, 250000, 350000, '2026-01-15', '2026-01-20', 'overdue'),
(3, 'INS-2026-00003', 1, 1, 'دفعة ثالثة', 3, 600000, 0, 600000, '2026-04-15', NULL, 'overdue'),
(4, 'INS-2026-00004', 2, 1, 'دفعة أولى', 1, 950000, 950000, 0, '2025-10-01', '2025-10-01', 'paid'),
(5, 'INS-2026-00005', 2, 1, 'دفعة ثانية', 2, 950000, 0, 950000, '2026-03-01', NULL, 'overdue'),
(6, 'INS-2026-00006', 3, 1, 'قسط شهر أيلول', 1, 220000, 220000, 0, '2025-09-10', '2025-10-12', 'paid'),
(7, 'INS-2026-00007', 3, 1, 'قسط شهر تشرين الأول', 2, 220000, 120000, 100000, '2025-10-10', '2025-10-12', 'overdue');

INSERT IGNORE INTO payments (id, payment_code, student_id, payer_name, payer_relation, received_by_user_id, payment_method, payment_status, total_amount, payment_date, reference_number, attachment_path, voucher_id, receipt_id, method, amount, received_by, notes, status) VALUES
(1, 'PAY-2026-000001', 1, 'أحمد حسن', 'الأب', 2, 'cash', 'completed', 600000, '2025-09-14', NULL, NULL, 1, 1, 'cash', 600000, 2, 'تسديد الدفعة الأولى', 'posted'),
(2, 'PAY-2026-000002', 1, 'أحمد حسن', 'الأب', 2, 'cash', 'completed', 250000, '2026-01-20', NULL, NULL, 2, 2, 'cash', 250000, 2, 'دفعة جزئية', 'posted'),
(3, 'PAY-2026-000003', 2, 'سامي عبد الله', 'الأب', 3, 'bank_transfer', 'completed', 950000, '2025-10-01', 'TR-1002', NULL, 3, 3, 'bank_transfer', 950000, 3, 'تحويل مصرفي', 'posted'),
(4, 'PAY-2026-000004', 3, 'قاسم جبار', 'الأب', 2, 'cash', 'completed', 340000, '2025-10-12', NULL, NULL, 4, 4, 'cash', 340000, 2, 'أيلول وجزء من تشرين الأول', 'posted');

INSERT IGNORE INTO payment_allocations (payment_id, installment_id, allocated_amount, amount) VALUES
(1, 1, 600000, 600000),
(2, 2, 250000, 250000),
(3, 4, 950000, 950000),
(4, 6, 220000, 220000),
(4, 7, 120000, 120000);

INSERT IGNORE INTO receipts (id, receipt_number, payment_id, student_id, receipt_date, amount, amount_in_words, printed_count, created_by, receipt_type, print_size, status, issued_by) VALUES
(1, 'REC-2026-000001', 1, 1, '2025-09-14', 600000, '600,000 د.ع فقط لا غير', 0, 2, 'student_payment', 'a5', 'posted', 2),
(2, 'REC-2026-000002', 2, 1, '2026-01-20', 250000, '250,000 د.ع فقط لا غير', 0, 2, 'student_payment', 'a5', 'posted', 2),
(3, 'REC-2026-000003', 3, 2, '2025-10-01', 950000, '950,000 د.ع فقط لا غير', 0, 3, 'student_payment', 'a5', 'posted', 3),
(4, 'REC-2026-000004', 4, 3, '2025-10-12', 340000, '340,000 د.ع فقط لا غير', 0, 2, 'student_payment', 'a5', 'posted', 2);

INSERT IGNORE INTO vouchers (id, voucher_number, voucher_type, type, voucher_date, student_id, payment_id, party_name, total_debit, total_credit, description, related_module, related_id, created_by, total_amount, method, statement, organized_by, approval_status, status) VALUES
(1, 'RV-2026-000001', 'receipt', 'receipt', '2025-09-14', 1, 1, 'أحمد حسن', 600000, 600000, 'سند قبض مدفوعة طالب PAY-2026-000001', 'payments', 1, 2, 600000, 'cash', 'استلام قسط دراسي من ولي أمر الطالب علي أحمد', 2, 'approved', 'posted'),
(2, 'RV-2026-000002', 'receipt', 'receipt', '2026-01-20', 1, 2, 'أحمد حسن', 250000, 250000, 'سند قبض مدفوعة طالب PAY-2026-000002', 'payments', 2, 2, 250000, 'cash', 'استلام دفعة جزئية', 2, 'approved', 'posted'),
(3, 'RV-2026-000003', 'receipt', 'receipt', '2025-10-01', 2, 3, 'سامي عبد الله', 950000, 950000, 'سند قبض مدفوعة طالب PAY-2026-000003', 'payments', 3, 3, 950000, 'bank_transfer', 'استلام قسط دراسي بتحويل مصرفي', 3, 'approved', 'posted'),
(4, 'RV-2026-000004', 'receipt', 'receipt', '2025-10-12', 3, 4, 'قاسم جبار', 340000, 340000, 'سند قبض مدفوعة طالب PAY-2026-000004', 'payments', 4, 2, 340000, 'cash', 'استلام قسط دراسي نقداً', 2, 'approved', 'posted');

INSERT IGNORE INTO voucher_entries (voucher_id, account_id, debit, credit, description, statement) VALUES
(1, 1, 600000, 0, 'إيداع في الصندوق', 'إيداع في الصندوق'),
(1, 6, 0, 600000, 'تخفيض ذمم الطالب', 'تخفيض ذمم الطالب'),
(2, 1, 250000, 0, 'إيداع في الصندوق', 'إيداع في الصندوق'),
(2, 6, 0, 250000, 'تخفيض ذمم الطالب', 'تخفيض ذمم الطالب'),
(3, 2, 950000, 0, 'إيداع في المصرف', 'إيداع في المصرف'),
(3, 6, 0, 950000, 'تخفيض ذمم الطالب', 'تخفيض ذمم الطالب'),
(4, 1, 340000, 0, 'إيداع في الصندوق', 'إيداع في الصندوق'),
(4, 6, 0, 340000, 'تخفيض ذمم الطالب', 'تخفيض ذمم الطالب');

INSERT IGNORE INTO financial_movements (movement_date, type, reference_type, reference_id, student_id, account_id, debit, credit, description, created_by) VALUES
('2025-09-14', 'student_payment', 'payments', 1, 1, 1, 600000, 0, 'وصل دفع قسط', 2),
('2025-09-14', 'student_payment', 'payments', 1, 1, 6, 0, 600000, 'تخفيض ذمة طالب', 2),
('2026-01-20', 'student_payment', 'payments', 2, 1, 1, 250000, 0, 'وصل دفع جزئي', 2),
('2026-01-20', 'student_payment', 'payments', 2, 1, 6, 0, 250000, 'تخفيض ذمة طالب', 2);

INSERT IGNORE INTO notifications (user_id, title, body, type, status, related_type, related_id) VALUES
(NULL, 'أقساط متأخرة', 'توجد أقساط تجاوزت تاريخ الاستحقاق وتحتاج متابعة.', 'warning', 'unread', 'installments', 2),
(1, 'حجز مقعد مؤكد', 'تم تأكيد حجز مقعد جديد بانتظار إكمال التسجيل.', 'info', 'unread', 'seat_reservations', 1);

INSERT IGNORE INTO system_settings (setting_key, setting_value, setting_type, group_name, is_public) VALUES
('school_name', 'مدارس زهور بغداد', 'text', 'general', 1),
('school_address', 'بغداد - العراق', 'text', 'general', 1),
('session_lifetime_minutes', '480', 'number', 'security', 0),
('currency', 'دينار عراقي', 'text', 'finance', 1),
('current_academic_year_id', '1', 'number', 'academic', 1),
('financial_year_start_date', '2025-09-01', 'text', 'finance', 0),
('financial_year_end_date', '2026-08-31', 'text', 'finance', 0),
('receipt_format', 'REC-{YEAR}-{SEQ}', 'text', 'printing', 0),
('voucher_format', 'VCH-{YEAR}-{SEQ}', 'text', 'printing', 0),
('primary_color', '#118C44', 'color', 'theme', 1),
('secondary_color', '#FCDB06', 'color', 'theme', 1),
('accent_color', '#FCDB06', 'color', 'theme', 1),
('print_footer', 'العنوان: بغداد - العراق | الهاتف: 0000000000', 'text', 'printing', 1),
('notifications_due_days', '7', 'number', 'notifications', 0);
