-- =====================================================================
-- 0012  Record price changes made outside the application
-- =====================================================================
-- The application records every cost, selling and distributor price change
-- in product_cost_history (0011). A change typed directly into the database
-- (phpMyAdmin, a script) bypassed that record, so the history could end at
-- the wrong price. This trigger records such changes too, as source
-- 'database' (no application user; the database account is kept in the
-- reason). The application marks its own updates (@ngc_price_change_logged)
-- so nothing is recorded twice.
--
-- Also records, once, any difference that already exists between a
-- product's prices and the end of its history.
--
-- Safe to run again; reversible: database/rollback/0012_down.sql.
-- =====================================================================

ALTER TABLE product_cost_history
    MODIFY source ENUM('manual','import','created','migration','database') NOT NULL DEFAULT 'manual'
        COMMENT 'database = changed directly in the database, not through the application';

SET @ngc_sql := IF(
    (SELECT COUNT(*) FROM information_schema.TABLE_CONSTRAINTS
      WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'product_cost_history' AND CONSTRAINT_NAME = 'chk_product_cost_history_user') > 0,
    'ALTER TABLE product_cost_history DROP CONSTRAINT chk_product_cost_history_user',
    'DO 0');
PREPARE ngc_stmt FROM @ngc_sql;
EXECUTE ngc_stmt;
DEALLOCATE PREPARE ngc_stmt;

ALTER TABLE product_cost_history
    ADD CONSTRAINT chk_product_cost_history_user CHECK (source IN ('migration', 'database') OR changed_by IS NOT NULL);

-- Existing differences (current price ≠ last recorded value), recorded once.
INSERT INTO product_cost_history (product_id, price_type, old_value, new_value, reason, source, avg_cost_at_change, stock_at_change, changed_by, changed_at)
SELECT p.id, t.price_type, h.new_value,
       CASE t.price_type WHEN 'cost_price' THEN p.cost_price WHEN 'selling_price' THEN p.selling_price ELSE p.distributor_price END,
       'Value found when direct database changes started to be recorded (migration 0012)', 'database', p.avg_cost, p.stock_qty, NULL, UTC_TIMESTAMP()
  FROM products p
  JOIN (SELECT 'cost_price' AS price_type UNION ALL SELECT 'selling_price' UNION ALL SELECT 'distributor_price') t
  LEFT JOIN product_cost_history h ON h.id = (
        SELECT h2.id FROM product_cost_history h2
         WHERE h2.product_id = p.id AND h2.price_type = t.price_type
         ORDER BY h2.changed_at DESC, h2.id DESC LIMIT 1)
 WHERE NOT (h.new_value <=> CASE t.price_type WHEN 'cost_price' THEN p.cost_price WHEN 'selling_price' THEN p.selling_price ELSE p.distributor_price END)
   AND (h.id IS NOT NULL OR CASE t.price_type WHEN 'cost_price' THEN p.cost_price WHEN 'selling_price' THEN p.selling_price ELSE p.distributor_price END IS NOT NULL);

DROP TRIGGER IF EXISTS trg_products_price_history_au;

DELIMITER $$

CREATE TRIGGER trg_products_price_history_au AFTER UPDATE ON products FOR EACH ROW
BEGIN
    IF COALESCE(@ngc_price_change_logged, 0) <> 1 THEN
        IF NOT (OLD.cost_price <=> NEW.cost_price) THEN
            INSERT INTO product_cost_history (product_id, price_type, old_value, new_value, reason, source, avg_cost_at_change, stock_at_change, changed_by, changed_at)
            VALUES (NEW.id, 'cost_price', OLD.cost_price, NEW.cost_price,
                    LEFT(CONCAT('Changed directly in the database by ', USER(), ', not through the application'), 500),
                    'database', OLD.avg_cost, OLD.stock_qty, NULL, UTC_TIMESTAMP());
        END IF;
        IF NOT (OLD.selling_price <=> NEW.selling_price) THEN
            INSERT INTO product_cost_history (product_id, price_type, old_value, new_value, reason, source, avg_cost_at_change, stock_at_change, changed_by, changed_at)
            VALUES (NEW.id, 'selling_price', OLD.selling_price, NEW.selling_price,
                    LEFT(CONCAT('Changed directly in the database by ', USER(), ', not through the application'), 500),
                    'database', OLD.avg_cost, OLD.stock_qty, NULL, UTC_TIMESTAMP());
        END IF;
        IF NOT (OLD.distributor_price <=> NEW.distributor_price) THEN
            INSERT INTO product_cost_history (product_id, price_type, old_value, new_value, reason, source, avg_cost_at_change, stock_at_change, changed_by, changed_at)
            VALUES (NEW.id, 'distributor_price', OLD.distributor_price, NEW.distributor_price,
                    LEFT(CONCAT('Changed directly in the database by ', USER(), ', not through the application'), 500),
                    'database', OLD.avg_cost, OLD.stock_qty, NULL, UTC_TIMESTAMP());
        END IF;
    END IF;
END$$

DELIMITER ;
