# Naturganic Corpo POS & Inventory System

Point of Sale and Inventory Management System for Naturganic Corpo, written in
**native PHP 8.2+ with MySQL/MariaDB**. It uses no framework; Composer installs
only PhpSpreadsheet.

**Current status: all modules built (Phases 1–14), plus the December 2026
work: MAIN and KMB as separate businesses with a switcher (section 2.10), a
redesigned point of sale, separate Owner and Admin sign-in, frozen product snapshots on every
sale and purchase line, effective-dated price history, physical counts with
variance, exact integer cost arithmetic and automatic pre-migration backups.
See [docs/AUDIT_2026-12.md](docs/AUDIT_2026-12.md) and
[docs/REPORT_MAIN_KMB_2026-12.md](docs/REPORT_MAIN_KMB_2026-12.md).**
- Phase 1 provides routing, PDO, sessions, CSRF, error handling and `/health`.
- Phase 2 provides the 28-table schema, with integrity enforced by the database
  itself, the permission matrix, the workbook's products and distributors, and
  a secure first-Admin setup.
- Phase 3 provides sign-in by username or email, lockout, session control,
  password change and reset, login history, and safe file uploads.
- Phase 4 enforces the brief's permission matrix on the server for every route,
  tested for all 4 roles against all 8 modules.
- Phase 5 adds the Bootstrap 5 interface and a role-specific dashboard: each
  role sees only the figures and menu items it is allowed to.

Phases 6–14 (products, stock-in, POS, distributors, finance, reports, users,
Excel import, final audit) are documented in section 8. See
[docs/DATABASE.md](docs/DATABASE.md) for the database reference.

---

## 1. Requirements

| Item | Minimum | Notes |
| --- | --- | --- |
| PHP | 8.2 | XAMPP 8.2.x or Laragon 6 with PHP 8.2/8.3 |
| PHP extensions | pdo_mysql, mbstring, json, session, fileinfo, openssl | On by default in XAMPP and Laragon |
| PHP extensions for Excel (Phase 11+) | zip, gd, xml, xmlreader, xmlwriter, dom, simplexml, zlib, iconv, ctype | **XAMPP on Windows:** `gd` and `zip` are often off. See step 2.3. |
| Database | MariaDB 10.4+ or MySQL 8.0.16+ with InnoDB | XAMPP and Laragon qualify. MySQL 5.7 runs but does not enforce CHECK constraints. |
| Web server | Apache 2.4 with `mod_rewrite` | On by default in XAMPP and Laragon |
| Composer | 2.x | https://getcomposer.org |

---

## 2. Install on XAMPP (Windows)

### 2.1 Put the project in htdocs

Copy the `naturganic-pos` folder to:

```
C:\xampp\htdocs\naturganic-pos
```

### 2.2 Start Apache and MySQL

Open the **XAMPP Control Panel** and click **Start** next to *Apache* and *MySQL*.

### 2.3 Enable the Excel extensions (one time)

1. In the Control Panel, click Apache **Config → PHP (php.ini)**.
2. Find these lines and remove the leading `;`:
   ```ini
   extension=gd
   extension=zip
   ```
3. Save the file, then **Stop** and **Start** Apache.

### 2.4 Create the database (phpMyAdmin)

1. Open http://localhost/phpmyadmin
2. Click **Databases**.
3. Database name: `naturganic_pos`. Collation: **`utf8mb4_unicode_ci`**.
4. Click **Create**.

Alternatively, run this in the **SQL** tab:

```sql
CREATE DATABASE naturganic_pos CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
```

Create a second empty database the same way, named **`naturganic_pos_test`**.
Only the automated tests use it, and they wipe it on every run.

### 2.5 Install Composer and PhpSpreadsheet

1. Download and run **Composer-Setup.exe** from https://getcomposer.org/download/.
   When it asks for PHP, choose `C:\xampp\php\php.exe`.
2. Open **Command Prompt** and run:
   ```bat
   cd C:\xampp\htdocs\naturganic-pos
   composer install
   ```

The app also runs without this step until Phase 11. The system check reports
whether PhpSpreadsheet is installed.

### 2.6 Create the `.env` file and the app key

```bat
cd C:\xampp\htdocs\naturganic-pos
copy .env.example .env
C:\xampp\php\php.exe bin\keygen.php
```

Open `.env` in a text editor and check these values. They match XAMPP's
defaults:

```ini
APP_URL=http://localhost/naturganic-pos/public
DB_HOST=127.0.0.1
DB_PORT=3306
DB_DATABASE=naturganic_pos
DB_USERNAME=root
DB_PASSWORD=
```

### 2.7 Create the tables and the first Admin

```bat
cd C:\xampp\htdocs\naturganic-pos
C:\xampp\php\php.exe bin\migrate.php --seed
C:\xampp\php\php.exe bin\install.php
```

* `migrate.php --seed` creates the 28 tables and loads the roles, permissions,
  settings, and the 13 products and 4 distributors from the workbook.
* `install.php` creates the first Admin. Press **Enter** at each prompt to accept
  the defaults: username **`admin`** and a **random one-time password**, shown
  once. You can override the name, username, email and password with `--name=`,
  `--username=`, `--email=` and `--password=`. Either way the password must be
  replaced at the first sign-in (there is no well-known default password).

If you prefer phpMyAdmin: **Import** `database/schema.sql`, then
`database/seed.sql`, then run `install.php`. See
[docs/DATABASE.md §5](docs/DATABASE.md).

### 2.8 Verify

* Browser: **http://localhost/naturganic-pos/public/health**. You should see
  *"Ready: PHP can reach the database"*. The **Schema** section shows one
  warning until prices are entered: *13 product(s) still need cost, price and
  unit*.
* Command line:
  ```bat
  C:\xampp\php\php.exe bin\check.php
  ```
  This ends with `READY: PHP is connected to MySQL.`

Opening http://localhost/naturganic-pos/ redirects to `/public/`
automatically.

### 2.9 Sign in for the first time

There are three sign-in pages. Each accepts only its own roles, and the role is
checked on the server, so using the wrong page is refused:

| Page | Who signs in there |
| --- | --- |
| `/adminlogin` | Admin accounts |
| `/ownerlogin` | the Owner |
| `/login` | Warehouse and Finance staff (cashiers) |

1. Open **http://localhost/naturganic-pos/public/adminlogin**.
2. Sign in with username **`admin`** and the **one-time password** that
   `install.php` printed.
3. You are asked to choose your own password straight away. Then you land on
   the Admin dashboard (`/admin`).
4. Create the Owner and staff accounts under *Users*. The Owner signs in at
   `/ownerlogin` and lands on the Owner dashboard (`/owner`).

Forgot the password? Run `C:\xampp\php\php.exe bin\user.php reset-link <username>`
and open the link it prints.

> **Upgrading from Phase 2:** run `php bin/seed.php` once. It adds two new
> security settings (`security.ip_max_failures`,
> `security.admin_reset_link_hours`) without touching your data. The app uses
> safe defaults until you do.

### 2.10 Two businesses: MAIN and KMB

The system keeps two businesses, **MAIN** and **KMB**, with completely
separate products, stock, sales, distributors, suppliers, purchases, expenses,
funds, reports and settings (name, address, TIN, receipt text, prefixes).

- **Owner and Admin** switch with the selector beside the logo in the top bar
  (`MAIN ▾`). Switching only changes what is shown; it never moves, merges or
  edits a record.
- **Warehouse and Finance staff** always work in their *home business* (set
  per user under *Users → Edit → Business*); they see the business name but
  no switcher.
- The separation is enforced by the database: each business-owned table is
  stored as `<name>_all` with a `business_id`, a view with the original name
  shows the active business only, and triggers refuse writes to, or links
  with, the other business. See `database/migrations/0012_business_separation_main_kmb.sql`.
- All existing records belong to MAIN. KMB starts empty, with one zero-balance
  *Cash on Hand* account; record its opening balance under *Funds*.
- **Future migrations** must `ALTER TABLE <name>_all` (not the view);
  `php bin/migrate.php` recreates the views afterwards.

---

## 3. Install on Laragon (Windows)

1. Copy the folder to `C:\laragon\www\naturganic-pos`.
2. Click **Start All** in Laragon. Laragon creates **http://naturganic-pos.test**
   automatically. If the address doesn't open, right-click Laragon and choose
   **Apache → Reload**.
3. **Database:** click **Database** in Laragon (HeidiSQL) or open phpMyAdmin.
   Create `naturganic_pos` and `naturganic_pos_test`, both with collation
   `utf8mb4_unicode_ci`.
4. Click **Terminal** in Laragon and run:
   ```bash
   cd C:\laragon\www\naturganic-pos
   composer install
   copy .env.example .env
   php bin/keygen.php
   php bin/migrate.php --seed
   php bin/install.php
   ```
5. In `.env`, set `APP_URL=http://naturganic-pos.test`. Laragon's MySQL user is
   `root` with an empty password, the same as the defaults.
6. Open **http://naturganic-pos.test/health**, or run `php bin/check.php`.

---

## 4. Run the tests

```bash
php tests/run.php            # all 277 tests
php tests/run.php Auth       # only tests whose class name contains "Auth"
```

* `DatabaseTest` uses your normal database but creates **temporary** tables
  only, so your data is never touched.
* `SchemaTest` and `AuthTest` **drop and rebuild** the database named in `DB_TEST_DATABASE`
  (default `naturganic_pos_test`). It refuses any name that doesn't end in
  `_test`. If that database doesn't exist, those tests are skipped.

Expected result:

```
277 passed, 0 failed, 0 skipped
```

### End-to-end security check (over real HTTP)

With Apache and MySQL running, this signs in, out, gets locked out and resets
passwords through the real pages, the way a browser or an attacker would:

```bat
C:\xampp\php\php.exe tests\http\security_check.php http://localhost/naturganic-pos/public
```

Expected: `171 passed, 0 failed`. It runs on a development copy only and is
refused when `APP_ENV=production`. It creates four `qa_…` accounts (Finance,
Warehouse, Owner) and deactivates them at the end, because users are never
deleted. It creates no products, purchases, sales or stock movements. It needs the
PHP `curl` extension, which XAMPP enables by default.

### Business flows and race tests

These two scripts **write** purchases, stock and payments, so they never touch
your real data.

* **The full stock-in flow over HTTP** (record → double submit → pay → reverse)
  runs only when `DB_DATABASE` ends in `_qa`. Make a throwaway copy, point
  `.env` at it, run the script, then switch back and drop the copy:

  ```bat
  C:\xampp\mysql\bin\mysqldump -u root --routines --triggers naturganic_pos > qa.sql
  C:\xampp\mysql\bin\mysql -u root -e "CREATE DATABASE naturganic_pos_qa"
  C:\xampp\mysql\bin\mysql -u root naturganic_pos_qa < qa.sql
  rem set DB_DATABASE=naturganic_pos_qa in .env, then:
  C:\xampp\php\php.exe tests\http\purchase_flow.php http://localhost/naturganic-pos/public
  rem set DB_DATABASE back, then: DROP DATABASE naturganic_pos_qa
  ```

  Expected: `23 passed, 0 failed`. On the same kind of copy,
  `tests\http\sale_flow.php` runs the point-of-sale flow (sell, double submit,
  insufficient stock, failed payments, changed price, credit sale, receipt,
  void). Expected: `24 passed, 0 failed`. `tests\http\distributor_flow.php`
  runs the distributor flow (register, credit sales, frozen profit, payments
  on account, reversal, statement, roles). Expected: `15 passed, 0 failed`.
  `tests\http\finance_flow.php` runs the funds and expenses flow (accounts,
  opening balance, capital, transfer, expense with an uploaded receipt,
  reversals, supplier deposit, roles). Expected: `18 passed, 0 failed`.
  `tests\http\import_flow.php` runs the Excel import flow. Expected:
  `13 passed, 0 failed`. `tests\http\role_matrix.php` opens and posts to
  **every route with all four roles** and compares each answer with the
  permission matrix. Expected: `468 route × role checks: 468 as expected, 0 wrong`
  (run it after the flow scripts, so every kind of record exists).
