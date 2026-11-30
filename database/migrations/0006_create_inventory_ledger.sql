-- =====================================================================
-- 0006  Inventory ledger
-- =====================================================================
-- Stock is never typed in. Every change is one inventory_movements row,
-- and triggers keep products.stock_qty equal to the ledger:
--
--   BEFORE INSERT  lock the product row, compute balance_after,
--                  refuse the movement if stock would go below zero
--   AFTER INSERT   copy balance_after into products.stock_qty
--   products       refuse any stock_qty change that did not come from
--                  the ledger, and any product created with stock
--
-- The workbook's rule "Available = total purchased - total sold" becomes
-- "stock_qty = SUM(qty_change)", with adjustments and voids included.
-- =====================================================================

CREATE TABLE inventory_movements (
    id              BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    product_id      INT UNSIGNED NOT NULL,
    movement_type   ENUM(
                        'opening',
                        'purchase',
                        'purchase_reversal',
                        'sale',
                        'void_return',
                        'adjustment_in',
                        'adjustment_out'
                    ) NOT NULL,
    qty_change      INT NOT NULL COMMENT 'Positive adds stock, negative removes it',
    balance_after   INT UNSIGNED NOT NULL DEFAULT 0 COMMENT 'Set by trigger: stock after this movement',
    unit_cost       DECIMAL(14,4) NULL COMMENT 'Cost per unit carried by this movement',
    source_type     VARCHAR(40)  NULL COMMENT 'purchase_items | sales_order_items | stock_counts ...',
    source_id       BIGINT UNSIGNED NULL,
    reason          VARCHAR(255) NULL COMMENT 'Required for adjustments',
    created_by      INT UNSIGNED NOT NULL,
    created_at      DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    KEY idx_inventory_movements_product_date (product_id, created_at),
    KEY idx_inventory_movements_source (source_type, source_id),
    KEY idx_inventory_movements_type_date (movement_type, created_at),
    KEY idx_inventory_movements_created_by (created_by),
    CONSTRAINT fk_inventory_movements_product FOREIGN KEY (product_id) REFERENCES products (id)
        ON DELETE RESTRICT ON UPDATE RESTRICT,
    CONSTRAINT fk_inventory_movements_created_by FOREIGN KEY (created_by) REFERENCES users (id)
        ON DELETE RESTRICT ON UPDATE RESTRICT,
    CONSTRAINT chk_inventory_movements_sign CHECK (
        (movement_type IN ('opening','purchase','void_return','adjustment_in') AND qty_change > 0)
        OR (movement_type IN ('sale','purchase_reversal','adjustment_out') AND qty_change < 0)
    ),
    CONSTRAINT chk_inventory_movements_reason CHECK (
        movement_type NOT IN ('adjustment_in','adjustment_out','opening')
        OR (reason IS NOT NULL AND CHAR_LENGTH(TRIM(reason)) > 0)
    ),
    CONSTRAINT chk_inventory_movements_cost CHECK (unit_cost IS NULL OR unit_cost >= 0)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
  COMMENT='Append-only stock ledger. One row per stock change, with who, when and why.';

DELIMITER $$

CREATE TRIGGER trg_inventory_movements_bi
BEFORE INSERT ON inventory_movements
FOR EACH ROW
BEGIN
    DECLARE v_stock INT UNSIGNED;

    SELECT stock_qty INTO v_stock
      FROM products
     WHERE id = NEW.product_id
       FOR UPDATE;

    IF v_stock IS NULL THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Inventory movement refers to an unknown product.';
    END IF;

    IF CAST(v_stock AS SIGNED) + NEW.qty_change < 0 THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Insufficient stock: this movement would make stock negative.';
    END IF;

    SET NEW.balance_after = CAST(v_stock AS SIGNED) + NEW.qty_change;
END$$

CREATE TRIGGER trg_inventory_movements_ai
AFTER INSERT ON inventory_movements
FOR EACH ROW
BEGIN
    SET @ngc_ledger_write = 1;
    UPDATE products SET stock_qty = NEW.balance_after WHERE id = NEW.product_id;
    SET @ngc_ledger_write = NULL;
END$$

CREATE TRIGGER trg_inventory_movements_bu
BEFORE UPDATE ON inventory_movements
FOR EACH ROW
BEGIN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Inventory movements cannot be changed. Record a correcting movement instead.';
END$$

CREATE TRIGGER trg_inventory_movements_bd
BEFORE DELETE ON inventory_movements
FOR EACH ROW
BEGIN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Inventory movements cannot be deleted. Record a correcting movement instead.';
END$$

CREATE TRIGGER trg_products_bi
BEFORE INSERT ON products
FOR EACH ROW
BEGIN
    IF NEW.stock_qty <> 0 THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'New products start at zero stock. Record an opening movement to add stock.';
    END IF;
END$$

CREATE TRIGGER trg_products_bu
BEFORE UPDATE ON products
FOR EACH ROW
BEGIN
    IF NEW.stock_qty <> OLD.stock_qty AND COALESCE(@ngc_ledger_write, 0) <> 1 THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Stock can only change through an inventory movement.';
    END IF;
END$$

CREATE TRIGGER trg_products_bd
BEFORE DELETE ON products
FOR EACH ROW
BEGIN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Products cannot be deleted. Set the status to inactive instead.';
END$$

DELIMITER ;
