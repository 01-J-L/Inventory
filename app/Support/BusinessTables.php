<?php

declare(strict_types=1);

namespace App\Support;

/**
 * The tables whose rows belong to one business (KMB or Naturganic). Each has a
 * business_id column (migration 0013); every query on them is limited to
 * BusinessContext::id(). Shared tables (users, roles, permissions,
 * system_settings, sessions) are not listed.
 */
final class BusinessTables
{
    public const OWNED = [
        'product_categories', 'suppliers', 'products', 'distributors', 'financial_accounts', 'expense_categories',
        'purchases', 'purchase_items', 'sales_orders', 'sales_order_items', 'payments', 'inventory_movements',
        'product_cost_history', 'distributor_inventory', 'distributor_inventory_movements', 'distributor_sales',
        'distributor_sale_items', 'distributor_sale_payments', 'expenses', 'funds_transactions', 'supplier_payments',
        'import_batches', 'import_rows',
    ];

    public static function owns(string $table): bool
    {
        return in_array($table, self::OWNED, true);
    }
}
