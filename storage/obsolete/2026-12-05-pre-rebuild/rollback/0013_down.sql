-- =====================================================================
-- Rollback for migration 0013 (KMB and Naturganic business separation).
--
-- Only possible while KMB has no records of its own: the script stops
-- with an error (and changes nothing) if any KMB product, sale, purchase,
-- distributor, expense, fund transaction, etc. exists, or any user is
-- assigned to KMB. Once KMB is in use, restore the backup taken before
-- the update instead.
--
-- Naturganic records are not changed: only the business_id columns,
-- the KMB rows created by 0013 (KMB's empty Cash on Hand account and its
-- settings) and the businesses tables are removed.
--
--   mysql -u root -p naturganic_pos < database/rollback/0013_down.sql
--
-- Afterwards, restore the previous application files.
-- =====================================================================

SET NAMES utf8mb4 COLLATE utf8mb4_unicode_ci;
SET SESSION sql_mode = 'STRICT_ALL_TABLES,NO_ZERO_IN_DATE,NO_ZERO_DATE,ERROR_FOR_DIVISION_BY_ZERO,NO_ENGINE_SUBSTITUTION';

DROP PROCEDURE IF EXISTS ngc_0013_down_check;
DELIMITER $$
CREATE PROCEDURE ngc_0013_down_check()
BEGIN
    DECLARE v_kmb INT DEFAULT 0;
    SET v_kmb = v_kmb + (SELECT COUNT(*) FROM product_categories WHERE business_id <> 1);
    SET v_kmb = v_kmb + (SELECT COUNT(*) FROM suppliers WHERE business_id <> 1);
    SET v_kmb = v_kmb + (SELECT COUNT(*) FROM products WHERE business_id <> 1);
    SET v_kmb = v_kmb + (SELECT COUNT(*) FROM distributors WHERE business_id <> 1);
    SET v_kmb = v_kmb + (SELECT COUNT(*) FROM financial_accounts WHERE business_id <> 1 AND name <> 'Cash on Hand');
    SET v_kmb = v_kmb + (SELECT COUNT(*) FROM expense_categories WHERE business_id <> 1);
    SET v_kmb = v_kmb + (SELECT COUNT(*) FROM purchases WHERE business_id <> 1);
    SET v_kmb = v_kmb + (SELECT COUNT(*) FROM purchase_items WHERE business_id <> 1);
    SET v_kmb = v_kmb + (SELECT COUNT(*) FROM sales_orders WHERE business_id <> 1);
    SET v_kmb = v_kmb + (SELECT COUNT(*) FROM sales_order_items WHERE business_id <> 1);
    SET v_kmb = v_kmb + (SELECT COUNT(*) FROM payments WHERE business_id <> 1);
    SET v_kmb = v_kmb + (SELECT COUNT(*) FROM inventory_movements WHERE business_id <> 1);
    SET v_kmb = v_kmb + (SELECT COUNT(*) FROM product_cost_history WHERE business_id <> 1);
    SET v_kmb = v_kmb + (SELECT COUNT(*) FROM distributor_inventory WHERE business_id <> 1);
    SET v_kmb = v_kmb + (SELECT COUNT(*) FROM distributor_inventory_movements WHERE business_id <> 1);
    SET v_kmb = v_kmb + (SELECT COUNT(*) FROM distributor_sales WHERE business_id <> 1);
    SET v_kmb = v_kmb + (SELECT COUNT(*) FROM distributor_sale_items WHERE business_id <> 1);
    SET v_kmb = v_kmb + (SELECT COUNT(*) FROM distributor_sale_payments WHERE business_id <> 1);
    SET v_kmb = v_kmb + (SELECT COUNT(*) FROM expenses WHERE business_id <> 1);
    SET v_kmb = v_kmb + (SELECT COUNT(*) FROM funds_transactions WHERE business_id <> 1);
    SET v_kmb = v_kmb + (SELECT COUNT(*) FROM supplier_payments WHERE business_id <> 1);
    SET v_kmb = v_kmb + (SELECT COUNT(*) FROM import_batches WHERE business_id <> 1);
    SET v_kmb = v_kmb + (SELECT COUNT(*) FROM import_rows WHERE business_id <> 1);
    SET v_kmb = v_kmb + (SELECT COUNT(*) FROM users WHERE business_id <> 1);
    IF v_kmb > 0 THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'KMB already has records: rollback refused. Restore the backup taken before the update instead.';
    END IF;
END$$
DELIMITER ;
CALL ngc_0013_down_check();
DROP PROCEDURE IF EXISTS ngc_0013_down_check;

-- KMB's empty Cash on Hand account (no transactions: checked above). Accounts are normally
-- protected from deletion (0009); the protection is lifted for this one row and put back.
DROP TRIGGER IF EXISTS trg_financial_accounts_bd;
DELETE FROM financial_accounts WHERE business_id <> 1;
DELIMITER $$
CREATE TRIGGER trg_financial_accounts_bd BEFORE DELETE ON financial_accounts FOR EACH ROW
BEGIN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Financial accounts cannot be deleted. Deactivate the account instead.';
END$$
DELIMITER ;

DROP TRIGGER IF EXISTS trg_businesses_bd;
DROP TRIGGER IF EXISTS trg_businesses_bu;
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
DROP TRIGGER IF EXISTS trg_dim_bi;
DROP TRIGGER IF EXISTS trg_products_price_history_au;

