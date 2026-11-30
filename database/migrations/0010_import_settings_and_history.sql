-- =====================================================================
-- 0010  Excel import: mapping, confirmation and permanent history (Phase 13)
-- =====================================================================
-- import_batches keeps the sheet, header row, column mapping and options
-- chosen before the preview, and who confirmed the import. Import history
-- is permanent: batches are never deleted and the row-by-row results are
-- append-only (written once, at confirmation).
-- =====================================================================

ALTER TABLE import_batches
    ADD COLUMN settings_json JSON NULL COMMENT 'Sheet, header row, column mapping and options' AFTER file_hash,
    ADD COLUMN completed_by INT UNSIGNED NULL AFTER completed_at,
    ADD CONSTRAINT fk_import_batches_completed_by FOREIGN KEY (completed_by) REFERENCES users (id)
        ON DELETE RESTRICT ON UPDATE RESTRICT;

DELIMITER $$

CREATE TRIGGER trg_import_batches_bd BEFORE DELETE ON import_batches FOR EACH ROW
BEGIN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Import history cannot be deleted.';
END$$

CREATE TRIGGER trg_import_rows_bu BEFORE UPDATE ON import_rows FOR EACH ROW
BEGIN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Import results cannot be changed.';
END$$

CREATE TRIGGER trg_import_rows_bd BEFORE DELETE ON import_rows FOR EACH ROW
BEGIN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Import results cannot be deleted.';
END$$

DELIMITER ;
