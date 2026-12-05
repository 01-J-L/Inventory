#!/usr/bin/env python3
"""Generates database/rollback/0013_down.sql from the same table lists.

    python3 scripts/gen_0013_down.py . > database/rollback/0013_down.sql
"""
import os
import re
import sys
import importlib.util
import io
import contextlib

spec = importlib.util.spec_from_file_location("g", os.path.join(os.path.dirname(os.path.abspath(__file__)), "gen_0013_businesses.py"))
g = importlib.util.module_from_spec(spec)
with contextlib.redirect_stdout(io.StringIO()):
    spec.loader.exec_module(g)

root = sys.argv[1]
m11 = open(f"{root}/database/migrations/0011_cost_history_and_distributor_sales.sql").read()
m12 = open(f"{root}/database/migrations/0012_record_direct_price_changes.sql").read()
dim_bi = re.search(r"CREATE TRIGGER trg_dim_bi .*?END\$\$", m11, re.S).group(0)
price_au = re.search(r"CREATE TRIGGER trg_products_price_history_au .*?END\$\$", m12, re.S).group(0)

o = []
w = o.append


def guarded(cond, sql):
    sql = sql.replace("'", "''")
    w(f"SET @ngc_sql := IF({cond}, '{sql}', 'DO 0');")
    w("PREPARE ngc_stmt FROM @ngc_sql; EXECUTE ngc_stmt; DEALLOCATE PREPARE ngc_stmt;")


w("""-- =====================================================================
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
    DECLARE v_kmb INT DEFAULT 0;""")
for t, a, _ in g.TABLES:
    if t == "financial_accounts":
        w(f"    SET v_kmb = v_kmb + (SELECT COUNT(*) FROM financial_accounts WHERE business_id <> 1 AND name <> 'Cash on Hand');")
    else:
        w(f"    SET v_kmb = v_kmb + (SELECT COUNT(*) FROM {t} WHERE business_id <> 1);")
w("    SET v_kmb = v_kmb + (SELECT COUNT(*) FROM users WHERE business_id <> 1);")
w("""    IF v_kmb > 0 THEN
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
""")
w("DROP TRIGGER IF EXISTS trg_businesses_bd;")
w("DROP TRIGGER IF EXISTS trg_businesses_bu;")
for t, a, _ in g.TABLES:
    w(f"DROP TRIGGER IF EXISTS trg_{a}_business_bu;")
w("DROP TRIGGER IF EXISTS trg_dim_bi;")
w("DROP TRIGGER IF EXISTS trg_products_price_history_au;")
w("")
w("-- 1. Composite foreign keys")
for t, refs in g.COMPOSITE.items():
    for col, parent in refs:
        fk = f"fk_{g.ALIAS[t]}_biz_{col.replace('_id', '')}"
        guarded(g.fk_missing(t, fk).replace(") = 0", ") > 0"), f"ALTER TABLE {t} DROP FOREIGN KEY {fk}")
w("")
w("-- 2. Foreign keys to businesses")
for t, a, _ in g.TABLES:
    guarded(g.fk_missing(t, f"fk_{a}_business").replace(") = 0", ") > 0"), f"ALTER TABLE {t} DROP FOREIGN KEY fk_{a}_business")
w("")
w("-- 3. Indexes the composite keys used")
for t, refs in g.COMPOSITE.items():
    for col, parent in refs:
        fk = f"fk_{g.ALIAS[t]}_biz_{col.replace('_id', '')}"
        guarded(g.index_exists(t, fk), f"ALTER TABLE {t} DROP INDEX {fk}")
w("")
w("-- 4. Per-business unique keys back to global ones, business indexes, columns")
for t, a, datecol in g.TABLES:
    w(f"-- {t}")
    for old, new, col in g.PER_BUSINESS_UNIQUE.get(t, []):
        guarded(g.index_missing(t, old), f"ALTER TABLE {t} ADD UNIQUE KEY {old} ({col})")
        guarded(g.index_exists(t, new), f"ALTER TABLE {t} DROP INDEX {new}")
    if t in g.PARENTS:
        guarded(g.index_exists(t, f"uq_{a}_business_row"), f"ALTER TABLE {t} DROP INDEX uq_{a}_business_row")
    if datecol:
        guarded(g.index_exists(t, f"idx_{a}_business_{datecol}"), f"ALTER TABLE {t} DROP INDEX idx_{a}_business_{datecol}")
    guarded(g.col_missing(t, "business_id").replace(") = 0", ") > 0"), f"ALTER TABLE {t} DROP COLUMN business_id")
w("")
w("-- Audit log and users")
guarded(g.fk_missing("audit_logs", "fk_audit_logs_business").replace(") = 0", ") > 0"), "ALTER TABLE audit_logs DROP FOREIGN KEY fk_audit_logs_business")
guarded(g.index_exists("audit_logs", "idx_audit_logs_business_created"), "ALTER TABLE audit_logs DROP INDEX idx_audit_logs_business_created")
guarded(g.col_missing("audit_logs", "business_id").replace(") = 0", ") > 0"), "ALTER TABLE audit_logs DROP COLUMN business_id")
guarded(g.fk_missing("users", "fk_users_business").replace(") = 0", ") > 0"), "ALTER TABLE users DROP FOREIGN KEY fk_users_business")
guarded(g.col_missing("users", "business_id").replace(") = 0", ") > 0"), "ALTER TABLE users DROP COLUMN business_id")
w("")
w("-- The switch permission (and its grants)")
w("DELETE rp FROM role_permissions rp JOIN permissions p ON p.id = rp.permission_id WHERE p.code = 'businesses.switch';")
w("DELETE FROM permissions WHERE code = 'businesses.switch';")
w("")
w("DROP TABLE IF EXISTS business_settings;")
w("DROP TABLE IF EXISTS businesses;")
w("")
w("-- The 0011 / 0012 triggers as they were")
w("DELIMITER $$")
w(dim_bi)
w("")
w(price_au)
w("DELIMITER ;")
w("")
w("DELETE FROM schema_migrations WHERE migration = '0013_businesses';")
sys.stdout.write("\n".join(o) + "\n")
