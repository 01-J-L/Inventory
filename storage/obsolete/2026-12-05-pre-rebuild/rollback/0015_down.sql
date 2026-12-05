-- =====================================================================
-- Rollback for migration 0015 (conversion of the earlier draft).
--
-- On a database that did NOT come from the earlier three-workspace draft,
-- 0015 changed nothing, so this only removes its schema_migrations row.
-- On a converted draft database it refuses: restore the backup instead.
--
--   mysql -u root -p naturganic_pos < database/rollback/0015_down.sql
-- =====================================================================
DROP PROCEDURE IF EXISTS ngc_0015_down_check;
DELIMITER $$
CREATE PROCEDURE ngc_0015_down_check()
BEGIN
    IF EXISTS (SELECT 1 FROM businesses WHERE code = 'MAIN_UNUSED') THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'This database was converted from the earlier draft: restore the backup taken before the update instead.';
    END IF;
END$$
DELIMITER ;
CALL ngc_0015_down_check();
DROP PROCEDURE IF EXISTS ngc_0015_down_check;

DELETE FROM schema_migrations WHERE migration = '0015_retire_draft_workspace';
