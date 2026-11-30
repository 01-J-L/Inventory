-- =====================================================================
-- 0008  Record protection
-- =====================================================================
-- Brief: "Do not allow users to delete completed sales directly" and
-- "Do not delete important business records without an authorized process."
-- The application enforces this, and these triggers enforce it again in
-- the database, so not even a query typed into phpMyAdmin can quietly
-- rewrite history. Corrections go through void / reversal records.
--
--   * no DELETE on business tables
--   * no UPDATE at all on lines and on the money ledger
--   * on document headers, the amounts and parties are frozen; only the
--     status, payment progress, void/reversal fields and remarks may change
-- =====================================================================

DELIMITER $$

-- ---------- Money ledger: append-only ---------------------------------
CREATE TRIGGER trg_funds_transactions_bu BEFORE UPDATE ON funds_transactions FOR EACH ROW
BEGIN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Funds transactions cannot be changed. Post a reversal instead.';
END$$

CREATE TRIGGER trg_funds_transactions_bd BEFORE DELETE ON funds_transactions FOR EACH ROW
BEGIN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Funds transactions cannot be deleted. Post a reversal instead.';
END$$

-- ---------- Document lines: immutable ---------------------------------
CREATE TRIGGER trg_purchase_items_bu BEFORE UPDATE ON purchase_items FOR EACH ROW
BEGIN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Purchase lines cannot be changed. Reverse the purchase instead.';
END$$

CREATE TRIGGER trg_purchase_items_bd BEFORE DELETE ON purchase_items FOR EACH ROW
BEGIN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Purchase lines cannot be deleted. Reverse the purchase instead.';
END$$

CREATE TRIGGER trg_sales_order_items_bu BEFORE UPDATE ON sales_order_items FOR EACH ROW
BEGIN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Sale lines cannot be changed. Void the sale instead.';
END$$

CREATE TRIGGER trg_sales_order_items_bd BEFORE DELETE ON sales_order_items FOR EACH ROW
BEGIN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Sale lines cannot be deleted. Void the sale instead.';
END$$

-- ---------- Sales orders ---------------------------------------------
CREATE TRIGGER trg_sales_orders_bu BEFORE UPDATE ON sales_orders FOR EACH ROW
BEGIN
    IF NOT (NEW.order_number <=> OLD.order_number
        AND NEW.customer_type <=> OLD.customer_type
        AND NEW.distributor_id <=> OLD.distributor_id
        AND NEW.order_date <=> OLD.order_date
        AND NEW.subtotal <=> OLD.subtotal
        AND NEW.order_discount <=> OLD.order_discount
        AND NEW.total <=> OLD.total
        AND NEW.created_by <=> OLD.created_by) THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'A completed sale''s customer, date and amounts cannot be changed. Void it instead.';
    END IF;
    IF OLD.status = 'voided' AND NEW.status <> 'voided' THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'A voided sale cannot be reopened.';
    END IF;
END$$

CREATE TRIGGER trg_sales_orders_bd BEFORE DELETE ON sales_orders FOR EACH ROW
BEGIN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Sales cannot be deleted. Void the sale instead.';
END$$

-- ---------- Purchases -------------------------------------------------
CREATE TRIGGER trg_purchases_bu BEFORE UPDATE ON purchases FOR EACH ROW
BEGIN
    IF NOT (NEW.po_number <=> OLD.po_number
        AND NEW.supplier_id <=> OLD.supplier_id
        AND NEW.purchase_date <=> OLD.purchase_date
        AND NEW.subtotal <=> OLD.subtotal
        AND NEW.discount <=> OLD.discount
        AND NEW.total <=> OLD.total
        AND NEW.created_by <=> OLD.created_by) THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'A saved purchase''s supplier, date and amounts cannot be changed. Reverse it instead.';
    END IF;
    IF OLD.status = 'reversed' AND NEW.status <> 'reversed' THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'A reversed purchase cannot be reopened.';
    END IF;
END$$

CREATE TRIGGER trg_purchases_bd BEFORE DELETE ON purchases FOR EACH ROW
BEGIN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Purchases cannot be deleted. Reverse the purchase instead.';
END$$

