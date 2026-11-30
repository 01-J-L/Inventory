# Database documentation

The Naturganic Corpo POS database has **28 InnoDB tables** (utf8mb4), **47 foreign
keys**, **51 CHECK constraints** and **33 triggers**. It runs on MariaDB 10.4+ or
MySQL 8.0.16+.

> **MySQL 5.7 note:** 5.7 accepts the CHECK constraints but does not enforce them.
> On 5.7 the application's own validation is the only guard for those rules.
> XAMPP and Laragon ship MariaDB or MySQL 8, which enforce them.

## 1. Conventions

| Rule | Detail |
| --- | --- |
| Money | `DECIMAL(14,2)` in Philippine pesos. Averaged unit cost is `DECIMAL(14,4)` so averaging doesn't lose centavos. |
| Time | `DATETIME` in **UTC**. The app sets the connection time zone to `+00:00`; screens convert to Asia/Manila. Business dates such as `purchase_date` and `expense_date` are plain `DATE`. |
| Deletion | Every foreign key is `ON DELETE RESTRICT`, except the pure mapping table `role_permissions`. Business records are never deleted: master data is deactivated, documents are voided or reversed. Triggers refuse `DELETE`. |
| History | Prices and costs are copied onto document lines when saved, so later changes never rewrite past profit. |
| Ledgers | Stock (`inventory_movements`) and money (`funds_transactions`) are append-only ledgers. Corrections are new rows. |
| Names | Tables are plural snake_case. Constraints are named `fk_`, `uq_`, `chk_` and `idx_`, so error messages say which rule was broken. |

## 2. Entity-relationship diagram

The diagram renders on GitHub, in VS Code with a Mermaid extension, and at
https://mermaid.live. Every table also references `users` through `created_by`
and similar columns; those lines are left out to keep the diagram readable.

```mermaid
erDiagram
    roles ||--o{ role_permissions : grants
    permissions ||--o{ role_permissions : "granted by"
    roles ||--o{ users : "assigned to"
    users ||--o{ login_attempts : "tried by"
    users ||--o{ password_resets : "for"
    users ||--o{ user_sessions : "signed in as"

    product_categories |o--o{ products : groups
    suppliers |o--o{ products : "usually supplies"
    products ||--o{ inventory_movements : "stock ledger"

    suppliers ||--o{ purchases : "sells to us"
    purchases ||--|{ purchase_items : contains
    products ||--o{ purchase_items : "bought as"
    suppliers ||--o{ supplier_payments : "paid by us"
    purchases |o--o{ supplier_payments : "settles"

    distributors |o--o{ sales_orders : buys
    sales_orders ||--|{ sales_order_items : contains
    products ||--o{ sales_order_items : "sold as"
    sales_orders |o--o{ payments : "paid by"
    distributors |o--o{ payments : "pays on account"

    financial_accounts ||--o{ funds_transactions : "money ledger"
    financial_accounts ||--o{ payments : receives
    financial_accounts ||--o{ supplier_payments : "pays out"
    financial_accounts ||--o{ expenses : "pays out"
    expense_categories ||--o{ expenses : groups
    funds_transactions |o--o| funds_transactions : reverses

    users ||--o{ audit_logs : "did"
    import_batches ||--|{ import_rows : contains
```

The `source_type` + `source_id` columns on `inventory_movements` and
`funds_transactions` point to the document line that caused each movement. For
example, a sale line creates one stock movement, and a payment creates one funds
transaction.

## 3. Tables

### Access control

| Table | Purpose | Key rules |
| --- | --- | --- |
| `roles` | The four roles: warehouse, finance, owner, admin | Seeded; cannot be deleted |
| `permissions` | 22 permission codes, e.g. `sales.create` | Seeded from `config/permissions.php` |
| `role_permissions` | Which role holds which permission | Generated from the matrix; re-seeding removes grants not in it |
| `users` | Accounts | `password_hash` only; never deleted. Deactivating requires `deactivated_at`. The last active Admin cannot be deactivated or demoted (trigger). |
| `login_attempts` | Every login try, success or failure | Drives lockout (Phase 3) and is the login history |
| `password_resets` | One-time reset tokens | Only the SHA-256 of the token is stored |
| `user_sessions` | Active sign-ins | Lets an Admin see and revoke sessions |

