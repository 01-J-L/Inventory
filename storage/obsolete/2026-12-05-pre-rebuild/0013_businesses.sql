-- =====================================================================
-- 0013  Two businesses in one system: KMB and Naturganic
-- =====================================================================
-- Every operational and financial record now belongs to exactly one
-- business. One shared database, no duplicated tables:
--
--  * businesses            KMB and Naturganic (Naturganic keeps id 1).
--  * business_settings     per-business company/receipt/numbering values
--                          (company name, address, TIN, receipt text,
--                          SKU/order prefixes). Other settings stay global.
--  * users.business_id     the business a user is assigned to. Warehouse
--                          Staff and Finance only ever see that business;
--                          Admin and Owner can switch (permission
--                          businesses.switch) and start in it.
--  * business_id on all 23 business-owned tables. Every existing row is
--    assigned to Naturganic (id 1) by the column default while the column
--    is added -- no row is updated, deleted, copied or renumbered, so ids,
--    receipts, balances, cost history and audit entries are unchanged.
--    The default is then removed: a new row that does not say which
--    business it belongs to is rejected instead of silently landing in
--    Naturganic.
--  * Composite foreign keys (business_id, x_id) -> parent (business_id, id):
--    a KMB sale line cannot point at a Naturganic product, a KMB expense
--    cannot be paid from a Naturganic account, and so on, whatever the
--    application does.
--  * Names, SKUs, barcodes and document numbers are unique per business
--    (both businesses may have "Product A" with their own prices).
--  * A record cannot be moved to the other business (triggers).
--  * audit_logs.business_id: the business an action happened in; NULL for
--    system-wide actions (sign-ins, users, global settings). Entries made
--    before this update are labelled Naturganic, the only business then.
--
-- Safe to run again (every step checks first). Rollback:
-- database/rollback/0013_down.sql (only while KMB has no records).
-- =====================================================================

