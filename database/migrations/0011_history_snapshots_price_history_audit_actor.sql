-- =====================================================================
-- 0011  Historical product snapshots, effective-dated price history,
--       audit actor snapshot, stock before/after on the ledger
-- =====================================================================
-- Brief, Phase 4 (scenario 4): "Historical transactions must retain their
-- original product descriptions, identifiers, prices, and costs."
--
-- Prices and costs were already frozen on every sale and purchase line.
-- The product's name, SKU, barcode, category and unit were not: receipts
-- and documents joined the live products row, so renaming a product
-- rewrote every old receipt. This migration copies those fields onto
-- each line when it is written (the services do this from now on).
--
-- Existing lines are back-filled ONCE from the product as it is now (the
-- best record available; earlier names, if any, remain in the audit
-- trail). To do that the "lines are immutable" triggers are dropped for
-- the duration of the back-fill and re-created unchanged right after.
--
-- BACK UP THE DATABASE FIRST:  php bin/backup.php
-- (bin/migrate.php does this automatically before applying migrations to
-- a database that already holds data.)
-- =====================================================================

-- ---------- 1. Snapshot columns on sale and purchase lines ------------

ALTER TABLE sales_order_items
    ADD COLUMN product_sku      VARCHAR(40)  NULL COMMENT 'SKU at the time of sale, frozen'      AFTER product_id,
    ADD COLUMN product_barcode  VARCHAR(64)  NULL COMMENT 'Barcode at the time of sale, frozen'  AFTER product_sku,
    ADD COLUMN product_name     VARCHAR(150) NULL COMMENT 'Name at the time of sale, frozen'     AFTER product_barcode,
    ADD COLUMN product_category VARCHAR(80)  NULL COMMENT 'Category at the time of sale, frozen' AFTER product_name,
    ADD COLUMN product_unit     VARCHAR(20)  NULL COMMENT 'Unit at the time of sale, frozen'     AFTER product_category;

ALTER TABLE purchase_items
    ADD COLUMN product_sku      VARCHAR(40)  NULL COMMENT 'SKU at the time of purchase, frozen'      AFTER product_id,
    ADD COLUMN product_barcode  VARCHAR(64)  NULL COMMENT 'Barcode at the time of purchase, frozen'  AFTER product_sku,
    ADD COLUMN product_name     VARCHAR(150) NULL COMMENT 'Name at the time of purchase, frozen'     AFTER product_barcode,
    ADD COLUMN product_category VARCHAR(80)  NULL COMMENT 'Category at the time of purchase, frozen' AFTER product_name,
    ADD COLUMN product_unit     VARCHAR(20)  NULL COMMENT 'Unit at the time of purchase, frozen'     AFTER product_category;

-- ---------- 2. One-time back-fill (triggers lifted, then restored) ----

DROP TRIGGER IF EXISTS trg_sales_order_items_bu;
DROP TRIGGER IF EXISTS trg_purchase_items_bu;

UPDATE sales_order_items i
  JOIN products p ON p.id = i.product_id
  LEFT JOIN product_categories c ON c.id = p.category_id
   SET i.product_sku = p.sku, i.product_barcode = p.barcode, i.product_name = p.name,
       i.product_category = c.name, i.product_unit = p.unit
 WHERE i.product_name IS NULL;

UPDATE purchase_items i
  JOIN products p ON p.id = i.product_id
  LEFT JOIN product_categories c ON c.id = p.category_id
   SET i.product_sku = p.sku, i.product_barcode = p.barcode, i.product_name = p.name,
       i.product_category = c.name, i.product_unit = p.unit
 WHERE i.product_name IS NULL;

-- The snapshot columns stay NULL-able on purpose: MariaDB 10.4 (XAMPP) checks
-- NOT NULL before BEFORE INSERT triggers run, which would break the trigger
-- below for writers that leave the snapshot out. The trigger fills it for
-- every insert, and bin/integrity.php reports any line without one.

DELIMITER $$

CREATE TRIGGER trg_sales_order_items_bu BEFORE UPDATE ON sales_order_items FOR EACH ROW
BEGIN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Sale lines cannot be changed. Void the sale instead.';
END$$

CREATE TRIGGER trg_purchase_items_bu BEFORE UPDATE ON purchase_items FOR EACH ROW
BEGIN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Purchase lines cannot be changed. Reverse the purchase instead.';
END$$

-- Any writer that leaves the snapshot out (a script, phpMyAdmin) still gets
-- one: the product as it is at the moment the line is written.
CREATE TRIGGER trg_sales_order_items_bi BEFORE INSERT ON sales_order_items FOR EACH ROW
BEGIN
    IF NEW.product_name IS NULL OR NEW.product_sku IS NULL THEN
        SET @ngc_sku = NULL, @ngc_barcode = NULL, @ngc_name = NULL, @ngc_category = NULL, @ngc_unit = NULL;
        SELECT p.sku, p.barcode, p.name, c.name, p.unit
          INTO @ngc_sku, @ngc_barcode, @ngc_name, @ngc_category, @ngc_unit
          FROM products p LEFT JOIN product_categories c ON c.id = p.category_id
         WHERE p.id = NEW.product_id;
        SET NEW.product_sku = COALESCE(NEW.product_sku, @ngc_sku),
            NEW.product_barcode = COALESCE(NEW.product_barcode, @ngc_barcode),
            NEW.product_name = COALESCE(NEW.product_name, @ngc_name),
            NEW.product_category = COALESCE(NEW.product_category, @ngc_category),
            NEW.product_unit = COALESCE(NEW.product_unit, @ngc_unit);
    END IF;
