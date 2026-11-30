<?php

declare(strict_types=1);

namespace App\Support\Spreadsheet;

use RuntimeException;
use ZipArchive;

/**
 * Small built-in .xlsx writer, used for Excel export when PhpSpreadsheet is
 * not installed, and for import templates. It writes values and a fixed set
 * of styles; it never writes formulas (text is always stored as text, so a
 * cell such as "=HYPERLINK(...)" cannot run in Excel).
 *
 *   $w = new XlsxWriter();
 *   $w->addSheet('Report', [[['Name', 'header'], ['Total', 'header']], [['Tea', 'text'], [12.5, 'money']]], freezeRows: 1);
 *   $bytes = $w->toString();
 */
final class XlsxWriter
{
    /** style name => [numFmtId, fontId, fillId, borderId] */
    private const STYLES = [
        'text' => [0, 0, 0, 0],
        'bold' => [0, 1, 0, 0],
        'title' => [0, 2, 0, 0],
        'italic' => [0, 3, 0, 0],
        'header' => [0, 4, 2, 0],
        'money' => [164, 0, 0, 0],
        'int' => [3, 0, 0, 0],
        'pct' => [165, 0, 0, 0],
        'date' => [166, 0, 0, 0],
        'datetime' => [167, 0, 0, 0],
        'total-text' => [0, 1, 0, 1],
        'total-money' => [164, 1, 0, 1],
        'total-int' => [3, 1, 0, 1],
        'total-pct' => [165, 1, 0, 1],
        'total-date' => [166, 1, 0, 1],
        'total-datetime' => [167, 1, 0, 1],
    ];

    /** @var list<array{name: string, rows: list<list<array{0: mixed, 1?: string}|null>>, freeze: int, widths: array<int, float>}> */
    private array $sheets = [];

    public static function available(): bool
    {
        return class_exists(ZipArchive::class);
    }

    /**
     * @param list<list<array{0: mixed, 1?: string}|null>> $rows cells as [value, style]
     * @param array<int, float> $widths column index => width (characters); others sized from content
     */
    public function addSheet(string $name, array $rows, int $freezeRows = 0, array $widths = []): void
    {
        $name = mb_substr((string) preg_replace('/[\\\\\/?*\[\]:]/', '', $name), 0, 31) ?: 'Sheet' . (count($this->sheets) + 1);
        $this->sheets[] = ['name' => $name, 'rows' => $rows, 'freeze' => $freezeRows, 'widths' => $widths];
    }

