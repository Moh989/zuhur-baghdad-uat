-- Performance indexes for the administrator-only operations log.
-- This migration is idempotent and does not alter or delete audit data.

SET @db_name := DATABASE();

SET @sql := IF(
    (
        SELECT COUNT(*)
        FROM information_schema.columns
        WHERE table_schema = @db_name
          AND table_name = 'audit_logs'
          AND column_name = 'module'
    ) = 0,
    'ALTER TABLE audit_logs ADD COLUMN module VARCHAR(100) NULL AFTER action',
    'SELECT 1'
);
PREPARE statement FROM @sql;
EXECUTE statement;
DEALLOCATE PREPARE statement;

SET @sql := IF(
    (
        SELECT COUNT(*)
        FROM information_schema.statistics
        WHERE table_schema = @db_name
          AND table_name = 'audit_logs'
          AND index_name = 'idx_audit_logs_created'
    ) = 0,
    'ALTER TABLE audit_logs ADD INDEX idx_audit_logs_created (created_at, id)',
    'SELECT 1'
);
PREPARE statement FROM @sql;
EXECUTE statement;
DEALLOCATE PREPARE statement;

SET @sql := IF(
    (
        SELECT COUNT(*)
        FROM information_schema.statistics
        WHERE table_schema = @db_name
          AND table_name = 'audit_logs'
          AND index_name = 'idx_audit_logs_user_created'
    ) = 0,
    'ALTER TABLE audit_logs ADD INDEX idx_audit_logs_user_created (user_id, created_at)',
    'SELECT 1'
);
PREPARE statement FROM @sql;
EXECUTE statement;
DEALLOCATE PREPARE statement;

SET @sql := IF(
    (
        SELECT COUNT(*)
        FROM information_schema.statistics
        WHERE table_schema = @db_name
          AND table_name = 'audit_logs'
          AND index_name = 'idx_audit_logs_module_created'
    ) = 0,
    'ALTER TABLE audit_logs ADD INDEX idx_audit_logs_module_created (module, created_at)',
    'SELECT 1'
);
PREPARE statement FROM @sql;
EXECUTE statement;
DEALLOCATE PREPARE statement;
