<?php

declare(strict_types=1);

use App\Controllers\AccountController;
use App\Controllers\AdminController;
use App\Controllers\OwnerController;
use App\Controllers\AuthController;
use App\Controllers\BusinessController;
use App\Controllers\CategoryController;
use App\Controllers\DistributorController;
use App\Controllers\ExpenseController;
use App\Controllers\FundsController;
use App\Controllers\ImportController;
use App\Controllers\DashboardController;
use App\Controllers\HealthController;
use App\Controllers\InventoryController;
use App\Controllers\PasswordResetController;
use App\Controllers\PosController;
use App\Controllers\ProductController;
use App\Controllers\PurchaseController;
use App\Controllers\ReportController;
use App\Controllers\SaleController;
use App\Controllers\SettingsController;
use App\Controllers\UserController;
use App\Controllers\SupplierController;
use App\Core\Router;

/** @var Router $router */

/*
 * Every URL in the system.
 *   'guest' = only for signed-out visitors (signed-in users go to Home)
 *   'auth'  = signed-in users only (others go to the login page)
 * CSRF checking is global (App::router) and applies to every POST.
 * Phase 4 adds 'permission:<code>' to each module route.
 */

// --- Public ---------------------------------------------------------
$router->get('/health', [HealthController::class, 'index'])->name('health');

$router->get('/reset-password/{token:[0-9a-f]{64}}', [PasswordResetController::class, 'showReset'])->name('password.reset');
$router->post('/reset-password/{token:[0-9a-f]{64}}', [PasswordResetController::class, 'reset'])->name('password.reset.update');

// --- Signed-out visitors only ----------------------------------------
$router->group(['middleware' => ['guest']], function (Router $r): void {
    // Three sign-in pages, each for its own roles (config/permissions.php 'portals'):
    //   /login       Warehouse and Finance (staff / cashiers)
    //   /ownerlogin  Owner accounts only
    //   /adminlogin  Admin accounts only
    $r->get('/login', [AuthController::class, 'showLogin'])->name('login');
    $r->post('/login', [AuthController::class, 'login'])->name('login.attempt');
    $r->get('/ownerlogin', [AuthController::class, 'showOwnerLogin'])->name('owner.login');
    $r->post('/ownerlogin', [AuthController::class, 'ownerLogin'])->name('owner.login.attempt');
    $r->get('/adminlogin', [AuthController::class, 'showAdminLogin'])->name('admin.login');
    $r->post('/adminlogin', [AuthController::class, 'adminLogin'])->name('admin.login.attempt');
    $r->get('/forgot-password', [PasswordResetController::class, 'showForgot'])->name('password.forgot');
    $r->post('/forgot-password', [PasswordResetController::class, 'sendForgot'])->name('password.forgot.send');
});

// --- Signed-in users ---------------------------------------------------
$router->group(['middleware' => ['auth']], function (Router $r): void {
    $r->get('/', [DashboardController::class, 'index'])->name('home');
    $r->post('/logout', [AuthController::class, 'logout'])->name('logout');

    $r->get('/account', [AccountController::class, 'index'])->name('account');
    $r->get('/account/password', [AccountController::class, 'showPassword'])->name('account.password');
    $r->post('/account/password', [AccountController::class, 'updatePassword'])->name('account.password.update');
    $r->get('/account/activity', [AccountController::class, 'activity'])->name('account.activity');
    $r->post('/account/sessions/revoke-others', [AccountController::class, 'revokeOtherSessions'])->name('account.sessions.revoke');
});

// --- One-role pages: signed in AND holding exactly that role ----------------
// 'role:' is not widened by the Admin's "every permission" grant, so these stay
// exclusive even when someone types the address by hand.
$router->group(['middleware' => ['auth']], function (Router $r): void {
    $r->get('/owner', [OwnerController::class, 'dashboard'])->name('owner.dashboard')->middleware('role:owner');
    $r->get('/admin', [AdminController::class, 'dashboard'])->name('admin.dashboard')->middleware('role:admin');
    // MAIN / KMB business switcher (Owner and Admin only; staff work in their home business)
    $r->post('/business/switch', [BusinessController::class, 'switch'])->name('business.switch')->middleware('role:owner,admin');
});

