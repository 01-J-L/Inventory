-- =====================================================================
-- SAMPLE DATA - FOR DEVELOPMENT AND TRAINING ONLY
-- =====================================================================
-- Every record here is fictional and is named or numbered "SAMPLE" so it
-- can never be mistaken for a Naturganic Corpo record. None of it comes
-- from the workbook. "php bin/seed.php --sample" refuses to load it when
-- APP_ENV=production.
--
-- Requires: migrations, seeders 01-03, and an active Admin account
-- (php bin/install.php). Load it once into a development database.
--
-- What it creates, and the figures the tests check:
--   SAMPLE Herbal Tea 100g : bought 50 @ 100.00, sold 5   -> stock 45
--   SAMPLE Organic Soap    : bought 30 for 1,700.00 (line discount 100.00),
--                            sold 10 + 2                   -> stock 18
--   SO-SAMPLE-0001 (SAMPLE Distributor): total 1,650.00, paid 1,000.00,
--                            balance 650.00, profit 583.33
--   SO-SAMPLE-0002 (walk-in, cash 200.00, change 10.00): total 190.00
--   SAMPLE Petty Cash: 20,000 - 6,700 + 1,000 + 190 - 1,250 = 13,240.00
-- =====================================================================

SET @admin := (
    SELECT u.id FROM users u JOIN roles r ON r.id = u.role_id
     WHERE r.code = 'admin' AND u.is_active = 1
     ORDER BY u.id LIMIT 1
);

-- ---------------------------------------------------------------------
-- Master data
-- ---------------------------------------------------------------------
INSERT INTO product_categories (name, description) VALUES
('SAMPLE Category', 'Sample data - not a real category');
SET @cat := LAST_INSERT_ID();

INSERT INTO suppliers (name, contact_person, phone, notes, created_by) VALUES
('SAMPLE Supplier Co.', 'Sample Contact', '0900-000-0000', 'Sample data - not a real supplier', @admin);
SET @sup := LAST_INSERT_ID();

INSERT INTO distributors (name, distributor_type, credit_allowed, notes, created_by) VALUES
('SAMPLE Distributor', 'distributor', 1, 'Sample data - not a real distributor', @admin);
SET @dist := LAST_INSERT_ID();

INSERT INTO financial_accounts (name, account_type) VALUES ('SAMPLE Petty Cash', 'cash');
SET @acct := LAST_INSERT_ID();

INSERT INTO expense_categories (name) VALUES ('SAMPLE Utilities');
SET @expcat := LAST_INSERT_ID();

INSERT INTO products (sku, name, description, category_id, supplier_id, unit, cost_price, selling_price, reorder_level, status, created_by)
VALUES ('SAMPLE-0001', 'SAMPLE Herbal Tea 100g', 'Sample data - not a real product', @cat, @sup, 'pack', 100.00, 150.00, 10, 'active', @admin);
SET @p1 := LAST_INSERT_ID();

INSERT INTO products (sku, name, description, category_id, supplier_id, unit, cost_price, selling_price, reorder_level, status, created_by)
VALUES ('SAMPLE-0002', 'SAMPLE Organic Soap', 'Sample data - not a real product', @cat, @sup, 'piece', 60.00, 95.00, 20, 'active', @admin);
SET @p2 := LAST_INSERT_ID();

-- ---------------------------------------------------------------------
-- Opening balance of the sample cash account
-- ---------------------------------------------------------------------
INSERT INTO funds_transactions (financial_account_id, txn_date, direction, amount, txn_type, description, created_by)
VALUES (@acct, '2026-01-02', 'in', 20000.00, 'opening_balance', 'SAMPLE opening balance', @admin);

-- ---------------------------------------------------------------------
-- Purchase (stock-in), paid in full
-- ---------------------------------------------------------------------
INSERT INTO purchases (po_number, supplier_id, supplier_invoice_no, purchase_date, subtotal, discount, total,
                       amount_paid, payment_status, remarks, created_by)
