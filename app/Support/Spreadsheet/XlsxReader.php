<?php

declare(strict_types=1);

namespace App\Support\Spreadsheet;

use RuntimeException;
use XMLReader;
use ZipArchive;

/**
 * Built-in, read-only .xlsx reader, used when PhpSpreadsheet is not
 * installed (see SpreadsheetReader). It reads cell VALUES only: for formula
 * cells it takes the value Excel or Google Sheets saved with the file and
 * never evaluates the formula. Macros, links and embedded objects are ignored.
 *
 * Safety limits (an .xlsx is a zip of XML files):
 *  - at most 500 entries in the zip, each XML part at most 60 MB unpacked
 *    and at most 200 times its packed size (zip bombs);
 *  - XML is parsed without network access and without entity expansion (XXE);
 *  - only the parts named by the workbook are read; paths cannot leave xl/.
 */
final class XlsxReader
{
    private const MAX_ENTRIES = 500;
    private const MAX_PART_BYTES = 60 * 1024 * 1024;
    private const MAX_RATIO = 200;

    private ZipArchive $zip;
    /** @var array<string, string> sheet name => part path */
    private array $sheets = [];
    /** @var list<string> */
    private array $hidden = [];
    /** @var list<string> */
    private array $strings = [];
    /** @var array<int, bool> style index => is a date format */
    private array $dateStyles = [];

    public function __construct(string $path)
    {
        $zip = new ZipArchive();
        if ($zip->open($path, ZipArchive::RDONLY) !== true) {
            throw new RuntimeException('The file is not a valid .xlsx workbook.');
        }
        $this->zip = $zip;
        if ($zip->numFiles > self::MAX_ENTRIES) {
            throw new RuntimeException('The workbook has too many parts to be read safely.');
        }
        $workbook = $this->xml('xl/workbook.xml');
        $rels = $this->xml('xl/_rels/workbook.xml.rels');
        $targets = [];
        foreach ($rels->children() as $rel) {
            $target = (string) $rel->attributes()['Target'];
            $target = str_starts_with($target, '/') ? ltrim($target, '/') : 'xl/' . $target;
            $targets[(string) $rel->attributes()['Id']] = $target;
        }
        $wb = $workbook->children('http://schemas.openxmlformats.org/spreadsheetml/2006/main');
        foreach ($wb->sheets->sheet ?? [] as $sheet) {
            $rid = (string) $sheet->attributes('http://schemas.openxmlformats.org/officeDocument/2006/relationships')['id'];
            $part = $targets[$rid] ?? null;
            if ($part === null || !preg_match('#^xl/worksheets/[A-Za-z0-9_]+\.xml$#', $part)) {
                continue;   // chart sheets and anything unexpected are skipped
            }
            $name = (string) $sheet->attributes()['name'];
            $this->sheets[$name] = $part;
            if (in_array((string) $sheet->attributes()['state'], ['hidden', 'veryHidden'], true)) {
                $this->hidden[] = $name;
            }
        }
        if ($this->sheets === []) {
            throw new RuntimeException('The workbook has no worksheets.');
        }
        if ($this->zip->locateName('xl/sharedStrings.xml') !== false) {
            $this->loadStrings();
        }
        if ($this->zip->locateName('xl/styles.xml') !== false) {
            $this->loadStyles();
        }
    }

    public function __destruct()
    {
        @$this->zip->close();
    }

    /** @return list<string> */
    public function sheetNames(): array
    {
        return array_keys($this->sheets);
    }

    /** @return list<string> */
    public function hiddenSheets(): array
    {
        return $this->hidden;
    }

