-- =====================================================================
-- 0011  Product cost history, distributor prices, distributor inventory
--       and distributor downstream sales
-- =====================================================================
-- 1. products.distributor_price: optional price a registered distributor
--    pays Naturganic. NULL = the distributor pays the normal selling price.
-- 2. product_cost_history: every change to a product's cost price, selling
--    price or distributor price, with old value, new value, who, when and
--    why. Append-only. Sale and purchase lines already freeze their own
--    price and cost, so this table is a record, not an input to profit.
-- 3. distributor_inventory + distributor_inventory_movements: the stock a
--    distributor holds, kept by an append-only ledger exactly like
--    Naturganic's own (inventory_movements). Stock enters ONLY when
--    Naturganic sells to the distributor (transfer_in, linked to the
--    sales_order_items row) and leaves when the distributor sells to its own
--    customers. Naturganic's stock is never touched by these tables.
-- 4. distributor_sales, distributor_sale_items, distributor_sale_payments:
--    the distributor's own sales ("downstream"). Kept apart from
--    sales_orders/payments/funds_transactions so they can never be counted
--    as Naturganic revenue or Naturganic cash.
--
-- Reversible: see database/rollback/0011_down.sql.
--
-- Safe to run again (MySQL 5.7/8, MariaDB 10.4+): every statement checks
-- before it acts. If a run is interrupted (MySQL commits each CREATE/ALTER
-- at once), running "php bin/migrate.php" again completes it without
-- duplicating anything:
--   * the new column and its CHECK are added only when missing
--     (information_schema + a prepared statement; portable to MySQL, which
--     has no ADD COLUMN IF NOT EXISTS);
--   * tables use CREATE TABLE IF NOT EXISTS;
--   * triggers are dropped and re-created (they hold no data);
--   * the three data backfills skip rows already inserted.
-- =====================================================================

-- ---------------------------------------------------------------------
-- 1. Distributor price
-- ---------------------------------------------------------------------
SET @ngc_sql := IF(
    (SELECT COUNT(*) FROM information_schema.COLUMNS
      WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'products' AND COLUMN_NAME = 'distributor_price') = 0,
    'ALTER TABLE products ADD COLUMN distributor_price DECIMAL(14,2) NULL COMMENT ''Price registered distributors pay. NULL = selling_price.'' AFTER selling_price',
    'DO 0');
PREPARE ngc_stmt FROM @ngc_sql;
EXECUTE ngc_stmt;
DEALLOCATE PREPARE ngc_stmt;

SET @ngc_sql := IF(
    (SELECT COUNT(*) FROM information_schema.TABLE_CONSTRAINTS
      WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'products' AND CONSTRAINT_NAME = 'chk_products_distributor_price') = 0,
    'ALTER TABLE products ADD CONSTRAINT chk_products_distributor_price CHECK (distributor_price IS NULL OR distributor_price >= 0)',
    'DO 0');
PREPARE ngc_stmt FROM @ngc_sql;
EXECUTE ngc_stmt;
DEALLOCATE PREPARE ngc_stmt;

