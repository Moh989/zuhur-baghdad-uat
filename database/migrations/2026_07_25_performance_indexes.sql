SET @db_name := DATABASE();

SET @sql := IF(
  (SELECT COUNT(*) FROM information_schema.statistics WHERE table_schema = @db_name AND table_name = 'students' AND index_name = 'idx_students_year_school_deleted') = 0,
  'ALTER TABLE students ADD INDEX idx_students_year_school_deleted (academic_year_id, school_id, deleted_at, id)',
  'SELECT 1'
);
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @sql := IF(
  (SELECT COUNT(*) FROM information_schema.statistics WHERE table_schema = @db_name AND table_name = 'installments' AND index_name = 'idx_installments_student_open_due') = 0,
  'ALTER TABLE installments ADD INDEX idx_installments_student_open_due (student_id, deleted_at, due_date, status)',
  'SELECT 1'
);
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @sql := IF(
  (SELECT COUNT(*) FROM information_schema.statistics WHERE table_schema = @db_name AND table_name = 'installments' AND index_name = 'idx_installments_year_due_open') = 0,
  'ALTER TABLE installments ADD INDEX idx_installments_year_due_open (academic_year_id, deleted_at, due_date, student_id)',
  'SELECT 1'
);
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @sql := IF(
  (SELECT COUNT(*) FROM information_schema.statistics WHERE table_schema = @db_name AND table_name = 'installments' AND index_name = 'idx_installments_due_open_student') = 0,
  'ALTER TABLE installments ADD INDEX idx_installments_due_open_student (deleted_at, due_date, student_id, status)',
  'SELECT 1'
);
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @sql := IF(
  (SELECT COUNT(*) FROM information_schema.statistics WHERE table_schema = @db_name AND table_name = 'payments' AND index_name = 'idx_payments_list_date') = 0,
  'ALTER TABLE payments ADD INDEX idx_payments_list_date (deleted_at, payment_date, id)',
  'SELECT 1'
);
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;