    /**
     * Rows of one sheet as arrays indexed from 0 (column A), keyed by
     * spreadsheet row number. Empty rows are left out. Dates come back as
     * Y-m-d (or Y-m-d H:i:s), numbers as int/float, everything else as string.
     *
     * @return array<int, array<int, string|int|float|bool|null>>
     */
    public function rows(string $sheet, int $maxRows = 20000, int $maxCols = 60): array
    {
        $part = $this->sheets[$sheet] ?? throw new RuntimeException("No sheet named \"{$sheet}\".");
        $xml = $this->partContents($part);
        $r = new XMLReader();
        if (!$r->XML($xml, 'UTF-8', LIBXML_NONET | LIBXML_COMPACT)) {
            throw new RuntimeException('The worksheet could not be read.');
        }
        $rows = [];
        $rowNo = 0;
        $current = [];
        $cellRef = '';
        $type = '';
        $style = 0;
        $value = null;
        $inline = '';
        $inValue = false;
        $inInline = false;
        while (@$r->read()) {
            if ($r->nodeType === XMLReader::ELEMENT) {
                switch ($r->localName) {
                    case 'row':
                        $rowNo = (int) $r->getAttribute('r') ?: $rowNo + 1;
                        $current = [];
                        break;
                    case 'c':
                        $cellRef = (string) $r->getAttribute('r');
                        $type = (string) $r->getAttribute('t');
                        $style = (int) $r->getAttribute('s');
                        $value = null;
                        $inline = '';
                        if ($r->isEmptyElement) {
                            $cellRef = '';
                        }
                        break;
                    case 'v':
                        $inValue = !$r->isEmptyElement;
                        $value = '';
                        break;
                    case 'is':
                        $inInline = true;
                        break;
                }
            } elseif ($r->nodeType === XMLReader::TEXT || $r->nodeType === XMLReader::CDATA || $r->nodeType === XMLReader::SIGNIFICANT_WHITESPACE) {
                if ($inValue) {
                    $value .= $r->value;
                } elseif ($inInline) {
                    $inline .= $r->value;
                }
            } elseif ($r->nodeType === XMLReader::END_ELEMENT) {
                switch ($r->localName) {
                    case 'v':
                        $inValue = false;
                        break;
                    case 'is':
                        $inInline = false;
                        break;
                    case 'c':
                        if ($cellRef !== '') {
                            $col = self::columnIndex($cellRef);
                            if ($col < $maxCols) {
                                $cell = $this->convert($type, $style, $value, $inline);
                                if ($cell !== null && $cell !== '') {
                                    $current[$col] = $cell;
                                }
                            }
                        }
                        $cellRef = '';
                        break;
                    case 'row':
                        if ($current !== []) {
                            ksort($current);
                            $rows[$rowNo] = $current;
                            if (count($rows) >= $maxRows) {
                                break 2;
                            }
                        }
                        break;
                }
            }
        }
        $r->close();
        return $rows;
    }

    /** "C12" → 2 (zero-based column). */
    public static function columnIndex(string $ref): int
    {
        preg_match('/^([A-Z]+)/', strtoupper($ref), $m);
        $n = 0;
        foreach (str_split($m[1] ?? 'A') as $ch) {
            $n = $n * 26 + (ord($ch) - 64);
        }
        return $n - 1;
    }

    /** 2 → "C". */
    public static function columnLetter(int $index): string
    {
        $s = '';
        for ($n = $index + 1; $n > 0; $n = intdiv($n - 1, 26)) {
            $s = chr(65 + ($n - 1) % 26) . $s;
        }
        return $s;
    }

    /** Excel serial date → "Y-m-d" (or with time). */
    public static function dateFromSerial(float $serial): string
    {
        $days = (int) floor($serial);
        $seconds = (int) round(($serial - $days) * 86400);
        // Excel's day 1 is 1900-01-01 and it wrongly counts 1900-02-29, so day 60+ is offset by one.
        $ts = gmmktime(0, 0, 0, 12, 30, 1899) + $days * 86400 + $seconds;
        return $seconds === 0 ? gmdate('Y-m-d', $ts) : gmdate('Y-m-d H:i:s', $ts);
    }

    private function convert(string $type, int $style, ?string $value, string $inline): string|int|float|bool|null
    {
        switch ($type) {
            case 's':
                return $this->strings[(int) $value] ?? null;
            case 'inlineStr':
                return $inline;
            case 'str':
                // A formula's saved text result; Excel error texts count as empty.
                return in_array($value, ['#N/A', '#REF!', '#VALUE!', '#DIV/0!', '#NAME?', '#NUM!', '#NULL!', '#ERROR!'], true) ? null : $value;
            case 'b':
                return $value === '1';
            case 'e':
                return null;   // #N/A, #REF! … are treated as empty
            case 'd':
                return $value;
            default:
                if ($value === null || $value === '' || !is_numeric($value)) {
                    return $value;
                }
                if (!empty($this->dateStyles[$style])) {
                    return self::dateFromSerial((float) $value);
                }
                $f = (float) $value;
                return floor($f) === $f && abs($f) < 1e15 ? (int) $f : $f;   // "27715.0" → 27715
        }
    }

