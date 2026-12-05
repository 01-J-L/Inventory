#!/usr/bin/env python3
"""Generates database/migrations/0013_businesses.sql (guarded, re-runnable).

    python3 scripts/gen_0013_businesses.py > database/migrations/0013_businesses.sql
"""
import sys

# table -> (short alias for constraint names, date column for the listing index or None)
TABLES = [
    ("product_categories", "pcat", None),
    ("suppliers", "sup", None),
    ("products", "prod", None),
    ("distributors", "dist", None),
    ("financial_accounts", "facc", None),
    ("expense_categories", "ecat", None),
    ("purchases", "pur", "purchase_date"),
    ("purchase_items", "puri", None),
    ("sales_orders", "so", "order_date"),
    ("sales_order_items", "soi", None),
    ("payments", "pay", "payment_date"),
    ("inventory_movements", "im", "created_at"),
    ("product_cost_history", "pch", "changed_at"),
    ("distributor_inventory", "dinv", None),
    ("distributor_inventory_movements", "dim", "created_at"),
    ("distributor_sales", "ds", "sale_date"),
    ("distributor_sale_items", "dsi", None),
    ("distributor_sale_payments", "dsp", "payment_date"),
    ("expenses", "exp", "expense_date"),
    ("funds_transactions", "ft", "txn_date"),
    ("supplier_payments", "sp", "payment_date"),
    ("import_batches", "ib", "created_at"),
    ("import_rows", "ir", None),
]
ALIAS = {t: a for t, a, _ in TABLES}

# Referenced by other business tables: get UNIQUE (business_id, id) as the composite FK target.
PARENTS = ["product_categories", "suppliers", "products", "distributors", "financial_accounts",
           "expense_categories", "purchases", "sales_orders", "funds_transactions",
           "distributor_sales", "import_batches"]

# child table -> [(column, parent table)]
COMPOSITE = {
    "products": [("category_id", "product_categories"), ("supplier_id", "suppliers")],
    "purchases": [("supplier_id", "suppliers")],
    "purchase_items": [("purchase_id", "purchases"), ("product_id", "products")],
    "sales_orders": [("distributor_id", "distributors")],
    "sales_order_items": [("sales_order_id", "sales_orders"), ("product_id", "products")],
    "payments": [("sales_order_id", "sales_orders"), ("distributor_id", "distributors"),
                 ("financial_account_id", "financial_accounts")],
    "inventory_movements": [("product_id", "products")],
    "product_cost_history": [("product_id", "products")],
    "distributor_inventory": [("distributor_id", "distributors"), ("product_id", "products")],
    "distributor_inventory_movements": [("distributor_id", "distributors"), ("product_id", "products")],
    "distributor_sales": [("distributor_id", "distributors")],
    "distributor_sale_items": [("distributor_sale_id", "distributor_sales"), ("product_id", "products")],
    "distributor_sale_payments": [("distributor_sale_id", "distributor_sales")],
    "expenses": [("expense_category_id", "expense_categories"), ("financial_account_id", "financial_accounts")],
    "funds_transactions": [("financial_account_id", "financial_accounts"), ("reverses_id", "funds_transactions")],
    "supplier_payments": [("supplier_id", "suppliers"), ("purchase_id", "purchases"),
                          ("financial_account_id", "financial_accounts")],
    "import_rows": [("import_batch_id", "import_batches")],
}

# Global unique keys that become unique per business: table -> [(old index, new index, columns)]
PER_BUSINESS_UNIQUE = {
    "products": [("uq_products_name", "uq_products_business_name", "name"),
                 ("uq_products_sku", "uq_products_business_sku", "sku"),
                 ("uq_products_barcode", "uq_products_business_barcode", "barcode")],
    "product_categories": [("uq_product_categories_name", "uq_product_categories_business_name", "name")],
    "suppliers": [("uq_suppliers_name", "uq_suppliers_business_name", "name")],
    "distributors": [("uq_distributors_name", "uq_distributors_business_name", "name")],
    "expense_categories": [("uq_expense_categories_name", "uq_expense_categories_business_name", "name")],
    "financial_accounts": [("uq_financial_accounts_name", "uq_financial_accounts_business_name", "name")],
    "purchases": [("uq_purchases_po_number", "uq_purchases_business_po_number", "po_number")],
    "sales_orders": [("uq_sales_orders_number", "uq_sales_orders_business_number", "order_number")],
    "distributor_sales": [("uq_distributor_sales_number", "uq_distributor_sales_business_number", "sale_number")],
}

