SET NAMES utf8mb4 COLLATE utf8mb4_unicode_ci;

UPDATE roles SET name = 'مدير النظام', description = 'صلاحيات كاملة على النظام' WHERE slug = 'super_admin';
UPDATE roles SET name = 'الإدارة العليا', description = 'إدارة ومراجعة مالية وإدارية' WHERE slug = 'management';
UPDATE roles SET name = 'المحاسب', description = 'إدارة الحسابات والسندات والتقارير' WHERE slug = 'accountant';
UPDATE roles SET name = 'أمين الصندوق', description = 'استلام المدفوعات وطباعة الوصولات' WHERE slug = 'cashier';
UPDATE roles SET name = 'موظف التسجيل', description = 'إدارة الطلاب وحجوزات المقاعد' WHERE slug = 'registrar';
UPDATE roles SET name = 'مشاهد تقارير فقط', description = 'عرض التقارير دون تعديل' WHERE slug = 'report_viewer';

UPDATE permissions SET name = 'إضافة' WHERE slug = 'create';
UPDATE permissions SET name = 'تعديل' WHERE slug = 'edit';
UPDATE permissions SET name = 'حذف منطقي' WHERE slug = 'delete';
UPDATE permissions SET name = 'طباعة' WHERE slug = 'print';
UPDATE permissions SET name = 'إدارة الطلاب' WHERE slug = 'students.manage';
UPDATE permissions SET name = 'إدارة المدفوعات' WHERE slug = 'payments.manage';
UPDATE permissions SET name = 'إدارة الأقساط' WHERE slug = 'installments.manage';
UPDATE permissions SET name = 'إدارة السندات' WHERE slug = 'vouchers.manage';
UPDATE permissions SET name = 'اعتماد التسويات' WHERE slug = 'adjustments.approve';
UPDATE permissions SET name = 'رؤية التقارير المالية' WHERE slug = 'reports.finance';
UPDATE permissions SET name = 'إدارة المستخدمين' WHERE slug = 'users.manage';
UPDATE permissions SET name = 'إدارة الإعدادات' WHERE slug = 'settings.manage';
UPDATE permissions SET name = 'تصدير البيانات' WHERE slug = 'export';
UPDATE permissions SET name = 'عرض المدفوعات' WHERE slug = 'payments.view';
UPDATE permissions SET name = 'إنشاء مدفوعة' WHERE slug = 'payments.create';
UPDATE permissions SET name = 'تعديل مدفوعة' WHERE slug = 'payments.edit';
UPDATE permissions SET name = 'إلغاء مدفوعة' WHERE slug = 'payments.cancel';
UPDATE permissions SET name = 'طباعة وصولات المدفوعات' WHERE slug = 'payments.print';
UPDATE permissions SET name = 'تصدير المدفوعات' WHERE slug = 'payments.export';
UPDATE permissions SET name = 'عرض جميع المدفوعات' WHERE slug = 'payments.view_all';
UPDATE permissions SET name = 'عرض مدفوعات المستخدم فقط' WHERE slug = 'payments.view_own';
UPDATE permissions SET name = 'اعتماد الدفع الزائد' WHERE slug = 'payments.approve_overpayment';
UPDATE permissions SET name = 'عرض تقارير المدفوعات' WHERE slug = 'payments.view_reports';

UPDATE users SET name = 'مدير النظام' WHERE username = 'admin';
UPDATE users SET name = 'أمين الصندوق' WHERE username = 'cashier';
UPDATE users SET name = 'محاسب المدرسة' WHERE username = 'accountant';
UPDATE users SET name = 'مشاهد التقارير' WHERE username = 'viewer';

UPDATE schools SET name = 'ابتدائي بنين' WHERE code = 'PRIMARY-BOYS';
UPDATE schools SET name = 'ابتدائي بنات' WHERE code = 'PRIMARY-GIRLS';
UPDATE schools SET name = 'متوسطة بنين' WHERE code = 'MIDDLE-BOYS';
UPDATE schools SET name = 'متوسطة بنات' WHERE code = 'MIDDLE-GIRLS';
UPDATE schools SET name = 'إعدادية بنين' WHERE code = 'PREP-BOYS';
UPDATE schools SET name = 'إعدادية بنات' WHERE code = 'PREP-GIRLS';

UPDATE education_stages SET name = 'المرحلة الابتدائية - بنين' WHERE id = 1;
UPDATE education_stages SET name = 'المرحلة الابتدائية - بنات' WHERE id = 2;
UPDATE education_stages SET name = 'المرحلة المتوسطة - بنين' WHERE id = 3;
UPDATE education_stages SET name = 'المرحلة المتوسطة - بنات' WHERE id = 4;
UPDATE education_stages SET name = 'المرحلة الإعدادية - بنين' WHERE id = 5;
UPDATE education_stages SET name = 'المرحلة الإعدادية - بنات' WHERE id = 6;

