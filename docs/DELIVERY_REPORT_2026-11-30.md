# Naturganic POS — Delivery Report (2026-11-30)

Scope: the master development prompt (Phases 1–12): distributor sales in two
separate channels, historical cost protection, dashboard analytics, financial
validation, reports and exports, UI, security and QA.

Branch: `feature/0011-distributor-sales-cost-history` (4 commits on top of the
initial commit). The initial audit is in [AUDIT_2026-11-30.md](AUDIT_2026-11-30.md);
finding numbers (F-xx) below refer to it.

**Headline:** the round's work was found half-finished (database migration and
some services written, but not connected: 17 failing tests, no routes, missing
views). It is now complete and verified: **289/289 automated tests pass**
(baseline 262 passed / 17 failed), a new 72-check end-to-end HTTP flow passes,
5 race tests pass, and 25 database integrity checks pass on a fresh install and
on a database upgraded from the previous version.

---

## 1. Architecture audit (summary)

Native PHP 8.2+ (no framework), MySQL/MariaDB InnoDB, PDO prepared statements,
services hold all business rules, the database enforces integrity a second time
(CHECK constraints, foreign keys, append-only triggers, a stock ledger whose
trigger is the only writer of stock). Money is integer centavos; average cost is
integer 1/10,000 peso. Architecture was kept; nothing was replaced. Full audit:
`docs/AUDIT_2026-11-30.md`.

## 2. Bugs found and root causes

| # | Bug | Root cause | Fix | Regression test |
|---|---|---|---|---|
| F-01 | Selling to a registered distributor never filled its stock; downstream sales impossible | `SaleService` never wrote `distributor_inventory_movements` | Each line now adds a `transfer_in` (linked to the sale line) at the net unit price paid, order discount included | `DistributorDownstreamTest::testSaleToDistributorMovesStockIntoTheDistributorsInventoryOnce` |
| F-02 | Distributor price not applied anywhere | `unitPriceCents()` missing; POS sent retail price | Server and POS apply the distributor price for registered distributors only; mismatched carts refused | `…testDistributorPriceOnlyForRegisteredDistributors`, `downstream_flow` |
| F-03 | Voiding a sale to a distributor could break its stock after resale | No check of what the distributor still held | Void refused with a clear message unless every unit is still held; otherwise a `transfer_reversal` takes them back | `…testVoidingReturnsStockAndProtectsTheChain` |
| F-04 | Downstream module unreachable | No routes, permissions, menu; 4 views + 1 script missing | Routes, `distributor_sales.view/.manage`, menu, `form/show/receipt/stock` views, `distributor_sale.js` | `RbacTest`, `RouteGuardTest`, `downstream_flow` |
| F-05 | Cost changes unrecorded, no confirmation | `ProductService` never wrote `product_cost_history` | History on create/edit/import; manual cost change needs reason + explicit confirmation; history page | `CostHistoryTest` (5 tests) |
| F-06 | Import could silently clear a distributor price | Import lookup did not select `distributor_price` | Column added to the lookup; import changes recorded as `source = import` | `CostHistoryTest::testHistoryRecordsCreationImportAndIsAppendOnly` |
| F-07 | Average cost computed with floats | `(float)` + `round()` in Inventory/Purchase/Sale services | All paths use exact `Cost` integer arithmetic (old float helpers kept as exact wrappers) | `CostHistoryTest::testExactCostArithmetic`, `CatalogueTest`, `PurchaseTest` |
| F-08 | Inventory value could differ by centavos between two reports | Float math; per-row vs single-sum rounding | Both round per product, exactly | `AnalyticsReportTest::testInventoryValueIsExactAndTheSameInBothReports` |
| F-09 | POS showed a distributor "owes ₱1,500" while it had ₱26,215 credit | POS balance ignored payments on account | Same formula as the distributor page | `…testPosBalanceCountsPaymentsOnAccount` |
| F-10 | A distributor holding stock could be switched to "direct" | No guard | Refused while it has stock history | `…testDistributorWithStockCannotBecomeTheDirectChannel` |
| F-11/13 | Dashboard analytics never shown; 8 required reports missing | Not wired; reports not written | Dashboard wired; 8 reports added | `AnalyticsReportTest` (10 tests) |
| F-12 | Charts could draw only one series | Old renderer | New renderer: multi-series, stacked, horizontal, doughnut, step, legends, peso tooltips | Browser check: 18/18 charts drawn, 0 console errors |
| F-17 | Receipts multiplied amounts as floats | `(float)$qty * (float)$price` in the view | Exact centavo arithmetic | `downstream_flow` (receipt unchanged after cost change) |
| F-18 | **Expense detail page crashed (HTTP 500) for everyone** | View used `View::` without importing it | Import added | `role_matrix`, `security_check` |
| F-19 | Sample data broke distributor stock consistency | Raw-SQL seeder predates 0011 | Seeder adds the matching `transfer_in` rows | `SchemaTest::testSampleDataLoadsWithConsistentFigures` (now runs the new integrity checks) |
| F-20 | HTTP test harness failed off port 80 and missed the expense `form_key` | Redirect follower dropped the port; tests predated the form key | Harness fixed | all `tests/http/*` |

