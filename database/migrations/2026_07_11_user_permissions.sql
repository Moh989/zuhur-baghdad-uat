-- صلاحيات مخصصة لكل مستخدم دون حذف أو تعديل بيانات قديمة.

SET NAMES utf8mb4 COLLATE utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS user_permissions (
  user_id BIGINT UNSIGNED NOT NULL,
  permission_id BIGINT UNSIGNED NOT NULL,
  allowed TINYINT(1) NOT NULL DEFAULT 1,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at TIMESTAMP NULL DEFAULT NULL ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (user_id, permission_id),
  CONSTRAINT fk_user_permissions_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE,
  CONSTRAINT fk_user_permissions_permission FOREIGN KEY (permission_id) REFERENCES permissions(id) ON DELETE CASCADE,
  INDEX idx_user_permissions_allowed (allowed)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT IGNORE INTO permissions (slug, name, module, description, created_at) VALUES
('dashboard.view', 'عرض الرئيسية', 'dashboard', 'الدخول إلى صفحة الإحصائيات العامة.', NOW()),
('students.view', 'عرض الطلاب', 'students', 'عرض قائمة الطلاب وملفاتهم.', NOW()),
('students.create', 'إضافة طالب', 'students', 'إنشاء طالب جديد.', NOW()),
('students.edit', 'تعديل طالب', 'students', 'تعديل بيانات الطالب.', NOW()),
('students.delete', 'حذف طالب منطقي', 'students', 'إخفاء الطالب دون حذف السجلات المالية.', NOW()),
('students.import', 'استيراد طلاب Excel', 'students', 'استيراد الطلاب من ملف Excel.', NOW()),
('students.reservations', 'حجز المقاعد', 'students', 'إدارة حجوزات المقاعد وتحويلها إلى طلاب.', NOW()),
('students.previous', 'طلاب السنوات السابقة', 'students', 'عرض وترحيل طلاب السنوات السابقة.', NOW()),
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
('vouchers.journal.view', 'عرض سندات القيد', 'vouchers', 'فتح صفحة سند قيد.', NOW()),
('vouchers.journal.create', 'إنشاء سند قيد', 'vouchers', 'تسجيل سند قيد جديد.', NOW()),
('reports.view', 'عرض التقارير', 'reports', 'فتح صفحة التقارير.', NOW()),
('reports.account_statement', 'تقرير كشف حساب', 'reports', 'عرض كشف حساب الطالب.', NOW()),
('reports.installments', 'تقرير أقساط الطلاب', 'reports', 'عرض تقرير الأقساط.', NOW()),
('reports.movements', 'تقرير التحركات المالية', 'reports', 'عرض التحركات المالية.', NOW()),
('reports.payments', 'تقرير المدفوعات', 'reports', 'عرض تقرير المدفوعات.', NOW()),
('system.view', 'عرض إدارة النظام', 'system', 'فتح لوحة إدارة النظام.', NOW()),
('accounts.manage', 'إدارة الحسابات', 'system', 'إدارة شجرة الحسابات وأنواعها.', NOW()),
('schools.manage', 'إدارة المدارس والصفوف', 'system', 'إدارة المدارس والصفوف والقسط السنوي.', NOW());
