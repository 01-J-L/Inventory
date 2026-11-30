<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Services\ImportService;
use App\Support\ReportExporter;
use App\Support\Spreadsheet\CsvReader;
use App\Support\Spreadsheet\SpreadsheetReader;
use App\Support\Spreadsheet\XlsxReader;
use App\Support\Spreadsheet\XlsxWriter;
use DateTimeImmutable;
use RuntimeException;
use Tests\TestCase;

/** The built-in .xlsx reader and writer, the CSV reader, Excel export and templates. */
final class SpreadsheetTest extends TestCase
{
    /** @var list<string> */
    private array $tmp = [];

    public function tearDown(): void
    {
        foreach ($this->tmp as $f) {
            @unlink($f);
        }
    }

    private function save(string $bytes, string $ext = 'xlsx'): string
    {
        $path = tempnam(sys_get_temp_dir(), 'ss') . '.' . $ext;
        file_put_contents($path, $bytes);
        $this->tmp[] = $path;
        return $path;
    }

    public function testColumnLettersAndExcelDates(): void
    {
        $this->assertSame([0, 1, 25, 26, 27, 701, 702], array_map([XlsxReader::class, 'columnIndex'], ['A1', 'B9', 'Z3', 'AA1', 'AB2', 'ZZ1', 'AAA1']));
        $this->assertSame(['A', 'Z', 'AA', 'ZZ', 'AAA'], array_map([XlsxReader::class, 'columnLetter'], [0, 25, 26, 701, 702]));
        $this->assertSame('2026-03-05', XlsxReader::dateFromSerial(46086));
        $this->assertSame('1900-03-01', XlsxReader::dateFromSerial(61), 'after Excel\'s fake 1900-02-29');
        $this->assertSame('2026-11-28 13:45:00', XlsxReader::dateFromSerial(46354 + 13.75 / 24));
        $this->assertSame(46086.0, XlsxWriter::serial('2026-03-05'));
    }

    public function testWriterOutputReadsBackExactly(): void
    {
        $w = new XlsxWriter();
        $w->addSheet('Products: list', [
            [['Name', 'header'], ['Cost', 'header'], ['Date', 'header'], ['Margin', 'header']],
            [['Peña Tea ₱', 'text'], [12.5, 'money'], ['2026-11-28', 'date'], [33.3, 'pct']],
            [['=1+1', 'text'], [3, 'int'], ['2026-11-28 13:45', 'datetime'], null],
            [["Bad\x01char", 'text']],
        ], 1);
        $w->addSheet('Second', [[['x']]]);
        $r = new XlsxReader($this->save($w->toString()));
        $this->assertSame(['Products list', 'Second'], $r->sheetNames(), 'characters Excel forbids in sheet names removed');
        $rows = $r->rows('Products list');
        $this->assertSame(['Name', 'Cost', 'Date', 'Margin'], $rows[1]);
        $this->assertSame(['Peña Tea ₱', 12.5, '2026-11-28', 33.3], $rows[2]);
        $this->assertSame(['=1+1', 3, '2026-11-28 13:45:00'], $rows[3], 'formula-like text stays text');
        $this->assertSame(['Badchar'], $rows[4], 'control characters dropped');
    }

    public function testCsvVariantsFromExcel(): void
    {
        $semi = new CsvReader($this->save("\xEF\xBB\xBFName;Price\nTsaa;\"1.234,50\"\n;\n", 'csv'));
        $this->assertSame([1 => ['Name', 'Price'], 2 => ['Tsaa', '1.234,50']], $semi->rows(), 'semicolons, BOM, empty row dropped');
        $old = new CsvReader($this->save("Name,City\r\n" . mb_convert_encoding('Peña,Lipa', 'Windows-1252', 'UTF-8') . "\r\n", 'csv'));
        $this->assertSame('Peña', $old->rows()[2][0], 'Windows-1252 converted');
        $this->assertThrows(RuntimeException::class, fn () => new CsvReader($this->save("a,b\0c", 'csv')), 'binary refused');
    }