## 3. Modified files

63 files (excluding `node_modules`, which is no longer tracked by git — restore with `npm install`).
New: `DistributorSaleController`, `DistributorSaleService`, `AnalyticsService`,
`Support/Cost`, views `distributor_sales/{index,form,show,receipt,stock}`,
`products/cost_history`, `dashboard/analytics`, `js/distributor_sale.js`,
`js/product_form.js`, migration `0011`, `rollback/0011_down.sql`, tests
`AnalyticsReportTest`, `CostHistoryTest`, `DistributorDownstreamTest`,
`concurrency/distributor_race.php`, `http/downstream_flow.php`, docs.
Changed: `SaleService`, `ProductService`, `InventoryService`, `PurchaseService`,
`DistributorService`, `ReportService`, `IntegrityService`, `ImportService`,
`ImportContext`, controllers (Dashboard, Product, Report), routes, navigation,
permissions, POS/product/expense/receipt views, `app.js`, `pos.js`, compiled
`app.css`, generated `schema.sql`/`seed.sql`, sample data, existing tests
(counts and the cost-confirmation rule). Full list: `git diff --name-status f244e9d`.

## 4. Database migration details (0011)

Reuses nothing redundantly; adds exactly what the brief needs:

| Object | Purpose |
|---|---|
| `products.distributor_price` | Optional price registered distributors pay (NULL = selling price) |
| `product_cost_history` | Append-only: price type, old, new, reason, source (manual/import/created/migration), average cost and stock kept, user, time |
| `distributor_inventory` + `distributor_inventory_movements` | Distributor stock, kept by its own append-only ledger with a trigger (no negative stock; moving average) |
| `distributor_sales`, `distributor_sale_items`, `distributor_sale_payments` | Downstream sales with frozen price/cost/profit, `DS-` numbering, seller vs encoder, collections, voids |

15 foreign keys, unique transaction numbers and idempotency keys, DECIMAL money,
CHECK constraints for every total, triggers that make records immutable. The
migration **backfills** distributor stock from past completed sales to registered
distributors (net of discounts; voided and direct-channel sales excluded) and
**recovers** price history from the audit trail.
`distributor_sales_returns` was not created: a return is recorded by voiding the
downstream sale (stock comes back through the ledger). See Remaining issues.

Verified on a database built with the **previous** code and then upgraded:
historical sales, payments, funds and stock rows byte-identical before/after;
backfilled costs match hand calculation (₱146.56 and ₱82.44 per unit);
rollback script removes 0011 cleanly and re-applying works.

## 5. Distributor sales workflow