out = []
w = out.append


def guarded(condition_sql: str, then_sql: str) -> None:
    then_sql = then_sql.replace("'", "''")
    w(f"SET @ngc_sql := IF({condition_sql}, '{then_sql}', 'DO 0');")
    w("PREPARE ngc_stmt FROM @ngc_sql;")
    w("EXECUTE ngc_stmt;")
    w("DEALLOCATE PREPARE ngc_stmt;")
    w("")


def col_missing(table, col):
    return (f"(SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() "
            f"AND TABLE_NAME = '{table}' AND COLUMN_NAME = '{col}') = 0")


def index_missing(table, idx):
    return (f"(SELECT COUNT(*) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() "
            f"AND TABLE_NAME = '{table}' AND INDEX_NAME = '{idx}') = 0")


def index_exists(table, idx):
    return index_missing(table, idx).replace(") = 0", ") > 0")


def fk_missing(table, name):
    return (f"(SELECT COUNT(*) FROM information_schema.TABLE_CONSTRAINTS WHERE TABLE_SCHEMA = DATABASE() "
            f"AND TABLE_NAME = '{table}' AND CONSTRAINT_NAME = '{name}' AND CONSTRAINT_TYPE = 'FOREIGN KEY') = 0")


def check_len(name):
    assert len(name) <= 64, name
    return name


w("""-- =====================================================================
-- 0013  Two businesses in one system: KMB and Naturganic
-- =====================================================================
-- Every operational and financial record now belongs to exactly one
-- business. One shared database, no duplicated tables:
--
--  * businesses            KMB and Naturganic (Naturganic keeps id 1).
--  * business_settings     per-business company/receipt/numbering values
--                          (company name, address, TIN, receipt text,
--                          SKU/order prefixes). Other settings stay global.
--  * users.business_id     the business a user is assigned to. Warehouse
--                          Staff and Finance only ever see that business;
--                          Admin and Owner can switch (permission
--                          businesses.switch) and start in it.
--  * business_id on all 23 business-owned tables. Every existing row is
--    assigned to Naturganic (id 1) by the column default while the column
--    is added -- no row is updated, deleted, copied or renumbered, so ids,
--    receipts, balances, cost history and audit entries are unchanged.
--    The default is then removed: a new row that does not say which
--    business it belongs to is rejected instead of silently landing in
--    Naturganic.
--  * Composite foreign keys (business_id, x_id) -> parent (business_id, id):
--    a KMB sale line cannot point at a Naturganic product, a KMB expense
--    cannot be paid from a Naturganic account, and so on, whatever the
--    application does.
--  * Names, SKUs, barcodes and document numbers are unique per business
--    (both businesses may have "Product A" with their own prices).
--  * A record cannot be moved to the other business (triggers).
--  * audit_logs.business_id: the business an action happened in; NULL for
--    system-wide actions (sign-ins, users, global settings). Entries made
--    before this update are labelled Naturganic, the only business then.
--
-- Safe to run again (every step checks first). Rollback:
-- database/rollback/0013_down.sql (only while KMB has no records).
-- =====================================================================
""")

