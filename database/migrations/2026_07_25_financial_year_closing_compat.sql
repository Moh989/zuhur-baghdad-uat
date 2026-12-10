-- Compatibility upgrade for installations that already have an older
-- financial_year_closures table. This migration preserves all existing data.

SET @db_name := DATABASE();

DROP PROCEDURE IF EXISTS add_financial_closure_column_if_missing;
DELIMITER $$
CREATE PROCEDURE add_financial_closure_column_if_missing(
    IN column_name_value VARCHAR(64),
    IN column_definition_value TEXT
)
BEGIN
    IF (
        SELECT COUNT(*)
        FROM information_schema.columns
        WHERE table_schema = @db_name
          AND table_name = 'financial_year_closures'
          AND column_name = column_name_value
    ) = 0 THEN
        SET @alter_sql := CONCAT(
            'ALTER TABLE `financial_year_closures` ADD COLUMN `',
            column_name_value,
            '` ',
            column_definition_value
        );
        PREPARE alter_statement FROM @alter_sql;
        EXECUTE alter_statement;
        DEALLOCATE PREPARE alter_statement;
    END IF;
END$$
DELIMITER ;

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
    INDEX idx_financial_closure_next_year (next_academic_year_id),
    INDEX idx_financial_closure_voucher (closing_voucher_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CALL add_financial_closure_column_if_missing('academic_year_id', 'BIGINT UNSIGNED NULL');
CALL add_financial_closure_column_if_missing('next_academic_year_id', 'BIGINT UNSIGNED NULL');
CALL add_financial_closure_column_if_missing('closing_voucher_id', 'BIGINT UNSIGNED NULL');
CALL add_financial_closure_column_if_missing('result_account_id', 'BIGINT UNSIGNED NULL');
CALL add_financial_closure_column_if_missing('period_start', 'DATE NULL');
CALL add_financial_closure_column_if_missing('period_end', 'DATE NULL');
CALL add_financial_closure_column_if_missing('total_revenue', 'DECIMAL(14,2) NOT NULL DEFAULT 0');
CALL add_financial_closure_column_if_missing('total_expenses', 'DECIMAL(14,2) NOT NULL DEFAULT 0');
CALL add_financial_closure_column_if_missing('net_result', 'DECIMAL(14,2) NOT NULL DEFAULT 0');
CALL add_financial_closure_column_if_missing('archived_students_count', 'INT UNSIGNED NOT NULL DEFAULT 0');
CALL add_financial_closure_column_if_missing('opened_students_count', 'INT UNSIGNED NOT NULL DEFAULT 0');
CALL add_financial_closure_column_if_missing('outstanding_students_count', 'INT UNSIGNED NOT NULL DEFAULT 0');
CALL add_financial_closure_column_if_missing('outstanding_amount', 'DECIMAL(14,2) NOT NULL DEFAULT 0');
CALL add_financial_closure_column_if_missing('status', 'ENUM(''completed'',''reversed'') NOT NULL DEFAULT ''completed''');
CALL add_financial_closure_column_if_missing('notes', 'VARCHAR(500) NULL');
CALL add_financial_closure_column_if_missing('closed_by', 'BIGINT UNSIGNED NULL');
CALL add_financial_closure_column_if_missing('closed_at', 'DATETIME NULL');
CALL add_financial_closure_column_if_missing('created_at', 'TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP');
CALL add_financial_closure_column_if_missing('updated_at', 'TIMESTAMP NULL DEFAULT NULL ON UPDATE CURRENT_TIMESTAMP');
CALL add_financial_closure_column_if_missing('deleted_at', 'TIMESTAMP NULL DEFAULT NULL');

DROP PROCEDURE IF EXISTS add_financial_closure_column_if_missing;

SET @sql := IF(
    (SELECT COUNT(*) FROM information_schema.statistics
     WHERE table_schema = @db_name
       AND table_name = 'financial_year_closures'
       AND index_name = 'idx_financial_closure_next_year') = 0,
    'ALTER TABLE financial_year_closures ADD INDEX idx_financial_closure_next_year (next_academic_year_id)',
    'SELECT 1'
);
PREPARE statement FROM @sql;
EXECUTE statement;
DEALLOCATE PREPARE statement;

SET @sql := IF(
    (SELECT COUNT(*) FROM information_schema.statistics
     WHERE table_schema = @db_name
       AND table_name = 'financial_year_closures'
       AND index_name = 'idx_financial_closure_voucher') = 0,
    'ALTER TABLE financial_year_closures ADD INDEX idx_financial_closure_voucher (closing_voucher_id)',
    'SELECT 1'
);
PREPARE statement FROM @sql;
EXECUTE statement;
DEALLOCATE PREPARE statement;