-- 1. Composite foreign keys
SET @ngc_sql := IF((SELECT COUNT(*) FROM information_schema.TABLE_CONSTRAINTS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'products' AND CONSTRAINT_NAME = 'fk_prod_biz_category' AND CONSTRAINT_TYPE = 'FOREIGN KEY') > 0, 'ALTER TABLE products DROP FOREIGN KEY fk_prod_biz_category', 'DO 0');
PREPARE ngc_stmt FROM @ngc_sql; EXECUTE ngc_stmt; DEALLOCATE PREPARE ngc_stmt;
SET @ngc_sql := IF((SELECT COUNT(*) FROM information_schema.TABLE_CONSTRAINTS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'products' AND CONSTRAINT_NAME = 'fk_prod_biz_supplier' AND CONSTRAINT_TYPE = 'FOREIGN KEY') > 0, 'ALTER TABLE products DROP FOREIGN KEY fk_prod_biz_supplier', 'DO 0');
PREPARE ngc_stmt FROM @ngc_sql; EXECUTE ngc_stmt; DEALLOCATE PREPARE ngc_stmt;
SET @ngc_sql := IF((SELECT COUNT(*) FROM information_schema.TABLE_CONSTRAINTS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'purchases' AND CONSTRAINT_NAME = 'fk_pur_biz_supplier' AND CONSTRAINT_TYPE = 'FOREIGN KEY') > 0, 'ALTER TABLE purchases DROP FOREIGN KEY fk_pur_biz_supplier', 'DO 0');
PREPARE ngc_stmt FROM @ngc_sql; EXECUTE ngc_stmt; DEALLOCATE PREPARE ngc_stmt;
SET @ngc_sql := IF((SELECT COUNT(*) FROM information_schema.TABLE_CONSTRAINTS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'purchase_items' AND CONSTRAINT_NAME = 'fk_puri_biz_purchase' AND CONSTRAINT_TYPE = 'FOREIGN KEY') > 0, 'ALTER TABLE purchase_items DROP FOREIGN KEY fk_puri_biz_purchase', 'DO 0');
PREPARE ngc_stmt FROM @ngc_sql; EXECUTE ngc_stmt; DEALLOCATE PREPARE ngc_stmt;
SET @ngc_sql := IF((SELECT COUNT(*) FROM information_schema.TABLE_CONSTRAINTS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'purchase_items' AND CONSTRAINT_NAME = 'fk_puri_biz_product' AND CONSTRAINT_TYPE = 'FOREIGN KEY') > 0, 'ALTER TABLE purchase_items DROP FOREIGN KEY fk_puri_biz_product', 'DO 0');
PREPARE ngc_stmt FROM @ngc_sql; EXECUTE ngc_stmt; DEALLOCATE PREPARE ngc_stmt;
SET @ngc_sql := IF((SELECT COUNT(*) FROM information_schema.TABLE_CONSTRAINTS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'sales_orders' AND CONSTRAINT_NAME = 'fk_so_biz_distributor' AND CONSTRAINT_TYPE = 'FOREIGN KEY') > 0, 'ALTER TABLE sales_orders DROP FOREIGN KEY fk_so_biz_distributor', 'DO 0');
PREPARE ngc_stmt FROM @ngc_sql; EXECUTE ngc_stmt; DEALLOCATE PREPARE ngc_stmt;
SET @ngc_sql := IF((SELECT COUNT(*) FROM information_schema.TABLE_CONSTRAINTS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'sales_order_items' AND CONSTRAINT_NAME = 'fk_soi_biz_sales_order' AND CONSTRAINT_TYPE = 'FOREIGN KEY') > 0, 'ALTER TABLE sales_order_items DROP FOREIGN KEY fk_soi_biz_sales_order', 'DO 0');
PREPARE ngc_stmt FROM @ngc_sql; EXECUTE ngc_stmt; DEALLOCATE PREPARE ngc_stmt;
SET @ngc_sql := IF((SELECT COUNT(*) FROM information_schema.TABLE_CONSTRAINTS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'sales_order_items' AND CONSTRAINT_NAME = 'fk_soi_biz_product' AND CONSTRAINT_TYPE = 'FOREIGN KEY') > 0, 'ALTER TABLE sales_order_items DROP FOREIGN KEY fk_soi_biz_product', 'DO 0');
PREPARE ngc_stmt FROM @ngc_sql; EXECUTE ngc_stmt; DEALLOCATE PREPARE ngc_stmt;
SET @ngc_sql := IF((SELECT COUNT(*) FROM information_schema.TABLE_CONSTRAINTS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'payments' AND CONSTRAINT_NAME = 'fk_pay_biz_sales_order' AND CONSTRAINT_TYPE = 'FOREIGN KEY') > 0, 'ALTER TABLE payments DROP FOREIGN KEY fk_pay_biz_sales_order', 'DO 0');
PREPARE ngc_stmt FROM @ngc_sql; EXECUTE ngc_stmt; DEALLOCATE PREPARE ngc_stmt;
SET @ngc_sql := IF((SELECT COUNT(*) FROM information_schema.TABLE_CONSTRAINTS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'payments' AND CONSTRAINT_NAME = 'fk_pay_biz_distributor' AND CONSTRAINT_TYPE = 'FOREIGN KEY') > 0, 'ALTER TABLE payments DROP FOREIGN KEY fk_pay_biz_distributor', 'DO 0');
PREPARE ngc_stmt FROM @ngc_sql; EXECUTE ngc_stmt; DEALLOCATE PREPARE ngc_stmt;
SET @ngc_sql := IF((SELECT COUNT(*) FROM information_schema.TABLE_CONSTRAINTS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'payments' AND CONSTRAINT_NAME = 'fk_pay_biz_financial_account' AND CONSTRAINT_TYPE = 'FOREIGN KEY') > 0, 'ALTER TABLE payments DROP FOREIGN KEY fk_pay_biz_financial_account', 'DO 0');
PREPARE ngc_stmt FROM @ngc_sql; EXECUTE ngc_stmt; DEALLOCATE PREPARE ngc_stmt;
SET @ngc_sql := IF((SELECT COUNT(*) FROM information_schema.TABLE_CONSTRAINTS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'inventory_movements' AND CONSTRAINT_NAME = 'fk_im_biz_product' AND CONSTRAINT_TYPE = 'FOREIGN KEY') > 0, 'ALTER TABLE inventory_movements DROP FOREIGN KEY fk_im_biz_product', 'DO 0');
PREPARE ngc_stmt FROM @ngc_sql; EXECUTE ngc_stmt; DEALLOCATE PREPARE ngc_stmt;
SET @ngc_sql := IF((SELECT COUNT(*) FROM information_schema.TABLE_CONSTRAINTS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'product_cost_history' AND CONSTRAINT_NAME = 'fk_pch_biz_product' AND CONSTRAINT_TYPE = 'FOREIGN KEY') > 0, 'ALTER TABLE product_cost_history DROP FOREIGN KEY fk_pch_biz_product', 'DO 0');
PREPARE ngc_stmt FROM @ngc_sql; EXECUTE ngc_stmt; DEALLOCATE PREPARE ngc_stmt;
SET @ngc_sql := IF((SELECT COUNT(*) FROM information_schema.TABLE_CONSTRAINTS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'distributor_inventory' AND CONSTRAINT_NAME = 'fk_dinv_biz_distributor' AND CONSTRAINT_TYPE = 'FOREIGN KEY') > 0, 'ALTER TABLE distributor_inventory DROP FOREIGN KEY fk_dinv_biz_distributor', 'DO 0');
PREPARE ngc_stmt FROM @ngc_sql; EXECUTE ngc_stmt; DEALLOCATE PREPARE ngc_stmt;
SET @ngc_sql := IF((SELECT COUNT(*) FROM information_schema.TABLE_CONSTRAINTS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'distributor_inventory' AND CONSTRAINT_NAME = 'fk_dinv_biz_product' AND CONSTRAINT_TYPE = 'FOREIGN KEY') > 0, 'ALTER TABLE distributor_inventory DROP FOREIGN KEY fk_dinv_biz_product', 'DO 0');
PREPARE ngc_stmt FROM @ngc_sql; EXECUTE ngc_stmt; DEALLOCATE PREPARE ngc_stmt;
SET @ngc_sql := IF((SELECT COUNT(*) FROM information_schema.TABLE_CONSTRAINTS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'distributor_inventory_movements' AND CONSTRAINT_NAME = 'fk_dim_biz_distributor' AND CONSTRAINT_TYPE = 'FOREIGN KEY') > 0, 'ALTER TABLE distributor_inventory_movements DROP FOREIGN KEY fk_dim_biz_distributor', 'DO 0');
PREPARE ngc_stmt FROM @ngc_sql; EXECUTE ngc_stmt; DEALLOCATE PREPARE ngc_stmt;
SET @ngc_sql := IF((SELECT COUNT(*) FROM information_schema.TABLE_CONSTRAINTS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'distributor_inventory_movements' AND CONSTRAINT_NAME = 'fk_dim_biz_product' AND CONSTRAINT_TYPE = 'FOREIGN KEY') > 0, 'ALTER TABLE distributor_inventory_movements DROP FOREIGN KEY fk_dim_biz_product', 'DO 0');
PREPARE ngc_stmt FROM @ngc_sql; EXECUTE ngc_stmt; DEALLOCATE PREPARE ngc_stmt;
SET @ngc_sql := IF((SELECT COUNT(*) FROM information_schema.TABLE_CONSTRAINTS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'distributor_sales' AND CONSTRAINT_NAME = 'fk_ds_biz_distributor' AND CONSTRAINT_TYPE = 'FOREIGN KEY') > 0, 'ALTER TABLE distributor_sales DROP FOREIGN KEY fk_ds_biz_distributor', 'DO 0');
PREPARE ngc_stmt FROM @ngc_sql; EXECUTE ngc_stmt; DEALLOCATE PREPARE ngc_stmt;
SET @ngc_sql := IF((SELECT COUNT(*) FROM information_schema.TABLE_CONSTRAINTS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'distributor_sale_items' AND CONSTRAINT_NAME = 'fk_dsi_biz_distributor_sale' AND CONSTRAINT_TYPE = 'FOREIGN KEY') > 0, 'ALTER TABLE distributor_sale_items DROP FOREIGN KEY fk_dsi_biz_distributor_sale', 'DO 0');
PREPARE ngc_stmt FROM @ngc_sql; EXECUTE ngc_stmt; DEALLOCATE PREPARE ngc_stmt;
SET @ngc_sql := IF((SELECT COUNT(*) FROM information_schema.TABLE_CONSTRAINTS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'distributor_sale_items' AND CONSTRAINT_NAME = 'fk_dsi_biz_product' AND CONSTRAINT_TYPE = 'FOREIGN KEY') > 0, 'ALTER TABLE distributor_sale_items DROP FOREIGN KEY fk_dsi_biz_product', 'DO 0');
PREPARE ngc_stmt FROM @ngc_sql; EXECUTE ngc_stmt; DEALLOCATE PREPARE ngc_stmt;
SET @ngc_sql := IF((SELECT COUNT(*) FROM information_schema.TABLE_CONSTRAINTS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'distributor_sale_payments' AND CONSTRAINT_NAME = 'fk_dsp_biz_distributor_sale' AND CONSTRAINT_TYPE = 'FOREIGN KEY') > 0, 'ALTER TABLE distributor_sale_payments DROP FOREIGN KEY fk_dsp_biz_distributor_sale', 'DO 0');
PREPARE ngc_stmt FROM @ngc_sql; EXECUTE ngc_stmt; DEALLOCATE PREPARE ngc_stmt;
SET @ngc_sql := IF((SELECT COUNT(*) FROM information_schema.TABLE_CONSTRAINTS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'expenses' AND CONSTRAINT_NAME = 'fk_exp_biz_expense_category' AND CONSTRAINT_TYPE = 'FOREIGN KEY') > 0, 'ALTER TABLE expenses DROP FOREIGN KEY fk_exp_biz_expense_category', 'DO 0');
PREPARE ngc_stmt FROM @ngc_sql; EXECUTE ngc_stmt; DEALLOCATE PREPARE ngc_stmt;
SET @ngc_sql := IF((SELECT COUNT(*) FROM information_schema.TABLE_CONSTRAINTS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'expenses' AND CONSTRAINT_NAME = 'fk_exp_biz_financial_account' AND CONSTRAINT_TYPE = 'FOREIGN KEY') > 0, 'ALTER TABLE expenses DROP FOREIGN KEY fk_exp_biz_financial_account', 'DO 0');
PREPARE ngc_stmt FROM @ngc_sql; EXECUTE ngc_stmt; DEALLOCATE PREPARE ngc_stmt;
SET @ngc_sql := IF((SELECT COUNT(*) FROM information_schema.TABLE_CONSTRAINTS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'funds_transactions' AND CONSTRAINT_NAME = 'fk_ft_biz_financial_account' AND CONSTRAINT_TYPE = 'FOREIGN KEY') > 0, 'ALTER TABLE funds_transactions DROP FOREIGN KEY fk_ft_biz_financial_account', 'DO 0');
PREPARE ngc_stmt FROM @ngc_sql; EXECUTE ngc_stmt; DEALLOCATE PREPARE ngc_stmt;
SET @ngc_sql := IF((SELECT COUNT(*) FROM information_schema.TABLE_CONSTRAINTS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'funds_transactions' AND CONSTRAINT_NAME = 'fk_ft_biz_reverses' AND CONSTRAINT_TYPE = 'FOREIGN KEY') > 0, 'ALTER TABLE funds_transactions DROP FOREIGN KEY fk_ft_biz_reverses', 'DO 0');
PREPARE ngc_stmt FROM @ngc_sql; EXECUTE ngc_stmt; DEALLOCATE PREPARE ngc_stmt;
SET @ngc_sql := IF((SELECT COUNT(*) FROM information_schema.TABLE_CONSTRAINTS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'supplier_payments' AND CONSTRAINT_NAME = 'fk_sp_biz_supplier' AND CONSTRAINT_TYPE = 'FOREIGN KEY') > 0, 'ALTER TABLE supplier_payments DROP FOREIGN KEY fk_sp_biz_supplier', 'DO 0');
PREPARE ngc_stmt FROM @ngc_sql; EXECUTE ngc_stmt; DEALLOCATE PREPARE ngc_stmt;
SET @ngc_sql := IF((SELECT COUNT(*) FROM information_schema.TABLE_CONSTRAINTS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'supplier_payments' AND CONSTRAINT_NAME = 'fk_sp_biz_purchase' AND CONSTRAINT_TYPE = 'FOREIGN KEY') > 0, 'ALTER TABLE supplier_payments DROP FOREIGN KEY fk_sp_biz_purchase', 'DO 0');
PREPARE ngc_stmt FROM @ngc_sql; EXECUTE ngc_stmt; DEALLOCATE PREPARE ngc_stmt;
SET @ngc_sql := IF((SELECT COUNT(*) FROM information_schema.TABLE_CONSTRAINTS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'supplier_payments' AND CONSTRAINT_NAME = 'fk_sp_biz_financial_account' AND CONSTRAINT_TYPE = 'FOREIGN KEY') > 0, 'ALTER TABLE supplier_payments DROP FOREIGN KEY fk_sp_biz_financial_account', 'DO 0');
PREPARE ngc_stmt FROM @ngc_sql; EXECUTE ngc_stmt; DEALLOCATE PREPARE ngc_stmt;
SET @ngc_sql := IF((SELECT COUNT(*) FROM information_schema.TABLE_CONSTRAINTS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'import_rows' AND CONSTRAINT_NAME = 'fk_ir_biz_import_batch' AND CONSTRAINT_TYPE = 'FOREIGN KEY') > 0, 'ALTER TABLE import_rows DROP FOREIGN KEY fk_ir_biz_import_batch', 'DO 0');
PREPARE ngc_stmt FROM @ngc_sql; EXECUTE ngc_stmt; DEALLOCATE PREPARE ngc_stmt;

