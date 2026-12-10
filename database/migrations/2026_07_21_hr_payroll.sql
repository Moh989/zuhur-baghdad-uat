CREATE TABLE IF NOT EXISTS employees (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  employee_code VARCHAR(40) NOT NULL UNIQUE,
  employee_type ENUM('teaching','driver') NOT NULL,
  school_id BIGINT UNSIGNED NULL,
  full_name VARCHAR(180) NOT NULL,
  address VARCHAR(255) NOT NULL,
  national_id VARCHAR(80) NOT NULL UNIQUE,
  bank_account_number VARCHAR(100) NOT NULL,
  job_title VARCHAR(140) NOT NULL,
  phone VARCHAR(30) NULL,
  hire_date DATE NULL,
  monthly_salary DECIMAL(14,2) NOT NULL DEFAULT 0,
  first_shift_start TIME NULL,
  first_shift_end TIME NULL,
  second_shift_start TIME NULL,
  second_shift_end TIME NULL,
  status ENUM('active','inactive') NOT NULL DEFAULT 'active',
  notes TEXT NULL,
  created_by BIGINT UNSIGNED NULL,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at TIMESTAMP NULL DEFAULT NULL ON UPDATE CURRENT_TIMESTAMP,
  deleted_at TIMESTAMP NULL DEFAULT NULL,
  CONSTRAINT fk_employees_school FOREIGN KEY (school_id) REFERENCES schools(id) ON DELETE SET NULL,
  CONSTRAINT fk_employees_creator FOREIGN KEY (created_by) REFERENCES users(id) ON DELETE SET NULL,
  INDEX idx_employees_type_status (employee_type, status),
  INDEX idx_employees_school (school_id),
  INDEX idx_employees_name (full_name)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS payroll_runs (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  payroll_month DATE NOT NULL,
  standard_days TINYINT UNSIGNED NOT NULL DEFAULT 30,
  employees_count INT UNSIGNED NOT NULL DEFAULT 0,
  total_amount DECIMAL(16,2) NOT NULL DEFAULT 0,
  notes VARCHAR(255) NULL,
  status ENUM('draft','calculated','closed') NOT NULL DEFAULT 'draft',
  generated_by BIGINT UNSIGNED NULL,
  closed_by BIGINT UNSIGNED NULL,
  closed_at DATETIME NULL,
  carried_from_run_id BIGINT UNSIGNED NULL,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at TIMESTAMP NULL DEFAULT NULL ON UPDATE CURRENT_TIMESTAMP,
  deleted_at TIMESTAMP NULL DEFAULT NULL,
  CONSTRAINT fk_payroll_runs_user FOREIGN KEY (generated_by) REFERENCES users(id) ON DELETE SET NULL,
  UNIQUE KEY uq_payroll_runs_month (payroll_month),
  INDEX idx_payroll_runs_month (payroll_month),
  INDEX idx_payroll_runs_status (status)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS payroll_items (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  payroll_run_id BIGINT UNSIGNED NOT NULL,
  employee_id BIGINT UNSIGNED NOT NULL,
  employee_code VARCHAR(40) NOT NULL,
  employee_name VARCHAR(180) NOT NULL,
  employee_type ENUM('teaching','driver') NOT NULL,
  address VARCHAR(255) NOT NULL,
  national_id VARCHAR(80) NOT NULL,
  bank_account_number VARCHAR(100) NOT NULL,
  job_title VARCHAR(140) NOT NULL,
  school_name VARCHAR(180) NULL,
  monthly_salary DECIMAL(14,2) NOT NULL DEFAULT 0,
  attendance_days DECIMAL(5,2) NOT NULL DEFAULT 0,
  daily_rate DECIMAL(14,4) NOT NULL DEFAULT 0,
  calculated_salary DECIMAL(14,2) NOT NULL DEFAULT 0,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at TIMESTAMP NULL DEFAULT NULL ON UPDATE CURRENT_TIMESTAMP,
  deleted_at TIMESTAMP NULL DEFAULT NULL,
  CONSTRAINT fk_payroll_items_run FOREIGN KEY (payroll_run_id) REFERENCES payroll_runs(id) ON DELETE CASCADE,
  CONSTRAINT fk_payroll_items_employee FOREIGN KEY (employee_id) REFERENCES employees(id),
  UNIQUE KEY uq_payroll_items_run_employee (payroll_run_id, employee_id),
  INDEX idx_payroll_items_employee (employee_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT IGNORE INTO permissions (slug, name, module, description, created_at) VALUES
('hr.view', 'عرض الموارد البشرية', 'hr', 'عرض سجل الكادر التدريسي والسائقين.', NOW()),
('hr.manage', 'إدارة الموظفين', 'hr', 'إضافة وتعديل بيانات موظفي الموارد البشرية.', NOW()),
('hr.payroll', 'احتساب الرواتب', 'hr', 'إنشاء وحفظ كشوف الرواتب الشهرية.', NOW()),
('hr.export', 'تصدير كشوف الرواتب', 'hr', 'تصدير كشوف البنك والمحاسب والرواتب إلى Excel.', NOW());

INSERT IGNORE INTO role_permissions (role_id, permission_id)
SELECT roles.id, permissions.id FROM roles
INNER JOIN permissions ON permissions.slug IN ('hr.view','hr.manage','hr.payroll','hr.export')
WHERE roles.slug IN ('super_admin','management');