VALUES ('PO-SAMPLE-0001', @sup, 'SAMPLE-INV-001', '2026-01-05', 6700.00, 0.00, 6700.00,
        6700.00, 'paid', 'Sample data', @admin);
SET @po := LAST_INSERT_ID();

INSERT INTO purchase_items (purchase_id, product_id, qty, unit_cost, discount, line_total)
VALUES (@po, @p1, 50, 100.00, 0.00, 5000.00);
SET @pi1 := LAST_INSERT_ID();
INSERT INTO inventory_movements (product_id, movement_type, qty_change, unit_cost, source_type, source_id, created_by)
VALUES (@p1, 'purchase', 50, 100.0000, 'purchase_items', @pi1, @admin);

INSERT INTO purchase_items (purchase_id, product_id, qty, unit_cost, discount, line_total)
VALUES (@po, @p2, 30, 60.00, 100.00, 1700.00);
SET @pi2 := LAST_INSERT_ID();
INSERT INTO inventory_movements (product_id, movement_type, qty_change, unit_cost, source_type, source_id, created_by)
VALUES (@p2, 'purchase', 30, 56.6667, 'purchase_items', @pi2, @admin);

-- Moving weighted average cost after the first purchase (stock was 0).
UPDATE products SET avg_cost = 100.0000 WHERE id = @p1;
UPDATE products SET avg_cost = 56.6667  WHERE id = @p2;

INSERT INTO supplier_payments (supplier_id, purchase_id, financial_account_id, payment_date, amount,
                               payment_method, reference_no, remarks, created_by)
VALUES (@sup, @po, @acct, '2026-01-05', 6700.00, 'cash', NULL, 'Sample data', @admin);
SET @sp := LAST_INSERT_ID();
INSERT INTO funds_transactions (financial_account_id, txn_date, direction, amount, txn_type, source_type, source_id, description, created_by)
VALUES (@acct, '2026-01-05', 'out', 6700.00, 'supplier_payment', 'supplier_payments', @sp, 'SAMPLE payment for PO-SAMPLE-0001', @admin);

-- ---------------------------------------------------------------------
-- Sale on account to the sample distributor, partly paid by GCash
-- ---------------------------------------------------------------------
INSERT INTO sales_orders (order_number, customer_type, distributor_id, order_date, subtotal, order_discount,
                          total, amount_paid, payment_status, remarks, created_by)
VALUES ('SO-SAMPLE-0001', 'distributor', @dist, '2026-01-06 02:30:00', 1650.00, 0.00,
        1650.00, 1000.00, 'partial', 'Sample data', @admin);
SET @so1 := LAST_INSERT_ID();

INSERT INTO sales_order_items (sales_order_id, product_id, qty, unit_price, unit_cost, discount, line_total, line_cost, line_profit)
VALUES (@so1, @p1, 5, 150.00, 100.0000, 0.00, 750.00, 500.00, 250.00);
SET @si1 := LAST_INSERT_ID();
INSERT INTO inventory_movements (product_id, movement_type, qty_change, unit_cost, source_type, source_id, created_by)
VALUES (@p1, 'sale', -5, 100.0000, 'sales_order_items', @si1, @admin);

INSERT INTO sales_order_items (sales_order_id, product_id, qty, unit_price, unit_cost, discount, line_total, line_cost, line_profit)
VALUES (@so1, @p2, 10, 95.00, 56.6667, 50.00, 900.00, 566.67, 333.33);
SET @si2 := LAST_INSERT_ID();
INSERT INTO inventory_movements (product_id, movement_type, qty_change, unit_cost, source_type, source_id, created_by)
VALUES (@p2, 'sale', -10, 56.6667, 'sales_order_items', @si2, @admin);

INSERT INTO payments (sales_order_id, distributor_id, financial_account_id, payment_date, payment_method, amount,
                      reference_no, remarks, created_by)
