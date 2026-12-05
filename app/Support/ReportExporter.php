<?php

declare(strict_types=1);

namespace App\Support;

use DateTimeImmutable;
use DateTimeZone;
use RuntimeException;

/**
 * Turns a report (ReportService structure) into a downloadable file.
 *
 *   CSV  — always available (UTF-8 with BOM so Excel shows ₱ and ñ correctly).
 *   XLSX — via PhpSpreadsheet when installed (`composer install`), otherwise
 *          the built-in XlsxWriter; both write number formats, bold headers
 *          and totals and a frozen header row.
 *
 * Both guard against spreadsheet formula injection: text that starts with
 * = + - @ or a control character is never written as a formula (XLSX cells
 * are typed as strings; CSV text cells get a leading apostrophe).
 */
final class ReportExporter
{
    /** @param array{generated_by: string, generated_at: DateTimeImmutable, timezone: string, company: string, filters: string} $meta */
    public function __construct(private array $meta)
    {
    }

    public static function xlsxAvailable(): bool
    {
        return self::phpSpreadsheet() || \App\Support\Spreadsheet\XlsxWriter::available();
    }

    public static function phpSpreadsheet(): bool
    {
        return class_exists(\PhpOffice\PhpSpreadsheet\Spreadsheet::class);
    }

    /** Which engine writes .xlsx files on this server. */
    public static function xlsxEngine(): string
    {
        return self::phpSpreadsheet() ? 'PhpSpreadsheet' : 'built-in writer';
    }

    public static function filename(array $report, string $ext): string
    {
        $slug = preg_replace('/[^a-z0-9-]+/', '-', strtolower((string) ($report['slug'] ?? 'report'))) ?: 'report';
        $business = preg_replace('/[^a-z0-9]+/', '', strtolower((string) ($report['business'] ?? '')));
        return 'naturganic-' . ($business !== '' ? $business . '-' : '') . $slug . '-' . date('Ymd-His') . '.' . $ext;
    }

    /** Plain value for a cell of the given column type (dates converted from UTC to local where needed). */
    private function value(mixed $v, string $type): mixed
    {
        if ($v === null || $v === '') {
            return null;
        }
        return match ($type) {
            'money' => (float) $v,
            'int' => (int) $v,
            'pct' => (float) $v,
            'datetime' => (new DateTimeImmutable((string) $v, new DateTimeZone('UTC')))->setTimezone(new DateTimeZone($this->meta['timezone'])),
            'date' => new DateTimeImmutable(substr((string) $v, 0, 10)),
            default => (string) $v,
        };
    }

    /** Text that a spreadsheet would treat as a formula gets a leading apostrophe. */
    public static function safeText(string $s): string
    {
        return $s !== '' && preg_match('/^[=+\-@\t\r]/', $s) ? "'" . $s : $s;
    }

    // ------------------------------------------------------------------ CSV

    public function csv(array $report): string
    {
        $h = fopen('php://temp', 'w+');
        $put = static fn (array $row) => fputcsv($h, $row, ',', '"', '\\', "\r\n");
        $put([$this->meta['company'] . ' — ' . $report['title']]);
        $put([$report['subtitle'] ?? '']);
        if ($this->meta['filters'] !== '') {
            $put(['Filters: ' . $this->meta['filters']]);
        }
        $put(['Generated ' . $this->meta['generated_at']->format('Y-m-d H:i') . ' by ' . $this->meta['generated_by']]);
        $put([]);
        $put(array_map(static fn ($c) => $c[1], $report['columns']));
        $rows = $report['rows'];
        if (!empty($report['totals'])) {
            $rows[] = $report['totals'];
        }
        foreach ($rows as $row) {
            $out = [];
            foreach ($report['columns'] as [$key, , $type]) {
                $v = $this->value($row[$key] ?? null, $type);
                $out[] = match (true) {
                    $v === null => '',
                    $v instanceof DateTimeImmutable => $v->format($type === 'datetime' ? 'Y-m-d H:i' : 'Y-m-d'),
                    $type === 'money' => number_format((float) $v, 2, '.', ''),
                    $type === 'pct' => number_format((float) $v, 1, '.', ''),
                    $type === 'int' => (string) $v,
                    default => self::safeText((string) $v),
                };
            }
            $put($out);
        }
        foreach ($report['notes'] ?? [] as $note) {
            $put([]);
            $put(['Note: ' . $note]);
        }
        rewind($h);
        $csv = (string) stream_get_contents($h);
        fclose($h);
        return "\xEF\xBB\xBF" . $csv;
    }

    // ------------------------------------------------------------------ XLSX

