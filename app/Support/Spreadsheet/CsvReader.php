<?php

declare(strict_types=1);

namespace App\Support\Spreadsheet;

use RuntimeException;

/**
 * CSV files saved from Excel or Google Sheets: comma, semicolon or tab
 * separated, UTF-8 (with or without BOM) or Windows-1252 (older Excel).
 * One "sheet", named after the file type.
 */
final class CsvReader
{
    public const SHEET = 'CSV';

    /** @var array<int, array<int, string|int|float>> */
    private array $rows = [];

    public function __construct(string $path, int $maxRows = 20000, int $maxCols = 60)
    {
        $raw = file_get_contents($path);
        if ($raw === false) {
            throw new RuntimeException('The file could not be read.');
        }
        if (str_starts_with($raw, "\xEF\xBB\xBF")) {
            $raw = substr($raw, 3);
        } elseif (!mb_check_encoding($raw, 'UTF-8')) {
            $raw = mb_convert_encoding($raw, 'UTF-8', 'Windows-1252');
        }
        if (str_contains($raw, "\0")) {
            throw new RuntimeException('This is not a text CSV file.');
        }
        $firstLine = strtok($raw, "\r\n") ?: '';
        $delimiter = ',';
        $best = 0;
        foreach ([',', ';', "\t"] as $d) {
            $n = substr_count($firstLine, $d);
            if ($n > $best) {
                $best = $n;
                $delimiter = $d;
            }
        }
        $fh = fopen('php://temp', 'r+');
        fwrite($fh, $raw);
        rewind($fh);
        $rowNo = 0;
        while (($cells = fgetcsv($fh, 0, $delimiter, '"', '')) !== false) {
            $rowNo++;
            $row = [];
            foreach (array_slice($cells, 0, $maxCols) as $i => $v) {
                $v = trim((string) $v);
                if ($v !== '') {
                    $row[$i] = $v;
                }
            }
            if ($row !== []) {
                $this->rows[$rowNo] = $row;
                if (count($this->rows) >= $maxRows) {
                    break;
                }
            }
        }
        fclose($fh);
    }

    /** @return list<string> */
    public function sheetNames(): array
    {
        return [self::SHEET];
    }

    /** @return list<string> */
    public function hiddenSheets(): array
    {
        return [];
    }

    /** @return array<int, array<int, string|int|float>> */
    public function rows(string $sheet = self::SHEET, int $maxRows = 20000, int $maxCols = 60): array
    {
        return array_slice($this->rows, 0, $maxRows, true);
    }
}
