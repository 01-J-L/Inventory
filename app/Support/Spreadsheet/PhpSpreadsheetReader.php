<?php

declare(strict_types=1);

namespace App\Support\Spreadsheet;

/**
 * Reads .xlsx through PhpSpreadsheet (installed with composer install).
 * Values only: formula cells give the result saved in the file, never a
 * fresh calculation, so the import sees exactly what the user saw.
 */
final class PhpSpreadsheetReader
{
    private object $book;

    public function __construct(string $path)
    {
        $reader = new \PhpOffice\PhpSpreadsheet\Reader\Xlsx();
        $reader->setReadEmptyCells(false);
        $this->book = $reader->load($path);
    }

    /** @return list<string> */
    public function sheetNames(): array
    {
        return $this->book->getSheetNames();
    }

    /** @return list<string> */
    public function hiddenSheets(): array
    {
        $out = [];
        foreach ($this->book->getWorksheetIterator() as $ws) {
            if ($ws->getSheetState() !== 'visible') {
                $out[] = $ws->getTitle();
            }
        }
        return $out;
    }

    /** @return array<int, array<int, string|int|float|bool|null>> */
    public function rows(string $sheet, int $maxRows = 20000, int $maxCols = 60): array
    {
        $ws = $this->book->getSheetByName($sheet) ?? throw new \RuntimeException("No sheet named \"{$sheet}\".");
        $rows = [];
        foreach ($ws->getRowIterator() as $row) {
            $cells = [];
            $it = $row->getCellIterator();
            $it->setIterateOnlyExistingCells(true);
            foreach ($it as $cell) {
                $col = XlsxReader::columnIndex($cell->getCoordinate());
                if ($col >= $maxCols) {
                    continue;
                }
                $v = $cell->isFormula() ? $cell->getOldCalculatedValue() : $cell->getValue();
                if ($v instanceof \PhpOffice\PhpSpreadsheet\RichText\RichText) {
                    $v = $v->getPlainText();
                }
                if (is_numeric($v) && \PhpOffice\PhpSpreadsheet\Shared\Date::isDateTime($cell)) {
                    $v = XlsxReader::dateFromSerial((float) $v);
                }
                if (is_string($v) && in_array($v, ['#N/A', '#REF!', '#VALUE!', '#DIV/0!', '#NAME?', '#NUM!', '#NULL!', '#ERROR!'], true)) {
                    $v = null;
                }
                if ($v !== null && $v !== '') {
                    $cells[$col] = $v;
                }
            }
            if ($cells !== []) {
                ksort($cells);
                $rows[$row->getRowIndex()] = $cells;
                if (count($rows) >= $maxRows) {
                    break;
                }
            }
        }
        return $rows;
    }
}
