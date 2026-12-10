-- Attendance calendar and biometric payroll integration.

CREATE TABLE IF NOT EXISTS employee_work_schedules (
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
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS hr_holidays (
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
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS employee_leaves (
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
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS payroll_attendance_snapshots (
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
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT IGNORE INTO employee_work_schedules
  (employee_id,weekday,is_working,required_shifts,first_shift_start,first_shift_end,second_shift_start,second_shift_end,created_at)
SELECT employees.id, weekdays.weekday,
       IF(weekdays.weekday IN (7,1,2,3,4),1,0),
       IF(employees.employee_type='driver',2,1),
       employees.first_shift_start,employees.first_shift_end,
       employees.second_shift_start,employees.second_shift_end,NOW()
FROM employees
CROSS JOIN (
  SELECT 1 weekday UNION ALL SELECT 2 UNION ALL SELECT 3 UNION ALL SELECT 4
  UNION ALL SELECT 5 UNION ALL SELECT 6 UNION ALL SELECT 7
) weekdays
WHERE employees.deleted_at IS NULL;
