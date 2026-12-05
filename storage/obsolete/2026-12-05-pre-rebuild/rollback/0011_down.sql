-- =====================================================================
-- Rollback for migration 0011 (cost history and distributor sales).
--
-- WARNING: this permanently removes distributor stock, distributor
-- downstream sales and their collections, the cost history, and every
-- product's distributor price. Take a full backup first (README §Backup).
-- Naturganic's own sales, purchases, stock, payments and funds are not
-- touched: 0011 never changed them.
--
--   mysql -u root -p naturganic_pos < database/rollback/0011_down.sql
--
-- Afterwards, restore the previous application files (the release before
-- this one). The new code needs these tables and will not run without them.
-- =====================================================================

DROP TRIGGER IF EXISTS trg_distributor_sale_payments_bd;
DROP TRIGGER IF EXISTS trg_distributor_sale_payments_bu;
DROP TRIGGER IF EXISTS trg_distributor_sale_items_bd;
DROP TRIGGER IF EXISTS trg_distributor_sale_items_bu;
DROP TRIGGER IF EXISTS trg_distributor_sales_bd;
DROP TRIGGER IF EXISTS trg_distributor_sales_bu;
DROP TRIGGER IF EXISTS trg_distributor_inventory_bd;
DROP TRIGGER IF EXISTS trg_distributor_inventory_bu;
DROP TRIGGER IF EXISTS trg_distributor_inventory_bi;
DROP TRIGGER IF EXISTS trg_dim_bd;
DROP TRIGGER IF EXISTS trg_dim_bu;
DROP TRIGGER IF EXISTS trg_dim_ai;
DROP TRIGGER IF EXISTS trg_dim_bi;
DROP TRIGGER IF EXISTS trg_product_cost_history_bd;
DROP TRIGGER IF EXISTS trg_product_cost_history_bu;

DROP TABLE IF EXISTS distributor_sale_payments;
DROP TABLE IF EXISTS distributor_sale_items;
DROP TABLE IF EXISTS distributor_sales;
DROP TABLE IF EXISTS distributor_inventory_movements;
DROP TABLE IF EXISTS distributor_inventory;
DROP TABLE IF EXISTS product_cost_history;

ALTER TABLE products DROP CONSTRAINT chk_products_distributor_price;
ALTER TABLE products DROP COLUMN distributor_price;

-- Permissions added with this release (role grants go with them).
DELETE rp FROM role_permissions rp JOIN permissions p ON p.id = rp.permission_id
 WHERE p.code IN ('distributor_sales.view', 'distributor_sales.manage');
DELETE FROM permissions WHERE code IN ('distributor_sales.view', 'distributor_sales.manage');

DELETE FROM schema_migrations WHERE migration = '0011_cost_history_and_distributor_sales';