-- 2. Foreign keys to businesses
SET @ngc_sql := IF((SELECT COUNT(*) FROM information_schema.TABLE_CONSTRAINTS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'product_categories' AND CONSTRAINT_NAME = 'fk_pcat_business' AND CONSTRAINT_TYPE = 'FOREIGN KEY') > 0, 'ALTER TABLE product_categories DROP FOREIGN KEY fk_pcat_business', 'DO 0');
PREPARE ngc_stmt FROM @ngc_sql; EXECUTE ngc_stmt; DEALLOCATE PREPARE ngc_stmt;
SET @ngc_sql := IF((SELECT COUNT(*) FROM information_schema.TABLE_CONSTRAINTS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'suppliers' AND CONSTRAINT_NAME = 'fk_sup_business' AND CONSTRAINT_TYPE = 'FOREIGN KEY') > 0, 'ALTER TABLE suppliers DROP FOREIGN KEY fk_sup_business', 'DO 0');
PREPARE ngc_stmt FROM @ngc_sql; EXECUTE ngc_stmt; DEALLOCATE PREPARE ngc_stmt;
SET @ngc_sql := IF((SELECT COUNT(*) FROM information_schema.TABLE_CONSTRAINTS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'products' AND CONSTRAINT_NAME = 'fk_prod_business' AND CONSTRAINT_TYPE = 'FOREIGN KEY') > 0, 'ALTER TABLE products DROP FOREIGN KEY fk_prod_business', 'DO 0');
PREPARE ngc_stmt FROM @ngc_sql; EXECUTE ngc_stmt; DEALLOCATE PREPARE ngc_stmt;
SET @ngc_sql := IF((SELECT COUNT(*) FROM information_schema.TABLE_CONSTRAINTS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'distributors' AND CONSTRAINT_NAME = 'fk_dist_business' AND CONSTRAINT_TYPE = 'FOREIGN KEY') > 0, 'ALTER TABLE distributors DROP FOREIGN KEY fk_dist_business', 'DO 0');
PREPARE ngc_stmt FROM @ngc_sql; EXECUTE ngc_stmt; DEALLOCATE PREPARE ngc_stmt;
SET @ngc_sql := IF((SELECT COUNT(*) FROM information_schema.TABLE_CONSTRAINTS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'financial_accounts' AND CONSTRAINT_NAME = 'fk_facc_business' AND CONSTRAINT_TYPE = 'FOREIGN KEY') > 0, 'ALTER TABLE financial_accounts DROP FOREIGN KEY fk_facc_business', 'DO 0');
PREPARE ngc_stmt FROM @ngc_sql; EXECUTE ngc_stmt; DEALLOCATE PREPARE ngc_stmt;
SET @ngc_sql := IF((SELECT COUNT(*) FROM information_schema.TABLE_CONSTRAINTS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'expense_categories' AND CONSTRAINT_NAME = 'fk_ecat_business' AND CONSTRAINT_TYPE = 'FOREIGN KEY') > 0, 'ALTER TABLE expense_categories DROP FOREIGN KEY fk_ecat_business', 'DO 0');
PREPARE ngc_stmt FROM @ngc_sql; EXECUTE ngc_stmt; DEALLOCATE PREPARE ngc_stmt;
SET @ngc_sql := IF((SELECT COUNT(*) FROM information_schema.TABLE_CONSTRAINTS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'purchases' AND CONSTRAINT_NAME = 'fk_pur_business' AND CONSTRAINT_TYPE = 'FOREIGN KEY') > 0, 'ALTER TABLE purchases DROP FOREIGN KEY fk_pur_business', 'DO 0');
PREPARE ngc_stmt FROM @ngc_sql; EXECUTE ngc_stmt; DEALLOCATE PREPARE ngc_stmt;
SET @ngc_sql := IF((SELECT COUNT(*) FROM information_schema.TABLE_CONSTRAINTS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'purchase_items' AND CONSTRAINT_NAME = 'fk_puri_business' AND CONSTRAINT_TYPE = 'FOREIGN KEY') > 0, 'ALTER TABLE purchase_items DROP FOREIGN KEY fk_puri_business', 'DO 0');
PREPARE ngc_stmt FROM @ngc_sql; EXECUTE ngc_stmt; DEALLOCATE PREPARE ngc_stmt;
SET @ngc_sql := IF((SELECT COUNT(*) FROM information_schema.TABLE_CONSTRAINTS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'sales_orders' AND CONSTRAINT_NAME = 'fk_so_business' AND CONSTRAINT_TYPE = 'FOREIGN KEY') > 0, 'ALTER TABLE sales_orders DROP FOREIGN KEY fk_so_business', 'DO 0');
PREPARE ngc_stmt FROM @ngc_sql; EXECUTE ngc_stmt; DEALLOCATE PREPARE ngc_stmt;
SET @ngc_sql := IF((SELECT COUNT(*) FROM information_schema.TABLE_CONSTRAINTS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'sales_order_items' AND CONSTRAINT_NAME = 'fk_soi_business' AND CONSTRAINT_TYPE = 'FOREIGN KEY') > 0, 'ALTER TABLE sales_order_items DROP FOREIGN KEY fk_soi_business', 'DO 0');
PREPARE ngc_stmt FROM @ngc_sql; EXECUTE ngc_stmt; DEALLOCATE PREPARE ngc_stmt;
SET @ngc_sql := IF((SELECT COUNT(*) FROM information_schema.TABLE_CONSTRAINTS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'payments' AND CONSTRAINT_NAME = 'fk_pay_business' AND CONSTRAINT_TYPE = 'FOREIGN KEY') > 0, 'ALTER TABLE payments DROP FOREIGN KEY fk_pay_business', 'DO 0');
PREPARE ngc_stmt FROM @ngc_sql; EXECUTE ngc_stmt; DEALLOCATE PREPARE ngc_stmt;
SET @ngc_sql := IF((SELECT COUNT(*) FROM information_schema.TABLE_CONSTRAINTS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'inventory_movements' AND CONSTRAINT_NAME = 'fk_im_business' AND CONSTRAINT_TYPE = 'FOREIGN KEY') > 0, 'ALTER TABLE inventory_movements DROP FOREIGN KEY fk_im_business', 'DO 0');
PREPARE ngc_stmt FROM @ngc_sql; EXECUTE ngc_stmt; DEALLOCATE PREPARE ngc_stmt;
SET @ngc_sql := IF((SELECT COUNT(*) FROM information_schema.TABLE_CONSTRAINTS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'product_cost_history' AND CONSTRAINT_NAME = 'fk_pch_business' AND CONSTRAINT_TYPE = 'FOREIGN KEY') > 0, 'ALTER TABLE product_cost_history DROP FOREIGN KEY fk_pch_business', 'DO 0');
PREPARE ngc_stmt FROM @ngc_sql; EXECUTE ngc_stmt; DEALLOCATE PREPARE ngc_stmt;
SET @ngc_sql := IF((SELECT COUNT(*) FROM information_schema.TABLE_CONSTRAINTS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'distributor_inventory' AND CONSTRAINT_NAME = 'fk_dinv_business' AND CONSTRAINT_TYPE = 'FOREIGN KEY') > 0, 'ALTER TABLE distributor_inventory DROP FOREIGN KEY fk_dinv_business', 'DO 0');
PREPARE ngc_stmt FROM @ngc_sql; EXECUTE ngc_stmt; DEALLOCATE PREPARE ngc_stmt;
SET @ngc_sql := IF((SELECT COUNT(*) FROM information_schema.TABLE_CONSTRAINTS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'distributor_inventory_movements' AND CONSTRAINT_NAME = 'fk_dim_business' AND CONSTRAINT_TYPE = 'FOREIGN KEY') > 0, 'ALTER TABLE distributor_inventory_movements DROP FOREIGN KEY fk_dim_business', 'DO 0');
PREPARE ngc_stmt FROM @ngc_sql; EXECUTE ngc_stmt; DEALLOCATE PREPARE ngc_stmt;
SET @ngc_sql := IF((SELECT COUNT(*) FROM information_schema.TABLE_CONSTRAINTS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'distributor_sales' AND CONSTRAINT_NAME = 'fk_ds_business' AND CONSTRAINT_TYPE = 'FOREIGN KEY') > 0, 'ALTER TABLE distributor_sales DROP FOREIGN KEY fk_ds_business', 'DO 0');
PREPARE ngc_stmt FROM @ngc_sql; EXECUTE ngc_stmt; DEALLOCATE PREPARE ngc_stmt;
SET @ngc_sql := IF((SELECT COUNT(*) FROM information_schema.TABLE_CONSTRAINTS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'distributor_sale_items' AND CONSTRAINT_NAME = 'fk_dsi_business' AND CONSTRAINT_TYPE = 'FOREIGN KEY') > 0, 'ALTER TABLE distributor_sale_items DROP FOREIGN KEY fk_dsi_business', 'DO 0');
PREPARE ngc_stmt FROM @ngc_sql; EXECUTE ngc_stmt; DEALLOCATE PREPARE ngc_stmt;
SET @ngc_sql := IF((SELECT COUNT(*) FROM information_schema.TABLE_CONSTRAINTS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'distributor_sale_payments' AND CONSTRAINT_NAME = 'fk_dsp_business' AND CONSTRAINT_TYPE = 'FOREIGN KEY') > 0, 'ALTER TABLE distributor_sale_payments DROP FOREIGN KEY fk_dsp_business', 'DO 0');
PREPARE ngc_stmt FROM @ngc_sql; EXECUTE ngc_stmt; DEALLOCATE PREPARE ngc_stmt;
SET @ngc_sql := IF((SELECT COUNT(*) FROM information_schema.TABLE_CONSTRAINTS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'expenses' AND CONSTRAINT_NAME = 'fk_exp_business' AND CONSTRAINT_TYPE = 'FOREIGN KEY') > 0, 'ALTER TABLE expenses DROP FOREIGN KEY fk_exp_business', 'DO 0');
PREPARE ngc_stmt FROM @ngc_sql; EXECUTE ngc_stmt; DEALLOCATE PREPARE ngc_stmt;
SET @ngc_sql := IF((SELECT COUNT(*) FROM information_schema.TABLE_CONSTRAINTS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'funds_transactions' AND CONSTRAINT_NAME = 'fk_ft_business' AND CONSTRAINT_TYPE = 'FOREIGN KEY') > 0, 'ALTER TABLE funds_transactions DROP FOREIGN KEY fk_ft_business', 'DO 0');
PREPARE ngc_stmt FROM @ngc_sql; EXECUTE ngc_stmt; DEALLOCATE PREPARE ngc_stmt;
SET @ngc_sql := IF((SELECT COUNT(*) FROM information_schema.TABLE_CONSTRAINTS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'supplier_payments' AND CONSTRAINT_NAME = 'fk_sp_business' AND CONSTRAINT_TYPE = 'FOREIGN KEY') > 0, 'ALTER TABLE supplier_payments DROP FOREIGN KEY fk_sp_business', 'DO 0');
PREPARE ngc_stmt FROM @ngc_sql; EXECUTE ngc_stmt; DEALLOCATE PREPARE ngc_stmt;
SET @ngc_sql := IF((SELECT COUNT(*) FROM information_schema.TABLE_CONSTRAINTS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'import_batches' AND CONSTRAINT_NAME = 'fk_ib_business' AND CONSTRAINT_TYPE = 'FOREIGN KEY') > 0, 'ALTER TABLE import_batches DROP FOREIGN KEY fk_ib_business', 'DO 0');
PREPARE ngc_stmt FROM @ngc_sql; EXECUTE ngc_stmt; DEALLOCATE PREPARE ngc_stmt;
SET @ngc_sql := IF((SELECT COUNT(*) FROM information_schema.TABLE_CONSTRAINTS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'import_rows' AND CONSTRAINT_NAME = 'fk_ir_business' AND CONSTRAINT_TYPE = 'FOREIGN KEY') > 0, 'ALTER TABLE import_rows DROP FOREIGN KEY fk_ir_business', 'DO 0');
PREPARE ngc_stmt FROM @ngc_sql; EXECUTE ngc_stmt; DEALLOCATE PREPARE ngc_stmt;