// --- Module pages: signed in AND holding the named permission --------------
// (tests/Integration/RouteGuardTest fails if a route here lacks 'permission:')
$router->group(['middleware' => ['auth']], function (Router $r): void {
    // User Management (Admin full, Owner read-only)
    $r->get('/users', [UserController::class, 'index'])->name('users.index')->middleware('permission:users.view');
    $r->get('/users/create', [UserController::class, 'create'])->name('users.create')->middleware('permission:users.manage');
    $r->post('/users', [UserController::class, 'store'])->name('users.store')->middleware('permission:users.manage');
    $r->get('/users/{id:\d+}', [UserController::class, 'show'])->name('users.show')->middleware('permission:users.view');
    $r->get('/users/{id:\d+}/edit', [UserController::class, 'edit'])->name('users.edit')->middleware('permission:users.manage');
    $r->put('/users/{id:\d+}', [UserController::class, 'update'])->name('users.update')->middleware('permission:users.manage');
    $r->post('/users/{id:\d+}/status', [UserController::class, 'status'])->name('users.status')->middleware('permission:users.manage');
    $r->post('/users/{id:\d+}/unlock', [UserController::class, 'unlock'])->name('users.unlock')->middleware('permission:users.manage');
    $r->post('/users/{id:\d+}/reset-password', [UserController::class, 'resetPassword'])->name('users.password')->middleware('permission:users.manage');
    $r->post('/users/{id:\d+}/reset-link', [UserController::class, 'resetLink'])->name('users.reset_link')->middleware('permission:users.manage');
    $r->post('/users/{id:\d+}/sign-out', [UserController::class, 'signOut'])->name('users.sign_out')->middleware('permission:users.manage');
    $r->get('/users/permissions', [UserController::class, 'permissions'])->name('permissions.index')->middleware('permission:users.view');
    $r->put('/users/permissions/{role:[a-z]+}', [UserController::class, 'updatePermissions'])->name('permissions.update')->middleware('permission:users.manage');
    $r->post('/users/permissions/restore', [UserController::class, 'restorePermissions'])->name('permissions.restore')->middleware('permission:users.manage');

    // System Settings (Admin full, Owner read-only)
    $r->get('/settings', [SettingsController::class, 'index'])->name('settings.index')->middleware('permission:settings.view');
    $r->put('/settings/{group:[a-z]+}', [SettingsController::class, 'update'])->name('settings.update')->middleware('permission:settings.manage');

    // Excel import (import.run; each kind of import also checks its own permission)
    $r->get('/imports', [ImportController::class, 'index'])->name('imports.index')->middleware('permission:import.run');
    $r->get('/imports/new', [ImportController::class, 'create'])->name('imports.create')->middleware('permission:import.run');
    $r->post('/imports', [ImportController::class, 'store'])->name('imports.store')->middleware('permission:import.run');
    $r->get('/imports/template/{type:[a-z_]+}.{format:csv|xlsx}', [ImportController::class, 'template'])->name('imports.template')->middleware('permission:import.run');
    $r->get('/imports/{id:\d+}', [ImportController::class, 'show'])->name('imports.show')->middleware('permission:import.run');
    $r->get('/imports/{id:\d+}/map', [ImportController::class, 'map'])->name('imports.map')->middleware('permission:import.run');
    $r->post('/imports/{id:\d+}/map', [ImportController::class, 'saveMap'])->name('imports.map.save')->middleware('permission:import.run');
    $r->get('/imports/{id:\d+}/preview', [ImportController::class, 'preview'])->name('imports.preview')->middleware('permission:import.run');
    $r->post('/imports/{id:\d+}/confirm', [ImportController::class, 'confirm'])->name('imports.confirm')->middleware('permission:import.run');
    $r->post('/imports/{id:\d+}/cancel', [ImportController::class, 'cancel'])->name('imports.cancel')->middleware('permission:import.run');

    // Products (Register / Edit Items)
    $r->get('/products', [ProductController::class, 'index'])->name('products.index')->middleware('permission:items.view');
    $r->get('/products/create', [ProductController::class, 'create'])->name('products.create')->middleware('permission:items.manage');
    $r->post('/products', [ProductController::class, 'store'])->name('products.store')->middleware('permission:items.manage');
    $r->get('/products/{id:\d+}', [ProductController::class, 'show'])->name('products.show')->middleware('permission:items.view');
    $r->get('/products/{id:\d+}/edit', [ProductController::class, 'edit'])->name('products.edit')->middleware('permission:items.manage');
    $r->put('/products/{id:\d+}', [ProductController::class, 'update'])->name('products.update')->middleware('permission:items.manage');
    $r->post('/products/{id:\d+}/status', [ProductController::class, 'status'])->name('products.status')->middleware('permission:items.manage');

    // Product categories
    $r->get('/categories', [CategoryController::class, 'index'])->name('categories.index')->middleware('permission:items.view');
    $r->post('/categories', [CategoryController::class, 'store'])->name('categories.store')->middleware('permission:items.manage');
    $r->get('/categories/{id:\d+}/edit', [CategoryController::class, 'edit'])->name('categories.edit')->middleware('permission:items.manage');
    $r->put('/categories/{id:\d+}', [CategoryController::class, 'update'])->name('categories.update')->middleware('permission:items.manage');
    $r->post('/categories/{id:\d+}/status', [CategoryController::class, 'status'])->name('categories.status')->middleware('permission:items.manage');

    // Suppliers
    $r->get('/suppliers', [SupplierController::class, 'index'])->name('suppliers.index')->middleware('permission:items.view');
    $r->get('/suppliers/create', [SupplierController::class, 'create'])->name('suppliers.create')->middleware('permission:items.manage');
    $r->post('/suppliers', [SupplierController::class, 'store'])->name('suppliers.store')->middleware('permission:items.manage');
    $r->get('/suppliers/{id:\d+}', [SupplierController::class, 'show'])->name('suppliers.show')->middleware('permission:items.view');
    $r->get('/suppliers/{id:\d+}/edit', [SupplierController::class, 'edit'])->name('suppliers.edit')->middleware('permission:items.manage');
    $r->put('/suppliers/{id:\d+}', [SupplierController::class, 'update'])->name('suppliers.update')->middleware('permission:items.manage');
    $r->post('/suppliers/{id:\d+}/status', [SupplierController::class, 'status'])->name('suppliers.status')->middleware('permission:items.manage');

    // Stock-in / purchases (record and reverse: Warehouse, Owner, Admin; pay suppliers: Finance, Owner, Admin)
    $r->get('/purchases', [PurchaseController::class, 'index'])->name('purchases.index')->middleware('permission:purchases.view');
    $r->get('/purchases/create', [PurchaseController::class, 'create'])->name('purchases.create')->middleware('permission:purchases.manage');
    $r->post('/purchases', [PurchaseController::class, 'store'])->name('purchases.store')->middleware('permission:purchases.manage');
    $r->get('/purchases/{id:\d+}', [PurchaseController::class, 'show'])->name('purchases.show')->middleware('permission:purchases.view');
    $r->post('/purchases/{id:\d+}/reverse', [PurchaseController::class, 'reverse'])->name('purchases.reverse')->middleware('permission:purchases.manage');
    $r->post('/purchases/{id:\d+}/payments', [PurchaseController::class, 'storePayment'])->name('purchases.payments.store')->middleware('permission:finance.manage');
    $r->post('/purchases/{id:\d+}/payments/{payment:\d+}/reverse', [PurchaseController::class, 'reversePayment'])->name('purchases.payments.reverse')->middleware('permission:finance.manage');

    // Reports and audit trail (view: reports.view or audit.view; export: Owner, Admin; each report also checks its own permission)
    $r->get('/reports', [ReportController::class, 'index'])->name('reports.index')->middleware('permission:reports.view,audit.view');
    $r->get('/reports/{report:[a-z-]+}', [ReportController::class, 'show'])->name('reports.show')->middleware('permission:reports.view,audit.view');
    $r->get('/reports/{report:[a-z-]+}/export', [ReportController::class, 'export'])->name('reports.export')->middleware('permission:reports.export');
    $r->get('/audit', [ReportController::class, 'audit'])->name('audit.index')->middleware('permission:audit.view');
    $r->get('/audit/export', [ReportController::class, 'auditExport'])->name('audit.export')->middleware('permission:audit.view', 'permission:reports.export');
    $r->get('/audit/{id:\d+}', [ReportController::class, 'auditShow'])->name('audit.show')->middleware('permission:audit.view');

    // Inventory (summary and history for all roles; adjustments Owner/Admin)
    $r->get('/inventory', [InventoryController::class, 'index'])->name('inventory.index')->middleware('permission:inventory.view');
    $r->get('/inventory/movements', [InventoryController::class, 'movements'])->name('inventory.movements')->middleware('permission:inventory.view');
    $r->get('/inventory/adjust', [InventoryController::class, 'adjustForm'])->name('inventory.adjust')->middleware('permission:inventory.adjust');
    $r->post('/inventory/adjust', [InventoryController::class, 'adjust'])->name('inventory.adjust.store')->middleware('permission:inventory.adjust');

    // Point of sale and sales history
    $r->get('/pos', [PosController::class, 'index'])->name('pos.index')->middleware('permission:sales.create');
    $r->post('/pos/checkout', [PosController::class, 'checkout'])->name('pos.checkout')->middleware('permission:sales.create');
    $r->get('/sales', [SaleController::class, 'index'])->name('sales.index')->middleware('permission:sales.view');
    $r->get('/sales/{id:\d+}', [SaleController::class, 'show'])->name('sales.show')->middleware('permission:sales.view');
    $r->get('/sales/{id:\d+}/receipt', [SaleController::class, 'receipt'])->name('sales.receipt')->middleware('permission:sales.view');
    $r->post('/sales/{id:\d+}/payments', [SaleController::class, 'storePayment'])->name('sales.payments.store')->middleware('permission:sales.create');
    $r->post('/sales/{id:\d+}/payments/{payment:\d+}/reverse', [SaleController::class, 'reversePayment'])->name('sales.payments.reverse')->middleware('permission:sales.void');
    $r->post('/sales/{id:\d+}/void', [SaleController::class, 'void'])->name('sales.void')->middleware('permission:sales.void');

    // Distributors
    $r->get('/distributors', [DistributorController::class, 'index'])->name('distributors.index')->middleware('permission:distributors.view');
    $r->get('/distributors/create', [DistributorController::class, 'create'])->name('distributors.create')->middleware('permission:distributors.manage');
    $r->post('/distributors', [DistributorController::class, 'store'])->name('distributors.store')->middleware('permission:distributors.manage');
    $r->get('/distributors/{id:\d+}', [DistributorController::class, 'show'])->name('distributors.show')->middleware('permission:distributors.view');
    $r->get('/distributors/{id:\d+}/edit', [DistributorController::class, 'edit'])->name('distributors.edit')->middleware('permission:distributors.manage');
    $r->put('/distributors/{id:\d+}', [DistributorController::class, 'update'])->name('distributors.update')->middleware('permission:distributors.manage');
    $r->post('/distributors/{id:\d+}/status', [DistributorController::class, 'status'])->name('distributors.status')->middleware('permission:distributors.manage');
    $r->post('/distributors/{id:\d+}/payments', [DistributorController::class, 'receivePayment'])->name('distributors.payments.store')->middleware('permission:distributors.view', 'permission:sales.create');
    $r->post('/distributors/{id:\d+}/payments/{payment:\d+}/reverse', [DistributorController::class, 'reversePayment'])->name('distributors.payments.reverse')->middleware('permission:distributors.view', 'permission:sales.void');

    // Expenses
    $r->get('/expenses', [ExpenseController::class, 'index'])->name('expenses.index')->middleware('permission:finance.view');
    $r->get('/expenses/create', [ExpenseController::class, 'create'])->name('expenses.create')->middleware('permission:finance.manage');
    $r->post('/expenses', [ExpenseController::class, 'store'])->name('expenses.store')->middleware('permission:finance.manage');
    $r->get('/expenses/summary', [ExpenseController::class, 'summary'])->name('expenses.summary')->middleware('permission:finance.view');
    $r->get('/expenses/categories', [ExpenseController::class, 'categories'])->name('expenses.categories')->middleware('permission:finance.view');
    $r->post('/expenses/categories', [ExpenseController::class, 'storeCategory'])->name('expenses.categories.store')->middleware('permission:finance.manage');
    $r->post('/expenses/categories/{id:\d+}/rename', [ExpenseController::class, 'renameCategory'])->name('expenses.categories.rename')->middleware('permission:finance.manage');
    $r->post('/expenses/categories/{id:\d+}/status', [ExpenseController::class, 'categoryStatus'])->name('expenses.categories.status')->middleware('permission:finance.manage');
    $r->get('/expenses/{id:\d+}', [ExpenseController::class, 'show'])->name('expenses.show')->middleware('permission:finance.view');
    $r->get('/expenses/{id:\d+}/edit', [ExpenseController::class, 'edit'])->name('expenses.edit')->middleware('permission:finance.manage');
    $r->put('/expenses/{id:\d+}', [ExpenseController::class, 'update'])->name('expenses.update')->middleware('permission:finance.manage');
    $r->get('/expenses/{id:\d+}/document', [ExpenseController::class, 'document'])->name('expenses.document')->middleware('permission:finance.view');
    $r->post('/expenses/{id:\d+}/document', [ExpenseController::class, 'attach'])->name('expenses.document.store')->middleware('permission:finance.manage');
    $r->post('/expenses/{id:\d+}/reverse', [ExpenseController::class, 'reverse'])->name('expenses.reverse')->middleware('permission:finance.manage');

    // Funds and company accounts
    $r->get('/funds', [FundsController::class, 'index'])->name('funds.index')->middleware('permission:finance.view');
    $r->get('/funds/transactions', [FundsController::class, 'transactions'])->name('funds.transactions')->middleware('permission:finance.view');
    $r->post('/funds/transactions/{id:\d+}/reverse', [FundsController::class, 'reverse'])->name('funds.reverse')->middleware('permission:finance.manage');
    $r->get('/funds/entry', [FundsController::class, 'entryForm'])->name('funds.entry')->middleware('permission:finance.manage');
    $r->post('/funds/entry', [FundsController::class, 'storeEntry'])->name('funds.entry.store')->middleware('permission:finance.manage');
    $r->get('/funds/transfer', [FundsController::class, 'transferForm'])->name('funds.transfer')->middleware('permission:finance.manage');
    $r->post('/funds/transfer', [FundsController::class, 'storeTransfer'])->name('funds.transfer.store')->middleware('permission:finance.manage');
    $r->get('/funds/supplier-deposits', [FundsController::class, 'depositForm'])->name('funds.deposit')->middleware('permission:finance.view');
    $r->post('/funds/supplier-deposits', [FundsController::class, 'storeDeposit'])->name('funds.deposit.store')->middleware('permission:finance.manage');
    $r->post('/funds/supplier-deposits/{id:\d+}/reverse', [FundsController::class, 'reverseDeposit'])->name('funds.deposit.reverse')->middleware('permission:finance.manage');
    $r->get('/funds/accounts', [FundsController::class, 'accounts'])->name('funds.accounts')->middleware('permission:finance.view');
    $r->post('/funds/accounts', [FundsController::class, 'storeAccount'])->name('funds.accounts.store')->middleware('permission:finance.manage');
    $r->get('/funds/accounts/{id:\d+}/edit', [FundsController::class, 'editAccount'])->name('funds.accounts.edit')->middleware('permission:finance.manage');
    $r->put('/funds/accounts/{id:\d+}', [FundsController::class, 'updateAccount'])->name('funds.accounts.update')->middleware('permission:finance.manage');
    $r->post('/funds/accounts/{id:\d+}/status', [FundsController::class, 'accountStatus'])->name('funds.accounts.status')->middleware('permission:finance.manage');
    $r->post('/funds/accounts/{id:\d+}/opening', [FundsController::class, 'openingBalance'])->name('funds.accounts.opening')->middleware('permission:finance.manage');
});
