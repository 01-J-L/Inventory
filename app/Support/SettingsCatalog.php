<?php

declare(strict_types=1);

namespace App\Support;

use App\Services\SaleService;
use DateTimeZone;

/**
 * Every system setting the Settings page shows: its label, how it is edited
 * and the values it accepts.
 *
 * A setting is editable only if the system actually uses it. Rules that are
 * built in (or waiting on an open question) are shown as fixed, with the
 * reason, rather than as a switch that would do nothing.
 */
final class SettingsCatalog
{
    public const GROUPS = [
        'company' => ['Company information', 'Printed on receipts, reports and exports.'],
        'receipt' => ['Receipts', 'What the printed receipt shows.'],
        'inventory' => ['Inventory', 'Defaults for products and stock.'],
        'sales' => ['Sales and purchases', 'Numbering, payment and discount rules.'],
        'security' => ['Security', 'Sign-in limits, session length and passwords.'],
    ];

    /**
     * kind: text | textarea | email | select | int | decimal | bool | methods | fixed
     *
     * @return array<string, array<string, mixed>>
     */
    public static function all(): array
    {
        return [
            // ---- Company
            'company.name' => ['group' => 'company', 'label' => 'Business name', 'kind' => 'text', 'max' => 120, 'required' => true],
            'company.address' => ['group' => 'company', 'label' => 'Business address', 'kind' => 'textarea', 'max' => 300],
            'company.phone' => ['group' => 'company', 'label' => 'Contact number', 'kind' => 'text', 'max' => 40, 'pattern' => '/^[0-9+()\-\s]*$/', 'pattern_msg' => 'Use digits, spaces, +, - and brackets only.'],
            'company.email' => ['group' => 'company', 'label' => 'Contact email', 'kind' => 'email', 'max' => 190],
            'company.tin' => ['group' => 'company', 'label' => 'TIN', 'kind' => 'text', 'max' => 20, 'pattern' => '/^(\d{3}-\d{3}-\d{3}(-\d{3,5})?)?$/', 'pattern_msg' => 'Use the format 123-456-789 or 123-456-789-000.', 'help' => 'BIR Taxpayer Identification Number, printed on receipts.'],
            'company.currency' => ['group' => 'company', 'label' => 'Currency code', 'kind' => 'text', 'max' => 3, 'required' => true, 'pattern' => '/^[A-Z]{3}$/', 'pattern_msg' => 'Three capital letters, e.g. PHP.', 'help' => 'Shown on exports. Amounts are not converted.'],
            'company.currency_symbol' => ['group' => 'company', 'label' => 'Currency symbol', 'kind' => 'text', 'max' => 4, 'required' => true, 'help' => 'Shown before every amount. Changing it does not convert any amount.'],
            'company.timezone' => ['group' => 'company', 'label' => 'Time zone', 'kind' => 'select', 'options' => self::timezones(), 'required' => true, 'help' => 'Used to show times and to decide which day a sale belongs to. Dates already recorded do not move.'],

            // ---- Receipt
            'receipt.header' => ['group' => 'receipt', 'label' => 'Text under the business name', 'kind' => 'textarea', 'max' => 200],
            'receipt.footer' => ['group' => 'receipt', 'label' => 'Text at the bottom', 'kind' => 'textarea', 'max' => 200],
            'receipt.paper_width_mm' => ['group' => 'receipt', 'label' => 'Paper width', 'kind' => 'select', 'options' => ['80' => '80 mm', '58' => '58 mm'], 'required' => true],
            'receipt.type' => ['group' => 'receipt', 'label' => 'Receipt type', 'kind' => 'fixed', 'display' => ['acknowledgement' => 'Acknowledgement receipt (not an official receipt)', 'sales_invoice' => 'Sales invoice'], 'reason' => 'Printing BIR sales invoices needs your answer to Q12 (VAT status and registered invoice format).'],
            'receipt.vat_registered' => ['group' => 'receipt', 'label' => 'VAT-registered', 'kind' => 'fixed', 'display' => ['1' => 'Yes', '0' => 'No'], 'reason' => 'VAT computation is not built until Q12 is answered.'],

            // ---- Inventory
            'inventory.default_reorder_level' => ['group' => 'inventory', 'label' => 'Default low-stock level', 'kind' => 'int', 'min' => 0, 'max' => 100000, 'required' => true, 'help' => 'Pre-filled on new products. Each product keeps its own level.'],
            'inventory.sku_prefix' => ['group' => 'inventory', 'label' => 'SKU prefix', 'kind' => 'text', 'max' => 10, 'required' => true, 'pattern' => '/^[A-Z0-9][A-Z0-9\-]{0,9}$/', 'pattern_msg' => 'Capital letters, digits and dashes, e.g. NGC-.', 'help' => 'For generated SKUs. Existing SKUs are not renamed.'],
            'inventory.costing_method' => ['group' => 'inventory', 'label' => 'Costing method', 'kind' => 'fixed', 'display' => ['weighted_average' => 'Moving weighted average', 'latest_cost' => 'Latest cost'], 'reason' => 'Profit already recorded depends on it, so it is fixed (Q6).'],

            // ---- Sales
            'sales.order_prefix' => ['group' => 'sales', 'label' => 'Sales order prefix', 'kind' => 'text', 'max' => 6, 'required' => true, 'pattern' => '/^[A-Z0-9]{1,6}$/', 'pattern_msg' => 'Up to 6 capital letters or digits.', 'help' => 'New orders: PREFIX-YYYYMMDD-0001.'],
            'sales.purchase_prefix' => ['group' => 'sales', 'label' => 'Purchase prefix', 'kind' => 'text', 'max' => 6, 'required' => true, 'pattern' => '/^[A-Z0-9]{1,6}$/', 'pattern_msg' => 'Up to 6 capital letters or digits.'],
            'sales.payment_methods' => ['group' => 'sales', 'label' => 'Accepted payment methods', 'kind' => 'methods', 'options' => SaleService::METHODS, 'help' => 'At least one. Past payments keep their method.'],
            'sales.allow_credit' => ['group' => 'sales', 'label' => 'Distributors may buy on credit', 'kind' => 'bool', 'help' => 'Only for distributors marked "credit allowed". Walk-in sales are always paid in full.'],
            'finance.allow_negative_balance' => ['group' => 'sales', 'label' => 'Accounts may go below zero', 'kind' => 'bool', 'help' => 'Off: an expense, supplier payment, withdrawal or transfer that would take a cash, bank or e-wallet account below zero is refused. Voids and reversals are never blocked.'],
            'sales.max_line_discount_pct' => ['group' => 'sales', 'label' => 'Highest line discount (%)', 'kind' => 'decimal', 'min' => 0, 'max' => 100, 'required' => true],
            'sales.walk_in_full_payment' => ['group' => 'sales', 'label' => 'Walk-in sales paid in full', 'kind' => 'fixed', 'display' => ['1' => 'Always', '0' => 'No'], 'reason' => 'Built in: a walk-in customer has no account to carry a balance.'],
            'sales.void_requires_reason' => ['group' => 'sales', 'label' => 'Voids need a reason', 'kind' => 'fixed', 'display' => ['1' => 'Always', '0' => 'No'], 'reason' => 'Built in, for the audit trail.'],

            // ---- Security
            'security.login_max_attempts' => ['group' => 'security', 'label' => 'Failed sign-ins before an account locks', 'kind' => 'int', 'min' => 3, 'max' => 20, 'required' => true],
            'security.lockout_minutes' => ['group' => 'security', 'label' => 'Lock length (minutes)', 'kind' => 'int', 'min' => 1, 'max' => 1440, 'required' => true],
            'security.ip_max_failures' => ['group' => 'security', 'label' => 'Failed sign-ins from one network address before it is blocked', 'kind' => 'int', 'min' => 5, 'max' => 1000, 'required' => true],
            'security.session_idle_minutes' => ['group' => 'security', 'label' => 'Sign out after idle (minutes)', 'kind' => 'int', 'min' => 5, 'max' => 720, 'required' => true],
            'security.password_min_length' => ['group' => 'security', 'label' => 'Minimum password length', 'kind' => 'int', 'min' => 8, 'max' => 64, 'required' => true, 'help' => 'Applies to new passwords. Never below 8.'],
            'security.reset_link_minutes' => ['group' => 'security', 'label' => 'Self-service reset link valid for (minutes)', 'kind' => 'int', 'min' => 5, 'max' => 1440, 'required' => true],
            'security.admin_reset_link_hours' => ['group' => 'security', 'label' => 'Admin-issued reset link valid for (hours)', 'kind' => 'int', 'min' => 1, 'max' => 168, 'required' => true],
        ];
    }