-- 3. Indexes the composite keys used
SET @ngc_sql := IF((SELECT COUNT(*) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'products' AND INDEX_NAME = 'fk_prod_biz_category') > 0, 'ALTER TABLE products DROP INDEX fk_prod_biz_category', 'DO 0');
PREPARE ngc_stmt FROM @ngc_sql; EXECUTE ngc_stmt; DEALLOCATE PREPARE ngc_stmt;
SET @ngc_sql := IF((SELECT COUNT(*) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'products' AND INDEX_NAME = 'fk_prod_biz_supplier') > 0, 'ALTER TABLE products DROP INDEX fk_prod_biz_supplier', 'DO 0');
PREPARE ngc_stmt FROM @ngc_sql; EXECUTE ngc_stmt; DEALLOCATE PREPARE ngc_stmt;
SET @ngc_sql := IF((SELECT COUNT(*) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'purchases' AND INDEX_NAME = 'fk_pur_biz_supplier') > 0, 'ALTER TABLE purchases DROP INDEX fk_pur_biz_supplier', 'DO 0');
PREPARE ngc_stmt FROM @ngc_sql; EXECUTE ngc_stmt; DEALLOCATE PREPARE ngc_stmt;
SET @ngc_sql := IF((SELECT COUNT(*) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'purchase_items' AND INDEX_NAME = 'fk_puri_biz_purchase') > 0, 'ALTER TABLE purchase_items DROP INDEX fk_puri_biz_purchase', 'DO 0');
PREPARE ngc_stmt FROM @ngc_sql; EXECUTE ngc_stmt; DEALLOCATE PREPARE ngc_stmt;
SET @ngc_sql := IF((SELECT COUNT(*) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'purchase_items' AND INDEX_NAME = 'fk_puri_biz_product') > 0, 'ALTER TABLE purchase_items DROP INDEX fk_puri_biz_product', 'DO 0');
PREPARE ngc_stmt FROM @ngc_sql; EXECUTE ngc_stmt; DEALLOCATE PREPARE ngc_stmt;
SET @ngc_sql := IF((SELECT COUNT(*) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'sales_orders' AND INDEX_NAME = 'fk_so_biz_distributor') > 0, 'ALTER TABLE sales_orders DROP INDEX fk_so_biz_distributor', 'DO 0');
PREPARE ngc_stmt FROM @ngc_sql; EXECUTE ngc_stmt; DEALLOCATE PREPARE ngc_stmt;
SET @ngc_sql := IF((SELECT COUNT(*) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'sales_order_items' AND INDEX_NAME = 'fk_soi_biz_sales_order') > 0, 'ALTER TABLE sales_order_items DROP INDEX fk_soi_biz_sales_order', 'DO 0');
PREPARE ngc_stmt FROM @ngc_sql; EXECUTE ngc_stmt; DEALLOCATE PREPARE ngc_stmt;
SET @ngc_sql := IF((SELECT COUNT(*) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'sales_order_items' AND INDEX_NAME = 'fk_soi_biz_product') > 0, 'ALTER TABLE sales_order_items DROP INDEX fk_soi_biz_product', 'DO 0');
PREPARE ngc_stmt FROM @ngc_sql; EXECUTE ngc_stmt; DEALLOCATE PREPARE ngc_stmt;
SET @ngc_sql := IF((SELECT COUNT(*) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'payments' AND INDEX_NAME = 'fk_pay_biz_sales_order') > 0, 'ALTER TABLE payments DROP INDEX fk_pay_biz_sales_order', 'DO 0');
PREPARE ngc_stmt FROM @ngc_sql; EXECUTE ngc_stmt; DEALLOCATE PREPARE ngc_stmt;
SET @ngc_sql := IF((SELECT COUNT(*) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'payments' AND INDEX_NAME = 'fk_pay_biz_distributor') > 0, 'ALTER TABLE payments DROP INDEX fk_pay_biz_distributor', 'DO 0');
PREPARE ngc_stmt FROM @ngc_sql; EXECUTE ngc_stmt; DEALLOCATE PREPARE ngc_stmt;
SET @ngc_sql := IF((SELECT COUNT(*) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'payments' AND INDEX_NAME = 'fk_pay_biz_financial_account') > 0, 'ALTER TABLE payments DROP INDEX fk_pay_biz_financial_account', 'DO 0');
PREPARE ngc_stmt FROM @ngc_sql; EXECUTE ngc_stmt; DEALLOCATE PREPARE ngc_stmt;
SET @ngc_sql := IF((SELECT COUNT(*) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'inventory_movements' AND INDEX_NAME = 'fk_im_biz_product') > 0, 'ALTER TABLE inventory_movements DROP INDEX fk_im_biz_product', 'DO 0');
PREPARE ngc_stmt FROM @ngc_sql; EXECUTE ngc_stmt; DEALLOCATE PREPARE ngc_stmt;
SET @ngc_sql := IF((SELECT COUNT(*) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'product_cost_history' AND INDEX_NAME = 'fk_pch_biz_product') > 0, 'ALTER TABLE product_cost_history DROP INDEX fk_pch_biz_product', 'DO 0');
PREPARE ngc_stmt FROM @ngc_sql; EXECUTE ngc_stmt; DEALLOCATE PREPARE ngc_stmt;
SET @ngc_sql := IF((SELECT COUNT(*) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'distributor_inventory' AND INDEX_NAME = 'fk_dinv_biz_distributor') > 0, 'ALTER TABLE distributor_inventory DROP INDEX fk_dinv_biz_distributor', 'DO 0');
PREPARE ngc_stmt FROM @ngc_sql; EXECUTE ngc_stmt; DEALLOCATE PREPARE ngc_stmt;
SET @ngc_sql := IF((SELECT COUNT(*) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'distributor_inventory' AND INDEX_NAME = 'fk_dinv_biz_product') > 0, 'ALTER TABLE distributor_inventory DROP INDEX fk_dinv_biz_product', 'DO 0');
PREPARE ngc_stmt FROM @ngc_sql; EXECUTE ngc_stmt; DEALLOCATE PREPARE ngc_stmt;
SET @ngc_sql := IF((SELECT COUNT(*) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'distributor_inventory_movements' AND INDEX_NAME = 'fk_dim_biz_distributor') > 0, 'ALTER TABLE distributor_inventory_movements DROP INDEX fk_dim_biz_distributor', 'DO 0');
PREPARE ngc_stmt FROM @ngc_sql; EXECUTE ngc_stmt; DEALLOCATE PREPARE ngc_stmt;
SET @ngc_sql := IF((SELECT COUNT(*) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'distributor_inventory_movements' AND INDEX_NAME = 'fk_dim_biz_product') > 0, 'ALTER TABLE distributor_inventory_movements DROP INDEX fk_dim_biz_product', 'DO 0');
PREPARE ngc_stmt FROM @ngc_sql; EXECUTE ngc_stmt; DEALLOCATE PREPARE ngc_stmt;
SET @ngc_sql := IF((SELECT COUNT(*) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'distributor_sales' AND INDEX_NAME = 'fk_ds_biz_distributor') > 0, 'ALTER TABLE distributor_sales DROP INDEX fk_ds_biz_distributor', 'DO 0');
PREPARE ngc_stmt FROM @ngc_sql; EXECUTE ngc_stmt; DEALLOCATE PREPARE ngc_stmt;
SET @ngc_sql := IF((SELECT COUNT(*) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'distributor_sale_items' AND INDEX_NAME = 'fk_dsi_biz_distributor_sale') > 0, 'ALTER TABLE distributor_sale_items DROP INDEX fk_dsi_biz_distributor_sale', 'DO 0');
PREPARE ngc_stmt FROM @ngc_sql; EXECUTE ngc_stmt; DEALLOCATE PREPARE ngc_stmt;
SET @ngc_sql := IF((SELECT COUNT(*) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'distributor_sale_items' AND INDEX_NAME = 'fk_dsi_biz_product') > 0, 'ALTER TABLE distributor_sale_items DROP INDEX fk_dsi_biz_product', 'DO 0');
PREPARE ngc_stmt FROM @ngc_sql; EXECUTE ngc_stmt; DEALLOCATE PREPARE ngc_stmt;
SET @ngc_sql := IF((SELECT COUNT(*) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'distributor_sale_payments' AND INDEX_NAME = 'fk_dsp_biz_distributor_sale') > 0, 'ALTER TABLE distributor_sale_payments DROP INDEX fk_dsp_biz_distributor_sale', 'DO 0');
PREPARE ngc_stmt FROM @ngc_sql; EXECUTE ngc_stmt; DEALLOCATE PREPARE ngc_stmt;
SET @ngc_sql := IF((SELECT COUNT(*) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'expenses' AND INDEX_NAME = 'fk_exp_biz_expense_category') > 0, 'ALTER TABLE expenses DROP INDEX fk_exp_biz_expense_category', 'DO 0');
PREPARE ngc_stmt FROM @ngc_sql; EXECUTE ngc_stmt; DEALLOCATE PREPARE ngc_stmt;
SET @ngc_sql := IF((SELECT COUNT(*) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'expenses' AND INDEX_NAME = 'fk_exp_biz_financial_account') > 0, 'ALTER TABLE expenses DROP INDEX fk_exp_biz_financial_account', 'DO 0');
PREPARE ngc_stmt FROM @ngc_sql; EXECUTE ngc_stmt; DEALLOCATE PREPARE ngc_stmt;
SET @ngc_sql := IF((SELECT COUNT(*) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'funds_transactions' AND INDEX_NAME = 'fk_ft_biz_financial_account') > 0, 'ALTER TABLE funds_transactions DROP INDEX fk_ft_biz_financial_account', 'DO 0');
PREPARE ngc_stmt FROM @ngc_sql; EXECUTE ngc_stmt; DEALLOCATE PREPARE ngc_stmt;
SET @ngc_sql := IF((SELECT COUNT(*) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'funds_transactions' AND INDEX_NAME = 'fk_ft_biz_reverses') > 0, 'ALTER TABLE funds_transactions DROP INDEX fk_ft_biz_reverses', 'DO 0');
PREPARE ngc_stmt FROM @ngc_sql; EXECUTE ngc_stmt; DEALLOCATE PREPARE ngc_stmt;
SET @ngc_sql := IF((SELECT COUNT(*) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'supplier_payments' AND INDEX_NAME = 'fk_sp_biz_supplier') > 0, 'ALTER TABLE supplier_payments DROP INDEX fk_sp_biz_supplier', 'DO 0');
PREPARE ngc_stmt FROM @ngc_sql; EXECUTE ngc_stmt; DEALLOCATE PREPARE ngc_stmt;
SET @ngc_sql := IF((SELECT COUNT(*) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'supplier_payments' AND INDEX_NAME = 'fk_sp_biz_purchase') > 0, 'ALTER TABLE supplier_payments DROP INDEX fk_sp_biz_purchase', 'DO 0');
PREPARE ngc_stmt FROM @ngc_sql; EXECUTE ngc_stmt; DEALLOCATE PREPARE ngc_stmt;
SET @ngc_sql := IF((SELECT COUNT(*) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'supplier_payments' AND INDEX_NAME = 'fk_sp_biz_financial_account') > 0, 'ALTER TABLE supplier_payments DROP INDEX fk_sp_biz_financial_account', 'DO 0');
PREPARE ngc_stmt FROM @ngc_sql; EXECUTE ngc_stmt; DEALLOCATE PREPARE ngc_stmt;
SET @ngc_sql := IF((SELECT COUNT(*) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'import_rows' AND INDEX_NAME = 'fk_ir_biz_import_batch') > 0, 'ALTER TABLE import_rows DROP INDEX fk_ir_biz_import_batch', 'DO 0');
PREPARE ngc_stmt FROM @ngc_sql; EXECUTE ngc_stmt; DEALLOCATE PREPARE ngc_stmt;

