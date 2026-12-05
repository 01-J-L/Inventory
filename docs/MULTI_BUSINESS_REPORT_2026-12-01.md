# MAIN, KMB and NATURGANIC: three workspaces in one system

> **Superseded (same day).** Part A below describes a three-workspace draft that was replaced
> by two workspaces, MAIN and KMB, with staff in one business each and an Admin & Owner
> sign-in portal. See [WORKSPACES_PORTAL_POS_REPORT_2026-12-01.md](WORKSPACES_PORTAL_POS_REPORT_2026-12-01.md).
> Part B (migration 0013) still describes the foundation in use.

Delivery report, 2026-12-01. Migrations `0013_businesses` (two businesses) and
`0014_main_business_and_access` (the third business, MAIN, and per-account access
to several businesses). Branch `feature/0014-three-businesses`.

Part A covers the revision (0014) and is organised by the seven deliverables in the
brief. Part B, kept below, is the original 0013 report, which is still accurate for
everything 0014 does not change. **0013 was never deployed, so an existing
installation receives both migrations in one update.**

---

# Part A. Revision: MAIN, KMB and NATURGANIC (migration 0014)

## A1. Implemented features

| Requirement | What was done | How it was verified |
|---|---|---|
| Three buttons MAIN / KMB / NATURGANIC beside the logo, before the profile | The top bar shows the businesses the user may work in, in that order. The active one is highlighted in its own colour (MAIN slate, KMB blue, NATURGANIC green). "Active workspace:" sits before the buttons on wide screens and in the profile menu on all screens. | HTTP flow (order, highlight, label); screenshots at 1440, 820, 390 and 320 px with no sideways scrolling |
| Complete separation | Every business table carries `business_id` (0013); MAIN is a third, fully separate business with its own cash account, settings and number prefix (`MAIN-`). | Integration tests; HTTP flow creating a product in MAIN and failing to see or open it from KMB and NATURGANIC |
| `businesses` table with id, code, name, description, logo, status, timestamps | `description` and `logo` added; status is `is_active`, timestamps existed. | Schema tests |
| Owner and Admin: all businesses, switching, consolidated report, business settings | New permissions `reports.consolidated` and `business_settings.manage`, granted to Admin and Owner only and blocked for other roles in the permission editor. | Role matrix; HTTP flow |
| Finance / Warehouse: only their **assigned businesses** (plural) | New table `user_businesses`. Users → Edit has a "Businesses this account may work in" checklist and a "Starts in" choice. A user with two businesses sees two buttons. | HTTP flow: Finance with KMB + MAIN sees 2 buttons, switches to MAIN, gets 403 for NATURGANIC (by code and by id) and 404 for a NATURGANIC sale URL |
| Backend enforcement, never trust the frontend | The switch request is checked against the accounts' allowed businesses on the server; forged codes/ids return **403**; forms carry the business they were opened in and are refused (409) if it no longer matches; record URLs of another business return 404. | HTTP flow (forged ids `999`, `ACME`, SQL text, `0`; GET switch; missing CSRF), role matrix 516 checks |
| Switching behaviour | Valid switch → dashboard of the new business with a confirmation "Active workspace: KMB."; the choice persists across pages and is reset at sign-in. | HTTP flow MAIN→KMB→NATURGANIC→MAIN |
| Dashboard widgets per business | Existing widgets plus a new **Recent sales** card; every figure is computed for the active business only. | HTTP flow (KMB counts vs NATURGANIC counts), screenshots |
| Finance and reports per business; documents show the right name | Unchanged from 0013 and re-tested; consolidated report added (below). | HTTP flow exports, receipts, printed report |
| Consolidated comparison | Reports → **Business comparison**: one row per business (sales, net sales, COGS, gross profit, expenses, net income, funds, receivable, payable, inventory) plus a consolidated total; CSV/Excel export headed "Businesses: Main, KMB, Naturganic". Owner and Admin only. | HTTP flow: Owner and Admin 200, Finance and Warehouse 403, export header |
| Business-specific settings | **Business profile** page (company name, address, contact, TIN, receipt header/footer, SKU prefix, reorder default, order and purchase prefixes, description) for the active business. Admin and Owner only. | HTTP flow: Owner saves MAIN profile, only MAIN changes; Finance 403 |
| Safe migration with validation and rollback | 0014 runs a verification procedure **before** it is recorded: all three businesses exist; every record belongs to a registered business; every line, payment, movement and fund entry is in the same business as its parent; each product's stock equals its ledger; every user has access to their home business. Any failure stops the update and keeps the app on the "update required" page. | Upgrade rehearsal on MySQL 8 (below); a test that corrupts a stock figure and confirms 0014 refuses to activate |
| Audit and immutability | Switches (`business.switched`) and refused attempts (`business.switch_denied`), access changes (`user.businesses_changed`) and profile changes (`business.profile_updated`) are audited with user, role, before/after, time and IP. `business_id` cannot be changed by triggers (0013). | HTTP flow audit checks; integration tests |

