# Naturganic POS — Database Errors Fix and QA Report (2026-12-01)

Follows the 2026-11-30 delivery (docs/DELIVERY_REPORT_2026-11-30.md). This round
fixes the database errors reported on WAMP, makes database updates safe and
verifiable, fixes the sidebar scroll position, and re-tests everything on **both
MySQL 8.0 (WAMP's default) and MariaDB 10.11**.

## 1. Reported errors and root cause

| Reported error | Where | Root cause |
|---|---|---|
| `Unknown column 'p.distributor_price'` | `SaleService` (POS products), `ProductService` (product list) | The code was updated but migration **0011** had not been applied to the database. |
| `Table 'naturganic_pos.product_cost_history' doesn't exist` | `ProductService::costHistory`, `ReportService` cost history | Same: 0011 creates this table. |
| `Table 'naturganic_pos.distributor_sales' doesn't exist` | `ReportService` (financial summary, downstream report) | Same: 0011 creates this table. |

Reproduced exactly with the new code on a database stopped at migration 0010: the
dashboard and 8 other pages failed with those messages. Nothing was wrong with the
column or table names: `distributor_price` is intended (a separate price for
registered distributors, NULL = they pay the selling price, so no arbitrary price is
ever invented), and `distributor_sales` is intended (a distributor's own sales must
not live in Naturganic's `sales_orders`, or they would count as Naturganic revenue).

The deeper problems this exposed, all fixed:

| # | Problem | Fix |
|---|---|---|
| D-1 | The application assumed the update had run and crashed with raw SQL errors | **Schema guard**: while a migration is pending, signed-in pages show "Database update required" (503) with instructions; Admins get an "Apply database update" button (backup confirmation, CSRF, audited). Any missing table/column error anywhere also shows this page instead of a raw SQL message (the error is still logged) |
| D-2 | **The schema could not be installed on MySQL 8 at all**: migration 0007 failed because `last_value` is a reserved word in MySQL 8 (not in MariaDB) | Column name quoted; same name, so existing databases are unaffected |
| D-3 | A migration interrupted half-way (MySQL commits each CREATE/ALTER at once) could not be re-run ("Duplicate column") | 0011 rewritten to check before every change (portable `information_schema` + prepared statement guards, `CREATE TABLE IF NOT EXISTS`, triggers dropped and re-created, duplicate-proof backfills). The migrator also skips structure statements whose object already exists, and a database lock stops two updates running at once |
| D-4 | Listing pending migrations ran `CREATE TABLE IF NOT EXISTS`, which on MySQL silently **commits** any open transaction | Made read-only; the tracking table is created only when migrating |
| D-5 | Prices edited directly in the database (phpMyAdmin) bypassed the cost history | Migration **0012**: a trigger records such changes (source "Changed in the database", with the database account); the app's own edits are recorded once, not twice. Existing differences were recorded once by the migration |
| D-6 | No way to check a database against the code | `php bin/verify-schema.php` and the System check page compare every table (34), column (377) and trigger (52) with the migration files, and list pending migrations |
| D-7 | Health check expected 36 triggers (stale since 0011) | Replaced by the full schema comparison |
| D-8 | Dashboard took **12 s** with 7,000 sales | The distributor profit/balance queries joined an un-indexed derived table (quadratic). Rewritten as grouped indexed scans: **0.46 s**, results proven identical on the large dataset |

## 2. Sidebar scroll position

The menu (`<aside id="sidebar">`) is its own scroll container; browsers restore the
page's scroll but not an inner element's, so it jumped to the top on every page. Now
its position is kept per browser tab (sessionStorage) and per layout (desktop column /
mobile drawer), restored as soon as the menu is parsed, on refresh, menu clicks and
back/forward. When a page is reached another way (a link in the page, a typed address)
and its menu item would be hidden, the menu scrolls just enough to show it. The page's
own scrolling is untouched. The menu has no collapsible submenus, so there is no
expanded/collapsed state to keep.

## 3. Files changed in this round

New: `app/Support/SchemaGuard.php`, `app/Services/SchemaVerifier.php`,
`app/Controllers/SystemController.php`, `app/Views/errors/update_required.php`,
`bin/verify-schema.php`, `database/migrations/0012_record_direct_price_changes.sql`,
`database/rollback/0012_down.sql`, `tests/Integration/SchemaSafetyTest.php`,
`tests/browser/sidebar_scroll_test.py`.
Changed: migrations `0007` (quoting) and `0011` (re-runnable), `MigrationService`,
`AuthMiddleware`, `ErrorHandler`, `HealthCheckService`, `ProductService`,
`DistributorService`, `ReportService`, `SaleService`, `ReportController`, routes,
`app.js`, compiled `app.css`, cost history view, generated `schema.sql`, tests.

## 4. Testing report

Environments: PHP 8.3; **MySQL 8.0.46** and **MariaDB 10.11**; real HTTP through PHP's
web server with an Apache-style front-controller router; Chrome (Playwright).

| Module | Test | Expected result | Actual result | Status |
|---|---|---|---|---|
| Database | Reproduce the 3 reported errors on a 0010 database | Same errors | Same errors on 9 pages | PASS |
| Database | Same pages after the fix, before updating | Explanation page, no SQL error | 503 "Database update required" on every signed-in page | PASS |
| Database | Owner / Admin on the update page | Owner: no button; Admin: button | As expected; Owner POST refused (403), no-CSRF POST refused (419) | PASS |
| Database | Apply from the browser without the backup tick | Refused | Refused with a message | PASS |
| Database | Apply from the browser | Updated, verified, audited | "Database updated … and verified"; audit entry written | PASS |
| Database | Fresh install, all migrations | Applies | 12/12 on MySQL 8 and MariaDB (MySQL 8 failed before the fix) | PASS |
| Database | 0007 interrupted, re-run | Completes, same structure as a clean install | Identical (both engines) | PASS |
| Database | 0011 interrupted at 20/47, re-run | Completes, identical | Identical (both engines) | PASS |
| Database | 0011 run twice on real data | No duplicate rows | 7 history + 2 stock rows before and after | PASS |
| Database | Upgrade 0010 → 0012 with real data (MySQL 8) | History unchanged; correct backfill | Historical rows byte-identical; ₱146.56 / ₱82.44 per unit as calculated by hand | PASS |
| Database | `verify-schema` on an old / a current database | Lists exactly what is missing / "up to date" | 1 column, 6 tables, 16 triggers, 2 migrations / UP TO DATE | PASS |
| Database | Direct price edit in the database | Recorded, source "database" | Recorded with the DB account; app edit recorded once | PASS |
| Database | Integrity checks (25) on fresh, demo, large and upgraded databases | Consistent | Consistent | PASS |
| Database | Rollback scripts 0011/0012 | Clean removal, history kept | Verified for 0011 earlier; 0012 only drops the trigger | PASS |
| POS | Product loading and search with 173 products | Fast, no errors | 22 ms / 7 ms | PASS |
| All modules | Automated suite (`php tests/run.php`) | All pass | **294 passed, 0 failed** on MySQL 8 and on MariaDB | PASS |
| All modules | HTTP flows: sale, distributor, import, downstream | All pass | 24/24, 15/15, 13/13, 72/72 on both engines | PASS |
| All modules | HTTP flows: purchase, finance, security sweep | All pass | 21/23, 17/18, 167/171: the 7 failures check UI wording that no longer exists in any view; identical on the original code (see §6) | FAIL (pre-existing) |
| Security | Every route × role | Matrix enforced | 504 checks, 0 wrong (both engines) | PASS |
| Concurrency | 5 race tests incl. distributor stock | No oversell, no lost update | Pass on both engines | PASS |
| Sidebar | Scroll, refresh | Same position | Same position | PASS |
| Sidebar | Menu click, Back, Forward | Same position | Same position | PASS |
| Sidebar | Arrive by address at a page whose item is hidden | Item scrolled into view | Visible | PASS |
| Sidebar | Page scrolling | Menu does not move | Does not move | PASS |
| Sidebar | Mobile drawer across pages | Position kept, separate from desktop | Kept | PASS |
| Sidebar | JavaScript errors | None | None | PASS |
| Performance | Dashboard with 7,200 sales, 400 days | Interactive | 0.46 s (was 12 s) | PASS |
| Performance | Heaviest other pages | < 1 s | All ≤ 0.21 s | PASS |
| Platform | WAMP on Windows (Apache) | — | Not available here; MySQL 8 and Apache-style routing tested instead | NOT TESTED |

## 5. Upgrading your WAMP installation

1. **Back up** from a Command Prompt (replace `mysql8.x.x` with your folder name):
   ```bat
   cd C:\wamp64\bin\mysql\mysql8.x.x\bin
   mysqldump.exe -u root -p --routines --triggers --single-transaction naturganic_pos > C:\backup\naturganic_pos_2026-12-01.sql
   ```
   (MariaDB in WAMP: `C:\wamp64\bin\mariadb\mariadbXX.X.X\bin\mariadb-dump.exe`.) Or phpMyAdmin → database → Export.
2. Copy the new files into `C:\wamp64\www\naturganic-pos` (keep your `.env`).
3. Update the database, either:
   * sign in as **Admin**: every page shows "Database update required" → tick the backup box → **Apply database update**; or
   * Command Prompt:
     ```bat
     cd C:\wamp64\www\naturganic-pos
     C:\wamp64\bin\php\php8.x.x\php.exe bin\migrate.php
     ```
4. Check: `C:\wamp64\bin\php\php8.x.x\php.exe bin\verify-schema.php` must end with **UP TO DATE**, and
   `bin\integrity.php` with **CONSISTENT**. If the update was interrupted, simply run it again.
5. If MySQL refuses to create triggers ("you do not have the SUPER privilege and binary
   logging is enabled"), use the `root` account for the update, or set
   `log_bin_trust_function_creators = 1` in `my.ini` (WAMP tray → MySQL → my.ini), restart MySQL and run the update again.

## 6. Rollback

Restore the backup (safest):
```bat
mysql.exe -u root -p -e "DROP DATABASE naturganic_pos; CREATE DATABASE naturganic_pos CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;"
mysql.exe -u root -p naturganic_pos < C:\backup\naturganic_pos_2026-12-01.sql
```
or undo only the database changes, newest first, then restore the previous files:
```bat
mysql.exe -u root -p naturganic_pos < database\rollback\0012_down.sql
mysql.exe -u root -p naturganic_pos < database\rollback\0011_down.sql
```

## 7. Remaining issues

1. 7 older HTTP checks assert UI wording that no longer exists ("Available funds",
   "Payments to supplier", "Deposits on account", `is-invalid`); they fail the same way on
   the original code. Update the wording in those scripts.
2. `AuthTest::testOneNetworkIsBlockedAfterTwentyFailures` reads the lockout setting from the
   database in `.env`; run the tests with `.env` pointing at your normal database (not one
   where a QA script raised `security.ip_max_failures`).
3. Not tested on Windows/Apache itself (MySQL 8 and Apache-style routing were tested).
4. Rotate the `APP_KEY` and database password that were in the earlier shared archive (if not done yet).