* **The race tests** run several processes at the same moment against the test
  database:

  ```bat
  C:\xampp\php\php.exe tests\concurrency\purchase_race.php
  C:\xampp\php\php.exe tests\concurrency\sale_race.php
  C:\xampp\php\php.exe tests\concurrency\admin_race.php
  C:\xampp\php\php.exe tests\concurrency\login_race.php
  ```

  Expected: `Race test passed` from each. The sale race has 4 processes try to
  sell 120 units when only 50 are in stock: exactly 50 must sell. The login
  race sends 30 wrong passwords for one account at once: at most 5 may be
  checked before it locks.

### Data consistency

```bat
C:\xampp\php\php.exe bin\integrity.php
```

It checks, read-only, that every stored total agrees with its records: stock
against the ledger, orders against lines and payments, the funds ledger
against payments and expenses, reversals, and audit entries. Expected:
`CONSISTENT: every check passed.` The same checks appear under *Data
consistency* on the System check page.

---

## 5. How the code is organised

```
naturganic-pos/
├── app/
│   ├── bootstrap.php        autoloader (Composer, or a built-in fallback) + helpers
│   ├── Core/                the framework-free core
│   │   ├── App.php          boots config, error handling, session; dispatches the request
│   │   ├── Auth.php         the signed-in user for this request (Auth::user(), check(), id())
│   │   ├── Env.php          .env loader (real server env vars take priority)
│   │   ├── Config.php       config('database.host') access to /config files
│   │   ├── Database.php     PDO: prepared statements, UTC, utf8mb4, strict mode, transaction()
│   │   ├── Router.php       routes, {param:regex}, named routes, groups, middleware pipeline
│   │   ├── Route.php        one route definition
│   │   ├── Request.php      HTTP request (+ XAMPP sub-folder detection)
│   │   ├── Response.php     HTTP response + security headers
│   │   ├── Session.php      hardened session, idle timeout, flash messages
│   │   ├── Csrf.php         CSRF token create/check
│   │   ├── Validator.php    server-side validation rules
│   │   ├── View.php         plain-PHP templates
│   │   ├── Controller.php   base controller (view, json, validate, redirect)
│   │   ├── Model.php        base table gateway (fillable whitelist, no hard delete)
│   │   ├── ErrorHandler.php error pages, JSON errors, reference IDs
│   │   ├── Logger.php       daily log files with secrets masked
│   │   ├── SqlFile.php      splits .sql files (handles DELIMITER for triggers)
│   │   └── UploadValidator.php  safe file uploads (content sniffing, private storage)
│   ├── Controllers/         Dashboard, Health, Auth (login/logout), PasswordReset, Account
│   ├── Middleware/          Csrf (global), Auth ('auth'), Guest ('guest'), Permission ('permission:<code>')
│   ├── Services/            AuthService, PasswordResetService, AccountService, PasswordPolicy,
│   │                        PermissionService, DashboardService, AuditService, SettingsService,
│   │                        HealthCheck, Migration, Seeder, AdminSetup
│   ├── Models/              one class per table, added with each module (Phase 3 onward)
│   ├── Exceptions/          HttpException, ValidationException
│   ├── Helpers/functions.php  e(), url(), route(), asset(), peso(), local_datetime() ...
│   └── Views/
│       ├── layouts/         app (sidebar + top bar), auth (sign-in pages), minimal (errors)
│       ├── components/      stat_card, data_table, pagination, filters, form_field, empty_state
│       ├── partials/        toasts, confirm_modal, flash, password_errors, error_page
│       └── dashboard/ account/ auth/ health/ errors/
├── bin/
│   ├── check.php            command-line system check
│   ├── keygen.php           writes APP_KEY into .env
│   ├── migrate.php          applies migrations (--status, --seed, --fresh --yes)
│   ├── seed.php             loads seed data (--sample for development data)
│   ├── install.php          creates the first Admin (default: admin / admin)
│   ├── user.php             list | create | role | unlock | activate | deactivate | reset-link
│   └── build-schema.php     regenerates schema.sql, seed.sql and the permission seeder
├── config/                  app.php, database.php, session.php, permissions.php (the matrix), navigation.php (sidebar)
├── database/
│   ├── migrations/          0001–0009: tables, constraints, triggers (source of truth)
│   ├── seeders/             01 roles/permissions (generated), 02 settings, 03 workbook data, sample_data
│   ├── schema.sql           all migrations in one file, for phpMyAdmin (generated)
│   └── seed.sql             seeders 01–03 in one file, for phpMyAdmin (generated)
├── docs/DATABASE.md         ER diagram, table reference, installation, defaults used
├── public/                  THE ONLY WEB-REACHABLE FOLDER
│   ├── index.php            single front controller
│   ├── .htaccess            rewrites everything to index.php
│   └── assets/
│       ├── css/app.css      theme on top of Bootstrap (no inline styles: CSP)
│       ├── js/app.js        toasts, confirm dialog, loading buttons, charts (no inline scripts)
│       └── vendor/          Bootstrap 5.3.9 and Chart.js 4.6.2, served locally, MIT licences included
├── routes/web.php           every URL in the system
├── storage/                 logs/, sessions/, private_uploads/, exports/, cache/
├── tests/                   run.php, TestCase.php, TestDatabase.php, Unit/, Integration/, http/security_check.php
├── .env.example             copy to .env (never commit .env)
├── .htaccess                sends /naturganic-pos/ to /public/, blocks everything else
└── composer.json
```

### Request lifecycle

1. Apache sends every request to `public/index.php`.
2. `App::run()` loads `.env` and `/config`, registers the error handler, and
   starts the session.
3. `Router` matches the path in `routes/web.php`. An unknown path returns 404,
   and a wrong method returns 405.
4. Global middleware runs: **CSRF** blocks every POST, PUT, PATCH or DELETE
   that lacks a valid token (419). Then the route's own middleware runs:
   `auth` (signed-in users only) or `guest` (signed-out visitors only). Phase 4
   adds `permission:<code>`.
5. The controller validates input and calls a Service. Services own database
   transactions.
6. The response is sent with security headers (CSP, X-Frame-Options, nosniff,
   Referrer-Policy, and HSTS when HTTPS is forced).

### Adding a page (example)

```php
// routes/web.php: inside the 'auth' group, every module route names its permission.
// tests/Integration/RouteGuardTest fails if a route is added without one.
$r->get('/products/{id:\d+}', [ProductController::class, 'show'])
  ->name('products.show')->middleware('permission:items.view');
$r->post('/products', [ProductController::class, 'store'])
  ->name('products.store')->middleware('permission:items.manage');

// app/Controllers/ProductController.php
public function show(Request $request): Response
{
    $product = Product::findOrFail((int) $request->param('id'));   // 404 if missing
    return $this->view('products/show', ['product' => $product]);
}
```

In views, print every value through `e()`: `<?= e($product['name']) ?>`.
Use `hasPermission()` in views only to decide what to *show*. For example, show
the *Edit* button only `if (hasPermission('items.manage'))`. The route
middleware is what actually enforces the rule.

| Helper | Use |
| --- | --- |
| `isLoggedIn()` | Someone is signed in |
| `requireLogin()` | Stop unless signed in (login page, or 401 for API calls) |
| `hasRole('owner', 'admin')` | The user's role is one of these |
| `hasPermission('sales.create')` / `hasAnyPermission(...)` | The role holds the permission |
| `requirePermission('sales.void')` | Stop with 403 (audited) unless the role holds one of the codes |
| `moduleLevel('sales')` | `full`, `read` or `none` for a matrix row |
Every form includes `<?= csrf_field() ?>`.

---

## 6. Security

| Protection | Where |
| --- | --- |
| SQL injection | `Database` runs real prepared statements only (emulation off). Table and column names pass through `Database::identifier()`, which accepts only plain names. |
| XSS | `e()` escapes all output. The CSP forbids inline scripts and styles. |
| CSRF | Global `CsrfMiddleware` with a 64-character token compared via `hash_equals`. |
| Authorization | Every module route carries `permission:<code>` after `auth`, and a test fails if one is missing. The role is read from the database on every request, never from the session or the form, so forged parameters (`role=admin`) do nothing and role changes apply immediately. Refusals return 403 and are written to the audit trail. |
| Session fixation and hijacking | Strict mode, HttpOnly + SameSite=Lax cookie, Secure flag in production. A new session ID and new CSRF token at sign-in. Each sign-in is a `user_sessions` row checked on every request and bound to the session ID: a copied cookie stops working after sign-out, password change, reset or deactivation. |
| Password storage | `password_hash()` (bcrypt), upgraded automatically on sign-in when PHP's default gets stronger. Reset tokens are stored as SHA-256 only. Passwords and tokens never reach logs or the audit trail. |
| Password rules | At least 10 characters (setting), letters and numbers, not the username or email name, not a common password, at most 72 bytes. |
| Brute force | The account locks after 5 failures for 15 minutes. Unknown usernames lock the same way, so lockout doesn't reveal which accounts exist. One network address is blocked after 20 failures. The same message is shown for a wrong password and an unknown user, and the hashing time is the same for both. |
| Session expiry | Sign-out after 30 idle minutes (`security.session_idle_minutes`) and after 12 hours in any case (`SESSION_ABSOLUTE_HOURS`). |
| Forced password change | One-time and Admin-reset passwords must be replaced before any page other than *Change password* opens. |
| Back-button leaks | Every page is sent with `Cache-Control: no-store`, so pages aren't kept in the browser cache after sign-out. |
| File uploads | `UploadValidator`: the type is decided by the file's content, not its name. Executable and double extensions (`.php.png`), SVG and embedded code are refused. Files are stored outside `public/` under random names. |
| Mass assignment | `Model::create()` and `update()` only write `$fillable` columns. |
| Accidental deletion | `Model::delete()` is refused unless a model opts in. Records are archived instead. |
| Information leaks | `APP_DEBUG=false` shows only an error reference. Details go to `storage/logs`, with passwords and tokens masked. `/health` reveals only ok/fail in production. |
| Private files | `.env`, `app/`, `config/`, `storage/` and `vendor/` sit outside `public/`. The root `.htaccess` also blocks them on XAMPP. Uploads go to `storage/private_uploads/`. |
| Open redirects | `Response::redirect()` refuses absolute URLs to other hosts. |
| Header injection | `Response::header()` rejects CR/LF. |
| Bad data | MySQL strict mode refuses out-of-range or over-long values instead of silently changing them. |
| Tampering with records | Database triggers refuse deletes of business records and edits of ledgers, audit logs and saved document amounts, even from phpMyAdmin. Stock can change only through the movement ledger and can never go negative. |
| Wrong arithmetic | CHECK constraints refuse any line or document whose totals don't add up. |

---

## 7. Troubleshooting