## A2. Database tables

**Created (0014):** `user_businesses` (user_id, business_id, created_by, created_at;
primary key on the pair; foreign keys `ON DELETE RESTRICT`), filled from each
account's home business.

**Modified (0014):**
- `businesses`: new columns `description`, `logo`; new row **MAIN** (code `MAIN`, prefix `MAIN`); display order MAIN, KMB, NATURGANIC.
- `business_settings`: a complete set of rows for every business (Naturganic copies the current shared values; MAIN and KMB start with their own name and prefixes).
- `financial_accounts`: a "Cash on Hand" account for MAIN.
- `permissions` / `role_permissions`: `reports.consolidated`, `business_settings.manage` (Admin and Owner).

**From 0013 (still part of this update):** `businesses`, `business_settings`;
`business_id` on 23 business tables plus `users` and `audit_logs`; composite foreign
keys; per-business unique keys; triggers that refuse changing `business_id`.

After both migrations: 37 tables, 422 columns, 151 foreign keys, 77 triggers,
27 permissions.

## A3. Files

**New:** `database/migrations/0014_main_business_and_access.sql`,
`database/rollback/0014_down.sql`, `app/Views/business/settings.php`.

**Changed:**
- Services: `BusinessService` (access list per account, switching, 403s), `AccountService` (assigned businesses), `ReportService` (business comparison), `DashboardService` (recent sales), `PermissionAdminService` (blocks the new permissions for other roles).
- Controllers: `BusinessController` (switch, business profile), `ReportController` (consolidated guard and header), `UserController`.
- Views: `layouts/app.php` (three buttons, labels), `dashboard/index.php`, `dashboard/analytics.php`, `users/form.php`, `users/index.php`, `users/show.php`.
- Config and routes: `config/permissions.php`, `config/navigation.php`, `routes/web.php`, `app/Helpers/functions.php`.
- Database: `seeders/01_roles_permissions.sql`, `seeders/04_business_settings.sql`, rebuilt `schema.sql` and `seed.sql`.
- Styles: `resources/css/app.css` and the rebuilt `public/assets/css/app.css`.
- Tests: `SchemaTest`, `SchemaSafetyTest`, `BusinessIsolationTest`, `DashboardTest`, `AdminTest`, `SqlFileTest`, `tests/http/business_flow.php`, `role_matrix.php`, `security_check.php`.

## A4. Migration instructions (WAMP)

1. **Back up first:** phpMyAdmin → your database → Export → Quick → SQL, or
   `mysqldump -u root -p naturganic_pos > backup_before_0014.sql`. Keep the file.
2. Replace the application files with this version (keep your own `.env`).
3. Sign in as Admin. The app shows **Database update required**: click **Apply
   database update**, or run `php bin\migrate.php` from the project folder.
4. Run `php bin\verify-schema.php` (expect `UP TO DATE`) and
   `php bin\integrity.php` (expect `CONSISTENT`).
5. If 0014 stops with a message beginning `0014 verification:`, nothing was activated:
   the message names the inconsistent data. Correct it (or restore the backup) and
   apply again. 0014 is safe to run again after an interruption.
6. Sign in, check the three buttons, then Users → Edit for each Finance/Warehouse
   account and tick the businesses they should work in.

**Rollback:** `database/rollback/0014_down.sql` refuses to run if MAIN has any
records or users; otherwise it deactivates MAIN (it is not deleted, so the audit
trail is never rewritten), removes `user_businesses`, the two permissions and the
new columns. To go back before 0013 as well, then run `0013_down.sql`. Once real
work exists in MAIN or KMB, restore the backup instead.