w("""CREATE TABLE IF NOT EXISTS businesses (
    id             INT UNSIGNED     NOT NULL,
    code           VARCHAR(20)      NOT NULL COMMENT 'Stable identifier used by the application (NATURGANIC, KMB)',
    name           VARCHAR(100)     NOT NULL,
    number_prefix  VARCHAR(10)      NULL COMMENT 'Put in front of sale/purchase/distributor-sale numbers; NULL keeps the original numbering',
    theme          VARCHAR(20)      NOT NULL DEFAULT 'green' COMMENT 'Switcher button colour',
    is_active      TINYINT(1)       NOT NULL DEFAULT 1,
    sort_order     SMALLINT UNSIGNED NOT NULL DEFAULT 0,
    created_at     DATETIME         NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at     DATETIME         NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_businesses_code (code),
    UNIQUE KEY uq_businesses_name (name),
    CONSTRAINT chk_businesses_code CHECK (code REGEXP '^[A-Z0-9_]+$'),
    CONSTRAINT chk_businesses_prefix CHECK (number_prefix IS NULL OR number_prefix REGEXP '^[A-Z0-9]{1,10}$')
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Naturganic keeps id 1 so every existing record belongs to it; its numbering is unchanged.
INSERT INTO businesses (id, code, name, number_prefix, theme, is_active, sort_order)
SELECT 1, 'NATURGANIC', 'Naturganic', NULL, 'green', 1, 2 FROM DUAL
 WHERE NOT EXISTS (SELECT 1 FROM businesses WHERE id = 1 OR code = 'NATURGANIC');
INSERT INTO businesses (id, code, name, number_prefix, theme, is_active, sort_order)
SELECT 2, 'KMB', 'KMB', 'KMB', 'blue', 1, 1 FROM DUAL
 WHERE NOT EXISTS (SELECT 1 FROM businesses WHERE id = 2 OR code = 'KMB');

CREATE TABLE IF NOT EXISTS business_settings (
    business_id    INT UNSIGNED  NOT NULL,
    setting_key    VARCHAR(100)  NOT NULL,
    setting_value  TEXT          NULL,
    updated_by     INT UNSIGNED  NULL,
    updated_at     DATETIME      NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (business_id, setting_key),
    CONSTRAINT fk_business_settings_business FOREIGN KEY (business_id) REFERENCES businesses (id) ON DELETE RESTRICT,
    CONSTRAINT fk_business_settings_updated_by FOREIGN KEY (updated_by) REFERENCES users (id) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Naturganic keeps its current values; KMB starts with its own name and SKU prefix.
INSERT INTO business_settings (business_id, setting_key, setting_value)
SELECT 1, s.setting_key, s.setting_value
  FROM system_settings s
 WHERE s.setting_key IN ('company.name','company.address','company.email','company.phone','company.tin',
                         'receipt.header','receipt.footer','receipt.type','receipt.vat_registered',
                         'inventory.sku_prefix','inventory.default_reorder_level','sales.order_prefix','sales.purchase_prefix')
   AND NOT EXISTS (SELECT 1 FROM business_settings b WHERE b.business_id = 1 AND b.setting_key = s.setting_key);

INSERT INTO business_settings (business_id, setting_key, setting_value)
SELECT 2, s.setting_key,
       CASE s.setting_key
            WHEN 'company.name' THEN 'KMB'
            WHEN 'inventory.sku_prefix' THEN 'KMB-'
            WHEN 'company.address' THEN ''
            WHEN 'company.email' THEN ''
            WHEN 'company.phone' THEN ''
            WHEN 'company.tin' THEN ''
            WHEN 'receipt.header' THEN ''
            WHEN 'receipt.vat_registered' THEN '0'
            WHEN 'receipt.type' THEN 'acknowledgement'
            ELSE s.setting_value END
  FROM system_settings s
 WHERE s.setting_key IN ('company.name','company.address','company.email','company.phone','company.tin',
                         'receipt.header','receipt.footer','receipt.type','receipt.vat_registered',
                         'inventory.sku_prefix','inventory.default_reorder_level','sales.order_prefix','sales.purchase_prefix')
   AND NOT EXISTS (SELECT 1 FROM business_settings b WHERE b.business_id = 2 AND b.setting_key = s.setting_key);
""")

# --- users: assigned business ---------------------------------------------
w("-- ---------------------------------------------------------------------")
w("-- Users: the business each account is assigned to (existing users: Naturganic)")
w("-- ---------------------------------------------------------------------")
guarded(col_missing("users", "business_id"),
        "ALTER TABLE users ADD COLUMN business_id INT UNSIGNED NOT NULL DEFAULT 1 "
        "COMMENT 'Assigned business. Staff without businesses.switch only ever see this business' AFTER role_id")
w("ALTER TABLE users ALTER COLUMN business_id DROP DEFAULT;")
w("")
guarded(fk_missing("users", "fk_users_business"),
        "ALTER TABLE users ADD CONSTRAINT fk_users_business FOREIGN KEY (business_id) REFERENCES businesses (id) ON DELETE RESTRICT")