### Catalogue

| Table | Purpose | Key rules |
| --- | --- | --- |
| `product_categories` | Product groups | Unique name |
| `suppliers` | Who Naturganic buys from | Unique name; never deleted |
| `distributors` | Customers who buy stock and carry a balance | `distributor_type` = distributor or direct (NATURGANIC); never deleted |
| `products` | Items | Unique SKU, barcode and name. **Cannot be `active` without cost, price and unit.** `stock_qty` is written only by the ledger trigger; new products start at 0; never deleted. |

### Stock and purchasing

| Table | Purpose | Key rules |
| --- | --- | --- |
| `inventory_movements` | Stock ledger: one row per change | Sign must match the type (sales negative, purchases positive). Adjustments and opening stock need a reason. **Stock can never go negative.** Rows can't be edited or deleted. |
| `purchases` | Stock-in documents | `total = subtotal − discount`; `payment_status` must agree with `amount_paid`. Supplier, date and amounts are frozen after saving. Reversed with a reason; never deleted. |
| `purchase_items` | Purchase lines | `line_total = qty × unit_cost − discount`. Immutable. |
| `supplier_payments` | Deposits and payments to suppliers | Amount > 0; reversed, never deleted |

### Sales

| Table | Purpose | Key rules |
| --- | --- | --- |
| `sales_orders` | POS sales | A distributor sale needs a distributor; **walk-in must be paid in full**. `total = subtotal − order_discount`; `0 ≤ amount_paid ≤ total`; `balance_due` is computed. Voiding needs who, when and why, and can't be undone. Never deleted. |
| `sales_order_items` | Sale lines | Price and cost frozen. `line_total = qty × unit_price − discount`, `line_cost = ROUND(qty × unit_cost, 2)`, `line_profit = line_total − line_cost`. Immutable. |
| `payments` | Money received | Linked to an order, a distributor, or both. Non-cash needs a reference number; cash change = tendered − amount. Reversed, never deleted. |

### Finance

| Table | Purpose | Key rules |
| --- | --- | --- |
| `financial_accounts` | Cash on Hand, bank, e-wallet | Only the last 4 digits of an account number are stored |
| `funds_transactions` | Money ledger | Amount > 0 with a direction (in/out). Append-only. A reversal must point to the row it reverses, and only once. The opening balance is a dated `opening_balance` row. |
| `expense_categories` | Expense groups | Unique name |
| `expenses` | Business expenses | Amount > 0; attachment stored outside `public/`. Amount, date, category and account frozen after posting. Reversed, never deleted. |

### System

| Table | Purpose | Key rules |
| --- | --- | --- |
| `audit_logs` | Who did what, with before/after JSON | **Append-only (triggers)**; JSON validated |

Migration **0009** (Phase 10) adds no-delete triggers to `financial_accounts`, `expense_categories` and `product_categories`: like suppliers and distributors they are deactivated, never deleted, because history refers to them.
| `system_settings` | Company, receipt, inventory, sales and security settings | Re-seeding never overwrites an edited value |
| `number_sequences` | Gap-free `SO-` / `PO-` numbers per day | Row locked while a number is taken (Phase 7–8) |
| `import_batches`, `import_rows` | Excel import history and per-row results | Used in Phase 13 |
| `schema_migrations` | Which migration files are applied | Written by `bin/migrate.php` and `schema.sql` |

## 4. How the workbook maps to the tables

