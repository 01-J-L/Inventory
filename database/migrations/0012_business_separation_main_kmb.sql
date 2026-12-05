-- =====================================================================
-- 0012  MAIN and KMB: two businesses with completely separate records
-- =====================================================================
-- Design (shared database, business identifier, enforced by the database):
--
--  1. `businesses` lists the businesses (1 = MAIN, 2 = KMB). Every existing
--     record belongs to MAIN (business_id = 1); nothing is copied or moved.
--  2. Every business-owned table gets `business_id` (FK to businesses).
--     Uniqueness that was global becomes per business (a KMB product may
--     reuse a MAIN SKU; each business numbers its own sales and purchases).
--  3. Each such table is renamed to <table>_all, and a VIEW with the old
--     name shows only the rows of the active business:
--         products  =  SELECT * FROM products_all WHERE business_id = ngc_business()
--     ngc_business() returns the connection's @ngc_business_id, which the
--     application sets on every request from the signed-in user's business.
--     So every existing query, report and export is scoped automatically;
--     a forgotten WHERE clause cannot leak another business's data.
--  4. Triggers on the base tables refuse, whatever the application does:
--       - writing a row for a business other than the active one;
--       - updating a row of another business (IDOR through a changed id);
--       - moving a row to another business;
--       - linking records of different businesses (a KMB product on a
--         MAIN sale, a MAIN account on a KMB expense, ...).
--  5. Business settings (name, address, receipt identity, prefixes, stock
--     settings) are kept per business in business_settings.
--
-- FUTURE MIGRATIONS: alter <table>_all (not the view), then run
-- bin/migrate.php, which recreates the views (MigrationService).
-- BACK UP FIRST (bin/migrate.php does it automatically).
-- =====================================================================

