# Naturganic POS: MAIN/KMB separation, POS redesign and audit, final report (5 Dec 2026)

This continues [AUDIT_2026-12.md](AUDIT_2026-12.md), which covers the
Owner/Admin sign-in, historical snapshots, price history and the first audit.

> **What was and was not executed.** The build environment has PHP 8.3 and
> headless Chrome but no MySQL/MariaDB, and package installs are blocked
> there. Everything that runs without a database was executed: unit tests,
> route checks, page rendering, and real-browser tests of the POS and the
> business switcher. Everything that needs a database is **NOT TESTED**:
> integration tests, migrations, triggers, race tests and the HTTP security
> sweep. They are written and ready (section 8).

---

## 1. System architecture

**Existing architecture** (unchanged): native PHP 8.2+ MVC with a router,
middleware (`csrf`, `auth`, `guest`, `permission:`, `role:`), thin controllers,
33 services, PDO with native prepared statements, and MySQL/MariaDB holding
the integrity rules:
- append-only stock and money ledgers;
- triggers that refuse edits to history;
- prices and costs frozen on every line.

**Changes in this round**

| Area | Change |
|---|---|
| Businesses | New `businesses` table (1 = MAIN, 2 = KMB) and `users.business_id` (home business) |
| Data separation | 18 business-owned tables get `business_id`, are stored as `<table>_all`, and are read through a view with the original name that shows only the active business. Every existing query, report and export is therefore scoped without being rewritten, and a forgotten filter cannot leak data. |
| Enforcement | 38 new triggers (2 per business table, 1 on the audit trail, 1 protecting `businesses` from deletion) refuse writes for another business, edits of another business's rows, moving rows between businesses, and links across businesses (a KMB product on a MAIN sale, a MAIN account on a KMB expense, …) |
| Uniqueness | SKU, barcode and product name; supplier, distributor, category and account names; sale and PO numbers: unique **per business**. KMB may reuse a MAIN SKU and numbers its own documents (`KSO-…`, `KPO-…`). |
| Settings | New `business_settings`: company, receipt, inventory and sales settings are per business, and KMB never inherits MAIN's name, address, TIN or receipt text. Security settings stay shared. |
| Context | `App\Core\Business` decides the active business per request. `Database::pdo()` applies it to every connection (`@ngc_business_id`), so tests, scripts and pages all follow the same rule. |
| Audit | Each entry records its business. Sign-ins, users, permissions and shared settings carry none and are visible in both businesses. |
| Tooling | Migrations run unscoped and rebuild the views. The backup includes the function and views. The integrity check covers both businesses, with a new "no cross-business link" check. The health check expects 80 triggers. |

**Database changes**: migration `0012_business_separation_main_kmb.sql`
(104 statements, generated from one table list, so every table is treated
the same way) and seeder `04_business_settings.sql`.

**Existing data**: every row becomes MAIN (`business_id` added with
default 1). No row is updated, copied or deleted, and ledgers stay
untouched. KMB starts empty except for one zero-balance *Cash on Hand* account,
which a sale needs in order to receive money.

## 2. Login and permissions

| Item | Status |
|---|---|
| `/ownerlogin` (Owner only) | Built in the previous round. Route and page render checks: **PASS**. Database login tests (`PortalTest`): **NOT TESTED** |
| `/adminlogin` (Admin only) | Same as above |
| Owner is not treated as Admin, and vice versa | `role:` middleware on one-role pages (403 when an Admin types `/owner`, and the reverse); permission matrix unchanged |
| Switcher access | `POST /business/switch` is guarded by `auth` + `role:owner,admin` on the server. Staff never get the control, and a tampered session value is ignored for them. |
| Session, rate limits, hashing, CSRF | Unchanged and confirmed in code (previous report) |

## 3. MAIN and KMB

| Item | Status |
|---|---|
| Switcher in the header, beside the logo | Built. Browser-tested at 1440/768/390/360 px: visible, active business marked, menu fits, no overlap, no horizontal overflow (**35/35 PASS**) |
| Visible only to Owner and Admin | Rendered as Owner: switcher with both businesses. Rendered as Finance: no switcher and no switch form, only a non-interactive business label (**PASS**) |
| Modules separated | Products, categories, price history, stock and movements, suppliers, purchases and lines, supplier payments, distributors, sales and lines, payments, financial accounts, funds ledger, expenses and categories, imports, audit trail, reports, Owner dashboard, receipts and settings identity |
| Database isolation | Enforced by views and triggers. `BusinessIsolationTest` (5 tests: independent products, stock, sales, reports, dashboard, funds, distributors and price history; refused cross-business writes; IDOR by id; per-business identity; who may switch): **NOT TESTED** |
| Switching never moves or edits records | By design (only the session choice changes), and the triggers refuse moving a row |