**A. Naturganic → distributor** (Point of sale, unchanged screen): choose the
distributor → lines priced at the distributor price → discounts → full, partial
or credit payment → one transaction: Naturganic stock deducted once, revenue,
frozen cost and profit recorded, receivable on the distributor's balance, the same
units enter the distributor's stock (`transfer_in`, traceable to the sale line),
receipt, audit log.

**B. Distributor → its customers** (Distributors → Distributor sales): choose the
distributor → only its held stock is offered → customer or walk-in → selling price
(defaults to the suggested retail price) and discounts → collection now, partly or
later → saved with its own `DS-YYYYMMDD-####` number; only the distributor's stock
moves; printable sales record; collections, reversals and voids; filters by
distributor, product, date, payment status. Staff encode on the distributor's
behalf: "Sold by" (seller) and "Encoded by" (user) are stored separately.

Separation is enforced, not just displayed: downstream sales write no Naturganic
sales, payments, funds or stock rows (verified by tests, the race test, and an
integrity check); collections never reduce what a distributor owes Naturganic.

Permissions: view = Finance/Owner/Admin; encode = Finance/Owner/Admin; void a
downstream sale or reverse a collection = Owner/Admin (`sales.void`); adjust
distributor stock = Owner/Admin (`inventory.adjust`).

## 6. Historical cost protection

* Sale lines freeze unit price, unit cost (the average cost of the stock taken),
  discount, line total, cost and profit; purchase lines freeze unit cost. Database
  triggers refuse any later change.
* A product's cost price is only the default for future stock with no cost; a manual
  change never rewrites `avg_cost` (the moving-average value of stock on hand).
  Real purchases move the average as before.
* Manual cost changes require a reason and a confirmation (dialog + checkbox; the
  server enforces both). Selling prices are never changed automatically.
* Product cost history page (Inventory → Product cost history) and the
  "Historical product costs" report.

The brief's exact 14-step scenario is `CostHistoryTest::testBriefScenarioOldSalesKeepOldCostNewSaleUsesNewCost`
(₱100 → ₱120: sales 001/002 keep ₱100, sale 003 uses ₱120, old receipts, profits and
report rows identical, new report includes the new sale, inventory valued at
5 × ₱120 = ₱600). It is repeated over HTTP through the real product form in `downstream_flow`.

## 7. Dashboard graph implementation

11 cards and 18 charts (Chart.js 4.6.2, served locally — CSP-compliant), date range
with quick ranges, distributor and product filters, monthly comparison with the
same months a year earlier, yearly view, tooltips in pesos, responsive grid, a
"View report" link on every chart (table view). **Every figure is taken from the
report it links to**, and `AnalyticsReportTest::testDashboardFiguresComeFromTheReports`
proves the totals match. Colours follow a fixed, colour-blind-validated order;
status charts use status colours with labels. Shown only to roles with `reports.view`.

## 8. Financial calculation verification

Formulas implemented exactly as specified (gross/net sales, COGS from historical
unit cost, gross and net profit, distributor revenue/cost/profit, outstanding
balance = valid charges − applied payments + reversals). Cross-checks pinned by
tests: direct + distributor channels = total; gross profit equal in Gross profit,
Product profitability, Net profit and Monthly sales; net profit = financial summary
net income; distributor balance report = distributor page; past balances unchanged
by later reversals; inventory value identical in two reports; downstream figures
never inside Naturganic totals. Partial/full/credit payments, reversals, voids,
discounts (line + order), duplicate submissions and rounding (half-up, 1/10,000
for cost, centavos for money) are covered by tests. No float is used in any stored
or reported amount.

## 9. Security audit findings