VALUES (@so1, @dist, @acct, '2026-01-06 02:31:00', 'gcash', 1000.00, 'SAMPLE-GCASH-0001', 'Sample data', @admin);
SET @pay1 := LAST_INSERT_ID();
INSERT INTO funds_transactions (financial_account_id, txn_date, direction, amount, txn_type, source_type, source_id, reference_no, description, created_by)
VALUES (@acct, '2026-01-06', 'in', 1000.00, 'sale_payment', 'payments', @pay1, 'SAMPLE-GCASH-0001', 'SAMPLE payment for SO-SAMPLE-0001', @admin);

-- ---------------------------------------------------------------------
-- Walk-in cash sale with change
-- ---------------------------------------------------------------------
INSERT INTO sales_orders (order_number, customer_type, distributor_id, customer_name, order_date, subtotal,
                          order_discount, total, amount_paid, payment_status, remarks, created_by)
VALUES ('SO-SAMPLE-0002', 'walk_in', NULL, 'SAMPLE Walk-in Customer', '2026-01-06 05:10:00', 190.00,
        0.00, 190.00, 190.00, 'paid', 'Sample data', @admin);
SET @so2 := LAST_INSERT_ID();

INSERT INTO sales_order_items (sales_order_id, product_id, qty, unit_price, unit_cost, discount, line_total, line_cost, line_profit)
VALUES (@so2, @p2, 2, 95.00, 56.6667, 0.00, 190.00, 113.33, 76.67);
SET @si3 := LAST_INSERT_ID();
INSERT INTO inventory_movements (product_id, movement_type, qty_change, unit_cost, source_type, source_id, created_by)
VALUES (@p2, 'sale', -2, 56.6667, 'sales_order_items', @si3, @admin);

INSERT INTO payments (sales_order_id, financial_account_id, payment_date, payment_method, amount,
                      amount_tendered, change_due, remarks, created_by)
VALUES (@so2, @acct, '2026-01-06 05:10:30', 'cash', 190.00, 200.00, 10.00, 'Sample data', @admin);
SET @pay2 := LAST_INSERT_ID();
INSERT INTO funds_transactions (financial_account_id, txn_date, direction, amount, txn_type, source_type, source_id, description, created_by)
VALUES (@acct, '2026-01-06', 'in', 190.00, 'sale_payment', 'payments', @pay2, 'SAMPLE payment for SO-SAMPLE-0002', @admin);

-- ---------------------------------------------------------------------
-- Expense
-- ---------------------------------------------------------------------
INSERT INTO expenses (expense_category_id, financial_account_id, expense_date, description, amount, payment_method, created_by)
VALUES (@expcat, @acct, '2026-01-07', 'SAMPLE electricity bill', 1250.00, 'cash', @admin);
SET @exp := LAST_INSERT_ID();
INSERT INTO funds_transactions (financial_account_id, txn_date, direction, amount, txn_type, source_type, source_id, description, created_by)
VALUES (@acct, '2026-01-07', 'out', 1250.00, 'expense', 'expenses', @exp, 'SAMPLE electricity bill', @admin);

-- ---------------------------------------------------------------------
INSERT INTO audit_logs (user_id, action, entity_type, after_json)
VALUES (@admin, 'sample_data.loaded', 'database', JSON_OBJECT('note', 'Development sample data loaded'));

-- One audit entry per sample transaction, as the screens would write.
INSERT INTO audit_logs (user_id, action, entity_type, entity_id, after_json) VALUES
(@admin, 'purchase.recorded', 'purchases', @po, JSON_OBJECT('po_number', 'PO-SAMPLE-0001', 'sample', TRUE)),
(@admin, 'sale.completed', 'sales_orders', @so1, JSON_OBJECT('order_number', 'SO-SAMPLE-0001', 'sample', TRUE)),
(@admin, 'sale.completed', 'sales_orders', @so2, JSON_OBJECT('order_number', 'SO-SAMPLE-0002', 'sample', TRUE)),
(@admin, 'expense.posted', 'expenses', @exp, JSON_OBJECT('description', 'SAMPLE electricity bill', 'sample', TRUE));