-- ---------------------------------------------------------------------
-- 2. Cost and price history
-- ---------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS product_cost_history (
    id                  BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    product_id          INT UNSIGNED  NOT NULL,
    price_type          ENUM('cost_price','selling_price','distributor_price') NOT NULL,
    old_value           DECIMAL(14,2) NULL COMMENT 'NULL = was not set',
    new_value           DECIMAL(14,2) NULL COMMENT 'NULL = cleared',
    reason              VARCHAR(500)  NOT NULL,
    source              ENUM('manual','import','created','migration') NOT NULL DEFAULT 'manual',
    avg_cost_at_change  DECIMAL(14,4) NOT NULL DEFAULT 0.0000 COMMENT 'Average cost of stock on hand, which this change does NOT rewrite',
    stock_at_change     INT UNSIGNED  NOT NULL DEFAULT 0,
    changed_by          INT UNSIGNED  NULL COMMENT 'NULL only for rows recovered by the migration',
    changed_at          DATETIME      NOT NULL DEFAULT CURRENT_TIMESTAMP COMMENT 'UTC',
    PRIMARY KEY (id),
    KEY idx_product_cost_history_product (product_id, changed_at),
    KEY idx_product_cost_history_date (changed_at),
    KEY idx_product_cost_history_type (price_type, changed_at),
    KEY idx_product_cost_history_user (changed_by),
    CONSTRAINT fk_product_cost_history_product FOREIGN KEY (product_id) REFERENCES products (id)
        ON DELETE RESTRICT ON UPDATE RESTRICT,
    CONSTRAINT fk_product_cost_history_changed_by FOREIGN KEY (changed_by) REFERENCES users (id)
        ON DELETE RESTRICT ON UPDATE RESTRICT,
    CONSTRAINT chk_product_cost_history_values CHECK (
        (old_value IS NULL OR old_value >= 0) AND (new_value IS NULL OR new_value >= 0)
        AND NOT (old_value <=> new_value)
    ),
    CONSTRAINT chk_product_cost_history_reason CHECK (CHAR_LENGTH(TRIM(reason)) > 0),
    CONSTRAINT chk_product_cost_history_user CHECK (source = 'migration' OR changed_by IS NOT NULL)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
  COMMENT='Append-only history of product cost and price changes.';

-- Recover past changes from the audit trail (created and edited products).
INSERT INTO product_cost_history (product_id, price_type, old_value, new_value, reason, source, changed_by, changed_at)
SELECT x.product_id, x.price_type, x.old_value, x.new_value, x.reason, 'migration', x.user_id, x.created_at
  FROM (
    SELECT a.entity_id AS product_id, t.price_type,
           CAST(JSON_UNQUOTE(JSON_EXTRACT(a.before_json, CONCAT('$.', t.price_type))) AS DECIMAL(14,2)) AS old_value,
           CAST(JSON_UNQUOTE(JSON_EXTRACT(a.after_json,  CONCAT('$.', t.price_type))) AS DECIMAL(14,2)) AS new_value,
           CONCAT('Recovered from audit entry #', a.id, ' (', a.action, ')') AS reason,
           a.user_id, a.created_at
      FROM audit_logs a
      JOIN (SELECT 'cost_price' AS price_type UNION ALL SELECT 'selling_price') t
      JOIN products p ON p.id = a.entity_id
     WHERE a.entity_type = 'products'
       AND a.action IN ('product.created', 'product.updated')
       AND JSON_CONTAINS_PATH(a.after_json, 'one', CONCAT('$.', t.price_type))
       AND JSON_TYPE(JSON_EXTRACT(a.after_json, CONCAT('$.', t.price_type))) <> 'NULL'
  ) x
 WHERE NOT (x.old_value <=> x.new_value)
   AND NOT EXISTS (SELECT 1 FROM product_cost_history e
                    WHERE e.product_id = x.product_id AND e.price_type = x.price_type AND e.reason = x.reason)
 ORDER BY x.created_at, x.product_id;

-- Anything set outside the audited paths (seed data, direct SQL) gets one
-- starting row so the history always ends at the product's current value.
INSERT INTO product_cost_history (product_id, price_type, old_value, new_value, reason, source, avg_cost_at_change, stock_at_change, changed_by, changed_at)
SELECT p.id, t.price_type, h.new_value,
       CASE t.price_type WHEN 'cost_price' THEN p.cost_price ELSE p.selling_price END,
       'Value on record when cost history started (migration 0011)', 'migration', p.avg_cost, p.stock_qty, NULL, UTC_TIMESTAMP()
  FROM products p
  JOIN (SELECT 'cost_price' AS price_type UNION ALL SELECT 'selling_price') t
  LEFT JOIN product_cost_history h ON h.id = (
        SELECT h2.id FROM product_cost_history h2
         WHERE h2.product_id = p.id AND h2.price_type = t.price_type
         ORDER BY h2.changed_at DESC, h2.id DESC LIMIT 1)
 WHERE NOT (h.new_value <=> CASE t.price_type WHEN 'cost_price' THEN p.cost_price ELSE p.selling_price END)
   AND (h.id IS NOT NULL OR CASE t.price_type WHEN 'cost_price' THEN p.cost_price ELSE p.selling_price END IS NOT NULL);

-- ---------------------------------------------------------------------
-- 3. Distributor inventory (stock held by each distributor)
-- ---------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS distributor_inventory (
    distributor_id  INT UNSIGNED  NOT NULL,
    product_id      INT UNSIGNED  NOT NULL,
    qty             INT UNSIGNED  NOT NULL DEFAULT 0 COMMENT 'Cache of SUM(distributor_inventory_movements.qty_change); written only by the ledger trigger',
    avg_cost        DECIMAL(14,4) NOT NULL DEFAULT 0.0000 COMMENT 'Distributor''s moving average cost (what it paid Naturganic)',
    updated_at      DATETIME      NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (distributor_id, product_id),
    KEY idx_distributor_inventory_product (product_id),
    CONSTRAINT fk_distributor_inventory_distributor FOREIGN KEY (distributor_id) REFERENCES distributors (id)
        ON DELETE RESTRICT ON UPDATE RESTRICT,
    CONSTRAINT fk_distributor_inventory_product FOREIGN KEY (product_id) REFERENCES products (id)
        ON DELETE RESTRICT ON UPDATE RESTRICT,
    CONSTRAINT chk_distributor_inventory_cost CHECK (avg_cost >= 0)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
  COMMENT='Stock on hand per distributor and product. Separate from Naturganic stock.';

CREATE TABLE IF NOT EXISTS distributor_inventory_movements (
    id              BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    distributor_id  INT UNSIGNED  NOT NULL,
    product_id      INT UNSIGNED  NOT NULL,
    movement_type   ENUM('transfer_in','transfer_reversal','sale','void_return','adjustment_in','adjustment_out') NOT NULL
                    COMMENT 'transfer_in = bought from Naturganic; transfer_reversal = that Naturganic sale was voided',
    qty_change      INT           NOT NULL,
    balance_after   INT UNSIGNED  NOT NULL DEFAULT 0 COMMENT 'Set by trigger',
    unit_cost       DECIMAL(14,4) NULL COMMENT 'Cost per unit carried by this movement',
    avg_cost_after  DECIMAL(14,4) NOT NULL DEFAULT 0.0000 COMMENT 'Set by trigger',
    source_type     VARCHAR(40)   NULL COMMENT 'sales_order_items | distributor_sale_items',
    source_id       BIGINT UNSIGNED NULL,
    reason          VARCHAR(255)  NULL,
    transfer_key    VARCHAR(80)   AS (CASE WHEN movement_type IN ('transfer_in','transfer_reversal')
                                       THEN CONCAT(movement_type, ':', source_type, ':', source_id) END) STORED
                    COMMENT 'Unique: a Naturganic sale line enters (and leaves) distributor stock once',
    created_by      INT UNSIGNED  NOT NULL,
    created_at      DATETIME      NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_dim_transfer_once (transfer_key),
    KEY idx_dim_distributor_product (distributor_id, product_id, created_at),
    KEY idx_dim_source (source_type, source_id),
    KEY idx_dim_type_date (movement_type, created_at),
    KEY idx_dim_product (product_id),
    KEY idx_dim_created_by (created_by),
    CONSTRAINT fk_dim_distributor FOREIGN KEY (distributor_id) REFERENCES distributors (id)
        ON DELETE RESTRICT ON UPDATE RESTRICT,
    CONSTRAINT fk_dim_product FOREIGN KEY (product_id) REFERENCES products (id)
        ON DELETE RESTRICT ON UPDATE RESTRICT,
    CONSTRAINT fk_dim_created_by FOREIGN KEY (created_by) REFERENCES users (id)
        ON DELETE RESTRICT ON UPDATE RESTRICT,
    CONSTRAINT chk_dim_sign CHECK (
        (movement_type IN ('transfer_in','void_return','adjustment_in') AND qty_change > 0)
        OR (movement_type IN ('transfer_reversal','sale','adjustment_out') AND qty_change < 0)
    ),
    CONSTRAINT chk_dim_cost CHECK (
        (unit_cost IS NULL OR unit_cost >= 0)
        AND (movement_type NOT IN ('transfer_in','transfer_reversal','void_return','adjustment_in') OR unit_cost IS NOT NULL)
    ),
    CONSTRAINT chk_dim_source CHECK (
        movement_type IN ('adjustment_in','adjustment_out')
        OR (source_type IS NOT NULL AND source_id IS NOT NULL)
    ),
    CONSTRAINT chk_dim_reason CHECK (
        movement_type NOT IN ('adjustment_in','adjustment_out')
        OR (reason IS NOT NULL AND CHAR_LENGTH(TRIM(reason)) > 0)
    )
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
  COMMENT='Append-only stock ledger for distributor-held stock.';

-- ---------------------------------------------------------------------
-- 4. Distributor downstream sales
-- ---------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS distributor_sales (
    id               INT UNSIGNED NOT NULL AUTO_INCREMENT,
    sale_number      VARCHAR(30)  NOT NULL COMMENT 'DS-YYYYMMDD-####, separate numbering from SO-',
    distributor_id   INT UNSIGNED NOT NULL,
    customer_name    VARCHAR(150) NULL COMMENT 'NULL = walk-in customer of the distributor',
    customer_contact VARCHAR(120) NULL,
    sale_date        DATETIME     NOT NULL COMMENT 'UTC',
    subtotal         DECIMAL(14,2) NOT NULL COMMENT 'Sum of line totals (after line discounts)',
    discount         DECIMAL(14,2) NOT NULL DEFAULT 0.00 COMMENT 'Order-level discount',
    total            DECIMAL(14,2) NOT NULL,
    cost_total       DECIMAL(14,2) NOT NULL COMMENT 'Sum of line_cost (distributor cost, frozen)',
    gross_profit     DECIMAL(14,2) NOT NULL COMMENT 'total - cost_total',
    amount_paid      DECIMAL(14,2) NOT NULL DEFAULT 0.00 COMMENT 'Collected from the customer by the distributor',
    balance_due      DECIMAL(14,2) AS (total - amount_paid) STORED,
    payment_status   ENUM('unpaid','partial','paid') NOT NULL,
    status           ENUM('completed','voided') NOT NULL DEFAULT 'completed',
    seller_name      VARCHAR(120) NOT NULL COMMENT 'Who made the sale (distributor or its staff)',
    remarks          VARCHAR(500) NULL,
    idempotency_key  VARCHAR(64)  NULL,
    voided_by        INT UNSIGNED NULL,
    voided_at        DATETIME     NULL,
    void_reason      VARCHAR(500) NULL,
    encoded_by       INT UNSIGNED NOT NULL COMMENT 'Naturganic user who entered the record',
    created_at       DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at       DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_distributor_sales_number (sale_number),
    UNIQUE KEY uq_distributor_sales_idempotency (idempotency_key),
    KEY idx_distributor_sales_distributor_date (distributor_id, sale_date),
    KEY idx_distributor_sales_date_status (sale_date, status),
    KEY idx_distributor_sales_payment (payment_status, status),
    KEY idx_distributor_sales_encoded_by (encoded_by),
    CONSTRAINT fk_distributor_sales_distributor FOREIGN KEY (distributor_id) REFERENCES distributors (id)
        ON DELETE RESTRICT ON UPDATE RESTRICT,
    CONSTRAINT fk_distributor_sales_encoded_by FOREIGN KEY (encoded_by) REFERENCES users (id)
        ON DELETE RESTRICT ON UPDATE RESTRICT,
    CONSTRAINT fk_distributor_sales_voided_by FOREIGN KEY (voided_by) REFERENCES users (id)
        ON DELETE RESTRICT ON UPDATE RESTRICT,
    CONSTRAINT chk_distributor_sales_amounts CHECK (subtotal >= 0 AND discount >= 0 AND discount <= subtotal AND cost_total >= 0),
    CONSTRAINT chk_distributor_sales_total CHECK (total = subtotal - discount),
    CONSTRAINT chk_distributor_sales_profit CHECK (gross_profit = total - cost_total),
    CONSTRAINT chk_distributor_sales_paid CHECK (amount_paid >= 0 AND amount_paid <= total),
    CONSTRAINT chk_distributor_sales_payment_status CHECK (
        (payment_status = 'unpaid'  AND amount_paid = 0 AND total > 0)
        OR (payment_status = 'partial' AND amount_paid > 0 AND amount_paid < total)
        OR (payment_status = 'paid'    AND amount_paid = total)
    ),
    CONSTRAINT chk_distributor_sales_voided CHECK (
        status = 'completed'
        OR (voided_by IS NOT NULL AND voided_at IS NOT NULL AND void_reason IS NOT NULL)
    ),
    CONSTRAINT chk_distributor_sales_seller CHECK (CHAR_LENGTH(TRIM(seller_name)) > 0)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
  COMMENT='Sales a distributor makes to its own customers. NOT Naturganic revenue.';

CREATE TABLE IF NOT EXISTS distributor_sale_items (
    id                   INT UNSIGNED NOT NULL AUTO_INCREMENT,
    distributor_sale_id  INT UNSIGNED NOT NULL,
    product_id           INT UNSIGNED NOT NULL,
    qty                  INT UNSIGNED NOT NULL,
    unit_price           DECIMAL(14,2) NOT NULL COMMENT 'Distributor selling price, frozen',
    unit_cost            DECIMAL(14,4) NOT NULL COMMENT 'Distributor average cost at the time of sale, frozen',
    discount             DECIMAL(14,2) NOT NULL DEFAULT 0.00,
    line_total           DECIMAL(14,2) NOT NULL,
    line_cost            DECIMAL(14,2) NOT NULL,
    line_profit          DECIMAL(14,2) NOT NULL,
    created_at           DATETIME      NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_distributor_sale_items_product (distributor_sale_id, product_id),
    KEY idx_distributor_sale_items_product (product_id),
    CONSTRAINT fk_distributor_sale_items_sale FOREIGN KEY (distributor_sale_id) REFERENCES distributor_sales (id)
        ON DELETE RESTRICT ON UPDATE RESTRICT,
    CONSTRAINT fk_distributor_sale_items_product FOREIGN KEY (product_id) REFERENCES products (id)
        ON DELETE RESTRICT ON UPDATE RESTRICT,
    CONSTRAINT chk_distributor_sale_items_qty CHECK (qty > 0),
    CONSTRAINT chk_distributor_sale_items_price CHECK (unit_price >= 0 AND unit_cost >= 0),
    CONSTRAINT chk_distributor_sale_items_discount CHECK (discount >= 0 AND discount <= qty * unit_price),
    CONSTRAINT chk_distributor_sale_items_total CHECK (line_total = qty * unit_price - discount),
    CONSTRAINT chk_distributor_sale_items_cost CHECK (line_cost = ROUND(qty * unit_cost, 2)),
    CONSTRAINT chk_distributor_sale_items_profit CHECK (line_profit = line_total - line_cost)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
  COMMENT='Lines of a distributor downstream sale with frozen price and cost.';

CREATE TABLE IF NOT EXISTS distributor_sale_payments (
    id                   INT UNSIGNED NOT NULL AUTO_INCREMENT,
    distributor_sale_id  INT UNSIGNED NOT NULL,
    payment_date         DATETIME     NOT NULL COMMENT 'UTC',
    payment_method       ENUM('cash','gcash','bank_transfer','cheque','other') NOT NULL,
    amount               DECIMAL(14,2) NOT NULL,
    reference_no         VARCHAR(60)  NULL,
    remarks              VARCHAR(255) NULL,
    status               ENUM('posted','reversed') NOT NULL DEFAULT 'posted',
    reversed_by          INT UNSIGNED NULL,
    reversed_at          DATETIME     NULL,
    reversal_reason      VARCHAR(500) NULL,
    created_by           INT UNSIGNED NOT NULL,
    created_at           DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at           DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    KEY idx_distributor_sale_payments_sale (distributor_sale_id),
    KEY idx_distributor_sale_payments_date (payment_date),
    CONSTRAINT fk_distributor_sale_payments_sale FOREIGN KEY (distributor_sale_id) REFERENCES distributor_sales (id)
        ON DELETE RESTRICT ON UPDATE RESTRICT,
    CONSTRAINT fk_distributor_sale_payments_created_by FOREIGN KEY (created_by) REFERENCES users (id)
        ON DELETE RESTRICT ON UPDATE RESTRICT,
    CONSTRAINT fk_distributor_sale_payments_reversed_by FOREIGN KEY (reversed_by) REFERENCES users (id)
        ON DELETE RESTRICT ON UPDATE RESTRICT,
    CONSTRAINT chk_distributor_sale_payments_amount CHECK (amount > 0),
    CONSTRAINT chk_distributor_sale_payments_reference CHECK (payment_method IN ('cash','other') OR reference_no IS NOT NULL),
    CONSTRAINT chk_distributor_sale_payments_reversed CHECK (
        status = 'posted'
        OR (reversed_by IS NOT NULL AND reversed_at IS NOT NULL AND reversal_reason IS NOT NULL)
    )
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
  COMMENT='Money a distributor collected from its own customers. Never Naturganic cash.';

-- ---------------------------------------------------------------------
-- Triggers (dropped first so a repeated run re-creates them cleanly)
-- ---------------------------------------------------------------------
DROP TRIGGER IF EXISTS trg_product_cost_history_bu;
DROP TRIGGER IF EXISTS trg_product_cost_history_bd;
DROP TRIGGER IF EXISTS trg_dim_bi;
DROP TRIGGER IF EXISTS trg_dim_ai;
DROP TRIGGER IF EXISTS trg_dim_bu;
DROP TRIGGER IF EXISTS trg_dim_bd;
DROP TRIGGER IF EXISTS trg_distributor_inventory_bi;
DROP TRIGGER IF EXISTS trg_distributor_inventory_bu;
DROP TRIGGER IF EXISTS trg_distributor_inventory_bd;
DROP TRIGGER IF EXISTS trg_distributor_sales_bu;
DROP TRIGGER IF EXISTS trg_distributor_sales_bd;
DROP TRIGGER IF EXISTS trg_distributor_sale_items_bu;
DROP TRIGGER IF EXISTS trg_distributor_sale_items_bd;
DROP TRIGGER IF EXISTS trg_distributor_sale_payments_bu;
DROP TRIGGER IF EXISTS trg_distributor_sale_payments_bd;

DELIMITER $$

CREATE TRIGGER trg_product_cost_history_bu BEFORE UPDATE ON product_cost_history FOR EACH ROW
BEGIN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Cost history cannot be changed.';
END$$

CREATE TRIGGER trg_product_cost_history_bd BEFORE DELETE ON product_cost_history FOR EACH ROW
BEGIN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Cost history cannot be deleted.';
END$$

-- Distributor stock ledger: computes the balance and the moving average,
-- refuses negative stock, and is the only writer of distributor_inventory.
CREATE TRIGGER trg_dim_bi BEFORE INSERT ON distributor_inventory_movements FOR EACH ROW
BEGIN
    DECLARE v_qty INT UNSIGNED;
    DECLARE v_avg DECIMAL(14,4);
    DECLARE v_remaining INT;
    DECLARE v_dtype VARCHAR(20);

    SELECT distributor_type INTO v_dtype FROM distributors WHERE id = NEW.distributor_id;
    IF v_dtype IS NULL THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Distributor stock movement refers to an unknown distributor.';
    END IF;
    IF v_dtype <> 'distributor' THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Only registered distributors hold distributor stock.';
    END IF;

    SET @ngc_dist_ledger_write = 1;
    INSERT INTO distributor_inventory (distributor_id, product_id, qty, avg_cost)
    VALUES (NEW.distributor_id, NEW.product_id, 0, 0)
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

CREATE TRIGGER trg_dim_ai AFTER INSERT ON distributor_inventory_movements FOR EACH ROW
BEGIN
    SET @ngc_dist_ledger_write = 1;
    UPDATE distributor_inventory
       SET qty = NEW.balance_after, avg_cost = NEW.avg_cost_after
     WHERE distributor_id = NEW.distributor_id AND product_id = NEW.product_id;
    SET @ngc_dist_ledger_write = NULL;
END$$

CREATE TRIGGER trg_dim_bu BEFORE UPDATE ON distributor_inventory_movements FOR EACH ROW
BEGIN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Distributor stock movements cannot be changed. Record a correcting movement instead.';
END$$

CREATE TRIGGER trg_dim_bd BEFORE DELETE ON distributor_inventory_movements FOR EACH ROW
BEGIN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Distributor stock movements cannot be deleted. Record a correcting movement instead.';
END$$

CREATE TRIGGER trg_distributor_inventory_bi BEFORE INSERT ON distributor_inventory FOR EACH ROW
BEGIN
    IF COALESCE(@ngc_dist_ledger_write, 0) <> 1 OR NEW.qty <> 0 THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Distributor stock can only change through a distributor stock movement.';
    END IF;
END$$

CREATE TRIGGER trg_distributor_inventory_bu BEFORE UPDATE ON distributor_inventory FOR EACH ROW
BEGIN
    IF COALESCE(@ngc_dist_ledger_write, 0) <> 1 THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Distributor stock can only change through a distributor stock movement.';
    END IF;
END$$

CREATE TRIGGER trg_distributor_inventory_bd BEFORE DELETE ON distributor_inventory FOR EACH ROW
BEGIN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Distributor stock rows cannot be deleted.';
END$$

-- Downstream sales: header frozen except payment progress and voiding.
CREATE TRIGGER trg_distributor_sales_bu BEFORE UPDATE ON distributor_sales FOR EACH ROW
BEGIN
    IF NOT (NEW.sale_number <=> OLD.sale_number
        AND NEW.distributor_id <=> OLD.distributor_id
        AND NEW.sale_date <=> OLD.sale_date
        AND NEW.subtotal <=> OLD.subtotal
        AND NEW.discount <=> OLD.discount
        AND NEW.total <=> OLD.total
        AND NEW.cost_total <=> OLD.cost_total
        AND NEW.gross_profit <=> OLD.gross_profit
        AND NEW.seller_name <=> OLD.seller_name
        AND NEW.encoded_by <=> OLD.encoded_by
        AND NEW.idempotency_key <=> OLD.idempotency_key) THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'A recorded distributor sale cannot be changed. Void it instead.';
    END IF;
    IF OLD.status = 'voided' AND NOT (NEW.status <=> OLD.status AND NEW.amount_paid <=> OLD.amount_paid) THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'A voided distributor sale cannot be changed.';
    END IF;
END$$

CREATE TRIGGER trg_distributor_sales_bd BEFORE DELETE ON distributor_sales FOR EACH ROW
BEGIN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Distributor sales cannot be deleted. Void the sale instead.';
END$$

CREATE TRIGGER trg_distributor_sale_items_bu BEFORE UPDATE ON distributor_sale_items FOR EACH ROW
BEGIN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Distributor sale lines cannot be changed. Void the sale instead.';
END$$

CREATE TRIGGER trg_distributor_sale_items_bd BEFORE DELETE ON distributor_sale_items FOR EACH ROW
BEGIN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Distributor sale lines cannot be deleted. Void the sale instead.';
END$$

CREATE TRIGGER trg_distributor_sale_payments_bu BEFORE UPDATE ON distributor_sale_payments FOR EACH ROW
BEGIN
    IF NOT (NEW.distributor_sale_id <=> OLD.distributor_sale_id
        AND NEW.payment_date <=> OLD.payment_date
        AND NEW.payment_method <=> OLD.payment_method
        AND NEW.amount <=> OLD.amount
        AND NEW.reference_no <=> OLD.reference_no) THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'A posted collection cannot be changed. Reverse it instead.';
    END IF;
    IF OLD.status = 'reversed' AND NEW.status <> 'reversed' THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'A reversed collection cannot be reopened.';
    END IF;
END$$

CREATE TRIGGER trg_distributor_sale_payments_bd BEFORE DELETE ON distributor_sale_payments FOR EACH ROW
BEGIN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Collections cannot be deleted. Reverse them instead.';
END$$

DELIMITER ;

-- ---------------------------------------------------------------------
-- Backfill: stock that distributors already bought from Naturganic.
-- Each completed (not voided) sale line to a registered distributor becomes
-- one transfer_in at the net price the distributor paid per unit (line and
-- order discounts included), in the order the sales happened.
-- Uses the first Admin (or the sale's own creator) as the recorder.
-- ---------------------------------------------------------------------
INSERT INTO distributor_inventory_movements
    (distributor_id, product_id, movement_type, qty_change, unit_cost, source_type, source_id, reason, created_by, created_at)
SELECT o.distributor_id, i.product_id, 'transfer_in', i.qty,
       ROUND((i.line_total - CASE WHEN o.subtotal > 0 THEN o.order_discount * i.line_total / o.subtotal ELSE 0 END) / i.qty, 4),
       'sales_order_items', i.id,
       CONCAT('Bought from Naturganic on ', o.order_number, ' (migration 0011)'),
       o.created_by, o.order_date
  FROM sales_order_items i
  JOIN sales_orders o ON o.id = i.sales_order_id
  JOIN distributors d ON d.id = o.distributor_id
 WHERE o.status = 'completed' AND d.distributor_type = 'distributor'
   AND NOT EXISTS (SELECT 1 FROM distributor_inventory_movements x
                    WHERE x.source_type = 'sales_order_items' AND x.source_id = i.id AND x.movement_type = 'transfer_in')
 ORDER BY o.order_date, o.id, i.id;
