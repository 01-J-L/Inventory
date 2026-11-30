<?php

declare(strict_types=1);

namespace App\Services;

use App\Core\Database;
use App\Core\UploadValidator;
use App\Exceptions\ValidationException;
use App\Support\Money;
use App\Support\Spreadsheet\CsvReader;
use App\Support\Spreadsheet\SpreadsheetReader;
use App\Support\Spreadsheet\XlsxReader;
use App\Support\Spreadsheet\XlsxWriter;
use DateTimeImmutable;
use DomainException;
use RuntimeException;
use Throwable;

/**
 * Excel / CSV import (Phase 13).
 *
 *   upload  → choose sheet, header row and columns (mapping)
 *           → preview: every row checked, duplicates found, nothing saved
 *           → confirm: saved in ONE transaction, row results kept forever
 *
 * Permissions: the route needs import.run, and each kind of import needs
 * the permission that the same change needs on its own screen (products:
 * items.manage, opening stock: inventory.adjust, expenses: finance.manage …),
 * checked again when the import is confirmed.
 *
 * Records are created through the same services as the forms, so the same
 * validation, stock ledger and audit trail apply.
 */
final class ImportService
{
    public const MAX_ROWS = 5000;

    public const STATUSES = ['uploaded' => 'Uploaded', 'previewed' => 'Ready to confirm', 'imported' => 'Imported', 'failed' => 'Failed', 'cancelled' => 'Cancelled'];

    public function __construct(private Database $db, private ?\Closure $clock = null)
    {
    }

    // ------------------------------------------------------------------ definitions

    /**
     * Import types: label, permission, fields (label, required, header aliases), duplicate keys.
     *
     * @return array<string, array<string, mixed>>
     */
    public static function types(): array
    {
        return [
            'products' => [
                'label' => 'Products', 'permission' => 'items.manage', 'updates' => true,
                'help' => 'New products, or prices and details of existing ones. Matched by SKU, then barcode, then name. Stock is never changed here (use Opening stock).',
                'one_of' => ['name', 'sku', 'barcode'],
                'fields' => [
                    'name' => ['Product name', false, ['name', 'product', 'product name', 'item', 'item name', 'items', 'item names', 'description of item']],
                    'sku' => ['SKU', false, ['sku', 'code', 'item code', 'product code']],
                    'barcode' => ['Barcode', false, ['barcode', 'bar code', 'upc', 'ean']],
                    'category' => ['Category', false, ['category', 'product category', 'type']],
                    'unit' => ['Unit', false, ['unit', 'uom', 'unit of measure', 'unit of measurement']],
                    'cost_price' => ['Cost price', false, ['cost price', 'cost', 'cost of goods', 'unit cost', 'capital', 'cogs']],
                    'selling_price' => ['Selling price', false, ['retail price', 'selling price', 'price', 'srp', 'retail']],
                    'reorder_level' => ['Low-stock level', false, ['reorder level', 'minimum stock', 'min stock', 'reorder point', 'low stock level']],
                    'supplier' => ['Supplier', false, ['supplier', 'supplier name']],
                    'description' => ['Description', false, ['description', 'details', 'notes']],
                ],
            ],
            'suppliers' => [
                'label' => 'Suppliers', 'permission' => 'items.manage', 'updates' => true,
                'help' => 'Supplier names and contact details. Matched by name.',
                'fields' => [
                    'name' => ['Supplier name', true, ['supplier', 'supplier name', 'name', 'company']],
                    'contact_person' => ['Contact person', false, ['contact person', 'contact', 'contact name']],
                    'phone' => ['Phone', false, ['phone', 'mobile', 'contact number', 'telephone', 'cellphone']],
                    'email' => ['Email', false, ['email', 'e-mail', 'email address']],
                    'address' => ['Address', false, ['address', 'location']],
                    'notes' => ['Notes', false, ['notes', 'remarks', 'terms']],
                ],
            ],
            'distributors' => [
                'label' => 'Distributors', 'permission' => 'distributors.manage', 'updates' => true,
                'help' => 'Distributor names and contact details. Matched by name. Balances are not imported.',
                'fields' => [
                    'name' => ['Distributor name', true, ['distributor name', 'distributor', 'name', 'customer name', 'customer']],
                    'distributor_type' => ['Type (distributor / direct)', false, ['type', 'distributor type', 'channel']],
                    'contact_person' => ['Contact person', false, ['contact person', 'contact']],
                    'phone' => ['Phone', false, ['phone', 'mobile', 'contact number']],
                    'email' => ['Email', false, ['email', 'e-mail']],
                    'address' => ['Address', false, ['address', 'location', 'area']],
                    'credit_allowed' => ['May buy on credit (yes / no)', false, ['credit', 'credit allowed', 'on credit']],
                    'notes' => ['Notes', false, ['notes', 'remarks']],
                ],
            ],
            'opening_stock' => [
                'label' => 'Opening stock', 'permission' => 'inventory.adjust', 'updates' => false,
                'help' => 'First stock count of products that have no stock history yet. Changes stock and its value, so only the Owner and Admin may run it.',
                'fields' => [
                    'product' => ['Product (SKU, barcode or name)', true, ['sku', 'product', 'item', 'item name', 'item names', 'name', 'product name', 'code']],
                    'qty' => ['Quantity', true, ['qty', 'quantity', 'stock', 'stocks', 'count', 'on hand', 'available']],
                    'unit_cost' => ['Unit cost', false, ['unit cost', 'cost', 'cost price', 'capital']],
                ],
            ],
            'expenses' => [
                'label' => 'Expenses', 'permission' => 'finance.manage', 'updates' => false,
                'help' => 'Past expenses, each taken out of the account you choose. Same date, category, description and amount as an existing expense counts as a duplicate.',
                'fields' => [
                    'date' => ['Date', true, ['date', 'expense date']],
                    'category' => ['Category', true, ['category', 'expense category', 'type']],
                    'description' => ['Description', true, ['description', 'details', 'particulars', 'remarks']],
                    'amount' => ['Amount', true, ['amount', 'total', 'cost']],
                    'payment_method' => ['Payment method', false, ['payment method', 'method', 'mode of payment', 'paid by']],
                    'reference_no' => ['Reference no.', false, ['reference', 'reference no', 'ref', 'ref no', 'or no']],
                ],
            ],
        ];
    }

