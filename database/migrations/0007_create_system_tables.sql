-- =====================================================================
-- 0007  Audit trail, settings, document numbering, Excel import log
-- =====================================================================

CREATE TABLE audit_logs (
    id              BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    user_id         INT UNSIGNED NULL COMMENT 'NULL = system or setup script',
    action          VARCHAR(60)  NOT NULL COMMENT 'e.g. product.updated, sale.voided, login.failed',
    entity_type     VARCHAR(60)  NULL COMMENT 'Table name of the affected record',
    entity_id       BIGINT UNSIGNED NULL,
    before_json     JSON         NULL COMMENT 'Changed fields before',
    after_json      JSON         NULL COMMENT 'Changed fields after',
    ip_address      VARCHAR(45)  NULL,
    user_agent      VARCHAR(255) NULL,
    created_at      DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    KEY idx_audit_logs_entity (entity_type, entity_id),
    KEY idx_audit_logs_user_date (user_id, created_at),
    KEY idx_audit_logs_action_date (action, created_at),
    KEY idx_audit_logs_date (created_at),
    CONSTRAINT fk_audit_logs_user FOREIGN KEY (user_id) REFERENCES users (id)
        ON DELETE RESTRICT ON UPDATE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
  COMMENT='Append-only record of who did what. Triggers block edits and deletes.';

CREATE TABLE system_settings (
    setting_key     VARCHAR(80)  NOT NULL,
    setting_value   TEXT         NULL,
    value_type      ENUM('string','int','decimal','bool','json') NOT NULL DEFAULT 'string',
    setting_group   VARCHAR(40)  NOT NULL COMMENT 'company | receipt | inventory | sales | security',
    description     VARCHAR(255) NOT NULL,
    updated_by      INT UNSIGNED NULL,
    updated_at      DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (setting_key),
    KEY idx_system_settings_group (setting_group),
    CONSTRAINT fk_system_settings_updated_by FOREIGN KEY (updated_by) REFERENCES users (id)
        ON DELETE RESTRICT ON UPDATE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
  COMMENT='Business settings editable by Admin (read-only for Owner).';

CREATE TABLE number_sequences (
    prefix          VARCHAR(10)  NOT NULL COMMENT 'SO, PO ...',
    seq_date        DATE         NOT NULL COMMENT 'Business date (Asia/Manila); numbering restarts daily',
    last_value      INT UNSIGNED NOT NULL DEFAULT 0,
    updated_at      DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (prefix, seq_date)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
  COMMENT='Gap-free document numbers. The row is locked while a number is taken.';

CREATE TABLE import_batches (
    id              INT UNSIGNED NOT NULL AUTO_INCREMENT,
    entity          VARCHAR(40)  NOT NULL COMMENT 'products | suppliers | distributors | ...',
    file_name       VARCHAR(190) NOT NULL COMMENT 'Original name, display only',
    stored_path     VARCHAR(255) NOT NULL COMMENT 'Relative to storage/private_uploads',
    file_hash       CHAR(64)     NOT NULL COMMENT 'SHA-256; warns when the same file is imported twice',
    status          ENUM('uploaded','previewed','imported','failed','cancelled') NOT NULL DEFAULT 'uploaded',
    total_rows      INT UNSIGNED NOT NULL DEFAULT 0,
    inserted_rows   INT UNSIGNED NOT NULL DEFAULT 0,
    updated_rows    INT UNSIGNED NOT NULL DEFAULT 0,
    skipped_rows    INT UNSIGNED NOT NULL DEFAULT 0,
    error_rows      INT UNSIGNED NOT NULL DEFAULT 0,
    created_by      INT UNSIGNED NOT NULL,
    created_at      DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    completed_at    DATETIME     NULL,
    PRIMARY KEY (id),
    KEY idx_import_batches_hash (file_hash),
    KEY idx_import_batches_entity_date (entity, created_at),
    CONSTRAINT fk_import_batches_created_by FOREIGN KEY (created_by) REFERENCES users (id)
        ON DELETE RESTRICT ON UPDATE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
  COMMENT='Each Excel import attempt (Phase 13).';

CREATE TABLE import_rows (
    id               BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    import_batch_id  INT UNSIGNED NOT NULL,
    row_no           INT UNSIGNED NOT NULL COMMENT 'Row number in the spreadsheet',
    raw_json         JSON         NOT NULL COMMENT 'Cell values as read',
    result           ENUM('pending','inserted','updated','skipped','error') NOT NULL DEFAULT 'pending',
    message          VARCHAR(500) NULL,
    entity_id        BIGINT UNSIGNED NULL COMMENT 'Record created or matched',
    created_at       DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_import_rows_batch_row (import_batch_id, row_no),
    KEY idx_import_rows_result (import_batch_id, result),
    CONSTRAINT fk_import_rows_batch FOREIGN KEY (import_batch_id) REFERENCES import_batches (id)
        ON DELETE RESTRICT ON UPDATE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
  COMMENT='Row-by-row outcome of an import, for preview and history.';

DELIMITER $$

CREATE TRIGGER trg_audit_logs_bu
BEFORE UPDATE ON audit_logs
FOR EACH ROW
BEGIN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Audit records cannot be changed.';
END$$

CREATE TRIGGER trg_audit_logs_bd
BEFORE DELETE ON audit_logs
FOR EACH ROW
BEGIN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Audit records cannot be deleted.';
END$$

DELIMITER ;