| Area | Result |
|---|---|
| Authentication, sessions, password hashing, lockout | Unchanged and still passing (`AuthTest`, `login_race`) |
| Authorization | Every new route has `permission:` middleware (`RouteGuardTest`); 500 route × role HTTP checks, 0 wrong |
| CSRF | Global; POST without token → 419 verified on the new module |
| SQL injection | New code uses bound parameters; interpolated SQL only from whitelists. 70 hostile requests to the new pages/reports: 0 errors |
| XSS | All output escaped (`e()`); JSON in pages uses `JSON_HEX_*`; reflected payload probe clean |
| File uploads | Unchanged; verified working end-to-end after the expense-page fix |
| Secrets | `.env` is git-ignored and was never committed. **The shared archive did contain a real `.env` (with `APP_KEY` and database password): rotate both.** The delivered archive contains no `.env` |
| Error handling | Fixed a 500 on the expense page (F-18); no stack traces leak with `APP_DEBUG=false` |
| Rate limiting | Existing account + IP lockout unchanged |
| Unauthorized financial operations | Voids/reversals limited to Owner/Admin; distributor stock adjustments need `inventory.adjust` too |

## 10–11. Tests executed and counts

| Layer | Result |
|---|---|
| Unit + integration (`php tests/run.php`) | **289 passed, 0 failed, 0 skipped** (baseline: 262 / 17 / 0) |
| New end-to-end flow (`tests/http/downstream_flow.php`) | **72 passed, 0 failed** |
| Existing HTTP flows (sale, distributor, import) | 24/24, 15/15, 13/13 |
| Existing HTTP flows (purchase, finance, security) | 21/23, 17/18, 167/171 — the 7 failures assert UI text that no longer exists in any view ("Available funds", "Payments to supplier", "Deposits on account", `is-invalid`); identical on the original code; not caused by this work |
| Route × role matrix over HTTP | 500 checks, 0 wrong |
| Race tests (5 scripts, incl. new `distributor_race` ×5 runs) | all pass |
| Integrity (`php bin/integrity.php`, now 25 checks) | consistent on fresh, demo and upgraded databases |
| Browser (Chrome, desktop 1440 px + mobile 390 px) | 18/18 charts drawn, cost-change dialog works, POS prices distributors correctly, no horizontal overflow, 0 console/CSP errors |

### Testing matrix

| Feature | Test case | Expected result | Actual result | Status |
|---|---|---|---|---|
| Auth | Login, logout, wrong password, lockout, session control | As specified | As specified (`AuthTest`, `security_check`) | PASS |
| Auth | Role restrictions on every route | Matrix enforced | 500/500 | PASS |
| Products | Create, edit, duplicate name/SKU, archive | Validated, audited | Validated, audited | PASS |
| Products | Change cost without reason/confirmation | Refused, nothing saved | Refused, nothing saved | PASS |
| Products | Change cost with reason + confirmation | Saved, history row, avg cost kept | As expected | PASS |
| Products | Change selling price | Recorded; cost not changed | As expected | PASS |
| Products | Cost history page and report | Old/new/date/user/reason | Shown | PASS |
| Inventory | Purchase, adjust, no negative stock, valuation | Exact | Exact | PASS |
| Inventory | Concurrent purchases | No lost updates | `purchase_race` | PASS |
| POS | Walk-in, multiple products, discounts | Correct totals | Correct | PASS |
| POS | Distributor sale: full, partial, credit | Correct balance | Correct | PASS |
| POS | Distributor price applied / retail cart refused | Applied / refused | As expected | PASS |
| POS | Duplicate submission | Saved once | Saved once | PASS |
| POS | Void | Stock back, payments reversed | As expected | PASS |
| POS | Void after distributor resold | Refused | Refused | PASS |
| Distributor | Register, edit, deactivate | Works | Works | PASS |
| Distributor | Payments, on-account credit, reversal, balance | Correct | Correct | PASS |
| Distributor | Switch to direct while holding stock | Refused | Refused | PASS |
| Downstream | Record sale, stock check, overselling | Saved / refused ("only 6") | As expected | PASS |
| Downstream | Distributor profit | Revenue − its cost | ₱640 − ₱480 = ₱160 | PASS |
| Downstream | Separation from Naturganic revenue/cash/stock | No change | No change | PASS |
| Downstream | Collections, reversal, void | Correct | Correct | PASS |
| Downstream | Concurrent sales from the same stock | Never oversold | 30/30 sold, 0 negative ×5 runs | PASS |
| Financial | Expenses, funds, collections, net profit | Consistent | Consistent | PASS |
| Reports | All 19 reports on screen + CSV | 200, data | 19/19 | PASS |
| Reports | Excel export | Valid .xlsx | Valid (built-in writer) | PASS |
| Reports | Export via PhpSpreadsheet | — | Composer blocked in test environment | BLOCKED |
| Reports | Totals match underlying records | Equal | `AnalyticsReportTest` | PASS |
| Historical cost | Brief scenario steps 1–14 | Old values kept | Kept | PASS |
| Data integrity | Orphans, duplicates, negative stock, balances, overwrites | None | 25/25 checks | PASS |
| Migration | Upgrade from 0010 with real data; rollback; re-apply | Data identical | Identical | PASS |
| UI | New pages desktop/mobile, modals, filters, pagination | Usable, no overflow | As expected | PASS |
| UI | Every existing page/button (manual click-through) | — | Covered by automated HTTP checks only | NOT TESTED |
| Platform | Apache/XAMPP on Windows, MySQL 8 | — | Tested on PHP built-in server + MariaDB 10.11 | NOT TESTED |
| Printing | Thermal printer output | — | Print layout checked on screen only | NOT TESTED |