    /** @param list<string> $permissions @return array<string, array<string, mixed>> types this user may import */
    public static function allowedTypes(array $permissions): array
    {
        if (!in_array('import.run', $permissions, true)) {
            return [];
        }
        return array_filter(self::types(), static fn ($t) => in_array($t['permission'], $permissions, true));
    }

    /** @param list<string> $permissions */
    private function authorise(string $type, array $permissions): void
    {
        if (!isset(self::allowedTypes($permissions)[$type])) {
            throw new DomainException('You are not allowed to run this kind of import.');
        }
    }

    // ------------------------------------------------------------------ upload

    /**
     * @param array<string, mixed>|null $file $_FILES entry
     * @param list<string> $permissions of the uploading user
     */
    public function upload(string $type, ?array $file, int $actorId, array $permissions): int
    {
        $this->authorise($type, $permissions);
        $uploader = UploadValidator::profile('spreadsheet');
        if (($error = $uploader->validate($file)) !== null) {
            throw new ValidationException(['file' => [$error]]);
        }
        try {
            $stored = $uploader->store($file, 'imports');
        } catch (RuntimeException $e) {
            throw new ValidationException(['file' => [$e->getMessage()]]);
        }
        $abs = storage_path('private_uploads/' . $stored['path']);
        try {
            $reader = SpreadsheetReader::open($abs, pathinfo($stored['path'], PATHINFO_EXTENSION));
            $reader->sheetNames();
        } catch (Throwable $e) {
            @unlink($abs);
            throw new ValidationException(['file' => ['The file could not be read as a spreadsheet: ' . $e->getMessage()]]);
        }
        return $this->db->transaction(function (Database $db) use ($type, $stored, $actorId): int {
            $id = $db->insert('import_batches', [
                'entity' => $type, 'file_name' => $stored['original_name'], 'stored_path' => $stored['path'],
                'file_hash' => $stored['sha256'], 'status' => 'uploaded', 'created_by' => $actorId, 'created_at' => $this->nowUtc(),
            ]);
            AuditService::log('import.uploaded', 'import_batches', $id, null,
                ['type' => $type, 'file' => $stored['original_name'], 'sha256' => $stored['sha256'], 'bytes' => $stored['size']], $db, $actorId);
            return $id;
        });
    }

    // ------------------------------------------------------------------ batches

    /** @return array<string, mixed>|null */
    public function find(int $id): ?array
    {
        $b = $this->db->fetch(
            'SELECT b.*, u.full_name AS created_by_name, c.full_name AS completed_by_name
               FROM import_batches b JOIN users u ON u.id = b.created_by LEFT JOIN users c ON c.id = b.completed_by
              WHERE b.id = ?',
            [$id]
        );
        if ($b !== null) {
            $b['settings'] = json_decode((string) ($b['settings_json'] ?? ''), true) ?: [];
        }
        return $b;
    }

    /**
     * @param list<string> $types visible types
     * @param array{type?: string, status?: string} $f
     * @return array{data: list<array<string, mixed>>, total: int, page: int, per_page: int, last_page: int}
     */
    public function history(array $types, array $f, int $page = 1, int $perPage = 20): array
    {
        if ($types === []) {
            return ['data' => [], 'total' => 0, 'page' => 1, 'per_page' => $perPage, 'last_page' => 1];
        }
        $where = ['b.entity IN (' . implode(',', array_fill(0, count($types), '?')) . ')'];
        $params = $types;
        if (!empty($f['type']) && in_array($f['type'], $types, true)) {
            $where[] = 'b.entity = ?';
            $params[] = $f['type'];
        }
        if (!empty($f['status']) && isset(self::STATUSES[$f['status']])) {
            $where[] = 'b.status = ?';
            $params[] = $f['status'];
        }
        $sql = implode(' AND ', $where);
        $total = (int) $this->db->fetchValue("SELECT COUNT(*) FROM import_batches b WHERE {$sql}", $params);
        $last = max(1, (int) ceil($total / $perPage));
        $page = min(max(1, $page), $last);
        $off = ($page - 1) * $perPage;
        $rows = $this->db->fetchAll(
            "SELECT b.*, u.full_name AS created_by_name FROM import_batches b JOIN users u ON u.id = b.created_by
              WHERE {$sql} ORDER BY b.id DESC LIMIT {$perPage} OFFSET {$off}",
            $params
        );
        return ['data' => $rows, 'total' => $total, 'page' => $page, 'per_page' => $perPage, 'last_page' => $last];
    }

    /** @return array{data: list<array<string, mixed>>, total: int, page: int, per_page: int, last_page: int} */
    public function results(int $batchId, string $result = '', int $page = 1, int $perPage = 50): array
    {
        $where = 'import_batch_id = ?';
        $params = [$batchId];
        if (in_array($result, ['inserted', 'updated', 'skipped', 'error'], true)) {
            $where .= ' AND result = ?';
            $params[] = $result;
        }
        $total = (int) $this->db->fetchValue("SELECT COUNT(*) FROM import_rows WHERE {$where}", $params);
        $last = max(1, (int) ceil($total / $perPage));
        $page = min(max(1, $page), $last);
        $off = ($page - 1) * $perPage;
        $rows = $this->db->fetchAll("SELECT * FROM import_rows WHERE {$where} ORDER BY row_no LIMIT {$perPage} OFFSET {$off}", $params);
        return ['data' => $rows, 'total' => $total, 'page' => $page, 'per_page' => $perPage, 'last_page' => $last];
    }

    /** Earlier completed imports of the very same file and type. @return list<array<string, mixed>> */
    public function sameFileImports(array $batch): array
    {
        return $this->db->fetchAll(
            "SELECT b.id, b.completed_at, u.full_name FROM import_batches b LEFT JOIN users u ON u.id = b.completed_by
              WHERE b.file_hash = ? AND b.entity = ? AND b.status = 'imported' AND b.id <> ? ORDER BY b.id",
            [$batch['file_hash'], $batch['entity'], $batch['id']]
        );
    }

