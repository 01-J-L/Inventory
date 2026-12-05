# MAIN and KMB workspaces, Admin & Owner portal, and POS redesign

Delivery report, 2026-12-01. Migrations `0013_businesses`, `0014_main_business_and_access`
(rewritten) and `0015_retire_draft_workspace` (new). Branch `feature/0014-three-businesses`.

This revision follows the brief "Professional system architecture, development, UI/UX redesign
and security implementation". It replaces the three-workspace draft (MAIN, KMB, NATURGANIC)
delivered earlier today. Three decisions were confirmed before building:

1. **Two workspaces.** The original business, with every existing record, becomes **MAIN**. **KMB**
   is the second, separate business. The empty third workspace from the draft is gone.
2. **Admin and Owner sign in only at `/adminowner`.** `/login` refuses them and points them there.
   `/adminowner` refuses Finance and Warehouse Staff.
3. **Staff work in exactly one business.** Finance and Warehouse Staff have no switcher. Every
   switch request from them is refused (403), even one naming their own business.

---

## 1. Architectural changes

- **One business mechanism, extended rather than duplicated.** 0013 had already added a
  `businesses` table and `business_id` on every business-owned table. It also added composite
  foreign keys, so a line, payment or movement can only point at a record of the same business,
  and triggers that refuse to move a record to another business. This revision reuses all of that.
  It renames the original business to MAIN and keeps its id (1), so no record changes.
- **Server-side context.** The active workspace lives in the server session.
  `BusinessService::resolve()` checks it against the account on every request. Every service
  query is scoped by `business_id`, and a static scanner (`BusinessScopeScanner`) fails the
  test suite if a query on business data is not scoped.
- **Authorization through middleware.** `POST /business/switch` carries
  `permission:businesses.switch` (Admin and Owner only). `BusinessService::switchTo()` checks the
  role again. Granting the permission to another role is blocked in the permission editor.
- **One authentication service, two portals.** `AuthService::attempt()` takes the roles a sign-in
  page accepts. There is no second authentication system.
- **The POS** keeps its controller, service, pricing, payment and accounting rules. Only the view,
  its script and its styles changed, plus two fixes to how the browser keeps the cart.

## 2. Modified and new files

**New**
- `database/migrations/0015_retire_draft_workspace.sql`, `database/rollback/0015_down.sql`
- `app/Views/auth/adminowner.php` (Admin & Owner portal)
- `tests/browser/pos_workspace_test.py` (real-browser POS and workspace test)
- `tests/fixtures/draft_0014_three_workspaces.sql` (the draft 0014, used to test 0015)

**Changed (application)**
- Migrations and seeders:
  - `database/migrations/0014_main_business_and_access.sql` (rewritten for two workspaces)
  - `database/rollback/0014_down.sql`
  - `database/seeders/01_roles_permissions.sql`, `03_workbook_master_data.sql`,
    `04_business_settings.sql`, `sample_data.sql`
  - rebuilt `database/schema.sql` and `seed.sql`
- Services:
  - `app/Services/AuthService.php` (portal role check)
  - `BusinessService.php` (staff never switch)
  - `AccountService.php` (back to one business per account)
  - `AdminSetupService.php`, `PermissionAdminService.php`, `ReportService.php`
- Controllers, middleware and config:
  - `app/Controllers/AuthController.php` (two portals, logout destination)
  - `UserController.php`
  - `app/Middleware/PermissionMiddleware.php` (refused switches audited as such)
  - `config/permissions.php`, `routes/web.php`
- Views:
  - `app/Views/layouts/app.php` (workspace dropdown, staff label)
  - `app/Views/pos/index.php` (POS redesign)
  - `app/Views/auth/login.php`
  - `app/Views/components/form_field.php` (show/hide password)
  - `app/Views/users/form.php`, `index.php`, `show.php`
  - `app/Helpers/functions.php` (switcher list, labels, barcode icon)
- Scripts and styles:
  - `public/assets/js/app.js` (switch guard, password toggle)
  - `public/assets/js/pos.js` (POS)
  - `resources/css/app.css` and the rebuilt `public/assets/css/app.css`

**Changed (tests):**
- Integration tests: `tests/Integration/BusinessIsolationTest.php`, `AuthTest.php`,
  `SchemaSafetyTest.php`, `SchemaTest.php`, `DashboardTest.php`, `AnalyticsReportTest.php`,
  `tests/Unit/SqlFileTest.php`
- Harness: `tests/run.php`, `tests/TestDatabase.php`
- HTTP tests: `tests/http/Browser.php`, `business_flow.php`, `role_matrix.php`, and the other
  flows (business code)
- Other: `tests/concurrency/*.php`, `tests/browser/sidebar_scroll_test.py`

## 3. Database migration details

