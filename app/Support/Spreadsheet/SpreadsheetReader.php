<?php

declare(strict_types=1);

namespace App\Support\Spreadsheet;

/**
 * Opens an uploaded spreadsheet for import.
 *
 *  - .csv  → CsvReader
 *  - .xlsx → PhpSpreadsheet when installed (composer install), otherwise the
 *            built-in XlsxReader, which reads values the same way.
 */
final class SpreadsheetReader
{
    public static function phpSpreadsheetAvailable(): bool
    {
        return class_exists(\PhpOffice\PhpSpreadsheet\Reader\Xlsx::class);
    }

    public static function open(string $path, string $extension, bool $preferBuiltIn = false): CsvReader|XlsxReader|PhpSpreadsheetReader
    {
        return match (strtolower($extension)) {
            'csv' => new CsvReader($path),
            'xlsx' => self::phpSpreadsheetAvailable() && !$preferBuiltIn ? new PhpSpreadsheetReader($path) : new XlsxReader($path),
            default => throw new \RuntimeException('Only .xlsx and .csv files can be imported.'),
        };
    }

    /** Which engine reads .xlsx files on this server (shown on the import page). */
    public static function engine(): string
    {
        return self::phpSpreadsheetAvailable() ? 'PhpSpreadsheet' : 'built-in reader';
    }
}