| Workbook | Database |
| --- | --- |
| REGISTER THE ITEM: Name | `products.name` (13 rows, seeded as `draft`) |
| REGISTER THE ITEM: Distributor Name | `distributors.name` (LANCE, LHEN, MJ, NATURGANIC) |
| REGISTER THE ITEM: Cost Price / Retail Price | `products.cost_price` / `selling_price` (empty in the workbook, needed for Q5) |
| Purchase sheet | `purchases` + `purchase_items` + `inventory_movements (purchase)` |
| SALES sheet | `sales_orders` + `sales_order_items` + `inventory_movements (sale)` |
| Summary "Available = purchased − sold" | `products.stock_qty` = Σ `inventory_movements.qty_change` |
| Summary "Low Stock ≤ 10" | `products.reorder_level` (default 10) |
| Expenses sheet | `expenses` + `funds_transactions (expense)` |
| COMPANY FUNDS: opening 377,278.58 | `funds_transactions (opening_balance)`, imported once Q7 gives its date |
| COMPANY FUNDS: distributor payments | `payments` with `distributor_id`, no order |
| COMPANY FUNDS: deposits to Lance / other suppliers | `supplier_payments`, imported once Q4 and Q8 are answered |

## 5. Installing the database

### Option A: command line (recommended)

```bat
php bin/migrate.php --seed     :: creates the 28 tables, then loads roles, permissions, settings and workbook data
php bin/install.php            :: creates the first Admin (defaults to admin / admin)
php bin/check.php              :: confirms everything is ready
```

On XAMPP, use `C:\xampp\php\php.exe` in place of `php`.

### Option B: phpMyAdmin

1. Open http://localhost/phpmyadmin and create the database `naturganic_pos`
   with collation **utf8mb4_unicode_ci**. Skip this if you did it in Phase 1.
2. Click the `naturganic_pos` database in the left panel. It must be empty.
3. Open the **Import** tab, choose `database/schema.sql`, leave the format as
   *SQL*, and click **Import**. Expect a green success message.
4. Still in **Import**, choose `database/seed.sql` and click **Import**.
5. Create the first Admin from the command line. This step is deliberately not
   possible in phpMyAdmin, because the password is hashed by PHP rather than
   typed into an SQL file:
   ```bat
   cd C:\xampp\htdocs\naturganic-pos
   C:\xampp\php\php.exe bin\install.php
   ```
   Press **Enter** to accept the defaults (`admin` / `admin`), then change the
   password in *My account → Change password* after signing in.
6. Open `/health`. The **Schema** section should show all checks passing,
   except *Products ready to sell* until prices are entered.

If phpMyAdmin stops with *"#1419 - You do not have the SUPER privilege..."*
(seen on some hosted MySQL servers with binary logging), import as the `root`
user, or ask the host to set `log_bin_trust_function_creators = 1`.

### Sample data (development only)

```bat
php bin/seed.php --sample
```

This loads two fictional products, a supplier, a distributor, a purchase, two
sales, payments and an expense. Every name and number starts with **SAMPLE**.
It needs an Admin first and is refused when `APP_ENV=production`. Use it on a
development copy, not on the database you will go live with.

### Starting over (development only)

```bat
php bin/migrate.php --fresh --yes
```

This drops every table and rebuilds the schema and seed data. It is refused
when `APP_ENV=production`.

## 6. Changing the schema later

1. Add a new numbered file, e.g. `database/migrations/0009_add_maya_payment_method.sql`.
   Never edit a migration that has already been applied.
2. Run `php bin/migrate.php`. Each database applies only what it hasn't seen.
3. Run `php bin/build-schema.php` to refresh `schema.sql` and `seed.sql` for
   phpMyAdmin users.
4. Run `php tests/run.php`.

## 7. Phase 0 defaults used in this schema

| Question | Default applied | What changes if answered differently |
| --- | --- | --- |
| Q1 Distributors and walk-ins | Sales are *distributor* or *walk_in*; NATURGANIC is `direct` | Seed data only |
| Q2 Distributor profit | Company gross profit from frozen `line_profit` | Report query only (Phase 9) |
| Q3 Credit and methods | Distributors may pay partially; walk-ins pay in full; cash, GCash, bank transfer, cheque | Settings; a new method is a one-line migration |
| Q4 Suppliers | None created | Add the suppliers in the app (Phase 6) |
| Q5 Prices, units, SKUs, stock | SKUs NGC-0001…0013; products stay `draft` | Enter the values; opening stock via an `opening` movement |
| Q6 Costing | Moving weighted average (`avg_cost`) | Setting `inventory.costing_method` |
