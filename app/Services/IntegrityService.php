<?php

declare(strict_types=1);

namespace App\Services;

use App\Core\Database;

/**
 * Read-only consistency checks over the whole database (Phase 14.4):
 * every stored total agrees with the records it summarises.
 *
 *   php bin/integrity.php        (also part of the System check page)
 *
 * Each check returns the ids of records that disagree, so a problem can be
 * found and explained. Nothing is ever corrected automatically.
 */
final class IntegrityService
{
    public function __construct(private Database $db)
    {
    }

    /** @return list<array{group: string, label: string, ok: bool, detail: string}> */
    public function run(): array
    {
        $out = [];
        foreach ($this->checks() as [$group, $label, $sql, $explain]) {
            $ids = array_column($this->db->fetchAll($sql . ' LIMIT 20'), 'id');
            $out[] = [
                'group' => $group,
                'label' => $label,
                'ok' => $ids === [],
                'detail' => $ids === [] ? $explain : 'Records that disagree: #' . implode(', #', $ids),
            ];
        }
        return $out;
    }

    /** @return list<array{0: string, 1: string, 2: string, 3: string}> group, label, SQL returning offending ids, what was verified */
    private function checks(): array
    {
        return [
            // ------------------------------------------------------------ stock
            ['Stock', 'Stock on hand equals the stock ledger',
                'SELECT p.id FROM products p LEFT JOIN (SELECT product_id, SUM(qty_change) q FROM inventory_movements GROUP BY product_id) m ON m.product_id = p.id
                  WHERE p.stock_qty <> COALESCE(m.q, 0)',
                'Every product\'s stock is exactly the sum of its stock-ins, sales, voids and adjustments.'],
            ['Stock', 'No negative stock',
                'SELECT id FROM products WHERE stock_qty < 0', 'No product is below zero.'],
            ['Stock', 'Running balance of every movement is right',
                'SELECT id FROM (SELECT id, balance_after, SUM(qty_change) OVER (PARTITION BY product_id ORDER BY id) AS running FROM inventory_movements) t
                  WHERE balance_after <> running',
                'Each ledger line shows the stock after it.'],
            ['Stock', 'Every sale line took its stock out exactly once',
                "SELECT i.id FROM sales_order_items i
                  WHERE (SELECT COALESCE(-SUM(m.qty_change), 0) FROM inventory_movements m
                          WHERE m.source_type = 'sales_order_items' AND m.source_id = i.id AND m.movement_type = 'sale') <> i.qty",
                'Sold quantities match the stock that left.'],
            ['Stock', 'Every voided sale returned its stock exactly once',
                "SELECT o.id FROM sales_orders o
                  WHERE (SELECT COALESCE(SUM(m.qty_change), 0) FROM inventory_movements m JOIN sales_order_items i ON i.id = m.source_id
                          WHERE m.source_type = 'sales_order_items' AND i.sales_order_id = o.id) <> IF(o.status = 'voided', 0,
                        -(SELECT SUM(i.qty) FROM sales_order_items i WHERE i.sales_order_id = o.id))",
                'Completed sales took their stock; voided ones put back exactly what was sold.'],
            ['Stock', 'Every stock-in line added its stock (and a reversal took it back)',
                "SELECT i.id FROM purchase_items i JOIN purchases p ON p.id = i.purchase_id
                  WHERE (SELECT COALESCE(SUM(m.qty_change), 0) FROM inventory_movements m WHERE m.source_type = 'purchase_items' AND m.source_id = i.id)
                        <> IF(p.status = 'reversed', 0, i.qty)",
                'Received quantities match the stock that came in.'],
            // ------------------------------------------------------------ sales
            ['Sales', 'Sale lines: total = qty × price − discount, profit = total − cost',
                'SELECT id FROM sales_order_items WHERE line_total <> ROUND(qty * unit_price - discount, 2) OR line_profit <> line_total - line_cost',
                'Every line adds up; cost and profit are frozen at the time of sale.'],
            ['Sales', 'Order totals = lines − order discount',
                'SELECT o.id FROM sales_orders o WHERE o.subtotal <> (SELECT SUM(i.line_total) FROM sales_order_items i WHERE i.sales_order_id = o.id)
                     OR o.total <> o.subtotal - o.order_discount',
                'Every order total adds up.'],
            ['Sales', 'Amount paid = posted payments, balance = total − paid',
                "SELECT o.id FROM sales_orders o
                  WHERE o.status <> 'voided' AND (o.amount_paid <> (SELECT COALESCE(SUM(p.amount), 0) FROM payments p WHERE p.sales_order_id = o.id AND p.status = 'posted')
                     OR o.balance_due <> o.total - o.amount_paid)",
                'What each sale shows as paid is exactly its payments.'],
            ['Sales', 'No sale is paid more than its total',
                "SELECT id FROM sales_orders WHERE status <> 'voided' AND amount_paid > total", 'No overpayment recorded.'],
            ['Sales', 'Order numbers are unique and one per form submission',
                'SELECT MIN(id) AS id FROM sales_orders GROUP BY order_number HAVING COUNT(*) > 1
                 UNION SELECT MIN(id) FROM sales_orders WHERE idempotency_key IS NOT NULL GROUP BY idempotency_key HAVING COUNT(*) > 1',
                'No sale was processed twice.'],
            // ------------------------------------------------------------ purchases
            ['Purchases', 'Purchase lines and totals add up',
                'SELECT p.id FROM purchases p WHERE p.subtotal <> (SELECT SUM(i.line_total) FROM purchase_items i WHERE i.purchase_id = p.id)
                     OR p.total <> p.subtotal - p.discount
                 UNION SELECT purchase_id FROM purchase_items WHERE line_total <> ROUND(qty * unit_cost - discount, 2)',
                'Every stock-in adds up.'],
            ['Purchases', 'Amount paid = posted supplier payments',
                "SELECT p.id FROM purchases p
                  WHERE p.status <> 'reversed' AND p.amount_paid <> (SELECT COALESCE(SUM(s.amount), 0) FROM supplier_payments s WHERE s.purchase_id = p.id AND s.status = 'posted')",
                'What each purchase shows as paid is exactly its payments.'],
            // ------------------------------------------------------------ money
            ['Funds', 'Every posted customer payment is in the funds ledger',
                "SELECT p.id FROM payments p WHERE p.status = 'posted' AND p.financial_account_id IS NOT NULL AND NOT EXISTS
                   (SELECT 1 FROM funds_transactions t WHERE t.source_type = 'payments' AND t.source_id = p.id AND t.direction = 'in' AND t.amount = p.amount)",
                'Money received is in an account.'],
            ['Funds', 'Every posted supplier payment is in the funds ledger',
                "SELECT s.id FROM supplier_payments s WHERE s.status = 'posted' AND s.financial_account_id IS NOT NULL AND NOT EXISTS
                   (SELECT 1 FROM funds_transactions t WHERE t.source_type = 'supplier_payments' AND t.source_id = s.id AND t.direction = 'out' AND t.amount = s.amount)",
                'Money paid out left an account.'],
            ['Funds', 'Every posted expense is in the funds ledger, once',
                "SELECT e.id FROM expenses e WHERE e.status = 'posted' AND (SELECT COUNT(*) FROM funds_transactions t
                   WHERE t.source_type = 'expenses' AND t.source_id = e.id AND t.txn_type = 'expense' AND t.direction = 'out' AND t.amount = e.amount) <> 1",
                'Expenses and the funds ledger agree.'],
            ['Funds', 'Every reversal cancels exactly one entry, for the same amount',
                'SELECT r.id FROM funds_transactions r LEFT JOIN funds_transactions o ON o.id = r.reverses_id
                  WHERE r.reverses_id IS NOT NULL AND (o.id IS NULL OR o.amount <> r.amount OR o.direction = r.direction OR o.financial_account_id <> r.financial_account_id)
                 UNION SELECT MIN(id) FROM funds_transactions WHERE reverses_id IS NOT NULL GROUP BY reverses_id HAVING COUNT(*) > 1',
                'Reversals put back exactly what they undo.'],
            ['Funds', 'No amount is zero or negative',
                'SELECT id FROM funds_transactions WHERE amount <= 0 UNION SELECT id FROM payments WHERE amount <= 0 UNION SELECT id FROM expenses WHERE amount <= 0',
                'Direction carries the sign; amounts are always positive.'],
            // ------------------------------------------------------------ audit
            ['Audit', 'Every sale, purchase and expense has its audit entry',
                "SELECT o.id FROM sales_orders o WHERE NOT EXISTS (SELECT 1 FROM audit_logs a WHERE a.entity_type = 'sales_orders' AND a.entity_id = o.id)
                 UNION SELECT p.id FROM purchases p WHERE NOT EXISTS (SELECT 1 FROM audit_logs a WHERE a.entity_type = 'purchases' AND a.entity_id = p.id)
                 UNION SELECT e.id FROM expenses e WHERE NOT EXISTS (SELECT 1 FROM audit_logs a WHERE a.entity_type = 'expenses' AND a.entity_id = e.id)",
                'Who recorded each transaction is known.'],
        ];
    }
}