Note on "transaction-based": MySQL and MariaDB commit every table change
immediately, so a migration cannot be rolled back as one transaction. 0014 is
therefore written to be safe to re-run, checks the data with a verification
procedure before it is recorded, and has a tested rollback script.

## A5. Security improvements

- Business access is decided on the server from the account (`users.business_id` + `user_businesses`), never from the request. Switching to a business outside that list returns **403** and is audited.
- Hiding buttons is not the control: hand-made POSTs, forged ids and codes, GET requests and missing CSRF tokens were all tested and refused.
- Every write form carries the business it was opened in; sending it after switching is refused (409) instead of saving into the wrong business.
- The consolidated report and business profile have their own permissions, checked by route middleware, plus an extra Owner/Admin check on the comparison report; the permission editor cannot grant them to other roles.
- Records of another business answer 404 (not 403), so ids cannot be used to discover what exists elsewhere.
- No business ids are hard-coded in the application; the migration and seeders resolve them by code.

## A6. QA results (executed 2026-12-01)

| Suite | MariaDB 10.11 | MySQL 8.0.46 |
|---|---|---|
| Integration + unit suite (`tests/run.php`) | **307 passed, 0 failed** | **307 passed, 0 failed** |
| HTTP: business separation and switching (`business_flow.php`) — tests A–E plus MAIN, multi-business Finance, profile and comparison | **109 / 109** | **109 / 109** |
| HTTP: role × route matrix, 4 roles | **516 / 516** (+840 hostile requests, 0 server errors) | **456 / 456** (+735, 0 server errors) |
| HTTP: sale / distributor / import / downstream flows | 24/24, 15/15, 13/13, 73/73 | not run |
| HTTP: purchase / finance / security flows | 21/23, 17/18, 167/171 — the 7 failures are the stale checks listed in A7, identical on the code before this revision | not run |
| Concurrency (sale, purchase, distributor, admin, login races) | 5 / 5 passed | not run |
| Browser: sidebar scrolling | 12 / 12 | — |
| Browser: top bar at 1440 / 820 / 390 / 320 px | no sideways scrolling, all three buttons and profile visible, no JavaScript errors | — |
| Upgrade rehearsal: pre-0013 data → 0013 + 0014 | — | all 34 original tables identical except the expected additions (2 cash accounts, 3 permissions, 6 grants, 2 migration rows); all records in NATURGANIC; `verify-schema` UP TO DATE; integrity CONSISTENT |
| Rollback: 0014_down then 0013_down | — | data identical to the pre-upgrade snapshot in all 34 tables; re-applying afterwards works |
| Rollback refusal | 0014_down on a copy with MAIN products: refused with "MAIN already has records", nothing changed | — |

Mapping to the brief's QA list: **A** switching MAIN→KMB→NATURGANIC→MAIN (HTTP flow);
**B** product in MAIN, sale in KMB, expense/finance per business (HTTP flow and
`BusinessIsolationTest`); **C** inventory per business, stock never crossing
(HTTP flow section B and race tests); **D** finance per business and consolidated
totals (HTTP flow, comparison report); **E** security with 4 roles, 403s and
manipulated ids (HTTP flow section D and role matrix); **F** regression of all
modules (the suites above).

Bugs found and fixed during this revision:
- On phones, a table with five or more columns widened the whole page because its visually hidden header had no positioned container. This was an old bug; the new "Recent sales" card exposed it. Fixed in the shared table style.
- Large peso totals in the dashboard KPI tiles and the chart cards widened the page at 390 px and 320 px. This was an older bug that only shows with large figures. Fixed with `min-w-0` and a single column below 400 px.
- At 320 px the three workspace buttons pushed the profile off-screen. Now the logo gives way, the buttons tighten, and as a last resort the switcher scrolls inside itself.
- Test fixtures picked "the first record" without regard to business. On MySQL 8 that landed on KMB records and produced false 404s. The fixtures now pick records from the test accounts' business.

## A7. Remaining issues