CREATE TABLE businesses (
    id          SMALLINT UNSIGNED NOT NULL,
    code        VARCHAR(10)  NOT NULL COMMENT 'MAIN | KMB',
    name        VARCHAR(80)  NOT NULL,
    is_active   TINYINT(1)   NOT NULL DEFAULT 1,
    created_at  DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at  DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_businesses_code (code),
    CONSTRAINT chk_businesses_id CHECK (id > 0),
    CONSTRAINT chk_businesses_code CHECK (code REGEXP '^[A-Z0-9]{2,10}$')
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
  COMMENT='The businesses whose records are kept apart (MAIN, KMB).';

INSERT INTO businesses (id, code, name) VALUES (1, 'MAIN', 'Naturganic Main'), (2, 'KMB', 'KMB');

DELIMITER $$
CREATE TRIGGER trg_businesses_bd BEFORE DELETE ON businesses FOR EACH ROW
BEGIN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Businesses cannot be deleted. Deactivate the business instead.';
END$$
DELIMITER ;

-- Staff work in their home business; Owner and Admin may switch.
ALTER TABLE users
    ADD COLUMN business_id SMALLINT UNSIGNED NOT NULL DEFAULT 1 COMMENT 'Home business (staff are limited to it)' AFTER role_id,
    ADD KEY idx_users_business (business_id),
    ADD CONSTRAINT fk_users_business FOREIGN KEY (business_id) REFERENCES businesses (id) ON DELETE RESTRICT ON UPDATE RESTRICT;

-- ---------- 1. business_id on every business-owned table ------------
-- Added with DEFAULT 1 so every existing row belongs to MAIN without an
-- UPDATE (ledgers refuse updates); the default then becomes 0, meaning
-- "the active business", resolved by the insert trigger.

ALTER TABLE product_categories
    ADD COLUMN business_id SMALLINT UNSIGNED NOT NULL DEFAULT 1 COMMENT 'MAIN = 1, KMB = 2' AFTER id,
    DROP INDEX uq_product_categories_name,
    ADD UNIQUE KEY uq_product_categories_business_name (business_id, name),
    ADD KEY idx_product_categories_business (business_id),
    ADD CONSTRAINT fk_product_categories_business FOREIGN KEY (business_id) REFERENCES businesses (id) ON DELETE RESTRICT ON UPDATE RESTRICT;

ALTER TABLE product_categories ALTER COLUMN business_id SET DEFAULT 0;

ALTER TABLE suppliers
    ADD COLUMN business_id SMALLINT UNSIGNED NOT NULL DEFAULT 1 COMMENT 'MAIN = 1, KMB = 2' AFTER id,
    DROP INDEX uq_suppliers_name,
    ADD UNIQUE KEY uq_suppliers_business_name (business_id, name),
    ADD KEY idx_suppliers_business (business_id),
    ADD CONSTRAINT fk_suppliers_business FOREIGN KEY (business_id) REFERENCES businesses (id) ON DELETE RESTRICT ON UPDATE RESTRICT;

ALTER TABLE suppliers ALTER COLUMN business_id SET DEFAULT 0;

ALTER TABLE distributors
    ADD COLUMN business_id SMALLINT UNSIGNED NOT NULL DEFAULT 1 COMMENT 'MAIN = 1, KMB = 2' AFTER id,
    DROP INDEX uq_distributors_name,
    ADD UNIQUE KEY uq_distributors_business_name (business_id, name),
    ADD KEY idx_distributors_business (business_id),
    ADD CONSTRAINT fk_distributors_business FOREIGN KEY (business_id) REFERENCES businesses (id) ON DELETE RESTRICT ON UPDATE RESTRICT;

ALTER TABLE distributors ALTER COLUMN business_id SET DEFAULT 0;

ALTER TABLE financial_accounts
    ADD COLUMN business_id SMALLINT UNSIGNED NOT NULL DEFAULT 1 COMMENT 'MAIN = 1, KMB = 2' AFTER id,
    DROP INDEX uq_financial_accounts_name,
    ADD UNIQUE KEY uq_financial_accounts_business_name (business_id, name),
    ADD KEY idx_financial_accounts_business (business_id),
    ADD CONSTRAINT fk_financial_accounts_business FOREIGN KEY (business_id) REFERENCES businesses (id) ON DELETE RESTRICT ON UPDATE RESTRICT;

ALTER TABLE financial_accounts ALTER COLUMN business_id SET DEFAULT 0;

ALTER TABLE expense_categories
    ADD COLUMN business_id SMALLINT UNSIGNED NOT NULL DEFAULT 1 COMMENT 'MAIN = 1, KMB = 2' AFTER id,
    DROP INDEX uq_expense_categories_name,
    ADD UNIQUE KEY uq_expense_categories_business_name (business_id, name),
    ADD KEY idx_expense_categories_business (business_id),
    ADD CONSTRAINT fk_expense_categories_business FOREIGN KEY (business_id) REFERENCES businesses (id) ON DELETE RESTRICT ON UPDATE RESTRICT;

ALTER TABLE expense_categories ALTER COLUMN business_id SET DEFAULT 0;

ALTER TABLE import_batches
    ADD COLUMN business_id SMALLINT UNSIGNED NOT NULL DEFAULT 1 COMMENT 'MAIN = 1, KMB = 2' AFTER id,
    ADD KEY idx_import_batches_business (business_id),
    ADD CONSTRAINT fk_import_batches_business FOREIGN KEY (business_id) REFERENCES businesses (id) ON DELETE RESTRICT ON UPDATE RESTRICT;

ALTER TABLE import_batches ALTER COLUMN business_id SET DEFAULT 0;

ALTER TABLE products
    ADD COLUMN business_id SMALLINT UNSIGNED NOT NULL DEFAULT 1 COMMENT 'MAIN = 1, KMB = 2' AFTER id,
    DROP INDEX uq_products_sku,
    ADD UNIQUE KEY uq_products_business_sku (business_id, sku),
    DROP INDEX uq_products_barcode,
    ADD UNIQUE KEY uq_products_business_barcode (business_id, barcode),
    DROP INDEX uq_products_name,
    ADD UNIQUE KEY uq_products_business_name (business_id, name),
    ADD KEY idx_products_business (business_id),
    ADD CONSTRAINT fk_products_business FOREIGN KEY (business_id) REFERENCES businesses (id) ON DELETE RESTRICT ON UPDATE RESTRICT;

ALTER TABLE products ALTER COLUMN business_id SET DEFAULT 0;

ALTER TABLE product_price_history
    ADD COLUMN business_id SMALLINT UNSIGNED NOT NULL DEFAULT 1 COMMENT 'MAIN = 1, KMB = 2' AFTER id,
    ADD KEY idx_product_price_history_business (business_id),
    ADD CONSTRAINT fk_product_price_history_business FOREIGN KEY (business_id) REFERENCES businesses (id) ON DELETE RESTRICT ON UPDATE RESTRICT;

ALTER TABLE product_price_history ALTER COLUMN business_id SET DEFAULT 0;

ALTER TABLE purchases
    ADD COLUMN business_id SMALLINT UNSIGNED NOT NULL DEFAULT 1 COMMENT 'MAIN = 1, KMB = 2' AFTER id,
    DROP INDEX uq_purchases_po_number,
    ADD UNIQUE KEY uq_purchases_business_po_number (business_id, po_number),
    ADD KEY idx_purchases_business (business_id),
    ADD KEY idx_purchases_business_date (business_id, purchase_date),
    ADD CONSTRAINT fk_purchases_business FOREIGN KEY (business_id) REFERENCES businesses (id) ON DELETE RESTRICT ON UPDATE RESTRICT;

ALTER TABLE purchases ALTER COLUMN business_id SET DEFAULT 0;

ALTER TABLE purchase_items
    ADD COLUMN business_id SMALLINT UNSIGNED NOT NULL DEFAULT 1 COMMENT 'MAIN = 1, KMB = 2' AFTER id,
    ADD KEY idx_purchase_items_business (business_id),
    ADD CONSTRAINT fk_purchase_items_business FOREIGN KEY (business_id) REFERENCES businesses (id) ON DELETE RESTRICT ON UPDATE RESTRICT;

ALTER TABLE purchase_items ALTER COLUMN business_id SET DEFAULT 0;

ALTER TABLE supplier_payments
    ADD COLUMN business_id SMALLINT UNSIGNED NOT NULL DEFAULT 1 COMMENT 'MAIN = 1, KMB = 2' AFTER id,
    ADD KEY idx_supplier_payments_business (business_id),
    ADD CONSTRAINT fk_supplier_payments_business FOREIGN KEY (business_id) REFERENCES businesses (id) ON DELETE RESTRICT ON UPDATE RESTRICT;

ALTER TABLE supplier_payments ALTER COLUMN business_id SET DEFAULT 0;

ALTER TABLE sales_orders
    ADD COLUMN business_id SMALLINT UNSIGNED NOT NULL DEFAULT 1 COMMENT 'MAIN = 1, KMB = 2' AFTER id,
    DROP INDEX uq_sales_orders_number,
    ADD UNIQUE KEY uq_sales_orders_business_number (business_id, order_number),
    ADD KEY idx_sales_orders_business (business_id),
    ADD KEY idx_sales_orders_business_date (business_id, order_date, status),
    ADD CONSTRAINT fk_sales_orders_business FOREIGN KEY (business_id) REFERENCES businesses (id) ON DELETE RESTRICT ON UPDATE RESTRICT;

ALTER TABLE sales_orders ALTER COLUMN business_id SET DEFAULT 0;

ALTER TABLE sales_order_items
    ADD COLUMN business_id SMALLINT UNSIGNED NOT NULL DEFAULT 1 COMMENT 'MAIN = 1, KMB = 2' AFTER id,
    ADD KEY idx_sales_order_items_business (business_id),
    ADD CONSTRAINT fk_sales_order_items_business FOREIGN KEY (business_id) REFERENCES businesses (id) ON DELETE RESTRICT ON UPDATE RESTRICT;

ALTER TABLE sales_order_items ALTER COLUMN business_id SET DEFAULT 0;

ALTER TABLE payments
    ADD COLUMN business_id SMALLINT UNSIGNED NOT NULL DEFAULT 1 COMMENT 'MAIN = 1, KMB = 2' AFTER id,
    ADD KEY idx_payments_business (business_id),
    ADD KEY idx_payments_business_date (business_id, payment_date),
    ADD CONSTRAINT fk_payments_business FOREIGN KEY (business_id) REFERENCES businesses (id) ON DELETE RESTRICT ON UPDATE RESTRICT;

ALTER TABLE payments ALTER COLUMN business_id SET DEFAULT 0;

ALTER TABLE funds_transactions
    ADD COLUMN business_id SMALLINT UNSIGNED NOT NULL DEFAULT 1 COMMENT 'MAIN = 1, KMB = 2' AFTER id,
    ADD KEY idx_funds_transactions_business (business_id),
    ADD KEY idx_funds_transactions_business_date (business_id, txn_date),
    ADD CONSTRAINT fk_funds_transactions_business FOREIGN KEY (business_id) REFERENCES businesses (id) ON DELETE RESTRICT ON UPDATE RESTRICT;

ALTER TABLE funds_transactions ALTER COLUMN business_id SET DEFAULT 0;

ALTER TABLE expenses
    ADD COLUMN business_id SMALLINT UNSIGNED NOT NULL DEFAULT 1 COMMENT 'MAIN = 1, KMB = 2' AFTER id,
    ADD KEY idx_expenses_business (business_id),
    ADD KEY idx_expenses_business_date (business_id, expense_date),
    ADD CONSTRAINT fk_expenses_business FOREIGN KEY (business_id) REFERENCES businesses (id) ON DELETE RESTRICT ON UPDATE RESTRICT;

ALTER TABLE expenses ALTER COLUMN business_id SET DEFAULT 0;

ALTER TABLE inventory_movements
    ADD COLUMN business_id SMALLINT UNSIGNED NOT NULL DEFAULT 1 COMMENT 'MAIN = 1, KMB = 2' AFTER id,
    ADD KEY idx_inventory_movements_business (business_id),
    ADD KEY idx_inventory_movements_business_date (business_id, created_at),
    ADD CONSTRAINT fk_inventory_movements_business FOREIGN KEY (business_id) REFERENCES businesses (id) ON DELETE RESTRICT ON UPDATE RESTRICT;

ALTER TABLE inventory_movements ALTER COLUMN business_id SET DEFAULT 0;

ALTER TABLE import_rows
    ADD COLUMN business_id SMALLINT UNSIGNED NOT NULL DEFAULT 1 COMMENT 'MAIN = 1, KMB = 2' AFTER id,
    ADD KEY idx_import_rows_business (business_id),
    ADD CONSTRAINT fk_import_rows_business FOREIGN KEY (business_id) REFERENCES businesses (id) ON DELETE RESTRICT ON UPDATE RESTRICT;

ALTER TABLE import_rows ALTER COLUMN business_id SET DEFAULT 0;

-- The audit trail: business events carry their business; sign-ins, users,
-- permissions and global settings carry NULL (shown in both businesses).
ALTER TABLE audit_logs
    ADD COLUMN business_id SMALLINT UNSIGNED NULL DEFAULT 1 COMMENT 'NULL = not tied to one business' AFTER id,
    ADD KEY idx_audit_logs_business_date (business_id, created_at),
    ADD CONSTRAINT fk_audit_logs_business FOREIGN KEY (business_id) REFERENCES businesses (id) ON DELETE RESTRICT ON UPDATE RESTRICT;
ALTER TABLE audit_logs ALTER COLUMN business_id SET DEFAULT 0;

-- ---------- 2. Per-business settings ----------------------------------

CREATE TABLE business_settings (
    business_id    SMALLINT UNSIGNED NOT NULL,
    setting_key    VARCHAR(80)  NOT NULL,
    setting_value  TEXT         NULL,
    updated_by     INT UNSIGNED NULL,
    updated_at     DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (business_id, setting_key),
    CONSTRAINT fk_business_settings_business FOREIGN KEY (business_id) REFERENCES businesses (id) ON DELETE RESTRICT ON UPDATE RESTRICT,
    CONSTRAINT fk_business_settings_key FOREIGN KEY (setting_key) REFERENCES system_settings (setting_key) ON DELETE RESTRICT ON UPDATE RESTRICT,
    CONSTRAINT fk_business_settings_user FOREIGN KEY (updated_by) REFERENCES users (id) ON DELETE RESTRICT ON UPDATE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
  COMMENT='Business-specific values of company, receipt, inventory and sales settings.';

-- KMB gets its own identity: nothing of MAIN's name, address, TIN or receipt
-- text is inherited. Numbering prefixes differ so documents are never confused.
-- (Settings missing from system_settings on an old install are skipped.)
INSERT INTO business_settings (business_id, setting_key, setting_value)
SELECT 2, s.setting_key, v.val FROM system_settings s JOIN (
              SELECT 'company.name' AS k, 'KMB' AS val
    UNION ALL SELECT 'company.address', ''
    UNION ALL SELECT 'company.phone', ''
    UNION ALL SELECT 'company.email', ''
    UNION ALL SELECT 'company.tin', ''
    UNION ALL SELECT 'receipt.header', ''
    UNION ALL SELECT 'receipt.footer', 'Thank you!'
    UNION ALL SELECT 'sales.order_prefix', 'KSO'
    UNION ALL SELECT 'sales.purchase_prefix', 'KPO'
    UNION ALL SELECT 'inventory.sku_prefix', 'KMB-'
) v ON v.k = s.setting_key;

-- ---------- 3. Base tables and business views --------------------------

RENAME TABLE product_categories TO product_categories_all,
    suppliers TO suppliers_all,
    distributors TO distributors_all,
    financial_accounts TO financial_accounts_all,
    expense_categories TO expense_categories_all,
    import_batches TO import_batches_all,
    products TO products_all,
    product_price_history TO product_price_history_all,
    purchases TO purchases_all,
    purchase_items TO purchase_items_all,
    supplier_payments TO supplier_payments_all,
    sales_orders TO sales_orders_all,
    sales_order_items TO sales_order_items_all,
    payments TO payments_all,
    funds_transactions TO funds_transactions_all,
    expenses TO expenses_all,
    inventory_movements TO inventory_movements_all,
    import_rows TO import_rows_all,
    audit_logs TO audit_logs_all;

DROP FUNCTION IF EXISTS ngc_business;

DELIMITER $$
-- The active business of this connection (NULL = unscoped: maintenance scripts only).
CREATE FUNCTION ngc_business() RETURNS SMALLINT UNSIGNED
    DETERMINISTIC NO SQL
    SQL SECURITY INVOKER
BEGIN
    RETURN @ngc_business_id;
END$$
DELIMITER ;

CREATE OR REPLACE ALGORITHM = MERGE SQL SECURITY INVOKER VIEW product_categories AS
    SELECT * FROM product_categories_all WHERE business_id = ngc_business() OR ngc_business() IS NULL;

CREATE OR REPLACE ALGORITHM = MERGE SQL SECURITY INVOKER VIEW suppliers AS
    SELECT * FROM suppliers_all WHERE business_id = ngc_business() OR ngc_business() IS NULL;

CREATE OR REPLACE ALGORITHM = MERGE SQL SECURITY INVOKER VIEW distributors AS
    SELECT * FROM distributors_all WHERE business_id = ngc_business() OR ngc_business() IS NULL;

CREATE OR REPLACE ALGORITHM = MERGE SQL SECURITY INVOKER VIEW financial_accounts AS
    SELECT * FROM financial_accounts_all WHERE business_id = ngc_business() OR ngc_business() IS NULL;

CREATE OR REPLACE ALGORITHM = MERGE SQL SECURITY INVOKER VIEW expense_categories AS
    SELECT * FROM expense_categories_all WHERE business_id = ngc_business() OR ngc_business() IS NULL;

CREATE OR REPLACE ALGORITHM = MERGE SQL SECURITY INVOKER VIEW import_batches AS
    SELECT * FROM import_batches_all WHERE business_id = ngc_business() OR ngc_business() IS NULL;

CREATE OR REPLACE ALGORITHM = MERGE SQL SECURITY INVOKER VIEW products AS
    SELECT * FROM products_all WHERE business_id = ngc_business() OR ngc_business() IS NULL;

CREATE OR REPLACE ALGORITHM = MERGE SQL SECURITY INVOKER VIEW product_price_history AS
    SELECT * FROM product_price_history_all WHERE business_id = ngc_business() OR ngc_business() IS NULL;

CREATE OR REPLACE ALGORITHM = MERGE SQL SECURITY INVOKER VIEW purchases AS
    SELECT * FROM purchases_all WHERE business_id = ngc_business() OR ngc_business() IS NULL;

CREATE OR REPLACE ALGORITHM = MERGE SQL SECURITY INVOKER VIEW purchase_items AS
    SELECT * FROM purchase_items_all WHERE business_id = ngc_business() OR ngc_business() IS NULL;

CREATE OR REPLACE ALGORITHM = MERGE SQL SECURITY INVOKER VIEW supplier_payments AS
    SELECT * FROM supplier_payments_all WHERE business_id = ngc_business() OR ngc_business() IS NULL;

CREATE OR REPLACE ALGORITHM = MERGE SQL SECURITY INVOKER VIEW sales_orders AS
    SELECT * FROM sales_orders_all WHERE business_id = ngc_business() OR ngc_business() IS NULL;

CREATE OR REPLACE ALGORITHM = MERGE SQL SECURITY INVOKER VIEW sales_order_items AS
    SELECT * FROM sales_order_items_all WHERE business_id = ngc_business() OR ngc_business() IS NULL;

CREATE OR REPLACE ALGORITHM = MERGE SQL SECURITY INVOKER VIEW payments AS
    SELECT * FROM payments_all WHERE business_id = ngc_business() OR ngc_business() IS NULL;

CREATE OR REPLACE ALGORITHM = MERGE SQL SECURITY INVOKER VIEW funds_transactions AS
    SELECT * FROM funds_transactions_all WHERE business_id = ngc_business() OR ngc_business() IS NULL;

CREATE OR REPLACE ALGORITHM = MERGE SQL SECURITY INVOKER VIEW expenses AS
    SELECT * FROM expenses_all WHERE business_id = ngc_business() OR ngc_business() IS NULL;

CREATE OR REPLACE ALGORITHM = MERGE SQL SECURITY INVOKER VIEW inventory_movements AS
    SELECT * FROM inventory_movements_all WHERE business_id = ngc_business() OR ngc_business() IS NULL;

CREATE OR REPLACE ALGORITHM = MERGE SQL SECURITY INVOKER VIEW import_rows AS
    SELECT * FROM import_rows_all WHERE business_id = ngc_business() OR ngc_business() IS NULL;

CREATE OR REPLACE ALGORITHM = MERGE SQL SECURITY INVOKER VIEW audit_logs AS
    SELECT * FROM audit_logs_all WHERE business_id IS NULL OR business_id = ngc_business() OR ngc_business() IS NULL;

-- ---------- 4. Isolation triggers on the base tables ------------------

DELIMITER $$

CREATE TRIGGER trg_product_categories_biz_bi BEFORE INSERT ON product_categories_all FOR EACH ROW
BEGIN
    IF NEW.business_id = 0 THEN
        SET NEW.business_id = @ngc_business_id;
    END IF;
    IF NEW.business_id IS NULL OR NEW.business_id = 0 THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'No active business: choose MAIN or KMB.';
    END IF;
    IF @ngc_business_id IS NOT NULL AND NEW.business_id <> @ngc_business_id THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'This record belongs to another business than the one selected.';
    END IF;
END$$


CREATE TRIGGER trg_product_categories_biz_bu BEFORE UPDATE ON product_categories_all FOR EACH ROW
BEGIN
    IF NOT (NEW.business_id <=> OLD.business_id) THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Records cannot be moved to another business.';
    END IF;
    IF @ngc_business_id IS NOT NULL AND OLD.business_id <> @ngc_business_id THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'This record belongs to another business than the one selected.';
    END IF;
END$$


CREATE TRIGGER trg_suppliers_biz_bi BEFORE INSERT ON suppliers_all FOR EACH ROW
BEGIN
    IF NEW.business_id = 0 THEN
        SET NEW.business_id = @ngc_business_id;
    END IF;
    IF NEW.business_id IS NULL OR NEW.business_id = 0 THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'No active business: choose MAIN or KMB.';
    END IF;
    IF @ngc_business_id IS NOT NULL AND NEW.business_id <> @ngc_business_id THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'This record belongs to another business than the one selected.';
    END IF;
END$$


CREATE TRIGGER trg_suppliers_biz_bu BEFORE UPDATE ON suppliers_all FOR EACH ROW
BEGIN
    IF NOT (NEW.business_id <=> OLD.business_id) THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Records cannot be moved to another business.';
    END IF;
    IF @ngc_business_id IS NOT NULL AND OLD.business_id <> @ngc_business_id THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'This record belongs to another business than the one selected.';
    END IF;
END$$


CREATE TRIGGER trg_distributors_biz_bi BEFORE INSERT ON distributors_all FOR EACH ROW
BEGIN
    IF NEW.business_id = 0 THEN
        SET NEW.business_id = @ngc_business_id;
    END IF;
    IF NEW.business_id IS NULL OR NEW.business_id = 0 THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'No active business: choose MAIN or KMB.';
    END IF;
    IF @ngc_business_id IS NOT NULL AND NEW.business_id <> @ngc_business_id THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'This record belongs to another business than the one selected.';
    END IF;
END$$


CREATE TRIGGER trg_distributors_biz_bu BEFORE UPDATE ON distributors_all FOR EACH ROW
BEGIN
    IF NOT (NEW.business_id <=> OLD.business_id) THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Records cannot be moved to another business.';
    END IF;
    IF @ngc_business_id IS NOT NULL AND OLD.business_id <> @ngc_business_id THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'This record belongs to another business than the one selected.';
    END IF;
END$$


CREATE TRIGGER trg_financial_accounts_biz_bi BEFORE INSERT ON financial_accounts_all FOR EACH ROW
BEGIN
    IF NEW.business_id = 0 THEN
        SET NEW.business_id = @ngc_business_id;
    END IF;
    IF NEW.business_id IS NULL OR NEW.business_id = 0 THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'No active business: choose MAIN or KMB.';
    END IF;
    IF @ngc_business_id IS NOT NULL AND NEW.business_id <> @ngc_business_id THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'This record belongs to another business than the one selected.';
    END IF;
END$$


CREATE TRIGGER trg_financial_accounts_biz_bu BEFORE UPDATE ON financial_accounts_all FOR EACH ROW
BEGIN
    IF NOT (NEW.business_id <=> OLD.business_id) THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Records cannot be moved to another business.';
    END IF;
    IF @ngc_business_id IS NOT NULL AND OLD.business_id <> @ngc_business_id THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'This record belongs to another business than the one selected.';
    END IF;
END$$


CREATE TRIGGER trg_expense_categories_biz_bi BEFORE INSERT ON expense_categories_all FOR EACH ROW
BEGIN
    IF NEW.business_id = 0 THEN
        SET NEW.business_id = @ngc_business_id;
    END IF;
    IF NEW.business_id IS NULL OR NEW.business_id = 0 THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'No active business: choose MAIN or KMB.';
    END IF;
    IF @ngc_business_id IS NOT NULL AND NEW.business_id <> @ngc_business_id THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'This record belongs to another business than the one selected.';
    END IF;
END$$


CREATE TRIGGER trg_expense_categories_biz_bu BEFORE UPDATE ON expense_categories_all FOR EACH ROW
BEGIN
    IF NOT (NEW.business_id <=> OLD.business_id) THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Records cannot be moved to another business.';
    END IF;
    IF @ngc_business_id IS NOT NULL AND OLD.business_id <> @ngc_business_id THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'This record belongs to another business than the one selected.';
    END IF;
END$$


CREATE TRIGGER trg_import_batches_biz_bi BEFORE INSERT ON import_batches_all FOR EACH ROW
BEGIN
    IF NEW.business_id = 0 THEN
        SET NEW.business_id = @ngc_business_id;
    END IF;
    IF NEW.business_id IS NULL OR NEW.business_id = 0 THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'No active business: choose MAIN or KMB.';
    END IF;
    IF @ngc_business_id IS NOT NULL AND NEW.business_id <> @ngc_business_id THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'This record belongs to another business than the one selected.';
    END IF;
END$$


CREATE TRIGGER trg_import_batches_biz_bu BEFORE UPDATE ON import_batches_all FOR EACH ROW
BEGIN
    IF NOT (NEW.business_id <=> OLD.business_id) THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Records cannot be moved to another business.';
    END IF;
    IF @ngc_business_id IS NOT NULL AND OLD.business_id <> @ngc_business_id THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'This record belongs to another business than the one selected.';
    END IF;
END$$


CREATE TRIGGER trg_products_biz_bi BEFORE INSERT ON products_all FOR EACH ROW
BEGIN
    IF NEW.business_id = 0 THEN
        SET NEW.business_id = @ngc_business_id;
    END IF;
    IF NEW.business_id IS NULL OR NEW.business_id = 0 THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'No active business: choose MAIN or KMB.';
    END IF;
    IF @ngc_business_id IS NOT NULL AND NEW.business_id <> @ngc_business_id THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'This record belongs to another business than the one selected.';
    END IF;
    IF NEW.category_id IS NOT NULL AND NOT ((SELECT p.business_id FROM product_categories_all p WHERE p.id = NEW.category_id) <=> NEW.business_id) THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Cross-business reference refused: category belongs to another business.';
    END IF;
    IF NEW.supplier_id IS NOT NULL AND NOT ((SELECT p.business_id FROM suppliers_all p WHERE p.id = NEW.supplier_id) <=> NEW.business_id) THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Cross-business reference refused: supplier belongs to another business.';
    END IF;
END$$


CREATE TRIGGER trg_products_biz_bu BEFORE UPDATE ON products_all FOR EACH ROW
BEGIN
    IF NOT (NEW.business_id <=> OLD.business_id) THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Records cannot be moved to another business.';
    END IF;
    IF @ngc_business_id IS NOT NULL AND OLD.business_id <> @ngc_business_id THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'This record belongs to another business than the one selected.';
    END IF;
    IF NEW.category_id IS NOT NULL AND NOT (NEW.category_id <=> OLD.category_id) AND NOT ((SELECT p.business_id FROM product_categories_all p WHERE p.id = NEW.category_id) <=> NEW.business_id) THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Cross-business reference refused: category belongs to another business.';
    END IF;
    IF NEW.supplier_id IS NOT NULL AND NOT (NEW.supplier_id <=> OLD.supplier_id) AND NOT ((SELECT p.business_id FROM suppliers_all p WHERE p.id = NEW.supplier_id) <=> NEW.business_id) THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Cross-business reference refused: supplier belongs to another business.';
    END IF;
END$$


CREATE TRIGGER trg_product_price_history_biz_bi BEFORE INSERT ON product_price_history_all FOR EACH ROW
BEGIN
    IF NEW.business_id = 0 THEN
        SET NEW.business_id = COALESCE((SELECT p.business_id FROM products_all p WHERE p.id = NEW.product_id), @ngc_business_id);
    END IF;
    IF NEW.business_id IS NULL OR NEW.business_id = 0 THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'No active business: choose MAIN or KMB.';
    END IF;
    IF @ngc_business_id IS NOT NULL AND NEW.business_id <> @ngc_business_id THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'This record belongs to another business than the one selected.';
    END IF;
    IF NEW.product_id IS NOT NULL AND NOT ((SELECT p.business_id FROM products_all p WHERE p.id = NEW.product_id) <=> NEW.business_id) THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Cross-business reference refused: product belongs to another business.';
    END IF;
END$$


CREATE TRIGGER trg_product_price_history_biz_bu BEFORE UPDATE ON product_price_history_all FOR EACH ROW
BEGIN
    IF NOT (NEW.business_id <=> OLD.business_id) THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Records cannot be moved to another business.';
    END IF;
    IF @ngc_business_id IS NOT NULL AND OLD.business_id <> @ngc_business_id THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'This record belongs to another business than the one selected.';
    END IF;
    IF NEW.product_id IS NOT NULL AND NOT (NEW.product_id <=> OLD.product_id) AND NOT ((SELECT p.business_id FROM products_all p WHERE p.id = NEW.product_id) <=> NEW.business_id) THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Cross-business reference refused: product belongs to another business.';
    END IF;
END$$


CREATE TRIGGER trg_purchases_biz_bi BEFORE INSERT ON purchases_all FOR EACH ROW
BEGIN
    IF NEW.business_id = 0 THEN
        SET NEW.business_id = COALESCE((SELECT p.business_id FROM suppliers_all p WHERE p.id = NEW.supplier_id), @ngc_business_id);
    END IF;
    IF NEW.business_id IS NULL OR NEW.business_id = 0 THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'No active business: choose MAIN or KMB.';
    END IF;
    IF @ngc_business_id IS NOT NULL AND NEW.business_id <> @ngc_business_id THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'This record belongs to another business than the one selected.';
    END IF;
    IF NEW.supplier_id IS NOT NULL AND NOT ((SELECT p.business_id FROM suppliers_all p WHERE p.id = NEW.supplier_id) <=> NEW.business_id) THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Cross-business reference refused: supplier belongs to another business.';
    END IF;
END$$


CREATE TRIGGER trg_purchases_biz_bu BEFORE UPDATE ON purchases_all FOR EACH ROW
BEGIN
    IF NOT (NEW.business_id <=> OLD.business_id) THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Records cannot be moved to another business.';
    END IF;
    IF @ngc_business_id IS NOT NULL AND OLD.business_id <> @ngc_business_id THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'This record belongs to another business than the one selected.';
    END IF;
    IF NEW.supplier_id IS NOT NULL AND NOT (NEW.supplier_id <=> OLD.supplier_id) AND NOT ((SELECT p.business_id FROM suppliers_all p WHERE p.id = NEW.supplier_id) <=> NEW.business_id) THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Cross-business reference refused: supplier belongs to another business.';
    END IF;
END$$


CREATE TRIGGER trg_purchase_items_biz_bi BEFORE INSERT ON purchase_items_all FOR EACH ROW
BEGIN
    IF NEW.business_id = 0 THEN
        SET NEW.business_id = COALESCE((SELECT p.business_id FROM purchases_all p WHERE p.id = NEW.purchase_id), @ngc_business_id);
    END IF;
    IF NEW.business_id IS NULL OR NEW.business_id = 0 THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'No active business: choose MAIN or KMB.';
    END IF;
    IF @ngc_business_id IS NOT NULL AND NEW.business_id <> @ngc_business_id THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'This record belongs to another business than the one selected.';
    END IF;
    IF NEW.purchase_id IS NOT NULL AND NOT ((SELECT p.business_id FROM purchases_all p WHERE p.id = NEW.purchase_id) <=> NEW.business_id) THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Cross-business reference refused: purchase belongs to another business.';
    END IF;
    IF NEW.product_id IS NOT NULL AND NOT ((SELECT p.business_id FROM products_all p WHERE p.id = NEW.product_id) <=> NEW.business_id) THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Cross-business reference refused: product belongs to another business.';
    END IF;
END$$


CREATE TRIGGER trg_purchase_items_biz_bu BEFORE UPDATE ON purchase_items_all FOR EACH ROW
BEGIN
    IF NOT (NEW.business_id <=> OLD.business_id) THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Records cannot be moved to another business.';
    END IF;
    IF @ngc_business_id IS NOT NULL AND OLD.business_id <> @ngc_business_id THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'This record belongs to another business than the one selected.';
    END IF;
    IF NEW.purchase_id IS NOT NULL AND NOT (NEW.purchase_id <=> OLD.purchase_id) AND NOT ((SELECT p.business_id FROM purchases_all p WHERE p.id = NEW.purchase_id) <=> NEW.business_id) THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Cross-business reference refused: purchase belongs to another business.';
    END IF;
    IF NEW.product_id IS NOT NULL AND NOT (NEW.product_id <=> OLD.product_id) AND NOT ((SELECT p.business_id FROM products_all p WHERE p.id = NEW.product_id) <=> NEW.business_id) THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Cross-business reference refused: product belongs to another business.';
    END IF;
END$$


CREATE TRIGGER trg_supplier_payments_biz_bi BEFORE INSERT ON supplier_payments_all FOR EACH ROW
BEGIN
    IF NEW.business_id = 0 THEN
        SET NEW.business_id = COALESCE((SELECT p.business_id FROM suppliers_all p WHERE p.id = NEW.supplier_id), @ngc_business_id);
    END IF;
    IF NEW.business_id IS NULL OR NEW.business_id = 0 THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'No active business: choose MAIN or KMB.';
    END IF;
    IF @ngc_business_id IS NOT NULL AND NEW.business_id <> @ngc_business_id THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'This record belongs to another business than the one selected.';
    END IF;
    IF NEW.supplier_id IS NOT NULL AND NOT ((SELECT p.business_id FROM suppliers_all p WHERE p.id = NEW.supplier_id) <=> NEW.business_id) THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Cross-business reference refused: supplier belongs to another business.';
    END IF;
    IF NEW.purchase_id IS NOT NULL AND NOT ((SELECT p.business_id FROM purchases_all p WHERE p.id = NEW.purchase_id) <=> NEW.business_id) THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Cross-business reference refused: purchase belongs to another business.';
    END IF;
    IF NEW.financial_account_id IS NOT NULL AND NOT ((SELECT p.business_id FROM financial_accounts_all p WHERE p.id = NEW.financial_account_id) <=> NEW.business_id) THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Cross-business reference refused: financial account belongs to another business.';
    END IF;
END$$


CREATE TRIGGER trg_supplier_payments_biz_bu BEFORE UPDATE ON supplier_payments_all FOR EACH ROW
BEGIN
    IF NOT (NEW.business_id <=> OLD.business_id) THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Records cannot be moved to another business.';
    END IF;
    IF @ngc_business_id IS NOT NULL AND OLD.business_id <> @ngc_business_id THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'This record belongs to another business than the one selected.';
    END IF;
    IF NEW.supplier_id IS NOT NULL AND NOT (NEW.supplier_id <=> OLD.supplier_id) AND NOT ((SELECT p.business_id FROM suppliers_all p WHERE p.id = NEW.supplier_id) <=> NEW.business_id) THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Cross-business reference refused: supplier belongs to another business.';
    END IF;
    IF NEW.purchase_id IS NOT NULL AND NOT (NEW.purchase_id <=> OLD.purchase_id) AND NOT ((SELECT p.business_id FROM purchases_all p WHERE p.id = NEW.purchase_id) <=> NEW.business_id) THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Cross-business reference refused: purchase belongs to another business.';
    END IF;
    IF NEW.financial_account_id IS NOT NULL AND NOT (NEW.financial_account_id <=> OLD.financial_account_id) AND NOT ((SELECT p.business_id FROM financial_accounts_all p WHERE p.id = NEW.financial_account_id) <=> NEW.business_id) THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Cross-business reference refused: financial account belongs to another business.';
    END IF;
END$$


CREATE TRIGGER trg_sales_orders_biz_bi BEFORE INSERT ON sales_orders_all FOR EACH ROW
BEGIN
    IF NEW.business_id = 0 THEN
        SET NEW.business_id = @ngc_business_id;
    END IF;
    IF NEW.business_id IS NULL OR NEW.business_id = 0 THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'No active business: choose MAIN or KMB.';
    END IF;
    IF @ngc_business_id IS NOT NULL AND NEW.business_id <> @ngc_business_id THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'This record belongs to another business than the one selected.';
    END IF;
    IF NEW.distributor_id IS NOT NULL AND NOT ((SELECT p.business_id FROM distributors_all p WHERE p.id = NEW.distributor_id) <=> NEW.business_id) THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Cross-business reference refused: distributor belongs to another business.';
    END IF;
END$$


CREATE TRIGGER trg_sales_orders_biz_bu BEFORE UPDATE ON sales_orders_all FOR EACH ROW
BEGIN
    IF NOT (NEW.business_id <=> OLD.business_id) THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Records cannot be moved to another business.';
    END IF;
    IF @ngc_business_id IS NOT NULL AND OLD.business_id <> @ngc_business_id THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'This record belongs to another business than the one selected.';
    END IF;
    IF NEW.distributor_id IS NOT NULL AND NOT (NEW.distributor_id <=> OLD.distributor_id) AND NOT ((SELECT p.business_id FROM distributors_all p WHERE p.id = NEW.distributor_id) <=> NEW.business_id) THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Cross-business reference refused: distributor belongs to another business.';
    END IF;
END$$


CREATE TRIGGER trg_sales_order_items_biz_bi BEFORE INSERT ON sales_order_items_all FOR EACH ROW
BEGIN
    IF NEW.business_id = 0 THEN
        SET NEW.business_id = COALESCE((SELECT p.business_id FROM sales_orders_all p WHERE p.id = NEW.sales_order_id), @ngc_business_id);
    END IF;
    IF NEW.business_id IS NULL OR NEW.business_id = 0 THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'No active business: choose MAIN or KMB.';
    END IF;
    IF @ngc_business_id IS NOT NULL AND NEW.business_id <> @ngc_business_id THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'This record belongs to another business than the one selected.';
    END IF;
    IF NEW.sales_order_id IS NOT NULL AND NOT ((SELECT p.business_id FROM sales_orders_all p WHERE p.id = NEW.sales_order_id) <=> NEW.business_id) THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Cross-business reference refused: sales order belongs to another business.';
    END IF;
    IF NEW.product_id IS NOT NULL AND NOT ((SELECT p.business_id FROM products_all p WHERE p.id = NEW.product_id) <=> NEW.business_id) THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Cross-business reference refused: product belongs to another business.';
    END IF;
END$$


CREATE TRIGGER trg_sales_order_items_biz_bu BEFORE UPDATE ON sales_order_items_all FOR EACH ROW
BEGIN
    IF NOT (NEW.business_id <=> OLD.business_id) THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Records cannot be moved to another business.';
    END IF;
    IF @ngc_business_id IS NOT NULL AND OLD.business_id <> @ngc_business_id THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'This record belongs to another business than the one selected.';
    END IF;
    IF NEW.sales_order_id IS NOT NULL AND NOT (NEW.sales_order_id <=> OLD.sales_order_id) AND NOT ((SELECT p.business_id FROM sales_orders_all p WHERE p.id = NEW.sales_order_id) <=> NEW.business_id) THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Cross-business reference refused: sales order belongs to another business.';
    END IF;
    IF NEW.product_id IS NOT NULL AND NOT (NEW.product_id <=> OLD.product_id) AND NOT ((SELECT p.business_id FROM products_all p WHERE p.id = NEW.product_id) <=> NEW.business_id) THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Cross-business reference refused: product belongs to another business.';
    END IF;
END$$


CREATE TRIGGER trg_payments_biz_bi BEFORE INSERT ON payments_all FOR EACH ROW
BEGIN
    IF NEW.business_id = 0 THEN
        SET NEW.business_id = COALESCE((SELECT p.business_id FROM financial_accounts_all p WHERE p.id = NEW.financial_account_id), @ngc_business_id);
    END IF;
    IF NEW.business_id IS NULL OR NEW.business_id = 0 THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'No active business: choose MAIN or KMB.';
    END IF;
    IF @ngc_business_id IS NOT NULL AND NEW.business_id <> @ngc_business_id THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'This record belongs to another business than the one selected.';
    END IF;
    IF NEW.financial_account_id IS NOT NULL AND NOT ((SELECT p.business_id FROM financial_accounts_all p WHERE p.id = NEW.financial_account_id) <=> NEW.business_id) THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Cross-business reference refused: financial account belongs to another business.';
    END IF;
    IF NEW.sales_order_id IS NOT NULL AND NOT ((SELECT p.business_id FROM sales_orders_all p WHERE p.id = NEW.sales_order_id) <=> NEW.business_id) THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Cross-business reference refused: sales order belongs to another business.';
    END IF;
    IF NEW.distributor_id IS NOT NULL AND NOT ((SELECT p.business_id FROM distributors_all p WHERE p.id = NEW.distributor_id) <=> NEW.business_id) THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Cross-business reference refused: distributor belongs to another business.';
    END IF;
END$$


CREATE TRIGGER trg_payments_biz_bu BEFORE UPDATE ON payments_all FOR EACH ROW
BEGIN
    IF NOT (NEW.business_id <=> OLD.business_id) THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Records cannot be moved to another business.';
    END IF;
    IF @ngc_business_id IS NOT NULL AND OLD.business_id <> @ngc_business_id THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'This record belongs to another business than the one selected.';
    END IF;
    IF NEW.financial_account_id IS NOT NULL AND NOT (NEW.financial_account_id <=> OLD.financial_account_id) AND NOT ((SELECT p.business_id FROM financial_accounts_all p WHERE p.id = NEW.financial_account_id) <=> NEW.business_id) THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Cross-business reference refused: financial account belongs to another business.';
    END IF;
    IF NEW.sales_order_id IS NOT NULL AND NOT (NEW.sales_order_id <=> OLD.sales_order_id) AND NOT ((SELECT p.business_id FROM sales_orders_all p WHERE p.id = NEW.sales_order_id) <=> NEW.business_id) THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Cross-business reference refused: sales order belongs to another business.';
    END IF;
    IF NEW.distributor_id IS NOT NULL AND NOT (NEW.distributor_id <=> OLD.distributor_id) AND NOT ((SELECT p.business_id FROM distributors_all p WHERE p.id = NEW.distributor_id) <=> NEW.business_id) THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Cross-business reference refused: distributor belongs to another business.';
    END IF;
END$$


CREATE TRIGGER trg_funds_transactions_biz_bi BEFORE INSERT ON funds_transactions_all FOR EACH ROW
BEGIN
    IF NEW.business_id = 0 THEN
        SET NEW.business_id = COALESCE((SELECT p.business_id FROM financial_accounts_all p WHERE p.id = NEW.financial_account_id), @ngc_business_id);
    END IF;
    IF NEW.business_id IS NULL OR NEW.business_id = 0 THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'No active business: choose MAIN or KMB.';
    END IF;
    IF @ngc_business_id IS NOT NULL AND NEW.business_id <> @ngc_business_id THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'This record belongs to another business than the one selected.';
    END IF;
    IF NEW.financial_account_id IS NOT NULL AND NOT ((SELECT p.business_id FROM financial_accounts_all p WHERE p.id = NEW.financial_account_id) <=> NEW.business_id) THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Cross-business reference refused: financial account belongs to another business.';
    END IF;
    IF NEW.reverses_id IS NOT NULL AND NOT ((SELECT p.business_id FROM funds_transactions_all p WHERE p.id = NEW.reverses_id) <=> NEW.business_id) THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Cross-business reference refused: reverses belongs to another business.';
    END IF;
END$$


CREATE TRIGGER trg_funds_transactions_biz_bu BEFORE UPDATE ON funds_transactions_all FOR EACH ROW
BEGIN
    IF NOT (NEW.business_id <=> OLD.business_id) THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Records cannot be moved to another business.';
    END IF;
    IF @ngc_business_id IS NOT NULL AND OLD.business_id <> @ngc_business_id THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'This record belongs to another business than the one selected.';
    END IF;
    IF NEW.financial_account_id IS NOT NULL AND NOT (NEW.financial_account_id <=> OLD.financial_account_id) AND NOT ((SELECT p.business_id FROM financial_accounts_all p WHERE p.id = NEW.financial_account_id) <=> NEW.business_id) THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Cross-business reference refused: financial account belongs to another business.';
    END IF;
    IF NEW.reverses_id IS NOT NULL AND NOT (NEW.reverses_id <=> OLD.reverses_id) AND NOT ((SELECT p.business_id FROM funds_transactions_all p WHERE p.id = NEW.reverses_id) <=> NEW.business_id) THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Cross-business reference refused: reverses belongs to another business.';
    END IF;
END$$


CREATE TRIGGER trg_expenses_biz_bi BEFORE INSERT ON expenses_all FOR EACH ROW
BEGIN
    IF NEW.business_id = 0 THEN
        SET NEW.business_id = COALESCE((SELECT p.business_id FROM financial_accounts_all p WHERE p.id = NEW.financial_account_id), @ngc_business_id);
    END IF;
    IF NEW.business_id IS NULL OR NEW.business_id = 0 THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'No active business: choose MAIN or KMB.';
    END IF;
    IF @ngc_business_id IS NOT NULL AND NEW.business_id <> @ngc_business_id THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'This record belongs to another business than the one selected.';
    END IF;
    IF NEW.financial_account_id IS NOT NULL AND NOT ((SELECT p.business_id FROM financial_accounts_all p WHERE p.id = NEW.financial_account_id) <=> NEW.business_id) THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Cross-business reference refused: financial account belongs to another business.';
    END IF;
    IF NEW.expense_category_id IS NOT NULL AND NOT ((SELECT p.business_id FROM expense_categories_all p WHERE p.id = NEW.expense_category_id) <=> NEW.business_id) THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Cross-business reference refused: expense category belongs to another business.';
    END IF;
END$$


CREATE TRIGGER trg_expenses_biz_bu BEFORE UPDATE ON expenses_all FOR EACH ROW
BEGIN
    IF NOT (NEW.business_id <=> OLD.business_id) THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Records cannot be moved to another business.';
    END IF;
    IF @ngc_business_id IS NOT NULL AND OLD.business_id <> @ngc_business_id THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'This record belongs to another business than the one selected.';
    END IF;
    IF NEW.financial_account_id IS NOT NULL AND NOT (NEW.financial_account_id <=> OLD.financial_account_id) AND NOT ((SELECT p.business_id FROM financial_accounts_all p WHERE p.id = NEW.financial_account_id) <=> NEW.business_id) THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Cross-business reference refused: financial account belongs to another business.';
    END IF;
    IF NEW.expense_category_id IS NOT NULL AND NOT (NEW.expense_category_id <=> OLD.expense_category_id) AND NOT ((SELECT p.business_id FROM expense_categories_all p WHERE p.id = NEW.expense_category_id) <=> NEW.business_id) THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Cross-business reference refused: expense category belongs to another business.';
    END IF;
END$$


CREATE TRIGGER trg_inventory_movements_biz_bi BEFORE INSERT ON inventory_movements_all FOR EACH ROW
BEGIN
    IF NEW.business_id = 0 THEN
        SET NEW.business_id = COALESCE((SELECT p.business_id FROM products_all p WHERE p.id = NEW.product_id), @ngc_business_id);
    END IF;
    IF NEW.business_id IS NULL OR NEW.business_id = 0 THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'No active business: choose MAIN or KMB.';
    END IF;
    IF @ngc_business_id IS NOT NULL AND NEW.business_id <> @ngc_business_id THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'This record belongs to another business than the one selected.';
    END IF;
    IF NEW.product_id IS NOT NULL AND NOT ((SELECT p.business_id FROM products_all p WHERE p.id = NEW.product_id) <=> NEW.business_id) THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Cross-business reference refused: product belongs to another business.';
    END IF;
END$$


CREATE TRIGGER trg_inventory_movements_biz_bu BEFORE UPDATE ON inventory_movements_all FOR EACH ROW
BEGIN
    IF NOT (NEW.business_id <=> OLD.business_id) THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Records cannot be moved to another business.';
    END IF;
    IF @ngc_business_id IS NOT NULL AND OLD.business_id <> @ngc_business_id THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'This record belongs to another business than the one selected.';
    END IF;
    IF NEW.product_id IS NOT NULL AND NOT (NEW.product_id <=> OLD.product_id) AND NOT ((SELECT p.business_id FROM products_all p WHERE p.id = NEW.product_id) <=> NEW.business_id) THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Cross-business reference refused: product belongs to another business.';
    END IF;
END$$


CREATE TRIGGER trg_import_rows_biz_bi BEFORE INSERT ON import_rows_all FOR EACH ROW
BEGIN
    IF NEW.business_id = 0 THEN
        SET NEW.business_id = COALESCE((SELECT p.business_id FROM import_batches_all p WHERE p.id = NEW.import_batch_id), @ngc_business_id);
    END IF;
    IF NEW.business_id IS NULL OR NEW.business_id = 0 THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'No active business: choose MAIN or KMB.';
    END IF;
    IF @ngc_business_id IS NOT NULL AND NEW.business_id <> @ngc_business_id THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'This record belongs to another business than the one selected.';
    END IF;
    IF NEW.import_batch_id IS NOT NULL AND NOT ((SELECT p.business_id FROM import_batches_all p WHERE p.id = NEW.import_batch_id) <=> NEW.business_id) THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Cross-business reference refused: import batch belongs to another business.';
    END IF;
END$$


CREATE TRIGGER trg_import_rows_biz_bu BEFORE UPDATE ON import_rows_all FOR EACH ROW
BEGIN
    IF NOT (NEW.business_id <=> OLD.business_id) THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Records cannot be moved to another business.';
    END IF;
    IF @ngc_business_id IS NOT NULL AND OLD.business_id <> @ngc_business_id THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'This record belongs to another business than the one selected.';
    END IF;
    IF NEW.import_batch_id IS NOT NULL AND NOT (NEW.import_batch_id <=> OLD.import_batch_id) AND NOT ((SELECT p.business_id FROM import_batches_all p WHERE p.id = NEW.import_batch_id) <=> NEW.business_id) THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Cross-business reference refused: import batch belongs to another business.';
    END IF;
END$$


CREATE TRIGGER trg_audit_logs_biz_bi BEFORE INSERT ON audit_logs_all FOR EACH ROW
BEGIN
    IF NEW.business_id = 0 THEN
        SET NEW.business_id = @ngc_business_id;
    END IF;
END$$

DELIMITER ;

-- ---------- 5. KMB starts with an empty cash account -------------------
-- Not sample data: a sale needs an account to receive money. Its balance is
-- zero until KMB records an opening balance.
INSERT INTO financial_accounts_all (business_id, name, account_type) VALUES (2, 'Cash on Hand', 'cash');
