<?php

declare(strict_types=1);

/*
 * Sidebar navigation.
 *
 * An item is shown only when BOTH are true:
 *   1. its route exists (modules appear automatically as their phase adds the route);
 *   2. the signed-in user's role holds at least one of its permissions
 *      ('*' = any signed-in user).
 * So there are never dead links or buttons a role cannot use. Hiding a link
 * is only for tidiness: the route's own 'permission:' middleware is what
 * actually blocks access.
 */
return [
    [
        'heading' => null,
        'items' => [
            ['label' => 'Dashboard', 'route' => 'home', 'icon' => 'home', 'permissions' => '*'],
            ['label' => 'Owner dashboard', 'route' => 'owner.dashboard', 'icon' => 'chart', 'permissions' => '*', 'roles' => ['owner']],
            ['label' => 'Admin dashboard', 'route' => 'admin.dashboard', 'icon' => 'shield', 'permissions' => '*', 'roles' => ['admin']],
        ],
    ],
    [
        'heading' => 'Sales',
        'items' => [
            ['label' => 'Point of sale', 'route' => 'pos.index', 'icon' => 'cart', 'permissions' => ['sales.create']],
            ['label' => 'Sales history', 'route' => 'sales.index', 'icon' => 'receipt', 'permissions' => ['sales.view']],
            ['label' => 'Distributors', 'route' => 'distributors.index', 'icon' => 'users', 'permissions' => ['distributors.view']],
        ],
    ],
    [
        'heading' => 'Finance',
        'items' => [
            ['label' => 'Expenses', 'route' => 'expenses.index', 'icon' => 'wallet', 'permissions' => ['finance.view']],
            ['label' => 'Funds', 'route' => 'funds.index', 'icon' => 'bank', 'permissions' => ['finance.view']],
        ],
    ],
    [
        'heading' => 'Inventory',
        'items' => [
            ['label' => 'Inventory summary', 'route' => 'inventory.index', 'icon' => 'layers', 'permissions' => ['inventory.view']],
            ['label' => 'Stock movements', 'route' => 'inventory.movements', 'icon' => 'list', 'permissions' => ['inventory.view']],
            ['label' => 'Products', 'route' => 'products.index', 'icon' => 'box', 'permissions' => ['items.view']],
            ['label' => 'Categories', 'route' => 'categories.index', 'icon' => 'tag', 'permissions' => ['items.view']],
            ['label' => 'Stock-in / Purchases', 'route' => 'purchases.index', 'icon' => 'truck', 'permissions' => ['purchases.view']],
            ['label' => 'Suppliers', 'route' => 'suppliers.index', 'icon' => 'building', 'permissions' => ['items.view']],
        ],
    ],
    [
        'heading' => 'Reports',
        'items' => [
            ['label' => 'Reports', 'route' => 'reports.index', 'icon' => 'chart', 'permissions' => ['reports.view']],
            ['label' => 'Audit trail', 'route' => 'audit.index', 'icon' => 'shield', 'permissions' => ['audit.view']],
        ],
    ],
    [
        'heading' => 'Administration',
        'items' => [
            ['label' => 'Users', 'route' => 'users.index', 'icon' => 'user-cog', 'permissions' => ['users.view']],
            ['label' => 'Settings', 'route' => 'settings.index', 'icon' => 'settings', 'permissions' => ['settings.view']],
            ['label' => 'Excel import', 'route' => 'imports.index', 'icon' => 'upload', 'permissions' => ['import.run']],
            ['label' => 'System check', 'route' => 'health', 'icon' => 'pulse', 'permissions' => ['settings.view']],
        ],
    ],
];