# --- permission ------------------------------------------------------------
w("-- ---------------------------------------------------------------------")
w("-- Permission to switch businesses: Admin and Owner (config/permissions.php).")
w("-- Added here so that applying the update is enough; on a new install the roles")
w("-- do not exist yet and the permission seeder grants it.")
w("-- ---------------------------------------------------------------------")
w("""INSERT INTO permissions (code, module, description)
SELECT 'businesses.switch', 'Business Access', 'Switch between KMB and Naturganic and work in either business' FROM DUAL
 WHERE NOT EXISTS (SELECT 1 FROM permissions WHERE code = 'businesses.switch');

INSERT INTO role_permissions (role_id, permission_id)
SELECT r.id, p.id FROM roles r JOIN permissions p ON p.code = 'businesses.switch'
 WHERE r.code IN ('admin', 'owner')
   AND NOT EXISTS (SELECT 1 FROM role_permissions x WHERE x.role_id = r.id AND x.permission_id = p.id);
""")

# --- audit_logs ------------------------------------------------------------
w("-- ---------------------------------------------------------------------")
w("-- Audit log: which business an action happened in (NULL = system-wide)")
w("-- Existing entries were all made while Naturganic was the only business.")
w("-- ---------------------------------------------------------------------")
guarded(col_missing("audit_logs", "business_id"),
        "ALTER TABLE audit_logs ADD COLUMN business_id INT UNSIGNED NULL DEFAULT 1 "
        "COMMENT 'Business the action happened in; NULL = system-wide (sign-in, users, global settings)' AFTER user_id")
w("-- SET DEFAULT NULL, not DROP DEFAULT: on MySQL 8 a nullable column without a default refuses rows that omit it.")
w("ALTER TABLE audit_logs ALTER COLUMN business_id SET DEFAULT NULL;")
w("")
guarded(fk_missing("audit_logs", "fk_audit_logs_business"),
        "ALTER TABLE audit_logs ADD CONSTRAINT fk_audit_logs_business FOREIGN KEY (business_id) REFERENCES businesses (id) ON DELETE RESTRICT")
guarded(index_missing("audit_logs", "idx_audit_logs_business_created"),
        "ALTER TABLE audit_logs ADD INDEX idx_audit_logs_business_created (business_id, created_at)")

# --- business-owned tables -------------------------------------------------
w("-- ---------------------------------------------------------------------")
w("-- business_id on every business-owned table (existing rows: Naturganic)")
w("-- ---------------------------------------------------------------------")
for t, a, datecol in TABLES:
    w(f"-- {t}")
    guarded(col_missing(t, "business_id"),
            f"ALTER TABLE {t} ADD COLUMN business_id INT UNSIGNED NOT NULL DEFAULT 1 "
            f"COMMENT 'Owning business (businesses.id)' " + ("FIRST" if t == "distributor_inventory" else "AFTER id"))
    w(f"ALTER TABLE {t} ALTER COLUMN business_id DROP DEFAULT;")
    w("")
    fk = check_len(f"fk_{a}_business")
    guarded(fk_missing(t, fk), f"ALTER TABLE {t} ADD CONSTRAINT {fk} FOREIGN KEY (business_id) REFERENCES businesses (id) ON DELETE RESTRICT")
    if t in PARENTS:
        uq = check_len(f"uq_{a}_business_row")
        guarded(index_missing(t, uq), f"ALTER TABLE {t} ADD UNIQUE KEY {uq} (business_id, id)")
    if datecol:
        idx = check_len(f"idx_{a}_business_{datecol}")
        guarded(index_missing(t, idx), f"ALTER TABLE {t} ADD INDEX {idx} (business_id, {datecol})")
    for old, new, col in PER_BUSINESS_UNIQUE.get(t, []):
        check_len(new)
        guarded(index_missing(t, new), f"ALTER TABLE {t} ADD UNIQUE KEY {new} (business_id, {col})")
        guarded(index_exists(t, old), f"ALTER TABLE {t} DROP INDEX {old}")

w("-- ---------------------------------------------------------------------")
w("-- Composite foreign keys: a record can only refer to records of its own business")
w("-- ---------------------------------------------------------------------")
for t, refs in COMPOSITE.items():
    for col, parent in refs:
        short = col.replace("_id", "")
        fk = check_len(f"fk_{ALIAS[t]}_biz_{short}")
        guarded(fk_missing(t, fk),
                f"ALTER TABLE {t} ADD CONSTRAINT {fk} FOREIGN KEY (business_id, {col}) "
                f"REFERENCES {parent} (business_id, id) ON DELETE RESTRICT")