    private function reader(array $batch): CsvReader|XlsxReader|\App\Support\Spreadsheet\PhpSpreadsheetReader
    {
        if (!preg_match('#^imports/\d{4}/\d{2}/[0-9a-f]{32}\.(xlsx|csv)$#', (string) $batch['stored_path'])) {
            throw new DomainException('The uploaded file is no longer on the server. Upload it again.');   // only paths upload() wrote
        }
        $path = storage_path('private_uploads/' . $batch['stored_path']);
        if (!is_file($path)) {
            throw new DomainException('The uploaded file is no longer on the server. Upload it again.');
        }
        if (!hash_equals((string) $batch['file_hash'], (string) hash_file('sha256', $path))) {
            throw new DomainException('The uploaded file changed on the server since it was uploaded. Upload it again.');
        }
        return SpreadsheetReader::open($path, pathinfo((string) $batch['stored_path'], PATHINFO_EXTENSION));
    }

    // ------------------------------------------------------------------ mapping

    private static function norm(mixed $s): string
    {
        return trim((string) preg_replace('/[^a-z0-9]+/', ' ', strtolower(trim((string) $s))));
    }

    /**
     * Sheets, the chosen sheet, its header row and columns, and a suggested mapping.
     *
     * @return array{sheets: list<string>, hidden: list<string>, sheet: string, header_row: int, columns: array<int, string>, mapping: array<string, int|null>, sample: array<int, array<int, mixed>>}
     */
    public function layout(array $batch, ?string $sheet = null, ?int $headerRow = null): array
    {
        $type = self::types()[$batch['entity']] ?? throw new DomainException('Unknown import type.');
        $reader = $this->reader($batch);
        $sheets = $reader->sheetNames();
        $hidden = $reader->hiddenSheets();
        $saved = $batch['settings'] ?? [];
        // Best sheet: the saved one, the requested one, else the visible sheet whose headers match the most fields.
        $scores = [];
        foreach ($sheets as $s) {
            [$row, $score] = $this->detectHeader($reader->rows($s, 40), $type);
            $scores[$s] = [$row, $score - (in_array($s, $hidden, true) ? 0.5 : 0)];
        }
        if ($sheet === null || !in_array($sheet, $sheets, true)) {
            $sheet = isset($saved['sheet']) && in_array($saved['sheet'], $sheets, true) ? $saved['sheet'] : null;
            if ($sheet === null) {
                uasort($scores, static fn ($a, $b) => $b[1] <=> $a[1]);
                $sheet = (string) array_key_first($scores);
            }
        }
        $top = $reader->rows($sheet, 60);
        if ($headerRow === null || $headerRow < 1) {
            $headerRow = ($saved['sheet'] ?? null) === $sheet && !empty($saved['header_row']) ? (int) $saved['header_row'] : ($scores[$sheet][0] ?: (int) (array_key_first($top) ?? 1));
        }
        $header = $top[$headerRow] ?? [];
        $columns = [];
        $maxCol = 0;
        foreach ($top as $n => $cells) {
            if ($n >= $headerRow && $cells !== []) {
                $maxCol = max($maxCol, max(array_keys($cells)));
            }
        }
        for ($c = 0; $c <= $maxCol; $c++) {
            $label = isset($header[$c]) ? trim((string) $header[$c]) : '';
            $columns[$c] = XlsxReader::columnLetter($c) . ($label !== '' ? ' — ' . mb_substr($label, 0, 40) : '');
        }
        $mapping = [];
        $used = [];
        foreach ($type['fields'] as $field => [, , $aliases]) {
            $mapping[$field] = null;
            if (($saved['sheet'] ?? null) === $sheet && (int) ($saved['header_row'] ?? 0) === $headerRow && array_key_exists($field, $saved['mapping'] ?? [])) {
                $mapping[$field] = $saved['mapping'][$field];
                continue;
            }
            foreach ($aliases as $alias) {
                foreach ($header as $c => $label) {
                    if (!isset($used[$c]) && self::norm($label) === self::norm($alias)) {
                        $mapping[$field] = $c;
                        $used[$c] = true;
                        break 2;
                    }
                }
            }
        }
        $sample = array_slice(array_filter($top, static fn ($n) => $n > $headerRow, ARRAY_FILTER_USE_KEY), 0, 5, true);
        return ['sheets' => $sheets, 'hidden' => $hidden, 'sheet' => $sheet, 'header_row' => $headerRow, 'columns' => $columns, 'mapping' => $mapping, 'sample' => $sample];
    }

    /** @return array{0: int, 1: float} header row number and how many fields it matched */
    private function detectHeader(array $rows, array $type): array
    {
        $aliases = [];
        foreach ($type['fields'] as $field => [, $required, $list]) {
            foreach ($list as $a) {
                $aliases[self::norm($a)] = $field;
            }
        }
        // One-word everyday titles ("Name", "Date", "Remarks") count half: they appear on many sheets.
        $generic = ['name', 'notes', 'remarks', 'type', 'description', 'details', 'date', 'total', 'cost', 'price', 'code', 'contact', 'address', 'location', 'email', 'phone', 'item', 'product', 'customer', 'company', 'count', 'stock', 'stocks', 'available'];
        $best = [0, 0.0];
        foreach ($rows as $n => $cells) {
            $fields = [];
            foreach ($cells as $v) {
                $key = is_string($v) ? self::norm($v) : '';
                if ($key !== '' && isset($aliases[$key])) {
                    $fields[$aliases[$key]] = max($fields[$aliases[$key]] ?? 0, in_array($key, $generic, true) ? 0.5 : 1.0);
                }
            }
            $score = array_sum($fields);
            foreach ($type['fields'] as $field => [, $required]) {
                if (($required || in_array($field, $type['one_of'] ?? [], true)) && isset($fields[$field])) {
                    $score += 0.25;
                }
            }
            if ($score > $best[1]) {
                $best = [(int) $n, (float) $score];
            }
        }
        return $best;
    }

