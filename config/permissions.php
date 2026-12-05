<?php

declare(strict_types=1);

/*
 * The permission matrix from the project brief, as code.
 *
 * This file is the single source of truth:
 *   - "php bin/build-schema.php" generates database/seeders/01_roles_permissions.sql from it;
 *   - the RBAC tests (Phase 4) check every route against it;
 *   - tests/Integration/SchemaTest checks the seeded database matches it.
 *
 * Brief matrix                         | Warehouse | Finance   | Owner     | Admin
 * Inventory Summary (View Stock)       | Read-Only | Read-Only | Full      | Full
 * Register / Edit Items                | Yes       | Read-Only | Full      | Full
 * Stock-In / Purchase Entry            | Full      | Read-Only | Full      | Full
 * Create Sales Orders                  | No        | Full      | Full      | Full
 * Distributor Profit Visibility        | No        | Read-Only | Full      | Full
 * Expense & Funds Management           | No        | Full      | Full      | Full
 * Financial & Audit Reports            | No        | Read-Only | Full      | Full
 * User Management & System Settings    | No        | No        | Read-Only | Full
 *
 * How a level maps to permission codes (see 'modules' below):
 *   No        = none of the module's codes
 *   Read-Only = the module's "read" codes only
 *   Full/Yes  = "read" codes + every "manage" code
 *
 * Interpretations (Phase 0 plan, section 7; change here + "php bin/build-schema.php"):
 *   - stock adjustments are the "Full Access" part of Inventory Summary -> Owner/Admin only
 *   - exporting reports to Excel is the "Full Access" part of Financial & Audit Reports,
 *     so Finance (Read-Only) can view and print reports but not export them.
 *     To let Finance export, add 'reports.export' to its list below.
 *   - voiding a sale is restricted by a business rule (Q11 default): Owner/Admin only,
 *     even though Finance has Full Access to creating sales orders.
 */