- **Logo upload per business** is not implemented. The `logo` column exists; every business shows the current logo.
- **7 stale checks from before this work** still fail: purchase_flow 2, finance_flow 1, security_check 4. They check old page text and controls, and fail the same way on the code before this revision. They were not changed, so the failures stay visible.
- The purchase, finance, security and concurrency suites were run on MariaDB only. The core suite, business flow and role matrix were run on both MariaDB and MySQL 8.
- **WAMP itself was not tested.** Testing used MariaDB 10.11 and MySQL 8.0.46 on Linux with PHP 8.2. Follow A4 and keep the backup.
- **Credentials:** the database password and any keys in the archive you shared earlier should be rotated. `.env` is not in the repository or the zip.
- Opening another business's record by URL returns 404 rather than 403, deliberately (see A5).

---

# Part B. Original report: KMB and Naturganic (migration 0013)

## 1. What was built

One application, one login and one database now serve two businesses, **KMB**
and **Naturganic**, whose operational and financial records are completely
separate. The separation is not a screen filter. It is enforced in three
layers:

| Layer | What it does |
| --- | --- |
| **Database** | Every business-owned row has a required `business_id`, with no default. Composite foreign keys `(business_id, x_id) → parent (business_id, id)` make it impossible for a KMB record to point at a Naturganic one, and the reverse: a sale line, product, account, distributor, supplier, purchase or funds entry. Triggers stop any record from being moved to the other business. |
| **Server** | `BusinessContext` holds the active business for the request. `BusinessService::resolve()` decides it on every signed-in request from the user's account and, for Admin/Owner only, their choice in the server-side session; it never comes from the browser. Every query on business data includes `business_id = <active business>`, so looking up a record of the other business answers "not found" (404). |
| **Checks** | A static test (`BusinessScopeScanner`) fails if any SQL statement in the application touches a business table without the business filter. Integrity checks also verify that stock movements and funds entries belong to the same business as their document. |

### Shared and separate

| Separate per business | Shared by both |
| --- | --- |
| Products, categories, suppliers, cost/selling/distributor prices, stock, reorder levels, stock movements, cost history | User accounts, roles, permissions |
| Purchases (stock-in), supplier payments and deposits | Security, currency, time-zone and sales-policy settings |
| POS sales, receipts, sale lines, payments, voids | Sign-in history, sessions |
| Distributors, their balances, stock, downstream sales and collections | |
| Expenses, expense categories, financial accounts, funds ledger | |
| Imports, reports, exports, dashboard, analytics | |
| Company name, address, TIN, receipt text, SKU and document prefixes (`business_settings`) | |
| Audit trail (system-wide entries such as sign-ins and user changes are kept apart under "System-wide") | |

Document numbers: Naturganic keeps `SO-…`, `PO-…` and `DS-…`. KMB uses
`KMB-SO-…`, `KMB-PO-…` and `KMB-DS-…`, and each business is numbered from 1
on its own. KMB SKUs start with `KMB-`.

## 2. Database changes

**Migration** `database/migrations/0013_businesses.sql` (588 statements, generated
by `scripts/gen_0013_businesses.py`):

- `businesses`: Naturganic keeps **id 1**, so every existing record belongs to it. KMB is id 2 (prefix `KMB`, blue). Businesses cannot be deleted, and their id and code cannot change.
- `business_settings`: per-business company, receipt and numbering values. Naturganic gets its current values. KMB gets the name "KMB", the SKU prefix `KMB-`, and blank address, TIN and receipt header.
- `users.business_id`: the business each account works in. Existing users are assigned to Naturganic.
- `audit_logs.business_id`: the business an action happened in, or NULL for system-wide actions. Entries made before the update are labelled Naturganic, the only business at the time.
- `business_id` on all **23 business-owned tables** (see `App\Support\BusinessTables`). The column is added with default 1, which fills existing rows without updating any of them; the default is then removed, so a new row that doesn't name its business is refused.
- 23 foreign keys to `businesses` and **29 composite foreign keys**, all `ON DELETE RESTRICT`.
- `UNIQUE (business_id, id)` on the 11 parent tables, as the composite-key target. Names, SKUs, barcodes and document numbers are unique **per business**: both businesses may have a "Product A".
- Listing indexes `(business_id, date)` on sales, purchases, payments, movements, expenses, funds, cost history, imports and audit.
- 25 triggers refusing a business change on update. `trg_dim_bi` (distributor stock) and `trg_products_price_history_au` (direct price edits) are recreated so they write the business too.
- The `businesses.switch` permission, granted to Admin and Owner, so applying the update is all it takes.
- A zero-balance "Cash on Hand" account for KMB.