UPDATE classes SET name = 'الأول الابتدائي' WHERE school_id IN (1, 2) AND sort_order = 1;
UPDATE classes SET name = 'الثاني الابتدائي' WHERE school_id IN (1, 2) AND sort_order = 2;
UPDATE classes SET name = 'الثالث الابتدائي' WHERE school_id IN (1, 2) AND sort_order = 3;
UPDATE classes SET name = 'الرابع الابتدائي' WHERE school_id IN (1, 2) AND sort_order = 4;
UPDATE classes SET name = 'الخامس الابتدائي' WHERE school_id IN (1, 2) AND sort_order = 5;
UPDATE classes SET name = 'السادس الابتدائي' WHERE school_id IN (1, 2) AND sort_order = 6;
UPDATE classes SET name = 'الأول المتوسط' WHERE school_id IN (3, 4) AND sort_order = 1;
UPDATE classes SET name = 'الثاني المتوسط' WHERE school_id IN (3, 4) AND sort_order = 2;
UPDATE classes SET name = 'الثالث المتوسط' WHERE school_id IN (3, 4) AND sort_order = 3;
UPDATE classes SET name = 'الرابع الإعدادي' WHERE school_id IN (5, 6) AND sort_order = 1;
UPDATE classes SET name = 'الخامس الإعدادي' WHERE school_id IN (5, 6) AND sort_order = 2;
UPDATE classes SET name = 'السادس الإعدادي' WHERE school_id IN (5, 6) AND sort_order = 3;

UPDATE account_types SET name = 'أصول' WHERE slug = 'assets';
UPDATE account_types SET name = 'خصوم' WHERE slug = 'liabilities';
UPDATE account_types SET name = 'إيرادات' WHERE slug = 'revenue';
UPDATE account_types SET name = 'مصروفات' WHERE slug = 'expenses';
UPDATE account_types SET name = 'حقوق ملكية' WHERE slug = 'equity';
UPDATE account_types SET name = 'حسابات وسيطة' WHERE slug = 'clearing';

UPDATE accounts SET name = 'الصندوق' WHERE code = '1000';
UPDATE accounts SET name = 'المصرف' WHERE code = '1010';
UPDATE accounts SET name = 'إيرادات الأقساط الدراسية' WHERE code = '4000';
UPDATE accounts SET name = 'خصومات ممنوحة' WHERE code = '5100';
UPDATE accounts SET name = 'إعفاءات دراسية' WHERE code = '5200';
UPDATE accounts SET name = 'ذمم الطلاب' WHERE code = '1200';
UPDATE accounts SET name = 'مصاريف تشغيلية' WHERE code = '5000';
UPDATE accounts SET name = 'رواتب' WHERE code = '5010';
UPDATE accounts SET name = 'مصاريف صيانة' WHERE code = '5020';
UPDATE accounts SET name = 'مصاريف قرطاسية' WHERE code = '5030';
UPDATE accounts SET name = 'إيرادات أخرى' WHERE code = '4100';
UPDATE accounts SET name = 'بطاقات التحصيل' WHERE code = '1020';
UPDATE accounts SET name = 'صكوك برسم التحصيل' WHERE code = '1030';

UPDATE students
SET full_name = 'علي أحمد حسن كريم',
    address = 'بغداد - الكرادة',
    guardian_name = 'أحمد حسن'
WHERE student_code = 'STU-2026-00001';

UPDATE students
SET full_name = 'مريم سامي عبد الله',
    address = 'بغداد - المنصور',
    guardian_name = 'سامي عبد الله'
WHERE student_code = 'STU-2026-00002';

UPDATE students
SET full_name = 'حسين قاسم جبار مهدي',
    address = 'بغداد - زيونة',
    guardian_name = 'قاسم جبار'
WHERE student_code = 'STU-2026-00003';

UPDATE seat_reservations
SET student_name = 'زهراء نبيل حامد',
    guardian_name = 'نبيل حامد',
    notes = 'بانتظار إكمال المستمسكات'
WHERE reservation_code = 'RSV-2026-00001';

UPDATE seat_reservations
SET student_name = 'محمد علاء كاظم',
    guardian_name = 'علاء كاظم'
WHERE reservation_code = 'RSV-2026-00002';

