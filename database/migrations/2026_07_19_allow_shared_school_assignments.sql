-- السماح بتخصيص المدرسة نفسها لأكثر من مستخدم.
-- يبقى منع تكرار المدرسة للمستخدم نفسه فقط.

SET @has_school_index := (
  SELECT COUNT(*)
  FROM INFORMATION_SCHEMA.STATISTICS
  WHERE TABLE_SCHEMA = DATABASE()
    AND TABLE_NAME = 'user_school_assignments'
    AND INDEX_NAME = 'idx_user_school_assignments_school'
);
SET @add_school_index_sql := IF(
  @has_school_index = 0,
  'ALTER TABLE user_school_assignments ADD INDEX idx_user_school_assignments_school (school_id)',
  'SELECT 1'
);
PREPARE add_school_index_statement FROM @add_school_index_sql;
EXECUTE add_school_index_statement;
DEALLOCATE PREPARE add_school_index_statement;

SET @has_unique_school_index := (
  SELECT COUNT(*)
  FROM INFORMATION_SCHEMA.STATISTICS
  WHERE TABLE_SCHEMA = DATABASE()
    AND TABLE_NAME = 'user_school_assignments'
    AND INDEX_NAME = 'uq_user_school_assignments_school'
);
SET @drop_unique_school_sql := IF(
  @has_unique_school_index > 0,
  'ALTER TABLE user_school_assignments DROP INDEX uq_user_school_assignments_school',
  'SELECT 1'
);
PREPARE drop_unique_school_statement FROM @drop_unique_school_sql;
EXECUTE drop_unique_school_statement;
DEALLOCATE PREPARE drop_unique_school_statement;
