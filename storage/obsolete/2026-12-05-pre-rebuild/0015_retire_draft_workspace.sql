-- =====================================================================
-- 0015  Convert a database from the earlier three-workspace draft
-- =====================================================================
-- Only does something on a database that ran the unreleased first draft of
-- 0014, which added a third, empty workspace (code MAIN) next to the original
-- business (code NATURGANIC). On every other database (a new installation, or
-- one coming from 0013 or earlier) the original business is already MAIN after
-- 0014 and this migration changes nothing.
--
-- On a draft database it:
--  1. refuses (error, nothing changed) if the draft's extra workspace holds any
--     record other than its empty "Cash on Hand" account, or any account starts
--     in it -- that data must be checked by a person first;
--  2. retires the extra workspace: deactivated, code MAIN_UNUSED. It is not
--     deleted, so the audit trail that mentions it stays intact;
--  3. renames the original business (all existing records) to MAIN;
--  4. removes user_businesses (the draft's multi-business staff access): every
--     account keeps the one business it starts in (users.business_id).
-- Then the same verification as 0014 runs before this migration is recorded.
--
-- Safe to run again. There is no automatic rollback for step 2-4 on a draft
-- database; restore the backup taken before the update instead.
-- =====================================================================

-- 1. Check first, before anything is changed.
DROP PROCEDURE IF EXISTS ngc_0015_check;

DELIMITER $$

CREATE PROCEDURE ngc_0015_check()
BEGIN
    DECLARE v_draft INT DEFAULT NULL;
    DECLARE v_bad INT DEFAULT 0;
    IF EXISTS (SELECT 1 FROM businesses WHERE code = 'NATURGANIC')
       AND EXISTS (SELECT 1 FROM businesses WHERE code = 'MAIN') THEN
        SET v_draft = (SELECT id FROM businesses WHERE code = 'MAIN');
        SET v_bad = (SELECT COUNT(*) FROM financial_accounts WHERE business_id = v_draft AND name <> 'Cash on Hand')
              + (SELECT COUNT(*) FROM product_categories WHERE business_id = v_draft)
              + (SELECT COUNT(*) FROM suppliers WHERE business_id = v_draft)
              + (SELECT COUNT(*) FROM products WHERE business_id = v_draft)
              + (SELECT COUNT(*) FROM distributors WHERE business_id = v_draft)
              + (SELECT COUNT(*) FROM expense_categories WHERE business_id = v_draft)
              + (SELECT COUNT(*) FROM purchases WHERE business_id = v_draft)
              + (SELECT COUNT(*) FROM purchase_items WHERE business_id = v_draft)
              + (SELECT COUNT(*) FROM sales_orders WHERE business_id = v_draft)
              + (SELECT COUNT(*) FROM sales_order_items WHERE business_id = v_draft)
              + (SELECT COUNT(*) FROM payments WHERE business_id = v_draft)
              + (SELECT COUNT(*) FROM inventory_movements WHERE business_id = v_draft)
              + (SELECT COUNT(*) FROM product_cost_history WHERE business_id = v_draft)
              + (SELECT COUNT(*) FROM distributor_inventory WHERE business_id = v_draft)
              + (SELECT COUNT(*) FROM distributor_inventory_movements WHERE business_id = v_draft)
              + (SELECT COUNT(*) FROM distributor_sales WHERE business_id = v_draft)
              + (SELECT COUNT(*) FROM distributor_sale_items WHERE business_id = v_draft)
              + (SELECT COUNT(*) FROM distributor_sale_payments WHERE business_id = v_draft)
              + (SELECT COUNT(*) FROM expenses WHERE business_id = v_draft)
              + (SELECT COUNT(*) FROM funds_transactions WHERE business_id = v_draft)
              + (SELECT COUNT(*) FROM supplier_payments WHERE business_id = v_draft)
              + (SELECT COUNT(*) FROM import_batches WHERE business_id = v_draft)
              + (SELECT COUNT(*) FROM import_rows WHERE business_id = v_draft)
              + (SELECT COUNT(*) FROM users WHERE business_id = v_draft);
        IF v_bad > 0 THEN
            SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = '0015: the draft''s extra MAIN workspace already has records or accounts. Nothing was changed. Restore the backup.';
        END IF;

    END IF;
END$$

DELIMITER ;

CALL ngc_0015_check();
DROP PROCEDURE IF EXISTS ngc_0015_check;

-- 2-3. Retire the draft workspace and rename the original business. 0013's
-- trigger refuses code changes; it is lifted only for these two updates.
DROP TRIGGER IF EXISTS trg_businesses_bu;
DROP PROCEDURE IF EXISTS ngc_0015_convert;

DELIMITER $$

CREATE PROCEDURE ngc_0015_convert()
BEGIN
    DECLARE v_draft INT DEFAULT NULL;
    IF EXISTS (SELECT 1 FROM businesses WHERE code = 'NATURGANIC')
       AND EXISTS (SELECT 1 FROM businesses WHERE code = 'MAIN') THEN
        SET v_draft = (SELECT id FROM businesses WHERE code = 'MAIN');
        UPDATE businesses SET code = 'MAIN_UNUSED', name = 'Unused (retired draft workspace)', is_active = 0, sort_order = 99,
                              description = 'Empty third workspace from an unreleased draft; kept only for the audit trail'
         WHERE id = v_draft;
        UPDATE businesses SET code = 'MAIN', name = 'Main', sort_order = 0,
                              description = 'Main business (Naturganic Corpo): every record from before the separation'
         WHERE code = 'NATURGANIC';
        UPDATE businesses SET sort_order = 1 WHERE code = 'KMB';
    END IF;
END$$

DELIMITER ;

CALL ngc_0015_convert();
DROP PROCEDURE IF EXISTS ngc_0015_convert;

DELIMITER $$

CREATE TRIGGER trg_businesses_bu BEFORE UPDATE ON businesses FOR EACH ROW
BEGIN
    IF NOT (NEW.id <=> OLD.id AND NEW.code <=> OLD.code) THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'A business''s id and code cannot be changed.';
    END IF;
END$$

DELIMITER ;

DROP TABLE IF EXISTS user_businesses;
UPDATE permissions SET description = 'Work in both businesses (MAIN and KMB) and switch between them' WHERE code = 'businesses.switch';
UPDATE permissions SET description = 'Compare MAIN and KMB side by side (consolidated report)' WHERE code = 'reports.consolidated';

-- 4. The draft's multi-business staff access, then the same checks as 0014.
DROP PROCEDURE IF EXISTS ngc_0015_verify;

DELIMITER $$

CREATE PROCEDURE ngc_0015_verify()
BEGIN
    IF (SELECT COUNT(*) FROM businesses WHERE code IN ('MAIN', 'KMB') AND is_active = 1) <> 2
       OR EXISTS (SELECT 1 FROM businesses WHERE code = 'NATURGANIC') THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = '0015 verification: MAIN and KMB must be the two active workspaces.';
    END IF;
    IF EXISTS (SELECT 1 FROM users u JOIN businesses b ON b.id = u.business_id WHERE b.is_active = 0) THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = '0015 verification: an account starts in an inactive business.';
    END IF;
    IF EXISTS (SELECT 1 FROM products p
                 LEFT JOIN (SELECT product_id, SUM(qty_change) q FROM inventory_movements GROUP BY product_id) m ON m.product_id = p.id
                WHERE p.stock_qty <> COALESCE(m.q, 0)) THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = '0015 verification: a product''s stock differs from its stock ledger. Run bin/integrity.php.';
    END IF;
END$$

DELIMITER ;

CALL ngc_0015_verify();
DROP PROCEDURE IF EXISTS ngc_0015_verify;