-- 4. Per-business unique keys back to global ones, business indexes, columns
-- product_categories
SET @ngc_sql := IF((SELECT COUNT(*) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'product_categories' AND INDEX_NAME = 'uq_product_categories_name') = 0, 'ALTER TABLE product_categories ADD UNIQUE KEY uq_product_categories_name (name)', 'DO 0');
PREPARE ngc_stmt FROM @ngc_sql; EXECUTE ngc_stmt; DEALLOCATE PREPARE ngc_stmt;
SET @ngc_sql := IF((SELECT COUNT(*) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'product_categories' AND INDEX_NAME = 'uq_product_categories_business_name') > 0, 'ALTER TABLE product_categories DROP INDEX uq_product_categories_business_name', 'DO 0');
PREPARE ngc_stmt FROM @ngc_sql; EXECUTE ngc_stmt; DEALLOCATE PREPARE ngc_stmt;
SET @ngc_sql := IF((SELECT COUNT(*) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'product_categories' AND INDEX_NAME = 'uq_pcat_business_row') > 0, 'ALTER TABLE product_categories DROP INDEX uq_pcat_business_row', 'DO 0');
PREPARE ngc_stmt FROM @ngc_sql; EXECUTE ngc_stmt; DEALLOCATE PREPARE ngc_stmt;
SET @ngc_sql := IF((SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'product_categories' AND COLUMN_NAME = 'business_id') > 0, 'ALTER TABLE product_categories DROP COLUMN business_id', 'DO 0');
PREPARE ngc_stmt FROM @ngc_sql; EXECUTE ngc_stmt; DEALLOCATE PREPARE ngc_stmt;
-- suppliers
SET @ngc_sql := IF((SELECT COUNT(*) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'suppliers' AND INDEX_NAME = 'uq_suppliers_name') = 0, 'ALTER TABLE suppliers ADD UNIQUE KEY uq_suppliers_name (name)', 'DO 0');
PREPARE ngc_stmt FROM @ngc_sql; EXECUTE ngc_stmt; DEALLOCATE PREPARE ngc_stmt;
SET @ngc_sql := IF((SELECT COUNT(*) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'suppliers' AND INDEX_NAME = 'uq_suppliers_business_name') > 0, 'ALTER TABLE suppliers DROP INDEX uq_suppliers_business_name', 'DO 0');
PREPARE ngc_stmt FROM @ngc_sql; EXECUTE ngc_stmt; DEALLOCATE PREPARE ngc_stmt;
SET @ngc_sql := IF((SELECT COUNT(*) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'suppliers' AND INDEX_NAME = 'uq_sup_business_row') > 0, 'ALTER TABLE suppliers DROP INDEX uq_sup_business_row', 'DO 0');
PREPARE ngc_stmt FROM @ngc_sql; EXECUTE ngc_stmt; DEALLOCATE PREPARE ngc_stmt;
SET @ngc_sql := IF((SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'suppliers' AND COLUMN_NAME = 'business_id') > 0, 'ALTER TABLE suppliers DROP COLUMN business_id', 'DO 0');
PREPARE ngc_stmt FROM @ngc_sql; EXECUTE ngc_stmt; DEALLOCATE PREPARE ngc_stmt;
-- products
SET @ngc_sql := IF((SELECT COUNT(*) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'products' AND INDEX_NAME = 'uq_products_name') = 0, 'ALTER TABLE products ADD UNIQUE KEY uq_products_name (name)', 'DO 0');
PREPARE ngc_stmt FROM @ngc_sql; EXECUTE ngc_stmt; DEALLOCATE PREPARE ngc_stmt;
SET @ngc_sql := IF((SELECT COUNT(*) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'products' AND INDEX_NAME = 'uq_products_business_name') > 0, 'ALTER TABLE products DROP INDEX uq_products_business_name', 'DO 0');
PREPARE ngc_stmt FROM @ngc_sql; EXECUTE ngc_stmt; DEALLOCATE PREPARE ngc_stmt;
SET @ngc_sql := IF((SELECT COUNT(*) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'products' AND INDEX_NAME = 'uq_products_sku') = 0, 'ALTER TABLE products ADD UNIQUE KEY uq_products_sku (sku)', 'DO 0');
PREPARE ngc_stmt FROM @ngc_sql; EXECUTE ngc_stmt; DEALLOCATE PREPARE ngc_stmt;
SET @ngc_sql := IF((SELECT COUNT(*) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'products' AND INDEX_NAME = 'uq_products_business_sku') > 0, 'ALTER TABLE products DROP INDEX uq_products_business_sku', 'DO 0');
PREPARE ngc_stmt FROM @ngc_sql; EXECUTE ngc_stmt; DEALLOCATE PREPARE ngc_stmt;
SET @ngc_sql := IF((SELECT COUNT(*) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'products' AND INDEX_NAME = 'uq_products_barcode') = 0, 'ALTER TABLE products ADD UNIQUE KEY uq_products_barcode (barcode)', 'DO 0');
PREPARE ngc_stmt FROM @ngc_sql; EXECUTE ngc_stmt; DEALLOCATE PREPARE ngc_stmt;
SET @ngc_sql := IF((SELECT COUNT(*) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'products' AND INDEX_NAME = 'uq_products_business_barcode') > 0, 'ALTER TABLE products DROP INDEX uq_products_business_barcode', 'DO 0');
PREPARE ngc_stmt FROM @ngc_sql; EXECUTE ngc_stmt; DEALLOCATE PREPARE ngc_stmt;
SET @ngc_sql := IF((SELECT COUNT(*) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'products' AND INDEX_NAME = 'uq_prod_business_row') > 0, 'ALTER TABLE products DROP INDEX uq_prod_business_row', 'DO 0');
PREPARE ngc_stmt FROM @ngc_sql; EXECUTE ngc_stmt; DEALLOCATE PREPARE ngc_stmt;
SET @ngc_sql := IF((SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'products' AND COLUMN_NAME = 'business_id') > 0, 'ALTER TABLE products DROP COLUMN business_id', 'DO 0');
PREPARE ngc_stmt FROM @ngc_sql; EXECUTE ngc_stmt; DEALLOCATE PREPARE ngc_stmt;
-- distributors
SET @ngc_sql := IF((SELECT COUNT(*) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'distributors' AND INDEX_NAME = 'uq_distributors_name') = 0, 'ALTER TABLE distributors ADD UNIQUE KEY uq_distributors_name (name)', 'DO 0');
PREPARE ngc_stmt FROM @ngc_sql; EXECUTE ngc_stmt; DEALLOCATE PREPARE ngc_stmt;
SET @ngc_sql := IF((SELECT COUNT(*) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'distributors' AND INDEX_NAME = 'uq_distributors_business_name') > 0, 'ALTER TABLE distributors DROP INDEX uq_distributors_business_name', 'DO 0');
PREPARE ngc_stmt FROM @ngc_sql; EXECUTE ngc_stmt; DEALLOCATE PREPARE ngc_stmt;
SET @ngc_sql := IF((SELECT COUNT(*) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'distributors' AND INDEX_NAME = 'uq_dist_business_row') > 0, 'ALTER TABLE distributors DROP INDEX uq_dist_business_row', 'DO 0');
PREPARE ngc_stmt FROM @ngc_sql; EXECUTE ngc_stmt; DEALLOCATE PREPARE ngc_stmt;
SET @ngc_sql := IF((SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'distributors' AND COLUMN_NAME = 'business_id') > 0, 'ALTER TABLE distributors DROP COLUMN business_id', 'DO 0');
PREPARE ngc_stmt FROM @ngc_sql; EXECUTE ngc_stmt; DEALLOCATE PREPARE ngc_stmt;
-- financial_accounts
SET @ngc_sql := IF((SELECT COUNT(*) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'financial_accounts' AND INDEX_NAME = 'uq_financial_accounts_name') = 0, 'ALTER TABLE financial_accounts ADD UNIQUE KEY uq_financial_accounts_name (name)', 'DO 0');
PREPARE ngc_stmt FROM @ngc_sql; EXECUTE ngc_stmt; DEALLOCATE PREPARE ngc_stmt;
SET @ngc_sql := IF((SELECT COUNT(*) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'financial_accounts' AND INDEX_NAME = 'uq_financial_accounts_business_name') > 0, 'ALTER TABLE financial_accounts DROP INDEX uq_financial_accounts_business_name', 'DO 0');
PREPARE ngc_stmt FROM @ngc_sql; EXECUTE ngc_stmt; DEALLOCATE PREPARE ngc_stmt;
SET @ngc_sql := IF((SELECT COUNT(*) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'financial_accounts' AND INDEX_NAME = 'uq_facc_business_row') > 0, 'ALTER TABLE financial_accounts DROP INDEX uq_facc_business_row', 'DO 0');
PREPARE ngc_stmt FROM @ngc_sql; EXECUTE ngc_stmt; DEALLOCATE PREPARE ngc_stmt;
SET @ngc_sql := IF((SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'financial_accounts' AND COLUMN_NAME = 'business_id') > 0, 'ALTER TABLE financial_accounts DROP COLUMN business_id', 'DO 0');
PREPARE ngc_stmt FROM @ngc_sql; EXECUTE ngc_stmt; DEALLOCATE PREPARE ngc_stmt;
-- expense_categories
SET @ngc_sql := IF((SELECT COUNT(*) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'expense_categories' AND INDEX_NAME = 'uq_expense_categories_name') = 0, 'ALTER TABLE expense_categories ADD UNIQUE KEY uq_expense_categories_name (name)', 'DO 0');
PREPARE ngc_stmt FROM @ngc_sql; EXECUTE ngc_stmt; DEALLOCATE PREPARE ngc_stmt;
SET @ngc_sql := IF((SELECT COUNT(*) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'expense_categories' AND INDEX_NAME = 'uq_expense_categories_business_name') > 0, 'ALTER TABLE expense_categories DROP INDEX uq_expense_categories_business_name', 'DO 0');
PREPARE ngc_stmt FROM @ngc_sql; EXECUTE ngc_stmt; DEALLOCATE PREPARE ngc_stmt;
SET @ngc_sql := IF((SELECT COUNT(*) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'expense_categories' AND INDEX_NAME = 'uq_ecat_business_row') > 0, 'ALTER TABLE expense_categories DROP INDEX uq_ecat_business_row', 'DO 0');
PREPARE ngc_stmt FROM @ngc_sql; EXECUTE ngc_stmt; DEALLOCATE PREPARE ngc_stmt;
SET @ngc_sql := IF((SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'expense_categories' AND COLUMN_NAME = 'business_id') > 0, 'ALTER TABLE expense_categories DROP COLUMN business_id', 'DO 0');
PREPARE ngc_stmt FROM @ngc_sql; EXECUTE ngc_stmt; DEALLOCATE PREPARE ngc_stmt;
-- purchases
SET @ngc_sql := IF((SELECT COUNT(*) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'purchases' AND INDEX_NAME = 'uq_purchases_po_number') = 0, 'ALTER TABLE purchases ADD UNIQUE KEY uq_purchases_po_number (po_number)', 'DO 0');
PREPARE ngc_stmt FROM @ngc_sql; EXECUTE ngc_stmt; DEALLOCATE PREPARE ngc_stmt;
SET @ngc_sql := IF((SELECT COUNT(*) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'purchases' AND INDEX_NAME = 'uq_purchases_business_po_number') > 0, 'ALTER TABLE purchases DROP INDEX uq_purchases_business_po_number', 'DO 0');
PREPARE ngc_stmt FROM @ngc_sql; EXECUTE ngc_stmt; DEALLOCATE PREPARE ngc_stmt;
SET @ngc_sql := IF((SELECT COUNT(*) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'purchases' AND INDEX_NAME = 'uq_pur_business_row') > 0, 'ALTER TABLE purchases DROP INDEX uq_pur_business_row', 'DO 0');
PREPARE ngc_stmt FROM @ngc_sql; EXECUTE ngc_stmt; DEALLOCATE PREPARE ngc_stmt;
SET @ngc_sql := IF((SELECT COUNT(*) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'purchases' AND INDEX_NAME = 'idx_pur_business_purchase_date') > 0, 'ALTER TABLE purchases DROP INDEX idx_pur_business_purchase_date', 'DO 0');
PREPARE ngc_stmt FROM @ngc_sql; EXECUTE ngc_stmt; DEALLOCATE PREPARE ngc_stmt;
SET @ngc_sql := IF((SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'purchases' AND COLUMN_NAME = 'business_id') > 0, 'ALTER TABLE purchases DROP COLUMN business_id', 'DO 0');
PREPARE ngc_stmt FROM @ngc_sql; EXECUTE ngc_stmt; DEALLOCATE PREPARE ngc_stmt;
-- purchase_items
SET @ngc_sql := IF((SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'purchase_items' AND COLUMN_NAME = 'business_id') > 0, 'ALTER TABLE purchase_items DROP COLUMN business_id', 'DO 0');
PREPARE ngc_stmt FROM @ngc_sql; EXECUTE ngc_stmt; DEALLOCATE PREPARE ngc_stmt;
-- sales_orders
SET @ngc_sql := IF((SELECT COUNT(*) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'sales_orders' AND INDEX_NAME = 'uq_sales_orders_number') = 0, 'ALTER TABLE sales_orders ADD UNIQUE KEY uq_sales_orders_number (order_number)', 'DO 0');
PREPARE ngc_stmt FROM @ngc_sql; EXECUTE ngc_stmt; DEALLOCATE PREPARE ngc_stmt;
SET @ngc_sql := IF((SELECT COUNT(*) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'sales_orders' AND INDEX_NAME = 'uq_sales_orders_business_number') > 0, 'ALTER TABLE sales_orders DROP INDEX uq_sales_orders_business_number', 'DO 0');
PREPARE ngc_stmt FROM @ngc_sql; EXECUTE ngc_stmt; DEALLOCATE PREPARE ngc_stmt;
SET @ngc_sql := IF((SELECT COUNT(*) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'sales_orders' AND INDEX_NAME = 'uq_so_business_row') > 0, 'ALTER TABLE sales_orders DROP INDEX uq_so_business_row', 'DO 0');
PREPARE ngc_stmt FROM @ngc_sql; EXECUTE ngc_stmt; DEALLOCATE PREPARE ngc_stmt;
SET @ngc_sql := IF((SELECT COUNT(*) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'sales_orders' AND INDEX_NAME = 'idx_so_business_order_date') > 0, 'ALTER TABLE sales_orders DROP INDEX idx_so_business_order_date', 'DO 0');
PREPARE ngc_stmt FROM @ngc_sql; EXECUTE ngc_stmt; DEALLOCATE PREPARE ngc_stmt;
SET @ngc_sql := IF((SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'sales_orders' AND COLUMN_NAME = 'business_id') > 0, 'ALTER TABLE sales_orders DROP COLUMN business_id', 'DO 0');
PREPARE ngc_stmt FROM @ngc_sql; EXECUTE ngc_stmt; DEALLOCATE PREPARE ngc_stmt;
-- sales_order_items
SET @ngc_sql := IF((SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'sales_order_items' AND COLUMN_NAME = 'business_id') > 0, 'ALTER TABLE sales_order_items DROP COLUMN business_id', 'DO 0');
PREPARE ngc_stmt FROM @ngc_sql; EXECUTE ngc_stmt; DEALLOCATE PREPARE ngc_stmt;
-- payments
SET @ngc_sql := IF((SELECT COUNT(*) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'payments' AND INDEX_NAME = 'idx_pay_business_payment_date') > 0, 'ALTER TABLE payments DROP INDEX idx_pay_business_payment_date', 'DO 0');
PREPARE ngc_stmt FROM @ngc_sql; EXECUTE ngc_stmt; DEALLOCATE PREPARE ngc_stmt;
SET @ngc_sql := IF((SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'payments' AND COLUMN_NAME = 'business_id') > 0, 'ALTER TABLE payments DROP COLUMN business_id', 'DO 0');
PREPARE ngc_stmt FROM @ngc_sql; EXECUTE ngc_stmt; DEALLOCATE PREPARE ngc_stmt;
-- inventory_movements
SET @ngc_sql := IF((SELECT COUNT(*) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'inventory_movements' AND INDEX_NAME = 'idx_im_business_created_at') > 0, 'ALTER TABLE inventory_movements DROP INDEX idx_im_business_created_at', 'DO 0');
PREPARE ngc_stmt FROM @ngc_sql; EXECUTE ngc_stmt; DEALLOCATE PREPARE ngc_stmt;
SET @ngc_sql := IF((SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'inventory_movements' AND COLUMN_NAME = 'business_id') > 0, 'ALTER TABLE inventory_movements DROP COLUMN business_id', 'DO 0');
PREPARE ngc_stmt FROM @ngc_sql; EXECUTE ngc_stmt; DEALLOCATE PREPARE ngc_stmt;
-- product_cost_history
SET @ngc_sql := IF((SELECT COUNT(*) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'product_cost_history' AND INDEX_NAME = 'idx_pch_business_changed_at') > 0, 'ALTER TABLE product_cost_history DROP INDEX idx_pch_business_changed_at', 'DO 0');
PREPARE ngc_stmt FROM @ngc_sql; EXECUTE ngc_stmt; DEALLOCATE PREPARE ngc_stmt;
SET @ngc_sql := IF((SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'product_cost_history' AND COLUMN_NAME = 'business_id') > 0, 'ALTER TABLE product_cost_history DROP COLUMN business_id', 'DO 0');
PREPARE ngc_stmt FROM @ngc_sql; EXECUTE ngc_stmt; DEALLOCATE PREPARE ngc_stmt;
-- distributor_inventory
SET @ngc_sql := IF((SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'distributor_inventory' AND COLUMN_NAME = 'business_id') > 0, 'ALTER TABLE distributor_inventory DROP COLUMN business_id', 'DO 0');
PREPARE ngc_stmt FROM @ngc_sql; EXECUTE ngc_stmt; DEALLOCATE PREPARE ngc_stmt;
-- distributor_inventory_movements
SET @ngc_sql := IF((SELECT COUNT(*) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'distributor_inventory_movements' AND INDEX_NAME = 'idx_dim_business_created_at') > 0, 'ALTER TABLE distributor_inventory_movements DROP INDEX idx_dim_business_created_at', 'DO 0');
PREPARE ngc_stmt FROM @ngc_sql; EXECUTE ngc_stmt; DEALLOCATE PREPARE ngc_stmt;
SET @ngc_sql := IF((SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'distributor_inventory_movements' AND COLUMN_NAME = 'business_id') > 0, 'ALTER TABLE distributor_inventory_movements DROP COLUMN business_id', 'DO 0');
PREPARE ngc_stmt FROM @ngc_sql; EXECUTE ngc_stmt; DEALLOCATE PREPARE ngc_stmt;
-- distributor_sales
SET @ngc_sql := IF((SELECT COUNT(*) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'distributor_sales' AND INDEX_NAME = 'uq_distributor_sales_number') = 0, 'ALTER TABLE distributor_sales ADD UNIQUE KEY uq_distributor_sales_number (sale_number)', 'DO 0');
PREPARE ngc_stmt FROM @ngc_sql; EXECUTE ngc_stmt; DEALLOCATE PREPARE ngc_stmt;
SET @ngc_sql := IF((SELECT COUNT(*) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'distributor_sales' AND INDEX_NAME = 'uq_distributor_sales_business_number') > 0, 'ALTER TABLE distributor_sales DROP INDEX uq_distributor_sales_business_number', 'DO 0');
PREPARE ngc_stmt FROM @ngc_sql; EXECUTE ngc_stmt; DEALLOCATE PREPARE ngc_stmt;
SET @ngc_sql := IF((SELECT COUNT(*) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'distributor_sales' AND INDEX_NAME = 'uq_ds_business_row') > 0, 'ALTER TABLE distributor_sales DROP INDEX uq_ds_business_row', 'DO 0');
PREPARE ngc_stmt FROM @ngc_sql; EXECUTE ngc_stmt; DEALLOCATE PREPARE ngc_stmt;
SET @ngc_sql := IF((SELECT COUNT(*) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'distributor_sales' AND INDEX_NAME = 'idx_ds_business_sale_date') > 0, 'ALTER TABLE distributor_sales DROP INDEX idx_ds_business_sale_date', 'DO 0');
PREPARE ngc_stmt FROM @ngc_sql; EXECUTE ngc_stmt; DEALLOCATE PREPARE ngc_stmt;
SET @ngc_sql := IF((SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'distributor_sales' AND COLUMN_NAME = 'business_id') > 0, 'ALTER TABLE distributor_sales DROP COLUMN business_id', 'DO 0');
PREPARE ngc_stmt FROM @ngc_sql; EXECUTE ngc_stmt; DEALLOCATE PREPARE ngc_stmt;
-- distributor_sale_items
SET @ngc_sql := IF((SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'distributor_sale_items' AND COLUMN_NAME = 'business_id') > 0, 'ALTER TABLE distributor_sale_items DROP COLUMN business_id', 'DO 0');
PREPARE ngc_stmt FROM @ngc_sql; EXECUTE ngc_stmt; DEALLOCATE PREPARE ngc_stmt;
-- distributor_sale_payments
SET @ngc_sql := IF((SELECT COUNT(*) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'distributor_sale_payments' AND INDEX_NAME = 'idx_dsp_business_payment_date') > 0, 'ALTER TABLE distributor_sale_payments DROP INDEX idx_dsp_business_payment_date', 'DO 0');
PREPARE ngc_stmt FROM @ngc_sql; EXECUTE ngc_stmt; DEALLOCATE PREPARE ngc_stmt;
SET @ngc_sql := IF((SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'distributor_sale_payments' AND COLUMN_NAME = 'business_id') > 0, 'ALTER TABLE distributor_sale_payments DROP COLUMN business_id', 'DO 0');
PREPARE ngc_stmt FROM @ngc_sql; EXECUTE ngc_stmt; DEALLOCATE PREPARE ngc_stmt;
-- expenses
SET @ngc_sql := IF((SELECT COUNT(*) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'expenses' AND INDEX_NAME = 'idx_exp_business_expense_date') > 0, 'ALTER TABLE expenses DROP INDEX idx_exp_business_expense_date', 'DO 0');
PREPARE ngc_stmt FROM @ngc_sql; EXECUTE ngc_stmt; DEALLOCATE PREPARE ngc_stmt;
SET @ngc_sql := IF((SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'expenses' AND COLUMN_NAME = 'business_id') > 0, 'ALTER TABLE expenses DROP COLUMN business_id', 'DO 0');
PREPARE ngc_stmt FROM @ngc_sql; EXECUTE ngc_stmt; DEALLOCATE PREPARE ngc_stmt;
-- funds_transactions
SET @ngc_sql := IF((SELECT COUNT(*) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'funds_transactions' AND INDEX_NAME = 'uq_ft_business_row') > 0, 'ALTER TABLE funds_transactions DROP INDEX uq_ft_business_row', 'DO 0');
PREPARE ngc_stmt FROM @ngc_sql; EXECUTE ngc_stmt; DEALLOCATE PREPARE ngc_stmt;
SET @ngc_sql := IF((SELECT COUNT(*) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'funds_transactions' AND INDEX_NAME = 'idx_ft_business_txn_date') > 0, 'ALTER TABLE funds_transactions DROP INDEX idx_ft_business_txn_date', 'DO 0');
PREPARE ngc_stmt FROM @ngc_sql; EXECUTE ngc_stmt; DEALLOCATE PREPARE ngc_stmt;
SET @ngc_sql := IF((SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'funds_transactions' AND COLUMN_NAME = 'business_id') > 0, 'ALTER TABLE funds_transactions DROP COLUMN business_id', 'DO 0');
PREPARE ngc_stmt FROM @ngc_sql; EXECUTE ngc_stmt; DEALLOCATE PREPARE ngc_stmt;
-- supplier_payments
SET @ngc_sql := IF((SELECT COUNT(*) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'supplier_payments' AND INDEX_NAME = 'idx_sp_business_payment_date') > 0, 'ALTER TABLE supplier_payments DROP INDEX idx_sp_business_payment_date', 'DO 0');
PREPARE ngc_stmt FROM @ngc_sql; EXECUTE ngc_stmt; DEALLOCATE PREPARE ngc_stmt;
SET @ngc_sql := IF((SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'supplier_payments' AND COLUMN_NAME = 'business_id') > 0, 'ALTER TABLE supplier_payments DROP COLUMN business_id', 'DO 0');
PREPARE ngc_stmt FROM @ngc_sql; EXECUTE ngc_stmt; DEALLOCATE PREPARE ngc_stmt;
-- import_batches
SET @ngc_sql := IF((SELECT COUNT(*) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'import_batches' AND INDEX_NAME = 'uq_ib_business_row') > 0, 'ALTER TABLE import_batches DROP INDEX uq_ib_business_row', 'DO 0');
PREPARE ngc_stmt FROM @ngc_sql; EXECUTE ngc_stmt; DEALLOCATE PREPARE ngc_stmt;
SET @ngc_sql := IF((SELECT COUNT(*) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'import_batches' AND INDEX_NAME = 'idx_ib_business_created_at') > 0, 'ALTER TABLE import_batches DROP INDEX idx_ib_business_created_at', 'DO 0');
PREPARE ngc_stmt FROM @ngc_sql; EXECUTE ngc_stmt; DEALLOCATE PREPARE ngc_stmt;
SET @ngc_sql := IF((SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'import_batches' AND COLUMN_NAME = 'business_id') > 0, 'ALTER TABLE import_batches DROP COLUMN business_id', 'DO 0');
PREPARE ngc_stmt FROM @ngc_sql; EXECUTE ngc_stmt; DEALLOCATE PREPARE ngc_stmt;
-- import_rows
SET @ngc_sql := IF((SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'import_rows' AND COLUMN_NAME = 'business_id') > 0, 'ALTER TABLE import_rows DROP COLUMN business_id', 'DO 0');
PREPARE ngc_stmt FROM @ngc_sql; EXECUTE ngc_stmt; DEALLOCATE PREPARE ngc_stmt;