    /**
     * Saves the sheet, header row, column mapping and options, ready for preview.
     *
     * @param array<string, mixed> $input
     * @param list<string> $permissions
     */
    public function saveMapping(int $batchId, array $input, int $actorId, array $permissions): void
    {
        $batch = $this->find($batchId) ?? throw new DomainException('Import not found.');
        $this->authorise($batch['entity'], $permissions);
        if (!in_array($batch['status'], ['uploaded', 'previewed'], true)) {
            throw new DomainException('This import is already ' . strtolower(self::STATUSES[$batch['status']]) . '.');
        }
        $type = self::types()[$batch['entity']];
        $layout = $this->layout($batch, (string) ($input['sheet'] ?? ''), (int) ($input['header_row'] ?? 0));
        $errors = [];
        $mapping = [];
        $map = is_array($input['map'] ?? null) ? $input['map'] : [];
        $taken = [];
        foreach ($type['fields'] as $field => [$label, $required]) {
            $v = $map[$field] ?? '';
            if ($v === '' || $v === null) {
                if ($required) {
                    $errors['map_' . $field][] = "Choose the column that holds {$label}.";
                }
                $mapping[$field] = null;
                continue;
            }
            if (!ctype_digit((string) $v) || !isset($layout['columns'][(int) $v])) {
                $errors['map_' . $field][] = 'Choose a column from the list.';
                continue;
            }
            if (isset($taken[(int) $v])) {
                $errors['map_' . $field][] = 'This column is already used for ' . $taken[(int) $v] . '.';
                continue;
            }
            $taken[(int) $v] = $label;
            $mapping[$field] = (int) $v;
        }
        if (isset($type['one_of']) && count(array_filter(array_intersect_key($mapping, array_flip($type['one_of'])), static fn ($c) => $c !== null)) === 0) {
            $errors['map_' . $type['one_of'][0]][] = 'Choose the column with the product name (or the SKU or barcode, to update existing products).';
        }
        $options = ['duplicates' => ($input['duplicates'] ?? 'skip') === 'update' && $type['updates'] ? 'update' : 'skip'];
        if ($batch['entity'] === 'products') {
            $options['activate'] = in_array($input['activate'] ?? '', ['1', 'on'], true);
        }
        if ($batch['entity'] === 'expenses') {
            $acct = (string) ($input['financial_account_id'] ?? '');
            if (!ctype_digit($acct) || (string) $this->db->fetchValue('SELECT is_active FROM financial_accounts WHERE id = ?', [(int) $acct]) !== '1') {
                $errors['financial_account_id'][] = 'Choose the account the expenses were paid from.';
            } else {
                $options['financial_account_id'] = (int) $acct;
            }
        }
        if ($errors !== []) {
            throw new ValidationException($errors, $input);
        }
        $settings = ['sheet' => $layout['sheet'], 'header_row' => $layout['header_row'], 'mapping' => $mapping, 'options' => $options];
        $this->db->transaction(function (Database $db) use ($batchId, $settings, $actorId): void {
            $db->execute("UPDATE import_batches SET settings_json = ?, status = 'previewed' WHERE id = ? AND status IN ('uploaded', 'previewed')",
                [json_encode($settings, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE), $batchId]);
            AuditService::log('import.mapped', 'import_batches', $batchId, null, $settings, $db, $actorId);
        });
    }

    // ------------------------------------------------------------------ preview / analysis

    /**
     * Reads and checks every row without saving anything.
     *
     * @return array{rows: list<array<string, mixed>>, counts: array<string, int>, ignored: int, truncated: bool}
     */
    public function analyse(array $batch): array
    {
        $settings = $batch['settings'] ?? [];
        if (empty($settings['mapping'])) {
            throw new DomainException('Choose the columns first.');
        }
        $type = $batch['entity'];
        $reader = $this->reader($batch);
        $all = $reader->rows($settings['sheet'], self::MAX_ROWS + (int) $settings['header_row'] + 1);
        $ctx = new ImportContext($this->db, $settings['options'] ?? [], (int) ($batch['created_by'] ?? 0));
        $out = [];
        $counts = ['new' => 0, 'update' => 0, 'duplicate' => 0, 'unchanged' => 0, 'error' => 0];
        $ignored = 0;
        $truncated = false;
        foreach ($all as $rowNo => $cells) {
            if ($rowNo <= (int) $settings['header_row']) {
                continue;
            }
            $values = [];
            foreach ($settings['mapping'] as $field => $col) {
                $v = $col === null ? null : ($cells[(int) $col] ?? null);
                $values[$field] = is_string($v) ? trim($v) : $v;
            }
            if (count(array_filter($values, static fn ($v) => $v !== null && $v !== '')) === 0) {
                $ignored++;
                continue;
            }
            if (count($out) >= self::MAX_ROWS) {
                $truncated = true;
                break;
            }
            $r = $this->check($type, $values, $ctx, (int) $rowNo);
            $r['row_no'] = (int) $rowNo;
            $r['values'] = $values;
            $counts[$r['status']]++;
            $out[] = $r;
        }
        return ['rows' => $out, 'counts' => $counts, 'ignored' => $ignored, 'truncated' => $truncated];
    }

    /**
     * Checks one row. status: new | update | duplicate (skipped) | unchanged | error.
     *
     * @param array<string, mixed> $v
     * @return array{status: string, messages: list<string>, match_id: ?int, data: array<string, mixed>}
     */
    private function check(string $type, array $v, ImportContext $ctx, int $rowNo): array
    {
        $res = static fn (string $status, array $messages = [], ?int $match = null, array $data = []): array =>
            ['status' => $status, 'messages' => $messages, 'match_id' => $match, 'data' => $data];
        try {
            return match ($type) {
                'products' => $this->checkProduct($v, $ctx, $rowNo, $res),
                'suppliers' => $this->checkParty('suppliers', $v, $ctx, $rowNo, $res),
                'distributors' => $this->checkParty('distributors', $v, $ctx, $rowNo, $res),
                'opening_stock' => $this->checkOpening($v, $ctx, $rowNo, $res),
                'expenses' => $this->checkExpense($v, $ctx, $rowNo, $res),
            };
        } catch (ValidationException $e) {
            return $res('error', array_values(array_unique(array_merge(...array_values($e->errors())))));
        }
    }