| Symptom | Cause and fix |
| --- | --- |
| `/health` shows **Connection: FAIL – Connection refused** | MySQL is not running. Start it in XAMPP or Laragon. |
| **Access denied for user** | `DB_USERNAME`/`DB_PASSWORD` in `.env` don't match MySQL. XAMPP's default is `root` with an empty password. |
| **Unknown database 'naturganic_pos'** | Create it (step 2.4). |
| Every page except the home page returns 404 from Apache, not the app's 404 page | `mod_rewrite` is off or `AllowOverride None`. In `httpd.conf`, enable `LoadModule rewrite_module` and set `AllowOverride All` for `htdocs`. |
| Blank page or **500** with no details | Set `APP_DEBUG=true` in `.env` while developing, and check `storage/logs/app-YYYY-MM-DD.log`. |
| **Too many failed attempts** on sign-in | Wait 15 minutes, or run `php bin/user.php unlock <username>`. |
| Forgot password | No email server is set up yet (Q17). An Admin runs `php bin/user.php reset-link <username>` and gives the link to the user privately. It works once and is valid for 24 hours. |
| Signed out unexpectedly | 30 idle minutes, 12 hours since sign-in, a password change on another device, or an Admin deactivated the account. The sign-in page says which. |
| Linux: log entries appear in Apache's error log instead of `storage/logs` | A log file was created by a command-line run as another user. Run `chown -R www-data:www-data storage` (use the web server's user). |
| **storage/... writable: FAIL** | On Linux, run `chown -R www-data:www-data storage`. On Windows, make sure the folder isn't read-only. |
| **Excel extensions: WARN** | Enable `extension=gd` and `extension=zip` in php.ini (step 2.3) and restart Apache. |
| **Write test: WARN – CREATE TEMPORARY TABLES** | The database user lacks that privilege. Grant it, or use `root` locally. |
| `composer install` says the PHP version is too low | Composer is using a different `php.exe`. Re-run Composer-Setup and select `C:\xampp\php\php.exe`. |
| Links point to the wrong folder | `APP_URL` in `.env` doesn't match the address in the browser. |
| **Schema: Tables created – FAIL** | Run `php bin/migrate.php --seed`, or import `schema.sql` then `seed.sql` in phpMyAdmin. |
| **Integrity triggers: FAIL** (fewer than 36) | The DB user lacks the `TRIGGER` privilege, or phpMyAdmin stopped part-way. Use `root` locally, then `php bin/migrate.php --fresh --yes` (development only). |
| phpMyAdmin import: **#1419 ... SUPER privilege** | Binary logging is on (some hosts). Import as `root`, or set `log_bin_trust_function_creators = 1`. |
| `install.php`: *An active Admin already exists* | Expected after the first run. Further users are created inside the app under *Administration → Users*. |
| An error such as *Stock can only change through an inventory movement* | Working as designed: a rule protected by the database. Use the matching screen (stock adjustment, void, reversal) instead of editing tables. |

---

## 8. Completion notes

### Phase 1: Foundation

**Completed**

- Folder structure, Composer configuration, and the environment file.
- PDO `Database` class: UTC, utf8mb4, strict mode, transactions, safe identifiers.
- Router with parameters, constraints, named routes, groups and middleware.
- Base `Controller` and `Model`, plus Request, Response, Session, CSRF, Validator and View.
- Error handling with friendly pages, JSON errors and logged reference IDs.
- Database connection test (`/health`, `bin/check.php`) and 46 automated tests.

**Verified** on PHP 8.3 + MariaDB 10.11 + Apache 2.4 (mod_php, `.htaccess`, project served from a sub-folder as on XAMPP):

| Test | Expected | Result |
| --- | --- | --- |
| `php tests/run.php` | 46 passed | 46 passed |
| `php bin/check.php` | READY | READY (only warning: Composer not yet installed) |
| `GET /naturganic-pos/` | 302 to `/public/` | 302 |
| `GET /naturganic-pos/.env` | not served | 403 |
| `GET /naturganic-pos/config/database.php` | not served | 302 to `/public/` |
| `GET /public/health` | 200, 0 failed checks | 200, 0 failed |
| `GET /public/does-not-exist` | 404 page | 404 |
| `POST /public/` | 405 with Allow header | 405, `Allow: GET, HEAD` |
| Production + bad DB password, `/health` | `{"status":"fail"}`, no details | `{"status":"fail"}` 503 |
| Production + forced error | reference only; password not in log | reference only; 0 occurrences |

**Known limitations**

- `composer install` could not be run in the build environment (no package
  registry access), so PhpSpreadsheet is installed on your machine at step 2.5.
  The app runs without it until Phase 11.
- `/` is a temporary status page. From Phase 3 it redirects to the login page.
- Bootstrap 5 and Chart.js are added in Phase 5, served locally (no CDN) so the
  strict Content-Security-Policy stays in place.

### Phase 2: Database design and initialization

The Q1–Q6 questions were not yet answered, so the **Phase 0 defaults** are
applied. They are listed in [docs/DATABASE.md §7](docs/DATABASE.md). Every
default sits in a setting or a seed row, so changing an answer later needs no
table restructuring.

**Completed**

- 28 tables, 47 foreign keys, 51 CHECK constraints and 30 triggers
  (`database/migrations/0001`–`0008`; Phase 10 adds 3 more triggers in `0009`).
- A migration runner with tracking (`bin/migrate.php`), plus `schema.sql` and
  `seed.sql` for phpMyAdmin.
- The permission matrix as code (`config/permissions.php`), seeded as 4 roles,
  22 permissions and 60 grants (59 since Phase 4; see below).
- Workbook master data: the 13 products (as unpriced *drafts*) and the 4
  distributors. Nothing invented: no prices, units, suppliers, stock or funds
  were created.
- First-Admin setup (`bin/install.php`): defaults to `admin` / `admin` (shown
  on screen), can be overridden, and is audited. Change the password from
  *My account → Change password* after signing in.
- Sample data, clearly labelled *SAMPLE* and refused in production.
- `/health` and `bin/check.php` now also report schema, trigger, seed and Admin
  status.
- The ER diagram, table descriptions and import instructions in
  `docs/DATABASE.md`.

**Verified** on MariaDB 10.11:

| Test | Expected | Result |
| --- | --- | --- |
| `php tests/run.php` | all pass | 79 passed (27 new schema tests, 6 SQL-splitter tests) |
| Every `*_id` / `*_by` column has a foreign key | 0 missing | 0 missing |
| Orphan rows, duplicates, negative prices, wrong line totals, unpaid walk-in sale, void without reason | refused | refused, each by its named constraint |
| Stock edited directly / product created with stock / sale beyond stock | refused | refused, stock unchanged |
| Edit or delete ledger rows, audit rows, sale lines, completed sales, users | refused | refused |
| Deactivate the last active Admin | refused | refused; allowed once a second Admin exists |
| 2 processes × 100 concurrent sales of 1 unit, 50 in stock | exactly 50 sold, stock never < 0 | 26 + 24 = 50 sold, 150 refused, final stock 0 |
| Permission grants vs brief matrix | identical | identical (Warehouse 6, Finance 12, Owner 20, Admin 22) |
| Sample data figures | stock 45/18, SO-SAMPLE-0001 profit 583.33, petty cash 13,240.00 | exact |
| `schema.sql` + `seed.sql` into an empty database (phpMyAdmin path) | same as migrations | 28 tables, 30 triggers, 13 products, 60 grants |
| `install.php` run twice | second run refused | refused |

**Known limitations**

- CHECK constraints need MariaDB 10.4+ or MySQL 8.0.16+. On MySQL 5.7 they are
  accepted but not enforced. The triggers, foreign keys and app validation
  still apply.
- The COMPANY FUNDS history (the ₱377,278.58 opening balance, distributor
  payments and supplier deposits) is not imported yet. It needs Q7 (opening
  date and account), Q4 (supplier names) and Q8 (three undated deposits).
- MySQL commits table changes immediately, so a migration that fails half-way
  is not rolled back automatically. Back up before migrating a live database
  (Phase 15 adds the backup script).

**Next phase:** Phase 3 (below).

### Phase 3: Login, authentication and security

**Completed**

- Sign-in with username or email (`/login`) and secure sign-out (POST `/logout`
  with a CSRF token).
- `AuthService`: password verification, lockout (per account, per unknown
  username, per network), login-attempt history, automatic hash upgrades.
- Sessions: regenerated at sign-in and on password change, tracked in
  `user_sessions`, checked on every request, with idle and absolute timeouts,
  ending on deactivation.
- `auth` and `guest` middleware, plus `isLoggedIn()`, `currentUser()` and
  `requireLogin()`. Every page except `/login`, `/forgot-password`,
  `/reset-password/…` and `/health` requires sign-in.
- *My account* (`/account`): profile, devices signed in (with *sign out all
  other sessions*), and recent sign-in activity, failures included.
- Change password (`/account/password`), enforced for one-time passwords.
- Password reset: Admin-issued one-time links (`bin/user.php reset-link`). The
  *Forgot password* page records the request without revealing whether the
  account exists.
- Account activation, deactivation and unlocking (`AccountService`,
  `bin/user.php`). The last active Admin cannot be deactivated.
- `AuditService` (append-only): lockouts, password changes and resets,
  sessions revoked, activation and deactivation.
- `UploadValidator` for secure uploads (used from Phase 10).

**Verified**

| Test | Result |
| --- | --- |
| `php tests/run.php` | 112 passed (33 new: 23 authentication, 5 upload, 2 password-rule, 2 router, 1 redirect) |
| `php tests/http/security_check.php` through Apache | 50 passed, 0 failed |
| Protected pages without sign-in (`/`, `/account`, `/account/password`) | redirected to `/login?next=…` |
| Login or logout without a CSRF token | 419 |
| Session ID before vs after sign-in; old ID reused afterwards | changed; old ID grants nothing |
| Copied session cookie after sign-out, password reset or deactivation | rejected |
| `?next=//evil.example` | stays on the site |
| SQL injection and `<script>` in the login form | treated as a wrong password; shown escaped |
| 5 wrong passwords, then the right one | locked; correct password refused until unlock or 15 minutes |
| 20 failures from one address across many usernames | that address blocked; others unaffected |
| One-time password at first sign-in | every page redirects to *Change password* until it is changed |
| Reset link | works once (then 410); expires; a newer link cancels an older one; signs out every session; unlocks |
| `.env`, `config/`, `storage/`, `app/`, `database/schema.sql` over HTTP | not served |
| Tests deliberately broken (lockout limit, session regeneration) | the suite fails, as it should |

**Bugs found and fixed while testing**

- Apache turned the 419 *Page expired* status into a 500, because mod_php
  doesn't know code 419. Responses now send an explicit status line.
- A route placeholder whose pattern contained braces (`{token:[0-9a-f]{64}}`)
  never matched, and dots in literal paths were treated as regex. The route
  parser was rewritten and both cases are now tested.

**Known limitations**

- Reset links are not emailed yet (Q17 default). When an SMTP account is
  available, emailing them is a small addition to `PasswordResetService`.
- Managing *other* users' accounts in the browser (create, edit, change role,
  reset, deactivate) is Phase 12. Until then, use `bin/user.php`.
- Pages are reachable by every signed-in role; Phase 4 adds the per-role
  permission checks.

**Next phase:** Phase 4 (below).

### Phase 4: Role-based access control

**Completed**

- `hasRole()`, `hasPermission()`, `hasAnyPermission()`, `requirePermission()`
  and `moduleLevel()`, alongside `isLoggedIn()` and `requireLogin()` from Phase 3.
- `permission:<code>` route middleware (several codes = any of them), running
  after `auth`.
- `PermissionService`: permissions come from `role_permissions` for the role
  read from the database on each request, cached for that request only.
- The eight matrix rows defined as modules in `config/permissions.php`
  (Read-Only = read codes; Full/Yes = read + manage codes).
- A route policy: each route is public, guest-only, any signed-in user (own
  account pages), or a module route with a permission. A test enforces it, so a
  page added later can't forget its check.
- Refusals: a friendly 403 page (or JSON for API calls), with an
  `access.denied` audit entry recording who, which page and which permission.
- *My account → Your access* shows each user what their role can do.
- `bin/user.php create` and `role` let you create users and test roles before
  the Phase 12 screens. A role change ends the user's sessions and is audited.

**One default changed (please confirm):** Finance is *Read-Only* on Financial &
Audit Reports. To make "Read-Only" differ from "Full Access" there, **exporting
to Excel is now the Full-Access part**. Finance can view and print reports but
not export them; Owner and Admin can. To let Finance export, add
`'reports.export'` to Finance in `config/permissions.php`, then run
`php bin/build-schema.php` and `php bin/seed.php`. Grants are now 59 (Finance 11).

**Verified**

