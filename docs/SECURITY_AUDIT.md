# Naturganic Corpo POS: final testing and security audit (Phase 14)

Audit date: November 28, 2026. Scope: the whole application as delivered in
Phase 14, including the code, the database schema and triggers, and the pages
over real HTTP (Apache, PHP 8.3, MariaDB).

**Result:** 7 problems were found. All were fixed and pinned by tests. One
was high priority and none were critical. No known problem remains open.

## 1. How it was tested

| Layer | Tool | Size |
|---|---|---|
| Unit and integration | `php tests/run.php` | 277 tests, each in a rolled-back transaction on a rebuilt test database |
| Every route × every role over HTTP | `tests/http/role_matrix.php` | 121 routes, 468 role/route requests, compared with the brief's permission matrix (not with the database) |
| Hostile input over HTTP | `tests/http/role_matrix.php` (second pass) and `tests/http/security_check.php` (sweep) | 756 hostile requests to every route, plus 39 pages × 7 payloads × 26 parameters |
| Security behaviour over HTTP | `tests/http/security_check.php` | 171 checks |
| Business flows over HTTP | `tests/http/*_flow.php` (5 scripts) | 93 checks: stock-in, sales, distributors, funds and expenses, Excel import |
| Concurrency | `tests/concurrency/*_race.php` (4 scripts) | simultaneous processes: sales, stock-in, last Admin, brute force |
| Data consistency | `bin/integrity.php` (also on the System check page) | 19 read-only checks over the whole database |
| Code review | manual and grep-assisted | SQL building, output escaping, file handling, sessions, headers, dangerous functions |

The scripts that write data ran on a throwaway copy of the database
(`naturganic_pos_qa`), after the flow scripts had created every kind of record.

## 2. Findings and fixes

| # | Severity | Finding | Fix | Pinned by |
|---|---|---|---|---|
| P14-2 | **High** | **The brute-force lock could be bypassed with simultaneous requests.** 30 wrong passwords sent at the same moment were all checked against the hash. The failure counter lost updates, so the account never locked. | Sign-in now checks and counts with the user row locked (`SELECT … FOR UPDATE`): guesses for one account wait for each other. Now at most 5 are checked, then the account locks. | `tests/concurrency/login_race.php`, `RegressionTest::testFailedSignInsAreCountedOnTheLockedRow` |
| P14-1 | Medium | A supplier's page crashed (HTTP 500) as soon as any product listed that supplier. The product query lacked the cost column the page shows. | Column added to the query. | `RegressionTest::testSupplierPageListsItsProductsWithCost`, `security_check` |
| P14-3 | Medium | **Information disclosure:** the full System check page was public whenever `APP_ENV` was not `production`. It showed the PHP and database versions, database name, settings and record numbers. A shop PC left in `local` mode would show this to its whole network. | Full details only for users with `settings.view` (Owner, Admin), or while no Admin exists yet (first install). Everyone else gets `{"status":"ok"}` or `fail`. | `RegressionTest::testSystemCheckDetailsNeedSettingsPermissionOnceAnAdminExists`, `security_check` |
| P14-4 | Medium | Text that was not a date in the **audit trail** date filters caused a 500, for example `/audit?from=' OR 1=1`. No injection was possible (the value never reached SQL), but it was a crash. | Dates are validated in the controller, and again at the last point before use. | `RegressionTest::testDateFiltersIgnoreAnythingThatIsNotADate`, `security_check` sweep |
| P14-5 | Medium | The same date problem in the **login history** filters on a user's page (`/users/{id}?from=…`). | Validated in `AuthService::loginHistoryPage`. | same test, `role_matrix` hostile pass |
| P14-6 | Low | A NUL byte in a report filter (`%00`) reached PHP's date functions, which throw on it (500). | NUL bytes are removed from every submitted value as the request is read. No form needs one. | `RegressionTest::testNulBytesAreRemovedFromEveryRequestValue` |
| P14-7 | Low | Defence in depth: the stored path of an uploaded import file was trusted when read back. | Only paths of the form `imports/YYYY/MM/<32 hex>.xlsx|csv` (what the upload writes) are opened. | `ImportTest` |