    private function checkProduct(array $v, ImportContext $ctx, int $rowNo, \Closure $res): array
    {
        $errors = [];
        $name = self::text($v['name'] ?? null);
        $sku = self::text($v['sku'] ?? null);
        $barcode = self::text($v['barcode'] ?? null);
        $cost = self::money($v['cost_price'] ?? null, 'Cost price', $errors);
        $price = self::money($v['selling_price'] ?? null, 'Selling price', $errors);
        $reorder = self::integer($v['reorder_level'] ?? null, 'Low-stock level', $errors);
        if ($name === null && $sku === null && $barcode === null) {
            $errors[] = 'Product name is empty.';
        }
        foreach (['sku' => $sku, 'barcode' => $barcode, 'name' => $name] as $k => $key) {
            if ($key !== null && ($seen = $ctx->seen('products.' . $k, $key, $rowNo)) !== null) {
                $errors[] = "Same {$k} as row {$seen} of this file.";
            }
        }
        $categoryId = null;
        $newCategory = null;
        if (($cat = self::text($v['category'] ?? null)) !== null) {
            $categoryId = $ctx->productCategory($cat);
            if ($categoryId === null) {
                $newCategory = $cat;
            }
        }
        $supplierId = null;
        if (($sup = self::text($v['supplier'] ?? null)) !== null) {
            $supplierId = $ctx->supplier($sup);
            if ($supplierId === null) {
                $errors[] = "Supplier \"{$sup}\" is not registered (or inactive). Import or add suppliers first.";
            }
        }
        if ($errors !== []) {
            return $res('error', $errors);
        }
        // Existing product: SKU first, then barcode, then name.
        $match = null;
        foreach (['sku' => $sku, 'barcode' => $barcode, 'name' => $name] as $col => $key) {
            if ($key !== null && ($match = $ctx->productBy($col, $key)) !== null) {
                break;
            }
        }
        $given = array_filter([
            'sku' => $sku, 'barcode' => $barcode, 'name' => $name, 'description' => self::text($v['description'] ?? null),
            'category_id' => $categoryId, 'supplier_id' => $supplierId, 'unit' => self::text($v['unit'] ?? null),
            'cost_price' => $cost, 'selling_price' => $price, 'reorder_level' => $reorder,
        ], static fn ($x) => $x !== null);
        $notes = $newCategory !== null ? ["New category \"{$newCategory}\" will be created."] : [];
        $products = new ProductService($this->db);

        if ($match !== null) {
            if (($ctx->options['duplicates'] ?? 'skip') !== 'update') {
                return $res('duplicate', ['Already registered as "' . $match['name'] . '" (' . $match['sku'] . '). Skipped.'], (int) $match['id']);
            }
            $merged = array_intersect_key($match, array_flip(ProductService::EDITABLE));
            $changes = [];
            foreach ($given as $k => $val) {
                if ((string) ($merged[$k] ?? '') !== (string) $val) {
                    $changes[] = ProductService::labels()[$k] ?? $k;
                    $merged[$k] = $val;
                }
            }
            if ($changes === [] && $newCategory === null) {
                return $res('unchanged', ['Already up to date.'], (int) $match['id']);
            }
            $check = $merged;
            if ($newCategory !== null) {
                $check['category_id'] = null;
            }
            $products->validate(array_map(static fn ($x) => $x === null ? '' : (string) $x, $check), (int) $match['id']);
            return $res('update', array_merge(['Will update ' . implode(', ', $changes ?: ['Category']) . '.'], $notes), (int) $match['id'],
                ['fields' => $merged, 'new_category' => $newCategory]);
        }

        if ($name === null) {
            return $res('error', ['No product has this SKU or barcode, and a new product needs a name.']);
        }
        $complete = isset($given['unit'], $given['cost_price'], $given['selling_price']);
        $data = $given + ['reorder_level' => SettingsService::int('inventory.default_reorder_level', 10)];
        $data['status'] = !empty($ctx->options['activate']) && $complete ? 'active' : 'draft';
        $check = $data;
        unset($check['category_id']);
        if ($categoryId !== null) {
            $check['category_id'] = $categoryId;
        }
        $products->validate(array_map(static fn ($x) => (string) $x, $check));
        if ($data['status'] === 'draft') {
            $notes[] = $complete ? 'Saved as draft (tick "make complete products sellable" to activate).' : 'Saved as draft until it has a unit, cost and selling price.';
        }
        return $res('new', $notes, null, ['fields' => $data, 'new_category' => $newCategory]);
    }

    /** Suppliers and distributors: matched by name. */
    private function checkParty(string $table, array $v, ImportContext $ctx, int $rowNo, \Closure $res): array
    {
        $errors = [];
        $name = self::text($v['name'] ?? null);
        if ($name === null) {
            return $res('error', ['Name is empty.']);
        }
        if (($seen = $ctx->seen($table, $name, $rowNo)) !== null) {
            return $res('error', ["Same name as row {$seen} of this file."]);
        }
        $fields = $table === 'suppliers' ? SupplierService::FIELDS : DistributorService::FIELDS;
        $given = [];
        foreach ($fields as $f) {
            if ($f === 'credit_allowed') {
                if (self::text($v[$f] ?? null) !== null) {
                    $b = self::boolean($v[$f]);
                    if ($b === null) {
                        $errors[] = 'Credit must be yes or no.';
                    } else {
                        $given[$f] = $b ? '1' : '0';
                    }
                }
                continue;
            }
            if ($f === 'distributor_type') {
                if (($t = self::text($v[$f] ?? null)) !== null) {
                    $t = strtolower($t);
                    $given[$f] = match (true) {
                        in_array($t, ['distributor', 'reseller', 'dealer'], true) => 'distributor',
                        in_array($t, ['direct', 'company', 'own', 'naturganic'], true) => 'direct',
                        default => null,
                    };
                    if ($given[$f] === null) {
                        unset($given[$f]);
                        $errors[] = 'Type must be "distributor" or "direct".';
                    }
                }
                continue;
            }
            $val = self::text($v[$f] ?? null);
            if ($val !== null) {
                $given[$f] = $val;
            }
        }
        $given['name'] = $name;
        if ($errors !== []) {
            return $res('error', $errors);
        }
        $match = $ctx->partyByName($table, $name);
        if ($match !== null) {
            if (($ctx->options['duplicates'] ?? 'skip') !== 'update') {
                return $res('duplicate', ['Already registered. Skipped.'], (int) $match['id']);
            }
            $merged = array_intersect_key($match, array_flip($fields));
            $changes = [];
            foreach ($given as $k => $val) {
                if ((string) ($merged[$k] ?? '') !== (string) $val) {
                    $changes[] = str_replace('_', ' ', $k);
                    $merged[$k] = $val;
                }
            }
            if ($changes === []) {
                return $res('unchanged', ['Already up to date.'], (int) $match['id']);
            }
            $this->validateParty($table, $merged, (int) $match['id'], $ctx->actorId);
            return $res('update', ['Will update ' . implode(', ', $changes) . '.'], (int) $match['id'], ['fields' => $merged]);
        }
        $data = $given + ($table === 'distributors' ? ['distributor_type' => 'distributor', 'credit_allowed' => '0'] : []);
        $this->validateParty($table, $data, null, $ctx->actorId);
        return $res('new', [], null, ['fields' => $data]);
    }