## 4. POS improvements

**Layout**: product search, category chips and compact product cards on the
left. On the right, a sticky order panel:
- Walk-in/Distributor toggle;
- cart lines with a − / qty / + stepper, line discount and remove;
- subtotal, order discount and a large total;
- payment method buttons;
- amount received with quick amounts (Exact, ₱100, ₱500, …);
- change shown green, or red when short;
- a "Complete sale · ₱total" button.

**Responsive**:
- Desktop shows the two panels side by side.
- Tablet and phone stack them, and a floating bar shows the item count and total and jumps to the order.
- No horizontal scroll; touch targets are at least 36 px.

**Other fixes in this round**:
- The saved cart was stored per user only, so a MAIN cart reappeared after switching to KMB. It is now stored per user **and** business.
- On all pages, wide tables could widen the whole page on phones. Fixed with one CSS rule.
- Dashboard figures overflowed on 360 px phones. They now scale down.

Product images: the database has no image column, so cards show initials.
Adding images needs an upload feature (section 9).

**Functional tests (real Chrome, 46 checks, all PASS)**:
- search;
- category filter;
- add;
- + and − buttons;
- typed quantity clamped to stock, and 0 becomes 1;
- "+" disables at the stock limit;
- the product card disables when all stock is in the cart;
- remove;
- line discount, plus a discount larger than the line, which is refused;
- order discount;
- totals;
- short cash, which blocks the sale;
- change;
- quick amounts;
- GCash needs a reference;
- distributor must be chosen;
- partial payment balance;
- the submitted form data (items, expected prices, one-time key);
- business-specific saved cart, kept on reload and clearable;
- no overflow at 1024, 768, 390 and 360 px;
- side by side on desktop;
- no JavaScript errors.

Server side (unchanged and confirmed in code): every price, discount, total
and stock level is recalculated on the server, inside one transaction with
rows locked. A one-time key blocks double submission. Simultaneous sales
cannot oversell (database trigger and `sale_race.php`, **NOT TESTED** here).

## 5. Financial audit

Formulas checked in code (details in the previous report). The figures
appear in sales and profit reports, the financial summary and the Owner
dashboard, now **per business**:
- Subtotal = Σ qty × price;
- Net sales = subtotal − line discounts − order discount;
- Gross profit = net sales − COGS, where COGS is the cost frozen on each line (moving weighted average);
- Net profit = gross profit − posted expenses;
- Margin = profit ÷ net sales; with zero sales it shows "—", never a division by zero.

Costing method: **moving weighted average**, unchanged and documented in
`InventoryService`.

**Problems found this round**:
- Sale and PO number retry matched the old unique-key names. After the per-business keys, a numbering collision under simultaneous sales would have failed instead of retrying. **Fixed.**
- Reports and exports did not say which business they cover. The subtitle and file name now carry MAIN or KMB.

**Remaining**:
- The negative-balance rule is a business decision. The setting now actually appears on the Settings page (*Purchases* card). My previous report named its location before it was visible; that is corrected here.

## 6. Inventory audit

Unchanged rules, now per business:
- ending stock = Σ movements (database trigger);
- each movement stores product, **business**, type, quantity, stock before and after, source document, time, user and reason;
- no negative stock;
- voids return stock once;
- physical counts record variance.

Not available: **partial returns and refunds** (only full voids exist) and
stock transfers between MAIN and KMB (deliberately impossible). Both need
business rules first.

## 7. Security audit

**Found and fixed this round**:
- A cart could carry over between businesses in the browser.
- The switcher had to be protected on the server for staff (the route is role-guarded; staff are always forced to their home business).
- Backups and integrity checks would otherwise have seen one business only.

Cross-business IDOR (changing an id or parameter) is now refused at two levels:
1. the view makes the other business's row invisible, so the page returns 404 or "not found";
2. the trigger refuses the write even if code tried.

**Remaining concerns**:
- Not exercised against a real database.
- Production settings: HTTPS, `APP_DEBUG=false`, a strong DB password, a fresh `APP_KEY`.
- The views call a stored function, so the DB user needs EXECUTE and, for migrations, CREATE ROUTINE and TRIGGER.

## 8. Testing results

Counts are from the actual runs. "Executed" means it ran here.