-- Audit log and users
SET @ngc_sql := IF((SELECT COUNT(*) FROM information_schema.TABLE_CONSTRAINTS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'audit_logs' AND CONSTRAINT_NAME = 'fk_audit_logs_business' AND CONSTRAINT_TYPE = 'FOREIGN KEY') > 0, 'ALTER TABLE audit_logs DROP FOREIGN KEY fk_audit_logs_business', 'DO 0');
PREPARE ngc_stmt FROM @ngc_sql; EXECUTE ngc_stmt; DEALLOCATE PREPARE ngc_stmt;
SET @ngc_sql := IF((SELECT COUNT(*) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'audit_logs' AND INDEX_NAME = 'idx_audit_logs_business_created') > 0, 'ALTER TABLE audit_logs DROP INDEX idx_audit_logs_business_created', 'DO 0');
PREPARE ngc_stmt FROM @ngc_sql; EXECUTE ngc_stmt; DEALLOCATE PREPARE ngc_stmt;
SET @ngc_sql := IF((SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'audit_logs' AND COLUMN_NAME = 'business_id') > 0, 'ALTER TABLE audit_logs DROP COLUMN business_id', 'DO 0');
PREPARE ngc_stmt FROM @ngc_sql; EXECUTE ngc_stmt; DEALLOCATE PREPARE ngc_stmt;
SET @ngc_sql := IF((SELECT COUNT(*) FROM information_schema.TABLE_CONSTRAINTS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'users' AND CONSTRAINT_NAME = 'fk_users_business' AND CONSTRAINT_TYPE = 'FOREIGN KEY') > 0, 'ALTER TABLE users DROP FOREIGN KEY fk_users_business', 'DO 0');
PREPARE ngc_stmt FROM @ngc_sql; EXECUTE ngc_stmt; DEALLOCATE PREPARE ngc_stmt;
SET @ngc_sql := IF((SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'users' AND COLUMN_NAME = 'business_id') > 0, 'ALTER TABLE users DROP COLUMN business_id', 'DO 0');
PREPARE ngc_stmt FROM @ngc_sql; EXECUTE ngc_stmt; DEALLOCATE PREPARE ngc_stmt;

-- The switch permission (and its grants)
DELETE rp FROM role_permissions rp JOIN permissions p ON p.id = rp.permission_id WHERE p.code = 'businesses.switch';
DELETE FROM permissions WHERE code = 'businesses.switch';

DROP TABLE IF EXISTS business_settings;
DROP TABLE IF EXISTS businesses;

-- The 0011 / 0012 triggers as they were
DELIMITER $$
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

DELETE FROM schema_migrations WHERE migration = '0013_businesses';