| Test | Result |
| --- | --- |
| `php tests/run.php` | 129 passed (14 RBAC, 3 route-guard) |
| Database grants vs the brief's matrix (4 roles × 8 modules) | identical, 0 mismatches |
| Every role through the real middleware against every module permission (4 roles × 20 codes × GET/POST) | 160 checks, all as the matrix says |
| Voiding a sale | Owner and Admin allowed; Finance and Warehouse 403 |
| Signed-out visitor on a module route | sent to sign-in (401) before any permission check |
| Forged parameters (`role=admin`, `role_id=4`, `permission=users.manage`) | still 403 |
| Session edited to claim another user's id | session rejected |
| Role changed in the database mid-session | applies on the very next request |
| Warehouse grants | only inventory.view, items, purchases and import; no money, profit, report or user permission |
| `tests/http/security_check.php` through Apache | 54 passed (4 new role checks) |
| Tests deliberately broken (check disabled, extra Finance grant, route without permission) | each caught by the suite |

**Known limitations**

- No module pages exist yet. The matrix is enforced by the middleware that
  every module route must use, and is tested through temporary routes that
  exist only inside the tests. Each module phase (6–12) adds its routes, which
  the route-guard test then checks automatically.
- Field-level rules, such as Warehouse never seeing selling margins (Q15), are
  applied in each module's views and queries as they are built, using
  `hasPermission()`.
- Editing the permission matrix from the browser ("Manage permissions",
  Phase 12) will write to the same `role_permissions` table.

**Next phase:** Phase 5 (below).

### Phase 5: Dashboard and user interface

**Completed**

- **Bootstrap 5.3.9 interface**, served from `public/assets/vendor` (no CDN),
  with a Naturganic green theme. It keeps the strict Content-Security-Policy:
  there are no inline scripts or styles anywhere.
- **Layout**: a top bar with a user menu (*My account*, *Sign-in activity*,
  *Change password*, *Sign out*), and a sidebar that is fixed on large screens
  and slides in from the ☰ button on tablets and phones.
- **Permission-filtered navigation** (`config/navigation.php`): a menu item
  shows only when its page exists *and* the role may open it. Modules appear
  by themselves as later phases add them, so there are never dead links.
- **Role-specific dashboard** (`DashboardService`). A role gets only the
  figures it may see, and the rest are never queried:
  - inventory (all roles with `inventory.view`): products, units in stock, low
    and out-of-stock counts and list;
  - sales (`sales.view`): today, this month, unpaid balances, recent orders, and
    a 30-day sales chart (Chart.js);
  - recent stock-in (`purchases.view`), with peso amounts only for roles that
    see finances;
  - funds (`finance.view`): available funds per account and this month's
    expenses;
  - financial summary (`reports.view`): sales − frozen cost = gross profit −
    expenses = net profit (the workbook's formula);
  - distributor balances (`distributors.view`), with a profit column only with
    `distributor_profit.view`;
  - *Needs attention*: unpriced products, out-of-stock items, unpaid orders,
    missing opening balance, locked accounts, reset requests and missing
    business address, each shown only to roles that can act on it.
- **Reusable components**: stat card, data table (responsive; on phones each
  row becomes a labelled block), pagination, search and filter bar (GET, so
  results can be bookmarked), form field with accessible errors, empty state,
  toast notifications, one shared confirmation dialog (`data-confirm` on any
  form), and loading spinners with double-submit protection on every form.
- **Sign-in activity page** (`/account/activity`) with search, a result filter,
  a date range and pagination: the first real use of the filter and table
  components.
- Restyled sign-in, password, account, health and error pages.

**Verified**

| Test | Result |
| --- | --- |
| `php tests/run.php` | 147 passed (13 dashboard, 5 component) |
| Widgets per role | Warehouse: inventory + stock-in only. Finance, Owner, Admin: all six. |
| Warehouse dashboard page | no peso figure anywhere; purchase amounts not even queried |
| "Today" around midnight | 00:30 Manila (16:30 UTC the day before) counts as today; 23:59 Manila does not |
| Voided sales | excluded from today, month, chart and profit |
| Profit summary | 1,700.00 sales − 1,066.67 cost = 633.33 gross − 250.00 expenses = 383.33 net |
| Distributor balance | includes on-account deposits (workbook style): 3,000 − 1,000 − 500 = 1,500 |
| Funds | the workbook's COMPANY FUNDS figures give −₱443,266.42, matching the sheet |
| Navigation | modules not built yet are hidden; Warehouse never sees POS, Expenses or Users |
| `tests/http/security_check.php` through Apache | 65 passed (11 new interface checks) |
| Screens checked in headless Chrome | desktop 1366 px (Admin, Warehouse), tablet 820 px (Finance), phone 390 px (Owner, menu open), sign-in, account and activity pages |

**Bugs found and fixed while testing**

- The recent-purchases query used `lines` as a column alias, which is a
  reserved word in MariaDB, so the dashboard returned a 500. It was caught by
  the screenshot run and renamed.
- The chart's smoothed line could dip below ₱0 between points. It now uses
  monotone interpolation.

**Known limitations**

- Most dashboard figures stay at zero until the business modules record real
  sales, purchases and expenses (Phases 7–10) and products are priced (Q5).
- The *Open* links on dashboard cards and tasks appear automatically once the
  target pages exist.

**Upgrading from Phase 4:** replace the folder, keeping your `.env`. No database
change is needed.

**Next phase:** Phase 6, product and inventory management (products,
categories, SKU and barcode, stock movements, adjustments, low-stock alerts,
valuation).

### Phase 6: Product and inventory management

**Completed**

- **Products** (`/products`). Register, edit, view, and change status: draft,
  active or inactive. Fields:
  - name, SKU, barcode, category, usual supplier, unit, cost price, selling
    price, minimum stock level, description;
  - SKU, barcode and name are unique (name not case-sensitive), and SKU and
    barcode are stored in capitals;
  - a blank SKU gets the next code (`NGC-0014`, …; the prefix is the setting
    `inventory.sku_prefix`), and a blank SKU on edit keeps the current one;
  - **draft** products (like the 13 from the workbook, which have no prices)
    can't be sold; **active** needs a unit, cost and selling price;
    **inactive** products are hidden from lists, can't be sold or adjusted,
    and are never deleted (the database refuses deletes).
- **Stock is never edited by hand.** The product form ignores any stock or
  average-cost field. Stock changes only through the append-only movement
  ledger (stock-in in Phase 7, sales in Phase 8, and adjustments). Database
  triggers keep `stock_qty` in step and refuse negative stock.
- **Stock adjustments** (`/inventory/adjust`, **Owner and Admin only**):
  - types: opening stock (once per product, before any other movement), add
    stock, and remove stock;
  - a reason is always required, and an optional unit cost (blank uses the
    current average);
  - removing more than is in stock is refused;
  - incoming stock updates the **moving weighted-average cost** (Q6 default),
    e.g. 10 at ₱100 + 30 at ₱120 → ₱115;
  - every adjustment is in the movement history and the audit trail, and
    mistakes are fixed with an opposite adjustment, never by editing.
- **Inventory summary** (`/inventory`). Units in stock, low and out-of-stock
  counts, and filters by name, SKU or barcode, category, stock state and
  status. Out-of-stock items are listed first, then low stock. A **printable
  report** shows up to 100 rows, with a print layout and a header saying who
  printed it and when.
- **Stock movements** (`/inventory/movements`): the full ledger, filterable by
  product, type, text and date range (Manila dates).
- **Product detail page**: price, average cost, stock, the last 10 movements,
  and a readable **change history** from the audit log, e.g.
  "Selling price: 150.00 → 175.50".
- **Categories** (`/categories`) and **Suppliers** (`/suppliers`): add, edit,
  activate and deactivate (never delete). Suppliers have contact details,
  with phone and email checks, and list their products. Inactive categories
  and suppliers aren't offered for new products, but existing products keep
  them.
- **Who sees what:**

  | | Warehouse | Finance | Owner | Admin |
  | --- | --- | --- | --- | --- |
  | View products, inventory, movements, suppliers | ✓ | ✓ | ✓ | ✓ |
  | Register and edit products, categories, suppliers | ✓ | — | ✓ | ✓ |
  | Adjust stock and opening stock | — | — | ✓ | ✓ |
  | Cost and selling price on items | ✓ (Q15) | ✓ | ✓ | ✓ |
  | Profit margin and markup | — | ✓ | ✓ | ✓ |
  | Peso stock valuation | — | ✓ | ✓ | ✓ |

  These rules are enforced on the server: routes check permissions (403), and
  views leave out hidden columns entirely, so nothing is just greyed out.
- Business-rule refusals (for example *"Only 3 in stock; cannot remove 4"*)
  send you back to the form with your input kept and the message shown. A
  "back" redirect only follows a Referer from this same site.

**Verified**

| Test | Result |
| --- | --- |
| `php tests/run.php` | 164 passed (16 new catalogue and inventory tests, 1 new route-matrix test) |
| Average cost | 10 × ₱100 + 30 × ₱120 = ₱115.0000; removing stock leaves it unchanged |
| Opening stock | recorded once; a second attempt is refused |
| Negative stock, missing reason, negative qty, faking a "sale" type | all refused, stock unchanged |
| Movements | cannot be updated or deleted (database triggers) |
| Summary totals | 4 × 100 + 10 × 50 = ₱900 at cost, 4 × 150 + 10 × 200 = ₱2,600 retail |
| Audit diff | only changed fields logged, with before and after |
| Route matrix | 10 routes × 4 roles match the brief (e.g. Finance 403 on create, Warehouse 403 on adjust) |
| Mutation checks | loosening the adjust permission, or showing valuation to everyone, makes the tests fail |
| `tests/http/security_check.php` through Apache | 78 passed (13 new: every page by role, 403s on POST, valuation hidden from Warehouse, form errors, refused over-removal, escaped search) |
| Screens checked in headless Chrome | products, product detail and form, inventory (Owner and Warehouse), adjust form, categories, print view, phone 390 px |

**Bugs found and fixed while testing**

- Editing a product with the SKU left blank gave it a new SKU. A blank SKU now
  keeps the current one, and a test covers it.
- Two sidebar items lit up on `/inventory/movements`. Now only the most
  specific match is highlighted.
- Old form input was ignored when a field already had a value, so a failed
  edit showed the saved value instead of what you typed. Typed input now wins.
- On phones, peso totals wrapped mid-number and multi-part table cells spread
  apart. Both fixed.

**Waiting on your answers**

- **Q5**: units, cost and selling prices, and opening stock for the 13
  workbook products. They stay **draft** until these are entered (through the
  product form, or the Excel import in Phase 12). Opening stock is entered by
  an Owner or Admin under *Adjust stock → Opening stock*.
- **Q4**: supplier names. None were invented; add them under *Suppliers*.

**Upgrading from Phase 5:** replace the folder, keeping your `.env`. No database
change is needed (the Phase 2 schema already had these tables).

**Next phase:** Phase 7, stock-in and purchase entry (suppliers, purchase
lines, received quantities feeding the average cost, purchase history).

### Phase 7: Stock-in and purchase management

**Completed**

- **Record stock-in** (`/purchases/create`; Warehouse, Owner, Admin). Each
  purchase has:
  - supplier, purchase date (not in the future), supplier invoice no., remarks;
  - one line per product: quantity, unit cost and an optional line discount;
  - an optional discount on the whole purchase.

  Rows can be added and removed, and line totals and the purchase total update
  as you type. The form also works without JavaScript. **The server
  recalculates every amount**, in whole centavos, so typed totals are never
  trusted.
- **What saving does, in one database transaction:**
  1. validates the purchase and each product (draft or active; inactive
     products are refused);
  2. locks the supplier and the products;
  3. saves the purchase and its lines, and gives it the next reference number,
     `PO-YYYYMMDD-0001`;
  4. adds the stock through the ledger (one *Stock-in* movement per line);
  5. updates the moving average cost;
  6. writes the audit entry with the user who recorded it.

  If any step fails, everything is rolled back: no purchase, no lines, no
  stock and no audit entry. A test injects a failure at the last step to prove
  it.
- **Cost that goes into the average**: the line amount after its own discount,
  less its share of the whole-purchase discount, divided by the quantity. The
  same rule the sample data uses: (30 × ₱60 − ₱100) ÷ 30 = ₱56.6667.
- **Duplicate protection:**
  - each form carries a one-time key, so pressing *Save* twice, or a page
    resent by the browser, opens the purchase already saved and adds the stock
    only once;
  - the same supplier invoice number can't be entered twice (unless the first
    purchase was reversed);
  - the save button is also disabled after the first click.