| Migration | What it does | Safe to re-run | Checks before activating |
|---|---|---|---|
| 0013 (unchanged) | `businesses`, `business_settings`; `business_id` on 23 tables plus `users` and `audit_logs`; composite foreign keys; per-business unique keys; triggers; KMB cash account | yes | migration guard |
| 0014 (rewritten) | The original business becomes **MAIN** (same id 1; only its code and name change; numbering unchanged). Adds `businesses.description` and `.logo` and per-business settings. Adds `reports.consolidated` and `business_settings.manage` for Admin and Owner. | yes | `ngc_0014_verify()`: MAIN and KMB registered; every record in a registered business; lines, payments, movements and fund entries in the same business as their document; stock equal to the stock ledger |
| 0015 (new) | Does nothing on a normal database. On a database that ran the earlier three-workspace draft, it retires the draft's empty extra workspace (deactivated, code `MAIN_UNUSED`, kept for the audit trail), renames the original business to MAIN, and removes the draft's `user_businesses` table. | yes | refuses (nothing changed) if the draft workspace has any record or account; then verifies two active workspaces, no account in an inactive one, and stock equal to the ledger |

Business-code changes need 0013's "a business code cannot change" trigger lifted for one statement.
The migrations drop it, run the single guarded UPDATE and recreate it at once. 0015 runs its
refusal check before touching the trigger, so a refused run leaves the protection in place
(tested).

After all migrations: 36 tables, 418 columns, 148 foreign keys, 77 triggers, 27 permissions.

**Rollback:** run `0015_down.sql`, then `0014_down.sql`, then `0013_down.sql`, in that order (each
refuses to run out of order). `0014_down` renames MAIN back. `0013_down` refuses if KMB has
records. On a database converted from the draft, `0015_down` refuses: restore the backup
instead.

## 4. Workspace architecture

- **Switcher:** next to the Naturganic Inventory branding, labelled "Active workspace:".
  - A button shows the active workspace (green MAIN, blue KMB) and opens a menu with "Main
    Business" and "KMB Business"; the active one is ticked.
  - The top bar also carries a coloured line in the workspace colour, and the page title names
    the workspace.
  - Only Admin and Owner get it. Finance and Warehouse see a plain "Workspace: KMB Business"
    label and the same name in their profile menu.
- **Switching:** a POST with a CSRF token.
  - The server checks the role (middleware and service), stores the choice in the session and
    opens the new workspace's dashboard with "Active workspace: KMB."
  - The choice persists while navigating and is reset to the account's own business at sign-in.
- **Audit:** `business.switched` records user, role, previous workspace, new workspace, time and IP.
  Refused attempts by staff (`business.switch_denied`) are recorded with the workspace they asked for.
- **No accidental switching:**
  - While any form is being sent, the switcher is disabled.
  - If a page has an edited, unsaved form, switching first asks "Switch workspace?" in the app's
    own dialog.
  - The server also refuses (409) a form opened in one workspace and sent after a switch.
  - The POS cart is saved per user and per workspace, so switching never loses or carries a cart.
- **Isolation:** switching never transfers, duplicates, deletes or modifies a record. Every list,
  page, report, export, receipt, dashboard figure and audit entry is the active workspace's.
  Opening another workspace's record by URL returns 404, so ids reveal nothing.
- **Consolidated report:** Reports → Business comparison (Owner/Admin only) shows MAIN and KMB
  side by side plus a total. It is the only place figures are combined.

## 5. Authentication changes

- `/adminowner`: Admin & Owner portal. It has Naturganic branding, username or email, and a
  password field with show/hide. It is responsive and links to "Forgot your password?" and the
  staff sign-in.
- `/login` remains the staff page. Admin or Owner signing in there are not signed in; they are
  sent to `/adminowner` with a message. Finance or Warehouse at `/adminowner` are not signed in;
  they are sent to `/login` with a message.
- Both pages share the same safeguards:
  - Password hashing, lockout after 5 failures, network throttle after 20, session table and
    audit log.
  - Session ID and CSRF token regenerated at sign-in.
  - Open redirects blocked: an absolute or `//` "next" goes to the dashboard.
- **No account enumeration:** the role is checked only after the password. A wrong password or
  an unknown account gets the same "Incorrect username/email or password" on either page.
- A right password on the wrong page does not count toward the account lockout. It is recorded
  (`wrong_portal`) and counts toward the network throttle.
- Sign-out returns Admin and Owner to `/adminowner` and staff to `/login`.
- After sign-in, Admin and Owner get their role's dashboard (unchanged role-based dashboard).

## 6. POS layout improvements

