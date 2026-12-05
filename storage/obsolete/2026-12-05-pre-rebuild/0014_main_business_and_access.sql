-- =====================================================================
-- 0014  Two workspaces: MAIN and KMB
-- =====================================================================
-- Builds on 0013 (businesses + business_id on every business-owned table):
--
--  * The original business -- every record that existed before the
--    separation -- becomes the MAIN workspace (code MAIN, name "Main").
--    Only its code and name change; its id, records and numbering stay
--    exactly as they are. KMB stays as it is (empty until used).
--  * businesses gets description and logo (business profile).
--  * Two permissions for Owner and Administrator: reports.consolidated
--    (MAIN and KMB side by side) and business_settings.manage (each
--    business's company details, receipt text and prefixes).
--  * Finance and Warehouse Staff keep working in the one business on their
--    account; only Owner and Administrator switch (businesses.switch, 0013).
--  * Verification: before this migration is recorded -- and therefore
--    before the application starts using it -- ngc_0014_verify() checks the
--    data (MAIN and KMB registered, every record in an existing business,
--    documents and their lines in the same business, stock equal to the
--    stock ledger). Any problem stops the migration with an error; the
--    application keeps showing "Database update required".
--
-- An earlier, unreleased draft of 0014 added a third workspace; databases
-- that ran that draft are converted by 0015.
--
-- MySQL/MariaDB commit each CREATE/ALTER immediately, so the steps cannot be
-- one transaction; instead every step checks first and the whole file is
-- safe to run again. Rollback: database/rollback/0014_down.sql.
-- =====================================================================

-- ---------------------------------------------------------------------
-- Business profile columns
-- ---------------------------------------------------------------------
SET @ngc_sql := IF((SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'businesses' AND COLUMN_NAME = 'description') = 0,
    'ALTER TABLE businesses ADD COLUMN description VARCHAR(255) NULL COMMENT ''Shown in the business profile'' AFTER name', 'DO 0');
PREPARE ngc_stmt FROM @ngc_sql;
EXECUTE ngc_stmt;
DEALLOCATE PREPARE ngc_stmt;

SET @ngc_sql := IF((SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'businesses' AND COLUMN_NAME = 'logo') = 0,
    'ALTER TABLE businesses ADD COLUMN logo VARCHAR(255) NULL COMMENT ''Image under public/assets/images; NULL = the system logo'' AFTER description', 'DO 0');
PREPARE ngc_stmt FROM @ngc_sql;
EXECUTE ngc_stmt;
DEALLOCATE PREPARE ngc_stmt;

-- ---------------------------------------------------------------------
-- The original business becomes MAIN
-- ---------------------------------------------------------------------
-- 0013's trigger refuses code changes; it is lifted for this one rename and
-- put back at once (the rename is skipped when MAIN already exists, e.g. on a
-- second run or on a database from the earlier draft -- see 0015).
DROP TRIGGER IF EXISTS trg_businesses_bu;

SET @ngc_has_main := (SELECT COUNT(*) FROM businesses WHERE code = 'MAIN');
UPDATE businesses SET code = 'MAIN', name = 'Main' WHERE code = 'NATURGANIC' AND @ngc_has_main = 0;

DELIMITER $$

CREATE TRIGGER trg_businesses_bu BEFORE UPDATE ON businesses FOR EACH ROW
BEGIN
    IF NOT (NEW.id <=> OLD.id AND NEW.code <=> OLD.code) THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'A business''s id and code cannot be changed.';
    END IF;
END$$

DELIMITER ;

UPDATE businesses SET sort_order = 0 WHERE code = 'MAIN' AND sort_order <> 0;
UPDATE businesses SET sort_order = 1 WHERE code = 'KMB' AND sort_order <> 1;
UPDATE businesses SET description = 'Main business (Naturganic Corpo): every record from before the separation' WHERE code = 'MAIN' AND description IS NULL;
UPDATE businesses SET description = 'KMB business' WHERE code = 'KMB' AND description IS NULL;

-- Each business's own settings. MAIN keeps the shared values; KMB starts with its
-- own name, its prefix in SKUs, and blank address, TIN and receipt header.
INSERT INTO business_settings (business_id, setting_key, setting_value)
SELECT b.id, s.setting_key,
       CASE WHEN b.code = 'MAIN' THEN s.setting_value
            WHEN s.setting_key = 'company.name' THEN b.name
            WHEN s.setting_key = 'inventory.sku_prefix' THEN CONCAT(COALESCE(b.number_prefix, b.code), '-')
            WHEN s.setting_key IN ('company.address', 'company.email', 'company.phone', 'company.tin', 'receipt.header') THEN ''
            WHEN s.setting_key = 'receipt.vat_registered' THEN '0'
            WHEN s.setting_key = 'receipt.type' THEN 'acknowledgement'
            ELSE s.setting_value END
  FROM businesses b
  JOIN system_settings s
    ON s.setting_key IN ('company.name','company.address','company.email','company.phone','company.tin',
                         'receipt.header','receipt.footer','receipt.type','receipt.vat_registered',
                         'inventory.sku_prefix','inventory.default_reorder_level','sales.order_prefix','sales.purchase_prefix')
 WHERE NOT EXISTS (SELECT 1 FROM business_settings x WHERE x.business_id = b.id AND x.setting_key = s.setting_key);

-- ---------------------------------------------------------------------
-- Permissions for Owner and Administrator (also in config/permissions.php)
-- ---------------------------------------------------------------------
INSERT INTO permissions (code, module, description)
SELECT 'reports.consolidated', 'Business Access', 'Compare MAIN and KMB side by side (consolidated report)' FROM DUAL
 WHERE NOT EXISTS (SELECT 1 FROM permissions WHERE code = 'reports.consolidated');
INSERT INTO permissions (code, module, description)
SELECT 'business_settings.manage', 'Business Access', 'Change a business''s company details, receipt text and document prefixes' FROM DUAL
 WHERE NOT EXISTS (SELECT 1 FROM permissions WHERE code = 'business_settings.manage');
UPDATE permissions SET description = 'Work in both businesses (MAIN and KMB) and switch between them' WHERE code = 'businesses.switch';
INSERT INTO role_permissions (role_id, permission_id)
SELECT r.id, p.id FROM roles r JOIN permissions p ON p.code IN ('reports.consolidated', 'business_settings.manage')
 WHERE r.code IN ('admin', 'owner')
   AND NOT EXISTS (SELECT 1 FROM role_permissions x WHERE x.role_id = r.id AND x.permission_id = p.id);

-- ---------------------------------------------------------------------
-- Verify the migrated data before this migration is recorded
-- ---------------------------------------------------------------------
DROP PROCEDURE IF EXISTS ngc_0014_verify;

DELIMITER $$

CREATE PROCEDURE ngc_0014_verify()
BEGIN
    DECLARE v_bad INT DEFAULT 0;

    IF (SELECT COUNT(*) FROM businesses WHERE code IN ('MAIN', 'KMB')) <> 2 THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = '0014 verification: MAIN and KMB must both be registered.';
    END IF;

    -- Every record belongs to a registered business.
    SET v_bad = (SELECT COUNT(*) FROM products x LEFT JOIN businesses b ON b.id = x.business_id WHERE b.id IS NULL)
              + (SELECT COUNT(*) FROM sales_orders x LEFT JOIN businesses b ON b.id = x.business_id WHERE b.id IS NULL)
              + (SELECT COUNT(*) FROM purchases x LEFT JOIN businesses b ON b.id = x.business_id WHERE b.id IS NULL)
              + (SELECT COUNT(*) FROM funds_transactions x LEFT JOIN businesses b ON b.id = x.business_id WHERE b.id IS NULL)
              + (SELECT COUNT(*) FROM expenses x LEFT JOIN businesses b ON b.id = x.business_id WHERE b.id IS NULL)
              + (SELECT COUNT(*) FROM distributors x LEFT JOIN businesses b ON b.id = x.business_id WHERE b.id IS NULL)
              + (SELECT COUNT(*) FROM inventory_movements x LEFT JOIN businesses b ON b.id = x.business_id WHERE b.id IS NULL);
    IF v_bad > 0 THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = '0014 verification: some records do not belong to a registered business.';
    END IF;

    -- Documents and their lines, payments, stock and money movements in the same business.
    SET v_bad = (SELECT COUNT(*) FROM sales_order_items i JOIN sales_orders o ON o.id = i.sales_order_id WHERE o.business_id <> i.business_id)
              + (SELECT COUNT(*) FROM sales_order_items i JOIN products p ON p.id = i.product_id WHERE p.business_id <> i.business_id)
              + (SELECT COUNT(*) FROM purchase_items i JOIN purchases o ON o.id = i.purchase_id WHERE o.business_id <> i.business_id)
              + (SELECT COUNT(*) FROM payments p JOIN sales_orders o ON o.id = p.sales_order_id WHERE o.business_id <> p.business_id)
              + (SELECT COUNT(*) FROM inventory_movements m JOIN products p ON p.id = m.product_id WHERE p.business_id <> m.business_id)
              + (SELECT COUNT(*) FROM funds_transactions f JOIN financial_accounts a ON a.id = f.financial_account_id WHERE a.business_id <> f.business_id)
              + (SELECT COUNT(*) FROM expenses e JOIN financial_accounts a ON a.id = e.financial_account_id WHERE a.business_id <> e.business_id)
              + (SELECT COUNT(*) FROM distributor_inventory_movements m JOIN distributors d ON d.id = m.distributor_id WHERE d.business_id <> m.business_id)
              + (SELECT COUNT(*) FROM product_cost_history h JOIN products p ON p.id = h.product_id WHERE p.business_id <> h.business_id);
    IF v_bad > 0 THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = '0014 verification: some lines, payments or movements are in a different business from their document.';
    END IF;

    -- Stock balances preserved: each product's stock is exactly its own ledger.
    SET v_bad = (SELECT COUNT(*) FROM products p
                   LEFT JOIN (SELECT product_id, SUM(qty_change) q FROM inventory_movements GROUP BY product_id) m ON m.product_id = p.id
                  WHERE p.stock_qty <> COALESCE(m.q, 0));
    IF v_bad > 0 THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = '0014 verification: a product''s stock differs from its stock ledger. Run bin/integrity.php.';
    END IF;

END$$

DELIMITER ;

CALL ngc_0014_verify();
DROP PROCEDURE IF EXISTS ngc_0014_verify;