- **Purchase history** (`/purchases`), filterable by reference, invoice,
  supplier, status, payment status and date range. Finance roles also see
  totals and the amount still owed to suppliers.
- **Printable stock-in record** (`/purchases/{id}` → *Print*): supplier,
  lines, totals, who recorded it and when, and *Received by* / *Checked by*
  signature lines. A reversed record prints as **REVERSED: NOT VALID**.
- **Reversal instead of editing.** Saved purchases can't be edited or deleted
  (database triggers). *Reverse this purchase* needs a reason, and:
  - takes the received stock back out and restores the average cost;
  - is refused if some of that stock has already been sold or removed (use a
    stock adjustment then);
  - is refused while supplier payments are posted (Finance reverses those
    first).
- **Paying suppliers** (`finance.manage`: Finance, Owner, Admin): on the
  purchase page, record full or partial payments from a financial account by
  cash, GCash, bank transfer or cheque.
  - A reference no. is required for anything but cash.
  - You can't pay more than is owed, or date a payment before the purchase or
    in the future.
  - Each payment posts an outgoing entry in the funds ledger and updates
    *Unpaid → Partly paid → Paid*.
  - Payments are reversed, never deleted; a reversal puts the money back in
    the account.
- **Supplier page**: purchase history, a *Record stock-in* shortcut, and for
  finance roles the totals purchased, paid and owed.
- **Who sees what:**

  | | Warehouse | Finance | Owner | Admin |
  | --- | --- | --- | --- | --- |
  | Purchase list and records | ✓ | ✓ | ✓ | ✓ |
  | Record and reverse stock-in | ✓ | — | ✓ | ✓ |
  | Unit costs and totals on purchases | ✓ (Q16) | ✓ | ✓ | ✓ |
  | Payment status, payments, balance owed | — | ✓ | ✓ | ✓ |
  | Record and reverse supplier payments | — | ✓ | ✓ | ✓ |

- **Database transactions now use savepoints when nested**, so a failing unit
  of work inside a larger one undoes exactly its own changes.
- A new test (`CspTest`) fails if any view uses an inline style, an inline
  script or an `on…=` handler, all of which the security policy blocks. Three
  inline `style` attributes from Phase 6 were found and replaced with CSS
  classes.

**Verified**

| Test | Result |
| --- | --- |
| `php tests/run.php` | 181 passed (16 new purchase tests, 1 CSP test, 6 new route-matrix rows) |
| Stock increases | 50 and 30 received → stock 50 and 30; a second purchase of 10 at ₱130 → 60, average (50 × 100 + 10 × 130) ÷ 60 = ₱105 |
| Rollback | a failure injected after every row is written leaves no purchase, line, movement or audit row, and stock and average cost unchanged |
| Double submit | same form twice → one purchase, stock added once |
| Whole-purchase discount | ₱4,000 − ₱400 → unit costs ₱90 and ₱270 (10% off each) |
| Reversal | stock and average restored (₱115 → ₱100); refused when stock was already removed or payments exist |
| Payments | ₱400 → partly paid; ₱600.01 more refused; ₱600 → paid; reversal returns the account to ₱0.00 |
| Mutation checks | removing duplicate protection, the rollback, or the discount sharing each makes a test fail |
| `tests/http/security_check.php` | 87 passed (9 new stock-in checks: pages by role, 403 on POST, money hidden from Warehouse, empty form refused) |
| `tests/http/purchase_flow.php` on a `_qa` copy | 23 passed: record, double submit, duplicate invoice, who sees what, pay, overpay refused, reversal order, reverse |
| `tests/concurrency/purchase_race.php` | 3 processes × 60 attempts: 121 saved, 121 unique PO numbers, shared key saved once, stock = ledger = 121 |
| Screens checked in headless Chrome | entry form with lines filled by script (live totals ₱2,432 − ₱32 = ₱2,400), record as Warehouse and as Finance, list, supplier page, dashboard, phone 390 px |

**Bugs found and fixed while testing**