## 12. Remaining issues

1. **Partial returns of downstream sales** are not a separate document: a return is
   a void of the whole downstream sale (then re-enter what was kept). A
   `distributor_sales_returns` table can be added if partial returns are common.
2. **Downstream selling price is free entry** (defaults to the suggested retail
   price). If distributors must sell within a range, add a min/max rule.
3. **7 stale assertions** in older HTTP scripts (see §10). Update them to the
   current UI wording when convenient.
4. **Not tested here:** Apache/XAMPP on Windows, MySQL 8, PhpSpreadsheet export path,
   physical receipt printers (see matrix).
5. **Rotate** `APP_KEY` and the database password from the shared archive.

## 13. Deployment instructions (XAMPP / Laragon)

1. **Back up first** (step 14).
2. Put the new files over the old ones (keep your own `.env`; the archive has none).
3. `C:\xampp\php\php.exe bin\migrate.php` — applies `0011` (one migration).
4. `C:\xampp\php\php.exe bin\integrity.php` — must end with `CONSISTENT`.
5. Rotate secrets: `php bin\keygen.php --force`; change the MySQL user's password
   and update `DB_PASSWORD` in `.env`. Production: `APP_ENV=production`, `APP_DEBUG=false`.
6. Open `/health` (System check), sign in, check Dashboard, Distributors → Distributor sales,
   and Inventory → Product cost history.
7. Optional: `npm install` then `npm run build:css` only if you change styles (the
   compiled CSS is already included).

## 14. Database backup and rollback

Backup (before step 2):

```bat
C:\xampp\mysql\bin\mysqldump.exe -u root -p --routines --triggers --single-transaction naturganic_pos > naturganic_pos_before_0011.sql
```

Roll back only the database changes of this release (removes distributor stock,
downstream sales and the cost history; Naturganic's own records are not touched):

```bat
C:\xampp\mysql\bin\mysql.exe -u root -p naturganic_pos < database\rollback\0011_down.sql
```

then restore the previous application files. Full restore instead:

```bat
C:\xampp\mysql\bin\mysql.exe -u root -p -e "DROP DATABASE naturganic_pos; CREATE DATABASE naturganic_pos CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;"
C:\xampp\mysql\bin\mysql.exe -u root -p naturganic_pos < naturganic_pos_before_0011.sql
```
