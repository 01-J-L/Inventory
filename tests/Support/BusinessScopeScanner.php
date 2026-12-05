<?php

declare(strict_types=1);

namespace Tests\Support;

/**
 * Static check behind BusinessScopeTest: finds every SQL statement in the
 * application that reads or writes a business-owned table and reports the
 * ones that do not mention business_id.
 *
 * A "statement" is one PHP statement (up to the next ';') that contains SQL
 * text naming a business table after FROM / JOIN / INTO / UPDATE. The check
 * passes when that PHP statement, or the variables it interpolates that were
 * built earlier in the same function (e.g. $where[] = 'p.business_id = ?'),
 * mention business_id or call one of the scoping helpers.
 *
 * Statements that are scoped through a parent row instead (a child table
 * joined on a composite foreign key, a lookup by a primary key the same
 * function has already checked) are listed in ALLOW with the reason.
 */
final class BusinessScopeScanner
{
    public const TABLES = [
        'products', 'product_categories', 'suppliers', 'purchases', 'purchase_items', 'sales_orders',
        'sales_order_items', 'payments', 'distributors', 'distributor_inventory', 'distributor_inventory_movements',
        'distributor_sales', 'distributor_sale_items', 'distributor_sale_payments', 'expenses', 'expense_categories',
        'financial_accounts', 'funds_transactions', 'inventory_movements', 'supplier_payments',
        'product_cost_history', 'import_batches', 'import_rows', 'audit_logs', 'business_settings',
    ];

    /** @var list<string> methods of the file being scanned whose body applies the business scope */
    private static array $scopedHelpers = [];

    /** Words that count as scoping when they appear in the statement or the function. */
    private const MARKERS = ['business_id', 'BusinessContext::id()', '$bid', '$this->bid', 'scopeSql(', 'Scope::'];

    /**
     * @param list<string> $files
     * @return list<array{file: string, function: string, line: int, tables: list<string>, sql: string}>
     */
    public static function scan(array $files): array
    {
        $out = [];
        foreach ($files as $file) {
            $code = (string) file_get_contents($file);
            $functions = self::functions($code);
            self::$scopedHelpers = [];
            foreach ($functions as [$fname, , $fbody]) {
                if (self::mentionsScope($fbody)) {
                    self::$scopedHelpers[] = $fname;
                }
            }
            foreach ($functions as [$name, $startLine, $body]) {
                foreach (self::statements($body) as [$offsetLine, $stmt]) {
                    $tables = self::tablesIn($stmt);
                    if ($tables === []) {
                        continue;
                    }
                    if (self::mentionsScope($stmt) || self::scopedViaVariables($stmt, $body)) {
                        continue;
                    }
                    $out[] = ['file' => $file, 'function' => $name, 'line' => $startLine + $offsetLine,
                        'tables' => $tables, 'sql' => preg_replace('/\s+/', ' ', mb_substr($stmt, 0, 300))];
                }
            }
        }
        return $out;
    }

    private static function mentionsScope(string $text): bool
    {
        foreach (self::MARKERS as $m) {
            if (str_contains($text, $m)) {
                return true;
            }
        }
        return false;
    }

    /** {$where} / $sql built earlier in the function with business_id (followed through up to 3 assignments). */
    private static function scopedViaVariables(string $stmt, string $body, int $depth = 0): bool
    {
        if ($depth > 3 || !preg_match_all('/\{?\$(\w+)\}?/', $stmt, $m)) {
            return false;
        }
        foreach (array_unique($m[1]) as $var) {
            if (in_array($var, ['this', 'db', 'id', 'params'], true)) {
                continue;
            }
            $pattern = '/(?:\$' . preg_quote($var, '/') . '\s*(\[[^\]]*\])?|\[[^\]=;]*\$' . preg_quote($var, '/') . '\b[^\]=;]*\])\s*(\.=|=)[^;]*;/s';
            if (preg_match_all($pattern, $body, $assign)) {
                foreach ($assign[0] as $a) {
                    if (self::mentionsScope($a)) {
                        return true;
                    }
                    // [$w, $params] = $this->where($f): a helper of this class that adds business_id
                    if (preg_match_all('/\$this->(\w+)\(/', $a, $calls)) {
                        foreach ($calls[1] as $call) {
                            if (in_array($call, self::$scopedHelpers, true)) {
                                return true;
                            }
                        }
                    }
                    $rhs = preg_replace('/^\$' . preg_quote($var, '/') . '/', '', $a);
                    if (self::scopedViaVariables((string) $rhs, $body, $depth + 1)) {
                        return true;
                    }
                }
            }
        }
        return false;
    }