Every step checks first, so the migration is **safe to run again** if it is
interrupted. Tests cover a 0013 stopped after 120 statements, then completed,
then run a second time in full.

**Rollback**: `database/rollback/0013_down.sql`. It refuses to run and changes
nothing once KMB has any record or any user is assigned to KMB. In that case,
restore the backup taken before the update instead. It was tested on MariaDB
and MySQL 8: after the rollback, every table's data is identical to the copy
taken before the update.

**Seeders**: `03_workbook_master_data.sql` and `sample_data.sql` now name
Naturganic. The new `04_business_settings.sql` creates both businesses'
settings on a fresh install.

## 3. Files

New: `app/Controllers/BusinessController.php`, `app/Services/BusinessService.php`,
`app/Support/BusinessContext.php`, `app/Support/BusinessTables.php`,
`database/migrations/0013_businesses.sql`, `database/rollback/0013_down.sql`,
`database/seeders/04_business_settings.sql`, `scripts/gen_0013_businesses.py`,
`scripts/gen_0013_down.py`, `tests/Integration/BusinessIsolationTest.php`,
`tests/Support/BusinessScopeScanner.php`, `tests/http/business_flow.php`, this report.

Changed:
- **Every service that reads or writes business data:** Product, Category, Supplier, Inventory, Purchase, Sale, Distributor, DistributorSale, Expense, Finance, Import, ImportContext, Dashboard, Analytics, Report, Integrity, Settings, Audit, Account, AdminSetup, Auth (sign-in starts in the account's own business), PermissionAdmin.
- **Controllers:** Product, DistributorSale, Funds, Report, User.
- **Core:** `Validator` (`unique`/`exists` are per business), `Csrf::field()` (adds the business marker), `AuthMiddleware`.
- **Helpers, routes, permissions:** `functions.php` (`current_business()`, `business_name()`, `business_text()`, `business_switcher()`), `routes/web.php`, `config/permissions.php`.
- **Views:** layout top bar; user form, list and details; settings; audit filter; distributor and product texts that said "Naturganic" and now name the active business.
- **CSS and schema files:** `resources/css/app.css` and the rebuilt `public/assets/css/app.css`; schema and seed files regenerated.
- **Tests:** fixtures name their business; counts updated for the new tables and permission.

## 4. Switching businesses

- The top bar shows **[Logo] Naturganic Inventory [KMB] [Naturganic] … [profile]**. The active business is a filled button (blue for KMB, green for Naturganic). A thin line in the same colour runs along the top of every page, and the page title and profile menu name the business. Screenshots: `40_…` to `46_…` (desktop, tablet, 390 px and 320 px).
- Clicking the other business sends a **POST** to `/business/switch` with the CSRF token. The server checks the role and permission, validates the business, stores the choice in the server-side session, writes an audit entry, and opens that business's **dashboard**.
- The choice stays in force while navigating, and is re-checked on every request. Signing in again starts in the account's own business.
- **Stale tabs:** every form carries the business it was opened in. A form opened in KMB and submitted after switching to Naturganic in another tab is refused with **409**, and nothing is saved.
- Each switch is audited as `business.switched`, with the user, role, previous and selected business, date and time, and IP address. Refused attempts are audited as `access.denied` / `business.switch_denied`.

## 5. Who can do what

| Role | Switch | Works in |
| --- | --- | --- |
| Admin | Yes | Both; manages records in both; system administration as before |
| Owner | Yes | Both, with the existing Owner permissions (users and settings stay read-only) |
| Finance | No | Only the business on the account |
| Warehouse Staff | No | Only the business on the account |

- Switching needs **both** role Admin/Owner **and** the `businesses.switch` permission. The permission editor refuses to grant it to other roles, and granting it directly in the database still doesn't let another role switch.
- Staff never see the buttons. They see their business's name as a label instead. Hiding the buttons is not the protection: a hand-made switch request from Finance or Warehouse returns 403.
- Admins assign a business on **Users → Add / Edit → Business**. The change takes effect on the user's next click.

## 6. QA results

All results below were run here, on 2026-12-01.

| Module | Test | Expected | Actual | Status |
| --- | --- | --- | --- | --- |
| All | Automated suite, MariaDB 10.11 | all pass | 303 / 303 | PASS |
| All | Automated suite, MySQL 8.0.46 | all pass | 303 / 303 | PASS |
| A. Switching | Admin switches to KMB and back (HTTP) | allowed, highlighted | as expected | PASS |
| A. Switching | Owner switches; lands on KMB dashboard; blue bar; title "KMB" | yes | yes | PASS |
| A. Switching | Selection persists across pages (products, inventory, 18 other pages) | KMB data only | KMB data only | PASS |
| A. Switching | Finance / Warehouse see no buttons, only their business name | no forms | 0 forms, label shown | PASS |
| A. Switching | Finance / Warehouse POST a switch | 403, audited | 403, audited | PASS |
| A. Switching | Switch without CSRF token | 419 | 419 | PASS |
| A. Switching | Forged ids `999`, `ACME`, `2' OR '1'='1`, `0` | 422, nothing changes | 422 | PASS |
| A. Switching | Switch by GET (link/image) | refused | 405 | PASS |
| A. Switching | Switch audited with user, role, previous, selected, time, IP | yes | yes | PASS |
| B. Isolation | Product created in KMB not in Naturganic, and reverse (HTTP + service) | separate | separate | PASS |
| B. Isolation | "Product A" 50/75 in Naturganic, 60/90 in KMB; KMB cost change | Naturganic unchanged | unchanged | PASS |
| B. Isolation | Sales in both: stock 30→28 KMB only, 20→19 Naturganic only | independent | independent | PASS |
| B. Isolation | KMB checkout naming a Naturganic product id | refused | refused, stock unchanged | PASS |
| B. Isolation | Funds: KMB +180 only, Naturganic +75 only; Naturganic expense leaves KMB funds alone | independent | independent | PASS |
| B. Isolation | Transfer to the other business's account; expense paid from it | refused | refused | PASS |
| B. Isolation | Distributors (same name allowed), balances, distributor stock, downstream sales | separate | separate | PASS |
| B. Isolation | Cost history business-specific | yes | yes | PASS |
| B. Isolation | Database refuses cross-business sale line, movement, funds entry, moving a record, row without business | refused | refused | PASS |
| C. History | Upgrade of a pre-0013 database (MySQL 8): every original column of all 34 tables | identical | identical (only additions: KMB account, permission and 2 grants, migration row) | PASS |
| C. History | Same check on the sandbox copy of your data (MariaDB) | identical | identical | PASS |
| C. History | Product ids, sale numbers, receipts, cost history, balances, audit entries kept | kept, all Naturganic | kept | PASS |
| C. History | 28 integrity checks after the upgrade | 0 failing | 0 failing | PASS |
| D. Security | KMB product, edit page, sale and receipt opened from a Naturganic session | 404 | 404 | PASS |
| D. Security | Finance (KMB) opens a Naturganic sale or product by id | 404 | 404 | PASS |
| D. Security | Void a KMB sale or deactivate a KMB product from Naturganic | nothing changes | nothing changes | PASS |
| D. Security | `?business_id=`, `?business=`, `?_business=` added to URLs | ignored | ignored | PASS |
| D. Security | POST carrying a forged business id | refused | 409, nothing saved | PASS |
| D. Security | Form opened in KMB, sent after switching | refused | 409 with explanation | PASS |
| D. Security | Exports: KMB CSV has KMB data only, header "Business: KMB"; Naturganic CSV the reverse; Excel downloads | yes | yes | PASS |
| D. Security | Finance export | 403 (no `reports.export`) | 403 | PASS |
| D. Security | KMB audit entry from Naturganic | 404 | 404 | PASS |
| D. Security | Ended or expired session: pages, then a switch attempt | sign-in page | redirected | PASS |
| D. Security | Re-assigning a staff account | effective next click; old business out of reach | yes | PASS |
| D. Security | Static check: unscoped SQL on business tables | none | none (8 reviewed system-wide exceptions) | PASS |
| E. Reports | KMB daily sales = KMB sales in the database | equal | equal | PASS |
| E. Reports | Inventory valuation per business (KMB 300.00, Naturganic 450.00 in test) | exact | exact | PASS |
| E. Reports | Financial summary: net sales, cost, inventory per business | exact | exact | PASS |
| E. Reports | Dashboard counts per business | own only | own only | PASS |
| E. Reports | Printed report title names the business | yes | yes | PASS |
| Regression | HTTP flows: sale 24, distributor 15, import 13, downstream 72, business 84 | all pass | all pass | PASS |
| Regression | Route × role matrix | 0 wrong | 508 checks, 0 wrong | PASS |
| Regression | Race tests: sale, purchase, distributor, login, admin | pass | 5 / 5 | PASS |
| Regression | Sidebar scroll (browser) | pass | 12 / 12 | PASS |
| Regression | purchase_flow, finance_flow, security_check | | 7 old checks fail (same 7 as before this change: they look for screen text that no longer exists) | FAIL (pre-existing) |
| UI | Top bar at 1440, 820, 390 and 320 px | fits | fits; no overflow from the top bar | PASS |
| Platform | Windows / WAMP itself | | not available here; tested with MySQL 8 and an Apache-style front controller | NOT TESTED |

## 7. Bugs found and fixed during this work

1. **On MySQL 8, a nullable column with its default dropped refuses rows that omit it** (MariaDB fills in NULL). This broke `audit_logs` writes. 0013 now uses `SET DEFAULT NULL`.
2. **New foreign keys reported `NO ACTION` on MySQL 8** where the old ones report `RESTRICT`. InnoDB treats them the same, but 0013 now states `ON DELETE RESTRICT` to match the existing schema.
3. **The switch permission only existed after re-seeding**, so after "Apply database update" Owners would have got 403. 0013 now adds the permission and grants it.
4. **Settings saved for a business compared against nothing on a fresh install**, so unchanged fields were reported as changed. They now compare against the value in use.
5. **A fresh install had no per-business settings**, because 0013 runs before the settings seeder. Seeder `04_business_settings.sql` added.
6. **The business choice could survive signing in again** in the same browser. Sign-in now clears it.
7. **Text said "Naturganic" where it meant "this business"**: reports, notes, menu headings, distributor pages and error messages. In KMB they now say KMB.
8. **Switch audit entries had no user** when no one was signed in yet in the request. The user is now passed explicitly.

## 8. Deployment on your WAMP computer

1. **Back up** the database (phpMyAdmin → Export → SQL) and the project folder.
2. Copy the new files over the project, keeping your own `.env`.
3. Sign in as Admin, tick "I have a backup" and click **Apply database update**. Or, in the project folder: `C:\wamp64\bin\php\php8.x.x\php.exe bin\migrate.php`
4. Run `C:\wamp64\bin\php\php8.x.x\php.exe bin\verify-schema.php`. It must end with **UP TO DATE**. Optionally run `bin\integrity.php`, which should report 0 failing checks.
5. Sign in again. You start in Naturganic with all your records. Click **KMB** to see KMB's empty books.
6. In **Settings**, while in KMB, enter KMB's address, TIN and receipt text.
7. In **Users**, set the business of each Finance and Warehouse account (all start in Naturganic).

If MySQL refuses to create triggers, run the update as `root`, as noted in the previous report.

**Rollback:** while KMB has no records, `mysql -u root -p naturganic_pos < database/rollback/0013_down.sql`, then restore the previous application files. Once KMB has records, restore the backup from step 1 instead.

## 9. Remaining issues and notes

- **Credentials:** rotate the `APP_KEY` and database password that were in the shared archive (carried over from the previous reports).
- **The 7 old screen-text checks** in three HTTP scripts still fail, exactly as before this change.
- **Re-running 0011 or 0012 on their own after 0013** (only possible if someone deletes their rows from `schema_migrations`) is not supported: those older files don't know about `business_id`. Re-running 0013 itself is safe.
- **A small fixed list of system-wide queries is not business-filtered on purpose:** password-reset requests, the system health check, integrity checks over all businesses, and the sample-data guard. The static test lists and enforces these exceptions.
- **The dashboard's password-reset task** (Admin/Owner) counts requests for all accounts, because users are shared.
- **On a fresh install**, KMB's Cash on Hand gets account id 1 and Naturganic's id 2. This is cosmetic only.
- **Below 360 px wide**, some dashboard tables and charts are wider than the screen. This is unrelated to the top bar, which fits at 320 px.