END$$

CREATE TRIGGER trg_purchase_items_bi BEFORE INSERT ON purchase_items FOR EACH ROW
BEGIN
    IF NEW.product_name IS NULL OR NEW.product_sku IS NULL THEN
        SET @ngc_sku = NULL, @ngc_barcode = NULL, @ngc_name = NULL, @ngc_category = NULL, @ngc_unit = NULL;
        SELECT p.sku, p.barcode, p.name, c.name, p.unit
          INTO @ngc_sku, @ngc_barcode, @ngc_name, @ngc_category, @ngc_unit
          FROM products p LEFT JOIN product_categories c ON c.id = p.category_id
         WHERE p.id = NEW.product_id;
        SET NEW.product_sku = COALESCE(NEW.product_sku, @ngc_sku),
            NEW.product_barcode = COALESCE(NEW.product_barcode, @ngc_barcode),
            NEW.product_name = COALESCE(NEW.product_name, @ngc_name),
            NEW.product_category = COALESCE(NEW.product_category, @ngc_category),
            NEW.product_unit = COALESCE(NEW.product_unit, @ngc_unit);
    END IF;
END$$

DELIMITER ;

-- ---------- 3. Stock before each movement, beside stock after ---------
-- Computed from the stored values, so it can never disagree with them.

ALTER TABLE inventory_movements
    ADD COLUMN balance_before INT AS (CAST(balance_after AS SIGNED) - qty_change) VIRTUAL
        COMMENT 'Stock before this movement (balance_after - qty_change)' AFTER qty_change;

-- ---------- 4. Effective-dated price and cost history ------------------

CREATE TABLE product_price_history (
    id              BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    product_id      INT UNSIGNED  NOT NULL,
    cost_price      DECIMAL(14,2) NULL,
    selling_price   DECIMAL(14,2) NULL,
    effective_from  DATETIME      NOT NULL COMMENT 'UTC; in force until the next row for the product',
    reason          VARCHAR(255)  NULL,
    changed_by      INT UNSIGNED  NULL COMMENT 'NULL = recorded by the migration or a script',
    created_at      DATETIME      NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    KEY idx_product_price_history_product (product_id, effective_from, id),
    CONSTRAINT fk_product_price_history_product FOREIGN KEY (product_id) REFERENCES products (id)
        ON DELETE RESTRICT ON UPDATE RESTRICT,
    CONSTRAINT fk_product_price_history_user FOREIGN KEY (changed_by) REFERENCES users (id)
        ON DELETE RESTRICT ON UPDATE RESTRICT,
    CONSTRAINT chk_product_price_history_cost CHECK (cost_price IS NULL OR cost_price >= 0),
    CONSTRAINT chk_product_price_history_price CHECK (selling_price IS NULL OR selling_price >= 0)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
  COMMENT='Append-only: every cost or selling price a product has had, and from when.';

INSERT INTO product_price_history (product_id, cost_price, selling_price, effective_from, reason, changed_by)
SELECT id, cost_price, selling_price, UTC_TIMESTAMP(), 'Price on record when price history started', NULL
  FROM products;

DELIMITER $$

CREATE TRIGGER trg_product_price_history_bu BEFORE UPDATE ON product_price_history FOR EACH ROW
BEGIN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Price history cannot be changed.';
END$$

CREATE TRIGGER trg_product_price_history_bd BEFORE DELETE ON product_price_history FOR EACH ROW
BEGIN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Price history cannot be deleted.';
END$$

-- The history is written by the database itself, so no way of changing a
-- price (the app, an import, phpMyAdmin) can skip it. The application may
-- set @ngc_price_reason just before the change to record why.
CREATE TRIGGER trg_products_ai_price AFTER INSERT ON products FOR EACH ROW
BEGIN
    INSERT INTO product_price_history (product_id, cost_price, selling_price, effective_from, reason, changed_by)
    VALUES (NEW.id, NEW.cost_price, NEW.selling_price, UTC_TIMESTAMP(), COALESCE(@ngc_price_reason, 'Product registered'), NEW.created_by);
END$$

CREATE TRIGGER trg_products_au_price AFTER UPDATE ON products FOR EACH ROW
BEGIN
    IF NOT (OLD.cost_price <=> NEW.cost_price) OR NOT (OLD.selling_price <=> NEW.selling_price) THEN
        INSERT INTO product_price_history (product_id, cost_price, selling_price, effective_from, reason, changed_by)
        VALUES (NEW.id, NEW.cost_price, NEW.selling_price, UTC_TIMESTAMP(), COALESCE(@ngc_price_reason, 'Price changed'), NEW.updated_by);
    END IF;
END$$

DELIMITER ;

-- ---------- 5. Who did it, as they were at the time --------------------
-- The audit trail already stores user_id. Username and role are copied
-- too, so a later rename or role change does not rewrite old entries.

ALTER TABLE audit_logs
    ADD COLUMN actor_username VARCHAR(50) NULL COMMENT 'Username at the time of the action' AFTER user_id,
    ADD COLUMN actor_role     VARCHAR(30) NULL COMMENT 'Role code at the time of the action' AFTER actor_username;