UPDATE installments SET title = 'دفعة أولى' WHERE installment_code IN ('INS-2026-00001', 'INS-2026-00004');
UPDATE installments SET title = 'دفعة ثانية' WHERE installment_code IN ('INS-2026-00002', 'INS-2026-00005');
UPDATE installments SET title = 'دفعة ثالثة' WHERE installment_code = 'INS-2026-00003';
UPDATE installments SET title = 'قسط شهر أيلول' WHERE installment_code = 'INS-2026-00006';
UPDATE installments SET title = 'قسط شهر تشرين الأول' WHERE installment_code = 'INS-2026-00007';

UPDATE payments SET payer_name = 'أحمد حسن', payer_relation = 'الأب', notes = 'تسديد الدفعة الأولى' WHERE payment_code = 'PAY-2026-000001';
UPDATE payments SET payer_name = 'أحمد حسن', payer_relation = 'الأب', notes = 'دفعة جزئية' WHERE payment_code = 'PAY-2026-000002';
UPDATE payments SET payer_name = 'سامي عبد الله', payer_relation = 'الأب', notes = 'تحويل مصرفي' WHERE payment_code = 'PAY-2026-000003';
UPDATE payments SET payer_name = 'قاسم جبار', payer_relation = 'الأب', notes = 'أيلول وجزء من تشرين الأول' WHERE payment_code = 'PAY-2026-000004';

UPDATE receipts SET amount_in_words = '600,000 د.ع فقط لا غير' WHERE receipt_number = 'REC-2026-000001';
UPDATE receipts SET amount_in_words = '250,000 د.ع فقط لا غير' WHERE receipt_number = 'REC-2026-000002';
UPDATE receipts SET amount_in_words = '950,000 د.ع فقط لا غير' WHERE receipt_number = 'REC-2026-000003';
UPDATE receipts SET amount_in_words = '340,000 د.ع فقط لا غير' WHERE receipt_number = 'REC-2026-000004';

UPDATE vouchers
SET party_name = 'أحمد حسن',
    description = 'سند قبض مدفوعة طالب PAY-2026-000001',
    statement = 'استلام قسط دراسي من ولي أمر الطالب علي أحمد'
WHERE voucher_number = 'RV-2026-000001';

UPDATE vouchers
SET party_name = 'أحمد حسن',
    description = 'سند قبض مدفوعة طالب PAY-2026-000002',
    statement = 'استلام دفعة جزئية'
WHERE voucher_number = 'RV-2026-000002';

UPDATE vouchers
SET party_name = 'سامي عبد الله',
    description = 'سند قبض مدفوعة طالب PAY-2026-000003',
    statement = 'استلام قسط دراسي بتحويل مصرفي'
WHERE voucher_number = 'RV-2026-000003';

UPDATE vouchers
SET party_name = 'قاسم جبار',
    description = 'سند قبض مدفوعة طالب PAY-2026-000004',
    statement = 'استلام قسط دراسي نقداً'
WHERE voucher_number = 'RV-2026-000004';

UPDATE voucher_entries SET description = 'إيداع في الصندوق', statement = 'إيداع في الصندوق' WHERE voucher_id IN (1, 2, 4) AND account_id = 1;
UPDATE voucher_entries SET description = 'إيداع في المصرف', statement = 'إيداع في المصرف' WHERE voucher_id = 3 AND account_id = 2;
UPDATE voucher_entries SET description = 'تخفيض ذمم الطالب', statement = 'تخفيض ذمم الطالب' WHERE account_id = 6;

UPDATE financial_movements SET description = 'وصل دفع قسط' WHERE reference_type = 'payments' AND reference_id = 1 AND debit > 0;
UPDATE financial_movements SET description = 'تخفيض ذمة طالب' WHERE reference_type = 'payments' AND reference_id = 1 AND credit > 0;
UPDATE financial_movements SET description = 'وصل دفع جزئي' WHERE reference_type = 'payments' AND reference_id = 2 AND debit > 0;
UPDATE financial_movements SET description = 'تخفيض ذمة طالب' WHERE reference_type = 'payments' AND reference_id = 2 AND credit > 0;

UPDATE notifications
SET title = 'أقساط متأخرة',
    body = 'توجد أقساط تجاوزت تاريخ الاستحقاق وتحتاج متابعة.'
WHERE related_type = 'installments' AND related_id = 2;

UPDATE notifications
SET title = 'حجز مقعد مؤكد',
    body = 'تم تأكيد حجز مقعد جديد بانتظار إكمال التسجيل.'
WHERE related_type = 'seat_reservations' AND related_id = 1;

UPDATE system_settings SET setting_value = 'مدارس زهور بغداد' WHERE setting_key = 'school_name';
UPDATE system_settings SET setting_value = 'دينار عراقي' WHERE setting_key = 'currency';
UPDATE system_settings SET setting_value = 'العنوان: بغداد - العراق | الهاتف: 0000000000' WHERE setting_key = 'print_footer';