In the development copy, the consistency check also flagged the sample
records (`sample_data.sql`): they had no audit entries. The sample data now
writes them, and `SchemaTest` checks that sample data passes every
consistency check.

## 3. What was verified (14.1–14.4)

### 14.1 Roles: every permission in the matrix

`role_matrix.php` signs in as Warehouse Staff, Finance, Owner and Admin. It
requests every page and posts to every form. Each answer is compared with the
matrix in `config/permissions.php` (the brief's table):

- a role without the permission gets **403**;
- a role with it never gets 403, 404, 405 or 500;
- guest pages send signed-in users home.

Result: 468 of 468 as expected. Inside-page rules are also tested:

- Warehouse never sees money, cost totals, profit or reports;
- Finance can view reports but cannot export, and cannot void;
- the Owner is read-only on users and settings;
- each kind of import needs its own permission.

### 14.2 Functions

| Function | Main evidence |
|---|---|
| Login and logout | `AuthTest`, `security_check` (sign in and out, session fixation, open redirect) |
| Password reset | `AuthTest`, `AdminTest`, `security_check` (link, one-time password, expiry, single use) |
| Product registration | `CatalogueTest`, `ImportTest`, `purchase_flow` |
| Inventory updates | `CatalogueTest`, `DataIntegrityTest` |
| Stock-in processing | `PurchaseTest`, `purchase_flow`, `purchase_race` |
| Sales processing | `SaleTest`, `sale_flow`, `sale_race` |
| Payment calculations | `SaleTest`, `DistributorTest`, `sale_flow` (change, partial payments, credit, reversals) |
| Purchase calculations | `PurchaseTest` (line discounts, totals, moving average cost) |
| Distributor profit | `DistributorTest`, `distributor_flow`, `ReportTest` (frozen cost, order discounts) |
| Expense recording | `FinanceTest`, `finance_flow` |
| Funds management | `FinanceTest`, `finance_flow` (opening balance, transfers, reversals, deposits) |
| Reports | `ReportTest` (figures worked out by hand, mutation-checked) |
| Excel import and export | `ImportTest` (with the business workbook), `SpreadsheetTest`, `import_flow` |
| User management | `AdminTest`, `admin_race`, `security_check` |

### 14.3 Security

| Area | How it is prevented | Tested by |
|---|---|---|
| SQL injection | PDO prepared statements with native prepares (`ATTR_EMULATE_PREPARES=false`). Dynamic SQL parts are only whitelisted column names. No user value is ever concatenated into SQL. | `DatabaseTest`, the login form in `security_check`, both hostile sweeps |
| CSRF | Token on every POST, PUT and DELETE (global middleware, `hash_equals`), plus `SameSite=Lax` cookies. GET never changes data. | `RouterTest`, `security_check` (419 without a token) |
| XSS | Every output escaped with `e()`. Strict CSP with no inline scripts or styles, enforced by `CspTest`. JSON blocks use `JSON_HEX_*`. | `CspTest`, `security_check` (searches, audit, sweep), stored hostile names on the QA copy |
| Session management | Session id regenerated at sign-in. Idle (30 min) and absolute (12 h) limits. Server-side session rows, revoked on sign-out, deactivation, role change and password change. `HttpOnly`, `Secure` in production. | `AuthTest`, `AdminTest`, `security_check` |
| Brute force | Per-account lock (5 tries, 15 min, now race-proof), per-address block, the same answer and timing for unknown accounts, and forgot-password requests limited per address. | `AuthTest`, `login_race`, `security_check` |
| File upload | The file's content decides its type. Double and executable extensions are refused. Files are stored outside `public/` under random names and never executed (`.htaccess` deny, and `php` files denied in `public/`). Documents are served with `nosniff` and a sandbox CSP. Workbooks are read without XXE, with zip-bomb and path-traversal limits. | `UploadValidatorTest`, `ImportTest`, `SpreadsheetTest`, `finance_flow`, `security_check` |
| Authorization bypass | Every route carries a permission middleware, enforced by `RouteGuardTest`. Service-level checks repeat it (imports, report kinds, last Admin). Permissions are read from the database on every request. | `RouteGuardTest`, `role_matrix` |
| Direct URL access | Same as above. Project files outside `public/` are not served (the root `.htaccess` redirects to `public/`; dotfiles are denied). | `role_matrix`, `security_check` ("files that must never be served") |
| Unauthorized database operations | 36 triggers make ledgers append-only and history immutable, and stop deletion of master records and of the last Admin, even from phpMyAdmin. | `SchemaTest`, `DataIntegrityTest::testRecordsCannotBeChangedOrDeletedBehindTheApplication` |

### 14.4 Data integrity

| Requirement | Evidence |
|---|---|
| Purchases increase stock correctly | `DataIntegrityTest`, `PurchaseTest`, consistency check "Every stock-in line added its stock" |
| Sales decrease stock correctly | `DataIntegrityTest`, `SaleTest`, consistency check "Every sale line took its stock out exactly once" |
| Failed transactions do not change stock | `DataIntegrityTest::testFailedTransactionsChangeNothing`. This includes a crash forced after stock, payment and audit rows were written; everything rolled back. |
| Completed sales cannot be processed twice | one-time form keys (`DataIntegrityTest`, `sale_race`), voids refused twice, consistency check "one per form submission" |
| Financial records remain accurate | consistency checks: payments, expenses and the funds ledger, reversals, no overpayment; `FinanceTest`; `ReportTest` |
| Historical prices and costs unchanged | `DataIntegrityTest::testHistoricalPricesAndCostsNeverChange`; triggers refuse edits to sale and purchase lines |
| Audit records retained | append-only `audit_logs` (triggers); consistency check "every sale, purchase and expense has its audit entry" |

## 4. Residual risks (accepted, with reasons)

- **The per-address throttle counts are not row-locked.** Simultaneous
  requests from one address can slightly exceed 20 failures. The per-account
  lock is what protects passwords, and it is now race-proof.
- **PhpSpreadsheet itself is untested here.** packagist.org is blocked in
  the build environment. The built-in reader and writer are fully tested.
  Run one import and one Excel export after `composer install`.
- **Production safety depends on the server configuration** (HTTPS, cookie
  `Secure` flag, `APP_DEBUG=false`, file permissions). The System check marks
  each as FAIL in production until set. Phase 15 documents the set-up.
- **The application's database user needs DDL only to run migrations.** For
  production, Phase 15 documents a separate user for migrations and a
  data-only user for the app.
- **Reset links are handed over by the Admin** (no email server, Q17
  default). They are single-use, expire, and are stored only as SHA-256.

## 5. How to repeat the audit

```bat
php tests\run.php
php tests\concurrency\sale_race.php
php tests\concurrency\purchase_race.php
php tests\concurrency\admin_race.php
php tests\concurrency\login_race.php
php bin\integrity.php
php tests\http\security_check.php http://localhost/naturganic-pos/public
rem On a throwaway copy whose name ends in _qa (see README section 4):
php tests\http\purchase_flow.php     http://localhost/naturganic-pos/public
php tests\http\sale_flow.php         http://localhost/naturganic-pos/public
php tests\http\distributor_flow.php  http://localhost/naturganic-pos/public
php tests\http\finance_flow.php      http://localhost/naturganic-pos/public
php tests\http\import_flow.php       http://localhost/naturganic-pos/public
php tests\http\role_matrix.php       http://localhost/naturganic-pos/public
```

Expected:

- 277 passed;
- `Race test passed` from each race test;
- `CONSISTENT`;
- 171 passed;
- the flows 23, 24, 15, 18 and 13 passed;
- 468 of 468 as expected, and 0 server errors from the hostile requests.