CREATE TABLE IF NOT EXISTS businesses (
    id             INT UNSIGNED     NOT NULL,
    code           VARCHAR(20)      NOT NULL COMMENT 'Stable identifier used by the application (NATURGANIC, KMB)',
    name           VARCHAR(100)     NOT NULL,
    number_prefix  VARCHAR(10)      NULL COMMENT 'Put in front of sale/purchase/distributor-sale numbers; NULL keeps the original numbering',
    theme          VARCHAR(20)      NOT NULL DEFAULT 'green' COMMENT 'Switcher button colour',
    is_active      TINYINT(1)       NOT NULL DEFAULT 1,
    sort_order     SMALLINT UNSIGNED NOT NULL DEFAULT 0,
    created_at     DATETIME         NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at     DATETIME         NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_businesses_code (code),
    UNIQUE KEY uq_businesses_name (name),
    CONSTRAINT chk_businesses_code CHECK (code REGEXP '^[A-Z0-9_]+$'),
    CONSTRAINT chk_businesses_prefix CHECK (number_prefix IS NULL OR number_prefix REGEXP '^[A-Z0-9]{1,10}$')
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Naturganic keeps id 1 so every existing record belongs to it; its numbering is unchanged.
INSERT INTO businesses (id, code, name, number_prefix, theme, is_active, sort_order)
SELECT 1, 'NATURGANIC', 'Naturganic', NULL, 'green', 1, 2 FROM DUAL
 WHERE NOT EXISTS (SELECT 1 FROM businesses WHERE id = 1 OR code = 'NATURGANIC');
INSERT INTO businesses (id, code, name, number_prefix, theme, is_active, sort_order)
SELECT 2, 'KMB', 'KMB', 'KMB', 'blue', 1, 1 FROM DUAL
 WHERE NOT EXISTS (SELECT 1 FROM businesses WHERE id = 2 OR code = 'KMB');

CREATE TABLE IF NOT EXISTS business_settings (
    business_id    INT UNSIGNED  NOT NULL,
    setting_key    VARCHAR(100)  NOT NULL,
    setting_value  TEXT          NULL,
    updated_by     INT UNSIGNED  NULL,
    updated_at     DATETIME      NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (business_id, setting_key),
    CONSTRAINT fk_business_settings_business FOREIGN KEY (business_id) REFERENCES businesses (id) ON DELETE RESTRICT,
    CONSTRAINT fk_business_settings_updated_by FOREIGN KEY (updated_by) REFERENCES users (id) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Naturganic keeps its current values; KMB starts with its own name and SKU prefix.
INSERT INTO business_settings (business_id, setting_key, setting_value)
SELECT 1, s.setting_key, s.setting_value
  FROM system_settings s
 WHERE s.setting_key IN ('company.name','company.address','company.email','company.phone','company.tin',
                         'receipt.header','receipt.footer','receipt.type','receipt.vat_registered',
                         'inventory.sku_prefix','inventory.default_reorder_level','sales.order_prefix','sales.purchase_prefix')
   AND NOT EXISTS (SELECT 1 FROM business_settings b WHERE b.business_id = 1 AND b.setting_key = s.setting_key);

INSERT INTO business_settings (business_id, setting_key, setting_value)
SELECT 2, s.setting_key,
       CASE s.setting_key
            WHEN 'company.name' THEN 'KMB'
            WHEN 'inventory.sku_prefix' THEN 'KMB-'
            WHEN 'company.address' THEN ''
            WHEN 'company.email' THEN ''
            WHEN 'company.phone' THEN ''
            WHEN 'company.tin' THEN ''
            WHEN 'receipt.header' THEN ''
            WHEN 'receipt.vat_registered' THEN '0'
            WHEN 'receipt.type' THEN 'acknowledgement'
            ELSE s.setting_value END
  FROM system_settings s
 WHERE s.setting_key IN ('company.name','company.address','company.email','company.phone','company.tin',
                         'receipt.header','receipt.footer','receipt.type','receipt.vat_registered',
                         'inventory.sku_prefix','inventory.default_reorder_level','sales.order_prefix','sales.purchase_prefix')
   AND NOT EXISTS (SELECT 1 FROM business_settings b WHERE b.business_id = 2 AND b.setting_key = s.setting_key);

-- ---------------------------------------------------------------------
-- Users: the business each account is assigned to (existing users: Naturganic)
-- ---------------------------------------------------------------------
SET @ngc_sql := IF((SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'users' AND COLUMN_NAME = 'business_id') = 0, 'ALTER TABLE users ADD COLUMN business_id INT UNSIGNED NOT NULL DEFAULT 1 COMMENT ''Assigned business. Staff without businesses.switch only ever see this business'' AFTER role_id', 'DO 0');
PREPARE ngc_stmt FROM @ngc_sql;
EXECUTE ngc_stmt;
DEALLOCATE PREPARE ngc_stmt;

ALTER TABLE users ALTER COLUMN business_id DROP DEFAULT;

SET @ngc_sql := IF((SELECT COUNT(*) FROM information_schema.TABLE_CONSTRAINTS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'users' AND CONSTRAINT_NAME = 'fk_users_business' AND CONSTRAINT_TYPE = 'FOREIGN KEY') = 0, 'ALTER TABLE users ADD CONSTRAINT fk_users_business FOREIGN KEY (business_id) REFERENCES businesses (id) ON DELETE RESTRICT', 'DO 0');
PREPARE ngc_stmt FROM @ngc_sql;
EXECUTE ngc_stmt;
DEALLOCATE PREPARE ngc_stmt;

-- ---------------------------------------------------------------------
-- Permission to switch businesses: Admin and Owner (config/permissions.php).
-- Added here so that applying the update is enough; on a new install the roles
-- do not exist yet and the permission seeder grants it.
-- ---------------------------------------------------------------------
INSERT INTO permissions (code, module, description)
SELECT 'businesses.switch', 'Business Access', 'Switch between KMB and Naturganic and work in either business' FROM DUAL
 WHERE NOT EXISTS (SELECT 1 FROM permissions WHERE code = 'businesses.switch');

INSERT INTO role_permissions (role_id, permission_id)
SELECT r.id, p.id FROM roles r JOIN permissions p ON p.code = 'businesses.switch'
 WHERE r.code IN ('admin', 'owner')
   AND NOT EXISTS (SELECT 1 FROM role_permissions x WHERE x.role_id = r.id AND x.permission_id = p.id);

-- ---------------------------------------------------------------------
-- Audit log: which business an action happened in (NULL = system-wide)
-- Existing entries were all made while Naturganic was the only business.
-- ---------------------------------------------------------------------
SET @ngc_sql := IF((SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'audit_logs' AND COLUMN_NAME = 'business_id') = 0, 'ALTER TABLE audit_logs ADD COLUMN business_id INT UNSIGNED NULL DEFAULT 1 COMMENT ''Business the action happened in; NULL = system-wide (sign-in, users, global settings)'' AFTER user_id', 'DO 0');
PREPARE ngc_stmt FROM @ngc_sql;
EXECUTE ngc_stmt;
DEALLOCATE PREPARE ngc_stmt;

-- SET DEFAULT NULL, not DROP DEFAULT: on MySQL 8 a nullable column without a default refuses rows that omit it.
ALTER TABLE audit_logs ALTER COLUMN business_id SET DEFAULT NULL;

SET @ngc_sql := IF((SELECT COUNT(*) FROM information_schema.TABLE_CONSTRAINTS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'audit_logs' AND CONSTRAINT_NAME = 'fk_audit_logs_business' AND CONSTRAINT_TYPE = 'FOREIGN KEY') = 0, 'ALTER TABLE audit_logs ADD CONSTRAINT fk_audit_logs_business FOREIGN KEY (business_id) REFERENCES businesses (id) ON DELETE RESTRICT', 'DO 0');
PREPARE ngc_stmt FROM @ngc_sql;
EXECUTE ngc_stmt;
DEALLOCATE PREPARE ngc_stmt;

SET @ngc_sql := IF((SELECT COUNT(*) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'audit_logs' AND INDEX_NAME = 'idx_audit_logs_business_created') = 0, 'ALTER TABLE audit_logs ADD INDEX idx_audit_logs_business_created (business_id, created_at)', 'DO 0');
PREPARE ngc_stmt FROM @ngc_sql;
EXECUTE ngc_stmt;
DEALLOCATE PREPARE ngc_stmt;

-- ---------------------------------------------------------------------
-- business_id on every business-owned table (existing rows: Naturganic)
-- ---------------------------------------------------------------------
-- product_categories
SET @ngc_sql := IF((SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'product_categories' AND COLUMN_NAME = 'business_id') = 0, 'ALTER TABLE product_categories ADD COLUMN business_id INT UNSIGNED NOT NULL DEFAULT 1 COMMENT ''Owning business (businesses.id)'' AFTER id', 'DO 0');
PREPARE ngc_stmt FROM @ngc_sql;
EXECUTE ngc_stmt;
DEALLOCATE PREPARE ngc_stmt;

ALTER TABLE product_categories ALTER COLUMN business_id DROP DEFAULT;

SET @ngc_sql := IF((SELECT COUNT(*) FROM information_schema.TABLE_CONSTRAINTS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'product_categories' AND CONSTRAINT_NAME = 'fk_pcat_business' AND CONSTRAINT_TYPE = 'FOREIGN KEY') = 0, 'ALTER TABLE product_categories ADD CONSTRAINT fk_pcat_business FOREIGN KEY (business_id) REFERENCES businesses (id) ON DELETE RESTRICT', 'DO 0');
PREPARE ngc_stmt FROM @ngc_sql;
EXECUTE ngc_stmt;
DEALLOCATE PREPARE ngc_stmt;

SET @ngc_sql := IF((SELECT COUNT(*) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'product_categories' AND INDEX_NAME = 'uq_pcat_business_row') = 0, 'ALTER TABLE product_categories ADD UNIQUE KEY uq_pcat_business_row (business_id, id)', 'DO 0');
PREPARE ngc_stmt FROM @ngc_sql;
EXECUTE ngc_stmt;
DEALLOCATE PREPARE ngc_stmt;

SET @ngc_sql := IF((SELECT COUNT(*) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'product_categories' AND INDEX_NAME = 'uq_product_categories_business_name') = 0, 'ALTER TABLE product_categories ADD UNIQUE KEY uq_product_categories_business_name (business_id, name)', 'DO 0');
PREPARE ngc_stmt FROM @ngc_sql;
EXECUTE ngc_stmt;
DEALLOCATE PREPARE ngc_stmt;

SET @ngc_sql := IF((SELECT COUNT(*) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'product_categories' AND INDEX_NAME = 'uq_product_categories_name') > 0, 'ALTER TABLE product_categories DROP INDEX uq_product_categories_name', 'DO 0');
PREPARE ngc_stmt FROM @ngc_sql;
EXECUTE ngc_stmt;
DEALLOCATE PREPARE ngc_stmt;

-- suppliers
SET @ngc_sql := IF((SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'suppliers' AND COLUMN_NAME = 'business_id') = 0, 'ALTER TABLE suppliers ADD COLUMN business_id INT UNSIGNED NOT NULL DEFAULT 1 COMMENT ''Owning business (businesses.id)'' AFTER id', 'DO 0');
PREPARE ngc_stmt FROM @ngc_sql;
EXECUTE ngc_stmt;
DEALLOCATE PREPARE ngc_stmt;

ALTER TABLE suppliers ALTER COLUMN business_id DROP DEFAULT;

SET @ngc_sql := IF((SELECT COUNT(*) FROM information_schema.TABLE_CONSTRAINTS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'suppliers' AND CONSTRAINT_NAME = 'fk_sup_business' AND CONSTRAINT_TYPE = 'FOREIGN KEY') = 0, 'ALTER TABLE suppliers ADD CONSTRAINT fk_sup_business FOREIGN KEY (business_id) REFERENCES businesses (id) ON DELETE RESTRICT', 'DO 0');
PREPARE ngc_stmt FROM @ngc_sql;
EXECUTE ngc_stmt;
DEALLOCATE PREPARE ngc_stmt;

SET @ngc_sql := IF((SELECT COUNT(*) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'suppliers' AND INDEX_NAME = 'uq_sup_business_row') = 0, 'ALTER TABLE suppliers ADD UNIQUE KEY uq_sup_business_row (business_id, id)', 'DO 0');
PREPARE ngc_stmt FROM @ngc_sql;
EXECUTE ngc_stmt;
DEALLOCATE PREPARE ngc_stmt;

SET @ngc_sql := IF((SELECT COUNT(*) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'suppliers' AND INDEX_NAME = 'uq_suppliers_business_name') = 0, 'ALTER TABLE suppliers ADD UNIQUE KEY uq_suppliers_business_name (business_id, name)', 'DO 0');
PREPARE ngc_stmt FROM @ngc_sql;
EXECUTE ngc_stmt;
DEALLOCATE PREPARE ngc_stmt;

SET @ngc_sql := IF((SELECT COUNT(*) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'suppliers' AND INDEX_NAME = 'uq_suppliers_name') > 0, 'ALTER TABLE suppliers DROP INDEX uq_suppliers_name', 'DO 0');
PREPARE ngc_stmt FROM @ngc_sql;
EXECUTE ngc_stmt;
DEALLOCATE PREPARE ngc_stmt;

-- products
SET @ngc_sql := IF((SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'products' AND COLUMN_NAME = 'business_id') = 0, 'ALTER TABLE products ADD COLUMN business_id INT UNSIGNED NOT NULL DEFAULT 1 COMMENT ''Owning business (businesses.id)'' AFTER id', 'DO 0');
PREPARE ngc_stmt FROM @ngc_sql;
EXECUTE ngc_stmt;
DEALLOCATE PREPARE ngc_stmt;

ALTER TABLE products ALTER COLUMN business_id DROP DEFAULT;

SET @ngc_sql := IF((SELECT COUNT(*) FROM information_schema.TABLE_CONSTRAINTS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'products' AND CONSTRAINT_NAME = 'fk_prod_business' AND CONSTRAINT_TYPE = 'FOREIGN KEY') = 0, 'ALTER TABLE products ADD CONSTRAINT fk_prod_business FOREIGN KEY (business_id) REFERENCES businesses (id) ON DELETE RESTRICT', 'DO 0');
PREPARE ngc_stmt FROM @ngc_sql;
EXECUTE ngc_stmt;
DEALLOCATE PREPARE ngc_stmt;

SET @ngc_sql := IF((SELECT COUNT(*) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'products' AND INDEX_NAME = 'uq_prod_business_row') = 0, 'ALTER TABLE products ADD UNIQUE KEY uq_prod_business_row (business_id, id)', 'DO 0');
PREPARE ngc_stmt FROM @ngc_sql;
EXECUTE ngc_stmt;
DEALLOCATE PREPARE ngc_stmt;

SET @ngc_sql := IF((SELECT COUNT(*) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'products' AND INDEX_NAME = 'uq_products_business_name') = 0, 'ALTER TABLE products ADD UNIQUE KEY uq_products_business_name (business_id, name)', 'DO 0');
PREPARE ngc_stmt FROM @ngc_sql;
EXECUTE ngc_stmt;
DEALLOCATE PREPARE ngc_stmt;

SET @ngc_sql := IF((SELECT COUNT(*) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'products' AND INDEX_NAME = 'uq_products_name') > 0, 'ALTER TABLE products DROP INDEX uq_products_name', 'DO 0');
PREPARE ngc_stmt FROM @ngc_sql;
EXECUTE ngc_stmt;
DEALLOCATE PREPARE ngc_stmt;

SET @ngc_sql := IF((SELECT COUNT(*) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'products' AND INDEX_NAME = 'uq_products_business_sku') = 0, 'ALTER TABLE products ADD UNIQUE KEY uq_products_business_sku (business_id, sku)', 'DO 0');
PREPARE ngc_stmt FROM @ngc_sql;
EXECUTE ngc_stmt;
DEALLOCATE PREPARE ngc_stmt;

SET @ngc_sql := IF((SELECT COUNT(*) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'products' AND INDEX_NAME = 'uq_products_sku') > 0, 'ALTER TABLE products DROP INDEX uq_products_sku', 'DO 0');
PREPARE ngc_stmt FROM @ngc_sql;
EXECUTE ngc_stmt;
DEALLOCATE PREPARE ngc_stmt;

SET @ngc_sql := IF((SELECT COUNT(*) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'products' AND INDEX_NAME = 'uq_products_business_barcode') = 0, 'ALTER TABLE products ADD UNIQUE KEY uq_products_business_barcode (business_id, barcode)', 'DO 0');
PREPARE ngc_stmt FROM @ngc_sql;
EXECUTE ngc_stmt;
DEALLOCATE PREPARE ngc_stmt;

SET @ngc_sql := IF((SELECT COUNT(*) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'products' AND INDEX_NAME = 'uq_products_barcode') > 0, 'ALTER TABLE products DROP INDEX uq_products_barcode', 'DO 0');
PREPARE ngc_stmt FROM @ngc_sql;
EXECUTE ngc_stmt;
DEALLOCATE PREPARE ngc_stmt;

-- distributors
SET @ngc_sql := IF((SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'distributors' AND COLUMN_NAME = 'business_id') = 0, 'ALTER TABLE distributors ADD COLUMN business_id INT UNSIGNED NOT NULL DEFAULT 1 COMMENT ''Owning business (businesses.id)'' AFTER id', 'DO 0');
PREPARE ngc_stmt FROM @ngc_sql;
EXECUTE ngc_stmt;
DEALLOCATE PREPARE ngc_stmt;

ALTER TABLE distributors ALTER COLUMN business_id DROP DEFAULT;

SET @ngc_sql := IF((SELECT COUNT(*) FROM information_schema.TABLE_CONSTRAINTS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'distributors' AND CONSTRAINT_NAME = 'fk_dist_business' AND CONSTRAINT_TYPE = 'FOREIGN KEY') = 0, 'ALTER TABLE distributors ADD CONSTRAINT fk_dist_business FOREIGN KEY (business_id) REFERENCES businesses (id) ON DELETE RESTRICT', 'DO 0');
PREPARE ngc_stmt FROM @ngc_sql;
EXECUTE ngc_stmt;
DEALLOCATE PREPARE ngc_stmt;

SET @ngc_sql := IF((SELECT COUNT(*) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'distributors' AND INDEX_NAME = 'uq_dist_business_row') = 0, 'ALTER TABLE distributors ADD UNIQUE KEY uq_dist_business_row (business_id, id)', 'DO 0');
PREPARE ngc_stmt FROM @ngc_sql;
EXECUTE ngc_stmt;
DEALLOCATE PREPARE ngc_stmt;

SET @ngc_sql := IF((SELECT COUNT(*) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'distributors' AND INDEX_NAME = 'uq_distributors_business_name') = 0, 'ALTER TABLE distributors ADD UNIQUE KEY uq_distributors_business_name (business_id, name)', 'DO 0');
PREPARE ngc_stmt FROM @ngc_sql;
EXECUTE ngc_stmt;
DEALLOCATE PREPARE ngc_stmt;

SET @ngc_sql := IF((SELECT COUNT(*) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'distributors' AND INDEX_NAME = 'uq_distributors_name') > 0, 'ALTER TABLE distributors DROP INDEX uq_distributors_name', 'DO 0');
PREPARE ngc_stmt FROM @ngc_sql;
EXECUTE ngc_stmt;
DEALLOCATE PREPARE ngc_stmt;

-- financial_accounts
SET @ngc_sql := IF((SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'financial_accounts' AND COLUMN_NAME = 'business_id') = 0, 'ALTER TABLE financial_accounts ADD COLUMN business_id INT UNSIGNED NOT NULL DEFAULT 1 COMMENT ''Owning business (businesses.id)'' AFTER id', 'DO 0');
PREPARE ngc_stmt FROM @ngc_sql;
EXECUTE ngc_stmt;
DEALLOCATE PREPARE ngc_stmt;

ALTER TABLE financial_accounts ALTER COLUMN business_id DROP DEFAULT;

SET @ngc_sql := IF((SELECT COUNT(*) FROM information_schema.TABLE_CONSTRAINTS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'financial_accounts' AND CONSTRAINT_NAME = 'fk_facc_business' AND CONSTRAINT_TYPE = 'FOREIGN KEY') = 0, 'ALTER TABLE financial_accounts ADD CONSTRAINT fk_facc_business FOREIGN KEY (business_id) REFERENCES businesses (id) ON DELETE RESTRICT', 'DO 0');
PREPARE ngc_stmt FROM @ngc_sql;
EXECUTE ngc_stmt;
DEALLOCATE PREPARE ngc_stmt;

SET @ngc_sql := IF((SELECT COUNT(*) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'financial_accounts' AND INDEX_NAME = 'uq_facc_business_row') = 0, 'ALTER TABLE financial_accounts ADD UNIQUE KEY uq_facc_business_row (business_id, id)', 'DO 0');
PREPARE ngc_stmt FROM @ngc_sql;
EXECUTE ngc_stmt;
DEALLOCATE PREPARE ngc_stmt;

SET @ngc_sql := IF((SELECT COUNT(*) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'financial_accounts' AND INDEX_NAME = 'uq_financial_accounts_business_name') = 0, 'ALTER TABLE financial_accounts ADD UNIQUE KEY uq_financial_accounts_business_name (business_id, name)', 'DO 0');
PREPARE ngc_stmt FROM @ngc_sql;
EXECUTE ngc_stmt;
DEALLOCATE PREPARE ngc_stmt;

SET @ngc_sql := IF((SELECT COUNT(*) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'financial_accounts' AND INDEX_NAME = 'uq_financial_accounts_name') > 0, 'ALTER TABLE financial_accounts DROP INDEX uq_financial_accounts_name', 'DO 0');
PREPARE ngc_stmt FROM @ngc_sql;
EXECUTE ngc_stmt;
DEALLOCATE PREPARE ngc_stmt;

-- expense_categories
SET @ngc_sql := IF((SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'expense_categories' AND COLUMN_NAME = 'business_id') = 0, 'ALTER TABLE expense_categories ADD COLUMN business_id INT UNSIGNED NOT NULL DEFAULT 1 COMMENT ''Owning business (businesses.id)'' AFTER id', 'DO 0');
PREPARE ngc_stmt FROM @ngc_sql;
EXECUTE ngc_stmt;
DEALLOCATE PREPARE ngc_stmt;

ALTER TABLE expense_categories ALTER COLUMN business_id DROP DEFAULT;

SET @ngc_sql := IF((SELECT COUNT(*) FROM information_schema.TABLE_CONSTRAINTS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'expense_categories' AND CONSTRAINT_NAME = 'fk_ecat_business' AND CONSTRAINT_TYPE = 'FOREIGN KEY') = 0, 'ALTER TABLE expense_categories ADD CONSTRAINT fk_ecat_business FOREIGN KEY (business_id) REFERENCES businesses (id) ON DELETE RESTRICT', 'DO 0');
PREPARE ngc_stmt FROM @ngc_sql;
EXECUTE ngc_stmt;
DEALLOCATE PREPARE ngc_stmt;

SET @ngc_sql := IF((SELECT COUNT(*) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'expense_categories' AND INDEX_NAME = 'uq_ecat_business_row') = 0, 'ALTER TABLE expense_categories ADD UNIQUE KEY uq_ecat_business_row (business_id, id)', 'DO 0');
PREPARE ngc_stmt FROM @ngc_sql;
EXECUTE ngc_stmt;
DEALLOCATE PREPARE ngc_stmt;

SET @ngc_sql := IF((SELECT COUNT(*) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'expense_categories' AND INDEX_NAME = 'uq_expense_categories_business_name') = 0, 'ALTER TABLE expense_categories ADD UNIQUE KEY uq_expense_categories_business_name (business_id, name)', 'DO 0');
PREPARE ngc_stmt FROM @ngc_sql;
EXECUTE ngc_stmt;
DEALLOCATE PREPARE ngc_stmt;

SET @ngc_sql := IF((SELECT COUNT(*) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'expense_categories' AND INDEX_NAME = 'uq_expense_categories_name') > 0, 'ALTER TABLE expense_categories DROP INDEX uq_expense_categories_name', 'DO 0');
PREPARE ngc_stmt FROM @ngc_sql;
EXECUTE ngc_stmt;
DEALLOCATE PREPARE ngc_stmt;

-- purchases
SET @ngc_sql := IF((SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'purchases' AND COLUMN_NAME = 'business_id') = 0, 'ALTER TABLE purchases ADD COLUMN business_id INT UNSIGNED NOT NULL DEFAULT 1 COMMENT ''Owning business (businesses.id)'' AFTER id', 'DO 0');
PREPARE ngc_stmt FROM @ngc_sql;
EXECUTE ngc_stmt;
DEALLOCATE PREPARE ngc_stmt;

ALTER TABLE purchases ALTER COLUMN business_id DROP DEFAULT;

SET @ngc_sql := IF((SELECT COUNT(*) FROM information_schema.TABLE_CONSTRAINTS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'purchases' AND CONSTRAINT_NAME = 'fk_pur_business' AND CONSTRAINT_TYPE = 'FOREIGN KEY') = 0, 'ALTER TABLE purchases ADD CONSTRAINT fk_pur_business FOREIGN KEY (business_id) REFERENCES businesses (id) ON DELETE RESTRICT', 'DO 0');
PREPARE ngc_stmt FROM @ngc_sql;
EXECUTE ngc_stmt;
DEALLOCATE PREPARE ngc_stmt;

SET @ngc_sql := IF((SELECT COUNT(*) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'purchases' AND INDEX_NAME = 'uq_pur_business_row') = 0, 'ALTER TABLE purchases ADD UNIQUE KEY uq_pur_business_row (business_id, id)', 'DO 0');
PREPARE ngc_stmt FROM @ngc_sql;
EXECUTE ngc_stmt;
DEALLOCATE PREPARE ngc_stmt;

SET @ngc_sql := IF((SELECT COUNT(*) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'purchases' AND INDEX_NAME = 'idx_pur_business_purchase_date') = 0, 'ALTER TABLE purchases ADD INDEX idx_pur_business_purchase_date (business_id, purchase_date)', 'DO 0');
PREPARE ngc_stmt FROM @ngc_sql;
EXECUTE ngc_stmt;
DEALLOCATE PREPARE ngc_stmt;

SET @ngc_sql := IF((SELECT COUNT(*) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'purchases' AND INDEX_NAME = 'uq_purchases_business_po_number') = 0, 'ALTER TABLE purchases ADD UNIQUE KEY uq_purchases_business_po_number (business_id, po_number)', 'DO 0');
PREPARE ngc_stmt FROM @ngc_sql;
EXECUTE ngc_stmt;
DEALLOCATE PREPARE ngc_stmt;

SET @ngc_sql := IF((SELECT COUNT(*) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'purchases' AND INDEX_NAME = 'uq_purchases_po_number') > 0, 'ALTER TABLE purchases DROP INDEX uq_purchases_po_number', 'DO 0');
PREPARE ngc_stmt FROM @ngc_sql;
EXECUTE ngc_stmt;
DEALLOCATE PREPARE ngc_stmt;

-- purchase_items
SET @ngc_sql := IF((SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'purchase_items' AND COLUMN_NAME = 'business_id') = 0, 'ALTER TABLE purchase_items ADD COLUMN business_id INT UNSIGNED NOT NULL DEFAULT 1 COMMENT ''Owning business (businesses.id)'' AFTER id', 'DO 0');
PREPARE ngc_stmt FROM @ngc_sql;
EXECUTE ngc_stmt;
DEALLOCATE PREPARE ngc_stmt;

ALTER TABLE purchase_items ALTER COLUMN business_id DROP DEFAULT;

SET @ngc_sql := IF((SELECT COUNT(*) FROM information_schema.TABLE_CONSTRAINTS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'purchase_items' AND CONSTRAINT_NAME = 'fk_puri_business' AND CONSTRAINT_TYPE = 'FOREIGN KEY') = 0, 'ALTER TABLE purchase_items ADD CONSTRAINT fk_puri_business FOREIGN KEY (business_id) REFERENCES businesses (id) ON DELETE RESTRICT', 'DO 0');
PREPARE ngc_stmt FROM @ngc_sql;
EXECUTE ngc_stmt;
DEALLOCATE PREPARE ngc_stmt;

-- sales_orders
SET @ngc_sql := IF((SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'sales_orders' AND COLUMN_NAME = 'business_id') = 0, 'ALTER TABLE sales_orders ADD COLUMN business_id INT UNSIGNED NOT NULL DEFAULT 1 COMMENT ''Owning business (businesses.id)'' AFTER id', 'DO 0');
PREPARE ngc_stmt FROM @ngc_sql;
EXECUTE ngc_stmt;
DEALLOCATE PREPARE ngc_stmt;

ALTER TABLE sales_orders ALTER COLUMN business_id DROP DEFAULT;

SET @ngc_sql := IF((SELECT COUNT(*) FROM information_schema.TABLE_CONSTRAINTS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'sales_orders' AND CONSTRAINT_NAME = 'fk_so_business' AND CONSTRAINT_TYPE = 'FOREIGN KEY') = 0, 'ALTER TABLE sales_orders ADD CONSTRAINT fk_so_business FOREIGN KEY (business_id) REFERENCES businesses (id) ON DELETE RESTRICT', 'DO 0');
PREPARE ngc_stmt FROM @ngc_sql;
EXECUTE ngc_stmt;
DEALLOCATE PREPARE ngc_stmt;

SET @ngc_sql := IF((SELECT COUNT(*) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'sales_orders' AND INDEX_NAME = 'uq_so_business_row') = 0, 'ALTER TABLE sales_orders ADD UNIQUE KEY uq_so_business_row (business_id, id)', 'DO 0');
PREPARE ngc_stmt FROM @ngc_sql;
EXECUTE ngc_stmt;
DEALLOCATE PREPARE ngc_stmt;

SET @ngc_sql := IF((SELECT COUNT(*) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'sales_orders' AND INDEX_NAME = 'idx_so_business_order_date') = 0, 'ALTER TABLE sales_orders ADD INDEX idx_so_business_order_date (business_id, order_date)', 'DO 0');
PREPARE ngc_stmt FROM @ngc_sql;
EXECUTE ngc_stmt;
DEALLOCATE PREPARE ngc_stmt;

SET @ngc_sql := IF((SELECT COUNT(*) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'sales_orders' AND INDEX_NAME = 'uq_sales_orders_business_number') = 0, 'ALTER TABLE sales_orders ADD UNIQUE KEY uq_sales_orders_business_number (business_id, order_number)', 'DO 0');
PREPARE ngc_stmt FROM @ngc_sql;
EXECUTE ngc_stmt;
DEALLOCATE PREPARE ngc_stmt;

SET @ngc_sql := IF((SELECT COUNT(*) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'sales_orders' AND INDEX_NAME = 'uq_sales_orders_number') > 0, 'ALTER TABLE sales_orders DROP INDEX uq_sales_orders_number', 'DO 0');
PREPARE ngc_stmt FROM @ngc_sql;
EXECUTE ngc_stmt;
DEALLOCATE PREPARE ngc_stmt;

-- sales_order_items
SET @ngc_sql := IF((SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'sales_order_items' AND COLUMN_NAME = 'business_id') = 0, 'ALTER TABLE sales_order_items ADD COLUMN business_id INT UNSIGNED NOT NULL DEFAULT 1 COMMENT ''Owning business (businesses.id)'' AFTER id', 'DO 0');
PREPARE ngc_stmt FROM @ngc_sql;
EXECUTE ngc_stmt;
DEALLOCATE PREPARE ngc_stmt;

ALTER TABLE sales_order_items ALTER COLUMN business_id DROP DEFAULT;

SET @ngc_sql := IF((SELECT COUNT(*) FROM information_schema.TABLE_CONSTRAINTS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'sales_order_items' AND CONSTRAINT_NAME = 'fk_soi_business' AND CONSTRAINT_TYPE = 'FOREIGN KEY') = 0, 'ALTER TABLE sales_order_items ADD CONSTRAINT fk_soi_business FOREIGN KEY (business_id) REFERENCES businesses (id) ON DELETE RESTRICT', 'DO 0');
PREPARE ngc_stmt FROM @ngc_sql;
EXECUTE ngc_stmt;
DEALLOCATE PREPARE ngc_stmt;

-- payments
SET @ngc_sql := IF((SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'payments' AND COLUMN_NAME = 'business_id') = 0, 'ALTER TABLE payments ADD COLUMN business_id INT UNSIGNED NOT NULL DEFAULT 1 COMMENT ''Owning business (businesses.id)'' AFTER id', 'DO 0');
PREPARE ngc_stmt FROM @ngc_sql;
EXECUTE ngc_stmt;
DEALLOCATE PREPARE ngc_stmt;

ALTER TABLE payments ALTER COLUMN business_id DROP DEFAULT;

SET @ngc_sql := IF((SELECT COUNT(*) FROM information_schema.TABLE_CONSTRAINTS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'payments' AND CONSTRAINT_NAME = 'fk_pay_business' AND CONSTRAINT_TYPE = 'FOREIGN KEY') = 0, 'ALTER TABLE payments ADD CONSTRAINT fk_pay_business FOREIGN KEY (business_id) REFERENCES businesses (id) ON DELETE RESTRICT', 'DO 0');
PREPARE ngc_stmt FROM @ngc_sql;
EXECUTE ngc_stmt;
DEALLOCATE PREPARE ngc_stmt;

SET @ngc_sql := IF((SELECT COUNT(*) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'payments' AND INDEX_NAME = 'idx_pay_business_payment_date') = 0, 'ALTER TABLE payments ADD INDEX idx_pay_business_payment_date (business_id, payment_date)', 'DO 0');
PREPARE ngc_stmt FROM @ngc_sql;
EXECUTE ngc_stmt;
DEALLOCATE PREPARE ngc_stmt;

-- inventory_movements
SET @ngc_sql := IF((SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'inventory_movements' AND COLUMN_NAME = 'business_id') = 0, 'ALTER TABLE inventory_movements ADD COLUMN business_id INT UNSIGNED NOT NULL DEFAULT 1 COMMENT ''Owning business (businesses.id)'' AFTER id', 'DO 0');
PREPARE ngc_stmt FROM @ngc_sql;
EXECUTE ngc_stmt;
DEALLOCATE PREPARE ngc_stmt;

ALTER TABLE inventory_movements ALTER COLUMN business_id DROP DEFAULT;

SET @ngc_sql := IF((SELECT COUNT(*) FROM information_schema.TABLE_CONSTRAINTS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'inventory_movements' AND CONSTRAINT_NAME = 'fk_im_business' AND CONSTRAINT_TYPE = 'FOREIGN KEY') = 0, 'ALTER TABLE inventory_movements ADD CONSTRAINT fk_im_business FOREIGN KEY (business_id) REFERENCES businesses (id) ON DELETE RESTRICT', 'DO 0');
PREPARE ngc_stmt FROM @ngc_sql;
EXECUTE ngc_stmt;
DEALLOCATE PREPARE ngc_stmt;

SET @ngc_sql := IF((SELECT COUNT(*) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'inventory_movements' AND INDEX_NAME = 'idx_im_business_created_at') = 0, 'ALTER TABLE inventory_movements ADD INDEX idx_im_business_created_at (business_id, created_at)', 'DO 0');
PREPARE ngc_stmt FROM @ngc_sql;
EXECUTE ngc_stmt;
DEALLOCATE PREPARE ngc_stmt;

-- product_cost_history
SET @ngc_sql := IF((SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'product_cost_history' AND COLUMN_NAME = 'business_id') = 0, 'ALTER TABLE product_cost_history ADD COLUMN business_id INT UNSIGNED NOT NULL DEFAULT 1 COMMENT ''Owning business (businesses.id)'' AFTER id', 'DO 0');
PREPARE ngc_stmt FROM @ngc_sql;
EXECUTE ngc_stmt;
DEALLOCATE PREPARE ngc_stmt;

ALTER TABLE product_cost_history ALTER COLUMN business_id DROP DEFAULT;

SET @ngc_sql := IF((SELECT COUNT(*) FROM information_schema.TABLE_CONSTRAINTS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'product_cost_history' AND CONSTRAINT_NAME = 'fk_pch_business' AND CONSTRAINT_TYPE = 'FOREIGN KEY') = 0, 'ALTER TABLE product_cost_history ADD CONSTRAINT fk_pch_business FOREIGN KEY (business_id) REFERENCES businesses (id) ON DELETE RESTRICT', 'DO 0');
PREPARE ngc_stmt FROM @ngc_sql;
EXECUTE ngc_stmt;
DEALLOCATE PREPARE ngc_stmt;

SET @ngc_sql := IF((SELECT COUNT(*) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'product_cost_history' AND INDEX_NAME = 'idx_pch_business_changed_at') = 0, 'ALTER TABLE product_cost_history ADD INDEX idx_pch_business_changed_at (business_id, changed_at)', 'DO 0');
PREPARE ngc_stmt FROM @ngc_sql;
EXECUTE ngc_stmt;
DEALLOCATE PREPARE ngc_stmt;

-- distributor_inventory
SET @ngc_sql := IF((SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'distributor_inventory' AND COLUMN_NAME = 'business_id') = 0, 'ALTER TABLE distributor_inventory ADD COLUMN business_id INT UNSIGNED NOT NULL DEFAULT 1 COMMENT ''Owning business (businesses.id)'' FIRST', 'DO 0');
PREPARE ngc_stmt FROM @ngc_sql;
EXECUTE ngc_stmt;
DEALLOCATE PREPARE ngc_stmt;

ALTER TABLE distributor_inventory ALTER COLUMN business_id DROP DEFAULT;

SET @ngc_sql := IF((SELECT COUNT(*) FROM information_schema.TABLE_CONSTRAINTS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'distributor_inventory' AND CONSTRAINT_NAME = 'fk_dinv_business' AND CONSTRAINT_TYPE = 'FOREIGN KEY') = 0, 'ALTER TABLE distributor_inventory ADD CONSTRAINT fk_dinv_business FOREIGN KEY (business_id) REFERENCES businesses (id) ON DELETE RESTRICT', 'DO 0');
PREPARE ngc_stmt FROM @ngc_sql;
EXECUTE ngc_stmt;
DEALLOCATE PREPARE ngc_stmt;

-- distributor_inventory_movements
SET @ngc_sql := IF((SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'distributor_inventory_movements' AND COLUMN_NAME = 'business_id') = 0, 'ALTER TABLE distributor_inventory_movements ADD COLUMN business_id INT UNSIGNED NOT NULL DEFAULT 1 COMMENT ''Owning business (businesses.id)'' AFTER id', 'DO 0');
PREPARE ngc_stmt FROM @ngc_sql;
EXECUTE ngc_stmt;
DEALLOCATE PREPARE ngc_stmt;

ALTER TABLE distributor_inventory_movements ALTER COLUMN business_id DROP DEFAULT;

SET @ngc_sql := IF((SELECT COUNT(*) FROM information_schema.TABLE_CONSTRAINTS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'distributor_inventory_movements' AND CONSTRAINT_NAME = 'fk_dim_business' AND CONSTRAINT_TYPE = 'FOREIGN KEY') = 0, 'ALTER TABLE distributor_inventory_movements ADD CONSTRAINT fk_dim_business FOREIGN KEY (business_id) REFERENCES businesses (id) ON DELETE RESTRICT', 'DO 0');
PREPARE ngc_stmt FROM @ngc_sql;
EXECUTE ngc_stmt;
DEALLOCATE PREPARE ngc_stmt;

SET @ngc_sql := IF((SELECT COUNT(*) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'distributor_inventory_movements' AND INDEX_NAME = 'idx_dim_business_created_at') = 0, 'ALTER TABLE distributor_inventory_movements ADD INDEX idx_dim_business_created_at (business_id, created_at)', 'DO 0');
PREPARE ngc_stmt FROM @ngc_sql;
EXECUTE ngc_stmt;
DEALLOCATE PREPARE ngc_stmt;

-- distributor_sales
SET @ngc_sql := IF((SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'distributor_sales' AND COLUMN_NAME = 'business_id') = 0, 'ALTER TABLE distributor_sales ADD COLUMN business_id INT UNSIGNED NOT NULL DEFAULT 1 COMMENT ''Owning business (businesses.id)'' AFTER id', 'DO 0');
PREPARE ngc_stmt FROM @ngc_sql;
EXECUTE ngc_stmt;
DEALLOCATE PREPARE ngc_stmt;

ALTER TABLE distributor_sales ALTER COLUMN business_id DROP DEFAULT;

SET @ngc_sql := IF((SELECT COUNT(*) FROM information_schema.TABLE_CONSTRAINTS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'distributor_sales' AND CONSTRAINT_NAME = 'fk_ds_business' AND CONSTRAINT_TYPE = 'FOREIGN KEY') = 0, 'ALTER TABLE distributor_sales ADD CONSTRAINT fk_ds_business FOREIGN KEY (business_id) REFERENCES businesses (id) ON DELETE RESTRICT', 'DO 0');
PREPARE ngc_stmt FROM @ngc_sql;
EXECUTE ngc_stmt;
DEALLOCATE PREPARE ngc_stmt;

SET @ngc_sql := IF((SELECT COUNT(*) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'distributor_sales' AND INDEX_NAME = 'uq_ds_business_row') = 0, 'ALTER TABLE distributor_sales ADD UNIQUE KEY uq_ds_business_row (business_id, id)', 'DO 0');
PREPARE ngc_stmt FROM @ngc_sql;
EXECUTE ngc_stmt;
DEALLOCATE PREPARE ngc_stmt;

SET @ngc_sql := IF((SELECT COUNT(*) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'distributor_sales' AND INDEX_NAME = 'idx_ds_business_sale_date') = 0, 'ALTER TABLE distributor_sales ADD INDEX idx_ds_business_sale_date (business_id, sale_date)', 'DO 0');
PREPARE ngc_stmt FROM @ngc_sql;
EXECUTE ngc_stmt;
DEALLOCATE PREPARE ngc_stmt;

SET @ngc_sql := IF((SELECT COUNT(*) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'distributor_sales' AND INDEX_NAME = 'uq_distributor_sales_business_number') = 0, 'ALTER TABLE distributor_sales ADD UNIQUE KEY uq_distributor_sales_business_number (business_id, sale_number)', 'DO 0');
PREPARE ngc_stmt FROM @ngc_sql;
EXECUTE ngc_stmt;
DEALLOCATE PREPARE ngc_stmt;

SET @ngc_sql := IF((SELECT COUNT(*) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'distributor_sales' AND INDEX_NAME = 'uq_distributor_sales_number') > 0, 'ALTER TABLE distributor_sales DROP INDEX uq_distributor_sales_number', 'DO 0');
PREPARE ngc_stmt FROM @ngc_sql;
EXECUTE ngc_stmt;
DEALLOCATE PREPARE ngc_stmt;

-- distributor_sale_items
SET @ngc_sql := IF((SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'distributor_sale_items' AND COLUMN_NAME = 'business_id') = 0, 'ALTER TABLE distributor_sale_items ADD COLUMN business_id INT UNSIGNED NOT NULL DEFAULT 1 COMMENT ''Owning business (businesses.id)'' AFTER id', 'DO 0');
PREPARE ngc_stmt FROM @ngc_sql;
EXECUTE ngc_stmt;
DEALLOCATE PREPARE ngc_stmt;

ALTER TABLE distributor_sale_items ALTER COLUMN business_id DROP DEFAULT;

SET @ngc_sql := IF((SELECT COUNT(*) FROM information_schema.TABLE_CONSTRAINTS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'distributor_sale_items' AND CONSTRAINT_NAME = 'fk_dsi_business' AND CONSTRAINT_TYPE = 'FOREIGN KEY') = 0, 'ALTER TABLE distributor_sale_items ADD CONSTRAINT fk_dsi_business FOREIGN KEY (business_id) REFERENCES businesses (id) ON DELETE RESTRICT', 'DO 0');
PREPARE ngc_stmt FROM @ngc_sql;
EXECUTE ngc_stmt;
DEALLOCATE PREPARE ngc_stmt;

-- distributor_sale_payments
SET @ngc_sql := IF((SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'distributor_sale_payments' AND COLUMN_NAME = 'business_id') = 0, 'ALTER TABLE distributor_sale_payments ADD COLUMN business_id INT UNSIGNED NOT NULL DEFAULT 1 COMMENT ''Owning business (businesses.id)'' AFTER id', 'DO 0');
PREPARE ngc_stmt FROM @ngc_sql;
EXECUTE ngc_stmt;
DEALLOCATE PREPARE ngc_stmt;

ALTER TABLE distributor_sale_payments ALTER COLUMN business_id DROP DEFAULT;

SET @ngc_sql := IF((SELECT COUNT(*) FROM information_schema.TABLE_CONSTRAINTS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'distributor_sale_payments' AND CONSTRAINT_NAME = 'fk_dsp_business' AND CONSTRAINT_TYPE = 'FOREIGN KEY') = 0, 'ALTER TABLE distributor_sale_payments ADD CONSTRAINT fk_dsp_business FOREIGN KEY (business_id) REFERENCES businesses (id) ON DELETE RESTRICT', 'DO 0');
PREPARE ngc_stmt FROM @ngc_sql;
EXECUTE ngc_stmt;
DEALLOCATE PREPARE ngc_stmt;

SET @ngc_sql := IF((SELECT COUNT(*) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'distributor_sale_payments' AND INDEX_NAME = 'idx_dsp_business_payment_date') = 0, 'ALTER TABLE distributor_sale_payments ADD INDEX idx_dsp_business_payment_date (business_id, payment_date)', 'DO 0');
PREPARE ngc_stmt FROM @ngc_sql;
EXECUTE ngc_stmt;
DEALLOCATE PREPARE ngc_stmt;

-- expenses
SET @ngc_sql := IF((SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'expenses' AND COLUMN_NAME = 'business_id') = 0, 'ALTER TABLE expenses ADD COLUMN business_id INT UNSIGNED NOT NULL DEFAULT 1 COMMENT ''Owning business (businesses.id)'' AFTER id', 'DO 0');
PREPARE ngc_stmt FROM @ngc_sql;
EXECUTE ngc_stmt;
DEALLOCATE PREPARE ngc_stmt;

ALTER TABLE expenses ALTER COLUMN business_id DROP DEFAULT;

SET @ngc_sql := IF((SELECT COUNT(*) FROM information_schema.TABLE_CONSTRAINTS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'expenses' AND CONSTRAINT_NAME = 'fk_exp_business' AND CONSTRAINT_TYPE = 'FOREIGN KEY') = 0, 'ALTER TABLE expenses ADD CONSTRAINT fk_exp_business FOREIGN KEY (business_id) REFERENCES businesses (id) ON DELETE RESTRICT', 'DO 0');
PREPARE ngc_stmt FROM @ngc_sql;
EXECUTE ngc_stmt;
DEALLOCATE PREPARE ngc_stmt;

SET @ngc_sql := IF((SELECT COUNT(*) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'expenses' AND INDEX_NAME = 'idx_exp_business_expense_date') = 0, 'ALTER TABLE expenses ADD INDEX idx_exp_business_expense_date (business_id, expense_date)', 'DO 0');
PREPARE ngc_stmt FROM @ngc_sql;
EXECUTE ngc_stmt;
DEALLOCATE PREPARE ngc_stmt;

-- funds_transactions
SET @ngc_sql := IF((SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'funds_transactions' AND COLUMN_NAME = 'business_id') = 0, 'ALTER TABLE funds_transactions ADD COLUMN business_id INT UNSIGNED NOT NULL DEFAULT 1 COMMENT ''Owning business (businesses.id)'' AFTER id', 'DO 0');
PREPARE ngc_stmt FROM @ngc_sql;
EXECUTE ngc_stmt;
DEALLOCATE PREPARE ngc_stmt;

ALTER TABLE funds_transactions ALTER COLUMN business_id DROP DEFAULT;

SET @ngc_sql := IF((SELECT COUNT(*) FROM information_schema.TABLE_CONSTRAINTS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'funds_transactions' AND CONSTRAINT_NAME = 'fk_ft_business' AND CONSTRAINT_TYPE = 'FOREIGN KEY') = 0, 'ALTER TABLE funds_transactions ADD CONSTRAINT fk_ft_business FOREIGN KEY (business_id) REFERENCES businesses (id) ON DELETE RESTRICT', 'DO 0');
PREPARE ngc_stmt FROM @ngc_sql;
EXECUTE ngc_stmt;
DEALLOCATE PREPARE ngc_stmt;

SET @ngc_sql := IF((SELECT COUNT(*) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'funds_transactions' AND INDEX_NAME = 'uq_ft_business_row') = 0, 'ALTER TABLE funds_transactions ADD UNIQUE KEY uq_ft_business_row (business_id, id)', 'DO 0');
PREPARE ngc_stmt FROM @ngc_sql;
EXECUTE ngc_stmt;
DEALLOCATE PREPARE ngc_stmt;

SET @ngc_sql := IF((SELECT COUNT(*) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'funds_transactions' AND INDEX_NAME = 'idx_ft_business_txn_date') = 0, 'ALTER TABLE funds_transactions ADD INDEX idx_ft_business_txn_date (business_id, txn_date)', 'DO 0');
PREPARE ngc_stmt FROM @ngc_sql;
EXECUTE ngc_stmt;
DEALLOCATE PREPARE ngc_stmt;

-- supplier_payments
SET @ngc_sql := IF((SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'supplier_payments' AND COLUMN_NAME = 'business_id') = 0, 'ALTER TABLE supplier_payments ADD COLUMN business_id INT UNSIGNED NOT NULL DEFAULT 1 COMMENT ''Owning business (businesses.id)'' AFTER id', 'DO 0');
PREPARE ngc_stmt FROM @ngc_sql;
EXECUTE ngc_stmt;
DEALLOCATE PREPARE ngc_stmt;

ALTER TABLE supplier_payments ALTER COLUMN business_id DROP DEFAULT;

SET @ngc_sql := IF((SELECT COUNT(*) FROM information_schema.TABLE_CONSTRAINTS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'supplier_payments' AND CONSTRAINT_NAME = 'fk_sp_business' AND CONSTRAINT_TYPE = 'FOREIGN KEY') = 0, 'ALTER TABLE supplier_payments ADD CONSTRAINT fk_sp_business FOREIGN KEY (business_id) REFERENCES businesses (id) ON DELETE RESTRICT', 'DO 0');
PREPARE ngc_stmt FROM @ngc_sql;
EXECUTE ngc_stmt;
DEALLOCATE PREPARE ngc_stmt;

SET @ngc_sql := IF((SELECT COUNT(*) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'supplier_payments' AND INDEX_NAME = 'idx_sp_business_payment_date') = 0, 'ALTER TABLE supplier_payments ADD INDEX idx_sp_business_payment_date (business_id, payment_date)', 'DO 0');
PREPARE ngc_stmt FROM @ngc_sql;
EXECUTE ngc_stmt;
DEALLOCATE PREPARE ngc_stmt;

-- import_batches
SET @ngc_sql := IF((SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'import_batches' AND COLUMN_NAME = 'business_id') = 0, 'ALTER TABLE import_batches ADD COLUMN business_id INT UNSIGNED NOT NULL DEFAULT 1 COMMENT ''Owning business (businesses.id)'' AFTER id', 'DO 0');
PREPARE ngc_stmt FROM @ngc_sql;
EXECUTE ngc_stmt;
DEALLOCATE PREPARE ngc_stmt;

ALTER TABLE import_batches ALTER COLUMN business_id DROP DEFAULT;

SET @ngc_sql := IF((SELECT COUNT(*) FROM information_schema.TABLE_CONSTRAINTS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'import_batches' AND CONSTRAINT_NAME = 'fk_ib_business' AND CONSTRAINT_TYPE = 'FOREIGN KEY') = 0, 'ALTER TABLE import_batches ADD CONSTRAINT fk_ib_business FOREIGN KEY (business_id) REFERENCES businesses (id) ON DELETE RESTRICT', 'DO 0');
PREPARE ngc_stmt FROM @ngc_sql;
EXECUTE ngc_stmt;
DEALLOCATE PREPARE ngc_stmt;

SET @ngc_sql := IF((SELECT COUNT(*) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'import_batches' AND INDEX_NAME = 'uq_ib_business_row') = 0, 'ALTER TABLE import_batches ADD UNIQUE KEY uq_ib_business_row (business_id, id)', 'DO 0');
PREPARE ngc_stmt FROM @ngc_sql;
EXECUTE ngc_stmt;
DEALLOCATE PREPARE ngc_stmt;

SET @ngc_sql := IF((SELECT COUNT(*) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'import_batches' AND INDEX_NAME = 'idx_ib_business_created_at') = 0, 'ALTER TABLE import_batches ADD INDEX idx_ib_business_created_at (business_id, created_at)', 'DO 0');
PREPARE ngc_stmt FROM @ngc_sql;
EXECUTE ngc_stmt;
DEALLOCATE PREPARE ngc_stmt;

-- import_rows
SET @ngc_sql := IF((SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'import_rows' AND COLUMN_NAME = 'business_id') = 0, 'ALTER TABLE import_rows ADD COLUMN business_id INT UNSIGNED NOT NULL DEFAULT 1 COMMENT ''Owning business (businesses.id)'' AFTER id', 'DO 0');
PREPARE ngc_stmt FROM @ngc_sql;
EXECUTE ngc_stmt;
DEALLOCATE PREPARE ngc_stmt;

ALTER TABLE import_rows ALTER COLUMN business_id DROP DEFAULT;

SET @ngc_sql := IF((SELECT COUNT(*) FROM information_schema.TABLE_CONSTRAINTS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'import_rows' AND CONSTRAINT_NAME = 'fk_ir_business' AND CONSTRAINT_TYPE = 'FOREIGN KEY') = 0, 'ALTER TABLE import_rows ADD CONSTRAINT fk_ir_business FOREIGN KEY (business_id) REFERENCES businesses (id) ON DELETE RESTRICT', 'DO 0');
PREPARE ngc_stmt FROM @ngc_sql;
EXECUTE ngc_stmt;
DEALLOCATE PREPARE ngc_stmt;

-- ---------------------------------------------------------------------
-- Composite foreign keys: a record can only refer to records of its own business
-- ---------------------------------------------------------------------
SET @ngc_sql := IF((SELECT COUNT(*) FROM information_schema.TABLE_CONSTRAINTS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'products' AND CONSTRAINT_NAME = 'fk_prod_biz_category' AND CONSTRAINT_TYPE = 'FOREIGN KEY') = 0, 'ALTER TABLE products ADD CONSTRAINT fk_prod_biz_category FOREIGN KEY (business_id, category_id) REFERENCES product_categories (business_id, id) ON DELETE RESTRICT', 'DO 0');
PREPARE ngc_stmt FROM @ngc_sql;
EXECUTE ngc_stmt;
DEALLOCATE PREPARE ngc_stmt;

SET @ngc_sql := IF((SELECT COUNT(*) FROM information_schema.TABLE_CONSTRAINTS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'products' AND CONSTRAINT_NAME = 'fk_prod_biz_supplier' AND CONSTRAINT_TYPE = 'FOREIGN KEY') = 0, 'ALTER TABLE products ADD CONSTRAINT fk_prod_biz_supplier FOREIGN KEY (business_id, supplier_id) REFERENCES suppliers (business_id, id) ON DELETE RESTRICT', 'DO 0');
PREPARE ngc_stmt FROM @ngc_sql;
EXECUTE ngc_stmt;
DEALLOCATE PREPARE ngc_stmt;

SET @ngc_sql := IF((SELECT COUNT(*) FROM information_schema.TABLE_CONSTRAINTS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'purchases' AND CONSTRAINT_NAME = 'fk_pur_biz_supplier' AND CONSTRAINT_TYPE = 'FOREIGN KEY') = 0, 'ALTER TABLE purchases ADD CONSTRAINT fk_pur_biz_supplier FOREIGN KEY (business_id, supplier_id) REFERENCES suppliers (business_id, id) ON DELETE RESTRICT', 'DO 0');
PREPARE ngc_stmt FROM @ngc_sql;
EXECUTE ngc_stmt;
DEALLOCATE PREPARE ngc_stmt;

SET @ngc_sql := IF((SELECT COUNT(*) FROM information_schema.TABLE_CONSTRAINTS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'purchase_items' AND CONSTRAINT_NAME = 'fk_puri_biz_purchase' AND CONSTRAINT_TYPE = 'FOREIGN KEY') = 0, 'ALTER TABLE purchase_items ADD CONSTRAINT fk_puri_biz_purchase FOREIGN KEY (business_id, purchase_id) REFERENCES purchases (business_id, id) ON DELETE RESTRICT', 'DO 0');
PREPARE ngc_stmt FROM @ngc_sql;
EXECUTE ngc_stmt;
DEALLOCATE PREPARE ngc_stmt;

SET @ngc_sql := IF((SELECT COUNT(*) FROM information_schema.TABLE_CONSTRAINTS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'purchase_items' AND CONSTRAINT_NAME = 'fk_puri_biz_product' AND CONSTRAINT_TYPE = 'FOREIGN KEY') = 0, 'ALTER TABLE purchase_items ADD CONSTRAINT fk_puri_biz_product FOREIGN KEY (business_id, product_id) REFERENCES products (business_id, id) ON DELETE RESTRICT', 'DO 0');
PREPARE ngc_stmt FROM @ngc_sql;
EXECUTE ngc_stmt;
DEALLOCATE PREPARE ngc_stmt;

SET @ngc_sql := IF((SELECT COUNT(*) FROM information_schema.TABLE_CONSTRAINTS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'sales_orders' AND CONSTRAINT_NAME = 'fk_so_biz_distributor' AND CONSTRAINT_TYPE = 'FOREIGN KEY') = 0, 'ALTER TABLE sales_orders ADD CONSTRAINT fk_so_biz_distributor FOREIGN KEY (business_id, distributor_id) REFERENCES distributors (business_id, id) ON DELETE RESTRICT', 'DO 0');
PREPARE ngc_stmt FROM @ngc_sql;
EXECUTE ngc_stmt;
DEALLOCATE PREPARE ngc_stmt;

SET @ngc_sql := IF((SELECT COUNT(*) FROM information_schema.TABLE_CONSTRAINTS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'sales_order_items' AND CONSTRAINT_NAME = 'fk_soi_biz_sales_order' AND CONSTRAINT_TYPE = 'FOREIGN KEY') = 0, 'ALTER TABLE sales_order_items ADD CONSTRAINT fk_soi_biz_sales_order FOREIGN KEY (business_id, sales_order_id) REFERENCES sales_orders (business_id, id) ON DELETE RESTRICT', 'DO 0');
PREPARE ngc_stmt FROM @ngc_sql;
EXECUTE ngc_stmt;
DEALLOCATE PREPARE ngc_stmt;

SET @ngc_sql := IF((SELECT COUNT(*) FROM information_schema.TABLE_CONSTRAINTS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'sales_order_items' AND CONSTRAINT_NAME = 'fk_soi_biz_product' AND CONSTRAINT_TYPE = 'FOREIGN KEY') = 0, 'ALTER TABLE sales_order_items ADD CONSTRAINT fk_soi_biz_product FOREIGN KEY (business_id, product_id) REFERENCES products (business_id, id) ON DELETE RESTRICT', 'DO 0');
PREPARE ngc_stmt FROM @ngc_sql;
EXECUTE ngc_stmt;
DEALLOCATE PREPARE ngc_stmt;

SET @ngc_sql := IF((SELECT COUNT(*) FROM information_schema.TABLE_CONSTRAINTS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'payments' AND CONSTRAINT_NAME = 'fk_pay_biz_sales_order' AND CONSTRAINT_TYPE = 'FOREIGN KEY') = 0, 'ALTER TABLE payments ADD CONSTRAINT fk_pay_biz_sales_order FOREIGN KEY (business_id, sales_order_id) REFERENCES sales_orders (business_id, id) ON DELETE RESTRICT', 'DO 0');
PREPARE ngc_stmt FROM @ngc_sql;
EXECUTE ngc_stmt;
DEALLOCATE PREPARE ngc_stmt;

SET @ngc_sql := IF((SELECT COUNT(*) FROM information_schema.TABLE_CONSTRAINTS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'payments' AND CONSTRAINT_NAME = 'fk_pay_biz_distributor' AND CONSTRAINT_TYPE = 'FOREIGN KEY') = 0, 'ALTER TABLE payments ADD CONSTRAINT fk_pay_biz_distributor FOREIGN KEY (business_id, distributor_id) REFERENCES distributors (business_id, id) ON DELETE RESTRICT', 'DO 0');
PREPARE ngc_stmt FROM @ngc_sql;
EXECUTE ngc_stmt;
DEALLOCATE PREPARE ngc_stmt;

SET @ngc_sql := IF((SELECT COUNT(*) FROM information_schema.TABLE_CONSTRAINTS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'payments' AND CONSTRAINT_NAME = 'fk_pay_biz_financial_account' AND CONSTRAINT_TYPE = 'FOREIGN KEY') = 0, 'ALTER TABLE payments ADD CONSTRAINT fk_pay_biz_financial_account FOREIGN KEY (business_id, financial_account_id) REFERENCES financial_accounts (business_id, id) ON DELETE RESTRICT', 'DO 0');
PREPARE ngc_stmt FROM @ngc_sql;
EXECUTE ngc_stmt;
DEALLOCATE PREPARE ngc_stmt;

SET @ngc_sql := IF((SELECT COUNT(*) FROM information_schema.TABLE_CONSTRAINTS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'inventory_movements' AND CONSTRAINT_NAME = 'fk_im_biz_product' AND CONSTRAINT_TYPE = 'FOREIGN KEY') = 0, 'ALTER TABLE inventory_movements ADD CONSTRAINT fk_im_biz_product FOREIGN KEY (business_id, product_id) REFERENCES products (business_id, id) ON DELETE RESTRICT', 'DO 0');
PREPARE ngc_stmt FROM @ngc_sql;
EXECUTE ngc_stmt;
DEALLOCATE PREPARE ngc_stmt;

SET @ngc_sql := IF((SELECT COUNT(*) FROM information_schema.TABLE_CONSTRAINTS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'product_cost_history' AND CONSTRAINT_NAME = 'fk_pch_biz_product' AND CONSTRAINT_TYPE = 'FOREIGN KEY') = 0, 'ALTER TABLE product_cost_history ADD CONSTRAINT fk_pch_biz_product FOREIGN KEY (business_id, product_id) REFERENCES products (business_id, id) ON DELETE RESTRICT', 'DO 0');
PREPARE ngc_stmt FROM @ngc_sql;
EXECUTE ngc_stmt;
DEALLOCATE PREPARE ngc_stmt;

SET @ngc_sql := IF((SELECT COUNT(*) FROM information_schema.TABLE_CONSTRAINTS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'distributor_inventory' AND CONSTRAINT_NAME = 'fk_dinv_biz_distributor' AND CONSTRAINT_TYPE = 'FOREIGN KEY') = 0, 'ALTER TABLE distributor_inventory ADD CONSTRAINT fk_dinv_biz_distributor FOREIGN KEY (business_id, distributor_id) REFERENCES distributors (business_id, id) ON DELETE RESTRICT', 'DO 0');
PREPARE ngc_stmt FROM @ngc_sql;
EXECUTE ngc_stmt;
DEALLOCATE PREPARE ngc_stmt;

SET @ngc_sql := IF((SELECT COUNT(*) FROM information_schema.TABLE_CONSTRAINTS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'distributor_inventory' AND CONSTRAINT_NAME = 'fk_dinv_biz_product' AND CONSTRAINT_TYPE = 'FOREIGN KEY') = 0, 'ALTER TABLE distributor_inventory ADD CONSTRAINT fk_dinv_biz_product FOREIGN KEY (business_id, product_id) REFERENCES products (business_id, id) ON DELETE RESTRICT', 'DO 0');
PREPARE ngc_stmt FROM @ngc_sql;
EXECUTE ngc_stmt;
DEALLOCATE PREPARE ngc_stmt;

SET @ngc_sql := IF((SELECT COUNT(*) FROM information_schema.TABLE_CONSTRAINTS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'distributor_inventory_movements' AND CONSTRAINT_NAME = 'fk_dim_biz_distributor' AND CONSTRAINT_TYPE = 'FOREIGN KEY') = 0, 'ALTER TABLE distributor_inventory_movements ADD CONSTRAINT fk_dim_biz_distributor FOREIGN KEY (business_id, distributor_id) REFERENCES distributors (business_id, id) ON DELETE RESTRICT', 'DO 0');
PREPARE ngc_stmt FROM @ngc_sql;
EXECUTE ngc_stmt;
DEALLOCATE PREPARE ngc_stmt;

SET @ngc_sql := IF((SELECT COUNT(*) FROM information_schema.TABLE_CONSTRAINTS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'distributor_inventory_movements' AND CONSTRAINT_NAME = 'fk_dim_biz_product' AND CONSTRAINT_TYPE = 'FOREIGN KEY') = 0, 'ALTER TABLE distributor_inventory_movements ADD CONSTRAINT fk_dim_biz_product FOREIGN KEY (business_id, product_id) REFERENCES products (business_id, id) ON DELETE RESTRICT', 'DO 0');
PREPARE ngc_stmt FROM @ngc_sql;
EXECUTE ngc_stmt;
DEALLOCATE PREPARE ngc_stmt;

SET @ngc_sql := IF((SELECT COUNT(*) FROM information_schema.TABLE_CONSTRAINTS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'distributor_sales' AND CONSTRAINT_NAME = 'fk_ds_biz_distributor' AND CONSTRAINT_TYPE = 'FOREIGN KEY') = 0, 'ALTER TABLE distributor_sales ADD CONSTRAINT fk_ds_biz_distributor FOREIGN KEY (business_id, distributor_id) REFERENCES distributors (business_id, id) ON DELETE RESTRICT', 'DO 0');
PREPARE ngc_stmt FROM @ngc_sql;
EXECUTE ngc_stmt;
DEALLOCATE PREPARE ngc_stmt;

SET @ngc_sql := IF((SELECT COUNT(*) FROM information_schema.TABLE_CONSTRAINTS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'distributor_sale_items' AND CONSTRAINT_NAME = 'fk_dsi_biz_distributor_sale' AND CONSTRAINT_TYPE = 'FOREIGN KEY') = 0, 'ALTER TABLE distributor_sale_items ADD CONSTRAINT fk_dsi_biz_distributor_sale FOREIGN KEY (business_id, distributor_sale_id) REFERENCES distributor_sales (business_id, id) ON DELETE RESTRICT', 'DO 0');
PREPARE ngc_stmt FROM @ngc_sql;
EXECUTE ngc_stmt;
DEALLOCATE PREPARE ngc_stmt;

SET @ngc_sql := IF((SELECT COUNT(*) FROM information_schema.TABLE_CONSTRAINTS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'distributor_sale_items' AND CONSTRAINT_NAME = 'fk_dsi_biz_product' AND CONSTRAINT_TYPE = 'FOREIGN KEY') = 0, 'ALTER TABLE distributor_sale_items ADD CONSTRAINT fk_dsi_biz_product FOREIGN KEY (business_id, product_id) REFERENCES products (business_id, id) ON DELETE RESTRICT', 'DO 0');
PREPARE ngc_stmt FROM @ngc_sql;
EXECUTE ngc_stmt;
DEALLOCATE PREPARE ngc_stmt;

SET @ngc_sql := IF((SELECT COUNT(*) FROM information_schema.TABLE_CONSTRAINTS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'distributor_sale_payments' AND CONSTRAINT_NAME = 'fk_dsp_biz_distributor_sale' AND CONSTRAINT_TYPE = 'FOREIGN KEY') = 0, 'ALTER TABLE distributor_sale_payments ADD CONSTRAINT fk_dsp_biz_distributor_sale FOREIGN KEY (business_id, distributor_sale_id) REFERENCES distributor_sales (business_id, id) ON DELETE RESTRICT', 'DO 0');
PREPARE ngc_stmt FROM @ngc_sql;
EXECUTE ngc_stmt;
DEALLOCATE PREPARE ngc_stmt;

SET @ngc_sql := IF((SELECT COUNT(*) FROM information_schema.TABLE_CONSTRAINTS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'expenses' AND CONSTRAINT_NAME = 'fk_exp_biz_expense_category' AND CONSTRAINT_TYPE = 'FOREIGN KEY') = 0, 'ALTER TABLE expenses ADD CONSTRAINT fk_exp_biz_expense_category FOREIGN KEY (business_id, expense_category_id) REFERENCES expense_categories (business_id, id) ON DELETE RESTRICT', 'DO 0');
PREPARE ngc_stmt FROM @ngc_sql;
EXECUTE ngc_stmt;
DEALLOCATE PREPARE ngc_stmt;

SET @ngc_sql := IF((SELECT COUNT(*) FROM information_schema.TABLE_CONSTRAINTS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'expenses' AND CONSTRAINT_NAME = 'fk_exp_biz_financial_account' AND CONSTRAINT_TYPE = 'FOREIGN KEY') = 0, 'ALTER TABLE expenses ADD CONSTRAINT fk_exp_biz_financial_account FOREIGN KEY (business_id, financial_account_id) REFERENCES financial_accounts (business_id, id) ON DELETE RESTRICT', 'DO 0');
PREPARE ngc_stmt FROM @ngc_sql;
EXECUTE ngc_stmt;
DEALLOCATE PREPARE ngc_stmt;

SET @ngc_sql := IF((SELECT COUNT(*) FROM information_schema.TABLE_CONSTRAINTS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'funds_transactions' AND CONSTRAINT_NAME = 'fk_ft_biz_financial_account' AND CONSTRAINT_TYPE = 'FOREIGN KEY') = 0, 'ALTER TABLE funds_transactions ADD CONSTRAINT fk_ft_biz_financial_account FOREIGN KEY (business_id, financial_account_id) REFERENCES financial_accounts (business_id, id) ON DELETE RESTRICT', 'DO 0');
PREPARE ngc_stmt FROM @ngc_sql;
EXECUTE ngc_stmt;
DEALLOCATE PREPARE ngc_stmt;

SET @ngc_sql := IF((SELECT COUNT(*) FROM information_schema.TABLE_CONSTRAINTS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'funds_transactions' AND CONSTRAINT_NAME = 'fk_ft_biz_reverses' AND CONSTRAINT_TYPE = 'FOREIGN KEY') = 0, 'ALTER TABLE funds_transactions ADD CONSTRAINT fk_ft_biz_reverses FOREIGN KEY (business_id, reverses_id) REFERENCES funds_transactions (business_id, id) ON DELETE RESTRICT', 'DO 0');
PREPARE ngc_stmt FROM @ngc_sql;
EXECUTE ngc_stmt;
DEALLOCATE PREPARE ngc_stmt;

SET @ngc_sql := IF((SELECT COUNT(*) FROM information_schema.TABLE_CONSTRAINTS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'supplier_payments' AND CONSTRAINT_NAME = 'fk_sp_biz_supplier' AND CONSTRAINT_TYPE = 'FOREIGN KEY') = 0, 'ALTER TABLE supplier_payments ADD CONSTRAINT fk_sp_biz_supplier FOREIGN KEY (business_id, supplier_id) REFERENCES suppliers (business_id, id) ON DELETE RESTRICT', 'DO 0');
PREPARE ngc_stmt FROM @ngc_sql;
EXECUTE ngc_stmt;
DEALLOCATE PREPARE ngc_stmt;

SET @ngc_sql := IF((SELECT COUNT(*) FROM information_schema.TABLE_CONSTRAINTS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'supplier_payments' AND CONSTRAINT_NAME = 'fk_sp_biz_purchase' AND CONSTRAINT_TYPE = 'FOREIGN KEY') = 0, 'ALTER TABLE supplier_payments ADD CONSTRAINT fk_sp_biz_purchase FOREIGN KEY (business_id, purchase_id) REFERENCES purchases (business_id, id) ON DELETE RESTRICT', 'DO 0');
PREPARE ngc_stmt FROM @ngc_sql;
EXECUTE ngc_stmt;
DEALLOCATE PREPARE ngc_stmt;

SET @ngc_sql := IF((SELECT COUNT(*) FROM information_schema.TABLE_CONSTRAINTS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'supplier_payments' AND CONSTRAINT_NAME = 'fk_sp_biz_financial_account' AND CONSTRAINT_TYPE = 'FOREIGN KEY') = 0, 'ALTER TABLE supplier_payments ADD CONSTRAINT fk_sp_biz_financial_account FOREIGN KEY (business_id, financial_account_id) REFERENCES financial_accounts (business_id, id) ON DELETE RESTRICT', 'DO 0');
PREPARE ngc_stmt FROM @ngc_sql;
EXECUTE ngc_stmt;
DEALLOCATE PREPARE ngc_stmt;

SET @ngc_sql := IF((SELECT COUNT(*) FROM information_schema.TABLE_CONSTRAINTS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'import_rows' AND CONSTRAINT_NAME = 'fk_ir_biz_import_batch' AND CONSTRAINT_TYPE = 'FOREIGN KEY') = 0, 'ALTER TABLE import_rows ADD CONSTRAINT fk_ir_biz_import_batch FOREIGN KEY (business_id, import_batch_id) REFERENCES import_batches (business_id, id) ON DELETE RESTRICT', 'DO 0');
PREPARE ngc_stmt FROM @ngc_sql;
EXECUTE ngc_stmt;
DEALLOCATE PREPARE ngc_stmt;

-- ---------------------------------------------------------------------
-- Triggers
-- ---------------------------------------------------------------------
DROP TRIGGER IF EXISTS trg_businesses_bd;
DROP TRIGGER IF EXISTS trg_businesses_bu;
DROP TRIGGER IF EXISTS trg_dim_bi;
DROP TRIGGER IF EXISTS trg_products_price_history_au;
DROP TRIGGER IF EXISTS trg_pcat_business_bu;
DROP TRIGGER IF EXISTS trg_sup_business_bu;
DROP TRIGGER IF EXISTS trg_prod_business_bu;
DROP TRIGGER IF EXISTS trg_dist_business_bu;
DROP TRIGGER IF EXISTS trg_facc_business_bu;
DROP TRIGGER IF EXISTS trg_ecat_business_bu;
DROP TRIGGER IF EXISTS trg_pur_business_bu;
DROP TRIGGER IF EXISTS trg_puri_business_bu;
DROP TRIGGER IF EXISTS trg_so_business_bu;
DROP TRIGGER IF EXISTS trg_soi_business_bu;
DROP TRIGGER IF EXISTS trg_pay_business_bu;
DROP TRIGGER IF EXISTS trg_im_business_bu;
DROP TRIGGER IF EXISTS trg_pch_business_bu;
DROP TRIGGER IF EXISTS trg_dinv_business_bu;
DROP TRIGGER IF EXISTS trg_dim_business_bu;
DROP TRIGGER IF EXISTS trg_ds_business_bu;
DROP TRIGGER IF EXISTS trg_dsi_business_bu;
DROP TRIGGER IF EXISTS trg_dsp_business_bu;
DROP TRIGGER IF EXISTS trg_exp_business_bu;
DROP TRIGGER IF EXISTS trg_ft_business_bu;
DROP TRIGGER IF EXISTS trg_sp_business_bu;
DROP TRIGGER IF EXISTS trg_ib_business_bu;
DROP TRIGGER IF EXISTS trg_ir_business_bu;

DELIMITER $$

CREATE TRIGGER trg_businesses_bd BEFORE DELETE ON businesses FOR EACH ROW
BEGIN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'A business cannot be deleted. Deactivate it instead.';
END$$

CREATE TRIGGER trg_businesses_bu BEFORE UPDATE ON businesses FOR EACH ROW
BEGIN
    IF NOT (NEW.id <=> OLD.id AND NEW.code <=> OLD.code) THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'A business''s id and code cannot be changed.';
    END IF;
END$$

CREATE TRIGGER trg_pcat_business_bu BEFORE UPDATE ON product_categories FOR EACH ROW
BEGIN
    IF NOT (NEW.business_id <=> OLD.business_id) THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'A record cannot be moved to another business.';
    END IF;
END$$

CREATE TRIGGER trg_sup_business_bu BEFORE UPDATE ON suppliers FOR EACH ROW
BEGIN
    IF NOT (NEW.business_id <=> OLD.business_id) THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'A record cannot be moved to another business.';
    END IF;
END$$

CREATE TRIGGER trg_prod_business_bu BEFORE UPDATE ON products FOR EACH ROW
BEGIN
    IF NOT (NEW.business_id <=> OLD.business_id) THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'A record cannot be moved to another business.';
    END IF;
END$$

CREATE TRIGGER trg_dist_business_bu BEFORE UPDATE ON distributors FOR EACH ROW
BEGIN
    IF NOT (NEW.business_id <=> OLD.business_id) THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'A record cannot be moved to another business.';
    END IF;
END$$

CREATE TRIGGER trg_facc_business_bu BEFORE UPDATE ON financial_accounts FOR EACH ROW
BEGIN
    IF NOT (NEW.business_id <=> OLD.business_id) THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'A record cannot be moved to another business.';
    END IF;
END$$

CREATE TRIGGER trg_ecat_business_bu BEFORE UPDATE ON expense_categories FOR EACH ROW
BEGIN
    IF NOT (NEW.business_id <=> OLD.business_id) THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'A record cannot be moved to another business.';
    END IF;
END$$

CREATE TRIGGER trg_pur_business_bu BEFORE UPDATE ON purchases FOR EACH ROW
BEGIN
    IF NOT (NEW.business_id <=> OLD.business_id) THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'A record cannot be moved to another business.';
    END IF;
END$$

CREATE TRIGGER trg_puri_business_bu BEFORE UPDATE ON purchase_items FOR EACH ROW
BEGIN
    IF NOT (NEW.business_id <=> OLD.business_id) THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'A record cannot be moved to another business.';
    END IF;
END$$

CREATE TRIGGER trg_so_business_bu BEFORE UPDATE ON sales_orders FOR EACH ROW
BEGIN
    IF NOT (NEW.business_id <=> OLD.business_id) THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'A record cannot be moved to another business.';
    END IF;
END$$

CREATE TRIGGER trg_soi_business_bu BEFORE UPDATE ON sales_order_items FOR EACH ROW
BEGIN
    IF NOT (NEW.business_id <=> OLD.business_id) THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'A record cannot be moved to another business.';
    END IF;
END$$

CREATE TRIGGER trg_pay_business_bu BEFORE UPDATE ON payments FOR EACH ROW
BEGIN
    IF NOT (NEW.business_id <=> OLD.business_id) THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'A record cannot be moved to another business.';
    END IF;
END$$

CREATE TRIGGER trg_im_business_bu BEFORE UPDATE ON inventory_movements FOR EACH ROW
BEGIN
    IF NOT (NEW.business_id <=> OLD.business_id) THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'A record cannot be moved to another business.';
    END IF;
END$$

CREATE TRIGGER trg_pch_business_bu BEFORE UPDATE ON product_cost_history FOR EACH ROW
BEGIN
    IF NOT (NEW.business_id <=> OLD.business_id) THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'A record cannot be moved to another business.';
    END IF;
END$$

CREATE TRIGGER trg_dinv_business_bu BEFORE UPDATE ON distributor_inventory FOR EACH ROW
BEGIN
    IF NOT (NEW.business_id <=> OLD.business_id) THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'A record cannot be moved to another business.';
    END IF;
END$$

CREATE TRIGGER trg_dim_business_bu BEFORE UPDATE ON distributor_inventory_movements FOR EACH ROW
BEGIN
    IF NOT (NEW.business_id <=> OLD.business_id) THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'A record cannot be moved to another business.';
    END IF;
END$$

CREATE TRIGGER trg_ds_business_bu BEFORE UPDATE ON distributor_sales FOR EACH ROW
BEGIN
    IF NOT (NEW.business_id <=> OLD.business_id) THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'A record cannot be moved to another business.';
    END IF;
END$$

CREATE TRIGGER trg_dsi_business_bu BEFORE UPDATE ON distributor_sale_items FOR EACH ROW
BEGIN
    IF NOT (NEW.business_id <=> OLD.business_id) THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'A record cannot be moved to another business.';
    END IF;
END$$

CREATE TRIGGER trg_dsp_business_bu BEFORE UPDATE ON distributor_sale_payments FOR EACH ROW
BEGIN
    IF NOT (NEW.business_id <=> OLD.business_id) THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'A record cannot be moved to another business.';
    END IF;
END$$

CREATE TRIGGER trg_exp_business_bu BEFORE UPDATE ON expenses FOR EACH ROW
BEGIN
    IF NOT (NEW.business_id <=> OLD.business_id) THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'A record cannot be moved to another business.';
    END IF;
END$$

CREATE TRIGGER trg_ft_business_bu BEFORE UPDATE ON funds_transactions FOR EACH ROW
BEGIN
    IF NOT (NEW.business_id <=> OLD.business_id) THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'A record cannot be moved to another business.';
    END IF;
END$$

CREATE TRIGGER trg_sp_business_bu BEFORE UPDATE ON supplier_payments FOR EACH ROW
BEGIN
    IF NOT (NEW.business_id <=> OLD.business_id) THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'A record cannot be moved to another business.';
    END IF;
END$$

CREATE TRIGGER trg_ib_business_bu BEFORE UPDATE ON import_batches FOR EACH ROW
BEGIN
    IF NOT (NEW.business_id <=> OLD.business_id) THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'A record cannot be moved to another business.';
    END IF;
END$$

CREATE TRIGGER trg_ir_business_bu BEFORE UPDATE ON import_rows FOR EACH ROW
BEGIN
    IF NOT (NEW.business_id <=> OLD.business_id) THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'A record cannot be moved to another business.';
    END IF;
END$$

-- Same as 0011, plus: the distributor's stock row is created in the movement's business.
CREATE TRIGGER trg_dim_bi BEFORE INSERT ON distributor_inventory_movements FOR EACH ROW
BEGIN
    DECLARE v_qty INT UNSIGNED;
    DECLARE v_avg DECIMAL(14,4);
    DECLARE v_remaining INT;
    DECLARE v_dtype VARCHAR(20);

    SELECT distributor_type INTO v_dtype FROM distributors WHERE id = NEW.distributor_id AND business_id = NEW.business_id;
    IF v_dtype IS NULL THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Distributor stock movement refers to an unknown distributor.';
    END IF;
    IF v_dtype <> 'distributor' THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Only registered distributors hold distributor stock.';
    END IF;

    SET @ngc_dist_ledger_write = 1;
    INSERT INTO distributor_inventory (business_id, distributor_id, product_id, qty, avg_cost)
    VALUES (NEW.business_id, NEW.distributor_id, NEW.product_id, 0, 0)
    ON DUPLICATE KEY UPDATE qty = qty;
    SET @ngc_dist_ledger_write = NULL;

    SELECT qty, avg_cost INTO v_qty, v_avg
      FROM distributor_inventory
     WHERE distributor_id = NEW.distributor_id AND product_id = NEW.product_id
       FOR UPDATE;

    SET v_remaining = CAST(v_qty AS SIGNED) + NEW.qty_change;
    IF v_remaining < 0 THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Insufficient distributor stock: this movement would make it negative.';
    END IF;
    SET NEW.balance_after = v_remaining;

    IF NEW.qty_change > 0 AND NEW.unit_cost IS NOT NULL THEN
        SET NEW.avg_cost_after = ROUND((v_qty * v_avg + NEW.qty_change * NEW.unit_cost) / v_remaining, 4);
    ELSEIF NEW.movement_type = 'transfer_reversal' AND v_remaining > 0 THEN
        SET NEW.avg_cost_after = GREATEST(0, ROUND((v_qty * v_avg + NEW.qty_change * NEW.unit_cost) / v_remaining, 4));
    ELSE
        SET NEW.avg_cost_after = v_avg;
    END IF;
END$$

-- Same as 0012, plus: the history row belongs to the product's business.
CREATE TRIGGER trg_products_price_history_au AFTER UPDATE ON products FOR EACH ROW
BEGIN
    IF COALESCE(@ngc_price_change_logged, 0) <> 1 THEN
        IF NOT (OLD.cost_price <=> NEW.cost_price) THEN
            INSERT INTO product_cost_history (business_id, product_id, price_type, old_value, new_value, reason, source, avg_cost_at_change, stock_at_change, changed_by, changed_at)
            VALUES (NEW.business_id, NEW.id, 'cost_price', OLD.cost_price, NEW.cost_price,
                    LEFT(CONCAT('Changed directly in the database by ', USER(), ', not through the application'), 500),
                    'database', OLD.avg_cost, OLD.stock_qty, NULL, UTC_TIMESTAMP());
        END IF;
        IF NOT (OLD.selling_price <=> NEW.selling_price) THEN
            INSERT INTO product_cost_history (business_id, product_id, price_type, old_value, new_value, reason, source, avg_cost_at_change, stock_at_change, changed_by, changed_at)
            VALUES (NEW.business_id, NEW.id, 'selling_price', OLD.selling_price, NEW.selling_price,
                    LEFT(CONCAT('Changed directly in the database by ', USER(), ', not through the application'), 500),
                    'database', OLD.avg_cost, OLD.stock_qty, NULL, UTC_TIMESTAMP());
        END IF;
        IF NOT (OLD.distributor_price <=> NEW.distributor_price) THEN
            INSERT INTO product_cost_history (business_id, product_id, price_type, old_value, new_value, reason, source, avg_cost_at_change, stock_at_change, changed_by, changed_at)
            VALUES (NEW.business_id, NEW.id, 'distributor_price', OLD.distributor_price, NEW.distributor_price,
                    LEFT(CONCAT('Changed directly in the database by ', USER(), ', not through the application'), 500),
                    'database', OLD.avg_cost, OLD.stock_qty, NULL, UTC_TIMESTAMP());
        END IF;
    END IF;
END$$

DELIMITER ;

-- Every KMB business needs somewhere to receive cash: a zero-balance Cash on Hand account.
INSERT INTO financial_accounts (business_id, name, account_type, is_active)
SELECT 2, 'Cash on Hand', 'cash', 1 FROM DUAL
 WHERE NOT EXISTS (SELECT 1 FROM financial_accounts WHERE business_id = 2 AND name = 'Cash on Hand');