    /** Runs the service's own validation inside a savepoint that is rolled back. */
    private function validateParty(string $table, array $data, ?int $id, int $actorId): void
    {
        $input = array_map(static fn ($x) => $x === null ? '' : (string) $x, $data);
        try {
            $this->db->transaction(function (Database $db) use ($table, $input, $id, $actorId): void {
                if ($table === 'suppliers') {
                    $id === null ? (new SupplierService($db))->create($input, $actorId) : (new SupplierService($db))->update($id, $input, $actorId);
                } else {
                    $id === null ? (new DistributorService($db))->create($input, $actorId) : (new DistributorService($db))->update($id, $input, $actorId);
                }
                throw new ImportDryRun();
            });
        } catch (ImportDryRun) {
            // valid
        }
    }

    private function checkOpening(array $v, ImportContext $ctx, int $rowNo, \Closure $res): array
    {
        $errors = [];
        $key = self::text($v['product'] ?? null);
        $qty = self::integer($v['qty'] ?? null, 'Quantity', $errors);
        $cost = self::money($v['unit_cost'] ?? null, 'Unit cost', $errors, 4);
        if ($key === null) {
            $errors[] = 'Product is empty.';
        }
        if ($qty === null && $errors === []) {
            $errors[] = 'Quantity is empty.';
        } elseif ($qty !== null && ((int) $qty < 1 || (int) $qty > 1000000)) {
            $errors[] = 'Quantity must be from 1 to 1,000,000.';
        }
        if ($errors !== []) {
            return $res('error', $errors);
        }
        $p = $ctx->productBy('sku', $key) ?? $ctx->productBy('barcode', $key) ?? $ctx->productBy('name', $key);
        if ($p === null) {
            return $res('error', ["No product with SKU, barcode or name \"{$key}\". Import products first."]);
        }
        if (($seen = $ctx->seen('opening', (string) $p['id'], $rowNo)) !== null) {
            return $res('error', ["Same product as row {$seen} of this file."]);
        }
        if ($p['status'] === 'inactive') {
            return $res('error', ['"' . $p['name'] . '" is inactive. Reactivate it first.']);
        }
        if ($ctx->hasMovements((int) $p['id'])) {
            return $res('duplicate', ['"' . $p['name'] . '" already has stock history; opening stock can only be recorded once. Skipped.'], (int) $p['id']);
        }
        if ($cost === null && $p['cost_price'] === null) {
            return $res('error', ['"' . $p['name'] . '" has no cost price; give a unit cost so the stock has a value.']);
        }
        return $res('new', ['"' . $p['name'] . '": ' . number_format((int) $qty) . ' units' . ($cost === null ? ' at its cost price.' : ' at ' . $cost . ' each.')], (int) $p['id'],
            ['product_id' => (int) $p['id'], 'qty' => (int) $qty, 'unit_cost' => $cost]);
    }

    private function checkExpense(array $v, ImportContext $ctx, int $rowNo, \Closure $res): array
    {
        $errors = [];
        $date = self::date($v['date'] ?? null, $errors);
        $category = self::text($v['category'] ?? null);
        $description = self::text($v['description'] ?? null);
        $amount = self::money($v['amount'] ?? null, 'Amount', $errors);
        $method = self::text($v['payment_method'] ?? null);
        $ref = self::text($v['reference_no'] ?? null);
        if ($date === null && $errors === []) {
            $errors[] = 'Date is empty.';
        }
        if ($date !== null && $date > $this->today()) {
            $errors[] = 'The date is in the future.';
        }
        if ($category === null) {
            $errors[] = 'Category is empty.';
        }
        if ($description === null || mb_strlen($description) < 3) {
            $errors[] = 'Description needs at least 3 characters.';
        }
        if ($amount === null && !preg_grep('/Amount/', $errors)) {
            $errors[] = 'Amount is empty.';
        } elseif ($amount !== null && Money::toCents($amount) <= 0) {
            $errors[] = 'Amount must be greater than zero.';
        }
        $methodCode = 'cash';
        if ($method !== null) {
            $norm = self::norm($method);
            $methodCode = null;
            foreach (SaleService::METHODS as $code => $label) {
                if ($norm === self::norm($code) || $norm === self::norm($label)) {
                    $methodCode = $code;
                }
            }
            if ($methodCode === null) {
                $errors[] = 'Payment method must be one of: ' . implode(', ', SaleService::METHODS) . '.';
            }
        }
        if ($methodCode !== null && $methodCode !== 'cash' && $ref === null) {
            $errors[] = 'A reference number is needed for ' . SaleService::METHODS[$methodCode] . '.';
        }
        if ($errors !== []) {
            return $res('error', $errors);
        }
        $key = implode('|', [$date, mb_strtolower((string) $category), mb_strtolower((string) $description), Money::toCents((string) $amount)]);
        if (($seen = $ctx->seen('expenses', $key, $rowNo)) !== null) {
            return $res('error', ["Same expense as row {$seen} of this file."]);
        }
        if (($existing = $ctx->expenseExists((string) $date, (string) $category, (string) $description, (string) $amount)) !== null) {
            return $res('duplicate', ['Already recorded (expense #' . $existing . '). Skipped.'], $existing);
        }
        $catId = $ctx->expenseCategory((string) $category);
        $notes = $catId === null ? ["New expense category \"{$category}\" will be created."] : [];
        return $res('new', $notes, null, ['date' => $date, 'category' => $category, 'category_id' => $catId, 'description' => $description,
            'amount' => $amount, 'payment_method' => $methodCode, 'reference_no' => $ref]);
    }