- The Phase 6 phone-layout fix wrapped table cells in an extra `<div>`. That
  broke four checks in `security_check.php` (the account page's access table),
  because their pattern expected the badge directly inside the cell. The app
  itself was fine. I didn't rerun that script after the late fix, so **the
  Phase 6 package shipped with those four checks failing**. The pattern is
  fixed here.
- Inline `style` attributes on three forms were silently ignored by browsers
  because of the security policy. Replaced with CSS classes, and `CspTest`
  now guards against it.
- Warehouse users were offered *Reverse purchase* on paid purchases, which
  would only be refused. They now see a note that Finance must reverse the
  payments first, without any amounts.

**Defaults to confirm**

- **Q16**: Warehouse Staff see unit costs and totals on purchases, because
  they enter them from the supplier invoice. This follows Q15, where they
  already see cost prices on items. They don't see payments, payment status
  or balances owed. The dashboard's *Recent stock-in* card still hides
  amounts from them. Say if Warehouse should not see purchase costs at all;
  Finance would then enter the costs.
- **Supplier deposits not tied to one purchase** (the workbook's *BALANCE TO
  SUPPLIER* deposits) come with Funds management in Phase 10. Here, payments
  are recorded against a purchase.

**Upgrading from Phase 6:** replace the folder, keeping your `.env`. No database
change is needed.

**Next phase:** Phase 8, point of sale and sales orders (cart, distributor or
walk-in, discounts, payments, receipts, stock deducted through the ledger,
voids).

### Phase 8: Point of sale and sales order management

**Completed**

- **POS screen** (`/pos`; Finance, Owner, Admin):
  - product search by name, SKU or barcode; Enter adds an exact SKU or barcode
    match, so a barcode scanner works out of the box;
  - product tiles with price and the stock left (minus what is already in the
    cart);
  - cart with − / + quantity, a quantity field (capped at stock), line
    discounts, item removal and *Clear cart*;
  - automatic subtotal, order discount and total;
  - walk-in or distributor customer;
  - payment by cash, GCash, bank transfer or cheque, with *Cash received* →
    **change**, a reference number for non-cash methods, and the account the
    money goes into (chosen automatically by method);
  - *Complete sale* stays disabled while something is wrong (short cash,
    missing reference, a bad discount);
  - a stacked layout on phones.
- **What *Complete sale* does, in one database transaction:**
  1. validates the cart: items, quantities, discounts (with the
     `sales.max_line_discount_pct` cap);
  2. validates prices: each line carries the price the cashier saw, and if it
     changed since the screen loaded, the sale is refused with the new price;
  3. checks stock, first as a friendly check and then again **under row locks**
     (`SELECT … FOR UPDATE`, in id order);
  4. validates payment details: walk-ins pay in full, distributors may pay
     part or nothing when credit is allowed (`sales.allow_credit` and the
     distributor's own setting), cash received ≥ amount, references for
     non-cash, methods allowed by `sales.payment_methods`;
  5. creates the order with a **unique number** `SO-YYYYMMDD-0001` (prefix
     from `sales.order_prefix`);
  6. creates the lines with the **price and average cost frozen**, so profit
     stays as it was on the day;
  7. records the payment and its incoming funds entry;
  8. deducts stock through the ledger (one *Sale* movement per line);
  9. writes the audit entry.

  If any step fails, nothing is saved and the POS comes back with the cart
  restored and the reason listed.
- **Duplicate protection**: each cart carries a one-time key. Sending the same
  sale twice opens the sale already saved; stock and payment are recorded
  once.
- **Sales history** (`/sales`): filter by order no., customer, distributor,
  payment status, status and Manila date range, with totals for sales,
  collected, still to collect and gross profit (profit only for roles that may
  see it).
- **Sale detail**: items, totals, payments (method, account, cash received and
  change, reference, who recorded it), a confirmation banner after checkout
  showing the change due, and *Print receipt* / *New sale* buttons.
- **Printable receipt** (`/sales/{id}/receipt`): a standalone page sized for
  58 or 80 mm thermal paper (`receipt.paper_width_mm`), also fine on A4. It
  shows the business details from Settings, items, discounts, total,
  payments, cash and change, any balance due, and the footer. It is headed
  *ACKNOWLEDGEMENT RECEIPT: This is not an official receipt* (Q12 default,
  `receipt.type`). Voided sales print **\*\*\* VOIDED \*\*\***.
- **Collecting a balance later** (`sales.create`): record full or partial
  payments on a distributor sale; *Unpaid → Partly paid → Paid*.
- **Voiding (Owner and Admin only, Q11)**: completed sales can't be edited or
  deleted (database triggers). *Void this sale* needs a reason, and then:
  - returns every item to stock at the frozen cost (restoring the average);
  - reverses every payment in the funds ledger;
  - keeps the sale, marked voided, with who, when and why;
  - writes the audit entry.

  A single wrong payment on a distributor sale can also be reversed. A walk-in
  sale must stay fully paid, so it is voided instead.
- **Who sees what:**

  | | Warehouse | Finance | Owner | Admin |
  | --- | --- | --- | --- | --- |
  | POS, sales history, receipts | — | ✓ | ✓ | ✓ |
  | Collect payments | — | ✓ | ✓ | ✓ |
  | Cost and profit on sales | — | ✓ | ✓ | ✓ |
  | Void sales, reverse sale payments | — | — | ✓ | ✓ |

- The layout can now load a page-specific script (`pos.js` on the POS only),
  and the POS catalogue is passed as a JSON data block, keeping the strict
  Content-Security-Policy.

**Verified**

| Test | Result |
| --- | --- |
| `php tests/run.php` | 194 passed (13 new sale tests, 8 new route-matrix rows) |
| Whole sale | 3 × ₱150 + (₱95 − ₱5) = ₱540; ₱1,000 received → ₱460 change; stock 20 → 17 and 10 → 8; cost ₱300, profit ₱150 frozen on the line |
| Failed payments | short cash, GCash without reference, unknown method, inactive account, walk-in part-payment, paying more than due, method switched off: all refused, nothing saved |
| Insufficient stock | "Only 3 … in stock"; the database also refuses a movement that would go negative |
| Duplicate request | same cart twice → one sale, one payment, stock deducted once |
| Rollback | a failure injected after every row is written leaves no order, line, payment, funds entry, movement or audit row; stock and average cost unchanged |
| Void | stock returned at the frozen cost, both payments reversed, till back to ₱0.00, only once |
| Mutation checks | removing duplicate protection, the walk-in full-payment rule, the short-cash check, the price check or the void's payment reversal each makes a test fail |
| `tests/concurrency/sale_race.php` | 4 processes × 30 sales of 1 unit, 50 in stock: exactly 50 sold, 70 refused cleanly, stock 0 = ledger, 50 unique order numbers |
| Without the row lock | 64 of 120 attempts crashed with database deadlocks (the trigger still stopped overselling); with the lock, all extra attempts get a clean "not enough stock" answer |
| `tests/http/security_check.php` | 97 passed (10 new: sales pages by role, Warehouse 403, Finance can't void, empty cart refused, receipt CSP-safe) |
| `tests/http/sale_flow.php` on a `_qa` copy | 24 passed: sell, change, double submit, insufficient stock with cart restored, 3 failed payments, changed price, credit sale + later payment, receipt, void with stock and payment reversal |
| Screens checked in headless Chrome | POS with a cart built by script (₱240 total, ₱760 change), sale detail as Owner, voided receipt, sales history, phone 390 px |

**Bugs found and fixed while testing**

- On phones the cart's line totals were cut off. Cart lines now stack on
  small screens.
- Product tiles said "7 bottle". They now say "7 in stock".
- Purchase numbers ignored the `sales.purchase_prefix` setting (Phase 7). Now
  fixed, like `sales.order_prefix` for sales.

**Defaults to confirm**

- **Q11**: only Owner and Admin may void sales. Finance has full access to
  selling, but not to voiding.
- **Q12**: receipts are *acknowledgement receipts*, not BIR official
  receipts, until you say the business is registered to issue sales invoices
  (`receipt.type`, `receipt.vat_registered`). VAT is not computed.
- **Order discount and profit**: line profit is frozen per line, and the
  order discount is subtracted from the sale's gross profit (shown on the
  sale and in history totals).
- **Distributor payments on account** (not tied to one sale) and distributor
  balances and profit come in Phase 9.

**Upgrading from Phase 7:** replace the folder, keeping your `.env`. No database
change is needed.

**Next phase:** Phase 9, distributor management and profit visibility
(distributor records, balances, payments on account, profit per distributor).

### Phase 9: Distributor management and profit visibility

**Completed**

- **Distributor registration and information** (`/distributors`; register,
  edit, deactivate: Owner and Admin). Each distributor has:
  - name (unique), type (distributor, or *direct* for the company channel
    such as NATURGANIC), contact person, phone, email, address, notes;
  - *may buy on credit*, which the POS enforces.

  Distributors are deactivated, never deleted; history and balance are kept.
- **Distributor list** with a period filter. Per distributor: number of sales,
  units, sales amount, **cost, gross profit, margin**, and the all-time
  balance. A walk-in line and totals make the figures add up to the whole
  business.
- **Distributor page:**
  - summary cards: sales, gross profit (with cost), margin, balance;
  - **profit by product**: quantity, **product cost** and **selling price**
    per unit as recorded at each sale, sales, cost, gross profit, margin.
    Order discounts are shown separately, so the table adds up to the
    summary;
  - **transaction history** as a running account: sales add to the balance
    and payments reduce it. Voided sales and reversed payments are listed
    struck through and don't count. With a *From* date, the earlier balance
    is carried in as *Balance brought forward*;
  - a printable **statement of account**;
  - links to the distributor's sales.
- **Payments received** (Finance, Owner, Admin):
  - by default a payment is applied to the **oldest unpaid sales first**
    (each part becomes a payment on that sale and updates its status);
  - anything left over stays **on account as credit**, like the workbook's
    deposits. Untick *Apply…* to keep the whole amount on account;
  - each payment posts to the funds ledger;
  - a payment on account can be reversed by an Owner or Admin. Payments
    applied to a sale are reversed from that sale.
- **How profit is calculated**:
  - *sales* = sale totals after line and order discounts;
  - *cost* = Σ quantity × **average cost frozen on the sale line at the moment
    of sale**;
  - *gross profit* = sales − cost;
  - *margin* = gross profit ÷ sales.

  Voided sales are excluded. The current product cost is **never** used for
  past sales.
- **One definition of profit everywhere.** The dashboard's distributor profit
  ignored order discounts, unlike sales history. It now subtracts them, and a
  test checks the dashboard and the distributor page agree.
- **Who sees what:**

  | | Warehouse | Finance | Owner | Admin |
  | --- | --- | --- | --- | --- |
  | Distributor list and pages | — | ✓ | ✓ | ✓ |
  | Cost, gross profit, margin | — | ✓ (read-only) | ✓ | ✓ |
  | Register, edit, deactivate | — | — | ✓ | ✓ |
  | Receive payments | — | ✓ | ✓ | ✓ |
  | Reverse payments on account | — | — | ✓ | ✓ |

  A route can now require several permissions at once (payments need
  `distributors.view` **and** `sales.create`), and the route-matrix test
  checks all of them.
- The filter bar now works on pages whose address contains an id, such as
  `/distributors/5`.

**Verified**

| Test | Result |
| --- | --- |
| `php tests/run.php` | 207 passed (13 new distributor tests, 7 new route-matrix rows) |
| Profit with every discount | 2 × ₱100 − ₱10 line − ₱20 order = ₱170 sales; cost 2 × ₱60 = ₱120; profit ₱50; margin 29.4% |
| Frozen cost | sold 4 at an average cost of ₱60; a later stock-in at ₱140 moves the average to ₱100 and the product's cost and price are edited, but the old sale still shows ₱240 cost and ₱160 profit; the next sale uses ₱100 |
| Product breakdown | Σ product profit − order discounts = summary profit (₱120 + ₱65 − ₱15 = ₱170) |
| Voided sales | excluded from sales, profit and balance |
| Manila days | a sale at 23:30 and one at 00:30 fall on different days |
| Payment application | ₱450 against ₱200 + ₱200 due → both sales paid, ₱50 credit, balance −₱50 |
| Running account | 300 → 200 (payment) → voided sale not counted → 150; from Nov 25: ₱200 brought forward, same closing |
| Overview | distributors + walk-in = every completed sale |
| Mutation checks | computing profit from today's product cost, or ignoring order discounts, each makes tests fail |
| `tests/http/security_check.php` | 107 passed (10 new: distributor pages by role, Warehouse 403 everywhere, Finance read-only with profit, edit, deactivate and register refused) |
| `tests/http/distributor_flow.php` on a `_qa` copy | 15 passed: register, appears at the POS, credit sales (₱650, profit ₱230, 35.4%), profit unchanged after the cost rises to ₱95, ₱600 applied with ₱50 credit, reversal, statement, Finance can't edit, credit switched off → POS refuses |
| Screens checked in headless Chrome | distributor list and page as Finance and Owner, phone 390 px |

**Bugs found and fixed while testing**

- The distributor page returned a 500 error: the filter bar couldn't build
  links for `/distributors/{id}`. Fixed, and a render test now covers the
  page.
- In the history, payments made in the same second as their sale were
  grouped after all the sales. Each payment now follows its own sale.
- Dashboard distributor profit didn't subtract order discounts (see above).

**Defaults to confirm**

- **Q2**: "distributor profit" is the **company's** gross profit on sales to
  each distributor, using the cost frozen at the time of sale. If
  distributors earn their own margin or commission that should be tracked,
  tell me how it is computed.
- Payments are applied oldest-first by default. Untick the box to keep money
  on account instead.

**Upgrading from Phase 8:** replace the folder, keeping your `.env`. No database
change is needed.

**Next phase:** Phase 10, financial management (financial accounts, opening
balances, expenses with receipts, funds ledger, transfers, supplier deposits).

### Phase 10: Financial management

**Completed**

- **Financial accounts** (`/funds/accounts`): cash, bank and e-wallet
  accounts.
  - Only the last 4 digits of an account number are stored, never the full
    number.
  - Balance = money in − money out, worked out from the ledger, never typed
    in.
  - **Opening balance**: once per account, dated on or before the account's
    first transaction. Reversing it allows a corrected one.
  - An account can be deactivated only when its balance is zero, and it is
    never deleted.
- **Funds overview** (`/funds`, cash balance monitoring):
  - total funds, money in and out this month, and a card per account
    (balance and this month's flow; a warning when an account is below zero);
  - a 30-day chart of total funds;
  - this month's money in and out by type, and recent transactions;
  - a reminder while any active account has no opening balance.
- **Recording income and funds** (`/funds/entry`): owner capital, other
  income, owner withdrawal, and corrections that add to or deduct from a
  balance. Each needs an account, an amount, a date (not in the future) and a
  description.
- **Transfers between accounts** (`/funds/transfer`): two linked entries.
  Reversing either side reverses both.
- **Supplier deposits** (`/funds/supplier-deposits`): money paid to a supplier
  apart from a specific purchase (the workbook's *BALANCE TO SUPPLIER*). It
  reduces what is owed on the supplier page, and can be reversed.
- **Financial transaction history** (`/funds/transactions`): every money
  movement from every source.
  - Filters: account, type, in/out, date range and text.
  - Totals in, out and net.
  - With one account chosen, a **running balance** per row, computed over the
    account's whole history, so it stays right with a date filter.
  - Links to the sale, purchase or expense behind an entry.
  - Manual entries can be reversed here with a reason. Sale, supplier and
    expense entries are reversed from their own page.
- **Expenses** (`/expenses`): category, description, amount, payment method,
  transaction reference (required for non-cash), transaction date, the
  account paid from, a **supporting document**, and who recorded it.
  - Recording an expense posts its outgoing funds entry in the same
    transaction.
  - **Documents** (PDF, JPG, PNG or WEBP, up to 5 MB) are checked by their
    *content*. Disguised PHP files, double extensions such as `.php.png`, and
    SVG are refused.
  - Documents are stored outside the web root under a random name and served
    only through a permission-checked route, with `nosniff` and a sandboxing
    security policy.
  - A document can be added or replaced later.
  - If saving fails, the uploaded file is removed again.
  - A posted expense can't be edited or deleted (database trigger). It is
    reversed with a reason, which puts the money back.
- **Expense categories** (`/expenses/categories`): add, rename, deactivate.
  The workbook names none (Q9), so none are pre-filled.
- **Expense summaries** (`/expenses/summary`): totals by category for a
  period with each category's share, and a 6-month bar chart. Reversed
  expenses are excluded.
- **Every financial change is audited**: accounts, opening balances,
  entries, transfers, reversals, expenses (with the document's SHA-256),
  document replacements, categories and supplier deposits.
- **New migration `0009`**: financial accounts, expense categories and
  product categories can no longer be deleted, even from phpMyAdmin. The
  system check now expects 33 triggers.
- **Who sees what**: Warehouse Staff get 403 on every funds and expense page
  and document, and see no money in the menu or dashboard. Finance, Owner and
  Admin have full access (the brief's *Expense & Funds Management* row).

**Verified**

| Test | Result |
| --- | --- |
| `php tests/run.php` | 220 passed (13 new finance tests, 20 new route-matrix rows) |
| Balances | 10,000 − 1,500.50 + 200 − 0.50 = ₱8,699.00 |
| Opening balance | must predate the first transaction, no future date, once only; reversed then re-entered correctly |
| Transfers | ₱3,000 cash → bank; reversing one side reverses both; reversing twice, or reversing a reversal, is refused; ledger rows can't be edited or deleted |
| History | running balance 1,000 → 700 → 750 per account, correct with a date filter; totals in, out and net |
| Cash monitoring | the 30-day window opens with the earlier balance carried in; this month only in the month totals |
| Expense | ₱2,350.75 with a PNG receipt: stored under a random name, balance down, reversal puts it back, amount frozen, never deleted |
| Dangerous files | PHP disguised as a JPEG, `receipt.php.png` and an SVG with script are refused, and nothing is saved |
| Summaries | Rent ₱15,000 (83.3%) and Utilities ₱3,000 (16.7%); the reversed ₱999 is excluded; months add up |
| Supplier deposit | owed ₱3,000 → ₱2,000 after a ₱1,000 deposit; back to ₱3,000 after reversal |
| Whole business | opening 10,000 − supplier 1,000 + sale 400 − expense 150 − transfer 5,000 = ₱4,250 in cash and ₱5,000 in the bank |
| Mutation checks | reversing only one side of a transfer, or posting an expense as money in, each makes tests fail |
| `tests/http/security_check.php` | 119 passed (12 new: finance pages by role, Warehouse POST 403 ×4, disguised PHP upload refused over HTTP, bad amount and date refused, no money on the Warehouse dashboard, documents not reachable by URL) |
| `tests/http/finance_flow.php` on a `_qa` copy | 18 passed: accounts, opening, capital, transfer, expense with receipt served back byte-for-byte as `image/png` with `nosniff`, Warehouse 403 on the receipt, no direct file access, reversals, supplier deposit, running balance, summary, 10 audit entries |
| Screens checked in headless Chrome | funds overview, history with running balance, accounts, expense, expense form, summary, phone 390 px |

**Bugs found and fixed while testing**

- An unused financial account could be deleted directly in the database.
  Migration `0009` closes that for accounts and both kinds of category.

**Waiting on your answers**

- **Q7**: the date of the workbook's COMPANY FUNDS opening (₱377,278.58) and
  which account holds it. Enter it under *Financial accounts → Opening
  balance* once known. Nothing has been invented.
- **Q8**: the dates of the workbook's deposits to suppliers, so they can be
  entered as supplier deposits.
- **Q9**: the expense categories you use.

**Upgrading from Phase 9:** replace the folder, keeping your `.env`, then run
**`php bin/migrate.php`** once (it applies `0009`). If you install from
`database/schema.sql` in phpMyAdmin instead, re-import it into an empty
database.

**Next phase:** Phase 11, reports and audit logging (sales, profit, stock,
purchases, expenses and funds reports with print and export, and the audit
trail viewer).

### Phase 11: Reports and audit logging

**Completed**

- **Reports** (`/reports`): eleven reports, each with filters, summary
  cards, a totals row, notes on how the figures are worked out, a print
  layout, and CSV and Excel export.

  | Report | What it shows |
  |---|---|
  | Daily, weekly, monthly sales | sales count, units, gross sales, discounts, net sales, cost, gross profit, margin, money collected and voided sales per period; filter by category, product, customer type, distributor and cashier |
  | Gross profit | net sales, cost and profit by product, category or month |
  | Distributor profit | sales, cost, gross profit, margin and balance owed per distributor |
  | Inventory valuation | stock on hand at average cost and at selling price, with potential margin |
  | Stock movement | opening, received, sold, adjusted and closing quantity per product for the period |
  | Purchases | stock-in by purchase, supplier or product, with amounts still owed |
  | Expenses | by category, by account, or one by one |
  | Financial summary | income statement (net sales − cost − expenses), cash movement and position (funds, receivables, payables, inventory) |
  | User activity | sign-ins, failed attempts and work recorded per user |

- **How the figures are worked out:**
  - Profit uses the cost frozen on each sale line when it was sold, never
    today's cost, so past reports never change.
  - Order discounts are subtracted from profit.
  - Voided sales are left out of the figures and counted separately.
  - Dates follow Manila time.
- **Audit trail** (`/audit`):
  - It lists every recorded action with who did it, when, the action, the
    affected record and a short "field: before → after" summary.
  - Filters: user (including *System*), action group, record type, record
    number, dates and free-text search.
  - Each entry has a detail page with a field-by-field before and after
    table, plus the IP address and browser.
  - Entries cannot be changed or deleted by anyone, the Administrator
    included. Database triggers enforce this, and the web app has no route
    to change them.
- **Newly audited actions** (the earlier phases already audited products,
  stock adjustments, purchases, sales, voids, payments, funds and expenses):
  - successful sign-ins, failed sign-ins (the attempted username and IP,
    never the password) and sign-outs;
  - settings changes (`setting.changed`, with old and new values);
  - permission changes when the role seed is re-applied
    (`permissions.changed`, with what was granted and what was revoked);
  - every report export (`report.exported`, with the filters used and the
    row count);
  - access refusals, which were already recorded.
- **Who can do what** (from the permission matrix):

  | | Warehouse | Finance | Owner | Admin |
  |---|---|---|---|---|
  | View reports and the audit trail | no (403) | yes | yes | yes |
  | Export (CSV or Excel) | no | no (403) | yes | yes |

- **Exports:**
  - The file name includes the report and the period.
  - The top of the file shows the company, the report, the period, the
    filters, who generated it and when.
  - Amounts are real numbers, not text, so they add up in Excel.
  - Cells that begin with `=`, `+`, `-` or `@` are written as plain text, so
    a product name cannot run as a formula when opened in Excel.
  - The audit export is capped at 5,000 rows; narrow the filters for more.

**Excel export needs PhpSpreadsheet: run `composer install`.**
The build environment could not reach packagist.org, so PhpSpreadsheet is
not in this zip.

- On your XAMPP machine, run `composer install` in the project folder once,
  as described in section 2. The *Export Excel* button then turns on by
  itself.
- Until then, the button is greyed out with an explanation, and **CSV
  export works now** (it opens directly in Excel, with ₱ signs and accents
  intact).
- The Excel code was exercised here only against a call-recording stand-in,
  not the real library. Please try one Excel export after `composer install`
  and tell me if anything looks wrong.

**Tested**

| Check | Result |
|---|---|
| `php tests/run.php` | 234 passed |
| `tests/Integration/ReportTest.php` | 14 tests on a November 2026 fixture with figures worked out by hand. Nov 26: net ₱850.00, cost ₱566.67, profit ₱283.33, margin 33.3%, collected ₱500. A voided sale on Nov 27 is excluded and counted. Tea valuation: 52 units, ₱3,293.33. Financial summary: funds ₱8,200.00, receivable ₱350, payable ₱500, inventory ₱4,403.33. Plus an audit entry for every activity listed in 11.2, and every report page and the audit pages rendering. |
| Mutation checks | dropping the order discount, or valuing stock at list cost instead of average cost, makes tests fail |
| Route permission matrix | `reports.*` and `audit.*` rows added for all four roles |
| `tests/http/security_check.php` | 133 passed (14 new). Every report and the audit trail by role: Warehouse 403, others 200. Unknown report 404. Finance 403 on export and sees no export buttons. Owner CSV download is an attachment with a UTF-8 BOM. Excel without PhpSpreadsheet goes back with the `composer install` note. Exports are audited. Failed sign-ins appear in the trail. Audit entries can't be changed via POST, PUT or DELETE (405). Search text is escaped. |
| Screens checked in headless Chrome | reports list, monthly sales, financial summary, audit trail, audit entry, inventory valuation on a 390 px phone, Warehouse refused |

**Waiting on your answers**

- Should **Finance** be allowed to export? The permission matrix gives
  export only to the Owner and the Administrator, so that is what is built.
  It is a one-line change in `database/seeders/01_roles_permissions.sql`.

**Upgrading from Phase 10:** replace the folder, keeping your `.env`, then
run `composer install` (for Excel export). Phase 11 has no new migration.

**Next phase:** Phase 12, user management and system settings.

### Phase 12: User management and system settings

**Completed**

- **Users** (*Administration → Users*):
  - **List:** search by name, username or email; filter by role and status
    (active, deactivated, locked, must change password); see each
    account's last sign-in.
  - **Add a user:** username, full name, email and role. The system
    generates a 16-character one-time password and shows it **once**. That
    page is never cached, and the password is not kept anywhere readable.
    The user must choose their own password at first sign-in.
  - **Edit:** full name, email and role. The username never changes, so the
    audit trail always shows who did what. A role change signs the user
    out, so they sign in again with the new access.
  - **Activate or deactivate:**
    - Deactivating signs the user out everywhere at once.
    - Accounts are never deleted (a database trigger forbids it), so
      their history stays.
    - Nobody can deactivate their own account or change their own role.
  - **Reset a password**, two ways:
    - *Create reset link*: the user picks a new password; the link works
      once and expires after `security.admin_reset_link_hours`.
    - *Reset password now*: the old password stops working immediately; a
      one-time password is shown once, the account is unlocked, every
      session ends and older reset links are cancelled.
  - **Unlock** a locked account, and **sign a user out everywhere**.
  - **Login history** for each user, with filters (result, dates,
    IP/browser) and paging. Also each user's active devices.
  - **Audit logs** on each user page: what the user did, what was done to
    the account, and links to the full audit trail filtered for them.
  - **Password-reset requests:** "Forgot password" requests from the last
    14 days appear at the top of the Users page until someone handles them.
- **Last active Admin**: it cannot be deactivated or moved to another role.
  Three layers enforce this:
  1. the page greys out the button and explains why;
  2. the service locks every active Admin row before checking, so two
     Admins deactivating each other at the same moment cannot both
     succeed;
  3. the database trigger from Phase 2.
- **Roles and permissions** (*Users → Roles and permissions*): the matrix
  by module (No access, Read-only or Full access) and by individual
  permission. Admins can tick and untick permissions per role, within
  guardrails that keep the brief's security rules true:
  - the Admin role always has every permission and cannot be edited;
  - only the Admin may hold `users.manage` and `settings.manage`, so the
    Owner stays read-only;
  - Warehouse Staff can never be given a permission that shows prices,
    sales, money, profit or reports;
  - roles that differ from the brief's matrix are flagged ("added" or
    "removed"), and **Restore the matrix** puts them back in one click;
  - changes take effect on each affected user's next click, and are
    audited with what was added and what was removed.
- **System settings** (*Administration → Settings*), in five sections:
  - **Company information:** business name, address, contact number,
    email, TIN, currency code, currency symbol and time zone.
  - **Receipts:** text under the business name, footer text and paper
    width.
  - **Inventory:** default low-stock level and SKU prefix.
  - **Sales and purchases:** order and purchase number prefixes, accepted
    payment methods, credit for distributors and the highest line
    discount.
  - **Security:** account lockout, network-address blocking, idle
    sign-out, minimum password length (never below 8) and reset-link
    validity.
- **How settings are saved:**
  - Every value is checked; for example, a TIN must look like
    123-456-789-000 and a time zone must be a real one.
  - A section saves all or nothing.
  - Each change is audited with its old and new value.
  - Database passwords and secret keys are never shown; they stay in
    `.env`.
- **Settings now take effect across the app:**
  - The **currency symbol** appears on every amount: pages, the POS
    screen, charts and labels such as "Amount (₱)". It is a label only; no
    amount is converted.
  - The **time zone** replaces `APP_TIMEZONE` from `.env` once the Admin
    saves it. Dates already recorded do not move.
  - The page footer shows the business name and currency from settings.
- **Shown as fixed, with the reason** (instead of switches that would do
  nothing):
  - receipt type and VAT, pending Q12;
  - costing method (moving weighted average; changing it would alter
    profit already recorded, Q6);
  - walk-in sales paid in full, and a reason required for voids (built
    in).
- **Who can do what** (from the permission matrix):

  | | Warehouse | Finance | Owner | Admin |
  |---|---|---|---|---|
  | Users, login history, permissions and settings pages | no (403) | no (403) | read-only | full |
  | Add or edit users, reset passwords, change permissions or settings | no | no | no (403) | yes |

  The Owner sees the same pages with a *Read-only* badge, and no change
  buttons or forms.

**Tested**

| Check | Result |
|---|---|
| `php tests/run.php` | 245 passed |
| `tests/Integration/AdminTest.php` | 11 tests (details below) |
| Mutation checks | removing the Warehouse guardrail, or no longer cancelling old reset links on a reset, makes tests fail |
| Route permission matrix | 16 new routes checked for all four roles |
| `tests/concurrency/admin_race.php` | 25 rounds of two Admins deactivating each other at the same moment: exactly one succeeds each time and one Admin always remains. Without the new row lock, the database trigger still kept one Admin but every round ended in a deadlock error. |
| `tests/http/security_check.php` | 152 passed (19 new, details below) |
| Flow scripts on a `_qa` copy | purchase 23, sale 24, distributor 15, finance 18: all passed after the currency change |
| Screens checked in headless Chrome | users list (desktop and 390 px phone), user page, add and edit forms, permissions, settings; Owner read-only settings and user page; Warehouse refused; the POS cart still totals correctly with the new money formatter |

`AdminTest` covers:

- creating a user: one-time password, only a hash stored, a duplicate
  username refused;
- editing name, email and role: changes audited, a role change signs the
  user out, a duplicate email refused, nobody changes their own role;
- the last Admin through the service, the edit form and the database (an
  update or delete is blocked by the trigger);
- deactivating and reactivating;
- password reset: old password dead, lock lifted, sessions ended, earlier
  link cancelled, password never in the audit trail;
- reset requests listed until handled;
- user search filters;
- every permission guardrail, plus restoring the matrix;
- 12 kinds of invalid setting, a failed save changing nothing, fixed
  rules ignoring crafted forms;
- the currency symbol and time zone taking effect;
- Owner and Admin page rendering with no inline script or style.

The new HTTP checks cover:

- page access for all four roles;
- 7 Owner change attempts refused with nothing changed;
- an Admin adding a user: one-time password shown, page not cached, name
  escaped, first sign-in forced to the password page;
- an Admin resetting a password and creating a reset link;
- an Admin unable to deactivate their own account;
- Warehouse unable to receive a financial permission, and the Admin role
  unable to be stripped;
- an invalid security setting refused;
- no secrets on the settings page.

**Waiting on your answers**

- **Q12** (VAT status and BIR invoice format) unlocks the receipt-type and
  VAT settings.
- Permission changes made on the *Roles and permissions* page are reset to
  the brief's matrix if the seed data is re-applied
  (`php bin/migrate.php --seed`). Say if you would rather keep custom
  permissions across re-seeds.

**Upgrading from Phase 11:** replace the folder, keeping your `.env`. There
is no new migration. To change the business name, address, TIN and time zone,
use *Administration → Settings* instead of `.env`.

**Next phase:** Phase 13, Excel import and export.

### Phase 13: Excel import and export

**Completed**

- **Excel import** (*Administration → Excel import*). Five kinds:

  | Kind | Who may run it | Matched (duplicates) by | Notes |
  |---|---|---|---|
  | Products | Warehouse, Owner, Admin (`items.manage`) | SKU, then barcode, then name | New categories are created; stock is never changed |
  | Suppliers | Warehouse, Owner, Admin (`items.manage`) | Name | |
  | Distributors | Owner, Admin (`distributors.manage`) | Name | Balances are not imported |
  | Opening stock | Owner, Admin (`inventory.adjust`) | Product already has stock history | Changes stock and its value, so Warehouse cannot run it |
  | Expenses | Owner, Admin (`finance.manage`) | Same date, category, description and amount | Taken from the account you choose |

  Finance has no `import.run` in the matrix, so it cannot import.

- **The import steps:**
  1. **Upload** an `.xlsx` or `.csv` file (up to 10 MB and 5,000 rows).
  2. **Choose columns.** The sheet, header row and columns are detected
     from the titles. For the business workbook, the system finds
     *REGISTER THE ITEM*, header row 8, with B = Name, C = Cost Price and
     D = Retail Price. You see the first rows and can change anything.
  3. **Preview.** Every row is checked and nothing is saved. Each row is
     marked new, update, duplicate, no change or error, with the reason.
     Clicking a count filters the rows. If the same file was imported
     before, a warning names that import.
  4. **Confirm.** You tick a box first. All rows are saved in **one
     transaction**, through the same services as the screens, so the same
     validation, stock ledger and audit trail apply. Rows with errors are
     skipped and listed. A double click cannot import twice.
  5. **History.** Every import is kept: who uploaded and confirmed it,
     when, the file fingerprint, and each row's result with a link to the
     record. History cannot be deleted, and row results cannot be changed
     (database triggers, migration `0010`).
- **Duplicate options:** for products, suppliers and distributors, *skip*
  (the default) or *update*. Update changes only the cells that have a
  value; empty cells never erase anything. Rows repeated within one file
  are errors.
- **Templates:** each kind has a blank Excel and CSV template with the
  expected headers.
- **Uploaded files:**
  - They are stored outside `public/` with a random name, and are never
    served or run.
  - Files are refused when the extension and content don't match, when
    they have a double extension such as `.php.csv`, or when they contain
    PHP or script code.
  - Workbooks are read without network access or entity expansion (XXE),
    with limits against compression bombs, and only the parts the workbook
    names are read.
  - Formulas are never calculated: the values saved in the file are used,
    exactly what you saw in Excel or Google Sheets.
- **Excel export:** all report exports from Phase 11 now download as Excel
  even **without** `composer install`. These cover inventory valuation,
  stock movement, sales (daily, weekly, monthly), gross profit, purchases,
  expenses, the financial summary, distributor profit, user activity and
  the audit trail.
  - When PhpSpreadsheet is installed, it is used for both reading and
    writing.
  - Without it, a small built-in reader and writer (zip extension) do the
    same job.
  - Text that looks like a formula is always written as text.
  - Exporting still needs `reports.export` (Owner and Admin).

**Tested with your workbook** (`tests/fixtures/NATURGANIC_CORPO_SALESofficial_5.xlsx`,
as received):

- All 9 sheets are read, including the 2 hidden ones. Dates come out as
  dates (for example the MJ payment on 2026-03-05) and amounts as numbers.
- **Products:** the 13 products on *REGISTER THE ITEM* are recognised as
  already registered (seeded in Phase 2). All 13 are skipped and none are
  duplicated.
- **On an empty system,** exactly 13 products are created, with the same
  names in the same order, as drafts with no invented prices, stock 0 and
  generated SKUs. Re-importing the file is flagged as the same file, and
  all 13 rows are duplicates.
- **Distributors:** the 4 on the same sheet (LANCE, LHEN, MJ, NATURGANIC)
  are recognised. On an empty system, exactly 4 are created.
- **Expenses sheet:** it has only headers and formulas, so there is
  nothing to import.
- **Sheets not imported:**
  - *Purchase* and *SALES* have no rows.
  - *Summary*, *Reports* and *Chart1* are formulas and totals, not records.
  - The 2 distributor payments on *COMPANY FUNDS* are not imported as
    payments: with no matching sales they would show as credit. They wait
    with Q7 and Q8.

| Check | Result |
|---|---|
| `php tests/run.php` | 266 passed |
| `tests/Integration/ImportTest.php` | 14 tests (details below) |
| `tests/Unit/SpreadsheetTest.php` | 7 tests (details below) |
| Mutation checks | dropping name matching for products, or the permission check at confirmation, makes tests fail |
| Route permission matrix | 10 import routes for all four roles |
| `tests/http/security_check.php` | 164 passed (12 new, details below) |
| `tests/http/import_flow.php` on a `_qa` copy | 13 passed (details below) |
| Other flow scripts on the same copy | purchase 23, sale 24, distributor 15, finance 18 |
| Screens checked in headless Chrome | import home, upload, column mapping and preview with the real workbook, Warehouse on a phone |

`ImportTest` covers:

- the real workbook four ways: sheet and column detection, duplicates, an
  empty system, and the empty Expenses sheet;
- 5 kinds of bad product row;
- update mode never erasing values;
- suppliers;
- opening stock: once only, only with a value, only with authority;
- expenses: dates in m/d/yyyy, ₱ amounts, future dates and missing
  references refused, re-import skipped;
- every role's allowed imports, with the permission re-checked at
  confirmation;
- confirming once, and history that cannot be changed or deleted;
- 5 kinds of dangerous file;
- formula-like text kept as text;
- page rendering with no inline script or style.

`SpreadsheetTest` covers:

- column letters and Excel dates;
- the writer and reader round trip;
- CSV variants from Excel;
- non-workbooks, a 70 MB compression bomb and path traversal, all
  refused;
- workbook values read as saved;
- Excel export, with formula-like text kept as text;
- templates.

The new HTTP checks cover:

- Finance and Warehouse access;
- template downloads;
- Warehouse refused opening stock;
- a `.php.csv` upload refused;
- the Owner importing the workbook: columns found and 13 duplicates in
  the preview;
- the uploaded file not reachable by URL;
- Warehouse refused another kind's import (403);
- confirming without ticking the box refused;
- cancelling.

`import_flow.php` covers:

- Warehouse imports a supplier and products;
- the Owner imports opening stock and expenses;
- the expenses re-imported as duplicates;
- the workbook's distributors skipped;
- history and audit.

**Not tested here:** the PhpSpreadsheet code paths themselves. packagist.org
is blocked in this build environment, so the built-in reader and writer were
used for every test. Please run one import and one Excel export after
`composer install` on your machine.

**Waiting on your answers**

- **Q5:** the cost price, retail price and unit of the 13 products (the
  workbook has none). Fill them into the *Products* template, or into
  *REGISTER THE ITEM* columns C and D, and import with **Update**.
- **Q7 and Q8:** the opening balance and deposit dates, before the
  *COMPANY FUNDS* payments can be recorded.

**Upgrading from Phase 12:** replace the folder, keeping your `.env`, then
run **`php bin/migrate.php`** once (it applies `0010`). If you install
through phpMyAdmin, re-import `database/schema.sql` into an empty database.
The system check now expects 36 triggers.

**Next phase:** Phase 14, final testing and security audit.

### Phase 14: Final testing and security audit

The full report is in **`docs/SECURITY_AUDIT.md`**: method, findings, evidence
for every item in 14.1–14.4, residual risks, and how to repeat the audit.

**Summary.** 7 problems were found and all were fixed, each pinned by a
regression test (`tests/Integration/RegressionTest.php` and
`tests/concurrency/login_race.php`). One was high priority and none were
critical. No known problem remains open.

| # | Severity | Problem | Fixed by |
|---|---|---|---|
| P14-2 | High | Simultaneous wrong passwords bypassed the account lock (30 checked, never locked) | Sign-in checks and counts with the user row locked: at most 5 checks, then locked |
| P14-1 | Medium | A supplier's page crashed once a product listed that supplier | Missing column added |
| P14-3 | Medium | The full System check was public outside `production` | Details only for Owner and Admin (or before the first Admin exists) |
| P14-4/5 | Medium | Text that was not a date in the audit-trail or login-history filters caused a 500 | Dates validated (and again before use) |
| P14-6 | Low | A NUL byte in a filter caused a 500 | NUL bytes removed from all input |
| P14-7 | Low | Import file path trusted when read back | Only paths the upload wrote are opened |

**New in this phase**

- **`tests/http/role_matrix.php`:** requests every route (121) with a real
  Warehouse, Finance, Owner and Admin account and compares each answer
  with the brief's matrix. Result: 468 of 468 as expected. A second pass
  sends 756 hostile requests (SQL injection, script, traversal, NUL,
  overflow) to every route: 0 server errors.
- **Injection sweep in `security_check.php`:** 39 pages × 7 hostile values
  × 26 parameters, with no server error, no SQL error and no unescaped
  reflection.
- **`bin/integrity.php`**, also under *Data consistency* on the System
  check page: 19 read-only checks that every stored total agrees with its
  records:
  - stock against the ledger, and every sale, void and stock-in;
  - order lines and totals, and payments;
  - funds against payments and expenses;
  - reversals;
  - audit entries.
- **`tests/Integration/DataIntegrityTest.php`:**
  - purchases add and sales remove exact quantities;
  - failed transactions change nothing (including a crash forced at the
    last moment before saving);
  - a sale can't be processed twice;
  - old prices and costs never change;
  - the database refuses 12 kinds of edit or deletion behind the
    application;
  - the whole database stays consistent after a busy day.
- **`tests/concurrency/login_race.php`.**

**Results**

| Check | Result |
|---|---|
| `php tests/run.php` | 277 passed |
| Race tests (sale, purchase, last Admin, login) | all passed |
| `php bin/integrity.php` | CONSISTENT (dev database and the `_qa` copy after every flow and the hostile pass) |
| `tests/http/security_check.php` | 171 passed |
| Flows on a `_qa` copy | purchase 23, sale 24, distributor 15, finance 18, import 13 |
| `tests/http/role_matrix.php` | 468 of 468 as expected; 756 hostile requests, 0 server errors |

**Upgrading from Phase 13:** replace the folder, keeping your `.env`. There
is no new migration. If you loaded the sample data earlier, it is development
data only; a fresh load now includes its audit entries.

**Next phase:** Phase 15, deployment and documentation.