# --- triggers ----------------------------------------------------------------
w("-- ---------------------------------------------------------------------")
w("-- Triggers")
w("-- ---------------------------------------------------------------------")
w("DROP TRIGGER IF EXISTS trg_businesses_bd;")
w("DROP TRIGGER IF EXISTS trg_businesses_bu;")
w("DROP TRIGGER IF EXISTS trg_dim_bi;")
w("DROP TRIGGER IF EXISTS trg_products_price_history_au;")
for t, a, _ in TABLES:
    w(f"DROP TRIGGER IF EXISTS {check_len(f'trg_{a}_business_bu')};")
w("")
w("DELIMITER $$")
w("")
w("""CREATE TRIGGER trg_businesses_bd BEFORE DELETE ON businesses FOR EACH ROW
BEGIN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'A business cannot be deleted. Deactivate it instead.';
END$$

CREATE TRIGGER trg_businesses_bu BEFORE UPDATE ON businesses FOR EACH ROW
BEGIN
    IF NOT (NEW.id <=> OLD.id AND NEW.code <=> OLD.code) THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'A business''s id and code cannot be changed.';
    END IF;
END$$
""")
for t, a, _ in TABLES:
    w(f"""CREATE TRIGGER trg_{a}_business_bu BEFORE UPDATE ON {t} FOR EACH ROW
BEGIN
    IF NOT (NEW.business_id <=> OLD.business_id) THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'A record cannot be moved to another business.';
    END IF;
END$$
""")

w("""-- Same as 0011, plus: the distributor's stock row is created in the movement's business.
CREATE TRIGGER trg_dim_bi BEFORE INSERT ON distributor_inventory_movements FOR EACH ROW
BEGIN
    DECLARE v_qty INT UNSIGNED;
    DECLARE v_avg DECIMAL(14,4);
    DECLARE v_remaining INT;
    DECLARE v_dtype VARCHAR(20);

    SELECT distributor_type INTO v_dtype FROM distributors WHERE id = NEW.distributor_id AND business_id = NEW.business_id;
    IF v_dtype IS NULL THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Distributor stock movement refers to an unknown distributor.';
    END IF;
    IF v_dtype <> 'distributor' THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Only registered distributors hold distributor stock.';
    END IF;

    SET @ngc_dist_ledger_write = 1;
    INSERT INTO distributor_inventory (business_id, distributor_id, product_id, qty, avg_cost)
    VALUES (NEW.business_id, NEW.distributor_id, NEW.product_id, 0, 0)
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
""")

price_insert = []
for pt, col in (("cost_price", "cost_price"), ("selling_price", "selling_price"), ("distributor_price", "distributor_price")):
    price_insert.append(f"""        IF NOT (OLD.{col} <=> NEW.{col}) THEN
            INSERT INTO product_cost_history (business_id, product_id, price_type, old_value, new_value, reason, source, avg_cost_at_change, stock_at_change, changed_by, changed_at)
            VALUES (NEW.business_id, NEW.id, '{pt}', OLD.{col}, NEW.{col},
                    LEFT(CONCAT('Changed directly in the database by ', USER(), ', not through the application'), 500),
                    'database', OLD.avg_cost, OLD.stock_qty, NULL, UTC_TIMESTAMP());
        END IF;""")
w("-- Same as 0012, plus: the history row belongs to the product's business.")
w("CREATE TRIGGER trg_products_price_history_au AFTER UPDATE ON products FOR EACH ROW")
w("BEGIN")
w("    IF COALESCE(@ngc_price_change_logged, 0) <> 1 THEN")
w("\n".join(price_insert))
w("    END IF;")
w("END$$")
w("")
w("DELIMITER ;")
w("")
w("-- Every KMB business needs somewhere to receive cash: a zero-balance Cash on Hand account.")
w("""INSERT INTO financial_accounts (business_id, name, account_type, is_active)
SELECT 2, 'Cash on Hand', 'cash', 1 FROM DUAL
 WHERE NOT EXISTS (SELECT 1 FROM financial_accounts WHERE business_id = 2 AND name = 'Cash on Hand');""")

sys.stdout.write("\n".join(out) + "\n")