| Before (verified) | After |
|---|---|
| With items in the cart, the cart table was wider than its column: the page scrolled sideways (**335 px on desktop, 377 px on a phone**) and the totals were off-screen | Cart lines are compact two-row cards; **no sideways scrolling at 1440, 820, 390 or 320 px** (measured) |
| Customer section above everything, product list in plain buttons | Two columns: products left (search, separate **barcode field**, **category chips**, product **cards** with a lettered tile, name, SKU, price, stock, Add); cart right, sticky, with customer, lines (± quantity, remove, unit price, line discount, line total), subtotal, order discount, large **Total**, payment method buttons, cash received, **change**, Complete sale |
| On phones the cart was below a long product list | Phones and tablets: products fill the screen; a bottom bar ("View cart · 2 items · ₱245.00") opens the cart as a sheet with Complete sale always reachable |
| Cart saved per user only | Cart saved **per user and per workspace**: a MAIN cart never appears in KMB |

Unchanged on purpose: field names, the server's price and stock re-check, the idempotency key
(duplicate submissions save one sale), the confirmation dialog, payment rules, distributor credit
rules and receipts. Products have no image column, so the cards show a lettered tile instead of a
photo.

## 7. Security improvements

- Workspace switching:
  - Gated by route middleware (`permission:businesses.switch`), with the role checked again in
    the service.
  - Hand-made requests from Finance or Warehouse get 403 and are audited.
  - Forged codes, ids, SQL text, `NATURGANIC` and the retired `MAIN_UNUSED` are refused.
- A session naming a workspace the account may not use is ignored and corrected on the next request.
- Separate portals by role, enforced on the server after password verification; nothing about
  the account is revealed.
- Session fixation (new session ID at sign-in), CSRF on sign-in, logout and switching, and open
  redirects were each tested over HTTP.
- Test-isolation fix: the test runner now points shared services at the test database before every
  test. Ten test classes reset them to the application database, which on MySQL 8 made the
  throttle test read a QA setting. That was a test fault, not an application fault.

## 8. QA test results

Executed 2026-12-01 on MariaDB 10.11 and MySQL 8.0.46 with PHP 8.2, Chrome via Playwright.

| Area | Result | Evidence |
|---|---|---|
| Integration and unit suite | **PASS** | MariaDB 309/309; MySQL 8 309/309 |
| Scenario 1: MAIN (Admin at `/adminowner`, dashboard, products, sale, purchase, movements, distributor balance, finance, all records MAIN) | **PASS** | `business_flow.php` sections A–B, E; POS browser test (walk-in cash sale and distributor credit sale in MAIN) |
| Scenario 2: KMB (switch, MAIN hidden, KMB product, KMB sale, KMB purchase, inventory, finance) | **PASS** | `business_flow.php`; POS browser test (KMB GCash sale by barcode) |
| Scenario 3: isolation both ways (products, sales, purchases, distributors, expenses, payments, reports, inventory unchanged) | **PASS** | `business_flow.php` B/D (123/123 on both servers); `BusinessIsolationTest` 12/12 |
| Scenario 4: roles (Admin/Owner switch; Finance/Warehouse cannot; cannot sign in at `/adminowner`; server-side 403) | **PASS** | `business_flow.php` portal and A; `AuthTest` portal test; role matrix MariaDB 524/524, MySQL 8 512/512, 0 server errors from 840/819 hostile requests |
| Scenario 5: POS desktop, tablet, phone (search, barcode, categories, add/remove, quantities, stock limit, discounts, payment methods, partial payment, cash change, distributor balance, completion, receipt, inventory deduction, duplicate submission) | **PASS** | `pos_workspace_test.py` 58/58 (1440, 820, 390, 320 px) |
| Security: unauthorized switching, URL/IDOR, forged business ids, CSRF, stale forms, session fixation, open redirect, wrong portal, enumeration, ended sessions | **PASS** | `business_flow.php`, `security_check.php` |
| SQL injection | **PASS** | role matrix sends 7 hostile payloads to every route: 0 server errors; switch with `2' OR '1'='1` refused |
| Session hijacking | **PASS** (existing protections) | `AuthTest`: copied or revoked session rejected, idle and absolute timeouts |
| Regression: sale, distributor, import, downstream flows | **PASS** | 24/24, 15/15, 13/13, 73/73 (sale flow also 24/24 on MySQL 8) |
| Regression: concurrency (sale, purchase, distributor, admin, login races) | **PASS** | 5/5 |
| Regression: sidebar scrolling | **PASS** | 12/12 |
| Regression: security, purchase, finance flows | **FAIL (old stale checks)** | 168/171, 21/23, 17/18. The 6 failing checks look for Bootstrap-era page text (`is-invalid`, `Today&apos;s sales`, payment-form wording) that the current interface no longer outputs. They failed the same way before this work and were left visible, not edited to pass. |
| Upgrade: pre-0013 data → 0013–0015 (MySQL 8) | **PASS** | 34 original tables identical except expected additions (KMB cash account, 3 permissions, 6 grants, 3 migration rows); all records in MAIN; integrity CONSISTENT |
| Rollback: 0015_down → 0014_down → 0013_down (MySQL 8) | **PASS** | data identical to the pre-upgrade snapshot; wrong order refused; re-applying works |
| Draft database conversion (0015) | **PASS** | MariaDB and MySQL 8: draft converted, only business codes/permissions changed; with records in the draft workspace: refused, nothing changed, trigger intact |
| Fresh install from the delivered zip | **PASS** | clean unzip: 15 migrations, MAIN (id 1) and KMB (id 2), verify-schema UP TO DATE, integrity CONSISTENT, suite 309/309; no `.env` in the archive |
| POS browser test on MySQL 8 | **NOT TESTED** | run on MariaDB only (same PHP code) |
| Security/purchase/finance/import/downstream/distributor flows and races on MySQL 8 | **NOT TESTED** | run on MariaDB only |
| WAMP itself | **NOT TESTED** | no WAMP in the test environment |
| Real barcode scanner hardware | **NOT TESTED** | simulated (keyboard input + Enter, which is how USB scanners type) |

