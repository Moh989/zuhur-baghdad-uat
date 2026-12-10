-- ملف إنشاء الجداول فقط.
-- آمن للاستيراد على قاعدة موجودة: لا يحذف أي جدول ولا يفرغ أي بيانات.
-- للتحديثات على قاعدة فعلية استخدم ملفات database/migrations فقط.

-- اختر قاعدة zhoumuxv_system من phpMyAdmin قبل الاستيراد.
-- لا يحتوي الملف عمداً على CREATE DATABASE أو USE ليتوافق مع صلاحيات cPanel.

SET FOREIGN_KEY_CHECKS = 0;
SET FOREIGN_KEY_CHECKS = 1;

CREATE TABLE IF NOT EXISTS roles (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  name VARCHAR(120) NOT NULL,
  slug VARCHAR(120) NOT NULL UNIQUE,
  description VARCHAR(255) NULL,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at TIMESTAMP NULL DEFAULT NULL ON UPDATE CURRENT_TIMESTAMP,
  deleted_at TIMESTAMP NULL DEFAULT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS permissions (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  name VARCHAR(160) NOT NULL,
  slug VARCHAR(160) NOT NULL UNIQUE,
  module VARCHAR(80) NOT NULL,
  description VARCHAR(255) NULL,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at TIMESTAMP NULL DEFAULT NULL ON UPDATE CURRENT_TIMESTAMP,
  deleted_at TIMESTAMP NULL DEFAULT NULL,
  INDEX idx_permissions_module (module)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS role_permissions (
  role_id BIGINT UNSIGNED NOT NULL,
  permission_id BIGINT UNSIGNED NOT NULL,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (role_id, permission_id),
  CONSTRAINT fk_role_permissions_role FOREIGN KEY (role_id) REFERENCES roles(id) ON DELETE CASCADE,
  CONSTRAINT fk_role_permissions_permission FOREIGN KEY (permission_id) REFERENCES permissions(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS users (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  role_id BIGINT UNSIGNED NOT NULL,
  assigned_school_id BIGINT UNSIGNED NULL,
  name VARCHAR(160) NOT NULL,
  username VARCHAR(80) NOT NULL UNIQUE,
  email VARCHAR(160) NULL UNIQUE,
  password_hash VARCHAR(255) NOT NULL,
  status ENUM('active','inactive','suspended') NOT NULL DEFAULT 'active',
  is_developer TINYINT(1) NOT NULL DEFAULT 0,
  is_hidden TINYINT(1) NOT NULL DEFAULT 0,
  is_protected TINYINT(1) NOT NULL DEFAULT 0,
  avatar VARCHAR(255) NULL,
  last_login_at DATETIME NULL,
  last_seen_at DATETIME NULL,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at TIMESTAMP NULL DEFAULT NULL ON UPDATE CURRENT_TIMESTAMP,
  deleted_at TIMESTAMP NULL DEFAULT NULL,
  CONSTRAINT fk_users_role FOREIGN KEY (role_id) REFERENCES roles(id),
  INDEX idx_users_status (status),
  INDEX idx_users_assigned_school (assigned_school_id),
  INDEX idx_users_last_seen (last_seen_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS login_attempts (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  attempt_key CHAR(64) NOT NULL,
  attempts SMALLINT UNSIGNED NOT NULL DEFAULT 0,
  first_attempt_at DATETIME NOT NULL,
  last_attempt_at DATETIME NOT NULL,
  locked_until DATETIME NULL,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at TIMESTAMP NULL DEFAULT NULL ON UPDATE CURRENT_TIMESTAMP,
  UNIQUE KEY uq_login_attempts_key (attempt_key),
  INDEX idx_login_attempts_locked (locked_until)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS user_cashboxes (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  user_id BIGINT UNSIGNED NOT NULL,
  cashbox_type ENUM('cash','pos') NOT NULL DEFAULT 'cash',
  name VARCHAR(180) NOT NULL,
  account_id BIGINT UNSIGNED NULL,
  status ENUM('active','inactive') NOT NULL DEFAULT 'active',
  created_by BIGINT UNSIGNED NULL,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at TIMESTAMP NULL DEFAULT NULL ON UPDATE CURRENT_TIMESTAMP,
  deleted_at TIMESTAMP NULL DEFAULT NULL,
  CONSTRAINT fk_user_cashboxes_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE,
  CONSTRAINT fk_user_cashboxes_creator FOREIGN KEY (created_by) REFERENCES users(id) ON DELETE SET NULL,
  UNIQUE KEY uq_user_cashboxes_user_type (user_id, cashbox_type),
  INDEX idx_user_cashboxes_status (status),
  INDEX idx_user_cashboxes_account (account_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT IGNORE INTO user_cashboxes (user_id, cashbox_type, name, status, created_by, created_at)
SELECT users.id, 'cash', CONCAT('صندوق النقد - ', users.name), 'active', users.id, NOW()
FROM users
WHERE users.deleted_at IS NULL AND users.is_hidden = 0;

INSERT IGNORE INTO user_cashboxes (user_id, cashbox_type, name, status, created_by, created_at)
SELECT users.id, 'pos', CONCAT('صندوق POS - ', users.name), 'active', users.id, NOW()
FROM users
WHERE users.deleted_at IS NULL AND users.is_hidden = 0;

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

CREATE TABLE IF NOT EXISTS academic_years (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  name VARCHAR(40) NOT NULL UNIQUE,
  start_date DATE NOT NULL,
  end_date DATE NOT NULL,
  is_current TINYINT(1) NOT NULL DEFAULT 0,
  status ENUM('active','inactive') NOT NULL DEFAULT 'active',
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at TIMESTAMP NULL DEFAULT NULL ON UPDATE CURRENT_TIMESTAMP,
  deleted_at TIMESTAMP NULL DEFAULT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS schools (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  name VARCHAR(160) NOT NULL,
  code VARCHAR(40) NOT NULL UNIQUE,
  gender ENUM('boys','girls') NOT NULL,
  level_type ENUM('primary','middle','preparatory') NOT NULL,
  sort_order INT UNSIGNED NOT NULL DEFAULT 0,
  status ENUM('active','inactive') NOT NULL DEFAULT 'active',
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at TIMESTAMP NULL DEFAULT NULL ON UPDATE CURRENT_TIMESTAMP,
  deleted_at TIMESTAMP NULL DEFAULT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS user_school_assignments (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  user_id BIGINT UNSIGNED NOT NULL,
  school_id BIGINT UNSIGNED NOT NULL,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at TIMESTAMP NULL DEFAULT NULL ON UPDATE CURRENT_TIMESTAMP,
  CONSTRAINT fk_user_school_assignments_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE,
  CONSTRAINT fk_user_school_assignments_school FOREIGN KEY (school_id) REFERENCES schools(id) ON DELETE CASCADE,
  UNIQUE KEY uq_user_school_assignments_user_school (user_id, school_id),
  INDEX idx_user_school_assignments_user (user_id),
  INDEX idx_user_school_assignments_school (school_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS education_stages (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  school_id BIGINT UNSIGNED NOT NULL,
  name VARCHAR(160) NOT NULL,
  sort_order INT UNSIGNED NOT NULL DEFAULT 0,
  status ENUM('active','inactive') NOT NULL DEFAULT 'active',
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at TIMESTAMP NULL DEFAULT NULL ON UPDATE CURRENT_TIMESTAMP,
  deleted_at TIMESTAMP NULL DEFAULT NULL,
  CONSTRAINT fk_stages_school FOREIGN KEY (school_id) REFERENCES schools(id),
  INDEX idx_stages_school (school_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS classes (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  school_id BIGINT UNSIGNED NOT NULL,
  stage_id BIGINT UNSIGNED NOT NULL,
  name VARCHAR(160) NOT NULL,
  annual_fee DECIMAL(14,2) NOT NULL DEFAULT 0,
  installments_count TINYINT UNSIGNED NOT NULL DEFAULT 3,
  sort_order INT UNSIGNED NOT NULL DEFAULT 0,
  status ENUM('active','inactive') NOT NULL DEFAULT 'active',
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at TIMESTAMP NULL DEFAULT NULL ON UPDATE CURRENT_TIMESTAMP,
  deleted_at TIMESTAMP NULL DEFAULT NULL,
  CONSTRAINT fk_classes_school FOREIGN KEY (school_id) REFERENCES schools(id),
  CONSTRAINT fk_classes_stage FOREIGN KEY (stage_id) REFERENCES education_stages(id),
  INDEX idx_classes_stage (stage_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS account_types (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  name VARCHAR(120) NOT NULL,
  slug VARCHAR(80) NOT NULL UNIQUE,
  normal_balance ENUM('debit','credit') NOT NULL,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at TIMESTAMP NULL DEFAULT NULL ON UPDATE CURRENT_TIMESTAMP,
  deleted_at TIMESTAMP NULL DEFAULT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS accounts (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  account_type_id BIGINT UNSIGNED NOT NULL,
  parent_id BIGINT UNSIGNED NULL,
  code VARCHAR(40) NOT NULL UNIQUE,
  name VARCHAR(160) NOT NULL,
  status ENUM('active','inactive') NOT NULL DEFAULT 'active',
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at TIMESTAMP NULL DEFAULT NULL ON UPDATE CURRENT_TIMESTAMP,
  deleted_at TIMESTAMP NULL DEFAULT NULL,
  CONSTRAINT fk_accounts_type FOREIGN KEY (account_type_id) REFERENCES account_types(id),
  CONSTRAINT fk_accounts_parent FOREIGN KEY (parent_id) REFERENCES accounts(id) ON DELETE SET NULL,
  INDEX idx_accounts_parent (parent_id),
  INDEX idx_accounts_type (account_type_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS students (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  student_code VARCHAR(40) NOT NULL UNIQUE,
  full_name VARCHAR(220) NOT NULL,
  birth_date DATE NULL,
  gender ENUM('male','female') NOT NULL,
  national_id VARCHAR(80) NULL,
  address VARCHAR(255) NULL,
  guardian_name VARCHAR(180) NOT NULL,
  guardian_phone VARCHAR(40) NOT NULL,
  alternate_phone VARCHAR(40) NULL,
  school_id BIGINT UNSIGNED NOT NULL,
  stage_id BIGINT UNSIGNED NOT NULL,
  class_id BIGINT UNSIGNED NOT NULL,
  academic_year_id BIGINT UNSIGNED NOT NULL,
  status ENUM('active','withdrawn','graduated','transferred','reserved') NOT NULL DEFAULT 'active',
  photo_path VARCHAR(255) NULL,
  notes TEXT NULL,
  annual_fee DECIMAL(14,2) NOT NULL DEFAULT 0,
  payment_plan ENUM('annual','two_payments','three_payments','monthly','custom') NOT NULL DEFAULT 'annual',
  created_by BIGINT UNSIGNED NULL,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at TIMESTAMP NULL DEFAULT NULL ON UPDATE CURRENT_TIMESTAMP,
  deleted_at TIMESTAMP NULL DEFAULT NULL,
  CONSTRAINT fk_students_school FOREIGN KEY (school_id) REFERENCES schools(id),
  CONSTRAINT fk_students_stage FOREIGN KEY (stage_id) REFERENCES education_stages(id),
  CONSTRAINT fk_students_class FOREIGN KEY (class_id) REFERENCES classes(id),
  CONSTRAINT fk_students_year FOREIGN KEY (academic_year_id) REFERENCES academic_years(id),
  CONSTRAINT fk_students_user FOREIGN KEY (created_by) REFERENCES users(id) ON DELETE SET NULL,
  INDEX idx_students_name (full_name),
  INDEX idx_students_guardian_phone (guardian_phone),
  INDEX idx_students_status (status),
  INDEX idx_students_school_stage (school_id, stage_id),
  INDEX idx_students_year_school_deleted (academic_year_id, school_id, deleted_at, id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS student_academic_records (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  student_id BIGINT UNSIGNED NOT NULL,
  academic_year_id BIGINT UNSIGNED NOT NULL,
  school_id BIGINT UNSIGNED NOT NULL,
  stage_id BIGINT UNSIGNED NOT NULL,
  class_id BIGINT UNSIGNED NOT NULL,
  result VARCHAR(20) NOT NULL DEFAULT 'active',
  promoted_to_academic_year_id BIGINT UNSIGNED NULL,
  promoted_to_class_id BIGINT UNSIGNED NULL,
  promoted_at DATETIME NULL,
  created_by BIGINT UNSIGNED NULL,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at TIMESTAMP NULL DEFAULT NULL ON UPDATE CURRENT_TIMESTAMP,
  deleted_at TIMESTAMP NULL DEFAULT NULL,
  CONSTRAINT fk_student_record_student FOREIGN KEY (student_id) REFERENCES students(id) ON DELETE CASCADE,
  CONSTRAINT fk_student_record_year FOREIGN KEY (academic_year_id) REFERENCES academic_years(id),
  CONSTRAINT fk_student_record_school FOREIGN KEY (school_id) REFERENCES schools(id),
  CONSTRAINT fk_student_record_stage FOREIGN KEY (stage_id) REFERENCES education_stages(id),
  CONSTRAINT fk_student_record_class FOREIGN KEY (class_id) REFERENCES classes(id),
  CONSTRAINT fk_student_record_target_year FOREIGN KEY (promoted_to_academic_year_id) REFERENCES academic_years(id) ON DELETE SET NULL,
  CONSTRAINT fk_student_record_target_class FOREIGN KEY (promoted_to_class_id) REFERENCES classes(id) ON DELETE SET NULL,
  CONSTRAINT fk_student_record_user FOREIGN KEY (created_by) REFERENCES users(id) ON DELETE SET NULL,
  UNIQUE KEY uq_student_record_year (student_id, academic_year_id),
  INDEX idx_student_record_year (academic_year_id),
  INDEX idx_student_record_result (result)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS seat_reservations (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  reservation_code VARCHAR(40) NOT NULL UNIQUE,
  student_id BIGINT UNSIGNED NULL,
  student_name VARCHAR(220) NOT NULL,
  guardian_name VARCHAR(180) NOT NULL,
  phone VARCHAR(40) NOT NULL,
  requested_school_id BIGINT UNSIGNED NOT NULL,
  requested_stage_id BIGINT UNSIGNED NOT NULL,
  requested_class_id BIGINT UNSIGNED NOT NULL,
  academic_year_id BIGINT UNSIGNED NULL,
  reservation_date DATE NOT NULL,
  deposit_amount DECIMAL(14,2) NOT NULL DEFAULT 0,
  status ENUM('new','confirmed','cancelled','converted') NOT NULL DEFAULT 'new',
  cancellation_reason VARCHAR(255) NULL,
  refund_amount DECIMAL(14,2) NOT NULL DEFAULT 0,
  retained_amount DECIMAL(14,2) NOT NULL DEFAULT 0,
  cancelled_at DATETIME NULL,
  cancelled_by BIGINT UNSIGNED NULL,
  cancellation_voucher_id BIGINT UNSIGNED NULL,
  notes TEXT NULL,
  converted_student_id BIGINT UNSIGNED NULL,
  created_by BIGINT UNSIGNED NULL,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at TIMESTAMP NULL DEFAULT NULL ON UPDATE CURRENT_TIMESTAMP,
  deleted_at TIMESTAMP NULL DEFAULT NULL,
  CONSTRAINT fk_reservations_school FOREIGN KEY (requested_school_id) REFERENCES schools(id),
  CONSTRAINT fk_reservations_stage FOREIGN KEY (requested_stage_id) REFERENCES education_stages(id),
  CONSTRAINT fk_reservations_class FOREIGN KEY (requested_class_id) REFERENCES classes(id),
  CONSTRAINT fk_reservations_year FOREIGN KEY (academic_year_id) REFERENCES academic_years(id) ON DELETE SET NULL,
  CONSTRAINT fk_reservations_selected_student FOREIGN KEY (student_id) REFERENCES students(id) ON DELETE SET NULL,
  CONSTRAINT fk_reservations_student FOREIGN KEY (converted_student_id) REFERENCES students(id) ON DELETE SET NULL,
  CONSTRAINT fk_reservations_user FOREIGN KEY (created_by) REFERENCES users(id) ON DELETE SET NULL,
  CONSTRAINT fk_reservations_cancelled_by FOREIGN KEY (cancelled_by) REFERENCES users(id) ON DELETE SET NULL,
  INDEX idx_reservations_phone (phone),
  INDEX idx_reservations_year (academic_year_id),
  INDEX idx_reservations_status (status)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS installments (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  installment_code VARCHAR(40) NOT NULL UNIQUE,
  student_id BIGINT UNSIGNED NOT NULL,
  seat_reservation_id BIGINT UNSIGNED NULL,
  academic_year_id BIGINT UNSIGNED NOT NULL,
  title VARCHAR(160) NOT NULL,
  sequence_number INT UNSIGNED NOT NULL DEFAULT 1,
  total_amount DECIMAL(14,2) NOT NULL DEFAULT 0,
  paid_amount DECIMAL(14,2) NOT NULL DEFAULT 0,
  remaining_amount DECIMAL(14,2) NOT NULL DEFAULT 0,
  due_date DATE NOT NULL,
  last_payment_date DATE NULL,
  status ENUM('unpaid','partial','paid','overdue','void','partial_exempt','full_exempt') NOT NULL DEFAULT 'unpaid',
  notes TEXT NULL,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at TIMESTAMP NULL DEFAULT NULL ON UPDATE CURRENT_TIMESTAMP,
  deleted_at TIMESTAMP NULL DEFAULT NULL,
  CONSTRAINT fk_installments_student FOREIGN KEY (student_id) REFERENCES students(id),
  CONSTRAINT fk_installments_reservation FOREIGN KEY (seat_reservation_id) REFERENCES seat_reservations(id) ON DELETE SET NULL,
  CONSTRAINT fk_installments_year FOREIGN KEY (academic_year_id) REFERENCES academic_years(id),
  CHECK (paid_amount <= total_amount),
  CHECK (remaining_amount >= 0),
  INDEX idx_installments_student (student_id),
  INDEX idx_installments_reservation (seat_reservation_id),
  INDEX idx_installments_due_date (due_date),
  INDEX idx_installments_status (status),
  INDEX idx_installments_student_open_due (student_id, deleted_at, due_date, status),
  INDEX idx_installments_year_due_open (academic_year_id, deleted_at, due_date, student_id),
  INDEX idx_installments_due_open_student (deleted_at, due_date, student_id, status)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS payments (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  payment_code VARCHAR(40) NOT NULL UNIQUE,
  student_id BIGINT UNSIGNED NOT NULL,
  seat_reservation_id BIGINT UNSIGNED NULL,
  payer_name VARCHAR(180) NOT NULL,
  payer_relation VARCHAR(80) NULL,
  received_by_user_id BIGINT UNSIGNED NOT NULL,
  payment_method ENUM('cash','bank_transfer','card','cheque','other') NOT NULL DEFAULT 'cash',
  payment_status ENUM('completed','pending','cancelled','reversed') NOT NULL DEFAULT 'completed',
  total_amount DECIMAL(14,2) NOT NULL,
  reference_number VARCHAR(120) NULL,
  attachment_path VARCHAR(255) NULL,
  voucher_id BIGINT UNSIGNED NULL,
  receipt_id BIGINT UNSIGNED NULL,
  cancelled_by BIGINT UNSIGNED NULL,
  cancelled_at DATETIME NULL,
  cancellation_reason VARCHAR(255) NULL,
  method ENUM('cash','bank_transfer','card','cheque','other') NOT NULL DEFAULT 'cash',
  amount DECIMAL(14,2) NOT NULL,
  payment_date DATE NOT NULL,
  received_by BIGINT UNSIGNED NOT NULL,
  notes TEXT NULL,
  status ENUM('posted','void') NOT NULL DEFAULT 'posted',
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at TIMESTAMP NULL DEFAULT NULL ON UPDATE CURRENT_TIMESTAMP,
  deleted_at TIMESTAMP NULL DEFAULT NULL,
  CONSTRAINT fk_payments_student FOREIGN KEY (student_id) REFERENCES students(id),
  CONSTRAINT fk_payments_reservation FOREIGN KEY (seat_reservation_id) REFERENCES seat_reservations(id) ON DELETE SET NULL,
  CONSTRAINT fk_payments_receiver_user FOREIGN KEY (received_by_user_id) REFERENCES users(id),
  CONSTRAINT fk_payments_receiver FOREIGN KEY (received_by) REFERENCES users(id),
  CONSTRAINT fk_payments_cancelled_by FOREIGN KEY (cancelled_by) REFERENCES users(id) ON DELETE SET NULL,
  INDEX idx_payments_student (student_id),
  INDEX idx_payments_reservation (seat_reservation_id),
  INDEX idx_payments_date (payment_date),
  INDEX idx_payments_method (method),
  INDEX idx_payments_status (payment_status),
  INDEX idx_payments_receipt (receipt_id),
  INDEX idx_payments_voucher (voucher_id),
  INDEX idx_payments_list_date (deleted_at, payment_date, id),
  INDEX idx_payments_completed_active (payment_status, deleted_at, id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS payment_allocations (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  payment_id BIGINT UNSIGNED NOT NULL,
  installment_id BIGINT UNSIGNED NOT NULL,
  allocated_amount DECIMAL(14,2) NOT NULL,
  amount DECIMAL(14,2) NOT NULL,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at TIMESTAMP NULL DEFAULT NULL ON UPDATE CURRENT_TIMESTAMP,
  deleted_at TIMESTAMP NULL DEFAULT NULL,
  CONSTRAINT fk_allocations_payment FOREIGN KEY (payment_id) REFERENCES payments(id),
  CONSTRAINT fk_allocations_installment FOREIGN KEY (installment_id) REFERENCES installments(id),
  INDEX idx_allocations_payment (payment_id),
  INDEX idx_allocations_installment (installment_id),
  INDEX idx_allocations_installment_active (installment_id, deleted_at, payment_id, allocated_amount)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS receipts (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  receipt_number VARCHAR(40) NOT NULL UNIQUE,
  payment_id BIGINT UNSIGNED NOT NULL,
  student_id BIGINT UNSIGNED NOT NULL,
  receipt_date DATE NOT NULL,
  amount DECIMAL(14,2) NOT NULL,
  amount_in_words VARCHAR(255) NOT NULL,
  printed_count INT UNSIGNED NOT NULL DEFAULT 0,
  created_by BIGINT UNSIGNED NOT NULL,
  receipt_type ENUM('student_payment','reservation_deposit','manual') NOT NULL DEFAULT 'student_payment',
  print_size ENUM('a5') NOT NULL DEFAULT 'a5',
  status ENUM('posted','void') NOT NULL DEFAULT 'posted',
  issued_by BIGINT UNSIGNED NOT NULL,
  issued_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at TIMESTAMP NULL DEFAULT NULL ON UPDATE CURRENT_TIMESTAMP,
  deleted_at TIMESTAMP NULL DEFAULT NULL,
  CONSTRAINT fk_receipts_payment FOREIGN KEY (payment_id) REFERENCES payments(id),
  CONSTRAINT fk_receipts_student FOREIGN KEY (student_id) REFERENCES students(id),
  CONSTRAINT fk_receipts_created_by FOREIGN KEY (created_by) REFERENCES users(id),
  CONSTRAINT fk_receipts_user FOREIGN KEY (issued_by) REFERENCES users(id),
  INDEX idx_receipts_payment (payment_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS vouchers (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  voucher_number VARCHAR(40) NOT NULL UNIQUE,
  voucher_type ENUM('receipt','payment','journal','adjustment') NOT NULL DEFAULT 'receipt',
  type ENUM('receipt','payment','journal','adjustment') NOT NULL,
  voucher_date DATE NOT NULL,
  student_id BIGINT UNSIGNED NULL,
  payment_id BIGINT UNSIGNED NULL,
  school_id BIGINT UNSIGNED NULL,
  party_name VARCHAR(180) NULL,
  total_debit DECIMAL(14,2) NOT NULL DEFAULT 0,
  total_credit DECIMAL(14,2) NOT NULL DEFAULT 0,
  description TEXT NULL,
  related_module VARCHAR(80) NULL,
  related_id BIGINT UNSIGNED NULL,
  created_by BIGINT UNSIGNED NULL,
  total_amount DECIMAL(14,2) NOT NULL DEFAULT 0,
  method ENUM('cash','bank_transfer','card','cheque','other') NOT NULL DEFAULT 'cash',
  statement TEXT NOT NULL,
  organized_by BIGINT UNSIGNED NOT NULL,
  approved_by BIGINT UNSIGNED NULL,
  approval_status ENUM('draft','pending','approved','rejected') NOT NULL DEFAULT 'approved',
  adjustment_reason VARCHAR(255) NULL,
  status ENUM('posted','void') NOT NULL DEFAULT 'posted',
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at TIMESTAMP NULL DEFAULT NULL ON UPDATE CURRENT_TIMESTAMP,
  deleted_at TIMESTAMP NULL DEFAULT NULL,
  CONSTRAINT fk_vouchers_student FOREIGN KEY (student_id) REFERENCES students(id) ON DELETE SET NULL,
  CONSTRAINT fk_vouchers_payment FOREIGN KEY (payment_id) REFERENCES payments(id) ON DELETE SET NULL,
  CONSTRAINT fk_vouchers_school FOREIGN KEY (school_id) REFERENCES schools(id) ON DELETE SET NULL,
  CONSTRAINT fk_vouchers_created_by FOREIGN KEY (created_by) REFERENCES users(id) ON DELETE SET NULL,
  CONSTRAINT fk_vouchers_user FOREIGN KEY (organized_by) REFERENCES users(id),
  CONSTRAINT fk_vouchers_approved_by FOREIGN KEY (approved_by) REFERENCES users(id) ON DELETE SET NULL,
  INDEX idx_vouchers_type (type),
  INDEX idx_vouchers_school (school_id),
  INDEX idx_vouchers_date (voucher_date),
  INDEX idx_vouchers_type_active_date (type, deleted_at, voucher_date, id),
  INDEX idx_vouchers_organizer_type_active_date (organized_by, type, deleted_at, voucher_date, id),
  INDEX idx_vouchers_school_type_active_date (school_id, type, deleted_at, voucher_date, id),
  INDEX idx_vouchers_related_status (related_module, related_id, status, deleted_at),
  INDEX idx_vouchers_payment_status (payment_id, status, deleted_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS voucher_entries (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  voucher_id BIGINT UNSIGNED NOT NULL,
  account_id BIGINT UNSIGNED NOT NULL,
  debit DECIMAL(14,2) NOT NULL DEFAULT 0,
  credit DECIMAL(14,2) NOT NULL DEFAULT 0,
  description VARCHAR(255) NULL,
  statement VARCHAR(255) NULL,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at TIMESTAMP NULL DEFAULT NULL ON UPDATE CURRENT_TIMESTAMP,
  deleted_at TIMESTAMP NULL DEFAULT NULL,
  CONSTRAINT fk_entries_voucher FOREIGN KEY (voucher_id) REFERENCES vouchers(id) ON DELETE CASCADE,
  CONSTRAINT fk_entries_account FOREIGN KEY (account_id) REFERENCES accounts(id),
  CHECK (debit >= 0),
  CHECK (credit >= 0),
  CHECK (NOT (debit > 0 AND credit > 0)),
  INDEX idx_entries_voucher (voucher_id),
  INDEX idx_entries_account (account_id),
  INDEX idx_entries_account_active (account_id, deleted_at, voucher_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS financial_movements (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  movement_date DATE NOT NULL,
  type ENUM('receipt','payment','journal','adjustment','student_payment','discount','exemption') NOT NULL,
  reference_type VARCHAR(80) NOT NULL,
  reference_id BIGINT UNSIGNED NOT NULL,
  student_id BIGINT UNSIGNED NULL,
  account_id BIGINT UNSIGNED NULL,
  debit DECIMAL(14,2) NOT NULL DEFAULT 0,
  credit DECIMAL(14,2) NOT NULL DEFAULT 0,
  description VARCHAR(255) NULL,
  created_by BIGINT UNSIGNED NULL,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at TIMESTAMP NULL DEFAULT NULL ON UPDATE CURRENT_TIMESTAMP,
  deleted_at TIMESTAMP NULL DEFAULT NULL,
  CONSTRAINT fk_movements_student FOREIGN KEY (student_id) REFERENCES students(id) ON DELETE SET NULL,
  CONSTRAINT fk_movements_account FOREIGN KEY (account_id) REFERENCES accounts(id) ON DELETE SET NULL,
  CONSTRAINT fk_movements_user FOREIGN KEY (created_by) REFERENCES users(id) ON DELETE SET NULL,
  INDEX idx_movements_date_type (movement_date, type),
  INDEX idx_movements_reference (reference_type, reference_id),
  INDEX idx_movements_account_active_date (account_id, deleted_at, movement_date, id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS financial_year_closures (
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
  CONSTRAINT fk_financial_closure_year FOREIGN KEY (academic_year_id) REFERENCES academic_years(id),
  CONSTRAINT fk_financial_closure_next_year FOREIGN KEY (next_academic_year_id) REFERENCES academic_years(id),
  CONSTRAINT fk_financial_closure_voucher FOREIGN KEY (closing_voucher_id) REFERENCES vouchers(id) ON DELETE SET NULL,
  CONSTRAINT fk_financial_closure_result_account FOREIGN KEY (result_account_id) REFERENCES accounts(id) ON DELETE SET NULL,
  CONSTRAINT fk_financial_closure_user FOREIGN KEY (closed_by) REFERENCES users(id) ON DELETE SET NULL,
  INDEX idx_financial_closure_next_year (next_academic_year_id),
  INDEX idx_financial_closure_voucher (closing_voucher_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS school_cashbox_movements (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  school_id BIGINT UNSIGNED NOT NULL,
  movement_date DATE NOT NULL,
  direction ENUM('in','out') NOT NULL,
  cashbox_type ENUM('cash','pos') NOT NULL DEFAULT 'cash',
  amount DECIMAL(14,2) NOT NULL DEFAULT 0,
  source_type VARCHAR(80) NOT NULL,
  source_id BIGINT UNSIGNED NOT NULL,
  payment_id BIGINT UNSIGNED NULL,
  voucher_id BIGINT UNSIGNED NULL,
  student_id BIGINT UNSIGNED NULL,
  description VARCHAR(255) NULL,
  created_by BIGINT UNSIGNED NULL,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at TIMESTAMP NULL DEFAULT NULL ON UPDATE CURRENT_TIMESTAMP,
  deleted_at TIMESTAMP NULL DEFAULT NULL,
  CONSTRAINT fk_school_cashbox_school FOREIGN KEY (school_id) REFERENCES schools(id) ON DELETE CASCADE,
  CONSTRAINT fk_school_cashbox_payment FOREIGN KEY (payment_id) REFERENCES payments(id) ON DELETE SET NULL,
  CONSTRAINT fk_school_cashbox_voucher FOREIGN KEY (voucher_id) REFERENCES vouchers(id) ON DELETE SET NULL,
  CONSTRAINT fk_school_cashbox_student FOREIGN KEY (student_id) REFERENCES students(id) ON DELETE SET NULL,
  CONSTRAINT fk_school_cashbox_user FOREIGN KEY (created_by) REFERENCES users(id) ON DELETE SET NULL,
  INDEX idx_school_cashbox_school_date (school_id, movement_date),
  INDEX idx_school_cashbox_type_date (school_id, cashbox_type, movement_date),
  INDEX idx_school_cashbox_source (source_type, source_id),
  INDEX idx_school_cashbox_direction (direction),
  INDEX idx_cashbox_owner_active_date (created_by, deleted_at, movement_date, school_id, direction, cashbox_type)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS discounts (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  student_id BIGINT UNSIGNED NOT NULL,
  installment_id BIGINT UNSIGNED NULL,
  seat_reservation_id BIGINT UNSIGNED NULL,
  voucher_id BIGINT UNSIGNED NULL,
  amount DECIMAL(14,2) NOT NULL,
  reason VARCHAR(255) NOT NULL,
  approved_by BIGINT UNSIGNED NULL,
  status ENUM('pending','approved','rejected') NOT NULL DEFAULT 'pending',
  created_by BIGINT UNSIGNED NULL,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at TIMESTAMP NULL DEFAULT NULL ON UPDATE CURRENT_TIMESTAMP,
  deleted_at TIMESTAMP NULL DEFAULT NULL,
  CONSTRAINT fk_discounts_student FOREIGN KEY (student_id) REFERENCES students(id),
  CONSTRAINT fk_discounts_installment FOREIGN KEY (installment_id) REFERENCES installments(id) ON DELETE SET NULL,
  CONSTRAINT fk_discounts_reservation FOREIGN KEY (seat_reservation_id) REFERENCES seat_reservations(id) ON DELETE SET NULL,
  CONSTRAINT fk_discounts_voucher FOREIGN KEY (voucher_id) REFERENCES vouchers(id) ON DELETE SET NULL,
  CONSTRAINT fk_discounts_approved_by FOREIGN KEY (approved_by) REFERENCES users(id) ON DELETE SET NULL,
  CONSTRAINT fk_discounts_user FOREIGN KEY (created_by) REFERENCES users(id) ON DELETE SET NULL,
  INDEX idx_discounts_voucher (voucher_id),
  INDEX idx_discounts_reservation (seat_reservation_id),
  INDEX idx_discounts_installment_active (installment_id, status, deleted_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS exemptions (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  student_id BIGINT UNSIGNED NOT NULL,
  installment_id BIGINT UNSIGNED NULL,
  voucher_id BIGINT UNSIGNED NULL,
  amount DECIMAL(14,2) NOT NULL,
  exemption_type ENUM('partial','full') NOT NULL,
  reason VARCHAR(255) NOT NULL,
  approved_by BIGINT UNSIGNED NULL,
  status ENUM('pending','approved','rejected') NOT NULL DEFAULT 'pending',
  created_by BIGINT UNSIGNED NULL,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at TIMESTAMP NULL DEFAULT NULL ON UPDATE CURRENT_TIMESTAMP,
  deleted_at TIMESTAMP NULL DEFAULT NULL,
  CONSTRAINT fk_exemptions_student FOREIGN KEY (student_id) REFERENCES students(id),
  CONSTRAINT fk_exemptions_installment FOREIGN KEY (installment_id) REFERENCES installments(id) ON DELETE SET NULL,
  CONSTRAINT fk_exemptions_voucher FOREIGN KEY (voucher_id) REFERENCES vouchers(id) ON DELETE SET NULL,
  CONSTRAINT fk_exemptions_approved_by FOREIGN KEY (approved_by) REFERENCES users(id) ON DELETE SET NULL,
  CONSTRAINT fk_exemptions_user FOREIGN KEY (created_by) REFERENCES users(id) ON DELETE SET NULL,
  INDEX idx_exemptions_voucher (voucher_id),
  INDEX idx_exemptions_installment_active (installment_id, status, deleted_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS attachments (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  owner_type VARCHAR(80) NOT NULL,
  owner_id BIGINT UNSIGNED NOT NULL,
  original_name VARCHAR(255) NOT NULL,
  file_path VARCHAR(255) NOT NULL,
  mime_type VARCHAR(120) NULL,
  file_size BIGINT UNSIGNED NULL,
  uploaded_by BIGINT UNSIGNED NULL,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at TIMESTAMP NULL DEFAULT NULL ON UPDATE CURRENT_TIMESTAMP,
  deleted_at TIMESTAMP NULL DEFAULT NULL,
  CONSTRAINT fk_attachments_user FOREIGN KEY (uploaded_by) REFERENCES users(id) ON DELETE SET NULL,
  INDEX idx_attachments_owner (owner_type, owner_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS notifications (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  user_id BIGINT UNSIGNED NULL,
  title VARCHAR(180) NOT NULL,
  body TEXT NOT NULL,
  type ENUM('info','warning','danger','success') NOT NULL DEFAULT 'info',
  status ENUM('unread','read') NOT NULL DEFAULT 'unread',
  related_type VARCHAR(80) NULL,
  related_id BIGINT UNSIGNED NULL,
  read_at DATETIME NULL,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at TIMESTAMP NULL DEFAULT NULL ON UPDATE CURRENT_TIMESTAMP,
  deleted_at TIMESTAMP NULL DEFAULT NULL,
  CONSTRAINT fk_notifications_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE,
  INDEX idx_notifications_user_status (user_id, status)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS system_settings (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  setting_key VARCHAR(120) NOT NULL UNIQUE,
  setting_value TEXT NULL,
  setting_type ENUM('text','number','boolean','json','file','color') NOT NULL DEFAULT 'text',
  group_name VARCHAR(80) NOT NULL DEFAULT 'general',
  is_public TINYINT(1) NOT NULL DEFAULT 0,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at TIMESTAMP NULL DEFAULT NULL ON UPDATE CURRENT_TIMESTAMP,
  deleted_at TIMESTAMP NULL DEFAULT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS audit_logs (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  user_id BIGINT UNSIGNED NULL,
  action VARCHAR(100) NOT NULL,
  module VARCHAR(100) NULL,
  table_name VARCHAR(100) NOT NULL,
  record_id VARCHAR(80) NULL,
  old_values JSON NULL,
  new_values JSON NULL,
  ip_address VARCHAR(64) NULL,
  user_agent VARCHAR(255) NULL,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at TIMESTAMP NULL DEFAULT NULL ON UPDATE CURRENT_TIMESTAMP,
  deleted_at TIMESTAMP NULL DEFAULT NULL,
  CONSTRAINT fk_audit_logs_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE SET NULL,
  INDEX idx_audit_logs_table_record (table_name, record_id),
  INDEX idx_audit_logs_action (action),
  INDEX idx_audit_logs_created (created_at, id),
  INDEX idx_audit_logs_user_created (user_id, created_at),
  INDEX idx_audit_logs_module_created (module, created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS employees (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  employee_code VARCHAR(40) NOT NULL UNIQUE,
  biometric_code VARCHAR(80) NULL,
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
  INDEX idx_employees_name (full_name),
  UNIQUE KEY uq_employees_biometric_code (biometric_code)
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

CREATE TABLE IF NOT EXISTS attendance_buildings (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  name VARCHAR(160) NOT NULL,
  building_code VARCHAR(40) NOT NULL UNIQUE,
  status ENUM('active','inactive') NOT NULL DEFAULT 'active',
  created_by BIGINT UNSIGNED NULL,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at TIMESTAMP NULL DEFAULT NULL ON UPDATE CURRENT_TIMESTAMP,
  deleted_at TIMESTAMP NULL DEFAULT NULL,
  CONSTRAINT fk_attendance_buildings_creator FOREIGN KEY (created_by) REFERENCES users(id) ON DELETE SET NULL,
  INDEX idx_attendance_buildings_status (status, deleted_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS attendance_devices (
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
  INDEX idx_attendance_devices_building_group (building_id, employee_group, status)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS attendance_raw_events (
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
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS employee_attendance_days (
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
  INDEX idx_attendance_days_source_devices (first_in_device_id, last_out_device_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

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
  UNIQUE KEY uq_employee_work_schedule_day (employee_id, weekday),
  INDEX idx_employee_work_schedule_employee (employee_id, is_working)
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
  INDEX idx_hr_holidays_active_date (deleted_at, holiday_date)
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
  INDEX idx_employee_leaves_period (employee_id, status, date_from, date_to)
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
  UNIQUE KEY uq_payroll_attendance_employee (payroll_run_id, employee_id),
  INDEX idx_payroll_attendance_source (payroll_run_id, source)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