return [
    'roles' => [
        'warehouse' => ['name' => 'Warehouse Staff', 'description' => 'Registers items and records stock-in. No access to money or profit.'],
        'finance'   => ['name' => 'Finance',         'description' => 'Sells, records expenses and funds, reads reports and distributor profit.'],
        'owner'     => ['name' => 'Owner',           'description' => 'Full business access; read-only on users and settings.'],
        'admin'     => ['name' => 'Admin',           'description' => 'Full access to every module, including users and settings.'],
    ],

    'permissions' => [
        'inventory.view'          => ['Inventory Summary',            'View stock levels, movements and alerts'],
        'inventory.adjust'        => ['Inventory Summary',            'Record stock adjustments and opening stock'],
        'items.view'              => ['Register / Edit Items',        'View products, categories and suppliers'],
        'items.manage'            => ['Register / Edit Items',        'Create and edit products, categories and suppliers'],
        'purchases.view'          => ['Stock-In / Purchase Entry',    'View purchases and supplier balances'],
        'purchases.manage'        => ['Stock-In / Purchase Entry',    'Record and reverse purchases (stock-in)'],
        'sales.view'              => ['Create Sales Orders',          'View sales orders and receipts'],
        'sales.create'            => ['Create Sales Orders',          'Use the POS and record payments'],
        'sales.void'              => ['Create Sales Orders',          'Void a completed sale (returns stock, reverses payments)'],
        'distributors.view'       => ['Distributor Profit Visibility', 'View distributors, balances and history'],
        'distributors.manage'     => ['Distributor Profit Visibility', 'Create and edit distributors'],
        'distributor_profit.view' => ['Distributor Profit Visibility', 'See cost, profit and margin per distributor'],
        'finance.view'            => ['Expense & Funds Management',   'View expenses, accounts and the funds ledger'],
        'finance.manage'          => ['Expense & Funds Management',   'Record expenses, funds movements and reversals'],
        'reports.view'            => ['Financial & Audit Reports',    'View sales, profit, stock and financial reports'],
        'reports.export'          => ['Financial & Audit Reports',    'Print and export reports to Excel'],
        'audit.view'              => ['Financial & Audit Reports',    'View the audit trail and user activity'],
        'users.view'              => ['User Management & Settings',   'View user accounts and login history'],
        'users.manage'            => ['User Management & Settings',   'Create, edit, deactivate users and reset passwords'],
        'settings.view'           => ['User Management & Settings',   'View system settings'],
        'settings.manage'         => ['User Management & Settings',   'Change system settings'],
        'import.run'              => ['Excel Import',                 'Import spreadsheets (limited to modules the role can manage)'],
    ],

    'matrix' => [
        'warehouse' => [
            'inventory.view',
            'items.view', 'items.manage',
            'purchases.view', 'purchases.manage',
            'import.run',
        ],
        'finance' => [
            'inventory.view',
            'items.view',
            'purchases.view',
            'sales.view', 'sales.create',
            'distributors.view', 'distributor_profit.view',
            'finance.view', 'finance.manage',
            'reports.view', 'audit.view',
        ],
        'owner' => [
            'inventory.view', 'inventory.adjust',
            'items.view', 'items.manage',
            'purchases.view', 'purchases.manage',
            'sales.view', 'sales.create', 'sales.void',
            'distributors.view', 'distributors.manage', 'distributor_profit.view',
            'finance.view', 'finance.manage',
            'reports.view', 'reports.export', 'audit.view',
            'users.view', 'settings.view',
            'import.run',
        ],
        'admin' => '*', // every permission
    ],

    /*
     * The eight rows of the brief's matrix. 'read' codes give Read-Only access,
     * 'manage' codes are what Full Access adds. 'extra' codes belong to the
     * module but are governed by a business rule rather than the level.
     */
    'modules' => [
        'inventory' => [
            'label' => 'Inventory Summary (View Stock)',
            'read' => ['inventory.view'],
            'manage' => ['inventory.adjust'],
        ],
        'items' => [
            'label' => 'Register / Edit Items',
            'read' => ['items.view'],
            'manage' => ['items.manage'],
        ],
        'purchases' => [
            'label' => 'Stock-In / Purchase Entry',
            'read' => ['purchases.view'],
            'manage' => ['purchases.manage'],
        ],
        'sales' => [
            'label' => 'Create Sales Orders',
            'read' => ['sales.view'],
            'manage' => ['sales.create'],
            'extra' => ['sales.void'],
        ],
        'distributor_profit' => [
            'label' => 'Distributor Profit Visibility',
            'read' => ['distributors.view', 'distributor_profit.view'],
            'manage' => ['distributors.manage'],
        ],
        'finance' => [
            'label' => 'Expense & Funds Management',
            'read' => ['finance.view'],
            'manage' => ['finance.manage'],
        ],
        'reports' => [
            'label' => 'Financial & Audit Reports',
            'read' => ['reports.view', 'audit.view'],
            'manage' => ['reports.export'],
        ],
        'admin' => [
            'label' => 'User Management & System Settings',
            'read' => ['users.view', 'settings.view'],
            'manage' => ['users.manage', 'settings.manage'],
        ],
    ],

    /*
     * Route policy, checked by tests/Integration/RouteGuardTest:
     * every named route must be listed here or carry a 'permission:' middleware.
     */
    'public_routes' => ['health', 'password.reset', 'password.reset.update'],
    'guest_routes' => [
        'login', 'login.attempt', 'password.forgot', 'password.forgot.send',
        'owner.login', 'owner.login.attempt', 'admin.login', 'admin.login.attempt',
    ],
    // Pages for exactly one role, guarded by 'role:<code>' after 'auth' (checked on the
    // server on every request; an Admin typing /owner gets 403, and the reverse).
    'role_routes' => ['owner.dashboard' => 'owner', 'admin.dashboard' => 'admin', 'business.switch' => 'owner,admin'],

    /*
     * Separate sign-in pages. Each accepts only its roles; the role is checked
     * on the server after the password, and the session remembers the portal,
     * so if an Admin later moves the account to another role the sign-in ends.
     */
    'portals' => [
        'staff' => ['label' => 'Staff sign-in', 'route' => 'login', 'home' => 'home', 'roles' => ['warehouse', 'finance']],
        'owner' => ['label' => 'Owner sign-in', 'route' => 'owner.login', 'home' => 'owner.dashboard', 'roles' => ['owner']],
        'admin' => ['label' => 'Admin sign-in', 'route' => 'admin.login', 'home' => 'admin.dashboard', 'roles' => ['admin']],
    ],
    // Pages every signed-in user may open, whatever their role (their own account).
    'signed_in_routes' => ['home', 'logout', 'account', 'account.activity', 'account.password', 'account.password.update', 'account.sessions.revoke'],
];