## 9. Bugs found and fixed

1. **POS cart overflow** (verified before the redesign): the page scrolled sideways by 335 px on
   desktop and 377 px on a phone once items were in the cart.
2. **POS cart carried across workspaces**: the saved cart was keyed by user only, so after a
   switch a MAIN cart was loaded in KMB, where its lines were dropped and other choices, such as
   the payment account, carried over. It is now keyed by user and workspace.
3. **Switcher menu opened over its own button** with its heading cut off: the absolutely
   positioned menu had no `top`.
4. **0015 refusal message too long for MySQL 8** (limit 128 characters); MariaDB accepted it.
   Shortened.
5. **Test isolation**: shared services left pointing at the application database between tests.
   Fixed in the runner.
6. **Role-matrix fixture** opened records of whichever business came first, and an expense
   document that does not exist. Both are now chosen correctly.

## 10. Remaining issues

- **The 6 stale checks** listed above (security 3, purchase 2, finance 1). Previously there were 7.
- **Product images:** the database has no image column; POS cards show a lettered tile. Adding
  photos would be a separate feature (upload, storage, migration).
- **Logo per business:** the `logo` column exists; upload is not built; both workspaces show the
  Naturganic logo.
- **Labels in MAIN** now read "Main sales" and "Owed to Main" (they read "Naturganic" before). KMB
  reads "KMB sales". Say if MAIN should keep the word "Naturganic".
- **Not tested on WAMP** and not with a physical barcode scanner.
- **Credentials:** rotate the database password and keys that were in the archive shared earlier.
  `.env` is not in the repository or the zip.

## 11. Applying the database migrations (WAMP)

1. **Back up:** phpMyAdmin → database → Export → Quick → SQL (or
   `mysqldump -u root -p naturganic_pos > backup_before_update.sql`).
2. Replace the application files with this version; keep your own `.env`.
3. Open `http://localhost/<folder>/adminowner` and sign in as Admin. The app shows **Database
   update required**: click **Apply database update** (or run `php bin\migrate.php`).
   - From the original version, it applies 0013, 0014 and 0015.
   - From the earlier KMB build, it applies 0014 and 0015.
   - From the three-workspace draft, it applies 0015 only.
4. Run `php bin\verify-schema.php` (expect `UP TO DATE`) and `php bin\integrity.php`
   (expect `CONSISTENT`).
5. If a step stops with a message starting `0014 verification:` or `0015:`, nothing was activated.
   The message names the problem. Restore the backup or correct the data, then apply again.
6. Users → Edit: make sure each Finance and Warehouse account is in the right workspace.

## 12. Testing locally

```bat
:: everything below needs a COPY of the database whose name ends in _qa
php bin\migrate.php
php tests\run.php                                   :: integration + unit (uses DB_TEST_DATABASE, name ending in _test)
php -S 127.0.0.1:8080 -t public                     :: in a second window, with DB_DATABASE=<copy>_qa
php tests\http\business_flow.php http://127.0.0.1:8080
php tests\http\role_matrix.php http://127.0.0.1:8080
python tests\browser\pos_workspace_test.py          :: needs Playwright + Chrome, an Admin QA account and KMB products
```

Manual check: sign in at `/adminowner` as Admin, then:

1. Open the MAIN ▼ button and switch to KMB. Check the products, dashboard and POS change.
2. Make a sale in KMB, then switch back and check MAIN's stock is unchanged.
3. Sign in at `/login` as Finance: there is no switcher, and `/adminowner` refuses the account.