    private function loadStrings(): void
    {
        $r = new XMLReader();
        $r->XML($this->partContents('xl/sharedStrings.xml'), 'UTF-8', LIBXML_NONET | LIBXML_COMPACT);
        $current = null;
        $inT = false;
        $inRph = 0;
        while (@$r->read()) {
            if ($r->nodeType === XMLReader::ELEMENT) {
                if ($r->localName === 'si') {
                    $current = '';
                    if ($r->isEmptyElement) {
                        $this->strings[] = '';
                        $current = null;
                    }
                } elseif ($r->localName === 'rPh') {
                    $inRph++;   // phonetic hints are not part of the text
                } elseif ($r->localName === 't' && !$r->isEmptyElement) {
                    $inT = true;
                }
            } elseif (($r->nodeType === XMLReader::TEXT || $r->nodeType === XMLReader::SIGNIFICANT_WHITESPACE) && $inT && $inRph === 0 && $current !== null) {
                $current .= $r->value;
            } elseif ($r->nodeType === XMLReader::END_ELEMENT) {
                if ($r->localName === 't') {
                    $inT = false;
                } elseif ($r->localName === 'rPh') {
                    $inRph--;
                } elseif ($r->localName === 'si' && $current !== null) {
                    $this->strings[] = $current;
                    $current = null;
                }
            }
        }
        $r->close();
    }

    private function loadStyles(): void
    {
        $styles = $this->xml('xl/styles.xml');
        $main = $styles->children('http://schemas.openxmlformats.org/spreadsheetml/2006/main');
        $custom = [];
        foreach ($main->numFmts->numFmt ?? [] as $f) {
            $custom[(int) $f->attributes()['numFmtId']] = (string) $f->attributes()['formatCode'];
        }
        $builtInDates = array_merge(range(14, 22), range(45, 47));
        $i = 0;
        foreach ($main->cellXfs->xf ?? [] as $xf) {
            $id = (int) $xf->attributes()['numFmtId'];
            $isDate = in_array($id, $builtInDates, true);
            if (!$isDate && isset($custom[$id])) {
                // A date format has d, m or y outside quotes/brackets and is not just a number format.
                $code = preg_replace('/"[^"]*"|\[[^\]]*\]|\\\\./', '', strtolower($custom[$id]));
                $isDate = (bool) preg_match('/[dy]|m(?!.*[hs])/', (string) $code) && !preg_match('/^[#0.,%\s]+$/', (string) $code);
            }
            $this->dateStyles[$i++] = $isDate;
        }
    }

    private function partContents(string $name): string
    {
        $stat = $this->zip->statName($name);
        if ($stat === false) {
            throw new RuntimeException("The workbook is missing {$name}.");
        }
        if ($stat['size'] > self::MAX_PART_BYTES || ($stat['comp_size'] > 0 && $stat['size'] / $stat['comp_size'] > self::MAX_RATIO && $stat['size'] > 1024 * 1024)) {
            throw new RuntimeException('The workbook is too large or suspiciously compressed, and was not read.');
        }
        $data = $this->zip->getFromName($name);
        if ($data === false) {
            throw new RuntimeException("{$name} could not be read.");
        }
        if (preg_match('/<!DOCTYPE|<!ENTITY/i', substr($data, 0, 2048))) {
            throw new RuntimeException('The workbook contains a document type declaration and was refused.');
        }
        return $data;
    }

    private function xml(string $name): \SimpleXMLElement
    {
        $xml = simplexml_load_string($this->partContents($name), \SimpleXMLElement::class, LIBXML_NONET | LIBXML_COMPACT);
        if ($xml === false) {
            throw new RuntimeException("{$name} is not valid XML.");
        }
        return $xml;
    }
}