    public function toString(): string
    {
        if ($this->sheets === []) {
            throw new RuntimeException('Add a sheet first.');
        }
        $tmp = tempnam(sys_get_temp_dir(), 'xlsx');
        $zip = new ZipArchive();
        if ($zip->open($tmp, ZipArchive::OVERWRITE) !== true) {
            throw new RuntimeException('Could not create the Excel file.');
        }
        $n = count($this->sheets);
        $overrides = '';
        $wbSheets = '';
        $wbRels = '';
        foreach ($this->sheets as $i => $s) {
            $id = $i + 1;
            $overrides .= '<Override PartName="/xl/worksheets/sheet' . $id . '.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/>';
            $wbSheets .= '<sheet name="' . self::x($s['name']) . '" sheetId="' . $id . '" r:id="rId' . $id . '"/>';
            $wbRels .= '<Relationship Id="rId' . $id . '" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/sheet' . $id . '.xml"/>';
            $zip->addFromString('xl/worksheets/sheet' . $id . '.xml', $this->sheetXml($s));
        }
        $wbRels .= '<Relationship Id="rId' . ($n + 1) . '" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/styles" Target="styles.xml"/>';

        $zip->addFromString('[Content_Types].xml', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types">'
            . '<Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/>'
            . '<Default Extension="xml" ContentType="application/xml"/>'
            . '<Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/>'
            . '<Override PartName="/xl/styles.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.styles+xml"/>'
            . $overrides . '</Types>');
        $zip->addFromString('_rels/.rels', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
            . '<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="xl/workbook.xml"/></Relationships>');
        $zip->addFromString('xl/workbook.xml', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships">'
            . '<sheets>' . $wbSheets . '</sheets></workbook>');
        $zip->addFromString('xl/_rels/workbook.xml.rels', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">' . $wbRels . '</Relationships>');
        $zip->addFromString('xl/styles.xml', $this->stylesXml());
        $zip->close();
        $bytes = (string) file_get_contents($tmp);
        @unlink($tmp);
        return $bytes;
    }

    /** @param array{name: string, rows: list<list<array{0: mixed, 1?: string}|null>>, freeze: int, widths: array<int, float>} $s */
    private function sheetXml(array $s): string
    {
        $styleIndex = array_flip(array_keys(self::STYLES));
        $widths = $s['widths'];
        $data = '';
        foreach ($s['rows'] as $r => $row) {
            $rowNo = $r + 1;
            $cells = '';
            foreach ($row as $c => $cell) {
                if ($cell === null || $cell[0] === null || $cell[0] === '') {
                    continue;
                }
                [$value, $style] = [$cell[0], $cell[1] ?? 'text'];
                $ref = XlsxReader::columnLetter($c) . $rowNo;
                $si = $styleIndex[$style] ?? 0;
                $base = preg_replace('/^total-/', '', $style);
                if (in_array($base, ['date', 'datetime'], true) && is_string($value) && ($serial = self::serial($value)) !== null) {
                    $cells .= '<c r="' . $ref . '" s="' . $si . '"><v>' . $serial . '</v></c>';
                    $len = $base === 'date' ? 10 : 16;
                } elseif ((is_int($value) || is_float($value)) && is_finite((float) $value)) {
                    $cells .= '<c r="' . $ref . '" s="' . $si . '"><v>' . (is_int($value) ? $value : rtrim(rtrim(sprintf('%.10F', $value), '0'), '.')) . '</v></c>';
                    $len = strlen(number_format((float) $value, 2)) + 1;
                } else {
                    $text = self::clean((string) (is_bool($value) ? ($value ? 'Yes' : 'No') : $value));
                    $cells .= '<c r="' . $ref . '" s="' . $si . '" t="inlineStr"><is><t xml:space="preserve">' . self::x($text) . '</t></is></c>';
                    $len = $style === 'title' ? 0 : min(60, mb_strlen($text) + 2);
                }
                if (!isset($s['widths'][$c])) {
                    $widths[$c] = max($widths[$c] ?? 8, $len);
                }
            }
            if ($cells !== '') {
                $data .= '<row r="' . $rowNo . '">' . $cells . '</row>';
            }
        }
        $cols = '';
        ksort($widths);
        foreach ($widths as $c => $w) {
            $cols .= '<col min="' . ($c + 1) . '" max="' . ($c + 1) . '" width="' . round($w, 2) . '" customWidth="1"/>';
        }
        $pane = $s['freeze'] > 0
            ? '<sheetViews><sheetView workbookViewId="0"><pane ySplit="' . $s['freeze'] . '" topLeftCell="A' . ($s['freeze'] + 1) . '" activePane="bottomLeft" state="frozen"/></sheetView></sheetViews>'
            : '';
        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">'
            . $pane . ($cols !== '' ? '<cols>' . $cols . '</cols>' : '') . '<sheetData>' . $data . '</sheetData></worksheet>';
    }

    private function stylesXml(): string
    {
        $xfs = '';
        foreach (self::STYLES as [$fmt, $font, $fill, $border]) {
            $xfs .= '<xf numFmtId="' . $fmt . '" fontId="' . $font . '" fillId="' . $fill . '" borderId="' . $border . '" xfId="0"'
                . ($fmt > 0 ? ' applyNumberFormat="1"' : '') . ($font > 0 ? ' applyFont="1"' : '') . ($fill > 0 ? ' applyFill="1"' : '') . ($border > 0 ? ' applyBorder="1"' : '') . '/>';
        }
        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<styleSheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">'
            . '<numFmts count="4"><numFmt numFmtId="164" formatCode="#,##0.00"/><numFmt numFmtId="165" formatCode="0.0&quot;%&quot;"/>'
            . '<numFmt numFmtId="166" formatCode="yyyy-mm-dd"/><numFmt numFmtId="167" formatCode="yyyy-mm-dd hh:mm"/></numFmts>'
            . '<fonts count="5"><font><sz val="11"/><name val="Calibri"/></font><font><b/><sz val="11"/><name val="Calibri"/></font>'
            . '<font><b/><sz val="14"/><name val="Calibri"/></font><font><i/><sz val="11"/><name val="Calibri"/></font>'
            . '<font><b/><sz val="11"/><color rgb="FFFFFFFF"/><name val="Calibri"/></font></fonts>'
            . '<fills count="3"><fill><patternFill patternType="none"/></fill><fill><patternFill patternType="gray125"/></fill>'
            . '<fill><patternFill patternType="solid"><fgColor rgb="FF2E6B45"/><bgColor indexed="64"/></patternFill></fill></fills>'
            . '<borders count="2"><border><left/><right/><top/><bottom/><diagonal/></border>'
            . '<border><left/><right/><top style="thin"><color auto="1"/></top><bottom/><diagonal/></border></borders>'
            . '<cellStyleXfs count="1"><xf numFmtId="0" fontId="0" fillId="0" borderId="0"/></cellStyleXfs>'
            . '<cellXfs count="' . count(self::STYLES) . '">' . $xfs . '</cellXfs>'
            . '<cellStyles count="1"><cellStyle name="Normal" xfId="0" builtinId="0"/></cellStyles></styleSheet>';
    }

    /** "Y-m-d" or "Y-m-d H:i[:s]" → Excel serial, or null. */
    public static function serial(string $date): ?float
    {
        if (!preg_match('/^(\d{4})-(\d{2})-(\d{2})(?:[ T](\d{2}):(\d{2})(?::(\d{2}))?)?$/', $date, $m)) {
            return null;
        }
        $ts = gmmktime((int) ($m[4] ?? 0), (int) ($m[5] ?? 0), (int) ($m[6] ?? 0), (int) $m[2], (int) $m[3], (int) $m[1]);
        return round(($ts - gmmktime(0, 0, 0, 12, 30, 1899)) / 86400, 10);
    }

    private static function x(string $s): string
    {
        return htmlspecialchars($s, ENT_XML1 | ENT_QUOTES, 'UTF-8');
    }

    /** Removes characters XML 1.0 cannot hold. */
    private static function clean(string $s): string
    {
        return (string) preg_replace('/[^\x{9}\x{A}\x{D}\x{20}-\x{D7FF}\x{E000}-\x{FFFD}\x{10000}-\x{10FFFF}]/u', '', $s);
    }
}