    public function xlsx(array $report, bool $preferBuiltIn = false): string
    {
        if (!self::phpSpreadsheet() || $preferBuiltIn) {
            return $this->xlsxBuiltIn($report);
        }
        $book = new \PhpOffice\PhpSpreadsheet\Spreadsheet();
        $book->getProperties()->setCreator($this->meta['generated_by'])->setTitle((string) $report['title'])->setCompany($this->meta['company']);
        $sheet = $book->getActiveSheet();
        $sheet->setTitle(mb_substr((string) preg_replace('/[\\\\\/?*\[\]:]/', '', (string) $report['title']), 0, 31) ?: 'Report');
        $col = static fn (int $i): string => \PhpOffice\PhpSpreadsheet\Cell\Coordinate::stringFromColumnIndex($i);
        $text = static function ($sheet, string $cell, string $value): void {
            $sheet->setCellValueExplicit($cell, $value, \PhpOffice\PhpSpreadsheet\Cell\DataType::TYPE_STRING);
        };

        $text($sheet, 'A1', $this->meta['company'] . ' — ' . $report['title']);
        $sheet->getStyle('A1')->getFont()->setBold(true)->setSize(14);
        $text($sheet, 'A2', (string) ($report['subtitle'] ?? ''));
        $text($sheet, 'A3', $this->meta['filters'] !== '' ? 'Filters: ' . $this->meta['filters'] : '');
        $text($sheet, 'A4', 'Generated ' . $this->meta['generated_at']->format('Y-m-d H:i') . ' by ' . $this->meta['generated_by']);
        $sheet->getStyle('A2:A4')->getFont()->setItalic(true);

        $headerRow = 6;
        $n = count($report['columns']);
        foreach ($report['columns'] as $i => [, $label]) {
            $text($sheet, $col($i + 1) . $headerRow, (string) $label);
        }
        $headerRange = 'A' . $headerRow . ':' . $col($n) . $headerRow;
        $sheet->getStyle($headerRange)->getFont()->setBold(true)->getColor()->setRGB('FFFFFF');
        $sheet->getStyle($headerRange)->getFill()->setFillType(\PhpOffice\PhpSpreadsheet\Style\Fill::FILL_SOLID)->getStartColor()->setRGB('2E6B45');

        $formats = ['money' => '#,##0.00', 'int' => '#,##0', 'pct' => '0.0"%"', 'date' => 'yyyy-mm-dd', 'datetime' => 'yyyy-mm-dd hh:mm'];
        $rows = $report['rows'];
        $hasTotals = !empty($report['totals']);
        if ($hasTotals) {
            $rows[] = $report['totals'];
        }
        $r = $headerRow;
        foreach ($rows as $row) {
            $r++;
            foreach ($report['columns'] as $i => [$key, , $type]) {
                $cell = $col($i + 1) . $r;
                $v = $this->value($row[$key] ?? null, $type);
                if ($v === null) {
                    continue;
                }
                if ($v instanceof DateTimeImmutable) {
                    $sheet->setCellValue($cell, \PhpOffice\PhpSpreadsheet\Shared\Date::PHPToExcel(new \DateTime($v->format('Y-m-d H:i:s'))));
                } elseif (is_string($v)) {
                    $text($sheet, $cell, $v);
                    continue;
                } else {
                    $sheet->setCellValue($cell, $v);
                }
                if (isset($formats[$type])) {
                    $sheet->getStyle($cell)->getNumberFormat()->setFormatCode($formats[$type]);
                }
            }
        }
        if ($hasTotals) {
            $totalRange = 'A' . $r . ':' . $col($n) . $r;
            $sheet->getStyle($totalRange)->getFont()->setBold(true);
            $sheet->getStyle($totalRange)->getBorders()->getTop()->setBorderStyle(\PhpOffice\PhpSpreadsheet\Style\Border::BORDER_THIN);
        }
        foreach ($report['notes'] ?? [] as $note) {
            $r += 2;
            $text($sheet, 'A' . $r, 'Note: ' . $note);
        }
        for ($i = 1; $i <= $n; $i++) {
            $sheet->getColumnDimension($col($i))->setAutoSize(true);
        }
        $sheet->freezePane('A' . ($headerRow + 1));

        $writer = new \PhpOffice\PhpSpreadsheet\Writer\Xlsx($book);
        ob_start();
        try {
            $writer->save('php://output');
            return (string) ob_get_contents();
        } finally {
            ob_end_clean();
            $book->disconnectWorksheets();
        }
    }

    /** The same layout as xlsx(), written by the built-in XlsxWriter. */
    private function xlsxBuiltIn(array $report): string
    {
        if (!\App\Support\Spreadsheet\XlsxWriter::available()) {
            throw new RuntimeException('Excel export needs the PHP zip extension or PhpSpreadsheet (composer install).');
        }
        $rows = [
            [[$this->meta['company'] . ' — ' . $report['title'], 'title']],
            [[(string) ($report['subtitle'] ?? ''), 'italic']],
            [[$this->meta['filters'] !== '' ? 'Filters: ' . $this->meta['filters'] : '', 'italic']],
            [['Generated ' . $this->meta['generated_at']->format('Y-m-d H:i') . ' by ' . $this->meta['generated_by'], 'italic']],
            [],
            array_map(static fn ($c) => [(string) $c[1], 'header'], $report['columns']),
        ];
        $data = $report['rows'];
        $hasTotals = !empty($report['totals']);
        if ($hasTotals) {
            $data[] = $report['totals'];
        }
        $last = count($data) - 1;
        foreach ($data as $i => $row) {
            $total = $hasTotals && $i === $last;
            $out = [];
            foreach ($report['columns'] as [$key, , $type]) {
                $v = $this->value($row[$key] ?? null, $type);
                $style = in_array($type, ['money', 'int', 'pct', 'date', 'datetime'], true) ? $type : 'text';
                if ($v instanceof DateTimeImmutable) {
                    $v = $v->format($type === 'datetime' ? 'Y-m-d H:i:s' : 'Y-m-d');
                }
                $out[] = $v === null ? null : [$v, ($total ? 'total-' : '') . $style];
            }
            $rows[] = $out;
        }
        foreach ($report['notes'] ?? [] as $note) {
            $rows[] = [];
            $rows[] = [['Note: ' . $note, 'text']];
        }
        $w = new \App\Support\Spreadsheet\XlsxWriter();
        $w->addSheet((string) $report['title'], $rows, 6, [0 => 24]);
        return $w->toString();
    }
}
