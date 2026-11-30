-- =====================================================================
-- 0009  More master records: deactivate, never delete (Phase 10)
-- =====================================================================
-- Financial accounts, expense categories and product categories are
-- referenced by history (funds ledger, expenses, products). Like suppliers
-- and distributors they are deactivated, never deleted, even from
-- phpMyAdmin.
-- =====================================================================

DELIMITER $$

CREATE TRIGGER trg_financial_accounts_bd BEFORE DELETE ON financial_accounts FOR EACH ROW
BEGIN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Financial accounts cannot be deleted. Deactivate the account instead.';
END$$

CREATE TRIGGER trg_expense_categories_bd BEFORE DELETE ON expense_categories FOR EACH ROW
BEGIN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Expense categories cannot be deleted. Deactivate the category instead.';
END$$

CREATE TRIGGER trg_product_categories_bd BEFORE DELETE ON product_categories FOR EACH ROW
BEGIN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Product categories cannot be deleted. Deactivate the category instead.';
END$$

DELIMITER ;
