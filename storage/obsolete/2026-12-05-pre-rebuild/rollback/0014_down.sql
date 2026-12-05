-- =====================================================================
-- Rollback for migration 0014 (two workspaces: MAIN and KMB).
--
-- Renames MAIN back to the 0013 name (code NATURGANIC, "Naturganic"),
-- removes the two permissions and the business profile columns. No
-- business record is changed, moved or deleted. Run 0015_down.sql first.
-- Afterwards restore the previous application files.
--
--   mysql -u root -p naturganic_pos < database/rollback/0015_down.sql
--   mysql -u root -p naturganic_pos < database/rollback/0014_down.sql
-- =====================================================================
SET NAMES utf8mb4 COLLATE utf8mb4_unicode_ci;

DROP PROCEDURE IF EXISTS ngc_0014_down_check;
DELIMITER $$
CREATE PROCEDURE ngc_0014_down_check()
BEGIN
    IF EXISTS (SELECT 1 FROM schema_migrations WHERE migration = '0015_retire_draft_workspace') THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Run database/rollback/0015_down.sql first.';
    END IF;
    IF EXISTS (SELECT 1 FROM businesses WHERE code = 'MAIN_UNUSED') THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'This database was converted from the earlier draft (0015): restore the backup taken before the update instead.';
    END IF;
END$$
DELIMITER ;
CALL ngc_0014_down_check();
DROP PROCEDURE IF EXISTS ngc_0014_down_check;

-- The original business gets its 0013 code and name back (same id, same records).
DROP TRIGGER IF EXISTS trg_businesses_bu;
SET @ngc_has_ngc := (SELECT COUNT(*) FROM businesses WHERE code = 'NATURGANIC');
UPDATE businesses SET code = 'NATURGANIC', name = 'Naturganic', sort_order = 2 WHERE code = 'MAIN' AND @ngc_has_ngc = 0;
DELIMITER $$
CREATE TRIGGER trg_businesses_bu BEFORE UPDATE ON businesses FOR EACH ROW
BEGIN
    IF NOT (NEW.id <=> OLD.id AND NEW.code <=> OLD.code) THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'A business''s id and code cannot be changed.';
    END IF;
END$$
DELIMITER ;

-- The two permissions.
DELETE rp FROM role_permissions rp JOIN permissions p ON p.id = rp.permission_id
 WHERE p.code IN ('reports.consolidated', 'business_settings.manage');
DELETE FROM permissions WHERE code IN ('reports.consolidated', 'business_settings.manage');

-- Profile columns.
SET @ngc_sql := IF((SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'businesses' AND COLUMN_NAME = 'logo') > 0,
    'ALTER TABLE businesses DROP COLUMN logo', 'DO 0');
PREPARE ngc_stmt FROM @ngc_sql; EXECUTE ngc_stmt; DEALLOCATE PREPARE ngc_stmt;
SET @ngc_sql := IF((SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'businesses' AND COLUMN_NAME = 'description') > 0,
    'ALTER TABLE businesses DROP COLUMN description', 'DO 0');
PREPARE ngc_stmt FROM @ngc_sql; EXECUTE ngc_stmt; DEALLOCATE PREPARE ngc_stmt;

DELETE FROM schema_migrations WHERE migration = '0014_main_business_and_access';