    /** @return list<string> business tables named in SQL position */
    public static function tablesIn(string $stmt): array
    {
        $found = [];
        $alt = implode('|', self::TABLES);
        if (preg_match_all('/\b(?:FROM|JOIN|INTO|UPDATE)\s+`?(' . $alt . ')`?\b/i', $stmt, $m)) {
            $found = array_values(array_unique(array_map('strtolower', $m[1])));
        }
        // $db->insert('table', [...]) and $db->update('table', ...)
        if (preg_match_all('/->(?:insert|update|insertIgnore)\(\s*\'(' . $alt . ')\'/', $stmt, $m2)) {
            $found = array_values(array_unique(array_merge($found, $m2[1])));
        }
        return $found;
    }

    /** @return list<array{0: string, 1: int, 2: string}> [name, start line, body] */
    private static function functions(string $code): array
    {
        $tokens = token_get_all($code);
        $out = [];
        $n = count($tokens);
        for ($i = 0; $i < $n; $i++) {
            if (!is_array($tokens[$i]) || $tokens[$i][0] !== T_FUNCTION) {
                continue;
            }
            $j = $i + 1;
            while ($j < $n && is_array($tokens[$j]) && $tokens[$j][0] === T_WHITESPACE) {
                $j++;
            }
            if (!is_array($tokens[$j]) || $tokens[$j][0] !== T_STRING) {
                continue; // closure: part of the enclosing function's body
            }
            $name = $tokens[$j][1];
            $line = $tokens[$j][2];
            while ($j < $n && $tokens[$j] !== '{' && $tokens[$j] !== ';') {
                $j++;
            }
            if ($j >= $n || $tokens[$j] === ';') {
                continue;
            }
            $depth = 0;
            $body = '';
            for ($k = $j; $k < $n; $k++) {
                $t = $tokens[$k];
                $text = is_array($t) ? $t[1] : $t;
                if ($text === '{' || (is_array($t) && in_array($t[0], [T_CURLY_OPEN, T_DOLLAR_OPEN_CURLY_BRACES], true))) {
                    $depth++;
                } elseif ($text === '}') {
                    $depth--;
                }
                $body .= $text;
                if ($depth === 0) {
                    break;
                }
            }
            $out[] = [$name, $line, $body];
            $i = $k;
        }
        return $out;
    }

    /** @return list<array{0: int, 1: string}> [line offset, statement text] */
    private static function statements(string $body): array
    {
        $tokens = token_get_all('<?php ' . $body);
        $out = [];
        $cur = '';
        $line = 0;
        $startLine = 0;
        $paren = 0;
        foreach ($tokens as $t) {
            $text = is_array($t) ? $t[1] : $t;
            if (is_array($t) && $t[0] === T_OPEN_TAG) {
                continue;
            }
            if ($cur === '' && trim($text) !== '') {
                $startLine = $line;
            }
            if ($text === '(') {
                $paren++;
            } elseif ($text === ')') {
                $paren--;
            }
            $cur .= $text;
            $line += substr_count($text, "\n");
            if (($text === ';' && $paren <= 0) || (($text === '{' || $text === '}') && $paren <= 0)) {
                if (trim($cur) !== '') {
                    $out[] = [$startLine, $cur];
                }
                $cur = '';
            }
        }
        if (trim($cur) !== '') {
            $out[] = [$startLine, $cur];
        }
        return $out;
    }
}