| Module | Tests performed (executed here) | Passed | Failed | Status |
|---|---|---|---|---|
| Authentication | `RouteGuardTest` (every route named and guarded, including `/owner`, `/admin`, `/business/switch`; no public state change) ×3, `RouterTest` (routing, CSRF 419, method rules) ×13, `PasswordPolicyTest` ×2 | 18 | 0 | **PASS** for these. `AuthTest` (23), `PortalTest` (7), `RbacTest` (14): **NOT TESTED** (need DB) |
| Owner | Owner dashboard and Owner header rendered with data (switcher present, figures escaped, 30 chart bars) | 2 renders | 0 | **PASS** (render). Owner-only access by URL: **NOT TESTED** |
| Admin | Admin dashboard rendered; `role:admin` guard present in route table (in RouteGuardTest) | 1 render | 0 | **PASS** (render). **NOT TESTED** against DB |
| MAIN | Header suite: switcher visible, MAIN/KMB listed, active marked, menu fits, no overlap, no overflow at 4 widths | 35 (shared with KMB) | 0 | **PASS** (UI). MAIN data isolation: **NOT TESTED** (`BusinessIsolationTest`, 5) |
| KMB | Same header suite; Finance user sees a KMB label and no switcher or switch form | (in the 35) | 0 | **PASS** (UI). KMB data isolation: **NOT TESTED** |
| POS | Real-browser suite: search, categories, cart, stock limits, discounts, totals, cash/change, references, distributor credit, submitted data, per-business saved cart, responsive at 4 widths, no JS errors | 46 | 0 | **PASS** (frontend). Checkout, stock deduction and receipt against the DB (`SaleTest` 13, `HistoryIntegrityTest` 8): **NOT TESTED** |
| Inventory | `SqlFileTest` (migrations split into the expected 186 statements, trigger blocks parsed) ×6 | 6 | 0 | **PASS** (static). `CatalogueTest` 16, `DataIntegrityTest` 6, race tests: **NOT TESTED** |
| Finance | – | – | – | **NOT TESTED** (`FinanceTest` 12, `ReportTest` 7, `PurchaseTest` 16) |
| Distributors | – | – | – | **NOT TESTED** (`DistributorTest` 11) |
| Security | `CspTest` ×2 (no inline script/style/handlers in any view, new ones included), `OutputTest` ×9 (escaping, header injection, foreign redirects, security headers, safe `next`), `UploadValidatorTest` ×5 | 16 | 0 | **PASS** for these. HTTP sweep (`security_check.php`) and cross-business IDOR tests: **NOT TESTED** |
| Other units | `ComponentsTest` 6, `EnvTest` 4, `ValidatorTest` 10, `SpreadsheetTest` 7 | 27 | 0 | **PASS** |

Runner total: `php tests/run.php` gives **67 passed, 0 failed, 218 skipped**.
All 218 skips are "test database not reachable". Separately: 46 POS browser
checks and 35 header/switcher browser checks, all passed.

## 9. Remaining issues and next steps

1. **Run the database suites** on XAMPP (commands below) and send me any failure. Migration 0012 changes the table structure, so this run is the real verification of business isolation.
2. **Partial returns/refunds**: not built (full voids only). Needs a refund policy: cash back or credit, restocking, and approval.
3. **Product images on POS cards**: needs an image upload field. Cards show initials meanwhile.
4. **Per-admin business limits**: every Admin and Owner can switch to both businesses. If some Admins should see only one, add a `user_businesses` list.
5. **Performance**: the business views filter rows with a function call, which is negligible at this shop's volume. Re-check if tables grow past hundreds of thousands of rows.
6. **Negative balances**: decide the rule (*Settings → Purchases → Accounts may go below zero*).
7. **KMB opening data**: products, its opening cash balance and distributors must be entered (or imported) while KMB is selected.

## 10. Deployment readiness

**Not ready for production yet; ready for a staging test.** The code lints.
The frontend works in a real browser, and every non-database test passes.
But the MAIN/KMB separation lives in the database (migration 0012: views,
renamed tables, triggers), and that has not yet run on MySQL or MariaDB.
Once the commands below pass on a copy of your database, it is ready with
the minor issues listed in section 9.

```bat
cd C:\xampp\htdocs\naturganic-pos
rem On a COPY of the live database first (staging):
C:\xampp\php\php.exe bin\migrate.php          (backs up automatically, then applies 0011 and 0012)
C:\xampp\php\php.exe bin\seed.php             (adds KMB's own identity settings)
C:\xampp\php\php.exe bin\integrity.php        (expect: CONSISTENT)
rem Automated tests use the separate, disposable naturganic_pos_test database:
C:\xampp\php\php.exe tests\run.php            (expect: 0 failed, 0 skipped)
C:\xampp\php\php.exe tests\concurrency\sale_race.php
C:\xampp\php\php.exe tests\http\security_check.php http://localhost/naturganic-pos/public
```