    public function testReaderRefusesZipsThatAreNotWorkbooksOrAreHostile(): void
    {
        $this->assertThrows(RuntimeException::class, fn () => new XlsxReader($this->save('not a zip')));
        $zip = new \ZipArchive();
        $path = $this->save('');
        $zip->open($path, \ZipArchive::OVERWRITE);
        $zip->addFromString('readme.txt', 'hello');
        $zip->close();
        $this->assertThrows(RuntimeException::class, fn () => new XlsxReader($path), 'no workbook part');

        // A compression bomb: a few KB that unpack to 70 MB.
        $bomb = $this->save('');
        $zip->open($bomb, \ZipArchive::OVERWRITE);
        $zip->addFromString('[Content_Types].xml', '<Types/>');
        $zip->addFromString('xl/workbook.xml', '<?xml version="1.0"?><workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships"><sheets><sheet name="S" sheetId="1" r:id="rId1"/></sheets></workbook>');
        $zip->addFromString('xl/_rels/workbook.xml.rels', '<?xml version="1.0"?><Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"><Relationship Id="rId1" Target="worksheets/sheet1.xml" Type="x"/></Relationships>');
        $zip->addFromString('xl/worksheets/sheet1.xml', str_repeat(' ', 70 * 1024 * 1024));
        $zip->close();
        $this->assertTrue(filesize($bomb) < 200 * 1024, 'the bomb is small');
        $r = new XlsxReader($bomb);
        $this->assertThrows(RuntimeException::class, fn () => $r->rows('S'), 'not unpacked');

        // A sheet path that tries to leave the workbook folder is ignored.
        $trav = $this->save('');
        $zip->open($trav, \ZipArchive::OVERWRITE);
        $zip->addFromString('xl/workbook.xml', '<?xml version="1.0"?><workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships"><sheets><sheet name="S" sheetId="1" r:id="rId1"/></sheets></workbook>');
        $zip->addFromString('xl/_rels/workbook.xml.rels', '<?xml version="1.0"?><Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"><Relationship Id="rId1" Target="../../../etc/passwd" Type="x"/></Relationships>');
        $zip->close();
        $this->assertThrows(RuntimeException::class, fn () => new XlsxReader($trav), 'no usable sheets');
    }

    public function testBusinessWorkbookValuesAreReadAsSaved(): void
    {
        $r = SpreadsheetReader::open(__DIR__ . '/../fixtures/NATURGANIC_CORPO_SALESofficial_5.xlsx', 'xlsx', true);
        $funds = $r->rows('COMPANY FUNDS');
        $this->assertSame(['DATE', 'NAME', 'PAYMENT', 'REMARKS', ' DISTRIBUTOR TOTAL DEPOSIT'], $funds[5]);
        $this->assertSame(['2026-03-05', 'MJ', 27715], array_slice($funds[6], 0, 3), 'date cell as a date, payment as a number');
        $this->assertSame('WAKOUCHA BLACK TEA', $r->rows('REGISTER THE ITEM')[9][1]);
        $this->assertSame(3400, $r->rows('Chart1 Daily Sales')[4][1], 'hidden sheets are readable too');
    }

    public function testExcelExportWithTheBuiltInWriter(): void
    {
        $report = [
            'slug' => 'sales-daily', 'title' => 'Daily sales', 'subtitle' => 'Nov 26, 2026',
            'columns' => [['day', 'Day', 'date'], ['who', 'Customer', 'text'], ['net', 'Net sales', 'money'], ['n', 'Sales', 'int'], ['m', 'Margin', 'pct']],
            'rows' => [['day' => '2026-11-26', 'who' => '=cmd|calc', 'net' => '850.00', 'n' => 2, 'm' => '33.3']],
            'totals' => ['day' => null, 'who' => 'Total', 'net' => '850.00', 'n' => 2, 'm' => '33.3'],
            'notes' => ['Voids excluded.'],
        ];
        $exp = new ReportExporter(['generated_by' => 'Tester', 'generated_at' => new DateTimeImmutable('2026-11-28 10:00'), 'timezone' => 'Asia/Manila', 'company' => 'Naturganic Corpo', 'filters' => '']);
        $bytes = $exp->xlsx($report, true);
        $this->assertTrue(str_starts_with($bytes, 'PK'), 'a zip (xlsx) file');
        $rows = (new XlsxReader($this->save($bytes)))->rows('Daily sales');
        $this->assertSame('Naturganic Corpo — Daily sales', $rows[1][0]);
        $this->assertSame(['Day', 'Customer', 'Net sales', 'Sales', 'Margin'], $rows[6]);
        $this->assertSame(['2026-11-26', '=cmd|calc', 850, 2, 33.3], $rows[7], 'numbers are numbers; formula-like text is stored as text, never as a formula');
        $this->assertSame([1 => 'Total', 2 => 850, 3 => 2, 4 => 33.3], $rows[8]);
        $this->assertSame('Note: Voids excluded.', $rows[10][0]);
        $this->assertTrue(ReportExporter::xlsxAvailable());
    }

    public function testImportTemplatesHaveTheExpectedHeaders(): void
    {
        [$csv, $mime, $name] = ImportService::template('products', 'csv');
        $this->assertSame('naturganic-import-products.csv', $name);
        $this->assertContains('text/csv', $mime);
        $this->assertSame("\xEF\xBB\xBFName,Sku,Barcode,Category,Unit,\"Cost price\",\"Retail price\",\"Reorder level\",Supplier,Description\r\n", $csv);
        [$xlsx, , $name] = ImportService::template('opening_stock', 'xlsx');
        $this->assertSame('naturganic-import-opening-stock.xlsx', $name);
        $this->assertSame(['SKU', 'Qty', 'Unit cost'], (new XlsxReader($this->save($xlsx)))->rows('Opening stock')[1]);
    }
}