    // ------------------------------------------------------------------ confirm

    /**
     * Imports every valid row in one transaction and records each row's outcome.
     *
     * @param list<string> $permissions of the confirming user
     * @return array{inserted: int, updated: int, skipped: int, errors: int}
     */
    public function commit(int $batchId, int $actorId, array $permissions): array
    {
        return $this->db->transaction(function (Database $db) use ($batchId, $actorId, $permissions): array {
            $locked = $db->fetch('SELECT status FROM import_batches WHERE id = ? FOR UPDATE', [$batchId]) ?? throw new DomainException('Import not found.');
            if ($locked['status'] !== 'previewed') {
                throw new DomainException($locked['status'] === 'imported' ? 'This file was already imported (it cannot be imported twice by double-clicking).' : 'Check the preview before confirming.');
            }
            $batch = $this->find($batchId);
            $this->authorise($batch['entity'], $permissions);
            $analysis = $this->analyse($batch);
            $ctx = new ImportContext($db, $batch['settings']['options'] ?? [], $actorId);
            $counts = ['inserted' => 0, 'updated' => 0, 'skipped' => 0, 'errors' => 0];
            $now = $this->nowUtc();
            foreach ($analysis['rows'] as $row) {
                $result = 'skipped';
                $message = implode(' ', $row['messages']);
                $entityId = $row['match_id'];
                if ($row['status'] === 'error') {
                    $result = 'error';
                } elseif (in_array($row['status'], ['new', 'update'], true)) {
                    try {
                        $entityId = $db->transaction(fn (Database $d): int => $this->apply($batch, $row, $ctx, $actorId));
                        $result = $row['status'] === 'new' ? 'inserted' : 'updated';
                    } catch (ValidationException $e) {
                        $result = 'error';
                        $message = implode(' ', array_merge(...array_values($e->errors())));
                    } catch (DomainException $e) {
                        $result = 'error';
                        $message = $e->getMessage();
                    }
                }
                $counts[$result === 'error' ? 'errors' : $result]++;
                $db->insert('import_rows', [
                    'import_batch_id' => $batchId, 'row_no' => $row['row_no'],
                    'raw_json' => json_encode($row['values'], JSON_UNESCAPED_UNICODE | JSON_PARTIAL_OUTPUT_ON_ERROR),
                    'result' => $result, 'message' => $message !== '' ? mb_substr($message, 0, 500) : null,
                    'entity_id' => $entityId, 'created_at' => $now,
                ]);
            }
            $db->execute(
                "UPDATE import_batches SET status = 'imported', total_rows = ?, inserted_rows = ?, updated_rows = ?, skipped_rows = ?, error_rows = ?,
                        completed_at = ?, completed_by = ? WHERE id = ?",
                [count($analysis['rows']), $counts['inserted'], $counts['updated'], $counts['skipped'], $counts['errors'], $now, $actorId, $batchId]
            );
            AuditService::log('import.completed', 'import_batches', $batchId, null,
                ['type' => $batch['entity'], 'file' => $batch['file_name'], 'rows' => count($analysis['rows'])] + $counts, $db, $actorId);
            return $counts;
        });
    }

    /** Creates or updates the record for one checked row. @return int record id */
    private function apply(array $batch, array $row, ImportContext $ctx, int $actorId): int
    {
        $d = $row['data'];
        $str = static fn (array $a): array => array_map(static fn ($x) => $x === null ? '' : (string) $x, $a);
        switch ($batch['entity']) {
            case 'products':
                $fields = $d['fields'];
                if (!empty($d['new_category'])) {
                    $fields['category_id'] = $ctx->productCategory($d['new_category'])
                        ?? $ctx->remember('pcat', $d['new_category'], (new CategoryService($this->db))->create(['name' => $d['new_category']], $actorId));
                }
                $svc = new ProductService($this->db);
                if ($row['status'] === 'update') {
                    $svc->update((int) $row['match_id'], $str($fields), $actorId);
                    return (int) $row['match_id'];
                }
                return $svc->create($str($fields), $actorId);
            case 'suppliers':
                $svc = new SupplierService($this->db);
                if ($row['status'] === 'update') {
                    $svc->update((int) $row['match_id'], $str($d['fields']), $actorId);
                    return (int) $row['match_id'];
                }
                return $svc->create($str($d['fields']), $actorId);
            case 'distributors':
                $svc = new DistributorService($this->db);
                if ($row['status'] === 'update') {
                    $svc->update((int) $row['match_id'], $str($d['fields']), $actorId);
                    return (int) $row['match_id'];
                }
                return $svc->create($str($d['fields']), $actorId);
            case 'opening_stock':
                (new InventoryService($this->db, $this->clock))->adjust([
                    'product_id' => (string) $d['product_id'], 'type' => 'opening', 'qty' => (string) $d['qty'],
                    'unit_cost' => $d['unit_cost'], 'reason' => 'Opening stock, import #' . $batch['id'] . ' row ' . $row['row_no'],
                ], $actorId);
                return (int) $d['product_id'];
            case 'expenses':
                $exp = new ExpenseService($this->db, $this->clock, (string) \App\Core\Config::get('app.timezone', 'Asia/Manila'));
                $catId = $d['category_id'] ?? $ctx->expenseCategory($d['category'])
                    ?? $ctx->remember('ecat', $d['category'], $exp->createCategory($d['category'], $actorId));
                return $exp->create([
                    'expense_category_id' => (string) $catId, 'financial_account_id' => (string) $batch['settings']['options']['financial_account_id'],
                    'expense_date' => $d['date'], 'description' => $d['description'], 'amount' => $d['amount'],
                    'payment_method' => $d['payment_method'], 'reference_no' => (string) ($d['reference_no'] ?? ''),
                ], null, $actorId);
        }
        throw new DomainException('Unknown import type.');
    }