-- ---------- Payments, supplier payments, expenses ---------------------
CREATE TRIGGER trg_payments_bu BEFORE UPDATE ON payments FOR EACH ROW
BEGIN
    IF NOT (NEW.sales_order_id <=> OLD.sales_order_id
        AND NEW.distributor_id <=> OLD.distributor_id
        AND NEW.financial_account_id <=> OLD.financial_account_id
        AND NEW.payment_date <=> OLD.payment_date
        AND NEW.payment_method <=> OLD.payment_method
        AND NEW.amount <=> OLD.amount
        AND NEW.amount_tendered <=> OLD.amount_tendered
        AND NEW.change_due <=> OLD.change_due) THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'A posted payment cannot be changed. Reverse it instead.';
    END IF;
    IF OLD.status = 'reversed' AND NEW.status <> 'reversed' THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'A reversed payment cannot be reopened.';
    END IF;
END$$

CREATE TRIGGER trg_payments_bd BEFORE DELETE ON payments FOR EACH ROW
BEGIN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Payments cannot be deleted. Reverse the payment instead.';
END$$

CREATE TRIGGER trg_supplier_payments_bu BEFORE UPDATE ON supplier_payments FOR EACH ROW
BEGIN
    IF NOT (NEW.supplier_id <=> OLD.supplier_id
        AND NEW.purchase_id <=> OLD.purchase_id
        AND NEW.financial_account_id <=> OLD.financial_account_id
        AND NEW.payment_date <=> OLD.payment_date
        AND NEW.amount <=> OLD.amount
        AND NEW.payment_method <=> OLD.payment_method) THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'A posted supplier payment cannot be changed. Reverse it instead.';
    END IF;
    IF OLD.status = 'reversed' AND NEW.status <> 'reversed' THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'A reversed supplier payment cannot be reopened.';
    END IF;
END$$

CREATE TRIGGER trg_supplier_payments_bd BEFORE DELETE ON supplier_payments FOR EACH ROW
BEGIN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Supplier payments cannot be deleted. Reverse the payment instead.';
END$$

CREATE TRIGGER trg_expenses_bu BEFORE UPDATE ON expenses FOR EACH ROW
BEGIN
    IF NOT (NEW.expense_category_id <=> OLD.expense_category_id
        AND NEW.financial_account_id <=> OLD.financial_account_id
        AND NEW.expense_date <=> OLD.expense_date
        AND NEW.amount <=> OLD.amount
        AND NEW.payment_method <=> OLD.payment_method) THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'A posted expense''s amount, date, category and account cannot be changed. Reverse it instead.';
    END IF;
    IF OLD.status = 'reversed' AND NEW.status <> 'reversed' THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'A reversed expense cannot be reopened.';
    END IF;
END$$

CREATE TRIGGER trg_expenses_bd BEFORE DELETE ON expenses FOR EACH ROW
BEGIN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Expenses cannot be deleted. Reverse the expense instead.';
END$$

-- ---------- Master records: deactivate, never delete ------------------
CREATE TRIGGER trg_users_bd BEFORE DELETE ON users FOR EACH ROW
BEGIN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Users cannot be deleted. Deactivate the account instead.';
END$$

-- Brief, Phase 12: "Prevent the system from disabling or deleting the last
-- active administrator account."
CREATE TRIGGER trg_users_bu BEFORE UPDATE ON users FOR EACH ROW
BEGIN
    DECLARE v_admin_role TINYINT UNSIGNED;
    DECLARE v_other_admins INT;

    SELECT id INTO v_admin_role FROM roles WHERE code = 'admin';

    IF OLD.role_id = v_admin_role AND OLD.is_active = 1
       AND (NEW.role_id <> v_admin_role OR NEW.is_active = 0) THEN
        SELECT COUNT(*) INTO v_other_admins
          FROM users
         WHERE role_id = v_admin_role AND is_active = 1 AND id <> OLD.id;
        IF v_other_admins = 0 THEN
            SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'The last active Admin cannot be deactivated or moved to another role.';
        END IF;
    END IF;
END$$

CREATE TRIGGER trg_suppliers_bd BEFORE DELETE ON suppliers FOR EACH ROW
BEGIN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Suppliers cannot be deleted. Set the status to inactive instead.';
END$$

CREATE TRIGGER trg_distributors_bd BEFORE DELETE ON distributors FOR EACH ROW
BEGIN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Distributors cannot be deleted. Set the status to inactive instead.';
END$$

CREATE TRIGGER trg_roles_bd BEFORE DELETE ON roles FOR EACH ROW
BEGIN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'The four system roles cannot be deleted.';
END$$

DELIMITER ;