    /** Form field name for a key (PHP turns dots in field names into underscores). */
    public static function field(string $key): string
    {
        return str_replace('.', '__', $key);
    }

    /** @return array<string, string> */
    public static function timezones(): array
    {
        $ids = DateTimeZone::listIdentifiers();
        return array_combine($ids, $ids);
    }

    /**
     * Validates one submitted value; returns [stored value, null] or [null, error].
     *
     * @param array<string, mixed> $def
     * @return array{0: ?string, 1: ?string}
     */
    public static function clean(array $def, mixed $raw): array
    {
        $label = $def['label'];
        if ($def['kind'] === 'bool') {
            return [in_array($raw, ['1', 1, true, 'on'], true) ? '1' : '0', null];
        }
        if ($def['kind'] === 'methods') {
            $picked = array_values(array_intersect(array_keys($def['options']), is_array($raw) ? array_map('strval', $raw) : []));
            if ($picked === []) {
                return [null, 'Choose at least one payment method.'];
            }
            return [json_encode($picked, JSON_THROW_ON_ERROR), null];
        }
        if (!is_string($raw) && $raw !== null) {
            return [null, "{$label} is not valid."];
        }
        $v = trim((string) $raw);
        if ($v === '' && !empty($def['required'])) {
            return [null, "{$label} is required."];
        }
        if (mb_strlen($v) > (int) ($def['max'] ?? 1000)) {
            return [null, "{$label} must be at most {$def['max']} characters."];
        }
        switch ($def['kind']) {
            case 'email':
                if ($v !== '' && filter_var($v, FILTER_VALIDATE_EMAIL) === false) {
                    return [null, "{$label} must be a valid email address."];
                }
                return [strtolower($v), null];
            case 'select':
                if (!array_key_exists($v, $def['options'])) {
                    return [null, "Choose a valid {$label}."];
                }
                return [$v, null];
            case 'int':
                if (!preg_match('/^\d+$/', $v) || (int) $v < $def['min'] || (int) $v > $def['max']) {
                    return [null, "{$label} must be a whole number from {$def['min']} to {$def['max']}."];
                }
                return [(string) (int) $v, null];
            case 'decimal':
                if (!preg_match('/^\d+(\.\d{1,2})?$/', $v) || (float) $v < $def['min'] || (float) $v > $def['max']) {
                    return [null, "{$label} must be a number from {$def['min']} to {$def['max']} (up to 2 decimals)."];
                }
                return [$v, null];
            default:
                if (isset($def['pattern']) && !preg_match($def['pattern'], $v)) {
                    return [null, $def['pattern_msg'] ?? "{$label} is not valid."];
                }
                return [$v, null];
        }
    }
}