    /** @param list<string> $permissions */
    public function cancel(int $batchId, int $actorId, array $permissions): void
    {
        $this->db->transaction(function (Database $db) use ($batchId, $actorId, $permissions): void {
            $b = $db->fetch('SELECT entity, status FROM import_batches WHERE id = ? FOR UPDATE', [$batchId]) ?? throw new DomainException('Import not found.');
            $this->authorise($b['entity'], $permissions);
            if (!in_array($b['status'], ['uploaded', 'previewed'], true)) {
                throw new DomainException('Only an import that has not been confirmed can be cancelled.');
            }
            $db->execute("UPDATE import_batches SET status = 'cancelled', completed_at = ?, completed_by = ? WHERE id = ?", [$this->nowUtc(), $actorId, $batchId]);
            AuditService::log('import.cancelled', 'import_batches', $batchId, ['status' => $b['status']], ['status' => 'cancelled'], $db, $actorId);
        });
    }

    // ------------------------------------------------------------------ templates

    /** A blank file with the expected headers. @return array{0: string, 1: string, 2: string} body, mime, file name */
    public static function template(string $type, string $format): array
    {
        $def = self::types()[$type] ?? throw new DomainException('Unknown import type.');
        $headers = array_map(static fn ($f) => $f[2][0] === 'sku' && $type === 'opening_stock' ? 'SKU' : ucfirst($f[2][0]), $def['fields']);
        $name = 'naturganic-import-' . str_replace('_', '-', $type);
        if ($format === 'xlsx' && XlsxWriter::available()) {
            $w = new XlsxWriter();
            $w->addSheet($def['label'], [array_map(static fn ($h) => [$h, 'header'], array_values($headers))], 1);
            return [$w->toString(), 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', $name . '.xlsx'];
        }
        $h = fopen('php://temp', 'w+');
        fputcsv($h, array_values($headers), ',', '"', '\\', "\r\n");
        rewind($h);
        return ["\xEF\xBB\xBF" . stream_get_contents($h), 'text/csv; charset=UTF-8', $name . '.csv'];
    }

    // ------------------------------------------------------------------ value parsing

    private static function text(mixed $v): ?string
    {
        if ($v === null || is_bool($v)) {
            return null;
        }
        $s = trim((string) (is_float($v) && floor($v) === $v && abs($v) < 1e15 ? (string) (int) $v : $v));
        $s = (string) preg_replace('/\s+/u', ' ', $s);
        return $s === '' ? null : $s;
    }

    /** "₱1,234.5" → "1234.50"; null when empty; adds an error when not a non-negative amount. */
    private static function money(mixed $v, string $label, array &$errors, int $decimals = 2): ?string
    {
        if ($v === null || $v === '') {
            return null;
        }
        if (is_int($v) || is_float($v)) {
            $n = (float) $v;
        } else {
            $s = str_replace([',', ' ', "\u{00A0}"], '', (string) $v);
            $s = (string) preg_replace('/^(?:PHP|Php|php|P|₱)/u', '', $s);
            if (!preg_match('/^-?\d+(\.\d+)?$/', $s)) {
                $errors[] = "{$label} \"{$v}\" is not a number.";
                return null;
            }
            $n = (float) $s;
        }
        if ($n < 0 || $n > 9999999) {
            $errors[] = "{$label} must be from 0 to 9,999,999.";
            return null;
        }
        $rounded = round($n, $decimals);
        if (abs($rounded - $n) > 1e-9) {
            $errors[] = "{$label} has more than {$decimals} decimal places.";
            return null;
        }
        return number_format($rounded, $decimals, '.', '');
    }

    private static function integer(mixed $v, string $label, array &$errors): ?string
    {
        if ($v === null || $v === '') {
            return null;
        }
        $s = is_float($v) && floor($v) === $v ? (string) (int) $v : str_replace(',', '', trim((string) $v));
        if (!preg_match('/^\d+$/', $s) || strlen($s) > 9) {
            $errors[] = "{$label} \"{$v}\" must be a whole number.";
            return null;
        }
        return (string) (int) $s;
    }

    private static function boolean(mixed $v): ?bool
    {
        $s = strtolower(trim((string) (is_bool($v) ? ($v ? 'yes' : 'no') : $v)));
        return match (true) {
            in_array($s, ['1', 'yes', 'y', 'true', 'oo', 'allowed'], true) => true,
            in_array($s, ['0', 'no', 'n', 'false', 'hindi', 'not allowed'], true) => false,
            default => null,
        };
    }

    /** Y-m-d, or m/d/yyyy as the workbook uses; Excel dates arrive as Y-m-d already. */
    private static function date(mixed $v, array &$errors): ?string
    {
        if ($v === null || $v === '') {
            return null;
        }
        $s = trim((string) $v);
        foreach (['!Y-m-d', '!Y-m-d H:i:s', '!n/j/Y', '!m/d/Y', '!n/j/y', '!M j, Y', '!F j, Y', '!j M Y'] as $fmt) {
            $d = DateTimeImmutable::createFromFormat($fmt, $s);
            if ($d !== false && DateTimeImmutable::getLastErrors() === false) {
                if ($d->format('Y') < 2000) {
                    break;
                }
                return $d->format('Y-m-d');
            }
        }
        $errors[] = "Date \"{$s}\" is not a date (use 2026-03-05 or 3/5/2026).";
        return null;
    }

    private function nowUtc(): string
    {
        return $this->clock ? ($this->clock)()->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s') : gmdate('Y-m-d H:i:s');
    }

    private function today(): string
    {
        $now = $this->clock ? ($this->clock)() : new DateTimeImmutable('now');
        return $now->setTimezone(new \DateTimeZone((string) \App\Core\Config::get('app.timezone', 'Asia/Manila')))->format('Y-m-d');
    }
}
